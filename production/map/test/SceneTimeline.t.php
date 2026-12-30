<?php
namespace map;

/**
 * La frise sous la scène (`SceneUi::getTimeline()`, `static/js/scene.js`), éprouvée sous node sur le balisage du produit : le jour que
 * donnent le curseur, le clavier, un mois et la lecture, la liste des cultures en place, et la saison changée sans quitter la page, avec ce
 * que la scène en garde, les refus, les pannes et deux demandes qui se croisent.
 *
 * Le rendu 3D est une doublure, la page un document réduit à ce que la frise en lit. Les requêtes sont celles du cadriciel (`ajax.js`),
 * dont le réseau est écrit dans le scénario : aucune base, aucun appel.
 *
 * Lancement : dev/test package=map file=SceneTimeline
 */
class SceneTimelineTest extends \Test {

	const SPECIES = [
		// [nom, couleur, premier jour, dernier jour, parcelle]
		['Laitue', '#6a9f3c', '03-01', '10-31', 1],
		['Carotte', '#e08030', '05-01', '09-30', 2],
		['Ail', '#cccccc', '05-01', '06-30', 1]
	];

	/** Le milieu des parcelles, sur le plan de chaque saison : la 3 n'est cultivée qu'en 2026, et décale l'origine des autres. */
	const ZONES = [
		2025 => [1 => [100, 0], 2 => [200, 50]],
		2026 => [1 => [60, 0], 2 => [160, 50], 3 => [-80, 0]],
		2027 => [1 => [100, 0]]
	];

	public function testTheTimelineMovesByTheDay(): void {

		$result = $this->run('
			const page = await open(2026, 162);
			const { range } = page, seen = { open: page.read() };

			range.value = 163;
			range.fire("input");
			seen.slid = page.read();

			const keys = Object.fromEntries(["PageUp", "PageDown", "ArrowRight"].map(key => [key, [range.fire("keydown", { key }).defaultPrevented, page.read().index]]));

			range.value = 3;
			range.fire("input");
			range.fire("keydown", { key: "PageDown" });
			const first = page.read();
			range.value = 368;
			range.fire("input");
			range.fire("keydown", { key: "PageUp" });
			const last = page.read();

			const months = page.container.qsa("[data-scene-months] a");
			months[9].click();
			const october = page.read();
			months[0].click();
			const january = page.read();

			// Le 1er janvier 2027 est dans la dernière semaine de 2026
			const early = (await open(2027, 100)).container.qs("[data-scene-months] a").style.left;

			emit({ seen, keys, first, last, early, months: months.map(month => month.textContent), october, january, drawn: page.drawn.at(-1).date });
		');

		$this->assertEquals(['index' => 162, 'day' => 'mar. 9 juin', 'week' => 'Semaine 24'], $result['seen']['open'], 'le jour d\'ouverture');
		$this->assertEquals(['index' => 163, 'day' => 'mer. 10 juin', 'week' => 'Semaine 24'], $result['seen']['slid'], 'un cran du curseur est un jour');
		$this->assertEquals(['PageUp' => [TRUE, 170], 'PageDown' => [TRUE, 163], 'ArrowRight' => [FALSE, 163]], $result['keys'], 'Page haut et Page bas valent une semaine, les flèches restent au navigateur');
		$this->assertEquals(['index' => 0, 'day' => '29 déc. 2025', 'week' => 'Semaine 1'], $result['first'], 'pas de jour avant le premier de la frise, dont l\'année se dit');
		$this->assertEquals(['index' => 370, 'day' => '3 janv. 2027', 'week' => 'Semaine 53'], $result['last'], 'ni après le dernier d\'une année à 53 semaines');
		$this->assertEquals(['janv', 'févr', 'mars', 'avr', 'mai', 'juin', 'juil', 'août', 'sept', 'oct', 'nov', 'déc'], $result['months'], 'les douze mois');
		$this->assertEquals(['index' => 276, 'day' => 'jeu. 1 oct.', 'week' => 'Semaine 40'], $result['october'], 'un mois mène à son premier jour');
		$this->assertEquals(['index' => 3, 'day' => 'jeu. 1 janv.', 'week' => 'Semaine 1'], $result['january'], 'dans la première semaine aussi');
		$this->assertEquals('0%', $result['early'], 'une saison qui commence après lui le pose au début de la frise');
		$this->assertEquals('2026-01-01', $result['drawn'], 'la scène se dessine à ce jour');

	}

	public function testThePlaybackMovesByTheDay(): void {

		$result = $this->run('
			const page = await open(2026, 162);
			page.play.click();
			page.tick();
			page.tick();
			const played = [page.read().index, page.playing()];
			page.range.value = 200;
			page.range.fire("input");
			const slid = [page.read().index, page.playing()];

			page.range.value = 369;
			page.range.fire("input");
			page.play.click();
			page.tick();
			const last = [page.read().index, page.playing()];
			page.tick();
			const ended = [page.read().index, page.playing()];
			page.play.click();
			emit({ played, slid, last, ended, again: [page.read().index, page.playing()] });
		');

		$this->assertEquals([164, TRUE], $result['played'], 'la lecture avance d\'un jour à chaque battement');
		$this->assertEquals([200, FALSE], $result['slid'], 'le curseur l\'arrête au jour choisi');
		$this->assertEquals([370, TRUE], $result['last'], 'elle va jusqu\'au dernier jour');
		$this->assertEquals([370, FALSE], $result['ended'], 'et s\'y arrête');
		$this->assertEquals([0, TRUE], $result['again'], 'relancée du dernier jour, elle repart du premier');

	}

	public function testTheListHoldsTheSpeciesInPlace(): void {

		$result = $this->run('
			const page = await open(2026, 162);
			const { list, button } = page, item = name => list.qsa(".dropdown-item").find(node => node.textContent === name);
			const seen = { open: page.species() };

			const carrot = item("Carotte");
			carrot.click();
			seen.chosen = page.species();
			const outlined = page.drawn.at(-1).species, framed = page.framed.splice(0);
			// La liste reste celle du choix : l\'entrée cliquée garde le focus
			const kept = (item("Carotte") === carrot);

			item("Carotte").click();
			seen.again = page.species();
			item("Laitue").click();
			item("Toutes les cultures").click();
			seen.all = page.species();
			const still = page.framed.length;

			item("Ail").click();
			page.canvas.fire("pointerdown", { clientX: 10, clientY: 10 });
			page.canvas.fire("pointerup", { clientX: 60, clientY: 10 });
			seen.panned = page.species();
			page.canvas.fire("pointerdown", { clientX: 10, clientY: 10 });
			page.canvas.fire("pointerup", { clientX: 12, clientY: 10 });
			seen.clicked = page.species();

			item("Ail").click();
			page.range.value = 200;
			page.range.fire("input");
			seen.harvested = page.species();
			page.range.value = 300;
			page.range.fire("input");
			seen.one = page.species();
			page.range.value = 340;
			page.range.fire("input");
			seen.none = page.species();

			emit({ seen, outlined, framed, kept, still });
		');

		$all = ['Toutes les cultures', 'Ail', 'Carotte', 'Laitue'];

		$this->assertEquals(['Cultures 3', FALSE, $all, ['Toutes les cultures']], $result['seen']['open'], 'les cultures en place, dans l\'ordre, et toutes choisies');
		$this->assertEquals(['Carotte', FALSE, $all, ['Carotte']], $result['seen']['chosen'], 'la culture choisie s\'écrit sur le bouton');
		$this->assertEquals(['Carotte', ['Carotte'], TRUE], [$result['outlined'], $result['framed'], $result['kept']], 'elle se cerne, se cadre, et la liste ne se refait pas');
		$this->assertEquals($result['seen']['open'], $result['seen']['again'], 'un second clic les rend toutes');
		$this->assertEquals($result['seen']['open'], $result['seen']['all'], 'la première ligne aussi');
		$this->assertEquals(1, $result['still'], 'sans déplacer la vue');
		$this->assertEquals(['Ail', FALSE, $all, ['Ail']], $result['seen']['panned'], 'une vue glissée garde le choix');
		$this->assertEquals($result['seen']['open'], $result['seen']['clicked'], 'un clic sur la scène les rend toutes, au visiteur aussi');
		$this->assertEquals(['Cultures 2', FALSE, ['Toutes les cultures', 'Carotte', 'Laitue'], ['Toutes les cultures']], $result['seen']['harvested'], 'une culture récoltée quitte la liste, et le choix avec elle');
		$this->assertEquals(['Culture 1', FALSE, ['Toutes les cultures', 'Laitue'], ['Toutes les cultures']], $result['seen']['one'], 'une seule culture');
		$this->assertEquals(['Aucune culture', TRUE, ['Toutes les cultures'], ['Toutes les cultures']], $result['seen']['none'], 'aucune : le bouton s\'éteint');

	}

	/**
	 * Au doigt, `Lime.Dropdown` donne à la liste la hauteur de l'écran et la centre : elle garde la sienne, en bas de l'écran.
	 */
	public function testTheListOpensAtTheBottomOfAPhone(): void {

		$result = $this->run('
			const page = await open(2026, 162);
			const { button, list } = page, opened = display => {
				button.dataset.dropdownDisplay = display;
				button.fire("dropdownBeforeShow");
				list.style.maxHeight = "600px";
				button.fire("dropdownAfterShow");
				page.later();
				return [list.style.maxHeight, list.style.translate];
			};
			page.play.click();
			const phone = opened("fullscreen"), stopped = page.playing();
			// Sa largeur suit le nombre de cultures, pour qu\'elle reste basse
			const columns = [5, 6, 11, 16, 45, 3].map(count => {
				page.scene().showSpecies(new Map(Array.from({ length: count }, (_, i) => ["Culture "+ i, "#000000"])));
				return list.className.split(" ").filter(name => name.startsWith("dropdown-list-")).join();
			});
			emit({ phone, stopped, computer: opened("around"), columns });
		');

		$this->assertEquals(['', '0 calc(50dvh - 50% - 8px)'], $result['phone'], 'sa hauteur, en bas de l\'écran');
		$this->assertFalse($result['stopped'], 'la lecture, qui referait la liste, s\'arrête');
		$this->assertEquals(['600px', ''], $result['computer'], 'près de son bouton, elle reste où le cadriciel la pose');
		$this->assertEquals(['', 'dropdown-list-2', 'dropdown-list-3', 'dropdown-list-4', 'dropdown-list-4', ''], $result['columns'], 'en une à quatre colonnes');

	}

	public function testASeasonChangesWithoutLeavingThePage(): void {

		$result = $this->run('
			const page = await open(2026, 162);
			page.container.qs("[data-scene-speed-item=\"2\"]").click();
			page.list.qsa(".dropdown-item").find(node => node.textContent === "Laitue").click();
			page.look(1, 7, -4, 2.5);
			page.play.click();

			const before = page.container;
			page.step(-1);
			await page.wait();
			const asked = page.asked.map(({ url, origin }) => [url, origin]), waiting = page.season();
			await page.answer(2025);

			emit({
				asked, waiting, same: page.container === before, now: page.read(), season: page.season(), species: page.species()[0], playing: page.playing(),
				speed: page.scene().speed.factor, looked: page.looked(1), framed: page.whole(), history: page.history, context: document.body.dataset.context,
				title: qs(".util-page-band").textContent, views: qs(".tabs-page").textContent, undrawn: qsa(".map-scene-undrawn").map(node => node.textContent), told: page.told
			});
		');

		$url = '/ferme/7/plan-3d/';

		$this->assertEquals([[$url.'2025', SceneUi::ORIGIN_SEASON]], $result['asked'], 'la saison se demande à l\'adresse de sa page');
		$this->assertEquals(2026, $result['waiting'], 'la saison d\'avant reste à l\'écran le temps de la réponse');
		$this->assertTrue($result['same'], 'le conteneur reste, et avec lui le plein écran');
		$this->assertEquals(['index' => 161, 'day' => 'lun. 9 juin', 'week' => 'Semaine 24'], $result['now'], 'la même date');
		$this->assertEquals([2025, 'Laitue', TRUE, 2], [$result['season'], $result['species'], $result['playing'], $result['speed']], 'de la saison demandée, avec la culture choisie, la lecture en cours et sa vitesse');
		$this->assertEquals([7, -4, 2.5], $result['looked'], 'la vue reste sur le même coin de la parcelle, que l\'origine du plan a déplacée');
		$this->assertEquals(0, $result['framed'], 'sans cadrer toute la ferme');
		$this->assertEquals([['replace', $url.'2026'], ['push', $url.'2025']], $result['history'], 'l\'adresse suit, et le retour arrière mène à la saison d\'avant');
		$this->assertEquals([$url.'2025', 'Plan 2025', 'Onglets 2025', ['Planches 2025']], [$result['context'], $result['title'], $result['views'], $result['undrawn']], 'le titre, les onglets et les planches sans tracé aussi');
		$this->assertEquals([], $result['told'], 'sans message');

	}

	/**
	 * Une saison commence et finit dans les années voisines, à des dates qui changent de l'une à l'autre.
	 */
	public function testTheDateIsKeptWithinTheSeason(): void {

		$result = $this->run('
			const move = async (from, index, to) => {
				const page = await open(from, index);
				page.choose(to);
				await page.wait();
				await page.answer(to);
				return [page.season(), page.read().day];
			};
			emit([await move(2026, 0, 2027), await move(2026, 370, 2025), await move(2025, 2, 2026), await move(2026, 370, 2027)]);
		');

		$this->assertEquals([2027, 'lun. 4 janv.'], $result[0], 'le 29 décembre d\'avant 2026 n\'est pas dans la frise de 2027 : son premier jour');
		$this->assertEquals([2025, 'dim. 28 déc.'], $result[1], 'le 3 janvier d\'après 2026 n\'est pas dans celle de 2025 : son dernier jour');
		$this->assertEquals([2026, 'jeu. 1 janv.'], $result[2], 'le 1er janvier reste le 1er janvier');
		$this->assertEquals([2027, '2 janv. 2028'], $result[3], 'le 3 janvier d\'après 2026 : le dernier jour de 2027');

	}

	/**
	 * Ce que la saison demandée n'a pas : la culture, la parcelle choisie, celle qu'on regardait.
	 */
	public function testWhatTheSeasonDoesNotHaveIsLeft(): void {

		$result = $this->run('
			const page = await open(2026, 162);
			page.list.qsa(".dropdown-item").find(node => node.textContent === "Carotte").click();
			page.zone.value = "3";
			page.zone.fire("change");
			const before = page.whole();
			page.look(3, 0, 0, 2);
			page.step(1);
			await page.wait();
			await page.answer(2027);
			emit({ season: page.season(), species: page.species()[0], zone: [page.scene().zone, page.zone.value], whole: page.whole() - before });
		');

		$this->assertEquals([2027, 'Cultures 2'], [$result['season'], $result['species']], 'la culture absente est laissée');
		$this->assertEquals([[NULL, ''], 1], [$result['zone'], $result['whole']], 'la parcelle aussi, et la ferme se montre en entier');

	}

	public function testARefusedSeasonLeavesTheScreen(): void {

		$result = $this->run('
			const cases = {};
			for(const [name, reply] of Object.entries({
				empty: { json: { __instructions: [["js", [["errors", [[["map\\\\Scene::season.empty", "Aucune parcelle", null]]]]]]] } },
				failure: { status: 500, text: "panne" },
				gone: { status: 404, text: "{}" },
				cut: { cut: true }
			})) {
				const page = await open(2026, 162);
				page.play.click();
				page.step(-1);
				await page.wait();
				await page.reply(reply);
				const left = [page.season(), page.read().index, page.playing(), page.history.length, page.told.splice(0)];
				// Le bandeau ne se verrait pas sous le plein écran, qu\'il rejoint
				page.step(-1);
				await page.wait();
				await page.answer(2025);
				cases[name] = { left, then: [page.season(), page.told] };
			}
			const full = await open(2026, 162);
			document.fullscreenElement = full.container;
			full.step(-1);
			await full.wait();
			await full.reply({ cut: true });
			cases.full = document.getElementById("alert-danger").parentElement === full.container;
			emit(cases);
		');

		foreach(['empty' => 'Aucune parcelle', 'failure' => 'La panne.', 'gone' => 'Introuvable.', 'cut' => 'La panne.'] as $case => $message) {
			$this->assertEquals([2026, 162, TRUE, 0, [$message]], $result[$case]['left'], $case.' : la saison d\'avant reste, sa lecture et son adresse aussi, avec le message');
			$this->assertEquals([2025, []], $result[$case]['then'], $case.' : le clic suivant la redemande');
		}

		$this->assertTrue($result['full'], 'en plein écran, le message se pose dans la scène');

	}

	public function testOnlyTheLastSeasonAskedShows(): void {

		$result = $this->run('
			const twice = await open(2027, 100);
			twice.step(-1);
			await twice.wait();
			twice.step(-1);
			await twice.wait();
			const asked = twice.asked.map(({ url }) => url);
			// La seconde réponse arrive la première
			await twice.answer(2025, 1);
			await twice.answer(2026, 0);
			const crossed = [twice.season(), twice.history.map(([, url]) => url)];

			const back = await open(2026, 100);
			back.step(-1);
			await back.wait();
			back.choose(2026);
			await back.answer(2025);
			const returned = [back.season(), back.history, back.told];

			const closed = await open(2026, 100);
			closed.step(-1);
			await closed.wait();
			closed.scene().close();
			await closed.answer(2025);

			// Une écriture du décor encore en file, et une autre pendant la lecture
			const written = await open(2026, 100);
			let write;
			written.scene().decor.queue = new Promise(resolve => { write = resolve; });
			written.step(-1);
			await written.wait();
			const held = written.asked.length;
			write();
			await written.wait();
			written.scene().decor.queue = Promise.resolve();
			await written.answer(2025);
			const reread = [written.season(), written.asked.length];
			await written.answer(2025, 1);

			emit({ asked, crossed, returned, closed: closed.history, written: [held, reread, written.season()] });
		');

		$this->assertEquals(['/ferme/7/plan-3d/2026', '/ferme/7/plan-3d/2025'], $result['asked'], 'deux clics mènent deux saisons plus loin');
		$this->assertEquals([2025, ['/ferme/7/plan-3d/2027', '/ferme/7/plan-3d/2025']], $result['crossed'], 'la première demande, arrivée la dernière, ne s\'affiche pas');
		$this->assertEquals([2026, [], []], $result['returned'], 'redemander la saison de l\'écran abandonne celle qu\'on attendait');
		$this->assertEquals([], $result['closed'], 'une page quittée ne change plus d\'adresse');
		$this->assertEquals([0, [2026, 2], 2025], $result['written'], 'la saison se lit derrière les écritures du décor, et se relit derrière celle qui arrive pendant la lecture');

	}

	/**
	 * La scène remontée remplace ses nœuds : le contrôle tenu au clavier s'en va avec les autres.
	 */
	public function testTheKeyboardStaysOnItsControl(): void {

		$result = $this->run('
			const move = async (from, control, to, keyboard = true) => {
				const page = await open(from, 100);
				document.keyboard = keyboard;
				page.container.qs(control).focus();
				(control === "[data-scene-seasons]") ? page.choose(to) : page.container.qs(control).click();
				await page.wait();
				await page.answer(to);
				const { activeElement: held } = document;
				return [page.season(), page.container.contains(held), held.getAttribute("data-scene-season-step"), held.hasAttribute("data-scene-seasons")];
			};
			emit({
				arrow: await move(2025, "[data-scene-season-step=\"1\"]", 2026),
				edge: await move(2026, "[data-scene-season-step=\"1\"]", 2027),
				list: await move(2026, "[data-scene-seasons]", 2025),
				mouse: await move(2025, "[data-scene-season-step=\"1\"]", 2026, false)
			});
		');

		$this->assertEquals([2026, TRUE, '1', FALSE], $result['arrow'], 'la flèche le garde, et mène d\'une saison à la suivante');
		$this->assertEquals([2027, TRUE, NULL, TRUE], $result['edge'], 'à la dernière saison elle est éteinte : la liste des saisons le prend');
		$this->assertEquals([2025, TRUE, NULL, TRUE], $result['list'], 'la liste le garde');
		$this->assertEquals([2026, FALSE, NULL, FALSE], $result['mouse'], 'un clic de souris n\'en pose aucun');

	}

	public function testTheSpeedOfAFilmIsNotKept(): void {

		$result = $this->run('
			const page = await open(2026, 162);
			page.container.qs("[data-scene-speed-item=\"2\"]").click();
			page.scene().speed.set(40);
			page.step(-1);
			await page.wait();
			await page.answer(2025);
			emit([page.season(), page.scene().speed.factor]);
		');

		$this->assertEquals([2025, 2], $result, 'la scène remontée reprend la vitesse choisie dans la liste');

	}

	/**
	 * Une page publique ne montre que sa saison : son balisage ne nomme aucune autre, ni l'adresse du plan.
	 */
	public function testThePublicTimelineHoldsASingleSeason(): void {

		$html = $this->getTimeline(2026, 0);

		$this->assertTrue(str_contains($html, '<strong><span>Saison</span> 2026</strong>'), 'la saison s\'écrit en texte');
		$this->assertEquals([], array_filter(['2025', '2027', 'plan-3d', 'data-url', 'data-scene-season-step', 'data-scene-season-item', 'data-ajax-origin'], fn(string $trace) => str_contains($html, $trace)), 'sans flèche, ni liste, ni adresse');

		$seasons = $this->getSeasonsUrl();

		$this->assertEquals(2, preg_match_all('/data-scene-season-step="-?1">/', $this->getTimeline(2026, 0, $seasons)), 'le plan du membre a ses deux flèches');
		$this->assertEquals(1, preg_match_all('/disabled" data-scene-season-step="1" disabled/', $this->getTimeline(2027, 0, $seasons)), 'celle qui ne mène nulle part est éteinte');

	}

	private function getSeasonsUrl(): array {

		$seasons = [2027, 2026, 2025];

		return array_combine($seasons, array_map(fn(int $season) => '/ferme/7/plan-3d/'.$season, $seasons));

	}

	private function getTimeline(int $season, int $index, array $seasons = []): string {

		$scene = ['season' => $season, 'relief' => NULL, 'landscape' => FALSE];

		return new SceneUi()->getTimeline($scene, intdiv($index, 7) + 1, $index % 7, ($season === 2026) ? 53 : 52, $seasons);

	}

	/** La page d'une saison, par ce que la frise en lit : la tête, les onglets et la scène. */
	private function getPage(int $season): array {

		$zones = [];

		foreach(self::ZONES[$season] as $zone => [$x, $n]) {
			$zones[] = [$zone, [['x' => $x - 5, 'n' => $n - 5], ['x' => $x + 5, 'n' => $n - 5], ['x' => $x + 5, 'n' => $n + 5], ['x' => $x - 5, 'n' => $n + 5]]];
		}

		$plan = ['season' => $season, 'structure' => 7, 'zones' => $zones, 'species' => ($season === 2027) ? [self::SPECIES[0], self::SPECIES[2]] : self::SPECIES];

		$scene = '<div class="map-scene-undrawn">Planches '.$season.'</div>';
		$scene .= '<div id="map-scene" data-public="true" data-scene="'.encode(json_encode($plan)).'">';
			$scene .= '<div class="util-logo-wait"></div>';
			$scene .= '<select data-scene-zone="true"><option value="">Toute la ferme</option>';
				foreach($zones as [$zone]) {
					$scene .= '<option value="'.$zone.'">Parcelle</option>';
				}
			$scene .= '</select>';
			$scene .= $this->getTimeline($season, 0, $this->getSeasonsUrl());
			$scene .= new SceneUi()->getSheet(public: TRUE);
		$scene .= '</div>';

		return [
			'title' => '<div class="util-page-band">Plan '.$season.'</div>',
			'views' => '<div class="tabs tabs-lg tabs-page">Onglets '.$season.'</div>',
			'scene' => $scene
		];

	}

	private function run(string $scenario): array {

		$pages = [];

		foreach(array_keys(self::ZONES) as $season) {
			$pages[$season] = $this->getPage($season);
		}

		$script = '
			const directory = '.json_encode(LIME_DIRECTORY).', PAGES = '.json_encode($pages).';

			require("node:module").register("file://" + directory + "/base/scene/bake/resolve.mjs");

			(async () => {

				const { readFileSync } = await import("node:fs");
				const vm = await import("node:vm");
				const THREE = await import("file://" + directory + "/base/scene/static/lib/three-0.170.0.module.min.js");
				const stage = (await import("file://" + directory + "/base/scene/static/js/stage.js")).sceneCreateStage();
				// À la sortie de node : une erreur survenue après la réponse, dans un minuteur, la retient, et le cas échoue
				const emit = value => process.on("exit", code => { if(code === 0) process.stdout.write(JSON.stringify(value)); });

				'.self::DOCUMENT.'
				'.self::PAGE.'

				'.$scenario.'

			})().catch(error => { process.stdout.write(JSON.stringify({ error: String(error?.stack ?? error) })); });
		';

		$result = $this->evalNode($script);

		if($result === NULL or array_key_exists('error', $result)) {
			throw new \Exception('Le scénario n\'a pas rendu : '.($result['error'] ?? 'voir l\'échec de node'));
		}

		return $result;

	}

	/** Un document réduit à ce que la frise en lit : des nœuds, leurs attributs, leurs écouteurs et des sélecteurs simples. */
	const DOCUMENT = <<<'JS'

		class Node {

			constructor(tag, attributes = {}) {
				Object.assign(this, { tag, attributes, childNodes: [], parentElement: null, listeners: {}, text: '', value: attributes.value ?? '', disabled: 'disabled' in attributes });
				this.style = { setProperty(name, value) { this[name] = value; } };
				this.dataset = new Proxy(attributes, {
					get: (target, key) => target[Node.data(key)],
					set: (target, key, value) => { target[Node.data(key)] = String(value); return true; }
				});
				this.classList = {
					contains: name => this.className.split(' ').includes(name),
					add: name => this.classList.toggle(name, true),
					remove: name => this.classList.toggle(name, false),
					toggle: (name, on = this.classList.contains(name) === false) => { this.className = [...this.className.split(' ').filter(value => value !== '' && value !== name), ...(on ? [name] : [])].join(' '); }
				};
			}

			static data(key) { return 'data-' + key.replace(/[A-Z]/g, letter => '-' + letter.toLowerCase()); }

			get className() { return this.attributes.class ?? ''; }
			set className(value) { this.attributes.class = value; }
			get id() { return this.attributes.id; }
			get max() { return this.attributes.max; }
			get children() { return this.childNodes.filter(node => node.tag !== '#text'); }
			get nextElementSibling() { const nodes = this.parentElement.children; return nodes[nodes.indexOf(this) + 1] ?? null; }
			get isConnected() { return this === document.body || (this.parentElement?.isConnected ?? false); }
			get textContent() { return this.childNodes.map(node => (node.tag === '#text') ? node.text : node.textContent).join((this.children.length > 1) ? ' ' : ''); }
			set textContent(value) { this.replaceChildren(String(value)); }

			focus() { if(this.disabled === false && this.isConnected) document.activeElement = this; }
			getAttributeNames() { return Object.keys(this.attributes); }
			getAttribute(name) { return this.attributes[name] ?? null; }
			hasAttribute(name) { return name in this.attributes; }
			setAttribute(name, value) { this.attributes[name] = value; }

			append(...nodes) {
				nodes.forEach(node => {
					if(typeof node === 'string') node = Object.assign(new Node('#text'), { text: node });
					node.remove();
					node.parentElement = this;
					this.childNodes.push(node);
				});
			}
			prepend(node) { this.append(node); this.childNodes.unshift(this.childNodes.pop()); }
			remove() { if(this.contains(document.activeElement)) document.activeElement = document.body; if(this.parentElement !== null) this.parentElement.childNodes = this.parentElement.childNodes.filter(node => node !== this); this.parentElement = null; }
			replaceChildren(...nodes) { [...this.childNodes].forEach(node => node.remove()); this.append(...nodes); }
			renderOuter(html) { const [fresh] = parse(html).childNodes, { parentElement: parent } = this; parent.childNodes[parent.childNodes.indexOf(this)] = fresh; Object.assign(fresh, { parentElement: parent }); this.parentElement = null; }
			insertAdjacentHTML(place, html) { this.append(...parse(html).childNodes); }
			cloneNode() { const clone = new Node(this.tag, { ...this.attributes }); Object.assign(clone, { text: this.text, value: this.value }); clone.append(...this.childNodes.map(node => node.cloneNode())); return clone; }
			contains(node) { return node === this || (node?.parentElement ? this.contains(node.parentElement) : false); }

			matches(selector) {
				if(selector === ':focus-visible') return this === document.activeElement && document.keyboard;
				const steps = selector.trim().split(/\s+/), last = steps.pop();
				const [, tag, rest] = last.match(/^([a-z]*)(.*)$/);
				const parts = rest.match(/\.[\w-]+|#[\w-]+|\[[^\]]+\]/g) ?? [];
				return (tag === '' || tag === this.tag) && parts.every(part => {
					if(part[0] === '.') return this.classList.contains(part.slice(1));
					if(part[0] === '#') return this.id === part.slice(1);
					const [, name, , value] = part.match(/^\[([\w-]+)(="([^"]*)")?\]$/);
					return name in this.attributes && (value === undefined || String(this.attributes[name]) === value);
				}) && (steps.length === 0 || (this.parentElement?.closest(steps.join(' ')) ?? null) !== null);
			}
			closest(selector) { return this.matches(selector) ? this : (this.parentElement?.closest(selector) ?? null); }
			querySelectorAll(selector) { return this.children.flatMap(node => [...(node.matches(selector) ? [node] : []), ...node.querySelectorAll(selector)]); }
			querySelector(selector) { return this.querySelectorAll(selector)[0] ?? null; }
			getElementById(id) { return this.querySelector('#' + id); }
			qsa(selector, act) { const nodes = this.querySelectorAll(selector); if(act) nodes.forEach(act); return nodes; }
			qs(selector, act) { const node = this.querySelector(selector); if(node !== null) act?.(node); return node; }

			addEventListener(type, listener) { (this.listeners[type] ??= []).push(listener); }
			removeEventListener() {}
			dispatchEvent() {}
			fire(type, values = {}) {
				const event = { type, target: this, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, detail: { list: this.parentElement === null ? null : this.nextElementSibling }, ...values };
				for(let node = this; node !== null; node = node.parentElement) [...(node.listeners[type] ?? [])].forEach(listener => listener(event));
				return event;
			}
			click() { if(this.disabled === false) this.fire('click'); }
			getBoundingClientRect() { return { left: 0, top: 0, width: 100, height: 100 }; }

		}

		const decode = text => text.replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');

		const parse = html => {
			const root = new Node('root');
			let at = root;
			for(const [, close, tag, attributes, self, text] of html.matchAll(/<(\/?)([a-zA-Z]+)((?:\s+[\w:-]+(?:="[^"]*")?)*)\s*(\/?)>|([^<]+)/g)) {
				if(text !== undefined) {
					if(text.trim() !== '') at.append(decode(text));
				} else if(close) {
					at = at.parentElement;
				} else {
					const node = new Node(tag, Object.fromEntries([...attributes.matchAll(/([\w:-]+)(?:="([^"]*)")?/g)].map(([, name, value]) => [name, decode(value ?? '')])));
					at.append(node);
					if(self === '' && tag !== 'input') at = node;
				}
			}
			return root;
		};

		const document = { body: new Node('body'), documentElement: { lang: 'fr' }, activeElement: null, keyboard: false, fullscreenEnabled: false, fullscreenElement: null, addEventListener() {}, delegateEventListener() {}, dispatchEvent() {}, createElement: tag => new Node(tag), getElementById: id => document.body.getElementById(id) };
		document.body.dataset.ajaxFailure = 'La panne.';
		document.body.dataset.ajaxMissing = 'Introuvable.';
		const qs = (selector, act) => document.body.qs(selector, act), qsa = (selector, act) => document.body.qsa(selector, act);

		JS;

	/** Une page ouverte sur une saison, ce que la personne y fait et ce qu'elle y lit. Le rendu de la scène n'y est qu'un relevé. */
	const PAGE = <<<'JS'

		const read = file => readFileSync(directory + '/' + file, 'utf8');
		const files = ['framework/util/static/js/ajax.js', 'base/scene/static/js/plan.js', 'base/scene/static/js/crew.js', 'base/scene/static/js/speed.js', 'base/scene/static/js/swap.js', 'base/scene/static/js/dropdown.js', 'crop/series/static/js/seriesSheet.js', 'production/map/static/js/scene.js', 'production/map/static/js/sceneRecord.js'].map(read);

		const open = async (season, index) => {

			const page = { asked: [], told: [], history: [], drawn: [], framed: [], frames: 0 }, ticks = new Map(), later = [];
			const Lime = {
				Asset: { icon: () => '' }, Escape: { closers: [] }, Dropdown: { purge: () => Promise.resolve([]) }, getZIndex: () => 1,
				Alert: {
					hideErrors() {}, hideStaticErrors() { qs('#alert-danger', node => node.remove()); },
					showStaticError(message) { page.told.push(message); if(document.getElementById('alert-danger') === null) document.body.insertAdjacentHTML('beforeend', '<div id="alert-danger"></div>'); }
				},
				History: { push: url => page.history.push(['push', url]), replaceState: url => page.history.push(['replace', url]) }
			};
			Lime.Alert.showErrors = (node, errors) => Lime.Alert.showStaticError(errors[0][1]);
			const request = (url, { headers }) => new Promise((resolve, reject) => page.asked.push({ url, origin: headers.get('x-requested-origin'), resolve, reject }));
			let clock = 0;

			const context = vm.createContext({
				window: { addEventListener() {}, removeEventListener() {}, location: { origin: '', href: '' }, scrollY: 0 }, document, qs, qsa, Lime, console, Headers, URL, URLSearchParams, FormData, fetch: request,
				CustomEvent: class {}, HTMLFormElement: class {}, DOMParser: class { parseFromString(html) { return parse(html); } }, performance: { now: () => clock }, localStorage: { getItem: () => null, setItem() {}, removeItem() {} },
				setInterval: act => { ticks.set(++clock, act); return clock; }, clearInterval: id => ticks.delete(id), setTimeout: (act, delay) => { if(delay === 5) later.push(act); return 0; }, clearTimeout() {},
				MapSceneLandscape: { shown: () => true }
			});
			const { MapScene, ScenePlanGeometry: G } = vm.runInContext(files.join('\n') + '\n;({ MapScene, ScenePlanGeometry })', context);

			// Le montage de la scène, sans son rendu ni ses modèles
			Object.assign(MapScene.prototype, {
				open() {

					const plan = JSON.parse(this.container.dataset.scene), quiet = () => {};
					const camera = new THREE.OrthographicCamera(-100, 100, 100, -100, 1, 1000);
					camera.position.set(0, 100, 100);

					this.texts = JSON.parse(this.container.qs('[data-scene-sheet]').dataset.texts);
					Object.assign(this, {
						camera, controls: { target: new THREE.Vector3(), minZoom: .1, maxZoom: 10, update: quiet, dispose: quiet }, geometry: { zones: new Map(plan.zones), land: { islands: [] }, height: () => 0, relief: null },
						renderer: { shadowMap: {}, domElement: (page.canvas = new Node('canvas')), setAnimationLoop: quiet, dispose: quiet, forceContextLoss: quiet }, ambience: { settle: quiet, returning: false },
						decor: { active: false, queue: Promise.resolve(), suspend: () => null, resume: quiet }, detail: { renew: quiet, restore: quiet }, crew: { staff: quiet, finish: quiet },
						crops: {
							stage, THREE, face: quiet, lively: () => null,
							render: (date, zone, species) => {
								page.drawn.push({ date, species });
								const shown = new Map(plan.species.filter(([, , from, to, place]) => (zone === null || zone === place) && date >= plan.season +'-'+ from && date <= plan.season +'-'+ to).map(([name, color]) => [name, color]));
								return { shown, chosen: { outline: [], framed: [species] }, spans: new Map(), segments: [], marker: null };
							}
						}
					});

					this.bind(THREE, plan, this.geometry, 'ferme');
					this.pick(this.renderer.domElement, plan, this.geometry);

					if(this.resumed !== null) {
						this.resume(THREE, plan, this.geometry);
					}

					return Promise.resolve();

				},
				frame: (three, points) => page.framed.push(points[0]), frameChosen: () => { page.frames++; }, holdsFrame: () => false,
				burst() {}, light() {}, setOutline() {}, showBubbles() {}, attribute() {}
			});

			Node.prototype.parseRender = function() { MapScene.start(this); };

			document.fullscreenElement = null;
			document.body.replaceChildren();
			document.body.insertAdjacentHTML('beforeend', '<div class="structure-template-main-title">'+ PAGES[season].title +'</div>'+ PAGES[season].views +'<div class="map-scene-wrapper">'+ PAGES[season].scene +'</div>');

			const container = document.getElementById('map-scene'), find = selector => container.qs(selector);
			find('[data-scene-day]').value = index;
			MapScene.start(container);

			const wait = () => new Promise(resolve => setTimeout(resolve, 5));
			await wait();

			const reply = ({ json, status = 200, text = JSON.stringify(json), cut = false }, rank = page.asked.length - 1) => {
				if(cut) page.asked[rank].reject(new TypeError('Failed to fetch'));
				else page.asked[rank].resolve({ ok: status === 200, status, headers: { get: () => null }, text: () => Promise.resolve(text) });
				return wait();
			};

			return Object.defineProperties(page, Object.getOwnPropertyDescriptors({
				container, wait, reply, scene: () => MapScene.current, tick: () => [...ticks.values()].forEach(act => act()), playing: () => ticks.size > 0, later: () => later.splice(0).forEach(act => act()),
				get range() { return find('[data-scene-day]'); }, get play() { return find('[data-scene-play]'); }, get zone() { return find('[data-scene-zone]'); }, get button() { return find('[data-scene-species]'); }, get list() { return find('.map-scene-species-list'); },
				answer: (to, rank) => reply({ json: PAGES[to] }, rank), step: way => find('[data-scene-season-step="'+ way +'"]').click(), choose: to => find('[data-scene-season-item="'+ to +'"]').click(),
				season: () => Number(find('[data-scene-season]').dataset.sceneSeason.replace('Saison ', '')), whole: () => page.frames,
				read: () => ({ index: Number(find('[data-scene-day]').value), day: find('[data-scene-date] strong').textContent, week: find('[data-scene-date] span').textContent }),
				species: () => {
					const items = find('.map-scene-species-list').qsa('.dropdown-item');
					return [find('[data-scene-species]').textContent.trim(), find('[data-scene-species]').disabled, items.map(item => item.textContent), items.filter(item => item.classList.contains('selected')).map(item => item.textContent)];
				},
				// La vue posée à `x`, `n` du milieu d'une parcelle, et ce qu'elle y regarde
				look: (zone, x, n, zoom) => {
					const { camera, controls, geometry } = MapScene.current, at = G.add(G.centroid(geometry.zones.get(zone)), { x, n });
					camera.position.sub(controls.target);
					controls.target.set(at.x, 0, -at.n);
					camera.position.add(controls.target);
					camera.zoom = zoom;
				},
				looked: zone => {
					const { camera, controls: { target }, geometry } = MapScene.current, { x, n } = G.sub({ x: target.x, n: -target.z }, G.centroid(geometry.zones.get(zone)));
					return [x, n, camera.zoom].map(value => Math.round(value * 1000) / 1000 + 0);
				}
			}));

		};

		JS;

}
?>
