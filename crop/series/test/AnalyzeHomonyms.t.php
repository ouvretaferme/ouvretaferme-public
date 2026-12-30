<?php
namespace series;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Deux séries du même nom dans le temps de travail par série, lues en base puis affichées au téléphone : la saison et la
 * surface qui les séparent arrivent jusqu'à l'écran, la surface assolée avant celle de l'objectif. Les combinaisons de
 * repères sont dans `PhoneAnalyze`, sur des séries écrites à la main.
 *
 * Lancement : dev/test package=series file=AnalyzeHomonyms
 */
class AnalyzeHomonymsTest extends SeriesFixtureTest {

	use \main\PhoneFixture;

	public function testHomonymsAreReadWithWhatSeparatesThem(): void {

		if(($this->requireMember() and $this->requireAction(ACTION_PLANTATION)) === FALSE) {
			return;
		}

		$season = $this->getSeason();

		$this->openSeason($season + 1);

		// Trois heures, deux heures puis une : l'écran les range par temps
		foreach([
			[$season, 250, 3.0],
			[$season, NULL, 2.0],
			[$season + 1, NULL, 1.0],
		] as [$seasonSeries, $area, $time]) {

			$eSeries = $this->createSeries('Série homonyme du décor', $seasonSeries);

			// Sans Lib : la surface assolée se calcule depuis des planches, dont le cas n'éprouve rien
			Series::model()->update($eSeries, ['area' => $area]);

			$this->createTimesheet($this->createTask($this->createCultivation($eSeries), status: Task::DONE), $time, $season.'-06-15');

		}

		$cTimesheet = AnalyzeLib::getSeriesTimesheet($this->eStructure, $season, NULL, NULL);

		$document = $this->getPhoneDocument(new \ReflectionMethod(AnalyzeUi::class, 'getSeriesTable')->invoke(new AnalyzeUi(), $cTimesheet));

		$traits = [];

		foreach($document->querySelectorAll('tbody > tr') as $row) {
			if($this->getPhoneText($row->querySelector('td')) === 'Série homonyme du décor') {
				$traits[] = $this->getPhoneText($row->querySelector('.util-annotation'));
			}
		}

		$this->assertEquals([
			'Saison '.$season.' · 250 m²',
			'Saison '.$season.' · 100 m²',
			'Saison '.($season + 1).' · 100 m²',
		], $traits, 'chaque série dit sa saison et sa surface');

	}

}
?>
