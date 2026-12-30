<?php
namespace pass;

require_once __DIR__.'/StatusMessageFixture.php';

/**
 * « Préparé » et « Confirmé » sur les livraisons d'un abonnement (`DeliveryLib::updateSaleStatus()`), par la page d'une date et par
 * la pastille d'une date de l'onglet « Livraisons » :
 *
 * - préparée, une livraison sans vente en reçoit une, déjà préparée, à sa date et à son montant ; celle qui en a une la garde, et
 *   rejouer le geste n'en crée pas une seconde ;
 * - de retour à Confirmé, la vente reste ; livrée puis reprise, elle revient à Confirmé ;
 * - le menu d'une pastille ne touche que ses livraisons : celle passée entre-temps à un autre état s'écarte et se compte ;
 * - décalée, la livraison préparée le reste, à sa nouvelle date ;
 * - un client désactivé dont la vente reste à créer refuse le geste avant la première écriture, et « Créer les ventes » passe
 *   les autres en le nommant ;
 * - préparée, une livraison n'est plus à préparer ; ses produits sont au stock à venir, qu'un changement d'état ne bouge plus ;
 * - une préparée que le panneau a annoncée, livrée avant l'envoi, reste livrée ;
 * - un état de départ inconnu refuse l'envoi ;
 * - aucun de ces gestes n'écrit au client ;
 * - plus de mille livraisons tiennent dans une valeur, et l'envoi entier a une limite.
 *
 * Quatre abonnés souscrivent le dimanche 29 novembre 2026 à une offre qui livre chaque jeudi à partir du 10 décembre, la
 * livraison à 7,50 €. L'horloge passe au 10.
 *
 * Lancement : dev/test package=pass file=DeliverySaleStatus
 */
class DeliverySaleStatusTest extends DeliveryDateFixtureTest {

	use StatusMessageFixture;

	const SUBSCRIBED = '2026-11-29';

	/** Les quatre livraisons, dont une a déjà sa vente, préparées deux fois. */
	public function testPrepared(): void {

		$deliveries = $this->subscribeFour();
		$ids = $this->getListIds($deliveries);

		$this->assertTrue(DeliveryLib::updateSaleStatus($deliveries[0], \selling\Sale::PREPARED), 'décor : la première préparée');
		$this->assertTrue(DeliveryLib::updateSaleStatus($this->reload($deliveries[0]), \selling\Sale::CONFIRMED), 'décor : puis confirmée, sa vente créée');

		$eSale = $this->reload($deliveries[0])['sale'];
		$sales = $this->countSales();

		$this->assertEquals([4, 0], $this->change('doUpdatePreparedCollection', $ids), 'les quatre');
		$this->assertEquals($sales + 3, $this->countSales(), 'trois ventes créées');
		$this->assertTrue($this->reload($deliveries[0])['sale']->is($eSale), 'la première garde la sienne');
		$this->assertEquals(array_fill(0, 4, [\selling\Sale::PREPARED, self::DATE, 7.5]), array_map($this->readSale(...), $deliveries), 'toutes préparées, à la date et au montant');
		$this->assertEquals(array_fill(0, 4, Delivery::PLANNED), array_map($this->getStatus(...), $deliveries), 'toujours à livrer');

		$this->assertEquals([0, 4], $this->change('doUpdatePreparedCollection', $ids), 'une seconde fois, toutes s\'écartent');
		$this->assertEquals($sales + 3, $this->countSales(), 'aucune vente de plus');

	}

	/** Lue sans vente, la livraison en reçoit une de « Créer les ventes » avant le verrou. */
	public function testSaleBornMeanwhile(): void {

		[$eDelivery] = $this->subscribeFour();

		$eDeliveryRead = $this->reload($eDelivery);

		$this->assertEquals(4, DeliveryLib::createSales($this->eStructure, self::DATE), 'décor : sa vente nait ailleurs');

		$sales = $this->countSales();

		$this->assertTrue(DeliveryLib::updateSaleStatus($eDeliveryRead, \selling\Sale::PREPARED), 'préparée');
		$this->assertEquals([$sales, \selling\Sale::PREPARED], [$this->countSales(), $this->readSale($eDelivery)[0]], 'par la vente née, sans seconde');

	}

	/** Préparée, confirmée, préparée, livrée, puis reprise : la même vente du début à la fin. */
	public function testRoundTrip(): void {

		[$eDelivery] = $this->subscribeFour();
		$id = $eDelivery['id'];

		$this->assertEquals([1, 0], $this->change('doUpdatePreparedCollection', [$id]), 'préparée');

		$eSale = $this->reload($eDelivery)['sale'];

		$this->assertEquals([1, 0], $this->change('doUpdateConfirmedCollection', [$id]), 'de retour à Confirmé');
		$this->assertEquals([\selling\Sale::CONFIRMED, Delivery::PLANNED], [$this->readSale($eDelivery)[0], $this->getStatus($eDelivery)], 'sa vente reste');

		$this->change('doUpdatePreparedCollection', [$id]);

		$this->assertEquals([1, 0], $this->change('doUpdateDeliveredCollection', [$id]), 'livrée depuis Préparé');
		$this->assertEquals([\selling\Sale::DELIVERED, Delivery::DONE], [$this->readSale($eDelivery)[0], $this->getStatus($eDelivery)], 'sa vente avec elle');

		$this->assertEquals([1, 0], $this->change('doUpdateConfirmedCollection', [$id]), 'reprise');
		$this->assertEquals([\selling\Sale::CONFIRMED, Delivery::PLANNED], [$this->readSale($eDelivery)[0], $this->getStatus($eDelivery)], 'à Confirmé, et non à Préparé');
		$this->assertTrue($this->reload($eDelivery)['sale']->is($eSale), 'toujours la même vente');

	}

	/** Une préparée et deux livrées, reprises ensemble par la barre de la date. */
	public function testUndoMixed(): void {

		$deliveries = $this->subscribeFour();
		$ids = $this->getListIds($deliveries);

		$this->change('doUpdatePreparedCollection', [$ids[1]]);
		$this->assertEquals([2, 0], $this->change('doUpdateDeliveredCollection', [$ids[2], $ids[3]]), 'décor : deux livrées');

		$html = $this->renderUndoPanel($this->getPosted(array_slice($ids, 1)));

		$this->assertTrue(str_contains(self::readRendered($html), 'Les 3 ventes repassent à l\'état Confirmé.'), 'le panneau compte la préparée et les livrées');

		$action = $this->runUndo(array_slice($ids, 1));

		$this->assertEquals(['Les 3 livraisons sont repassées à Confirmé.'], $this->readMessages($action, 'doUpdateConfirmedCollection'), 'le message aussi');
		$this->assertEquals(array_fill(0, 3, [\selling\Sale::CONFIRMED, self::DATE, 7.5]), array_map($this->readSale(...), array_slice($deliveries, 1)), 'les trois ventes sont confirmées');
		$this->assertTrue($this->reload($deliveries[0])['sale']->empty(), 'celle qui n\'était pas cochée n\'a rien reçu');

	}

	/** Le panneau s'ouvre sur une préparée et une livrée, et un collègue livre la première avant l'envoi. */
	public function testUndoPreparedDeliveredMeanwhile(): void {

		$deliveries = array_slice($this->subscribeFour(), 0, 2);
		$ids = $this->getListIds($deliveries);

		$this->change('doUpdatePreparedCollection', [$ids[0]]);
		$this->assertTrue(DeliveryLib::done($this->reload($deliveries[1])), 'décor : la seconde livrée');

		$input = $this->getPosted($ids);
		$prepared = $this->findRendered($this->renderUndoPanel($input), 'input[name="prepared"]')->getAttribute('value');

		$this->assertEquals([$ids[0]], DeliveryLib::decodeIds($prepared), 'le panneau envoie la préparée à part');

		$this->assertTrue(DeliveryLib::done($this->reload($deliveries[0])), 'décor : le collègue la livre');

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doUpdateConfirmedCollection', 'POST', $input + ['prepared' => $prepared]));

		$this->assertEquals([Delivery::DONE, Delivery::PLANNED], array_map($this->getStatus(...), $deliveries), 'elle reste livrée, l\'annoncée est reprise');
		$this->assertTrue(str_ends_with($this->readMessages($action, 'doUpdateConfirmedCollection')[0] ?? '', 'est repassée à Confirmé. Une livraison a changé entre-temps et n\'a pas été modifiée.'), 'le message compte l\'écartée');

		$this->assertEquals([1, 0], $this->change('doUpdateConfirmedCollection', [$ids[0]]), 'témoin : annoncée livrée, elle se reprend');

	}

	public function testUnknownFrom(): void {

		$deliveries = array_slice($this->subscribeFour(), 0, 1);
		$ids = $this->getListIds($deliveries);

		$this->assertTrue(DeliveryLib::done($this->reload($deliveries[0])), 'décor : livrée');

		foreach(['doUpdateDeliveredCollection', 'doUpdatePreparedCollection', 'doUpdateConfirmedCollection'] as $route) {
			foreach([\selling\Sale::DELIVERED, 'toutes', ''] as $from) {
				$this->assertEquals([\NotExpectedAction::class], $this->describeAction($this->runOpen(fn() => $this->runPage('pass/delivery', $route, 'POST', $this->getPosted($ids) + ['from' => $from]))), $route.' depuis « '.$from.' »');
			}
		}

		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', 'doUpdateConfirmedCollection', 'POST', $this->getPosted($ids) + ['from' => \selling\Sale::PREPARED])));

		$this->assertEquals([0, 1], [$data->done, $data->skipped], 'témoin : depuis Préparé, le même envoi passe et l\'écarte');
		$this->assertEquals(Delivery::DONE, $this->getStatus($deliveries[0]), 'elle reste livrée');

	}

	/** La pastille « Confirmé · 4 », dont une livraison est préparée et une autre livrée avant l'envoi. */
	public function testFromState(): void {

		$deliveries = $this->subscribeFour();
		$ids = $this->getListIds($deliveries);

		$posted = ['deliveries' => [self::DATE => DeliveryLib::encodeIds($ids)]];

		$this->change('doUpdatePreparedCollection', [$ids[1]]);
		$this->assertTrue(DeliveryLib::done($this->reload($deliveries[2])), 'décor : la troisième livrée');

		$data = $this->getViewData($this->runDates('doUpdateDeliveredCollection', $posted + ['from' => \selling\Sale::CONFIRMED]));

		$this->assertEquals([2, 2], [$data->done, $data->skipped], 'deux écrites, deux écartées');
		$this->assertEquals([\selling\Sale::PREPARED, Delivery::PLANNED], [$this->readSale($deliveries[1])[0], $this->getStatus($deliveries[1])], 'la préparée n\'est pas livrée par le menu de Confirmé');

		$this->assertEquals(1, $this->getViewData($this->runDates('doUpdateDeliveredCollection', $posted))->done, 'témoin : par la barre, sans état de départ, elle l\'est');

	}

	/**
	 * Le geste direct « Confirmé », de la pastille, d'une barre ou d'un client, sur deux préparées dont l'une est livrée depuis :
	 * elle ne repasse pas sans le panneau qui dit ce que cela rend.
	 */
	public function testDirectConfirmedLeavesDelivered(): void {

		$deliveries = array_slice($this->subscribeFour(), 0, 2);
		$ids = $this->getListIds($deliveries);

		$this->change('doUpdatePreparedCollection', $ids);

		$html = $this->renderDate(self::DATE)[1];

		$this->assertEquals([\selling\Sale::PREPARED, \selling\Sale::PREPARED], [
			$this->findRendered($html, '#batch-pass-delivery a[data-ajax="/pass/delivery:doUpdateConfirmedCollection"]')->getAttribute('post-from'),
			$this->findRendered($html, '.pass-delivery-list a[data-ajax="/pass/delivery:doUpdateConfirmedCollection"]')->getAttribute('post-from'),
		], 'la barre de la date et le menu d\'un client disent d\'où ils partent');

		$this->assertTrue(DeliveryLib::done($this->reload($deliveries[1])), 'décor : la seconde livrée depuis');

		$input = $this->getPosted($ids);
		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', 'doUpdateConfirmedCollection', 'POST', $input + ['from' => \selling\Sale::PREPARED])));

		$this->assertEquals([1, 1], [$data->done, $data->skipped], 'une écrite, une écartée');
		$this->assertEquals([Delivery::PLANNED, Delivery::DONE], array_map($this->getStatus(...), $deliveries), 'la livrée le reste');

		$this->assertEquals([1, 1], $this->change('doUpdateConfirmedCollection', $ids), 'témoin : sans état de départ, la route la reprend');

	}

	/** « Préparé » puis « Confirmé » par les dates, la veille : ce que dit chacun. */
	public function testDates(): void {

		$deliveries = $this->subscribeFour();
		$posted = ['deliveries' => [self::DATE => DeliveryLib::encodeIds($this->getListIds($deliveries))]];

		$this->setClock('2026-12-09');

		$action = $this->runDates('doUpdatePreparedCollection', $posted);

		$this->assertEquals(array_fill(0, 4, \selling\Sale::PREPARED), array_map(fn(Delivery $e) => $this->readSale($e)[0], $deliveries), 'les quatre préparées');
		$this->assertEquals([], $this->readMessages($action, 'doUpdatePreparedCollection'), 'la pastille le montre, sans message');

		$action = $this->runDates('doUpdateConfirmedCollection', $posted);

		$this->assertEquals(array_fill(0, 4, \selling\Sale::CONFIRMED), array_map(fn(Delivery $e) => $this->readSale($e)[0], $deliveries), 'puis confirmées');
		$this->assertEquals(['Les 4 livraisons du jeudi 10 décembre sont repassées à Confirmé.'], $this->readMessages($action, 'doUpdateConfirmedCollection'), 'le message nomme la date');

		$this->assertEquals([\FailAction::class, ['Delivery::future']], $this->describeAction($this->runDates('doUpdateDeliveredCollection', $posted)), 'livrer attend le jour');

	}

	public function testMovedStaysPrepared(): void {

		[$eDelivery] = $this->subscribeFour();

		$this->change('doUpdatePreparedCollection', [$eDelivery['id']]);

		$eDeliveryMoved = $this->reload($eDelivery);
		$eDeliveryMoved['date'] = '2027-01-15';

		$this->assertTrue(DeliveryLib::move($eDeliveryMoved), 'décalée');
		$this->assertEquals([\selling\Sale::PREPARED, '2027-01-15', 7.5], $this->readSale($eDelivery), 'sa vente suit et reste préparée');

	}

	/** Le dernier des quatre clients est désactivé : aucune des livraisons d'avant n'est écrite. */
	public function testInactiveCustomer(): void {

		$deliveries = $this->subscribeFour();
		$ids = $this->getListIds($deliveries);

		$name = \entry\IntentionUi::of($this->disableCustomer($deliveries[3])->getName(), lower: FALSE);

		foreach(['doUpdatePreparedCollection', 'doUpdateDeliveredCollection'] as $route) {

			$this->assertEquals(
				[['Delivery::customerInactive.selected', 'La fiche '.$name.' est désactivée. Réactivez-la, ou décochez sa livraison.']],
				$this->readPanelRefusal($this->runCollection($route, $ids)),
				$route
			);
			$this->assertEquals(
				[['Delivery::customerInactive', 'La fiche '.$name.' est désactivée. Réactivez-la pour changer l\'état de sa livraison.']],
				$this->readPanelRefusal($this->runCollection($route, [$ids[3]])),
				$route.', par le menu du client'
			);

		}

		$posted = ['deliveries' => [self::DATE => DeliveryLib::encodeIds($ids)], 'from' => \selling\Sale::CONFIRMED];

		$this->assertEquals(
			[['Delivery::customerInactive.others', 'La fiche '.$name.' est désactivée. Réactivez-la, ou changez l\'état des autres livraisons sur la page du jeudi 10 décembre.']],
			$this->readPanelRefusal($this->runDates('doUpdatePreparedCollection', $posted)),
			'par la pastille'
		);
		$this->assertEquals(
			[\FailAction::class, ['Delivery::customerInactive']],
			$this->describeAction($this->runDates('doUpdatePreparedCollection', ['deliveries' => [self::DATE => DeliveryLib::encodeIds([$ids[3]])]] + $posted)),
			'par une pastille qui n\'a que la sienne'
		);
		$this->assertEquals(array_fill(0, 4, TRUE), array_map(fn(Delivery $e) => $this->reload($e)['sale']->empty(), $deliveries), 'aucune vente n\'est créée');

		$this->assertEquals([3, 0], $this->change('doUpdatePreparedCollection', array_slice($ids, 0, 3)), 'témoin : sans elle, les autres passent');

	}

	/** Le client désactivé dont la vente est déjà créée passe à tous les états. */
	public function testInactiveCustomerSold(): void {

		$deliveries = $this->subscribeFour();
		$ids = $this->getListIds($deliveries);

		$this->assertEquals(4, DeliveryLib::createSales($this->eStructure, self::DATE), 'décor : les ventes de la date');
		$this->disableCustomer($deliveries[3]);

		$this->assertEquals([4, 0], $this->change('doUpdatePreparedCollection', $ids), 'les quatre préparées');
		$this->assertEquals([4, 0], $this->change('doUpdateDeliveredCollection', $ids), 'puis livrées');

	}

	public function testCreateSalesSkipsInactive(): void {

		$deliveries = $this->subscribeFour();

		// Une seconde livraison du même client ce jour-là, d'une autre offre : il n'a qu'un abonnement en cours par offre
		$this->setClock(self::SUBSCRIBED);
		$this->subscribe($this->createOffer(['name' => 'Colis du jeudi', 'deliveries' => 4, 'weekday' => 4]), ['startAt' => self::DATE], \selling\CustomerLib::getById($deliveries[1]['pass']['customer']['id']));
		$this->setClock(self::DATE);

		$eCustomer = $this->disableCustomer($deliveries[1]);

		$text = self::readRendered($this->renderPanel('pass/delivery', 'createSales', $this->getInput([])));
		$this->assertTrue(str_contains($text, 'Client désactivé') and str_contains($text, '3 ventes seront créées'), 'le panneau en compte trois, et range les autres sous leur motif');

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doCreateSales', 'POST', $this->getInput([])));

		if($this->assertTrue($action instanceof \ReloadAction, get_class($action)) === FALSE) {
			return;
		}

		$this->assertEquals(
			'Les 3 ventes ont bien été créées. Les ventes '.\entry\IntentionUi::of($eCustomer->getName(), lower: FALSE).' n\'ont pas été créées, ce client est désactivé.',
			AlertUi::getSuccess('Delivery::salesCreated', new \ReflectionProperty(\ReloadAction::class, 'options')->getValue($action)),
			'le message le nomme une fois'
		);
		$this->assertEquals([FALSE, TRUE, FALSE, FALSE], array_map(fn(Delivery $e) => $this->reload($e)['sale']->empty(), $deliveries), 'les trois autres ont leur vente');

	}

	/** Une livraison porte une courgette et deux salades : deux préparées sur quatre, il en reste la moitié à préparer. */
	public function testPreparedLeavesSummary(): void {

		$deliveries = $this->subscribeFour();
		$this->change('doUpdatePreparedCollection', [$deliveries[0]['id'], $deliveries[1]['id']]);

		$read = fn(array $products): array => array_column($products, 'total');

		$this->assertEquals([2.0, 4.0], $read(DeliveryLib::getSummaries($this->eStructure, [self::DATE], OfferLib::getByStructure($this->eStructure))[self::DATE]), 'sur l\'onglet');
		$this->assertEquals([2.0, 4.0], $read($this->renderDate(self::DATE)[0]->products), 'sur la page de la date');
		$this->assertEquals([4.0, 8.0], $read($this->getRemoteData([])->products), 'la feuille de distribution dit tout ce qui part');

	}

	/** La veille : une livraison porte une courgette et deux salades. */
	public function testFutureStock(): void {

		$ids = $this->getListIds($this->subscribeFour());

		$this->setClock('2026-12-09');

		$read = fn(): float => round(array_sum(\selling\ItemLib::getForFutureStock($this->eStructure)->getColumn('quantity')), 2);

		$stock = $read();

		$this->change('doUpdatePreparedCollection', array_slice($ids, 0, 2));
		$this->assertEquals($stock + 6.0, $read(), 'deux ventes créées');

		$this->change('doUpdateConfirmedCollection', array_slice($ids, 0, 2));
		$this->assertEquals($stock + 6.0, $read(), 'de retour à Confirmé, le même');

		$this->change('doUpdatePreparedCollection', $ids);
		$this->assertEquals($stock + 12.0, $read(), 'préparées, seules les deux ventes de plus s\'ajoutent');

	}

	/** Les quatre gestes sur la livraison de Rose, dont l'adresse reçoit ce qui part. */
	public function testNoEmail(): void {

		[$eDelivery] = $this->subscribeFour();
		$email = \selling\CustomerLib::getById($eDelivery['pass']['customer']['id'])['email'];

		// La table se lit à partir de son dernier e-mail : le destinataire n'y a pas d'index
		$eEmailLast = \mail\Email::model()
			->select('id')
			->sort(['id' => SORT_DESC])
			->get();

		$count = fn(): int => \mail\Email::model()
			->whereId('>', $eEmailLast->empty() ? 0 : $eEmailLast['id'])
			->whereTo($email)
			->count();

		$this->runListened($email, function() use($eDelivery) {
			foreach(['doUpdatePreparedCollection', 'doUpdateConfirmedCollection', 'doUpdateDeliveredCollection', 'doUpdateConfirmedCollection'] as $route) {
				$this->assertEquals([1, 0], $this->change($route, [$eDelivery['id']]), $route);
			}
		});

		$this->assertEquals(0, $count(), 'rien n\'est parti');

		$this->runListened($email, fn() => new \mail\SendLib()->setTo($email)->setContent('Témoin', 'Témoin')->send());
		$this->assertEquals(1, $count(), 'témoin : un e-mail à cette adresse se compte');

	}

	public function testThousandsInMessages(): void {

		$read = fn(string $name, array $options): string => self::getMessageText(AlertUi::getSuccess($name, $options));

		$this->assertEquals('Les 1 077 ventes ont bien été créées.', $read('Delivery::salesCreated', ['count' => 1077, 'skipped' => 0, 'customers' => []]), 'ventes créées');
		$this->assertEquals('1 077 livraisons ont changé entre-temps et n\'ont pas été modifiées.', $read('Delivery::statusCollection', ['status' => \selling\Sale::PREPARED, 'count' => 0, 'skipped' => 1077, 'customer' => NULL]), 'livraisons écartées');
		$this->assertEquals('Les ventes de Luc et de Rose n\'ont pas été créées, ces clients sont désactivés.', $read('Delivery::salesCreated', ['count' => 0, 'skipped' => 2, 'customers' => ['Luc', 'Rose']]), 'deux clients');

	}

	public function testIds(): void {

		$this->setClock(self::DATE);

		$ids = range(1000, 41000, 20);
		$value = DeliveryLib::encodeIds(array_reverse($ids));

		$this->assertEquals([2001, $ids], [count($ids), DeliveryLib::decodeIds($value)], 'plus de mille identifiants dans une valeur');
		$this->assertEquals([3, 5, 9], DeliveryLib::decodeIds('3,2;9'), 'deux états d\'une date, l\'un à la suite de l\'autre');
		$this->assertEquals([NULL, NULL, NULL], array_map(DeliveryLib::decodeIds(...), [implode(',', array_fill(0, PassSetting::IDS_MAX + 1, '1')), '1,,2', '1 2']), 'trop, ou illisibles');

		// La moitié et une par date : chaque valeur tient dans la limite, l'envoi non
		$half = DeliveryLib::encodeIds(range(1, intdiv(PassSetting::IDS_MAX, 2) + 1));

		$this->assertEquals([\ViewAction::class], $this->describeAction($this->runDates('doUpdatePreparedCollection', ['deliveries' => ['2026-12-10' => $half]])), 'témoin : une date passe');
		$this->assertEquals([\NotExpectedAction::class], $this->describeAction($this->runDates('doUpdatePreparedCollection', ['deliveries' => ['2026-12-10' => $half, '2026-12-17' => $half]])), 'deux dates dépassent');

		$days = array_map(fn(int $day) => date('Y-m-d', strtotime(self::DATE.' + '.$day.' days')), range(0, PassSetting::DATES_MAX));

		$this->assertEquals([\ViewAction::class], $this->describeAction($this->runDates('doUpdatePreparedCollection', ['deliveries' => array_fill_keys(array_slice($days, 1), '1')])), 'témoin : une année de dates passe');
		$this->assertEquals([\NotExpectedAction::class], $this->describeAction($this->runDates('doUpdatePreparedCollection', ['deliveries' => array_fill_keys($days, '1')])), 'une date de plus, non');

	}

	/** @return list<Delivery> Les livraisons du 10 décembre, dans l'ordre des souscriptions */
	private function subscribeFour(): array {

		$this->setClock(self::SUBSCRIBED);

		$eOffer = $this->createOffer(['name' => 'Panier du jeudi', 'deliveries' => 4, 'weekday' => 4, 'price' => 30.0]);

		$deliveries = [];

		foreach(['Rose', 'Luc', 'Ana', 'Zoé'] as $firstName) {
			$deliveries[] = $this->reload($this->getDeliveryAt($this->subscribe($eOffer, ['startAt' => self::DATE], $this->createCustomer($firstName, 'Des états')), self::DATE));
		}

		$this->setClock(self::DATE);

		return $deliveries;

	}

	private function disableCustomer(Delivery $eDelivery): \selling\Customer {

		$eCustomer = \selling\CustomerLib::getById($eDelivery['pass']['customer']['id']);
		$eCustomer['status'] = \selling\Customer::INACTIVE;
		\selling\CustomerLib::update($eCustomer, ['status']);

		return $eCustomer;

	}

	private function runCollection(string $route, array $ids): \Action {
		return $this->runOpen(fn() => $this->runPage('pass/delivery', $route, 'POST', $this->getPosted($ids)));
	}

	private function runDates(string $route, array $posted): \Action {
		return $this->runOpen(fn() => $this->runPage('pass/delivery', $route, 'POST', ['structure' => (string)$this->eStructure['id'], 'origin' => 'dates'] + $posted));
	}

	/** @return array{0: int, 1: int} Ce que le geste a écrit, et ce qu'il a écarté */
	private function change(string $route, array $ids): array {

		$data = $this->getViewData($this->runCollection($route, $ids));

		return [$data->done, $data->skipped];

	}

	private function readMessages(\Action $action, string $route): array {
		return ($action instanceof \ViewAction) ? array_map(self::getMessageText(...), $this->readStatusMessages($action, $route)) : [get_class($action)];
	}

	private function reload(Delivery $eDelivery): Delivery {

		return Delivery::model()
			->select(Delivery::getSelection() + ['pass' => Pass::getSelection()])
			->whereId($eDelivery['id'])
			->get();

	}

	/** @return array{0: ?string, 1: ?string, 2: ?float} L'état, la date et le montant de la vente de la livraison */
	private function readSale(Delivery $eDelivery): array {

		$eSale = $this->reload($eDelivery)['sale'];

		if($eSale->empty()) {
			return [NULL, NULL, NULL];
		}

		$eSale = \selling\SaleLib::getById($eSale['id']);

		return [$eSale['preparationStatus'], $eSale['deliveredAt'], $eSale['priceIncludingVat']];

	}

	private function countSales(): int {
		return \selling\Sale::model()->whereStructure($this->eStructure)->whereProfile(\selling\Sale::PASS)->count();
	}

}
?>
