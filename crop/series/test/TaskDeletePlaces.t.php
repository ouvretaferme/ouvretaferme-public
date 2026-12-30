<?php
namespace series;

/**
 * Les planches d'une intervention hors série partent avec elle.
 *
 * `TaskLib::delete()` et `deleteCollection()` effaçaient les temps, les récoltes, les commentaires et
 * l'historique de l'intervention, mais pas ses lignes `seriesPlace` (`Place.task`), posées par
 * l'assolement d'une intervention (`PlaceLib::replaceForTask()`). Restées sans intervention, elles
 * tenaient leur parcelle pour occupée : `\map\ZoneLib::delete()` la refusait en `deleteUsed`, alors
 * qu'aucune intervention ne l'occupait plus.
 *
 * `PlaceLib::replaceForTask()` relit l'intervention sous verrou : un assolement posté pendant sa suppression
 * reposait sinon des planches sans intervention.
 *
 * Isolation : la transaction de `SeriesFixtureTest`, annulée en tearDown().
 *
 * Lancement : dev/test package=series file=TaskDeletePlaces
 */
class TaskDeletePlacesTest extends SeriesFixtureTest {

	public function testDeletingATaskDeletesItsPlaces(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eZone = $this->createZone();
		$eTask = $this->createTaskPlaced($eZone);

		TaskLib::delete($eTask);

		$this->assertEquals(0, Place::model()->whereTask($eTask)->count(), 'les planches de l\'intervention partent avec elle');
		$this->assertZoneDeleted($eZone);

	}

	public function testDeletingTasksTogetherDeletesTheirPlaces(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eZone = $this->createZone();
		$eTaskFirst = $this->createTaskPlaced($eZone);
		$eTaskSecond = $this->createTaskPlaced($eZone);

		TaskLib::deleteCollection(new \Collection([$eTaskFirst, $eTaskSecond]));

		$this->assertEquals(0, Place::model()->whereTask('IN', [$eTaskFirst['id'], $eTaskSecond['id']])->count(), 'les planches des deux interventions partent avec elles');
		$this->assertZoneDeleted($eZone);

	}

	public function testDeletingATaskKeepsThePlacesOfAnother(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eZone = $this->createZone();
		$eTaskDeleted = $this->createTaskPlaced($eZone);
		$eTaskKept = $this->createTaskPlaced($eZone);

		TaskLib::delete($eTaskDeleted);

		$this->assertEquals(1, Place::model()->whereTask($eTaskKept)->count(), 'l\'autre intervention garde sa planche');

		$fw = new \FailWatch();

		\map\ZoneLib::delete($this->getZoneForDelete($eZone));

		$this->assertTrue($fw->has('Zone::deleteUsed'), 'la parcelle qu\'une intervention occupe encore se garde');

	}

	/** L'assolement posté sur une intervention qu'une autre requête vient de supprimer ne pose rien. */
	public function testPlacingADeletedTaskWritesNothing(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eZone = $this->createZone();
		$eBed = $this->createBed($this->createPlot($eZone));

		$eTask = $this->createTaskOutOfSeries();
		$eTask['season'] = $this->getSeason();
		$eTask['use'] = Series::BED;
		$eTask['bedWidth'] = NULL;

		$cPlace = PlaceLib::buildFromBeds('task', $eTask, [$eBed['id']], [$eBed['id'] => 10]);

		TaskLib::delete(Task::model()->select(Task::getSelection())->whereId($eTask['id'])->get());

		PlaceLib::replaceForTask($eTask, $cPlace);

		$this->assertEquals(0, Place::model()->whereTask($eTask)->count(), 'aucune planche ne reste sans intervention');
		$this->assertZoneDeleted($eZone);

	}

	/** Une intervention hors série assolée sur une planche neuve de la parcelle, comme `series/page/place.p.php` l'écrit. */
	private function createTaskPlaced(\map\Zone $eZone): Task {

		$eBed = $this->createBed($this->createPlot($eZone));

		$eTask = $this->createTaskOutOfSeries();
		$eTask['season'] = $this->getSeason();
		$eTask['use'] = Series::BED;
		$eTask['bedWidth'] = NULL;

		PlaceLib::replaceForTask($eTask, PlaceLib::buildFromBeds('task', $eTask, [$eBed['id']], [$eBed['id'] => 10]));

		$this->assertEquals(1, Place::model()->whereTask($eTask)->count(), 'le décor assole l\'intervention sur sa planche');

		return Task::model()
			->select(Task::getSelection())
			->whereId($eTask['id'])
			->get();

	}

	private function getZoneForDelete(\map\Zone $eZone): \map\Zone {

		return \map\Zone::model()
			->select('id', 'structure')
			->whereId($eZone['id'])
			->get();

	}

	private function assertZoneDeleted(\map\Zone $eZone): void {

		$fw = new \FailWatch();

		\map\ZoneLib::delete($this->getZoneForDelete($eZone));

		$this->assertFalse($fw->has('Zone::deleteUsed'), 'la parcelle libérée se supprime');
		$this->assertFalse(\map\Zone::model()->whereId($eZone['id'])->exists(), 'la parcelle est supprimée');

	}

}
?>
