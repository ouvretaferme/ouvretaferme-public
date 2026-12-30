<?php
namespace trial;

/**
 * Les cases d'une saisie : une par participant, variété et critère, et seulement quand elle porte
 * quelque chose. Une case vidée se supprime, ses choix avec elle.
 *
 * Un refus sous verrou rend la main par commit() et non par rollBack() : rien n'est encore écrit,
 * et rollBack() vide toute la pile des transactions (`ModuleModel::rollBack()`), celle de l'appelant
 * comprise.
 */
class ValueLib extends ValueCrud {

	/**
	 * Les cases d'un participant, indexées par variété puis par critère.
	 */
	public static function getByParticipant(Participant $eParticipant): \Collection {

		return Value::model()
			->select(Value::getSelection())
			->whereParticipant($eParticipant)
			->getCollection(index: ['variety', 'criterion']);

	}

	/**
	 * Construit les cases d'une variété postées ensemble, une par critère de `$cCriterion`, chacune lue
	 * à l'index de sa variété et de son critère (`rating[<index>]`, `choices[<index>][]`, `Value::getIndex()`). La variété et les critères doivent être
	 * ceux de l'essai du participant : la page les lit par l'adresse et le POST.
	 *
	 * @return list<array{0: Value, 1: \Collection}>
	 */
	public static function buildForVariety(Participant $eParticipant, Variety $eVariety, \Collection $cCriterion, array $input): array {

		$eParticipant->expects(['trial']);

		if(
			$eVariety['trial']->is($eParticipant['trial']) === FALSE or
			$cCriterion->find(fn(Criterion $eCriterion) => $eCriterion['trial']->is($eParticipant['trial']) === FALSE)->notEmpty()
		) {
			Value::fail('variety.trial');
			return [];
		}

		if(ParticipantVarietyLib::isNotGrown($eParticipant, $eVariety)) {
			Value::fail('variety.notGrown');
			return [];
		}

		$cValueExisting = Value::model()
			->select(Value::getSelection())
			->whereParticipant($eParticipant)
			->whereVariety($eVariety)
			->getCollection(index: 'criterion');

		$values = [];

		foreach($cCriterion as $eCriterion) {

			$eValue = $cValueExisting->offsetExists($eCriterion['id']) ? $cValueExisting[$eCriterion['id']] : self::getNew($eParticipant, $eVariety, $eCriterion);
			$eValue['criterion'] = $eCriterion;

			$index = Value::getIndex($eVariety, $eCriterion);

			$eValue->buildIndex(Value::getPropertiesByCriterion($eCriterion), $input, $index);

			$values[] = [$eValue, ValueChoiceLib::buildForValue($eValue, $input, $index)];

		}

		return $values;

	}

	// Une case neuve ne porte rien : chaque colonne de valeur part de NULL, et `isEmpty()` les lit toutes.
	private static function getNew(Participant $eParticipant, Variety $eVariety, Criterion $eCriterion): Value {

		return new Value([
			'participant' => $eParticipant,
			'variety' => $eVariety,
			'criterion' => $eCriterion,
			'rating' => NULL,
			'number' => NULL,
			'weight' => NULL,
			'quantity' => NULL,
			'date' => NULL,
			'boolean' => NULL,
			'text' => NULL,
			'note' => NULL,
			'cValueChoice' => new \Collection(),
		]);

	}

	/**
	 * Écrit les cases construites par `buildForVariety()`. Une écriture du conseiller pose la mention
	 * de correction, une écriture du participant l'efface. Une case qui ne porte plus rien se supprime.
	 *
	 * Le participant et le conseiller qui corrige peuvent créer la même case en même temps : la
	 * seconde création bute sur l'unicité, et l'écriture se reporte sur la case créée par l'autre.
	 *
	 * « Non cultivée » se relit sous le verrou du participant, que sa déclaration prend aussi
	 * (`ParticipantVarietyLib::updateNotGrown()`) : une déclaration passée entre la construction et
	 * l'écriture refuse l'écriture au lieu de laisser des valeurs sur une variété non cultivée.
	 *
	 * L'état de l'essai se relit de même (`ParticipantLib::getForUpdate()`), puis, sous son verrou
	 * que tout retrait de critère prend (`CriterionLib::delete()`), l'existence des critères écrits : la
	 * case d'un critère retiré ne s'écrit pas, les autres si, et le refus le dit une fois l'écriture
	 * faite. Un participant retiré par l'équipe pendant la saisie ne reçoit plus rien.
	 */
	public static function saveForVariety(Participant $eParticipant, Variety $eVariety, array $values, bool $corrected): void {

		Value::model()->beginTransaction();

		$eParticipantLocked = ParticipantLib::getForUpdate($eParticipant);

		if($eParticipantLocked->empty()) {

			Value::model()->commit();
			Value::fail($corrected ? 'participant.deleted' : 'participant.left');
			return;

		}

		if($eParticipantLocked->acceptSave($corrected) === FALSE) {

			Value::model()->commit();
			Value::fail('trial.closed');
			return;

		}

		$criteria = CriterionLib::getIdsCarried($eParticipant['trial'], array_map(fn(array $value) => $value[0]['criterion']['id'], $values));
		$valuesCarried = array_filter($values, fn(array $value) => in_array($value[0]['criterion']['id'], $criteria, TRUE));

		if(ParticipantVarietyLib::isNotGrown($eParticipant, $eVariety)) {

			Value::model()->commit();
			Value::fail('variety.notGrown');
			return;

		}

		foreach($valuesCarried as [$eValue, $cValueChoice]) {
			self::write($eValue, $cValueChoice, $corrected);
		}

		Value::model()->commit();

		if(count($valuesCarried) < count($values)) {
			Value::fail('criterion.deleted');
		}

	}

	private static function write(Value $eValue, \Collection $cValueChoice, bool $corrected): void {

		$eValue['cValueChoice'] = $cValueChoice;

		if($eValue->exists() === FALSE) {

			$eValueCreated = self::getLocked($eValue);

			if($eValueCreated->notEmpty()) {
				$eValue['id'] = $eValueCreated['id'];
			}

		}

		if($eValue->isEmpty()) {

			if($eValue->exists()) {
				self::delete($eValue);
			}

			return;

		}

		$eValue['correctedBy'] = $corrected ? \user\ConnectionLib::getOnline() : new \user\User();
		$eValue['correctedAt'] = $corrected ? \Clock::datetime() : NULL;
		$eValue['updatedAt'] = \Clock::datetime();

		if($eValue->exists()) {
			self::update($eValue, ['rating', 'number', 'weight', 'quantity', 'date', 'boolean', 'text', 'note', 'correctedBy', 'correctedAt', 'updatedAt']);
		} else {

			try {
				self::create($eValue);
			} catch(\DuplicateException) {
				$eValue['id'] = self::getLocked($eValue)['id'];
				self::update($eValue, ['rating', 'number', 'weight', 'quantity', 'date', 'boolean', 'text', 'note', 'correctedBy', 'correctedAt', 'updatedAt']);
			}

		}

		ValueChoiceLib::saveForValue($eValue, $cValueChoice);

	}

	private static function getLocked(Value $eValue): Value {

		return Value::model()
			->select('id')
			->whereParticipant($eValue['participant'])
			->whereVariety($eValue['variety'])
			->whereCriterion($eValue['criterion'])
			->option('for-update')
			->get();

	}

	public static function delete(Value $e): void {

		$e->expects(['id']);

		Value::model()->beginTransaction();

		ValueChoiceLib::deleteByValue($e);

		parent::delete($e);

		Value::model()->commit();

	}

	public static function deleteByParticipant(Participant $eParticipant): void {

		self::deleteCollection(
			Value::model()
				->select('id')
				->whereParticipant($eParticipant)
				->getCollection()
		);

	}

	public static function deleteByParticipants(\Collection $cParticipant): void {

		self::deleteCollection(
			Value::model()
				->select('id')
				->whereParticipant('IN', $cParticipant)
				->getCollection()
		);

	}

	public static function deleteByVariety(Participant $eParticipant, Variety $eVariety): void {

		self::deleteCollection(
			Value::model()
				->select('id')
				->whereParticipant($eParticipant)
				->whereVariety($eVariety)
				->getCollection()
		);

	}

	public static function deleteByCriterion(Criterion $eCriterion): void {

		self::deleteCollection(
			Value::model()
				->select('id')
				->whereCriterion($eCriterion)
				->getCollection()
		);

	}

	// Une case n'a rien à défaire hors de ses lignes : un participant ou un critère retiré d'un essai de trente variétés
	// en emporte des centaines, que deux requêtes de masse suppriment au lieu d'une boucle sur self::delete().
	private static function deleteCollection(\Collection $cValue): void {

		if($cValue->empty()) {
			return;
		}

		Value::model()->beginTransaction();

		ValueChoiceLib::deleteByValues($cValue);

		Value::model()
			->whereId('IN', $cValue)
			->delete();

		Value::model()->commit();

	}

	// Le nombre de cases de chaque critère, indexé par critère ; un critère sans case est absent.
	public static function countByCriteria(\Collection $cCriterion): \Collection {

		return Value::model()
			->select(['criterion', 'count' => new \Sql('COUNT(*)', 'int')])
			->whereCriterion('IN', $cCriterion)
			->group('criterion')
			->getCollection(index: 'criterion');

	}

}
?>
