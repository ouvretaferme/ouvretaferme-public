<?php
namespace dev;

/**
 * La condition d'écriture d'une modification (`ModuleApi::update()`, clé `expected`) : l'élément se relit sous
 * verrou dans une transaction, ses champs se comparent à ceux que l'appelant a lus, et un écart rend 409 sans
 * rien écrire. Sans la clé, rien ne change : ni relecture, ni transaction.
 *
 * Trois ressources du produit (product, member, customer, plus les unités pour le 412) et deux sondes : une
 * ressource produit dont les gestes se règlent par cas (`ApiExpectedProbeApi`), et une modification sans
 * identifiant posée sur la configuration de structure (`ApiExpectedConfigurationApi`), qui n'en publie aucune.
 *
 * Lancement : dev/test package=dev file=ApiExpected
 */
class ApiExpectedTest extends ApiTest {

	const PROBE = 'apiExpectedProbeAi/{id}';
	const CONFIGURATION = 'apiExpectedConfigurationAi';

	protected function getTransactionModel(): \ModuleModel {
		return new \product\ProductModel();
	}

	public function setUp(): void {

		parent::setUp();

		ApiExpectedProbeApi::reset();

		// Les sondes posent leur route à leur construction, comme une ressource du produit
		new ApiExpectedProbeApi();
		new ApiExpectedConfigurationApi();

	}

	public function tearDown(): void {

		$property = new \ReflectionProperty(\Api::class, 'routes');

		$routes = $property->getValue();

		unset($routes['PUT'][self::PROBE], $routes['PUT'][self::CONFIGURATION]);

		$property->setValue(NULL, $routes);

		ApiExpectedProbeApi::reset();

		parent::tearDown();

	}

	private function getStacks(): array {
		return array_map(fn(array $state) => $state['stack'], \ModuleModel::getTransactionStates());
	}

	private function createProduct(array $override = []): array {

		$response = $this->callApi('POST', 'product', body: array_merge([
			'unit' => NULL, 'name' => 'Condition API', 'category' => NULL, 'profile' => 'other',
			'reference' => NULL, 'compositionVisibility' => NULL, 'plant' => NULL,
			'variety' => NULL, 'packaging' => NULL, 'ingredients' => NULL,
			'frozen' => NULL, 'allergens' => NULL, 'distribution' => 'production', 'origin' => NULL,
			'additional' => NULL, 'description' => NULL, 'organic' => 'no', 'qualities' => [],
			'duplicateOf' => NULL, 'pro' => TRUE, 'private' => FALSE, 'proOrPrivate' => NULL,
			'proPrice' => 15.0, 'proPriceDiscount' => NULL, 'proPackaging' => NULL, 'privatePrice' => NULL,
			'privatePriceDiscount' => NULL, 'vat' => 'FR_VAT_NORMAL', 'proOrPrivatePrice' => NULL,
			'proAccountNumber' => NULL, 'privateAccountNumber' => NULL
		], $override));

		if($response['status'] !== 201) {
			throw new \Exception('produit refusé : '.json_encode($response['body']));
		}

		return $response['body'];

	}

	private function putName(string $route, int $id, string $name, ?array $expected): array {

		$body = ['properties' => ['name'], 'name' => $name];

		if($expected !== NULL) {
			$body['expected'] = $expected;
		}

		return $this->callApi('PUT', $route, body: $body, get: ['id' => $id]);

	}

	private function getName(int $id): string {
		return \product\Product::model()->whereId($id)->getValue('name');
	}

	private function assertRefusal(int $status, string $code, array $response, string $message): void {
		$this->assertEquals([$status, $code], [$response['status'], $response['body'][0]['code'] ?? NULL], $message.' : '.json_encode($response['body']));

		// Les refus de la clé lisent leur message dans \api\AlertUi, et non le repli anglais
		if(str_starts_with($code, 'expected_')) {

			$alert = \api\AlertUi::getError('Api::'.$code, $response['body'][0]['data'] ?? []);

			$this->assertTrue($alert !== NULL, $message.', message de Api::'.$code.' dans \api\AlertUi');
			$this->assertEquals($alert, $response['body'][0]['message'] ?? NULL, $message.', message rendu');

		}

	}

	/**
	 * Sans la clé, la modification se relit aussi sous verrou : son `acceptUpdate()` se juge sur une ligne qu'aucune
	 * écriture simultanée ne peut plus changer. Seul l'instantané de la condition manque.
	 */
	public function testWithoutExpectedLocksToo(): void {

		$product = $this->createProduct();

		$stacks = $this->getStacks();

		$response = $this->putName(self::PROBE, $product['id'], 'Sans condition', NULL);

		$this->assertEquals(200, $response['status'], 'écrit');
		$this->assertEquals($stacks, $this->getStacks(), 'pile inchangée');
		$this->assertEquals([FALSE, TRUE, FALSE], ApiExpectedProbeApi::$reads, 'une seule lecture sous verrou, la relecture du load() ; ni la première ni la réponse');
		$this->assertEquals([array_sum($stacks) + 1], ApiExpectedProbeApi::$stacks, 'l\'écriture tourne dans la transaction du verrou');

	}

	/** La suppression se relit sous verrou comme la modification : son `acceptDelete()` lit la ligne tenue. */
	public function testDeleteLocks(): void {

		$product = $this->createProduct();

		$stacks = $this->getStacks();

		$response = $this->callApi('DELETE', self::PROBE, get: ['id' => $product['id']]);

		$this->assertTrue($response['status'] < 300, 'supprimé : '.json_encode($response['body']));
		$this->assertTrue(\product\Product::model()->whereId($product['id'])->exists() === FALSE, 'plus en base');
		$this->assertEquals($stacks, $this->getStacks(), 'pile revenue à l\'entrée');
		$this->assertEquals([FALSE, TRUE], ApiExpectedProbeApi::$reads, 'la relecture du load() sous verrou, pas la première');
		$this->assertEquals([array_sum($stacks) + 1], ApiExpectedProbeApi::$stacks, 'la suppression tourne dans la transaction du verrou');

	}

	/**
	 * Les lignes que la ressource nomme par `getLockBefore()` se verrouillent avant l'élément, dans l'ordre de la liste,
	 * pour une modification comme pour une suppression, dans la seule transaction du verrou.
	 */
	public function testLockBeforeElement(): void {

		$parents = [$this->createProduct(), $this->createProduct()];
		$product = $this->createProduct();

		// Le plus récent d'abord : l'ordre des verrous est celui de la liste, pas celui des identifiants
		$expected = [$parents[1]['id'], $parents[0]['id'], $product['id']];

		ApiExpectedProbeApi::$before = fn() => [
			new \product\Product(['id' => $parents[1]['id']]),
			new \product\Product(['id' => $parents[0]['id']])
		];

		$stacks = $this->getStacks();

		foreach(['PUT', 'DELETE'] as $method) {

			ApiExpectedProbeApi::$stacks = [];

			$response = NULL;

			$queries = \Database::capture(function() use($method, $product, &$response) {
				$response = ($method === 'PUT') ?
					$this->putName(self::PROBE, $product['id'], 'Verrou avant', NULL) :
					$this->callApi('DELETE', self::PROBE, get: ['id' => $product['id']]);
			});

			$this->assertTrue($response['status'] < 300, $method.' : '.json_encode($response['body']));

			$positions = array_map(fn(int $id) => $this->findLock($queries, new \product\Product(['id' => $id])), $expected);
			$sorted = $positions;
			sort($sorted);

			$this->assertTrue(in_array(NULL, $positions, TRUE) === FALSE, $method.', les trois lignes verrouillées : '.json_encode($positions));
			$this->assertEquals($sorted, $positions, $method.', dans l\'ordre de la liste, l\'élément en dernier');
			$this->assertEquals([array_sum($stacks) + 1], ApiExpectedProbeApi::$stacks, $method.', une seule transaction ouverte');
			$this->assertEquals($stacks, $this->getStacks(), $method.', pile revenue à l\'entrée');

		}

	}

	/** Une garde levée après les premiers verrous, avant celui de l'élément, défait la transaction qu'ils ont ouverte. */
	public function testGuardAfterLockBeforeRestoresStack(): void {

		$parent = $this->createProduct();
		$product = $this->createProduct();

		ApiExpectedProbeApi::$before = fn() => [new \product\Product(['id' => $parent['id']])];

		ApiExpectedProbeApi::$guard = function(\ApiData $data) {

			if($data->lockForUpdate) {
				throw new \ApiException('Guard of the probe', 'probe_guard', 412);
			}

		};

		$stacks = $this->getStacks();

		$this->assertRefusal(412, 'probe_guard', $this->putName(self::PROBE, $product['id'], 'Pas écrit', NULL), 'garde au rejeu');
		$this->assertEquals($stacks, $this->getStacks(), 'pile revenue à l\'entrée');

	}

	/** Égal, la modification écrit et rend ce qu'elle rendrait sans la clé ; la réponse ne verrouille pas. */
	public function testEqualWrites(): void {

		$product = $this->createProduct();

		$stacks = $this->getStacks();

		$response = $this->putName(self::PROBE, $product['id'], 'Condition tenue', ['name' => 'Condition API', 'proPrice' => 15]);

		$this->assertEquals(200, $response['status'], 'écrit : '.json_encode($response['body']));
		$this->assertEquals('Condition tenue', $this->getName($product['id']), 'nom écrit');
		$this->assertEquals($stacks, $this->getStacks(), 'pile revenue à l\'entrée');
		$this->assertEquals([FALSE, TRUE, FALSE], ApiExpectedProbeApi::$reads, 'une seule lecture sous verrou, la relecture du load() ; ni la première ni la réponse');
		$this->assertEquals([array_sum($stacks) + 1], ApiExpectedProbeApi::$stacks, 'l\'écriture tourne dans la transaction du verrou');

		$without = $this->putName('product/{id}', $product['id'], 'Condition tenue', NULL);
		$with = $this->putName('product/{id}', $product['id'], 'Condition tenue', ['name' => 'Condition tenue']);

		// En JSON, comme l'appelant la reçoit : un `Set` de la réponse n'est jamais le même objet d'un appel à l'autre
		$this->assertEquals(json_encode($without), json_encode($with), 'même réponse avec et sans la clé');

	}

	/** Différent, 409 sans rien écrire, et `data.current` ne porte que les champs qui diffèrent. */
	public function testMismatchWritesNothing(): void {

		$product = $this->createProduct();

		$stacks = $this->getStacks();

		$response = $this->putName('product/{id}', $product['id'], 'Pas écrit', ['name' => 'Condition API', 'proPrice' => 14.5]);

		$this->assertRefusal(409, 'expected_mismatch', $response, 'écart');
		$this->assertEquals(['current' => ['proPrice' => 15.0]], $response['body'][0]['data'] ?? NULL, 'seul le champ qui diffère, à sa valeur actuelle');
		$this->assertEquals('Condition API', $this->getName($product['id']), 'rien d\'écrit');
		$this->assertEquals($stacks, $this->getStacks(), 'pile revenue à l\'entrée après un 409');

		$response = $this->putName('product/{id}', $product['id'], 'Pas écrit', ['proPrice' => '15']);

		$this->assertRefusal(409, 'expected_mismatch', $response, 'un nombre en chaîne n\'est pas le nombre');

	}

	/** Une référence se compare à l'identifiant exporté, `vat` à son libellé exporté et non à la valeur en base. */
	public function testReferenceAndVatComparedToExport(): void {

		$eUnit = \product\Unit::model()
			->select('id')
			->whereStructure($this->eStructure)
			->whereFqn('bunch')
			->get();

		$product = $this->createProduct(['unit' => $eUnit['id']]);

		$this->assertEquals(200, $this->putName('product/{id}', $product['id'], 'Botte', ['unit' => $eUnit['id'], 'vat' => 'FR_VAT_NORMAL'])['status'], 'référence et libellé tels que GET les rend');

		$vat = \product\Product::model()->whereId($product['id'])->getValue('vat');

		$response = $this->putName('product/{id}', $product['id'], 'Botte', ['vat' => $vat]);

		$this->assertRefusal(409, 'expected_mismatch', $response, 'la valeur en base n\'est pas celle de la lecture');
		$this->assertEquals(['current' => ['vat' => 'FR_VAT_NORMAL']], $response['body'][0]['data'] ?? NULL, 'current au format de la lecture');

		$response = $this->putName('product/{id}', $product['id'], 'Botte', ['unit' => ['id' => $eUnit['id']]]);

		$this->assertRefusal(409, 'expected_mismatch', $response, 'une référence se compare à son identifiant');

	}

	/** Une colonne `set` se rend en liste de ses valeurs, que le client renvoie telle quelle : dans le corps et dans `expected`. */
	public function testSetComparedAsList(): void {

		$product = $this->createProduct();

		\product\Product::model()
			->whereId($product['id'])
			->update(['qualities' => new \Set([\product\Product::DEMETER, \product\Product::IGP])]);

		$read = $this->callApi('GET', 'product/{id}', get: ['id' => $product['id']])['body'];

		$this->assertEquals([\product\Product::DEMETER, \product\Product::IGP], $read['qualities'] ?? NULL, 'la liste des valeurs cochées');
		$this->assertEquals('[1,8]', json_encode($read['qualities'] ?? NULL), 'une liste d\'entiers en JSON, et non un objet');

		$this->assertEquals(200, $this->putName('product/{id}', $product['id'], 'Labels tenus', ['qualities' => $read['qualities']])['status'], 'la valeur lue vaut condition');

		$response = $this->putName('product/{id}', $product['id'], 'Pas écrit', ['qualities' => [\product\Product::IGP]]);

		$this->assertRefusal(409, 'expected_mismatch', $response, 'un label de moins');
		$this->assertEquals(['current' => ['qualities' => $read['qualities']]], $response['body'][0]['data'] ?? NULL, 'current rend la liste');
		$this->assertEquals('Labels tenus', $this->getName($product['id']), 'rien d\'écrit par le refus');

		$empty = $this->createProduct();

		$this->assertEquals([], $this->callApi('GET', 'product/{id}', get: ['id' => $empty['id']])['body']['qualities'] ?? NULL, 'aucune valeur cochée, une liste vide');

	}

	/** Un palier de prix à 10.0 se lit `10` : la liste lue vaut condition, et un palier changé depuis la refuse. */
	public function testNumberReadInAList(): void {

		$product = $this->createProduct();

		\product\Product::model()
			->whereId($product['id'])
			->update(['proPriceSteps' => [['from' => 10.0, 'price' => 8.0]]]);

		$read = $this->callApi('GET', 'product/{id}', get: ['id' => $product['id']])['body']['proPriceSteps'] ?? NULL;

		$this->assertEquals('[{"from":10,"price":8}]', json_encode($read), 'le palier tel que le client le reçoit');

		$response = $this->putName('product/{id}', $product['id'], 'Palier tenu', ['proPriceSteps' => $read]);

		$this->assertEquals(200, $response['status'], 'la liste lue vaut condition : '.json_encode($response['body']));

		$response = $this->putName('product/{id}', $product['id'], 'Palier tenu', ['proPriceSteps' => [['price' => 8, 'from' => 10]]]);

		$this->assertEquals(200, $response['status'], 'les clés d\'un objet n\'ont pas d\'ordre : '.json_encode($response['body']));

		\product\Product::model()
			->whereId($product['id'])
			->update(['proPriceSteps' => [['from' => 10.0, 'price' => 8.5]]]);

		$response = $this->putName('product/{id}', $product['id'], 'Pas écrit', ['proPriceSteps' => $read]);

		$this->assertRefusal(409, 'expected_mismatch', $response, 'le prix du palier a changé');
		$this->assertEquals('Palier tenu', $this->getName($product['id']), 'rien d\'écrit');

	}

	/** Une colonne en float32 vaut condition telle que lue, et un écart à la dernière décimale lue refuse. */
	public function testFloatComparedAsRead(): void {

		$product = $this->createProduct();

		$setPackaging = fn(float $packaging) => \product\Product::model()
			->whereId($product['id'])
			->update(['proPackaging' => $packaging]);

		$setPackaging(0.12345);

		$read = $this->callApi('GET', 'product/{id}', get: ['id' => $product['id']])['body']['proPackaging'] ?? NULL;

		$this->assertEquals(0.12345, $read, 'le colisage se lit à cinq décimales');

		$response = $this->putName('product/{id}', $product['id'], 'Colisage tenu', ['proPackaging' => $read]);

		$this->assertEquals(200, $response['status'], 'la valeur lue vaut condition : '.json_encode($response['body']));

		$setPackaging(0.12346);

		$response = $this->putName('product/{id}', $product['id'], 'Pas écrit', ['proPackaging' => $read]);

		$this->assertRefusal(409, 'expected_mismatch', $response, 'un colisage changé à la cinquième décimale');
		$this->assertEquals(['current' => ['proPackaging' => 0.12346]], $response['body'][0]['data'] ?? NULL, 'current porte le nouveau');
		$this->assertEquals('Colisage tenu', $this->getName($product['id']), 'rien d\'écrit');

	}

	/** Sans arrondi, deux entiers se comparent à l'exact : au-delà de 2^53, deux voisins font le même float. */
	public function testIntegersComparedExactly(): void {

		$this->assertFalse(\ModuleApi::isSameValue([9007199254740993], [9007199254740992], NULL));
		$this->assertTrue(\ModuleApi::isSameValue([9007199254740993], [9007199254740993], NULL));

	}

	/** Un champ que la lecture ne rend pas, ou qu'une closure calcule, se refuse comme un champ inconnu. */
	public function testUnknownHiddenCorrelated(): void {

		$product = $this->createProduct();

		foreach([
			'zzz' => 'inconnu',
			'preparationDays' => 'colonne que la lecture ne rend pas',
			'priceMode' => 'calculé par une closure, sur la ligne du principal',
			'stockLast' => 'calculé par une closure, sur une autre table',
		] as $property => $reason) {

			$response = $this->putName('product/{id}', $product['id'], 'Pas écrit', ['name' => 'Autre', $property => NULL]);

			$this->assertRefusal(400, 'expected_unknown_property', $response, $reason);
			$this->assertEquals(['property' => $property], $response['body'][0]['data'] ?? NULL, $reason.', nommé');

		}

		$this->assertEquals('Condition API', $this->getName($product['id']), 'rien d\'écrit');

	}

	public function testShape(): void {

		$product = $this->createProduct();

		foreach([
			'objet vide' => [],
			'chaîne' => 'name',
			'liste' => ['name', 'proPrice'],
			'nombre' => 15,
		] as $label => $expected) {

			$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => ['name'], 'name' => 'Pas écrit', 'expected' => $expected], get: ['id' => $product['id']]);

			$this->assertRefusal(400, 'expected_not_object', $response, $label);

		}

		$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => ['name'], 'name' => 'Sans condition', 'expected' => NULL], get: ['id' => $product['id']]);

		$this->assertEquals(200, $response['status'], 'null vaut une clé absente, comme pour properties');

	}

	/**
	 * Le refus se décide sur la route, sans `{id}`, et non sur une liste de ressources : les deux modifications
	 * du produit qui n'en ont pas, et une troisième posée par la sonde sur la configuration de structure. Il passe
	 * avant la forme de la clé.
	 */
	public function testRouteWithoutIdRefuses(): void {

		foreach(['system', 'sellingConfiguration', self::CONFIGURATION] as $route) {

			$stacks = $this->getStacks();

			$this->assertRefusal(400, 'expected_not_supported', $this->callApi('PUT', $route, body: ['expected' => ['id' => 1]]), $route);
			$this->assertRefusal(400, 'expected_not_supported', $this->callApi('PUT', $route, body: ['expected' => 'mal formé']), $route.', avant la forme');
			$this->assertEquals($stacks, $this->getStacks(), $route.', pile intacte');

		}

	}

	/**
	 * Un `getById()` qui ne passe pas par le socle ne verrouille rien : le développeur l'apprend, l'appelant reçoit 500,
	 * avec la clé comme sans elle.
	 */
	public function testGetByIdWithoutParentIsRefused(): void {

		$product = $this->createProduct();

		ApiExpectedProbeApi::$withoutParent = TRUE;

		$stacks = $this->getStacks();

		$response = $this->putName(self::PROBE, $product['id'], 'Pas écrit', ['name' => 'Condition API']);

		$this->assertRefusal(500, 'internal_error', $response, 'lecture sans verrou refusée');
		$this->assertEquals('Condition API', $this->getName($product['id']), 'rien d\'écrit');
		$this->assertEquals($stacks, $this->getStacks(), 'pile intacte');

		$this->assertRefusal(500, 'internal_error', $this->putName(self::PROBE, $product['id'], 'Pas écrit', NULL), 'sans la clé, refusée aussi');
		$this->assertEquals('Condition API', $this->getName($product['id']), 'rien d\'écrit sans la clé');
		$this->assertEquals($stacks, $this->getStacks(), 'pile intacte sans la clé');

	}

	/**
	 * L'instantané se prend sur l'élément tel que la base le rend, avant que le `load()` de la ressource le
	 * retouche d'après le corps (ce que fait `selling\Customer_0_1betaApi::load()` de `category`).
	 */
	public function testSnapshotBeforeResourceRetouch(): void {

		$product = $this->createProduct();

		ApiExpectedProbeApi::$retouch = fn(\ApiData $data) => $data->e['name'] = 'Retouché';

		$this->assertEquals(200, $this->putName(self::PROBE, $product['id'], 'Écrit', ['name' => 'Condition API'])['status'], 'la valeur en base');
		$this->assertRefusal(409, 'expected_mismatch', $this->putName(self::PROBE, $product['id'], 'Pas écrit', ['name' => 'Retouché']), 'pas la valeur retouchée');

	}

	/** `category` d'un client est calculée par la sélection et non une colonne : elle ne se nomme pas dans `expected`. */
	public function testCustomerCategoryIsNotAColumn(): void {

		// build() vérifierait la saisie d'un formulaire : ce test ne pose qu'un client valide, défait avec sa transaction
		$eCustomer = new \selling\Customer([
			'structure' => $this->eStructure,
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'firstName' => 'zzTest',
			'lastName' => 'Expected',
			'name' => 'zzTest Expected',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		\selling\CustomerLib::create($eCustomer);

		$eCustomer = \selling\CustomerLib::getById($eCustomer['id']);

		$response = $this->callApi('PUT', 'customer/{id}', body: ['properties' => ['phone'], 'phone' => '0199000406', 'expected' => ['category' => $eCustomer['category']]], get: ['id' => $eCustomer['id']]);

		$this->assertRefusal(400, 'expected_unknown_property', $response, 'category');

		$response = $this->callApi('PUT', 'customer/{id}', body: ['properties' => ['phone'], 'phone' => '0199000406', 'expected' => ['type' => $eCustomer['type']]], get: ['id' => $eCustomer['id']]);

		$this->assertEquals(200, $response['status'], 'type, sa colonne : '.json_encode($response['body']));

	}

	/** Le rôle se relit sous verrou avec la liste `cRole` que pose `getById()` : sans elle, `role.known` lève. */
	public function testMemberReadsRolesUnderLock(): void {

		$cMember = \structure\Member::model()
			->select(\structure\Member::getSelection())
			->whereStructure($this->eStructure)
			->getCollection();

		$eMember = $cMember->find(fn(\structure\Member $e) => $e['role']['admin'] === FALSE and $e['role']->isGhost() === FALSE and $e->isRevoked() === FALSE)->first();
		$eMemberAdmin = $cMember->find(fn(\structure\Member $e) => $e['role']['admin'])->first();

		if($eMember === NULL or $eMemberAdmin === NULL) {
			$this->assertFail('le décor n\'a pas, sur la structure du test, un membre actif sans droit d\'administration et un administrateur');
			return;
		}

		$eRole = \structure\RoleLib::getByStructure($this->eStructure, withAdmin: FALSE)
			->find(fn(\structure\Role $e) => $e->is($eMember['role']) === FALSE)
			->first();

		if($eRole === NULL) {
			$this->assertFail('le décor n\'a, sur la structure du test, aucun second rôle sans droit d\'administration');
			return;
		}

		$response = $this->callApi('PUT', 'member/{id}', body: ['role' => $eRole['id'], 'expected' => ['role' => $eMember['role']['id']]], get: ['id' => $eMember['id']]);

		$this->assertEquals([200, $eRole['id']], [$response['status'], $response['body']['role'] ?? NULL], 'rôle écrit : '.json_encode($response['body']));

		$response = $this->callApi('PUT', 'member/{id}', body: ['role' => $eMember['role']['id'], 'expected' => ['role' => $eMember['role']['id']]], get: ['id' => $eMember['id']]);

		$this->assertRefusal(409, 'expected_mismatch', $response, 'rôle changé depuis la lecture');
		$this->assertEquals(['current' => ['role' => $eRole['id']]], $response['body'][0]['data'] ?? NULL, 'le rôle actuel');

		// Les gardes de la ressource repassent sur la ligne verrouillée, avant la comparaison
		$response = $this->callApi('PUT', 'member/{id}', body: ['role' => $eRole['id'], 'expected' => ['role' => 0]], get: ['id' => $eMemberAdmin['id']]);

		$this->assertRefusal(412, 'admin_not_writable', $response, 'garde de member avant le 409');

	}

	/** Un élément que `acceptUpdate()` refuse rend 412, même avec une condition fausse. */
	public function testAcceptUpdateBeforeMismatch(): void {

		$eUnit = \product\Unit::model()
			->select('id')
			->whereStructure($this->eStructure)
			->whereFqn('bunch')
			->get();

		$stacks = $this->getStacks();

		$response = $this->callApi('PUT', 'unit/{id}', body: ['properties' => ['singular'], 'singular' => 'Pas écrit', 'expected' => ['singular' => 'Pas la valeur']], get: ['id' => $eUnit['id']]);

		$this->assertRefusal(412, 'accept_update', $response, 'unité du système');
		$this->assertEquals($stacks, $this->getStacks(), 'pile revenue à l\'entrée');

	}

	/** Une garde levée au rejeu du `load()`, avant le verrou, n'a rien ouvert : la pile reste celle de l'entrée. */
	public function testGuardBeforeLockKeepsStack(): void {

		$product = $this->createProduct();

		ApiExpectedProbeApi::$guard = function(\ApiData $data) {

			if($data->lockForUpdate) {
				throw new \ApiException('Guard of the probe', 'probe_guard', 412);
			}

		};

		$stacks = $this->getStacks();

		$this->assertRefusal(412, 'probe_guard', $this->putName(self::PROBE, $product['id'], 'Pas écrit', ['name' => 'Condition API']), 'garde au rejeu');
		$this->assertEquals($stacks, $this->getStacks(), 'pile intacte');

	}

	/** Un refus de `build()` et une exception après l'écriture du Lib défont la transaction du verrou. */
	public function testFailureRestoresStack(): void {

		$product = $this->createProduct();

		$stacks = $this->getStacks();

		$this->assertEquals(400, $this->putName(self::PROBE, $product['id'], '', ['name' => 'Condition API'])['status'], 'nom vide refusé par build()');
		$this->assertEquals($stacks, $this->getStacks(), 'pile revenue à l\'entrée après un refus de build()');

		ApiExpectedProbeApi::$after = fn() => throw new \Exception('sonde');

		$this->assertRefusal(500, 'internal_error', $this->putName(self::PROBE, $product['id'], 'Pas écrit', ['name' => 'Condition API']), 'exception après le Lib');
		$this->assertEquals($stacks, $this->getStacks(), 'pile revenue à l\'entrée après une exception');

	}

	/**
	 * Hors de la transaction du test, une exception levée après l'écriture du Lib ne laisse rien en base. Sous
	 * la transaction du test, la défaite descend la pile par `commit()` et ne prouve rien des données. Le cas
	 * écrit en base de dev, et efface ce qu'il a créé.
	 */
	public function testFailureAfterLibWritesNothing(): void {

		$m = $this->getTransactionModel();

		$m->closeTestTransaction();

		$id = NULL;

		// `StockLib::disable()`, que la suppression du produit appelle, éteint `hasStock` dès qu'aucun produit de la
		// structure n'a de stock, et le valide ici hors transaction, alors que ce drapeau appartient au décor. La valeur
		// à remettre est celle que le décor déclare : relue en base, elle porterait le 0 qu'un lancement concurrent sur
		// la même base vient de valider, et le reposerait
		$hasStock = \structure\FixtureLib::DECOR[static::STRUCTURE]['features']['hasStock'];

		try {

			$id = $this->createProduct(['name' => 'Condition API hors transaction'])['id'];

			ApiExpectedProbeApi::$after = fn() => throw new \Exception('sonde');

			$this->assertRefusal(500, 'internal_error', $this->putName(self::PROBE, $id, 'Pas écrit', ['name' => 'Condition API hors transaction']), 'exception après le Lib');
			$this->assertEquals('Condition API hors transaction', $this->getName($id), 'rien en base');
			$this->assertEquals([0], array_values(array_unique($this->getStacks())), 'aucune transaction ouverte');

			ApiExpectedProbeApi::$after = NULL;

			$this->assertEquals(200, $this->putName(self::PROBE, $id, 'Écrit hors transaction', ['name' => 'Condition API hors transaction'])['status'], 'écrit');
			$this->assertEquals('Écrit hors transaction', $this->getName($id), 'validé en base');

		} finally {

			if($id !== NULL) {
				$this->callApi('DELETE', 'product/{id}', get: ['id' => $id]);
			}

			// Sans build(), qui ne contrôlerait que le type d'un booléen : la valeur sort du décor, aucune saisie ne la porte
			\structure\FeatureLib::updateFeature($this->eStructure, 'hasStock', $hasStock);

			$m->openTestTransaction();

		}

		$this->assertTrue(\product\Product::model()->whereId($id)->exists() === FALSE, 'produit effacé');

	}

}

/**
 * Une ressource produit dont chaque geste se règle par cas, sur une route à elle : sa lecture par identifiant
 * (avec ou sans le socle), une garde avant `parent::load()`, une retouche après, un effet après l'écriture.
 */
class ApiExpectedProbeApi extends \product\Product_0_1betaApi {

	/** `lockForUpdate` à chaque `getById()` */
	public static array $reads = [];

	/** La pile pendant `afterUpdate()` ou `afterDelete()`, NULL hors transaction */
	public static array $stacks = [];

	public static bool $withoutParent = FALSE;
	public static ?\Closure $guard = NULL;
	public static ?\Closure $retouch = NULL;
	public static ?\Closure $after = NULL;

	/** Les éléments à verrouiller avant celui de la route */
	public static ?\Closure $before = NULL;

	public function __construct() {

		$this->update(ApiExpectedTest::PROBE);
		$this->delete(ApiExpectedTest::PROBE);

	}

	public static function reset(): void {

		self::$reads = [];
		self::$stacks = [];
		self::$withoutParent = FALSE;
		self::$guard = NULL;
		self::$retouch = NULL;
		self::$after = NULL;
		self::$before = NULL;

	}

	protected function getLockBefore(\Element $e): array {
		return (self::$before === NULL) ? [] : (self::$before)();
	}

	public function load(\ApiData $data, array $routeInfo): void {

		if(self::$guard !== NULL) {
			(self::$guard)($data);
		}

		parent::load($data, $routeInfo);

		if(self::$retouch !== NULL) {
			(self::$retouch)($data);
		}

	}

	public function getById(\ApiData $data): \product\Product {

		self::$reads[] = $data->lockForUpdate;

		if(self::$withoutParent) {

			return $this->getNewModel($data)
				->select($this->getSelection(\product\Product::model()))
				->whereId($data->get('id'))
				->get();

		}

		return parent::getById($data);

	}

	public function afterDelete(\ApiData $data): void {
		$this->afterUpdate($data, []);
	}

	public function afterUpdate(\ApiData $data, array $properties): void {

		$stack = array_sum(array_map(fn(array $state) => $state['stack'], \ModuleModel::getTransactionStates()));

		self::$stacks[] = ($data->lockTransaction === NULL) ? NULL : $stack;

		if(self::$after !== NULL) {
			(self::$after)();
		}

	}

}

/** Une modification sans identifiant sur la configuration de structure, qui n'en publie aucune. */
class ApiExpectedConfigurationApi extends \structure\Configuration_0_1betaApi {

	public function __construct() {

		$this->update(ApiExpectedTest::CONFIGURATION);

	}

}
?>
