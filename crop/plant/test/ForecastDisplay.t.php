<?php
namespace plant;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le tableau « Par espèce » d'une saison sans ligne (`ForecastUi::display()`) : à la place du tableau, qui peut écrire le
 * prévisionnel reçoit l'affiche et les gestes qui le remplissent, la création d'une série, l'ajout d'une ligne et la
 * reprise du plan de paniers quand il y en a un ; qui ne le peut pas n'en reçoit aucun. Une saison dont toutes les lignes
 * sont retirées ne propose pas de première série. Les gestes sont lus par la route qu'ils appellent, que la page doit
 * porter.
 *
 * La page (`/ferme/{id}/previsionnel`) ne pose ni l'onglet « Réalisé » ni l'astuce au-dessus de l'affiche d'une saison
 * vide, et les rend dès la première ligne.
 *
 * Les droits sont lus sur F1 sous deux comptes du décor : Alice, qui administre F1, et David, qui l'observe. La saison qui
 * garde son tableau pose sa ligne dans la transaction du cas (`SeriesFixtureTest`).
 *
 * Lancement : dev/test package=plant file=ForecastDisplay
 */
class ForecastDisplayTest extends \series\SeriesFixtureTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F1;
	const SEASON = 2026;

	/** Une saison qui a une ligne garde son tableau, sans bloc vide ni phrase des lignes retirées. */
	public function testList(): void {

		$eStructure = $this->connect('decor.f1.admin@example.org');

		if($this->assertDecorPresent($eStructure->notEmpty() and new Forecast(['structure' => $eStructure])->canCreate(), 'Alice Décor écrit le prévisionnel de F1') === FALSE) {
			return;
		}

		$season = $this->getSeason();

		$this->insertForecast($eStructure, $season);

		$ccForecast = ForecastLib::getByStructure($eStructure, $season, \series\CultivationLib::getForForecast($eStructure, $season));

		$h = new ForecastUi()->display($eStructure, $season, $ccForecast, ForecastLib::getSearch(NULL));

		$this->assertTrue(str_contains($h, 'id="forecast-list"'), 'le tableau de la saison');
		$this->assertFalse(str_contains($h, 'util-start-poster'), 'sans affiche');
		$this->assertFalse(str_contains($h, 'class="util-empty"'), 'sans phrase des lignes retirées');

	}

	/** Alice ajoute une ligne et crée une série depuis l'affiche, sans tableau ni bouton en tête. */
	public function testEmptyWriter(): void {

		$eStructure = $this->connect('decor.f1.admin@example.org');

		if($this->assertDecorPresent($eStructure->notEmpty() and new Forecast(['structure' => $eStructure])->canCreate(), 'Alice Décor écrit le prévisionnel de F1') === FALSE) {
			return;
		}

		$this->assertTrue(new \series\Series(['structure' => $eStructure])->canCreate(), 'Alice Décor crée les séries de F1');

		$h = $this->display($eStructure);

		$this->assertFalse(str_contains($h, 'id="forecast-list"'), 'pas de tableau sans ligne');
		$this->assertEquals(1, substr_count($h, 'href="/plant/forecast:create?structure='.$eStructure['id'].'&season='.self::SEASON.'"'), 'un seul ajout de ligne, celui de l\'affiche');
		$this->assertTrue(str_contains($h, 'data-get="/series/series:createFrom?structure='.$eStructure['id'].'&season='.self::SEASON.'"'), 'la création d\'une série de la saison');
		$this->assertTrue(str_contains($h, 'util-start-poster'), 'l\'affiche du prévisionnel');
		$this->assertFalse(str_contains($h, '/plant/forecast:composition'), 'pas de plan de paniers à reprendre');

	}

	/** Le plan de paniers qui compose la saison se reprend depuis l'affiche, et rien ne le propose à qui n'écrit pas. */
	public function testEmptyComposition(): void {

		$eCompositionPlan = new \toolbox\CompositionPlan(['id' => 1]);

		$eStructure = $this->connect('decor.f1.admin@example.org');

		if($this->assertDecorPresent($eStructure->notEmpty() and new Forecast(['structure' => $eStructure])->canCreate(), 'Alice Décor écrit le prévisionnel de F1') === FALSE) {
			return;
		}

		$link = 'href="'.ForecastUi::urlComposition($eStructure, self::SEASON).'"';

		$this->assertEquals(1, substr_count($this->display($eStructure, eCompositionPlan: $eCompositionPlan), $link), 'la reprise du plan de paniers');

		$eStructure = $this->connect('decor.f1.observateur@example.org');

		$this->assertFalse(str_contains($this->display($eStructure, eCompositionPlan: $eCompositionPlan), $link), 'David Décor n\'a pas la reprise');

	}

	/** La page d'une saison vide n'a que l'affiche ; la première ligne lui rend ses onglets et son astuce. */
	public function testPage(): void {

		$eStructure = $this->connect('decor.f1.admin@example.org');

		if($this->assertDecorPresent($eStructure->notEmpty() and $eStructure->canAnalyzeCommercialisation(), 'Alice Décor analyse les ventes de F1') === FALSE) {
			return;
		}

		$season = $this->getSeason();
		$tab = 'href="'.\structure\StructureUi::urlCultivationForecastSold($eStructure, $season).'"';

		// Une saison sans ligne recopie la dernière saison qui en a : la structure n'en garde aucune, dans la transaction du cas
		Forecast::model()
			->whereStructure($eStructure)
			->delete();

		\structure\Tip::model()
			->whereUser(\user\ConnectionLib::getOnline())
			->delete();

		$h = $this->renderPage($eStructure, $season);

		$this->assertTrue(str_contains($h, 'util-start-poster'), 'l\'affiche de la saison vide');
		$this->assertFalse(str_contains($h, $tab), 'sans l\'onglet du réalisé');
		$this->assertFalse(str_contains($h, 'id="tip-series-forecast-help"'), 'sans l\'astuce, que l\'affiche remplace');

		$this->insertForecast($eStructure, $season);

		$h = $this->renderPage($eStructure, $season);

		$this->assertTrue(str_contains($h, 'id="forecast-list"'), 'le tableau de la première ligne');
		$this->assertTrue(str_contains($h, $tab), 'l\'onglet du réalisé');
		$this->assertTrue(str_contains($h, 'id="tip-series-forecast-help"'), 'l\'astuce, que la saison vide n\'a pas fait passer pour lue');

	}

	/** Toutes les lignes retirées : Alice garde l'ajout d'une ligne, en tête, sans proposition de première série. */
	public function testHiddenWriter(): void {

		$eStructure = $this->connect('decor.f1.admin@example.org');

		if($this->assertDecorPresent($eStructure->notEmpty() and new Forecast(['structure' => $eStructure])->canCreate(), 'Alice Décor écrit le prévisionnel de F1') === FALSE) {
			return;
		}

		$h = $this->display($eStructure, hidden: TRUE);

		$this->assertFalse(str_contains($h, 'id="forecast-list"'));
		$this->assertEquals(1, substr_count($h, 'href="/plant/forecast:create?structure='.$eStructure['id'].'&season='.self::SEASON.'"'), 'l\'ajout d\'une ligne en tête');
		$this->assertFalse(str_contains($h, '/series/series:createFrom'), 'pas de première série sur une saison qui a des lignes retirées');
		$this->assertTrue(str_contains($h, 'class="util-empty"'), 'la saison dit que ses lignes sont retirées');

	}

	/** David n'écrit pas le prévisionnel et ne crée pas de série : ni tableau, ni geste, saison vide ou toutes lignes retirées. */
	public function testEmptyReader(): void {

		$eStructure = $this->connect('decor.f1.observateur@example.org');

		if($this->assertDecorPresent($eStructure->notEmpty() and $eStructure->canAnalyzeProduction(), 'David Décor analyse la production de F1') === FALSE) {
			return;
		}

		$this->assertFalse(new Forecast(['structure' => $eStructure])->canCreate(), 'David Décor n\'écrit pas le prévisionnel de F1');
		$this->assertFalse(new \series\Series(['structure' => $eStructure])->canCreate(), 'David Décor ne crée pas de série sur F1');

		foreach([FALSE, TRUE] as $hidden) {

			$h = $this->display($eStructure, $hidden);

			$this->assertFalse(str_contains($h, 'id="forecast-list"'));
			$this->assertFalse(str_contains($h, '/plant/forecast:create'));
			$this->assertFalse(str_contains($h, '/series/series:createFrom'));
			$this->assertEquals($hidden, str_contains($h, 'class="util-empty"'), 'la phrase des lignes retirées, et elle seule');

		}

	}

	private function display(\structure\Structure $eStructure, bool $hidden = FALSE, \toolbox\CompositionPlan $eCompositionPlan = new \toolbox\CompositionPlan()): string {
		return new ForecastUi()->display($eStructure, self::SEASON, new \Collection(), ForecastLib::getSearch(NULL), $hidden, $eCompositionPlan);
	}

	/** Le corps que la page du prévisionnel rend au compte connecté. */
	private function renderPage(\structure\Structure $eStructure, int $season): string {

		$action = $this->replayPage('series/index', '/ferme/{id}/previsionnel/{season}', 'GET', \user\ConnectionLib::getOnline(), ['id' => (string)$eStructure['id'], 'season' => (string)$season]);

		if($action instanceof \ViewAction === FALSE) {
			$this->assertTrue(FALSE, 'la page du prévisionnel répond ('.$this->describeThrown($action).')');
			return '';
		}

		return $this->renderReplayed($action, 'series/index', 'forecast');

	}

	// Sans ForecastLib::create() : le décor pose une prévision valide, dans la transaction du cas
	private function insertForecast(\structure\Structure $eStructure, int $season): void {

		$eForecast = new Forecast([
			'structure' => $eStructure,
			'season' => $season,
			'plant' => $this->getPlant(),
			'unit' => Forecast::KG,
			'quantity' => 10,
			'privatePrice' => 2.0,
			'privatePart' => 100,
			'proPrice' => NULL,
			'proPart' => 0,
		]);

		Forecast::model()->insert($eForecast);

	}

	private function connect(string $email): \structure\Structure {

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail($email)
			->get();

		\user\ConnectionLib::setOnline($eUser);

		return \structure\StructureLib::getById(self::STRUCTURE);

	}

}
?>
