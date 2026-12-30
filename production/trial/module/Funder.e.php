<?php
namespace trial;

/**
 * Un financeur d'un essai. Il ne s'écrit que par qui a créé l'essai (`Trial::canWritePresentation()`),
 * et se lit partout où l'essai se lit, sa page publique comprise.
 */
class Funder extends FunderElement {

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
		return $this['trial']->canWritePresentation();

	}

	public function acceptWrite(): bool {

		$this->expects(['trial']);
		return $this['trial']->acceptWrite();

	}

	public static function properties(\PropertyList $l): void {

		$l->property('name')
			->addAfterCast('spaces', function(?string &$value): bool {

				if($value !== NULL) {
					$value = trim(preg_replace('/\s+/u', ' ', $value));
				}

				return TRUE;

			});

	}

}
?>
