<?php
namespace scene;

/**
 * Un pied couvre le passe-pied, il n'atteint pas la planche voisine : à cette taille-là, on lirait deux séries sur la même planche.
 * Seul sur une série plus courte que lui, il n'entre pas de plus loin dans la série voisine de sa planche. Cela vaut pour toutes les
 * espèces, à toutes les largeurs, sauf un arbre, qui garde sa taille vraie.
 *
 * Une espèce dont les fruits sortiraient de sa planche, ou qui s'y lirait comme une autre, déclare la part que son pied en couvre au plus
 * (`fill`, `model/species.json`) : la fraise, dont les fruits se couchent au-delà des feuilles, la courgette, qui les porte dans son
 * module, la sucrine, que le plancher de lisibilité rendrait aussi grande qu'une romaine, les laitues pommée et batavia,
 * dont la collerette étalée sort d'une planche de 80 cm. Un modèle aligné sur son rang, comme la courge, y déclare sa longueur : elle
 * suit la largeur de la planche. La taille du pied vient de `crop.js`, la place et la taille du fruit de `fruit.js` : l'un peut bouger
 * sans l'autre, et le débord ne se voit qu'à l'écran.
 *
 * Un fruit reste sur la part de planche de sa série : sur la planche voisine ou sur la série d'à côté, il ferait croire à la mauvaise
 * culture. Couché, il ne sort pas de sa planche ; pendu à son pied, il suit les feuilles au-dessus du passe-pied. `fruit.place()` reçoit
 * pour cela les bords de la planche (`bed`). Un fruit pendu qui en sortirait revient vers le collet au lieu de disparaitre : un pied
 * sans ses fruits ne dit plus qu'il se récolte.
 *
 * Un fruit tient à son pied ou à la terre du jour où il se noue à la récolte, pour la même raison : sa place est une fraction de
 * l'emprise et de la hauteur, relevée une fois sur le modèle, et sa taille des mètres. Un modèle repris, une planche large, qui
 * grandit le pied sans grossir le fruit, et un fruit encore petit l'écartent chacun de la feuille qu'il touchait. Une planche étroite
 * fait l'inverse : le pied y est bas, le fruit garde sa taille, et ce qui pend entrerait en terre.
 *
 * Un fruit lourd couché au sol se voit entre les feuilles : c'est à lui qu'on reconnait une courge d'une courgette, et ramené au
 * collet ou enfoncé en terre il disparait sans qu'aucune place soit fausse.
 *
 * Un fruit garde sa place du nouage à la récolte, pendant que son pied grandit : jugée au jour le jour, elle passerait d'une feuille à
 * l'autre, et le fruit disparaitrait le jour où il ne tient plus dans la part de sa série. Et le fruit d'un pied qui court suit son pied,
 * qu'une série courte rapetisse.
 *
 * Le catalogue, les modèles cuits, `crop.layout()` et `fruit.place()` sont ceux du produit, joués sous node. Le grossissement et
 * les pas sont ceux du plan 3D (`MapSceneCrops`, production/map/static/js/scene.js), et chaque pied y est aussi large que l'écart
 * de taille d'un pied à l'autre le permet.
 *
 * Aucune écriture, aucune base ouverte.
 *
 * Lancement : dev/test package=scene file=BedFit
 */
class BedFitTest extends \Test {

	/**
	 * Ce qu'une pointe de fruit peut dépasser, en mètres : un cinquième de pixel à la vue de travail (20 px/m).
	 */
	const float TOLERANCE = .01;

	/**
	 * Ce dont un fruit qui grossit d'un dixième s'écarte au plus, en mètres : son pied grandit avec lui.
	 */
	const float JUMP = .1;

	/**
	 * Ce qu'un fruit prend au plus de plus que sa part du pied sur une série de 10 m.
	 */
	const float FOLLOWS = 1.1;

	/**
	 * La part de sa taille sur une série de 10 m qu'il garde au moins sur une série de 3 m, que son pied ne remplit pas.
	 */
	const float WHOLE = .95;

	/**
	 * Ce que la hauteur d'un pied reçoit au plus de plus que son emprise (`crop.size()`), au-delà de quoi une touffe basse se lit
	 * comme un bouquet.
	 */
	const float STRETCH = 1.25;

	/**
	 * Le passe-pied le plus courant, en mètres : au-delà, une feuille est sur la planche voisine.
	 */
	const float ALLEY = .4;

	/**
	 * Ce que les feuilles d'un pied rapetissé laissent au plus du passe-pied, en mètres : un pied ne perd sa taille que pour le tenir.
	 */
	const float SPARE = .01;

	/**
	 * La part de la largeur de la planche que couvrent au moins les feuilles d'un modèle aligné sur son rang : son pied la garnit seul, et
	 * une longueur (`fill`) trop courte le rend étroit d'autant.
	 */
	const float FILLED = .9;

	/**
	 * La part de la longueur de la planche que couvrent au moins, mis bout à bout, les pieds d'un modèle aligné sur son rang : un pas
	 * (`pitch`) trop grand laisse la terre nue de l'un à l'autre.
	 */
	const float PLANTED = .6;

	/**
	 * Le vide laissé au plus entre un fruit et son pied, en mètres : un peu plus d'un demi-pixel à la vue de travail.
	 */
	const float HOLD = .03;

	/**
	 * La part de ses fruits pendus qu'une espèce garde au moins sur une longue série : il en manque sous les plus grands pieds, sur une
	 * planche étroite surtout, là où aucune feuille ne les tient assez près du collet.
	 */
	const float KEPT = .9;

	/**
	 * Ce qu'un pied en garde au moins, si courte que soit sa série.
	 */
	const int FEWEST = 2;

	/**
	 * Les espèces dont le fruit, couché au sol et plus gros qu'une feuille, fait reconnaitre la planche.
	 */
	const array HEAVY = [
		'courge', 'butternut', 'potimarron', 'courge-spaghetti',
		'melon', 'melon-charentais', 'melon-jaune', 'melon-vert', 'pasteque',
	];

	/**
	 * La part de ces fruits que les feuilles cachent au plus. Une courge à sa place, à partir de .34 de l'emprise du pied, est cachée de
	 * 25 à 31 % selon la planche ; ramenée vers le collet, elle l'est à moitié dès .28, et de 51 à 70 % à .22.
	 */
	const float COVERED = .5;

	/**
	 * La part de ces fruits que la terre cache au plus. À plat elle n'en cache rien, et une courge passe 1 % vers 16 cm d'enfoncement.
	 */
	const float SUNK = .01;

	public function testDeclaredSpeciesStayOnTheirBed(): void {

		$result = $this->play('
				const filled = species.list.filter(entry => entry.fill !== undefined);
				const models = crop.models(baked, filled);

				// Un modèle aligné déclare sa longueur sur le rang, pas sa largeur, et une espèce qui porte ses fruits dans son module la place de
				// ses fruits, pas de ses feuilles : l\'un et l\'autre se jugent aux deux tests suivants
				const declared = filled.filter(({ slug }) => !models.get(slug).aligned && models.get(slug).dressed === null);
				const beds = [];

				for(const { slug } of declared) {

					const model = models.get(slug);

					// La largeur d\'une planche se saisit en centimètres entiers : chacune se joue, un rang s\'ouvrant à une largeur précise
					for(let centimetres = 30; centimetres <= 250; centimetres++) {

						const width = centimetres / 100;
						const { size, rows, band } = crop.layout(model, { width, length: 10, scale: 2.5, density: 1.25, minPitch: .4, inset: .2 });
						const plants = Array.from({ length: 240 }, (_, i) => ({ slug, seed: (i + 1) * 7919, x: 0, y: 0, z: width * ((1 - band) / 2 + band * (i % rows + .5) / rows), d: size.d * 1.12, h: size.h * 1.12, rot: i * 2.4 }));

						const leaves = Math.max(...plants.map(plant => {
							matrix.compose(position.set(plant.x, plant.y, plant.z), turn.setFromAxisAngle(up, plant.rot), scale.set(plant.d, plant.h, plant.d));
							return outside(model.geometry, "z", width);
						}));

						const { pools } = fruit.place(new THREE.Group(), material, shapes, plants, new Map(), random, { grow: 1.7, models });
						const fruits = Math.max(...[...pools].flatMap(([name, { mesh }]) => Array.from({ length: mesh.count }, (_, i) => {
							mesh.getMatrixAt(i, matrix);
							return outside(shapes.get(name), "z", width);
						})));

						beds.push({ slug, centimetres, leaves, fruits: (slug in fruit.registry) ? fruits : 0, stretch: size.h / size.d / (model.h / model.d) });

					}

				}

				return { declared: declared.map(entry => entry.slug), fruited: declared.map(entry => entry.slug).filter(slug => slug in fruit.registry), beds };
		', 'ce test pose des pieds et leurs fruits sur leur planche');

		$this->assertTrue(in_array('fraise', $result['declared'] ?? [], TRUE), 'la fraise, dont les fruits se couchent au-delà des feuilles, déclare sa part de planche (fill, model/species.json)');
		$this->assertTrue(in_array('sucrine', $result['declared'] ?? [], TRUE), 'la sucrine, que le plancher de lisibilité rendrait aussi grande qu\'une romaine, déclare sa part de planche (fill, model/species.json)');
		$this->assertTrue(in_array('laitue-pommee', $result['declared'] ?? [], TRUE), 'la laitue pommée, dont la collerette sort d\'une planche de 80 cm, déclare sa part de planche (fill, model/species.json)');
		$this->assertTrue(in_array('laitue-batavia', $result['declared'] ?? [], TRUE), 'la laitue batavia, dont les feuilles étalées sortent d\'une planche de 80 cm, déclare sa part de planche (fill, model/species.json)');
		$this->assertTrue(in_array('fraise', $result['fruited'] ?? [], TRUE), 'la fraise est au registre des fruits (fruit.js), sans quoi le débord des siens ne se mesure pas');

		$outside = [];
		$stretched = [];

		foreach($result['beds'] ?? [] as $bed) {

			$name = $bed['slug'].' sur '.$bed['centimetres'].' cm';

			foreach(['leaves' => 'feuilles', 'fruits' => 'fruits'] as $key => $label) {
				// Une position qui n'est pas un nombre, ou aucun fruit posé, arrive en NULL
				if($bed[$key] === NULL) {
					$outside[] = $name.', '.$label.' : aucune position';
				} else if($bed[$key] > self::TOLERANCE) {
					$outside[] = $name.', '.$label.' : '.round($bed[$key] * 100, 1).' cm';
				}
			}

			if($bed['stretch'] > self::STRETCH + 1e-6) {
				$stretched[] = $name.' : '.round($bed['stretch'], 2).' fois';
			}

		}

		$this->assertEquals([], $outside, 'pieds qui sortent de leur planche de plus de '.(self::TOLERANCE * 100).' cm : '.implode(', ', $outside));
		$this->assertEquals([], $stretched, 'pieds étirés en hauteur de plus d\'un quart par rapport à leur emprise : '.implode(', ', $stretched));

	}

	public function testFeetStayOffTheNextBed(): void {

		$result = $this->play('
				const ALLEY = '.self::ALLEY.', SPARE = '.self::SPARE.';
				const models = crop.models(baked, species.list);
				const feet = [];

				for(const { slug, family, fill } of species.list) {

					const model = models.get(slug);

					// Du pied au bout de sa plus longue feuille, en mètres pour une emprise d\'un mètre, à tous les angles s\'il tourne au hasard. Le
					// pied chargé de fruits et le pied cueilli se posent à la même échelle que lui
					let along = 0, across = 0;

					for(const { geometry: { attributes: { position: vertices } }, d } of [model, model.dressed, model.picked].filter(foot => foot !== null)) {
						for(let k = 0; k < vertices.count; k++) {
							const x = Math.abs(vertices.getX(k)) * d / model.d, z = Math.abs(vertices.getZ(k)) * d / model.d;
							along = Math.max(along, model.aligned ? x : Math.hypot(x, z));
							across = Math.max(across, model.aligned ? z : Math.hypot(x, z));
						}
					}

					const foot = { slug, tree: family === "tree", beds: 0, resized: 0, sides: { out: -Infinity }, ends: { out: -Infinity }, spare: { out: -Infinity } };
					const keep = (name, out, length, centimetres) => {
						if(!Number.isNaN(foot[name].out) && !(out <= foot[name].out)) {
							foot[name] = { out, length, centimetres };
						}
					};

					for(const length of [1, 2, 3, 10]) {

						for(let centimetres = 30; centimetres <= 250; centimetres++) {

							const width = centimetres / 100;
							const { size, rows, count, pitch, band } = crop.layout(model, { width, length, scale: 2.5, density: 1.25, minPitch: .4, inset: .2 });
							const stray = crop.scatter(model) * pitch, reach = size.d * 1.12;

							// Le rang le plus près du bord, dont un pied de parterre s\'écarte sans quitter la bande des rangs
							const side = across * reach - Math.max(width * (1 - band) / 2, width * ((1 - band) / 2 + band / 2 / rows) - stray);

							// Seul un pied unique est plus long que sa série : le premier de plusieurs mord sur la voisine comme tout pied sur le suivant
							const end = (count === 1) ? along * reach + stray - length / 2 : -Infinity;

							foot.beds++;
							foot.resized += (size.d === model.d) ? 0 : 1;
							keep("sides", side, length, centimetres);
							keep("ends", end, length, centimetres);

							// La taille que la planche donnerait sans voisine
							if(fill === undefined && size.d < crop.size(model, width, 2.5).d - 1e-6) {
								keep("spare", ALLEY - Math.max(side, end), length, centimetres);
							}

						}

					}

					feet.push(foot);

				}

				return { feet };
		', 'ce test mesure le pied de chaque espèce sur sa planche');

		$slugs = array_column($result['feet'] ?? [], 'slug');

		foreach(['rhubarbe', 'cardon', 'tomate', 'amarante', 'courgette', 'courge', 'pomme'] as $slug) {
			$this->assertTrue(in_array($slug, $slugs, TRUE), $slug.' compte parmi les espèces mesurées');
		}

		$outside = [];
		$small = [];
		$trees = [];

		foreach($result['feet'] ?? [] as $foot) {

			$this->assertEquals(4 * 221, $foot['beds'], 'chaque largeur et chaque longueur se mesure : '.$foot['slug']);

			if($foot['tree']) {
				if($foot['resized'] > 0) {
					$trees[] = $foot['slug'];
				}
				continue;
			}

			foreach(['sides' => ['sur la planche voisine', self::ALLEY], 'ends' => ['sur la série voisine', self::ALLEY], 'spare' => ['de passe-pied libre sous un pied rapetissé', self::SPARE]] as $key => [$label, $limit]) {

				// L'infini de ce qui ne s'est jamais mesuré, et une position qui n'est pas un nombre, arrivent en NULL
				['out' => $out, 'centimetres' => $centimetres, 'length' => $length] = $foot[$key] + ['centimetres' => NULL, 'length' => NULL];

				if($centimetres === NULL) {
					continue;
				}

				if($out === NULL or $out > $limit + 1e-6) {
					$message = $foot['slug'].' sur '.$centimetres.' cm, série de '.$length.' m : '.($out === NULL ? 'aucune position' : round($out * 100).' cm').' '.$label;
					if($key === 'spare') {
						$small[] = $message;
					} else {
						$outside[] = $message;
					}
				}

			}

		}

		$this->assertEquals([], $outside, 'pieds qui sortent de leur part de planche de plus de '.(self::ALLEY * 100).' cm (room(), crop.js) : '.implode(', ', $outside));
		$this->assertEquals([], $small, 'pieds rapetissés plus que le passe-pied ne le demande (room(), crop.js) : '.implode(', ', $small));
		$this->assertEquals([], $trees, 'arbres qui ne gardent pas leur taille vraie (size(), crop.js) : '.implode(', ', $trees));

	}

	public function testFruitsStayOnTheirSeries(): void {

		$result = $this->play('
				const INSET = .2;

				// Un arbre garde sa taille vraie, et ses fruits sont dans son houppier. Un fruit pendu au pied le suit au-dessus du passe-pied ;
				// couché (lift), ou porté par le module, il reste sur la planche
				const models = crop.models(baked, species.list.filter(entry => entry.family !== "tree" && (entry.fruitModule !== undefined || entry.slug in fruit.registry)));
				const bearing = [...models.keys()];
				const grounded = bearing.filter(slug => models.get(slug).dressed ? models.get(slug).dressed.fruits !== null : fruit.registry[slug](random(1)).some(({ lift }) => lift !== undefined));
				const beds = [];

				for(const slug of bearing) {

					const model = models.get(slug), { dressed } = model;

					// Chaque centimètre pour un fruit couché, comme ci-dessus ; le tirage des fruits change d\'une largeur à l\'autre. Une série
					// d\'un mètre, la plus courte du plan, est moins longue que certains pieds
					const hung = !grounded.includes(slug), step = hung ? 10 : 1;

					for(const [length, centimetres] of [10, 1].flatMap(length => Array.from({ length: Math.floor(220 / step) + 1 }, (_, i) => [length, 30 + i * step]))) {

						const width = centimetres / 100;
						const { size, rows, count, band } = crop.layout(model, { width, length, scale: 2.5, density: 1.25, minPitch: .4, inset: INSET });

						const plants = Array.from({ length: 6 * length }, (_, i) => {
							const along = INSET / 2 + (i % count + .5) * (length - INSET) / count;
							const across = width * ((1 - band) / 2 + band * (Math.floor(i / count) % rows + .5) / rows);

							// Un modèle aligné suit le rang, dans un sens ou dans l\'autre
							const rot = model.aligned ? i % 2 * Math.PI : (centimetres + i) * 2.4 % (2 * Math.PI);

							return { slug, seed: centimetres * 977 + i, x: along, y: 0, z: across, d: size.d * 1.12, h: size.h * 1.12, rot, bed: { angle: 0, x: [-along, length - along], z: [-across, width - across] } };
						});

						const set = (plant, wide, tall) => matrix.compose(position.set(plant.x, plant.y, plant.z), turn.setFromAxisAngle(up, plant.rot), scale.set(plant.d * wide, plant.h * tall, plant.d * wide));

						// Un pied qui porte ses fruits en l\'air ne se juge pas à la terre qu\'il garnit
						const lying = model.aligned && !hung;
						let left = width, right = 0, sides = 0, ends = 0, fruits = 0, grown = 0, least = Infinity;

						const lay = shape => {
							sides = Math.max(sides, outside(shape, "z", width));
							ends = Math.max(ends, outside(shape, "x", length));
							fruits++;
						};

						for(const plant of plants) {
							set(plant, 1, 1);
							if(lying) {
								for(let k = 0; k < model.geometry.attributes.position.count; k++) {
									point.fromBufferAttribute(model.geometry.attributes.position, k).applyMatrix4(matrix);
									left = Math.min(left, Math.max(0, point.z));
									right = Math.max(right, Math.min(width, point.z));
								}
							}
							if(dressed) {
								set(plant, dressed.d / model.d, dressed.h / model.h);
								lay(dressed.fruits.geometry);
							}
						}

						const pick = plants => fruit.place(new THREE.Group(), material, shapes, plants, new Map(), random, { grow: 1.7, models });

						if(!dressed) {
							for(const [name, { mesh }] of pick(plants).pools) {
								for(let i = 0; i < mesh.count; i++) {
									mesh.getMatrixAt(i, matrix);
									lay(shapes.get(name));
								}
							}
						}

						// Sans les bords de la planche, un pied montre tous les fruits qu\'il porte
						if(hung) {
							grown = pick(plants.map(plant => ({ ...plant, bed: undefined }))).count;
							least = Math.min(...plants.map(plant => pick([plant]).count));
						}

						beds.push({ slug, length, centimetres, hung, filled: lying ? (right - left) / width : null, planted: count * size.d / length, sides, ends, fruits, grown, least });

					}

				}

				return { bearing, grounded, beds };
		', 'ce test pose les fruits de chaque espèce sur la planche de sa série');

		foreach(['courge', 'butternut', 'potimarron', 'courgette', 'patate-douce'] as $slug) {
			$this->assertTrue(in_array($slug, $result['grounded'] ?? [], TRUE), $slug.' compte parmi les espèces à fruits au sol');
		}

		foreach(['tomate', 'aubergine', 'cassis', 'haricot'] as $slug) {
			$this->assertTrue(in_array($slug, array_diff($result['bearing'] ?? [], $result['grounded'] ?? []), TRUE), $slug.' compte parmi les espèces à fruits pendus');
		}

		$outside = [];
		$lost = [];
		$narrow = [];
		$sparse = [];
		$aligned = [];

		foreach($result['beds'] ?? [] as $bed) {

			$name = $bed['slug'].' sur '.$bed['centimetres'].' cm, série de '.$bed['length'].' m';

			if($bed['fruits'] === 0) {
				$outside[] = $name.', aucun fruit posé';
			}

			if($bed['hung'] and ($bed['least'] < self::FEWEST or ($bed['length'] > 1 and $bed['fruits'] < $bed['grown'] * self::KEPT))) {
				$lost[] = $name.' : '.$bed['fruits'].' sur '.$bed['grown'].', '.$bed['least'].' sur le pied qui en garde le moins';
			}

			// Seul un modèle aligné dont les fruits sont au sol rend la part de planche que ses feuilles couvrent
			if($bed['filled'] !== NULL) {
				$aligned[$bed['slug']] = $bed['slug'];
				// Une série d'un mètre ne tient qu'un pied, plus court que sur une planche entière : elle ne dit rien ni de sa largeur ni du pas
				if($bed['length'] > 1 and $bed['filled'] < self::FILLED) {
					$narrow[] = $name.' : '.round($bed['filled'] * 100).' %';
				}
				if($bed['length'] > 1 and $bed['planted'] < self::PLANTED) {
					$sparse[] = $name.' : '.round($bed['planted'] * 100, 1).' %';
				}
			}

			foreach(['sides' => ['fruits hors des bords', $bed['hung'] ? self::ALLEY + self::TOLERANCE : self::TOLERANCE], 'ends' => ['fruits hors des bouts de la série', self::TOLERANCE]] as $key => [$label, $limit]) {
				// Une position qui n'est pas un nombre arrive en NULL
				if($bed[$key] === NULL or $bed[$key] > $limit) {
					$outside[] = $name.', '.$label.' : '.(($bed[$key] === NULL) ? 'aucune position' : round($bed[$key] * 100, 1).' cm');
				}
			}

		}

		$this->assertEquals([], $outside, 'fruits qui sortent de la part de planche de leur série, sur les côtés de plus de '.(self::TOLERANCE * 100).' cm, ou du passe-pied s\'ils pendent (bed dans fruit.place(), size ou fill dans model/species.json) : '.implode(', ', $outside));
		$this->assertEquals([], $lost, 'espèces dont trop de fruits pendus disparaissent au lieu de revenir vers le collet, moins de '.(self::KEPT * 100).' % posés sur une longue série ou moins de '.self::FEWEST.' sur un pied (holdAgain(), fruit.js) : '.implode(', ', $lost));
		$this->assertTrue(isset($aligned['courge']), 'la courge, couchée le long de son rang, compte parmi les modèles alignés');
		$this->assertEquals([], $narrow, 'modèles alignés dont les feuilles couvrent moins de '.(self::FILLED * 100).' % de la largeur de leur planche (fill, model/species.json) : '.implode(', ', $narrow));
		$this->assertEquals([], $sparse, 'modèles alignés dont les pieds couvrent moins de '.(self::PLANTED * 100).' % de la longueur de leur planche (pitch, model/species.json) : '.implode(', ', $sparse));

	}

	public function testFruitsHoldToTheirPlantAsTheyGrow(): void {

		$result = $this->play('
				const HOLD = '.self::HOLD.';
				const edge = new THREE.Vector3(), nearest = new THREE.Vector3();

				// Une géométrie posée par la matrice donnée : ses faces, celles sans surface écartées parce qu\'elles n\'ont pas de normale, et
				// la sphère qui borne chacune
				const solid = (shape, placed) => {
					const { index, attributes: { position: vertices } } = shape;
					return Array.from({ length: (index ? index.count : vertices.count) / 3 }, (_, i) => new THREE.Triangle(...[0, 1, 2].map(corner => {
						const vertex = i * 3 + corner;
						return new THREE.Vector3().fromBufferAttribute(vertices, index ? index.getX(vertex) : vertex).applyMatrix4(placed);
					}))).filter(triangle => triangle.getArea() > 1e-9).map(triangle => {
						const middle = triangle.getMidpoint(new THREE.Vector3());
						return { triangle, middle, normal: triangle.getNormal(new THREE.Vector3()), reach: Math.max(...["a", "b", "c"].map(corner => middle.distanceTo(triangle[corner]))) };
					});
				};

				// Un fruit posé : son coeur et ses deux bouts, d\'où se cherche ce qu\'il touche, puis son point le plus bas
				const berry = (shape, placed) => {
					const faces = solid(shape, placed), center = new THREE.Vector3().setFromMatrixPosition(placed);
					return {
						faces, center,
						probes: [0, .45, -.45].map(y => new THREE.Vector3(0, y, 0).applyMatrix4(placed)),
						reach: Math.max(...faces.map(({ middle, reach }) => middle.distanceTo(center) + reach)),
						foot: Math.min(...faces.flatMap(({ triangle: { a, b, c } }) => [a.y, b.y, c.y]))
					};
				};

				// Un point est dans un fruit s\'il est derrière toutes ses faces. Le calice d\'une aubergine n\'est pas bombé : dehors, le vide
				// se mesure à la face la plus proche
				const holds = (fruit, faces) => faces.some(({ triangle, middle, reach }) => middle.distanceTo(fruit.center) <= fruit.reach + reach + HOLD && fruit.probes.some(probe => {
					triangle.closestPointToPoint(probe, nearest);
					return fruit.faces.every(face => edge.copy(nearest).sub(face.triangle.a).dot(face.normal) <= 0) || fruit.faces.some(face => face.triangle.closestPointToPoint(nearest, edge).distanceTo(nearest) <= HOLD);
				}));

				const bearing = species.list.filter(entry => entry.slug in fruit.registry);
				const models = crop.models(baked, bearing);
				const plants = [];

				for(const { slug } of bearing) {

					const model = models.get(slug);

					// Une espèce qui porte ses fruits dans son module ne reçoit pas ceux du registre
					if(model.dressed) {
						continue;
					}

					// Un fruit couché (lift) peut s\'enfoncer, comme un tubercule encore en terre : seul un fruit qui pend reste au-dessus
					const hung = fruit.registry[slug](random(1)).every(({ lift }) => lift === undefined);

					// D\'un pied à l\'autre la taille varie de 12 % : le plus grand est celui qui s\'écarte le plus de ses fruits
					for(const [width, length, taller] of [[.8, 10, 1], [.8, 10, 1.12], [2, 10, 1], [2, 10, 1.12], [.8, 1, 1.12], [2, 1, 1]]) {

						const { size } = crop.layout(model, { width, length, scale: 2.5, density: 1.25, minPitch: .4, inset: .2 });
						const adult = { d: size.d * taller, h: size.h * taller };

						for(const age of [.25, .75, 1]) {

							// Le fruit se noue aux six dixièmes de la saison du pied, qui finit de grandir avec lui ; un ligneux a sa taille
							const growth = species.woody(model.species) ? 1 : .6 + .4 * age;
							const d = adult.d * (.35 + .65 * growth), h = adult.h * growth;
							const leaves = solid(model.geometry, new THREE.Matrix4().makeScale(d, h, d));
							let count = 0, loose = 0, buried = 0, depth = 0;

							for(let seed = 1; seed <= 10; seed++) {

								// Le plan pose les fruits deux centimètres au-dessus de la terre. Ceux qui pendraient hors de la part de planche de la
								// série reviennent vers le collet, où une autre feuille les tient
								const { pools } = fruit.place(new THREE.Group(), material, shapes, [{ slug, seed: seed * 7919, x: 0, y: .02, z: 0, d, h, adult, rot: 0, fruit: age, bed: { angle: 0, x: [-length / 2, length / 2], z: [-width / 2, width / 2] } }], new Map(), random, { grow: 1.7, models });
								const berries = [...pools].flatMap(([name, { mesh }]) => Array.from({ length: mesh.count }, (_, i) => {
									mesh.getMatrixAt(i, matrix);
									return berry(shapes.get(name), matrix);
								}));

								// La terre ne tient que ce qui s\'y couche : un fruit pendu au ras du sol tient encore à son pied. Une baie tient aussi par sa
								// voisine de grappe, une lanterne par son pédoncule, s\'ils tiennent eux-mêmes
								let held = berries.filter(fruit => (hung === false && fruit.foot <= HOLD) || holds(fruit, leaves));
								let free = berries.filter(fruit => held.includes(fruit) === false);

								while(held.length > 0 && free.length > 0) {
									held = free.filter(fruit => held.some(other => other.center.distanceTo(fruit.center) <= other.reach + fruit.reach + HOLD && holds(fruit, other.faces)));
									free = free.filter(fruit => held.includes(fruit) === false);
								}

								count += berries.length;
								loose += free.length;

								const sunk = hung ? berries.filter(({ foot }) => foot < 0) : [];
								buried += sunk.length;
								depth = Math.max(depth, ...sunk.map(({ foot }) => -foot));

							}

							plants.push({ slug, width, length, taller, age, hung, fruits: count, loose, buried, depth });

						}

					}

				}

				return { plants };
		', 'ce test mesure le vide entre les fruits et leur pied, et ce que la terre en cache');

		$floating = [];
		$buried = [];
		$hung = [];

		foreach($result['plants'] ?? [] as ['slug' => $slug, 'width' => $width, 'length' => $length, 'taller' => $taller, 'age' => $age, 'hung' => $isHung, 'fruits' => $fruits, 'loose' => $loose, 'buried' => $sunk, 'depth' => $depth]) {

			$name = $slug.' à '.($age * 100).' % de sa taille, planche de '.$width.' m, série de '.$length.' m, pied de '.($taller * 100).' %';

			$this->assertTrue($fruits > 0, 'le pied porte des fruits : '.$name);

			if($loose > 0) {
				$floating[] = $name.' ('.$loose.' sur '.$fruits.')';
			}

			if($isHung) {
				$hung[$slug] = $slug;
			}

			if($sunk > 0) {
				$buried[] = $name.' ('.$sunk.' sur '.$fruits.', jusqu\'à '.round($depth * 100).' cm)';
			}

		}

		$this->assertTrue(isset($result['plants']) and $result['plants'] !== [], 'des espèces portent des fruits');
		$this->assertEquals([], $floating, 'des fruits flottent à plus de '.(self::HOLD * 100).' cm de leur pied, le bout qui les tient se relève dans leur entrée du registre (fruit.js) : '.implode(', ', $floating));
		$this->assertTrue(isset($hung['aubergine']), 'l\'aubergine, dont le fruit est long et pend bas, compte parmi les espèces à fruits pendus');
		$this->assertEquals([], $buried, 'des fruits qui pendent entrent en terre, leur attache remonte d\'autant dans fruit.place() (below, fruit.js) : '.implode(', ', $buried));

	}

	public function testHeavyFruitsShowBetweenTheLeaves(): void {

		$result = $this->play('
				const HEAVY = '.json_encode(self::HEAVY).';

				// D\'où le plan s\'ouvre (MapScene.OPENING_EYE, production/map/static/js/scene.js)
				const eye = new THREE.Vector3(1, 1, 1).normalize();
				const ray = new THREE.Raycaster(), leaf = new THREE.MeshBasicMaterial({ side: THREE.DoubleSide });
				const models = crop.models(baked, species.list.filter(({ slug }) => HEAVY.includes(slug)));
				const beds = [];

				for(const [slug, model] of models) {

					for(const width of [.3, .8, 1.2, 2, 2.5]) {

						const { size, rows, count, band } = crop.layout(model, { width, length: 10, scale: 2.5, density: 1.25, minPitch: .4, inset: .2 });

						let fruits = 0, seen = 0, covered = 0, sunk = 0;

						// Le tirage des fruits et la taille d\'un pied changent d\'une planche à l\'autre
						for(let bed = 1; bed <= 12; bed++) {

							const draw = random(bed * 7919);

							const plants = Array.from({ length: count * rows }, (_, i) => {
								const along = .1 + (Math.floor(i / rows) + .5) * 9.8 / count, across = width * ((1 - band) / 2 + band * (i % rows + .5) / rows), taller = .88 + draw() * .24;
								return { slug, seed: bed * 977 + i, x: along, y: .02, z: across, d: size.d * taller, h: size.h * taller, rot: model.aligned ? i % 2 * Math.PI : draw() * 2 * Math.PI, bed: { angle: 0, x: [-along, 10 - along], z: [-across, width - across] } };
							});

							const leaves = plants.map(plant => {
								const mesh = new THREE.Mesh(model.geometry, leaf);
								mesh.matrixWorld.compose(position.set(plant.x, plant.y, plant.z), turn.setFromAxisAngle(up, plant.rot), scale.set(plant.d, plant.h, plant.d));
								return mesh;
							});

							const { pools } = fruit.place(new THREE.Group(), material, shapes, plants, new Map(), random, { grow: 1.7, models });

							for(const [name, { mesh }] of pools) {

								const { index, attributes: { position: vertices } } = shapes.get(name);

								for(let i = 0; i < mesh.count; i++) {

									mesh.getMatrixAt(i, matrix);
									fruits++;

									// Chaque face tournée vers l\'œil compte pour ce qu\'elle y montre, et se voit si rien n\'est entre elle et lui
									for(let k = 0; k < (index ? index.count : vertices.count); k += 3) {
										const face = new THREE.Triangle(...[k, k + 1, k + 2].map(corner => new THREE.Vector3().fromBufferAttribute(vertices, index ? index.getX(corner) : corner).applyMatrix4(matrix)));
										const area = face.getArea() * face.getNormal(point).dot(eye);
										if(area > 0) {
											face.getMidpoint(point);
											seen += area;
											if(point.y < 0) {
												sunk += area;
											} else {
												ray.set(point, eye);
												covered += (ray.intersectObjects(leaves, false).length > 0) ? area : 0;
											}
										}
									}

								}

							}

						}

						beds.push({ slug, width, fruits, covered: covered / seen, sunk: sunk / seen });

					}

				}

				return { beds };
		', 'ce test regarde ce qui se voit d\'un fruit au sol entre les feuilles');

		$covered = [];
		$sunk = [];
		$slugs = [];

		foreach($result['beds'] ?? [] as $bed) {

			$name = $bed['slug'].' sur '.($bed['width'] * 100).' cm';
			$slugs[$bed['slug']] = $bed['slug'];

			$this->assertTrue($bed['fruits'] > 0 and $bed['covered'] !== NULL, 'la planche porte des fruits qui se mesurent : '.$name);

			if($bed['covered'] > self::COVERED) {
				$covered[] = $name.' : '.round($bed['covered'] * 100).' %';
			}

			if($bed['sunk'] > self::SUNK) {
				$sunk[] = $name.' : '.round($bed['sunk'] * 100).' %';
			}

		}

		$this->assertEquals([], array_values(array_diff(self::HEAVY, $slugs)), 'espèces de HEAVY qui ne sont plus au catalogue ou ne portent plus de fruits');
		$this->assertEquals([], $covered, 'fruits au sol que les feuilles cachent à plus de '.(self::COVERED * 100).' %, à écarter du collet dans leur entrée du registre (at(), fruit.js) : '.implode(', ', $covered));
		$this->assertEquals([], $sunk, 'fruits au sol que la terre cache à plus de '.(self::SUNK * 100).' %, à remonter d\'une demi-épaisseur dans leur entrée du registre (lift, fruit.js) : '.implode(', ', $sunk));

	}

	public function testAGrowingFruitKeepsItsPlace(): void {

		$species = $this->play('
				const models = crop.models(baked, species.list);
				const rows = [];

				for(const [slug, model] of models) {

					if(slug in fruit.registry === false) {
						continue;
					}

					const woody = species.woody(model.species);
					const row = { slug, followed: 0, gone: 0, jumped: 0 };

					for(const [length, width] of [1, 1.5].flatMap(length => [.5, .8, 1.2, 2].map(width => [length, width]))) {

						const { size } = crop.layout(model, { width, length, scale: 2.5, density: 1.25, minPitch: .4, inset: .2 });
						const plants = Array.from({ length: 8 }, (_, i) => ({ slug, seed: (i + 1) * 7919, x: 0, y: 0, z: 0, adult: size, rot: i * 1.1, bed: { angle: 0, x: [-length / 2, length / 2], z: [-width / 2, width / 2] } }));
						let before = null;

						for(let grown = .2; grown < 1.05; grown += .1) {

							const growth = woody ? 1 : .6 + .4 * grown;
							const { pools } = fruit.place(new THREE.Group(), material, shapes, plants.map(plant => ({ ...plant, d: size.d * (.35 + .65 * growth), h: size.h * growth, fruit: grown })), new Map(), random, { grow: 1.7, models });
							const at = [...pools].map(([, { mesh }]) => Array.from({ length: mesh.count }, (_, i) => [mesh.instanceMatrix.array[i * 16 + 12], mesh.instanceMatrix.array[i * 16 + 14]]));

							if(before !== null) {
								before.forEach((places, pool) => {
									row.followed += places.length;
									row.gone += Math.abs(places.length - (at[pool]?.length ?? 0));
									row.jumped += (places.length === at[pool]?.length) ? places.filter(([x, z], i) => Math.hypot(at[pool][i][0] - x, at[pool][i][1] - z) > '.self::JUMP.').length : 0;
								});
							}

							before = at;

						}

					}

					rows.push(row);

				}

				return rows;
		', 'ce test fait grossir des fruits sur une série courte');

		$this->assertTrue(count($species) > 20 and array_sum(array_column($species, 'followed')) > 50000, 'des fruits grossissent sur des séries de 1 et 1,5 m, pour '.count($species).' espèces');
		$this->assertEquals([], array_column(array_filter($species, fn(array $row) => $row['gone'] > 0), 'gone', 'slug'), 'espèces dont un fruit disparait ou revient en grossissant');
		$this->assertEquals([], array_column(array_filter($species, fn(array $row) => $row['jumped'] > 0), 'jumped', 'slug'), 'espèces dont un fruit saute de plus de '.(self::JUMP * 100).' cm en grossissant d\'un dixième');

	}

	public function testTheFruitOfARunningPlantFollowsIt(): void {

		$rows = $this->play('
				const models = crop.models(baked, species.list);
				const rows = [];

				for(const [slug, model] of models) {

					if(model.aligned !== true || slug in fruit.registry === false || fruit.registry[slug](random(1)).some(({ lift, relative }) => lift === undefined || relative)) {
						continue;
					}

					const part = (length, width) => {
						const { size } = crop.layout(model, { width, length, scale: 2.5, density: 1.25, minPitch: .4, inset: .2 });
						const plants = Array.from({ length: 12 }, (_, i) => ({ slug, seed: (i + 1) * 7919, x: 0, y: 0, z: 0, d: size.d, h: size.h, rot: i * 1.1, bed: { angle: 0, x: [-length / 2, length / 2], z: [-width / 2, width / 2] } }));
						const { pools } = fruit.place(new THREE.Group(), material, shapes, plants, new Map(), random, { grow: 1.7, models });
						const wide = Math.max(...[...pools.values()].flatMap(({ mesh }) => Array.from({ length: mesh.count }, (_, i) => {
							mesh.getMatrixAt(i, matrix);
							matrix.decompose(position, turn, scale);
							return Math.min(scale.x, scale.z);
						})));
						return { plant: size.d, wide, share: wide / size.d };
					};

					const long = part(10, .8);

					for(const width of [.8, 1, 1.2, 2]) {
						const short = part(1, width);
						rows.push({ bed: slug + " sur " + width * 100 + " cm", shrunk: short.plant / long.plant, more: short.share / long.share, whole: part(3, width).wide / part(10, width).wide });
					}

				}

				return rows;
		', 'ce test pose des courges sur une série courte');

		$this->assertTrue(count($rows) >= 12, 'les courges qui courent sont posées : '.count($rows).' planches');
		$this->assertTrue(max([1, ...array_column($rows, 'shrunk')]) <= 1 and min([1, ...array_column($rows, 'shrunk')]) < .8, 'une série d\'un mètre rapetisse leur pied');
		$this->assertEquals([], array_column(array_filter($rows, fn(array $row) => $row['more'] > self::FOLLOWS), 'more', 'bed'), 'fruits plus gros, face à leur pied, que sur une série de 10 m (laidGrow(), fruit.js)');
		$this->assertEquals([], array_column(array_filter($rows, fn(array $row) => $row['whole'] < self::WHOLE), 'whole', 'bed'), 'fruits rapetissés sur une série de 3 m (laidGrow(), fruit.js)');

	}

	/**
	 * Joue `$script` sous node et rend ce qu'il retourne. Il reçoit le catalogue (`species`), les modèles cuits (`baked`) et le socle du
	 * produit (`crop`, `fruit`), les formes des fruits et leur matériau, et de quoi lire une pose (`matrix`, `point`, `outside()`).
	 */
	private function play(string $script, string $purpose): array {

		return NodeTest::run($this, '
			const directory = "file://" + '.json_encode(LIME_DIRECTORY.'/base/scene').';

			// Les crochets de la cuisson font lire en modules ES les .js du package, qu\'aucun package.json ne déclare tels
			require("node:module").register(directory + "/bake/resolve.mjs");

			(async () => {
				const { readFileSync } = await import("node:fs");
				const load = name => import(directory + "/static/js/" + name + ".js");
				const json = file => JSON.parse(readFileSync(new URL(directory + "/" + file), "utf8"));
				const THREE = await import(directory + "/static/lib/three-0.170.0.module.min.js");
				const addons = await import(directory + "/static/lib/three-0.170.0.BufferGeometryUtils.js");
				const { sceneBuildModel } = await load("model");
				const { sceneCreateGeometry } = await load("geometry");
				const { sceneCreateSpecies } = await load("species");
				const { sceneCreateCrop } = await load("crop");
				const { sceneCreateFruit } = await load("fruit");

				const bin = readFileSync(new URL(directory + "/static/model/models.bin"));
				const baked = { index: json("static/model/models.json"), buffer: bin.buffer.slice(bin.byteOffset, bin.byteOffset + bin.byteLength) };
				const species = sceneCreateSpecies({ species: json("model/species.json"), alias: json("model/alias.json") });
				const geometry = sceneCreateGeometry(THREE, addons);
				const crop = sceneCreateCrop(THREE, addons, geometry, sceneBuildModel, species.woody);
				const fruit = sceneCreateFruit(THREE, geometry, species.woody);

				const random = seed => () => (seed = (seed * 16807) % 2147483647) / 2147483647;
				const shapes = fruit.shapes();
				const material = fruit.material({ gradientMap: null });
				const matrix = new THREE.Matrix4(), position = new THREE.Vector3(), turn = new THREE.Quaternion(), scale = new THREE.Vector3(), up = new THREE.Vector3(0, 1, 0), point = new THREE.Vector3();

				// Ce qui dépasse, le long d\'un axe, de la planche qui y va de 0 à size, d\'une géométrie posée par la matrice courante
				const outside = (shape, axis, size) => {
					let out = 0;
					for(let i = 0; i < shape.attributes.position.count; i++) {
						point.fromBufferAttribute(shape.attributes.position, i).applyMatrix4(matrix);
						out = Math.max(out, -point[axis], point[axis] - size);
					}
					return out;
				};

'.$script.'
			})().then(result => process.stdout.write(JSON.stringify(result)));
		', $purpose);

	}

}
?>
