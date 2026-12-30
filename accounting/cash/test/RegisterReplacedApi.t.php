<?php
namespace cash;

/**
 * Un cahier qui ne tient pas de comptes écartait derrière un 200 ou un 201 les numéros qu'on lui envoyait, et gardait en
 * base l'ancien compte de banque du cahier qui y renonce. Chaque numéro est maintenant refusé sous le nom de son champ,
 * et y renoncer vide les deux, à l'écran comme à l'API.
 *
 * Structure F1 du décor, qui tient sa comptabilité. Lancement : dev/test package=cash file=RegisterReplacedApi
 */
class RegisterReplacedApiTest extends \account\AccountingApiTest {

	const NOW = '2027-01-10 10:00:00';

	const ACCOUNTS = ['hasAccounts' => TRUE, 'accountNumber' => '5113', 'bankAccountNumber' => '5121'];
	const ACCOUNTS_OTHER = ['accountNumber' => '5114', 'bankAccountNumber' => '5122'];
	const WITHOUT_ACCOUNTS = ['hasAccounts' => FALSE, 'accountNumber' => NULL, 'bankAccountNumber' => NULL];

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::NOW);

		// Le compte d'un cahier se crée au plan au nom de la personne en ligne (`RegisterLib::buildAccount()`)
		\user\ConnectionLib::setOnline((\api\ApiSetting::$devAccessTokenUser)($this->eStructure['id']));

	}

	/** Le rollback défait la base, pas la mémoire : les modes de paiement et les réglages de la structure s'y gardent. */
	public function tearDown(): void {

		parent::tearDown();

		\payment\MethodLib::deleteCache($this->eStructure);
		\structure\ConfigurationLib::forget($this->eStructure);
		\structure\FeatureLib::forget($this->eStructure);

	}

	private function createMethod(): \payment\Method {

		$eMethod = new \payment\Method([
			'structure' => $this->eStructure,
			'fqn' => NULL,
			'name' => 'Mode de caisse du décor '.uniqid(),
			'online' => FALSE,
			'status' => \payment\Method::ACTIVE,
		]);

		\payment\MethodLib::create($eMethod); // Sans build() : il demanderait un nom, ici unique.

		return $eMethod;

	}

	private function createRegister(array $accounts): Register {

		$eRegister = new Register(['paymentMethod' => $this->createMethod()] + $accounts);

		RegisterLib::create($eRegister); // Sans build() : il vérifierait que le mode est libre, ce qu'est un mode neuf, et que les comptes vont avec hasAccounts.

		return RegisterLib::getById($eRegister['id']);

	}

	private function read(Register $eRegister): array {

		return Register::model()
			->select(array_keys(self::ACCOUNTS))
			->whereId($eRegister)
			->get()
			->extracts(array_keys(self::ACCOUNTS));

	}

	private function put(Register $eRegister, array $accounts): array {
		return $this->callApi('PUT', 'register/{id}', ['properties' => array_keys(self::ACCOUNTS)] + $accounts, ['id' => $eRegister['id']]);
	}

	/** Le corps entier que rend `GET`, renvoyé tel quel avec `$changes`. */
	private function putRead(Register $eRegister, array $changes = []): array {

		$get = ['id' => $eRegister['id']];

		return $this->callApi('PUT', 'register/{id}', $changes + $this->callApi('GET', 'register/{id}', get: $get)['body'], $get);

	}

	/** Le plan se garde en mémoire par exercice, que le décor vient de changer hors de `AccountLib`. */
	private function emptyAccountCache(): void {

		foreach(\financialYear\FinancialYearLib::getAll() as $eFinancialYear) {
			\account\AccountLib::emptyCache($this->eStructure, $eFinancialYear);
		}

	}

	/** Le compte du cahier qui manque au plan se crée à l'enregistrement, et celui qui y est garde son libellé. */
	public function testAMissingAccountIsCreated(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			$label = self::getRegimeLabel(\financialYear\FinancialYear::ACCOUNTING, $hasVat);

			$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, $hasVat);

			$eRegister = $this->createRegister(self::ACCOUNTS);
			$class = self::ACCOUNTS['accountNumber'];

			$getDescriptions = fn(): array => \account\Account::model()
				->select(['id', 'description'])
				->whereClass($class)
				->getCollection()
				->getColumn('description');

			$this->assertTrue($getDescriptions() !== [], $label.'le compte est au plan');

			\account\Account::model()->whereClass($class)->update(['description' => 'Caisse du marché']);
			$this->emptyAccountCache();

			$this->assertEquals(200, $this->putRead($eRegister, ['color' => '#ab12cd'])['status'], $label.'une autre couleur');
			$this->assertEquals(['Caisse du marché'], array_values(array_unique($getDescriptions())), $label.'le compte présent n\'est pas touché');

			\account\Account::model()->whereClass($class)->delete();
			$this->emptyAccountCache();

			$response = $this->putRead($eRegister, ['color' => '#ab12ce']);

			$this->assertEquals([200, TRUE], [$response['status'], $getDescriptions() !== []], $label.'le compte absent est créé : '.json_encode($response['body']));

		}

	}

	private function assertUnavailable(string $property, array $response, string $label): void {

		$this->assertEquals([400, ['Register::'.$property.'.unavailable']], [$response['status'], array_column($response['body'], 'code')], $label.' : '.json_encode($response['body']));
		$this->assertTrue(str_contains($response['body'][0]['message'] ?? '', 'hasAccounts à false'), $label.', la phrase est celle du champ : '.($response['body'][0]['message'] ?? ''));

	}

	/** Le cahier se créait sans le numéro envoyé. */
	public function testCreateWithoutAccountsRefusesANumber(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			$label = self::getRegimeLabel(\financialYear\FinancialYear::ACCOUNTING, $hasVat);

			$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, $hasVat);

			$body = ['paymentMethod' => $this->createMethod()['id'], 'color' => '#ab12cd', 'hasAccounts' => FALSE];
			$registers = Register::model()->count();

			foreach(self::ACCOUNTS_OTHER as $property => $value) {
				$this->assertUnavailable($property, $this->callApi('POST', 'register', $body + [$property => $value]), $label.$property);
				// Le schéma le met à true, la création de l'API à false : omis, il vaut un cahier sans comptes
				$this->assertUnavailable($property, $this->callApi('POST', 'register', array_diff_key($body, ['hasAccounts' => NULL]) + [$property => $value]), $label.$property.' sans hasAccounts');
			}

			$this->assertEquals($registers, Register::model()->count(), $label.'aucun cahier créé');

			$response = $this->callApi('POST', 'register', $body + ['accountNumber' => NULL, 'bankAccountNumber' => NULL]);

			$this->assertEquals([201, FALSE, NULL, NULL], [$response['status'], $response['body']['hasAccounts'] ?? NULL, $response['body']['accountNumber'] ?? NULL, $response['body']['bankAccountNumber'] ?? NULL], $label.'null, que la phrase conseille : '.json_encode($response['body']));

		}

	}

	/** Renoncer aux comptes en envoyant d'autres numéros rendait 200 : l'un se perdait, l'autre restait en base. */
	public function testUpdateWithoutAccountsRefusesAnotherNumber(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			$label = self::getRegimeLabel(\financialYear\FinancialYear::ACCOUNTING, $hasVat);

			$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, $hasVat);

			$eRegister = $this->createRegister(self::ACCOUNTS);

			foreach(self::ACCOUNTS_OTHER as $property => $value) {

				$this->assertUnavailable($property, $this->put($eRegister, [$property => $value] + self::WITHOUT_ACCOUNTS), $label.$property);
				$this->assertEquals(self::ACCOUNTS, $this->read($eRegister), $label.$property.', le cahier garde ses comptes');

			}

			$response = $this->put($eRegister, self::WITHOUT_ACCOUNTS);

			$this->assertEquals(200, $response['status'], $label.'null, que la phrase conseille : '.json_encode($response['body']));
			$this->assertEquals(self::WITHOUT_ACCOUNTS, $this->read($eRegister), $label.'les deux numéros sont vidés');

			// Un client qui ne change que hasAccounts dans le corps relu
			$eRegister = $this->createRegister(self::ACCOUNTS);
			$response = $this->put($eRegister, ['hasAccounts' => FALSE] + self::ACCOUNTS);

			$this->assertEquals(200, $response['status'], $label.'les numéros enregistrés : '.json_encode($response['body']));
			$this->assertEquals(self::WITHOUT_ACCOUNTS, $this->read($eRegister), $label.'et vidés eux aussi');

		}

	}

	/** Un cahier qui a renoncé à ses comptes avant ce refus a pu garder un numéro : relu, il se renvoie, et se vide. */
	public function testAStoredNumberWithoutAccountsIsAccepted(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, FALSE);

		foreach(self::ACCOUNTS_OTHER as $property => $value) {

			$eRegister = $this->createRegister(self::WITHOUT_ACCOUNTS);

			// Sans build() : il vide ce numéro, que seul un cahier enregistré avant lui porte encore
			Register::model()->update($eRegister, [$property => $value]);

			$response = $this->putRead($eRegister);

			$this->assertEquals(200, $response['status'], $property.' : '.json_encode($response['body']));
			$this->assertEquals(self::WITHOUT_ACCOUNTS, $this->read($eRegister), $property.' est vidé');

		}

	}

	/** Le cahier lu puis renvoyé passe et ne change pas, avec ou sans comptes, dans les quatre régimes. */
	public function testTheReadBodyIsAccepted(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			// Au livre des recettes, un cahier sans compte en reçoit un à sa création (`RegisterLib::create()`)
			foreach([self::ACCOUNTS, self::WITHOUT_ACCOUNTS] as $accounts) {

				$eRegister = $this->createRegister($accounts);
				$label = self::getRegimeLabel($accountingMode, $hasVat).json_encode($accounts);
				$before = $this->read($eRegister);

				$response = $this->putRead($eRegister);

				$this->assertEquals(200, $response['status'], $label.' : '.json_encode($response['body']));
				$this->assertEquals($before, $this->read($eRegister), $label.' : le cahier garde ses comptes');

			}

		});

	}

	/**
	 * Un cahier créé sans compte de banque se renvoie sans lui quand sa couleur change. Reprendre ses comptes, ou changer
	 * celui de banque, le juge. Au livre des recettes, le cahier n'en demande aucun.
	 */
	public function testAStoredMissingBankAccountIsAccepted(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat);

			$accounts = ['bankAccountNumber' => NULL] + self::ACCOUNTS;
			$eRegister = $this->createRegister($accounts);

			$response = $this->putRead($eRegister);

			$this->assertEquals([200, $accounts], [$response['status'], array_replace($accounts, $this->read($eRegister))], $label.'tel que lu : '.json_encode($response['body']));

			$response = $this->putRead($eRegister, ['color' => '#ab12cd']);

			$this->assertEquals([200, '#ab12cd'], [$response['status'], $response['body']['color'] ?? NULL], $label.'une autre couleur : '.json_encode($response['body']));

			if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
				return;
			}

			// Un compte ne se partage pas entre deux cahiers actifs
			$accountNumber = $hasVat ? '5114' : '5116';
			$response = $this->putRead($eRegister, ['accountNumber' => $accountNumber]);

			$this->assertEquals([200, $accountNumber], [$response['status'], $response['body']['accountNumber'] ?? json_encode($response['body'])], $label.'un autre compte de caisse');

			$refused = [400, ['Register::bankAccountNumber.accounts']];

			$response = $this->putRead($eRegister, ['bankAccountNumber' => '627']);
			$this->assertEquals($refused, [$response['status'], array_column($response['body'], 'code')], $label.'un compte qui n\'est pas de banque');

			$eRegisterFull = $this->createRegister(self::ACCOUNTS);
			$response = $this->putRead($eRegisterFull, ['bankAccountNumber' => NULL]);
			$this->assertEquals([$refused, self::ACCOUNTS], [[$response['status'], array_column($response['body'], 'code')], array_replace(self::ACCOUNTS, $this->read($eRegisterFull))], $label.'le compte de banque retiré');

			$eRegisterWithout = $this->createRegister(self::WITHOUT_ACCOUNTS);
			$response = $this->putRead($eRegisterWithout, ['hasAccounts' => TRUE, 'accountNumber' => '5115']);
			$this->assertEquals($refused, [$response['status'], array_column($response['body'], 'code')], $label.'un cahier qui reprend ses comptes');

		});

	}

	/** Une structure sans exercice comptable n'a pas de numéros à donner : le cahier se crée, se lit et se renvoie. */
	public function testAStructureWithoutFinancialYear(): void {

		$eStructure = \structure\Structure::getConnected();

		\financialYear\FinancialYear::model()->whereId('>', 0)->delete();
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		\structure\Structure::setConnected(clone $eStructure);
		\structure\Structure::getConnected()->conf(\structure\Feature::class)['hasFinancialYears'] = FALSE;

		try {

			$response = $this->callApi('POST', 'register', ['paymentMethod' => $this->createMethod()['id'], 'color' => '#ab12cd']);

			$this->assertEquals(201, $response['status'], json_encode($response['body']));

			$response = $this->putRead(RegisterLib::getById($response['body']['id']));

			$this->assertEquals(200, $response['status'], json_encode($response['body']));

			// Le cahier qui tient ses comptes les garde ouverts après ses exercices (`RegisterLib::acceptAccounts()`)
			$eRegister = $this->createRegister(self::ACCOUNTS);

			$this->assertUnavailable('bankAccountNumber', $this->put($eRegister, ['bankAccountNumber' => '5122'] + self::WITHOUT_ACCOUNTS), 'bankAccountNumber');
			$this->assertEquals(200, $this->put($eRegister, self::WITHOUT_ACCOUNTS)['status']);
			$this->assertEquals(self::WITHOUT_ACCOUNTS, $this->read($eRegister));

		} finally {
			\structure\Structure::setConnected($eStructure);
			\structure\FeatureLib::forget($eStructure);
		}

	}

	/** Le formulaire poste encore les numéros qu'il cache : il n'est pas refusé, et les deux sont vidés. */
	public function testTheScreenEmptiesBothNumbers(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, FALSE);

		$eRegister = $this->createRegister(self::ACCOUNTS);
		$properties = RegisterLib::getPropertiesUpdate()($eRegister);

		$fw = new \FailWatch();

		$eRegister->build($properties, ['color' => '#ab12cd', 'hasAccounts' => '0'] + self::ACCOUNTS_OTHER, new \PropertyList('update'));

		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		RegisterLib::update($eRegister, $properties);

		$this->assertEquals(self::WITHOUT_ACCOUNTS, $this->read($eRegister));

	}

}
?>
