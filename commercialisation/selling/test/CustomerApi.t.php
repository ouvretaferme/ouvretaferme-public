<?php
namespace selling;

/**
 * Test bout-en-bout de l'API publique selling\Customer (commercialisation/selling/api/Customer_0_1beta.a.php).
 *
 * Les clients que les listes rendent sont posés sur le décor du catalogue
 * (`\catalog\CatalogFixtureTest`), un par catégorie, dans la transaction de la méthode.
 *
 * Lancement : dev/test package=selling file=CustomerApi
 */
class CustomerApiTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new CustomerModel();
	}

	/**
	 * Le corps complet attendu à la création comme à la modification : le framework exige chaque
	 * propriété construite, y compris celles qui n'ont pas de valeur. Les champs propres à une
	 * catégorie (contactName pour un professionnel, electronicAddress selon la facturation
	 * électronique) sont toujours envoyés, convertProperties() ignorant ce qui n'est pas dans la
	 * liste du moment. Seuls les noms de la catégorie sont remplis : un autre est refusé
	 * (`CustomerReplacedApi`), et une catégorie inconnue n'en a aucun.
	 */
	private function getBody(string $category, array $override = []): array {

		$country = $this->eStructure['legalCountry']['id'];

		return $override + match($category) {
			Customer::PRIVATE => ['firstName' => 'Test', 'lastName' => 'API '.uniqid()],
			Customer::PRO => ['commercialName' => 'TEST API société '.uniqid()],
			Customer::COLLECTIVE => ['name' => 'TEST API point de vente '.uniqid()],
			default => []
		} + [
			'category' => $category,
			'firstName' => NULL,
			'lastName' => NULL,
			'commercialName' => NULL,
			'name' => NULL,
			'legalName' => NULL,
			'contactName' => NULL,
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
			'electronicAddress' => NULL,
			'email' => NULL,
			'phone' => NULL,
			'defaultPaymentMethod' => NULL,
			'discount' => 0,
			'groups' => [],
			'color' => NULL,
			'orderFormEmail' => NULL,
			'deliveryNoteEmail' => NULL,
			'invoiceEmail' => NULL
		];

	}

	/**
	 * Un client de chaque catégorie, plus un client rattaché à un groupe, relus tels que l'application
	 * les sélectionne. Le professionnel du décor livre un point de vente, ce qui le range parmi les
	 * collectifs : le professionnel de la catégorie PRO est posé ici, par l'API.
	 */
	private function getCustomers(): \Collection {

		$create = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRO, [
			'contactName' => 'Jeanne Test'
		]));

		$this->assertEquals(201, $create['status'], 'le professionnel du cas est créé');

		$ids = [
			$this->getCustomer()['id'],
			$this->getCustomerOther()['id'],
			$this->getCustomerPro()['id'],
			$this->getCustomerInGroup()['id'],
			$create['body']['id'],
		];

		return Customer::model()
			->select(Customer::getSelection())
			->whereId('IN', $ids)
			->getCollection();

	}

	public function testList(): void {

		$this->getCustomers();

		$response = $this->callApi('GET', 'customerList', get: ['start' => 1, 'limit' => 50]);

		$this->assertEquals(200, $response['status']);
		$this->assertTrue(array_key_exists('count', $response['body']));
		$this->assertTrue($response['body']['count'] > 0);

	}

	public function testListOnlyReturnsStructureCustomers(): void {

		$this->getCustomers();

		// Un client de la seconde structure du décor, que la liste doit écarter. Il est inséré par le
		// modèle et non par `CustomerLib::create()`, qui connecterait la base de cette structure et la
		// migrerait hors de la transaction du test ; `build()` n'a ici aucune saisie à valider.
		$eCustomerOther = new Customer([
			'structure' => new \structure\Structure(['id' => \structure\FixtureLib::F2]),
			'type' => Customer::PRIVATE,
			'destination' => Customer::COLLECTIVE,
			'name' => 'Client de la seconde structure '.uniqid(),
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		$this->inStructure($eCustomerOther['structure'], fn() => Customer::model()->insert($eCustomerOther));

		$response = $this->callApi('GET', 'customerList', get: ['limit' => 500]);

		$this->assertFalse(in_array($eCustomerOther['id'], array_column($response['body']['list'], 'id')), 'le client de la seconde structure est écarté de la liste');

		$ids = Customer::model()
			->select(['id'])
			->whereStructure($this->eStructure)
			->getCollection()
			->getIds();

		$this->assertTrue(count($ids) >= 5, 'les cinq clients posés comptent dans le total de la structure');
		$this->assertEquals(count($ids), $response['body']['count']);

		foreach($response['body']['list'] as $customer) {
			$this->assertTrue(in_array($customer['id'], $ids));
		}

	}

	/** La catégorie est calculée à la lecture, elle ne se lit pas dans une colonne. */
	public function testListReturnsCategory(): void {

		$this->getCustomers();

		$response = $this->callApi('GET', 'customerList', get: ['limit' => 50]);

		$categories = array_values(array_unique(array_column($response['body']['list'], 'category')));
		sort($categories);

		$this->assertEquals([Customer::COLLECTIVE, Customer::PRIVATE, Customer::PRO], $categories, 'les trois catégories posées sortent de la liste');

		foreach($response['body']['list'] as $customer) {
			$this->assertTrue(in_array($customer['category'], [Customer::PRIVATE, Customer::PRO, Customer::COLLECTIVE]));
		}

	}

	public function testCreateReadUpdateDelete(): void {

		$create = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRIVATE, [
			'firstName' => 'Jeanne',
			'lastName' => 'TEST API '.uniqid()
		]));

		$this->assertEquals(201, $create['status']);
		$this->assertEquals(Customer::PRIVATE, $create['body']['category'] ?? NULL);
		$this->assertEquals(Customer::PRIVATE, $create['body']['type'] ?? NULL);
		$this->assertEquals(Customer::ACTIVE, $create['body']['status'] ?? NULL);

		$id = $create['body']['id'];

		$read = $this->callApi('GET', 'customer/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $read['status']);
		$this->assertEquals(Customer::PRIVATE, $read['body']['category'] ?? NULL);

		$update = $this->callApi('PUT', 'customer/{id}', body: [
			'properties' => ['phone'],
			'phone' => '0199000405'
		], get: ['id' => $id]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals('0199000405', $update['body']['phone'] ?? NULL);

		$delete = $this->callApi('DELETE', 'customer/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $delete['status']);
		$this->assertEquals(404, $this->callApi('GET', 'customer/{id}', get: ['id' => $id])['status']);

	}

	/** Une fiche fusionnée dans une autre ne se supprime plus : elle reste la trace de la fusion. */
	public function testDeleteRejectsMergedCustomer(): void {

		$ids = [];

		foreach(['Kept', 'Merged'] as $name) {

			$create = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRIVATE, [
				'firstName' => $name,
				'lastName' => 'TEST API '.uniqid()
			]));

			$this->assertEquals(201, $create['status']);

			$ids[] = $create['body']['id'];

		}

		$cCustomer = Customer::model()
			->select(Customer::getSelection())
			->whereId('IN', $ids)
			->getCollection(index: 'id');

		CustomerMergeLib::merge($cCustomer[$ids[0]], $cCustomer[$ids[1]]);

		$response = $this->callApi('DELETE', 'customer/{id}', get: ['id' => $ids[1]]);

		$this->assertEquals(412, $response['status']);
		$this->assertEquals('accept_delete', $response['body'][0]['code'] ?? NULL);
		$this->assertEquals(DevObserverUi::apiRoutes()['DELETE customer/{id}']['precondition']['accept_delete'], $response['body'][0]['message'] ?? NULL);

	}

	/** Un professionnel construit d'autres champs qu'un particulier, dont son nom commercial. */
	public function testCreatePro(): void {

		$commercialName = 'TEST API société '.uniqid();

		$create = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRO, [
			'commercialName' => $commercialName,
			'contactName' => 'Jeanne Test'
		]));

		$this->assertEquals(201, $create['status']);
		$this->assertEquals(Customer::PRO, $create['body']['category'] ?? NULL);
		$this->assertEquals(Customer::PRO, $create['body']['type'] ?? NULL);
		$this->assertEquals($commercialName, $create['body']['commercialName'] ?? NULL);
		$this->assertEquals('Jeanne Test', $create['body']['contactName'] ?? NULL);

	}

	/**
	 * L'adresse de facturation électronique d'un professionnel reste facultative par l'API sur une structure qui
	 * facture : un corps qui ne la porte pas crée le client sans adresse, au lieu d'être refusé par
	 * `Customer::electronicAddress.missing`.
	 */
	public function testCreateProWithoutElectronicAddress(): void {

		if($this->assertDecorPresent($this->eStructure->acceptInvoicing(), 'la structure du décor facture, sans quoi l\'adresse ne se construit pas') === FALSE) {
			return;
		}

		$body = $this->getBody(Customer::PRO);
		unset($body['electronicAddress']);

		$create = $this->callApi('POST', 'customer', body: $body);

		$this->assertEquals(201, $create['status'], 'un professionnel se crée sans adresse électronique dans le corps');
		$this->assertEquals(NULL, $create['body']['electronicAddress'] ?? NULL);

	}

	/** De même, un PUT complet d'un professionnel qui ne la porte pas modifie le client au lieu d'être refusé. */
	public function testUpdateProWithoutElectronicAddress(): void {

		if($this->assertDecorPresent($this->eStructure->acceptInvoicing(), 'la structure du décor facture, sans quoi l\'adresse ne se construit pas') === FALSE) {
			return;
		}

		$body = $this->getBody(Customer::PRO);
		unset($body['electronicAddress']);

		$create = $this->callApi('POST', 'customer', body: $body);

		$update = $this->callApi('PUT', 'customer/{id}', body: ['contactName' => 'Jeanne Test'] + $body, get: ['id' => $create['body']['id'] ?? NULL]);

		$this->assertEquals(200, $update['status'], 'un PUT complet d\'un professionnel passe sans adresse électronique dans le corps');
		$this->assertEquals('Jeanne Test', $update['body']['contactName'] ?? NULL);
		$this->assertEquals(NULL, $update['body']['electronicAddress'] ?? NULL);

		// Un client qui a une adresse la garde : le corps qui ne la porte pas reprend celle qui est en base
		$create = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRO, [
			'siret' => '12345678901234',
			'electronicAddress' => '123456789'
		]));

		$this->assertEquals(201, $create['status']);

		$update = $this->callApi('PUT', 'customer/{id}', body: ['contactName' => 'Jeanne Test', 'siret' => '12345678901234'] + $body, get: ['id' => $create['body']['id'] ?? NULL]);

		$this->assertEquals(200, $update['status'], 'un PUT complet sans la clé garde l\'adresse du client');
		$this->assertEquals('123456789', $update['body']['electronicAddress'] ?? NULL);

	}

	/** L'adresse que publie la référence s'écrit à la modification comme à la création, et null la retire. */
	public function testUpdateProElectronicAddress(): void {

		if($this->assertDecorPresent($this->eStructure->acceptInvoicing(), 'la structure du décor facture, sans quoi l\'adresse ne se construit pas') === FALSE) {
			return;
		}

		$create = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRO, ['siret' => '12345678901234', 'electronicAddress' => NULL]));

		$this->assertEquals([201, NULL], [$create['status'], $create['body']['electronicAddress'] ?? NULL]);

		foreach(['123456789', NULL] as $electronicAddress) {

			$update = $this->callApi('PUT', 'customer/{id}', body: ['properties' => ['electronicAddress'], 'electronicAddress' => $electronicAddress], get: ['id' => $create['body']['id']]);

			$this->assertEquals(200, $update['status'], json_encode($update['body']));
			$this->assertEquals($electronicAddress, CustomerLib::getById($create['body']['id'])['electronicAddress']);

		}

	}

	/** Postée, l'adresse se construit et se refuse comme au formulaire : sans SIRET, par le message qui le réclame. */
	public function testCreateProRejectsElectronicAddressWithoutSiret(): void {

		if($this->assertDecorPresent($this->eStructure->acceptInvoicing(), 'la structure du décor facture, sans quoi l\'adresse ne se construit pas') === FALSE) {
			return;
		}

		$response = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRO, [
			'electronicAddress' => '123456789'
		]));

		$this->assertEquals(400, $response['status']);
		$this->assertEquals(['Customer::electronicAddress.siret'], array_column($response['body'], 'code'), 'l\'adresse sans SIRET est le seul refus');

	}

	/**
	 * Le message du refus d'un numéro de TVA est une closure, et il porte du HTML pour l'écran : sous une
	 * clé, il sort résolu et en texte.
	 */
	public function testCreateRejectsInvalidVatNumberWithTextMessage(): void {

		$response = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRO, [
			'vatNumber' => 'FR00'
		]));

		$this->assertEquals(400, $response['status']);

		$errors = array_column($response['body'], 'message', 'code');

		$this->assertTrue(array_key_exists('Customer::vatNumber.check', $errors), 'le refus porte le nom de son contrôle');

		$message = $errors['Customer::vatNumber.check'] ?? NULL;

		$this->assertTrue(is_string($message) and $message !== '', 'le message est un texte non vide');
		$this->assertEquals(strip_tags((string)$message), $message, 'le message ne porte aucune balise');

	}

	/** Un point de vente est un particulier collectif : il n'a qu'un nom, et pas d'adresse de facturation. */
	public function testCreateCollective(): void {

		$name = 'TEST API point de vente '.uniqid();

		$create = $this->callApi('POST', 'customer', body: $this->getBody(Customer::COLLECTIVE, [
			'name' => $name
		]));

		$this->assertEquals(201, $create['status']);
		$this->assertEquals(Customer::COLLECTIVE, $create['body']['category'] ?? NULL);
		$this->assertEquals(Customer::PRIVATE, $create['body']['type'] ?? NULL);
		$this->assertEquals($name, $create['body']['name'] ?? NULL);

	}

	/** Sans catégorie, aucun champ n'est construit : c'est le même refus qu'un formulaire web sans type de client. */
	public function testCreateRejectsMissingCategory(): void {

		$body = $this->getBody(Customer::PRIVATE);
		unset($body['category']);

		$response = $this->callApi('POST', 'customer', body: $body);

		$this->assertEquals(400, $response['status']);

	}

	public function testCreateRejectsUnknownCategory(): void {

		$response = $this->callApi('POST', 'customer', body: $this->getBody('particulier'));

		$this->assertEquals(400, $response['status']);

	}

	/**
	 * La catégorie envoyée commande les propriétés construites, comme le champ posté par le web : un
	 * particulier passé en professionnel enregistre alors son contact, que la liste d'un particulier
	 * ne contient pas.
	 */
	public function testUpdateChangesCategory(): void {

		$create = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRIVATE));
		$id = $create['body']['id'];

		$update = $this->callApi('PUT', 'customer/{id}', body: $this->getBody(Customer::PRO, [
			'contactName' => 'Jeanne Test'
		]), get: ['id' => $id]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals(Customer::PRO, $update['body']['category'] ?? NULL);
		$this->assertEquals(Customer::PRO, $update['body']['type'] ?? NULL);
		$this->assertEquals('Jeanne Test', $update['body']['contactName'] ?? NULL);

	}

	/**
	 * Un corps sans catégorie modifie le client dans la sienne : c'est le formulaire d'un point de
	 * vente, qui n'affiche pas le champ. Sans ça, la mise à jour partielle serait impossible.
	 */
	public function testUpdateKeepsCategoryWhenAbsent(): void {

		$create = $this->callApi('POST', 'customer', body: $this->getBody(Customer::COLLECTIVE));
		$id = $create['body']['id'];

		$name = 'TEST API point de vente '.uniqid();

		$update = $this->callApi('PUT', 'customer/{id}', body: [
			'properties' => ['name'],
			'name' => $name
		], get: ['id' => $id]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals(Customer::COLLECTIVE, $update['body']['category'] ?? NULL);
		$this->assertEquals($name, $update['body']['name'] ?? NULL);

	}

	/**
	 * Un client ne devient pas un point de vente, et la demande le dit au lieu de rester sans effet
	 * derrière un 200. Le formulaire web ne propose pas ce type à la modification.
	 */
	public function testUpdateRejectsCollective(): void {

		$create = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRIVATE));
		$id = $create['body']['id'];

		$update = $this->callApi('PUT', 'customer/{id}', body: $this->getBody(Customer::COLLECTIVE), get: ['id' => $id]);

		$this->assertEquals(400, $update['status']);
		$this->assertEquals(['Customer::category.user'], array_column($update['body'], 'code'));
		$this->assertEquals(Customer::PRIVATE, CustomerLib::getById($id)->getCategory(), 'le client garde sa catégorie');

	}

	/**
	 * Les deux branches de CustomerLib::getPropertiesUpdate() construisent la même chose : le web lit
	 * la catégorie dans $_POST, l'API la lit sur le client, où Customer::getSelection() l'a calculée.
	 */
	public function testPropertiesUpdateMatchesWeb(): void {

		$cCustomer = $this->getCustomers();

		$this->assertEquals(5, $cCustomer->count());

		foreach($cCustomer as $eCustomer) {

			$_POST = [];

			$this->assertEquals(
				CustomerLib::getPropertiesUpdate()($eCustomer),
				CustomerLib::getPropertiesUpdate('api')($eCustomer)
			);

			foreach([Customer::PRIVATE, Customer::PRO, Customer::COLLECTIVE] as $category) {

				$_POST = ['category' => $category];
				$eCustomer['category'] = $category;

				$this->assertEquals(
					CustomerLib::getPropertiesUpdate()($eCustomer),
					CustomerLib::getPropertiesUpdate('api')($eCustomer)
				);

			}

		}

		$_POST = [];

	}

	/**
	 * Une exception qui n'est pas un refus de l'API arrêterait la méthode au premier cas : elle est rendue comme le 500 que le
	 * client reçoit, avec ce qui a levé, pour que le balayage aille au bout et que chaque échec nomme son cas.
	 */
	private function callApiCaught(string $method, string $route, array $body, array $get = []): array {

		try {
			return $this->callApi($method, $route, body: $body, get: $get);
		} catch(\Exception|\Error $e) {
			return ['status' => 500, 'body' => [['code' => get_class($e), 'message' => $e->getMessage()]]];
		}

	}

	/** Le pays refusé n'est pas posé sur le client : les étapes qui le lisent ensuite laissent parler son refus. */
	public function testCreateRejectsNullInvoiceCountry(): void {

		foreach([Customer::PRIVATE, Customer::PRO, Customer::COLLECTIVE] as $category) {

			$response = $this->callApiCaught('POST', 'customer', $this->getBody($category, [
				'invoiceCountry' => NULL,
				'siret' => '12345678901234',
				'vatNumber' => 'FR00123456789',
				'vatApplication' => Customer::INTRACOM,
				'electronicAddress' => '123456789'
			]));

			$this->assertEquals(400, $response['status'], $category.' sans pays de facturation est refusé, pas en erreur');
			$this->assertEquals(['Customer::invoiceCountry.check'], array_column($response['body'], 'code'), $category.' : le pays de facturation est le seul refus');

		}

	}

	/** Le formulaire poste toujours l'application de la TVA, à `normal` pour un particulier : l'API peut la poster vide. */
	public function testCreateNullVatApplication(): void {

		$private = $this->callApiCaught('POST', 'customer', $this->getBody(Customer::PRIVATE, ['vatApplication' => NULL]));

		$this->assertEquals(201, $private['status'], 'un particulier est toujours en TVA normale, quoi qui soit posté');
		$this->assertEquals(Customer::NORMAL, $private['body']['vatApplication'] ?? NULL);

		$pro = $this->callApiCaught('POST', 'customer', $this->getBody(Customer::PRO, ['vatApplication' => NULL]));

		$this->assertEquals(400, $pro['status'], 'un professionnel sans application de la TVA est refusé, pas en erreur');

		$this->assertEquals(['Customer::vatApplication.check'], array_column($pro['body'], 'code'), 'l\'application de la TVA est le seul refus');

	}

	/**
	 * Aucune propriété postée vide ne fait sortir autre chose qu'une création ou un refus, à la création comme à la modification
	 * complète, seule ou avec le pays de facturation vide lui aussi, dont plusieurs étapes dépendent.
	 */
	public function testNullPropertyNeverThrows(): void {

		foreach([Customer::PRIVATE, Customer::PRO, Customer::COLLECTIVE] as $category) {

			$filled = [
				'siret' => '12345678901234',
				'vatNumber' => 'FR00123456789',
				'electronicAddress' => '123456789',
				'invoiceStreet1' => '1 rue du Test',
				'invoicePostcode' => '63000',
				'invoiceCity' => 'Clermont-Ferrand',
				'email' => 'null-'.uniqid().'@example.org',
				'phone' => '0199000405'
			];

			$create = $this->callApiCaught('POST', 'customer', $this->getBody($category));

			$this->assertEquals(201, $create['status'], $category.' : le client à modifier est créé');

			foreach(array_keys($this->getBody($category)) as $property) {

				foreach([[$property => NULL], [$property => NULL, 'invoiceCountry' => NULL]] as $override) {

					$case = $category.', '.implode(' et ', array_keys($override)).' à null';

					$response = $this->callApiCaught('POST', 'customer', $this->getBody($category, $override + $filled));

					$this->assertTrue(in_array($response['status'], [201, 400]), $case.' à la création : '.$response['status'].' '.json_encode($response['body']));

					$response = $this->callApiCaught('PUT', 'customer/{id}', $this->getBody($category, $override + $filled), ['id' => $create['body']['id']]);

					$this->assertTrue(in_array($response['status'], [200, 400]), $case.' à la modification : '.$response['status'].' '.json_encode($response['body']));

				}

			}

		}

	}

	/**
	 * Aucune propriété postée dans un autre type que le sien (un texte, un nombre, un booléen, un tableau) ne fait sortir autre chose
	 * qu'une création ou un refus, à la création comme à la modification complète.
	 */
	public function testMistypedPropertyNeverThrows(): void {

		foreach([Customer::PRIVATE, Customer::PRO, Customer::COLLECTIVE] as $category) {

			$create = $this->callApiCaught('POST', 'customer', $this->getBody($category));

			$this->assertEquals(201, $create['status'], $category.' : le client à modifier est créé');

			foreach(array_keys($this->getBody($category)) as $property) {

				foreach(['zz', 12, TRUE, ['zz']] as $value) {

					$case = $category.', '.$property.' à '.json_encode($value);

					$response = $this->callApiCaught('POST', 'customer', $this->getBody($category, [$property => $value]));

					$this->assertTrue(in_array($response['status'], [201, 400]), $case.' à la création : '.$response['status'].' '.json_encode($response['body']));

					$response = $this->callApiCaught('PUT', 'customer/{id}', $this->getBody($category, [$property => $value]), ['id' => $create['body']['id']]);

					$this->assertTrue(in_array($response['status'], [200, 400]), $case.' à la modification : '.$response['status'].' '.json_encode($response['body']));

				}

			}

		}

	}

	/** Un tableau posté là où un texte ou un oui/non est attendu est refusé sous le nom de son champ, sans autre refus. */
	public function testCreateRejectsArrayValue(): void {

		foreach([
			'category' => 'Customer::category.check',
			'walletEnabled' => 'Customer::walletEnabled.check',
			'vatNumber' => 'Customer::vatNumber.check'
		] as $property => $code) {

			$response = $this->callApiCaught('POST', 'customer', $this->getBody(Customer::PRO, [$property => ['zz']]));

			$this->assertEquals(400, $response['status'], $property.' en tableau est refusé, pas en erreur');
			$this->assertEquals([$code], array_column($response['body'], 'code'), $property.' en tableau : son refus est le seul');

		}

		// L'autoliquidation lit le numéro de TVA : refusé, il n'est pas posé sur le client
		$response = $this->callApiCaught('POST', 'customer', $this->getBody(Customer::PRO, [
			'invoiceCountry' => \user\CountryLib::getByCode('BE')['id'],
			'vatApplication' => Customer::INTRACOM,
			'vatNumber' => ['zz']
		]));

		$this->assertEquals(400, $response['status'], 'vatNumber en tableau sous autoliquidation est refusé, pas en erreur');
		$this->assertEquals(['Customer::vatNumber.check'], array_column($response['body'], 'code'), 'vatNumber en tableau sous autoliquidation : son refus est le seul');

	}

	/**
	 * Le numéro de TVA se refuse sous une seule clé, dont le message dépend du refus : la forme attendue quand c'est un texte,
	 * et sinon qu'un texte est attendu.
	 */
	public function testCreateRejectsVatNumberThatIsNotAText(): void {

		foreach([FALSE, TRUE, ['zz']] as $value) {

			$response = $this->callApiCaught('POST', 'customer', $this->getBody(Customer::PRO, ['vatNumber' => $value]));

			$this->assertEquals(400, $response['status'], 'vatNumber à '.json_encode($value).' est refusé, pas en erreur');
			$this->assertEquals(['Customer::vatNumber.check'], array_column($response['body'], 'code'), 'vatNumber à '.json_encode($value).' : son refus est le seul');
			$this->assertEquals([\structure\AlertUi::getErrorVatNumber(new Customer())], array_column($response['body'], 'message'), 'vatNumber à '.json_encode($value).' : le message ne parle pas de la forme');

		}

	}

	/** Le cadriciel borne le oui/non de la cagnotte à ses valeurs justes, sans étape du package. */
	public function testCreateWalletEnabledBoundByFramework(): void {

		foreach([
			[TRUE, ['1', TRUE, 1]],
			[FALSE, ['0', FALSE, 0, '', NULL]]
		] as [$expected, $values]) {

			foreach($values as $value) {

				$response = $this->callApiCaught('POST', 'customer', $this->getBody(Customer::PRIVATE, ['walletEnabled' => $value]));

				$this->assertEquals(201, $response['status'], 'walletEnabled à '.json_encode($value).' : '.json_encode($response['body']));

				// `walletEnabled` n'est pas une colonne : la cagnotte ouverte se lit sur `wallet`
				$eCustomer = CustomerLib::getById($response['body']['id']);

				$this->assertEquals($expected, $eCustomer->acceptWallet(), 'walletEnabled à '.json_encode($value).' : cagnotte enregistrée');

			}

		}

		$response = $this->callApiCaught('POST', 'customer', $this->getBody(Customer::PRIVATE, ['walletEnabled' => 'zz']));

		$this->assertEquals(400, $response['status'], 'walletEnabled à "zz" est refusé, pas en erreur');
		$this->assertEquals(['Customer::walletEnabled.check'], array_column($response['body'], 'code'), 'walletEnabled à "zz" : son refus est le seul');

	}

	public function testNotFound(): void {

		$response = $this->callApi('GET', 'customer/{id}', get: ['id' => 999999999]);

		$this->assertEquals(404, $response['status']);
		$this->assertEquals('not_found', $response['body'][0]['code'] ?? NULL);

	}

	/** Un moyen de paiement qui ne se choisit plus se renvoie tel quel, et se juge de nouveau quand la catégorie change. */
	public function testTheReadPaymentMethodNoLongerProposed(): void {

		$create = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRIVATE));
		$get = ['id' => $create['body']['id']];

		$eMethod = new \payment\Method([
			'structure' => $this->eStructure,
			'name' => 'Moyen en ligne '.uniqid(),
			'fqn' => NULL,
			'online' => TRUE,
		]);

		\payment\Method::model()->insert($eMethod);
		Customer::model()->update(new Customer($get), ['defaultPaymentMethod' => $eMethod]);

		$read = $this->callApi('GET', 'customer/{id}', get: $get)['body'];

		$this->assertEquals($eMethod['id'], $read['defaultPaymentMethod'], 'le client garde un moyen que l\'écran ne propose pas');

		$response = $this->callApi('PUT', 'customer/{id}', body: ['phone' => '0102030405'] + $read, get: $get);

		$this->assertEquals([200, $eMethod['id']], [$response['status'], $response['body']['defaultPaymentMethod'] ?? NULL], json_encode($response['body']));

		$response = $this->callApi('PUT', 'customer/{id}', body: ['category' => Customer::PRO, 'commercialName' => 'TEST API société', 'firstName' => NULL, 'lastName' => NULL, 'name' => NULL] + $read, get: $get);

		$this->assertEquals(400, $response['status'], json_encode($response['body']));
		$this->assertTrue(in_array('Customer::defaultPaymentMethod.check', array_column($response['body'], 'code')), json_encode($response['body']));

		$eMethodOther = clone $eMethod;
		$eMethodOther['id'] = NULL;
		$eMethodOther['name'] = 'Autre moyen en ligne '.uniqid();
		\payment\Method::model()->insert($eMethodOther);

		$response = $this->callApi('PUT', 'customer/{id}', body: ['defaultPaymentMethod' => $eMethodOther['id']] + $read, get: $get);

		$this->assertEquals([400, ['Customer::defaultPaymentMethod.check']], [$response['status'], array_column($response['body'], 'code')], 'un autre moyen que l\'écran ne propose pas');

	}

	/** Le client d'un compte sans prénom se modifie, et le prénom se juge de nouveau quand son nom change. */
	public function testTheReadCustomerWithoutFirstName(): void {

		$eCustomer = $this->getCustomer();
		$get = ['id' => $eCustomer['id']];

		Customer::model()->update($eCustomer, ['firstName' => NULL]);

		$read = $this->callApi('GET', 'customer/{id}', get: $get)['body'];
		$response = $this->callApi('PUT', 'customer/{id}', body: ['phone' => '0102030405'] + $read, get: $get);

		$this->assertEquals([200, NULL], [$response['status'], $response['body']['firstName'] ?? NULL], json_encode($response['body']));

		$response = $this->callApi('PUT', 'customer/{id}', body: ['lastName' => 'Autre'] + $read, get: $get);

		$this->assertEquals(400, $response['status'], json_encode($response['body']));
		$this->assertTrue(in_array('Customer::firstName.empty', array_column($response['body'], 'code')), json_encode($response['body']));

	}

	/** Un professionnel créé d'abord en particulier garde le nom de son contact, que l'écran efface. */
	public function testTheReadProfessionalKeepsItsNames(): void {

		$create = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRO, ['commercialName' => 'TEST API Halles']));
		$get = ['id' => $create['body']['id']];
		$names = ['Jeanne', 'Martin'];

		// Par le modèle : aucune route ne donne un prénom à un professionnel
		$setNames = fn() => Customer::model()->update(new Customer($get), ['firstName' => $names[0], 'lastName' => $names[1]]);
		$getNames = fn(array $response): array => [$response['body']['firstName'] ?? NULL, $response['body']['lastName'] ?? NULL];

		$setNames();

		$read = $this->callApi('GET', 'customer/{id}', get: $get)['body'];
		$put = fn(array $changes): array => $this->callApi('PUT', 'customer/{id}', body: $changes + $read, get: $get);

		$response = $put(['phone' => '0102030405']);
		$this->assertEquals([200, '0102030405', $names, 'TEST API Halles'], [$response['status'], $response['body']['phone'] ?? NULL, $getNames($response), $response['body']['name'] ?? NULL], json_encode($response['body']));

		$response = $put(['firstName' => 'Lise']);
		$this->assertEquals([400, ['Customer::firstName.unavailable']], [$response['status'], array_column($response['body'], 'code')], 'un autre prénom se refuse encore');

		$response = $put(['firstName' => NULL]);
		$this->assertEquals([200, [NULL, 'Martin']], [$response['status'], $getNames($response)], 'le prénom vidé, le nom reste');

		$setNames();

		$eCustomer = CustomerLib::getById($get['id']);

		$fw = new \FailWatch();
		$eCustomer->build(['firstName', 'lastName'], ['firstName' => 'Jeanne', 'lastName' => 'Martin'], new \PropertyList('update'));
		$this->assertEquals([TRUE, NULL, NULL], [$fw->ok(), $eCustomer['firstName'], $eCustomer['lastName']], 'l\'écran les efface, comme avant');

		// Il devient particulier, puis professionnel : au second passage, la catégorie change et les noms s'effacent
		$response = $put(['category' => Customer::PRIVATE, 'commercialName' => NULL, 'contactName' => NULL, 'name' => NULL]);
		$this->assertEquals([200, $names], [$response['status'], $getNames($response)], json_encode($response['body']));

		$response = $this->callApi('PUT', 'customer/{id}', body: ['category' => Customer::PRO, 'commercialName' => 'TEST API Halles', 'name' => NULL] + $response['body'], get: $get);
		$this->assertEquals([200, [NULL, NULL]], [$response['status'], $getNames($response)], json_encode($response['body']));

	}

	/** Le client d'un compte sans nom se modifie, et le nom se juge de nouveau quand le prénom change. */
	public function testTheReadCustomerWithoutLastName(): void {

		$eCustomer = $this->getCustomer();
		$get = ['id' => $eCustomer['id']];

		Customer::model()->update($eCustomer, ['firstName' => 'Jeanne', 'lastName' => NULL]);

		$read = $this->callApi('GET', 'customer/{id}', get: $get)['body'];
		$response = $this->callApi('PUT', 'customer/{id}', body: ['phone' => '0102030405'] + $read, get: $get);

		$this->assertEquals([200, 'Jeanne', NULL], [$response['status'], $response['body']['firstName'] ?? NULL, $response['body']['lastName'] ?? NULL], json_encode($response['body']));

		$response = $this->callApi('PUT', 'customer/{id}', body: ['firstName' => 'Lise'] + $read, get: $get);

		$this->assertEquals(400, $response['status'], json_encode($response['body']));
		$this->assertTrue(in_array('Customer::lastName.empty', array_column($response['body'], 'code')), json_encode($response['body']));

	}

	/** Un particulier sans prénom ni nom montre un nom que rien ne permet de recalculer : il se refuse au lieu de le perdre. */
	public function testTheReadCustomerWithoutAnyNameIsRefused(): void {

		foreach([$this->getCustomer()['id'], $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRIVATE))['body']['id']] as $id) {

			Customer::model()->update(new Customer(['id' => $id]), ['firstName' => NULL, 'lastName' => NULL, 'name' => 'Client du marché']);

			$read = $this->callApi('GET', 'customer/{id}', get: ['id' => $id])['body'];
			$response = $this->callApi('PUT', 'customer/{id}', body: ['phone' => '0102030405'] + $read, get: ['id' => $id]);

			$this->assertEquals([400, ['Customer::lastName.empty']], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));
			$this->assertEquals('Client du marché', CustomerLib::getById($id)['name']);

		}

	}

	/** Le pays de facturation suit celui de livraison tant qu'aucune adresse de facturation n'est saisie, et seulement quand celui-ci change. */
	public function testTheReadInvoiceCountryIsKept(): void {

		$country = fn(string $code): int => \user\CountryLib::getByCode($code)['id'];

		$get = ['id' => $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRO))['body']['id']];

		Customer::model()->update(new Customer($get), ['invoiceCountry' => \user\CountryLib::getByCode('BE')]);

		$read = $this->callApi('GET', 'customer/{id}', get: $get)['body'];
		$getCountries = fn(array $response): array => [$response['status'], $response['body']['deliveryCountry'] ?? NULL, $response['body']['invoiceCountry'] ?? NULL];

		$this->assertEquals([$country('FR'), $country('BE')], [$read['deliveryCountry'], $read['invoiceCountry']]);

		$response = $this->callApi('PUT', 'customer/{id}', body: ['phone' => '0102030405'] + $read, get: $get);
		$this->assertEquals([200, $country('FR'), $country('BE')], $getCountries($response), json_encode($response['body']));

		$response = $this->callApi('PUT', 'customer/{id}', body: ['properties' => ['deliveryCountry'], 'deliveryCountry' => $country('FR')], get: $get);
		$this->assertEquals([200, $country('FR'), $country('BE')], $getCountries($response), json_encode($response['body']));

		$response = $this->callApi('PUT', 'customer/{id}', body: ['deliveryCountry' => $country('DE')] + $read, get: $get);
		$this->assertEquals([200, $country('DE'), $country('DE')], $getCountries($response), json_encode($response['body']));

		// L'écran reporte le pays de livraison à chaque enregistrement
		$eCustomer = CustomerLib::getById($get['id']);
		$eCustomer['invoiceCountry'] = \user\CountryLib::getByCode('BE');

		$eCustomer->build(['deliveryCountry'], ['deliveryCountry' => $country('DE')], new \PropertyList('update'));
		CustomerLib::update($eCustomer, ['deliveryCountry']);

		$this->assertEquals($country('DE'), CustomerLib::getById($get['id'])['invoiceCountry']['id']);

	}

}
?>
