<?php
namespace selling;

/**
 * Un nom, un SIRET, un numéro de TVA, une application de la TVA ou une adresse électronique que la fiche d'un client
 * ne peut pas garder est refusé par l'API sous le nom de son champ, au lieu d'être écarté derrière un 200 ou un 201.
 * Une fiche relue se renvoie telle quelle, et l'écran, qui poste les champs qu'il masque, les écarte toujours sans
 * message.
 *
 * Ce que la liste d'une catégorie ne porte pas (le contact d'un particulier, le SIRET d'un point de vente) se refuse
 * par `property_not_written` ou `property_not_allowed`, avant la construction à la modification, après elle à la création
 * (`CreateIgnoredApi`) : ce n'est pas l'objet de ce fichier.
 *
 * Lancement : dev/test package=selling file=CustomerReplacedApi
 */
class CustomerReplacedApiTest extends \catalog\CatalogFixtureTest {

	const SIRET = '12345678901234';

	/** Les valeurs d'essai, différentes de celles que porte le client de getBody(). */
	const VALUES = [
		'name' => 'Un autre nom',
		'firstName' => 'Lucie',
		'lastName' => 'Durand',
		'commercialName' => 'Une autre société',
		'siret' => self::SIRET,
		'vatNumber' => 'DE123456789',
		'vatApplication' => Customer::INTRACOM,
		'electronicAddress' => '0225:123456789',
	];

	/** Ce que chaque client ne peut pas garder, par catégorie et pays de facturation. */
	const REPLACED = [
		[Customer::PRIVATE, 'FR', ['name', 'commercialName', 'siret', 'vatNumber', 'vatApplication']],
		[Customer::PRIVATE, 'DE', ['name', 'commercialName', 'siret', 'vatNumber', 'vatApplication']],
		[Customer::PRO, 'FR', ['name', 'firstName', 'lastName']],
		[Customer::PRO, 'DE', ['name', 'firstName', 'lastName', 'siret', 'electronicAddress']],
		[Customer::PRO, 'CH', ['name', 'firstName', 'lastName', 'siret', 'electronicAddress']],
		[Customer::COLLECTIVE, 'FR', ['firstName', 'lastName', 'commercialName']],
		[Customer::COLLECTIVE, 'DE', ['firstName', 'lastName', 'commercialName']],
	];

	protected function getTransactionModel(): \ModuleModel {
		return new CustomerModel();
	}

	/** Un corps complet qui ne remplit que les champs de sa catégorie. */
	private function getBody(string $category, string $country = 'FR', array $override = []): array {

		$countryId = \user\CountryLib::getByCode($country)['id'];

		return $override + match($category) {
			Customer::PRIVATE => ['firstName' => 'Jeanne', 'lastName' => 'Martin'],
			Customer::PRO => ['commercialName' => 'Société du test', 'contactName' => 'Jeanne Contact'],
			Customer::COLLECTIVE => ['name' => 'Marché du test'],
		} + [
			'category' => $category,
			'firstName' => NULL,
			'lastName' => NULL,
			'commercialName' => NULL,
			'name' => NULL,
			'legalName' => NULL,
			'contactName' => NULL,
			'deliveryCountry' => $countryId,
			'invoiceCountry' => $countryId,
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
		];

	}

	private function create(string $category, string $country = 'FR', array $override = []): int {

		$response = $this->callApi('POST', 'customer', body: $this->getBody($category, $country, $override));

		$this->assertEquals(201, $response['status'], $category.' en '.$country.' est créé : '.json_encode($response['body']));

		return $response['body']['id'];

	}

	private function put(int $id, array $body): array {
		return $this->callApi('PUT', 'customer/{id}', body: $body, get: ['id' => $id]);
	}

	/** La fiche telle que l'API la rend, donc telle qu'un logiciel connecté la renvoie. */
	private function read(int $id): array {
		return $this->callApi('GET', 'customer/{id}', get: ['id' => $id])['body'];
	}

	private function assertCodes(array $codes, array $response, string $label): void {
		$this->assertEquals([400, $codes], [$response['status'], array_column($response['body'], 'code')], $label.' : '.json_encode($response['body']));
	}

	/**
	 * Chaque valeur écartée est le seul refus de son envoi, par les trois gestes qui écrivent une fiche, et rien n'est
	 * écrit.
	 */
	public function testReplacedValueIsRefused(): void {

		foreach(self::REPLACED as [$category, $country, $properties]) {

			$id = $this->create($category, $country);
			$before = $this->read($id);

			foreach($properties as $property) {

				$case = $category.' en '.$country.', '.$property;
				$codes = ['Customer::'.$property.'.unavailable'];
				$value = self::VALUES[$property];

				$count = Customer::model()->whereStructure($this->eStructure)->count();

				$this->assertCodes($codes, $this->callApi('POST', 'customer', body: $this->getBody($category, $country, [$property => $value])), $case.' à la création');
				$this->assertEquals($count, Customer::model()->whereStructure($this->eStructure)->count(), $case.' : aucun client n\'est créé');

				$this->assertCodes($codes, $this->put($id, [$property => $value] + $before), $case.' en modification complète');
				$this->assertCodes($codes, $this->put($id, ['properties' => [$property], $property => $value]), $case.' en modification d\'un champ');

			}

			$this->assertEquals($before, $this->read($id), $category.' en '.$country.' : la fiche n\'a pas bougé');

		}

	}

	/** Un corps qui remplit tout est refusé en une fois, un nom refusé n'empêchant pas de juger celui qui n'en dépend pas. */
	public function testEveryReplacedValueIsNamed(): void {

		$response = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRO, override: ['firstName' => 'Jeanne', 'lastName' => 'Martin', 'name' => 'Jeanne Martin']));

		$this->assertCodes(['Customer::firstName.unavailable', 'Customer::lastName.unavailable', 'Customer::name.unavailable'], $response, 'professionnel');

		$response = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRIVATE, override: ['commercialName' => 'Une société', 'name' => 'Une société']));

		$this->assertCodes(['Customer::commercialName.unavailable', 'Customer::name.unavailable'], $response, 'particulier');

		// Le numéro de TVA refusé n'empêche pas de juger une application de la TVA que la fiche n'a pas
		$response = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRIVATE, override: ['vatNumber' => self::VALUES['vatNumber'], 'vatApplication' => self::VALUES['vatApplication']]));

		$this->assertCodes(['Customer::vatNumber.unavailable', 'Customer::vatApplication.unavailable'], $response, 'particulier, sa TVA');

	}

	/**
	 * Le contact n'est dans la liste que d'un professionnel (`CustomerLib::getPropertiesDefault()`), aucune route ne le
	 * construit donc pour un autre : le refus se joue sur `build()`.
	 */
	public function testReplacedContactIsRefusedByBuild(): void {

		$eCustomer = CustomerLib::getById($this->create(Customer::PRIVATE));

		$fw = new \FailWatch();
		$eCustomer->build(['contactName'], ['contactName' => 'Jeanne Contact'], new \PropertyList('update', 'api'));

		$this->assertEquals(1, count($fw->get()), json_encode($fw->get()));
		$this->assertTrue($fw->has('Customer::contactName.unavailable'), json_encode($fw->get()));

	}

	/**
	 * Le nom d'un particulier ou d'un professionnel se déduit d'autres champs, que le message nomme. Les autres refus
	 * gardent le message commun.
	 */
	public function testMessageOfNameTellsWhichFieldsToSend(): void {

		foreach([
			[Customer::PRIVATE, ['firstName', 'lastName'], ['commercialName']],
			[Customer::PRO, ['commercialName'], ['firstName', 'lastName']],
		] as [$category, $told, $untold]) {

			$response = $this->callApi('POST', 'customer', body: $this->getBody($category, override: ['name' => 'Un autre nom']));
			$message = (string)($response['body'][0]['message'] ?? '');

			$this->assertCodes(['Customer::name.unavailable'], $response, $category);

			foreach($told as $property) {
				$this->assertTrue(str_contains($message, $property), $category.', le message nomme '.$property.' : '.$message);
			}

			foreach($untold as $property) {
				$this->assertFalse(str_contains($message, $property), $category.', le message ne nomme pas '.$property.' : '.$message);
			}

		}

		$response = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRIVATE, override: ['siret' => self::SIRET]));

		$this->assertEquals(\api\AlertUi::getError('Api::property.unavailable', ['property' => 'siret']), $response['body'][0]['message'] ?? NULL, 'le message commun dit d\'envoyer null');

	}

	/** Une fiche relue se renvoie telle quelle, champs déduits et vides compris. */
	public function testReadBodyIsAccepted(): void {

		foreach([
			[Customer::PRIVATE, 'FR', []],
			[Customer::PRIVATE, 'DE', []],
			[Customer::PRO, 'FR', ['siret' => self::SIRET, 'electronicAddress' => '0225:123456789', 'legalName' => 'Raison du test']],
			[Customer::PRO, 'DE', ['vatNumber' => 'DE123456789', 'vatApplication' => Customer::INTRACOM]],
			[Customer::PRO, 'CH', []],
			[Customer::COLLECTIVE, 'FR', []],
			[Customer::COLLECTIVE, 'DE', []],
		] as [$category, $country, $override]) {

			$id = $this->create($category, $country, $override);
			$before = $this->read($id);

			$this->assertTrue(($before['name'] ?? NULL) !== NULL, $category.' en '.$country.' : la fiche porte un nom');

			$response = $this->put($id, $before);

			$this->assertEquals(200, $response['status'], $category.' en '.$country.' : '.json_encode($response['body']));
			$this->assertEquals($before, $this->read($id), $category.' en '.$country.' : rien ne change');

		}

	}

	/** Une valeur écartée passe quand elle est celle que la fiche portait : le corps vient d'être relu. */
	public function testReadBodyWithOneChangeIsAccepted(): void {

		// Le nom commercial change, l'ancien nom reste dans le corps
		$id = $this->create(Customer::PRO);
		$response = $this->put($id, ['commercialName' => 'Société renommée'] + $this->read($id));

		$this->assertEquals([200, 'Société renommée'], [$response['status'], $response['body']['name'] ?? NULL], json_encode($response['body']));

		// De même pour le nom d'un particulier
		$id = $this->create(Customer::PRIVATE);
		$response = $this->put($id, ['lastName' => 'Durand'] + $this->read($id));

		$this->assertEquals([200, 'Jeanne DURAND'], [$response['status'], $response['body']['name'] ?? NULL], json_encode($response['body']));

		// Un professionnel passe en Allemagne avec le SIRET et l'adresse électronique d'avant, que sa fiche perd
		$id = $this->create(Customer::PRO, override: ['siret' => self::SIRET, 'electronicAddress' => '0225:123456789']);
		$response = $this->put($id, ['invoiceCountry' => \user\CountryLib::getByCode('DE')['id']] + $this->read($id));

		$this->assertEquals([200, NULL, NULL], [$response['status'], $response['body']['siret'] ?? NULL, $response['body']['electronicAddress'] ?? NULL], json_encode($response['body']));

		// Un particulier devient professionnel avec ses prénom et nom d'avant
		$id = $this->create(Customer::PRIVATE);
		$response = $this->put($id, ['category' => Customer::PRO, 'commercialName' => 'Société de Jeanne'] + $this->read($id));

		$this->assertEquals([200, Customer::PRO, 'Société de Jeanne', NULL], [$response['status'], $response['body']['category'] ?? NULL, $response['body']['name'] ?? NULL, $response['body']['lastName'] ?? NULL], json_encode($response['body']));

		// Un professionnel devient particulier avec son nom commercial, son contact, son SIRET et sa TVA d'avant
		$id = $this->create(Customer::PRO, 'BE', ['vatNumber' => 'BE0123456789', 'vatApplication' => Customer::INTRACOM]);
		$response = $this->put($id, ['category' => Customer::PRIVATE, 'firstName' => 'Jeanne', 'lastName' => 'Martin'] + $this->read($id));

		$this->assertEquals(
			[200, Customer::PRIVATE, 'Jeanne MARTIN', NULL, NULL, NULL, Customer::NORMAL],
			[$response['status'], $response['body']['category'] ?? NULL, $response['body']['name'] ?? NULL, $response['body']['commercialName'] ?? NULL, $response['body']['contactName'] ?? NULL, $response['body']['vatNumber'] ?? NULL, $response['body']['vatApplication'] ?? NULL],
			json_encode($response['body'])
		);

	}

	/** Une valeur mise en forme, ou un nom qui est celui que la fiche déduira, n'a rien perdu. */
	public function testFormattedValueIsAccepted(): void {

		$create = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRO, override: ['name' => 'SOCIÉTÉ DU TEST', 'siret' => '123 456 789 01234', 'vatNumber' => 'fr 32 123 456 789']));

		$this->assertEquals([201, 'Société du test', self::SIRET, 'FR32123456789'], [$create['status'], $create['body']['name'] ?? NULL, $create['body']['siret'] ?? NULL, $create['body']['vatNumber'] ?? NULL], json_encode($create['body']));

		foreach(['Jeanne Martin', 'Jeanne MARTIN', 'JEANNE MARTIN'] as $name) {

			$create = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRIVATE, override: ['name' => $name]));

			$this->assertEquals([201, 'Jeanne MARTIN'], [$create['status'], $create['body']['name'] ?? NULL], $name.' : '.json_encode($create['body']));

		}

		// Le nom d'un client modifié se compare à celui que ses champs donneront
		$id = $this->create(Customer::PRIVATE);
		$response = $this->put($id, ['properties' => ['name', 'lastName'], 'lastName' => 'Durand', 'name' => 'Jeanne Durand']);

		$this->assertEquals([200, 'Jeanne DURAND'], [$response['status'], $response['body']['name'] ?? NULL], json_encode($response['body']));

		// Admis : une correction de casse sur le seul nom déduit passe sans s'écrire
		$response = $this->put($id, ['properties' => ['name'], 'name' => 'jeanne durand']);

		$this->assertEquals([200, 'Jeanne DURAND'], [$response['status'], $response['body']['name'] ?? NULL], json_encode($response['body']));

		// Un particulier peut n'avoir qu'un prénom ou qu'un nom
		foreach([['firstName' => NULL, 'name' => 'Martin'], ['lastName' => NULL, 'name' => 'Jeanne']] as $override) {

			$create = $this->callApi('POST', 'customer', body: $this->getBody(Customer::PRIVATE, override: $override));

			$this->assertEquals(201, $create['status'], json_encode($override).' : '.json_encode($create['body']));

		}

	}

	/** Un nom vide ou fait d'espaces n'en demande aucun, comme les autres champs que la catégorie n'a pas : la fiche garde le nom déduit et la TVA normale. */
	public function testEmptyNameIsAcceptedOnCreate(): void {

		foreach($this->getEmptyCases() as [$category, $empty, $properties, $name]) {

			$case = $category.', '.json_encode($empty);
			$create = $this->callApi('POST', 'customer', body: $this->getBody($category, override: array_fill_keys($properties, $empty)));

			$this->assertEquals([201, $name], [$create['status'], $create['body']['name'] ?? NULL], $case.' : '.json_encode($create['body']));
			$this->assertEquals(Customer::NORMAL, Customer::model()->whereId($create['body']['id'] ?? 0)->getValue('vatApplication'), $case);

		}

	}

	public function testEmptyNameIsAcceptedOnUpdate(): void {

		foreach($this->getEmptyCases() as [$category, $empty, $properties, $name]) {

			$case = $category.', '.json_encode($empty);
			$id = $this->create($category);

			$response = $this->put($id, ['properties' => ['name'], 'name' => $empty]);

			$this->assertEquals([200, $name], [$response['status'], $response['body']['name'] ?? NULL], $case.', le nom seul : '.json_encode($response['body']));

			$response = $this->put($id, array_fill_keys($properties, $empty) + $this->read($id));

			$this->assertEquals([200, $name], [$response['status'], $response['body']['name'] ?? NULL], $case.', le corps relu : '.json_encode($response['body']));
			$this->assertEquals(Customer::NORMAL, Customer::model()->whereId($id)->getValue('vatApplication'), $case);

		}

	}

	/** Pour chaque catégorie qui déduit son nom, les champs qu'elle n'a pas et que la route construit, vides puis faits d'espaces. */
	private function getEmptyCases(): array {

		return [
			[Customer::PRO, '', ['name', 'firstName', 'lastName'], 'Société du test'],
			[Customer::PRO, '   ', ['name', 'firstName', 'lastName'], 'Société du test'],
			[Customer::PRIVATE, '', ['name', 'commercialName', 'siret', 'vatNumber', 'vatApplication'], 'Jeanne MARTIN'],
			[Customer::PRIVATE, '   ', ['name', 'commercialName', 'siret', 'vatNumber', 'vatApplication'], 'Jeanne MARTIN'],
		];

	}

	/** Un nom collé avec un caractère que personne ne voit (sens d'écriture, caractère nul) se nettoie, comme à l'écran. */
	public function testInvisibleCharactersAreCleaned(): void {

		foreach([
			[Customer::PRO, ['commercialName' => "Soc\u{202E}iété\0 du test", 'contactName' => "Jeanne\u{2066} Contact"], ['name' => 'Société du test', 'commercialName' => 'Société du test', 'contactName' => 'Jeanne Contact']],
			[Customer::PRIVATE, ['firstName' => "Jea\0nne", 'lastName' => "Mar\u{202E}tin", 'name' => "Jeanne Mar\u{202E}tin\0"], ['name' => 'Jeanne MARTIN', 'firstName' => 'Jeanne', 'lastName' => 'Martin']],
			[Customer::COLLECTIVE, ['name' => "Marché\u{2069} du\0 test"], ['name' => 'Marché du test']],
		] as [$category, $names, $expected]) {

			$id = $this->create($category, override: $names);

			$this->assertEquals($expected, CustomerLib::getById($id)->extracts(array_keys($expected)), $category.' à la création');

			$response = $this->put($id, $names + $this->read($id));

			$this->assertEquals(200, $response['status'], $category.' à la modification : '.json_encode($response['body']));
			$this->assertEquals($expected, CustomerLib::getById($id)->extracts(array_keys($expected)), $category.' à la modification');

		}

	}

	/** Le nom d'un point de vente se saisit : il s'écrit, à la création comme à la modification. */
	public function testNameOfPointOfSaleIsWritten(): void {

		$id = $this->create(Customer::COLLECTIVE);

		$this->assertEquals('Marché du test', $this->read($id)['name']);

		$response = $this->put($id, ['name' => 'Marché du jeudi'] + $this->read($id));

		$this->assertEquals([200, 'Marché du jeudi'], [$response['status'], $response['body']['name'] ?? NULL], json_encode($response['body']));

	}

	/** Le corps que l'application de caisse envoie pour créer un point de vente, et lui seul : aucun autre champ, les noms qu'il n'a pas à null. */
	public function testPointOfSaleOfCashAppIsCreated(): void {

		$response = $this->callApi('POST', 'customer', body: [
			'category' => Customer::COLLECTIVE,
			'name' => 'Marché du jeudi',
			'firstName' => NULL,
			'lastName' => NULL,
			'commercialName' => NULL,
			'legalName' => NULL,
			'deliveryCountry' => \user\UserSetting::FR,
			'invoiceCountry' => \user\UserSetting::FR,
			'walletEnabled' => FALSE,
		]);

		$this->assertEquals(201, $response['status'], json_encode($response['body']));

		$eCustomer = CustomerLib::getById($response['body']['id']);

		$this->assertEquals([Customer::COLLECTIVE, 'Marché du jeudi'], [$eCustomer->getCategory(), $eCustomer['name']]);

	}

	/**
	 * Un client ne devient pas un point de vente, et la demande le dit : par la fiche relue, par le corps d'un point de
	 * vente, et par la catégorie seule.
	 */
	public function testCategoryCollectiveIsRefused(): void {

		foreach([Customer::PRIVATE, Customer::PRO] as $category) {

			$id = $this->create($category);
			$before = $this->read($id);

			$codes = ['Customer::category.user'];

			$this->assertCodes($codes, $this->put($id, ['category' => Customer::COLLECTIVE] + $before), $category.', fiche relue');
			$this->assertCodes($codes, $this->put($id, ['properties' => ['category'], 'category' => Customer::COLLECTIVE]), $category.', catégorie seule');

			$this->assertCodes($codes, $this->put($id, [
				'category' => Customer::COLLECTIVE,
				'name' => 'Marché du test',
				'firstName' => NULL,
				'lastName' => NULL,
				'commercialName' => NULL,
				'legalName' => NULL,
				'deliveryCountry' => $before['deliveryCountry'],
				'invoiceCountry' => $before['invoiceCountry'],
				'color' => NULL,
			]), $category.', corps d\'un point de vente');

			$this->assertEquals($before, $this->read($id), $category.' : la fiche n\'a pas bougé');

		}

	}

	/** Une catégorie refusée laisse au client son type d'avant : les champs de la nouvelle ne se jugent pas sur lui. */
	public function testRefusedCategoryIsTheOnlyRefusal(): void {

		$id = $this->create(Customer::PRIVATE);

		// Hors build() : une cagnotte se remplit par ses règlements, dont le test n'a que faire
		Customer::model()->update(new Customer(['id' => $id]), ['wallet' => 12.5]);

		$response = $this->put($id, [
			'category' => Customer::PRO,
			'name' => 'Une autre société',
			'commercialName' => 'Une autre société',
			'contactName' => 'Jeanne Contact',
			'siret' => self::SIRET,
			'vatNumber' => 'FR32123456789',
			'vatApplication' => Customer::INTRACOM,
			'electronicAddress' => '0225:123456789',
		] + $this->read($id));

		$this->assertCodes(['Customer::category.wallet'], $response, 'la cagnotte refuse la catégorie');

	}

	/** Un nom ne se déduit pas d'un champ refusé, dont le refus suffit. */
	public function testNameIsNotJudgedOnRefusedField(): void {

		foreach([
			[Customer::PRIVATE, 'firstName'],
			[Customer::PRIVATE, 'lastName'],
			[Customer::PRO, 'commercialName'],
		] as [$category, $property]) {

			$response = $this->callApi('POST', 'customer', body: $this->getBody($category, override: ['name' => 'Un autre nom', $property => ['zz']]));

			$this->assertCodes(['Customer::'.$property.'.check'], $response, $property.' refusé, à la création');

		}

	}

	/**
	 * L'annuaire de la facturation électronique rend l'adresse complète d'une adresse envoyée sans son schéma, et en
	 * corrige parfois le schéma (étape `exists`). La dev ne l'interroge pas : l'étape ajoutée ici tient sa place, après
	 * celles du produit, pour qu'une adresse complétée ne passe pas pour une adresse écartée.
	 */
	public function testElectronicAddressCompletedByDirectoryIsAccepted(): void {

		$body = $this->getBody(Customer::PRO, override: ['siret' => self::SIRET, 'electronicAddress' => '123456789']);

		$property = clone Customer::declaredFor(Customer::class)['electronicAddress'];
		$property->addAfterCheck('directory', function(?string &$electronicAddress): bool {

			$electronicAddress = '0225:'.$electronicAddress;

			return TRUE;

		});

		$l = new \PropertyList('create', 'api');
		$l->adoptDeclared(['electronicAddress' => $property]);

		$eCustomer = new Customer([
			'structure' => $this->eStructure,
			'user' => new \user\User(),
			'category' => Customer::PRO,
		]);

		$fw = new \FailWatch();
		$eCustomer->build(CustomerLib::getPropertiesCreate('api')($eCustomer), $body, $l);

		$this->assertTrue($fw->ok(), json_encode($fw->get()));
		$this->assertEquals('0225:123456789', $eCustomer['electronicAddress']);

	}

	/** Le formulaire poste les champs qu'il masque : ils s'effacent sans message, à la création comme à la modification. */
	public function testScreenStillEmptiesHiddenFields(): void {

		foreach([
			[Customer::PRIVATE, ['commercialName' => 'Société saisie avant', 'siret' => self::SIRET, 'vatNumber' => 'FR32123456789', 'vatApplication' => Customer::INTRACOM], 'Jeanne MARTIN'],
			[Customer::PRO, ['firstName' => 'Jeanne', 'lastName' => 'Martin'], 'Société du test'],
			[Customer::COLLECTIVE, ['firstName' => 'Jeanne', 'lastName' => 'Martin', 'commercialName' => 'Société saisie avant'], 'Marché du test'],
		] as [$category, $hidden, $name]) {

			$body = $hidden + $this->getBody($category);

			// Le nom affiché n'est que celui d'un point de vente, un autre client le poste masqué
			$body['name'] ??= 'Nom saisi avant';

			$expected = array_merge(array_fill_keys(array_keys($hidden), NULL), array_key_exists('vatApplication', $hidden) ? ['vatApplication' => Customer::NORMAL] : [], ['name' => $name]);

			$eCustomer = new Customer([
				'structure' => $this->eStructure,
				'user' => new \user\User(),
			]);

			$properties = CustomerLib::getPropertiesDefault('create', $category, $this->eStructure);

			$fw = new \FailWatch();
			$eCustomer->build($properties, $body, new \PropertyList('create'));

			$this->assertTrue($fw->ok(), $category.' à la création : '.json_encode($fw->get()));

			CustomerLib::create($eCustomer);

			$eCustomer = CustomerLib::getById($eCustomer['id']);

			$this->assertEquals($expected, $eCustomer->extracts(array_keys($expected)), $category.' à la création');

			$properties = CustomerLib::getPropertiesDefault('update', $category, $this->eStructure);

			$fw = new \FailWatch();
			$eCustomer->build($properties, $body, new \PropertyList('update'));

			$this->assertTrue($fw->ok(), $category.' à la modification : '.json_encode($fw->get()));

			CustomerLib::update($eCustomer, $properties);

			$this->assertEquals($expected, CustomerLib::getById($eCustomer['id'])->extracts(array_keys($expected)), $category.' à la modification');

		}

	}

}
?>
