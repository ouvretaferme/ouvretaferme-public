<?php
namespace pass;

/**
 * Les e-mails d'un abonnement au client (`MailUi`) nomment le producteur par son nom, `@structure` ou `{structure}`,
 * jamais par le mot « structure », que le client ne connait pas (décidé le 2026-12-21).
 *
 * L'inventaire : chaque chaîne de `s()` et les deux formes de `p()` de `pass/ui/Mail.u.php`, sa variable `@structure`
 * ou `{structure}` retirée, sauf celles des méthodes déclarées dans `PRODUCER_MAILS`, qui écrivent à la structure et non
 * au client.
 *
 * Lancement : dev/test package=pass file=MailProducerNameSentinel
 */
class MailProducerNameSentinelTest extends \Test {

	const FILE = 'commercialisation/pass/ui/Mail.u.php';

	/** Les méthodes de `MailUi` dont l'e-mail part à la structure, et non au client, avec la raison. */
	const PRODUCER_MAILS = [
		'getNewStructurePass' => 'l\'abonnement souscrit en ligne, annoncé à la structure',
	];

	public function testCustomerMailsNameTheProducer(): void {

		$strings = self::getStrings();

		$this->assertTrue(count($strings) > 20, 'les chaînes de '.self::FILE.' se lisent : '.count($strings));
		$this->assertTrue(count(array_filter($strings, fn(array $string) => $string[3] === 'p')) >= 4, 'les deux formes de chaque p() de '.self::FILE.' se lisent');

		$found = [];

		foreach($strings as [$method, $line, $text]) {

			if(isset(self::PRODUCER_MAILS[$method])) {
				continue;
			}

			if(preg_match('/structure/iu', preg_replace('/\{structure\}|@structure\b/u', '', $text))) {
				$found[] = self::FILE.':'.$line.' ('.$method.') '.$text;
			}

		}

		$this->assertEquals([], $found, 'Un e-mail au client nomme le producteur par @structure ou {structure}, jamais par le mot « structure ». Réécrire la chaîne : '.implode(' | ', $found));

		$methods = array_unique(array_column($strings, 0));
		$missing = array_diff(array_keys(self::PRODUCER_MAILS), $methods);

		$this->assertEquals([], array_values($missing), 'PRODUCER_MAILS déclare une méthode de MailUi qui n\'a plus de chaîne : retirer la déclaration de '.implode(', ', $missing));

	}

	/** @return array<int, array{0: string, 1: int, 2: string, 3: string}> la méthode, la ligne, le texte et la fonction de chaque chaîne traduite, les deux formes d'un p() comprises */
	private static function getStrings(): array {

		$tokens = token_get_all(file_get_contents(LIME_DIRECTORY.'/'.self::FILE));
		$count = count($tokens);

		$method = '';
		$strings = [];

		for($position = 0; $position < $count; $position++) {

			$token = $tokens[$position];

			if(is_array($token) === FALSE) {
				continue;
			}

			if($token[0] === T_FUNCTION) {

				for($next = $position + 1; $next < $count; $next++) {
					if(is_array($tokens[$next]) and $tokens[$next][0] === T_STRING) {
						$method = $tokens[$next][1];
						break;
					}
				}

				continue;

			}

			if(
				$token[0] === T_STRING and
				in_array($token[1], ['s', 'p'], TRUE) and
				($tokens[$position + 1] ?? NULL) === '('
			) {

				$first = self::getNext($tokens, $position + 2);

				if(self::isString($tokens, $first) === FALSE) {
					continue;
				}

				$strings[] = [$method, $tokens[$first][2], self::getText($tokens[$first]), $token[1]];

				// Le pluriel de p() est son second argument
				if($token[1] === 'p') {

					$comma = self::getNext($tokens, $first + 1);
					$plural = self::getNext($tokens, $comma + 1);

					if(
						($tokens[$comma] ?? NULL) === ',' and
						self::isString($tokens, $plural)
					) {
						$strings[] = [$method, $tokens[$plural][2], self::getText($tokens[$plural]), $token[1]];
					}

				}

			}

		}

		return $strings;

	}

	// La position du premier jeton qui n'est ni un blanc ni un commentaire, à partir de $from
	private static function getNext(array $tokens, int $from): int {

		while(
			is_array($tokens[$from] ?? NULL) and
			in_array($tokens[$from][0], [T_WHITESPACE, T_COMMENT], TRUE)
		) {
			$from++;
		}

		return $from;

	}

	private static function isString(array $tokens, int $position): bool {
		return (is_array($tokens[$position] ?? NULL) and $tokens[$position][0] === T_CONSTANT_ENCAPSED_STRING);
	}

	private static function getText(array $token): string {
		return stripcslashes(substr($token[1], 1, -1));
	}

}
?>
