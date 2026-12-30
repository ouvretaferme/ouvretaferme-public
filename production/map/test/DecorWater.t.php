<?php
namespace map;

/**
 * L'eau que l'utilisateur pose ou trace, une mare ou un cours d'eau (`static/js/sceneDecor.js`, `MapSceneDecor.WATER`) : l'heure qui la
 * fait bouger, l'ombre qu'elle reçoit, et le tirage que son nuanceur partage avec le pré (`static/js/scene.js`, `MapScene.HASH`).
 *
 * Éprouvé sous node, qui ne compile aucun nuanceur : ces tests en lisent le texte et ce qu'il reçoit, le rendu se juge à l'écran. Aucune
 * écriture, aucune base ouverte.
 *
 * Lancement : dev/test package=map file=DecorWater
 */
class DecorWaterTest extends \Test {

	/**
	 * L'eau et le vent ont une seule horloge : ils avancent ensemble, et le réglage « moins d'animations » les arrête tous les deux.
	 */
	public function testTheWaterRunsWithTheWind(): void {

		$result = $this->run('
			const seen = still => {
				const scene = Object.assign(Object.create(MapScene.prototype), { still, wind: { value: null }, decor });
				return [4000, 7000].map(time => { scene.blow(time); return [scene.wind.value, shade(decor.material).uniforms.waterTime?.value ?? null]; });
			};
			emit({ runs: seen(false), still: seen(true), pace: MapScene.WIND_PACE });
		');

		$pace = $result['pace'] ?? 0;
		$this->assertTrue($pace > 0, 'le vent souffle');
		$this->assertEquals([[4 * $pace, 4], [7 * $pace, 7]], $result['runs'] ?? NULL, 'le vent et l\'eau avancent de la même durée');
		$this->assertEquals([[0, 0], [0, 0]], $result['still'] ?? NULL, 'et s\'arrêtent ensemble avec moins d\'animations');

	}

	/**
	 * L'ombre d'une arche faisait une plaque bleu nuit sur l'eau. Elle y est plus légère, et entière partout ailleurs.
	 */
	public function testAShadowIsLighterOnTheWater(): void {

		$result = $this->run('
			const { SEASON_WATER, SEASON_BANK, SEASON_LEAF } = MapSceneDecor;
			// Ce que la matière garde de l\'ombre portée, d\'après la sorte de sommet que lit son nuanceur
			const [, share] = shade(decor.material).fragmentShader.match(/directionalLightShadow\.shadowIntensity \* (\(\(.*? : 1\.\))/) ?? [];
			const kept = kind => new Function("vSeason", "abs", "return " + share)({ x: kind }, Math.abs);
			emit({ water: kept(SEASON_WATER), rest: [SEASON_BANK, SEASON_LEAF, 0].map(kept) });
		');

		$this->assertEquals(.45, $result['water'] ?? NULL, 'l\'eau prend moins de la moitié de l\'ombre');
		$this->assertEquals([1, 1, 1], $result['rest'] ?? NULL, 'sa berge, une feuille et le reste du décor la prennent entière');

	}

	/**
	 * Le pré et l'eau tirent leurs cases par le même hachage. Un nom qui n'est écrit que d'un côté laisse un nuanceur sans programme, et
	 * ce qu'il peint disparait.
	 */
	public function testEveryShaderDefinesTheHashItCalls(): void {

		$result = $this->run('
			const ground = new THREE.MeshToonMaterial();
			MapScene.meadowTexture(ground, {});
			emit([ground, decor.material].map(material => {
				const text = shade(material).fragmentShader, called = [...new Set(text.match(/\b\w*Hash(?=\()/g))];
				return { called, missing: called.filter(name => new RegExp("\\\\bfloat " + name + "\\\\(vec2 p\\\\) \\\\{").test(text) === false) };
			}));
		');

		foreach(['du pré', 'du décor'] as $k => $name) {
			$this->assertTrue(count($result[$k]['called'] ?? []) > 0, 'le nuanceur '.$name.' tire ses cases');
			$this->assertEquals([], $result[$k]['missing'] ?? NULL, 'et porte chaque hachage qu\'il appelle');
		}

	}

	/**
	 * Lance un scénario sous node et rend ce qu'il émet. Le scénario dispose de `decor`, un décor vide, et de `shade(material)`, le
	 * nuanceur qu'une matière rend une fois compilée.
	 */
	private function run(string $scenario): array {

		$script = '
			const directory = '.json_encode(LIME_DIRECTORY).';
			const emit = value => process.stdout.write(JSON.stringify(value));

			// Les crochets de la cuisson font lire three en module ES, qu\'aucun package.json ne déclare tel
			require("node:module").register("file://" + directory + "/base/scene/bake/resolve.mjs");

			(async () => {
				const { readFileSync } = await import("node:fs");
				const vm = await import("node:vm");
				const THREE = await import("file://" + directory + "/base/scene/static/lib/three-0.170.0.module.min.js");

				const source = ["base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js", "production/map/static/js/sceneDecor.js"].map(file => readFileSync(directory + "/" + file, "utf8")).join("\n");
				const context = vm.createContext({ window: {}, document: { addEventListener: () => {} }, console });
				const { MapScene, MapSceneDecor } = vm.runInContext(source + "\n;({ MapScene, MapSceneDecor })", context);

				const decor = Object.assign(Object.create(MapSceneDecor.prototype), { THREE, elements: [], attached: false, calendar: MapSceneDecor.calendar(), material: new THREE.MeshToonMaterial(), depthMaterial: new THREE.MeshDepthMaterial() });
				decor.seasonize();

				const shade = material => {
					const { vertexShader, fragmentShader } = THREE.ShaderLib.toon, shader = { uniforms: {}, vertexShader, fragmentShader };
					material.onBeforeCompile(shader, null);
					return shader;
				};

				'.$scenario.'
			})();
		';

		return $this->evalNode($script) ?? [];

	}

}
