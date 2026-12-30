<?php
namespace map;

/**
 * Le nom de la structure planté au bord du plan (`static/js/scene.js`, `MapSceneSign`) : ses lettres crème sont cernées d'un
 * contour sombre, pour se lire sur une terre ou une herbe claire. Chaque barre a le sien, plus grand d'un trait tout autour,
 * qui ne s'avance pas devant la face de la plaque et se dessine avant elle : seul reste le tour de la lettre entière. Le
 * nom du bourg, tondu dans l'herbe par `accounting/town`, n'en dépend pas.
 * La teinte et la lisibilité se jugent dans Chrome.
 *
 * L'enseigne recule aussi derrière ce qui est mince : un poteau de dix centimètres se voit devant une lettre. Le paysage allumé l'écarte de ce
 * qu'il lui met sous les pieds ou devant les lettres, sans l'éloigner de la structure ni sortir le nom de la vue.
 *
 * Éprouvé sous node, sur les seules géométries de `MapSceneSign.letters()` et un décor esquissé. Aucune écriture, aucune base ouverte.
 *
 * Lancement : dev/test package=map file=Sign
 */
class SignTest extends \Test {

	public function testEveryBarHasItsOutline(): void {

		$result = $this->run('
			const characters = MapSceneSign.characters("Jardins de Tallende");
			const { plates, outlines } = MapSceneSign.letters(THREE, characters, MapSceneSign.SIZE);

			const box = geometry => {
				geometry.computeBoundingBox();
				return geometry.boundingBox;
			};

			const width = MapSceneSign.OUTLINE_WIDTH;
			const wider = [];
			const ahead = [];

			plates.forEach((plate, i) => {

				const [inner, outer] = [box(plate), box(outlines[i])];

				if(outer.min.x > inner.min.x - width / 2 || outer.max.x < inner.max.x + width / 2 || outer.min.y > inner.min.y - width / 2 || outer.max.y < inner.max.y + width / 2) {
					wider.push(i);
				}

				// Le lacet et le dévers d\'une lettre portent les coins de la boite plus large un peu plus loin en avant que la plaque
				if(outer.max.z > inner.max.z + width / 4) {
					ahead.push(i);
				}

			});

			const luminance = color => new THREE.Color(color).toArray().reduce((sum, channel, i) => sum + channel * [.2126, .7152, .0722][i], 0);

			emit({ plates: plates.length, outlines: outlines.length, wider, ahead, outline: luminance(MapSceneSign.OUTLINE), plate: luminance(MapSceneSign.PLATE) });
		');

		if($result === []) {
			return;
		}

		$this->assertTrue($result['plates'] > 0, 'le nom a des barres');
		$this->assertEquals($result['plates'], $result['outlines'], 'chaque barre a son contour');
		$this->assertEquals([], $result['wider'], 'un contour déborde sa barre tout autour, du côté du trait comme à ses bouts');
		$this->assertEquals([], $result['ahead'], 'un contour ne s\'avance pas devant la face de sa plaque, où il épaissirait le contour vu de biais');
		$this->assertTrue($result['outline'] < .1 and $result['plate'] > .8, 'le contour est sombre et la plaque claire');

	}

	/**
	 * L'image où l'enseigne cherche ce qui passe devant elle : quatre triangles, un par coin d'un carré d'un mètre posé à cinq centimètres du
	 * sol. Chaque colonne de vingt-cinq centimètres va du carreau le plus bas au plus haut que le triangle y touche, calculés à la main.
	 */
	public function testTheImageHoldsWhatAFaceTouches(): void {

		$result = $this->run('
			const face = (points, depths = [9, 5, 7]) => points.map(([x, y], i) => ({ x, y, depth: depths[i] }));
			const [low, high] = [.05, 1.05];
			const corners = {
				lowRight: [[0, low], [1, low], [1, high]],
				highRight: [[0, high], [1, low], [1, high]],
				lowLeft: [[0, low], [1, low], [0, high]],
				highLeft: [[0, low], [1, high], [0, high]]
			};

			// Les rangées de chaque colonne, de la plus basse à la plus haute, sans trou entre elles
			const rows = faces => MapSceneSign.covered(faces).sort((a, b) => a.side - b.side).map(({ cells }) => {
				const ys = cells.map(({ y }) => y / MapSceneSign.CELL).sort((a, b) => a - b);
				return (ys.at(-1) - ys[0] === ys.length - 1) ? [ys[0], ys.at(-1)] : ys;
			});
			const depths = faces => [...new Set(MapSceneSign.covered(faces).flatMap(({ cells }) => cells.map(({ depth }) => depth)))];

			const [near, far] = [[3, 3, 3], [8, 8, 8]].map(depths => face(corners.lowRight, depths));

			emit({
				rows: Object.fromEntries(Object.entries(corners).map(([name, points]) => [name, rows([face(points)])])),
				sides: MapSceneSign.covered([face(corners.lowRight)]).map(({ side }) => side),
				depths: depths([face(corners.lowRight)]),
				nearest: [depths([near, far]), depths([far, near])],
				back: rows([face([...corners.lowRight].reverse())])
			});
		');

		if($result === []) {
			return;
		}

		$this->assertEquals([[0, 1], [0, 2], [0, 3], [0, 4], [0, 4]], $result['rows']['lowRight'], 'un bord qui monte se lit au côté droit de chaque colonne');
		$this->assertEquals([[4, 4], [3, 4], [2, 4], [1, 4], [0, 4]], $result['rows']['highRight'], 'un dessous qui descend aussi');
		$this->assertEquals([[0, 4], [0, 4], [0, 3], [0, 2], [0, 1]], $result['rows']['lowLeft'], 'un bord qui descend se lit à son côté gauche');
		$this->assertEquals([[0, 4], [1, 4], [2, 4], [3, 4], [4, 4]], $result['rows']['highLeft'], 'un dessous qui monte aussi');
		$this->assertEquals([0, .25, .5, .75, 1], $result['sides'], 'les colonnes se suivent tous les vingt-cinq centimètres');
		$this->assertEquals([5], $result['depths'], 'une face compte à la profondeur de son sommet le plus proche');
		$this->assertEquals([[3], [3]], $result['nearest'], 'de deux faces au même endroit, la plus proche compte, dans un ordre comme dans l\'autre');
		$this->assertEquals([], $result['back'], 'une face vue de dos ne se dessine pas');

	}

	/**
	 * Le contour ne recouvre jamais une plaque, sous aucun angle, et un objet dessiné après lui derrière l'enseigne ne l'efface
	 * pas. Sans WebGL sous node, chaque rayon d'une vue rejoue ce que three en dessine : les opaques avant les transparents, chaque
	 * liste par ordre puis par distance, la face que la matière montre, le test et l'écriture de la profondeur, la couleur écrite
	 * ou non et le recul en profondeur.
	 */
	public function testPlatesCoverTheJoints(): void {

		$result = $this->run('
			const sign = new MapSceneSign({
				THREE,
				addons: { mergeGeometries },
				plan: { name: "DS", places: [], beds: [] },
				geometry: { beds: [], plots: new Map(), corners: () => [], height: () => 0, relief: null },
				camera: { position: new THREE.Vector3(60, 60, 60) },
				controls: { target: new THREE.Vector3() },
				opening: [{ x: 0, n: 0 }],
				crops: { beds: new Map() },
				boards: { places: [] },
				decor: { elements: [] },
				parent: new THREE.Group(),
				gradientMap: null
			});

			const [plate, post, outline] = sign.group.children;
			sign.group.updateMatrixWorld(true);

			const box = new THREE.Box3().setFromObject(plate);
			const center = box.getCenter(new THREE.Vector3());
			const facing = new THREE.Vector3(0, 0, 1).applyQuaternion(sign.group.quaternion);

			// Un mur de la taille de l\'enseigne, à 2 m derrière elle : opaque à l\'ordre du sol ou après lui, ou transparent
			const wall = (renderOrder, transparent) => {
				const mesh = new THREE.Mesh(new THREE.PlaneGeometry(40, 20), new THREE.MeshBasicMaterial({ side: THREE.DoubleSide, transparent, opacity: transparent ? .5 : 1 }));
				mesh.position.copy(center).addScaledVector(facing, -2);
				mesh.quaternion.copy(sign.group.quaternion);
				mesh.renderOrder = renderOrder;
				mesh.updateMatrixWorld(true);
				return mesh;
			};

			const raycaster = new THREE.Raycaster();

			// Ce que montre un rayon : la pièce dont la couleur reste au bout de toutes les passes
			const draw = (meshes, origin, direction) => {

				const depth = mesh => origin.distanceTo(mesh.getWorldPosition(new THREE.Vector3()));
				const opaque = meshes.filter(m => m.material.transparent === false).sort((a, b) => a.renderOrder - b.renderOrder || depth(a) - depth(b));
				const blended = meshes.filter(m => m.material.transparent).sort((a, b) => a.renderOrder - b.renderOrder || depth(b) - depth(a));

				let z = Infinity;
				let shown = null;

				for(const mesh of [...opaque, ...blended]) {

					raycaster.set(origin, direction);
					const material = mesh.material;
					const bias = material.polygonOffset ? material.polygonOffsetFactor * .01 + material.polygonOffsetUnits * .001 : 0;
					const fragments = raycaster.intersectObject(mesh, false).map(hit => hit.distance + bias);
					const passed = fragments.filter(d => material.depthTest === false || d <= z + 1e-6);

					if(passed.length > 0 && material.colorWrite) {
						shown = mesh;
					}

					// Sans test de profondeur, WebGL ne pose pas non plus la profondeur
					if(material.depthTest && material.depthWrite && passed.length > 0) {
						z = Math.min(z, ...passed);
					}

				}

				return shown;

			};

			const size = box.getSize(new THREE.Vector3());
			const views = [[0, .9], [-.9, .9], [.6, .9], [-.9, .5]];
			const counts = { plate: 0, covered: 0, rim: 0, lost: 0 };

			for(const [yaw, phi] of views) {

				const direction = new THREE.Vector3().setFromSphericalCoords(1, phi, yaw).applyQuaternion(sign.group.quaternion).negate();
				const right = new THREE.Vector3().crossVectors(direction, new THREE.Vector3(0, 1, 0)).normalize();
				const up = new THREE.Vector3().crossVectors(right, direction).normalize();
				const reach = Math.max(size.x, size.y, size.z);

				for(let i = 0; i <= 80; i++) {
					for(let j = 0; j <= 40; j++) {

						const origin = center.clone()
							.addScaledVector(right, (i / 80 - .5) * reach * 1.1)
							.addScaledVector(up, (j / 40 - .5) * reach * .6)
							.addScaledVector(direction, -50);

						const shown = draw([plate, post, ...sign.group.children.slice(3), outline], origin, direction);

						raycaster.set(origin, direction);
						const plateHit = raycaster.intersectObject(plate, false)[0];
						const postHit = raycaster.intersectObject(post, false)[0];

						if(plateHit !== undefined && (postHit === undefined || postHit.distance > plateHit.distance)) {
							counts.plate++;
							if(shown !== plate) {
								counts.covered++;
							}
						}

						if(shown === outline) {
							counts.rim++;
							for(const behind of [wall(0, false), wall(1, false), wall(5, false), wall(0, true), wall(20, true)]) {
								if(draw([plate, post, ...sign.group.children.slice(3), outline, behind], origin, direction) !== outline) {
									counts.lost++;
								}
							}
						}

					}
				}

			}

			// Ce que le rendu ne départage pas, parce que le contour se dessine avant tout le reste, et que la scène pourra un jour
			// faire passer quelque chose avant lui : chaque passe teste la profondeur, reste opaque et ne recule pas
			const passes = [outline, ...sign.group.children.slice(3)];

			emit({
				...counts,
				materials: {
					outline: outline.material === sign.outline,
					side: passes.every(mesh => mesh.material.side === THREE.BackSide),
					depthTest: passes.every(mesh => mesh.material.depthTest),
					opaque: passes.every(mesh => mesh.material.transparent === false),
					offset: passes.some(mesh => mesh.material.polygonOffset),
					shadow: passes.some(mesh => mesh.castShadow)
				}
			});
		');

		if($result === []) {
			return;
		}

		$this->assertTrue($result['plate'] > 1000 and $result['rim'] > 200, 'les vues voient les plaques et leur contour ('.$result['plate'].' et '.$result['rim'].' rayons)');
		$this->assertEquals(0, $result['covered'], 'aucun contour ne passe sur une plaque qui se voit, de face, tournée ou de haut');
		$this->assertEquals(0, $result['lost'], 'un mur derrière l\'enseigne, opaque comme le sol ou transparent, n\'efface pas le contour');
		$this->assertEquals(['outline' => TRUE, 'side' => TRUE, 'depthTest' => TRUE, 'opaque' => TRUE, 'offset' => FALSE, 'shadow' => FALSE], $result['materials'], 'les passes du contour, vues par l\'intérieur, testent la profondeur, restent opaques, sans recul ni ombre');

	}

	/**
	 * Sur un terrain en pente, l'enseigne posée à une seule hauteur avait un bout enterré et l'autre en l'air.
	 */
	public function testEveryLetterStandsOnItsOwnGround(): void {

		$result = $this->run('
			const plant = height => {
				const merged = [];
				const sign = new MapSceneSign({
					THREE,
					addons: { mergeGeometries: pieces => {
						merged.push(pieces.map(piece => piece.clone()));
						return mergeGeometries(pieces);
					} },
					plan: { name: "Les Jardins de la Rogerie", places: [], beds: [] },
					geometry: { beds: [], plots: new Map(), corners: () => [], height, relief: null },
					camera: { position: new THREE.Vector3(60, 60, 60) },
					controls: { target: new THREE.Vector3() },
					opening: [{ x: 0, n: 0 }],
					crops: { beds: new Map() },
					boards: { places: [] },
					decor: { elements: [] },
					parent: new THREE.Group(),
					gradientMap: null
				});
				sign.group.updateMatrixWorld(true);

				// La garde de chaque pièce au-dessus du sol, à son point le plus bas et à son point le plus haut
				const clear = geometry => {
					const p = geometry.attributes.position;
					const gaps = Array.from({ length: p.count }, (_, i) => new THREE.Vector3().fromBufferAttribute(p, i).applyMatrix4(sign.group.matrixWorld)).map(v => v.y - height(v.x, -v.z));
					return [Math.min(...gaps), Math.max(...gaps)];
				};
				const [plates, posts] = merged.map(pieces => pieces.map(clear));
				const ends = new THREE.Box3().setFromObject(sign.group.children[0]);
				const contour = sign.points();

				return {
					// Quatre coins qui font le tour : deux côtés multipliés donnent la surface
					ground: [ScenePlanGeometry.area(sign.footprint), sign.footprint.length, ...[1, 2].map(i => Math.hypot(sign.footprint[i].x - sign.footprint[i - 1].x, sign.footprint[i].n - sign.footprint[i - 1].n))],
					plates: [Math.min(...plates.map(([low]) => low)), Math.max(...plates.map(([, high]) => high))],
					posts: [Math.max(...posts.map(([low]) => low)), Math.min(...posts.map(([, high]) => high))],
					rise: ends.max.y - ends.min.y,
					contour: [new THREE.Box3().setFromPoints(contour).expandByScalar(.01).containsBox(new THREE.Box3().setFromObject(sign.group.children[0], true)), Math.min(...contour.map(v => v.y - height(v.x, -v.z)))],
					triangles: sign.group.children.reduce((sum, mesh) => sum + mesh.geometry.attributes.position.count / 3, 0),
				};
			};

			emit({ flat: plant(() => 0), slope: plant((x, n) => .1 * x + .1 * n) });
		');

		if($result === []) {
			return;
		}

		['flat' => $flat, 'slope' => $slope] = $result;

		[$area, $corners, $wide, $deep] = $flat['ground'];
		$this->assertEquals([4, round($wide * $deep)], [$corners, round($area)], 'l\'emprise au sol est un rectangle de '.round($wide).' m sur '.round($deep));
		$this->assertTrue($slope['rise'] > $flat['rise'] + 10, 'l\'enseigne monte avec le terrain, de '.round($slope['rise'] - $flat['rise'], 1).' m');
		$this->assertTrue($slope['plates'][0] > $flat['plates'][0] / 2, 'aucune lettre ne s\'enterre : la plus basse reste à '.round($slope['plates'][0], 2).' m du sol');
		$this->assertTrue($slope['plates'][1] < $flat['plates'][1] + 1, 'aucune ne se tient en l\'air : la plus haute monte à '.round($slope['plates'][1], 2).' m du sol');
		$this->assertTrue($slope['posts'][0] < 0 and $slope['posts'][1] > 0, 'chaque piquet sort du sol sous sa lettre');
		$this->assertTrue($slope['contour'][0], 'le contour que le recul de la vue cherche à montrer entoure toutes les lettres');
		$this->assertTrue($slope['contour'][1] > 0, 'sans les piquets : il reste à '.round($slope['contour'][1], 2).' m du sol');
		$this->assertEquals($flat['triangles'], $slope['triangles'], 'la pente ne coute aucun triangle');

	}

	/**
	 * Un poteau de dix centimètres dressé à six mètres devant l'enseigne, sur son axe puis décalé centimètre après centimètre sur trente :
	 * l'image où elle cherche ce qui passe devant elle a des carreaux de vingt-cinq centimètres, et il ne se perd entre aucun d'eux. Une
	 * barre de deux centimètres couchée en travers non plus, du pied des piquets au haut des lettres.
	 */
	public function testAThinPostDoesNotStandBeforeTheSign(): void {

		$result = $this->run('
			const plant = elements => new MapSceneSign({
				THREE,
				addons: { mergeGeometries },
				plan: { name: "DS" },
				geometry: { beds: [], corners: () => [], height: () => 0 },
				camera: { position: new THREE.Vector3(60, 60, 60) },
				controls: { target: new THREE.Vector3() },
				opening: [{ x: 0, n: 0 }],
				crops: { beds: new Map() },
				boards: { places: [] },
				decor: { elements },
				parent: new THREE.Group(),
				gradientMap: null
			});

			// Le regard va du sud-est au nord-ouest
			const pole = aside => {

				const root = new THREE.Group();
				root.add(new THREE.Mesh(new THREE.BoxGeometry(.1, 12, .1).translate(0, 6, 0).rotateY(Math.PI / 4), new THREE.MeshBasicMaterial()));
				root.position.set((6 + aside) * Math.SQRT1_2, 0, (6 - aside) * Math.SQRT1_2);

				return { def: { family: "other" }, flat: false, root };

			};

			// Les rayons de la caméra vers une bande des lettres, un par centimètre, que le poteau arrête
			const hidden = (sign, { root }) => {

				const gaze = new THREE.Vector3(1, 1, 1).normalize(), ray = new THREE.Raycaster();
				root.updateMatrixWorld(true);

				return Array.from({ length: 81 }, (_, i) => sign.group.localToWorld(new THREE.Vector3((i - 25) / 100, 4, 0))).filter(point => {
					ray.set(point, gaze);
					return ray.intersectObject(root, true).length > 0;
				}).length;

			};

			const blind = plant([]);
			blind.group.updateMatrixWorld(true);

			// La hauteur à laquelle une barre à `lift` mètres du sol, à six mètres devant l\'enseigne qui ne la voit pas, coupe une enseigne
			const top = Math.max(...blind.group.children[0].geometry.attributes.position.array.filter((_, i) => i % 3 === 1));
			const crossed = (sign, lift) => lift - (6 + sign.group.position.distanceTo(blind.group.position)) * Math.SQRT1_2;
			const bars = Array.from({ length: Math.floor(top / .04) }, (_, i) => .02 + i * .04).map(y => {

				const lift = y + 6 * Math.SQRT1_2, root = new THREE.Group();
				root.add(new THREE.Mesh(new THREE.BoxGeometry(12, .02, .02).translate(0, lift, 0).rotateY(Math.PI / 4), new THREE.MeshBasicMaterial()));
				root.position.set(6 * Math.SQRT1_2, 0, 6 * Math.SQRT1_2);

				return { y: Math.round(y * 100) / 100, left: crossed(plant([{ def: { family: "other" }, flat: false, root }]), lift) };

			});

			emit({ bars, posts: Array.from({ length: 31 }, (_, i) => i / 100).map(aside => {

				const post = pole(aside), sign = plant([post]);
				sign.group.updateMatrixWorld(true);

				return { aside, blind: hidden(blind, post), hidden: hidden(sign, post), moved: Math.round(sign.group.position.distanceTo(blind.group.position) * 10) / 10 };

			}) });
		');

		if($result === []) {
			return;
		}

		['bars' => $bars, 'posts' => $result] = $result;

		$this->assertTrue(count($bars) > 100, 'la barre passe par toute la hauteur des lettres : '.count($bars).' places');
		$this->assertEquals([], array_column(array_filter($bars, fn(array $bar) => $bar['left'] > 0), 'y'), 'elle recule derrière la barre où qu\'elle la coupe, en mètres depuis le sol');
		$this->assertEquals(31, count($result), 'le poteau passe par chaque centimètre');
		$this->assertTrue(min(array_column($result, 'blind')) >= 8, 'une enseigne qui ne le voit pas l\'aurait partout devant elle');
		$this->assertEquals([], array_column(array_filter($result, fn(array $post) => $post['hidden'] > 0), 'aside'), 'elle recule derrière lui où qu\'il se dresse, en mètres depuis son milieu');
		$this->assertTrue(max(array_column($result, 'moved')) < 15, 'et de ce qu\'il faut seulement : '.max(array_column($result, 'moved')).' m');

	}

	/**
	 * Le nom de la structure se lisait mal dans une maison de l'IGN, derrière un toit ou sur une route. Les places se disent en mètres depuis
	 * la sienne : vers le fond, puis de côté.
	 */
	public function testTheSignStepsAsideInTheLandscape(): void {

		$result = $this->lodged('
			// Une maison de six mètres sous les lettres, puis juste devant elles, puis une tour, qu\'aucun recul ne dégage
			const under = [0, 0, 6, 6, 7], before = [-8, 0, 6, 6, 8], tower = [0, 0, 6, 6, 40];
			const left = p => aside(p) < 0 ? -1 : 9;

			emit({
				alone: lodge(plant(), {}),
				under: lodge(plant({ name: "Jardins" }), { houses: [under] }), before: lodge(plant(), { houses: [before] }), tower: lodge(plant(), { houses: [tower] }),
				// Le même toit devant elles, le tout sur un sol vingt mètres plus haut
				lifted: lodge(plant({ height: () => 20 }), { houses: [[...before, 0, 20]] }),
				// Un toit plus bas, qui n\'en cache que le pied
				grazed: (sign => [lodge(sign, { houses: [[-8, 0, 6, 6, 6]] }), sign.scenic.raise])(plant()),
				// Une autre maison là où elle irait, ou une maison partout à sa portée
				next: lodge(plant(), { houses: [tower, [0, -12, 6, 6, 5]] }), wide: lodge(plant(), { houses: [[0, 0, 66, 66, 5]] }),
				// Un poteau là où elle irait, d\'un côté ou de l\'autre, ou qui passerait devant elle
				poles: [[[0, -12]], [[0, 12]], [[0, -12], [-8, 12, [10, 14]]], [[0, -12], [-8, 12, [10, 14]], [18, 12]]].map(poles => lodge(plant({ poles }), { houses: [tower] })),
				// Une barre au-dessus des lettres et une autre à leur pied, à huit mètres devant elles
				gate: lodge(plant({ poles: [[-8, 0, [0, 1], [14, 15]]] }), {}),
				// Une route sous les lettres, dont le bord le plus proche est du côté du terrain, ou du leur
				road: lodge(plant(), { roads: [-1] }), beyond: lodge(plant(), { roads: [2] }), traced: lodge(plant(), { roads: [2], traced: true }), path: lodge(plant(), { roads: [2], kind: "chemin" }), water: lodge(plant(), { shore: left }),
				// Tout est sur une route, sauf à droite, où toutes les places ont une lettre dans une tour
				least: lodge(plant(), { houses: [tower, [0, 18, 6, 6, 40]], lane: p => (aside(p) > 0 && aside(p) < 27 && G.dot(p, axes[0]) < 30) ? 9 : -1 }),
				// La rupture entre deux lieux passe à gauche
				torn: lodge(plant(), { houses: [tower], clear: p => aside(p) > 0 }),
				// Une route en biais sous les lettres : six sur sept sont déjà de l\'autre côté, puis trois
				mostly: [[-34.6, 30.4], [-32.2, 32.8]].map(road => lodge(plant({ name: "Jardins" }), { roads: [road], lane: p => (Math.abs(G.dot(p, axes[0])) < 3) ? -1 : 9 }))
			});
		');

		$this->assertEquals([0, 0], $result['alone'], 'rien ne la gêne : elle garde sa place');
		$this->assertEquals([12, 0], $result['under'], 'une maison sous ses lettres : elle recule jusqu\'à se lire par-dessus');
		$this->assertEquals([6, 0], $result['before'], 'un toit devant elles : de même');
		$this->assertEquals($result['before'], $result['lifted'], 'à quelque hauteur que soit le sol');
		$this->assertTrue($result['grazed'][0] === [0, 0] and $result['grazed'][1] > 0, 'un toit qui n\'en cache que le pied : elle monte de '.$result['grazed'][1].' m au lieu de s\'éloigner');
		$this->assertEquals([0, -12], $result['tower'], 'une tour : elle s\'en écarte de côté, sans reculer');
		$this->assertEquals([0, 12], $result['next'], 'mais pas dans une autre maison');
		$this->assertEquals([0, 0], $result['wide'], 'à vingt-quatre mètres à la ronde, rien n\'est mieux : elle ne va pas plus loin');
		$this->assertEquals([[0, 12], [0, -12], [18, 12], [0, -24]], $result['poles'], 'elle ne touche pas ce que le plan porte, d\'un côté comme de l\'autre, et ne passe pas derrière');
		$this->assertEquals([0, 0], $result['gate'], 'elle garde une place d\'où elle se lit entre deux barres');
		$this->assertEquals([6, 0], $result['road'], 'une route sous ses lettres : elle s\'en écarte');
		$this->assertEquals([[0, 0], [0, 0]], [$result['beyond'], $result['traced']], 'sans la traverser, qu\'elle vienne de l\'IGN ou du plan');
		$this->assertEquals([6, 0], $result['path'], 'un chemin se traverse');
		$this->assertEquals([0, 6], $result['water'], 'elle sort de l\'eau');
		$this->assertEquals([0, -12], $result['least'], 'une lettre dans un bâtiment compte plus que toutes sur une route');
		$this->assertEquals([0, 12], $result['torn'], 'elle ne se pose pas sur la rupture entre deux lieux');
		$this->assertEquals([6, 0], $result['mostly'][0], 'la route passe déjà entre elle et le terrain, sauf pour une lettre : elle s\'en écarte tout entière');
		$this->assertEquals([0, 0], $result['mostly'][1], 'mais ne la traverse pas quand la plupart de ses lettres sont du côté du terrain');

	}

	/**
	 * La vue de toute la ferme et le recul au paysage tiennent le nom par `points()`, qu'aucun cas ne lisait sur la vraie enseigne : prise sur
	 * les piquets, son emprise perdrait le haut des lettres.
	 */
	public function testTheNameIsHeldByTheOutlineOfItsLetters(): void {

		$result = $this->lodged('
			// L\'emprise de `points()` en hauteur et le long de l\'enseigne, depuis son pied, au centimètre
			const held = (raise, height) => {
				const sign = plant({ name: "I", height: () => height });
				sign.plant(draw(sign, { ...sign.home, raise }));
				const points = sign.points(), foot = G.dot(sign.home.at, axes[1]), spans = [points.map(({ y }) => y - height), points.map(({ x, z }) => G.dot({ x, n: -z }, axes[1]) - foot)];
				return spans.flatMap(span => [Math.min(...span), Math.max(...span)]).map(value => Math.round(value * 100) / 100);
			};
			emit({ low: held(0, 0), hill: held(0, 20), raised: held(3, 0) });
		');

		// Un I de 6 m sur 2, à 1,6 m du sol, et son contour de 14 cm
		$this->assertEquals([1.46, 7.74], array_slice($result['low'], 0, 2), 'du bas au haut du contour de la lettre');
		$this->assertTrue(abs($result['low'][3] - 1.14) < .03 and abs($result['low'][2] + 1.14) < .03, 'et d\'un bord à l\'autre : '.json_encode($result['low']));
		$this->assertEquals($result['low'], $result['hill'], 'depuis le sol où elle se tient');
		$this->assertEquals([4.46, 10.74], array_slice($result['raised'], 0, 2), 'et plus haut quand ses lettres montent');

	}

	/**
	 * Le plan ouvert sur toute la ferme, le nom couvrait la cour derrière lui, et une route y touchait ses lettres.
	 */
	public function testTheNameCoversNothingInTheViewOfTheWholeFarm(): void {

		$result = $this->lodged('
			// Une maison basse à huit mètres derrière les lettres, qui ne les cache pas, et une route au même endroit, sur leur gauche seulement
			const behind = [8, 0, 6, 6, 3], tower = [0, 0, 6, 6, 40], left = p => (Math.abs(G.dot(p, axes[0]) - 8) < 1 && aside(p) < 0) ? -1 : 9;
			// Le bord d\'une route à cinquante centimètres du pied de l\'enseigne
			const verge = p => (Math.abs(G.dot(p, axes[0])) < 1) ? .5 : 9;
			const all = () => true, right = points => points.every(({ x, z }) => aside({ x, n: -z }) > -7), low = points => points.every(({ y }) => y < 9);
			const viewed = (land, inView) => { const sign = plant(); sign.inView = inView; return [...lodge(sign, land), sign.scenic.raise]; };

			emit({
				alone: viewed({}, all),
				plain: [{ houses: [behind] }, { houses: [[4.2, 0, 6, 6, 3]] }, { lane: left }, { shore: left }, { lane: verge }].map(land => viewed(land, null)),
				behind: viewed({ houses: [behind] }, all),
				lane: viewed({ lane: left }, all), shore: viewed({ shore: left }, all), graze: viewed({ roads: [15.5] }, all),
				tower: viewed({ houses: [tower] }, all), right: viewed({ houses: [tower] }, right),
				wide: viewed({ houses: [[0, 0, 66, 66, 5]] }, all).slice(0, 2).map(Math.abs),
				before: viewed({ houses: [[0, 0, 24, 300, 40]] }, all),
				roof: [all, low].map(inView => viewed({ houses: [[-8, 0, 6, 300, 9]], clear: p => Math.abs(G.dot(p, axes[0])) < 1 }, inView)[2])
			});
		');

		// Ses lettres montent à 7,9 m et cachent onze mètres de sol derrière elles. L'enseigne se déplace de six en six mètres
		$this->assertEquals([0, 0, 0], $result['alone'], 'rien ne la gêne : elle garde sa place');
		$this->assertEquals(array_fill(0, 5, [0, 0, 0]), $result['plain'], 'le plan ouvert de près aussi, une maison, une route ou de l\'eau derrière elle');
		$this->assertEquals([-12, 0, 0], $result['behind'], 'dans la vue de toute la ferme, elle s\'avance jusqu\'à ne plus couvrir la maison');
		$this->assertEquals([-6, 0, 0], $result['lane'], 'ni la route');
		$this->assertEquals([-6, 0, 0], $result['graze'], 'même quand elle n\'en frôle que le bord');
		$this->assertEquals([-6, 0, 0], $result['shore'], 'ni l\'eau');
		$this->assertEquals([0, 12, 0], $result['right'], 'l\'image s\'arrête à sa gauche : elle prend sa droite, et non '.json_encode($result['tower']));
		$this->assertEquals([0, 42], $result['wide'], 'elle va plus loin que dans la vue de près');
		$this->assertEquals([-30, 0, 0], $result['before'], 'et devant un bâtiment qui la cache partout ailleurs');
		$this->assertEquals([5, 1], $result['roof'], 'ses lettres montent derrière un toit, tant que la vue les tient');

	}

	/**
	 * Le nom que la vue d'ouverture montrait en entier y tient encore : une place qui l'en sortirait ne se prend pas, même la seule nette.
	 */
	public function testTheSignStaysInTheView(): void {

		$result = $this->lodged('
			const show = opening => {
				const sign = plant({ opening }), place = lodge(sign, { houses: [[0, 0, 6, 6, 40]] }), views = sign.wholes({ width: 1e3, height: 1e3 });
				return [place, ...[sign.home, sign.scenic].map(({ at }) => views([-5, 5].map(side => G.add(at, G.mul(axes[1], side)))))];
			};
			emit({ wide: show(square(40)), tight: show(square(12)), out: show(square(2, 100)) });
		');

		['wide' => [$wide, $before, $after], 'tight' => [$tight, $tightBefore, $tightAfter], 'out' => [$out, $outBefore]] = $result;

		$this->assertEquals([[0, -12], 6, 6], [$wide, count(array_filter($before)), count(array_filter($after))], 'une vue large montre le nom à sa place et à celle du paysage, sur les trois écrans, ouverte et reculée');
		$this->assertTrue(count(array_filter($tightBefore)) > 0 and $tight !== [0, -12], 'une vue serrée le montre à sa place : il ne va pas si loin, mais à '.implode(', ', $tight));
		$this->assertEquals([], array_keys(array_filter($tightBefore, fn(bool $fits, int $view) => $fits and $tightAfter[$view] === FALSE, ARRAY_FILTER_USE_BOTH)), 'et aucune vue ne le perd');
		$this->assertEquals([0, [0, -12]], [count(array_filter($outBefore)), $out], 'une vue qui ne le montrait pas ne retient rien');

	}

	/**
	 * La place se choisit une fois par plan. Celle d'un visiteur suivait la frise, dont la hauteur décale la vue d'un demi-mètre.
	 */
	public function testTheSignTakesOnePlaceForEveryone(): void {

		$result = $this->lodged('
			// Une haie devant sa place, dont elle recule d\'un pas entier ou d\'un demi selon les carreaux que la vue pose dessus
			const views = [0, .13, .27, .41].map(shift => plant({ poles: [[-3, 0], [-2.4, 1]], shift }));
			const homes = views.map(sign => sign.home.at), alone = views.map(sign => { lodge(sign, {}); return G.length(G.sub(sign.scenic.at, sign.home.at)); });
			const places = [0, .13, .27, .41].map(shift => { const sign = plant({ poles: [[-3, 0], [-2.4, 1]], shift }); lodge(sign, { houses: [[-14, 0, 6, 6, 40]] }); return sign; });
			const far = list => Math.max(...list.map(p => G.length(G.sub(p, list[0]))));

			// Le paysage rallumé, ou relu avec d\'autres bâtiments
			const [sign] = places, held = sign.scenic, again = Array.from({ length: 10 }, (_, i) => { sign.plant(i % 2 ? sign.home : held); return [...sign.lodge(landscape({ houses: [[0, -12, 40, 40, 40]] }))].length; });
			emit({ homes: far(homes), alone: Math.max(...alone), lodged: far(places.map(({ scenic }) => scenic.at)), gone: G.length(G.sub(held.at, sign.home.at)), again, same: sign.scenic === held });
		');

		$this->assertTrue($result['homes'] > .05, 'sans paysage, les places diffèrent de '.round($result['homes'], 2).' m d\'une frise à l\'autre');
		$this->assertTrue($result['alone'] < 1, 'un paysage que rien n\'encombre la laisse chez elle, derrière ce que le plan porte, à '.round($result['alone'], 2).' m');
		$this->assertTrue($result['gone'] > 6, 'une tour l\'en écarte');
		$this->assertTrue($result['lodged'] < 1e-6, 'à la même place pour tous : '.$result['lodged'].' m');
		$this->assertEquals([array_fill(0, 10, 0), TRUE], [$result['again'], $result['same']], 'et rallumé dix fois, le paysage ne la cherche plus');

	}

	/**
	 * À sa meilleure place, le nom se perdait encore dans une maison : une lettre au quart cachée passait pour un centième du nom. Les lettres montent
	 * sur leurs piquets, d'un mètre à la fois, jusqu'à ce qu'aucun toit n'en touche une. La plus cachée se mesure ici en visant la caméra depuis
	 * chaque barre et son contour.
	 */
	public function testTheLettersRiseAboveTheHouse(): void {

		$result = $this->lodged('
			const show = (options, land, prepare = () => {}) => {
				const sign = plant(options);
				prepare(sign);
				const place = lodge(sign, land), { raise, at, footprint } = sign.scenic, high = Math.max(...sign.scenic.meshes[0].attributes.position.array.filter((_, i) => i % 3 === 1));
				const [under, left] = [raise - 1, raise].map(tried => lost(sign, { ...sign.scenic, raise: Math.max(0, tried) }, land));
				return { place, raise, lost: [under.hidden, left.hidden], sunk: [under.sunk, left.sunk], short: Math.round(100 * (G.dot(G.sub(footprint[2], at), axes[0]) - high * Math.SQRT2)) + 0 };
			};
			// Une maison partout à sa portée, puis une devant ses lettres quand rien ne lui permet de s\'en écarter
			const wide = high => ({ houses: [[0, 0, 66, 66, high]] }), before = { houses: [[-9, 0, 6, 30, 12]], clear: () => false };
			// Un toit à deux pentes, la première maison et son terrain dix mètres plus haut, et un terrain qui descend d\'un bout à l\'autre d\'un long nom
			const roof = { ...before, houses: [[-9, 0, 6, 30, 9, 3]] }, lifted = { ...before, houses: [[-9, 0, 6, 30, 12, 0, 10]] }, long = { name: "JARDIN" }, slope = { ...before, houses: [[-9, 0, 6, 70, 9]] };
			// Un appentis dont le seul pan monte vers elles, une maison de biais
			const leant = { ...before, houses: [[-9, 0, 6, 30, 6, 4, 0, 0, true]] }, turned = { ...before, houses: [[-9, 0, 5, 14, 8, 2, 0, Math.PI / 3]] };
			// Des lettres plantées au bord d\'un toit qui monte derrière elles, une souche devant l\'une d\'elles
			const edge = { ...before, houses: [[2.9, 0, 6, 30, 3.3, 4]] }, stack = { ...before, houses: [[-9, 0, 6, 30, 6]], chimneys: [[-7, 2.55, 6]] };
			// Une cabane devant une seule lettre d\'un long nom, de plus en plus haute
			const sheds = Array.from({ length: 12 }, (_, i) => show(long, { ...before, houses: [[-9, -7.65, 4, 3, 9 + i * .09]] }));
			const seen = opening => { const sign = plant({ opening }), points = [-5, 5].map(side => G.add(sign.home.at, G.mul(axes[1], side))), whole = sign.wholes({ width: 1e3, height: 1e3 }); return [0, 2, 3].map(raise => whole(points, raise).filter(fits => fits).length); };

			emit({
				alone: show({}, {}), near: show({ poles: [[-20, 0]] }, { houses: [[20, 0, 6, 6, 8], [-40, 0, 6, 30, 8]], roads: [-1], clear: () => false }),
				inside: show({}, wide(5)), before: show({}, before), roof: show({}, roof), edge: show({}, edge), leant: show({}, leant), turned: show({}, turned), stack: show({}, stack), lifted: show({ height: () => 10 }, lifted), slope: show({ ...long, height: (x, n) => .08 * aside({ x, n }) }, slope), sheds, high: show({}, wide(12)), tower: show({}, wide(40)),
				shifts: [0, .13, .27, .41].map(shift => show({ shift }, wide(5)).raise),
				// Une barre à onze mètres de haut sur l\'image, une allée à deux mètres et demi derrière ce que les lettres cachent, une vue qui se ferme au-dessus d\'elles
				bar: show({ poles: [[-8, 0, [17, 18]]] }, wide(5)).raise,
				path: show({}, wide(5), ({ home, site }) => site.kept.push({ p: G.add(home.at, G.mul(axes[0], site.reach + MapSceneSign.CLEAR + 2.5 * site.shade)), room: 0 })).raise,
				view: show({ opening: square(11) }, wide(5)).raise, seen: seen(square(11)),
				// Un toit qui n\'en cache que le pied, sous une barre qui leur interdit de monter. Puis une seule autre place, où une tour cache presque toute une lettre
				held: [{}, { clear: p => G.dot(p, axes[0]) < 3 && Math.abs(aside(p) + 12) < 6 }].map(({ clear }, i) => show({ poles: [[-8, 0, [14, 15]]] }, { houses: [[-8, 0, 6, 6, 6], ...(i > 0 ? [[-4, -14.55, 4, 4, 40]] : [])], clear }))
			});
		');

		['alone' => $alone, 'near' => $near, 'inside' => $inside, 'before' => $before, 'roof' => $roof, 'edge' => $edge, 'leant' => $leant, 'turned' => $turned, 'stack' => $stack, 'slope' => $slope, 'high' => $high, 'tower' => $tower] = $result;

		$this->assertEquals([0, 0], [$alone['raise'], $near['raise']], 'rien ne cache ses lettres, ou une maison derrière elles et une autre trop loin devant : elles restent à leur hauteur');

		foreach(['dans une maison' => $inside, 'derrière un mur' => $before, 'derrière un faite' => $roof, 'derrière un appentis' => $leant, 'derrière une maison de biais' => $turned, 'derrière une souche' => $stack, 'au bord d\'un toit' => $edge, 'sur une pente' => $slope] as $where => ['place' => $place, 'raise' => $raise, 'lost' => [$under, $left], 'sunk' => [$deep, $sunk]]) {
			$this->assertTrue($place === [0, 0] and $raise > 0 and $left === 0 and $sunk === 0, $where.', elle garde sa place et monte de '.$raise.' m : il reste '.($left * 100).' % de sa lettre la plus cachée, '.$sunk.' coins dans un toit');
			$this->assertTrue($under > 0 or $deep > 0, 'un mètre plus bas, il en resterait '.($under * 100).' %, et '.$deep.' coins');
		}

		$this->assertEquals([$before['raise'], $before['lost']], [$result['lifted']['raise'], $result['lifted']['lost']], 'autant sur un sol dix mètres plus haut');
		$this->assertEquals([array_fill(0, 12, 0), TRUE], [array_column(array_column($result['sheds'], 'lost'), 1), count(array_unique(array_column($result['sheds'], 'raise'))) > 1], 'une cabane n\'en touche aucune, si peu qu\'elle dépasse devant une seule');
		$this->assertEquals([0], array_values(array_unique(array_column([$alone, $inside, $before, $roof, $high], 'short'))), 'l\'emprise va jusqu\'au sol que cache le haut des lettres, montées ou non, au centimètre');

		$this->assertTrue($high['raise'] === 8 and $high['lost'][1] > 0 and $high['lost'][1] < $high['lost'][0], 'une maison trop haute : elles montent de huit mètres et pas plus, et '.($high['lost'][1] * 100).' % de la plus cachée le restent');
		$this->assertEquals([0, [1, 1]], [$tower['raise'], $tower['lost']], 'une tour : aucune hauteur n\'en montre rien, elles ne montent pas');
		$this->assertEquals(array_fill(0, 4, $inside['raise']), $result['shifts'], 'la même hauteur pour un membre et un visiteur');
		$this->assertEquals([3, 2], [$result['bar'], $result['path']], 'elles s\'arrêtent sous ce qui les surplombe, et avant de cacher ce que le plan porte derrière elles');
		$this->assertTrue($result['view'] === 2 and $result['seen'][0] === $result['seen'][1] and $result['seen'][1] > $result['seen'][2], 'et avant qu\'une vue ne perde le nom');

		['held' => [$clean, $worse]] = $result;

		$this->assertEquals([[0, -12], 0, 0], [$clean['place'], $clean['raise'], $clean['lost'][1]], 'un pied caché qu\'elles ne peuvent pas dégager en montant : elles vont où rien ne les cache');
		$this->assertTrue($worse['place'] === [0, 0] and $worse['raise'] === 0 and $worse['lost'][1] > 0 and $worse['lost'][1] < .25, 'mais pas là où une lettre se perdrait presque en entier : elles restent, le pied caché, '.($worse['lost'][1] * 100).' % de la plus cachée');

	}

	/**
	 * La recherche et le dessin bloquaient l'image : 39 ms pour l'une, jusqu'à 75 pour l'autre. Le paysage enchaine les étapes tant qu'il a du temps
	 * (`MapSceneLandscape.spread()`), chacune doit donc rester courte. Elles se comptent ici en regards vers une maison et en pièces dessinées.
	 */
	public function testThePlaceIsSoughtInSlices(): void {

		$result = $this->lodged('
			const { veil } = MapSceneHamlet, sought = poles => {
				const sign = plant({ poles }), steps = [[0, 0, 0]], count = (i, make) => function(...values) { steps.at(-1)[i]++; return make.apply(this, values); };
				MapSceneHamlet.veil = count(0, veil);
				for(const piece of sign.pieces.flat()) piece.clone = count(1, piece.clone);
				sign.site.addons = { mergeGeometries: count(2, mergeGeometries) };
				let empty = 0, changed = 0;
				for(const step of sign.lodge(landscape({ houses: [[0, 0, 66, 66, 5]] }))) {
					if(sign.scenic !== null && sign.scenic.meshes === undefined) empty++;
					if(sign.place !== sign.home || sign.group.children.some(({ geometry }, i) => geometry !== sign.home.meshes[i])) changed++;
					steps.push([0, 0, 0]);
				}
				return { empty, changed, steps: steps.length, most: [0, 1, 2].map(i => Math.max(...steps.map(step => step[i]))), total: [0, 1, 2].map(i => steps.reduce((sum, step) => sum + step[i], 0)), pieces: sign.pieces.flat().length };
			};
			// Le second poteau se retire du plan à la tranche `stop`
			const removed = Array.from({ length: 8 }, (_, stop) => {
				const sign = plant({ poles: [[-20, 0], [-20, 1]] }), work = sign.lodge(landscape({}));
				for(let k = 0; k < stop; k++) work.next();
				sign.site.decor.elements.pop().root = null;
				try { return [...work].length > 0 && sign.scenic !== null; } catch(error) { return error.message; }
			});
			// Quatre cents poteaux derrière elle : à chaque place essayée, chacun se compare au sol sous les lettres
			const crowd = (() => {
				let read = 0;
				const sign = plant({ poles: Array.from({ length: 400 }, (_, i) => [-20, i / 50 - 4]), height: () => { read++; return 0; } }), weights = [];
				for(const work = sign.lodge(landscape({})), state = { done: false }; state.done === false;) { const before = read; state.done = work.next().done; weights.push(read - before); }
				return [weights.reduce((sum, weight) => sum + weight, 0), Math.max(...weights), G.length(G.sub(sign.scenic.at, sign.home.at)) < 1];
			})();
			// Un poteau à portée d\'elle et un autre loin derrière : le premier lu ou le dernier, il l\'écarte autant
			const beside = Array.from({ length: 25 }, (_, i) => [[(i - 12) / 4, 0], [-20, 0]]).map(poles => [poles, [...poles].reverse()].map(poles => { const sign = plant({ poles, shift: .3 }); lodge(sign, {}); return G.dot(G.sub(sign.scenic.at, sign.home.at), axes[0]).toFixed(2); }));
			emit({ removed, crowd, beside, bare: sought([]), poles: sought(Array.from({ length: 12 }, (_, i) => [-20, i])), large: sought([[20, 0, ...Array.from({ length: 100 }, (_, i) => [i / 10, i / 10 + .1])]]) });
		');

		['bare' => ['empty' => $empty, 'changed' => $changed, 'steps' => $steps, 'most' => $most, 'total' => $total, 'pieces' => $pieces]] = $result;

		$this->assertTrue($total[0] > 700 and $most[0] <= 160, 'une étape vise une maison '.$most[0].' fois au plus, sur '.$total[0]);
		$this->assertEquals([[1, 1], [$pieces, 3]], [array_slice($most, 1), array_slice($total, 1)], 'et ne dessine qu\'une pièce, ou n\'en assemble qu\'une sorte');
		$this->assertEquals(0, $empty, 'la place ne se donne qu\'avec ses lettres : le paysage éteint entre deux étapes, puis rallumé, la planterait vide');
		$this->assertEquals(0, $changed, 'et l\'enseigne garde les siennes, chez elle, jusqu\'à la dernière étape');
		$this->assertEquals([$steps + 12, $steps + 1 + 18], [$result['poles']['steps'], $result['large']['steps']], 'elle ne lit qu\'un élément du plan, et soixante-quatre faces d\'un même');
		$this->assertTrue($result['crowd'][0] > 500 and $result['crowd'][1] <= 300, 'une étape lit '.$result['crowd'][1].' fois le sol, sur '.$result['crowd'][0]);
		$this->assertTrue($result['crowd'][2], 'et l\'enseigne garde sa place, que rien ne prend');
		$this->assertEquals(array_column($result['beside'], 1), array_column($result['beside'], 0), 'un obstacle compte à quelque rang qu\'il se lise');
		$this->assertTrue(count(array_unique(array_column($result['beside'], 0))) > 1, 'et il l\'écarte');
		$this->assertEquals(array_fill(0, 8, TRUE), $result['removed'], 'un élément retiré entre deux étapes ne l\'arrête pas');

	}

	/**
	 * Une lettre restait sur une route ou dans l'eau quand rien n'était libre à vingt-quatre mètres.
	 */
	public function testTheSignGoesFartherToLeaveARoadOrTheWater(): void {

		$result = $this->lodged('
			// Un étang rond sous elle, une allée de quatre-vingts centimètres qui part vers le fond, un ruisseau entre le milieu d\'une lettre et son bord
			const back = p => G.dot(p, axes[0]), pond = radius => p => Math.hypot(back(p), aside(p)) - radius, alley = side => p => Math.abs(aside(p) - side) - .4;
			const far = land => { const sign = plant({ name: "D S", opening: square(200) }), place = lodge(sign, land), letters = sign.pieces[0].map(({ userData }) => G.add(sign.scenic.at, G.mul(axes[1], userData.along))); return [place, Math.round(Math.min(...letters.map(land.shore)))]; };
			emit({
				pond: far({ shore: pond(50) }), alley: far({ shore: pond(50), lane: alley(-24) }), lake: far({ shore: pond(82) }), sea: far({ shore: pond(100) }),
				// La même vue sans la place où aller, et un toit partout au lieu de l\'eau
				narrow: lodge(plant({ opening: square(20) }), { shore: pond(50) }), roof: lodge(plant({ opening: square(200) }), { houses: [[0, 0, 100, 100, 5]] }),
				// Une route en biais entre elle et le terrain, qui passe derrière elle un peu plus loin sur le côté
				back: far({ shore: pond(50), roads: [[-15.4, 14.6]], lane: () => 9 }),
				// Une allée qui passe entre ses deux mots, puis le ruisseau
				between: lodge(plant({ name: "D S" }), { lane: alley(0) }), stream: lodge(plant(), { shore: p => Math.abs(aside(p) + 3.5) - .3 })
			});
		');

		$this->assertEquals([48, -24], $result['pond'][0], 'elle va jusqu\'à la première place au sec');
		$this->assertTrue($result['pond'][1] > 0, 'toutes ses lettres hors de l\'eau');
		$this->assertEquals([48, 24], $result['alley'][0], 'une allée passerait là entre ses mots : elle prend la suivante');
		$this->assertEquals([84, 0], $result['lake'][0], 'aussi loin que l\'étang le demande');
		$this->assertEquals([0, 0], $result['sea'][0], 'sans place à sec à quatre-vingt-dix mètres, elle garde la sienne');
		$this->assertEquals([[0, 0], [0, 0]], [$result['narrow'], $result['roof']], 'elle ne sort pas de la vue pour cela, et ne va pas si loin pour un toit');
		$this->assertEquals([0, 60], $result['back'][0], 'elle préfère à une place plus proche celle qui est du côté de la structure');
		$this->assertEquals([0, 0], $result['between'], 'un nom dont aucune lettre n\'est touchée ne bouge pas');
		$this->assertEquals([0, 6], $result['stream'], 'un ruisseau plus étroit qu\'une demi-lettre se voit sous elle');

	}

	/**
	 * L'enseigne se replantait où elle était quand le paysage ne la déplaçait que de côté. Des lettres montées tiennent encore au sol par leurs
	 * piquets, et le paysage éteint les rend comme elles étaient.
	 */
	public function testTheSceneFollowsTheMovedSign(): void {

		$result = $this->lodged('
			const height = (x, n) => .01 * (x * x + n * n), sign = plant({ height }), { home } = sign;
			const spans = [], scene = Object.assign(Object.create(MapScene.prototype), {
				sign, ambience: { returning: false }, decor: { sign: home, active: false }, everything: ["plan", ...sign.footprint], framings: ["avant", "structure"], controls: { minZoom: 0 }, renderer: { shadowMap: { needsUpdate: false } },
				span: (T, points) => { spans.push([...points]); return "ensemble"; }, usable: () => 1, zoomFloor: () => .5
			});
			// Chaque place se dessine d\'avance, comme `lodge()` le fait : la scène n\'a plus rien à dessiner quand elle y va
			const place = (back, side, raise = 0) => { const at = spot(back, side); return draw(sign, { at, raise, footprint: sign.site.cover(at, raise) }); };
			let late = 0;
			const read = () => [scene.decor.sign === sign.place, scene.everything.length, scene.everything.slice(-4).every((p, i) => p === sign.footprint[i]), scene.framings[0], scene.controls.minZoom, scene.renderer.shadowMap.needsUpdate];
			const drawn = () => sign.group.children.map(({ geometry }) => [...geometry.attributes.position.array]), high = (array, move) => array.flatMap((v, i) => (i % 3 === 1) ? [move(v, i)] : []);

			// Un creux, dont la pente change d\'une place à l\'autre : ce que chaque lettre monte sur le sol plat, de côté seulement, de biais, plus haut, puis de retour
			const bare = plant(), [flat, stakes] = bare.group.children.map(({ geometry }) => [...geometry.attributes.position.array]), own = JSON.stringify([drawn(), sign.group.position]);
			const places = [place(0, 12), place(12, -6), place(12, -6, 5), home];
			sign.site.addons = { mergeGeometries: pieces => { late++; return mergeGeometries(pieces); } };
			const moves = places.map(to => {
				scene.renderer.shadowMap.needsUpdate = false;
				scene.moveSign(THREE, to);
				const { x, y, z } = sign.group.position, grounds = [-.5, .5].map(at => G.add(to.at, G.mul(axes[1], at * MapSceneSign.STEP))).map(p => height(p.x, p.n)), [plates, posts] = drawn();
				const gap = lift => Math.min(...grounds.map(ground => Math.abs(y + lift - ground)));
				// Un piquet garde son bout enterré, et monte de l\'autre avec les lettres
				const off = [high(plates, (v, i) => gap(v - flat[i] - to.raise)), high(posts, (v, i) => gap(v - stakes[i] - (stakes[i] > 0 ? to.raise : 0)))];
				return { gone: Math.hypot(x - to.at.x, z + to.at.n), foot: sign.footprint === to.footprint, off: off.map(gaps => Math.max(...gaps)), kept: read() };
			});
			const given = JSON.stringify([drawn(), sign.group.position]) === own;
			scene.moveSign(THREE, home);

			// Les deux places restent dessinées : la scène quittée libère l\'une et l\'autre
			const freed = new Set(), left = [home, sign.scenic = places[2]].flatMap(({ meshes }) => meshes);
			for(const geometry of left) geometry.addEventListener("dispose", () => freed.add(geometry));
			sign.dispose();
			emit({ moves, given, late, freed: [freed.size, new Set(left).size], buried: Math.min(...high(stakes, v => v)), spans: spans.map(points => points.length) });
		');

		foreach($result['moves'] as $i => $move) {
			$this->assertTrue($move['gone'] < 1e-6 and $move['foot'], 'déplacement '.$i.' : les lettres et l\'emprise sont à la nouvelle place');
			$this->assertTrue($move['off'][0] < .01, 'chacune à la hauteur du sol sous elle, à '.round($move['off'][0], 2).' m');
			$this->assertTrue($move['off'][1] < .01, 'sur ses piquets, qui entrent dans le sol, à '.round($move['off'][1], 2).' m');
			$this->assertEquals([TRUE, 5, TRUE, 'ensemble', .5, TRUE], $move['kept'], 'le décor, la vue d\'ensemble, le recul permis et l\'ombre la suivent');
		}

		$this->assertTrue($result['given'] and $result['buried'] < 0, 'revenue chez elle, l\'enseigne est la même au chiffre près');
		$this->assertEquals([5, 5, 5, 5], $result['spans'], 'la même place redemandée ne refait rien');
		$this->assertEquals(0, $result['late'], 'et aucune ne se dessine au moment d\'y aller');
		$this->assertEquals([6, 6], $result['freed'], 'la scène quittée libère les deux enseignes');

	}

	/**
	 * Le nom du bourg ne passe pas par l'enseigne du plan : aucun fichier du bourg ne la nomme, son contour ne peut donc pas l'atteindre.
	 */
	public function testTownNameIsNotTheSign(): void {

		$files = glob(LIME_DIRECTORY.'/accounting/town/static/js/*.js');

		$this->assertTrue(count($files) > 0, 'les fichiers du bourg se lisent');
		$this->assertEquals([], array_values(array_filter($files, fn($file) => str_contains(file_get_contents($file), 'MapSceneSign'))), 'aucun fichier du bourg ne nomme MapSceneSign');

	}

	/**
	 * Un scénario de `run()` où `plant()` pose une enseigne sur un sol plat, au fond du terrain, et `lodge()` rend sa place dans un paysage, en
	 * mètres depuis la sienne : vers le fond, puis de côté. Maisons, routes et poteaux se donnent dans ces mêmes axes, une maison par son milieu,
	 * sa profondeur, sa largeur, sa hauteur, celle de son toit, l'altitude de son pied, l'angle dont elle tourne et si son toit n'a qu'un pan, un
	 * poteau par son pied et, s'il a des trous, le bas et le haut de chaque morceau.
	 */
	private function lodged(string $scenario): array {

		$result = $this->run('
			const G = ScenePlanGeometry, axes = [{ x: -Math.SQRT1_2, n: Math.SQRT1_2 }, { x: Math.SQRT1_2, n: Math.SQRT1_2 }];
			const spot = (back, side) => G.add(G.mul(axes[0], back), G.mul(axes[1], side)), aside = p => G.dot(p, axes[1]);
			const terrain = [[-60, -60], [-60, 60], [-5, 60], [-5, -60]].map(([back, side]) => spot(back, side));
			const square = (half, side = 0) => [[-half, -half], [half, -half], [half, half], [-half, half]].map(([i, j]) => spot(i, side + j));

			// Le regard va du sud-est au nord-ouest. `shift` le recule comme le fait la frise
			const plant = ({ name = "DS", poles = [], opening = square(40), shift = 0, height = () => 0 } = {}) => {
				const target = spot(shift, 0), elements = poles.map(([back, side, ...parts]) => {
					const root = new THREE.Group(), p = spot(back, side);
					root.add(new THREE.Mesh(mergeGeometries((parts.length > 0 ? parts : [[0, 12]]).map(([low, high]) => new THREE.BoxGeometry(.1, high - low, .1).translate(0, (low + high) / 2, 0))), new THREE.MeshBasicMaterial()));
					root.position.set(p.x, 0, -p.n);
					return { def: { family: "other" }, flat: false, root };
				});
				return new MapSceneSign({
					THREE, addons: { mergeGeometries }, plan: { name }, geometry: { beds: [], corners: () => [], height, zones: new Map([[1, terrain]]) },
					camera: { position: new THREE.Vector3(60 + target.x, 60, 60 - target.n) }, controls: { target: new THREE.Vector3(target.x, 0, -target.n) },
					opening, crops: { beds: new Map() }, boards: { places: [] }, decor: { elements }, parent: new THREE.Group(), gradientMap: null
				});
			};

			// La direction du faite d\'une maison tournée de `turn`, et celle du bord haut de son toit s\'il n\'a qu\'un pan
			const ridge = turn => { const u = G.add(G.mul(axes[1], Math.cos(turn)), G.mul(axes[0], Math.sin(turn))); return [u, { x: -u.n, n: u.x }]; };

			// Une souche, sur le toit de la première maison : son milieu, et l\'altitude de son pied
			const landscape = ({ houses = [], chimneys = [], roads = [], kind = "route", traced = false, lane = p => Math.min(500, ...roads.map(road => Math.abs(G.dot(p, axes[0]) - road) - 3)), shore = () => 500, clear = () => true, land = 1e3 }) => {
				const lines = roads.map(road => [spot(road[0] ?? road, -200), spot(road[1] ?? road, 200)]);
				return {
					hamlet: { bodies: houses.map(([back, side, width, length, high, rise = 0, ground = 0, turn = 0, lean = false]) => ({ ...spot(back, side), u: ridge(turn)[0], length, width, high, rise, lean, ground })).map((body, i) => ({ ...body, chimney: chimneys[i] ? { ...spot(...chimneys[i]), y: chimneys[i][2], s: .62, sx: .8, h: 1.5 / .62 } : null })) },
					trails: traced ? [] : lines.map(line => ({ kind, line })), elements: traced ? lines.map(trace => ({ kit: "route", trace })) : [],
					lane: (x, n) => lane({ x, n }), shore: (x, n) => shore({ x, n }), zone: (x, n) => G.inside({ x, n }, terrain) ? -1 : 1, break: { clear: (x, n) => clear({ x, n }) }, s: { framingLandscape: { width: land, height: land } }
				};
			};

			const draw = (sign, place) => { for(const step of sign.draw(place)); return place; };

			// Plantée à `place`, la part de sa lettre la plus cachée, contour compris, d\'où un segment vers la caméra traverse une maison, et les coins
			// de ses lettres qui sont dans une maison
			const lost = (sign, place, { houses = [], chimneys = [] }) => {

				sign.plant(draw(sign, place));
				sign.group.updateMatrixWorld(true);

				const camera = new THREE.Vector3(1, 1, 1).normalize(), front = new THREE.Vector3(1, 0, 1).normalize(), { position } = sign.group.children[2].geometry.attributes, letters = new Map();

				// Les murs, puis le toit que dessine le nuanceur, en lames de dix centimètres : ses pans, leur épaisseur et leurs débords, sauf au bord
				// haut d\'un appentis. Chacun par les deux directions de sa maison, son milieu sur elles, sa profondeur, sa largeur, son bas et son haut
				const blocks = [...houses, ...chimneys.map(([back, side, foot]) => [back, side, .99, .77, 1.5, 0, foot])].flatMap(([back, side, width, length, high, rise = 0, ground = 0, turn = 0, lean = false]) => {
					const eave = Math.min(.42, .06 * width), rake = Math.min(.35, .05 * width), deep = width + (lean ? 1 : 2) * eave, blades = (rise > 0) ? Math.ceil(deep / .1) : 1, thin = deep / blades;
					const [u, w] = ridge(turn), [along, across] = [u, w].map(axis => G.dot(spot(back, side), axis));
					return [[u, w, across, along, width, length, ground - 5, ground + high], ...Array.from({ length: blades }, (_, i) => (i + .5) * thin - width / 2 - eave).flatMap(at => {
						const pan = ground + high + rise * (lean ? .5 + at / width : 1 - 2 * Math.abs(at) / width);
						return [[u, w, across + at, along, thin, length + 2 * rake, pan - .12, pan + .1], ...(Math.abs(at) < width / 2 && rise > 0 ? [[u, w, across + at, along, thin, length, ground + high, pan + .1]] : [])];
					})];
				});

				// Un pavé est coupé par le segment si ses trois tranches ont un bout commun
				const crossed = point => blocks.some(([u, w, across, along, width, length, low, high]) => {
					const p = { x: point.x, n: -point.z }, spans = [[G.dot(p, w) - across, G.dot({ x: camera.x, n: -camera.z }, w), width / 2], [G.dot(p, u) - along, G.dot({ x: camera.x, n: -camera.z }, u), length / 2], [point.y - (low + high) / 2, camera.y, (high - low) / 2]]
						.map(([from, along, half]) => (Math.abs(along) < 1e-9) ? (Math.abs(from) < half ? [0, Infinity] : [Infinity, 0]) : [(-half - from) / along, (half - from) / along].sort((a, b) => a - b));
					return Math.min(...spans.map(([, to]) => to)) > Math.max(0, ...spans.map(([from]) => from));
				});

				for(let i = 0; i < position.count; i += 3) {
					const [a, b, c] = [i, i + 1, i + 2].map(k => new THREE.Vector3().fromBufferAttribute(position, k).applyMatrix4(sign.group.matrixWorld)), normal = b.clone().sub(a).cross(c.clone().sub(a)), area = normal.length() / 2;
					if(normal.normalize().dot(front) < .99) continue;
					const letter = sign.pieces[2][Math.floor(i / 36)].userData.along, sum = letters.get(letter) ?? [0, 0], sides = Math.ceil(Math.max(a.distanceTo(b), b.distanceTo(c), c.distanceTo(a)) * 5);
					for(let u = 0; u <= sides; u++) for(let v = 0; u + v <= sides; v++) {
						const hidden = crossed(a.clone().addScaledVector(b.clone().sub(a), u / sides).addScaledVector(c.clone().sub(a), v / sides)), part = area / ((sides + 1) * (sides + 2) / 2);
						letters.set(letter, [sum[0] += hidden ? part : 0, sum[1] += part]);
					}
				}

				const corners = sign.group.children[0].geometry.attributes.position, sunk = Array.from({ length: corners.count }, (_, i) => new THREE.Vector3().fromBufferAttribute(corners, i).applyMatrix4(sign.group.matrixWorld)).filter(point => {
					const p = { x: point.x, n: -point.z };
					return blocks.some(([u, w, across, along, width, length, low, high]) => Math.abs(G.dot(p, w) - across) < width / 2 && Math.abs(G.dot(p, u) - along) < length / 2 && point.y > low && point.y < high);
				}).length;

				return { hidden: Math.max(...[...letters.values()].map(([hidden, whole]) => Math.ceil(1e4 * hidden / whole) / 1e4)), sunk };

			};

			const lodge = (sign, land) => {
				for(const step of sign.lodge(landscape(land)));
				const gone = G.sub(sign.scenic.at, sign.home.at);
				return axes.map(axis => Math.round(G.dot(gone, axis)) + 0);
			};

			'.$scenario.'
		');

		$this->assertTrue($result !== [], 'node rend un résultat');

		return $result;

	}

	/**
	 * Joue un scénario sous node avec les fichiers de la scène chargés comme le navigateur les charge, et three, et rend ce qu'il
	 * émet.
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
				const { mergeGeometries } = await import("file://" + directory + "/base/scene/static/lib/three-0.170.0.BufferGeometryUtils.js");

				const source = ["base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js", "production/map/static/js/sceneLayer.js", "production/map/static/js/sceneDecor.js", "production/map/static/js/sceneBreak.js", "production/map/static/js/sceneHamlet.js", "production/map/static/js/sceneLandscape.js"].map(file => readFileSync(directory + "/" + file, "utf8")).join("\n");
				const context = vm.createContext({ window: {}, document: { addEventListener: () => {} }, console, clearTimeout, performance: { now: () => performance.now() } });
				const { MapScene, MapSceneSign, MapSceneHamlet, ScenePlanGeometry } = vm.runInContext(source + "\n;({ MapScene, MapSceneSign, MapSceneHamlet, ScenePlanGeometry })", context);

				'.$scenario.'
			})().catch(error => process.stderr.write(String(error.stack)));
		';

		return $this->evalNode($script) ?? [];

	}

}
