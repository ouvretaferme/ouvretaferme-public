<?php
namespace series;

/**
 * Placer une série, ou une intervention hors série, ne retient que ses propres emplacements.
 *
 * Effacer par série les emplacements d'une série qui n'en a pas encore retenait l'intervalle de l'index jusqu'à la série
 * suivante : deux séries voisines placées au même instant s'attendaient l'une l'autre, et l'un des deux gestes levait
 * une erreur sans rien écrire (production, le 23/12). `PlaceLib::deleteLocked()` désigne les lignes par leur numéro.
 *
 * Chaque cas joue le geste dans la transaction du test, puis une seconde connexion pose un emplacement sur une série ou
 * une intervention voisine, dans une transaction qu'elle annule : elle ne doit pas attendre.
 *
 * Lancement : dev/test package=series file=ConcurrentPlacing
 */
class ConcurrentPlacingTest extends SeriesFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new PlaceModel();
	}

	public function testPlacingASeriesDoesNotHoldItsNeighbour(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eSeries = $this->createSeriesBed();
		$eBed = $this->createBed();

		$fw = new \FailWatch();

		PlaceLib::replaceForSeries($eSeries, PlaceLib::buildFromBeds('series', $eSeries, [$eBed['id']], [$eBed['id'] => 10]));

		$this->assertTrue($fw->ok(), 'la série se place : '.implode(', ', $fw->get()[0] ?? []));
		$this->assertEquals(1, Place::model()->whereSeries($eSeries)->count(), 'la série a son emplacement');

		$this->assertOtherConnectionPlaces('series', $eSeries['id'], $eBed);

	}

	public function testEmptyingASeriesWithoutPlaceDoesNotHoldItsNeighbour(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eSeries = $this->createSeriesBed();

		PlaceLib::replaceForSeries($eSeries, new \Collection());

		$this->assertOtherConnectionPlaces('series', $eSeries['id'], $this->createBed());

	}

	public function testPlacingATaskDoesNotHoldItsNeighbour(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eBed = $this->createBed();

		$eTask = $this->createTaskOutOfSeries();
		$eTask['season'] = $this->getSeason();
		$eTask['use'] = Series::BED;
		$eTask['bedWidth'] = NULL;

		PlaceLib::replaceForTask($eTask, PlaceLib::buildFromBeds('task', $eTask, [$eBed['id']], [$eBed['id'] => 10]));

		$this->assertEquals(1, Place::model()->whereTask($eTask)->count(), 'l\'intervention a son emplacement');

		$this->assertOtherConnectionPlaces('task', $eTask['id'], $eBed);

	}

	/** Un second placement remplace le premier : aucune planche quittée ne reste, aucune série voisine ne perd les siennes. */
	public function testPlacingAgainReplacesOnlyTheSeries(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$ePlot = $this->createPlot();
		$eBedFirst = $this->createBed($ePlot);
		$eBedSecond = $this->createBed($ePlot);

		$eSeries = $this->createSeriesBed();
		$eSeriesOther = $this->createSeriesBed();

		foreach([[$eSeries, $eBedFirst], [$eSeriesOther, $eBedFirst], [$eSeries, $eBedSecond]] as [$e, $eBed]) {
			PlaceLib::replaceForSeries($e, PlaceLib::buildFromBeds('series', $e, [$eBed['id']], [$eBed['id'] => 10]));
		}

		$this->assertEquals([$eBedSecond['id']], array_map(intval(...), Place::model()->whereSeries($eSeries)->getColumn('bed')->getIds()), 'la série n\'est plus que sur sa seconde planche');
		$this->assertEquals([$eBedFirst['id']], array_map(intval(...), Place::model()->whereSeries($eSeriesOther)->getColumn('bed')->getIds()), 'l\'autre série garde la sienne');

	}

	/**
	 * Une seconde connexion pose un emplacement sur la série ou l'intervention `$id` + 1 000, qui n'existe pas, puis annule.
	 * Elle n'attend pas plus d'une seconde.
	 */
	private function assertOtherConnectionPlaces(string $source, int $id, \map\Bed $eBed): void {

		$mPlace = Place::model();
		$table = $mPlace->field($mPlace->getDatabase()).'.'.$mPlace->field($mPlace->getTable());

		// Hors du Lib : l'emplacement doit venir d'une autre connexion, qu'un Lib n'atteint pas
		$database = new \Database('series');
		$database->exec('SET SESSION innodb_lock_wait_timeout = 1');
		$database->beginTransaction();

		try {

			$written = $database->exec('INSERT INTO '.$table.' (structure, season, '.$source.', zone, plot, bed, createdAt, createdBy) VALUES ('.implode(', ', [
				(int)$this->eStructure['id'],
				(int)$this->getSeason(),
				$id + 1000,
				0,
				0,
				(int)$eBed['id'],
				'NOW()',
				(int)$this->getMember()['id'],
			]).')');

			$this->assertEquals(1, $written, 'une autre '.($source === 'series' ? 'série' : 'intervention').' se place pendant ce temps');

		} catch(\Exception $e) {
			$this->assertFail('l\'autre connexion n\'a pas pu écrire : '.$e->getMessage());
		} finally {
			$database->rollBack();
		}

	}

}
?>
