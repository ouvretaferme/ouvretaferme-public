<?php
namespace series;

/**
 * Une série clôturée ne se modifie plus, et quatre routes l'écrivaient quand même (audit de sécurité du 2026-12-17) :
 *  - `series/cultivation:doUpdateHarvestPeriod` déplaçait la période de récolte d'une de ses cultures, la route ne
 *    jugeant que `Cultivation::acceptWrite()`, qui ne lit pas la série ;
 *  - `series/place:doMoveMany` ne refusait que la série armée, et déplaçait toute série de la structure nommée
 *    dans `moves` ;
 *  - `series/place:doSwapBed` et `map/bed:doSwapSeries` échangeaient tous les emplacements des deux planches, ceux
 *    d'une série clôturée compris.
 *
 * Une cinquième, relevée par la passe de sécurité du même lot : `series/series:doIncrementPlannedCollection` décalait
 * la période de récolte d'une série clôturée cochée dans la sélection du glissé. Une sixième, relevée par l'audit du
 * 2026-12-19 : `series/series:doNumberCollection` renommait une série clôturée postée dans `ids`.
 *
 * Chaque refus a sa contre-épreuve sur une série ouverte : la route écrit, donc le refus tient à la clôture.
 *
 * Décor : `SeriesFixtureTest`, dans la transaction de la méthode.
 *
 * Lancement : dev/test package=series file=ClosedSeriesWrite
 */
class ClosedSeriesWriteTest extends SeriesFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new PlaceModel();
	}

	public function testHarvestPeriodOfClosedSeriesIsRefused(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eCultivation = $this->createCultivation($this->createSeriesBed('Série clôturée '.uniqid()));
		$this->closeSeries($eCultivation['series']);

		$action = $this->runPage('series/cultivation:doUpdateHarvestPeriod', $this->getHarvestPeriodInput($eCultivation));

		$this->assertFalse($action instanceof \ReloadAction, 'la période de récolte d\'une série clôturée est refusée : '.get_class($action));
		$this->assertEquals(NULL, $this->getHarvestWeeks($eCultivation), 'la période de récolte n\'est pas écrite');

	}

	public function testHarvestPeriodOfOpenSeriesIsWritten(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eCultivation = $this->createCultivation($this->createSeriesBed('Série ouverte '.uniqid()));

		$action = $this->runPage('series/cultivation:doUpdateHarvestPeriod', $this->getHarvestPeriodInput($eCultivation));

		$this->assertTrue($action instanceof \ReloadAction, 'la période de récolte d\'une série ouverte s\'écrit : '.get_class($action).' '.$action->getMessage());
		$this->assertEquals(3, count($this->getHarvestWeeks($eCultivation) ?? []), 'les trois semaines sont écrites');

	}

	/**
	 * La série armée est ouverte, la seconde série du geste est clôturée : rien ne bouge, pas même la série armée, car
	 * le refus se juge avant le premier déplacement.
	 */
	public function testMoveManyWithClosedSeriesIsRefused(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		[$eSeriesOpen, $eBedOpen] = $this->createPlaced();
		[$eSeriesClosed, $eBedClosed] = $this->createPlaced();
		$this->closeSeries($eSeriesClosed);

		$eBedTarget = $this->createBed();
		$eBedTargetClosed = $this->createBed();

		$action = $this->runPage('series/place:doMoveMany', [
			'structure' => $this->eStructure['id'],
			'series' => $eSeriesOpen['id'],
			'gesture' => 'move',
			'moves' => json_encode([
				['series' => $eSeriesOpen['id'], 'from' => [$eBedOpen['id']], 'to' => [$eBedTarget['id']]],
				['series' => $eSeriesClosed['id'], 'from' => [$eBedClosed['id']], 'to' => [$eBedTargetClosed['id']]],
			]),
		]);

		$this->assertTrue($action instanceof \FailAction, 'le geste qui déplace une série clôturée est refusé : '.get_class($action));
		$this->assertEquals(1, Place::model()->whereSeries($eSeriesClosed)->whereBed($eBedClosed)->count(), 'la série clôturée reste sur sa planche');
		$this->assertEquals(1, Place::model()->whereSeries($eSeriesOpen)->whereBed($eBedOpen)->count(), 'la série ouverte reste aussi sur la sienne');

	}

	public function testMoveManyOfOpenSeriesIsWritten(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		[$eSeriesOpen, $eBedOpen] = $this->createPlaced();
		[$eSeriesOther, $eBedOther] = $this->createPlaced();

		$eBedTarget = $this->createBed();
		$eBedTargetOther = $this->createBed();

		$action = $this->runPage('series/place:doMoveMany', [
			'structure' => $this->eStructure['id'],
			'series' => $eSeriesOpen['id'],
			'gesture' => 'move',
			'moves' => json_encode([
				['series' => $eSeriesOpen['id'], 'from' => [$eBedOpen['id']], 'to' => [$eBedTarget['id']]],
				['series' => $eSeriesOther['id'], 'from' => [$eBedOther['id']], 'to' => [$eBedTargetOther['id']]],
			]),
		]);

		$this->assertTrue($action instanceof \ViewAction, 'deux séries ouvertes se déplacent : '.get_class($action).' '.$action->getMessage());
		$this->assertEquals(1, Place::model()->whereSeries($eSeriesOpen)->whereBed($eBedTarget)->count(), 'la série armée passe sur sa planche cible');
		$this->assertEquals(1, Place::model()->whereSeries($eSeriesOther)->whereBed($eBedTargetOther)->count(), 'la seconde série aussi');

	}

	/**
	 * Depuis le panneau d'une planche, sans série armée : la route ne voit aucune série, et seul l'échange lit celles
	 * des deux planches.
	 */
	public function testSwapWithClosedSeriesIsRefused(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		[$eSeriesClosed, $eBedClosed] = $this->createPlaced();
		[$eSeriesOpen, $eBedOpen] = $this->createPlaced();
		$this->closeSeries($eSeriesClosed);

		foreach([[$eBedClosed, $eBedOpen], [$eBedOpen, $eBedClosed]] as [$eBed, $eBedSwap]) {

			$action = $this->runPage('series/place:doSwapBed', [
				'structure' => $this->eStructure['id'],
				'season' => $this->getSeason(),
				'bed' => $eBed['id'],
				'swap' => $eBedSwap['id'],
			]);

			$this->assertTrue($action instanceof \FailAction, 'l\'échange avec une planche qui porte une série clôturée est refusé : '.get_class($action));
			$this->assertEquals(1, Place::model()->whereSeries($eSeriesClosed)->whereBed($eBedClosed)->count(), 'la série clôturée reste sur sa planche');
			$this->assertEquals(1, Place::model()->whereSeries($eSeriesOpen)->whereBed($eBedOpen)->count(), 'la série ouverte reste sur la sienne');

		}

	}

	public function testSwapOfOpenSeriesIsWritten(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		[$eSeries, $eBed] = $this->createPlaced();
		[$eSeriesSwap, $eBedSwap] = $this->createPlaced();

		$action = $this->runPage('series/place:doSwapBed', [
			'structure' => $this->eStructure['id'],
			'season' => $this->getSeason(),
			'bed' => $eBed['id'],
			'swap' => $eBedSwap['id'],
		]);

		$this->assertTrue($action instanceof \ViewAction, 'deux planches de séries ouvertes s\'échangent : '.get_class($action).' '.$action->getMessage());
		$this->assertEquals(1, Place::model()->whereSeries($eSeries)->whereBed($eBedSwap)->count(), 'la série de la première planche passe sur la seconde');
		$this->assertEquals(1, Place::model()->whereSeries($eSeriesSwap)->whereBed($eBed)->count(), 'et inversement');

	}

	/**
	 * Le panneau d'échange de la carte (`map/bed:doSwapSeries`) écrit par le même `BedLib::swapSeries()`, qui porte la
	 * garde : il refuse de même, et échange deux planches de séries ouvertes.
	 */
	public function testSwapFromMapWithClosedSeriesIsRefused(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		[$eSeriesClosed, $eBedClosed] = $this->createPlaced();
		[$eSeriesOpen, $eBedOpen] = $this->createPlaced();
		$this->closeSeries($eSeriesClosed);

		$action = $this->runPage('map/bed:doSwapSeries', $this->getSwapFromMapInput($eBedOpen, $eBedClosed));

		$this->assertTrue($action instanceof \FailAction, 'l\'échange de la carte avec une série clôturée est refusé : '.get_class($action));
		$this->assertEquals(1, Place::model()->whereSeries($eSeriesClosed)->whereBed($eBedClosed)->count(), 'la série clôturée reste sur sa planche');
		$this->assertEquals(1, Place::model()->whereSeries($eSeriesOpen)->whereBed($eBedOpen)->count(), 'la série ouverte reste sur la sienne');

	}

	public function testSwapFromMapOfOpenSeriesIsWritten(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		[$eSeries, $eBed] = $this->createPlaced();
		[$eSeriesSwap, $eBedSwap] = $this->createPlaced();

		$action = $this->runPage('map/bed:doSwapSeries', $this->getSwapFromMapInput($eBed, $eBedSwap));

		$this->assertTrue($action instanceof \ReloadAction, 'deux planches de séries ouvertes s\'échangent depuis la carte : '.get_class($action).' '.$action->getMessage());
		$this->assertEquals(1, Place::model()->whereSeries($eSeries)->whereBed($eBedSwap)->count(), 'la série de la première planche passe sur la seconde');
		$this->assertEquals(1, Place::model()->whereSeries($eSeriesSwap)->whereBed($eBed)->count(), 'et inversement');

	}

	/**
	 * Le glissé d'une série de la liste décale toute la sélection cochée (`series.js`, `shiftSelection()`), et la case
	 * d'une série clôturée se coche comme les autres : le geste nomme alors une série clôturée à côté de la série
	 * glissée. Les interventions de la série clôturée ne bougeaient déjà pas (`Task::acceptPostpone()`), sa période de
	 * récolte si. Le geste est refusé avant toute écriture, la série ouverte ne bouge pas non plus.
	 */
	public function testIncrementWithClosedSeriesIsRefused(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		[$eCultivationOpen, $eTaskOpen] = $this->createShiftable('Série ouverte '.uniqid());
		[$eCultivationClosed, $eTaskClosed] = $this->createShiftable('Série clôturée '.uniqid());
		$this->closeSeries($eCultivationClosed['series']);

		$action = $this->runPage('series/series:doIncrementPlannedCollection', [
			'structure' => $this->eStructure['id'],
			'ids' => [$eCultivationOpen['series']['id'], $eCultivationClosed['series']['id']],
			'increment' => 1,
		]);

		$this->assertTrue($action instanceof \FailAction, 'le décalage d\'une sélection qui compte une série clôturée est refusé : '.get_class($action));
		$this->assertEquals($this->getHarvestWeeksShifted(0), $this->getHarvestWeeks($eCultivationClosed), 'la récolte de la série clôturée ne bouge pas');
		$this->assertEquals($this->getHarvestWeeksShifted(0), $this->getHarvestWeeks($eCultivationOpen), 'celle de la série ouverte non plus');
		$this->assertEquals($this->getSeason().'-W18', $this->getPlannedWeek($eTaskOpen), 'l\'intervention de la série ouverte reste à sa semaine');
		$this->assertEquals($this->getSeason().'-W18', $this->getPlannedWeek($eTaskClosed), 'celle de la série clôturée aussi');

	}

	public function testIncrementOfOpenSeriesIsWritten(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		[$eCultivation, $eTask] = $this->createShiftable('Série ouverte '.uniqid());
		[$eCultivationOther, $eTaskOther] = $this->createShiftable('Série ouverte '.uniqid());

		$action = $this->runPage('series/series:doIncrementPlannedCollection', [
			'structure' => $this->eStructure['id'],
			'ids' => [$eCultivation['series']['id'], $eCultivationOther['series']['id']],
			'increment' => 1,
		]);

		$this->assertTrue($action instanceof \ReloadAction, 'deux séries ouvertes se décalent : '.get_class($action).' '.$action->getMessage());
		$this->assertEquals($this->getHarvestWeeksShifted(1), $this->getHarvestWeeks($eCultivation), 'la récolte avance d\'une semaine');
		$this->assertEquals($this->getHarvestWeeksShifted(1), $this->getHarvestWeeks($eCultivationOther), 'celle de la seconde série aussi');
		$this->assertEquals($this->getSeason().'-W19', $this->getPlannedWeek($eTask), 'l\'intervention avance d\'une semaine');
		$this->assertEquals($this->getSeason().'-W19', $this->getPlannedWeek($eTaskOther), 'celle de la seconde série aussi');

	}

	/**
	 * La numérotation groupée ne se propose que sur des séries ouvertes (`data-batch-test="accept-update"`), mais la
	 * route ne jugeait que le droit : une série clôturée postée dans `ids` était renommée. Le geste est refusé avant
	 * toute écriture, la série ouverte du lot garde aussi son nom.
	 */
	public function testNumberWithClosedSeriesIsRefused(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eSeriesOpen = $this->createSeriesBed('Série ouverte '.uniqid());
		$eSeriesClosed = $this->createSeriesBed('Série clôturée '.uniqid());
		$this->closeSeries($eSeriesClosed);

		$action = $this->runPage('series/series:doNumberCollection', $this->getNumberInput($eSeriesOpen, $eSeriesClosed));

		$this->assertFalse($action instanceof \ReloadAction, 'la numérotation d\'une sélection qui compte une série clôturée est refusée : '.get_class($action));
		$this->assertEquals($eSeriesClosed['name'], $this->getName($eSeriesClosed), 'la série clôturée garde son nom');
		$this->assertEquals($eSeriesOpen['name'], $this->getName($eSeriesOpen), 'la série ouverte aussi');

	}

	public function testNumberOfOpenSeriesIsWritten(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eSeries = $this->createSeriesBed('Série ouverte '.uniqid());
		$eSeriesOther = $this->createSeriesBed('Série ouverte '.uniqid());

		$action = $this->runPage('series/series:doNumberCollection', $this->getNumberInput($eSeries, $eSeriesOther));

		$this->assertTrue($action instanceof \ReloadAction, 'deux séries ouvertes se numérotent : '.get_class($action).' '.$action->getMessage());
		$this->assertEquals('Numéro '.$eSeries['id'], $this->getName($eSeries), 'la première série prend son nom');
		$this->assertEquals('Numéro '.$eSeriesOther['id'], $this->getName($eSeriesOther), 'la seconde aussi');

	}

	private function getNumberInput(Series ...$cSeries): array {

		$input = [
			'structure' => $this->eStructure['id'],
			'ids' => [],
			'name' => [],
		];

		foreach($cSeries as $eSeries) {
			$input['ids'][] = $eSeries['id'];
			$input['name'][$eSeries['id']] = 'Numéro '.$eSeries['id'];
		}

		return $input;

	}

	private function getName(Series $eSeries): string {

		return Series::model()
			->select(['name'])
			->whereId($eSeries['id'])
			->get()['name'];

	}

	/** Une série ouverte, sa culture récoltée en semaines 20 à 22 et une plantation à faire en semaine 18. */
	private function createShiftable(string $name): array {

		$eCultivation = $this->createCultivation($this->createSeriesBed($name));

		Cultivation::model()->update($eCultivation, [
			'harvestPeriodExpected' => Cultivation::WEEK,
			'harvestWeeksExpected' => $this->getHarvestWeeksShifted(0),
		]);

		$eTask = $this->createTask($eCultivation, week: $this->getSeason().'-W18');

		return [$eCultivation, $eTask];

	}

	private function getHarvestWeeksShifted(int $increment): array {
		return array_map(fn(int $week) => $this->getSeason().'-W'.($week + $increment), [20, 21, 22]);
	}

	private function getPlannedWeek(Task $eTask): ?string {

		return Task::model()
			->select(['plannedWeek'])
			->whereId($eTask['id'])
			->get()['plannedWeek'];

	}

	private function getSwapFromMapInput(\map\Bed $eBed, \map\Bed $eBedSwap): array {

		return [
			'structure' => $this->eStructure['id'],
			'id' => $eBed['id'],
			'season' => $this->getSeason(),
			'swapId' => $eBedSwap['id'],
		];

	}

	/** Trois semaines de récolte, en secondes comme les poste le glissé du plan (`series.js`). */
	private function getHarvestPeriodInput(Cultivation $eCultivation): array {

		return [
			'structure' => $this->eStructure['id'],
			'id' => $eCultivation['id'],
			'first' => strtotime($this->getSeason().'-W20-1'),
			'last' => strtotime($this->getSeason().'-W22-1'),
		];

	}

	private function getHarvestWeeks(Cultivation $eCultivation): ?array {

		return Cultivation::model()
			->select(['harvestWeeksExpected'])
			->whereId($eCultivation['id'])
			->get()['harvestWeeksExpected'];

	}

	/** Une série en planches avec sa culture, posée sur une planche neuve. Forme reprise de `PlaceBedGesture.t.php`. */
	private function createPlaced(): array {

		$eSeries = $this->createSeriesBed('Série '.uniqid());
		$this->createCultivation($eSeries);

		$eBed = $this->createBed();

		$this->createPlace($eSeries, $eBed, 5);

		return [$eSeries, $eBed];

	}

	/** Exécute la vraie page et rend ce qu'elle lève. Forme reprise de `PlaceBedGesture.t.php`. */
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
