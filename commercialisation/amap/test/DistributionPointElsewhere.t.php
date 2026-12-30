<?php
namespace amap;

/**
 * Le calendrier des distributions dit où se tient une date quand ce n'est pas le point de retrait par
 * défaut : la page pose le point sur la date (`ePointElsewhere`), que le calendrier marque et que la
 * ligne nomme, et la légende compte les dates de chaque point. Une AMAP à un seul point ne marque rien.
 *
 * Chaque cas monte une AMAP dont le point par défaut est la salle du décor (`point()`), créée la
 * première, et une halle créée ensuite. La forme de la marque, de la légende et du badge se juge dans
 * Chrome, pas ici.
 *
 * La page publique d'adhésion lit les mêmes dates : elle n'annonce le jour de distribution avec un point
 * que si l'une de ses dates à venir tombe ce jour-là, ou s'il n'en a pas encore. Sans le jour, le point
 * passe devant son créneau.
 */
class DistributionPointElsewhereTest extends DistributionFixtureTest {

	/** Le cas qui rougit si la page ne marque plus les dates tenues à un autre point que celui par défaut. */
	public function testTheDatesHeldElsewhereCarryTheirPoint(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructure, $ePoint, $ePointHall, $cDistribution] = $this->scene(4);

		$cDistributionHall = new \Collection([$cDistribution->first(), $cDistribution->last()]);
		$this->carry($cDistributionHall, $ePointHall);

		$data = $this->pageData($eStructure);
		$hall = $cDistributionHall->getIds();

		foreach($data->cDistributionShown as $eDistribution) {

			if(in_array($eDistribution['id'], $hall, TRUE)) {
				$this->assertTrue($eDistribution['ePointElsewhere']->is($ePointHall), 'la date du '.$eDistribution['shopDate']['deliveryDate'].', tenue à la halle, ne la porte pas');
			} else {
				$this->assertTrue($eDistribution['ePointElsewhere']->empty(), 'la date du '.$eDistribution['shopDate']['deliveryDate'].', tenue au point par défaut, est marquée');
			}

		}

		$this->assertEquals([
			[$ePoint['id'], $data->cDistributionShown->count() - 2, FALSE],
			[$ePointHall['id'], 2, TRUE]
		], $this->legend($data->pointLegend), 'la légende ne compte pas les dates de chaque point, le point par défaut en tête');

	}

	/** Une date qui porte encore le point par défaut parmi d'autres, état d'avant le 2026-11-21, s'y tient. */
	public function testADateCarryingTheDefaultPointAmongOthersIsNotElsewhere(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructure, $ePoint, $ePointHall, $cDistribution] = $this->scene(3);

		$this->carry($cDistribution, $ePointHall, $ePoint);

		$data = $this->pageData($eStructure);

		foreach($data->cDistributionShown as $eDistribution) {
			$this->assertTrue($eDistribution['ePointElsewhere']->empty(), 'la date du '.$eDistribution['shopDate']['deliveryDate'].', qui porte le point par défaut, est marquée');
		}

		$this->assertEquals([], $data->pointLegend, 'une légende paraît sans aucune date marquée');

	}

	/** Le point par défaut changé, ce sont les dates restées à l'ancien qui se marquent. */
	public function testTheMarkFollowsTheChosenDefaultPoint(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructure, $ePoint, $ePointHall, $cDistribution] = $this->scene(3);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/configuration:doUpdatePointDefault', ['amap' => $eStructure['id'], 'pointDefault' => $ePointHall['id']]), 'le choix de la halle comme point par défaut est refusé');

		$data = $this->pageData($eStructure);

		foreach($data->cDistributionShown as $eDistribution) {
			$this->assertTrue($eDistribution['ePointElsewhere']->is($ePoint), 'la date du '.$eDistribution['shopDate']['deliveryDate'].', restée à la salle, ne la porte pas');
		}

		$this->assertEquals([[$ePoint['id'], $data->cDistributionShown->count(), TRUE]], $this->legend($data->pointLegend), 'la légende nomme un point sans date, ou ne compte pas les dates de la salle');

	}

	/** Une AMAP à un seul point ne marque aucune date et n'a pas de légende. */
	public function testAnAmapWithOnePointMarksNothing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure);
		$this->shop($eStructure);
		$this->solePoint($eStructure);

		$cDistribution = $this->season($eStructure, 3);

		if($this->assertDecorPresent($cDistribution->notEmpty(), 'une saison posée sur l\'AMAP du décor') === FALSE) {
			return;
		}

		$data = $this->pageData($eStructure);

		foreach($data->cDistributionShown as $eDistribution) {
			$this->assertTrue($eDistribution['ePointElsewhere']->empty(), 'la date du '.$eDistribution['shopDate']['deliveryDate'].' est marquée sur une AMAP à un point');
		}

		$this->assertEquals([], $data->pointLegend, 'une AMAP à un point a une légende');

	}

	public function testThePublicFormAnnouncesTheDayOfEachPoint(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructure, $ePoint, $ePointHall, $cDistribution] = $this->scene(4);
		$this->openForm($eStructure);

		$this->assertEquals([$ePoint['id'] => TRUE, $ePointHall['id'] => TRUE], $this->announcedDays($eStructure), 'la salle tenue le jeudi, ou la halle sans aucune date, n\'annonce pas le jeudi');

		$eDistributionFirst = $cDistribution->slice(2, 1)->first();
		$eDistributionSecond = $cDistribution->last();
		$thursday = $eDistributionFirst['shopDate']['deliveryDate'];

		$this->carry(new \Collection([$eDistributionFirst, $eDistributionSecond]), $ePointHall);
		$this->redate($eDistributionFirst, $this->dayAfter($thursday));
		$this->redate($eDistributionSecond, $this->dayAfter($eDistributionSecond['shopDate']['deliveryDate']));

		$this->assertEquals([$ePoint['id'] => TRUE, $ePointHall['id'] => FALSE], $this->announcedDays($eStructure), 'la halle, dont toutes les dates tombent un vendredi, annonce le jeudi');

		\shop\Point::model()
			->whereId('IN', [$ePoint['id'], $ePointHall['id']])
			->update(['slotStart' => '17:00:00', 'slotEnd' => '18:30:00']);

		$slot = DistributionUi::getSlotLine('17:00:00', '18:30:00');
		$header = $this->publicHeader($eStructure)[0];

		$this->assertTrue(str_contains($header, ' '.$slot.', '.encode($ePoint['name'])), 'le créneau de la salle ne suit pas son jour');
		$this->assertTrue(str_contains($header, encode($ePointHall['name']).', '.$slot), 'la ligne de la halle, sans jour, commence par son créneau');

		$this->redate($eDistributionFirst, $thursday);

		$this->assertEquals([$ePoint['id'] => TRUE, $ePointHall['id'] => TRUE], $this->announcedDays($eStructure), 'la halle, dont une date tombe le jeudi, ne l\'annonce pas');

		$this->cancelAll(new \Collection([$eDistributionFirst['id'] => $eDistributionFirst]));

		$this->assertEquals([$ePoint['id'] => TRUE, $ePointHall['id'] => FALSE], $this->announcedDays($eStructure), 'une distribution annulée fait annoncer le jeudi à la halle');

		$this->unconfigure($eStructure);

		$this->assertEquals([$ePoint['id'] => FALSE, $ePointHall['id'] => FALSE], $this->announcedDays($eStructure), 'une AMAP sans jour réglé en annonce un');

	}

	/** Le formulaire public ouvert, comme le bureau l'allume dans Fonctionnalités. */
	private function openForm(\structure\Structure $eStructure): void {

		$this->inStructure($eStructure, function() use($eStructure) {

			$eConfiguration = ConfigurationLib::readByStructure($eStructure);
			$eConfiguration['features'] = ['form'];

			ConfigurationLib::update($eConfiguration, ['features']);

		});

	}

	private function dayAfter(string $date): string {
		return new \DateTimeImmutable($date)->modify('+1 day')->format('Y-m-d');
	}

	/**
	 * L'en-tête de la page publique d'adhésion, et les points qu'il nomme.
	 *
	 * @return array{0: string, 1: \Collection}
	 */
	private function publicHeader(\structure\Structure $eStructure): array {

		$this->forgetSeed();

		$action = $this->executePageAction('amap/'.$eStructure['id'].'/adherer', [], 'GET');
		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		return [new MembershipRequestUi()->getPublicHeader($data->eStructure, $data->eConfiguration, $data->cPoint, $data->producers), $data->cPoint];

	}

	/** Si l'en-tête dit « Le jeudi » avec chaque point, lu devant son nom. */
	private function announcedDays(\structure\Structure $eStructure): array {

		[$header, $cPoint] = $this->publicHeader($eStructure);
		$days = [];

		foreach($cPoint as $ePoint) {
			$this->assertEquals(1, preg_match('/([^·>]*)'.preg_quote(encode($ePoint['name']), '/').'/', $header, $match), 'l\'en-tête ne nomme pas une fois le point '.$ePoint['name']);
			$days[$ePoint['id']] = str_contains($match[1], 'Le jeudi');
		}

		ksort($days);

		return $days;

	}

	/**
	 * L'AMAP du décor à deux points, la salle par défaut, et une saison qui ne porte que la salle.
	 *
	 * @return array{0: \structure\Structure, 1: \shop\Point, 2: \shop\Point, 3: \Collection}
	 */
	private function scene(int $weeks): array {

		$this->connect(self::USER);

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure);
		$this->shop($eStructure);

		$ePoint = $this->solePoint($eStructure);
		$ePointHall = $this->place($eStructure, 'zzTest Halle '.uniqid());

		$cDistribution = $this->season($eStructure, $weeks);

		$this->assertEquals($weeks, $cDistribution->count(), 'la saison ne pose pas ses dates');

		return [$eStructure, $ePoint, $ePointHall, $cDistribution];

	}

	/** Un point de retrait de plus, nommé à part à chaque lancement : la transaction défait la ligne, pas l'unique sur le nom. */
	private function place(\structure\Structure $eStructure, string $name): \shop\Point {

		$ePoint = new \shop\Point([
			'structure' => $eStructure,
			'type' => \shop\Point::PLACE,
			'mode' => NULL,
			'slotStart' => NULL,
			'slotEnd' => NULL
		]);

		$fw = new \FailWatch();

		$ePoint->build(\shop\PointLib::getPropertiesCreate()($ePoint), [
			'name' => $name,
			'address' => 'Place du Marché',
			'place' => '69670 Vaugneray'
		]);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('point refusé : '.json_encode($fw->get())));

		\shop\PointLib::create($ePoint);

		return $ePoint;

	}

	/** Ce que la page des distributions prépare pour l'écran. */
	private function pageData(\structure\Structure $eStructure): \stdClass {

		$action = $this->executePageAction('ferme/'.$eStructure['id'].'/distributions', [], 'GET');

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

	}

	/** La légende réduite à ce qu'elle dit : le point, son nombre de dates, et s'il est ailleurs. */
	private function legend(array $pointLegend): array {
		return array_map(fn(array $entry) => [$entry['point']['id'], $entry['dates'], $entry['elsewhere']], $pointLegend);
	}

}
?>
