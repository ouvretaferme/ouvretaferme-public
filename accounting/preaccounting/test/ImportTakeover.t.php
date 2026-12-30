<?php
namespace preaccounting;

/**
 * Une finale qu'aucun règlement ne suit ne porte la reprise de ses acomptes par rien d'autre que sa pièce propre. L'écran
 * d'import l'annonce au mois de la finale, la liste, et son bouton l'écrit, une fois. Vente de 165,50 TTC, 150,00 HT.
 */
class ImportTakeoverTest extends TakeoverFixtureTest {

	private const string MONTH = '2026-12';

	/** Les acomptes et la finale, papier (FALSE) ou électroniques (TRUE). */
	private const array PAIRS = [
		'P>P' => [[FALSE, FALSE], FALSE],
		'E>P' => [[TRUE, TRUE], FALSE],
		'P>E' => [[FALSE, FALSE], TRUE],
		'E>E' => [[TRUE, TRUE], TRUE],
		'PE>P' => [[FALSE, TRUE], FALSE],
		'PE>E' => [[FALSE, TRUE], TRUE],
	];

	public function testTheMonthOfTheFinalImportsItsDepositsInCashAccounting(): void {

		$this->assertMonths([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, \structure\Configuration::CASH, TRUE], self::PAIRS);

	}

	public function testTheMonthOfTheFinalImportsItsDepositsWithDebitVat(): void {

		$this->assertMonths([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, \structure\Configuration::DEBIT, TRUE], array_slice(self::PAIRS, 0, 4));

	}

	public function testTheMonthOfTheFinalImportsItsDepositsWithoutVat(): void {

		$this->assertMonths([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, \structure\Configuration::CASH, FALSE], array_slice(self::PAIRS, 0, 4));

	}

	public function testTheMonthOfTheFinalImportsItsDepositsInCashReceipts(): void {

		foreach([TRUE, FALSE] as $hasVat) {
			$this->assertMonths([\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::CASH, \structure\Configuration::CASH, $hasVat], array_slice(self::PAIRS, 0, 4));
		}

	}

	/** À l'engagement, la vente déjà réglée en caisse retient la pièce de la finale : seule la reprise reste à importer. */
	public function testAFinalPaidOnItsSaleInAccrualAccounting(): void {

		foreach([\structure\Configuration::DEBIT, \structure\Configuration::CASH] as $vatChargeability) {
			foreach([FALSE, TRUE] as $isFinalElectronic) {

				$label = $vatChargeability.' / finale '.($isFinalElectronic ? 'électronique' : 'papier');

				$this->keeping = [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, $vatChargeability, TRUE];
				$this->restart();
				$this->setClock('2026-05-10 12:00:00');
				$eSale = $this->createSold(TRUE);
				$this->createDeposit($eSale, 66.20, FALSE);
				$this->import('2026-05-01');

				$this->setClock('2026-12-10 12:00:00');
				$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 99.30, $this->getMethod());
				$this->register(\cash\Cash::SELL_SALE, $ePayment);
				ImportLib::do($this->getStructureAccounting(), 'cash', '2026-12-01', \cash\RegisterLib::getById($this->getRegister()['id']), \invoicing\Invoicing::OUT);

				$this->createFinal($eSale, $isFinalElectronic);

				$this->assertImport($label, 'document', 66.20, 150.00);

			}
		}

	}

	/** Le règlement de la finale, payé et pas encore importé, portera la reprise : l'écran ne compte que lui. */
	public function testAPaymentToImportCarriesTheTakeover(): void {

		$this->keeping = [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, \structure\Configuration::CASH, TRUE];
		$this->restart();
		$eDocumentFinal = $this->play(TRUE, [TRUE, TRUE], TRUE, self::DUE);
		$this->payFinal($eDocumentFinal, 66.20);

		$source = $this->getSource();
		$this->assertEquals([1, 1], [$source['todo'], $source['ready']], 'le règlement seul à importer');

		[, $cOperation] = ImportLib::getSourceOperations($this->structure(), self::MONTH, $source);
		$this->assertEquals([\payment\Payment::class], array_values($cOperation->makeArray(fn($eOperation) => $eOperation::class)), 'le règlement seul dans la liste');

	}

	/**
	 * Deux acomptes sont envoyés sur la plateforme avant la finale. Quand elle en revient, un seul est revenu, et sa liste ne
	 * cite que lui (`\pdp\DepositReturnTest`). Le mois de la finale reprend les deux, 90,00 et non 30,00 de vente, et le
	 * retour du second n'y ajoute rien.
	 */
	public function testADepositReturnedAfterItsFinalIsTakenWithTheOther(): void {

		foreach([
			'trésorerie, TVA à l\'encaissement' => [\financialYear\FinancialYear::ACCOUNTING, \structure\Configuration::CASH, TRUE],
			'trésorerie, TVA sur les débits' => [\financialYear\FinancialYear::ACCOUNTING, \structure\Configuration::DEBIT, TRUE],
			'trésorerie, sans TVA' => [\financialYear\FinancialYear::ACCOUNTING, \structure\Configuration::CASH, FALSE],
			'livre des recettes' => [\financialYear\FinancialYear::CASH_RECEIPTS, \structure\Configuration::CASH, TRUE],
			'livre des recettes, sans TVA' => [\financialYear\FinancialYear::CASH_RECEIPTS, \structure\Configuration::CASH, FALSE],
		] as $name => [$accountingMode, $vatChargeability, $hasVat]) {

			$this->keeping = [$accountingMode, \financialYear\FinancialYear::CASH, $vatChargeability, $hasVat];
			$this->restart();

			$this->setClock('2026-05-10 12:00:00');
			$eSale = $this->createSold($hasVat);
			$eInvoiceLate = $this->createDeposit($eSale, 66.20, FALSE);
			$eInvoicingReturned = $this->createDeposit($eSale, 33.10, TRUE)['invoicing'];
			$this->import('2026-05-01');

			$eInvoicingLate = $this->send($eInvoiceLate);
			$eInvoicingFinal = $this->createFinal($eSale, TRUE);
			$this->assertTrue(in_array($eInvoicingLate['id'], $eInvoicingFinal['deposits']), $name.' : témoin, la finale part en citant les deux acomptes');

			$this->cite($eInvoicingFinal, [$eInvoicingReturned]);

			$this->assertImport($name, 'operation', 99.30, $hasVat ? 90.00 : 99.30);

			$this->returnDeposit($eInvoicingLate);
			$this->cite($eInvoicingFinal, [$eInvoicingLate, $eInvoicingReturned]);

			$operations = $this->countOperations();
			$this->assertEquals(0, $this->getSource()['todo'], $name.' : l\'acompte revenu n\'est pas à reprendre une seconde fois');
			ImportLib::do($this->structure(), 'invoice', self::MONTH.'-01', new \cash\Register());
			$this->assertEquals($operations, $this->countOperations(), $name.' : son retour n\'écrit rien');

		}

	}

	/** Un article sans compte retient la reprise : le mois la signale, l'étape des comptes donne la ligne à régler. */
	public function testAMissingAccountIsSetOnTheSameScreen(): void {

		foreach([FALSE, TRUE] as $isFinalElectronic) {

			$label = 'finale '.($isFinalElectronic ? 'électronique' : 'papier');

			$this->keeping = [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, \structure\Configuration::CASH, TRUE];
			$this->restart();
			$this->play(TRUE, [FALSE, FALSE], $isFinalElectronic, self::DUE, isAccountMissing: TRUE);

			$source = $this->getSource();
			$this->assertEquals([1, 0], [$source['todo'], $source['ready']], $label.' : à importer, pas en l\'état');

			$count = $this->countOperations();
			$this->assertTrue(ImportLib::do($this->structure(), 'invoice', self::MONTH.'-01', new \cash\Register()), $label.' : l\'import dit qu\'il laisse une opération');
			$this->assertEquals($count, $this->countOperations(), $label.' : rien d\'écrit');

			$cItemMissing = $this->getMissingAccounts();
			$this->assertEquals(1, $cItemMissing->count(), $label.' : une ligne à régler');

			$cElement = SaleAccountLib::getRows($cItemMissing, array_keys($cItemMissing->first()['cLineCouple']->getArrayCopy()));
			SaleAccountLib::updateAccounts($this->structure(), SaleAccountLib::getTargets($cElement), $this->accountNumber);

			$this->assertEquals(0, $this->getMissingAccounts()->count(), $label.' : plus rien à régler');
			$this->assertImport($label, 'operation', 99.30, 90.00);

		}

	}

	/**
	 * À l'engagement, un acompte de 66,20 part avant d'être importé, et la plateforme le rend après la finale. Que la finale soit
	 * importée avant la pièce de l'acompte ou après, et mai déclaré ou non, l'avance et sa TVA sont soldées.
	 */
	public function testADepositReturnsInAccrualAccounting(): void {

		foreach([\structure\Configuration::DEBIT, \structure\Configuration::CASH] as $vatChargeability) {
			foreach([TRUE, FALSE] as $isFinalFirst) {
				foreach([FALSE, TRUE] as $isDeclared) {

					$label = $vatChargeability.' / '.($isFinalFirst ? 'la finale' : 'l\'acompte').' en premier'.($isDeclared ? ' / mai déclaré' : '');

					$this->keeping = [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, $vatChargeability, TRUE];
					$this->restart();

					$this->setClock('2026-05-10 12:00:00');
					$eSale = $this->createSold(TRUE);
					$eInvoicingDeposit = $this->send($this->createDeposit($eSale, 66.20, FALSE));
					$this->payFinal($this->createFinal($eSale, TRUE), 99.30);

					if($isFinalFirst) {

						$this->import(self::MONTH.'-01');

						$balances = $this->getBalances(self::CLASSES);
						$this->assertEquals([-66.20, 6.20, 150.00], [$balances['advance'], $balances['vatAdvance'], $balances['sold']], $label.' : la vente entière, et la reprise attend la pièce de l\'acompte');

					}

					if($isDeclared) {
						$this->declare('2026-05-01', '2026-05-31');
					}

					$this->returnDeposit($eInvoicingDeposit);
					$this->import('2026-05-01');

					if($isFinalFirst === FALSE) {
						$this->import(self::MONTH.'-01');
					}

					$this->assertEquals(self::balances(vat: 15.50, sold: 150.00), $this->getBalances(self::CLASSES), $label.' : l\'avance et sa TVA soldées');

				}
			}
		}

	}

	private function assertMonths(array $keeping, array $pairs): void {

		foreach($pairs as $pair => [$kinds, $isFinalElectronic]) {
			foreach(['due' => self::DUE, 'soldée' => self::COVERED] as $case => $amounts) {

				$hasVat = $keeping[3];
				$this->keeping = $keeping;
				$this->restart();
				$this->play($hasVat, $kinds, $isFinalElectronic, $amounts);

				$amount = round(array_sum($amounts), 2);
				$sold = $hasVat ? (($case === 'due') ? 90.00 : 150.00) : $amount;

				$this->assertImport($pair.' / '.$case.($hasVat ? '' : ' / sans TVA'), 'operation', $amount, $sold);

			}
		}

	}

	/** Le mois de la finale, avant son import, après, puis importé une seconde fois. */
	private function assertImport(string $label, string $list, float $amount, float $sold): void {

		$source = $this->getSource();
		$importedBefore = $source['imported'];
		$month = $this->getMonth();

		$this->assertEquals([1, 1], [$source['todo'], $source['ready']], $label.' : une reprise à importer');
		$this->assertEquals('todo', $month['state'], $label.' : le mois offre son bouton');

		[$cDocument, $cOperation] = ImportLib::getSourceOperations($this->structure(), self::MONTH, $source);
		$cDocumentTakeover = ($list === 'document') ? $cDocument : $cOperation;

		$this->assertEquals([1, $source['ready']], [$cDocumentTakeover->count(), $cDocument->count() + $cOperation->count()], $label.' : la liste a ce que compte la source');
		$this->assertEquals($amount, $cDocumentTakeover->first()['takeover']['amount'], $label.' : le montant des acomptes repris');

		$html = new SaleUi()->getTable($this->structure(), $cDocumentTakeover, \invoicing\Invoicing::OUT, hasPaymentMethod: TRUE);

		$this->assertFalse(str_contains($html, new SaleUi()->emptyData()), $label.' : rien n\'est dit manquant');

		$this->assertTrue(str_contains($html, $cDocumentTakeover->first()['number']), $label.' : la finale est nommée');
		$this->assertTrue(str_contains($html, \util\TextUi::money($amount, precision: 2)), $label.' : le montant affiché est celui des acomptes');

		ImportLib::doMonth($this->structure(), $month);

		$count = $this->countOperations();
		$source = $this->getSource();

		$this->assertEquals([0, 0, $importedBefore + 1], [$source['todo'], $source['ready'], $source['imported']], $label.' : la reprise est importée');
		$this->assertEquals('done', $this->getMonth()['state'], $label.' : le mois est à jour');
		$this->assertEquals([0.0, 0.0, $sold], array_values($this->getBalances(['4191' => '4191', '44587' => '44587', '70' => '70'], 2026)), $label.' : l\'avance est soldée au produit');

		ImportLib::do($this->structure(), 'invoice', self::MONTH.'-01', new \cash\Register());
		$this->assertEquals($count, $this->countOperations(), $label.' : un second import n\'écrit rien');

	}

	private function getMissingAccounts(): \Collection {
		return ResumeLib::getMissingAccounts($this->structure(), 'invoice', self::MONTH.'-01', self::MONTH.'-31', \invoicing\Invoicing::OUT);
	}

	private function getMonth(): array {
		return ResumeLib::getImportSummary($this->structure())['months'][self::MONTH];
	}

	private function getSource(): array {
		return array_find($this->getMonth()['sources'], fn(array $source) => $source['type'] === 'invoice');
	}

}
?>
