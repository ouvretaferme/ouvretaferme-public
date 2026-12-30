<?php
namespace trial;

/**
 * La photo d'une case d'un essai variétal (`Photo.hash`). Une photo retirée passe son média à DELETED dans la même
 * transaction (`PhotoLib::delete()`), et son fichier quitte le stockage après le COMMIT : une photo retirée ne se
 * lit plus, même par qui en garde l'adresse.
 */
class PhotoFileLib extends \media\MediaLib {

	protected $type = 'trial-photo';

	/**
	 * Sans cette surcharge, `MediaLib::clean()` remettrait ACTIVE tout le type, `field` étant NULL : `/media/:put` laisse
	 * tout utilisateur connecté déposer une image de ce type, et seule une photo d'essai doit la garder au stockage.
	 */
	public function clean(): bool {

		$hashes = Photo::model()->getColumn('hash');

		foreach(array_chunk(array_unique($hashes), 100) as $hashesChunk) {
			$this->activeMedias($hashesChunk);
		}

		return TRUE;

	}

}
?>
