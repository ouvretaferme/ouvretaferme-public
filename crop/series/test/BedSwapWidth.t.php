<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';
require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * L'échange de deux planches de largeurs différentes : chaque série prend la largeur de la planche qu'elle reçoit, et sa
 * surface, celle de ses cultures et celle de son emplacement suivent. Une série de 20 m passée d'une planche de 80 cm à
 * une planche de 120 cm gardait 16 m² au lieu de 24.
 *
 * Le refus d'une série trop longue est dans `BedSwapSize`.
 *
 * Décor : `SeriesFixtureTest`, dans la transaction de la méthode.
 *
 * Lancement : dev/test package=series file=BedSwapWidth
 */
class BedSwapWidthTest extends SeriesFixtureTest {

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

	/** Les deux écrans qui échangent, puis le même échange refait, qui rend à chaque série sa largeur et sa surface. */
	public function testSwapGivesTheWidthOfTheBed(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		foreach(['plan', 'carte'] as $screen) {

			$eBedNarrow = $this->createBed(length: 30, width: 80);
			$eBedWide = $this->createBed(length: 30, width: 120);

			$eSeriesNarrow = $this->createPlaced([$eBedNarrow], 20);
			$eSeriesWide = $this->createPlaced([$eBedWide], 10);

			$this->assertSized($eSeriesNarrow, [$eBedNarrow['id'] => [20, 80, 16.0]], 16, $screen.' : témoin, avant l\'échange');
			$this->assertSized($eSeriesWide, [$eBedWide['id'] => [10, 120, 12.0]], 12, $screen.' : témoin, avant l\'échange');

			$this->swap($screen, $eBedNarrow, $eBedWide);

			$this->assertSized($eSeriesNarrow, [$eBedWide['id'] => [20, 120, 24.0]], 24, $screen.' : vers la planche large');
			$this->assertSized($eSeriesWide, [$eBedNarrow['id'] => [10, 80, 8.0]], 8, $screen.' : vers la planche étroite');

			$this->swap($screen, $eBedNarrow, $eBedWide);

			$this->assertSized($eSeriesNarrow, [$eBedNarrow['id'] => [20, 80, 16.0]], 16, $screen.' : échange refait');
			$this->assertSized($eSeriesWide, [$eBedWide['id'] => [10, 120, 12.0]], 12, $screen.' : échange refait');

		}

	}

	/** L'allée de la série compte dans sa surface, et une planche que l'échange ne touche pas garde sa part. */
	public function testAlleyAndOtherBedsAreKept(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eBedNarrow = $this->createBed(length: 30, width: 80);
		$eBedWide = $this->createBed(length: 30, width: 120);
		$eBedOther = $this->createBed(length: 30, width: 100);

		$eSeries = $this->createPlaced([$eBedNarrow, $eBedOther], 10, alleyWidth: 40);

		$this->assertSized($eSeries, [$eBedNarrow['id'] => [10, 80, 12.0], $eBedOther['id'] => [10, 100, 14.0]], 26, 'témoin, avant l\'échange');

		$this->swap('plan', $eBedNarrow, $eBedWide);

		$this->assertSized($eSeries, [$eBedWide['id'] => [10, 120, 16.0], $eBedOther['id'] => [10, 100, 14.0]], 30, 'l\'allée de 40 cm compte sur chaque planche');

	}

	/** Une série posée sur les deux planches les occupe encore toutes les deux, et sa surface ne change pas. */
	public function testSeriesOnBothBeds(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eBedNarrow = $this->createBed(length: 30, width: 80);
		$eBedWide = $this->createBed(length: 30, width: 120);

		$eSeries = $this->createPlaced([$eBedNarrow, $eBedWide], 10);

		// Deux longueurs, pour que l'échange se voie
		PlaceLib::replaceForSeries($eSeries, PlaceLib::buildFromBeds('series', $eSeries, [$eBedNarrow['id'], $eBedWide['id']], [$eBedNarrow['id'] => 10, $eBedWide['id'] => 20]));

		$this->assertSized($eSeries, [$eBedNarrow['id'] => [10, 80, 8.0], $eBedWide['id'] => [20, 120, 24.0]], 32, 'témoin, avant l\'échange');

		$this->swap('plan', $eBedNarrow, $eBedWide);

		$this->assertSized($eSeries, [$eBedWide['id'] => [10, 120, 12.0], $eBedNarrow['id'] => [20, 80, 16.0]], 28, 'chaque longueur suit la largeur de sa nouvelle planche');

	}

	/** Une série en surface libre garde sa surface : elle n'a pas de largeur. */
	public function testBlockSeriesKeepsItsArea(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eBedNarrow = $this->createBed(length: 30, width: 80);
		$eBedWide = $this->createBed(length: 30, width: 120);

		$eSeries = $this->createSeries('Surface libre '.uniqid());
		$this->createCultivation($eSeries);
		$this->createPlace($eSeries, $eBedNarrow, 10);

		$this->assertSized($eSeries, [$eBedNarrow['id'] => [NULL, NULL, 10.0]], 10, 'témoin, avant l\'échange');

		$this->swap('plan', $eBedNarrow, $eBedWide);

		$this->assertSized($eSeries, [$eBedWide['id'] => [NULL, NULL, 10.0]], 10, 'surface libre');

	}

	/** Un échange qui porterait la série au-delà de la surface qu'une culture enregistre est refusé, et rien ne bouge. */
	public function testAreaBeyondTheColumnIsRefused(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eBedNarrow = $this->createBed(length: 30, width: 80);
		$eBedWide = $this->createBed(length: 30, width: 120);

		$eSeries = $this->createPlaced([$eBedNarrow], 20);

		Series::model()->whereId($eSeries['id'])->update(['area' => Series::getAreaMax() - 7]);

		$thrown = $this->replaySwap('plan', $eBedNarrow, $eBedWide);

		$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Place::areaTotal'), $this->describeThrown($thrown));
		$this->assertEquals([[$eBedNarrow['id'], 80]], $this->getPlaces($eSeries, ['width']), 'la série reste sur sa planche');

	}

	/** Une série en planches et sa culture, posée sur la même longueur de chaque planche. */
	private function createPlaced(array $beds, int $length, ?int $alleyWidth = NULL): Series {

		$eSeries = $this->createSeriesBed('Largeur '.uniqid());

		$eSeries['alleyWidth'] = $alleyWidth;
		Series::model()->select('alleyWidth')->update($eSeries);

		$this->createCultivation($eSeries);

		foreach($beds as $eBed) {
			$this->createPlace($eSeries, $eBed, $length);
		}

		return $eSeries;

	}

	private function replaySwap(string $screen, \map\Bed $eBed, \map\Bed $eBedSwap): \Throwable {

		$input = ['structure' => $this->eStructure['id'], 'season' => $this->getSeason()];

		return match($screen) {
			'plan' => $this->replayPage('series/place', 'doSwapBed', 'POST', $this->getMember(), $input + ['bed' => $eBed['id'], 'swap' => $eBedSwap['id']]),
			'carte' => $this->replayPage('map/bed', 'doSwapSeries', 'POST', $this->getMember(), $input + ['id' => $eBed['id'], 'swapId' => $eBedSwap['id']])
		};

	}

	private function swap(string $screen, \map\Bed $eBed, \map\Bed $eBedSwap): void {

		$thrown = $this->replaySwap($screen, $eBed, $eBedSwap);

		$this->assertTrue($thrown instanceof \ViewAction or $thrown instanceof \ReloadAction, $screen.' : l\'échange passe, '.$this->describeThrown($thrown));

	}

	/** Les valeurs demandées de chaque emplacement de la série, après l'identifiant de sa planche. */
	private function getPlaces(Series $eSeries, array $properties): array {

		return Place::model()
			->select(['bed', ...$properties])
			->whereSeries($eSeries)
			->sort('bed')
			->getCollection()
			->makeArray(fn(Place $ePlace) => [$ePlace['bed']['id'], ...array_map(fn(string $property) => $ePlace[$property], $properties)]);

	}

	/** Longueur, largeur et surface de chaque emplacement, puis la surface de la série et de ses cultures. */
	private function assertSized(Series $eSeries, array $expected, int $area, string $case): void {

		ksort($expected);

		$this->assertEquals(
			array_map(fn(int $bed, array $sizes) => [$bed, ...$sizes], array_keys($expected), $expected),
			$this->getPlaces($eSeries, ['length', 'width', 'area']),
			$case.' : les emplacements'
		);

		$eSeriesSaved = Series::model()
			->select(['area', 'length'])
			->whereId($eSeries['id'])
			->get();

		$this->assertEquals($area, (int)$eSeriesSaved['area'], $case.' : la surface de la série');

		$areas = Cultivation::model()
			->select('area')
			->whereSeries($eSeries)
			->getCollection()
			->getColumn('area');

		$this->assertTrue($areas !== [], $case.' : témoin, la série porte une culture');
		$this->assertEquals([$area], array_values(array_unique(array_map(intval(...), $areas))), $case.' : la surface de ses cultures');

	}

}
?>
