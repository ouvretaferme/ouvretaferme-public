/**
 * Le champ « Chercher une page », au pied de la colonne et dans la feuille.
 *
 * La première lettre tapée au pied, feuille fermée, ouvre la feuille par une navigation vers la page de la
 * recherche : l'adresse entre dans l'historique, et le retour referme la feuille. Les lettres suivantes, au
 * pied comme dans la feuille ou sur la page rechargée, ne remplacent que la liste et l'adresse (`query`).
 *
 * Une seule demande part à la fois, un quart de seconde après la dernière lettre : la réponse d'un texte plus
 * ancien ne peut donc pas remplacer celle d'un texte plus récent. Le champ du pied se vide quand la feuille commence
 * à se fermer et quand on quitte l'écran.
 *
 * Le pied vidé referme aussitôt la feuille qu'il a ouverte, comme la croix, et le curseur reste au pied. Un texte
 * d'espaces vaut un champ vide, comme pour la page (`SearchLib::getQuery()`). La feuille de la loupe et la page
 * ouverte par son adresse restent ouvertes, revenues à leur ouverture, liste vide et adresse sans texte : elles
 * se ferment par leur croix ou leur flèche. Un champ vide ne demande rien au serveur.
 *
 * Chaque champ vidé, chaque fermeture de la feuille et chaque départ de l'écran ouvrent une nouvelle époque (`empty()`,
 * `clear()`) : la réponse d'une lecture lancée avant ne pose ni sa liste ni son adresse (`SearchField.Query`). La feuille
 * qui se ferme reste une demi-seconde dans le document (`Lime.Panel.internalClose()`) : dès le début de sa fermeture,
 * elle ne compte plus, et une lettre tapée pendant ce temps attend son départ pour rouvrir la feuille (`closed()`),
 * sauf si une navigation vers un autre écran est partie entre-temps (`leaving`). Une ouverture dont la réponse arrive
 * après un tel départ ne se montre pas (`SearchField.Opening`), sauf si une nouvelle ouverture est partie de l'écran
 * suivant avant cette réponse : `open()` efface le départ, et l'ancienne réponse se montre jusqu'à celle de la nouvelle.
 */
class SearchField {

	static pending = null;
	static reading = false;
	static opening = null;
	static loaded = null;
	static epoch = 0;
	static leaving = false;
	static typed = null;
	static submitted = null;
	static tabbed = null;
	static arrivals = new Set();

	static input(field) {

		const form = field.closest('[data-search-field]');

		this.typed = form;
		this.submitted = null;
		this.tabbed = null;

		clearTimeout(this.pending);

		const results = this.getResults();

		if(form.dataset.searchField === 'foot' && field.value.trim() === '' && this.getSheet() !== null) {
			this.close();
			return;
		}

		if(field.value.trim() === '' && results !== null) {
			this.empty(form);
			return;
		}

		if(results === null) {

			// Une feuille en route relira le champ à son ouverture, et la feuille qui se ferme le relira à son départ
			if(this.opening !== null || field.value.trim() === '' || qs('#panel-search.closing') !== null) {
				return;
			}

			this.open(form, field.value);
			return;

		}

		this.pending = setTimeout(() => this.query(form), 250);

	}

	static open(form, query) {

		const navigation = new SearchField.Opening();

		// Sa propre navigation a émis `navigationStart` : ce n'est pas un départ
		this.leaving = false;
		this.opening = query;

		const params = new URLSearchParams({q: query});

		navigation
			.url(form.getAttribute('action') +'?'+ params.toString())
			.fetch()
			.catch(() => this.opening = null);

	}

	static query(form) {

		const query = form.qs('input[name="q"]').value;

		if(this.reading || query === this.loaded) {
			return;
		}

		this.reading = true;

		const params = new URLSearchParams({id: form.dataset.structure, q: query});
		const request = new SearchField.Query();

		request
			.method('get')
			.url(form.dataset.queryUrl +'?'+ params.toString())
			.fetch()
			.then(() => {
				if(request.isCurrent()) {
					this.loaded = query;
					this.entered(query);
				}
			})
			.catch(() => {})
			.finally(() => {

				// Le champ s'est vidé ou la feuille a commencé à se fermer pendant la lecture : `empty()` ou `clear()` a
				// déjà tout rendu, et une lecture partie depuis peut être en cours
				if(request.isCurrent() === false) {
					return;
				}

				this.reading = false;

				if(form.isConnected === false) {
					return;
				}

				const value = form.qs('input[name="q"]').value;

				// Une lettre tapée pendant la lecture repart avec le texte d'aujourd'hui. Le texte qui vient d'échouer
				// ne repart pas : il attend la prochaine lettre, sinon une panne relancerait la même requête sans fin.
				if(value !== query) {
					this.query(form);
				}

			});

	}

	/**
	 * « Voir les N autres » relit la liste entière du texte montré. Elle ouvre une époque, comme un champ vidé : la
	 * lecture d'une lettre en cours ne vaut plus, et sa propre réponse ne s'écrit ni après une lettre de plus, ni sur
	 * l'écran d'un résultat ouvert entre-temps. Une lettre tapée pendant la lecture repart ensuite, comme dans `query()`.
	 */
	static more(link) {

		clearTimeout(this.pending);

		this.epoch++;
		this.reading = true;

		const query = link.dataset.query;
		const request = new SearchField.Query();

		request
			.method('get')
			.url(link.dataset.searchAll)
			.fetch()
			.then(() => {
				if(request.isCurrent()) {
					this.loaded = query;
				}
			})
			.catch(() => {})
			.finally(() => {

				if(request.isCurrent() === false) {
					return;
				}

				this.reading = false;

				const form = this.typed;

				if(form !== null && form.isConnected && form.qs('input[name="q"]').value.trim() !== '' && form.qs('input[name="q"]').value !== query) {
					this.query(form);
				}

			});

	}

	/**
	 * Entrée ouvre le premier résultat de la liste, quand elle est celle du texte du champ. Sinon la lettre tapée
	 * attend encore sa liste : la lecture part sans attendre le quart de seconde, ou la feuille finit de s'ouvrir, et
	 * le premier résultat s'ouvre à son arrivée (`entered()`). Une lettre de plus annule la demande (`input()`).
	 */
	static enter(form) {

		const value = form.qs('input[name="q"]').value;

		if(value.trim() === '' || this.openFirst(value)) {
			return;
		}

		this.submitted = value;

		if(this.getResults() !== null && this.reading === false) {
			clearTimeout(this.pending);
			this.query(form);
		}

	}

	// La liste de `query` vient d'arriver : la demande d'Entrée faite pour ce texte s'accomplit
	static entered(query) {

		if(this.submitted === query) {
			this.submitted = null;
			this.openFirst(query);
		}

	}

	// Le premier résultat qui s'ouvre, dans la liste du texte `query` : une page fermée n'a pas de lien
	static openFirst(query) {

		const results = this.getResults();
		const list = (results === null) ? null : results.qs('[data-search-list]');

		if(list === null || list.dataset.searchList !== query) {
			return false;
		}

		const link = list.qs('a[data-search-result]');

		if(link !== null) {
			link.click();
		}

		return true;

	}

	// Tab depuis un champ mène au premier lien de la liste montrée, et non à l'écran que la feuille recouvre
	static tab(e) {

		const results = this.getResults();
		const link = (results === null) ? null : results.qs('a[href]');

		if(link !== null) {
			e.preventDefault();
			this.tabbed = e.target;
			link.focus();
		}

	}

	// Maj+Tab sur le premier résultat revient au champ que Tab a quitté : le champ du pied ne le précède pas dans la page
	static back(e, link) {

		const results = this.getResults();

		if(this.tabbed !== null && this.tabbed.isConnected && results !== null && results.qs('a[href]') === link) {
			e.preventDefault();
			this.tabbed.focus();
		}

	}

	// La liste et l'adresse de la feuille ou de la page, rendues à leur ouverture. La lecture en cours ne vaut plus.
	static empty(form) {

		this.epoch++;
		this.reading = false;
		this.loaded = '';

		qs('#search-results', results => results.innerHTML = '');
		Lime.History.replaceState(form.getAttribute('action'));

	}

	// La feuille du pied se referme par le geste de sa croix, qui rend l'écran et l'historique d'avant
	static close() {

		const sheet = this.getSheet();

		if(sheet !== null) {
			Lime.Panel.close(sheet);
		}

	}

	/**
	 * La feuille partie, une lettre tapée pendant sa fermeture la rouvre. Plus tôt, la navigation prendrait la feuille
	 * qui part pour une feuille ouverte à recharger, et remplacerait l'adresse de l'écran revenu au lieu d'en ajouter
	 * une (`Ajax.Navigation.renderOk()`) : la croix ne mènerait plus nulle part.
	 */
	static closed() {

		const foot = qs('header [data-search-field="foot"]');

		if(foot === null || this.opening !== null || this.leaving) {
			return;
		}

		const value = foot.qs('input[name="q"]').value;

		if(value.trim() !== '') {
			this.open(foot, value);
		}

	}

	// La feuille ouverte, hors de celle qui finit de partir
	static getSheet() {
		return qs('#panel-search.open:not(.closing)');
	}

	// La liste de la feuille ouverte ou de la page ouverte par son adresse
	static getResults() {

		const results = qs('#search-results');

		return (results === null || results.closest('.panel.closing') !== null) ? null : results;

	}

	static shown() {

		const foot = qs('header [data-search-field="foot"]');
		const body = qs('#panel-search [data-search-field="body"]');

		this.loaded = this.opening;
		this.opening = null;

		if(this.loaded !== null) {
			this.entered(this.loaded);
		}

		// Avec la colonne, le champ du pied tient la feuille et garde le curseur ; sans elle, celui de la feuille le prend
		if(body !== null && body.offsetParent !== null) {
			body.qs('input[name="q"]').focus();
			return;
		}

		// Le pied vidé pendant l'ouverture referme la feuille dès qu'elle est là
		if(foot !== null && foot.qs('input[name="q"]').value.trim() === '') {
			this.close();
			return;
		}

		if(foot !== null && foot.qs('input[name="q"]').value !== this.loaded) {
			this.query(foot);
		}

	}

	// Les lectures en cours ne valent plus pour l'écran qui vient
	static clear() {

		clearTimeout(this.pending);

		this.epoch++;
		this.reading = false;
		this.opening = null;
		this.loaded = null;
		this.submitted = null;
		this.tabbed = null;

		qs('header [data-search-field="foot"] input[name="q"]', input => input.value = '');

	}

}

/**
 * La navigation qui ouvre la feuille. Arrivée après un départ vers un autre écran, sa réponse ne fait rien : la feuille
 * se montrerait par-dessus l'écran demandé, et son adresse entrerait dans l'historique après lui. Le départ ne compte
 * plus dès qu'une nouvelle ouverture part (`open()`) : une réponse d'avant arrivée ensuite se montre, puis celle de la
 * nouvelle ouverture la remplace.
 */
SearchField.Opening = class extends Ajax.Navigation {

	renderOk(json) {

		if(SearchField.leaving) {
			SearchField.opening = null;
			return Promise.resolve([]);
		}

		return super.renderOk(json);

	}

};

/**
 * Une lecture de la liste, marquée de l'époque où elle part. Arrivée après un champ vidé, une fermeture de la feuille
 * ou un départ de l'écran, sa réponse ne fait rien : sa liste n'est plus celle du champ, et l'adresse qu'elle porte
 * (`replaceHistory`) s'écrirait sur l'écran revenu.
 */
SearchField.Query = class extends Ajax.Query {

	constructor() {

		super();

		this.epoch = SearchField.epoch;

	}

	isCurrent() {
		return this.epoch === SearchField.epoch;
	}

	renderOk(json) {

		if(this.isCurrent() === false) {
			return Promise.resolve([]);
		}

		return super.renderOk(json);

	}

};

document.delegateEventListener('input', '[data-search-field] input[name="q"]', function() {
	SearchField.input(this);
});

document.delegateEventListener('click', '[data-search-all]', function(e) {
	e.preventDefault();
	SearchField.more(this);
});

// Sur la page de la recherche, la loupe mène au champ de la page au lieu d'ouvrir une feuille par-dessus. La navigation
// des liens écoute le document en capture (`ajax.js`, `delegateEventListener()`) : ce geste se prend avant elle, sur
// la fenêtre, pour qu'elle ne parte pas.
window.addEventListener('click', e => {

	if(e.target instanceof Element === false || e.target.closest('.structure-nav-search > a') === null) {
		return;
	}

	const input = qs('main [data-search-field="body"] input[name="q"]');

	if(input === null) {
		return;
	}

	e.preventDefault();
	e.stopPropagation();

	input.focus();

}, true);

// Entrée ne recharge pas l'écran : elle ouvre le premier résultat (`SearchField.enter()`)
document.delegateEventListener('submit', '[data-search-field]', function(e) {
	e.preventDefault();
	SearchField.enter(this);
});

document.delegateEventListener('keydown', '[data-search-field] input[name="q"]', function(e) {
	if(e.key === 'Tab' && e.shiftKey === false) {
		SearchField.tab(e);
	}
});

document.delegateEventListener('keydown', '#search-results a[href]', function(e) {
	if(e.key === 'Tab' && e.shiftKey) {
		SearchField.back(e, this);
	}
});

// Les événements de la feuille ne remontent pas : ils s'écoutent en capture. La feuille s'ouvre avant de recevoir son
// contenu (`Lime.Panel.render()`) : son champ se lit au tour suivant.
document.addEventListener('panelAfterShow', e => {

	if(e.target.id === 'panel-search') {
		setTimeout(() => SearchField.shown(), 0);
	}

}, true);

// La feuille se vide au début de sa fermeture et non à sa fin (`panelAfterClose`), une demi-seconde plus tard : ce qui
// se tape entre les deux appartient déjà à la feuille suivante.
document.addEventListener('panelClose', e => {

	if(e.target.id === 'panel-search') {
		SearchField.leaving = false;
		SearchField.clear();
	}

}, true);

document.addEventListener('panelAfterClose', e => {

	if(e.target.id === 'panel-search') {
		SearchField.closed();
	}

}, true);

// Un départ vers un autre écran : la feuille ne se rouvre plus d'elle-même (`closed()`, `SearchField.Opening`).
// `navigation.sleep` ne remet pas ce départ à zéro : une ouverture partie avant lui peut répondre après l'écran demandé.
document.addEventListener('navigationStart', () => SearchField.leaving = true);

document.addEventListener('navigation.sleep', () => SearchField.clear());

// Un résultat qui mène à une carte de l'écran Exporter : l'ancre arrête déjà la page sur elle (`scroll-margin-top`,
// reboot.css), et la carte prend le focus, sans que rien ne se télécharge. Le voile la désigne aussi après un clic ou
// un toucher, où le focus ne se voit pas. Une carte annuelle ne se lit qu'avec l'année que choisit son formulaire :
// la page s'arrête sur le titre qu'il suit. Le défilement de l'ancre est fait quand l'écran se réveille, le voile part
// donc sur la carte en place. Un retour arrière sur la même entrée de l'historique, qui porte l'heure de son arrivée
// (`Lime.History.pushState()`), retrouve la page où on l'a laissée, sans voile.
document.addEventListener('navigation.wakeup', () => {

	const card = (location.hash === '') ? null : document.getElementById(location.hash.substring(1));

	if(card === null || card.matches('main a.util-deck') === false || SearchField.arrivals.has(history.state)) {
		return;
	}

	if(history.state !== null) {
		SearchField.arrivals.add(history.state);
	}

	const year = card.closest('[data-export-year]');

	if(year !== null) {
		qs('#'+ year.dataset.exportYear, title => title.scrollIntoView());
	}

	card.focus({preventScroll: true});
	MainJuiciness.flash(card);

});
