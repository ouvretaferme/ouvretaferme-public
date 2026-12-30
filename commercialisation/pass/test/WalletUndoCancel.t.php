<?php
namespace pass;

/**
 * Sur un abonnement réglé par la cagnotte, le réglé égale toujours les parts des livraisons faites : « Remettre à
 * livrer » rend tout de suite la part de la livraison (`DeliveryLib::undo()`, `PassLib::refundWallet()`), « Marquer
 * livrée » la redébite quand elle est refaite, et l'annulation ou la résiliation ne rendent plus rien de cette part.
 * Elles rendent seulement ce que la cagnotte a réglé au-delà des livraisons faites, le reste d'une livraison remise à
 * livrer avant que « Remettre à livrer » rende sa part.
 *
 * Remises ensemble depuis la page d'une date, plusieurs livraisons d'un abonnement rendent la somme de leurs parts, que
 * le panneau dit une fois, et un abonnement terminé puis renouvelé les reprend toutes. La livraison d'une autre structure
 * refuse toute la sélection, au panneau comme à l'envoi, et ne sort ni du fichier ni de la feuille.
 *
 * Lancement : dev/test package=pass file=WalletUndoCancel
 */
class WalletUndoCancelTest extends WalletFixtureTest {

	public function testUndoRefundsThenCancelRefundsNothing(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->credit(25.0);

		$this->assertTrue($this->done($ePass, 1));
		$this->assertTrue($this->done($ePass, 2));
		$this->assertEquals([10.0, 15.0], [$this->paid($ePass), $this->balance()], 'deux livraisons faites, deux parts débitées');

		$this->assertTrue($this->undo($ePass, 2));
		$this->assertEquals([5.0, 20.0], [$this->paid($ePass), $this->balance()], 'remise à livrer, sa part revient');

		$this->assertTrue($this->cancel($ePass, 2));
		$this->assertEquals([5.0, 20.0], [$this->paid($ePass), $this->balance()], 'annulée ensuite, rien de plus ne revient, l\'autre reste réglée');
		$this->assertEquals(Pass::ACTIVE, PassLib::getById($ePass['id'])['status']);

	}

	public function testUndoneRedoneDebitsAgain(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->credit(25.0);

		$this->assertTrue($this->done($ePass, 1));
		$this->assertTrue($this->undo($ePass, 1));
		$this->assertEquals([0.0, 25.0], [$this->paid($ePass), $this->balance()], 'remise à livrer, sa part revient');

		$this->assertTrue($this->done($ePass, 1));
		$this->assertEquals([5.0, 20.0], [$this->paid($ePass), $this->balance()], 'refaite, la livraison se redébite une fois');

	}

	public function testTerminateAfterUndoRefundsNothing(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->credit(25.0);

		$this->assertTrue($this->done($ePass, 1));
		$this->assertTrue($this->done($ePass, 2));
		$this->assertTrue($this->undo($ePass, 2));
		$this->assertEquals([5.0, 20.0], [$this->paid($ePass), $this->balance()], 'remise à livrer, sa part revient');

		$this->assertTrue($this->runOpen(fn() => PassLib::cancel($this->getReason($ePass))), 'résilié');

		$this->assertEquals([5.0, 20.0], [$this->paid($ePass), $this->balance()], 'résilié, rien de plus ne revient, la livraison faite reste réglée');

	}

	public function testTerminateAfterUndoNothingTaken(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->credit(25.0);

		$this->assertTrue($this->done($ePass, 1));
		$this->assertTrue($this->undo($ePass, 1));

		$this->assertTrue($this->runOpen(fn() => PassLib::cancel($this->getReason($ePass))), 'résilié');

		$this->assertEquals([0.0, 25.0], [$this->paid($ePass), $this->balance()], 'la cagnotte revient à son solde d\'avant le débit');
		$this->assertEquals(\selling\Sale::CANCELED, $this->getSale($ePass)['preparationStatus'], 'rien de pris : la souscription s\'annule');

	}

	public function testLegacyUndoneCancelRefundsOnce(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->credit(25.0);

		$this->assertTrue($this->done($ePass, 1));
		$this->assertTrue($this->done($ePass, 2));
		$this->undoLegacy($ePass, 2);
		$this->assertEquals([10.0, 15.0], [$this->paid($ePass), $this->balance()], 'remise à livrer avant le lot, sa part restait réglée');

		$this->assertTrue($this->cancel($ePass, 2));
		$this->assertEquals([5.0, 20.0], [$this->paid($ePass), $this->balance()], 'annulée, l\'excédent revient');

		$this->assertTrue($this->cancel($ePass, 3));
		$this->assertEquals([5.0, 20.0], [$this->paid($ePass), $this->balance()], 'une seconde annulation ne rend rien de plus');

	}

	public function testLegacyUndoneTerminateRefunds(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->credit(25.0);

		$this->assertTrue($this->done($ePass, 1));
		$this->undoLegacy($ePass, 1);

		$this->assertTrue($this->runOpen(fn() => PassLib::cancel($this->getReason($ePass))), 'résilié');

		$this->assertEquals([0.0, 25.0], [$this->paid($ePass), $this->balance()], 'résilié, l\'excédent revient');

	}

	public function testPanelsSayRefund(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->credit(25.0);

		$this->assertTrue($this->done($ePass, 1));
		$this->assertTrue($this->done($ePass, 2));

		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', 'undo', 'GET', ['id' => (string)$this->getDelivery($ePass, 2)['id']])));
		$this->assertEquals(5.0, $data->e['pass']['walletRefunded'], 'le panneau « Remettre à livrer » dit la part qui revient');

		$this->assertTrue($this->undo($ePass, 2));

		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', 'cancel', 'GET', ['id' => (string)$this->getDelivery($ePass, 2)['id']])));
		$this->assertEquals(0.0, $data->e['pass']['walletRefunded'], 'l\'annulation n\'a plus rien à rendre');

		$this->undoLegacy($ePass, 1);

		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', 'cancel', 'GET', ['id' => (string)$this->getDelivery($ePass, 1)['id']])));
		$this->assertEquals(5.0, $data->e['pass']['walletRefunded'], 'l\'annulation dit l\'excédent d\'avant le lot');

		$ePassCancel = PassLib::getById($ePass['id']);
		PaymentLib::fill($ePassCancel);
		PassLib::fillCancel($ePassCancel);

		$this->assertEquals(5.0, $ePassCancel['cCancelEnd']->first()['effects']['walletRefunded'], 'la résiliation aussi');

	}

	/**
	 * Deux livraisons d'un même abonnement remises ensemble par la barre de la page d'une date, une troisième restée
	 * faite : le panneau annonce une fois ce que la cagnotte récupère des deux, et le solde le dit après le geste. 32 €
	 * en six livraisons font 5,33 € chacune.
	 */
	public function testUndoCollectionPanelSaysRefund(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer(['price' => 32.0]));
		$this->credit(40.0);

		$this->assertTrue($this->done($ePass, 1));
		$this->assertTrue($this->done($ePass, 2));
		$this->assertTrue($this->done($ePass, 3));
		$this->assertEquals([15.99, 24.01], [$this->paid($ePass), $this->balance()], 'décor : trois parts débitées');

		$input = $this->getBatchInput([$this->getDelivery($ePass, 1)['id'], $this->getDelivery($ePass, 2)['id']]);

		$this->assertEquals(1, substr_count($this->renderUndoPanel($input), $this->getRefunded(10.66)), 'le panneau dit une fois ce que rendent les deux livraisons');

		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', 'doUpdateConfirmedCollection', 'POST', $input)));
		$this->assertEquals(2, $data->done, 'les deux remises à livrer');
		$this->assertEquals([5.33, 34.67], [$this->paid($ePass), $this->balance()], 'la cagnotte a récupéré ce que le panneau annonçait, la troisième reste réglée');

	}

	/**
	 * Les deux livraisons d'un abonnement terminé, faites le même jour, puis son client abonné de nouveau à la même offre.
	 * La première remise laisse l'autre seule livraison faite de l'abonnement, qui se remet quand même : le panneau annonce
	 * les deux et leurs deux parts, 10 €, que l'envoi rend.
	 */
	public function testUndoCollectionRenewed(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createWalletOffer(['price' => 10.0, 'deliveries' => 2]);

		$ePass = $this->subscribeWallet($eOffer);
		$this->credit(25.0);

		$this->assertTrue($this->done($ePass, 1));
		$this->assertTrue($this->done($ePass, 2));
		$this->assertEquals([Pass::CLOSED, 10.0, 15.0], [PassLib::getById($ePass['id'])['status'], $this->paid($ePass), $this->balance()], 'décor : terminé, deux parts débitées');

		$this->subscribeWallet($eOffer);

		$ids = [$this->getDelivery($ePass, 1)['id'], $this->getDelivery($ePass, 2)['id']];

		$input = $this->getBatchInput($ids);

		$html = $this->renderUndoPanel($input);
		$this->assertEquals($ids, DeliveryLib::decodeIds($this->findRendered($html, 'input[name="deliveries['.self::TODAY.']"]')->getAttribute('value')), 'le panneau annonce les deux');
		$this->assertTrue(str_contains($html, $this->getRefunded(10.0)), 'et leurs deux parts');

		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', 'doUpdateConfirmedCollection', 'POST', $input)));

		$this->assertEquals(2, $data->done, 'les deux remises à livrer');
		$this->assertEquals([Delivery::PLANNED, Delivery::PLANNED], [$this->getDelivery($ePass, 1)['status'], $this->getDelivery($ePass, 2)['status']]);
		$this->assertEquals([0.0, 25.0], [$this->paid($ePass), $this->balance()], 'la cagnotte récupère ce que le panneau disait');

	}

	/**
	 * Le gérant d'une autre structure envoie sa structure et sa date avec l'identifiant d'une livraison faite ici le même
	 * jour, seule puis à côté d'une des siennes. Le fichier et la feuille refusent toute la sélection, un état l'écarte : rien
	 * ne s'écrit ici, et rien ne nomme l'abonné d'ici. Le gérant d'ici, lui, la remet à livrer.
	 */
	public function testOtherStructureRefused(): void {

		$eStructureForeign = \structure\StructureLib::getById(\structure\FixtureLib::F2);
		$eUserForeign = \user\UserLib::getByEmail('decor.f2.admin@example.org');

		if($this->assertDecorPresent($eStructureForeign->notEmpty() and $eUserForeign->notEmpty(), 'la structure '.\structure\FixtureLib::F2.' et son gérant') === FALSE) {
			return;
		}

		// Sans build() : « Livré » demande d'abord les informations légales, que cette structure du décor n'a pas
		\structure\Structure::model()->update($eStructureForeign, ['legalName' => 'Producteur d\'à côté', 'legalCity' => 'Riom', 'siret' => '00000003500014']);

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->credit(25.0);

		$this->assertTrue($this->done($ePass, 1), 'décor : livrée ici');

		$eDelivery = $this->getDelivery($ePass, 1);
		$eStructure = $this->eStructure;

		// Le décor écrit et ouvre les routes sur la structure du test : elle devient l'autre, le temps de ses gestes
		$this->eStructure = $eStructureForeign;

		try {

			\user\ConnectionLib::setOnline($eUserForeign);
			$this->inStructure($eStructureForeign, fn() => $this->assertForeignSelectionRefused($eDelivery));

		} finally {

			$this->eStructure = $eStructure;
			$this->setAdminOnline();

		}

		$eDelivery = $this->getDelivery($ePass, 1);

		$this->assertEquals([Delivery::DONE, \selling\Sale::DELIVERED], [$eDelivery['status'], \selling\SaleLib::getById($eDelivery['sale']['id'])['preparationStatus']], 'la livraison et sa vente n\'ont pas bougé');
		$this->assertEquals([5.0, 20.0], [$this->paid($ePass), $this->balance()], 'ni la cagnotte');

		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', 'doUpdateConfirmedCollection', 'POST', $this->getBatchInput([$eDelivery['id']]))));

		$this->assertEquals(1, $data->done, 'témoin : le gérant d\'ici la remet à livrer');
		$this->assertEquals([0.0, 25.0], [$this->paid($ePass), $this->balance()], 'témoin : et la cagnotte récupère sa part');

	}

	// « Confirmé » de la liste des ventes ouvre le même panneau « Remettre à livrer », par la vente de la livraison
	public function testUndoSalePanelSaysRefund(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->credit(25.0);

		$this->assertTrue($this->done($ePass, 1));
		$this->assertTrue($this->done($ePass, 2));

		$eDelivery = $this->getDelivery($ePass, 2);
		$this->assertTrue($eDelivery['sale']->notEmpty(), 'prémisse : la livraison faite a sa vente');

		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', 'undoSale', 'GET', ['sale' => (string)$eDelivery['sale']['id']])));
		$this->assertEquals(5.0, $data->e['pass']['walletRefunded'], 'le panneau dit la part qui revient, comme depuis l\'abonnement');

	}

	/**
	 * Les gestes de la barre envoyés par le gérant de la structure du test pour `$eDelivery`, d'une autre structure, faite
	 * le même jour qu'une des siennes.
	 */
	private function assertForeignSelectionRefused(Delivery $eDelivery): void {

		$eProduct = $this->createProduct('Salade d\'à côté', [
			'profile' => \product\Product::OTHER,
			'unit' => \product\UnitLib::getOneByStructure($this->eStructure, 'kg'),
			'plant' => new \plant\Plant(),
		]);

		$ePassOwn = $this->subscribe($this->createOffer(['type' => Offer::COUNT], [$eProduct['id'] => 1]), ['startAt' => NULL], $this->getCustomerOther());
		$this->assertTrue($this->done($ePassOwn, 1), 'décor : livrée là-bas le même jour');

		$eDeliveryOwn = $this->getDelivery($ePassOwn, 1);
		$customer = $eDelivery['pass']['customer']->getName();

		foreach(['seule' => [$eDelivery['id']], 'à côté d\'une des siennes' => [$eDeliveryOwn['id'], $eDelivery['id']]] as $case => $ids) {

			foreach(['csv', 'pdf'] as $route) {

				$action = $this->runOpen(fn() => $this->runPage('pass/delivery', $route, 'GET', ['structure' => (string)$this->eStructure['id'], 'date' => self::TODAY, 'ids' => array_map(strval(...), $ids)]));

				$this->assertEquals([\FailAction::class, ['Delivery::selection']], $this->describeAction($action), $route.', '.$case.' : refusée');

				if($action instanceof \FailAction) {
					$this->assertFalse(str_contains(json_encode($action->getFailWatch()->get(), JSON_UNESCAPED_UNICODE), $customer), $route.', '.$case.' : sans nommer l\'abonné');
				}

			}

			// La sienne est déjà livrée : aucun des deux états n'a rien à écrire
			foreach(['doUpdateDeliveredCollection', 'doUpdatePreparedCollection'] as $route) {
				$data = $this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', $route, 'POST', $this->getBatchInput($ids))));
				$this->assertEquals([0, count($ids), TRUE], [$data->done, $data->skipped, $data->cDeliveryUpdated->empty()], $route.', '.$case.' : tout s\'écarte, et personne n\'est nommé');
			}

		}

		$alone = $this->getBatchInput([$eDelivery['id']]);

		$this->assertEquals([\FailAction::class, ['Delivery::selection']], $this->describeAction($this->runOpen(fn() => $this->runPage('pass/delivery', 'undoCollection', 'POST', $alone))), 'le panneau ne s\'ouvre pas sur elle seule');
		$this->assertFalse(str_contains($this->renderUndoPanel($this->getBatchInput([$eDeliveryOwn['id'], $eDelivery['id']])), encode($customer)), 'ni ne la nomme à côté d\'une des siennes');
		$this->assertEquals(0, $this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', 'doUpdateConfirmedCollection', 'POST', $alone)))->done, 'envoyée, elle s\'écarte');

		$this->assertEquals(Delivery::DONE, $this->getDelivery($ePassOwn, 1)['status'], 'la sienne reste livrée');

	}

	// Ce que la barre envoie pour ces livraisons, faites aujourd'hui
	private function getBatchInput(array $ids): array {

		return [
			'structure' => (string)$this->eStructure['id'],
			'deliveries' => [self::TODAY => DeliveryLib::encodeIds($ids)],
		];

	}

	// Ce que le panneau du lot dit de la cagnotte du client du décor
	private function getRefunded(float $amount): string {

		return s("La cagnotte {customer} récupère <b>{amount}</b>.", [
			'customer' => \entry\IntentionUi::of(encode($this->getCustomer()->getName()), lower: FALSE),
			'amount' => \util\TextUi::money($amount),
		]);

	}

	/**
	 * L'état qu'a laissé « Remettre à livrer » avant ce lot : la livraison revenue à faire, sa part restée réglée.
	 */
	private function undoLegacy(Pass $ePass, int $position): void {

		$eDelivery = $this->getDelivery($ePass, $position);
		$eDelivery->merge([
			'status' => Delivery::PLANNED,
			'doneAt' => NULL,
			'doneBy' => new \user\User(),
		]);

		// Écriture directe : `DeliveryLib::undo()` rend désormais la part, et le test pose l'état qu'il laissait avant
		Delivery::model()
			->select(['status', 'doneAt', 'doneBy'])
			->update($eDelivery);

	}

	private function getDelivery(Pass $ePass, int $position): Delivery {
		return $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === $position)->first();
	}

	private function cancel(Pass $ePass, int $position): bool {
		return $this->runOpen(fn() => DeliveryLib::cancel($this->getDelivery($ePass, $position)));
	}

	private function getReason(Pass $ePass): Pass {

		$cDeliveryDone = DeliveryLib::getByPass($ePass)->find(fn(Delivery $e) => $e['status'] === Delivery::DONE);

		return new Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Déménagement',
			'cancelEnd' => $cDeliveryDone->empty() ? 0 : $cDeliveryDone->last()['id'],
		]);

	}

}
?>
