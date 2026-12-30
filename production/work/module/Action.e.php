<?php
namespace work;

class Action extends ActionElement {

	public function isProtected(): bool {

		$this->expects(['fqn']);

		return (
			$this['fqn'] !== NULL and
			ctype_digit($this['fqn']) === FALSE
		);
	}

	public function isFree(): bool {
		return $this->isProtected() === FALSE;
	}

	public function hasColor(): bool {

		$this->expects(['color']);

		return $this['color'] !== new ActionModel()->getDefaultValue('color');

	}

	public function canRead(): bool {
		return $this->canWrite();
	}

	public function canWrite(): bool {

		$this->expects(['structure']);

		return (
			\user\ConnectionLib::isSuper() or
			(
				$this['structure']->empty() === FALSE and
				$this['structure']->canManage()
			)
		);

	}

	/**
	 * Ce que l'intervention avance en une heure, des m² ou des plants, sous une clé vide. La récolte rend une valeur par unité
	 * récoltée sur un temps saisi, l'unité en clé. Une série sans surface n'en a aucune.
	 */
	public function getPaces(?int $area, ?float $plants, float $time, \Collection $cTaskHarvested): array {

		$this->expects(['pace']);

		if($area === NULL) {
			return [];
		}

		if($this['pace'] !== Action::BY_HARVEST) {

			return match($this['pace']) {
				Action::BY_AREA => ['' => $area / $time],
				Action::BY_PLANT => ['' => $plants / $time],
				default => []
			};

		}

		$paces = [];

		foreach($cTaskHarvested as $eTaskHarvested) {
			if($eTaskHarvested['totalTime'] > 0 and $eTaskHarvested['totalHarvested'] > 0) {
				$paces[$eTaskHarvested['harvestUnit']] = $eTaskHarvested['totalHarvested'] / $eTaskHarvested['totalTime'];
			}
		}

		return $paces;

	}

	public static function properties(\PropertyList $l): void {

		$l->property('categories')
			// La conversion de l'étape `known` ferait de `true` la catégorie 1, et de « 5abc » la catégorie 5
			->addAfterCast('ids', fn(array $categories): bool => array_all($categories, fn(mixed $category): bool => \Filter::check('serial32', $category)))
			->addAfterCast('known', function(array &$categories): bool {

				$this->expects(['structure']);

				array_walk($categories, fn(&$value) => $value = (int)$value);

				$this['cCategory'] = Category::model()
					->select('id', 'fqn')
					->whereStructure($this['structure'])
					->whereId('IN', $categories)
					->getCollection();

				return (
					$categories !== [] and
					$this['cCategory']->count() === count($categories)
				);

			});

		$l->property('color')
			->addAfterCast('uppercase', function(?string &$color): bool {

				if($color === '') {
					$color = new ActionModel()->getDefaultValue('color');
				}

				$color = strtoupper($color);

				return TRUE;

			});

		$l->property('pace')
			->addAfterCast('category', function(?string &$pace, \PropertyList $l): bool {

				$l->skipIfInvalid('categories');

				// Une intervention protégée ne change pas de catégorie, qui n'est donc pas construite : son calcul de
				// productivité s'écrit tel qu'il est posté
				if(
					$l->isBuilt('categories') and
					$this['cCategory']->contains(fn($eCategory) => $eCategory['fqn'] === CATEGORIE_CULTURE) === FALSE
				) {

					// Hors Culture, une action n'en porte jamais : la valeur relue vient d'une action que cet envoi en sort, et
					// refuseReplaced() la laisserait passer
					if($l->origin === 'api' and $pace !== NULL) {
						throw new \FailException('work\Action::pace.unavailable', [$this, $pace]);
					}

					$pace = NULL;

				}

				return TRUE;

			});

		$l->property('soil')
			->addAfterCast('category', function(?bool &$soil, \PropertyList $l): bool {

				$l->skipIfInvalid('categories');

				if(
					$l->isBuilt('categories') === FALSE or
					$this['cCategory']->contains(fn($eCategory) => $eCategory['fqn'] === CATEGORIE_CULTURE) === FALSE
				) {

					// Même refus que `pace`
					if($l->origin === 'api' and $soil) {
						throw new \FailException('work\Action::soil.unavailable', [$this, $soil]);
					}

					$soil = FALSE;

				}

				if($l->for === 'update') {
					$this->expects(['soil']);
					$this['oldSoil'] = $this['soil'];
				}

				return TRUE;

			});

	}

}
?>
