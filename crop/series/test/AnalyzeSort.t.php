<?php
namespace series;

/**
 * Les tableaux de l'analyse du temps de travail (`AnalyzeUi`) se trient par chacun de leurs en-têtes. Le relevé porte
 * son temps dans `timeTotal` et l'en-tête envoie `time` : un tri sur une propriété que l'élément n'a pas ne lève rien,
 * il laisse la liste dans l'ordre de la requête.
 *
 * Les relevés sont construits à la main, dans un ordre qui n'est ni celui des temps ni celui des noms.
 *
 * Lancement : dev/test package=series file=AnalyzeSort
 */
class AnalyzeSortTest extends \Test {

	private const array TIMES = ['zzB' => 5.0, 'zzC' => 9.0, 'zzA' => 7.0];

	private \structure\Structure $eStructure;

	public function init(): void {

		$this->eStructure = new \structure\Structure(['id' => 1, 'name' => 'Structure A', 'vignette' => NULL, 'type' => \structure\Structure::PRODUCER]);

		\structure\Structure::setConnected($this->eStructure);

	}

	public function tearDown(): void {

		unset($_GET['sort']);
		\structure\Structure::resetConnected();

	}

	public function testEachHeaderSortsItsTable(): void {

		$tables = [
			'category' => fn(\Collection $cTimesheet) => $this->call('getCategoryTable', $this->eStructure, 2026, NULL, NULL, NULL, $cTimesheet, new \Collection(), FALSE),
			'plant' => fn(\Collection $cTimesheet) => $this->call('getPlantTable', $this->eStructure, 2026, NULL, NULL, $cTimesheet, new \Collection(), FALSE),
			'series' => fn(\Collection $cTimesheet) => $this->call('getSeriesTable', $cTimesheet),
			'action' => fn(\Collection $cTimesheet) => $this->call('getBestActionsTable', $this->eStructure, 2026, NULL, NULL, $cTimesheet, new \Collection(), FALSE),
		];

		foreach($tables as $name => $table) {

			foreach([
				'time' => ['zzB', 'zzA', 'zzC'],
				'time-' => ['zzC', 'zzA', 'zzB'],
				$name => ['zzA', 'zzB', 'zzC'],
				$name.'-' => ['zzC', 'zzB', 'zzA'],
				'' => ['zzC', 'zzA', 'zzB'],
			] as $sort => $expected) {

				$_GET['sort'] = $sort;

				$html = $table($this->createTimesheets());

				$this->assertEquals($expected, $this->getOrder($html), 'tableau '.$name.', tri « '.$sort.' »');

			}

			$this->assertEquals(1, preg_match('/sort=time\b/', $html), 'le tableau '.$name.' propose le tri par temps');

		}

	}

	private function call(string $method, mixed ...$args): string {
		return new \ReflectionMethod(AnalyzeUi::class, $method)->invoke(new AnalyzeUi(), ...$args);
	}

	private function createTimesheets(): \Collection {

		$cTimesheet = new \Collection();
		$id = 0;

		foreach(self::TIMES as $name => $time) {

			$id++;

			$cTimesheet[] = new Timesheet([
				'category' => new \work\Category(['id' => $id, 'name' => $name]),
				'plant' => new \plant\Plant(['id' => $id, 'name' => $name, 'fqn' => NULL, 'vignette' => NULL, 'reference' => new \plant\Plant(), 'color' => '#373737']),
				'series' => new Series(['id' => $id, 'name' => $name, 'structure' => $this->eStructure, 'mode' => Series::OPEN_FIELD, 'season' => 2026, 'area' => NULL, 'areaTarget' => NULL]),
				'action' => new \work\Action(['id' => $id, 'name' => $name]),
				'timeTotal' => $time,
				'timeNoSeries' => 0.0,
			]);

		}

		return $cTimesheet;

	}

	/** Les noms du décor, dans l'ordre des lignes du tableau. */
	private function getOrder(string $html): array {

		$positions = array_map(fn(string $name) => strpos($html, $name), array_combine(array_keys(self::TIMES), array_keys(self::TIMES)));

		if(in_array(FALSE, $positions, TRUE)) {
			return [];
		}

		asort($positions);

		return array_keys($positions);

	}

}
