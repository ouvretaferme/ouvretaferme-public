<?php
namespace series;

require_once __DIR__.'/PlaceLengthBound.t.php';

/**
 * La surface d'une série en planches tient dans la colonne de ses cultures.
 *
 * `Series::area` est recopiée dans `Cultivation::area`, un entier de 24 bits sans signe, plus étroit. Une série
 * posée sur des surfaces libres avec une planche ou une allée très larges dépassait cette colonne, et l'écriture
 * finissait en erreur SQL 1264 au lieu d'un refus de la saisie, la forme de cc53591939 sur la longueur.
 *
 * Lancement : dev/test package=series file=PlaceAreaBound
 */
class PlaceAreaBoundTest extends PlaceLengthBoundTest {

	/** Une série dont la planche, élargie hors de `build()`, porte assez de surface par mètre pour déborder la culture. */
	protected function createSeriesWide(string $name): Series {

		$eSeries = $this->createSeriesBed($name);

		// Hors build() : la largeur de planche est posée pour atteindre la borne de la culture avec une longueur
		// que la série admet, le cas n'éprouve pas sa saisie.
		$eSeries['bedWidth'] = 30000;
		Series::model()->select(['bedWidth'])->update($eSeries);

		return $eSeries;

	}

	public function testOneFreeSurfaceBeyondThePlaceColumnIsRefused(): void {

		$eSeries = $this->createSeriesWide('Série au-delà de la surface');
		$eBed = $this->createFreeSurface();

		$fw = new \FailWatch();

		PlaceLib::addBeds($eSeries, [$eBed['id']], 60000);

		$this->assertEquals(['Place::areaTotal'], $this->getFails($fw), "la surface est refusée");
		$this->assertEquals(0, Place::model()->whereSeries($eSeries)->count(), "rien n'est posé");

	}

	public function testASumBeyondTheSeriesColumnIsRefused(): void {

		$eSeries = $this->createSeriesBed('Série dont l\'allée déborde');
		$eBed = $this->createFreeSurface();

		$fw = new \FailWatch();

		PlaceLib::addBeds($eSeries, [$eBed['id']], 60000);

		$this->assertEquals([], $this->getFails($fw), "contrôle : la pose avec l'allée du décor passe");

		$eSeries = Series::model()->select(Series::getSelection())->whereId($eSeries['id'])->get();

		$eSeries->build(['use', 'bedWidth', 'alleyWidth'], ['use' => Series::BED, 'bedWidth' => 80, 'alleyWidth' => 30000]);

		$this->assertEquals(['Series::alleyWidth.areaTotal'], $this->getFails($fw), "une allée qui ferait déborder la surface est refusée");

	}

	public function testASumWithinTheSeriesColumnIsAccepted(): void {

		$eSeries = $this->createSeriesBed('Série dont l\'allée tient');
		$eBed = $this->createFreeSurface();

		$fw = new \FailWatch();

		PlaceLib::addBeds($eSeries, [$eBed['id']], 60000);

		$eSeries = Series::model()->select(Series::getSelection())->whereId($eSeries['id'])->get();

		$eSeries->build(['use', 'bedWidth', 'alleyWidth'], ['use' => Series::BED, 'bedWidth' => 80, 'alleyWidth' => 100]);

		$this->assertEquals([], $this->getFails($fw), "une allée qui tient passe");

	}

}
