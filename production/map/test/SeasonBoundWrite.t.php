<?php
namespace map;

/**
 * Une fin de saison vide se lit « jusqu'à la disparition du parent » (BedUi, PlotUi), mais SeasonLib::whereSeason() ne compare que
 * les colonnes de l'élément : une planche sans fin sous un jardin fini restait affichée sur les saisons suivantes. Chaque écriture
 * pose donc sur l'enfant la fin de son parent quand la sienne est vide ou plus tardive (SeasonLib::bound()).
 *
 * Le décor est monté par les Lib dans la transaction de la méthode, sur `FixtureLib::F1`.
 *
 * Lancement : dev/test package=map file=SeasonBoundWrite
 */
class SeasonBoundWriteTest extends \dev\ApiTest {

	const array SQUARE = [[3.0990, 45.5990], [3.1010, 45.5990], [3.1010, 45.6010], [3.0990, 45.6010], [3.0990, 45.5990]];

	protected function getTransactionModel(): \ModuleModel {
		return new PlotModel();
	}

	public function setUp(): void {

		parent::setUp();

		// Une parcelle et un jardin portent leur auteur (SPECIAL(user)), qu'aucune session ne pose en ligne de commande
		\user\ConnectionLib::setOnline($this->getAdmin());

	}

	public function testCreationUnderAFinishedZone(): void {

		$ePlot = $this->createPlot(2024);
		$eBed = $this->createBed($ePlot);

		$this->assertEquals(2024, $this->getSeasonLast(Plot::model(), $ePlot), 'le jardin créé sans fin dans une parcelle finie prend sa fin');
		$this->assertEquals(2024, $this->getSeasonLast(Bed::model(), $eBed), 'la planche créée sans fin prend celle du jardin');
		$this->assertEquals(2024, $this->getSeasonLast(Bed::model(), $this->getBedFill($ePlot)), 'la planche qui remplit le jardin aussi');

	}

	public function testCreationUnderAnOpenZone(): void {

		$ePlot = $this->createPlot(NULL);
		$eBed = $this->createBed($ePlot);

		$this->assertEquals(NULL, $this->getSeasonLast(Plot::model(), $ePlot), 'sous une parcelle sans fin, le jardin reste sans fin');
		$this->assertEquals(NULL, $this->getSeasonLast(Bed::model(), $eBed));

	}

	public function testBedEmptiedUnderAFinishedPlot(): void {

		$ePlot = $this->createPlot(2024);
		$eBed = $this->createBed($ePlot);

		$eBed['seasonFirst'] = NULL;
		$eBed['seasonLast'] = NULL;

		BedLib::update($eBed, ['seasonFirst', 'seasonLast']);

		$this->assertEquals(2024, $this->getSeasonLast(Bed::model(), $eBed), 'une fin vidée sous un jardin fini reprend celle du jardin');

	}

	public function testPlotEmptiedUnderAFinishedZone(): void {

		$ePlot = $this->createPlot(2024);
		$eBed = $this->createBed($ePlot);

		$ePlot['seasonFirst'] = NULL;
		$ePlot['seasonLast'] = NULL;

		PlotLib::update($ePlot, ['seasonFirst', 'seasonLast']);

		$this->assertEquals(2024, $this->getSeasonLast(Plot::model(), $ePlot), 'une fin vidée sous une parcelle finie reprend celle de la parcelle');
		$this->assertEquals(2024, $this->getSeasonLast(Bed::model(), $this->getBedFill($ePlot)), 'la planche qui remplit le jardin suit le jardin, pas le vide posté');
		$this->assertEquals(2024, $this->getSeasonLast(Bed::model(), $eBed));

	}

	public function testBedMovedToAFinishedPlot(): void {

		$ePlotOpen = $this->createPlot(NULL);
		$eBed = $this->createBed($ePlotOpen);

		$this->assertEquals(NULL, $this->getSeasonLast(Bed::model(), $eBed));

		$ePlotFinished = $this->createPlot(2024);

		BedLib::updatePlotCollection(new \Collection([$eBed['id'] => $eBed]), new Bed(['plot' => $ePlotFinished, 'structure' => $this->eStructure]));

		$this->assertEquals(2024, $this->getSeasonLast(Bed::model(), $eBed), 'une planche déplacée dans un jardin fini prend sa fin');

	}

	private function createPlot(?int $zoneSeasonLast): Plot {

		$eZone = new Zone([
			'name' => 'Parcelle des saisons '.uniqid(),
			'structure' => $this->eStructure,
			'area' => 10000,
			'coordinates' => self::SQUARE,
			'seasonFirst' => NULL,
			'seasonLast' => $zoneSeasonLast,
		]);

		// Sans build(), qui vérifierait le polygone posté : le carré est fixe, et le cas ne lit que les saisons
		ZoneLib::create($eZone);

		$ePlot = new Plot([
			'name' => 'Jardin des saisons '.uniqid(),
			'zone' => $eZone,
			'mode' => Plot::OPEN_FIELD,
			'area' => 100,
			'coordinates' => self::SQUARE,
			'seasonFirst' => NULL,
			'seasonLast' => NULL,
		]);

		// Sans build(), qui vérifierait le polygone posté et sa place dans la parcelle : le cas ne lit que les saisons
		PlotLib::create($ePlot);

		return $ePlot;

	}

	private function createBed(Plot $ePlot): Bed {

		$eBed = new Bed([
			'name' => 's'.uniqid(),
			'plot' => $ePlot,
			'zoneFill' => FALSE,
			'plotFill' => FALSE,
			'length' => 20,
			'width' => 80,
			'alleyWidth' => NULL,
			'seasonFirst' => NULL,
			'seasonLast' => NULL,
		]);

		// Sans build(), qui vérifierait les dimensions postées : le cas ne lit que les saisons
		BedLib::create($eBed);

		return $eBed;

	}

	private function getBedFill(Plot $ePlot): Bed {

		return Bed::model()
			->select(['id'])
			->wherePlot($ePlot)
			->wherePlotFill(TRUE)
			->get();

	}

	private function getSeasonLast(\ModuleModel $m, \Element $e): ?int {

		return $m
			->select(['seasonLast'])
			->whereId($e)
			->get()['seasonLast'];

	}

}
?>
