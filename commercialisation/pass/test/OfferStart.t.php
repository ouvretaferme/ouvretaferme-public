<?php
namespace pass;

/**
 * La période et le délai d'une offre à rythme, qui bornent la première livraison d'un abonné (lot S1-p) :
 *
 * - les premières livraisons proposées partent au plus tôt d'aujourd'hui plus le délai et du début de la période, et
 *   s'arrêtent à sa fin ; les livraisons suivantes ne sont pas bornées ;
 * - une période qui a une fin les propose toutes, un an au plus, dans « Ajouter un abonné » comme au renouvellement, et
 *   chacune s'enregistre ; sans fin, et sur une liste de dates, les quatre prochaines ;
 * - une offre où plus aucune ne tombe est close : l'ajout d'un abonné est refusé ;
 * - le tunnel refuse une fin avant le début, une période sans jour du rythme et une offre qui naîtrait close, et
 *   oublie la période et le délai hors d'un rythme ;
 * - « Modifier » change la période et le délai d'une offre souscrite sans toucher au rythme.
 *
 * L'horloge est le dimanche 29 novembre 2026, et l'offre livre chaque jeudi.
 *
 * Lancement : dev/test package=pass file=OfferStart
 */
class OfferStartTest extends PassFixtureTest {

	const TODAY = '2026-11-29';

	// L'offre à rythme du tunnel, livrée le jeudi
	const RHYTHM = [
		'name' => 'Panier du jeudi',
		'type' => Offer::DATES,
		'deliveries' => 6,
		'frequency' => Offer::W1,
		'weekday' => 4,
		'dates' => NULL,
		'price' => 30.0,
		'paymentMode' => Offer::SUBSCRIPTION,
	];

	public function testWithoutBounds(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::RHYTHM);

		$this->assertEquals(NULL, $eOffer['startsStartAt']);
		$this->assertEquals(NULL, $eOffer['startsEndAt']);
		$this->assertEquals(NULL, $eOffer['startsDelay']);
		$this->assertEquals(['2026-12-03', '2026-12-10', '2026-12-17', '2026-12-24'], OfferLib::getStarts($eOffer), 'sans bornes, les quatre prochains jeudis');

		$eOfferList = $this->createOffer([
			'frequency' => '',
			'weekday' => NULL,
			'dates' => ['2026-12-01', '2026-12-05', '2026-12-12', '2026-12-19', '2026-12-26', '2027-01-09'],
		] + self::RHYTHM);

		$this->assertEquals(['2026-12-01', '2026-12-05', '2026-12-12', '2026-12-19'], OfferLib::getStarts($eOfferList), 'une liste de six dates, les quatre prochaines');

	}

	// La période que la fiche annonce est celle où l'on choisit, jusqu'au jour de sa fin compris
	public function testEveryDateUntilTheEnd(): void {

		$this->setClock(self::TODAY);

		$getStarts = fn(array $input) => OfferLib::getStarts($this->createOffer($input + self::RHYTHM));

		$thursdays = [
			'2026-12-03', '2026-12-10', '2026-12-17', '2026-12-24', '2026-12-31',
			'2027-01-07', '2027-01-14', '2027-01-21', '2027-01-28',
			'2027-02-04', '2027-02-11', '2027-02-18', '2027-02-25',
			'2027-03-04', '2027-03-11',
		];

		$this->assertEquals($thursdays, $getStarts(['startsEndAt' => '2027-03-14']), 'les quinze jeudis d\'avant le dimanche 14 mars');
		$this->assertEquals($thursdays, $getStarts(['startsEndAt' => '2027-03-11']), 'une fin le jeudi 11 mars le propose encore');
		$this->assertEquals(array_slice($thursdays, 0, 14), $getStarts(['startsEndAt' => '2027-03-10']), 'une fin la veille du jeudi 11 mars ne le propose plus');

		$this->assertEquals(
			['2026-12-03', '2026-12-17', '2026-12-31', '2027-01-14', '2027-01-28', '2027-02-11', '2027-02-25', '2027-03-11'],
			$getStarts(['startsEndAt' => '2027-03-14', 'frequency' => Offer::W2]),
			'toutes les deux semaines, un jeudi sur deux'
		);

		$this->assertEquals(
			['2027-01-07', '2027-01-14', '2027-01-21', '2027-01-28', '2027-02-04', '2027-02-11'],
			$getStarts(['startsStartAt' => '2027-01-01', 'startsEndAt' => '2027-02-14', 'startsDelay' => 2]),
			'une période qui n\'a pas commencé, de son début à sa fin'
		);

	}

	// Le jeudi 7 janvier, sixième date de la période, fermé : il disparait de la liste, et ceux d'après restent
	public function testClosedDateUntilTheEnd(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(['startsEndAt' => '2027-01-21'] + self::RHYTHM);

		$this->assertEquals(['2026-12-31', '2027-01-07', '2027-01-14', '2027-01-21'], array_slice(OfferLib::getStarts($eOffer), 4), 'témoin : ouvert, le 7 janvier est proposé');

		$this->assertTrue(DeliveryLib::closeDate(new \Collection([$eOffer['id'] => $eOffer]), '2027-01-07'), 'décor : le 7 janvier fermé');

		$this->assertEquals(
			['2026-12-03', '2026-12-10', '2026-12-17', '2026-12-24', '2026-12-31', '2027-01-14', '2027-01-21'],
			OfferLib::getStarts($this->loadOffer($eOffer))
		);

	}

	// Le panneau « Ajouter un abonné » d'une offre ouverte quinze semaines : la dixième date de sa liste s'enregistre
	public function testSubscribeOnAFarDate(): void {

		$this->setClock(self::TODAY);
		$this->setContracts();

		$eOffer = $this->createOffer(['startsEndAt' => '2027-03-14'] + self::RHYTHM);

		$form = $this->openPanel(['offer' => (string)$eOffer['id']]);
		$starts = $this->readStarts($form);

		$this->assertEquals([15, '2027-02-04', '2027-03-11'], [count($starts), $starts[9] ?? NULL, array_last($starts)], 'la liste du panneau va jusqu\'à la fin de la période');

		// Le champ « Règlement », que le choix d'une date recharge
		$action = $this->runOpen(fn() => $this->runPage('pass/pass', 'payments', 'POST', [
			'offer' => (string)$eOffer['id'],
			'startAt' => '2027-02-04',
			'price' => '30',
			'payments' => '1',
		]));

		$this->assertTrue($action instanceof \ViewAction, 'le règlement se recalcule sur la dixième date : '.json_encode($this->describeAction($action)));

		$action = $this->submitPanel($form, '2027-02-04');
		$cPass = $this->getPasses($eOffer);

		if($this->assertDecorPresent($cPass->count() === 1, 'l\'abonnement est écrit : '.json_encode($this->describeAction($action))) === FALSE) {
			return;
		}

		$this->assertEquals('2027-02-04', $cPass->first()['startAt'], 'il commence à la dixième date');
		$this->assertEquals(
			['2027-02-04', '2027-02-11', '2027-02-18', '2027-02-25', '2027-03-04', '2027-03-11'],
			array_values($this->getDeliveries($cPass->first())->getColumn('date')),
			'et ses six livraisons en partent'
		);

	}

	/**
	 * Une période qui finit dans trois ans : le panneau s'arrête un an après aujourd'hui, au jeudi 25 novembre 2027, et
	 * l'envoi refuse le jeudi suivant, que l'offre ne propose pas encore.
	 */
	public function testStartsStopAfterAYear(): void {

		$this->setClock(self::TODAY);
		$this->setContracts();

		$eOffer = $this->createOffer(['startsEndAt' => '2029-11-29'] + self::RHYTHM);

		$form = $this->openPanel(['offer' => (string)$eOffer['id']]);
		$starts = $this->readStarts($form);

		$this->assertEquals([52, '2026-12-03', '2027-11-25'], [count($starts), $starts[0], array_last($starts)], 'les cinquante-deux jeudis de l\'année');

		$this->assertEquals([\FailAction::class, ['Pass::startAt.offered']], $this->describeAction($this->submitPanel($form, '2027-12-02')), 'le jeudi d\'après est refusé');
		$this->assertEquals(0, $this->getPasses($eOffer)->count(), 'et rien n\'est écrit');

		$action = $this->submitPanel($form, '2027-11-25');

		$this->assertEquals(['2027-11-25'], array_values($this->getPasses($eOffer)->getColumn('startAt')), 'témoin : le dernier jeudi proposé s\'enregistre : '.json_encode($this->describeAction($action)));

		// Un an se compte depuis le début de la période quand il est à venir
		$starts = OfferLib::getStarts($this->createOffer(['startsStartAt' => '2027-06-01', 'startsEndAt' => '2029-11-29'] + self::RHYTHM));

		$this->assertEquals(['2027-06-03', '2028-06-01'], [$starts[0], array_last($starts)], 'du début de la période à un an après lui');

	}

	// Le renouvellement d'un abonnement de deux livraisons, les 3 et 10 décembre, sur une offre ouverte jusqu'au 28 janvier
	public function testRenewUntilTheEnd(): void {

		$this->setClock(self::TODAY);
		$this->setContracts();

		$eOffer = $this->createOffer(['deliveries' => 2, 'startsEndAt' => '2027-01-28'] + self::RHYTHM);
		$ePass = $this->subscribe($eOffer);

		// À sa dernière livraison, l'abonnement se renouvelle
		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)->first()), 'décor : la première livraison faite');

		$form = $this->openPanel(['offer' => (string)$eOffer['id'], 'from' => (string)$ePass['id']]);

		$this->assertEquals(
			['2026-12-17', '2026-12-24', '2026-12-31', '2027-01-07', '2027-01-14', '2027-01-21', '2027-01-28'],
			$this->readStarts($form),
			'les jeudis d\'après la dernière livraison, jusqu\'à la fin de la période'
		);

		$action = $this->submitPanel($form, '2027-01-28');

		$this->assertEquals(['2026-12-03', '2027-01-28'], array_values($this->getPasses($eOffer)->getColumn('startAt')), 'le renouvellement commence au dernier jour de la période : '.json_encode($this->describeAction($action)));

	}

	// Le renouvellement d'un abonnement (`after`) : les premières livraisons d'après la dernière du carnet en cours
	public function testAfter(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::RHYTHM);

		$this->assertEquals(['2026-12-24', '2026-12-31', '2027-01-07', '2027-01-14'], OfferLib::getStarts($eOffer, '2026-12-17'), 'les jeudis d\'après le jeudi 17');
		$this->assertEquals(['2026-12-03', '2026-12-10', '2026-12-17', '2026-12-24'], OfferLib::getStarts($eOffer, '2026-11-26'), 'un carnet fini avant aujourd\'hui ne recule pas les dates');

		$eOfferDelay = $this->createOffer(['startsDelay' => 7] + self::RHYTHM);
		$this->assertEquals(['2026-12-10', '2026-12-17', '2026-12-24', '2026-12-31'], OfferLib::getStarts($eOfferDelay, '2026-12-03'), 'le délai l\'emporte sur une dernière livraison plus proche');

		// L'offre naît avant sa première date, qui est passée aujourd'hui
		$this->setClock('2026-11-15');

		$eOfferList = $this->createOffer([
			'deliveries' => 4,
			'frequency' => '',
			'weekday' => NULL,
			'dates' => ['2026-11-19', '2026-12-03', '2026-12-17', '2027-01-07'],
		] + self::RHYTHM);

		$this->setClock(self::TODAY);

		$this->assertEquals(['2027-01-07'], OfferLib::getStarts($eOfferList, '2026-12-17'), 'une liste, les dates d\'après la dernière livraison');
		$this->assertEquals(['2026-12-03', '2026-12-17', '2027-01-07'], OfferLib::getStarts($eOfferList, '2026-11-01'), 'une liste, jamais une date passée');
		$this->assertEquals([], OfferLib::getStarts($eOfferList, '2027-01-07'), 'une liste épuisée n\'a plus de première livraison');

	}

	public function testDelay(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(['startsDelay' => 7] + self::RHYTHM);

		// Le jeudi 3 décembre tombe avant le dimanche 6
		$this->assertEquals(['2026-12-10', '2026-12-17', '2026-12-24', '2026-12-31'], OfferLib::getStarts($eOffer));

	}

	public function testStartInFuture(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(['startsStartAt' => '2027-01-01', 'startsDelay' => 2] + self::RHYTHM);

		$this->assertTrue($eOffer->isOpen(), 'une période qui n\'a pas commencé laisse l\'offre ouverte');
		$this->assertEquals(['2027-01-07', '2027-01-14', '2027-01-21', '2027-01-28'], OfferLib::getStarts($eOffer));

	}

	public function testEndCutsAndFollowingDeliveriesNotBounded(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(['startsEndAt' => '2026-12-17'] + self::RHYTHM);

		$this->assertEquals(['2026-12-03', '2026-12-10', '2026-12-17'], OfferLib::getStarts($eOffer));

		// Six livraisons depuis la dernière première livraison possible, la dernière après la fin de la période
		$this->assertEquals(
			['2026-12-17', '2026-12-24', '2026-12-31', '2027-01-07', '2027-01-14', '2027-01-21'],
			OfferLib::getDates($eOffer, '2026-12-17')
		);

	}

	// Une seule date reste, puis aucune : l'offre est close et l'ajout d'un abonné refusé
	public function testClosed(): void {

		$this->setClock('2027-01-20');

		$eOffer = $this->createOffer(['startsStartAt' => '2026-12-01', 'startsEndAt' => '2027-01-28', 'startsDelay' => 2] + self::RHYTHM);

		$this->assertEquals(['2027-01-28'], OfferLib::getStarts($eOffer), 'le jeudi 21 tombe avant le vendredi 22');
		$this->assertTrue($eOffer->isOpen());

		$this->setClock('2027-01-29');

		$this->assertEquals([], OfferLib::getStarts($eOffer));
		$this->assertFalse($eOffer->isOpen());
		// La structure du décor n'a pas la fonctionnalité Abonnements : `acceptSubscribe()` fermé par l'offre se voit
		// dans Chrome sur une structure ouverte, ici seule la date refusée le prouve
		$this->assertFalse($eOffer->acceptSubscribe());

		$ePass = new Pass([
			'structure' => $this->eStructure,
			'offer' => $eOffer,
		]);

		$fw = new \FailWatch();

		$ePass->build(['startAt'], ['startAt' => '2027-01-28'], new \PropertyList('create'));

		$this->assertTrue($fw->has('Pass::startAt.offered'), 'une date sortie de la période est refusée');

	}

	public function testRefusals(): void {

		$this->setClock(self::TODAY);

		$this->assertTrue($this->build(['startsStartAt' => '2026-12-10', 'startsEndAt' => '2026-12-03'])->has('Offer::startsEndAt.order'), 'fin avant le début');
		$this->assertTrue($this->build(['startsStartAt' => '2026-12-04', 'startsEndAt' => '2026-12-09'])->has('Offer::startsEndAt.weekday'), 'aucun jeudi entre le vendredi et le mercredi');
		$this->assertTrue($this->build(['startsEndAt' => '2026-12-05', 'startsDelay' => 7])->has('Offer::startsDelay.open'), 'plus aucun jeudi avant la fin, délai compté');
		$this->assertTrue($this->build(['startsEndAt' => '2026-11-20'])->has('Offer::startsDelay.open'), 'une fin passée');
		$this->assertTrue($this->build(['startsDelay' => -1])->has('Offer::startsDelay.check'), 'un délai négatif');

		$fw = $this->build(['startsStartAt' => '2026-12-03', 'startsEndAt' => '2026-12-03', 'startsDelay' => 4]);
		$this->assertTrue($fw->ok(), 'un seul jeudi, à quatre jours : '.json_encode($fw->get()));

	}

	// Hors d'un rythme, la période et le délai postés sont oubliés
	public function testOnlyRhythm(): void {

		$this->setClock(self::TODAY);

		$starts = ['startsStartAt' => '2026-12-01', 'startsEndAt' => '2026-12-31', 'startsDelay' => 3];

		$eOfferList = $this->createOffer($starts + [
			'deliveries' => 2,
			'frequency' => '',
			'weekday' => NULL,
			'dates' => ['2026-12-02', '2026-12-09'],
		] + self::RHYTHM);

		$eOfferCount = $this->createOffer($starts + ['type' => Offer::COUNT, 'deliveries' => 3] + self::RHYTHM);

		foreach(['liste' => $eOfferList, 'nombre' => $eOfferCount] as $label => $eOffer) {

			$this->assertEquals(NULL, $eOffer['startsStartAt'], $label);
			$this->assertEquals(NULL, $eOffer['startsEndAt'], $label);
			$this->assertEquals(NULL, $eOffer['startsDelay'], $label);
			$this->assertTrue($eOffer->acceptUpdate(), $label.' : « Modifier » s\'ouvre aussi sans rythme');

		}

	}

	// « Modifier » rouvre une offre souscrite et close, sans toucher au rythme
	public function testUpdate(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(['startsEndAt' => '2026-12-03'] + self::RHYTHM);
		$this->subscribe($eOffer);

		$this->setClock('2026-12-04');

		$this->assertFalse($eOffer->isOpen());
		$this->assertTrue($eOffer->acceptUpdate());

		OfferLib::fillPasses($eOffer);
		$properties = OfferLib::getPropertiesUpdate()($eOffer);

		$fw = new \FailWatch();

		$eOffer->build($properties, [
			'name' => self::RHYTHM['name'],
			'startsStartAt' => '',
			'startsEndAt' => '2027-01-28',
			'startsDelay' => '2',
			'frequency' => Offer::W2,
			'deliveries' => 12,
			'price' => '30',
		], new \PropertyList('update'));

		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		OfferLib::update($eOffer, $properties);

		$eOffer = $this->loadOffer($eOffer);

		$this->assertEquals(NULL, $eOffer['startsStartAt']);
		$this->assertEquals('2027-01-28', $eOffer['startsEndAt']);
		$this->assertEquals(2, $eOffer['startsDelay']);
		$this->assertEquals(Offer::W1, $eOffer['frequency'], 'le rythme posté est ignoré');
		$this->assertEquals(6, $eOffer['deliveries']);
		$this->assertEquals(30.0, $eOffer['price']);
		$this->assertTrue($eOffer->isOpen());
		$this->assertEquals(
			['2026-12-10', '2026-12-17', '2026-12-24', '2026-12-31', '2027-01-07', '2027-01-14', '2027-01-21', '2027-01-28'],
			OfferLib::getStarts($eOffer),
			'du premier jeudi d\'après le délai à la fin de la période'
		);

		// Une période close de nouveau est refusée
		$fw = new \FailWatch();

		$eOffer->build(['startsStartAt', 'startsEndAt', 'startsDelay'], ['startsStartAt' => '', 'startsEndAt' => '2026-12-05', 'startsDelay' => ''], new \PropertyList('update'));

		$this->assertTrue($fw->has('Offer::startsDelay.open'));

	}

	// La route ne s'ouvre qu'aux structures du package, l'offre lue en base portant la sienne : celle qui est postée est ouverte
	public function testUpdateRouteRefused(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(['startsEndAt' => '2026-12-17'] + self::RHYTHM);

		PassSetting::$structures = [\structure\FixtureLib::F2];

		$action = $this->runPage('pass/offer', 'doUpdate', 'POST', [
			'id' => (string)$eOffer['id'],
			'structure' => (string)\structure\FixtureLib::F2,
			'startsEndAt' => '2027-06-30',
		]);

		$this->assertTrue($action instanceof \NotExistsAction, 'l\'offre d\'une structure fermée n\'existe pas, quelle que soit la structure postée');
		$this->assertEquals('2026-12-17', $this->loadOffer($eOffer)['startsEndAt'], 'rien n\'est écrit');

	}

	// Le tunnel entier, comme `offer:doCreate` le construit : les dates avant la période et le délai
	private function build(array $input): \FailWatch {

		$eOffer = new Offer([
			'structure' => $this->eStructure,
		]);

		$fw = new \FailWatch();

		$eOffer->build(OfferLib::getPropertiesCreate(), $input + self::RHYTHM, new \PropertyList('create'));

		return $fw;

	}

	// Le formulaire du panneau d'ajout, ouvert depuis l'offre ou depuis l'abonnement que `from` renouvelle
	private function openPanel(array $get): \Dom\Element {
		return $this->findRendered($this->renderPanel('pass/pass', 'create', $get), 'form.pass-create');
	}

	// Les premières livraisons que la liste du panneau donne à choisir
	private function readStarts(\Dom\Element $form): array {
		return array_map(fn(\Dom\Element $option) => $option->getAttribute('value'), iterator_to_array($form->querySelectorAll('select[name="startAt"] option')));
	}

	/**
	 * Le panneau envoyé à son adresse, avec ses propres champs, `$startAt` choisi. Le client est celui de l'abonnement
	 * renouvelé, que le panneau porte, ou celui du décor, que la recherche y poserait.
	 */
	private function submitPanel(\Dom\Element $form, string $startAt): \Action {

		$input = [];

		foreach($form->querySelectorAll('input[name], select[name]') as $field) {

			$value = ($field->localName === 'select') ?
				($field->querySelector('option[selected]') ?? $field->querySelector('option'))?->getAttribute('value') :
				$field->getAttribute('value');

			$input[$field->getAttribute('name')] = $value ?? '';

		}

		[$page, $action] = explode(':', ltrim($form->getAttribute('data-ajax-form'), '/'));

		return $this->runOpen(fn() => $this->runPage($page, $action, 'POST', ['startAt' => $startAt] + $input + ['customer' => (string)$this->getCustomer()['id']]));

	}

	// Les abonnements écrits sur l'offre, dans l'ordre de souscription
	private function getPasses(Offer $eOffer): \Collection {

		return Pass::model()
			->select(['id', 'startAt'])
			->whereOffer($eOffer)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

}
?>
