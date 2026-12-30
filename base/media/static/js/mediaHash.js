/**
 * Un type de média sans champ d'élément (`MediaUi::getHashCamera()`). L'envoi rend un hash, posé dans
 * le champ caché du cadre : c'est le formulaire hôte qui l'enregistre, et un panneau fermé sans
 * l'enregistrer n'écrit rien. Le média orphelin part au nettoyage de nuit.
 *
 * Un type s'y range par une sous-classe qui ne porte que son nom (`maintenanceDone.js`).
 *
 * Le menu du cadre est porté sous `body` tant qu'il est ouvert (`Lime.Dropdown`) : une entrée retrouve son cadre par
 * le bouton du menu, et le cadre ses entrées par le même bouton.
 */
class MediaHash extends Media {

	onUploaded(context, id, data) {

		// `context` est le champ de fichier du menu : son cadre est le premier parent qui porte le type
		const camera = context.firstParent('.media-image-upload[data-type="' + this.type + '"]');

		if(camera === null) {
			return;
		}

		MediaHash.fill(camera, data.media.hash, data.media.urls.m);

	};

	static fill(camera, hash, url) {

		camera.qs('input[type="hidden"]').value = hash ?? '';
		camera.qs('.media-image-content').style.backgroundImage = (url === null) ? '' : 'url(' + url + ')';

		camera.classList.toggle('media-image-yes', hash !== null);
		camera.classList.toggle('media-image-no', hash === null);
		camera.classList.toggle('media-image-upload-empty', hash === null);

		const list = Lime.Dropdown.getListFromButton(camera.qs('.media-image-dropdown'));
		list.qsa('[data-action="media-hash-remove"], .dropdown-divider', node => node.classList.toggle('hide', hash === null));

	};

	static remove(item) {
		this.fill(item.closest('.dropdown-list').button.firstParent('.media-image-upload[data-type]'), null, null);
	};

}

document.delegateEventListener('click', 'a[data-action="media-hash-remove"]', function(e) {

	e.preventDefault();

	MediaHash.remove(this);

});
