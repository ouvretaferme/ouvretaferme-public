/*
 * La réserve d'une barre fixée au bas de la fenêtre (`util-basket-bar-fixed`) : le pied de page garde sous lui la
 * hauteur de la barre, pour que la fin de la page ne passe pas dessous. La barre appelle `MainBasketBar.fix(this)` à
 * son rendu ; la hauteur est écrite sur le pied seul, à chaque changement de taille de la barre, et non sur la racine,
 * dont chaque nœud de la page hériterait. Aucun calcul ne se fait au défilement.
 *
 * Le pied reste d'un écran à l'autre en navigation ajax : la barre retirée de la page, ou qui perd
 * `util-basket-bar-fixed`, lui retire sa réserve.
 */
class MainBasketBar {

	static observer = null;
	static holder = null;

	static fix(bar) {

		this.observer?.disconnect();

		this.observer = new ResizeObserver(entries => {

			const footer = qs('body > footer');

			if(footer === null) {
				return;
			}

			if(bar.isConnected === false || bar.classList.contains('util-basket-bar-fixed') === false) {
				this.release(footer);
				return;
			}

			footer.classList.add('util-basket-bar-reserve');
			footer.style.setProperty('--util-basket-bar-height', Math.ceil(entries[0].borderBoxSize[0].blockSize)+'px');

		});

		this.observer.observe(bar);

	}

	/**
	 * La réserve d'une barre collée sous un formulaire : un champ que le clavier amène à l'écran s'arrête au-dessus d'elle,
	 * et de la barre des univers qu'elle a sous elle au téléphone, au lieu de rester dessous. La barre appelle
	 * `MainBasketBar.hold(this)` à son rendu. La réserve est un `scroll-padding`, dont aucun nœud de la page n'hérite.
	 */
	static hold(bar) {

		const root = document.documentElement;

		this.holder?.disconnect();

		this.holder = new ResizeObserver(() => {

			const height = bar.offsetHeight;

			// Retirée de la page, ou effacée au bureau par `util-basket-bar-sm-down`
			if(height === 0) {
				root.style.removeProperty('scroll-padding-bottom');
				return;
			}

			root.style.setProperty('scroll-padding-bottom', 'calc('+Math.ceil(height + parseFloat(getComputedStyle(bar).bottom))+'px + var(--space-md))');

		});

		this.holder.observe(bar);

	}

	/**
	 * Ce que la barre compte : chaque `[data-count]` y nomme un des nombres reçus et porte ses deux textes, `data-singular` et
	 * `data-plural`, où `{value}` est la place du nombre. L'écran calcule ses nombres et rappelle la méthode à chaque changement.
	 */
	static count(bar, numbers) {

		bar.qsa('[data-count]', node => {

			const number = numbers[node.dataset.count];

			node.textContent = (number > 1 ? node.dataset.plural : node.dataset.singular).replace('{value}', number);

		});

	}

	static release(footer) {

		this.observer?.disconnect();
		this.observer = null;

		footer.classList.remove('util-basket-bar-reserve');
		footer.style.removeProperty('--util-basket-bar-height');

	}

}
