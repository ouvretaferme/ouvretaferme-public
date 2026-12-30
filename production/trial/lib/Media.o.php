<?php
namespace trial;

/**
 * Ce que les essais variétaux déclarent à base/media, qui ne les nomme pas : le type des photos d'une case et celui
 * du logo d'un financeur (`MediaLib::getObserverTypes()`).
 */
class MediaObserverLib {

	public static function getTypes(): array {

		return [

			// La photo d'une case d'un essai (`Photo.hash`), prise par un participant. Le type n'écrit dans aucun champ :
			// l'envoi par `/media/:put` rend un hash, que la saisie poste ensuite à `trial/photo:doCreate`. Le vhost media
			// ne sert pas son dossier : la route /trial/photo/{hash} est la seule adresse de la photo.
			'trial-photo' => [
				'class' => 'trial\PhotoFile',
				'element' => NULL,
				'field' => NULL,
				'sentinel' => [
					'media' => ['ROUTED', 'les photos de la saisie d\'un essai variétal, servies par la route trial/photo/{hash} à qui les a déposées tant qu\'aucune photo ne les porte, puis au participant et à l\'équipe du groupe, dont PhotoFileUi::getUrlByHash() rend l\'adresse et que PhotoLib::canReadFile() garde'],
					'demo' => ['EXCLUDED', 'photo d\'un essai variétal, dont le package est écarté de la copie de la démo (`StructureObserverLib::getDemoModulesExclude()`)'],
					'duplicate' => ['trial\Photo', 'rangé dans `trial\Photo.hash`, photo d\'une case d\'essai variétal, rattachée au groupe : les tables `trial` sont hors copie (`SchoolLib::getModulesExclude()`)'],
				],
				'imageFormat' => [
					'm' => 400,
					'l' => 1600
				],
				'imageOutputType' => [IMAGETYPE_JPEG, IMAGETYPE_PNG],
				'imageMaxLength' => 2000,
				'imageRequiredSize' => 200,
			],

			// Le logo d'un financeur, écrit par le dépôt d'image sur le financeur déjà enregistré.
			'trial-funder-logo' => [
				'class' => 'trial\FunderLogo',
				'element' => 'trial\Funder',
				'field' => 'logo',
				'sentinel' => [
					'media' => ['PUBLIC', 'le logo d\'un financeur d\'un essai variétal, montré sur la page publique de l\'essai'],
					'demo' => ['EXCLUDED', 'logo d\'un financeur d\'un essai variétal, dont le package est écarté de la copie de la démo (`StructureObserverLib::getDemoModulesExclude()`)'],
				],
			] + \media\MediaSetting::getLogoFormat(),

		];

	}

}
?>
