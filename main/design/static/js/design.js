/**
 * Le sommaire de la page du design system marque la famille qu'on lit : celle qui croise une ligne de
 * lecture posée sous la barre collée en haut, et non le haut de l'écran, où la fin de la famille
 * précédente reste cachée sous la barre après un saut d'ancre.
 */
class DesignSummary {

	static observer = null;

	// La ligne de lecture, en part de la hauteur de l'écran depuis son haut.
	static LINE = 0.2;

	static start() {

		if(DesignSummary.observer !== null) {
			DesignSummary.observer.disconnect();
			DesignSummary.observer = null;
		}

		const summary = qs('#design-summary');

		if(summary === null) {
			return;
		}

		const families = Array.from(summary.qsa(':scope > .tab-panel > .design-family'));
		const read = new Set();

		DesignSummary.observer = new IntersectionObserver(entries => {

			entries.forEach(entry => entry.isIntersecting ? read.add(entry.target) : read.delete(entry.target));

			const current = families.find(family => read.has(family)) ?? DesignSummary.getAbove(families);

			summary.qsa(':scope > .tabs-item > .tab-item').forEach(item => item.classList.toggle('selected', item.dataset.family === current?.id));

		}, {rootMargin: `-${DesignSummary.LINE * 100}% 0px -${99 - DesignSummary.LINE * 100}% 0px`});

		families.forEach(family => DesignSummary.observer.observe(family));

	}

	/**
	 * Un changement d'ancre dans l'adresse lève un `popstate`, auquel `Lime.History` répond en rechargeant
	 * la page : l'ancre de ce qu'on vise se pose donc par `replaceState()`, qui n'en lève pas, pour qu'un lien
	 * copié mène où l'on est. L'adresse s'écrit entière, le gabarit posant `<base href>` sur l'hôte.
	 */
	static go(item) {

		// Une section montrée seule n'a pas ses voisines : le lien mène alors à l'adresse de celle qu'il vise,
		// dans la même vue.
		if(DesignFamily.reach(item.dataset.target) === false) {
			new Ajax.Navigation()
				.url(qs('#design-summary').dataset.sectionUrl + item.dataset.target.replace(/^design-/, '') + (DesignView.get() === 'description' ? '&vue=description' : ''))
				.fetch();
			return;
		}

		history.replaceState(history.state, '', location.pathname + location.search + '#'+ item.dataset.target);

	}

	/**
	 * L'entrée marquée du sommaire reste dans sa rangée : un sommaire plus haut que l'écran défile seul, et sous
	 * 992 px la rangée défile en largeur.
	 */
	static reveal() {

		const item = qs('#design-summary > .tabs-item > .tab-item.selected');

		if(item === null) {
			return;
		}

		const rail = item.parentElement;

		if(rail.scrollHeight > rail.clientHeight + 1) {
			rail.scrollTop = item.offsetTop - rail.clientHeight / 2;
		}

		// La bascule et le champ, à gauche des entrées sous 992 px, au-dessus d'elles au téléphone, où l'entrée garde
		// le retrait de la rangée
		const tools = rail.qs('.design-summary-tools');
		const beside = (tools !== null && tools.offsetTop + tools.offsetHeight > item.offsetTop);

		if(rail.scrollWidth > rail.clientWidth + 1) {
			rail.scrollLeft = item.offsetLeft - (beside ? tools.offsetWidth : parseFloat(getComputedStyle(rail).paddingLeft));
		}

	}

	/**
	 * Aucune famille ne croise la ligne : un saut l'a posée dans le blanc d'un filet, au-dessus de la
	 * première famille ou sous la dernière. La famille lue est alors la dernière commencée au-dessus
	 * de la ligne, la première en haut de page, aucune une fois la dernière finie.
	 */
	static getAbove(families) {

		const line = window.innerHeight * DesignSummary.LINE;
		const rects = families.map(family => family.getBoundingClientRect());
		const index = rects.findLastIndex(rect => rect.top <= line);

		if(index === -1) {
			return families[0];
		}

		if(index === families.length - 1 && rects[index].bottom < line) {
			return null;
		}

		return families[index];

	}

}

/**
 * La démonstration du repli (#design-vanish) : elle remet ses blocs, puis les retire comme ajax.js retire ceux
 * d'une réponse, ajaxVanish émis sur chacun dans l'ordre des instructions avant le premier retrait. Une case cachée ne
 * suffit pas ici : la copie est posée par MainJuiciness, à la place d'un nœud qui doit vraiment partir.
 */
class DesignVanish {

	static replay(button) {

		const stage = button.closest('.design-vanish-scene').qs('.design-vanish-stage');

		stage.dataset.markup ??= stage.innerHTML;
		stage.innerHTML = stage.dataset.markup;

		const nodes = Array.from(stage.qsa('[data-design-vanish]')).sort((a, b) => a.dataset.designVanish - b.dataset.designVanish);

		nodes.forEach(node => node.dispatchEvent(new CustomEvent('ajaxVanish', {bubbles: true})));
		nodes.forEach(node => node.remove());

	}

}

/**
 * La démonstration de util-sheet-beside-lg-up : une fenêtre de vente ouverte en vrai panneau, dont le bouton Panier
 * ouvre et ferme la feuille à côté, marqué btn-chosen tant qu'elle est ouverte.
 */
class DesignSheetBeside {

	static open() {

		const template = qs('#design-sheet-beside');

		Lime.Panel.render({
			id: 'panel-design-sheet-beside',
			title: template.dataset.title,
			body: template.innerHTML,
			attributes: {'data-panel-width': 'record'}
		});

	}

	static toggle(node) {

		const panel = node.closest('.panel');
		const sheet = panel.qs('.util-sheet-beside-lg-up');

		sheet.hidden = (sheet.hidden === false);
		panel.qs('[data-design-sheet-beside]').classList.toggle('btn-chosen', sheet.hidden === false);

	}

}

/**
 * La démonstration d'un en-tête de tableau collé dans un panneau : un vrai panneau, qui seul porte la hauteur de son
 * en-tête dans --mainSticky (lime.js, reboot.css).
 */
class DesignPanelSticky {

	static open() {

		const template = qs('#design-panel-sticky');

		Lime.Panel.render({
			id: 'panel-design-panel-sticky',
			title: template.dataset.title,
			body: template.innerHTML
		});

	}

}

/**
 * Les sections de chaque famille de la page des composants se chargent à l'approche de la famille, dans la vue de
 * l'adresse, la page entière pesant plus de 2 Mo. Un lien vers une section, du sommaire, d'une fiche ou d'une
 * adresse à ancre, charge d'abord la famille qui la porte.
 */
class DesignFamily {

	static observer = null;

	// La requête de chaque emplacement, pour qu'un lien qui vise une famille en cours de chargement l'attende.
	static loads = new WeakMap();

	// La dernière cible demandée : un chargement qui finit après un geste plus récent n'y défile pas.
	static aim = null;

	static start() {

		if(DesignFamily.observer !== null) {
			DesignFamily.observer.disconnect();
			DesignFamily.observer = null;
		}

		if(qs('#design-summary') === null) {
			return;
		}

		// Une adresse qui vise une section arrive avant que sa famille soit chargée : le navigateur n'a pas pu y
		// défiler. Rendue d'un coup, la page y défile, et y porte l'intertitre que la bascule a gardé.
		if(location.hash !== '') {
			DesignFamily.reach(location.hash.substring(1));
		}

		if(qs('#design-summary[data-design-deferred]') === null) {
			return;
		}

		// Une famille se charge un écran avant d'entrer dans la vue, par le bas comme par le haut : chargée sous les
		// yeux au-dessus de ce qu'on lit, elle le repousserait, le navigateur ne compensant que ce qui s'insère hors de
		// l'écran.
		DesignFamily.observer = new IntersectionObserver(entries => {
			entries
				.filter(entry => entry.isIntersecting)
				.forEach(entry => DesignFamily.load(entry.target));
		}, {rootMargin: '100% 0px 100% 0px'});

		qsa('#design-summary [data-design-family]', node => DesignFamily.observer.observe(node));

	}

	/**
	 * Défile jusqu'à la cible, puis, quand la bascule a retenu où l'on était dans sa démonstration, à cet endroit :
	 * les deux vues montrent la même démonstration sous une tête différente, et la position dans un long composant
	 * survit ainsi au changement de vue.
	 */
	static land(id) {

		const target = document.getElementById(id);
		const demoTop = sessionStorage.getItem('designDemoTop');

		sessionStorage.removeItem('designDemoTop');

		if(target === null) {
			return;
		}

		target.scrollIntoView({block: 'start'});

		const demo = target.qs(':scope > .design-demo');

		if(demoTop !== null && demo !== null) {
			window.scrollBy(0, demo.getBoundingClientRect().top - parseFloat(demoTop));
			return;
		}

		// `scrollIntoView()` ignore ce qui colle en haut de l'écran : sous 992 px le sommaire, et sinon la barre de la
		// page, couvriraient le titre de la cible.
		const covered = DesignFamily.getCovered() - target.getBoundingClientRect().top;

		if(covered > 0) {
			window.scrollBy(0, - covered);
		}

	}

	/**
	 * Le bas de ce qui colle en haut de l'écran, au-dessus duquel un titre ne se lit pas.
	 */
	static getCovered() {

		const sticky = DesignFamily.getSticky();
		const rail = qs('#design-summary .design-summary-rail');

		if(rail === null || window.matchMedia('(min-width: 992px)').matches) {
			return sticky;
		}

		return Math.max(sticky, rail.getBoundingClientRect().bottom) + 8;

	}

	/**
	 * Le bas de ce que la page colle en haut de l'écran, lu sur le sommaire : une tête fixe (`util-masthead-sticky`)
	 * l'augmente sous elle.
	 */
	static getSticky() {
		return parseFloat(getComputedStyle(qs('#design-summary')).getPropertyValue('--mainSticky')) || 0;
	}

	/**
	 * Un emplacement qui ne porte que le lien des lecteurs sans script n'est pas encore chargé.
	 */
	static isLoaded(node) {
		return Array.from(node.children).some(child => child.tagName !== 'NOSCRIPT');
	}

	static load(node) {

		// Une page rendue d'un coup n'a rien à charger
		if(DesignFamily.isLoaded(node) && DesignFamily.loads.has(node) === false) {
			return Promise.resolve();
		}

		if(DesignFamily.loads.has(node) === false) {

			DesignFamily.observer?.unobserve(node);

			const load = new Ajax.Query()
				.url(node.dataset.designUrl)
				.method('get')
				.fetch()
				.then(() => {
					DesignFamily.wakeup(node);
					DesignFind.filter();
				}, () => {
					// L'approche suivante la redemande.
					DesignFamily.loads.delete(node);
					DesignFamily.observer?.observe(node);
				});

			DesignFamily.loads.set(node, load);

		}

		return DesignFamily.loads.get(node);

	}

	/**
	 * Défile jusqu'à une famille ou une section, après avoir chargé la famille qui la porte. Rend false quand la
	 * page n'a ni la cible ni sa famille.
	 */
	static reach(id) {

		DesignFamily.aim = id;

		const key = id.replace(/^design-/, '');
		const slot = Array.from(qsa('[data-design-sections]')).find(node => node.dataset.designSections.split(' ').includes(key)) ?? document.getElementById(id)?.qs('[data-design-sections]');

		if(slot === undefined || slot === null) {

			// Une ancre lue telle quelle dans l'adresse n'est pas toujours un sélecteur : l'identifiant se cherche tel quel.
			const target = document.getElementById(id);

			if(target === null) {
				return false;
			}

			target.closest('.design-family.util-fold')?.classList.add('util-fold-open');
			DesignFamily.land(id);
			return true;

		}

		// Une famille que l'Aperçu replie s'ouvre pour montrer la cible
		slot.closest('.design-family.util-fold')?.classList.add('util-fold-open');

		// La famille de la cible, et celle d'avant, dont l'emplacement touche la tête de la cible : chargée après le
		// saut, elle s'insérerait sous les yeux et repousserait la cible.
		const previous = slot.closest('.design-family').previousElementSibling?.previousElementSibling?.qs('[data-design-sections]') ?? null;

		Promise.all([DesignFamily.load(slot), previous === null ? null : DesignFamily.load(previous)])
			.then(() => {
				if(DesignFamily.aim === id) {
					DesignFamily.land(id);
				}
			});

		return true;

	}

	/**
	 * Ce que `navigation.wakeup` démarre sur un écran neuf et que les `onrender` des sections chargées ne font pas.
	 * L'événement lui-même ne se relance pas : il réveillerait les écouteurs de tous les paquets chargés depuis
	 * l'arrivée sur le site, et fermerait la feuille de démonstration ouverte. Une classe dont aucune démonstration
	 * chargée n'a demandé le script n'existe pas encore.
	 */
	static wakeup(node) {

		if(typeof MainStickyColumn !== 'undefined') {
			MainStickyColumn.start();
		}

		if(typeof MainListInline !== 'undefined') {
			MainListInline.start();
		}

		if(typeof MainTableRow !== 'undefined') {
			MainTableRow.detect();
		}

		if(typeof MainListSwipe !== 'undefined') {
			MainListSwipe.wakeup();
		}

		if(typeof UtilOmnibox !== 'undefined') {
			UtilOmnibox.countFilters();
		}

		if(typeof DesignPdf !== 'undefined') {
			DesignPdf.watchAll();
		}

		DesignView.keepLinks(node);

		if(typeof MainShareRange !== 'undefined') {
			node.qsa('.util-share-range-track > input[type="range"]', range => MainShareRange.draw(range));
		}

	}

}

/**
 * Le champ « Trouver un composant » filtre la page à la frappe : une section répond quand chaque mot tapé se lit dans
 * son texte (`FinderLib::getSearch()`), accents et casse mis de côté. Les familles qui n'ont aucune section qui
 * réponde quittent la page et le sommaire, celles qui en ont une se chargent.
 */
class DesignFind {

	static texts = null;

	static normalize(text) {
		return text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
	}

	static getField() {
		return qs('#design-summary .design-summary-find');
	}

	static filter() {

		const field = DesignFind.getField();

		if(field === null) {
			return;
		}

		DesignFind.texts ??= Object.entries(JSON.parse(field.dataset.search)).map(([key, [family, text, label]]) => [key, family, DesignFind.normalize(text), label]);

		const words = DesignFind.normalize(field.qs('input').value).split(/\s+/).filter(word => word !== '');
		const summary = qs('#design-summary');
		const hits = (words.length === 0) ? null : DesignFind.texts.filter(([, , text]) => words.every(word => text.includes(word)));
		const families = (hits === null) ? null : new Set(hits.map(([, family]) => family));

		// Une entrée qui n'est pas une section est un intertitre : c'est la section qui le porte qui répond.
		const sections = (hits === null) ? null : new Set(hits.map(([key]) => document.getElementById('design-'+ key)?.closest('section[id^="design-"]')?.id ?? 'design-'+ key));

		let here = 0;

		summary.qsa(':scope > .tab-panel > hr', rule => rule.classList.toggle('design-summary-out', hits !== null));

		summary.qsa(':scope > .tab-panel > .design-family', family => {

			const slot = family.qs('[data-design-sections]');
			const hit = (families === null) || families.has(family.id);

			if(hit && families !== null) {
				here++;
			}

			family.hidden = (hit === false);
			// Une famille que l'Aperçu replie porte sa tête et ses sections dans son pli
			family.qsa(':scope > :not(.design-family-title, .design-family-sections, .util-fold-content), :scope > .util-fold-content > :not(.design-family-sections)', node => node.classList.toggle('design-summary-out', hits !== null));
			summary.qs(':scope > .tabs-item > .tab-item[data-family="'+ family.id +'"]')?.classList.toggle('design-summary-out', hit === false);

			// Ce que la recherche ouvre, la recherche effacée le referme
			if(family.classList.contains('util-fold')) {
				if(hit && families !== null && family.classList.contains('util-fold-open') === false) {
					family.classList.add('util-fold-open');
					family.dataset.designFindOpened = '';
				} else if(families === null && family.dataset.designFindOpened !== undefined) {
					family.classList.remove('util-fold-open');
					delete family.dataset.designFindOpened;
				}
			}

			if(hit && families !== null && slot !== null && DesignFamily.isLoaded(slot) === false) {
				DesignFamily.load(slot);
			}

			slot?.qsa(':scope > section[id^="design-"]', section => section.hidden = (sections !== null && sections.has(section.id) === false));

		});

		// Une famille d'une autre page se trouve par le lien du sommaire qui y mène.
		summary.qsa(':scope > .tabs-item > .tab-item[data-page-family]', item => item.classList.toggle('design-summary-out', families !== null && families.has(item.dataset.pageFamily) === false));

		DesignFind.list(summary, hits, words);

		summary.qs('.design-summary-none').hidden = (families === null || families.size > 0);
		summary.qs('.design-summary-elsewhere').hidden = (families === null || families.size === 0 || here > 0);

	}

	/**
	 * Le sommaire nomme sous chaque famille de la page les composants trouvés, qui mènent chacun à sa section. Le
	 * texte d'une section commence par son composant, ses fonctions et ses besoins : celle qui y porte la recherche
	 * plus tôt passe devant, et sa famille avec elle. « tableau » mène ainsi d'abord aux tableaux, puis à ce qui en
	 * parle.
	 */
	static list(summary, hits, words) {

		summary.qsa(':scope > .tabs-item > .design-summary-hit', item => item.remove());
		summary.qsa(':scope > .tabs-item > .tab-item', item => item.style.removeProperty('order'));

		if(hits === null) {
			DesignFind.count(summary);
			return;
		}

		const rank = ([, , text, label]) => DesignFind.normalize(label).includes(words.join(' ')) ? -1 : Math.max(...words.map(word => text.indexOf(word)));
		const sorted = hits.map(hit => [hit, rank(hit)]).sort((a, b) => a[1] - b[1]).map(([hit]) => hit);

		// Le rail ordonne ses entrées : la bascule et le champ restent devant, à 0, les familles suivent dans l'ordre
		// de leur meilleur résultat, et celles qui n'en ont aucun ferment la liste.
		const familiesRanked = [...new Set(sorted.map(([, family]) => family))];

		summary.qsa(':scope > .tabs-item > .tab-item', item => {
			const position = familiesRanked.indexOf(item.dataset.family);
			item.style.order = String(position === -1 ? familiesRanked.length + 1 : position + 1);
		});

		const seen = new Set();

		sorted.forEach(([key, familyKey, , label]) => {

			const item = summary.qs(':scope > .tabs-item > .tab-item[data-family="'+ familyKey +'"]');
			const section = document.getElementById('design-'+ key)?.closest('section[id^="design-"]')?.id ?? 'design-'+ key;

			if(item === null || seen.has(section)) {
				return;
			}

			seen.add(section);

			// Une entrée qui mène à une section d'un autre nom, celle d'un intertitre ou d'une règle, nomme aussi la section.
			const heading = document.getElementById(section)?.qs('h2, h3')?.textContent.trim();

			const link = document.createElement('a');
			link.className = 'tab-item design-summary-hit';
			link.href = location.pathname + location.search + '#'+ section;
			link.dataset.target = section;
			link.dataset.ajaxNavigation = 'never';
			link.style.order = item.style.order;
			link.textContent = (heading === undefined || DesignFind.normalize(heading).includes(DesignFind.normalize(label))) ? label : label +' · '+ heading;
			link.setAttribute('onclick', 'DesignSummary.go(this); return false;');

			// Après la famille et les composants déjà nommés sous elle
			let after = item;

			while(after.nextElementSibling?.classList.contains('design-summary-hit')) {
				after = after.nextElementSibling;
			}

			after.after(link);

		});

		DesignFind.count(summary);

	}

	/**
	 * Le nombre d'entrées du sommaire, composants trouvés compris, que la ligne de la bascule et du champ couvre au
	 * téléphone (design.css).
	 */
	static count(summary) {

		const rail = summary.qs(':scope > .tabs-item');

		if(rail !== null) {
			rail.style.setProperty('--design-summary-entries', String(rail.querySelectorAll(':scope > .tab-item').length));
		}

	}

	/**
	 * Une recherche neuve se lit depuis le premier résultat. Effacée, elle rend la page autour de ce qu'on a choisi,
	 * que l'adresse garde.
	 */
	static follow() {

		if(DesignFind.getField().qs('input').value.trim() === '') {
			if(location.hash !== '') {
				DesignFamily.reach(location.hash.substring(1));
			}
			return;
		}

		DesignFind.top();

	}

	/**
	 * La page remonte en tête du sommaire si on l'a dépassée.
	 */
	static top() {

		const summary = qs('#design-summary');
		const top = summary.getBoundingClientRect().top - DesignFamily.getSticky();

		if(top < 0) {
			window.scrollBy(0, top);
		}

	}

	/**
	 * La recherche que la bascule a gardée, reprise dans l'autre vue.
	 */
	static restore() {

		const value = sessionStorage.getItem('designFind');
		const field = DesignFind.getField();

		sessionStorage.removeItem('designFind');

		if(value === null || field === null) {
			return;
		}

		field.qs('input').value = value;
		DesignFind.filter();

	}

}

/**
 * La bascule entre l'Aperçu et la Description (`NavigationUi::getViewSwitch()`) charge la page dans l'autre vue, sur
 * ce qu'on lit, la recherche en cours gardée.
 */
class DesignView {

	static get() {
		return qs('#design-summary input[name="design-view"]:checked')?.value ?? null;
	}

	static change(input) {

		const url = new URL(input.dataset.url, location.href);

		// La page entière d'un coup reste entière
		if(new URLSearchParams(location.search).has('tout')) {
			url.searchParams.set('tout', '');
		}

		// Sous le haut de la page, l'autre vue s'ouvre sur la section qu'on lit, la première dont le bas passe sous la
		// tête collée, et à l'endroit de sa démonstration qu'on lisait.
		if(window.scrollY > 200) {

			const reading = Array.from(qsa('#design-summary section[id^="design-"]')).find(section => section.offsetParent !== null && section.getBoundingClientRect().bottom > DesignFamily.getCovered());

			if(reading !== undefined) {

				const demo = reading.qs(':scope > .design-demo');

				if(demo !== null && demo.getBoundingClientRect().top < 0) {
					sessionStorage.setItem('designDemoTop', String(demo.getBoundingClientRect().top));
				}

				url.hash = reading.id;

			}

		}

		const find = DesignFind.getField()?.qs('input').value ?? '';

		if(find !== '') {
			sessionStorage.setItem('designFind', find);
		}

		new Ajax.Navigation()
			.url(url.href)
			.fetch();

	}

	/**
	 * En Description, un renvoi vers une autre page du design system y garde la Description.
	 */
	static keepLinks(root) {

		if(DesignView.get() !== 'description') {
			return;
		}

		root.qsa('a[href*="#design-"]', link => {

			const url = new URL(link.getAttribute('href'), location.href);

			if(url.origin === location.origin && url.pathname !== location.pathname && url.searchParams.has('vue') === false && url.searchParams.has('agents') === false) {
				url.searchParams.set('vue', 'description');
				link.setAttribute('href', url.href);
			}

		});

	}

}

document.addEventListener('navigation.wakeup', () => DesignSummary.start());
document.addEventListener('navigation.wakeup', () => DesignFind.texts = null);
document.addEventListener('navigation.wakeup', () => DesignFind.restore());
document.addEventListener('navigation.wakeup', () => DesignFamily.start());
document.addEventListener('navigation.wakeup', () => DesignSummary.reveal());
document.addEventListener('navigation.wakeup', () => {
	const panel = qs('#design-summary > .tab-panel');
	if(panel !== null) {
		DesignView.keepLinks(panel);
	}
});
document.delegateEventListener('input', '#design-summary .design-summary-find input', () => {
	DesignFind.filter();
	DesignFind.follow();
});
// Une recherche suit le lien vers une autre page du design system, qui la reprend au réveil, mais pas celui qu'on
// ouvre dans un autre onglet : l'onglet d'origine la reprendrait à sa page suivante.
document.delegateEventListener('click', '#design-summary > .tabs-item > .tab-item[data-page-family]', e => {
	if(e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) {
		return;
	}
	const find = DesignFind.getField()?.qs('input').value ?? '';
	if(find !== '') {
		sessionStorage.setItem('designFind', find);
	}
});
document.delegateEventListener('change', 'input[name="design-view"]', function() {
	DesignView.change(this);
});

// Les liens des démonstrations n'ont pas de destination, et leur ancre partirait ailleurs : le gabarit
// pose `<base href>` sur l'hôte, où « # » mène à l'accueil, et un changement d'ancre recharge la page.
document.delegateEventListener('click', '#design-summary a[href^="#"]', e => e.preventDefault());

/**
 * La démonstration du pavé de saisie (`main\KeypadUi`) : la saisie du socle, sur les deux pavés de la page. OK et la
 * touche de la quatrième colonne n'y font rien, ce que fait la seconde étant au package (`pressSide()`).
 */
class DesignKeypad extends MainKeypad {

	static init(keypad) {

		this.listen(keypad);
		this.listenSheet(keypad);

		if(document.body.dataset.touch === 'yes') {
			keypad.qsa('.util-keypad-fields input', node => node.inputMode = 'none');
		}

	}

	// Le pavé de la case qui a le focus, où les touches écrivent : la page en montre deux
	static getCurrent() {
		return document.activeElement?.closest('.util-keypad') ?? null;
	}

}

/**
 * La démonstration de la feuille de modification rapide (`main\QuickSheetUi`) : la valeur touchée pose dans la page la
 * feuille de son modèle, qui s'ouvre à son rendu. OK la referme après la question de `quickConfirm`, sans rien envoyer.
 */
class DesignQuickSheet extends MainQuickSheet {

	static show(link) {
		document.body.renderAdjacentHTML('beforeend', qs('#'+ link.dataset.designQuickSheet).innerHTML);
	}

	static submit(e) {

		super.submit(e);

		if(e.defaultPrevented === false) {
			e.preventDefault();
			e.stopImmediatePropagation();
			this.close();
		}

	}

}

document.delegateEventListener('click', '[data-design-quick-sheet]', function() {
	DesignQuickSheet.show(this);
});

/**
 * La démonstration d'une liste rangée à la poignée (`\main\SortUi`) : le geste et les numéros du socle,
 * sans envoi, puisque la page n'a pas de route d'écriture.
 */
class DesignSort {

	static start(list) {
		MainSort.create(list, '[data-sort-id]', {
			onEnd: () => MainSort.renumber(list)
		});
	}

}
