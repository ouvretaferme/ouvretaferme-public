<?php
namespace trial;

/**
 * Les choix cochés d'une case, écrits et effacés avec elle, dans sa transaction.
 */
class ValueChoiceLib extends ValueChoiceCrud {

	/**
	 * Les choix cochés pour la case d'index `$index` (`choices[<index>][]`, `Value::getIndex()`). Un choix qui n'est pas
	 * un choix du critère est un appel forgé. Deux choix sur un critère à choix unique se refusent.
	 */
	public static function buildForValue(Value $eValue, array $input, string $index): \Collection {

		$eCriterion = $eValue['criterion'];

		$cValueChoice = new \Collection();

		if($eCriterion->hasChoices() === FALSE) {
			return $cValueChoice;
		}

		// Les choix n'ont pas de colonne dans la case, donc pas de build() : chacun se relit contre les
		// choix du critère, et un groupe de cases tout décoché ne poste rien.
		$choices = $input['choices'][$index] ?? [];

		if(is_array($choices) === FALSE) {
			throw new \NotExpectedAction('Choices');
		}

		foreach(array_unique(array_map(intval(...), $choices)) as $choice) {

			if($choice === 0) {
				continue;
			}

			if($eCriterion['cCriterionChoice']->offsetExists($choice) === FALSE) {
				throw new \NotExpectedAction('Choice');
			}

			$cValueChoice[$choice] = new ValueChoice([
				'choice' => $eCriterion['cCriterionChoice'][$choice],
			]);

		}

		if(
			$eCriterion['type'] === Criterion::CHOICE_SINGLE and
			$cValueChoice->count() > 1
		) {
			Value::fail('choices.single', wrapper: 'choices['.$index.']');
		}

		return $cValueChoice;

	}

	/**
	 * Aligne les choix enregistrés de la case sur ceux cochés : ceux qui restent ne bougent pas.
	 */
	public static function saveForValue(Value $eValue, \Collection $cValueChoice): void {

		$cValueChoiceExisting = ValueChoice::model()
			->select(['id', 'choice'])
			->whereValue($eValue)
			->getCollection(index: 'choice');

		foreach($cValueChoice as $choice => $eValueChoice) {

			if($cValueChoiceExisting->offsetExists($choice)) {
				$cValueChoiceExisting->offsetUnset($choice);
				continue;
			}

			$eValueChoice['value'] = $eValue;

			self::create($eValueChoice);

		}

		foreach($cValueChoiceExisting as $eValueChoiceRemoved) {
			self::delete($eValueChoiceRemoved);
		}

	}

	public static function deleteByValue(Value $eValue): void {

		$cValueChoice = ValueChoice::model()
			->select('id')
			->whereValue($eValue)
			->getCollection();

		foreach($cValueChoice as $eValueChoice) {
			self::delete($eValueChoice);
		}

	}

	// Les choix de cases supprimées en nombre, dans la transaction de ValueLib::deleteCollection(), qui dit pourquoi en masse.
	public static function deleteByValues(\Collection $cValue): void {

		ValueChoice::model()
			->whereValue('IN', $cValue)
			->delete();

	}

}
?>
