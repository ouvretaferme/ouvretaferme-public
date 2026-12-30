<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Les interventions retardées dans l'export PDF du planning hebdomadaire.
 *
 * L'écran du planning affiche quatre sections : todo, delayed, unplanned, done. L'export PDF
 * n'en préparait qu'une, celle de la semaine (TaskLib::getForExport()), et les interventions
 * retardées disparaissaient donc du papier alors qu'elles sont ce que la semaine doit rattraper.
 *
 * TaskLib::getForExportDelayed() prépare les retardées exactement comme getForExport() prépare
 * la semaine : même remplissage (fillForWeek), même indexation par action, pour que
 * \planning\TaskWeekPdfUi::getDelayed() puisse les rendre comme la semaine.
 *
 * L'intervention en retard est celle du décor (`SeriesFixtureTest`), à faire deux semaines avant
 * la semaine de référence, posée dans la transaction de la méthode : le test cherchait avant cela la
 * structure de la base qui portait un retard, et la trouvait ou non selon le rechargement.
 *
 * Les actions principales se posent comme le fait la page du PDF (`work/page/planning.p.php`,
 * `getWeeklyPdf`) : `ActionLib::saveMain()` avant toute lecture, sans quoi `CropUi::start()` reçoit
 * une collection absente au rendu d'une intervention de série.
 *
 * Lancement : dev/test package=series file=PlanningDelayed
 */
class PlanningDelayedTest extends SeriesFixtureTest {

	use \structure\PageReplayFixture;

	/** Deux semaines de retard : dans la fenêtre de rattrapage quelle que soit sa valeur, `planningDelayedMax` se comptant en mois. */
	const DELAY_DAYS = 14;

	/** Le PDF de la semaine rend les interventions pour l'export (`TaskWeekPdfUi::__construct()`), et ce réglage vaut pour tout le processus. */
	public function tearDown(): void {

		parent::tearDown();

		TaskUi::setExport(FALSE);

	}

	private function getWeek(): string {

		return \Clock::week();

	}

	private function getWeekDelayed(): string {

		return toWeek(strtotime('NOW - '.self::DELAY_DAYS.' DAY'));

	}

	/** Les actions de la structure, indexées par identifiant, et retenues comme actions principales, comme le fait la page. */
	private function getActions(): \Collection {

		return $this->once('actions', function() {

			$cAction = \work\ActionLib::getByStructure($this->eStructure, index: 'id');

			\work\ActionLib::saveMain($this->eStructure, $cAction);

			return $cAction;

		});

	}

	private function createTaskDelayed(): Task {

		return $this->createTask($this->getCultivation(), ACTION_PLANTATION, Task::TODO, $this->getWeekDelayed());

	}

	private function requireDecor(): bool {

		return ($this->requireMember() and $this->requireAction(ACTION_PLANTATION));

	}

	public function testDelayedTasksAreCollectedForTheExport(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eTask = $this->createTaskDelayed();

		$ccDelayed = TaskLib::getForExportDelayed($this->eStructure, $this->getWeek(), $this->getActions());

		$this->assertTrue($ccDelayed->offsetExists($eTask['action']['id']), 'les retardées sont indexées par action');
		$this->assertTrue(in_array($eTask['id'], $ccDelayed[$eTask['action']['id']]->getIds()), 'l\'intervention à faire deux semaines avant la référence est retardée');

	}

	public function testAFutureWeekHasNoDelay(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->createTaskDelayed();

		$ccDelayed = TaskLib::getForExportDelayed($this->eStructure, toWeek(strtotime('NOW + 7 DAY')), $this->getActions());

		$this->assertEquals(0, $ccDelayed->count(), 'une semaine dans le futur ne rattrape rien');

	}

	public function testTheDelayedTaskIsOnThePaper(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eTask = $this->createTaskDelayed();

		$ccDelayed = TaskLib::getForExportDelayed($this->eStructure, $this->getWeek(), $this->getActions());

		$h = new \planning\TaskWeekPdfUi()->getDelayed($this->eStructure, $this->getWeek(), $ccDelayed);

		$this->assertTrue(str_contains($h, encode($eTask['plant']['name'])), 'l\'espèce de l\'intervention retardée est sur le papier');

	}

	public function testAnEmptyCollectionRendersNothing(): void {

		$h = new \planning\TaskWeekPdfUi()->getDelayed($this->eStructure, $this->getWeek(), new \Collection());

		$this->assertEquals('', $h, 'sans retard, pas de titre orphelin sur le PDF');

	}

	/** Une adresse sans semaine, ou dont la semaine n'existe pas, ouvre la semaine en cours, comme les écrans du planning. */
	public function testMissingWeekIsTheCurrentOne(): void {

		foreach([[], ['week' => ''], ['week' => '2027-W53']] as $input) {

			$url = \Lime::signRemote('selling', '/work/planning:getWeeklyPdf?'.http_build_query(['id' => $this->eStructure['id']] + $input));
			parse_str(parse_url($url, PHP_URL_QUERY), $signed);

			$thrown = $this->replayPage('work/planning', 'getWeeklyPdf', 'GET', new \user\User(), $signed, server: ['REQUEST_URI' => $url]);

			$this->assertTrue($thrown instanceof \ViewAction, json_encode($input).' : '.$this->describeThrown($thrown));

			if($thrown instanceof \ViewAction) {
				$this->assertEquals($this->getWeek(), new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown)->week, json_encode($input).' : la semaine en cours');
			}

		}

	}

}
?>
