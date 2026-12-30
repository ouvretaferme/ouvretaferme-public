<?php
namespace asset;

/**
 * « Téléverser un autre fichier » sur l'aperçu d'un import d'immobilisations.
 *
 * L'aperçu vit dans le cache jusqu'à l'import ou à son effacement, que seule l'action
 * `asset/csv:doResetAssets` fait, en POST, comme les imports des produits, des clients et des tiers :
 * un GET n'efface rien, pour qu'un lien posé ailleurs ne vide pas l'aperçu d'un autre. La page joue ici
 * les routes pour de vrai (`Page::execute()`). Le lien que l'aperçu rend se suit tel quel : sa cible
 * est le contrat.
 *
 * Lancement : dev/test package=asset file=CsvReset
 */
class CsvResetTest extends \account\AccountingTest {

	private const HEAD = 'account,description,value,economic_mode,economic_duration,economic_amortization,fiscal_mode,fiscal_duration,acquisition_date,start_date,residual_value';

	private array $viewsCachedInitial;

	/** La page vérifie `canManageAccounting`, et personne n'est connecté en CLI. */
	public function setUp(): void {

		parent::setUp();

		$eMember = \structure\Member::model()
			->select(['user'])
			->join(\structure\Role::model(), 'm1.role = m2.id AND m2.admin = 1')
			->where('m1.structure', $this->eStructure['id'])
			->where('m1.status', \structure\Member::IN)
			->sort(['m1.id' => SORT_ASC])
			->get();

		if($eMember->empty()) {
			throw new \Exception('Aucun administrateur en poste sur la structure #'.static::STRUCTURE);
		}

		\user\ConnectionLib::setOnline($eMember['user']);

		// L'exercice qu'un test joué avant a laissé consulté, clos peut-être, ferait renvoyer la page : elle se joue pour
		// un compte qui n'a rien choisi, en vidant le mémo du processus sans toucher à Redis
		$views = new \ReflectionProperty(\structure\MemberLib::class, 'viewsCached');
		$this->viewsCachedInitial = $views->getValue();
		$key = new \ReflectionMethod(\structure\MemberLib::class, 'getViewsCachedKey')->invoke(NULL, $this->eStructure['id'], $eMember['user']['id']);
		$views->setValue(NULL, [$key => []] + $this->viewsCachedInitial);

		// L'aperçu juge chaque ligne sur l'exercice de la structure connectée, comme la page le pose
		$this->eStructure['eFinancialYear'] = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();
		\structure\Structure::getConnected()['eFinancialYear'] = $this->eStructure['eFinancialYear'];

		CsvLib::reset($this->eStructure);

	}

	public function tearDown(): void {

		CsvLib::reset($this->eStructure);

		new \ReflectionProperty(\structure\MemberLib::class, 'viewsCached')->setValue(NULL, $this->viewsCachedInitial);

		parent::tearDown();

	}

	public function testResetClearsThePreview(): void {

		$this->upload();

		$this->assertEquals(':importFile', $this->getViewPath($this->runPage('importAssets', [])), 'un fichier téléversé : la route affiche son aperçu');

		$this->assertEquals(':importFile', $this->getViewPath($this->runPage('importAssets', ['reset' => ''])), 'un GET qui porte reset n\'efface pas l\'aperçu');

		$this->assertEquals(\RedirectAction::class, get_class($this->runPage('doResetAssets', [], method: 'POST')), 'l\'effacement renvoie au formulaire d\'import');
		$this->assertEquals(NULL, CsvLib::getAssets($this->eStructure, $this->eStructure['eFinancialYear']), 'et l\'aperçu n\'est plus en cache');

		$this->assertEquals(':index', $this->getViewPath($this->runPage('importAssets', [])), 'la route de l\'aperçu, rouverte, ne réaffiche pas l\'ancien fichier');

	}

	public function testOtherFileLinkClearsThePreview(): void {

		$this->upload();

		$action = $this->runPage('importAssets', []);
		$this->assertEquals(':importFile', $this->getViewPath($action), 'un fichier téléversé : la route affiche son aperçu');

		[$page, $name, $input] = $this->getResetLink(new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action));

		$this->assertEquals(\RedirectAction::class, get_class($this->runPage($name, $input, $page, 'POST')), 'le lien renvoie au formulaire d\'import');
		$this->assertEquals(NULL, CsvLib::getAssets($this->eStructure, $this->eStructure['eFinancialYear']), 'le lien efface l\'aperçu en cache');

	}

	/** Le cas d'un envoi refusé, que `doImportAssets` renvoie sur cette route sans aperçu en cache. */
	public function testNoPreviewShowsTheForm(): void {

		$this->assertEquals(':index', $this->getViewPath($this->runPage('importAssets', ['error' => 'main\csvSource'])), 'sans aperçu : la route rend le formulaire d\'import');

	}

	/** Pose le fichier comme le ferait un envoi HTTP. */
	private function upload(): void {

		\Upload::simulate('csv', implode("\n", [self::HEAD, '2154,Balance,100.00,L,84,0,L,84,2026-06-23,2026-06-23,0']), 'test.csv');

		CsvLib::uploadAssets($this->eStructure);

		unset($_FILES['csv']);

	}

	private function getViewPath(\Action $action): ?string {

		$this->assertEquals(\ViewAction::class, get_class($action), 'la route affiche une page');

		return new \ReflectionProperty(\ViewAction::class, 'path')->getValue($action);

	}

	/**
	 * Le lien qui efface l'aperçu dans son en-tête, posté en ajax, découpé en page, route et paramètres. La vue se rend
	 * sans gabarit, comme `\pass\PassFixtureTest::renderView()` ; l'en-tête reste sur `$t->mainTitle`.
	 *
	 * @return array{0: string, 1: string, 2: array}
	 */
	private function getResetLink(\stdClass $data): array {

		$view = $this->getView('asset/csv', 'importFile');

		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);
		$template->setData($data);

		$level = ob_get_level();
		ob_start();

		try {
			new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);
		} finally {
			while(ob_get_level() > $level) {
				ob_end_clean();
			}
		}

		$this->assertEquals(1, preg_match_all('/data-ajax="([^"]*:doResetAssets[^"]*)"/', $template->mainTitle, $matches), 'l\'en-tête de l\'aperçu porte un lien qui efface l\'aperçu');

		$url = html_entity_decode($matches[1][0]);

		parse_str((string)parse_url($url, PHP_URL_QUERY), $input);
		[$page, $name] = explode(':', ltrim(parse_url($url, PHP_URL_PATH), '/')) + [1 => 'index'];

		return [$page, $name, $input];

	}

	/** La page exécutée pour de vrai (`Page::execute()`), avec la requête qu'un navigateur ou un lien ajax aurait posée. */
	private function runPage(string $name, array $input, string $page = 'asset/csv', string $method = 'GET'): \Action {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, $method);

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];

		$input += ['structure' => (string)static::STRUCTURE, 'id' => (string)static::STRUCTURE];

		$_GET = ($method === 'GET') ? $input : ['structure' => $input['structure']];
		$_POST = ($method === 'POST') ? $input : [];
		$_REQUEST = $input;

		ob_start();

		try {
			\Page::execute([[$page, $name, [], NULL]], new \stdClass());
		} catch(\Action $action) {
			return $action;
		} finally {
			ob_end_clean();
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
		}

		throw new \Exception($page.':'.$name.' n\'a levé aucune action');

	}

}
