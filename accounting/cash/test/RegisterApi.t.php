<?php
namespace cash;

/**
 * Test bout-en-bout de l'API publique cash\Register (accounting/cash/api/Register_0_1beta.a.php),
 * via \ApiRoute::run() (cf \dev\ApiTest pour le principe : bypass OAuth + mock php://input).
 *
 * hasAccounts: FALSE dans les payloads pour éviter d'avoir à fournir un numéro de compte réel
 * (Register::build() : si hasAccounts, accountNumber/bankAccountNumber doivent matcher CashSetting::CLASSES).
 *
 * Lancement : dev/test package=cash file=RegisterApi
 */
class RegisterApiTest extends \dev\ApiTest {

	protected function getTransactionModel(): \ModuleModel {
		return new RegisterModel();
	}

	/**
	 * Le mémo de MethodLib vit dans le processus : le rollback défait la base, pas la mémoire. Une
	 * méthode qui éteint un mode en lèguerait l'état à la suivante.
	 */
	public function tearDown(): void {

		parent::tearDown();

		\payment\MethodLib::deleteCache($this->eStructure);

	}

	private function getPaymentMethodId(): int {

		$cPaymentMethod = \cash\RegisterLib::getPaymentMethods($this->eStructure);

		$this->assertTrue($cPaymentMethod->notEmpty());

		return $cPaymentMethod->first()['id'];

	}

	public function testList(): void {

		$response = $this->callApi('GET', 'registerList', get: ['start' => 1, 'limit' => 20]);

		$this->assertEquals(200, $response['status']);
		$this->assertTrue(array_key_exists('count', $response['body']));
		$this->assertTrue(array_key_exists('list', $response['body']));

	}

	public function testCreateReadUpdate(): void {

		$paymentMethod = $this->getPaymentMethodId();

		$create = $this->callApi('POST', 'register', body: [
			'color' => '#ab12cd',
			'hasAccounts' => FALSE,
			'accountNumber' => NULL,
			'paymentMethod' => $paymentMethod
		]);

		$this->assertEquals(201, $create['status']);
		$this->assertEquals('#ab12cd', $create['body']['color'] ?? NULL);
		$this->assertEquals($paymentMethod, $create['body']['paymentMethod'] ?? NULL);
		$this->assertTrue(($create['body']['id'] ?? NULL) > 0);
		$this->assertFalse(array_key_exists('createdAt', $create['body']));
		$this->assertFalse(array_key_exists('createdBy', $create['body']));

		$id = $create['body']['id'];

		$read = $this->callApi('GET', 'register/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $read['status']);
		$this->assertEquals('#ab12cd', $read['body']['color'] ?? NULL);

		$update = $this->callApi('PUT', 'register/{id}', body: [
			'color' => '#123456',
			'hasAccounts' => FALSE,
			'accountNumber' => NULL,
			'bankAccountNumber' => NULL
		], get: ['id' => $id]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals('#123456', $update['body']['color'] ?? NULL);
		$this->assertFalse(array_key_exists('closing', $update['body']), 'la ressource ne rend plus de mode de validation');

		// Tous les cahiers valident par mois depuis le 2026-12-08 : un client qui envoie encore un mode l'apprend par un refus
		foreach([
			'en modification complète' => ['color' => '#654321', 'closing' => 'monthly', 'hasAccounts' => FALSE, 'accountNumber' => NULL, 'bankAccountNumber' => NULL],
			'en modification partielle' => ['properties' => ['closing'], 'closing' => 'on-demand'],
			'nommé seul dans la liste' => ['properties' => ['color', 'closing'], 'color' => '#654321'],
		] as $label => $body) {

			$refused = $this->callApi('PUT', 'register/{id}', body: $body, get: ['id' => $id]);

			$this->assertEquals(400, $refused['status'], $label.', closing est refusé');
			$this->assertEquals('Register::closing.removed', $refused['body'][0]['code'] ?? NULL, $label.', sous son nom');

		}

		$this->assertEquals('#123456', $this->callApi('GET', 'register/{id}', get: ['id' => $id])['body']['color'] ?? NULL, 'aucune modification refusée n\'a été écrite');

	}

	/** Un cahier « Carte bancaire » en comptabilité, qui tient les comptes `$accounts` ; vide quand le décor manque. */
	private function createCardRegister(array $accounts): Register {

		if($this->assertDecorPresent(RegisterLib::isCashReceipts() === FALSE, 'un exercice en comptabilité, où le cahier tient ses comptes') === FALSE) {
			return new Register();
		}

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::CARD);

		if($this->assertDecorPresent($eMethod->notEmpty(), 'un mode « Carte bancaire »') === FALSE) {
			return new Register();
		}

		if($eMethod['status'] !== \payment\Method::ACTIVE) {
			$eMethod['status'] = \payment\Method::ACTIVE;
			// Sans build() : le mode existe déjà, seul son statut change, et le test veut ce mode-là
			\payment\MethodLib::update($eMethod, ['status']);
		}

		// Par le Lib, sans build() : le cahier doit tenir ses comptes quelle que soit la règle de création
		// (RegisterLib::acceptAccounts()), ce dont dépend la question éprouvée.
		// Le compte du cahier se crée au plan au nom de qui crée le cahier (RegisterLib::buildAccount()).
		\user\ConnectionLib::setOnline($this->getAdmin());

		$eRegister = new Register([
			'paymentMethod' => $eMethod,
		] + $accounts);

		RegisterLib::create($eRegister);

		return $eRegister;

	}

	/**
	 * Le compte de frais d'un cahier carte tenu à la main est facultatif à l'API comme à l'écran : une
	 * modification complète qui ne le nomme pas est acceptée et le laisse tel quel, une qui le nomme l'écrit.
	 */
	public function testUpdateCardRegisterWithoutFeeAccount(): void {

		$accounts = [
			'hasAccounts' => TRUE,
			'accountNumber' => '5113',
			'bankAccountNumber' => '5121',
		];

		$eRegister = $this->createCardRegister($accounts);

		if($eRegister->empty()) {
			return;
		}

		$id = $eRegister['id'];

		$update = $this->callApi('PUT', 'register/{id}', body: [
			'color' => '#123456',
		] + $accounts, get: ['id' => $id]);

		$this->assertEquals(200, $update['status'], 'sans compte de frais, la modification complète est acceptée');
		$this->assertTrue($update['body']['hasAccounts'], 'le cahier tient ses comptes, sans quoi le compte de frais n\'est pas demandé');
		$this->assertEquals(NULL, $update['body']['feeAccountNumber']);

		$update = $this->callApi('PUT', 'register/{id}', body: [
			'color' => '#123456',
			'feeAccountNumber' => '627',
		] + $accounts, get: ['id' => $id]);

		$this->assertEquals(200, $update['status'], 'le compte de frais posté est écrit');
		$this->assertEquals('627', $update['body']['feeAccountNumber']);

		$update = $this->callApi('PUT', 'register/{id}', body: [
			'color' => '#654321',
		] + $accounts, get: ['id' => $id]);

		$this->assertEquals(200, $update['status'], 'une modification complète sans compte de frais garde celui du cahier');
		$this->assertEquals('627', $update['body']['feeAccountNumber']);

		$update = $this->callApi('PUT', 'register/{id}', body: [
			'properties' => ['feeAccountNumber'],
		], get: ['id' => $id]);

		$this->assertEquals(400, $update['status'], 'une modification partielle qui nomme le compte de frais doit le porter');
		$this->assertEquals('Register::feeAccountNumber.missing', $update['body'][0]['code'] ?? NULL);

	}

	/**
	 * En comptabilité, chaque numéro du cahier se juge d'après `hasAccounts`, que l'écran poste toujours avec les deux
	 * numéros : l'API demande les trois ensemble. Renoncer aux comptes sans nommer les numéros les laisserait en base.
	 */
	public function testAccountsChangeTogether(): void {

		$accounts = [
			'hasAccounts' => TRUE,
			'accountNumber' => '5113',
			'bankAccountNumber' => '5121',
		];

		$eRegister = $this->createCardRegister($accounts);

		if($eRegister->empty()) {
			return;
		}

		$get = ['id' => $eRegister['id']];
		$readAccounts = fn() => Register::model()
			->select(array_keys($accounts))
			->whereId($eRegister['id'])
			->get()
			->extracts(array_keys($accounts));

		$values = [
			'hasAccounts' => FALSE,
			'accountNumber' => '5114',
			'bankAccountNumber' => '5122',
		];

		foreach([
			['accountNumber'],
			['bankAccountNumber'],
			['hasAccounts'],
			['accountNumber', 'bankAccountNumber'],
			['hasAccounts', 'accountNumber'],
			['hasAccounts', 'bankAccountNumber'],
			['color', 'accountNumber'],
		] as $properties) {

			$label = implode(' et ', $properties);

			$response = $this->callApi('PUT', 'register/{id}', body: ['properties' => $properties] + array_intersect_key($values + ['color' => '#123456'], array_flip($properties)), get: $get);

			$this->assertEquals(400, $response['status'], $label.' sans le reste du groupe : refusé');
			$this->assertEquals('property_together', $response['body'][0]['code'] ?? NULL, $label.' : le refus dit que les champs vont ensemble');
			$this->assertEquals([], array_filter(array_keys($values), fn(string $property) => str_contains($response['body'][0]['message'] ?? '', $property) === FALSE), $label.' : le message nomme les trois');
			$this->assertEquals($accounts, $readAccounts(), $label.' : le cahier garde ses comptes');

		}

		$response = $this->callApi('PUT', 'register/{id}', body: ['properties' => array_keys($values), 'hasAccounts' => TRUE] + $values, get: $get);

		$this->assertEquals(200, $response['status'], 'les trois ensemble : acceptés');
		$this->assertEquals(['hasAccounts' => TRUE] + $values, $readAccounts(), 'et écrits');

		$response = $this->callApi('PUT', 'register/{id}', body: ['properties' => array_keys($values)] + $values, get: $get);

		$this->assertEquals(200, $response['status'], 'renoncer aux comptes : accepté');
		$this->assertEquals(['hasAccounts' => FALSE, 'accountNumber' => NULL, 'bankAccountNumber' => NULL], $readAccounts(), 'et les deux numéros sont retirés');

		foreach(['color' => '#123456', 'feeAccountNumber' => '627'] as $property => $value) {
			$this->assertEquals(200, $this->callApi('PUT', 'register/{id}', body: ['properties' => [$property], $property => $value], get: $get)['status'], $property.', hors du groupe, se change seul');
		}

	}

	/**
	 * Sur une structure qui tient sa comptabilité, l'API propose les numéros de compte à la création
	 * (`RegisterLib::acceptAccounts()`) : le cahier créé sans `hasAccounts` n'en tient pas, alors que le
	 * schéma en tient par défaut.
	 */
	public function testCreateWithoutHasAccountsHasNoAccounts(): void {

		if($this->assertDecorPresent(\structure\Structure::getConnected()->conf(\structure\Feature::class)['hasFinancialYears'], 'une structure qui tient sa comptabilité') === FALSE) {
			return;
		}

		$create = $this->callApi('POST', 'register', body: [
			'color' => '#ab12cd',
			'paymentMethod' => $this->getPaymentMethodId()
		]);

		$this->assertEquals(201, $create['status']);
		$this->assertFalse($create['body']['hasAccounts']);

	}

	/** La suppression n'est pas exposée : elle emporterait les écritures, transactions et imports du cahier. */
	public function testDeleteIsNotExposed(): void {

		$response = $this->callApi('DELETE', 'register/{id}', get: ['id' => 999999999]);

		$this->assertEquals(405, $response['status']);
		$this->assertEquals('method_not_allowed', $response['body'][0]['code'] ?? NULL);

	}

	/**
	 * Lot 5g : la règle de `paymentMethod` recalcule son périmètre au lieu de lire ce que l'appelant
	 * a préparé, elle est donc opposable à l'API, qui ne validait ni le statut du mode ni sa
	 * réservation par un cahier actif. C'est un rétrécissement d'un contrat publié, déclaré comme
	 * tel en recette : ce cas est là pour qu'il ne se défasse pas sans qu'on le voie.
	 */
	public function testAnInactiveMethodIsRefusedByTheApi(): void {

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::CHECK);

		if($eMethod->empty()) {
			$this->assertFail('décor : la structure #'.static::STRUCTURE.' doit porter un mode « '.\payment\MethodLib::CHECK.' »');
			return;
		}

		$eMethod['status'] = \payment\Method::INACTIVE;
		\payment\MethodLib::update($eMethod, ['status']);

		$response = $this->callApi('POST', 'register', body: [
			'color' => '#ab12cd',
			'hasAccounts' => FALSE,
			'accountNumber' => NULL,
			'paymentMethod' => $eMethod['id']
		]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('resource_error', $response['body'][0]['type'] ?? NULL);
		$this->assertEquals('Register::paymentMethod.check', $response['body'][0]['code'] ?? NULL);

	}

	/**
	 * Comme à l'écran, une structure qui n'est pas une entreprise n'ouvre pas de cahier de caisse
	 * (Register::acceptCreate()).
	 */
	public function testCreateIsRefusedOutsideALegalStructure(): void {

		$body = [
			'color' => '#ab12cd',
			'hasAccounts' => FALSE,
			'accountNumber' => NULL,
			'paymentMethod' => $this->getPaymentMethodId()
		];

		$eStructure = \structure\Structure::getConnected();

		$this->assertTrue($eStructure->isLegal(), 'le décor est une entreprise');

		// En mémoire sur la structure connectée, que l'appel interroge, et rendu dans le finally : le décor sert à tous les tests.
		$eStructure['isLegal'] = FALSE;

		try {
			$response = $this->callApi('POST', 'register', body: $body);
		} finally {
			$eStructure['isLegal'] = TRUE;
		}

		$this->assertEquals(412, $response['status']);
		$this->assertEquals('accept_create', $response['body'][0]['code'] ?? NULL);
		$this->assertEquals(DevObserverUi::apiRoutes()['POST register']['precondition']['accept_create'], $response['body'][0]['message'] ?? NULL);

		// Le contrôle sait trouver : le même corps, sur l'entreprise, crée le cahier
		$this->assertEquals(201, $this->callApi('POST', 'register', body: $body)['status']);

	}

	public function testNotFound(): void {

		$response = $this->callApi('GET', 'register/{id}', get: ['id' => 999999999]);

		$this->assertEquals(404, $response['status']);
		$this->assertEquals('api_error', $response['body'][0]['type'] ?? NULL);
		$this->assertEquals('not_found', $response['body'][0]['code'] ?? NULL);

	}

}
?>
