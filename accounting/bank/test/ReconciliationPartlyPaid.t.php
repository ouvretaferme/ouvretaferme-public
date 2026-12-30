<?php
namespace bank;

/**
 * Une vente payée en plusieurs virements, dans le panneau « Rapprocher » ouvert sur son client.
 *
 * La liste joignait les règlements de la vente et ne gardait que ceux qu'aucune opération ni écriture ne prenait : la vente
 * en sortait quand ils étaient tous rapprochés, reste dû compris, et y figurait une fois par règlement encore libre. Une
 * vente trop payée y restait aussi, que l'envoi refuse (`Sale::acceptReconciliate()`).
 *
 * Lancement : dev/test package=bank file=ReconciliationPartlyPaid
 */
class ReconciliationPartlyPaidTest extends ReconciliationFixtureTest {

	const PRICE = 120.00;

	/** Les deux premiers virements, et ce qu'ils laissent à recevoir. */
	const FIRST = 50.00;
	const SECOND = 35.00;
	const LEFT = 35.00;

	/** Combien de fois le panneau du client liste la vente face à une opération neuve du sens et du montant donnés. */
	private function countListed(\selling\Sale $eSale, string $type = Cashflow::CREDIT, float $amount = self::LEFT, bool $isCompensation = FALSE): int {

		$eReconciliation = new Reconciliation([
			'cashflow' => $this->buildCashflow($type, $amount),
			'amount' => $amount,
		]);

		$eCustomer = \selling\CustomerLib::getById($eSale['customer']['id']);

		$cElement = match($isCompensation) {
			FALSE => ReconciliationLib::getElementsForReconciliation($eCustomer, new \thirdParty\ThirdParty(), $eReconciliation),
			TRUE => ReconciliationLib::getCreditNoteCollectionForReconciliation($eCustomer, new \thirdParty\ThirdParty(), $eReconciliation),
		};

		return $cElement
			->find(fn($eElement) => ($eElement instanceof \selling\Sale and $eElement->is($eSale)))
			->count();

	}

	/** Le règlement que la structure note sur la vente, sans opération bancaire. */
	private function note(\selling\Sale $eSale, float $amount): \payment\Payment {

		\payment\PaymentTransactionLib::createForTransaction($this->getSale($eSale), new \payment\Payment([
			'method' => $this->getMethod(),
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => $amount,
			'paidAt' => \Clock::date(),
		]));

		return \payment\PaymentTransactionLib::getAll($this->getSale($eSale))
			->find(fn(\payment\Payment $ePayment) => ($ePayment['amountIncludingVat'] === $amount and $ePayment['cashflow']->empty()), limit: 1, default: new \payment\Payment());

	}

	/** L'envoi du panneau pour une part de la vente, écrit quand il passe, rendu par son `FailWatch`. */
	private function reconcile(\selling\Sale $eSale, Cashflow $eCashflow, float $amount): \FailWatch {

		$fw = new \FailWatch();

		$eReconciliation = new Reconciliation(['source' => Reconciliation::SALE]);

		$eReconciliation->build(ReconciliationLib::getPropertiesCreate(), [
			'source' => Reconciliation::SALE,
			'cashflow' => $eCashflow['id'],
			'sale' => $eSale['id'],
			'paymentMethod' => $this->getMethod()['id'],
			'amount' => $amount,
		]);

		if($fw->ok()) {
			ReconciliationLib::create($eReconciliation);
		}

		return $fw;

	}

	private function getSale(\selling\Sale $eSale): \selling\Sale {
		return \selling\SaleLib::getById($eSale['id']);
	}

	/** Une vente de 120,00 dont les deux premiers virements, 50,00 et 35,00, sont rapprochés. */
	private function createPartlyReconciled(): \selling\Sale {

		$eSale = $this->createSaleForExport(self::PRICE, \Clock::date(), withPayment: FALSE);

		foreach([self::FIRST, self::SECOND] as $amount) {
			$fw = $this->reconcile($eSale, $this->createBankCashflow(Cashflow::CREDIT, $amount, 'Virement en partie'), $amount);
			$this->assertDecorPresent($fw->ok(), 'le virement de '.$amount.' est rapproché : '.json_encode($fw->get()));
		}

		return $this->getSale($eSale);

	}

	/** Le troisième virement d'une vente dont les deux premiers sont rapprochés. */
	public function testASaleKeepsItsLeftOnceItsPaymentsAreReconciled(): void {

		$eSale = $this->createPartlyReconciled();

		$this->assertEquals(\selling\Sale::PARTIAL_PAID, $eSale['paymentStatus'], 'il reste 35,00 à recevoir');
		$this->assertEquals(1, $this->countListed($eSale), 'la vente est proposée au virement suivant');

		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, self::LEFT, 'Troisième virement');
		$fw = $this->reconcile($eSale, $eCashflow, self::LEFT);

		$this->assertTrue($fw->ok(), 'le troisième virement se rapproche : '.json_encode($fw->get()));
		$this->assertEquals([self::LEFT], $this->getPaymentAmounts($eCashflow), 'son règlement est créé');

		$eSale = $this->getSale($eSale);

		$this->assertEquals(\selling\Sale::PAID, $eSale['paymentStatus'], 'la vente est payée');
		$this->assertEquals(0, $this->countListed($eSale), 'elle n\'est plus proposée');

	}

	/** Un règlement déjà en comptabilité, comme des espèces importées, laisse le reste de la vente à rapprocher. */
	public function testASaleKeepsItsLeftOnceItsPaymentIsImported(): void {

		$eSale = $this->createSaleForExport(self::PRICE, \Clock::date(), withPayment: FALSE);
		$ePayment = $this->note($eSale, self::FIRST);

		\payment\Payment::model()->update($ePayment, ['accountingHash' => '0000000000000partiel']);

		$this->assertEquals('0000000000000partiel', \payment\PaymentLib::getById($ePayment['id'])['accountingHash'], 'le règlement est en comptabilité');
		$this->assertEquals(1, $this->countListed($eSale), 'la vente reste proposée pour ses 70,00');

	}

	/** Deux règlements notés que rien n'a encore rapprochés : la vente n'a qu'un reste. */
	public function testASaleWithSeveralPaymentsIsListedOnce(): void {

		$eSale = $this->createSaleForExport(self::PRICE, \Clock::date(), withPayment: FALSE);

		$this->assertEquals(1, $this->countListed($eSale), 'sans règlement, elle est proposée une fois');

		$this->note($eSale, self::FIRST);
		$this->note($eSale, self::SECOND);

		$this->assertEquals(2, \payment\PaymentTransactionLib::getAll($this->getSale($eSale))->count(), 'elle porte deux règlements');
		$this->assertEquals(1, $this->countListed($eSale), 'elle est encore proposée une fois');

	}

	/** Une vente trop payée ne reçoit plus d'encaissement : la liste ne propose pas ce que l'envoi refuse. */
	public function testAnOverpaidSaleIsNotListed(): void {

		$eSale = $this->createSaleForExport(self::PRICE, \Clock::date(), withPayment: FALSE);

		$this->note($eSale, self::FIRST);

		$this->assertEquals(1, $this->countListed($eSale), 'payée en partie, elle est proposée');

		$this->note($eSale, self::PRICE);

		$eSale = $this->getSale($eSale);

		$this->assertEquals(\selling\Sale::OVERPAID, $eSale['paymentStatus'], 'elle est trop payée');
		$this->assertEquals(0, $this->countListed($eSale), 'elle n\'est plus proposée');
		$this->assertFalse($eSale->acceptReconciliate(), 'l\'écriture du rapprochement l\'arrêterait');

	}

	/** Un avoir rendu en deux virements garde son reste après le premier, au débit comme déduit d'un encaissement. */
	public function testACreditNoteKeepsItsLeftOnceItsRefundIsReconciled(): void {

		$eSale = $this->createSaleForExport(-1 * self::PRICE, \Clock::date(), withPayment: FALSE);

		$this->assertEquals(1, $this->countListed($eSale, Cashflow::DEBIT), 'l\'avoir est proposé au virement sortant');

		$fw = $this->reconcile($eSale, $this->createBankCashflow(Cashflow::DEBIT, self::FIRST, 'Remboursement en partie'), self::FIRST);

		$this->assertTrue($fw->ok(), 'le premier remboursement se rapproche : '.json_encode($fw->get()));
		$this->assertEquals(-1 * self::FIRST, $this->getSale($eSale)['paymentAmount'], '50,00 sont rendus');
		$this->assertEquals(1, $this->countListed($eSale, Cashflow::DEBIT), 'le reste est proposé au virement sortant suivant');
		$this->assertEquals(1, $this->countListed($eSale, isCompensation: TRUE), 'et déduit d\'un encaissement');
		$this->assertEquals(0, $this->countListed($eSale), 'jamais comme un encaissement');

	}

}
?>
