<?php
namespace map;

/**
 * Une tuile du paysage d'une structure, que le cron lit à l'IGN (LandscapeLib::synchronize()) et que la scène 3D
 * reçoit décodée. Elle n'a pas d'écran : aucun formulaire ne la construit, aucune route ne l'écrit.
 */
class Landscape extends LandscapeElement {

	public function canRead(): bool {

		$this->expects(['structure']);
		return $this['structure']->canRead();

	}

}
?>
