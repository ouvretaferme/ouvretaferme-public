<?php
namespace design;

/**
 * Test-sentinelle : une variable CSS employée sans valeur de repli, `var(--nom)`, est définie quelque part.
 *
 * Un nom qu'aucun code ne définit rend la déclaration entière invalide, sans erreur nulle part : un fond disparait, une
 * largeur retombe à `auto`. Le cas se produit quand un lot part sans celui qui définit la variable, l'écran restant juste
 * dans l'arbre où les deux sont écrits. Jouée sur le commit qui part, la sentinelle le voit.
 *
 * L'emploi se lit dans les `.css`, `.php` et `.js`, commentaires vidés. La définition aussi : `--nom:` dans une feuille,
 * et toute autre mention du nom dans du PHP ou du JS, attribut `style`, `setProperty()` ou nom passé à une fonction.
 *
 * Ce qu'elle ne voit pas, et qui reste à la relecture : une variable définie, mais sur un élément qui n'est pas un ancêtre
 * de celui qui l'emploie, ou à une seule largeur d'écran ; un nom composé (`var(--'.$name.')`) ; une définition écrite
 * dans un commentaire `//`, qui compte pour vraie. Les tests ne sont pas lus.
 *
 * Lancement : dev/test package=design file=UndefinedVariableSentinel
 */
class UndefinedVariableSentinelTest extends \dev\SentinelTest {

	const RULE = 'undefinedVariable';

	/**
	 * Les fichiers qui emploient encore un nom que rien ne définit, par nombre d'emplois.
	 */
	const DECLARED = [
		// `--background-elevate`, le fond de la vignette vide des feuilles de la boutique
		'commercialisation/catalog/static/css/shopVariant.css' => 1,
	];

	public function init() {

		$defined = [];
		$used = [];
		$judged = [];

		foreach(['.css', '.php', '.js'] as $suffix) {

			// Un nom qu'un fichier pas encore suivi définit n'est pas une faute de celui qui l'emploie
			foreach(\dev\SentinelLib::getFiles($suffix, tracked: FALSE) as $file => $path) {

				if(str_contains('/'.$file, '/test/')) {
					continue;
				}

				$content = file_get_contents($path);

				if(str_contains($content, '--') === FALSE) {
					continue;
				}

				$content = self::emptyComments($content);

				$defined += self::findDefined($content, $suffix === '.css');
				$used[$file] = self::findUsed($content);

			}

			$judged += \dev\SentinelLib::getFiles($suffix);

		}

		foreach(array_intersect_key($used, $judged) as $file => $names) {
			$this->addFound(self::RULE, $file, self::findUndefined($names, $defined));
		}

	}

	/** Les commentaires, vidés de leur texte et non de leurs sauts de ligne, pour que les numéros restent justes. */
	private static function emptyComments(string $content): string {
		return preg_replace_callback('/\/\*.*?\*\//s', fn($match) => preg_replace('/[^\n]/', ' ', $match[0]), $content) ?? $content;
	}

	/** @return array<string, TRUE> */
	private static function findDefined(string $content, bool $sheet): array {

		if($sheet) {
			preg_match_all('/(?<![\w-])(--[a-z][\w-]*)\s*:|@property\s+(--[a-z][\w-]*)/i', $content, $matches);
			$names = array_filter(array_merge($matches[1], $matches[2]));
		} else {
			preg_match_all('/(?<![\w-])(?<!var\()(--[a-z][\w-]*)/i', $content, $matches);
			$names = $matches[1];
		}

		return array_fill_keys($names, TRUE);

	}

	/** @return array<array{string, int}> le nom et sa ligne, pour chaque emploi sans repli */
	private static function findUsed(string $content): array {

		preg_match_all('/(?<![\w-])var\(\s*(--[a-z][\w-]*)\s*\)/i', $content, $matches, PREG_OFFSET_CAPTURE);

		return array_map(fn($match) => [$match[0], substr_count($content, "\n", 0, $match[1]) + 1], $matches[1]);

	}

	/** @return int[] */
	private static function findUndefined(array $names, array $defined): array {
		return array_column(array_filter($names, fn($name) => isset($defined[$name[0]]) === FALSE), 1);
	}

	public function testDetectors(): void {

		$css = self::emptyComments(<<<'CSS'
			:root { --known: red; }
			.a { color: var(--known); width: var(--absent); }
			.b { color: var(--absent, red); }
			/* .c { color: var(--absent); --commented: 1; } */
			.d { color: var( --script ); background: var(--style); }
			.e { color: var(--commented); }
			.f { color: var(--registered); }
			@property --registered { syntax: '*'; }
			CSS);

		$script = 'node.style.setProperty(\'--script\', 1); node.style.color = "var(--only-used)"; $h = \'<i style="--style: 1">\';';

		$defined = self::findDefined($css, TRUE) + self::findDefined($script, FALSE);

		$this->assertEquals([2, 6], self::findUndefined(self::findUsed($css), $defined), 'nom absent, puis nom défini dans un commentaire');
		$this->assertEquals([1], self::findUndefined(self::findUsed($script), $defined), 'un emploi en script ne définit pas le nom');

	}

	public function testUndefinedVariable(): void {
		$this->assertRatchet(self::RULE, self::DECLARED, 'une variable CSS employée sans repli n\'est définie nulle part, et la déclaration entière est perdue. Pousser avec le lot qui la définit, ou corriger le nom');
	}

}
?>
