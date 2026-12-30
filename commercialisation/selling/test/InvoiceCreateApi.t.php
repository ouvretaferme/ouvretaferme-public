<?php
namespace selling;

/**
 * Le corps des deux créations d'une facture par l'API, tel que la référence le publie et tel que la route le lit. Le
 * générateur ne le trouve pas seul : `customer` et `payment` sont lus par la classe API hors de la liste du Lib, et ses
 * sondes ne portent ni le pays ni le SIRET qui ouvrent les deux adresses de facturation électronique. Le corps de chaque
 * route est donc déclaré dans `DevObserverUi::apiRoutes()`.
 *
 * Lancement : dev/test package=selling file=InvoiceCreateApi
 */
class InvoiceCreateApiTest extends \catalog\CatalogFixtureTest {

	// Les SIREN du client et de la structure du décor
	const ADDRESSES = [
		'customerElectronicAddress' => '0225:000000059',
		'structureElectronicAddress' => '0225:000000034',
	];

	protected function getTransactionModel(): \ModuleModel {
		return new InvoiceModel();
	}

	public function tearDown(): void {

		parent::tearDown();

		// La configuration lue par la création reste dans la mémoire du processus, que la transaction n'annule pas
		ConfigurationLib::forgetAll();

	}

	/** Une facture part d'un client, un acompte d'un règlement, et chaque corps publié ne porte que ce que sa route lit. */
	public function testReferencePublishesTheFieldsOfEachCreation(): void {

		$spec = $this->getSpec();

		$properties = $this->getSchema($spec, '/invoice', 'post')['properties'];

		$this->assertReference($properties['customer'] ?? [], 'Customer', 'POST /invoice customer');
		$this->assertAddresses($properties, 'POST /invoice');
		$this->assertFields($properties, 'customer', Invoice::FINAL, 'POST /invoice');

		$properties = $this->getSchema($spec, '/invoice/deposit', 'post')['properties'];

		$this->assertReference($properties['payment'] ?? [], 'Payment', 'POST /invoice/deposit payment');
		$this->assertAddresses($properties, 'POST /invoice/deposit');
		$this->assertFields($properties, 'payment', Invoice::DEPOSIT, 'POST /invoice/deposit');

		$properties = $this->getSchema($spec, '/invoice/{id}', 'put')['properties'];

		$this->assertTrue(isset($properties['comment']), 'PUT /invoice/{id} publie le commentaire');
		$this->assertEquals([], array_values(array_intersect(['customer', 'payment', ...array_keys(self::ADDRESSES)], array_keys($properties))), 'PUT /invoice/{id} ne publie aucun champ de la création');

	}

	/** Les champs dits obligatoires d'un acompte sont ceux sans lesquels la route refuse l'appel, et ils lui suffisent. */
	public function testDepositRequiresThePublishedFields(): void {

		$required = $this->getSchema($this->getSpec(), '/invoice/deposit', 'post')['required'] ?? [];
		$eCustomer = $this->getCustomer();
		$body = $this->getDepositBody($eCustomer);

		$response = $this->callApi('POST', 'invoice/deposit', body: []);

		$this->assertEquals([400, 'missing_payment'], [$response['status'], $response['body'][0]['code'] ?? NULL]);

		$response = $this->callApi('POST', 'invoice/deposit', body: ['payment' => $body['payment']]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals($required, ['payment', ...array_map(fn(string $code) => preg_replace('/^Invoice::(.+)\.missing$/', '$1', $code), array_column($response['body'], 'code'))], 'les champs publiés comme obligatoires sont ceux qui manquent');

		$response = $this->callApi('POST', 'invoice/deposit', body: array_intersect_key($body, array_flip($required)));

		$this->assertEquals(201, $response['status'], json_encode($response['body']));
		$this->assertEquals([Invoice::DEPOSIT, $eCustomer['id'], $body['payment']], [$response['body']['profile'], $response['body']['customer'], $response['body']['depositPayment']], 'le client de l\'acompte est celui de la vente réglée');

	}

	/**
	 * Une vente dont l'acompte est facturé garde son client : sa facture d'acompte est au nom de l'ancien, et la facture
	 * finale, qui la déduit, partirait au nom du nouveau. Encaissé sans facture, l'acompte laisse changer le client.
	 */
	public function testAnInvoicedDepositKeepsTheCustomer(): void {

		$eCustomer = $this->getCustomer();
		$eCustomerOther = $this->getCustomerOther();

		$body = $this->getDepositBody($eCustomer);
		$eSale = \payment\PaymentLib::getById($body['payment'])['sale'];

		$response = $this->callApi('PATCH', 'sale/{id}/customer', body: ['customer' => $eCustomerOther['id']], get: ['id' => $eSale['id']]);
		$this->assertEquals([200, $eCustomerOther['id']], [$response['status'], $response['body']['customer'] ?? NULL], 'sans facture d\'acompte : '.json_encode($response['body']));

		$response = $this->callApi('PATCH', 'sale/{id}/customer', body: ['customer' => $eCustomer['id']], get: ['id' => $eSale['id']]);
		$this->assertEquals(200, $response['status'], json_encode($response['body']));

		$eSaleRead = SaleLib::getById($eSale['id']);

		$response = $this->callApi('POST', 'invoice/deposit', body: $body);
		$this->assertEquals(201, $response['status'], json_encode($response['body']));

		$refused = $this->callApi('PATCH', 'sale/{id}/customer', body: ['customer' => $eCustomerOther['id']], get: ['id' => $eSale['id']]);

		$this->assertEquals([412, 'accept_update_customer'], [$refused['status'], $refused['body'][0]['code'] ?? NULL], json_encode($refused['body']));

		// La facture créée d'un autre onglet, entre la lecture de la page et l'envoi du panneau
		$this->assertTrue($eSaleRead->acceptUpdateCustomer(), 'la vente lue avant la facture accepte un autre client');

		$fw = new \FailWatch();

		SaleLib::updateCustomerLocked($eSaleRead, $eCustomerOther);

		$this->assertEquals('selling\\Sale::customer.locked', $fw->getLast());

		$this->assertEquals($eCustomer['id'], SaleLib::getById($eSale['id'])['customer']['id'], 'la vente garde son client');
		$this->assertEquals($eCustomer['id'], \payment\PaymentLib::getById($body['payment'])['customer']['id'], 'le règlement aussi');
		$this->assertEquals($eCustomer['id'], InvoiceLib::getById($response['body']['id'])['customer']['id'], 'comme la facture d\'acompte');

	}

	/**
	 * Un acompte facturé puis rendu en entier par un avoir laisse sa vente sans rien de payé. Elle ne se supprime pas pour
	 * autant : la facture et l'avoir resteraient sans vente. Le même acompte rendu sans avoir été facturé la laisse supprimer.
	 * Chez un professionnel seulement : la vente d'un particulier est sécurisée dès son premier règlement.
	 */
	public function testACreditedDepositKeepsItsSale(): void {

		$eCustomer = $this->createCustomerPro();
		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER);

		$body = $this->getDepositBody($eCustomer);
		$eSaleWithout = \payment\PaymentLib::getById($body['payment'])['sale'];

		\payment\PaymentTransactionLib::createForTransaction(SaleLib::getById($eSaleWithout['id']), new \payment\Payment([
			'method' => $eMethod,
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => -1.0,
			'paidAt' => \Clock::date(),
		]));

		$this->assertEquals(Sale::NOT_PAID, SaleLib::getById($eSaleWithout['id'])['paymentStatus'], 'l\'acompte sans facture est rendu');

		$response = $this->callApi('DELETE', 'sale/{id}', get: ['id' => $eSaleWithout['id']]);

		$this->assertEquals([200, FALSE], [$response['status'], Sale::model()->whereId($eSaleWithout['id'])->exists()], 'la vente se supprime : '.json_encode($response['body']));

		$body = $this->getDepositBody($eCustomer);
		$eSale = \payment\PaymentLib::getById($body['payment'])['sale'];

		$response = $this->callApi('POST', 'invoice/deposit', body: $body + ['customerElectronicAddress' => NULL, 'structureElectronicAddress' => NULL]);
		$this->assertEquals(201, $response['status'], json_encode($response['body']));

		$eInvoice = InvoiceLib::getById($response['body']['id']);
		InvoiceLib::associateDocument($eInvoice);

		// Comme `InvoiceLib::generate()`, sans rendre de PDF
		Invoice::model()->update($eInvoice, ['status' => Invoice::GENERATED, 'generation' => Invoice::SUCCESS]);

		InvoiceLib::createDepositCreditNote(InvoiceLib::getById($eInvoice['id']), new \payment\Payment(['method' => $eMethod, 'paidAt' => \Clock::date()]), \Clock::date());

		$this->assertEquals(2, Invoice::model()->whereDepositSale($eSale)->count(), 'la facture d\'acompte et son avoir');
		$this->assertEquals(Sale::NOT_PAID, SaleLib::getById($eSale['id'])['paymentStatus'], 'l\'avoir rend l\'acompte entier');

		$response = $this->callApi('DELETE', 'sale/{id}', get: ['id' => $eSale['id']]);

		$this->assertEquals([412, 'accept_delete'], [$response['status'], $response['body'][0]['code'] ?? NULL], json_encode($response['body']));

		// La suppression qui ne passe pas par la route, celle d'une page restée ouverte
		SaleLib::delete(SaleLib::getById($eSale['id']));

		$this->assertTrue(Sale::model()->whereId($eSale['id'])->exists(), 'la vente reste');
		$this->assertEquals(2, \payment\Payment::model()->whereSale($eSale)->count(), 'avec ses deux règlements');

	}

	/** Les champs dits obligatoires d'une facture sont ceux sans lesquels la route refuse l'appel, et ils lui suffisent. */
	public function testInvoiceRequiresThePublishedFields(): void {

		$schema = $this->getSchema($this->getSpec(), '/invoice', 'post');
		$required = $schema['required'] ?? [];
		$body = $this->getBody($this->getCustomer());

		$response = $this->callApi('POST', 'invoice', body: ['customer' => $body['customer']]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals($required, ['customer', ...array_map(fn(string $code) => preg_replace('/^Invoice::(.+)\.missing$/', '$1', $code), array_column($response['body'], 'code'))], 'les champs publiés comme obligatoires sont ceux qui manquent');

		$response = $this->callApi('POST', 'invoice', body: array_intersect_key($body, array_flip($required)));

		$this->assertEquals(201, $response['status'], json_encode($response['body']));

	}

	/** Une vente se désigne par son identifiant, nombre ou texte : « 5abc » ou 5.9 facturaient la vente 5. */
	public function testSalesAreIdentifiers(): void {

		$body = $this->getBody($this->getCustomer());
		$id = $body['sales'][0];

		foreach([[$id.'abc'], [$id + 0.9], [[$id]], [TRUE], TRUE, [$id, 'abc'], [NULL]] as $sales) {

			$response = $this->callApi('POST', 'invoice', body: ['sales' => $sales] + $body);

			$this->assertEquals([400, ['Invoice::sales.ids']], [$response['status'], array_column($response['body'], 'code')], json_encode($sales));

		}

		$this->assertEquals(0, Invoice::model()->whereCustomer($body['customer'])->count(), 'aucune facture créée par un envoi refusé');

		$response = $this->callApi('POST', 'invoice', body: ['sales' => []] + $body);

		$this->assertEquals([400, ['Invoice::sales.accepted']], [$response['status'], array_column($response['body'], 'code')], 'sans vente, le refus reste celui d\'avant');

		$response = $this->callApi('POST', 'invoice', body: ['sales' => [(string)$id]] + $body);

		$this->assertEquals([201, [$id]], [$response['status'], $response['body']['sales'] ?? NULL], 'un identifiant en texte est pris : '.json_encode($response['body']));

	}

	/** La création lit au moins une vente et deux états : la lecture en rend quatre. */
	public function testInvoicePublishesTheValuesTheRouteAccepts(): void {

		$properties = $this->getSchema($this->getSpec(), '/invoice', 'post')['properties'];
		$body = $this->getBody($this->getCustomer());

		$this->assertEquals([1, 'integer'], [$properties['sales']['minItems'] ?? NULL, $properties['sales']['items']['type'] ?? NULL], 'sales est une liste d\'identifiants, jamais vide');
		$this->assertEquals([Invoice::DRAFT, Invoice::CONFIRMED], $properties['status']['enum'] ?? NULL);

		$response = $this->callApi('POST', 'invoice', body: ['sales' => []] + $body);

		$this->assertEquals([400, 'Invoice::sales.accepted'], [$response['status'], $response['body'][0]['code'] ?? NULL], json_encode($response['body']));

		$response = $this->callApi('POST', 'invoice', body: ['status' => Invoice::GENERATED] + $body);

		$this->assertEquals([400, 'Invoice::status.check'], [$response['status'], $response['body'][0]['code'] ?? NULL], json_encode($response['body']));

	}

	public function testCreationRequiresTheCustomer(): void {

		$body = $this->getBody($this->getCustomer());
		unset($body['customer']);

		$response = $this->callApi('POST', 'invoice', body: $body);

		$this->assertEquals([400, 'missing_customer'], [$response['status'], $response['body'][0]['code'] ?? NULL]);

	}

	public function testProCustomerRequiresTheAddresses(): void {

		$body = $this->getBody($this->getCustomerProComplete());

		$response = $this->callApi('POST', 'invoice', body: $body);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals(['Invoice::customerElectronicAddress.missing', 'Invoice::structureElectronicAddress.missing'], array_column($response['body'], 'code'), 'les deux adresses sont les seuls champs qui manquent');

		$response = $this->callApi('POST', 'invoice', body: $body + self::ADDRESSES);

		$this->assertEquals(201, $response['status'], json_encode($response['body']));
		$this->assertEquals(self::ADDRESSES, $this->getAddresses($response['body']['id']), 'les deux adresses envoyées sont enregistrées');

	}

	public function testProDepositRequiresTheAddresses(): void {

		$body = $this->getDepositBody($this->getCustomerProComplete());

		$response = $this->callApi('POST', 'invoice/deposit', body: $body);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals(['Invoice::customerElectronicAddress.missing', 'Invoice::structureElectronicAddress.missing'], array_column($response['body'], 'code'), 'les deux adresses sont les seuls champs qui manquent');

		$response = $this->callApi('POST', 'invoice/deposit', body: $body + self::ADDRESSES);

		$this->assertEquals(201, $response['status'], json_encode($response['body']));
		$this->assertEquals(self::ADDRESSES, $this->getAddresses($response['body']['id']), 'les deux adresses envoyées sont enregistrées');

	}

	public function testPrivateCustomerIgnoresTheAddresses(): void {

		$response = $this->callApi('POST', 'invoice', body: $this->getBody($this->getCustomer()) + self::ADDRESSES);

		$this->assertEquals(201, $response['status'], json_encode($response['body']));
		$this->assertEquals(array_fill_keys(array_keys(self::ADDRESSES), NULL), $this->getAddresses($response['body']['id']), 'la facture d\'un particulier n\'enregistre aucune adresse');

	}

	/** Une facture ou un acompte relu, puis renvoyé à la création : chaque champ que la référence ne liste pas est refusé. */
	public function testCreationRefusesTheReadFields(): void {

		$spec = $this->getSpec();

		foreach([
			'invoice' => $this->getBody($this->getCustomer()),
			'invoice/deposit' => $this->getDepositBody($this->getCustomer())
		] as $route => $body) {

			$published = $this->getSchema($spec, '/'.$route, 'post')['properties'];
			$create = $this->callApi('POST', $route, body: $body);

			$this->assertEquals(201, $create['status'], $route.' : '.json_encode($create['body']));

			$readOnly = array_diff_key($create['body'], $published);

			$this->assertEquals([], array_diff(['id', 'comment', 'number'], array_keys($readOnly)), $route.' : champs que la lecture rend et que la création ne liste pas');

			// Le corps d'un élément pas encore facturé : sans la garde, il se créerait
			$body = ($route === 'invoice') ? $this->getBody($this->getCustomer()) : $this->getDepositBody($this->getCustomer());
			$count = Invoice::model()->whereStructure($this->eStructure)->count();

			foreach($readOnly as $property => $value) {

				$response = $this->callApi('POST', $route, body: $body + [$property => $value]);

				$this->assertEquals([400, ['property_not_written']], [$response['status'], array_column($response['body'], 'code')], $route.' '.$property.' : '.json_encode($response['body']));

			}

			$this->assertEquals($count, Invoice::model()->whereStructure($this->eStructure)->count(), $route.' : aucune facture créée par un envoi refusé');

		}

	}

	/** `$reference` est lu par la classe API, le reste vient de la liste du Lib pour ce profil. */
	private function assertFields(array $properties, string $reference, string $profile, string $label): void {

		// Le client dont la liste est la plus longue : un professionnel en France, avec un SIRET
		$eInvoice = InvoiceLib::getNew($this->eStructure, $profile)->merge([
			'customer' => new Customer([
				'type' => Customer::PRO,
				'siret' => '00000005900014',
				'invoiceCountry' => $this->eStructure['legalCountry'],
			])
		]);
		$expected = [$reference, ...InvoiceLib::getPropertiesCreate()($eInvoice)];

		$this->assertEquals([], array_values(array_diff($expected, array_keys($properties))), $label.' publie tout ce que la route lit');
		$this->assertEquals([], array_values(array_diff(array_keys($properties), $expected)), $label.' ne publie rien que la route ne lit pas');

	}

	private function assertReference(array $schema, string $element, string $label): void {

		$this->assertEquals(['integer', 'int64', 1], [$schema['type'] ?? NULL, $schema['format'] ?? NULL, $schema['example'] ?? NULL], $label.' est un identifiant, avec un exemple');
		$this->assertTrue(str_contains($schema['description'] ?? '', 'élément `'.$element.'`'), $label.' dit l\'élément qu\'il désigne');

	}

	private function assertAddresses(array $properties, string $label): void {

		foreach(array_keys(self::ADDRESSES) as $property) {
			$this->assertEquals(['string', TRUE], [$properties[$property]['type'] ?? NULL, $properties[$property]['nullable'] ?? NULL], $label.' '.$property.' est un texte qui peut être nul');
		}

	}

	private function getSpec(): array {

		$libModule = new \dev\ModuleLib();
		$libModule->load();

		return \dev\ApiDocLib::buildOpenApiSpec(\dev\ApiDocLib::getDocumentedModules(), $libModule);

	}

	/** Le corps publié d'une écriture : celui d'une modification range ses champs sous `oneOf`. */
	private function getSchema(array $spec, string $path, string $method): array {

		$schema = $spec['paths'][$path][$method]['requestBody']['content']['application/json']['schema'];
		$body = ['properties' => []];

		foreach([$schema, ...($schema['oneOf'] ?? [])] as $part) {

			if(isset($part['$ref'])) {
				$part = $spec['components']['schemas'][substr($part['$ref'], strlen('#/components/schemas/'))];
			}

			$body['properties'] += $part['properties'] ?? [];
			$body += $part;

		}

		return $body;

	}

	/** Un professionnel qui se facture : l'API refuse celui qui n'a ni SIRET ni adresse postale avant de lire les champs. */
	private function getCustomerProComplete(): Customer {

		$eCustomer = $this->getCustomerPro();
		$eCustomer->merge([
			'siret' => '00000005900014',
			'invoiceStreet1' => '1 rue du Décor',
			'invoicePostcode' => '63000',
			'invoiceCity' => 'Clermont-Ferrand',
			'destination' => Customer::INDIVIDUAL,
		]);

		// Sans build() : l'état de la fiche est posé, sa validation est éprouvée par CustomerApi
		CustomerLib::update($eCustomer, ['siret', 'invoiceStreet1', 'invoicePostcode', 'invoiceCity', 'destination']);

		return CustomerLib::getById($eCustomer['id']);

	}

	private function getBody(Customer $eCustomer): array {

		$eSale = $this->createSale($eCustomer);

		// Une vente sans article ne se facture pas
		$this->createItem($eSale);

		return [
			'customer' => $eCustomer['id'],
			'sales' => [$eSale['id']],
			'date' => \Clock::date(),
			'dueDate' => date('Y-m-d', strtotime(\Clock::date().' + 30 days')),
			'paymentCondition' => NULL,
			'header' => NULL,
			'footer' => NULL,
			'status' => Invoice::DRAFT,
		];

	}

	private function createCustomerPro(): Customer {

		$eCustomer = new Customer([
			'structure' => $this->eStructure,
			'type' => Customer::PRO,
			'destination' => NULL,
			'user' => new \user\User(),
			'commercialName' => 'Client professionnel du décor',
			'siret' => '00000005900014',
			'discount' => 0,
			'invoiceStreet1' => '1 rue du Test',
			'invoicePostcode' => '35000',
			'invoiceCity' => 'Rennes',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		CustomerLib::create($eCustomer);

		return CustomerLib::getById($eCustomer['id']);

	}

	/** Une vente confirmée dont un premier règlement est encaissé, à facturer en acompte. */
	private function getDepositBody(Customer $eCustomer): array {

		$eSale = $this->createSale($eCustomer, ['preparationStatus' => Sale::CONFIRMED]);
		$this->createItem($eSale);

		$response = $this->callApi('PATCH', 'sale/{id}/payments', body: [
			'payments' => [
				[
					'method' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER)['id'],
					'amountIncludingVat' => 1.0,
					'status' => \payment\Payment::PAID,
					'paidAt' => \Clock::date(),
				]
			]
		], get: ['id' => $eSale['id']]);

		$this->assertEquals([200, Sale::PARTIAL_PAID], [$response['status'], $response['body']['paymentStatus'] ?? NULL], json_encode($response['body']));

		return [
			'payment' => $response['body']['payments'][0]['id'],
			'date' => \Clock::date(),
			'header' => NULL,
			'footer' => NULL,
			'status' => Invoice::DRAFT,
		];

	}

	private function getAddresses(int $id): array {

		$properties = array_keys(self::ADDRESSES);

		return Invoice::model()
			->select($properties)
			->whereId($id)
			->get()
			->extracts($properties);

	}

}
?>
