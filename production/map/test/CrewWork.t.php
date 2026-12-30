<?php
namespace map;

/**
 * Le travail que le planning donne à chaque planche, semaine par semaine, pour l'équipe du plan 3D (`static/js/scene.js`,
 * `MapSceneWork`), éprouvé sous node : la semaine où une intervention compte, les planches de sa série, le geste que dit une action, et
 * les récoltes, faites ou encore à faire, culture par culture.
 *
 * Où va chacun, et ce qu'il fait une fois à sa planche, se joue dans `base/scene/test/Crew.t.php`.
 *
 * Aucune écriture, aucune base ouverte : le plan est écrit ici, au format de `SceneLib::getByStructure()`.
 *
 * Lancement : dev/test package=map file=CrewWork
 */
class CrewWorkTest extends \Test {

	// Le lundi des semaines 23 à 27
	const W23 = '2026-06-01';
	const W24 = '2026-06-08';
	const W25 = '2026-06-15';
	const W26 = '2026-06-22';
	const W27 = '2026-06-29';

	// Un mercredi, le jour où le plan est lu
	const TODAY = '2026-06-24';

	// La première série tient les planches 1 et 2 dehors et la 4 sous l'abri, la seconde la planche 3
	const SERIES = 1;
	const SERIES_OTHER = 2;
	const PLACES = [self::SERIES => [1, 2, 4], self::SERIES_OTHER => [3]];

	const CULTIVATION = 21;
	const CULTIVATION_ASSOCIATED = 22;

	const RECOLTE = 1;
	const PLANTATION = 2;
	const IRRIGATION = 3;

	public function testAnInterventionCountsTheWeekItWasDone(): void {

		$planting = fn(int $series, ?string $week, ?string $date, bool $done) => [1, $series, NULL, self::PLANTATION, '2026-W25', $week, $date, $done, NULL, NULL];

		$plans = [
			'planned' => $this->plan(tasks: [$planting(self::SERIES_OTHER, NULL, NULL, FALSE)]),
			'early' => $this->plan(tasks: [$planting(self::SERIES_OTHER, '2026-W23', '2026-06-03', TRUE)]),
			'undated' => $this->plan(tasks: [$planting(self::SERIES_OTHER, '2026-W24', NULL, TRUE)])
		];

		$this->assertEquals([
			'planned' => [self::W25 => ['3 plant']],
			'early' => [self::W23 => ['3 plant']],
			'undated' => [self::W24 => ['3 plant']]
		], $this->getWeeks($plans), 'une plantation prévue en semaine 25 s\'y montre tant qu\'elle n\'est pas faite, puis la semaine où elle a été faite, datée ou non');

	}

	/**
	 * L'année 2026 a 53 semaines, et ses premiers jours sont dans une semaine qui commence en 2025.
	 */
	public function testTheWeeksAcrossTheYear(): void {

		$planting = fn(string $planned, ?string $week, ?string $date) => $this->plan(tasks: [[1, self::SERIES_OTHER, NULL, self::PLANTATION, $planned, $week, $date, $week !== NULL, NULL, NULL]]);

		$this->assertEquals([
			'planned' => ['2026-12-28' => ['3 plant']],
			'january' => ['2026-12-28' => ['3 plant']],
			'december' => ['2025-12-29' => ['3 plant']]
		], $this->getWeeks([
			'planned' => $planting('2026-W53', NULL, NULL),
			'january' => $planting('2026-W52', '2026-W53', '2027-01-01'),
			'december' => $planting('2026-W02', '2026-W01', '2025-12-30')
		]), 'la semaine 53, le 1er janvier 2027 qui en est, et le 30 décembre 2025, de la semaine 1');

	}

	public function testEveryOpenBedOfTheSeriesIsWorked(): void {

		$weeks = $this->getWeeks(['plan' => $this->plan(tasks: [[1, self::SERIES, NULL, self::PLANTATION, '2026-W25', NULL, NULL, FALSE, NULL, NULL]])]);

		$beds = $weeks['plan'][self::W25] ?? [];

		$this->assertEquals([], array_diff(['1 plant', '2 plant'], $beds), 'les deux planches de la série en plein champ se travaillent : '.json_encode($beds));
		$this->assertEquals(FALSE, in_array('4 plant', $beds, TRUE), 'pas la troisième, sous l\'abri, où personne n\'entre');

	}

	/**
	 * Une structure nomme ses actions comme elle veut. Une racine courte se lit au début d'un mot, et le sol n'est un travail que seul ou
	 * travaillé.
	 */
	public function testTheNameOfAnActionTellsItsGesture(): void {

		$expected = [
			'repiquage' => 'plant',
			'Désherbage manuel' => 'hoe',
			'Binage' => 'hoe',
			'Buttage' => 'hoe',
			'Butage' => 'hoe',
			'Butter les poireaux' => 'hoe',
			'Buttes' => 'hoe',
			'Faux semi' => 'hoe',
			'Sol' => 'hoe',
			'Préparation de sol' => 'hoe',
			'Amendement Fumier' => 'fork',
			'Solarisation' => NULL,
			'Couverture du sol' => NULL,
			'Combinaison' => NULL,
			'Butternut' => NULL,
			'Tri des butternuts' => NULL,
			'Semis pépinière' => NULL,
			'Irrigation' => NULL
		];

		$actions = array_map(fn(string $name) => ['fqn' => NULL, 'name' => $name], array_keys($expected));
		$found = $this->run([], 'emit('.json_encode($actions).'.map(MapSceneWork.of));');

		$this->assertEquals(count($expected), count($found), 'chaque nom se lit');

		foreach(array_keys($expected) as $index => $name) {
			$this->assertEquals($expected[$name], $found[$index], '« '.$name.' »');
		}

		$this->assertEquals(
			['harvest', 'plant', 'plant', 'fork'],
			$this->run([], 'emit(["recolte", "plantation", "semis-direct", "fertilisation"].map(fqn => MapSceneWork.of({ fqn, name: "Irrigation" })));'),
			'une action commune à toutes les structures garde son geste sous un autre nom'
		);

	}

	public function testAHarvestMadeReplacesTheExpectedOnes(): void {

		$expected = [[self::CULTIVATION, ['2026-W24', '2026-W25']]];

		$plans = [
			'expected' => $this->plan($expected),
			'entered' => $this->plan($expected, harvests: [['2026-06-24', self::SERIES_OTHER, self::CULTIVATION, 12, 'kg']]),
			// Une récolte marquée faite sans quantité n'a pas de ligne de récolte
			'done' => $this->plan($expected, tasks: [[1, self::SERIES_OTHER, self::CULTIVATION, self::RECOLTE, '2026-W24', '2026-W27', '2026-06-30', TRUE, NULL, NULL]])
		];

		$this->assertEquals([
			'expected' => [self::W24 => ['3 harvest'], self::W25 => ['3 harvest']],
			'entered' => [self::W26 => ['3 harvest']],
			'done' => [self::W27 => ['3 harvest']]
		], $this->getWeeks($plans), 'sans récolte faite, les semaines prévues, et sinon la semaine où l\'on a récolté, à la place de celles qui la précèdent');

	}

	/**
	 * Quatre semaines de récolte prévues, la première seule récoltée, et un plan lu le mercredi de la troisième.
	 */
	public function testAStartedHarvestKeepsTheWeeksToCome(): void {

		$plan = fn(string $today, string $status = 'open') => $this->plan(
			[[self::CULTIVATION, ['2026-W24', '2026-W25', '2026-W26', '2026-W27']]],
			harvests: [['2026-06-09', self::SERIES_OTHER, self::CULTIVATION, 12, 'kg']], today: $today, status: $status
		);

		$weeks = array_map(array_keys(...), $this->getWeeks([
			'today' => $plan(self::TODAY),
			'sunday' => $plan('2026-06-28'),
			'before' => $plan('2026-06-10'),
			'after' => $plan('2026-07-08'),
			'closed' => $plan(self::TODAY, 'closed')
		]));

		$this->assertEquals([self::W24, self::W26, self::W27], $weeks['today'] ?? NULL, 'la semaine récoltée, celle en cours et la suivante, pas la semaine passée sans récolte');
		$this->assertEquals([self::W24, self::W26, self::W27], $weeks['sunday'] ?? NULL, 'la semaine en cours compte jusqu\'à son dimanche');
		$this->assertEquals([self::W24, self::W25, self::W26, self::W27], $weeks['before'] ?? NULL, 'dès la première récolte, toutes celles qui viennent');
		$this->assertEquals([self::W24], $weeks['after'] ?? NULL, 'une fois passées, elles ne se montrent plus');
		$this->assertEquals([self::W24], $weeks['closed'] ?? NULL, 'ni quand la série est close');

	}

	public function testAnAssociatedCropKeepsItsOwnExpectedHarvest(): void {

		$plan = $this->plan(
			[[self::CULTIVATION, ['2026-W24']], [self::CULTIVATION_ASSOCIATED, ['2026-W27']]],
			harvests: [['2026-06-15', self::SERIES_OTHER, self::CULTIVATION, 12, 'kg']], today: '2026-07-08'
		);

		$this->assertEquals([self::W25 => ['3 harvest'], self::W27 => ['3 harvest']], $this->getWeeks(['plan' => $plan])['plan'], 'la culture récoltée la semaine 25 ne l\'est plus la 24, et sa voisine, jamais récoltée, garde sa semaine 27 une fois passée');

	}

	public function testAHarvestWithoutACropCountsForAll(): void {

		$plan = $this->plan(
			[[self::CULTIVATION, ['2026-W23']], [self::CULTIVATION_ASSOCIATED, ['2026-W24', '2026-W27']]],
			harvests: [['2026-06-15', self::SERIES_OTHER, NULL, 12, 'kg']]
		);

		$this->assertEquals([self::W25 => ['3 harvest'], self::W27 => ['3 harvest']], $this->getWeeks(['plan' => $plan])['plan'], 'une récolte qui ne nomme aucune culture est celle de toutes : aucune n\'attend plus ses semaines d\'avant');

	}

	/**
	 * Une série de deux cultures associées ne remplit une caisse que de celles qu'elle récolte la semaine montrée.
	 */
	public function testAHarvestTellsItsCrops(): void {

		$weeks = $this->run(['plan' => $this->plan(
			[[self::CULTIVATION, ['2026-W27']], [self::CULTIVATION_ASSOCIATED, ['2026-W24', '2026-W27']]],
			tasks: [
				[1, self::SERIES_OTHER, self::CULTIVATION, self::RECOLTE, '2026-W23', NULL, NULL, FALSE, NULL, NULL],
				[2, self::SERIES_OTHER, NULL, self::RECOLTE, '2026-W26', NULL, NULL, FALSE, NULL, NULL],
				[3, self::SERIES_OTHER, self::CULTIVATION, self::RECOLTE, '2026-W26', NULL, NULL, FALSE, NULL, NULL],
				[4, self::SERIES_OTHER, self::CULTIVATION, self::PLANTATION, '2026-W25', NULL, NULL, FALSE, NULL, NULL]
			]
		)], '
			emit(Object.fromEntries([...MapSceneWork.weeks(PLANS.plan, stage, new ScenePlanGeometry(PLANS.plan))].map(([monday, beds]) => [monday, beds.map(({ work, crops }) => [work, crops])])));
		');

		ksort($weeks);

		$this->assertEquals([
			self::W23 => [['harvest', [self::CULTIVATION]]],
			self::W24 => [['harvest', [self::CULTIVATION_ASSOCIATED]]],
			self::W25 => [['plant', NULL]],
			self::W26 => [['harvest', NULL]],
			self::W27 => [['harvest', [self::CULTIVATION, self::CULTIVATION_ASSOCIATED]]]
		], $weeks, 'l\'une, puis l\'autre, aucune pour une plantation, toutes pour une récolte qui n\'en nomme pas, et les deux qui se récoltent ensemble');

	}

	public function testAWeekWithoutAGestureHasNoWork(): void {

		$plan = $this->plan(tasks: [
			[1, self::SERIES, NULL, self::PLANTATION, '2026-W24', NULL, NULL, FALSE, NULL, NULL],
			[2, self::SERIES, NULL, self::IRRIGATION, '2026-W25', NULL, NULL, FALSE, NULL, NULL],
			[3, self::SERIES, NULL, self::PLANTATION, NULL, NULL, NULL, FALSE, NULL, NULL]
		]);

		$this->assertEquals([self::W24], array_keys($this->getWeeks(['plan' => $plan])['plan']), 'ni une irrigation, ni une plantation sans semaine ne donnent de travail');

	}

	/**
	 * Par plan et par lundi, les planches à travailler, `<planche> <travail>`, triées.
	 */
	private function getWeeks(array $plans): array {

		return $this->run($plans, '
			emit(Object.fromEntries(Object.entries(PLANS).map(([name, plan]) => [name, Object.fromEntries([...MapSceneWork.weeks(plan, stage, new ScenePlanGeometry(plan))]
				.sort(([a], [b]) => a.localeCompare(b))
				.map(([monday, beds]) => [monday, beds.map(({ bed, work }) => bed + " " + work).sort()]))])));
		');

	}

	/**
	 * Un plan de deux séries, lu le jour `$today`. `$crops` porte les cultures de la seconde, chacune son identifiant et ses semaines de
	 * récolte prévues.
	 */
	private function plan(array $crops = [[self::CULTIVATION, []]], array $tasks = [], array $harvests = [], string $today = self::TODAY, string $status = 'open'): array {

		[$lng, $lat] = $center = [3.1, 45.6];

		$at = fn(float $x, float $n) => [$lng + $x / (111320 * cos(deg2rad($lat))), $lat + $n / 110540];
		$box = fn(float $x, float $n, float $width, float $height) => [$at($x, $n), $at($x + $width, $n), $at($x + $width, $n + $height), $at($x, $n + $height), $at($x, $n)];
		$plot = fn(int $id, string $mode) => ['id' => $id, 'name' => NULL, 'zone' => $id, 'zoneFill' => TRUE, 'mode' => $mode, 'decorGreenhouse' => 'straight', 'length' => NULL, 'width' => NULL, 'area' => 800, 'coordinates' => NULL];
		$series = fn(int $id, array $crops) => [
			'id' => $id, 'name' => 'Série', 'season' => 2026, 'cycle' => 'annual', 'status' => $status, 'start' => '2026-03-02', 'stop' => '2026-10-25',
			'cultivations' => array_map(fn(array $crop) => ['id' => $crop[0], 'fqn' => 'tomate', 'plant' => 'Tomate', 'color' => '#123456', 'varieties' => [], 'harvested' => NULL, 'harvestWeeksExpected' => $crop[1]], $crops)
		];

		$places = array_merge(...array_map(fn(int $series, array $beds) => array_map(fn(int $bed) => [$bed, $series], $beds), array_keys(self::PLACES), self::PLACES));

		return [
			'version' => MapSetting::SCENE_VERSION, 'structure' => 1, 'name' => 'La plaine', 'season' => 2026, 'center' => $center,
			'zones' => [['id' => 1, 'name' => 'Champ', 'area' => 800, 'coordinates' => $box(-30, -20, 20, 40)], ['id' => 2, 'name' => 'Abri', 'area' => 240, 'coordinates' => $box(10, -20, 8, 30)]],
			'plots' => [$plot(1, Plot::OPEN_FIELD), $plot(2, Plot::GREENHOUSE)],
			'beds' => array_map(fn(int $id) => ['id' => $id, 'name' => (string)$id, 'plot' => ($id === 4) ? 2 : 1, 'zoneFill' => FALSE, 'plotFill' => FALSE, 'length' => 10, 'width' => 80, 'alleyWidth' => 50], [1, 2, 3, 4]),
			'bedsDrawn' => array_map(fn(int $id) => ['bed' => $id, 'plot' => ($id === 4) ? 2 : 1, 'season' => 2026, 'corner' => ($id === 4) ? $at(12, 0) : $at(-28 + $id * 1.5, 0), 'angle' => M_PI / 2], [1, 2, 3, 4]),
			'layers' => [], 'decor' => [], 'buildings' => [], 'objects' => [],
			'decorAdopted' => FALSE, 'decorReach' => ['center' => $center, 'distance' => 5000], 'terrain' => ['grass' => 'tender', 'soil' => 'loam'],
			'places' => array_map(fn(int $index, array $place) => ['id' => $index + 1, 'bed' => $place[0], 'series' => $place[1], 'length' => 10, 'area' => 8], array_keys($places), $places),
			'series' => [$series(self::SERIES, [[11, []]]), $series(self::SERIES_OTHER, $crops)],
			'actions' => [
				['id' => self::RECOLTE, 'fqn' => ACTION_RECOLTE, 'name' => 'Récolte'],
				['id' => self::PLANTATION, 'fqn' => ACTION_PLANTATION, 'name' => 'Plantation'],
				['id' => self::IRRIGATION, 'fqn' => NULL, 'name' => 'Irrigation']
			],
			'columns' => ['tasks' => SceneLib::COLUMNS_TASK, 'harvests' => SceneLib::COLUMNS_HARVEST, 'crew' => SceneLib::COLUMNS_CREW],
			'tasks' => $tasks, 'harvests' => $harvests, 'crew' => [], 'team' => [], 'today' => $today
		];

	}

	/**
	 * Joue un scénario sous node avec `MapSceneWork` chargée comme le navigateur la charge, et rend ce qu'il émet. Le scénario dispose
	 * de `PLANS` et de `stage`, le calendrier des séries.
	 */
	private function run(array $plans, string $scenario): array {

		$script = '
			const directory = '.json_encode(LIME_DIRECTORY).';
			const PLANS = '.json_encode($plans).';
			const emit = value => process.stdout.write(JSON.stringify(value));

			// Les crochets de la cuisson font lire three en module ES, qu\'aucun package.json ne déclare tel
			require("node:module").register("file://" + directory + "/base/scene/bake/resolve.mjs");

			(async () => {
				const { readFileSync } = await import("node:fs");
				const vm = await import("node:vm");
				const stage = (await import("file://" + directory + "/base/scene/static/js/stage.js")).sceneCreateStage();

				const source = ["base/scene/static/js/loader.js", "base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js"].map(file => readFileSync(directory + "/" + file, "utf8")).join("\n");
				const context = vm.createContext({ window: {}, document: { addEventListener: () => {} }, console, clearTimeout, structuredClone });
				const { ScenePlanGeometry, MapSceneWork } = vm.runInContext(source + "\n;({ ScenePlanGeometry, MapSceneWork })", context);

				'.$scenario.'
			})().catch(error => {
				process.stderr.write(String(error.stack));
				process.exit(1);
			});
		';

		return \scene\NodeTest::run($this, $script, 'ce test éprouve le travail de l\'équipe du plan 3D');

	}

}
?>
