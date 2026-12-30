<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Une espèce pérenne citée par un fichier de plan de culture n'est pas importée, comme l'aperçu l'annonce.
 *
 * L'aperçu écrivait « Culture pérenne non importée » sur sa ligne, et l'envoi la créait quand même, dans une série
 * annuelle.
 *
 * La copie du plan d'une ferme n'est pas concernée : l'export écarte déjà les séries pérennes, et une espèce pérenne
 * menée en série annuelle, comme un fraisier replanté chaque année, arrive telle que sa ferme l'a saisie.
 *
 * Lancement : dev/test package=series file=CsvImportPerennial
 */
class CsvImportPerennialTest extends SeriesFixtureTest {

	use \structure\PageReplayFixture;

	private const ANNUAL = 'zzImport espèce annuelle';
	private const PERENNIAL = 'zzImport espèce pérenne';
	private const SERIES = 'zzImport pérenne ';

	public function setUp(): void {

		parent::setUp();

		foreach([self::ANNUAL => \plant\Plant::ANNUAL, self::PERENNIAL => \plant\Plant::PERENNIAL] as $name => $cycle) {
			// Sans build() : le décor renomme l'espèce qu'il vient de créer, et son cycle ne se choisit plus ensuite
			\plant\Plant::model()->update($this->createPlant(), ['name' => $name, 'cycle' => $cycle]);
		}

	}

	public function tearDown(): void {

		CsvLib::reset($this->eStructure);

		parent::tearDown();

	}

	private function getImport(array $list): array {

		$import = [];

		foreach($list as $name => $species) {

			$import[] = [
				'series' => [
					'season' => $this->getSeason(),
					'name' => self::SERIES.$name,
					'mode' => Series::OPEN_FIELD,
					'use' => Series::BLOCK,
					'bed_length' => NULL,
					'block_area' => 100,
					'finished' => FALSE,
				],
				'cultivations' => array_map(fn(string $name) => [
					'species' => $name,
					'planting_type' => NULL,
					'seeds_per_hole' => NULL,
					'young_plants_tray' => NULL,
					'young_plants_tray_size' => NULL,
					'sowing_date' => NULL,
					'planting_date' => NULL,
					'first_harvest_date' => NULL,
					'last_harvest_date' => NULL,
					'block_density' => NULL,
					'block_spacing_rows' => NULL,
					'block_spacing_plants' => NULL,
					'bed_density' => NULL,
					'bed_rows' => NULL,
					'bed_spacing_plants' => NULL,
					'harvest_unit' => Cultivation::KG,
					'yield_expected_area' => NULL,
					'yield_expected_length' => NULL,
					'varieties_unit' => Cultivation::PERCENT,
					'varieties' => [],
				], $species),
			];

		}

		return $import;

	}

	/** Dépose le fichier là où l'écran de téléversement le range, puis envoie l'aperçu. */
	private function send(array $list): string {

		\Cache::redis()->set('import-cultivations-'.$this->eStructure['id'], $this->getImport($list));

		$action = $this->replayPage('series/csv', 'doCreateCultivations', 'POST', \user\ConnectionLib::getOnline(), ['id' => $this->eStructure['id']]);

		if($this->assertTrue($action instanceof \RedirectAction, 'l\'envoi ne redirige pas, '.get_debug_type($action)) === FALSE) {
			return '';
		}

		return new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($action);

	}

	/** Les espèces de chaque série écrite, `[nom de la série => [espèce, …]]`. */
	private function getWritten(): array {

		$written = [];

		$cCultivation = Cultivation::model()
			->select([
				'series' => ['name'],
				'plant' => ['name']
			])
			->whereSeries('IN', Series::model()
				->select('id')
				->whereStructure($this->eStructure)
				->whereName('LIKE', self::SERIES.'%')
				->getCollection())
			->sort(['id' => SORT_ASC])
			->getCollection();

		foreach($cCultivation as $eCultivation) {
			$written[mb_substr($eCultivation['series']['name'], mb_strlen(self::SERIES))][] = $eCultivation['plant']['name'];
		}

		ksort($written);

		return $written;

	}

	public function testPerennialSpeciesIsNotImported(): void {

		$url = $this->send([
			'annuelle' => [self::ANNUAL],
			'mixte' => [self::ANNUAL, self::PERENNIAL],
			'pérenne' => [self::PERENNIAL],
		]);

		$this->assertTrue(str_ends_with($url, '&created'), 'l\'import n\'aboutit pas, '.$url);
		$this->assertEquals(['annuelle' => [self::ANNUAL], 'mixte' => [self::ANNUAL]], $this->getWritten());

	}

	public function testFileWithOnlyPerennialSpeciesIsNotSaidImported(): void {

		$url = $this->send(['pérenne' => [self::PERENNIAL]]);

		$this->assertEquals('/series/csv:importCultivations?id='.$this->eStructure['id'], $url, 'l\'envoi se dit réussi');
		$this->assertEquals([], $this->getWritten());

	}

	public function testPreviewCountsWhatIsImported(): void {

		$data = CsvLib::getCultivationsFromImport($this->eStructure, $this->getImport([
			'annuelle' => [self::ANNUAL],
			'mixte' => [self::ANNUAL, self::PERENNIAL],
			'pérenne' => [self::PERENNIAL],
		]));

		$this->assertEquals(0, $data['errorsCount']);
		$this->assertEquals(2, $data['seriesCount']);
		$this->assertEquals([self::PERENNIAL], array_values($data['infoGlobal']['speciesPerennial']));

	}

	public function testCopyKeepsPerennialSpeciesOfAnnualSeries(): void {

		$data = CsvLib::getCultivationsFromImport($this->eStructure, $this->getImport(['copie' => [self::PERENNIAL]]), fromStructure: TRUE);

		$this->assertEquals([], $data['infoGlobal']['speciesPerennial'], 'la copie annonce une culture écartée');
		$this->assertEquals(1, $data['seriesCount']);

		CsvLib::importCultivations($this->eStructure, $data['import'], reset: FALSE);

		$this->assertEquals(['copie' => [self::PERENNIAL]], $this->getWritten());

	}

}
?>
