<?php
namespace structure;

require_once __DIR__.'/PageReplayFixture.php';

/**
 * L'outil par lequel les tests jouent une page (`PageReplayFixture`) : une adresse résolue comme par un navigateur, un
 * `$data` préparé par le test, le code d'une `StatusAction`, une panne relancée sur demande, un envoi au nom de la
 * personne en ligne.
 *
 * Hors de la première méthode, la page jouée est posée par le test dans son processus (`addPage()`), pour choisir ce
 * qu'elle lit et ce qu'elle lève. Ce que l'outil fait d'une page nommée par son fichier est joué par chaque test qui
 * l'emploie.
 *
 * Lancement : dev/test package=structure file=PageReplay
 */
class PageReplayTest extends \dev\TransactionTest {

	use PageReplayFixture;

	const EMAIL = 'decor.f1.admin@example.org';
	const EMAIL_PREPARED = 'decor.f1.planning@example.org';

	// Le fichier de page auquel les pages du test s'ajoutent, et leur nom, qu'aucun fichier de page ne porte
	const PAGE = 'structure/feature';
	const NAME = 'zzReplay';

	private \user\User $eUser;
	private \user\User $eUserInitial;

	private \ReflectionProperty $requestMethod;
	private string $requestMethodInitial;

	private \ReflectionProperty $pages;
	private string $pagePath;
	private array $pagesInitial;

	protected function getTransactionModel(): \ModuleModel {
		return new StructureModel();
	}

	public function setUp(): void {

		parent::setUp();

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->eUser = \user\UserLib::getByEmail(self::EMAIL);

		$this->requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$this->requestMethodInitial = $this->requestMethod->getValue();

		$this->pagePath = \Package::getFileFromUri(self::PAGE, 'page');
		\Page::includeFile($this->pagePath);

		$this->pages = new \ReflectionProperty(\Page::class, 'pages');
		$this->pagesInitial = $this->pages->getValue()[$this->pagePath];

	}

	public function tearDown(): void {

		$this->removePages();
		$this->requestMethod->setValue(NULL, $this->requestMethodInitial);
		Structure::resetConnected();
		\user\ConnectionLib::setOnline($this->eUserInitial);

		parent::tearDown();

	}

	private function addPage(\Closure $create): void {
		new \Page()->post(self::NAME, $create);
	}

	// Ne retire que les pages du test : un fichier inclus par un rejeu ne l'est qu'une fois par processus, et d'autres tests en lisent les pages
	private function removePages(): void {
		$this->pages->setValue(NULL, [$this->pagePath => $this->pagesInitial] + $this->pages->getValue());
	}

	/** Le groupe `{id}` se lit dans l'adresse, avec ou sans la barre qui la commence, et sous la seule méthode que sa route sert. */
	public function testAddressIsResolvedAsForABrowser(): void {

		foreach(['/groupe/'.FixtureLib::G3, 'groupe/'.FixtureLib::G3] as $address) {

			$thrown = $this->replayPage($address, NULL, 'GET', $this->eUser, []);

			$this->assertEquals(\CommunityAction::class, get_class($thrown), $address.' sert la page du groupe : '.$this->describeThrown($thrown));
			$this->assertEquals(FixtureLib::G3, $this->getElementReplayed()['id'] ?? NULL, $address.' charge le groupe que l\'adresse nomme');

		}

		$thrown = $this->replayPage('/groupe/'.FixtureLib::G3, NULL, 'POST', $this->eUser, []);

		$this->assertEquals(\DataAction::class, get_class($thrown), 'un envoi à la même adresse joue la page introuvable : '.$this->describeThrown($thrown));
		$this->assertEquals('error:404', \Page::getRequest().':'.\Page::getName(), 'la page introuvable est celle du site');

	}

	/** La page reçoit l'objet du test, ce qu'il y a posé compris, et le test y relit ce que la page a préparé. */
	public function testPreparedDataReachesThePage(): void {

		$received = NULL;

		$this->addPage(function($data) use(&$received) {
			$received = [$data->prepared ?? NULL, $data->eUserOnline['id'], $data->isLogged, $data->logInExternal, $data->browserObsolete];
			$data->written = 'posé par la page';
			throw new \ViewAction($data);
		});

		$eUserPrepared = \user\UserLib::getByEmail(self::EMAIL_PREPARED);

		// Chaque valeur diffère de celle que l'outil poserait
		$data = new \stdClass();
		$data->prepared = 'posé par le test';
		$data->eUserOnline = $eUserPrepared;
		$data->isLogged = FALSE;
		$data->logInExternal = ['prepared'];
		$data->browserObsolete = TRUE;

		$this->replayPage(self::PAGE, self::NAME, 'POST', $this->eUser, [], data: $data);

		$this->assertEquals(['posé par le test', $eUserPrepared['id'], FALSE, ['prepared'], TRUE], $received, 'la page lit ce que le test a posé');
		$this->assertEquals('posé par la page', $data->written ?? NULL, 'le test relit ce que la page a posé');

		$this->replayPage(self::PAGE, self::NAME, 'POST', $this->eUser, []);

		$this->assertEquals([NULL, $this->eUser['id'], TRUE, NULL, FALSE], $received, 'sans objet préparé, la page reçoit un objet neuf, complété par l\'outil');

	}

	/** Le code d'une `StatusAction`, écrit sur la sortie, se lit après le rejeu, et ne survit pas au suivant. */
	public function testStatusIsRead(): void {

		$this->addPage(function() {
			echo '404 lignes écrites avant'."\n";
			throw new \StatusAction(503);
		});

		$thrown = $this->replayPage(self::PAGE, self::NAME, 'POST', $this->eUser, []);

		$this->assertEquals(\StatusAction::class, get_class($thrown), 'témoin : la page rend un code : '.$this->describeThrown($thrown));
		$this->assertEquals(503, $this->getStatusReplayed(), 'le code est celui de la page');

		$this->removePages();
		$this->addPage(fn() => throw new \VoidAction());

		$this->replayPage(self::PAGE, self::NAME, 'POST', $this->eUser, []);

		$this->assertEquals(NULL, $this->getStatusReplayed(), 'une autre action n\'a pas de code');

	}

	/** Une panne se rend, ou se relance quand le test le demande : l'état du processus est rendu dans les deux cas. */
	public function testRethrowStopsOnWhatIsNotAnAction(): void {

		\user\ConnectionLib::setOnline(new \user\User());
		Structure::setConnected(new Structure(['id' => FixtureLib::F1]));
		// Le rejeu pose POST : partir d'une autre méthode montre qu'elle est rendue
		$this->requestMethod->setValue(NULL, 'GET');

		$initial = $this->getState();

		$gestures = [
			\TypeError::class => fn() => throw new \TypeError('panne de la page'),
			ReplayWithoutActionException::class => fn() => NULL,
		];

		foreach($gestures as $expected => $gesture) {

			$this->removePages();
			$this->addPage($gesture);

			$thrown = $this->replayPosted(FALSE);

			$this->assertEquals($expected, get_class($thrown), 'sans demande, la panne se rend');
			$this->assertEquals($initial, $this->getState(), $expected.' rendue laisse le processus comme avant');

			try {
				$this->replayPosted(TRUE);
				$rethrown = NULL;
			} catch(\Throwable $e) {
				$rethrown = $e::class;
			}

			$this->assertEquals($expected, $rethrown, 'sur demande, elle se relance');
			$this->assertEquals($initial, $this->getState(), $expected.' relancée laisse le processus comme avant');

		}

		$this->removePages();
		$this->addPage(fn() => throw new \NotExpectedAction('refus de la page'));

		$this->assertEquals(\NotExpectedAction::class, get_class($this->replayPosted(TRUE)), 'une action se rend toujours, un refus compris');

	}

	// Un envoi qui pose une valeur à lui dans chaque superglobale : ce que l'outil ne rendrait pas se lirait ensuite
	private function replayPosted(bool $rethrow): \Throwable {
		return $this->replayPage(self::PAGE, self::NAME, 'POST', $this->eUser, ['posted' => '1'], ['addressed' => '1'], ['HTTP_ZZREPLAY' => '1'], rethrow: $rethrow);
	}

	/** Ce que l'outil change le temps d'un rejeu. De `$_SERVER`, la seule variable posée : le reste porte l'environnement du poste. */
	private function getState(): array {
		return [
			'method' => \Route::getRequestMethod(),
			'get' => $_GET,
			'post' => $_POST,
			'request' => $_REQUEST,
			'server' => $_SERVER['HTTP_ZZREPLAY'] ?? NULL,
			'user' => \user\ConnectionLib::getOnline()['id'] ?? NULL,
			'structure' => Structure::hasConnected() ? Structure::getConnected()['id'] : NULL,
			'buffer' => ob_get_level(),
		];
	}

	/** L'envoi part à son adresse, avec ses champs, au nom de la personne en ligne, qui le reste ensuite. */
	public function testReplayPostPlaysTheOnlinePerson(): void {

		$received = NULL;

		$this->addPage(function($data) use(&$received) {
			$received = [\Route::getRequestMethod(), POST('field'), $data->eUserOnline['id'], \user\ConnectionLib::getOnline()['id']];
			throw new \ReloadAction();
		});

		\user\ConnectionLib::setOnline($this->eUser);

		$thrown = $this->replayPost(self::PAGE.':'.self::NAME, ['field' => 'valeur']);

		$this->assertEquals(\ReloadAction::class, get_class($thrown), 'ce que la page lève se rend : '.$this->describeThrown($thrown));
		$this->assertEquals(['POST', 'valeur', $this->eUser['id'], $this->eUser['id']], $received, 'la page lit l\'envoi et la personne');
		$this->assertEquals($this->eUser['id'], \user\ConnectionLib::getOnline()['id'], 'la personne reste en ligne');

	}

}
?>
