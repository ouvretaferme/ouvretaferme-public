<?php
namespace selling;

/**
 * Le contact et les trois adresses des documents, comme l'adresse de facturation électronique, n'appartiennent
 * qu'au professionnel. Un client qui passe au particulier les perd (`CustomerLib::update()`), qu'il passe par le
 * formulaire ou par l'API, et un retour au professionnel les retrouve vides. L'API refuse de créer un particulier avec
 * l'un d'eux.
 *
 * Tout s'annule avec la transaction de la méthode.
 *
 * Lancement : dev/test package=selling file=CustomerPrivateProFields
 */
class CustomerPrivateProFieldsTest extends \catalog\CatalogFixtureTest {

	const PROPERTIES = ['contactName', 'electronicAddress', 'invoiceEmail', 'deliveryNoteEmail', 'orderFormEmail'];

	const VALUES = [
		'contactName' => 'Jeanne Contact',
		'electronicAddress' => '0225:123456789',
		'invoiceEmail' => 'zztest.particulier.factures@example.org',
		'deliveryNoteEmail' => 'zztest.particulier.livraisons@example.org',
		'orderFormEmail' => 'zztest.particulier.devis@example.org',
	];

	protected function getTransactionModel(): \ModuleModel {
		return new CustomerModel();
	}

	/**
	 * Un professionnel qui porte les cinq champs. Ils sont écrits par le modèle, sans `build()` : l'adresse
	 * électronique y serait jugée contre l'annuaire de la plateforme, qui n'a rien à voir avec ce que le test
	 * éprouve, et seule compte ici la présence des valeurs.
	 */
	private function createProWithFields(): Customer {

		$eCustomer = new Customer([
			'structure' => $this->eStructure,
			'type' => Customer::PRO,
			'destination' => NULL,
			'commercialName' => 'Client pro du passage '.uniqid(),
			'email' => 'zztest.particulier.principal@example.org',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		CustomerLib::create($eCustomer);

		Customer::model()->update($eCustomer, self::VALUES);

		$eCustomer = CustomerLib::getById($eCustomer['id']);

		$this->assertEquals(self::VALUES, $eCustomer->extracts(self::PROPERTIES), 'le professionnel porte les cinq champs avant le passage');

		return $eCustomer;

	}

	/**
	 * Le changement de catégorie tel que le formulaire le poste : la catégorie et le nom qu'elle demande.
	 */
	private function changeCategory(Customer $eCustomer, string $category, array $input): void {

		$properties = array_merge(['category'], array_keys($input));

		$fw = new \FailWatch();

		$eCustomer->build($properties, ['category' => $category] + $input, new \PropertyList('update'));

		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		CustomerLib::update($eCustomer, $properties);

	}

	private function getFields(Customer $eCustomer): array {

		return Customer::model()
			->select(self::PROPERTIES)
			->whereId($eCustomer)
			->get()
			->extracts(self::PROPERTIES);

	}

	public function testPrivateEmptiesFields(): void {

		$eCustomer = $this->createProWithFields();

		$this->changeCategory($eCustomer, Customer::PRIVATE, ['firstName' => 'Jeanne', 'lastName' => 'Particulière']);

		$this->assertEquals(array_fill_keys(self::PROPERTIES, NULL), $this->getFields($eCustomer));
		$this->assertEquals(Customer::PRIVATE, CustomerLib::getById($eCustomer['id'])['type']);

	}

	public function testBackToProKeepsFieldsEmpty(): void {

		$eCustomer = $this->createProWithFields();

		$this->changeCategory($eCustomer, Customer::PRIVATE, ['firstName' => 'Jeanne', 'lastName' => 'Particulière']);

		$eCustomer = CustomerLib::getById($eCustomer['id']);

		$this->changeCategory($eCustomer, Customer::PRO, ['commercialName' => 'De retour en pro '.uniqid()]);

		$this->assertEquals(Customer::PRO, CustomerLib::getById($eCustomer['id'])['type']);
		$this->assertEquals(array_fill_keys(self::PROPERTIES, NULL), $this->getFields($eCustomer));

	}

	/**
	 * Un professionnel modifié sans quitter sa catégorie garde ses champs : la catégorie part avec chaque
	 * formulaire de professionnel (`CustomerLib::getPropertiesDefault()`).
	 */
	public function testProStayingProKeepsFields(): void {

		$eCustomer = $this->createProWithFields();

		$this->changeCategory($eCustomer, Customer::PRO, ['commercialName' => 'Toujours pro '.uniqid()]);

		$this->assertEquals(self::VALUES, $this->getFields($eCustomer));

	}

	/**
	 * Le corps complet qu'exige l'API. Une modification qui passe au particulier porte les cinq champs tels qu'elle les a
	 * lus, et une création de particulier les refuse remplis : elle passe un `$values` vide. Les noms sont ceux de la
	 * catégorie, un autre étant refusé (`CustomerReplacedApi`).
	 */
	private function getBody(string $category, array $values = self::VALUES): array {

		$country = $this->eStructure['legalCountry']['id'];

		return match($category) {
			Customer::PRIVATE => ['firstName' => 'Jeanne', 'lastName' => 'API '.uniqid()],
			Customer::PRO => ['commercialName' => 'TEST API société '.uniqid()],
		} + [
			'category' => $category,
			'firstName' => NULL,
			'lastName' => NULL,
			'commercialName' => NULL,
			'name' => NULL,
			'legalName' => NULL,
			'deliveryCountry' => $country,
			'invoiceCountry' => $country,
			'walletEnabled' => FALSE,
			'invoiceStreet1' => NULL,
			'invoiceStreet2' => NULL,
			'invoicePostcode' => NULL,
			'invoiceCity' => NULL,
			'deliveryStreet1' => NULL,
			'deliveryStreet2' => NULL,
			'deliveryPostcode' => NULL,
			'deliveryCity' => NULL,
			'siret' => NULL,
			'vatNumber' => NULL,
			'vatApplication' => Customer::NORMAL,
			'email' => NULL,
			'phone' => NULL,
			'defaultPaymentMethod' => NULL,
			'discount' => 0,
			'groups' => [],
			'color' => NULL,
		] + $values;

	}

	public function testApiPrivateEmptiesFields(): void {

		$eCustomer = $this->createProWithFields();

		$update = $this->callApi('PUT', 'customer/{id}', body: $this->getBody(Customer::PRIVATE), get: ['id' => $eCustomer['id']]);

		$this->assertEquals(200, $update['status'], json_encode($update['body']));
		$this->assertEquals(Customer::PRIVATE, $update['body']['category'] ?? NULL);
		$this->assertEquals(array_fill_keys(self::PROPERTIES, NULL), $this->getFields($eCustomer));

	}

	/** L'écran ouvre ces champs dès que le type change : ce qui y est saisi s'enregistre avec le nouveau type. */
	public function testApiBecomingProKeepsFields(): void {

		$create = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRIVATE, []));
		$eCustomer = new Customer(['id' => $create['body']['id']]);

		$values = ['electronicAddress' => NULL] + self::VALUES;

		$update = $this->callApi('PUT', 'customer/{id}', body: $values + $this->getBody(Customer::PRO), get: ['id' => $eCustomer['id']]);

		$this->assertEquals(200, $update['status'], json_encode($update['body']));
		$this->assertEquals($values, array_replace($values, $this->getFields($eCustomer)));

	}

	/** Les groupes sont d'un type : le client n'en change pas tant que les siens ne sont pas réécrits. */
	public function testApiCategoryAloneRefusedWithGroups(): void {

		$eCustomerGroup = new CustomerGroup([
			'structure' => $this->eStructure,
			'name' => 'zzGroupe '.uniqid(),
			'color' => '#336699',
			'type' => Customer::PRIVATE,
		]);

		CustomerGroupLib::create($eCustomerGroup);

		$id = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRIVATE, []))['body']['id'];

		// La création par l'API n'écrit pas les groupes, la modification si
		$groups = $this->callApi('PUT', 'customer/{id}', body: ['properties' => ['groups'], 'groups' => [$eCustomerGroup['id']]], get: ['id' => $id]);
		$this->assertEquals(200, $groups['status'], json_encode($groups['body']));

		$body = ['category' => Customer::PRO, 'commercialName' => 'zzSociété '.uniqid()];
		$properties = array_keys($body);

		$update = $this->callApi('PUT', 'customer/{id}', body: ['properties' => $properties] + $body, get: ['id' => $id]);

		$this->assertEquals(400, $update['status'], json_encode($update['body']));
		$this->assertTrue(str_contains(json_encode($update['body']), 'category.groups'), json_encode($update['body']));
		$this->assertEquals(Customer::PRIVATE, CustomerLib::getById($id)['type']);

		$update = $this->callApi('PUT', 'customer/{id}', body: ['properties' => [...$properties, 'groups'], 'groups' => []] + $body, get: ['id' => $id]);

		$this->assertEquals(200, $update['status'], json_encode($update['body']));
		$this->assertEquals(Customer::PRO, CustomerLib::getById($id)['type']);

	}

	/** La cagnotte refuse le type professionnel : le refus porte sur elle, et non sur un nom que l'écran a masqué. */
	public function testWalletRefusalNamesNoName(): void {

		$create = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRIVATE, []));

		// Hors build() : une cagnotte se remplit par ses règlements, dont le test n'a que faire
		Customer::model()->update(new Customer(['id' => $create['body']['id']]), ['wallet' => 12.5]);

		$eCustomer = CustomerLib::getById($create['body']['id']);

		$fw = new \FailWatch();

		$eCustomer->build(['category', 'firstName', 'lastName', 'commercialName'], ['category' => Customer::PRO, 'firstName' => '', 'lastName' => '', 'commercialName' => 'zzSociété'], new \PropertyList('update'));

		$this->assertEquals(1, count($fw->get()), json_encode($fw->get()));
		$this->assertTrue(str_contains(json_encode($fw->get()), 'category'), json_encode($fw->get()));

	}

	/** Les cinq champs se refusent un par un, et le même envoi passe quand ils sont à null. */
	public function testApiCreatePrivateRefusesFields(): void {

		$body = $this->getBody(Customer::PRIVATE, []);
		$count = fn(): int => Customer::model()->whereStructure($this->eStructure)->whereLastName($body['lastName'])->count();

		foreach(self::VALUES as $property => $value) {

			$create = $this->callApi('POST', 'customer', body: [$property => $value] + $body);

			$this->assertEquals([400, ['property_not_written']], [$create['status'], array_column($create['body'], 'code')], $property.' : '.json_encode($create['body']));
			$this->assertTrue(str_contains($create['body'][0]['message'] ?? '', $property), $property.' : le message nomme le champ');

		}

		$this->assertEquals(0, $count(), 'aucun refus n\'écrit de client');

		$create = $this->callApi('POST', 'customer', body: array_fill_keys(self::PROPERTIES, NULL) + $body);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));
		$this->assertEquals(1, $count(), 'un seul client est écrit');
		$this->assertEquals(array_fill_keys(self::PROPERTIES, NULL), $this->getFields(new Customer(['id' => $create['body']['id']])));

	}

}
?>
