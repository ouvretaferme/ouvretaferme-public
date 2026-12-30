<?php
namespace selling;

/**
 * Une modification par l'API qui n'envoie qu'une partie d'une adresse garde les autres telles qu'elles sont enregistrées,
 * et l'adresse qui en résulte est jugée comme à l'écran : entière ou vide (`\user\User::buildAddress()`).
 *
 * Les routes se lisent dans la spécification publiée : une route neuve qui modifie un élément dont elle rend l'adresse
 * rougit tant qu'elle n'est pas déclarée dans ROUTES, donc jouée, ou dans READ_ONLY.
 *
 * Lancement : dev/test package=selling file=AddressPartApi
 */
class AddressPartApiTest extends \catalog\CatalogFixtureTest {

	const ROUTES = [
		'customer/{id}' => ['delivery', 'invoice'],
		'sale/{id}' => ['delivery'],
	];

	// Le tiers rend l'adresse de son siège, que seul l'écran modifie (`ThirdPartyLib::getPropertiesUpdate()`)
	const READ_ONLY = [
		'thirdParty/{id}' => ['legal'],
	];

	// Les routes de création qui écrivent une adresse : le corps d'une création porte toutes ses propriétés, une partie
	// absente y est refusée par le cadriciel avant `propertyAddress()`
	const CREATE = [
		'customer' => ['delivery', 'invoice'],
	];

	// Les PUT qui ne rendent pas un élément nommé : chacun range les filles d'un élément et ne rend que leur ordre
	const NO_SCHEMA = [
		'chapter/{id}/lessonsOrder' => 'rend l\'ordre des leçons du chapitre',
		'course/{id}/chaptersOrder' => 'rend l\'ordre des chapitres de la formation',
		'lesson/{id}/blocksOrder' => 'rend l\'ordre des blocs de la leçon',
		'lesson/{id}/questionsOrder' => 'rend l\'ordre des questions de la leçon',
	];

	const ADDRESS = ['Street1' => '1 rue du Décor', 'Street2' => 'Bâtiment A', 'Postcode' => '63450', 'City' => 'Saint-Amant-Tallende'];

	protected function getTransactionModel(): \ModuleModel {
		return new CustomerModel();
	}

	public function testEveryRouteIsDeclared(): void {

		$libModule = new \dev\ModuleLib();
		$libModule->load();

		$spec = \dev\ApiDocLib::buildOpenApiSpec(\dev\ApiDocLib::getDocumentedModules(), $libModule);

		$routes = [];
		$creates = [];
		$noSchema = [];

		foreach($spec['paths'] as $path => $operations) {

			$route = substr($path, 1);

			if(isset($operations['put'])) {

				// Ce que la route rend et non le corps publié, qui tait une propriété que l'état de l'élément commande : celui
				// de sale/{id} ne nomme pas l'adresse de livraison
				$reference = $operations['put']['responses']['200']['content']['application/json']['schema']['$ref'] ?? NULL;

				if($reference === NULL) {
					$noSchema[] = $route;
				} else {
					$routes += $this->getAddressPrefixes($route, $spec['components']['schemas'][substr($reference, strlen('#/components/schemas/'))]);
				}

			}

			foreach(['post', 'patch'] as $method) {

				$schema = $operations[$method]['requestBody']['content']['application/json']['schema'] ?? [];

				if(isset($schema['$ref'])) {
					$schema = $spec['components']['schemas'][substr($schema['$ref'], strlen('#/components/schemas/'))];
				}

				$creates += $this->getAddressPrefixes($route, $schema);

			}

		}

		ksort($routes);
		ksort($creates);
		sort($noSchema);

		$this->assertEquals(self::ROUTES + self::READ_ONLY, $routes, 'chaque route qui modifie un élément et en rend l\'adresse est déclarée');
		$this->assertEquals(self::CREATE, $creates, 'chaque création ou action qui écrit une adresse est déclarée');
		$this->assertEquals(array_keys(self::NO_SCHEMA), $noSchema, 'chaque PUT qui ne rend pas un élément nommé est déclaré avec sa raison');

	}

	/** Une partie absente d'une création est refusée sous son nom, l'adresse ne se construit pas à moitié. */
	public function testCreateWithoutPartIsRefused(): void {

		// customer est la seule création déclarée, son corps s'écrit ici
		foreach(self::CREATE['customer'] as $prefix) {

			foreach(array_keys(self::ADDRESS) as $part) {

				$body = $this->getCustomerBody();
				unset($body[$prefix.$part]);

				$label = 'POST customer sans '.$prefix.$part;
				$response = $this->callApi('POST', 'customer', body: $body);

				$this->assertEquals(400, $response['status'], $label.' : '.json_encode($response['body']));
				$this->assertEquals(['Customer::'.$prefix.$part.'.missing'], array_column($response['body'], 'code'), $label.', son refus est le seul');

			}

		}

	}

	public function testReadOnlyAddressIsNotWritten(): void {

		$properties = \thirdParty\ThirdPartyLib::getPropertiesUpdate('api');

		$this->assertEquals([], preg_grep('/^legal(Street1|Street2|Postcode|City)$/', $properties), 'l\'API ne modifie pas l\'adresse d\'un tiers');

	}

	public function testPartAloneKeepsTheOthers(): void {

		foreach($this->getCases() as [$route, $prefix, $e]) {

			foreach(['Street1' => '2 rue Neuve', 'Street2' => NULL, 'Postcode' => '63122', 'City' => 'Ceyrat'] as $part => $value) {

				$this->setAddress($route, $prefix, $e, self::ADDRESS);

				$label = 'PUT '.$route.' '.$prefix.$part;
				$response = $this->callApi('PUT', $route, body: ['properties' => [$prefix.$part], $prefix.$part => $value], get: ['id' => $e['id']]);

				$this->assertEquals(200, $response['status'], $label.' : '.json_encode($response['body']));
				$this->assertEquals(array_merge(self::ADDRESS, [$part => $value]), $this->getAddress($prefix, $e), $label.', les autres parties restent');

			}

		}

	}

	public function testIncompleteAddressIsRefused(): void {

		$empty = array_fill_keys(array_keys(self::ADDRESS), NULL);

		foreach($this->getCases() as [$route, $prefix, $e]) {

			$module = substr($e->getModule(), strlen('selling\\'));

			// La ville seule d'un élément sans adresse, puis la ville effacée d'une adresse entière
			foreach([
				[$empty, 'Ceyrat', [$module.'::'.$prefix.'Street1.check', $module.'::'.$prefix.'Postcode.check', $module.'::'.$prefix.'Address.empty']],
				[self::ADDRESS, NULL, [$module.'::'.$prefix.'City.check', $module.'::'.$prefix.'Address.empty']],
			] as [$address, $city, $codes]) {

				$this->setAddress($route, $prefix, $e, $address);

				$label = 'PUT '.$route.' '.$prefix.'City '.json_encode($city);
				$response = $this->callApi('PUT', $route, body: ['properties' => [$prefix.'City'], $prefix.'City' => $city], get: ['id' => $e['id']]);

				$this->assertEquals(400, $response['status'], $label.' : '.json_encode($response['body']));
				$this->assertEquals($codes, array_column($response['body'], 'code'), $label.', le refus nomme ce qui manque : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));
				$this->assertEquals($address, $this->getAddress($prefix, $e), $label.', rien n\'est écrit');

			}

		}

	}

	/** Un élément neuf ne porte pas le reste de l'adresse : sa création construit les quatre parties, ou aucune. */
	public function testCreateBuildsTheWholeAddress(): void {

		$message = NULL;

		try {
			new Customer(['structure' => $this->eStructure])->build(['invoiceCity'], ['invoiceCity' => 'Ceyrat'], new \PropertyList('create', 'api'));
		} catch(\Exception $e) {
			$message = $e->getMessage();
		}

		$this->assertEquals('Invalid address build', $message);

	}

	private function getCases(): array {

		$elements = [
			'customer/{id}' => $this->getCustomer(),
			// Une vente livrée ne laisse plus modifier son adresse (`Sale::acceptUpdateDeliveryAddress()`)
			'sale/{id}' => $this->once('sale', fn() => $this->createSale($this->getCustomer(), ['preparationStatus' => Sale::CONFIRMED])),
		];

		$cases = [];

		foreach(self::ROUTES as $route => $prefixes) {
			foreach($prefixes as $prefix) {
				$cases[] = [$route, $prefix, $elements[$route]];
			}
		}

		return $cases;

	}

	private function setAddress(string $route, string $prefix, \Element $e, array $address): void {

		$body = array_combine(array_map(fn(string $part) => $prefix.$part, array_keys($address)), $address);

		$response = $this->callApi('PUT', $route, body: ['properties' => array_keys($body)] + $body, get: ['id' => $e['id']]);

		$this->assertEquals(200, $response['status'], 'PUT '.$route.', les quatre parties de '.$prefix.' ensemble : '.json_encode($response['body']));

	}

	/** Un client particulier, ses deux adresses entières. */
	private function getCustomerBody(): array {

		$country = $this->eStructure['legalCountry']['id'];

		$body = [
			'category' => Customer::PRIVATE,
			'firstName' => 'Adresse',
			'lastName' => 'API '.uniqid(),
			'commercialName' => NULL,
			'name' => NULL,
			'legalName' => NULL,
			'contactName' => NULL,
			'deliveryCountry' => $country,
			'invoiceCountry' => $country,
			'walletEnabled' => FALSE,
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

		foreach(['invoice', 'delivery'] as $prefix) {
			foreach(self::ADDRESS as $part => $value) {
				$body[$prefix.$part] = $value;
			}
		}

		return $body;

	}

	/** Les adresses qu'un schéma nomme, par le préfixe de leurs parties, jusqu'aux objets qu'il décrit en ligne. */
	private function getAddressPrefixes(string $route, array $schema): array {

		preg_match_all('/"([a-zA-Z]*)(?:Street1|Street2|Postcode|City)"/', json_encode($schema), $matches);

		$prefixes = array_unique($matches[1]);
		sort($prefixes);

		return $prefixes ? [$route => $prefixes] : [];

	}

	private function getAddress(string $prefix, \Element $e): array {

		$parts = array_keys(self::ADDRESS);

		$written = $e->getModule()::model()
			->select(array_map(fn(string $part) => $prefix.$part, $parts))
			->whereId($e['id'])
			->get()
			->getArrayCopy();

		return array_combine($parts, array_map(fn(string $part) => $written[$prefix.$part], $parts));

	}

}
?>
