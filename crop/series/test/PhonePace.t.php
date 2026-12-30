<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * La productivité au téléphone : une intervention à la fois, choisie dans l'adresse ou par défaut, un rang par espèce et par
 * unité récoltée, et sous chaque valeur celle de l'année comparée avec son écart. La tête ne date ses mesures que face à elle.
 *
 * La liste se juge sur des espèces, des temps et des récoltes écrits à la main. Ce qui dépend de l'adresse se joue par la page,
 * sur une série du décor.
 *
 * Lancement : dev/test package=series file=PhonePace
 */
class PhonePaceTest extends SeriesFixtureTest {

	use \main\PhoneFixture;
	use \structure\PageReplayFixture;

	private const int WEED = 21;
	private const int HARVEST = 22;
	private const int PLANT = 23;

	private \Collection $cAction;

	public function setUp(): void {

		parent::setUp();

		$this->cAction = new \Collection();

		foreach([
			[self::WEED, 'Désherbage <b>', \work\Action::BY_AREA],
			[self::HARVEST, 'Récolte', \work\Action::BY_HARVEST],
			[self::PLANT, 'Plantation', \work\Action::BY_PLANT],
		] as [$id, $name, $pace]) {
			$this->cAction[$id] = new \work\Action(['id' => $id, 'name' => $name, 'pace' => $pace, 'color' => '#373737']);
		}

	}

	/** Une espèce, le temps passé par intervention et `[quantité, temps]` par unité récoltée. */
	private function buildPlant(int $id, string $name, int $area, array $times, array $harvested = []): \plant\Plant {

		$cTask = new \Collection();

		foreach($times as $action => $time) {
			$cTask[$action] = new Task(['action' => $this->cAction[$action], 'totalTime' => $time, 'area' => $area, 'plants' => $area * 5.0]);
		}

		$cTaskHarvested = new \Collection();

		foreach($harvested as $unit => [$totalHarvested, $totalTime]) {
			$cTaskHarvested[$unit] = new Task(['harvestUnit' => $unit, 'totalHarvested' => $totalHarvested, 'totalTime' => $totalTime]);
		}

		return new \plant\Plant(['id' => $id, 'name' => $name, 'fqn' => NULL, 'vignette' => NULL, 'color' => '#373737', 'reference' => new \reference\Plant(), 'area' => $area, 'cTask' => $cTask, 'cTaskHarvested' => $cTaskHarvested]);

	}

	private function index(\plant\Plant ...$plants): \Collection {

		$cPlant = new \Collection();

		foreach($plants as $ePlant) {
			$cPlant[$ePlant['id']] = $ePlant;
		}

		return $cPlant;

	}

	public function testTheInterventionRead(): void {

		$cPlant = $this->index(
			$this->buildPlant(1, 'Ail', 480, [self::WEED => 4.0]),
			$this->buildPlant(2, 'Carotte', 100, [self::HARVEST => 5.0], ['kg' => [100.0, 5.0]])
		);

		$cPlantWeeded = $this->index($this->buildPlant(1, 'Ail', 480, [self::WEED => 4.0]));

		$getId = fn(\Collection $cPlant, ?int $action) => AnalyzeLib::getPaceAction($this->cAction, $cPlant, $action)['id'] ?? NULL;

		$this->assertEquals(self::PLANT, $getId($cPlant, self::PLANT), 'celle que l\'adresse demande, même sans temps');
		$this->assertEquals(self::HARVEST, $getId($cPlant, NULL), 'sans demande, la récolte');
		$this->assertEquals(self::HARVEST, $getId($cPlant, 99), 'une intervention sans productivité ne se lit pas');
		$this->assertEquals(self::WEED, $getId($cPlantWeeded, NULL), 'sans temps de récolte, la première qui en porte un');
		$this->assertEquals(NULL, $getId(new \Collection(), NULL), 'aucune quand personne n\'a saisi de temps');

	}

	/**
	 * Deux unités récoltées font deux rangs, dont le premier seul porte le nom et la surface. Une unité qui ne se récolte plus
	 * garde son rang, et une espèce que l'intervention n'a occupée aucune des deux années n'en a pas.
	 */
	public function testEachHarvestedUnitHasItsRow(): void {

		$cPlant = $this->index(
			// Récolté sans qu'aucun temps de récolte soit saisi
			$this->buildPlant(1, 'Ail', 480, [self::WEED => 4.0], ['kg' => [95.0, 0.0]]),
			$this->buildPlant(2, 'Tomate <b>', 1850, [self::HARVEST => 9.0], ['kg' => [100.0, 5.0], 'unit' => [38.0, 4.0]]),
			$this->buildPlant(3, 'Radis', 60, [self::HARVEST => 2.0], ['bunch' => [90.0, 2.0]])
		);

		$cPlantCompare = $this->index(
			$this->buildPlant(2, 'Tomate <b>', 1500, [self::HARVEST => 5.0], ['kg' => [80.0, 5.0]]),
			$this->buildPlant(3, 'Radis', 50, [self::HARVEST => 2.0], ['kg' => [6.0, 2.0]])
		);

		$this->assertEquals([
			['Tomate <b>', '1 850 m² · 100 kg', '20 kg / h', '+25 % 16 kg / h'],
			['', '38 p.', '9,5 p. / h', '—'],
			['Radis', '60 m² · 90 bte', '45 bte / h', '—'],
			['', '', '—', '3 kg / h'],
		], $this->getRows($cPlant, self::HARVEST, $cPlantCompare), 'comparée');

		$this->assertEquals([
			['Tomate <b>', '1 850 m² · 100 kg', '20 kg / h', ''],
			['', '38 p.', '9,5 p. / h', ''],
			['Radis', '60 m² · 90 bte', '45 bte / h', ''],
		], $this->getRows($cPlant, self::HARVEST), 'une année seule');

		$this->assertEquals([['Ail', '480 m²', '120 m² / h', '']], $this->getRows($cPlant, self::WEED), 'une autre intervention ne lit pas la récolte');
		$this->assertEquals([], $this->getRows($cPlant, self::PLANT), 'une intervention sans temps n\'a aucun rang');

	}

	/** Deux années dans la même liste : la tête dit de laquelle sont la surface, la récolte et la valeur du bout du rang. */
	public function testTheHeadDatesItsMeasuresFacingAnotherYear(): void {

		$cPlant = $this->index($this->buildPlant(1, 'Ail', 480, [self::WEED => 4.0, self::HARVEST => 5.0], ['kg' => [95.0, 5.0]]));

		$getHeads = fn(int $action, \Collection $cPlantCompare) => $this->getPhoneCompareHeads($this->getDocument($cPlant, $action, $cPlantCompare));

		$this->assertEquals([['Espèce', 'Surface, récolté 2026', 'Récolte par heure 2026', '2025']], $getHeads(self::HARVEST, $cPlant), 'une récolte');
		$this->assertEquals([['Espèce', 'Surface 2026', 'Désherbage <b> par heure 2026', '2025']], $getHeads(self::WEED, $cPlant), 'une autre intervention');

		$this->assertEquals([['Espèce', 'Surface, récolté', 'Récolte par heure', '']], $getHeads(self::HARVEST, new \Collection()), 'une récolte, une année seule');
		$this->assertEquals([['Espèce', 'Surface', 'Désherbage <b> par heure', '']], $getHeads(self::WEED, new \Collection()), 'une autre intervention, une année seule');

	}

	/** Changer d'intervention garde l'année comparée. */
	public function testTheChoiceKeepsTheComparedYear(): void {

		$cPlant = $this->index($this->buildPlant(1, 'Ail', 480, [self::WEED => 4.0]));

		foreach(['' => new \Collection(), 'compare=2025&' => $cPlant] as $compare => $cPlantCompare) {

			$links = array_map(
				fn(\Dom\Element $link) => $link->getAttribute('href'),
				iterator_to_array($this->getDocument($cPlant, self::WEED, $cPlantCompare)->querySelectorAll('.util-filter-options a[href*="action="]'))
			);

			$this->assertEquals(
				array_map(fn(int $action) => \structure\StructureUi::urlAnalyzeWorkingTime($this->eStructure, 2026, \structure\Member::PACE).'?'.$compare.'action='.$action, [self::WEED, self::HARVEST, self::PLANT]),
				array_values(array_unique($links)),
				'une adresse par intervention, « '.$compare.' »'
			);

		}

	}

	/** Choisir l'année comparée, ou ne plus comparer, garde l'intervention lue, qui n'est ici ni la première ni celle par défaut. */
	public function testTheComparisonKeepsTheChosenIntervention(): void {

		$cPlant = $this->index($this->buildPlant(1, 'Ail', 480, [self::WEED => 4.0]));
		$url = \structure\StructureUi::urlAnalyzeWorkingTime($this->eStructure, 2026, \structure\Member::PACE);

		$getLinks = fn(\Collection $cPlantCompare) => array_map(
			fn(\Dom\Element $link) => $link->getAttribute('href'),
			iterator_to_array($this->getDocument($cPlant, self::PLANT, $cPlantCompare)->querySelectorAll('.dropdown-list > a.dropdown-item'))
		);

		$this->assertEquals([$url.'?action='.self::PLANT.'&compare=2025'], $getLinks(new \Collection()), 'comparer');
		$this->assertEquals([$url.'?action='.self::PLANT.'&compare=2025', $url.'?action='.self::PLANT], $getLinks($cPlant), 'ne plus comparer');

	}

	/**
	 * Changer d'année garde l'intervention que l'adresse demande, et elle seule : celle que la page choisit, sans demande ou sur
	 * une demande inconnue, dépend de l'année. L'année comparée ne suit pas non plus.
	 */
	public function testAnotherYearKeepsTheAskedIntervention(): void {

		$eTask = $this->createDatedTask(ACTION_PLANTATION);

		if($eTask->empty()) {
			return;
		}

		[$data] = $this->openPace([]);
		$eActionDefault = $data->eActionPace;

		if($this->assertDecorPresent($eActionDefault->notEmpty() and count($data->years) > 1, 'sans demande, la page choisit une intervention, et la tête propose plusieurs années') === FALSE) {
			return;
		}

		$asked = (string)$data->cAction->find(fn($eAction) => $eAction->is($eActionDefault) === FALSE)->first()['id'];

		foreach([
			'demandée' => [['action' => $asked], '?action='.$asked],
			'absente' => [[], ''],
			'inconnue' => [['action' => '2147483647'], ''],
			'vide' => [['action' => ''], ''],
			'suivie d\'un texte' => [['action' => $asked.'?month=3'], ''],
		] as $case => [$input, $argument]) {

			[$data, $title] = $this->openPace($input + ['compare' => (string)($data->year - 1)]);

			foreach(array_diff($data->years, [$data->year]) as $year) {

				$url = \structure\StructureUi::urlAnalyzeWorkingTime($this->eStructure, $year, \structure\Member::PACE);

				$this->assertEquals([$url.$argument], array_map(
					fn(\Dom\Element $link) => $link->getAttribute('href'),
					iterator_to_array($this->getServedDocument($title)->querySelectorAll('a[href^="'.$url.'"]'))
				), $year.', intervention '.$case);

			}

		}

	}

	/** Une année sans série n'a aucune productivité, et n'arrête pas l'intervention demandée : le lien d'une autre année la porte encore. */
	public function testAnEmptyYearKeepsTheAskedIntervention(): void {

		$eTask = $this->createDatedTask(ACTION_PLANTATION);

		if($eTask->empty()) {
			return;
		}

		// La tête propose chaque année depuis le premier temps saisi, avec ou sans série
		$yearEmpty = $this->getSeason() - 20;
		$this->createTimesheet($eTask, 1.0, $yearEmpty.'-06-10');

		$asked = (string)$this->getAction(ACTION_PLANTATION)['id'];
		$url = \structure\StructureUi::urlAnalyzeWorkingTime($this->eStructure, $this->getSeason(), \structure\Member::PACE);

		foreach(['demandée' => [['action' => $asked], '?action='.$asked], 'absente' => [[], '']] as $case => [$input, $argument]) {

			[$data, $title] = $this->openPace(['year' => (string)$yearEmpty] + $input);

			$this->assertEquals([$yearEmpty, 0], [$data->year, $data->ccPlant->count()], 'témoin : l\'année ouverte n\'a aucune série');

			$this->assertEquals([$url.$argument], array_map(
				fn(\Dom\Element $link) => $link->getAttribute('href'),
				iterator_to_array($this->getServedDocument($title)->querySelectorAll('a[href^="'.$url.'"]'))
			), 'intervention '.$case);

		}

	}

	/** Des séries sans aucun temps suivi : aucune intervention n'est à lire, et la page dit que le temps manque. */
	public function testSeriesWithoutTimeSayThatTimeIsMissing(): void {

		$cPlant = $this->index($this->buildPlant(1, 'Ail', 480, []));
		$eActionPace = AnalyzeLib::getPaceAction($this->cAction, $cPlant, NULL);

		$this->assertTrue($eActionPace->empty(), 'sans temps, la page ne choisit aucune intervention');

		$getText = fn(\work\Action $eAction) => $this->getPhoneText($this->getPhoneDocument(new AnalyzeUi()->getPace($this->eStructure, [2026], 2026, $this->cAction, $eAction, $cPlant, new \Collection(), NULL))->body);

		$text = $getText($eActionPace);
		$this->assertTrue(str_contains($text, 'Aucun temps de travail saisi en 2026'), 'la page dit l\'absence de temps : '.$text);
		$this->assertFalse(str_contains($text, 'Aucune productivité'), 'et pas celle de productivité : '.$text);

		$text = $getText($this->cAction[self::WEED]);
		$this->assertTrue(str_contains($text, 'Aucune productivité en 2026'), 'témoin : une intervention demandée n\'a pas de productivité : '.$text);

	}

	/** Une récolte dont la quantité n'est pas saisie n'a pas de productivité, et la page ne dit pas qu'elle n'a pas de temps. */
	public function testTimeWithoutQuantityIsNotMissingTime(): void {

		$eTask = $this->createDatedTask(ACTION_RECOLTE);

		if($eTask->empty()) {
			return;
		}

		[$data, , $body] = $this->openPace(['action' => (string)$this->getAction(ACTION_RECOLTE)['id']]);
		$document = $this->getPhoneDocument($body);

		$this->assertTrue($data->ccPlant->contains(fn($ePlant) => ($ePlant['cTask'][$data->eActionPace['id']]['totalTime'] ?? 0) > 0), 'témoin : la page lit un temps de récolte');

		if($this->assertDecorPresent($document->querySelector('tbody > tr') === NULL, 'aucune autre récolte de la saison n\'a de quantité') === FALSE) {
			return;
		}

		$text = $this->getPhoneText($document->body);

		$this->assertTrue(str_contains($text, 'Aucune productivité en '.$data->year), 'la page dit l\'absence de productivité : '.$text);
		$this->assertFalse(str_contains($text, 'Aucun temps'), 'et pas celle du temps : '.$text);

		$textWithoutTime = $this->getPhoneText($this->getPhoneDocument(new AnalyzeUi()->getPace($this->eStructure, [2026], 2026, $this->cAction, new \work\Action(), new \Collection(), new \Collection(), NULL))->body);
		$this->assertTrue(str_contains($textWithoutTime, 'Aucun temps'), 'témoin : sans aucun temps, la page le dit : '.$textWithoutTime);

	}

	/** Une intervention terminée sur une série en place, avec une heure cette année et une l'année d'avant, vide quand le décor manque. */
	private function createDatedTask(string $actionFqn): Task {

		if(($this->requireMember() and $this->requireAction($actionFqn)) === FALSE) {
			return new Task();
		}

		$eSeries = $this->createSeriesBed();
		$this->createPlace($eSeries, $this->getBed(), 20);

		$eCultivation = $this->createCultivation($eSeries);
		$eTask = ($actionFqn === ACTION_RECOLTE) ? $this->createTaskHarvest($eCultivation) : $this->createTask($eCultivation, $actionFqn, Task::DONE);

		// En juin : la semaine d'un premier janvier est celle de l'année d'avant
		$this->createTimesheet($eTask, 1.0);
		$this->createTimesheet($eTask, 1.0, ($this->getSeason() - 1).'-06-10');

		return $eTask;

	}

	/** La productivité de la saison ouverte avec ces paramètres : la donnée de la page, sa tête et son contenu. */
	private function openPace(array $input): array {

		$input += ['id' => (string)$this->eStructure['id'], 'year' => (string)$this->getSeason(), 'category' => \structure\Member::PACE];

		$action = $this->replayPage('series/index', '/ferme/{id}/analyses/planning/{year}/{category}', 'GET', $this->getMember(), $input);

		if($action instanceof \ViewAction === FALSE) {
			throw new \Exception('la productivité ne s\'ouvre pas : '.$this->describeThrown($action));
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		$view = $this->getView('series/index', 'analyzeWorkingTime');
		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);
		$template->setData($data);

		// La vue se joue dans la même requête que la page, dont replayPage() a déjà rendu l'adresse au processus
		$getInitial = $_GET;
		$_GET = $input;

		$level = ob_get_level();
		ob_start();

		try {
			new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);
			$body = ob_get_contents();
		} finally {

			$_GET = $getInitial;

			while(ob_get_level() > $level) {
				ob_end_clean();
			}

		}

		return [$data, $template->mainTitle, $body];

	}

	private function getDocument(\Collection $cPlant, int $action, \Collection $cPlantCompare): \Dom\HTMLDocument {
		return $this->getPhoneDocument(new AnalyzeUi()->getPace($this->eStructure, [2026, 2025], 2026, $this->cAction, $this->cAction[$action], $cPlant, $cPlantCompare, $cPlantCompare->empty() ? NULL : 2025));
	}

	private function getRows(\Collection $cPlant, int $action, \Collection $cPlantCompare = new \Collection()): array {

		$rows = [];

		foreach($this->getDocument($cPlant, $action, $cPlantCompare)->querySelectorAll('tbody > tr') as $row) {
			$rows[] = array_map(fn(string $selector) => $this->getPhoneText($row->querySelector($selector)), ['.util-list-subject', '.util-annotation', '.util-table-stack-action-text', '.util-table-compare-before']);
		}

		return $rows;

	}

}
?>
