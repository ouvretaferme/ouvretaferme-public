<?php
namespace dev;

/**
 * Les jetons que `SentinelLib::getTokens()` rend aux sentinelles, et leur ligne : `token_get_all()` n'en donne pas à un
 * jeton d'un caractère, et une ligne fausse enverrait lire le mauvais endroit.
 *
 * Lancement : dev/test package=dev file=TokenLine
 */
class TokenLineTest extends \Test {

	public function testOneCharacterTokenAfterSeveralLines(): void {

		$this->assertEquals([4], $this->getLines("<?php\n\$a = 'un\ndeux\ntrois';", ';'), 'après une chaîne sur plusieurs lignes');
		$this->assertEquals([4], $this->getLines("<?php\n\$a = <<<X\nun\nX;", ';'), 'après un heredoc');
		$this->assertEquals([4], $this->getLines("<?php\nf(1) /* un\ndeux */\n;", ';'), 'après un commentaire puis un retour');
		$this->assertEquals([2, 4], $this->getLines("<?php\nif(1) {\n\n}", '{', '}'), 'accolades séparées par des lignes vides');

	}

	public function testConsecutiveOneCharacterTokensCountTheLinesOnce(): void {
		$this->assertEquals([3, 3, 3], $this->getLines("<?php\nf(1\n));", ')', ';'));
	}

	public function testSpacesAndCommentsAreLeftOut(): void {

		$this->assertEquals(
			[[T_OPEN_TAG, "<?php\n", 1], [T_VARIABLE, '$a', 4], [';', ';', 4]],
			SentinelLib::getTokens("<?php\n// un\n/** deux */\n\$a ;")
		);

	}

	/** @return int[] */
	private function getLines(string $code, string ...$characters): array {

		$tokens = array_filter(SentinelLib::getTokens($code), fn($token) => in_array($token[0], $characters, TRUE));

		return array_column($tokens, 2);

	}

}
