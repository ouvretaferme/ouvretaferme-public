<?php
namespace pass;

require_once __DIR__.'/../../payment/test/PartnerProviderFixture.php';

/**
 * Ce que l'échéancier demande encore d'un abonnement résilié, ou qui a sa facture finale ou un avoir
 * (`PaymentLib::fill()`) : jamais plus que ce que sa fiche dit rester dû, ni moins. La base garde les échéances telles que
 * la dernière troncature les a écrites, et un règlement négatif, un remboursement noté sur un avoir ou un encaissement de
 * prestataire arrivé après coup changent ce qui est dû sans les toucher. La fiche, la commande du client, le panneau de
 * règlement, l'e-mail du jour, la relance et la console lisent le même échéancier. Le débit de la carte : `CardDebit`.
 *
 * Ce que le panneau propose se note (`PaymentLib::getPaidAmountAccepted()`) : les échéances se couvrent par le reçu, avant
 * ce que les avoirs ont rendu.
 *
 * Le panneau du lien de paiement (`payment/link:create`) dit le même reste, que le lien ne dépasse pas, et propose
 * l'échéance suivante. Le prestataire des liens est celui des tests (`payment\PartnerProviderFixture`), posé par les
 * méthodes qui en ont besoin. « Payé », depuis la liste des factures, annonce et note le même reste, et se refuse quand il
 * n'y en a plus. La facture finale réclame ce reste elle aussi (`\selling\InvoiceLib::getOwed()`), à chaque état du décor.
 *
 * L'offre : 30 € pour six livraisons à la demande, 5 € par livraison, en trois échéances de 10 €.
 *
 * Lancement : dev/test package=pass file=PaymentLeft
 */
class PaymentLeftTest extends PassFixtureTest {

	public function tearDown(): void {

		$this->assertEquals([], \payment\PartnerProviderFixture::getRefused(), 'le test n\'appelle le prestataire que pour ce qu\'il sait faire sans lui');

		\payment\PartnerProviderFixture::uninstall();
		\payment\PartnerLib::clearCache();

		parent::tearDown();

	}

	/**
	 * En cours, 30 € réglés, trois livraisons annulées puis 10 € repris sur la finale : 20 € réglés pour 15 € dus. La 3e
	 * échéance, que plus aucun règlement ne couvre, n'est pas à régler, ni avant ni après le remboursement des 5 € en trop.
	 */
	public function testWithdrawn(): void {

		$ePass = $this->createWithdrawn();

		$this->assertEquals([10.0, 10.0, 10.0], $this->readPaymentsWritten($ePass), 'témoin : la base garde les trois échéances');
		$this->assertEquals([Pass::ACTIVE, 5.0], [PassLib::getById($ePass['id'])['status'], $this->getRecordData($ePass)['overpaid']], 'témoin : en cours, 5 € en trop');

		$this->checkLeft($ePass, 0.0, [[10.0, TRUE], [10.0, TRUE]], '10 € repris');
		$this->assertEquals(NULL, PaymentLib::getNext(\selling\SaleLib::getById($ePass['sale']['id'])), 'aucun montant à proposer au règlement');

		$this->refund($ePass, 5.0);

		$this->checkLeft($ePass, 0.0, [[10.0, TRUE], [10.0, TRUE]], 'le trop-perçu rendu');

	}

	/** Au jour de la 3e échéance, l'e-mail part à l'abonné qui la doit encore, pas à celui qui a 5 € à recevoir. */
	public function testWithdrawnEmail(): void {

		$ePass = $this->createWithdrawn();
		$ePassOwed = $this->createRefunded();

		$this->setClock($this->getLastPayment($ePass)['dueAt'].' 08:00:00');

		$this->runOpen(fn() => PaymentLib::emailDue());

		$this->assertDiffer(NULL, $this->getLastPayment($ePassOwed)['emailedAt'], 'témoin : la 3e échéance encore due reçoit son e-mail');
		$this->assertEquals(NULL, $this->getLastPayment($ePass)['emailedAt'], 'aucun e-mail pour une échéance qui n\'est plus due');

	}

	/**
	 * Sans facture, l'échéance se relance elle-même. Le lendemain de la 3e, une fiche restée ouverte la relance encore : elle
	 * part à l'abonné qui doit 5 €, et se refuse à celui qui a 5 € à recevoir.
	 */
	public function testWithdrawnReminder(): void {

		$ePass = $this->createWithdrawnNotInvoiced(3);
		$ePassOwed = $this->createWithdrawnNotInvoiced(1);

		$this->assertEquals([10.0, 10.0, 10.0], $this->readPaymentsWritten($ePass), 'témoin : la base garde la 3e échéance');

		$this->setClock(date('Y-m-d', strtotime($this->getLastPayment($ePass)['dueAt'].' + 1 day')).' 12:00:00');

		$action = $this->remind($ePassOwed);

		$this->assertTrue($action instanceof \ReloadAction, 'témoin : la 3e échéance encore due se relance : '.json_encode($this->describeAction($action)));
		$this->assertEquals(\Clock::date(), $this->getLastPayment($ePassOwed)['remindedAt'], 'témoin : la relance est datée');

		$action = $this->remind($ePass);

		$this->assertTrue($action instanceof \FailAction, 'la relance se refuse : '.get_class($action));
		$this->assertTrue($action instanceof \FailAction and $action->getFailWatch()->has('Payment::noReminder'), 'comme pour une échéance réglée');
		$this->assertEquals(NULL, $this->getLastPayment($ePass)['remindedAt'], 'rien n\'est réservé');

	}

	/**
	 * En cours, 30 € réglés, deux livraisons annulées, leurs 10 € rendus sur l'avoir puis 10 € repris sur la finale : les
	 * 20 € reçus comptent les 10 € rendus, et il doit encore 10 €. Une 3e livraison annulée ensuite ramène l'échéance à
	 * 5 €, en base aussi, et les règlements de la finale doivent atteindre 25 € : les 20 € qu'elle porte et ces 5 €.
	 */
	public function testRefunded(): void {

		$ePass = $this->createRefunded();

		$this->checkLeft($ePass, 10.0, [[10.0, TRUE], [10.0, TRUE], [10.0, FALSE]], '10 € rendus et 10 € repris');
		$this->assertEquals([3, 10.0], $this->readPanel($ePass), 'le panneau de la finale propose la 3e échéance entière');
		$this->checkFinalPage($ePass, [s("Montant") => 30.0, s("Déjà réglé") => 20.0, s("Net à payer") => 10.0], 0.0, 'les 10 € de l\'avoir rendus au client');

		$this->cancelDelivery($ePass, 4);

		$this->assertEquals([10.0, 10.0, 5.0], $this->readPaymentsWritten($ePass), 'la 3e livraison annulée réduit la 3e échéance sans la retirer');
		$this->checkLeft($ePass, 5.0, [[10.0, TRUE], [10.0, TRUE], [5.0, FALSE]], 'une 3e livraison annulée');
		$this->assertEquals([3, 5.0], $this->readPanel($ePass), 'le panneau de la finale propose les 5 € dus');
		$this->checkFinalPage($ePass, [s("Montant") => 30.0, s("Déjà réglé") => 20.0, s("À régler") => 5.0], 5.0, '15 € d\'avoirs, dont 10 € rendus au client');

		$html = $this->renderPanel('selling/invoice', 'updatePayment', ['id' => (string)$this->getFinal($ePass)['id'], 'new' => '1']);

		$this->assertEquals(25.0, $this->readPanelAmounts($html)[1], 'son total vise 25 €, et non les 30 € de la facture');
		$this->assertTrue(str_contains($html, s("À régler {value}", \util\TextUi::money(5.0))), 'et son titre dit les 5 € à régler, comme la page');

	}

	/** Toutes les échéances passées, le reste dû de la console (`PaymentLib::fillLate()`) est la somme que l'échéancier réclame. */
	public function testLate(): void {

		$ePass = $this->createRefunded();
		$ePassReduced = $this->createRefunded();
		$this->cancelDelivery($ePassReduced, 4);
		$ePassCanceled = $this->createCanceledWithdrawn();

		$this->setClock(date('Y-m-d H:i:s', strtotime(\Clock::datetime().' + 100 days')));

		foreach([
			[$ePass, 10.0, 'deux livraisons annulées'],
			[$ePassReduced, 5.0, 'trois livraisons annulées'],
			[$ePassCanceled, 5.0, 'résilié, 10 € repris'],
		] as [$ePassLate, $left, $case]) {
			$ePassRecord = $this->getRecordData($ePassLate);
			$this->assertEquals([$left, $left], [$ePassRecord['paymentLeft'], $ePassRecord['owed']], $case.' : l\'échéancier de la fiche, puis le reste dû de la console');
		}

	}

	/** Le même abonnement, résilié après la 3e livraison : le panneau annonce l'échéance que la résiliation réduit, à 5 € et non retirée. */
	public function testRefundedCancel(): void {

		$ePass = $this->createRefunded();
		$eDelivery = $this->getDelivery($ePass, 3);

		$data = $this->getViewData($this->runPageAs('http', 'pass/pass', 'cancel', 'GET', ['id' => (string)$ePass['id']]));

		if($this->assertDecorPresent($data->e['cCancelEnd']->offsetExists($eDelivery['id']), 'le panneau propose la 3e livraison comme dernière prise') === FALSE) {
			return;
		}

		$effects = $data->e['cCancelEnd'][$eDelivery['id']]['effects'];

		$this->assertEquals([[3], 5.0, TRUE], [$effects['cPaymentRemoved']->getColumn('position'), $effects['paymentsRemoved'], $effects['paymentsReduced']], 'le panneau annonce la 3e échéance réduite de 5 €');

		$this->cancelAfter($ePass, 3);

		$this->assertEquals([10.0, 10.0, 5.0], $this->readPaymentsWritten($ePass), 'la résiliation écrit ce que le panneau annonçait');

	}

	/** Résilié après trois livraisons faites, 10 € réglés : il doit 5 €, et la 2e échéance les demande. */
	public function testCanceledOwed(): void {

		$ePass = $this->subscribeCount($this->getPaid(\Clock::date()));

		$this->doneDeliveries($ePass, 3);
		$this->cancelAfter($ePass, 3);

		$this->assertEquals([10.0, 5.0], $this->readPaymentsWritten($ePass), 'la résiliation ramène l\'échéancier aux 15 € des livraisons faites');
		$this->checkLeft($ePass, 5.0, [[10.0, TRUE], [5.0, FALSE]], 'résilié');

	}

	/**
	 * Le même avec 20 € réglés, dont 10 € repris ensuite sur la finale : la base garde deux échéances de 10 €, et le panneau
	 * de la finale propose les 5 € encore dus. Le client les règle, la 2e échéance est réglée.
	 */
	public function testCanceledWithdrawn(): void {

		$ePass = $this->createCanceledWithdrawn();

		$this->assertEquals([10.0, 10.0], $this->readPaymentsWritten($ePass), 'témoin : la base garde deux échéances de 10 €');
		$this->checkLeft($ePass, 5.0, [[10.0, TRUE], [5.0, FALSE]], 'résilié, 10 € repris');
		$this->assertEquals([2, 5.0], $this->readPanel($ePass), 'le panneau de la finale propose les 5 € dus');

		$this->pay($this->getFinal($ePass), 5.0);

		$this->checkLeft($ePass, 0.0, [[10.0, TRUE], [5.0, TRUE]], 'les 5 € réglés');

	}

	/**
	 * 30 € réglés, résilié après la 4e livraison, les quatre faites, 10 € repris sur la finale : il a réglé les 20 € dus. La
	 * 4e livraison remise à livrer, l'abonnement court de nouveau et la 3e échéance ne revient pas.
	 */
	public function testReopened(): void {

		$ePass = $this->subscribeCount();
		$this->pay(\selling\SaleLib::getById($ePass['sale']['id']), 30.0);

		$this->doneDeliveries($ePass, 2);

		// Seule une livraison marquée après la résiliation, à la seconde, se remet à livrer (`Delivery::acceptUndoCanceled()`)
		$this->setClock(\Clock::datetime());
		$this->cancelAfter($ePass, 4);
		$this->setClock(date('Y-m-d H:i:s', \Clock::shift('+1 minute')));

		$this->doneDeliveries($ePass, 4);
		$this->pay($this->getFinal($ePass), -10.0);

		$this->assertEquals(Pass::CANCELED, PassLib::getById($ePass['id'])['status'], 'témoin : la 4e faite, il est résilié');
		$this->checkLeft($ePass, 0.0, [[10.0, TRUE], [10.0, TRUE]], 'résilié');

		$this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', 'doUndo', 'POST', ['id' => (string)$this->getDelivery($ePass, 4)['id']])));

		$this->assertEquals(Pass::ACTIVE, PassLib::getById($ePass['id'])['status'], 'témoin : la 4e remise à livrer, il court de nouveau');
		$this->assertEquals([10.0, 10.0, 10.0], $this->readPaymentsWritten($ePass), 'témoin : la base garde les trois échéances');
		$this->checkLeft($ePass, 0.0, [[10.0, TRUE], [10.0, TRUE]], 'remis en cours');

	}

	/**
	 * 30 € réglés et une livraison annulée : les trois échéances, réglées, le restent quand le trop-perçu est rendu, qu'un
	 * prestataire ait encaissé 5 € de plus ou que l'abonnement soit terminé.
	 */
	public function testSettled(): void {

		$cases = [
			'en cours' => [0.0, 0, 5.0, Pass::ACTIVE],
			'en cours, 5 € encaissés en plus' => [5.0, 0, 10.0, Pass::ACTIVE],
			'terminé' => [0.0, 5, 5.0, Pass::CLOSED],
		];

		foreach($cases as $case => [$collected, $done, $overpaid, $status]) {

			$ePass = $this->createRunning(1);

			if($collected > 0.0) {
				$this->pay($this->getFinal($ePass), $collected, collected: TRUE);
			}

			$this->doneDeliveries($ePass, $done);

			$this->assertEquals($status, PassLib::getById($ePass['id'])['status'], $case.' : témoin, son état');
			$this->checkLeft($ePass, 0.0, [[10.0, TRUE], [10.0, TRUE], [10.0, TRUE]], $case.', avant le remboursement');

			$this->refund($ePass, $overpaid);

			$this->checkLeft($ePass, 0.0, [[10.0, TRUE], [10.0, TRUE], [10.0, TRUE]], $case.', le trop-perçu rendu');
			$this->assertEquals([10.0, 10.0, 10.0], $this->readPaymentsWritten($ePass), $case.' : la base garde les trois échéances');

		}

	}

	/**
	 * 30 € réglés, résilié après deux livraisons faites, puis 10 € qu'un prestataire encaisse après coup : 20 € rendus sur
	 * l'avoir et 10 € sur la finale, les trois échéances restent réglées.
	 */
	public function testCanceledCollected(): void {

		$ePass = $this->subscribeCount();
		$this->pay(\selling\SaleLib::getById($ePass['sale']['id']), 30.0);

		$this->doneDeliveries($ePass, 2);
		$this->cancelAfter($ePass, 2);
		$this->pay($this->getFinal($ePass), 10.0, collected: TRUE);

		$this->refund($ePass, 30.0);

		$this->checkLeft($ePass, 0.0, [[10.0, TRUE], [10.0, TRUE], [10.0, TRUE]], 'le trop-perçu rendu');

	}

	/**
	 * 30 € réglés, une livraison annulée et ses 5 € rendus : reçus, 10 € et 20 € tombent sur une échéance, 15 € entre deux.
	 * À 15 € reçus en base, le panneau propose les 5 € qui manquent à la 2e échéance, et ils se notent.
	 */
	public function testPaidAmountRefunded(): void {

		$ePass = $this->createRunning(1);
		$this->refund($ePass, 5.0);

		$this->assertEquals([TRUE, FALSE, TRUE, TRUE], $this->readAccepted($ePass, [10.0, 15.0, 20.0, 30.0]), 'une ou deux échéances, jamais entre deux, et la finale soldée');

		// Le reçu tombé entre deux échéances, comme un règlement noté sous l'ancienne règle : `collected` saute la garde
		$this->pay($this->getFinal($ePass), -15.0, collected: TRUE);

		$this->checkLeft($ePass, 15.0, [[10.0, TRUE], [10.0, FALSE], [10.0, FALSE]], '15 € repris');
		$this->assertEquals([2, 5.0], $this->readPanel($ePass), 'le panneau propose ce qui manque à la 2e échéance');

		$this->pay($this->getFinal($ePass), 5.0);

		$this->checkLeft($ePass, 10.0, [[10.0, TRUE], [10.0, TRUE], [10.0, FALSE]], 'les 5 € proposés sont notés');

	}

	/** Trois livraisons annulées et leurs 15 € rendus : un reçu sous ces 15 € laisserait un réglé négatif. */
	public function testPaidAmountBelowRefunded(): void {

		$ePass = $this->createRunning(3);
		$this->refund($ePass, 15.0);

		$this->assertEquals([10.0, 10.0, 10.0], $this->readPaymentsWritten($ePass), 'témoin : 10 € reçus tombent sur la 1re échéance');
		$this->assertEquals([FALSE, TRUE, TRUE], $this->readAccepted($ePass, [10.0, 15.0, 20.0]), 'jamais moins que ce qui a été rendu');

	}

	/**
	 * 1 € en trois fois pour quatre livraisons, deux échéances réglées, résilié après trois livraisons faites : les 9
	 * centimes de la 3e échéance restent dus, et restent sur leur ligne.
	 */
	public function testCanceledSmallOwed(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 4, 'price' => 1.0]), ['startAt' => NULL, 'payments' => 3]);
		$this->pay(\selling\SaleLib::getById($ePass['sale']['id']), 0.66);

		$this->doneDeliveries($ePass, 3);
		$this->cancelAfter($ePass, 3);

		$this->checkLeft($ePass, 0.09, [[0.33, TRUE], [0.33, TRUE], [0.09, FALSE]], 'résilié');

	}

	/**
	 * En cours, 30 € réglés, une livraison annulée puis 10 € repris sur la finale : 20 € réglés pour 25 € dus, quand la
	 * facture sans son avoir dit encore 10 €. Un lien de 10 € atteindrait le prix, que la garde des échéances accepte : le
	 * client paierait 5 € de trop.
	 */
	public function testLinkWithdrawn(): void {

		$ePass = $this->createRunning(1);
		$this->pay($this->getFinal($ePass), -10.0);

		$eInvoice = $this->getFinalGenerated($ePass);

		$this->checkLeft($ePass, 5.0, [[10.0, TRUE], [10.0, TRUE], [5.0, FALSE]], 'témoin : 10 € repris');
		$this->assertEquals(10.0, \payment\PaymentTransactionLib::getOwedByElement(\selling\InvoiceLib::getById($eInvoice['id'])), 'témoin : la facture, sans son avoir, dit 10 € de reste');

		$this->installPartner();

		$this->checkLinkPanel(\payment\Link::INVOICE, $eInvoice['id'], 5.0, 5.0, 'le panneau du lien dit les 5 € de la fiche et les propose');

		$action = $this->createLink(\payment\Link::INVOICE, $eInvoice['id'], 10.0);

		$this->assertTrue($action instanceof \FailAction and $action->getFailWatch()->has('Link::amountIncludingVat.tooHigh'), 'un lien de 10 € dépasse le reste dû : '.json_encode($this->describeAction($action)));
		$this->assertEquals([], $this->readLinks($ePass), 'aucun lien n\'est écrit');

		$action = $this->createLink(\payment\Link::INVOICE, $eInvoice['id'], 5.0);

		$this->assertTrue($action instanceof \RedirectAction, 'témoin : le lien de 5 € se crée : '.json_encode($this->describeAction($action)));
		$this->assertEquals([5.0], $this->readLinks($ePass), 'témoin : un lien de 5 €');

	}

	/**
	 * 30 € réglés, une livraison annulée et ses 5 € rendus, puis 15 € repris : il manque 5 € à la 2e échéance et 15 € en
	 * tout. Le lien propose ces 5 € et se crée à ce montant : la garde compte les 20 € reçus, une marche, et non les 15 €
	 * qui restent une fois les 5 € rendus, entre deux échéances.
	 */
	public function testLinkRefunded(): void {

		$ePass = $this->createRunning(1);
		$this->refund($ePass, 5.0);
		$this->pay($this->getFinal($ePass), -15.0, collected: TRUE);

		$eInvoice = $this->getFinalGenerated($ePass);

		$this->installPartner();

		$this->checkLinkPanel(\payment\Link::INVOICE, $eInvoice['id'], 15.0, 5.0, 'le panneau du lien dit 15 € de reste et propose ce qui manque à la 2e échéance');

		$action = $this->createLink(\payment\Link::INVOICE, $eInvoice['id'], 5.0);

		$this->assertTrue($action instanceof \RedirectAction, 'le montant proposé est accepté : '.json_encode($this->describeAction($action)));
		$this->assertEquals([5.0], $this->readLinks($ePass), 'un lien de 5 €');

	}

	/**
	 * La première échéance réglée, avant toute facture finale : il reste 20 €, et le panneau du lien, ouvert sur la vente,
	 * propose les 10 € de l'échéance suivante.
	 */
	public function testLinkSale(): void {

		$ePass = $this->subscribeCount($this->getPaid(\Clock::date()));

		$this->assertTrue(\selling\SaleLib::getById($ePass['sale']['id'])['invoice']->empty(), 'témoin : la facture finale n\'est pas émise');

		$this->installPartner();

		$this->checkLinkPanel(\payment\Link::SALE, $ePass['sale']['id'], 20.0, 10.0, 'le panneau du lien dit 20 € de reste et propose la 2e échéance');

		$action = $this->createLink(\payment\Link::SALE, $ePass['sale']['id'], 10.0);

		$this->assertTrue($action instanceof \RedirectAction, 'le montant proposé est accepté : '.json_encode($this->describeAction($action)));
		$this->assertEquals([10.0], $this->readLinks($ePass), 'un lien de 10 €');

	}

	/**
	 * Rien n'est réglé : le reste est le prix, et le panneau du lien ne propose que les 10 € de la 1re échéance. Il dit
	 * alors les 30 € qui restent, sans quoi rien n'explique ces 10 € sous une vente de 30 €. Une vente hors abonnement,
	 * proposée tout entière, ne dit que son montant.
	 */
	public function testLinkNothingPaid(): void {

		$ePass = $this->subscribeCount();
		$eSale = $this->createSale();
		$this->createItem($eSale, unitPrice: 12.0);

		$this->installPartner();

		$this->checkLinkPanel(\payment\Link::SALE, $ePass['sale']['id'], 30.0, 10.0, 'le panneau du lien dit 30 € de reste et propose la 1re échéance');
		$this->checkLinkPanel(\payment\Link::SALE, $eSale['id'], NULL, 12.0, 'témoin : une vente hors abonnement se propose tout entière, sans le redire');

	}

	/**
	 * Résilié après trois livraisons faites, 10 € réglés : la fiche dit 5 €, quand la facture, sans son avoir, en dit 20. Un
	 * virement y est attendu, puis « Payé » depuis la liste des factures : le geste note les 5 € dus, et rien n'est à
	 * rendre. Hors abonnement, il note tout le prix de la vente.
	 */
	public function testMarkPaid(): void {

		[$ePass, $eInvoice] = $this->createFinalPaid(3);

		$this->assertEquals(20.0, \payment\PaymentTransactionLib::getOwedByElement(\selling\InvoiceLib::getById($eInvoice['id'])), 'témoin : la facture, sans son avoir, dit 20 € de reste');
		$this->checkLeft($ePass, 5.0, [[10.0, TRUE], [5.0, FALSE]], 'témoin : résilié');

		$this->awaitTransfer('selling/invoice', [$eInvoice['id']]);
		$this->assertPaid($this->markPaid('selling/invoice', [$eInvoice['id']]), 'la finale');

		$ePassRecord = $this->getRecordData($ePass);

		$this->assertEquals([15.0, 0.0], [$ePassRecord['settledPaid'], $ePassRecord['overpaid']], '5 € sont notés, qui font 15 € réglés, sans rien à rendre');
		$this->checkLeft($ePass, 0.0, [[10.0, TRUE], [5.0, TRUE]], 'le virement marqué payé');

		$eSale = $this->createSale();
		$this->createItem($eSale, unitPrice: 12.0);

		$this->awaitTransfer('selling/sale', [$eSale['id']]);
		$this->assertPaid($this->markPaid('selling/sale', [$eSale['id']]), 'la vente hors abonnement');

		$eSale = \selling\SaleLib::getById($eSale['id']);

		$this->assertEquals([\selling\Sale::PAID, 12.0], [$eSale['paymentStatus'], $eSale['paymentAmount']], 'témoin : une vente hors abonnement est payée de tout son prix');

	}

	/**
	 * Le panneau de « Payé », ouvert sur la même finale et sur une finale à trop-perçu, comme depuis une liste lue avant
	 * l'annulation de ses livraisons : il ne porte que la première, pour les 5 € qu'il notera et non pour ses 30 €. Il ne
	 * s'ouvre pas sur la seconde seule, et le refus la nomme. Une vente hors abonnement y compte pour son prix.
	 */
	public function testMarkPaidPanel(): void {

		[, $eInvoice] = $this->createFinalPaid(3);
		[, $eInvoiceCovered] = $this->createFinalCovered();

		$this->awaitTransfer('selling/invoice', [$eInvoice['id']]);

		$input = ['ids' => [(string)$eInvoice['id'], (string)$eInvoiceCovered['id']]];

		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('selling/invoice', 'updatePaymentStatusCollection', 'GET', $input)));

		$this->assertEquals([$eInvoice['id']], $data->c->getIds(), 'la finale à trop-perçu n\'y est pas proposée');
		$this->assertEquals(['5,00', '5,00'], $this->readPaidPanel('selling/invoice', $input['ids']), 'le total et la ligne disent les 5 € qui restent');

		$action = $this->runOpen(fn() => $this->runPage('selling/invoice', 'updatePaymentStatusCollection', 'GET', ['ids' => [(string)$eInvoiceCovered['id']]]));

		$this->assertEquals([\FailAction::class, ['Payment::passNothingOwed']], $this->describeAction($action), 'seule, elle n\'ouvre pas le panneau');

		$message = ($action instanceof \FailAction) ? (string)$action->getFailWatch() : '';

		$this->assertTrue(str_contains($message, \selling\InvoiceUi::getNumber(\selling\InvoiceLib::getById($eInvoiceCovered['id']))), 'le refus nomme la facture : '.$message);

		$eSale = $this->createSale();
		$this->createItem($eSale, unitPrice: 12.0);

		$this->awaitTransfer('selling/sale', [$eSale['id']]);

		$this->assertEquals(['12,00', '12,00'], $this->readPaidPanel('selling/sale', [(string)$eSale['id']]), 'témoin : une vente hors abonnement compte pour son prix');

	}

	/**
	 * Résilié, une seule livraison faite, 10 € réglés pour 5 € dus : la finale est à trop-perçu, et le virement qu'elle
	 * attendait avant l'annulation des dernières livraisons y est encore. L'écran n'y propose pas « Payé ». Posté sans
	 * lui, le geste écrirait un règlement de 0 € : il se refuse, le refus nomme la facture, et le virement attend toujours.
	 * Une livraison annulée entre la lecture de la page et le verrou rend la même réponse (`updatePaid()`).
	 */
	public function testMarkPaidCovered(): void {

		[$ePass, $eInvoice] = $this->createFinalCovered();

		$this->assertEquals(20.0, \payment\PaymentTransactionLib::getOwedByElement(\selling\InvoiceLib::getById($eInvoice['id'])), 'témoin : la facture, sans son avoir, dit 20 € de reste');

		$action = $this->markPaid('selling/invoice', [$eInvoice['id']]);

		$this->assertEquals([\FailAction::class, ['Payment::passNothingOwed']], $this->describeAction($action), '« Payé » se refuse');

		$message = ($action instanceof \FailAction) ? (string)$action->getFailWatch() : '';

		$this->assertTrue(str_contains($message, \selling\InvoiceUi::getNumber(\selling\InvoiceLib::getById($eInvoice['id']))), 'le refus nomme la facture : '.$message);

		$fw = new \FailWatch();

		$this->runOpen(fn() => \payment\PaymentTransactionLib::updatePaid(\selling\InvoiceLib::getById($eInvoice['id']), [], \Clock::date()));

		$this->assertTrue($fw->has('Payment::passNothingOwed'), 'sous le verrou, il se refuse aussi : '.json_encode($fw->get()));
		$this->assertEquals([[\payment\Payment::NOT_PAID, NULL]], $this->readElementPayments($eInvoice), 'le virement attend toujours, sans montant');
		$this->assertEquals(5.0, $this->getRecordData($ePass)['overpaid'], 'la fiche dit toujours 5 € à rendre');

	}

	/**
	 * La même finale à trop-perçu, envoyée avec deux finales qui doivent encore 5 € : elle seule se refuse, et les deux
	 * autres sont réglées. Elle est entre les deux, pour que l'une d'elles passe après le refus quel que soit l'ordre lu.
	 */
	public function testMarkPaidCollection(): void {

		[, $eInvoiceFirst] = $this->createFinalPaid(3);
		[, $eInvoiceCovered] = $this->createFinalCovered();
		[, $eInvoiceLast] = $this->createFinalPaid(3);

		$this->awaitTransfer('selling/invoice', [$eInvoiceFirst['id'], $eInvoiceLast['id']]);

		$action = $this->markPaid('selling/invoice', [$eInvoiceFirst['id'], $eInvoiceCovered['id'], $eInvoiceLast['id']]);

		$this->assertEquals([\FailAction::class, ['Payment::passNothingOwed']], $this->describeAction($action), 'un seul refus, celui de la finale à trop-perçu');
		$this->assertEquals([
			[[\payment\Payment::PAID, 5.0]],
			[[\payment\Payment::NOT_PAID, NULL]],
			[[\payment\Payment::PAID, 5.0]]
		], array_map($this->readElementPayments(...), [$eInvoiceFirst, $eInvoiceCovered, $eInvoiceLast]), 'les deux autres sont réglées de 5 €, et son virement attend toujours');

	}

	/**
	 * La même sélection avec une finale soldée, 10 € réglés pour 10 € dus, dont le virement attend encore : elle se refuse
	 * par le même message, sans fermer le geste à celle qui doit ses 5 €.
	 */
	public function testMarkPaidSettled(): void {

		[, $eInvoiceSettled] = $this->createFinalCovered(kept: 2);
		[, $eInvoice] = $this->createFinalPaid(3);

		$this->awaitTransfer('selling/invoice', [$eInvoice['id']]);

		$cInvoice = new \Collection([$eInvoiceSettled['id'] => \selling\InvoiceLib::getById($eInvoiceSettled['id'])]);

		$this->assertEquals([$eInvoiceSettled['id']], array_keys(\selling\InvoiceLib::getSettled($cInvoice)), 'témoin : la première est soldée');

		$action = $this->markPaid('selling/invoice', [$eInvoiceSettled['id'], $eInvoice['id']]);

		$this->assertEquals([\FailAction::class, ['Payment::passNothingOwed']], $this->describeAction($action), 'un seul refus, celui de la finale soldée');
		$this->assertEquals([
			[[\payment\Payment::NOT_PAID, NULL]],
			[[\payment\Payment::PAID, 5.0]]
		], array_map($this->readElementPayments(...), [$eInvoiceSettled, $eInvoice]), 'l\'autre est réglée de 5 €');

	}

	/**
	 * En cours, 30 € réglés d'un coup, puis 10 € repris sur la finale, sans livraison annulée : aucun avoir n'en déduit
	 * rien, et la page réclame le net du PDF, comme une facture hors abonnement réglée en partie.
	 */
	public function testFinalWithoutCreditNote(): void {

		$ePass = $this->createRunning(0);
		$this->pay($this->getFinal($ePass), -10.0);

		$eInvoice = $this->getFinalGenerated($ePass);

		$this->checkLeft($ePass, 10.0, [[10.0, TRUE], [10.0, TRUE], [10.0, FALSE]], 'témoin : 10 € repris');

		[, $html] = $this->renderView('selling/invoice', '/facture/{id}', ['id' => (string)$eInvoice['id']]);

		$this->assertEquals([s("Montant") => 30.0, s("Déjà réglé") => 20.0, s("Net à payer") => 10.0], $this->readInvoiceAmounts($html), 'la page garde son net à payer');

	}

	/**
	 * Une vente remise de 100 % ne doit rien non plus, mais elle ne demande rien : « Payé » la dit payée, d'un règlement de
	 * 0 €, sans quoi elle attendrait toujours.
	 */
	public function testMarkPaidFree(): void {

		$eSale = $this->createSale(properties: ['discountPercent' => 100]);
		$this->createItem($eSale, unitPrice: 12.0);

		$this->assertEquals(0.0, \selling\SaleLib::getById($eSale['id'])['priceIncludingVat'], 'témoin : la vente vaut 0 €');

		$this->awaitTransfer('selling/sale', [$eSale['id']]);
		$this->assertPaid($this->markPaid('selling/sale', [$eSale['id']]), 'la vente à 0 €');

		$this->assertEquals(\selling\Sale::PAID, \selling\SaleLib::getById($eSale['id'])['paymentStatus'], 'elle est payée');

	}

	// Les montants reçus que l'abonnement accepte, jugés comme à l'envoi du panneau
	private function readAccepted(Pass $ePass, array $amounts): array {
		return array_map(PaymentLib::getPaidAmountAccepted(\selling\SaleLib::getById($ePass['sale']['id'])), $amounts);
	}

	/**
	 * Ce que l'échéancier lu demande, et la même somme sur la fiche, dans son reste dû, sur la facture finale et sur la
	 * commande du client.
	 */
	private function checkLeft(Pass $ePass, float $left, array $payments, string $case): void {

		$this->assertEquals($payments, $this->readPayments($ePass), $case.' : l\'échéancier');

		$ePassRecord = $this->getRecordData($ePass);

		$this->assertEquals([$left, $left], [$ePassRecord['paymentLeft'], $ePassRecord->getSettledRemaining()], $case.' : la fiche réclame ce qu\'elle dit rester dû');
		$this->assertEquals($left, \selling\InvoiceLib::getOwed($this->getFinal($ePass))['remaining'] ?? 0.0, $case.' : la facture finale réclame la même somme');

		[$ePassOrder, $html] = $this->renderCustomer($ePass);

		$this->assertEquals($left, $ePassOrder['paymentLeft'], $case.' : la commande du client réclame la même somme');

		if($left > 0.0) {
			$this->assertTrue(str_contains($html, s("Il vous reste {value} à régler.", \util\TextUi::money($left))), $case.' : le client la lit');
		}

	}

	/**
	 * La page de la finale : ses rangées chiffrées, et ce que ses avoirs déduisent. Le montant, moins le déjà réglé, moins
	 * le déduit, donne ce qu'elle réclame, à sa dernière rangée.
	 */
	private function checkFinalPage(Pass $ePass, array $amounts, float $deducted, string $case): void {

		$eInvoice = $this->getFinalGenerated($ePass);

		[$data, $html] = $this->renderView('selling/invoice', '/facture/{id}', ['id' => (string)$eInvoice['id']]);

		$this->assertEquals($amounts, $this->readInvoiceAmounts($html), $case.' : ce que la page de la finale réclame');
		$this->assertEquals($deducted, $data->e['owedShown']['deducted'], $case.' : ce que ses avoirs déduisent encore');
		$this->assertEquals(array_last($amounts), round($amounts[s("Montant")] - $amounts[s("Déjà réglé")] - $deducted, 2), $case.' : les rangées s\'additionnent');

		if($deducted > 0.0) {
			$this->assertTrue(str_contains($this->getRecordItems($html)[s("À régler")], s("{deducted} déduits par avoir", ['deducted' => \util\TextUi::money($deducted)])), $case.' : la page le dit');
		}

	}

	/** L'échéance que le panneau de règlement de la finale nomme, par sa position, et le montant qu'il propose. */
	private function readPanel(Pass $ePass): array {

		$eInvoice = $this->getFinalGenerated($ePass);

		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('selling/invoice', 'updatePayment', 'GET', ['id' => $eInvoice['id'], 'new' => 1])));

		$this->assertEquals($data->paymentNext, $data->ePassPayment['amountLeft'], 'le montant proposé est celui de l\'échéance nommée');

		return [$data->ePassPayment['position'], $data->paymentNext];

	}

	private function installPartner(): void {

		\payment\PartnerProviderFixture::install(\payment\Link::STRIPE);
		\payment\PartnerProviderFixture::link($this->eStructure);
		\payment\PartnerLib::clearCache();

	}

	/**
	 * Le panneau du lien de paiement, ouvert sur l'abonnement ou sur sa facture (`$source`), tel que sa vue le rend : la phrase
	 * du reste, absente quand `$remaining` est NULL, et le montant de son champ.
	 */
	private function checkLinkPanel(string $source, int $id, ?float $remaining, float $amount, string $case): void {

		$html = $this->renderPanel('payment/link', 'create', [$source => (string)$id]);

		preg_match('/Il reste [^<]*/', $html, $note);
		preg_match('/ name="amountIncludingVat"[^>]* value="([^"]*)"/', $html, $field);

		$text = ($remaining === NULL) ? NULL : match($source) {
			\payment\Link::SALE => s("Il reste {value} à régler sur cet abonnement.", \util\TextUi::money($remaining)),
			\payment\Link::INVOICE => s("Il reste {value} à régler sur cette facture.", \util\TextUi::money($remaining)),
		};

		$this->assertEquals([$text, $amount], [$note[0] ?? NULL, (float)($field[1] ?? NULL)], $case);

	}

	private function assertPaid(\Action $action, string $case): void {
		$this->assertTrue($action instanceof \ReloadAction, $case.' se marque payée : '.json_encode($this->describeAction($action)));
	}

	// Le formulaire du lien, tel que son panneau le poste (`\payment\LinkUi::create()`)
	private function createLink(string $source, int $id, float $amount): \Action {

		return $this->runOpen(fn() => $this->runPage('payment/link', 'doCreate', 'POST', [
			'structure' => (string)$this->eStructure['id'],
			'source' => $source,
			$source => (string)$id,
			'partner' => \payment\Link::STRIPE,
			'validUntil' => date('Y-m-d', \Clock::shift('now + 5 days')),
			'amountIncludingVat' => (string)$amount,
		]));

	}

	// Les montants des liens actifs de l'abonnement, posés sur sa vente ou sur sa finale
	private function readLinks(Pass $ePass): array {

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);

		return array_values(\payment\LinkLib::getActiveBySales($this->eStructure, new \Collection([$eSale]))->getColumn('amountIncludingVat'));

	}

	/** En cours, 30 € réglés d'un coup, ce qui émet la finale, puis les `$canceled` dernières livraisons annulées. */
	private function createRunning(int $canceled): Pass {

		$ePass = $this->subscribeCount();
		$this->pay(\selling\SaleLib::getById($ePass['sale']['id']), 30.0);

		$this->assertDecorPresent($this->getFinal($ePass)->notEmpty(), 'la facture finale');

		for($position = 6; $position > 6 - $canceled; $position--) {
			$this->cancelDelivery($ePass, $position);
		}

		return PassLib::getById($ePass['id']);

	}

	/** Trois livraisons annulées et 10 € repris sur la finale : 20 € réglés pour 15 € dus. */
	private function createWithdrawn(): Pass {

		$ePass = $this->createRunning(3);
		$this->pay($this->getFinal($ePass), -10.0);

		return $ePass;

	}

	/**
	 * 30 € réglés sans que la facture soit créée, les `$canceled` dernières livraisons annulées, puis 10 € repris sur la
	 * vente : 20 € réglés, pour 15 € dus après trois annulations et 25 € après une.
	 */
	private function createWithdrawnNotInvoiced(int $canceled): Pass {

		$ePass = $this->subscribeCount();
		$getSale = fn(): \selling\Sale => \selling\SaleLib::getById($ePass['sale']['id']);

		$this->addPayment($getSale(), 30.0);

		for($position = 6; $position > 6 - $canceled; $position--) {
			$this->cancelDelivery($ePass, $position);
		}

		$this->addPayment($getSale(), -10.0);

		$this->assertDecorPresent($getSale()['invoice']->empty(), 'aucune facture');

		return PassLib::getById($ePass['id']);

	}

	/** Deux livraisons annulées, leurs 10 € rendus sur l'avoir, puis 10 € repris sur la finale : 10 € réglés pour 20 € dus. */
	private function createRefunded(): Pass {

		$ePass = $this->createRunning(2);
		$this->refund($ePass, 10.0);
		$this->pay($this->getFinal($ePass), -10.0);

		return $ePass;

	}

	/** Résilié après trois livraisons faites, 20 € réglés dont 10 € repris sur la finale : 10 € réglés pour 15 € dus. */
	private function createCanceledWithdrawn(): Pass {

		$ePass = $this->subscribeCount();
		$this->pay(\selling\SaleLib::getById($ePass['sale']['id']), 20.0);

		$this->doneDeliveries($ePass, 3);
		$this->cancelAfter($ePass, 3);
		$this->pay($this->getFinal($ePass), -10.0);

		return $ePass;

	}

	// Un abonnement dont la 1re échéance de 10 € est réglée, résilié après `$done` livraisons faites, et sa finale générée
	private function createFinalPaid(int $done): array {

		$ePass = $this->subscribeCount($this->getPaid(\Clock::date()));

		$this->doneDeliveries($ePass, $done);
		$this->cancelAfter($ePass, $done);

		return [$ePass, $this->getFinalGenerated($ePass)];

	}

	/**
	 * Un abonnement dont la 1re échéance de 10 € est réglée, une livraison faite, résilié après la 3e : sa finale demande
	 * encore 5 €, et un virement y est attendu. Les deux livraisons laissées à faire sont ensuite annulées : 10 € réglés
	 * pour 5 € dus. `$kept` à 2 n'annule que la dernière : 10 € réglés pour 10 € dus. Le virement se pose avant, car le
	 * mode de règlement choisi en groupe (`awaitTransfer()`) se refuse sur une finale couverte (`Payment::passNothingOwed`).
	 */
	private function createFinalCovered(int $kept = 1): array {

		$ePass = $this->subscribeCount($this->getPaid(\Clock::date()));

		$this->doneDeliveries($ePass, 1);
		$this->cancelAfter($ePass, 3);

		$eInvoice = $this->getFinalGenerated($ePass);

		$this->awaitTransfer('selling/invoice', [$eInvoice['id']]);

		for($position = 3; $position > $kept; $position--) {
			$this->cancelDelivery($ePass, $position);
		}

		return [$ePass, $eInvoice];

	}

	private function subscribeCount(array $input = []): Pass {
		return $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL, 'payments' => 3] + $input);
	}

	private function doneDeliveries(Pass $ePass, int $number): void {

		foreach($this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] <= $number and $e['status'] === Delivery::PLANNED) as $eDelivery) {
			$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : livraison faite');
		}

	}

	private function cancelDelivery(Pass $ePass, int $position): void {
		$this->assertTrue(DeliveryLib::cancel($this->getDelivery($ePass, $position)), 'décor : la livraison '.$position.' annulée');
	}

	private function cancelAfter(Pass $ePass, int $position): void {

		$this->assertTrue(PassLib::cancel(new Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Déménagement',
			'cancelEnd' => $this->getDelivery($ePass, $position)['id']
		])), 'décor : résilié après la livraison '.$position);

	}

	private function getDelivery(Pass $ePass, int $position): Delivery {
		return $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === $position)->first();
	}

	private function getFinal(Pass $ePass): \selling\Invoice {
		return \selling\InvoiceLib::getById(\selling\SaleLib::getById($ePass['sale']['id'])['invoice']['id']);
	}

	/** La finale, générée quand la passe des factures ne l'a pas prise ici : le panneau de règlement et celui du lien l'attendent. */
	private function getFinalGenerated(Pass $ePass): \selling\Invoice {

		$eInvoice = $this->getFinal($ePass);

		if($eInvoice['status'] === \selling\Invoice::CONFIRMED) {
			self::setGenerated($eInvoice);
		}

		return $eInvoice;

	}

	private function getLastPayment(Pass $ePass): Payment {
		return PaymentLib::getByPass($ePass)->last();
	}

	private function remind(Pass $ePass): \Action {
		return $this->runOpen(fn() => $this->runPage('pass/payment', 'doRemind', 'POST', ['id' => (string)$this->getLastPayment($ePass)['id']]));
	}

	// Un règlement noté sur la vente ou sur sa finale, puis les factures du décor
	private function pay(\selling\Sale|\selling\Invoice $eElement, float $amount, bool $collected = FALSE): void {
		self::runDepositsWithoutPdf($this->eStructure, fn() => $this->addPayment($eElement, $amount, $collected));
	}

	// Le règlement seul, négatif quand il est repris au client, `$collected` pour celui qu'un prestataire a déjà encaissé
	private function addPayment(\selling\Sale|\selling\Invoice $eElement, float $amount, bool $collected = FALSE): void {

		\payment\PaymentTransactionLib::addCollection($eElement, new \Collection([new \payment\Payment([
			'structure' => $this->eStructure,
			'method' => \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first(),
			'amountIncludingVat' => $amount,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date(),
		])]), $collected);

	}

	// « Noter le remboursement » de `$amount`, tel que son panneau le poste
	private function refund(Pass $ePass, float $amount): void {

		$action = $this->runOpen(fn() => $this->runPage('pass/pass', 'doRefund', 'POST', ['id' => (string)$ePass['id']] + $this->getRefundPosted($amount)));
		$this->assertTrue($action instanceof \ReloadAction, 'le remboursement passe : '.json_encode($this->describeAction($action)));

	}

}
?>
