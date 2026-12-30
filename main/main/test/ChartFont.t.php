<?php
namespace main;

/**
 * La police des graphiques arrive parfois après leur tracé (`UtilChart.applyFont()`, `static/js/chart.js`). L'axe garde
 * alors la place que ses nombres prennent dans cette police, et non celle qu'ils prenaient dans la police de repli : ils
 * perdaient sinon leur signe ou leur premier chiffre.
 *
 * Les fichiers servis tournent sous node, avec la vraie bibliothèque. Seules les largeurs de texte sont posées : un signe
 * vaut 10 pixels dans DM Sans et 7 dans la police de repli, que le navigateur emploie aussi sous le nom de DM Sans tant
 * qu'elle manque, même si l'ordinateur a une police de ce nom.
 *
 * Lancement : dev/test package=main file=ChartFont
 */
class ChartFontTest extends \Test {

	public function testAxisKeepsRoomForItsNumbersWhenTheFontComesLate(): void {

		$expected = $this->run(TRUE)['before'] ?? [];
		$late = $this->run(FALSE);

		$this->assertTrue(($late['before']['axis'] ?? 0) < ($expected['axis'] ?? 0), 'témoin : dans la police de repli, plus étroite, l\'axe prend moins de place');
		$this->assertEquals($expected['axis'] ?? NULL, $late['after']['axis'] ?? NULL, 'la police arrivée, l\'axe a la place qu\'il aurait eue si elle avait été là');
		$this->assertEquals('"DM Sans", sans-serif', $late['after']['family'] ?? NULL, 'et ses nombres s\'écrivent dans la police du produit');

	}

	public function testFontInstalledOnTheComputerDoesNotHideTheMissingOne(): void {

		$expected = $this->run(TRUE)['before'] ?? [];
		$installed = $this->run(FALSE, installed: TRUE);

		$this->assertTrue(($installed['before']['axis'] ?? 0) < ($expected['axis'] ?? 0), 'témoin : l\'axe se trace d\'abord dans la police de repli, quand le navigateur répond que DM Sans est là');
		$this->assertEquals($expected['axis'] ?? NULL, $installed['after']['axis'] ?? NULL, 'celle de la page arrivée, l\'axe a la place qu\'il aurait eue si elle avait été là');
		$this->assertEquals([['none'], ['none']], $installed['updates'] ?? NULL, 'chaque graphique est repris une fois, sans animation');

	}

	public function testChartIsRedrawnOnceAndWithoutAnimation(): void {

		$late = $this->run(FALSE);

		$this->assertEquals([['none'], ['none']], $late['updates'] ?? NULL, 'chaque graphique tracé avant la police est repris une fois, sans animation');
		$this->assertEquals([], $late['detached'] ?? NULL, 'celui d\'un écran quitté depuis ne l\'est pas');

	}

	public function testNothingIsRedrawnWhenTheFontIsAlreadyThere(): void {

		$ready = $this->run(TRUE);

		$this->assertEquals([[], []], $ready['updates'] ?? NULL, 'la police déjà là, aucun graphique n\'est repris');
		$this->assertEquals(0, $ready['loads'] ?? NULL, 'et rien n\'est demandé au navigateur');

	}

	public function testChartStaysReadableWhenTheFontFails(): void {

		$failed = $this->run(FALSE, FALSE);

		$this->assertEquals('sans-serif', $failed['after']['family'] ?? NULL, 'une police qui ne se charge pas laisse le graphique dans celle de repli');
		$this->assertEquals($failed['before']['axis'] ?? NULL, $failed['after']['axis'] ?? FALSE, 'avec la place que ses nombres y prennent');

	}

	/**
	 * Trace trois graphiques par `createBar()`, dont un que la page retire, puis fait arriver la police, ou l'échec de son
	 * chargement quand `$arrives` vaut FALSE. `before` et `after` donnent la largeur de l'axe et la police du premier.
	 * `$installed` donne à l'ordinateur une police du même nom : `document.fonts.check()` répond alors vrai avant que
	 * celle de la page soit là, comme dans Chrome.
	 */
	private function run(bool $loaded, bool $arrives = TRUE, bool $installed = FALSE): array {

		$script = '
			const vm = require("node:vm");
			const { readFileSync } = require("node:fs");

			const directory = '.json_encode(LIME_DIRECTORY).';
			const Chart = require(directory + "/main/main/static/lib/chart-4.5.1.umd.min.js");

			const arrives = '.json_encode($arrives).';
			const installed = '.json_encode($installed).';
			let loaded = '.json_encode($loaded).';
			let loads = 0;
			let settle;

			const fonts = {
				check: () => loaded || installed,
				load: font => {
					loads++;
					return font.includes("DM Sans") ? new Promise((resolve, reject) => { settle = { resolve, reject }; }) : Promise.resolve([]);
				}
			};

			const getCanvas = () => {

				const state = {
					font: "",
					measureText: text => ({ width: text.length * (loaded && state.font.includes("DM Sans") ? 10 : 7) })
				};

				const canvas = { width: 600, height: 300, isConnected: true };
				canvas.getContext = () => new Proxy(state, { get: (target, name) => (name in target) ? target[name] : (name === "canvas" ? canvas : () => {}) });

				return canvas;

			};

			const context = {
				Chart,
				document: { body: {}, documentElement: { lang: "fr" }, fonts, addEventListener: () => {}, createElement: getCanvas },
				getComputedStyle: () => ({ getPropertyValue: () => "#123456" }),
				rem: () => 16,
				visibleThousands: text => text,
				console
			};

			const UtilChart = vm.runInNewContext(readFileSync(directory + "/main/main/static/js/chart.js", "utf8") + "\n;UtilChart", context);

			const canvases = [getCanvas(), getCanvas(), getCanvas()];
			canvases.forEach(canvas => UtilChart.createBar(canvas, "Résultat", [-1234567, 890123], ["mars", "avril"]));

			const charts = canvases.map(canvas => Object.values(Chart.instances).find(chart => chart.canvas === canvas));

			const updates = charts.map(chart => {
				const modes = [];
				const update = chart.update;
				chart.update = mode => { modes.push(mode ?? "default"); update.call(chart, mode); };
				return modes;
			});

			const read = () => ({ axis: charts[0].scales.y.width, family: Chart.defaults.font.family });
			const before = read();

			canvases[2].isConnected = false;

			// Au tour suivant : un chargement demandé pour une autre police a répondu avant que celle-ci arrive
			setTimeout(() => {

				if(arrives) {
					loaded = true;
					settle?.resolve([]);
				} else {
					settle?.reject(new Error("network"));
				}

				setTimeout(() => process.stdout.write(JSON.stringify({ before, after: read(), updates: updates.slice(0, 2), detached: updates[2], loads })), 0);

			}, 0);
		';

		return \scene\NodeTest::run($this, $script, 'ce test éprouve la police des graphiques');

	}

}
?>
