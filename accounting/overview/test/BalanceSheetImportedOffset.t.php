<?php
namespace overview;

/**
 * La part sans tiers d'un compte collectif reprise d'un FEC sans compte auxiliaire se compense-t-elle avec
 * les tiers de sens contraire, et elle seule ?
 *
 * Le cabinet tenait un seul compte pour tous, et les noms ont été ajoutés après l'import : le bilan portait
 * alors une créance et une dette du même montant que le compte ne porte pas. Rien ne se compense quand la
 * ligne a été passée sans tiers dans l'outil, quand le FEC nomme ses comptes auxiliaires (LPF art. A47 A-1),
 * ni entre deux tiers nommés (PCG art. 112-2). Les montants attendus sont posés à la main.
 *
 * Sur F5, un compte par cas. Une ligne reprise porte la lettre de hash d'un import FEC, et l'exercice un
 * import terminé dont le fichier laisse CompAuxNum à blanc ou le remplit.
 *
 * Lancement : dev/test package=overview file=BalanceSheetImportedOffset
 */
class BalanceSheetImportedOffsetTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	const IMPORTED = \journal\JournalSetting::HASH_LETTER_FEC_IMPORT;
	const WRITTEN = \journal\JournalSetting::HASH_LETTER_WRITE;
	const RETAINED = \journal\JournalSetting::HASH_LETTER_RETAINED;

	/** Un à-nouveau repris sans nom, réglé sous un nom : ni créance ni dette, à la clôture. */
	public function testOpeningSettledUnderAName(): void {

		$label = '40100101';
		[$eThirdParty] = $this->createThirdParties(1);

		$this->createImport('2026', '');
		$this->insert('2026', $label, new \thirdParty\ThirdParty(), -8190.86, self::IMPORTED, isOpening: TRUE);
		$this->insert('2026', $label, $eThirdParty, 8190.86, self::IMPORTED);

		$this->assertAmounts([], '2026', $label, 'le règlement nommé solde l\'à-nouveau sans nom');
		$this->assertOffset(8190.86, 0.0, '2026', $label);

	}

	/** L'autre sens : une dette nommée, réglée par une écriture reprise sans nom. */
	public function testNamedDebtSettledWithoutName(): void {

		$label = '40100102';
		[$eThirdParty] = $this->createThirdParties(1);

		$this->createImport('2026', '');
		$this->insert('2026', $label, $eThirdParty, -50.0, self::IMPORTED);
		$this->insert('2026', $label, new \thirdParty\ThirdParty(), 30.0, self::IMPORTED);

		$this->assertAmounts([[$eThirdParty['id'], -20.0]], '2026', $label, 'il reste 20 dus, et le seul fournisseur du compte garde son nom');
		$this->assertOffset(30.0, 0.0, '2026', $label);

	}

	/** L'encart ne propose d'indiquer un tiers que si une écriture sans tiers du compte l'accepte encore. */
	public function testThirdPartyStillAccepted(): void {

		$label = '40100121';
		$labelOther = '40100122';
		$eFinancialYear = $this->financialYearByYear('2026');
		[$eThirdParty] = $this->createThirdParties(1);

		$this->insert('2026', $label, $eThirdParty, -50.0, self::IMPORTED);
		$hashA = $this->insert('2026', $label, new \thirdParty\ThirdParty(), 20.0, self::IMPORTED);
		$hashB = $this->insert('2026', $label, new \thirdParty\ThirdParty(), 30.0, self::IMPORTED);
		$hashOther = $this->insert('2026', $labelOther, new \thirdParty\ThirdParty(), 10.0, self::IMPORTED);

		$this->assertEquals([$label => [$hashA, $hashB]], BalanceSheetLib::getHashesWithoutThirdParty($eFinancialYear, FALSE, [$label]), 'deux écritures sans tiers à compléter');

		// Sans build() : la validation numérote toute une période, le cas n'en veut que des lignes choisies
		$number = fn(float $amount, int $value) => \journal\Operation::model()
			->whereFinancialYear($eFinancialYear)
			->whereAccountLabel($label)
			->whereAmount($amount)
			->update(['number' => $value]);

		$number(20.0, 990001);
		$this->assertEquals([$label => [$hashB]], BalanceSheetLib::getHashesWithoutThirdParty($eFinancialYear, FALSE, [$label]), 'une écriture sur deux est validée, l\'autre accepte un tiers');

		$number(30.0, 990002);
		$this->assertEquals([], BalanceSheetLib::getHashesWithoutThirdParty($eFinancialYear, FALSE, [$label]), 'toutes validées : ni l\'écriture nommée, encore modifiable, ni celle d\'un autre compte ne comptent');
		$this->assertEquals([$labelOther => [$hashOther]], BalanceSheetLib::getHashesWithoutThirdParty($eFinancialYear, FALSE, [$label, $labelOther]), 'un seul des comptes accepte un tiers');
		$this->assertEquals([], BalanceSheetLib::getHashesWithoutThirdParty($eFinancialYear, FALSE, []), 'aucun compte en cause');

		\journal\Operation::model()
			->whereFinancialYear($eFinancialYear)
			->whereAccountLabel($labelOther)
			->update(['vatDeclaration' => new \vat\Declaration(['id' => 990001])]);
		$this->assertEquals([], BalanceSheetLib::getHashesWithoutThirdParty($eFinancialYear, FALSE, [$labelOther]), 'une écriture rattachée à une déclaration de TVA refuse un tiers');

		// Un à-nouveau repris d'un FEC accepte un tiers, comme au livre journal
		$labelOpening = '40100123';
		$hashOpening = $this->insert('2026', $labelOpening, new \thirdParty\ThirdParty(), 10.0, self::IMPORTED, TRUE);
		$this->assertEquals([$labelOpening => [$hashOpening]], BalanceSheetLib::getHashesWithoutThirdParty($eFinancialYear, FALSE, [$labelOpening]), 'un à-nouveau repris accepte un tiers');
		$this->assertEquals([$labelOpening => [$hashOpening]], BalanceSheetLib::getHashesWithoutThirdParty($eFinancialYear, TRUE, [$labelOpening]), 'de même au bilan d\'ouverture');

		// L'à-nouveau validé, seul un mouvement de l'année accepte encore un tiers
		$hashMovement = $this->insert('2026', $labelOpening, new \thirdParty\ThirdParty(), 25.0, self::IMPORTED);
		\journal\Operation::model()
			->whereFinancialYear($eFinancialYear)
			->whereAccountLabel($labelOpening)
			->whereIsOpening(TRUE)
			->update(['number' => 990003]);
		$this->assertEquals([$labelOpening => [$hashMovement]], BalanceSheetLib::getHashesWithoutThirdParty($eFinancialYear, FALSE, [$labelOpening]), 'le mouvement compte au bilan de clôture');
		$this->assertEquals([], BalanceSheetLib::getHashesWithoutThirdParty($eFinancialYear, TRUE, [$labelOpening]), 'il ne compte pas au bilan d\'ouverture');

		$eFinancialYear['status'] = \financialYear\FinancialYear::CLOSE;
		$this->assertEquals([], BalanceSheetLib::getHashesWithoutThirdParty($eFinancialYear, FALSE, [$labelOpening]), 'un exercice clos ne change plus');

	}

	/**
	 * Validées, les écritures sans tiers restent à retrouver : l'encart y mène, sauf à celles d'un FEC sur un compte où
	 * leur part est déjà retirée du bilan, et à une écriture qui laisse le compte inchangé.
	 */
	public function testLockedEntriesAreFound(): void {

		$label = '40100126';
		$labelOther = '40100127';
		$eFinancialYear = $this->financialYearByYear('2026');

		$hashImported = $this->insert('2026', $label, new \thirdParty\ThirdParty(), 20.0, self::IMPORTED);
		$hashWritten = $this->insert('2026', $label, new \thirdParty\ThirdParty(), 30.0, self::WRITTEN);
		$hashOther = $this->insert('2026', $labelOther, new \thirdParty\ThirdParty(), 15.0, self::WRITTEN);
		$hashOpening = $this->insert('2026', $labelOther, new \thirdParty\ThirdParty(), 5.0, self::WRITTEN, TRUE);

		// La seconde ligne annule la première dans la même écriture
		$hashUnchanged = $this->insert('2026', $label, new \thirdParty\ThirdParty(), 40.0, self::WRITTEN);
		$hashSecond = $this->insert('2026', $label, new \thirdParty\ThirdParty(), -40.0, self::WRITTEN);
		\journal\Operation::model()->whereHash($hashSecond)->update(['hash' => $hashUnchanged]);

		$offset = fn(float $offset) => ['offset' => $offset, 'opposed' => 10.0];
		$sorted = function(array $hashes): array {
			return array_map(function(array $hashesAccount): array {
				sort($hashesAccount);
				return $hashesAccount;
			}, $hashes);
		};

		$this->assertEquals([$label => [$hashWritten]], BalanceSheetLib::getHashesLocked($eFinancialYear, FALSE, [$label => $offset(20.0)]), 'compte compensé : la part du FEC n\'est pas à annuler');
		$this->assertEquals($sorted([$label => [$hashImported, $hashWritten]]), $sorted(BalanceSheetLib::getHashesLocked($eFinancialYear, FALSE, [$label => $offset(0.0)])), 'rien de compensé : celle du FEC compte');
		$this->assertEquals($sorted([$labelOther => [$hashOther, $hashOpening]]), $sorted(BalanceSheetLib::getHashesLocked($eFinancialYear, FALSE, [$labelOther => $offset(0.0)])), 'à la clôture, mouvement et à-nouveau');
		$this->assertEquals([$labelOther => [$hashOpening]], BalanceSheetLib::getHashesLocked($eFinancialYear, TRUE, [$labelOther => $offset(0.0)]), 'à l\'ouverture, l\'à-nouveau seul');
		$this->assertEquals([], BalanceSheetLib::getHashesLocked($eFinancialYear, FALSE, []), 'aucun compte en cause');

		$eFinancialYear['status'] = \financialYear\FinancialYear::CLOSE;
		$this->assertEquals([], BalanceSheetLib::getHashesLocked($eFinancialYear, FALSE, [$labelOther => $offset(0.0)]), 'un exercice clos ne reçoit plus d\'écriture');

	}

	/**
	 * L'exercice précédent nomme le tiers à qui 60 restent dus, l'à-nouveau repris ne nomme personne, et le règlement
	 * de l'année non plus : seul le règlement est proposé, et le nommer solde le compte. Un à-nouveau que l'exercice
	 * précédent n'explique qu'en partie est proposé aussi.
	 */
	public function testOpeningNamedByPreviousYear(): void {

		$label = '40100124';
		$labelPartial = '40100125';
		$eFinancialYear = $this->financialYearByYear('2026');
		[$eThirdParty] = $this->createThirdParties(1);

		$this->insert('2025', $label, $eThirdParty, -60.0, self::IMPORTED);
		$this->insert('2026', $label, new \thirdParty\ThirdParty(), -60.0, self::IMPORTED, TRUE);
		$hash = $this->insert('2026', $label, new \thirdParty\ThirdParty(), 60.0, self::WRITTEN);

		$this->assertOffset(0.0, 60.0, '2026', $label);
		$this->assertEquals([$label => [$hash]], BalanceSheetLib::getHashesWithoutThirdParty($eFinancialYear, FALSE, [$label]), 'seul le règlement manque d\'un tiers');

		\journal\Operation::model()
			->whereFinancialYear($eFinancialYear)
			->whereHash($hash)
			->update(['thirdParty' => $eThirdParty]);
		$this->assertOffset(0.0, 0.0, '2026', $label);

		$this->insert('2025', $labelPartial, $eThirdParty, -60.0, self::IMPORTED);
		$hashOpening = $this->insert('2026', $labelPartial, new \thirdParty\ThirdParty(), -75.0, self::IMPORTED, TRUE);
		$hash = $this->insert('2026', $labelPartial, new \thirdParty\ThirdParty(), 60.0, self::WRITTEN);
		$this->assertEquals([$labelPartial => [$hashOpening, $hash]], BalanceSheetLib::getHashesWithoutThirdParty($eFinancialYear, FALSE, [$labelPartial]), 'il reste 15 sans tiers à l\'à-nouveau');

	}

	/**
	 * Une écriture validée se corrige par une nouvelle, dont une ligne annule la part sans tiers et reste sans tiers
	 */
	public function testCorrectingEntry(): void {

		$label = '40100126';
		$labelCharge = '60610126';
		$eFinancialYear = $this->financialYearByYear('2026');
		[$eThirdParty] = $this->createThirdParties(1);

		$this->insert('2026', $label, $eThirdParty, -80.0, self::WRITTEN);
		$hash = $this->insert('2026', $label, new \thirdParty\ThirdParty(), 80.0, self::WRITTEN);

		// Sans build() : la validation numérote toute une période, le cas n'en veut qu'une ligne choisie
		\journal\Operation::model()
			->whereFinancialYear($eFinancialYear)
			->whereHash($hash)
			->update(['number' => 990011]);

		$this->assertOffset(0.0, 80.0, '2026', $label);
		$this->assertEquals([], BalanceSheetLib::getHashesWithoutThirdParty($eFinancialYear, FALSE, [$label]), 'l\'écriture validée refuse un tiers');

		$hashCorrection = $this->insert('2026', $label, new \thirdParty\ThirdParty(), -50.0, self::WRITTEN);
		$this->join($hashCorrection, $this->insert('2026', $label, $eThirdParty, 50.0, self::WRITTEN));

		$this->assertOffset(0.0, 30.0, '2026', $label);
		$this->assertEquals([], BalanceSheetLib::getHashesWithoutThirdParty($eFinancialYear, FALSE, [$label]), 'la ligne sans tiers de la correction doit le rester');

		// Un achat payé comptant solde lui aussi le 401, mais il porte une charge : son règlement attend un tiers
		$hashPurchase = $this->insert('2026', $label, new \thirdParty\ThirdParty(), 40.0, self::WRITTEN);
		$this->join($hashPurchase, $this->insert('2026', $label, $eThirdParty, -40.0, self::WRITTEN));
		$this->join($hashPurchase, $this->insert('2026', $labelCharge, new \thirdParty\ThirdParty(), 40.0, self::WRITTEN));

		$this->assertEquals([$label => [$hashPurchase]], BalanceSheetLib::getHashesWithoutThirdParty($eFinancialYear, FALSE, [$label]), 'le règlement sans tiers d\'un achat est proposé');

		$hashOther = $this->insert('2026', $label, new \thirdParty\ThirdParty(), -30.0, self::WRITTEN);
		$this->join($hashOther, $this->insert('2026', $label, $eThirdParty, 30.0, self::WRITTEN));
		\journal\Operation::model()
			->whereFinancialYear($eFinancialYear)
			->whereHash($hashPurchase)
			->update(['thirdParty' => $eThirdParty]);

		$this->assertOffset(0.0, 0.0, '2026', $label);

	}

	/** 100 sans nom, deux tiers à -60 et -80 : 40 restent au passif, sans dire duquel. */
	public function testRemainderBetweenThirdParties(): void {

		$label = '40100103';
		[$eThirdPartyA, $eThirdPartyB] = $this->createThirdParties(2);

		$this->createImport('2026', '');
		$this->insert('2026', $label, new \thirdParty\ThirdParty(), 100.0, self::IMPORTED);
		$this->insert('2026', $label, $eThirdPartyA, -60.0, self::IMPORTED);
		$this->insert('2026', $label, $eThirdPartyB, -80.0, self::IMPORTED);

		$this->assertAmounts([['', -40.0]], '2026', $label, '40 restent dus, sans tiers');
		$this->assertOffset(100.0, 0.0, '2026', $label);

	}

	/** Deux tiers nommés de sens contraire, repris eux aussi : chacun reste de son côté. */
	public function testNamedNeverOffset(): void {

		$label = '40100104';
		[$eThirdPartyA, $eThirdPartyB] = $this->createThirdParties(2);

		$this->createImport('2026', '');
		$this->insert('2026', $label, $eThirdPartyA, 45.89, self::IMPORTED);
		$this->insert('2026', $label, $eThirdPartyB, -45.89, self::IMPORTED);

		$this->assertAmounts([[$eThirdPartyA['id'], 45.89], [$eThirdPartyB['id'], -45.89]], '2026', $label, 'la créance et la dette restent');
		$this->assertOffset(0.0, 0.0, '2026', $label);

	}

	/** Un FEC qui nomme ses comptes auxiliaires, puis une ligne sans nom passée dans l'outil : rien ne bouge, et le montant est rendu. */
	public function testFecWithThirdPartyCodes(): void {

		$label = '40100105';
		[$eThirdParty] = $this->createThirdParties(1);

		$this->createImport('2026', 'FDUPONT');
		$this->insert('2026', $label, $eThirdParty, -70.0, self::IMPORTED);
		$this->insert('2026', $label, new \thirdParty\ThirdParty(), 20.0, self::IMPORTED);
		$this->insert('2026', $label, new \thirdParty\ThirdParty(), 10.0, self::WRITTEN);

		$this->assertAmounts([['', 30.0], [$eThirdParty['id'], -70.0]], '2026', $label, 'les tiers sont ceux du cabinet');
		$this->assertOffset(0.0, 30.0, '2026', $label);

	}

	/** Un second FEC du même exercice qui nomme ses comptes auxiliaires suffit à tout laisser. */
	public function testOneOfTwoFecWithThirdPartyCodes(): void {

		$label = '40100106';
		[$eThirdParty] = $this->createThirdParties(1);

		$this->createImport('2026', '');
		$this->createImport('2026', 'FDUPONT');
		$this->insert('2026', $label, $eThirdParty, -70.0, self::IMPORTED);
		$this->insert('2026', $label, new \thirdParty\ThirdParty(), 20.0, self::IMPORTED);

		$this->assertOffset(0.0, 20.0, '2026', $label);

	}

	/** Une ligne passée sans tiers dans l'outil ne se compense pas, même dans un exercice repris d'un FEC sans compte auxiliaire. */
	public function testWrittenWithoutThirdParty(): void {

		$label = '41100107';
		[$eThirdParty] = $this->createThirdParties(1);

		$this->createImport('2026', '');
		$this->insert('2026', $label, new \thirdParty\ThirdParty(), 90.0, self::WRITTEN);
		$this->insert('2026', $label, $eThirdParty, -90.0, self::WRITTEN);

		$this->assertAmounts([['', 90.0], [$eThirdParty['id'], -90.0]], '2026', $label, 'la vente et l\'encaissement restent des deux côtés');
		$this->assertOffset(0.0, 90.0, '2026', $label);

	}

	/** Les deux origines sur un compte : seule la part reprise se compense. */
	public function testBothOrigins(): void {

		$label = '40100108';
		[$eThirdParty] = $this->createThirdParties(1);

		$this->createImport('2026', '');
		$this->insert('2026', $label, new \thirdParty\ThirdParty(), 60.0, self::IMPORTED);
		$this->insert('2026', $label, new \thirdParty\ThirdParty(), 25.0, self::WRITTEN);
		$this->insert('2026', $label, $eThirdParty, -200.0, self::IMPORTED);

		$this->assertAmounts([['', 25.0], [$eThirdParty['id'], -140.0]], '2026', $label, '60 compensés sur 85');
		$this->assertOffset(60.0, 25.0, '2026', $label);

	}

	/** Une part reprise que l'outil a déjà soldée sans tiers ne se compense pas une seconde fois. */
	public function testImportedAlreadySettled(): void {

		$label = '40100109';
		[$eThirdParty] = $this->createThirdParties(1);

		$this->createImport('2026', '');
		$this->insert('2026', $label, new \thirdParty\ThirdParty(), -100.0, self::IMPORTED);
		$this->insert('2026', $label, new \thirdParty\ThirdParty(), 100.0, self::WRITTEN);
		$this->insert('2026', $label, $eThirdParty, 40.0, self::WRITTEN);

		$this->assertAmounts([[$eThirdParty['id'], 40.0]], '2026', $label, 'le fournisseur payé d\'avance reste à l\'actif');
		$this->assertOffset(0.0, 0.0, '2026', $label);

	}

	/** Une ligne reprise dont l'exercice n'a plus d'import terminé : son origine n'est pas établie. */
	public function testWithoutImport(): void {

		$label = '40100110';
		[$eThirdParty] = $this->createThirdParties(1);

		$this->insert('2026', $label, new \thirdParty\ThirdParty(), 20.0, self::IMPORTED);
		$this->insert('2026', $label, $eThirdParty, -20.0, self::IMPORTED);

		$this->assertOffset(0.0, 20.0, '2026', $label);

	}

	/**
	 * L'à-nouveau que l'outil passe garde l'origine de ce qu'il reconduit : en trésorerie une ligne pour le
	 * compte, à l'engagement une ligne par écriture ouverte. L'ouverture de 2027 est la clôture de 2026, et
	 * un règlement nommé en 2027 solde ce qui reste de la part reprise.
	 */
	public function testCarriedForward(): void {

		$this->createImport('2026', '');

		foreach(['40100111' => FALSE, '40100112' => TRUE] as $label => $isDetailed) {

			$label = (string)$label;
			[$eThirdPartyA, $eThirdPartyB] = $this->createThirdParties(2);

			$this->insert('2026', $label, new \thirdParty\ThirdParty(), -100.0, self::IMPORTED);
			$this->insert('2026', $label, $eThirdPartyA, 30.0, self::IMPORTED);

			if($isDetailed) {
				$this->insert('2027', $label, new \thirdParty\ThirdParty(), -100.0, self::RETAINED, isOpening: TRUE);
				$this->insert('2027', $label, $eThirdPartyA, 30.0, self::RETAINED, isOpening: TRUE);
			} else {
				$this->insert('2027', $label, new \thirdParty\ThirdParty(), -70.0, self::RETAINED, isOpening: TRUE);
			}

			$this->assertAmounts([['', -70.0]], '2026', $label, 'la clôture de 2026');
			$this->assertAmounts([['', -70.0]], '2027', $label, 'l\'ouverture rend la clôture');
			$this->assertEquals(['offset' => 30.0, 'opposed' => 0.0], $this->getOffset('2027', $label, isOpening: TRUE), 'le bilan d\'ouverture compense le même montant ('.$label.')');

			$this->insert('2027', $label, $eThirdPartyB, 70.0, self::WRITTEN);

			$this->assertAmounts([], '2027', $label, 'le règlement de 2027 solde le reste');
			$this->assertOffset(100.0, 0.0, '2027', $label);

		}

	}

	/** La part reprise qu'un règlement sans tiers a soldée ne revient pas l'année suivante compenser une écriture passée dans l'outil. */
	public function testImportedSettledBeforeNextYear(): void {

		$this->createImport('2026', '');

		// L'à-nouveau de 2027, en une ligne par compte en trésorerie, puis à son tiers à l'engagement
		foreach(['40100115' => FALSE, '40100116' => TRUE] as $label => $isDetailed) {

			$label = (string)$label;
			[$eThirdPartyA, $eThirdPartyB] = $this->createThirdParties(2);

			$this->insert('2026', $label, new \thirdParty\ThirdParty(), -100.0, self::IMPORTED);
			$this->insert('2026', $label, new \thirdParty\ThirdParty(), 100.0, self::WRITTEN);
			$this->insert('2026', $label, $eThirdPartyA, -30.0, self::WRITTEN);

			$this->insert('2027', $label, $isDetailed ? $eThirdPartyA : new \thirdParty\ThirdParty(), -30.0, self::RETAINED, isOpening: TRUE);
			$this->insert('2027', $label, new \thirdParty\ThirdParty(), -100.0, self::WRITTEN);
			$this->insert('2027', $label, $eThirdPartyB, 100.0, self::WRITTEN);

			$this->assertOffset(0.0, 100.0, '2027', $label);

		}

	}

	/** De 100 repris, un règlement sans tiers en a soldé 60 : 40 seulement se compensent l'année suivante. */
	public function testImportedPartlySettledBeforeNextYear(): void {

		$label = '40100117';
		[$eThirdParty] = $this->createThirdParties(1);

		$this->createImport('2026', '');
		$this->insert('2026', $label, new \thirdParty\ThirdParty(), -100.0, self::IMPORTED);
		$this->insert('2026', $label, new \thirdParty\ThirdParty(), 60.0, self::WRITTEN);
		$this->insert('2026', $label, $eThirdParty, -5.0, self::WRITTEN);
		$this->insert('2027', $label, new \thirdParty\ThirdParty(), -45.0, self::RETAINED, isOpening: TRUE);
		$this->insert('2027', $label, new \thirdParty\ThirdParty(), -20.0, self::WRITTEN);
		$this->insert('2027', $label, $eThirdParty, 95.0, self::WRITTEN);

		$this->assertOffset(40.0, 20.0, '2027', $label);

	}

	/** Un fichier dont les colonnes ne se lisent pas ne dit pas que le cabinet tenait un seul compte. */
	public function testUnreadableFec(): void {

		$label = '40100118';
		[$eThirdParty] = $this->createThirdParties(1);

		$this->createImport('2026', '', 'CompAuxNum');
		$this->insert('2026', $label, $eThirdParty, -70.0, self::IMPORTED);
		$this->insert('2026', $label, new \thirdParty\ThirdParty(), 20.0, self::IMPORTED);

		$this->assertOffset(0.0, 20.0, '2026', $label);

	}

	/**
	 * La revue de clôture nomme les fournisseurs débiteurs que la compensation ne solde pas, pour leur montant
	 * entier, et le montant compensé à côté. Le bilan, lui, n'en rend que le reste. Un compte entièrement
	 * compensé n'y figure pas, et le reste sans tiers d'un compte à l'envers y figure avec sa part compensée. Un
	 * fournisseur débiteur que la compensation ne touche pas y figure sans elle.
	 */
	public function testClosingReviewKeepsThirdParties(): void {

		$label = '40100119';
		$labelSettled = '40100120';
		$labelWithout = '40100121';
		$labelUnrelated = '40100122';
		[$eThirdPartyA, $eThirdPartyB, $eThirdPartyC, $eThirdPartyD, $eThirdPartyE] = $this->createThirdParties(5);

		$this->createImport('2026', '');
		$this->insert('2026', $label, new \thirdParty\ThirdParty(), -100.0, self::IMPORTED);
		$this->insert('2026', $label, $eThirdPartyA, 60.0, self::WRITTEN);
		$this->insert('2026', $label, $eThirdPartyB, 80.0, self::WRITTEN);
		$this->insert('2026', $labelSettled, new \thirdParty\ThirdParty(), -50.0, self::IMPORTED);
		$this->insert('2026', $labelSettled, $eThirdPartyC, 50.0, self::WRITTEN);
		$this->insert('2026', $labelWithout, new \thirdParty\ThirdParty(), 100.0, self::IMPORTED);
		$this->insert('2026', $labelWithout, $eThirdPartyD, -70.0, self::WRITTEN);
		$this->insert('2026', $labelUnrelated, new \thirdParty\ThirdParty(), 90.0, self::IMPORTED);
		$this->insert('2026', $labelUnrelated, $eThirdPartyD, -95.0, self::WRITTEN);
		$this->insert('2026', $labelUnrelated, $eThirdPartyE, 99.0, self::WRITTEN);

		$this->assertAmounts([['', 40.0]], '2026', $label, 'le bilan rend le reste sans tiers');

		$data = \financialYear\ClosingLib::getChecksData($this->eStructure, $this->financialYearByYear('2026'));
		$amounts = [];

		foreach($data['abnormalBalances'] as $balance) {
			if(in_array($balance['accountLabel'], [$label, $labelSettled, $labelWithout, $labelUnrelated])) {
				$amounts[] = [$balance['accountLabel'], $balance['eThirdParty']['id'] ?? '', $balance['total'], $balance['offset']];
			}
		}

		usort($amounts, fn(array $a, array $b) => $a[2] <=> $b[2]);

		$this->assertEquals([
			[$labelWithout, '', 30.0, 70.0],
			[$label, $eThirdPartyA['id'], 60.0, -100.0],
			[$label, $eThirdPartyB['id'], 80.0, -100.0],
			[$labelUnrelated, $eThirdPartyE['id'], 99.0, 0.0],
		], $amounts, 'la revue garde les deux fournisseurs, et dit ce qui est compensé et dans quel sens');

		// Chaque part sans tiers mène aux écritures qui la forment
		$balances = array_column($data['abnormalBalances'], NULL, 'accountLabel');

		$this->assertEquals(
			[$label => [-100.0], $labelWithout => [100.0], $labelUnrelated => []],
			array_map(fn(array $balance) => $this->getAmounts($balance['hashesOffset'], $balance['accountLabel']), array_replace([$label => NULL, $labelWithout => NULL, $labelUnrelated => NULL], array_intersect_key($balances, [$label => TRUE, $labelWithout => TRUE, $labelUnrelated => TRUE]))),
			'les écritures importées de la part retirée du bilan'
		);
		$this->assertEquals([NULL, NULL, NULL], [$balances[$label]['withoutThirdParty'], $balances[$labelWithout]['withoutThirdParty'], $balances[$labelUnrelated]['withoutThirdParty']], 'aucune part sans tiers du sens contraire ne reste');

		// Une écriture sans tiers saisie depuis ne se compense pas : elle est dite à part, pour ce qui reste
		$this->insert('2026', $label, new \thirdParty\ThirdParty(), -25.0, self::WRITTEN);

		$balances = array_column(\financialYear\ClosingLib::getChecksData($this->eStructure, $this->financialYearByYear('2026'))['abnormalBalances'], NULL, 'accountLabel');

		$this->assertEquals([-25.0, [-25.0]], [$balances[$label]['withoutThirdParty']['total'], $this->getAmounts($balances[$label]['withoutThirdParty']['hashes'], $label)], 'l\'écriture saisie sans tiers');
		$this->assertEquals([-100.0, [-100.0]], [$balances[$label]['offset'], $this->getAmounts($balances[$label]['hashesOffset'], $label)], 'la part retirée du bilan ne la compte pas');

	}

	/** Le solde de chaque groupe d'écritures sur le compte, débit moins crédit. */
	private function getAmounts(array $hashes, string $accountLabel): array {

		if($hashes === []) {
			return [];
		}

		return \journal\Operation::model()
			->select(['amount' => new \Sql('SUM(IF(type = "'.\journal\Operation::DEBIT.'", amount, -amount))', 'float')])
			->whereHash('IN', $hashes)
			->whereAccountLabel($accountLabel)
			->group('hash')
			->getCollection()
			->getColumn('amount');

	}

	/** L'actif et le passif du bilan baissent du montant compensé, et la liasse suit le bilan. */
	public function testBalanceSheetAndTaxReturn(): void {

		$label = '40100113';
		$eFinancialYear = $this->financialYearByYear('2026');
		[$eThirdParty] = $this->createThirdParties(1);

		$this->insert('2026', $label, new \thirdParty\ThirdParty(), -500.0, self::IMPORTED);
		$this->insert('2026', $label, $eThirdParty, 500.0, self::IMPORTED);

		[$dataBefore, ] = BalanceSheetLib::getData($eFinancialYear, new \financialYear\FinancialYear(), isDetailed: TRUE);

		$this->assertEquals(500.0, round($dataBefore['currentAssets'][$label]['currentNet'], 2), 'sans fichier qui l\'établit, 500 à l\'actif');
		$this->assertEquals(500.0, round($dataBefore['debts'][$label]['currentNet'], 2), 'et 500 aux dettes');
		$this->assertEquals([500.0, -500.0], $this->getTaxReturnAmounts($eFinancialYear, $label), 'la liasse aussi');

		$this->createImport('2026', '');

		[$data, ] = BalanceSheetLib::getData($eFinancialYear, new \financialYear\FinancialYear(), isDetailed: TRUE);

		$this->assertFalse(isset($data['currentAssets'][$label]), 'compensé, le compte quitte l\'actif');
		$this->assertFalse(isset($data['debts'][$label]), 'et les dettes');
		$this->assertEquals([], $this->getTaxReturnAmounts($eFinancialYear, $label), 'la liasse suit le bilan');

	}

	/** La règle ne lit que l'origine des écritures : même montant sous les quatre régimes, à l'engagement comme en trésorerie. */
	public function testEachRegime(): void {

		$label = '40100114';
		$eFinancialYear = $this->financialYearByYear('2026');
		[$eThirdParty] = $this->createThirdParties(1);

		$this->createImport('2026', '');
		$this->insert('2026', $label, new \thirdParty\ThirdParty(), -80.0, self::IMPORTED);
		$this->insert('2026', $label, $eThirdParty, 80.0, self::IMPORTED);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eFinancialYear, $label) {

			foreach([\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL] as $accountingType) {

				$this->setRegime($eFinancialYear, $accountingMode, $accountingType, $hasVat);

				$this->assertAmounts([], '2026', $label, $accountingMode.', '.$accountingType.', '.($hasVat ? 'assujettie' : 'non assujettie'));
				$this->assertOffset(80.0, 0.0, '2026', $label);

			}

		});

	}

	/**
	 * La correction retire le montant des deux côtés du bilan et n'en laisse rien à l'exercice suivant
	 */
	public function testCorrectionEachRegime(): void {

		$eFinancialYear = $this->financialYearByYear('2026');
		$amounts = ['40100127' => 60.0, '41100127' => -60.0];
		[$eThirdParty] = $this->createThirdParties(1);

		foreach($amounts as $label => $amount) {
			$this->insert('2026', (string)$label, $eThirdParty, -$amount, self::WRITTEN);
			$this->insert('2026', (string)$label, new \thirdParty\ThirdParty(), $amount, self::WRITTEN);
		}

		[$dataBefore, ] = BalanceSheetLib::getData($eFinancialYear, new \financialYear\FinancialYear(), isDetailed: TRUE);

		foreach($amounts as $label => $amount) {

			$label = (string)$label;
			$this->assertEquals([60.0, 60.0], [round($dataBefore['currentAssets'][$label]['currentNet'], 2), round($dataBefore['debts'][$label]['currentNet'], 2)], '60 des deux côtés avant la correction ('.$label.')');

			$hash = $this->insert('2026', $label, new \thirdParty\ThirdParty(), -$amount, self::WRITTEN);
			$this->join($hash, $this->insert('2026', $label, $eThirdParty, $amount, self::WRITTEN));

		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eFinancialYear, $amounts) {

			foreach([\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL] as $accountingType) {

				$this->setRegime($eFinancialYear, $accountingMode, $accountingType, $hasVat);
				[$data, ] = BalanceSheetLib::getData($eFinancialYear, new \financialYear\FinancialYear(), isDetailed: TRUE);
				$regime = $accountingMode.', '.$accountingType.', '.($hasVat ? 'assujettie' : 'non assujettie');

				foreach(array_keys($amounts) as $label) {

					$label = (string)$label;
					$this->assertAmounts([], '2026', $label, $regime);
					$this->assertOffset(0.0, 0.0, '2026', $label);
					$this->assertFalse(isset($data['currentAssets'][$label]) or isset($data['debts'][$label]), 'le compte quitte les deux côtés du bilan ('.$label.', '.$regime.')');
					$this->assertAmounts([], '2027', $label, 'rien ne passe à l\'exercice suivant, '.$regime);

				}

			}

		});

	}

	/** Les soldes non nuls du compte, [tiers ou '', montant], du plus débiteur au plus créditeur, et leur total égal à celui des livres. */
	private function assertAmounts(array $expected, string $year, string $label, string $message): void {

		$eFinancialYear = $this->financialYearByYear($year);
		$amounts = [];

		foreach(BalanceSheetLib::getSupplierCustomerBalances($eFinancialYear) as $eOperation) {

			if($eOperation['accountLabel'] === $label) {
				$amounts[] = [$eOperation['thirdParty']->empty() ? '' : $eOperation['thirdParty']['id'], round($eOperation['amount'], 2)];
			}

		}

		usort($amounts, fn(array $a, array $b) => $b[1] <=> $a[1]);

		$total = \journal\Operation::model()
			->whereFinancialYear($eFinancialYear)
			->whereAccountLabel($label)
			->getValue(new \Sql('SUM(IF(type = "'.\journal\Operation::DEBIT.'", amount, -amount))', 'float'));

		$this->assertEquals($expected, $amounts, $message.' ('.$label.', '.$year.')');
		$this->assertEquals(round((float)$total, 2), round(array_sum(array_column($amounts, 1)), 2), 'le total du compte est celui des livres ('.$label.', '.$year.')');

	}

	private function assertOffset(float $offset, float $opposed, string $year, string $label): void {

		$expected = ($offset === 0.0 and $opposed === 0.0) ? NULL : ['offset' => $offset, 'opposed' => $opposed];

		$this->assertEquals($expected, $this->getOffset($year, $label), 'le montant compensé et celui qui reste, rendus à l\'écran ('.$label.', '.$year.')');

	}

	private function getOffset(string $year, string $label, bool $isOpening = FALSE): ?array {
		return BalanceSheetLib::getThirdPartyOffsets($this->financialYearByYear($year), $isOpening)[$label] ?? NULL;
	}

	private function getTaxReturnAmounts(\financialYear\FinancialYear $eFinancialYear, string $label): array {
		return \taxReturn\TaxReturnLib::getThirdPartyBalances($eFinancialYear, \taxReturn\TaxReturnLib::getBalances($eFinancialYear))[$label] ?? [];
	}

	/** Un import terminé dont la seule ligne de 401 porte ce compte auxiliaire, et dont l'en-tête peut perdre une colonne. */
	private function createImport(string $year, string $code, ?string $columnLost = NULL): void {

		$header = \financialYear\FecLib::getHeader(FALSE);
		$line = array_replace(array_fill_keys($header, ''), ['JournalCode' => 'AC', 'CompteNum' => '40100000', 'CompAuxNum' => $code, 'CompAuxLib' => 'Fournisseur du décor', 'Debit' => '0,00', 'Credit' => '10,00']);
		// Un compte auxiliaire hors des comptes collectifs de tiers, un salarié, ne dit rien d'eux
		$lineEmployee = array_replace($line, ['CompteNum' => '42100000', 'CompAuxNum' => 'SALARIE']);

		if($columnLost !== NULL) {
			$header = array_map(fn(string $column) => ($column === $columnLost) ? 'Illisible' : $column, $header);
		}

		// Sans build() : le formulaire dépose un fichier et le traite, le bilan n'en lit que le contenu et l'état.
		$eImport = new \financialYear\Import([
			'financialYear' => $this->financialYearByYear($year),
			'filename' => 'FEC du décor',
			'status' => \financialYear\Import::DONE,
			'createdBy' => \structure\Member::model()->select('user')->whereStructure($this->eStructure)->getValue('user'),
			'content' => implode("\r\n", array_map(fn(array $values) => implode('|', $values), [$header, $line, $lineEmployee])),
		]);

		\financialYear\Import::model()->insert($eImport);

	}

	/** Le régime d'un exercice, que le produit ne change pas en cours d'exercice : c'est le décor qui le pose. */
	private function setRegime(\financialYear\FinancialYear $eFinancialYear, string $accountingMode, string $accountingType, bool $hasVat): void {

		// Sans build() : l'écran de l'exercice refuserait de changer la tenue d'un exercice qui porte des écritures
		\financialYear\FinancialYear::model()->update($eFinancialYear, [
			'accountingMode' => $accountingMode,
			'accountingType' => $accountingType,
		]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		\structure\ConfigurationHistory::model()
			->whereStructure($this->eStructure)
			->whereField('hasVat')
			->delete();
		\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', $hasVat, $eFinancialYear['startDate']);

	}

	private function createThirdParties(int $number): array {

		$thirdParties = [];

		for($i = 0; $i < $number; $i++) {

			$eThirdParty = new \thirdParty\ThirdParty([
				'name' => 'Tiers du décor '.uniqid(),
			]);

			// Sans build() : il ne vérifierait que le nom, que le test pose lui-même.
			\thirdParty\ThirdPartyLib::create($eThirdParty);

			$thirdParties[] = $eThirdParty;

		}

		return $thirdParties;

	}

	/**
	 * Les lignes d'un groupe rejoignent celui d'une autre écriture
	 */
	private function join(string $hash, string $hashJoined): void {

		// Sans build() : le décor veut une écriture de plusieurs lignes, il ne refait pas la saisie
		\journal\Operation::model()
			->whereHash($hashJoined)
			->update(['hash' => $hash]);

	}

	/**
	 * Une ligne seule, débit si le montant est positif. Insertion directe : build() ne construit ni le hash,
	 * qui dit l'origine de l'écriture, ni isOpening. Le bilan par tiers ne lit que les comptes collectifs, une
	 * contrepartie n'y changerait rien.
	 */
	private function insert(string $year, string $label, \thirdParty\ThirdParty $eThirdParty, float $amount, string $hashLetter, bool $isOpening = FALSE): string {

		$eFinancialYear = $this->financialYearByYear($year);
		$class = mb_substr($label, 0, 3);
		$date = $isOpening ? $eFinancialYear['startDate'] : $year.'-06-15';

		$eOperation = new \journal\Operation([
			'financialYear' => $eFinancialYear,
			'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD_BILAN),
			'account' => \account\AccountLib::askByClass($class),
			'accountNumber' => $class,
			'accountLabel' => $label,
			'thirdParty' => $eThirdParty,
			'date' => $date,
			'documentDate' => $date,
			'paymentDate' => NULL,
			'description' => 'Ligne du décor ('.$label.')',
			'document' => 'Décor '.$label,
			'amount' => abs($amount),
			'type' => ($amount > 0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT,
			'hash' => \journal\OperationLib::generateHash($hashLetter),
			'isOpening' => $isOpening,
		]);

		$eOperation['occurredAt'] ??= $eOperation['date'];
		\journal\Operation::model()->insert($eOperation);

		return $eOperation['hash'];

	}

}
?>
