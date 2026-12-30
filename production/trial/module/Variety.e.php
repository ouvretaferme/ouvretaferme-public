<?php
namespace trial;

/**
 * Une variété d'un essai : une variété du référentiel de l'espèce, ou un nom libre que le référentiel
 * ne connaît pas. Le nom se lit sur la ligne, recopié à l'ajout.
 */
class Variety extends VarietyElement {

	public static function getSelection(): array {

		return parent::getSelection() + [
			'trial' => Trial::getSelectionDelegate(),
		];

	}

	public function canRead(): bool {

		$this->expects(['trial']);
		return $this['trial']->canRead();

	}

	public function canWrite(): bool {

		$this->expects(['trial']);
		return $this['trial']->canWrite();

	}

	public function acceptWrite(): bool {

		$this->expects(['trial']);
		return $this['trial']->acceptCompose();

	}

	public function acceptCreate(): bool {

		$this->expects(['trial']);
		return $this['trial']->acceptCreateVariety();

	}

	public function isFree(): bool {
		return $this['reference']->empty();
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
