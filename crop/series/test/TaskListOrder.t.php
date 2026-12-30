<?php
namespace series;

/**
 * L'ordre de la liste des interventions (`TaskLib::getByStructure()`) : les interventions à faire par semaine prévue, celles
 * qui n'en ont pas à leur suite, puis les faites par la date que la liste montre (`AnalyzeUi::getTasks()`), la plus récente
 * en premier. Cette date est la fin du temps passé, sinon le jour où l'intervention est faite, sinon le lundi de sa semaine.
 *
 * Chaque intervention du décor est enregistrée après celle qui la précède dans la liste, et dans les jours où les autres
 * sont faites : un tri qui relirait la date d'enregistrement rendrait l'ordre inverse, ou mêlerait une intervention à faire
 * aux faites.
 *
 * Lancement : dev/test package=series file=TaskListOrder
 */
class TaskListOrderTest extends SeriesFixtureTest {

	public function testTheListFollowsTheDatesItShows(): void {

		if(($this->requireMember() and $this->requireAction(ACTION_PLANTATION)) === FALSE) {
			return;
		}

		$this->setClock('2026-04-15 08:00:00');

		$tasks = [
			'planifiée en semaine 20' => $this->createTask(week: '2026-W20'),
			'planifiée en semaine 18' => $this->createTask(week: '2026-W18'),
			'à planifier' => $this->createTask(),
			'un temps passé du 4 au 10 mars' => $this->createTask(status: Task::DONE, week: '2026-W10', date: '2026-03-04'),
			'faite le 5 mars' => $this->createTask(status: Task::DONE, week: '2026-W10', date: '2026-03-05'),
			'faite en semaine 10, dont le lundi est le 2 mars' => $this->createTask(status: Task::DONE, week: '2026-W10'),
			'faite le 1er mars' => $this->createTask(status: Task::DONE, week: '2026-W09', date: '2026-03-01'),
		];

		$this->createTimesheet($tasks['un temps passé du 4 au 10 mars'], 1.0, '2026-03-04');
		$this->createTimesheet($tasks['un temps passé du 4 au 10 mars'], 2.0, '2026-03-10');

		$this->setSaved($tasks);

		$this->assertEquals(array_keys($tasks), $this->getOrder($tasks, new \user\User()));
		$this->assertEquals(['un temps passé du 4 au 10 mars'], $this->getOrder($tasks, $this->getMember()), 'la liste d\'une personne, jointe à son temps');

	}

	/** Deux interventions à faire la même semaine : la dernière enregistrée vient en premier, même créée avant l'autre. */
	public function testTheSameWeekStartsWithTheLastSaved(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$this->setClock('2026-04-15 08:00:00');

		$tasks = [
			'créée la première, enregistrée la dernière' => $this->createTask(week: '2026-W18'),
			'créée la dernière, enregistrée la première' => $this->createTask(week: '2026-W18'),
		];

		$this->setSaved(array_reverse($tasks));

		$this->assertEquals(array_keys($tasks), $this->getOrder($tasks, new \user\User()));

	}

	/** Deux interventions du même jour gardent leur rang d'une page à l'autre : la dernière créée vient en premier. */
	public function testTheSameDayKeepsOneOrder(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$this->setClock('2026-04-15 08:00:00');

		$tasks = array_reverse([
			'la première créée' => $this->createTask(status: Task::DONE, week: '2026-W10', date: '2026-03-05'),
			'la deuxième' => $this->createTask(status: Task::DONE, week: '2026-W10', date: '2026-03-05'),
			'la troisième' => $this->createTask(status: Task::DONE, week: '2026-W10', date: '2026-03-05'),
		]);

		$this->setSaved($tasks);

		$this->assertEquals(array_keys($tasks), $this->getOrder($tasks, new \user\User()));

	}

	/** Enregistre les interventions l'une après l'autre, un jour entre deux, dans l'ordre donné. */
	private function setSaved(array $tasks): void {

		$day = 0;

		foreach($tasks as $eTask) {

			$day++;

			// Sans Lib : l'heure d'enregistrement est celle du serveur, que l'horloge du test ne règle pas
			Task::model()
				->whereId($eTask['id'])
				->update(['updatedAt' => '2026-03-0'.$day.' 08:00:00']);

		}

	}

	/** Les noms des interventions dans l'ordre de la première page, lue comme la page la lit et réduite à la série du décor. */
	private function getOrder(array $tasks, \user\User $eUser): array {

		[$cTask] = TaskLib::getByStructure($this->eStructure, 0, new \Search(['series' => $this->getSeries(), 'user' => $eUser]));

		$names = array_column(array_map(fn(string $name, Task $eTask) => [$eTask['id'], $name], array_keys($tasks), $tasks), 1, 0);

		return array_values(array_map(fn(int $id) => $names[$id], $cTask->getIds()));

	}

}
