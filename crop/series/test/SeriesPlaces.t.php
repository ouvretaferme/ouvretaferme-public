<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Ce que la fiche d'une série et le panneau d'une intervention disent de l'assolement : l'emplacement, ce que la série
 * en occupe, le total et l'objectif, les milliers séparés. Et la liste de la pépinière, dont chaque rang ouvre sa série.
 *
 * Les valeurs se lisent dans l'ordre du rang, chacune une fois, sans leurs séparateurs : la disposition se juge à
 * l'écran.
 *
 * Lancement : dev/test package=series file=SeriesPlaces
 */
class SeriesPlacesTest extends SeriesFixtureTest {

	use \structure\PageReplayFixture;

	/**
	 * Une planche de 1 500 m occupée sur 1 200 m et une planche entière de 40 m, dans deux jardins : 80 cm de planche et
	 * 40 cm d'allée, soit 1 440 m² et 48 m², pour un objectif de 2 000 m.
	 */
	public function testBeds(): void {

		$eSeries = $this->createSeriesBed();
		// Sans build() : l'objectif d'une série du décor est de 100 m, sous les milliers que le cas éprouve
		Series::model()->update($eSeries, ['lengthTarget' => 2000]);

		$eBedLong = $this->createBed(length: 1500);
		$eBedShort = $this->createBed($this->createPlot(), length: 40);

		$this->createPlace($eSeries, $eBedLong, 1200);
		$this->createPlace($eSeries, $eBedShort, 40);

		$eSeries = SeriesLib::getById($eSeries['id']);
		$rows = $this->getRows(new SeriesUi()->getPlace('series', $eSeries, PlaceLib::getByElement($eSeries)));

		$expected = [
			$this->describe($eBedLong, '80 % 1 200 mL x 80 cm (1 440 m²)'),
			$this->describe($eBedShort, '100 % 40 mL x 80 cm (48 m²)'),
		];

		$total = array_pop($rows);
		sort($expected);
		sort($rows);

		$this->assertEquals($expected, $rows, 'chaque planche dit sa parcelle, son jardin, son occupation, sa longueur et sa surface');
		$this->assertEquals('Total 1 240 mL (1 488 m²) 62 % de l\'objectif', $total, 'le total des deux planches, face à l\'objectif');

		$this->assertHead($eSeries, ['Objectif de 2 000 mL', 'Actuellement 1 240 mL']);

	}

	/**
	 * Un seul emplacement est son propre total, et sans objectif rien ne s'y compare.
	 */
	public function testTotal(): void {

		$eSeries = $this->createSeriesBed();
		// Sans build() : le cas veut une série sans objectif, que le décor pose
		Series::model()->update($eSeries, ['lengthTarget' => NULL]);

		$eBed = $this->createBed(length: 20);
		$this->createPlace($eSeries, $eBed, 20);

		$getRows = function() use($eSeries): array {
			$eSeriesRead = SeriesLib::getById($eSeries['id']);
			return $this->getRows(new SeriesUi()->getPlace('series', $eSeriesRead, PlaceLib::getByElement($eSeriesRead)));
		};

		$this->assertEquals([$this->describe($eBed, '100 % 20 mL x 80 cm (24 m²)')], $getRows(), 'une planche seule, sans total');

		$this->createPlace($eSeries, $this->createBed(length: 30), 30);

		$rows = $getRows();

		$this->assertEquals([3, 'Total 50 mL (60 m²)'], [count($rows), end($rows)], 'deux planches et leur total, sans objectif');

	}

	/**
	 * Une série en surface libre n'a pas de planche à nommer : ses rangs partent de la parcelle, et son objectif est une
	 * surface.
	 */
	public function testBlock(): void {

		$eSeries = $this->createSeries();
		// Sans build() : l'objectif se compare aux surfaces que le cas pose
		Series::model()->update($eSeries, ['areaTarget' => 20000]);

		$eBedLarge = $this->createBed(length: 1000, width: 1000);
		$eBedSmall = $this->createBed($this->createPlot(), length: 10, width: 1000);

		$this->createPlace($eSeries, $eBedLarge, 5000);
		$this->createPlace($eSeries, $eBedSmall, 100);

		$eSeries = SeriesLib::getById($eSeries['id']);
		$rows = $this->getRows(new SeriesUi()->getPlace('series', $eSeries, PlaceLib::getByElement($eSeries)));

		$expected = [
			$this->describe($eBedLarge, '50 % (5 000 m²)', hasBed: FALSE),
			$this->describe($eBedSmall, '100 % (100 m²)', hasBed: FALSE),
		];

		$total = array_pop($rows);
		sort($expected);
		sort($rows);

		$this->assertEquals($expected, $rows, 'chaque emplacement dit sa parcelle, son jardin, son occupation et sa surface');
		$this->assertEquals('Total (5 100 m²) 26 % de l\'objectif', $total, 'le total des surfaces, face à l\'objectif');

		$this->assertHead($eSeries, ['Objectif de 20 000 m²', 'Actuellement 5 100 m²']);

	}

	/** Une intervention hors série dit où elle se fait, sans surface ni total. */
	public function testTask(): void {

		if($this->assertDecorPresent($this->requireAction(ACTION_PLANTATION), 'l\'action plantation de la structure du décor') === FALSE) {
			return;
		}

		$eTask = $this->createTaskOutOfSeries();
		$eBed = $this->createBed();
		$eBedOther = $this->createBed();

		$cPlace = new \Collection();

		foreach([$eBed, $eBedOther] as $eBedPlace) {
			$cPlace->append(new Place([
				'zone' => \map\ZoneLib::getById($eBedPlace['zone']['id']),
				'plot' => \map\PlotLib::getById($eBedPlace['plot']['id']),
				'bed' => $eBedPlace,
			]));
		}

		$this->assertEquals(
			[$this->describe($eBed, ''), $this->describe($eBedOther, '')],
			$this->getRows(new SeriesUi()->getPlace('task', $eTask, $cPlace)),
			'chaque planche dit sa parcelle et son jardin'
		);

	}

	/**
	 * Chaque rang de la pépinière ouvre sa série par le nom de son espèce, y compris le rang sans plateau, dont le bouton
	 * « Voir la série » ne se montre qu'au bureau.
	 */
	public function testNurseryRow(): void {

		if($this->assertDecorPresent($this->requireMember() and $this->requireAction(ACTION_SEMIS_PEPINIERE) and $this->requireAction(ACTION_PLANTATION), 'un membre et les actions semis en pépinière et plantation de la structure du décor') === FALSE) {
			return;
		}

		$season = $this->getSeason();
		$expected = [];

		foreach(['Série de la pépinière un', 'Série de la pépinière deux'] as $name) {

			$ePlant = $this->createPlant();
			$eSeries = $this->createSeriesBed($name);
			$eCultivation = $this->createCultivation($eSeries, $ePlant);
			// Sans build(), qui lirait l'implantation dans le formulaire de la culture : le cas ne veut qu'une culture élevée en plants
			Cultivation::model()->update($eCultivation, ['seedling' => Cultivation::YOUNG_PLANT, 'seedlingSeeds' => 1]);

			$this->createTask($eCultivation, ACTION_SEMIS_PEPINIERE, Task::TODO, $season.'-W10');
			$this->createTask($eCultivation, ACTION_PLANTATION, Task::TODO, $season.'-W16');

			$expected[$ePlant['name']] = SeriesUi::url($eSeries);

		}

		$action = $this->replayPage('series/nursery', '/ferme/{id}/pepiniere/{season}', 'GET', $this->getMember(), [
			'id' => (string)$this->eStructure['id'],
			'season' => (string)$season,
			'week' => $season.'-W12',
		]);

		if($this->assertTrue($action instanceof \ViewAction, 'la pépinière s\'ouvre : '.$this->describeThrown($action)) === FALSE) {
			return;
		}

		$document = \Dom\HTMLDocument::createFromString($this->renderReplayed($action, 'series/nursery', 'nursery'), LIBXML_NOERROR);
		$urls = [];

		foreach($document->querySelectorAll('a[href]') as $link) {

			$name = trim($link->textContent);

			if(isset($expected[$name])) {
				$urls[$name] = $link->getAttribute('href');
			}

		}

		ksort($expected);
		ksort($urls);

		$this->assertEquals($expected, $urls, 'le nom de chaque espèce ouvre sa série');

	}

	/** Ce qu'un rang de l'assolement doit dire de cette planche. */
	private function describe(\map\Bed $eBed, string $size, bool $hasBed = TRUE): string {

		$values = [
			$hasBed ? $eBed['name'] : '',
			\map\ZoneLib::getById($eBed['zone']['id'])['name'],
			\map\PlotLib::getById($eBed['plot']['id'])['name'],
			$size,
		];

		return implode(' ', array_filter($values, fn(string $value) => $value !== ''));

	}

	private function assertHead(Series $eSeries, array $expected): void {

		$text = $this->getText(new SeriesUi()->updatePlace($eSeries, PlaceLib::getByElement($eSeries)));

		foreach($expected as $value) {
			$this->assertTrue(str_contains($text, $value), 'la tête de l\'assolement dit « '.$value.' » : '.mb_substr($text, 0, 200));
		}

	}

	/** Le texte de chaque rang, celui des titres écarté. */
	private function getRows(string $html): array {

		$rows = [];

		foreach(\Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->body->firstElementChild->children as $row) {
			$rows[] = $this->getText($row->innerHTML);
		}

		return array_slice($rows, 1);

	}

	private function getText(string $html): string {

		$text = html_entity_decode(strip_tags(str_replace('<', ' <', $html)));
		$text = preg_replace('/[\s\x{00A0}\x{202F}·]+/u', ' ', $text);

		return trim($text);

	}

}
?>
