<?php
namespace media;

/**
 * Sert l'adresse d'une image de bloc (`getUrlByHash()`) et la copie d'un fichier
 * (`MediaLib::duplicate()`).
 *
 * L'image se lit avec le contenu qui la porte, et seulement par qui le lit : le vhost media ne sert pas
 * son dossier, et son adresse est celle de la route `/bloc/image/{hash}`, qui demande le droit à
 * l'objet du bloc (`Block::canReadMedia()`).
 */
class BlockItemUi extends MediaUi {

	/**
	 * La clé d'accès de la page en cours, que l'adresse de chaque image porte (`access`) : une leçon lue par
	 * le lien de partage de son module ne se lit que par ce lien, que la route ne peut deviner. La page qui
	 * rend les blocs la pose, à `NULL` pour une lecture ordinaire.
	 */
	public static ?string $access = NULL;

	/**
	 * Le parent n'est pas appelé : il chargerait `block-item.js`, déduit du type, que rien ne fournit,
	 * aucun envoi ne passant par le script de `media` (`BlockItemLib::buildElement()`).
	 */
	public function __construct() {

		$this->type = 'block-item';
		$this->settings = MediaSetting::$types[$this->type];
		$this->field = $this->settings['field'];

	}

	public function getUrlByHash(?string $hash, $size = NULL, ?int $version = NULL) {

		if($hash === NULL) {
			return NULL;
		}

		if(
			$size !== NULL and
			array_key_exists($size, $this->settings['imageFormat']) === FALSE
		) {
			return NULL;
		}

		$arguments = [];

		if($size !== NULL) {
			$arguments['size'] = $size;
		}

		if($version !== NULL) {
			$arguments['version'] = $version;
		}

		if(self::$access !== NULL) {
			$arguments['access'] = self::$access;
		}

		return \Lime::getUrl().'/bloc/image/'.substr($hash, 0, 20).($arguments === [] ? '' : '?'.http_build_query($arguments));

	}

}
?>
