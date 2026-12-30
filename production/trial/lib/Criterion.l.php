<?php
namespace trial;

/**
 * Les critères d'un essai, rangés de 0 à n-1, note globale comprise.
 *
 * Un refus sous verrou rend la main par commit() et non par rollBack() : rien n'est encore écrit,
 * et rollBack() vide toute la pile des transactions (`ModuleModel::rollBack()`), celle de l'appelant
 * comprise.
 */
class CriterionLib extends CriterionCrud {

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['type', 'name', 'unit', 'yieldBasis', 'hasNote', 'hasPhotos'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['type', 'name', 'unit', 'yieldBasis', 'hasNote', 'hasPhotos'];
	}

	public static function getByTrial(Trial $eTrial): \Collection {

		return Criterion::model()
			->select(Criterion::getSelection())
			->whereTrial($eTrial)
			->sort(['position' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection(index: 'id');

	}

	/**
	 * Sur un essai lancé, pose sur chaque critère le nombre de valeurs que son retrait efface (`values`),
	 * que la confirmation de la roue lit. L'onglet Critères et le repeint après chaque geste (ajout,
	 * modification, retrait) passent tous deux par ici : un repeint sans ce nombre lève une erreur à la
	 * lecture de la roue. Un essai en préparation n'a pas de valeurs et n'en pose pas.
	 */
	public static function fillValueCounts(Trial $eTrial, \Collection $cCriterion): void {

		if($eTrial->isOpen() === FALSE) {
			return;
		}

		$cValueCount = ValueLib::countByCriteria($cCriterion);

		foreach($cCriterion as $criterionId => $eCriterion) {
			$eCriterion['values'] = $cValueCount->offsetExists($criterionId) ? $cValueCount[$criterionId]['count'] : 0;
		}

	}

	/**
	 * Les critères proposés à l'espèce de l'essai qu'il ne porte pas encore. Un nom déjà porté se juge
	 * à la casse et aux accents près, comme le UNIQUE de l'essai : c'est le même critère, ajouté à la
	 * main ou depuis la liste.
	 */
	public static function getProposed(Trial $eTrial, \Collection $cCriterion): array {

		$names = array_map(toFqn(...), $cCriterion->find(fn(Criterion $eCriterion) => $eCriterion['overall'] === FALSE)->getColumn('name'));

		return array_filter(
			TrialSetting::getCriteriaProposed($eTrial['plant']),
			fn(array $proposed) => in_array(toFqn($proposed['name']), $names, TRUE) === FALSE
		);

	}

	/**
	 * Les critères cochés dans la liste proposée, dans l'ordre de la liste. Ils se construisent avant
	 * la transaction, comme un critère posté à la main ; sous verrou, un essai démarré depuis n'en reçoit
	 * plus, un critère que l'essai porte déjà est passé, et le plafond se compte sur ceux qui restent :
	 * rien ne s'écrit s'ils ne tiennent pas tous.
	 *
	 * Un critère proposé n'est pas un critère commun (`reference` vide) : il n'entre pas dans la
	 * notation communautaire, et l'équipe le modifie comme un critère qu'elle aurait écrit.
	 *
	 * Rend le nombre de critères ajoutés.
	 */
	public static function createProposed(Trial $eTrial, array $keys): int {

		$eTrial->expects(['id', 'plant']);

		$proposed = TrialSetting::getCriteriaProposed($eTrial['plant']);

		if($keys === []) {
			Criterion::fail('proposed.empty');
			return 0;
		}

		if(array_diff($keys, array_keys($proposed)) !== []) {
			Criterion::fail('proposed.check');
			return 0;
		}

		$built = [];

		foreach(array_intersect_key($proposed, array_flip($keys)) as $key => $definition) {

			$eCriterion = new Criterion([
				'trial' => $eTrial,
				'overall' => FALSE,
				'reference' => new \reference\PlantCriterion(),
			]);

			$eCriterion->build(self::getPropertiesCreate(), [
				'name' => $definition['name'],
				'type' => $definition['type'],
				'unit' => $definition['unit'],
				'yieldBasis' => $definition['yieldBasis'],
				'hasNote' => $definition['hasNote'] ? '1' : '0',
				'hasPhotos' => $definition['hasPhotos'] ? '1' : '0',
			], new \PropertyList('create'));

			$cCriterionChoice = CriterionChoiceLib::buildForCriterion($eCriterion, ['name' => $definition['choices']]);

			$built[$key] = [$eCriterion, $cCriterionChoice];

		}

		Criterion::model()->beginTransaction();

		$eTrialLocked = TrialLib::getForUpdate($eTrial);

		if($eTrialLocked->acceptCompose() === FALSE) {

			Criterion::model()->commit();
			Criterion::fail('create.started');
			return 0;

		}

		$cCriterion = Criterion::model()
			->select(['overall', 'name'])
			->whereTrial($eTrialLocked)
			->getCollection();

		$built = array_intersect_key($built, self::getProposed($eTrialLocked, $cCriterion));

		// toFqn() ne confond pas tout ce que confond la collation du UNIQUE (« ß » et « ss ») : la
		// base juge, nom par nom, avant toute écriture.
		$built = array_filter($built, fn(array $criterion) => Criterion::model()
			->whereTrial($eTrialLocked)
			->whereName($criterion[0]['name'])
			->exists() === FALSE);

		if($built === []) {

			Criterion::model()->commit();
			Criterion::fail('proposed.carried');
			return 0;

		}

		$remaining = TrialSetting::CRITERIA_MAX - $eTrialLocked['criteria'];

		if(count($built) > $remaining) {

			Criterion::model()->commit();
			Criterion::fail('proposed.max', ['value' => max(0, $remaining)]);
			return 0;

		}

		$position = $eTrialLocked['criteria'];

		foreach($built as [$eCriterion, $cCriterionChoice]) {

			$eCriterion['position'] = $position++;

			parent::create($eCriterion);
			CriterionChoiceLib::saveForCriterion($eCriterion, $cCriterionChoice);

		}

		Criterion::model()->commit();

		return count($built);

	}

	/**
	 * L'état et le plafond se lisent sur l'essai relu sous verrou, que son démarrage prend aussi : un
	 * essai démarré depuis la page ne reçoit plus de critère, et deux ajouts simultanés au quinzième
	 * n'en font pas seize. Les choix, construits par `CriterionChoiceLib::buildForCriterion()`,
	 * s'écrivent dans la même transaction.
	 */
	public static function create(Criterion $e, \Collection $cCriterionChoice = new \Collection()): void {

		$e->expects(['trial']);

		Criterion::model()->beginTransaction();

		$eTrialLocked = TrialLib::getForUpdate($e['trial']);

		if($eTrialLocked->acceptCompose() === FALSE) {

			Criterion::model()->commit();
			Criterion::fail('create.started');
			return;

		}

		if($eTrialLocked['criteria'] >= TrialSetting::CRITERIA_MAX) {

			Criterion::model()->commit();
			Criterion::fail('trial.max');
			return;

		}

		$e['position'] = $eTrialLocked['criteria'];

		try {
			parent::create($e);
		} catch(\DuplicateException) {

			Criterion::model()->commit();
			Criterion::fail('name.duplicate');
			return;

		}

		CriterionChoiceLib::saveForCriterion($e, $cCriterionChoice);

		Criterion::model()->commit();

	}

	public static function createOverall(Trial $eTrial): void {

		$eCriterion = new Criterion([
			'trial' => $eTrial,
			'type' => Criterion::RATING,
			'overall' => TRUE,
			'reference' => new \reference\PlantCriterion(),
			'name' => NULL,
			'unit' => NULL,
			'position' => 0,
		]);

		parent::create($eCriterion);

	}

	/**
	 * Les critères communs de l'espèce, dans l'ordre où les fermes les suivent, tant qu'il reste de la
	 * place sous le plafond. Un critère que l'essai porte déjà sous le même nom est passé : c'est le
	 * même, écrit par le groupe.
	 *
	 * `$eTrialLocked` est l'essai relu sous verrou par l'appelant, dans sa transaction.
	 */
	public static function createCommon(Trial $eTrialLocked): void {

		$ids = $eTrialLocked['plant']['criteria'];

		if($ids === []) {
			return;
		}

		$cPlantCriterion = \reference\PlantCriterionLib::getByIds($ids, ['id', 'name', 'status'], index: 'id');

		$position = $eTrialLocked['criteria'];

		foreach($ids as $id) {

			if($position >= TrialSetting::CRITERIA_MAX) {
				return;
			}

			if(
				$cPlantCriterion->offsetExists($id) === FALSE or
				$cPlantCriterion[$id]['status'] !== \reference\PlantCriterion::ACTIVE
			) {
				continue;
			}

			$eCriterion = new Criterion([
				'trial' => $eTrialLocked,
				'type' => Criterion::RATING,
				'overall' => FALSE,
				'reference' => $cPlantCriterion[$id],
				'name' => $cPlantCriterion[$id]['name'],
				'unit' => NULL,
				'position' => $position,
			]);

			try {
				parent::create($eCriterion);
				$position++;
			} catch(\DuplicateException) {
			}

		}

	}

	/**
	 * Un critère passé à un autre type perd ses choix : la collection construite est alors vide.
	 */
	public static function update(Criterion $e, array $properties, \Collection $cCriterionChoice = new \Collection()): void {

		Criterion::model()->beginTransaction();

		try {
			parent::update($e, $properties);
		} catch(\DuplicateException) {

			Criterion::model()->commit();
			Criterion::fail('name.duplicate');
			return;

		}

		CriterionChoiceLib::saveForCriterion($e, $cCriterionChoice);

		Criterion::model()->commit();

	}

	/**
	 * L'essai se verrouille d'abord, comme pour sa clôture (`TrialLib::close()`) et pour toute écriture
	 * de case (`ParticipantLib::getForUpdate()`) : un retrait validé pendant la clôture n'efface rien
	 * après elle, et une case ne s'écrit pas sur un critère qui part. L'état et le rang se relisent sous
	 * ce verrou : un autre retrait du même essai a pu faire reculer le critère depuis la page.
	 */
	public static function delete(Criterion $e): void {

		$e->expects(['id', 'trial', 'position']);

		Criterion::model()->beginTransaction();

		$e['trial'] = TrialLib::getForUpdate($e['trial']);

		// Déjà retiré par un autre geste : il n'y a plus rien à effacer.
		if(Criterion::model()->reloadForUpdate($e, ['position', 'overall']) === FALSE) {

			Criterion::model()->commit();
			return;

		}

		if($e->acceptDelete() === FALSE) {

			Criterion::model()->commit();
			Criterion::fail('trial.closed');
			return;

		}

		PhotoLib::deleteByCriterion($e);
		ValueLib::deleteByCriterion($e);
		CriterionChoiceLib::deleteByCriterion($e);

		parent::delete($e);
		self::closePosition($e);

		Criterion::model()->commit();

		\media\MediaLib::deleteFiles();

	}

	/**
	 * Lu sous le verrou de l'essai par l'écriture d'une photo : un critère retiré depuis la construction
	 * de la saisie ne reçoit rien.
	 */
	public static function existAll(Trial $eTrial, array $ids): bool {
		return (count(self::getIdsCarried($eTrial, $ids)) === count(array_unique($ids)));
	}

	/**
	 * Les critères que l'essai porte encore, parmi ceux-ci. Lu sous son verrou par l'écriture des cases,
	 * que le retrait d'un critère n'empêche pas de se poser sur les autres.
	 */
	public static function getIdsCarried(Trial $eTrial, array $ids): array {

		if($ids === []) {
			return [];
		}

		return Criterion::model()
			->select('id')
			->whereTrial($eTrial)
			->whereId('IN', array_unique($ids))
			->getCollection()
			->getIds();

	}

	// Du dernier au premier : chaque retrait recule les suivants d'un rang, et ceux qui restent à
	// retirer, déjà lus avec leur position, sont tous avant lui.
	public static function deleteCommon(Trial $eTrial): void {

		$cCriterion = Criterion::model()
			->select(['id', 'trial', 'position', 'overall'])
			->whereTrial($eTrial)
			->whereReference('!=', NULL)
			->sort(['position' => SORT_DESC])
			->getCollection();

		foreach($cCriterion as $eCriterion) {
			self::delete($eCriterion);
		}

	}

	// Après les participants, qui ont emporté les cases et les photos : il ne reste que les critères et leurs choix, qui
	// partent en masse comme FunderLib::deleteByTrial(), sans recul de position sur un essai qui disparaît.
	public static function deleteByTrial(Trial $eTrial): void {

		$cCriterion = Criterion::model()
			->select('id')
			->whereTrial($eTrial)
			->getCollection();

		if($cCriterion->empty()) {
			return;
		}

		CriterionChoiceLib::deleteByCriteria($cCriterion);

		Criterion::model()
			->whereTrial($eTrial)
			->delete();

	}

	// Une écriture de masse et non une ligne : toutes les places qui suivent le critère retiré
	// reculent d'un rang, et les positions restent de 0 à n-1.
	private static function closePosition(Criterion $e): void {

		Criterion::model()
			->whereTrial($e['trial'])
			->wherePosition('>', $e['position'])
			->update([
				'position' => new \Sql('position - 1')
			]);

	}

	/**
	 * La liste entière, renumérotée de 0 à n-1 et non déplacée ligne à ligne : la poignée dépose
	 * une ligne n'importe où, et une liste partielle ou étrangère à l'essai est refusée. La note
	 * globale ouvre toujours la liste : elle se retire de l'ordre posté, que l'écran envoie sans
	 * elle, et se repose en tête, quelle que soit la place qu'un envoi lui donne.
	 */
	public static function updatePositions(Trial $eTrial, array $ids): void {

		$ids = array_map(intval(...), $ids);

		Criterion::model()->beginTransaction();

		TrialLib::getForUpdate($eTrial);

		$cCriterion = Criterion::model()
			->select(['id', 'position', 'overall'])
			->whereTrial($eTrial)
			->getCollection(index: 'id');

		$idsOverall = $cCriterion->find(fn(Criterion $e) => $e['overall'])->getIds();
		$idsOther = array_values(array_diff($ids, $idsOverall));

		if(
			count($idsOther) !== $cCriterion->count() - count($idsOverall) or
			count(array_unique($idsOther)) !== count($idsOther) or
			array_diff($idsOther, $cCriterion->getIds()) !== []
		) {

			Criterion::model()->commit();
			Trial::fail('positions');
			return;

		}

		foreach(array_merge($idsOverall, $idsOther) as $position => $id) {

			$eCriterion = $cCriterion[$id];
			$eCriterion['position'] = $position;

			Criterion::model()
				->select(['position'])
				->update($eCriterion);

		}

		Criterion::model()->commit();

	}

}
?>
