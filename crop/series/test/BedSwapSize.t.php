<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';
require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * L'échange des séries de deux planches refuse celle qui ne tient pas sur la planche qu'elle reçoit : une série de 25 m
 * passait sur une planche de 20 m, et le plan comptait 5 m qui n'existent pas. Les deux écrans qui échangent (`place:doSwapBed`
 * depuis le plan, `map/bed:doSwapSeries` depuis la carte) écrivent par le même `BedLib::swapSeries()`.
 *
 * Chaque refus est relu en base, et chaque borne a le cas qui passe juste à côté.
 *
 * Décor : `SeriesFixtureTest`, dans la transaction de la méthode.
 *
 * Lancement : dev/test package=series file=BedSwapSize
 */
class BedSwapSizeTest extends SeriesFixtureTest {

	use \structure\StructureConnectionFixture;
	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new PlaceModel();
	}

	/** Le rollback ne défait pas les adhésions gardées en mémoire. */
	public function tearDown(): void {

		parent::tearDown();

		\structure\MemberLib::clearCache();

	}

	/** Le geste se fait depuis l'une ou l'autre des deux planches : la série trop longue est refusée dans les deux sens. */
	public function testTooLongSeriesIsRefused(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eBedLong = $this->createBed(length: 25);
		$eBedShort = $this->createBed(length: 20);

		$eSeriesLong = $this->createPlaced($eBedLong, 25);
		$eSeriesShort = $this->createPlaced($eBedShort, 10);

		foreach([[$eBedLong, $eBedShort], [$eBedShort, $eBedLong]] as [$eBed, $eBedSwap]) {

			$thrown = $this->swapFromPlan($eBed, $eBedSwap);

			$this->assertRefused($thrown, $eSeriesLong, $eBedShort, 'une série de 25 m vers une planche de 20 m');
			$this->assertPlaced($eSeriesLong, $eBedLong, 25);
			$this->assertPlaced($eSeriesShort, $eBedShort, 10);

		}

		// La cause retirée, le même envoi passe
		\map\Bed::model()->whereId($eBedShort['id'])->update(['length' => 25]);

		$thrown = $this->swapFromPlan($eBedLong, $eBedShort);

		$this->assertTrue($thrown instanceof \ViewAction, 'la planche rallongée à 25 m, l\'échange passe : '.$this->describeThrown($thrown));
		$this->assertPlaced($eSeriesLong, $eBedShort, 25);
		$this->assertPlaced($eSeriesShort, $eBedLong, 10);

	}

	public function testTooLongSeriesIsRefusedFromMap(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eBedLong = $this->createBed(length: 25);
		$eBedShort = $this->createBed(length: 20);

		$eSeriesLong = $this->createPlaced($eBedLong, 21);

		$thrown = $this->swapFromMap($eBedShort, $eBedLong);

		$this->assertRefused($thrown, $eSeriesLong, $eBedShort, 'depuis la carte, une série de 21 m vers une planche de 20 m');
		$this->assertPlaced($eSeriesLong, $eBedLong, 21);

	}

	/** Deux planches de longueurs différentes s'échangent tant que chaque série tient, jusqu'à remplir la planche. */
	public function testSeriesThatFitsIsSwapped(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eBedLong = $this->createBed(length: 25);
		$eBedShort = $this->createBed(length: 20);

		$eSeriesLong = $this->createPlaced($eBedLong, 20);
		$eSeriesShort = $this->createPlaced($eBedShort, 20);

		$thrown = $this->swapFromPlan($eBedLong, $eBedShort);

		$this->assertTrue($thrown instanceof \ViewAction, 'une série de 20 m tient sur la planche de 20 m : '.$this->describeThrown($thrown));
		$this->assertPlaced($eSeriesLong, $eBedShort, 20);
		$this->assertPlaced($eSeriesShort, $eBedLong, 20);

	}

	/** Une série en surface libre se mesure en m² : la planche courte et large la porte, la planche étroite non. */
	public function testTooLargeAreaIsRefused(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eBed = $this->createBed(length: 20, width: 100);
		$eBedNarrow = $this->createBed(length: 30, width: 50);
		$eBedWide = $this->createBed(length: 10, width: 200);

		$eSeries = $this->createSeries('Surface '.uniqid());
		$this->createCultivation($eSeries);
		$this->createPlace($eSeries, $eBed, 20);

		$thrown = $this->swapFromPlan($eBed, $eBedNarrow);

		$this->assertRefused($thrown, $eSeries, $eBedNarrow, 'une série de 20 m² vers une planche de 15 m²');
		$this->assertEquals(1, Place::model()->whereSeries($eSeries)->whereBed($eBed)->count(), 'la série en surface libre reste sur sa planche');

		$thrown = $this->swapFromPlan($eBed, $eBedWide);

		$this->assertTrue($thrown instanceof \ViewAction, 'une planche de 10 m sur 2 m porte ses 20 m² : '.$this->describeThrown($thrown));
		$this->assertEquals(1, Place::model()->whereSeries($eSeries)->whereBed($eBedWide)->count(), 'la série en surface libre a changé de planche');

	}

	/** L'échange ne touche que la saison affichée : une série trop longue d'une autre saison ne le refuse pas. */
	public function testOtherSeasonDoesNotRefuse(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eBedLong = $this->createBed(length: 25);
		$eBedShort = $this->createBed(length: 20);

		$eSeriesOther = $this->createPlaced($eBedLong, 25);
		$eSeries = $this->createPlaced($eBedShort, 10);

		Place::model()->whereSeries($eSeriesOther)->update(['season' => $this->getSeason() - 1]);

		$thrown = $this->swapFromPlan($eBedLong, $eBedShort);

		$this->assertTrue($thrown instanceof \ViewAction, 'la série de la saison d\'avant ne compte pas : '.$this->describeThrown($thrown));
		$this->assertPlaced($eSeries, $eBedLong, 10);
		$this->assertPlaced($eSeriesOther, $eBedLong, 25);

	}

	private function createPlaced(\map\Bed $eBed, int $length): Series {

		$eSeries = $this->createSeriesBed('Longueur '.uniqid());
		$this->createCultivation($eSeries);

		$ePlace = $this->createPlace($eSeries, $eBed, $length);

		if($this->assertDecorPresent($ePlace->notEmpty() and $ePlace['length'] === $length, 'la série occupe '.$length.' m de sa planche') === FALSE) {
			throw new \Exception('Le décor n\'est pas posé, le cas s\'arrête');
		}

		return $eSeries;

	}

	private function swapFromPlan(\map\Bed $eBed, \map\Bed $eBedSwap): \Throwable {

		return $this->replayPage('series/place', 'doSwapBed', 'POST', $this->getMember(), [
			'structure' => $this->eStructure['id'],
			'season' => $this->getSeason(),
			'bed' => $eBed['id'],
			'swap' => $eBedSwap['id'],
		]);

	}

	private function swapFromMap(\map\Bed $eBed, \map\Bed $eBedSwap): \Throwable {

		return $this->replayPage('map/bed', 'doSwapSeries', 'POST', $this->getMember(), [
			'structure' => $this->eStructure['id'],
			'id' => $eBed['id'],
			'season' => $this->getSeason(),
			'swapId' => $eBedSwap['id'],
		]);

	}

	/** Le refus nomme la série et la planche où elle ne tient pas. */
	private function assertRefused(\Throwable $thrown, Series $eSeries, \map\Bed $eBed, string $case): void {

		$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Place::bedsSwap'), $case.' est refusée : '.$this->describeThrown($thrown));

		$text = ($thrown instanceof \FailAction) ? (string)$thrown->getFailWatch() : '';

		$this->assertTrue(str_contains($text, $eSeries['name']), 'le message nomme la série');
		$this->assertTrue(str_contains($text, $eBed['name']), 'le message nomme la planche');

	}

	private function assertPlaced(Series $eSeries, \map\Bed $eBed, int $length): void {

		$cPlace = Place::model()
			->select(['bed', 'length'])
			->whereSeries($eSeries)
			->getCollection();

		$placed = [];

		foreach($cPlace as $ePlace) {
			$placed[] = [$ePlace['bed']['id'], $ePlace['length']];
		}

		$this->assertEquals([[$eBed['id'], $length]], $placed, 'la série occupe '.$length.' m de la planche attendue, et elle seule');

	}

}
?>
