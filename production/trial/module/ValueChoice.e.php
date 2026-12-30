<?php
namespace trial;

/**
 * Un choix coché dans une case : il ne s'écrit et ne s'efface qu'avec la case qui le porte
 * (`ValueChoiceLib::saveForValue()`, `ValueLib::delete()`).
 */
class ValueChoice extends ValueChoiceElement {

	public function canRead(): bool {

		$this->expects(['value']);
		return $this['value']->canRead();

	}

}
?>
