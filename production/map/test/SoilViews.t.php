<?php
namespace map;

/**
 * La rangée collante des onglets de l'assolement (`MapZone`, zone.js) : une parcelle ou un jardin choisi au menu s'arrête sous
 * elle, dans la page comme dans un panneau de placement, où le bandeau d'une parcelle colle dessous. Sa hauteur ne s'écrit sur
 * aucun ancêtre du plan : une variable posée sur la racine est héritée par chaque nœud, et l'écrire recalcule le style de toute
 * la page.
 *
 * Le script joue dans node sur des nœuds factices, qui notent ce qu'il leur écrit. Le défilement lui-même est celui du
 * navigateur et se juge dans Chrome.
 *
 * Lancement : dev/test package=map file=SoilViews
 */
class SoilViewsTest extends \Test {

	// En pixels, la position collée de la rangée de la page et sa hauteur, puis celles de la rangée du panneau
	const PAGE = [36, 100];
	const PANEL = [90, 52];

	// La hauteur du bandeau d'une parcelle, dans le panneau d'une intervention
	const BANNER = 45;

	public function testTargetStopsUnderTheRow(): void {

		$this->assertEquals('calc(136px + var(--space-xs))', $this->play('MapZone.reveal(target(null), "start")')['margin'] ?? NULL, 'dans la page, la cible s\'arrête sous la rangée des onglets : 36 + 100');
		$this->assertEquals('calc(142px + var(--space-xs))', $this->play('MapZone.reveal(target(panel), "start")')['margin'] ?? NULL, 'dans un panneau, elle s\'arrête sous la rangée du panneau, et non sous celle de la page qu\'il recouvre : 90 + 52');

	}

	public function testPanelRowSticksUnderItsHeader(): void {

		$result = $this->play('MapZone.measureSoilViews()');

		$this->assertEquals(['--soil-views-top' => self::PANEL[0].'px'], $result['row'] ?? NULL, 'la rangée du panneau colle sous l\'en-tête, dont elle reçoit la hauteur');

	}

	public function testZoneBannerSticksUnderTheRow(): void {

		$result = $this->play('MapZone.measureSoilViews()');

		$this->assertEquals(['--soil-views-height' => self::PANEL[1].'px'], $result['banner'] ?? NULL, 'le bandeau de la parcelle reçoit la hauteur des onglets, sous lesquels il colle');

	}

	public function testGardenStopsUnderTheZoneBanner(): void {

		$this->assertEquals('calc(187px + var(--space-xs))', $this->play('MapZone.reveal(target(panel, zone), "start")')['margin'] ?? NULL, 'un jardin s\'arrête sous le bandeau de sa parcelle, collé sous les onglets : 90 + 52 + 45');
		$this->assertEquals('calc(142px + var(--space-xs))', $this->play('MapZone.reveal(target(panel, zone, true), "start")')['margin'] ?? NULL, 'la parcelle, qui porte son bandeau, s\'arrête sous les onglets : 90 + 52');

	}

	public function testNothingIsWrittenAboveThePlan(): void {

		foreach([
			'MapZone.measureSoilViews()' => 'la mesure des onglets',
			'MapZone.reveal(target(null), "start")' => 'le choix d\'une parcelle dans la page',
			'MapZone.reveal(target(panel), "start")' => 'le choix d\'une parcelle dans le panneau',
		] as $code => $gesture) {

			$result = $this->play($code);

			$this->assertEquals([[], []], [$result['root'] ?? NULL, $result['panel'] ?? NULL], $gesture.' n\'écrit ni sur la racine ni sur le panneau');

		}

	}

	/**
	 * Ce que le script écrit sur la racine, sur le panneau, sur la rangée et le bandeau du panneau, et en marge de la cible quand il joue
	 * `$code`, le chargement du fichier compris. Sur un échec de node, que `evalNode()` compte, il n'y a rien.
	 */
	private function play(string $code): array {

		return $this->evalNode('
			const vm = require("vm");
			const source = require("fs").readFileSync('.json_encode(LIME_DIRECTORY.'/production/map/static/js/zone.js').', "utf8");

			const style = () => {
				const written = {};
				return {written: written, setProperty: (name, value) => { written[name] = value; }};
			};

			const getRow = ([top, height]) => ({offsetHeight: height, getBoundingClientRect: () => ({height: height}), top: top +"px", style: style(), firstParent: () => panel});

			const pageRow = getRow('.json_encode(self::PAGE).');
			const panelRow = getRow('.json_encode(self::PANEL).');

			// `qs()` du cadriciel rend le nœud, et le passe à la fonction reçue quand il existe
			const getScope = nodes => (selector, found) => {
				const node = nodes[selector] ?? null;
				if(node !== null && found !== undefined) {
					found(node);
				}
				return node;
			};

			const banner = {offsetHeight: '.self::BANNER.', style: style()};
			const zone = {qs: getScope({".place-zone-bar": banner})};

			const panel = {
				qsa: (selector, each) => (selector === ".place-zone-bar") ? each(banner) : null,
				style: style(),
				dataset: {},
				addEventListener() {},
				getBoundingClientRect: () => ({top: 0}),
				qs: getScope({".soil-views": panelRow, ".panel-header": {offsetHeight: '.self::PANEL[0].'}}),
			};

			const main = {qs: getScope({".soil-views": pageRow})};
			const root = {style: style(), clientWidth: 1000};

			let shown = null;

			const target = (parent, zone = null, isZone = false) => shown = {
				style: {},
				closest: selector => ({".panel": parent, ".zone-wrapper": zone})[selector] ?? null,
				contains: () => isZone,
				getBoundingClientRect: () => ({top: 2000, bottom: 2100, left: 0, right: 500, width: 500, height: 100}),
				scrollIntoView() {},
			};

			const context = vm.createContext({
				document: {documentElement: root, addEventListener() {}, delegateEventListener() {}},
				isTouch: () => false,
				getComputedStyle: node => ({top: node.top, scrollMarginTop: "0px"}),
				qs: getScope({main: main, "main .soil-views": pageRow}),
				qsa: (selector, each) => (selector === ".panel .soil-views") ? each(panelRow) : null,
				panel,
				target,
				zone,
			});

			context.window = {innerHeight: 700, addEventListener() {}, getComputedStyle: context.getComputedStyle};

			vm.runInContext(source +";"+ '.json_encode($code).', context);

			process.stdout.write(JSON.stringify({
				root: Object.keys(root.style.written),
				panel: Object.keys(panel.style.written),
				row: panelRow.style.written,
				banner: banner.style.written,
				margin: shown?.style.scrollMarginTop ?? null,
			}));
		') ?? [];

	}

}
