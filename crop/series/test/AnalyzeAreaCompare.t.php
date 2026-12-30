<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Les deux saisons que les surfaces cultivées montrent au téléphone (`/ferme/{id}/analyses/cultures/{season}/area`) : celle de
 * l'adresse, et celle que `?compare=` demande ou la précédente. Une saison choisie reste dans l'adresse, qu'un rechargement
 * relit.
 *
 * Lancement : dev/test package=series file=AnalyzeAreaCompare
 */
class AnalyzeAreaCompareTest extends SeriesFixtureTest {

	use \structure\PageReplayFixture;

	const EMAIL_ADMIN = 'decor.f1.admin@example.org';

	public function testChosenSeason(): void {

		$seasons = [2027, 2026, 2025, 2024];

		$this->assertEquals(2024, \plant\AnalyzeLib::getSeasonCompare($seasons, 2026, 2024), 'celle que l\'adresse demande');
		$this->assertEquals(2025, \plant\AnalyzeLib::getSeasonCompare($seasons, 2026, NULL), 'sans demande, la précédente');
		$this->assertEquals(2025, \plant\AnalyzeLib::getSeasonCompare($seasons, 2026, 2019), 'une saison que la structure n\'a pas ne se compare pas');
		$this->assertEquals(2025, \plant\AnalyzeLib::getSeasonCompare($seasons, 2026, 2026), 'une saison ne se compare pas à elle-même');
		$this->assertEquals(2025, \plant\AnalyzeLib::getSeasonCompare($seasons, 2024, NULL), 'la plus ancienne se compare à la suivante');
		$this->assertEquals(NULL, \plant\AnalyzeLib::getSeasonCompare([2026], 2026, 2025), 'une seule saison ne se compare à rien');

	}

	public function testAddressKeepsTheChosenSeason(): void {

		$season = $this->getSeason();

		// Trois saisons au plan, quelles que soient celles du décor. Sans build() : l'écran n'en ajoute qu'une à la fois
		\map\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['seasonFirst' => $season - 2, 'seasonLast' => $season]);
		\structure\ConfigurationLib::forget($this->eStructure);

		$url = \structure\StructureUi::urlAnalyzeCultivation($this->eStructure, $season, \structure\Member::AREA);

		$this->assertEquals([$season - 1, $url], $this->open($season, []), 'sans choix, la saison précédente et l\'adresse nue');
		$this->assertEquals([$season - 2, $url.'?compare='.($season - 2)], $this->open($season, ['compare' => (string)($season - 2)]), 'la saison choisie reste dans l\'adresse');

		foreach(['inconnue' => (string)($season - 40), 'lue' => (string)$season, 'vide' => '', 'en texte' => 'abc'] as $case => $compare) {
			$this->assertEquals([$season - 1, $url], $this->open($season, ['compare' => $compare]), 'une saison '.$case.' n\'entre pas dans l\'adresse');
		}

	}

	/** La saison comparée, et l'adresse que la page laisse au navigateur. */
	private function open(int $season, array $input): array {

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(self::EMAIL_ADMIN)
			->get();

		if($eUser->empty()) {
			throw new \Exception('le décor ne porte pas '.self::EMAIL_ADMIN);
		}

		\structure\MemberLib::clearCache();

		$input += [
			'id' => (string)$this->eStructure['id'],
			'season' => (string)$season,
			'category' => \structure\Member::AREA,
		];

		$action = $this->replayPage('series/index', '/ferme/{id}/analyses/cultures/{season}/{category}', 'GET', $eUser, $input);

		if($action instanceof \ViewAction === FALSE) {
			throw new \Exception('les surfaces ne s\'ouvrent pas : '.$this->describeThrown($action));
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		$view = $this->getView('series/index', 'analyzeCultivation');
		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);
		$template->setData($data);

		// La vue se joue dans la même requête que la page, dont replayPage() a déjà rendu l'adresse au processus
		$getInitial = $_GET;
		$_GET = $input;

		$level = ob_get_level();
		ob_start();

		try {
			new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);
		} finally {

			$_GET = $getInitial;

			while(ob_get_level() > $level) {
				ob_end_clean();
			}

		}

		$urls = [];

		foreach($template->getInstructions() as $instruction) {

			if($instruction instanceof \JavascriptInstruction === FALSE) {
				continue;
			}

			foreach(new \ReflectionProperty(\JavascriptInstruction::class, 'instructions')->getValue($instruction) as [$name, $arguments]) {
				if($name === 'replaceHistory') {
					$urls[] = $arguments[0];
				}
			}

		}

		if($this->assertEquals(1, count($urls), 'la page pose une adresse') === FALSE) {
			return [];
		}

		return [$data->seasonCompare, $urls[0]];

	}

}
?>
