class MapScenePublic {

	/**
	 * La carte de la page publique, posée sur la scène à la place de celle des calques et de la fiche d'une planche : elles
	 * couvrent le même coin.
	 */
	static toggle(button) {

		const container = button.firstParent('#map-scene');
		const card = container.qs('[data-scene-share-card]');
		const open = card.classList.toggle('hide') === false;

		button.classList.toggle('btn-selected', open);

		if(open === false) {
			return;
		}

		const layers = container.qs('[data-scene-layers]');
		const sheet = container.qs('[data-scene-sheet]');

		if(sheet.classList.contains('hide') === false) {
			sheet.qs('[data-scene-sheet-close]').click();
		}

		if(container.qs('[data-scene-layers-card]').classList.contains('hide') === false) {
			layers.click();
		}

		// Une fois l'autre carte fermée : ouverte, elle la pousserait plus bas
		MapSceneLayer.reveal(card);

		// La carte se relit au clic : l'interrupteur la remplace (`configuration.v.php`) pendant qu'elle est ouverte
		layers.addEventListener('click', () => MapScenePublic.close(container), { once: true });

	}

	static close(container) {

		container.qs('[data-scene-share-card]').classList.add('hide');
		container.qs('[data-scene-share]').classList.remove('btn-selected');

	}

	/**
	 * La carte des calques du visiteur (`ScenePublicUi::getLayers()`), ouverte et fermée par son bouton.
	 */
	static layers(button) {

		const card = button.firstParent('#map-scene').qs('[data-scene-public-layers-card]');
		const open = card.classList.toggle('hide') === false;

		button.classList.toggle('btn-selected', open);

	}

	/**
	 * Au téléphone, le partage du système ; ailleurs, le lien copié. Un partage refermé sans choix rejette sa promesse, ce qui
	 * n'est pas une erreur.
	 */
	static share(button) {

		if(matchMedia('(pointer: coarse)').matches && navigator.share !== undefined) {
			navigator.share({ title: button.dataset.title, url: button.dataset.url }).catch(() => {});
			return;
		}

		MapScenePublic.copy(button);

	}

	/**
	 * Le lien copié, et la pastille du design system qui le dit, depuis la page publique comme depuis la carte Partager du plan.
	 */
	static copy(button) {

		navigator.clipboard.writeText(button.dataset.url).then(() => Lime.Alert.showToast({ message: button.dataset.copied }));

	}

}
