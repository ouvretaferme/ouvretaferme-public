<?php
namespace series;

/**
 * « Rappel des interventions », à la création d'une série depuis un itinéraire : l'année affichée au-dessus des
 * semaines est celle où la série les crée, comme les jours affichés sous chaque semaine.
 *
 * Une plantation posée en semaine 2 fait passer ce qui la précède sur l'année d'avant : l'écran affichait la saison au
 * lieu de l'année d'avant, et l'année d'après au lieu de la saison.
 *
 * Lancement : dev/test package=series file=SeriesReminderYear
 */
class SeriesReminderYearTest extends SeriesFixtureTest {

	private const SEASON = 2027;

	public function testYearBeforeTheSeason(): void {
		$this->assertYears(['2026-W52', '2027-W02'], ['2026 s52 21 - 27 déc', '2027 s2 11 - 17 janv']);
	}

	public function testYearAfterTheSeason(): void {
		$this->assertYears(['2027-W40', '2028-W03'], ['2027 s40 4 - 10 oct', '2028 s3 17 - 23 janv']);
	}

	public function testThreeYears(): void {
		$this->assertYears(['2026-W45', '2027-W20', '2028-W03'], ['2026 s45 2 - 8 nov', '2027 s20 17 - 23 mai', '2028 s3 17 - 23 janv']);
	}

	/** Toutes les interventions la même année, autre que la saison. */
	public function testOnlyTheYearBefore(): void {
		$this->assertYears(['2026-W45', '2026-W47'], ['2026 s45 2 - 8 nov', '2026 s47 16 - 22 nov']);
	}

	private function assertYears(array $weeks, array $expected): void {

		$eSeries = $this->createSeries(season: self::SEASON);
		$eCultivation = $this->createCultivation($eSeries);

		foreach($weeks as $week) {
			$this->createTask($eCultivation, week: $week);
		}

		$eSequence = new \sequence\Sequence(['name' => 'Itinéraire du décor']);

		$fw = new \FailWatch();
		\sequence\SequenceLib::createFromSeries($eSequence, $eSeries, new \Collection());
		$this->assertTrue($fw->ok(), 'l\'itinéraire se crée : '.json_encode($fw->get()));

		$eSequence = \sequence\Sequence::model()
			->select(\sequence\Sequence::getSelection())
			->whereId($eSequence['id'])
			->get();
		$eSequence['cCrop'] = \sequence\Crop::model()
			->select(\sequence\Crop::getSelection())
			->whereSequence($eSequence)
			->getCollection(NULL, NULL, 'id');

		$events = \sequence\FlowLib::reorder($eSequence, \sequence\FlowLib::getBySequence($eSequence));

		$document = \Dom\HTMLDocument::createFromString(
			'<!DOCTYPE html><body>'.new SeriesUi()->getTasksFromSequence(self::SEASON, $eSequence, $events).'</body>',
			LIBXML_NOERROR
		);

		$year = NULL;
		$displayed = [];

		foreach($document->querySelectorAll('.flow-timeline-year-value, .flow-timeline-axis') as $node) {

			if($node->classList->contains('flow-timeline-year-value')) {
				$year = trim($node->textContent);
			} else {

				$days = $node->querySelector('.flow-timeline-axis-days');

				// Les semaines sans intervention n'affichent pas leurs jours
				if($days !== NULL) {
					$displayed[] = $year.' '.trim($node->querySelector('.flow-timeline-axis-week')->textContent).' '.trim($days->textContent);
				}

			}

		}

		$this->assertEquals($expected, $displayed);

	}

}
?>
