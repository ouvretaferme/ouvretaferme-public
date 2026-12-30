/*
 * Le sommaire d'une page de lecture longue, posé dans une colonne de côté (`util-layout-aside-side`) : ses
 * liens `a[data-target]` nomment chacun l'`id` d'une section de la page. Il marque `is-selected` la section
 * qu'on lit, celle qui croise une ligne de lecture posée sous la barre collée en haut. Un lien cliqué marque sa
 * section jusqu'à ce que le lecteur défile lui-même : en bas de page, une section courte n'atteint pas la ligne.
 *
 * Ses liens font défiler sans recharger la page, et posent l'ancre dans l'adresse pour qu'elle se copie. Une ancre
 * seule partirait vers l'accueil par le `<base href>` des pages, et la navigation ajax, que le lien écarte
 * (`data-ajax-navigation="never"`), referait la page entière pour la même adresse.
 *
 * Il sert l'article d'aide (`\learning\HelpArticleUi::getArticle()`), les règles de la communauté, et dans
 * Construire les règles de contribution et la documentation du code source.
 * Un seul sommaire vit par page : `start()` défait l'observateur du précédent, qu'une navigation ajax a
 * remplacé.
 */
class MainSummary {

	static observer = null;
	static links = [];
	static sections = [];
	static read = new Set();

	// La section du lien cliqué, et si le lecteur a fait depuis un geste qui peut défiler.
	static chosen = null;
	static released = false;

	// La ligne de lecture, en part de la hauteur de l'écran depuis son haut.
	static LINE = 0.2;

	static start(side) {

		if(MainSummary.observer !== null) {
			MainSummary.observer.disconnect();
			MainSummary.observer = null;
		}

		MainSummary.links = Array.from(side.qsa('a[data-target]'));
		MainSummary.sections = MainSummary.links.map(link => document.getElementById(link.dataset.target)).filter(section => section !== null);
		MainSummary.read = new Set();
		MainSummary.chosen = null;

		MainSummary.observer = new IntersectionObserver(entries => {

			entries.forEach(entry => entry.isIntersecting ? MainSummary.read.add(entry.target) : MainSummary.read.delete(entry.target));

			MainSummary.select();

		}, {rootMargin: `-${MainSummary.LINE * 100}% 0px -${99 - MainSummary.LINE * 100}% 0px`});

		MainSummary.sections.forEach(section => MainSummary.observer.observe(section));

	}

	static select() {

		const current = MainSummary.chosen ?? MainSummary.getAnchored(MainSummary.sections) ?? MainSummary.sections.find(section => MainSummary.read.has(section)) ?? MainSummary.getAbove(MainSummary.sections);

		MainSummary.links.forEach(link => link.classList.toggle('is-selected', link.dataset.target === current?.id));

	}

	static go(event, link) {

		const section = document.getElementById(link.dataset.target);

		if(section === null) {
			return;
		}

		event.preventDefault();

		MainSummary.chosen = section;
		MainSummary.released = false;
		MainSummary.select();

		// `replaceState()` ne lève pas de `popstate`, auquel `Lime.History` répond en rechargeant la page.
		Lime.History.replaceState(location.pathname + location.search +'#'+ section.id);

		section.scrollIntoView({behavior: 'smooth', block: 'start'});

	}

	// `go()` efface le geste du clic : le défilement qu'il lance garde la section.
	static scroll() {

		if(MainSummary.chosen !== null && MainSummary.released === false) {
			return;
		}

		MainSummary.chosen = null;
		MainSummary.select();

	}

	/**
	 * En bas de page, la section que nomme l'adresse, quand elle se voit sans avoir atteint la ligne.
	 */
	static getAnchored(sections) {

		if(window.innerHeight + window.scrollY < document.documentElement.scrollHeight - 1) {
			return null;
		}

		const section = sections.find(section => '#'+ section.id === location.hash);

		if(section === undefined) {
			return null;
		}

		const top = section.getBoundingClientRect().top;

		return (top > window.innerHeight * MainSummary.LINE && top < window.innerHeight) ? section : null;

	}

	/**
	 * Aucune section ne croise la ligne : la dernière commencée au-dessus d'elle, la première en haut de page.
	 */
	static getAbove(sections) {

		const line = window.innerHeight * MainSummary.LINE;
		const index = sections.map(section => section.getBoundingClientRect()).findLastIndex(rect => rect.top <= line);

		return sections[Math.max(index, 0)] ?? null;

	}

}

['wheel', 'touchmove', 'keydown', 'pointerdown'].forEach(type => window.addEventListener(type, () => MainSummary.released = true, {capture: true, passive: true}));

window.addEventListener('scroll', () => MainSummary.scroll(), {passive: true});
