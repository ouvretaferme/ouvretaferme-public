// Le champ du nombre arrive désactivé avec chaque matériel proposé (`ToolUi::getUseAutocomplete()`). Le matériel qu'on vient
// de choisir l'active et y reçoit le curseur.
document.delegateEventListener('autocompleteUpdate', '[data-autocomplete-id="tool"]', function() {

	qsa('#'+ this.dataset.autocompleteItems +' .tool-use-quantity input:disabled', input => {
		input.removeAttribute('disabled');
		input.focus({preventScroll: true});
	});

	WorkToolRemoval.fold(this.form);

});

document.delegateEventListener('click', '[data-work-tool-removal-open]', function() {
	WorkToolRemoval.open(this.closest('form'));
});

document.delegateEventListener('change', '[data-work-tool-removable] input[type="checkbox"]', function() {
	WorkToolRemoval.check(this.closest('[data-work-tool-removable]'));
});

document.delegateEventListener('input', '[data-work-tool-removable] input[type="number"]', function() {
	WorkToolRemoval.write(this.closest('[data-work-tool-removable]'));
});

/*
 * « Matériel à retirer » (`ToolUi::getRemovableWrapper()`). Ce qui est en place dépend de la série et de la semaine du
 * formulaire : l'écran le redemande quand elles changent (`load()`), ou avec les autres champs de l'action (`expect()`
 * puis `render()`). Ce que la personne a coché ou saisi vit ici, par formulaire, et se repose sur le bloc suivant.
 */
class WorkToolRemoval {

	static states = new WeakMap();

	static getState(form) {

		if(this.states.has(form) === false) {
			this.states.set(form, {body: null, context: null, opened: false, count: 1, choices: {}});
		}

		return this.states.get(form);

	}

	static getContext(body) {
		return new URLSearchParams(body).toString();
	}

	static load(form, url, body) {

		form.ref('toolsRemoved', wrapper => {

			if(this.getState(form).context === this.getContext(body)) {
				return;
			}

			this.expect(form, body);

			// La semaine où part le matériel posé se lit depuis la semaine enregistrée (`ToolUi::getUseAutocomplete()`)
			form.qsa('[data-work-tool-departures]', node => node.remove());

			new Ajax.Query(wrapper)
				.latest('work-tool-removal')
				.url(url)
				.body(body)
				.fetch()
				.then(json => this.render(form, body, json.toolsRemoved), () => this.forget(form, body));

		});

	}

	static expect(form, body) {

		const state = this.getState(form);

		Ajax.Query.cancel('work-tool-removal');

		state.body = body;
		state.context = this.getContext(body);

	}

	// Une réponse demandée pour une autre semaine, une autre série ou une autre action que la dernière ne s'affiche pas
	static render(form, body, html) {

		if(this.getState(form).context === this.getContext(body)) {
			form.ref('toolsRemoved', wrapper => wrapper.renderInner(html));
		}

	}

	// La dernière demande en panne se refait : sans cela, choisir de nouveau la même semaine garderait le bloc de l'ancienne.
	// Une demande dépassée n'oublie rien, même identique : la dernière répondra
	static forget(form, body) {

		const state = this.getState(form);

		if(state.body === body) {
			state.context = null;
		}

	}

	static clear(form) {
		Ajax.Query.cancel('work-tool-removal');
		this.getState(form).context = null;
		form.ref('toolsRemoved', wrapper => wrapper.renderInner(''));
	}

	static start(removal) {

		const form = removal.closest('form');
		const state = this.getState(form);

		removal.qsa('[data-work-tool-removable]', row => {

			const choice = state.choices[row.dataset.workToolRemovable];
			const checkbox = row.qs('input[type="checkbox"]');

			if(choice !== undefined) {
				checkbox.checked = choice.checked;
				row.qs('input[type="hidden"]').value = choice.quantity;
				row.qs('input[type="number"]').value = this.getQuantity(row) ?? '';
			}

			state.opened = (state.opened || checkbox.checked);

			this.draw(row);

		});

		this.fold(form);

	}

	// Le nombre d'interventions que le formulaire enregistre : chacune retire le nombre saisi
	static multiply(form, count) {
		this.getState(form).count = count;
		form.qsa('[data-work-tool-removable]', row => this.draw(row));
	}

	static open(form) {
		this.getState(form).opened = true;
		this.fold(form);
	}

	// Replié, le bloc laisse la place à son lien. Il s'ouvre seul quand du matériel de l'action est en place et que
	// l'intervention n'en pose aucun : elle est sans doute là pour le retirer.
	static fold(form) {

		form.qs('[data-work-tool-removal]', removal => {

			const opened = (
				this.getState(form).opened ||
				(
					removal.qs('[data-expected]') !== null &&
					Array.from(form.querySelectorAll('input[name="tools[]"]')).every(input => input.value === '')
				)
			);

			removal.qs('[data-work-tool-removal-link]').classList.toggle('hide', opened);
			removal.qs('[data-wrapper="toolsRemoved"]').classList.toggle('hide', opened === false);

		});

	}

	static check(row) {

		if(row.qs('input[type="checkbox"]').checked) {
			row.qs('input[type="number"]').value = this.getQuantity(row) ?? '';
		}

		this.keep(row);
		this.open(row.closest('form'));

	}

	// Le nombre en place retire tout : le champ posté est alors vide, et ce qui serait posé plus tard avant
	// l'intervention partira aussi
	static write(row) {

		const value = row.qs('input[type="number"]').value;
		const inPlace = this.getInPlace(row);

		row.qs('input[type="hidden"]').value = (value !== '' && inPlace !== null && Number(value) >= inPlace) ? '' : value;

		this.keep(row);

	}

	static keep(row) {

		this.getState(row.closest('form')).choices[row.dataset.workToolRemovable] = {
			checked: row.qs('input[type="checkbox"]').checked,
			quantity: row.qs('input[type="hidden"]').value
		};

		this.draw(row);

	}

	static getInPlace(row) {
		return (row.dataset.inPlace === '') ? null : Number(row.dataset.inPlace);
	}

	// Le nombre qui part vraiment : celui que l'intervention dit, sans dépasser ce qui est en place
	static getQuantity(row) {

		const quantity = row.qs('input[type="hidden"]').value;
		const inPlace = this.getInPlace(row);

		if(quantity === '') {
			return inPlace;
		}

		return (inPlace === null) ? Number(quantity) : Math.min(Number(quantity), inPlace);

	}

	static draw(row) {

		const checked = row.qs('input[type="checkbox"]').checked;

		row.qsa('.tool-use-quantity input', input => input.disabled = (checked === false));

		row.qs('[data-work-tool-left]', node => {

			// Un nombre plus petit que ce que sa répétition a déjà retiré n'en remet pas en place
			const quantity = Math.max(this.getQuantity(row) * this.getState(row.closest('form')).count, Number(row.dataset.repeated));
			const left = Math.max(this.getInPlace(row) - quantity, 0);
			const [singular, plural] = JSON.parse(node.dataset.text);

			node.classList.toggle('hide', checked === false || left === 0);
			node.textContent = ((left > 1) ? plural : singular).replace('{left}', left);

		});

	}

}
