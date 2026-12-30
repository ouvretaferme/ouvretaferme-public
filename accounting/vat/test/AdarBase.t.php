<?php
namespace vat;

/**
 * Assiette de la taxe sur le chiffre d'affaires des exploitants agricoles (CGI, art. 302 bis MB).
 *
 * AdarLib::getTax() est pure et testée à part ; c'est la collecte qui est vérifiée ici, contre le
 * périmètre du BOI-TCA-CAEA : § 80 pour ce qui entre, § 100 pour ce qui sort.
 *
 * On mesure un écart plutôt qu'un total : l'exercice de la structure porte déjà ses propres
 * écritures, et c'est la contribution des nôtres qui nous intéresse.
 *
 * Test auto-contenu : insère ses propres écritures sur une date isolée (le décor ne pose aucune écriture
 * sur F1, `FixtureLib`), dans une transaction annulée en tearDown.
 *
 * Lancement : dev/test package=vat file=AdarBase
 */
class AdarBaseTest extends \Test {

	const STRUCTURE = \structure\FixtureLib::F1;
	const DATE = '2026-08-17'; // fenêtre isolée : aucune autre écriture ce jour-là

	private \structure\Structure $eStructure;
	private bool $ready = FALSE;

	public function init(): void {
		$this->eStructure = \structure\Structure::model()->select(\structure\Structure::getSelection())->whereId(self::STRUCTURE)->get();
		if($this->eStructure->notEmpty()) {
			\structure\StructureLib::connectDatabase($this->eStructure, migrate: TRUE);
			$this->ready = $this->financialYear()->notEmpty();
		}
	}

	public function setUp(): void {
		if($this->ready) {
			\journal\Operation::model()->beginTransaction();
		}
	}

	public function tearDown(): void {
		if($this->ready) {
			\journal\Operation::model()->rollBack();
			\journal\JournalCodeLib::clearCache(); // le journal créé par un cas part avec la transaction, pas avec le cache
		}
	}

	private function financialYear(): \financialYear\FinancialYear {
		foreach(\financialYear\FinancialYearLib::getAll() as $e) {
			if(str_starts_with($e['startDate'], '2026')) {
				return $e;
			}
		}
		return new \financialYear\FinancialYear();
	}

	private function insert(\financialYear\FinancialYear $eFinancialYear, string $class, float $amount, ?string $vatRule, string $letter = \journal\JournalSetting::HASH_LETTER_WRITE, \journal\JournalCode $eJournalCode = new \journal\JournalCode()): void {

		$eOperation = new \journal\Operation([
			'financialYear' => $eFinancialYear,
			'accountNumber' => $class,
			'accountLabel' => \account\AccountLabelLib::pad($class),
			'date' => self::DATE,
			'description' => 'Assiette ADAR',
			'journalCode' => $eJournalCode,
			'amount' => $amount,
			'type' => \journal\Operation::CREDIT,
			'vatRate' => 0.00,
			'vatRule' => $vatRule,
			'hash' => \journal\OperationLib::generateHash($letter),
		]);

		// Hors build() : seule la saisie (`OperationLib::prepareOperations()`, formulaire indexé et structure connectée) construit `vatRule`,
		// que `createFromValues()` ne construit pas, quand le cas pose la règle qu'il mesure. La transaction de la méthode emporte la ligne.
		$eOperation['occurredAt'] ??= $eOperation['date'];
		\journal\Operation::model()->insert($eOperation);

	}

	/**
	 * Ce qu'une écriture ajoute à l'assiette, ou n'y ajoute pas.
	 */
	private function contribution(string $class, float $amount, ?string $vatRule, string $letter = \journal\JournalSetting::HASH_LETTER_WRITE, \journal\JournalCode $eJournalCode = new \journal\JournalCode()): float {

		$eFinancialYear = $this->financialYear();

		$before = AdarLib::getTaxableBase($eFinancialYear);
		$this->insert($eFinancialYear, $class, $amount, $vatRule, $letter, $eJournalCode);

		return round(AdarLib::getTaxableBase($eFinancialYear) - $before, 2);

	}

	/**
	 * § 80 - les ventes entrent dans l'assiette quel que soit leur régime de TVA : taxées, exonérées,
	 * exportées, intracommunautaires, hors champ.
	 */
	public function testSalesEnterWhateverTheVatRule(): void {

		if($this->ready === FALSE) { $this->assertFail('F1 ne porte pas d\'exercice 2026, que le décor (FixtureLib) pose : le cas ne peut pas être joué'); return; }

		$rules = [
			\journal\Operation::VAT_STD => 'soumise à la TVA',
			\journal\Operation::VAT_STD_COLLECTED => 'TVA collectée forcée',
			\journal\Operation::VAT_0 => 'exonérée ou en franchise',
			\journal\Operation::VAT_0_EXPORT => 'exportation',
			\journal\Operation::VAT_0_INTRACOM => 'livraison intracommunautaire',
			\journal\Operation::VAT_HC => 'hors champ de la TVA',
		];

		foreach($rules as $vatRule => $label) {
			$this->assertEquals(
				100.0,
				$this->contribution(\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS.'1', 100.00, $vatRule),
				'vente '.$label
			);
		}

	}

	/**
	 * Le II de l'article ajoute au chiffre d'affaires « les paiements accordés aux agriculteurs au titre des soutiens
	 * directs ». L'écran demande à la structure de les ajouter au montant affiché : une aide au 744 ou au 745, où la pratique
	 * agricole passe les DPB, est montrée dans le détail et n'est pas déjà dans ce montant.
	 */
	public function testDirectSupportPaymentsAreShownAndNotCounted(): void {

		if($this->ready === FALSE) { $this->assertFail('F1 ne porte pas d\'exercice 2026, que le décor (FixtureLib) pose : le cas ne peut pas être joué'); return; }

		$eFinancialYear = $this->financialYear();
		$amounts = fn() => array_column(AdarLib::getSubsidyAccounts($eFinancialYear), 'amount', 'accountLabel');

		$cases = [
			\account\AccountSetting::PRODUCT_PAC_DIRECT_ACCOUNT_CLASS.'1' => [5000.0, 'aide directe PAC (744)'],
			\account\AccountSetting::INCOME_GRANT_CLASS.'400' => [3000.0, 'DPB et paiements connexes (745400)'],
		];

		foreach($cases as $class => [$amount, $label]) {

			$accountLabel = \account\AccountLabelLib::pad((string)$class);
			$before = $amounts()[$accountLabel] ?? 0.0;

			$this->assertEquals(0.0, $this->contribution((string)$class, $amount, \journal\Operation::VAT_HC), $label.' : pas dans le montant affiché');
			$this->assertEquals($amount, round(($amounts()[$accountLabel] ?? 0.0) - $before, 2), $label.' : montrée dans le détail');

		}

	}

	/**
	 * § 100 - les cessions d'actif et les recettes exceptionnelles restent dehors, comme les lignes
	 * marquées « hors chiffre d'affaires ».
	 */
	public function testExcludedReceipts(): void {

		if($this->ready === FALSE) { $this->assertFail('F1 ne porte pas d\'exercice 2026, que le décor (FixtureLib) pose : le cas ne peut pas être joué'); return; }

		$this->assertEquals(
			0.0,
			$this->contribution(\account\AccountSetting::PRODUCT_ASSET_VALUE_CLASS, 900.00, \journal\Operation::VAT_STD),
			'cession d\'élément d\'actif (757)'
		);

		$this->assertEquals(
			0.0,
			$this->contribution('771', 800.00, \journal\Operation::VAT_HC),
			'produit exceptionnel (77)'
		);

		$this->assertEquals(
			0.0,
			$this->contribution(\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS.'1', 700.00, \journal\Operation::VAT_HCA),
			'ligne marquée hors chiffre d\'affaires'
		);

	}

	/**
	 * Un avoir accordé vient en diminution : la somme est orientée crédit.
	 */
	public function testCreditNotesReduceTheBase(): void {

		if($this->ready === FALSE) { $this->assertFail('F1 ne porte pas d\'exercice 2026, que le décor (FixtureLib) pose : le cas ne peut pas être joué'); return; }

		$eFinancialYear = $this->financialYear();

		$before = AdarLib::getTaxableBase($eFinancialYear);

		$eOperation = new \journal\Operation([
			'financialYear' => $eFinancialYear,
			'accountNumber' => \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS.'1',
			'accountLabel' => \account\AccountLabelLib::pad(\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS.'1'),
			'date' => self::DATE,
			'description' => 'Avoir client',
			'amount' => 250.00,
			'type' => \journal\Operation::DEBIT,
			'vatRate' => 0.00,
			'vatRule' => \journal\Operation::VAT_STD,
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
		]);

		// Hors build() : seule la saisie (`OperationLib::prepareOperations()`, formulaire indexé et structure connectée) construit `vatRule`,
		// que `createFromValues()` ne construit pas, quand le cas pose la règle qu'il mesure. La transaction de la méthode emporte la ligne.
		$eOperation['occurredAt'] ??= $eOperation['date'];
		\journal\Operation::model()->insert($eOperation);

		$this->assertEquals(-250.0, round(AdarLib::getTaxableBase($eFinancialYear) - $before, 2), 'un avoir diminue l\'assiette');

	}

	/**
	 * Le détail montré à la structure couvre toute la classe 74, dont aucun compte n'est dans le
	 * calcul : c'est son objet même, puisque le numéro de compte ne dit pas le pilier de la PAC
	 * et que la structure doit pouvoir reconnaître ce qu'elle a perçu. Le 747 en est seul écarté,
	 * portant un étalement comptable et non une aide encaissée.
	 */
	public function testSubsidyAccountsCoverTheWholeClass(): void {

		if($this->ready === FALSE) { $this->assertFail('F1 ne porte pas d\'exercice 2026, que le décor (FixtureLib) pose : le cas ne peut pas être joué'); return; }

		$eFinancialYear = $this->financialYear();

		$before = count(AdarLib::getSubsidyAccounts($eFinancialYear));

		$this->insert($eFinancialYear, '74000000', 1000.00, \journal\Operation::VAT_HC);
		$this->insert($eFinancialYear, '74300000', 2000.00, \journal\Operation::VAT_HC);
		$this->insert($eFinancialYear, '74500000', 3000.00, \journal\Operation::VAT_HC);

		$accounts = AdarLib::getSubsidyAccounts($eFinancialYear);
		$amounts = array_column($accounts, 'amount', 'accountLabel');

		$this->assertEquals($before + 3, count($accounts), 'les trois comptes posés figurent au détail');
		$this->assertEquals(1000.0, $amounts['74000000'] ?? NULL, 'le 740 est montré');
		$this->assertEquals(2000.0, $amounts['74300000'] ?? NULL, 'le 743 est montré');
		$this->assertEquals(3000.0, $amounts['74500000'] ?? NULL, 'le 745 est montré');

	}

	/**
	 * Le 747 porte la quote-part d'une subvention d'investissement virée au résultat : l'y laisser
	 * inviterait la structure à ajouter à son assiette un étalement comptable qu'elle n'a pas perçu.
	 */
	public function testInvestmentGrantWriteBackStaysOut(): void {

		if($this->ready === FALSE) { $this->assertFail('F1 ne porte pas d\'exercice 2026, que le décor (FixtureLib) pose : le cas ne peut pas être joué'); return; }

		$eFinancialYear = $this->financialYear();

		$before = count(AdarLib::getSubsidyAccounts($eFinancialYear));

		$this->insert($eFinancialYear, '74700000', 4000.00, \journal\Operation::VAT_HC);

		$this->assertEquals($before, count(AdarLib::getSubsidyAccounts($eFinancialYear)), 'le 747 reste hors du détail');

	}

	/**
	 * Des FEC repris avant l'été 2026 et d'anciennes saisies ont laissé des ventes sans règle de TVA : ce sont des recettes
	 * comme les autres, d'où qu'elles viennent.
	 */
	public function testASaleWithoutVatRuleEnters(): void {

		if($this->ready === FALSE) { $this->assertFail('F1 ne porte pas d\'exercice 2026, que le décor (FixtureLib) pose : le cas ne peut pas être joué'); return; }

		$letters = [
			\journal\JournalSetting::HASH_LETTER_FEC_IMPORT => 'reprise d\'un FEC',
			\journal\JournalSetting::HASH_LETTER_WRITE => 'saisie au journal',
			\journal\JournalSetting::HASH_LETTER_CASHFLOW => 'saisie depuis la banque',
		];

		foreach($letters as $letter => $label) {
			$this->assertEquals(600.0, $this->contribution(\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS.'1', 600.00, NULL, $letter), 'vente sans règle, '.$label);
		}

	}

	/**
	 * § 110 - « Seules les recettes encaissées doivent être prises en compte » : ce que la clôture constate et son extourne à
	 * l'ouverture, écrits sans règle de TVA, restent dehors. Une extourne enregistrée avec une règle reste comptée, comme
	 * l'écriture qu'elle annule.
	 */
	public function testClosingEntriesWithoutVatRuleStayOut(): void {

		if($this->ready === FALSE) { $this->assertFail('F1 ne porte pas d\'exercice 2026, que le décor (FixtureLib) pose : le cas ne peut pas être joué'); return; }

		$account = \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS.'1';

		$letters = [
			\journal\JournalSetting::HASH_LETTER_ACCRUAL => 'facture à établir',
			\journal\JournalSetting::HASH_LETTER_ACCRUAL.\journal\JournalSetting::HASH_LETTER_RETAINED => 'extourne d\'une facture à établir',
			\journal\JournalSetting::HASH_LETTER_DEFERRAL => 'produit constaté d\'avance',
			\journal\JournalSetting::HASH_LETTER_RETAINED => 'extourne d\'un produit constaté d\'avance',
		];

		foreach($letters as $letter => $label) {
			$this->assertEquals(0.0, $this->contribution($account, 300.00, NULL, $letter), $label);
		}

		$this->assertEquals(300.0, $this->contribution($account, 300.00, \journal\Operation::VAT_STD, \journal\JournalSetting::HASH_LETTER_RETAINED), 'extourne enregistrée avec une règle');

	}

	/**
	 * Une régularisation saisie à la main sans règle de TVA se reconnaît à son journal, que l'ouverture extourne : ni elle ni son
	 * extourne n'est une recette encaissée. Enregistrée avec une règle, elle reste comptée, comme son extourne.
	 */
	public function testAManualAccrualWithoutVatRuleStaysOut(): void {

		if($this->ready === FALSE) { $this->assertFail('F1 ne porte pas d\'exercice 2026, que le décor (FixtureLib) pose : le cas ne peut pas être joué'); return; }

		$account = \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS.'1';
		$letter = \journal\JournalSetting::HASH_LETTER_WRITE;
		$eJournalCodeSell = \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_SELL);

		$this->assertTrue($eJournalCodeSell->notEmpty(), 'contrôle du décor : le journal de vente');

		// La plupart des structures n'ont aucun journal extournable, et leurs ventes entrent quand même. Hors build() : le décor
		// ne retire qu'un réglage, dans la transaction de la méthode.
		\journal\JournalCode::model()
			->whereIsReversable(TRUE)
			->update(['isReversable' => FALSE]);

		$this->assertEquals(300.0, $this->contribution($account, 300.00, NULL, $letter, $eJournalCodeSell), 'sans règle, au journal de vente, sans aucun journal extournable');

		// Hors build() : le cas veut le seul réglage qu'il mesure, un journal que la structure a rendu extournable
		$eJournalCode = new \journal\JournalCode(['code' => 'REGU', 'name' => 'Régularisations', 'isReversable' => TRUE]);
		\journal\JournalCodeLib::create($eJournalCode);

		$this->assertEquals(0.0, $this->contribution($account, 300.00, NULL, $letter, $eJournalCode), 'sans règle, au journal extournable');
		$this->assertEquals(300.0, $this->contribution($account, 300.00, \journal\Operation::VAT_STD, $letter, $eJournalCode), 'avec une règle, au journal extournable');
		$this->assertEquals(300.0, $this->contribution($account, 300.00, NULL, $letter, $eJournalCodeSell), 'sans règle, au journal de vente');
		$this->assertEquals(300.0, $this->contribution($account, 300.00, NULL, $letter), 'sans règle ni journal');

	}

	/**
	 * Le détail ne calcule rien : il montre le solde de chaque compte d'aide, et aucune règle de TVA n'en écarte une.
	 */
	public function testSubsidyAccountsIgnoreTheVatRule(): void {

		if($this->ready === FALSE) { $this->assertFail('F1 ne porte pas d\'exercice 2026, que le décor (FixtureLib) pose : le cas ne peut pas être joué'); return; }

		$eFinancialYear = $this->financialYear();
		$amounts = fn() => array_column(AdarLib::getSubsidyAccounts($eFinancialYear), 'amount', 'accountLabel');

		$cases = [
			'74000000' => [NULL, 4763.17, 'une aide sans règle de TVA'],
			'74100000' => [\journal\Operation::VAT_HCA, 5000.0, 'une aide hors chiffre d\'affaires'],
		];

		foreach($cases as $accountLabel => [$vatRule, $amount, $label]) {

			$before = $amounts()[$accountLabel] ?? 0.0;
			$this->insert($eFinancialYear, (string)$accountLabel, $amount, $vatRule);

			$this->assertEquals($amount, round(($amounts()[$accountLabel] ?? 0.0) - $before, 2), $label.' est montrée');

		}

	}

	/**
	 * Une aide sans règle de TVA, seule de la période, change ce que l'écran demande : il n'annonce plus le montant de la
	 * taxe, donne la base sans les aides et montre le compte où la structure lit celle qu'elle ajoute.
	 */
	public function testAnAidWithoutVatRuleChangesTheScreen(): void {

		if($this->ready === FALSE) { $this->assertFail('F1 ne porte pas d\'exercice 2026, que le décor (FixtureLib) pose : le cas ne peut pas être joué'); return; }

		$this->setClock('2027-02-10 09:00:00');

		$eFinancialYear = $this->financialYear();

		$this->assertEquals([0.0, []], [round(AdarLib::getTaxableBase($eFinancialYear), 2), AdarLib::getSubsidyAccounts($eFinancialYear)], 'contrôle du décor : ni vente ni aide sur l\'exercice');

		$this->insert($eFinancialYear, \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS.'1', 1000.00, \journal\Operation::VAT_STD);

		$html = $this->renderScreen($eFinancialYear);

		$this->assertTrue(str_contains($html, 'data-tab="cerfa"'), 'l\'écran est rendu');
		$this->assertTrue(str_contains($html, 'et son montant de <b>'), 'sans aide, l\'écran annonce le montant de la taxe');
		$this->assertFalse(str_contains($html, 'vat-adar-subsidies'), 'sans aide, aucun détail');

		$this->insert($eFinancialYear, '74000000', 4763.17, NULL);

		$html = $this->renderScreen($eFinancialYear);

		$this->assertFalse(str_contains($html, 'et son montant de <b>'), 'avec une aide, le montant de la taxe n\'est plus annoncé');
		$this->assertTrue(str_contains($html, 'plus les paiements directs de la PAC que vous avez perçus'), 'l\'écran demande d\'ajouter les paiements directs');
		$this->assertEquals(1, preg_match('#<div class="util-table util-table-even vat-adar-subsidies">.*?74000000.*?'.preg_quote(\util\TextUi::money(4763.17), '#').'#s', $html), 'l\'aide est montrée avec son montant');
		$this->assertTrue(str_contains($html, 'à votre chiffre d\'affaires de '.\util\TextUi::money(1000.0, precision: 0)), 'la base donnée est celle des ventes seules');

	}

	/** Le formulaire de l'année 2026 tel que la page le rend, avec la base et les aides qu'elle lit. */
	private function renderScreen(\financialYear\FinancialYear $eFinancialYear): string {

		$base = AdarLib::getTaxableBase($eFinancialYear);

		return new VatUi()->getCerfa(
			$this->eStructure,
			Ca12a_2025Lib::class,
			[],
			0,
			[
				'from' => '2026-01-01', 'to' => '2026-12-31', 'limit' => '2027-05-04',
				'financialYear' => $eFinancialYear, 'financialYearCerfa' => $eFinancialYear,
				'adarFixed' => AdarLib::getTax(0.0),
				'openingDeductibleTax' => 0.0, 'nOperationPending' => 0,
				'withdrawals' => ['isIndividual' => FALSE, 'isGaec' => FALSE, 'pieces' => []],
			],
			hasData: TRUE,
			adarBase: $base,
			adarTax: AdarLib::getTax($base),
			adarIsDue: TRUE,
			adarSubsidyAccounts: AdarLib::getSubsidyAccounts($eFinancialYear),
		);

	}

}
?>
