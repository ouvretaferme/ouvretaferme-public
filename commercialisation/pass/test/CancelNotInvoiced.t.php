<?php
namespace pass;

/**
 * Résilier un abonnement, ou annuler une de ses livraisons, avant de le facturer : l'avoir est celui de la vente, sans
 * facture d'avoir, et ce que le client a réglé en trop s'y rend. Puis la facture et la facture d'avoir après une livraison
 * annulée, créées l'une après l'autre : la fiche dit les mêmes montants avant, entre les deux et après.
 *
 * Rien de réglé ni de livré, la vente s'annule, sauf quand la comptabilité l'a reprise. Un acompte facturé se rend par son
 * avoir : `Cancel`. Ce que les panneaux annoncent : `Cancel`, `CancelDelivery` et `CancelOverpaid`. Un règlement arrivé
 * pendant que le panneau est ouvert : `RefundAmount`. La liste des ventes : `CreditNoteToRefund`. Les écritures et la TVA :
 * `\preaccounting\PassCreditNoteNotInvoicedTest`, et `\preaccounting\PassCreditNoteAccrualTest` pour la vente déjà
 * entrée en comptabilité.
 *
 * L'offre : 240 € pour vingt-quatre livraisons de 10 € à la demande, à 5,5 %, réglée en trois fois 80 €. `testCancelRounded()`
 * en prend une de 100 €, que ni trois échéances ni trois livraisons ne divisent.
 *
 * Lancement : dev/test package=pass file=CancelNotInvoiced
 */
class CancelNotInvoicedTest extends CreditNoteFixtureTest {

	/**
	 * Aucune facture : la vente reste livrée, son avoir porte les livraisons annulées et leur taxe, et le remboursement s'y
	 * note, au geste sans livraison prise, ensuite sinon. Les règlements reçus restent sur la vente.
	 */
	public function testCancel(): void {

		// Les règlements, les livraisons faites, les annulées avant de résilier ; puis les avoirs et leur taxe, ce que le client
		// doit, ce qu'il lui reste à régler, ce que le geste rend, ce qui reste à rendre
		$cases = [
			'80 € réglés, 3 livrées' => [[80.0], 3, 0, [-210.0], [-10.95], 30.0, 0.0, 0.0, 50.0],
			'rien de réglé, 3 livrées' => [[], 3, 0, [-210.0], [-10.95], 30.0, 30.0, 0.0, 0.0],
			'réglé en entier, 3 livrées' => [[240.0], 3, 0, [-210.0], [-10.95], 30.0, 0.0, 0.0, 210.0],
			'80 € réglés, rien de livré' => [[80.0], 0, 0, [-240.0], [-12.51], 0.0, 0.0, 80.0, 0.0],
			'80 € réglés puis rendus, rien de livré' => [[80.0, -80.0], 0, 0, [-240.0], [-12.51], 0.0, 0.0, 0.0, 0.0],
			'rien de réglé ni de livré, une livraison déjà annulée' => [[], 0, 1, [-10.0, -230.0], [-0.52, -11.99], 0.0, 0.0, 0.0, 0.0],
		];

		foreach($cases as $case => [$payments, $done, $canceled, $credits, $vats, $due, $remaining, $refunded, $overpaid]) {

			$ePass = $this->subscribeThree();

			foreach($payments as $amount) {
				$this->addPayment($this->getSale($ePass), $amount);
			}

			$this->done($ePass, $done);

			for($i = 0; $i < $canceled; $i++) {
				$this->assertTrue($this->cancelDelivery($ePass, self::DELIVERIES - $i), $case.' : décor, une livraison déjà annulée');
			}

			$this->assertCanceled($ePass, $refunded, $case);

			$cSaleCredit = $this->getCreditNotes($ePass);

			$this->assertEquals([\selling\Sale::DELIVERED, $credits, $vats], [
				$this->getSale($ePass)['preparationStatus'],
				array_values($cSaleCredit->getColumn('priceIncludingVat')),
				array_values($cSaleCredit->getColumn('vat')),
			], $case.' : la vente reste livrée, corrigée de ses avoirs');

			$this->assertEquals([NULL, [], []], $this->readInvoices($ePass), $case.' : aucune facture, ni de la vente, ni d\'acompte, ni d\'avoir');
			$this->assertEquals([$due, $remaining, $overpaid], $this->readRecord($ePass), $case.' : la fiche dit le dû, le reste à régler et ce qui est à rendre');
			$this->assertEquals([$payments, ($refunded > 0.0) ? [-$refunded] : []], $this->readAmounts($ePass), $case.' : les règlements sur la vente, le remboursement sur l\'avoir');

			$credited = $this->getDeliveries($ePass)->find(fn(Delivery $eDelivery) => $eDelivery['status'] === Delivery::CANCELED and $eDelivery['creditNote']->is($cSaleCredit->last()));
			$this->assertEquals(self::DELIVERIES - $done - $canceled, $credited->count(), $case.' : les livraisons annulées citent leur avoir');

			if($overpaid > 0.0) {

				$this->assertRefunded($ePass, $overpaid, $case);

				$this->assertEquals([$due, 0.0, 0.0], $this->readRecord($ePass), $case.' : remboursé, plus rien à rendre ni à régler');
				$this->assertEquals([$payments, [-$overpaid]], $this->readAmounts($ePass), $case.' : le remboursement est sur l\'avoir');

			}

		}

	}

	/**
	 * Rien de réglé ni de livré, et la vente déjà entrée en comptabilité : elle reste, corrigée d'un avoir de tout son prix,
	 * que le panneau annonce. Annulée, la créance de ses écritures ne se solderait par aucune pièce.
	 */
	public function testCancelAccounted(): void {

		$ePass = $this->subscribeThree();

		// Sans le journal : l'empreinte que pose l'import en comptabilité
		\selling\Sale::model()->update($ePass['sale'], ['accountingHash' => 'zztest'.uniqid()]);

		$html = $this->renderPanel('pass/pass', 'cancel', ['id' => (string)$ePass['id']]);

		$this->assertEquals([TRUE, FALSE, FALSE], [
			str_contains($html, p("<b>Un avoir de {amount}</b>, le prix de cette livraison, est créé.", "<b>Un avoir de {amount}</b>, le prix de ces livraisons, est créé.", self::DELIVERIES, ['amount' => \util\TextUi::money(240.0)])),
			str_contains($html, s("La vente de l'abonnement est annulée.")),
			str_contains($html, 'name="method"'),
		], 'le panneau annonce l\'avoir, ni vente annulée ni remboursement à noter');

		$this->assertCanceled($ePass, 0.0, 'la vente en comptabilité');

		$this->assertEquals([\selling\Sale::DELIVERED, [-240.0]], [
			$this->getSale($ePass)['preparationStatus'],
			array_values($this->getCreditNotes($ePass)->getColumn('priceIncludingVat')),
		], 'la vente reste livrée, corrigée de l\'avoir');

		$this->assertEquals([NULL, [], []], $this->readInvoices($ePass), 'sans facture');
		$this->assertEquals([[0.0, 0.0, 0.0], [[], []]], [$this->readRecord($ePass), $this->readAmounts($ePass)], 'rien n\'est dû, à régler ni à rendre, et aucun règlement n\'est noté');

	}

	/**
	 * 100 € en trois échéances, 33,33 €, 33,33 € et 33,34 €. Résilié, le dû, l'avoir, l'échéancier et le panneau de la vente
	 * se répondent au centime, que la dernière échéance parte entière ou se réduise, et rien ne reste d'un arrondi.
	 */
	public function testCancelRounded(): void {

		// Les livraisons de l'offre, le réglé, les livraisons faites ; puis l'avoir, le dû, le reste, ce qui est à rendre,
		// l'échéancier, et ce que le panneau propose et attend quand il reste à régler
		$cases = [
			'cinq livraisons, 33,33 € réglés, 2 livrées' => [5, 33.33, 2, -60.0, 40.0, 6.67, 0.0, [[33.33, TRUE], [6.67, FALSE]], [6.67, 40.0]],
			'cinq livraisons, 33,33 € réglés, 4 livrées' => [5, 33.33, 4, -20.0, 80.0, 46.67, 0.0, [[33.33, TRUE], [33.33, FALSE], [13.34, FALSE]], [33.33, 80.0]],
			'cinq livraisons, 66,66 € réglés, 3 livrées' => [5, 66.66, 3, -40.0, 60.0, 0.0, 6.66, [[33.33, TRUE], [33.33, TRUE]], NULL],
			'trois livraisons, 33,33 € réglés, 1 livrée' => [3, 33.33, 1, -66.67, 33.33, 0.0, 0.0, [[33.33, TRUE]], NULL],
			'trois livraisons, 33,33 € réglés, 2 livrées' => [3, 33.33, 2, -33.34, 66.66, 33.33, 0.0, [[33.33, TRUE], [33.33, FALSE]], [33.33, 66.66]],
			'trois livraisons, 100 € réglés, 2 livrées' => [3, 100.0, 2, -33.34, 66.66, 0.0, 33.34, [[33.33, TRUE], [33.33, TRUE], [33.34, TRUE]], NULL],
		];

		foreach($cases as $case => [$deliveries, $paid, $done, $credit, $due, $remaining, $overpaid, $schedule, $panel]) {

			$ePass = $this->subscribeCount(100.0, $deliveries, 3);

			$this->assertEquals([33.33, 33.33, 33.34], $this->readPaymentsWritten($ePass), $case.' : témoin, les trois échéances');

			$this->addPayment($this->getSale($ePass), $paid);
			$this->done($ePass, $done);
			$this->assertCanceled($ePass, 0.0, $case);

			$this->assertEquals([$credit], array_values($this->getCreditNotes($ePass)->getColumn('priceIncludingVat')), $case.' : l\'avoir');
			$this->assertEquals([$due, $remaining, $overpaid], $this->readRecord($ePass), $case.' : la fiche');
			$this->assertEquals($schedule, $this->readPayments($ePass), $case.' : l\'échéancier');

			if($panel !== NULL) {
				$this->assertEquals($panel, $this->readNoted($ePass), $case.' : le panneau de la vente');
			}

			if($overpaid > 0.0) {

				$this->assertRefunded($ePass, $overpaid, $case);
				$this->assertEquals([$due, 0.0, 0.0], $this->readRecord($ePass), $case.' : remboursé, plus rien à rendre ni à régler');

			}

		}

	}

	/**
	 * Une livraison annulée, puis la facture au prix de l'abonnement et la facture d'avoir, du même jour. Rien ne change de ce
	 * que doit le client ni de ses règlements, un remboursement déjà importé compris. La facture d'avoir cite celle qu'elle
	 * corrige, et un second envoi est refusé.
	 */
	public function testInvoiceAfterCreditNote(): void {

		// Le réglé avant l'annulation, ce qui se note après elle, un remboursement ou un règlement, les livraisons faites ; puis
		// ce qu'il reste à régler et l'état de la facture, qui se lit sans ses avoirs
		$cases = [
			'réglé en entier, 10 € rendus' => [240.0, -10.0, 0, 0.0, \selling\Invoice::PAID],
			'80 € réglés, puis les 150 € restants' => [80.0, 150.0, 0, 0.0, \selling\Invoice::PARTIAL_PAID],
			'80 € réglés, une livraison faite' => [80.0, 0.0, 1, 150.0, \selling\Invoice::PARTIAL_PAID],
		];

		foreach($cases as $case => [$paid, $noted, $done, $remaining, $paymentStatus]) {

			$ePass = $this->subscribeThree();
			$isSettled = ($remaining === 0.0);

			$this->addPayment($this->getSale($ePass), $paid);
			$this->done($ePass, $done);
			$this->assertTrue($this->cancelDelivery($ePass, self::DELIVERIES), $case.' : décor, une livraison annulée');

			if($noted > 0.0) {
				$this->addPayment($this->getSale($ePass), $noted);
			} else if($noted < 0.0) {

				$this->assertRefunded($ePass, -$noted, $case);

				$cSaleCredit = $this->getCreditNotes($ePass);

				// Sans le journal : l'empreinte que pose l'import en comptabilité
				\payment\Payment::model()
					->whereSale('IN', $cSaleCredit)
					->update(['accountingHash' => 'zztest'.uniqid()]);

			}

			$dueLast = PaymentLib::getByPass($ePass)->last()['dueAt'];
			$this->assertDecorPresent($dueLast > \Clock::date(), $case.' : une dernière échéance à venir');

			$paymentsBefore = $this->readPaymentsOn($ePass);

			$this->assertEquals(($noted === 0.0) ? [$paid] : [$paid, $noted], array_column($paymentsBefore, 2), $case.' : les règlements, avant');
			$this->assertEquals($noted < 0.0, array_filter(array_column($paymentsBefore, 4)) !== [], $case.' : le remboursement porte sa marque d\'import');

			$this->assertEquals([230.0, $remaining, 0.0], $this->readRecord($ePass), $case.' : la fiche, avant');

			$dueAt = $this->getViewData($this->openInvoice($ePass['sale']))->e['passDueDate'];

			$this->assertEquals($isSettled ? \Clock::date() : $dueLast, $dueAt, $case.' : l\'écran propose la dernière échéance, ou le jour même quand rien ne reste à régler');

			$eInvoice = $this->assertInvoiced($ePass['sale'], $case.' : la facture créée', ['dueDate' => $dueAt]);

			$this->assertEquals([230.0, $remaining, 0.0], $this->readRecord($ePass), $case.' : la fiche dit les mêmes montants, la facture d\'avoir encore à créer');

			$eInvoiceCredit = $this->assertInvoiced($this->getCreditNotes($ePass)->first(), $case.' : la facture d\'avoir créée');

			$this->assertEquals([
				[240.0, 12.51, \Clock::date(), $dueAt, $paymentStatus],
				[-10.0, -0.52, \Clock::date(), NULL],
			], [
				array_values($eInvoice->extracts(['priceIncludingVat', 'vat', 'date', 'dueDate', 'paymentStatus'])),
				array_values($eInvoiceCredit->extracts(['priceIncludingVat', 'vat', 'date', 'dueDate'])),
			], $case.' : la facture au prix de l\'abonnement, sa facture d\'avoir du même jour, sans échéance');

			$this->assertEquals([230.0, $remaining, 0.0], $this->readRecord($ePass), $case.' : la fiche dit les mêmes montants, après');
			$this->assertEquals($paymentsBefore, $this->readPaymentsOn($ePass), $case.' : les mêmes règlements, avec leur marque d\'import');

			$this->assertTrue($eInvoice['number'] !== NULL, $case.' : la facture a son numéro');
			$this->assertEquals([$eInvoice['number']], array_values(\selling\InvoiceLib::getCorrectedByCreditNote($eInvoiceCredit)->getColumn('number')), $case.' : que cite la facture d\'avoir');

			$this->assertEquals([\FailAction::class, ['Invoice::sales.accepted']], $this->describeAction($this->postInvoice($ePass['sale'])), $case.' : un second envoi est refusé');

		}

	}

	/**
	 * La facture d'avoir attend celle de l'abonnement, mais l'argent dû au client n'attend aucune des deux : chaque voie le
	 * rend sans elles. Le remboursement que « Résilier » note lui-même est dans `testCancel()`, le recrédit de la cagnotte dans
	 * `WalletUndoCancel`, et Stripe ne rembourse pas l'avoir d'un abonnement (`\selling\Sale::acceptCreditNote()`).
	 */
	public function testRefundBeforeInvoice(): void {

		$ways = [
			'« Noter le remboursement » de la fiche' => fn(Pass $ePass, \selling\Sale $eSaleCredit) => $this->assertRefunded($ePass, 50.0, 'la fiche'),
			'le panneau de l\'avoir' => fn(Pass $ePass, \selling\Sale $eSaleCredit) => $this->assertSaved($this->postPiecePanel($eSaleCredit, $this->payFirstLine($this->readPanelForm($this->renderPiecePanel($eSaleCredit)), -50.0)), 'le panneau de l\'avoir'),
			'l\'API' => fn(Pass $ePass, \selling\Sale $eSaleCredit) => $this->assertEquals([200, []], $this->patchPiece($eSaleCredit, [$this->getApiPayment(-50.0)]), 'l\'API'),
			'« Payé » sur l\'avoir' => function(Pass $ePass, \selling\Sale $eSaleCredit): void {
				$this->awaitTransfer($this->getPiecePage($eSaleCredit), [$eSaleCredit['id']]);
				$this->assertSaved($this->postPaidForm($eSaleCredit, $this->readPaidForm($eSaleCredit)), '« Payé » sur l\'avoir');
			},
		];

		foreach($ways as $case => $refund) {

			[$ePass, $eSaleCredit] = $this->createRefundable(invoiced: FALSE);

			$this->assertEquals([\FailAction::class, ['Invoice::sales.passNotInvoiced']], $this->describeAction($this->postInvoice($eSaleCredit)), $case.' : témoin, la facture d\'avoir attend celle de l\'abonnement');

			$refund($ePass, $eSaleCredit);

			$this->assertEquals([[[80.0], [-50.0]], [30.0, 0.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], $case.' : les 50 € sont rendus');
			$this->assertEquals([NULL, [], []], $this->readInvoices($ePass), $case.' : sans aucune facture');

		}

	}

	/** Un remboursement ne se date pas d'avant l'avoir qui le fonde, avec ou sans facture. */
	public function testRefundBeforeCreditNote(): void {

		$ePass = $this->subscribeThree();
		$this->addPayment($this->getSale($ePass), 80.0);

		$this->setClock(date('Y-m-d', strtotime(\Clock::date().' + 10 days')).' 10:00:00');

		$this->done($ePass, 3);
		$this->assertCanceled($ePass, 0.0, 'décor');

		$dateBefore = date('Y-m-d', strtotime(\Clock::date().' - 1 day'));

		$this->assertEquals([\FailAction::class, ['Pass::refund.creditNote']], $this->describeAction($this->refund($ePass, 50.0, $dateBefore)), 'la veille de l\'avoir');
		$this->assertEquals([[80.0], []], $this->readAmounts($ePass), 'rien n\'est écrit');

		$this->assertRefunded($ePass, 50.0, 'le jour de l\'avoir');

	}

	/**
	 * Les parts d'un avoir sans facture, rendue, à rendre et déduite. Un tableau daté, celui des créances et des avances
	 * d'une clôture, ne compte que les avoirs facturés à cette date et ne le lit pas.
	 */
	public function testCreditNoteParts(): void {

		$ePass = $this->subscribeThree();

		$this->addPayment($this->getSale($ePass), 80.0);
		$this->done($ePass, 3);
		$this->assertCanceled($ePass, 0.0, 'décor');

		$eSaleCredit = $this->getCreditNotes($ePass)->first();

		foreach(['à rendre' => [50.0, 0.0], 'rendu' => [0.0, 50.0]] as $case => [$refund, $refunded]) {

			if($refunded > 0.0) {
				$this->assertRefunded($ePass, $refunded, $case);
			}

			$this->assertEquals([$eSaleCredit['id'] => ['refund' => $refund, 'refunded' => $refunded, 'deducted' => 160.0]], PaymentLib::getCreditNotesParts(new \Collection([$eSaleCredit])), $case.' : ses parts, sans date');
			$this->assertEquals([], PaymentLib::getCreditNotesParts(new \Collection([$eSaleCredit]), \Clock::date()), $case.' : aucune à une date');

		}

	}

	/**
	 * Le montant de la facture de la souscription, NULL sans elle, de ses factures et avoirs d'acompte, et de ses factures
	 * d'avoir.
	 *
	 * @return array{0: ?float, 1: list<float>, 2: list<float>}
	 */
	private function readInvoices(Pass $ePass): array {

		$getPrices = fn(\selling\InvoiceModel $mInvoice): array => array_values($mInvoice
			->select(['id', 'priceIncludingVat'])
			->sort(['id' => SORT_ASC])
			->getCollection()
			->getColumn('priceIncludingVat'));

		$credits = array_filter($this->getCreditNotes($ePass)->getColumnCollection('invoice')->getIds());

		return [
			$this->getSale($ePass)['invoice']->empty() ? NULL : \selling\InvoiceLib::getById($this->getSale($ePass)['invoice']['id'])['priceIncludingVat'],
			$getPrices(\selling\Invoice::model()->whereDepositSale($ePass['sale'])),
			($credits === []) ? [] : $getPrices(\selling\Invoice::model()->whereId('IN', $credits)),
		];

	}

}
?>
