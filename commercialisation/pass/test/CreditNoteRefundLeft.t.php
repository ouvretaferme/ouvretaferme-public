<?php
namespace pass;

/**
 * Le règlement d'un avoir de livraisons, dont une part est déduite de ce que doit l'abonnement et le reste rendu au client.
 * Au panneau de l'avoir, à « Payé » depuis la liste et par l'API, sur sa vente avant d'être facturé comme sur sa facture
 * après :
 *
 * - le panneau propose ce qui reste à rendre, et rien ne se note au-delà. Un remboursement déjà noté se corrige à la baisse,
 *   même quand le trop-perçu a baissé depuis ;
 * - rien à rendre : ni le panneau ni « Payé » ne s'ouvrent, et aucun écran n'y mène. Un remboursement déjà noté rouvre le
 *   panneau tant qu'il s'y corrige ou s'y supprime ;
 * - « Payé » note le montant que son panneau annonçait, ou se refuse en nommant l'avoir dont il a changé ou manque ;
 * - la liste des ventes et celle des factures chiffrent « À rembourser » de ce qui reste à rendre, en une lecture ;
 * - la page de sa facture dit ce montant à la place du net à payer, et rien quand il ne reste rien ;
 * - un avoir ordinaire se rend en entier.
 *
 * L'avoir d'un abonnement soldé est dans `SaleSettledPayment`, « Payé » sur la vente de l'avoir et « Noter le
 * remboursement » dans `SaleOverpaidRefund`, l'avoir à qui il reste la cagnotte dans `CreditNoteWallet`, sa facture
 * électronique dans `\invoicing\FinalSettledInvoicingTest`, et la banque, qui rend au-delà de la part, dans
 * `\preaccounting\PassCreditNoteNotInvoicedTest`.
 *
 * Lancement : dev/test package=pass file=CreditNoteRefundLeft
 */
class CreditNoteRefundLeftTest extends CreditNoteFixtureTest {

	const REFUSAL = [['Payment::passCreditNote', 'Le remboursement noté sur l\'avoir d\'une livraison ne peut pas dépasser ce qui reste à rendre sur cet avoir.']];

	// La pièce qui porte les règlements de l'avoir, et s'il est facturé
	const PIECES = ['la vente' => FALSE, 'la facture' => TRUE];

	/** Un avoir de 210 € dont 50 € sont à rendre : le panneau les propose, 51 € se refusent, et 50 € s'enregistrent. */
	public function testRefundLeftProposed(): void {

		foreach(self::PIECES as $case => $invoiced) {

			[$ePass, $ePiece] = $this->createRefundable($invoiced);

			$html = $this->renderPiecePanel($ePiece);

			$this->assertEquals([[-50.0, -50.0], TRUE], [$this->readPanelAmounts($html), $this->saysRefundLeft($html, 50.0)], $case.' : le panneau propose 50 € et les vise');

			$this->assertTrue($this->getSale($this->getCreditNotes($ePass)->first())->acceptPaidAmount(-51.0), $case.' : témoin, 51 € rendus restent sous le montant de l\'avoir');

			$input = $this->readPanelForm($html);

			$this->assertEquals(self::REFUSAL, $this->readPanelRefusal($this->postPiecePanel($ePiece, $this->payFirstLine($input, -51.0))), $case.' : le panneau refuse 51 €');
			$this->assertEquals([400, self::REFUSAL], $this->patchPiece($ePiece, [$this->getApiPayment(-51.0)]), $case.' : l\'API aussi');
			$this->assertEquals([[80.0], []], $this->readAmounts($ePass), $case.' : rien n\'est écrit');

			$this->assertSaved($this->postPiecePanel($ePiece, $this->payFirstLine($input, -50.0)), $case.' : le remboursement de 50 €');
			$this->assertEquals([[[80.0], [-50.0]], [30.0, 0.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], $case.' : 50 € notés, plus rien à rendre');

		}

	}

	/** 20 € déjà rendus sur les 50 € : le panneau complète des 30 € restants, et n'en prend pas 31. */
	public function testRefundLeftAfterPart(): void {

		foreach(self::PIECES as $case => $invoiced) {

			[$ePass, $ePiece] = $this->createRefundable($invoiced);

			$this->assertSaved($this->postPiecePanel($ePiece, $this->payFirstLine($this->readPanelForm($this->renderPiecePanel($ePiece)), -20.0)), $case.' : décor, 20 € rendus');

			$html = $this->renderPiecePanel($ePiece);

			$this->assertEquals([[-20.0, -50.0], TRUE], [$this->readPanelAmounts($html), $this->saysRefundLeft($html, 30.0)], $case.' : 20 € notés sur les 50 € visés');

			$input = $this->readPanelForm($html);

			$this->assertEquals(self::REFUSAL, $this->readPanelRefusal($this->postPiecePanel($ePiece, $this->addLine($input, -31.0))), $case.' : le panneau refuse 31 € de plus');
			$this->assertEquals([400, self::REFUSAL], $this->patchPiece($ePiece, [...$this->getApiPayments($ePiece), $this->getApiPayment(-31.0)]), $case.' : l\'API aussi');

			$this->assertSaved($this->postPiecePanel($ePiece, $this->addLine($input, -30.0)), $case.' : les 30 € restants');
			$this->assertEquals([[[80.0], [-20.0, -30.0]], [30.0, 0.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], $case.' : 50 € rendus en deux fois');

		}

	}

	/**
	 * L'abonnement doit encore 150 €, et l'avoir de 10 € en est déduit : son panneau se refuse et le nomme, l'API refuse 5 €,
	 * et aucun écran ne propose de choisir son règlement. L'avoir qui rend 50 € l'ouvre des mêmes écrans.
	 */
	public function testNothingLeft(): void {

		foreach(self::PIECES as $case => $invoiced) {

			[$ePass, $ePiece] = $this->createDeducted($invoiced);
			$eSaleCredit = $this->getSale($this->getCreditNotes($ePass)->first());

			$this->assertEquals($this->getNothingLeft($ePiece), $this->readPanelRefusal($this->openPiecePanel($ePiece)), $case.' : le panneau ne s\'ouvre pas');

			$this->assertTrue($eSaleCredit->acceptPaidAmount(-5.0), $case.' : témoin, 5 € rendus restent sous le montant de l\'avoir');
			$this->assertEquals([400, self::REFUSAL], $this->patchPiece($ePiece, [$this->getApiPayment(-5.0)]), $case.' : l\'API refuse 5 €');
			$this->assertEquals([[80.0], []], $this->readAmounts($ePass), $case.' : rien n\'est écrit');

			[$ePassRefundable, $ePieceRefundable] = $this->createRefundable($invoiced);

			$opened = $this->readPaymentLinks($this->getCreditNotes($ePassRefundable)->first(), $ePieceRefundable);

			$this->assertEquals(array_fill_keys(array_keys($opened), TRUE), $opened, $case.' : témoin, 50 € à rendre, chaque écran ouvre le panneau');
			$this->assertEquals(array_fill_keys(array_keys($opened), FALSE), $this->readPaymentLinks($eSaleCredit, $ePiece), $case.' : rien à rendre, aucun ne l\'ouvre');

		}

	}

	/**
	 * 50 € rendus sur l'avoir, puis les 80 € reçus ramenés à 70 € : 40 € seulement étaient à rendre. Le remboursement déjà
	 * noté se corrige à 45 € au panneau, puis à 40 € par l'API, et ne monte pas à 51 €.
	 */
	public function testNotedLowered(): void {

		foreach(self::PIECES as $case => $invoiced) {

			[$ePass, $ePiece] = $this->createRefundable($invoiced);

			$this->assertSaved($this->postPiecePanel($ePiece, $this->payFirstLine($this->readPanelForm($this->renderPiecePanel($ePiece)), -50.0)), $case.' : décor, 50 € rendus');
			$this->lowerReceived($ePass, 70.0);

			$this->assertEquals([30.0, 10.0, 0.0], $this->readRecord($ePass), $case.' : témoin, la fiche réclame 10 €');

			$html = $this->renderPiecePanel($ePiece);
			$input = $this->readPanelForm($html);

			$this->assertEquals([-50.0, -50.0], $this->readPanelAmounts($html), $case.' : le panneau garde les 50 € notés, sans rien viser de plus');
			$this->assertEquals(self::REFUSAL, $this->readPanelRefusal($this->postPiecePanel($ePiece, $this->payFirstLine($input, -51.0))), $case.' : 51 € se refusent');
			$this->assertSaved($this->postPiecePanel($ePiece, $this->payFirstLine($input, -45.0)), $case.' : 50 € corrigés en 45 €');

			$payments = $this->getApiPayments($ePiece);
			$payments[0]['amountIncludingVat'] = -40.0;

			$this->assertEquals([200, []], $this->patchPiece($ePiece, $payments), $case.' : puis en 40 € par l\'API');
			$this->assertEquals([[[70.0], [-40.0]], [30.0, 0.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], $case.' : 30 € payés pour 30 € dus');

		}

	}

	/**
	 * Un remboursement noté, qui ne laisse rien à rendre, sur un avoir déduit pour le reste et sur un avoir rendu en entier.
	 * Rapproché en banque, il ne se corrige plus et se supprime encore : les écrans ouvrent le panneau, qui le propose. Au
	 * cahier de caisse ou importé en comptabilité, il ne s'y fait plus rien : aucun écran ne l'ouvre, et il se refuse.
	 */
	public function testHeldRefund(): void {

		foreach(self::PIECES as $piece => $invoiced) {

			foreach([
				$piece.', 50 € rendus sur 210 €' => [$this->createRefundable($invoiced), 50.0],
				$piece.', 10 € rendus sur 10 €' => [$this->createRefundableWhole($invoiced), 10.0],
			] as $case => [[$ePass, $ePiece], $refund]) {

				$this->assertSaved($this->postPiecePanel($ePiece, $this->payFirstLine($this->readPanelForm($this->renderPiecePanel($ePiece)), -$refund)), $case.' : décor, le remboursement');

				$eSaleCredit = $this->getCreditNotes($ePass)->first();
				$ePayment = \payment\PaymentTransactionLib::getAll($ePiece)->first();

				$opened = $this->readPaymentLinks($eSaleCredit, $ePiece);
				$closed = array_fill_keys(array_keys($opened), FALSE);

				$this->assertEquals(array_fill_keys(array_keys($opened), TRUE), $opened, $case.' : témoin, le remboursement se corrige, chaque écran ouvre le panneau');

				foreach(['au cahier de caisse' => 'locked', 'importé en comptabilité' => 'closed'] as $holder => $property) {

					// Sans build() : la caisse et la comptabilité posent ces propriétés, que le formulaire n'écrit pas
					\payment\Payment::model()->update($ePayment, [$property => TRUE]);

					$this->assertEquals($closed, $this->readPaymentLinks($eSaleCredit, $ePiece), $case.', '.$holder.' : aucun écran n\'ouvre le panneau');
					$this->assertEquals($this->getNothingLeft($ePiece), $this->readPanelRefusal($this->openPiecePanel($ePiece)), $case.', '.$holder.' : il se refuse');

					// Sans build() : la même raison
					\payment\Payment::model()->update($ePayment, [$property => FALSE]);

				}

				// Sans build() : le rapprochement bancaire fige le règlement, que le formulaire n'écrit pas
				\payment\Payment::model()->update($ePayment, ['updatable' => FALSE]);

				$this->assertEquals($opened, $this->readPaymentLinks($eSaleCredit, $ePiece), $case.', rapproché en banque : chaque écran ouvre le panneau');
				$this->assertTrue(str_contains($this->renderPiecePanel($ePiece), '"/payment/payment:doDelete" post-id="'.$ePayment['id'].'"'), $case.', rapproché en banque : le panneau propose de le supprimer');

				$action = $this->runOpen(fn() => $this->runPage('payment/payment', 'doDelete', 'POST', ['id' => (string)$ePayment['id']]));

				$this->assertEquals([\ReloadAction::class, []], [$action::class, $this->readElementPayments($ePiece)], $case.', rapproché en banque : il se supprime : '.json_encode($this->describeAction($action)));

			}

		}

	}

	/**
	 * Deux avoirs se partagent 50 € à rendre, 10 € sur celui d'une livraison annulée et 40 € sur les 200 € de la résiliation :
	 * chaque panneau propose sa part. Les 40 € notés sur le second, « Noter le remboursement » rend les 10 € du premier.
	 */
	public function testTwoCreditNotes(): void {

		foreach(self::PIECES as $case => $invoiced) {

			$ePass = $this->subscribeThree();

			$this->addPayment($this->getSale($ePass), 80.0);
			$this->done($ePass, 3);

			if($invoiced) {
				self::createInvoices($ePass['sale']);
			}

			$this->assertTrue($this->cancelDelivery($ePass, self::DELIVERIES), $case.' : décor, une livraison annulée');
			$this->assertCanceled($ePass, 0.0, $case);

			$cSaleCredit = $this->getCreditNotes($ePass);

			$this->assertEquals([[-10.0, -200.0], [30.0, 0.0, 50.0]], [array_values($cSaleCredit->getColumn('priceIncludingVat')), $this->readRecord($ePass)], $case.' : témoin, deux avoirs, 50 € à rendre');

			$ePieceFirst = $this->getPiece($cSaleCredit->first());
			$ePieceLast = $this->getPiece($cSaleCredit->last());

			$html = $this->renderPiecePanel($ePieceLast);

			$this->assertEquals([[-10.0, -10.0], [-40.0, -40.0]], [$this->readPanelAmounts($this->renderPiecePanel($ePieceFirst)), $this->readPanelAmounts($html)], $case.' : chaque panneau propose sa part');

			$input = $this->readPanelForm($html);

			$this->assertEquals(self::REFUSAL, $this->readPanelRefusal($this->postPiecePanel($ePieceLast, $this->payFirstLine($input, -41.0))), $case.' : le second ne rend pas 41 €');
			$this->assertSaved($this->postPiecePanel($ePieceLast, $this->payFirstLine($input, -40.0)), $case.' : ses 40 €');
			$this->assertRefunded($ePass, 10.0, $case);

			$this->assertEquals([[[\payment\Payment::PAID, -10.0]], [[\payment\Payment::PAID, -40.0]]], [$this->readElementPayments($ePieceFirst), $this->readElementPayments($ePieceLast)], $case.' : chaque avoir porte son remboursement');
			$this->assertEquals([30.0, 0.0, 0.0], $this->readRecord($ePass), $case.' : plus rien à rendre');

		}

	}

	/** « Payé » sur la facture de l'avoir de 210 €, un virement attendu : le panneau annonce les 50 € à rendre et le geste les note. */
	public function testPaidOnInvoice(): void {

		[$ePass, $eInvoice] = $this->createRefundable(TRUE);

		$this->awaitTransfer('selling/invoice', [$eInvoice['id']]);

		$this->assertTrue($this->isPaidOffered($eInvoice), 'témoin : la liste des factures propose « Payé »');

		$html = $this->renderPanel('selling/invoice', 'updatePaymentStatusCollection', ['ids' => [(string)$eInvoice['id']]]);

		$this->assertEquals(2, substr_count($html, \util\TextUi::money(-50.0)), 'le total et la ligne annoncent 50 € rendus');

		$form = $this->readPaidForm($eInvoice);

		$this->assertEquals([$eInvoice['id'] => '5000'], $form['amounts'] ?? [], 'le panneau renvoie ce qu\'il annonce');
		$this->assertSaved($this->postPaidForm($eInvoice, $form), '« Payé »');
		$this->assertEquals([[[80.0], [-50.0]], [30.0, 0.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], '50 € notés, plus rien à rendre');

	}

	/**
	 * La facture d'un avoir déduit, qui n'a rien à rendre : son mode se choisit, comme la préparation de la comptabilité le
	 * demande à chaque facture, et « Payé » ne se propose pas. Forgé, il se refuse en nommant l'avoir, sous verrou compris.
	 */
	public function testPaidOnInvoiceNothingLeft(): void {

		[$ePass, $eInvoice] = $this->createDeducted(TRUE);

		$this->awaitTransfer('selling/invoice', [$eInvoice['id']]);

		$awaited = $this->readElementPayments($eInvoice);
		$refusal = $this->getNothingLeft($eInvoice);

		$this->assertEquals([\payment\Payment::NOT_PAID], array_column($awaited, 0), 'témoin : le virement est attendu');
		$this->assertFalse($this->isPaidOffered($eInvoice), 'la liste des factures ne propose pas « Payé »');

		$action = $this->runOpen(fn() => $this->runPage('selling/invoice', 'updatePaymentStatusCollection', 'GET', ['ids' => [(string)$eInvoice['id']]]));

		$this->assertEquals([\FailAction::class, ['Payment::passNothingOwed']], $this->describeAction($action), 'son panneau ne s\'ouvre pas');
		$this->assertEquals($refusal, $this->readPanelRefusal($this->markPaid('selling/invoice', [$eInvoice['id']])), 'l\'envoi se refuse');

		$fw = new \FailWatch();
		\payment\PaymentTransactionLib::updatePaid(\selling\InvoiceLib::getById($eInvoice['id']));

		$this->assertEquals(['Payment::passNothingOwed'], array_column($fw->get(), 1), 'et l\'enregistrement aussi, sous verrou');
		$this->assertEquals([$awaited, [[80.0], []]], [$this->readElementPayments($eInvoice), $this->readAmounts($ePass)], 'aucun remboursement n\'est noté');

	}

	/**
	 * « Payé » sur deux avoirs, dont l'un ne rend plus que 40 € depuis que le panneau en annonçait 50 : le refus le nomme, et
	 * l'autre est noté. Le panneau rouvert note les 40 €.
	 */
	public function testAmountChangedNamed(): void {

		foreach(self::PIECES as $case => $invoiced) {

			[$ePassChanged, $ePieceChanged] = $this->createRefundable($invoiced);
			[$ePass, $ePiece] = $this->createRefundable($invoiced);

			$this->awaitTransfer($this->getPiecePage($ePiece), [$ePieceChanged['id'], $ePiece['id']]);

			$form = $this->readPaidForm($ePieceChanged, $ePiece);

			$this->assertEquals(['5000', '5000'], array_values($form['amounts'] ?? []), $case.' : témoin, le panneau annonce 50 € sur chacun');

			$this->lowerReceived($ePassChanged, 70.0);

			$this->assertEquals($this->getAmountChanged($ePieceChanged), $this->readPanelRefusal($this->postPaidForm($ePiece, $form)), $case.' : le refus nomme l\'avoir dont le montant a changé');
			$this->assertEquals([[[70.0], []], [[80.0], [-50.0]]], [$this->readAmounts($ePassChanged), $this->readAmounts($ePass)], $case.' : rien sur lui, et l\'autre est noté');

			$this->assertSaved($this->postPaidForm($ePieceChanged, $this->readPaidForm($ePieceChanged)), $case.' : le panneau rouvert');
			$this->assertEquals([[70.0], [-40.0]], $this->readAmounts($ePassChanged), $case.' : 40 € notés');

		}

	}

	/**
	 * « Payé » envoyé sans le montant que son panneau annonçait, ou avec un montant illisible : il se refuse en nommant
	 * l'avoir, et rien n'est noté. Le même envoi avec son montant note les 50 €.
	 */
	public function testAmountMissing(): void {

		foreach(self::PIECES as $case => $invoiced) {

			[$ePass, $ePiece] = $this->createRefundable($invoiced);

			$this->awaitTransfer($this->getPiecePage($ePiece), [$ePiece['id']]);

			$form = $this->readPaidForm($ePiece);

			$this->assertEquals([$ePiece['id'] => '5000'], $form['amounts'] ?? [], $case.' : témoin, le panneau annonce 50 €');

			foreach([
				'aucun montant' => [],
				'le montant d\'un autre avoir' => ['amounts' => [(string)($ePiece['id'] + 1) => '5000']],
				'un montant vide' => ['amounts' => [(string)$ePiece['id'] => '']],
				'un montant illisible' => ['amounts' => [(string)$ePiece['id'] => 'cinquante']],
			] as $sent => $amounts) {
				$this->assertEquals($this->getAmountChanged($ePiece), $this->readPanelRefusal($this->postPaidForm($ePiece, ['ids' => $form['ids']] + $amounts)), $case.', '.$sent.' : « Payé » se refuse');
			}

			$this->assertEquals([[80.0], []], $this->readAmounts($ePass), $case.' : rien n\'est noté');

			$this->assertSaved($this->postPaidForm($ePiece, $form), $case.' : avec son montant, « Payé »');
			$this->assertEquals([[80.0], [-50.0]], $this->readAmounts($ePass), $case.' : 50 € notés');

		}

	}

	/**
	 * La part à rendre se juge sur ce que l'abonnement a reçu, que son verrou tient. Lue avant lui, elle laisserait deux
	 * remboursements simultanés noter chacun la même. « Payé », puis le panneau et l'API, lisent les avoirs une fois
	 * l'abonnement verrouillé.
	 */
	public function testJudgedUnderLock(): void {

		foreach(self::PIECES as $case => $invoiced) {

			[$ePassPaid, $ePiecePaid] = $this->createRefundable($invoiced);

			$this->awaitTransfer($this->getPiecePage($ePiecePaid), [$ePiecePaid['id']]);

			$ePiecePaid = $this->getPiece($this->getCreditNotes($ePassPaid)->first());

			$this->assertJudgedUnderLock($ePassPaid, fn() => \payment\PaymentTransactionLib::updatePaid($ePiecePaid, amountSeen: 5000), $case.', « Payé »');

			[$ePass, $ePiece] = $this->createRefundable($invoiced);

			$cPayment = new \Collection([
				new \payment\Payment([
					'method' => $this->getTransfer(),
					'amountIncludingVat' => -50.0,
					'status' => \payment\Payment::PAID,
					'paidAt' => \Clock::date(),
				])
			]);

			// `$state` est ce que le panneau et l'API passent, et eux seuls : sans lui, la part à rendre ne borne rien
			$state = \payment\PaymentTransactionLib::getState($ePiece);

			$this->assertJudgedUnderLock($ePass, fn() => \payment\PaymentTransactionLib::replaceCollection($ePiece, $cPayment, state: $state), $case.', le panneau et l\'API');

		}

	}

	/**
	 * La marque de l'avoir dans les listes. « À rembourser » se chiffre de ce qui reste à rendre quand ce n'est pas l'avoir
	 * entier, avant un premier remboursement comme après, et la recherche du même nom retient la rangée. Plus rien à rendre,
	 * « Remboursé » chiffre ce qui a été rendu, à sa date, en vert. L'avoir ordinaire garde ses deux marques, sans montant, et
	 * la commande que lit le client ses mots.
	 */
	public function testRefundLeftBadge(): void {

		foreach(self::PIECES as $case => $invoiced) {

			[$ePass, $ePiece] = $this->createRefundable($invoiced);
			$eSaleCredit = $this->getCreditNotes($ePass)->first();

			$this->awaitTransfer($this->getPiecePage($ePiece), [$ePiece['id']]);
			$this->assertBadge($eSaleCredit, $ePiece, 'À rembourser', 50.0, TRUE, $case.', 50 € à rendre sur 210 €');

			[$ePass, $ePiece] = $this->createRefundable($invoiced);
			$eSaleCredit = $this->getCreditNotes($ePass)->first();

			$this->assertSaved($this->postPiecePanel($ePiece, $this->payFirstLine($this->readPanelForm($this->renderPiecePanel($ePiece)), -20.0)), $case.' : décor, 20 € rendus');
			$this->assertBadge($eSaleCredit, $ePiece, 'À rembourser', 30.0, TRUE, $case.', 20 € rendus et 30 € à rendre');

			if($invoiced === FALSE) {

				[, $body] = $this->renderView('selling/order', '/commande/{id}', ['id' => (string)$eSaleCredit['id']]);

				$this->assertEquals([TRUE, FALSE], [str_contains($body, 'Remboursé en partie'), str_contains($body, 'À rembourser')], $case.', 20 € rendus et 30 € à rendre : la commande que lit le client garde sa marque');

			}

			$this->assertSaved($this->postPiecePanel($ePiece, $this->addLine($this->readPanelForm($this->renderPiecePanel($ePiece)), -30.0)), $case.' : décor, les 30 € restants');
			$this->assertBadge($eSaleCredit, $ePiece, 'Remboursé', 50.0, FALSE, $case.', 50 € rendus et 160 € déduits', 'badge-success');
			$this->assertTrue(str_contains($this->renderSaleList($eSaleCredit), 'Remboursé le '.\util\DateUi::numeric(\Clock::date())), $case.', 50 € rendus et 160 € déduits : la marque dit la date du remboursement');

			[, $body] = $this->renderView('selling/order', '/commande/{id}', ['id' => (string)$eSaleCredit['id']]);

			$this->assertTrue(str_contains($body, 'et a déduit le reste'), $case.', 50 € rendus et 160 € déduits : la commande que lit le client dit la part déduite');

			[$ePass, $ePiece] = $this->createRefundableWhole($invoiced);

			$this->awaitTransfer($this->getPiecePage($ePiece), [$ePiece['id']]);
			$this->assertBadge($this->getCreditNotes($ePass)->first(), $ePiece, 'À rembourser', NULL, TRUE, $case.', 10 € à rendre sur 10 €');

			$eSaleCredit = $this->createCreditNoteOf($this->createOrdinarySale());
			$ePiece = $invoiced ? $this->createOrdinaryInvoice($eSaleCredit) : $eSaleCredit;

			$this->awaitTransfer($this->getPiecePage($ePiece), [$ePiece['id']]);
			$this->assertBadge($eSaleCredit, $ePiece, 'À rembourser', NULL, TRUE, $case.', un avoir ordinaire de 12 €');

			$this->assertSaved($this->postPiecePanel($ePiece, $this->payFirstLine($this->readPanelForm($this->renderPiecePanel($ePiece)), -5.0)), $case.' : décor, 5 € rendus sur l\'avoir ordinaire');
			$this->assertBadge($eSaleCredit, $ePiece, 'Remboursé en partie', NULL, TRUE, $case.', un avoir ordinaire de 12 €, 5 € rendus');

		}

	}

	/** La page de la facture chiffre ce qui reste à rendre, avant qu'un mode de règlement soit noté comme après un premier remboursement. */
	public function testRecordRefundLeft(): void {

		[, $eInvoice] = $this->createRefundable(TRUE);

		$this->assertRecord($eInvoice, [NULL, -210.0], ['Montant' => -210.0, 'À rembourser' => 50.0], '50 € à rendre sur 210 €, sans mode noté');

		$this->refundPiece($eInvoice, -20.0);
		$this->assertRecord($eInvoice, [-20.0, -190.0], ['Montant' => -210.0, 'À rembourser' => 30.0], '20 € rendus et 30 € à rendre');

	}

	/** Rien à rendre : la page ne chiffre que l'avoir, rendu en partie, déduit en entier ou qui ne sera pas payé. */
	public function testRecordNothingLeft(): void {

		[, $eInvoice] = $this->createRefundable(TRUE);

		$this->refundPiece($eInvoice, -50.0);
		$this->assertRecord($eInvoice, [-50.0, -160.0], ['Montant' => -210.0], '50 € rendus et 160 € déduits');

		[, $eInvoice] = $this->createDeducted(TRUE);

		$this->assertRecord($eInvoice, [NULL, -10.0], ['Montant' => -10.0], 'un avoir de 10 € déduit en entier');

		[, $eInvoice] = $this->createRefundable(TRUE);

		$this->assertSaved($this->runOpen(fn() => $this->runPage('selling/invoice', 'doUpdateNeverPaid', 'POST', ['id' => (string)$eInvoice['id']])), 'décor : « Ne sera pas payée »');
		$this->assertRecord($eInvoice, [NULL, -210.0], ['Montant' => -210.0], 'un avoir qui ne sera pas payé');

	}

	/** La page de la facture d'un avoir ordinaire de 12 € garde le déjà réglé et le net à payer de son PDF. */
	public function testRecordOrdinary(): void {

		$eInvoice = $this->createOrdinaryInvoice($this->createCreditNoteOf($this->createOrdinarySale()));

		$this->assertRecord($eInvoice, [NULL, -12.0], ['Montant' => -12.0], 'rien de rendu');

		$this->refundPiece($eInvoice, -5.0);
		$this->assertRecord($eInvoice, [-5.0, -7.0], ['Montant' => -12.0, 'Déjà réglé' => -5.0, 'Net à payer' => -7.0], '5 € rendus');

	}

	/** Ce qui reste à rendre se lit une fois pour toute la liste, quel que soit le nombre d'avoirs, et pas du tout sans avoir d'abonnement. */
	public function testRefundLeftQueries(): void {

		foreach(self::PIECES as $case => $invoiced) {

			$pieces = array_map(fn() => $this->createRefundable($invoiced)[1], range(1, 3));

			$this->assertTrue($this->countCreditNoteReads($this->getFill(...$pieces)) > 0, $case.' : témoin, la liste lit les avoirs de l\'abonnement');
			$this->assertEquals(count(\Database::capture($this->getFill($pieces[0]))), count(\Database::capture($this->getFill(...$pieces))), $case.' : trois avoirs ne coutent pas plus de requêtes qu\'un seul');

			$eSaleCredit = $this->createCreditNoteOf($this->createOrdinarySale());

			$this->assertEquals(0, $this->countCreditNoteReads($this->getFill($invoiced ? $this->createOrdinaryInvoice($eSaleCredit) : $eSaleCredit)), $case.' : sans avoir d\'abonnement, aucun n\'est lu');

		}

	}

	/** L'avoir d'une vente ordinaire de 12 €, et sa facture : le panneau et « Payé » le rendent en entier, sans lire d'avoir d'abonnement. */
	public function testOrdinaryUnchanged(): void {

		$pieces = [
			'la vente' => $this->createCreditNoteOf($this->createOrdinarySale()),
			'la facture' => $this->createOrdinaryInvoice($this->createCreditNoteOf($this->createOrdinarySale())),
		];

		foreach($pieces as $case => $ePiece) {

			$html = NULL;
			$form = NULL;

			$reads = $this->countCreditNoteReads(function() use($ePiece, &$html) {
				$html = $this->renderPiecePanel($ePiece);
			});

			$this->assertEquals([[-12.0, -12.0], FALSE], [$this->readPanelAmounts($html), $this->saysRefundLeft($html, 12.0)], $case.' : le panneau propose les 12 €, sans titre de plus');

			$this->awaitTransfer($this->getPiecePage($ePiece), [$ePiece['id']]);

			$reads += $this->countCreditNoteReads(function() use($ePiece, &$form) {
				$form = $this->readPaidForm($ePiece);
				$this->assertSaved($this->postPaidForm($ePiece, $form), '« Payé »');
			});

			$this->assertEquals(['ids'], array_keys($form), $case.' : le panneau de « Payé » ne renvoie aucun montant');
			$this->assertEquals([[\payment\Payment::PAID, -12.0]], $this->readElementPayments($ePiece), $case.' : 12 € rendus');
			$this->assertEquals(0, $reads, $case.' : aucun avoir d\'abonnement n\'est lu');

		}

		[, $ePieceCredit] = $this->createRefundable(TRUE);

		$this->assertTrue($this->countCreditNoteReads(fn() => $this->renderPiecePanel($ePieceCredit)) > 0, 'témoin : le panneau d\'un avoir d\'abonnement les lit');

	}

	/**
	 * 240 € reçus en une fois, une livraison faite et une autre annulée : l'avoir de 10 € est à rendre en entier.
	 *
	 * @return array{0: Pass, 1: \Element} Comme `createRefundable()`
	 */
	private function createRefundableWhole(bool $invoiced): array {

		$ePass = $this->subscribeCount(self::PRICE, self::DELIVERIES, 1);

		$this->addPayment($this->getSale($ePass), self::PRICE);
		$this->done($ePass, 1);

		if($invoiced) {
			self::createInvoices($ePass['sale']);
		}

		$this->assertTrue($this->cancelDelivery($ePass, self::DELIVERIES), 'décor : une livraison annulée');
		$this->assertEquals([230.0, 0.0, 10.0], $this->readRecord($ePass), 'témoin : la fiche dit 230 € dus et 10 € à rendre');

		return [$ePass, $this->getPiece($this->getCreditNotes($ePass)->first())];

	}

	// Les 80 € reçus de l'abonnement ramenés à `$amount`, au panneau de sa vente ou de sa facture
	private function lowerReceived(Pass $ePass, float $amount): void {

		$ePiece = $this->getPiece($ePass['sale']);

		$this->assertSaved($this->postPiecePanel($ePiece, $this->payFirstLine($this->readPanelForm($this->renderPiecePanel($ePiece)), $amount)), 'décor : 80 € corrigés en '.$amount.' €');

	}

	private function openPiecePanel(\Element $ePiece): \Action {
		return $this->runOpen(fn() => $this->runPage($this->getPiecePage($ePiece), 'updatePayment', 'GET', ['id' => (string)$ePiece['id']]));
	}

	// Le refus d'un avoir qui n'a rien à rendre
	private function getNothingLeft(\Element $ePiece): array {
		return [['Payment::passNothingOwed', 'Il ne reste rien à rembourser sur l\'avoir '.$this->getPieceName($ePiece).'.']];
	}

	// Le refus d'un avoir dont « Payé » ne reçoit pas le montant à rendre du moment
	private function getAmountChanged(\Element $ePiece): array {
		return [['Pass::refund.changed', 'Le montant à rembourser sur l\'avoir '.$this->getPieceName($ePiece).' a changé entre-temps. Rechargez la page et recommencez.']];
	}

	// `$gesture` note 50 € sur l'avoir, et ne lit les avoirs de l'abonnement qu'une fois celui-ci verrouillé
	private function assertJudgedUnderLock(Pass $ePass, \Closure $gesture, string $case): void {

		$queries = \Database::capture(fn() => $this->runOpen($gesture));

		$lock = $this->findLock($queries, $ePass);
		$read = $this->findQuery($queries, $this->isCreditNoteRead(...));

		$this->assertEquals([[80.0], [-50.0]], $this->readAmounts($ePass), $case.' : témoin, 50 € notés');
		$this->assertTrue($lock !== NULL and $read !== NULL and $lock < $read, $case.' : le verrou de l\'abonnement, rang '.json_encode($lock).', avant la première lecture des avoirs, rang '.json_encode($read));

	}

	// Ce que la page d'une liste lit pour la colonne Règlement, ses pièces déjà chargées
	private function getFill(\Element ...$pieces): \Closure {

		$ids = array_map(fn(\Element $ePiece) => $ePiece['id'], $pieces);

		if($pieces[0] instanceof \selling\Invoice) {
			$cInvoice = \selling\InvoiceLib::getByIds($ids);
			return fn() => \selling\InvoiceLib::fillPaymentStatusShown($cInvoice);
		}

		$cSale = \selling\SaleLib::getByIds($ids);
		return fn() => \selling\SaleLib::fillPaymentStatusShown($cSale);

	}

	/**
	 * La marque de l'avoir dans la liste des ventes, et dans celle des factures quand il en a une : son libellé sans sa date, le
	 * montant qui la suit ou `NULL`, et sa teinte. `$isToRefund` dit si la recherche « À rembourser » retient la rangée.
	 */
	private function assertBadge(\selling\Sale $eSaleCredit, \Element $ePiece, string $label, ?float $amount, bool $isToRefund, string $case, string $tint = 'badge-neutral'): void {

		$getSearch = fn(\Element $e) => new \Search(['ids' => (string)$e['id'], 'paymentStatus' => \selling\SaleLib::SEARCH_TO_REFUND]);

		$lists = [
			'la liste des ventes' => [
				$this->renderSaleList($eSaleCredit),
				'td.sale-item-payment-type',
				\selling\SaleLib::getSalesByStructure($this->eStructure, search: $getSearch($eSaleCredit))->notEmpty()
			]
		];

		if($ePiece instanceof \selling\Invoice) {
			$lists['la liste des factures'] = [
				$this->renderInvoiceList($ePiece),
				'td.invoice-list-payment',
				\selling\InvoiceLib::getByStructure($this->eStructure, search: $getSearch($ePiece))[0]->notEmpty()
			];
		}

		foreach($lists as $list => [$html, $selector, $found]) {

			$badges = [];

			foreach(self::parseRendered($html)->querySelectorAll($selector.' .badge.payment-status') as $badge) {

				$isSplit = $badge->parentElement->classList->contains('badge-split');

				$badges[] = [
					preg_replace('/ le \d.*$/', '', $badge->textContent),
					$isSplit ? $badge->nextElementSibling->textContent : NULL,
					$badge->classList->contains($tint)
				];

			}

			// Au téléphone, la liste des factures rend la marque une seconde fois
			$this->assertEquals([[$label, ($amount === NULL) ? NULL : \util\TextUi::money($amount), TRUE]], array_values(array_unique($badges, SORT_REGULAR)), $case.' : la marque, dans '.$list);
			$this->assertEquals($isToRefund, $found, $case.' : la recherche « À rembourser », dans '.$list);

		}

	}

	/**
	 * Les montants que dit la page de la facture d'un avoir. `$pdf`, le déjà réglé et le net à payer de son PDF, témoigne de ce
	 * qu'elle dirait sans lire l'abonnement.
	 */
	private function assertRecord(\selling\Invoice $eInvoice, array $pdf, array $amounts, string $case): void {

		[$data, $body] = $this->renderView('selling/invoice', '/facture/{id}', ['id' => (string)$eInvoice['id']]);

		$this->assertEquals($pdf, $data->e['paymentAmounts'], $case.' : témoin, les montants du PDF');
		$this->assertEquals($amounts, $this->readInvoiceAmounts($body), $case.' : les montants de la page');

	}

	// Un premier remboursement, noté au panneau de la pièce
	private function refundPiece(\Element $ePiece, float $amount): void {
		$this->assertSaved($this->postPiecePanel($ePiece, $this->payFirstLine($this->readPanelForm($this->renderPiecePanel($ePiece)), $amount)), 'décor : '.$amount.' € notés');
	}

	// Le titre du panneau, que l'état « À rembourser » d'un règlement ne suit d'aucun montant
	private function saysRefundLeft(string $html, float $amount): bool {
		return str_contains($html, 'À rembourser '.\util\TextUi::money($amount));
	}

	// La case de la facture, dans la liste des factures, porte-t-elle « Payé » ?
	private function isPaidOffered(\selling\Invoice $eInvoice): bool {

		$batch = $this->findRendered($this->renderInvoiceList($eInvoice), 'input[name="batch[]"][value="'.$eInvoice['id'].'"]')->getAttribute('data-batch');

		return in_array('accept-pay-payment', explode(' ', $batch ?? ''), TRUE);

	}

	private function renderInvoiceList(\selling\Invoice $eInvoice): string {

		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('selling/index', '/ferme/{id}/factures', 'GET', ['id' => (string)$this->eStructure['id'], 'ids' => (string)$eInvoice['id']])));

		$this->assertEquals([$eInvoice['id']], $data->cInvoice->getIds(), 'témoin : la liste des factures porte la facture');

		return $this->runOpen(fn() => new \selling\InvoiceUi()->getList($data->cInvoice, $data->cPaymentMethod));

	}

	/**
	 * Si chacun des écrans qui montrent l'avoir ouvre son panneau de règlement, celui de sa facture quand il en a une. Le menu
	 * de la synthèse n'ouvre que celui de la vente.
	 *
	 * @return array<string, bool>
	 */
	private function readPaymentLinks(\selling\Sale $eSaleCredit, \Element $ePiece): array {

		$dataSale = $this->getViewData($this->runPageAs('http', 'selling/sale', '/vente/{id}', 'GET', ['id' => (string)$eSaleCredit['id']]));

		$screens = [
			'la liste des ventes' => $this->renderSaleList($eSaleCredit),
			'la page de la vente' => $this->runOpen(fn() => new \selling\SaleUi()->getHeader($dataSale->e).new \selling\SaleUi()->getPresentation($dataSale->e, $dataSale->ccPdf)),
		];

		if($ePiece instanceof \selling\Invoice) {
			$screens += [
				'la liste des factures' => $this->renderInvoiceList($ePiece),
				'la page de la facture' => $this->renderView('selling/invoice', '/facture/{id}', ['id' => (string)$ePiece['id']])[1],
			];
		} else {
			$screens['la synthèse des ventes'] = $this->renderPanel('selling/item', 'summary', ['structure' => (string)$this->eStructure['id'], 'ids' => [(string)$eSaleCredit['id']]]);
		}

		$link = preg_quote($this->getPiecePage($ePiece).':updatePayment?id='.$ePiece['id'], '/');

		return array_map(fn(string $html) => preg_match('/'.$link.'["&]/', $html) === 1, $screens);

	}

}
?>
