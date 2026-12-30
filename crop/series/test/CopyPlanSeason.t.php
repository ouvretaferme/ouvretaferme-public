<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Un plan de culture copié vers une autre ferme avance ses semis, ses plantations et ses récoltes de l'écart entre les
 * deux saisons, comme une série dupliquée (décidé le 2026-12-25). Une carotte de 2026 copiée sur 2027 arrivait en saison
 * 2027 avec un semis et une récolte de 2026.
 *
 * Il part de ce qui était prévu et ses séries arrivent ouvertes, sur la même saison comme sur une autre (décidé le
 * 2026-12-25). Il partait de ce qui avait été fait, et une série clôturée arrivait clôturée. Le plan téléchargé, que la
 * même méthode écrit, garde le fait et la clôture.
 *
 * Le plateau de semis que l'aperçu montre est écrit sur le semis en pépinière, et une étape posée sur toute la série
 * arrive sur chacune de ses cultures (décidé le 2026-12-26). Ni l'un ni l'autre n'arrivaient.
 *
 * La copie se joue par ses pages, de l'aperçu (`series/copy:analyze`) à l'écriture (`series/copy:doCopy`), entre deux
 * fermes du décor que la même personne gère. La saison est écrite en clair, parce que les semaines attendues en dépendent :
 * 2026 a 53 semaines, 2025, 2027 et 2028 en ont 52.
 *
 * Lancement : dev/test package=series file=CopyPlanSeason
 */
class CopyPlanSeasonTest extends SeriesFixtureTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F6;
	const DESTINATION = \structure\FixtureLib::F7;

	const SEASON = 2026;

	/**
	 * Par culture : l'implantation, la semaine de chaque intervention, la récolte prévue, puis les semaines des mêmes
	 * interventions, la première et la dernière semaine de récolte, sur la saison 2026 et sur la saison 2027.
	 *
	 * Un lundi garde son rang dans l'année, et la semaine qui le porte n'a donc pas toujours le même numéro. Une récolte
	 * au mois garde ses mois : octobre commence en semaine 40 en 2027 comme en 2026, là où décaler ses semaines donnerait
	 * la 39.
	 */
	const CULTIVATIONS = [
		'semis direct' => [
			Cultivation::SOWING, [ACTION_SEMIS_DIRECT => '2026-W14'], Cultivation::WEEK, ['2026-W24', '2026-W25', '2026-W26'],
			[[ACTION_SEMIS_DIRECT => '2026-W14'], '2026-W24', '2026-W26'],
			[[ACTION_SEMIS_DIRECT => '2027-W13'], '2027-W23', '2027-W25']
		],
		'plant autoproduit, récolté en septembre' => [
			Cultivation::YOUNG_PLANT, [ACTION_SEMIS_PEPINIERE => '2026-W08', ACTION_PLANTATION => '2026-W15'], Cultivation::MONTH, ['2026-09'],
			[[ACTION_PLANTATION => '2026-W15', ACTION_SEMIS_PEPINIERE => '2026-W08'], '2026-W36', '2026-W39'],
			[[ACTION_PLANTATION => '2027-W14', ACTION_SEMIS_PEPINIERE => '2027-W07'], '2027-W35', '2027-W39']
		],
		'plant acheté, récolté en octobre' => [
			Cultivation::YOUNG_PLANT_BOUGHT, [ACTION_PLANTATION => '2026-W26'], Cultivation::MONTH, ['2026-10'],
			[[ACTION_PLANTATION => '2026-W26'], '2026-W40', '2026-W44'],
			[[ACTION_PLANTATION => '2027-W25'], '2027-W40', '2027-W43']
		],
		'planté en semaine 53, récolté l\'année suivante' => [
			Cultivation::YOUNG_PLANT_BOUGHT, [ACTION_PLANTATION => '2026-W53'], Cultivation::WEEK, ['2027-W10', '2027-W11'],
			[[ACTION_PLANTATION => '2026-W53'], '2027-W10', '2027-W11'],
			[[ACTION_PLANTATION => '2027-W52'], '2028-W10', '2028-W11']
		],
		'semé en semaine 1, récolté jusqu\'à la 53' => [
			Cultivation::SOWING, [ACTION_SEMIS_DIRECT => '2026-W01'], Cultivation::WEEK, ['2026-W52', '2026-W53'],
			[[ACTION_SEMIS_DIRECT => '2026-W01'], '2026-W52', '2026-W53'],
			[[ACTION_SEMIS_DIRECT => '2026-W53'], '2027-W51', '2027-W52']
		],
		'récolte à deux ans de la saison' => [
			Cultivation::SOWING, [ACTION_SEMIS_DIRECT => '2026-W10'], Cultivation::WEEK, ['2024-W20', '2024-W21'],
			[[ACTION_SEMIS_DIRECT => '2026-W10'], '2024-W20', '2024-W21'],
			[[ACTION_SEMIS_DIRECT => '2027-W09'], '2025-W20', '2025-W21']
		],
		'sans aucune date' => [
			Cultivation::SOWING, [], Cultivation::MONTH, NULL,
			[[], NULL, NULL],
			[[], NULL, NULL]
		],
	];

	private \structure\Structure $eStructureDestination;

	protected function getSeason(): int {
		return self::SEASON;
	}

	// Les espèces vivent dans la base de chaque structure : celle de l'arrivée se migre avant la transaction, dans
	// laquelle une migration ne jouerait pas.
	public function init(): void {

		parent::init();

		$this->eStructureDestination = \structure\StructureLib::getById(self::DESTINATION);

		\structure\StructureLib::keepConnection(fn() => \structure\StructureLib::connectDatabase($this->eStructureDestination, migrate: TRUE));

	}

	/** Les deux fermes ouvrent les saisons des cas, dans la transaction. */
	public function setUp(): void {

		parent::setUp();

		\structure\StructureLib::runByStructures(
			new \Collection([$this->eStructure, $this->eStructureDestination]),
			fn(\structure\Structure $eStructure) => \map\ConfigurationLib::updateProperties($eStructure, ['seasonFirst' => self::SEASON - 1, 'seasonLast' => self::SEASON + 2])
		);

		\user\ConnectionLib::setOnline($this->getAdmin());

	}

	public function tearDown(): void {

		parent::tearDown();

		\map\ConfigurationLib::forget($this->eStructureDestination);

	}

	/** Une série par culture, de `$name`, avec ce que `CULTIVATIONS` en dit. */
	private function createPlanned(string $name, ?string $seedling, array $weeks, string $period, ?array $harvest): Cultivation {

		$eCultivation = $this->createCultivation($this->createSeries($name), $this->createPlant());

		Cultivation::model()->update($eCultivation, [
			'seedling' => $seedling,
			'harvestPeriodExpected' => $period,
			'harvestMonthsExpected' => ($period === Cultivation::MONTH or $harvest === NULL) ? $harvest : \util\DateLib::convertWeeksToMonths($harvest),
			'harvestWeeksExpected' => ($period === Cultivation::WEEK or $harvest === NULL) ? $harvest : \util\DateLib::convertMonthsToWeeks($harvest),
		]);

		foreach($weeks as $fqn => $week) {
			$this->createTask($eCultivation, $fqn, Task::TODO, $week);
		}

		return $eCultivation;

	}

	/** Le plan de la ferme de départ, une série par cas. */
	private function createPlan(): \Collection {

		$cSeries = new \Collection();

		foreach(self::CULTIVATIONS as $name => [$seedling, $weeks, $period, $harvest]) {
			$cSeries[] = $this->createPlanned($name, $seedling, $weeks, $period, $harvest)['series'];
		}

		return $cSeries;

	}

	/** Une intervention que le plan prévoyait en semaine `$planned`, ou ne prévoyait pas, et qui a été faite en semaine `$done`. */
	private function createDone(Cultivation $eCultivation, string $fqn, ?string $planned, string $done, array $tools = []): void {

		$eTask = $this->createTask($eCultivation, $fqn, Task::TODO, $planned);

		Task::model()->update($eTask, ['status' => Task::DONE, 'doneWeek' => $done, 'tools' => $tools]);

	}

	private function createTray(string $name): \work\Tool {
		return $this->insertTray($this->eStructure, $name, \work\Tool::ACTIVE);
	}

	/** Un plateau de la ferme d'arrivée : le matériel vit dans la base de chaque structure. */
	private function createTrayDestination(string $name, string $status = \work\Tool::ACTIVE): void {

		\structure\StructureLib::runByStructures(
			new \Collection([$this->eStructureDestination]),
			fn(\structure\Structure $eStructure) => $this->insertTray($eStructure, $name, $status)
		);

	}

	private function insertTray(\structure\Structure $eStructure, string $name, string $status): \work\Tool {

		// Sans build(), qui refuserait `DELETED` : un matériel ne le devient que par ToolLib::delete(), une fois utilisé
		$eTool = new \work\Tool([
			'structure' => $eStructure,
			'name' => $name,
			'action' => \work\ActionLib::getByStructure($eStructure, fqn: ACTION_SEMIS_PEPINIERE),
			'routineName' => 'tray',
			'routineValue' => ['value' => 104],
			'status' => $status,
		]);

		\work\Tool::model()->insert($eTool);

		return $eTool;

	}

	/** Une culture de plus dans `$eSeries`, et ses interventions à faire, chacune à sa semaine et avec son plateau. */
	private function createAssociated(Series $eSeries, string $seedling, array $weeks, \work\Tool $eToolTray = new \work\Tool()): Cultivation {

		$eCultivation = $this->createCultivation($eSeries, $this->createPlant());

		Cultivation::model()->update($eCultivation, ['seedling' => $seedling]);

		foreach($weeks as $fqn => $week) {

			$eTask = $this->createTask($eCultivation, $fqn, Task::TODO, $week);

			if($fqn === ACTION_SEMIS_PEPINIERE and $eToolTray->notEmpty()) {
				Task::model()->update($eTask, ['tools' => [$eToolTray['id']]]);
			}

		}

		return $eCultivation;

	}

	/** Une étape posée sur toute la série, sans culture ni espèce, prévue en semaine `$planned` et faite en semaine `$done`. */
	private function createCommon(Series $eSeries, string $fqn, string $planned, ?string $done = NULL, array $tools = []): void {

		$eTask = new Task([
			'structure' => $this->eStructure,
			'series' => $eSeries,
			'cultivation' => new Cultivation(),
			'plant' => new \plant\Plant(),
			'action' => $this->getAction($fqn),
			'category' => $this->getCategoryCulture(),
			'status' => Task::TODO,
			'plannedWeek' => $planned,
			'tools' => $tools,
			'repeatMaster' => new Repeat(),
		]);

		TaskLib::create($eTask);

		if($done !== NULL) {
			Task::model()->update($eTask, ['status' => Task::DONE, 'doneWeek' => $done]);
		}

	}

	/**
	 * Les interventions des séries de la ferme d'arrivée, de numéro plus grand que `$after` : par espèce puis par étape, la
	 * semaine prévue et le matériel de chacune. Celle que toute la série porterait se lirait sous l'espèce vide.
	 */
	private function readSteps(int $target, int $after): array {

		return \structure\StructureLib::runByStructures(new \Collection([$this->eStructureDestination]), function(\structure\Structure $eStructure) use($target, $after) {

			$cTool = \work\Tool::model()
				->select(['id', 'name'])
				->whereStructure($eStructure)
				->getCollection(index: 'id');

			$cTask = Task::model()
				->select(['plant' => ['name'], 'action' => ['fqn'], 'plannedWeek', 'tools'])
				->whereStructure($eStructure)
				->whereSeason($target)
				->whereSeries('>', $after)
				->sort(['id' => SORT_ASC])
				->getCollection();

			$steps = [];

			foreach($cTask as $eTask) {
				$steps[$eTask['plant']['name'] ?? ''][$eTask['action']['fqn']][] = [$eTask['plannedWeek'], array_map(fn(int $tool) => $cTool[$tool]['name'] ?? 'matériel '.$tool.' inconnu', $eTask['tools'])];
			}

			return $steps;

		})[$this->eStructureDestination['id']];

	}

	/** Ce que l'aperçu de la copie sur `$target` prépare, puis les interventions que « Copier » écrit. */
	private function copySteps(Series $eSeries, int $target): array {

		$last = $this->getLast($this->eStructureDestination);

		[$data] = $this->copy(new \Collection([$eSeries]), $target);

		return [$data, $this->readSteps($target, $last)];

	}

	/**
	 * Un plan déjà vécu, où rien n'a été fait la semaine prévue : une série clôturée, semée et récoltée en retard, une
	 * série semée en deux fois, le second semis avant le premier, chacun sur son plateau, et une série que rien ne
	 * prévoyait.
	 */
	private function createPlanLived(): \Collection {

		$eCultivationLate = $this->createPlanned('en retard', Cultivation::SOWING, [], Cultivation::WEEK, ['2026-W24', '2026-W25']);
		$this->createDone($eCultivationLate, ACTION_SEMIS_DIRECT, '2026-W14', '2026-W15');
		Cultivation::model()->update($eCultivationLate, ['harvestWeeks' => ['2026-W26', '2026-W30'], 'harvestedNormalized' => 12]);
		Series::model()->update($eCultivationLate['series'], ['area' => 10]);
		$this->closeSeries($eCultivationLate['series']);

		$eCultivationTwice = $this->createPlanned('semée en deux fois', Cultivation::YOUNG_PLANT, [], Cultivation::MONTH, ['2026-09']);
		$this->createDone($eCultivationTwice, ACTION_SEMIS_PEPINIERE, '2026-W08', '2026-W11', [$this->createTray('zzPlateau du premier semis')['id']]);
		$this->createDone($eCultivationTwice, ACTION_SEMIS_PEPINIERE, '2026-W10', '2026-W09', [$this->createTray('zzPlateau du second semis')['id']]);
		$this->createDone($eCultivationTwice, ACTION_PLANTATION, '2026-W15', '2026-W16');
		Cultivation::model()->update($eCultivationTwice, ['harvestWeeks' => ['2026-W34', '2026-W35']]);

		$eCultivationUnplanned = $this->createPlanned('jamais prévue', Cultivation::SOWING, [], Cultivation::WEEK, NULL);
		$this->createDone($eCultivationUnplanned, ACTION_SEMIS_DIRECT, NULL, '2026-W15');
		Cultivation::model()->update($eCultivationUnplanned, ['harvestWeeks' => ['2026-W26']]);

		return new \Collection([$eCultivationLate['series'], $eCultivationTwice['series'], $eCultivationUnplanned['series']]);

	}

	/**
	 * Les séries de `$eStructure` sur `$season`, de numéro plus grand que `$after` : par nom, la première semaine prévue de
	 * chaque étape et les bornes de la récolte prévue. Trois différences entre la copie et la duplication ne s'y voient pas :
	 * d'une étape prévue en plusieurs fois, la copie n'emporte que la première, et d'une étape sans semaine, rien, là où la
	 * duplication garde tout ; d'une étape posée sur toute la série, la duplication en garde une et la copie en écrit une
	 * par culture (`readSteps()`).
	 */
	private function read(\structure\Structure $eStructure, int $season, int $after): array {

		return \structure\StructureLib::runByStructures(new \Collection([$eStructure]), function(\structure\Structure $eStructure) use($season, $after) {

			$cAction = \work\ActionLib::getByStructure($eStructure, fqn: [ACTION_SEMIS_DIRECT, ACTION_SEMIS_PEPINIERE, ACTION_PLANTATION], index: 'id');

			$cSeries = Series::model()
				->select(['id', 'name'])
				->whereStructure($eStructure)
				->whereSeason($season)
				->whereId('>', $after)
				->sort(['id' => SORT_ASC])
				->getCollection();

			$plan = [];

			foreach($cSeries as $eSeries) {

				$weeks = [];

				$cTask = Task::model()
					->select(['action', 'plannedWeek'])
					->whereSeries($eSeries)
					->wherePlannedWeek('!=', NULL)
					->sort(['plannedWeek' => SORT_ASC])
					->getCollection();

				foreach($cTask as $eTask) {
					$weeks[$cAction[$eTask['action']['id']]['fqn']] ??= $eTask['plannedWeek'];
				}

				ksort($weeks);

				$harvest = Cultivation::model()
					->select('harvestWeeksExpected')
					->whereSeries($eSeries)
					->get()['harvestWeeksExpected'];

				$plan[$eSeries['name']] = [$weeks, $harvest ? min($harvest) : NULL, $harvest ? max($harvest) : NULL];

			}

			return $plan;

		})[$eStructure['id']];

	}

	/** Le dernier numéro de série de `$eStructure` : ce qu'un geste y crée ensuite porte un numéro plus grand. */
	private function getLast(\structure\Structure $eStructure): int {

		return \structure\StructureLib::runByStructures(
			new \Collection([$eStructure]),
			fn(\structure\Structure $eStructure) => Series::model()->select('id')->whereStructure($eStructure)->sort(['id' => SORT_DESC])->get()['id'] ?? 0
		)[$eStructure['id']];

	}

	/** Le nombre de séries clôturées de `$eStructure`, de numéro plus grand que `$after`. */
	private function countClosed(\structure\Structure $eStructure, int $after): int {

		return \structure\StructureLib::runByStructures(
			new \Collection([$eStructure]),
			fn(\structure\Structure $eStructure) => Series::model()->whereStructure($eStructure)->whereId('>', $after)->whereStatus(Series::CLOSED)->count()
		)[$eStructure['id']];

	}

	private function replay(string $name, string $method, \Collection $cSeries, int $target, array $input = [], ?\stdClass $data = NULL): \Throwable {

		return $this->replayPage('series/copy', $name, $method, $this->getAdmin(), $input + [
			'structure' => (string)self::STRUCTURE,
			'community' => (string)\structure\FixtureLib::G3,
			'mode' => CopyLib::MINE,
			'season' => (string)self::SEASON,
			'destination' => (string)self::DESTINATION,
			'target' => (string)$target,
			'series' => implode(',', $cSeries->getIds()),
		], data: $data);

	}

	/** Ce que l'aperçu de la copie prépare, puis ce que « Copier » écrit dans la ferme d'arrivée. */
	private function copy(\Collection $cSeries, int $target, array $input = []): array {

		$last = $this->getLast($this->eStructureDestination);

		$data = new \stdClass();
		$thrown = $this->replay('analyze', 'GET', $cSeries, $target, data: $data);

		$this->assertTrue($thrown instanceof \ViewAction, 'l\'aperçu vers '.$target.' : '.$this->describeThrown($thrown));

		$thrown = $this->replay('doCopy', 'POST', $cSeries, $target, $input);

		$this->assertTrue($thrown instanceof \RedirectAction, 'la copie vers '.$target.' : '.$this->describeThrown($thrown));
		$this->assertEquals(0, $this->countClosed($this->eStructureDestination, $last), 'la copie vers '.$target.' arrive ouverte');

		return [$data, $this->read($this->eStructureDestination, $target, $last)];

	}

	/** Les mêmes séries dupliquées dans leur ferme sur `$target`, sous le même nom. */
	private function duplicate(\Collection $cSeries, int $target): array {

		$last = $this->getLast($this->eStructure);

		$cSeriesFull = Series::model()
			->select(Series::getSelection())
			->whereId('IN', $cSeries)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$input = ['name' => [], 'taskInterval' => []];

		foreach($cSeriesFull as $eSeries) {
			$input['name'][$eSeries['id']] = [$eSeries['name']];
			$input['taskInterval'][$eSeries['id']] = [0];
		}

		SeriesLib::duplicateCollection($cSeriesFull, $target, new \Collection(), 1, $input, FALSE);

		return $this->read($this->eStructure, $target, $last);

	}

	/** Une saison suivante, une saison antérieure, deux saisons plus loin et la même : la copie arrive où la duplication arrive. */
	public function testThePlanArrivesWhereADuplicateDoes(): void {

		$cSeries = $this->createPlan();

		$expected = [
			self::SEASON => array_map(fn(array $cultivation) => $cultivation[4], self::CULTIVATIONS),
			self::SEASON + 1 => array_map(fn(array $cultivation) => $cultivation[5], self::CULTIVATIONS),
		];

		foreach([self::SEASON + 1, self::SEASON - 1, self::SEASON + 2, self::SEASON] as $target) {

			[, $written] = $this->copy($cSeries, $target);

			$this->assertEquals(array_keys(self::CULTIVATIONS), array_keys($written), 'chaque série est copiée sur '.$target);
			$this->assertEquals($this->duplicate($cSeries, $target), $written, 'la copie sur '.$target.' et la duplication');

			if(array_key_exists($target, $expected)) {
				$this->assertEquals($expected[$target], $written, 'les semaines de la copie sur '.$target);
			}

		}

	}

	/** L'aperçu montre, dans l'ordre des séries, le lundi de chaque intervention et de la première semaine de récolte, et le dimanche de la dernière. */
	public function testThePreviewShowsWhatIsWritten(): void {

		$cSeries = $this->createPlan();

		foreach([self::SEASON + 1, self::SEASON - 1, self::SEASON] as $target) {

			[$data, $written] = $this->copy($cSeries, $target);

			$dates = [];

			foreach($written as [$weeks, $first, $last]) {

				foreach([ACTION_SEMIS_DIRECT, ACTION_SEMIS_PEPINIERE, ACTION_PLANTATION] as $fqn) {
					if(isset($weeks[$fqn])) {
						$dates[] = \util\DateUi::numeric(week_date_starts($weeks[$fqn]));
					}
				}

				if($first !== NULL) {
					$dates[] = \util\DateUi::numeric(week_date_starts($first));
					$dates[] = \util\DateUi::numeric(week_date_ends($last));
				}

			}

			preg_match_all('~\d{2}/\d{2}/\d{4}~', new CsvUi()->getImportFile($data->eStructureDestination, $data->data, $data->cAction), $matches);

			$this->assertEquals(19, count($dates), 'le plan sur '.$target.' porte ses dates');
			$this->assertEquals($dates, $matches[0], 'les dates de l\'aperçu sur '.$target);

		}

	}

	/**
	 * Un plan déjà vécu se copie comme il était prévu, sur la même saison comme sur la suivante. L'aperçu montre le plateau
	 * du premier semis prévu, et aucune série clôturée.
	 */
	public function testAPlanAlreadyLivedIsCopiedAsPlanned(): void {

		$cSeries = $this->createPlanLived();

		foreach([
			self::SEASON => [
				'en retard' => [[ACTION_SEMIS_DIRECT => '2026-W14'], '2026-W24', '2026-W25'],
				'semée en deux fois' => [[ACTION_PLANTATION => '2026-W15', ACTION_SEMIS_PEPINIERE => '2026-W08'], '2026-W36', '2026-W39'],
				'jamais prévue' => [[], NULL, NULL],
			],
			self::SEASON + 1 => [
				'en retard' => [[ACTION_SEMIS_DIRECT => '2027-W13'], '2027-W23', '2027-W24'],
				'semée en deux fois' => [[ACTION_PLANTATION => '2027-W14', ACTION_SEMIS_PEPINIERE => '2027-W07'], '2027-W35', '2027-W39'],
				'jamais prévue' => [[], NULL, NULL],
			],
		] as $target => $expected) {

			[$data, $written] = $this->copy($cSeries, $target);

			$this->assertEquals($expected, $written, 'la copie sur '.$target);
			$this->assertEquals($this->duplicate($cSeries, $target), $written, 'la copie sur '.$target.' et la duplication');

			$import = $data->data['import'];

			$this->assertEquals([FALSE, FALSE, FALSE], array_column(array_column($import, 'series'), 'finished'), 'l\'aperçu sur '.$target.' ne montre aucune série clôturée');
			$this->assertEquals('zzPlateau du premier semis', $import[1]['cultivations'][0]['young_plants_tray'], 'l\'aperçu sur '.$target.' montre le plateau du premier semis prévu');

		}

	}

	/** Une culture écartée fait analyser le plan une seconde fois : les autres ne sont pas décalées deux fois. */
	public function testWhatRemainsOfAPlanIsShiftedOnce(): void {

		$cSeries = new \Collection([
			$this->createPlanned('gardée', Cultivation::SOWING, [ACTION_SEMIS_DIRECT => '2026-W14'], Cultivation::MONTH, ['2026-10'])['series'],
			$this->createPlanned('récoltée pendant plus de deux ans', Cultivation::SOWING, [ACTION_SEMIS_DIRECT => '2026-W14'], Cultivation::WEEK, ['2024-W10', '2026-W20'])['series'],
		]);

		$last = $this->getLast($this->eStructureDestination);
		$thrown = $this->replay('doCopy', 'POST', $cSeries, self::SEASON + 1);

		$this->assertTrue($thrown instanceof \NotAllowedAction, 'le plan entier est refusé : '.$this->describeThrown($thrown));
		$this->assertEquals([], $this->read($this->eStructureDestination, self::SEASON + 1, $last), 'un refus n\'écrit rien');

		[$data, $written] = $this->copy($cSeries, self::SEASON + 1, ['partial' => '1']);

		$this->assertEquals([1, 1], [$data->partial['series'], $data->partial['skipped']], 'l\'aperçu annonce une série copiée et une culture écartée');
		$this->assertEquals(['gardée' => [[ACTION_SEMIS_DIRECT => '2027-W13'], '2027-W40', '2027-W43']], $written, 'la série gardée');

	}

	/** Une partie seulement des séries de la saison est cochée : l'aperçu n'en montre pas d'autre, et la copie n'en écrit pas d'autre. */
	public function testOnlyTheChosenSeriesAreCopied(): void {

		$cSeries = $this->createPlan();
		$names = array_keys(self::CULTIVATIONS);

		$cSeriesChosen = new \Collection([$cSeries[1], $cSeries[3]]);
		$expected = [$names[1] => self::CULTIVATIONS[$names[1]][5], $names[3] => self::CULTIVATIONS[$names[3]][5]];

		[$data, $written] = $this->copy($cSeriesChosen, self::SEASON + 1);

		$this->assertEquals(array_keys($expected), array_column(array_column($data->data['import'], 'series'), 'name'), 'les séries de l\'aperçu');
		$this->assertEquals($expected, $written, 'les séries écrites');

	}

	/** Le plateau que l'aperçu montre est écrit sur le semis en pépinière, et sur lui seul. */
	public function testTheTrayOfThePreviewIsWritten(): void {

		$this->createTrayDestination('zzPlateau de la copie');

		$eSeries = $this->createSeries('au plateau');
		$eCultivation = $this->createAssociated($eSeries, Cultivation::YOUNG_PLANT, [ACTION_SEMIS_PEPINIERE => '2026-W08', ACTION_PLANTATION => '2026-W15'], $this->createTray('zzPlateau de la copie'));

		[$data, $steps] = $this->copySteps($eSeries, self::SEASON + 1);

		$this->assertEquals('zzPlateau de la copie', $data->data['import'][0]['cultivations'][0]['eTool']['name'], 'l\'aperçu montre le plateau');
		$this->assertEquals([
			$eCultivation['plant']['name'] => [
				ACTION_SEMIS_PEPINIERE => [['2027-W07', ['zzPlateau de la copie']]],
				ACTION_PLANTATION => [['2027-W14', []]],
			],
		], $steps, 'les étapes écrites');

	}

	/** Trois cultures dans une série, dont deux ont un plateau : chacune garde le sien, et celle du milieu n'en a pas. */
	public function testEachCultivationKeepsItsTray(): void {

		$eSeries = $this->createSeries('à deux plateaux');
		$expected = [];

		foreach(['zzPlateau de la première', NULL, 'zzPlateau de la troisième'] as $name) {

			if($name !== NULL) {
				$this->createTrayDestination($name);
			}

			$eCultivation = $this->createAssociated($eSeries, Cultivation::YOUNG_PLANT, [ACTION_SEMIS_PEPINIERE => '2026-W08'], ($name !== NULL) ? $this->createTray($name) : new \work\Tool());

			$expected[$eCultivation['plant']['name']] = [ACTION_SEMIS_PEPINIERE => [['2027-W07', ($name !== NULL) ? [$name] : []]]];

		}

		$this->assertEquals($expected, $this->copySteps($eSeries, self::SEASON + 1)[1]);

	}

	/**
	 * Un plateau que la ferme d'arrivée n'a pas, ou qu'elle a supprimé, ne s'écrit pas, l'aperçu le dit et la culture arrive
	 * sans lui. Un plateau désactivé existe toujours.
	 */
	public function testAMissingTrayLeavesTheCultivation(): void {

		$this->createTrayDestination('zzPlateau supprimé', \work\Tool::DELETED);
		$this->createTrayDestination('zzPlateau désactivé', \work\Tool::INACTIVE);

		$eSeries = $this->createSeries('aux plateaux perdus');
		$expected = [];

		foreach(['zzPlateau absent' => [], 'zzPlateau supprimé' => [], 'zzPlateau désactivé' => ['zzPlateau désactivé']] as $name => $tools) {
			$eCultivation = $this->createAssociated($eSeries, Cultivation::YOUNG_PLANT, [ACTION_SEMIS_PEPINIERE => '2026-W08'], $this->createTray($name));
			$expected[$eCultivation['plant']['name']] = [ACTION_SEMIS_PEPINIERE => [['2027-W07', $tools]]];
		}

		[$data, $steps] = $this->copySteps($eSeries, self::SEASON + 1);

		$this->assertEquals(['zzPlateau absent', 'zzPlateau supprimé'], array_values($data->data['infoGlobal']['toolsMissing']), 'les plateaux que l\'aperçu dit absents');
		$this->assertEquals($expected, $steps, 'les étapes écrites');

	}

	/**
	 * Un semis en pépinière posé sur toute la série, et déjà fait, arrive à sa semaine prévue et avec son plateau sur chacune
	 * des cultures semées en pépinière, une fois. La culture en semis direct de la même série ne le reçoit pas.
	 */
	public function testACommonStepArrivesOnEachCultivation(): void {

		$this->createTrayDestination('zzPlateau commun');

		$eSeries = $this->createSeries('semée ensemble');
		$first = $this->createAssociated($eSeries, Cultivation::YOUNG_PLANT, [ACTION_PLANTATION => '2026-W15'])['plant']['name'];
		$second = $this->createAssociated($eSeries, Cultivation::YOUNG_PLANT, [ACTION_PLANTATION => '2026-W15'])['plant']['name'];
		$sown = $this->createAssociated($eSeries, Cultivation::SOWING, [ACTION_SEMIS_DIRECT => '2026-W20'])['plant']['name'];
		$this->createCommon($eSeries, ACTION_SEMIS_PEPINIERE, '2026-W08', '2026-W11', [$this->createTray('zzPlateau commun')['id']]);

		foreach([
			self::SEASON => ['2026-W08', '2026-W15', '2026-W20'],
			self::SEASON + 1 => ['2027-W07', '2027-W14', '2027-W19'],
		] as $target => [$nursery, $planting, $sowing]) {

			$young = [ACTION_SEMIS_PEPINIERE => [[$nursery, ['zzPlateau commun']]], ACTION_PLANTATION => [[$planting, []]]];

			$this->assertEquals([
				$first => $young,
				$second => $young,
				$sown => [ACTION_SEMIS_DIRECT => [[$sowing, []]]],
			], $this->copySteps($eSeries, $target)[1], 'les étapes écrites sur '.$target);

		}

	}

	/** Une culture qui a son propre semis le garde : celui de toute la série, même plus tôt, ne va qu'à l'autre. */
	public function testACultivationKeepsItsOwnStep(): void {

		$eSeries = $this->createSeries('semée en deux temps');
		$own = $this->createAssociated($eSeries, Cultivation::SOWING, [ACTION_SEMIS_DIRECT => '2026-W16'])['plant']['name'];
		$other = $this->createAssociated($eSeries, Cultivation::SOWING, [])['plant']['name'];
		$this->createCommon($eSeries, ACTION_SEMIS_DIRECT, '2026-W14');

		$this->assertEquals([
			$own => [ACTION_SEMIS_DIRECT => [['2027-W15', []]]],
			$other => [ACTION_SEMIS_DIRECT => [['2027-W13', []]]],
		], $this->copySteps($eSeries, self::SEASON + 1)[1]);

	}

	public function testAPerennialStays(): void {

		$eSeriesPerennial = $this->createSeriesPerennial('pérenne');
		$this->createCultivation($eSeriesPerennial, $this->createPlant());

		$cSeries = new \Collection([
			$eSeriesPerennial,
			$this->createPlanned('annuelle', Cultivation::SOWING, [ACTION_SEMIS_DIRECT => '2026-W14'], Cultivation::MONTH, NULL)['series'],
		]);

		$this->assertEquals(['annuelle' => [[ACTION_SEMIS_DIRECT => '2027-W13'], NULL, NULL]], $this->copy($cSeries, self::SEASON + 1)[1]);

	}

	/** Les lignes des séries `$cSeries` dans le fichier qu'une route a rendu, telles qu'elles s'y écrivent. */
	private function getDownloaded(\Throwable $thrown, \Collection $cSeries): array {

		if($this->assertTrue($thrown instanceof \CsvAction, 'le téléchargement : '.$this->describeThrown($thrown)) === FALSE) {
			return [];
		}

		$lines = new \ReflectionProperty(\CsvAction::class, 'lines')->getValue($thrown);
		$column = array_search('series_id', array_shift($lines), TRUE);

		return array_values(array_map(
			fn(array $line) => trim(\util\CsvLib::toCsv([$line], ',')),
			array_filter($lines, fn(array $line) => in_array($line[$column], $cSeries->getIds(), TRUE))
		));

	}

	/**
	 * Les lignes du même plan, telles que la ferme et un pair les téléchargent, le pair avec une autre saison d'arrivée dans
	 * l'adresse : ce qui a été fait, le rendement obtenu et la clôture, et les dates prévues d'une série à venir.
	 */
	public function testTheDownloadKeepsWhatWasDone(): void {

		$cSeries = $this->createPlanLived();
		$cSeries[] = $this->createPlanned('à venir', Cultivation::YOUNG_PLANT, [ACTION_SEMIS_PEPINIERE => '2026-W08', ACTION_PLANTATION => '2026-W15'], Cultivation::MONTH, ['2026-10'])['series'];

		$expected = [];

		foreach([
			'2026,{id},"en retard",open-field,block,"{plant}",sowing,,,2026-04-06,,2026-06-22,2026-07-26,10,,,,,,,,yes,kg,,"1,2"',
			'2026,{id},"semée en deux fois",open-field,block,"{plant}",young-plant,,"zzPlateau du second semis",2026-02-23,2026-04-13,2026-08-17,2026-08-30,100,,,,,,,,no,kg,,',
			'2026,{id},"jamais prévue",open-field,block,"{plant}",sowing,,,2026-04-06,,2026-06-22,2026-06-28,100,,,,,,,,no,kg,,',
			'2026,{id},"à venir",open-field,block,"{plant}",young-plant,,,2026-02-16,2026-04-06,2026-09-28,2026-11-01,100,,,,,,,,no,kg,,',
		] as $index => $line) {

			$eSeries = $cSeries[$index];

			$plant = Cultivation::model()
				->select(['plant' => ['name']])
				->whereSeries($eSeries)
				->get()['plant']['name'];

			$expected[] = strtr($line, ['{id}' => $eSeries['id'], '{plant}' => $plant]);

		}

		$this->assertEquals($expected, $this->getDownloaded($this->replay('csv', 'GET', new \Collection(), self::SEASON + 1, ['mode' => CopyLib::CSV]), $cSeries), 'le fichier d\'un pair');
		$this->assertEquals($expected, $this->getDownloaded($this->replayPage('series/csv', 'exportCultivations', 'GET', $this->getAdmin(), ['id' => (string)self::STRUCTURE, 'year' => (string)self::SEASON]), $cSeries), 'le fichier de la ferme');

	}

	/** Le fichier porte, sur la ligne de chaque culture, la date où l'étape de toute la série a été faite, et son plateau. */
	public function testTheDownloadDatesACommonStep(): void {

		$eSeries = $this->createSeries('semée ensemble');
		$plants = [
			$this->createAssociated($eSeries, Cultivation::YOUNG_PLANT, [ACTION_PLANTATION => '2026-W15'])['plant']['name'],
			$this->createAssociated($eSeries, Cultivation::YOUNG_PLANT, [ACTION_PLANTATION => '2026-W16'])['plant']['name'],
		];
		$this->createCommon($eSeries, ACTION_SEMIS_PEPINIERE, '2026-W08', '2026-W11', [$this->createTray('zzPlateau commun')['id']]);

		$line = '2026,'.$eSeries['id'].',"semée ensemble",open-field,block,"{plant}",young-plant,,"zzPlateau commun",2026-03-09,{planting},,,100,,,,,,,,no,kg,,';

		$this->assertEquals([
			strtr($line, ['{plant}' => $plants[0], '{planting}' => '2026-04-06']),
			strtr($line, ['{plant}' => $plants[1], '{planting}' => '2026-04-13']),
		], $this->getDownloaded($this->replayPage('series/csv', 'exportCultivations', 'GET', $this->getAdmin(), ['id' => (string)self::STRUCTURE, 'year' => (string)self::SEASON]), new \Collection([$eSeries])));

	}

}
?>
