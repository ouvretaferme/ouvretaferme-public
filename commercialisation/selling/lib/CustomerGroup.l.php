<?php
namespace selling;

class CustomerGroupLib extends CustomerGroupCrud {

	use \ModuleDeferred;

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['name', 'color', 'type'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['name', 'color'];
	}

	/** Comme pour les clients (`CustomerLib::getForRestrictions()`), un groupe supprimé est rendu avec son seul identifiant. */
	public static function getForRestrictions(array $groups): \Collection {

		$cCustomerGroup = self::getByIds($groups, sort: ['name' => SORT_ASC]);

		foreach(array_diff($groups, $cCustomerGroup->getIds()) as $group) {
			$cCustomerGroup[] = new CustomerGroup(['id' => $group]);
		}

		return $cCustomerGroup;

	}

	public static function getRestrictedByCollection(\Collection $c): \Collection {

		$groups = array_merge(...$c->getColumn('limitGroups'), ...$c->getColumn('excludeGroups'));

		return CustomerGroup::model()
			->select(CustomerGroup::getSelection())
			->whereId('IN', $groups)
			->getCollection(NULL, NULL, 'id');

	}

	public static function getFromQuery(string $query, \structure\Structure $eStructure, ?string $type, ?array $properties = []): \Collection {

		if($query !== '') {
			// Un % ou un _ de la saisie se cherche tel quel, et non comme un joker qui rendrait tous les groupes
			CustomerGroup::model()->whereName('LIKE', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query).'%');
		}

		return CustomerGroup::model()
			->select($properties ?: CustomerGroup::getSelection())
			->whereStructure($eStructure)
			->whereType($type, if: $type !== NULL)
			->getCollection()
			->sort('name', natural: TRUE);

	}

	public static function deferred(\structure\Structure $eStructure): \Collection {

		$callback = fn() => CustomerGroup::model()
			->select([
				'id', 'name', 'color'
			])
			->whereStructure($eStructure)
			->getCollection(index: 'id');

		return self::getCache($eStructure['id'], $callback);

	}

	public static function getByStructure(\structure\Structure $eStructure, mixed $id = NULL, ?string $index = 'id'): \Collection|CustomerGroup {

		$expects = 'collection';

		if($id !== NULL) {
			$expects = 'element';
			CustomerGroup::model()->whereId($id);
		}

		CustomerGroup::model()
			->select(CustomerGroup::getSelection())
			->whereStructure($eStructure)
			->sort(['name' => SORT_ASC]);

		if($expects === 'element') {
			return CustomerGroup::model()->get();
		} else {
			return CustomerGroup::model()->getCollection(NULL, NULL, $index);
		}

	}


	public static function countByStructure(\structure\Structure $eStructure): int {

		return CustomerGroup::model()
			->whereStructure($eStructure)
			->count();

	}

	public static function getForManage(\structure\Structure $eStructure): \Collection|CustomerGroup {

		CustomerGroup::model()
			->select([
				'prices' => Grid::model()
					->group(['group'])
					->delegateProperty('group', new \Sql('COUNT(*)', 'int'), fn($value) => $value ?? 0)
			]);

		$cCustomerGroup = self::getByStructure($eStructure);

		foreach($cCustomerGroup as $eCustomerGroup) {
			$eCustomerGroup['customers'] = CustomerLib::countByGroup($eCustomerGroup);
		}

		return $cCustomerGroup;

	}

	public static function create(CustomerGroup $e): void {

		try {
			CustomerGroup::model()->insert($e);
		} catch(\DuplicateException) {
			CustomerGroup::fail('name.duplicate');
		}

	}

	public static function update(CustomerGroup $e, array $properties): void {

		try {
			parent::update($e, $properties);
		} catch(\DuplicateException) {
			CustomerGroup::fail('name.duplicate');
		}

	}

	public static function delete(CustomerGroup $e): void {

		$e->expects(['id', 'structure']);

		CustomerGroup::model()->beginTransaction();

			Customer::model()
				->whereStructure($e['structure'])
				->where('JSON_CONTAINS('.Customer::model()->field('groups').', \''.$e['id'].'\')')
				->update([
					'groups' => new \Sql(Customer::model()->pdo()->api->jsonRemove('groups', $e['id']))
				]);

			Grid::model()
				->whereGroup($e)
				->delete();

			CampaignLib::detachGroup($e);

			\catalog\OfferLib::dissociateGroup($e);
			\payment\MethodLib::dissociateGroup($e);
			\shop\ShopLib::dissociateGroup($e);

			parent::delete($e);

		CustomerGroup::model()->commit();

	}

	/**
	 * Comme pour les clients (`CustomerLib::buildCollection()`), une liste dont aucun groupe n'est gardé se refuse, et un
	 * groupe supprimé que la liste enregistrée, `$groupsSaved`, porte encore y reste tant qu'il est renvoyé.
	 */
	public static function buildCollection(\Element $e, mixed &$groups, bool $checkType, array $groupsSaved): bool {

		$e->expects(['structure']);

		if($checkType) {
			$e->expects(['type']);
		}

		$isEmpty = ($groups === []);
		$groupsPosted = (array)($groups ?? []);

		$groups = \selling\CustomerGroup::model()
			->select('id')
			->whereId('IN', $groupsPosted)
			->whereStructure($e['structure'])
			->whereType(fn() => $e['type'], if: $checkType)
			->getColumn('id');

		$groupsMissing = array_filter(array_diff($groupsSaved, $groups), fn(int $group): bool => (
			in_array($group, $groupsPosted, TRUE) or
			in_array((string)$group, $groupsPosted, TRUE)
		));

		if($groupsMissing !== []) {
			$groups = array_merge($groups, array_diff($groupsMissing, self::getByIds($groupsMissing, ['id'])->getIds()));
		}

		return ($isEmpty or $groups !== []);

	}

}
?>
