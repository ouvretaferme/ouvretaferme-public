<?php
namespace scene;

/**
 * Les fruits que le socle pose à la récolte (`static/js/fruit.js`) se peignent d'une seule face, comme les modèles cuits que lit
 * `ModelSentinel` : une face retournée ou un bord laissé ouvert troue le fruit, et l'écran montre la terre au travers. Un fruit se couche,
 * se penche ou pend, et la caméra en fait le tour : chaque forme se regarde de partout, pleine et légère, pédoncule compris.
 *
 * Aucun trou n'est admis, là où `FacingTest::SHARE` en laisse un à un modèle cuit : une forme de fruit est fermée, sans lame qui se
 * voie des deux côtés, et une face d'un pédoncule ne fait parfois qu'un millième de ce que son fruit couvre.
 *
 * Aucune écriture, aucune base ouverte.
 *
 * Lancement : dev/test package=scene file=FruitFacing
 */
class FruitFacingTest extends \Test {

	/**
	 * Les hauteurs de caméra d'où se regarde un fruit, en radians au-dessus de l'horizon : celles d'un modèle, et les mêmes par-dessous.
	 */
	const array AROUND = [-1.3, -.6, -.27, .27, .6, 1.3];

	/**
	 * Celles d'une forme posée à plat, dont la terre cache le dessous : la plus basse est la caméra du bourg au point qu'elle vise (.175),
	 * moins ce dont le fruit penche (.15, `tilt`). Cette caméra est en perspective : un fruit posé bien plus loin que ce point se voit plus
	 * à plat encore, et celui qui penche y montre un peu de son dessous, que ce test ne mesure pas.
	 */
	const array ABOVE = [.025, .27, .6, 1.3];

	/**
	 * Les formes ouvertes par-dessous, avec leur raison.
	 */
	const array OPEN = [
		'courge.leger' => "à plat sur la terre, qui cache le dessous que cette forme allégée n'a pas",
	];

	public function testNoFruitShowsItsBack(): void {

		$shapes = $this->look();

		$this->assertEquals([], array_values(array_diff(['courge', 'butternut', 'potimarron', 'oblongue', 'ovale', 'tache', 'aubergine', 'fraise', 'courge.leger', 'butternut.leger', 'potimarron.leger', 'oblongue.leger', 'ovale.leger', 'tache.leger'], array_keys($shapes))), 'les fruits qui portent leur pédoncule ou leur calice se mesurent, pleins et légers');

		$pierced = array_filter(array_map(fn($shape) => $shape['back'], $shapes));
		$blind = array_filter($shapes, fn($shape) => $shape['turned'] <= $shape['back']);
		$closed = array_diff_key(self::OPEN, array_filter($shapes, fn($shape) => $shape['around'] > 0));

		$this->assertEquals([], array_keys($blind), 'formes dont la première face, retournée exprès, ne se voit pas de dos : la mesure ne prouve rien d\'elles');
		$this->assertEquals([], $pierced, 'formes de fruits que la scène troue, avec les pixels où leur face la plus proche tourne le dos (SHAPES et LIGHT, fruit.js : fermer le bord ouvert, ou retourner la face, qui se peint du côté d\'où ses sommets tournent dans le sens inverse des aiguilles d\'une montre) : '.implode(', ', array_map(fn($name) => $name.' ('.$pierced[$name].')', array_keys($pierced))));
		$this->assertEquals([], array_keys($closed), 'formes de OPEN qui se sont fermées par-dessous ou n\'existent plus, à retirer de la liste : '.implode(', ', array_keys($closed)));

	}

	/**
	 * Les pixels où chaque forme montre une face de dos : de partout (`around`), puis d'où elle se juge (`back`), au-dessus seulement pour
	 * une forme de `OPEN`, et de là encore quand sa première face est retournée (`turned`). Une forme légère porte le nom de sa pleine,
	 * suivi de `.leger`.
	 */
	private function look(): array {

		return NodeTest::run($this, FacingTest::LOOK.'
			const directory = "file://" + '.json_encode(LIME_DIRECTORY.'/base/scene').', { AROUND, ABOVE, OPEN } = '.json_encode(['AROUND' => self::AROUND, 'ABOVE' => self::ABOVE, 'OPEN' => self::OPEN]).';

			// Les crochets de la cuisson font lire en modules ES les .js du package, qu\'aucun package.json ne déclare tels
			require("node:module").register(directory + "/bake/resolve.mjs");

			(async () => {
				const load = name => import(directory + "/static/" + name + ".js");
				const THREE = await load("lib/three-0.170.0.module.min"), addons = await load("lib/three-0.170.0.BufferGeometryUtils");
				const { sceneCreateGeometry } = await load("js/geometry");
				const { sceneCreateFruit } = await load("js/fruit");
				const fruit = sceneCreateFruit(THREE, sceneCreateGeometry(THREE, addons), () => false);

				const measure = (name, shape) => {
					shape.computeBoundingBox();
					const box = [shape.boundingBox.min.toArray(), shape.boundingBox.max.toArray()], elevations = (name in OPEN) ? ABOVE : AROUND;
					const [a, b, c, ...others] = Array.from({ length: shape.attributes.position.count }, (_, i) => shape.attributes.position.array.slice(i * 3, i * 3 + 3));
					const back = (vertices, elevations) => elevations.reduce((sum, elevation) => sum + look(vertices.flatMap(vertex => [...vertex]), box, elevation).back, 0);
					return { around: back([a, b, c, ...others], AROUND), back: back([a, b, c, ...others], elevations), turned: back([a, c, b, ...others], elevations) };
				};

				return Object.fromEntries([false, true].flatMap(light => [...fruit.shapes({ light })].map(([shape, geometry]) => {
					const name = light ? shape + ".leger" : shape;
					return [name, measure(name, geometry)];
				})));
			})().then(result => process.stdout.write(JSON.stringify(result)));
		', 'ce test mesure ce qu\'une forme de fruit laisse percer');

	}

}
?>
