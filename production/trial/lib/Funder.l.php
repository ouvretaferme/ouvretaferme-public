<?php
namespace trial;

/**
 * Les financeurs d'un essai, au plus `TrialSetting::FUNDERS_MAX`. Un financeur ajouté s'enregistre tout de
 * suite (`create()`), pour que son logo, qui s'écrit sur un financeur enregistré, se dépose aussitôt. Leurs
 * noms et leur ordre s'écrivent ensuite avec l'essai (`buildForTrial()`, puis `saveForTrial()`).
 */
class FunderLib extends FunderCrud {

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['name'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['name'];
	}

	public static function getByTrial(Trial $eTrial): \Collection {

		return Funder::model()
			->select(Funder::getSelection())
			->whereTrial($eTrial)
			->sort(['position' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection(index: 'id');

	}

	/**
	 * Le financeur ajouté prend la dernière place. Le plafond et le nom se relisent sous le verrou de l'essai : deux
	 * ajouts simultanés passent l'un après l'autre, et le second envoi d'un même ajout trouve le nom déjà pris au lieu
	 * de créer le financeur deux fois.
	 */
	public static function create(Funder $e): void {

		$e->expects(['trial']);

		Trial::model()->beginTransaction();

		// L'essai a été jugé avant la transaction (`funder.p.php`) : un essai supprimé depuis ne reçoit rien. Une
		// clôture ne ferme pas la présentation, que l'auteur écrit aussi sur un essai clôturé (`TrialLib::update()`).
		if(Trial::model()->reloadForUpdate($e['trial'], ['status']) === FALSE) {

			Trial::model()->commit();
			Funder::fail('trial.check');
			return;

		}

		$cFunder = self::getByTrial($e['trial']);
		$count = $cFunder->count();

		if($count >= TrialSetting::FUNDERS_MAX) {

			Trial::model()->commit();
			Funder::fail('trial.max');
			return;

		}

		// La même règle que l'enregistrement du panneau (`acceptNames()`), que la collation ne suit pas sur un accent
		// décomposé.
		if(in_array(\plant\VarietyLib::getNameKey($e['name']), array_map(\plant\VarietyLib::getNameKey(...), $cFunder->getColumn('name')), TRUE)) {

			Trial::model()->commit();
			Funder::fail('name.duplicate');
			return;

		}

		$e['position'] = $count;

		parent::create($e);

		Trial::model()->commit();

	}

	/**
	 * Construit les financeurs postés avec l'essai, un par rang, dans l'ordre du formulaire, qui est celui de la
	 * poignée : `id[<rang>]` et `name[<rang>]`. Un financeur ne part que si le formulaire le dit retiré
	 * (`removed[]`, posé par `TrialFunderForm.remove()`) : un formulaire resté ouvert ne connaît pas celui qu'un autre
	 * a ajouté depuis, qui garde sa place derrière les rangs postés. Un rang dont le financeur n'est plus sur l'essai
	 * (retiré ailleurs) ne se relève pas. Un nom tapé dans la ligne d'ajout sans l'avoir ajouté (`new`) compte comme
	 * un financeur de plus. Rendue : tous les financeurs de l'essai, le retiré marqué `removed`, et le nouveau.
	 */
	public static function buildForTrial(Trial $eTrial, array $input): \Collection {

		$names = $input['name'] ?? [];
		$ids = $input['id'] ?? [];
		$removed = $input['removed'] ?? [];
		$new = $input['new'] ?? '';

		if(
			is_array($names) === FALSE or
			is_array($ids) === FALSE or
			is_array($removed) === FALSE or
			is_string($new) === FALSE
		) {
			throw new \NotExpectedAction('Funders');
		}

		$cFunderExisting = self::getByTrial($eTrial);
		$removed = array_map(intval(...), $removed);

		foreach($cFunderExisting as $eFunder) {
			$eFunder['removed'] = in_array($eFunder['id'], $removed, TRUE);
		}

		$cFunder = new \Collection();
		$position = 0;

		foreach(array_keys($ids) as $index) {

			$id = (int)$ids[$index];

			if($cFunder->offsetExists($id)) {
				throw new \NotExpectedAction('Funder');
			}

			if(
				$cFunderExisting->offsetExists($id) === FALSE or
				$cFunderExisting[$id]['removed']
			) {
				continue;
			}

			$eFunder = $cFunderExisting[$id];
			$eFunder->buildIndex(self::getPropertiesUpdate(), $input, $index);
			$eFunder['position'] = $position++;

			$cFunder[$id] = $eFunder;

		}

		foreach($cFunderExisting as $id => $eFunder) {

			if($cFunder->offsetExists($id)) {
				continue;
			}

			if($eFunder['removed'] === FALSE) {
				$eFunder['position'] = $position++;
			}

			$cFunder[$id] = $eFunder;

		}

		if(trim($new) !== '') {

			$eFunder = new Funder(['trial' => $eTrial, 'removed' => FALSE]);
			$eFunder->build(self::getPropertiesCreate(), ['name' => $new]);
			$eFunder['position'] = $position++;

			$cFunder[] = $eFunder;

		}

		if($position > TrialSetting::FUNDERS_MAX) {
			Funder::fail('trial.max');
		}

		return $cFunder;

	}

	/**
	 * Les noms qu'aura l'essai après l'écriture de `$cFunder` sont distincts : ceux des financeurs construits qui
	 * restent, renommés compris, et ceux qu'un autre panneau a ajoutés depuis. Deux noms sont le même quand la
	 * clé de `\plant\VarietyLib::getNameKey()` les confond, sans casse ni accent, comme pour l'ajout seul (`create()`), et la ponctuation
	 * les distingue. Appelé sous le verrou de l'essai.
	 */
	public static function acceptNames(Trial $eTrial, \Collection $cFunder): bool {

		$names = [];

		// Par les ids des financeurs enregistrés : le nouveau prend dans la collection une clé que la base peut
		// avoir donnée depuis à un autre.
		$ids = $cFunder->find(fn(Funder $eFunder) => $eFunder->exists())->getIds();

		foreach(self::getByTrial($eTrial) as $eFunder) {
			if(in_array($eFunder['id'], $ids, TRUE) === FALSE) {
				$names[] = \plant\VarietyLib::getNameKey($eFunder['name']);
			}
		}

		foreach($cFunder as $eFunder) {
			if($eFunder['removed'] === FALSE) {
				$names[] = \plant\VarietyLib::getNameKey($eFunder['name']);
			}
		}

		return count($names) === count(array_unique($names));

	}

	/**
	 * Écrit les financeurs construits par `buildForTrial()` : un financeur retiré part, un financeur enregistré prend
	 * son nom et sa place, un nom tapé se crée. Appelé par `TrialLib::update()`, qui tient la transaction et le
	 * verrou de l'essai.
	 */
	public static function saveForTrial(Trial $eTrial, \Collection $cFunder): void {

		foreach($cFunder as $eFunder) {

			if($eFunder['removed']) {
				self::delete($eFunder);
			} else if($eFunder->exists()) {
				self::update($eFunder, ['name', 'position']);
			} else {
				$eFunder['trial'] = $eTrial;
				parent::create($eFunder);
			}

		}

	}

	// En masse : aucune ligne ne pointe sur un financeur, et un essai qui disparaît n'a plus de rang à tenir entre eux.
	public static function deleteByTrial(Trial $eTrial): void {

		Funder::model()
			->whereTrial($eTrial)
			->delete();

	}

}
?>
