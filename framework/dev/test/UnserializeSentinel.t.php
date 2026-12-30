<?php
namespace dev;

/**
 * Un `unserialize()` du produit nomme les classes qu'il accepte (`['allowed_classes' => FALSE]` ou leur liste). Sans
 * cette borne, une valeur réécrite en base, dans un fichier ou dans le cache instancie n'importe quelle classe chargée
 * et appelle ses méthodes magiques à la lecture.
 *
 * L'existant est déclaré par fichier, en nombre, et ne peut que baisser. Les tests et les bibliothèques tierces
 * n'entrent pas dans l'inventaire.
 *
 * Lancement : dev/test package=dev file=UnserializeSentinel
 */
class UnserializeSentinelTest extends SentinelTest {

	const RULE = 'unserialize';

	const UNBOUNDED = [
		// Le cache rend les objets que l'application y a posés (éléments, collections) : la borne en ferait des
		// __PHP_Incomplete_Class. Rien n'y écrit qu'elle.
		'framework/core/Cache.php' => 3,
	];

	/**
	 * La ligne qui ouvre l'appel et les trois suivantes, pour une option écrite à la ligne.
	 */
	public static function find(array $lines, int $index): bool {

		$code = trim($lines[$index]);

		if(str_starts_with($code, '//') or str_starts_with($code, '*')) {
			return FALSE;
		}

		if(preg_match('/(?<![\w>:$])unserialize\(/', $code) !== 1) {
			return FALSE;
		}

		$statement = implode('', array_slice($lines, $index, 4));

		return str_contains($statement, 'allowed_classes') === FALSE;

	}

	public function init() {

		foreach(SentinelLib::getFiles('.php') as $file => $path) {

			if(str_ends_with($file, '.t.php') or str_contains($file, '/vendor/')) {
				continue;
			}

			$content = file($path);
			$lines = [];

			foreach(array_keys($content) as $index) {
				if(self::find($content, $index)) {
					$lines[] = $index + 1;
				}
			}

			$this->addFound(self::RULE, $file, $lines);

		}

	}

	public function testUnserializeNamesItsClasses(): void {
		$this->assertRatchet(self::RULE, self::UNBOUNDED, 'un unserialize() nomme les classes qu\'il accepte : unserialize($value, [\'allowed_classes\' => FALSE])');
	}

	public function testDetector(): void {

		$this->assertTrue(self::find(["\t\t\$data = unserialize(\$value);"], 0));
		$this->assertFalse(self::find(["\t\t\$data = unserialize(\$value, ['allowed_classes' => FALSE]);"], 0), 'la forme juste');
		$this->assertFalse(self::find(["\t\t\$spooled = unserialize(\$content, [", "\t\t\t'allowed_classes' => [Error::class]", "\t\t]);"], 0), 'l\'option à la ligne');
		$this->assertFalse(self::find(["\t\t// unserialize() y lirait un objet"], 0), 'un commentaire');
		$this->assertFalse(self::find(["\tpublic function __unserialize(array \$data): void {"], 0), 'la méthode magique');
		$this->assertFalse(self::find(["\t\t\$this->unserialize(\$data);"], 0), 'une méthode homonyme');

	}

}
?>
