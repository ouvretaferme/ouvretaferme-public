<?php
namespace trial;

class Criterion extends CriterionElement {

	/**
	 * Au-dessous, un critère n'offre pas de choix. Au-dessus, la saisie d'une variété ne tient plus
	 * sur un écran de téléphone.
	 */
	const CHOICES_MIN = 2;
	const CHOICES_MAX = 12;

	public static function getSelection(): array {

		return parent::getSelection() + [
			'trial' => Trial::getSelectionDelegate(),
			'cCriterionChoice' => new CriterionChoiceModel()
				->select(['id', 'criterion', 'name', 'position'])
				->sort(['position' => SORT_ASC, 'id' => SORT_ASC])
				->delegateCollection('criterion', index: 'id'),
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
		return $this['trial']->acceptCreateCriterion();

	}

	/**
	 * La note globale est le critère que tout essai porte, et un critère commun reste celui du
	 * référentiel, sur lequel se fonde la notation communautaire : ni l'un ni l'autre ne se modifie.
	 */
	public function acceptUpdate(): bool {

		$this->expects(['overall', 'reference']);

		return (
			$this->acceptWrite() and
			$this['overall'] === FALSE and
			$this->isCommon() === FALSE
		);

	}

	/**
	 * Un critère commun se retire, la note globale jamais. Un critère se retire encore l'essai lancé,
	 * jusqu'à la clôture, et ses valeurs et ses photos partent avec lui.
	 */
	public function acceptDelete(): bool {

		$this->expects(['overall', 'trial']);

		return (
			$this['trial']->acceptWrite() and
			($this['trial']->isDraft() or $this['trial']->isOpen()) and
			$this['overall'] === FALSE
		);

	}

	public function assertDelete(): bool {
		return ($this->canWrite() and $this->acceptDelete());
	}

	public function isCommon(): bool {
		return $this['reference']->notEmpty();
	}

	// Une photo se pose sur un critère photo, ou sur un critère que l'équipe a ouvert aux photos.
	public function acceptPhotos(): bool {

		$this->expects(['type', 'hasPhotos']);

		return (
			$this['type'] === Criterion::PHOTO or
			$this['hasPhotos']
		);

	}

	/**
	 * Le taux de sucre proposé aux arbres fruitiers se reconnaît à son nom, à la casse et aux accents
	 * près comme le UNIQUE de l'essai : aucune colonne ne retient d'où vient un critère. Renommé, il
	 * redevient un nombre comme un autre.
	 */
	public function isSugar(): bool {

		$this->expects(['overall', 'type', 'name']);

		return (
			$this['overall'] === FALSE and
			$this['type'] === Criterion::NUMBER and
			toFqn($this['name']) === toFqn(TrialSetting::getSugarName())
		);

	}

	public function hasChoices(): bool {

		$this->expects(['type']);

		return in_array($this['type'], [Criterion::CHOICE_SINGLE, Criterion::CHOICE_MULTIPLE], TRUE);

	}

	/**
	 * Le nom n'est facultatif que pour la note globale, nommée par le produit. L'unité ne vaut que
	 * pour un nombre, la base que pour un rendement : elles s'effacent sur les autres types plutôt que
	 * d'être refusées, leurs champs restant postés quand on change de type dans le panneau. De même,
	 * un texte n'a pas de remarque à côté de lui, ni une photo de photos en plus.
	 */
	public static function properties(\PropertyList $l): void {

		$l->property('name')
			->addAfterCast('spaces', function(?string &$value): bool {

				if($value !== NULL) {
					$value = preg_replace('/\s+/u', ' ', $value);
				}

				return TRUE;

			})
			->required(fn(\PropertyList $l): bool => ($this['overall'] === FALSE));

		$l->property('unit')
			->addAfterCast('number', function(?string &$value, \PropertyList $l): bool {

				if(
					$l->isBuilt('type') and
					$this['type'] !== Criterion::NUMBER
				) {
					$value = NULL;
				}

				return TRUE;

			});

		$l->property('yieldBasis')
			->addAfterCast('yield', function(?string &$value, \PropertyList $l): bool {

				if(
					$l->isBuilt('type') and
					$this['type'] !== Criterion::YIELD
				) {
					$value = NULL;
				}

				return TRUE;

			})
			->required(fn(\PropertyList $l): bool => (
				$l->isBuilt('type') and
				$this['type'] === Criterion::YIELD
			));

		$l->property('hasNote')
			->addAfterCast('text', function(?bool &$value, \PropertyList $l): bool {

				if(
					$l->isBuilt('type') and
					$this['type'] === Criterion::TEXT
				) {
					$value = FALSE;
				}

				return TRUE;

			});

		$l->property('hasPhotos')
			->addAfterCast('photo', function(?bool &$value, \PropertyList $l): bool {

				if(
					$l->isBuilt('type') and
					$this['type'] === Criterion::PHOTO
				) {
					$value = FALSE;
				}

				return TRUE;

			});

	}

}
?>
