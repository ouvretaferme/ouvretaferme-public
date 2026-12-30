<?php
namespace series;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * L'analyse du temps de travail au téléphone : chaque rang des quatre listes et des panneaux d'une espèce et d'une
 * intervention garde son temps et laisse sa part à l'anneau ; un rang d'une liste mène où menaient ses boutons ; deux
 * interventions du même nom se distinguent par leur catégorie, deux séries du même nom par leur saison ou leur surface ; le
 * temps de chaque personne se lit sous une tête qui la nomme une fois, et le rang d'une intervention porte le jour où elle
 * est faite et ouvre un menu. Le nom d'une part d'un anneau y arrive tel qu'il est saisi.
 *
 * Un cas ne lit que ce que le téléphone montre (`PhoneFixture`), sauf ce que le bureau garde, lu sur la page servie. Le
 * rendu à 360 px et la largeur de la productivité se jugent dans Chrome. Les temps et les interventions sont écrits à la
 * main ; les droits se lisent sur F1, sous deux comptes du décor.
 *
 * Lancement : dev/test package=series file=PhoneAnalyze
 */
class PhoneAnalyzeTest extends \Test {

	use \main\PhoneFixture;

	/** Alice administre F1, David la consulte sans rien y écrire. */
	private const string ADMIN = 'decor.f1.admin@example.org';
	private const string READER = 'decor.f1.observateur@example.org';

	private \user\User $eUserInitial;
	private \structure\Structure $eStructure;

	public function init(): void {
		$this->eUserInitial = \user\ConnectionLib::getOnline();
	}

	/** Le PDF de la semaine règle `TaskUi` pour tout le processus : après lui, chaque intervention écrirait aussi son espèce. */
	public function setUp(): void {
		$this->connect(self::ADMIN);
		TaskUi::setExport(FALSE);
	}

	public function tearDown(): void {
		\user\ConnectionLib::setOnline($this->eUserInitial);
		\structure\Structure::resetConnected();
		\work\WorkSetting::forgetMainActions();
	}

	/**
	 * Chaque rang garde son nom, son temps et ce qui le distingue, et ouvre un menu à son nom : ses interventions, puis le
	 * détail de son temps. Deux interventions du même nom n'ont ni la même catégorie, ni les mêmes adresses.
	 */
	public function testEachRowOpensItsOwnTime(): void {

		$url = fn(string $filter) => '/series/analyze:tasks?id='.$this->eStructure['id'].'&status=done'.$filter.'&year=2026';
		$analyze = fn(string $path, string $filter) => $path.':analyzeTime?structure='.$this->eStructure['id'].$filter.'&year=2026';

		$getMenu = fn(string $name, string $tasks, string $time) => [$name, ['Voir les interventions' => $tasks, 'Voir le détail du temps' => $time]];
		$total = ['', []];

		$this->assertEquals([
			[['Tomate <b>', '6h00', '2h00'], $getMenu('Tomate <b>', $url('&plant=11'), $analyze('/plant/plant', '&id=11'))],
			[['Ail', '2h00'], $getMenu('Ail', $url('&plant=12'), $analyze('/plant/plant', '&id=12'))],
			[['Total', '8h00'], $total],
		], $this->getTimeRows($this->getPlantsHtml()), 'par espèce');

		$this->assertEquals([
			[['Autre intervention', 'Culture', '9h00'], $getMenu('Autre intervention', $url('&action=21&category=31'), $analyze('/work/action', '&action=21&category=31'))],
			[['Autre intervention', 'Commercialisation <b>', '6h00'], $getMenu('Autre intervention', $url('&action=21&category=32'), $analyze('/work/action', '&action=21&category=32'))],
			[['Récolte', '3h00'], $getMenu('Récolte', $url('&action=22&category=31'), $analyze('/work/action', '&action=22&category=31'))],
			[['Total', '18h00'], $total],
		], $this->getTimeRows($this->getActionsHtml()), 'par intervention');

		$this->assertEquals([
			[['Culture', '6h00'], $getMenu('Culture', $url('&category=31'), $analyze('/work/action', '&category=31'))],
			[['Commercialisation <b>', '3h00'], $getMenu('Commercialisation <b>', $url('&category=32'), $analyze('/work/action', '&category=32'))],
			[['Temps mort', '1h00'], $total],
			[['Total', '10h00'], $total],
		], $this->getTimeRows($this->getCategoriesHtml()), 'par catégorie');

	}

	/**
	 * La catégorie ne se lit que sous un nom que plusieurs catégories se partagent : ailleurs, elle redirait la même sous
	 * presque chaque rang. Le bureau garde sa colonne.
	 */
	public function testACategoryIsReadUnderASharedNameOnly(): void {

		$eCategoryCulture = $this->getCategory(31, 'Culture');
		$eCategoryAdministration = $this->getCategory(33, 'Administration');

		$getTimesheet = fn(int $id, string $name, \work\Category $eCategory, float $time) => new Timesheet([
			'action' => new \work\Action(['id' => $id, 'name' => $name]),
			'category' => $eCategory,
			'timeTotal' => $time,
		]);

		$html = $this->call('getBestActionsTable', $this->eStructure, 2026, NULL, NULL, new \Collection([
			$getTimesheet(21, 'Autre intervention', $eCategoryCulture, 9.0),
			$getTimesheet(22, 'Récolte', $eCategoryCulture, 8.0),
			$getTimesheet(23, 'Arrosage', $eCategoryCulture, 7.0),
			$getTimesheet(24, 'Arrosage', $eCategoryCulture, 6.0),
			$getTimesheet(25, 'Banque', $eCategoryAdministration, 5.0),
			$getTimesheet(21, 'Autre intervention', $eCategoryAdministration, 4.0),
		]), new \Collection(), FALSE);

		$this->assertEquals([
			['Autre intervention', 'Culture', '9h00'],
			['Récolte', '8h00'],
			['Arrosage', '7h00'],
			['Arrosage', '6h00'],
			['Banque', '5h00'],
			['Autre intervention', 'Administration', '4h00'],
			['Total', '39h00'],
		], array_column($this->getTimeRows($html), 0));

		$this->assertEquals(
			['Culture', 'Culture', 'Culture', 'Culture', 'Administration', 'Administration', ''],
			array_map(fn(\Dom\Element $row) => $this->getPhoneText($row->children[1]), iterator_to_array($this->getTableDocument($html)->querySelectorAll('tbody > tr'))),
			'le bureau garde la catégorie de chaque rang'
		);

	}

	/** L'anneau montre déjà la part de chacun : aucun rang du téléphone ne la répète, et le tableau du bureau la garde. */
	public function testTheShareIsReadInTheTableOnly(): void {

		$getSeries = fn(int $id, float $time) => new Timesheet([
			'series' => new Series(['id' => $id, 'name' => 'Série '.$id, 'structure' => $this->eStructure, 'mode' => Series::OPEN_FIELD, 'season' => 2026, 'area' => NULL, 'areaTarget' => NULL]),
			'timeTotal' => $time,
		]);

		$tables = [
			'par espèce' => [$this->getPlantsHtml(), ['75 %', '25 %']],
			'par intervention' => [$this->getActionsHtml(), ['50 %', '33 %', '17 %']],
			'par catégorie' => [$this->getCategoriesHtml(), ['60 %', '30 %', '10 %']],
			'par série' => [$this->call('getSeriesTable', new \Collection([$getSeries(1, 4.0), $getSeries(2, 1.0)])), ['80 %', '20 %']],
			'une espèce' => [$this->getPlantActionsHtml(), ['89 %', '11 %']],
			'une espèce, sans le temps de chacun' => [$this->getPlantActionsHtml(FALSE), ['89 %', '11 %']],
			'une intervention, par méthode' => [$this->getMethodsHtml(), ['75 %', '25 %']],
		];

		foreach($tables as $what => [$html, $shares]) {
			$this->assertEquals([], $this->getShares($this->getPhoneDocument($html)), $what.' : aucune part au téléphone');
			$this->assertEquals($shares, $this->getShares($this->getTableDocument($html)), $what.' : le bureau garde la part de chaque rang');
			$this->assertEquals(0, $this->getServedDocument($html)->querySelectorAll('.util-table-stack-table-only:not(.util-table-stack *)')->length, $what.' : hors d\'une liste de cartes, cette classe ne cache rien');
		}

	}

	/** Les deux tableaux des panneaux que le téléphone garde en tableau : la colonne de la part part avec sa tête et sa cellule du total. */
	public function testAPanelTableEndsWithTheTime(): void {

		$tables = [
			'une espèce' => [$this->getPlantActionsHtml(FALSE), ['Intervention', 'Temps passé'], [['Récolte <b>', '8h00'], ['Semis', '1h00'], ['Total', '9h00']], 3],
			'une intervention' => [$this->getMethodsHtml(), ['Méthode', 'Temps passé'], [['Souleveuse <b>', '3h00'], ['Sans méthode', '1h00']], 3],
		];

		foreach($tables as $what => [$html, $head, $rows, $columns]) {

			$getRows = fn(\Dom\HTMLDocument $document, string $selector) => array_map(
				fn(\Dom\Element $row) => array_map($this->getPhoneText(...), iterator_to_array($row->children)),
				iterator_to_array($document->querySelectorAll($selector))
			);

			$phone = $this->getPhoneDocument($html);

			$this->assertEquals([$head], $getRows($phone, 'thead > tr'), $what.' : une tête par colonne montrée');
			$this->assertEquals($rows, $getRows($phone, 'tbody > tr'), $what.' : le temps finit chaque rang');
			$this->assertEquals(array_fill(0, count($rows), $columns), array_map(count(...), $getRows($this->getTableDocument($html), 'tbody > tr')), $what.' : le bureau garde ses colonnes');

		}

	}

	/** Un mois ou une semaine n'a plus de détail du temps à ouvrir : le rang mène droit à ses interventions, sans menu. */
	public function testAShorterPeriodLeadsStraightToItsTasks(): void {

		$tables = [
			['&plant=11', $this->getPlantsHtml(...)],
			['&action=21&category=31', $this->getActionsHtml(...)],
			['&category=31', $this->getCategoriesHtml(...)],
		];

		foreach($tables as [$filter, $getHtml]) {

			foreach(['&month=6' => [6, NULL], '&week=2026-W24' => [NULL, '2026-W24']] as $period => [$month, $week]) {

				$document = $this->getPhoneDocument($getHtml($month, $week));
				$row = $document->querySelector('tbody > tr');

				$this->assertEquals(
					['/series/analyze:tasks?id='.$this->eStructure['id'].'&status=done'.$filter.'&year=2026'.$period],
					array_map(fn(\Dom\Element $link) => $link->getAttribute('href'), iterator_to_array($row->querySelectorAll('a'))),
					$filter.$period.' : un seul lien'
				);

				$this->assertEquals([], $this->getMenu($row), $filter.$period.' : aucun menu');

			}

		}

	}

	/** La semaine vient de l'adresse. La page n'en laisse passer qu'une semaine, et ce que le lien reçoit n'en sort pas non plus. */
	public function testAWrittenWeekStaysInItsLink(): void {

		$week = '2026"><img src=x onerror=alert(1)>';

		foreach([$this->getPlantsHtml(...), $this->getActionsHtml(...), $this->getCategoriesHtml(...)] as $getHtml) {
			$this->assertEquals(0, $this->getServedDocument($getHtml(NULL, $week))->querySelectorAll('img[onerror]')->length);
		}

	}

	/** Le temps mois par mois s'ouvre au bureau, par la tête du tableau : aucun lien n'y mène au téléphone (décidé le 2026-12-26). */
	public function testTheMonthsOpenAtTheDeskOnly(): void {

		foreach(['par espèce' => $this->getPlantsHtml(), 'par intervention' => $this->getActionsHtml(), 'par catégorie' => $this->getCategoriesHtml()] as $what => $html) {

			$this->assertEquals(1, $this->getServedDocument($html)->querySelectorAll('thead a[href*="monthly=time"]')->length, $what.' : la tête du tableau ouvre les douze mois');
			$this->assertEquals(0, $this->getPhoneDocument($html)->querySelectorAll('a[href*="monthly"]')->length, $what.' : aucun lien au téléphone');

		}

	}

	/** Qui ne lit pas le temps des personnes garde le détail du temps, seul, et n'a plus de lien vers leurs interventions. */
	public function testAReaderKeepsTheTimeOnly(): void {

		$this->connect(self::READER);

		if($this->assertDecorPresent($this->eStructure->canPersonalData() === FALSE, 'David Décor ne lit pas les données des personnes de F1') === FALSE) {
			return;
		}

		$row = $this->getServedDocument($this->getPlantsHtml())->querySelector('tbody > tr');

		$this->assertEquals(0, $row->querySelectorAll('a[href*="analyze:tasks"]')->length, 'aucun lien vers les interventions, à aucune largeur');
		$this->assertEquals('/plant/plant:analyzeTime?structure='.$this->eStructure['id'].'&id=11&year=2026', $row->querySelector('.util-table-stack-card-only > a')?->getAttribute('href'), 'le rang mène droit au détail');

		$this->assertEquals(0, $this->getServedDocument($this->getPlantsHtml(6))->querySelectorAll('tbody a')->length, 'sur un mois, plus rien à ouvrir');

	}

	/** Seules les séries qui partagent leur nom portent un repère, et seulement ce qui diffère entre elles. */
	public function testSeriesOfTheSameNameSayWhatSeparatesThem(): void {

		$series = [
			[1, 'Tomate', 2026, 280, NULL],
			[2, 'Tomate', 2026, NULL, 120],
			[3, 'Concombre', 2026, 40, NULL],
			[4, 'Concombre', 2027, 40, NULL],
			[5, 'Radis', 2026, 10, NULL],
			[6, 'Radis', 2027, 25, NULL],
			[7, 'Poireau', 2026, 90, NULL],
			[8, 'Navet', 2026, 30, NULL],
			[9, 'Navet', 2026, 30, NULL],
			[10, 'Ail', 2026, NULL, NULL],
			[11, 'Ail', 2026, 15, NULL],
		];

		$cTimesheet = new \Collection(array_map(fn(array $values) => new Timesheet([
			'series' => new Series(['id' => $values[0], 'name' => $values[1], 'structure' => $this->eStructure, 'mode' => Series::OPEN_FIELD, 'season' => $values[2], 'area' => $values[3], 'areaTarget' => $values[4]]),
			'timeTotal' => 1.0,
		]), $series));

		$cTimesheet[] = new Timesheet(['series' => new Series(), 'timeTotal' => 1.0]);

		$html = $this->call('getSeriesTable', $cTimesheet);

		$this->assertEquals([
			['Tomate', '1h00', '280 m²'],
			['Tomate', '1h00', '120 m²'],
			['Concombre', '1h00', 'Saison 2026'],
			['Concombre', '1h00', 'Saison 2027'],
			['Radis', '1h00', 'Saison 2026 · 10 m²'],
			['Radis', '1h00', 'Saison 2027 · 25 m²'],
			['Poireau', '1h00'],
			['Navet', '1h00'],
			['Navet', '1h00'],
			['Ail', '1h00'],
			['Ail', '1h00', '15 m²'],
			['Hors série', '1h00'],
			['Total', '12h00'],
		], array_column($this->getTimeRows($html), 0), 'le repère de chaque série et son temps');

		$rows = iterator_to_array($this->getPhoneDocument($html)->querySelectorAll('tbody > tr'));
		$urls = array_map(fn(\Dom\Element $row) => $row->querySelector('.util-table-stack-card-only > a')?->getAttribute('href'), $rows);

		$this->assertEquals([...array_map(fn(array $values) => SeriesUi::url(new Series(['id' => $values[0], 'structure' => $this->eStructure])), $series), NULL, NULL], $urls, 'chaque rang mène à sa série, « Hors série » et le total nulle part');

	}

	/** Le temps de chaque personne se lit sous une tête qui la montre une fois ; un mois sans temps ne le partage pas. */
	public function testMonthsKeepTheTimeOfEachPerson(): void {

		// Un mois à venir ne porte aucun tiret
		$this->setClock('2026-06-15 08:00:00');

		[$cUser, $cTimesheetUser] = $this->getPeople([1 => 6.0, 2 => 3.0, 3 => 2.0, 4 => 1.0, 5 => 1.0]);

		$getMonth = fn(int $month, array $times) => new Timesheet([
			'month' => $month,
			'timeTotal' => array_sum($times),
			'cTimesheetUser' => $this->getPeopleTimes($cUser, $times),
		]);

		$html = new AnalyzeUi()->getPeriodMonthTable(new \Collection([
			3 => $getMonth(3, [1 => 4.0, 2 => 3.0, 4 => 1.0]),
			5 => $getMonth(5, [1 => 2.0, 3 => 2.0, 5 => 1.0]),
		]), $cTimesheetUser, 2026);

		$document = $this->getPhoneDocument($html);

		$this->assertEquals(['A1', 'A2', 'A3', 'Autres'], $this->getPhoneHead($document), 'chaque personne une fois, et rien d\'autre en tête');

		$rows = $this->getPeopleRows($document);
		$none = $this->getPhoneText($this->getServedDocument(\util\TextUi::none())->body);

		$this->assertEquals(['Mars', ['8h00', '62 %'], ['4h00', '3h00', $none, '1h00']], $rows['Mars'], 'un mois, son temps et sa part, puis celui de chacun');
		$this->assertEquals(['Mai', ['5h00', '38 %'], ['2h00', $none, '2h00', '1h00']], $rows['Mai']);
		$this->assertEquals(['Total', ['13h00'], ['6h00', '3h00', '2h00', '2h00']], $rows['Total']);
		$this->assertEquals([], $rows['Avril'][2], 'un mois sans temps n\'a rien à partager');

		$served = $this->getServedDocument($html);
		$columns = iterator_to_array($served->querySelectorAll('thead > tr:last-child > th'));

		$this->assertEquals(7, count($columns), 'le bureau garde ses sept colonnes');
		$this->assertEquals([7], array_values(array_unique(array_map(fn(\Dom\Element $row) => $row->children->length, iterator_to_array($served->querySelectorAll('tbody > tr'))))), 'sur chaque mois');

	}

	/** Les interventions d'une espèce se lisent comme ses mois. */
	public function testActionsOfASpeciesKeepTheTimeOfEachPerson(): void {

		$document = $this->getPhoneDocument($this->getPlantActionsHtml());

		$this->assertEquals(['A1', 'A2'], $this->getPhoneHead($document));

		$this->assertEquals([
			'Récolte <b>' => ['Récolte <b>', ['8h00'], ['5h00', '3h00']],
			'Semis' => ['Semis', ['1h00'], ['1h00', '0h00']],
			'Total' => ['Total', ['9h00'], ['6h00', '3h00']],
		], $this->getPeopleRows($document));

	}

	/**
	 * Le rang d'une intervention garde sa date sans l'année que la recherche dit déjà, son nom, sa série, ses personnes et
	 * son temps, et ouvre un menu qui mène à sa page puis à sa modification.
	 */
	public function testATaskOpensItsMenu(): void {

		$html = $this->getTasks();
		$row = $this->getPhoneDocument($html)->querySelector('#analyze-task-41');

		$this->assertEquals(['Plantation de Tomate', '12/03 · Serre du nord <b>', 'A1A2', '5h30'], [
			$this->getPhoneText($row->querySelector('.tasks-planning-item-content')),
			$this->getTaskLine($html),
			str_replace(' ', '', $this->getPhoneText($row->querySelector('.analyze-tasks-users'))),
			$this->getPhoneText($row->querySelector('.analyze-tasks-time')),
		]);

		$page = \planning\TaskDetailUi::url(new Task(['id' => 41, 'structure' => $this->eStructure]));
		$update = '/series/task:update?structure='.$this->eStructure['id'].'&id=41';

		$this->assertEquals([
			'Voir l\'intervention' => $page,
			'Modifier' => $update,
		], $this->getMenu($row), 'le menu mène à la page, puis à la modification');

		$this->assertEquals(1, $row->querySelectorAll('.util-table-stack-action button')->length, 'un seul geste au bout du rang');

		$served = $this->getServedDocument($html)->querySelector('#analyze-task-41');

		$this->assertEquals('12/03/2026', $this->getPhoneText($served->querySelector('td')), 'le bureau garde l\'année');
		$this->assertEquals($update, $served->querySelector('.util-table-stack-table-only > a')?->getAttribute('href'), 'et sa roue mène droit à la modification');

	}

	/** Sans année dans l'adresse, la page passe 0 : chaque date garde alors la sienne, que rien d'autre ne dit. */
	public function testATaskKeepsItsYearWithoutAYearSearched(): void {

		$this->assertEquals('12/03/2026 · Serre du nord <b>', $this->getTaskLine($this->getTasks(year: 0)));

	}

	/** Une intervention commencée l'année d'avant dit cette année-là, et tait seulement celle de la recherche. */
	public function testATaskOverTwoYears(): void {

		$this->assertEquals('29/12/2025 04/01 · Serre du nord <b>', $this->getTaskLine($this->getTasks(start: '2025-12-29', stop: '2026-01-04')));

	}

	/**
	 * Une intervention faite sans temps saisi porte le jour où elle est faite, à défaut sa semaine, et jamais celui de son
	 * dernier enregistrement ; une intervention à faire porte la semaine où elle est planifiée, ou dit qu'elle reste à
	 * planifier. Le bureau, la carte et la liste d'une seule intervention écrivent la même date. Elles ne sortent que sans
	 * année cherchée, que `TaskLib::getByStructure()` lit sur le temps passé.
	 */
	public function testATaskWithoutTimeSaysWhenItIsDone(): void {

		$getDates = function(array $values): array {

			$html = $this->getTasks(year: 0, values: $values);
			$single = $this->getPhoneDocument($this->getTasks(year: 0, isSingleAction: TRUE, values: $values));

			return [
				$this->getPhoneText($this->getTableDocument($html)->querySelector('#analyze-task-41 > td')),
				$this->getTaskLine($html),
				$this->getPhoneText($single->querySelector('#analyze-task-41 .util-list-subject')),
			];

		};

		$untimed = ['timesheetStart' => NULL, 'timesheetStop' => NULL, 'time' => NULL, 'times' => []];

		$this->assertEquals([
			'faite un jour' => ['18/11/2025', '18/11/2025 · Serre du nord <b>', '18/11/2025'],
			'faite dans une semaine, commencée l\'année d\'avant' => ['s1, 2025', 's1, 2025 · Serre du nord <b>', 's1, 2025'],
			'planifiée' => ['Planifiée s53, 2026', 'Planifiée s53, 2026 · Serre du nord <b>', 'Planifiée s53, 2026'],
			'à planifier' => ['À planifier', 'À planifier · Serre du nord <b>', 'À planifier'],
		], [
			'faite un jour' => $getDates(['doneDate' => '2025-11-18', 'doneWeek' => '2025-W47', ...$untimed]),
			'faite dans une semaine, commencée l\'année d\'avant' => $getDates(['doneDate' => NULL, 'doneWeek' => '2025-W01', ...$untimed]),
			'planifiée' => $getDates(['status' => Task::TODO, 'plannedWeek' => '2026-W53', 'doneDate' => NULL, 'doneWeek' => NULL, ...$untimed]),
			'à planifier' => $getDates(['status' => Task::TODO, 'plannedWeek' => NULL, 'doneDate' => NULL, 'doneWeek' => NULL, ...$untimed]),
		]);

	}

	/**
	 * La date, la série et la note se lisent en une phrase que « · » sépare, sans signe devant une valeur absente. La semaine
	 * et le lieu restent à la série, le lieu derrière le « - » du planning.
	 */
	public function testATaskReadsAsOneSentence(): void {

		$note = 'Avant la pluie <i>';

		$this->assertEquals([
			'série et note' => '12/03 · Serre du nord <b>s28 · Avant la pluie <i>',
			'série, lieu et note' => '12/03 · Serre du nord <b>s28 - Grand champ · Avant la pluie <i>',
			'série seule' => '12/03 · Serre du nord <b>s28',
			'lieu et note' => '12/03 · Grand champ · Avant la pluie <i>',
			'note seule' => '12/03 · Avant la pluie <i>',
			'ni l\'une ni l\'autre' => '12/03',
		], [
			'série et note' => $this->getTaskLine($this->getTasks(startWeek: 28, description: $note)),
			'série, lieu et note' => $this->getTaskLine($this->getTasks(startWeek: 28, place: TRUE, description: $note)),
			'série seule' => $this->getTaskLine($this->getTasks(startWeek: 28)),
			'lieu et note' => $this->getTaskLine($this->getTasks(series: FALSE, place: TRUE, description: $note)),
			'note seule' => $this->getTaskLine($this->getTasks(series: FALSE, description: $note)),
			'ni l\'une ni l\'autre' => $this->getTaskLine($this->getTasks(series: FALSE)),
		]);

	}

	/**
	 * La liste d'une seule intervention, dont la recherche dit déjà le nom : la date prend la place du nom, que le téléphone ne
	 * répète pas, et la phrase dit l'espèce, les méthodes et la quantité avant la série et la note. Le bureau garde le nom sur
	 * chaque rang.
	 */
	public function testASingleActionIsNotNamedOnEachRow(): void {

		$getCard = function(string $html): array {
			$row = $this->getPhoneDocument($html)->querySelector('#analyze-task-41');
			return [$this->getPhoneText($row->querySelector('.util-list-subject')), $this->getTaskLine($html)];
		};

		$all = ['startWeek' => 28, 'description' => 'Avant la pluie', 'methods' => ['Bineuse <i>', 'Herse']];

		$getFertilisation = fn(?float $n) => [
			'action' => new \work\Action(['id' => 4, 'fqn' => ACTION_FERTILISATION, 'name' => 'Fertilisation', 'color' => '#123456']),
			'fertilizer' => ['n' => $n, 'p' => NULL, 'k' => NULL, 'mgo' => NULL],
		];

		$this->assertEquals([
			'tout' => ['12/03', 'Tomate · Bineuse <i> · Herse · Serre du nord <b>s28 · Avant la pluie'],
			'sans méthode' => ['12/03', 'Tomate · Serre du nord <b>'],
			'sans espèce' => ['12/03', 'Herse · Avant la pluie'],
			'ni espèce, ni méthode' => ['12/03', 'Avant la pluie'],
			'rien d\'autre' => ['12/03', ''],
			'sans année' => ['12/03/2026', 'Tomate · Serre du nord <b>'],
			'une récolte' => ['12/03', 'Tomate · Cornue <b> · Herse · 12 kg'],
			'une fertilisation' => ['12/03', 'Tomate · 40 N · Serre du nord <b>'],
			'une fertilisation sans apport' => ['12/03', 'Tomate · Serre du nord <b>'],
			'commune aux cultures de la série' => ['12/03', 'PARTAGÉ · Herse · Serre du nord <b>'],
		], [
			'tout' => $getCard($this->getTasks(...$all, isSingleAction: TRUE)),
			'sans méthode' => $getCard($this->getTasks(isSingleAction: TRUE)),
			'sans espèce' => $getCard($this->getTasks(series: FALSE, plant: FALSE, methods: ['Herse'], description: 'Avant la pluie', isSingleAction: TRUE)),
			'ni espèce, ni méthode' => $getCard($this->getTasks(series: FALSE, plant: FALSE, description: 'Avant la pluie', isSingleAction: TRUE)),
			'rien d\'autre' => $getCard($this->getTasks(series: FALSE, plant: FALSE, isSingleAction: TRUE)),
			'sans année' => $getCard($this->getTasks(year: 0, isSingleAction: TRUE)),
			'une récolte' => $getCard($this->getTasks(series: FALSE, isHarvest: TRUE, methods: ['Herse'], isSingleAction: TRUE)),
			'une fertilisation' => $getCard($this->getTasks(isSingleAction: TRUE, values: $getFertilisation(40.0))),
			'une fertilisation sans apport' => $getCard($this->getTasks(isSingleAction: TRUE, values: $getFertilisation(NULL))),
			'commune aux cultures de la série' => $getCard($this->getTasks(plant: FALSE, methods: ['Herse'], isSingleAction: TRUE)),
		]);

		$getTable = fn(bool $isSingleAction) => array_map(
			$this->getPhoneText(...),
			iterator_to_array($this->getTableDocument($this->getTasks(...$all, isSingleAction: $isSingleAction))->querySelector('#analyze-task-41')->children)
		);

		$this->assertEquals($getTable(FALSE), $getTable(TRUE), 'le bureau écrit le même rang, que la recherche porte sur l\'intervention ou non');

	}

	/** Une note de plusieurs lignes, avec ses cases, entre entière dans la phrase. */
	public function testATaskSentenceHoldsTheWholeNote(): void {

		$this->assertEquals(
			'12/03 · Ranger la grange Balayer Trier les caisses',
			$this->getTaskLine($this->getTasks(series: FALSE, description: "Ranger la grange\no Balayer\nx Trier les caisses")),
		);

	}

	/** Le bureau a une colonne pour la date et des lignes pour la série et la note : ni date redite, ni « · ». */
	public function testTheTableSeparatesNothing(): void {

		$row = $this->getTableDocument($this->getTasks(startWeek: 28, description: 'Avant la pluie'))->querySelector('#analyze-task-41');

		$this->assertEquals('12/03/2026', $this->getPhoneText($row->querySelector('td')));

		$detail = $this->getPhoneText($row->querySelector('.util-table-stack-parts'));

		$this->assertEquals(1, preg_match('/Plantation.*Serre du nord <b>s28.*Avant la pluie/', $detail), 'le nom, la série et la note : '.$detail);
		$this->assertEquals(0, preg_match('/·|12\/03/', $detail), 'sans signe ni date : '.$detail);

	}

	/** Qui n'écrit pas le planning ouvre la page de l'intervention, et aucun lien ne lui propose de la modifier. */
	public function testAReaderOpensTheTaskOnly(): void {

		$this->connect(self::READER);

		if($this->assertDecorPresent($this->eStructure->canPlanning() === FALSE, 'David Décor n\'écrit pas le planning de F1') === FALSE) {
			return;
		}

		$row = $this->getServedDocument($this->getTasks())->querySelector('#analyze-task-41');

		$this->assertEquals(['Voir l\'intervention'], array_keys($this->getMenu($row)));
		$this->assertEquals(0, $row->querySelectorAll('a[href*="task:update"]')->length, 'aucun lien vers la modification, à aucune largeur');

	}

	/** Le canevas écrit le nom qu'il reçoit : échappé d'avance, « l'outil » s'y lisait « l&#039;outil ». */
	public function testAPieReceivesTheNameAsTyped(): void {

		$name = 'Sur l\'outil <img src=x onerror=alert(1)> & "co"';

		$getTimesheets = fn(string $property, \Element $e) => new \Collection([
			new Timesheet([$property => $e, 'timeTotal' => 3.0]),
		]);

		$eCategory = new \work\Category(['id' => 1, 'name' => $name]);
		$eAction = new \work\Action(['id' => 1, 'name' => $name, 'color' => '#123456']);
		$eSeries = new Series(['id' => 1, 'name' => $name, 'structure' => $this->eStructure, 'mode' => Series::OPEN_FIELD]);

		$pies = [
			'par catégorie' => $this->call('getCategoryPie', $getTimesheets('category', $eCategory)),
			'par intervention' => $this->call('getActionPie', $getTimesheets('action', $eAction)),
			'par série' => $this->call('getSeriesPie', $getTimesheets('series', $eSeries)),
			'par espèce' => $this->call('getPlantPie', $getTimesheets('plant', new \plant\Plant(['id' => 1, 'name' => $name]))),
			'par méthode' => new \work\AnalyzeUi()->getMethodPie(new \Collection([new \work\Method(['id' => 1, 'name' => $name, 'timeTotal' => 3.0])])),
		];

		foreach($pies as $what => $html) {

			$document = $this->getServedDocument($html);

			$this->assertEquals(1, preg_match('/createPie\(.*?, (\[.*?\]), (\[.*?\])[,)]/s', $document->querySelector('canvas')?->getAttribute('onrender') ?? '', $match), $what.' : l\'anneau se trace');
			$this->assertEquals([$name], json_decode($match[2] ?? '[]'), $what.' : le nom tel qu\'il est saisi');
			$this->assertEquals(0, $document->querySelectorAll('img')->length, $what.' : une balise du nom ne sort pas de l\'attribut');

		}

	}

	private function connect(string $email): void {

		\user\ConnectionLib::setOnline(\user\User::model()
			->select(\user\User::getSelection())
			->whereEmail($email)
			->get());

		$this->eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F1);

		\structure\Structure::setConnected($this->eStructure);

	}

	private function call(string $method, mixed ...$args): string {
		return new \ReflectionMethod(AnalyzeUi::class, $method)->invoke(new AnalyzeUi(), ...$args);
	}

	private function getPlantsHtml(?int $month = NULL, ?string $week = NULL): string {

		$getTimesheet = fn(int $id, string $name, float $time, float $timeNoSeries) => new Timesheet([
			'plant' => new \plant\Plant(['id' => $id, 'name' => $name, 'fqn' => 'tomate']),
			'timeTotal' => $time,
			'timeNoSeries' => $timeNoSeries,
		]);

		return $this->call('getPlantTable', $this->eStructure, 2026, $month, $week, new \Collection([
			$getTimesheet(11, 'Tomate <b>', 6.0, 2.0),
			$getTimesheet(12, 'Ail', 2.0, 0.0),
		]), new \Collection(), FALSE);

	}

	private function getActionsHtml(?int $month = NULL, ?string $week = NULL): string {

		$getTimesheet = fn(int $id, string $name, \work\Category $eCategory, float $time) => new Timesheet([
			'action' => new \work\Action(['id' => $id, 'name' => $name]),
			'category' => $eCategory,
			'timeTotal' => $time,
		]);

		return $this->call('getBestActionsTable', $this->eStructure, 2026, $month, $week, new \Collection([
			$getTimesheet(21, 'Autre intervention', $this->getCategory(31, 'Culture'), 9.0),
			$getTimesheet(21, 'Autre intervention', $this->getCategory(32, 'Commercialisation <b>'), 6.0),
			$getTimesheet(22, 'Récolte', $this->getCategory(31, 'Culture'), 3.0),
		]), new \Collection(), FALSE);

	}

	/** Deux catégories et le temps mort, que la page ajoute quand le temps global dépasse celui des interventions. */
	private function getCategoriesHtml(?int $month = NULL, ?string $week = NULL): string {

		return $this->call('getCategoryTable', $this->eStructure, 2026, $month, $week, 10.0, new \Collection([
			new Timesheet(['category' => $this->getCategory(31, 'Culture'), 'timeTotal' => 6.0]),
			new Timesheet(['category' => $this->getCategory(32, 'Commercialisation <b>'), 'timeTotal' => 3.0]),
			new Timesheet(['category' => $this->getCategory(NULL, 'Temps mort'), 'timeTotal' => 1.0]),
		]), new \Collection(), FALSE);

	}

	/** Les interventions d'une espèce, que son panneau montre avec ou sans le temps de chaque personne. */
	private function getPlantActionsHtml(bool $people = TRUE): string {

		[$cUser, $cTimesheetUser] = $this->getPeople([1 => 6.0, 2 => 3.0]);

		$getAction = fn(int $id, string $name, array $times) => new Timesheet([
			'action' => new \work\Action(['id' => $id, 'name' => $name]),
			'timeTotal' => array_sum($times),
			'cTimesheetUser' => $this->getPeopleTimes($cUser, $times),
		]);

		return $this->call('getPlantActionsTable',
			new \plant\Plant(['id' => 3, 'name' => 'Tomate', 'structure' => $this->eStructure]),
			2026,
			new \Collection([$getAction(1, 'Récolte <b>', [1 => 5.0, 2 => 3.0]), $getAction(2, 'Semis', [1 => 1.0])]),
			$people ? $cTimesheetUser : new \Collection()
		);

	}

	/** Une méthode et le temps saisi sans méthode, que le panneau d'une intervention range à la suite. */
	private function getMethodsHtml(): string {

		return new \work\AnalyzeUi()->getMethodTable(new \Collection([
			new \work\Method(['id' => 1, 'name' => 'Souleveuse <b>', 'timeTotal' => 3.0]),
			new \work\Method(['timeTotal' => 1.0]),
		]), 4.0);

	}

	private function getCategory(?int $id, string $name): \work\Category {
		return new \work\Category(['id' => $id, 'name' => $name]);
	}

	/** Chaque rang au téléphone : ce qui se lit dans ses cellules, hors de son menu, puis le titre du menu et ses adresses. */
	private function getTimeRows(string $html): array {

		$rows = [];

		foreach($this->getPhoneDocument($html)->querySelectorAll('tbody > tr') as $row) {

			$menu = [$this->getPhoneText($row->querySelector('.dropdown-title')), $this->getMenu($row)];

			$row->querySelector('.dropdown-list')?->remove();

			$texts = array_map($this->getPhoneText(...), iterator_to_array($row->querySelectorAll('td')));

			$rows[] = [array_values(array_filter($texts, fn(string $text) => $text !== '')), $menu];

		}

		return $rows;

	}

	/** La page servie sans ce que seule la carte montre : ce que le tableau du bureau donne à lire. */
	private function getTableDocument(string $html): \Dom\HTMLDocument {

		$document = $this->getServedDocument($html);

		foreach($document->querySelectorAll('.util-table-stack-card-only, .hide-sm-up') as $node) {
			$node->remove();
		}

		return $document;

	}

	/** Les parts en pourcentage que les rangs d'un tableau montrent, dans leur ordre. */
	private function getShares(\Dom\HTMLDocument $document): array {

		$texts = array_map($this->getPhoneText(...), iterator_to_array($document->querySelectorAll('tbody td')));

		return array_values(array_filter($texts, fn(string $text) => str_contains($text, '%')));

	}

	/** Des personnes « Ana 1 », « Ana 2 », dont la vignette écrit « A1 », « A2 », et leur temps de la période, dans cet ordre. */
	private function getPeople(array $times): array {

		$cUser = new \Collection();
		$cTimesheetUser = new \Collection();

		foreach($times as $id => $time) {
			$cUser[$id] = new \user\User(['id' => $id, 'firstName' => 'Ana', 'lastName' => (string)$id, 'vignette' => NULL]);
			$cTimesheetUser[$id] = new Timesheet(['user' => $cUser[$id], 'timeTotal' => $time]);
		}

		return [$cUser, $cTimesheetUser];

	}

	private function getPeopleTimes(\Collection $cUser, array $times): \Collection {

		$cTimesheet = new \Collection();

		foreach($times as $id => $time) {
			$cTimesheet[$id] = new Timesheet(['user' => $cUser[$id], 'timeTotal' => $time]);
		}

		return $cTimesheet;

	}

	/** Chaque carte d'un temps par personne : son sujet, ce qui se lit au bout de sa première rangée, puis le temps de chacun. */
	private function getPeopleRows(\Dom\HTMLDocument $document): array {

		$getTexts = fn(\Dom\Element $row, string $selector) => array_map($this->getPhoneText(...), iterator_to_array($row->querySelectorAll($selector)));

		$rows = [];

		foreach($document->querySelectorAll('tbody > tr') as $row) {
			$subject = $this->getPhoneText($row->querySelector('.util-list-subject'));
			$rows[$subject] = [$subject, $getTexts($row, '.util-table-stack-action'), $getTexts($row, '[data-label]')];
		}

		return $rows;

	}

	/** Les entrées du menu d'un rang, avec l'adresse que chacune ouvre. */
	private function getMenu(\Dom\Element $row): array {

		$menu = [];

		foreach($row->querySelectorAll('.dropdown-list > a') as $link) {
			$menu[$this->getPhoneText($link)] = $link->getAttribute('href');
		}

		return $menu;

	}

	/** La phrase que la carte du téléphone donne sous le nom de l'intervention. Le mot « Série » n'y est caché que par `analyze.css`. */
	private function getTaskLine(string $html): string {

		$line = $this->getPhoneDocument($html)->querySelector('#analyze-task-41 .analyze-tasks-line');
		$line?->querySelector('.tasks-planning-item-series-word')?->remove();

		return $this->getPhoneText($line);

	}

	/**
	 * La liste des interventions, réduite à une plantation faite, sur une série et par deux personnes, ou à ce qu'en font
	 * `$values`. La recherche porte ce que la page y met : 0 sans année dans l'adresse, et l'intervention cherchée quand la
	 * liste n'en montre qu'une.
	 */
	private function getTasks(int $year = 2026, string $start = '2026-03-12', string $stop = '2026-03-12', bool $plant = TRUE, array $methods = [], bool $series = TRUE, ?int $startWeek = NULL, bool $place = FALSE, ?string $description = NULL, bool $isHarvest = FALSE, bool $isSingleAction = FALSE, array $values = []): string {

		[$cUser] = $this->getPeople([1 => 4.0, 2 => 1.5]);
		$cUser[3] = new \user\User(['id' => 3, 'firstName' => 'Ana', 'lastName' => '3', 'vignette' => NULL]);

		$cccPlace = $place ? new \Collection([new \Collection([new \Collection([
			new Place(['zone' => ['name' => 'Grand champ'], 'plot' => ['name' => '', 'zoneFill' => TRUE], 'bed' => ['name' => NULL, 'plotFill' => TRUE]]),
		])])]) : new \Collection();

		$getAction = fn(int $id, string $fqn, string $name) => new \work\Action(['id' => $id, 'fqn' => $fqn, 'name' => $name, 'color' => '#123456']);

		$eAction = $isHarvest ? $getAction(3, ACTION_RECOLTE, 'Récolte') : $getAction(1, ACTION_PLANTATION, 'Plantation');

		$eTask = new Task($values + [
			'id' => 41,
			'structure' => $this->eStructure,
			'action' => $eAction,
			'category' => new \work\Category(['id' => 1, 'fqn' => CATEGORIE_CULTURE, 'name' => 'Culture']),
			'plant' => $plant ? new \plant\Plant(['id' => 5, 'name' => 'Tomate']) : new \plant\Plant(),
			'variety' => $isHarvest ? new \plant\Variety(['id' => 6, 'name' => 'Cornue <b>']) : new \plant\Variety(),
			'harvestSize' => new \plant\Size(),
			'harvest' => $isHarvest ? 12.0 : NULL,
			'harvestUnit' => $isHarvest ? Task::KG : NULL,
			'fertilizer' => NULL,
			'series' => $series ? new Series(['id' => 7, 'name' => 'Serre du nord <b>', 'mode' => Series::OPEN_FIELD, 'season' => 2026, 'use' => Series::BED, 'cccPlace' => $cccPlace]) : new Series(),
			'cultivation' => $series ? new Cultivation(['id' => 8, 'startWeek' => $startWeek, 'startAction' => ($startWeek === NULL) ? NULL : \sequence\Crop::PLANTING]) : new Cultivation(),
			'cccPlace' => $cccPlace,
			'cMethod?' => fn() => new \Collection(array_map(fn(string $name) => new \work\Method(['name' => $name]), $methods)),
			'description' => $description,
			'status' => Task::DONE,
			'plannedWeek' => NULL,
			'doneWeek' => '2026-W11',
			'doneDate' => $start,
			'timesheetStart' => $start,
			'timesheetStop' => $stop,
			'time' => 5.5,
			'times' => [1 => 4.0, 2 => 1.5],
			'createdAt' => '2026-12-25 18:06:13',
			'updatedAt' => '2026-12-25 18:30:35',
		]);

		// La page les lit avant l'écran, pour dater la mise en culture d'une série
		\work\WorkSetting::setMainActions($this->eStructure, new \Collection([
			ACTION_SEMIS_DIRECT => $getAction(2, ACTION_SEMIS_DIRECT, 'Semis direct'),
			ACTION_PLANTATION => $getAction(1, ACTION_PLANTATION, 'Plantation'),
		]));

		return new AnalyzeUi()->getTasks($this->eStructure, new \Collection([41 => $eTask]), $cUser, 1.0, 0, new \Search([
			'year' => $year, 'month' => NULL, 'week' => NULL, 'plant' => NULL, 'user' => new \user\User(), 'action' => $isSingleAction ? $eTask['action'] : NULL,
			'series' => NULL, 'category' => NULL, 'status' => $eTask['status'],
		]));

	}

}
?>
