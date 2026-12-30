/**
 * La hauteur d'une tête fixe (`util-masthead-sticky`, component.css), posée sur son conteneur : ce qui colle sous
 * elle s'y place. Elle change quand le titre passe à la ligne, à chaque largeur.
 */
class MainMastheadSticky {

	static observer = new ResizeObserver(entries => entries.forEach(entry => {

		const main = entry.target.parentElement;

		if(main === null) {
			return;
		}

		// La taille vient de l'observateur au pixel près, sans relire la mise en page
		const height = entry.borderBoxSize[0].blockSize +'px';

		if(main.style.getPropertyValue('--util-masthead-sticky-height') !== height) {
			main.style.setProperty('--util-masthead-sticky-height', height);
		}

	}));

	static start() {
		qsa('main > .util-masthead.util-masthead-sticky', masthead => MainMastheadSticky.observer.observe(masthead));
	}

}

document.addEventListener('navigation.wakeup', () => MainMastheadSticky.start());
