<?php
namespace planning;

/**
 * La colonne des plateaux du planning PDF de la semaine (`TaskWeekPdfUi::getTaskSeedling()`) divise les plants d'un
 * semis en pépinière par le nombre de mottes du plateau. Elle divisait par la routine de tout matériel de
 * l'intervention : un pulvérisateur, dont la routine porte une contenance et non un nombre de mottes, faisait lever
 * `DivisionByZeroError` sur tout le PDF. `TaskWeekLib` et `series\TaskUi` ne retiennent que les plateaux.
 *
 * Éléments construits à la main, sans base : le rendu ne lit rien d'autre que ce qu'on lui passe.
 *
 * Lancement : dev/test package=planning file=TaskWeekPdfTray
 */
class TaskWeekPdfTrayTest extends \Test {

	public function testSprayerOnNurseryTaskIsNotATray(): void {

		$h = $this->getTaskSeedling(new \Collection([
			new \work\Tool([
				'routineName' => 'sprayer',
				'routineValue' => ['capacity' => 15.0],
			]),
			new \work\Tool([
				'routineName' => 'tray',
				'routineValue' => ['value' => 40],
			]),
		]));

		$this->assertTrue(str_contains($h, '<div>2.5</div>'), 'le plateau de 40 mottes compte 2,5 plateaux pour 100 plants, le pulvérisateur rien');

	}

	private function getTaskSeedling(\Collection $cTool): string {

		$eTask = new \series\Task([
			'series' => new \series\Series([
				'use' => \series\Series::BED,
				'length' => 10,
				'lengthTarget' => NULL,
				'area' => NULL,
				'areaTarget' => NULL,
			]),
			'action' => new \work\Action(['fqn' => ACTION_SEMIS_PEPINIERE]),
			'cTool?' => fn() => $cTool,
			'cCultivation' => new \Collection([
				new \series\Cultivation([
					'seedling' => \series\Cultivation::YOUNG_PLANT,
					'cSlice' => new \Collection([
						new \series\Slice([
							'variety' => new \plant\Variety(),
							'area' => 0,
							'youngPlants' => 100,
							'seeds' => 0,
						]),
					]),
				]),
			]),
		]);

		return new \ReflectionMethod(TaskWeekPdfUi::class, 'getTaskSeedling')->invoke(new TaskWeekPdfUi(), $eTask);

	}

}
?>
