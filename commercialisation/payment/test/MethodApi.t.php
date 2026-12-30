<?php
namespace payment;

/**
 * Test bout-en-bout de l'API publique payment\Method (commercialisation/payment/api/Method_0_1beta.a.php).
 *
 * Lancement : dev/test package=payment file=MethodApi
 */
class MethodApiTest extends \dev\ApiTest {

	protected function getTransactionModel(): \ModuleModel {
		return new MethodModel();
	}

	public function testList(): void {

		$response = $this->callApi('GET', 'paymentMethodList', get: ['start' => 1, 'limit' => 50]);

		$this->assertEquals(200, $response['status']);
		$this->assertTrue(array_key_exists('count', $response['body']));
		$this->assertTrue($response['body']['count'] > 0);

	}

	/** Le catalogue commun (structure NULL) est recopié à chaque structure : il ne sort jamais tel quel. */
	public function testListOnlyReturnsStructureMethods(): void {

		$create = $this->callApi('POST', 'paymentMethod', body: ['name' => 'TEST API moyen '.uniqid()]);

		$this->assertEquals(201, $create['status']);

		$response = $this->callApi('GET', 'paymentMethodList', get: ['limit' => 500]);

		$ids = Method::model()
			->select(['id'])
			->whereStructure($this->eStructure)
			->getCollection()
			->getIds();

		$this->assertEquals(count($ids), $response['body']['count']);

		foreach($response['body']['list'] as $method) {
			$this->assertTrue(in_array($method['id'], $ids));
		}

		$listed = array_column($response['body']['list'], 'id');

		$this->assertTrue(in_array($create['body']['id'], $listed), 'la liste rend le moyen créé');

		$shared = Method::model()
			->select(['id'])
			->whereStructure(NULL)
			->getCollection()
			->getIds();

		$this->assertTrue($shared !== [], 'le catalogue commun porte des moyens');
		$this->assertEquals([], array_values(array_intersect($shared, $listed)), 'aucun moyen du catalogue commun ne sort');

	}

	public function testCreateReadUpdateDelete(): void {

		$name = 'TEST API moyen '.uniqid();

		$create = $this->callApi('POST', 'paymentMethod', body: ['name' => $name]);

		$this->assertEquals(201, $create['status']);
		$this->assertEquals($name, $create['body']['name'] ?? NULL);
		$this->assertEquals(NULL, $create['body']['fqn']);
		$this->assertEquals(Method::ACTIVE, $create['body']['status'] ?? NULL);

		$id = $create['body']['id'];

		$read = $this->callApi('GET', 'paymentMethod/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $read['status']);
		$this->assertEquals($name, $read['body']['name'] ?? NULL);

		$update = $this->callApi('PUT', 'paymentMethod/{id}', body: [
			'properties' => ['name'],
			'name' => $name.' modifié'
		], get: ['id' => $id]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals($name.' modifié', $update['body']['name'] ?? NULL);

		$delete = $this->callApi('DELETE', 'paymentMethod/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $delete['status']);
		$this->assertEquals(404, $this->callApi('GET', 'paymentMethod/{id}', get: ['id' => $id])['status']);

	}

	/**
	 * La liste des clients à qui le virement se limite, posée par l'API avec un client de la structure et un d'une autre :
	 * l'écriture va au bout, garde le premier et écarte le second (`CustomerLib::buildCollection()`), comme l'écran.
	 */
	public function testUpdateRestrictionsDiscardsForeignCustomer(): void {

		MethodLib::duplicateForStructure($this->eStructure);
		MethodLib::deleteCache($this->eStructure);

		$eMethod = MethodLib::getByFqn($this->eStructure, MethodLib::TRANSFER);

		$eCustomer = $this->createCustomer($this->eStructure);
		$eCustomerForeign = $this->createCustomer(\structure\StructureLib::getById(\structure\FixtureLib::F2));

		$response = $this->callApi('PUT', 'paymentMethod/{id}', body: [
			'properties' => ['limitCustomers'],
			'limitCustomers' => [$eCustomer['id'], $eCustomerForeign['id']],
		], get: ['id' => $eMethod['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals([$eCustomer['id']], Method::model()->select(['limitCustomers'])->whereId($eMethod['id'])->get()['limitCustomers'], 'le client de la structure est gardé, celui de l\'autre écarté');

	}

	/**
	 * Une liste dont aucun client n'est gardé se refuse : enregistrée vide, elle proposerait le virement à tous, ou ne
	 * l'interdirait plus à personne.
	 */
	public function testUpdateRestrictionsRefusesListWithoutKnownCustomer(): void {

		MethodLib::duplicateForStructure($this->eStructure);
		MethodLib::deleteCache($this->eStructure);

		$eMethod = MethodLib::getByFqn($this->eStructure, MethodLib::TRANSFER);

		$eCustomer = $this->createCustomer($this->eStructure);
		$eCustomerForeign = $this->createCustomer(\structure\StructureLib::getById(\structure\FixtureLib::F2));

		$properties = ['limitGroups', 'excludeGroups', 'limitCustomers', 'excludeCustomers'];
		$empty = array_fill_keys($properties, []);

		$update = fn(array $restrictions) => $this->callApi('PUT', 'paymentMethod/{id}', body: ['properties' => $properties] + $restrictions + $empty, get: ['id' => $eMethod['id']]);
		$read = fn() => Method::model()->select($properties)->whereId($eMethod['id'])->get()->extracts($properties);

		foreach(['limitCustomers', 'excludeCustomers'] as $propertySet) {

			$restrictions = [$propertySet => [$eCustomer['id']]] + $empty;

			$this->assertEquals(200, $update([$propertySet => [(string)$eCustomer['id']]])['status'], 'témoin : '.$propertySet.' avec un client de la structure, en texte');
			$this->assertEquals($restrictions[$propertySet], $read()[$propertySet], 'témoin : '.$propertySet.' est écrit');

			foreach($properties as $property) {

				foreach(['le client d\'une autre structure' => [$eCustomerForeign['id']], 'true' => TRUE, 'false' => FALSE, 'un texte' => 'abc', 'un texte vide' => ''] as $label => $value) {

					$response = $update([$property => $value]);

					$this->assertEquals([400, ['Method::'.$property.'.collection']], [$response['status'], array_column($response['body'], 'code')], $property.' avec '.$label);

				}

			}

			$this->assertEquals($restrictions[$propertySet], $read()[$propertySet], $propertySet.' n\'a pas bougé');

		}

		$this->assertEquals(200, $update(['limitCustomers' => [$eCustomer['id']]])['status'], 'témoin : le virement est réservé à un client');

		// Le refus de la liste neuve n'en entraine pas un second, qui jugerait l'exclusion contre la liste enregistrée
		$response = $update(['limitCustomers' => [$eCustomerForeign['id']], 'excludeCustomers' => [$eCustomer['id']]]);

		$this->assertEquals([400, ['Method::limitCustomers.collection']], [$response['status'], array_column($response['body'], 'code')], 'une liste refusée et une liste d\'exclusion juste');

		$this->assertEquals([200, $empty], [$update([])['status'], $read()], 'les listes envoyées vides lèvent la restriction');

	}

	/**
	 * La lecture rend les quatre listes de restriction, et la renvoyer telle quelle, avec ou sans autre changement, laisse
	 * la réserve en place : un logiciel qui ne les lirait pas les enverrait vides, et ouvrirait le mode à tous.
	 */
	public function testRestrictionsReadAreSentBack(): void {

		MethodLib::duplicateForStructure($this->eStructure);
		MethodLib::deleteCache($this->eStructure);

		$eMethod = MethodLib::getByFqn($this->eStructure, MethodLib::TRANSFER);

		$customer = $this->createCustomer($this->eStructure)['id'];

		$eCustomerGroup = new \selling\CustomerGroup([
			'structure' => $this->eStructure,
			'type' => \selling\CustomerGroup::PRO,
			'name' => 'Groupe '.uniqid(),
		]);

		\selling\CustomerGroupLib::create($eCustomerGroup);

		$group = $eCustomerGroup['id'];

		foreach([
			'réservé' => ['limitCustomers' => [$customer], 'limitGroups' => [$group], 'excludeCustomers' => [], 'excludeGroups' => []],
			'exclu' => ['limitCustomers' => [], 'limitGroups' => [], 'excludeCustomers' => [$customer], 'excludeGroups' => [$group]],
			'ouvert à tous' => ['limitCustomers' => [], 'limitGroups' => [], 'excludeCustomers' => [], 'excludeGroups' => []],
		] as $label => $restrictions) {

			Method::model()->update($eMethod, $restrictions);

			$read = $this->callApi('GET', 'paymentMethod/{id}', get: ['id' => $eMethod['id']]);
			$list = array_column($this->callApi('GET', 'paymentMethodList', get: ['limit' => 500])['body']['list'], NULL, 'id');

			$this->assertEquals($restrictions, array_intersect_key($read['body'], $restrictions), $label.' : la lecture rend les listes');
			$this->assertEquals($read['body'], $list[$eMethod['id']] ?? NULL, $label.' : la liste des modes aussi');

			$update = $this->callApi('PUT', 'paymentMethod/{id}', body: $read['body'], get: ['id' => $eMethod['id']]);

			$this->assertEquals([200, $read['body']], [$update['status'], $update['body']], $label.' : le renvoi rend le même mode');
			$this->assertEquals($restrictions, Method::model()->select(array_keys($restrictions))->whereId($eMethod['id'])->get()->extracts(array_keys($restrictions)), $label.' : les listes en base n\'ont pas bougé');

		}

	}

	/**
	 * Une clé agit sous le compte d'API, membre de rien, et une application tierce sous la personne qui l'a autorisée, qui
	 * gère la structure : les deux lisent les listes. La personne en caisse est éprouvée par
	 * `selling\MarketMobileSellingApiTest::testTheSellerDoesNotReadWhoAPaymentMethodIsReservedTo()`.
	 */
	public function testRestrictionsAreReadByAKeyAndByAnApplication(): void {

		MethodLib::duplicateForStructure($this->eStructure);

		$eMethod = MethodLib::getByFqn($this->eStructure, MethodLib::TRANSFER);

		$restrictions = [
			'limitCustomers' => [],
			'limitGroups' => [],
			'excludeCustomers' => [$this->createCustomer($this->eStructure)['id']],
			'excludeGroups' => []
		];

		Method::model()->update($eMethod, $restrictions);

		try {

			foreach(['clé' => TRUE, 'application' => FALSE] as $label => $isPersonal) {

				\api\ApiSetting::$devAccessToken = fn() => new \api\AccessToken([
					'client' => new \api\Client(['isPersonal' => $isPersonal, 'isOfficial' => FALSE]),
					'reference' => $this->eStructure['id'],
					'user' => $this->getAdmin(),
				]);

				$read = $this->callApi('GET', 'paymentMethod/{id}', get: ['id' => $eMethod['id']]);
				$list = array_column($this->callApi('GET', 'paymentMethodList', get: ['limit' => 500])['body']['list'], NULL, 'id');

				$this->assertEquals([200, $restrictions], [$read['status'], array_intersect_key($read['body'], $restrictions)], $label.' : la lecture rend les listes');
				$this->assertEquals($read['body'], $list[$eMethod['id']] ?? NULL, $label.' : la liste des modes aussi');

			}

		} finally {
			\api\ApiSetting::$devAccessToken = fn() => $this->getDevAccessToken($this->eStructure['id']);
		}

	}

	/** Un client particulier de la structure, sans compte. */
	private function createCustomer(\structure\Structure $eStructure): \selling\Customer {

		$eCustomer = new \selling\Customer([
			'structure' => $eStructure,
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'firstName' => 'Client',
			'lastName' => 'API '.uniqid(),
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		// Sans build() : il jugerait le nom et l'adresse saisis, que le test fixe à des valeurs valides
		\selling\CustomerLib::create($eCustomer);

		return $eCustomer;

	}

	/** Un moyen de paiement du système (fqn renseigné) ne se supprime pas. */
	public function testDeleteRejectsSystemMethod(): void {

		$eMethod = Method::model()
			->select(['id'])
			->whereStructure($this->eStructure)
			->where('fqn IS NOT NULL')
			->get();

		$this->assertTrue($eMethod->notEmpty());

		$response = $this->callApi('DELETE', 'paymentMethod/{id}', get: ['id' => $eMethod['id']]);

		$this->assertEquals(412, $response['status']);
		$this->assertEquals('accept_delete', $response['body'][0]['code'] ?? NULL);
		$this->assertEquals(DevObserverUi::apiRoutes()['DELETE paymentMethod/{id}']['precondition']['accept_delete'], $response['body'][0]['message'] ?? NULL);

	}

	/**
	 * Un moyen fourni par défaut ne s'éteint pas non plus par la bande : `acceptDelete()` refuse le
	 * geste de suppression, mais `status` reste modifiable, et sans cette règle un `PUT` y poserait la
	 * valeur supprimée que le geste interdit. Seuls actif et inactif y sont admis (décidé le 16/09).
	 */
	public function testUpdateRejectsDeletedOnSystemMethod(): void {

		$eMethod = Method::model()
			->select(['id', 'status'])
			->whereStructure($this->eStructure)
			->where('fqn IS NOT NULL')
			->whereFqn('NOT IN', MethodLib::PARTNER_CARDS)
			->get();

		$this->assertTrue($eMethod->notEmpty());

		$response = $this->callApi('PUT', 'paymentMethod/{id}', body: [
			'properties' => ['status'],
			'status' => Method::DELETED
		], get: ['id' => $eMethod['id']]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals($eMethod['status'], Method::model()->select(['status'])->whereId($eMethod['id'])->get()['status'], 'le statut en base n\'a pas bougé');

	}

	/**
	 * Un mode créé par la structure et déjà utilisé ne se supprime pas non plus en changeant son état : le règlement qui
	 * le cite garderait un mode sans nom.
	 */
	public function testUpdateRejectsDeletedOnUsedMethod(): void {

		$eMethod = new Method([
			'structure' => $this->eStructure,
			'name' => 'zzTest utilisé',
			'status' => Method::ACTIVE
		]);

		MethodLib::create($eMethod);

		$body = ['properties' => ['status'], 'status' => Method::DELETED];

		// Sans PaymentLib ni build() : seul compte qu'un règlement de la structure cite ce mode
		$ePayment = new Payment([
			'source' => Payment::INVOICING,
			'structure' => $this->eStructure,
			'method' => $eMethod,
			'methodName' => 'zzTest utilisé',
			'status' => Payment::PAID,
		]);

		Payment::model()->insert($ePayment);

		$response = $this->callApi('PUT', 'paymentMethod/{id}', body: $body, get: ['id' => $eMethod['id']]);

		$this->assertEquals([400, ['Method::deleteUsed']], [$response['status'], array_column($response['body'], 'code')], 'un mode utilisé ne se supprime pas par son état');
		$this->assertEquals(Method::ACTIVE, Method::model()->whereId($eMethod)->getValue('status'), 'et il reste actif');

		Payment::model()->delete($ePayment);

		$this->assertEquals(200, $this->callApi('PUT', 'paymentMethod/{id}', body: $body, get: ['id' => $eMethod['id']])['status'], 'témoin : inutilisé, il se supprime');

	}

	/** Le pendant du refus : les deux valeurs admises passent, sans quoi la règle interdirait tout. */
	public function testUpdateAcceptsActiveAndInactiveOnSystemMethod(): void {

		$eMethod = Method::model()
			->select(['id', 'status'])
			->whereStructure($this->eStructure)
			->where('fqn IS NOT NULL')
			->whereFqn('NOT IN', [MethodLib::WALLET, ...MethodLib::PARTNER_CARDS])
			->get();

		$this->assertTrue($eMethod->notEmpty());

		foreach([Method::INACTIVE, Method::ACTIVE] as $status) {

			$response = $this->callApi('PUT', 'paymentMethod/{id}', body: [
				'properties' => ['status'],
				'status' => $status
			], get: ['id' => $eMethod['id']]);

			$this->assertEquals(200, $response['status'], 'le statut '.$status.' est accepté');
			$this->assertEquals($status, $response['body']['status'] ?? NULL);

		}

	}

	/**
	 * L'état du mode « carte en ligne » ne se change pas à la main : un `PUT` le laisse tel quel, dans les deux sens
	 * (décidé le 2026-11-26). Le mode par SumUp, qui dépend du compte relié, est éprouvé avec son connecteur
	 * (`connector/sumup/test/SumupUnlinked.t.php`).
	 */
	public function testUpdateKeepsStatusOnOnlineCard(): void {

		$eMethod = Method::model()
			->select(['id', 'status'])
			->whereStructure($this->eStructure)
			->whereFqn(MethodLib::ONLINE_CARD)
			->get();

		$this->assertTrue($eMethod->notEmpty());

		foreach([Method::INACTIVE, Method::ACTIVE] as $status) {

			$this->callApi('PUT', 'paymentMethod/{id}', body: [
				'properties' => ['status'],
				'status' => $status
			], get: ['id' => $eMethod['id']]);

			$this->assertEquals($eMethod['status'], Method::model()->select(['status'])->whereId($eMethod['id'])->get()['status'], 'demandé '.$status.' : le statut en base n\'a pas bougé');

		}

	}

	public function testNotFound(): void {

		$response = $this->callApi('GET', 'paymentMethod/{id}', get: ['id' => 999999999]);

		$this->assertEquals(404, $response['status']);
		$this->assertEquals('not_found', $response['body'][0]['code'] ?? NULL);

	}

}
?>
