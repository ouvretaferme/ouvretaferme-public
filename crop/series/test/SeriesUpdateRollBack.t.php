<?php
namespace series;

/**
 * Modifier la série avec deux productions neuves dont la première est refusée : `CultivationLib::create()` défait sa
 * transaction par `rollBack()`, qui remet la pile du serveur à 0 quel que soit l'étage (`Module::rollBack()`), donc
 * aussi celle de `SeriesLib::updateWithCultivations()`. La production suivante ne doit pas s'écrire hors d'elle, en
 * autocommit, sur une série dont le reste des changements vient d'être défait.
 *
 * La série semée par le cas survit à l'annulation (`openTestTransaction()`, `framework/core/Module.php`) : elle garde sa
 * production d'origine, et elle seule.
 *
 * Lancement : dev/test package=series file=SeriesUpdateRollBack
 */
class SeriesUpdateRollBackTest extends SeriesFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new SeriesModel();
	}

	/** Une production neuve de la série, construite comme la frise la prépare. */
	private function buildCultivation(Series $eSeries, \plant\Plant $ePlant): Cultivation {

		return new Cultivation([
			'structure' => $this->eStructure,
			'season' => $eSeries['season'],
			'series' => $eSeries,
			'sequence' => new \sequence\Sequence(),
			'crop' => new \sequence\Crop(),
			'plant' => $ePlant,
			'distance' => Cultivation::SPACING,
			'rows' => NULL,
			'rowSpacing' => NULL,
			'plantSpacing' => NULL,
			'density' => NULL,
			'varietiesUnit' => Cultivation::PERCENT,
			'varietiesTool' => new \work\Tool(),
			'mainUnit' => Cultivation::KG,
			'harvestPeriodExpected' => Cultivation::MONTH,
			'cSlice' => new \Collection(),
		]);

	}

	public function testRefusedCultivationStopsTheNextOnes(): void {

		$eCultivation = $this->getCultivation();

		$eSeries = Series::model()
			->select(Series::getSelection())
			->whereId($eCultivation['series']['id'])
			->get();

		$ePlantOther = $this->createPlant();

		// La première production reprend l'espèce déjà posée sur la série, refusée par l'unicité (series, plant)
		$cCultivationCreate = new \Collection([
			$this->buildCultivation($eSeries, $eCultivation['plant']),
			$this->buildCultivation($eSeries, $ePlantOther),
		]);

		$eSeries['name'] = 'Série renommée '.uniqid();

		$action = NULL;

		try {
			SeriesLib::updateWithCultivations($eSeries, ['name'], new \Collection(), $cCultivationCreate, new \Collection());
		} catch(\FailAction $action) {
		}

		$this->assertTrue($action instanceof \FailAction, 'la modification est refusée');

		$this->assertEquals([$eCultivation['id']], Cultivation::model()->whereSeries($eSeries)->getColumn('id'), 'la série garde sa seule production d\'origine');

	}

}
?>
