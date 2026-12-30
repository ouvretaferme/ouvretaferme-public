<?php
namespace overview;

/**
 * Les barres de « Ce qui est déjà amorti » (`AccountingAnalyze.createStackedBreakdown()`, `static/js/analyze.js`) gardent
 * leur hauteur quel que soit le nombre d'immobilisations : avec une seule, l'axe et la légende prenaient tout le cadre et
 * la barre n'avait plus que quelques pixels.
 *
 * Les fichiers servis tournent sous node, avec la vraie bibliothèque et un cadre dont le canvas suit la hauteur, comme
 * dans la page. Seules les largeurs de texte sont posées, 7 pixels par signe.
 *
 * Lancement : dev/test package=overview file=AnalysisBars
 */
class AnalysisBarsTest extends \Test {

	public function testABarKeepsItsHeightWhateverTheirNumber(): void {

		$bars = $this->run([1, 2, 6], [900, 300]);

		foreach($bars as $case => $bar) {
			$this->assertTrue($bar['height'] >= 30, $case.' : la barre a au moins 30 px, '.$bar['height'].' mesurés');
			$this->assertTrue($bar['bottom'] <= $bar['frame'], $case.' : l\'axe et la légende tiennent dans le cadre, '.$bar['bottom'].' px sur '.$bar['frame']);
		}

		$this->assertEquals(6, count($bars), 'contrôle du décor : chaque nombre à chaque largeur');

	}

	/**
	 * Le graphique de chaque nombre d'immobilisations à chaque largeur : la hauteur de sa première barre, le bas de sa
	 * légende et la hauteur de son cadre, en pixels.
	 */
	private function run(array $counts, array $widths): array {

		$script = '
			const vm = require("node:vm");
			const { readFileSync } = require("node:fs");

			const directory = '.json_encode(LIME_DIRECTORY).';
			const Chart = require(directory + "/main/main/static/lib/chart-4.5.1.umd.min.js");

			const getFrameHeight = canvas => parseFloat(canvas.parentNode.style.height) * (canvas.parentNode.style.height.endsWith("rem") ? 16 : 1);

			// Hors du navigateur, la bibliothèque ne lit pas la taille du cadre
			Chart.platforms.BasePlatform.prototype.getMaximumSize = canvas => ({ width: canvas.width, height: getFrameHeight(canvas) });

			const getCanvas = width => {

				const frame = { style: { height: "288px" } };
				const canvas = { width, height: 150, isConnected: true, parentNode: frame, closest: () => frame };

				const state = { measureText: text => ({ width: text.length * 7 }) };
				canvas.getContext = () => new Proxy(state, { get: (target, name) => (name in target) ? target[name] : (name === "canvas" ? canvas : () => {}) });

				return canvas;

			};

			const context = {
				Chart,
				// Les largeurs ne dépendent pas ici de la police : DM Sans passe pour absente, et n\'arrive pas
				document: { body: {}, documentElement: { lang: "fr" }, fonts: { load: () => new Promise(() => {}) }, addEventListener: () => {}, createElement: () => getCanvas(0) },
				getComputedStyle: () => ({ getPropertyValue: () => "#123456" }),
				rem: () => 16,
				visibleThousands: text => text,
				Intl,
				console
			};

			const files = ["main/main/static/js/chart.js", "accounting/overview/static/js/analyze.js"];
			const AccountingAnalyze = vm.runInNewContext(files.map(file => readFileSync(directory + "/" + file, "utf8")).join("\n") + "\n;AccountingAnalyze", context);

			const result = {};

			for(const width of '.json_encode($widths).') {
				for(const count of '.json_encode($counts).') {

					const canvas = getCanvas(width);
					const labels = Array.from({ length: count }, (_, index) => "Matériel " + index);

					AccountingAnalyze.createStackedBreakdown(canvas, labels, "Valeur", "Amorti", labels.map(() => 12000), "#111111", "Reste", labels.map(() => 30000), "#222222");

					const chart = Object.values(Chart.instances).find(chart => chart.canvas === canvas);

					result[count + " à " + width + " px"] = {
						height: Math.round(chart.getDatasetMeta(0).data[0].height),
						bottom: Math.floor(chart.legend.bottom),
						frame: getFrameHeight(canvas)
					};

				}
			}

			process.stdout.write(JSON.stringify(result));
		';

		return \scene\NodeTest::run($this, $script, 'ce test éprouve la hauteur des barres');

	}

}
?>
