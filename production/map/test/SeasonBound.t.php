<?php
namespace map;

/**
 * Archiver une parcelle borne ses jardins et ses planches, et archiver un jardin borne ses planches : un jardin ou une planche
 * ne peut pas vivre au-delà de ce qui le porte. Une saison de fin vide veut dire « sans fin », donc c'est la première à rabattre,
 * et non une borne à laisser telle quelle. Sinon l'API rend, pour une saison postérieure, un jardin dont la parcelle n'existe
 * plus. La saison de début ne se propage pas de la même façon : un jardin sans saison de début dans une parcelle qui en a une
 * est l'état que crée le formulaire, et `build()` l'accepte.
 *
 * Le retour suit le même chemin : ce qui finissait avec la parcelle ou le jardin prend sa nouvelle fin, ou n'en a plus quand il
 * n'en a plus. Sinon une parcelle rouverte s'affiche vide dans le plan de la saison suivante.
 *
 * Le décor est monté par les Lib dans la transaction de la méthode, sur `FixtureLib::F1`, dont la base porte les tables du plan.
 *
 * Lancement : dev/test package=map file=SeasonBound
 */
class SeasonBoundTest extends \dev\ApiTest {

	const array SQUARE = [[3.0990, 45.5990], [3.1010, 45.5990], [3.1010, 45.6010], [3.0990, 45.6010], [3.0990, 45.5990]];

	protected function getTransactionModel(): \ModuleModel {
		return new PlotModel();
	}

	public function setUp(): void {

		parent::setUp();

		// Une parcelle et un jardin portent leur auteur (SPECIAL(user)), qu'aucune session ne pose en ligne de commande
		\user\ConnectionLib::setOnline($this->getAdmin());

	}

	private function createZone(): Zone {

		$eZone = new Zone([
			'name' => 'Parcelle bornée '.uniqid(),
			'structure' => $this->eStructure,
			'area' => 10000,
			'coordinates' => self::SQUARE,
			'seasonFirst' => NULL,
			'seasonLast' => NULL,
		]);

		// Sans build(), qui vérifierait que le polygone posté est fermé et sans croisement : le carré est fixe, et le cas ne lit que ses saisons
		ZoneLib::create($eZone);

		return $eZone;

	}

	private function createPlot(Zone $eZone, ?int $seasonFirst, ?int $seasonLast): Plot {

		$ePlot = new Plot([
			'name' => 'Jardin borné',
			'zone' => $eZone,
			'mode' => Plot::OPEN_FIELD,
			'area' => 100,
			'coordinates' => self::SQUARE,
			'seasonFirst' => $seasonFirst,
			'seasonLast' => $seasonLast,
		]);

		// Sans build(), qui vérifierait le polygone posté et sa place dans la parcelle : le carré est fixe, et le cas ne lit que ses saisons
		PlotLib::create($ePlot);

		return $ePlot;

	}

	private function createBed(Plot $ePlot, ?int $seasonFirst, ?int $seasonLast): Bed {

		$eBed = new Bed([
			'name' => 'Planche bornée',
			'plot' => $ePlot,
			'zoneFill' => FALSE,
			'plotFill' => FALSE,
			'length' => 20,
			'width' => 80,
			'alleyWidth' => NULL,
			'seasonFirst' => $seasonFirst,
			'seasonLast' => $seasonLast,
		]);

		// Sans build(), qui vérifierait les bornes des dimensions postées : le cas ne lit que les saisons
		BedLib::create($eBed);

		return $eBed;

	}

	private function getSeasons(\ModuleModel $m, \Element $e): array {

		return array_values($m
			->select(['seasonFirst', 'seasonLast'])
			->whereId($e)
			->get()
			->extracts(['seasonFirst', 'seasonLast']));

	}

	public function testArchivingAZoneBoundsItsOpenPlotsAndBeds(): void {

		$eZone = $this->createZone();
		$ePlotOpen = $this->createPlot($eZone, NULL, NULL);
		$ePlotLater = $this->createPlot($eZone, 2018, 2030);
		$ePlotEarlier = $this->createPlot($eZone, 2022, 2023);
		$eBedOpen = $this->createBed($ePlotOpen, NULL, NULL);

		$eZone['seasonLast'] = 2024;
		ZoneLib::update($eZone, ['seasonLast']);

		$this->assertEquals([NULL, 2024], $this->getSeasons(Plot::model(), $ePlotOpen));
		$this->assertEquals([2018, 2024], $this->getSeasons(Plot::model(), $ePlotLater));
		$this->assertEquals([2022, 2023], $this->getSeasons(Plot::model(), $ePlotEarlier));
		$this->assertEquals([NULL, 2024], $this->getSeasons(Bed::model(), $eBedOpen));

	}

	public function testArchivingAPlotBoundsItsOpenBeds(): void {

		$eZone = $this->createZone();
		$ePlot = $this->createPlot($eZone, NULL, NULL);
		$eBedOpen = $this->createBed($ePlot, NULL, NULL);
		$eBedEarlier = $this->createBed($ePlot, 2022, 2023);

		$ePlot['seasonLast'] = 2024;
		PlotLib::update($ePlot, ['seasonLast']);

		$this->assertEquals([NULL, 2024], $this->getSeasons(Bed::model(), $eBedOpen));
		$this->assertEquals([2022, 2023], $this->getSeasons(Bed::model(), $eBedEarlier));

	}

	/** Les fins d'une parcelle finie en 2024, d'un jardin et d'une planche finis avec elle, et de ceux qui ont fini avant. */
	private function assertZoneFollowed(?int $seasonLast): void {

		$eZone = $this->createZone();
		$ePlotOpen = $this->createPlot($eZone, NULL, NULL);
		$ePlotEarlier = $this->createPlot($eZone, 2022, 2023);
		$eBedOpen = $this->createBed($ePlotOpen, 2020, NULL);
		$eBedEarlier = $this->createBed($ePlotOpen, 2022, 2023);
		$eBedOfEarlier = $this->createBed($ePlotEarlier, NULL, NULL);

		$eZoneOther = $this->createZone();
		$ePlotOther = $this->createPlot($eZoneOther, NULL, 2024);
		$eBedOther = $this->createBed($ePlotOther, NULL, NULL);

		$eZone['seasonLast'] = 2024;
		ZoneLib::update($eZone, ['seasonLast']);

		$this->assertEquals([[NULL, 2024], [2020, 2024]], [$this->getSeasons(Plot::model(), $ePlotOpen), $this->getSeasons(Bed::model(), $eBedOpen)]);

		$eZone['seasonLast'] = $seasonLast;
		ZoneLib::update($eZone, ['seasonLast']);

		$this->assertEquals([NULL, $seasonLast], $this->getSeasons(Plot::model(), $ePlotOpen), 'le jardin fini avec la parcelle');
		$this->assertEquals([2020, $seasonLast], $this->getSeasons(Bed::model(), $eBedOpen), 'sa planche');
		$this->assertEquals([2022, 2023], $this->getSeasons(Plot::model(), $ePlotEarlier), 'le jardin fini avant');
		$this->assertEquals([2022, 2023], $this->getSeasons(Bed::model(), $eBedEarlier), 'la planche finie avant');
		$this->assertEquals([NULL, 2023], $this->getSeasons(Bed::model(), $eBedOfEarlier), 'la planche du jardin fini avant');
		$this->assertEquals([NULL, 2024], $this->getSeasons(Plot::model(), $ePlotOther), 'le jardin d\'une autre parcelle');
		$this->assertEquals([NULL, 2024], $this->getSeasons(Bed::model(), $eBedOther), 'la planche d\'une autre parcelle');

	}

	public function testReopeningAZoneReopensWhatItEnded(): void {
		$this->assertZoneFollowed(NULL);
	}

	public function testExtendingAZoneExtendsWhatItEnded(): void {
		$this->assertZoneFollowed(2026);
	}

	public function testReopeningAPlotReopensItsBeds(): void {

		$eZone = $this->createZone();
		$ePlot = $this->createPlot($eZone, NULL, NULL);
		$eBedOpen = $this->createBed($ePlot, NULL, NULL);
		$eBedEarlier = $this->createBed($ePlot, 2022, 2023);
		$eBedOther = $this->createBed($this->createPlot($eZone, NULL, 2024), NULL, NULL);

		foreach([2024, 2026, NULL] as $seasonLast) {

			$ePlot['seasonLast'] = $seasonLast;
			PlotLib::update($ePlot, ['seasonLast']);

			$this->assertEquals([NULL, $seasonLast], $this->getSeasons(Bed::model(), $eBedOpen), 'la planche finie avec le jardin, '.json_encode($seasonLast));
			$this->assertEquals([2022, 2023], $this->getSeasons(Bed::model(), $eBedEarlier), 'la planche finie avant');
			$this->assertEquals([NULL, 2024], $this->getSeasons(Bed::model(), $eBedOther), 'la planche d\'un autre jardin');

		}

	}

	/** Un jardin rouvert sous une parcelle finie garde la fin de la parcelle, et ses planches avec lui. */
	public function testReopeningAPlotUnderAFinishedZoneKeepsItsEnd(): void {

		$eZone = $this->createZone();
		$ePlot = $this->createPlot($eZone, NULL, NULL);
		$eBed = $this->createBed($ePlot, NULL, NULL);

		$eZone['seasonLast'] = 2024;
		ZoneLib::update($eZone, ['seasonLast']);

		$ePlot['seasonLast'] = NULL;
		PlotLib::update($ePlot, ['seasonLast']);

		$this->assertEquals([[NULL, 2024], [NULL, 2024]], [$this->getSeasons(Plot::model(), $ePlot), $this->getSeasons(Bed::model(), $eBed)]);

	}

}
?>
