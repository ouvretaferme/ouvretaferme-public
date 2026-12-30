<?php
namespace series;

/**
 * Les semaines des interventions sur les blocs de l'assolement (`viewSoilTaskWeeks`).
 *
 * Les interventions qui préparent le sol ne se chargent qu'à la demande (`PlotLib::putFromZoneWithSeries()`, paramètre
 * `withTaskWeeks`), et se rangent sur `cTaskSoil` de chaque emplacement d'une série, une par action avec sa couleur, même
 * quand deux de ces actions n'ont pas de fqn, avec chacune de ses semaines. Le rendu n'en marque rien quand le membre les
 * masque, et sur une série annuelle, il marque chaque semaine d'une intervention qui prépare le sol. La route du réglage
 * n'écrit que sur l'adhésion de la personne connectée.
 *
 * Décor : le plan de `SeriesFixtureTest`, posé dans la transaction de la méthode, et deux actions de préparation du sol
 * créées par le cas. Pour la route, `decor.f1.admin@example.org` et `decor.f1.planning@example.org`, deux membres de F1.
 * Isolation : la transaction, sur la base commune où vivent aussi les adhésions, annulée après chaque méthode.
 *
 * Lancement : dev/test package=series file=PlaceSoilTaskWeeks
 */
class PlaceSoilTaskWeeksTest extends SeriesFixtureTest {

	const EMAIL_MEMBER = 'decor.f1.admin@example.org';
	const EMAIL_OTHER = 'decor.f1.planning@example.org';

	const COLOR_TILLAGE = '#8b5a2b';
	const COLOR_COVER = '#222222';

	protected function getTransactionModel(): \ModuleModel {
		return \structure\Member::model();
	}

	public function tearDown(): void {

		parent::tearDown();

		\structure\MemberLib::clearCache();
		\work\WorkSetting::forgetMainActions();

	}

	public function testSoilTasksLoadedOnlyOnDemand(): void {

		[$eSeries, $eActionTillage, $eActionCover] = $this->createSoilSeries();

		$places = $this->loadPlaces($eSeries, withTaskWeeks: FALSE);

		$this->assertEquals(2, count($places), 'la série est posée sur deux planches');

		foreach($places as $eSeriesFound) {

			$this->assertEquals(0, $eSeriesFound['cTaskSoil']->count(), 'aucune intervention de préparation du sol sans le paramètre');

			$actions = $eSeriesFound['cTask']->getColumnCollection('action')->getIds();
			$this->assertFalse(in_array($eActionTillage['id'], $actions), 'le travail du sol n\'est pas chargé');
			$this->assertFalse(in_array($eActionCover['id'], $actions), 'l\'occultation n\'est pas chargée');

		}

	}

	public function testSoilTasksSpreadOnEachPlace(): void {

		$season = $this->getSeason();

		[$eSeries, $eActionTillage, $eActionCover] = $this->createSoilSeries();

		$places = $this->loadPlaces($eSeries, withTaskWeeks: TRUE);

		$this->assertEquals(2, count($places), 'la série est posée sur deux planches');

		foreach($places as $bed => $eSeriesFound) {

			$cTaskSoil = $eSeriesFound['cTaskSoil'];

			$this->assertEquals(2, $cTaskSoil->count(), 'planche '.$bed.' : une intervention par action, les deux actions sans fqn gardées à part');

			if($cTaskSoil->count() !== 2) {
				continue;
			}

			$this->assertEquals([[$season.'-W05', $season.'-W07'], self::COLOR_TILLAGE], [$cTaskSoil[$eActionTillage['id']]['weeks'], $cTaskSoil[$eActionTillage['id']]['action']['color']], 'planche '.$bed.' : le travail du sol, à chacune de ses semaines dans leur ordre, une fois chacune, à sa couleur');
			$this->assertEquals([[$season.'-W06'], self::COLOR_COVER], [$cTaskSoil[$eActionCover['id']]['weeks'], $cTaskSoil[$eActionCover['id']]['action']['color']], 'planche '.$bed.' : l\'occultation, à sa couleur');

		}

	}

	public function testNothingWhenMasked(): void {

		$season = $this->getSeason();

		$eSeries = $this->buildSeriesSoil($season, Series::ANNUAL);

		$this->setTaskWeeks(FALSE);
		$this->assertEquals([], $this->getSoilActions($eSeries), 'masqué, aucun trait');

		$this->setTaskWeeks(TRUE);
		$this->assertTrue($this->getSoilActions($eSeries) !== [], 'affiché, des traits');

	}

	public function testSoilTaskMarkedEachWeek(): void {

		$season = $this->getSeason();

		$this->setTaskWeeks(TRUE);

		// Le travail du sol en W05, W07 et W09, l'occultation en W06 : un trait d'une semaine à chacune, celles d'entre la
		// première et la dernière comprises
		$this->assertEquals(
			[
				[self::COLOR_TILLAGE, $season.'-W05', $season.'-W05'],
				[self::COLOR_TILLAGE, $season.'-W07', $season.'-W07'],
				[self::COLOR_TILLAGE, $season.'-W09', $season.'-W09'],
				[self::COLOR_COVER, $season.'-W06', $season.'-W06'],
			],
			$this->getSoilActions($this->buildSeriesSoil($season, Series::ANNUAL)),
			'chaque semaine de chaque intervention se marque'
		);

		$this->assertEquals([], $this->getSoilActions($this->buildSeriesSoil($season, Series::PERENNIAL)), 'une pérenne ne marque pas la préparation du sol');

	}

	public function testRouteWritesOwnMembershipOnly(): void {

		$eMember = $this->getMemberF1(self::EMAIL_MEMBER);
		$eMemberOther = $this->getMemberF1(self::EMAIL_OTHER);

		if($this->assertDecorPresent($eMember->notEmpty() and $eMemberOther->notEmpty(), 'deux adhésions à F1, '.self::EMAIL_MEMBER.' et '.self::EMAIL_OTHER) === FALSE) {
			return;
		}

		// Sans build() : le point de départ du cas, masqué, quoi qu'une recette ait laissé sur les adhésions du décor
		\structure\Member::model()->whereId('IN', [$eMember['id'], $eMemberOther['id']])->update(['viewSoilTaskWeeks' => FALSE]);

		$this->assertEquals(\ReloadAction::class, $this->post(self::EMAIL_MEMBER, $eMember, '1'), 'la page se recharge');
		$this->assertTrue($this->readTaskWeeks($eMember), 'son adhésion affiche les semaines');

		$this->assertEquals(\NotAllowedAction::class, $this->post(self::EMAIL_MEMBER, $eMemberOther, '1'), 'refusé sur l\'adhésion d\'une autre personne');
		$this->assertFalse($this->readTaskWeeks($eMemberOther), 'son adhésion n\'a pas bougé');

	}

	/**
	 * Une série en planches posée sur deux planches, avec deux actions de préparation du sol sans fqn : un travail du sol
	 * en W05 et W07, une occultation en W06.
	 *
	 * @return array{0: Series, 1: \work\Action, 2: \work\Action}
	 */
	private function createSoilSeries(): array {

		$season = $this->getSeason();

		$eActionTillage = $this->createActionSoil('Travail du sol du décor', self::COLOR_TILLAGE);
		$eActionCover = $this->createActionSoil('Occultation du décor', self::COLOR_COVER);

		$ePlot = $this->createPlot($this->createZone());

		$eSeries = $this->createSeriesBed();
		$this->createPlace($eSeries, $this->createBed($ePlot), 10);
		$this->createPlace($eSeries, $this->createBed($ePlot), 10);

		$eCultivation = $this->createCultivation($eSeries);

		// Créées hors de l'ordre des semaines, W07 deux fois : la répartition les range et n'en garde qu'une de chaque
		$this->createTaskSoil($eCultivation, $eActionTillage, $season.'-W07');
		$this->createTaskSoil($eCultivation, $eActionTillage, $season.'-W05');
		$this->createTaskSoil($eCultivation, $eActionTillage, $season.'-W07');
		$this->createTaskSoil($eCultivation, $eActionCover, $season.'-W06');

		return [$eSeries, $eActionTillage, $eActionCover];

	}

	private function createActionSoil(string $name, string $color): \work\Action {

		$eAction = new \work\Action([
			'structure' => $this->eStructure,
			'name' => $name.' '.uniqid(),
			'categories' => [$this->getCategoryCulture()['id']],
			'color' => $color,
		]);

		\work\ActionLib::create($eAction);

		// Sans build() ni ActionLib::update() : le produit donne à une action qui passe à la préparation du sol son id pour
		// fqn, et le cas veut deux actions sans fqn, qu'une action du référentiel peut porter
		\work\Action::model()->update($eAction, ['soil' => TRUE, 'fqn' => NULL]);

		return $eAction;

	}

	private function createTaskSoil(Cultivation $eCultivation, \work\Action $eAction, string $week): void {

		$eTask = new Task([
			'structure' => $this->eStructure,
			'series' => $eCultivation['series'],
			'cultivation' => $eCultivation,
			'plant' => $eCultivation['plant'],
			'action' => $eAction,
			'category' => $this->getCategoryCulture(),
			'status' => Task::TODO,
			'plannedWeek' => $week,
			'plannedDate' => NULL,
			'repeatMaster' => new Repeat(),
		]);

		TaskLib::create($eTask);

	}

	/**
	 * La série de chaque emplacement de $eSeries, par planche, comme l'assolement la charge.
	 *
	 * @return array<int, Series>
	 */
	private function loadPlaces(Series $eSeries, bool $withTaskWeeks): array {

		\work\WorkSetting::forgetMainActions();

		$season = $this->getSeason();

		$cZone = \map\ZoneLib::getByStructure($this->eStructure, season: $season);
		\map\PlotLib::putFromZoneWithSeries($this->eStructure, $cZone, $season, [$season], onlySeries: TRUE, withTaskWeeks: $withTaskWeeks);

		$places = [];

		foreach($cZone as $eZone) {
			foreach($eZone['cPlot'] as $ePlot) {
				foreach($ePlot['cBed'] as $eBed) {
					foreach($eBed['cPlace'] as $ePlace) {

						if($ePlace['series']->is($eSeries)) {
							$places[$eBed['id']] = $ePlace['series'];
						}

					}
				}
			}
		}

		return $places;

	}

	/** Une série montée à la main, sans culture, qui porte le travail du sol en W05, W07 et W09 et l'occultation en W06. */
	private function buildSeriesSoil(int $season, string $cycle): Series {

		return new Series([
			'cycle' => $cycle,
			'cTaskSoil' => new \Collection([
				1 => new Task(['action' => new \work\Action(['color' => self::COLOR_TILLAGE]), 'weeks' => [$season.'-W05', $season.'-W07', $season.'-W09']]),
				2 => new Task(['action' => new \work\Action(['color' => self::COLOR_COVER]), 'weeks' => [$season.'-W06']]),
			]),
		]);

	}

	private function getSoilActions(Series $eSeries): array {

		\work\ActionLib::getMainByStructure($this->eStructure);

		$actions = new \ReflectionMethod(PlaceUi::class, 'getSoilActions')->invoke(NULL, $this->eStructure, $eSeries, new \Collection());

		return array_map(fn(array $action) => [$action['color'], $action['weekStart'], $action['weekStop']], $actions);

	}

	// Sans build() : le réglage de la personne en ligne, que le cas veut affiché ou masqué
	private function setTaskWeeks(bool $taskWeeks): void {

		\structure\Member::model()
			->whereUser(\user\ConnectionLib::getOnline())
			->whereStructure($this->eStructure)
			->update(['viewSoilTaskWeeks' => $taskWeeks]);

		\structure\MemberLib::clearCache();

	}

	private function getMemberF1(string $email): \structure\Member {

		$eUser = \user\UserLib::getByEmail($email);

		if($eUser->empty()) {
			return new \structure\Member();
		}

		return \structure\Member::model()
			->select(['id'])
			->whereStructure(\structure\FixtureLib::F1)
			->whereUser($eUser)
			->get();

	}

	private function readTaskWeeks(\structure\Member $eMember): bool {

		return \structure\Member::model()
			->select(['viewSoilTaskWeeks'])
			->whereId($eMember['id'])
			->get()['viewSoilTaskWeeks'];

	}

	/**
	 * La route jouée comme par le navigateur, sous le compte `$email`, et la classe de ce qu'elle lève. Le modèle est
	 * `post()` de `TimeWindowRoute.t.php`.
	 */
	private function post(string $email, \structure\Member $eMember, string $value): string {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$eUserBefore = \user\ConnectionLib::getOnline();

		\user\ConnectionLib::setOnline(\user\UserLib::getByEmail($email));
		\structure\MemberLib::clearCache();

		$method = new \ReflectionProperty(\Route::class, 'requestMethod');
		$methodBefore = $method->getValue();
		$method->setValue(NULL, 'POST');

		[$getBefore, $postBefore, $requestBefore] = [$_GET, $_POST, $_REQUEST];
		$_GET = [];
		$_POST = ['id' => (string)$eMember['id'], 'viewSoilTaskWeeks' => $value];
		$_REQUEST = $_POST;

		try {
			\Page::execute([['structure/member', 'doUpdateSoilTaskWeeks', [], NULL]], new \stdClass());
		} catch(\Action $eAction) {
			return get_class($eAction);
		} catch(\Throwable $exception) {
			return get_class($exception).' '.$exception->getMessage();
		} finally {
			[$_GET, $_POST, $_REQUEST] = [$getBefore, $postBefore, $requestBefore];
			$method->setValue(NULL, $methodBefore);
			\user\ConnectionLib::setOnline($eUserBefore);
			\structure\MemberLib::clearCache();
		}

		return 'aucune action';

	}

}
?>
