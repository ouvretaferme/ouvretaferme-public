<?php
namespace series;

/**
 * Continuer par l'API une culture pérenne dont une planche n'existe plus la saison suivante : l'écran le refuse par
 * `Series::duplicatePlaceConsistency`, l'API aussi, en 400. `SeriesLib::updatePerennialContinued()` défait alors sa
 * transaction par `rollBack()` : la culture et ses planches restent (`openTestTransaction()`,
 * `framework/core/Module.php`), et aucune suite ne survit.
 *
 * Lancement : dev/test package=series file=SeriesPerennialApiRollBack
 */
class SeriesPerennialApiRollBackTest extends SeriesFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new SeriesModel();
	}

	public function testContinueRefusesPlaceOutOfSeason(): void {

		$this->openSeason($this->getSeason() + 1);

		$eSeries = SeriesLib::getById($this->createSeriesPerennial('Pérenne sur une planche close')['id']);

		// build() n'a rien à refuser ici : le cas veut une planche que la saison suivante ne connaît plus,
		// comme l'écran la pose en lui donnant une dernière saison.
		$eBed = new \map\Bed([
			'name' => 'P'.substr(uniqid(), -6),
			'plot' => $this->getPlot(),
			'plotFill' => FALSE,
			'zoneFill' => FALSE,
			'length' => 20,
			'width' => 80,
			'alleyWidth' => NULL,
			'seasonFirst' => NULL,
			'seasonLast' => $eSeries['season'],
			'status' => \map\Bed::ACTIVE,
		]);

		\map\BedLib::create($eBed);

		PlaceLib::addBeds($eSeries, [$eBed['id']], 10);

		$this->assertEquals(1, Place::model()->whereSeries($eSeries)->count(), 'témoin : la série occupe la planche');
		$this->assertEquals(Series::GROWING, $eSeries['perennialStatus'], 'témoin : la culture est à continuer');

		$response = $this->callApi('PATCH', 'series/{id}/continue', get: ['id' => $eSeries['id']]);

		$this->assertEquals(400, $response['status'], json_encode($response['body']));
		$this->assertEquals(['Series::duplicatePlaceConsistency'], array_column($response['body'] ?? [], 'code'));

		$this->assertEquals(0, Series::model()->whereStructure($this->eStructure)->whereSeason($eSeries['season'] + 1)->whereName($eSeries['name'])->count(), 'aucune suite ne survit au refus');
		$this->assertEquals(Series::GROWING, Series::model()->whereId($eSeries['id'])->getValue('perennialStatus'), 'la culture reste à continuer');

	}

}
?>
