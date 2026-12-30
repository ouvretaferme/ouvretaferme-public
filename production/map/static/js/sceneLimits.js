/**
 * Le calque « Parcelles et jardins » de la scène : le contour de chaque parcelle en trait continu, celui de chaque jardin tracé en
 * tirets plus fins, posés sur le sol et drapés sur le relief (`MapSceneStroke`). Un jardin sans tracé occupe sa parcelle et n'a pas de
 * trait à lui, et un jardin tracé au bord de sa parcelle lui laisse ce bord.
 *
 * Le calque est éteint tant que l'utilisateur ne l'a pas allumé sur cette structure. Le montrer ou le masquer ne remonte pas la
 * scène, à la différence du relief : la semaine montrée reste.
 */
class MapSceneLimits {

	static STORAGE = 'map-scene-limits-shown-';

	/**
	 * `ground(positions, a, b, lift)` pose une droite du plan sur le sol, coupée aux triangles du relief (`MapSceneDecor.groundLine()`).
	 */
	constructor({ THREE, geometry, ground, parent }) {

		this.THREE = THREE;
		this.ground = ground;
		this.toggle = null;
		this.stale = true;

		this.rings = [
			...[...geometry.zones.values()].map(points => ({ look: MapSceneStroke.ZONE, points })),
			...[...geometry.plots.values()].filter(({ drawn }) => drawn).map(({ points }) => ({ look: MapSceneStroke.PLOT, points }))
		];

		this.material = MapSceneStroke.material(THREE, MapSceneStroke.LIGHT, MapSceneStroke.DARK);
		this.mesh = MapSceneStroke.mesh(THREE, this.material, 4);
		this.mesh.visible = false;

		parent.add(this.mesh);

	}

	/**
	 * Le calque est éteint sauf si l'utilisateur l'a allumé sur cette structure. Une navigation privée ou des données de site bloquées
	 * font lever l'accès au stockage : il reste alors éteint, ce qui est l'état par défaut.
	 */
	static shown(container) {

		try {
			return (localStorage.getItem(MapSceneLimits.key(container)) === '1');
		} catch(e) {
			return false;
		}

	}

	static remember(container, shown) {

		try {
			if(shown) {
				localStorage.setItem(MapSceneLimits.key(container), '1');
			} else {
				localStorage.removeItem(MapSceneLimits.key(container));
			}
		} catch(e) {
		}

	}

	// Par structure et par utilisateur, comme les calques du décor (`MapSceneLayer`) et le relief (`MapSceneRelief`)
	static key(container) {
		const card = container.qs('[data-scene-layers-card]');
		return MapSceneLimits.STORAGE + card.dataset.structure +'-'+ card.dataset.user;
	}

	/**
	 * La ligne de la carte des calques, toute la ligne valant interrupteur, comme celle du relief.
	 */
	attach(container) {

		const row = container.qs('[data-scene-limits]');

		this.toggle = row.qs('.field-switch');
		this.show(MapSceneLimits.shown(container));

		row.addEventListener('click', () => {
			const shown = (this.mesh.visible === false);
			MapSceneLimits.remember(container, shown);
			this.show(shown);
		});

	}

	show(shown) {

		this.mesh.visible = shown;

		if(shown && this.stale) {
			this.draw();
		}

		this.toggle.classList.toggle('field-switch-on', shown);
		this.toggle.classList.toggle('field-switch-off', shown === false);

	}

	/**
	 * Le tracé, refait en entier quand un creux de mare change le sol (`MapSceneRelief.carve()`). Éteint, il attend d'être allumé : un
	 * calque qu'on ne regarde pas ne coute rien.
	 */
	draw() {

		this.stale = (this.mesh.visible === false);

		if(this.stale === false) {
			MapSceneStroke.draw(this.THREE, this.mesh, this.rings, this.ground);
		}

	}

	dispose() {

		this.mesh.geometry.dispose();
		this.material.dispose();

	}

}
