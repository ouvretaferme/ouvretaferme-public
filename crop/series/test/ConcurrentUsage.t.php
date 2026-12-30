<?php
namespace series;

/**
 * Une planche ou un jardin supprimé quand une autre requête vient d'y poser une série (audit des verrous du 18/12,
 * décidé le 2026-12-18) : l'usage se relit dans la transaction qui supprime, en lecture verrouillante, qui voit la
 * dernière version validée, là où une lecture simple rend l'instantané pris à la première lecture.
 *
 * Une seconde connexion, en autocommit, valide l'emplacement après la première lecture du cas : c'est la fenêtre où
 * la suppression passait sa garde. Elle n'écrit qu'en autocommit, sans verrou ni transaction, et retire sa ligne après
 * l'annulation de la transaction du cas, qui la tient jusque-là.
 *
 * Lancement : dev/test package=series file=ConcurrentUsage
 */
class ConcurrentUsageTest extends SeriesFixtureTest {

	/** Les emplacements écrits par la seconde connexion, que tearDown() retire. */
	private array $written = [];

	protected function getTransactionModel(): \ModuleModel {
		return new PlaceModel();
	}

	public function tearDown(): void {

		parent::tearDown();

		if($this->written !== []) {
			new \Database('series')->exec('DELETE FROM '.$this->getTable().' WHERE id IN ('.implode(', ', $this->written).')');
		}

		$this->written = [];

	}

	private function getTable(): string {

		$mPlace = Place::model();

		return $mPlace->field($mPlace->getDatabase()).'.'.$mPlace->field($mPlace->getTable());

	}

	/** Un emplacement sur la planche, validé par la seconde connexion. */
	private function placeConcurrently(\map\Bed $eBed): void {

		$eBed = \map\Bed::model()
			->select('id', 'structure', 'zone', 'plot')
			->whereId($eBed)
			->get();

		$database = new \Database('series');

		$database->exec('INSERT INTO '.$this->getTable().' (structure, season, zone, plot, bed, createdAt, createdBy) VALUES ('.implode(', ', [
			(int)$eBed['structure']['id'],
			(int)$this->getSeason(),
			(int)$eBed['zone']['id'],
			(int)$eBed['plot']['id'],
			(int)$eBed['id'],
			'NOW()',
			(int)$this->getMember()['id'],
		]).')');

		$this->written[] = (int)$database->selectUnique('SELECT LAST_INSERT_ID()');

	}

	/** La planche qu'une série vient d'occuper ne s'efface pas : elle passe en statut supprimé, ses emplacements restent. */
	public function testBedDeleteSeesPlaceCommitted(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eBed = $this->createBed();

		$this->placeConcurrently($eBed);

		\map\BedLib::delete($eBed);

		$this->assertEquals(\map\Bed::DELETED, \map\Bed::model()->whereId($eBed['id'])->getValue('status'), 'la planche reste, en statut supprimé');

	}

	/** Le jardin qu'une série vient d'occuper ne se supprime pas. */
	public function testPlotDeleteSeesPlaceCommitted(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$ePlot = $this->createPlot();
		$eBed = $this->createBed($ePlot);

		$this->placeConcurrently($eBed);

		$fw = new \FailWatch();

		\map\PlotLib::delete(\map\Plot::model()->select('id', 'structure')->whereId($ePlot['id'])->get());

		$this->assertTrue($fw->has('Plot::deleteUsed'), 'le jardin occupé depuis la première lecture se garde');
		$this->assertTrue(\map\Plot::model()->whereId($ePlot['id'])->exists(), 'le jardin reste');

	}

}
?>
