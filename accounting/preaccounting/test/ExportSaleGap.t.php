<?php
namespace preaccounting;

/**
 * L'export d'une vente sans facture dont le règlement s'écarte de son virement, à l'engagement. Au-dessous du seuil de la
 * structure (`reconciliationDifferenceAmountMax`), la banque est au montant reçu. Au-delà, rien n'est soldé et elle reste
 * au montant noté, comme à l'import.
 *
 * Lancement : dev/test package=preaccounting file=ExportSaleGap
 */
class ExportSaleGapTest extends FecFixtureTest {

	const NOTED = 30.00;

	/** À l'engagement, juger l'écart au-delà du seuil lit l'abonnement de la vente : sans lui, l'export s'arrêtait. */
	public function testAccrualExportWritesEverySale(): void {

		if(
			$this->requireFinancialYear() === FALSE or
			$this->assertEquals(3.00, (float)\structure\Structure::getConnected()->conf(\account\Configuration::class)['reconciliationDifferenceAmountMax'], 'le seuil de la structure du décor') === FALSE
		) {
			return;
		}

		foreach([TRUE, FALSE] as $hasVat) {

			$this->applyRegime($this->getFinancialYear(), \financialYear\FinancialYear::ACCOUNTING, $hasVat);

			$vat = $hasVat ? -5.00 : 0.00;
			$label = $hasVat ? 'TVA' : 'sans TVA';

			foreach([[29.80, 29.80], [30.20, 30.20], [26.50, self::NOTED], [33.50, self::NOTED]] as [$received, $bank]) {
				$eSale = $this->createSaleWithItems([[self::NOTED, 20.0]], ['deliveredAt' => \Clock::date()], withPayment: FALSE);
				$this->assertExport($eSale, $received, $bank, $vat, $label.', reçu '.$received);
			}

			$this->assertExport($this->createPassSale(4, 1, $hasVat, [[self::NOTED, 20.0]]), 26.50, self::NOTED, $vat, $label.', abonnement, reçu 26.50');

		}

	}

	private function assertExport(\selling\Sale $eSale, float $received, float $bank, float $vat, string $label): void {

		$ePayment = $this->reconcileSale($eSale, $received);

		$search = $this->getExportSearch($eSale['customer'], \Clock::date(), \Clock::date());

		$lines = array_filter(
			FecLib::getExport($this->getStructureAccounting(), $search, NULL, 0)['operations'],
			fn(array $line) => $line[FecLib::EXTRA_FEC_COLUMN_ELEMENT_ID] === $ePayment['id'] or $line[FecLib::EXTRA_FEC_COLUMN_ELEMENT_ID] === $eSale['id']
		);

		$totals = $this->totals($lines);
		$aggregated = $this->aggregateFec($lines);

		$this->assertEquals($bank, $this->sumFromClass($aggregated, \account\AccountSetting::BANK_ACCOUNT_CLASS), $label.' : la ligne de banque');
		$this->assertEquals($vat, $this->sumFromClass($aggregated, (string)\account\AccountSetting::VAT_CLASS), $label.' : la TVA de la vente');
		$this->assertEquals($totals['debit'], $totals['credit'], $label.' : lignes équilibrées');

	}

	private function getExportSearch(\selling\Customer $eCustomer, string $from, string $to): \Search {

		return new \Search([
			'from' => substr($from, 0, 7).'-01',
			'to' => date('Y-m-t', strtotime($to)),
			'customer' => $eCustomer,
			'accountNumber' => NULL,
		]);

	}

	private function reconcileSale(\selling\Sale $eSale, float $received): \payment\Payment {

		$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), self::NOTED, $this->getMethodTransfer());

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, $received, 'Virement du décor FEC'),
			'source' => \bank\Reconciliation::SALE,
			'payment' => \payment\PaymentTransactionLib::getAll(\selling\SaleLib::getById($eSale['id']), \payment\Payment::getSelection() + ['sale' => \selling\Sale::getSelection()])
				->find(fn($e) => $e->is($ePayment), limit: 1, default: new \payment\Payment()),
			'sale' => \selling\SaleLib::getById($eSale['id']),
			'amount' => min(self::NOTED, $received),
		]));

		return $ePayment;

	}

}
?>
