<?php
namespace pass;

/**
 * Une date compte la même chose partout (lot S2-9u) :
 *
 * - la ligne d'une date à venir compte les livraisons de sa liste de préparation, livrées comprises, et l'intro de
 *   « Créer les ventes » les mêmes, ventes à créer et lignes repliées sous leur motif ;
 *   une date à venir qui porte aussi une livraison restée sur la date fermée de son offre la compte aussi ;
 * - la ligne d'une date passée compte ce qui reste à marquer, et une date passée sans rien à marquer n'a pas de ligne ;
 * - la fiche d'un abonnement ouverte depuis la liste de préparation d'une date ou depuis une vue de la console y ramène, et
 *   n'a pas de retour à elle sans origine, avec une origine inconnue ou une date invalide.
 *
 * Ce que l'onglet « Livraisons » montre de ces dates est dans `ConsoleDates`.
 *
 * L'horloge est le samedi 5 décembre 2026, et l'offre livre chaque jeudi à partir du 3 décembre.
 *
 * Lancement : dev/test package=pass file=DeliveryDate
 */
class DeliveryDateTest extends PassFixtureTest {

	const TODAY = '2026-12-05';
	const PAST = '2026-12-03';
	const NEXT = '2026-12-10';

	private Offer $eOffer;

	public function testLateDates(): void {

		[$cPass] = $this->subscribeAll(3);

		// Une seule des trois livraisons du 3 décembre est marquée
		$this->assertTrue(DeliveryLib::done($this->getDelivery($cPass->first(), self::PAST)));

		$lateDates = DeliveryLib::getLateDates($this->eStructure, new \Collection());

		$this->assertEquals(['open' => 2, 'done' => 1, 'closed' => 0], $lateDates[self::PAST] ?? [], 'la ligne du 3 décembre compte les deux livraisons à marquer, à part de la livrée');

		$data = $this->getDateData(self::PAST);
		$this->assertEquals(3, $data->cDelivery->count(), 'la liste de préparation du 3 décembre garde ses trois lignes');

		foreach($cPass as $ePass) {
			$eDelivery = $this->getDelivery($ePass, self::PAST);
			if($eDelivery['status'] === Delivery::PLANNED) {
				$this->assertTrue(DeliveryLib::done($eDelivery));
			}
		}

		$this->assertFalse(array_key_exists(self::PAST, DeliveryLib::getLateDates($this->eStructure, new \Collection())), 'tout marqué, la date passée n\'a plus de ligne');
		$this->assertFalse(array_key_exists(self::PAST, DeliveryLib::getNextDates($this->eStructure, new \Collection())), 'une date passée n\'est pas une prochaine livraison');

	}

	public function testNextDateEqualsPanelAndSales(): void {

		[$cPass] = $this->subscribeAll(3);

		$passes = $cPass->getIds();
		$ePassDone = $cPass[$passes[0]];
		$ePassSale = $cPass[$passes[1]];

		// Une livraison du 10 marquée d'avance, comme on en trouve en dev, et deux ventes créées d'avance
		$this->assertTrue(DeliveryLib::done($this->getDelivery($ePassDone, self::NEXT)));
		$this->assertEquals(2, DeliveryLib::createSales($this->eStructure, self::NEXT));

		// Un quatrième abonné, dont la vente est à créer
		$this->subscribe($this->eOffer, ['startAt' => self::NEXT], $this->createCustomer('Dora', 'Quatre'));

		$nextDates = DeliveryLib::getNextDates($this->eStructure, new \Collection());
		$this->assertEquals(['open' => 3, 'done' => 1, 'closed' => 0], $nextDates[self::NEXT] ?? [], 'la ligne du 10 sépare les trois abonnés attendus de celui qui est livré');

		$this->assertEquals(4, $this->getDateData(self::NEXT)->cDelivery->count(), 'la liste de préparation du 10 a quatre lignes');

		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', 'createSales', 'GET', $this->getInput(self::NEXT))));

		$this->assertEquals(1, $data->cDelivery->count(), 'une vente à créer');
		$this->assertEquals(3, $data->cDeliveryOther->count(), 'trois lignes repliées');
		$this->assertEquals(4, $data->cDelivery->count() + $data->cDeliveryOther->count(), 'l\'intro compte celles de la date');

		$this->assertEquals(1, $data->cDeliveryOther->find(fn(Delivery $e) => $e['status'] === Delivery::DONE)->count(), 'déjà livrée, avec sa vente');
		$this->assertEquals(2, $data->cDeliveryOther->find(fn(Delivery $e) => $e['status'] === Delivery::PLANNED and $e['sale']->notEmpty())->count(), 'ventes déjà créées');
		$this->assertTrue($data->cDeliveryOther->find(fn(Delivery $e) => $e['pass']->is($ePassSale))->notEmpty());

	}

	// Une date à venir qui porte une livraison à faire et une livraison restée sur la date fermée de son offre : la
	// ligne les sépare, reste pour la seconde quand la première est faite, et part quand elle est annulée
	public function testNextDateWithClosedOffer(): void {

		$this->subscribeAll(1);

		$this->setClock('2026-11-29');

		$eOfferClosed = $this->createOffer([
			'name' => 'Panier fermé le 10',
			'deliveries' => 4,
			'weekday' => 4,
		]);
		// Aucun acompte n'attend de facture finale : sa livraison s'annule (`Delivery::acceptCancel()`)
		$this->subscribe($eOfferClosed, ['startAt' => self::PAST] + $this->getPaid('2026-11-29'), $this->createCustomer('Client', 'Fermé'));

		// Écrit sans DeliveryLib::closeDate(), qui reporterait la livraison : elle reste sur la date fermée, comme celle
		// d'un abonnement résilié
		Offer::model()->update($eOfferClosed, ['closedDates' => [self::NEXT]]);

		$this->setClock(self::TODAY);

		$cOffer = new \Collection([
			$this->eOffer['id'] => $this->loadOffer($this->eOffer),
			$eOfferClosed['id'] => $this->loadOffer($eOfferClosed),
		]);

		$this->assertEquals(['open' => 1, 'done' => 0, 'closed' => 1], DeliveryLib::getNextDates($this->eStructure, $cOffer)[self::NEXT] ?? [], 'la ligne sépare la livraison à faire de celle de la date fermée, à annuler');
		$this->assertEquals(2, $this->getDateData(self::NEXT)->cDelivery->count(), 'la liste de préparation montre les deux');

		// La livraison à faire marquée, la date ne porte plus que la livraison à annuler : sa ligne reste, et ne part
		// qu'avec elle
		$ePass = Pass::model()->select(Pass::getSelection())->whereOffer($this->eOffer)->get();
		$this->assertTrue(DeliveryLib::done($this->getDelivery($ePass, self::NEXT)));

		$this->assertEquals(['open' => 0, 'done' => 1, 'closed' => 1], DeliveryLib::getNextDates($this->eStructure, $cOffer)[self::NEXT] ?? [], 'la ligne reste tant qu\'une livraison est à annuler');

		$ePassClosed = Pass::model()->select(Pass::getSelection())->whereOffer($eOfferClosed)->get();
		$this->assertTrue(DeliveryLib::cancel($this->getDelivery($ePassClosed, self::NEXT)));

		$this->assertFalse(array_key_exists(self::NEXT, DeliveryLib::getNextDates($this->eStructure, $cOffer)), 'la livraison annulée, la date n\'a plus de ligne');

	}

	// Une date passée garde sa ligne tant qu'une livraison y reste à annuler, comme une prochaine date
	public function testLateDateWithClosedOffer(): void {

		[$cPass] = $this->subscribeAll(1);

		$this->setClock('2026-11-29');

		$eOfferClosed = $this->createOffer([
			'name' => 'Panier fermé le 3',
			'deliveries' => 4,
			'weekday' => 4,
		]);
		// Aucun acompte n'attend de facture finale : sa livraison s'annule (`Delivery::acceptCancel()`)
		$this->subscribe($eOfferClosed, ['startAt' => self::PAST] + $this->getPaid('2026-11-29'), $this->createCustomer('Client', 'Fermé'));

		// Écrit sans DeliveryLib::closeDate(), qui reporterait la livraison : elle reste sur la date fermée
		Offer::model()->update($eOfferClosed, ['closedDates' => [self::PAST]]);

		$this->setClock(self::TODAY);

		$cOffer = new \Collection([
			$this->eOffer['id'] => $this->loadOffer($this->eOffer),
			$eOfferClosed['id'] => $this->loadOffer($eOfferClosed),
		]);

		$this->assertEquals(['open' => 1, 'done' => 0, 'closed' => 1], DeliveryLib::getLateDates($this->eStructure, $cOffer)[self::PAST] ?? [], 'la ligne sépare la livraison à marquer de celle à annuler');

		$this->assertTrue(DeliveryLib::done($this->getDelivery($cPass->first(), self::PAST)));

		$this->assertEquals(['open' => 0, 'done' => 1, 'closed' => 1], DeliveryLib::getLateDates($this->eStructure, $cOffer)[self::PAST] ?? [], 'tout marqué, la ligne reste pour la livraison à annuler');

		$ePassClosed = Pass::model()->select(Pass::getSelection())->whereOffer($eOfferClosed)->get();
		$this->assertTrue(DeliveryLib::cancel($this->getDelivery($ePassClosed, self::PAST)));

		$this->assertFalse(array_key_exists(self::PAST, DeliveryLib::getLateDates($this->eStructure, $cOffer)), 'la livraison annulée, la date n\'a plus de ligne');

	}

	/** L'écran d'où la fiche s'est ouverte est celui où son retour ramène, avec ce qui y était cherché. */
	public function testBack(): void {

		[$cPass] = $this->subscribeAll(1);
		$ePass = $cPass->first();

		$getBack = fn(array $input) => $this->getViewData($this->runOpen(fn() => $this->runPage('pass/pass', '/abonnement/{id}', 'GET', ['id' => (string)$ePass['id']] + $input)))->back;

		$this->assertEquals(DeliveryUi::urlDate($this->eStructure, self::NEXT), $getBack(['origin' => 'delivery', 'date' => self::NEXT]), 'ouverte depuis la liste de préparation, la fiche y ramène');
		$this->assertEquals(DeliveryUi::urlDate($this->eStructure, self::NEXT).'?search=Lambert', $getBack(['origin' => 'delivery', 'date' => self::NEXT, 'search' => 'Lambert']), 'la liste cherchait un nom, la fiche y ramène avec lui');
		$this->assertEquals(OfferUi::url($ePass['offer']), $getBack(['origin' => 'offer']), 'ouverte depuis la page d\'une offre, elle y ramène');
		$this->assertEquals(NULL, $getBack([]), 'sans origine, aucun retour à elle');
		$this->assertEquals(NULL, $getBack(['origin' => 'sale', 'date' => self::NEXT]), 'une origine inconnue est ignorée');
		$this->assertEquals(NULL, $getBack(['origin' => 'delivery', 'date' => '2026-13-45']), 'une date invalide est ignorée');
		$this->assertEquals(NULL, $getBack(['origin' => 'delivery']), 'sans date, aucun retour à elle');

		$url = \structure\StructureUi::urlSellingPasses($this->eStructure);

		$this->assertEquals($url.'?tab=passes', $getBack(['origin' => 'console']), 'ouverte depuis l\'onglet « Abonnés », la fiche y ramène');
		$this->assertEquals($url.'?tab=passes&search=Lambert', $getBack(['origin' => 'console', 'search' => 'Lambert']), 'et avec le nom cherché');
		$this->assertEquals($url.'?tab=passes&search=Lambert&filter=closed&due=overpaid&offers='.$ePass['offer']['id'], $getBack(['origin' => 'console', 'search' => 'Lambert', 'filter' => 'closed', 'due' => 'overpaid', 'offers' => (string)$ePass['offer']['id']]), 'comme avec l\'état, le règlement et l\'offre');
		$this->assertEquals($url.'?tab=passes&due=owed&date='.self::NEXT, $getBack(['origin' => 'console', 'due' => 'owed', 'date' => self::NEXT]), 'et avec la date qui bornait « Reste dû »');
		$this->assertEquals($url.'?tab=passes', $getBack(['origin' => 'console', 'filter' => 'https://example.org', 'due' => 'https://example.org', 'offers' => 'https://example.org']), 'une valeur inconnue est ignorée');

		$this->assertTrue(str_contains(PassUi::getTitle($this->getRecordData($ePass)), 'href="'.$url.'?tab=passes"'), 'sans retour à elle, la fiche ouvre l\'onglet « Abonnés »');

	}

	/**
	 * `$number` abonnés neufs à l'offre du jeudi, à partir du 3 décembre, l'horloge au 5 décembre.
	 *
	 * @return array{0: \Collection}
	 */
	private function subscribeAll(int $number): array {

		$this->setClock('2026-11-29');

		$this->eOffer = $this->createOffer([
			'name' => 'Panier du jeudi',
			'deliveries' => 4,
			'weekday' => 4,
		]);

		$cPass = new \Collection();

		for($position = 1; $position <= $number; $position++) {
			$ePass = $this->subscribe($this->eOffer, ['startAt' => self::PAST], $this->createCustomer('Client', 'Numéro '.$position));
			$cPass[$ePass['id']] = $ePass;
		}

		$this->setClock(self::TODAY);

		return [$cPass];

	}

	private function getDelivery(Pass $ePass, string $date): Delivery {

		$eDelivery = $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['date'] === $date)->first();
		$this->assertTrue($eDelivery !== NULL, 'décor : une livraison le '.$date);

		return $eDelivery;

	}

	private function getDateData(string $date): \stdClass {
		return $this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', '/ferme/{id}/abonnements/livraisons/{date}', 'GET', ['id' => (string)$this->eStructure['id']] + $this->getInput($date))));
	}

	private function getInput(string $date): array {

		return [
			'structure' => (string)$this->eStructure['id'],
			'date' => $date,
		];

	}

	/** Un particulier neuf de la structure du décor, nommé par `CustomerLib::fillName()` comme à la saisie. */
	private function createCustomer(string $firstName, string $lastName): \selling\Customer {

		$eCustomer = new \selling\Customer([
			'structure' => $this->eStructure,
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'firstName' => $firstName,
			'lastName' => $lastName,
			'email' => 'pass-delivery-date-ai-'.uniqid().'@example.org',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		\selling\CustomerLib::create($eCustomer);

		return \selling\CustomerLib::getById($eCustomer['id']);

	}

}
?>
