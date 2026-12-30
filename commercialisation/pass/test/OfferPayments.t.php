<?php
namespace pass;

/**
 * Le nombre d'échéances qu'une offre propose à un nouvel abonné (`Offer.payments`) :
 *
 * - il ne dépasse ni les livraisons ni les centimes du prix, à la création comme dans « Modifier l'offre », et vaut 1 sur
 *   une offre réglée par la cagnotte ; un envoi qui ne porte pas le champ ne change rien à l'offre ;
 * - « Ajouter un abonné », « Ajouter des abonnés » et le renouvellement s'ouvrent sur ce nombre, ou sur celui que les
 *   livraisons restantes permettent ;
 * - le changer laisse aux abonnés en cours leurs échéances ;
 * - la fiche de l'offre le dit, et « Modifier l'offre » le propose encore quand le mode de règlement est figé.
 *
 * L'horloge est le dimanche 29 novembre 2026, et l'offre livre quatre fois, chaque jeudi, pour 80 €.
 *
 * Lancement : dev/test package=pass file=OfferPayments
 */
class OfferPaymentsTest extends PassFixtureTest {

	const TODAY = '2026-11-29';

	// L'offre telle que `createOffer()` la construit
	const OFFER = [
		'name' => 'Panier du jeudi',
		'type' => Offer::DATES,
		'deliveries' => 4,
		'frequency' => Offer::W1,
		'weekday' => 4,
		'dates' => NULL,
		'price' => 80.0,
	];

	// La même, telle que le tunnel et « Modifier l'offre » la postent
	const POSTED = [
		'name' => 'Panier posté',
		'type' => Offer::DATES,
		'deliveries' => '4',
		'frequency' => Offer::W1,
		'weekday' => '4',
		'startsStartAt' => '',
		'startsEndAt' => '',
		'startsDelay' => '',
		'price' => '80',
		'paymentMode' => Offer::SUBSCRIPTION,
		'payments' => '1',
	];

	public function setUp(): void {

		parent::setUp();

		$this->setContracts();
		$this->setAdminOnline();

	}

	// Une échéance tombe un jour de livraison : pas plus d'échéances que de livraisons
	public function testBoundByDeliveries(): void {

		$this->setClock(self::TODAY);

		$this->assertRefused(['Offer::payments.max'], $this->postCreate(['payments' => '5']), 'création, cinq échéances pour quatre livraisons');
		$this->assertEquals(0, $this->countPosted(), 'l\'offre refusée n\'est pas écrite');

		$this->assertAccepted(\RedirectAction::class, $this->postCreate(['payments' => '4']), 'création, quatre échéances pour quatre livraisons');

		$eOffer = $this->getPosted();

		$this->assertEquals(4, $eOffer['payments'], 'le nombre est écrit');

		$this->assertRefused(['Offer::payments.max'], $this->postUpdate($eOffer, ['payments' => '5']), 'modification, cinq échéances pour quatre livraisons');
		$this->assertEquals(4, $this->loadOffer($eOffer)['payments'], 'la modification refusée n\'écrit rien');

		$this->assertAccepted(\ReloadAction::class, $this->postUpdate($eOffer, ['deliveries' => '6', 'payments' => '6']), 'modification, les livraisons du même envoi donnent la borne');
		$this->assertEquals([6, 6], [$this->loadOffer($eOffer)['deliveries'], $this->loadOffer($eOffer)['payments']]);

	}

	// Une échéance vaut au moins un centime
	public function testBoundByCents(): void {

		$this->setClock(self::TODAY);

		$this->assertRefused(['Offer::payments.max'], $this->postCreate(['price' => '0.02', 'payments' => '3']), 'trois échéances pour deux centimes');
		$this->assertAccepted(\RedirectAction::class, $this->postCreate(['price' => '0.02', 'payments' => '2']), 'deux échéances pour deux centimes');
		$this->assertEquals(2, $this->getPosted()['payments']);

	}

	// Les livraisons d'une offre souscrite ne se postent plus : la borne lit celles de l'offre
	public function testBoundOnceSubscribed(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::OFFER);
		$this->subscribe($eOffer);

		$this->assertRefused(['Offer::payments.max'], $this->postUpdate($eOffer, ['payments' => '5']), 'cinq échéances pour les quatre livraisons de l\'offre');
		$this->assertEquals(1, $this->loadOffer($eOffer)['payments']);

		$this->assertAccepted(\ReloadAction::class, $this->postUpdate($eOffer, ['payments' => '4']), 'quatre échéances');
		$this->assertEquals(4, $this->loadOffer($eOffer)['payments']);

	}

	public function testWrongNumberRefused(): void {

		$this->setClock(self::TODAY);

		foreach(['', '0', '13', 'zz'] as $payments) {
			$this->assertRefused(['Offer::payments.check'], $this->postCreate(['payments' => $payments]), 'nombre posté « '.$payments.' »');
		}

		$this->assertEquals(0, $this->countPosted(), 'aucune offre n\'est écrite');

	}

	// Le nombre choisi avant la cagnotte reste dans le formulaire, qui le poste
	public function testWalletHasOnePayment(): void {

		$this->setClock(self::TODAY);

		$this->assertAccepted(\RedirectAction::class, $this->postCreate(['paymentMode' => Offer::WALLET, 'payments' => '3']), 'création à la cagnotte');

		$eOffer = $this->getPosted();

		$this->assertEquals([Offer::WALLET, 1], [$eOffer['paymentMode'], $eOffer['payments']], 'la cagnotte n\'a pas d\'échéance');

		$this->assertAccepted(\ReloadAction::class, $this->postUpdate($eOffer, ['payments' => '3']), 'retour au règlement en plusieurs fois');
		$this->assertEquals(3, $this->loadOffer($eOffer)['payments'], 'témoin : hors de la cagnotte, le nombre posté est écrit');

		$this->assertAccepted(\ReloadAction::class, $this->postUpdate($eOffer, ['paymentMode' => Offer::WALLET, 'payments' => '3']), 'passage à la cagnotte');
		$this->assertEquals(1, $this->loadOffer($eOffer)['payments'], 'le nombre d\'avant ne reste pas sur l\'offre');

	}

	// Une page ouverte avant que le champ existe s'envoie encore
	public function testMissingFieldChangesNothing(): void {

		$this->setClock(self::TODAY);

		$this->assertAccepted(\RedirectAction::class, $this->postCreate(['payments' => NULL]), 'création sans le champ');

		$eOffer = $this->getPosted();

		$this->assertEquals(1, $eOffer['payments'], 'une échéance');

		$this->assertAccepted(\ReloadAction::class, $this->postUpdate($eOffer, ['payments' => '3']), 'trois échéances');
		$this->assertAccepted(\ReloadAction::class, $this->postUpdate($eOffer, ['name' => 'Panier renommé', 'payments' => NULL]), 'modification sans le champ');

		$eOffer = $this->loadOffer($eOffer);

		$this->assertEquals(['Panier renommé', 3], [$eOffer['name'], $eOffer['payments']], 'le nom change, le nombre reste');

	}

	// Le nombre d'une offre ne vaut que pour les prochains abonnés
	public function testSubscriberKeepsPayments(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(['payments' => 2] + self::OFFER);
		$ePass = $this->subscribe($eOffer, ['payments' => 2]);

		$this->assertEquals([2, [40.0, 40.0]], [$ePass['payments'], $this->readPaymentsWritten($ePass)], 'décor : un abonné en deux fois');

		$this->assertAccepted(\ReloadAction::class, $this->postUpdate($eOffer, ['payments' => '3']), 'l\'offre passe à trois fois');

		$ePass = PassLib::getById($ePass['id']);

		$this->assertEquals([2, [40.0, 40.0]], [$ePass['payments'], $this->readPaymentsWritten($ePass)], 'l\'abonné garde ses deux échéances');
		$this->assertEquals(['3', 4], $this->readPanel('create', ['offer' => (string)$eOffer['id']]), 'le prochain abonné en a trois, [nombre choisi, nombres proposés]');

	}

	public function testPanelsOpenOnOffer(): void {

		$this->setClock(self::TODAY);

		$eCustomerGroup = $this->getCustomerGroup();

		// => [nombre choisi, nombres proposés]
		$cases = [
			'quatre livraisons, en une fois' => [self::OFFER, ['1', 4]],
			'quatre livraisons, en deux fois' => [['payments' => 2] + self::OFFER, ['2', 4]],
			'carnet de quatre livraisons, en trois fois' => [['type' => Offer::COUNT, 'payments' => 3] + self::OFFER, ['3', 4]],
		];

		foreach($cases as $case => [$input, $expected]) {

			$get = ['offer' => (string)$this->createOffer($input)['id']];

			$this->assertEquals($expected, $this->readPanel('create', $get), '« Ajouter un abonné », '.$case);
			$this->assertEquals($expected, $this->readPanel('createCollection', $get + ['group' => (string)$eCustomerGroup['id']]), '« Ajouter des abonnés », '.$case);

		}

	}

	public function testRenewalOpensOnOffer(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(['deliveries' => 2, 'payments' => 2] + self::OFFER);

		// Réglé en une fois : le renouvellement prend le nombre de l'offre, pas celui de l'abonnement qu'il suit
		$ePass = $this->subscribe($eOffer, ['payments' => 1]);

		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)->first()), 'décor : il ne lui reste que sa dernière livraison');

		$this->assertEquals(['2', 2], $this->readPanel('create', ['offer' => (string)$eOffer['id'], 'from' => (string)$ePass['id']]), '[nombre choisi, nombres proposés]');

	}

	// Une liste de dates entamée : le panneau s'ouvre sur ce que les livraisons restantes permettent
	public function testPanelBoundByDeliveriesLeft(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer([
			'deliveries' => 2,
			'frequency' => '',
			'weekday' => NULL,
			'dates' => ['2026-12-01', '2026-12-05'],
			'payments' => 2,
		] + self::OFFER);

		$get = ['offer' => (string)$eOffer['id']];

		$this->assertEquals(['2', 2], $this->readPanel('create', $get), 'témoin : les deux livraisons à venir, [nombre choisi, nombres proposés]');

		$this->setClock('2026-12-03');

		$this->assertEquals(['1', 1], $this->readPanel('create', $get), 'il ne reste que celle du 5 décembre');

	}

	// La phrase du mode de règlement parle de la première échéance dès l'ouverture, avant tout changement dans le panneau
	public function testMethodSentenceFollowsPayments(): void {

		$this->setClock(self::TODAY);

		// => [phrase du règlement en une fois cachée, phrase de la première échéance cachée]
		$cases = [
			'en une fois' => [1, [FALSE, TRUE]],
			'en deux fois' => [2, [TRUE, FALSE]],
		];

		foreach($cases as $case => [$payments, $expected]) {

			$form = $this->openPanel('create', ['offer' => (string)$this->createOffer(['payments' => $payments] + self::OFFER)['id']]);

			$this->assertEquals($expected, [
				$form->querySelector('.pass-create-once')->classList->contains('hide'),
				$form->querySelector('.pass-create-several')->classList->contains('hide'),
			], $case);

		}

	}

	public function testShownInRecord(): void {

		$this->setClock(self::TODAY);

		$cases = [
			'Règlement En une fois' => ['payments' => 1],
			'Règlement En 2 fois' => ['payments' => 2],
			'Règlement Par la cagnotte du client' => ['paymentMode' => Offer::WALLET],
		];

		$offers = array_map(fn(array $input) => $this->createOffer($input + self::OFFER), $cases);

		$html = $this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id'], 'tab' => 'offers'])[1];

		$listed = array_map(fn(array $row) => explode(' · ', $row[2])[1] ?? '', $this->getListRows($html, 'pass-offers-list'));
		$expectedListed = ['règlement en une fois', 'règlement en 2 fois', 'règlement par la cagnotte du client'];

		$this->assertEquals([[], 3], [array_diff($expectedListed, $listed), count($listed)], 'l\'onglet le dit sur la ligne de chacune, sans se lire comme une façon de livrer');

		foreach($offers as $expected => $eOffer) {

			$items = $this->getRecordItems($this->renderOfferPage($eOffer)[1]);

			$this->assertEquals($expected, $this->getText($items['Règlement'] ?? ''), json_encode($cases[$expected]).' : la page de l\'offre');

		}

	}

	// Figé au premier abonné, le mode de règlement laisse le nombre d'échéances changer, sauf à la cagnotte, qui n'en a pas
	public function testFieldInUpdate(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(['payments' => 2] + self::OFFER);
		$eOfferWallet = $this->createOffer(['paymentMode' => Offer::WALLET] + self::OFFER);

		$this->assertEquals(['2', FALSE], $this->readUpdateField($eOffer), 'sans abonné, [nombre choisi, champ caché]');
		$this->assertEquals(['1', TRUE], $this->readUpdateField($eOfferWallet), 'à la cagnotte sans abonné, le champ attend un autre mode');

		$this->subscribe($eOffer, ['payments' => 2]);
		$this->runOpen(fn() => $this->subscribe($eOfferWallet));

		$this->assertEquals(['2', FALSE], $this->readUpdateField($eOffer), 'souscrite, le champ reste');
		$this->assertEquals(NULL, $this->readUpdateField($eOfferWallet), 'souscrite à la cagnotte, aucun champ');

	}

	/**
	 * Le champ « Échéances » de « Modifier l'offre » : le nombre choisi et si le champ est caché, ou NULL sans champ.
	 *
	 * @return array{0: string, 1: bool}|null
	 */
	private function readUpdateField(Offer $eOffer): ?array {

		$field = $this->findRendered($this->renderPanel('pass/offer', 'update', ['id' => (string)$eOffer['id']]), 'form.pass-offer-update')->querySelector('[data-wrapper="payments"]');

		if($field === NULL) {
			return NULL;
		}

		return [
			$field->querySelector('select[name="payments"] option[selected]')?->getAttribute('value'),
			$field->classList->contains('hide'),
		];

	}

	private function openPanel(string $action, array $get): \Dom\Element {
		return $this->findRendered($this->renderPanel('pass/pass', $action, $get), 'form.pass-create');
	}

	/**
	 * Le nombre d'échéances sur lequel un panneau d'ajout s'ouvre, et combien il en propose.
	 *
	 * @return array{0: ?string, 1: int}
	 */
	private function readPanel(string $action, array $get): array {

		$form = $this->openPanel($action, $get);

		return [
			$form->querySelector('select[name="payments"] option[selected]')?->getAttribute('value'),
			$form->querySelectorAll('select[name="payments"] option')->length,
		];

	}

	// `$change` l'emporte sur l'offre postée, et une valeur NULL en retire le champ
	private function postCreate(array $change): \Action {
		return $this->post('doCreate', ['structure' => (string)$this->eStructure['id']], $change);
	}

	private function postUpdate(Offer $eOffer, array $change): \Action {
		return $this->post('doUpdate', ['id' => (string)$eOffer['id']], $change);
	}

	private function post(string $action, array $target, array $change): \Action {

		$productId = (string)$this->getProductContent()['id'];

		$input = $target + [
			'products' => [$productId],
			'number' => [$productId => '1'],
		] + $change + self::POSTED;

		return $this->runOpen(fn() => $this->runPage('pass/offer', $action, 'POST', array_filter($input, fn(mixed $value) => $value !== NULL)));

	}

	private function assertRefused(array $expected, \Action $action, string $label): void {

		if($this->assertTrue($action instanceof \FailAction, $label.' : refus attendu, reçu '.json_encode($this->describeAction($action))) === FALSE) {
			return;
		}

		$this->assertEquals($expected, array_column($action->getFailWatch()->get(), 1), $label);

	}

	private function assertAccepted(string $expected, \Action $action, string $label): void {
		$this->assertTrue($action instanceof $expected, $label.' : '.json_encode($this->describeAction($action)));
	}

	private function countPosted(): int {

		return Offer::model()
			->whereStructure($this->eStructure)
			->whereName(self::POSTED['name'])
			->count();

	}

	// L'offre que le dernier envoi a écrite
	private function getPosted(): Offer {

		$eOffer = Offer::model()
			->select('id')
			->whereStructure($this->eStructure)
			->whereName(self::POSTED['name'])
			->sort(['id' => SORT_DESC])
			->get();

		if($eOffer->empty()) {
			throw new \Exception('Aucune offre écrite par l\'envoi');
		}

		return $this->loadOffer($eOffer);

	}

}
?>
