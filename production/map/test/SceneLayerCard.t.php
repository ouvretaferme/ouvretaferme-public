<?php
namespace map;

/**
 * La place des cartes du plan 3D, celle des calques et celle de la page publique : cachées avec la frise pendant la photo et le film,
 * telles qu'elles étaient à la sortie, et amenées à l'écran quand on les ouvre sous la scène d'un téléphone (`static/css/scene.css`,
 * `static/js/sceneLayer.js`, `static/js/scenePublic.js`).
 *
 * Ce que l'écran montre se lit dans la feuille du produit, appliquée au balisage de la frise et de la carte. La place à l'écran et
 * le défilement lui-même appartiennent au navigateur : le cas éprouve la demande qui lui est faite, et les marges qu'elle lit.
 *
 * Lancement : dev/test package=map file=SceneLayerCard
 */
class SceneLayerCardTest extends \Test {

	const DESKTOP = FALSE;
	const PHONE = TRUE;

	public function testThePhotoHidesTheCard(): void {

		foreach(['au bureau' => self::DESKTOP, 'au téléphone' => self::PHONE] as $screen => $phone) {

			$open = $this->getShown($phone, open: TRUE);

			$this->assertTrue($open['card'], $screen.', la carte ouverte se voit');
			$this->assertTrue($open['attribution'], $screen.', la source de l\'IGN aussi');
			$this->assertEquals($phone === FALSE, $open['week'], $screen.', la carte '.($phone ? 'prend la place de' : 'laisse').' la frise');

			$photo = ['card' => FALSE, 'attribution' => FALSE, 'week' => FALSE];

			$this->assertEquals($photo, $this->getShown($phone, open: TRUE, photo: TRUE), $screen.', la photo ne garde rien de la carte ouverte');
			$this->assertEquals($photo, $this->getShown($phone, open: FALSE, photo: TRUE), $screen.', ni de la frise quand elle est fermée');

		}

	}

	public function testThePhoneBringsTheOpenedCardToTheScreen(): void {

		$result = $this->evalNode('
			const { readFileSync } = require("node:fs");
			const vm = require("node:vm");

			class Node {
				constructor(...names) { this.names = new Set(names); this.dataset = {}; this.listeners = []; }
				get classList() {
					const { names } = this;
					return {
						contains: name => names.has(name), add: name => names.add(name), remove: name => names.delete(name),
						toggle: (name, on = names.has(name) === false) => { on ? names.add(name) : names.delete(name); return on; }
					};
				}
				get shown() { return this.names.has("hide") === false; }
				qs(selector) { return this.nodes?.[selector] ?? null; }
				qsa() { return []; }
				firstParent() { return this.container; }
				addEventListener(type, listener, { once = false } = {}) { this.listeners.push({ listener, once }); }
				replaceChildren() {}
				click() {
					const listeners = this.listeners;
					this.listeners = listeners.filter(({ once }) => once === false);
					listeners.forEach(({ listener }) => listener());
				}
			}

			const sources = '.json_encode(array_map(fn(string $file) => LIME_DIRECTORY.'/production/map/static/js/'.$file, ['sceneLayer.js', 'scenePublic.js'])).';

			// La scène, ses deux cartes fermées, et ce que la page a reçu l\'ordre de montrer, avec les cartes ouvertes à ce moment
			const open = (phone, page, manager = true) => {

				const container = new Node(), buttons = { layers: new Node(), share: new Node() }, cards = { layers: new Node("hide"), share: new Node("hide"), sheet: new Node("hide") };
				const shown = () => Object.keys(cards).filter(name => cards[name].shown), asked = [];

				const close = new Node(), watchers = [];
				close.addEventListener("click", () => cards.sheet.classList.add("hide"));
				cards.sheet.nodes = { "[data-scene-sheet-close]": close };
				cards.layers.nodes = { "[data-scene-layers-list]": new Node(), "[data-scene-layers-rows]": new Node() };
				Object.entries(cards).forEach(([name, card]) => card.scrollIntoView = options => asked.push([name, shown(), options]));

				container.nodes = {
					"[data-scene-layers]": buttons.layers, "[data-scene-layers-card]": cards.layers,
					"[data-scene-share]": buttons.share, "[data-scene-share-card]": cards.share, "[data-scene-sheet]": cards.sheet
				};

				if(manager === false) {
					delete container.nodes["[data-scene-share]"];
					delete container.nodes["[data-scene-share-card]"];
				}

				const { MapSceneLayer, MapScenePublic } = vm.runInNewContext(sources.map(source => readFileSync(source, "utf8")).join("\\n") + "\\n;({ MapSceneLayer, MapScenePublic })", {
					window: { matchMedia: query => ({ matches: { "not all and (min-width: 768px)": phone }[query] }) },
					document: page, localStorage: { getItem: () => null },
					MutationObserver: class { constructor(changed) { watchers.push(changed); } observe() {} }, ResizeObserver: class { observe() {} }
				});

				const layer = new MapSceneLayer({ plan: { layers: [] } });
				layer.attach({ container, changed: () => {}, removed: () => {} });

				// Le bouton Partager appelle la bascule par son attribut
				buttons.share.container = container;
				buttons.share.addEventListener("click", () => MapScenePublic.toggle(buttons.share));

				// Une planche choisie sur la scène montre sa fiche
				const choose = () => { cards.sheet.classList.remove("hide"); watchers.forEach(changed => changed()); };

				return { buttons, layer, choose, read: () => [shown(), asked.splice(0)] };

			};

			const play = (name, phone, page) => {
				const { buttons, read } = open(phone, page);
				buttons[name].click();
				const opened = read();
				buttons[name].click();
				return { opened, closed: read() };
			};

			const cards = Object.fromEntries(["layers", "share"].map(name => [name, {
				phone: play(name, true, { fullscreenElement: null }),
				iphone: play(name, true, {}),
				fullscreen: play(name, true, { fullscreenElement: {} }),
				desktop: play(name, false, { fullscreenElement: null })
			}]));

			const swapped = open(true, { fullscreenElement: null });
			swapped.buttons.layers.click();
			swapped.read();
			swapped.buttons.share.click();

			const bed = Object.fromEntries(["layers", "share"].map(name => {
				const { buttons, choose, read } = open(true, { fullscreenElement: null });
				choose();
				buttons[name].click();
				const opened = read();
				choose();
				return [name, { opened, chosen: read() }];
			}));

			// Un membre qui ne gère pas la structure : sa scène porte la seule carte des calques
			const member = open(true, { fullscreenElement: null }, false);
			member.buttons.layers.click();
			member.read();
			member.choose();

			const resumed = open(true, { fullscreenElement: null });
			resumed.layer.resume({ active: 0, open: true });

			process.stdout.write(JSON.stringify({ cards, swapped: swapped.read(), bed, member: member.read(), resumed: resumed.read() }));
		');

		foreach(['layers' => 'la carte des calques', 'share' => 'la carte de la page publique'] as $name => $card) {

			$shown = [[$name], [[$name, [$name], ['block' => 'nearest']]]];
			$screens = $result['cards'][$name];

			$this->assertEquals($shown, $screens['phone']['opened'], 'au téléphone, '.$card.' ouverte vient à l\'écran, au plus court');
			$this->assertEquals([[], []], $screens['phone']['closed'], $card.' : la fermer ne fait rien défiler');
			$this->assertEquals($shown, $screens['iphone']['opened'], $card.' : sur un iPhone aussi, qui ne connait pas le plein écran');
			$this->assertEquals([[$name], []], $screens['fullscreen']['opened'], $card.' : le plein écran ne change pas');
			$this->assertEquals([[$name], []], $screens['desktop']['opened'], $card.' : ni le bureau');
			$this->assertEquals($shown, $result['bed'][$name]['opened'], $card.' ouverte ferme la fiche d\'une planche, qui la couvrirait');
			$this->assertEquals([['sheet'], []], $result['bed'][$name]['chosen'], 'et la planche choisie ensuite ferme '.$card);

		}

		$this->assertEquals([['share'], [['share', ['share'], ['block' => 'nearest']]]], $result['swapped'], 'ouverte à la place des calques, la page publique vient à l\'écran une fois leur carte fermée');
		$this->assertEquals([['sheet'], []], $result['member'], 'sans la carte de la page publique, une planche se choisit de même');
		$this->assertEquals([['layers'], []], $result['resumed'], 'la scène remontée rouvre sa carte sans déplacer la page');

	}

	public function testTheSwitchBringsTheLongerCardToTheScreen(): void {

		foreach(['rendue par l\'interrupteur' => TRUE, 'rendue avec la page' => FALSE] as $how => $open) {
			$this->assertEquals($open ? 'MapSceneLayer.reveal(this)' : NULL, $this->getShareCard($open)->getAttribute('onrender'), 'la carte de la page publique '.$how);
		}

	}

	public function testThePhoneKeepsTheShareCardForAfterThePose(): void {

		$card = $this->getShareCard(TRUE);
		$scene = $card->parentElement;

		$this->assertEquals('block', $this->getValue($card, 'display', self::PHONE), 'hors de la pose, elle s\'ouvre');

		$scene->classList->add('map-scene-posing');

		$this->assertEquals('none', $this->getValue($card, 'display', self::PHONE), 'au téléphone, la feuille de la pose la couvrirait');
		$this->assertEquals(NULL, $this->getValue($card, 'display', self::DESKTOP), 'au bureau, elle a sa place');

	}

	public function testTheFixedBarsLeaveTheCardInView(): void {

		$document = $this->getPage(open: TRUE, photo: FALSE);
		$card = $document->querySelector('.map-scene-layers');

		$this->assertEquals('var(--mainSticky)', $this->getValue($card, 'scroll-margin-top', self::PHONE), 'sous la barre du haut, qu\'une longue liste de calques atteint');
		$this->assertTrue(str_contains($this->getValue($card, 'scroll-margin-bottom', self::PHONE) ?? '', 'var(--nav-structure)'), 'au-dessus de la barre du bas');

	}

	/** Ce que la feuille montre de la carte, de la source de l'IGN et de la frise. */
	private function getShown(bool $phone, bool $open, bool $photo = FALSE): array {

		$document = $this->getPage($open, $photo);
		$shown = [];

		foreach(['card' => '.map-scene-layers', 'attribution' => '.map-scene-attribution', 'week' => '.map-scene-timeline-week'] as $name => $selector) {

			$shown[$name] = TRUE;

			for($node = $document->querySelector($selector); $node instanceof \Dom\Element; $node = $node->parentElement) {
				if($node->classList->contains('hide') or $this->getValue($node, 'display', $phone) === 'none') {
					$shown[$name] = FALSE;
				}
			}

		}

		return $shown;

	}

	/** La scène, la frise et la carte du produit, la source de l'IGN affichée comme le fait la scène montée. */
	private function getPage(bool $open, bool $photo): \Dom\HTMLDocument {

		$eStructure = new \structure\Structure(['id' => \structure\FixtureLib::F1]);

		$html = '<!DOCTYPE html><body><div id="map-scene" class="'.($photo ? 'map-scene-photo' : '').'">';
			$html .= new SceneUi()->getTimeline(['relief' => [], 'landscape' => TRUE, 'season' => 2026], 24, 1, 53);
			$html .= new ScenePublicUi()->getLayers(new Configuration(['structure' => $eStructure, 'sceneToken' => 'jeton']));
		$html .= '</div>';

		$document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
		$document->querySelector('.map-scene-attribution')->classList->remove('hide');
		$document->querySelector('.map-scene-layers')->classList->toggle('hide', $open === FALSE);

		return $document;

	}

	/** La carte de la page publique, fermée au public, sur la scène de qui gère la structure. */
	private function getShareCard(bool $open): \Dom\Element {

		$e = new class(['id' => 1, 'structure' => new \structure\Structure(['id' => \structure\FixtureLib::F1]), 'sceneToken' => NULL]) extends Configuration {

			public function canWrite(): bool {
				return TRUE;
			}

		};

		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body><div id="map-scene">'.new ScenePublicUi()->getShare($e, open: $open).'</div>', LIBXML_NOERROR)
			->querySelector('.map-scene-share');

	}

	/** La valeur que la feuille de la scène donne à une propriété : la règle la plus précise, la dernière à égalité. */
	private function getValue(\Dom\Element $node, string $property, bool $phone): ?string {

		static $rules = \dev\CssLib::parseRules(file_get_contents(LIME_DIRECTORY.'/production/map/static/css/scene.css'));

		$medias = $phone ? ['', '@media not all and (min-width: 768px)', '@media not all and (min-width: 576px)'] : ['', '@media (min-width: 768px)'];
		$value = NULL;
		$best = [0, 0, 0];

		foreach($rules as ['selectors' => $selectors, 'media' => $media, 'declarations' => $declarations]) {

			if(in_array($media, $medias, TRUE) === FALSE) {
				continue;
			}

			foreach($declarations as [$name, $declared]) {

				if($name !== $property) {
					continue;
				}

				foreach($selectors as $selector) {
					if(str_contains($selector, '::') === FALSE and $node->matches($selector) and $this->getWeight($selector) >= $best) {
						$best = $this->getWeight($selector);
						$value = $declared;
					}
				}

			}

		}

		return $value;

	}

	/** Le poids d'un sélecteur de la scène, qui n'emploie ni `:where()` ni liste de poids inégaux : identifiants, classes, éléments. */
	private function getWeight(string $selector): array {

		return [
			preg_match_all('/#[\w-]+/', $selector),
			preg_match_all('/\.[\w-]+|\[[^\]]*\]|:(?!not|is|has)[\w-]+/', $selector),
			preg_match_all('/(?<![\w.#:\[-])[a-z][\w-]*/', $selector)
		];

	}

}
?>
