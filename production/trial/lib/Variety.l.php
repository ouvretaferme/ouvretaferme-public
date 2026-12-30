<?php
namespace trial;

/**
 * Les variétés d'un essai, rangées de 0 à n-1.
 *
 * Un refus sous verrou rend la main par commit() et non par rollBack() : rien n'est encore écrit,
 * et rollBack() vide toute la pile des transactions (`ModuleModel::rollBack()`), celle de l'appelant
 * comprise.
 */
class VarietyLib extends VarietyCrud {

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['name'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['name'];
	}

	public static function getByTrial(Trial $eTrial): \Collection {

		return Variety::model()
			->select(Variety::getSelection())
			->whereTrial($eTrial)
			->sort(['position' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection(index: 'id');

	}

	/**
	 * Les variétés du référentiel que l'essai porte déjà : la recherche ne les propose plus.
	 */
	public static function getReferencesByTrial(Trial $eTrial): array {

		return Variety::model()
			->select('reference')
			->whereTrial($eTrial)
			->whereReference('!=', NULL)
			->getColumn('reference')
			->getIds();

	}

	/**
	 * La variété du référentiel de l'espèce que désigne ce nom, sous l'une de ses graphies, ou un nom
	 * libre. Le nom se cherche ici et ne se poste pas : choisir dans la liste ou taper le nom mènent à
	 * la même variété, et un identifiant posté n'a pas à être borné à l'espèce de l'essai.
	 *
	 * Le nom retenu est celui du référentiel : « noire de crimee » devient « Noire de Crimée ».
	 */
	public static function prepareReference(Variety $e, \reference\Plant $ePlant): void {

		$ePlantVariety = \reference\PlantVarietyNameLib::getVarietyByReference($ePlant, $e['name']);

		$e['reference'] = $ePlantVariety;

		if($ePlantVariety->notEmpty()) {
			$e['name'] = $ePlantVariety['name'];
		}

	}

	/**
	 * L'état et le plafond se lisent sur l'essai relu sous verrou, que son démarrage prend aussi : un
	 * essai démarré depuis la page ne reçoit plus de variété, et deux ajouts simultanés à la trentième
	 * n'en font pas trente et une. L'espèce s'y relit avec eux (`Trial::acceptCreateVariety()`).
	 */
	public static function create(Variety $e): void {

		$e->expects(['trial', 'name']);

		Variety::model()->beginTransaction();

		$eTrialLocked = TrialLib::getForUpdate($e['trial']);

		if($eTrialLocked->acceptCompose() === FALSE) {

			Variety::model()->commit();
			Variety::fail('create.started');
			return;

		}

		if($eTrialLocked['varieties'] >= TrialSetting::VARIETIES_MAX) {

			Variety::model()->commit();
			Variety::fail('trial.max');
			return;

		}

		if($eTrialLocked['plant']['status'] !== \reference\Plant::ACTIVE) {

			Variety::model()->commit();
			Variety::fail('plant.missing');
			return;

		}

		self::prepareReference($e, $eTrialLocked['plant']);

		$e['position'] = $eTrialLocked['varieties'];

		try {
			parent::create($e);
		} catch(\DuplicateException) {

			Variety::model()->commit();
			Variety::fail('name.duplicate');
			return;

		}

		Variety::model()->commit();

	}

	/**
	 * Un renommage relit la référence : renommée vers une variété du référentiel, elle s'y rattache,
	 * renommée vers un nom inconnu, elle devient un nom libre.
	 */
	public static function update(Variety $e, array $properties): void {

		if(in_array('name', $properties, TRUE)) {

			$e->expects(['trial' => ['plant']]);

			self::prepareReference($e, $e['trial']['plant']);
			$properties[] = 'reference';

		}

		try {
			parent::update($e, $properties);
		} catch(\DuplicateException) {
			Variety::fail('name.duplicate');
		}

	}

	/**
	 * Sous le verrou de l'essai, que son lancement prend aussi : l'état et le rang se relisent, un autre
	 * retrait du même essai ayant pu faire reculer la variété depuis la page.
	 */
	public static function delete(Variety $e): void {

		$e->expects(['id', 'trial', 'position']);

		Variety::model()->beginTransaction();

		$e['trial'] = TrialLib::getForUpdate($e['trial']);

		// Déjà retirée par un autre geste : il n'y a plus rien à effacer.
		if(Variety::model()->reloadForUpdate($e, ['position']) === FALSE) {

			Variety::model()->commit();
			return;

		}

		if($e->acceptDelete() === FALSE) {

			Variety::model()->commit();
			Variety::fail('trial.started');
			return;

		}

		parent::delete($e);

		// Une écriture de masse et non une ligne : toutes les places qui suivent la variété retirée
		// reculent d'un rang, et les positions restent de 0 à n-1.
		Variety::model()
			->whereTrial($e['trial'])
			->wherePosition('>', $e['position'])
			->update([
				'position' => new \Sql('position - 1')
			]);

		Variety::model()->commit();

	}

	// En dernier, et en masse comme FunderLib::deleteByTrial() : rien ne pointe plus sur les variétés d'un essai qui
	// disparaît, et leurs positions n'ont plus à reculer.
	public static function deleteByTrial(Trial $eTrial): void {

		Variety::model()
			->whereTrial($eTrial)
			->delete();

	}

	/**
	 * La liste entière, renumérotée de 0 à n-1 et non déplacée ligne à ligne : la poignée dépose
	 * une ligne n'importe où, et une liste partielle ou étrangère à l'essai est refusée.
	 */
	public static function updatePositions(Trial $eTrial, array $ids): void {

		$ids = array_map(intval(...), $ids);

		Variety::model()->beginTransaction();

		TrialLib::getForUpdate($eTrial);

		$cVariety = Variety::model()
			->select(['id', 'position'])
			->whereTrial($eTrial)
			->getCollection(index: 'id');

		if(
			count($ids) !== $cVariety->count() or
			count(array_unique($ids)) !== count($ids) or
			array_diff($ids, $cVariety->getIds()) !== []
		) {

			Variety::model()->commit();
			Trial::fail('positions');
			return;

		}

		foreach($ids as $position => $id) {

			$eVariety = $cVariety[$id];
			$eVariety['position'] = $position;

			Variety::model()
				->select(['position'])
				->update($eVariety);

		}

		Variety::model()->commit();

	}

}
?>
