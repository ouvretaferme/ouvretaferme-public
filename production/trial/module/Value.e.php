<?php
namespace trial;

/**
 * La valeur d'un participant pour une variété et un critère. Seules les colonnes du type du critère
 * se construisent (`Value::getPropertiesByCriterion()`) : les autres restent vides, et une case vide
 * veut dire « pas de valeur », jamais zéro.
 */
class Value extends ValueElement {

	public static function getSelection(): array {

		return parent::getSelection() + [
			'correctedBy' => ['firstName', 'lastName'],
			'cValueChoice' => new ValueChoiceModel()
				->select(['id', 'value', 'choice'])
				->delegateCollection('value', index: 'choice'),
		];

	}

	/**
	 * L'index sous lequel la case se poste (`rating[<index>]`, `choices[<index>][]`) : une saisie montre
	 * une carte par variété, et deux cartes ne peuvent porter le même nom de champ sans partager le même
	 * groupe de radios et les mêmes ids.
	 */
	public static function getIndex(Variety $eVariety, Criterion $eCriterion): string {
		return $eVariety['id'].'-'.$eCriterion['id'];
	}

	/**
	 * Les colonnes que porte la case d'un critère, celles de son type, puis la remarque, que
	 * `Value::properties()` efface sur un critère qui ne l'ouvre pas. Un choix se range dans
	 * `ValueChoice`, une photo dans `Photo`.
	 */
	public static function getPropertiesByCriterion(Criterion $eCriterion): array {

		$properties = match($eCriterion['type']) {
			Criterion::RATING, Criterion::SYMPTOM => ['rating'],
			Criterion::NUMBER => ['number'],
			Criterion::YIELD => ['weight', 'quantity'],
			Criterion::DATE => ['date'],
			Criterion::CHOICE_SINGLE, Criterion::CHOICE_MULTIPLE => [],
			Criterion::BOOLEAN => ['boolean'],
			Criterion::TEXT => ['text'],
			Criterion::PHOTO => [],
		};

		$properties[] = 'note';

		return $properties;

	}

	// Les droits sont ceux de la saisie qui porte la case.
	public function canRead(): bool {

		$this->expects(['participant']);
		return $this['participant']->canRead();

	}

	public function canWrite(): bool {

		$this->expects(['participant']);
		return $this['participant']->canWrite();

	}

	public function isEmpty(): bool {

		foreach(['rating', 'number', 'weight', 'quantity', 'date', 'boolean', 'text', 'note'] as $property) {
			if($this[$property] !== NULL) {
				return FALSE;
			}
		}

		return $this['cValueChoice']->empty();

	}

	public function isCorrected(): bool {
		return $this['correctedAt'] !== NULL;
	}

	/**
	 * Le rendement se calcule à l'affichage sur les deux saisies : poids récolté divisé par la surface
	 * ou par le nombre de plants.
	 */
	public function getYield(): ?float {

		if(
			$this['weight'] === NULL or
			$this['quantity'] === NULL
		) {
			return NULL;
		}

		return round($this['weight'] / $this['quantity'], 2);

	}

	/**
	 * L'élément arrive avec son critère chargé (`ValueLib::buildForVariety()`) : la remarque n'existe que sur un
	 * critère qui l'ouvre, et un rendement par plant se compte en plants entiers.
	 */
	public static function properties(\PropertyList $l): void {

		$l->property('note')
			->addAfterCast('criterion', function(?string &$value): bool {

				if($this['criterion']['hasNote'] === FALSE) {
					$value = NULL;
				}

				return TRUE;

			});

		// Un nombre au delà de la colonne a son propre refus : celui du schéma dit la forme attendue, qu'un nombre
		// trop grand respecte déjà.
		foreach(['number', 'weight', 'quantity'] as $property) {

			$l->property($property)
				->addAfterCast('max', fn(?float $value): bool => (
					$value === NULL or
					$value <= Value::model()->getPropertyRange($property)[1]
				));

		}

		$l->property('quantity')
			->addAfterCheck('plants', function(?float $value): bool {

				return (
					$value === NULL or
					$this['criterion']['yieldBasis'] !== Criterion::PLANT or
					floor($value) === $value
				);

			});

	}

}
?>
