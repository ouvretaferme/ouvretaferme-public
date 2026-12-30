<?php
namespace map;

/**
 * La bascule du relief dans la scène (`static/js/scene.js`, `MapScene::toggleRelief()` et `MapScene::restart()`), éprouvée
 * sous node telle que le navigateur charge le fichier : éteindre ou rallumer le relief remonte la scène sans quitter l'écran où
 * elle était. Le jour choisi reste, le décor vient d'une scène relue après les écritures de la séance, relue encore quand un
 * geste en écrit une pendant la lecture, la scène neuve reçoit ce que celle d'avant lui laisse à reprendre, et envoie les retraits
 * de la pose quand elle se ferme avant de les avoir repris. Le conteneur, élément du plein écran, n'est pas remplacé. La lecture du paysage,
 * à chaque ouverture, ne retient aucun de ces envois.
 *
 * Le document, la requête et le conteneur sont des doublures écrites dans le scénario : aucune base, aucun appel.
 *
 * Lancement : dev/test package=map file=ReliefToggle
 */
class ReliefToggleTest extends \Test {

	public function testTheSceneComesBackOnTheSameScreen(): void {

		$result = $this->run();

		$restart = $result['restart'];

		$this->assertTrue($restart['sameContainer'], 'le conteneur reste, et avec lui le plein écran');
		$this->assertTrue($restart['closed'], 'la scène d\'avant se ferme');
		$this->assertEquals(156, $restart['day'], 'le jour choisi passe sur le curseur neuf');
		$this->assertEquals([9], $restart['decor'], 'la scène montée est celle relue');
		$this->assertTrue($restart['childrenFresh'], 'les nœuds de la page repartent de ceux qu\'elle a rendus');
		$this->assertEquals('10', $restart['pristineDay'], 'le conteneur d\'origine n\'est pas touché');
		$this->assertEquals(1, $restart['rendered'], 'la scène se remonte une fois');
		$this->assertEquals(['zone' => 4], $restart['resumed'], 'la scène neuve trouve ce qu\'elle reprend de celle d\'avant en se montant');

		$toggle = $result['toggle'];

		$this->assertEquals('/map/scene:get?id='.\structure\FixtureLib::F11.'&season=2026', $toggle['url'], 'la scène se relit au serveur, pour sa structure et sa saison');
		$this->assertTrue($toggle['afterWrites'], 'derrière les écritures du décor encore en file');
		$this->assertEquals([[7], 164, [['fiche' => 'page']], ['structure' => \structure\FixtureLib::F11, 'zone' => 4]], $toggle['restarted'], 'remontée sur la scène relue, au jour montré à son retour, avec l\'équipe de la page et ce que la scène d\'avant laisse à reprendre');
		$this->assertEquals([TRUE], $toggle['remembered'], 'le choix se retient');

		$this->assertEquals(['reads' => [FALSE, TRUE], 'restarted' => 1], $result['meanwhile'], 'un geste joué pendant la lecture la fait refaire derrière son écriture, puis la scène se remonte une fois');

		$this->assertEquals([[], []], $result['failed'], 'un échec ne retient ni ne remonte rien');
		$this->assertEquals([[], []], $result['photographed'], 'le mode photo ouvert entre-temps garde sa scène et sa barre');
		$this->assertEquals([[], []], $result['closedMeanwhile'], 'une scène fermée pendant la lecture ne remonte rien');

		$this->assertTrue($result['fullscreenReleased'], 'la fermeture retire l\'écouteur du plein écran du conteneur qui reste');
		$this->assertEquals([['/map/decor:doDelete', ['structure' => \structure\FixtureLib::F11, 'id' => 12]], ['/map/decor:doDelete', ['structure' => \structure\FixtureLib::F11, 'id' => 13]]], $result['sentOnClose'], 'une scène fermée avant d\'avoir repris la pose envoie ses retraits l\'un derrière l\'autre, une seule fois, et seulement ceux d\'une pose');

	}

	/**
	 * Une page sans la pose du décor (/series-3d, /plan-3d pour qui ne gère pas la structure) porte la ligne Relief de la carte des
	 * calques : son décor est monté sans feuille de pose, donc sans `bind()`, et la bascule se relit derrière une file vide.
	 */
	public function testTheSceneWithoutPoseTogglesTheRelief(): void {

		$script = '
			const directory = '.json_encode(LIME_DIRECTORY).';

			// Les crochets de la cuisson font lire three en module ES, qu\'aucun package.json ne déclare tel
			require("node:module").register("file://" + directory + "/base/scene/bake/resolve.mjs");

			(async () => {

				const { readFileSync } = await import("node:fs");
				const vm = await import("node:vm");
				const THREE = await import("file://" + directory + "/base/scene/static/lib/three-0.170.0.module.min.js");
				const addons = await import("file://" + directory + "/base/scene/static/lib/three-0.170.0.BufferGeometryUtils.js");

				const urls = [];
				const Ajax = { Query: class {
					method() { return this; }
					url(url) { this.address = url; return this; }
					fetch() { urls.push(this.address); return Promise.resolve({ scene: { decor: [{ id: 5 }] } }); }
				} };

				const source = ["base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js", "production/map/static/js/sceneLayer.js", "production/map/static/js/sceneDecor.js"].map(file => readFileSync(directory + "/" + file, "utf8")).join("\n");
				const { MapScene, MapSceneRelief, MapSceneDecor } = vm.runInContext(source + "\n;({ MapScene, MapSceneRelief, MapSceneDecor })", vm.createContext({ window: {}, document: { addEventListener: () => {} }, console, clearTimeout, Ajax }));

				const restarted = [];
				const remembered = [];
				MapScene.pristine = { cloneNode: () => ({ dataset: {} }) };
				MapScene.restart = ({ dataset }, day) => restarted.push([JSON.parse(dataset.scene).decor.map(row => row.id), day]);
				MapSceneRelief.remember = (node, shown) => remembered.push(shown);

				const scene = Object.create(MapScene.prototype);
				Object.assign(scene, { container: {}, closed: false, week: 12, day: 4, suspend: () => ({}) });

				// Le décor tel que MapSceneField le monte, sans feuille de pose : attach() n\'appelle pas bind()
				scene.decor = new MapSceneDecor({
					socle: { THREE, addons, figure: null, baked: null },
					plan: { center: [0, 0], terrain: { grass: "meadow", soil: "brown" }, zones: [], decor: [], layers: [] },
					geometry: { beds: [], plots: new Map(), zones: new Map(), project: ([x, n]) => ({ x, n }), height: () => 0, relief: null },
					parent: new THREE.Group(),
					gradientMap: null,
					diameterLabel: null,
					changed: () => {},
					walked: () => {}
				});

				await scene.toggleRelief({ structure: '.\structure\FixtureLib::F11.', season: 2026, team: [] }, false);

				process.stdout.write(JSON.stringify({ urls, restarted, remembered }));

			})().catch(error => { process.stdout.write(JSON.stringify({ error: String(error.stack) })); });
		';

		$result = $this->node($script);

		$this->assertEquals(['/map/scene:get?id='.\structure\FixtureLib::F11.'&season=2026'], $result['urls'], 'la scène se relit au serveur, sans écriture du décor à attendre');
		$this->assertEquals([[[5], 81]], $result['restarted'], 'puis se remonte sur la scène relue, au jour montré');
		$this->assertEquals([FALSE], $result['remembered'], 'le relief éteint se retient');

	}

	/**
	 * Le paysage se lit à chaque ouverture, plusieurs secondes sur un réseau lent. Demandé sur le conteneur de la scène, il le verrouillait :
	 * « Relief » ne répondait pas, sans un mot, les retraits de la pose se perdaient et les boutons d'envoi se grisaient. Les requêtes sont celles
	 * du cadriciel (`ajax.js`).
	 */
	public function testEveryGestureAnswersWhileTheLandscapeIsRead(): void {

		$script = '
			const directory = '.json_encode(LIME_DIRECTORY).';
			const { readFileSync } = require("node:fs");
			const vm = require("node:vm");

			(async () => {

				const read = name => readFileSync(directory + "/" + name, "utf8");
				const files = ["framework/util/static/js/ajax.js", "base/scene/static/js/loader.js", "base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", ...["scene", "sceneLayer", "sceneDecor", "sceneLandscape"].map(name => "production/map/static/js/" + name + ".js")];
				const source = files.map(read).join("\n") + "\n;({ Ajax, MapScene, MapSceneDecor, MapSceneLandscape, MapSceneRelief, SceneLoader })";

				// Une page et sa scène. `sent` garde les adresses qui partent, `told` les messages montrés, et `answer()` répond à celles qui attendent
				const open = () => {

					const sent = [], told = [], waiting = [], calls = { restarted: 0, remembered: [] };
					const fetch = url => { sent.push(url); return new Promise((resolve, reject) => waiting.push({ resolve, reject })); };
					const alert = new Proxy({}, { get: (target, name) => (...given) => { if(name.startsWith("show")) told.push(name); } });
					const context = vm.createContext({
						window: { addEventListener() {}, location: { origin: "https://www.dev", href: "https://www.dev/" } },
						document: { body: { dataset: { ajaxFailure: "panne" } }, delegateEventListener() {}, addEventListener() {}, dispatchEvent() {} },
						localStorage: { getItem: () => null, setItem() {}, removeItem() {} },
						Lime: { Escape: { closers: [] }, Alert: alert },
						CustomEvent: class {}, HTMLFormElement: class {}, Headers, URL, URLSearchParams, FormData, console, clearInterval, setTimeout: (act, delay) => setTimeout(act, delay).unref(), clearTimeout, fetch
					});
					const { MapScene, MapSceneLandscape, MapSceneRelief, SceneLoader } = vm.runInContext(source, context);
					SceneLoader.loadBake = () => Promise.resolve(null);
					MapScene.pristine = { cloneNode: () => ({ dataset: {} }) };
					MapScene.restart = () => { calls.restarted++; };
					MapSceneRelief.remember = (node, shown) => calls.remembered.push(shown);

					const attributes = new Map(), button = { disabled: false, setAttribute() { this.disabled = true; }, removeAttribute() { this.disabled = false; } };
					const container = {
						isConnected: true, dataset: {}, dispatchEvent() {}, removeEventListener() {},
						getAttribute: name => attributes.get(name) ?? null, hasAttribute: name => attributes.has(name), setAttribute: (name, value) => attributes.set(name, value),
						qs: () => ({ dataset: { url: "/map/scene:landscape", structure: "7", user: "1" } }),
						qsa: (selector, act) => [button].forEach(node => act(node))
					};
					const scene = Object.assign(new MapScene(container), { decor: { queue: Promise.resolve() }, week: 1, day: 1, suspend: () => ({}) });
					const wait = () => new Promise(resolve => setTimeout(resolve, 10));
					const answer = (json = { landscape: null, scene: { decor: [] } }) => {
						waiting.splice(0).forEach(({ resolve, reject }) => (json === null) ? reject(new TypeError("Failed to fetch")) : resolve({ ok: true, status: 200, headers: { get: () => null }, text: () => Promise.resolve(JSON.stringify(json)) }));
						return wait();
					};

					return { sent, told, calls, button, scene, container, MapSceneLandscape, wait, answer };

				};
				const plan = { structure: 7, season: 2026, team: [] };

				const page = open();
				const reading = page.MapSceneLandscape.load(page.container);
				const blocked = page.button.disabled;
				page.scene.toggleRelief(plan, false);
				await page.wait();
				const during = [...page.sent];
				await page.answer();
				const relief = { blocked, during, ...page.calls, landscape: await reading };

				// Une scène remontée qui se ferme avant d\'avoir repris la pose
				const left = open();
				left.MapSceneLandscape.load(left.container);
				left.scene.resumed = { structure: 7, decor: { layers: null, session: { removals: [12] } } };
				left.scene.close();
				await left.wait();

				// Le paysage allumé pendant que le relief relit la scène
				const lit = open();
				lit.scene.toggleRelief(plan, false);
				await lit.wait();
				let thrown = null;
				try {
					lit.MapSceneLandscape.load(lit.container);
				} catch(error) {
					thrown = String(error);
				}

				// La lecture échoue, et le geste suivant la redemande
				const cut = open(), ask = () => cut.MapSceneLandscape.load(cut.container).then(() => "lu", () => "rejeté");
				const failed = ask();
				await cut.answer(null);
				const again = ask();
				await cut.answer();

				process.stdout.write(JSON.stringify({ relief, left: left.sent, lit: [lit.sent, thrown], cut: [await failed, cut.told], again: [await again, cut.sent] }));

			})().catch(error => { process.stdout.write(JSON.stringify({ error: String(error.stack ?? error) })); });
		';

		$result = $this->node($script);

		$landscape = '/map/scene:landscape';
		$scene = '/map/scene:get?id=7&season=2026';

		$this->assertFalse($result['relief']['blocked'], 'les boutons d\'envoi de la scène restent actifs');
		$this->assertEquals([$landscape, $scene], $result['relief']['during'], '« Relief » relit la scène sans attendre le paysage');
		$this->assertEquals([1, [FALSE], NULL], [$result['relief']['restarted'], $result['relief']['remembered'], $result['relief']['landscape']], 'la remonte, retient le choix, et le paysage finit de se lire');
		$this->assertEquals([$landscape, '/map/decor:doDelete'], $result['left'], 'une scène fermée pendant la lecture envoie les retraits de la pose');
		$this->assertEquals([[$scene, $landscape], NULL], $result['lit'], 'le paysage allumé pendant que le relief relit la scène se demande');
		$this->assertEquals(['rejeté', []], $result['cut'], 'une lecture en échec ne montre aucun message');
		$this->assertEquals(['lu', [$landscape, $landscape]], $result['again'], 'et se redemande au geste suivant');

	}

	/**
	 * Le paysage ne se demandait qu'une fois la scène montée, plusieurs secondes après l'ouverture de la page.
	 */
	public function testTheLandscapeIsAskedForWithThePage(): void {

		$script = '
			const directory = '.json_encode(LIME_DIRECTORY).';
			const { readFileSync } = require("node:fs");
			const vm = require("node:vm");

			(async () => {

				const files = ["framework/util/static/js/ajax.js", "base/scene/static/js/loader.js", "base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", ...["scene", "sceneLayer", "sceneDecor", "sceneLandscape"].map(name => "production/map/static/js/" + name + ".js")];
				const source = files.map(name => readFileSync(directory + "/" + name, "utf8")).join("\n") + "\n;({ MapScene, MapSceneLandscape, SceneCrew, SceneLoader })";

				// Une scène qui s\'ouvre et dont les modèles n\'arrivent jamais. `row` dit si la page a la ligne du paysage, `off` si l\'utilisateur l\'a éteint
				const open = async ({ row = true, off = false, fails = false } = {}) => {

					const sent = [], thrown = [];
					const context = vm.createContext({
						window: { addEventListener() {}, location: { origin: "https://www.dev", href: "https://www.dev/" } },
						document: { body: { dataset: { ajaxFailure: "panne" } }, delegateEventListener() {}, addEventListener() {}, dispatchEvent() {} },
						localStorage: { getItem: () => off ? "1" : null, setItem() {}, removeItem() {} },
						Lime: { Escape: { closers: [] }, Alert: new Proxy({}, { get: (target, name) => () => { thrown.push(name); } }) },
						CustomEvent: class {}, HTMLFormElement: class {}, Headers, URL, URLSearchParams, FormData, console, clearInterval, setTimeout: (act, delay) => setTimeout(act, delay).unref(), clearTimeout,
						fetch: url => { sent.push(url); return fails ? Promise.reject(new TypeError("Failed to fetch")) : new Promise(() => {}); }
					});
					const { MapScene, SceneCrew, SceneLoader } = vm.runInContext(source, context);
					Object.assign(SceneLoader, { loadBake: () => Promise.resolve(null), loadCrop: () => new Promise(() => {}), read: () => new Promise(() => {}) });
					SceneCrew.prepare = () => new Promise(() => {});

					const line = { dataset: { url: "/map/scene:landscape", structure: "7", user: "1" } }, others = { dataset: { texts: "{}" } };
					const container = {
						isConnected: true, dataset: { scene: "{}" }, dispatchEvent() {}, removeEventListener() {},
						qs(selector, act) {
							const node = (selector === "[data-scene-landscape]") ? (row ? line : null) : others;
							if(act === undefined) return node;
							if(node !== null) act(node);
						}
					};
					const missed = error => thrown.push(String(error));
					process.on("unhandledRejection", missed);
					new MapScene(container).open();
					await new Promise(resolve => setTimeout(resolve, 20));
					process.off("unhandledRejection", missed);

					return [sent, thrown];

				};

				process.stdout.write(JSON.stringify({ lit: await open(), off: await open({ off: true }), without: await open({ row: false }), failed: await open({ fails: true }) }));

			})().catch(error => { process.stdout.write(JSON.stringify({ error: String(error.stack ?? error) })); });
		';

		$result = $this->node($script);

		$this->assertEquals([['/map/scene:landscape'], []], $result['lit'], 'le paysage allumé se demande sans attendre les modèles de la scène');
		$this->assertEquals([[], []], $result['off'], 'un paysage éteint ne se demande pas');
		$this->assertEquals([[], []], $result['without'], 'ni celui d\'une structure qui n\'en a pas');
		$this->assertEquals([['/map/scene:landscape'], []], $result['failed'], 'une lecture en échec ne montre aucun message');

	}

	private function run(): array {

		$script = '
			const directory = '.json_encode(LIME_DIRECTORY).';
			const { readFileSync } = require("node:fs");
			const vm = require("node:vm");

			// Une doublure de nœud : ce que restart() et close() lisent du conteneur et de ses enfants
			class Node {
				constructor(attributes = {}, children = []) {
					this.attributes = attributes;
					this.children = children;
					this.dataset = {};
					this.value = attributes.value ?? null;
					this.listeners = [];
					this.rendered = 0;
				}
				get childNodes() { return [...this.children]; }
				cloneNode() { const clone = new Node({ ...this.attributes }, this.children.map(child => child.cloneNode())); clone.dataset = { ...this.dataset }; clone.value = this.value; return clone; }
				replaceChildren(...children) { this.children = children; }
				contains() { return false; }
				qs(selector) { return this.children.find(child => selector === "[" + Object.keys(child.attributes)[0] + "]") ?? null; }
				addEventListener(type, listener) { this.listeners.push([type, listener]); }
				removeEventListener(type, listener) { this.listeners = this.listeners.filter(([t, l]) => t !== type || l !== listener); }
				parseRender() { this.rendered++; this.resumedAtRender = MapScene.resumed; }
			}

			const calls = { urls: [], remembered: [], restarted: [], sent: [] };
			let respond = () => Promise.resolve({ scene: { decor: [{ id: 7 }] } });
			let onFetch = () => {};

			// Comme le cadriciel, une requête en cours verrouille son contexte, et une seconde y lève sans rendre de promesse
			const locked = new Set();

			const Ajax = { Query: class {
				constructor(context) { this.context = context; this.values = null; }
				method() { return this; }
				url(url) { this.address = url; return this; }
				body(values) { this.values = values; return this; }
				fetch() {
					if(locked.has(this.context)) {
						throw "LOCK_FAILED";
					}
					locked.add(this.context);
					if(this.values === null) {
						calls.urls.push([this.address, writes.done]);
						onFetch();
						return respond().finally(() => locked.delete(this.context));
					}
					calls.sent.push([this.address, this.values]);
					return new Promise(resolve => setTimeout(() => { locked.delete(this.context); resolve({}); }, 5));
				}
			} };

			const writes = { done: false };
			const document = { activeElement: null, addEventListener: () => {}, createElement: () => ({ getContext: () => new Proxy({}, { get: () => () => ({}) }) }) };
			const source = ["base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js"].map(file => readFileSync(directory + "/" + file, "utf8")).join("\n");
			const { MapScene, MapSceneRelief } = vm.runInContext(source + "\n;({ MapScene, MapSceneRelief })", vm.createContext({ window: {}, document, console, Ajax, clearInterval }));

			(async () => {

				// restart() : un conteneur ouvert, la page rendue au jour 10
				const page = () => new Node({}, [new Node({ "data-scene-day": true, value: "10" }), new Node({ "data-scene-directory": true })]);
				const container = page();
				const before = container.children;
				let closed = false;

				MapScene.pristine = page();
				MapScene.current = { container, close: () => { closed = true; } };
				const fresh = MapScene.pristine.cloneNode();
				fresh.dataset.scene = JSON.stringify({ decor: [{ id: 9 }] });
				MapScene.restart(fresh, 156, { zone: 4 });

				const restart = {
					sameContainer: MapScene.current === null && container.rendered === 1,
					closed,
					day: Number(container.qs("[data-scene-day]").value),
					decor: JSON.parse(container.dataset.scene).decor.map(row => row.id),
					childrenFresh: container.children.every(child => before.includes(child) === false),
					pristineDay: MapScene.pristine.qs("[data-scene-day]").value,
					rendered: container.rendered,
					resumed: container.resumedAtRender
				};

				// toggleRelief() : une écriture du décor encore en file quand on bascule
				const restartOriginal = MapScene.restart;
				const rememberOriginal = MapSceneRelief.remember;
				MapScene.restart = ({ dataset }, day, resumed) => {
					const scene = JSON.parse(dataset.scene);
					calls.restarted.push([scene.decor.map(row => row.id), day, scene.team, resumed]);
				};
				MapSceneRelief.remember = (node, shown) => calls.remembered.push(shown);

				const scene = new MapScene(new Node());
				scene.week = 23;
				scene.day = 3;
				scene.decor = { queue: new Promise(resolve => setTimeout(() => { writes.done = true; resolve(); }, 10)) };
				scene.suspend = () => ({ zone: 4 });

				const plan = { structure: '.\structure\FixtureLib::F11.', season: 2026, team: [{ fiche: "page" }] };

				// Le jour change pendant la lecture : la scène revient à celui que l\'on montre alors
				onFetch = () => { scene.week = 24; };
				await scene.toggleRelief(plan, true);
				onFetch = () => {};

				const toggle = { url: calls.urls[0][0], afterWrites: calls.urls[0][1], restarted: calls.restarted[0], remembered: calls.remembered };

				// Un geste joué pendant la lecture met une écriture en file : la lecture se refait derrière elle
				calls.urls = []; calls.restarted = []; calls.remembered = [];
				writes.done = false;
				onFetch = () => {
					onFetch = () => {};
					scene.decor.queue = new Promise(resolve => setTimeout(() => { writes.done = true; resolve(); }, 10));
				};
				await scene.toggleRelief(plan, true);
				const meanwhile = { reads: calls.urls.map(([, done]) => done), restarted: calls.restarted.length };

				// Un échec de la lecture
				calls.restarted = []; calls.remembered = [];
				respond = () => Promise.reject("");
				await scene.toggleRelief(plan, false);
				const failed = [calls.restarted, calls.remembered];

				// Le mode photo ouvert pendant la lecture
				calls.restarted = []; calls.remembered = [];
				respond = () => { scene.photo = true; return Promise.resolve({ scene: { decor: [] } }); };
				await scene.toggleRelief(plan, false);
				const photographed = [calls.restarted, calls.remembered];
				scene.photo = false;

				// Une navigation pendant la lecture
				respond = () => { scene.closed = true; return Promise.resolve({ scene: { decor: [] } }); };
				await scene.toggleRelief(plan, false);
				const closedMeanwhile = [calls.restarted, calls.remembered];

				MapScene.restart = restartOriginal;
				MapSceneRelief.remember = rememberOriginal;

				// close() : l écouteur du plein écran posé sur un conteneur qui survit à la scène
				const kept = new Node();
				const mounted = new MapScene(kept);
				mounted.onFullscreen = () => {};
				kept.addEventListener("fullscreenchange", mounted.onFullscreen);
				mounted.close();

				// close() d une scène remontée qui n a pas encore repris ce que celle d avant lui a laissé, en pose puis hors pose
				const pending = new MapScene(new Node());
				pending.resumed = { structure: '.\structure\FixtureLib::F11.', view: null, zone: null, decor: { layers: null, session: { removals: [12, null, 13] } } };
				pending.close();
				await new Promise(resolve => setTimeout(resolve, 50));
				pending.close();
				const outside = new MapScene(new Node());
				outside.resumed = { view: null, zone: null, decor: { layers: null, session: null } };
				outside.close();
				await new Promise(resolve => setTimeout(resolve, 50));

				process.stdout.write(JSON.stringify({ restart, toggle, meanwhile, failed, photographed, closedMeanwhile, fullscreenReleased: kept.listeners.length === 0, sentOnClose: calls.sent }));

			})().catch(error => { process.stdout.write(JSON.stringify({ error: String(error.stack) })); });
		';

		return $this->node($script);

	}

	private function node(string $script): array {

		$file = tempnam(sys_get_temp_dir(), 'relief-toggle-');
		file_put_contents($file, $script);

		$output = shell_exec('node '.escapeshellarg($file).' 2>&1');
		unlink($file);

		$result = json_decode((string)$output, TRUE);

		if(is_array($result) === FALSE or array_key_exists('error', $result)) {
			throw new \Exception('Le scénario n\'a pas rendu : '.$output);
		}

		return $result;

	}

}
?>
