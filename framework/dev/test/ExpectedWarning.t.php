<?php
namespace dev;

/**
 * Une méthode de test déclare par `expectWarning()` l'avertissement qu'elle provoque : le lanceur le tait, continue de
 * compter tous les autres, et fait échouer la méthode quand il ne se lève pas. La déclaration ne vaut que pour cette
 * méthode, et pour un seul de ses essais quand un interblocage la fait rejouer.
 *
 * Chaque sonde est jouée par le lanceur lui-même, sous le gestionnaire de la passe en cours.
 *
 * Lancement : dev/test package=dev file=ExpectedWarning
 */
class ExpectedWarningTest extends \Test {

	const EXPECTED = 'avertissement attendu #';

	private array $counters = [];
	private bool $saveError = FALSE;

	/** Les avertissements des sondes ne vont ni au compte de la passe, ni au journal des erreurs du poste. */
	public function setUp(): void {

		$this->counters = TestLib::getCounters();

		$this->saveError = ErrorPhpLib::$saveError;
		ErrorPhpLib::saveError(FALSE);

	}

	public function tearDown(): void {
		ErrorPhpLib::saveError($this->saveError);
		TestLib::setCounters($this->counters);
	}

	public function testAnExpectedWarningIsSilent(): void {

		$probe = new ExpectedWarningProbe([function(ExpectedWarningProbe $probe): void {
			$probe->expect(self::EXPECTED);
			trigger_error(self::EXPECTED.'1', E_USER_WARNING);
			trigger_error(self::EXPECTED.'2');
		}]);

		$output = $this->play($probe);

		$this->assertEquals(0, $probe->getKo());
		$this->assertEquals([], $this->getRaised(), 'l\'avertissement attendu se tait à chaque fois qu\'il se lève, quel que soit son niveau');
		$this->assertEquals('', $output, 'il ne s\'imprime pas non plus');

	}

	public function testAnotherWarningIsStillCounted(): void {

		$probe = new ExpectedWarningProbe([function(ExpectedWarningProbe $probe): void {
			$probe->expect(self::EXPECTED);
			trigger_error(self::EXPECTED.'1', E_USER_WARNING);
			trigger_error('un autre avertissement', E_USER_WARNING);
		}]);

		$output = $this->play($probe);

		$this->assertEquals(0, $probe->getKo());
		$this->assertEquals(['un autre avertissement'], $this->getRaised());
		$this->assertTrue(str_contains($output, 'un autre avertissement'), 'il s\'imprime : '.$output);

	}

	/** Le texte déclaré cité par un autre message n'en fait pas l'avertissement attendu. */
	public function testTheTextIsReadAtTheStartOfTheMessage(): void {

		$probe = new ExpectedWarningProbe([function(ExpectedWarningProbe $probe): void {
			$probe->expect(self::EXPECTED);
			trigger_error('autre panne après '.self::EXPECTED.'1', E_USER_WARNING);
		}]);

		$this->play($probe);

		$this->assertEquals(['autre panne après '.self::EXPECTED.'1'], $this->getRaised());
		$this->assertEquals(1, $probe->getKo(), 'l\'avertissement attendu ne s\'est pas levé');

	}

	public function testAnExpectedWarningThatIsNotRaisedFails(): void {

		$probe = new ExpectedWarningProbe([function(ExpectedWarningProbe $probe): void {
			$probe->expect(self::EXPECTED);
			$probe->expect('levé');
			trigger_error('levé', E_USER_WARNING);
		}]);

		$this->play($probe);

		$this->assertEquals([['testProbe', 'Avertissement déclaré par expectWarning() et jamais levé : '.self::EXPECTED]], $this->getFailuresOf($probe));

	}

	/** Un avertissement que `@` fait taire n'a prévenu personne. */
	public function testASuppressedWarningIsNotRaised(): void {

		$probe = new ExpectedWarningProbe([function(ExpectedWarningProbe $probe): void {
			$probe->expect(self::EXPECTED);
			@trigger_error(self::EXPECTED.'1', E_USER_WARNING);
		}]);

		$this->play($probe);

		$this->assertEquals(1, $probe->getKo());

	}

	/** Celui que `tearDown()` lève appartient encore à la méthode. */
	public function testAWarningOfTearDownIsExpectedToo(): void {

		$probe = new ExpectedWarningProbe(
			[fn(ExpectedWarningProbe $probe) => $probe->expect(self::EXPECTED)],
			end: fn() => trigger_error(self::EXPECTED.'1', E_USER_WARNING)
		);

		$this->play($probe);

		$this->assertEquals([0, []], [$probe->getKo(), $this->getRaised()]);

	}

	public function testTheNextMethodDoesNotInheritIt(): void {

		$probe = new ExpectedWarningProbe([
			function(ExpectedWarningProbe $probe): void {
				$probe->expect(self::EXPECTED);
				trigger_error(self::EXPECTED.'1', E_USER_WARNING);
			},
			fn() => trigger_error(self::EXPECTED.'2', E_USER_WARNING),
		]);

		$this->play($probe);
		$this->assertEquals([], $this->getRaised(), 'témoin : la première méthode le tait');

		$this->play($probe);
		$this->assertEquals([self::EXPECTED.'2'], $this->getRaised(), 'la seconde ne l\'a pas déclaré');

	}

	/** Ce que l'essai défait a déclaré ou levé ne compte pour rien dans le rejeu. */
	public function testAReplayStartsWithoutDeclaration(): void {

		$raising = function(ExpectedWarningProbe $probe): void {
			$probe->expect(self::EXPECTED);
			trigger_error(self::EXPECTED.'1', E_USER_WARNING);
			throw new \DeadLockException('Interblocage voulu');
		};

		$probe = new ExpectedWarningProbe([$raising, fn(ExpectedWarningProbe $probe) => $probe->expect(self::EXPECTED)]);
		$this->play($probe);

		$this->assertEquals([2, 1], [$probe->tries, $probe->getKo()], 'levé au premier essai seulement, il manque au second');

		$probe = new ExpectedWarningProbe([$raising, fn() => trigger_error(self::EXPECTED.'2', E_USER_WARNING)]);
		$this->play($probe);

		$this->assertEquals([2, 0], [$probe->tries, $probe->getKo()], 'déclaré au premier essai seulement, il ne manque pas au second');
		$this->assertEquals([self::EXPECTED.'2'], $this->getRaised(), 'et s\'y compte');

	}

	/** Une méthode arrêtée en route n'a pas eu l'occasion de lever ce qu'elle déclare : son échec reste seul. */
	public function testAStoppedMethodKeepsItsOnlyFailure(): void {

		$probe = new ExpectedWarningProbe([function(ExpectedWarningProbe $probe): void {
			$probe->expect(self::EXPECTED);
			throw new \Exception('arrêt voulu');
		}]);

		$this->play($probe);

		$failures = $this->getFailuresOf($probe);

		$this->assertEquals(1, count($failures));
		$this->assertTrue(str_starts_with($failures[0][1], 'Exception non attrapée : arrêt voulu'), $failures[0][1]);

	}

	/** Une méthode jouée par une autre n'en prend pas les déclarations, et les lui laisse. */
	public function testAPlayedMethodLeavesTheDeclarationsOfItsCaller(): void {

		$this->expectWarning(self::EXPECTED);

		$this->play(new ExpectedWarningProbe([fn() => trigger_error(self::EXPECTED.'1', E_USER_WARNING)]));

		$this->assertEquals([self::EXPECTED.'1'], $this->getRaised(), 'la méthode jouée ne l\'a pas déclaré');

		trigger_error(self::EXPECTED.'2', E_USER_WARNING);

		$this->assertEquals([self::EXPECTED.'1'], $this->getRaised(), 'celle qui la joue le tait toujours');

	}

	public function testItIsRefusedOutsideATestMethod(): void {

		$method = $this->getTestMethod();
		$this->setTestMethod('');

		try {
			$this->expectWarning(self::EXPECTED);
			$refused = NULL;
		} catch(\Exception $e) {
			$refused = $e->getMessage();
		} finally {
			$this->setTestMethod($method);
		}

		$this->assertEquals('A warning can only be expected inside a test method', $refused);

	}

	/** Tout message commence par un texte vide. */
	public function testAnEmptyTextIsRefused(): void {

		try {
			$this->expectWarning('');
			$refused = NULL;
		} catch(\Exception $e) {
			$refused = $e->getMessage();
		}

		$this->assertEquals('An expected warning needs the start of its text', $refused);

	}

	/** @return string[] Le texte de chaque avertissement que la passe a compté depuis `setUp()`, sans sa source */
	private function getRaised(): array {

		$sources = array_keys(array_diff_key(TestLib::$warningsBySource, $this->counters['warningsBySource']));

		return array_map(fn(string $source): string => substr($source, strpos($source, ' ') + 1), $sources);

	}

	/** @return array<array{0: string, 1: string}> La méthode et le message de chaque échec */
	private function getFailuresOf(\Test $probe): array {
		return array_map(fn(array $failure): array => [$failure['method'], $failure['message']], $probe->getFailures());
	}

	private function play(\Test $probe): string {

		// Les interblocages voulus ici n'entrent pas au journal du poste
		TestLib::$deadlockLog = '/dev/null';

		ob_start();

		try {
			new \ReflectionMethod(TestLib::class, 'play')->invoke(NULL, $probe, 'testProbe');
		} finally {
			TestLib::$deadlockLog = NULL;
			$output = ob_get_clean();
		}

		return $output;

	}

}

/** Joue à chaque essai la closure suivante de `$plays`. */
class ExpectedWarningProbe extends \Test {

	public int $tries = 0;

	public function __construct(
		private readonly array $plays,
		private readonly ?\Closure $end = NULL,
	) {
	}

	/** Elle n'écrit rien : la rejouer ne laisse rien derrière elle. */
	public function canReplay(): bool {
		return TRUE;
	}

	public function testProbe(): void {
		$this->plays[$this->tries++]($this);
	}

	public function tearDown(): void {

		if($this->end !== NULL) {
			($this->end)();
		}

	}

	public function expect(string $message): void {
		$this->expectWarning($message);
	}

}
?>
