<?php
namespace trial;

/**
 * Un choix d'un critère à choix. Il se lit et s'écrit avec son critère, dans le panneau du critère
 * (`CriterionChoiceLib::buildForCriterion()`).
 */
class CriterionChoice extends CriterionChoiceElement {

	public function canRead(): bool {

		$this->expects(['criterion']);
		return $this['criterion']->canRead();

	}

	public static function properties(\PropertyList $l): void {

		$l->property('name')
			->addAfterCast('spaces', function(?string &$value): bool {

				if($value !== NULL) {
					$value = preg_replace('/\s+/u', ' ', $value);
				}

				return TRUE;

			});

	}

}
?>
