<?php
namespace util;

/**
 * Une couche (panneau, menu ou liste en plein écran) pose une entrée d'historique en s'ouvrant, et la quitte par un
 * retour en se fermant. Le navigateur joue ce retour plus tard, vers l'entrée qui précédait quand il a été demandé :
 * une entrée posée entre-temps est quittée avec la première, et la fermeture de la seconde couche sort de la page.
 *
 * Relevé dans Chrome le 2026-12-26, au doigt : le choix d'un compte ouvre la liste des numéros, et le choix du numéro
 * faisait perdre l'écriture en cours de saisie.
 *
 * `Lime.History` tourne entier dans node, sur un historique qui joue ses retours comme Chrome.
 *
 * Lancement : dev/test package=util file=HistoryReturn
 */
class HistoryReturnTest extends \Test {

	public function testALayerOpenedWhileAnotherClosesKeepsThePage(): void {

		$result = $this->play('
			open("compte");
			close("compte");
			open("numéro");
			await settle();

			const between = {closed: [...closed], entry: entry()};

			close("numéro");
			await settle();

			return {between, closed, entry: entry()};
		');

		$this->assertEquals(['closed' => ['compte'], 'entry' => '/formulaire#numéro'], $result['between'] ?? NULL, 'la première couche se ferme, la seconde garde son entrée');
		$this->assertEquals(['compte', 'numéro'], $result['closed'] ?? NULL, 'la seconde se ferme à son tour');
		$this->assertEquals('/formulaire', $result['entry'] ?? NULL, 'et le formulaire reste à l\'écran');

	}

	public function testAThirdLayerWaitsForTheSecondToLeave(): void {

		$result = $this->play('
			open("compte");
			close("compte");
			open("numéro");
			close("numéro");
			open("tiers");
			await settle();

			const between = {closed: [...closed], entry: entry()};

			close("tiers");
			await settle();

			return {between, closed, entry: entry()};
		');

		$this->assertEquals(['closed' => ['compte', 'numéro'], 'entry' => '/formulaire#tiers'], $result['between'] ?? NULL, 'les deux premières se ferment, la troisième garde son entrée');
		$this->assertEquals([['compte', 'numéro', 'tiers'], '/formulaire'], [$result['closed'] ?? NULL, $result['entry'] ?? NULL], 'la troisième se ferme à son tour, sur le formulaire');

	}

	public function testTheBackButtonClosesTheSecondLayer(): void {

		$result = $this->play('
			open("compte");
			close("compte");
			open("numéro");
			await settle();

			history.go(-1);
			await settle();

			return {closed, entry: entry(), navigated};
		');

		$this->assertEquals(['compte', 'numéro'], $result['closed'] ?? NULL, 'le retour du navigateur ferme la seconde couche');
		$this->assertEquals('/formulaire', $result['entry'] ?? NULL, 'sans quitter le formulaire');
		$this->assertEquals(0, $result['navigated'] ?? NULL, 'ni le redemander');

	}

	/**
	 * Le tiers créé depuis un rattachement bancaire se choisit pendant que son panneau se ferme, et l'adresse que le
	 * rattachement écrit alors part encore de celle de ce panneau (`CashflowAttach.replaceState()`).
	 */
	public function testAnAddressWrittenOnTheClosingLayerStaysWithIt(): void {

		$result = $this->play('
			open("tiers");
			close("tiers");
			History.replaceState(entry() +"?thirdParty=12");

			const during = entry();

			await settle();

			return {during, closed, entry: entry()};
		');

		$this->assertEquals('/formulaire#tiers?thirdParty=12', $result['during'] ?? NULL, 'l\'adresse s\'écrit aussitôt, sur la couche qui se ferme');
		$this->assertEquals([['tiers'], '/formulaire'], [$result['closed'] ?? NULL, $result['entry'] ?? NULL], 'la page garde la sienne');

	}

	/**
	 * En se fermant, la vente reçue de la caisse écrit plusieurs arguments, chacun à partir de l'adresse du précédent.
	 */
	public function testALayerWritesThePageAddressAsItCloses(): void {

		$result = $this->play('
			const sale = {id: "vente", style: {}};

			History.pushLayer(sale, () => {
				History.replaceState(entry() +"?sequence=3");
				History.replaceState(entry() +"&key=ab");
			}, "/formulaire#vente", null);

			History.popLayer(sale);
			await settle();

			return {entry: entry()};
		');

		$this->assertEquals('/formulaire?sequence=3&key=ab', $result['entry'] ?? NULL, 'chaque argument s\'ajoute au précédent');

	}

	public function testClosingEveryLayerWaitsForTheOneThatOpens(): void {

		$result = $this->play('
			let purged = false;

			open("menu");
			close("menu");
			open("panneau");
			History.purgeLayers().then(() => purged = true);
			await settle();

			return {closed, entry: entry(), purged, layers: History.layers.length};
		');

		$this->assertEquals(['menu', 'panneau'], $result['closed'] ?? NULL, 'les deux couches se ferment, chacune une fois');
		$this->assertEquals('/formulaire', $result['entry'] ?? NULL, 'la page reste');
		$this->assertEquals([TRUE, 0], [$result['purged'] ?? NULL, $result['layers'] ?? NULL], 'et ce qui attendait la fermeture suit');

	}

	public function testTwoLayersClosedTogetherLeaveOneAfterTheOther(): void {

		$result = $this->play('
			open("panneau");
			open("liste");
			close("liste");
			close("panneau");
			await settle();

			return {closed, entry: entry()};
		');

		$this->assertEquals(['liste', 'panneau'], $result['closed'] ?? NULL, 'chaque couche se ferme à son retour, dans l\'ordre demandé');
		$this->assertEquals('/formulaire', $result['entry'] ?? NULL, 'la page reste');

	}

	/**
	 * Une page quittée puis rendue telle quelle par le navigateur garde un retour qu'elle n'a jamais vu se jouer.
	 */
	public function testAReturnThatNeverComesHoldsNothing(): void {

		$result = $this->play('
			History.returnDelay = 20;

			lost = true;
			History.go(-1);
			lost = false;

			open("compte");
			close("compte");
			await settle();

			return {closed, entry: entry()};
		');

		$this->assertEquals(['compte'], $result['closed'] ?? NULL, 'une couche s\'ouvre et se ferme encore');
		$this->assertEquals('/formulaire', $result['entry'] ?? NULL, 'sans quitter la page');

	}

	/**
	 * Safari refuse les entrées posées en trop grand nombre.
	 */
	public function testAnEntryRefusedHoldsNothing(): void {

		$result = $this->play('
			open("compte");
			close("compte");
			History.pushState("refusée");
			open("numéro");
			await settle();

			return {closed, entry: entry()};
		');

		$this->assertEquals([['compte'], '/formulaire#numéro'], [$result['closed'] ?? NULL, $result['entry'] ?? NULL], 'ce qui attendait après elle se joue');

	}

	/**
	 * Une couche change le défilement et le titre de la page, et les rend en se fermant : la suivante rend ceux de la
	 * page, pas ceux de la couche qu'elle remplace.
	 */
	public function testTheSecondLayerGivesThePageBack(): void {

		$result = $this->play('
			window.scrollY = 300;
			document.title = "Écriture";
			open("compte");
			window.scrollY = 0;
			document.title = "Compte";
			close("compte");
			open("numéro");
			await settle();

			const kept = History.scrolls[History.previousTimestamp];

			window.scrollY = 0;
			close("numéro");
			await settle();

			return {kept, scroll: window.scrollY, title: document.title};
		');

		$this->assertEquals(300, $result['kept'] ?? NULL, 'le défilement gardé pour le retour est celui de la page');
		$this->assertEquals([300, 'Écriture'], [$result['scroll'] ?? NULL, $result['title'] ?? NULL], 'la page retrouve son défilement et son titre');

	}

	/** Relevé dans Chrome le 2026-12-28 : la page revenait en haut quand elle avait été rechargée avant d'ouvrir un lien. */
	public function testBackToAReloadedPageRestoresItsScroll(): void {

		foreach(['sans rechargement' => '', 'page rechargée' => 'reload();'] as $label => $reload) {

			$result = $this->play('
				History.push("/liste");
				window.scrollY = 640;
				'.$reload.'
				window.scrollY = 700;
				History.push("/fiche");
				window.scrollY = 0;
				history.go(-1);
				await settle();

				return {entry: entry(), scroll: restored()};
			');

			$this->assertEquals(['entry' => '/liste', 'scroll' => 700], $result, $label.' : le retour la remet où elle a été quittée');

		}

	}

	/** La première page n'a pas d'horodatage : rechargée ou non, celle d'après est la plus récente. */
	public function testBackToTheFirstPageIsABack(): void {

		foreach(['sans rechargement' => '', 'page rechargée' => 'reload();'] as $label => $reload) {

			$result = $this->play('
				window.scrollY = 320;
				History.push("/liste");
				'.$reload.'
				window.scrollY = 700;
				open("panneau");
				history.go(-1);
				await settle();
				const closedByBack = [...closed];
				history.go(-1);
				await settle();

				return {closed: closedByBack, entry: entry(), scroll: restored()};
			');

			$this->assertEquals(['closed' => ['panneau'], 'entry' => '/formulaire', 'scroll' => 320], $result, $label.' : le retour ferme la couche, puis rend la première page là où elle a été quittée');

		}

		$forced = $this->play('
			History.push("/liste");
			reload();
			History.forceRefreshOnBack = true;
			history.go(-1);
			await settle();

			return {navigated, reloaded};
		');

		$this->assertEquals(['navigated' => 0, 'reloaded' => 1], $forced, 'un retour vers elle recharge la page quand un panneau l\'a demandé');

	}

	/**
	 * Relevé dans Chrome le 2026-12-28 : une adresse à ancre, rechargée, laissait la page en haut. À une première
	 * ouverture, le navigateur suit l'ancre lui-même.
	 */
	public function testAReloadedAddressGoesToItsAnchor(): void {

		$cases = [
			'page ouverte' => ['navigate', '#tarifs', 0],
			'page rechargée' => ['reload', '#tarifs', 900],
			'ancre absente de la page' => ['reload', '#autre', 0],
			'adresse sans ancre' => ['reload', '', 0],
		];

		foreach($cases as $label => [$type, $hash, $scroll]) {

			$result = $this->play('
				navigation = "'.$type.'";
				hash = "'.$hash.'";
				anchors.tarifs = 900;
				start();

				return {scroll: window.scrollY, kept: History.scrolls[History.currentTimestamp]};
			');

			$this->assertEquals(['scroll' => $scroll, 'kept' => $scroll], $result, $label);

		}

	}

	/**
	 * « Votre réponse » donne à la page l'adresse d'une fenêtre ouverte, puis la recharge : le défilement était celui de la
	 * page du dessous, l'ancre l'emporte, et le retour rend cette page où elle a été quittée.
	 */
	public function testBackFromAReloadedAnchorRestoresThePageBefore(): void {

		$result = $this->play('
			History.push("/liste");
			window.scrollY = 700;
			open("tarifs");
			hash = "#tarifs";
			anchors.tarifs = 900;
			reload();
			const reached = window.scrollY;
			history.go(-1);
			await settle();

			return {reached, entry: entry(), scroll: restored()};
		');

		$this->assertEquals(['reached' => 900, 'entry' => '/liste', 'scroll' => 700], $result);

	}

	/**
	 * Une page rechargée en entier garde où les précédentes ont été quittées : « Votre réponse », dans la fenêtre d'un
	 * sujet du forum, recharge la page du sujet, et le retour arrière ramène à la liste.
	 */
	public function testTheScrollsOfEarlierPagesOutliveAReload(): void {

		$result = $this->play('
			History.push("/liste");
			window.scrollY = 700;
			History.push("/sujet");
			window.scrollY = 40;
			reload();
			reload();
			history.go(-1);
			await settle();

			return {entry: entry(), scroll: restored()};
		');

		$this->assertEquals(['entry' => '/liste', 'scroll' => 700], $result, 'deux rechargements de suite, et la liste revient où elle a été quittée');

	}

	/** Le stockage sert l'entrée rechargée, jamais une autre page de l'onglet. */
	public function testAnotherPageDoesNotTakeTheScrollsOfTheReloadedOne(): void {

		$result = $this->play('
			window.scrollY = 320;
			History.push("/liste");
			hide();
			const kept = stored.size;

			// Une autre page de l\'onglet, atteinte par un chargement entier, puis une entrée à elle
			entries.push({url: "/ailleurs", state: null}, {url: "/ailleurs/fiche", state: 9000});
			current = 4;
			start();

			return {kept, scrolls: Object.keys(History.scrolls)};
		');

		$this->assertEquals(['kept' => 1, 'scrolls' => ['9000']], $result, 'l\'autre page ne reprend que son propre défilement');

	}

	/** Relevé par la communauté le 2026-12-28 : une page défilée puis rechargée revenait en haut, sur tout le site. */
	public function testAReloadedPageStaysWhereItWasLeft(): void {

		$cases = [
			'première page' => '',
			'page ouverte par un lien' => 'History.push("/liste");',
			'adresse à ancre, quittée ailleurs' => 'hash = "#tarifs"; anchors.tarifs = 900;',
		];

		foreach($cases as $label => $before) {

			$result = $this->play('
				'.$before.'
				window.scrollY = 640;
				reload();

				return {scroll: window.scrollY, kept: History.scrolls[History.currentTimestamp], returned: History.returned};
			');

			$this->assertEquals(['scroll' => 640, 'kept' => 640, 'returned' => TRUE], $result, $label);

		}

	}

	/** Une image sans sa hauteur raccourcit la page jusqu'à la fin du chargement. */
	public function testAReloadedPageTooShortIsPlacedOnceLoaded(): void {

		foreach(['personne n\'y touche' => ['', 640], 'défilée entre-temps' => ['window.scrollY = 50;', 50]] as $label => [$move, $scroll]) {

			$result = $this->play('
				window.scrollY = 640;
				hide();
				navigation = "reload";
				height = 200;
				start();
				const reached = window.scrollY;
				'.$move.'
				height = 3000;
				load();

				return {reached, scroll: window.scrollY};
			');

			$this->assertEquals(['reached' => 200, 'scroll' => $scroll], $result, $label);

		}

	}

	/** Une page neuve s'ouvre en haut, même à l'adresse de celle qui vient d'être quittée. */
	public function testANewPageDoesNotTakeThePositionOfTheOneLeft(): void {

		$cases = [
			'même adresse, ouverte par un lien' => 'start();',
			'autre adresse, rechargée' => 'entries[current] = {url: "/ailleurs", state: null}; navigation = "reload"; start();',
		];

		foreach($cases as $label => $arrival) {

			$result = $this->play('
				window.scrollY = 640;
				hide();
				'.$arrival.'

				return {scroll: window.scrollY, returned: History.returned};
			');

			$this->assertEquals(['scroll' => 0, 'returned' => FALSE], $result, $label);

		}

	}

	/**
	 * Un retour peut recharger la page : l'historique y est déjà, l'écran encore sur la page quittée. C'est la position de
	 * la première qui se garde, et non ce que l'écran montre.
	 */
	public function testAReturnThatReloadsRestoresThePageReturnedTo(): void {

		$gestures = [
			'le retour recharge la page' => 'History.forceRefreshOnBack = true; history.go(-1); await settle();',
			'F5 avant la réponse du retour' => 'history.go(-1); await settle();',
		];

		foreach($gestures as $label => $gesture) {

			$result = $this->play('
				History.push("/liste");
				window.scrollY = 500;
				History.push("/fiche");
				window.scrollY = 3000;
				'.$gesture.'
				reload();

				return {entry: entry(), scroll: window.scrollY, returned: History.returned};
			');

			$this->assertEquals(['entry' => '/liste', 'scroll' => 500, 'returned' => TRUE], $result, $label);

		}

	}

	/** Une fois la page du retour rendue, l'écran est de nouveau le sien : ce qu'on y défile se garde. */
	public function testAPageScrolledAfterAReturnKeepsItsLastScroll(): void {

		$result = $this->play('
			History.push("/liste");
			window.scrollY = 500;
			History.push("/fiche");
			history.go(-1);
			await settle();
			const back = restored();
			window.scrollY = 700;
			reload();

			return {back, scroll: window.scrollY};
		');

		$this->assertEquals(['back' => 500, 'scroll' => 700], $result);

	}

	/** Un lien suivi avant la réponse d'un retour : ce que l'écran montre encore n'est pas à la page du retour. */
	public function testALinkFollowedDuringAReturnKeepsTheScrollReturnedTo(): void {

		$result = $this->play('
			History.push("/liste");
			window.scrollY = 500;
			History.push("/fiche");
			window.scrollY = 3000;
			history.go(-1);
			await settle();
			History.push("/autre");
			window.scrollY = 800;
			History.push("/fin");
			history.go(-1);
			await settle();
			const next = restored();
			history.go(-1);
			await settle();

			return {next, entry: entry(), scroll: restored()};
		');

		$this->assertEquals(['next' => 800, 'entry' => '/liste', 'scroll' => 500], $result);

	}

	/**
	 * Une couche fermée par sa croix rend son entrée à la page : ce que la page défile ensuite est à elle. Relevé par la
	 * communauté le 2026-12-28, le retour rendait la liste où elle était à l'ouverture de la fenêtre.
	 */
	public function testAPageScrolledAfterAClosedLayerRestoresItsLastScroll(): void {

		$result = $this->play('
			History.push("/liste");
			window.scrollY = 3500;
			open("fenêtre");
			close("fenêtre");
			await settle();
			window.scrollY = 4500;
			History.push("/fiche");
			history.go(-1);
			await settle();

			return {entry: entry(), scroll: restored()};
		');

		$this->assertEquals(['entry' => '/liste', 'scroll' => 4500], $result);

	}

	/** Un onglet sans stockage garde le retour arrière, sans les défilements d'avant le rechargement. */
	public function testARefusedStorageDoesNotBreakTheReturn(): void {

		$result = $this->play('
			refused = true;
			window.scrollY = 320;
			History.push("/liste");
			reload();
			window.scrollY = 700;
			history.go(-1);
			await settle();

			return {entry: entry(), scroll: restored()};
		');

		$this->assertEquals(['entry' => '/formulaire', 'scroll' => 0], $result, 'le retour rend la page, en haut');

	}

	/**
	 * Joue `$scenario` sur `Lime.History`, extrait de lime.js, depuis un formulaire qu'une autre page précède.
	 *
	 * `open()` ouvre une couche à son adresse, `close()` la ferme, `closed` garde celles que `Lime.History` a retirées,
	 * et `entry()` rend l'adresse où l'historique se trouve. Un retour vise l'entrée qui précède à sa demande, ou celle
	 * que vise un retour encore attendu, et se joue au tour suivant (mesuré dans Chrome). Avec `lost`, il ne se joue pas.
	 * `hide()` quitte la page, `start()` en charge une à l'entrée courante, en haut, `reload()` fait les deux, et `load()`
	 * la dit chargée en entier. `height` borne le défilement. `stored` est le stockage de l'onglet, qui lève avec `refused`.
	 */
	private function play(string $scenario): array {

		$lime = file_get_contents(__DIR__.'/../static/js/lime.js');

		$start = strpos($lime, "\nLime.History = class {");
		$end = ($start === FALSE) ? FALSE : strpos($lime, "\nLime.Instruction = class {", $start);

		if($this->assertTrue($start !== FALSE and $end !== FALSE, 'lime.js déclare Lime.History') === FALSE) {
			return [];
		}

		$script = '
			const vm = require("vm");

			const entries = [{url: "/avant", state: null}, {url: "/formulaire", state: null}];
			let current = 1;
			const targets = [];
			let navigated = 0;
			let reloaded = 0;
			const requested = [];
			let lost = false;

			process.on("unhandledRejection", () => {});

			let refused = false;
			const stored = new Map();
			const storage = callback => (...values) => {
				if(refused) {
					throw new Error("SecurityError");
				}
				return callback(...values);
			};
			const sessionStorage = {
				getItem: storage(key => stored.get(key) ?? null),
				setItem: storage((key, value) => { stored.set(key, value); }),
				removeItem: storage(key => { stored.delete(key); })
			};

			let hides = [];
			let loads = [];
			let height = Infinity;
			const window = {
				scrollY: 0,
				scrollTo: (x, y) => { window.scrollY = Math.min(y, height); },
				addEventListener: (type, listener) => { ({pagehide: hides, load: loads})[type].push(listener); }
			};
			let navigation = "navigate";
			let hash = "";
			const anchors = {};
			const document = {
				title: "",
				body: {dataset: {}},
				location: {reload: () => { reloaded++; }},
				getElementById: id => (id in anchors) ? {scrollIntoView: () => { window.scrollY = anchors[id]; }} : null
			};
			const performance = {getEntriesByType: () => [{type: navigation}]};

			const history = {
				get state() { return entries[current].state; },
				pushState: (state, title, url) => {
					if(url === "refusée") {
						throw new Error("SecurityError");
					}
					entries.splice(current + 1);
					entries.push({url, state});
					current++;
				},
				replaceState: (state, title, url) => { entries[current] = {url, state}; },
				go: delta => {
					if(lost) {
						return;
					}
					targets.push((targets.at(-1) ?? current) + delta);
					setTimeout(() => {
						current = targets.shift();
						window.onpopstate({state: history.state});
					}, 5);
				}
			};

			// Deux entrées posées dans la même milliseconde ne se rangeraient pas
			let now = 1000;

			const context = vm.createContext({
				window, document, history, performance, sessionStorage, setTimeout,
				location: {get href() { return entries[current].url; }, get hash() { return hash; }},
				Date: class { getTime() { return ++now; } },
				Ajax: {
					Navigation: class {
						constructor() { this.headers = new Map(); }
						url() { return this; }
						skipHistory() { return this; }
						fetch() { navigated++; requested.push(this.headers.get("x-requested-history")); return Promise.resolve(); }
					}
				}
			});

			vm.runInContext(source + ";globalThis.Lime = Lime;", context);

			const History = context.Lime.History;
			History.init();

			// La page rechargée sur place : le navigateur garde ses entrées et son défilement, la classe repart de zéro
			const hide = () => hides.forEach(listener => listener());
			const start = () => {
				hides = [];
				loads = [];
				window.scrollY = 0;
				vm.runInContext("Lime.History.scrolls = {}; Lime.History.layers = []; Lime.History.returned = false; Lime.History.popped = null; Lime.History.initialTimestamp = new Date().getTime();", context);
				History.init();
			};
			const reload = () => {
				hide();
				navigation = "reload";
				start();
			};
			const load = () => loads.forEach(listener => listener());

			const restored = () => {
				window.scrollY = 0;
				History.restoreScroll(requested.at(-1));
				return window.scrollY;
			};

			const elements = {};
			const closed = [];

			const open = name => {
				elements[name] = {id: name, style: {}};
				History.pushLayer(elements[name], () => closed.push(name), "/formulaire#"+ name, null);
			};

			const close = name => History.popLayer(elements[name]);
			const entry = () => entries[current].url;
			const settle = () => new Promise(resolve => setTimeout(resolve, 60));

			(async () => { '.$scenario.' })().then(result => process.stdout.write(JSON.stringify(result), () => process.exit()));
		';

		return $this->evalNode('const source = '.json_encode('const Lime = {};'.substr($lime, $start, $end - $start)).';'.$script) ?? [];

	}

}
?>
