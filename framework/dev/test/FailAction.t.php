<?php
namespace dev;

/**
 * Une `FailAction` porte dans son message le nom de chaque refus. Le rapport de test, la file et les journaux d'erreur
 * ne lisent pas son `FailWatch` : sans ce message, ils annoncent un échec sans sa cause.
 *
 * Lancement : dev/test package=dev file=FailAction
 */
class FailActionTest extends \Test {

	public function testARefusalGivenByNameIsNamed(): void {

		$fw = new \FailWatch();

		$action = new \FailAction('dev\Probe::first.check');

		$this->assertEquals('dev\Probe::first.check', $action->getMessage());
		$this->assertEquals([], $fw->getNames(), 'nommer le refus ne le lève pas une seconde fois');

		$this->assertEquals(['dev\Probe::first.check'], $action->getFailWatch()->getNames());
		$this->assertEquals(['dev\Probe::first.check'], $fw->getNames(), 'rendre le refus le lève');

	}

	public function testEveryRefusalOfTheWatchIsNamed(): void {

		$fw = new \FailWatch();

		\Fail::log('dev\Probe::before.check');

		$this->assertEquals('dev\Probe::first.check, user\Probe::second.check', $this->getTwoRefusals()->getMessage());
		$this->assertEquals(3, count($fw->getNames()), 'le refus d\'avant est bien dans la liste commune');

	}

	public function testARefusalRaisedOutsideAnyPackageIsNamed(): void {

		$fw = new \FailWatch();

		// Une page n'a pas d'espace de noms : son refus n'a de package que celui qu'il écrit
		\Closure::bind(fn() => \Fail::log('Probe::first.check'), new \stdClass())();

		$this->assertEquals('Probe::first.check', $this->getRefusal($fw)->getMessage());

	}

	public function testTheRunnerReportsWhatStoppedTheTest(): void {

		$this->assertReported('dev\Probe::first.check', fn() => throw new \FailAction('dev\Probe::first.check'));
		$this->assertReported('Échec voulu', fn() => throw new \Exception('Échec voulu'));

	}

	public function testTheRunnerNamesAnActionWithoutMessage(): void {

		$this->assertReported('RedirectAction', fn() => throw new \RedirectAction('/'));

	}

	/** Deux refus relevés par un FailWatch ouvert après celui de l'appelant */
	private function getTwoRefusals(): \FailAction {

		$fw = new \FailWatch();

		\Fail::log('dev\Probe::first.check');
		\Fail::log('user\Probe::second.check');

		return $this->getRefusal($fw);

	}

	private function getRefusal(\FailWatch $fw): \FailAction {

		try {
			$fw->validate();
		} catch(\FailAction $action) {
			return $action;
		}

		throw new \Exception('The watch holds no refusal');

	}

	private function assertReported(string $expected, \Closure $play): void {

		$probe = new FailActionProbe($play);

		ob_start();

		try {
			new \ReflectionMethod(TestLib::class, 'play')->invoke(NULL, $probe, 'testProbe');
		} finally {
			ob_end_clean();
		}

		$messages = array_column($probe->getFailures(), 'message');

		$this->assertEquals(1, count($messages));
		$this->assertEquals('Exception non attrapée : '.$expected.' ', strstr($messages[0], '(', TRUE));

	}

}

class FailActionProbe extends \Test {

	public function __construct(
		private readonly \Closure $play
	) {
	}

	public function testProbe(): void {
		($this->play)();
	}

}
?>
