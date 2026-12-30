/**
 * Le titre d'un essai se propose d'après l'espèce et la saison, « Essai tomate 2027 », tant qu'on ne
 * l'a pas écrit soi-même. Un essai déjà créé a un titre choisi : le panneau de modification arrive marqué.
 *
 * La relance part un nombre de jours avant la date limite : sans date limite, le formulaire la demande
 * (`data-deadline`, lu par `trial.css`), avec elle, il montre le jour d'envoi. L'invitation règle la relance d'elle-même
 * (`data-reminder-auto`) : oui quand la date limite laisse le temps de l'envoyer, non sinon, jusqu'à ce qu'on y touche.
 */
class TrialForm {

	// La création passe en deux étapes : la première porte le titre sans le calendrier, la seconde le calendrier sans le titre.
	static start(form) {

		const name = form.qs('[name="name"]');

		if(name !== null) {

			name.addEventListener('input', () => form.dataset.touched = '1');

			form.qs('[name="season"]').addEventListener('change', () => TrialForm.propose(form));

		}

		const deadline = form.qs('[name="deadline"]');

		if(deadline === null) {
			return;
		}

		deadline.addEventListener('input', () => TrialForm.refresh(form));

		form.qsa('[name="reminder"]', input => input.addEventListener('change', () => form.dataset.reminderAuto = '0'));

		// Un nombre de jours à moitié tapé ne donne pas de jour d'envoi : la relance repassée à non cacherait le champ
		form.qs('[name="reminderDays"]').addEventListener('input', () => {
			form.dataset.reminderAuto = '0';
			TrialForm.refresh(form);
		});

		TrialForm.refresh(form);

	}

	static propose(form) {

		if(form.dataset.touched === '1') {
			return;
		}

		const plant = TrialForm.getPlant(form);

		if(plant === '') {
			return;
		}

		form.qs('[name="name"]').value = form.dataset.name
			.replace('{plant}', plant)
			.replace('{season}', form.qs('[name="season"]').value);

	}

	// L'espèce telle qu'elle s'écrit dans une phrase : « tomate », mais « Pak choï » garde ses autres majuscules
	static getPlant(form) {

		const plant = form.dataset.plant ?? '';

		return plant.charAt(0).toLowerCase() + plant.slice(1);

	}

	static refresh(form) {

		form.dataset.deadline = (form.qs('[name="deadline"]').value === '') ? '0' : '1';

		const date = TrialForm.getRemindOn(form);

		if(form.dataset.reminderAuto === '1') {
			form.qs('[name="reminder"][value="'+ (date === null ? '0' : '1') +'"]').checked = true;
		}

		const info = form.qs('.trial-form-remind-on');

		info.classList.toggle('hide', date === null);

		if(date !== null) {
			info.qs('[data-trial-remind-on]').textContent = TrialForm.formatDate(date);
		}

	}

	// Le jour d'envoi, ou null hors de ce que le serveur accepte (`Trial::properties()`) : un entier dans les bornes du
	// champ, et une relance qui tombe après aujourd'hui
	static getRemindOn(form) {

		const deadline = form.qs('[name="deadline"]').value;
		const input = form.qs('[name="reminderDays"]');

		const days = /^[0-9]+$/.test(input.value) ? parseInt(input.value) : null;

		if(
			deadline === '' ||
			days === null ||
			days < parseInt(input.min) ||
			days > parseInt(input.max)
		) {
			return null;
		}

		const date = new Date(deadline);
		date.setUTCDate(date.getUTCDate() - days);

		const now = new Date();
		const today = new Date(Date.UTC(now.getFullYear(), now.getMonth(), now.getDate()));

		return (date > today) ? date : null;

	}

	static formatDate(date) {
		return date.toLocaleDateString(document.documentElement.lang || 'fr', {timeZone: 'UTC', weekday: 'long', day: 'numeric', month: 'long', year: 'numeric'});
	}

	/**
	 * Le texte modèle remplace le message, après confirmation s'il est déjà écrit. Chaque ligne
	 * devient un paragraphe de l'éditeur, qui relit son contenu à l'envoi.
	 */
	static template(link) {

		const form = link.firstParent('form');
		const editor = form.qs('[data-editor][data-name="description"]');

		if(editor.textContent.trim() !== '' && confirm(link.dataset.replace) === false) {
			return;
		}

		const plant = TrialForm.getPlant(form);

		const text = link.dataset.template
			.replace('{plant}', plant === '' ? link.dataset.blankPlant : plant)
			.replace('{season}', form.qs('[name="season"]').value);

		editor.replaceChildren(...text.split('\n').map(line => {

			const paragraph = document.createElement('p');
			paragraph.textContent = line;

			return paragraph;

		}));

		editor.focus();

	}

}

document.delegateEventListener('autocompleteSelect', '#trial-form', function(e) {

	this.dataset.plant = e.detail.input.value;

	TrialForm.propose(this);

});

/**
 * L'ajout d'une variété : la choisir dans la liste l'ajoute, et Entrée ajoute le nom tapé quand aucune ligne de la liste
 * n'est désignée au clavier. Les deux passent par le choix du champ, qui n'envoie donc le formulaire qu'une fois.
 */
class TrialVarietyForm {

	static start(form) {

		const input = form.qs('[name="name"]');

		// En capture : l'écoute du champ (`AutocompleteField.init()`) choisit la ligne désignée et ferme la liste
		input.addEventListener('keydown', e => {

			if(
				e.key !== 'Enter' ||
				input.value.trim() === '' ||
				(AutocompleteField.hasDropdown(input) && AutocompleteField.getDropdown(input).qs('li.selected') !== null)
			) {
				return;
			}

			AutocompleteField.apply(input, {value: input.value, itemText: input.value});

		}, true);

	}

}

document.delegateEventListener('autocompleteSelect', '#trial-variety-create', function(e) {

	// Vider le champ passe aussi par un choix
	if(e.detail.input.value.trim() !== '') {
		this.requestSubmit();
	}

});

/**
 * L'unité ne se pose que sur un nombre, la base que sur un rendement, les choix que sur une liste de
 * choix : chaque champ se montre avec son type et se cache avec les autres. Caché, il reste posté, et
 * le serveur l'efface (`Criterion::unit.number`, `yieldBasis.yield`, `CriterionChoiceLib`).
 */
class TrialCriterionForm {

	static start(form) {

		if(form.dataset.criterionReady === '1') {
			return;
		}

		form.dataset.criterionReady = '1';

		const toggle = () => {

			const type = form.elements.type.value;
			const choices = ['choice-single', 'choice-multiple'].includes(type);

			form.qs('[data-wrapper~="unit"]').classList.toggle('hide', type !== 'number');
			form.qs('[data-wrapper~="yieldBasis"]').classList.toggle('hide', type !== 'yield');
			form.qs('[data-wrapper~="choices"]').classList.toggle('hide', choices === false);

		};

		form.qsa('[name="type"]', input => input.addEventListener('change', toggle));

		toggle();

	}

}

/**
 * Les financeurs dans le formulaire de l'essai : un financeur s'ajoute par le serveur (`/trial/funder:doCreate`),
 * se range à la poignée (`\main\FormRowsUi`, posé sur la table) et se retire de la liste ; l'ordre et les retraits
 * s'écrivent avec l'essai. La ligne d'ajout se cache au nombre de financeurs qu'un essai accepte au plus, le serveur
 * gardant le dernier mot.
 */
class TrialFunderForm {

	static start(container) {

		if(container.dataset.funderReady === '1') {
			return;
		}

		container.dataset.funderReady = '1';

		// Entrée dans la ligne d'ajout ajoute le financeur, au lieu d'envoyer tout le formulaire.
		container.qs('#trial-funder-new').addEventListener('keydown', e => {

			if(e.key === 'Enter') {
				e.preventDefault();
				TrialFunderForm.add(e.target);
			}

		});

	}

	/**
	 * Un `data-ajax-submit` réécrirait la cible du formulaire de l'essai (`form.js`), que « Enregistrer » enverrait
	 * ensuite à l'ajout : la ligne d'ajout part seule, l'essai et le nom.
	 */
	static add(node) {

		const container = node.firstParent('.trial-funders');

		new Ajax.Query(container.qs('.trial-funders-add'))
			.url('/trial/funder:doCreate')
			.body({
				id: container.dataset.trial,
				name: container.qs('#trial-funder-new').value
			})
			.showFailure()
			.fetch();

	}

	// Le retrait se poste : un financeur qui manque au formulaire peut aussi venir d'un autre panneau, ouvert depuis.
	static remove(button) {

		const container = button.firstParent('.trial-funders');
		const row = button.firstParent('[data-funder]');

		container.insertAdjacentHTML('beforeend', '<input type="hidden" name="funders[removed][]" '+ 'value'.attr(row.dataset.funder) +'/>');

		row.remove();

		TrialFunderForm.refresh(container);

	}

	static refresh(container) {

		const funders = container.qsa('[data-funder]').length;

		container.dataset.full = (funders >= parseInt(container.dataset.max)) ? '1' : '0';

	}

}

/**
 * La synthèse : le critère dont la section est en vue prend is-selected dans le menu. Le menu passe à la ligne ou
 * reste en colonne, il ne défile jamais en largeur. Toutes les positions se lisent avant d'écrire.
 */
class TrialSynthesis {

	static start(container) {

		const links = Array.from(container.qsa('.util-filter-option[href^="#"]'));

		if(links.length === 0) {
			return;
		}

		// Une section devient courante quand son titre passe sous la tête de page qui reste en haut de l'écran.
		const REACH = 120;
		const behavior = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth';

		let frame = null;

		const spy = () => {

			frame = null;

			if(container.isConnected === false) {
				window.removeEventListener('scroll', onScroll);
				return;
			}

			const tops = links.map(link => document.getElementById(link.getAttribute('href').substring(1))?.getBoundingClientRect().top ?? Infinity);

			let current = links[0];

			tops.forEach((top, index) => {
				if(top < REACH) {
					current = links[index];
				}
			});

			if(current.classList.contains('is-selected')) {
				return;
			}

			links.forEach(link => link.classList.toggle('is-selected', link === current));

		};

		const onScroll = () => {
			if(frame === null) {
				frame = requestAnimationFrame(spy);
			}
		};

		window.addEventListener('scroll', onScroll, {passive: true});

		links.forEach(link => link.addEventListener('click', event => {

			const section = document.getElementById(link.getAttribute('href').substring(1));

			if(section !== null) {
				event.preventDefault();
				section.scrollIntoView({behavior: behavior});
			}

		}));

		const hash = window.location.hash;
		const criterion = new URLSearchParams(window.location.search).get('criterion');
		const target = (hash !== '') ? document.getElementById(hash.substring(1)) : (criterion !== null ? document.getElementById('trial-criterion-'+ criterion) : null);

		if(target !== null) {
			target.scrollIntoView();
		}

	}

}

/**
 * La relance : le bouton dit à combien de participants elle part.
 */
class TrialRemind {

	static start(form) {

		const submit = form.qs('[type="submit"]');

		if(submit === null) {
			return;
		}

		const update = () => {

			const count = form.qsa('[name="reminderParticipants[]"]:checked:not(:disabled)').length;

			submit.innerHTML = (count > 1 ? submit.dataset.many : submit.dataset.one).replace('%', count);
			submit.disabled = (count === 0);

		};

		// « Tout cocher » et « Tout décocher » posent les cases sans émettre de change (CheckboxField.check(),
		// form.js) : leur clic remonte au formulaire après avoir coché.
		form.addEventListener('change', update);
		form.addEventListener('click', update);
		update();

	}

}

/**
 * La barre des participants cochés sur l'onglet Participants (`ParticipantUi::getBatch()`).
 */
class TrialParticipants {

	static toggleSelection(target) {

		CheckboxField.all(qs('[data-batch="#batch-trial-participant"]'), target.checked, '[name="batch[]"]:not(:disabled)');

		this.changeSelection();

	}

	static changeSelection() {
		return Batch.changeSelection('#batch-trial-participant');
	}

	static hideSelection() {
		Batch.hideSelection('#batch-trial-participant');
		this.changeSelection();
	}

}
