<?php
namespace dev;

/**
 * `Test::evalNode()` lit les deux sorties de node ensemble : un script qui écrit beaucoup sur la
 * sortie d'erreur avant de rendre son résultat ne bloque pas la passe. Un script qui ne finit pas, un
 * script sans résultat et node absent échouent chacun par le message qui le nomme.
 *
 * Lancement : dev/test package=dev file=EvalNode
 */
class EvalNodeTest extends \Test {

	public function testLargeErrorOutputDoesNotBlock(): void {

		// 256 Ko sur la sortie d'erreur, quatre fois le tampon d'un tube : lue après la sortie, elle
		// laissait node attendre un lecteur pendant que le test attendait la fin de la sortie
		$result = $this->evalNode('process.stderr.write("x".repeat(262144)); process.stdout.write(JSON.stringify({done: true}));');

		$this->assertEquals(['done' => TRUE], $result, 'le résultat arrive malgré la sortie d\'erreur pleine');

	}

	/** La liste entière ne se compare pas : macOS ajoute sa propre variable à l'environnement d'un programme. */
	public function testNodeOnlySeesThePath(): void {

		putenv('ZZ_EVAL_NODE=1');

		try {
			$result = $this->evalNode('process.stdout.write(JSON.stringify(["PATH", "ZZ_EVAL_NODE"].map((name) => name in process.env)));');
		} finally {
			putenv('ZZ_EVAL_NODE');
		}

		$this->assertEquals([TRUE, FALSE], $result, 'node voit le PATH, pas une variable posée dans l\'environnement de la passe');

	}

	/** Un résultat écrit ne vaut pas une fin : ce que le script fait encore pourrait le démentir. */
	public function testAScriptThatDoesNotEndFails(): void {

		$this->expectWarning('Le programme node a été arrêté après 15 s');

		$this->assertEquals(
			['node rend la main en 15 s : {"done":true}une erreur'],
			$this->getFailuresOf('process.stderr.write("une erreur"); process.stdout.write(JSON.stringify({done: true})); setTimeout(() => {}, 40000);'),
			'l\'échec dit le délai et cite les deux sorties'
		);

	}

	public function testAScriptWithoutResultFails(): void {

		$this->assertEquals(
			['node rend son résultat : pas du JSONune erreur'],
			$this->getFailuresOf('process.stderr.write("une erreur"); process.stdout.write("pas du JSON");'),
			'l\'échec cite les deux sorties'
		);

	}

	public function testWithoutNodeTheFailureNamesIt(): void {

		$this->expectWarning('proc_open(): ');

		$path = getenv('PATH');
		putenv('PATH=/zz-eval-node-absent');

		try {
			$messages = $this->getFailuresOf('');
		} finally {
			putenv('PATH='.$path);
		}

		$this->assertEquals(['node ne se lance pas ici, l\'installer sur la machine qui lance les tests'], $messages, 'l\'échec dit quoi installer');

	}

	/** Les messages des échecs d'un script qui ne rend rien, comptés sur un autre test que celui-ci, au délai plus court. */
	private function getFailuresOf(string $script): array {

		$test = new class extends \Test {

			// Assez pour que node démarre sur un poste chargé
			const NODE_TIMEOUT = 15;

			public array $messages = [];

			public function play(string $script): ?array {
				return $this->evalNode($script);
			}

			protected function assertTrue($value, ?string $message = NULL): bool {

				if($value !== TRUE) {
					$this->messages[] = $message;
				}

				return ($value === TRUE);

			}

		};

		$this->assertEquals(NULL, $test->play($script), 'un script qui échoue ne rend rien');

		return $test->messages;

	}

}
?>
