<?php
namespace trial;

/**
 * Le rang des modules des essais dans une copie, pour base/portability (`\portability\ExportLib`).
 *
 * Un essai appartient au groupe qui le monte, par sa colonne `community`, et non à une structure : aucun rang
 * borné par la colonne `structure` ne le désigne. Ce qu'il porte vient de plus des participants, des comptes
 * d'autres structures, que la copie d'une seule ne doit pas emporter. Chaque module se nomme ici, et non le
 * package entier, pour que chaque table neuve du package attende son propre rang.
 */
class PortabilityObserverLib {

	/** Ce qu'une copie n'emporte pas. */
	public static function getExportModulesOut(): array {

		return [
			'trial\Criterion' => 'critères d\'un essai, qui ne valent qu\'avec l\'essai du groupe qui le monte',
			'trial\CriterionChoice' => 'choix d\'un critère d\'essai, qui ne valent qu\'avec leur critère',
			'trial\Funder' => 'financeurs d\'un essai, montrés avec lui sur sa page publique, et leur logo, un fichier qui ne suit pas la copie',
			'trial\Participant' => 'participants d\'un essai, des comptes d\'autres structures que le groupe invite',
			'trial\ParticipantVariety' => 'ce qu\'un participant dit d\'une variété, écrit par un compte d\'une autre structure',
			'trial\Photo' => 'photos prises par les participants, des fichiers qui ne suivent pas la copie',
			'trial\Trial' => 'essais d\'un groupe, rattachés par leur colonne community et menés par des comptes d\'autres structures',
			'trial\Value' => 'notes et réponses des participants, écrites par des comptes d\'autres structures',
			'trial\ValueChoice' => 'choix cochés par les participants, qui ne valent qu\'avec leur note',
			'trial\Variety' => 'variétés d\'un essai, qui ne valent qu\'avec l\'essai du groupe qui le monte',
		];

	}

}
?>
