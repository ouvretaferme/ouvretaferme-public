<?php
namespace main;

/**
 * L'objet d'un e-mail et le titre d'une page reçoivent du texte brut : `MailLib::setContent()` range l'objet tel quel,
 * et le gabarit échappe le titre (`main/main/view/Root.php`). Une valeur déjà échappée y montre ses entités :
 * « 3 commandes sur L&#039;épicerie » dans la boite de réception. Certains `getName()` rendent un nom échappé sans que
 * l'appel ne le dise, celui d'une personne comme `UserUi::name()` : il s'y lit par `decode()`, et ne s'échappe pas une
 * seconde fois dans une page.
 *
 * L'inventaire lit le premier argument de chaque `MailSoftwareUi::format()` et chaque `$t->title`, avec les variables de
 * la même fonction dont ils dépendent, puis chaque `encode()` posé sur un nom échappé. D'un tableau d'arguments, seules
 * comptent les clés que l'expression lit (`{shop}`, `$arguments['shop']`). Les modules au nom échappé se lisent dans
 * leur `getName()`.
 *
 * Ce qu'il ne voit pas : un nom reçu en paramètre, un objet composé hors de `MailSoftwareUi::format()`, une valeur
 * échappée par une autre méthode (`UnitUi::getSingular()`), et une personne lue sous une clé absente de `USER_KEYS`.
 *
 * Lancement : dev/test package=main file=PlainTextSentinel
 */
class PlainTextSentinelTest extends \dev\SentinelTest {

	/** Les propriétés qui portent une personne sans porter le nom de son module. */
	const USER_KEYS = ['createdBy', 'updatedBy', 'closedBy', 'doneBy', 'author'];

	/** Les modules dont `getName()` rend un nom échappé. */
	private array $owners = [];

	private int $nSubject = 0;
	private int $nTitle = 0;

	public function init(): void {

		foreach(\dev\SentinelLib::getFiles('.e.php') as $file => $path) {

			if(preg_match('/public function getName\(\).*?\n\t\}/s', file_get_contents($path), $match) === 1 and str_contains($match[0], 'encode(')) {
				$this->owners[] = basename($file, '.e.php');
			}

		}

		foreach(\dev\SentinelLib::getFiles('.php') as $file => $path) {

			if(str_contains($file, '/test/')) {
				continue;
			}

			$code = file_get_contents($path);

			if(preg_match('/MailSoftwareUi::format\(|->title\s*=|getName\(\)|UserUi::name\(/', $code) !== 1) {
				continue;
			}

			$found = self::find($code, $this->owners);

			$this->nSubject += $found['nSubject'];
			$this->nTitle += $found['nTitle'];

			$this->addFound('encoded', $file, $found['encoded']);
			$this->addFound('twice', $file, $found['twice']);

		}

	}

	public function testEncoded(): void {

		$this->assertTrue($this->nSubject > 100, 'les objets d\'e-mail sont lus : '.$this->nSubject);
		$this->assertTrue($this->nTitle > 100, 'les titres de page sont lus : '.$this->nTitle);

		$this->assertRatchet('encoded', [], 'objet d\'e-mail ou titre de page qui reçoit une valeur déjà échappée, à passer brute, ou par decode() pour un nom que getName() rend échappé');

	}

	public function testTwice(): void {

		$this->assertTrue(in_array('User', $this->owners), 'le nom d\'une personne est lu comme échappé');

		$this->assertRatchet('twice', [], 'nom échappé deux fois, à écrire sans encode(), que getName() ou UserUi::name() pose déjà ('.implode(', ', $this->owners).')');

	}

	public function testDetector(): void {

		$code = <<<'PHP'
			<?php
			class WitnessUi {
				public static function getDirect(): array {
					return \main\MailSoftwareUi::format(s("Sur {value}", encode($e['name'])), encode($e['name']));
				}
				public static function getByVariable(): array {
					$name = \user\UserUi::name($eUser);
					$arguments = ['name' => $name];
					return MailSoftwareUi::format(s("De {name}", $arguments), $name);
				}
				public static function getPlain(): array {
					$name = \user\UserUi::name($eUser);
					$arguments = ['shop' => $e['name']];
					$argumentsContent = ['shop' => encode($e['name'])];
					return MailSoftwareUi::format(s("Sur {shop} de {name}", $arguments + ['name' => decode($name)]), s("Sur {shop}", $argumentsContent));
				}
				public static function getByKey(): array {
					$arguments = ['offer' => $e['offer'], 'shop' => encode($e['name'])];
					$title = s("Offre {offer}", $arguments);
					MailSoftwareUi::format($title, s("Sur {shop}", $arguments));
					MailSoftwareUi::format(s("Sur {value}", $arguments['offer']));
					MailSoftwareUi::format(s("Sur {value}", $arguments['shop']));
					return MailSoftwareUi::format(s("Sur {shop}", $arguments));
				}
				public function display(): string {
					$t->title = s("Compte de {value}", $data->eUserSelected->getName());
					$t->title = s("Compte de {value}", decode($data->eUserSelected->getName()));
					$t->title = s("Client {value}", $data->eCustomer->getName());
					return encode($eMember['user']->getName()).encode($eCustomer->getName()).encode(UserUi::name($eUser)).encode(decode($eUser->getName())).$eUser->getName();
				}
			}
			PHP;

		$this->assertEquals([
			'encoded' => [4, 9, 22, 23, 26],
			'twice' => [29, 29],
			'nSubject' => 7,
			'nTitle' => 3,
		], self::find($code, ['User']), 'une valeur échappée dans l\'objet ou le titre, directement ou par une variable, et un nom échappé deux fois');

	}

	/**
	 * @param string[] $owners Les modules dont `getName()` rend un nom échappé
	 * @return array{encoded: int[], twice: int[], nSubject: int, nTitle: int}
	 */
	public static function find(string $code, array $owners): array {

		$tokens = \dev\SentinelLib::getTokens($code);
		$found = ['encoded' => [], 'twice' => [], 'nSubject' => 0, 'nTitle' => 0];
		$start = 0;

		foreach($tokens as $i => [$type, $text, $line]) {

			if($type === T_FUNCTION and ($tokens[$i + 1][0] ?? NULL) === T_STRING) {
				$start = $i;
			}

			if(
				$text === 'format' and
				($tokens[$i + 1][0] ?? NULL) === '(' and
				str_ends_with($tokens[$i - 2][1] ?? '', 'MailSoftwareUi')
			) {

				$found['nSubject']++;

				if(self::isEncoded($tokens, $i + 2, self::getEnd($tokens, $i + 2), $start, $owners)) {
					$found['encoded'][] = $line;
				}

			}

			if(
				$text === 'title' and
				($tokens[$i - 2][1] ?? NULL) === '$t' and
				($tokens[$i + 1][0] ?? NULL) === '='
			) {

				$found['nTitle']++;

				if(self::isEncoded($tokens, $i + 2, self::getEnd($tokens, $i + 2), $start, $owners)) {
					$found['encoded'][] = $line;
				}

			}

			if($text === 'encode' and ($tokens[$i + 1][0] ?? NULL) === '(') {

				for($j = $i + 2, $end = \dev\SentinelLib::getClosing($tokens, $i + 1); $j < $end; $j++) {

					if(self::isDecode($tokens, $j)) {
						$j = \dev\SentinelLib::getClosing($tokens, $j + 1);
					} else if(self::isEncodedName($tokens, $j, $owners)) {
						$found['twice'][] = $line;
						break;
					}

				}

			}

		}

		return $found;

	}

	/** La fin de l'expression ouverte en `$position` : sa virgule, son point-virgule, ou ce qui ferme ce qui la porte. */
	private static function getEnd(array $tokens, int $position): int {

		for($i = $position, $count = count($tokens); $i < $count; $i++) {

			$type = $tokens[$i][0];

			if(in_array($type, [',', ';', ')', ']', '}'], TRUE)) {
				return $i;
			}

			if($type === '(' or $type === '[' or $type === '{') {
				$i = \dev\SentinelLib::getClosing($tokens, $i);
			}

		}

		return $count;

	}

	/** Si l'expression porte une valeur échappée, elle-même ou par une variable affectée depuis le début de la fonction. */
	private static function isEncoded(array $tokens, int $from, int $to, int $start, array $owners, array $seen = []): bool {

		// Les clés que les phrases de l'expression lisent dans leurs arguments, `{shop}`
		$keys = preg_match_all('/\{(\w+)\}/', implode(' ', array_column(array_slice($tokens, $from, $to - $from), 1)), $matches) > 0 ? $matches[1] : [];

		for($i = $from; $i < $to; $i++) {

			[$type, $text] = $tokens[$i];

			if(self::isDecode($tokens, $i)) {
				$i = \dev\SentinelLib::getClosing($tokens, $i + 1);
				continue;
			}

			if(
				($text === 'encode' and $tokens[$i + 1][0] === '(') or
				self::isEncodedName($tokens, $i, $owners)
			) {
				return TRUE;
			}

			if($type !== T_VARIABLE or in_array($text, $seen)) {
				continue;
			}

			$isKeyRead = (
				($tokens[$i + 1][0] ?? NULL) === '[' and
				($tokens[$i + 2][0] ?? NULL) === T_CONSTANT_ENCAPSED_STRING
			);

			$keysRead = $isKeyRead ? [trim($tokens[$i + 2][1], '\'"')] : $keys;

			for($j = $start; $j < $from; $j++) {

				if($tokens[$j][1] !== $text or ($tokens[$j + 1][0] ?? NULL) !== '=') {
					continue;
				}

				foreach(self::getValues($tokens, $j + 2, $keysRead) as [$valueFrom, $valueTo]) {

					if(self::isEncoded($tokens, $valueFrom, $valueTo, $start, $owners, array_merge($seen, [$text]))) {
						return TRUE;
					}

				}

			}

		}

		return FALSE;

	}

	/**
	 * Les expressions affectées en `$position` : la valeur entière, ou, d'un tableau à clés, celles que l'appelant lit.
	 *
	 * @return array<array{0: int, 1: int}>
	 */
	private static function getValues(array $tokens, int $position, array $keys): array {

		$end = self::getEnd($tokens, $position);

		if($tokens[$position][0] !== '[' or \dev\SentinelLib::getClosing($tokens, $position) !== $end - 1) {
			return [[$position, $end]];
		}

		$values = [];

		for($i = $position + 1; $i < $end - 1; $i = $valueEnd + 1) {

			$valueEnd = self::getEnd($tokens, $i);

			if(($tokens[$i + 1][0] ?? NULL) !== T_DOUBLE_ARROW) {
				$values[] = [$i, $valueEnd];
			} else if(in_array(trim($tokens[$i][1], '\'"'), $keys)) {
				$values[] = [$i + 2, $valueEnd];
			}

		}

		return $values;

	}

	/** Ce que `decode()` reçoit en ressort brut. */
	private static function isDecode(array $tokens, int $position): bool {
		return ($tokens[$position][1] === 'decode' and ($tokens[$position + 1][0] ?? NULL) === '(');
	}

	/** `UserUi::name(…)`, ou `getName()` sur un module au nom échappé : `$eUser`, `->eUserSelected`, `['user']`. */
	private static function isEncodedName(array $tokens, int $position, array $owners): bool {

		if(($tokens[$position + 1][0] ?? NULL) !== '(') {
			return FALSE;
		}

		if($tokens[$position][1] === 'name') {
			return str_ends_with($tokens[$position - 2][1] ?? '', 'UserUi');
		}

		if($tokens[$position][1] !== 'getName' or ($tokens[$position - 1][0] ?? NULL) !== T_OBJECT_OPERATOR) {
			return FALSE;
		}

		$owner = $tokens[$position - 2];

		if($owner[0] === ']') {

			$key = trim($tokens[$position - 3][1], '\'"');

			return (in_array(ucfirst($key), $owners) or in_array($key, self::USER_KEYS));

		}

		return (
			preg_match('/^\$?e([A-Z]\w*)$/', $owner[1], $match) === 1 and
			array_any($owners, fn(string $module) => preg_match('/^'.$module.'([A-Z]|$)/', $match[1]) === 1)
		);

	}

}
?>
