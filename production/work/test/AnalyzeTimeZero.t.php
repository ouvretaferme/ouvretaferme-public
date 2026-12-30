<?php
namespace work;

/**
 * L'analyse du temps de travail d'une action (`work/action:analyzeTime`) rapporte le temps de chaque méthode au
 * total des mois. Un temps saisi puis ramené à 0 h reste en ligne : la méthode de l'intervention entrait dans la
 * table avec un total des mois nul, et la page levait `DivisionByZeroError`. Les lignes à 0 h ne comptent plus.
 *
 * L'année 2090 ne porte aucun autre temps de l'action dans la structure du décor.
 * Décor : `SeriesFixtureTest`, dans la transaction de la méthode.
 *
 * Lancement : dev/test package=work file=AnalyzeTimeZero
 */
class AnalyzeTimeZeroTest extends \series\SeriesFixtureTest {

	const YEAR = 2090;

	public function testZeroTimeIsNotAnalyzed(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eTask = $this->createTask();

		$eMethod = new Method([
			'structure' => $this->eStructure,
			'action' => $eTask['action'],
			'name' => 'Binette '.uniqid(),
		]);

		MethodLib::create($eMethod);

		// Sans `build()`, qui vérifierait que la méthode est celle de l'action : le décor la crée sur cette action
		\series\Task::model()->update($eTask, ['methods' => [$eMethod['id']]]);

		$this->createTimesheet($eTask, 0.0, self::YEAR.'-06-10');

		$cMethod = AnalyzeLib::getActionMethods($eTask['action'], $eTask['category'], self::YEAR);
		[$cTimesheetMonth] = AnalyzeLib::getActionMonths($eTask['action'], $eTask['category'], self::YEAR);

		$this->assertTrue($cMethod->empty(), 'une méthode dont le temps est nul n\'entre pas dans l\'analyse');
		$this->assertTrue($cTimesheetMonth->empty(), 'un mois dont le temps est nul n\'entre pas dans l\'analyse');

	}

}
?>
