<?php
namespace structure;

class BetaAmap extends BetaAmapElement {

	// Une candidature n'appartient qu'à son auteur : l'équipe la lit depuis l'admin, qui a son propre contrôle
	public function canRead(): bool {

		return (
			$this['user']->notEmpty() and
			$this['user']->is(\user\ConnectionLib::getOnline())
		);

	}

}
?>
