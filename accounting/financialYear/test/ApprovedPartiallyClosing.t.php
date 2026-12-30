<?php
namespace financialYear;

/**
 * Ce que la clôture propose d'une facture électronique approuvée en partie : rien pour un achat, même une fois payé, qu'il
 * soit non parvenu, encore dû, un acompte ou payé d'avance ; une vente pour son montant
 * (`\invoicing\InvoicingLib::whereNotApprovedPartially()`).
 *
 * Lancement : dev/test package=financialYear file=ApprovedPartiallyClosing
 */
class ApprovedPartiallyClosingTest extends \invoicing\ApprovedPartiallyFixtureTest {

	/** Les achats de chaque suite de statuts : ceux que la clôture doit proposer, puis ceux qu'elle doit taire. */
	private function createPurchases(array $properties): array {

		$ids = [TRUE => [], FALSE => []];

		foreach([[self::INCLUDED, TRUE], [self::EXCLUDED + self::getDeadCases(), FALSE]] as [$cases, $isProposed]) {
			foreach($cases as $statusCodes) {
				$ids[$isProposed][] = $this->addEvents($this->createInvoicingIn(120.00, 20.0, $properties + ['paymentAmount' => 0.0]), $statusCodes)['id'];
			}
		}

		// Un refus en file laisse la facture retenue, enregistré il l'écarte
		foreach(self::REFUSALS as $status) {
			$ids[FALSE][] = $this->addRefusal($this->createInvoicingIn(120.00, 20.0, $properties + ['paymentAmount' => 0.0]), $status)['id'];
		}

		return $ids;

	}

	private function getAccrualCandidates(string $source): array {

		$eStructure = $this->getStructureAccounting();
		$eFinancialYear = $this->getFinancialYear();

		$candidates = ClosingAccrualLib::getCandidates($eStructure, $eFinancialYear, \account\AccountLib::deferred($eStructure, $eFinancialYear));

		return array_column(array_filter($candidates, fn(array $candidate) => $candidate['source'] === $source), NULL, 'id');

	}

	/** Parmi les factures du cas, celles que la clôture propose, et le montant hors taxe de la première. */
	private function assertProposed(array $ids, array $candidates, float $amountExcludingVat, string $label): void {

		$proposed = array_values(array_intersect(array_merge($ids[TRUE], $ids[FALSE]), array_keys($candidates)));

		$this->assertEquals($ids[TRUE], $proposed, $label.'seules la facture sans décision et celle approuvée en entier ensuite sont proposées');
		$this->assertEquals($amountExcludingVat, $candidates[$ids[TRUE][0]]['amountExcludingVat'] ?? NULL, $label.'pour leur montant');

	}

	/** Les pièces dues, les factures non parvenues et les acomptes, dans chaque tenue qui les constate. */
	public function testAccrualAcrossRegimes(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA').' : ';
			$charge = $hasVat ? 100.00 : 120.00;

			$supplier = ['date' => '2027-01-06', 'periodStartDate' => '2026-12-01', 'periodEndDate' => '2026-12-30'];
			$deposit = ['date' => '2026-12-05', 'profile' => \invoicing\Invoicing::DEPOSIT, 'type' => 386];
			$due = ['date' => '2026-12-05'];

			if($accountingMode === FinancialYear::CASH_RECEIPTS) {

				$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat);

				$ids = array_merge(...array_merge(...array_map(fn(array $properties) => array_values($this->createPurchases($properties)), [$supplier, $deposit, $due])));

				foreach([ClosingAccrualLib::SOURCE_INVOICING, ClosingAccrualLib::SOURCE_PURCHASE_DEPOSIT] as $source) {
					$this->assertEquals([], array_intersect($ids, array_keys($this->getAccrualCandidates($source))), $label.'rien à constater au livre des recettes, '.$source);
				}

				$this->assertEquals($hasVat, $this->eStructure->conf()['hasVat'], $label.'le régime posé');
				return;

			}

			$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat);

			$this->assertProposed($this->createPurchases($supplier), $this->getAccrualCandidates(ClosingAccrualLib::SOURCE_INVOICING), $charge, $label.'factures non parvenues, ');

			$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat, FinancialYear::CASH);

			$this->assertProposed($this->createPurchases($due), $this->getAccrualCandidates(ClosingAccrualLib::SOURCE_INVOICING), $charge, $label.'factures dues en trésorerie, ');
			$this->assertProposed($this->createPurchases($deposit), $this->getAccrualCandidates(ClosingAccrualLib::SOURCE_PURCHASE_DEPOSIT), $charge, $label.'acomptes en trésorerie, ');

			// La créance d'une vente reste entière, quoi que le client approuve
			$idsSale = [];

			foreach(self::EXCLUDED as $statusCodes) {
				$eInvoice = $this->createInvoice($this->createSaleWithItems([[120.00, $hasVat ? 20.0 : 0.0]], ['hasVat' => $hasVat], withPayment: FALSE));
				$idsSale[] = $this->addEvents($this->createInvoicingSale($eInvoice), $statusCodes)['id'];
			}

			$candidates = $this->getAccrualCandidates(ClosingAccrualLib::SOURCE_INVOICING);

			foreach($idsSale as $id) {
				$this->assertEquals([ClosingAccrualLib::FAMILY_CUSTOMER, 120.00], [$candidates[$id]['family'] ?? NULL, $candidates[$id]['amountIncludingVat'] ?? NULL], $label.'la créance de la vente pour son total');
			}

		});

	}

	/**
	 * Un achat de 120,00 € dont 60,00 € sont payés et importés avant l'approbation de 80,00 € : la clôture en trésorerie
	 * propose tout le reste dû, 60,00 €. Limite connue : seuls les 20,00 € approuvés et impayés sont une
	 * dette certaine, et la part refusée n'est pas retirée.
	 */
	public function testCashClosingAfterAPaymentImported(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setAdminOnline();

		foreach([TRUE, FALSE] as $hasVat) {

			$this->applyRegime($this->getFinancialYear(), FinancialYear::ACCOUNTING, $hasVat, FinancialYear::CASH);

			$eInvoicing = $this->createInvoicingIn(120.00, 20.0, ['date' => '2026-12-05', 'paymentAmount' => 60.00]);
			$this->createPaymentOnInvoicing($eInvoicing, 60.00, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, 60.00, 'Virement fournisseur du décor', '2026-12-05'), ['paidAt' => '2026-12-05']);

			\preaccounting\ImportLib::do($this->getStructureAccounting(), 'invoicing', '2026-12-01', $this->getRegister(), \invoicing\Invoicing::IN);

			$this->addEvents($eInvoicing, self::EXCLUDED['approuvée en partie']);

			$candidate = $this->getAccrualCandidates(ClosingAccrualLib::SOURCE_INVOICING)[$eInvoicing['id']] ?? [];

			$this->assertEquals(
				$hasVat ? [50.00, 10.00, 60.00] : [60.00, 0.0, 60.00],
				[$candidate['amountExcludingVat'] ?? NULL, $candidate['vat'] ?? NULL, $candidate['amountIncludingVat'] ?? NULL],
				($hasVat ? 'TVA' : 'sans TVA').', le reste dû de la facture entière'
			);

		}

	}

	/** Une charge constatée d'avance retire la part d'une facture entrée : sans pièce, rien à retirer. */
	public function testDeferralAcrossRegimes(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA').' : ';

			$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat);

			// 30 jours, dont 20 après la clôture
			$properties = ['date' => '2026-12-21', 'periodStartDate' => '2026-12-22', 'periodEndDate' => '2027-01-20'];

			$ids = $this->createPurchases($properties);
			$eInvoicingImported = $this->addEvents($this->createInvoicingIn(120.00, 20.0, $properties + ['accountingHash' => $this->getHash()]), self::EXCLUDED['approuvée en partie']);

			$eStructure = $this->getStructureAccounting();
			$eFinancialYear = $this->getFinancialYear();

			$candidates = array_column(array_filter(
				ClosingDeferralLib::getCandidates($eStructure, $eFinancialYear, \account\AccountLib::deferred($eStructure, $eFinancialYear)),
				fn(array $candidate) => $candidate['source'] === ClosingDeferralLib::SOURCE_INVOICING
			), NULL, 'id');

			if($accountingMode === FinancialYear::CASH_RECEIPTS) {
				$this->assertEquals([], $candidates, $label.'rien à reporter au livre des recettes');
				return;
			}

			$deferred = round(($hasVat ? 100.00 : 120.00) * 20 / 30, 2);

			$this->assertProposed($ids, $candidates, $deferred, $label.'charges constatées d\'avance, ');
			$this->assertEquals($deferred, $candidates[$eInvoicingImported['id']]['amountExcludingVat'] ?? NULL, $label.'importée entière avant d\'être approuvée en partie, sa charge est au journal et se reporte');

		});

	}

}
?>
