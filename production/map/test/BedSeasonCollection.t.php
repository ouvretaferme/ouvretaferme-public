<?php
namespace map;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * « Modifier les saisons d'exploitation » s'ouvre sur les saisons communes aux planches cochées (BedLib::getSeasonCommon()), et
 * n'écrit que la saison qu'on y change (BedLib::getPropertiesUpdateSeason()) : l'autre reste celle de chaque planche. Chaque cas
 * poste ce que le formulaire rendu contient, à la saison près que la personne choisit.
 *
 * Le décor est monté par les Lib dans la transaction de la méthode, sur `FixtureLib::F1`, dont le test pose les saisons ouvertes.
 *
 * Lancement : dev/test package=map file=BedSeasonCollection
 */
class BedSeasonCollectionTest extends \dev\ApiTest {

	use \structure\PageReplayFixture;

	const int FIRST = 2025;
	const int LAST = 2027;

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

	public function testAnUntouchedFormErasesNothing(): void {

		foreach([
			'fin commune' => [[NULL, 2026], [NULL, 2026]],
			'saisons différentes' => [[2025, 2026], [2026, NULL]]
		] as $case => $seasons) {

			$cBed = $this->createBeds($seasons);

			$thrown = $this->send($cBed, []);

			$this->assertEquals(['Bed::season.empty'], $this->getCodes($thrown), $case.' : '.$this->describeThrown($thrown));
			$this->assertEquals($seasons, $this->getStored($cBed), $case.' : enregistrer sans rien toucher garde les saisons de chaque planche');

		}

	}

	public function testTheFormOpensOnTheCommonSeasons(): void {

		$this->assertEquals(['seasonFirst' => '', 'seasonLast' => '2026'], $this->getOpened($this->createBeds([[NULL, 2026], [NULL, 2026]])));
		$this->assertEquals(['seasonFirst' => '2025', 'seasonLast' => BedLib::SEASON_MIXED], $this->getOpened($this->createBeds([[2025, 2026], [2025, NULL]])), 'une fin vide sur une seule planche n\'est pas commune');

	}

	public function testChangingTheFirstSeasonKeepsTheLast(): void {

		$cBed = $this->createBeds([[NULL, 2026], [NULL, 2027]]);

		$this->assertSent($cBed, ['seasonFirst' => '2025']);

		$this->assertEquals([[2025, 2026], [2025, 2027]], $this->getStored($cBed), 'le début change sur les deux planches, la fin reste celle de chacune');

	}

	public function testChangingTheLastSeasonKeepsTheFirst(): void {

		$cBed = $this->createBeds([[2025, 2026], [2026, 2026]]);

		$this->assertSent($cBed, ['seasonLast' => '2027']);

		$this->assertEquals([[2025, 2027], [2026, 2027]], $this->getStored($cBed));

	}

	public function testASeasonIsRemovedOnPurpose(): void {

		$cBed = $this->createBeds([[2025, 2026], [2025, 2027]]);

		$this->assertSent($cBed, ['seasonLast' => '']);

		$this->assertEquals([[2025, NULL], [2025, NULL]], $this->getStored($cBed), '« la disparition du jardin » choisie retire la fin de chaque planche');

	}

	public function testABedCannotEndBeforeItStarts(): void {

		$seasons = [[2025, 2025], [2027, 2027]];
		$cBed = $this->createBeds($seasons);

		foreach([
			'Bed::seasonLast.bed' => [['seasonLast' => '2026'], 'La planche s2 commence en 2027, après la dernière saison choisie.'],
			'Bed::seasonFirst.bed' => [['seasonFirst' => '2026'], 'La planche s1 finit en 2025, avant la première saison choisie.']
		] as $code => [$input, $message]) {

			$thrown = $this->send($cBed, $input);

			$this->assertEquals([$code], $this->getCodes($thrown), $this->describeThrown($thrown));
			$this->assertEquals([$message], array_column($thrown->getFailWatch()->format(), 1), $code);
			$this->assertEquals($seasons, $this->getStored($cBed), $code.' : rien n\'est écrit');

		}

	}

	private function assertSent(\Collection $cBed, array $input): void {

		$thrown = $this->send($cBed, $input);

		$this->assertTrue($thrown instanceof \ViewAction, $this->describeThrown($thrown));

	}

	/** Poste le formulaire tel qu'il s'ouvre, avec les seules saisons que la personne change. */
	private function send(\Collection $cBed, array $input): \Throwable {

		return $this->replayPost('/map/bed:doUpdateSeasonCollection', $input + $this->getOpened($cBed) + $this->getSelection($cBed));

	}

	/** Les deux saisons que le navigateur posterait sans qu'on touche au panneau rendu : l'option choisie, sinon la première. */
	private function getOpened(\Collection $cBed): array {

		$data = new \stdClass();

		$thrown = $this->replayPage('/map/bed:updateSeasonCollection', NULL, 'GET', \user\ConnectionLib::getOnline(), $this->getSelection($cBed), data: $data);

		$this->assertTrue($thrown instanceof \ViewAction, $this->describeThrown($thrown));

		$document = new \DOMDocument();
		$document->loadHTML('<?xml encoding="UTF-8">'.new BedUi()->updateSeasonCollection($data->season, $data->ePlot, $data->cBed, $data->eBedSeason, $data->origin)->body, LIBXML_NOERROR);

		$opened = [];

		foreach($document->getElementsByTagName('select') as $select) {

			$options = iterator_to_array($select->getElementsByTagName('option'));
			$option = array_find($options, fn(\DOMElement $option) => $option->hasAttribute('selected')) ?? $options[0];

			$opened[$select->getAttribute('name')] = $option->getAttribute('value');

		}

		$this->assertEquals(['seasonFirst', 'seasonLast'], array_keys($opened));

		return $opened;

	}

	private function getSelection(\Collection $cBed): array {

		return [
			'structure' => (string)$this->eStructure['id'],
			'plot' => (string)$cBed->first()['plot']['id'],
			'season' => (string)self::LAST,
			'origin' => PlanUi::VIEW_PLAN,
			'ids' => array_map(strval(...), $cBed->getIds())
		];

	}

	private function getCodes(\Throwable $thrown): array {
		return ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : [];
	}

	private function getStored(\Collection $cBed): array {

		$seasons = [];

		foreach(Bed::model()
			->select(['seasonFirst', 'seasonLast'])
			->whereId('IN', $cBed)
			->sort(['id' => SORT_ASC])
			->getCollection() as $eBed) {
			$seasons[] = [$eBed['seasonFirst'], $eBed['seasonLast']];
		}

		return $seasons;

	}

	private function createBeds(array $seasons): \Collection {

		$eZone = new Zone([
			'name' => 'Parcelle des saisons '.uniqid(),
			'structure' => $this->eStructure,
			'area' => 10000,
			'coordinates' => NULL,
			'seasonFirst' => NULL,
			'seasonLast' => NULL
		]);

		// Sans build(), qui jugerait le nom et la surface : le cas ne lit que les saisons
		ZoneLib::create($eZone);

		$ePlot = new Plot([
			'name' => 'Jardin des saisons',
			'zone' => $eZone,
			'mode' => Plot::OPEN_FIELD,
			'area' => 100,
			'coordinates' => NULL,
			'seasonFirst' => NULL,
			'seasonLast' => NULL
		]);

		// Sans build(), qui jugerait le nom et la surface : le cas ne lit que les saisons
		PlotLib::create($ePlot);

		$cBed = new \Collection();

		foreach($seasons as $position => [$seasonFirst, $seasonLast]) {

			$eBed = new Bed([
				'name' => 's'.($position + 1),
				'plot' => $ePlot,
				'zoneFill' => FALSE,
				'plotFill' => FALSE,
				'length' => 20,
				'width' => 80,
				'alleyWidth' => NULL,
				'seasonFirst' => $seasonFirst,
				'seasonLast' => $seasonLast
			]);

			// Sans build(), qui jugerait les dimensions : le cas ne lit que les saisons
			BedLib::create($eBed);

			$cBed[] = $eBed;

		}

		return $cBed;

	}

}
?>
