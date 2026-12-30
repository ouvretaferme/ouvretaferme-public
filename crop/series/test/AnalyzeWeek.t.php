<?php
namespace series;

/**
 * L'analyse du temps de travail par semaine (`AnalyzeLib`) et la liste d'interventions qu'elle ouvre
 * (`TaskLib::getByStructure()`). Une semaine va du lundi au dimanche et appartient à l'année de son jeudi : la 53e de
 * 2026 se lit du 28 décembre au 3 janvier, sans se couper au changement d'année.
 *
 * Lancement : dev/test package=series file=AnalyzeWeek
 */
class AnalyzeWeekTest extends SeriesFixtureTest {

	/** Le temps de chaque jour dans sa semaine, et la 53e colonne au graphique. */
	public function testWeeksAreWhole(): void {

		$eUser = $this->createUser();

		$getWeeks = fn(int $year) => AnalyzeLib::getStructureWeeks($this->eStructure, $year)->getColumn('timeTotal', 'week');

		[$before2026, $before2027] = [$getWeeks(2026), $getWeeks(2027)];

		$this->createDays($eUser, ['2025-12-29' => 1.0, '2026-12-27' => 2.0, '2026-12-28' => 3.0, '2027-01-03' => 4.0, '2027-01-04' => 5.0]);

		[$after2026, $after2027] = [$getWeeks(2026), $getWeeks(2027)];

		$getAdded = fn(array $after, array $before, int $week) => round(($after[$week] ?? 0.0) - ($before[$week] ?? 0.0), 2);

		$this->assertEquals(1.0, $getAdded($after2026, $before2026, 1), 'la première semaine de 2026 commence le 29 décembre 2025');
		$this->assertEquals(2.0, $getAdded($after2026, $before2026, 52));
		$this->assertEquals(7.0, $getAdded($after2026, $before2026, 53), 'la 53e semaine finit le 3 janvier 2027');
		$this->assertEquals(5.0, $getAdded($after2027, $before2027, 1), 'la première semaine de 2027 commence le 4 janvier');
		$this->assertEquals(15.0, round(array_sum($after2026) + array_sum($after2027) - array_sum($before2026) - array_sum($before2027), 2), 'chaque jour compte une fois');

		$html = html_entity_decode(new AnalyzeUi()->getPeriodWeekChart(AnalyzeLib::getStructureWeeks($this->eStructure, 2026), 2026, new \Collection(), 2025));

		$this->assertTrue(str_contains($html, ',51,52,53]'), 'le graphique de 2026 a une 53e semaine');

	}

	/** Le filtre par semaine lit la semaine entière, et l'année sans semaine reste celle du calendrier. */
	public function testFilterReadsTheWholeWeek(): void {

		$eUser = $this->createUser();

		$before = AnalyzeLib::getGlobalWorkingTime($this->eStructure, 2026, NULL, '2026-W53') ?? 0.0;
		$beforeYear = AnalyzeLib::getGlobalWorkingTime($this->eStructure, 2026, NULL, NULL) ?? 0.0;

		$this->createDays($eUser, ['2026-12-27' => 2.0, '2026-12-28' => 3.0, '2027-01-03' => 4.0, '2027-01-04' => 5.0]);

		$this->assertEquals(7.0, round(AnalyzeLib::getGlobalWorkingTime($this->eStructure, 2026, NULL, '2026-W53') - $before, 2));
		$this->assertEquals(5.0, round(AnalyzeLib::getGlobalWorkingTime($this->eStructure, 2026, NULL, NULL) - $beforeYear, 2), 'l\'année s\'arrête au 31 décembre');

	}

	/** Une intervention dont le temps est noté le 2 janvier est de la 53e semaine, dans l'analyse comme dans la liste. */
	public function testTasksOfTheLastWeek(): void {

		if(($this->requireMember() and $this->requireAction(ACTION_PLANTATION)) === FALSE) {
			return;
		}

		$this->setClock('2027-01-12 08:00:00');

		$eTaskLast = $this->createTask(status: Task::DONE, week: '2026-W53');
		$this->createTimesheet($eTaskLast, 2.0, '2027-01-02');

		$eTaskLong = $this->createTask(status: Task::DONE, week: '2026-W53');
		$this->createTimesheet($eTaskLong, 1.0, '2026-12-22');
		$this->createTimesheet($eTaskLong, 1.0, '2026-12-30');

		$eTaskNext = $this->createTask(status: Task::DONE, week: '2027-W01');
		$this->createTimesheet($eTaskNext, 2.0, '2027-01-04');

		$getTasks = function(int $year, string $week) use($eTaskLast, $eTaskLong, $eTaskNext): array {

			[$cTask] = TaskLib::getByStructure($this->eStructure, search: new \Search(['year' => $year, 'week' => $week, 'status' => Task::DONE, 'user' => new \user\User()]));

			return array_values(array_intersect([$eTaskLast['id'], $eTaskLong['id'], $eTaskNext['id']], $cTask->getIds()));

		};

		$this->assertEquals([$eTaskLast['id'], $eTaskLong['id']], $getTasks(2026, '2026-W53'), 'le 2 janvier, et une intervention commencée la semaine d\'avant');
		$this->assertEquals([$eTaskLong['id']], $getTasks(2026, '2026-W52'));
		$this->assertEquals([$eTaskNext['id']], $getTasks(2027, '2027-W01'));

		$time = AnalyzeLib::getActionTimesheet($this->eStructure, 2026, NULL, '2026-W53')->sum('timeTotal');

		$this->assertTrue($time >= 3.0, 'l\'analyse compte le temps du 2 janvier dans la 53e semaine');

		$eTaskLast = Task::model()
			->select(['action' => ['id'], 'category' => \work\Category::getSelection()])
			->whereId($eTaskLast['id'])
			->get();

		$getWeeks = fn(int $year) => \work\AnalyzeLib::getActionWeeks($eTaskLast['action'], $eTaskLast['category'], $year)[0]->getColumn('timeTotal', 'week');

		$this->assertTrue(($getWeeks(2026)[53] ?? 0.0) >= 3.0, 'la fiche de l\'intervention aussi');
		$this->assertTrue(($getWeeks(2027)[1] ?? 0.0) >= 2.0, 'et le 4 janvier reste à 2027');

	}

	/** La répartition des semaines d'une année passée la couvre en entier, et ne compte sans temps que des semaines de présence. */
	public function testWeeklyDistribution(): void {

		$this->setClock('2027-01-12 08:00:00');

		$eUser = $this->createUser();

		// Deux périodes : dix semaines au printemps, puis depuis le 30 novembre, le lundi de la semaine 49
		$this->createPresence($eUser, '2026-03-02', '2026-05-10');
		$this->createPresence($eUser, '2026-11-30', NULL);

		$this->createDays($eUser, ['2026-03-03' => 8.0, '2026-12-28' => 9.0, '2026-12-29' => 9.0, '2027-01-02' => 9.0]);

		$distribution = AnalyzeLib::getWeeklyWorkingTime($this->eStructure, 2026)[$eUser['id']];

		$this->assertEquals(1, $distribution[10] ?? 0, 'une semaine à 8 h');
		$this->assertEquals(1, $distribution[40] ?? 0, 'la 53e semaine et ses 27 h, 2 janvier compris');
		$this->assertEquals(13, $distribution[0], 'neuf semaines au printemps et quatre en décembre sans aucun temps');

		$this->setClock('2027-01-20 08:00:00');

		$this->assertEquals([0 => 2], AnalyzeLib::getWeeklyWorkingTime($this->eStructure, 2027)[$eUser['id']], 'la semaine en cours n\'est pas finie');

	}

	private function createUser(): \user\User {

		$eUser = new \user\User([
			'firstName' => 'Semaine',
			'lastName' => 'Test',
			'email' => 'series-week-'.uniqid().'@example.org',
			'visibility' => \user\User::PRIVATE,
			'roleCustomer' => FALSE,
			'roleProducer' => TRUE,
			'roleConsultant' => FALSE,
			'roleTeacher' => FALSE
		]);

		// Hors build() : le domaine réservé et uniqid() assurent ce que build() vérifierait de l'adresse
		\hr\TeammateLib::create(new \hr\Teammate(['structure' => $this->eStructure, 'user' => $eUser]));

		return $eUser;

	}

	private function createPresence(\user\User $eUser, string $from, ?string $to): void {

		// Hors build() : les périodes du test ne se chevauchent pas, ce que l'étape `to.present` vérifierait
		\hr\PresenceLib::create(new \hr\Presence([
			'structure' => $this->eStructure,
			'user' => $eUser,
			'from' => $from,
			'to' => $to,
			'eContract' => new \hr\Contract([
				'type' => \hr\Contract::CDI,
				'weeklyHours' => 35.0,
				'annualHours' => NULL,
				'hoursPeriod' => \hr\Contract::WEEK,
				'days' => new \Set(\hr\Contract::MONDAY | \hr\Contract::TUESDAY),
				'hasVariableDays' => FALSE
			])
		]));

	}

	private function createDays(\user\User $eUser, array $days): void {

		foreach($days as $date => $time) {

			// Hors build() : la date se place par rapport au 1er janvier du test, ce que `date.check` jugerait contre l'horloge
			\hr\WorkingTimeLib::create(new \hr\WorkingTime([
				'structure' => $this->eStructure,
				'user' => $eUser,
				'date' => $date,
				'time' => $time
			]));

		}

	}

}
