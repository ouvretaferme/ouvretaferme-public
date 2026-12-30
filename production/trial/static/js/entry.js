/**
 * La saisie d'un participant : chaque champ d'une carte s'enregistre à son changement, sans attendre
 * « Sauvegarder ». Un texte s'enregistre quand on le quitte, pas à chaque touche.
 *
 * Une carte n'a qu'un enregistrement en vol : `Ajax.Query` verrouille son formulaire jusqu'à la
 * réponse et refuse un second envoi. Un changement arrivé entre-temps attend la réponse, puis la carte
 * repart une fois avec tout ce qu'elle porte alors.
 *
 * « Sauvegarder » prend le même chemin, le clic suivant souvent le champ qu'on quitte. Un champ quitté
 * s'enregistre sans rien dire, le bouton demande que le serveur réponde que c'est fait (`submitted`).
 * Un échec se dit dans les deux cas : sans bouton cliqué, la personne croirait sa valeur enregistrée.
 */
class TrialEntry {

	static saving = new WeakSet();

	// Par carte qui attend, si le bouton a été cliqué entre-temps : un champ quitté après lui ne le fait pas oublier.
	static pending = new WeakMap();

	static submit(form) {
		TrialEntry.save(form, true);
	}

	static save(form, submitted = false) {

		if(TrialEntry.saving.has(form)) {
			TrialEntry.pending.set(form, submitted || TrialEntry.pending.get(form) === true);
			return;
		}

		TrialEntry.saving.add(form);

		const done = () => {

			TrialEntry.saving.delete(form);

			if(TrialEntry.pending.has(form)) {

				const submittedPending = TrialEntry.pending.get(form);

				TrialEntry.pending.delete(form);
				TrialEntry.save(form, submittedPending);

			}

		};

		const body = new FormData(form);

		if(submitted) {
			body.append('submitted', '1');
		}

		new Ajax.Query(form)
			.url(form.dataset.url)
			.body(body)
			.showFailure()
			.fetch()
			.then(done, done);

	}

}

document.delegateEventListener('change', 'form.trial-entry-form', function(e) {

	if(e.target.matches('input, textarea, select') === false) {
		return;
	}

	TrialEntry.save(this);

});

/**
 * Des photos glissées sur la tuile « Ajouter » d'une case (`PhotoUi::getGallery()`), à la saisie comme
 * à la correction. Chaque fichier passe par son propre panneau, l'un après l'autre : le champ photo
 * n'en reçoit qu'un (`ImageStorage.upload()`), et l'utilisateur garde la légende et la date de
 * chacun. Le format se contrôle à l'envoi, dans le panneau, comme pour un fichier choisi.
 *
 * Les fichiers qui restent voyagent sur le panneau ouvert : le fermer sans enregistrer les abandonne.
 * Une photo enregistrée, la réponse appelle `next()` avant de fermer le panneau (`photo.v.php`), et le
 * suivant s'ouvre sur la tuile de la galerie rendue de nouveau, une fois le premier retiré.
 */
class TrialPhotoDrop {

	static drop(tile, files) {

		const kept = files.slice(0, parseInt(tile.dataset.remaining));

		TrialPhotoDrop.surplus(tile.dataset, files.length - kept.length);
		TrialPhotoDrop.open(tile, kept);

	}

	static surplus(messages, count) {

		if(count > 0) {
			Lime.Alert.showStaticError((count > 1 ? messages.surplusMany : messages.surplusOne).replace('%', count));
		}

	}

	static open(tile, files) {

		if(files.length === 0) {
			return;
		}

		const messages = {surplusOne: tile.dataset.surplusOne, surplusMany: tile.dataset.surplusMany};

		new Ajax.Navigation(tile)
			.url(tile.getAttribute('href'))
			.fetch()
			.then(json => {

				const panel = (json.__panel === undefined) ? null : document.getElementById(json.__panel);
				const input = panel?.qs('.media-image-upload input[type="file"]:not([capture])') ?? null;

				if(input === null) {
					return;
				}

				panel.trialPhotoQueue = {files: files.slice(1), messages: messages};

				const transfer = new DataTransfer();
				transfer.items.add(files[0]);

				input.files = transfer.files;
				input.dispatchEvent(new Event('change', {bubbles: true}));

			});

	}

	static next(galleryId) {

		const panel = qs('#panel-trial-photo-create');
		const queue = panel?.trialPhotoQueue;

		if(queue === undefined || queue.files.length === 0) {
			return;
		}

		panel.addEventListener('panelAfterClose', () => {

			const tile = qs('#'+ galleryId +' .util-previews-add');

			if(tile === null) {
				TrialPhotoDrop.surplus(queue.messages, queue.files.length);
				return;
			}

			TrialPhotoDrop.drop(tile, queue.files);

		}, {once: true});

	}

}

// Bornés aux galeries de l'essai : le script reste chargé après l'écran, et la tuile est un composant commun.
document.delegateEventListener('dragover', '[id^="trial-photos-"] > .util-previews-add', function(e) {

	if(e.dataTransfer.types.includes('Files')) {
		MainDrop.over(e, this);
	}

});

document.delegateEventListener('dragleave', '[id^="trial-photos-"] > .util-previews-add', function(e) {

	if(
		this.classList.contains('util-drop-over') &&
		this.contains(e.relatedTarget) === false
	) {
		MainDrop.leave(this);
	}

});

document.delegateEventListener('drop', '[id^="trial-photos-"] > .util-previews-add', function(e) {

	if(e.dataTransfer.files.length === 0) {
		return;
	}

	e.preventDefault();
	MainDrop.leave(this);

	TrialPhotoDrop.drop(this, Array.from(e.dataTransfer.files));

});
