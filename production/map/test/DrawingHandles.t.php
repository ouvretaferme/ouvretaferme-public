<?php
namespace map;

/**
 * Les poignées d'un contour qu'on modifie (`static/js/drawing.js`) : un clic sur un sommet le choisit et n'en ajoute jamais un
 * autre, même quand le contour a un côté très court à l'écran. Le milieu d'un côté long s'y clique toujours pour ajouter un
 * sommet, celui d'un côté court revient avec le zoom, et de deux sommets dont les cibles se couvrent, le plus proche du
 * pointeur est choisi.
 *
 * Lancement : dev/test package=map file=DrawingHandles
 */
class DrawingHandlesTest extends DrawingBenchTest {

	/*
	 * Un contour de quatre sommets, dont le côté de gauche, du dernier au premier, a la hauteur donnée. Chaque marqueur tient
	 * ses classes et ses attributs, et l'appui prend, comme le navigateur, le dernier marqueur posé dont la cible de 44 px
	 * couvre le pointeur et qui n'est pas caché.
	 */
	const string OPEN = '
		const getNode = () => {
			const classes = new Set();
			const attributes = {};
			return new Proxy({
				attributes,
				classList: { add: name => classes.add(name), remove: name => classes.delete(name), contains: name => classes.has(name), toggle: (name, on) => on ? classes.add(name) : classes.delete(name) },
				setAttribute: (name, value) => attributes[name] = String(value),
				getAttribute: name => attributes[name]
			}, { get: (target, key) => (key in target) ? target[key] : any[key], set: () => true });
		};

		context.document.createElement = getNode;
		context.mapboxgl.Marker = function({ element }) {
			let at = null;
			const marker = {
				getElement: () => element,
				setLngLat: (value) => { at = value; return marker; },
				getLngLat: () => at,
				addTo: () => marker,
				setOffset: () => marker,
				remove: () => marker
			};
			return marker;
		};

		const open = (height) => {
			const ring = [[300, 200], [500, 200], [500, 400], [300, 200 + height], [300, 200]].map(point => map.unproject(point).toArray());
			MapDrawing.start({ dataset: { drawing: "polygon", drawingMap: "map", drawingSheet: "zone", drawingCoordinates: JSON.stringify(ring), drawingAnchor: JSON.stringify(ring) } });
			return MapDrawing.current;
		};

		const getHeld = (drawing, x, y) => drawing.handles.filter(handle => {
			const place = map.project(handle.marker.getLngLat());
			return (handle.marker.getElement().classList.contains("hide") === false && Math.abs(place.x - x) <= 22 && Math.abs(place.y - y) <= 22);
		}).at(-1) ?? null;

		const click = (drawing, x, y) => {
			const held = getHeld(drawing, x, y);
			if(held !== null) {
				drawing.startHandle({ button: 0, clientX: x, clientY: y, preventDefault: () => {} }, { dataset: { drag: held.type, index: String(held.index) } });
				drawing.endDrag();
			}
			return { held: held?.type ?? null, selected: drawing.selected, points: drawing.shape.points.length };
		};
	';

	public function testAPointOfAShortSideIsSelected(): void {

		$result = $this->run(1512, self::OPEN.'
			for(const height of [20, 40, 80]) {
				const drawing = open(height);
				result[height] = [click(drawing, 300, 200)];
				drawing.selected = null;
				result[height].push(click(drawing, 300, 200 + height));
				drawing.cancel();
			}
		');

		foreach([20, 40, 80] as $height) {
			$this->assertEquals([
				['held' => 'point', 'selected' => 0, 'points' => 4],
				['held' => 'point', 'selected' => 3, 'points' => 4]
			], $result[$height] ?? NULL, 'un côté de '.$height.' px : chaque bout se choisit, sans sommet de plus');
		}

	}

	public function testTheNearestOfTwoPointsIsSelected(): void {

		$result = $this->run(1512, self::OPEN.'
			const drawing = open(10);

			// Les deux sommets sont à 200 et 210 px : la cible du second couvre le premier
			result.covered = getHeld(drawing, 300, 203).index;
			result.near = [click(drawing, 300, 203).selected];
			drawing.selected = null;
			result.near.push(click(drawing, 300, 207).selected);

			drawing.cancel();
		');

		$this->assertEquals(3, $result['covered'] ?? NULL, 'le dernier sommet posé reçoit l\'appui');
		$this->assertEquals([0, 3], $result['near'] ?? NULL, 'et c\'est le plus proche du pointeur qui est choisi');

	}

	public function testTheMiddleOfALongSideStillAddsAPoint(): void {

		$result = $this->run(1512, self::OPEN.'
			const drawing = open(100);

			result.middle = click(drawing, 400, 200);
			result.added = map.project(drawing.shape.points[1]);

			drawing.cancel();
		');

		$this->assertEquals(['held' => 'middle', 'selected' => 1, 'points' => 5], $result['middle'] ?? NULL, 'le milieu d\'un côté de 200 px ajoute un sommet, déjà choisi');
		$this->assertEquals([400.0, 200.0], [round($result['added']['x'] ?? 0, 3), round($result['added']['y'] ?? 0, 3)], 'là où il est');

	}

	public function testTheMiddleOfAShortSideComesBackWithTheZoom(): void {

		$result = $this->run(1512, self::OPEN.'
			const drawing = open(60);

			const isShown = () => drawing.handles.find(handle => handle.type === "middle" && handle.index === 4).marker.getElement().classList.contains("hide") === false;

			result.before = isShown();

			// La carte grossit deux fois, puis prévient la séance comme elle le fait à chaque mouvement
			const project = map.project;
			map.project = point => { const { x, y } = project(point); return { x: x * 2, y: y * 2 }; };
			drawing.refreshAround();

			result.after = isShown();

			map.project = project;
			drawing.cancel();
		');

		$this->assertFalse($result['before'] ?? NULL, 'à 30 px de ses deux sommets, le milieu est caché');
		$this->assertTrue($result['after'] ?? NULL, 'à 60 px, il est montré');

	}

}
?>
