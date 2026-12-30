<?php
namespace amap;

/**
 * Un attribut `data-*` écrit par une page du package a quelque chose qui le lit.
 *
 * « Cocher les mardis » est parti en production le 2026-12-28 avec son `data-check-weekday` et sans l'écouteur, resté
 * hors du commit : le lien s'affichait et ne faisait rien, sans erreur ni test rouge.
 *
 * La règle : le nom de chaque `data-*` écrit dans `commercialisation/amap/ui/` ou `view/` se retrouve dans un `.js` ou
 * un `.css` suivi, tel quel ou en camelCase (`dataset.checkWeekday`, `{unpaid}` pris au `dataset`), ou dans un
 * sélecteur `[data-…]` d'une page du package.
 *
 * Ce que le détecteur ne voit pas : un nom en camelCase qui est aussi un mot courant du JS (`data-id`), qu'il croit
 * toujours lu, un attribut dont le nom se compose par une variable, et un écouteur retiré quand la fonction qu'il
 * appelait lit encore l'attribut.
 *
 * Lancement : dev/test package=amap file=DataAttributeSentinel
 */
class DataAttributeSentinelTest extends \dev\SentinelTest {

	const DIRECTORIES = ['commercialisation/amap/ui/', 'commercialisation/amap/view/'];

	/** Un attribut que rien ne lit, avec sa raison. Vide au 2026-12-28. */
	const UNREAD = [];

	private int $attributes = 0;

	public function init() {

		$pages = [];

		foreach(\dev\SentinelLib::getFiles('.php') as $file => $path) {

			if(array_any(self::DIRECTORIES, fn(string $directory) => str_starts_with($file, $directory))) {
				$pages[$file] = file_get_contents($path);
			}

		}

		$read = [];

		foreach($pages as $code) {
			$read += self::findSelectors($code);
		}

		foreach(['.js', '.css'] as $suffix) {

			foreach(\dev\SentinelLib::getFiles($suffix) as $path) {
				$read += self::findWords(file_get_contents($path));
			}

		}

		foreach($pages as $file => $code) {

			$written = self::findWritten($code);

			$this->attributes += count($written);

			foreach(self::findUnread($written, $read) as $attribute => $line) {
				$this->addFoundKey('unread', $file, $attribute, $line);
			}

		}

	}

	public function testAttributesAreRead(): void {

		$this->assertTrue($this->attributes > 0, 'aucun attribut data-* relevé : le balayage ne reconnaît plus la forme, et la règle serait verte sans rien regarder');

		$this->assertDeclared('unread', self::UNREAD, 'attribut data-* écrit par une page de l\'AMAP et que rien ne lit, à pousser avec son écouteur ou à retirer');

	}

	public function testDetectors(): void {

		$page = <<<'PHP'
			<?php
			$h = '<a data-check-weekday="2">';
			$h .= '<div data-unpaid="3" data-fold>';
			$h .= '<b data-lost="1">';
			$t->qsa('[data-fold]')->remove();
			PHP;

		$written = self::findWritten($page);

		$this->assertEquals(['data-check-weekday' => 2, 'data-unpaid' => 3, 'data-fold' => 3, 'data-lost' => 4], $written, 'le détecteur ne relève plus un attribut écrit, ou prend un sélecteur pour un attribut');

		$read = self::findSelectors($page) + self::findWords('link.dataset.checkWeekday; static after({unpaid}) {}');

		$this->assertEquals(['data-lost' => 4], self::findUnread($written, $read), 'le détecteur ne distingue plus l\'attribut lu de celui que rien ne lit');

	}

	/**
	 * Les attributs écrits, chacun avec sa première ligne.
	 *
	 * @return array<string, int>
	 */
	private static function findWritten(string $code): array {

		$written = [];

		foreach(explode("\n", $code) as $index => $line) {

			preg_match_all('/(?<![\w\[-])data-[a-z][a-z0-9-]*(?=[="\'\s>])/', $line, $matches);

			foreach($matches[0] as $attribute) {
				$written[$attribute] ??= $index + 1;
			}

		}

		return $written;

	}

	/** @return array<string, true> */
	private static function findSelectors(string $code): array {

		preg_match_all('/\[(data-[a-z][a-z0-9-]*)/', $code, $matches);

		return array_fill_keys($matches[1], TRUE);

	}

	/** @return array<string, true> */
	private static function findWords(string $code): array {

		preg_match_all('/data-[a-z][a-z0-9-]*|[a-zA-Z][a-zA-Z0-9]*/', $code, $matches);

		return array_fill_keys($matches[0], TRUE);

	}

	/** @return array<string, int> */
	private static function findUnread(array $written, array $read): array {

		return array_filter($written, function(string $attribute) use($read): bool {

			$property = lcfirst(str_replace('-', '', ucwords(substr($attribute, strlen('data-')), '-')));

			return (array_key_exists($attribute, $read) === FALSE and array_key_exists($property, $read) === FALSE);

		}, ARRAY_FILTER_USE_KEY);

	}

}
?>
