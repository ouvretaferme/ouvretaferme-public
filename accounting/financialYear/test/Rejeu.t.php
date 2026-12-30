<?php
namespace financialYear;

/**
 * La logique de comparaison et de classement du rejeu (RejeuLib) : ce qui fait un écart, ce qui le dit
 * voulu, et ce qui ne doit jamais en faire un. Ces fonctions ne lisent pas la base : le test les prend en
 * mémoire, sur des cas qu'aucune structure de dev ne présente forcément.
 *
 * L'attendu du bilan d'entrée passe par EntryBalanceLib::applyCorrections(), qui lit le plan comptable : ses
 * cas montent leur ouverture sur F5, comme EntryBalance, dans la transaction du harnais.
 *
 * Lancement : dev/test package=financialYear file=Rejeu
 */
class RejeuTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	private function operation(string $accountLabel, string $type, float $amount): \journal\Operation {
		return new \journal\Operation(['accountLabel' => $accountLabel, 'type' => $type, 'amount' => $amount]);
	}

	public function testSumByAccount(): void {

		$cOperation = new \Collection([
			$this->operation('41100000', \journal\Operation::DEBIT, 100.10),
			$this->operation('41100000', \journal\Operation::CREDIT, 30.05),
			$this->operation('51200000', \journal\Operation::CREDIT, 70.05),
		]);

		$sums = RejeuLib::sumByAccount($cOperation);

		$this->assertEquals(-70.05, $sums['41100000'], 'le débit compte en négatif, le crédit en positif, au centime');
		$this->assertEquals(70.05, $sums['51200000'], 'un compte au seul crédit');

	}

	public function testCompareAmounts(): void {

		$this->assertEquals([], RejeuLib::compareAmounts(['411' => 10.0], ['411' => 10.004]), 'moins d\'un demi-centime ne fait pas un écart');
		$this->assertEquals([['key' => '411', 'expected' => 10.0, 'base' => 10.01]], RejeuLib::compareAmounts(['411' => 10.0], ['411' => 10.01]), 'un centime fait un écart : aucune tolérance sur une écriture');
		$this->assertEquals([['key' => '512', 'expected' => 0.0, 'base' => 5.0]], RejeuLib::compareAmounts([], ['512' => 5.0]), 'un compte absent de l\'attendu vaut zéro');
		$this->assertEquals([['key' => '512', 'expected' => 5.0, 'base' => 0.0]], RejeuLib::compareAmounts(['512' => 5.0], []), 'un compte absent de la base vaut zéro');
		$this->assertEquals([], RejeuLib::compareAmounts(['512' => 0.0], []), 'un solde nul absent de l\'autre côté ne fait pas d\'écart');

		$gaps = RejeuLib::compareAmounts([10800000 => 1.0, '12900000' => 2.0], ['10800000' => 1.0]);
		$this->assertEquals(['12900000'], array_column($gaps, 'key'), 'une clé numérique et la même en chaîne se comparent ensemble');

	}

	/**
	 * Un exercice clos dont la clôture a doté le dérogatoire au 687 nu et repris au 7876, comptes que le produit écrivait
	 * avant le 68725 et le 78725 (PCG, art. 1221-68 et 1222-78) : la simulation d'aujourd'hui écrit les comptes propres,
	 * le journal garde les anciens, et le rejeu ne doit y voir aucun écart. Un 6871, amortissement exceptionnel, garde
	 * son compte.
	 */
	public function testExcessAccountsWrittenBeforeTheirOwnAccounts(): void {

		$base = RejeuLib::sumByAccount(new \Collection([
			$this->operation('68700000', \journal\Operation::DEBIT, 93.33),
			$this->operation('14500000', \journal\Operation::CREDIT, 93.33),
			$this->operation('14500000', \journal\Operation::DEBIT, 40.0),
			$this->operation('78760000', \journal\Operation::CREDIT, 40.0),
			$this->operation('68710000', \journal\Operation::DEBIT, 12.0),
		]));

		$expected = RejeuLib::sumByAccount(new \Collection([
			$this->operation('68725000', \journal\Operation::DEBIT, 93.33),
			$this->operation('14500000', \journal\Operation::CREDIT, 93.33),
			$this->operation('14500000', \journal\Operation::DEBIT, 40.0),
			$this->operation('78725000', \journal\Operation::CREDIT, 40.0),
			$this->operation('68710000', \journal\Operation::DEBIT, 12.0),
		]));

		$this->assertEquals(4, count(RejeuLib::compareAmounts($expected, $base)), 'sans le rangement, les anciens comptes font quatre écarts');
		$this->assertEquals([], RejeuLib::compareAmounts(RejeuLib::mergeExcessAccounts($expected), RejeuLib::mergeExcessAccounts($base)), 'le 687 nu se range sous le 68725, le 7876 sous le 78725');
		$this->assertEquals(
			['68725000' => -93.33, '14500000' => 53.33, '78725000' => 40.0, '68710000' => -12.0],
			RejeuLib::mergeExcessAccounts($base),
			'le 6871 et le 145 gardent leur compte'
		);

		$gaps = RejeuLib::compareAmounts(RejeuLib::mergeExcessAccounts($expected), RejeuLib::mergeExcessAccounts(['68700000' => -90.0, '78760000' => 40.0]));
		$this->assertEquals(['14500000', '68710000', '68725000'], array_column($gaps, 'key'), 'une dotation au 687 nu qui diffère de la simulation reste un écart');

	}

	public function testCompareLines(): void {

		$this->assertEquals(['lines' => 0, 'first' => NULL, 'firstBody' => NULL, 'countExpected' => 2, 'countBase' => 2], RejeuLib::compareLines("a\nb", "a\r\nb"), 'les fins de ligne ne comptent pas');

		$lines = RejeuLib::compareLines("a\nb\nc", "a\nx\nc\nd");
		$this->assertEquals(2, $lines['lines'], 'une ligne changée et une ligne en plus');
		$this->assertEquals(2, $lines['first'], 'la première ligne qui diffère, comptée depuis 1');

		$lines = RejeuLib::compareLines("A\nb\nc", "a\nb\nx");
		$this->assertEquals(1, $lines['first'], 'l\'en-tête diffère');
		$this->assertEquals(3, $lines['firstBody'], 'l\'écart plus bas reste visible derrière un en-tête changé');
		$this->assertEquals(NULL, RejeuLib::compareLines("A\nb", "a\nb")['firstBody'], 'un en-tête seul changé ne laisse rien après lui');

	}

	public function testBalanceTakeover(): void {

		$this->assertTrue(RejeuLib::isBalanceTakeover(TRUE, 'a1b2c3d4e5f6a7b8c9e'), 'une ligne d\'à-nouveau en est, quel que soit son hash');
		$this->assertTrue(RejeuLib::isBalanceTakeover(FALSE, 'a1b2c3d4e5f6a7b8c9n'), 'la ligne de résultat du groupe des à-nouveaux en est');
		$this->assertFalse(RejeuLib::isBalanceTakeover(FALSE, 'a1b2c3d4e5f6a7b8crn'), 'l\'affectation n\'en est pas');
		$this->assertFalse(RejeuLib::isBalanceTakeover(FALSE, 'a1b2c3d4e5f6a7b8cpn'), 'une extourne n\'en est pas');
		$this->assertFalse(RejeuLib::isBalanceTakeover(FALSE, 'a1b2c3d4e5f6a7b8c9i'), 'une dotation n\'en est pas');

	}

	public function testNumberBeforeOpening(): void {

		$this->assertEquals(NULL, RejeuLib::getNumberBeforeOpening([
			['number' => 1, 'isOpening' => TRUE],
			['number' => 2, 'isOpening' => TRUE],
			['number' => 3, 'isOpening' => FALSE],
		]), 'la reprise porte les premiers numéros');

		$this->assertEquals(2, RejeuLib::getNumberBeforeOpening([
			['number' => 1, 'isOpening' => TRUE],
			['number' => 2, 'isOpening' => FALSE],
			['number' => 3, 'isOpening' => TRUE],
		]), 'une écriture glissée avant la dernière ligne de reprise');

		$this->assertEquals(NULL, RejeuLib::getNumberBeforeOpening([
			['number' => NULL, 'isOpening' => FALSE],
			['number' => 1, 'isOpening' => TRUE],
		]), 'une ligne sans numéro est hors du contrôle');

		$this->assertEquals(NULL, RejeuLib::getNumberBeforeOpening([
			['number' => 1, 'isOpening' => FALSE],
		]), 'sans reprise, rien à juger');

	}

	public function testFlatten(): void {

		$values = RejeuLib::flatten(['actif' => ['213' => 10, 'total' => 12.345, 'label' => 'texte'], 'Dupont & fils' => 3]);

		$this->assertEquals(10.0, $values['actif.213'], 'une feuille numérique sous son chemin');
		$this->assertEquals(12.35, $values['actif.total'], 'arrondie au centime');
		$this->assertFalse(isset($values['actif.label']), 'une feuille de texte ne se garde pas');
		$this->assertEquals(['actif.213', 'actif.total', '#'.substr(hash('sha256', 'Dupont & fils'), 0, 8)], array_keys($values), 'une clé qui n\'est pas un identifiant de code se remplace par son empreinte');

	}

	public function testComparePhoto(): void {

		$before = ['fingerprint' => 'x', 'values' => ['bilan.a' => 10.0]];

		$this->assertEquals(['moved' => FALSE, 'gaps' => []], RejeuLib::comparePhoto($before, $before), 'même donnée, même chiffre');

		$comparison = RejeuLib::comparePhoto($before, ['fingerprint' => 'x', 'values' => ['bilan.a' => 11.0]]);
		$this->assertEquals(FALSE, $comparison['moved'], 'donnée inchangée');
		$this->assertEquals([['key' => 'bilan.a', 'expected' => 11.0, 'base' => 10.0]], $comparison['gaps'], 'chiffre changé sur une donnée inchangée : alerte, le jour contre la veille');

		$this->assertEquals(['moved' => TRUE, 'gaps' => []], RejeuLib::comparePhoto($before, ['fingerprint' => 'y', 'values' => ['bilan.a' => 11.0]]), 'donnée bougée : pas d\'alerte, la photo se remplace');

		$beforeThirdParties = ['thirdParties' => 'a'] + $before;
		$after = ['fingerprint' => 'x', 'values' => ['bilan.a' => 11.0]];

		$this->assertEquals(['moved' => TRUE, 'gaps' => []], RejeuLib::comparePhoto($beforeThirdParties, ['thirdParties' => 'b'] + $after), 'un tiers changé, tout le reste égal : donnée bougée');
		$this->assertEquals(1, count(RejeuLib::comparePhoto($beforeThirdParties, ['thirdParties' => 'a'] + $after)['gaps']), 'tiers inchangés : le chiffre changé alerte');

		$comparison = RejeuLib::comparePhoto($before, ['thirdParties' => 'b'] + $after);
		$this->assertFalse($comparison['moved'], 'une photo sans empreinte des tiers ne passe pas en donnée bougée');
		$this->assertEquals(1, count($comparison['gaps']), 'et son chiffre changé alerte encore');

	}

	/**
	 * Un tiers changé sans que la date de modification de l'écriture bouge, comme le fait la correction d'une
	 * reprise : l'empreinte des tiers le voit, l'autre non.
	 */
	public function testThirdPartyFingerprint(): void {

		[$eFinancialYear, $eFinancialYearNext] = $this->stageSigGrant(1986);

		$eOperationCustomer = $this->stageThirdPartyOperation($eFinancialYear, '41100000');
		$eOperationBank = $this->stageThirdPartyOperation($eFinancialYear, '51200000');
		$eOperationNext = $this->stageThirdPartyOperation($eFinancialYearNext, '40100000');

		$fingerprint = RejeuLib::getFingerprint($eFinancialYear);
		$thirdParties = RejeuLib::getThirdPartyFingerprint($eFinancialYear);
		$thirdPartiesNext = RejeuLib::getThirdPartyFingerprint($eFinancialYearNext);

		$this->assertEquals($thirdParties, RejeuLib::getThirdPartyFingerprint($eFinancialYear), 'la même donnée rend la même empreinte');

		$this->changeThirdParty($eOperationBank, new \thirdParty\ThirdParty(['id' => 990002]));
		$this->assertEquals($thirdParties, RejeuLib::getThirdPartyFingerprint($eFinancialYear), 'le tiers d\'un compte de banque, que le bilan ne lit pas, ne compte pas');

		$this->changeThirdParty($eOperationNext, new \thirdParty\ThirdParty());
		$this->assertEquals($thirdParties, RejeuLib::getThirdPartyFingerprint($eFinancialYear), 'ni celui d\'un exercice qui suit');
		$this->assertTrue($thirdPartiesNext !== RejeuLib::getThirdPartyFingerprint($eFinancialYearNext), 'un tiers retiré d\'un compte fournisseur se voit dans son exercice');

		$thirdPartiesNext = RejeuLib::getThirdPartyFingerprint($eFinancialYearNext);

		$this->changeThirdParty($eOperationCustomer, new \thirdParty\ThirdParty(['id' => 990002]));
		$this->assertTrue($thirdParties !== RejeuLib::getThirdPartyFingerprint($eFinancialYear), 'un tiers remplacé par un autre se voit');
		$this->assertTrue($thirdPartiesNext !== RejeuLib::getThirdPartyFingerprint($eFinancialYearNext), 'et dans l\'exercice qui suit, où son solde se reporte');

		$this->assertEquals($fingerprint, RejeuLib::getFingerprint($eFinancialYear), 'décor : l\'autre empreinte ne voit aucun de ces changements');

	}

	// Sans build() : seuls comptent le compte, le tiers et une date de modification antérieure au changement de tiers
	private function stageThirdPartyOperation(FinancialYear $eFinancialYear, string $accountLabel): \journal\Operation {

		$eOperation = new \journal\Operation([
			'financialYear' => $eFinancialYear,
			'accountNumber' => substr($accountLabel, 0, 3),
			'accountLabel' => $accountLabel,
			'thirdParty' => new \thirdParty\ThirdParty(['id' => 990001]),
			'date' => $eFinancialYear['endDate'],
			'occurredAt' => $eFinancialYear['endDate'],
			'description' => 'Décor rejeu',
			'type' => \journal\Operation::DEBIT,
			'amount' => 10.00,
			'createdAt' => '2026-06-01 00:00:00',
			'updatedAt' => '2026-06-01 00:00:00',
		]);

		\journal\Operation::model()->insert($eOperation);

		return $eOperation;

	}

	// Par le Lib, comme la correction d'une reprise (RepriseLib::tiersBalance())
	private function changeThirdParty(\journal\Operation $eOperation, \thirdParty\ThirdParty $eThirdParty): void {

		$eOperation['thirdParty'] = $eThirdParty;
		\journal\OperationLib::update($eOperation, ['thirdParty']);

		$this->assertEquals('2026-06-01 00:00:00', \journal\Operation::model()->select('updatedAt')->whereId($eOperation)->get()['updatedAt'], 'décor : changer le tiers ne touche pas la date de modification');

	}

	public function testClassify(): void {

		$rules = [
			['commit' => 'abc', 'date' => '2026-08-20', 'decision' => 'essai', 'check' => RejeuLib::RESULT, 'keys' => ['120', '129'], 'legalCategory' => NULL, 'accountingType' => NULL],
			['commit' => 'def', 'date' => '2026-10-01', 'decision' => 'essai', 'check' => RejeuLib::VAT, 'keys' => ['case.0979'], 'legalCategory' => NULL, 'accountingType' => FinancialYear::ACCRUAL],
		];

		$gap = ['check' => RejeuLib::RESULT, 'key' => '12900000', 'dataDate' => '2026-03-01 10:00:00', 'legalCategory' => NULL, 'accountingType' => FinancialYear::CASH];

		$this->assertEquals(['class' => RejeuLib::INTENDED, 'rule' => 0], RejeuLib::classify($gap, $rules), 'donnée antérieure au commit, sur un compte de l\'entrée : voulu');
		$this->assertEquals(['class' => RejeuLib::REGRESSION, 'rule' => NULL], RejeuLib::classify(['dataDate' => '2026-08-20 09:00:00'] + $gap, $rules), 'donnée du jour du commit : écrite par le nouveau code, régression présumée');
		$this->assertEquals(['class' => RejeuLib::REGRESSION, 'rule' => NULL], RejeuLib::classify(['dataDate' => '2026-09-01'] + $gap, $rules), 'donnée postérieure : régression présumée');
		$this->assertEquals(['class' => RejeuLib::REGRESSION, 'rule' => NULL], RejeuLib::classify(['key' => '10800000'] + $gap, $rules), 'compte hors de l\'entrée');
		$this->assertEquals(['class' => RejeuLib::REGRESSION, 'rule' => NULL], RejeuLib::classify(['check' => RejeuLib::OPENING] + $gap, $rules), 'autre contrôle');

		$gapVat = ['check' => RejeuLib::VAT, 'key' => 'case.0979.declaration3', 'dataDate' => '2026-09-01', 'legalCategory' => NULL, 'accountingType' => FinancialYear::CASH];
		$this->assertEquals(RejeuLib::REGRESSION, RejeuLib::classify($gapVat, $rules)['class'], 'une entrée bornée à l\'engagement ne couvre pas la trésorerie');
		$this->assertEquals(RejeuLib::INTENDED, RejeuLib::classify(['accountingType' => FinancialYear::ACCRUAL] + $gapVat, $rules)['class'], 'elle couvre l\'engagement');

		$this->assertEquals([1], RejeuLib::getStaleRules([0], $rules), 'une entrée qu\'aucun écart n\'a employée est périmée');
		$this->assertEquals([], RejeuLib::getStaleRules([0, 1], $rules), 'aucune quand toutes ont servi');

	}

	public function testClassifyWith(): void {

		$gap = ['check' => RejeuLib::OPENING, 'key' => '11900000', 'dataDate' => '2026-01-19 10:00:00', 'legalCategory' => NULL, 'accountingType' => NULL, 'facts' => ['allocatedOnRecord' => TRUE]];

		$this->assertEquals(['class' => RejeuLib::INTENDED, 'rule' => 0], RejeuLib::classifyWith($gap, RejeuLib::DATA_MOVED), 'un écart voulu reste voulu, même quand une écriture de N est postérieure à l\'ouverture');
		$this->assertEquals(['class' => RejeuLib::INTENDED, 'rule' => 0], RejeuLib::classifyWith($gap, RejeuLib::STATE), 'un écart voulu reste voulu sur une ouverture classée état');
		$this->assertEquals(['class' => RejeuLib::DATA_MOVED, 'rule' => NULL], RejeuLib::classifyWith(['key' => '21510000'] + $gap, RejeuLib::DATA_MOVED), 'hors des clés de l\'entrée, la donnée bougée remplace la régression présumée');
		$this->assertEquals(['class' => RejeuLib::REGRESSION, 'rule' => NULL], RejeuLib::classifyWith(['key' => '21510000'] + $gap, NULL), 'sans classe du contrôle, la régression présumée reste');

	}

	public function testPrintedKey(): void {

		$this->assertEquals('#'.substr(hash('sha256', 'sig.vente-marchandises'), 0, 8), RejeuLib::getPrintedKey(['check' => RejeuLib::PHOTO, 'key' => 'sig.vente-marchandises']), 'une clé de photo sort sous son empreinte');
		$this->assertEquals('12000000', RejeuLib::getPrintedKey(['check' => RejeuLib::OPENING, 'key' => '12000000']), 'un compte sort en clair');

	}

	public function testVersionSuffix(): void {

		$this->assertEquals(' version=3230 tete=3260', RejeuLib::getVersionSuffix(3230, 3260), 'une base sous la tête le dit en fin de ligne');
		$this->assertEquals(' version=3255 tete=3260', RejeuLib::getVersionSuffix(3255, 3260), 'une base en +5, dont un doNN est en cours ou abandonné, est en retard');
		$this->assertEquals('', RejeuLib::getVersionSuffix(3260, 3260), 'une base à la tête n\'ajoute rien');
		$this->assertEquals('', RejeuLib::getVersionSuffix(3265, 3260), 'une base au-delà de la tête n\'ajoute rien');
		$this->assertEquals('', RejeuLib::getVersionSuffix(NULL, 3260), 'une structure qui n\'a pas été lue n\'ajoute rien');

	}

	public function testDocumentMoved(): void {

		$unwritten = ['operations' => 0, 'assets' => 0, 'accounts' => 1, 'accountsWritten' => 0, 'accountsElsewhere' => 0];
		$written = ['operations' => 0, 'assets' => 0, 'accounts' => 1, 'accountsWritten' => 1, 'accountsElsewhere' => 0];
		$elsewhere = ['operations' => 0, 'assets' => 0, 'accounts' => 0, 'accountsWritten' => 0, 'accountsElsewhere' => 1];

		foreach([ArchiveSetting::BALANCE_SHEET, ArchiveSetting::OPENING, ArchiveSetting::CLOSING, ArchiveSetting::FEC, ArchiveSetting::JOURNAL, ArchiveSetting::BALANCE] as $kind) {
			$this->assertTrue(RejeuLib::isDocumentMoved($kind, $elsewhere), $kind.' lit un nom dans un autre plan');
		}

		foreach([ArchiveSetting::INCOME_STATEMENT, ArchiveSetting::SIG, ArchiveSetting::ACCOUNTING_PLAN, ArchiveSetting::ASSETS] as $kind) {
			$this->assertFalse(RejeuLib::isDocumentMoved($kind, $elsewhere), $kind.' n\'en lit aucun');
		}

		$this->assertFalse(RejeuLib::isDocumentMoved(ArchiveSetting::BALANCE, $unwritten), 'un compte créé sans écriture ne fait pas bouger la balance');
		$this->assertFalse(RejeuLib::isDocumentMoved(ArchiveSetting::FEC, $unwritten), 'ni le FEC');
		$this->assertTrue(RejeuLib::isDocumentMoved(ArchiveSetting::BALANCE, $written), 'un compte créé qu\'une écriture de l\'exercice emploie fait bouger la balance');
		$this->assertTrue(RejeuLib::isDocumentMoved(ArchiveSetting::ACCOUNTING_PLAN, $unwritten), 'le plan comptable liste chaque compte, écrit ou non');
		$this->assertTrue(RejeuLib::isDocumentMoved(ArchiveSetting::JOURNAL, ['operations' => 1, 'assets' => 0, 'accounts' => 0, 'accountsWritten' => 0, 'accountsElsewhere' => 0]), 'une écriture créée ou modifiée fait bouger le journal');
		$this->assertFalse(RejeuLib::isDocumentMoved(ArchiveSetting::ASSETS, $written), 'le registre des immobilisations ne lit que les fiches');

	}

	public function testKeyCovered(): void {

		$this->assertTrue(RejeuLib::isKeyCovered('10800000', '108'), 'un compte couvre ses sous-comptes');
		$this->assertTrue(RejeuLib::isKeyCovered('fec.ligne1', 'fec.ligne1'), 'une clé de document se couvre elle-même');
		$this->assertFalse(RejeuLib::isKeyCovered('fec.ligne13', 'fec.ligne1'), 'la ligne 1 ne couvre pas la ligne 13');
		$this->assertFalse(RejeuLib::isKeyCovered('fec.ligne1393', 'fec.ligne1'), 'ni la ligne 1393');
		$this->assertTrue(RejeuLib::isKeyCovered('fec.ligne1393', 'fec.ligne'), 'un préfixe de lettres couvre la clé qui le prolonge');
		$this->assertTrue(RejeuLib::isKeyCovered('case.0979.declaration3', 'case.0979'), 'une case couvre ses déclarations');
		$this->assertFalse(RejeuLib::isKeyCovered('case.09790.declaration3', 'case.0979'), 'et pas une autre case');

		$rules = [['commit' => 'abc', 'date' => '2026-11-18 22:24:21', 'decision' => 'essai', 'check' => RejeuLib::ARCHIVE, 'keys' => ['fec.ligne'], 'legalCategory' => NULL, 'accountingType' => NULL]];
		$gap = ['check' => RejeuLib::ARCHIVE, 'key' => 'fec.ligne21', 'dataDate' => '2026-11-18 17:05:47', 'legalCategory' => NULL, 'accountingType' => NULL];
		$this->assertEquals(RejeuLib::INTENDED, RejeuLib::classify($gap, $rules)['class'], 'une entrée datée à l\'heure couvre une donnée du matin du même jour');
		$this->assertEquals(RejeuLib::REGRESSION, RejeuLib::classify(['dataDate' => '2026-11-18 23:00:00'] + $gap, $rules)['class'], 'et pas celle du soir');
		$this->assertEquals(RejeuLib::REGRESSION, RejeuLib::classify(['check' => RejeuLib::ARCHIVE, 'key' => 'fec.ligne1393', 'dataDate' => '2026-08-23 21:56:17', 'legalCategory' => NULL, 'accountingType' => NULL], [RejeuLib::INTENDED_RULES[3]])['class'], 'un écart plus bas dans un FEC ancien n\'est pas couvert par l\'entrée de son en-tête');

	}

	/**
	 * L'entrée de 6a52f45b44, sur la liste réelle : une archive du matin du commit a été écrite par le code
	 * d'avant.
	 */
	public function testArchiveAccountNameRule(): void {

		$gap = ['check' => RejeuLib::ARCHIVE, 'key' => 'journal.ligne1392', 'expected' => 1500.0, 'base' => 1500.0, 'dataDate' => '2026-11-14 10:00:00', 'legalCategory' => NULL, 'accountingType' => FinancialYear::ACCRUAL, 'facts' => ['onlyAccountNames' => TRUE]];

		$classified = RejeuLib::classify($gap);
		$this->assertEquals(RejeuLib::INTENDED, $classified['class'], 'un journal archivé avant le commit : voulu');
		$this->assertEquals('6a52f45b444102a81ad5629011a62b5f59edbe72', RejeuLib::INTENDED_RULES[$classified['rule']]['commit'], 'couvert par l\'entrée du nom de compte lu dans le plan de l\'exercice');

		$classified = RejeuLib::classify(['key' => 'balance.ligne12', 'dataDate' => '2026-11-24 08:30:00'] + $gap);
		$this->assertEquals(RejeuLib::INTENDED, $classified['class'], 'une balance archivée le matin du commit, avant lui : voulu');
		$this->assertEquals('6a52f45b444102a81ad5629011a62b5f59edbe72', RejeuLib::INTENDED_RULES[$classified['rule']]['commit'], 'couverte par la même entrée');

		$this->assertEquals(RejeuLib::REGRESSION, RejeuLib::classify(['dataDate' => '2026-11-24 09:30:00'] + $gap)['class'], 'un journal archivé après le commit : régression présumée');
		$this->assertEquals(RejeuLib::REGRESSION, RejeuLib::classify(['key' => 'balance.ligne12', 'dataDate' => '2026-11-25'] + $gap)['class'], 'une balance archivée après le commit : régression présumée');
		$this->assertEquals(RejeuLib::REGRESSION, RejeuLib::classify(['key' => 'assets.ligne2'] + $gap, $this->getRulesOf('6a52f45b444102a81ad5629011a62b5f59edbe72'))['class'], 'le registre des immobilisations n\'est pas couvert');
		$this->assertEquals(RejeuLib::REGRESSION, RejeuLib::classify(['check' => RejeuLib::FEC] + $gap)['class'], 'ni la même clé sous un autre contrôle');

	}

	/**
	 * L'entrée de c8cf7cc2ae, sur la liste réelle. Elle est distincte de celle de 6a52f45b44 : un bilan archivé entre les deux commits est couvert par elle, et `balance.ligne` ne couvre pas `balance-sheet`, dont le nom commence pareil.
	 */
	public function testArchiveBalanceSheetNameRule(): void {

		$gap = ['check' => RejeuLib::ARCHIVE, 'key' => 'balance-sheet.ligne21', 'expected' => 1500.0, 'base' => 1500.0, 'dataDate' => '2026-11-14 10:00:00', 'legalCategory' => NULL, 'accountingType' => FinancialYear::ACCRUAL, 'facts' => ['namesFromYearPlan' => TRUE]];

		foreach(['balance-sheet.ligne21', 'opening.ligne21', 'closing.ligne4'] as $key) {

			$classified = RejeuLib::classify(['key' => $key] + $gap);
			$this->assertEquals(RejeuLib::INTENDED, $classified['class'], $key.' archivé avant le commit : voulu');
			$this->assertEquals('c8cf7cc2aecc871211b5d6805756576211f57d89', RejeuLib::INTENDED_RULES[$classified['rule']]['commit'], $key.' couvert par l\'entrée du nom de compte lu dans le plan de l\'exercice');

		}

		$classified = RejeuLib::classify(['dataDate' => '2026-11-24 11:00:00'] + $gap);
		$this->assertEquals(RejeuLib::INTENDED, $classified['class'], 'un bilan archivé entre les deux commits : voulu, par cette entrée et non par celle du journal et de la balance');
		$this->assertEquals('c8cf7cc2aecc871211b5d6805756576211f57d89', RejeuLib::INTENDED_RULES[$classified['rule']]['commit'], 'couvert par la même entrée');

		$classified = RejeuLib::classify(['key' => 'balance-sheet.ligne6', 'dataDate' => '2026-11-24 10:00:00'] + $gap);
		$this->assertEquals(RejeuLib::INTENDED, $classified['class'], 'le bilan de 10:00 archivé entre les deux commits : voulu, par cette entrée');
		$this->assertEquals('c8cf7cc2aecc871211b5d6805756576211f57d89', RejeuLib::INTENDED_RULES[$classified['rule']]['commit'], 'la règle est celle du bilan');

		$this->assertEquals(RejeuLib::REGRESSION, RejeuLib::classify(['dataDate' => '2026-11-24 11:30:00'] + $gap)['class'], 'un bilan archivé après le commit : régression présumée');
		$this->assertEquals(RejeuLib::REGRESSION, RejeuLib::classify(['key' => 'assets.ligne2'] + $gap, $this->getRulesOf('c8cf7cc2aecc871211b5d6805756576211f57d89'))['class'], 'le registre des immobilisations n\'est pas couvert');
		$this->assertEquals(RejeuLib::REGRESSION, RejeuLib::classify(['check' => RejeuLib::FEC] + $gap)['class'], 'ni la même clé sous un autre contrôle');

	}

	/**
	 * L'entrée de 09c9ad0e59, sur la liste réelle : un registre archivé avant le commit listait les fiches acquises après
	 * la clôture de son exercice. Le registre est le seul document archivé qu'elle couvre, et l'archive du soir du commit,
	 * après lui, reste contrôlée.
	 */
	public function testArchiveAssetsAcquiredAfterRule(): void {

		$gap = ['check' => RejeuLib::ARCHIVE, 'key' => 'assets.ligne2', 'expected' => 1.0, 'base' => 11.0, 'dataDate' => '2026-11-19', 'legalCategory' => NULL, 'accountingType' => NULL, 'facts' => ['onlyLostAfterClose' => TRUE]];

		$classified = RejeuLib::classify($gap);
		$this->assertEquals(RejeuLib::INTENDED, $classified['class'], 'un registre archivé avant le commit : voulu');
		$this->assertEquals('09c9ad0e595d8305fda0acfa27ce49c92404ec2f', RejeuLib::INTENDED_RULES[$classified['rule']]['commit'], 'couvert par l\'entrée du registre borné à la date d\'achat');

		$rules = $this->getRulesOf('09c9ad0e595d8305fda0acfa27ce49c92404ec2f');

		$this->assertEquals(RejeuLib::INTENDED, RejeuLib::classify(['dataDate' => '2026-12-02 21:00:00'] + $gap, $rules)['class'], 'un registre archivé le soir du commit, avant lui : voulu');
		$this->assertEquals(RejeuLib::REGRESSION, RejeuLib::classify(['dataDate' => '2026-12-02 23:00:00'] + $gap, $rules)['class'], 'un registre archivé après le commit : régression présumée');
		$this->assertEquals(RejeuLib::REGRESSION, RejeuLib::classify(['key' => 'journal.ligne2', 'dataDate' => '2026-11-30'] + $gap)['class'], 'le journal archivé n\'est pas couvert');
		$this->assertEquals(RejeuLib::REGRESSION, RejeuLib::classify(['check' => RejeuLib::AMORTIZATION] + $gap)['class'], 'ni la même clé sous un autre contrôle');

	}

	/**
	 * L'entrée de 917ccada7b, sur la liste réelle : l'en-tête du plan comptable archivé a changé, ses lignes non. Une
	 * ligne de plus ou de moins dans le plan reste une régression présumée, en-tête compris.
	 */
	public function testArchivePlanHeaderRule(): void {

		$rules = $this->getRulesOf('917ccada7b104edc931ba98ab8e7712404b63f6e');

		$gap = ['check' => RejeuLib::ARCHIVE, 'key' => 'accounting-plan.ligne1', 'expected' => 812.0, 'base' => 812.0, 'dataDate' => '2026-12-21 16:07:04', 'legalCategory' => NULL, 'accountingType' => NULL];

		$classified = RejeuLib::classify($gap);
		$this->assertEquals(RejeuLib::INTENDED, $classified['class'], 'un plan archivé l\'après-midi du commit, avant lui : voulu');
		$this->assertEquals('917ccada7b104edc931ba98ab8e7712404b63f6e', RejeuLib::INTENDED_RULES[$classified['rule']]['commit'], 'couvert par l\'entrée de l\'en-tête');

		$this->assertEquals(RejeuLib::REGRESSION, RejeuLib::classify(['base' => 811.0] + $gap, $rules)['class'], 'un plan qui n\'a plus le même nombre de lignes n\'est pas couvert');
		$this->assertEquals(RejeuLib::REGRESSION, RejeuLib::classify(['key' => 'accounting-plan.ligne12'] + $gap, $rules)['class'], 'ni une ligne plus bas');
		$this->assertEquals(RejeuLib::REGRESSION, RejeuLib::classify(['dataDate' => '2026-12-21 22:00:00'] + $gap, $rules)['class'], 'ni un plan archivé après le commit');

	}

	/**
	 * L'entrée de l'en-tête du compte de résultat : une archive plus ancienne dit « Charges » avant « Produits », pour les
	 * mêmes lignes. Seul cet en-tête passe en voulu, un montant changé plus bas reste une régression présumée.
	 */
	public function testArchiveIncomeStatementHeaderRule(): void {

		$title = new ArchiveDocumentUi()->getCsvHeader(ArchiveSetting::INCOME_STATEMENT, ['financialYear' => new FinancialYear(['startDate' => '2025-01-01', 'endDate' => '2025-12-31'])]);
		$line = ['706', 'Prestations', '500', '606', 'Achats', '120'];

		$new = trim(\util\CsvLib::toCsv([$title, $line]));
		$header = fn(array $cells) => trim(\util\CsvLib::toCsv([array_replace($title, $cells), $line]));
		$old = $header([1 => $title[4], 4 => $title[1]]);

		// Les clés que checkArchives() pose : l'en-tête à part, puis la première ligne du corps qui diffère
		$classify = function(string $regenerated, string $archived, string $date = '2026-12-23 20:00:00'): array {

			$lines = RejeuLib::compareLines($regenerated, $archived);
			$facts = RejeuLib::getArchiveFacts(ArchiveSetting::INCOME_STATEMENT, $regenerated, $archived, 1, '2025-12-31', $date, []);
			$keys = array_filter([($lines['first'] === 1) ? 1 : NULL, $lines['firstBody']]);
			$classes = [];

			foreach($keys as $number) {
				$classes['ligne'.$number] = RejeuLib::classify(['check' => RejeuLib::ARCHIVE, 'key' => 'income-statement.ligne'.$number, 'expected' => (float)$lines['countExpected'], 'base' => (float)$lines['countBase'], 'dataDate' => $date, 'legalCategory' => NULL, 'accountingType' => NULL, 'facts' => $facts])['class'];
			}

			return $classes;

		};

		$this->assertEquals(['ligne1' => RejeuLib::INTENDED], $classify($new, $old), 'les deux titres échangés sont voulus');
		$this->assertEquals(['ligne1' => RejeuLib::INTENDED, 'ligne2' => RejeuLib::REGRESSION], $classify(str_replace('120', '121', $new), $old), 'un montant changé sous un ancien en-tête reste une régression');
		$this->assertEquals(['ligne1' => RejeuLib::REGRESSION], $classify($new, $header([1 => 'Autre'])), 'un autre titre n\'est pas couvert');
		$this->assertEquals(['ligne1' => RejeuLib::REGRESSION], $classify($new, $header([1 => $title[4]])), 'ni deux fois le même titre');
		$this->assertEquals(['ligne1' => RejeuLib::REGRESSION], $classify($new, $header([1 => $title[4], 4 => $title[1], 0 => 'Autre'])), 'ni un échange accompagné d\'un autre changement');
		$this->assertEquals(['ligne1' => RejeuLib::REGRESSION, 'ligne3' => RejeuLib::REGRESSION], $classify($new."\n".explode("\n", $new)[1], $old), 'une ligne en plus n\'est pas couverte, en-tête compris');
		$this->assertEquals(['ligne1' => RejeuLib::REGRESSION], $classify($new, $old, '2026-12-23 21:00:00'), 'ni une archive postérieure au commit');

	}

	/**
	 * L'en-tête du registre archivé avant b559880c17 abrégeait « Diminution de valeur brute ». La régénération lui rend ce
	 * titre, et rien d'autre : une colonne renommée, un montant ou une ligne restent un écart, à leur place.
	 */
	public function testRegisterAsArchived(): void {

		$new = $this->getRegister([['21540000', 'Motoculteur', 1200.0, 0.0], ['21540000', 'Serre', 3400.0, 150.0]]);
		$old = str_replace('"Diminution de valeur brute"', '"Dimin. de val. brut."', $new, $count);

		$this->assertEquals(1, $count, 'le registre d\'aujourd\'hui porte le nouveau titre une fois');

		$compare = fn(string $regenerated, string $archived) => array_intersect_key(
			RejeuLib::compareLines(RejeuLib::getRegisterAsArchived($regenerated, $archived), $archived),
			['first' => TRUE, 'firstBody' => TRUE]
		);

		$this->assertEquals(['first' => NULL, 'firstBody' => NULL], $compare($new, $old), 'ancien titre archivé : aucun écart');
		$this->assertEquals($old, RejeuLib::getRegisterAsArchived($new, $old), 'et le document retrouvé est celui de l\'archive, empreinte comprise');
		$this->assertEquals($new, RejeuLib::getRegisterAsArchived($new, $new), 'nouveau titre archivé : le registre ne change pas');

		$renamed = str_replace('"VNC Fin"', '"VNC finale"', $new);

		$this->assertEquals(['first' => 1, 'firstBody' => NULL], $compare($renamed, $old), 'une autre colonne renommée en plus : signalée');
		$this->assertEquals(['first' => 1, 'firstBody' => NULL], $compare($renamed, $new), 'une autre colonne renommée à la place : signalée');

		// L'ancien titre archivé à une autre colonne n'est pas ce renommage
		$moved = strtr($old, ['"Dimin. de val. brut."' => '"VNC Fin"', '"VNC Fin"' => '"Dimin. de val. brut."']);
		$this->assertEquals(['first' => 1, 'firstBody' => NULL], $compare($new, $moved), 'deux colonnes interverties : signalées');
		$this->assertEquals($new, RejeuLib::getRegisterAsArchived($new, $moved), 'et le registre ne change pas');

		$other = str_replace('"Dimin. de val. brut."', '"Diminution"', $old);
		$this->assertEquals(['first' => 1, 'firstBody' => NULL], $compare($new, $other), 'cette colonne archivée sous un autre titre : signalée');

		$this->assertEquals(['first' => 3, 'firstBody' => 3], $compare(str_replace('3400', '3500', $new), $old), 'un montant changé : signalé à sa ligne');
		$this->assertEquals(['first' => 4, 'firstBody' => 4], $compare($new."\n".explode("\n", $new)[2], $old), 'une ligne en plus : signalée');

	}

	/** Un registre au format de l'archive, son en-tête lu où la génération le lit. */
	private function getRegister(array $assets): string {

		$titles = new ArchiveDocumentUi()->getCsvHeader(ArchiveSetting::ASSETS);
		$lines = [$titles];

		foreach($assets as [$class, $description, $value, $decrease]) {

			$line = array_fill(0, count($titles), 0);
			[$line[0], $line[1], $line[6], $line[10]] = [$class, $description, $value, $decrease];

			$lines[] = $line;

		}

		return trim(\util\CsvLib::toCsv($lines));

	}

	/**
	 * Une archive d'avant le correctif donne au sous-total exceptionnel les titres du financier : la régénération les lui
	 * rend, et rien d'autre. Une archive aux bons titres se compare telle quelle.
	 */
	public function testIncomeStatementAsArchived(): void {

		$new = "\"Total produits financiers\";10;\"Total charges financières\";5\n\"Total produits exceptionnels\";20;\"Total charges exceptionnelles\";7";
		$old = "\"Total produits financiers\";10;\"Total charges financières\";5\n\"Total produits financiers\";20;\"Total charges financières\";7";

		$this->assertEquals($old, RejeuLib::getIncomeStatementAsArchived($new, $old), 'une archive ancienne retrouve ses titres');
		$this->assertEquals($new, RejeuLib::getIncomeStatementAsArchived($new, $new), 'une archive aux bons titres garde les siens');
		$this->assertTrue(RejeuLib::getIncomeStatementAsArchived(str_replace(';20;', ';21;', $new), $old) !== $old, 'un montant changé reste un écart');

	}

	/** Les entrées d'un seul commit, pour éprouver une règle sans que celles qui la suivent couvrent le même écart. */
	private function getRulesOf(string $commit): array {

		return array_values(array_filter(RejeuLib::INTENDED_RULES, fn(array $rule) => $rule['commit'] === $commit));

	}

	public function testGrantEnd(): void {

		$eFinancialYear = new FinancialYear(['startDate' => '2025-01-01', 'endDate' => '2025-12-31']);

		$grant = fn(string $endDate, array $amortizations) => new \asset\Asset([
			'accountLabel' => '13100000',
			'value' => 7198.0,
			'endDate' => $endDate,
			'resumeDate' => NULL,
			'economicAmortization' => 0.0,
			'operations' => new \Collection([new \journal\Operation()]),
			'cAmortization' => new \Collection(array_map(fn($amortization) => new \asset\Amortization(['type' => \asset\Amortization::ECONOMIC, 'date' => $amortization[0], 'amount' => $amortization[1]]), $amortizations)),
		]);

		$this->assertEquals([], RejeuLib::sumByAccount(RejeuLib::getGrantEndOperations($eFinancialYear, $grant('2030-03-17', [['2025-12-31', 1131.69]]), FALSE)), 'une subvention en cours de reprise n\'est pas soldée');
		$this->assertEquals([], RejeuLib::sumByAccount(RejeuLib::getGrantEndOperations($eFinancialYear, $grant('2030-03-17', [['2025-12-31', 1131.69], ['2026-12-31', 6066.31]]), FALSE)), 'une reprise achevée sur un exercice suivant ne compte pas');

		$operations = RejeuLib::sumByAccount(RejeuLib::getGrantEndOperations($eFinancialYear, $grant('2025-06-30', [['2025-12-31', 1131.69]]), FALSE));
		$this->assertEquals(2, count($operations), 'une subvention dont la durée s\'achève est soldée');
		$this->assertEquals(0.0, round(array_sum($operations), 2), 'le 131 contre le 139, de sa valeur');

		$this->assertEquals([], RejeuLib::sumByAccount(RejeuLib::getGrantEndOperations($eFinancialYear, $grant('2025-06-30', [['2025-12-31', 1131.69]]), TRUE)), 'une subvention soldée sur un exercice antérieur ne l\'est pas une seconde fois');

	}

	/**
	 * Une ligne du FEC se lit comme deux nombres, Debit et Credit. Une reprise garde un crédit négatif du cabinet
	 * (-6816,36 en colonne Credit) : lu en accolant un signe, il valait zéro et le compte sortait en écart.
	 */
	public function testFecAmount(): void {

		$line = fn(string $debit, string $credit) => [11 => $debit, 12 => $credit];

		$this->assertEquals(-100.1, RejeuLib::getFecAmount($line('100,10', '')), 'un débit compte en négatif');
		$this->assertEquals(30.05, RejeuLib::getFecAmount($line('', '30,05')), 'un crédit compte en positif');
		$this->assertEquals(-6816.36, RejeuLib::getFecAmount($line('', '-6816,36')), 'un crédit négatif garde son signe');
		$this->assertEquals(45.66, RejeuLib::getFecAmount($line('-45,66', '')), 'un débit négatif aussi');
		$this->assertEquals(0.0, RejeuLib::getFecAmount($line('', '')), 'une ligne à zéro');

		$expected = [];

		foreach([$line('', '-6816,36'), $line('6816,36', ''), $line('', '500,00')] as $fecLine) {
			$expected['45500200'] = ($expected['45500200'] ?? 0.0) + RejeuLib::getFecAmount($fecLine);
		}

		$cOperation = new \Collection([
			$this->operation('45500200', \journal\Operation::CREDIT, -6816.36),
			$this->operation('45500200', \journal\Operation::DEBIT, 6816.36),
			$this->operation('45500200', \journal\Operation::CREDIT, 500.0),
		]);

		$this->assertEquals([], RejeuLib::compareAmounts($expected, RejeuLib::sumByAccount($cOperation)), 'le FEC et le journal concordent sur un crédit négatif');

	}

	/**
	 * Un écart de dotations déclaré en état ne l'est que sur sa structure, son exercice et ses comptes.
	 */
	public function testStateAmortization(): void {

		$states = [527 => [1 => ['13100000', '13900000']]];

		$this->assertTrue(RejeuLib::isStateAmortization(527, 1, '13100000', $states), 'le compte déclaré');
		$this->assertTrue(RejeuLib::isStateAmortization(527, 1, '13900000', $states), 'l\'autre compte déclaré');
		$this->assertFalse(RejeuLib::isStateAmortization(527, 1, '74700000', $states), 'un autre compte de l\'exercice reste contrôlé');
		$this->assertFalse(RejeuLib::isStateAmortization(527, 1, '139', $states), 'un préfixe ne couvre rien');
		$this->assertFalse(RejeuLib::isStateAmortization(527, 2, '13100000', $states), 'un autre exercice reste contrôlé');
		$this->assertFalse(RejeuLib::isStateAmortization(528, 1, '13100000', $states), 'une autre structure aussi');
		$this->assertFalse(RejeuLib::isStateAmortization(527, 1, '13100000', []), 'une liste vide, celle de la copie publique, ne déclare rien');

	}

	/**
	 * Les écarts d'à-nouveaux de STATE_OPENING_TRANSFERS ne passent en état que tous ensemble, aux comptes et au
	 * centime déclarés, sur la structure et l'exercice ouvert déclarés.
	 */
	public function testStateOpeningTransfer(): void {

		$states = [1340 => [6 => ['10100000' => '42969.78', '10800000' => '-42969.78']]];
		$gap = fn(string $key, float $expected) => ['key' => $key, 'expected' => $expected, 'base' => 0.0];
		$right = [$gap('10100000', 42969.78), $gap('10800000', -42969.78)];

		$this->assertTrue(RejeuLib::isStateOpeningTransfer(1340, 6, $right, $states), 'le cas déclaré');
		$this->assertFalse(RejeuLib::isStateOpeningTransfer(1340, 6, [$gap('10100000', 42969.79), $gap('10800000', -42969.78)], $states), 'un centime de plus');
		$this->assertFalse(RejeuLib::isStateOpeningTransfer(1340, 6, [$gap('10100000', 42969.78), $gap('10800000', -42969.77)], $states), 'un centime de moins, au second compte');
		$this->assertFalse(RejeuLib::isStateOpeningTransfer(1340, 6, [$gap('10100000', 42969.78), $gap('10800000', 42969.78)], $states), 'le même montant dans le même sens');
		$this->assertFalse(RejeuLib::isStateOpeningTransfer(1340, 6, array_merge($right, [$gap('10120000', 10.0)]), $states), 'un troisième compte en écart');
		$this->assertFalse(RejeuLib::isStateOpeningTransfer(1340, 6, [$right[0]], $states), 'un seul des deux comptes');
		$this->assertFalse(RejeuLib::isStateOpeningTransfer(1340, 6, [$right[0], $gap('10120000', -42969.78)], $states), 'un autre compte à la place');
		$this->assertFalse(RejeuLib::isStateOpeningTransfer(1340, 6, [], $states), 'aucun écart ne déclare rien');
		$this->assertFalse(RejeuLib::isStateOpeningTransfer(1341, 6, $right, $states), 'une autre structure');
		$this->assertFalse(RejeuLib::isStateOpeningTransfer(1340, 5, $right, $states), 'un autre exercice, dont le clos que la sortie affiche');
		$this->assertFalse(RejeuLib::isStateOpeningTransfer(1340, 6, $right, []), 'une liste vide, celle de la copie publique, ne déclare rien');

	}

	/**
	 * Les soldes des SIG d'un exercice, sur l'archive de 6426 du 09/10 : 405 au 747, rangés dans les subventions
	 * d'exploitation avant 7ea54b4fff ($isBefore), dans les autres produits d'exploitation après.
	 */
	private function sigValues(bool $isBefore): array {

		$values = array_fill_keys(\overview\SigLib::ACCOUNTS_ORDER, 0.0);

		$values[\overview\SigLib::PRODUCTION_VENDUE] = 5620.0;
		$values[\overview\SigLib::CHIFFRE_AFFAIRES] = 5620.0;
		$values[\overview\SigLib::PRODUCTION_EXERCICE] = 5620.0;
		$values[\overview\SigLib::PRODUCTION_EXERCICE_NET_ACHAT_ANIMAUX] = 5620.0;
		$values[\overview\SigLib::MARGE_BRUTE_PRODUCTION] = 5620.0;
		$values[\overview\SigLib::MARGE_TOTALE] = 5620.0;
		$values[\overview\SigLib::CHARGES_EXTERNES] = 4211.53;
		$values[\overview\SigLib::VALEUR_AJOUTEE] = 1408.47;
		$values[\overview\SigLib::SUBVENTIONS_EXPLOITATION] = $isBefore ? 5012.53 : 4607.53;
		$values[\overview\SigLib::EBE] = $isBefore ? 6421.0 : 6016.0;
		$values[\overview\SigLib::AUTRES_PRODUITS_EXPLOITATION] = $isBefore ? 0.0 : 405.0;
		$values[\overview\SigLib::DOTATIONS_AMORTISSEMENTS_PROVISIONS] = 3100.0;
		$values[\overview\SigLib::RESULTAT_EXPLOITATION] = 3321.0;
		$values[\overview\SigLib::CHARGES_FINANCIERES] = 120.0;
		$values[\overview\SigLib::RCAI] = 3201.0;
		$values[\overview\SigLib::RESULTAT_NET] = 3201.0;

		return $values;

	}

	/** Le CSV d'un document tel qu'une archive d'avant 2037110b61 le gardait : sans neutralizeFormulas(). */
	private function csvBeforeFormulas(array $document): string {

		$stream = fopen('php://temp', 'r+');

		foreach($document as $line) {
			fputcsv($stream, $line, ';', escape: '');
		}

		rewind($stream);

		return trim(stream_get_contents($stream));

	}

	/** La ligne du CSV des SIG qui porte un solde : l'en-tête, puis ACCOUNTS_ORDER. */
	private function sigLine(string $account): int {
		return array_search($account, \overview\SigLib::ACCOUNTS_ORDER, TRUE) + 2;
	}

	/** Le classement de l'écart que checkArchives() rend sur une archive des SIG, ou NULL s'il n'y en a pas. */
	private function sigGap(string $csvRegenerated, string $csvArchived, string $archivedAt): ?array {

		$lines = RejeuLib::compareLines(RejeuLib::getSigAsArchived($csvRegenerated, $archivedAt), $csvArchived);

		if($lines['firstBody'] === NULL) {
			return NULL;
		}

		$gap = ['check' => RejeuLib::ARCHIVE, 'key' => 'sig.ligne'.$lines['firstBody'], 'expected' => 38.0, 'base' => 38.0, 'dataDate' => $archivedAt, 'legalCategory' => NULL, 'accountingType' => FinancialYear::ACCRUAL];

		return $gap + RejeuLib::classify($gap);

	}

	/**
	 * L'apostrophe de 2037110b61 se retire sur une archive des SIG plus ancienne, et elle seule : le reste du
	 * document reste contrôlé. Le contre-exemple de la relecture, un montant faux en ligne 25 sur l'archive du
	 * 21/09, sort en régression.
	 */
	public function testSigFormulaApostrophe(): void {

		$archivedAt = '2026-09-21 08:09:47';
		$values = $this->sigValues(TRUE);
		$csvArchived = $this->csvBeforeFormulas(\financialYear\ArchiveDocumentLib::getSigDocument($values));
		$csvRegenerated = \util\CsvLib::toCsv(\financialYear\ArchiveDocumentLib::getSigDocument($values));

		$this->assertTrue(str_contains($csvRegenerated, "\"'+ "), 'la régénération porte l\'apostrophe');
		$this->assertEquals(36, RejeuLib::compareLines(trim($csvRegenerated), $csvArchived)['lines'], 'sans la retirer, 36 lignes diffèrent, de la 3 à la 38');
		$this->assertEquals(NULL, $this->sigGap($csvRegenerated, $csvArchived, $archivedAt), 'archivé avant le commit : aucun écart');

		$this->assertEquals(25, $this->sigLine(\overview\SigLib::DOTATIONS_AMORTISSEMENTS_PROVISIONS), 'les dotations sont la ligne 25');
		$valuesWrong = [\overview\SigLib::DOTATIONS_AMORTISSEMENTS_PROVISIONS => 3150.0] + $values;
		$gap = $this->sigGap(\util\CsvLib::toCsv(\financialYear\ArchiveDocumentLib::getSigDocument($valuesWrong)), $csvArchived, $archivedAt);
		$this->assertEquals('sig.ligne25', $gap['key'], 'un montant faux en ligne 25 : la ligne 25');
		$this->assertEquals(RejeuLib::REGRESSION, $gap['class'], 'régression présumée');

		$gap = $this->sigGap($csvRegenerated, $csvArchived, '2026-09-22 23:30:00');
		$this->assertEquals('sig.ligne3', $gap['key'], 'archivé après le commit, l\'apostrophe n\'est pas retirée');
		$this->assertEquals(RejeuLib::REGRESSION, $gap['class'], 'et l\'écart est une régression présumée');

		$csv = implode("\n", ['"\'+ Vente";12;', '"\'Vente";12;', 'Vente;\'-12;', '\'=Total;12;', '"\'@ Vente";12;']);
		$this->assertEquals(implode("\n", ['"+ Vente";12;', '"\'Vente";12;', 'Vente;\'-12;', '=Total;12;', '"\'@ Vente";12;']), RejeuLib::getSigAsArchived($csv, $archivedAt), 'seule l\'apostrophe en tête du libellé, devant +, - ou =');

	}

	/**
	 * Le 747 que 7ea54b4fff fait passer des subventions d'exploitation aux autres produits d'exploitation se remet à
	 * sa place sur une archive plus ancienne : seules les lignes 19, 22 et 23 bougent, du montant du 747. Le
	 * contre-exemple de la relecture, un montant faux en ligne 30 sur l'archive du 09/10, sort en régression.
	 */
	public function testSigGrantUndone(): void {

		$archivedAt = '2026-10-09 23:07:45';
		$csvArchived = trim(\util\CsvLib::toCsv(\financialYear\ArchiveDocumentLib::getSigDocument($this->sigValues(TRUE))));
		$values = $this->sigValues(FALSE);

		$this->assertEquals([19, 22, 23], [$this->sigLine(\overview\SigLib::SUBVENTIONS_EXPLOITATION), $this->sigLine(\overview\SigLib::EBE), $this->sigLine(\overview\SigLib::AUTRES_PRODUITS_EXPLOITATION)], 'subventions, EBE et autres produits sont les lignes 19, 22 et 23');

		$linesBefore = explode("\n", trim(\util\CsvLib::toCsv(\financialYear\ArchiveDocumentLib::getSigDocument($values))));
		$linesAfter = explode("\n", trim(\util\CsvLib::toCsv(\financialYear\ArchiveDocumentLib::getSigDocument(RejeuLib::getSigGrantUndone($values, 405.0)))));
		$this->assertEquals([19, 22, 23], array_map(fn($index) => $index + 1, array_keys(array_diff_assoc($linesBefore, $linesAfter))), 'remettre le 747 ne change que ces trois lignes');

		$undone = fn(array $values, float $grant) => \util\CsvLib::toCsv(\financialYear\ArchiveDocumentLib::getSigDocument(RejeuLib::getSigGrantUndone($values, $grant)));

		$this->assertEquals(NULL, $this->sigGap($undone($values, 405.0), $csvArchived, $archivedAt), 'le 747 remis : aucun écart');

		$gap = $this->sigGap($undone($values, 400.0), $csvArchived, $archivedAt);
		$this->assertEquals('sig.ligne19', $gap['key'], 'un écart d\'un autre montant que le 747 : la ligne 19');
		$this->assertEquals(RejeuLib::REGRESSION, $gap['class'], 'régression présumée');

		$this->assertEquals(30, $this->sigLine(\overview\SigLib::QP_RESULTAT_NEGATIF), 'la quote-part de résultat négative est la ligne 30');
		$gap = $this->sigGap($undone([\overview\SigLib::QP_RESULTAT_NEGATIF => 75.0] + $values, 405.0), $csvArchived, $archivedAt);
		$this->assertEquals('sig.ligne30', $gap['key'], 'un montant faux en ligne 30 : la ligne 30');
		$this->assertEquals(RejeuLib::REGRESSION, $gap['class'], 'régression présumée');

		$gap = $this->sigGap($undone([\overview\SigLib::SUBVENTIONS_EXPLOITATION => 4700.0] + $values, 405.0), $csvArchived, $archivedAt);
		$this->assertEquals('sig.ligne19', $gap['key'], 'un 74 faux sur la ligne 19 elle-même');
		$this->assertEquals(RejeuLib::REGRESSION, $gap['class'], 'régression présumée');

	}

	/**
	 * La régénération d'une archive des SIG lue sur le journal : le 747 n'est remis dans les subventions
	 * d'exploitation que sur une archive antérieure au 16/10, du montant que porte l'exercice de l'archive, pas
	 * un autre exercice.
	 */
	public function testSigAsArchivedFromJournal(): void {

		[$eFinancialYear] = $this->stageSigGrant(1986);

		$values = \overview\SigLib::compute($eFinancialYear);
		$this->assertEquals(405.0, $values[\overview\SigLib::AUTRES_PRODUITS_EXPLOITATION], 'le 747 de l\'exercice est dans les autres produits d\'exploitation');

		$csv = fn(array $values) => trim(\util\CsvLib::toCsv(\financialYear\ArchiveDocumentLib::getSigDocument($values)));

		$this->assertEquals($csv($values), RejeuLib::generateSigAsArchived($eFinancialYear, '2026-10-17 08:00:00'), 'une archive postérieure au 16/10 : rien n\'est défait');
		$this->assertEquals($csv($values), RejeuLib::generateSigAsArchived($eFinancialYear, RejeuLib::SIG_GRANT_AT), 'une archive de l\'instant du commit non plus');
		$this->assertEquals($csv(RejeuLib::getSigGrantUndone($values, 405.0)), RejeuLib::generateSigAsArchived($eFinancialYear, '2026-10-09 23:07:45'), 'une archive du 09/10 : les 405 du 747 de l\'exercice, et pas les 100 de l\'autre exercice, reviennent dans les subventions');

	}

	/**
	 * Deux exercices au plan agricole : le premier porte 5 012,53 au 74 dont 405 au 747, le second 100 au
	 * 747, pour qu'une lecture du 747 hors de l'exercice de l'archive se voie.
	 */
	private function stageSigGrant(int $year): array {

		$eUser = $this->setMemberOnline();

		$properties = [
			'accountingMode' => FinancialYear::ACCOUNTING,
			'accountingType' => FinancialYear::ACCRUAL,
			'plan' => FinancialYear::AGRICULTURAL,
			'taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE,
			'legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL,
		];

		$eFinancialYear = FinancialYearLib::initializeFirst($this->eStructure, ['startDate' => $year.'-01-01', 'endDate' => $year.'-12-31'] + $properties, origin: 'onboarding');
		$eFinancialYearOther = FinancialYearLib::initializeFirst($this->eStructure, ['startDate' => ($year + 1).'-01-01', 'endDate' => ($year + 1).'-12-31'] + $properties, origin: 'onboarding');

		$eJournalCodeOd = \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD);
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		foreach([
			[$eFinancialYear, '706', '70600000', \journal\Operation::CREDIT, 5620.00],
			[$eFinancialYear, '740', '74000000', \journal\Operation::CREDIT, 4607.53],
			[$eFinancialYear, '747', '74700000', \journal\Operation::CREDIT, 405.00],
			[$eFinancialYear, '139', '13900000', \journal\Operation::DEBIT, 405.00],
			[$eFinancialYear, '512', '51200000', \journal\Operation::DEBIT, 10227.53],
			[$eFinancialYearOther, '747', '74700000', \journal\Operation::CREDIT, 100.00],
			[$eFinancialYearOther, '139', '13900000', \journal\Operation::DEBIT, 100.00],
		] as [$eFinancialYearOperation, $accountNumber, $accountLabel, $type, $amount]) {

			// Le décor ne pose que les soldes par compte que SigLib::compute() lit : build() vérifierait les champs de la
			// saisie d'une écriture (tiers, TVA, pièce), dont la lecture des SIG ne dépend pas. Chaque exercice s'équilibre.
			$eOperation = new \journal\Operation([
				'financialYear' => $eFinancialYearOperation,
				'journalCode' => $eJournalCodeOd,
				'accountNumber' => $accountNumber,
				'accountLabel' => $accountLabel,
				'date' => $eFinancialYearOperation['endDate'],
				'description' => 'Décor rejeu',
				'document' => 'D-rejeu',
				'documentDate' => $eFinancialYearOperation['endDate'],
				'amount' => $amount,
				'type' => $type,
				'hash' => $hash,
				'createdBy' => $eUser,
			]);

			$eOperation['occurredAt'] ??= $eOperation['date'];
			\journal\Operation::model()->insert($eOperation);

		}

		return [$eFinancialYear, $eFinancialYearOther];

	}

	public function testRunCheck(): void {

		$played = fn(array &$result) => $result['gaps'][] = 'joué';

		$result = ['gaps' => [], 'errors' => []];
		RejeuLib::runCheck($result, RejeuLib::FEC, [RejeuLib::FEC], fn() => FALSE, $played);
		$this->assertEquals([], $result['gaps'], 'la lecture seule perdue, le contrôle ne joue pas');
		$this->assertEquals([RejeuLib::FEC.' lecture-seule-perdue'], $result['errors'], 'et la perte se compte en erreur');

		RejeuLib::runCheck($result, RejeuLib::FEC, [RejeuLib::FEC], fn() => TRUE, $played);
		$this->assertEquals(['joué'], $result['gaps'], 'sous la lecture seule, il joue');

		RejeuLib::runCheck($result, RejeuLib::VAT, [RejeuLib::FEC], fn() => TRUE, $played);
		$this->assertEquals(['joué'], $result['gaps'], 'un contrôle non demandé ne joue pas');

	}

	public function testRecordedResult(): void {

		$result = fn(array ...$lines) => RejeuLib::getRecordedResult(new \Collection(array_map(fn(array $line) => $this->operation(...$line), $lines)));
		$debit = \journal\Operation::DEBIT;
		$credit = \journal\Operation::CREDIT;

		$this->assertEquals(-18881.38, $result(['12900000', $debit, 18881.38], ['12900000', $credit, 18881.38], ['11900000', $debit, 18881.38]), 'une perte, au 129');
		$this->assertEquals(3947.25, $result(['12000000', $credit, 3947.25], ['12000000', $debit, 3947.25]), 'un bénéfice, au 120');
		$this->assertTrue($result(['11900000', $debit, 18881.38]) === NULL, 'aucune ligne au 12');
		$this->assertTrue($result(['12900000', $debit, 18881.38]) === NULL, 'une ligne seule');
		$this->assertTrue($result(['12900000', $debit, 18881.38], ['12900000', $credit, 18880.38]) === NULL, 'deux lignes qui ne s\'annulent pas');
		$this->assertTrue($result(['12900000', $debit, 10], ['12900000', $credit, 10], ['12000000', $debit, 10], ['12000000', $credit, 10]) === NULL, 'les deux comptes à la fois');

	}

	/**
	 * Les entrées de l'affectation, bornées par le résultat enregistré : la paire au 120 ou au 129 qui s'annule, un
	 * capital ouvert à un écart égal à ce résultat, et des lignes de résultat et d'affectation que la base ne porte pas.
	 */
	public function testAllocationRuleBounds(): void {

		$classify = function(string $check, array $gaps, ?float $result, int $index = 0): string {

			$gaps = array_map(fn(array $gap) => ['key' => $gap[0], 'expected' => $gap[1], 'base' => $gap[2]], $gaps);
			$gap = ['check' => $check, 'dataDate' => '2026-02-14 10:00:00', 'legalCategory' => NULL, 'accountingType' => NULL] + $gaps[$index];

			return RejeuLib::classify($gap + ['facts' => RejeuLib::getOpeningFacts($gap['key'], $gap['expected'], $gap['base'], $result, $gaps)])['class'];

		};

		$opening = fn(array $gaps, ?float $result, int $index = 0) => $classify(RejeuLib::OPENING, $gaps, $result, $index);

		$this->assertEquals(RejeuLib::INTENDED, $opening([['10800000', 5059.80, 2018.15]], -3041.65), 'le capital s\'ouvre déjà affecté de la perte');
		$this->assertEquals(RejeuLib::INTENDED, $opening([['11000000', 100.0, 340.0]], 240.0), 'ou du bénéfice');
		$this->assertEquals(RejeuLib::REGRESSION, $opening([['10800000', 5059.80, 2019.15]], -3041.65), 'un euro de plus que le résultat ne vient pas de l\'affectation');
		$this->assertEquals(RejeuLib::REGRESSION, $opening([['10800000', 5059.80, 8101.45]], -3041.65), 'ni le résultat pris dans l\'autre sens');
		$this->assertEquals(RejeuLib::REGRESSION, $opening([['10800000', 5059.80, 2018.15]], NULL), 'ni un écart sans résultat enregistré');

		$twice = [['10800000', 5059.80, 2018.15], ['11900000', 0.0, -3041.65]];
		$this->assertEquals(RejeuLib::REGRESSION, $opening($twice, -3041.65, 0), 'le résultat reçu par le 108 et par le 119 est compté deux fois');
		$this->assertEquals(RejeuLib::REGRESSION, $opening($twice, -3041.65, 1), 'et l\'autre compte ne passe pas non plus');

		$this->assertEquals(RejeuLib::INTENDED, $classify(RejeuLib::RESULT, [['12900000', -3041.65, 0.0]], -3041.65), 'la ligne de résultat que la base annule');
		$this->assertEquals(RejeuLib::REGRESSION, $classify(RejeuLib::RESULT, [['12900000', -9124.95, 0.0]], -3041.65), 'un résultat recalculé triplé');
		$this->assertEquals(RejeuLib::REGRESSION, $classify(RejeuLib::RESULT, [['12900000', 3041.65, 0.0]], -3041.65), 'un résultat de sens contraire');
		$this->assertEquals(RejeuLib::REGRESSION, $classify(RejeuLib::RESULT, [['12900000', -3041.65, 0.0]], NULL), 'une base sans ligne au 12');
		$this->assertEquals(RejeuLib::REGRESSION, $classify(RejeuLib::RESULT, [['12900000', -3041.65, -3040.65]], -3041.65), 'une ligne de résultat enregistrée d\'un autre montant');

		$this->assertEquals(RejeuLib::INTENDED, $classify(RejeuLib::ALLOCATION, [['10800000', -3041.65, 0.0]], -3041.65), 'la contrepartie de l\'affectation');
		$this->assertEquals(RejeuLib::INTENDED, $classify(RejeuLib::ALLOCATION, [['12900000', 3041.65, 0.0]], -3041.65), 'et sa ligne au 129');
		$this->assertEquals(RejeuLib::REGRESSION, $classify(RejeuLib::ALLOCATION, [['10800000', -9124.95, 0.0]], -3041.65), 'une affectation recalculée triplée');
		$this->assertEquals(RejeuLib::REGRESSION, $classify(RejeuLib::ALLOCATION, [['10800000', -3041.65, -3040.65]], -3041.65), 'une affectation enregistrée d\'un autre montant');
		$this->assertEquals(RejeuLib::REGRESSION, $classify(RejeuLib::ALLOCATION, [['10800000', -3041.65, 0.0]], NULL), 'une base sans ligne au 12');

	}

	/**
	 * Les entrées des cases 0033 et 0979, sur les cinq écarts de la dev tenus pour voulus le 23/12/2026 d'après les
	 * lignes A1, E2 et F8 de la notice 3310-CA3-SD, puis sur ceux qui doivent rester des régressions.
	 */
	public function testVatRuleBounds(): void {

		$taxFields = array_values(\vat\Ca3_2025Lib::getTaxRates(NULL));

		$classify = function(string $field, array $recorded, array $recalculated, float $subsidies = 0.0, string $savedAt = '2026-10-05 10:00:00') use ($taxFields): string {

			$gap = ['check' => RejeuLib::VAT, 'key' => 'case.'.$field.'.declaration2', 'expected' => (float)($recalculated[$field] ?? 0), 'base' => (float)($recorded[$field] ?? 0), 'dataDate' => $savedAt, 'legalCategory' => NULL, 'accountingType' => NULL];

			return RejeuLib::classify($gap + ['facts' => RejeuLib::getVatFacts($recorded, $recalculated, $taxFields, $subsidies, $savedAt)])['class'];

		};

		// Une photo d'avant le 20/09 compte la taxe des ventes en A1
		$tax = ['0979' => 2106, '0105' => 110, '0105-base' => 1997];
		$this->assertEquals(RejeuLib::INTENDED, $classify('0979', $tax, ['0979' => 1997], 0.0, '2026-09-09 10:00:00'), '1068 : A1 perd la taxe');
		$this->assertEquals('d262a695130883fcd871dfdc2243b319b495b991', RejeuLib::INTENDED_RULES[RejeuLib::classify(['check' => RejeuLib::VAT, 'key' => 'case.0979.declaration1', 'expected' => 1997.0, 'base' => 2106.0, 'dataDate' => '2026-09-09 10:00:00', 'legalCategory' => NULL, 'accountingType' => NULL, 'facts' => RejeuLib::getVatFacts($tax, ['0979' => 1997], $taxFields, 0.0, '2026-09-09 10:00:00')])['rule']]['commit'], 'et l\'entrée nomme le commit qui sort la taxe');
		$this->assertEquals(RejeuLib::REGRESSION, $classify('0979', $tax, ['0979' => 1997]), 'après ce commit, une perte du montant de la taxe n\'a pas de cause');
		$this->assertEquals(RejeuLib::REGRESSION, $classify('0979', ['0979' => 2109] + $tax, ['0979' => 1997], 0.0, '2026-09-09 10:00:00'), 'ni trois euros de plus que la taxe');
		$this->assertEquals(RejeuLib::REGRESSION, $classify('0979', ['0979' => 1887, '0105' => 110, '0105-base' => 1997], ['0979' => 1997], 0.0, '2026-09-09 10:00:00'), 'ni une hausse');

		$both = ['0979' => 2206, '0105' => 110, '0105-base' => 1997];
		$this->assertEquals(RejeuLib::INTENDED, $classify('0979', $both, ['0979' => 1997, '0033' => 100], 0.0, '2026-09-09 10:00:00'), 'la taxe et des ventes à 0 % à la fois');
		$this->assertEquals(RejeuLib::INTENDED, $classify('0033', $both, ['0979' => 1997, '0033' => 100], 0.0, '2026-09-09 10:00:00'), 'dont la part en E2');
		$this->assertEquals(RejeuLib::REGRESSION, $classify('0979', $both, ['0979' => 1997], 0.0, '2026-09-09 10:00:00'), 'des ventes à 0 % qui disparaissent');

		// Une taxe autoliquidée reste dans la case du taux : elle ne se retranche pas d'A1
		$selfAssessed = ['0979' => 1997, '0105' => 165, '0105-base' => 2997, '0031' => 1000];
		$this->assertEquals(RejeuLib::REGRESSION, $classify('0979', ['0979' => 2162] + $selfAssessed, ['0979' => 1997], 0.0, '2026-09-09 10:00:00'), 'A1 qui perd la taxe autoliquidée avec celle des ventes');

		foreach(['0981' => 'A2', '0044' => 'A3'] as $field => $line) {
			$this->assertEquals(RejeuLib::REGRESSION, $classify('0979', ['0979' => 2162, '0105' => 165, '0105-base' => 2997, $field => 1000], ['0979' => 1997], 0.0, '2026-09-09 10:00:00'), 'aucune taxe retranchée d\'une photo qui porte '.$line);
		}

		// 448, déclaration 2 : le net à 0 % part en F8, et les subventions d'une période d'après le 02/10 ne comptent pas
		$recorded = ['0979' => 7967, '0033' => 0, '0105-base' => 7973];
		$recalculated = ['0979' => 7973, '0033' => 0, '0039' => 6, '0105-base' => 7973];
		$this->assertEquals(RejeuLib::INTENDED, $classify('0979', $recorded, $recalculated, 5000.0), 'A1 retrouve les bases enregistrées');

		// 448, déclaration 3
		$recorded = ['0979' => 32151, '0033' => 0, '0105-base' => 31580, '1010-base' => 12];
		$recalculated = ['0979' => 31592, '0033' => 560, '0105-base' => 31580, '1010-base' => 12];
		$this->assertEquals(RejeuLib::INTENDED, $classify('0979', $recorded, $recalculated), 'les ventes à 0 % sortent d\'A1');
		$this->assertEquals(RejeuLib::REGRESSION, $classify('0979', $recorded, ['0033' => 0] + $recalculated), 'des ventes à 0 % qui disparaissent de la déclaration');
		$this->assertEquals(RejeuLib::INTENDED, $classify('0033', $recorded, $recalculated), 'elles entrent en E2, à un euro d\'arrondi près');
		$this->assertEquals(RejeuLib::REGRESSION, $classify('0033', $recorded, ['0033' => 563] + $recalculated), 'trois euros de plus ne sont plus un arrondi');

		$this->assertEquals(RejeuLib::INTENDED, $classify('0979', ['0979' => 6190, '0105-base' => 4036, '0151-base' => 1989, '0207-base' => 166], ['0979' => 6191]), '5447 : les trois bases');

		// 1068 : des subventions sortent de E2
		$recorded = ['0979' => 2106, '0033' => 329, '0105' => 110, '0105-base' => 1997];
		$recalculated = ['0979' => 1997, '0033' => 0];
		$this->assertEquals(RejeuLib::INTENDED, $classify('0979', $recorded, $recalculated, 329.01, '2026-09-09 10:00:00'), 'A1 retrouve sa base');
		$this->assertEquals(RejeuLib::INTENDED, $classify('0033', $recorded, $recalculated, 329.01, '2026-09-09 10:00:00'), 'E2 baisse des subventions');
		$this->assertEquals(RejeuLib::REGRESSION, $classify('0033', $recorded, $recalculated, 300.0, '2026-09-09 10:00:00'), 'et pas d\'un autre montant');
		$this->assertEquals(RejeuLib::REGRESSION, $classify('0033', $recorded, $recalculated, 329.01), 'une photo d\'après le 02/10 n\'a plus de subventions à perdre');

		$this->assertEquals(RejeuLib::INTENDED, $classify('0033', ['0979' => 1000, '0033' => 300], ['0979' => 990, '0033' => 10], 300.0, '2026-09-09 10:00:00'), 'subventions sorties et ventes à 0 % entrées : le total se garde, subventions retirées');

		$this->assertEquals(RejeuLib::INTENDED, $classify('0033', ['0979' => 1000, '0033' => 5], ['0979' => 1011, '0033' => 0, '0039' => 6]), 'un E2 devenu négatif se retrouve en F8');
		$this->assertEquals(RejeuLib::INTENDED, $classify('0033', ['0979' => 32151, '0033' => 0], ['0979' => 31592, '0033' => 560], 5000.0), 'les subventions d\'une période d\'après le 02/10 ne sont pas retirées du total enregistré');

		// La limite de la tolérance, à 0,50 € par montant en jeu : trois montants admettent 1,50 €
		$this->assertEquals(RejeuLib::INTENDED, $classify('0033', ['0979' => 1000, '0033' => 0], ['0979' => 990, '0033' => 11]), 'un euro d\'écart');
		$this->assertEquals(RejeuLib::REGRESSION, $classify('0033', ['0979' => 1000, '0033' => 0], ['0979' => 990, '0033' => 12]), 'deux euros');

		$this->assertEquals(RejeuLib::REGRESSION, $classify('0033', ['0979' => 1000, '0033' => 0], ['0979' => 1000, '0033' => 1]), 'un euro en E2 sans vente sortie d\'A1');
		$this->assertEquals(RejeuLib::REGRESSION, $classify('0033', ['0979' => 1000, '0033' => 100], ['0979' => 1000, '0033' => 99], 0.0, '2026-09-09 10:00:00'), 'ni un euro qui sort de E2 sans subvention');

		// Les trois cas qui restent des régressions
		$recorded = ['0979' => 7973, '0033' => 0, '0105-base' => 7973];
		$this->assertEquals(RejeuLib::REGRESSION, $classify('0979', $recorded, ['0979' => 7974, '0105-base' => 7974]), 'une base recalculée change d\'un euro');
		$this->assertEquals(RejeuLib::REGRESSION, $classify('0105-base', $recorded, ['0979' => 7974, '0105-base' => 7974]), 'et la base elle-même');
		$this->assertEquals(RejeuLib::REGRESSION, $classify('0979', $recorded, ['0979' => 7960, '0105-base' => 7973]), 'A1 bouge sans que E2 ni F8 bougent');
		$this->assertEquals(RejeuLib::REGRESSION, $classify('0033', ['0979' => 1000, '0033' => 0], ['0979' => 1000, '0033' => 6]), 'E2 monte sans vente à 0 %');

		$this->assertEquals(RejeuLib::REGRESSION, $classify('0033', ['0033' => 0], ['0033' => 560]), 'sans A1 dans la photo, rien ne borne la hausse de E2');
		$this->assertEquals(RejeuLib::REGRESSION, $classify('0979', ['0105-base' => 10], ['0979' => 10]), 'ni celle d\'une A1 absente');
		$this->assertEquals(RejeuLib::INTENDED, $classify('0979', ['0979' => 120, '0105-base' => 100, '0207-base' => 50, '0981' => 20, '0031' => 7, '0044' => 3], ['0979' => 120, '0033' => 0]), 'A2, B2 et A3 enregistrés sortent des bases');

	}

	public function testArchiveFecHeaderRule(): void {

		$this->assertEquals(['headerCaseOnly' => TRUE, 'headerTitlesSwapped' => FALSE], RejeuLib::getHeaderFacts("MontantDevise;IDevise\n1;2", "Montantdevise;Idevise\r\n3;4"), 'la casse seule');
		$this->assertEquals(['headerCaseOnly' => FALSE, 'headerTitlesSwapped' => FALSE], RejeuLib::getHeaderFacts('Montantdevise;Idevise', 'Montant;Idevise'), 'une colonne renommée reste un écart');

		$rules = $this->getRulesOf('0c3db40bc5b2fa2d629ef946bfbf714a7b614dff');
		$gap = ['check' => RejeuLib::ARCHIVE, 'key' => 'fec.ligne1', 'dataDate' => '2026-09-01', 'legalCategory' => NULL, 'accountingType' => NULL];

		$this->assertEquals(RejeuLib::INTENDED, RejeuLib::classify($gap + ['facts' => ['headerCaseOnly' => TRUE]], $rules)['class']);
		$this->assertEquals(RejeuLib::REGRESSION, RejeuLib::classify($gap, $rules)['class'], 'sans le fait, l\'entrée ne couvre rien');

	}

	/**
	 * Le FEC qu'une archive d'avant 06f35bb8 a gardé : le numéro du plan, un montant nul écrit « 0 ».
	 */
	public function testArchiveFecEntriesFact(): void {

		$line = fn(string $number, string $account, string $debit, string $credit, string $label = 'Vente') => ['VE', 'Ventes', $number, '20250101', $account, 'Nom', '', '', 'F1', '20250101', $label, $debit, $credit, '', '', '20250201', '', ''];
		$fact = fn(array $new, array $old) => RejeuLib::getArchiveFacts(ArchiveSetting::FEC, \util\CsvLib::toCsv([['En-tête'], ...$new]), \util\CsvLib::toCsv([['En-tête'], ...$old]), 1, '2025-12-31', '2026-09-21', [])['sameEntries'];

		$old = [$line('1', '281', '0', '993,6'), $line('1', '2815', '0', '10'), $line('2', '512', '600', '0')];
		$new = [$line('2', '51210000', '600,00', ''), $line('1', '28150000', '', '10,00'), $line('1', '28131000', '', '993,60')];

		$this->assertTrue($fact($new, $old), 'mêmes écritures, numéros complétés, montants écrits autrement, autre ordre');
		$this->assertFalse($fact([$line('2', '51210000', '601,00', ''), $new[1], $new[2]], $old), 'un montant d\'un euro de plus');
		$this->assertFalse($fact([$line('2', '51210000', '', '600,00'), $new[1], $new[2]], $old), 'un débit passé au crédit');
		$this->assertFalse($fact([$line('2', '53100000', '600,00', ''), $new[1], $new[2]], $old), 'un autre compte');
		$this->assertFalse($fact([$line('2', '51210000', '600,00', '', 'Autre'), $new[1], $new[2]], $old), 'un autre libellé d\'écriture');
		$this->assertFalse($fact([$new[0], $new[1]], $old), 'une ligne en moins');
		$this->assertFalse($fact([...$new, $line('3', '51210000', '1,00', '')], $old), 'une ligne en plus');

	}

	public function testArchiveAccountNamesFact(): void {

		$plans = ['706' => ['ancien nom' => [2], 'nom de l\'exercice' => [1]], '70' => ['classe' => [1, 2]]];
		$line = fn(string $account, string $name, string $amount = '10') => ['01/01/2025', 'VE', '1', $account, $name, 'F1', 'Vente', '', $amount, ''];

		$fact = fn(array $new, array $old) => RejeuLib::getArchiveFacts(ArchiveSetting::JOURNAL, \util\CsvLib::toCsv([['En-tête'], $new]), \util\CsvLib::toCsv([['En-tête'], $old]), 1, '2025-12-31', '2026-11-14', $plans)['onlyAccountNames'];

		$old = $line('70600000', 'Ancien nom');
		$new = $line('70600000', 'Nom de l\'exercice');
		$plans['70600000'] = $plans['706'];

		$this->assertTrue($fact($new, $old), 'le nom d\'un autre plan remplacé par celui de l\'exercice');
		$this->assertFalse($fact($old, $new), 'l\'inverse : le nouveau nom n\'est pas celui de l\'exercice');
		$this->assertFalse($fact($new, $line('70600000', 'Inconnu')), 'un ancien nom qu\'aucun plan ne porte');
		$this->assertFalse($fact($line('70600000', 'Nom de l\'exercice', '11'), $old), 'un montant changé avec le nom');

		// Le nom attendu est celui de la classe la plus précise au plan de l'exercice
		$plans = ['706' => ['ventes de produits' => [1]], '70' => ['ventes' => [1], 'ancien' => [2]]];
		$fact = fn(array $new, array $old) => RejeuLib::getArchiveFacts(ArchiveSetting::JOURNAL, \util\CsvLib::toCsv([['En-tête'], $new]), \util\CsvLib::toCsv([['En-tête'], $old]), 1, '2025-12-31', '2026-11-14', $plans)['onlyAccountNames'];
		$this->assertTrue($fact($line('70600000', 'Ventes de produits'), $line('70600000', 'Ancien')), 'la classe à trois chiffres');
		$this->assertTrue($fact($line('70610000', 'Ventes de produits'), $line('70610000', 'Ancien')), 'un sous-compte prend le nom de sa classe à trois chiffres');
		$this->assertFalse($fact($line('70600000', 'Ventes'), $line('70600000', 'Ancien')), 'un compte retombé sur le nom de sa classe à deux chiffres');
		$this->assertTrue($fact($line('70800000', 'Ventes'), $line('70800000', 'Ancien')), 'la classe à deux chiffres quand le plan n\'a pas plus précis');
		$this->assertTrue($fact($line('70600000', 'Ventes de produits'), $line('70600000', '')), 'un nom vide à l\'archive');
		$this->assertFalse($fact($line('70600000', 'Ventes'), $line('70600000', '')), 'un nom vide ne fait pas passer un nom faux');

		$plans = ['5121200' => ['banque' => [1]], '512' => ['banques' => [1]]];
		$fact = fn(array $new, array $old) => RejeuLib::getArchiveFacts(ArchiveSetting::JOURNAL, \util\CsvLib::toCsv([['En-tête'], $new]), \util\CsvLib::toCsv([['En-tête'], $old]), 1, '2025-12-31', '2026-11-14', $plans)['onlyAccountNames'];
		$this->assertTrue($fact($line('51212000', 'Banque'), $line('51212000', '')), 'le plus long préfixe que porte le plan');
		$this->assertFalse($fact($line('51212000', 'Banques'), $line('51212000', '')), 'et pas un préfixe plus court');

	}

	/**
	 * Le bilan archivé avant c8cf7cc2ae pouvait porter un libellé d'écriture : seul le nouveau nom se vérifie.
	 */
	public function testArchiveBalanceSheetNamesFact(): void {

		$plans = ['455' => ['associés' => [1]]];
		$csv = fn(array ...$lines) => \util\CsvLib::toCsv([array_fill(0, 10, 'En-tête'), ...$lines]);
		$line = fn(string $name, string $net = '10') => ['455', $name, '10', '0', $net, '', '', '', '', ''];
		$liability = fn(string $name) => ['', '', '', '', '', '455', $name, '10', '0', '10'];
		$facts = fn(string $kind, string $new, string $old) => RejeuLib::getArchiveFacts($kind, $new, $old, 1, '2025-12-31', '2026-11-14', $plans);

		$this->assertTrue($facts(ArchiveSetting::CLOSING, $csv($line('Associés')), $csv($line('Apport de mars')))['namesFromYearPlan'], 'l\'ancien nom n\'est dans aucun plan');
		$this->assertFalse($facts(ArchiveSetting::CLOSING, $csv($line('Apport de mars')), $csv($line('Associés')))['namesFromYearPlan'], 'un nom faux reste refusé');
		$this->assertFalse($facts(ArchiveSetting::CLOSING, $csv($line('Associés', '11')), $csv($line('Apport')))['namesFromYearPlan'], 'un montant changé avec le nom');
		$this->assertFalse($facts(ArchiveSetting::JOURNAL, $csv($line('Associés')), $csv($line('Apport')))['namesFromYearPlan'], 'le journal garde la règle de l\'ancien nom connu');

		$ten = fn(array $line) => \util\CsvLib::toCsv([array_fill(0, 10, 'En-tête'), $line]);
		$this->assertTrue($facts(ArchiveSetting::CLOSING, $ten($line('Associés')), $ten($line('Apport')))['namesFromYearPlan'], 'dix colonnes, à l\'actif');
		$this->assertTrue($facts(ArchiveSetting::CLOSING, $ten($liability('Associés')), $ten($liability('Apport')))['namesFromYearPlan'], 'dix colonnes, au passif');
		$this->assertFalse($facts(ArchiveSetting::CLOSING, $ten($line('Autre')), $ten($line('Apport')))['namesFromYearPlan'], 'dix colonnes, un nom faux');

	}

	public function testArchiveFecColumns(): void {

		$line = function(array $set = []) {
			return array_replace(['VE', 'Ventes', '1', '20250101', '10800000', 'Nom', '', '', 'F1', '20250101', 'Vente', '10,00', '', 'AA', '20250301', '20250101', '10,00', 'EUR', '20250201', 'VIR'], $set);
		};
		$fact = fn(array $new, array $old) => RejeuLib::getArchiveFacts(ArchiveSetting::FEC, \util\CsvLib::toCsv([['En-tête'], ...$new]), \util\CsvLib::toCsv([['En-tête'], ...$old]), 1, '2025-12-31', '2026-09-21', [])['sameEntries'];

		$old = $line([4 => '108']);

		$this->assertTrue($fact([$line()], [$old]), 'un numéro complété');
		$this->assertTrue($fact([$line()], [$line([0 => '', 1 => '', 9 => ''])]), 'le journal et la date de pièce, vides à l\'archive');
		$this->assertFalse($fact([$line([4 => '10820000'])], [$line()]), 'un compte remplacé par un autre');

		foreach([0 => 'AC', 1 => 'Achats', 9 => '20250102', 6 => 'C12', 8 => 'F2', 13 => 'AB', 14 => '20250302', 17 => 'USD', 16 => '11,00', 18 => '20250202', 19 => 'CHQ'] as $column => $value) {
			$this->assertFalse($fact([$line([$column => $value])], [$line()]), 'colonne '.$column.' changée');
		}

		$this->assertTrue($fact([$line([16 => '-10,00'])], [$line()]), 'le montant en devise prend le signe de son sens');

		$full = $line([20 => '']);
		$this->assertTrue($fact([$full], [$full]), 'vingt et une colonnes des deux côtés');
		$this->assertFalse($fact([array_slice($line([19 => '']), 0, 19)], [$line([19 => ''])]), 'une colonne de moins, vide');
		$this->assertFalse($fact([[...$full, '']], [$full]), 'une colonne de trop');
		$this->assertFalse($fact([$line([20 => 'X'])], [$full]), 'la vingt et unième changée');

		// Le numéro le plus long se sert le premier : « 28 » pris d'abord laisserait « 281 » sans ligne
		$this->assertTrue($fact([$line([4 => '28100000']), $line([4 => '28200000'])], [$line([4 => '28']), $line([4 => '281'])]), 'deux numéros emboîtés');

	}

	public function testArchiveBalanceGroupingFact(): void {

		$plans = ['621' => ['personnel extérieur' => [1]], '622' => ['honoraires' => [1]], '6220' => ['commissions' => [1]], '6221' => ['redevances' => [2]], '623' => ['publicité' => [1]]];
		$csv = fn(array ...$lines) => \util\CsvLib::toCsv([['Compte', 'Libellé', 'D', 'C', 'SD', 'SC'], ...$lines]);
		$fact = fn(string $new, string $old) => RejeuLib::getArchiveFacts(ArchiveSetting::BALANCE, $new, $old, 1, '2025-12-31', '2026-08-23', $plans)['onlyFinerGrouping'];

		$kept = ['706', 'Ventes', '0', '30', '', '30'];
		$old = $csv(['62', 'Autres services', '547,7', '0', '547,7', ''], $kept);
		$first = ['621', 'Personnel extérieur', '520', '0', '520', ''];
		$second = ['622', 'Honoraires', '27,7', '0', '27,7', ''];

		$this->assertTrue($fact($csv($first, $second, $kept), $old), 'deux lignes à trois chiffres, à sommes égales');
		$this->assertTrue($fact($csv($first, ['622', 'Commissions', '27,7', '0', '27,7', ''], $kept), $old), 'le nom d\'un sous-compte');
		$this->assertFalse($fact($csv($first, ['622', 'Redevances', '27,7', '0', '27,7', ''], $kept), $old), 'le nom d\'un sous-compte d\'un autre exercice seulement');
		$this->assertFalse($fact($csv($first, ['622', 'Publicité', '27,7', '0', '27,7', ''], $kept), $old), 'le nom d\'un compte voisin');
		$this->assertFalse($fact($csv($first, ['622', 'Honoraires', '28,7', '0', '28,7', ''], $kept), $old), 'un débit d\'un euro de plus');
		$this->assertFalse($fact($csv($first, ['622', 'Honoraires', '27,7', '1', '26,7', ''], $kept), $old), 'un crédit apparu');
		$this->assertFalse($fact($csv($first, ['622', 'Honoraires', '27,7', '0', '', '27,7'], $kept), $old), 'un solde passé de l\'autre côté');
		$this->assertFalse($fact($csv($first, ['622', 'Autre chose', '27,7', '0', '27,7', ''], $kept), $old), 'un nom qui n\'est pas celui du compte');
		$this->assertFalse($fact($csv($first, $second, $kept), $csv(['62', 'Autres services', '547,7', '0', '', '547,7'], $kept)), 'un solde archivé du mauvais côté');
		$this->assertFalse($fact($csv($first, $second), $old), 'une ligne perdue');
		$this->assertFalse($fact($csv($first, ['6220', 'Commissions', '27,7', '0', '27,7', ''], $kept), $old), 'un numéro à quatre chiffres');
		$this->assertFalse($fact($csv($first, $second, $kept, ['701', 'Autre', '1', '0', '1', '']), $old), 'une ligne en plus hors du groupe');
		$this->assertFalse($fact($old, $old), 'sans regroupement, rien à couvrir');

		$plans = ['409' => ['fournisseurs débiteurs' => [1]], '411' => ['clients' => [1]]];
		$fact = fn(string $new, string $old) => RejeuLib::getArchiveFacts(ArchiveSetting::BALANCE, $new, $old, 1, '2025-12-31', '2026-08-23', $plans)['onlyFinerGrouping'];
		$this->assertTrue($fact(
			$csv(['409', 'Fournisseurs débiteurs', '1010', '0', '1010', ''], ['411', 'Clients', '580', '0', '580', '']),
			$csv(['4', 'Tiers', '1010', '0', '1010', ''], ['41', 'Clients et comptes rattachés', '580', '0', '580', '']),
		), 'la classe la plus précise prend ses comptes la première');

	}

	public function testArchiveUnnettedVatFact(): void {

		$header = ['N', 'Actif', 'Brut', 'Amort', 'Net', 'N', 'Passif', 'Brut', 'Amort', 'Net'];
		$csv = fn(array ...$lines) => \util\CsvLib::toCsv([$header, ...$lines]);
		$fact = fn(string $new, string $old) => RejeuLib::getArchiveFacts(ArchiveSetting::CLOSING, $new, $old, 1, '2025-12-31', '2026-09-21', ['445' => ['tva' => [1]]])['onlyUnnettedVat'];
		$sheet = fn(string $vat, string $total, string $debtVat, string $debts, string $liabilities, string $net, string $client = '100') => $csv(
			['411', 'Clients', $client, '0', $client, '101', 'Capital', '1391', '0', '1391'],
			['445', 'TVA', $vat, '0', $vat, '445', 'TVA', $debtVat, '0', $debtVat],
			['', 'Total circulant', $total, '0', $total, '', 'Total dettes', $debts, '0', $debts],
			['', 'Total actif', $total, '0', $total, '', 'Total passif', $liabilities, '0', $net],
		);

		$old = $sheet('1391', '1491', '', '0', '1491', '0');
		$new = $sheet('4133', '4233', '2742', '2742', '4233', '4233');

		$this->assertTrue($fact($new, $old), 'les deux côtés de la TVA montent du même montant, le net du passif se remplit');
		$this->assertTrue($fact($sheet('1391', '1491', '', '0', '1491', '1491'), $old), 'le seul net du passif');
		$this->assertFalse($fact($sheet('4133', '4233', '2700', '2700', '4191', '4191'), $old), 'les deux côtés montent de montants différents');
		$this->assertFalse($fact($sheet('4133', '4333', '2742', '2742', '4233', '4233'), $old), 'un total d\'actif qui ne suit pas');
		$this->assertFalse($fact($sheet('4133', '4233', '2742', '2742', '4233', '4000'), $old), 'un net du passif qui n\'égale pas son brut');
		$this->assertFalse($fact($sheet('4133', '4233', '2742', '2742', '4233', '4233', '101'), $old), 'un autre compte changé');
		$this->assertFalse($fact($old, $old), 'sans changement, rien à couvrir');
		$this->assertFalse($fact($old, $new), 'ni une TVA qui se compense à nouveau');

		$rows = fn(array $vat, array $debtVat, array $totals, string $class = '445', string $name = 'TVA', string $label = 'Total dettes') => $csv(
			['411', 'Clients', '100', '0', '100', '101', 'Capital', '1391', '0', '1391'],
			[$class, $name, ...$vat, $class, $name, ...$debtVat],
			['', 'Total circulant', ...$totals[0], '', $label, ...$totals[1]],
			['', 'Total actif', ...$totals[2], '', 'Total passif', ...$totals[3]],
		);
		$before = $rows(['1391', '0', '1391'], ['', '', ''], [['1491', '0', '1491'], ['0', '0', '0'], ['1491', '0', '1491'], ['1491', '0', '0']]);
		$raised = [['4233', '0', '4233'], ['2742', '0', '2742'], ['4233', '0', '4233'], ['4233', '0', '4233']];
		$vat = ['4133', '0', '4133'];
		$debtVat = ['2742', '0', '2742'];

		$this->assertTrue($fact($rows($vat, $debtVat, $raised), $before), 'le même cas, lignes écrites à part');
		$this->assertFalse($fact($rows($vat, $debtVat, $raised, name: 'FAUX'), $before), 'un nom de 445 faux');
		$this->assertFalse($fact($rows($vat, $debtVat, $raised, class: '4459'), $before), 'une autre classe que la TVA');
		$this->assertFalse($fact($rows($vat, $debtVat, $raised, label: 'Autre total'), $before), 'un libellé de total changé');
		$this->assertFalse($fact($rows($vat, $debtVat, [['1491', '0', '1491'], $raised[1], $raised[2], $raised[3]]), $before), 'un total de rubrique qui ne suit pas le 445');
		$this->assertFalse($fact($rows(['4133', '5', '4133'], $debtVat, $raised), $before), 'un amortissement apparu sur le 445');

	}


	/**
	 * Les deux changements du registre : des fiches acquises après la clôture en sortent, la valeur nette fiscale
	 * change de formule.
	 */
	public function testArchiveRegisterFacts(): void {

		$line = fn(string $acquisition, string $net = '800', string $fiscal = '800') => ['21540000', 'Bien', $acquisition, $acquisition, 'L/L', '60', '1000', '0', '200', '200', '0', $net, '0', '0', '0', '0', $fiscal];

		$facts = fn(array $new, array $old, string $archivedAt = '2026-11-19 20:00:00') => RejeuLib::getArchiveFacts(ArchiveSetting::ASSETS, \util\CsvLib::toCsv([['En-tête'], ...$new]), \util\CsvLib::toCsv([['En-tête'], ...$old]), 1, '2025-12-31', $archivedAt, []);

		$kept = $line('01/03/2025');
		$after = $line('07/01/2026');

		$this->assertTrue($facts([$kept], [$kept, $after])['onlyLostAfterClose'], 'une fiche acquise après la clôture sort du registre');
		$this->assertTrue($facts([], [$after])['onlyLostAfterClose'], 'jusqu\'au registre vide');
		$this->assertFalse($facts([], [$kept])['onlyLostAfterClose'], 'une fiche acquise avant la clôture ne sort pas');
		$this->assertFalse($facts([$kept, $line('02/03/2025')], [$kept, $after])['onlyLostAfterClose'], 'une ligne en plus n\'est pas couverte');
		$this->assertFalse($facts([$kept], [])['onlyLostAfterClose'], 'un registre archivé vide qui gagne une ligne non plus');
		$this->assertFalse($facts([$line('01/03/2025', '800', '850')], [$kept, $after])['onlyLostAfterClose'], 'ni une valeur changée');

		$fiscal = $line('01/03/2025', '800', '850');
		$this->assertTrue($facts([$fiscal], [$kept])['onlyFiscalNetValue'], 'seule la valeur nette fiscale change');
		$this->assertTrue($facts([$fiscal], [$kept, $after])['onlyFiscalNetValue'], 'avec une fiche acquise après la clôture');
		$this->assertFalse($facts([$fiscal], [$kept, $after], '2026-12-03 10:00:00')['onlyFiscalNetValue'], 'qu\'un registre archivé après 09c9ad0e59 n\'a pas à perdre');
		$this->assertFalse($facts([$line('01/03/2025', '801', '850')], [$kept])['onlyFiscalNetValue'], 'la valeur nette comptable ne change pas');
		$this->assertFalse($facts([$fiscal], [$line('01/03/2025', '800', '700')])['onlyFiscalNetValue'], 'l\'ancienne valeur fiscale était la valeur nette comptable');
		$this->assertFalse($facts([$fiscal, $kept], [$kept])['onlyFiscalNetValue'], 'aucune ligne en plus');
		$this->assertFalse($facts([$kept], [$kept])['onlyFiscalNetValue'], 'sans changement, rien à couvrir');

		$this->assertTrue($facts([$line('01/03/2025', '800', '-0,01')], [$kept])['onlyFiscalNetValue'], 'un centime sous zéro');
		$this->assertFalse($facts([$line('01/03/2025', '800', '-9999')], [$kept])['onlyFiscalNetValue'], 'une valeur fiscale négative');
		$this->assertFalse($facts([$line('01/03/2025', '800', '10000')], [$kept])['onlyFiscalNetValue'], 'au-dessus du prix de revient');
		$this->assertFalse($facts([$line('31/12/2025')], [$line('31/12/2025'), $line('31/12/2025')])['onlyLostAfterClose'], 'une fiche acquise le jour de la clôture ne sort pas');

		$renamed = fn(string $header) => RejeuLib::getArchiveFacts(ArchiveSetting::ASSETS, \util\CsvLib::toCsv([[$header], $fiscal]), \util\CsvLib::toCsv([['En-tête'], $kept]), 1, '2025-12-31', '2026-11-19', []);
		$this->assertFalse($renamed('Autre')['onlyFiscalNetValue'], 'un en-tête changé n\'est pas couvert');

		$other = $line('01/03/2025', '900', '900');
		$this->assertTrue($facts([$line('01/03/2025', '900', '950'), $fiscal], [$kept, $other])['onlyFiscalNetValue'], 'deux fiches du même jour sorties dans un autre ordre');

	}

	public function testArchiveBalanceSheetColumns(): void {

		$ten = \util\CsvLib::toCsv([array_fill(0, 10, 'x')]);
		$twelve = \util\CsvLib::toCsv([array_fill(0, 12, 'x')]);

		$this->assertTrue(RejeuLib::isAccountsBalanceSheet('closing', $ten, '2026-09-21 10:00:00'), 'dix colonnes : la présentation par comptes');
		$this->assertFalse(RejeuLib::isAccountsBalanceSheet('closing', $twelve, '2026-09-21 10:00:00'), 'douze : le modèle');
		$this->assertFalse(RejeuLib::isAccountsBalanceSheet('journal', $ten, '2026-09-21 10:00:00'), 'le journal a dix colonnes et n\'est pas un bilan');
		$this->assertFalse(RejeuLib::isAccountsBalanceSheet('closing', $ten, RejeuLib::BALANCE_SHEET_POSTS_AT), 'dix colonnes après la présentation au modèle : un écart à voir');

	}

	/**
	 * Le contrôle des archives régénère un bilan à dix colonnes dans sa présentation, quand l'exercice a un modèle.
	 */
	public function testArchiveBalanceSheetReplayed(): void {

		[$eFinancialYear] = $this->stageSigGrant(1984);

		$csv = RejeuLib::generateBalanceSheetAsArchived($eFinancialYear, ArchiveSetting::BALANCE_SHEET);

		$numbers = [];

		foreach(array_slice(explode("\n", $csv), 1) as $row) {
			$cells = str_getcsv($row, ';', '"', '');
			$numbers = [...$numbers, ...array_filter([$cells[0], $cells[5]])];
		}

		// Une archive d'avant le modèle lisait le bilan à trois chiffres, sans le détail des comptes
		$this->assertTrue($numbers !== [], 'des numéros de compte sont lus');
		$this->assertEquals([], array_values(array_filter($numbers, fn(string $number) => strlen($number) > 3)));

		$eArchive = new Archive([
			'reason' => Archive::CLOSING,
			'financialYear' => $eFinancialYear,
			'from' => $eFinancialYear['startDate'],
			'to' => $eFinancialYear['endDate'],
			'createdAt' => '2026-09-21 10:00:00',
			'createdBy' => \user\User::model()->select(['id'])->sort(['id' => SORT_ASC])->get(),
		]);

		// Une archive d'avant le modèle : le produit ne l'écrit plus
		Archive::model()->insert($eArchive);

		$eArchiveDocument = new ArchiveDocument(['type' => ArchiveSetting::BALANCE_SHEET, 'archive' => $eArchive]);
		$current = ArchiveDocumentLib::generate($eArchiveDocument);
		$this->assertEquals(12, count(str_getcsv(explode("\n", $current)[0], ';', '"', '')), 'l\'exercice a un modèle, sans quoi le cas ne prouve rien');

		$eArchiveDocument['csv'] = $csv;
		$eArchiveDocument['sha256'] = hash('sha256', $csv);
		ArchiveDocument::model()->insert($eArchiveDocument);

		$result = ['gaps' => [], 'counts' => array_fill_keys(RejeuLib::CHECKS, 0)];
		new \ReflectionMethod(RejeuLib::class, 'checkArchives')->invokeArgs(NULL, [&$result]);

		$this->assertEquals([], array_values(array_filter($result['gaps'], fn(array $gap) => $gap['financialYear'] === $eFinancialYear['id'])));

	}

	/**
	 * Un bilan lit ailleurs le nom d'un compte que le plan de son exercice n'a pas.
	 */
	public function testAccountAddedToAnotherYear(): void {

		[$eFinancialYear, $eFinancialYearOther] = $this->stageSigGrant(1982);

		$count = fn() => RejeuLib::countMovedSince($eFinancialYear, '2020-01-01 00:00:00')['accountsElsewhere'];
		$add = function(string $class) use($eFinancialYearOther) {
			// Un compte posé tel quel : seuls sa classe, son exercice et sa date de création comptent ici
			$eAccount = new \account\Account(['class' => $class, 'description' => 'Compte ajouté', 'financialYear' => $eFinancialYearOther]);
			\account\Account::model()->insert($eAccount);
		};

		\account\Account::model()
			->whereClass('706')
			->whereFinancialYear($eFinancialYearOther)
			->delete();

		$before = $count();

		$add('706');
		$this->assertEquals($before, $count(), 'le 706 que le plan de l\'exercice a déjà');

		$add('706000');
		$add('70600');
		$this->assertEquals($before + 2, $count(), 'deux comptes que seul l\'autre plan porte, et que les écritures emploient');

		$add('7069');
		$this->assertEquals($before + 2, $count(), 'un compte sans écriture ne change rien');

	}

	public function testIntendedRules(): void {

		$facts = RejeuLib::getOpeningFacts('108', 0.0, 0.0, NULL, []) + RejeuLib::getVatFacts([], [], [], 0.0, '2026-01-01') + RejeuLib::getArchiveFacts(ArchiveSetting::FEC, '', '', 1, '', '', []);

		foreach(RejeuLib::INTENDED_RULES as $index => $rule) {
			$this->assertEquals(1, preg_match('/^[0-9a-f]{40}$/', $rule['commit']), 'entrée '.$index.' : un commit entier');
			$this->assertEquals(1, preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', $rule['date']), 'entrée '.$index.' : une date de commit');
			$this->assertTrue(in_array($rule['check'], RejeuLib::CHECKS, TRUE), 'entrée '.$index.' : un contrôle connu');
			$this->assertTrue($rule['keys'] !== [], 'entrée '.$index.' : au moins une clé, une entrée ne couvre jamais tout un contrôle');
			$this->assertTrue(isset($rule['bound']) === FALSE or array_key_exists($rule['bound'], $facts), 'entrée '.$index.' : une borne qu\'un contrôle établit');
			$this->assertTrue(isset($rule['bound']) or ($rule['isSameLines'] ?? FALSE), 'entrée '.$index.' : une borne, ou le même nombre de lignes');
		}

	}

	public function testChecks(): void {

		$this->assertEquals([RejeuLib::OPENING, RejeuLib::RESULT], RejeuLib::getChecks([RejeuLib::RESULT]), 'le résultat demandé seul fait jouer les à-nouveaux, qui le portent');
		$this->assertEquals([RejeuLib::FEC, RejeuLib::FEC_ORDER], RejeuLib::getChecks([RejeuLib::FEC_ORDER]), 'l\'ordre des numéros fait jouer le FEC');
		$this->assertEquals([RejeuLib::VAT], RejeuLib::getChecks([RejeuLib::VAT]), 'un contrôle autonome joue seul');
		$this->assertEquals(NULL, RejeuLib::getChecks([RejeuLib::VAT, 'tvaa']), 'un nom inconnu arrête, il ne s\'écarte pas sans le dire');

	}

	public function testReprise(): void {

		$this->assertTrue(RejeuLib::isReprise(1, 0, 0), 'un import terminé');
		$this->assertTrue(RejeuLib::isReprise(0, 10, 6), 'plus de la moitié des lignes importées');
		$this->assertFalse(RejeuLib::isReprise(0, 10, 5), 'la moitié tout juste ne suffit pas');
		$this->assertFalse(RejeuLib::isReprise(0, 0, 0), 'un exercice vide');

	}

	public function testHasDatabase(): void {

		$this->assertTrue(RejeuLib::hasDatabase($this->eStructure), 'la structure du décor a sa base');

		// Un identifiant qu'aucune structure ne porte : sa base n'existe sur aucun serveur
		$this->assertFalse(RejeuLib::hasDatabase(new \structure\Structure(['id' => 2147483647])), 'une structure sans base se compte à part, sans ligne ERREUR');

	}

	/**
	 * Une ligne de proposition tenue en mémoire, avec ce que getEntryBalanceCorrections() lit.
	 */
	private function proposal(string $accountLabel, float $amount, ?string $entryKey, string $entryRule, float $entryHtRatio = 1.0): \journal\Operation {

		return new \journal\Operation([
			'accountLabel' => $accountLabel,
			'type' => \journal\Operation::DEBIT,
			'amount' => $amount,
			'entryKey' => $entryKey,
			'entryRule' => $entryRule,
			'entryProposed' => $amount,
			'entryHtRatio' => $entryHtRatio,
		]);

	}

	public function testEntryBalanceCorrections(): void {

		$cOperationProposal = new \Collection([
			$this->proposal('31000000', 1000.0, 'stock-31000000', EntryBalanceLib::RULE_STOCK),
			$this->proposal('41100000', 50.0, NULL, EntryBalanceLib::RULE_RECEIVABLE),
			$this->proposal('41100000', 120.0, 'receivable-1', EntryBalanceLib::RULE_RECEIVABLE, 100 / 120),
			$this->proposal('41100000', 60.0, 'receivable-2', EntryBalanceLib::RULE_RECEIVABLE),
		]);

		$this->assertEquals([], RejeuLib::getEntryBalanceCorrections($cOperationProposal, ['31000000' => -1000.0, '41100000' => -230.0]), 'une ouverture écrite telle que proposée n\'a aucune correction');

		$this->assertEquals(['stock-31000000' => 600.0], RejeuLib::getEntryBalanceCorrections($cOperationProposal, ['31000000' => -600.0]), 'un stock prend la valeur que porte son compte');
		$this->assertEquals(['stock-31000000' => 0.0], RejeuLib::getEntryBalanceCorrections($cOperationProposal, []), 'un stock retenu à zéro n\'a plus de ligne');
		$this->assertEquals([], RejeuLib::getEntryBalanceCorrections($cOperationProposal, ['31000000' => 10.0]), 'un stock au crédit n\'est pas une valeur retenue');

		$corrections = RejeuLib::getEntryBalanceCorrections($cOperationProposal, ['31000000' => -1000.0, '49100000' => 37.92]);
		$this->assertEquals(['receivable-1'], array_keys($corrections), 'la dépréciation va à la première créance corrigeable, pas à la créance saisie à la main');
		$this->assertEquals(37.92, round((120.0 - $corrections['receivable-1']) * 100 / 120, 2), 'applyCorrections() en retrouve la dépréciation hors taxes au centime');

		$corrections = RejeuLib::getEntryBalanceCorrections($cOperationProposal, ['31000000' => -1000.0, '49100000' => 130.0]);
		$this->assertEquals(['receivable-1', 'receivable-2'], array_keys($corrections), 'au-delà de la part hors taxes d\'une créance, la suivante porte le reste');
		$this->assertEquals([0.0, 30.0], [round($corrections['receivable-1'], 2), round($corrections['receivable-2'], 2)], 'la première retenue à zéro, la seconde à 30');

		$corrections = RejeuLib::getEntryBalanceCorrections($cOperationProposal, ['31000000' => -1000.0, '49100000' => 500.0]);
		$this->assertEquals([0.0, 0.0], [round($corrections['receivable-1'], 2), round($corrections['receivable-2'], 2)], 'un 491 qu\'aucune créance ne porte en entier ne les fait pas descendre sous zéro');

		$this->assertEquals([], RejeuLib::getEntryBalanceCorrections($cOperationProposal, ['31000000' => -1000.0, '49100000' => -20.0]), 'un 491 au débit n\'est pas une dépréciation');

	}

	/**
	 * Un micro-BA tenu en compta complète, clos, puis un premier exercice au réel en trésorerie : un stock et une
	 * créance constatée à la clôture, au journal extournable, tous deux corrigeables, et une créance saisie à la
	 * main, qui ne l'est pas.
	 */
	private function stageEntryBalance(int $year): array {

		$eUser = $this->setMemberOnline();

		$fw = new \FailWatch();

		$eJournalCodeReversable = new \journal\JournalCode();
		$eJournalCodeReversable->build(\journal\JournalCodeLib::getPropertiesCreate(), ['code' => 'CST', 'name' => 'Constatations', 'isReversable' => TRUE]);

		$fw->validate();

		\journal\JournalCodeLib::create($eJournalCodeReversable);

		$properties = [
			'accountingMode' => FinancialYear::ACCOUNTING,
			'accountingType' => FinancialYear::CASH,
			'plan' => FinancialYear::AGRICULTURAL,
			'legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL,
		];

		$eFinancialYearPrevious = FinancialYearLib::initializeFirst($this->eStructure, ['startDate' => $year.'-01-01', 'endDate' => $year.'-12-31', 'taxSystem' => FinancialYear::MICRO_BA] + $properties, origin: 'onboarding');
		$eFinancialYearNext = FinancialYearLib::initializeFirst($this->eStructure, ['startDate' => ($year + 1).'-01-01', 'endDate' => ($year + 1).'-12-31', 'taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE] + $properties, origin: 'onboarding');

		$eJournalCodeOd = \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD);

		$hashWrite = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
		$hashAccrual = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_ACCRUAL);

		foreach([
			['31', '31000000', \journal\Operation::DEBIT, 1000.00, $hashWrite, $eJournalCodeOd],
			['108', '10800000', \journal\Operation::CREDIT, 1000.00, $hashWrite, $eJournalCodeOd],
			['512', '51200000', \journal\Operation::DEBIT, 500.00, $hashWrite, $eJournalCodeOd],
			['706', '70600000', \journal\Operation::CREDIT, 500.00, $hashWrite, $eJournalCodeOd],
			['411', '41100000', \journal\Operation::DEBIT, 100.00, $hashAccrual, $eJournalCodeReversable],
			['706', '70600000', \journal\Operation::CREDIT, 100.00, $hashAccrual, $eJournalCodeReversable],
			['411', '41100000', \journal\Operation::DEBIT, 50.00, $hashWrite, $eJournalCodeOd],
			['108', '10800000', \journal\Operation::CREDIT, 50.00, $hashWrite, $eJournalCodeOd],
		] as [$accountNumber, $accountLabel, $type, $amount, $hash, $eJournalCode]) {

			// Le décor pose les écritures d'un exercice déjà clos, que la saisie refuserait : build() y vérifierait
			// la date dans un exercice ouvert et l'équilibre de chaque pièce, que ce décor équilibre dans son ensemble.
			$eOperation = new \journal\Operation([
				'financialYear' => $eFinancialYearPrevious,
				'journalCode' => $eJournalCode,
				'accountNumber' => $accountNumber,
				'accountLabel' => $accountLabel,
				'date' => $year.'-12-31',
				'description' => 'Décor rejeu',
				'document' => 'D-rejeu',
				'documentDate' => $year.'-12-31',
				'amount' => $amount,
				'type' => $type,
				'hash' => $hash,
				'createdBy' => $eUser,
			]);

			$eOperation['occurredAt'] ??= $eOperation['date'];
			\journal\Operation::model()->insert($eOperation);

		}

		// La clôture passe les refus de `ClosingLib::CLOSE_REFUSALS`, que ce décor n'a pas à rejouer : seul compte
		// l'état clos.
		FinancialYear::model()->update($eFinancialYearPrevious, ['status' => FinancialYear::CLOSE, 'closeDate' => ($year + 1).'-02-01']);
		$eFinancialYearPrevious['status'] = FinancialYear::CLOSE;
		$eFinancialYearPrevious['closeDate'] = ($year + 1).'-02-01';

		return [$eFinancialYearPrevious, $eFinancialYearNext];

	}

	/**
	 * createdBy vaut l'utilisateur connecté, que la ligne de commande n'a pas.
	 */
	private function setMemberOnline(): \user\User {

		$eUser = \user\User::model()
			->select(['id'])
			->whereId(\structure\Member::model()->select('user')->whereStructure($this->eStructure)->getValue('user'))
			->get();

		\user\ConnectionLib::setOnline($eUser);

		return $eUser;

	}

	/**
	 * Un livre des recettes au micro-BA, clos, assujetti ou non, puis un premier exercice au réel, tenu en trésorerie
	 * ou à l'engagement, et deux comptes bancaires sur le même numéro, comme le décor de EntryBalanceBookFixtureTest.
	 */
	private function stageBookEntryBalance(int $year, bool $hasVat, string $accountingType = FinancialYear::CASH): array {

		$this->setMemberOnline();

		$cBankAccount = new \Collection();

		foreach([1, 2] as $position) {

			$eBankAccount = new \bank\BankAccount([
				'description' => 'Compte bancaire du rejeu '.$year.'-'.$position,
				'accountNumber' => \account\AccountSetting::BANK_ACCOUNT_CLASS,
			]);

			\bank\BankAccountLib::create($eBankAccount);

			$cBankAccount->append($eBankAccount);

		}

		$financialYears = [];

		foreach([[$year, FinancialYear::MICRO_BA, FinancialYear::CASH_RECEIPTS, FinancialYear::CASH], [$year + 1, FinancialYear::BA_REEL_SIMPLIFIE, FinancialYear::ACCOUNTING, $accountingType]] as [$yearCreated, $taxSystem, $accountingMode, $accountingTypeCreated]) {

			$eFinancialYear = FinancialYearLib::initializeFirst($this->eStructure, [
				'startDate' => $yearCreated.'-01-01',
				'endDate' => $yearCreated.'-12-31',
				'taxSystem' => $taxSystem,
				'accountingMode' => $accountingMode,
				'accountingType' => $accountingTypeCreated,
				'plan' => FinancialYear::AGRICULTURAL,
				'legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL,
			], origin: 'onboarding');

			$financialYears[] = FinancialYear::model()->select(FinancialYear::getSelection())->whereId($eFinancialYear['id'])->get();

		}

		[$eFinancialYearPrevious, $eFinancialYearNext] = $financialYears;

		// La réponse, oui ou non : celle d'un livre posé avant s'arrête avec son année, et la suivante se lit « pas de réponse »
		$eConfiguration = clone $this->eStructure->conf();

		$fw = new \FailWatch();

		$eConfiguration->build(['hasVat'], ['hasVat' => $hasVat ? '1' : '0']);

		$fw->validate();

		\structure\ConfigurationLib::updateHasVatForPeriod($eConfiguration, $eFinancialYearPrevious['startDate'], $eFinancialYearPrevious['endDate']);

		$this->assertEquals($hasVat, \structure\ConfigurationLib::getConfigurationForDate($this->eStructure, 'hasVat', $eFinancialYearPrevious['startDate']), 'le livre de '.$year.', '.($hasVat ? 'assujetti' : 'non assujetti').' : l\'assujettissement lu à son premier jour');

		// La clôture d'un livre n'écrit rien que l'ouverture lise : seul compte l'état clos.
		FinancialYear::model()->update($eFinancialYearPrevious, ['status' => FinancialYear::CLOSE, 'closeDate' => ($year + 1).'-02-01']);
		$eFinancialYearPrevious['status'] = FinancialYear::CLOSE;
		$eFinancialYearPrevious['closeDate'] = ($year + 1).'-02-01';

		FinancialYearLib::deleteCache($this->eStructure);

		return [$eFinancialYearPrevious, $eFinancialYearNext, $cBankAccount];

	}

	/**
	 * Les écarts du contrôle bilan-entree, tels que checkOpening() les compose, sur des à-nouveaux donnés.
	 */
	private function getEntryBalanceGaps(FinancialYear $eFinancialYearPrevious, FinancialYear $eFinancialYearNext, array $base): array {

		$cOperationProposal = OpeningLib::getRetainedEarningsToWrite($eFinancialYearPrevious, $eFinancialYearNext, 'rejeu');

		return RejeuLib::compareAmounts(RejeuLib::sumByAccount(RejeuLib::getEntryBalanceExpected($eFinancialYearPrevious, $eFinancialYearNext, $cOperationProposal, $base)), $base);

	}

	private function getOpeningBase(FinancialYear $eFinancialYearNext): array {

		return RejeuLib::sumByAccount(\journal\Operation::model()
			->select(['accountLabel', 'amount', 'type'])
			->whereFinancialYear($eFinancialYearNext)
			->whereIsOpening(TRUE)
			->getCollection());

	}

	/**
	 * Le stock retenu à 600 et la créance constatée de 100 retenue à 60 : l'ouverture écrit le 31 à 600, 40 au
	 * 491 et 440 au 108, que le rejeu attend. Une ligne qu'aucune correction n'explique reste un écart.
	 */
	public function testEntryBalanceWithCorrections(): void {

		[$eFinancialYearPrevious, $eFinancialYearNext] = $this->stageEntryBalance(1994);

		if($this->assertDecorPresent(EntryBalanceLib::isEntryBalance($eFinancialYearPrevious, $eFinancialYearNext), 'un bilan d\'entrée après un micro-BA en compta complète') === FALSE) {
			return;
		}

		$cOperationProposal = EntryBalanceLib::getProposal($eFinancialYearPrevious, $eFinancialYearNext);
		$keyProven = $cOperationProposal->find(fn($eOperation) => $eOperation['entryRule'] === EntryBalanceLib::RULE_RECEIVABLE and $eOperation['entryKey'] !== NULL)->first()['entryKey'] ?? NULL;

		if($this->assertDecorPresent($keyProven !== NULL, 'une créance corrigeable') === FALSE) {
			return;
		}

		$corrections = EntryBalanceLib::buildCorrections($eFinancialYearPrevious, $eFinancialYearNext, ['amount' => ['stock-31000000' => '600', $keyProven => '60']]);

		OpeningLib::open($eFinancialYearPrevious, $eFinancialYearNext, [], $corrections);

		$base = $this->getOpeningBase($eFinancialYearNext);

		$this->assertEquals([-600.0, 40.0], [$base['31000000'] ?? 0.0, $base['49100000'] ?? 0.0], 'le décor : le stock à sa valeur retenue, l\'écart de la créance au 491');

		$this->assertEquals([], $this->getEntryBalanceGaps($eFinancialYearPrevious, $eFinancialYearNext, $base), 'une ouverture corrigée par la structure ne fait aucun écart');

		$this->assertEquals(['51200000'], array_column($this->getEntryBalanceGaps($eFinancialYearPrevious, $eFinancialYearNext, ['51200000' => $base['51200000'] - 10.0] + $base), 'key'), 'une ligne qu\'aucune correction n\'explique reste un écart, et seule');
		$this->assertEquals(['10800000'], array_column($this->getEntryBalanceGaps($eFinancialYearPrevious, $eFinancialYearNext, ['10800000' => $base['10800000'] + 5.0] + $base), 'key'), 'un compte de l\'exploitant qui ne suit pas les corrections reste un écart');
		$this->assertEquals(['10800000', '49100000'], array_column($this->getEntryBalanceGaps($eFinancialYearPrevious, $eFinancialYearNext, ['49100000' => 200.0] + $base), 'key'), 'un 491 au-delà de ce que les créances corrigeables portent reste un écart, et le 108 qui ne le suit pas');
		$this->assertEquals(['10800000'], array_column($this->getEntryBalanceGaps($eFinancialYearPrevious, $eFinancialYearNext, ['31000000' => -700.0] + $base), 'key'), 'un stock retenu autrement que le 108 ne le dit fait un écart au 108');

	}

	/**
	 * Une ouverture écrite telle que proposée : aucune correction relue, aucun écart.
	 */
	public function testEntryBalanceWithoutCorrections(): void {

		[$eFinancialYearPrevious, $eFinancialYearNext] = $this->stageEntryBalance(1998);

		OpeningLib::open($eFinancialYearPrevious, $eFinancialYearNext, [], []);

		$base = $this->getOpeningBase($eFinancialYearNext);

		$this->assertEquals([], $this->getEntryBalanceGaps($eFinancialYearPrevious, $eFinancialYearNext, $base), 'une ouverture sans correction ne fait aucun écart');
		$this->assertEquals(['10800000'], array_column($this->getEntryBalanceGaps($eFinancialYearPrevious, $eFinancialYearNext, ['10800000' => $base['10800000'] + 1.0] + $base), 'key'), 'un 108 écarté seul reste un écart');
		$this->assertEquals(['10800000'], array_column($this->getEntryBalanceGaps($eFinancialYearPrevious, $eFinancialYearNext, ['49100000' => 37.92] + $base), 'key'), 'un 491 que le 108 ne suit pas fait un écart au 108, le rejeu relisant le 491 comme une valeur saisie');

	}

	/**
	 * Après un livre des recettes, l'ouverture écrit les soldes bancaires et la TVA saisis, et le 108 qui les
	 * équilibre : un compte à découvert de 1 250,50 et l'autre positif de 300 sur le même 512, la TVA de 840 que
	 * l'État doit au 44567, puis chaque sens retourné, la TVA due au 44551. Assujetti ou non, l'exercice ouvert en
	 * trésorerie ou à l'engagement, le rejeu attend ce que la structure a saisi. Un 108 qui ne suit pas les saisies,
	 * ou une TVA écrite au compte de l'autre sens, reste un écart.
	 *
	 * Le parcours ne passe pas par eachRegime() : l'exercice précédent est toujours un livre des recettes, et l'axe
	 * qui reste à parcourir à côté de l'assujettissement est la tenue de l'exercice ouvert.
	 */
	public function testEntryBalanceAfterBook(): void {

		$year = 1830;

		foreach([FinancialYear::CASH, FinancialYear::ACCRUAL] as $accountingType) {

			foreach([TRUE, FALSE] as $hasVat) {

				foreach([
					[\journal\Operation::CREDIT, \journal\Operation::DEBIT, \journal\Operation::DEBIT],
					[\journal\Operation::DEBIT, \journal\Operation::CREDIT, \journal\Operation::CREDIT],
				] as [$typeFirst, $typeSecond, $typeVat]) {

					$label = $accountingType.', '.($hasVat ? 'assujettie' : 'non assujettie').', premier compte au '.$typeFirst.', TVA au '.$typeVat;

					[$eFinancialYearPrevious, $eFinancialYearNext, $cBankAccount] = $this->stageBookEntryBalance($year, $hasVat, $accountingType);
					$year += 3;

					if($this->assertDecorPresent(EntryBalanceLib::isEntryBalance($eFinancialYearPrevious, $eFinancialYearNext) and $eFinancialYearPrevious->isCashReceipts() and $eFinancialYearNext['accountingType'] === $accountingType, $label.' : un bilan d\'entrée après un livre des recettes, dans la tenue du cas') === FALSE) {
						return;
					}

					$cOperationProposal = EntryBalanceLib::getProposal($eFinancialYearPrevious, $eFinancialYearNext);

					$this->assertEquals($hasVat ? 1 : 0, $cOperationProposal->find(fn($eOperation) => $eOperation['entryRule'] === EntryBalanceLib::RULE_VAT)->count(), $label.' : une ligne de TVA chez la seule assujettie');

					$input = ['amount' => [], 'type' => []];
					$keysBank = [];

					foreach($cOperationProposal as $eOperation) {

						if($eOperation['eBankAccount']->empty()) {
							continue;
						}

						$input['amount'][$eOperation['entryKey']] = '0';
						$input['type'][$eOperation['entryKey']] = \journal\Operation::DEBIT;

						foreach($cBankAccount as $position => $eBankAccount) {
							if($eOperation['eBankAccount']->is($eBankAccount)) {
								$keysBank[$position] = $eOperation['entryKey'];
							}
						}

					}

					if($this->assertDecorPresent(count($keysBank) === 2, $label.' : les deux comptes bancaires du décor proposés') === FALSE) {
						return;
					}

					$input['amount'][$keysBank[0]] = '1250.50';
					$input['type'][$keysBank[0]] = $typeFirst;
					$input['amount'][$keysBank[1]] = '300';
					$input['type'][$keysBank[1]] = $typeSecond;

					if($hasVat) {
						$input['amount'][EntryBalanceLib::RULE_VAT] = '840';
						$input['type'][EntryBalanceLib::RULE_VAT] = $typeVat;
					}

					\structure\Structure::getConnected()['eFinancialYear'] = $eFinancialYearNext;

					OpeningLib::open($eFinancialYearPrevious, $eFinancialYearNext, [], EntryBalanceLib::buildCorrections($eFinancialYearPrevious, $eFinancialYearNext, $input));

					$base = $this->getOpeningBase($eFinancialYearNext);

					$bank = ($typeFirst === \journal\Operation::CREDIT) ? 950.50 : -950.50;
					$vat = $hasVat ? (($typeVat === \journal\Operation::DEBIT) ? -840.0 : 840.0) : 0.0;
					$accountVat = ($typeVat === \journal\Operation::DEBIT) ? '44567000' : '44551000';

					$this->assertEquals([$bank, $vat, round(-$bank - $vat, 2)], [$base['51200000'] ?? 0.0, $base[$accountVat] ?? 0.0, $base['10800000'] ?? 0.0], $label.' : le décor, le 512 net des deux comptes, la TVA et le 108 qui les équilibre');

					$this->assertEquals([], $this->getEntryBalanceGaps($eFinancialYearPrevious, $eFinancialYearNext, $base), $label.' : une ouverture saisie par la structure ne fait aucun écart');

					$this->assertEquals(['10800000'], array_column($this->getEntryBalanceGaps($eFinancialYearPrevious, $eFinancialYearNext, ['10800000' => $base['10800000'] + 5.0] + $base), 'key'), $label.' : un 108 qui ne suit pas les saisies reste un écart');

					if($hasVat) {

						$accountVatOther = ($accountVat === '44567000') ? '44551000' : '44567000';
						$baseVatMoved = [$accountVatOther => $base[$accountVat]] + $base;
						unset($baseVatMoved[$accountVat]);

						$this->assertEquals(['44551000', '44567000'], array_column($this->getEntryBalanceGaps($eFinancialYearPrevious, $eFinancialYearNext, $baseVatMoved), 'key'), $label.' : une TVA écrite au compte de l\'autre sens reste un écart sur les deux comptes');

					}

				}

			}

		}

	}


	/**
	 * Un bien saisi au livre, sans dotation. Sans build() : le décor veut une fiche mise en service des années avant
	 * l'exercice ouvert, ce que le formulaire borne à l'exercice de la saisie (EntryBalanceBookFixtureTest, dont ce
	 * test n'hérite pas).
	 */
	private function createBookAsset(float $value, string $date): \asset\Asset {

		$eAsset = new \asset\Asset([
			'accountNumber' => '2154',
			'accountLabel' => \account\AccountLabelLib::pad('2154'),
			'value' => $value,
			'residualValue' => 0.0,
			'description' => 'Bien du rejeu',
			'economicMode' => \asset\Asset::WITHOUT,
			'economicDuration' => NULL,
			'fiscalMode' => \asset\Asset::WITHOUT,
			'fiscalDuration' => NULL,
			'isExcess' => FALSE,
			'excessAmortization' => 0.0,
			'excessRecovery' => 0.0,
			'economicAmortization' => 0.0,
			'isGrant' => FALSE,
			'acquisitionVat' => FALSE,
			'acquisitionDate' => $date,
			'startDate' => $date,
			'status' => \asset\Asset::ONGOING,
			'createdBy' => \user\ConnectionLib::getOnline(),
		]);

		\asset\Asset::model()->insert($eAsset);

		return \asset\AssetLib::getById($eAsset['id']);

	}

	/**
	 * Le contrôle bilan-entree tel que le rejeu le joue (runCheck()) : ses écarts et ses erreurs.
	 */
	private function runEntryBalanceCheck(FinancialYear $eFinancialYearPrevious, FinancialYear $eFinancialYearNext, array $base): array {

		$result = ['gaps' => [], 'errors' => []];

		RejeuLib::runCheck($result, 'bilan-entree', ['bilan-entree'], fn() => TRUE, function(array &$result) use($eFinancialYearPrevious, $eFinancialYearNext, $base) {
			$result['gaps'] = $this->getEntryBalanceGaps($eFinancialYearPrevious, $eFinancialYearNext, $base);
		});

		return $result;

	}

	/**
	 * Un matériel de 1 200 mis en service deux ans avant le passage au réel, repris sur 36 mois restants : sa durée
	 * ne vit que sur sa fiche, que l'ouverture réécrit sur 60 mois. Retenu à sa valeur proposée (720, article 38
	 * sexdecies L de l'annexe III au CGI : 1 200 x 36 / 60), le rejeu compare l'ouverture sans erreur et n'y trouve
	 * aucun écart. Une fiche que l'ouverture n'a pas reprise ne fait pas d'erreur non plus : la ligne du bien sort en
	 * écart.
	 */
	public function testEntryBalanceAfterBookAsset(): void {
		$this->checkEntryBalanceAfterBookAsset(NULL, 'bien à sa valeur proposée');
	}

	/**
	 * Le même bien retenu sous sa valeur proposée, à 600 : la fiche porte le cumul qui le laisse, et le rejeu
	 * attend 600 au 28x.
	 */
	public function testEntryBalanceAfterBookAssetLowered(): void {
		$this->checkEntryBalanceAfterBookAsset('600', 'bien retenu sous sa valeur proposée');
	}

	/**
	 * Un cas par méthode : un bien d'un tour précédent, mis en service avant le livre suivant, y serait repris aussi.
	 */
	private function checkEntryBalanceAfterBookAsset(?string $retained, string $label): void {

		$year = 1700;

		[$eFinancialYearPrevious, $eFinancialYearNext] = $this->stageBookEntryBalance($year, FALSE);
		$eAsset = $this->createBookAsset(1200.00, ($year - 1).'-01-01');

		$cOperationProposal = EntryBalanceLib::getProposal($eFinancialYearPrevious, $eFinancialYearNext);
		$eOperationAsset = $cOperationProposal->find(fn($eOperation) => $eOperation['eAsset']->is($eAsset))->first() ?? new \journal\Operation();

		if($this->assertDecorPresent($eOperationAsset->notEmpty() and $eOperationAsset['entryKey'] !== NULL and $eOperationAsset['entryElapsed'] === 24, $label.' : le bien repris après deux ans de service') === FALSE) {
			return;
		}

		$input = ['amount' => [], 'type' => [], 'duration' => [$eOperationAsset['entryKey'] => '36']];

		foreach($cOperationProposal as $eOperation) {
			if($eOperation['eBankAccount']->notEmpty()) {
				$input['amount'][$eOperation['entryKey']] = '0';
				$input['type'][$eOperation['entryKey']] = \journal\Operation::DEBIT;
			}
		}

		if($retained !== NULL) {
			$input['amount'][$eOperationAsset['entryKey']] = $retained;
		}

		\structure\Structure::getConnected()['eFinancialYear'] = $eFinancialYearNext;

		OpeningLib::open($eFinancialYearPrevious, $eFinancialYearNext, [], EntryBalanceLib::buildCorrections($eFinancialYearPrevious, $eFinancialYearNext, $input));

		$base = $this->getOpeningBase($eFinancialYearNext);
		$accountLabelAmortization = \account\AccountLabelLib::pad(\account\AccountLabelLib::getAmortizationClassFromClass('2154'));

		$this->assertEquals([-1200.0, ($retained === NULL) ? 480.0 : 600.0, 60], [$base['21540000'] ?? 0.0, $base[$accountLabelAmortization] ?? 0.0, \asset\AssetLib::getById($eAsset['id'])['fiscalDuration']], $label.' : le décor, le bien à sa valeur d\'origine, l\'écart au 28x, la fiche sur 60 mois');

		$this->assertEquals(['gaps' => [], 'errors' => []], $this->runEntryBalanceCheck($eFinancialYearPrevious, $eFinancialYearNext, $base), $label.' : le rejeu relit la durée sur la fiche, sans erreur ni écart');

		// La fiche défaite après l'ouverture, sans build() : c'est l'état d'une fiche que l'ouverture n'a pas reprise,
		// créée ou remise à zéro depuis, que le produit ne fabrique pas d'un geste
		\asset\Asset::model()->update($eAsset, ['resumeDate' => NULL]);

		$result = $this->runEntryBalanceCheck($eFinancialYearPrevious, $eFinancialYearNext, $base);

		$this->assertEquals([[], TRUE], [$result['errors'], in_array($accountLabelAmortization, array_column($result['gaps'], 'key'), TRUE)], $label.' : une fiche que l\'ouverture n\'a pas reprise sort en écart au 28x, sans erreur');


	}

	/**
	 * Un compte bancaire et un cahier de caisse sur le même numéro, le compte bancaire à découvert de 500 et le cahier
	 * à 200 : le 512 ouvert porte 300 au crédit. Le compte bancaire prend le reste, dans son sens, et le cahier garde
	 * son solde ; si le cahier le prenait, il recevrait un montant négatif qu'il ne peut porter. Aucune base ne se lit :
	 * la répartition se juge sur ce que le rejeu poste.
	 */
	public function testEntryBalanceBookTreasurySameAccount(): void {

		$eOperationBank = new \journal\Operation([
			'accountLabel' => '51200000', 'type' => \journal\Operation::DEBIT, 'amount' => 0.0,
			'entryRule' => EntryBalanceLib::RULE_TREASURY, 'entryKey' => 'treasury-bank-1', 'entryProposed' => NULL, 'entryType' => \journal\Operation::DEBIT,
			'entryDuration' => NULL, 'entryDurationFromAsset' => FALSE,
			'eBankAccount' => new \bank\BankAccount(['id' => 1]), 'eRegister' => new \cash\Register(),
		]);

		$eOperationRegister = new \journal\Operation([
			'accountLabel' => '51200000', 'type' => \journal\Operation::DEBIT, 'amount' => 200.0,
			'entryRule' => EntryBalanceLib::RULE_TREASURY, 'entryKey' => 'treasury-cash-1', 'entryProposed' => NULL, 'entryType' => NULL,
			'entryDuration' => NULL, 'entryDurationFromAsset' => FALSE,
			'eBankAccount' => new \bank\BankAccount(), 'eRegister' => new \cash\Register(['id' => 1]),
		]);

		$input = RejeuLib::getEntryBalanceBookInput(new FinancialYear(), new FinancialYear(), new \Collection([$eOperationBank, $eOperationRegister]), ['51200000' => 300.0]);

		$this->assertEquals([['treasury-bank-1' => '500'], ['treasury-bank-1' => \journal\Operation::CREDIT]], [$input['amount'], $input['type']], 'le compte bancaire prend le découvert, le cahier garde son solde');

	}

}
?>
