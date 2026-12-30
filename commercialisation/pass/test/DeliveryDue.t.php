<?php
namespace pass;

/**
 * Une livraison se marque livrée à partir de sa date (lot S2-9u) : les trois routes qui la marquent, `doDone` sur la
 * livraison, `doUpdateDeliveredCollection` sur les livraisons cochées de la date et `doDoneSale` sur sa vente, refusent une date à venir sans rien écrire,
 * et acceptent le jour même, une date passée et une livraison d'une offre à la demande, qui n'a pas de date avant le
 * geste. La page de la vente porte la livraison dont son menu d'état lit si la date est venue.
 *
 * Au stand (lot S4-a1), `doDone` et `doUpdateDeliveredCollection` relisent la page de la date à sa place.
 *
 * Le refus d'une date à venir parmi des dates entières est dans `DeliveryDoneDates`.
 *
 * L'horloge est le dimanche 29 novembre 2026, et l'offre livre chaque jeudi à partir du 3 décembre.
 *
 * Lancement : dev/test package=pass file=DeliveryDue
 */
class DeliveryDueTest extends PassFixtureTest {

	const TODAY = '2026-11-29';
	const DATE = '2026-12-03';

	public function testDoneFutureRefused(): void {

		$eDelivery = $this->subscribeFirst();

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doDone', 'POST', ['id' => (string)$eDelivery['id']]));

		$this->assertTrue($action instanceof \FailAction, get_class($action));
		$this->assertTrue($action->getFailWatch()->has('Delivery::future'), 'le refus dit que la date est à venir');
		$this->assertNothingWritten($eDelivery);

	}

	public function testDoneToday(): void {

		$eDelivery = $this->subscribeFirst();

		$this->setClock(self::DATE);

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doDone', 'POST', ['id' => (string)$eDelivery['id']]));

		$this->assertListReloaded($action, 'doDone');
		$this->assertEquals(Delivery::DONE, DeliveryLib::getById($eDelivery['id'])['status'], 'le jour même, la livraison est faite');

	}

	public function testDoneLate(): void {

		$eDelivery = $this->subscribeFirst();

		$this->setClock('2026-12-04');

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doDone', 'POST', ['id' => (string)$eDelivery['id']]));

		$this->assertListReloaded($action, 'doDone');
		$this->assertEquals(Delivery::DONE, DeliveryLib::getById($eDelivery['id'])['status'], 'en retard, la livraison est faite');

	}

	// Une offre à la demande n'a pas de date avant le geste, qui lui donne celle du jour (`DeliveryLib::done()`)
	public function testDoneCount(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 4]), ['startAt' => NULL]);
		$eDelivery = $this->getDeliveries($ePass)->first();

		$this->assertEquals(NULL, $eDelivery['date'], 'décor : la livraison n\'a pas de date');

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doDone', 'POST', ['id' => (string)$eDelivery['id']]));

		$this->assertListReloaded($action, 'doDone');

		$eDelivery = DeliveryLib::getById($eDelivery['id']);
		$this->assertEquals([Delivery::DONE, self::TODAY], [$eDelivery['status'], $eDelivery['date']]);

	}

	public function testDoneCollectionFutureRefused(): void {

		$eDelivery = $this->subscribeFirst();

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doUpdateDeliveredCollection', 'POST', [
			'structure' => (string)$this->eStructure['id'],
			'deliveries' => [self::DATE => (string)$eDelivery['id']],
		]));

		$this->assertTrue($action instanceof \FailAction, get_class($action));
		$this->assertTrue($action->getFailWatch()->has('Delivery::future'));
		$this->assertNothingWritten($eDelivery);

		// Témoin : le jour venu, la même route marque la date
		$this->setClock(self::DATE);

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doUpdateDeliveredCollection', 'POST', [
			'structure' => (string)$this->eStructure['id'],
			'deliveries' => [self::DATE => (string)$eDelivery['id']],
		]));

		$this->assertListReloaded($action, 'doUpdateDeliveredCollection');
		$this->assertEquals(Delivery::DONE, DeliveryLib::getById($eDelivery['id'])['status']);

	}

	public function testDoneSaleFutureRefused(): void {

		$eDelivery = $this->subscribeFirst();

		$this->assertEquals(1, DeliveryLib::createSales($this->eStructure, self::DATE), 'décor : la vente de la livraison est créée d\'avance');

		$eDelivery = DeliveryLib::getById($eDelivery['id']);
		$eSale = $eDelivery['sale'];

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doDoneSale', 'POST', ['sale' => (string)$eSale['id']]));

		$this->assertTrue($action instanceof \FailAction, get_class($action));
		$this->assertTrue($action->getFailWatch()->has('Delivery::future'));
		$this->assertEquals(Delivery::PLANNED, DeliveryLib::getById($eDelivery['id'])['status'], 'la livraison reste à faire');
		$this->assertEquals(\selling\Sale::CONFIRMED, \selling\SaleLib::getById($eSale['id'])['preparationStatus'], 'sa vente reste confirmée');

		// Témoin : le jour venu, la même route livre la vente
		$this->setClock(self::DATE);

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doDoneSale', 'POST', ['sale' => (string)$eSale['id']]));

		$this->assertEquals(\ReloadAction::class, get_class($action), 'la page de la vente se recharge entière');
		$this->assertEquals(Delivery::DONE, DeliveryLib::getById($eDelivery['id'])['status']);

	}

	// La page de la vente porte sa livraison, dont le menu d'état lit si sa date est venue pour offrir « Livré »
	public function testSalePageDue(): void {

		$eDelivery = $this->subscribeFirst();

		$this->assertEquals(1, DeliveryLib::createSales($this->eStructure, self::DATE), 'décor : la vente de la livraison est créée d\'avance');
		$eSale = DeliveryLib::getById($eDelivery['id'])['sale'];

		$getDelivery = fn() => $this->getViewData($this->runOpen(fn() => $this->runPage('selling/sale', '/vente/{id}', 'GET', ['id' => (string)$eSale['id']])))->e['ePassDelivery'];

		$eDeliveryPage = $getDelivery();
		$this->assertTrue($eDeliveryPage->is($eDelivery), 'la page de la vente porte sa livraison');
		$this->assertEquals([self::DATE, TRUE, FALSE], [$eDeliveryPage['date'], $eDeliveryPage->acceptDone(), $eDeliveryPage->isDue()], 'à venir, la livraison n\'est pas due');

		$this->setClock(self::DATE);

		$this->assertTrue($getDelivery()->isDue(), 'le jour venu, la livraison est due');

	}

	// La première livraison d'un abonné à l'offre du jeudi, le 3 décembre, l'horloge au 29 novembre
	private function subscribeFirst(): Delivery {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer([
			'name' => 'Panier du jeudi',
			'deliveries' => 4,
			'weekday' => 4,
		]);

		$eDelivery = $this->getDeliveries($this->subscribe($eOffer, ['startAt' => self::DATE]))->first();

		$this->assertEquals(self::DATE, $eDelivery['date'], 'décor : la première livraison tombe le 3 décembre');

		return $eDelivery;

	}

	// La réponse d'un geste « Livré » de la page d'une date : la page se relit à sa place
	private function assertListReloaded(\Action $action, string $name): void {

		$this->assertTrue($action instanceof \ViewAction, get_class($action));

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		$view = $this->getView('pass/delivery', $name);
		$output = new \ReflectionMethod(\View::class, 'getOutput')->invoke($view, $data, NULL);

		$this->assertEquals([['ajaxReload', NULL, TRUE, FALSE, '']], $output['__redirect'], 'la liste se relit à sa place');

	}

	private function assertNothingWritten(Delivery $eDelivery): void {

		$eDelivery = DeliveryLib::getById($eDelivery['id']);

		$this->assertEquals(Delivery::PLANNED, $eDelivery['status'], 'la livraison reste à faire');
		$this->assertTrue($eDelivery['sale']->empty(), 'aucune vente n\'est créée');

	}

}
?>
