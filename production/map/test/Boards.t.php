<?php
namespace map;

/**
 * Les pancartes de parcelle de la scène (`static/js/scene.js`, `MapSceneBoards`), éprouvées sous node telles que le navigateur
 * charge le fichier : toute parcelle a la sienne, y compris celle que des planches serrent de tous côtés, toutes ont la même
 * taille, et un nom qui dépasse de la face passe sur deux lignes dans un corps plus petit, puis se coupe. Leurs places ne dépendent ni du
 * nom des parcelles ni de leur ordre.
 *
 * Aucune écriture, aucune base ouverte : le parcellaire est écrit dans le scénario, en mètres, et la face peinte s'écrit sur une
 * toile esquissée dont la police se mesure en parts du corps.
 *
 * Lancement : dev/test package=map file=Boards
 */
class BoardsTest extends \Test {

	public function testEveryParcelHasItsBoard(): void {

		$result = $this->run('
			// Des planches d’un mètre, au pas de 1,2 m, sur tout le rectangle
			const fill = (x0, n0, x1, n1) => Array.from({ length: Math.floor((n1 - n0) / 1.2) }, (_, i) => ({ origin: { x: x0, n: n0 + i * 1.2 }, u: { x: 1, n: 0 }, w: { x: 0, n: 1 }, length: x1 - x0, width: 1, plot: 0 }));
			const rectangle = (x0, n0, x1, n1) => [{ x: x0, n: n0 }, { x: x1, n: n0 }, { x: x1, n: n1 }, { x: x0, n: n1 }];
			const square = (x, n, half) => rectangle(x - half, n - half, x + half, n + half);
			const field = (name, zone, points) => ({ plot: { name, zone, mode: "open-field" }, points, drawn: true });

			const geometry = {
				beds: [
					// Devant « Devant », sur ses deux côtés tournés vers la caméra
					...fill(105.5, 60, 140, 105), ...fill(95, 60, 105.5, 94.5),
					// Tout autour de « Enclave », à plus de vingt mètres à la ronde, et dessus
					...fill(260, 260, 340, 340),
					// Sur « Trouée » et tout autour, sauf un carré d’herbe devant elle, où ne tient qu’une pancarte, à trois mètres du bord
					...fill(560, 560, 640, 595), ...fill(560, 605, 640, 640), ...fill(560, 595, 601, 605), ...fill(611.5, 595, 640, 605),
					// Sur « Serrée », et rien autour
					...fill(-605, -605, -595, -595),
					// Sur « Lointaine » et à cinq mètres et demi autour
					...fill(-608.5, 591.5, -591.5, 608.5),
					// Sur « Couverte », et rien autour
					...fill(8995, -5, 9005, 5),
					// Sur « Cernée » et à cinq mètres et demi autour
					...fill(9991.5, -8.5, 10008.5, 8.5),
					// Sur « Assiégée » et à cinq mètres et demi autour, puis derrière les places qui lui tournent le dos
					...fill(10991.5, -8.5, 11008.5, 8.5), ...fill(10976, 4, 10981, 9), ...fill(10992, 19, 10998, 24),
					// Une planche de la zone « Zone libre », hors de tout tracé
					{ origin: { x: 4020, n: 20 }, u: { x: 1, n: 0 }, w: { x: 0, n: 1 }, length: 5, width: 1, plot: 29 }
				],
				plots: new Map([
					[1, field("Seule", 1, square(0, 0, 5))],
					[2, field("Devant", 1, square(100, 100, 5))],
					[3, field("Enclave", 1, square(300, 300, 3))],
					[4, field("Miette", 1, [{ x: 500, n: 500 }, { x: 500.3, n: 500 }, { x: 500.3, n: 500.3 }])],
					[5, { plot: { name: "Abri", zone: 1, mode: "greenhouse" }, points: square(-100, -100, 5), drawn: true }],
					// « Mitoyenne » touche une voisine sur chacun de ses deux côtés tournés vers la caméra
					[6, field("Mitoyenne", 1, square(-200, 200, 5))],
					[7, field("Est", 1, square(-185, 200, 10))],
					[8, field("Sud", 1, square(-200, 185, 10))],
					[9, field("Trouée", 1, square(600, 600, 3))],
					// « Serrée » a une voisine à six mètres de chacun de ses côtés, et à cinq mètres et demi au couchant
					[10, field("Serrée", 1, square(-600, -600, 5))],
					[11, field("Levant", 1, rectangle(-589, -640, -560, -560))],
					[12, field("Couchant", 1, rectangle(-640, -640, -610.5, -560))],
					[13, field("Midi", 1, rectangle(-611, -640, -589, -611))],
					[14, field("Nord", 1, rectangle(-611, -589, -589, -560))],
					[15, field("Lointaine", 1, square(-600, 600, 3))],
					// « Bordée » a une voisine à 2,7 m de chacun de ses deux côtés tournés vers la caméra : une place à 1,5 m d’elle
					// y est à 1,2 m de la voisine
					[16, field("Bordée", 1, square(1000, 0, 5))],
					[17, field("Bord est", 1, rectangle(1007.7, -5, 1017.7, 5))],
					[18, field("Bord sud", 1, rectangle(995, -17.7, 1005, -7.7))],
					// « Jumelle » et sa voisine sont côte à côte face à la caméra, à moins d’une largeur de pancarte
					[19, field("Jumelle", 1, square(2000, 0, 1))],
					[20, field("Jumelle bis", 1, square(2003, 3, 1))],
					// « Voisin abri » a un abri à un mètre et demi de son côté le plus proche de la caméra
					[21, field("Voisin abri", 1, rectangle(-111.5, -102, -105.5, -98))],
					// « Dedans » est tracée dans une zone qui fait parcelle elle aussi, avec les deux voisines de « Bordée »
					[22, field("Dedans", 4, square(4000, 0, 5))],
					[23, field("Dedans est", 4, rectangle(4007.7, -5, 4017.7, 5))],
					[24, field("Dedans sud", 4, rectangle(3995, -17.7, 4005, -7.7))],
					// « Vitrée » a un abri en bande à un mètre de ses deux côtés tournés vers la caméra, « Éloignée » un anneau d’abris d’un à six mètres
					[25, field("Vitrée", 1, square(5000, 0, 5))],
					[26, field("Éloignée", 1, square(6000, 0, 5))],
					// « Losange » présente à la caméra un côté dont toutes les places sont à la même distance d’elle
					[27, field("Losange", 1, [{ x: 7000, n: -5 }, { x: 7005, n: 0 }, { x: 7000, n: 5 }, { x: 6995, n: 0 }])],
					// Une parcelle tracée sans nom
					[28, field(null, 1, square(8000, 0, 5))],
					[29, { plot: { name: "Non tracée", zone: 4, mode: "open-field" }, points: [], drawn: false }],
					...[rectangle(5005.5, -6, 5007, 6), rectangle(4994, -7, 5007, -5.5), rectangle(5988.5, -11.5, 5994, 11.5), rectangle(6006, -11.5, 6011.5, 11.5), rectangle(5994, -11.5, 6006, -6), rectangle(5994, 6, 6006, 11.5)].map((points, i) => [30 + i, { plot: { name: "Abri " + i, zone: 1, mode: "greenhouse" }, points, drawn: true }]),
					[40, field("Couverte", 1, square(9000, 0, 5))],
					// « Cernée » a une voisine contre chacun de ses deux côtés qui tournent le dos à la caméra, sur treize mètres
					[41, field("Cernée", 1, square(10000, 0, 3))],
					[42, field("Cerne ouest", 1, rectangle(9984, -4, 9997, 4))],
					[43, field("Cerne nord", 1, rectangle(9996, 3, 10004, 16))],
					// « Assiégée » a une voisine contre chacun de ses deux côtés tournés vers la caméra, et toute place y cache des planches
					[44, field("Assiégée", 1, square(11000, 0, 3))],
					[45, field("Siège est", 1, rectangle(11003, -4, 11016, 4))],
					[46, field("Siège sud", 1, rectangle(10996, -16, 11004, -3))],
					// « Coincée » et « Reculée » sont cernées d’abris qui ne leur laissent que deux places, à 1,5 m et à 3 m devant elles.
					// La pancarte de « Gêneuse » recouvre la première à la taille où une place se juge, et la seconde à la plus grande
					// taille seulement ; celle de « Devancière » ne recouvre que la première, et à la plus grande taille seulement. « Frôlée »
					// est cernée de même, et la pancarte de « Frôleuse » recouvre ses deux places à la plus grande taille, la seconde moins.
					// « Bouchée » n’a que la place à 1,5 m, que la pancarte de « Boucheuse » recouvre à la taille où une place se juge
					[47, field("Gêneuse", 1, square(11997.65, -2.6, .5))],
					[48, field("Coincée", 1, square(12000, 0, 1))],
					[49, field("Devancière", 1, square(12995.18, 9.07, .5))],
					[50, field("Reculée", 1, square(13000, 0, 1))],
					[51, field("Frôleuse", 1, square(13996.24, 8.01, .5))],
					[52, field("Frôlée", 1, square(14000, 0, 1))],
					[53, field("Boucheuse", 1, square(14997.65, -2.6, .5))],
					[54, field("Bouchée", 1, square(15000, 0, 1))],
					...[[12000, 4.5], [13000, 4.5], [14000, 4.5], [15000, 3]].flatMap(([x, second], at) => [rectangle(x + 2.2, .25, x + 6.2, 1), rectangle(x + 2.2, -1, x + 6.2, -.25), rectangle(x + second, -.25, x + 6.2, .25), rectangle(x - 1, -6.2, x + 1, -2), rectangle(x - 1, 2, x + 1, 6.2), rectangle(x - 6.2, -1, x - 2, 1)].map((points, i) => [60 + at * 6 + i, { plot: { name: "Abri de coin " + i, zone: 1, mode: "greenhouse" }, points, drawn: true }]))
				]),
				zones: new Map([[1, square(150, 150, 500)], [2, square(-300, 300, 20)], [3, []], [4, square(4000, 0, 30)]]),
				height: () => 0,
				relief: null
			};

			const plan = {
				plots: [...geometry.plots.values()].map(({ plot }) => ({ ...plot, coordinates: [] })),
				zones: [{ id: 1, name: "Zone des parcelles" }, { id: 2, name: "Zone nue" }, { id: 3, name: "Zone sans contour" }, { id: 4, name: "Zone libre" }]
			};

			const parent = new THREE.Group();
			const boards = new MapSceneBoards({ THREE, addons, plan, geometry, camera, controls, decor: { elements: [] }, parent, gradientMap: null });

			const sizes = zoom => {
				camera.zoom = zoom;
				boards.frame(camera, controls);
				return boards.boards.map(({ board }) => board.scale.x);
			};

			const G = ScenePlanGeometry;
			const toCamera = G.norm({ x: 1, n: -1 });
			const front = (index, center) => G.dot(G.sub(boards.boards[index].base, center), toCamera);

			const adjoining = boards.boards[4].base;

			// À quelle distance du bord de sa parcelle une pancarte est plantée
			const gap = (index, id) => Math.round(MapSceneBoards.distance(boards.boards[index].base, geometry.plots.get(id).points) * 1000) / 1000;

			// De combien le pied d’une pancarte s’écarte de la place où elle est plantée
			const stepped = (zoom, index) => {
				camera.zoom = zoom;
				boards.frame(camera, controls);
				const { board, base } = boards.boards[index];
				return Math.round(Math.hypot(board.position.x - base.x, -board.position.z - base.n) * 1000) / 1000;
			};

			emit({
				bordered: front(14, { x: 1000, n: 0 }),
				squeezed: front(8, { x: -600, n: -600 }),
				covered: [front(26, { x: 9000, n: 0 }), gap(26, 40)],
				besieged: [front(30, { x: 11000, n: 0 }), gap(30, 44), [45, 46].some(id => G.inside(boards.boards[30].base, geometry.plots.get(id).points))],
				squeezedAt: boards.boards[8].base,
				ringedIn: [front(27, { x: 10000, n: 0 }), gap(27, 41), [42, 43].some(id => G.inside(boards.boards[27].base, geometry.plots.get(id).points))],
				sheltered: G.inside(boards.boards[19].base, geometry.plots.get(5).points),
				within: front(20, { x: 4000, n: 0 }),
				glazed: gap(23, 25),
				ringed: gap(24, 26),
				diamond: [Math.round(boards.boards[25].base.x * 1000) / 1000, Math.round(boards.boards[25].base.n * 1000) / 1000],
				cornered: [gap(34, 48), front(34, { x: 12000, n: 0 }) > 0],
				receded: [gap(36, 50), front(36, { x: 13000, n: 0 }) > 0],
				brushed: [gap(38, 52), front(38, { x: 14000, n: 0 }) > 0],
				plugged: gap(40, 54),
				twins: [G.norm({ x: 1, n: 1 }), toCamera].map(axis => Math.round(Math.abs(G.dot(G.sub(boards.boards[18].base, boards.boards[17].base), axis)) * 1000) / 1000),
				stepped: [stepped(1, 0), stepped(20, 0)],
				names: written,
				lent: [7, 8].some(id => G.inside(adjoining, geometry.plots.get(id).points)),
				adjoining: Math.hypot(adjoining.x + 200, adjoining.n - 200),
				meshes: parent.children.length,
				far: sizes(1),
				near: sizes(20),
				// De quel côté de sa parcelle la pancarte est plantée : positif, entre elle et la caméra
				front: { alone: front(0, { x: 0, n: 0 }), behind: front(1, { x: 100, n: 100 }) },
				enclosed: { away: G.length(G.sub(boards.boards[2].base, { x: 300, n: 300 })), front: front(2, { x: 300, n: 300 }) },
				pierced: boards.boards[7].base,
				gaps: { alone: gap(0, 1), behind: gap(1, 2), squeezed: gap(8, 10), distant: gap(13, 15) },
				crumb: boards.boards[3].base
			});
		');

		$this->assertEquals(['Seule', 'Devant', 'Enclave', 'Miette', 'Mitoyenne', 'Est', 'Sud', 'Trouée', 'Serrée', 'Levant', 'Couchant', 'Midi', 'Nord', 'Lointaine', 'Bordée', 'Bord est', 'Bord sud', 'Jumelle', 'Jumelle bis', 'Voisin abri', 'Dedans', 'Dedans est', 'Dedans sud', 'Vitrée', 'Éloignée', 'Losange', 'Couverte', 'Cernée', 'Cerne ouest', 'Cerne nord', 'Assiégée', 'Siège est', 'Siège sud', 'Gêneuse', 'Coincée', 'Devancière', 'Reculée', 'Frôleuse', 'Frôlée', 'Boucheuse', 'Bouchée', 'Zone nue', 'Zone libre'], $result['names'], "chaque parcelle de plein champ tracée et chaque zone sans parcelle a sa pancarte, pas l'abri, ni la zone qui porte des parcelles, ni la parcelle sans nom");
		$this->assertEquals(43, $result['meshes'], 'une pancarte dans la scène par nom écrit');

		$this->assertEquals([3], array_values(array_unique($result['far'])), 'vue de loin, toutes les pancartes ont la même taille, la plus grande');
		$this->assertEquals([1], array_values(array_unique($result['near'])), 'vue de près, toutes ont la même taille');

		$this->assertEquals(6.364, round($result['front']['alone'], 3), 'une parcelle dégagée plante sa pancarte devant elle, à la place la plus proche de la caméra');
		$this->assertEquals(1.5, $result['gaps']['alone'], 'au plus court des écarts quand rien n\'est caché');
		$this->assertTrue($result['front']['behind'] < 0, 'une parcelle dont le devant est couvert de planches plante la sienne sur un autre côté : '.$result['front']['behind']);
		$this->assertEquals(1.5, $result['gaps']['behind'], 'au plus court de ses écarts, sans passer aux plus longs');

		$this->assertEquals(3, $result['gaps']['squeezed'], 'une parcelle dont toute place dégagée est plus près d\'une voisine prend la moins disputée, plutôt que de cacher ses planches');
		$this->assertTrue($result['squeezed'] < 0, 'derrière elle, où elle ne cache rien : '.$result['squeezed']);
		$this->assertEquals([-3.889, 3], [round($result['covered'][0], 3), $result['covered'][1]], 'une parcelle plantée jusqu\'au bord porte sa pancarte derrière elle, au premier écart où elle n\'écrase rien : devant, à la taille où une place se juge, elle cacherait ses planches');
		$this->assertEquals([11.667, 12, FALSE], [round($result['ringedIn'][0], 3), $result['ringedIn'][1], $result['ringedIn'][2]], 'une parcelle dont toute place dégagée est chez une voisine plante la sienne devant elle, quitte à cacher ses planches, plutôt que chez la voisine');
		$this->assertEquals([-9.546, 12, FALSE], [round($result['besieged'][0], 3), $result['besieged'][1], $result['besieged'][2]], 'une parcelle dont toute place cache des planches plante la sienne hors de chez ses voisines, même derrière elle');
		$this->assertEquals(-592, $result['squeezedAt']['n'], 'entre deux places disputées, celle dont la voisine est la plus loin');
		$this->assertEquals(12, $result['gaps']['distant'], 'une parcelle cernée de planches plante la sienne au premier des grands écarts qui n\'en cache aucune');

		$this->assertEquals(-2.828, round($result['bordered'], 3), 'une place plus près d\'une voisine que de sa parcelle n\'est pas la sienne, même hors du terrain de la voisine : la pancarte passe derrière');
		$this->assertEquals([9.546, 2.475], $result['twins'], 'deux pancartes de parcelles voisines ne se recouvrent pas à leur plus grande taille : côte à côte face à la caméra, elles s\'écartent de plus des 8,4 mètres de leur largeur');
		$this->assertEquals([3, TRUE], $result['cornered'], 'une place qui recouvre une autre pancarte à la taille où elle se juge n\'en est pas une, et celle qui ne la recouvre qu\'à la plus grande taille sert avant les grands écarts');
		$this->assertEquals([3, TRUE], $result['receded'], 'entre deux places près de la parcelle, celle qui ne recouvre aucune pancarte à la plus grande taille, même plus loin');
		$this->assertEquals([3, TRUE], $result['brushed'], 'entre deux places qui en recouvrent une autre à la plus grande taille, celle qui la recouvre le moins');
		$this->assertEquals(8, $result['plugged'], 'une parcelle dont la seule place proche recouvre une autre pancarte à la taille où elle se juge plante la sienne au premier des grands écarts');
		$this->assertEquals([0, 0], $result['stepped'], 'une pancarte grossit depuis son pied, qui reste où il est planté, de loin comme de près');

		$this->assertTrue($result['sheltered'] === FALSE, 'une place sous un abri voisin n\'en est pas une, même la plus proche de la caméra');
		$this->assertEquals(-2.828, round($result['within'], 3), 'la zone qui entoure une parcelle n\'est pas sa voisine, les parcelles d\'à côté le restent');
		$this->assertEquals(3, $result['glazed'], 'un côté tourné vers la caméra garde la pancarte à son écart suivant, plutôt qu\'un autre côté au plus court');
		$this->assertEquals(8, $result['ringed'], 'le premier des grands écarts sert avant le second');
		$this->assertEquals([7003.561, -3.561], $result['diamond'], 'à écart et distance de la caméra égaux, la pancarte se plante au milieu du côté');

		$this->assertTrue($result['lent'] === FALSE, 'une parcelle dont le devant touche ses voisines plante sa pancarte hors de leur terrain');
		$this->assertTrue($result['adjoining'] < 20, 'et la garde près d\'elle : '.$result['adjoining']);

		$this->assertEquals(['x' => 604.5, 'n' => 598.5], $result['pierced'], 'une parcelle dont toute place cache des planches plante la sienne là où elle n\'en écrase aucune, à la taille où une place se juge');

		$this->assertEquals(4.743, round($result['enclosed']['away'], 3), 'une parcelle sans aucune place libre plante la sienne à la première place essayée, au plus court des écarts');
		$this->assertTrue($result['enclosed']['front'] > 0, 'devant elle : '.$result['enclosed']['front']);
		$this->assertEquals([500.2, 500.1], [round($result['crumb']['x'], 3), round($result['crumb']['n'], 3)], "un contour sans côté où se planter porte sa pancarte en son milieu");

	}

	/**
	 * Une mare retirée referme le sol sous une pancarte : elle s'y repose à l'image suivante, la vue n'ayant pas bougé.
	 */
	public function testABoardFollowsTheGroundThatMoves(): void {

		$result = $this->run('
			let level = 0;
			const board = new THREE.Object3D();
			board.position.set(12, 0, -7);
			const boards = Object.assign(Object.create(MapSceneBoards.prototype), { yaw: null, scale: null, ground: { relief: {}, height: () => level }, boards: [{ board, base: { x: 12, n: 7 } }] });
			const seen = [], look = () => { boards.frame(camera, controls); seen.push(board.position.y); };
			look();
			level = -1.5;
			look();
			boards.reseat();
			look();
			emit(seen);
		');

		$this->assertEquals([0, -1.5], [$result[0] ?? NULL, $result[2] ?? NULL], 'elle descend avec le sol');
		$this->assertEquals(0, $result[1] ?? NULL, 'sans rien relire tant que ni la vue ni le sol ne change');

	}

	public function testLines(): void {

		$result = $this->run('
			// Onze caractères tiennent sur la toile esquissée
			const fits = name => Array.from(name).length <= 11;

			// Ce qu’une face porte : ses lignes, leur corps, et l’encre de la première à la dernière, en points de la toile
			const face = (name, advance = .5) => {

				metrics.advance = advance;
				const from = written.length;

				MapSceneBoards.texture(THREE, name, 512, 184);

				const lines = written.slice(from);
				const size = body(fonts[from]);
				const top = heights[from] - ink(lines[0], fonts[from]).ascent;
				const bottom = heights[written.length - 1] + ink(lines[lines.length - 1], fonts[from]).descent;

				return {
					lines,
					size: Math.round(size * 100) / 100,
					sizes: new Set(fonts.slice(from)).size,
					top: Math.round(top * 100) / 100,
					bottom: Math.round(bottom * 100) / 100,
					middle: Math.round((top + bottom) / 2 * 100) / 100,
					leading: (lines.length === 2) ? Math.round((heights[from + 1] - heights[from]) / size * 1000) / 1000 : null,
					// Ce qui sépare le bas de l’encre de la première ligne du haut de celle de la seconde
					between: (lines.length === 2) ? Math.round((heights[from + 1] - ink(lines[1], fonts[from]).ascent - heights[from] - ink(lines[0], fonts[from]).descent) * 100) / 100 : null
				};

			};

			emit({
				short: face("Jardin 3"),
				long: face("Le jardin des vignes"),
				capitals: face("CHAMP DU HAUT"),
				accents: face("Égypte et Épire"),
				endless: face("Le grand jardin des topinambours du bas"),
				// La chasse de quatre polices, de la plus étroite à la plus large : Ubuntu, Arial, Noto Sans, DejaVu Sans
				typefaces: [.5, .517, .523, .603].map(advance => face("Le jardin des vignes", advance).lines),
				wide: [.5, .517].map(advance => face("Poulailler", advance)),
				lines: ["Parcelle 12", "Parcelle 123", "Le jardin des vignes", "Un deux trois", "Le grand jardin des topinambours du bas", "Topinambours", "🥕🥕🥕🥕🥕🥕🥕🥕🥕🥕🥕🥕", ""].map(name => MapSceneBoards.lines(name, fits)),
				// Une toile qui mesure les unités de code, deux par carotte, et en laisse tenir vingt et une : dix carottes et demie
				halves: MapSceneBoards.lines("🥕🥕🥕🥕🥕🥕🥕🥕🥕🥕🥕🥕", name => name.length <= 21).map(line => line.length),
				shortened: ["Parcelle 12", "Parcelle 123", "Le jardin des", ""].map(name => MapSceneBoards.shorten(name, fits)),
				nothing: MapSceneBoards.shorten("Jardin", () => false)
			});
		');

		$this->assertEquals([['Jardin 3'], 95.68], [$result['short']['lines'], $result['short']['size']], 'un nom qui tient sur une ligne s\'écrit en 95 points sur une face de 184');
		$this->assertEquals(92, $result['short']['middle'], 'au milieu de la face');

		$this->assertEquals([['Le jardin', 'des vignes'], 77.28, 1], [$result['long']['lines'], $result['long']['size'], $result['long']['sizes']], 'un nom plus long s\'écrit en entier sur deux lignes, en 77 points l\'une et l\'autre');
		$this->assertEquals(92, $result['long']['middle'], 'deux lignes se centrent sur leur encre, du haut de la première au bas de la seconde');
		$this->assertTrue($result['long']['between'] >= 4, 'le jambage de la première ligne ne touche pas la seconde : '.$result['long']['between']);

		$this->assertEquals(0.95, $result['capitals']['leading'], 'deux lignes sans jambage ni accent se suivent à 0,95 corps');

		$this->assertTrue($result['accents']['size'] < 77.28, 'deux lignes dont l\'encre ne tient pas dans le cadre s\'écrivent plus petit : '.$result['accents']['size']);
		$this->assertEquals([14, 170, 4], [$result['accents']['top'], $result['accents']['bottom'], $result['accents']['between']], 'jusqu\'à tenir dans le cadre sans se toucher');

		$this->assertEquals(['Le grand', 'jardin des…'], $result['endless']['lines'], 'un nom qui ne tient pas en deux lignes de 77 points se coupe sur la seconde');

		$this->assertEquals(array_fill(0, 4, ['Le jardin', 'des vignes']), $result['typefaces'], 'le nom tient en entier quelle que soit la police que le poste donne à la face');
		$this->assertEquals([95.68, 77.28], array_column($result['wide'], 'size'), 'une ligne plus large que 94 % de la face passe au petit corps, même si elle tient dans la face');
		$this->assertEquals([['Poulailler'], ['Poulailler']], array_column($result['wide'], 'lines'), 'sans se couper');

		$this->assertEquals([
			['Parcelle 12'],
			['Parcelle', '123'],
			['Le jardin', 'des vignes'],
			// Au plus égal quand plusieurs partages tiennent
			['Un deux', 'trois'],
			// La première ligne prend tout ce qui tient, seule la seconde se coupe
			['Le grand', 'jardin des…'],
			// Un mot plus long que la face se partage là où elle s'arrête
			['Topinambour', 's'],
			['🥕🥕🥕🥕🥕🥕🥕🥕🥕🥕🥕', '🥕'],
			['']
		], $result['lines']);

		$this->assertEquals([20, 4], $result['halves'], 'aucun signe n\'est coupé en deux : la ligne s\'arrête à dix carottes entières');

		// L'espace qui précèderait la coupe tombe
		$this->assertEquals(['Parcelle 12', 'Parcelle 1…', 'Le jardin…', ''], $result['shortened']);

		$this->assertEquals('…', $result['nothing'], 'un nom dont rien ne tient se réduit au signe de coupe');

	}

	public function testReads(): void {

		$result = $this->run('
			const rectangle = (x0, n0, x1, n1) => [{ x: x0, n: n0 }, { x: x1, n: n0 }, { x: x1, n: n1 }, { x: x0, n: n1 }];

			const pose = parcels => {

				const plots = new Map(parcels.map(([name, points], i) => [i + 1, { plot: { name, zone: 1, mode: "open-field" }, points, drawn: true }]));

				const boards = new MapSceneBoards({
					THREE, addons, camera, controls, decor: { elements: [] }, parent: new THREE.Group(), gradientMap: null,
					plan: { plots: [...plots.values()].map(({ plot }) => ({ ...plot, coordinates: [] })), zones: [] },
					geometry: { beds: [], plots, zones: new Map(), height: () => 0, relief: null }
				});

				return boards.boards.map(({ base }) => [Math.round(base.x * 100) / 100, Math.round(base.n * 100) / 100]);

			};

			emit({
				// Une bande de 2 m devant une grande parcelle : dressée devant le milieu de la bande, la face monte jusque sur la grande
				behind: pose([["Bande", rectangle(0, 0, 10, 2)], ["Fond", rectangle(0, 5, 10, 15)]]),
				// La même, cernée : aucune place ne laisse la face hors de la grande
				ringed: pose([["Bande", rectangle(0, 0, 10, 2)], ["Fond", rectangle(-20, 2.6, 30, 15)], ["Gauche", rectangle(-12, -12, -2, 2)], ["Droite", rectangle(12, -12, 22, 2)]])
			});
		');

		$this->assertEquals([2.5, -1.5], $result['behind'][0], 'une pancarte dont la face se lirait aussi sur une voisine prend la première place où elle ne se lit que sur sa parcelle');
		$this->assertEquals([7.5, -1.5], $result['ringed'][0], 'faute d\'une telle place, elle garde la première dégagée');

	}

	/**
	 * Un arbre du décor n'a pas de pancarte sous lui, ni derrière lui, où son houppier en cacherait le pied. Quand toutes les places sont sous un
	 * arbre, la pancarte prend celle où son nom se lit le mieux, de près comme de loin.
	 */
	public function testNoBoardUnderNorBehindATree(): void {

		$result = $this->run('
			// Une parcelle seule, et des arbres de quatre mètres au sol et de six de haut
			const points = [{ x: -5, n: -5 }, { x: 5, n: -5 }, { x: 5, n: 5 }, { x: -5, n: 5 }];

			// Un volume plein, de `foot` à `height` mètres du sol, tourné de `angle`, sur un sol à `ground` mètres
			const volume = (kit, family, { x, n, width = 4, depth = 4, foot = 0, height = 6, angle = 0, ground = 0 }) => {

				const root = new THREE.Group();
				root.add(new THREE.Mesh(new THREE.BoxGeometry(width, height - foot, depth).translate(0, (foot + height) / 2, 0), new THREE.MeshBasicMaterial()));
				root.position.set(x, ground, -n);
				root.rotation.y = angle;

				return { kit, def: { family }, p: { x, n }, angle, width, depth, height, root };

			};
			const tree = (x, n, options) => volume("chene", "tree", { x, n, ...options });

			const wood = Array.from({ length: 121 }, (_, i) => tree(-20 + 4 * (i % 11), -20 + 4 * Math.floor(i / 11)));

			// `only` : les seules places qu\'une serre ne tient pas, de toutes celles que la parcelle essaie
			const glass = only => [-1, 1].flatMap(side => [6.5, 8, 10, 13, 17].flatMap(out => [-2.5, 0, 2.5].flatMap(k => [[side * out, k], [k, side * out]])))
				.filter(([x, n]) => only.some(place => place[0] === x && place[1] === n) === false)
				.map(([x, n], i) => [i + 2, { plot: { id: i + 2, zone: 1, mode: "greenhouse" }, points: [{ x: x - .1, n: n - .1 }, { x: x + .1, n: n - .1 }, { x: x + .1, n: n + .1 }, { x: x - .1, n: n + .1 }], drawn: true }]);

			const pose = (elements, { beds = [], zoom = 1, aim = [0, 0, 0], only = null, next = [], height = () => 0 } = {}) => {

				const [{ base }] = new MapSceneBoards({
					THREE, addons, camera: { position: new THREE.Vector3(...aim).addScalar(300), zoom }, controls: { target: new THREE.Vector3(...aim) }, decor: { elements }, parent: new THREE.Group(), gradientMap: null,
					plan: { plots: [{ name: "Seule", zone: 1, mode: "open-field", coordinates: [] }], zones: [] },
					geometry: { beds, plots: new Map([[1, { plot: { id: 1, name: "Seule", zone: 1, mode: "open-field" }, points, drawn: true }], ...next, ...((only === null) ? [] : glass(only))]), zones: new Map(), height, relief: null }
				}).boards;

				return [base.x, base.n];

			};

			// Trois places loin l\'une de l\'autre, dans l\'ordre où elles s\'essaient, et un volume dressé `away` mètres devant l\'une d\'elles, `aside`
			// mètres à sa droite
			const places = [[2.5, -6.5], [10, 2.5], [-10, -2.5]], [first, second, last] = places;
			const before = ([x, n], away, { aside = 0, ...options }) => tree(x + (away + aside) * Math.SQRT1_2, n - (away - aside) * Math.SQRT1_2, { angle: Math.PI / 4, ...options });

			const screen = (place, away = 2) => before(place, away, { width: 10, depth: 1, height: 14 });
			const trunk = (place, width = .6) => before(place, 2, { width, depth: .6, height: 14 });
			// Quatre mètres de haut : de près il cache toute la face, qui le dépasse quand elle a grandi
			const bush = place => before(place, 2, { width: 6, depth: 1, height: 4 });
			// De quatre à neuf mètres de haut : de près la face se lit dessous, et il la cache toute quand elle a grandi
			const crown = place => before(place, 1, { width: 12, depth: 1, foot: 4, height: 9 });
			// Un arbre de part et d\'autre de la place, d\'une seule pièce sans index : une souche basse devant elle, un mur derrière
			const astride = place => {
				const e = before(place, 0, { width: 10, depth: 4.4, height: 14 });
				const [stump, wall] = [[.6, 1, 2], [10, 14, -2]].map(([width, height, z]) => new THREE.BoxGeometry(width, height, .4).translate(0, height / 2, z).toNonIndexed().attributes.position.array);
				e.root.children[0].geometry = new THREE.BufferGeometry().setAttribute("position", new THREE.BufferAttribute(Float32Array.from([...stump, ...wall]), 3));
				return e;
			};
			// Un tronc de part et d\'autre de la place, trop loin d\'elle pour la cacher, leurs sommets mêlés : seul l\'index dit quelles faces ils
			// forment, et des faces lues sommet après sommet iraient d\'un tronc à l\'autre en travers de la pancarte
			const indexed = place => {
				const e = before(place, 2, { width: 10, depth: .6, height: 14 });
				const trunks = [-5, 5].map(x => new THREE.BoxGeometry(.4, 14, .4).translate(x, 7, 0));
				const corners = Array.from({ length: 24 }, (_, i) => trunks.flatMap(({ attributes: { position } }) => [position.getX(i), position.getY(i), position.getZ(i)])).flat();
				e.root.children[0].geometry = new THREE.BufferGeometry().setAttribute("position", new THREE.BufferAttribute(Float32Array.from(corners), 3)).setIndex(trunks.flatMap(({ index }, side) => Array.from(index.array, i => i * 2 + side)));
				return e;
			};
			const three = (elements, view = {}) => pose(elements, { only: places, ...view });
			// Un sol qui monte vers le fond, de cinquante-sept centimètres par mètre, et un volume posé dessus
			const slope = (x, n) => 8 + .4 * (n - x);
			const onSlope = ({ p, width, depth, height, angle }) => tree(p.x, p.n, { width, depth, height, angle, ground: slope(p.x, p.n) });
			const patch = (id, [x, n]) => [id, { plot: { id, name: "Voisine", zone: 1, mode: "open-field" }, points: [{ x: x - 1, n: n - 1 }, { x: x + 1, n: n - 1 }, { x: x + 1, n: n + 1 }, { x: x - 1, n: n + 1 }], drawn: true }];

			emit({
				clear: pose([]),
				under: pose([tree(2.5, -6.5)]),
				behind: pose([tree(7.5, -11.5)]),
				wood: pose(wood),
				// Une planche sur la première place
				bed: pose(wood, { beds: [{ origin: { x: 1, n: -7 }, u: { x: 1, n: 0 }, w: { x: 0, n: 1 }, length: 3, width: 1, plot: 0 }] }),
				three: [three([]), three([screen(first), trunk(second), screen(last)]), three([screen(first, 6), screen(second), trunk(last)])],
				// Un mur derrière la dernière place : il la touche presque et n\'en cache rien
				back: three([trunk(first), screen(second), screen(last, -2)]),
				astride: three([astride(first), trunk(second), screen(last)]),
				indexed: three([indexed(first), trunk(second), screen(last)]),
				close: three([bush(first), screen(second), trunk(last)]),
				far: three([crown(first), screen(second), trunk(last)]),
				// La vue d\'une autre semaine, plus serrée et sur un autre coin
				framed: three([crown(first), screen(second), trunk(last)], { zoom: 9, aim: [40, 0, -25] }),
				// La deuxième place, la moins cachée, tombe chez une voisine
				next: three([screen(first), trunk(second), trunk(last, 1.5)], { next: [[99, { plot: { id: 99, name: "Voisine", zone: 1, mode: "open-field" }, points: [{ x: 9, n: 1 }, { x: 14, n: 1 }, { x: 14, n: 4 }, { x: 9, n: 4 }], drawn: true }]] }),
				// Toutes chez une voisine
				lodged: three([screen(first), trunk(second), screen(last)], { next: places.map((place, i) => patch(99 + i, place)) }),
				// Quatre mètres devant, un volume dont la cime se dessine sous la face
				low: three([before(first, 4, { width: 10, depth: 1, height: 3.8 }), trunk(second), screen(last)]),
				// Un volume devant la moitié droite de la face, puis devant la gauche
				half: [1, -1].map(side => three([before(first, 2, { width: 1.6, depth: .6, height: 14, aside: side }), trunk(second), screen(last)])),
				// Un mur de biais, qui passe devant la face d\'un côté et derrière elle de l\'autre
				across: three([tree(...first, { width: 14, depth: .4, height: 14, angle: Math.PI / 2 }), trunk(second), screen(last)]),
				// Un volume large, planté au-delà du bord de la face, à droite puis à gauche
				wide: [5, -5].map(aside => three([before(first, 2, { width: 8.8, depth: .6, height: 14, aside }), trunk(second), screen(last)])),
				// Dix mètres devant, un volume dont seul le haut se dessine sur la face
				tall: three([before(first, 10, { width: 10, depth: 1, height: 13 }), trunk(second), screen(last)]),
				// Trois mètres plus bas sur la pente, un volume qui cacherait la face à plat, et le même sur un sol plat
				slope: three([before(first, 3, { width: 10, depth: 1, height: 5 }), trunk(second), screen(last)].map(onSlope), { height: slope }),
				flat: three([before(first, 3, { width: 10, depth: 1, height: 5 }), trunk(second), screen(last)]),
				// Une clôture contre la dernière place, qu\'aucun arbre ne touche
				fence: three([trunk(first), trunk(second), { kit: "cloture", def: { family: "fence" }, p: { x: -9, n: -6 }, path: [{ x: 0, n: 0 }, { x: 0, n: 7 }], thick: .2 }])
			});
		');

		$this->assertEquals([2.5, -6.5], $result['clear'], 'sans arbre, la pancarte se plante devant la parcelle');
		$this->assertEquals([6.5, 0], $result['under'], 'un arbre à cette place l\'en écarte, de deux mètres au moins');
		$this->assertEquals([6.5, -2.5], $result['behind'], 'un arbre devant cette place, vu de la caméra, aussi');
		$this->assertEquals([2.5, -6.5], $result['wood'], 'au milieu d\'un bois qui la cache partout autant, la parcelle garde la première place essayée');
		$this->assertEquals([6.5, -2.5], $result['bed'], 'et la suivante quand une planche tient la première');
		$this->assertEquals([[2.5, -6.5], [10, 2.5], [-10, -2.5]], $result['three'], 'de trois places, celle qu\'un tronc cache à peine, où qu\'elle vienne dans l\'ordre des essais');
		$this->assertEquals([-10, -2.5], $result['back'], 'ou devant un arbre, qui ne la cache pas');
		$this->assertEquals([2.5, -6.5], $result['astride'], 'un arbre qui l\'entoure ne la cache que par ce qui passe devant elle');
		$this->assertEquals([2.5, -6.5], $result['indexed'], 'entre deux troncs dont les faces se lisent par leur index, rien ne la cache');
		$this->assertEquals([-10, -2.5], $result['close'], 'plutôt derrière un tronc que derrière un buisson qui la cache de près');
		$this->assertEquals([-10, -2.5], $result['far'], 'ou que sous un houppier qui la cache quand elle a grandi');
		$this->assertEquals($result['far'], $result['framed'], 'la même quand la vue s\'ouvre ailleurs et de plus près');
		$this->assertEquals([-10, -2.5], $result['next'], 'plutôt chez elle, plus cachée, que chez une voisine');
		$this->assertEquals([10, 2.5], $result['lodged'], 'et la moins cachée quand elles sont toutes chez une voisine');
		$this->assertEquals([2.5, -6.5], $result['low'], 'derrière un arbre dont la cime se dessine sous sa face, elle se lit toute');
		$this->assertEquals([[10, 2.5], [10, 2.5]], $result['half'], 'un arbre de côté cache la moitié du nom, à droite comme à gauche, et un tronc en cache moins');
		$this->assertEquals([10, 2.5], $result['across'], 'un mur de biais la cache par le côté qui passe devant elle');
		$this->assertEquals([[10, 2.5], [10, 2.5]], $result['wide'], 'un arbre planté à côté d\'elle la cache par sa largeur');
		$this->assertEquals([10, 2.5], $result['tall'], 'un arbre planté loin devant elle la cache par sa hauteur');
		$this->assertEquals([[2.5, -6.5], [10, 2.5]], [$result['slope'], $result['flat']], 'sur une pente qui descend vers la caméra, l\'arbre planté plus bas ne la cache plus');
		$this->assertEquals([-10, -2.5], $result['fence'], 'et contre une clôture plutôt que sous un arbre');

	}

	/**
	 * Une pancarte tourne avec la vue autour de son pied et grossit quand elle recule : aucun de ses deux poteaux ne passe sur un chemin,
	 * une route, un point d'eau ni un bâtiment, quel que soit le regard.
	 */
	public function testNoBoardOnAPathNorInWaterNorInABuilding(): void {

		$result = $this->run('
			const square = (x, n, half) => [{ x: x - half, n: n - half }, { x: x + half, n: n - half }, { x: x + half, n: n + half }, { x: x - half, n: n + half }];
			const field = (name, points) => ({ plot: { name, zone: 1, mode: "open-field" }, points, drawn: true });

			// Un tracé de trois mètres de large, et un élément carré posé d’un seul tenant
			const line = (kit, family, ...points) => ({ kit, def: { family }, p: points[0], path: points.map(q => ({ x: q.x - points[0].x, n: q.n - points[0].n })), thick: 3 });
			const block = (kit, family, x, n) => ({ kit, def: { family }, p: { x, n }, angle: 0, width: 4, depth: 4, height: 3 });
			const tree = (x, n) => {
				const root = new THREE.Group().add(new THREE.Mesh(new THREE.BoxGeometry(4, 6, 4).translate(0, 3, 0), new THREE.MeshBasicMaterial()));
				root.position.set(x, 0, -n);
				return { kit: "chene", def: { family: "tree" }, p: { x, n }, angle: 0, width: 4, depth: 4, height: 6, root };
			};

			// La première pancarte, et ce qui la sépare du plus proche des éléments, au ras de son emprise
			const pose = (elements, plots = [field("Seule", square(0, 0, 5))], beds = []) => {

				const [{ base }] = new MapSceneBoards({
					THREE, addons, camera, controls, decor: { elements }, parent: new THREE.Group(), gradientMap: null,
					plan: { plots: plots.map(({ plot }) => ({ ...plot, coordinates: [] })), zones: [] },
					geometry: { beds, plots: new Map(plots.map((plot, i) => [i + 1, plot])), zones: new Map(), height: () => 0, relief: null }
				}).boards;

				const gaps = elements.filter(({ def }) => def.family !== "tree").map(e => (e.path === undefined)
					? Math.hypot(Math.max(0, Math.abs(base.x - e.p.x) - e.width / 2), Math.max(0, Math.abs(base.n - e.p.n) - e.depth / 2))
					: Math.min(...e.path.slice(1).map((q, i) => ScenePlanGeometry.distanceToSegment(base, ScenePlanGeometry.add(e.p, e.path[i]), ScenePlanGeometry.add(e.p, q)))) - e.thick / 2);

				return { base: [base.x, base.n], gap: Math.min(...gaps) };

			};

			// Devant la parcelle, le long de ses deux côtés tournés vers la caméra, à un mètre d’elle
			const front = [{ x: -30, n: -7.5 }, { x: 7.5, n: -7.5 }, { x: 7.5, n: 30 }];
			// Le même tout autour, puis d’autres au large, jusque sur la dernière place à essayer
			const round = (kit, family = "fence") => [6.5, 11, 15.5, 20].flatMap(half => [[-1, -1, 1, -1], [1, -1, 1, 1], [1, 1, -1, 1], [-1, 1, -1, -1]].map(([x0, n0, x1, n1]) => line(kit, family, { x: x0 * half, n: n0 * half }, { x: x1 * half, n: n1 * half })));

			emit({
				clear: pose([line("chemin", "fence", { x: 200, n: 200 }, { x: 210, n: 200 })]),
				path: pose([line("chemin", "fence", ...front)]),
				road: pose([line("route", "fence", ...front)]),
				stream: pose([line("cours-eau", "water", ...front)]),
				pond: pose([block("mare", "water", 2.5, -8.5)]),
				shed: pose([block("abri", "building", 2.5, -8.5)]),
				// Le long de la pancarte, dans l’axe de sa face et à un mètre et demi devant elle : il ne la touche que si elle tourne
				turned: [["chemin", "fence"], ["cours-eau", "water"], ["abri", "building"], ["cloture", "fence"]].map(([kit, family]) => pose([line(kit, family, { x: -9.5, n: -22.75 }, { x: 18.75, n: 5.5 })])),
				fence: pose([line("cloture", "fence", ...front)]),
				hedge: pose([line("haie", "tree", ...front)]),
				round: [pose(round("cloture")), pose(round("chemin")), pose(round("cours-eau", "water")), pose(round("abri", "building"))],
				// Un chemin devant, une voisine sur chacun des deux autres côtés, et des arbres au bord de l’une des deux
				lodged: pose([line("chemin", "fence", ...front), line("chemin", "fence", { x: 11.5, n: -30 }, { x: 11.5, n: 30 }), line("chemin", "fence", { x: -30, n: -11.5 }, { x: 30, n: -11.5 }), line("chemin", "fence", { x: 16, n: -30 }, { x: 16, n: 30 }), line("chemin", "fence", { x: -30, n: -16 }, { x: 30, n: -16 }), ...[-6, 0, 6].map(n => tree(-11.5, n))], [field("Seule", square(0, 0, 5)), field("Nord", [{ x: -30, n: 5.5 }, { x: 30, n: 5.5 }, { x: 30, n: 30 }, { x: -30, n: 30 }])])
			});
		');

		$this->assertEquals([2.5, -6.5], $result['clear']['base'], 'sans rien devant elle, la pancarte se plante devant la parcelle');

		foreach(['path' => 'un chemin', 'road' => 'une route', 'stream' => 'un cours d\'eau', 'pond' => 'une mare', 'shed' => 'un abri'] as $case => $label) {
			$this->assertTrue($result[$case]['gap'] > 3.15, 'à sa plus grande taille, ses poteaux tournent sans toucher '.$label.' : '.round($result[$case]['gap'], 2).' m depuis son pied');
		}

		foreach(['un chemin', 'un cours d\'eau', 'un bâtiment'] as $i => $label) {
			$this->assertTrue($result['turned'][$i]['gap'] > 3.15, 'même quand '.$label.' longe sa face : '.round($result['turned'][$i]['gap'], 2).' m');
		}

		$this->assertEquals([2.5, -6.5], $result['turned'][3]['base'], 'une clôture qui la longe sans la toucher ne la chasse pas');
		$this->assertEquals([2.5, 6.5], $result['path']['base'], 'elle passe derrière la parcelle, au plus près d\'elle');
		$this->assertEquals([[2.5, 6.5], [2.5, 6.5]], [$result['fence']['base'], $result['hedge']['base']], 'elle ne se plante pas non plus dans une clôture ni dans une haie');

		foreach(['des clôtures', 'des chemins', 'des cours d\'eau', 'des bâtiments'] as $i => $label) {
			$this->assertEquals([.5, 13], [$result['round'][$i]['gap'], abs($result['round'][$i]['base'][1])], 'entre '.$label.', elle prend la plus dégagée');
		}

		$this->assertTrue($result['lodged']['gap'] > 3.15 and $result['lodged']['base'][1] < 5.5, 'plutôt contre un arbre que chez la voisine ou sur le chemin : '.json_encode($result['lodged']['base']));

	}

	/**
	 * Une pancarte se plante avant que le paysage ne s'allume, et il dessinait ses routes et ses ruisseaux sous elle : le nom d'un jardin se
	 * lisait au milieu de la chaussée.
	 */
	public function testABoardLeavesWhatTheLandscapeDraws(): void {

		$result = $this->run('
			const G = ScenePlanGeometry, square = (x, n, half) => [{ x: x - half, n: n - half }, { x: x + half, n: n - half }, { x: x + half, n: n + half }, { x: x - half, n: n + half }];

			// Un jardin de dix mètres au milieu du plan, et `more`, plus loin ou contre lui
			const build = (more = square(60, 0, 5), name = "Jardin", decor = { elements: [] }) => new MapSceneBoards({
				THREE, addons, camera, controls, decor, parent: new THREE.Group(), gradientMap: null, plan: { zones: [], plots: [1, 2].map(id => ({ id, name, zone: 1, mode: "open-field", coordinates: [] })) },
				geometry: { beds: [], plots: new Map([square(0, 0, 5), more].map((points, i) => [i + 1, { plot: { id: i + 1, name, zone: 1, mode: "open-field" }, points, drawn: true }])), zones: new Map(), height: x => x / 10, relief: null }
			});

			// Trois mètres de large, à un mètre des deux côtés du jardin tournés vers la caméra : sa pancarte est au milieu
			const verge = p => Math.min(G.distanceToSegment(p, { x: -30, n: -7.5 }, { x: 7.5, n: -7.5 }), G.distanceToSegment(p, { x: 7.5, n: -7.5 }, { x: 7.5, n: 30 })) - 1.5, far = () => 500;
			const land = ({ lane = far, shore = far, house = far, clear = () => true, footprint = null } = {}) => ({
				lane: (x, n) => lane({ x, n }), shore: (x, n) => shore({ x, n }), hamlet: { clear: (x, n, r) => house({ x, n }) > r }, break: { clear: (x, n) => clear({ x, n }) }, s: { sign: footprint && { scenic: { footprint } } }
			});
			const at = ({ x, n }) => [x, n], lodge = (boards, L) => { for(const _ of boards.lodge(L)); return boards.scenic?.map(at) ?? null; };
			const moved = (drawn, more) => lodge(build(more), land(drawn));

			const boards = build(), home = boards.places.map(at), scenic = lodge(boards, land({ lane: verge })), stands = () => boards.boards.map(({ board, base }) => [board.position.x, board.position.y, -board.position.z, ...at(base)]);
			const read = [stands(), (boards.plant(boards.scenic), stands()), (boards.plant(boards.places), stands())];

			// Une vue tournée entre l\'ouverture et le moment où le paysage s\'allume
			const late = build(), { position } = camera;
			camera.position = new THREE.Vector3(300, 300, -300);
			const turned = lodge(late, land({ lane: verge }));
			camera.position = position;

			emit({
				home, bare: moved({}), road: scenic, water: moved({ shore: verge }), house: moved({ house: verge }), read, turned,
				again: lodge(boards, land({ shore: () => -1 })),
				// Un second jardin contre le premier, dont la pancarte tient la place libre la plus proche
				crowded: [build(square(-16, 10, 5)).places.map(at), moved({ lane: verge }, square(-16, 10, 5))],
				// L\'enseigne, ou le fond entre deux lieux, sur ce côté du jardin
				signed: moved({ lane: verge, footprint: [{ x: -20, n: -15 }, { x: -8, n: -15 }, { x: -8, n: 5 }, { x: -20, n: 5 }] }), torn: moved({ lane: verge, clear: ({ x }) => x > -5.5 }),
				// Le même, sur ses trois autres côtés : seule la place d\'en face est libre
				facing: moved({ lane: verge, clear: ({ x, n }) => n < 5.5 && x > -5.5 }),
				// De l\'eau partout, plus ou moins loin
				drowned: moved({ shore: ({ x, n }) => (x < -5) ? 2 : 1 }),
				visitor: lodge(build(undefined, null), land({ lane: verge }))
			});
		');

		$home = [[2.5, -6.5], [62.5, -6.5]];

		$this->assertEquals([$home, $home], [$result['home'], $result['bare']], 'rien ne passe sous elles : elles gardent leur place');

		foreach(['road' => 'une route', 'water' => 'un ruisseau', 'house' => 'une maison'] as $case => $label) {
			$this->assertEquals([[-6.5, -2.5], $home[1]], $result[$case], $label.' sous la première : elle prend la place la plus proche sur un autre côté de son jardin, et l\'autre ne bouge pas');
		}

		$this->assertEquals([[[2.5, .25, -6.5, 2.5, -6.5], [62.5, 6.25, -6.5, 62.5, -6.5]], [[-6.5, -.65, -2.5, -6.5, -2.5], [62.5, 6.25, -6.5, 62.5, -6.5]]], [$result['read'][0], $result['read'][1]], 'la pancarte se dresse sur le sol de sa place');
		$this->assertEquals($result['read'][0], $result['read'][2], 'et reprend la sienne');
		$this->assertEquals($result['road'], $result['turned'], 'la place ne dépend pas du regard au moment où le paysage s\'allume');
		$this->assertEquals($result['road'], $result['again'], 'elle se cherche une fois par plan');

		[$before, $after] = $result['crowded'];
		$this->assertEquals([[2.5, 6.5], $before[1]], $after, 'elle ne prend pas la place d\'une pancarte qui reste : la seconde, qui se lirait devant la plus proche, l\'envoie derrière son jardin');

		foreach(['signed' => 'l\'enseigne', 'torn' => 'le fond entre deux lieux'] as $case => $label) {
			$this->assertTrue($result[$case][0][1] === 6.5 and $result[$case][1] === $home[1], $label.' de ce côté : elle va derrière son jardin, en '.json_encode($result[$case][0]));
		}

		$this->assertEquals($home, $result['facing'], 'elle ne traverse pas la route pour nommer le terrain d\'en face');
		$this->assertTrue($result['drowned'][0][0] < -5, 'sans place sèche, elle prend la moins mouillée : '.json_encode($result['drowned'][0]));
		$this->assertEquals(NULL, $result['visitor'], 'le visiteur n\'a pas de pancarte à placer');

	}

	/**
	 * Le visiteur reçoit les parcelles dans un autre ordre que le membre et sans leur nom : l'enseigne, qui s'écarte des pancartes, se
	 * planterait ailleurs pour lui si les places en dépendaient.
	 */
	public function testThePlacesDoNotDependOnTheNames(): void {

		$result = $this->run('
			// Neuf parcelles de dix mètres serrées les unes contre les autres, qui se disputent les mêmes places
			const parcels = Array.from({ length: 9 }, (_, i) => {
				const [x, n] = [12 * (i % 3), 12 * Math.floor(i / 3)];
				return { plot: { id: i + 1, name: "Bloc " + (i + 1), zone: 1, mode: "open-field", coordinates: [] }, points: [{ x, n }, { x: x + 10, n }, { x: x + 10, n: n + 10 }, { x, n: n + 10 }], drawn: true };
			});

			// Une zone sans jardin tracé, contre la dernière colonne, a la sienne aussi
			const pose = (entries, zone) => new MapSceneBoards({
				THREE, addons, camera, controls, decor: { elements: [] }, parent: new THREE.Group(), gradientMap: null,
				plan: { plots: entries.map(({ plot }) => plot), zones: [{ id: 2, name: zone }] },
				geometry: { beds: [], plots: new Map(entries.map(entry => [entry.plot.id, entry])), zones: new Map([[2, [{ x: 36, n: 0 }, { x: 46, n: 0 }, { x: 46, n: 34 }, { x: 36, n: 34 }]]]), height: () => 0, relief: null }
			});
			const read = ({ places }) => places.map(({ x, n }) => [x, n]);

			const member = pose(parcels, "Verger"), visitor = pose([...parcels].reverse().map(({ plot, ...entry }) => ({ ...entry, plot: { ...plot, name: null } })), null);

			emit({ member: read(member), visitor: read(visitor), boards: [member, visitor].map(({ boards }) => boards.length), planted: member.boards.every(({ base }, i) => base === member.places[i]) });
		');

		$this->assertEquals([10, 0], $result['boards'], 'le visiteur n\'a pas de pancarte');
		$this->assertEquals(10, count($result['member']), 'chaque parcelle a sa place, et la zone sans jardin tracé');
		$this->assertTrue($result['planted'], 'chaque pancarte du membre est à la sienne');
		$this->assertEquals($result['member'], $result['visitor'], 'le visiteur a les mêmes, une à une');

	}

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

				// La toile de la face, esquissée : elle retient chaque ligne écrite, son corps et sa hauteur. Sa police se mesure en parts
				// du corps, comme une vraie : la chasse d’un caractère, réglable, l’encre au-dessus de la ligne d’écriture, plus haute
				// sous une capitale accentuée, et l’encre en dessous, plus basse sous un jambage
				const written = [];
				const fonts = [];
				const heights = [];
				const metrics = { advance: .5 };
				const body = font => parseFloat(font.split(" ")[1]);
				const ink = (text, font) => ({ ascent: body(font) * (/[ÔÉ]/.test(text) ? .6 : .37), descent: body(font) * (/[gjpqy]/.test(text) ? .57 : .35) });
				const context = new Proxy({ measureText: text => ({ width: Array.from(text).length * body(context.font) * metrics.advance, actualBoundingBoxAscent: ink(text, context.font).ascent, actualBoundingBoxDescent: ink(text, context.font).descent }), fillText: (text, x, y) => { written.push(text); fonts.push(context.font); heights.push(y); } }, { get: (target, key) => target[key] ?? (() => {}) });
				const document = { addEventListener: () => {}, createElement: () => ({ getContext: () => context }) };

				const source = ["base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js", "production/map/static/js/sceneLayer.js", "production/map/static/js/sceneDecor.js"].map(file => readFileSync(directory + "/" + file, "utf8")).join("\n");
				const { MapSceneBoards, ScenePlanGeometry } = vm.runInContext(source + "\n;({ MapSceneBoards, ScenePlanGeometry })", vm.createContext({ window: {}, document, console, clearTimeout }));

				// Une pancarte sans nom n\'a rien à peindre : elle se pose sans face, et le compte des pancartes la dénonce
				const { texture } = MapSceneBoards;
				MapSceneBoards.texture = (three, name, ...size) => (name === null) ? null : texture(three, name, ...size);

				// La caméra d’ouverture de la scène, et la fusion des pièces d’une pancarte réduite à sa première
				const camera = { position: new THREE.Vector3(300, 300, 300), zoom: 1 };
				const controls = { target: new THREE.Vector3(0, 0, 0) };
				const addons = { mergeGeometries: pieces => pieces[0] };

				'.$scenario.'
			})();
		';

		return $this->evalNode($script) ?? [];

	}

}
