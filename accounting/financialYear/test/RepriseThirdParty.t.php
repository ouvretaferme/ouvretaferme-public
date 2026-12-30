<?php
namespace financialYear;

/**
 * `importFec step=tiers` donne aux à-nouveaux de tiers le tiers de la ligne qu'ils reportent.
 *
 * La reprise ouvre l'exercice qui suit le dernier FEC avant de classer les tiers que le cabinet nomme
 * par CompAuxLib. À l'engagement, l'ouverture reporte alors chaque ligne ouverte de 401 et de 411 en
 * un à-nouveau sans tiers, et le règlement de l'exercice ouvert, qui retrouve l'à-nouveau par son
 * compte, son tiers et sa pièce (LetteringLib::getOpeningKey()), ne le retrouvait plus une fois la
 * ligne d'origine rattachée sans lui.
 *
 * Le décor est celui que la reprise laisse : un import terminé qui conserve son FEC, les écritures
 * que treatImport() en a tirées, sans tiers, puis l'ouverture du produit. Les exercices sont posés
 * en 2096 et 2097, des années que le décor F1 ne porte pas, et la transaction les retire.
 *
 * Lancement : dev/test package=financialYear file=RepriseThirdParty
 */
class RepriseThirdPartyTest extends RepriseThirdPartyFixtureTest {

	/** Les clés de report des lignes de 401, de 404 et de 411 de l'exercice, triées. */
	private function getOpeningKeys(FinancialYear $eFinancialYear, bool $isOpening): array {

		$cOperation = \journal\Operation::model()
			->select(['id', 'accountLabel', 'document', 'thirdParty'])
			->whereFinancialYear($eFinancialYear)
			->whereIsOpening($isOpening)
			->whereLetteredAt(NULL)
			->where(\journal\ThirdPartyBalanceLib::getClassesCondition(\account\AccountSetting::THIRD_ACCOUNT_DEBT_CLASSES))
			->getCollection();

		$keys = [];

		foreach($cOperation as $eOperation) {
			$keys[] = \journal\LetteringLib::getOpeningKey($eOperation);
		}

		sort($keys);

		return $keys;

	}

	public function testOpeningLinesReceiveTheThirdPartyOfTheirSource(): void {

		[$eFinancialYearPrevious, $eFinancialYear] = $this->stage(FinancialYear::ACCRUAL);

		OpeningLib::open($eFinancialYearPrevious, $eFinancialYear, []);

		$expectedBefore = [
			'A-1 du 2096-11-10 Achat A-1' => NULL,
			'A-5 du 2096-12-15 Achat groupé' => NULL,
			'A-6 du 2096-12-15 Achat groupé' => NULL,
			'A-9 du 2096-12-31 Solde repris' => NULL,
			'F-1 du 2096-12-05 Vente F-1' => NULL,
			'F-2 du 2096-12-10 Vente F-2' => NULL,
			'F-2 du 2096-12-20 Vente F-2' => NULL,
			'F-3 du 2096-12-22 Vente F-3 lot 1' => NULL,
			'F-3 du 2096-12-22 Vente F-3 lot 2' => NULL,
			'F-4 du 2096-12-26 Vente F-4' => [NULL, 'TEST saisie'],
			'F-7 du 2096-12-10 Vente F-7' => 'TEST saisie',
		];

		$this->assertEquals($expectedBefore, $this->getThirdPartyNames($eFinancialYear, TRUE), 'l\'ouverture reporte les lignes ouvertes du FEC sans tiers, et la vente saisie avec le sien');

		$lines = $this->tiers(TRUE);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));

		$expected = [
			'A-1 du 2096-11-10 Achat A-1' => self::NAME_GARAGE,
			'A-5 du 2096-12-15 Achat groupé' => self::NAME_COOPERATIVE,
			'A-6 du 2096-12-15 Achat groupé' => self::NAME_GARAGE,
			'A-9 du 2096-12-31 Solde repris' => NULL,
			'F-1 du 2096-12-05 Vente F-1' => self::NAME_CUSTOMER,
			'F-2 du 2096-12-10 Vente F-2' => self::NAME_CUSTOMER_OTHER,
			'F-2 du 2096-12-20 Vente F-2' => self::NAME_CUSTOMER,
			'F-3 du 2096-12-22 Vente F-3 lot 1' => self::NAME_CUSTOMER,
			'F-3 du 2096-12-22 Vente F-3 lot 2' => self::NAME_CUSTOMER_OTHER,
			'F-4 du 2096-12-26 Vente F-4' => ['TEST saisie', self::NAME_CUSTOMER_OTHER],
			'F-7 du 2096-12-10 Vente F-7' => 'TEST saisie',
		];

		$this->assertEquals($expected, $this->getThirdPartyNames($eFinancialYear, TRUE), 'chaque à-nouveau porte le tiers de sa ligne d\'origine, celui d\'un libellé exclu reste sans tiers');
		$this->assertEquals($expected, $this->getThirdPartyNames($eFinancialYearPrevious, FALSE), 'les lignes ouvertes de l\'exercice repris portent les mêmes tiers');
		$this->assertEquals($this->getOpeningKeys($eFinancialYearPrevious, FALSE), $this->getOpeningKeys($eFinancialYear, TRUE), 'chaque ligne ouverte retrouve son à-nouveau par sa clé de report');
		$this->assertEquals($this->getBookBalances($eFinancialYear), $this->getBalanceSheetBalances($eFinancialYear), 'le bilan de l\'exercice ouvert rend, par compte et par tiers, les soldes des livres');

		$lines = $this->tiers(TRUE);

		$this->assertEquals(1, count(array_filter($lines, fn(string $line) => str_contains($line, 'rattachées : 0 '))), 'relancée, l\'étape ne rattache plus rien : '.implode(' / ', $lines));
		$this->assertEquals($expected, $this->getThirdPartyNames($eFinancialYear, TRUE), 'relancée, l\'étape laisse les à-nouveaux tels quels');

	}

	/**
	 * Un cabinet qui met la facture d'un collectif sous un nom et ses règlements sous d'autres : le compte
	 * est soldé, ses noms non. La facture garde le sien, les règlements restent sans tiers, et la facture
	 * fournisseur ouverte garde le sien. Un second exercice repris dit qu'aucune facture n'est à attendre.
	 */
	public function testSettlementsWithoutInvoiceStayWithoutThirdParty(): void {

		[$eFinancialYear, $eFinancialYearNext] = $this->stageGroupedCustomer();

		$this->import($eFinancialYearNext, [
			['1', '20970301', '20970301', self::LABEL_CHARGE, '', 'A-2', 'Achat A-2', 10.0, 0.0, NULL],
			['1', '20970301', '20970301', self::LABEL_BANK, '', 'A-2', 'Achat A-2', 0.0, 10.0, NULL],
		], isOpening: FALSE);

		$lines = $this->tiers(TRUE);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));
		$this->assertSettlementsLeft($eFinancialYear, $lines);

		$this->assertEquals([
			'A-1 du 2096-12-15 Achat A-1' => self::NAME_CUSTOMER_OTHER,
			'F-A du 2096-03-01 Facture AMAP' => self::NAME_CUSTOMER,
			'R-1 du 2096-03-10 Règlement R-1' => NULL,
			'R-2 du 2096-03-20 Règlement R-2' => NULL,
		], $this->getThirdPartyNames($eFinancialYear, FALSE), 'seuls les règlements du collectif restent sans tiers');

		$this->assertEquals(0, \securing\Log::model()
			->whereEvent(\securing\LogSetting::EVENT_FINANCIAL_YEAR_IMPORT_THIRD_PARTY)
			->where('JSON_EXTRACT(data, "$.financialYear.id") = '.(int)$eFinancialYear['id'])
			->count(), 'un nom posé puis retiré par la même étape n\'a jamais été en base : rien à tracer');

		$restored = $this->getTracedNames($eFinancialYear);

		$this->assertEquals(2, count($restored), 'la facture et l\'achat, validés, sont tracés, et aucun des deux règlements');
		$this->assertEquals($this->getImportedNames($eFinancialYear), $restored, 'la trace donne à chaque écriture le tiers qu\'elle porte');

		$eThirdPartySupplier = \thirdParty\ThirdParty::model()
			->select(['id'])
			->whereName(self::NAME_CUSTOMER_OTHER)
			->get();

		$this->assertEquals([self::LABEL_SUPPLIER.'-'.$eThirdPartySupplier['id'] => -30.0], $this->getBalanceSheetBalances($eFinancialYear), 'le bilan ne porte plus que la dette fournisseur, rien du collectif soldé');

	}

	/** Les mêmes règlements dans le dernier exercice repris, classés comme acomptes : ils gardent leur nom. */
	public function testAdvancesKeepTheirThirdParty(): void {

		[$eFinancialYear] = $this->stageGroupedCustomer();

		$lines = $this->tiers(TRUE, ['acomptes' => [self::NAME_COOPERATIVE, self::NAME_GARAGE]]);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));

		$this->assertEquals([
			'A-1 du 2096-12-15 Achat A-1' => self::NAME_CUSTOMER_OTHER,
			'F-A du 2096-03-01 Facture AMAP' => self::NAME_CUSTOMER,
			'R-1 du 2096-03-10 Règlement R-1' => self::NAME_COOPERATIVE,
			'R-2 du 2096-03-20 Règlement R-2' => self::NAME_GARAGE,
		], $this->getThirdPartyNames($eFinancialYear, FALSE), 'chaque acompte garde le nom du classement');

	}

	/** Un nom exclu pour ses règlements d'un compte 401 part aussi de sa facture du compte 404, ce que le refus de l'étape annonce. */
	public function testExcludedNameLeavesEveryAccount(): void {

		$eFinancialYear = $this->stageFinancialYears([2096 => FinancialYear::CASH])[2096];

		$this->import($eFinancialYear, [
			['1', '20960301', '20960301', '40400000', self::NAME_COOPERATIVE, 'I-1', 'Achat I-1', 0.0, 500.0, NULL],
			['1', '20960301', '20960301', '21540000', '', 'I-1', 'Achat I-1', 500.0, 0.0, NULL],
			['2', '20960310', '20960310', self::LABEL_SUPPLIER, self::NAME_GARAGE, 'A-1', 'Achat A-1', 0.0, 60.0, NULL],
			['2', '20960310', '20960310', self::LABEL_CHARGE, '', 'A-1', 'Achat A-1', 60.0, 0.0, NULL],
			['3', '20960320', '20960320', self::LABEL_SUPPLIER, self::NAME_COOPERATIVE, 'R-1', 'Règlement R-1', 60.0, 0.0, NULL],
			['3', '20960320', '20960320', self::LABEL_BANK, '', 'R-1', 'Règlement R-1', 0.0, 60.0, NULL],
		], isOpening: FALSE);

		$lines = $this->tiers(TRUE, ['exclure' => [self::NAME_EXCLUDED, self::NAME_COOPERATIVE], 'tiers' => [self::NAME_GARAGE]]);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));

		$this->assertEquals([
			'A-1 du 2096-03-10 Achat A-1' => self::NAME_GARAGE,
			'I-1 du 2096-03-01 Achat I-1' => NULL,
			'R-1 du 2096-03-20 Règlement R-1' => NULL,
		], $this->getThirdPartyNames($eFinancialYear, FALSE), 'le nom exclu ne reste sur aucun compte');

	}

	/** En trésorerie, l'ouverture reporte un solde par compte, qui ne recopie aucune ligne et ne reçoit donc aucun tiers. */
	public function testCashOpeningKeepsItsGroupedLines(): void {

		[$eFinancialYearPrevious, $eFinancialYear] = $this->stage(FinancialYear::CASH);

		OpeningLib::open($eFinancialYearPrevious, $eFinancialYear, []);

		$cOperationBefore = \journal\Operation::model()
			->select(['id', 'accountLabel', 'thirdParty'])
			->whereFinancialYear($eFinancialYear)
			->whereIsOpening(TRUE)
			->getCollection();

		$lines = $this->tiers(TRUE);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));
		$this->assertEquals(0, count(array_filter($lines, fn(string $line) => str_contains($line, 'à-nouveau(x) de tiers'))), 'aucun à-nouveau de tiers n\'est annoncé : '.implode(' / ', $lines));

		$cOperation = \journal\Operation::model()
			->select(['id', 'accountLabel', 'thirdParty'])
			->whereFinancialYear($eFinancialYear)
			->whereIsOpening(TRUE)
			->getCollection();

		$this->assertEquals($cOperationBefore->count(), $cOperation->count(), 'le nombre d\'à-nouveaux ne change pas');
		$this->assertEquals(0, $cOperation->find(fn(\journal\Operation $eOperation) => $eOperation['thirdParty']->notEmpty())->count(), 'aucun à-nouveau groupé ne reçoit de tiers');

	}

	/**
	 * Un à-nouveau apporté par le FEC de l'exercice suivant se classe par sa propre ligne, comme toute
	 * écriture d'un import : il ne se rattache pas une seconde fois par la ligne qu'il reporte.
	 */
	public function testOpeningLineOfAFecIsAttachedOnce(): void {

		[$eFinancialYearPrevious, $eFinancialYear] = $this->stage(FinancialYear::ACCRUAL);

		$this->import($eFinancialYear, self::LINES_NEXT, isOpening: TRUE);

		// Le fichier ne reporte qu'une ligne : clos par son import, l'exercice d'avant verrait ses noms jugés sur ce report
		$affected = Import::model()
			->whereFinancialYear($eFinancialYearPrevious)
			->update(['financialYearStatus' => Import::OPEN]);

		$this->assertEquals(1, $affected, 'le décor porte l\'import de l\'exercice d\'avant');

		$lines = $this->tiers(TRUE);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));

		$attached = \journal\Operation::model()
			->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_FEC_IMPORT)
			->whereThirdParty('!=', NULL)
			->count();

		$this->assertEquals(1, count(array_filter($lines, fn(string $line) => str_contains($line, 'rattachées : '.$attached.' '))), 'le compte rendu annonce les '.$attached.' écritures qui portent un tiers, chacune une fois : '.implode(' / ', $lines));
		$this->assertEquals([self::NAME_CUSTOMER], array_values($this->getThirdPartyNames($eFinancialYear, TRUE)), 'l\'à-nouveau du FEC porte le tiers que sa ligne nomme');

	}

	/**
	 * Une écriture validée d'un exercice ouvert reçoit le nom que sa ligne porte au fichier, et le journal des
	 * événements le garde. Celui d'un alias n'y va pas, ni celui d'un à-nouveau ou d'une extourne validés, que OTF a
	 * écrits : le tiers reste alors sans nom sur toutes les écritures du compte, dans les deux exercices.
	 */
	public function testValidatedEntriesReceiveOnlyTheNameOfTheFile(): void {

		[$eFinancialYearPrevious, $eFinancialYear] = $this->stage(FinancialYear::ACCRUAL);

		OpeningLib::open($eFinancialYearPrevious, $eFinancialYear, []);

		$suffix = ' - '.new FinancialYearUi()->getOpeningDescription($eFinancialYearPrevious);
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED);

		$this->line($eFinancialYear, $hash, self::LABEL_CUSTOMER, '2097-01-01', '2097-01-01', 'EXT-1', 'Vente F-1'.$suffix, \journal\Operation::CREDIT, 120.0, new \thirdParty\ThirdParty(), NULL, FALSE);
		$this->line($eFinancialYear, $hash, self::LABEL_CUSTOMER, '2097-01-01', '2097-01-01', 'EXT-2', 'Vente F-4'.$suffix, \journal\Operation::CREDIT, 70.0, new \thirdParty\ThirdParty(), NULL, FALSE);

		// Extourne de la ligne ouverte de l'écriture 3, au nom d'un alias : les lignes 1 et 3 du fichier ont la même clé,
		// la première a donc la première extourne
		$this->line($eFinancialYear, $hash, self::LABEL_SUPPLIER, '2097-01-01', '2097-01-01', 'EXT-3', 'Achat A-1'.$suffix, \journal\Operation::DEBIT, 60.0, new \thirdParty\ThirdParty(), NULL, FALSE);
		$this->line($eFinancialYear, $hash, self::LABEL_SUPPLIER, '2097-01-01', '2097-01-01', 'EXT-4', 'Achat A-1'.$suffix, \journal\Operation::DEBIT, 60.0, new \thirdParty\ThirdParty(), NULL, FALSE);

		$this->setNumber($eFinancialYearPrevious, 'A-6', NULL);
		$this->setNumber($eFinancialYear, 'F-1', 12);
		$this->setNumber($eFinancialYear, 'EXT-2', NULL);
		$this->setNumber($eFinancialYear, 'EXT-3', NULL);
		$this->setNumber($eFinancialYear, 'EXT-4', NULL);

		$rules = [
			'alias' => [self::NAME_GARAGE => 'ZQXV ECHO'],
			'tiers' => [self::NAME_COOPERATIVE, self::NAME_CUSTOMER, self::NAME_CUSTOMER_OTHER],
		];

		$expectedPrevious = [
			'A-1 du 2096-11-10 Achat A-1' => NULL,
			'A-5 du 2096-12-15 Achat groupé' => self::NAME_COOPERATIVE,
			'A-6 du 2096-12-15 Achat groupé' => NULL,
			'A-9 du 2096-12-31 Solde repris' => NULL,
			'F-1 du 2096-12-05 Vente F-1' => NULL,
			'F-2 du 2096-12-10 Vente F-2' => self::NAME_CUSTOMER_OTHER,
			'F-2 du 2096-12-20 Vente F-2' => NULL,
			'F-3 du 2096-12-22 Vente F-3 lot 1' => NULL,
			'F-3 du 2096-12-22 Vente F-3 lot 2' => self::NAME_CUSTOMER_OTHER,
			'F-4 du 2096-12-26 Vente F-4' => ['TEST saisie', self::NAME_CUSTOMER_OTHER],
			'F-7 du 2096-12-10 Vente F-7' => 'TEST saisie',
		];

		$lines = $this->tiers(TRUE, $rules);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));

		$this->assertEquals($expectedPrevious, $this->getThirdPartyNames($eFinancialYearPrevious, FALSE), 'une ligne validée reçoit le nom du fichier, sauf celui d\'un tiers qu\'une écriture figée du compte ne peut pas recevoir');
		$this->assertEquals($expectedPrevious, $this->getThirdPartyNames($eFinancialYear, TRUE), 'chaque à-nouveau porte ce que porte sa ligne');
		$this->assertEquals([
			'EXT-1 du 2097-01-01 Vente F-1'.$suffix => NULL,
			'EXT-2 du 2097-01-01 Vente F-4'.$suffix => self::NAME_CUSTOMER_OTHER,
			'EXT-3 du 2097-01-01 Achat A-1'.$suffix => self::NAME_COOPERATIVE,
			'EXT-4 du 2097-01-01 Achat A-1'.$suffix => NULL,
		], $this->getThirdPartyNames($eFinancialYear, FALSE), 'chaque extourne aussi');
		$this->assertFalse(\thirdParty\ThirdParty::model()->whereName('IN', ['ZQXV ECHO', self::NAME_CUSTOMER])->exists(), 'aucun tiers n\'est créé pour un nom que rien ne reçoit');

		// Le nom de l'alias se heurte à la ligne ouverte de l'écriture 3, celui du client à l'à-nouveau et à l'extourne de F-1
		$this->assertUnnamed($eFinancialYearPrevious, [
			$this->getOperationIds($eFinancialYearPrevious, self::LABEL_SUPPLIER, 'Achat A-1')[1],
		], [
			$this->getOperationIds($eFinancialYearPrevious, self::LABEL_SUPPLIER, 'Achat groupé')[1],
			...$this->getOperationIds($eFinancialYearPrevious, self::LABEL_CUSTOMER, 'Vente F-1'),
			$this->getOperationIds($eFinancialYearPrevious, self::LABEL_CUSTOMER, 'Vente F-2')[0],
			...$this->getOperationIds($eFinancialYearPrevious, self::LABEL_CUSTOMER, 'Vente F-3 lot 1'),
		], $lines);
		$this->assertUnnamed($eFinancialYear, [
			...$this->getOperationIds($eFinancialYear, self::LABEL_CUSTOMER, 'Vente F-1'),
			...$this->getOperationIds($eFinancialYear, self::LABEL_CUSTOMER, 'Vente F-1'.$suffix),
		], [
			...$this->getOperationIds($eFinancialYear, self::LABEL_SUPPLIER, 'Achat A-1'),
			$this->getOperationIds($eFinancialYear, self::LABEL_SUPPLIER, 'Achat A-1'.$suffix)[1],
			$this->getOpeningId($eFinancialYear, 'A-6', 'Achat groupé'),
			$this->getOpeningId($eFinancialYear, 'F-2', 'Vente F-2', '2096-12-20'),
			...$this->getOperationIds($eFinancialYear, self::LABEL_CUSTOMER, 'Vente F-3 lot 1'),
		], $lines);

		$restored = $this->getTracedNames($eFinancialYearPrevious);

		// Trois lignes de la coopérative et trois de l'autre client
		$this->assertEquals(6, count($restored), 'chaque ligne validée qui reçoit un nom est tracée');
		$this->assertEquals($this->getImportedNames($eFinancialYearPrevious), $restored, 'la trace donne à chaque écriture le tiers qu\'elle porte');
		$this->assertEquals([], $this->getRestoredTraces($eFinancialYear), 'rien n\'est tracé dans l\'exercice dont aucune ligne validée ne vient du fichier');

		$lines = $this->tiers(TRUE, $rules);

		$this->assertEquals('Tiers écrits.', end($lines), 'relancée, l\'étape passe : '.implode(' / ', $lines));
		$this->assertEquals($expectedPrevious, $this->getThirdPartyNames($eFinancialYearPrevious, FALSE), 'relancée, l\'étape ne nomme rien de plus');
		$this->assertEquals($restored, $this->getTracedNames($eFinancialYearPrevious), 'relancée, l\'étape ne trace rien de plus');

	}

	/**
	 * L'ouverture coupe un libellé trop long pour y ajouter sa mention (`OpeningReversalLib::getDescription()`) : l'extourne
	 * retrouve quand même la ligne du fichier qu'elle contre-passe, et reçoit son tiers. La coupe tombe ici sur une espace.
	 */
	public function testAReversalWithACutDescriptionIsMatched(): void {

		$cFinancialYear = $this->stageFinancialYears([2096 => FinancialYear::ACCRUAL, 2097 => FinancialYear::ACCRUAL]);
		$long = 'Vente '.str_repeat('é', 222).' '.str_repeat('é', 26);

		$this->import($cFinancialYear[2096], [
			['1', '20961205', '20961205', self::LABEL_CUSTOMER, self::NAME_CUSTOMER, 'F-1', $long, 120.0, 0.0, NULL],
			['1', '20961205', '20961205', self::LABEL_PRODUCT, '', 'F-1', $long, 0.0, 120.0, NULL],
		], isOpening: FALSE);

		OpeningLib::open($cFinancialYear[2096], $cFinancialYear[2097], []);

		$reversed = 'Vente '.str_repeat('é', 222).' - À nouveau exercice 2096';

		$this->line($cFinancialYear[2097], \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED), self::LABEL_CUSTOMER, '2097-01-01', '2097-01-01', 'EXT-1', $reversed, \journal\Operation::CREDIT, 120.0, new \thirdParty\ThirdParty(), NULL, FALSE);
		$this->setNumber($cFinancialYear[2097], 'EXT-1', NULL);

		$lines = $this->tiers(TRUE);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit');
		$this->assertEquals(['EXT-1 du 2097-01-01 '.$reversed => self::NAME_CUSTOMER], $this->getThirdPartyNames($cFinancialYear[2097], FALSE), 'l\'extourne a le tiers de la ligne du fichier');

	}

	/** L'id de l'à-nouveau de cette pièce, que la date de pièce sépare d'un autre s'il le faut. */
	private function getOpeningId(FinancialYear $eFinancialYear, string $document, string $description, ?string $documentDate = NULL): int {

		return \journal\Operation::model()
			->whereFinancialYear($eFinancialYear)
			->whereIsOpening(TRUE)
			->whereDocument($document)
			->whereDescription($description)
			->whereDocumentDate($documentDate, if: $documentDate !== NULL)
			->getValue('id');

	}

	/**
	 * Un exercice clos par son import reçoit tous les noms, celui d'un alias compris, et chaque écriture qui en reçoit
	 * un, numérotée ou non, est tracée avec le libellé du fichier et l'origine du nom.
	 */
	public function testYearClosedByItsImportReceivesEveryName(): void {

		[$eFinancialYearPrevious, $eFinancialYear] = $this->stage(FinancialYear::ACCRUAL);

		OpeningLib::open($eFinancialYearPrevious, $eFinancialYear, []);

		$this->setNumber($eFinancialYearPrevious, 'A-6', NULL);
		$this->setClosed($eFinancialYearPrevious);

		$lines = $this->tiers(TRUE, [
			'alias' => [self::NAME_GARAGE => 'ZQXV ECHO'],
			'tiers' => [self::NAME_COOPERATIVE, self::NAME_CUSTOMER, self::NAME_CUSTOMER_OTHER],
		]);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));

		$names = $this->getThirdPartyNames($eFinancialYearPrevious, FALSE);

		$this->assertEquals('ZQXV ECHO', $names['A-1 du 2096-11-10 Achat A-1'], 'une ligne numérotée reçoit le nom d\'un alias');
		$this->assertEquals(self::NAME_CUSTOMER, $names['F-1 du 2096-12-05 Vente F-1'], 'et le nom écrit au fichier');
		$this->assertEquals('ZQXV ECHO', $this->getThirdPartyNames($eFinancialYear, TRUE)['A-1 du 2096-11-10 Achat A-1'], 'son à-nouveau non validé le reçoit aussi');
		$this->assertUnnamed($eFinancialYearPrevious, [], [], $lines);
		$this->assertUnnamed($eFinancialYear, [], [], $lines);

		$traces = $this->getRestoredTraces($eFinancialYearPrevious);
		$origins = array_map(fn(array $trace) => array_slice($trace, 1), array_values($traces));

		// Trois lignes par tiers écrit tel quel, deux pour l'alias
		$this->assertEquals(11, count($traces), 'chaque écriture qui reçoit un nom est tracée');
		$this->assertEquals($this->getImportedNames($eFinancialYearPrevious, onlyValidated: FALSE), $this->getTracedNames($eFinancialYearPrevious), 'la trace donne le tiers et son nom');
		$this->assertEquals(2, count(array_keys($origins, ['ZQXV ECHO', self::NAME_GARAGE, FALSE], TRUE)), 'celui d\'un alias vient du classement, sous le libellé du fichier');
		$this->assertEquals(3, count(array_keys($origins, [self::NAME_CUSTOMER, self::NAME_CUSTOMER, TRUE], TRUE)), 'celui que le fichier écrit vient du fichier');
		$this->assertEquals([], $this->getRestoredTraces($eFinancialYear), 'un à-nouveau non validé d\'un exercice ouvert n\'est pas tracé');

	}

	/**
	 * Un exercice importé ouvert puis clos dans OTF ne reçoit aucun nom, même écrit au fichier, et ses à-nouveaux
	 * non plus : ils solderaient sinon un tiers que la clôture ne porte pas.
	 */
	public function testYearClosedInOtfReceivesNoName(): void {
		$this->playClosedInOtf(fn(FinancialYear $eFinancialYear, Import $eImport) => Import::model()->update($eImport, ['financialYearStatus' => Import::OPEN]));
	}

	/** Un import antérieur à la colonne ne dit pas s'il a clos l'exercice : rien ne prouve que la structure ne l'a pas fait. */
	public function testYearClosedByAnUnknownImportReceivesNoName(): void {
		$this->playClosedInOtf(fn(FinancialYear $eFinancialYear, Import $eImport) => Import::model()->update($eImport, ['financialYearStatus' => NULL]));
	}

	/** De même quand un autre import, abandonné, devait le clore : seul un import terminé clôt un exercice. */
	public function testYearClosedByACancelledImportReceivesNoName(): void {

		$this->playClosedInOtf(function(FinancialYear $eFinancialYear, Import $eImport): void {

			Import::model()->update($eImport, ['financialYearStatus' => Import::OPEN]);

			$eImportCancelled = new Import([
				'financialYear' => $eFinancialYear,
				'financialYearStatus' => Import::CLOSED,
				'filename' => $eImport['filename'],
				'status' => Import::CANCELLED,
				'content' => $eImport['content'],
				'rules' => [],
				'createdBy' => $this->eUser,
			]);

			// Par le modèle, comme le décor : ImportLib::create() refuserait un contenu déjà importé
			Import::model()->insert($eImportCancelled);

		});

	}

	/** De même quand l'import l'avait clos, et que la structure l'a rouvert puis clos elle-même. */
	public function testYearClosedAgainInOtfReceivesNoName(): void {
		$this->playClosedAfterItsImport(\securing\LogSetting::EVENT_FINANCIAL_YEAR_RECLOSE);
	}

	/** Un import déséquilibré laisse ouvert l'exercice qu'il devait clore : c'est la structure qui le clôt, une première fois. */
	public function testYearClosedInOtfAfterItsImportReceivesNoName(): void {
		$this->playClosedAfterItsImport(\securing\LogSetting::EVENT_FINANCIAL_YEAR_CLOSE);
	}

	/** Une clôture dont la trace ne nomme pas l'exercice peut être la sienne : rien ne prouve qu'il soit clos par son import. */
	public function testYearClosedBeforeAnUnnamedClosingReceivesNoName(): void {
		$this->playClosedAfterItsImport(\securing\LogSetting::EVENT_FINANCIAL_YEAR_CLOSE, isNamed: FALSE);
	}

	private function playClosedAfterItsImport(string $event, bool $isNamed = TRUE): void {

		$this->playClosedInOtf(function(FinancialYear $eFinancialYear, Import $eImport) use($event, $isNamed): void {

			Import::model()->update($eImport, ['createdAt' => '2026-01-10 10:00:00']);
			\securing\LogLib::createByValues($event, $eFinancialYear);

			if($isNamed === FALSE) {

				$affected = \securing\Log::model()
					->whereEvent($event)
					->where('JSON_EXTRACT(data, "$.financialYear.id") = '.(int)$eFinancialYear['id'])
					->update(['data' => new \Sql('JSON_REMOVE(data, "$.financialYear")')]);

				$this->assertEquals(1, $affected, 'la clôture est au journal, sans son exercice');

			}

		});

	}

	private function playClosedInOtf(\Closure $close): void {

		[$eFinancialYearPrevious, $eFinancialYear] = $this->stage(FinancialYear::ACCRUAL);

		OpeningLib::open($eFinancialYearPrevious, $eFinancialYear, []);

		$eImport = Import::model()
			->select(Import::getSelection())
			->whereFinancialYear($eFinancialYearPrevious)
			->get();

		$close($eFinancialYearPrevious, $eImport);
		$this->setClosed($eFinancialYearPrevious);

		// Les à-nouveaux ne sont pas validés : seule la ligne qu'ils reportent les retient
		\journal\Operation::model()
			->whereFinancialYear($eFinancialYear)
			->update(['number' => NULL]);

		$before = [$this->getThirdPartyNames($eFinancialYearPrevious, FALSE), $this->getThirdPartyNames($eFinancialYear, TRUE)];

		$lines = $this->tiers(TRUE);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape passe : '.implode(' / ', $lines));
		$this->assertEquals($before, [$this->getThirdPartyNames($eFinancialYearPrevious, FALSE), $this->getThirdPartyNames($eFinancialYear, TRUE)], 'aucun nom n\'est posé dans l\'exercice clos ni sur ses à-nouveaux');
		$this->assertEquals([], $this->getRestoredTraces($eFinancialYearPrevious), 'rien n\'est tracé');
		$this->assertEquals([], array_filter([self::NAME_COOPERATIVE, self::NAME_GARAGE, self::NAME_CUSTOMER, self::NAME_CUSTOMER_OTHER], fn(string $name) => \thirdParty\ThirdParty::model()->whereName($name)->exists()), 'aucun tiers n\'est créé pour un nom que rien ne reçoit');

		// Onze lignes nommées du fichier, et les à-nouveaux des neuf qui sont ouvertes
		$this->assertEquals([
			'Exercice '.$eFinancialYearPrevious->getLabel().' : 11 écriture(s) figée(s)',
			'Exercice '.$eFinancialYear->getLabel().' : 9 écriture(s) laissée(s)',
		], array_values(array_map(fn(string $line) => preg_replace('/( : \d+ écriture\(s\) \p{L}+\(s\)).*$/u', '$1', $line), array_filter($lines, fn(string $line) => str_contains($line, ' sans tiers')))), 'le compte rendu compte ces écritures : '.implode(' / ', $lines));

	}

	/** Une facture d'achat au nom donné, validée ou non, dans un exercice ouvert où le tiers $existing est déjà saisi. */
	private function stageNamedPurchase(string $name, string $existing, ?int $number): FinancialYear {

		$eFinancialYear = $this->stageFinancialYears([2096 => FinancialYear::CASH])[2096];

		$this->import($eFinancialYear, [
			['1', '20960301', '20960301', self::LABEL_SUPPLIER, $name, 'A-1', 'Achat A-1', 0.0, 50.0, NULL],
			['1', '20960301', '20960301', self::LABEL_CHARGE, '', 'A-1', 'Achat A-1', 50.0, 0.0, NULL],
		], isOpening: FALSE);

		$this->setNumber($eFinancialYear, 'A-1', $number);

		$eThirdParty = new \thirdParty\ThirdParty(['name' => $existing]);
		\thirdParty\ThirdPartyLib::create($eThirdParty);

		return $eFinancialYear;

	}

	/** « Coop 2 » au fichier et « Coop 1 » déjà saisi ont les mêmes mots : une écriture validée ne prend pas le tiers de l'autre. */
	public function testValidatedEntryDoesNotTakeANearName(): void {

		$eFinancialYear = $this->stageNamedPurchase('ZQXV COOP 2', 'ZQXV COOP 1', 12);
		$rules = ['tiers' => ['ZQXV COOP 2']];

		$lines = $this->tiers(TRUE, $rules);

		$this->assertTrue(str_starts_with(end($lines), 'REFUS 1 nom(s) proche(s)') and str_contains(end($lines), 'ZQXV COOP 2 ≈ ZQXV COOP 1'), 'l\'étape demande de trancher : '.end($lines));
		$this->assertEquals(['A-1 du 2096-03-01 Achat A-1' => NULL], $this->getThirdPartyNames($eFinancialYear, FALSE), 'rien n\'est posé');

		$lines = $this->tiers(TRUE, $rules + ['distincts' => ['ZQXV COOP 2' => ['ZQXV COOP 1']]]);

		$this->assertEquals('Tiers écrits.', end($lines), 'tranché, l\'étape écrit : '.implode(' / ', $lines));
		$this->assertEquals(['A-1 du 2096-03-01 Achat A-1' => 'ZQXV COOP 2'], $this->getThirdPartyNames($eFinancialYear, FALSE), 'l\'écriture porte le nom de sa ligne');

	}

	/** Dans un exercice clos par son import, l'écriture ne se modifie plus à l'écran, numérotée ou non : le nom proche est à trancher aussi. */
	public function testAYearClosedByItsImportDoesNotTakeANearName(): void {

		$eFinancialYear = $this->stageNamedPurchase('ZQXV COOP 2', 'ZQXV COOP 1', NULL);
		$rules = ['tiers' => ['ZQXV COOP 2']];

		$this->setClosed($eFinancialYear);

		$lines = $this->tiers(TRUE, $rules);

		$this->assertTrue(str_starts_with(end($lines), 'REFUS 1 nom(s) proche(s)') and str_contains(end($lines), 'ZQXV COOP 2 ≈ ZQXV COOP 1'), 'l\'étape demande de trancher : '.end($lines));
		$this->assertEquals(['A-1 du 2096-03-01 Achat A-1' => NULL], $this->getThirdPartyNames($eFinancialYear, FALSE), 'rien n\'est posé');

		$lines = $this->tiers(TRUE, ['alias' => ['ZQXV COOP 2' => 'ZQXV COOP 1'], 'tiers' => []]);

		$this->assertEquals('Tiers écrits.', end($lines), 'tranché, l\'étape écrit : '.implode(' / ', $lines));
		$this->assertEquals([['ZQXV COOP 1', 'ZQXV COOP 2', FALSE]], array_map(fn(array $trace) => array_slice($trace, 1), array_values($this->getRestoredTraces($eFinancialYear))), 'la trace dit que le nom vient du classement');

	}

	/** La structure renomme le tiers après l'étape : la relance ne recrée pas l'ancien nom, qu'aucune écriture ne recevrait. */
	public function testARenamedThirdPartyIsNotCreatedAgain(): void {

		$eFinancialYear = $this->stageNamedPurchase('ZQXV COOP 2', 'ZQXV GARAGE', NULL);
		$rules = ['tiers' => ['ZQXV COOP 2']];

		$lines = $this->tiers(TRUE, $rules);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));

		// Par le modèle : seul le nom compte ici, build() n'en vérifierait que la forme
		\thirdParty\ThirdParty::model()
			->whereName('ZQXV COOP 2')
			->update(['name' => 'ZQXV RENOMMÉ']);

		$count = \thirdParty\ThirdParty::model()->count();
		$lines = $this->tiers(TRUE, $rules);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape passe : '.implode(' / ', $lines));
		$this->assertEquals(['A-1 du 2096-03-01 Achat A-1' => 'ZQXV RENOMMÉ'], $this->getThirdPartyNames($eFinancialYear, FALSE), 'l\'écriture garde son tiers');
		$this->assertEquals($count, \thirdParty\ThirdParty::model()->count(), 'aucun tiers n\'est créé');
		$this->assertEquals(1, count(array_filter($lines, fn(string $line) => str_starts_with($line, 'Tiers : 1 dont 0 créé(s) · écritures rattachées : 0 · déjà rattachées, laissées : 1'))), 'le compte rendu le dit : '.implode(' / ', $lines));

	}

	/** Les deux sont déjà saisis : le même nom l'emporte sur celui qui a les mêmes mots, quel que soit leur ordre. */
	public function testTheSameNameComesFirst(): void {

		$eFinancialYear = $this->stageNamedPurchase('ZQXV COOP 2', 'ZQXV COOP 1', NULL);

		$eThirdParty = new \thirdParty\ThirdParty(['name' => 'ZQXV COOP 2']);
		\thirdParty\ThirdPartyLib::create($eThirdParty);

		$lines = $this->tiers(TRUE, ['tiers' => ['ZQXV COOP 2']]);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));
		$this->assertEquals(['A-1 du 2096-03-01 Achat A-1' => 'ZQXV COOP 2'], $this->getThirdPartyNames($eFinancialYear, FALSE), 'l\'écriture prend le tiers de son nom');

	}

	/** Une écriture qui n'est pas validée prend, comme avant, le tiers déjà saisi qui a les mêmes mots. */
	public function testUnvalidatedEntryTakesANearName(): void {

		$eFinancialYear = $this->stageNamedPurchase('ZQXV COOP 2', 'ZQXV COOP 1', NULL);

		$lines = $this->tiers(TRUE, ['tiers' => ['ZQXV COOP 2']]);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));
		$this->assertEquals(['A-1 du 2096-03-01 Achat A-1' => 'ZQXV COOP 1'], $this->getThirdPartyNames($eFinancialYear, FALSE), 'l\'écriture prend le tiers aux mêmes mots');

	}

	/** Le même nom à la casse, aux accents, à la ponctuation ou aux espaces près est le même tiers, écriture validée comprise. */
	public function testValidatedEntryTakesTheSameNameWrittenOtherwise(): void {

		$eFinancialYear = $this->stageNamedPurchase('ZQXV COOPERATIVE-ELAN 2', 'Zqxv Coopérative Élan 2', 12);

		$lines = $this->tiers(TRUE, ['tiers' => ['ZQXV COOPERATIVE-ELAN 2']]);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));
		$this->assertEquals(['A-1 du 2096-03-01 Achat A-1' => 'Zqxv Coopérative Élan 2'], $this->getThirdPartyNames($eFinancialYear, FALSE), 'l\'écriture prend le tiers déjà saisi');
		$this->assertEquals([['Zqxv Coopérative Élan 2', 'ZQXV COOPERATIVE-ELAN 2', TRUE]], array_map(fn(array $trace) => array_slice($trace, 1), array_values($this->getRestoredTraces($eFinancialYear))), 'la trace garde les deux écritures du nom');

	}

	/** Deux tiers déjà saisis s'écrivent avec les mêmes lettres et les mêmes chiffres : l'étape demande lequel, et dit ce que fait chaque réponse. */
	public function testTwoThirdPartiesWithTheSameCharactersAreToDecide(): void {
		$this->playSameCharacters(12);
	}

	/** Une écriture qui n'est pas validée prend un nom proche, mais pas l'un des deux au hasard. */
	public function testTwoThirdPartiesWithTheSameCharactersAreToDecideForAnUnvalidatedEntry(): void {
		$this->playSameCharacters(NULL);
	}

	private function playSameCharacters(?int $number): void {

		$eFinancialYear = $this->stageNamedPurchase('ZQXV COOP 2', 'ZQXV COOP-2', $number);

		$eThirdParty = new \thirdParty\ThirdParty(['name' => 'Zqxv Coop 2.']);
		\thirdParty\ThirdPartyLib::create($eThirdParty);

		$lines = $this->tiers(TRUE, ['tiers' => ['ZQXV COOP 2']]);

		$this->assertTrue(str_starts_with(end($lines), 'REFUS 2 nom(s) proche(s)') and str_contains(end($lines), 'ZQXV COOP 2 ≈ ZQXV COOP-2 (#') and str_contains(end($lines), 'ZQXV COOP 2 ≈ Zqxv Coop 2. (#'), 'l\'étape nomme les deux : '.end($lines));
		$this->assertTrue(str_contains(end($lines), '"distincts" crée un tiers de plus') and str_contains(end($lines), '"alias" prend le tiers existant et laisse sans tiers'), 'elle dit ce que fait chaque réponse : '.end($lines));
		$this->assertEquals(['A-1 du 2096-03-01 Achat A-1' => NULL], $this->getThirdPartyNames($eFinancialYear, FALSE), 'rien n\'est posé');

		// L'un des deux n'est pas le même : l'autre l'est
		$lines = $this->tiers(TRUE, ['tiers' => ['ZQXV COOP 2'], 'distincts' => ['ZQXV COOP 2' => ['Zqxv Coop 2.']]]);

		$this->assertEquals('Tiers écrits.', end($lines), 'tranché, l\'étape écrit : '.implode(' / ', $lines));
		$this->assertEquals(['A-1 du 2096-03-01 Achat A-1' => 'ZQXV COOP-2'], $this->getThirdPartyNames($eFinancialYear, FALSE), 'l\'écriture prend celui qui reste');

	}

	/** Des deux, l'un a le nom du fichier à la casse près : c'est lui. */
	public function testTheSameNameExceptItsCaseComesFirst(): void {

		$eFinancialYear = $this->stageNamedPurchase('ZQXV COOP 2', 'ZQXV COOP-2', 12);

		$eThirdParty = new \thirdParty\ThirdParty(['name' => 'Zqxv Coop 2']);
		\thirdParty\ThirdPartyLib::create($eThirdParty);

		$lines = $this->tiers(TRUE, ['tiers' => ['ZQXV COOP 2']]);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));
		$this->assertEquals(['A-1 du 2096-03-01 Achat A-1' => 'Zqxv Coop 2'], $this->getThirdPartyNames($eFinancialYear, FALSE), 'l\'écriture prend le tiers du même nom');

	}

	/**
	 * Un exercice clos dans OTF garde un fournisseur débiteur et un créancier sans nom, compensés à son bilan. Le FEC
	 * suivant les reporte, nommés et validés : leur donner leur nom ferait diverger l'ouverture de la clôture.
	 */
	public function testTheOpeningKeepsTheClosingOfAYearClosedInOtf(): void {

		$cFinancialYear = $this->stageFinancialYears([2096 => FinancialYear::ACCRUAL, 2097 => FinancialYear::ACCRUAL]);

		$this->import($cFinancialYear[2096], [
			['1', '20960301', '20960301', self::LABEL_SUPPLIER, self::NAME_COOPERATIVE, 'A-1', 'Achat A-1', 0.0, 1516.01, NULL],
			['1', '20960301', '20960301', self::LABEL_CHARGE, '', 'A-1', 'Achat A-1', 1516.01, 0.0, NULL],
			['2', '20960305', '20960305', self::LABEL_SUPPLIER, self::NAME_GARAGE, 'R-1', 'Règlement R-1', 39.15, 0.0, NULL],
			['2', '20960305', '20960305', self::LABEL_BANK, '', 'R-1', 'Règlement R-1', 0.0, 39.15, NULL],
		], isOpening: FALSE, status: Import::OPEN);

		$this->import($cFinancialYear[2097], [
			['1', '20970101', '20960301', self::LABEL_SUPPLIER, self::NAME_COOPERATIVE, 'A-1', 'Achat A-1', 0.0, 1516.01, NULL],
			['1', '20970101', '20960305', self::LABEL_SUPPLIER, self::NAME_GARAGE, 'R-1', 'Règlement R-1', 39.15, 0.0, NULL],
			['1', '20970101', '20970101', self::LABEL_BANK, '', 'AN', 'Banque', 1476.86, 0.0, NULL],
		], isOpening: TRUE, status: Import::OPEN);

		$this->setClosed($cFinancialYear[2096]);

		$lines = $this->tiers(TRUE);
		$expected = [self::LABEL_SUPPLIER.'-0' => -1476.86];

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));
		$this->assertEquals($expected, $this->getBalanceSheetBalances($cFinancialYear[2096]), 'la clôture compense les deux tiers sans nom');
		$this->assertEquals($expected, $this->getBalanceSheetBalances($cFinancialYear[2097]), 'l\'ouverture porte le même montant');

		$ids = fn(FinancialYear $eFinancialYear) => [
			...$this->getOperationIds($eFinancialYear, self::LABEL_SUPPLIER, 'Achat A-1'),
			...$this->getOperationIds($eFinancialYear, self::LABEL_SUPPLIER, 'Règlement R-1'),
		];

		$this->assertUnnamed($cFinancialYear[2096], $ids($cFinancialYear[2096]), [], $lines);
		$this->assertUnnamed($cFinancialYear[2097], [], $ids($cFinancialYear[2097]), $lines);

		$this->assertEquals(2, count(array_keys($lines, '  '.self::NAME_COOPERATIVE.', compte '.self::LABEL_SUPPLIER.', -1 516,01 sur ces écritures', TRUE)), 'chaque exercice dit le solde du fournisseur : '.implode(' / ', $lines));
		$this->assertEquals(2, count(array_keys($lines, '  '.self::NAME_GARAGE.', compte '.self::LABEL_SUPPLIER.', 39,15 sur ces écritures', TRUE)), 'chaque exercice dit le solde de l\'autre : '.implode(' / ', $lines));

	}

	/** Un achat du même fournisseur dans un exercice clos par son import, puis dans un exercice ouvert. */
	private function stageAliasPurchases(string $accountLabel): \Collection {

		$cFinancialYear = $this->stageFinancialYears([2096 => FinancialYear::CASH, 2097 => FinancialYear::CASH]);

		foreach($cFinancialYear as $year => $eFinancialYear) {
			$this->import($eFinancialYear, [
				['1', $year.'0301', $year.'0301', $accountLabel, self::NAME_GARAGE, 'A-1', 'Achat A-1', 0.0, 50.0, NULL],
				['1', $year.'0301', $year.'0301', self::LABEL_CHARGE, '', 'A-1', 'Achat A-1', 50.0, 0.0, NULL],
			], isOpening: FALSE);
		}

		$this->setClosed($cFinancialYear[2096]);

		return $cFinancialYear;

	}

	/** L'alias d'un exercice clos par son import et d'un exercice ouvert validé ne se pose dans aucun ; non validé, dans les deux. */
	public function testAnAliasIsPutEverywhereOrNowhere(): void {
		$this->playAlias(self::LABEL_SUPPLIER);
	}

	/** De même pour un fournisseur d'immobilisations. */
	public function testAnAliasOfAnAssetSupplierIsPutEverywhereOrNowhere(): void {
		$this->playAlias('40400000');
	}

	private function playAlias(string $accountLabel): void {

		$cFinancialYear = $this->stageAliasPurchases($accountLabel);

		$rules = ['alias' => [self::NAME_GARAGE => 'ZQXV ECHO'], 'tiers' => []];
		$names = fn() => [current($this->getThirdPartyNames($cFinancialYear[2096], FALSE)), current($this->getThirdPartyNames($cFinancialYear[2097], FALSE))];

		$lines = $this->tiers(TRUE, $rules);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape passe : '.implode(' / ', $lines));
		$this->assertEquals([NULL, NULL], $names(), 'l\'écriture validée retient le nom dans les deux exercices');
		$this->assertUnnamed($cFinancialYear[2096], [], $this->getOperationIds($cFinancialYear[2096], $accountLabel, 'Achat A-1'), $lines);
		$this->assertUnnamed($cFinancialYear[2097], $this->getOperationIds($cFinancialYear[2097], $accountLabel, 'Achat A-1'), [], $lines);

		$this->setNumber($cFinancialYear[2097], 'A-1', NULL);

		$lines = $this->tiers(TRUE, $rules);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));
		$this->assertEquals(['ZQXV ECHO', 'ZQXV ECHO'], $names(), 'rien ne le retient plus');
		$this->assertEquals([['ZQXV ECHO', self::NAME_GARAGE, FALSE]], array_map(fn(array $trace) => array_slice($trace, 1), array_values($this->getRestoredTraces($cFinancialYear[2096]))), 'l\'exercice clos garde la trace d\'un nom venu du classement');
		$this->assertEquals([], $this->getRestoredTraces($cFinancialYear[2097]), 'une écriture qui n\'est pas validée n\'en laisse pas');

	}

	/**
	 * Le nom est déjà en base dans l'exercice clos par son import, l'écriture de l'exercice ouvert est figée sans lui : il
	 * ne se retire pas, et le compte rendu le dit.
	 */
	public function testANameAlreadyInBaseStays(): void {

		$cFinancialYear = $this->stageAliasPurchases(self::LABEL_SUPPLIER);

		$eThirdParty = new \thirdParty\ThirdParty(['name' => 'ZQXV ECHO']);
		\thirdParty\ThirdPartyLib::create($eThirdParty);

		$ids = $this->getOperationIds($cFinancialYear[2096], self::LABEL_SUPPLIER, 'Achat A-1');

		// Par le modèle : l'état qu'une reprise d'avant cette règle a laissé
		\journal\Operation::model()
			->whereId('IN', $ids)
			->update(['thirdParty' => $eThirdParty]);

		$lines = $this->tiers(TRUE, ['alias' => [self::NAME_GARAGE => 'ZQXV ECHO'], 'tiers' => []]);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape passe : '.implode(' / ', $lines));
		$this->assertEquals(['ZQXV ECHO', NULL], [current($this->getThirdPartyNames($cFinancialYear[2096], FALSE)), current($this->getThirdPartyNames($cFinancialYear[2097], FALSE))], 'chaque écriture reste comme elle était');
		$this->assertUnnamed($cFinancialYear[2096], [], [], $lines);
		$this->assertUnnamed($cFinancialYear[2097], $this->getOperationIds($cFinancialYear[2097], self::LABEL_SUPPLIER, 'Achat A-1'), [], $lines);
		$this->assertEquals([
			'Exercice '.$cFinancialYear[2096]->getLabel().' : 1 écriture(s) qui gardent leur nom déjà en base, une écriture figée du même tiers restant sans le sien sur leur compte : #'.$ids[0],
		], array_values(array_filter($lines, fn(string $line) => str_contains($line, 'déjà en base'))), 'le compte rendu nomme celle qui garde son nom : '.implode(' / ', $lines));

	}

	/**
	 * Une facture et l'avoir d'un autre client, sans nom, se compensent au bilan ; nommés, ils sont à l'actif et au passif.
	 * Le compte rendu, à blanc comme à l'écriture, dit quel exercice clos change et de combien.
	 */
	public function testAClosedYearWhoseBalanceSheetChangesIsListed(): void {

		$cFinancialYear = $this->stageFinancialYears([2096 => FinancialYear::CASH, 2097 => FinancialYear::CASH]);

		foreach([2096 => 30.0, 2097 => 20.0] as $year => $creditNote) {
			$this->import($cFinancialYear[$year], [
				['1', $year.'0301', $year.'0301', self::LABEL_CUSTOMER, self::NAME_CUSTOMER, 'F-A', 'Facture F-A', 100.0, 0.0, NULL],
				['1', $year.'0301', $year.'0301', self::LABEL_PRODUCT, '', 'F-A', 'Facture F-A', 0.0, 100.0, NULL],
				['2', $year.'0310', $year.'0310', self::LABEL_CUSTOMER, self::NAME_CUSTOMER_OTHER, 'V-1', 'Avoir V-1', 0.0, $creditNote, NULL],
				['2', $year.'0310', $year.'0310', self::LABEL_PRODUCT, '', 'V-1', 'Avoir V-1', $creditNote, 0.0, NULL],
			], isOpening: FALSE);
		}

		$this->setClosed($cFinancialYear[2096]);

		$expected = [
			'Exercice '.$cFinancialYear[2096]->getLabel().', clos, dont le bilan change : compte '.self::LABEL_CUSTOMER.', 0,00 à l\'actif et au passif du bilan, 30,00 après l\'étape',
			'Exercice '.$cFinancialYear[2097]->getLabel().' : compte '.self::LABEL_CUSTOMER.', 0,00 à l\'actif et au passif du bilan, 20,00 après l\'étape',
		];

		foreach([FALSE, TRUE] as $write) {

			$lines = $this->tiers($write);

			$this->assertEquals($write ? 'Tiers écrits.' : 'DRY-RUN : relancer avec write=1 pour écrire.', end($lines), 'l\'étape va au bout : '.implode(' / ', $lines));
			$this->assertEquals($expected, array_values(array_filter($lines, fn(string $line) => str_contains($line, 'à l\'actif et au passif du bilan, '))), 'le compte rendu dit le bilan d\'avant et d\'après');

		}

		$this->assertEquals([-30.0, 100.0], $this->getSortedAmounts($cFinancialYear[2096]), 'le bilan de l\'exercice clos porte les deux montants');

		// Relancée, l'étape ne change plus rien : l'exercice clos n'est plus annoncé
		$lines = $this->tiers(TRUE);

		$this->assertEquals([], array_values(array_filter($lines, fn(string $line) => str_contains($line, 'dont le bilan change'))), 'rien ne change plus : '.implode(' / ', $lines));

	}

	private function getSortedAmounts(FinancialYear $eFinancialYear): array {

		$amounts = array_values($this->getBalanceSheetBalances($eFinancialYear));
		sort($amounts);

		return $amounts;

	}

	/**
	 * Un FEC par exercice, clos par son import sauf le dernier : [année => [[à-nouveau ?, tiers, pièce, montant du 411,
	 * compte de tiers, contrepartie]]]. Sans ces deux derniers, le 41100000 et une vente ou un avoir, la banque pour un
	 * à-nouveau. Un exercice sans ligne n'a pas d'import.
	 *
	 * @param array<int, array<string, string>> $auxiliaryNumbers Le CompAuxNum de chaque tiers, par année, vide par défaut
	 */
	private function stageCarried(string $accountingType, array $entries, array $auxiliaryNumbers = []): \Collection {

		$cFinancialYear = $this->stageFinancialYears(array_fill_keys(array_keys($entries), $accountingType));

		foreach($entries as $year => $lines) {

			$status = ($year === array_key_last($entries)) ? Import::OPEN : Import::CLOSED;

			foreach([TRUE, FALSE] as $isOpening) {

				$rows = [];

				foreach($lines as $line) {

					[$isOpeningLine, $name, $document, $amount] = $line;

					if($isOpeningLine !== $isOpening) {
						continue;
					}

					$accountLabel = $line[4] ?? self::LABEL_CUSTOMER;
					$accountLabelOther = $line[5] ?? ($isOpening ? self::LABEL_BANK : self::LABEL_PRODUCT);

					$date = $year.($isOpening ? '0101' : '0601');
					$number = $document.($isOpening ? '-AN' : '');
					$description = ($isOpening ? 'Report ' : 'Vente ').$document;

					$rows[] = [$number, $date, $date, $accountLabel, $name, $document, $description, max(0.0, $amount), max(0.0, -$amount), NULL];
					$rows[] = [$number, $date, $date, $accountLabelOther, '', $document, $description, max(0.0, -$amount), max(0.0, $amount), NULL];

				}

				if($rows !== []) {
					$this->import($cFinancialYear[$year], $rows, isOpening: $isOpening, status: $status, auxiliaryNumbers: $auxiliaryNumbers[$year] ?? []);
				}

			}

			if($status === Import::CLOSED) {
				$this->setClosed($cFinancialYear[$year]);
			} else {

				foreach($lines as [, , $document]) {
					$this->setNumber($cFinancialYear[$year], $document, NULL);
				}

			}

		}

		return $cFinancialYear;

	}

	/** [« année pièce », « année pièce à-nouveau »] => nom du tiers, NULL sans tiers, des lignes de 411 du décor. */
	private function getCarriedNames(\Collection $cFinancialYear): array {

		$names = [];

		foreach($cFinancialYear->makeArray(fn($eFinancialYear) => $eFinancialYear, preserveKeys: TRUE) as $year => $eFinancialYear) {

			foreach(\journal\Operation::model()
				->select(['id', 'document', 'isOpening', 'thirdParty' => ['name']])
				->whereFinancialYear($eFinancialYear)
				->whereAccountLabel(self::LABEL_CUSTOMER)
				->sort(['id' => SORT_ASC])
				->getCollection() as $eOperation) {
				$names[$year.' '.$eOperation['document'].($eOperation['isOpening'] ? ' à-nouveau' : '')] = $eOperation['thirdParty']->empty() ? NULL : $eOperation['thirdParty']['name'];
			}

		}

		return $names;

	}

	/** L'actif et le passif du 411 à la clôture de l'exercice, et à l'ouverture du suivant. */
	private function assertCarried(FinancialYear $eFinancialYear, FinancialYear $eFinancialYearNext, float $debit, float $credit): void {

		foreach([[$eFinancialYear, FALSE, 'à la clôture'], [$eFinancialYearNext, TRUE, 'à l\'ouverture suivante']] as [$eFinancialYearRead, $isOpening, $moment]) {

			$sides = \overview\BalanceSheetLib::getThirdPartySides($eFinancialYearRead, $isOpening)[self::LABEL_CUSTOMER];

			$this->assertEquals([$debit, $credit], [$sides['debit'], $sides['credit']], 'actif et passif du 411 '.$moment.' de '.$eFinancialYear->getLabel());

		}

	}

	private function getUncarriedLine(\Collection $cOperation): string {
		return 'Écriture(s) laissée(s) sans tiers, la clôture et l\'ouverture suivante de leur compte différant avec leur nom : '.$cOperation->count().' écriture(s) : #'.implode(', #', $cOperation->getIds());
	}

	private function getCarriedOperations(\Collection $cFinancialYear, array $documents): \Collection {

		return \journal\Operation::model()
			->select('id')
			->whereFinancialYear('IN', $cFinancialYear)
			->whereAccountLabel(self::LABEL_CUSTOMER)
			->whereDocument('IN', $documents)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	/**
	 * Deux noms qui se compensent à la clôture et que le cabinet ne reporte pas : les poser donnerait un bilan d'ouverture
	 * différent du bilan de clôture (PCG art. 112-2). Les deux restent sans tiers, les autres reçoivent le leur.
	 */
	public function testTwoNamesThatTheOpeningDropsStayWithoutThirdParty(): void {
		$this->playDroppedNames(FinancialYear::ACCRUAL);
	}

	public function testTwoNamesThatTheCashOpeningDropsStayWithoutThirdParty(): void {
		$this->playDroppedNames(FinancialYear::CASH);
	}

	private function playDroppedNames(string $accountingType): void {

		$cFinancialYear = $this->stageCarried($accountingType, [
			2096 => [
				[FALSE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[FALSE, self::NAME_COOPERATIVE, 'F-2', 187.12],
				[FALSE, self::NAME_GARAGE, 'V-3', -187.12],
			],
			2097 => [
				[TRUE, self::NAME_CUSTOMER, 'F-1', 100.0],
			],
		]);

		foreach([FALSE, TRUE] as $write) {

			$lines = $this->tiers($write);

			$this->assertContainsLine($this->getUncarriedLine($this->getCarriedOperations($cFinancialYear, ['F-2', 'V-3'])), $lines);
			$this->assertContainsLine('  '.self::NAME_COOPERATIVE.', compte 41100000, 187,12 à la clôture de l\'exercice '.$cFinancialYear[2096]->getLabel().' et 0,00 à l\'ouverture suivante', $lines);
			$this->assertContainsLine('  '.self::NAME_GARAGE.', compte 41100000, -187,12 à la clôture de l\'exercice '.$cFinancialYear[2096]->getLabel().' et 0,00 à l\'ouverture suivante', $lines);
			$this->assertEquals(1, count(array_filter($lines, fn($line) => preg_match('/^Tiers : .* : 2 · déjà rattachées, laissées : 0$/u', $line) === 1)), 'seules la facture et son report sont rattachés : '.implode(' / ', $lines));
			$this->assertEquals([], array_values(array_filter($lines, fn($line) => str_contains($line, 'dont le bilan change') or str_contains($line, 'déjà en base'))), 'le bilan de l\'exercice clos ne change pas, et aucun nom en base n\'est en cause');

		}

		$this->assertEquals([
			'2096 F-1' => self::NAME_CUSTOMER,
			'2096 F-2' => NULL,
			'2096 V-3' => NULL,
			'2097 F-1 à-nouveau' => self::NAME_CUSTOMER,
		], $this->getCarriedNames($cFinancialYear), 'les deux noms non reportés ne sont pas posés');
		$this->assertEquals(1, count(array_filter($lines, fn($line) => str_starts_with($line, 'Comptes : 1 · écritures : 2 · '))), 'la dernière ligne compte les écritures laissées sans tiers : '.implode(' / ', $lines));

		$this->assertCarried($cFinancialYear[2096], $cFinancialYear[2097], 100.0, 0.0);

		$this->assertEquals([self::NAME_CUSTOMER], array_column($this->getTracedNames($cFinancialYear[2096]), 1), 'le journal ne garde que le nom posé');

	}

	/** Le cabinet écrit un tiers autrement l'année suivante, pour le même montant : ni l'actif ni le passif ne changent. */
	public function testAThirdPartyRenamedByTheOpeningKeepsItsTwoNames(): void {

		$cFinancialYear = $this->stageCarried(FinancialYear::ACCRUAL, [
			2096 => [
				[FALSE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[FALSE, self::NAME_COOPERATIVE, 'V-2', -40.0],
			],
			2097 => [
				[TRUE, self::NAME_CUSTOMER_OTHER, 'F-1', 100.0],
				[TRUE, self::NAME_COOPERATIVE, 'V-2', -40.0],
			],
		]);

		$lines = $this->tiers(TRUE);

		$this->assertEquals([], array_values(array_filter($lines, fn($line) => str_contains($line, 'ouverture suivante'))), 'aucun nom n\'est laissé');
		$this->assertEquals([
			'2096 F-1' => self::NAME_CUSTOMER,
			'2096 V-2' => self::NAME_COOPERATIVE,
			'2097 F-1 à-nouveau' => self::NAME_CUSTOMER_OTHER,
			'2097 V-2 à-nouveau' => self::NAME_COOPERATIVE,
		], $this->getCarriedNames($cFinancialYear), 'chaque écriture porte le nom de sa ligne');

		$this->assertCarried($cFinancialYear[2096], $cFinancialYear[2097], 100.0, 40.0);

	}

	/** Un solde inégal au seul passage du milieu : le tiers est sans nom sur le compte dans tous les exercices. */
	public function testAThirdPartyDroppedOnceLosesItsNameInEveryYear(): void {

		$cFinancialYear = $this->stageCarried(FinancialYear::ACCRUAL, [
			2095 => [
				[FALSE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[FALSE, self::NAME_COOPERATIVE, 'V-2', -40.0],
			],
			2096 => [
				[TRUE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[TRUE, self::NAME_COOPERATIVE, 'V-2', -40.0],
				[FALSE, self::NAME_GARAGE, 'F-3', 40.0],
			],
			2097 => [
				[TRUE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[FALSE, self::NAME_COOPERATIVE, 'V-4', -25.0],
			],
			2098 => [
				[TRUE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[TRUE, self::NAME_COOPERATIVE, 'V-4', -25.0],
			],
		]);

		$lines = $this->tiers(TRUE);

		$this->assertContainsLine($this->getUncarriedLine($this->getCarriedOperations($cFinancialYear, ['V-2', 'F-3', 'V-4'])), $lines);
		$this->assertEquals([
			'2095 F-1' => self::NAME_CUSTOMER,
			'2095 V-2' => NULL,
			'2096 F-1 à-nouveau' => self::NAME_CUSTOMER,
			'2096 V-2 à-nouveau' => NULL,
			'2096 F-3' => NULL,
			'2097 F-1 à-nouveau' => self::NAME_CUSTOMER,
			'2097 V-4' => NULL,
			'2098 F-1 à-nouveau' => self::NAME_CUSTOMER,
			'2098 V-4 à-nouveau' => NULL,
		], $this->getCarriedNames($cFinancialYear), 'les deux tiers du passage inégal sont sans nom partout');

		$this->assertCarried($cFinancialYear[2095], $cFinancialYear[2096], 60.0, 0.0);
		$this->assertCarried($cFinancialYear[2096], $cFinancialYear[2097], 100.0, 0.0);
		$this->assertCarried($cFinancialYear[2097], $cFinancialYear[2098], 75.0, 0.0);

	}

	/**
	 * Un tiers perd son nom pour le passage de 2096, et le passage de 2095, où le cabinet l'avait écrit autrement, n'est
	 * alors plus égal : le second nom part aussi.
	 */
	public function testANameWithdrawnIsJudgedAgainInTheOtherYears(): void {
		$this->playWithdrawnTwice(fn(array $lines) => $lines);
	}

	/** Les mêmes lignes dans l'ordre inverse : chaque tour juge tous les passages avant de retirer un nom. */
	public function testANameWithdrawnDoesNotDependOnTheOrderOfTheLines(): void {
		$this->playWithdrawnTwice(array_reverse(...));
	}

	private function playWithdrawnTwice(\Closure $order): void {

		$cFinancialYear = $this->stageCarried(FinancialYear::ACCRUAL, array_map($order, [
			2095 => [
				[FALSE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[FALSE, self::NAME_COOPERATIVE, 'V-2', -50.0],
			],
			2096 => [
				[TRUE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[TRUE, self::NAME_GARAGE, 'V-2', -50.0],
				[FALSE, self::NAME_COOPERATIVE, 'V-3', -30.0],
				[FALSE, self::NAME_CUSTOMER_OTHER, 'F-4', 30.0],
			],
			2097 => [
				[TRUE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[TRUE, self::NAME_GARAGE, 'V-2', -50.0],
			],
		]));

		$this->tiers(TRUE);

		$names = $this->getCarriedNames($cFinancialYear);
		ksort($names);

		$expected = [
			'2095 F-1' => self::NAME_CUSTOMER,
			'2095 V-2' => NULL,
			'2096 F-1 à-nouveau' => self::NAME_CUSTOMER,
			'2096 V-2 à-nouveau' => NULL,
			'2096 V-3' => NULL,
			'2096 F-4' => NULL,
			'2097 F-1 à-nouveau' => self::NAME_CUSTOMER,
			'2097 V-2 à-nouveau' => NULL,
		];
		ksort($expected);

		$this->assertEquals($expected, $names, 'les noms qui rompent un passage après le premier retrait partent aussi');

		$this->assertCarried($cFinancialYear[2095], $cFinancialYear[2096], 50.0, 0.0);
		$this->assertCarried($cFinancialYear[2096], $cFinancialYear[2097], 50.0, 0.0);

	}

	private function getUnevenLine(string $accountLabel, FinancialYear $eFinancialYear, string $closing, string $opening): string {
		return '  compte '.$accountLabel.', '.$closing.' au passif à la clôture de l\'exercice '.$eFinancialYear->getLabel().', '.$opening.' à l\'ouverture suivante';
	}

	/**
	 * Le cabinet change le numéro de son collectif : aucun des deux comptes n'a le même solde des deux côtés, et retirer
	 * les noms compenserait une créance et une dette qu'il a reportées (PCG art. 112-2).
	 */
	public function testARenumberedAccountKeepsItsNames(): void {

		$cFinancialYear = $this->stageCarried(FinancialYear::ACCRUAL, [
			2096 => [
				[FALSE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[FALSE, self::NAME_COOPERATIVE, 'V-2', -40.0],
			],
			2097 => [
				[TRUE, self::NAME_CUSTOMER, 'F-1', 100.0, '41110000'],
				[TRUE, self::NAME_COOPERATIVE, 'V-2', -40.0, '41110000'],
			],
		]);

		$lines = $this->tiers(TRUE);

		$this->assertContainsLine('Compte(s) dont l\'actif ou le passif diffère entre une clôture et l\'ouverture suivante, à regarder dans les fichiers : 2', $lines);
		$this->assertContainsLine($this->getUnevenLine(self::LABEL_CUSTOMER, $cFinancialYear[2096], '100,00 à l\'actif et 40,00', '0,00 et 0,00'), $lines);
		$this->assertContainsLine($this->getUnevenLine('41110000', $cFinancialYear[2096], '0,00 à l\'actif et 0,00', '100,00 et 40,00'), $lines);
		$this->assertEquals([], array_values(array_filter($lines, fn($line) => str_starts_with($line, 'Écriture(s) laissée(s) sans tiers'))), 'aucun nom n\'est laissé');

		$this->assertEquals(4, \journal\Operation::model()
			->whereFinancialYear('IN', $cFinancialYear)
			->whereAccountLabel('IN', [self::LABEL_CUSTOMER, '41110000'])
			->whereThirdParty('!=', NULL)
			->count(), 'les quatre lignes portent leur nom');

	}

	/** Un à-nouveau corrigé par le cabinet, d'un centime ou de dix euros : le retrait ne rendrait pas l'égalité. */
	public function testACorrectedOpeningKeepsItsNames(): void {
		$this->playCorrectedOpening(90.0, '90,00');
	}

	public function testAnOpeningOneCentAwayKeepsItsNames(): void {
		$this->playCorrectedOpening(99.99, '99,99');
	}

	private function playCorrectedOpening(float $opening, string $openingLabel): void {

		$cFinancialYear = $this->stageCarried(FinancialYear::ACCRUAL, [
			2096 => [
				[FALSE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[FALSE, self::NAME_COOPERATIVE, 'V-2', -40.0],
			],
			2097 => [
				[TRUE, self::NAME_CUSTOMER, 'F-1', $opening],
				[TRUE, self::NAME_COOPERATIVE, 'V-2', -40.0],
			],
		]);

		foreach([FALSE, TRUE] as $write) {

			$lines = $this->tiers($write);

			$this->assertContainsLine('Compte(s) dont l\'actif ou le passif diffère entre une clôture et l\'ouverture suivante, à regarder dans les fichiers : 1', $lines);
			$this->assertContainsLine($this->getUnevenLine(self::LABEL_CUSTOMER, $cFinancialYear[2096], '100,00 à l\'actif et 40,00', $openingLabel.' et 40,00'), $lines);

		}

		$this->assertEquals([
			'2096 F-1' => self::NAME_CUSTOMER,
			'2096 V-2' => self::NAME_COOPERATIVE,
			'2097 F-1 à-nouveau' => self::NAME_CUSTOMER,
			'2097 V-2 à-nouveau' => self::NAME_COOPERATIVE,
		], $this->getCarriedNames($cFinancialYear), 'chaque écriture porte le nom de sa ligne');

	}

	/**
	 * Un passage au même solde retire deux noms, dans tous les exercices. Le passage suivant, dont le solde diffère, se dit
	 * avec l'actif et le passif que ce retrait laisse.
	 */
	public function testAnUnevenYearIsReportedAfterTheWithdrawalOfAnother(): void {

		$cFinancialYear = $this->stageCarried(FinancialYear::ACCRUAL, [
			2095 => [
				[FALSE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[FALSE, self::NAME_COOPERATIVE, 'F-2', 187.12],
				[FALSE, self::NAME_GARAGE, 'V-3', -187.12],
			],
			2096 => [
				[TRUE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[FALSE, self::NAME_COOPERATIVE, 'V-4', -30.0],
			],
			2097 => [
				[TRUE, self::NAME_CUSTOMER, 'F-1', 90.0],
				[TRUE, self::NAME_COOPERATIVE, 'V-4', -30.0],
			],
		]);

		$lines = $this->tiers(TRUE);

		$this->assertContainsLine($this->getUncarriedLine($this->getCarriedOperations($cFinancialYear, ['F-2', 'V-3', 'V-4'])), $lines);
		$this->assertContainsLine('Compte(s) dont l\'actif ou le passif diffère entre une clôture et l\'ouverture suivante, à regarder dans les fichiers : 1', $lines);
		$this->assertContainsLine($this->getUnevenLine(self::LABEL_CUSTOMER, $cFinancialYear[2096], '70,00 à l\'actif et 0,00', '60,00 et 0,00'), $lines);
		$this->assertCarried($cFinancialYear[2095], $cFinancialYear[2096], 100.0, 0.0);

	}

	/** Le fichier de l'exercice d'après n'a aucun à-nouveau : deux noms qui se compensent à la clôture restent. */
	public function testAYearWithoutOpeningIsNotCompared(): void {

		$cFinancialYear = $this->stageCarried(FinancialYear::ACCRUAL, [
			2096 => [
				[FALSE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[FALSE, self::NAME_COOPERATIVE, 'V-2', -100.0],
			],
			2097 => [
				[FALSE, self::NAME_CUSTOMER_OTHER, 'F-3', 50.0],
			],
		]);

		$lines = $this->tiers(TRUE);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));
		$this->assertEquals([], array_values(array_filter($lines, fn($line) => str_contains($line, 'ouverture suivante'))), 'rien n\'est jugé');
		$this->assertEquals([
			'2096 F-1' => self::NAME_CUSTOMER,
			'2096 V-2' => self::NAME_COOPERATIVE,
			'2097 F-3' => self::NAME_CUSTOMER_OTHER,
		], $this->getCarriedNames($cFinancialYear), 'chaque écriture porte le nom de sa ligne');

	}

	/** L'exercice d'après n'est pas repris : l'à-nouveau de 2097 ne reporte pas la clôture de 2095. */
	public function testAMissingYearIsNotAPassage(): void {

		$cFinancialYear = $this->stageCarried(FinancialYear::ACCRUAL, [
			2095 => [
				[FALSE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[FALSE, self::NAME_COOPERATIVE, 'V-2', -40.0],
			],
			2097 => [
				[TRUE, self::NAME_CUSTOMER, 'F-1', 60.0],
			],
		]);

		$lines = $this->tiers(TRUE);

		$this->assertEquals([], array_values(array_filter($lines, fn($line) => str_contains($line, 'ouverture suivante'))), 'rien n\'est jugé');
		$this->assertEquals([
			'2095 F-1' => self::NAME_CUSTOMER,
			'2095 V-2' => self::NAME_COOPERATIVE,
			'2097 F-1 à-nouveau' => self::NAME_CUSTOMER,
		], $this->getCarriedNames($cFinancialYear), 'chaque écriture porte le nom de sa ligne');

	}

	/**
	 * Sans l'exercice d'avant, un à-nouveau du même montant que la clôture de 2095, née d'un remboursement, reste une
	 * facture que le règlement solde.
	 */
	public function testAnOpeningAfterAMissingYearIsAnInvoice(): void {

		$cFinancialYear = $this->stageCarried(FinancialYear::ACCRUAL, [
			2095 => [
				[FALSE, self::NAME_COOPERATIVE, 'R-1', 100.0, self::LABEL_CUSTOMER, self::LABEL_BANK],
			],
			2097 => [
				[TRUE, self::NAME_COOPERATIVE, 'F-1', 100.0],
				[FALSE, self::NAME_CUSTOMER, 'F-2', 200.0],
				[FALSE, self::NAME_COOPERATIVE, 'R-3', -150.0, self::LABEL_CUSTOMER, self::LABEL_BANK],
			],
		]);

		$lines = $this->tiers(TRUE);

		$this->assertEquals('Tiers écrits.', end($lines), 'aucun règlement n\'est à trancher : '.implode(' / ', $lines));
		$this->assertEquals(self::NAME_COOPERATIVE, $this->getCarriedNames($cFinancialYear)['2097 R-3'], 'le règlement garde son nom');

	}

	/** Un règlement sans facture reporté deux fois : chaque exercice dit le solde du tiers, 40,00, et non la somme des trois lignes. */
	public function testACarriedSettlementIsReportedYearByYear(): void {

		$cFinancialYear = $this->stageCarried(FinancialYear::ACCRUAL, [
			2095 => [
				[FALSE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[FALSE, self::NAME_COOPERATIVE, 'R-2', -40.0, self::LABEL_CUSTOMER, self::LABEL_BANK],
			],
			2096 => [
				[TRUE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[TRUE, self::NAME_COOPERATIVE, 'R-2', -40.0],
			],
			2097 => [
				[TRUE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[TRUE, self::NAME_COOPERATIVE, 'R-2', -40.0],
			],
		]);

		$lines = $this->tiers(TRUE);

		$reported = array_values(array_filter($lines, fn(string $line) => str_contains($line, ' sur ces écritures')));

		$this->assertEquals(array_map(
			fn(int $year) => '  '.self::NAME_COOPERATIVE.', compte '.self::LABEL_CUSTOMER.', -40,00 sur ces écritures de l\'exercice '.$cFinancialYear[$year]->getLabel(),
			[2095, 2096, 2097],
		), $reported, 'une ligne par exercice, au solde du tiers : '.implode(' / ', $lines));

	}

	/**
	 * Un seul des deux fichiers a un compte auxiliaire : la part sans tiers du compte se compense à l'ouverture et pas à
	 * la clôture. Le total est le même et aucun tiers ne diffère, aucun nom ne part donc, et le compte se dit.
	 * En trésorerie, où l'import ne crée pas le tiers d'un compte auxiliaire et laisse ce nom à l'étape.
	 */
	public function testAnUnnamedPartOffsetOnOneSideIsReported(): void {

		$cFinancialYear = $this->stageCarried(FinancialYear::CASH, [
			2096 => [
				[FALSE, self::NAME_CUSTOMER, 'F-1', 110.0],
				[FALSE, self::NAME_COOPERATIVE, 'V-2', -10.0],
				[FALSE, '', 'V-3', -40.0],
			],
			2097 => [
				[TRUE, self::NAME_CUSTOMER, 'F-1', 110.0],
				[TRUE, self::NAME_COOPERATIVE, 'V-2', -10.0],
				[TRUE, '', 'V-3', -40.0],
			],
		], [2096 => [self::NAME_CUSTOMER => 'ALPHA', self::NAME_COOPERATIVE => 'BRAVO']]);

		$lines = $this->tiers(TRUE);

		$this->assertContainsLine('Compte(s) dont l\'actif ou le passif diffère entre une clôture et l\'ouverture suivante, à regarder dans les fichiers : 1', $lines);
		$this->assertContainsLine($this->getUnevenLine(self::LABEL_CUSTOMER, $cFinancialYear[2096], '110,00 à l\'actif et 50,00', '70,00 et 10,00'), $lines);
		$this->assertEquals([
			'2096 F-1' => self::NAME_CUSTOMER,
			'2096 V-2' => self::NAME_COOPERATIVE,
			'2096 V-3' => NULL,
			'2097 F-1 à-nouveau' => self::NAME_CUSTOMER,
			'2097 V-2 à-nouveau' => self::NAME_COOPERATIVE,
			'2097 V-3 à-nouveau' => NULL,
		], $this->getCarriedNames($cFinancialYear), 'aucun nom ne part');

	}

	private function getUnnamedOpeningLine(FinancialYear $eFinancialYear, string $amount): string {
		return '  compte '.self::LABEL_CUSTOMER.', '.$amount.' sans tiers à l\'ouverture de l\'exercice '.$eFinancialYear->getLabel();
	}

	/**
	 * L'à-nouveau du fichier a une part sans tiers et ne nomme plus deux tiers qui se compensent : ils peuvent être dans
	 * cette part. Le bilan les rouvre sur leur solde de clôture, leurs noms restent, et la part se dit à chaque passage
	 * où elle est reconduite.
	 */
	public function testAnUnnamedOpeningKeepsTheNamesOfTheClosing(): void {

		$cFinancialYear = $this->stageCarried(FinancialYear::ACCRUAL, [
			2095 => [
				[FALSE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[FALSE, self::NAME_COOPERATIVE, 'F-2', 10.0],
				[FALSE, self::NAME_GARAGE, 'V-3', -10.0],
				[FALSE, '', 'V-4', -40.0],
			],
			2096 => [
				[TRUE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[TRUE, '', 'V-4', -40.0],
			],
			2097 => [
				[TRUE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[TRUE, '', 'V-4', -40.0],
			],
		]);

		$lines = $this->tiers(TRUE);

		$this->assertEquals([], array_values(array_filter($lines, fn(string $line) => str_contains($line, 'ouverture suivante'))), 'aucun nom ne part');
		$this->assertContainsLine('À-nouveau(x) resté(s) sans tiers, sur un compte dont la clôture nomme des tiers : 2', $lines);
		$this->assertContainsLine($this->getUnnamedOpeningLine($cFinancialYear[2096], '-40,00'), $lines);
		$this->assertContainsLine($this->getUnnamedOpeningLine($cFinancialYear[2097], '-40,00'), $lines);

		$names = $this->getCarriedNames($cFinancialYear);

		$this->assertEquals([self::NAME_COOPERATIVE, self::NAME_GARAGE], [$names['2095 F-2'], $names['2095 V-3']], 'les deux tiers absents des à-nouveaux gardent leur nom');

		$this->assertCarried($cFinancialYear[2095], $cFinancialYear[2096], 70.0, 10.0);
		$this->assertCarried($cFinancialYear[2096], $cFinancialYear[2097], 70.0, 10.0);

	}

	/** Un tiers que seule l'ouverture nomme n'a pas de solde à la clôture : l'à-nouveau sans tiers ne lui garde pas son nom. */
	public function testAThirdPartyNamedOnlyAtTheOpeningLosesItsName(): void {

		$cFinancialYear = $this->stageCarried(FinancialYear::ACCRUAL, [
			2096 => [
				[FALSE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[FALSE, '', 'V-4', -40.0],
			],
			2097 => [
				[TRUE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[TRUE, self::NAME_GARAGE, 'V-3', -10.0],
				[TRUE, '', 'V-4', -30.0],
				[FALSE, self::NAME_GARAGE, 'F-5', 25.0],
			],
		]);

		$lines = $this->tiers(TRUE);

		$this->assertContainsLine('À-nouveau(x) resté(s) sans tiers, sur un compte dont la clôture nomme des tiers : 1', $lines);
		$this->assertContainsLine($this->getUnnamedOpeningLine($cFinancialYear[2097], '-40,00'), $lines);

		$names = $this->getCarriedNames($cFinancialYear);

		$this->assertEquals([self::NAME_CUSTOMER, NULL, NULL], [$names['2096 F-1'], $names['2097 V-3 à-nouveau'], $names['2097 F-5']], 'le tiers de la clôture garde son nom, celui de l\'ouverture le perd partout');

		$this->assertCarried($cFinancialYear[2096], $cFinancialYear[2097], 60.0, 0.0);

	}

	/**
	 * La part sans tiers vient de l'étape, qui retire son nom à un règlement sans facture. Un compte dont la clôture ne
	 * nomme personne n'est pas dit.
	 */
	public function testASettlementWithoutItsNameKeepsTheNamesOfTheClosing(): void {

		$cFinancialYear = $this->stageCarried(FinancialYear::ACCRUAL, [
			2096 => [
				[FALSE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[FALSE, self::NAME_CUSTOMER_OTHER, 'F-2', 10.0],
				[FALSE, self::NAME_GARAGE, 'V-3', -10.0],
				[FALSE, self::NAME_COOPERATIVE, 'R-4', -40.0, self::LABEL_CUSTOMER, self::LABEL_BANK],
				[FALSE, '', 'D-5', -30.0, self::LABEL_SUPPLIER],
			],
			2097 => [
				[TRUE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[TRUE, self::NAME_COOPERATIVE, 'R-4', -40.0],
				[TRUE, '', 'D-5', -30.0, self::LABEL_SUPPLIER],
			],
		]);

		$lines = $this->tiers(TRUE);

		$this->assertEquals([], array_values(array_filter($lines, fn(string $line) => str_contains($line, 'ouverture suivante'))), 'l\'égalité ne retire aucun nom');
		$this->assertContainsLine('À-nouveau(x) resté(s) sans tiers, sur un compte dont la clôture nomme des tiers : 1', $lines);
		$this->assertContainsLine($this->getUnnamedOpeningLine($cFinancialYear[2097], '-40,00'), $lines);

		$names = $this->getCarriedNames($cFinancialYear);

		$this->assertEquals([self::NAME_CUSTOMER_OTHER, self::NAME_GARAGE, NULL], [$names['2096 F-2'], $names['2096 V-3'], $names['2096 R-4']], 'seul le règlement perd son nom');

		$this->assertCarried($cFinancialYear[2096], $cFinancialYear[2097], 70.0, 10.0);

	}

	/** Un règlement sans facture du dernier exercice dont le nom part avec un passage : il n'y a plus rien à trancher. */
	public function testASettlementThatLosesItsNameIsNotToDecide(): void {

		$cFinancialYear = $this->stageCarried(FinancialYear::ACCRUAL, [
			2096 => [
				[FALSE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[FALSE, self::NAME_COOPERATIVE, 'R-2', -40.0, self::LABEL_CUSTOMER, self::LABEL_BANK],
			],
			2097 => [
				[TRUE, self::NAME_CUSTOMER, 'F-1', 60.0],
				[FALSE, self::NAME_COOPERATIVE, 'R-3', -25.0, self::LABEL_CUSTOMER, self::LABEL_BANK],
			],
		]);

		$lines = $this->tiers(TRUE);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));
		$this->assertEquals([NULL, NULL], [$this->getCarriedNames($cFinancialYear)['2096 R-2'], $this->getCarriedNames($cFinancialYear)['2097 R-3']], 'les deux règlements restent sans tiers');

	}

	/**
	 * L'exercice d'après n'a pas d'import : ouvert puis clos dans OTF, il reprend à son ouverture les tiers de la clôture
	 * d'avant, et son bilan change avec elle.
	 */
	public function testAClosedYearWithoutImportWhoseBalanceSheetChangesIsListed(): void {

		$cFinancialYear = $this->stageCarried(FinancialYear::CASH, [
			2096 => [
				[FALSE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[FALSE, self::NAME_COOPERATIVE, 'V-2', -30.0],
			],
			2097 => [],
		]);

		OpeningLib::open($cFinancialYear[2096], $cFinancialYear[2097], []);
		$this->setClosed($cFinancialYear[2097]);

		foreach([FALSE, TRUE] as $write) {

			$lines = $this->tiers($write);

			foreach([2096, 2097] as $year) {
				$this->assertContainsLine('Exercice '.$cFinancialYear[$year]->getLabel().', clos, dont le bilan change : compte '.self::LABEL_CUSTOMER.', 0,00 à l\'actif et au passif du bilan, 30,00 après l\'étape', $lines);
			}

			$this->assertEquals(1, count(array_filter($lines, fn($line) => str_starts_with($line, 'Comptes : ') and str_ends_with($line, ' · après l\'étape : 30,00'))), 'le total ne porte que l\'exercice importé : '.implode(' / ', $lines));

		}

		// Relancée, l'étape ne change plus rien : l'exercice importé est encore dit, celui qu'aucun fichier n'a rempli ne l'est plus
		$lines = $this->tiers(TRUE);

		$this->assertContainsLine('Exercice '.$cFinancialYear[2096]->getLabel().' : compte '.self::LABEL_CUSTOMER.', 30,00 à l\'actif et au passif du bilan, 30,00 après l\'étape', $lines);
		$this->assertEquals([], array_values(array_filter($lines, fn($line) => str_starts_with($line, 'Exercice '.$cFinancialYear[2097]->getLabel()) and str_contains($line, 'à l\'actif et au passif du bilan'))), 'l\'exercice sans import ne change pas : '.implode(' / ', $lines));

	}

	/** Un nom déjà en base ne bouge pas, et le compte rendu nomme celui qui laisse les deux bilans différents. */
	public function testANameInBaseThatTheOpeningDropsIsReported(): void {

		$cFinancialYear = $this->stageCarried(FinancialYear::ACCRUAL, [
			2096 => [
				[FALSE, self::NAME_CUSTOMER, 'F-1', 100.0],
				[FALSE, self::NAME_COOPERATIVE, 'F-2', 187.12],
				[FALSE, self::NAME_GARAGE, 'V-3', -187.12],
			],
			2097 => [
				[TRUE, self::NAME_CUSTOMER, 'F-1', 100.0],
			],
		]);

		$cThirdParty = new \Collection();

		foreach(['F-2' => self::NAME_COOPERATIVE, 'V-3' => self::NAME_GARAGE] as $document => $name) {

			$cThirdParty[$document] = \thirdParty\ThirdPartyLib::getOrCreateByName($name);

			// Par le modèle : le nom qu'une reprise antérieure a posé, dans un exercice qu'acceptWrite() ferme
			$affected = \journal\Operation::model()
				->whereFinancialYear($cFinancialYear[2096])
				->whereDocument($document)
				->whereAccountLabel(self::LABEL_CUSTOMER)
				->update(['thirdParty' => $cThirdParty[$document]]);

			$this->assertEquals(1, $affected, 'le décor porte la pièce '.$document);

		}

		$lines = $this->tiers(TRUE);

		$this->assertContainsLine('Tiers déjà en base dont le nom laisse la clôture et l\'ouverture suivante de leur compte différentes : 2', $lines);
		$this->assertContainsLine('  '.self::NAME_COOPERATIVE.' (#'.$cThirdParty['F-2']['id'].'), compte 41100000, 187,12 à la clôture de l\'exercice '.$cFinancialYear[2096]->getLabel().' et 0,00 à l\'ouverture suivante', $lines);
		$this->assertContainsLine('  '.self::NAME_GARAGE.' (#'.$cThirdParty['V-3']['id'].'), compte 41100000, -187,12 à la clôture de l\'exercice '.$cFinancialYear[2096]->getLabel().' et 0,00 à l\'ouverture suivante', $lines);

		$this->assertEquals([
			'2096 F-1' => self::NAME_CUSTOMER,
			'2096 F-2' => self::NAME_COOPERATIVE,
			'2096 V-3' => self::NAME_GARAGE,
			'2097 F-1 à-nouveau' => self::NAME_CUSTOMER,
		], $this->getCarriedNames($cFinancialYear), 'les noms en base restent, et l\'étape pose les autres');

	}

	/** Une clôture faite dans OTF fige les noms : le passage vers l'exercice suivant ne se juge pas. */
	public function testTheOpeningAfterAYearClosedInOtfIsNotJudged(): void {

		$cFinancialYear = $this->stageCarried(FinancialYear::ACCRUAL, [
			2096 => [
				[FALSE, self::NAME_CUSTOMER, 'F-1', 100.0],
			],
			2097 => [
				[TRUE, self::NAME_CUSTOMER_OTHER, 'F-1', 60.0],
				[TRUE, self::NAME_COOPERATIVE, 'V-2', -10.0],
			],
		]);

		$affected = Import::model()
			->whereFinancialYear($cFinancialYear[2096])
			->update(['financialYearStatus' => Import::OPEN]);

		$this->assertEquals(1, $affected, 'le décor porte l\'import de 2096');

		$lines = $this->tiers(TRUE);

		$this->assertEquals([], array_values(array_filter($lines, fn($line) => str_contains($line, 'ouverture suivante'))), 'rien n\'est jugé');
		$this->assertEquals([
			'2096 F-1' => NULL,
			'2097 F-1 à-nouveau' => self::NAME_CUSTOMER_OTHER,
			'2097 V-2 à-nouveau' => self::NAME_COOPERATIVE,
		], $this->getCarriedNames($cFinancialYear), 'l\'exercice ouvert reçoit les noms de son fichier');

	}

	/**
	 * La facture d'un alias est validée, son règlement non : nommer le seul règlement laisserait le compte à l'actif et au
	 * passif, et ferait chercher une facture qui est là. Aucun des deux n'est nommé, et l'étape ne s'arrête pas.
	 */
	public function testASettlementFollowsItsFrozenInvoice(): void {
		$this->playFrozenInvoice([]);
	}

	/** De même en trésorerie quand le cabinet donne un compte auxiliaire au tiers. */
	public function testASettlementFollowsItsFrozenInvoiceWithAnAuxiliaryAccount(): void {
		$this->playFrozenInvoice([self::NAME_GARAGE => 'BRAVO']);
	}

	private function playFrozenInvoice(array $auxiliaryNumbers): void {

		$eFinancialYear = $this->stageFinancialYears([2096 => FinancialYear::CASH])[2096];

		$this->import($eFinancialYear, [
			['1', '20960305', '20960305', self::LABEL_CUSTOMER, self::NAME_GARAGE, 'F-B', 'Facture F-B', 40.0, 0.0, NULL],
			['1', '20960305', '20960305', self::LABEL_PRODUCT, '', 'F-B', 'Facture F-B', 0.0, 40.0, NULL],
			['2', '20960320', '20960320', self::LABEL_CUSTOMER, self::NAME_GARAGE, 'R-B', 'Règlement R-B', 0.0, 40.0, NULL],
			['2', '20960320', '20960320', self::LABEL_BANK, '', 'R-B', 'Règlement R-B', 40.0, 0.0, NULL],
		], isOpening: FALSE, auxiliaryNumbers: $auxiliaryNumbers);

		$this->setNumber($eFinancialYear, 'R-B', NULL);

		$lines = $this->tiers(TRUE, ['alias' => [self::NAME_GARAGE => 'ZQXV ECHO'], 'tiers' => []]);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape ne s\'arrête pas : '.implode(' / ', $lines));
		$this->assertEquals([NULL, NULL], array_values($this->getThirdPartyNames($eFinancialYear, FALSE)), 'ni la facture ni le règlement ne reçoit le nom');
		$this->assertUnnamed($eFinancialYear, $this->getOperationIds($eFinancialYear, self::LABEL_CUSTOMER, 'Facture F-B'), $this->getOperationIds($eFinancialYear, self::LABEL_CUSTOMER, 'Règlement R-B'), $lines);
		$this->assertEquals([], $this->getBookBalances($eFinancialYear), 'les écritures seules soldent le compte');
		$this->assertEquals([], $this->getBalanceSheetBalances($eFinancialYear), 'le bilan ne porte rien, ni à l\'actif ni au passif');

	}

	/**
	 * Le fichier nomme aussi les lignes de charge : celle d'un alias, validée, ne retient aucune autre écriture, le bilan
	 * ne lisant pas le tiers d'une charge. Le fournisseur garde son nom à la clôture comme à l'ouverture.
	 */
	public function testAFrozenExpenseHoldsNoOtherLine(): void {

		$cFinancialYear = $this->stageFinancialYears([2096 => FinancialYear::ACCRUAL, 2097 => FinancialYear::ACCRUAL]);

		$this->import($cFinancialYear[2096], [
			['1', '20960301', '20960301', self::LABEL_SUPPLIER, self::NAME_GARAGE, 'A-1', 'Achat A-1', 0.0, 50.0, NULL],
			['1', '20960301', '20960301', self::LABEL_CHARGE, self::NAME_GARAGE, 'A-1', 'Achat A-1', 50.0, 0.0, NULL],
		], isOpening: FALSE);

		$this->import($cFinancialYear[2097], [
			['1', '20970101', '20960301', self::LABEL_SUPPLIER, self::NAME_GARAGE, 'A-1', 'Achat A-1', 0.0, 50.0, NULL],
			['1', '20970101', '20970101', self::LABEL_BANK, '', 'A-1', 'Achat A-1', 50.0, 0.0, NULL],
		], isOpening: TRUE, status: Import::OPEN);

		$this->import($cFinancialYear[2097], [
			['2', '20970305', '20970305', self::LABEL_CHARGE, self::NAME_GARAGE, 'A-2', 'Achat A-2', 20.0, 0.0, NULL],
			['2', '20970305', '20970305', self::LABEL_BANK, '', 'A-2', 'Achat A-2', 0.0, 20.0, NULL],
			['3', '20970310', '20970310', self::LABEL_CHARGE, self::NAME_GARAGE, 'A-3', 'Achat A-3', 30.0, 0.0, NULL],
			['3', '20970310', '20970310', self::LABEL_BANK, '', 'A-3', 'Achat A-3', 0.0, 30.0, NULL],
		], isOpening: FALSE, status: Import::OPEN);

		$this->setClosed($cFinancialYear[2096]);
		$this->setNumber($cFinancialYear[2097], 'A-1', NULL);
		$this->setNumber($cFinancialYear[2097], 'A-3', NULL);

		$lines = $this->tiers(TRUE, ['alias' => [self::NAME_GARAGE => 'ZQXV ECHO'], 'tiers' => []]);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));

		$frozen = $this->getOperationIds($cFinancialYear[2097], self::LABEL_CHARGE, 'Achat A-2');

		$this->assertUnnamed($cFinancialYear[2096], [], [], $lines);
		$this->assertUnnamed($cFinancialYear[2097], $frozen, [], $lines);

		foreach([
			[2096, self::LABEL_SUPPLIER, 'Achat A-1'], [2096, self::LABEL_CHARGE, 'Achat A-1'],
			[2097, self::LABEL_SUPPLIER, 'Achat A-1'], [2097, self::LABEL_CHARGE, 'Achat A-3'],
		] as [$year, $accountLabel, $description]) {
			$names = $this->getImportedNames($cFinancialYear[$year], onlyValidated: FALSE);
			$this->assertEquals('ZQXV ECHO', $names[$this->getOperationIds($cFinancialYear[$year], $accountLabel, $description)[0]][1] ?? NULL, $description.' de '.$year.' en '.$accountLabel.' reçoit le nom');
		}

		$this->assertFalse(isset($names[$frozen[0]]), 'la charge validée reste sans nom');

		$expected = [self::LABEL_SUPPLIER.'-'.\thirdParty\ThirdPartyLib::getByName('ZQXV ECHO')['id'] => -50.0];

		$this->assertEquals($expected, $this->getBalanceSheetBalances($cFinancialYear[2096]), 'la clôture porte le fournisseur');
		$this->assertEquals($expected, $this->getBalanceSheetBalances($cFinancialYear[2097]), 'l\'ouverture aussi, au même montant');

	}

	/**
	 * La facture validée et son règlement portent au fichier deux noms qui mènent à la même fiche, l'un par un alias,
	 * l'autre par ses mots dans un autre ordre : c'est le même tiers, le règlement ne reçoit pas le nom que sa facture n'a pas.
	 */
	public function testTwoNamesOfTheSameThirdPartyAreHeldTogether(): void {

		$eFinancialYear = $this->stageFinancialYears([2096 => FinancialYear::CASH])[2096];

		$this->import($eFinancialYear, [
			['1', '20960305', '20960305', self::LABEL_SUPPLIER, self::NAME_GARAGE, 'A-B', 'Achat A-B', 0.0, 40.0, NULL],
			['1', '20960305', '20960305', self::LABEL_CHARGE, '', 'A-B', 'Achat A-B', 40.0, 0.0, NULL],
			['2', '20960320', '20960320', self::LABEL_SUPPLIER, 'Coop ZQXV', 'R-B', 'Règlement R-B', 40.0, 0.0, NULL],
			['2', '20960320', '20960320', self::LABEL_BANK, '', 'R-B', 'Règlement R-B', 0.0, 40.0, NULL],
		], isOpening: FALSE);

		$this->setNumber($eFinancialYear, 'R-B', NULL);

		$eThirdParty = new \thirdParty\ThirdParty(['name' => 'ZQXV COOP 2']);
		\thirdParty\ThirdPartyLib::create($eThirdParty);

		$lines = $this->tiers(TRUE, ['alias' => [self::NAME_GARAGE => 'ZQXV COOP-2'], 'tiers' => ['Coop ZQXV']]);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape ne s\'arrête pas : '.implode(' / ', $lines));
		$this->assertUnnamed($eFinancialYear, $this->getOperationIds($eFinancialYear, self::LABEL_SUPPLIER, 'Achat A-B'), $this->getOperationIds($eFinancialYear, self::LABEL_SUPPLIER, 'Règlement R-B'), $lines);
		$this->assertEquals([], $this->getImportedNames($eFinancialYear, onlyValidated: FALSE), 'aucune des deux n\'est nommée');
		$this->assertEquals([], $this->getBalanceSheetBalances($eFinancialYear), 'le bilan ne porte rien, ni à l\'actif ni au passif');

	}

	/** De même quand la fiche est à créer : deux noms qui ne diffèrent que par leur écriture sont le même tiers. */
	public function testTwoNamesOfAThirdPartyToCreateAreHeldTogether(): void {

		$eFinancialYear = $this->stageFinancialYears([2096 => FinancialYear::CASH])[2096];

		$this->import($eFinancialYear, [
			['1', '20960305', '20960305', self::LABEL_SUPPLIER, self::NAME_GARAGE, 'A-B', 'Achat A-B', 0.0, 40.0, NULL],
			['1', '20960305', '20960305', self::LABEL_CHARGE, '', 'A-B', 'Achat A-B', 40.0, 0.0, NULL],
			['2', '20960320', '20960320', self::LABEL_SUPPLIER, 'ZQXV Coop 2.', 'R-B', 'Règlement R-B', 40.0, 0.0, NULL],
			['2', '20960320', '20960320', self::LABEL_BANK, '', 'R-B', 'Règlement R-B', 0.0, 40.0, NULL],
		], isOpening: FALSE);

		$this->setNumber($eFinancialYear, 'R-B', NULL);

		$lines = $this->tiers(TRUE, ['alias' => [self::NAME_GARAGE => 'ZQXV COOP-2'], 'tiers' => ['ZQXV Coop 2.']]);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape ne s\'arrête pas : '.implode(' / ', $lines));
		$this->assertEquals([], $this->getImportedNames($eFinancialYear, onlyValidated: FALSE), 'aucune des deux n\'est nommée');
		$this->assertFalse(\thirdParty\ThirdParty::model()->whereName('LIKE', 'ZQXV Coop%')->exists(), 'aucun tiers n\'est créé pour un nom que rien ne reçoit');

	}

	/** Un nom proche d'un tiers existant ne se tranche pas quand seule une charge validée le porte : il ne sera posé nulle part. */
	public function testANameThatNothingReceivesIsNotToDecide(): void {

		$eFinancialYear = $this->stageFinancialYears([2096 => FinancialYear::CASH])[2096];

		$this->import($eFinancialYear, [
			['1', '20960305', '20960305', self::LABEL_CHARGE, self::NAME_GARAGE, 'A-B', 'Achat A-B', 40.0, 0.0, NULL],
			['1', '20960305', '20960305', self::LABEL_BANK, '', 'A-B', 'Achat A-B', 0.0, 40.0, NULL],
		], isOpening: FALSE);

		$eThirdParty = new \thirdParty\ThirdParty(['name' => 'ZQXV ECHO TANGO']);
		\thirdParty\ThirdPartyLib::create($eThirdParty);

		$rules = ['alias' => [self::NAME_GARAGE => 'ZQXV ECHO'], 'tiers' => []];
		$lines = $this->tiers(TRUE, $rules);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape ne s\'arrête pas : '.implode(' / ', $lines));
		$this->assertUnnamed($eFinancialYear, $this->getOperationIds($eFinancialYear, self::LABEL_CHARGE, 'Achat A-B'), [], $lines);

		$this->setNumber($eFinancialYear, 'A-B', NULL);

		$lines = $this->tiers(TRUE, $rules);

		$this->assertTrue(str_starts_with(end($lines), 'REFUS 1 nom(s) proche(s)'), 'la même ligne, qui peut recevoir le nom, fait trancher : '.end($lines));

	}

	/**
	 * Deux fichiers importés dans le même exercice ont la même ligne sous deux noms : chaque écriture reçoit celui de
	 * son import, celles du second fichier étant écrites les premières.
	 */
	public function testTwinLinesOfTwoImportsKeepTheirOwnName(): void {

		$eFinancialYear = $this->stageFinancialYears([2096 => FinancialYear::CASH])[2096];
		$operations = [];

		foreach([self::NAME_COOPERATIVE, self::NAME_GARAGE] as $position => $name) {

			$eImport = $this->import($eFinancialYear, [
				['1', '20960301', '20960301', self::LABEL_SUPPLIER, $name, 'A-1', 'Achat A-1', 0.0, 50.0, NULL],
				['1', '20960301', '20960301', self::LABEL_CHARGE, '', 'A-1', 'Achat A-1', 50.0, 0.0, NULL],
			], isOpening: FALSE);

			$operations[$position] = [$this->getOperationIds($eFinancialYear, self::LABEL_SUPPLIER, 'Achat A-1')[$position], $eImport, $name];

		}

		// Les écritures de l'un et de l'autre import échangées : l'ordre de leurs ids n'est plus celui des imports
		foreach([[$operations[0][0], $operations[1][1]], [$operations[1][0], $operations[0][1]]] as [$operationId, $eImport]) {
			\journal\Operation::model()->update(new \journal\Operation(['id' => $operationId]), ['import' => $eImport]);
		}

		$lines = $this->tiers(TRUE, ['tiers' => [self::NAME_COOPERATIVE, self::NAME_GARAGE]]);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));

		$names = $this->getImportedNames($eFinancialYear);

		$this->assertEquals([$operations[1][2], $operations[0][2]], [$names[$operations[0][0]][1], $names[$operations[1][0]][1]], 'chaque écriture porte le nom que son fichier lui donne');

	}

	/** Avec comptes=1, un fichier sans numéro d'écriture sépare ses écritures par leur date : chacune garde son tiers. */
	public function testAccountNamesOfEntriesWithoutNumber(): void {

		$eFinancialYear = $this->stageFinancialYears([2096 => FinancialYear::CASH])[2096];

		$this->import($eFinancialYear, [
			['', '20961110', '20961110', self::LABEL_CHARGE, '', 'A-1', 'Achat A-1', 60.0, 0.0, NULL],
			['', '20961110', '20961110', '40100101', '', 'A-1', 'Achat A-1', 0.0, 60.0, NULL],
			['', '20961112', '20961112', self::LABEL_CHARGE, '', 'A-2', 'Achat A-2', 20.0, 0.0, NULL],
			['', '20961112', '20961112', '40100102', '', 'A-2', 'Achat A-2', 0.0, 20.0, NULL],
		], isOpening: FALSE, accountNames: ['40100101' => self::NAME_COOPERATIVE, '40100102' => self::NAME_GARAGE]);

		$lines = $this->tiers(TRUE, ['tiers' => [self::NAME_COOPERATIVE, self::NAME_GARAGE]], ['comptes' => '1']);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));
		$this->assertEquals([self::NAME_COOPERATIVE, self::NAME_COOPERATIVE, self::NAME_GARAGE, self::NAME_GARAGE], array_column($this->getImportedNames($eFinancialYear), 1), 'la charge de chaque écriture reçoit le tiers de la sienne');

	}

	/** Les à-nouveaux d'un exercice clos sans import restent sans tiers, sa clôture les fige : leurs lignes d'origine aussi. */
	public function testOpeningLinesOfAClosedYearStayWithoutThirdParty(): void {

		[$eFinancialYearPrevious, $eFinancialYear] = $this->stage(FinancialYear::ACCRUAL);

		OpeningLib::open($eFinancialYearPrevious, $eFinancialYear, []);

		$before = $this->getThirdPartyNames($eFinancialYear, TRUE);

		$this->setClosed($eFinancialYear);

		$lines = $this->tiers(TRUE);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));
		$this->assertEquals($before, $this->getThirdPartyNames($eFinancialYear, TRUE), 'aucun à-nouveau de l\'exercice clos ne change');
		$this->assertEquals($before, $this->getThirdPartyNames($eFinancialYearPrevious, FALSE), 'ni aucune ligne qu\'ils reportent');
		$this->assertEquals([
			'Exercice '.$eFinancialYearPrevious->getLabel().' : 11 écriture(s) laissée(s)',
			'Exercice '.$eFinancialYear->getLabel().' : 9 écriture(s) figée(s)',
		], array_values(array_map(fn(string $line) => preg_replace('/( : \d+ écriture\(s\) \p{L}+\(s\)).*$/u', '$1', $line), array_filter($lines, fn(string $line) => str_contains($line, ' sans tiers')))), 'le compte rendu les compte : '.implode(' / ', $lines));

	}

	/** Avec comptes=1, le nom vient du libellé du sous-compte de l'écriture : écrit tel quel, il va aussi sur une écriture validée. */
	public function testAccountNamesOfValidatedEntries(): void {
		$this->playAccountNames(FinancialYear::ACCRUAL);
	}

	/** En trésorerie, la validation ferme l'écriture de la même façon. */
	public function testAccountNamesOfValidatedCashEntries(): void {
		$this->playAccountNames(FinancialYear::CASH);
	}

	private function playAccountNames(string $accountingType): void {

		$cFinancialYear = $this->stageFinancialYears([2096 => $accountingType, 2097 => $accountingType]);

		$this->import($cFinancialYear[2096], [
			['1', '20961110', '20961110', self::LABEL_CHARGE, '', 'A-1', 'Achat A-1', 60.0, 0.0, NULL],
			['1', '20961110', '20961110', '40100101', '', 'A-1', 'Achat A-1', 0.0, 60.0, NULL],
			['2', '20961112', '20961112', self::LABEL_CHARGE, '', 'A-2', 'Achat A-2', 20.0, 0.0, NULL],
			['2', '20961112', '20961112', '40100102', '', 'A-2', 'Achat A-2', 0.0, 20.0, NULL],
		], isOpening: FALSE, accountNames: ['40100101' => self::NAME_COOPERATIVE, '40100102' => self::NAME_GARAGE]);

		$lines = $this->tiers(TRUE, [
			'alias' => [self::NAME_GARAGE => 'ZQXV ECHO'],
			'tiers' => [self::NAME_COOPERATIVE],
		], ['comptes' => '1']);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));
		$this->assertEquals([
			'A-1 du 2096-11-10 Achat A-1' => self::NAME_COOPERATIVE,
			'A-2 du 2096-11-12 Achat A-2' => NULL,
		], $this->getThirdPartyNames($cFinancialYear[2096], FALSE), 'seul le nom écrit tel quel au fichier va sur la ligne validée');
		$this->assertEquals(2, count($this->getRestoredTraces($cFinancialYear[2096])), 'la charge de la même écriture reçoit le même nom, et les deux lignes sont tracées');
		$this->assertEquals(1, count(array_filter($lines, fn(string $line) => str_starts_with($line, 'Exercice '.$cFinancialYear[2096]->getLabel().' : 2 écriture(s) figée(s)'))), 'le compte rendu nomme les deux lignes de l\'alias : '.implode(' / ', $lines));
		$this->assertFalse(\thirdParty\ThirdParty::model()->whereName('ZQXV ECHO')->exists(), 'aucun tiers n\'est créé pour un nom que rien ne reçoit');

	}

	/**
	 * Avec comptes=1, une écriture validée porte deux sous-comptes du même tiers, l'un par un alias, l'autre sous le nom que
	 * le fichier écrit : sa charge reçoit ce nom, et la ligne de l'alias reste sans tiers.
	 */
	public function testTheNameOfTheFileComesBeforeAnAliasInTheSameEntry(): void {

		$eFinancialYear = $this->stageFinancialYears([2096 => FinancialYear::ACCRUAL])[2096];

		$this->import($eFinancialYear, [
			['1', '20961110', '20961110', self::LABEL_CHARGE, '', 'A-1', 'Achat A-1', 80.0, 0.0, NULL],
			['1', '20961110', '20961110', '40100102', '', 'A-1', 'Achat A-1', 0.0, 20.0, NULL],
			['1', '20961110', '20961110', '40100101', '', 'A-1', 'Achat A-1', 0.0, 60.0, NULL],
		], isOpening: FALSE, accountNames: ['40100101' => self::NAME_COOPERATIVE, '40100102' => self::NAME_GARAGE]);

		$lines = $this->tiers(TRUE, [
			'alias' => [self::NAME_GARAGE => self::NAME_COOPERATIVE],
			'tiers' => [self::NAME_COOPERATIVE],
		], ['comptes' => '1']);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));

		$expected = [
			$this->getOperationIds($eFinancialYear, self::LABEL_CHARGE, 'Achat A-1')[0] => self::NAME_COOPERATIVE,
			$this->getOperationIds($eFinancialYear, '40100101', 'Achat A-1')[0] => self::NAME_COOPERATIVE,
		];

		$this->assertEquals($expected, array_map(fn(array $name) => $name[1], $this->getImportedNames($eFinancialYear)), 'la charge et le sous-compte du nom le reçoivent');
		$this->assertUnnamed($eFinancialYear, $this->getOperationIds($eFinancialYear, '40100102', 'Achat A-1'), [], $lines);

	}

	/** Les soldes de 401, de 404 et de 411 de l'exercice aux livres, débit moins crédit, par compte et par id de tiers, 0 sans tiers. */
	private function getBookBalances(FinancialYear $eFinancialYear): array {

		$cOperation = \journal\Operation::model()
			->select([
				'accountLabel', 'thirdParty',
				'amount' => new \Sql('SUM(IF(type = "'.\journal\Operation::DEBIT.'", amount, -amount))', 'float'),
			])
			->whereFinancialYear($eFinancialYear)
			->where(\journal\ThirdPartyBalanceLib::getClassesCondition(\account\AccountSetting::THIRD_ACCOUNT_DEBT_CLASSES))
			->group(['accountLabel', 'thirdParty'])
			->getCollection();

		return $this->getBalances($cOperation);

	}

	/** Les mêmes soldes tels que le bilan les rend (BalanceSheetLib::getSupplierCustomerBalances()), qui lit aussi les autres comptes 40 et 41 : le décor n'en porte aucun. */
	private function getBalanceSheetBalances(FinancialYear $eFinancialYear): array {

		return $this->getBalances(\overview\BalanceSheetLib::getSupplierCustomerBalances($eFinancialYear));

	}

	private function getBalances(\Collection $cOperation): array {

		$balances = [];

		foreach($cOperation as $eOperation) {

			if(round($eOperation['amount'], 2) !== 0.0) {
				$balances[$eOperation['accountLabel'].'-'.($eOperation['thirdParty']->empty() ? 0 : $eOperation['thirdParty']['id'])] = round($eOperation['amount'], 2);
			}

		}

		ksort($balances);

		return $balances;

	}

	/**
	 * L'état que laisse une reprise jouée avant que l'étape ne nomme les à-nouveaux : les lignes du
	 * FEC portent leur tiers, leurs à-nouveaux n'en portent pas. Relancée, l'étape les rattache.
	 */
	public function testRelaunchAttachesOpeningLinesLeftWithoutThirdParty(): void {

		[$eFinancialYearPrevious, $eFinancialYear] = $this->stage(FinancialYear::ACCRUAL);

		OpeningLib::open($eFinancialYearPrevious, $eFinancialYear, []);

		$this->tiers(TRUE);

		$expected = $this->getThirdPartyNames($eFinancialYear, TRUE);

		// Par le modèle : c'est l'état d'une base reprise avant ce correctif qu'on pose, que rien du produit n'écrit plus.
		\journal\Operation::model()
			->whereFinancialYear($eFinancialYear)
			->whereIsOpening(TRUE)
			->whereThirdParty('!=', $this->eThirdPartyTyped)
			->update(['thirdParty' => NULL]);

		$this->assertEquals(2, count(array_filter(array_merge(...array_map(fn($names) => (array)$names, array_values($this->getThirdPartyNames($eFinancialYear, TRUE)))))), 'seuls les deux à-nouveaux des lignes saisies gardent leur tiers');

		$lines = $this->tiers(TRUE);

		$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape écrit : '.implode(' / ', $lines));
		$this->assertEquals($expected, $this->getThirdPartyNames($eFinancialYear, TRUE), 'chaque à-nouveau retrouve le tiers de sa ligne');
		$this->assertEquals($this->getOpeningKeys($eFinancialYearPrevious, FALSE), $this->getOpeningKeys($eFinancialYear, TRUE), 'chaque ligne ouverte retrouve son à-nouveau par sa clé de report');

	}

	/** Deux lignes ouvertes que rien ne distingue, dont l'une a le nom d'un alias que sa validation refuse : la relance ne lui donne pas celui de l'autre. */
	public function testARelaunchKeepsTheTwinOfAFrozenLineWithoutThirdParty(): void {
		$this->playTwinLines(['alias' => [self::NAME_GARAGE => 'ZQXV ECHO'], 'tiers' => [self::NAME_COOPERATIVE]], 1);
	}

	/** De même quand l'une des deux a un nom exclu. */
	public function testARelaunchKeepsTheTwinOfAnExcludedLineWithoutThirdParty(): void {
		$this->playTwinLines(['exclure' => [self::NAME_GARAGE], 'tiers' => [self::NAME_COOPERATIVE]], 0);
	}

	/** @param int $held Le nombre d'à-nouveaux que le compte rendu dit retenus */
	private function playTwinLines(array $rules, int $held): void {

		$cFinancialYear = $this->stageFinancialYears([2096 => FinancialYear::ACCRUAL, 2097 => FinancialYear::ACCRUAL]);

		$this->import($cFinancialYear[2096], [
			['1', '20961110', '20961110', self::LABEL_CHARGE, '', 'A-1', 'Achat A-1', 60.0, 0.0, NULL],
			['1', '20961110', '20961110', self::LABEL_SUPPLIER, self::NAME_COOPERATIVE, 'A-1', 'Achat A-1', 0.0, 60.0, NULL],
			['2', '20961110', '20961110', self::LABEL_CHARGE, '', 'A-1', 'Achat A-1', 60.0, 0.0, NULL],
			['2', '20961110', '20961110', self::LABEL_SUPPLIER, self::NAME_GARAGE, 'A-1', 'Achat A-1', 0.0, 60.0, NULL],
		], isOpening: FALSE);

		OpeningLib::open($cFinancialYear[2096], $cFinancialYear[2097], []);

		foreach(['écrit', 'relancée, ne change rien'] as $position => $case) {

			$lines = $this->tiers(TRUE, $rules);

			$this->assertEquals('Tiers écrits.', end($lines), 'l\'étape '.$case.' : '.implode(' / ', $lines));

			$expected = [
				self::LABEL_SUPPLIER.'-0' => -60.0,
				self::LABEL_SUPPLIER.'-'.\thirdParty\ThirdPartyLib::getByName(self::NAME_COOPERATIVE)['id'] => -60.0,
			];

			$this->assertEquals($expected, $this->getBookBalances($cFinancialYear[2096]), 'une ligne nommée, l\'autre non ('.$case.')');
			$this->assertEquals($expected, $this->getBookBalances($cFinancialYear[2097]), 'leurs à-nouveaux de même ('.$case.')');

			// À la relance, le seul à-nouveau qu'une ligne pourrait encore nommer est le retenu
			$this->assertEquals($position === 0 ? 1 : 0, count(array_filter($lines, fn(string $line) => str_contains($line, ', 1 à-nouveau(x) de tiers en '.$cFinancialYear[2097]->getLabel()))), 'le compte rendu ne compte que l\'à-nouveau qui reçoit un nom : '.implode(' / ', $lines));
			$this->assertEquals($held, count(array_filter($lines, fn(string $line) => str_starts_with($line, 'Exercice '.$cFinancialYear[2097]->getLabel().' : 1 écriture(s) laissée(s) sans tiers'))), 'et nomme celui qu\'il retient : '.implode(' / ', $lines));

		}

	}

}
