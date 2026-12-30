<?php
namespace pass;

/**
 * Un abonnement résilié à une livraison à venir court encore jusqu'à elle, et se dit pourtant Résilié dès que la
 * résiliation est enregistrée (`Pass::getStatusShown()`) : dans les commandes du client, sur la commande de sa
 * souscription, sur la carte de son espace client, sur la fiche de la structure et dans sa liste d'abonnés, et dans le
 * refus d'une nouvelle souscription. Sans résiliation, il garde son état.
 *
 * Le client lit une pastille. La structure, à qui l'état ne demande aucun geste, le lit sous le titre de la fiche, avec son
 * jour, et atténué après le nom de l'abonné.
 *
 * Le rendu est lu parce que l'état dit au client est la promesse ; sa forme se juge dans Chrome.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=pass file=CanceledShown
 */
class CanceledShownTest extends PassFixtureTest {

	public function testActive(): void {

		$ePass = $this->subscribe($this->createOffer());

		$this->assertEquals([
			'commandes' => Pass::ACTIVE,
			'commande' => [TRUE, FALSE],
			'espace client' => [FALSE, FALSE],
			'fiche' => [FALSE, FALSE],
			'abonnés' => [FALSE, FALSE],
		], $this->getShown($ePass), 'en cours, la carte et la fiche ne disent pas l\'état');

	}

	public function testCanceledWithDeliveriesLeft(): void {

		$ePass = $this->subscribe($this->createOffer());
		$cDelivery = DeliveryLib::getByPass($ePass);

		$this->assertTrue(PassLib::cancel(new Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Motif du producteur',
			'cancelEnd' => $cDelivery->find(fn(Delivery $e) => $e['position'] === 3)->first()['id'],
		])), 'décor : résilié après la 3e livraison, à venir');

		$this->assertEquals(Pass::ACTIVE, PassLib::getById($ePass['id'])['status'], 'témoin : l\'abonnement court jusqu\'à elle');

		$this->assertEquals([
			'commandes' => Pass::CANCELED,
			'commande' => [FALSE, TRUE],
			'espace client' => [FALSE, TRUE],
			'fiche' => [FALSE, TRUE],
			'abonnés' => [FALSE, TRUE],
		], $this->getShown($ePass), 'résilié partout où l\'état se lit');

		$html = $this->runAs($this->getUser(), fn() => $this->renderView('selling/order', '/commande/{id}', ['id' => (string)$ePass['sale']['id']])[1]);
		$htmlRecord = $this->runAs($this->getAdmin(), fn() => $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']])[1]);

		$this->assertTrue(str_contains($htmlRecord, 'Motif du producteur'), 'témoin : la structure lit son motif');
		$this->assertFalse(str_contains($html, 'Motif du producteur'), 'le client ne le lit pas');

	}

	/**
	 * Tant que l'abonnement résilié court, le client n'en souscrit pas un second : le refus le dit résilié, au
	 * formulaire, sous le verrou de l'offre et dans le panneau d'un groupe. Sans résiliation, il a déjà l'abonnement.
	 */
	public function testSubscribeAgain(): void {

		$eOffer = $this->createOffer();

		// Construite avant l'abonnement qui la refuse, comme par un second envoi simultané
		$ePassLate = $this->buildPass($eOffer);
		$ePass = $this->subscribe($eOffer);

		$this->assertRefusal($eOffer, $ePassLate, 'duplicate', ' a déjà cet abonnement.');

		$cDelivery = DeliveryLib::getByPass($ePass);

		$this->assertTrue(PassLib::cancel(new Pass([
			'id' => $ePass['id'],
			'canceledReason' => NULL,
			'cancelEnd' => $cDelivery->find(fn(Delivery $e) => $e['position'] === 3)->first()['id'],
		])), 'décor : résilié après la 3e livraison, à venir');

		$this->assertRefusal($eOffer, $ePassLate, 'canceled', ' a un abonnement résilié qui n\'est pas terminé.');

		$eCustomer = $this->getCustomer();
		$cDelivery = DeliveryLib::getByPass($ePass);

		foreach([[1, 'canceled'], [2, NULL]] as [$position, $refusal]) {

			Delivery::model()->update($cDelivery->find(fn(Delivery $e) => $e['position'] === $position)->first(), ['status' => Delivery::DONE, 'doneAt' => \Clock::date()]);

			$this->assertEquals($refusal, PassLib::getRunningRefusal($eOffer, $eCustomer), $position.' livraison(s) faite(s) sur 3, le refus se lève avant la dernière');

		}

	}

	/**
	 * Le nom d'un client dans une liste, avec l'état de son abonnement quand il ne court plus.
	 */
	public function testCustomer(): void {

		$getCustomer = fn(string $status, ?string $canceledAt): string => PassUi::getCustomer(new Pass([
			'status' => $status,
			'canceledAt' => $canceledAt,
			'customer' => $this->getCustomer(),
		]));

		$name = encode($this->getCustomer()->getName());

		$this->assertEquals($name, $getCustomer(Pass::ACTIVE, NULL), 'en cours, le nom seul');
		$this->assertEquals($name.' <span class="color-muted">terminé</span>', $getCustomer(Pass::CLOSED, NULL), 'terminé');
		$this->assertEquals($name.' <span class="color-muted">résilié</span>', $getCustomer(Pass::ACTIVE, '2026-12-05 10:00:00'), 'résilié et encore livré');

	}

	private function assertRefusal(Offer $eOffer, Pass $ePassLate, string $step, string $annotation): void {

		$eCustomer = $this->getCustomer();

		$this->setContracts();

		$action = $this->runAs($this->getAdmin(), fn() => $this->runOpen(fn() => $this->runPage('pass/pass', 'doCreateCollection', 'POST', [
			'offer' => (string)$eOffer['id'],
			'customers' => [(string)$eCustomer['id']],
			'startAt' => $ePassLate['startAt'],
			'price' => (string)$eOffer['price'],
		])));

		$this->assertEquals(['Pass::customer.'.$step, 'Pass::customersCollection'], array_column($action->getFailWatch()->get(), 1), $step.' : le formulaire');

		$fw = new \FailWatch();

		try {
			PassLib::subscribe($ePassLate);
		} catch(\FailAction) {
		}

		$this->assertEquals(['Pass::customer.'.$step], array_column($fw->get(), 1), $step.' : sous le verrou de l\'offre');

		$eCustomer['groups'] = [$this->getCustomerGroup()['id']];
		\selling\CustomerLib::update($eCustomer, ['groups']);

		$html = $this->runAs($this->getAdmin(), fn() => $this->renderPanel('pass/pass', 'createCollection', ['offer' => (string)$eOffer['id'], 'group' => (string)$this->getCustomerGroup()['id']]));

		$this->assertTrue(str_contains($html, encode($eCustomer->getName()).$annotation), $step.' : le panneau du groupe');

	}

	private function buildPass(Offer $eOffer): Pass {

		$ePass = new Pass([
			'structure' => $this->eStructure,
			'offer' => $eOffer,
		]);

		$fw = new \FailWatch();

		$ePass->build(PassLib::getPropertiesCreate(), [
			'customer' => $this->getCustomer()['id'],
			'startAt' => OfferLib::getStarts($eOffer)[0],
			'price' => $eOffer['price'],
		], new \PropertyList('create'));

		PassLib::buildPayment($ePass, []);

		$this->assertTrue($fw->ok(), 'témoin : sans abonnement, le client souscrit');

		return $ePass;

	}

	// Un abonnement terminé sans résiliation reste Terminé
	public function testClosed(): void {

		$this->assertEquals(Pass::CLOSED, new Pass(['status' => Pass::CLOSED, 'canceledAt' => NULL])->getStatusShown());

	}

	// L'état lu dans la liste des commandes, puis, écran par écran, s'il dit En cours et s'il dit Résilié
	private function getShown(Pass $ePass): array {

		$active = PassUi::p('status')->values[Pass::ACTIVE];
		$canceled = PassUi::p('status')->values[Pass::CANCELED];

		$badges = fn(string $html) => [
			str_contains($html, 'badge-dot">'.$active.'</span>'),
			str_contains($html, 'badge-dot">'.$canceled.'</span>'),
		];

		[$dataList, $htmlOrder, $cPass] = $this->runAs($this->getUser(), fn() => [
			$this->renderView('selling/order', '/commandes/particuliers', [])[0],
			$this->renderView('selling/order', '/commande/{id}', ['id' => (string)$ePass['sale']['id']])[1],
			PassLib::getByUser($this->getUser()),
		]);

		$eSale = $dataList->cSale->find(fn(\selling\Sale $e) => $e->is($ePass['sale']))->first();

		$ePassRecord = $this->runAs($this->getAdmin(), fn() => $this->getRecordData($ePass));

		$this->setContracts();
		$htmlConsole = $this->runAs($this->getAdmin(), fn() => $this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id'], 'tab' => 'passes'])[1]);
		$row = $this->findRendered($htmlConsole, '.util-table-row:has(a[href="'.PassUi::url($ePass).'?origin=console"])')->innerHTML;
		$this->assertTrue(str_contains($row, encode($ePass['customer']->getName())), 'témoin : l\'abonné est dans la liste de la structure');

		$title = PassUi::getTitle($ePassRecord);

		return [
			'commandes' => $eSale['ePassStatus']->getStatusShown(),
			'commande' => $badges($htmlOrder),
			'espace client' => $badges(new SubscribeUi()->getHome(new \Collection([$cPass[$ePass['id']]]), new \Collection())),
			'fiche' => [str_contains($title, $active), str_contains($title, '<b>'.s("Résilié le {value}", \util\DateUi::numeric(substr($ePassRecord['canceledAt'] ?? '', 0, 10))).'</b>')],
			'abonnés' => [str_contains($row, '<span class="color-muted">'.lcfirst($active).'</span>'), str_contains($row, '<span class="color-muted">'.lcfirst($canceled).'</span>')],
		];

	}

	private function runAs(\user\User $eUser, \Closure $run): mixed {

		$eUserOnline = \user\ConnectionLib::getOnline();

		try {
			\user\ConnectionLib::setOnline($eUser);
			return $run();
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
		}

	}

}
?>
