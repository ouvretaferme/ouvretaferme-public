<?php
namespace pass;

/**
 * Les rangées de la fiche d'un abonnement (`PassUi::getRecord()`) que ni le règlement ni les gestes n'occupent, et son
 * historique.
 *
 * - « Offre » dit quand l'offre livre et ouvre sa page, archivée comprise ;
 * - « Montant » dit le prix, son hors taxes et sa TVA ;
 * - « Adresse de livraison » dit celle de la souscription, quand elle n'a pas de point de retrait ; quand elle en a un,
 *   « Mode de livraison » dit le nom du point, ou l'adresse d'une livraison à domicile ;
 * - « Commentaire interne » porte le nom que lui donne la vente ;
 * - « Livraisons » compte à part celles qu'une date fermée laisse à décaler ;
 * - « Documents » n'ouvre pas une facture qui n'a pas encore son numéro ;
 * - l'historique dit la souscription en une ligne, puis les avoirs et la résiliation, que l'historique de la vente ne porte
 *   pas ;
 * - la fiche n'existe pas pour une structure fermée aux abonnements ;
 * - lire la fiche ne coûte pas une requête de plus par livraison.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : php framework/lime.php -e dev dev/test package=pass file=RecordItems
 */
class RecordItemsTest extends PassFixtureTest {

	const TODAY = '2026-12-05';

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::TODAY.' 12:00:00');

	}

	/** Une offre à dates et un carnet : la rangée dit le rythme, sans le nombre de livraisons, que « Livraisons » compte. */
	public function testOffer(): void {

		$read = fn(Offer $eOffer, array $input = []): string => $this->readRecordItem($this->renderRecordHead($this->subscribe($eOffer, $input))[1], s("Offre"));

		$this->assertEquals('Panier d\'hiver chaque mardi', $read($this->createOffer(['name' => 'Panier d\'hiver'])), 'l\'offre à dates');
		$this->assertEquals('Carnet sans date fixée', $read($this->createOffer(['name' => 'Carnet', 'type' => Offer::COUNT]), ['startAt' => NULL]), 'le carnet');

	}

	/** L'offre archivée depuis la souscription reste au bout de son lien. */
	public function testArchivedOffer(): void {

		$ePass = $this->subscribe($this->createOffer(['name' => 'Panier d\'hiver']));

		// Sans OfferLib : seul compte le statut que l'archivage laisse
		Offer::model()->update($ePass['offer'], ['status' => Offer::ARCHIVED]);

		$url = OfferUi::url($ePass['offer']);

		$link = self::parseRendered($this->getRecordItems($this->renderRecordHead($ePass)[1])[s("Offre")])->querySelector('a');

		$this->assertEquals([$url, 'Panier d\'hiver'], [$link->getAttribute('href'), $link->textContent], 'la rangée ouvre la page de l\'offre');

	}

	/** 30 € d'un produit à 5,5 % de TVA. */
	public function testPrice(): void {

		$ePass = $this->subscribe($this->createOffer([], [$this->getProduct()['id'] => 1]));

		$this->assertDecorPresent($this->getRecordData($ePass)['sale']['hasVat'], 'la structure '.static::STRUCTURE.' facture la TVA');
		$this->assertEquals('30,00 € 28,44 € HT, 1,56 € de TVA à 5,5 %', $this->readRecordItem($this->renderRecordHead($ePass)[1], s("Montant")), 'le prix, le hors taxes et la TVA');

	}

	/** Sans point de retrait et avec l'adresse du compte du client : la rangée la nomme, sans parler de mode de livraison. */
	public function testDeliveryAddress(): void {

		$ePass = $this->subscribe($this->createOffer());

		$read = function() use($ePass): array {

			$body = $this->renderRecordHead($ePass)[1];

			return array_map(fn(string $label) => $this->readRecordItem($body, $label), [s("Adresse de livraison"), s("Mode de livraison")]);

		};

		$this->assertEquals(['', ''], $read(), 'témoin : sans adresse, aucune rangée');

		// Sans SaleLib : seule compte l'adresse que la boutique recopie du compte (`PassLib::createBasket()`)
		\selling\Sale::model()->update($ePass['sale'], ['deliveryStreet1' => '12 rue des Lilas', 'deliveryPostcode' => '63000', 'deliveryCity' => 'Clermont-Ferrand']);

		$this->assertEquals(['12 rue des Lilas 63000 Clermont-Ferrand', ''], $read(), 'l\'adresse, sous son nom');

	}

	/**
	 * Un point de retrait choisi en boutique se dit par son nom, et une tournée à domicile par l'adresse du client, qui ne se
	 * répète pas sous « Adresse de livraison ».
	 */
	public function testDeliveryPoint(): void {

		$ePass = $this->subscribe($this->createOffer());

		$read = function(array $values) use($ePass): array {

			// Sans SaleLib : seuls comptent le point et l'adresse que la boutique écrit (`PassLib::createBasket()`)
			\selling\Sale::model()->update($ePass['sale'], $values);

			$body = $this->renderRecordHead($ePass)[1];

			return array_map(fn(string $label) => $this->readRecordItem($body, $label), [s("Mode de livraison"), s("Adresse de livraison")]);

		};

		$ePointPlace = $this->getPoint();

		$this->assertEquals(['Livraison en point de retrait '.$ePointPlace['name'], ''], $read(['shopPoint' => $ePointPlace]), 'le point de retrait, par son nom');

		// Sans build() : ni le nom ni la zone de la tournée ne sont le sujet
		$ePointHome = new \shop\Point([
			'structure' => $this->eStructure,
			'name' => 'Tournée du décor '.uniqid(),
			'type' => \shop\Point::HOME,
			'mode' => \shop\Point::TOUR,
			'zone' => 'Rues du décor',
			'status' => \shop\Point::ACTIVE,
		]);

		\shop\PointLib::create($ePointHome);

		$address = ['deliveryStreet1' => '12 rue des Lilas', 'deliveryPostcode' => '63000', 'deliveryCity' => 'Clermont-Ferrand'];

		$this->assertEquals(['Livraison à domicile 12 rue des Lilas 63000 Clermont-Ferrand', ''], $read(['shopPoint' => $ePointHome] + $address), 'la tournée, par l\'adresse du client');

	}

	/** Le commentaire de la vente, que le client ne lit ni n'écrit : la rangée le dit interne, comme la page de la vente. */
	public function testComment(): void {

		$ePass = $this->subscribe($this->createOffer());

		$read = fn(): string => $this->readRecordItem($this->renderRecordHead($ePass)[1], 'Commentaire interne');

		$this->assertEquals('', $read(), 'témoin : sans commentaire, aucune rangée');

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);
		$eSale['comment'] = 'Préfère les petits paniers';
		\selling\SaleLib::update($eSale, ['comment']);

		$this->assertEquals('Préfère les petits paniers', $read(), 'le commentaire, sous son nom');

	}

	/** Trois livraisons à venir, la date de la 1re fermée depuis : elle se compte à part de celles qui partent à leur date. */
	public function testClosedDate(): void {

		$eOffer = $this->createOffer([
			'frequency' => NULL,
			'weekday' => NULL,
			'deliveries' => 3,
			'dates' => ['2026-12-08', '2026-12-15', '2026-12-22'],
		]);
		$ePass = $this->subscribe($eOffer);

		$this->assertEquals('3 à livrer', $this->readRecordItem($this->renderRecordHead($ePass)[1], s("Livraisons")), 'témoin : toutes à livrer');

		// Sans « Fermer la date », qui décalerait la livraison
		Offer::model()->update($eOffer, ['closedDates' => ['2026-12-08']]);

		$this->assertEquals('2 à livrer 1 à décaler', $this->readRecordItem($this->renderRecordHead($ePass)[1], s("Livraisons")), 'celle de la date fermée est à décaler');

	}

	/**
	 * La facture créée attend son numéro, puis l'a, et la facture de l'avoir d'une livraison annulée ensuite attend le sien. Une
	 * pièce sans numéro n'a ni page ni PDF : la rangée la nomme sans lien.
	 */
	public function testDocuments(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT]), ['startAt' => NULL]);

		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)->first()), 'décor : une livraison faite');
		self::createInvoices($ePass['sale']);

		// Le texte tel qu'il se lit, la virgule collée à la pièce qu'elle suit, et le nombre de liens
		$read = function() use($ePass): array {

			$documents = self::parseRendered($this->getRecordItems($this->renderRecordHead($ePass)[1])[s("Documents")])->querySelector('.util-record-value');

			return [str_replace("\u{A0}", ' ', $documents->textContent), $documents->querySelectorAll('a')->length];

		};

		$this->assertEquals(['Facture création en cours', 0], $read(), 'sans numéro, aucun lien');

		$eInvoice = \selling\InvoiceLib::getById(\selling\SaleLib::getById($ePass['sale']['id'])['invoice']['id'], \selling\Invoice::getSelection());
		self::setGenerated($eInvoice);

		$number = \selling\InvoiceLib::getById($eInvoice['id'], ['number'])['number'];

		$this->assertDecorPresent($number !== NULL, 'le numéro de la facture');
		$this->assertEquals(['Facture '.$number, 1], $read(), 'numérotée, elle s\'ouvre');

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::cancel(DeliveryLib::getById($this->getDeliveries($ePass)->last()['id']))), 'décor : la dernière livraison annulée');

		$document = \selling\Sale::model()
			->select(['document'])
			->whereDuplicateOf($ePass['sale'])
			->get()['document'];

		$this->assertEquals(['Facture '.$number.', Facture d\'avoir création en cours, Avoir n°'.$document, 2], $read(), 'la facture de l\'avoir attend, son avoir s\'ouvre');

	}

	/**
	 * Souscrit, et le lendemain une livraison faite puis résilié, 25 € d'avoir pour les cinq autres. La création de la vente, au
	 * même instant que son entrée dans Livré, ne se lit pas à part.
	 */
	public function testHistory(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT]), ['startAt' => NULL]);

		$this->assertTrue($this->runOpen(fn() => \selling\HistoryLib::getBySale($ePass['sale']))->count() > 1, 'témoin : la vente a plusieurs faits pour sa souscription');
		$this->assertEquals([s("Souscrit")], $this->readHistory($ePass), 'une ligne');

		$this->setClock('2026-12-06 12:00:00');

		$eDelivery = $this->getDeliveries($ePass)->first();

		$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : une livraison faite');
		$this->assertTrue(PassLib::cancel(new Pass(['id' => $ePass['id'], 'canceledReason' => NULL, 'cancelEnd' => $eDelivery['id']])), 'décor : résilié après elle');

		$document = \selling\Sale::model()
			->select(['document'])
			->whereDuplicateOf($ePass['sale'])
			->get()['document'];

		$this->assertEquals(['Avoir n°'.$document.' de 25,00 €', 'Résilié', 'Souscrit'], $this->readHistory($ePass), 'le plus récent en premier, la souscription en dernier');

	}

	/** La structure du décor est fermée au package (`PassFixtureTest::setUp()`), que `runOpen()` lui ouvre. */
	public function testClosedStructure(): void {

		$ePass = $this->subscribe($this->createOffer());

		$open = fn(): \Action => $this->runPage('pass/pass', '/abonnement/{id}', 'GET', ['id' => (string)$ePass['id']]);

		$this->assertTrue($this->runOpen($open) instanceof \ViewAction, 'témoin : ouverte, la fiche se lit');
		$this->assertTrue($open() instanceof \NotExistsAction, 'fermée, l\'adresse ne mène à rien');

	}

	/** Neuf livraisons à venir au lieu de trois, la fiche lit la base autant de fois. */
	public function testQueries(): void {

		$count = function(int $deliveries): int {

			$ePass = $this->subscribe($this->createOffer(['deliveries' => $deliveries]));

			// Une première lecture remplit les caches du processus
			$this->renderRecordHead($ePass);

			return $this->countQueries(function() use($ePass, $deliveries) {
				$this->assertEquals($deliveries, count($this->getRecordRows($this->renderRecordHead($ePass)[1], 'deliveries')), 'témoin : '.$deliveries.' livraisons');
			});

		};

		$this->assertEquals($count(3), $count(9), 'autant de requêtes');

	}

	/**
	 * Les faits de l'historique, dans l'ordre de l'écran.
	 *
	 * @return list<string>
	 */
	private function readHistory(Pass $ePass): array {

		preg_match_all('/<li class="util-procedure-step[^>]*>.*?<div>(.*?)<\/div>/s', $this->getRecordBlock($this->renderRecordHead($ePass)[1], s("Historique")), $names);

		return array_map(self::readRendered(...), $names[1]);

	}

}
?>
