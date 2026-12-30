<?php
namespace animal;

class AnimalSetting extends \Settings {

	/**
	 * Le référentiel des espèces et races élevées, ouvert en dev seulement tant que l'élevage se construit. Fermé, chaque
	 * route du package répond comme une page inexistante et l'entrée du paramétrage de la production disparaît ; la copie
	 * des espèces dans les bases de structure tourne quand même, pour que l'ouverture trouve chaque structure servie.
	 *
	 * Une closure et non une constante calculée sur l'environnement, comme `project\ProjectSetting::$open` : un test
	 * éprouve ainsi le côté fermé, celui de la production.
	 */
	public static \Closure $open;

	public static function isOpen(): bool {
		return (self::$open)();
	}

}

AnimalSetting::$open = fn(): bool => match(LIME_ENV) {
	ENV_DEV => TRUE,
	ENV_PROD, ENV_DEMO, ENV_SANDBOX, ENV_YESTERDAY => FALSE
};
?>
