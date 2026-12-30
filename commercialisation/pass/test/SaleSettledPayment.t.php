<?php
namespace pass;

/**
 * Régler la vente d'un abonnement que l'avoir de livraisons annulées corrige, avant d'être facturée. La vente garde
 * son prix, que l'avoir n'y réduit pas :
 *
 * - son panneau propose et attend ce que le client doit, net de l'avoir, réglé en une ou en plusieurs fois, et « Payé »
 *   depuis la liste annonce et note ce même montant ;
 * - une fois l'abonnement soldé, ni le panneau ni l'API n'y ajoutent de règlement ou de remboursement, sur la vente comme
 *   sur ses avoirs, même quand la garde des montants (`PaymentLib::acceptPaidAmount()`) l'accepterait. Un règlement déjà
 *   noté s'y corrige encore ;
 * - les gestes groupés de la liste écartent la vente que ses avoirs couvrent et l'avoir qui n'a rien à rendre, abonnement
 *   soldé ou qui doit encore, même quand le moyen y était déjà attendu ;
 * - un abonnement que rien ne corrige accepte un trop-perçu, et une vente ordinaire ne change pas.
 *
 * Le trop-perçu, qui se note sur la fiche de l'abonnement, est dans `SaleOverpaidRefund`. La même garde sur la facture
 * d'un abonnement soldé est dans `FinalSettledCorrect`, le droit de noter dans `CreditNotePaymentRight`, l'état que les
 * listes disent dans `SaleCoveredList`, le lien de paiement et le TPE dans `\sumup\FinalSettledSumupTest`.
 *
 * Lancement : dev/test package=pass file=SaleSettledPayment
 */
class SaleSettledPaymentTest extends CreditNoteFixtureTest {

	const REFUSAL = [['Payment::passSaleSettled', 'Cet abonnement est soldé, vous ne pouvez plus y ajouter de règlement.']];

	const COVERED = [\FailAction::class, ['Payment::passNothingOwed']];

	/** « Noter le règlement » : le montant de la ligne neuve et le total que les règlements doivent atteindre. */
	public function testPanelProposesNet(): void {

		// Les échéances, le réglé, les livraisons faites, et si l'abonnement est résilié ou perd une livraison
		$cases = [
			'en une fois, sans avoir' => [1, 0.0, 0, NULL, [240.0, 240.0]],
			'en une fois, une livraison annulée' => [1, 0.0, 0, FALSE, [230.0, 230.0]],
			'en une fois, résilié après 3 livraisons' => [1, 0.0, 3, TRUE, [30.0, 30.0]],
			'en trois fois, sans avoir' => [3, 0.0, 0, NULL, [80.0, 240.0]],
			'en trois fois, une livraison annulée' => [3, 0.0, 0, FALSE, [80.0, 230.0]],
			'en trois fois, 80 € réglés, une livraison annulée' => [3, 80.0, 0, FALSE, [80.0, 230.0]],
			'en trois fois, résilié après 3 livraisons' => [3, 0.0, 3, TRUE, [30.0, 30.0]],
			'en trois fois, 80 € réglés, résilié après 12 livraisons' => [3, 80.0, 12, TRUE, [40.0, 120.0]],
		];

		foreach($cases as $case => [$payments, $paid, $done, $canceled, $expected]) {

			$ePass = $this->subscribeCount(self::PRICE, self::DELIVERIES, $payments);

			if($paid > 0.0) {
				$this->addPayment($this->getSale($ePass), $paid);
			}

			$this->done($ePass, $done);

			if($canceled === TRUE) {
				$this->assertCanceled($ePass, 0.0, $case);
			} else if($canceled === FALSE) {
				$this->assertTrue($this->cancelDelivery($ePass, self::DELIVERIES), $case.' : décor, une livraison annulée');
			}

			$this->assertEquals($expected, $this->readNoted($ePass), $case);

		}

	}

	/**
	 * En cours, 100 € reçus, une livraison de 20 € annulée puis remboursée : 80 € payés pour 80 € dus. 20 € de plus
	 * porteraient le reçu de la vente à 120 €, que la garde des montants accepte au-dessus du prix.
	 */
	public function testRunningNothingAdded(): void {

		$ePass = $this->subscribeCount(100.0, 5, 1);

		$this->addPayment($this->getSale($ePass), 100.0);
		$this->assertTrue($this->cancelDelivery($ePass, 5), 'décor : une livraison annulée');
		$this->assertRefunded($ePass, 20.0, 'décor');

		$this->assertEquals([80.0, 0.0, 0.0], $this->readRecord($ePass), 'témoin : la fiche dit 80 € dus, rien à régler ni à rendre');

		$this->assertNothingAdded($ePass, $this->getSale($ePass), 20.0, 120.0);
		$this->assertEquals([[100.0], [-20.0]], $this->readAmounts($ePass), 'rien n\'est écrit');

	}

	/**
	 * Résilié, 80 € reçus, 50 € rendus sur l'avoir : 30 € payés pour 30 € dus. 10 € rendus de plus, notés sur la vente,
	 * laisseraient 20 € payés, que la garde des montants accepte sous le dû.
	 */
	public function testCanceledNoRefundAdded(): void {

		$ePass = $this->createCanceledSettled();

		$this->assertNothingAdded($ePass, $this->getSale($ePass), -10.0, 70.0);
		$this->assertEquals([[80.0], [-50.0]], $this->readAmounts($ePass), 'rien n\'est écrit');

	}

	/**
	 * Un abonnement qui continue, une livraison annulée avant le premier règlement, puis réglé pour ses 80 € dus : l'avoir
	 * de 20 € est déduit et n'a rien à rendre. Son panneau ne s'ouvre pas, et un remboursement de 5 €, sous le montant de
	 * l'avoir, s'y refuse, envoyé sans lui comme par l'API.
	 */
	public function testCreditNoteNoRefundAdded(): void {

		$ePass = $this->subscribeCount(100.0, 5, 1);

		$this->assertTrue($this->cancelDelivery($ePass, 5), 'décor : une livraison annulée');
		$this->addPayment($this->getSale($ePass), 80.0);

		$this->assertEquals([80.0, 0.0, 0.0], $this->readRecord($ePass), 'témoin : la fiche dit 80 € dus, rien à régler ni à rendre');

		$eSaleCredit = $this->getSale($this->getCreditNotes($ePass)->first());

		$this->assertTrue($eSaleCredit->acceptPaidAmount(-5.0), 'témoin : la garde des montants accepte 5 € rendus sur un avoir de 20 €');

		$this->assertEquals(self::COVERED, $this->describeAction($this->runOpen(fn() => $this->runPage('selling/sale', 'updatePayment', 'GET', ['id' => (string)$eSaleCredit['id']]))), 'le panneau ne s\'ouvre pas');

		$input = [
			'id' => (string)$eSaleCredit['id'],
			'payment' => ['', ''],
			'method' => [(string)$this->getTransfer()['id'], ''],
			'status' => [\payment\Payment::PAID, ''],
			'amountIncludingVat' => ['-5', ''],
			'paidAt' => [\Clock::date(), ''],
		];

		$this->assertEquals(self::REFUSAL, $this->readPanelRefusal($this->postSalePanel($input)), 'l\'envoi du panneau');
		$this->assertEquals([400, self::REFUSAL], $this->patchSale('payments', $eSaleCredit, ['payments' => [$this->getApiPayment(-5.0)]]), 'l\'API');
		$this->assertEquals([[80.0], []], $this->readAmounts($ePass), 'rien n\'est écrit');

	}

	/** Soldé, le règlement de la vente change de date au panneau, et le remboursement de 50 € noté sur l'avoir redescend à 40 € par l'API. */
	public function testCorrected(): void {

		$ePass = $this->createCanceledSettled();

		$eSale = $this->getSale($ePass);
		$eSaleCredit = $this->getSale($this->getCreditNotes($ePass)->first());

		$input = $this->payFirstLine($this->readPanelForm($this->renderSalePanel($eSale)), 80.0);
		$input['paidAt'][0] = date('Y-m-d', \Clock::shift('-1 day'));

		$this->assertSaved($this->postSalePanel($input), 'le règlement de la vente');

		$ePayment = \payment\PaymentTransactionLib::getAll($eSale)->first();

		$this->assertEquals([80.0, $this->getTransfer()['id'], $input['paidAt'][0]], [$ePayment['amountIncludingVat'], $ePayment['method']['id'], $ePayment['paidAt']], 'par virement, daté de la veille');

		$payments = $this->getApiPayments($eSaleCredit);
		$payments[0]['amountIncludingVat'] = -40.0;

		$this->assertEquals([200, []], $this->patchSale('payments', $eSaleCredit, ['payments' => $payments]), 'le remboursement de l\'avoir');

		$this->assertEquals([[80.0], [-40.0]], $this->readAmounts($ePass), 'les deux règlements, le second corrigé');
		$this->assertEquals([30.0, 0.0, 10.0], $this->readRecord($ePass), 'et 10 € restent à rendre');

	}

	/** « Payé » depuis la liste, 240 € et une livraison de 10 € annulée : le panneau annonce 230 €, et le geste les note. */
	public function testPaidCollectionNet(): void {

		$ePass = $this->subscribeCount(self::PRICE, self::DELIVERIES, 1);
		$ids = [(string)$ePass['sale']['id']];

		$this->assertTrue($this->cancelDelivery($ePass, self::DELIVERIES), 'décor : une livraison annulée');
		$this->awaitTransfer('selling/sale', $ids);

		$this->assertEquals(['230,00', '230,00'], $this->readPaidPanel('selling/sale', $ids), 'le total et la ligne disent ce qui reste dû');

		$this->assertSaved($this->markPaid('selling/sale', $ids), '« Payé »');
		$this->assertEquals([[230.0], []], $this->readAmounts($ePass), 'le même montant est noté');
		$this->assertEquals([230.0, 0.0, 0.0], $this->readRecord($ePass), 'et la fiche n\'attend plus rien');

	}

	/**
	 * Un virement attendu, une livraison annulée, puis l'abonnement résilié sans rien de livré : ses avoirs couvrent la vente,
	 * qui attend encore ce virement. Le panneau l'écarte à côté d'une vente qui doit encore, et la refuse seule.
	 */
	public function testPaidCollectionCovered(): void {

		$ePassCovered = $this->subscribeCount(self::PRICE, self::DELIVERIES, 1);
		$ePassOwed = $this->subscribeCount(self::PRICE, self::DELIVERIES, 1);

		$ids = [(string)$ePassCovered['sale']['id'], (string)$ePassOwed['sale']['id']];

		$this->awaitTransfer('selling/sale', $ids);
		$this->assertTrue($this->cancelDelivery($ePassCovered, self::DELIVERIES), 'décor : une livraison annulée');
		$this->assertCanceled($ePassCovered, 0.0, 'décor');

		$eSaleCovered = $this->getSale($ePassCovered);

		$this->assertEquals([\selling\Sale::NOT_PAID, \selling\Sale::DELIVERED], [$eSaleCovered['paymentStatus'], $eSaleCovered['preparationStatus']], 'témoin : la vente attend encore son virement');

		$this->assertEquals(['240,00', '240,00'], $this->readPaidPanel('selling/sale', $ids), 'le panneau n\'annonce que la vente qui doit');
		$this->assertEquals(self::COVERED, $this->describeAction($this->runOpen(fn() => $this->runPage('selling/sale', 'updatePaymentStatusCollection', 'GET', ['ids' => [$ids[0]]]))), 'seule, il ne s\'ouvre pas');

		$this->assertEquals(self::COVERED, $this->describeAction($this->markPaid('selling/sale', $ids)), 'postée, la vente couverte se refuse');
		$this->assertEquals([[[], []], [[240.0], []]], [$this->readAmounts($ePassCovered), $this->readAmounts($ePassOwed)], 'et seule l\'autre est payée');

	}

	/**
	 * 100 € réglés, une livraison de 20 € annulée et un virement attendu sur son avoir, puis le règlement ramené aux 80 €
	 * dus : l'abonnement est soldé, l'avoir déduit, et « Payé » n'y note pas ses 20 €.
	 */
	public function testPaidCollectionCreditNote(): void {

		$ePass = $this->subscribeCount(100.0, 5, 1);

		$this->addPayment($this->getSale($ePass), 100.0);
		$this->assertTrue($this->cancelDelivery($ePass, 5), 'décor : une livraison annulée');

		$eSaleCredit = $this->getSale($this->getCreditNotes($ePass)->first());

		$this->awaitTransfer('selling/sale', [(string)$eSaleCredit['id']]);
		$this->assertSaved($this->postSalePanel($this->payFirstLine($this->readPanelForm($this->renderSalePanel($ePass['sale'])), 80.0)), 'décor : le règlement ramené à 80 €');

		$this->assertEquals([80.0, 0.0, 0.0], $this->readRecord($ePass), 'témoin : l\'abonnement est soldé');

		$this->assertNothingToRefund($eSaleCredit);

		$this->assertEquals([[80.0], []], $this->readAmounts($ePass), 'aucun remboursement n\'est noté');

	}

	/**
	 * 80 € réglés sur 240 €, une livraison de 10 € annulée : l'abonnement doit encore 150 €, son avoir est déduit, et « Payé »
	 * n'y note pas 10 €, que le client devrait de nouveau. Le virement attendu vient de la fiche du client, dont c'est le
	 * mode par défaut.
	 */
	public function testPaidCollectionCreditNoteOwed(): void {

		$this->setDefaultMethod($this->getTransfer());

		$ePass = $this->subscribeThree();

		$this->addPayment($this->getSale($ePass), 80.0);
		$this->assertTrue($this->cancelDelivery($ePass, self::DELIVERIES), 'décor : une livraison annulée');

		$eSaleCredit = $this->getSale($this->getCreditNotes($ePass)->first());

		$this->assertEquals(self::COVERED, $this->describeAction($this->runOpen(fn() => $this->runPage('selling/sale', 'doUpdatePaymentNotPaidCollection', 'POST', ['ids' => [(string)$eSaleCredit['id']], 'paymentMethod' => (string)$this->getTransfer()['id']]))), 'le moyen ne se choisit pas depuis la liste');

		$this->assertEquals([230.0, 150.0, 0.0], $this->readRecord($ePass), 'témoin : 230 € dus, 150 € à régler, rien à rendre');

		$this->assertNothingToRefund($eSaleCredit);

		$this->assertEquals([[[80.0], []], [230.0, 150.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], 'aucun remboursement n\'est noté');

	}

	/** Sans avoir, un abonnement réglé en entier reçoit 10 € de trop, que la vente garde. */
	public function testOverpaidWithoutCreditNote(): void {

		$ePass = $this->subscribeCount(self::PRICE, self::DELIVERIES, 1);
		$this->addPayment($this->getSale($ePass), 240.0);

		$this->assertSaved($this->postSalePanel($this->addLine($this->readPanelForm($this->renderSalePanel($ePass['sale'])), 10.0)), 'le panneau');
		$this->assertEquals([[240.0, 10.0], []], $this->readAmounts($ePass), 'les deux règlements');

	}

	/** Une vente hors abonnement garde son panneau, reçoit un règlement puis en rend une part, et ne lit aucun avoir d'abonnement. */
	public function testOrdinarySaleUnchanged(): void {

		$eSale = $this->createOrdinarySale();

		$html = NULL;
		$readsPanel = $this->countCreditNoteReads(function() use($eSale, &$html) {
			$html = $this->renderSalePanel($eSale);
		});

		$this->assertEquals([12.0, 12.0], $this->readPanelAmounts($html), 'le panneau propose les 12 € de la vente');

		$readsSaved = $this->countCreditNoteReads(fn() => $this->assertSaved($this->postSalePanel($this->payFirstLine($this->readPanelForm($html), 12.0)), '12 € payés'));

		$this->assertEquals([200, []], $this->patchSale('payments', $eSale, ['payments' => [...$this->getApiPayments($eSale), $this->getApiPayment(-2.0)]]), 'l\'API rend 2 €');
		$this->assertEquals([[\payment\Payment::PAID, 12.0], [\payment\Payment::PAID, -2.0]], $this->readElementPayments($eSale), 'les deux règlements sont notés');

		$eSaleSettled = $this->getSale($this->createCanceledSettled());

		$this->assertTrue($this->countCreditNoteReads(fn() => $this->renderSalePanel($eSaleSettled)) > 0, 'témoin : le panneau d\'un abonnement lit ses avoirs');
		$this->assertEquals([0, 0], [$readsPanel, $readsSaved], 'ni le panneau ni l\'enregistrement d\'une vente ordinaire ne les lisent');

		$cSale = new \Collection([$eSale['id'] => $this->getSale($eSale)]);
		$this->assertEquals([], \Database::capture(fn() => PaymentLib::fillCoverageBySales($cSale)), 'un geste groupé sur des ventes ordinaires ne coute aucune requête');

	}

	// 80 € réglés, trois livraisons faites, résilié et remboursé de 50 € : 30 € payés pour 30 € dus
	private function createCanceledSettled(): Pass {

		$ePass = $this->subscribeThree();

		$this->addPayment($this->getSale($ePass), 80.0);
		$this->done($ePass, 3);
		$this->assertCanceled($ePass, 0.0, 'décor');
		$this->assertRefunded($ePass, 50.0, 'décor');

		$this->assertEquals([30.0, 0.0, 0.0], $this->readRecord($ePass), 'témoin : la fiche dit 30 € dus, rien à régler ni à rendre');

		return $ePass;

	}

	/**
	 * Le panneau et l'API refusent un règlement de `$amount` ajouté à la vente soldée, que la garde des montants accepterait
	 * pour un reçu de `$received`.
	 */
	private function assertNothingAdded(Pass $ePass, \selling\Sale $eSale, float $amount, float $received): void {

		$this->assertTrue($this->getSale($ePass)->acceptPaidAmount($received), 'témoin : la garde des montants accepte '.$received.' € reçus');

		$this->assertEquals(self::REFUSAL, $this->readPanelRefusal($this->postSalePanel($this->addLine($this->readPanelForm($this->renderSalePanel($eSale)), $amount))), 'le panneau');
		$this->assertEquals([400, self::REFUSAL], $this->patchSale('payments', $eSale, ['payments' => [...$this->getApiPayments($eSale), $this->getApiPayment($amount)]]), 'l\'API');

	}

	/**
	 * Un virement attendu sur un avoir qui n'a rien à rendre : le panneau de « Payé » ne s'ouvre pas, l'envoi se refuse et
	 * nomme l'avoir, et l'enregistrement le rejuge sous verrou, pour un règlement arrivé après la lecture du lot.
	 */
	private function assertNothingToRefund(\selling\Sale $eSaleCredit): void {

		$ids = [(string)$eSaleCredit['id']];
		$awaited = $this->readElementPayments($eSaleCredit);

		$this->assertEquals([\payment\Payment::NOT_PAID], array_column($awaited, 0), 'témoin : un virement attendu sur l\'avoir');

		$this->assertEquals(self::COVERED, $this->describeAction($this->runOpen(fn() => $this->runPage('selling/sale', 'updatePaymentStatusCollection', 'GET', ['ids' => $ids]))), 'le panneau de « Payé » ne s\'ouvre pas');
		$this->assertEquals([['Payment::passNothingOwed', 'Il ne reste rien à rembourser sur l\'avoir n°'.$eSaleCredit['document'].'.']], $this->readPanelRefusal($this->markPaid('selling/sale', $ids)), '« Payé » se refuse et nomme l\'avoir');

		$fw = new \FailWatch();
		\payment\PaymentTransactionLib::updatePaid($this->getSale($eSaleCredit));

		$this->assertEquals(['Payment::passNothingOwed'], array_column($fw->get(), 1), 'et l\'enregistrement aussi, sous verrou');
		$this->assertEquals($awaited, $this->readElementPayments($eSaleCredit), 'le virement est toujours attendu');

	}

}
?>
