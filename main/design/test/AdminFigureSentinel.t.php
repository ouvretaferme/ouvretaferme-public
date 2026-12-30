<?php
namespace design;

require_once __DIR__.'/NightTokenFixture.php';

/**
 * Test-sentinelle : une tuile de l'administration n'a jamais le fond de la surface qui la porte.
 *
 * `admin.css` rend les tuiles (`util-figure`) blanches sur le fond de la page, par `--figure-background`. Sans filet, une
 * tuile du fond de son support disparait et ses chiffres flottent, sans rien qui les rattache à leur intitulé. Le jeton
 * suit donc le support :
 * - sur le body, il diffère du fond de la page, le jour et la nuit ;
 * - une surface blanche du socle, celle dont la règle pose `--background-body: var(--background-surface)` dans
 *   `component.css`, rend la tuile teintée. La liste se lit dans le socle : une surface blanche de plus s'ajoute à la règle
 *   d'`admin.css`, une surface qui ne l'est plus en sort ;
 * - une règle d'`admin.css` ou d'`admin-night.css` qui change le fond d'une surface ailleurs que sur le body
 *   (`--background-body` ou `--background-surface`) redit le fond de ses tuiles.
 *
 * Ce qu'elle ne voit pas : une surface qui se peint sans le dire dans `--background-body`, un bloc dans un bloc, la feuille
 * d'un package, et l'écart de deux couleurs différentes mais voisines, qui se regarde dans Chrome.
 *
 * Lancement : dev/test package=design file=AdminFigureSentinel
 */
class AdminFigureSentinelTest extends \dev\SentinelTest {

	const SOCLE = 'main/main/static/css/component.css';

	const TILE = '--figure-background';
	const SUPPORT = '--background-body';
	const SURFACE = '--background-surface';

	public function testPage(): void {

		$root = NightTokenFixture::getRootTokens();

		foreach(['le jour' => FALSE, 'la nuit' => TRUE] as $moment => $night) {

			$body = NightTokenFixture::getBodyTokens($night);
			$tile = NightTokenFixture::getValue(self::TILE, $root, $body);

			$this->assertDiffer(NULL, $tile, self::TILE.' manque sur le body d\'admin.css : la tuile y prend une teinte que cette sentinelle ne connait pas');
			$this->assertDiffer(NightTokenFixture::getValue(self::SUPPORT, $root, $body), $tile, $moment.', la tuile a le fond de la page : changer '.self::TILE.' sur le body');

		}

	}

	public function testWhiteSurfaces(): void {

		$white = self::findWhite(self::read(self::SOCLE));

		if($this->assertDecorPresent($white !== [], 'des surfaces blanches dans component.css, celles qui posent '.self::SUPPORT.': var('.self::SURFACE.')') === FALSE) {
			return;
		}

		[$token, $tinted] = self::findTinted(self::read(NightTokenFixture::ADMIN));

		$this->assertEquals([], array_values(array_diff($white, $tinted)), 'surface blanche du socle où une tuile de l\'administration, blanche aussi, disparait : l\'ajouter à la règle d\'admin.css qui teinte '.self::TILE.' : '.implode(', ', array_diff($white, $tinted)));
		$this->assertEquals([], array_values(array_diff($tinted, $white)), 'surface que component.css ne rend plus blanche : la retirer de la règle d\'admin.css qui teinte '.self::TILE.' : '.implode(', ', array_diff($tinted, $white)));

		// Sans règle qui teinte, la première assertion a déjà nommé chaque surface
		if($token === NULL) {
			return;
		}

		$root = NightTokenFixture::getRootTokens();

		foreach(['le jour' => FALSE, 'la nuit' => TRUE] as $moment => $night) {

			$body = NightTokenFixture::getBodyTokens($night);

			$this->assertDiffer(NightTokenFixture::getValue(self::SURFACE, $root, $body), NightTokenFixture::getValue($token, $root, $body), $moment.', la teinte d\'une tuile posée sur une surface blanche est celle de la surface : changer '.$token);

		}

	}

	public function testMovedSurfaces(): void {

		$forgotten = [];

		foreach([NightTokenFixture::ADMIN, NightTokenFixture::NIGHT] as $file) {

			foreach(self::findForgotten(self::read($file)) as $line => $selector) {
				$forgotten[] = $file.':'.$line.' '.$selector;
			}

		}

		$this->assertEquals([], $forgotten, 'règle qui change le fond d\'une surface sans redire celui de ses tuiles, qui gardent la valeur calculée sur le body : y poser '.self::TILE.' : '.implode(' · ', $forgotten));

	}

	public function testDetectors(): void {

		$socle = <<<'CSS'
			.a { --background-body: var(--background-surface); }
			.b, .c { --background-body: var(--background-surface); color: red; }
			.d { --background-body: var(--background-light); }
			.e { background: var(--background-surface); }
			.f > .c.g:has(> .h) { --background-body: var(--background-surface); }
			.f .i.j:not(.k) { --background-body: var(--background-surface); }
			CSS;

		$this->assertEquals(['.a', '.b', '.c', '.i'], self::findWhite(\dev\CssLib::parseRules($socle)));

		$admin = <<<'CSS'
			body[data-template~="admin"] { --background-body: gray; --figure-background: white; }
			body[data-template~="admin"] :where(.a, .b) { --figure-background: var(--secondary-tint); }
			body[data-template~="admin"] :where(.a) :where(.b) { --figure-background: var(--background-surface); }
			.f { --background-body: gray; }
			.g { --background-surface: gray; --figure-background: var(--background-surface); }
			.h { color: red; }
			CSS;

		$this->assertEquals(['--secondary-tint', ['.a', '.b']], self::findTinted(\dev\CssLib::parseRules($admin)));
		$this->assertEquals([4 => '.f'], self::findForgotten(\dev\CssLib::parseRules($admin)));

		$this->assertEquals([NULL, []], self::findTinted([]), 'sans règle qui teinte, aucune surface n\'est couverte');

	}

	private static function read(string $file): array {
		return \dev\CssLib::parseRules(file_get_contents(\dev\SentinelLib::getRoot().'/'.$file));
	}

	/**
	 * Les surfaces que le socle dit blanches, chacune par la première classe de son sujet : une règle qui la rend blanche dans un
	 * contexte (`.x > .util-deck-fold:has(…)`) nomme la même surface.
	 *
	 * @return string[]
	 */
	private static function findWhite(array $rules): array {

		$white = [];

		foreach($rules as $rule) {

			if(self::getDeclared($rule, self::SUPPORT) !== 'var('.self::SURFACE.')') {
				continue;
			}

			foreach($rule['selectors'] as $selector) {
				$white[] = preg_match('/\.[\w-]+(?=[^\s>+~]*$)/', preg_replace('/:[\w-]+\([^()]*\)/', '', $selector), $class) === 1 ? $class[0] : $selector;
			}

		}

		return array_values(array_unique($white));

	}

	/**
	 * Le jeton que l'administration donne aux tuiles d'une surface blanche, et les surfaces où elle le donne.
	 *
	 * @return array{?string, string[]}
	 */
	private static function findTinted(array $rules): array {

		foreach($rules as $rule) {

			$value = self::getDeclared($rule, self::TILE);

			if(
				$value !== NULL and
				preg_match('/^var\((--[\w-]+)\)$/', $value, $token) === 1 and
				$token[1] !== self::SURFACE and
				preg_match('/^body\[data-template~="admin"\] :where\(([^()]+)\)$/', $rule['selectors'][0], $surfaces) === 1
			) {
				return [$token[1], array_map(trim(...), explode(',', $surfaces[1]))];
			}

		}

		return [NULL, []];

	}

	/**
	 * Les règles qui changent le fond d'une surface sans poser celui de ses tuiles, par la ligne de leur première déclaration.
	 *
	 * @return array<int, string>
	 */
	private static function findForgotten(array $rules): array {

		$forgotten = [];

		foreach($rules as $rule) {

			if(
				(self::getDeclared($rule, self::SUPPORT) ?? self::getDeclared($rule, self::SURFACE)) !== NULL and
				self::getDeclared($rule, self::TILE) === NULL and
				preg_match('/^body\[data-template~="\w+"\]$/', $rule['selectors'][0]) === 0
			) {
				$forgotten[$rule['declarations'][0][2]] = $rule['selectors'][0];
			}

		}

		return $forgotten;

	}

	private static function getDeclared(array $rule, string $name): ?string {
		return array_column($rule['declarations'], 1, 0)[$name] ?? NULL;
	}

}
?>
