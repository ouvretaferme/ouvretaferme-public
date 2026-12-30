<?php
namespace dev;

/**
 * L'option `lock` des écritures de `ModulePage` : la garde d'état se juge sur la ligne relue sous verrou, la
 * transaction se ferme avant la réponse de la page, et un refus relâche le verrou sans rien écrire.
 *
 * Une seconde connexion écrit entre la lecture de l'élément par la page et le jugement de sa garde, par le crochet
 * `applyElement()` qui se joue entre les deux : c'est la fenêtre où deux requêtes simultanées passaient la même
 * garde. La file vit dans la base commune, le test nettoie lui-même ses tâches, comme `ReloadForUpdate`.
 *
 * Une modification rapide ne prend que le nom d'une propriété, à l'ouverture comme à l'enregistrement.
 *
 * Lancement : dev/test package=dev file=ModulePageLock
 */
class ModulePageLockTest extends \Test {

	/** Un entier nu : `reference` ne porte aucune clé étrangère. */
	const REFERENCE = 999999996;

	const ACTION = 'dev.test.modulePageLock';

	/** Le chemin sous lequel le test enregistre ses routes, retiré à la fin de chaque appel. */
	const INCLUDE_PATH = 'dev/test/ModulePageLock';

	public function setUp(): void {
		$this->clean();
	}

	public function finalize(): void {
		$this->clean();
	}

	protected function clean(): void {

		foreach(
			\queue\Task::model()
				->select(['id'])
				->whereAction(self::ACTION)
				->getCollection()
			as $eTask
		) {
			\queue\TaskLib::delete($eTask);
		}

	}

	protected function push(): \queue\Task {

		\queue\TaskLib::upsert(new \queue\Task([
			'reference' => self::REFERENCE,
			'action' => self::ACTION,
			'element' => NULL,
			'payload' => [],
			'status' => \queue\Task::PENDING,
			'tries' => 0,
			'runAt' => \queue\Task::model()->getDefaultValue('runAt')
		]));

		return \queue\Task::model()
			->select(['id', 'tries'])
			->whereAction(self::ACTION)
			->get();

	}

	/** Une seconde connexion, en autocommit : ce qu'elle écrit est validé quand l'appel rend la main. */
	public function writeConcurrently(\queue\Task $eTask, int $tries): void {

		$mTask = \queue\Task::model();

		$database = new \Database('queue');
		$database->exec('UPDATE `'.$mTask->getDatabase().'`.`'.$mTask->getTable().'` SET tries = '.$tries.' WHERE id = '.(int)$eTask['id']);

	}

	/** Le code d'erreur MySQL qu'une connexion neuve rencontre en demandant la même ligne, ou NULL si elle l'obtient. */
	public function readConcurrently(\queue\Task $eTask): ?int {

		$mTask = \queue\Task::model();

		$database = new \Database('queue');
		$database->exec('SET SESSION innodb_lock_wait_timeout = 1');
		$database->beginTransaction();

		try {

			$rs = $database->select('SELECT id FROM `'.$mTask->getDatabase().'`.`'.$mTask->getTable().'` WHERE id = '.(int)$eTask['id'].' FOR UPDATE');
			$rs->closeCursor();

			return NULL;

		} catch(\PDOException $e) {

			return (int)($e->errorInfo[1] ?? 0);

		} finally {

			$database->rollBack();

		}

	}

	/**
	 * Enregistre la route d'écriture que `$register` pose sur une page de la file, puis la joue sur `$eTask` avec
	 * `$post`, comme `Page::doRun()` le ferait. Rend ce que la route a levé, NULL si elle n'a rien levé. Quand `$register`
	 * pose plusieurs routes, `$name` nomme celle qui se joue, la dernière à défaut.
	 */
	protected function runWrite(\queue\Task $eTask, array $post, \Closure $register, ?string $name = NULL): ?\Throwable {

		$includePath = new \ReflectionProperty(\Page::class, 'includePath');
		$pages = new \ReflectionProperty(\Page::class, 'pages');

		$includePathBefore = $includePath->getValue();
		$includePath->setValue(NULL, self::INCLUDE_PATH);

		// La page rejoue ses crochets par `Closure::call()`, qui les lie à elle : le test se passe donc en variable.
		$test = $this;

		$page = new \queue\TaskPage()
			// La fenêtre de la course : une autre requête valide son écriture après que la page a lu l'élément.
			->applyElement(function($data, \queue\Task $e) use($test) {
				$test->writeConcurrently($e, 3);
			});

		$register($page);

		$routes = $pages->getValue()[self::INCLUDE_PATH];
		$route = ($name === NULL) ? end($routes) : array_find($routes, fn(array $route) => $route['name'] === $name);

		$_POST = $post + ['id' => $eTask['id']];
		$_REQUEST = $_POST;

		try {
			$route['create'](new \stdClass());
		} catch(\Throwable $e) {
			return $e;
		} finally {

			$_POST = [];
			$_REQUEST = [];

			$all = $pages->getValue();
			unset($all[self::INCLUDE_PATH]);
			$pages->setValue(NULL, $all);

			$includePath->setValue(NULL, $includePathBefore);

		}

		return NULL;

	}

	protected function readTries(\queue\Task $eTask): int {

		return \queue\Task::model()
			->select(['tries'])
			->whereId($eTask)
			->get()['tries'];

	}

	/** Une garde qui n'admet l'écriture que sur une tâche jamais essayée. */
	protected function neverTried(): \Closure {
		return fn(\queue\Task $e) => $e['tries'] === 0;
	}

	/** Sans `lock`, la garde se juge sur la lecture d'avant la course : l'écriture passe sur un état qui n'est plus. */
	public function testWithoutLockJudgesStaleState(): void {

		$eTask = $this->push();

		$thrown = $this->runWrite($eTask, ['tries' => 5], fn(\queue\TaskPage $page) => $page->doUpdateProperties(
			'doTest', ['tries'], fn($data) => NULL,
			validate: [$this->neverTried()]
		));

		$this->assertEquals(NULL, $thrown, 'la route passe : '.($thrown ? get_class($thrown) : ''));
		$this->assertEquals(5, $this->readTries($eTask), 'l\'écriture a recouvert celle de l\'autre requête');

	}

	/** Avec `lock`, la garde lit la valeur validée par l'autre requête et refuse, sans rien écrire ni retenir de verrou. */
	public function testLockJudgesLockedState(): void {

		foreach([
			'doUpdate' => fn(\queue\TaskPage $page) => $page->doUpdate(
				fn($data) => NULL, ['tries'], 'doTest',
				validate: [$this->neverTried()], lock: ['tries']
			),
			'doUpdateProperties' => fn(\queue\TaskPage $page) => $page->doUpdateProperties(
				'doTest', ['tries'], fn($data) => NULL,
				validate: [$this->neverTried()], lock: ['tries']
			),
			'doQuick' => fn(\queue\TaskPage $page) => $page->quick(
				['tries'], validate: fn(string $property) => [$this->neverTried()], lock: ['tries']
			),
			'doDelete' => fn(\queue\TaskPage $page) => $page->doDelete(
				fn($data) => NULL, 'doTest',
				validate: [$this->neverTried()], lock: ['tries']
			),
		] as $route => $register) {

			$this->clean();
			$eTask = $this->push();

			$thrown = $this->runWrite($eTask, ['tries' => 5, 'property' => 'tries'], $register);

			$this->assertTrue($thrown instanceof \NotExpectedAction, $route.' : la garde refuse sur la ligne verrouillée, '.($thrown ? get_class($thrown).' '.$thrown->getMessage() : 'rien levé'));
			$this->assertEquals(3, $this->readTries($eTask), $route.' : seule l\'écriture de l\'autre requête reste');
			$this->assertEquals(NULL, $this->readConcurrently($eTask), $route.' : le refus relâche le verrou');

		}

	}

	/**
	 * `$update` remplace l'écriture du Lib : il reçoit l'élément construit et ses propriétés, et l'erreur qu'il pose
	 * arrête la page avant sa réponse.
	 */
	public function testUpdateReplacesTheWrite(): void {

		foreach([
			'doUpdate' => fn(\Closure $update, \Closure $action) => fn(\queue\TaskPage $page) => $page->doUpdate($action, ['tries'], 'doTest', validate: [], update: $update),
			'doQuick' => fn(\Closure $update, \Closure $action) => fn(\queue\TaskPage $page) => $page->quick(['tries'], action: $action, validate: fn(string $property) => [], update: $update),
		] as $route => $register) {

			$this->clean();
			$eTask = $this->push();

			$received = NULL;
			$answered = FALSE;

			$action = function($data) use(&$answered) {
				$answered = TRUE;
			};

			$thrown = $this->runWrite($eTask, ['tries' => 5, 'property' => 'tries'], $register(function(\queue\Task $e, array $properties) use(&$received) {
				$received = [$e['tries'], $properties];
			}, $action));

			$this->assertEquals(NULL, $thrown, $route.' : la route passe, '.($thrown ? get_class($thrown).' '.$thrown->getMessage() : ''));
			$this->assertEquals([5, ['tries']], $received, $route.' : la valeur construite et sa propriété');
			$this->assertEquals(3, $this->readTries($eTask), $route.' : le Lib n\'écrit pas');
			$this->assertTrue($answered, $route.' : la page répond');

			$answered = FALSE;

			$thrown = $this->runWrite($eTask, ['tries' => 5, 'property' => 'tries'], $register(fn(\queue\Task $e, array $properties) => \queue\Task::fail('tries.check'), $action));

			$this->assertTrue($thrown !== NULL, $route.' : l\'erreur posée arrête la page');
			$this->assertFalse($answered, $route.' : sans sa réponse');

		}

	}

	/**
	 * Une modification rapide s'ouvre et s'enregistre par le nom d'une propriété, ou par celui sous lequel la page en range
	 * plusieurs. Le rang d'une propriété dans la liste est refusé comme un nom inconnu.
	 */
	public function testQuickTakesANameAndNotARank(): void {

		$quick = fn(\queue\TaskPage $page) => $page->quick(['tries', 'essais' => ['tries']], validate: fn(string $property) => []);

		foreach(['quick', 'doQuick'] as $route) {

			foreach(['0', '', 'status'] as $property) {

				$this->clean();
				$eTask = $this->push();

				$thrown = $this->runWrite($eTask, ['tries' => 5, 'property' => $property], $quick, '/@module/queue/Task/'.$route);

				$this->assertTrue($thrown instanceof \NotAllowedAction, $route.' : la propriété « '.$property.' » est refusée, '.($thrown ? get_class($thrown).' '.$thrown->getMessage() : 'rien levé'));
				$this->assertEquals(0, $this->readTries($eTask), $route.' : la propriété « '.$property.' » n\'écrit rien, ni pour elle ni par la course jouée après le contrôle');

			}

		}

		foreach(['tries', 'essais'] as $property) {

			$this->clean();
			$eTask = $this->push();

			$thrown = $this->runWrite($eTask, ['property' => $property], $quick, '/@module/queue/Task/quick');

			$this->assertTrue($thrown instanceof \ViewAction, 'le nom « '.$property.' » ouvre son champ, '.($thrown ? get_class($thrown).' '.$thrown->getMessage() : 'rien levé'));

			$thrown = $this->runWrite($eTask, ['tries' => 5, 'property' => $property], $quick, '/@module/queue/Task/doQuick');

			$this->assertTrue($thrown instanceof \ReloadLayerAction, 'le nom « '.$property.' » s\'enregistre et recharge le panneau, '.($thrown ? get_class($thrown).' '.$thrown->getMessage() : 'rien levé'));
			$this->assertEquals(5, $this->readTries($eTask), 'le nom « '.$property.' » écrit la valeur envoyée');

		}

	}

	/** Une écriture admise se fait sous le verrou, puis la réponse de la page se joue transaction close. */
	public function testLockCommitsBeforeAction(): void {

		$eTask = $this->push();

		$test = $this;
		$stackInAction = NULL;
		$lockedInAction = NULL;

		// Hors de la fonction fléchée, qui copierait les variables au lieu de les tenir par référence.
		$action = function($data) use($test, &$stackInAction, &$lockedInAction) {
			$stackInAction = array_sum(array_column(\ModuleModel::getTransactionStates(), 'stack'));
			$lockedInAction = $test->readConcurrently($data->e);
		};

		$thrown = $this->runWrite($eTask, ['tries' => 5], fn(\queue\TaskPage $page) => $page->doUpdateProperties(
			'doTest', ['tries'], $action,
			validate: [fn(\queue\Task $e) => $e['tries'] === 3],
			lock: ['tries']
		));

		$this->assertEquals(NULL, $thrown, 'la route passe : '.($thrown ? get_class($thrown).' '.$thrown->getMessage() : ''));
		$this->assertEquals(5, $this->readTries($eTask), 'l\'écriture admise sur la ligne relue');
		$this->assertEquals(0, $stackInAction, 'aucune transaction ouverte pendant la réponse de la page');
		$this->assertEquals(NULL, $lockedInAction, 'le verrou est relâché avant la réponse de la page');

	}

	/** La ligne supprimée entre la lecture et le verrou : la page le dit comme une ligne absente. */
	public function testLockOnVanishedRow(): void {

		$eTask = $this->push();

		$thrown = $this->runWrite($eTask, ['tries' => 5], fn(\queue\TaskPage $page) => $page
			->applyElement(fn($data, \queue\Task $e) => \queue\TaskLib::delete(new \queue\Task(['id' => $e['id']])))
			->doUpdateProperties('doTest', ['tries'], fn($data) => NULL, validate: [], lock: ['tries'])
		);

		$this->assertTrue($thrown instanceof \NotExistsAction, 'ligne absente : '.($thrown ? get_class($thrown) : 'rien levé'));

	}

}
?>
