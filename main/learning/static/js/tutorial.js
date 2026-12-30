/**
 * Le sommaire des tutoriels et de l'aide (`TutorialUi`), dont les modules se replient au téléphone.
 *
 * La FAQ, la flèche d'un article et le retour d'une leçon qui mène à ce sommaire (`LessonUi::getBack()`)
 * désignent un module par l'ancre `#module-{id}`, qu'il porte déjà : il arrive déplié. Une ancre qui ne désigne
 * aucun module du sommaire ne fait rien.
 *
 * « Précédent » et « Suivant » rendent les modules qu'on a laissés dépliés, à la hauteur quittée. Après un
 * panneau fermé par sa croix, la page peut revenir à ses modules et à sa hauteur d'avant lui, avec le dernier
 * déplié en plus. Après un rechargement, seul le dernier déplié se rouvre, s'il l'était encore.
 */
document.addEventListener('navigation.wakeup', () => LearningTutorial.restore());

// Hors capture : l'état du module se lit après le `onclick` du chevron, qui le bascule (`\main\DesignUi::getDeckToggle()`)
document.delegateEventListener('click', '.presentation-tutorial-module > .util-deck-head > .util-deck-chevron', function() {
	LearningTutorial.remember(this.closest('.presentation-tutorial-module'));
}, {capture: false});

class LearningTutorial {

	// Les modules dépliés de chaque entrée de l'historique, sous l'horodatage où `Lime.History.scrolls` garde son défilement
	static unfolded = {};

	static restore() {

		const modules = LearningTutorial.unfolded[Lime.History.currentTimestamp];
		let unlisted = null;

		if(modules !== undefined) {
			modules.forEach(id => qs('#'+ id, module => module.classList.add('util-deck-open')));
		}

		// Un module replié retire son ancre : elle désigne donc toujours un module déplié, que la liste le porte ou non
		if(/^#module-\d+$/.test(location.hash)) {
			qs('.presentation-tutorial-module:not(.util-deck-open)'+ location.hash, module => {
				module.classList.add('util-deck-open');
				LearningTutorial.keep();
				unlisted = module;
			});
		}

		if(unlisted !== null) {
			// Arrivée par un lien, ou liste d'avant un panneau ou d'une autre page, dont la hauteur gardée ne vaut pas mieux
			unlisted.scrollIntoView();
		} else if(modules !== undefined) {
			// Le cadriciel a déjà rendu le défilement, mais sur la page repliée, plus courte, que ces modules viennent d'allonger
			Lime.History.restoreScroll(Lime.History.currentTimestamp);
		}

	}

	static keep() {
		LearningTutorial.unfolded[Lime.History.currentTimestamp] = [...document.querySelectorAll('.presentation-tutorial-module.util-deck-open')].map(module => module.id);
	}

	/*
	 * Un module replié ne quitte l'adresse que s'il y était.
	 */
	static remember(module) {

		LearningTutorial.keep();

		const address = location.pathname + location.search;

		if(module.classList.contains('util-deck-open')) {
			Lime.History.replaceState(address +'#'+ module.id);
		} else if(location.hash === '#'+ module.id) {
			Lime.History.replaceState(address);
		}

	}

}
