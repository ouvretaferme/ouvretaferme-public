<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * « Supprimer les prix personnalisés » d'un client (`selling/grid:doDeleteByCustomer`) ou d'un groupe
 * (`selling/grid:doDeleteByGroup`), par leur page : ni les prix d'un autre client ou d'un autre groupe sur le même
 * produit, ni ceux du groupe d'un client ou d'un client du groupe ne partent.
 *
 * Lancement : dev/test package=selling file=GridDelete
 */
class GridDeleteTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new GridModel();
	}

	public function testPageDeletesThePricesOfACustomer(): void {

		$eCustomer = $this->getCustomerInGroup();
		$eCustomerOther = $this->getCustomerOther();
		$eCustomerGroup = $this->getCustomerGroup();

		$this->createGrid($eCustomer, $this->getProduct(), 4.1);
		$this->createGrid($eCustomer, $this->getProductOther(), 4.2);
		$this->createGrid($eCustomerOther, $this->getProduct(), 4.3);
		$this->createGrid($eCustomerGroup, $this->getProduct(), 4.4);

		$this->assertEquals([4.1, 4.2], $this->getPrices($eCustomer), 'contrôle du décor : le client a un prix sur deux produits');

		$this->post('doDeleteByCustomer', $eCustomer);

		$this->assertEquals([], $this->getPrices($eCustomer), 'le client n\'a plus de prix personnalisé');
		$this->assertEquals([4.3], $this->getPrices($eCustomerOther), 'l\'autre client garde le sien sur le même produit');
		$this->assertEquals([4.4], $this->getPrices($eCustomerGroup), 'le groupe du client aussi');

	}

	public function testPageDeletesThePricesOfAGroup(): void {

		$eCustomer = $this->getCustomerInGroup();
		$eCustomerGroup = $this->getCustomerGroup();

		// Sans build() : il refuserait une virgule dans le nom, que le décor n'a pas
		$eCustomerGroupOther = new CustomerGroup([
			'structure' => $this->eStructure,
			'name' => 'Autre groupe du décor '.uniqid(),
			'type' => CustomerGroup::PRIVATE,
		]);

		CustomerGroupLib::create($eCustomerGroupOther);

		$this->createGrid($eCustomerGroup, $this->getProduct(), 4.1);
		$this->createGrid($eCustomerGroup, $this->getProductOther(), 4.2);
		$this->createGrid($eCustomerGroupOther, $this->getProduct(), 4.3);
		$this->createGrid($eCustomer, $this->getProduct(), 4.4);

		$this->assertEquals([4.1, 4.2], $this->getPrices($eCustomerGroup), 'contrôle du décor : le groupe a un prix sur deux produits');

		$this->post('doDeleteByGroup', $eCustomerGroup);

		$this->assertEquals([], $this->getPrices($eCustomerGroup), 'le groupe n\'a plus de prix personnalisé');
		$this->assertEquals([4.3], $this->getPrices($eCustomerGroupOther), 'l\'autre groupe garde le sien sur le même produit');
		$this->assertEquals([4.4], $this->getPrices($eCustomer), 'le client du groupe aussi');

	}

	/** Un prix personnalisé ne s'écrit que par qui gère la structure : la vente seule n'en efface pas, client compris. */
	public function testSellerCannotDeleteThePrices(): void {

		$eCustomer = $this->getCustomerInGroup();

		$this->createGrid($eCustomer, $this->getProduct(), 4.1);

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.f1.observateur@example.org')
			->get();

		// Sans build() : le rôle n'a qu'un nom à vérifier, posé par le test, et ses droits sont le cas éprouvé
		$eRole = new \structure\Role([
			'name' => 'zzTest '.uniqid(),
			'fqn' => NULL,
			'structure' => $this->eStructure,
			'admin' => FALSE,
			'planning' => \structure\Role::DENIED,
			'selling' => TRUE,
		]);

		\structure\RoleLib::create($eRole);

		$eMember = \structure\MemberLib::getByUserAndStructure($eUser, $this->eStructure);

		$this->assertDecorPresent($eMember->notEmpty(), 'le compte d\'observateur est membre de la structure du décor');

		$eMember['role'] = $eRole;

		\structure\MemberLib::update($eMember, ['role']);
		\structure\MemberLib::clearCache();

		$thrown = $this->replayPage('selling/customer', '/client/{id}', 'GET', $eUser, ['id' => (string)$eCustomer['id']]);

		$this->assertTrue($thrown instanceof \ViewAction, 'la vente ouvre la fiche du client ('.$this->describeThrown($thrown).')');

		$thrown = $this->replayPage('selling/grid', 'doDeleteByCustomer', 'POST', $eUser, ['id' => (string)$eCustomer['id']]);

		$this->assertTrue($thrown instanceof \NotAllowedAction, 'elle n\'efface pas ses prix ('.$this->describeThrown($thrown).')');
		$this->assertEquals([4.1], $this->getPrices($eCustomer), 'le prix personnalisé est resté');

		\structure\RoleLib::deleteCache($this->eStructure);
		\structure\MemberLib::clearCache();

	}

	private function post(string $action, Customer|CustomerGroup $e): void {

		$thrown = $this->replayPage('selling/grid', $action, 'POST', $this->getAdmin(), ['id' => (string)$e['id']]);

		$this->assertTrue($thrown instanceof \ReloadLayerAction, $action.' passe ('.$this->describeThrown($thrown).')');

	}

	/** Un prix personnalisé posé par l'API, le geste réel. */
	private function createGrid(Customer|CustomerGroup $e, \product\Product $eProduct, float $price): void {

		$create = $this->callApi('POST', 'customerPrice', body: [
			'customer' => ($e instanceof Customer) ? $e['id'] : NULL,
			'group' => ($e instanceof CustomerGroup) ? $e['id'] : NULL,
			'product' => $eProduct['id'],
			'price' => $price,
			'priceInitial' => NULL,
		]);

		$this->assertEquals(201, $create['status'], 'le prix personnalisé du décor est créé');

	}

	/** @return float[] */
	private function getPrices(Customer|CustomerGroup $e): array {

		if($e instanceof Customer) {
			Grid::model()->whereCustomer($e);
		} else {
			Grid::model()->whereGroup($e);
		}

		return Grid::model()
			->select(['price'])
			->sort(['price' => SORT_ASC])
			->getCollection()
			->getColumn('price');

	}

}
?>
