<?php
namespace design;

require_once __DIR__.'/NightTokenFixture.php';

/**
 * Test-sentinelle : seule l'administration passe à la nuit, et elle y passe en entier.
 *
 * - Le mot `night` du gabarit, qui fait suivre l'appareil à une page, ne se porte que là où `CARRIERS` le dit. Écrit dans un
 *   autre gabarit ou dans une vue, il assombrirait des écrans que personne n'a regardés de nuit.
 * - Une règle écrite sous `prefers-color-scheme` se borne au mot `night` du gabarit (`AdminTemplate`), dans toutes les
 *   feuilles : ailleurs le produit est de jour, et une règle libre y assombrirait un morceau d'écran chez les seules
 *   personnes dont l'appareil est réglé sur le sombre.
 * - Un jeton que `:root` calcule d'un jeton de nuit y garde la couleur du jour, puisqu'une variable se calcule là où elle est
 *   déclarée. `admin-night.css` le recalcule sur le body, ou il se déclare ici avec sa raison.
 *
 * Ce qu'elle ne voit pas : une vue hors de l'administration qui prendrait `AdminTemplate`, un mot ajouté par un script, un
 * jeton posé sur un autre élément que `:root` ou le body, une couleur écrite en dur dans une règle (`ColorLiteralSentinel`), et
 * ce qu'une page rend vraiment, qui se regarde dans Chrome.
 *
 * Lancement : dev/test package=design file=NightSentinel
 */
class NightSentinelTest extends \dev\SentinelTest {

	const SCOPE = '[data-template~="night"]';

	/** Les gabarits et les vues qui portent le mot `night`, ou qui l'héritent. */
	const CARRIERS = [
		'main/main/view/Admin.php:night' => 'l\'administration, la seule partie du produit qui a une nuit (admin-night.css)',
		'main/main/view/Panel.php:night' => 'un panneau de l\'administration ouvert par son adresse, reconnu à sa page',
	];

	/** Les jetons calculés d'un jeton de nuit qui gardent la couleur du jour. */
	const DAY = [
		'main/main/static/css/reboot.css:--map-bed-line-ink' => 'un trait posé sur le dessin d\'une carte, qui reste clair la nuit',
		'main/main/static/css/reboot.css:--map-selected-ink' => 'un trait posé sur le dessin d\'une carte, qui reste clair la nuit',
		'main/main/static/css/reboot.css:--maptool-success' => 'un outil d\'une carte, blanc de nuit comme de jour',
	];

	public function testCarriers(): void {

		foreach($this->getPhpTokens(['night', 'AdminTemplate']) as $file => $tokens) {

			if(str_contains($file, '/view/') === FALSE) {
				continue;
			}

			foreach(self::findCarriers($tokens) as $line) {
				$this->addFoundKey('carrier', $file, 'night', $line);
			}

		}

		$this->assertDeclared('carrier', self::CARRIERS, 'gabarit ou vue qui passe à la nuit avec l\'appareil, par le mot night de $template ou en héritant d\'AdminTemplate : retirer le mot, seule l\'administration a une nuit. Pour en donner une à une autre partie du produit, écrire d\'abord sa palette et mesurer ses écrans, comme admin-night.css, puis déclarer son gabarit ici avec sa raison');

	}

	public function testCarriersDetector(): void {

		$code = <<<'PHP'
			<?php
			/** Le mot night dans un commentaire */
			class ATemplate extends BaseTemplate {
				public string $template = 'base night ';
				public string $other = 'nightly midnight';
			}
			class BTemplate extends AdminTemplate {}
			$t->template .= " night";
			$t->night = $data->night;
			new AdaptativeView('index', function($data, AdminTemplate $t) {});
			PHP;

		$this->assertEquals([4, 7, 8], self::findCarriers(\dev\SentinelLib::getTokens($code)));

	}

	/**
	 * Les lignes où un fichier écrit le mot `night` dans une chaine, ou étend le gabarit qui le porte.
	 *
	 * @return int[]
	 */
	private static function findCarriers(array $tokens): array {

		$lines = [];

		foreach($tokens as $i => $token) {

			$string = self::getString($token);

			if(
				($string !== NULL and preg_match('/(?<![\w-])night(?![\w-])/', $string) === 1) or
				($token[0] === T_EXTENDS and ltrim($tokens[$i + 1][1], '\\') === 'AdminTemplate')
			) {
				$lines[] = $token[2];
			}

		}

		return $lines;

	}

	public function testScope(): void {

		$rules = 0;
		$free = [];

		foreach(\dev\SentinelLib::getFiles('.css') as $file => $path) {

			$found = self::findFree(file_get_contents($path), $rules);

			foreach($found as $line => $selector) {
				$free[] = $file.':'.$line.' '.$selector;
			}

		}

		if($this->assertDecorPresent($rules > 0, 'au moins une règle sous prefers-color-scheme, celles d\'admin-night.css') === FALSE) {
			return;
		}

		$this->assertEquals([], $free, 'règle de nuit que rien ne borne à l\'administration : écrire son sélecteur sous body'.self::SCOPE.' (AdminTemplate), le reste du produit n\'ayant pas de nuit : '.implode(' · ', $free));

	}

	public function testScopeDetector(): void {

		$rules = 0;

		$css = <<<'CSS'
			.a { color: red; }
			@media (prefers-color-scheme: dark) { .b { color: red; } }
			@media screen and (prefers-color-scheme: dark) {
				body[data-template~="night"] .c, .d { color: red; }
				html:has(> body[data-template~="night"]) { color: red; }
				@media (min-width: 992px) { body[data-template~="admin"] .e { color: red; } }
			}
			CSS;

		$this->assertEquals([2 => '.b', 4 => '.d', 6 => 'body[data-template~="admin"] .e'], self::findFree($css, $rules));
		$this->assertEquals(4, $rules, 'les règles de nuit lues');

	}

	/**
	 * Les sélecteurs de nuit sans le mot du gabarit, par la ligne de leur première déclaration. `$rules` compte les règles lues.
	 *
	 * @return array<int, string>
	 */
	private static function findFree(string $css, int &$rules): array {

		$free = [];

		foreach(\dev\CssLib::parseRules($css) as $rule) {

			if(str_contains($rule['media'], 'prefers-color-scheme') === FALSE or $rule['declarations'] === []) {
				continue;
			}

			$rules++;

			foreach($rule['selectors'] as $selector) {

				if(str_contains($selector, self::SCOPE) === FALSE) {
					$free[$rule['declarations'][0][2]] = $selector;
				}

			}

		}

		return $free;

	}

	public function testFrozen(): void {

		$root = NightTokenFixture::getRootTokens();
		$night = NightTokenFixture::getNightTokens();

		if($this->assertDecorPresent(($root !== [] and $night !== []), 'des jetons sur :root et dans admin-night.css') === FALSE) {
			return;
		}

		foreach(self::findFrozen($root, $night, NightTokenFixture::getBodyTokens(TRUE)) as $name) {
			$this->addFoundKey('frozen', $root[$name]['file'], $name, $root[$name]['line']);
		}

		$this->assertDeclared('frozen', self::DAY, 'jeton calculé sur :root d\'un jeton que la nuit de l\'administration change, et qui y garde donc la couleur du jour : le recalculer dans admin-night.css, à côté des autres, ou dire pourquoi il reste de jour');

	}

	public function testFrozenDetector(): void {

		$root = [
			'--a' => ['value' => 'red'],
			'--b' => ['value' => 'color-mix(in srgb, var(--a) 20%, white)'],
			'--c' => ['value' => 'var(--b)'],
			'--d' => ['value' => 'var(--a)'],
			'--e' => ['value' => 'var(--d)'],
			'--ab' => ['value' => 'var(--abc)'],
		];

		$night = ['--a' => ['value' => 'blue'], '--d' => ['value' => 'var(--a)']];

		$this->assertEquals(['--b', '--c', '--e'], self::findFrozen($root, $night, $night));
		$this->assertEquals(['--c', '--e'], self::findFrozen($root, $night, $night + ['--b' => ['value' => 'var(--a)']]));

	}

	/**
	 * Les jetons de `:root` que le body ne recalcule pas et qui citent, de proche en proche, un jeton de nuit.
	 *
	 * @return string[]
	 */
	private static function findFrozen(array $root, array $night, array $body): array {

		$changed = $night;
		$frozen = [];

		do {

			$count = count($changed);

			foreach($root as $name => ['value' => $value]) {

				preg_match_all('/var\(\s*(--[\w-]+)/', $value, $matches);

				if(array_intersect_key(array_flip($matches[1]), $changed) === []) {
					continue;
				}

				$changed[$name] ??= ['value' => $value];

				if(array_key_exists($name, $body) === FALSE) {
					$frozen[$name] = $name;
				}

			}

		} while(count($changed) > $count);

		sort($frozen);

		return $frozen;

	}

}
?>
