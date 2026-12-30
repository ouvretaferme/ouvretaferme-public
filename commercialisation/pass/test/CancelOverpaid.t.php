<?php
namespace pass;

/**
 * Ce que « Résilier » annonce rendre ou laisser en trop est ce que la fiche dit une fois l'abonnement résilié. Sans
 * livraison prise ni finale, tout le réglé est rendu au geste, facturé en acompte ou non : l'abonnement pas encore facturé,
 * réglé en entier ou en partie, seul ou après un acompte facturé, ou sa vente reprise en comptabilité avant son règlement.
 * Avec la finale ou une livraison faite, il reste un trop-perçu, que « Noter le remboursement » rend ensuite. Témoin : un
 * abonnement non réglé. Réglé par la cagnotte : `WalletCancel`.
 *
 * Résilier rembourse chaque acompte facturé avant d'écrire son avoir : ce remboursement passe quand le réglé sans facture
 * dépasse ce qui reste dû, et pas quand il ferait descendre le réglé dessous (`PaymentLib::getPaidAmountAccepted()`).
 *
 * Résilier garde les échéances réglées, le remboursement étant sur l'avoir. L'échéancier n'en montre aucune à régler, même
 * une fois le règlement et son remboursement supprimés, que la base garde pourtant.
 *
 * L'offre : 30 € pour six livraisons à la demande, 5 € par livraison, réglée en une fois ou en trois fois 10 €. Une à
 * 100 €, pour des échéances inégales.
 *
 * Lancement : dev/test package=pass file=CancelOverpaid
 */
class CancelOverpaidTest extends InvoiceRefusedFixtureTest {

	/** Réglé en entier sans sa facture : les 30 € sont rendus sur l'avoir, et la vente garde son règlement. */
	public function testInvoiceRefused(): void {

		$ePass = $this->subscribeCount();
		$this->addPaymentRefused($ePass, 30.0);

		$eSale = $this->getSale($ePass);

		if($this->assertDecorPresent($eSale['paymentStatus'] === \selling\Sale::PAID and $eSale['invoice']->empty(), 'un abonnement payé, sans facture') === FALSE) {
			return;
		}

		$this->checkCancel($ePass, 0.0, 30.0);

		$this->assertEquals([[30.0], [-30.0]], [$this->getAmounts($ePass), $this->getAmountsCredited($ePass)], 'le règlement sur la vente, le remboursement sur l\'avoir');

	}

	public function testDepositRefused(): void {

		$ePass = $this->subscribeCount(['payments' => 3]);
		$this->addPaymentRefused($ePass, 10.0);

		$eSale = $this->getSale($ePass);

		if($this->assertDecorPresent($eSale['paymentStatus'] === \selling\Sale::PARTIAL_PAID and $this->countDeposits($eSale) === 0, 'une échéance réglée, sans facture d\'acompte') === FALSE) {
			return;
		}

		$this->checkCancel($ePass, 0.0, 10.0);

		$this->assertEquals([[10.0, TRUE]], $this->readPayments($ePass), 'résilié, seule l\'échéance réglée reste');
		$this->assertEquals(0.0, $this->getRecordData($ePass)->getSettledRemaining(), 'la fiche ne réclame rien');
		$this->assertEquals(NULL, PaymentLib::getNext(\selling\SaleLib::getById($ePass['sale']['id'])), 'aucun montant à proposer au règlement');

		$this->deleteRefund($ePass);

		$this->assertEquals(10.0, $this->getRecordData($ePass)['overpaid'], 'le remboursement supprimé, les 10 € sont de nouveau à rendre');

		$this->refund($ePass, 10.0);

		$this->assertEquals([[10.0], [-10.0]], [$this->getAmounts($ePass), $this->getAmountsCredited($ePass)], '« Noter le remboursement » les rend sur l\'avoir');
		$this->assertEquals(0.0, $this->getRecordData($ePass)['overpaid'], 'la fiche ne dit plus de trop-perçu');

	}

	/** Deux échéances réglées d'un coup, sans facture, puis le règlement et son remboursement supprimés : rien n'est dû. */
	public function testPaymentDeleted(): void {

		$ePass = $this->subscribeCount(['payments' => 3]);
		$this->addPaymentRefused($ePass, 20.0);

		$this->checkCancel($ePass, 0.0, 20.0);

		$this->assertEquals([[10.0, TRUE], [10.0, TRUE]], $this->readPayments($ePass), 'témoin : résilié, les deux échéances réglées restent');

		$this->deleteRefund($ePass);
		$this->deleteLastPayment($ePass);

		$this->assertEquals([10.0, 10.0], $this->readPaymentsWritten($ePass), 'témoin : la base les garde');
		$this->assertEquals([], $this->readPayments($ePass), 'aucune n\'est à régler');

	}

	/** Deux échéances réglées, la première seule facturée : son avoir d'acompte la rend, et l'avoir de la vente rend la seconde. */
	public function testDepositInvoicedThenRefused(): void {

		$ePass = $this->subscribeCount(['payments' => 3] + $this->getPaid(\Clock::date()));
		$this->addPaymentRefused($ePass, 10.0);

		$eSale = $this->getSale($ePass);

		if($this->assertDecorPresent(PaymentLib::getPaid($eSale) === 20.0 and $this->countDeposits($eSale) === 1, 'deux échéances réglées, une facture d\'acompte') === FALSE) {
			return;
		}

		$this->checkCancel($ePass, 0.0, 20.0);

		$this->assertEquals([[10.0, 10.0, -10.0], [-10.0]], [$this->getAmounts($ePass), $this->getAmountsCredited($ePass)], 'l\'acompte rendu sur la vente, le reste sur son avoir');

	}

	/** 10 € facturés et 20 € sans facture : rendre l'acompte laisse 20 € réglés, plus que les 10 € encore dus à ce moment. */
	public function testRefusedAboveTheDeposit(): void {

		$ePass = $this->subscribeCount(['payments' => 3] + $this->getPaid(\Clock::date()));
		$this->addPaymentRefused($ePass, 20.0);

		$eSale = $this->getSale($ePass);

		if($this->assertDecorPresent(PaymentLib::getPaid($eSale) === 30.0 and $this->countDeposits($eSale) === 1 and $eSale['invoice']->empty(), 'tout est réglé, 10 € facturés, sans facture finale') === FALSE) {
			return;
		}

		$this->checkCancel($ePass, 0.0, 30.0);

		$this->assertEquals([[10.0, TRUE], [10.0, TRUE]], $this->readPayments($ePass), 'résilié, les échéances valent les 20 € que la vente garde');
		$this->assertEquals([[10.0, 20.0, -10.0], [-20.0]], [$this->getAmounts($ePass), $this->getAmountsCredited($ePass)], 'l\'acompte rendu sur la vente, le reste sur son avoir');

	}

	/**
	 * Deux échéances de 33,33 € facturées, celle de 33,34 € sans facture : rendre le premier acompte laisse 66,67 € réglés
	 * pour 66,66 € encore dus. La base garde la première échéance entière et un centime de la deuxième, que la fiche lit en
	 * une seule de 33,34 €, réglée : elle ne réclame rien.
	 */
	public function testRefusedOneCentAboveTheDeposit(): void {

		$ePass = $this->subscribe(
			$this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6, 'price' => 100.0]),
			['startAt' => NULL, 'payments' => 3] + $this->getPaid(\Clock::date())
		);

		self::runDepositsWithoutPdf($this->eStructure, fn() => $this->addPayment($this->getSale($ePass), 33.33));
		$this->addPaymentRefused($ePass, 33.34);

		$eSale = $this->getSale($ePass);

		if($this->assertDecorPresent(PaymentLib::getPaid($eSale) === 100.0 and $this->countDeposits($eSale) === 2 and $eSale['invoice']->empty(), 'trois échéances réglées, deux factures d\'acompte, sans facture finale') === FALSE) {
			return;
		}

		$this->checkCancel($ePass, 0.0, 100.0);

		$this->assertEquals([33.33, 0.01], $this->readPaymentsWritten($ePass), 'témoin : la base garde un centime de la deuxième échéance');
		$this->assertEquals([[33.34, TRUE]], $this->readPayments($ePass), 'résilié, le centime se lit avec l\'échéance d\'avant');

		$ePassRecord = $this->getRecordData($ePass);
		$this->assertEquals([0.0, 0.0], [$ePassRecord['paymentLeft'], $ePassRecord->getSettledRemaining()], 'la fiche ne réclame rien');

	}

	/**
	 * Deux acomptes de 10 € facturés, dont l'un est repris au client sans avoir : il reste 10 € réglés pour 20 € dus.
	 * Rendre un acompte laisserait 0 € pour 10 € dus. La garde se lit ici sur l'abonnement encore en cours, jugé résilié :
	 * le refus levé dans `cancel()` laisserait sa transaction ouverte. En cours sans facture finale, il garde ses trois
	 * échéances, dont deux à régler.
	 */
	public function testDepositRefundBelowTheDue(): void {

		$ePass = $this->subscribeCount(['payments' => 3] + $this->getPaid(\Clock::date()));
		self::runDepositsWithoutPdf($this->eStructure, fn() => $this->addPayment($this->getSale($ePass), 10.0));

		$eSale = $this->getSale($ePass);

		if($this->assertDecorPresent(PaymentLib::getPaid($eSale) === 20.0 and $this->countDeposits($eSale) === 2, 'deux échéances réglées et facturées') === FALSE) {
			return;
		}

		$this->assertTrue(PaymentLib::getPaidAmountAccepted($eSale, Pass::CANCELED)(10.0), 'témoin : 20 € réglés pour 20 € dus, un acompte se rend');

		$this->addPayment($eSale, -10.0);
		$eSale = $this->getSale($ePass);

		$this->assertEquals([10.0, 2], [PaymentLib::getPaid($eSale), $this->countDeposits($eSale)], '10 € repris, sans avoir');
		$this->assertFalse(PaymentLib::getPaidAmountAccepted($eSale, Pass::CANCELED)(0.0), '10 € réglés pour 20 € dus, aucun acompte ne se rend');
		$this->assertEquals([[10.0, TRUE], [10.0, FALSE], [10.0, FALSE]], $this->readPayments($ePass), 'en cours, les trois échéances restent demandées');

	}

	/** Résilié avec 10 € en trop et plus rien à devoir, l'abonnement ne reçoit rien de plus, et son trop-perçu se rend en plusieurs fois. */
	public function testOtherPaymentAboveTheDue(): void {

		$ePass = $this->subscribeCount(['payments' => 3]);
		$this->addPaymentRefused($ePass, 10.0);

		$this->checkCancel($ePass, 0.0, 10.0);

		// Un encaissement de prestataire arrivé après la résiliation entre tel quel, et reste à rendre
		\payment\PaymentTransactionLib::addCollection($this->getSale($ePass), new \Collection([
			new \payment\Payment([
				'structure' => $this->eStructure,
				'method' => \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first(),
				'amountIncludingVat' => 10.0,
				'status' => \payment\Payment::PAID,
				'paidAt' => \Clock::date(),
			])
		]), collected: TRUE);

		$this->assertEquals(10.0, $this->getRecordData($ePass)['overpaid'], 'décor : 10 € en trop');

		$this->assertTrue($this->isPaymentRefused($ePass, 5.0), 'un règlement de plus est refusé');
		$this->assertEquals([10.0, 10.0], $this->getAmounts($ePass), 'rien n\'est écrit');

		$this->assertFalse($this->isPaymentRefused($ePass, -5.0), 'un remboursement de la moitié passe');
		$this->assertEquals([10.0, 10.0, -5.0], $this->getAmounts($ePass), 'il est noté');
		$this->assertEquals(5.0, $this->getRecordData($ePass)['overpaid'], 'la fiche dit les 5 € encore à rendre');

	}

	public function testAccountedSale(): void {

		$ePass = $this->subscribeCount();

		// Sans le journal : l'empreinte que pose la reprise en comptabilité, qu'un décor de vente n'a pas à jouer
		\selling\Sale::model()->update($this->getSale($ePass), ['accountingHash' => 'zztest'.uniqid()]);

		$this->addPayment($this->getSale($ePass), 30.0);

		$eSale = $this->getSale($ePass);

		if($this->assertDecorPresent($eSale['paymentStatus'] === \selling\Sale::PAID and $eSale['invoice']->empty(), 'un abonnement payé, que rien ne facture') === FALSE) {
			return;
		}

		$this->checkCancel($ePass, 0.0, 30.0);

	}

	/** Le même abonnement avec sa facture : un avoir de 30 € la corrige, et le trop-perçu est le même. */
	public function testInvoiced(): void {

		$ePass = $this->subscribeCount($this->getPaid(\Clock::date()));

		if($this->assertDecorPresent($this->getSale($ePass)['invoice']->notEmpty(), 'un abonnement payé et facturé') === FALSE) {
			return;
		}

		$this->checkCancel($ePass, 30.0);

	}

	public function testNotPaid(): void {
		$this->checkCancel($this->subscribeCount(), 0.0);
	}

	/** L'acompte facturé est rendu par son avoir au moment de résilier, et l'avoir de la vente ne rend rien de plus. */
	public function testDepositInvoiced(): void {

		$ePass = $this->subscribeCount(['payments' => 3] + $this->getPaid(\Clock::date()));

		if($this->assertDecorPresent($this->countDeposits($this->getSale($ePass)) === 1, 'une échéance réglée et facturée') === FALSE) {
			return;
		}

		$this->checkCancel($ePass, 0.0, 10.0);

		$this->assertEquals([[10.0, -10.0], []], [$this->getAmounts($ePass), $this->getAmountsCredited($ePass)], 'rendu une fois, avec l\'avoir d\'acompte');

	}

	/** Une livraison faite sur six, l'abonnement payé : il reste dû 5 €, et 25 € sont à rendre. */
	public function testDelivered(): void {

		$ePass = $this->subscribeCount($this->getPaid(\Clock::date()));

		$eDelivery = $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === 1)->first();
		$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : livraison faite');

		$this->checkCancel($ePass, 25.0, cancelEnd: $eDelivery['id']);

	}

	/**
	 * Le panneau annonce `$overpaid` en trop et `$refunded` rendus au geste, ou n'en dit rien à zéro. « Résilier » passe, la
	 * fiche dit le même trop-perçu et la somme annoncée est rendue. `$cancelEnd`, la dernière livraison faite, 0 sans
	 * livraison.
	 */
	private function checkCancel(Pass $ePass, float $overpaid, float $refunded = 0.0, int $cancelEnd = 0): void {

		$html = $this->renderPanel('pass/pass', 'cancel', ['id' => (string)$ePass['id']]);
		$announced = array_find(explode('<div data-end="', $html), fn(string $block) => str_starts_with($block, $cancelEnd.'"'));

		$this->assertTrue($announced !== NULL, 'le panneau propose cette dernière livraison prise');

		preg_match_all('!<b>([^<]*) réglés en trop</b>!u', $announced ?? '', $overpaidAnnounced);
		preg_match_all('!<b>([^<]*) reçus</b>!u', $announced ?? '', $refundedAnnounced);

		$this->assertEquals(($overpaid > 0.0) ? [\util\TextUi::money($overpaid)] : [], $overpaidAnnounced[1], 'le trop-perçu que le panneau annonce');
		$this->assertEquals(($refunded > 0.0) ? [\util\TextUi::money($refunded)] : [], $refundedAnnounced[1], 'ce que le panneau annonce rendre');

		$paid = PaymentLib::getPaid($this->getSale($ePass));

		$action = $this->runOpen(fn() => $this->runPage('pass/pass', 'doCancel', 'POST', ['id' => (string)$ePass['id'], 'end' => (string)$cancelEnd, 'canceledReason' => ''] + (($refunded > 0.0) ? $this->getRefundPosted($refunded) : [])));
		$this->assertTrue($action instanceof \ReloadAction, 'la résiliation passe : '.json_encode($this->describeAction($action)));

		$ePassFiche = $this->getRecordData($ePass);

		$this->assertEquals([Pass::CANCELED, $overpaid], [$ePassFiche['status'], $ePassFiche['overpaid']], 'résilié, la fiche dit le trop-perçu annoncé');
		$this->assertEquals($refunded, round($paid - PaymentLib::getPaid($this->getSale($ePass)), 2), 'la somme annoncée est rendue');

	}

	// « Noter le remboursement » de `$amount`, tel que son panneau le poste
	private function refund(Pass $ePass, float $amount): void {

		$action = $this->runOpen(fn() => $this->runPage('pass/pass', 'doRefund', 'POST', ['id' => (string)$ePass['id']] + $this->getRefundPosted($amount)));
		$this->assertTrue($action instanceof \ReloadAction, 'le remboursement passe : '.json_encode($this->describeAction($action)));

	}

	// Les règlements payés de la souscription, dans l'ordre où ils ont été notés
	private function getAmounts(Pass $ePass): array {
		return $this->getPaymentsOn(new \Collection([$ePass['sale']]))->getColumn('amountIncludingVat');
	}

	// Ceux de ses avoirs
	private function getAmountsCredited(Pass $ePass): array {
		return $this->getPaymentsOn(PaymentLib::getCreditNotes($this->getSale($ePass)))->getColumn('amountIncludingVat');
	}

	private function getPaymentsOn(\Collection $cSale): \Collection {

		return $cSale->empty() ? new \Collection() : \payment\Payment::model()
			->select(\payment\Payment::getSelection())
			->whereSale('IN', $cSale)
			->whereStatus(\payment\Payment::PAID)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	// Le remboursement noté sur l'avoir, supprimé comme un rapprochement défait (`deleteLastPayment()`)
	private function deleteRefund(Pass $ePass): void {
		\payment\PaymentLib::delete($this->getPaymentsOn(PaymentLib::getCreditNotes($this->getSale($ePass)))->last());
	}

	private function isPaymentRefused(Pass $ePass, float $amount): bool {

		try {
			$this->addPayment($this->getSale($ePass), $amount);
		} catch(\FailAction $action) {
			return $action->getFailWatch()->has('Payment::passTooHigh');
		}

		return FALSE;

	}

	private function subscribeCount(array $input = []): Pass {
		return $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL] + $input);
	}

	// Un règlement reçu pendant que sa facture est refusée. La structure facture de nouveau ensuite, sans quoi l'avoir
	// d'acompte et le remboursement seraient refusés à leur tour
	private function addPaymentRefused(Pass $ePass, float $amount): void {

		$eInvoiceAhead = $this->putInvoiceAhead();

		$this->addPayment($this->getSale($ePass), $amount);

		$this->restoreInvoice($eInvoiceAhead);

	}

}
?>
