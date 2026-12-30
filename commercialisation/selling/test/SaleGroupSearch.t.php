<?php
namespace selling;

/**
 * Le critère de groupe de clients de la liste des ventes (`SaleLib::getSalesByStructure()`, `group`) : il retient
 * les ventes des clients du groupe, et seulement celles-là.
 *
 * Lancement : dev/test package=selling file=SaleGroupSearch
 */
class SaleGroupSearchTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	private function createCustomer(array $groups): Customer {

		$eCustomer = new Customer([
			'structure' => $this->eStructure,
			'type' => Customer::PRIVATE,
			'destination' => Customer::COLLECTIVE,
			'name' => 'Zr'.strtr(uniqid(), '0123456789', 'ghijklmnop').' groupe',
			'email' => 'sale-group-'.uniqid().'@example.org',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
			'groups' => $groups,
		]);

		CustomerLib::create($eCustomer);

		return $eCustomer;

	}

	/**
	 * Une vente livrée du client, écrite à plat sans `build()` : la recherche ne lit que son client.
	 */
	private function createGroupSale(Customer $eCustomer): Sale {

		$eSale = new Sale([
			'structure' => $this->eStructure,
			'customer' => $eCustomer,
			'profile' => Sale::SALE,
			'type' => Sale::PRIVATE,
			'taxes' => Sale::INCLUDING,
			'hasVat' => FALSE,
			'items' => 1,
			'preparationStatus' => Sale::DELIVERED,
			'priceExcludingVat' => 10.00,
			'priceIncludingVat' => 10.00,
			'deliveredAt' => '2026-10-15',
			'paymentStatus' => Sale::PAID,
		]);

		Sale::model()->insert($eSale);

		return $eSale;

	}

	public function testGroup(): void {

		// Écrit à plat sans `build()` : le test veut un nom que la base ne connaît pas, que le formulaire accepterait aussi.
		$eCustomerGroup = new CustomerGroup([
			'structure' => $this->eStructure,
			'name' => 'Zr groupe '.uniqid(),
			'type' => CustomerGroup::PRIVATE,
		]);

		CustomerGroup::model()->insert($eCustomerGroup);

		$eCustomerIn = $this->createCustomer([$eCustomerGroup['id']]);
		$eCustomerOut = $this->createCustomer([]);

		$eSaleIn = $this->createGroupSale($eCustomerIn);
		$eSaleOut = $this->createGroupSale($eCustomerOut);

		$ids = SaleLib::getSalesByStructure($this->eStructure, search: new \Search(['group' => $eCustomerGroup['id']]))->getIds();

		$this->assertEquals([$eSaleIn['id']], $ids, 'la vente du client du groupe, et elle seule');

		$idsAll = SaleLib::getSalesByStructure($this->eStructure, search: new \Search(['customerName' => $eCustomerOut['name']]))->getIds();

		$this->assertEquals([$eSaleOut['id']], $idsAll, 'le client hors du groupe a bien sa vente');

	}

}
