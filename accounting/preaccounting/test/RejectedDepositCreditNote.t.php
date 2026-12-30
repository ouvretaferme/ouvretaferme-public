<?php
namespace preaccounting;

/**
 * Les deux règles de date sur une même vente. La facture électronique de l'acompte, rejetée sans son contenu, n'a pas de date et
 * prend celle de sa facture de vente. L'avoir sans facture, livré avant la finale, prend la date de la finale.
 */
class RejectedDepositCreditNoteTest extends PaperDepositFixtureTest {

	/**
	 * L'acompte de 30,00 est reçu en banque et sa facture rejetée le 10 mai, l'avoir de 10,55 livré le 25 mai, la finale faite le 10 juin
	 * et payée 19,56. Restent 45,38 de produit et 4,18 de taxe, moins 10,00 et 0,55.
	 */
	public function testDepositReceivedThenRejected(): void {

		$this->eachKeeping(function(string $label, bool $hasVat) {

			$this->restart();
			SaleLib::forgetAll();
			$this->setClock('2026-05-10 12:00:00');
			$eSale = $this->createDepositSale($hasVat);
			$eInvoicingDeposit = $this->send($this->createDeposit($eSale, 30.00, FALSE));
			$this->rejectDeposit($eInvoicingDeposit);
			$this->assertTrue(\invoicing\InvoicingLib::getById($eInvoicingDeposit['id'])['date'] === NULL, $label.' : la facture électronique de l\'acompte est sans date');

			$this->setClock('2026-05-25 12:00:00');
			$eSaleCreditNote = $this->createSaleCreditNote($eSale, 10.55);
			$this->setClock('2026-06-10 12:00:00');
			$eInvoicingFinal = $this->createElectronicFinal(\selling\SaleLib::getById($eSale['id']));
			$this->setClock('2026-06-15 12:00:00');
			$this->payFinal($eInvoicingFinal, 19.56);
			$this->setClock('2026-06-20 12:00:00');
			$this->refund($eSaleCreditNote, -10.55);
			$this->setClock('2026-07-05 12:00:00');
			$this->importAll('2026-05-01');
			$this->importAll('2026-06-01');

			$expected = $hasVat ? self::balances(vat: 3.63, sold: 35.38) : self::balances(sold: 39.01);
			$this->assertEquals($expected, $this->getBalances(self::CLASSES, 2026), $label.' : le produit et la taxe, rien au 4191');

			if($this->keeping[1] === \financialYear\FinancialYear::ACCRUAL) {
				$this->assertEquals(['2026-06-10'], $this->getDates($eSaleCreditNote), $label.' : l\'avoir est à la date de la finale');
			}

		});

	}

	private function getDates(\selling\Sale $eSale): array {

		$hash = \selling\Sale::model()->select('accountingHash')->whereId($eSale['id'])->get()['accountingHash'];

		return ($hash === NULL) ? [] : array_values(array_unique(\journal\Operation::model()->whereHash($hash)->getColumn('date')));

	}

	private function importAll(string $month): void {

		SaleLib::forgetAll();
		$this->importRegister($month);
		$this->import($month);
		$this->import($month, 'sale');

	}

	private function importRegister(string $month): void {

		$this->setAdminOnline();
		ImportLib::do($this->getStructureAccounting(), 'cash', $month, $this->getRegister());

	}

	private function createSaleCreditNote(\selling\Sale $eSale, float $amount): \selling\Sale {

		$eSale = \selling\SaleLib::getById($eSale['id']);
		$eSale['cItem'] = \selling\ItemLib::getBySaleForCreditNote($eSale);
		$eItem = $eSale['cItem']->find(fn(\selling\Item $e) => round((float)$e['price'], 2) !== 13.98)->first();
		$input = ['deliveredAt' => \Clock::date(), 'preparationStatus' => \selling\Sale::DELIVERED];

		foreach([
			'product' => '', 'nature' => $eItem['nature'], 'organic' => \product\Product::NO, 'qualities' => [], 'name' => $eItem['name'], 'packaging' => '',
			'locked' => \selling\Item::PRICE, 'unit' => '', 'unitPrice' => $amount, 'unitPriceDiscount' => '', 'number' => 1.0, 'price' => '', 'vatRate' => $eItem['vatRate'],
		] as $property => $value) {
			$input[$property][$eItem['id']] = $value;
		}

		$fw = new \FailWatch();
		$eSaleCreditNote = \selling\SaleLib::buildCreditNote($eSale, $input);
		\selling\SaleLib::creditNote($eSaleCreditNote);
		$this->assertTrue($fw->ok(), 'l\'avoir sans facture ('.json_encode($fw->get()).')');

		foreach(\selling\ItemLib::getBySale($eSaleCreditNote) as $eItemCredit) {
			$eItemCredit['sale'] = $eSaleCreditNote;
			$eItemCredit['accountNumber'] = self::ACCOUNT_SALE;
			\selling\ItemLib::update($eItemCredit, ['accountNumber']);
		}

		return \selling\SaleLib::getById($eSaleCreditNote['id']);

	}

	private function refund(\selling\Sale $eSale, float $amount): void {

		$ePayment = $this->createPayment($eSale, $amount, $this->getMethodTransfer());

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, $amount, 'Remboursement'),
			'source' => \bank\Reconciliation::SALE,
			'payment' => \payment\Payment::model()->select(\payment\Payment::getSelection() + ['sale' => \selling\Sale::getSelection()])->whereId($ePayment['id'])->get(),
			'sale' => \selling\SaleLib::getById($eSale['id']),
			'amount' => $amount,
		]));

	}

}
?>
