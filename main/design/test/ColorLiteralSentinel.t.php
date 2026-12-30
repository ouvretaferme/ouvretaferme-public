<?php
namespace design;

/**
 * Test-sentinelle : une feuille n'écrit plus en dur le blanc de la surface, le blanc d'une encre ni le blanc ou le noir
 * auquel une teinte se mêle. Elle lit le jeton du rôle, dans `reboot.css` :
 *
 * - `background: white` ou `background-color: white`, et le blanc d'un `color-mix()` : `var(--background-surface)` ;
 * - `color: white`, l'encre sur un aplat, --primary compris : `var(--solid-ink)` ;
 * - le noir d'un `color-mix()`, qui fonce une teinte : `var(--ink-contrast)`.
 *
 * Un gabarit qui assombrit la page redéfinit ces jetons, et chaque composant qui les lit suit. Un blanc écrit en dur
 * reste blanc : une carte y éclaire l'écran, et le texte clair posé dessus ne se lit plus.
 *
 * Le repli d'un `var()` compte quand `reboot.css` ne pose pas le jeton, puisque c'est lui qui s'affiche :
 * `var(--util-tooltip-ink, white)`. Quand le jeton y est posé, il passe devant et le repli est admis :
 * `var(--background-surface, white)`, la forme d'une feuille de `framework/`, qui doit tenir sans le socle. La
 * définition d'un jeton est admise aussi, `--mon-fond: white`, puisqu'un gabarit peut la redéfinir ; un `color-mix()` y
 * compte comme ailleurs.
 *
 * L'existant est déclaré feuille par feuille, en nombre de déclarations, et ne peut que baisser. Un blanc que rien ne
 * doit retourner, le papier d'un document imprimé, la plaque d'un logo ou le fond d'un code à scanner, se déclare avec
 * sa raison sur la ligne de la feuille.
 *
 * Ce qu'elle ne voit pas, et qui reste à la relecture :
 * - un trait ou un filet (`fill`, `stroke`, `border`) écrit en blanc ou en noir hors d'un `color-mix()` ;
 * - une ombre ou un filtre, quoi qu'ils mêlent ;
 * - un blanc dans un dégradé, à la fin d'un `background`, ou écrit en `hsl()` ;
 * - le repli d'un jeton que `reboot.css` ne pose que sur un élément (`--page-hero-background`, `--panel-background`), et
 *   qui s'affiche ailleurs ;
 * - un blanc ou un noir translucide (`rgba(0, 0, 0, 0.1)`, `#fff8`), et toute autre teinte claire en hexadécimal ;
 * - une couleur écrite dans un attribut `style` ou en JS ;
 * - une règle posée dans un `@keyframes`, que `\dev\CssLib::parseRules()` ne lit pas.
 *
 * Lancement : dev/test package=design file=ColorLiteralSentinel
 */
class ColorLiteralSentinelTest extends \dev\SentinelTest {

	const RULE = 'colorLiteral';

	/** La feuille qui pose les jetons du socle. */
	const SOCLE = 'main/main/static/css/reboot.css';

	const WHITE = '(?<![\w-])(?:white(?![\w-])|#fff(?:fff)?(?![\w-])|rgb\(\s*255[\s,]+255[\s,]+255\s*\))';

	const BLACK = '(?<![\w-])(?:black(?![\w-])|#000(?:000)?(?![\w-])|rgb\(\s*0[\s,]+0[\s,]+0\s*\))';

	/**
	 * Les déclarations qui écrivent encore ces couleurs en dur, par feuille, le 2026-12-24.
	 */
	const DECLARED = [
		'accounting/asset/static/css/asset.css' => 1,
		'accounting/company/static/css/company.css' => 1,
		'accounting/company/static/css/onboarding.css' => 1,
		'accounting/company/static/css/pdf.css' => 2,
		'accounting/financialYear/static/css/pdf.css' => 1,
		'accounting/invoicing/static/css/invoicing.css' => 1,
		'accounting/invoicing/static/css/pdf.css' => 7,
		'accounting/overview/static/css/balance.css' => 2,
		'accounting/overview/static/css/incomeStatement.css' => 2,
		'accounting/overview/static/css/managementFile.css' => 1,
		'accounting/overview/static/css/sig.css' => 1,
		'accounting/preaccounting/static/css/import.css' => 1,
		'accounting/preaccounting/static/css/invoicing.css' => 1,
		'accounting/preaccounting/static/css/reconciliate.css' => 1,
		'accounting/preaccounting/static/css/step.css' => 2,
		'accounting/projection/static/css/projection.css' => 1,
		'accounting/taxReturn/static/css/taxReturn.css' => 1,
		'accounting/town/static/css/town.css' => 1,
		'accounting/vat/static/css/vat.css' => 2,
		'base/block/static/css/read.css' => 1,
		'base/dashboard/static/css/dashboard.css' => 4,
		'base/entry/static/css/entry.css' => 1,
		'base/media/static/css/media.css' => 1,
		'base/media/static/css/upload.css' => 4,
		'base/product/static/css/product.css' => 3,
		'base/structure/static/css/profile.css' => 3,
		'base/structure/static/css/structure.css' => 1,
		'base/structure/static/css/survey.css' => 1,
		'base/structure/static/css/system.css' => 2,
		'base/structure/static/css/weather.css' => 1,
		'commercialisation/amap/static/css/membershipRequest.css' => 1,
		'commercialisation/catalog/static/css/offer.css' => 5,
		'commercialisation/catalog/static/css/shopVariant.css' => 2,
		'commercialisation/local/static/css/local.css' => 13,
		'commercialisation/payment/static/css/wallet.css' => 1,
		'commercialisation/quotation/static/css/quotation.css' => 4,
		'commercialisation/selling/static/css/configuration.css' => 1,
		'commercialisation/selling/static/css/invoice.css' => 4,
		'commercialisation/selling/static/css/market.css' => 14,
		'commercialisation/selling/static/css/merchant.css' => 4,
		'commercialisation/selling/static/css/pdf.css' => 7,
		'commercialisation/selling/static/css/preparation.css' => 3,
		'commercialisation/selling/static/css/sale.css' => 7,
		'commercialisation/shop/static/css/basket.css' => 1,
		'commercialisation/shop/static/css/design-ami.css' => 9,
		'commercialisation/shop/static/css/design-bucolique.css' => 7,
		'commercialisation/shop/static/css/design-bulles.css' => 10,
		'commercialisation/shop/static/css/design-carnet.css' => 4,
		'commercialisation/shop/static/css/design-classique.css' => 3,
		'commercialisation/shop/static/css/design-collage.css' => 9,
		'commercialisation/shop/static/css/design-contour.css' => 9,
		'commercialisation/shop/static/css/design-epure.css' => 9,
		'commercialisation/shop/static/css/design-futur.css' => 21,
		'commercialisation/shop/static/css/design-guinguette.css' => 9,
		'commercialisation/shop/static/css/design-halo.css' => 5,
		'commercialisation/shop/static/css/design-joyeux.css' => 10,
		'commercialisation/shop/static/css/design-kraft.css' => 3,
		'commercialisation/shop/static/css/design-medaillon.css' => 6,
		'commercialisation/shop/static/css/design-origami.css' => 10,
		'commercialisation/shop/static/css/design-profil.css' => 13,
		'commercialisation/shop/static/css/design-psychedelique.css' => 11,
		'commercialisation/shop/static/css/design-reportage.css' => 8,
		'commercialisation/shop/static/css/design-splash.css' => 9,
		'commercialisation/shop/static/css/design-vintage.css' => 5,
		'commercialisation/shop/static/css/manage.css' => 1,
		'commercialisation/shop/static/css/menu.css' => 1,
		'commercialisation/shop/static/css/point.css' => 1,
		'commercialisation/shop/static/css/shop.css' => 11,
		'community/build/static/css/build.css' => 26,
		'community/forum/static/css/forum.css' => 15,
		'connector/pdp/static/css/pdp.css' => 2,
		'crop/plant/static/css/analyze.css' => 3,
		'crop/plant/static/css/community.css' => 4,
		'crop/plant/static/css/criterion.css' => 2,
		'crop/plant/static/css/family.css' => 1,
		'crop/sequence/static/css/crop.css' => 1,
		'crop/sequence/static/css/flow.css' => 4,
		'crop/sequence/static/css/sequence.css' => 1,
		'crop/series/static/css/analyze.css' => 2,
		'crop/series/static/css/compare.css' => 2,
		'crop/series/static/css/place.css' => 25,
		'crop/series/static/css/placeGarden.css' => 2,
		'crop/series/static/css/planning.css' => 1,
		'crop/series/static/css/series.css' => 31,
		'crop/series/static/css/task.css' => 3,
		'framework/dev/static/css/doc.css' => 5,
		'framework/editor/static/css/editor.css' => 13,
		'framework/util/static/css/batch.css' => 13,
		'framework/util/static/css/form.css' => 18,
		'framework/util/static/css/lime.css' => 2,
		'framework/util/static/css/steps.css' => 2,
		'main/analyze/static/css/report.css' => 2,
		'main/design/static/css/design.css' => 13,
		'main/learning/static/css/learning.css' => 9,
		'main/main/static/css/component.css' => 136, // dont la plaque blanche d'un logo, .util-icon-logo, et le fond d'une vignette empilée, qui ne suivent pas la surface
		'main/main/static/css/customize.css' => 1,
		'main/main/static/css/home.css' => 2,
		'main/main/static/css/juiciness.css' => 1,
		'main/main/static/css/keypad.css' => 2,
		'main/main/static/css/legal.css' => 1,
		'main/main/static/css/pdf.css' => 2,
		'main/main/static/css/reboot.css' => 42,
		'main/main/static/css/root.css' => 4,
		'main/main/static/css/template-community.css' => 2,
		'main/main/static/css/template-structure.css' => 27,
		'main/presentation/static/css/disclosure.css' => 1,
		'main/presentation/static/css/release.css' => 1,
		'main/website/static/css/design-arche.css' => 4,
		'main/website/static/css/design-atelier.css' => 9,
		'main/website/static/css/design-classique.css' => 3,
		'main/website/static/css/design-etal.css' => 4,
		'main/website/static/css/design-geek.css' => 2,
		'main/website/static/css/design-horizon.css' => 1,
		'main/website/static/css/design-kermesse.css' => 7,
		'main/website/static/css/design-medaillon.css' => 6,
		'main/website/static/css/design-pele-mele.css' => 4,
		'main/website/static/css/design-simple.css' => 1,
		'main/website/static/css/design-sommaire.css' => 3,
		'production/gallery/static/css/photo.css' => 1,
		'production/map/static/css/bed.css' => 3,
		'production/map/static/css/onboarding.css' => 1,
		'production/map/static/css/plan.css' => 5,
		'production/map/static/css/plot.css' => 2,
		'production/map/static/css/scene.css' => 3,
		'production/map/static/css/zone.css' => 5,
		'production/planning/static/css/planning.css' => 17,
		'production/toolbox/static/css/calculator.css' => 1,
		'production/toolbox/static/css/composition.css' => 5,
		'production/toolbox/static/css/density.css' => 1,
		'production/toolbox/static/css/fertilization.css' => 1,
		'production/toolbox/static/css/pdfTable.css' => 1,
		'production/trial/static/css/trial.css' => 5,
	];

	public function init() {

		$files = \dev\SentinelLib::getFiles('.css');
		$tokens = self::getSocleTokens(file_get_contents($files[self::SOCLE]));

		foreach($files as $file => $path) {
			$this->addFound(self::RULE, $file, self::findLiterals(file_get_contents($path), $tokens));
		}

	}

	/**
	 * Les jetons qu'une feuille pose.
	 *
	 * @return string[]
	 */
	private static function getSocleTokens(string $css): array {

		$tokens = [];

		foreach(\dev\CssLib::parseRules($css) as $rule) {

			foreach($rule['declarations'] as [$property]) {

				if(str_starts_with($property, '--')) {
					$tokens[$property] = $property;
				}

			}

		}

		return array_values($tokens);

	}

	/**
	 * La ligne de chaque déclaration fautive, une entrée par déclaration, `$tokens` portant les jetons du socle.
	 *
	 * @return int[]
	 */
	private static function findLiterals(string $css, array $tokens): array {

		$found = [];

		foreach(\dev\CssLib::parseRules($css) as $rule) {

			foreach($rule['declarations'] as [$property, $value, $line]) {

				if(self::isLiteral($property, self::getDisplayed($value, $tokens))) {
					$found[] = $line;
				}

			}

		}

		sort($found);

		return $found;

	}

	private static function isLiteral(string $property, string $value): bool {

		// Une ombre reste foncée quand la surface s'assombrit
		if(str_ends_with($property, 'shadow') or str_ends_with($property, 'filter')) {
			return FALSE;
		}

		foreach(self::getCssFunctions($value, 'color-mix') as $mix) {

			if(preg_match('/'.self::WHITE.'|'.self::BLACK.'/i', $mix) === 1) {
				return TRUE;
			}

		}

		return match($property) {
			'background', 'background-color' => (preg_match('/^'.self::WHITE.'/i', $value) === 1),
			'color' => (preg_match('/^'.self::WHITE.'$/i', $value) === 1),
			default => FALSE
		};

	}

	/**
	 * La valeur telle qu'elle s'affiche hors d'un thème : `var(--a, white)` devient `var(--a)` quand le socle pose --a, et
	 * `white` sinon.
	 */
	private static function getDisplayed(string $value, array $tokens): string {

		foreach(self::getCssFunctions($value, 'var') as $var) {

			$parts = explode(',', substr($var, strlen('var('), -1), 2);
			$name = trim($parts[0]);

			if(isset($parts[1]) and in_array($name, $tokens, TRUE) === FALSE) {
				$displayed = self::getDisplayed(trim($parts[1]), $tokens);
			} else {
				$displayed = 'var('.$name.')';
			}

			$value = str_replace($var, $displayed, $value);

		}

		return $value;

	}

	/**
	 * Les appels d'une fonction dans une valeur, de son nom à sa parenthèse fermante, un appel imbriqué dans un autre
	 * du même nom restant dans celui-ci.
	 *
	 * @return string[]
	 */
	private static function getCssFunctions(string $value, string $name): array {

		preg_match_all('/(?<![\w-])'.preg_quote($name, '/').'(\((?:[^()]++|(?1))*+\))/i', $value, $matches);

		return $matches[0];

	}

	public function testDetector(): void {

		$css = <<<'CSS'
			.a { background-color: white; }
			.b { background: #FFF url(x.svg) no-repeat; }
			.c { color: #ffffff !important; }
			.d { border-color: color-mix(in srgb, var(--tone) 28%, white); }
			.e { --tint: color-mix(in srgb, var(--accent) 72%, black); }
			.f { color: color-mix(in srgb, white 50%, transparent); }
			@media (hover: hover) { .g { color: rgb(255, 255, 255); } }
			.h {
				color: var(--token, white);
				background-color: color-mix(in srgb, var(--h, var(--i)) 5%, #000);
			}
			.i { color: var(--i, white); }
			.j { background: var(--j, var(--k, white)) no-repeat; }
			.k { color: var(--k, color-mix(in srgb, var(--token) 70%, var(--l, black))); }
			CSS;

		$this->assertEquals([1, 2, 3, 4, 5, 6, 7, 10, 12, 13, 14], self::findLiterals($css, ['--token']));

		$css = <<<'CSS'
			.a { background-color: var(--background-surface); color: var(--solid-ink); }
			.b { color: var(--token, white); background: var(--b, var(--token, color-mix(in srgb, var(--c, red) 5%, white))); }
			.c { --surface: white; --ink: #000; }
			.d { background-color: #fffaf0; color: whitesmoke; }
			.e { background-color: rgba(255, 255, 255, 0.5); box-shadow: 0 0 2px color-mix(in srgb, var(--e) 5%, black); }
			.f { background-image: url("white.svg"); color: black; }
			.g { border-color: color-mix(in srgb, var(--white) 5%, var(--ink-contrast)); }
			/* .h { color: white; } */
			CSS;

		$this->assertEquals([], self::findLiterals($css, ['--token']));

	}

	public function testTokens(): void {

		$css = <<<'CSS'
			:root { --a: white; color: var(--c); }
			@media (min-width: 992px) { .b { --a: black; --b: white; } }
			/* :root { --d: white; } */
			CSS;

		$this->assertEquals(['--a', '--b'], self::getSocleTokens($css));

	}

	public function testLiteral(): void {

		$this->assertRatchet(self::RULE, self::DECLARED, 'un blanc ou un noir écrit en dur reste clair ou foncé quand un gabarit assombrit la page. Lire le jeton du rôle : var(--background-surface) pour un fond blanc et pour le blanc d\'un color-mix(), var(--solid-ink) pour une encre blanche sur un aplat, var(--ink-contrast) pour le noir d\'un color-mix(). Une feuille de framework/ garde son repli, var(--background-surface, white). Un repli compte quand reboot.css ne pose pas son jeton : var(--mon-jeton, var(--solid-ink)). Un blanc qui doit le rester, comme le papier d\'un PDF, la plaque d\'un logo ou le fond d\'un code à scanner, se déclare avec sa raison sur la ligne de sa feuille');

	}

}
?>
