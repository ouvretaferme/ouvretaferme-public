<?php
namespace selling;

/**
 * « Retirer du groupe » sur une sélection de clients (`customer:doUpdateGroupDissociateCollection`) retire le groupe de
 * chaque client coché, professionnel compris. Le filtre qui écarte les points de vente ne vaut que pour un groupe de
 * particuliers, comme à l'ajout : posé sur un groupe professionnel, il devenait `destination != 'collective'`, que
 * SQL tient pour inconnu sur la destination nulle d'un professionnel, et la page se rechargeait sans rien avoir retiré.
 *
 * Les groupes et les clients sont semés dans la transaction de la méthode, annulée au `tearDown()`.
 *
 * Lancement : dev/test package=selling file=CustomerGroupDissociate
 */
class CustomerGroupDissociateTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new CustomerModel();
	}

	public function testProCustomersLeaveProGroup(): void {

		$eCustomerGroup = $this->createGroup(Customer::PRO);

		$cCustomer = new \Collection();

		foreach([1, 2] as $number) {
			$eCustomer = $this->createCustomerInGroup(Customer::PRO, NULL, $eCustomerGroup);
			$cCustomer[$eCustomer['id']] = $eCustomer;
		}

		CustomerLib::dissociateGroup($cCustomer, $eCustomerGroup);

		foreach($cCustomer as $eCustomer) {
			$this->assertEquals([], $this->getGroups($eCustomer), 'le professionnel quitte le groupe');
		}

	}

	public function testPrivateCustomerLeavesPrivateGroup(): void {

		$eCustomerGroup = $this->createGroup(Customer::PRIVATE);

		$eCustomer = $this->createCustomerInGroup(Customer::PRIVATE, Customer::INDIVIDUAL, $eCustomerGroup);

		CustomerLib::dissociateGroup(new \Collection([$eCustomer['id'] => $eCustomer]), $eCustomerGroup);

		$this->assertEquals([], $this->getGroups($eCustomer), 'le particulier quitte le groupe');

	}

	private function createGroup(string $type): CustomerGroup {

		$eCustomerGroup = new CustomerGroup([
			'structure' => $this->eStructure,
			'name' => 'zzGroupDissociate'.$type,
			'color' => '#336699',
			'type' => $type,
		]);

		CustomerGroupLib::create($eCustomerGroup);

		return $eCustomerGroup;

	}

	/** La destination nulle d'un professionnel est celle que pose le formulaire (`Customer::properties()`, `category`). */
	private function createCustomerInGroup(string $type, ?string $destination, CustomerGroup $eCustomerGroup): Customer {

		$eCustomer = new Customer([
			'structure' => $this->eStructure,
			'type' => $type,
			'destination' => $destination,
			'commercialName' => 'zzGroupDissociate',
			'name' => 'zzGroupDissociate',
			'firstName' => NULL,
			'lastName' => NULL,
			'invoiceCountry' => $this->eStructure['legalCountry'],
			'deliveryCountry' => $this->eStructure['legalCountry'],
			'groups' => [$eCustomerGroup['id']],
			'user' => new \user\User()
		]);

		CustomerLib::create($eCustomer);

		$this->assertEquals([$eCustomerGroup['id']], $this->getGroups($eCustomer), 'contrôle : le client est dans le groupe');

		return $eCustomer;

	}

	private function getGroups(Customer $eCustomer): array {
		return Customer::model()->select('groups')->whereId($eCustomer['id'])->get()['groups'];
	}

}
?>
