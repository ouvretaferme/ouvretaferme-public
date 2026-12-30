<?php
namespace learning;

/**
 * Une ligne du journal d'audit de l'émargement électronique d'une date : qui, quand, d'où, quoi. Le
 * journal ne s'écrit qu'en ajout (`DateSigningLogLib`), chaque ligne chaînée à la précédente de sa
 * date par son empreinte. Il se lit comme la liste des inscrits de sa date, par son encadrement.
 */
class DateSigningLog extends DateSigningLogElement {

	public function canRead(): bool {

		$this->expects(['date']);

		return $this['date']->canRun();

	}

}
?>
