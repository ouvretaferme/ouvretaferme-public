class StructureInvite {

	static watch(select) {

		const form = select.closest('form');

		if(form === null) {
			return;
		}

		const empty = select.querySelector('option[value=""]');
		const wrapper = form.querySelector('[data-wrapper="memberSection"]');

		const update = () => {

			const role = form.querySelector('input[name="memberRole"]:checked');
			const bounded = (role !== null && role.dataset.sections === 'own');
			const staff = (role !== null && role.dataset.staff === '1');

			// L'encadrement n'entre dans aucun sous-groupe : le champ part, et sa valeur avec lui,
			// sans quoi un choix fait avant de changer de rôle partirait quand même au serveur.
			wrapper.classList.toggle('hide', staff);

			if(staff) {
				select.value = '';
			}

			empty.hidden = bounded;
			empty.disabled = bounded;
			select.required = bounded;

			if(bounded && select.value === '') {
				select.selectedIndex = select.options.length > 1 ? 1 : 0;
			}

		};

		form.addEventListener('change', update);

		update();

	}

	static watchEmail(input) {

		const form = input.closest('form');

		if(form === null) {
			return;
		}

		const placeholder = input.placeholder;

		const update = () => {

			const role = form.querySelector('input[name="memberRole"]:checked');

			input.placeholder = (role !== null && role.dataset.admin === '1') ? input.dataset.placeholderAdmin : placeholder;

		};

		form.addEventListener('change', update);

		update();

	}

	/*
	 * Le lien d'un réseau suit le rôle et le sous-groupe choisis : celui qui existe, ou la place de celui que « Copier »
	 * créera.
	 */
	static watchLink(node) {

		const form = node.closest('form');

		if(form === null) {
			return;
		}

		const update = () => {

			const role = form.querySelector('input[name="memberRole"]:checked');
			const section = form.querySelector('select[name="memberSection"]');
			const combination = (role?.value ?? '') +'-'+ (section?.value ?? '');
			const links = [...node.querySelectorAll('[data-link]')];

			links.forEach(link => link.classList.toggle('hide', link.dataset.link !== combination));
			node.querySelector('[data-link-new]').classList.toggle('hide', links.some(link => link.dataset.link === combination));

		};

		form.addEventListener('change', update);

		update();

	}

	/*
	 * Le lien qui vient d'être créé prend la place du bouton qui l'a demandé, et se copie. Le navigateur peut refuser, le
	 * clic étant passé : le lien reste affiché, avec le bouton qui le copie.
	 */
	static copyLink(node) {

		node.closest('form').dispatchEvent(new Event('change'));

		if(navigator.clipboard === undefined) {
			return;
		}

		const button = node.querySelector('[data-copy-selector]');

		navigator.clipboard.writeText(qs(button.dataset.copySelector).textContent).then(
			() => Lime.Alert.showToast({message: button.dataset.message.encode(), key: 'copy', duration: 2000}),
			() => {}
		);

	}

	static watchProducerType(node) {

		const form = node.closest('form');

		if(form === null) {
			return;
		}

		const question = form.querySelector('[data-wrapper="producerType"]');

		if(question === null) {
			return;
		}

		const update = () => {

			const structure = form.querySelector('input[name="structureProducer"]:checked');
			const producerType = (structure === null) ? null : (structure.dataset.producerType ?? null);

			question.classList.toggle('hide', producerType === null);

			form.querySelectorAll('input[name="producerType"]').forEach(input => input.checked = (producerType !== null && input.value === producerType));

		};

		// Sur le seul changement de ferme, et non sur tout le formulaire : la question qu'on remet
		// d'aplomb porte des boutons dont un `change` général effacerait la réponse en cours.
		form.addEventListener('change', e => {

			if(e.target.name === 'structureProducer') {
				update();
			}

		});

		update();

	}

	static watchPlace(node) {

		const form = node.closest('form');

		if(form === null) {
			return;
		}

		const question = form.querySelector('[data-place-question]');

		if(question === null) {
			return;
		}

		const update = () => {

			const structure = form.querySelector('input[name="structureProducer"]:checked');

			question.classList.toggle('hide', structure === null || structure.dataset.placeMissing === undefined);

		};

		form.addEventListener('change', e => {

			if(e.target.name === 'structureProducer') {
				update();
			}

		});

		update();

	}

	static watchShare(node) {

		const form = node.closest('form');

		if(form === null) {
			return;
		}

		const texts = form.querySelectorAll('[data-share]');

		// Sans ferme cochée, une phrase seule vaut pour toutes, plusieurs se contrediraient.
		const update = () => {

			const structure = form.querySelector('input[name="structureProducer"]:checked');

			texts.forEach(text => text.classList.toggle('hide', (structure === null) ? texts.length > 1 : text.dataset.share.split(' ').includes(structure.value) === false));

		};

		form.addEventListener('change', e => {

			if(e.target.name === 'structureProducer') {
				update();
			}

		});

		update();

	}

	static watchRights(node) {

		const form = node.closest('form');

		if(form === null) {
			return;
		}

		const question = form.querySelector('[data-rights-question]');

		if(question === null) {
			return;
		}

		const update = () => {

			const structure = form.querySelector('input[name="structureProducer"]:checked');

			question.classList.toggle('hide', structure !== null && structure.value === '0');

		};

		form.addEventListener('change', e => {

			if(e.target.name === 'structureProducer') {
				update();
			}

		});

		update();

	}

}
