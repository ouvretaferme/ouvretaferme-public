<?php
namespace amap;

/**
 * Une AMAP qui distribue plusieurs jours par semaine (`Configuration::days`), ici le mardi et le vendredi.
 *
 * Ce qui s'y prouve :
 * 1. une date se rattache au jour réglé le plus proche de sa semaine, au premier des deux à égale distance ;
 * 2. un rythme se compte pour chaque jour : « chaque mois » prend le premier mardi et le premier vendredi, et une
 *    AMAP d'un seul jour garde les dates d'avant, une date déplacée comprise ;
 * 3. des mardis et des vendredis de suite se lisent « chaque semaine », et une semaine sur deux de même ;
 * 4. « Poser les dates » propose et crée les deux jours, chacun avec la fermeture de l'AMAP, et seul un jour non
 *    réglé est décalé ;
 * 5. décocher un jour ne touche aucune date posée, et tout décocher se refuse ;
 * 6. un producteur du mardi voit les vendredis ajoutés décochés, un producteur des deux jours les voit cochés ;
 * 7. un contrat du vendredi reçoit un vendredi ajouté et écarte un mardi, un contrat dont une date est écartée au
 *    milieu d'un jour n'en reçoit aucune, et une souscription signée n'a pas de panier à la date ajoutée ; un contrat du
 *    mardi sans date écartée, brouillon ou publié, garde ses mardis quand son producteur prend les vendredis, et un
 *    mardi reporté au vendredi le sert toujours ;
 * 8. les écrans nomment les deux jours, dans l'ordre des distributions ;
 * 9. les délais d'un contrat nomment les jours qu'il livre, ceux de son producteur tant qu'il n'a pas de date ;
 * 10. « Cocher les vendredis » se propose dès deux jours, et « Modifier les dates » ne le propose que pour un jour qui
 *    a une date à poser ;
 * 11. « Poser les dates » part d'aujourd'hui jusqu'à la dernière date posée quand un jour réglé n'en a aucune à venir,
 *    et de la suite de la dernière date sinon.
 *
 * Décor : `SubscriptionFixtureTest`, dont l'AMAP passe du jeudi au mardi et au vendredi.
 *
 * Lancement : dev/test package=amap file=SeveralDays
 */
class SeveralDaysTest extends SubscriptionFixtureTest {

	const DAYS = [2, 5];

	public function init(): void {

		parent::init();

		\mail\MailSetting::$devSendOnly = [];

	}

	public function testADateBelongsToTheNearestDay(): void {

		// Du lundi 5 au dimanche 11 avril 2027.
		$weekdays = array_map(fn(int $day): ?int => Configuration::getWeekdayOf('2027-04-'.sprintf('%02d', $day), self::DAYS), range(5, 11));

		$this->assertEquals([2, 2, 2, 5, 5, 5, 5], $weekdays, 'une date ne se rattache pas au jour réglé le plus proche');
		$this->assertEquals(2, Configuration::getWeekdayOf('2027-04-07', [2, 4]), 'un mercredi entre un mardi et un jeudi ne se rattache pas au mardi');
		$this->assertEquals(2, Configuration::getWeekdayOf('2027-04-11', [2]), 'une AMAP d\'un seul jour a deux suites de dates');
		$this->assertEquals(NULL, Configuration::getWeekdayOf('2027-04-07', []), 'une AMAP sans jour en rattache un');

	}

	public function testTheRhythmIsCountedForEachDay(): void {

		$dates = $this->daysBetween('2027-04-01', '2027-06-30', self::DAYS);
		$rhythm = fn(string $frequency): array => DistributionHolderLib::getRhythmDates($frequency, '2027-04-01', '2027-06-30', $dates, self::DAYS);

		$this->assertEquals([26, $dates], [count($dates), $rhythm(Producer::W1)], 'chaque semaine ne prend pas les deux jours');
		$this->assertEquals(['2027-04-02', '2027-04-06', '2027-05-04', '2027-05-07', '2027-06-01', '2027-06-04'], $rhythm(Producer::M1), 'chaque mois ne prend pas le premier mardi et le premier vendredi');
		$this->assertEquals(['2027-04-02', '2027-04-13', '2027-04-16', '2027-04-27', '2027-04-30'], array_slice($rhythm(Producer::W2), 0, 5), 'une semaine sur deux ne garde pas les deux jours de la même semaine');

		// Le mardi 13 avril déplacé au mercredi 14, à un seul jour : les dates du rythme sont celles d'avant.
		$tuesdays = str_replace('2027-04-13', '2027-04-14', $this->daysBetween('2027-04-01', '2027-06-30', [2]));

		$this->assertEquals(['2027-04-06', '2027-05-04', '2027-06-01'], DistributionHolderLib::getRhythmDates(Producer::M1, '2027-04-01', '2027-06-30', $tuesdays, [2]), 'une date déplacée ouvre une seconde suite dans une AMAP d\'un seul jour');

		$this->assertEquals([Producer::W1, Producer::W2, Producer::M1], array_map(fn(string $frequency): ?string => ContractLib::getFrequency($rhythm($frequency), self::DAYS), [Producer::W1, Producer::W2, Producer::M1]), 'des dates de deux jours ne se lisent pas sous leur rythme');
		$this->assertEquals(Producer::W1, ContractLib::getFrequency($tuesdays, [2]), 'une date déplacée défait le rythme d\'une AMAP d\'un seul jour');
		$this->assertEquals(NULL, ContractLib::getFrequency(['2027-04-06', '2027-04-09'], self::DAYS), 'un mardi et un vendredi font un rythme');

	}

	public function testTheDatesOfBothDaysAreCreated(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->prepareAmap();

		$action = $this->executePageAction('amap/distribution:createCollection', ['amap' => $eStructure['id']], 'GET');
		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		$this->assertEquals([self::DAYS, []], [$data->weekdays, array_diff($this->weekdaysOf($data->calendar['datesChecked']), self::DAYS)], 'le panneau ne propose pas les deux jours');
		$this->assertEquals(self::DAYS, $this->weekdaysOf($data->calendar['datesChecked']), 'le panneau ne coche pas les deux jours');

		$body = new DistributionUi()->createCollection($data->eStructure, $data->calendar, $data->weekdays, $data->ePointDefault, $data->eConfiguration, $data->producers)->body;

		$this->assertTrue(str_contains($body, '<b>Le mardi et le vendredi</b>'), 'le panneau ne nomme pas les deux jours');
		$body = $this->flatten($body);

		$this->assertTrue(str_contains($body, '1 jour avant, le lundi et le jeudi à 12:00'), 'le panneau ne nomme pas les deux fermetures : '.substr($body, -600));

		[$periodStart, $periodEnd] = $this->period(13);
		$dates = $this->daysBetween($periodStart, $periodEnd, self::DAYS);
		$cDistribution = $this->pose($eStructure, $periodStart, $periodEnd, $dates);

		$this->assertEquals([26, $dates], [count($dates), $this->datesOf($cDistribution)], 'les distributions ne sont pas celles des deux jours');

		foreach($cDistribution as $eDistribution) {

			$deliveryDate = $this->getDeliveryDate($eDistribution);

			if(substr($eDistribution['shopDate']['orderEndAt'], 0, 16) !== new \DateTimeImmutable($deliveryDate)->modify('-1 day')->format('Y-m-d').' 12:00') {
				$this->assertFail('le '.$deliveryDate.' ne ferme pas la veille à 12:00 : '.$eDistribution['shopDate']['orderEndAt']);
			}

		}

		$eDistributionMoved = $this->nth($cDistribution, 2);
		$date = $this->shiftToWednesday($this->getDeliveryDate($eDistributionMoved));
		$this->redate($eDistributionMoved, $date);

		$cDistribution = $this->inStructure($eStructure, fn() => DistributionLib::getByAmap($eStructure));
		DistributionLib::applyShifted($cDistribution, self::DAYS);

		$this->assertEquals([$date], $this->datesOf($cDistribution->find(fn(Distribution $eDistribution) => $eDistribution['isShifted'])), 'un jour réglé est dit décalé, ou un autre ne l\'est pas');

	}

	public function testUncheckingADayKeepsItsDates(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->prepareAmap();
		[$periodStart, $periodEnd] = $this->period(4);
		$dates = $this->daysBetween($periodStart, $periodEnd, self::DAYS);
		$this->pose($eStructure, $periodStart, $periodEnd, $dates);

		$this->assertEquals([\FailAction::class, 'Configuration::days.required'], $this->executePage('amap/configuration:doUpdate', ['amap' => $eStructure['id']]), 'une AMAP perd tous ses jours');
		$this->assertEquals(self::DAYS, ConfigurationLib::getWeekdaysByStructure($eStructure), 'un envoi sans jour, refusé, change les jours réglés');
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/configuration:doUpdate', ['amap' => $eStructure['id'], 'days' => [Configuration::TUESDAY]]), 'un jour ne se décoche pas');

		$this->assertEquals([2], ConfigurationLib::getWeekdaysByStructure($eStructure), 'le jour décoché reste réglé');
		$this->assertEquals($dates, $this->datesOf($this->inStructure($eStructure, fn() => DistributionLib::getByAmap($eStructure))), 'décocher un jour change les dates posées');

	}

	public function testAddedDatesFollowTheDaysOfTheProducer(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->prepareAmap();
		[$periodStart, $periodEnd] = $this->period(8);
		$dates = $this->daysBetween($periodStart, $periodEnd, self::DAYS);

		$cDistribution = $this->pose($eStructure, $periodStart, $periodEnd, $dates);
		$from = $dates[8];
		$added = array_values(array_filter($dates, fn(string $date): bool => $date >= $from));

		$cDistributionBefore = $cDistribution->find(fn(Distribution $eDistribution) => $this->getDeliveryDate($eDistribution) < $from);
		$cDistributionTuesday = $cDistributionBefore->find(fn(Distribution $eDistribution) => $this->weekdaysOf([$this->getDeliveryDate($eDistribution)]) === [2]);

		$eProducer = $this->link($this->structureFirst);

		foreach([
			'un producteur du mardi' => [$cDistributionTuesday, array_values(array_filter($added, fn(string $date): bool => $this->weekdaysOf([$date]) === [2]))],
			'un producteur des deux jours' => [$cDistributionBefore, $added]
		] as $case => [$cDistributionHeld, $expected]) {

			$this->hold($eProducer, $cDistribution, ...array_map(fn(int $position) => $this->nth($cDistributionHeld, $position), range(0, $cDistributionHeld->count() - 1)));

			$eProducer['datesFrequency'] = Producer::W1;
			$eProducer['datesStartAt'] = $periodStart;
			$eProducer['datesEndAt'] = $dates[7];

			$calendar = DistributionHolderLib::getHolderCalendarByProducer($eProducer, $cDistribution, $from);

			$this->assertEquals($expected, array_values(array_filter($this->checkedOf($calendar, $cDistribution), fn(string $date): bool => $date >= $from)), $case.' ne voit pas ses jours cochés parmi les dates ajoutées');

		}

	}

	public function testAContractOfOneDayReceivesTheAddedDatesOfThatDay(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->prepareAmap();
		$this->writeCharter($eStructure);

		$ePoint = $this->point($eStructure);
		[$periodStart, $periodEnd] = $this->period(5);
		$cDistribution = $this->pose($eStructure, $periodStart, $periodEnd, $this->daysBetween($periodStart, $periodEnd, self::DAYS));

		$eProducer = $this->link($this->structureFirst);
		$distributions = array_map(fn(int $position) => $this->nth($cDistribution, $position), range(0, 9));

		// Les deux dernières dates, un mardi et un vendredi, se tiennent plus tard.
		$this->hold($eProducer, $cDistribution, ...array_slice($distributions, 0, 8));

		$eProduct = $this->product();
		$eCatalog = $this->ownCatalog($this->shop($eStructure));
		$this->offer($eCatalog, $eProduct);

		$held = array_slice($distributions, 0, 8);
		$tuesdays = array_values(array_filter($held, fn(Distribution $eDistribution): bool => $this->weekdaysOf([$this->getDeliveryDate($eDistribution)]) === [2]));

		$contracts = [];

		foreach(['friday' => $tuesdays, 'mixed' => [$tuesdays[1]], 'all' => []] as $name => $excluded) {

			$eContract = $this->contract($eProducer, $this->getDeliveryDate($distributions[0]), $this->getDeliveryDate($distributions[9]));
			$this->line($eContract, $eProduct, $eCatalog);

			foreach($excluded as $eDistribution) {
				ContractExclusionLib::create(new ContractExclusion(['contract' => $eContract, 'distribution' => $eDistribution]));
			}

			$contracts[$name] = ContractLib::getById($eContract['id'], Contract::getSelection());

		}

		$this->open($contracts['friday']);
		$this->connect($this->userProducer);

		$cDistributionKept = $cDistribution->find(fn(Distribution $eDistribution) => in_array($eDistribution['id'], array_map(fn(Distribution $eDistributionHeld): int => $eDistributionHeld['id'], array_udiff($held, $tuesdays, fn(Distribution $eDistribution1, Distribution $eDistribution2): int => $eDistribution1['id'] <=> $eDistribution2['id'])), TRUE));

		$eSubscription = $this->engage($eStructure, $contracts['friday'], $this->customer($eStructure, 'Agathe'), $eProduct, $ePoint, $cDistributionKept);

		$this->hold($eProducer, $cDistribution, ...$distributions);

		$datesAdded = fn(Contract $eContract): array => $this->datesOf(ContractLib::getDistributionsByContract($eContract)->find(fn(Distribution $eDistribution) => in_array($eDistribution['id'], [$distributions[8]['id'], $distributions[9]['id']], TRUE)));

		$late = array_map(fn(Distribution $eDistribution): string => $this->getDeliveryDate($eDistribution), array_slice($distributions, 8));
		$friday = array_values(array_filter($late, fn(string $date): bool => $this->weekdaysOf([$date]) === [5]));

		$this->assertEquals([1, $friday], [count($friday), $datesAdded($contracts['friday'])], 'le contrat du vendredi ne reçoit pas le vendredi ajouté, et lui seul');
		$this->assertEquals([], $datesAdded($contracts['mixed']), 'un contrat à la sélection faite date par date reçoit une date ajoutée');
		$this->assertEquals($late, $datesAdded($contracts['all']), 'un contrat sans date écartée ne reçoit pas les dates ajoutées');

		$this->assertEquals(
			0,
			SubscriptionDistribution::model()->whereSubscription($eSubscription)->whereDistribution('IN', new \Collection([$distributions[8], $distributions[9]]))->count(),
			'une souscription signée reçoit un panier à une date ajoutée sans le geste de l\'adhérent'
		);

	}

	public function testAContractWithoutSelectionKeepsItsOwnDays(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->prepareAmap();
		$this->writeCharter($eStructure);

		$ePoint = $this->point($eStructure);
		[$periodStart, $periodEnd] = $this->period(5);
		$cDistribution = $this->pose($eStructure, $periodStart, $periodEnd, $this->daysBetween($periodStart, $periodEnd, self::DAYS));

		$ofDay = fn(int $weekday): array => array_values(array_filter(
			array_map(fn(int $position) => $this->nth($cDistribution, $position), range(0, $cDistribution->count() - 1)),
			fn(Distribution $eDistribution): bool => $this->weekdaysOf([$this->getDeliveryDate($eDistribution)]) === [$weekday]
		));

		$tuesdays = $ofDay(2);
		$fridays = $ofDay(5);
		$dates = fn(array $distributions): array => array_map(fn(Distribution $eDistribution): string => $this->getDeliveryDate($eDistribution), $distributions);

		$eProducer = $this->link($this->structureFirst);

		// Le dernier mardi se tient plus tard, avec les vendredis.
		$tuesdaysHeld = array_slice($tuesdays, 0, -1);
		$this->hold($eProducer, $cDistribution, ...$tuesdaysHeld);

		$eProduct = $this->product();
		$eCatalog = $this->ownCatalog($this->shop($eStructure));
		$this->offer($eCatalog, $eProduct);

		$contracts = [];

		foreach(['published', 'draft'] as $name) {
			$contracts[$name] = $this->contract($eProducer, $periodStart, $periodEnd);
			$this->line($contracts[$name], $eProduct, $eCatalog);
		}

		$this->open($contracts['published']);
		$this->connect($this->userProducer);

		$eSubscription = $this->engage($eStructure, $contracts['published'], $this->customer($eStructure, 'Agathe'), $eProduct, $ePoint, $cDistribution->find(fn(Distribution $eDistribution) => in_array($this->getDeliveryDate($eDistribution), $dates($tuesdaysHeld), TRUE)));

		$read = fn(Contract $eContract): array => $this->datesOf(ContractLib::getDistributionsByContract(ContractLib::getById($eContract['id'], Contract::getSelection())));

		// Le deuxième mardi se reporte au vendredi suivant, que le producteur ne tenait pas.
		$eDistributionFriday = array_find($fridays, fn(Distribution $eDistribution): bool => $this->getDeliveryDate($eDistribution) > $this->getDeliveryDate($tuesdays[1]));

		DistributionHolderLib::postponeDelivery($this->holderPostponed($eProducer, $tuesdays[1]), ['postponedTo' => $eDistributionFriday['id']], 'producer');

		$postponed = $dates([...$tuesdaysHeld, $eDistributionFriday]);
		sort($postponed);

		$this->assertEquals([$postponed, $postponed], [$read($contracts['published']), $read($contracts['draft'])], 'un mardi reporté au vendredi ne sert plus le contrat du mardi');
		$this->assertEquals($eDistributionFriday['id'], SubscriptionDistribution::model()->select('postponedTo')->whereSubscription($eSubscription)->whereDistribution($tuesdays[1])->get()['postponedTo']['id'] ?? NULL, 'le panier du mardi reporté n\'arrive pas au vendredi');

		$this->hold($eProducer, $cDistribution, ...$tuesdays, ...$fridays);

		$expected = $dates([...$tuesdays, $eDistributionFriday]);
		sort($expected);

		$this->assertEquals([$expected, $expected], [$read($contracts['published']), $read($contracts['draft'])], 'un contrat du mardi reçoit les vendredis de son producteur, ou perd un mardi ajouté');

		$eContractBoth = $this->contract($eProducer, $periodStart, $periodEnd);

		$this->assertEquals($this->datesOf($cDistribution), $read($eContractBoth), 'un contrat des deux jours n\'a pas toutes les dates');

	}

	public function testTheScreensNameBothDays(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->prepareAmap();
		$eConfiguration = ConfigurationLib::readByStructure($eStructure);

		ConfigurationLib::fillOrdersByDate($eConfiguration);

		foreach(['orderStart', 'orderEnd'] as $bound) {
			$eConfiguration[$bound.'Weekdays'] = $eConfiguration->getOrderWeekdays($bound);
		}

		$card = $this->flatten(ConfigurationUi::getCalendarCard($eConfiguration));

		$this->assertTrue(str_contains($card, 'Les jours de distribution') and str_contains($card, 'Le mardi et le vendredi'), 'la carte du calendrier ne nomme pas les deux jours : '.$card);

		$panel = new ConfigurationUi()->update($eConfiguration)->body;

		$this->assertEquals([7, 2], [preg_match_all('/<input[^>]*name="days\\[\\]"/', $panel), preg_match_all('/<input[^>]*name="days\\[\\]"[^>]*checked|<input[^>]*checked[^>]*name="days\\[\\]"/', $panel)], 'le panneau ne montre pas sept jours dont deux cochés');

		$window = strip_tags(new ConfigurationUi()->updateWindow($eConfiguration)->body);

		$this->assertTrue(str_contains($window, 'jours avant la distribution, à') and str_contains($window, 'Soit le lundi et le jeudi, pour une distribution le mardi et le vendredi.'), 'la prise des commandes ne nomme pas les deux fermetures : '.$window);

		$this->assertEquals('le lundi, le mercredi et le samedi', ConfigurationUi::getDays([1, 3, 6]), 'trois jours ne se lisent pas dans une phrase');

		$ePoint = $this->point($eStructure);
		$cPoint = new \Collection([$ePoint['id'] => $ePoint]);

		DistributionLib::fillWeekdaysHeld($eStructure, $eConfiguration, $cPoint);
		$this->assertEquals(self::DAYS, $ePoint['weekdaysHeld'], 'un point sans date n\'annonce pas les deux jours');

		[$periodStart, $periodEnd] = $this->period(4);
		$this->pose($eStructure, $periodStart, $periodEnd, $this->daysBetween($periodStart, $periodEnd, [5]));

		DistributionLib::fillWeekdaysHeld($eStructure, $eConfiguration, $cPoint);
		$this->assertEquals([5], $ePoint['weekdaysHeld'], 'un point qui n\'accueille que les vendredis annonce le mardi');

	}

	public function testAContractNamesItsOwnDays(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->prepareAmap();
		[$periodStart, $periodEnd] = $this->period(4);
		$cDistribution = $this->pose($eStructure, $periodStart, $periodEnd, $this->daysBetween($periodStart, $periodEnd, self::DAYS));

		$eProducer = $this->link($this->structureFirst);

		$tuesdays = [];

		foreach($cDistribution as $eDistribution) {

			if($this->weekdaysOf([$this->getDeliveryDate($eDistribution)]) === [2]) {
				$tuesdays[] = $eDistribution;
			}

		}

		$this->hold($eProducer, $cDistribution, ...$tuesdays);

		$after = fn(string $modify): string => new \DateTimeImmutable($periodEnd)->modify($modify)->format('Y-m-d');

		$eContractHeld = $this->contract($eProducer, $periodStart, $periodEnd);
		$eContractUndated = $this->contract($eProducer, $after('+1 month'), $after('+2 months'));

		$read = function(Contract $eContract): Contract {

			$eContractRead = ContractLib::getById($eContract['id'], Contract::getSelection());
			$eContractRead['saleDelay'] = 1;

			ContractLib::prepareSettings($eContractRead);

			return $eContractRead;

		};

		foreach(['un contrat du mardi' => $eContractHeld, 'un contrat sans date chez un producteur du mardi' => $eContractUndated] as $case => $eContract) {

			$eContractRead = $read($eContract);

			$this->assertEquals([2], $eContractRead['weekdays'], $case.' ne garde pas son seul jour');

			$info = strip_tags(ContractUi::getSaleDaysInfo($eContractRead));

			$this->assertTrue(str_contains($info, 'Soit le lundi, pour une distribution le mardi.'), $case.' nomme les jours de l\'AMAP : '.$info);

		}

		$this->hold($eProducer, $cDistribution, ...array_map(fn(int $position) => $this->nth($cDistribution, $position), range(0, $cDistribution->count() - 1)));

		$info = strip_tags(ContractUi::getSaleDaysInfo($read($this->contract($eProducer, $periodStart, $periodEnd))));

		$this->assertTrue(str_contains($info, 'Soit le lundi et le jeudi, pour une distribution le mardi et le vendredi.'), 'un contrat des deux jours n\'en nomme qu\'un : '.$info);

	}

	public function testTheDatesOfADayAreCheckedTogether(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->prepareAmap();
		[$periodStart, $periodEnd] = $this->period(4);
		$cDistribution = $this->pose($eStructure, $periodStart, $periodEnd, $this->daysBetween($periodStart, $periodEnd, [2]));

		$this->inStructure($eStructure, function() use($eStructure, $cDistribution, $periodStart, $periodEnd) {

			$eConfiguration = ConfigurationLib::readByStructure($eStructure);
			$eShop = $this->shop($eStructure);
			$cPoint = DistributionLib::getCollectionPoints($eStructure);

			$collection = fn(): array => DistributionLib::getCollectionCalendar($eConfiguration, $eShop, $cPoint, $periodStart, new \DateTimeImmutable($periodEnd)->modify('+3 weeks')->format('Y-m-d'), Producer::W1, NULL);

			$this->assertEquals(['2', '5'], $this->linksOf(DistributionUi::getDatesCalendar($collection(), checkAll: TRUE)), '« Poser les dates » ne coche pas chaque jour d\'un geste');

			$update = DistributionLib::getUpdateCalendar($eConfiguration, $eShop, $cPoint, $cDistribution, $periodStart, $periodEnd, [], [], []);

			$this->assertEquals(['5'], $this->linksOf(DistributionUi::getDatesCalendar($update, checkAll: FALSE)), '« Modifier les dates » propose un jour sans date à poser, ou tait celui qui en a');

			$eConfiguration['days'] = new \Set(Configuration::TUESDAY);

			$this->assertEquals([], $this->linksOf(DistributionUi::getDatesCalendar($collection(), checkAll: TRUE)), 'une AMAP d\'un seul jour voit un geste par jour');

		});

		$ui = new DistributionUi();
		$holder = fn(\Collection $cDistributionShown): string => $ui->getHolderCalendar(DistributionHolderLib::calculateHolderCalendar($cDistributionShown, $this->datesOf($cDistributionShown), self::DAYS, [], NULL, $periodStart, $periodEnd, [], []));

		$this->assertEquals([], $this->linksOf($holder($cDistribution)), 'un calendrier qui n\'a que des mardis propose un geste par jour');

		$cDistribution = $this->pose($eStructure, $periodStart, $periodEnd, $this->daysBetween($periodStart, $periodEnd, [5]));

		$this->assertEquals(['2', '5'], $this->linksOf($holder($cDistribution)), 'un producteur ne peut pas cocher les dates d\'un seul jour');

	}

	public function testAnAddedDayIsProposedFromToday(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->prepareAmap();
		[$periodStart, $periodEnd] = $this->period(5);

		$period = function() use($eStructure): array {

			return $this->inStructure($eStructure, fn() => DistributionLib::getCollectionPeriod($eStructure, ConfigurationLib::readByStructure($eStructure), DistributionLib::getLastDate($eStructure)));

		};

		$today = \Clock::date();

		$this->assertEquals([$today, DistributionLib::getCollectionEnd($today)], $period(), 'une AMAP sans date ne part pas d\'aujourd\'hui pour un an');

		$tuesdays = $this->daysBetween($periodStart, $periodEnd, [2]);
		$this->pose($eStructure, $periodStart, $periodEnd, $tuesdays);

		$this->assertEquals([$today, end($tuesdays)], $period(), 'le jour ajouté ne se propose qu\'après la dernière date posée');

		$this->pose($eStructure, $periodStart, $periodEnd, $this->daysBetween($periodStart, $periodEnd, [5]));

		$last = $this->daysBetween($periodStart, $periodEnd, self::DAYS);
		$start = DistributionLib::getCollectionStart(end($last));

		$this->assertEquals([$start, DistributionLib::getCollectionEnd($start)], $period(), 'une AMAP dont chaque jour a des dates ne reprend pas à leur suite');

	}

	/** La livraison que le producteur reporte, lue par son panneau. */
	private function holderPostponed(Producer $eProducer, Distribution $eDistribution): DistributionHolder {

		$action = $this->executePageAction('amap/index:postponeDelivery', [
			'id' => $eProducer['producer']['id'],
			'producer' => $eProducer['id'],
			'distribution' => $eDistribution['id']
		], 'GET');

		if(($action instanceof \ViewAction) === FALSE) {
			throw new \Exception('le panneau du report ne s\'ouvre pas ('.($action === NULL ? 'aucune action' : get_class($action)).')');
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->eDistributionHolder;

	}

	/** Les jours que les liens « Cocher les mardis » d'un calendrier prennent. */
	private function linksOf(string $h): array {

		preg_match_all('/data-check-weekday="(\d)"/', $h, $matches);

		return $matches[1];

	}

	/** L'AMAP du décor, boutique allumée, qui distribue le mardi et le vendredi et ferme ses commandes la veille à midi. */
	private function prepareAmap(): \structure\Structure {

		$this->connect(self::USER);

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure);
		$this->solePoint($eStructure);
		$this->catalog($eStructure, $this->shop($eStructure));

		$this->inStructure($eStructure, function() use($eStructure) {

			$eConfiguration = ConfigurationLib::readByStructure($eStructure);
			$eConfiguration['days'] = new \Set([Configuration::TUESDAY, Configuration::FRIDAY]);

			$fw = new \FailWatch();

			$eConfiguration->build(['features'], ['feature' => 'shop', 'value' => '1']);

			$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('boutique refusée : '.json_encode($fw->get())));

			ConfigurationLib::update($eConfiguration, ['days', 'features']);

		});

		$this->forgetSeed();

		return $eStructure;

	}

	private function pose(\structure\Structure $eStructure, string $periodStart, string $periodEnd, array $dates): \Collection {

		$fw = new \FailWatch();

		$cDate = $this->prepare($eStructure, $this->shop($eStructure), $periodStart, $periodEnd, $dates);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('dates refusées : '.json_encode($fw->get())));

		return $this->inStructure($eStructure, function() use($eStructure, $cDate) {

			DistributionLib::createCollection($eStructure, $cDate);

			return DistributionLib::getByAmap($eStructure);

		});

	}

	/** Les dates de ces jours de la semaine entre deux bornes incluses. */
	private function daysBetween(string $from, string $to, array $weekdays): array {

		$dates = [];

		for($day = new \DateTimeImmutable($from); $day->format('Y-m-d') <= $to; $day = $day->modify('+1 day')) {

			if(in_array((int)$day->format('N'), $weekdays, TRUE)) {
				$dates[] = $day->format('Y-m-d');
			}

		}

		return $dates;

	}

	private function weekdaysOf(array $dates): array {

		$weekdays = array_values(array_unique(array_map(fn(string $date): int => (int)date('N', strtotime($date)), $dates)));
		sort($weekdays);

		return $weekdays;

	}

	private function datesOf(\Collection $cDistribution): array {
		return array_values($cDistribution->makeArray(fn(Distribution $eDistribution) => $this->getDeliveryDate($eDistribution)));
	}

	/** Les dates cochées d'un calendrier de « Choisir les dates ». */
	private function checkedOf(array $calendar, \Collection $cDistribution): array {

		$dates = [];

		foreach($calendar['months'] as $distributions) {

			foreach($distributions as $distribution => $entry) {

				if($entry['isChecked']) {
					$dates[] = $this->getDeliveryDate($cDistribution[$distribution]);
				}

			}

		}

		return $dates;

	}

	private function shiftToWednesday(string $date): string {
		return new \DateTimeImmutable($date)->modify('monday this week')->modify('+2 days')->format('Y-m-d');
	}

}
?>
