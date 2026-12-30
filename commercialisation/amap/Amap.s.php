<?php
namespace amap;

class AmapSetting extends \Settings {

	/** Le salon de la communauté où une AMAP fait ses retours pendant la version bêta (`StartUi::getHelp()`). */
	const SPACE_FEEDBACK = 'defrichage';

	/**
	 * Le drapeau qui ouvre la création d'une AMAP et sa documentation : à tous depuis le 2026-12-27, sauf dans le
	 * bac à sable (`getStructures()`).
	 *
	 * La création demande en plus qu'une structure se crée sur place (`\structure\StructureLib::isAmapEnabled()`)
	 * et un compte producteur ou client (`\user\User::acceptCreateAmap()`).
	 *
	 * Il ne ferme rien d'autre : une AMAP déjà créée garde tous ses écrans, et son site public reste
	 * ouvert.
	 *
	 * ⚠️ Une closure et non une constante calculée sur l'environnement : une constante se définit une
	 * fois par processus, et seule une closure laisse un test ou une recette éprouver le côté éteint,
	 * celui du bac à sable.
	 */
	private static \Closure $enabled;

	public static function getEnabled(): \Closure {
		return self::$enabled;
	}

	public static function setEnabled(\Closure $enabled): void {
		self::$enabled = $enabled;
	}

	public static function isEnabled(\user\User $eUser): bool {
		return (self::$enabled)($eUser);
	}

	/**
	 * Si le drapeau ouvre les structures de cet environnement : toutes, sauf celles du bac à sable, où aucune AMAP
	 * ne se crée (décidé le 2026-11-17).
	 *
	 * L'environnement est un argument pour qu'un test lise la valeur de production, `LIME_ENV` étant
	 * fixée pour le processus.
	 */
	public static function getStructures(string $environment = LIME_ENV): bool {

		return match($environment) {
			ENV_DEV, ENV_PROD, ENV_DEMO, ENV_YESTERDAY => TRUE,
			ENV_SANDBOX => FALSE
		};

	}

}

AmapSetting::setEnabled(fn(\user\User $eUser): bool => AmapSetting::getStructures());
?>
