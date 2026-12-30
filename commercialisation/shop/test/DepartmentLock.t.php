<?php
namespace shop;

/**
 * La position d'un rayon se lit parmi les rayons de sa boutique, et aucun index unique ne la garde
 * (`DepartmentLib::create()`, `incrementPosition()`, `delete()`) : deux gestes simultanés liraient chacun
 * les positions d'avant l'écriture de l'autre, et en poseraient deux égales que `incrementPosition()` ne
 * départage plus. Chaque geste prend d'abord la ligne de la boutique (`DepartmentLib::getPositionLock()`),
 * puis lit les rayons derrière ce verrou.
 *
 * Un verrou ne se voit pas d'un seul processus : le cas capture les requêtes du geste (`\Database::capture()`)
 * et cherche la lecture verrouillante de la boutique avant la première requête sur ses rayons.
 *
 * Lancement : dev/test package=shop file=DepartmentLock
 */
class DepartmentLockTest extends \catalog\CatalogFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F2;

	const VAT = 'FR_VAT_NORMAL';

	protected function getTransactionModel(): \ModuleModel {
		return new ShopModel();
	}

	public function testCreateCountsUnderShopLock(): void {

		$eShop = $this->createShop('Boutique des rayons verrouillés');

		$this->createDepartment($eShop);

		$queries = \Database::capture(fn() => $this->createDepartment($eShop));

		$this->assertLockedBeforeDepartments($queries, $eShop, 'la création compte les rayons sous le verrou de la boutique');

	}

	public function testIncrementReadsUnderShopLock(): void {

		$eShop = $this->createShop('Boutique des rayons verrouillés');

		$this->createDepartment($eShop);
		$eDepartment = $this->createDepartment($eShop);

		$queries = \Database::capture(fn() => DepartmentLib::incrementPosition($eDepartment, -1));

		$this->assertLockedBeforeDepartments($queries, $eShop, 'le déplacement lit les positions sous le verrou de la boutique');

	}

	public function testDeleteReordersUnderShopLock(): void {

		$eShop = $this->createShop('Boutique des rayons verrouillés');

		$eDepartment = $this->createDepartment($eShop);
		$this->createDepartment($eShop);

		$queries = \Database::capture(fn() => DepartmentLib::delete($eDepartment));

		$this->assertLockedBeforeDepartments($queries, $eShop, 'la suppression renumérote sous le verrou de la boutique');

	}

	private function assertLockedBeforeDepartments(array $queries, Shop $eShop, string $message): void {

		$lock = $this->findLock($queries, $eShop);
		$department = $this->findQuery($queries, fn(string $query) => str_contains($query, '`'.Department::model()->getTable().'`'));

		$this->assertTrue($lock !== NULL and $department !== NULL and $lock < $department, $message.' : '.json_encode($queries));

	}

	private function createDepartment(Shop $eShop): Department {

		$eDepartment = new Department([
			'shop' => $eShop,
			'name' => 'Rayon du décor '.uniqid(),
			'icon' => NULL
		]);

		DepartmentLib::create($eDepartment);

		return $eDepartment;

	}

}
?>
