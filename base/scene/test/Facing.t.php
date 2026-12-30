<?php
namespace scene;

/**
 * Ce qu'une scène perce dans un objet qu'elle peint d'une seule face : le matériau écarte les faces
 * qui tournent le dos à la caméra, et là où la plus proche en est une, l'écran montre ce qui est
 * derrière l'objet. La mesure se fait sans navigateur : sur la cuisson pour les sentinelles des modèles
 * de ce package et du bourg (`getShares()`), sur les formes de `fruit.js` pour `FruitFacingTest` (`LOOK`).
 *
 * La classe est abstraite pour que l'exécuteur la saute, comme `NodeTest`.
 */
abstract class FacingTest extends \Test {

	/**
	 * La part vue de dos au-dessus de laquelle un modèle est troué, en pourcentage de ce qu'il couvre à
	 * l'écran. Elle n'est pas nulle : là où le dessus et le dessous d'une plume ou d'un vêtement partagent
	 * leur bord, le bord se voit de dos sur moins d'un pixel, et la face d'après est juste derrière, ce qui
	 * fait jusqu'à 1,4 % d'un modèle sain. Le seuil rattrape donc un modèle percé sur une grande part de ce
	 * qu'il couvre, et laisse passer un trou fin ou une petite pièce retournée : une caisse et un cageot
	 * troués n'étaient qu'à 0,9 et 0,8 % (mesuré le 2026-12-22).
	 */
	const float SHARE = 1.5;

	/**
	 * Les hauteurs de caméra, en radians au-dessus de l'horizon : la plus basse que le plan laisse prendre à
	 * la souris, la vue courante, et une vue presque de dessus. Une scène qui laisse descendre plus bas donne
	 * les siennes à `getShares()`.
	 */
	const array ELEVATIONS = [.27, .6, 1.3];

	/**
	 * La mesure, en JS : `look(points, [min, max], elevation)` rend les pixels que l'objet couvre à l'écran (`covered`) et ceux où sa face
	 * la plus proche tourne le dos (`back`), sur huit directions à la hauteur de caméra donnée. `points` porte neuf nombres par triangle,
	 * `min` et `max` sont les deux coins de la boite de l'objet.
	 */
	const string LOOK = <<<'JS'
const look = (points, [min, max], elevation) => {

	const SIDE = 80, middle = min.map((from, axis) => (from + max[axis]) / 2), radius = Math.hypot(...min.map((from, axis) => max[axis] - from)) / 2;
	let back = 0, covered = 0;

	for(let turn = 0; turn < 8; turn++) {

		// Le décalage évite de regarder un objet carré pile dans l'axe de ses faces
		const azimuth = turn * Math.PI / 4 + .2;
		const eye = [Math.cos(elevation) * Math.sin(azimuth), Math.sin(elevation), Math.cos(elevation) * Math.cos(azimuth)];
		const right = [Math.cos(azimuth), 0, -Math.sin(azimuth)];
		const up = [eye[1] * right[2] - eye[2] * right[1], eye[2] * right[0] - eye[0] * right[2], eye[0] * right[1] - eye[1] * right[0]];

		const depths = new Float64Array(SIDE * SIDE).fill(-Infinity), fronts = new Int8Array(SIDE * SIDE);
		const project = (at, axis) => (points[at] - middle[0]) * axis[0] + (points[at + 1] - middle[1]) * axis[1] + (points[at + 2] - middle[2]) * axis[2];

		for(let i = 0; i < points.length; i += 9) {

			const [a, b, c] = [i, i + 3, i + 6].map(at => [(project(at, right) / radius + 1) * SIDE / 2, (project(at, up) / radius + 1) * SIDE / 2, project(at, eye)]);
			const area = (b[0] - a[0]) * (c[1] - a[1]) - (b[1] - a[1]) * (c[0] - a[0]);

			if(Math.abs(area) < 1e-9) {
				continue;
			}

			const [left, bottom] = [0, 1].map(axis => Math.max(0, Math.floor(Math.min(a[axis], b[axis], c[axis]))));
			const [last, top] = [0, 1].map(axis => Math.min(SIDE - 1, Math.ceil(Math.max(a[axis], b[axis], c[axis]))));

			for(let y = bottom; y <= top; y++) {
				for(let x = left; x <= last; x++) {

					const u = ((b[0] - x - .5) * (c[1] - y - .5) - (b[1] - y - .5) * (c[0] - x - .5)) / area;
					const v = ((c[0] - x - .5) * (a[1] - y - .5) - (c[1] - y - .5) * (a[0] - x - .5)) / area;

					if(u < 0 || v < 0 || u + v > 1) {
						continue;
					}

					const depth = u * a[2] + v * b[2] + (1 - u - v) * c[2], at = y * SIDE + x;

					// Une lame à deux faces en pose deux à la même profondeur : l'écran garde celle qui fait face à la caméra
					if(depth > depths[at] + 1e-4 * radius || (depth > depths[at] - 1e-4 * radius && area > 0)) {
						depths[at] = Math.max(depth, depths[at]);
						fronts[at] = area > 0 ? 1 : -1;
					}

				}
			}

		}

		for(const front of fronts) {
			covered += front !== 0;
			back += front === -1;
		}

	}

	return { back, covered };

};

JS;

	/**
	 * La part vue de dos de chaque modèle, la moyenne de huit directions à la hauteur de caméra où elle
	 * est la plus forte.
	 *
	 * @param string $directory Le dossier qui porte models.json et models.bin
	 * @param float[] $elevations Les hauteurs de caméra de la scène qui monte ces modèles
	 * @return array<string, float> En pourcentage, par slug
	 */
	public static function getShares(\Test $test, string $directory, array $slugs, array $elevations = self::ELEVATIONS): array {

		$script = <<<'JS'
const { readFileSync } = require('node:fs');
const { directory, slugs, elevations } = INPUT;
const index = JSON.parse(readFileSync(directory + '/models.json')), binary = readFileSync(directory + '/models.bin');
const quantized = new Int16Array(binary.buffer.slice(binary.byteOffset, binary.byteOffset + index.vertices * 6));
const shares = {};

for(const slug of slugs) {

	const model = index.models[slug], [min, max] = model.box, points = [];

	for(const part of model.parts) {
		const start = (model.offset + part.offset) * 3;
		for(let i = 0; i < part.count * 3; i++) {
			points.push(min[i % 3] + (quantized[start + i] + 32767) / 65534 * (max[i % 3] - min[i % 3]));
		}
	}

	shares[slug] = Math.max(...elevations.map(elevation => {
		const { back, covered } = look(points, model.box, elevation);
		return Math.round(1000 * back / Math.max(1, covered)) / 10;
	}));

}

process.stdout.write(JSON.stringify(shares));
JS;

		return NodeTest::run($test, 'const INPUT = '.json_encode(['directory' => $directory, 'slugs' => $slugs, 'elevations' => $elevations]).";\n".self::LOOK.$script, 'ce test mesure ce qu\'un modèle peint d\'une seule face laisse percer');

	}

}
?>
