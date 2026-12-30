<?php
namespace pass;

/**
 * Ce que la page des abonnements compte sans ouvrir une date ni lire ses abonnés :
 * - ce qu'il faut préparer à chaque date (`DeliveryLib::getSummaries()`), le même que sur la page de la date : ni une
 *   livraison faite, ni celle d'une date que son offre a fermée, quand une autre offre y livre encore. Une date sans
 *   livraison n'a rien à préparer. Le nombre de requêtes ne grandit ni avec les dates, ni avec les livraisons ;
 * - ce que ses abonnés paient à chaque date (`DeliveryLib::getTurnovers()`), dont `ConsoleTurnover` éprouve le calcul ;
 * - ses abonnements en cours (`PassLib::countActive()`), les deux d'un même client comptant chacun.
 *
 * Tous s'arrêtent à la structure de la page : une autre a ses livraisons aux mêmes dates et ses propres abonnés.
 *
 * Les abonnés souscrivent le dimanche 29 novembre 2026, à des offres qui livrent le jeudi à partir du 3 décembre.
 *
 * Lancement : dev/test package=pass file=ConsoleReads
 */
class ConsoleReadsTest extends DeliveryDateFixtureTest {

	const TODAY = '2026-11-29';

	const PAST = '2026-12-03';
	const NEXT = '2026-12-17';

	const RHYTHM = [
		'name' => 'Panier du jeudi',
		'deliveries' => 3,
		'weekday' => 4,
	];

	/**
	 * Deux paniers le jeudi, l'un d'une courgette et de deux salades, l'autre de trois courgettes. Le premier est livré le 3,
	 * et son offre a fermé le 10, où sa livraison est restée ; le second attend les trois dates.
	 */
	public function testSummaries(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$courgette = $this->getProduct()['id'];
		$salade = $this->getProductContent()['id'];

		$eOffer = $this->createOffer(self::RHYTHM);
		$eOfferOther = $this->createOffer(['name' => 'Panier de courgettes'] + self::RHYTHM, [$courgette => 3]);

		$ePass = $this->subscribe($eOffer, ['startAt' => self::PAST]);
		$this->subscribe($eOfferOther, ['startAt' => self::PAST], $this->getCustomerOther());

		$this->setClock(self::DATE.' 12:00:00');

		$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($ePass, self::PAST)), 'décor : le premier livré le 3');

		// Livrée, la livraison échappe à la fermeture de la date, puis revient à livrer sur la date fermée
		$ids = [$this->getDeliveryAt($ePass, self::DATE)['id']];
		$this->assertEquals(1, $this->getViewData($this->runDone($ids))->done, 'décor : livrée le 10');
		$this->assertTrue(DeliveryLib::closeDate(new \Collection([$eOffer['id'] => $this->loadOffer($eOffer)]), self::DATE), 'décor : le 10 fermé');
		$this->assertEquals(1, $this->getViewData($this->runUndo($ids))->done, 'décor : remise à livrer');

		$summaries = DeliveryLib::getSummaries($this->eStructure, [self::PAST, self::DATE, self::NEXT, '2026-12-18'], OfferLib::getByStructure($this->eStructure));

		$this->assertEquals([
			self::PAST => [$courgette => 3.0],
			self::DATE => [$courgette => 3.0],
			self::NEXT => [$courgette => 4.0, $salade => 2.0],
			'2026-12-18' => [],
		], array_map(fn(array $products) => array_map(fn(array $product) => $product['total'], $products), $summaries), 'les quantités de chaque date');

		foreach([self::PAST, self::DATE, self::NEXT] as $date) {
			$this->assertEquals(DeliveryUi::getPreparation($this->renderDate($date)[0]->products), DeliveryUi::getPreparation($summaries[$date]), 'le '.$date.', comme sur la page de la date');
		}

	}

	/** Un abonné sur trois dates, puis sur trente, puis dix abonnés sur trois dates. */
	public function testSummariesQueries(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$eProduct = $this->getProduct();
		$eOffer = $this->createOffer(['deliveries' => 30] + self::RHYTHM);
		$dates = $this->getDeliveries($this->subscribe($eOffer, ['startAt' => self::PAST]))->makeArray(fn(Delivery $e) => $e['date']);

		$cOffer = OfferLib::getByStructure($this->eStructure);

		$read = function(array $dates) use($eProduct, $cOffer): array {

			$queries = $this->countQueries(function() use($dates, $cOffer, &$summaries) {
				$summaries = DeliveryLib::getSummaries($this->eStructure, $dates, $cOffer);
			});

			return [array_sum(array_map(fn(array $products) => $products[$eProduct['id']]['total'], $summaries)), $queries];

		};

		$datesFirst = array_slice($dates, 0, 3);

		// Une première fois sans compter, pour les caches
		$read($datesFirst);

		[$total, $queries] = $read($datesFirst);

		$this->assertEquals(3.0, $total, 'trois dates, une courgette par livraison');
		$this->assertEquals([30.0, $queries], $read($dates), 'trente dates, autant de requêtes');

		for($i = 2; $i <= 10; $i++) {
			$this->subscribe($eOffer, ['startAt' => self::PAST], $this->createCustomer('Abonné', 'Numéro '.$i));
		}

		$this->assertEquals([30.0, $queries], $read($datesFirst), 'trois dates et dix abonnés, autant de requêtes');
		$this->assertEquals([0, 0], $read([]), 'aucune date, aucune requête');

	}

	/** Une courgette et deux salades à livrer le 10 ici, trois courgettes le même jour dans une autre structure. */
	public function testSummariesOtherStructure(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$courgette = $this->getProduct()['id'];
		$salade = $this->getProductContent()['id'];

		$this->subscribe($this->createOffer(self::RHYTHM), ['startAt' => self::DATE]);

		$ePassOther = $this->subscribe($this->createOffer(['name' => 'Panier de courgettes'] + self::RHYTHM, [$courgette => 3]), ['startAt' => self::DATE], $this->getCustomerOther());
		$eStructureOther = $this->moveToOther($ePassOther);

		$read = fn(\structure\Structure $eStructure): array => array_map(
			fn(array $product) => $product['total'],
			DeliveryLib::getSummaries($eStructure, [self::DATE], OfferLib::getByStructure($eStructure))[self::DATE]
		);

		$this->assertEquals([$courgette => 1.0, $salade => 2.0], $read($this->eStructure), 'sans les courgettes de l\'autre');
		$this->assertEquals(3.0, $read($eStructureOther)[$courgette] ?? NULL, 'témoin : l\'autre les prépare');

	}

	/** 10 € la livraison ici et dans une autre structure, le 10 et le 17, les ventes du 17 créées des deux côtés. */
	public function testTurnoversOtherStructure(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$eOffer = $this->createOffer(self::RHYTHM);

		$this->subscribe($eOffer, ['startAt' => self::DATE]);
		$ePassOther = $this->subscribe($eOffer, ['startAt' => self::DATE], $this->getCustomerOther());

		$this->assertEquals(2, DeliveryLib::createSales($this->eStructure, self::NEXT), 'décor : les ventes du 17');

		$read = function(\structure\Structure $eStructure): array {

			$turnovers = DeliveryLib::getTurnovers($eStructure, [self::DATE, self::NEXT], OfferLib::getByStructure($eStructure));

			return [$turnovers[self::DATE] ?? NULL, $turnovers[self::NEXT] ?? NULL];

		};

		$this->assertEquals([20.0, 20.0], $read($this->eStructure), 'témoin : les deux abonnés ici');

		$eStructureOther = $this->moveToOther($ePassOther);

		$this->assertEquals([10.0, 10.0], $read($this->eStructure), 'sans l\'abonné de l\'autre');
		$this->assertEquals([10.0, 10.0], $read($eStructureOther), 'témoin : l\'autre le compte');

	}

	/** Rose a deux abonnements, Luc un seul, et Ana a résilié le sien. */
	public function testActive(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$count = count($this->readActive($this->eStructure));

		$eOffer = $this->createOffer(self::RHYTHM);
		$eOfferOther = $this->createOffer(['name' => 'Panier de courgettes'] + self::RHYTHM);

		$eCustomer = $this->createCustomer('Rose', 'Vidal');

		$this->subscribe($eOffer, ['startAt' => self::PAST], $eCustomer);
		$this->subscribe($eOfferOther, ['startAt' => self::PAST], $eCustomer);
		$this->subscribe($eOffer, ['startAt' => self::PAST], $this->createCustomer('Luc', 'Morel'));

		$ePassCanceled = $this->subscribe($eOffer, ['startAt' => self::PAST], $this->createCustomer('Ana', 'Garnier'));

		$this->assertEquals($count + 4, PassLib::countActive($this->eStructure), 'témoin : quatre abonnements pour trois clients');

		$this->assertTrue($this->runOpen(fn() => PassLib::cancel(new Pass(['id' => $ePassCanceled['id'], 'canceledReason' => NULL, 'cancelEnd' => 0]))), 'décor : résilié');

		$this->assertEquals($count + 3, PassLib::countActive($this->eStructure), 'la résiliée ne compte plus');

	}

	/** Rose est abonnée ici, Luc dans une autre structure. */
	public function testActiveOtherStructure(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$count = count($this->readActive($this->eStructure));

		$eOffer = $this->createOffer(self::RHYTHM);

		$this->subscribe($eOffer, ['startAt' => self::PAST], $this->createCustomer('Rose', 'Vidal'));

		$ePassOther = $this->subscribe($eOffer, ['startAt' => self::PAST], $this->createCustomer('Luc', 'Morel'));
		$eStructureOther = $this->moveToOther($ePassOther);

		$this->assertDecorPresent(in_array($ePassOther['id'], $this->readActive($eStructureOther), TRUE), 'un abonné en cours dans l\'autre structure');

		$this->assertEquals($count + 1, PassLib::countActive($this->eStructure), 'Rose, sans Luc');

	}

	// Les abonnements en cours de la structure, lus ligne à ligne
	private function readActive(\structure\Structure $eStructure): array {

		return Pass::model()
			->whereStructure($eStructure)
			->whereStatus(Pass::ACTIVE)
			->getColumn('id');

	}

	/**
	 * L'abonnement et ses livraisons passés à une autre structure du décor, sans le Lib : un abonnement ne change pas de
	 * structure, et le créer là-bas demanderait d'ouvrir sa base, qui migrerait.
	 */
	private function moveToOther(Pass $ePass): \structure\Structure {

		$eStructureOther = new \structure\Structure(['id' => \structure\FixtureLib::F2]);

		Pass::model()->update($ePass, ['structure' => $eStructureOther]);

		Delivery::model()
			->wherePass($ePass)
			->update(['structure' => $eStructureOther]);

		return $eStructureOther;

	}

}
?>
