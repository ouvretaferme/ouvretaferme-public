<?php
namespace plant;

class Variety extends VarietyElement {

	const UNIT_SEED = 'seed';
	const UNIT_GRAM = 'gram';

	public static function getSelection(): array {

		return parent::getSelection() + [
			'plant' => PlantElement::getSelection(),
			'supplierSeed' => ['name'],
			'supplierPlant' => ['name']
		];

	}

	public function canRead(): bool {

		$this->expects(['structure']);

		return $this['structure']->canWrite();

	}

	public function canWrite(): bool {

		$this->expects(['structure']);

		return (
			$this['structure']->notEmpty() and
			$this['structure']->canManage()
		);

	}

	public static function properties(\PropertyList $l): void {

		$l->property('structure')
			->addAfterCheck('manage', function(\structure\Structure $eStructure): bool {

				return (
					(\user\ConnectionLib::isSuper() and $eStructure->empty()) or
					$eStructure->canManage()
				);

			});

		$l->property('plant')
			->replaceCheck(function(Plant $ePlant): bool {

				$this->expects(['structure']);

				return Plant::model()
					->whereStructure($this['structure'])
					->exists($ePlant);

			});

		$l->property('supplierSeed')
			->replaceCheck(function(\work\Supplier $eSupplier): bool {

				$this->expects(['structure']);

				return (
					$eSupplier->empty() or
					\work\Supplier::model()
						->whereStructure($this['structure'])
						->exists($eSupplier)
				);

			});

		$l->property('supplierPlant')
			->replaceCheck(function(\work\Supplier $eSupplier): bool {

				$this->expects(['structure']);

				return (
					$eSupplier->empty() or
					\work\Supplier::model()
						->whereStructure($this['structure'])
						->exists($eSupplier)
				);

			});

		$l->property('oepp')
			->addAfterCheck('reference', function(?int $oepp): bool {

				return ($oepp === NULL or isset(\reference\OeppLib::CULTURES[$oepp]));

			});

		$l->property('unit')
			->replaceCheck(function(?string $unit): bool {

				return ($unit === NULL or in_array($unit, [Variety::UNIT_SEED, Variety::UNIT_GRAM], TRUE));

			})
			->replaceSet(function(?string $unit): bool {

				$this['unit'] = $unit ?? Variety::UNIT_SEED;

				return TRUE;

			});

		$l->property('stock')
			// Le stock se saisit en graines ou en grammes et se range en graines. La
			// conversion remplace le cast plutôt que de le suivre : convertir un entier
			// déjà arrondi ferait tomber à zéro un demi-gramme de tomate, qui vaut
			// pourtant cent cinquante graines.
			->replaceCast(function(&$value, \PropertyList $l): bool {

				// Une valeur dont l'unité est refusée ne se juge pas : rien ne dit ce qu'elle compte
				$l->skipIfInvalid('unit');

				// Une mise à jour partielle de l'API peut porter `stock` sans `unit` : la valeur est alors en
				// graines, comme la lecture la rend
				if($l->isBuilt('unit') and $this['unit'] === Variety::UNIT_GRAM) {

					$this->expects(['weightSeed1000']);

					if($this['weightSeed1000'] === NULL) {
						return FALSE;
					}

					// Une graine ne se partage pas : la conversion s'arrête à la graine entière inférieure,
					// le cast en entier refusant une valeur décimale au lieu de la tronquer
					if(is_numeric($value)) {
						$value = floor($value * 1000 / $this['weightSeed1000']);
					}

				}

				Variety::model()->cast('stock', $value);

				return TRUE;

			});

		$l->property('tags')
			->addAfterCast('plant', function(mixed &$tags): bool {

				$this->expects(['plant']);

				$tags = array_map(intval(...), (array)($tags ?? []));
				$cPlantTag = \reference\PlantTagLib::getByPlant($this['plant']);

				// Une liste vide ne dit un choix que si l'écran avait des mots à décocher
				if($tags === [] and $cPlantTag->empty()) {

					$this->expects(['tags']);
					$tags = $this['tags'];

					return TRUE;

				}

				return array_diff($tags, $cPlantTag->getIds()) === [];

			});

		$l->property('ratingList')
			->replaceCheck(function(mixed $value, \PropertyList $l): bool {

				$this->expects(['structure', 'plant']);

				$this['cVarietyRating'] = VarietyRatingLib::buildFromInput($this, $l->input);

				return TRUE;

			});

	}

}
?>
