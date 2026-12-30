<?php
/**
 * L'image d'un bloc (`block-item`), lue sur le disque, en original ou dans l'un de ses formats (`size`). Le vhost
 * media ne sert pas son dossier : cette route est la seule adresse de l'image, et elle la sert à qui l'usage du bloc
 * l'ouvre (`Block::canReadMedia()`), qui lit son objet ou qui tient la clé d'accès que l'adresse porte (`access`).
 *
 * Tout refus rend la même page inconnue : un hash mal formé, inconnu ou hors droit, et un format inconnu ne se
 * distinguent pas. Le chemin se bâtit sur le hash relu en base, jamais sur l'adresse.
 */
new Page()
	->get('/bloc/image/{hash}', function($data) {

		$hash = GET('hash');
		$size = get_exists('size') ? GET('size') : NULL;
		$access = get_exists('access') ? GET('access') : NULL;

		if(
			preg_match('/^[a-z0-9]{20}$/', $hash) !== 1 or
			(
				$size !== NULL and
				array_key_exists($size, \media\MediaSetting::$types['block-item']['imageFormat']) === FALSE
			)
		) {
			throw new NotExistsAction('Block media');
		}

		$eBlock = \block\BlockLib::getByMedia($hash);

		if(
			$eBlock->empty() or
			$eBlock->canReadMedia($access) === FALSE
		) {
			throw new NotExistsAction('Block media');
		}

		$path = \storage\DriverLib::directory().'/'.new \media\BlockItemUi()->getBasenameByHash($eBlock['media'], $size);

		if(is_file($path) === FALSE) {
			throw new NotExistsAction('Block media');
		}

		// Le fichier vient de l'auteur et se sert sous l'adresse du site : le navigateur ne doit pas deviner un autre
		// type que l'image annoncée. Il ne se garde pas non plus, sur un poste partagé, après la déconnexion.
		header('X-Content-Type-Options: nosniff');
		header('Cache-Control: private, no-store');

		throw new DataAction(file_get_contents($path), \media\MediaUi::getMimeType($eBlock['media']));

	});
?>
