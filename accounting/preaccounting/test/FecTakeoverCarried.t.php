<?php
namespace preaccounting;

/**
 * La finale que la clôture de 2026, en trésorerie, a constatée pour toute la vente sans en déduire les acomptes, et dont
 * l'ouverture de 2027, à l'engagement, reporte la créance. Le produit et la taxe de la vente sont dans 2026 : la pièce de
 * reprise solde l'avance par la créance, sans produit.
 *
 * La vente de 165,50 TTC (150,00 et 15,50 de taxe à deux taux) est livrée le 20/12/2026. Ses acomptes de 66,20 et de
 * 33,10 sont encaissés en mai : 99,30, soit 90,00 et 9,30 de taxe. Le client doit encore 66,20.
 *
 * L'exercice s'ouvre par le geste du produit, et la créance de la vente entière s'obtient en cachant à la clôture les
 * acomptes que la finale cite.
 *
 * Lancement : dev/test package=preaccounting file=FecTakeoverCarried
 */
class FecTakeoverCarriedTest extends PaperDepositFixtureTest {

	private const CASES = [
		'TVA à l\'encaissement' => [TRUE, \structure\Configuration::CASH],
		'TVA sur les débits' => [TRUE, \structure\Configuration::DEBIT],
		'sans TVA' => [FALSE, \structure\Configuration::CASH],
	];

	/** Réglée avant puis après la pièce, 20,00 réglés dès 2026 compris : la vente compte une fois sur les deux ans. */
	public function testTheReceivableSettlesTheDeposits(): void {

		foreach(self::CASES as $name => [$hasVat, $vatChargeability]) {
			foreach(['réglée puis reprise' => TRUE, 'reprise puis réglée' => FALSE] as $order => $isPaidBefore) {
				foreach(['rien réglé en 2026' => 0.0, '20,00 réglés en 2026' => 20.00] as $paid => $amountPaid) {

					$label = $name.' / '.$order.' / '.$paid;

					$this->prepare($hasVat, $vatChargeability);
					$eInvoicing = $this->playFinal($hasVat, [66.20, 33.10], paid: $amountPaid);
					$this->closeAndOpen();

					if($isPaidBefore) {
						$this->payNext($eInvoicing, round(66.20 - $amountPaid, 2));
					}

					$this->assertPiece($eInvoicing, '2027-01-01', $this->getPieceExpected($hasVat, $vatChargeability, 99.30, 9.30), $label);

					if($isPaidBefore === FALSE) {
						$this->payNext($eInvoicing, round(66.20 - $amountPaid, 2));
					}

					$this->assertSettled($hasVat ? [15.50, 150.00] : [0.0, 165.50], $label);
					$this->assertEquals([], $this->getCases($eInvoicing), $label.' : le relevé ne nomme plus la finale');

				}
			}
		}

	}

	/** Une finale que ses acomptes couvrent en entier : la créance constatée est celle que l'avance solde. */
	public function testAFinalCoveredByItsDeposits(): void {

		foreach(self::CASES as $name => [$hasVat, $vatChargeability]) {

			$this->prepare($hasVat, $vatChargeability);
			$eInvoicing = $this->playFinal($hasVat, [99.30, 66.20]);
			$this->closeAndOpen();

			$this->assertPiece($eInvoicing, '2027-01-01', $this->getPieceExpected($hasVat, $vatChargeability, 165.50, 15.50), $name);
			$this->assertSettled($hasVat ? [15.50, 150.00] : [0.0, 165.50], $name);

		}

	}

	/** Des acomptes dont la taxe s'arrondit à chaque taux : aucun compte d'attente ne garde un centime. */
	public function testDepositsRoundedAtEachRate(): void {

		foreach([[17.77, 11.11], [33.33, 0.0], [50.01, 0.07]] as $amounts) {

			$label = implode(' et ', $amounts);
			$amounts = array_values(array_filter($amounts));

			$this->prepare(TRUE, \structure\Configuration::CASH);
			$eInvoicing = $this->playFinal(TRUE, $amounts);
			$this->closeAndOpen();
			$this->write();
			$this->payNext($eInvoicing, round(165.50 - array_sum($amounts), 2));

			$this->assertSettled([15.50, 150.00], $label);

		}

	}

	/** La clôture n'a constaté que ce que le client doit encore, ou n'a rien constaté : la reprise garde son produit. */
	public function testTheTakeoverKeepsItsProduct(): void {

		foreach(self::CASES as $name => [$hasVat, $vatChargeability]) {
			foreach(['créance du reste à payer' => 'rest', 'aucune créance' => 'none'] as $kind => $accrued) {

				$label = $name.' / '.$kind;

				$this->prepare($hasVat, $vatChargeability);
				$eInvoicing = $this->playFinal($hasVat, [66.20, 33.10], accrued: $accrued);
				$this->closeAndOpen();
				$this->write();
				$this->payNext($eInvoicing, 66.20);

				$this->assertSettled($hasVat ? [15.50, 150.00] : [0.0, 165.50], $label);

			}
		}

	}

	/** Deux exercices en trésorerie, ou la porte de l'engagement fermée : la créance est extournée, la reprise garde son produit. */
	public function testAReversedReceivable(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			$this->prepare($hasVat, \structure\Configuration::CASH, \financialYear\FinancialYear::CASH);
			$eInvoicing = $this->playFinal($hasVat, [66.20, 33.10]);
			$this->closeAndOpen();

			$this->assertEquals([], $this->getRefused($eInvoicing), ($hasVat ? 'avec TVA' : 'sans TVA').' : la finale n\'est pas écartée');

			$this->write();
			$this->payNext($eInvoicing, 66.20);

			$this->assertSettled($hasVat ? [15.50, 150.00] : [0.0, 165.50], $hasVat ? 'avec TVA' : 'sans TVA');

		}

		$structureId = \financialYear\FinancialYearSetting::ACCRUAL_STRUCTURE_EXCLUDED[0] ?? NULL;

		$this->prepare(TRUE, \structure\Configuration::DEBIT);
		$eInvoicing = $this->playFinal(TRUE, [66.20, 33.10]);
		$this->closeAndOpen();

		$cFinancialYear = \financialYear\FinancialYearLib::getAll();

		// Par la taxe : une autre structure connectée ne lirait plus les règlements du décor
		$this->assertTrue(FecTakeoverCarriedLib::isVatAccrued($eInvoicing, $cFinancialYear), 'porte ouverte : la créance est reportée');

		// La copie publique du dépôt reçoit la liste vide
		if($structureId !== NULL) {

			$eStructureConnected = \structure\Structure::getConnected();
			$eStructureOutside = clone $eStructureConnected;
			$eStructureOutside['id'] = $structureId;
			$eStructureOutside->conf(\structure\Feature::class)->merge(array_diff_key($eStructureConnected->conf(\structure\Feature::class)->getArrayCopy(), ['id' => TRUE, 'structure' => TRUE]));
			\structure\Structure::setConnected($eStructureOutside);

			try {
				$this->assertFalse(FecTakeoverCarriedLib::isVatAccrued($eInvoicing, $cFinancialYear), 'porte fermée : la créance est extournée');
			} finally {
				\structure\Structure::setConnected($eStructureConnected);
			}

		}

	}

	/**
	 * 2027 est un livre des recettes, sans à-nouveaux ni extourne. Seule une micro-entreprise qui sort d'un régime réel a déjà
	 * eu la vente entière imposée : la finale est écartée. Au micro-BA, et entre deux micro-entreprises, la reprise habituelle
	 * porte les acomptes au livre. Chaque année se lit seule : aucune déclaration n'additionne les deux comptes 70.
	 */
	public function testACashReceiptsYearFollows(): void {

		$taxSystems = [
			'micro-BA après micro-BA' => [\financialYear\FinancialYear::MICRO_BA, \financialYear\FinancialYear::MICRO_BA, FALSE],
			'micro-BA après réel' => [\financialYear\FinancialYear::BA_REEL_SIMPLIFIE, \financialYear\FinancialYear::MICRO_BA, FALSE],
			'micro-entreprise après micro-entreprise' => [\financialYear\FinancialYear::MICRO_ENTREPRISE, \financialYear\FinancialYear::MICRO_ENTREPRISE, FALSE],
			'micro-entreprise après réel' => [\financialYear\FinancialYear::REEL_SIMPLIFIE_GENERAL, \financialYear\FinancialYear::MICRO_ENTREPRISE, TRUE],
		];

		foreach($taxSystems as $name => [$taxSystem, $taxSystemNext, $isTaxed]) {
			foreach([['whole', TRUE], ['whole', FALSE], ['rest', TRUE]] as [$accrued, $hasVat]) {

				$label = $name.' / '.($hasVat ? 'avec TVA' : 'sans TVA').' / '.$accrued;

				$this->prepare($hasVat, \structure\Configuration::CASH, \financialYear\FinancialYear::CASH);

				// Sans build() : le décor pose la tenue de l'exercice suivant
				\financialYear\FinancialYear::model()->whereStartDate('2027-01-01')->update(['accountingMode' => \financialYear\FinancialYear::CASH_RECEIPTS, 'taxSystem' => $taxSystemNext]);
				\financialYear\FinancialYear::model()->whereStartDate('2026-01-01')->update(['taxSystem' => $taxSystem]);
				\financialYear\FinancialYearLib::deleteCache($this->eStructure);

				$eInvoicing = $this->playFinal($hasVat, [66.20, 33.10], accrued: $accrued);
				$this->closeAndOpen(isOpened: FALSE);

				$isRefused = ($isTaxed and $accrued === 'whole');

				if($isRefused) {
					$this->assertRefused($eInvoicing, FecTakeoverCarriedLib::BOOK, $label);
				} else {
					$this->assertEquals([], $this->getRefused($eInvoicing), $label.' : la finale n\'est pas écartée');
					$this->assertEquals(1, count($this->write()), $label.' : une pièce écrite');
				}

				$this->assertEquals([], \financialYear\ClosingLib::getTakeoversToImport(\financialYear\FinancialYearLib::getByDate('2027-06-01'))->getIds(), $label.' : la clôture de 2027 ne réclame rien');

				$sold = $hasVat ? ['whole' => 150.00, 'rest' => 60.00, 'deposits' => 90.00] : ['whole' => 165.50, 'rest' => 66.20, 'deposits' => 99.30];

				$this->assertEquals(['70' => $sold[$accrued]], $this->getBalances(['70' => '70'], 2026), $label.' : 2026');
				$this->assertEquals(['70' => $isRefused ? 0.0 : $sold['deposits']], $this->getBalances(['70' => '70'], 2027), $label.' : 2027');

			}
		}

	}

	/** 2027 est clos à son tour : la pièce entre au premier jour de 2028. */
	public function testTheOpenFinancialYearIsNotTheNext(): void {

		foreach(self::CASES as $name => [$hasVat, $vatChargeability]) {

			$this->prepare($hasVat, $vatChargeability);
			$this->createFinancialYear2028();
			$eInvoicing = $this->playFinal($hasVat, [66.20, 33.10]);
			$this->closeAndOpen();
			$this->payNext($eInvoicing, 66.20);
			$this->closeAndOpen('2027-12-31', '2028-01-05');

			$this->assertPiece($eInvoicing, '2028-01-01', $this->getPieceExpected($hasVat, $vatChargeability, 99.30, 9.30), $name);
			$this->assertSettled($hasVat ? [15.50, 150.00] : [0.0, 165.50], $name);

		}

	}

	/** Janvier est figé, par sa déclaration de TVA puis par une écriture validée : la pièce entre au premier jour suivant. */
	public function testAFrozenMonth(): void {

		foreach(['déclaration' => '2027-02-01', 'écriture validée' => '2027-01-11', 'exercice entier' => NULL] as $frozen => $date) {

			$this->prepare(TRUE, \structure\Configuration::CASH);
			$eInvoicing = $this->playFinal(TRUE, [66.20, 33.10]);
			$this->closeAndOpen();
			$this->payNext($eInvoicing, 66.20);

			if($frozen === 'écriture validée') {
				\journal\Operation::model()->whereDate('2027-01-10')->whereIsOpening(FALSE)->update(['number' => 1000]);
			} else {
				$this->declare('2027-01-01', ($date === NULL) ? '2027-12-31' : '2027-01-31');
			}

			if($date === NULL) {
				$this->assertRefused($eInvoicing, FecTakeoverCarriedLib::FROZEN, $frozen);
			} else {
				$this->assertPiece($eInvoicing, $date, $this->getPieceExpected(TRUE, \structure\Configuration::CASH, 99.30, 9.30), $frozen);
				$this->assertSettled([15.50, 150.00], $frozen);
			}

		}

	}

	/** Les cases de la déclaration de janvier 2027 et le contrôle de TVA ne bougent pas. */
	public function testTheDeclarationDoesNotChange(): void {

		foreach([\structure\Configuration::CASH, \structure\Configuration::DEBIT] as $vatChargeability) {

			$this->prepare(TRUE, $vatChargeability);
			$eInvoicing = $this->playFinal(TRUE, [66.20, 33.10]);
			$this->closeAndOpen();
			$this->payNext($eInvoicing, 66.20);

			$before = $this->getDeclaration();

			$eFinancialYear = \financialYear\FinancialYearLib::getByDate('2027-01-01');
			$search = \vat\VatLib::getSearchForPeriod('2027-01-01', '2027-01-31');
			$eDeclaration = $this->declare('2027-01-01', '2027-01-31', \vat\Declaration::DRAFT, \vat\VatLib::getCollectedData($this->getStructureAccounting(), $eFinancialYear, $search));

			$this->assertEquals(1, count($this->write()), $vatChargeability.' : une pièce écrite');

			$this->assertEquals($before, $this->getDeclaration(), $vatChargeability.' : les cases de janvier');
			$this->assertEquals([], \vat\VatLib::getAccountingChanges($this->getStructureAccounting(), $search, $eDeclaration), $vatChargeability.' : aucun écart avec la photo de la déclaration, celui que lit RejeuLib::checkVat()');

		}

	}

	/** Ce que la pièce ne peut pas déduire du journal : rien n'est écrit, la finale est nommée avec sa raison. */
	public function testARefusedFinalIsNamed(): void {

		$getAccrued = fn() => \journal\Operation::model()->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_ACCRUAL)->whereId('>', $this->operationLast);

		foreach([
			'ouverture pas faite' => [FecTakeoverCarriedLib::NOT_OPENED, NULL, NULL],
			'créance ni entière ni du reste' => [FecTakeoverCarriedLib::AMOUNT, fn() => \financialYear\Accrual::model()->whereFinancialYear('!=', NULL)->update(['amountExcludingVat' => 130.00]), NULL],
			'créance retirée du journal' => [FecTakeoverCarriedLib::RECEIVABLE, fn() => $getAccrued()->whereAccountLabel('LIKE', '411%')->update(['document' => 'AUTRE']), NULL],
			'taxe constatée au 44571' => [FecTakeoverCarriedLib::VAT, fn() => $getAccrued()->whereAccountLabel('LIKE', '44588%')->update(['accountNumber' => '44571', 'accountLabel' => '44571000']), NULL],
			'taxe constatée sous deux comptes' => [FecTakeoverCarriedLib::VAT, fn() => $getAccrued()->whereAccountLabel('LIKE', '707%')->update(['accountNumber' => '44587', 'accountLabel' => '44587000']), NULL],
			'4191 soldé à la main' => [FecTakeoverCarriedLib::ADVANCE, NULL, [['4191', \journal\Operation::DEBIT, 99.30], ['658', \journal\Operation::CREDIT, 99.30]]],
			'411 soldé à la main' => [FecTakeoverCarriedLib::RECEIVABLE, NULL, [['411', \journal\Operation::CREDIT, 99.30], ['658', \journal\Operation::DEBIT, 99.30]]],
			'44587 soldé à la main' => [FecTakeoverCarriedLib::VAT, NULL, [['44587', \journal\Operation::CREDIT, 9.30], ['658', \journal\Operation::DEBIT, 9.30]]],
			'44588 soldé à la main' => [FecTakeoverCarriedLib::VAT, NULL, [['44588', \journal\Operation::DEBIT, 9.30], ['658', \journal\Operation::CREDIT, 9.30]]],
		] as $label => [$refusal, $change, $lines]) {

			$this->prepare(TRUE, \structure\Configuration::CASH);
			$eInvoicing = $this->playFinal(TRUE, [66.20, 33.10]);

			if($change !== NULL) {
				$change();
			}

			$this->closeAndOpen(isOpened: $refusal !== FecTakeoverCarriedLib::NOT_OPENED);
			$this->payNext($eInvoicing, 66.20);

			if($lines !== NULL) {
				$this->writeByHand($lines);
			}

			$this->assertRefused($eInvoicing, $refusal, $label);

		}

	}

	/** Une autre avance encore ouverte ne cache pas que celle de la finale est soldée à la main, et une écriture annulée ne compte pas. */
	public function testAnotherDepositIsOpen(): void {

		$this->prepare(TRUE, \structure\Configuration::CASH);
		$this->setClock('2026-05-10 12:00:00');
		$this->createDeposit($this->createDepositSale(TRUE), 30.00, FALSE);
		$eInvoicing = $this->playFinal(TRUE, [10.00]);
		$this->closeAndOpen();

		$settlement = [['4191', \journal\Operation::DEBIT, 10.00], ['658', \journal\Operation::CREDIT, 10.00]];
		$cancellation = [['4191', \journal\Operation::CREDIT, 10.00], ['658', \journal\Operation::DEBIT, 10.00]];

		$this->setClock('2027-01-10 12:00:00');
		$this->writeByHand($settlement);
		$this->assertRefused($eInvoicing, FecTakeoverCarriedLib::ADVANCE, 'soldée à la main');

		$this->writeByHand($cancellation);
		$this->writeByHand([['4191', \journal\Operation::CREDIT, 25.00], ['658', \journal\Operation::DEBIT, 25.00]]);
		$this->assertEquals(1, count($this->write()), 'écriture à la main annulée, puis une avance ajoutée : la pièce est écrite');

	}

	/** Une autre créance ouverte du même client ne cache pas que celle de la finale ne l'est plus du montant des acomptes. */
	public function testAnotherReceivableIsOpen(): void {

		foreach(['411 soldé à la main', 'finale payée entière'] as $case) {

			$this->prepare(TRUE, \structure\Configuration::CASH);
			$eInvoicing = $this->playFinal(TRUE, [66.20, 33.10]);
			$this->closeAndOpen();
			$this->payNext($eInvoicing, ($case === 'finale payée entière') ? 165.50 : 66.20);
			$this->writeByHand([['411', \journal\Operation::DEBIT, 500.00], ['707', \journal\Operation::CREDIT, 500.00]], $this->getThirdParty(), \journal\JournalSetting::HASH_LETTER_IMPORT_SELLING);

			if($case === '411 soldé à la main') {
				$this->writeByHand([['411', \journal\Operation::CREDIT, 99.30], ['658', \journal\Operation::DEBIT, 99.30]]);
			}

			$this->assertRefused($eInvoicing, FecTakeoverCarriedLib::RECEIVABLE, $case);

		}

	}

	/** Tant que 2026 est ouvert, la clôture refait sa constatation : la reprise y porte son produit, et la finale n'est pas écartée. */
	public function testTheFinancialYearIsStillOpen(): void {

		$this->prepare(TRUE, \structure\Configuration::CASH);
		$eInvoicing = $this->playFinal(TRUE, [66.20, 33.10]);

		$this->assertEquals([], $this->getRefused($eInvoicing), 'la finale n\'est pas écartée');
		$this->assertEquals(1, count($this->write()), 'une pièce écrite');
		$this->assertEquals(['advance' => 0.0, 'sold' => 90.00], [
			'advance' => $this->getBalances(['advance' => '4191'])['advance'] + 0.0,
			'sold' => $this->getPieceSold($eInvoicing),
		], 'la reprise habituelle');

	}

	/** Le relevé nomme la finale tant que sa pièce manque, et ne tait la taxe que si la créance l'a soldée. */
	public function testTheReportStillNamesTheOthers(): void {

		$this->prepare(TRUE, \structure\Configuration::CASH);
		$eInvoicing = $this->playFinal(TRUE, [66.20, 33.10]);
		$this->closeAndOpen();
		$this->payNext($eInvoicing, 66.20);

		$this->assertEquals([[99.30, 9.30]], $this->getCases($eInvoicing), 'sa pièce manque');

		$this->write();
		\journal\Operation::model()->whereDocument(FecTakeoverLib::getDocument($eInvoicing))->whereAccountLabel('44587000')->update(['accountNumber' => '44588', 'accountLabel' => '44588000']);

		$this->assertEquals([[0.0, 9.30]], $this->getCases($eInvoicing), 'sa taxe reste ouverte au 44587');

	}

	/** Le solde du compte ne porte plus le montant, bien qu'aucune écriture à la main ne nomme la finale ni son client. */
	public function testABalanceIsTooLow(): void {

		$this->prepare(TRUE, \structure\Configuration::CASH);
		$eInvoicing = $this->playFinal(TRUE, [66.20, 33.10]);
		$this->closeAndOpen();
		$this->payNext($eInvoicing, 66.20);
		$this->writeByHand([['4191', \journal\Operation::DEBIT, 99.30], ['658', \journal\Operation::CREDIT, 99.30]], $this->createCustomerWithThirdParty()['thirdParty']);

		$this->assertRefused($eInvoicing, FecTakeoverCarriedLib::ADVANCE, '4191 soldé sous un autre tiers');

		$this->prepare(TRUE, \structure\Configuration::CASH);
		$eInvoicing = $this->playFinal(TRUE, [66.20, 33.10]);
		$this->closeAndOpen();
		$this->payNext($eInvoicing, 66.20);
		$this->writeByHand([['411', \journal\Operation::CREDIT, 50.00], ['707', \journal\Operation::DEBIT, 50.00]], $this->getThirdParty(), \journal\JournalSetting::HASH_LETTER_IMPORT_SELLING);

		$this->assertRefused($eInvoicing, FecTakeoverCarriedLib::RECEIVABLE, 'avoir importé au 411 du client');

	}

	private function prepare(bool $hasVat, string $vatChargeability, string $typeNext = \financialYear\FinancialYear::ACCRUAL): void {

		$this->keeping = [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, $vatChargeability, $hasVat];
		$this->restart();

		// Sans build() : le décor pose la tenue de l'exercice suivant et une déclaration mensuelle
		\financialYear\FinancialYear::model()->whereStartDate('2027-01-01')->update(['accountingType' => $typeNext]);
		\financialYear\FinancialYear::model()->whereStartDate('IN', ['2026-01-01', '2027-01-01'])->update(['vatSystem' => \financialYear\FinancialYear::REEL_NORMAL, 'vatFrequency' => \financialYear\FinancialYear::MONTHLY]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/**
	 * La vente, ses acomptes papier encaissés en mai et sa finale électronique du 20 décembre, importés, puis la créance de
	 * la clôture : `whole` pour la vente entière, `rest` pour ce que le client doit encore, `none` pour aucune.
	 */
	private function playFinal(bool $hasVat, array $amounts, float $paid = 0.0, string $accrued = 'whole'): \invoicing\Invoicing {

		$this->setClock('2026-05-10 12:00:00');

		$eSale = $this->createSaleWithItems([[105.50, $hasVat ? 5.5 : 0.0], [60.00, $hasVat ? 20.0 : 0.0]], ['hasVat' => $hasVat], withPayment: FALSE);
		\selling\Sale::model()->update($eSale, ['deliveredAt' => '2026-12-20']);

		foreach($amounts as $amount) {
			$this->createDeposit($eSale, $amount, FALSE);
		}

		$this->import('2026-05-01');

		$this->setClock('2026-12-20 12:00:00');
		$eInvoicing = $this->createElectronicFinal($eSale);
		$deposits = \selling\Invoice::model()->select(['deposits'])->whereId($eInvoicing['invoice'])->get()['deposits'];

		// Sans build() : la facture de vente cache ses acomptes à la clôture et à l'import de décembre
		\selling\Invoice::model()->whereId($eInvoicing['invoice'])->update(['deposits' => []]);

		if($paid > 0.0) {
			$this->payFinal($eInvoicing, $paid);
		}

		$this->import('2026-12-01');

		if($accrued !== 'whole') {
			\selling\Invoice::model()->whereId($eInvoicing['invoice'])->update(['deposits' => $deposits]);
		}

		if($accrued !== 'none') {
			$this->writeAccrual($eInvoicing);
		}

		\selling\Invoice::model()->whereId($eInvoicing['invoice'])->update(['deposits' => $deposits]);

		return $eInvoicing;

	}

	private function writeAccrual(\invoicing\Invoicing $eInvoicing): void {

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$eFinancialYear = \financialYear\FinancialYearLib::getByDate('2026-12-20');
		$eStructure = $this->getStructureAccounting();
		$eStructure['eFinancialYear'] = $eFinancialYear;
		$cAccount = \account\AccountLib::deferred($eStructure, $eFinancialYear);

		// Une clôture faite avant que la reprise soit réclamée constatait aussi une finale dont elle manque
		$candidates = array_values(array_filter(
			\financialYear\ClosingAccrualLib::getCandidatesWithExcluded($eStructure, $eFinancialYear, $cAccount, cDocumentTakeover: new \Collection())['candidates'],
			fn(array $candidate) => $candidate['document'] === $eInvoicing['number']
		));

		foreach(array_keys($candidates) as $key) {
			$candidates[$key]['isChecked'] = TRUE;
		}

		\financialYear\ClosingAccrualLib::writeEntry(
			$eFinancialYear,
			\financialYear\ReconciliationLib::getEntryHolder($eFinancialYear, \financialYear\ReconciliationLib::CHECK_ACCRUAL, \financialYear\ReconciliationLib::CHECK_ACCRUAL),
			$candidates,
			\financialYear\ClosingAccrualLib::getEntryLines($candidates, $cAccount, $eFinancialYear),
			'Constatation'
		);

	}

	/** Un exercice clos et numéroté, et le suivant ouvert de ses à-nouveaux par le geste du produit. */
	private function closeAndOpen(string $endDate = '2026-12-31', string $closeDate = '2027-01-05', bool $isOpened = TRUE): void {

		$this->setClock($closeDate.' 12:00:00');
		$this->setAdminOnline();

		$eFinancialYear = \financialYear\FinancialYearLib::getByDate($endDate);

		\journal\OperationLib::setNumbers($eFinancialYear);

		// Sans build() ni la clôture entière : le cas ne regarde que l'ouverture qui suit un exercice clos
		\financialYear\FinancialYear::model()->whereId($eFinancialYear['id'])->update(['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => $closeDate]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		if($isOpened) {
			\financialYear\FinancialYearLib::openFinancialYear(\financialYear\FinancialYearLib::getNextFinancialYear($eFinancialYear), [(string)\journal\JournalCodeLib::askReversable()['id']]);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);
		}

	}

	private function createFinancialYear2028(): void {

		$eFinancialYear = \financialYear\FinancialYear::model()
			->select(\financialYear\FinancialYear::getSelection())
			->whereStartDate('2027-01-01')
			->get();

		$eFinancialYearNew = clone $eFinancialYear;
		unset($eFinancialYearNew['id']);
		$eFinancialYearNew['startDate'] = '2028-01-01';
		$eFinancialYearNew['endDate'] = '2028-12-31';

		\financialYear\FinancialYearLib::create($eFinancialYearNew);

	}

	private function payNext(\invoicing\Invoicing $eInvoicing, float $amount): void {

		$this->setClock('2027-01-10 12:00:00');
		$this->payFinal($eInvoicing, $amount);
		$this->import('2027-01-01');

	}

	private function declare(string $from, string $to, string $status = \vat\Declaration::DECLARED, ?array $collectedData = NULL): \vat\Declaration {

		// Sans build() : seules la période et l'état de la déclaration se lisent
		$eDeclaration = new \vat\Declaration([
			'financialYear' => \financialYear\FinancialYearLib::getByDate($from),
			'from' => $from,
			'to' => $to,
			'limit' => $to,
			'status' => $status,
			'cerfa' => \vat\Declaration::CA3,
			'collectedData' => $collectedData,
		]);

		\vat\Declaration::model()->insert($eDeclaration);

		return $eDeclaration;

	}

	/** Une écriture passée à la main au journal, sans tiers sauf celui donné, ou par la voie que dit la lettre de son empreinte. */
	private function writeByHand(array $lines, \thirdParty\ThirdParty $eThirdParty = new \thirdParty\ThirdParty(), string $hashLetter = \journal\JournalSetting::HASH_LETTER_WRITE): void {

		$hash = \journal\OperationLib::generateHash($hashLetter);

		foreach($lines as [$accountNumber, $type, $amount]) {

			// Sans build() : la forme de la saisie n'est pas en cause, seul ce qu'elle laisse au journal l'est
			$eOperation = new \journal\Operation([
				'financialYear' => \financialYear\FinancialYearLib::getByDate('2027-01-10'),
				'hash' => $hash,
				'accountNumber' => $accountNumber,
				'accountLabel' => \account\AccountLabelLib::pad($accountNumber),
				'date' => '2027-01-10',
				'occurredAt' => '2027-01-10',
				'description' => 'Écriture à la main',
				'document' => 'OD',
				'documentDate' => '2027-01-10',
				'thirdParty' => $eThirdParty,
				'type' => $type,
				'amount' => $amount,
			]);

			\journal\Operation::model()->insert($eOperation);

		}

	}

	private function write(): array {
		return FecTakeoverLib::writeMissing($this->getStructureAccounting(), '2000-01-01', \Clock::date());
	}

	/** @return list<array{string, string, float}> le compte, le sens et le montant de chaque ligne de la pièce, dans son ordre */
	private function getPieceExpected(bool $hasVat, string $vatChargeability, float $advance, float $vatAdvance): array {

		$lines = [
			['41910000', \journal\Operation::DEBIT, $advance],
			['41100000', \journal\Operation::CREDIT, $advance],
		];

		if($hasVat and $vatChargeability === \structure\Configuration::CASH) {
			$lines[] = ['44588000', \journal\Operation::DEBIT, $vatAdvance];
			$lines[] = ['44587000', \journal\Operation::CREDIT, $vatAdvance];
		}

		return $lines;

	}

	/** La pièce que le script écrit, sa date et la survenance, puis un second passage qui n'écrit rien. */
	private function assertPiece(\invoicing\Invoicing $eInvoicing, string $date, array $expected, string $label): void {

		$this->assertEquals([], $this->getRefused($eInvoicing), $label.' : la finale n\'est pas écartée');
		$this->assertEquals(1, count($this->write()), $label.' : une pièce écrite');

		$lines = [];

		foreach(\journal\Operation::model()
			->select(['date', 'occurredAt', 'accountLabel', 'type', 'amount'])
			->whereDocument(FecTakeoverLib::getDocument($eInvoicing))
			->sort(['id' => SORT_ASC])
			->getCollection() as $eOperation) {
			$this->assertEquals([$date, '2026-12-20'], [$eOperation['date'], $eOperation['occurredAt']], $label.' : date et survenance');
			$lines[] = [$eOperation['accountLabel'], $eOperation['type'], (float)$eOperation['amount']];
		}

		$this->assertEquals($expected, $lines, $label.' : la pièce');
		$this->assertEquals(0, count($this->write()), $label.' : un second passage n\'écrit rien');

	}

	private function assertRefused(\invoicing\Invoicing $eInvoicing, string $refusal, string $label): void {

		$count = $this->countOperations();

		$this->assertEquals([$refusal], $this->getRefused($eInvoicing), $label.' : la raison');
		$this->assertEquals(0, count($this->write()), $label.' : aucune pièce');
		$this->assertEquals($count, $this->countOperations(), $label.' : aucune écriture');

	}

	/** @return list<string> */
	private function getRefused(\invoicing\Invoicing $eInvoicing): array {

		return array_column(array_filter(
			FecTakeoverLib::getRefused('2000-01-01', \Clock::date()),
			fn(array $refused) => ($refused['document'] instanceof \invoicing\Invoicing and $refused['document']->is($eInvoicing))
		), 'refusal');

	}

	/** Hors à-nouveaux, sur tous les exercices : rien n'attend, et la vente compte une fois. */
	private function assertSettled(array $expected, string $label): void {

		$balances = array_fill_keys(['411', '4191', '44587', '44588', '44571', '70'], 0.0);

		foreach(\journal\Operation::model()
			->select(['accountLabel', 'type', 'amount'])
			->whereId('>', $this->operationLast)
			->whereIsOpening(FALSE)
			->getCollection() as $eOperation) {

			foreach(array_keys($balances) as $class) {
				if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], (string)$class)) {
					$balances[$class] = round($balances[$class] + (($eOperation['type'] === \journal\Operation::CREDIT) ? $eOperation['amount'] : -$eOperation['amount']), 2) + 0.0;
				}
			}

		}

		$this->assertEquals(['411' => 0.0, '4191' => 0.0, '44587' => 0.0, '44588' => 0.0, '44571' => $expected[0], '70' => $expected[1]], $balances, $label.' : les soldes de tous les exercices');

	}

	/** @return list<array{float, float}> le 4191 et le 44587 que le relevé trouve ouverts pour la finale */
	private function getCases(\invoicing\Invoicing $eInvoicing): array {

		$cases = [];

		foreach(FecTakeoverLib::getReport() as $line) {
			if($line['type'] === 'invoicing' and $line['id'] === $eInvoicing['id']) {
				$cases[] = [$line['advance'], $line['vat']];
			}
		}

		return $cases;

	}

	/** Le produit de la pièce de reprise. */
	private function getPieceSold(\invoicing\Invoicing $eInvoicing): float {

		return round((float)\journal\Operation::model()
			->whereDocument(FecTakeoverLib::getDocument($eInvoicing))
			->whereAccountLabel('LIKE', '70%')
			->getValue(new \Sql('SUM(amount)', 'float')), 2);

	}

	/** La déclaration de janvier 2027 par les appels de l'écran, et le contrôle de TVA du mois. */
	private function getDeclaration(): array {

		$this->setClock('2027-01-15 12:00:00');

		$eStructure = $this->getStructureAccounting();
		$allPeriods = \vat\VatLib::getAllPeriodForDeclaration($eStructure, $eStructure['eFinancialYear']);
		$parameters = \vat\VatLib::extractCurrentPeriod($allPeriods, '2027-01-01');
		$search = \vat\VatLib::getSearchForPeriod($parameters['from'], $parameters['to']);

		return [
			\vat\VatLib::getVatDataDeclaration($eStructure, $parameters['financialYear'], $search, precision: 2, eFinancialYearCerfa: \vat\VatLib::getFinancialYearForCerfa($parameters)),
			\vat\VatLib::getForCheck($eStructure, $search),
		];

	}

}
?>
