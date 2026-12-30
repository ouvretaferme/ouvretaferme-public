<?php
namespace series;

/**
 * Les deux bandes que l'assolement fixe au bas de l'écran, la barre de pose et celle des blocs à l'arrière-plan : leur
 * hauteur s'écrit sur les éléments qui s'en écartent, jamais sur body. Une variable posée sur body est héritée par chaque
 * nœud du plan, et l'écrire recalcule le style de toute la page.
 *
 * `SeriesPlace.setBarHeight()` (place.js) joue dans node sur des nœuds factices, qui notent ce que le script leur écrit. Où
 * chaque élément se pose ensuite est l'affaire de place.css, et se juge dans Chrome.
 *
 * Lancement : dev/test package=series file=PlaceBars
 */
class PlaceBarsTest extends \Test {

	const POSE = ['--place-pose-height' => '40px'];
	const HIDDEN = ['--place-hidden-height' => '40px'];

	// Les éléments de place.css qui lisent une des deux hauteurs
	const READERS = ['body > footer', '#zone-container', '#zone-soil-bar', '#place-many', '#place-hidden-bar', '#place-jumpers'];

	public function testPoseBarOpensAndCloses(): void {

		$open = $this->play('SeriesPlace.buildPoseBar("1", "Carotte");');

		$this->assertHeights(self::POSE, $open, 'la barre de pose ouverte');

		$closed = $this->play('SeriesPlace.buildPoseBar("1", "Carotte"); SeriesPlace.paintPoseBar();');

		$this->assertHeights([], $closed, 'la barre de pose refermée');

	}

	public function testForeignBarCloses(): void {

		$closed = $this->play('show("#place-pose-bar[data-foreign]", SeriesPlace.buildPoseBar(null, "Traitement")); SeriesPlace.removeForeignBar();');

		$this->assertHeights([], $closed, 'la barre d\'une autre intervention refermée');

	}

	public function testHiddenBarOpensAndCloses(): void {

		$open = $this->play('SeriesHidden.blocks.add("1/2"); SeriesHidden.paintBar();');

		$this->assertHeights(self::HIDDEN, $open, 'la bande des blocs à l\'arrière-plan ouverte');

		$closed = $this->play('SeriesHidden.blocks.add("1/2"); SeriesHidden.paintBar(); SeriesHidden.blocks.clear(); SeriesHidden.paintBar();');

		$this->assertHeights([], $closed, 'la bande des blocs à l\'arrière-plan refermée');

	}

	public function testBarsAreIndependent(): void {

		$both = $this->play('SeriesHidden.blocks.add("1/2"); SeriesHidden.paintBar(); SeriesPlace.buildPoseBar("1", "Carotte");');

		$this->assertHeights(self::HIDDEN + self::POSE, $both, 'les deux bandes ouvertes');

		$left = $this->play('SeriesHidden.blocks.add("1/2"); SeriesHidden.paintBar(); SeriesPlace.buildPoseBar("1", "Carotte"); SeriesPlace.paintPoseBar();');

		$this->assertHeights(self::HIDDEN, $left, 'la barre de pose refermée, l\'autre bande restant');

	}

	public function testPlanLeft(): void {

		$left = $this->play('SeriesHidden.blocks.add("1/2"); SeriesHidden.paintBar(); SeriesPlace.buildPoseBar("1", "Carotte"); show("#zone-container", null); placeReadingArm();');

		$this->assertHeights([], $left, 'le plan quitté');

	}

	// Un saut vers une série et le compte d'une sélection naissent pendant qu'une bande est ouverte
	public function testElementsBornOverABar(): void {

		$result = $this->play('
			SeriesPlace.buildPoseBar("1", "Carotte");
			SeriesResize.getJumperCounts = () => ({up: 1, down: 0, left: 0, right: 0});
			SeriesResize.getJumperLabel = () => "Carotte";
			SeriesResize.getJumperTint = () => "red";
			SeriesResize.paintJumpers();
			SeriesResize.getBlocks = () => [];
			SeriesResize.selection = ["1", "2"];
			SeriesResize.paintSelection();
		');

		$this->assertEquals(self::POSE, $result['born']['place-jumpers'] ?? NULL, 'le saut vers une série naît au-dessus de la barre de pose');
		$this->assertEquals(self::POSE, $result['born']['place-many'] ?? NULL, 'le compte de la sélection naît au-dessus de la barre de pose');

	}

	private function assertHeights(array $heights, array $result, string $when): void {

		$this->assertEquals('', $result['error'] ?? 'node ne rend rien', $when.' : le script joue');
		$this->assertEquals([], $result['body'] ?? NULL, $when.' : rien ne s\'écrit sur body');
		$this->assertEquals(array_fill_keys(self::READERS, $heights), $result['readers'] ?? NULL, $when.' : la hauteur sur chaque élément qui la lit');

	}

	/**
	 * Ce que porte body, chaque élément qui lit une hauteur et chaque nœud créé, une fois `$code` joué.
	 */
	private function play(string $code): array {

		return $this->evalNode('
			const vm = require("vm");
			const source = require("fs").readFileSync('.json_encode(LIME_DIRECTORY.'/crop/series/static/js/place.js').', "utf8");

			const created = [];
			const everWritten = [];

			class Fake {
				constructor(name) {
					this.name = name;
					this.written = {};
					this.dataset = {};
					this.classList = {add() {}, remove() {}, toggle() {}, contains: () => false};
					this.offsetHeight = 40;
					this.style = {
						setProperty: (property, value) => { this.written[property] = value; everWritten.push(this.name); },
						removeProperty: property => { delete this.written[property]; everWritten.push(this.name); },
					};
				}
				append() {}
				remove() {}
				closest() { return null; }
			}

			const target = {addEventListener() {}, removeEventListener() {}, delegateEventListener() {}};
			const nodes = Object.fromEntries('.json_encode(self::READERS).'.map(selector => [selector, new Fake(selector)]));
			const readers = {...nodes};
			const body = new Fake("body");

			// Les éléments lus par leur identifiant ne sont là que pour setBarHeight() : le reste du script les cherche un à un
			const single = {"#zone-container": nodes["#zone-container"]};

			const context = vm.createContext({
				window: {...target, innerWidth: 1200, innerHeight: 800, seriesPlaceLabels: {seriesUrl: "/serie/{id}"}, matchMedia: () => ({matches: false, addEventListener() {}})},
				document: {...target, body, createElement: () => {
					const node = new Fake("created");
					created.push(node);
					return node;
				}, querySelectorAll: () => []},
				qs: (selector, found) => {
					const node = single[selector] ?? null;
					if(node !== null && found !== undefined) {
						found(node);
					}
					return node;
				},
				qsa: (selector, found) => {
					const list = selector.split(", ").map(part => nodes[part]).filter(node => node !== undefined);
					if(found !== undefined) {
						list.forEach(found);
					}
					return list;
				},
				show: (selector, node) => { single[selector] = node; },
				Lime: {getZIndex: () => 1000, Asset: {icon: () => ""}, Dropdown: {isOpen: () => false, close() {}}},
				MutationObserver: class { observe() {} disconnect() {} },
				setTimeout, clearTimeout,
			});

			let error = "";

			try {
				vm.runInContext("String.prototype.encode = function() { return String(this); };", context);
				vm.runInContext(source +";"+ '.json_encode($code).', context);
			} catch(e) {
				error = String(e && e.stack || e);
			}

			process.stdout.write(JSON.stringify({
				error,
				body: everWritten.filter(name => name === "body"),
				readers: Object.fromEntries(Object.entries(readers).map(([selector, node]) => [selector, Object.keys(node.written).length === 0 ? [] : node.written])),
				born: Object.fromEntries(created.filter(node => node.id !== undefined).map(node => [node.id, node.written])),
			}));
		') ?? [];

	}

}
?>
