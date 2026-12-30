<?php
namespace trial;

class StructureObserverLib {

	// Un essai appartient à un groupe, que la démonstration ne copie pas.
	public static function getDemoModulesExclude(): array {
		return ['trial\\Criterion', 'trial\\CriterionChoice', 'trial\\Funder', 'trial\\Participant', 'trial\\ParticipantVariety', 'trial\\Photo', 'trial\\Trial', 'trial\\Value', 'trial\\ValueChoice', 'trial\\Variety'];
	}

	// Un essai appartient à un groupe et non à une ferme : aucune ligne n'appartient à la source.
	public static function getSchoolModulesExclude(): array {
		return ['trial\\Criterion', 'trial\\CriterionChoice', 'trial\\Funder', 'trial\\Participant', 'trial\\ParticipantVariety', 'trial\\Photo', 'trial\\Trial', 'trial\\Value', 'trial\\ValueChoice', 'trial\\Variety'];
	}

}
?>
