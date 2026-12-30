<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * La semaine que l'adresse du temps de travail (`/ferme/{id}/analyses/planning`) donne à lire : une semaine borne la page
 * et passe dans ses liens, tout autre texte est écarté à la lecture. La page montre alors l'année et n'écrit ce texte dans
 * aucun lien.
 *
 * Lancement : dev/test package=series file=AnalyzeWeekAddress
 */
class AnalyzeWeekAddressTest extends SeriesFixtureTest {

	use \structure\PageReplayFixture;

	const TEXT = 'zz"><i>semaine</i>';

	public function testWeek(): void {

		$date = $this->prepareTimesheet();

		if($date === NULL) {
			return;
		}

		$week = toWeek($date);

		$h = $this->render($date, $week);

		$this->assertTrue(str_contains($h, '/series/analyze:tasks?'), 'le temps de la semaine est au tableau');
		$this->assertTrue(str_contains($h, '&week='.$week.'"'), 'ses liens gardent la semaine');

	}

	public function testText(): void {

		$date = $this->prepareTimesheet();

		if($date === NULL) {
			return;
		}

		$h = $this->render($date, self::TEXT);

		$this->assertTrue(str_contains($h, '/series/analyze:tasks?'), 'le temps de l\'année est au tableau');
		$this->assertFalse(str_contains($h, '<i>semaine</i>'), 'le texte ne sort pas en balise');
		$this->assertFalse(str_contains($h, '&week='), 'ni dans un lien');

	}

	/** Une heure de plantation faite, et sa date, ou NULL quand le décor manque. */
	private function prepareTimesheet(): ?string {

		if($this->requireMember() === FALSE or $this->requireAction(ACTION_PLANTATION) === FALSE) {
			return NULL;
		}

		$this->enableHr();

		// En juin : la semaine d'un premier janvier est celle de l'année d'avant, que l'année demandée ne montre pas
		$date = (\Clock::year() - 1).'-06-10';

		$eTask = $this->createTask($this->createCultivation($this->createSeries()), status: Task::DONE, week: toWeek($date), date: $date);
		$this->createTimesheet($eTask, 1.0, $date);

		return $date;

	}

	private function render(string $date, string $week): string {

		$input = ['id' => (string)$this->eStructure['id'], 'year' => substr($date, 0, 4), 'category' => \structure\Member::TIME, 'week' => $week];

		$action = $this->replayPage('series/index', '/ferme/{id}/analyses/planning/{year}/{category}', 'GET', $this->getMember(), $input);

		if($action instanceof \ViewAction === FALSE) {
			$this->assertTrue(FALSE, 'la page du temps de travail répond ('.$this->describeThrown($action).')');
			return '';
		}

		return $this->renderReplayed($action, 'series/index', 'analyzeWorkingTime');

	}

}
?>
