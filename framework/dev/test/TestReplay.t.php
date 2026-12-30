<?php
namespace dev;

/**
 * Deux passes jouées en même temps sur la base partagée peuvent se défaire l'une l'autre par un interblocage. Le
 * lanceur rejoue alors la méthode, trois fois au plus, et le dit à chaque fois. Tout autre échec, et toute méthode
 * dont les écritures ne s'annulent pas, restent un échec du premier coup.
 *
 * L'interblocage est ici une exception levée par la méthode : `TransactionAbortedTest` en joue un vrai.
 *
 * Lancement : dev/test package=dev file=TestReplay
 */
class TestReplayTest extends \Test {

	private array $counters = [];

	private string $log = '';

	public function setUp(): void {

		$this->counters = TestLib::getCounters();
		$this->log = tempnam(sys_get_temp_dir(), 'lime-test-replay-');

		TestLib::$deadlockLog = $this->log;

	}

	/** Les avertissements des sondes ne sont pas ceux de la passe. */
	public function tearDown(): void {

		TestLib::$deadlockLog = NULL;
		TestLib::setCounters($this->counters);

		unlink($this->log);

	}

	public function testADeadlockIsReplayedAndTold(): void {

		$probe = new TestReplayProbe([new \DeadLockException('Interblocage voulu'), NULL]);

		$output = $this->play($probe);

		$this->assertEquals(2, $probe->tries, 'la méthode se joue deux fois');
		$this->assertEquals(0, $probe->getKo(), 'le premier essai ne compte pas comme un échec');
		$this->assertEquals(1, $probe->getOk(), 'les assertions du premier essai ne se comptent pas');
		$this->assertEquals([], $probe->getFailures());
		$this->assertTrue(str_contains($output, 'testProbe() replayed after a deadlock'), 'le rejeu s\'annonce : '.$output);
		$this->assertEquals($this->counters['warnings'] + 1, TestLib::getCounters()['warnings'], 'le rejeu se compte');

	}

	public function testEachOfTheThreeReplaysIsTold(): void {

		$probe = new TestReplayProbe([...$this->deadlocks(3), NULL]);

		$start = hrtime(TRUE);

		$this->play($probe);

		$this->assertTrue(hrtime(TRUE) - $start >= 4 * 10 ** 9, 'les rejeux laissent finir le test d\'en face');
		$this->assertEquals(4, $probe->tries);
		$this->assertEquals([0, 1], [$probe->getKo(), $probe->getOk()], 'seul le dernier essai compte');
		$this->assertEquals($this->counters['warnings'] + 3, TestLib::getCounters()['warnings'], 'un avertissement par rejeu');

	}

	/** Quatre essais d'une méthode de trois minutes seraient arrêtés de l'extérieur, sans tearDown(). */
	public function testALongMethodIsReplayedOnce(): void {

		foreach([TestLib::DEADLOCK_REPLAY_MAX - 60 => [3, 0], TestLib::DEADLOCK_REPLAY_MAX + 1 => [2, 1]] as $elapsed => $expected) {

			$probe = new TestReplayProbe([...$this->deadlocks(2), NULL]);

			$this->play($probe, microtime(TRUE) - $elapsed);

			$this->assertEquals($expected, [$probe->tries, $probe->getKo()], $elapsed.' secondes déjà prises');

		}

	}

	/** Le temps pris se compte depuis le premier essai : l'attente du deuxième rejeu fait ici passer la borne. */
	public function testTheReplaysShareTheTime(): void {

		$probe = new TestReplayProbe([...$this->deadlocks(3), NULL]);

		$this->play($probe, microtime(TRUE) - TestLib::DEADLOCK_REPLAY_MAX + 0.9);

		$this->assertEquals(1, $probe->getKo(), $probe->tries.' essais');

	}

	/** Le journal nomme la ligne du produit, et rien de la requête, qui porte les valeurs écrites. */
	public function testEachDeadlockIsLoggedWithItsPlace(): void {

		$deadlock = new \DeadLockException('Deadlock, voulu : UPDATE user SET email = "secret"');

		new \ReflectionProperty(\Exception::class, 'trace')->setValue($deadlock, [
			['file' => LIME_DIRECTORY.'/framework/core/Module.php', 'line' => 1],
			['function' => 'fonction interne, sans fichier'],
			['file' => LIME_DIRECTORY.'/base/structure/module/Structure.m.php', 'line' => 2],
			['file' => LIME_DIRECTORY.'/base/structure/lib/Structure.l.php', 'line' => 3],
			['file' => LIME_DIRECTORY.'/base/structure/page/structure.p.php', 'line' => 4],
		]);

		// La ligne se lit dans l'interblocage, même sous une autre exception
		$this->play(new TestReplayProbe([$deadlock, new \Exception('Enveloppe', previous: $deadlock), NULL]));

		$lines = file($this->log, FILE_IGNORE_NEW_LINES);
		$method = TestReplayProbe::class.'::testProbe()';

		$this->assertEquals([
			getmypid().' '.LIME_DIRECTORY.' '.$method.' try 1 at base/structure/lib/Structure.l.php:3',
			getmypid().' '.LIME_DIRECTORY.' '.$method.' try 2 at base/structure/lib/Structure.l.php:3',
		], array_map(fn(string $line): string => substr($line, 20), $lines));

		$this->assertTrue(abs(strtotime(substr($lines[0], 0, 19)) - \Clock::machine()) < 60, $lines[0]);

	}

	public function testAnotherFailureIsNotLogged(): void {

		$this->play(new TestReplayProbe([new \Exception('Échec voulu')]));

		$this->assertEquals('', file_get_contents($this->log));

	}

	public function testAFourthDeadlockFails(): void {

		$probe = new TestReplayProbe([...$this->deadlocks(4), NULL]);

		$this->play($probe);

		$this->assertEquals(4, $probe->tries);
		$this->assertEquals(1, $probe->getKo());

	}

	/** Le rejeu passe là où l'interblocage arrêtait la méthode, et y trouve un vrai défaut. */
	public function testAFailureOfTheReplayStands(): void {

		$probe = new TestReplayProbe([...$this->deadlocks(1), new \Exception('Échec voulu'), NULL]);

		$this->play($probe);

		$this->assertEquals(2, $probe->tries, 'un autre rejeu effacerait l\'échec');
		$this->assertEquals(1, $probe->getKo());

	}

	public function testAnotherExceptionIsNotReplayed(): void {

		$probe = new TestReplayProbe([new \Exception('Lock wait timeout exceeded'), NULL]);

		$this->play($probe);

		$this->assertEquals(1, $probe->tries);
		$this->assertEquals(1, $probe->getKo());

	}

	public function testAFailureBeforeTheDeadlockStands(): void {

		$probe = new TestReplayProbe([new \DeadLockException('Interblocage voulu'), NULL], before: fn($probe) => $probe->fail());

		$this->play($probe);

		$this->assertEquals(1, $probe->tries, 'le rejeu effacerait l\'échec');
		$this->assertEquals(2, $probe->getKo());

	}

	public function testAMethodThatEndedItsTransactionIsNotReplayed(): void {

		$probe = new TestReplayProbe([new \DeadLockException('Interblocage voulu'), NULL], before: fn() => \queue\Task::model()->closeTestTransaction());

		$output = $this->play($probe);

		$this->assertEquals(1, $probe->tries, 'ce qui suit la fermeture reste écrit');
		$this->assertEquals(1, $probe->getKo());
		$this->assertTrue(str_contains($output, 'the transaction opened by setUp() is closed'), 'la fermeture se dit encore après l\'interblocage : '.$output);

	}

	/** Ce que le geste a validé reste en base, et un rejeu le validerait encore. */
	public function testAMethodThatLeftItsTransactionIsNotReplayed(): void {

		$gestures = 0;

		$probe = new TestReplayProbe([...$this->deadlocks(1), NULL], before: function(TestReplayProbe $probe) use(&$gestures) {
			$probe->leave(function() use(&$gestures) {
				$gestures++;
			});
		});

		$this->play($probe);

		$this->assertEquals([1, 1, 1], [$probe->tries, $gestures, $probe->getKo()]);

	}

	/** Un commit implicite a écrit ce que la méthode avait fait avant lui : l'interblocage qui le suit ne doit pas le taire. */
	public function testAnImplicitCommitIsStillNamedAfterADeadlock(): void {

		// La validation de la connexion seule laisse la pile en place, comme une instruction DDL
		$probe = new TestReplayProbe([new \DeadLockException('Interblocage voulu'), NULL], before: fn() => \queue\Task::model()->pdo()->commit());

		$output = $this->play($probe);

		$this->assertEquals(1, $probe->tries);
		$this->assertTrue(str_contains($output, 'an implicit commit has written what came before it'), $output);

	}

	/** L'annulation du code éprouvé laisse la transaction du test ouverte : rien du premier essai ne reste écrit. */
	public function testAMethodWhoseCodeRolledBackIsReplayed(): void {

		$probe = new TestReplayProbe([new \DeadLockException('Interblocage voulu'), NULL], before: function() {
			\queue\Task::model()->beginTransaction();
			\queue\Task::model()->rollBack();
		});

		$this->play($probe);

		$this->assertEquals(2, $probe->tries);
		$this->assertEquals(0, $probe->getKo());

	}

	/** Le code éprouvé a rattrapé l'interblocage : l'erreur suivante le porte comme cause. */
	public function testADeadlockSwallowedByTheCodeIsReplayed(): void {

		$probe = new TestReplayProbe([new \TransactionAbortedException('Transaction perdue, voulu', previous: new \DeadLockException('Interblocage voulu')), NULL]);

		$this->play($probe);

		$this->assertEquals(2, $probe->tries);
		$this->assertEquals(0, $probe->getKo());

	}

	public function testALostConnectionIsNotReplayed(): void {

		$probe = new TestReplayProbe([new \TransactionAbortedException('Transaction perdue, voulu', previous: new \LostServerException('Connexion perdue, voulu')), NULL]);

		$this->play($probe);

		$this->assertEquals(1, $probe->tries);
		$this->assertEquals(1, $probe->getKo());

	}

	/** Ce que la fin de méthode lève s'ajoute à l'échec de la méthode, et un rejeu l'effacerait. */
	public function testAFailedTearDownKeepsTheFirstFailure(): void {

		$probe = new TestReplayTearDownProbe([new \DeadLockException('Interblocage voulu'), NULL]);

		$this->play($probe);

		$this->assertEquals(1, $probe->tries);
		$this->assertEquals(2, $probe->getKo(), 'l\'échec de la méthode, puis celui de sa fin');
		$this->assertEquals('', $probe->getTestMethod(), 'la suite de la classe se joue');

	}

	/** Un tearDown() constate un échec sans rien lever : une connexion à remettre à la main, par exemple. */
	public function testAFailureFoundByTearDownStands(): void {

		$probe = new TestReplayCheckedEndProbe([...$this->deadlocks(1), NULL]);

		$this->play($probe);

		$this->assertEquals(1, $probe->tries, 'le rejeu effacerait l\'échec');
		$this->assertEquals(2, $probe->getKo(), 'l\'échec de la méthode, puis celui de sa fin');

	}

	/** Un tearDown() que l'interblocage arrête à chaque fois ne se rejoue pas sans fin. */
	public function testATearDownIsReplayedOnce(): void {

		$probe = new TestReplayDeadlockedEndProbe([NULL], deadlocks: 5);

		$this->play($probe);

		$this->assertEquals([1, 2, 2], [$probe->tries, $probe->ends, $probe->getKo()], 'la méthode une fois, tearDown() deux, et un échec par tearDown()');
		$this->assertClosed();

	}

	/**
	 * L'interblocage tombe dans le setUp() de la classe mère : tearDown() lit une propriété que celui de la classe n'a pas
	 * eu le temps de poser, et lève avant de rendre la main à la classe mère.
	 */
	public function testADeadlockOfTheDecorIsReplayed(): void {

		$probe = new TestReplaySetUpProbe(['decor' => $this->deadlockOnce(...)]);

		$output = $this->play($probe);

		$this->assertPlayed($probe, setUps: 2, tries: 1, ko: 0);
		$this->assertEquals(1, $probe->getOk());
		$this->assertTrue(str_contains($output, 'testProbe() replayed after a deadlock'), 'le rejeu s\'annonce : '.$output);

	}

	/** Un objet du décor peut avoir son propre setUp() : la classe arrêtée reste celle du test. */
	public function testADeadlockInAHelperOfTheDecorIsReplayed(): void {

		$probe = new TestReplaySetUpProbe(['decor' => function(TestReplaySetUpProbe $probe) {
			if($probe->setUps === 1) {
				new TestReplayHelper()->setUp();
			}
		}]);

		$this->play($probe);

		$this->assertPlayed($probe, setUps: 2, tries: 1, ko: 0);

	}

	/** Le décor a avalé l'interblocage et répondu par une erreur : la classe arrêtée se lit dans celle-ci. */
	public function testADeadlockSwallowedByTheDecorIsReplayed(): void {

		$probe = new TestReplaySetUpProbe(['decor' => function(TestReplaySetUpProbe $probe) {
			if($probe->setUps === 1) {
				$probe->swallowed = TRUE;
				throw new \Exception('Réponse du produit, voulue');
			}
		}]);

		$this->play($probe);

		$this->assertPlayed($probe, setUps: 2, tries: 1, ko: 0);

	}

	/** Un seul échec se lit, celui qui a arrêté la préparation : ce que tearDown() n'a pas trouvé n'en est que la suite. */
	public function testAFailureOfTheDecorFailsOnce(): void {

		$probe = new TestReplaySetUpProbe(['decor' => fn() => throw new \Exception('Échec voulu')]);

		$this->play($probe);

		$this->assertPlayed($probe, setUps: 1, tries: 0, ko: 1);

		$probe = new TestReplaySetUpProbe(['decor' => fn() => throw new \DeadLockException('Interblocage voulu')]);

		$this->play($probe, microtime(TRUE) - TestLib::DEADLOCK_REPLAY_MAX - 1);

		$this->assertPlayed($probe, setUps: 2, tries: 0, ko: 1);

	}

	/**
	 * Arrêtée au milieu de son propre setUp(), une classe a pu changer ce que son tearDown() n'a pas remis : le rejeu
	 * prendrait pour initial l'état qu'elle a laissé, et les classes suivantes le garderaient.
	 */
	public function testAClassStoppedAmidItsSetUpIsNotReplayed(): void {

		$probe = new TestReplaySetUpProbe(['class' => $this->deadlockOnce(...)]);

		$this->play($probe);

		$this->assertPlayed($probe, setUps: 1, tries: 0, ko: 2);

	}

	/** Le même arrêt dans la classe mère, qui ferme la transaction avant de lever. */
	public function testADecorStoppedAmidItsSetUpIsNotReplayed(): void {

		$probe = new TestReplaySetUpProbe([
			'decor' => $this->deadlockOnce(...),
			'decorClosed' => fn(TestReplaySetUpProbe $probe) => $probe->created,
		]);

		$this->play($probe);

		$this->assertPlayed($probe, setUps: 1, tries: 0, ko: 2);

	}

	/** Seule une propriété non posée s'explique par l'arrêt : une autre erreur, de la classe ou du décor, reste un échec. */
	public function testAnotherErrorAfterADeadlockOfTheDecorStands(): void {

		foreach(['end', 'decorEnd'] as $place) {

			$probe = new TestReplaySetUpProbe([
				'decor' => $this->deadlockOnce(...),
				$place => fn() => throw new \Error('Fin de méthode en échec, voulu'),
			]);

			$this->play($probe);

			$this->assertPlayed($probe, setUps: 1, tries: 0, ko: 2, online: ($place === 'end') ? 'initial' : 'decor');

		}

	}

	/** Une propriété que setUp() ne pose jamais est un défaut du test, que rien n'a arrêté. */
	public function testAPropertyNeverSetIsAFailure(): void {

		$probe = new TestReplaySetUpProbe(['end' => fn(TestReplaySetUpProbe $probe) => $probe->never]);

		$this->play($probe);

		$this->assertPlayed($probe, setUps: 1, tries: 1, ko: 1);

	}

	/**
	 * Restée ouverte, la transaction arrêterait le setUp() de chaque méthode suivante. Les classes mères remettent aussi
	 * ce qu'elles ont changé, une fois et une seule, où que tearDown() ait levé.
	 */
	public function testATearDownThatRaisesLeavesNothingBehind(): void {

		foreach(['end' => 'initial', 'decorEnd' => 'decor', 'decorClosed' => 'initial', 'closed' => 'initial'] as $place => $online) {

			$probe = new TestReplaySetUpProbe([$place => fn() => throw new \Exception('Fin de méthode en échec, voulu')]);

			$this->play($probe);

			$this->assertPlayed($probe, setUps: 1, tries: 1, ko: 1, online: $online);
			$this->assertEquals(1, $probe->decorEnds, $place.' : le décor se défait une fois');

		}

	}

	/** Relancée par la classe mère, une exception porte encore la trace de la classe : la suite ne repart pas d'elle. */
	public function testAnExceptionRaisedTwiceDoesNotLoop(): void {

		$kept = NULL;

		$probe = new TestReplaySetUpProbe([
			'end' => function() use(&$kept) {
				throw $kept = new \Exception('Fin de méthode en échec, voulu');
			},
			'decorEnd' => function(TestReplaySetUpProbe $probe) use(&$kept) {
				// Au troisième passage, la boucle est prouvée : la laisser tourner arrêterait la passe
				throw ($probe->decorEnds < 3) ? $kept : new \Exception('Repartie de la classe');
			},
		]);

		$this->play($probe);

		$this->assertPlayed($probe, setUps: 1, tries: 1, ko: 2, online: 'classe');
		$this->assertEquals(1, $probe->decorEnds);

	}

	/** Un tearDown() repris ne rend pas à la méthode le rejeu que son échec lui a ôté. */
	public function testAResumedTearDownKeepsTheFirstFailure(): void {

		$probe = new TestReplayDeadlockedEndProbe([new \DeadLockException('Interblocage voulu'), NULL], deadlocks: 1);

		$this->play($probe);

		$this->assertEquals([1, 2, 2], [$probe->tries, $probe->ends, $probe->getKo()], 'l\'échec de la méthode, puis celui de sa fin');

	}

	public function testAClassWithoutTransactionIsNotReplayed(): void {

		$probe = new TestReplayBareProbe();

		$this->play($probe);

		$this->assertEquals([1, 1], [$probe->tries, $probe->ends], 'ni la méthode ni tearDown() ne se rejoue');
		$this->assertEquals(2, $probe->getKo(), 'l\'échec de la méthode, puis celui de sa fin');

	}

	public function testALockWaitTimeoutOnAReadIsNotReplayed(): void {

		$exception = new \PDOException('SQLSTATE[HY000] voulu');
		$exception->errorInfo = ['HY000', 1205, 'voulu'];

		$probe = new TestReplayProbe([$exception, NULL]);

		$this->play($probe);

		$this->assertEquals(1, $probe->tries);
		$this->assertEquals(1, $probe->getKo());

	}

	public function testAWrappedDeadlockIsReplayed(): void {

		$probe = new TestReplayProbe([new \Exception('Enveloppe', 0, new \DeadLockException('Interblocage voulu')), NULL]);

		$this->play($probe);

		$this->assertEquals(2, $probe->tries);
		$this->assertEquals(0, $probe->getKo());

	}

	public function testTheDefeatedAttemptLeavesNoWarning(): void {

		$probe = new TestReplayProbe([new \DeadLockException('Interblocage voulu'), NULL], before: function(TestReplayProbe $probe) {
			if($probe->tries === 1) {
				TestLib::addWarning('avertissement de la tentative défaite');
			}
		});

		$this->play($probe);

		$counters = TestLib::getCounters();

		$this->assertEquals($this->counters['warnings'] + 1, $counters['warnings'], 'seul le rejeu se compte');
		$this->assertFalse(isset($counters['warningsWithoutSource']['avertissement de la tentative défaite']), 'l\'avertissement de la tentative ne se résume pas');
		$this->assertEquals($this->counters['warningsInFailedTests'], $counters['warningsInFailedTests'], 'la tentative n\'est pas un test en échec');

	}

	private function assertPlayed(TestReplaySetUpProbe $probe, int $setUps, int $tries, int $ko, string $online = 'initial'): void {

		$this->assertEquals(
			['setUps' => $setUps, 'tries' => $tries, 'ko' => $ko, 'online' => $online],
			['setUps' => $probe->setUps, 'tries' => $probe->tries, 'ko' => $probe->getKo(), 'online' => $probe->online]
		);

		$this->assertClosed();

	}

	/** Aucune transaction de test ne reste ouverte. Une sonde qui en laisse une la rend, et les cas suivants se jouent. */
	private function assertClosed(): void {

		$opened = array_any(\ModuleModel::getTransactionStates(), fn(array $state): bool => $state['test']);

		if($opened) {
			\queue\Task::model()->closeTestTransaction();
		}

		$this->assertFalse($opened, 'la transaction du test est fermée');

	}

	/** Levée sur place : la trace dit alors quelle classe se préparait, comme celle d'un vrai interblocage. */
	private function deadlockOnce(TestReplaySetUpProbe $probe): void {

		if($probe->setUps === 1) {
			throw new \DeadLockException('Interblocage voulu');
		}

	}

	private function deadlocks(int $count): array {
		return array_fill(0, $count, new \DeadLockException('Interblocage voulu'));
	}

	private function play(\Test $probe, ?float $start = NULL): string {

		ob_start();

		try {
			new \ReflectionMethod(TestLib::class, 'play')->invoke(NULL, $probe, 'testProbe', 0, $start);
		} finally {
			$output = ob_get_clean();
		}

		return $output;

	}

}

/** Lève à chaque essai ce que `$outcomes` lui donne, NULL la laissant finir. */
class TestReplayProbe extends TransactionTest {

	public int $tries = 0;

	public function __construct(
		private readonly array $outcomes,
		private readonly ?\Closure $before = NULL,
	) {
	}

	protected function getTransactionModel(): \ModuleModel {
		return \queue\Task::model();
	}

	public function testProbe(): void {

		$outcome = $this->outcomes[$this->tries++];

		$this->assertPass();

		if($this->before !== NULL) {
			($this->before)($this);
		}

		if($outcome !== NULL) {
			throw $outcome;
		}

	}

	public function fail(): void {
		$this->assertFail('échec voulu');
	}

	public function leave(\Closure $gesture): void {
		$this->outsideTestTransaction($gesture);
	}

}

class TestReplayCheckedEndProbe extends TestReplayProbe {

	public function tearDown(): void {

		parent::tearDown();

		$this->fail();

	}

}

class TestReplayTearDownProbe extends TestReplayProbe {

	public function tearDown(): void {

		parent::tearDown();

		throw new \Exception('Fin de méthode en échec, voulu');

	}

}

/** Un interblocage arrête ses `$deadlocks` premiers tearDown(). */
class TestReplayDeadlockedEndProbe extends TestReplayProbe {

	public int $ends = 0;

	public function __construct(
		array $outcomes,
		private readonly int $deadlocks,
	) {
		parent::__construct($outcomes);
	}

	public function tearDown(): void {

		if(++$this->ends <= $this->deadlocks) {
			throw new \DeadLockException('Interblocage voulu');
		}

		parent::tearDown();

	}

}

/** Un décor de classe mère, comme les classes de test en partagent : il connecte quelqu'un, puis écrit. */
abstract class TestReplayDecorProbe extends TransactionTest {

	public string $online = 'initial';
	public string $created;

	public int $setUps = 0;
	public int $decorEnds = 0;

	/** Un interblocage que le décor a avalé, et que la transaction porte jusqu'à son annulation. */
	public bool $swallowed = FALSE;

	private string $onlineInitial;

	/**
	 * @param array<string, \Closure> $gestures Ce qui se joue à un endroit de la préparation ou de la fin
	 */
	public function __construct(
		private readonly array $gestures,
	) {
	}

	public function setUp(): void {

		parent::setUp();

		$this->setUps++;

		$this->onlineInitial = $this->online;
		$this->online = 'decor';

		$this->playAt('decor');

		$this->created = 'decor';

	}

	public function tearDown(): void {

		$this->decorEnds++;

		$this->playAt('decorEnd');

		$this->online = $this->onlineInitial;

		parent::tearDown();

		$this->playAt('decorClosed');

	}

	#[\Override]
	public function checkTestTransaction(): void {

		if($this->swallowed) {
			throw new \DeadLockException('Interblocage avalé, voulu');
		}

		parent::checkTestTransaction();

	}

	#[\Override]
	public function recoverFromDeadlock(): bool {

		$this->swallowed = FALSE;

		return parent::recoverFromDeadlock();

	}

	protected function getTransactionModel(): \ModuleModel {
		return \queue\Task::model();
	}

	protected function playAt(string $place): void {

		if(array_key_exists($place, $this->gestures)) {
			$this->gestures[$place]($this);
		}

	}

}

/** Sa propre préparation vient après celle du décor, et son tearDown() la lit avant de rendre la main. */
class TestReplaySetUpProbe extends TestReplayDecorProbe {

	public string $never;

	public int $tries = 0;

	private string $first;
	private string $last;

	public function setUp(): void {

		parent::setUp();

		$this->first = $this->online;
		$this->online = 'classe';

		$this->playAt('class');

		$this->last = $this->online;

	}

	public function tearDown(): void {

		$this->playAt('end');

		$this->online = ($this->last === 'classe') ? $this->first : 'inattendu';

		parent::tearDown();

		$this->playAt('closed');

	}

	public function testProbe(): void {

		$this->tries++;

		$this->assertPass();

	}

}

class TestReplayHelper {

	public function setUp(): void {
		throw new \DeadLockException('Interblocage voulu');
	}

}

class TestReplayBareProbe extends \Test {

	public int $tries = 0;
	public int $ends = 0;

	public function tearDown(): void {

		$this->ends++;

		throw new \DeadLockException('Interblocage voulu');

	}

	public function testProbe(): void {

		$this->tries++;

		throw new \DeadLockException('Interblocage voulu');

	}

}
?>
