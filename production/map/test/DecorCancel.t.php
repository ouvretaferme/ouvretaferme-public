<?php
namespace map;

/**
 * La séance de pose du décor (`static/js/sceneDecor.js`, `MapSceneDecor`), éprouvée sous node telle que le navigateur charge ses
 * fichiers : un retrait ne part qu'à « Terminer », « Annuler » rend l'élément retiré sous son id sans rien écrire, un enclos
 * rechoisi sur son emprise revient sous son id, un calque supprimé emporte ses retraits, et une erreur en ouvrant la pose laisse
 * la scène dans le mode que dit `active`. « Défaire » rend le dernier geste, terrain compris, et aucun refus du serveur ne laisse
 * la scène et la base en désaccord.
 *
 * Aucune écriture, aucune base ouverte : `send()` relève ce qui partirait, et rend la réponse que le scénario lui donne.
 *
 * Lancement : dev/test package=map file=DecorCancel
 */
class DecorCancelTest extends \Test {

	public function testCancelGivesTheRemovedBackUnderTheirIds(): void {

		$result = $this->run('
			const enclosure = element({ id: 74644, area: { kind: "plot", id: 375 }, model: null, hedge: true });
			const bin = element({ id: 69310 });
			const decor = session([enclosure, bin]);

			decor.selected = enclosure;
			decor.remove();
			decor.selected = bin;
			decor.remove();

			const removed = decor.elements.length;

			decor.cancel();
			await settled();

			emit({ removed, sent: decor.sent, ids: decor.elements.map(e => e.id).sort(), drawn: decor.elements.every(e => e.root !== null), pending: decor.removals.length });
		');

		$this->assertEquals(0, $result['removed'] ?? NULL, "les deux éléments retirés quittent la scène");
		$this->assertEquals([], $result['sent'] ?? NULL, "ni le retrait ni « Annuler » n'écrivent quoi que ce soit");
		$this->assertEquals([69310, 74644], $result['ids'] ?? NULL, "« Annuler » rend les deux éléments sous leur id");
		$this->assertTrue($result['drawn'] ?? FALSE, "les deux éléments rendus sont de nouveau dessinés");
		$this->assertEquals(0, $result['pending'] ?? NULL, "« Annuler » ne laisse aucun retrait à envoyer");

	}

	public function testTheRemovalLeavesAtDone(): void {

		$result = $this->run('
			const enclosure = element({ id: 74644, area: { kind: "plot", id: 375 }, model: "SHEEP", hedge: false });
			const decor = session([enclosure]);

			decor.selected = enclosure;
			decor.remove();

			const before = decor.sent.length;

			decor.done();
			await settled();

			const accepted = { before, sent: decor.sent, elements: decor.elements.length, pending: decor.removals.length };

			const refused = session([element({ id: 69311 })], () => null);
			refused.selected = refused.elements[0];
			refused.remove();
			refused.done();
			await settled();

			emit({ accepted, refused: { sent: refused.sent, ids: refused.elements.map(e => e.id), active: refused.active } });
		');

		$this->assertEquals(0, $result['accepted']['before'] ?? NULL, "le retrait n'écrit rien avant « Terminer »");
		$this->assertEquals([['doDelete', ['id' => 74644]]], $result['accepted']['sent'] ?? NULL, "« Terminer » retire l'élément sous son id");
		$this->assertEquals(0, $result['accepted']['elements'] ?? NULL, "l'élément retiré reste hors de la scène");
		$this->assertEquals(0, $result['accepted']['pending'] ?? NULL, "« Terminer » ne laisse aucun retrait à envoyer");

		$this->assertEquals([['doDelete', ['id' => 69311]]], $result['refused']['sent'] ?? NULL, "« Terminer » envoie le retrait, que le serveur refuse");
		$this->assertEquals([69311], $result['refused']['ids'] ?? NULL, "un retrait refusé remet l'élément en scène");
		$this->assertFalse($result['refused']['active'] ?? TRUE, "le retrait refusé laisse la pose fermée");

	}

	public function testAFenceChosenAgainTakesBackTheRemovedEnclosure(): void {

		$result = $this->run('
			const area = { kind: "plot", id: 375 };
			const enclosure = element({ id: 74644, area, model: null, hedge: true, gate: .25 });
			const decor = session([enclosure]);

			decor.areas = [area];
			decor.enclosing = () => area;
			decor.selected = enclosure;

			// La haie, seule vignette marquée, se décoche : l\'enclos quitte la scène
			decor.fence(current => ({ hedge: current.hedge === false }));

			const removed = { elements: decor.elements.length, sent: decor.sent.length };

			// La ganivelle rechoisie sur la même emprise
			decor.fence(current => ({ model: "paling" }));
			await settled();

			const taken = { sent: decor.sent.splice(0), ids: decor.elements.map(e => e.id), model: enclosure.model, hedge: enclosure.hedge, selected: decor.selected === enclosure, pending: decor.removals.length };

			decor.cancel();
			await settled();

			emit({ removed, taken, cancelled: { sent: decor.sent, ids: decor.elements.map(e => e.id), bare: enclosure.model === null, hedge: enclosure.hedge } });
		');

		$this->assertEquals(['elements' => 0, 'sent' => 0], $result['removed'] ?? NULL, "décocher la dernière vignette retire l'enclos sans rien écrire");

		$this->assertEquals([['doUpdateEnclosure', ['id' => 74644, 'model' => 'paling', 'hedge' => 0, 'gate' => 0.25]]], $result['taken']['sent'] ?? NULL, "l'enclos rechoisi se change sous son id, sans pose ni retrait");
		$this->assertEquals([74644], $result['taken']['ids'] ?? NULL, "l'enclos rechoisi revient dans la scène sous son id");
		$this->assertEquals(['paling', FALSE], [$result['taken']['model'] ?? NULL, $result['taken']['hedge'] ?? NULL], "l'enclos rechoisi porte ce qu'on vient de choisir");
		$this->assertTrue($result['taken']['selected'] ?? FALSE, "l'enclos rechoisi est choisi, sa feuille marque ce qu'il porte");
		$this->assertEquals(0, $result['taken']['pending'] ?? NULL, "l'enclos rechoisi n'a plus de retrait à envoyer");

		$this->assertEquals([['doUpdateEnclosure', ['id' => 74644, 'model' => NULL, 'hedge' => 1, 'gate' => 0.25]]], $result['cancelled']['sent'] ?? NULL, "« Annuler » rend à la base l'enclos d'avant la séance, sous son id");
		$this->assertEquals([74644], $result['cancelled']['ids'] ?? NULL, "après « Annuler », l'enclos est en scène sous son id");
		$this->assertEquals([TRUE, TRUE], [$result['cancelled']['bare'] ?? NULL, $result['cancelled']['hedge'] ?? NULL], "après « Annuler », l'enclos porte sa haie seule");

	}

	public function testARefusedPoseRemovedMeanwhileStaysAway(): void {

		$result = $this->run('
			const decor = session([], route => (route === "doCreate") ? null : 1);
			const bin = element({ kit: "poubelle" });

			Object.assign(decor, { layers: { value: () => "" }, position: () => ({}), sheet: { dataset: { structure: '.\structure\FixtureLib::F11.' } } });

			decor.elements.push(bin);
			decor.create(bin, true);
			decor.selected = bin;
			decor.remove();
			await settled();

			const refused = { journal: decor.journal.map(operation => operation.type), pending: decor.removals.length };

			decor.cancel();
			await settled();

			emit({ refused, sent: decor.sent.map(([route]) => route), elements: decor.elements.length });
		');

		$this->assertEquals(['journal' => [], 'pending' => 0], $result['refused'] ?? NULL, "une pose refusée après son retrait ne laisse ni geste à défaire ni retrait à envoyer");
		$this->assertEquals(['doCreate'], $result['sent'] ?? NULL, "« Annuler » n'écrit rien pour une pose refusée");
		$this->assertEquals(0, $result['elements'] ?? NULL, "« Annuler » ne remet pas en scène une pose refusée");

	}

	public function testARemovedLayerTakesItsRemovalsAlong(): void {

		$result = $this->run('
			const pump = element({ id: 18000, layer: 9 });
			const bin = element({ id: 69310 });
			const decor = session([pump, bin]);

			decor.selected = pump;
			decor.remove();
			decor.removeLayer(9);
			decor.done();
			await settled();

			const done = decor.sent;

			const again = session([element({ id: 18001, layer: 9 })]);
			again.selected = again.elements[0];
			again.remove();
			again.removeLayer(9);
			again.cancel();
			await settled();

			emit({ done, cancelled: { sent: again.sent, ids: again.elements.map(e => e.id) } });
		');

		$this->assertEquals([], $result['done'] ?? NULL, "« Terminer » ne retire pas un élément que son calque a déjà emporté");
		$this->assertEquals([], $result['cancelled']['sent'] ?? NULL, "« Annuler » n'écrit rien pour un élément dont le calque est supprimé");
		$this->assertEquals([], $result['cancelled']['ids'] ?? NULL, "« Annuler » ne rend pas un élément dont le calque est supprimé");

	}

	/**
	 * Le paysage se relit après chaque geste sur le décor. Il vidait la main au passage : un tracé commencé s'enregistrait tel quel, et
	 * l'arbre pris au catalogue se lâchait.
	 */
	public function testALandscapeReadAgainLeavesTheHandAlone(): void {

		$result = $this->pose('
			const trace = [{ x: 0, n: 30 }, { x: 8, n: 30 }, { x: 14, n: 33 }];
			const read = ({ decor, sent }) => [decor.armed?.kit ?? null, decor.tracing?.points.length ?? 0, sent.splice(0)];

			// La main est prise avant que le paysage n\'entre, puis avant qu\'il ne se relise derrière un premier geste
			const early = pose([0, 20, 40]), late = pose([0, 20, 40]), tree = pose([0, 20, 40]);
			early.trace(trace);
			early.decor.cover(road);
			const entered = [read(early), early.shown()];

			late.decor.cover(road);
			late.push(0);
			await settled();
			late.sent.splice(0);
			late.trace(trace);
			late.decor.cover(road);
			await settled();
			const again = read(late);
			late.decor.done();
			await settled();
			const drawn = read(late);

			tree.decor.cover(road);
			tree.push(0);
			await settled();
			tree.sent.splice(0);
			tree.decor.arm("arbre", null);
			tree.decor.cover(road);
			tree.decor.cover(null);
			await settled();

			// Un arbre du défaut choisi au milieu de la route, puis lâché
			const chosen = pose([0, 40]);
			chosen.decor.select(chosen.decor.elements[1]);
			chosen.decor.cover(road);
			const held = [chosen.decor.selected?.p.x, chosen.shown()];
			chosen.decor.select(null);
			chosen.decor.cover(road);

			// Un paysage qui ne masque rien, puis un autre qui masque un arbre et le rend
			const clear = pose([0, 20]), crossed = pose([0, 40]);
			const shadows = [clear, crossed].map(({ decor, server }) => {
				const before = server.shadows;
				return [road, null].map(on => { decor.cover(on); return server.shadows - before; });
			});

			emit({ entered, again, drawn, tree: read(tree), held, left: chosen.shown(), shadows });
		');

		$this->assertEquals([['chemin', 3, []], [0, 20]], $result['entered'], 'le paysage entre pendant un tracé : il masque l\'arbre de la route, et le tracé continue');
		$this->assertEquals(['chemin', 3, []], $result['again'], 'il se relit après un premier geste : le tracé continue, et rien ne part');
		$this->assertEquals([NULL, 0, [['doCreate', 'chemin']]], $result['drawn'], '« Terminer » l\'enregistre alors une fois');
		$this->assertEquals(['arbre', 0, []], $result['tree'], 'l\'arbre pris au catalogue reste en main');
		$this->assertEquals([[40, [0, 40]], [0]], [$result['held'], $result['left']], 'l\'élément choisi reste choisi et visible, et se masque une fois lâché');
		$this->assertEquals([[0, 0], [1, 2]], $result['shadows'], 'l\'ombre de la scène ne se refait que pour un arbre qui se masque ou se remontre');

	}

	/**
	 * Un élément du défaut que le paysage masque s'enregistrait avec les autres, et revenait au milieu de la route à la page suivante.
	 */
	public function testTheStructureAdoptsWhatItSees(): void {

		$result = $this->pose('
			const { decor, rows, sent, push, shown } = pose([0, 20, 40]);
			decor.cover(road);
			push(0);
			const at = () => [...rows.values()].map(({ coordinates }) => JSON.parse(coordinates)[0]);
			const now = shown();
			await settled();
			// Une page rechargée ici lit ces lignes, et rien d\'autre
			const reloaded = at();
			decor.done();
			await settled();
			decor.cover(null);
			emit({ now, reloaded, done: at(), off: shown(), sent });
		');

		$this->assertEquals([1, 20], $result['now'], 'le premier geste ne fait pas surgir l\'arbre masqué');
		$this->assertEquals([1, 20], $result['reloaded'], 'et la base ne le porte pas');
		$this->assertEquals([[1, 20], [1, 20]], [$result['done'], $result['off']], 'ni après « Terminer », ni le paysage éteint');
		$this->assertEquals([['doAdopt', 2], ['doUpdatePosition', 1]], $result['sent'], 'rien ne s\'est écrit pour lui');

	}

	/**
	 * « Annuler » remontrait les arbres masqués au milieu de la route, jusqu'à la relecture suivante.
	 */
	public function testCancelGivesTheWholeDefaultBackHidden(): void {

		$result = $this->pose('
			const read = ({ decor, rows, shown }) => [shown(), decor.elements.length, decor.fallback.length, rows.size];
			// Annulé avant que le paysage ne se relise, après, ou une fois éteint
			const undone = async (before, after) => {
				const session = pose([0, 20, 40]);
				session.decor.cover(road);
				session.push(0);
				await settled();
				before.forEach(on => session.decor.cover(on));
				const reply = session.wait();
				session.decor.cancel();
				await settled();
				const waiting = session.shown();
				after.forEach(on => session.decor.cover(on));
				reply();
				await settled();
				const back = read(session);
				session.decor.cover(null);
				const off = session.shown();
				session.decor.cover(road);
				session.push(1);
				await settled();
				return { waiting, back, off, next: session.rows.size };
			};

			// L\'adoption échoue, avant ou après « Annuler », puis derrière le retrait d\'un arbre qu\'on avait choisi sur la route
			const failed = async cancelled => {
				const session = pose([0, 20, 40]);
				session.decor.cover(road);
				const reply = session.wait();
				session.refuse("doAdopt");
				session.push(0);
				if(cancelled) session.decor.cancel();
				reply();
				await settled();
				return read(session);
			};
			const removed = pose([0, 20, 40]);
			removed.decor.select(removed.decor.elements[2]);
			removed.decor.cover(road);
			removed.refuse("doAdopt");
			removed.decor.remove();
			await settled();
			removed.decor.cover(road);
			removed.push(0);
			await settled();

			emit({ early: await undone([], []), late: await undone([road], []), slow: await undone([], [road]), dark: await undone([], [null]), failed: [await failed(false), await failed(true)], removed: read(removed) });
		');

		foreach(['early' => 'avant', 'late' => 'après', 'slow' => 'pendant'] as $case => $label) {
			$this->assertTrue(in_array(40, $result[$case]['waiting']) === FALSE, '« Annuler » '.$label.' la relecture : rien ne surgit en attendant le serveur');
			$this->assertEquals([[0, 20], 3, 3, 0], $result[$case]['back'], 'puis le défaut revient entier, l\'arbre de la route toujours masqué');
			$this->assertEquals([[0, 20, 40], 2], [$result[$case]['off'], $result[$case]['next']], 'il se montre le paysage éteint, et le geste suivant adopte de nouveau ce qui se voit');
		}

		$this->assertEquals([[0, 20, 40], 3, 3, 0], $result['dark']['back'], 'le paysage éteint avant la réponse du serveur, tous se montrent');
		$this->assertEquals([[[0, 20], 3, 3, 0], [[0, 20], 3, 3, 0]], $result['failed'], 'une adoption qui n\'aboutit pas n\'en retire aucun, « Annuler » demandé ou non');
		$this->assertEquals([[1, 20], 2, 0, 3], $result['removed'], 'un arbre retiré derrière une adoption échouée s\'enregistre à la suivante, sans emporter son voisin');

	}

	/**
	 * Le serveur refuse d'enregistrer un décor vide : une structure que ses routes couvrent toute n'aurait rien pu poser.
	 */
	public function testADefaultHiddenEntirelyGivesWayToTheFirstPose(): void {

		$result = $this->pose('
			const { decor, rows, sent, server, shown } = pose([0, 20, 40]);
			decor.cover(() => true);
			decor.arm("arbre", null);
			decor.land();
			await settled();
			const posed = [sent.splice(0), rows.size, server.adopted, decor.elements.length];
			decor.cancel();
			await settled();
			const cancelled = [sent.splice(0), rows.size, server.adopted, shown(), decor.fallback.length, decor.frozen];
			decor.cover(null);
			emit({ posed, cancelled, off: shown() });
		');

		$this->assertEquals([[['doCreate', 'arbre']], 1, TRUE, 1], $result['posed'], 'la pose s\'enregistre seule, et fait du plan celui de la structure');
		$this->assertEquals([[['doDelete', 1], ['doUnadopt', [1]]], 0, FALSE, [], 3, NULL], $result['cancelled'], '« Annuler » rend le plan au décor par défaut, toujours masqué');
		$this->assertEquals([0, 20, 40], $result['off'], 'qui se montre le paysage éteint');

	}

	/**
	 * Un arbre du défaut poussé sur la route se masquait avec l'adoption qui échouait, revenait à sa place sans se montrer, et le geste
	 * suivant enregistrait le plan sans lui.
	 */
	public function testATreePushedOntoARoadOutlivesAFailedAdoption(): void {

		$result = $this->pose('
			const { decor, rows, push, plant, refuse, wait, shown } = pose([0, 20]);
			decor.cover(road);
			refuse("doAdopt");
			const reply = wait();
			push(0, 40);
			// Une pose faite avant que le paysage ne se relise
			plant();
			reply();
			await settled();
			const back = shown();
			plant();
			await settled();
			emit({ back, saved: [...rows.values()].map(({ coordinates }) => JSON.parse(coordinates)[0]) });
		');

		$this->assertEquals([0, 20], $result['back'], 'l\'arbre revenu à sa place, hors de la route, se montre');
		$this->assertEquals([0, 20, 60], $result['saved'], 'et s\'enregistre avec les autres au geste suivant');

	}

	/**
	 * La première pose refusée sur un défaut masqué tout entier laissait le plan sans décor : la séance suivante annulée, la base gardait
	 * un plan adopté et vide, et le défaut était perdu.
	 */
	public function testARefusedFirstPoseLeavesThePlanItsDefault(): void {

		$result = $this->pose('
			const read = ({ decor, rows, server }) => [rows.size, server.adopted, decor.elements.map(e => e.p.x), decor.fallback.length];
			const opened = on => { const session = pose([0, 20, 40]); session.decor.cover(on); session.refuse("doCreate"); return session; };
			const cancelled = async session => { session.decor.cancel(); await settled(); return read(session); };
			const all = () => true;

			// « Terminer », puis une nouvelle séance
			const again = opened(all);
			again.plant();
			await settled();
			const refused = read(again);
			again.decor.done();
			again.decor.setMode(true);
			again.plant();
			await settled();
			const posed = read(again);

			// Le relief basculé : la scène remontée reprend la séance, et porte déjà son défaut
			const before = opened(all), after = pose([0, 20, 40]);
			before.plant();
			await settled();
			after.decor.resume(before.decor.suspend());

			// Une seconde pose suit de près celle qui est refusée
			const second = opened(all);
			second.plant();
			second.plant();
			await settled();
			const kept = read(second);

			// Un défaut dont une partie se voit s\'est enregistré : la pose refusée derrière lui n\'y change rien
			const partly = opened(road);
			partly.plant();
			await settled();

			emit({ refused, posed, again: await cancelled(again), remounted: await cancelled(after), kept, second: await cancelled(second), adopted: read(partly), partly: await cancelled(partly) });
		');

		$default = [0, FALSE, [0, 20, 40], 3];

		$this->assertEquals($default, $result['refused'], 'le défaut revient avec le refus');
		$this->assertEquals([1, TRUE, [60], 0], $result['posed'], 'la pose de la séance suivante s\'enregistre');
		$this->assertEquals($default, $result['again'], 'et « Annuler » rend le plan à son défaut, sans rien laisser en base');
		$this->assertEquals($default, $result['remounted'], '« Annuler » dans la scène remontée ne met aucun arbre en double');
		$this->assertEquals([1, TRUE, [60], 0], $result['kept'], 'une seconde pose s\'enregistre malgré le refus de la première');
		$this->assertEquals($default, $result['second'], 'et « Annuler » la défait');
		$this->assertEquals([2, TRUE, [0, 20], 0], $result['adopted'], 'un défaut enregistré le reste derrière une pose refusée');
		$this->assertEquals($default, $result['partly'], 'jusqu\'à « Annuler »');

	}

	/**
	 * « Annuler » ne rend le défaut que si le serveur l'a rendu : sinon la page se fige, plutôt que de montrer un décor que la base n'a pas.
	 */
	public function testTheDefaultComesBackOnlyWithTheAnswer(): void {

		$result = $this->pose('
			const cancelled = async (on, gesture, before) => {
				const session = pose([0, 20]);
				session.decor.cover(on);
				gesture(session);
				await settled();
				before(session);
				session.decor.cancel();
				await settled();
				return [session.decor.frozen, session.decor.fallback.length, session.rows.size, alerts.splice(0)];
			};

			const other = await cancelled(road, ({ push }) => push(0), ({ rows }) => rows.set(99, { kit: "mare" }));
			const lost = await cancelled(() => true, ({ plant }) => plant(), ({ refuse }) => refuse("doUnadopt"));

			// Rendu, puis un geste dont l\'adoption échoue
			const { decor, sent, push, refuse } = pose([0, 20]);
			push(0);
			await settled();
			decor.cancel();
			await settled();
			sent.splice(0);
			refuse("doAdopt");
			push(0);
			await settled();

			emit({ other, lost, sent });
		');

		$this->assertEquals(['refusé', 0, 3, []], $result['other'], 'une autre fenêtre a posé : le serveur refuse, et le défaut ne revient pas sur sa ligne');
		$this->assertEquals(['sans réponse', 0, 0, ['sans réponse']], $result['lost'], 'la réponse se perd quand la séance n\'avait qu\'une pose en base : la page se fige et le dit');
		$this->assertEquals([['doAdopt', 2]], $result['sent'], 'les arbres rendus ont perdu leur ligne : le geste suivant n\'en écrit aucune');

	}

	/**
	 * « Défaire » rend un geste à la fois, dans la scène comme en base, et se grise au bout. « Annuler » ne pose sa question que tant
	 * qu'il ferait perdre un geste.
	 */
	public function testUndoTakesTheGesturesBackOneByOne(): void {

		$result = $this->pose('
			const { decor, rows, sent, own, push, cycle, plant, scene, base, buttons } = pose([]);
			own([0, 20]);
			const steps = [];
			const step = async gesture => { gesture(); await settled(); steps.push([scene().map(([, x, model]) => [x, model]), base().map(([, x, model]) => [x, model]), ...buttons()]); };
			const remove = () => { decor.select(decor.elements[1]); decor.remove(); };

			decor.refresh();
			await step(() => {});
			await step(() => push(0));
			await step(() => cycle(0));
			await step(plant);
			await step(remove);
			sent.splice(0);
			await step(() => decor.undo());
			const returned = [sent.splice(0), decor.selected?.p.x, decor.removals.length];
			await step(() => decor.undo());
			const unposed = [sent.splice(0), decor.selected];
			await step(() => decor.undo());
			await step(() => decor.undo());
			sent.splice(0);
			await step(() => decor.undo());
			const idle = sent.splice(0);
			decor.done();
			await settled();
			emit({ steps, returned, unposed, idle, done: sent, rows: rows.size });
		');

		$own = [[0, NULL], [20, NULL]];
		$pushed = [[1, NULL], [20, NULL]];
		$cycled = [[1, 'b'], [20, NULL]];
		$posed = [[1, 'b'], [20, NULL], [60, NULL]];

		$this->assertEquals([
			[$own, $own, FALSE, FALSE],
			[$pushed, $pushed, TRUE, TRUE],
			[$cycled, $cycled, TRUE, TRUE],
			[$posed, $posed, TRUE, TRUE],
			// Un retrait ne part qu'à « Terminer »
			[[[1, 'b'], [60, NULL]], $posed, TRUE, TRUE],
			[$posed, $posed, TRUE, TRUE],
			[$cycled, $cycled, TRUE, TRUE],
			[$pushed, $pushed, TRUE, TRUE],
			[$own, $own, FALSE, FALSE],
			[$own, $own, FALSE, FALSE]
		], $result['steps'] ?? NULL, 'chaque « Défaire » rend le geste d\'avant, et lui seul');
		$this->assertEquals([[], 20, 0], $result['returned'] ?? NULL, 'le retiré revient choisi, sans rien écrire');
		$this->assertEquals([[['doDelete', 3]], NULL], $result['unposed'] ?? NULL, 'la pose défaite se retire sous son id');
		$this->assertEquals([], $result['idle'] ?? NULL, 'sans geste, « Défaire » n\'écrit rien');
		$this->assertEquals([[], 2], [$result['done'] ?? NULL, $result['rows'] ?? NULL], 'et « Terminer » n\'a plus rien à retirer');

	}

	public function testAPoseUndoneBeforeItsIdLeavesNoLine(): void {

		$result = $this->pose('
			const undone = async refused => {
				const { decor, rows, sent, own, plant, wait, refuse, scene, buttons } = pose([]);
				own([0]);
				const reply = wait();
				if(refused) refuse("doCreate");
				plant();
				decor.undo();
				const shown = scene().map(([, x]) => x);
				reply();
				await settled();
				return [shown, sent, rows.size, decor.elements.length, decor.journal.length, buttons()];
			};
			emit({ accepted: await undone(false), refused: await undone(true) });
		');

		$this->assertEquals([[0], [['doCreate', 'arbre'], ['doDelete', 2]], 1, 1, 0, [FALSE, FALSE]], $result['accepted'] ?? NULL, 'le retrait attend l\'id de la pose et part sous lui');
		$this->assertEquals([[0], [['doCreate', 'arbre']], 1, 1, 0, [FALSE, FALSE]], $result['refused'] ?? NULL, 'une pose refusée n\'a rien à retirer');

	}

	public function testARefusedUndoGivesTheSceneBackToTheBase(): void {

		$result = $this->pose('
			const read = ({ decor, scene, base, buttons }) => [scene().map(([, x]) => x), base().map(([, x]) => x), buttons()[0]];
			const opened = async gesture => { const session = pose([]); session.own([0]); gesture(session); await settled(); return session; };

			// Seul
			const moved = await opened(({ push }) => push(0));
			moved.refuse("doUpdatePosition");
			moved.decor.undo();
			await settled();
			const alone = [read(moved)];
			moved.decor.undo();
			await settled();
			alone.push(read(moved));

			const planted = await opened(({ plant }) => plant());
			planted.refuse("doDelete");
			planted.decor.undo();
			await settled();
			const pose_ = [read(planted)];
			planted.decor.undo();
			await settled();
			pose_.push(read(planted));

			// Suivi d\'un geste sur le même arbre, fait avant la réponse
			const followed = await opened(({ push }) => push(0));
			const reply = followed.wait();
			followed.refuse("doUpdatePosition");
			followed.decor.undo();
			followed.push(0, 5);
			reply();
			await settled();
			const after = [read(followed)];
			followed.decor.undo();
			await settled();
			after.push(read(followed));

			// Un geste en cours sur lui quand le refus arrive
			const held = await opened(({ push }) => push(0));
			const late = held.wait();
			held.refuse("doUpdatePosition");
			held.decor.undo();
			const e = held.decor.elements[0];
			held.decor.held = { e, before: held.decor.describe(e), end: () => { held.decor.held = null; } };
			e.p = { x: 9, n: 0 };
			late();
			await settled();

			// Un déplacement refusé alors que l\'arbre est déjà retiré : il revient d\'où la base ne l\'a pas bougé
			const removed = await opened(() => {});
			const answer = removed.wait();
			removed.refuse("doUpdatePosition");
			removed.push(0);
			removed.decor.select(removed.decor.elements[0]);
			removed.decor.remove();
			answer();
			await settled();
			removed.decor.undo();
			await settled();

			emit({ alone, pose: pose_, after, held: [held.decor.held, read(held)], removed: read(removed) });
		');

		$this->assertEquals([[[1], [1], TRUE], [[0], [0], FALSE]], $result['alone'] ?? NULL, 'le déplacement refusé revient au journal, et se défait au second essai');
		$this->assertEquals([[[0, 60], [0, 60], TRUE], [[0], [0], FALSE]], $result['pose'] ?? NULL, 'comme la pose dont le retrait est refusé');
		$this->assertEquals([[[5], [5], TRUE], [[0], [0], FALSE]], $result['after'] ?? NULL, 'un refus en retard n\'écrase pas le geste fait depuis, qui rend l\'état d\'avant');
		$this->assertEquals([NULL, [[1], [1], TRUE]], $result['held'] ?? NULL, 'le geste en cours se lâche, et l\'arbre revient où la base le garde');
		$this->assertEquals([[0], [0], FALSE], $result['removed'] ?? NULL, 'un arbre retiré derrière un déplacement refusé revient à sa place de la base');

	}

	/**
	 * Toutes les suites de quatre gestes sur un arbre de la structure, parmi déplacer, changer de modèle, poser et défaire, sous chaque
	 * suite de refus, envoyées d'un trait : une fois les réponses lues, la scène montre la base, et « Défaire » jusqu'au bout rend
	 * l'ouverture, comme « Annuler ».
	 */
	public function testNoRefusalSplitsTheSceneFromTheBase(): void {

		$result = $this->pose('
			const names = ["push", "cycle", "plant", "undo"];
			const wrong = [], answered = () => new Promise(resolve => setImmediate(resolve));
			let played = 0;

			for(let code = 0; code < 256; code++) {

				const gestures = [0, 2, 4, 6].map(shift => names[(code >> shift) & 3]);

				for(let refusals = 0; refusals < 16; refusals++) {

					for(const end of ["undo", "cancel"]) {

						const session = pose([]), { decor } = session;
						session.own([0]);
						decor.refresh();
						session.server.answers = [0, 1, 2, 3].map(bit => ((refusals >> bit) & 1) === 0);

						for(const name of gestures) {
							if(name === "undo") decor.undo(); else session[name](0);
						}

						await answered();
						session.server.answers = null;

						const same = () => JSON.stringify(session.scene()) === JSON.stringify(session.base());
						const agreed = same();

						if(end === "cancel") {
							decor.cancel();
						} else {
							for(let i = 0; i < 9 && session.buttons()[0]; i++) {
								decor.undo();
								await answered();
							}
						}

						await answered();
						played++;

						if(agreed === false || same() === false || JSON.stringify(session.base()) !== "[[1,0,null]]") {
							wrong.push([gestures.join(" "), refusals, end, agreed, session.scene(), session.base()]);
						}

					}

				}

			}

			emit({ played, wrong: wrong.length, first: wrong.slice(0, 3) });
		');

		$this->assertEquals(8192, $result['played'] ?? NULL, 'toutes les suites sont jouées');
		$this->assertEquals([0, []], [$result['wrong'] ?? NULL, $result['first'] ?? NULL], 'aucune ne laisse la scène et la base en désaccord');

	}

	public function testUndoLeavesTheAdoptedDefaultToCancel(): void {

		$result = $this->pose('
			const read = ({ decor, rows, server, shown, sent }) => [sent.splice(0), rows.size, server.adopted, shown(), decor.fallback.length];

			const first = pose([0, 20]);
			first.push(0);
			await settled();
			first.sent.splice(0);
			first.decor.undo();
			const buttons = first.buttons();
			await settled();
			const undone = read(first);
			first.push(1);
			await settled();
			const next = read(first);
			first.decor.cancel();
			await settled();
			const cancelled = read(first);

			// Le paysage couvre tout le défaut : la pose défaite avait seule fait du plan celui de la structure
			const covered = async before => {
				const session = pose([0, 20]);
				session.decor.cover(() => true);
				session.plant();
				await settled();
				session.decor.undo();
				await settled();
				await before(session);
				session.sent.splice(0);
				session.decor.cancel();
				await settled();
				return read(session);
			};

			// Le premier geste refusé derrière son adoption, qui n\'a enregistré que la place
			const behind = async (gesture, route) => {
				const session = pose([0]);
				session.refuse(route);
				gesture(session);
				await settled();
				return [session.scene(), session.base(), session.buttons()[0]];
			};

			emit({ moved: await behind(({ push }) => push(0), "doUpdatePosition"), modelled: await behind(({ cycle }) => cycle(0), "doUpdateEnclosure"), buttons, undone, next, cancelled, hidden: await covered(() => {}), refused: await covered(async ({ refuse, plant }) => { refuse("doCreate"); plant(); await settled(); }) });
		');

		$this->assertEquals([[[1, 1, NULL]], [[1, 1, NULL]], TRUE], $result['moved'] ?? NULL, 'l\'adoption a enregistré l\'arbre là où il a été poussé : il y reste, et se défait');
		$this->assertEquals([[[1, 0, NULL]], [[1, 0, NULL]], FALSE], $result['modelled'] ?? NULL, 'un modèle qu\'elle n\'enregistre pas revient à celui d\'avant');
		$this->assertEquals([FALSE, FALSE], $result['buttons'] ?? NULL, 'l\'adoption n\'est pas un geste : rien à défaire, aucune question');
		$this->assertEquals([[['doUpdatePosition', 1]], 2, TRUE, [0, 20], 0], $result['undone'] ?? NULL, 'l\'arbre revient à sa place et le décor reste celui de la structure');
		$this->assertEquals([[['doUpdatePosition', 2]], 2, TRUE, [0, 21], 0], $result['next'] ?? NULL, 'le geste suivant n\'adopte pas une seconde fois');
		$this->assertEquals([[['doUnadopt', [1, 2]]], 0, FALSE, [0, 20], 2], $result['cancelled'] ?? NULL, '« Annuler » rend le défaut');
		$this->assertEquals([[['doUnadopt', [1]]], 0, FALSE, [], 2], $result['hidden'] ?? NULL, '« Annuler » nomme la pose défaite, sans quoi le serveur refuserait une liste vide');
		$this->assertEquals([[['doUnadopt', [1]]], 0, FALSE, [], 2], $result['refused'] ?? NULL, 'même quand une seconde pose est refusée entre-temps');

	}

	/**
	 * Un élément ou une parcelle supprimés dans une autre fenêtre refusaient « Défaire » à chaque essai, et bloquaient les gestes d'avant.
	 */
	public function testAnElementDeletedElsewhereDoesNotBlockUndo(): void {

		$result = $this->pose('
			const read = ({ decor, scene, base, buttons }) => [scene().map(([, x]) => x), base().map(([, x]) => x), decor.journal.length, buttons()[0]];
			const twice = async (gesture, id) => {
				const session = pose([]);
				session.own([0, 20]);
				session.push(0);
				gesture(session);
				await settled();
				session.rows.delete(id);
				session.decor.undo();
				await settled();
				const gone = read(session);
				session.decor.undo();
				await settled();
				return [gone, read(session)];
			};

			// Son retrait à « Terminer » : la ligne est déjà partie, il ne revient pas
			const done = pose([]);
			done.own([0, 20]);
			done.decor.select(done.decor.elements[1]);
			done.decor.remove();
			done.rows.delete(2);
			done.decor.done();
			await settled();

			// Un arbre du décor par défaut, poussé deux fois, que « Annuler » remet à sa place avec les autres
			const first = pose([0, 20]);
			first.push(0);
			first.push(0);
			await settled();
			first.rows.delete(1);
			first.decor.undo();
			await settled();
			const left = first.shown();
			first.decor.cancel();
			await settled();

			const land = pose([]);
			land.decor.chooseTerrain({ grass: "dry" });
			land.decor.chooseAreaTerrain({ id: 375 }, { grass: "lush" });
			await settled();
			delete land.server.ground[375];
			land.decor.undo();
			await settled();
			land.decor.undo();
			await settled();

			emit({ moved: await twice(({ push }) => push(1), 2), planted: await twice(({ plant }) => plant(), 3), done: read(done), left, back: [first.shown(), first.decor.fallback.length], land: [land.server.ground.farm, land.buttons()[0]] });
		');

		$this->assertEquals([[[1], [1], 1, TRUE], [[0], [0], 0, FALSE]], $result['moved'] ?? NULL, 'l\'arbre supprimé quitte la scène, et le geste d\'avant se défait');
		$this->assertEquals([[[1, 20], [1, 20], 1, TRUE], [[0, 20], [0, 20], 0, FALSE]], $result['planted'] ?? NULL, 'une pose déjà supprimée est défaite');
		$this->assertEquals([[0], [0]], array_slice($result['done'] ?? [], 0, 2), 'un retrait déjà fait ailleurs ne ramène pas l\'arbre');
		$this->assertEquals([[20], [[0, 20], 2]], [$result['left'] ?? NULL, $result['back'] ?? NULL], '« Annuler » rend le décor par défaut entier, à ses places');
		$this->assertEquals(['mixed', FALSE], $result['land'] ?? NULL, 'une parcelle supprimée ne retient pas le terrain de la structure');

	}

	/**
	 * La pose rouverte avant que le serveur n'ait rendu le décor par défaut : le geste n'a plus de ligne où s'écrire.
	 */
	public function testAGestureMadeWhileTheDefaultComesBackIsGivenUp(): void {

		$result = $this->pose('
			const { decor, rows, push, wait, shown, buttons } = pose([0, 20]);
			push(0);
			await settled();
			const reply = wait();
			decor.cancel();
			decor.setMode(true);
			push(1);
			reply();
			await settled();
			const given = [shown(), decor.fallback.length, rows.size, buttons()[0]];
			push(0);
			await settled();
			emit({ given, next: [shown(), rows.size] });
		');

		$this->assertEquals([[0, 20], 2, 0, FALSE], $result['given'] ?? NULL, 'l\'arbre revient à sa place du décor par défaut');
		$this->assertEquals([[1, 20], 2], $result['next'] ?? NULL, 'et le geste suivant l\'enregistre avec les autres');

	}

	public function testUndoSkipsWhatItsLayerTookAway(): void {

		$result = $this->pose('
			const layered = pose([]), { decor, sent, own, push, plant, scene, base, buttons } = layered;
			own([0]);
			push(0);
			plant();
			decor.elements[1].layer = 9;
			await settled();
			sent.splice(0);

			// Le calque part pendant que la pose se défait, et son retrait est refusé faute de ligne
			const reply = layered.wait();
			decor.undo();
			const picked = decor.layers.active;
			decor.layers.of = layer => 0;
			decor.removeLayer(9);
			layered.rows.delete(2);
			layered.refuse("doDelete");
			reply();
			await settled();
			const gone = [scene(), base(), buttons()];
			decor.undo();
			await settled();
			emit({ picked, gone, sent, back: [scene(), base(), buttons(), decor.layers.active] });
		');

		$moved = [[1, 1, NULL]];
		$home = [[1, 0, NULL]];

		$this->assertEquals(9, $result['picked'] ?? NULL, 'le calque de l\'élément redevient l\'actif');
		$this->assertEquals([$moved, $moved, [TRUE, TRUE]], $result['gone'] ?? NULL, 'l\'élément emporté par son calque ne revient pas');
		$this->assertEquals([['doDelete', 2], ['doUpdatePosition', 1]], $result['sent'] ?? NULL, '« Défaire » passe au geste précédent');
		$this->assertEquals([$home, $home, [FALSE, FALSE], 0], $result['back'] ?? NULL, 'qui se défait à son tour');

	}

	public function testUndoGivesTheTerrainBack(): void {

		$result = $this->pose('
			const land = pose([]), { decor, sent, server, buttons } = land;
			const read = () => [decor.terrain.grass, server.ground.farm, decor.zoneTerrains.get(375).grass, server.ground[375], buttons()[0]];
			const steps = [];
			const step = async gesture => { gesture(); await settled(); steps.push(read()); };

			await step(() => decor.chooseTerrain({ grass: "dry" }));
			await step(() => decor.chooseAreaTerrain({ id: 375 }, { grass: "lush" }));
			await step(() => decor.undo());
			land.refuse("terrain");
			await step(() => decor.undo());
			await step(() => decor.undo());

			// Deux choix, puis « Annuler » : un seul envoi, vers l\'ouverture
			decor.chooseTerrain({ grass: "dry" });
			decor.chooseTerrain({ grass: "lush" });
			await settled();
			sent.splice(0);
			decor.cancel();
			await settled();
			const cancelled = [sent.splice(0), read()];

			// Un terrain choisi avant la première pose, refusée, d\'un défaut tout masqué
			const hidden = pose([0, 20]);
			hidden.decor.cover(() => true);
			hidden.decor.chooseTerrain({ grass: "dry" });
			hidden.refuse("doCreate");
			hidden.plant();
			await settled();

			emit({ steps, cancelled, hidden: [hidden.decor.fallback.length, hidden.decor.journal.map(({ type }) => type), hidden.buttons()] });
		');

		$this->assertEquals([
			['dry', 'dry', NULL, NULL, TRUE],
			['dry', 'dry', 'lush', 'lush', TRUE],
			['dry', 'dry', NULL, NULL, TRUE],
			['dry', 'dry', NULL, NULL, TRUE],
			['mixed', 'mixed', NULL, NULL, FALSE]
		], $result['steps'] ?? NULL, 'le terrain de la parcelle puis celui de la structure se défont, et un refus rend la scène à la base');
		$this->assertEquals([[['terrain', 'mixed']], ['mixed', 'mixed', NULL, NULL, FALSE]], $result['cancelled'] ?? NULL, '« Annuler » rend l\'ouverture en un envoi');
		$this->assertEquals([2, ['terrain'], [TRUE, TRUE]], $result['hidden'] ?? NULL, 'la pose refusée rend le défaut et laisse le terrain au journal');

	}

	public function testUndoStepsBackThroughATrace(): void {

		$result = $this->pose('
			const { decor, sent, own, push, trace, buttons } = pose([]);
			own([0]);
			push(0);
			await settled();
			sent.splice(0);
			trace([{ x: 0, n: 30 }, { x: 8, n: 30 }]);
			decor.refresh();
			const drawing = buttons();
			const points = [];
			for(let i = 0; i < 3; i++) { decor.undo(); points.push(decor.tracing?.points.length ?? null); }
			const left = [sent.length, decor.journal.length, buttons()];

			trace([{ x: 0, n: 30 }, { x: 8, n: 30 }]);
			decor.dropFreehand = () => { decor.tracing.freehand = null; };
			decor.tracing.freehand = { line: [{ x: 9, n: 30 }] };
			decor.undo();
			const freehand = [decor.tracing.freehand, decor.tracing.points.length];
			decor.undo();
			decor.undo();
			decor.undo();

			// Un arbre pris au catalogue se lâche avant tout geste
			decor.arm("arbre", null);
			decor.refresh();
			const armed = buttons();
			decor.undo();
			emit({ drawing, points, left, freehand, armed, dropped: [decor.armed, decor.journal.length, sent.length] });
		');

		$this->assertEquals([TRUE, FALSE], $result['drawing'] ?? NULL, 'pendant un tracé, « Défaire » est allumé et « Annuler » ne demande rien');
		$this->assertEquals([1, 0, NULL], $result['points'] ?? NULL, 'chaque « Défaire » retire un point, puis abandonne le tracé');
		$this->assertEquals([0, 1, [TRUE, TRUE]], $result['left'] ?? NULL, 'sans toucher aux gestes d\'avant');
		$this->assertEquals([NULL, 2], $result['freehand'] ?? NULL, 'un glissé en cours s\'annule, les points posés restent');
		$this->assertEquals([TRUE, FALSE], $result['armed'] ?? NULL, 'un objet en main se lâche sans question');
		$this->assertEquals([NULL, 1, 0], $result['dropped'] ?? NULL, 'et rien d\'autre ne se défait');

	}

	/**
	 * Les écouteurs sont ceux que `bind()` pose, sur une page dont chaque nœud répond n'importe quoi.
	 */
	public function testTheKeyboardUndoesOutsideAField(): void {

		$result = $this->pose('
			const any = () => new Proxy(function() {}, { get: (target, key) => (key === Symbol.toPrimitive) ? () => 0 : (key === Symbol.iterator) ? function* () {} : (target[key] ??= any()), set: (target, key, value) => { target[key] = value; return true; }, apply: () => any(), construct: () => any() });
			let press = null, click = null;

			Object.assign(context, { matchMedia: any(), ResizeObserver: any(), getComputedStyle: any(), SceneScroll: any() });
			Object.assign(context.window, { addEventListener: (type, listener) => { press = listener; } });
			context.document.createElement = any();
			context.document.activeElement = null;
			let panel = null;
			context.qs = selector => (selector === ".panel.open") ? panel : null;
			Lime.Asset = any();

			const sheet = any(), container = any(), button = any();
			Object.assign(sheet.dataset, { refusals: "{}", traceLimit: "{}", models: "[]" });
			button.addEventListener = (type, listener) => { click = listener; };
			container.qs = selector => (selector === "[data-scene-decor-undo]") ? button : any();

			const decor = Object.create(MapSceneDecor.prototype);
			Object.assign(decor, { THREE: any(), addons: any(), parent: any(), material: any(), canvas: any(), controls: any(), sheet, container, elements: [] });
			decor.bind();

			let undone = 0, kept = 0;
			const outside = { closest: () => null }, field = { closest: selector => selector.split(", ").includes("input") ? {} : null };
			const key = (values, target = outside) => {
				const before = [undone, kept];
				press({ key: "z", ctrlKey: false, metaKey: false, shiftKey: false, altKey: false, repeat: false, target, preventDefault: () => { kept++; }, ...values });
				return [undone - before[0], kept - before[1]];
			};

			Object.assign(decor, { active: true, undo: () => { undone++; } });
			const read = { control: key({ ctrlKey: true }), command: key({ metaKey: true, key: "Z" }), plain: key({}), shift: key({ ctrlKey: true, shiftKey: true }), alt: key({ ctrlKey: true, altKey: true }), held: key({ ctrlKey: true, repeat: true }), field: key({ ctrlKey: true }, field) };

			decor.tracing = { freehand: null };
			read.tracing = key({ ctrlKey: true });
			panel = {};
			read.panel = key({ ctrlKey: true });
			panel = null;
			decor.active = false;
			read.closed = key({ ctrlKey: true });
			click();
			emit({ ...read, clicked: undone });
		');

		$this->assertEquals([[1, 1], [1, 1], [1, 1]], [$result['control'] ?? NULL, $result['command'] ?? NULL, $result['tracing'] ?? NULL], 'Ctrl+Z et Cmd+Z défont, pendant un tracé aussi');
		$this->assertEquals([[0, 0], [0, 0], [0, 0]], [$result['plain'] ?? NULL, $result['shift'] ?? NULL, $result['alt'] ?? NULL], 'la lettre seule, avec Maj ou avec Alt ne fait rien');
		$this->assertEquals([0, 1], $result['held'] ?? NULL, 'une touche tenue ne défait qu\'une fois');
		$this->assertEquals([0, 0], $result['field'] ?? NULL, 'un champ garde l\'annulation du navigateur');
		$this->assertEquals([0, 0], $result['panel'] ?? NULL, 'un panneau ouvert par-dessus la scène garde la touche');
		$this->assertEquals([0, 0], $result['closed'] ?? NULL, 'hors de la pose, rien');
		$this->assertEquals(4, $result['clicked'] ?? NULL, 'le bouton défait comme la touche');

	}

	public function testSetModeSwitchesEvenWhenEnteringFails(): void {

		$result = $this->run('
			const swapped = [];
			SceneSwap.swap = (from, to) => swapped.push([from.map(button => button.name), to.map(button => button.name)]);

			const toggled = name => ({ name, classList: { toggle: (token, on) => toggles.push([name, token, on]) } });
			const toggles = [];
			let switched = 0;

			const decor = Object.assign(Object.create(MapSceneDecor.prototype), {
				active: false,
				frozen: null,
				terrain: {},
				zoneTerrains: new Map(),
				grid: { visible: false },
				elements: [],
				sheet: toggled("sheet"),
				timeline: toggled("timeline"),
				button: { name: "decor" },
				cancelButton: { name: "cancel" },
				undoButton: { name: "undo" },
				doneButton: { name: "done" },
				letGo: () => false,
				choose: () => {},
				select: () => {},
				refresh: () => {},
				showThumbnails: () => { throw new Error("vignettes"); },
				switched: () => switched++
			});
			decor.container = Object.assign(toggled("container"), { qs: () => null });

			let thrown = null;

			try {
				decor.setMode(true);
			} catch(error) {
				thrown = error.message;
			}

			emit({ thrown, active: decor.active, switched, grid: decor.grid.visible, swapped, posing: toggles.some(([name, token, on]) => name === "container" && token === "map-scene-posing" && on), timelineHidden: toggles.some(([name, token, on]) => name === "timeline" && token === "hide" && on) });
		');

		$this->assertEquals('vignettes', $result['thrown'] ?? NULL, "l'erreur du remplissage n'est pas tue");
		$this->assertTrue($result['active'] ?? FALSE, "la pose est ouverte");
		$this->assertEquals(1, $result['switched'] ?? NULL, "la scène suit l'ouverture de la pose, plancher et bande compris");
		$this->assertTrue($result['grid'] ?? FALSE, "la grille de la pose se montre");
		$this->assertEquals([[['decor'], ['cancel', 'undo', 'done']]], $result['swapped'] ?? NULL, "Annuler, Défaire et Terminer remplacent le bouton Décor");
		$this->assertTrue($result['posing'] ?? FALSE, "la scène prend la mise en page de la pose");
		$this->assertTrue($result['timelineHidden'] ?? FALSE, "la frise laisse sa place au catalogue");

	}

	/**
	 * Un scénario de `run()` où `pose(places)` ouvre la pose sur un décor par défaut d'un arbre à chacune de ces abscisses. Le journal, la file
	 * des écritures, la feuille et la main y sont les vrais, et le serveur répond comme `DecorLib` : seul le dessin est neutre. `road` est une
	 * route à quarante mètres. `shown()` rend les abscisses des arbres qui se voient, `push(i)` pousse d'un mètre le ième, `trace(points)`
	 * commence un chemin, `wait()` retient les réponses du serveur jusqu'à l'appel de ce qu'il rend, et `refuse(route)` fait échouer la prochaine.
	 * Une ligne ôtée de `rows` est un élément supprimé dans une autre fenêtre. `own(places)` y ajoute des arbres que la structure a déjà posés, `cycle(i)` change le modèle du ième, `scene()` et `base()` disent ce que
	 * montrent l'une et l'autre, et `buttons()` l'état de « Défaire » et de la question de « Annuler ».
	 */
	private function pose(string $scenario): array {

		return $this->run('
			const road = ({ x }) => Math.abs(x - 40) < 1.5;

			// Un nœud de la feuille, qui en contient d\'autres
			const node = () => {
				const tokens = new Set();
				return { dataset: {}, classList: { toggle: (token, on = tokens.has(token) === false) => on ? tokens.add(token) : tokens.delete(token), add: token => tokens.add(token), remove: token => tokens.delete(token), contains: token => tokens.has(token) }, qs: () => node(), qsa: () => [] };
			};

			Ajax.Query = class {
				constructor(sheet) { this.serve = sheet.serve; }
				url(url) { this.route = (url === "/map/configuration:doCreate") ? "terrain" : url.split(":").pop(); return this; }
				body(values) { this.values = values; return this; }
				fetch() { return this.serve(this.route, this.values, this); }
			};

			const pose = places => {

				const rows = new Map(), sent = [], server = { adopted: false, refused: null, answers: null, shadows: 0, ground: { farm: "mixed", 375: null }, ready: Promise.resolve() };
				const fail = name => ({ __instructions: [["js", [["errors", [[["Decor::" + name]]]]]]] });
				const add = row => { rows.set(++server.last, row); server.adopted = true; return server.last; };
				server.last = 0;

				const serve = async (route, values, query) => {
					const { id, kit, coordinates } = values;
					sent.push([route, (route === "doAdopt") ? kit.length : id ?? kit ?? values.decorGrass]);
					await server.ready;
					if(server.refused === route || server.answers?.shift() === false) { server.refused = null; throw new Error("réseau"); }
					// Une autre fenêtre a supprimé l\'élément ou la parcelle
					if((["doUpdatePosition", "doUpdateEnclosure", "doDelete"].includes(route) && rows.has(id) === false) || (route === "doUpdateDecor" && server.ground[id] === undefined)) { query.status = 404; throw new Error("404"); }
					if(["terrain", "doUpdateDecor"].includes(route)) { server.ground[id ?? "farm"] = values.decorGrass || null; return {}; }
					if(route === "doUpdateEnclosure") { rows.get(id).model = values.model; return { id }; }
					if(route === "doAdopt") return (kit.length === 0) ? fail("default.check") : (server.adopted ? fail("structure.adopted") : { ids: kit.map((name, i) => add({ kit: name, coordinates: coordinates[i] })) });
					if(route === "doCreate") return { id: add({ kit, coordinates }) };
					if(route === "doDelete") { rows.delete(id); return { id }; }
					if(route === "doUpdatePosition") { rows.get(id).coordinates = coordinates; return { id }; }
					if(id.length === 0 || server.adopted === false || [...rows.keys()].some(row => id.includes(row) === false)) return fail("structure.unadopted");
					rows.clear();
					server.adopted = false;
					return {};
				};

				const decor = Object.create(MapSceneDecor.prototype), shape = { width: 4, depth: 4, bad: null };

				Object.assign(decor, {
					active: true, closed: false, frozen: null, held: null, tracing: null, armed: null, selected: null, chosen: null, family: "tree", shownLayer: 0,
					elements: [], fallback: [], journal: [], removals: [], ruined: new Set(), covered: new Set(), covering: null, queue: Promise.resolve(), walkQueued: false,
					terrain: { grass: "mixed", soil: "dark", meadow: "none" }, terrainOpening: { grass: "mixed", soil: "dark", meadow: "none" }, grounds: new Map(), planSeason: 2026,
					zoneTerrains: new Map([[375, { grass: null, soil: null, meadow: null }]]), zoneTerrainOpening: new Map([[375, { grass: null, soil: null, meadow: null }]]), controls: { target: { x: 60, z: -30 } }, fine: {}, say: {}, tiles: [], importTiles: [], terrainGroups: [], scroll: { shade: () => {} },
					layers: { active: 0, isShown: () => true, typeOf: () => null, nameOf: () => "", value: () => "", of: layer => layer, pick: layer => { decor.layers.active = layer; }, suspend: () => null, resume: () => {} },
					build: e => { Object.assign(e, shape, { root: { visible: decor.shows(e) } }); }, drop: e => { e.root = null; }, settle: () => {}, aimTrace: () => {}, keep: () => null, showFine: () => {}, queueBridges: () => {},
					shapeTrace: () => { const { e, points } = decor.tracing; Object.assign(e, shape, { root: {}, p: points[0], trace: points.map(p => ScenePlanGeometry.sub(p, points[0])) }); },
					cost: () => 1, coordinates: ({ x, n }) => [x, n], walked: () => {}, changed: () => { server.shadows++; }, refresh: () => decor.showUndo(), placeTools: () => {}, paintTerrain: () => {}, paintZoneTerrain: () => {}, showTerrain: () => {}, showAreaTerrain: () => {}, setMode: on => { decor.active = on; if(on) decor.journal = []; }
				});
				for(const name of ["sheet", "createTile", "families", "layerHead", "masked", "pipe", "buildingBand", "undoButton", "cancelButton"]) decor[name] = node();
				decor.cancelButton.dataset.confirmGestures = "abandonner ?";
				Object.assign(decor.sheet, { serve, dataset: { unadopted: "refusé", unrestored: "sans réponse" } });

				decor.fallback = places.map(x => MapSceneDecor.element("arbre", { x, n: 0 }));
				decor.fallback.forEach(e => decor.build(e));
				decor.elements.push(...decor.fallback);

				return {
					decor, rows, sent, server,
					// Des arbres de la structure, qui ont leur ligne
					own: xs => { for(const x of xs) { const e = MapSceneDecor.element("arbre", { x, n: 0 }); decor.build(e); e.id = add({ kit: "arbre", coordinates: JSON.stringify([x, 0]) }); decor.elements.push(e); } sent.splice(0); },
					cycle: i => { const e = decor.elements[i], before = decor.describe(e); e.model = (before.model === "b") ? "c" : "b"; decor.update(e, before, decor.describe(e), true); },
					// Ce que la scène montre et ce que la base porte, dans le même format
					scene: () => decor.elements.map(e => [e.id, e.p.x, e.model]).sort((a, b) => a[0] - b[0]),
					base: () => [...rows].map(([id, row]) => [id, JSON.parse(row.coordinates)[0], row.model ?? null]).sort((a, b) => a[0] - b[0]),
					// « Défaire » allumé, « Annuler » avec sa question
					buttons: () => [decor.undoButton.classList.contains("disabled") === false, decor.cancelButton.dataset.confirm !== undefined],
					shown: () => decor.elements.filter(e => e.root.visible).map(e => e.p.x).sort((a, b) => a - b),
					push: (i, by = 1) => { const e = decor.elements[i], before = decor.describe(e); e.p = { ...e.p, x: e.p.x + by }; decor.update(e, before, decor.describe(e), true); },
					plant: () => { decor.arm("arbre", null); decor.land(); },
					trace: points => { decor.arm("chemin", null); decor.tracing.points = points; decor.shapeTrace(); },
					wait: () => { let reply; server.ready = new Promise(resolve => { reply = resolve; }); return reply; },
					refuse: route => { server.refused = route; }
				};

			};

			'.$scenario);

	}

	/**
	 * Joue un scénario sous node avec les fichiers de la scène, et rend ce qu'il émet. `session(elements, answer)` ouvre une pose
	 * sur ces éléments, dont `send()` relève chaque requête dans `sent` et rend `answer(route, values)`, l'id posté par défaut :
	 * seuls les gestes de la séance sont réels, le dessin et la mise en page sont neutres. `element(values)` est un élément du décor
	 * déjà dessiné, et `settled()` attend que les réponses de la file soient lues.
	 */
	private function run(string $scenario): array {

		$script = '
			const directory = '.json_encode(LIME_DIRECTORY).';
			const emit = value => process.stdout.write(JSON.stringify(value));

			(async () => {
				const { readFileSync } = await import("node:fs");
				const vm = await import("node:vm");

				const source = ["base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "base/scene/static/js/swap.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js", "production/map/static/js/sceneDecor.js", "production/map/static/js/sceneDecorDefault.js", "production/map/static/js/sceneLayer.js"].map(file => readFileSync(directory + "/" + file, "utf8")).join("\n");
				const Ajax = {}, alerts = [], Lime = { Alert: { showStaticError: message => alerts.push(message) } };
				const context = vm.createContext({ window: {}, document: { addEventListener: () => {} }, console, queueMicrotask, Ajax, Lime });
				const { MapSceneDecor, ScenePlanGeometry, SceneSwap } = vm.runInContext(source + "\n;({ MapSceneDecor, ScenePlanGeometry, SceneSwap })", context);

				const element = values => ({ id: null, kit: "enclos", area: null, layer: null, building: null, object: null, model: null, hedge: false, gate: null, seed: null, p: { x: 0, n: 0 }, root: {}, bad: null, ...values });

				const session = (elements, answer = (route, values) => values.id) => {

					const decor = Object.create(MapSceneDecor.prototype);

					return Object.assign(decor, {
						active: true,
						closed: false,
						frozen: null,
						tracing: null,
						selected: null,
						chosen: null,
						elements: [...elements],
						journal: [],
						removals: [],
						fallback: [],
						sent: [],
						terrainOpening: {},
						zoneTerrainOpening: new Map(),
						layers: { of: layer => layer },
						send: (route, body) => {
							const values = body();
							if(values === null) {
								return Promise.resolve(null);
							}
							decor.sent.push([route, values]);
							return Promise.resolve(answer(route, values));
						},
						describe: e => ({ p: e.p, model: e.model, hedge: e.hedge, gate: e.gate }),
						build: e => { e.root = {}; },
						drop: e => { e.root = null; },
						select: e => { decor.selected = e; },
						choose: area => { decor.chosen = area; },
						restore: (e, state) => Object.assign(e, state),
						letGo: () => false,
						adopt: () => {},
						queueWalk: () => {},
						refresh: () => {},
						refuseFence: () => {},
						chooseTerrain: () => {},
						setMode: on => { decor.active = on; }
					});

				};

				const settled = () => new Promise(resolve => setTimeout(resolve, 0));

				'.$scenario.'
			})();
		';

		return $this->evalNode($script) ?? [];

	}

}
?>
