<?php
namespace pass;

/**
 * Les trois panneaux dont le geste ferme ce que leur lecture juge : « Résilier », « Rembourser » et « Annuler une
 * livraison ». Ouvert par son adresse, un panneau est la page entière, sans fiche dessous, et le
 * rechargement qui suivait son geste redemandait son adresse en ajax (`renderRedirect()`,
 * `framework/util/static/js/ajax.js`), refusée par la lecture sur l'état que le geste venait de produire. Chaque
 * panneau suit ici la même suite :
 *
 * 1. la lecture ne pose l'origine qu'en page entière, le panneau ouvert par-dessus la fiche n'en pose pas ;
 * 2. le geste qui poste l'origine mène à la fiche avec son succès, et s'écrit une fois ;
 * 3. le même geste envoyé une seconde fois est refusé par la chaine d'erreur, sans rien écrire ;
 * 4. la lecture rouverte sur l'état atteint, en ajax comme en page entière, mène à la fiche ;
 * 5. le geste sans origine, depuis la fiche, la recharge comme avant.
 *
 * Lancement : dev/test package=pass file=PanelClosed
 */
class PanelClosedTest extends PassFixtureTest {

	public function testCancel(): void {

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL]);
		$posted = ['id' => $ePass['id'], 'end' => 0, 'canceledReason' => ''];

		$this->assertOrigins('pass/pass', 'cancel', ['id' => $ePass['id']]);

		$this->assertEquals(
			[\RedirectAction::class, PassUi::url($ePass).'?success=pass\Pass::canceled', 'HTTP/1.1 302 Found'],
			$this->describeAction($this->runPageAs('ajax', 'pass/pass', 'doCancel', 'POST', $posted + ['origin' => 'pass'])),
			'le geste en page entière mène à la fiche'
		);

		$ePassCanceled = PassLib::getById($ePass['id']);
		$this->assertEquals(Pass::CANCELED, $ePassCanceled['status'], 'résilié');

		$traces = $this->getTraces();

		$this->assertEquals(
			[\FailAction::class, ['Pass::cancel']],
			$this->describeAction($this->runPageAs('ajax', 'pass/pass', 'doCancel', 'POST', $posted + ['origin' => 'pass'])),
			'le second envoi est refusé'
		);

		$this->assertEquals($traces, $this->getTraces(), 'le second envoi n\'écrit rien');
		$this->assertEquals($ePassCanceled['canceledAt'], PassLib::getById($ePass['id'])['canceledAt'], 'la résiliation garde sa date');

		$this->assertReopenedToPass('pass/pass', 'cancel', ['id' => $ePass['id']], $ePass);

		// Sans livraison à venir, un abonnement qui n'est pas résilié dit son refus
		$ePassDone = $this->subscribe($this->createCountOffer(), ['startAt' => NULL]);

		foreach($this->getDeliveries($ePassDone) as $eDelivery) {
			$this->assertTrue($this->runOpen(fn() => DeliveryLib::done($eDelivery)), 'décor : livraison faite');
		}

		$this->assertEquals([\FailAction::class, ['Pass::cancel']], $this->describeAction($this->runPageAs('http', 'pass/pass', 'cancel', 'GET', ['id' => $ePassDone['id']])), 'un autre état fermé dit son refus');

		// Depuis la fiche, la fiche se recharge
		$ePassFromRecord = $this->subscribe($this->createCountOffer(), ['startAt' => NULL]);

		$this->assertEquals(
			[\ReloadAction::class, 'Pass::canceled'],
			$this->describeAction($this->runPageAs('ajax', 'pass/pass', 'doCancel', 'POST', ['id' => $ePassFromRecord['id'], 'end' => 0, 'canceledReason' => ''])),
			'depuis la fiche'
		);

	}

	/**
	 * Le trop-perçu d'une livraison annulée sur un abonnement réglé, remboursé par le panneau. Le second envoi ne crée
	 * ni vente, ni facture, ni règlement, ni mouvement de cagnotte sur la structure.
	 */
	public function testRefund(): void {

		$ePass = $this->createOverpaid();
		$posted = ['id' => $ePass['id']] + $this->getRefundPosted($this->getOverpaid($ePass));

		$this->assertOrigins('pass/pass', 'refund', ['id' => $ePass['id']]);

		$traces = $this->getTraces();

		$this->assertEquals(
			[\RedirectAction::class, PassUi::url($ePass).'?success=pass\Pass::refunded', 'HTTP/1.1 302 Found'],
			$this->describeAction($this->runPageAs('ajax', 'pass/pass', 'doRefund', 'POST', $posted + ['origin' => 'pass'])),
			'le geste en page entière mène à la fiche'
		);

		$tracesRefunded = $this->getTraces();

		$this->assertEquals($traces['payment'] + 1, $tracesRefunded['payment'], 'un remboursement noté');
		$this->assertEquals(0.0, $this->getOverpaid($ePass), 'plus de trop-perçu');

		$this->assertEquals(
			[\FailAction::class, ['Pass::refund']],
			$this->describeAction($this->runPageAs('ajax', 'pass/pass', 'doRefund', 'POST', $posted + ['origin' => 'pass'])),
			'le second envoi est refusé'
		);

		$this->assertEquals($tracesRefunded, $this->getTraces(), 'le second envoi ne crée ni avoir, ni facture, ni remboursement, ni mouvement de cagnotte');

		$this->assertReopenedToPass('pass/pass', 'refund', ['id' => $ePass['id']], $ePass);

		$ePassFromRecord = $this->createOverpaid();

		$this->assertEquals(
			[\ReloadAction::class, 'Pass::refunded'],
			$this->describeAction($this->runPageAs('ajax', 'pass/pass', 'doRefund', 'POST', ['id' => $ePassFromRecord['id']] + $this->getRefundPosted($this->getOverpaid($ePassFromRecord)))),
			'depuis la fiche'
		);

	}

	public function testCancelDelivery(): void {

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL] + $this->getPaid(\Clock::date()));
		$eDelivery = $this->getDelivery($ePass, 3);

		$this->assertOrigins('pass/delivery', 'cancel', ['id' => $eDelivery['id']]);

		$this->assertEquals(
			[\RedirectAction::class, PassUi::url($ePass).'?success=pass\Delivery::canceled', 'HTTP/1.1 302 Found'],
			$this->describeAction($this->runPageAs('ajax', 'pass/delivery', 'doCancel', 'POST', ['id' => $eDelivery['id'], 'origin' => 'pass'])),
			'le geste en page entière mène à la fiche'
		);

		$this->assertEquals(Delivery::CANCELED, $this->getDelivery($ePass, 3)['status'], 'annulée');

		$traces = $this->getTraces();

		$this->assertEquals(
			[\FailAction::class, ['Delivery::cancel']],
			$this->describeAction($this->runPageAs('ajax', 'pass/delivery', 'doCancel', 'POST', ['id' => $eDelivery['id'], 'origin' => 'pass'])),
			'le second envoi est refusé'
		);

		$this->assertEquals($traces, $this->getTraces(), 'le second envoi n\'écrit rien');
		$this->assertEquals(1, \selling\Sale::model()->whereDuplicateOf($ePass['sale'])->count(), 'un seul avoir');

		$this->assertReopenedToPass('pass/delivery', 'cancel', ['id' => $eDelivery['id']], $ePass);

		// L'adresse sur une livraison, une autre choisie dans la liste : l'adresse rouverte propose encore la sienne
		$eDeliveryAddress = $this->getDelivery($ePass, 4);
		$eDeliveryChosen = $this->getDelivery($ePass, 5);

		$this->assertEquals(
			[\RedirectAction::class, PassUi::url($ePass).'?success=pass\Delivery::canceled', 'HTTP/1.1 302 Found'],
			$this->describeAction($this->runPageAs('ajax', 'pass/delivery', 'doCancel', 'POST', ['id' => $eDeliveryChosen['id'], 'origin' => 'pass'])),
			'une autre livraison que celle de l\'adresse'
		);

		$this->assertEquals(Delivery::PLANNED, $this->getDelivery($ePass, 4)['status'], 'la livraison de l\'adresse reste à faire');
		$this->assertTrue($this->getViewData($this->runPageAs('http', 'pass/delivery', 'cancel', 'GET', ['id' => $eDeliveryAddress['id']]))->cDelivery->offsetExists($eDeliveryAddress['id']), 'l\'adresse rouverte propose la sienne');

		// Une livraison faite dit son refus
		$eDeliveryDone = $this->getDelivery($ePass, 1);
		$this->assertTrue($this->runOpen(fn() => DeliveryLib::done($eDeliveryDone)), 'décor : livraison faite');

		$this->assertEquals([\FailAction::class, ['Delivery::cancel']], $this->describeAction($this->runPageAs('http', 'pass/delivery', 'cancel', 'GET', ['id' => $eDeliveryDone['id']])), 'un autre état fermé dit son refus');

		$this->assertEquals(
			[\ReloadAction::class, 'Delivery::canceled'],
			$this->describeAction($this->runPageAs('ajax', 'pass/delivery', 'doCancel', 'POST', ['id' => $this->getDelivery($ePass, 6)['id']])),
			'depuis la fiche'
		);

	}

	// Le droit se juge avant l'état : un compte qui n'écrit pas sur l'abonnement apprend son refus, pas la fiche
	public function testRightBeforeState(): void {

		$ePassPaid = $this->subscribe($this->createCountOffer(), ['startAt' => NULL] + $this->getPaid(\Clock::date()));
		$eDelivery = $this->getDelivery($ePassPaid, 3);

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::cancel($eDelivery)), 'décor : livraison annulée');

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL]);
		$this->assertTrue($this->runOpen(fn() => PassLib::cancel(new Pass(['id' => $ePass['id'], 'canceledReason' => 'Déménagement', 'cancelEnd' => 0]))), 'décor : résilié');

		$eUserOnline = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($this->getUser());

		try {

			foreach([
				['pass/pass', 'cancel', $ePass['id']],
				['pass/pass', 'refund', $ePass['id']],
				['pass/delivery', 'cancel', $eDelivery['id']],
			] as [$page, $action, $id]) {
				$this->assertEquals([\NotAllowedAction::class], $this->describeAction($this->runPageAs('http', $page, $action, 'GET', ['id' => $id])), $page.':'.$action);
			}

		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
		}

	}

	/**
	 * La page entière seule pose l'origine, et le formulaire la poste : ouvert par-dessus la fiche, le panneau la
	 * recharge. Le champ se lit dans le rendu parce que le geste en dépend.
	 */
	private function assertOrigins(string $page, string $action, array $get): void {

		$this->assertEquals('pass', $this->getViewData($this->runPageAs('http', $page, $action, 'GET', $get))->origin, $page.':'.$action.' en page entière');
		$this->assertEquals('', $this->getViewData($this->runPageAs('ajax', $page, $action, 'GET', $get))->origin, $page.':'.$action.' par-dessus la fiche');

		$this->assertTrue(str_contains($this->renderPanel($page, $action, $get), 'name="origin" type="hidden" value="pass"'), $page.':'.$action.' poste l\'origine');

	}

	// Rouvert sur l'état que son geste a produit, par le rechargement ou par F5, le panneau mène à la fiche
	private function assertReopenedToPass(string $page, string $action, array $get, Pass $ePass): void {

		foreach(['ajax', 'http'] as $requestedWith) {

			$this->assertEquals(
				[\RedirectAction::class, PassUi::url($ePass), 'HTTP/1.1 302 Found'],
				$this->describeAction($this->runPageAs($requestedWith, $page, $action, 'GET', $get)),
				$page.':'.$action.' rouvert en '.$requestedWith
			);

		}

	}

	// Ce que la structure du décor porte de ventes, de factures, de règlements et de mouvements de cagnotte
	private function getTraces(): array {

		return [
			'sale' => \selling\Sale::model()->whereStructure($this->eStructure)->count(),
			'invoice' => \selling\Invoice::model()->whereStructure($this->eStructure)->count(),
			'payment' => \payment\Payment::model()->whereStructure($this->eStructure)->count(),
			'wallet' => \payment\Wallet::model()->whereStructure($this->eStructure)->count(),
		];

	}

	// Un abonnement réglé dont une livraison annulée laisse un trop-perçu, remboursable sans attendre sa fin
	private function createOverpaid(): Pass {

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL] + $this->getPaid(\Clock::date()));

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::cancel($this->getDelivery($ePass, 3))), 'décor : livraison annulée');
		$this->assertTrue($this->getOverpaid($ePass) > 0.0, 'décor : un trop-perçu');

		return $ePass;

	}

	private function getOverpaid(Pass $ePass): float {

		$ePass = PassLib::getById($ePass['id']);

		return PaymentLib::getOverpaid($ePass, \selling\SaleLib::getById($ePass['sale']['id']));

	}

	private function getDelivery(Pass $ePass, int $position): Delivery {
		return $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === $position)->first();
	}

	private function createCountOffer(): Offer {
		return $this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]);
	}

}
?>
