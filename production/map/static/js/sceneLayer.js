/**
 * La carte des calques du décor, posée sur la scène sous le bouton « Calques », en lecture comme en pose. Une ligne par calque :
 * son interrupteur le montre ou le masque, et la toucher en fait le calque actif, celui où l'on pose et sélectionne ; rendre actif
 * un calque masqué l'affiche. Le calque de base, le décor posé sans calque (`layer` nul), n'a pas de ligne et ne se masque pas : la pose
 * y revient quand on touche le calque actif ou un élément du décor, et quand elle se ferme. « Paysage », « Parcelles et jardins » et
 * « Relief » ne sont jamais le calque actif.
 *
 * Ce qu'on masque est propre à chacun : il se garde dans le navigateur, sous une clé qui porte la structure et l'utilisateur, et
 * un calque neuf est affiché. Créer, renommer et supprimer partent aussitôt, hors de « Annuler » de la pose.
 *
 * Un nom de calque est saisi par l'utilisateur : il n'entre dans la page que par `textContent`.
 */
class MapSceneLayer {

	// Le calque de base, comme calque actif et comme calque d'un élément
	static BASE = 0;

	/**
	 * Les calques du plan, tous affichés : c'est ce que voit une scène qui dessine le décor sans sa carte. `attach()` y ajoute la
	 * carte et ce que l'utilisateur a masqué.
	 */
	constructor({ plan }) {

		this.layers = plan.layers.map(({ id, name, type }) => ({ id, name, type }));
		this.active = MapSceneLayer.BASE;
		this.hidden = new Set();
		this.watch = null;
		this.resize = null;

	}

	/**
	 * La carte, dans le conteneur de la scène. `changed()` dit que le calque actif ou un affichage a changé, `removed(id)` retire de
	 * la scène les éléments d'un calque supprimé.
	 */
	attach({ container, changed, removed }) {

		this.card = container.qs('[data-scene-layers-card]');
		this.button = container.qs('[data-scene-layers]');
		this.changed = changed;
		this.removed = removed;

		// Les lignes du paysage, des limites et du relief viennent de la page, et `MapScene` en tient les interrupteurs ; celles du
		// paysage et du relief ne sont là que si la scène en reçoit un
		this.template = this.card.qs('[data-scene-layers-row]');
		this.limits = this.card.qs('[data-scene-limits]');
		this.relief = this.card.qsa('[data-scene-relief]');
		this.landscape = this.card.qsa('[data-scene-landscape]');

		this.key = 'map-scene-layers-hidden-'+ this.card.dataset.structure +'-'+ this.card.dataset.user;
		// Le calque de base a pu se masquer jusqu'au 2026-12-27 : un navigateur qui le garde encore ne masque plus rien
		this.readHidden().filter(id => this.layers.some(layer => layer.id === id)).forEach(id => this.hidden.add(id));

		this.bind();
		this.render();

		// Les deux cartes et la fiche d'une planche se posent au même endroit : celle qui s'ouvre ferme les autres
		this.sheet = container.qs('[data-scene-sheet]');
		this.watch = new MutationObserver(() => {
			if(this.sheet.classList.contains('hide') === false) {

				this.close();

				// Sans le droit de gérer la structure, la scène n'a ni la carte de la page publique, ni son script
				if(container.qs('[data-scene-share-card]') !== null) {
					MapScenePublic.close(container);
				}

			}
		});
		this.watch.observe(this.sheet, { attributes: true, attributeFilter: ['class'] });

		// Sous 768 px, la carte prend la place de la frise sous la scène, et la feuille de la pose se pose au-dessus d'elle
		this.resize = new ResizeObserver(([entry]) => container.style.setProperty('--map-scene-layers-height', entry.borderBoxSize[0].blockSize +'px'));
		this.resize.observe(this.card);

	}

	dispose() {
		this.watch?.disconnect();
		this.resize?.disconnect();
	}

	readHidden() {

		try {
			const stored = JSON.parse(localStorage.getItem(this.key) ?? '[]');
			return Array.isArray(stored) ? stored.filter(Number.isInteger) : [];
		} catch {
			return [];
		}

	}

	writeHidden() {

		try {
			localStorage.setItem(this.key, JSON.stringify([...this.hidden]));
		} catch {
			// Sans stockage (navigation privée, données bloquées), le masquage vaut pour la séance
		}

	}

	/**
	 * Le calque d'un élément du décor. Un élément dont le calque a disparu, posé pendant que son calque était supprimé ailleurs,
	 * revient au calque de base plutôt que de disparaitre.
	 */
	of(layer) {
		return (layer !== null && this.layers.some(item => item.id === layer)) ? layer : MapSceneLayer.BASE;
	}

	isShown(id) {
		return this.hidden.has(id) === false;
	}

	typeOf(id) {
		return this.layers.find(layer => layer.id === id)?.type ?? null;
	}

	nameOf(id) {
		return this.layers.find(layer => layer.id === id)?.name ?? '';
	}

	// Ce qu'on poste d'un élément posé : le calque de base est l'absence de calque
	value(id) {
		return (id === MapSceneLayer.BASE) ? '' : id;
	}

	bind() {

		this.button.addEventListener('click', () => {

			this.toggle();

			if(this.card.classList.contains('hide') === false) {
				MapSceneLayer.reveal(this.card);
			}

		});

		// Sans le droit de gérer la structure, la carte n'a ni ajout, ni menu, ni formulaire
		this.card.qs('[data-scene-layers-new]')?.addEventListener('click', () => this.showForm('create'));

		this.card.qs('[data-scene-layers-rows]').addEventListener('click', event => {

			// La roue ouvre son menu sans rendre la ligne active
			if(event.target.closest('[data-dropdown]') !== null) {
				return;
			}

			const action = event.target.closest('[data-do]');

			if(action === null) {
				return;
			}

			const id = Number(action.closest('[data-layer]').dataset.layer);

			switch(action.dataset.do) {

				case 'pick' :
					this.pick(id);
					break;

				case 'switch' :
					this.switch(id);
					break;

			}

		});

		this.card.qsa('[data-scene-layers-form]', form => {

			form.qs('[data-do="cancel"]').addEventListener('click', () => this.showList());
			form.addEventListener('submit', event => {
				event.preventDefault();
				this.submit(form);
			});

		});

	}

	toggle() {

		const open = this.card.classList.toggle('hide') === false;

		this.button.classList.toggle('btn-selected', open);

		if(open) {
			if(this.sheet.classList.contains('hide') === false) {
				this.sheet.qs('[data-scene-sheet-close]').click();
			}

			this.showList();
		}

	}

	/**
	 * Une carte ouverte par son bouton, celle des calques ou celle de la page publique (`MapScenePublic.toggle()`), amenée à l'écran.
	 *
	 * Sous 768 px, elle s'ouvre sous la scène, parfois hors de l'écran : la page descend de ce qu'il faut pour la montrer, entre les
	 * barres fixes que scene.css lui donne en marges. Déjà en vue, rien ne bouge. Le plein écran reste tel quel : la scène y tient sans
	 * défiler. Safari sur iPhone n'en a pas, et ne déclare pas `fullscreenElement`.
	 */
	static reveal(card) {

		if(window.matchMedia('not all and (min-width: 768px)').matches && (document.fullscreenElement ?? null) === null) {
			card.scrollIntoView({block: 'nearest'});
		}

	}

	close() {

		this.card.classList.add('hide');
		this.button.classList.remove('btn-selected');

	}

	/**
	 * Ce que la scène remontée par `MapScene.restart()` reprend de la carte (`resume()`) : le calque actif, et la carte ouverte, d'où
	 * vient la bascule du relief.
	 */
	suspend() {
		return { active: this.active, open: this.card.classList.contains('hide') === false };
	}

	/**
	 * Un calque actif supprimé par une autre fenêtre pendant la lecture de la scène manque à la scène relue : il revient au calque de
	 * base (`of()`). La carte rouverte montre la ligne qu'on vient de basculer.
	 */
	resume({ active, open }) {

		this.active = this.of(active);
		this.render();
		this.changed();

		if(open) {
			this.toggle();
		}

	}

	pick(id) {

		this.active = (id === this.active && this.isShown(id)) ? MapSceneLayer.BASE : id;

		// Le calque qu'on rend actif s'affiche : on ne pose pas dans ce qu'on ne voit pas
		if(this.hidden.delete(id)) {
			this.writeHidden();
		}

		this.render();
		this.changed();

	}

	// La pose qui se ferme lâche le calque : elle se rouvre sur le décor. Un calque masqué le reste
	leave() {

		if(this.active === MapSceneLayer.BASE) {
			return;
		}

		this.active = MapSceneLayer.BASE;
		this.render();
		this.changed();

	}

	switch(id) {

		if(this.hidden.delete(id) === false) {
			this.hidden.add(id);
		}

		this.writeHidden();
		this.render();
		this.changed();

	}

	render() {

		if(this.template === null) {
			return;
		}

		const layers = this.layers.map(layer => {

			const row = this.template.content.firstElementChild.cloneNode(true);
			const shown = this.isShown(layer.id);

			row.dataset.layer = layer.id;
			row.classList.toggle('selected', layer.id === this.active);
			row.qs('[data-scene-layers-name]').textContent = layer.name;

			const toggle = row.qs('[data-do="switch"]');
			toggle.classList.toggle('field-switch-on', shown);
			toggle.classList.toggle('field-switch-off', shown === false);

			// Le menu ouvert quitte la ligne pour le corps de la page (Lime.Dropdown) : ses entrées portent leur propre écouteur
			row.qsa('.dropdown-list [data-do]', item => item.addEventListener('click', () => this.showForm(item.dataset.do, layer.id)));

			return row;

		});

		// Les lignes du paysage, des limites et du relief gardent leur nœud, et l'écouteur que `MapScene` y a posé
		this.card.qs('[data-scene-layers-rows]').replaceChildren(...this.landscape, this.limits, ...this.relief, ...layers);

	}

	showList() {

		this.card.qs('[data-scene-layers-list]').classList.remove('hide');
		this.card.qsa('[data-scene-layers-form]', form => form.classList.add('hide'));

	}

	showForm(kind, id = null) {

		const form = this.card.qs('[data-scene-layers-form="'+ kind +'"]');

		form.reset();
		Lime.Alert.hideErrors(form);

		switch(kind) {

			case 'rename' :
				form.qs('[name="id"]').value = id;
				form.qs('[name="name"]').value = this.nameOf(id);
				break;

			case 'delete' :
				form.qs('[name="id"]').value = id;
				form.qs('[data-scene-layers-delete-name]').textContent = this.nameOf(id);
				form.qs('[data-scene-layers-delete-count]').textContent = '';

				// Ce que la suppression emporte se compte en base, avec ce que la scène n'a pas pu monter
				new Ajax.Query(form)
					.url('/map/decorLayer:getDelete?structure='+ this.card.dataset.structure +'&id='+ id)
					.method('get')
					.fetch()
					.then(json => form.qs('[data-scene-layers-delete-count]').textContent = json.decor, () => null);
				break;

		}

		this.card.qs('[data-scene-layers-list]').classList.add('hide');
		this.card.qsa('[data-scene-layers-form]', node => node.classList.toggle('hide', node !== form));

		form.qs('input[name="name"]')?.focus();

	}

	submit(form) {

		const kind = form.dataset.sceneLayersForm;
		const values = new FormData(form);

		const route = {
			create: 'doCreate',
			rename: 'doUpdateName',
			delete: 'doDelete'
		}[kind];

		new Ajax.Query(form)
			.url('/map/decorLayer:'+ route)
			.body(values)
			.fetch()
			.then(json => {

				if(typeof json?.id !== 'number') {
					return;
				}

				switch(kind) {

					case 'create' :
						// On crée un calque pour y poser : il devient le calque actif
						this.layers.push({ id: json.id, name: json.name, type: values.get('type') });
						this.active = json.id;
						break;

					case 'rename' :
						this.layers.find(layer => layer.id === json.id).name = json.name;
						break;

					case 'delete' :
						this.removed(json.id);
						this.layers = this.layers.filter(layer => layer.id !== json.id);

						if(this.hidden.delete(json.id)) {
							this.writeHidden();
						}

						if(this.active === json.id) {
							this.active = MapSceneLayer.BASE;
						}
						break;

				}

				this.showList();
				this.render();
				this.changed();

			}, () => null);

	}

}
