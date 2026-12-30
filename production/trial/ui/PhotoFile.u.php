<?php
namespace trial;

/**
 * L'appareil photo d'une case d'un essai variétal. Le type n'a pas de champ d'élément : le cadre se rend par
 * `MediaUi::getHashCamera()`, et le panneau d'ajout de la photo poste le hash.
 */
class PhotoFileUi extends \media\MediaUi {

	protected $type = 'trial-photo';

	// Une photo d'essai se garde entière : pas de panneau de recadrage à l'envoi.
	protected bool $crop = FALSE;

	/**
	 * Le parent n'est pas appelé : il chargerait le script `trial-photo.js`, alors que celui de ce type porte le nom de
	 * sa classe, `trialPhoto.js`, et repose sur `mediaHash.js`, comme `maintenanceDone.js` (`media\MaintenanceDoneUi`).
	 */
	public function __construct() {

		$this->settings = \media\MediaSetting::$types[$this->type];
		$this->field = $this->settings['field'];

		\Asset::js('media', 'media.js');
		\Asset::css('media', 'media.css');

		\Asset::js('media', 'mediaHash.js');
		\Asset::js('media', 'trialPhoto.js');

		\Asset::css('media', 'upload.css');
		\Asset::js('media', 'upload.js');

		\Asset::js('media', 'conf.js');

	}

	// L'adresse de la route qui sert la photo (`page/photo.p.php`), jamais celle du stockage, que le vhost media ne sert
	// pas pour ce type.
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

		return \Lime::getUrl().'/trial/photo/'.substr($hash, 0, 20).($arguments === [] ? '' : '?'.http_build_query($arguments));

	}

}
?>
