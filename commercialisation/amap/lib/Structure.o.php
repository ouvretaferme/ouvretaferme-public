<?php
namespace amap;

class StructureObserverLib {

	/**
	 * L'AMAP, sous le drapeau (`AmapSetting::getStructures()`) : lancée partout où il est ouvert, pas encore
	 * dans le bac à sable. L'environnement est un paramètre pour qu'un test lise ceux que le dev ne prend pas.
	 */
	public static function getFeatures(string $environment = LIME_ENV): array {

		return [
			'amap-amap' => [
				'launched' => AmapSetting::getStructures($environment),
				'accepts' => fn(\structure\Structure $eStructure): bool => FALSE,
			],
		];

	}

	public static function createStructure(\structure\Structure $eStructure): void {

		if($eStructure->isAmap()) {

			// Seul le formulaire de création construit les jours (`ConfigurationLib::buildForStructure()`) : une AMAP née
			// d'un script ou d'un test n'en porte pas.
			$days = $eStructure->offsetExists('eConfigurationAmap') ? $eStructure['eConfigurationAmap']['days'] : NULL;

			ConfigurationLib::createForStructure($eStructure, $days);

		}

	}

	/**
	 * La fermeture d'une AMAP, dans la transaction de `StructureLib::close()`, qui a déjà relu sous verrou
	 * ce qui la retient (`CloseLib::lockForClose()`). Les producteurs qui ne doivent plus rien la quittent
	 * tout de suite. La fin (`CloseLib::finish()`) attend que la fermeture
	 * soit validée : elle n'a pas lieu si la fermeture est annulée, et quand rien ne court, l'AMAP est
	 * finie dans le même geste.
	 *
	 * Une autre structure sort avant toute lecture : sa fermeture n'est jamais refusée ici.
	 */
	public static function closeStructure(\structure\Structure $eStructure): void {

		if($eStructure->isAmap() === FALSE) {
			return;
		}

		CloseLib::archiveIdle($eStructure);

		Producer::model()->afterCommit('amap-finish-'.$eStructure['id'], fn() => CloseLib::finish($eStructure));

	}

}
?>
