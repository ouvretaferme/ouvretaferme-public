<?php
namespace pass;

/**
 * « Noter le remboursement » d'un trop-perçu, quand la pièce qui le reçoit est une facture électronique : le
 * remboursement est noté sur la facture électronique et déclaré à la plateforme agréée en encaissement négatif
 * (fr:212), comme un rapprochement y déclare son règlement, une fois, au commit du remboursement.
 *
 * - la facture déjà envoyée à la plateforme porte le remboursement par sa facture électronique et le déclare, réparti
 *   par taux de TVA comme la facture ; le règlement garde l'identifiant de l'événement, qui l'écarte d'un second envoi ;
 * - le remboursement d'une part de l'avoir, noté par la fiche ou rapproché, déclare cette part et non l'avoir entier ;
 * - cette part se dit « À rembourser », puis « Remboursé », avec son montant dans les deux listes, le reste de l'avoir étant
 *   déduit ;
 * - deux avoirs envoyés déclarent chacun le sien, et rien ne part avant que les deux soient notés ;
 * - la facture qui n'y est pas encore ne déclare rien, et le règlement reste candidat à son envoi.
 *
 * Une connexion expirée n'empêche pas le remboursement : ses encaissements négatifs attendent la reconnexion.
 *
 * Lancement : dev/test package=pass file=RefundCashed
 */
class RefundCashedTest extends RefundCashedFixtureTest {

	public function testSentInvoiceDeclaresTheRefund(): void {

		[$ePass, $eInvoice, $overpaid] = $this->cancel();

		$eInvoicing = $this->send($eInvoice);

		$this->assertTrue(PassLib::refundOverpaid($ePass, $this->getRefund()), 'remboursé');

		$this->assertEquals(1, count($this->sent), 'un seul événement part');

		if(count($this->sent) !== 1) {
			return;
		}

		$this->assertEquals([$eInvoicing['partnerId'], \invoicing\InvoicingSetting::STATUS_CASHED], [$this->sent[0]['partnerId'], $this->sent[0]['status']], 'un encaissement, sur la facture électronique de l\'avoir');

		// Le montant déclaré est celui du remboursement, négatif, réparti comme la facture répartit son total
		$reported = array_map(fn(float $amount) => round($amount, 2), array_column($this->sent[0]['options']['reported_data'], 'amount', 'value_percent'));

		$this->assertEquals(-$overpaid, round(array_sum($reported), 2), 'le remboursement entier, en négatif');
		$this->assertEquals($this->getShares($eInvoice, -$overpaid), $reported, 'réparti par taux de TVA');

		$ePayment = $this->getRefundPayment($eInvoice);

		$this->assertEquals([\payment\Payment::INVOICING, $eInvoicing['id']], [$ePayment['source'], $ePayment['invoicing']['id']], 'le remboursement est noté sur la facture électronique');
		$this->assertEquals(\invoicing\Invoicing::PAID, \invoicing\InvoicingLib::getById($eInvoicing)['paymentStatus'], 'qui passe à payée');
		$this->assertEquals(990000001, $ePayment['partnerId'], 'le règlement garde l\'événement de la plateforme');
		$this->assertFalse($ePayment->acceptSendToPartner(), 'et n\'est plus candidat à un envoi');
		$this->assertEquals(0.0, PaymentLib::getOverpaid(PassLib::getById($ePass['id']), \selling\SaleLib::getById($ePass['sale']['id'])), 'l\'abonnement n\'a plus de trop-perçu');

	}

	/**
	 * Le trop-perçu n'est qu'une part d'un avoir déjà transmis : le remboursement est noté sur la facture électronique,
	 * et l'encaissement déclaré porte ce montant, réparti par taux de TVA comme le total de l'avoir
	 * (`\preaccounting\RatioTransactionLib`, qui ventile un document négatif réglé en partie).
	 */
	public function testPartialRefundOnSentCreditNoteDeclaresItsAmount(): void {

		[$ePass, $eInvoice, $overpaid] = $this->cancelPartial();

		$this->assertTrue(PassLib::refundOverpaid($ePass, $this->getRefund()), 'remboursé');

		$this->assertEquals(1, count($this->sent), 'un seul événement part');

		if(count($this->sent) !== 1) {
			return;
		}

		$reported = array_map(fn(float $amount) => round($amount, 2), array_column($this->sent[0]['options']['reported_data'], 'amount', 'value_percent'));

		$this->assertEquals(-$overpaid, round(array_sum($reported), 2), 'la part remboursée, en négatif, et non l\'avoir entier');
		$this->assertEquals($this->getShares($eInvoice, -$overpaid), $reported, 'réparti par taux de TVA');

		$ePayment = $this->getRefundPayment($eInvoice);

		$this->assertEquals([-$overpaid, \payment\Payment::INVOICING], [$ePayment['amountIncludingVat'], $ePayment['source']], 'noté sur la facture électronique');
		$this->assertEquals(0.0, PaymentLib::getOverpaid(PassLib::getById($ePass['id']), \selling\SaleLib::getById($ePass['sale']['id'])), 'l\'abonnement n\'a plus de trop-perçu');

	}

	/**
	 * Le même avoir, non transmis : le remboursement partiel est noté, rien ne part, et il partira avec la facture.
	 */
	public function testPartialRefundOnUnsentCreditNoteIsNoted(): void {

		[$ePass, $eInvoice, $overpaid] = $this->cancelPartial(send: FALSE);

		$this->assertTrue(PassLib::refundOverpaid($ePass, $this->getRefund()), 'remboursé');

		$ePayment = $this->getRefundPayment($eInvoice);

		$this->assertEquals([-$overpaid, []], [$ePayment['amountIncludingVat'], $this->sent], 'noté, rien ne part');
		$this->assertTrue($ePayment->acceptSendToPartner(), 'le remboursement est candidat à l\'envoi de la facture');

	}

	/**
	 * Le rapprochement bancaire d'une partie de l'avoir non transmis, par le même appel que lui
	 * (`\bank\ReconciliationLib::create()`) : il est noté sur la facture de l'avoir.
	 */
	public function testPartialReconciledRefundIsNoted(): void {

		[, $eInvoice, $overpaid] = $this->cancelPartial(send: FALSE);

		$this->assertEquals(NULL, $this->getRefusal(fn() => \payment\PaymentTransactionLib::addCollection($eInvoice, new \Collection([$this->getReconciledRefund(-$overpaid)]))), 'accepté');
		$this->assertEquals(-$overpaid, $this->getRefundPayment($eInvoice)['amountIncludingVat'], 'noté');

	}

	/**
	 * Le même rapprochement sur la facture électronique de l'avoir transmis, suivi de l'encaissement qu'il déclare : il
	 * est noté, et l'encaissement porte la part rapprochée.
	 */
	public function testPartialReconciledRefundOnSentCreditNoteDeclaresItsAmount(): void {

		[, $eInvoice, $overpaid] = $this->cancelPartial();

		$eInvoicing = \invoicing\InvoicingLib::getById($eInvoice['invoicing']['id']);

		$ePayment = $this->getReconciledRefund(-$overpaid);
		$ePayment->merge(['invoicing' => $eInvoicing, 'invoice' => $eInvoice]);

		$this->assertEquals(NULL, $this->getRefusal(fn() => \payment\PaymentTransactionLib::addCollection($eInvoicing, new \Collection([$ePayment]))), 'accepté');
		$this->assertEquals(-$overpaid, $this->getRefundPayment($eInvoice)['amountIncludingVat'], 'noté');

		// L'encaissement que le rapprochement ajoute ensuite (`\bank\ReconciliationLib`, Reconciliation.l.php:700)
		$this->assertTrue($eInvoicing->acceptCashed(), 'témoin : la facture électronique accepte un encaissement');
		\invoicing\EventLib::addCashEventByPayment($ePayment, $eInvoicing);

		$this->assertEquals(1, count($this->sent), 'un seul événement part');

		if(count($this->sent) !== 1) {
			return;
		}

		$reported = array_map(fn(float $amount) => round($amount, 2), array_column($this->sent[0]['options']['reported_data'], 'amount', 'value_percent'));

		$this->assertEquals($this->getShares($eInvoice, -$overpaid), $reported, 'la part rapprochée, répartie par taux de TVA');

	}

	/**
	 * 5 € à rendre sur un avoir transmis de 20 €, dont les 15 € restants sont déduits de ce que doit l'abonnement : la liste
	 * des ventes et celle des factures disent « À rembourser » et ces 5 €, puis « Remboursé » une fois rendus. Attrape la
	 * liste des ventes qui propose de choisir un règlement sans dire ce qui est à rendre, et « Remboursé en partie », qui
	 * annoncerait un reste à rendre.
	 */
	public function testPartialRefundShownInLists(): void {

		[$ePass, $eInvoice, $overpaid] = $this->cancelPartial(send: FALSE);

		// Une facture part générée, et celle d'un avoir attend le numéro de celle qu'il corrige
		self::setGenerated(\selling\InvoiceLib::getById(\selling\SaleLib::getById($ePass['sale']['id'])['invoice']['id']));
		self::setGenerated($eInvoice);
		$this->send(\selling\InvoiceLib::getById($eInvoice['id']));

		$this->assertEquals([-20.0, 5.0], [$eInvoice['priceIncludingVat'], $overpaid], 'témoin : un avoir de 20 €, dont 5 € à rendre');

		$input = ['id' => (string)$this->eStructure['id']];

		$assertShown = function(string $expected) use($eInvoice, $input): void {

			$dataSale = $this->getViewData($this->runOpen(fn() => $this->runPage('selling/index', '/ferme/{id}/ventes', 'GET', $input + ['ids' => (string)first($eInvoice['sales'])])));
			$dataInvoice = $this->getViewData($this->runOpen(fn() => $this->runPage('selling/index', '/ferme/{id}/factures', 'GET', $input + ['ids' => (string)$eInvoice['id']])));

			foreach([
				'la liste des ventes' => ['td.sale-item-payment-type', fn() => new \selling\SaleUi()->getListSales($dataSale->eStructure, $dataSale->cSale, $dataSale->search, cPaymentMethod: $dataSale->cPaymentMethod)],
				'la liste des factures' => ['td.invoice-list-payment', fn() => new \selling\InvoiceUi()->getList($dataInvoice->cInvoice, $dataInvoice->cPaymentMethod)],
			] as $list => [$selector, $render]) {

				$payment = self::readRendered($this->findRendered($this->runOpen($render), $selector)->innerHTML);

				// La date du remboursement se lit entre la marque et son montant
				$this->assertTrue(str_contains(preg_replace('/ le \d{2}\/\d{2}\/\d{4}/', '', $payment), $expected), $list.' : '.$expected.' ('.$payment.')');

			}

		};

		$assertShown('À rembourser 5,00 €');

		$this->assertTrue(PassLib::refundOverpaid($ePass, $this->getRefund()), 'remboursé');

		$assertShown('Remboursé 5,00 €');

	}

	/**
	 * Un remboursement de l'avoir que le rapprochement bancaire pose sur sa facture électronique, par le même appel que
	 * lui (`\bank\ReconciliationLib::create()`, `addCollection()` sur la facture électronique) : le règlement porte la
	 * vente de l'avoir, et l'abonnement le compte. Le décor de pass n'a ni compte bancaire ni opération, d'où l'appel
	 * direct plutôt que le rapprochement entier.
	 */
	public function testReconciledRefundLowersTheOverpaid(): void {

		[$ePass, $eInvoice, $overpaid] = $this->cancel();

		$eInvoicing = $this->send($eInvoice);

		$ePayment = $this->getRefund();
		$ePayment->merge([
			'amountIncludingVat' => -$overpaid,
			'status' => \payment\Payment::PAID,
			'invoicing' => $eInvoicing,
			'invoice' => $eInvoice,
		]);

		\payment\PaymentTransactionLib::addCollection($eInvoicing, new \Collection([$ePayment]));

		$this->assertEquals($eInvoice['sales'][0], $this->getRefundPayment($eInvoice)['sale']['id'], 'le règlement porte la vente de l\'avoir');
		$this->assertEquals(0.0, PaymentLib::getOverpaid(PassLib::getById($ePass['id']), \selling\SaleLib::getById($ePass['sale']['id'])), 'le trop-perçu de la fiche baisse');

	}

	public function testTwoCreditNotesDeclareAfterBothAreNoted(): void {

		[$ePass, $cInvoice] = $this->cancelTwoDeliveries();

		$refunds = \payment\Payment::model()->whereSource(\payment\Payment::INVOICING)->whereAmountIncludingVat('<', 0)->count();

		$this->assertTrue(PassLib::refundOverpaid($ePass, $this->getRefund()), 'remboursé');

		$this->assertEquals(2, count($this->sent), 'un encaissement par avoir');
		$this->assertEquals($refunds + 2, $this->refundsAtFirstSend, 'le premier ne part qu\'une fois les deux remboursements notés');

		foreach($cInvoice as $eInvoice) {

			$ePayment = $this->getRefundPayment($eInvoice);

			$this->assertEquals($eInvoice['priceIncludingVat'], $ePayment['amountIncludingVat'], 'chaque avoir reçoit son montant');
			$this->assertTrue($ePayment['partnerId'] !== NULL, 'et garde son événement');

		}

	}

	public function testRefundPassesWithAnExpiredConnection(): void {

		[$ePass, $cInvoice] = $this->cancelTwoDeliveries();

		$this->isExpired = TRUE;

		$this->assertTrue(PassLib::refundOverpaid($ePass, $this->getRefund()), 'remboursé');
		$this->assertEquals([], $this->sent, 'rien ne part');

		$this->assertEquals(2, $cInvoice->count(), 'témoin : deux avoirs');

		foreach($cInvoice as $eInvoice) {

			$ePayment = $this->getRefundPayment($eInvoice);

			$this->assertEquals([$eInvoice['priceIncludingVat'], NULL], [$ePayment['amountIncludingVat'], $ePayment['partnerId']], 'chaque avoir reçoit son montant, pas encore déclaré');

			$cOutgoingEvent = \invoicing\OutgoingEvent::model()
				->select(\invoicing\OutgoingEvent::getSelection())
				->wherePayment($ePayment)
				->getCollection();

			$this->assertEquals([[\invoicing\OutgoingEvent::WAITING, \invoicing\OutgoingEventLib::CONNECTION_MISSING]], $cOutgoingEvent->makeArray(fn($eOutgoingEvent) => [$eOutgoingEvent['status'], $eOutgoingEvent['lastError']]), 'et attend la reconnexion');

		}

		$waiting = \invoicing\OutgoingEventLib::getWaitingConnection($this->eStructure);

		$this->assertEquals([0, 2], [$waiting['cashed'] ?? NULL, $waiting['canceled'] ?? NULL], 'la liste des ventes compte deux remboursements');

		// Du 31 août tous les deux, puis le second du 1er septembre
		foreach([[$cInvoice, '2027-08-31', FALSE], [new \Collection([$cInvoice->last()]), '2027-09-01', TRUE]] as [$cInvoiceDated, $date, $hasDeadline]) {

			// Sans Lib : la date que la plateforme rend avec l'avoir, qu'aucun geste du produit ne change
			\invoicing\Invoicing::model()
				->whereId('IN', $cInvoiceDated->getColumnCollection('invoicing')->getIds())
				->update(['date' => $date]);

			$this->assertEquals($hasDeadline, \invoicing\OutgoingEventLib::getWaitingConnection($this->eStructure)['deadline'] !== NULL, 'une date limite pour un avoir du '.$date);

		}

	}

	public function testUnsentInvoiceWaitsForItsSending(): void {

		[$ePass, $eInvoice, $overpaid] = $this->cancel();

		$this->assertTrue(PassLib::refundOverpaid($ePass, $this->getRefund()), 'remboursé');

		$this->assertEquals([], $this->sent, 'rien ne part');
		$this->assertEquals(0, \invoicing\OutgoingEvent::model()->whereStatusCode(\invoicing\InvoicingSetting::STATUS_CASHED)->wherePayment($this->getRefundPayment($eInvoice))->count(), 'aucun événement en attente');

		$ePayment = $this->getRefundPayment($eInvoice);

		$this->assertEquals(-$overpaid, $ePayment['amountIncludingVat']);
		$this->assertTrue($ePayment->acceptSendToPartner(), 'le remboursement est candidat à l\'envoi de la facture');

	}

	// Un remboursement payé, comme le rapprochement le pose
	private function getReconciledRefund(float $amount): \payment\Payment {

		$ePayment = $this->getRefund();
		$ePayment->merge([
			'amountIncludingVat' => $amount,
			'status' => \payment\Payment::PAID,
		]);

		return $ePayment;

	}

	// Le refus que lève le geste, NULL s'il passe
	private function getRefusal(\Closure $callback): ?string {

		try {
			$callback();
		} catch(\FailAction $action) {
			return new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action);
		}

		return NULL;

	}

}
?>
