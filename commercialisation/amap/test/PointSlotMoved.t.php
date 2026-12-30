<?php
namespace amap;

/**
 * Le créneau d'un point de retrait, que les distributions sans créneau à elles reprennent : quand le bureau le
 * change, son panneau dit combien de distributions à venir changent d'heure et propose de prévenir ceux qui
 * retirent à ce point (`DistributionLib::preparePointSlot()`).
 *
 * Ce qui s'y prouve :
 * 1. le panneau compte les distributions à venir de ce point, sans celle qui a son propre créneau, sans la passée,
 *    sans l'annulée et sans celle d'un autre point, et propose de prévenir ceux qu'elles attendent ;
 * 2. l'enregistrement envoie un seul e-mail par personne, qui nomme les distributions comptées et l'avant et le
 *    maintenant ;
 * 3. « non » enregistre le créneau et n'écrit à personne ;
 * 4. un nom ou une adresse corrigés ne préviennent personne, et le même créneau enregistré de nouveau non plus ;
 * 5. entre deux points d'une même distribution, seuls ceux qui se rendent à celui qui change sont prévenus,
 *    paniers et permanences, et la permanence sans point suit le premier ; les commandes de la boutique
 *    s'éprouvent dans `DistributionShopOrderTest` ;
 * 6. un créneau retiré se dit ;
 * 7. des distributions où personne n'est attendu se comptent sans question ;
 * 8. le point d'une structure qui n'est pas une AMAP garde son panneau et son enregistrement ;
 * 9. entre deux producteurs, chacun n'est prévenu que des distributions où il a un panier à livrer ;
 * 10. une saison entière se lit en autant de requêtes que deux distributions ;
 * 11. la distribution du jour ne se compte plus et ne prévient plus dès que le créneau d'avant a commencé, et
 *     compte jusqu'au soir quand le point n'en a pas ;
 * 12. d'une distribution à deux points, l'e-mail ne dit que celui qui change, par son nom.
 *
 * Décor : `SubscriptionFixtureTest`, un contrat de huit semaines livré à un point ouvert de 18:00 à 19:30.
 *
 * Lancement : dev/test package=amap file=PointSlotMoved
 */
class PointSlotMovedTest extends SubscriptionFixtureTest {

	private const string AGATHE = 'zztest.agathe@example.org';
	private const string BASILE = 'zztest.basile@example.org';
	private const string VERA = 'zztest.vera@example.org';
	private const string LEON = 'zztest.leon@example.org';
	private const string PRODUCER = 'le producteur';

	private \structure\Structure $sceneAmap;
	private Contract $sceneContract;
	private \product\Product $sceneProduct;

	public function testThePanelCountsTheDistributionsThatFollowThePoint(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$ePoint, $cDistribution] = $this->pointScene();
		$this->basket('Agathe', self::AGATHE, $ePoint, $cDistribution);
		$this->spread($cDistribution);

		$panel = $this->panel($ePoint);

		$this->assertTrue(str_contains($panel, '4 distributions à venir changent de créneau.'), 'le panneau ne compte pas les quatre distributions qui suivent ce point : '.$panel);
		$this->assertTrue(str_contains($panel, 'Prévenir l\'adhérent et le producteur par e-mail'), 'le panneau ne propose pas de prévenir Agathe et le producteur : '.$panel);

		$html = $this->panelHtml($ePoint);

		$this->assertTrue(str_contains($html, 'oninput="AmapDistribution.changeMoved(this)"'), 'la question ne suit pas la saisie du créneau');
		$this->assertEquals(1, preg_match('/class="[^"]*\bhide\b[^"]*" data-moved/', $html), 'la question paraît avant que le créneau ait changé');

	}

	public function testTheNewSlotWritesOnceToEachPerson(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$ePoint, $cDistribution] = $this->pointScene();
		$this->basket('Agathe', self::AGATHE, $ePoint, $cDistribution);
		$this->spread($cDistribution);

		$mails = $this->mails($ePoint, ['slotStart' => '17:00', 'slotEnd' => '18:30']);

		$this->assertEquals([self::AGATHE, self::PRODUCER], array_keys($mails), 'Agathe et le producteur ne sont pas les seuls prévenus, une fois chacun');

		foreach([self::AGATHE, self::PRODUCER] as $email) {

			$this->assertTrue(str_contains($mails[$email], 'change le créneau de 4 distributions'), $email.' ne lit pas quatre distributions : '.$mails[$email]);
			$this->assertTrue(str_contains($mails[$email], 'Avant : de 18:00 à 19:30') and str_contains($mails[$email], 'Maintenant : de 17:00 à 18:30'), $email.' ne lit pas l\'avant et le maintenant : '.$mails[$email]);

			foreach([1 => TRUE, 5 => TRUE, 6 => TRUE, 7 => TRUE, 0 => FALSE, 2 => FALSE, 3 => FALSE, 4 => FALSE] as $rank => $expected) {
				$day = DistributionUi::getDayInSentence($this->getDeliveryDate($this->nth($cDistribution, $rank)));
				$this->assertEquals($expected, str_contains($mails[$email], $day), $email.', distribution '.$rank.' du '.$day.($expected ? ' oubliée' : ' annoncée à tort'));
			}

		}

		$this->assertEquals(['Distribution::slotUpdatedCollectionNotified', 2], $this->save($ePoint, ['slotStart' => '17:00', 'slotEnd' => '18:30']), 'l\'enregistrement ne dit pas les deux e-mails partis');
		$this->assertEquals(['17:00:00', '18:30:00'], $this->slotOf($ePoint), 'le créneau n\'est pas enregistré');

	}

	public function testNoSavesTheSlotAndWritesToNobody(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$ePoint, $cDistribution] = $this->pointScene();
		$this->basket('Agathe', self::AGATHE, $ePoint, $cDistribution);

		$this->assertEquals(['Point::place.updated', NULL], $this->save($ePoint, ['slotStart' => '17:00', 'slotEnd' => '18:30', 'notify' => '0']), '« non » prévient quand même');
		$this->assertEquals(['17:00:00', '18:30:00'], $this->slotOf($ePoint), '« non » n\'enregistre pas le créneau');

	}

	public function testANameOrTheSameSlotWritesToNobody(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$ePoint, $cDistribution] = $this->pointScene();
		$this->basket('Agathe', self::AGATHE, $ePoint, $cDistribution);

		$this->assertEquals(['Point::place.updated', NULL], $this->save($ePoint, ['name' => 'zzTest Salle rebaptisée', 'address' => '4 place des Tilleuls']), 'un nom corrigé prévient les adhérents');
		$this->assertEquals('zzTest Salle rebaptisée', \shop\PointLib::getById($ePoint['id'])['name'], 'témoin : le nom n\'est pas enregistré');

		// Témoin : le même appel prévient dès que le créneau change
		$this->assertEquals(['Distribution::slotUpdatedCollectionNotified', 2], $this->save($ePoint, ['slotStart' => '18:15']), 'témoin : un quart d\'heure ne prévient personne');

	}

	public function testOnlyThePeopleOfThatPointAreTold(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$ePoint, $cDistribution] = $this->pointScene();

		$this->connect(self::USER);

		$ePointHall = $this->hall();
		$this->carry($cDistribution, $ePoint, $ePointHall);

		$this->basket('Agathe', self::AGATHE, $ePoint, $cDistribution);
		$this->basket('Basile', self::BASILE, $ePointHall, $cDistribution);

		// Les points d'une distribution se lisent par leur nom : la halle est le premier
		$this->volunteer($this->nth($cDistribution, 0), $ePoint, 'Vera', self::VERA);
		$this->volunteer($this->nth($cDistribution, 0), new \shop\Point(), 'Leon', self::LEON);

		$slot = ['slotStart' => '16:00', 'slotEnd' => '17:00'];

		$this->assertEquals([self::BASILE, self::LEON, self::PRODUCER], array_keys($this->mails($ePointHall, $slot)), 'le créneau de la halle ne prévient pas les seules personnes de la halle');
		$this->assertEquals([self::AGATHE, self::VERA, self::PRODUCER], array_keys($this->mails($ePoint, $slot)), 'le créneau de la salle ne prévient pas les seules personnes de la salle');

		$panel = $this->panel($ePointHall);

		$this->assertTrue(str_contains($panel, 'Prévenir les 2 adhérents et le producteur par e-mail'), 'le panneau de la halle compte aussi ceux de la salle : '.$panel);

	}

	public function testTheMailOfADistributionWithTwoPointsNamesTheOneThatChanges(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$ePoint, $cDistribution] = $this->pointScene();

		$this->connect(self::USER);

		$ePointHall = $this->hall();
		$this->carry($cDistribution, $ePoint, $ePointHall);

		$this->basket('Agathe', self::AGATHE, $ePoint, $cDistribution);
		$this->basket('Basile', self::BASILE, $ePointHall, $cDistribution);

		$new = ['slotStart' => '16:00', 'slotEnd' => '17:00'];

		foreach([
			'créneau de la halle' => [$ePointHall, $ePoint, self::BASILE, $new, 'de 16:00 à 17:00'],
			'créneau de la salle' => [$ePoint, $ePointHall, self::AGATHE, $new, 'de 16:00 à 17:00'],
			'créneau retiré' => [$ePointHall, $ePoint, self::BASILE, ['slotStart' => '', 'slotEnd' => ''], 'Aucun créneau']
		] as $case => [$ePointMoved, $ePointKept, $email, $changes, $after]) {

			$mails = $this->mails($ePointMoved, $changes);
			$name = preg_quote($ePointMoved['name'], '/');

			$this->assertEquals([$email, self::PRODUCER], array_keys($mails), $case.' : les prévenus ne sont pas ceux de ce point');

			foreach($mails as $to => $text) {
				$this->assertEquals(1, preg_match('/Avant : '.$name.'.{0,60}de 18:00 à 19:30.{0,10}Maintenant : '.$name.'.{0,60}'.$after.'/u', $text), $case.' : '.$to.' ne lit pas ce point avant et après : '.$text);
				$this->assertFalse(str_contains($text, $ePointKept['name']), $case.' : '.$to.' lit aussi le point qui ne change pas : '.$text);
			}

		}

	}

	public function testTheDistributionOfTheDayLeavesOnceItHasBegun(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$ePoint, $cDistribution] = $this->pointScene();
		$this->basket('Agathe', self::AGATHE, $ePoint, $cDistribution);

		$date = $this->getDeliveryDate($this->nth($cDistribution, 1));

		foreach([
			// Le nouveau créneau a commencé, celui d'avant non : Agathe n'est pas encore venue.
			['17:59:59', 7],
			['18:00:00', 6],
			['18:45:00', 6],
			['23:00:00', 6]
		] as [$time, $expected]) {
			$this->assertDistributionsOfTheDay($ePoint, $date, $time, $expected);
		}

		// Sans `build()` : le décor veut un point sans créneau.
		\shop\Point::model()->update($ePoint, ['slotStart' => NULL, 'slotEnd' => NULL]);

		$this->assertDistributionsOfTheDay($ePoint, $date, '23:00:00', 7);

	}

	/** Le panneau et l'e-mail du créneau avancé à 17:00 disent le même nombre de distributions à cette heure. */
	private function assertDistributionsOfTheDay(\shop\Point $ePoint, string $date, string $time, int $expected): void {

		$this->setClock($date.' '.$time);

		$panel = $this->panel($ePoint);
		$text = $this->mails($ePoint, ['slotStart' => '17:00', 'slotEnd' => '18:30'])[self::AGATHE];

		$this->assertTrue(str_contains($panel, $expected.' distributions à venir changent de créneau.'), 'à '.$time.', le panneau ne compte pas '.$expected.' distributions : '.$panel);
		$this->assertTrue(str_contains($text, 'change le créneau de '.$expected.' distributions'), 'à '.$time.', Agathe ne lit pas '.$expected.' distributions : '.$text);
		$this->assertEquals($expected === 7, str_contains($text, DistributionUi::getDayInSentence($date)), 'à '.$time.', la distribution du jour '.($expected === 7 ? 'manque à' : 'est dans').' l\'e-mail : '.$text);

	}

	public function testARemovedSlotIsSaid(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$ePoint, $cDistribution] = $this->pointScene();
		$this->basket('Agathe', self::AGATHE, $ePoint, $cDistribution);

		$mails = $this->mails($ePoint, ['slotStart' => '', 'slotEnd' => '']);

		$this->assertTrue(str_contains($mails[self::AGATHE], 'Avant : de 18:00 à 19:30') and str_contains($mails[self::AGATHE], 'Maintenant : Aucun créneau'), 'un créneau retiré ne se dit pas : '.$mails[self::AGATHE]);

	}

	public function testDistributionsWithoutAnyoneAreCountedWithoutQuestion(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$ePoint] = $this->pointScene();

		$panel = $this->panel($ePoint);

		$this->assertTrue(str_contains($panel, '8 distributions à venir changent de créneau.'), 'le panneau ne compte pas les distributions où personne n\'est attendu : '.$panel);
		$this->assertFalse(str_contains($panel, 'par e-mail'), 'le panneau propose de prévenir quand personne n\'est attendu : '.$panel);
		$this->assertEquals(['Point::place.updated', NULL], $this->save($ePoint, ['slotStart' => '17:00', 'slotEnd' => '18:30']), 'un changement qui n\'attend personne annonce des e-mails');

	}

	public function testAPointWithoutDistributionAsksNothing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->pointScene();
		$this->connect(self::USER);

		$html = $this->panelHtml($this->hall());

		$this->assertTrue(str_contains($html, 'name="slotStart"'), 'témoin : le point d\'une AMAP n\'a pas de créneau à saisir');
		$this->assertFalse(str_contains($html, 'data-moved'), 'un point sans distribution annonce des distributions qui changent');

	}

	public function testAnotherStructureKeepsItsPoint(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->pointScene();

		$this->connect($this->userProducer);

		$eStructure = $this->getStructure($this->structureFirst);
		$ePoint = $this->pointNamed($eStructure, 'zzTest Cour ');

		$data = $this->viewData('shop/point:update', ['id' => $ePoint['id']]);
		$html = $this->render($data);

		$this->assertTrue(str_contains($html, 'name="name"'), 'témoin : le panneau du point ne se rend pas');
		$this->assertFalse(str_contains($html, 'name="slotStart"') or str_contains($html, 'data-moved') or str_contains($html, 'AmapDistribution') or str_contains($html, 'name="notify"'), 'le point d\'une structure qui n\'est pas une AMAP parle de distributions');

		$input = ['id' => $ePoint['id'], 'name' => 'zzTest Cour rebaptisée', 'address' => 'Rue du Lavoir', 'place' => '69670 Vaugneray', 'slotStart' => '17:00', 'slotEnd' => '18:30', 'notify' => '1'];

		$queries = \Database::capture(function() use($input, &$action) {
			$action = $this->executePageAction('shop/point:doUpdate', $input);
		});

		$this->assertEquals(['Point::place.updated', NULL], $this->outcome($action), 'l\'enregistrement d\'une structure qui n\'est pas une AMAP a changé');
		$this->assertEquals([], preg_grep('/\bamapDistribution\b/', $queries), 'l\'enregistrement d\'une structure qui n\'est pas une AMAP lit des distributions');
		$this->assertEquals([NULL, NULL], $this->slotOf($ePoint), 'un créneau s\'écrit sur le point d\'une structure qui n\'est pas une AMAP');

	}

	public function testEachProducerIsToldOfTheirOwnBaskets(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$ePoint, $cDistribution] = $this->pointScene();
		$this->basket('Agathe', self::AGATHE, $ePoint, $cDistribution);

		$eProducer = $this->producer($this->sceneContract);
		$eProducerSecond = $this->basketSecond('Basile', self::BASILE, $ePoint, $cDistribution);

		$this->connect(self::USER);

		$ePointRead = \shop\PointLib::getById($ePoint['id']);
		$ePointRead['slotStart'] = '17:00:00';

		$cDistributionMoved = DistributionLib::preparePointSlot($ePointRead);

		$told = fn(int $rank): array => [
			$cDistributionMoved[$this->nth($cDistribution, $rank)['id']]['cCustomerNotified']->getColumn('firstName'),
			array_map(count(...), $cDistributionMoved[$this->nth($cDistribution, $rank)['id']]['subscriptionDistributionsProducer'])
		];

		$this->assertEquals([['Agathe', 'Basile'], [$eProducer['id'] => 1, $eProducerSecond['id'] => 1]], $told(0), 'une distribution que les deux producteurs livrent donne le panier de l\'un à l\'autre');
		$this->assertEquals([['Agathe'], [$eProducer['id'] => 1]], $told(7), 'une distribution que le second producteur ne livre pas le prévient, ou prévient son adhérent');

	}

	public function testAWholeSeasonReadsLikeTwoDistributions(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$ePoint, $cDistribution] = $this->pointScene();
		$this->basket('Agathe', self::AGATHE, $ePoint, $cDistribution);

		$this->connect(self::USER);

		$count = fn(array $distributions): int => $this->countQueries(fn() => DistributionLib::getNotifiedByDistributions($this->reread($distributions), canceled: FALSE));

		$queries = $count([$this->nth($cDistribution, 0), $this->nth($cDistribution, 1)]);

		$this->assertTrue($queries > 0, 'témoin : aucune requête comptée');
		$this->assertEquals($queries, $count(iterator_to_array($cDistribution)), 'les prévenus d\'une saison se lisent distribution par distribution');

	}

	/** Le contrat de huit semaines, livré à un point ouvert de 18:00 à 19:30. */
	private function pointScene(): array {

		self::lockDecor();

		$this->connect(self::USER);
		$this->solePoint($this->getStructure($this->amap));

		[$this->sceneAmap, $this->sceneContract, $this->sceneProduct, $ePoint, $cDistribution] = $this->scene();

		$this->giveSlot($ePoint);

		return [$ePoint, $cDistribution];

	}

	/**
	 * Une distribution de chaque sorte : la première est passée, la troisième a son propre créneau, la quatrième se
	 * tient à la halle, la cinquième est annulée. La deuxième est celle du jour, et compte encore.
	 */
	private function spread(\Collection $cDistribution): void {

		$this->connect(self::USER);

		$eDistributionOwn = DistributionLib::getById($this->nth($cDistribution, 2)['id']);
		$eDistributionOwn['slotStart'] = '10:00:00';
		$eDistributionOwn['slotEnd'] = '11:00:00';
		DistributionLib::update($eDistributionOwn, ['slotStart', 'slotEnd']);

		$this->carry(new \Collection([$this->nth($cDistribution, 3)]), $this->hall());

		$eDistributionCanceled = DistributionLib::getById($this->nth($cDistribution, 4)['id']);
		$this->cancelAll(new \Collection([$eDistributionCanceled['id'] => $eDistributionCanceled]));

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 1)).' 09:00:00');

	}

	private function hall(): \shop\Point {

		$ePoint = $this->pointNamed($this->sceneAmap, 'zzTest Halle ');
		$this->giveSlot($ePoint);

		return $ePoint;

	}

	private function giveSlot(\shop\Point $ePoint): void {

		// Sans `build()` : l'heure du décor n'est pas ce qui s'éprouve.
		\shop\Point::model()->update($ePoint, ['slotStart' => '18:00:00', 'slotEnd' => '19:30:00']);

	}

	private function basket(string $firstName, string $email, \shop\Point $ePoint, \Collection $cDistribution): void {

		$this->connect($this->userProducer);

		$this->engage($this->sceneAmap, $this->sceneContract, $this->customer($this->sceneAmap, $firstName, email: $email), $this->sceneProduct, $ePoint, $cDistribution);

	}

	/** Un panier chez un second producteur, qui ne livre que les quatre premières distributions. */
	private function basketSecond(string $firstName, string $email, \shop\Point $ePoint, \Collection $cDistribution): Producer {

		$this->connect(self::USER);

		$eStructureSecond = $this->getStructure($this->structureSecond);
		$eProducerSecond = $this->link($this->structureSecond);

		$distributions = array_map(fn(int $rank) => $this->nth($cDistribution, $rank), [0, 1, 2, 3]);

		$this->hold($eProducerSecond, $cDistribution, ...$distributions);

		$eContract = $this->contract($eProducerSecond, $this->getDeliveryDate($distributions[0]), $this->getDeliveryDate($distributions[3]));

		$eCatalog = $this->ownCatalog($this->shop($this->sceneAmap), $eStructureSecond);
		$eProduct = $this->product(4.5, $eStructureSecond);

		$this->offer($eCatalog, $eProduct, $eStructureSecond);
		$this->line($eContract, $eProduct, $eCatalog);
		$this->open($eContract);

		$this->connect($this->userProducer);

		$this->engage($this->sceneAmap, $eContract, $this->customer($this->sceneAmap, $firstName, email: $email), $eProduct, $ePoint, new \Collection($distributions));

		return $eProducerSecond;

	}

	private function volunteer(Distribution $eDistribution, \shop\Point $ePoint, string $firstName, string $email): void {

		$this->connect(self::USER);

		$eDuty = new Duty([
			'distribution' => $eDistribution,
			'point' => $ePoint,
			'name' => 'Accueil '.$firstName,
			'places' => 1
		]);

		DutyLib::create($eDuty);

		$eVolunteer = VolunteerLib::getNew(DutyLib::getById($eDuty['id']));
		$eVolunteer['customer'] = $this->customer($this->sceneAmap, $firstName, email: $email);

		VolunteerLib::create($eVolunteer);

	}

	private function input(\shop\Point $ePoint, array $changes): array {

		$ePointRead = \shop\PointLib::getById($ePoint['id']);

		return $changes + [
			'id' => $ePointRead['id'],
			'name' => $ePointRead['name'],
			'description' => '',
			'address' => $ePointRead['address'],
			'place' => $ePointRead['place'],
			'slotStart' => substr((string)$ePointRead['slotStart'], 0, 5),
			'slotEnd' => substr((string)$ePointRead['slotEnd'], 0, 5),
			'notify' => '1'
		];

	}

	/** Ce que l'enregistrement répond : son message et le nombre d'e-mails partis. */
	private function save(\shop\Point $ePoint, array $changes): array {

		$this->connect(self::USER);

		return $this->outcome($this->executePageAction('shop/point:doUpdate', $this->input($ePoint, $changes)));

	}

	private function outcome(?\Action $action): array {

		if(($action instanceof \ReloadAction) === FALSE) {
			throw new \Exception('enregistrement refusé : '.($action === NULL ? 'aucune action' : get_class($action)));
		}

		return [
			new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($action),
			new \ReflectionProperty(\ReloadAction::class, 'options')->getValue($action)['count'] ?? NULL
		];

	}

	/** Les textes que le nouveau créneau enverrait, par adresse, sans rien enregistrer. */
	private function mails(\shop\Point $ePoint, array $changes): array {

		$this->connect(self::USER);

		$ePointRead = \shop\PointLib::getById($ePoint['id']);
		$ePointRead['structure'] = \structure\StructureLib::getById($ePointRead['structure']);

		$fw = new \FailWatch();

		$ePointRead->build(['slotStart', 'slotEnd'], $this->input($ePoint, $changes), new \PropertyList('update'));

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('créneau refusé : '.json_encode($fw->get())));

		$texts = [];

		foreach(DistributionLib::getSlotCollectionMails($this->sceneAmap, DistributionLib::preparePointSlot($ePointRead)) as [$to, $eCustomer, [, $text]]) {

			$to = $eCustomer->empty() ? self::PRODUCER : $to;

			if(array_key_exists($to, $texts)) {
				$this->assertFail($to.' reçoit deux e-mails pour un seul changement');
			}

			$texts[$to] = $this->flatten($text);

		}

		// Les adhérents dans l'ordre de leur adresse, puis le producteur.
		uksort($texts, fn(string $a, string $b) => [$a === self::PRODUCER, $a] <=> [$b === self::PRODUCER, $b]);

		return $texts;

	}

	private function slotOf(\shop\Point $ePoint): array {

		$ePointRead = \shop\PointLib::getById($ePoint['id']);

		return [$ePointRead['slotStart'], $ePointRead['slotEnd']];

	}

	private function panel(\shop\Point $ePoint): string {
		return html_entity_decode($this->flatten($this->panelHtml($ePoint)), ENT_QUOTES);
	}

	private function panelHtml(\shop\Point $ePoint): string {

		$this->connect(self::USER);

		return $this->render($this->viewData('shop/point:update', ['id' => $ePoint['id']]));

	}

	private function render(\stdClass $data): string {

		$panel = $this->getView('shop/point', 'update');

		return new \ReflectionProperty(\View::class, 'callback')->getValue($panel)->call($panel, $data, new \PanelTemplate())->body;

	}

	private function reread(array $distributions): \Collection {
		return DistributionLib::getByIds(array_values(array_map(fn(Distribution $eDistribution) => $eDistribution['id'], $distributions)));
	}

}
