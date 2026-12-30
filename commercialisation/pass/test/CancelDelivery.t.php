<?php
namespace pass;

/**
 * « Annuler » une livraison à faire d'un abonnement (`DeliveryLib::cancel()`) : l'avoir de sa part, facturé du jour quand
 * l'abonnement a sa facture, qui corrige la souscription ; la livraison annulée qui le cite ; sa vente, née de « Créer les
 * ventes », annulée avec elle. Le panneau dit combien de livraisons restent, ce qui est à rembourser au client et ce qui se
 * déduit de ce qu'il doit encore, puis ce qui ne change pas. Refusé tant qu'un acompte facturé attend la facture, sur une
 * livraison faite, et une seconde fois. La fiche ouvre le geste sur la prochaine livraison à annuler. La facture créée après
 * l'avoir : `CancelNotInvoiced`.
 *
 * Lancement : dev/test package=pass file=CancelDelivery
 */
class CancelDeliveryTest extends PassFixtureTest {

	public function testCancel(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL] + $this->getPaid(\Clock::date()));

		$cDelivery = $this->getDeliveries($ePass);
		$eDelivery = $cDelivery->find(fn(Delivery $e) => $e['position'] === 3)->first();
		$amount = DeliveryLib::getAmount($eDelivery);

		$eDelivery = $this->reload($eDelivery);
		$this->assertTrue($eDelivery->acceptCancel(), 'à faire, abonnement facturé');

		$this->assertTrue(DeliveryLib::cancel($eDelivery));

		$eDelivery = $this->reload($eDelivery);
		$this->assertEquals(Delivery::CANCELED, $eDelivery['status']);
		$this->assertTrue($eDelivery['creditNote']->notEmpty(), 'la livraison cite son avoir');

		$eSaleCredit = \selling\SaleLib::getById($eDelivery['creditNote']['id']);

		$this->assertEquals([-$amount, $ePass['sale']['id'], $ePass['id']], [$eSaleCredit['priceIncludingVat'], $eSaleCredit['duplicateOf']['id'], $eSaleCredit['pass']['id']], 'l\'avoir rend la part de la livraison et corrige la souscription');
		$this->assertTrue($eSaleCredit['invoice']->notEmpty(), 'il est facturé');
		$this->assertEquals(\Clock::date(), \selling\InvoiceLib::getById($eSaleCredit['invoice']['id'])['date'], 'du jour');

		$this->assertFalse($eDelivery->acceptCancel(), 'annulée, elle ne s\'annule plus');

		$fw = new \FailWatch();
		$this->assertFalse(DeliveryLib::cancel($eDelivery), 'un second envoi est refusé');
		$this->assertTrue($fw->has('Delivery::cancel'), 'par la chaîne d\'erreur, que la page lit');
		$this->assertEquals(1, \selling\Sale::model()->whereDuplicateOf($ePass['sale'])->count(), 'un seul avoir');

		$ePassAfter = PassLib::getById($ePass['id']);
		$this->assertEquals(Pass::ACTIVE, $ePassAfter['status'], 'l\'abonnement court toujours');

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);
		$this->assertEquals(round(30.0 - $amount, 2), PaymentLib::getDue($ePassAfter, $eSale), 'le dû baisse de la part de la livraison');

		// Réglée d'avance, sa part est un trop-perçu, remboursable sans attendre la fin de l'abonnement
		$ePassAfter['overpaid'] = PaymentLib::getOverpaid($ePassAfter, $eSale);
		$this->assertEquals($amount, $ePassAfter['overpaid'], 'la part réglée de la livraison est un trop-perçu');
		$this->assertTrue($ePassAfter->acceptRefund(), 'l\'abonnement court et se rembourse');

		$this->assertTrue(PassLib::refundOverpaid($ePassAfter, $this->getRefund()), 'remboursé');

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);
		$this->assertEquals(round(30.0 - $amount, 2), PaymentLib::getPaid($eSale), 'le client a réglé ce qu\'il doit');
		$this->assertEquals([-$amount, \selling\Sale::PAID], $this->getRefunded($eSaleCredit), 'le remboursement est noté sur l\'avoir, payé');
		$this->assertEquals(\selling\Sale::PAID, \selling\InvoiceLib::getById($eSale['invoice']['id'])['paymentStatus'], 'la finale reste payée');
		$this->assertEquals(0.0, PaymentLib::getOverpaid($ePassAfter, $eSale), 'plus de trop-perçu');
		$this->assertEquals(Pass::ACTIVE, PassLib::getById($ePass['id'])['status'], 'il court toujours');

		$fw = new \FailWatch();
		$this->assertFalse(PassLib::refundOverpaid($ePassAfter, $this->getRefund()), 'un second remboursement est refusé');
		$this->assertTrue($fw->has('Pass::refund'), 'par la chaîne d\'erreur');

	}

	/**
	 * Deux livraisons annulées l'une après l'autre, un seul remboursement : il est réparti sur les deux avoirs, du plus
	 * ancien au plus récent, chacun à concurrence de son montant. Les deux avoirs et la finale sont payés.
	 */
	public function testRefundSplit(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL] + $this->getPaid(\Clock::date()));

		$cDelivery = $this->getDeliveries($ePass);
		$cSaleCredit = new \Collection();

		foreach([5, 6] as $position) {

			$eDelivery = $this->reload($cDelivery->find(fn(Delivery $e) => $e['position'] === $position)->first());

			$this->assertTrue(DeliveryLib::cancel($eDelivery));
			$cSaleCredit[] = \selling\SaleLib::getById($this->reload($eDelivery)['creditNote']['id']);

		}

		$credits = array_map(fn(float $price) => -$price, array_values($cSaleCredit->getColumn('priceIncludingVat')));

		$ePass = PassLib::getById($ePass['id']);
		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);
		$ePass['overpaid'] = PaymentLib::getOverpaid($ePass, $eSale);

		$this->assertEquals(round(array_sum($credits), 2), $ePass['overpaid'], 'témoin : le trop-perçu est la somme des deux avoirs');

		$this->assertTrue(PassLib::refundOverpaid($ePass, $this->getRefund()));

		$this->assertEquals([-$credits[0], \selling\Sale::PAID], $this->getRefunded($cSaleCredit->first()), 'le plus ancien reçoit son montant, payé');
		$this->assertEquals([-$credits[1], \selling\Sale::PAID], $this->getRefunded($cSaleCredit->last()), 'le plus récent reçoit le reste, payé');

		$eSale = \selling\SaleLib::getById($eSale['id']);

		$this->assertEquals(\selling\Sale::PAID, \selling\InvoiceLib::getById($eSale['invoice']['id'])['paymentStatus'], 'la finale reste payée');
		$this->assertEquals(30.0, $this->getPaidOn($eSale), 'rien n\'est noté sur la finale');
		$this->assertEquals(0.0, PaymentLib::getOverpaid($ePass, $eSale), 'plus de trop-perçu');

	}

	/**
	 * Le panneau de la facture d'un avoir ne rend pas plus que son montant : un centime de plus est refusé, par la chaîne
	 * d'erreur, et rien n'est écrit ; son montant juste passe, et l'avoir est payé.
	 */
	public function testCreditNoteCeiling(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL] + $this->getPaid(\Clock::date()));

		$eDelivery = $this->reload($this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === 4)->first());
		$amount = DeliveryLib::getAmount($eDelivery);

		$this->assertTrue(DeliveryLib::cancel($eDelivery));

		$eSaleCredit = \selling\SaleLib::getById($this->reload($eDelivery)['creditNote']['id']);
		$eInvoiceCredit = \selling\InvoiceLib::getById($eSaleCredit['invoice']['id']);

		$fw = new \FailWatch();
		\payment\PaymentTransactionLib::replaceCollection($eInvoiceCredit, new \Collection([$this->getRefundOf(round(-$amount - 0.01, 2))]));

		$this->assertTrue($fw->has('Payment::passCreditNote'), 'un centime au-delà de l\'avoir est refusé');
		$this->assertEquals(0.0, $this->getPaidOn($eSaleCredit), 'rien n\'est écrit');

		$ePass = PassLib::getById($ePass['id']);
		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);
		$this->assertEquals($amount, PaymentLib::getOverpaid($ePass, $eSale), 'le trop-perçu reste entier');

		\payment\PaymentTransactionLib::replaceCollection(\selling\InvoiceLib::getById($eInvoiceCredit['id']), new \Collection([$this->getRefundOf(-$amount)]));

		$this->assertEquals([-$amount, \selling\Sale::PAID], $this->getRefunded($eSaleCredit), 'son montant passe, et l\'avoir est payé');
		$this->assertEquals(0.0, PaymentLib::getOverpaid($ePass, \selling\SaleLib::getById($eSale['id'])), 'plus de trop-perçu');

	}

	/**
	 * Sans facture, l'avoir reste sur la vente, et le panneau dit ce qu'il change : ce que le client aura réglé en trop, et
	 * sinon ce qu'il devra au lieu de ce qu'il doit, le reste dû de la fiche avant et après l'annulation. 30 € pour quatre
	 * livraisons de 7,50 €, réglées en trois fois 10 €.
	 */
	public function testNotInvoiced(): void {

		// Le réglé, les livraisons déjà annulées, puis ce que le client doit, ce qu'il devra, ce qu'il aura réglé en trop, et les
		// échéances qui restent
		$cases = [
			'rien réglé' => [0, 0, 30.0, 22.5, 0.0, [[10.0, FALSE], [10.0, FALSE], [2.5, FALSE]]],
			'réglé en entier' => [3, 0, 0.0, 0.0, 7.5, [[10.0, TRUE], [10.0, TRUE], [10.0, TRUE]]],
			'réglé en partie' => [1, 0, 20.0, 12.5, 0.0, [[10.0, TRUE], [10.0, FALSE], [2.5, FALSE]]],
			'réglé au milieu de l\'avoir' => [2, 1, 2.5, 0.0, 5.0, [[10.0, TRUE], [10.0, TRUE]]],
			'réglé en entier, un premier avoir à rendre' => [3, 1, 0.0, 0.0, 15.0, [[10.0, TRUE], [10.0, TRUE], [10.0, TRUE]]],
		];

		foreach($cases as $case => [$paid, $canceled, $before, $after, $overpaid, $payments]) {

			$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 4]), ['startAt' => NULL, 'payments' => 3], invoiced: FALSE);

			if($paid > 0) {
				\payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($ePass['sale']['id']), new \Collection([$this->getRefundOf(10.0 * $paid)]));
			}

			for($position = 4; $position > 4 - $canceled; $position--) {
				$this->assertTrue($this->cancelAt($ePass, $position), $case.' : décor, une livraison déjà annulée');
			}

			$eDelivery = $this->getDeliveries($ePass)->first();
			$announced = $this->getAnnounced($eDelivery);

			$this->assertEquals($before, $this->getRecordData($ePass)->getSettledRemaining(), $case.' : le reste dû de la fiche, avant');

			$this->assertTrue(str_contains($announced, s("<b>Un avoir de {value}</b>, le prix de cette livraison, est créé.", \util\TextUi::money(7.5))), $case.' : l\'avoir annoncé');
			$this->assertEquals($after > 0.0, str_contains($announced, s("Le client doit <b>{value}</b> au lieu de {before}.", ['value' => \util\TextUi::money($after), 'before' => \util\TextUi::money($before)])), $case.' : ce qu\'il devra');
			$this->assertEquals($overpaid > 0.0, str_contains($announced, PassUi::getCancelOverpaid($overpaid)), $case.' : ce qui se rend');

			$this->assertTrue($this->cancelAt($ePass, 1), $case.' : annulée');

			$eSale = \selling\SaleLib::getById($ePass['sale']['id']);
			$eSaleCredit = \selling\SaleLib::getById($this->reload($eDelivery)['creditNote']['id']);

			$this->assertEquals([-7.5, TRUE], [$eSaleCredit['priceIncludingVat'], $eSaleCredit['invoice']->empty()], $case.' : son avoir, sans facture');
			$this->assertTrue($eSale['invoice']->empty(), $case.' : la vente non plus');

			$ePassFiche = $this->getRecordData($ePass);

			$this->assertEquals([round(30.0 - 7.5 * ($canceled + 1), 2), $after, $overpaid], [$ePassFiche['due'], $ePassFiche->getSettledRemaining(), $ePassFiche['overpaid']], $case.' : la fiche dit le dû, le reste et ce qui est à rendre, comme annoncé');
			$this->assertEquals($payments, $this->readPayments($ePass), $case.' : les échéances ramenées au dû');

		}

	}

	/**
	 * Une livraison annulée sur un abonnement réglé en une fois et pas encore réglé : le client en doit le reste, 25 €, que
	 * le panneau de la vente propose et attend, et qui la solde. À la demande, l'échéance nait avec la première livraison
	 * faite, après l'annulation, et demande elle aussi 25 €.
	 */
	public function testNotInvoicedThenPaid(): void {

		$cases = [
			'à dates' => $this->subscribe($this->createOffer()),
			'à la demande' => $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL], $this->getCustomerOther()),
		];

		foreach($cases as $case => $ePass) {

			$this->assertTrue($this->cancelAt($ePass, 6), $case.' : annulée');
			$this->assertTrue($this->runOpen(fn() => DeliveryLib::done($this->getDeliveries($ePass)->first())), $case.' : décor, une livraison faite');

			$this->assertEquals([[25.0, FALSE]], $this->readPayments($ePass), $case.' : l\'échéance demande 25 €');

			$html = $this->renderSalePanel($ePass['sale'], ['new' => '1']);

			$this->assertEquals([25.0, 25.0], $this->readPanelAmounts($html), $case.' : le panneau propose 25 €, et n\'attend pas plus');
			$this->assertSaved($this->postSalePanel($this->payFirstLine($this->readPanelForm($html), 25.0)), $case);

			$ePassFiche = $this->getRecordData($ePass);

			$this->assertEquals([TRUE, 0.0, \selling\Sale::PAID], [$ePassFiche['isSettled'], $ePassFiche['overpaid'], $ePassFiche['settledStatus']], $case.' : réglé, la fiche le dit payé');

		}

	}

	/**
	 * Un acompte facturé attend la facture, qui seule le reprend : la livraison ne s'annule pas avant elle, une livraison
	 * faite ou non. La fiche ne montre pas le geste, et sa route le refuse. La facture créée, il s'ouvre.
	 */
	public function testDepositInvoiced(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL, 'payments' => 3] + $this->getPaid(\Clock::date()));

		$this->assertDecorPresent(\selling\Invoice::model()->whereDepositSale($ePass['sale'])->count() === 1, 'un acompte facturé, sans finale');

		$fw = new \FailWatch();
		$this->assertFalse($this->reload($this->getDeliveries($ePass)->first())->acceptCancel(), 'l\'acompte facturé ferme le geste');
		$this->assertFalse($this->cancelAt($ePass, 1), 'refusé sous le verrou');
		$this->assertTrue($fw->has('Delivery::cancel'), 'par la chaîne d\'erreur');
		$this->assertEquals(0, \selling\Sale::model()->whereDuplicateOf($ePass['sale'])->count(), 'aucun avoir');

		$cDelivery = $this->getDeliveries($ePass);
		$open = fn(Delivery $eDelivery) => $this->runOpen(fn() => $this->runPage('pass/delivery', 'cancel', 'GET', ['id' => (string)$eDelivery['id']]));

		$this->assertEquals([[], TRUE], $this->getRecordState($ePass), 'rien de livré : « Facturer » s\'offre, pas le geste');
		$this->assertEquals([\FailAction::class, ['Delivery::cancel']], $this->describeAction($open($cDelivery->first())), 'et son panneau se refuse');

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::done($this->getDeliveries($ePass)->first())), 'décor : une livraison faite');

		$ids = $cDelivery->getColumn('id');

		$this->assertEquals([[], TRUE], $this->getRecordState($ePass), 'une livraison faite : le geste ne s\'offre toujours pas');
		$this->assertEquals([\FailAction::class, ['Delivery::cancel']], $this->describeAction($open($cDelivery->last())), 'dont le panneau se refuse encore');

		self::createInvoices($ePass['sale']);

		$this->assertEquals([[$ids[1]], FALSE], $this->getRecordState($ePass), 'facturé : le geste s\'ouvre, « Facturer » n\'y est plus');
		$this->assertTrue(str_contains($this->renderPanel('pass/delivery', 'cancel', ['id' => (string)$ids[1]]), '/pass/delivery:doCancel'), 'et son panneau annule');
		$this->assertTrue($this->cancelAt($ePass, 2), 'et passe');

	}

	/**
	 * Un abonnement facturé, avant puis après sa première livraison, et un abonnement sans facture livré une fois : le pied
	 * du panneau dit ce que l'annulation ne change pas.
	 */
	public function testPanelSaysKept(): void {

		$offer = ['type' => Offer::COUNT, 'deliveries' => 4];

		$readKept = function(Pass $ePass): array {

			$html = $this->getAnnounced($this->getDeliveries($ePass)->last());

			return array_values(array_filter([
				s("La facture de l'abonnement ne change pas."),
				s("La facture de l'abonnement et les livraisons faites ne changent pas."),
				PassUi::getCancelDone(1),
			], fn(string $text) => str_contains($html, $text)));

		};

		$ePass = $this->subscribe($this->createOffer($offer), ['startAt' => NULL] + $this->getPaid(\Clock::date()));

		$this->assertEquals([s("La facture de l'abonnement ne change pas.")], $readKept($ePass), 'rien de livré, la facture seule');

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::done($this->getDeliveries($ePass)->first())), 'décor : une livraison faite');
		$this->assertEquals([s("La facture de l'abonnement et les livraisons faites ne changent pas.")], $readKept($ePass), 'une livraison faite, la facture et elle');

		$ePassOther = $this->subscribe($this->createOffer($offer), ['startAt' => NULL], $this->getCustomerOther());

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::done($this->getDeliveries($ePassOther)->first())), 'décor : une livraison faite, sans facture');
		$this->assertEquals([PassUi::getCancelDone(1)], $readKept($ePassOther), 'témoin : sans facture, la livraison seule');

	}

	/** Trois livraisons à faire, la première en retard : annuler la dernière en laisse deux à livrer, la première comprise. */
	public function testPanelCountsLate(): void {

		$this->setClock('2026-11-29');

		$ePass = $this->subscribe($this->createOffer(['deliveries' => 3, 'frequency' => NULL, 'weekday' => NULL, 'dates' => ['2026-12-03', '2026-12-10', '2026-12-17']]));

		$this->setClock('2026-12-05');

		$text = s("Elle sort du décompte, <b>{value}</b> au lieu de {planned}.", ['value' => p("{value} livraison à livrer", "{value} livraisons à livrer", 2), 'planned' => 3]);

		$this->assertTrue(str_contains($this->getAnnounced($this->getDeliveries($ePass)->last()), $text), $text);

	}

	public function testRefused(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL] + $this->getPaid(\Clock::date()), $this->getCustomerOther());
		$eDelivery = $this->getDeliveries($ePass)->first();

		$this->assertTrue(DeliveryLib::done($eDelivery));
		$eDelivery = $this->reload($eDelivery);

		$this->assertFalse($eDelivery->acceptCancel(), 'faite');
		$this->assertFalse(DeliveryLib::cancel($eDelivery));
		$this->assertEquals(0, \selling\Sale::model()->whereDuplicateOf($ePass['sale'])->count(), 'aucun avoir');

	}

	/**
	 * La dernière livraison à faire annulée sans livraison faite résilie l'abonnement, comme la résiliation, et non
	 * « Terminé ». L'argent suit la résiliation d'une souscription facturée : un avoir par livraison, la vente gardée,
	 * plus rien de dû. La fiche ne compte plus aucune livraison.
	 */
	public function testCancelLastWithoutDeliveryCancelsPass(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 2]), ['startAt' => NULL] + $this->getPaid(\Clock::date()));

		$this->assertTrue($this->cancelAt($ePass, 1));
		$this->assertEquals([Pass::ACTIVE, NULL], $this->getCanceled($ePass), 'une livraison reste à faire');

		$this->assertTrue($this->cancelAt($ePass, 2));

		$ePassAfter = PassLib::getById($ePass['id'], ['status', 'canceledAt', 'canceledBy']);
		$this->assertEquals(Pass::CANCELED, $ePassAfter['status'], 'résilié, et non terminé');
		$this->assertTrue($ePassAfter['canceledAt'] !== NULL, 'avec sa date de résiliation');
		$this->assertTrue($ePassAfter['canceledBy']->notEmpty() and $ePassAfter['canceledBy']->is(\user\ConnectionLib::getOnline()), 'et qui l\'a résilié');

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);
		$this->assertTrue($eSale['preparationStatus'] !== \selling\Sale::CANCELED, 'la vente facturée reste, comme à la résiliation');
		$this->assertEquals(2, \selling\Sale::model()->whereDuplicateOf($ePass['sale'])->count(), 'un avoir par livraison annulée');
		$this->assertEquals(0.0, PaymentLib::getDue(PassLib::getById($ePass['id']), $eSale), 'plus rien de dû');

		$this->assertEquals('2 annulées', $this->readRecordItem($this->renderRecordHead($ePass)[1], s("Livraisons")), 'la fiche ne compte plus aucune livraison à faire');

	}

	// Témoin : une livraison faite, la dernière annulée termine l'abonnement, sans résiliation
	public function testCancelLastAfterDeliveryCloses(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 2]), ['startAt' => NULL] + $this->getPaid(\Clock::date()));

		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === 1)->first()));
		$this->assertTrue($this->cancelAt($ePass, 2));

		$this->assertEquals([Pass::CLOSED, NULL], $this->getCanceled($ePass));
		$this->assertEquals('1 livrée, 1 annulée', $this->readRecordItem($this->renderRecordHead($ePass)[1], s("Livraisons")), 'la livraison faite reste comptée');

	}

	// Résilié à une livraison laissée à faire, puis celle-ci annulée : l'abonnement garde la date de sa résiliation
	public function testCancelLastKeepsCanceledAt(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 3]), ['startAt' => NULL] + $this->getPaid(\Clock::date()));

		$cDelivery = $this->getDeliveries($ePass);

		$this->assertTrue($this->runOpen(fn() => PassLib::cancel(new Pass([
			'id' => $ePass['id'],
			'canceledReason' => NULL,
			'cancelEnd' => $cDelivery->find(fn(Delivery $e) => $e['position'] === 1)->first()['id'],
		]))));

		$canceledAt = '2000-01-01 00:00:00';

		// Une date reconnaissable, que la base ne pose jamais : la réécrire se verrait. Écrite en direct, aucun geste ne
		// choisit la date d'une résiliation
		Pass::model()->update($ePass, ['canceledAt' => $canceledAt]);

		$this->assertEquals([Pass::ACTIVE, $canceledAt], $this->getCanceled($ePass), 'résilié, la livraison prise reste à faire');

		$this->assertTrue($this->cancelAt($ePass, 1));
		$this->assertEquals([Pass::CANCELED, $canceledAt], $this->getCanceled($ePass), 'résilié, sa date gardée');

	}

	// La dernière livraison à faire, sans aucune faite : son panneau dit que l'annulation résilie l'abonnement, sauf s'il l'est déjà
	public function testPanelSaysCancelsPass(): void {

		$text = s("Cette annulation résilie l'abonnement.");

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 2]), ['startAt' => NULL] + $this->getPaid(\Clock::date()));
		$cDelivery = $this->getDeliveries($ePass);

		$this->assertTrue($this->cancelAt($ePass, 1), 'décor : il ne reste qu\'une livraison à faire');
		$html = $this->renderPanel('pass/delivery', 'cancel', ['id' => (string)$cDelivery->last()['id']]);

		$this->assertTrue(str_contains($html, $text), 'en cours : le panneau le dit');
		$this->assertFalse(str_contains($html, s("La vente de l'abonnement est annulée.")), 'hors cagnotte, la vente reste, corrigée par l\'avoir');

		$ePassCanceled = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 3]), ['startAt' => NULL] + $this->getPaid(\Clock::date()), $this->getCustomerOther());
		$eDelivery = $this->getDeliveries($ePassCanceled)->first();

		$this->assertTrue($this->runOpen(fn() => PassLib::cancel(new Pass(['id' => $ePassCanceled['id'], 'canceledReason' => NULL, 'cancelEnd' => $eDelivery['id']]))), 'décor : résilié, sa première livraison gardée');

		$html = $this->renderPanel('pass/delivery', 'cancel', ['id' => (string)$eDelivery['id']]);

		$this->assertTrue(str_contains($html, 'name="id"'), 'décor : le panneau s\'ouvre sur sa livraison');
		$this->assertFalse(str_contains($html, $text), 'déjà résilié : le panneau ne le dit pas');

	}

	// La route refuse une livraison qui ne s'annule pas, et annule l'autre
	public function testRoute(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL] + $this->getPaid(\Clock::date()));
		$eDelivery = $this->getDeliveries($ePass)->first();

		$this->runOpen(function() use($eDelivery) {

			$this->assertTrue($this->runPage('pass/delivery', 'doCancel', 'POST', ['id' => $eDelivery['id']]) instanceof \ReloadAction);
			$action = $this->runPage('pass/delivery', 'doCancel', 'POST', ['id' => $eDelivery['id']]);
			$this->assertTrue($action instanceof \FailAction, 'annulée, la livraison ne s\'annule plus, et le second envoi le dit : '.get_class($action));

		});

	}

	// La fiche ouvre « Annuler une livraison » sur la prochaine à annuler, comme « Décaler », et non sur la dernière
	public function testRecordOpensNext(): void {

		$ePass = $this->subscribe($this->createOffer(), $this->getPaid(\Clock::date()));
		$ids = $this->getDeliveries($ePass)->getColumn('id');

		$this->assertEquals([$ids[0]], $this->getRecordCancel($ePass), 'la première livraison');

		$this->assertTrue($this->cancelAt($ePass, 1), 'décor : la première annulée');

		$this->assertEquals([$ids[1]], $this->getRecordCancel($ePass), 'la première annulée, la deuxième');

	}

	// Les livraisons que la fiche de l'abonnement propose d'annuler
	private function getRecordCancel(Pass $ePass): array {

		[, $html] = $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']]);

		preg_match_all('/href="\/pass\/delivery:cancel\?id=(\d+)"/', $html, $matches);

		return array_map(fn(string $id) => (int)$id, $matches[1]);

	}

	// Les livraisons que la fiche propose d'annuler, et si elle offre « Facturer »
	private function getRecordState(Pass $ePass): array {

		[, $html] = $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']]);

		return [
			$this->getRecordCancel($ePass),
			str_contains($html, encode('/selling/invoice:create?customer='.$ePass['customer']['id'].'&sale='.$ePass['sale']['id']).'"'),
		];

	}

	// Ce que le panneau « Annuler une livraison » dit de cette livraison
	private function getAnnounced(Delivery $eDelivery): string {

		$html = $this->renderPanel('pass/delivery', 'cancel', ['id' => (string)$eDelivery['id']]);
		$block = array_find(explode('<div data-delivery="', $html), fn(string $block) => str_starts_with($block, $eDelivery['id'].'"'));

		$this->assertTrue($block !== NULL, 'le panneau propose cette livraison');

		return $block ?? '';

	}

	private function getRefund(): \payment\Payment {

		return new \payment\Payment([
			'method' => \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first(),
			'paidAt' => \Clock::date(),
		]);

	}

	// Un règlement noté, ou un remboursement, négatif, comme par le panneau de la facture d'un avoir
	private function getRefundOf(float $amount): \payment\Payment {

		return new \payment\Payment([
			'structure' => $this->eStructure,
			'amountIncludingVat' => $amount,
			'status' => \payment\Payment::PAID,
		] + $this->getRefund()->getArrayCopy());

	}

	// Ce qui est noté sur la facture d'un avoir, et son état de paiement
	private function getRefunded(\selling\Sale $eSaleCredit): array {

		$eInvoice = \selling\InvoiceLib::getById(\selling\SaleLib::getById($eSaleCredit['id'])['invoice']['id']);

		return [$this->getPaidOn($eSaleCredit), $eInvoice['paymentStatus']];

	}

	// Les règlements payés d'une seule vente, sans ceux de ses avoirs
	private function getPaidOn(\selling\Sale $eSale): float {

		return round(\payment\Payment::model()
			->whereSale($eSale)
			->whereStatus(\payment\Payment::PAID)
			->getValue(new \Sql('SUM(amountIncludingVat)', 'float')) ?? 0.0, 2);

	}

	private function cancelAt(Pass $ePass, int $position): bool {
		return $this->runOpen(fn() => DeliveryLib::cancel($this->reload($this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === $position)->first())));
	}

	private function getCanceled(Pass $ePass): array {

		$ePassRead = PassLib::getById($ePass['id'], ['status', 'canceledAt']);

		return [$ePassRead['status'], $ePassRead['canceledAt']];

	}

	private function reload(Delivery $eDelivery): Delivery {

		return Delivery::model()
			->select(Delivery::getSelection() + ['pass' => Pass::getSelection()])
			->whereId($eDelivery)
			->get();

	}

}
?>
