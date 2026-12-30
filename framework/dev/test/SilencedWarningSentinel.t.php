<?php
namespace dev;

/**
 * Un test ne tait pas un avertissement par un gestionnaire d'erreurs à lui.
 *
 * `TestLib::run()` pose le gestionnaire qui compte les avertissements de la passe. Un test qui en pose un second le met
 * de côté : ce que le sien ne retient pas va au gestionnaire standard de PHP, jamais au précédent, et la passe annonce
 * « 0 warnings » sur un produit qui en lève. L'avertissement qu'un cas provoque se déclare donc par
 * `\Test::expectWarning()`, qui ne tait que lui et fait échouer le cas quand il ne se lève plus.
 *
 * La règle se lit sur la closure écrite dans l'appel. Elle est refusée quand elle ne fait rien de ce qu'elle reçoit.
 * Restent légitimes celles qui le lèvent en exception, celles qui le gardent pour que le test le juge, et celles qui
 * appellent autre chose, dont le gestionnaire précédent.
 *
 * Angles morts : un gestionnaire passé par une variable ou par une méthode, une closure qui appelle une méthode qui ne fait
 * que lire, `set_error_handler(NULL)`, `error_reporting()`, `@`, et un recueil que le test ne juge pas.
 *
 * Lancement : dev/test package=dev file=SilencedWarningSentinel
 */
class SilencedWarningSentinelTest extends SentinelTest {

	const RULE = 'silencedWarning';

	const DECLARED = [
		'connector/stripe/test/PassCard.t.php:resumeQuietly' => 'il ne tait que les avertissements du débit que la reprise ne tranche pas, à déclarer par expectWarning() dans chacun des cas qui les provoquent',
		'internal/mycelium/test/Order.t.php:testAKilledLaunchIsRefusedOnlyAtTheHeadOfItsOrder' => 'l\'écriture dans un dossier fermé lève plusieurs avertissements de PHP, que la scène provoque et que rien ne relève encore',
	];

	/** Ce qui garde l'avertissement : une affectation, sous toutes ses formes. */
	const ASSIGNMENTS = ['=', T_CONCAT_EQUAL, T_PLUS_EQUAL, T_OR_EQUAL, T_COALESCE_EQUAL, T_INC];

	public function init(): void {

		foreach($this->getPhpTokens(['set_error_handler'], '.t.php') as $file => $tokens) {

			$found = [];

			foreach($this->scan($tokens) as [$method, $line]) {

				$found[$method] = ($found[$method] ?? 0) + 1;

				// Une seconde closure dans une méthode déclarée ne passe pas sous la déclaration de la première
				$this->addFoundKey(self::RULE, $file, $method.($found[$method] === 1 ? '' : '#'.$found[$method]), $line);

			}

		}

	}

	/**
	 * Les closures passées à `set_error_handler()` qui ne font rien de l'avertissement.
	 *
	 * @return array<array{0: string, 1: int}> La méthode qui pose chacune, et sa ligne
	 */
	private function scan(array $tokens): array {

		$found = [];

		foreach($tokens as $position => [$type, $text, $line]) {

			if(
				in_array($type, [T_STRING, T_NAME_FULLY_QUALIFIED], TRUE) === FALSE or
				strtolower(ltrim($text, '\\')) !== 'set_error_handler' or
				$tokens[$position + 1][0] !== '(' or
				in_array($tokens[$position - 1][0], [T_FUNCTION, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], TRUE)
			) {
				continue;
			}

			$body = self::getClosureBody($tokens, $position + 1);

			if($body !== NULL and self::isIdle($body)) {
				$found[] = [$this->getMethod($tokens, $position), $line];
			}

		}

		return $found;

	}

	/**
	 * Le corps de la closure donnée en premier argument à l'appel ouvert en `$opening`, ou NULL quand cet argument n'en est
	 * pas une.
	 */
	private static function getClosureBody(array $tokens, int $opening): ?array {

		$start = $opening + 1;

		if($tokens[$start][0] === T_STATIC) {
			$start++;
		}

		if($tokens[$start][0] !== T_FN and $tokens[$start][0] !== T_FUNCTION) {
			return NULL;
		}

		$closing = SentinelLib::getClosing($tokens, $opening);

		if($tokens[$start][0] === T_FUNCTION) {

			$brace = $start;

			while($tokens[$brace][0] !== '{') {
				$brace++;
			}

			return array_slice($tokens, $brace + 1, SentinelLib::getClosing($tokens, $brace) - $brace - 1);

		}

		$arrow = $start;

		while($tokens[$arrow][0] !== T_DOUBLE_ARROW) {
			$arrow = ($tokens[$arrow][0] === '(') ? SentinelLib::getClosing($tokens, $arrow) + 1 : $arrow + 1;
		}

		// Les niveaux d'erreur suivent la closure, après une virgule hors de toute parenthèse
		for($end = $arrow + 1; $end < $closing and $tokens[$end][0] !== ','; $end++) {
			if($tokens[$end][0] === '(' or $tokens[$end][0] === '[' or $tokens[$end][0] === '{') {
				$end = SentinelLib::getClosing($tokens, $end);
			}
		}

		return array_slice($tokens, $arrow + 1, $end - $arrow - 1);

	}

	/** Ni levée, ni affectation, ni appel d'une méthode ou d'une closure : rien ne reste de l'avertissement. */
	private static function isIdle(array $body): bool {

		foreach($body as $position => [$type]) {

			if($type === T_THROW or in_array($type, self::ASSIGNMENTS, TRUE)) {
				return FALSE;
			}

			if(($body[$position + 1][0] ?? NULL) !== '(') {
				continue;
			}

			// Une fonction de PHP lit l'avertissement, une méthode ou une closure peut le garder
			if(
				$type === T_VARIABLE or
				in_array($body[$position - 1][0] ?? NULL, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], TRUE)
			) {
				return FALSE;
			}

		}

		return TRUE;

	}

	private function getMethod(array $tokens, int $position): string {

		foreach(self::getFunctions($tokens) as [$start, $end]) {
			if($position > $start and $position < $end) {
				return self::getFunctionName($tokens, $start);
			}
		}

		return 'page';

	}

	public function testNoTestSilencesAWarning(): void {
		$this->assertDeclared(self::RULE, self::DECLARED, 'avertissement tu sans que la passe le compte, à déclarer par $this->expectWarning() dans la méthode qui le provoque');
	}

	/** Les formes que le dépôt a portées, et leurs voisines. */
	public function testScanFindsTheIdleClosures(): void {

		$tokens = SentinelLib::getTokens(<<<'PHP'
			<?php
			class Fixture {
				public function always() {
					set_error_handler(fn(): bool => TRUE);
				}
				public function filtered() {
					set_error_handler(fn(int $code, string $message): bool => str_contains($message, 'attendu'));
				}
				public function leveled() {
					$previous = set_error_handler(static fn(int $level, string $message = ('a')): bool => str_starts_with($message, 'attendu'), E_USER_NOTICE);
				}
				public function block() {
					\set_error_handler(function(int $code, string $message): bool {
						if($message === 'attendu' or $code <= 2) {
							return TRUE;
						}
						return FALSE;
					});
				}
				public function compared() {
					set_error_handler(fn(int $code, string $message): bool => $message === $this->expected or $message === self::EXPECTED);
				}
				public function twice() {
					set_error_handler(fn() => TRUE);
					set_error_handler(fn() => NULL, E_WARNING);
				}
			}
			PHP);

		$this->assertEquals([['always', 4], ['filtered', 7], ['leveled', 10], ['block', 13], ['compared', 21], ['twice', 24], ['twice', 25]], $this->scan($tokens));

	}

	public function testScanLeavesTheOthers(): void {

		$tokens = SentinelLib::getTokens(<<<'PHP'
			<?php
			class Fixture {
				public function thrown() {
					set_error_handler(fn(int $level, string $message) => throw new \ErrorException($message));
				}
				public function kept() {
					set_error_handler(function(int $code, string $message) use(&$warnings): bool {
						$warnings[] = $message;
						return TRUE;
					});
				}
				public function counted() {
					set_error_handler(function() use(&$count): bool {
						$count++;
						return TRUE;
					});
				}
				public function given() {
					set_error_handler(fn(int $code, string $message) => $this->record($message));
				}
				public function chained() {
					$previous = set_error_handler(function(int $code, string $message, ...$context) use(&$previous) {
						if(str_contains($message, 'attendu')) {
							return TRUE;
						}
						return ($previous === NULL) ? FALSE : $previous($code, $message, ...$context);
					});
				}
				public function named() {
					set_error_handler($handler);
					set_error_handler($this->handleError(...));
					set_error_handler(NULL);
					restore_error_handler();
					$this->set_error_handler(fn() => TRUE);
				}
			}
			PHP);

		$this->assertEquals([], $this->scan($tokens));

	}

}
?>
