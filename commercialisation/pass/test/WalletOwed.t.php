<?php
namespace pass;

/**
 * Ce que doit un abonnement réglé par la cagnotte, sur chaque écran qui le dit : la fiche (`walletDue`), sa ligne sur la
 * page des abonnements (`Pass::isUnsettled()`), « Reste dû » et son total (`PassLib::getOwed()`), et le compte « avec un
 * reste dû » de la page d'une date. Tous lisent les livraisons faites que la cagnotte n'a pas réglées, jamais celles à
 * venir : la vente de souscription n'est payée qu'à la dernière livraison débitée. Marqué « Ne sera pas payé », ce que la
 * route et l'API refusent, il ne doit plus rien, et résilié il n'est jamais à rembourser : son solde est au client.
 *
 * L'offre : 30 € pour six livraisons à la demande, 5 € par livraison, faites le jour du geste.
 *
 * Lancement : dev/test package=pass file=WalletOwed
 */
class WalletOwedTest extends WalletFixtureTest {

	/**
	 * Une livraison faite sans solde, puis « Créditer » depuis la fiche : le crédit règle la livraison dans le même
	 * geste, et la fiche relue juste après ne dit plus rien à régler, avec le solde net de ce débit.
	 */
	public function testCreditAfterDeliveryRecord(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->assertTrue($this->done($ePass, 1), 'décor : livraison faite');

		$ePassRecord = $this->getRecordData($ePass);

		$this->assertEquals(5.0, $ePassRecord['walletDue'], 'témoin : la livraison faite reste à régler');
		$this->assertEquals(0.0, $ePassRecord['paid'], 'témoin : rien n\'est réglé');

		$eCustomer = $this->getCustomer();

		$action = $this->runOpen(fn() => $this->runPage('payment/wallet', 'doCreate', 'POST', [
			'customer' => (string)$eCustomer['id'],
			'source' => \payment\Wallet::IN_PAYMENT,
			'amount' => '20',
			'description' => '',
			'method' => (string)\payment\MethodLib::getForManualPayment($this->eStructure, $eCustomer)->first()['id'],
			'paidAt' => \Clock::date(),
		]));

		$this->assertTrue($action instanceof \ReloadAction, 'le crédit est écrit : '.$action::class);

		$ePassRecord = $this->getRecordData($ePass);

		$this->assertEquals(0.0, $ePassRecord['walletDue'], 'la fiche ne dit plus rien à régler');
		$this->assertEquals(5.0, $ePassRecord['paid'], 'la livraison faite est réglée');
		$this->assertEquals(15.0, round((float)$ePassRecord['customer']['wallet'], 2), 'le solde est le crédit moins la livraison');

	}

	/**
	 * Créditée de quoi régler sa livraison faite, la cagnotte a cinq livraisons à venir : elle ne doit rien, ni sous
	 * « Reste dû », ni dans le compte de la date de sa livraison.
	 */
	public function testSettledWithUpcomingNotOwed(): void {

		$this->setClock(self::TODAY);

		$this->credit(5.0);

		$eOffer = $this->createWalletOffer();
		$ePass = $this->subscribeWallet($eOffer);
		$this->assertTrue($this->done($ePass, 1), 'décor : livraison faite');

		$this->assertEquals(0.0, $this->getRecordData($ePass)['walletDue'], 'témoin : la fiche dit l\'abonnement à jour');

		$data = $this->getConsoleData();
		$this->assertEquals(0.0, $data->cPass[$ePass['id']]['owed'], 'sous « En cours », aucun reste dû');
		$this->assertFalse($this->getOwedPasses($data->owed)->offsetExists($ePass['id']), 'il n\'est pas sous « Reste dû »');
		$this->assertEquals(0.0, $data->owed['total'], 'le total ne le compte pas');

		$this->assertEquals(0, $this->getDateData()->owed, 'la date ne le compte pas parmi ceux qui doivent');

	}

	// Deux livraisons faites sans solde : il doit leurs 10 €, pas les 30 € de l'abonnement
	public function testOwedDone(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createWalletOffer();
		$ePass = $this->subscribeWallet($eOffer);
		$this->assertTrue($this->done($ePass, 1), 'décor : livraison faite');
		$this->assertTrue($this->done($ePass, 2), 'décor : livraison faite');

		$this->assertEquals(10.0, $this->getRecordData($ePass)['walletDue'], 'témoin : la fiche dit 10 € à régler');

		$data = $this->getConsoleData();

		$this->assertEquals([Pass::PAYMENT_OWED, 10.0], [$data->cPass[$ePass['id']]->getPaymentStatus(), $data->cPass[$ePass['id']]['owed']], 'sous « En cours », ses deux livraisons à régler');
		$this->assertTrue($this->getOwedPasses($data->owed)->offsetExists($ePass['id']), 'il est sous « Reste dû »');
		$this->assertEquals([0.0, 10.0], [$data->owed['totalLate'], $data->owed['total']], 'le total est le sien, sans retard');

		$this->assertEquals(1, $this->getDateData()->owed, 'la date le compte une fois parmi ceux qui doivent');

	}

	/**
	 * Une livraison faite sans solde, puis « Ne sera pas payé » sur la vente de la souscription : la livraison reste
	 * comptée sur la cagnotte (`walletDue`), et l'abonnement ne doit plus rien. Sa fiche le dit sur la rangée « Règlement »
	 * à la place de la somme, et ne propose plus de créditer la cagnotte pour lui.
	 */
	public function testNeverPaid(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createWalletOffer();
		$ePass = $this->subscribeWallet($eOffer);
		$this->assertTrue($this->done($ePass, 1), 'décor : livraison faite');

		$data = $this->getConsoleData();
		$ePassConsole = $data->cPass[$ePass['id']];

		$this->assertEquals([5.0, 5.0], [$ePassConsole['walletDue'], $ePassConsole['owed']], 'témoin : il doit sa livraison');
		$this->assertTrue($this->getOwedPasses($data->owed)->offsetExists($ePass['id']), 'témoin : il est sous « Reste dû »');

		$credit = '/payment/wallet:create?customer='.$ePass['customer']['id'];

		[[$label, $amount, , $todo], $body] = $this->renderRecordHead($ePass);

		$this->assertEquals([s("Règlement"), s("{value} à régler", \util\TextUi::money(5.0)), TRUE], [$label, $amount, $todo], 'témoin : la fiche demande sa livraison');
		$this->assertTrue(str_contains($body, $credit), 'témoin : elle propose « Créditer la cagnotte »');

		// Par le Lib : la route et l'API refusent la marque à un tel abonnement (`testNeverPaidRefused()`)
		$this->runOpen(fn() => \payment\PaymentTransactionLib::updateNeverPaid($this->getSale($ePass)));

		$data = $this->getConsoleData();
		$ePassConsole = $data->cPass[$ePass['id']];

		$this->assertEquals(5.0, $ePassConsole['walletDue'], 'témoin : la cagnotte n\'a rien réglé');
		$this->assertEquals([0.0, Pass::PAYMENT_NEVER_PAID], [$ePassConsole['owed'], $ePassConsole->getPaymentStatus()], 'rien de dû, et ce qui ne sera pas payé');

		$this->assertFalse($this->getOwedPasses($data->owed)->offsetExists($ePass['id']), 'il quitte « Reste dû »');
		$this->assertEquals(0.0, $data->owed['total'], 'le total ne le compte plus');

		$status = \payment\PaymentTransactionUi::getPaymentStatusLabel(\selling\Sale::NEVER_PAID, isRefund: FALSE);

		[$head, $body] = $this->renderRecordHead($ePass);

		$this->assertEquals([s("Livraisons"), s("{value} à livrer", 5), p("{value} livrée", "{value} livrées", 1), FALSE], $head, 'la fiche ne demande plus rien');
		$this->assertEquals($status.' Par la cagnotte du client, rien de réglé', $this->readRecordItem($body, s("Règlement")), 'et dit le même état');
		$this->assertFalse(str_contains($body, $credit), 'elle ne propose plus de créditer');

	}

	/**
	 * « Ne sera pas payé », demandé à la route et à l'API : refusé à un abonnement réglé par la cagnotte, dont la livraison
	 * faite reste à régler, et accepté sur un abonnement ordinaire.
	 */
	public function testNeverPaidRefused(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->assertTrue($this->done($ePass, 1), 'décor : livraison faite');

		$subscribeOrdinary = fn(): Pass => $this->runOpen(fn() => $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL]));

		$byRoute = fn(Pass $ePass): array => $this->describeAction($this->runPage('selling/sale', 'doUpdateNeverPaid', 'POST', ['id' => (string)$ePass['sale']['id']]));
		$byApi = fn(Pass $ePass): array => $this->patchApi('sale/{id}/neverPaid', $ePass['sale']['id'], []);

		$this->assertEquals([\NotExpectedAction::class], $byRoute($ePass), 'la route');

		[$status, $errors] = $byApi($ePass);
		$this->assertEquals([412, ['accept_never_paid']], [$status, array_column($errors, 0)], 'l\'API');

		$this->assertEquals(NULL, $this->getSale($ePass)['paymentStatus'], 'la vente n\'est pas marquée');
		$this->assertEquals(5.0, $this->getRecordData($ePass)['walletDue'], 'et sa livraison reste à régler');

		$ePassByRoute = $subscribeOrdinary();
		$ePassByApi = $subscribeOrdinary();

		$this->assertEquals(\ReloadAction::class, $byRoute($ePassByRoute)[0], 'témoin : la route, sur un abonnement ordinaire');
		$this->assertEquals([200, []], $byApi($ePassByApi), 'témoin : l\'API, sur un autre');
		$this->assertEquals([\selling\Sale::NEVER_PAID, \selling\Sale::NEVER_PAID], [$this->getSale($ePassByRoute)['paymentStatus'], $this->getSale($ePassByApi)['paymentStatus']], 'témoin : tous deux sont marqués');

	}

	/**
	 * Résilié après une livraison débitée : la part débitée est acquise, la fiche ne propose rien à rembourser et ni elle
	 * ni la ligne de la console ne lisent de trop-perçu.
	 */
	public function testCanceledNothingToRefund(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->credit(25.0);

		$this->assertTrue($this->done($ePass, 1));
		$this->assertEquals([5.0, 20.0], [$this->paid($ePass), $this->balance()], 'témoin : la part est débitée');

		$this->assertTrue($this->runOpen(fn() => PassLib::cancel($this->getReason($ePass))), 'résilié');

		$ePassRecord = $this->getRecordData($ePass);

		$this->assertEquals(Pass::CANCELED, $ePassRecord['status'], 'témoin : résilié');
		$this->assertEquals(0.0, $ePassRecord['overpaid'], 'la fiche ne chiffre aucun trop-perçu');
		$this->assertFalse($ePassRecord->acceptRefund(), 'la fiche ne propose pas « Noter le remboursement »');
		$this->assertTrue($ePassRecord['settledStatus'] !== \selling\Sale::OVERPAID, 'la fiche ne lit pas de trop-perçu');
		$this->assertFalse(str_contains($this->readRecordItem($this->renderRecordHead($ePass)[1], s("Règlement")), 'à rembourser'), 'et sa rangée du règlement n\'en demande pas');

		$ePassConsole = PassLib::getById($ePass['id'], Pass::getSelection());
		PaymentLib::fillLate(new \Collection([$ePass['offer']['id'] => new \Collection([$ePass['id'] => $ePassConsole])]));

		$this->assertTrue($ePassConsole['settledStatus'] !== \selling\Sale::OVERPAID, 'la ligne de la console non plus');

	}

	/**
	 * Résilié alors que la cagnotte garde un solde : ce solde est au client, et la page des abonnements ne le range pas sous
	 * « À rembourser », où elle range le résilié d'une offre réglée à la souscription qui a trop versé.
	 */
	public function testCanceledNotToRefund(): void {

		$this->setClock(self::TODAY);

		$eCustomerOther = $this->getCustomerOther();

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->credit(25.0);

		$ePassPaid = $this->subscribe($this->createOffer(['type' => Offer::COUNT]), ['startAt' => NULL] + $this->getPaid(self::TODAY), $eCustomerOther);

		foreach([$ePass, $ePassPaid] as $ePassCanceled) {
			$this->assertTrue($this->done($ePassCanceled, 1), 'décor : une livraison faite');
			$this->assertTrue($this->runOpen(fn() => PassLib::cancel($this->getReason($ePassCanceled))), 'décor : résilié');
		}

		$data = $this->getConsoleData();

		$this->assertEquals([TRUE, 20.0], [$data->cPassFound->offsetExists($ePass['id']), $this->balance()], 'témoin : la page lit le résilié, dont la cagnotte garde 20 €');
		$this->assertEquals([$ePassPaid['id'] => 25.0], $data->cPassOverpaid->makeArray(function(Pass $e, ?int &$key) {
			$key = $e['id'];
			return $e['overpaid'];
		}), 'seul l\'abonnement réglé à la souscription est à rembourser');

	}

	// Résilié avec deux livraisons faites que la cagnotte n'a pas réglées : il est sous « Reste dû », avec ces deux parts
	public function testCanceledOwed(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());

		$this->assertTrue($this->done($ePass, 1));
		$this->assertTrue($this->done($ePass, 2));
		$this->assertTrue($this->runOpen(fn() => PassLib::cancel($this->getReason($ePass))), 'résilié avec deux parts dues');

		$owed = $this->getConsoleData()->owed;

		if($this->assertDecorPresent($this->getOwedPasses($owed)->offsetExists($ePass['id']), 'le résilié qui doit est sous « Reste dû »') === FALSE) {
			return;
		}

		$this->assertEquals([10.0, 10.0], [$this->getOwedPasses($owed)[$ePass['id']]['owed'], $owed['total']], 'ses deux parts, et le total est le sien');

		$this->credit(10.0);

		$this->assertFalse($this->getOwedPasses($this->getConsoleData()->owed)->offsetExists($ePass['id']), 'réglé par un crédit, il quitte « Reste dû »');

	}

	/**
	 * Une livraison faite et débitée vide la cagnotte : la fiche ne réclame aucune somme, sa rangée « Règlement » dit de la
	 * créditer et sa rangée « Cagnotte » la part qui manque. Désactivée, les deux le disent, et rien n'est plus à créditer.
	 */
	public function testRecordToCredit(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->credit(5.0);

		$this->assertTrue($this->done($ePass, 1), 'décor : livraison faite');

		[, $body] = $this->renderRecordHead($ePass);

		$this->assertEquals('0,00 € Il manque 5,00 € pour la prochaine livraison', $this->readRecordItem($body, s("Cagnotte")), 'la rangée de la cagnotte');
		$this->assertTrue(str_contains($this->getRecordItems($body)[s("Règlement")], '>'.s("Cagnotte à créditer").'</span>'), 'la rangée du règlement');
		$this->assertTrue($this->getDiscs($body)[s("Créditer la cagnotte")] ?? FALSE, 'témoin : la fiche ouvre le crédit');

		// Sans `WalletLib::disable()`, qui refuse tant qu'une livraison reste à faire
		\selling\Customer::model()->update($ePass['customer'], ['wallet' => NULL]);

		[, $body] = $this->renderRecordHead($ePass);
		$items = $this->getRecordItems($body);

		$this->assertEquals([TRUE, FALSE], [str_contains($items[s("Règlement")], '>'.s("Cagnotte désactivée").'</span>'), str_contains($items[s("Règlement")], s("Cagnotte à créditer"))], 'désactivée, la rangée du règlement le dit');
		$this->assertEquals([TRUE, FALSE], [str_contains($items[s("Cagnotte")], '>'.s("Désactivée").'</a>'), array_key_exists(s("Créditer la cagnotte"), $this->getDiscs($body))], 'celle de la cagnotte aussi, sans rien à créditer');

	}

	// Aucune livraison faite, rien de crédité : il ne doit rien
	public function testNoDeliveryDone(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createWalletOffer();
		$ePass = $this->subscribeWallet($eOffer);

		$this->assertEquals(0.0, $this->getRecordData($ePass)['walletDue'], 'la fiche ne dit rien à régler');

		$data = $this->getConsoleData();

		$this->assertEquals(0.0, $data->cPass[$ePass['id']]['owed'], 'aucun reste dû');
		$this->assertFalse($this->getOwedPasses($data->owed)->offsetExists($ePass['id']), 'il n\'est pas sous « Reste dû »');

	}

	// La résiliation après la dernière livraison faite
	private function getReason(Pass $ePass): Pass {

		$cDeliveryDone = DeliveryLib::getByPass($ePass)->find(fn(Delivery $e) => $e['status'] === Delivery::DONE);

		return new Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Déménagement',
			'cancelEnd' => $cDeliveryDone->empty() ? 0 : $cDeliveryDone->last()['id'],
		]);

	}

	// Ce que la page de la date du jour prépare pour sa vue
	private function getDateData(): \stdClass {

		return $this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', '/ferme/{id}/abonnements/livraisons/{date}', 'GET', [
			'id' => (string)$this->eStructure['id'],
			'date' => \Clock::date(),
		])));

	}

}
?>
