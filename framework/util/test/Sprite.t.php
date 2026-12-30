<?php
namespace util;

/**
 * L'adresse du sprite des icônes, écrite par le serveur et par `Lime.Asset` (`lime.js`) dans la même page. Deux adresses
 * différentes feraient charger le sprite deux fois, et laisseraient vides, dans la caisse sans réseau, les icônes dont
 * l'adresse n'est pas celle que son service worker garde.
 *
 * Et la relance d'un sprite que le navigateur a raté (`Lime.Asset.checkSprite()`), qui change l'adresse des icônes déjà
 * posées et de celles qui arrivent ensuite. Que Firefox recharge bien le fichier à cette nouvelle adresse se juge dans
 * Firefox.
 *
 * Lancement : dev/test package=util file=Sprite
 */
class SpriteTest extends \Test {

	/** Un autre sprite du produit, que la relance ne touche pas. */
	const PLANT = '/static/crop/plant/image/plants.svg?00000000#tomate';

	public function testScriptAsksTheAddressOfTheServer(): void {

		$result = $this->runBrowser('
			emit({href: context.Lime.Asset.icon("trash").match(/<use xlink:href="([^"]+)"/)[1]});
		');

		$this->assertEquals(['href' => $this->getHref('trash')], $result, 'une icône posée par un script demande le sprite à l\'adresse de celles du serveur');

	}

	/** Une empreinte écrite à la main resterait la même le jour où le fichier reçoit un glyphe. */
	public function testAddressFollowsTheContent(): void {

		[$file, $version] = explode('?', \Asset::getSpritePath());

		$this->assertEquals(hash('crc32b', file_get_contents(\Package::getPath('util').'/static/lib/'.basename($file))), $version);

	}

	public function testRetryReachesEveryIcon(): void {

		$result = $this->runBrowser('
			page.push(use('.json_encode($this->getHref('trash')).'), use('.json_encode(self::PLANT).', true));
			// Cachée, donc pas mesurée : seule l\'icône ratée décide de la relance
			page[1].parentNode.getClientRects = () => [];

			context.Lime.Asset.checkSprite();
			const first = page.map(getHref);

			context.Lime.Asset.checkSprite();
			const early = page.map(getHref);

			clock.now += 10001;
			context.Lime.Asset.checkSprite();

			emit({first: first, early: early, second: page.map(getHref), icon: context.Lime.Asset.icon("plus").match(/<use xlink:href="([^"]+)"/)[1]});
		');

		$sprite = explode('#', $this->getHref('trash'))[0];

		$this->assertEquals([
			'first' => [$sprite.'&r=1#trash', self::PLANT],
			'early' => [$sprite.'&r=1#trash', self::PLANT],
			'second' => [$sprite.'&r=2#trash', self::PLANT],
			'icon' => $sprite.'&r=2#plus',
		], $result, 'une relance donne au sprite une adresse neuve, version gardée, aux icônes posées et à venir ; elle attend dix secondes avant la suivante');

	}

	/** Un onglet ouvert avant une mise en production qui a changé le sprite reçoit ensuite des icônes sous une autre version. */
	public function testRetryKeepsTheVersionOfALaterAnswer(): void {

		$sprite = explode('#', $this->getHref('trash'))[0];
		$spriteLater = explode('?', $sprite)[0].'?00000000';

		$result = $this->runBrowser('
			page.push(use('.json_encode($this->getHref('trash')).'));
			context.Lime.Asset.checkSprite();

			inject(use('.json_encode($this->getHref('plus')).'));
			inject(use('.json_encode($spriteLater.'#trash').'));

			emit(page.map(getHref));
		');

		$this->assertEquals([$sprite.'&r=1#trash', $sprite.'&r=1#plus', $spriteLater.'&r=1#trash'], $result, 'une icône arrivée après la relance la suit, sous sa propre version');

	}

	/** Le témoin : une seule icône dessinée dit que le sprite est chargé, et rien ne change. */
	public function testLoadedSpriteIsLeft(): void {

		$result = $this->runBrowser('
			page.push(use('.json_encode($this->getHref('nom-absent')).'), use('.json_encode($this->getHref('trash')).', true));
			context.Lime.Asset.checkSprite();
			emit(page.map(getHref));
		');

		$this->assertEquals([$this->getHref('nom-absent'), $this->getHref('trash')], $result);

	}

	/** L'adresse que `\Asset::icon()` écrit pour l'icône `$name`. */
	private function getHref(string $name): string {

		preg_match('/<use xlink:href="([^"]+)"/', \Asset::icon($name), $match);

		return html_entity_decode($match[1]);

	}

	/**
	 * Joue `$scenario` sous node avec la classe `Lime.Asset` de `lime.js` et le script que `\Asset::importHtml()` écrit dans
	 * la page. `page` liste les icônes du document, `use(<adresse>, <dessinée>)` en fait une, `inject()` en ajoute une comme
	 * le fait une réponse ajax, et `clock.now` est l'heure.
	 */
	private function runBrowser(string $scenario): array {

		$source = file_get_contents(LIME_DIRECTORY.'/framework/util/static/js/lime.js');

		if($this->assertDecorPresent(preg_match('/^Lime\.Asset = class \{.*?^\};/ms', $source, $class) === 1, 'lime.js déclare Lime.Asset') === FALSE) {
			return [];
		}

		// Ce que des tests joués avant celui-ci ont demandé ne part pas dans cette page
		\Asset::getJs();
		\Asset::getCss();

		preg_match_all('#<script[^>]*>([^<]+)</script>#', \Asset::importHtml(), $scripts);

		return $this->evalNode('
			const vm = require("vm");

			const page = [];
			const clock = {now: 0};
			let observe = null;
			let observed = false;

			class Use {

				nodeType = 1;
				parentNode = {getClientRects: () => [{}]};
				attributes = new Map();

				constructor(href, drawn) {
					// La recherche et la pastille de notification posent les deux, et le navigateur suit `href`
					this.setAttributeNS("http://www.w3.org/1999/xlink", "href", href);
					this.setAttributeNS(null, "href", href);
					this.drawn = drawn;
				}

				getAttributeNS(namespace, name) {
					return this.attributes.get(namespace +" "+ name) ?? null;
				}

				setAttributeNS(namespace, name, value) {
					this.attributes.set(namespace +" "+ name, value);
				}

				getBBox() {
					return this.drawn ? {width: 16, height: 16} : {width: 0, height: 0};
				}

				matches(selector) {

					const match = selector.match(/^use\[\*\|href\^="([^"]+)"\]$/);

					if(match === null) {
						throw new Error("Unexpected selector "+ selector);
					}

					return [...this.attributes.values()].some(value => value.startsWith(match[1]));

				}

				querySelectorAll() {
					return [];
				}

			}

			const context = vm.createContext({
				Ajax: {Asset: {}},
				Lime: {},
				Node: {ELEMENT_NODE: 1},
				navigator: {onLine: true},
				performance: {now: () => clock.now},
				document: {
					readyState: "complete",
					visibilityState: "visible",
					documentElement: {
						matches: () => false,
						querySelectorAll: selector => page.filter(node => node.matches(selector))
					}
				},
				qsa: () => page,
				MutationObserver: class {
					constructor(callback) {
						observe = callback;
					}
					observe(target, options) {
						// Une réponse ajax pose ses icônes au fond de la page, jamais juste sous le document
						observed = (options.childList && options.subtree);
					}
				}
			});

			vm.runInContext('.json_encode($class[0]).', context);
			'.json_encode($scripts[1]).'.forEach(script => vm.runInContext(script, context));

			const use = (href, drawn = false) => new Use(href, drawn);

			const inject = node => {
				page.push(node);
				if(observed) {
					observe([{addedNodes: [node]}]);
				}
			};

			const getHref = node => [...new Set(node.attributes.values())].join(" et ");

			const emit = value => process.stdout.write(JSON.stringify(value));

			'.$scenario.'
		') ?? [];

	}

}
?>
