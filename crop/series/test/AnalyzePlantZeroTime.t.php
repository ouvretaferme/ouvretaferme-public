<?php
namespace series;

/**
 * L'analyse du temps d'une espèce (`/plant/plant:analyzeTime`) ne compte pas une saisie ramenée à 0 h.
 *
 * Une saisie corrigée à 0 h reste en base (`TimesheetLib::create()` arrondit à zéro l'écart qui l'y amène), et les
 * tableaux de l'espèce divisent chaque temps par la somme de ceux de l'année : une espèce dont l'année ne porte que
 * des temps nuls faisait tomber la page sur `0 / 0`. Les requêtes de l'espèce écartent les temps nuls, comme celles
 * de la structure.
 *
 * Lancement : dev/test package=series file=AnalyzePlantZeroTime
 */
class AnalyzePlantZeroTimeTest extends SeriesFixtureTest {

	public function testZeroTimeIsNotCounted(): void {

		if(($this->requireMember() and $this->requireAction(ACTION_PLANTATION)) === FALSE) {
			return;
		}

		$ePlant = $this->getPlant();
		$eTask = $this->createTask(status: Task::DONE);

		$this->createTimesheet($eTask, 0.0);

		$year = \Clock::year();

		[$cTimesheetByAction, $cTimesheetByUser] = AnalyzeLib::getActionTimesheetByPlant($ePlant, $year);

		$this->assertEquals(0, $cTimesheetByAction->count(), 'aucune intervention à 0 h par action');
		$this->assertEquals(0, $cTimesheetByUser->count(), 'aucun temps à 0 h par personne');

		$cCultivation = AnalyzeLib::getPlantCultivations($ePlant, $year);

		$this->assertEquals(0, AnalyzeLib::getPlantMonths($ePlant, $cCultivation, $year)->count(), 'aucun mois à 0 h');
		$this->assertEquals(0, AnalyzeLib::getPlantWeeks($ePlant, $cCultivation, $year)->count(), 'aucune semaine à 0 h');

		// La page entière, telle que la vue la compose : elle se rend sans division par zéro
		$cPlantMonth = AnalyzeLib::getPlantMonths($ePlant, $cCultivation, $year);
		$cPlantWeek = AnalyzeLib::getPlantWeeks($ePlant, $cCultivation, $year);

		new AnalyzeUi()->getPlantTime($ePlant, $year, AnalyzeLib::getPlantTimesheet($ePlant, $year), $cTimesheetByAction, $cTimesheetByUser, $cPlantMonth, new \Collection(), $cPlantWeek, new \Collection());

		$this->assertTrue(TRUE, 'la page de l\'espèce se rend');

	}

	/** Un temps non nul reste compté à côté d'un temps nul. */
	public function testPositiveTimeIsCounted(): void {

		if(($this->requireMember() and $this->requireAction(ACTION_PLANTATION)) === FALSE) {
			return;
		}

		$ePlant = $this->getPlant();
		$eTask = $this->createTask(status: Task::DONE);

		$this->createTimesheet($eTask, 0.0);
		$this->createTimesheet($this->createTask(status: Task::DONE), 2.0);

		$year = \Clock::year();

		[$cTimesheetByAction] = AnalyzeLib::getActionTimesheetByPlant($ePlant, $year);

		$this->assertEquals(2.0, (float)$cTimesheetByAction->sum('timeTotal'), 'le temps de 2 h est compté');

	}

	/**
	 * Le temps passé sur une série de deux espèces sans en nommer une se partage entre elles : le mois le compte comme
	 * l'année, une seule fois.
	 */
	public function testSharedTimeIsCountedByMonth(): void {

		if(($this->requireMember() and $this->requireAction(ACTION_PLANTATION)) === FALSE) {
			return;
		}

		$eSeries = $this->createSeries('Série de deux espèces');
		$eCultivation = $this->createCultivation($eSeries, $this->getPlant());
		$this->createCultivation($eSeries, $this->createPlant());

		$this->assertEquals(2, (int)Series::model()->whereId($eSeries)->getValue('plants'), 'témoin : la série porte deux espèces');

		$this->createTimesheet($this->createTask($eCultivation, status: Task::DONE), 1.0);

		$eTimesheet = $this->createTimesheet($this->createTask($eCultivation, status: Task::DONE), 4.0);

		// Hors build() : l'intervention posée sur la série entière, sans espèce ni mise en culture
		$shared = ['cultivation' => new Cultivation(), 'plant' => new \plant\Plant()];
		Task::model()->update($eTimesheet['task'], $shared);
		Timesheet::model()->update($eTimesheet, $shared);

		$plant = $this->getPlant()['id'];

		$eTimesheetYear = AnalyzeLib::getPlantsTimesheet($this->eStructure, \Clock::year(), NULL, NULL)->find(fn(Timesheet $e) => $e['plant']['id'] === $plant)->first();
		$eTimesheetMonth = AnalyzeLib::getMonthlyPlantsTimesheet($this->eStructure, \Clock::year())[$plant][(int)date('n', \Clock::machine())];

		$this->assertEquals(3.0, $eTimesheetYear['timeTotal'], 'l\'année compte 1 h propre et la moitié des 4 h partagées');
		$this->assertEquals(3.0, $eTimesheetMonth['timeTotal'], 'le mois compte la même chose');

	}

	/** Les personnes se rangent par leur temps, la plus longue en tête : les colonnes nominatives ne montrent que les premières. */
	public function testPeopleAreSortedByTime(): void {

		if(($this->requireMember() and $this->requireAction(ACTION_PLANTATION) and $this->requireAction(ACTION_RECOLTE)) === FALSE) {
			return;
		}

		$ePlant = $this->getPlant();
		$year = \Clock::year();

		$users = \structure\Member::model()
			->select(['user'])
			->whereStructure($this->eStructure)
			->whereUser('!=', NULL)
			->getColumn('user')
			->getIds();

		if($this->assertDecorPresent(count($users) >= 2, 'deux membres dans la structure du décor') === FALSE) {
			return;
		}

		// La première personne a la plus longue intervention, la seconde le plus grand total sur deux actions
		foreach([
			[ACTION_PLANTATION, $users[0], 3.0],
			[ACTION_PLANTATION, $users[1], 2.0],
			[ACTION_RECOLTE, $users[1], 2.0],
		] as [$action, $user, $time]) {

			$eTimesheet = $this->createTimesheet($this->createTask(actionFqn: $action, status: Task::DONE), $time);

			Timesheet::model()->update($eTimesheet, ['user' => new \user\User(['id' => $user])]);

		}

		[, $cTimesheetByUser] = AnalyzeLib::getActionTimesheetByPlant($ePlant, $year);

		$times = [];

		foreach($cTimesheetByUser as $eTimesheet) {
			$times[] = (float)$eTimesheet['timeTotal'];
		}

		$this->assertEquals([4.0, 3.0], $times, 'les personnes ne sont pas rangées par leur temps');

	}

}
?>
