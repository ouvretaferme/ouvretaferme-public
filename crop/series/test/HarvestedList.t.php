<?php
namespace series;

/**
 * Deux lectures rassemblent en base les valeurs de nombreuses lignes : la récolte d'une espèce sur toutes ses séries
 * (`\plant\AnalyzeLib::getPlants()`), et les plaques des semis d'une culture dans l'export (`CsvLib`). MySQL coupe un
 * GROUP_CONCAT à `group_concat_max_len` sans erreur, et le json coupé ne se lisait plus. Le test baisse cette limite à
 * son minimum, là où il faudrait une cinquantaine de séries pour l'atteindre, et la rend en sortant.
 *
 * Lancement : dev/test package=series file=HarvestedList
 */
class HarvestedListTest extends SeriesFixtureTest {

	private function withShortConcat(\Closure $closure): mixed {

		$pdo = Cultivation::model()->pdo();
		$pdo->exec('SET SESSION group_concat_max_len = 4');

		try {
			return $closure();
		} finally {
			$pdo->exec('SET SESSION group_concat_max_len = DEFAULT');
		}

	}

	public function testTheHarvestOfAPlantAddsAllItsCultivations(): void {

		$ePlant = $this->createPlant();

		foreach([['kg' => 12.5, 'bunch' => 3], ['kg' => 7.5], NULL] as $harvested) {

			$eCultivation = $this->createCultivation($this->createSeries(), $ePlant);

			Cultivation::model()
				->select(['area', 'harvestedByUnit'])
				->update($eCultivation, ['area' => 100, 'harvestedByUnit' => $harvested]);

		}

		$ePlantNone = $this->createPlant();

		Cultivation::model()->update($this->createCultivation($this->createSeries(), $ePlantNone), ['area' => 100, 'harvestedByUnit' => NULL]);

		$ccCultivation = $this->withShortConcat(fn() => \plant\AnalyzeLib::getPlants($this->eStructure, $this->getSeason(), new \Search()));

		$this->assertEquals(['bunch' => 3.0, 'kg' => 20.0], $ccCultivation[$this->getSeason()][$ePlant['id']]['harvested'], 'la récolte de toutes les cultures');
		$this->assertEquals(NULL, $ccCultivation[$this->getSeason()][$ePlantNone['id']]['harvested'], 'une espèce sans récolte n\'en a pas');

	}

	public function testTheExportReadsTheTrayOfTheFirstSowing(): void {

		if($this->requireAction(ACTION_SEMIS_PEPINIERE) === FALSE) {
			return;
		}

		$eToolFirst = $this->createTray('zzPlaque du premier semis');
		$eToolNext = $this->createTray('zzPlaque des suivants');

		$eCultivation = $this->createCultivation($this->createSeries(), $this->createPlant());
		Cultivation::model()->update($eCultivation, ['seedling' => Cultivation::YOUNG_PLANT]);

		foreach(['-W14' => $eToolNext, '-W12' => $eToolFirst, '-W13' => $eToolNext] as $week => $eTool) {
			$eTask = $this->createTask($eCultivation, ACTION_SEMIS_PEPINIERE, Task::TODO, $this->getSeason().$week);
			Task::model()->update($eTask, ['tools' => [$eTool['id']]]);
		}

		$cSeries = new \Collection([$eCultivation['series']]);

		$output = $this->withShortConcat(function() use($cSeries) {
			$maxVarieties = 0;
			return CsvLib::getExportCultivations($this->eStructure, $this->getSeason(), $maxVarieties, $cSeries);
		});

		$this->assertEquals(1, count($output), 'une ligne pour la culture');
		$this->assertTrue(in_array('zzPlaque du premier semis', $output[0], TRUE), 'la plaque du premier semis : '.json_encode($output[0]));

	}

	/** Une planche de moins d'un demi-mètre carré donne une surface nulle, que le rendement ne divise pas. */
	public function testTheExportOfASeriesWithoutAreaHasNoYield(): void {

		$eSeries = $this->createSeries();
		$eCultivation = $this->createCultivation($eSeries, $this->createPlant());

		Cultivation::model()->update($eCultivation, ['harvestedNormalized' => 12]);

		foreach([[10, '1,2'], [0, NULL]] as [$area, $expected]) {

			Series::model()->update($eSeries, ['area' => $area]);

			$this->assertEquals($expected, $this->getExport($eSeries)[24], 'une série de '.$area.' m²');

		}

	}

	/** Les parts exportées se reprennent dans une autre ferme, qui refuse un total différent de 100. */
	public function testTheExportCompletesThePartsOfALength(): void {

		$eSeries = $this->createSeriesBed();
		$ePlant = $this->createPlant();
		$eCultivation = $this->createCultivation($eSeries, $ePlant);

		Series::model()->update($eSeries, ['length' => 30]);
		Cultivation::model()->update($eCultivation, ['varietiesUnit' => Cultivation::LENGTH]);

		foreach(['zzVariété une', 'zzVariété deux', 'zzVariété trois'] as $name) {
			Slice::model()->update($this->createSlice($eCultivation, $this->createVariety($ePlant, name: $name)), ['partLength' => 10, 'partPercent' => NULL]);
		}

		// Après les 25 colonnes de la culture, chaque variété écrit son nom puis sa part, avec une virgule décimale
		$parts = array_column(array_chunk(array_slice($this->getExport($eSeries), 25), 2), 1);

		$this->assertEquals(3, count($parts), 'une part par variété');
		$this->assertEquals(100.0, array_sum(array_map(fn(string $part): float => \main\CsvLib::formatFloat($part, 3), $parts)), 'trois tiers de la longueur font 100 : '.implode(' + ', $parts));

	}

	private function getExport(Series $eSeries): array {

		$maxVarieties = 0;

		$output = CsvLib::getExportCultivations($this->eStructure, $this->getSeason(), $maxVarieties, new \Collection([$eSeries]));

		$this->assertEquals(1, count($output), 'une ligne pour la culture');

		return $output[0];

	}

	private function createTray(string $name): \work\Tool {

		$eTool = new \work\Tool([
			'structure' => $this->eStructure,
			'name' => $name,
			'action' => $this->getAction(ACTION_SEMIS_PEPINIERE),
			'routineName' => 'tray',
			'routineValue' => ['value' => 104],
			'status' => \work\Tool::ACTIVE,
		]);

		\work\Tool::model()->insert($eTool);

		return $eTool;

	}

}
?>
