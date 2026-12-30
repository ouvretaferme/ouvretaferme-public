<?php
namespace map;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * La saison que la frise de la scène demande à la page qui la porte (`SceneLib::isTimeline()`, `SceneLib::validateSeason()`) : /plan-3d et
 * /series-3d, à l'adresse et sous le droit qu'elles ont pour un navigateur, répondent la scène d'une autre saison, ou un refus qui ne
 * change ni la saison retenue pour le membre ni l'écran.
 *
 * Le décor est celui de `series\SeriesFixtureTest` sur la structure `FixtureLib::F1`, monté dans la transaction de chaque méthode.
 *
 * Lancement : dev/test package=map file=SceneSeason
 */
class SceneSeasonTest extends \series\SeriesFixtureTest {

	use \structure\PageReplayFixture;

	const ADMIN = 'decor.f1.admin@example.org';

	const PAGES = ['plan-3d', 'series-3d'];

	public function testTheTimelineReadsAnotherSeason(): void {

		if($this->requirePlan() === FALSE) {
			return;
		}

		$season = $this->getSeason();

		foreach(self::PAGES as $page) {

			$data = new \stdClass();

			$this->assertEquals(':sceneSeason', $this->ask($page, $season - 1, data: $data), $page.' : la frise reçoit la scène seule');
			$this->assertEquals([$season - 1, $season - 1], [$data->season, $data->scene['season']], $page.' : celle de la saison demandée');
			$this->assertEquals($season - 1, $this->getSeasonKept(), $page.' : que la prochaine page ouvrira');
			$this->assertEquals(':scene', $this->ask($page, $season, origin: NULL), $page.' : un navigateur reçoit la page');

		}

	}

	public function testARefusedSeasonChangesNothing(): void {

		if($this->requirePlan() === FALSE) {
			return;
		}

		$season = $this->getSeason();

		foreach(self::PAGES as $page) {

			$this->ask($page, $season);

			$this->assertEquals('map\Scene::season.empty', $this->ask($page, $season - 2), $page.' : une saison sans parcelle');
			$this->assertEquals('map\Scene::season.empty', $this->ask($page, $season + 9), $page.' : une saison que la structure n\'a pas ouverte');
			$this->assertEquals('dev\403', $this->ask($page, $season - 1, logged: FALSE), $page.' : une session expirée, sans quitter l\'écran');
			$this->assertEquals($season, $this->getSeasonKept(), $page.' : la saison du membre reste la sienne');

		}

	}

	/**
	 * F2 est du même réseau que F1 et n'y partage pas sa production. La première structure de la base ne convient pas : c'est une ferme
	 * école, que tout compte connecté peut lire (`Structure::canSchool()`).
	 */
	public function testTheRightIsTheOneOfThePage(): void {

		$eStructureForeign = \structure\StructureLib::getById(\structure\FixtureLib::F2);

		if($this->requirePlan() === FALSE or $this->assertDecorPresent($eStructureForeign->notEmpty(), 'la structure FixtureLib::F2') === FALSE) {
			return;
		}

		foreach(self::PAGES as $page) {

			foreach([SceneUi::ORIGIN_SEASON, NULL] as $origin) {

				$data = new \stdClass();

				$this->assertEquals('NotAllowedAction', $this->ask($page, $this->getSeason(), origin: $origin, eStructure: $eStructureForeign, data: $data), $page.' : la structure d\'un autre se refuse, par la frise comme par l\'adresse');
				$this->assertFalse(isset($data->season), $page.' : avant de lire son plan');

			}

		}

	}

	/** Une parcelle tracée, exploitée depuis la saison d'avant : la scène a de quoi se montrer cette saison-là et les suivantes. */
	private function requirePlan(): bool {

		$season = $this->getSeason();

		if(
			$this->requireMember() === FALSE or
			$this->assertDecorPresent(Zone::model()->whereStructure($this->eStructure)->count() === 0, 'la structure '.static::STRUCTURE.' sans parcelle à elle') === FALSE
		) {
			return FALSE;
		}

		// Sans build() : le cas ne veut que les saisons ouvertes
		ConfigurationLib::updateProperties($this->eStructure, ['seasonFirst' => $season - 2, 'seasonLast' => $season]);

		ZoneLib::create(new Zone([
			'name' => 'Parcelle de Anatole '.uniqid(),
			'structure' => $this->eStructure,
			'area' => 10000,
			'coordinates' => [[3.0, 45.0], [3.2, 45.0], [3.2, 45.2], [3.0, 45.0]],
			'seasonFirst' => $season - 1,
			'seasonLast' => NULL,
		]));

		return TRUE;

	}

	/** La vue que la page rend, le refus qu'elle lève, ou la classe de son action. */
	private function ask(string $page, int $season, bool $logged = TRUE, ?string $origin = SceneUi::ORIGIN_SEASON, \structure\Structure $eStructure = new \structure\Structure(), ?\stdClass $data = NULL): string {

		$structure = $eStructure->empty() ? $this->eStructure['id'] : $eStructure['id'];
		$eUser = $logged ? \user\UserLib::getByEmail(self::ADMIN) : new \user\User();

		$requestedOrigin = new \ReflectionProperty(\Route::class, 'requestedOrigin');
		$requestedOriginInitial = $requestedOrigin->getValue();
		$requestedOrigin->setValue(NULL, $origin);

		\structure\MemberLib::clearCache();

		try {
			$thrown = $this->replayPage('ferme/'.$structure.'/'.$page.'/'.$season, NULL, 'GET', $eUser, [], data: $data, rethrow: TRUE);
		} finally {
			$requestedOrigin->setValue(NULL, $requestedOriginInitial);
			\structure\MemberLib::clearCache();
		}

		if($thrown instanceof \ViewAction) {
			return new \ReflectionProperty(\ViewAction::class, 'path')->getValue($thrown) ?? ':scene';
		} else if($thrown instanceof \FailAction) {
			return $thrown->getMessage();
		} else {
			return get_class($thrown);
		}

	}

	private function getSeasonKept(): ?int {

		return \structure\Member::model()
			->whereStructure($this->eStructure)
			->whereUser(\user\UserLib::getByEmail(self::ADMIN))
			->getValue('viewSeason');

	}

}
?>
