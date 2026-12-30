<?php
namespace series;

/**
 * Une planche supprimée que des séries occupaient reste en base, en `DELETED` (`BedLib::delete()`), hors du plan
 * d'assolement. Les deux routes d'échange (`series/place:doSwapBed`, `map/bed:doSwapSeries`) y faisaient passer les
 * séries d'une planche active, qui sortaient alors du plan sans pouvoir y être reprises.
 *
 * Chaque refus a sa contre-épreuve dans `ClosedSeriesWrite` : deux planches actives s'échangent.
 *
 * Décor : `SeriesFixtureTest`, dans la transaction de la méthode.
 *
 * Lancement : dev/test package=series file=BedSwapDeleted
 */
class BedSwapDeletedTest extends SeriesFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new PlaceModel();
	}

	public function testSwapWithDeletedBedIsRefused(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		[$eSeries, $eBed] = $this->createPlaced();
		[$eSeriesDeleted, $eBedDeleted] = $this->createPlaced();
		$this->deleteBed($eBedDeleted);

		$action = $this->runPage('series/place:doSwapBed', [
			'structure' => $this->eStructure['id'],
			'season' => $this->getSeason(),
			'bed' => $eBed['id'],
			'swap' => $eBedDeleted['id'],
		]);

		$this->assertTrue($action instanceof \FailAction, 'l\'échange avec une planche supprimée est refusé : '.get_class($action));
		$this->assertEquals(1, Place::model()->whereSeries($eSeries)->whereBed($eBed)->count(), 'la série reste sur la planche active');
		$this->assertEquals(1, Place::model()->whereSeries($eSeriesDeleted)->whereBed($eBedDeleted)->count(), 'la planche supprimée garde son historique');

	}

	public function testSwapFromMapWithDeletedBedIsRefused(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		[$eSeries, $eBed] = $this->createPlaced();
		[$eSeriesDeleted, $eBedDeleted] = $this->createPlaced();
		$this->deleteBed($eBedDeleted);

		$action = $this->runPage('map/bed:doSwapSeries', [
			'structure' => $this->eStructure['id'],
			'id' => $eBed['id'],
			'season' => $this->getSeason(),
			'swapId' => $eBedDeleted['id'],
		]);

		$this->assertTrue($action instanceof \FailAction, 'l\'échange de la carte avec une planche supprimée est refusé : '.get_class($action));
		$this->assertEquals(1, Place::model()->whereSeries($eSeries)->whereBed($eBed)->count(), 'la série reste sur la planche active');

	}

	public function testUpdateOfDeletedBedIsRefused(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		[, $eBedDeleted] = $this->createPlaced();
		$this->deleteBed($eBedDeleted);

		$action = $this->runPage('map/bed:doUpdate', [
			'structure' => $this->eStructure['id'],
			'id' => $eBedDeleted['id'],
			'name' => 'Renommée',
		]);

		$this->assertTrue($action instanceof \NotExistsAction, 'une planche supprimée ne se modifie plus : '.get_class($action));

	}

	/** Une planche occupée passe en `DELETED` au lieu d'être effacée. */
	private function deleteBed(\map\Bed $eBed): void {

		\map\BedLib::delete($eBed);

		$this->assertEquals(\map\Bed::DELETED, \map\Bed::model()->select('status')->whereId($eBed['id'])->get()['status'], 'la planche occupée est gardée en supprimée');

	}

	/** Une série en planches avec sa culture, posée sur une planche neuve. Forme reprise de `ClosedSeriesWrite.t.php`. */
	private function createPlaced(): array {

		$eSeries = $this->createSeriesBed('Série '.uniqid());
		$this->createCultivation($eSeries);

		$eBed = $this->createBed();

		$this->createPlace($eSeries, $eBed, 5);

		return [$eSeries, $eBed];

	}

	/** Exécute la vraie page et rend ce qu'elle lève. Forme reprise de `ClosedSeriesWrite.t.php`. */
	private function runPage(string $page, array $post): \Throwable {

		// `StructureLib::load()` vérifie la connexion, dont la redirection lit `LIME_URL`, que la ligne de commande ne pose pas
		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$method = new \ReflectionProperty(\Route::class, 'requestMethod');
		$methodBefore = $method->getValue();
		$method->setValue(NULL, 'POST');

		$getPages = new \ReflectionMethod(\Page::class, 'getPages');

		$_GET = ['view' => \structure\Member::PLAN];
		$_POST = $post;
		$_REQUEST = $_GET + $_POST;

		try {
			\Page::execute($getPages->invoke(NULL, $page), new \stdClass());
		} catch(\Throwable $e) {
			return $e;
		} finally {
			$_GET = [];
			$_POST = [];
			$_REQUEST = [];
			$method->setValue(NULL, $methodBefore);
			\structure\StructureLib::connectDatabase($this->eStructure, migrate: FALSE);
		}

		return new \LogicException('l\'action '.$page.' n\'a rien levé');

	}

}
?>
