<?php
namespace series;

/**
 * Une intervention qui change de série emmène ses photos.
 *
 * La photo d'une intervention porte aussi la série de cette intervention, et l'écran d'une série lit les siennes par
 * cette colonne : restée en arrière, la photo s'affichait dans la série quittée et manquait à la nouvelle.
 *
 * Lancement : dev/test package=series file=TaskMovePhoto
 */
class TaskMovePhotoTest extends SeriesFixtureTest {

	public function testPhotoFollowsTheTask(): void {

		$eCultivationFrom = $this->getCultivation();
		$eCultivationTo = $this->createCultivation($this->createSeries('Série qui reçoit l\'intervention'));

		$eTask = $this->createTask($eCultivationFrom);
		$eTaskOther = $this->createTask($eCultivationFrom);

		$ePhoto = $this->createPhoto($eCultivationFrom['series'], $eTask, 1);
		$ePhotoOther = $this->createPhoto($eCultivationFrom['series'], $eTaskOther, 2);
		$ePhotoSeries = $this->createPhoto($eCultivationFrom['series'], new Task(), 3);

		$eTask = Task::model()
			->select(Task::getSelection())
			->whereId($eTask)
			->get();

		$fw = new \FailWatch();

		$eTask->build(['cultivation'], ['cultivation' => (string)$eCultivationTo['id']], new \PropertyList('update'));

		$this->assertTrue($fw->ok(), 'le déplacement est accepté : '.$fw);

		TaskLib::update($eTask, ['cultivation']);

		$this->assertEquals($eCultivationTo['series']['id'], $this->getSeriesOf($ePhoto), 'la photo suit son intervention');
		$this->assertEquals($eCultivationFrom['series']['id'], $this->getSeriesOf($ePhotoOther), 'celle d\'une autre intervention reste');
		$this->assertEquals($eCultivationFrom['series']['id'], $this->getSeriesOf($ePhotoSeries), 'celle de la série, sans intervention, reste');

	}

	/** Sans `PhotoLib::create()`, qui lit les dimensions dans le fichier déposé : seul le rattachement est éprouvé. */
	private function createPhoto(Series $eSeries, Task $eTask, int $position): \gallery\Photo {

		$ePhoto = new \gallery\Photo([
			'structure' => $this->eStructure,
			'series' => $eSeries,
			'task' => $eTask,
			'hash' => 'zztaskmovephoto'.sprintf('%04d', $position).'j',
			'width' => 30,
			'height' => 20,
		]);

		\gallery\Photo::model()->insert($ePhoto);

		return $ePhoto;

	}

	private function getSeriesOf(\gallery\Photo $ePhoto): ?int {

		return \gallery\Photo::model()
			->select('series')
			->whereId($ePhoto['id'])
			->get()['series']['id'];

	}

}
?>
