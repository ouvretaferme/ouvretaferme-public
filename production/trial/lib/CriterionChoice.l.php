<?php
namespace trial;

/**
 * Les choix d'un critère à choix. Ils se construisent tous ensemble depuis le panneau du critère
 * (`buildForCriterion()`), et s'écrivent avec lui, dans sa transaction (`saveForCriterion()`), sur le
 * modèle des choix d'une question d'inscription (`learning\EnrollmentChoiceLib`).
 */
class CriterionChoiceLib extends CriterionChoiceCrud {

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['name'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['name'];
	}

	/**
	 * Construit les choix postés avec un critère à choix, un par rang, dans l'ordre du formulaire, qui
	 * est celui de la poignée. Chaque rang porte `name[<rang>]` et, pour un choix déjà enregistré, son
	 * id dans `id[<rang>]`. Un critère d'un autre type n'en garde aucun : ceux qu'il avait partent à
	 * l'enregistrement.
	 *
	 * Un id posté qui n'est pas un choix de ce critère est un appel forgé : il désignerait le choix
	 * d'un autre critère, qu'`update()` écrirait. Deux choix que seules la casse ou les accents
	 * distinguent sont un doublon, comme pour la collation de la colonne.
	 */
	public static function buildForCriterion(Criterion $eCriterion, array $input): \Collection {

		if($eCriterion->hasChoices() === FALSE) {
			return new \Collection();
		}

		$names = $input['name'] ?? [];
		$ids = $input['id'] ?? [];

		if(
			is_array($names) === FALSE or
			is_array($ids) === FALSE
		) {
			throw new \NotExpectedAction('Choices');
		}

		$cCriterionChoiceExisting = $eCriterion->exists() ? self::getByCriterion($eCriterion) : new \Collection();

		$cCriterionChoice = new \Collection();
		$idsBuilt = [];
		$keys = [];
		$position = 0;

		foreach(array_keys($names) as $index) {

			$id = (int)($ids[$index] ?? 0);

			if($id === 0) {
				$eCriterionChoice = new CriterionChoice(['criterion' => $eCriterion]);
				$properties = self::getPropertiesCreate();
			} else if(
				$cCriterionChoiceExisting->offsetExists($id) and
				in_array($id, $idsBuilt, TRUE) === FALSE
			) {
				$eCriterionChoice = $cCriterionChoiceExisting[$id];
				$properties = self::getPropertiesUpdate();
				$idsBuilt[] = $id;
			} else {
				throw new \NotExpectedAction('Choice');
			}

			$eCriterionChoice->buildIndex($properties, $input, $index);

			// Comparé sur ce qui est posté et non sur l'élément, qui ne porte pas un nom refusé : un
			// nom vide ou trop long a déjà son erreur sur sa ligne.
			$key = is_string($names[$index]) ? toFqn($names[$index]) : '';

			if($key !== '') {

				if(in_array($key, $keys, TRUE)) {
					Criterion::fail('choices.duplicate');
				}

				$keys[] = $key;

			}

			$eCriterionChoice['position'] = $position++;

			$cCriterionChoice[] = $eCriterionChoice;

		}

		if(
			$cCriterionChoice->count() < Criterion::CHOICES_MIN or
			$cCriterionChoice->count() > Criterion::CHOICES_MAX
		) {
			Criterion::fail('choices.count');
		}

		return $cCriterionChoice;

	}

	public static function getByCriterion(Criterion $eCriterion): \Collection {

		return CriterionChoice::model()
			->select(CriterionChoice::getSelection())
			->whereCriterion($eCriterion)
			->sort(['position' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection(index: 'id');

	}

	/**
	 * Écrit les choix d'un critère, déjà construits et contrôlés : un choix enregistré se met à jour,
	 * un choix neuf se crée, et un choix enregistré qui n'a pas été reposté part. Appelé par
	 * `CriterionLib::create()` et `update()`, qui tiennent la transaction.
	 */
	public static function saveForCriterion(Criterion $eCriterion, \Collection $cCriterionChoice): void {

		$cCriterionChoiceExisting = CriterionChoice::model()
			->select('id')
			->whereCriterion($eCriterion)
			->getCollection(index: 'id');

		foreach($cCriterionChoice as $eCriterionChoice) {

			$eCriterionChoice['criterion'] = $eCriterion;

			if($eCriterionChoice->exists()) {
				self::update($eCriterionChoice, ['name', 'position']);
				$cCriterionChoiceExisting->offsetUnset($eCriterionChoice['id']);
			} else {
				self::create($eCriterionChoice);
			}

		}

		foreach($cCriterionChoiceExisting as $eCriterionChoiceRemoved) {
			self::delete($eCriterionChoiceRemoved);
		}

	}

	public static function deleteByCriterion(Criterion $eCriterion): void {

		$cCriterionChoice = CriterionChoice::model()
			->select('id')
			->whereCriterion($eCriterion)
			->getCollection();

		foreach($cCriterionChoice as $eCriterionChoice) {
			self::delete($eCriterionChoice);
		}

	}

	// Les choix des critères d'un essai supprimé, en masse avec eux (`CriterionLib::deleteByTrial()`).
	public static function deleteByCriteria(\Collection $cCriterion): void {

		CriterionChoice::model()
			->whereCriterion('IN', $cCriterion)
			->delete();

	}

}
?>
