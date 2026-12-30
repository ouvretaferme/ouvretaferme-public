<?php
namespace preaccounting;

/**
 * Une facture dont le total à payer est nul, tenue à l'engagement, n'arrête pas l'export de la période : une vente de
 * 12,00 € à 20 % et son retour de 12,00 € à 5,5 % échangés sur la même facture (\preaccounting\RatioTransactionLib,
 * splitByVat(), qui divisait par ce total).
 *
 * Écritures posées à la main, base hors taxe et taxe par taux (CGI, art. 266, 1, a et 278-0 bis) :
 * - 20 % : 12,00 / 1,20 = 10,00 € de vente au crédit du 707, 2,00 € de taxe au crédit ;
 * - 5,5 % : 12,00 / 1,055 = 11,37 € au débit du 707, 12,00 − 11,37 = 0,63 € de taxe au débit ;
 * - le client ne doit rien : son compte est soldé.
 *
 * La taxe suit l'exigibilité de la structure (FecLib::getSaleVatPendingAccount()) : exigible à l'encaissement
 * (CGI, art. 269, 2, c, et CGI, art. 298 bis, I, 2° ; le premier est repris au 1er janvier 2027 par CIBS, art. L214-6),
 * elle attend au 44588 ; exigible à la livraison (CGI, art. 269, 2, a ; repris au 1er janvier 2027 par
 * CIBS, art. L214-2), elle est due dès la facture, au 44571.
 */
class ExportInvoiceZeroTotalTest extends FecFixtureTest {

	/** Une structure du décor sans emprunt à la production, jamais F1, 3994 ni 7. */
	const STRUCTURE = \structure\FixtureLib::F5;

	const ACCOUNTING_TYPE = \financialYear\FinancialYear::ACCRUAL;

	// L'exigibilité que la structure connectée a mémoïsée avant le premier cas
	private ?string $vatChargeabilityDecor = NULL;

	public function setUp(): void {

		parent::setUp();

		// Après FecFixtureTest, qui pose le jour en décembre : les factures sont datées de juin, le mois exporté
		$this->setClock('2026-06-15 10:00:00');

		$this->setAdminOnline();

	}

	/** La transaction défait la base, pas la configuration que la structure connectée a mémoïsée. */
	public function tearDown(): void {

		if($this->vatChargeabilityDecor !== NULL) {
			\structure\Structure::getConnected()->conf()['vatChargeability'] = $this->vatChargeabilityDecor;
		}

		parent::tearDown();

	}

	public function testInvoiceWhoseTotalIsZeroDoesNotStopTheExport(): void {
		$this->playZeroInvoice(\structure\Configuration::CASH, '44588');
	}

	public function testInvoiceWhoseTotalIsZeroFollowsVatDueOnDelivery(): void {
		$this->playZeroInvoice(\structure\Configuration::DEBIT, '44571');
	}

	private function playZeroInvoice(string $vatChargeability, string $vatAccount): void {

		$this->vatChargeabilityDecor ??= \structure\Structure::getConnected()->conf()['vatChargeability'];

		// Sans build() : le décor pose l'assujettissement et l'exigibilité que le cas éprouve, sans passer par l'écran des réglages
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => TRUE, 'vatChargeability' => $vatChargeability]);

		\structure\ConfigurationLib::forget($this->eStructure);

		if($this->assertEquals($vatChargeability, \structure\ConfigurationLib::getVatChargeabilityByDate(\structure\Structure::getConnected(), '2026-06-15'), 'décor : l\'exigibilité du 15/06') === FALSE) {
			return;
		}

		$eInvoice = $this->createInvoice($this->createSaleWithItems([[12.00, 20.0], [-12.00, 5.5]], withPayment: FALSE));

		if($this->assertEquals(0.0, (float)$eInvoice['priceIncludingVat'], 'décor : la facture est à zéro') === FALSE) {
			return;
		}

		$eInvoiceOther = $this->createInvoice($this->createSaleWithItems([[120.00, 20.0]], withPayment: FALSE));

		try {
			$operations = $this->export();
		} catch(\Throwable $e) {
			$this->assertFail('l\'export de la période s\'ouvre, lu : '.get_class($e).' '.$e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().')');
			return;
		}

		$this->assertEquals([
			$vatAccount => [2.00, 0.63],
			'707' => [10.00, 11.37],
		], $this->getCreditDebit($operations, $eInvoice['number'], [$vatAccount, '707']), 'la vente et son retour, hors taxe et taxe par taux, exigibilité '.$vatChargeability);

		$this->assertEquals([2.00, 0.63], $this->getCreditDebit($operations, $eInvoice['number'], ['445'])['445'], 'toute la taxe de la pièce est au '.$vatAccount);

		$this->assertEquals(0.0, $this->getBalance($operations, $eInvoice['number'], '411'), 'le client est soldé');
		$this->assertEquals(0.0, $this->getBalance($operations, $eInvoice['number'], ''), 'la pièce est équilibrée');

		$this->assertEquals([100.00, 0.0], $this->getCreditDebit($operations, $eInvoiceOther['number'], ['707'])['707'], 'la facture voisine sort avec ses 100,00 € hors taxe');

	}

	/** Les opérations de l'export de juin, bornées au client du décor. */
	private function export(): array {

		$search = new \Search([
			'from' => '2026-06-01',
			'to' => '2026-06-30',
			'customer' => $this->getCustomer(),
			'accountNumber' => NULL,
		]);

		return FecLib::getExport($this->getStructureAccounting(), $search, NULL, 0)['operations'];

	}

	/** Le crédit et le débit de chaque racine de compte, sur une pièce ou sur tout l'export. */
	private function getCreditDebit(array $operations, ?string $document, array $classes): array {

		$sums = [];

		foreach($classes as $class) {

			$credit = 0.0;
			$debit = 0.0;

			foreach($operations as $line) {

				if(($document === NULL or (string)$line[FecLib::FEC_COLUMN_DOCUMENT] === $document) and str_starts_with((string)$line[FecLib::FEC_COLUMN_ACCOUNT_LABEL], $class)) {
					$credit = round($credit + (float)$line[FecLib::FEC_COLUMN_CREDIT], 2);
					$debit = round($debit + (float)$line[FecLib::FEC_COLUMN_DEBIT], 2);
				}

			}

			$sums[$class] = [$credit, $debit];

		}

		ksort($sums, SORT_STRING);

		return $sums;

	}

	/** Le débit moins le crédit des comptes d'une racine sur une pièce, la racine vide valant toute la pièce. */
	private function getBalance(array $operations, string $document, string $class): float {

		$balance = 0.0;

		foreach($operations as $line) {
			if((string)$line[FecLib::FEC_COLUMN_DOCUMENT] === $document and str_starts_with((string)$line[FecLib::FEC_COLUMN_ACCOUNT_LABEL], $class)) {
				$balance = round($balance + (float)$line[FecLib::FEC_COLUMN_DEBIT] - (float)$line[FecLib::FEC_COLUMN_CREDIT], 2);
			}
		}

		return $balance;

	}

}
?>
