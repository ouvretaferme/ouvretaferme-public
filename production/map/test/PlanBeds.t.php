<?php
namespace map;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le tableau des planches d'un jardin, sur le plan (PlanUi::getBedsByTable()) : au téléphone, chaque planche réunit sous son
 * nom ses dimensions, son passe-pied et ses saisons, que la tête du tableau nomme une fois, et son rang ouvre sa propre
 * modification. Un observateur y lit les mêmes valeurs, sans lien, ni case, ni menu. Un jardin qui perd sa dernière planche
 * perd son tableau. Dans les quatre formulaires qui règlent les saisons d'exploitation (SeasonUi::getField()), chacune des deux
 * saisons reçoit ses propres refus.
 *
 * Le décor est monté par les Lib dans la transaction de la méthode, sur `FixtureLib::F1`, dont le test pose les saisons ouvertes.
 *
 * Lancement : dev/test package=map file=PlanBeds
 */
class PlanBedsTest extends \dev\ApiTest {

	use \structure\PageReplayFixture;

	const int FIRST = 2025;
	const int LAST = 2027;

	const string OBSERVER = 'decor.f1.observateur@example.org';

	protected function getTransactionModel(): \ModuleModel {
		return new ZoneModel();
	}

	public function setUp(): void {

		parent::setUp();

		// Une parcelle et un jardin portent leur auteur (SPECIAL(user)), qu'aucune session ne pose en ligne de commande
		\user\ConnectionLib::setOnline($this->getAdmin());

		// Sans build(), qui n'ouvre qu'une saison à la fois : les cas se jouent sur trois saisons, quelles que soient celles du décor
		ConfigurationLib::updateProperties($this->eStructure, ['seasonFirst' => self::FIRST, 'seasonLast' => self::LAST]);

	}

	/** Le rollback du cas ne défait pas la mémoire de `conf()`. */
	public function tearDown(): void {

		parent::tearDown();

		ConfigurationLib::forget($this->eStructure);

	}

	public function testEachBedGathersItsOwnValues(): void {

		$ePlot = $this->createPlot();

		$this->createBed($ePlot, 'b1', 20, 80, 40, 2026, 2027);
		$this->createBed($ePlot, 'b2', 12, 120, NULL, NULL, NULL);
		$this->createBed($ePlot, 'b3', 25, 75, NULL, 2026, NULL);

		$expected = [
			'b1' => '20 m × 80 cm · 40 cm · 2026 - 2027',
			'b2' => '12 m × 120 cm',
			'b3' => '25 m × 75 cm · Depuis 2026',
		];

		foreach(['gestionnaire' => $this->getAdmin(), 'observateur' => $this->getObserver()] as $role => $eUser) {

			$gathered = [];

			foreach($this->getRows($this->getTable($ePlot, $eUser)) as $row) {

				$texts = $this->getTexts($row->querySelectorAll('td'));
				$name = array_find($texts, fn(string $text) => array_key_exists($text, $expected));

				$gathered[$name] = array_find($texts, fn(string $text) => str_contains($text, ' × '));

			}

			$this->assertEquals($expected, $gathered, $role);

		}

	}

	public function testTheHeadNamesOnlyTheValuesTheBedsCarry(): void {

		foreach([
			'Longueur × largeur' => [NULL, NULL, NULL],
			'Longueur × largeur · Passe-pied' => [40, NULL, NULL],
			'Longueur × largeur · Saisons' => [NULL, NULL, 2027],
			'Longueur × largeur · Passe-pied · Saisons' => [40, 2026, NULL]
		] as $named => [$alleyWidth, $seasonFirst, $seasonLast]) {

			$ePlot = $this->createPlot();

			// La première planche ne porte que ses dimensions : la seconde suffit à faire nommer sa valeur
			$this->createBed($ePlot, 'b1', 20, 80, NULL, NULL, NULL);
			$this->createBed($ePlot, 'b2', 20, 80, $alleyWidth, $seasonFirst, $seasonLast);

			$heads = $this->getTexts($this->getTable($ePlot, $this->getAdmin())->querySelectorAll('th div'));

			$this->assertEquals([$named], $heads);

		}

	}

	public function testEachRowOpensItsOwnBed(): void {

		$ePlot = $this->createPlot();

		$beds = [
			'b1' => $this->createBed($ePlot, 'b1', 20, 80, 40, NULL, NULL)['id'],
			'b2' => $this->createBed($ePlot, 'b2', 12, 120, 40, NULL, NULL)['id'],
		];

		$opened = [];
		$checked = [];

		foreach($this->getRows($this->getTable($ePlot, $this->getAdmin())) as $row) {

			$name = array_find($this->getTexts($row->querySelectorAll('td')), fn(string $text) => array_key_exists($text, $beds));

			foreach($row->querySelectorAll('a[href^="/map/bed:update?"]') as $link) {
				parse_str(parse_url($link->getAttribute('href'), PHP_URL_QUERY), $query);
				$opened[$name][] = [(int)$query['structure'], (int)$query['id'], (int)$query['season']];
			}

			foreach($row->querySelectorAll('input[name="ids[]"]') as $input) {
				$checked[$name][] = (int)$input->getAttribute('value');
			}

		}

		// Le crayon du téléphone et celui de l'ordinateur
		$this->assertEquals(array_map(fn(int $id) => array_fill(0, 2, [$this->eStructure['id'], $id, self::LAST]), $beds), $opened);
		$this->assertEquals(array_map(fn(int $id) => [$id], $beds), $checked);

	}

	public function testAnObserverReadsWithoutAnyGesture(): void {

		$ePlot = $this->createPlot();

		$this->createBed($ePlot, 'b1', 20, 80, 40, NULL, NULL);

		// Le menu des planches cochées suit le tableau dans son formulaire, qui porte aussi des champs cachés pour tous
		$gestures = fn(\user\User $eUser) => $this->getForm($ePlot, $eUser)->querySelectorAll('a, button, select, input:not([type="hidden"]), [onclick], [data-ajax], [data-ajax-submit], [data-dropdown]')->length;

		$this->assertTrue($gestures($this->getAdmin()) > 0, 'témoin : le gestionnaire a des gestes dans le même tableau');
		$this->assertEquals(1, count($this->getRows($this->getTable($ePlot, $this->getObserver()))), 'témoin : l\'observateur lit la planche');
		$this->assertEquals(0, $gestures($this->getObserver()));

	}

	public function testTheTableLeavesWithTheLastBed(): void {

		$ePlot = $this->createPlot();
		$eBed = $this->createBed($ePlot, 'b1', 20, 80, 40, NULL, NULL);

		$read = function() use($ePlot): array {

			$document = $this->getPlan($ePlot, $this->getAdmin());

			return [
				'jardin' => $document->querySelectorAll('[data-plot="'.$ePlot['id'].'"]')->length,
				'tête' => $document->querySelectorAll('table thead tr')->length,
				'planches cochables' => array_map(fn(\Dom\Element $input) => (int)$input->getAttribute('value'), iterator_to_array($document->querySelectorAll('table input[name="ids[]"]'))),
				'case qui coche tout' => $document->querySelectorAll('table thead input[type="checkbox"]')->length,
			];

		};

		$this->assertEquals(['jardin' => 1, 'tête' => 1, 'planches cochables' => [$eBed['id']], 'case qui coche tout' => 1], $read(), 'une seule planche');

		$thrown = $this->replayPost('/map/bed:doDelete', [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$eBed['id'],
			'season' => (string)self::LAST
		]);

		$this->assertTrue($thrown instanceof \ViewAction, $this->describeThrown($thrown));
		$this->assertEquals(0, Bed::model()->wherePlot($ePlot)->wherePlotFill(FALSE)->count(), 'la planche est supprimée');

		$this->assertEquals(['jardin' => 1, 'tête' => 0, 'planches cochables' => [], 'case qui coche tout' => 0], $read(), 'plus aucune planche, le tableau toujours demandé par l\'adresse');

	}

	public function testEachSeasonReceivesItsOwnRefusal(): void {

		$ePlot = $this->createPlot();
		$eBed = $this->createBed($ePlot, 'b1', 20, 80, 40, 2025, 2026);

		foreach([
			'une planche' => ['map/bed', 'update', ['id' => $eBed['id']]],
			'des planches' => ['map/bed', 'updateSeasonCollection', ['plot' => $ePlot['id'], 'ids' => [$eBed['id']], 'origin' => PlanUi::VIEW_PLAN]],
			'un jardin' => ['map/plot', 'update', ['id' => $ePlot['id'], 'origin' => PlanUi::VIEW_PLAN]],
			'une parcelle' => ['map/zone', 'update', ['id' => $ePlot['zone']['id'], 'origin' => PlanUi::VIEW_PLAN]],
		] as $case => [$page, $name, $input]) {

			$wrappers = [];

			foreach($this->getPanel($page, $name, $input)->querySelectorAll('select[name^="season"]') as $select) {

				// Un refus s'écrit dans chaque conteneur dont le `data-wrapper` nomme la propriété refusée (lime.js)
				for($node = $select; $node instanceof \Dom\Element; $node = $node->parentElement) {
					if(($node->getAttribute('data-wrapper') ?? '') !== '') {
						$wrappers[$select->getAttribute('name')][] = $node->getAttribute('data-wrapper');
					}
				}

			}

			$this->assertEquals(['seasonFirst' => ['seasonFirst'], 'seasonLast' => ['seasonLast']], $wrappers, $case);

		}

	}

	private function getObserver(): \user\User {

		$eUser = \user\UserLib::getByEmail(self::OBSERVER);

		$this->assertDecorPresent($eUser->notEmpty(), 'l\'observateur de F1');

		return $eUser;

	}

	/** Le formulaire du tableau, avec ce qui suit les planches. */
	private function getForm(Plot $ePlot, \user\User $eUser): \Dom\Element {
		return $this->getTable($ePlot, $eUser)->closest('form') ?? throw new \Exception('Le tableau des planches n\'est pas dans un formulaire');
	}

	/** Le tableau ouvert sur le plan, tel que la page le rend à cette personne. */
	private function getTable(Plot $ePlot, \user\User $eUser): \Dom\Element {

		$tables = $this->getPlan($ePlot, $eUser)->querySelectorAll('table');

		if($tables->length !== 1) {
			throw new \Exception('Un seul tableau attendu sur le plan, '.$tables->length.' rendu(s)');
		}

		return $tables->item(0);

	}

	/** Le plan que la page rend à cette personne, à l'adresse qui demande le tableau de ce jardin. */
	private function getPlan(Plot $ePlot, \user\User $eUser): \Dom\HTMLDocument {

		$thrown = $this->replayPage('/ferme/'.$this->eStructure['id'].'/plan/'.self::LAST, NULL, 'GET', $eUser, [
			'zone' => (string)$ePlot['zone']['id'],
			'plot' => (string)$ePlot['id'],
			'table' => '1'
		], rethrow: TRUE);

		if($thrown instanceof \ViewAction === FALSE) {
			throw new \Exception($this->describeThrown($thrown));
		}

		// La vue juge les droits de la personne en ligne, et le rejeu vient de rendre la sienne au test
		\user\ConnectionLib::setOnline($eUser);

		try {
			$html = $this->renderReplayed($thrown, 'map/map', 'plan');
		} finally {
			\user\ConnectionLib::setOnline($this->getAdmin());
		}

		return $this->getDocument($html);

	}

	/** Le panneau d'un formulaire. Sa vue le rend sans rien imprimer, et renderReplayed() ne garde que ce qui s'imprime. */
	private function getPanel(string $page, string $name, array $input): \Dom\HTMLDocument {

		$data = new \stdClass();

		$thrown = $this->replayPage('/'.$page.':'.$name, NULL, 'GET', $this->getAdmin(), $input + [
			'structure' => (string)$this->eStructure['id'],
			'season' => (string)self::LAST
		], data: $data, rethrow: TRUE);

		if($thrown instanceof \ViewAction === FALSE) {
			throw new \Exception($this->describeThrown($thrown));
		}

		$view = $this->getView($page, $name);
		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);

		return $this->getDocument(new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template)->body);

	}

	private function getDocument(string $html): \Dom\HTMLDocument {
		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html.'</body>', LIBXML_NOERROR);
	}

	/** @return \Dom\Element[] */
	private function getRows(\Dom\Element $table): array {
		return iterator_to_array($table->querySelectorAll('tbody > tr'));
	}

	/** @return string[] */
	private function getTexts(\Dom\NodeList $nodes): array {
		return array_map(fn(\Dom\Element $node) => trim(preg_replace('/\s+/u', ' ', $node->textContent)), iterator_to_array($nodes));
	}

	private function createPlot(): Plot {

		$eZone = new Zone([
			'name' => 'Parcelle des planches '.uniqid(),
			'structure' => $this->eStructure,
			'area' => 10000,
			'coordinates' => NULL,
			'seasonFirst' => NULL,
			'seasonLast' => NULL
		]);

		// Sans build(), qui jugerait le nom et la surface : le cas ne lit que les planches
		ZoneLib::create($eZone);

		$ePlot = new Plot([
			'name' => 'Jardin des planches',
			'zone' => $eZone,
			'mode' => Plot::OPEN_FIELD,
			'area' => 1000,
			'coordinates' => NULL,
			'seasonFirst' => NULL,
			'seasonLast' => NULL
		]);

		// Sans build(), qui jugerait le nom et la surface : le cas ne lit que les planches
		PlotLib::create($ePlot);

		return $ePlot;

	}

	private function createBed(Plot $ePlot, string $name, int $length, int $width, ?int $alleyWidth, ?int $seasonFirst, ?int $seasonLast): Bed {

		$eBed = new Bed([
			'name' => $name,
			'plot' => $ePlot,
			'zoneFill' => FALSE,
			'plotFill' => FALSE,
			'length' => $length,
			'width' => $width,
			'alleyWidth' => $alleyWidth,
			'seasonFirst' => $seasonFirst,
			'seasonLast' => $seasonLast
		]);

		// Sans build(), qui refuserait une saison hors de celles que la structure ouvre : le cas les choisit
		BedLib::create($eBed);

		return $eBed;

	}

}
?>
