<?php
namespace pass;

/**
 * Les gestes de la barre de sélection de la page d'une date (lot livraisons-page) :
 *
 * - « Livré » marque les livraisons cochées et elles seules. Une déjà livrée, annulée, décalée, d'une autre date ou
 *   d'ailleurs s'écarte et se compte, sans arrêter les autres ;
 * - « Confirmé » ne remet que les livraisons cochées, et écarte la seule livraison d'un abonnement renouvelé, que le panneau
 *   nomme avec sa raison, sans s'ouvrir quand elle est cochée seule ;
 * - avant de remettre à livrer celle d'une offre à la demande, chaque panneau dit qu'elle n'aura plus de date ;
 * - la barre prépare avant la date et livre à partir d'elle, avec le fichier et la feuille ;
 * - le fichier CSV et la feuille de distribution ne portent que les livraisons cochées, toute la date sans elles, et
 *   refusent une livraison hors de la structure ou de la date, la feuille avant de signer son adresse comme sur
 *   l'adresse signée que lit la route distante ;
 * - la feuille de toute la date se signe sans identifiant.
 *
 * Hors de la structure, l'identifiant posté ici est celui qu'aucune livraison ne porte. La vraie livraison d'une autre
 * structure est postée par `WalletUndoCancelTest::testOtherStructureRefused()`.
 *
 * Les abonnés souscrivent le dimanche 29 novembre 2026, à une offre qui livre chaque jeudi à partir du 3 décembre,
 * puis l'horloge passe au jeudi 10 décembre.
 *
 * Lancement : dev/test package=pass file=DeliveryBatch
 */
class DeliveryBatchTest extends DeliveryDateFixtureTest {

	const TODAY = '2026-11-29';
	const DATE = '2026-12-10';
	const BEFORE = '2026-12-03';

	public function testDoneSelected(): void {

		[$eDeliveryFirst, $eDeliverySecond, $eDeliveryThird] = $this->subscribeThree();

		DeliveryLib::done($eDeliveryThird);

		$action = $this->runDone([$eDeliveryFirst['id'], $eDeliveryThird['id']]);

		$this->assertEquals([1, 1], [$this->getViewData($action)->done, $this->getViewData($action)->skipped], 'le message compte la seule livraison que le geste a écrite, et l\'autre à part');
		$this->assertEquals(
			[Delivery::DONE, Delivery::PLANNED, Delivery::DONE],
			[$this->getStatus($eDeliveryFirst), $this->getStatus($eDeliverySecond), $this->getStatus($eDeliveryThird)],
			'la livraison cochée est livrée, celle qui ne l\'est pas reste à livrer, la livrée cochée ne bouge pas'
		);

	}

	public function testDoneAgain(): void {

		[$eDeliveryFirst] = $this->subscribeThree();

		DeliveryLib::done($eDeliveryFirst);

		$sales = \selling\Sale::model()->whereStructure($this->eStructure)->count();

		$data = $this->getViewData($this->runDone([$eDeliveryFirst['id']]));
		$this->assertEquals([0, 1], [$data->done, $data->skipped], 'déjà livrée, elle s\'écarte');
		$this->assertEquals($sales, \selling\Sale::model()->whereStructure($this->eStructure)->count(), 'sans rien écrire');

	}

	/** La deuxième décalée et la troisième annulée depuis l'ouverture : la première passe. */
	public function testDoneChangedSkipped(): void {

		[$eDeliveryFirst, $eDeliverySecond, $eDeliveryThird] = $this->subscribeThree();

		// La page est lue avec les trois livraisons, puis une autre main en change deux
		$ids = [$eDeliveryFirst['id'], $eDeliverySecond['id'], $eDeliveryThird['id']];

		$eDeliverySecond['date'] = '2027-01-14';
		$this->assertTrue(DeliveryLib::move($eDeliverySecond), 'décor : la seconde livraison décalée');

		// `DeliveryLib::cancel()` émettrait l'avoir d'un abonnement facturé, que ce décor n'a pas : seul compte ici l'état
		// que la page relit, posé en direct
		Delivery::model()->update($eDeliveryThird, ['status' => Delivery::CANCELED]);

		$data = $this->getViewData($this->runDone($ids));

		$this->assertEquals([1, 2], [$data->done, $data->skipped], 'une écrite, deux écartées');
		$this->assertEquals([Delivery::DONE, Delivery::PLANNED, Delivery::CANCELED], [$this->getStatus($eDeliveryFirst), $this->getStatus($eDeliverySecond), $this->getStatus($eDeliveryThird)], 'les deux autres ne bougent pas');

		$this->assertSelectionRefused($this->runCsv([$eDeliveryFirst['id'], $eDeliveryThird['id']]), 'le fichier refuse une livraison annulée');

	}

	public function testDoneWithoutSelectionRefused(): void {

		[$eDeliveryFirst] = $this->subscribeThree();

		$this->assertTrue($this->runDone([]) instanceof \NotExpectedAction, 'sans livraison cochée, rien ne se marque');
		$this->assertEquals(Delivery::PLANNED, $this->getStatus($eDeliveryFirst));

	}

	/** Une livraison d'une autre date et un identifiant hors de la structure, à côté d'une de la date. */
	public function testDoneForeignSkipped(): void {

		[$eDeliveryFirst, , , $eDeliveryBefore] = $this->subscribeThree();

		$data = $this->getViewData($this->runDone([$eDeliveryFirst['id'], $eDeliveryBefore['id'], $this->getIdAbsent()]));

		$this->assertEquals([1, 2], [$data->done, $data->skipped], 'une écrite, deux écartées');
		$this->assertEquals([Delivery::DONE, Delivery::PLANNED], [$this->getStatus($eDeliveryFirst), $this->getStatus($eDeliveryBefore)], 'celle de l\'autre date ne bouge pas');

	}

	public function testUndoSelected(): void {

		[$eDeliveryFirst, $eDeliverySecond, $eDeliveryThird] = $this->subscribeThree();

		$this->assertEquals(3, $this->getViewData($this->runDone([$eDeliveryFirst['id'], $eDeliverySecond['id'], $eDeliveryThird['id']]))->done, 'décor : les trois livrées');

		$action = $this->runUndo([$eDeliveryFirst['id'], $eDeliverySecond['id']]);

		$this->assertEquals(2, $this->getViewData($action)->done, 'le message compte les deux livraisons remises');
		$this->assertEquals(
			[Delivery::PLANNED, Delivery::PLANNED, Delivery::DONE],
			[$this->getStatus($eDeliveryFirst), $this->getStatus($eDeliverySecond), $this->getStatus($eDeliveryThird)],
			'les deux cochées sont à livrer, la troisième reste livrée'
		);
		$this->assertEquals(
			[\selling\Sale::CONFIRMED, \selling\Sale::CONFIRMED, \selling\Sale::DELIVERED],
			[$this->getSaleStatus($eDeliveryFirst), $this->getSaleStatus($eDeliverySecond), $this->getSaleStatus($eDeliveryThird)],
			'et leurs ventes les suivent'
		);

	}

	/**
	 * Deux livraisons d'une même date sont dans le même exercice : c'est un abonnement renouvelé qui met une livraison
	 * refusée parmi celles que le geste reprend. Il se remet à livrer, sauf quand c'est la seule livraison de l'abonnement.
	 */
	public function testUndoRenewedSkipped(): void {

		[$eDeliveryFirst, $eDeliverySecond] = $this->subscribeThree();

		$eOffer = $this->createOffer(['name' => 'Panier d\'essai', 'deliveries' => 1, 'weekday' => 4]);
		$eCustomer = $this->createCustomer('Inès', 'Morel');

		$eDeliveryRenewed = $this->getDeliveryAt($this->subscribe($eOffer, ['startAt' => self::DATE], $eCustomer), self::DATE);

		$ids = [$eDeliveryFirst['id'], $eDeliverySecond['id'], $eDeliveryRenewed['id']];

		$this->assertEquals(3, $this->getViewData($this->runDone($ids))->done, 'décor : les trois livrées');

		$this->subscribe($eOffer, ['startAt' => '2026-12-24'], $eCustomer);

		$html = $this->renderUndoPanel($this->getPosted($ids));
		$posted = DeliveryLib::decodeIds($this->findRendered($html, 'input[name="deliveries['.self::DATE.']"]')->getAttribute('value'));

		$this->assertEquals([$eDeliveryFirst['id'], $eDeliverySecond['id']], $posted, 'le panneau ne reprend que les deux livraisons qui acceptent le geste');
		$this->assertTrue(str_contains(self::readRendered($html), 'Reste livrée Inès MOREL , Panier d\'essai Abonnement renouvelé'), 'et dit laquelle reste livrée, avec sa raison');

		$this->assertEquals(2, $this->getViewData($this->runUndo($ids))->done, 'envoyée malgré le panneau, la troisième n\'est pas comptée');
		$this->assertEquals(
			[Delivery::PLANNED, Delivery::PLANNED, Delivery::DONE],
			[$this->getStatus($eDeliveryFirst), $this->getStatus($eDeliverySecond), $this->getStatus($eDeliveryRenewed)],
			'les deux autres sont remises, celle de l\'abonnement renouvelé reste livrée'
		);

		$refused = [\FailAction::class, ['Delivery::selection']];

		$this->assertEquals($refused, $this->describeAction($this->runOpen(fn() => $this->runPage('pass/delivery', 'undoCollection', 'POST', $this->getPosted([$eDeliveryRenewed['id']])))), 'seule cochée, elle ne laisse rien à remettre et le panneau ne s\'ouvre pas');

		$data = $this->getViewData($this->runUndo([$eDeliveryRenewed['id']]));
		$this->assertEquals([0, 1], [$data->done, $data->skipped], 'envoyée seule, elle s\'écarte');
		$this->assertEquals(Delivery::DONE, $this->getStatus($eDeliveryRenewed), 'elle reste livrée');

	}

	/**
	 * La livraison d'une offre à la demande prend sa date en se marquant livrée, et la perd en se remettant à livrer : elle
	 * quitte la page de la date. Celle d'une offre à dates garde la sienne.
	 */
	public function testUndoLosesDate(): void {

		[$eDeliveryDate] = $this->subscribeThree();

		$eDeliveryCount = $this->getDeliveries($this->subscribe($this->createOffer(['name' => 'Carnet du stand', 'type' => Offer::COUNT]), ['startAt' => NULL], $this->createCustomer('Rose', 'Blanc')))->first();

		foreach([$eDeliveryDate, $eDeliveryCount] as $eDelivery) {
			$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : livrée');
		}

		$single = s("La livraison n'aura plus de date.");
		$batch = p("{value} livraison n'aura plus de date et quittera cette page.", "{value} livraisons n'auront plus de date et quitteront cette page.", 1);

		$isSaid = fn(string $panel, array $input, string $text) => str_contains(($panel === 'undoCollection') ? $this->renderUndoPanel($input) : $this->renderPanel('pass/delivery', $panel, $input), $text);

		$this->assertTrue($isSaid('undo', ['id' => (string)$eDeliveryCount['id']], $single), 'le panneau d\'une seule le dit');
		$this->assertTrue($isSaid('correct', ['id' => (string)$eDeliveryCount['id']], $single), '« Corriger une livraison » aussi');
		$this->assertFalse($isSaid('undo', ['id' => (string)$eDeliveryDate['id']], $single), 'témoin : pas pour celle d\'une offre à dates');

		$ids = [$eDeliveryDate['id'], $eDeliveryCount['id']];

		$this->assertTrue($isSaid('undoCollection', $this->getPosted($ids), $batch), 'des deux cochées, une n\'aura plus de date');
		$this->assertFalse($isSaid('undoCollection', $this->getPosted([$eDeliveryDate['id']]), $batch), 'témoin : rien à dire de l\'autre');

		$this->assertEquals(2, $this->getViewData($this->runUndo($ids))->done, 'les deux se remettent');
		$this->assertEquals([self::DATE, NULL], [DeliveryLib::getById($eDeliveryDate['id'])['date'], DeliveryLib::getById($eDeliveryCount['id'])['date']], 'et font ce que le panneau a dit');

	}

	public function testUndoForeignSkipped(): void {

		[$eDeliveryFirst, , , $eDeliveryBefore] = $this->subscribeThree();

		$this->assertEquals(1, $this->getViewData($this->runDone([$eDeliveryFirst['id']]))->done, 'décor : la première livrée');
		$this->assertTrue(DeliveryLib::done($eDeliveryBefore), 'décor : celle du jeudi précédent livrée');
		$this->assertTrue($this->runUndo([]) instanceof \NotExpectedAction, 'sans livraison cochée, rien ne se remet');

		$data = $this->getViewData($this->runUndo([$eDeliveryFirst['id'], $eDeliveryBefore['id'], $this->getIdAbsent()]));

		$this->assertEquals([1, 2], [$data->done, $data->skipped], 'une remise, deux écartées');
		$this->assertEquals([Delivery::PLANNED, Delivery::DONE], [$this->getStatus($eDeliveryFirst), $this->getStatus($eDeliveryBefore)], 'celle de l\'autre date reste livrée');

	}

	/** Trois livraisons à faire : la veille, la barre prépare ; le jour venu, elle livre aussi. Le fichier et la feuille restent. */
	public function testBatchGestures(): void {

		$this->subscribeThree();

		$gestures = ['doUpdateConfirmedCollection', 'undoCollection', 'doUpdatePreparedCollection', 'doUpdateDeliveredCollection', 'csv', 'pdf'];
		$readBatch = fn(string $html): array => array_values(array_unique(array_map(fn(\Dom\Element $field) => $field->getAttribute('data-batch'), iterator_to_array(self::parseRendered($html)->querySelectorAll('.pass-delivery-list input[name="batch[]"]'), FALSE))));

		$html = $this->renderDate(self::DATE)[1];

		$this->assertEquals([$gestures, ['accept-export accept-status accept-delivered accept-prepared']], [$this->getBatchGestures($html), $readBatch($html)], 'le jour venu');

		$this->setClock('2026-12-09');

		$html = $this->renderDate(self::DATE)[1];

		$this->assertEquals([$gestures, ['accept-export accept-status accept-prepared']], [$this->getBatchGestures($html), $readBatch($html)], 'la veille');

	}

	public function testCsvSelected(): void {

		[$eDeliveryFirst, $eDeliverySecond, $eDeliveryThird] = $this->subscribeThree();

		$all = $this->getCsvCustomers([]);
		$this->assertEquals(3, count($all), 'sans sélection, toute la date');

		$first = $this->getCsvCustomers([$eDeliveryFirst['id']]);
		$this->assertEquals(1, count($first), 'la seule livraison cochée');

		$others = $this->getCsvCustomers([$eDeliverySecond['id'], $eDeliveryThird['id']]);
		$this->assertEquals(2, count($others), 'les deux autres livraisons cochées');
		$this->assertEquals([], array_intersect($first, $others), 'aucun client commun aux deux sélections');
		$merged = array_merge($first, $others);
		sort($all);
		sort($merged);
		$this->assertEquals($all, $merged, 'les deux sélections font la date');

		$this->assertSelectionRefused($this->runCsv([$eDeliveryFirst['id'], $this->getIdAbsent()]), 'une livraison hors de la structure');

	}

	public function testCsvOtherDateRefused(): void {

		[$eDeliveryFirst, , , $eDeliveryBefore] = $this->subscribeThree();

		$this->assertSelectionRefused($this->runCsv([$eDeliveryFirst['id'], $eDeliveryBefore['id']]), 'une livraison d\'une autre date');

	}

	public function testPdfSelected(): void {

		[$eDeliveryFirst, $eDeliverySecond] = $this->subscribeThree();

		$this->assertEquals(3, $this->getRemoteData([])->deliveries, 'sans sélection, toute la date');

		$data = $this->getRemoteData([$eDeliveryFirst['id'], $eDeliverySecond['id']]);
		$this->assertEquals(2, $data->deliveries, 'les deux livraisons cochées');
		$this->assertEquals([$eDeliveryFirst['id'], $eDeliverySecond['id']], $this->getDeliveryIds($data->ccDelivery), 'les livraisons cochées et elles seules');

	}

	public function testPdfWholeDateWithoutIds(): void {

		[$eDeliveryFirst, $eDeliverySecond] = $this->subscribeThree();

		$cDeliveryDate = DeliveryLib::getByDate($this->eStructure, self::DATE);
		$cDeliverySelected = $cDeliveryDate->find(fn(Delivery $e) => in_array($e['id'], [$eDeliveryFirst['id'], $eDeliverySecond['id']], TRUE));

		$this->assertEquals([], DeliveryLib::getSheetIds($cDeliveryDate, $cDeliveryDate), 'toute la date cochée, l\'adresse ne porte aucun identifiant');
		$this->assertEquals(3, $this->getRemoteData([])->deliveries, 'et la feuille porte toute la date');

		$ids = DeliveryLib::getSheetIds($cDeliverySelected, $cDeliveryDate);
		sort($ids);

		$this->assertEquals([$eDeliveryFirst['id'], $eDeliverySecond['id']], $ids, 'une sélection partielle garde ses identifiants');
		$this->assertEquals(2, $this->getRemoteData($ids)->deliveries, 'et la feuille reste bornée');

	}

	public function testPdfOutsideRefused(): void {

		[$eDeliveryFirst, , , $eDeliveryBefore] = $this->subscribeThree();

		// La route qui signe juge la sélection avant de lancer la feuille
		$this->assertSelectionRefused($this->runPdf([$eDeliveryFirst['id'], $eDeliveryBefore['id']]), 'une livraison d\'une autre date');
		$this->assertSelectionRefused($this->runPdf([$this->getIdAbsent()]), 'une livraison hors de la structure');

		// Une adresse signée qui porterait une livraison d'une autre date reste bornée à la date de l'adresse
		$this->assertSelectionRefused($this->runRemote([$eDeliveryFirst['id'], $eDeliveryBefore['id']]), 'l\'adresse signée ne sort que les livraisons de sa date');

	}

	public function testPdfUrlSigned(): void {

		[$eDeliveryFirst] = $this->subscribeThree();

		$url = \Lime::signRemote('selling', DeliveryUi::getPdfUrl($this->eStructure, self::DATE, [$eDeliveryFirst['id']]));

		$get = [];
		parse_str(parse_url($url, PHP_URL_QUERY), $get);

		$this->assertEquals([(string)$eDeliveryFirst['id']], $get['ids'], 'l\'adresse porte la sélection');

		// La signature couvre la sélection : une livraison ajoutée à l'adresse la rend invalide
		$get['ids'][] = (string)($eDeliveryFirst['id'] + 1);

		$this->assertFalse($this->verify($url, $get), 'une sélection changée après la signature');
		parse_str(parse_url($url, PHP_URL_QUERY), $get);
		$this->assertTrue($this->verify($url, $get), 'témoin : l\'adresse telle que signée');

	}

	/**
	 * Trois abonnés livrés ce jeudi, dans l'ordre de leur souscription, puis la livraison du jeudi précédent du premier,
	 * encore à livrer.
	 *
	 * @return array{0: Delivery, 1: Delivery, 2: Delivery, 3: Delivery}
	 */
	private function subscribeThree(): array {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer([
			'name' => 'Panier du jeudi',
			'deliveries' => 4,
			'weekday' => 4,
		]);

		$cDeliveryFirst = $this->getDeliveries($this->subscribe($eOffer, ['startAt' => self::BEFORE]));
		$cDeliverySecond = $this->getDeliveries($this->subscribe($eOffer, ['startAt' => self::DATE], $this->getCustomerOther()));
		$cDeliveryThird = $this->getDeliveries($this->subscribe($eOffer, ['startAt' => self::DATE], $this->createCustomer('Zoé', 'Aubert')));

		$eDeliveryBefore = $cDeliveryFirst->find(fn(Delivery $e) => $e['date'] === self::BEFORE)->first();
		$eDeliveryFirst = $cDeliveryFirst->find(fn(Delivery $e) => $e['date'] === self::DATE)->first();
		$eDeliverySecond = $cDeliverySecond->find(fn(Delivery $e) => $e['date'] === self::DATE)->first();
		$eDeliveryThird = $cDeliveryThird->find(fn(Delivery $e) => $e['date'] === self::DATE)->first();

		$this->setClock(self::DATE);

		$this->assertTrue($eDeliveryBefore !== NULL and $eDeliveryFirst !== NULL and $eDeliverySecond !== NULL and $eDeliveryThird !== NULL, 'décor : trois livraisons le 10 décembre, une le 3');

		return [$eDeliveryFirst, $eDeliverySecond, $eDeliveryThird, $eDeliveryBefore];

	}

	private function getSaleStatus(Delivery $eDelivery): string {
		return DeliveryLib::getById($eDelivery['id'])['sale']['preparationStatus'];
	}

	// Les gestes de la barre de sélection, par leur route et dans leur ordre
	private function getBatchGestures(string $html): array {

		preg_match_all('/<a data-ajax="\/pass\/delivery:(\w+)/', strstr($html, 'id="batch-pass-delivery"'), $matches);

		return $matches[1];

	}

	private function verify(string $url, array $get): bool {
		return \Lime::verifyRemote('selling', parse_url($url, PHP_URL_PATH), $get);
	}

}
