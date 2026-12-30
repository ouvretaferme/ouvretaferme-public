<?php
namespace selling;

/**
 * Une création dont les champs dépendent de l'élément envoyé refuse un champ rendu qu'elle n'écrit pas, sauf à la valeur
 * que l'élément aura sans lui (`\ModuleApi::getPropertiesIgnored()`). Avant le lot du 26/12, elle répondait 201 et perdait
 * la valeur. Chaque refus relit la base, où rien ne doit être écrit.
 *
 * Une intervention (`series\TaskApi`) porte le cas du défaut calculé par MySQL, un point de retrait, une vente de boutique
 * et un bloc de leçon celui des champs lus hors de la liste de création.
 *
 * Lancement : dev/test package=selling file=CreateIgnoredApi
 */
class CreateIgnoredApiTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new CustomerModel();
	}

	private function createCustomer(int $discount): Customer {

		$eCustomer = new Customer([
			'structure' => $this->eStructure,
			'type' => Customer::PRIVATE,
			'destination' => Customer::INDIVIDUAL,
			'user' => new \user\User(),
			'firstName' => 'Jeanne',
			'lastName' => 'Remise '.uniqid(),
			'discount' => $discount,
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		CustomerLib::create($eCustomer);

		return $eCustomer;

	}

	private function getSaleBody(Customer $eCustomer): array {

		return [
			'customer' => $eCustomer['id'],
			'deliveredAt' => date('Y-m-d'),
			'shipping' => NULL,
			'preparationStatus' => Sale::DRAFT,
			'productsList' => []
		];

	}

	/** Un particulier, avec tous les champs que sa création écrit. */
	private function getCustomerBody(): array {

		$country = $this->eStructure['legalCountry']['id'];

		return [
			'category' => Customer::PRIVATE,
			'firstName' => 'Jeanne',
			'lastName' => 'Création '.uniqid(),
			'deliveryCountry' => $country,
			'invoiceCountry' => $country,
			'vatApplication' => Customer::NORMAL,
			'walletEnabled' => FALSE,
		] + array_fill_keys([
			'commercialName', 'name', 'legalName',
			'invoiceStreet1', 'invoiceStreet2', 'invoicePostcode', 'invoiceCity',
			'deliveryStreet1', 'deliveryStreet2', 'deliveryPostcode', 'deliveryCity',
			'siret', 'vatNumber', 'email', 'phone', 'defaultPaymentMethod'
		], NULL);

	}

	private function countSales(Customer $eCustomer): int {

		return Sale::model()
			->whereStructure($this->eStructure)
			->whereCustomer($eCustomer)
			->count();

	}

	private function countCustomers(string $lastName): int {

		return Customer::model()
			->whereStructure($this->eStructure)
			->whereLastName($lastName)
			->count();

	}

	private function assertRefused(string $route, array $body, string $property, mixed $value): void {

		$response = $this->callApi('POST', $route, body: [$property => $value] + $body);
		$case = $route.', '.$property.' à '.json_encode($value).' : '.json_encode($response['body']);

		$this->assertEquals([400, ['property_not_written']], [$response['status'], array_column($response['body'], 'code')], $case);
		$this->assertTrue(str_contains($response['body'][0]['message'] ?? '', $property), $case.' : le message nomme le champ');

	}

	/** La construction pose la remise du client sur sa vente : 0, le défaut de la colonne, la perdrait. */
	public function testSaleKeepsTheDiscountOfItsCustomer(): void {

		$eCustomer = $this->createCustomer(10);
		$body = $this->getSaleBody($eCustomer);

		$this->assertRefused('sale', $body, 'discountPercent', 0);
		$this->assertRefused('sale', $body, 'discountPercent', 25);
		$this->assertEquals(0, $this->countSales($eCustomer), 'une remise refusée n\'écrit aucune vente');

		$create = $this->callApi('POST', 'sale', body: ['discountPercent' => 10] + $body);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));
		$this->assertEquals(1, $this->countSales($eCustomer), 'une seule vente est écrite');
		$this->assertEquals(10, Sale::model()->whereId($create['body']['id'] ?? NULL)->getValue('discountPercent'), 'elle porte la remise du client');

	}

	public function testSaleOfACustomerWithoutDiscount(): void {

		$eCustomer = $this->createCustomer(0);
		$body = $this->getSaleBody($eCustomer);

		$this->assertRefused('sale', $body, 'discountPercent', 10);
		$this->assertEquals(0, $this->countSales($eCustomer), 'une remise refusée n\'écrit aucune vente');

		$create = $this->callApi('POST', 'sale', body: ['discountPercent' => 0] + $body);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));
		$this->assertEquals(0, Sale::model()->whereId($create['body']['id'] ?? NULL)->getValue('discountPercent'), 'la vente n\'a aucune remise');

	}

	/** `itemsCount` se calcule à la lecture : sans colonne, il n'a pas de défaut, et seul null passe. */
	public function testFieldWithoutColumn(): void {

		$eCustomer = $this->createCustomer(0);
		$body = $this->getSaleBody($eCustomer);

		$this->assertRefused('sale', $body, 'itemsCount', 3);
		$this->assertRefused('sale', $body, 'itemsCount', 0);
		$this->assertEquals(0, $this->countSales($eCustomer), 'un champ refusé n\'écrit aucune vente');

		$create = $this->callApi('POST', 'sale', body: ['itemsCount' => NULL] + $body);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));
		$this->assertEquals(1, $this->countSales($eCustomer), 'à null, la vente est écrite');

	}

	/** Le cas du signalement : un client créé avec 10 % de remise naissait sans remise. */
	public function testCustomerRefusesEachUnwrittenField(): void {

		$body = $this->getCustomerBody();

		foreach([
			['discount', 10],
			['groups', [1]],
			['status', Customer::INACTIVE],
			['number', 987654],
			['contactName', 'Jeanne Contact'],
			// Posé par la catégorie envoyée, avant ce jugement
			['type', Customer::PRO],
		] as [$property, $value]) {
			$this->assertRefused('customer', $body, $property, $value);
		}

		$this->assertEquals(0, $this->countCustomers($body['lastName']), 'aucun refus n\'écrit de client');

		$create = $this->callApi('POST', 'customer', body: $body + [
			'discount' => 0,
			'groups' => [],
			'status' => Customer::ACTIVE,
			'number' => NULL,
			'contactName' => NULL,
			'type' => Customer::PRIVATE,
		]);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));
		$this->assertEquals(1, $this->countCustomers($body['lastName']), 'les mêmes champs, aux valeurs d\'un client neuf, en écrivent un');

	}

	/** Une valeur que la création écrit se corrige avant un champ qu'elle n'écrit pas. */
	public function testWrongValueIsNamedBeforeTheUnwrittenField(): void {

		$body = $this->getCustomerBody();

		foreach([
			[['category' => 'particulier'], 'Customer::category.set'],
			[['email' => 'sans arobase'], 'Customer::email.check'],
		] as [$wrong, $code]) {

			$response = $this->callApi('POST', 'customer', body: ['discount' => 10] + $wrong + $body);

			$this->assertEquals([400, [$code]], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));

		}

		$this->assertEquals(0, $this->countCustomers($body['lastName']), 'aucun refus n\'écrit de client');

	}

}
?>
