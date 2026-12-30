<?php
namespace shop;

class DepartmentLib extends DepartmentCrud {

	use \util\PositionLib;

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['name', 'icon'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['name', 'icon'];
	}

	protected static function getPositionModel(\Element $e): DepartmentModel {
		return Department::model()->whereShop($e['shop']);
	}

	protected static function getPositionLock(\Element $e): Shop {
		return $e['shop'];
	}

	protected static function getPositionFirst(): int {
		return 1;
	}

	public static function getByShop(\shop\Shop $eShop): \Collection {

		return Department::model()
			->select(Department::getSelection())
			->whereShop($eShop)
			->sort(['position' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection(index: 'id');

	}

	/**
	 * La boutique d'un rayon, que la page ouvre avant de le lire : un rayon ne porte pas de structure, et ne se borne
	 * que par sa boutique. NULL pour un rayon qui n'existe pas.
	 */
	public static function getShopId(?int $id): ?int {

		$eDepartment = Department::model()
			->select('shop')
			->whereId($id)
			->get();

		return $eDepartment->empty() ? NULL : $eDepartment['shop']['id'];

	}

	public static function create(Department $e): void {

		Department::model()->beginTransaction();

		$e['position'] = self::getPositionNext($e);

		parent::create($e);

		Department::model()->commit();

	}

	public static function incrementPosition(Department $e, int $increment): void {
		self::swapPosition($e, $increment);
	}

	public static function delete(Department $e): void {

		$e->expects(['id', 'shop']);

		Department::model()->beginTransaction();

			self::lockPositions($e);

			Range::model()
				->whereShop($e['shop'])
				->whereDepartment($e)
				->update([
					'department' => NULL
				]);

			parent::delete($e);

			self::reorder($e['shop']);

		Department::model()->commit();

	}

	public static function reorder(\shop\Shop $eShop): void {
		self::renumberPositions(new Department(['shop' => $eShop]));
	}

}
?>
