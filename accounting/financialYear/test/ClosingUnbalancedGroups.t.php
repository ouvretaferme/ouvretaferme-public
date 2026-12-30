<?php
namespace financialYear;

/**
 * Un groupe d'écritures déséquilibré que la structure peut encore corriger bloque la clôture, à l'écran et au
 * serveur ; un groupe figé, par la validation ou par une déclaration de TVA, est seulement à vérifier (PCG,
 * art. 1031-1 et 1031-3). Les groupes se comptent comme au livre-journal, un groupe et non une écriture.
 *
 * Un groupe dont une partie seulement est figée ne se modifie ni ne se supprime : il suit la règle du groupe figé.
 *
 * Le point de la TVA y est aussi : il se lit sur l'assujettissement aux deux bornes de l'exercice.
 *
 * Sur F7, exercice 2026, qui ne porte aucune écriture. Les groupes importés d'un FEC sont éprouvés par
 * ClosingUnbalancedFecImport.
 *
 * Lancement : dev/test package=financialYear file=ClosingUnbalancedGroups
 */
class ClosingUnbalancedGroupsTest extends \bank\BankFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F7;

	private const ACCOUNT_CHARGE = '627';
	private const ACCOUNT_SUPPLIER = '401';
	private const ACCOUNT_SALES = '701';
	private const ACCOUNT_VAT = '44571';

	private \user\User $eUserInitial;

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2026-12-20 10:00:00');

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->setAdminOnline();

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);

		parent::tearDown();

	}

	/** Une pièce de trois lignes fait un groupe, deux pièces en font deux, comme au livre-journal. */
	public function testGroupsAreCountedAsInTheJournal(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$lines = [[self::ACCOUNT_CHARGE, 60.0], [self::ACCOUNT_CHARGE, 40.0], [self::ACCOUNT_SUPPLIER, -90.0]];

		foreach([1, 2] as $nGroup) {

			$this->createGroup($lines);

			$check = $this->getUnbalancedCheck();

			$this->assertEquals($nGroup, $check['count'], $nGroup.' pièce(s) de trois lignes : autant de groupes à l\'écran de clôture');
			$this->assertEquals($nGroup, $check['weight'], $nGroup.' pièce(s) : le poids compte les groupes');
			$this->assertEquals($nGroup, \journal\OperationLib::countUnbalanced($this->getFinancialYear()), $nGroup.' pièce(s) : le livre-journal annonce le même nombre');

		}

		$this->assertTrue(str_contains(FinancialYearUi::getCheckTitle($check, $this->getFinancialYear()), '2'), 'le titre dit deux groupes');

	}

	/** Deux groupes modifiables qui se compensent : la balance est juste, et la clôture les refuse pour eux seuls. */
	public function testWritableGroupsRefuseTheClosing(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->createCompensatedGroups();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $this->getLabel($accountingMode, $hasVat);

			if($accountingMode === FinancialYear::CASH_RECEIPTS) {
				$this->assertFalse(isset($this->getChecks($accountingMode)['unbalancedOperations']), $label.'pas de point au livre des recettes');
				return;
			}

			$checks = $this->getChecks($accountingMode);

			$this->assertEquals(ClosingLib::STATUS_BLOCKING, $checks['unbalancedOperations']['status'], $label.'le point bloque');
			$this->assertEquals(ClosingLib::STATUS_OK, $checks['balance']['status'], $label.'la balance de l\'exercice est équilibrée');

		});

		$fw = new \FailWatch();

		$this->assertFalse(ClosingLib::closeFinancialYear($this->eStructure, $this->getFreshFinancialYear()), 'la clôture est refusée');
		$this->assertTrue($fw->has('FinancialYear::notClosedUnbalancedOperations'), 'refusée pour les groupes déséquilibrés');
		$this->assertFalse($fw->has('FinancialYear::notClosedBalance'), 'et non pour la balance');
		$this->assertFalse($this->getFreshFinancialYear()->isClosed(), 'l\'exercice reste ouvert');

	}

	/** Le livre des recettes admet une écriture sans contrepartie : il se clôture. */
	public function testCashReceiptsCloses(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->createGroup([[self::ACCOUNT_CHARGE, 100.0]]);

		// Sans build() : le cas pose le mode d'un exercice qui a déjà des écritures, ce que l'écran refuserait
		FinancialYear::model()
			->whereId($this->getFinancialYear()['id'])
			->update(['accountingMode' => FinancialYear::CASH_RECEIPTS, 'accountingType' => FinancialYear::CASH]);

		FinancialYearLib::deleteCache($this->eStructure);

		$fw = new \FailWatch();

		$this->assertTrue(ClosingLib::closeFinancialYear($this->eStructure, $this->getFreshFinancialYear()), 'l\'année se clôture : '.json_encode($fw->get()));

	}

	/** Entièrement validés, les mêmes groupes avertissent, et la clôture passe. */
	public function testValidatedGroupsDoNotRefuseTheClosing(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->createCompensatedGroups();

		\journal\OperationLib::setNumbers($this->getFinancialYear());

		$this->assertLockedThenClosed('validés');

	}

	/** Entièrement repris par une déclaration de TVA, sans être validés : de même. */
	public function testDeclaredGroupsDoNotRefuseTheClosing(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->createCompensatedGroups();
		$this->declareOperations($this->getFinancialYear());

		$this->assertLockedThenClosed('déclarés');

	}

	/**
	 * Une seule ligne validée suffit à fermer la modification et la suppression du groupe : la structure ne peut plus le
	 * compléter, il ne bloque pas.
	 */
	public function testPartiallyLockedGroupCannotBeCompleted(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$hash = $this->createGroup([[self::ACCOUNT_CHARGE, 100.0], [self::ACCOUNT_SUPPLIER, -98.0]]);

		$fw = $this->updateGroup(\journal\OperationLib::getByHash($hash), 100.0);
		$this->assertTrue($fw->ok(), 'contrôle du décor, modifiable, le groupe se complète : '.json_encode($fw->get()));

		$fw = $this->updateGroup(\journal\OperationLib::getByHash($hash), 98.0);
		$this->assertTrue($fw->has('Operation::allocate.unbalanced'), 'contrôle du décor, équilibré, il ne se déséquilibre plus par la saisie');

		// Sans la validation : elle fige une période, et ce cas ne fige qu'une ligne d'une même pièce
		$eOperationLocked = \journal\OperationLib::getByHash($hash)->first();
		\journal\Operation::model()->whereId($eOperationLocked['id'])->update(['number' => 1]);

		$this->assertEquals(1, \journal\OperationLib::getByHash($hash)->find(fn(\journal\Operation $eOperation) => $eOperation->getWriteRefusal() !== NULL)->count(), 'une seule ligne est figée');

		$fw = $this->updateGroup(\journal\OperationLib::getByHash($hash), 100.0);
		$this->assertTrue($fw->has('Operation::notUpdatable'), 'la modification du groupe est refusée');

		try {
			\journal\OperationLib::deleteByHash($hash);
			$this->assertFail('sa suppression est refusée');
		} catch(\NotExpectedAction) {
			$this->assertEquals(2, \journal\OperationLib::getByHash($hash)->count(), 'sa suppression est refusée, ses deux lignes restent');
		}

		$check = $this->getUnbalancedCheck();
		$this->assertEquals([ClosingLib::STATUS_WATCH, 1], [$check['status'], count($check['hashesLocked'])], 'le groupe est à vérifier, il ne bloque pas');

	}

	/** Un groupe figé qui fausse l'exercice entier : la balance garde seule le refus. */
	public function testLockedGroupLeavesTheBalanceRefuse(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->createGroup([[self::ACCOUNT_CHARGE, 100.0], [self::ACCOUNT_SUPPLIER, -98.0]]);

		\journal\OperationLib::setNumbers($this->getFinancialYear());

		$checks = $this->getChecks();

		$this->assertEquals(ClosingLib::STATUS_WATCH, $checks['unbalancedOperations']['status'], 'le groupe est à vérifier');
		$this->assertEquals(ClosingLib::STATUS_BLOCKING, $checks['balance']['status'], 'la balance bloque');

		$fw = new \FailWatch();

		$this->assertFalse(ClosingLib::closeFinancialYear($this->eStructure, $this->getFreshFinancialYear()), 'la clôture est refusée');
		$this->assertTrue($fw->has('FinancialYear::notClosedBalance'), 'refusée pour la balance');
		$this->assertFalse($fw->has('FinancialYear::notClosedUnbalancedOperations'), 'et non pour le groupe');

	}

	/** Un groupe figé et un groupe modifiable : seul le second se compte à corriger, le texte dit les deux. */
	public function testLockedGroupIsToldBesideTheWritableOne(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->createGroup([[self::ACCOUNT_CHARGE, 100.0]]);
		\journal\OperationLib::setNumbers($this->getFinancialYear());

		$eFinancialYear = $this->getFinancialYear();
		$titleLocked = FinancialYearUi::getCheckTitle($this->getUnbalancedCheck(), $eFinancialYear);
		$detailLocked = FinancialYearUi::getCheckDetail($this->getUnbalancedCheck(), $eFinancialYear);

		$this->createGroup([[self::ACCOUNT_CHARGE, 30.0]]);

		$check = $this->getUnbalancedCheck();

		$this->assertEquals([ClosingLib::STATUS_BLOCKING, 1, 1], [$check['status'], $check['count'], count($check['hashesLocked'])], 'un groupe à corriger, un groupe figé');
		$this->assertDiffer($titleLocked, FinancialYearUi::getCheckTitle($check, $eFinancialYear), 'le titre d\'un groupe figé ne demande pas de le corriger');
		$this->assertDiffer($detailLocked, FinancialYearUi::getCheckDetail($check, $eFinancialYear), 'le détail non plus');
		$this->assertFalse(str_contains(FinancialYearUi::getCheckDetail($check, $eFinancialYear), s("J'ai vérifié")), 'un point qui bloque n\'a pas de coche');

	}

	/**
	 * Le détail suit la balance : équilibrée, une autre écriture compense et se retrouve ; fausse, rien ne compense, et
	 * le rattachement bancaire se propose en trésorerie, jamais à l'engagement où il est fermé.
	 */
	public function testLockedDetailFollowsTheBalance(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->createGroup([[self::ACCOUNT_CHARGE, 100.0]]);
		\journal\OperationLib::setNumbers($this->getFinancialYear());

		$isCashOffered = fn(array $check, string $accountingType): bool => $this->getDetail($check, $accountingType) !== $this->getDetail($check, FinancialYear::ACCRUAL);
		$isCompensationSearched = fn(array $check, string $accountingType): bool => str_contains($this->getDetail($check, $accountingType), s("J'ai vérifié"));

		$check = $this->getUnbalancedCheck();
		$this->assertFalse($check['isBalanced'], 'contrôle du décor, la balance est fausse');

		foreach([FinancialYear::CASH, FinancialYear::ACCRUAL] as $accountingType) {
			$this->assertFalse($isCompensationSearched($check, $accountingType), $accountingType.', balance fausse : aucune écriture à retrouver');
		}

		$this->assertTrue($isCashOffered($check, FinancialYear::CASH), 'balance fausse : la trésorerie propose le rattachement, l\'engagement non');

		// L'engagement n'a que l'état : ni rattachement ni opération bancaire
		$this->assertFalse(str_contains($this->getDetail($check, FinancialYear::ACCRUAL), 'bancaire'), 'à l\'engagement, aucun geste bancaire');

		$this->createGroup([[self::ACCOUNT_SUPPLIER, -100.0]]);
		\journal\OperationLib::setNumbers($this->getFinancialYear());

		$check = $this->getUnbalancedCheck();
		$this->assertTrue($check['isBalanced'], 'contrôle du décor, la balance est juste');

		foreach([FinancialYear::CASH, FinancialYear::ACCRUAL] as $accountingType) {
			$this->assertTrue($isCompensationSearched($check, $accountingType), $accountingType.', balance juste : l\'écriture qui compense se retrouve puis se coche');
		}

		$this->assertFalse($isCashOffered($check, FinancialYear::CASH), 'balance juste : un rattachement la fausserait, il ne se propose pas');

	}

	/** Un groupe figé se dit « modifier » et non « corriger » : la trésorerie le corrige encore par la banque. */
	public function testLockedGroupIsNotSaidUncorrectable(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->createGroup([[self::ACCOUNT_CHARGE, 100.0]]);
		\journal\OperationLib::setNumbers($this->getFinancialYear());

		$texts = [];

		$check = $this->getUnbalancedCheck();
		$texts['titre'] = FinancialYearUi::getCheckTitle($check, $this->getFinancialYear());
		$texts['détail'] = $this->getDetail($check, FinancialYear::CASH);

		$this->createGroup([[self::ACCOUNT_CHARGE, 30.0]]);
		$texts['détail à côté d\'un groupe modifiable'] = $this->getDetail($this->getUnbalancedCheck(), FinancialYear::CASH);

		foreach($texts as $label => $text) {
			$this->assertTrue(str_contains($text, 'ne pouvez plus modifier'), $label.' : le groupe ne se modifie plus');
			$this->assertFalse(str_contains($text, 'plus corriger'), $label.' : il n\'est pas dit incorrigible');
			$this->assertFalse(str_contains($text, 'Vous pouvez clôturer'), $label.' : la clôture n\'est pas promise, d\'autres points peuvent la refuser');
		}

	}

	/** « J'ai vérifié » tient sur les mêmes groupes et retombe sur d'autres, même en même nombre. */
	public function testCheckFallsWhenTheGroupsChange(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$hashes = [$this->createGroup([[self::ACCOUNT_CHARGE, 100.0]]), $this->createGroup([[self::ACCOUNT_SUPPLIER, -100.0]])];
		\journal\OperationLib::setNumbers($this->getFinancialYear());

		$signature = ClosingLib::getCheckSignature($this->getUnbalancedCheck());

		CheckLib::verify($this->getFinancialYear(), 'unbalancedOperations', $signature);

		$getChecked = fn(): array => ClosingLib::withCheck($this->getUnbalancedCheck(), CheckLib::getByFinancialYear($this->getFinancialYear()));

		$this->assertTrue($getChecked()['checked'] !== NULL and $getChecked()['checkedChanged'] === FALSE, 'les mêmes groupes : la coche tient, relue de la base');

		// Sans les gestes du produit : un groupe validé ne se retire pas, et ce cas n'éprouve que l'autre liste
		\journal\Operation::model()->whereHash('IN', $hashes)->delete();

		$this->createGroup([[self::ACCOUNT_CHARGE, 100.0]]);
		$this->createGroup([[self::ACCOUNT_SUPPLIER, -100.0]]);
		\journal\OperationLib::setNumbers($this->getFinancialYear());

		$this->assertEquals(2, $this->getUnbalancedCheck()['count'], 'contrôle du décor, autant de groupes');
		$this->assertTrue($getChecked()['checkedChanged'], 'deux autres groupes : la coche retombe');

	}

	/**
	 * En trésorerie, une vente reprise par une déclaration de TVA sans son encaissement se complète encore, par le
	 * rattachement de l'opération bancaire : c'est le geste que le texte du point propose.
	 */
	public function testDeclaredSaleIsCompletedByItsCashflow(): void {

		if($this->requireDecor() === FALSE or $this->requireAccount(self::ACCOUNT_SALES) === FALSE or $this->requireAccount(self::ACCOUNT_VAT) === FALSE) {
			return;
		}

		$this->requalifyAsCash();

		$hash = $this->createGroup([[self::ACCOUNT_SALES, -100.0], [self::ACCOUNT_VAT, -5.5]], hashLetter: \journal\JournalSetting::HASH_LETTER_IMPORT_SELLING);
		$this->declareOperations($this->getFinancialYear());

		$this->assertEquals(ClosingLib::STATUS_WATCH, $this->getUnbalancedCheck()['status'], 'la vente déclarée est à vérifier');

		$cOperation = \journal\OperationLib::getOperationsForAttach(\journal\OperationLib::getByHash($hash)->getIds());

		$this->assertTrue($cOperation->first()->acceptAttachCashflow(), 'le rattachement est proposé');

		$eCashflow = $this->createBankCashflow(\bank\Cashflow::CREDIT, 105.5, 'Encaissement du décor');

		$fw = new \FailWatch();

		\journal\OperationLib::validateAttach(new \Collection([$eCashflow]), $cOperation);
		$this->assertTrue($fw->ok(), 'le rattachement est accepté : '.json_encode($fw->get()));

		\bank\CashflowLib::attach($eCashflow, $cOperation, new \thirdParty\ThirdParty());

		$checks = $this->getChecks();

		$this->assertEquals(ClosingLib::STATUS_OK, $checks['unbalancedOperations']['status'], 'le groupe est équilibré');
		$this->assertEquals(ClosingLib::STATUS_OK, $checks['balance']['status'], 'l\'exercice aussi');

	}

	/** Redevable au premier jour et plus au dernier : la TVA de la période reste à solder, le point s'affiche. */
	public function testVatPointFollowsBothEndsOfTheYear(): void {

		if($this->requireDecor() === FALSE or $this->requireAccount(self::ACCOUNT_VAT) === FALSE) {
			return;
		}

		$this->createGroup([[self::ACCOUNT_CHARGE, 5.5], [self::ACCOUNT_VAT, -5.5]]);

		foreach([
			'redevable au début, plus à la fin' => [['2026-01-01' => TRUE, '2026-07-01' => FALSE], TRUE],
			'jamais redevable' => [['2026-01-01' => FALSE], FALSE],
		] as $label => [$history, $isShown]) {

			\structure\ConfigurationHistory::model()->whereStructure($this->eStructure)->delete();

			foreach($history as $effectiveAt => $hasVat) {

				// Sans build() : le cas ne pose que l'historique, sans le réglage du jour que le formulaire changerait aussi
				$eConfigurationHistory = new \structure\ConfigurationHistory([
					'structure' => $this->eStructure,
					'field' => 'hasVat',
					'value' => ['hasVat' => $hasVat],
					'effectiveAt' => $effectiveAt,
				]);

				\structure\ConfigurationHistory::model()->insert($eConfigurationHistory);

			}

			$this->assertEquals($isShown, isset($this->getChecks()['vat']), $label.' : le point de la TVA '.($isShown ? 's\'affiche' : 'ne s\'affiche pas'));

		}

	}

	private function assertLockedThenClosed(string $label): void {

		$check = $this->getUnbalancedCheck();

		$this->assertEquals([ClosingLib::STATUS_WATCH, 2, 2], [$check['status'], $check['count'], count($check['hashesLocked'])], $label.', les deux groupes sont à vérifier');
		$this->assertTrue($check['url'] !== NULL, $label.', le lien vers le livre-journal reste');

		$fw = new \FailWatch();

		$this->assertTrue(ClosingLib::closeFinancialYear($this->eStructure, $this->getFreshFinancialYear()), $label.', la clôture passe : '.json_encode($fw->get()));
		$this->assertTrue($this->getFreshFinancialYear()->isClosed(), $label.', l\'exercice est clôturé');

	}

	/** Une charge et son règlement saisis sous deux groupes : chacun est déséquilibré, l'exercice ne l'est pas. */
	private function createCompensatedGroups(): void {

		$this->createGroup([[self::ACCOUNT_CHARGE, 60.0], [self::ACCOUNT_CHARGE, 40.0]]);
		$this->createGroup([[self::ACCOUNT_SUPPLIER, -100.0]]);

	}

	/** Les écritures de l'exercice rattachées à une déclaration, sans numéro. */
	private function declareOperations(FinancialYear $eFinancialYear): void {

		// Sans le dépôt : en comptabilité il valide ce qu'il rattache, et ce cas éprouve le rattachement seul
		\journal\Operation::model()
			->whereFinancialYear($eFinancialYear)
			->update(['vatDeclaration' => new \vat\Declaration(['id' => 999001])]);

	}

	/** Le montant du fournisseur posé par la saisie du livre-journal. */
	private function updateGroup(\Collection $cOperation, float $amountSupplier): \FailWatch {

		$input = ['financialYear' => $this->getFinancialYear()['id'], 'journalCode' => $this->getJournalCode(-1.0)['id'], 'hash' => $cOperation->first()['hash']];

		foreach($cOperation->getArrayCopy() as $eOperation) {

			$input['id'][] = $eOperation['id'];
			$input['date'][] = $eOperation['date'];
			$input['accountNumber'][] = $eOperation['accountNumber'];
			$input['accountLabel'][] = $eOperation['accountLabel'];
			$input['description'][] = $eOperation['description'];
			$input['type'][] = $eOperation['type'];
			$input['amount'][] = ($eOperation['type'] === \journal\Operation::CREDIT) ? $amountSupplier : $eOperation['amount'];
			$input['vatValue'][] = 0.0;

		}

		$fw = new \FailWatch();

		\journal\OperationLib::prepareOperations($this->eStructure, $input, 'update', manualFrom: \journal\CashReceiptsBookLib::FROM_JOURNAL);

		return $fw;

	}

	/** Un groupe d'écritures daté du jour, une ligne par compte et montant (débit positif, crédit négatif). */
	private function createGroup(array $lines, string $hashLetter = \journal\JournalSetting::HASH_LETTER_WRITE): string {

		$hash = \journal\OperationLib::generateHash($hashLetter);
		$cOperation = new \Collection();

		foreach($lines as [$account, $amount]) {

			$cOperation->append(new \journal\Operation([
				'financialYear' => $this->getFinancialYear(),
				'hash' => $hash,
				'journalCode' => $this->getJournalCode(-1.0),
				'accountNumber' => $account,
				'accountLabel' => \account\AccountLabelLib::pad($account),
				'thirdParty' => new \thirdParty\ThirdParty(),
				'date' => \Clock::date(),
				'paymentDate' => NULL,
				'description' => 'Écriture du décor',
				'document' => 'PIECE-'.uniqid(),
				'amount' => abs($amount),
				'type' => ($amount > 0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT,
				'vatRate' => 0.0,
			]));

		}

		// Sans build() : la saisie refuse un groupe déséquilibré, et c'est ce groupe que le cas éprouve.
		\journal\OperationLib::createCollection($cOperation);

		return $hash;

	}

	private function getDetail(array $check, string $accountingType): string {

		$eFinancialYear = $this->getFreshFinancialYear();
		$eFinancialYear['accountingType'] = $accountingType;

		return FinancialYearUi::getCheckDetail($check, $eFinancialYear);

	}

	private function getUnbalancedCheck(): array {

		return $this->getChecks()['unbalancedOperations'];

	}

	private function getChecks(string $accountingMode = FinancialYear::ACCOUNTING): array {

		$eFinancialYear = $this->getFreshFinancialYear();
		$eFinancialYear['accountingMode'] = $accountingMode;

		$checks = [];

		foreach(ClosingLib::getChecks($this->eStructure, $eFinancialYear, ClosingLib::getChecksData($this->eStructure, $eFinancialYear)) as $check) {
			$checks[$check['key']] = $check;
		}

		return $checks;

	}

	private function getFreshFinancialYear(): FinancialYear {

		return clone FinancialYearLib::getById($this->getFinancialYear()['id']);

	}

	private function getLabel(string $accountingMode, bool $hasVat): string {

		return $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').' : ';

	}

	private function requireDecor(): bool {

		return (
			$this->requireAccount(\account\AccountSetting::BANK_ACCOUNT_CLASS) and
			$this->requireAccount(self::ACCOUNT_CHARGE) and
			$this->requireAccount(self::ACCOUNT_SUPPLIER) and
			$this->assertTrue($this->getJournalCode(-1.0)->notEmpty(), 'la structure '.static::STRUCTURE.' porte le journal des achats') and
			$this->assertEquals(0, \journal\OperationLib::countByFinancialYear($this->getFinancialYear()), 'l\'exercice du décor ne porte aucune écriture')
		);

	}

}
?>
