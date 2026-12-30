<?php
namespace cash;

require_once(LIME_DIRECTORY.'/base/structure/test/PageReplayFixture.php');

/**
 * `PUT cash/{id}` écartait derrière un 200 la TVA d'une opération qui n'en a pas, et le numéro de compte qui n'est pas
 * celui de l'associé envoyé avec lui : chacun est maintenant refusé sous le nom de son champ. Une écriture relue se
 * renvoie telle quelle, et null passe toujours.
 *
 * Le second compte courant d'un même associé était lui aussi remplacé, par le premier : il est gardé, à la saisie comme
 * à la modification, tant qu'il est actif.
 *
 * La lecture rend l'associé d'un apport, que la modification exige : sans lui, un apport relu ne se renvoyait pas.
 *
 * Structure F1 du décor : exercices 2026 et 2027 ouverts. Chaque cas pose la forme juridique et le régime qu'il éprouve.
 *
 * Lancement : dev/test package=cash file=CashReplacedApi
 */
class CashReplacedApiTest extends \account\AccountingApiTest {

	use \structure\PageReplayFixture;

	const NOW = '2027-01-10 10:00:00';
	const DATE_OPEN = '2026-11-01';
	const DATE = '2026-11-10';
	const DATE_NEXT = '2027-01-05';

	const ACCOUNT_REGISTER = '5113';
	const ACCOUNT_REGISTER_BANK = '5121';
	const ACCOUNT_PURCHASE = '601';
	const ACCOUNT_OWNER = '108';

	const LEGAL_CATEGORY_COMPANY = \structure\StructureSetting::CATEGORIE_JURIDIQUE_SARL;

	const VAT = ['amountExcludingVat' => 20.0, 'vatRate' => 20.0, 'vat' => 4.0];
	const WITHOUT_VAT = ['amountExcludingVat' => NULL, 'vatRate' => NULL, 'vat' => NULL];

	/** Ce que la saisie d'une opération sans TVA de 24 € écrit d'elle-même (`CashLib::createWithVat()`). */
	const VAT_ZERO = ['amountExcludingVat' => 24.0, 'vatRate' => 0.0, 'vat' => 0.0];

	/** Deux comptes courants dont l'ordre de création n'est pas celui des chiffres, que suit `AccountLib::getAssociate()`. */
	const ACCOUNTS_ASSOCIATE = ['45519', '455111'];

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::NOW);

		// Un compte se crée au nom de la personne en ligne (`AccountLib::create()`)
		\user\ConnectionLib::setOnline((\api\ApiSetting::$devAccessTokenUser)($this->eStructure['id']));

	}

	/** Le rollback défait la base, pas la mémoire : les modes de paiement et les réglages de la structure s'y gardent. */
	public function tearDown(): void {

		parent::tearDown();

		\payment\MethodLib::deleteCache($this->eStructure);
		\structure\ConfigurationLib::forget($this->eStructure);
		\structure\FeatureLib::forget($this->eStructure);

	}

	/** L'assujettissement se lit dans un réglage mémoïsé par structure. */
	protected function setRegime(string $accountingMode, bool $hasVat): void {

		parent::setRegime($accountingMode, $hasVat);

		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/** La forme juridique d'un exercice, écrite en base : build() la lirait d'un formulaire que le cas ne joue pas. */
	private function setLegalCategory(string $year, int $legalCategory): void {

		\financialYear\FinancialYear::model()->update($this->financialYearByYear($year), ['legalCategory' => $legalCategory]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	private function createRegister(bool $hasAccounts = TRUE): Register {

		$eMethod = new \payment\Method([
			'structure' => $this->eStructure,
			'fqn' => NULL,
			'name' => 'Mode de caisse du décor '.uniqid(),
			'online' => FALSE,
			'status' => \payment\Method::ACTIVE,
		]);

		\payment\MethodLib::create($eMethod); // Sans build() : il demanderait un nom, ici unique.

		$eRegister = new Register([
			'paymentMethod' => $eMethod,
			'hasAccounts' => $hasAccounts,
			'accountNumber' => $hasAccounts ? self::ACCOUNT_REGISTER : NULL,
			'bankAccountNumber' => $hasAccounts ? self::ACCOUNT_REGISTER_BANK : NULL,
		]);

		RegisterLib::create($eRegister); // Sans build() : il vérifierait que le mode est libre, ce qu'est un mode neuf, et que les comptes vont avec hasAccounts.

		$this->createCash($eRegister, ['source' => Cash::INITIAL, 'type' => Cash::CREDIT, 'date' => self::DATE_OPEN, 'amountIncludingVat' => 100.0]);

		return RegisterLib::getById($eRegister['id']);

	}

	private function createCash(Register $eRegister, array $values): Cash {

		$eCash = new Cash($values + [
			'register' => $eRegister,
			'date' => self::DATE,
			'type' => Cash::DEBIT,
			'source' => Cash::BUY_MANUAL,
			'amountIncludingVat' => 24.0,
			'amountExcludingVat' => NULL,
			'hasVat' => FALSE,
			'vat' => NULL,
			'vatRate' => NULL,
			'accountNumber' => NULL,
			'description' => 'Opération du décor',
		]);

		CashLib::create($eCash); // Sans build() : il refuserait un apport sans associé, que certains cas complètent ensuite.

		return CashLib::getById($eCash['id']);

	}

	private function createThirdParty(): \thirdParty\ThirdParty {

		$eThirdParty = new \thirdParty\ThirdParty();

		$fw = new \FailWatch();
		$eThirdParty->build(\thirdParty\ThirdPartyLib::getPropertiesCreate(), ['name' => 'Associé du décor '.uniqid()]);
		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('tiers du décor refusé : '.json_encode($fw->get())));

		\thirdParty\ThirdPartyLib::create($eThirdParty);

		return $eThirdParty;

	}

	/** Un compte courant de plus pour cet associé, dans l'exercice 2026, sous le numéro libre suivant si aucun n'est donné. */
	private function createAssociateAccount(\thirdParty\ThirdParty $eThirdParty, ?string $class = NULL): string {

		$eAccount = new \account\Account();

		$fw = new \FailWatch();
		$eAccount->build(['financialYear', 'class', 'thirdParty', 'description'], [
			'financialYear' => $this->financialYearByYear('2026')['id'],
			'class' => $class ?? \account\AccountLib::getNextAssociateClass(),
			'thirdParty' => $eThirdParty['id'],
			'description' => 'Compte courant du décor',
		]);
		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('compte du décor refusé : '.json_encode($fw->get())));

		\account\AccountLib::create($eAccount);

		return $eAccount['class'];

	}

	/** Un compte du plan de 2026, modifié comme depuis le plan comptable. */
	private function updateAccount(string $class, array $input): void {

		$eAccount = \account\AccountLib::askByClass($class, $this->financialYearByYear('2026'));
		$properties = array_keys($input);

		$fw = new \FailWatch();
		$eAccount->build($properties, $input, new \PropertyList('update'));
		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('compte du décor refusé : '.json_encode($fw->get())));

		\account\AccountLib::update($eAccount, $properties);

	}

	/** Dans l'exercice 2026, un compte créé se recopiant dans les autres exercices ouverts. */
	private function countAccounts(\thirdParty\ThirdParty $eThirdParty): int {

		return \account\Account::model()
			->whereFinancialYear($this->financialYearByYear('2026'))
			->whereThirdParty($eThirdParty)
			->count();

	}

	private function put(Cash $eCash, array $values): array {
		return $this->callApi('PUT', 'cash/{id}', ['properties' => array_keys($values)] + $values, ['id' => $eCash['id']]);
	}

	/** Le corps entier que rend `GET`, renvoyé tel quel avec `$more`. */
	private function putRead(Cash $eCash, array $more = []): array {
		return $this->callApi('PUT', 'cash/{id}', $more + $this->callApi('GET', 'cash/{id}', get: ['id' => $eCash['id']])['body'], ['id' => $eCash['id']]);
	}

	private function read(Cash $eCash): array {

		$properties = ['date', 'accountNumber', 'amountIncludingVat', 'amountExcludingVat', 'vatRate', 'vat', 'description'];

		return Cash::model()
			->select($properties)
			->whereId($eCash)
			->get()
			->extracts($properties);

	}

	/** Refusé sous le seul nom de ce champ, par une phrase à lui, et l'écriture n'a pas bougé. */
	private function assertRefused(string $property, string $message, Cash $eCash, array $values, string $label): void {

		$before = $this->read($eCash);
		$response = $this->put($eCash, $values);

		$this->assertEquals([400, ['Cash::'.$property.'.unavailable']], [$response['status'], array_column($response['body'], 'code')], $label.' : '.json_encode($response['body']));
		$this->assertTrue(str_contains($response['body'][0]['message'] ?? '', $message), $label.', la phrase dit « '.$message.' », lu : '.($response['body'][0]['message'] ?? ''));
		$this->assertEquals($before, $this->read($eCash), $label.' : l\'écriture n\'a pas bougé');

	}

	/** Une opération sans TVA rendait 200 sans le montant, le taux ni la TVA envoyés. */
	public function testVatIsRefusedWhereTheOperationHasNone(): void {

		$this->setLegalCategory('2026', \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat);

			$eCash = $this->createCash($this->createRegister(), ['accountNumber' => self::ACCOUNT_PURCHASE]);

			if($hasVat) {

				$response = $this->put($eCash, self::VAT);

				$this->assertEquals(200, $response['status'], $label.'une dépense prend sa TVA : '.json_encode($response['body']));
				$this->assertEquals(self::VAT, array_intersect_key($this->read($eCash), self::VAT), $label.'et la garde');

			} else {

				foreach(self::VAT as $property => $value) {
					$this->assertRefused($property, 'Envoyez null', $eCash, [$property => $value], $label.$property);
				}

				$this->assertEquals(self::VAT_ZERO, array_intersect_key($this->read($eCash), self::VAT), $label.'la dépense saisie');

				$body = $this->callApi('GET', 'cash/{id}', get: ['id' => $eCash['id']])['body'];

				// Le premier envoi vide les trois montants : le second renvoie des zéros que la ligne ne porte plus
				foreach(['premier', 'second'] as $order) {

					$response = $this->callApi('PUT', 'cash/{id}', $body, ['id' => $eCash['id']]);

					$this->assertEquals(200, $response['status'], $label.$order.' envoi du même corps : '.json_encode($response['body']));
					$this->assertEquals(self::WITHOUT_VAT, array_intersect_key($this->read($eCash), self::VAT), $label.$order.' envoi, les trois montants sont vides');

				}

				foreach(self::VAT_ZERO as $property => $value) {

					$response = $this->put($eCash, [$property => $value]);

					$this->assertEquals(200, $response['status'], $label.$property.' de la saisie, sur la ligne vidée : '.json_encode($response['body']));

				}

				foreach(self::VAT as $property => $value) {
					$this->assertRefused($property, 'Envoyez null', $eCash, [$property => $value], $label.$property.' sur la ligne vidée');
				}

				// Le montant hors taxes se compare au TTC du même envoi
				$this->assertRefused('amountExcludingVat', 'Envoyez null', $eCash, ['amountIncludingVat' => 30.0, 'amountExcludingVat' => 24.0], $label.'l\'ancien TTC en montant hors taxes');
				$this->assertEquals(200, $this->put($eCash, ['amountIncludingVat' => 30.0, 'amountExcludingVat' => 30.0])['status'], $label.'le nouveau TTC en montant hors taxes');

				$response = $this->put($eCash, self::WITHOUT_VAT);

				$this->assertEquals(200, $response['status'], $label.'null, que la phrase conseille : '.json_encode($response['body']));

			}

			$before = $this->read($eCash);
			$response = $this->putRead($eCash);

			$this->assertEquals(200, $response['status'], $label.'la dépense relue se renvoie : '.json_encode($response['body']));
			$this->assertEquals($before, $this->read($eCash), $label.'sans rien changer');

			// Un apport n'a jamais de TVA, assujettie ou non
			$eCashPrivate = $this->createCash($eCash['register'], ['source' => Cash::PRIVATE, 'type' => Cash::CREDIT]);

			foreach(self::VAT as $property => $value) {
				$this->assertRefused($property, 'Envoyez null', $eCashPrivate, [$property => $value], $label.$property.' d\'un apport');
			}

			$response = $this->putRead($eCashPrivate);

			$this->assertEquals(200, $response['status'], $label.'l\'apport relu se renvoie : '.json_encode($response['body']));

		});

	}

	/**
	 * Une ligne saisie du temps où la structure avait la TVA la porte encore en base. Relue, elle se renvoie, et ses trois
	 * montants se vident comme à l'écran ; un autre montant est refusé.
	 */
	public function testAStoredVatIsAcceptedAfterTheStructureLeftIt(): void {

		foreach([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH_RECEIPTS] as $accountingMode) {

			$this->setRegime($accountingMode, TRUE);

			$eCash = $this->createCash($this->createRegister(), ['accountNumber' => self::ACCOUNT_PURCHASE] + self::VAT);

			$this->setRegime($accountingMode, FALSE);

			$this->assertEquals(self::VAT, array_intersect_key($this->read($eCash), self::VAT), $accountingMode.' : la ligne porte sa TVA');
			$this->assertRefused('vat', 'Envoyez null', $eCash, ['vat' => 5.0], $accountingMode.' : une autre TVA');

			$response = $this->putRead($eCash);

			$this->assertEquals(200, $response['status'], $accountingMode.' : relue, elle se renvoie : '.json_encode($response['body']));
			$this->assertEquals([NULL, NULL, NULL], array_values(array_intersect_key($this->read($eCash), self::VAT)), $accountingMode.' : ses trois montants se vident');

		}

	}

	/**
	 * Le compte d'un apport de l'exploitant suit sa date : à la même date un autre numéro enregistré reste, et celui qui
	 * manque se complète. Sur un cahier sans comptes, l'apport d'un associé ne perd son numéro qu'en changeant de date.
	 */
	public function testAContributionKeepsItsNumberUntilItsDateChanges(): void {

		$owner = (string)\account\AccountSetting::OWNER_S_ACCOUNT_CLASS;

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use ($owner) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat);

			foreach([
				'exploitant' => [\structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL, TRUE, ['4551' => '4551', '' => $owner], $owner],
				'société, cahier sans comptes' => [self::LEGAL_CATEGORY_COMPANY, FALSE, ['4551' => '4551', '' => NULL], NULL],
			] as $case => [$legalCategory, $hasAccounts, $kept, $moved]) {

				// Le livre des recettes n'a pas de cahier sans comptes
				if($hasAccounts === FALSE and $accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
					continue;
				}

				$this->setLegalCategory('2026', $legalCategory);

				foreach($kept as $accountNumber => $expected) {

					$accountNumber = ($accountNumber === '') ? NULL : (string)$accountNumber;

					foreach(['API' => fn(Cash $eCash, array $changes) => $this->putRead($eCash, $changes)['status'] === 200, 'page' => fn(Cash $eCash, array $changes) => $this->postPage($eCash, $changes, $label.$case)] as $way => $send) {

						$eCash = $this->createCash($this->createRegister($hasAccounts), ['source' => Cash::PRIVATE, 'type' => Cash::CREDIT]);
						$this->setStored($eCash, ['accountNumber' => $accountNumber]);

						$situation = $label.$case.', '.json_encode($accountNumber).', '.$way;

						$this->assertTrue($send($eCash, ['description' => 'Apport de novembre']), $situation.', un autre libellé');
						$this->assertEquals($expected, $this->read($eCash)['accountNumber'], $situation.', un autre libellé');

						$this->assertTrue($send($eCash, ['date' => '2026-11-12']), $situation.', une autre date');
						$this->assertEquals($moved, $this->read($eCash)['accountNumber'], $situation.', une autre date');

					}

				}

			}

			$this->setLegalCategory('2026', \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

		});

	}

	/** L'opération modifiée depuis son panneau, avec ce que le formulaire envoie d'une opération sans TVA. */
	private function postPage(Cash $eCash, array $changes, string $label): bool {

		$thrown = $this->replayPage('cash/cash', 'doUpdate', 'POST', \user\UserLib::getByEmail(\structure\FixtureLib::AUTHOR), array_map(strval(...), [
			'structure' => $this->eStructure['id'],
			'id' => $eCash['id'],
		] + $changes + array_filter(array_intersect_key($this->read($eCash), ['date' => TRUE, 'accountNumber' => TRUE, 'amountIncludingVat' => TRUE, 'description' => TRUE]), fn(mixed $value) => $value !== NULL)));

		$this->assertTrue($thrown instanceof \ReloadAction, $label.', la page enregistre : '.$this->describeThrown($thrown));

		return $thrown instanceof \ReloadAction;

	}

	/** Sans justificatif et hors des charges, une dépense n'a pas de TVA, même quand la structure en doit. */
	public function testVatIsRefusedOnAnExpenseWithoutProofOutsideCharges(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		$eCash = $this->createCash($this->createRegister(), ['accountNumber' => self::ACCOUNT_OWNER]);

		CashLib::updateProofStatus(new Cash([
			'id' => $eCash['id'],
			'proofStatus' => Cash::MISSING,
			'proofReason' => Cash::LOST,
		]));

		foreach(self::VAT as $property => $value) {
			$this->assertRefused($property, 'Envoyez null', $eCash, [$property => $value], $property);
		}

		$this->assertEquals(200, $this->put($eCash, self::WITHOUT_VAT)['status'], 'null passe');

	}

	/** L'associé et le numéro de compte se contredisaient : l'associé l'emportait, et le numéro envoyé se perdait. */
	public function testTheAccountOfAnotherAssociateIsRefused(): void {

		$this->setLegalCategory('2026', self::LEGAL_CATEGORY_COMPANY);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat);

			$eThirdParty = $this->createThirdParty();
			$accountNumber = $this->createAssociateAccount($eThirdParty);
			$accountNumberSecond = $this->createAssociateAccount($eThirdParty);

			$eThirdPartyOther = $this->createThirdParty();
			$accountNumberOther = $this->createAssociateAccount($eThirdPartyOther);

			$eThirdPartyWithout = $this->createThirdParty();

			$eCash = $this->createCash($this->createRegister(), ['source' => Cash::PRIVATE, 'type' => Cash::CREDIT, 'accountNumber' => $accountNumber]);

			foreach([
				'associé qui a un autre compte' => [$eThirdParty, $accountNumberOther],
				'associé sans compte' => [$eThirdPartyWithout, $accountNumberOther],
			] as $case => [$eThirdPartySent, $accountNumberSent]) {
				$this->assertRefused('accountNumber', 'de l\'associé envoyé', $eCash, ['associate' => $eThirdPartySent['id'], 'accountNumber' => $accountNumberSent], $label.$case);
			}

			$this->assertEquals(0, $this->countAccounts($eThirdPartyWithout), $label.'un refus ne crée aucun compte');

			$eCashOther = $this->createCash($eCash['register'], ['source' => Cash::PRIVATE, 'type' => Cash::CREDIT, 'accountNumber' => $accountNumberOther]);

			// Les valeurs que la phrase conseille : chacun de ses deux comptes, dont l'un était remplacé par l'autre, puis null
			foreach([$accountNumber, $accountNumberSecond] as $accountNumberSent) {

				$response = $this->put($eCashOther, ['associate' => $eThirdParty['id'], 'accountNumber' => $accountNumberSent]);

				$this->assertEquals([200, $accountNumberSent], [$response['status'], $response['body']['accountNumber'] ?? NULL], $label.'un compte de l\'associé : '.json_encode($response['body']));
				$this->assertEquals($accountNumberSent, $this->read($eCashOther)['accountNumber'], $label.'un compte de l\'associé, en base');

			}

			$response = $this->put($eCashOther, ['associate' => $eThirdParty['id'], 'accountNumber' => NULL]);

			$this->assertEquals(200, $response['status'], $label.'null : '.json_encode($response['body']));
			$this->assertTrue(in_array($this->read($eCashOther)['accountNumber'], [$accountNumber, $accountNumberSecond], TRUE), $label.'null, l\'opération va sur un compte de l\'associé');

			// Le compte d'un autre associé, sans dire l'associé, reste un choix admis
			$response = $this->put($eCashOther, ['associate' => NULL, 'accountNumber' => $accountNumberOther]);

			$this->assertEquals([200, $accountNumberOther], [$response['status'], $this->read($eCashOther)['accountNumber']], $label.'un autre compte 455, sans associé : '.json_encode($response['body']));

			// L'associé change dans un corps relu, dont le numéro est celui de l'ancien : il est admis comme valeur enregistrée
			$response = $this->putRead($eCashOther, ['associate' => $eThirdPartyWithout['id']]);

			$this->assertEquals(200, $response['status'], $label.'l\'associé changé dans un corps relu : '.json_encode($response['body']));
			$this->assertEquals(1, $this->countAccounts($eThirdPartyWithout), $label.'l\'associé sans compte reçoit le sien');
			$this->assertEquals(\account\Account::model()->select('class')->whereThirdParty($eThirdPartyWithout)->getValue('class'), $this->read($eCashOther)['accountNumber'], $label.'et l\'opération y passe');

			$this->assertEquals(200, $this->putRead($eCash, ['associate' => NULL])['status'], $label.'l\'apport relu se renvoie');

		});

	}

	/** L'apport d'une société, relu puis renvoyé tel quel, puis avec chaque champ dont dépend son associé. */
	public function testAReadContributionGoesBackWithItsAssociate(): void {

		$this->setLegalCategory('2026', self::LEGAL_CATEGORY_COMPANY);
		$this->setLegalCategory('2027', self::LEGAL_CATEGORY_COMPANY);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat);

			$eThirdParty = $this->createThirdParty();
			$accountNumber = $this->createAssociateAccount($eThirdParty);
			$eThirdPartyOther = $this->createThirdParty();
			$accountNumberOther = $this->createAssociateAccount($eThirdPartyOther);

			$eRegister = $this->createRegister();
			$eCash = $this->createCash($eRegister, ['source' => Cash::PRIVATE, 'type' => Cash::CREDIT, 'accountNumber' => $accountNumber]);
			$eCashExpense = $this->createCash($eRegister, ['accountNumber' => self::ACCOUNT_PURCHASE]);

			// Une dépense passée au compte courant d'un associé n'est pas un prélèvement
			$eCashExpenseAssociate = $this->createCash($eRegister, ['accountNumber' => $accountNumber]);

			$getBody = fn(Cash $eCash): array => $this->callApi('GET', 'cash/{id}', get: ['id' => $eCash['id']])['body'];

			$this->assertEquals([$eThirdParty['id'], NULL, NULL], [$getBody($eCash)['associate'], $getBody($eCashExpense)['associate'], $getBody($eCashExpenseAssociate)['associate']], $label.'l\'associé de l\'apport, et null pour une dépense');

			$list = array_column($this->callApi('GET', 'cashList', get: ['register' => $eRegister['id']])['body']['list'], 'associate', 'id');

			$this->assertEquals([$eThirdParty['id'], NULL], [$list[$eCash['id']], $list[$eCashExpense['id']]], $label.'la liste les rend aussi');

			$body = $getBody($eCash);
			$response = $this->putRead($eCash);

			$this->assertEquals([200, $body], [$response['status'], $response['body']], $label.'l\'apport relu se renvoie');
			$this->assertEquals([$body, $accountNumber], [$getBody($eCash), $this->read($eCash)['accountNumber']], $label.'et rien n\'a changé');

			foreach([
				'montant' => ['amountIncludingVat' => 30.0],
				'libellé' => ['description' => 'Apport de novembre'],
				'date du même exercice' => ['date' => '2026-11-12'],
				'date d\'un autre exercice' => ['date' => self::DATE_NEXT],
			] as $case => $changes) {

				$response = $this->putRead($eCash, $changes);

				$this->assertEquals([200, $eThirdParty['id']], [$response['status'], $response['body']['associate'] ?? NULL], $label.$case.' : '.json_encode($response['body']));
				$this->assertEquals([$accountNumber, reset($changes)], [$this->read($eCash)['accountNumber'], $this->read($eCash)[array_key_first($changes)]], $label.$case.', en base');

			}

			$response = $this->putRead($eCash, ['associate' => $eThirdPartyOther['id']]);

			$this->assertEquals([200, $eThirdPartyOther['id'], $accountNumberOther], [$response['status'], $response['body']['associate'] ?? NULL, $this->read($eCash)['accountNumber']], $label.'un autre associé : '.json_encode($response['body']));

			// L'associé relu et le compte d'un autre se contredisent : c'est l'associé qui se change
			$response = $this->putRead($eCash, ['accountNumber' => $accountNumber]);

			$this->assertEquals([400, ['Cash::accountNumber.unavailable']], [$response['status'], array_column($response['body'], 'code')], $label.'le seul numéro changé');

			// Une clé que la lecture rend reste exigée, et une dépense n'a pas d'associé à écrire
			$response = $this->callApi('PUT', 'cash/{id}', array_diff_key($getBody($eCash), ['associate' => TRUE]), ['id' => $eCash['id']]);

			$this->assertEquals([400, ['Cash::associate.missing']], [$response['status'], array_column($response['body'], 'code')], $label.'l\'apport sans son associé');

			$before = $this->read($eCashExpense);
			$response = $this->putRead($eCashExpense, ['associate' => $eThirdParty['id']]);

			$this->assertEquals([400, ['property_not_written'], $before], [$response['status'], array_column($response['body'], 'code'), $this->read($eCashExpense)], $label.'un associé pour une dépense');

		});

	}

	/** L'associé vient du compte courant : sans lui, l'apport n'en a pas, et se renvoie tel que lu quand il a un compte. */
	public function testAContributionWithoutCurrentAccountHasNoAssociate(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat);
			$this->setLegalCategory('2026', \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

			$eCashOwner = $this->createCash($this->createRegister(), ['source' => Cash::PRIVATE, 'type' => Cash::CREDIT, 'accountNumber' => self::ACCOUNT_OWNER]);
			$eCashWithout = $this->createCash($this->createRegister(FALSE), ['source' => Cash::PRIVATE, 'type' => Cash::CREDIT]);

			foreach(['compte de l\'exploitant' => $eCashOwner, 'cahier sans comptes' => $eCashWithout] as $case => $eCash) {

				$response = $this->putRead($eCash);

				$this->assertEquals([200, TRUE, NULL], [$response['status'], array_key_exists('associate', $response['body']), $response['body']['associate'] ?? NULL], $label.$case.' : '.json_encode($response['body']));

			}

		});

	}

	/** Un cahier supprimé quitte la base et laisse ses opérations, que la liste et la lecture rendent encore. */
	public function testAContributionOutlivesItsRegister(): void {

		$this->setLegalCategory('2026', self::LEGAL_CATEGORY_COMPANY);

		$eThirdParty = $this->createThirdParty();
		$accountNumber = $this->createAssociateAccount($eThirdParty);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eThirdParty, $accountNumber) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat);

			$eRegister = $this->createRegister();
			$eCash = $this->createCash($eRegister, ['source' => Cash::PRIVATE, 'type' => Cash::CREDIT, 'accountNumber' => $accountNumber]);

			RegisterLib::delete($eRegister);

			$this->assertEquals(0, Register::model()->whereId($eRegister['id'])->count(), $label.'le cahier n\'est plus en base');

			$warnings = [];

			set_error_handler(function(int $errno, string $message) use(&$warnings) {
				$warnings[] = $message;
				return TRUE;
			});

			try {
				$read = $this->callApi('GET', 'cash/{id}', get: ['id' => $eCash['id']]);
				$list = $this->callApi('GET', 'cashList', get: ['register' => $eRegister['id']]);
			} finally {
				restore_error_handler();
			}

			$this->assertEquals([], $warnings, $label.'aucune lecture du cahier absent');
			$this->assertEquals([200, Cash::DELETED, $eThirdParty['id']], [$read['status'], $read['body']['status'] ?? NULL, $read['body']['associate'] ?? NULL], $label.'la lecture : '.json_encode($read['body']));
			$this->assertEquals([200, TRUE], [$list['status'], in_array($eCash['id'], array_column($list['body']['list'] ?? [], 'id'), TRUE)], $label.'la liste : '.json_encode($list['body']));

		});

	}

	/** Une opération validée et une opération d'un exercice clos se refusent telles que lues, et rien n'est écrit. */
	public function testAReadOperationThatIsClosedWritesNothing(): void {

		$this->setLegalCategory('2026', self::LEGAL_CATEGORY_COMPANY);

		$eThirdParty = $this->createThirdParty();
		$accountNumber = $this->createAssociateAccount($eThirdParty);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eThirdParty, $accountNumber) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat);

			$values = ['source' => Cash::PRIVATE, 'type' => Cash::CREDIT, 'accountNumber' => $accountNumber];

			$eCashValid = $this->createCash($this->createRegister(), $values);
			CashLib::validateUntilDate($eCashValid['register'], self::DATE);

			$eCashDraft = $this->createCash($this->createRegister(), $values);
			$eCashClosed = $this->createCash($this->createRegister(), $values);

			// Sans la clôture : le cas ne lit que la date de l'opération, dans l'exercice que le décor tient clos
			Cash::model()->update($eCashClosed, ['date' => '2025-06-15']);
			$this->assertTrue($this->financialYearByYear('2025')->isClosed(), $label.'l\'exercice 2025 est clos');

			$put = fn(Cash $eCash, array $changes): array => $this->putReadCounting('cash/{id}', $eCash, $changes);

			foreach(['validée' => $eCashValid, 'd\'un exercice clos' => $eCashClosed] as $case => $eCash) {

				foreach(['telle que lue' => [], 'un autre montant' => ['amountIncludingVat' => 30.0]] as $sent => $changes) {

					[$response, $writes, $isSame] = $put($eCash, $changes);

					$this->assertEquals([412, 0, TRUE], [$response['status'], $writes, $isSame], $label.$case.', '.$sent.' : '.json_encode($response['body']));

				}

			}

			// Le compteur sait voir une écriture
			[$response, $writes] = $put($eCashDraft, ['amountIncludingVat' => 30.0]);

			$this->assertEquals([200, TRUE], [$response['status'], $writes > 0], $label.'un brouillon s\'écrit : '.json_encode($response['body']));

		});

	}

	/** Une ligne validée sans numéro ne se rouvre que pour le recevoir : renvoyée telle que lue, elle reste refusée. */
	public function testAReadCompletionStillAsksForTheAssociate(): void {

		$this->setLegalCategory('2026', self::LEGAL_CATEGORY_COMPANY);

		$eCash = $this->createCash($this->createRegister(), ['source' => Cash::PRIVATE, 'type' => Cash::CREDIT]);

		CashLib::validateUntilDate($eCash['register'], self::DATE);

		$row = $this->getRow($eCash);
		$response = $this->putRead($eCash);

		$this->assertEquals([400, ['Cash::associate.empty'], $row], [$response['status'], array_column($response['body'], 'code'), $this->getRow($eCash)], json_encode($response['body']));

		// Le numéro vide envoyé seul : aucun associé n'est là pour le donner
		$response = $this->put($eCash, ['accountNumber' => NULL]);

		$this->assertEquals([400, ['Cash::accountNumber.empty'], $row], [$response['status'], array_column($response['body'], 'code'), $this->getRow($eCash)], json_encode($response['body']));

	}

	/**
	 * Un compte à l'associé, mais désactivé ou qui n'est pas un compte courant, était gardé derrière un 200. Il est refusé,
	 * sauf quand l'écriture le porte déjà : choisi sans associé, il y reste une fois l'associé nommé.
	 */
	public function testOnlyAnActiveCurrentAccountIsKept(): void {

		$this->setLegalCategory('2026', self::LEGAL_CATEGORY_COMPANY);

		$eThirdParty = $this->createThirdParty();

		$accountNumber = $this->createAssociateAccount($eThirdParty);
		$accountNumberInactive = $this->createAssociateAccount($eThirdParty);

		$this->updateAccount($accountNumberInactive, ['status' => \account\Account::INACTIVE]);

		$accountNumbers = [
			'compte désactivé' => $accountNumberInactive,
			'compte collectif' => \account\AccountSetting::ASSOCIATE_ACCOUNT_PRINCIPAL_CLASS,
			'compte bloqué' => \account\AccountSetting::ASSOCIATE_ACCOUNT_BLOCKED_CLASS,
			'intérêts courus' => \account\AccountSetting::ASSOCIATE_ACCOUNT_INTEREST_CLASS,
		];

		foreach(array_slice($accountNumbers, 1) as $class) {
			$this->updateAccount($class, ['thirdParty' => $eThirdParty['id']]);
		}

		$count = $this->countAccounts($eThirdParty);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eThirdParty, $accountNumber, $accountNumbers) {

			$this->setRegime($accountingMode, $hasVat);

			$eCash = $this->createCash($this->createRegister(), ['source' => Cash::PRIVATE, 'type' => Cash::CREDIT, 'accountNumber' => $accountNumber]);

			foreach($accountNumbers as $state => $accountNumberSent) {

				$label = self::getRegimeLabel($accountingMode, $hasVat).$state;

				$this->assertRefused('accountNumber', 'compte courant actif de l\'associé envoyé', $eCash, ['associate' => $eThirdParty['id'], 'accountNumber' => $accountNumberSent], $label);

				foreach([
					'choisi sans associé' => [NULL, $accountNumberSent, $accountNumberSent],
					'déjà porté, l\'associé nommé' => [$eThirdParty['id'], $accountNumberSent, $accountNumberSent],
					'null, l\'associé nommé' => [$eThirdParty['id'], NULL, $accountNumber],
				] as $case => [$associate, $accountNumberPut, $accountNumberExpected]) {

					$response = $this->put($eCash, ['associate' => $associate, 'accountNumber' => $accountNumberPut]);

					$this->assertEquals([200, $accountNumberExpected], [$response['status'], $this->read($eCash)['accountNumber']], $label.', '.$case.' : '.json_encode($response['body']));

				}

			}

		});

		$this->assertEquals($count, $this->countAccounts($eThirdParty), 'aucun compte créé');

	}

	/** À la saisie, le premier compte de l'associé remplaçait celui que le formulaire avait envoyé avec lui. */
	public function testTheEntryKeepsTheChosenAccount(): void {

		$this->setLegalCategory('2026', self::LEGAL_CATEGORY_COMPANY);

		$eThirdParty = $this->createThirdParty();

		foreach(self::ACCOUNTS_ASSOCIATE as $class) {
			$this->createAssociateAccount($eThirdParty, $class);
		}

		// Le premier dans l'ordre des chiffres, créé en second
		[, $accountNumberFirst] = self::ACCOUNTS_ASSOCIATE;
		$accountNumberOther = $this->createAssociateAccount($this->createThirdParty());

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eThirdParty, $accountNumberFirst, $accountNumberOther) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat);

			$eRegister = $this->createRegister();

			foreach([
				...array_map(fn(string $class): array => [$class, $class], self::ACCOUNTS_ASSOCIATE),
				[NULL, $accountNumberFirst],
				[$accountNumberOther, $accountNumberFirst],
			] as [$accountNumberSent, $accountNumberExpected]) {

				$eCash = new Cash(['register' => $eRegister, 'source' => Cash::PRIVATE, 'type' => Cash::CREDIT, 'date' => self::DATE]);

				$fw = new \FailWatch();

				$eCash->build(CashLib::getPropertiesCreate()($eCash), ['type' => Cash::CREDIT, 'amountIncludingVat' => 24.0, 'associate' => $eThirdParty['id'], 'accountNumber' => $accountNumberSent, 'description' => 'Apport']);

				$this->assertTrue($fw->ok(), $label.json_encode($accountNumberSent).' : '.json_encode($fw->get()));

				CashLib::create($eCash);

				$this->assertEquals($accountNumberExpected, $this->read($eCash)['accountNumber'], $label.json_encode($accountNumberSent).' envoyé avec l\'associé');

			}

		});

	}

	/** La ligne validée sans compte se complète une fois : le compte d'un autre associé y est refusé aussi. */
	public function testTheCompletionRefusesTheAccountOfAnotherAssociate(): void {

		$this->setLegalCategory('2026', self::LEGAL_CATEGORY_COMPANY);

		$eThirdParty = $this->createThirdParty();
		$accountNumber = $this->createAssociateAccount($eThirdParty);
		$accountNumberOther = $this->createAssociateAccount($this->createThirdParty());

		$eCash = $this->createCash($this->createRegister(), ['source' => Cash::PRIVATE, 'type' => Cash::CREDIT]);

		CashLib::validateUntilDate($eCash['register'], self::DATE);

		$this->assertRefused('accountNumber', 'de l\'associé envoyé', $eCash, ['associate' => $eThirdParty['id'], 'accountNumber' => $accountNumberOther], 'complétion');

		$this->assertEquals(200, $this->put($eCash, ['associate' => $eThirdParty['id'], 'accountNumber' => NULL])['status'], 'null passe');
		$this->assertEquals($accountNumber, $this->read($eCash)['accountNumber'], 'et le compte de l\'associé est écrit');

	}

	/**
	 * L'apport d'une société déplacé dans un exercice en entreprise individuelle passe au 108 : le compte 455 envoyé avec
	 * la date ne s'y écrirait pas.
	 */
	public function testADateOutsideTheCompanyRefusesAnAssociateAccount(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat);
			$this->setLegalCategory('2026', self::LEGAL_CATEGORY_COMPANY);
			$this->setLegalCategory('2027', \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

			$accountNumber = $this->createAssociateAccount($this->createThirdParty());
			$accountNumberOther = $this->createAssociateAccount($this->createThirdParty());

			$eRegister = $this->createRegister();
			$create = fn(): Cash => $this->createCash($eRegister, ['source' => Cash::PRIVATE, 'type' => Cash::CREDIT, 'accountNumber' => $accountNumber]);

			$this->assertRefused('accountNumber', 'À la date envoyée', $create(), ['date' => self::DATE_NEXT, 'associate' => NULL, 'accountNumber' => $accountNumberOther], $label.'un compte 455 à une date en entreprise individuelle');

			$eCash = $create();
			$response = $this->put($eCash, ['date' => self::DATE_NEXT, 'associate' => NULL, 'accountNumber' => NULL]);

			$this->assertEquals([200, self::DATE_NEXT, self::ACCOUNT_OWNER], [$response['status'], $this->read($eCash)['date'], $this->read($eCash)['accountNumber']], $label.'null, que la phrase conseille : '.json_encode($response['body']));

			$eCash = $create();
			$response = $this->putRead($eCash, ['date' => self::DATE_NEXT, 'associate' => NULL]);

			$this->assertEquals([200, self::ACCOUNT_OWNER], [$response['status'], $this->read($eCash)['accountNumber']], $label.'le corps relu, sa seule date changée : '.json_encode($response['body']));

		});

	}

	/**
	 * Hors de tout exercice, aucun numéro ne convient, null compris : le conseil serait faux, et l'écriture refuse ensuite
	 * faute d'exercice (`Account::financialYear.check`, éprouvé par `AccountWithoutFinancialYear`).
	 */
	public function testADateOutsideAnyFinancialYearGivesNoAdvice(): void {

		$this->setLegalCategory('2026', self::LEGAL_CATEGORY_COMPANY);

		$eThirdParty = $this->createThirdParty();
		$accountNumber = $this->createAssociateAccount($eThirdParty);
		$accountNumberOther = $this->createAssociateAccount($this->createThirdParty());

		$eCash = $this->createCash($this->createRegister(), ['source' => Cash::PRIVATE, 'type' => Cash::CREDIT, 'accountNumber' => $accountNumber]);

		$this->setClock('2028-01-10 10:00:00');

		$legalCategory = \structure\Structure::getConnected()['legalCategory'];

		// Hors exercice, la forme se lit sur la structure connectée, posée en mémoire et rendue dans le finally
		\structure\Structure::getConnected()['legalCategory'] = self::LEGAL_CATEGORY_COMPANY;

		try {

			foreach([$accountNumberOther, $accountNumber, NULL] as $accountNumberSent) {

				$fw = new \FailWatch();

				CashLib::getById($eCash['id'])->build(['date', 'associate', 'accountNumber'], ['date' => '2028-01-05', 'associate' => $eThirdParty['id'], 'accountNumber' => $accountNumberSent], new \PropertyList('update', 'api'));

				$this->assertTrue($fw->ok(), json_encode($accountNumberSent).' : '.json_encode($fw->get()));

			}

		} finally {
			\structure\Structure::getConnected()['legalCategory'] = $legalCategory;
		}

	}

	/** Les comptes de fonds propres que cet exercice propose, une fois au plan des associations. */
	private function setAssociation(string $year): void {

		// Sans build() : l'écran refuserait un régime du bénéfice agricole à ce plan, que le cas ne lit pas
		\financialYear\FinancialYear::model()->update($this->financialYearByYear($year), ['plan' => \financialYear\FinancialYear::ASSOCIATION]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$eFinancialYear = $this->financialYearByYear($year);

		foreach(CashSetting::ASSOCIATION_PRIVATE_CLASSES as $class) {
			if(\account\AccountLib::askByClass($class, $eFinancialYear)->empty()) {
				\account\AccountLib::getOrCreateFromGeneric($class, $eFinancialYear);
			}
		}

	}

	/** Au plan des associations, l'apport garde le compte de fonds propres que la structure choisit. */
	public function testAnAssociationChoosesItsAccount(): void {

		[$accountNumber, $accountNumberOther] = CashSetting::ASSOCIATION_PRIVATE_CLASSES;

		$this->setAssociation('2026');

		$eCash = $this->createCash($this->createRegister(), ['source' => Cash::PRIVATE, 'type' => Cash::CREDIT, 'accountNumber' => $accountNumber]);

		$response = $this->put($eCash, ['accountNumber' => $accountNumberOther]);

		$this->assertEquals([200, $accountNumberOther], [$response['status'], $this->read($eCash)['accountNumber']], json_encode($response['body']));

	}

	/** L'apport d'une société déplacé dans un exercice à ce plan y prend le compte envoyé, même avec un associé dans l'envoi. */
	public function testADateInAnAssociationKeepsTheSentAccount(): void {

		$this->setLegalCategory('2026', self::LEGAL_CATEGORY_COMPANY);
		$this->setAssociation('2027');

		$eThirdParty = $this->createThirdParty();
		$accountNumber = first(CashSetting::ASSOCIATION_PRIVATE_CLASSES);

		$eCash = $this->createCash($this->createRegister(), ['source' => Cash::PRIVATE, 'type' => Cash::CREDIT, 'accountNumber' => $this->createAssociateAccount($eThirdParty)]);

		$response = $this->put($eCash, ['date' => self::DATE_NEXT, 'associate' => $eThirdParty['id'], 'accountNumber' => $accountNumber]);

		$this->assertEquals([200, self::DATE_NEXT, $accountNumber], [$response['status'], $this->read($eCash)['date'], $this->read($eCash)['accountNumber']], json_encode($response['body']));

	}

	/**
	 * Le formulaire poste l'associé et un numéro sans être jugé : l'associé l'emporte, comme avant, sur le compte d'un autre
	 * comme sur un compte bloqué à lui que la ligne ne portait pas.
	 */
	public function testTheScreenIsNotRefused(): void {

		$this->setLegalCategory('2026', self::LEGAL_CATEGORY_COMPANY);
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, FALSE);

		$eThirdParty = $this->createThirdParty();
		$accountNumber = $this->createAssociateAccount($eThirdParty);
		$accountNumberOther = $this->createAssociateAccount($this->createThirdParty());

		$this->updateAccount(\account\AccountSetting::ASSOCIATE_ACCOUNT_BLOCKED_CLASS, ['thirdParty' => $eThirdParty['id']]);

		$eRegister = $this->createRegister();

		foreach([$accountNumberOther, \account\AccountSetting::ASSOCIATE_ACCOUNT_BLOCKED_CLASS] as $accountNumberSent) {

			$eCash = $this->createCash($eRegister, ['source' => Cash::PRIVATE, 'type' => Cash::CREDIT]);

			$properties = CashLib::getPropertiesUpdate()($eCash);

			$fw = new \FailWatch();

			$eCash->build($properties, ['associate' => $eThirdParty['id'], 'accountNumber' => $accountNumberSent, 'date' => self::DATE, 'amountIncludingVat' => 24.0, 'description' => 'Apport'] + self::VAT, new \PropertyList('update'));

			$this->assertTrue($fw->ok(), $accountNumberSent.', l\'écran n\'est pas jugé : '.json_encode($fw->get()));

			CashLib::update($eCash, $properties);

			$this->assertEquals([$accountNumber, NULL, NULL, NULL], array_values(array_intersect_key($this->read($eCash), ['accountNumber' => TRUE] + self::VAT)), $accountNumberSent.', l\'associé donne le compte, et la TVA se vide');

		}

	}

	/** Une dépense saisie avant que le cahier renonce à ses comptes garde son numéro, et se renvoie telle que lue. */
	public function testALineKeepsItsNumberWhenTheRegisterGivesUpItsAccounts(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			$label = self::getRegimeLabel(\financialYear\FinancialYear::ACCOUNTING, $hasVat);

			$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, $hasVat);

			$eRegister = $this->createRegister();
			$eCash = $this->createCash($eRegister, ['accountNumber' => self::ACCOUNT_PURCHASE] + ($hasVat ? self::VAT : []));
			$before = $this->read($eCash);

			$response = $this->callApi('PUT', 'register/{id}', ['properties' => ['hasAccounts', 'accountNumber', 'bankAccountNumber'], 'hasAccounts' => FALSE, 'accountNumber' => NULL, 'bankAccountNumber' => NULL], ['id' => $eRegister['id']]);

			$this->assertEquals(200, $response['status'], $label.json_encode($response['body']));
			$this->assertEquals($before, $this->read($eCash), $label.'la ligne garde son numéro');

			$response = $this->putRead($eCash, ['description' => 'Graines']);

			$this->assertEquals(200, $response['status'], $label.'relue, elle se renvoie : '.json_encode($response['body']));
			$this->assertEquals([self::ACCOUNT_PURCHASE, 'Graines'], [$this->read($eCash)['accountNumber'], $this->read($eCash)['description']], $label.'et garde encore son numéro');

		}

	}

	/** Une ligne enregistrée telle quelle, sans `create()` qui calcule le hors taxes d'une opération sans TVA. */
	private function setStored(Cash $eCash, array $values): void {
		Cash::model()->update($eCash, $values);
	}

	/** Le corps relu passe avec ces changements, qui s'écrivent, et rien d'autre ne bouge. */
	private function assertAccepted(Cash $eCash, array $changes, string $label): void {

		$before = $this->read($eCash);
		$response = $this->putRead($eCash, $changes);

		$this->assertEquals([200, $changes + $before], [$response['status'], $changes + $this->read($eCash)], $label.' : '.json_encode($response['body']));
		$this->assertEquals($changes, array_intersect_key($this->read($eCash), $changes), $label.', en base');

	}

	/** Le corps relu est refusé sous ces codes une fois ces valeurs changées, et l'opération n'a pas bougé. */
	private function assertJudged(Cash $eCash, array $changes, array $codes, string $label): void {

		$row = $this->getRow($eCash);
		$response = $this->putRead($eCash, $changes);

		$this->assertEquals([400, implode(', ', $codes)], [$response['status'], implode(', ', array_column($response['body'], 'code'))], $label);
		$this->assertEquals($row, $this->getRow($eCash), $label.', l\'opération n\'a pas bougé');

	}

	/**
	 * Une opération enregistrée avant que son numéro soit demandé se renvoie sans lui. La date, le montant ou le numéro
	 * changés le réclament, sous le refus de la tenue : un numéro en comptabilité, une nature au livre des recettes.
	 */
	public function testAStoredMissingAccountIsAccepted(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);
			$isAccounting = ($accountingMode === \financialYear\FinancialYear::ACCOUNTING);

			$this->setRegime($accountingMode, $hasVat);

			$eRegister = $this->createRegister();
			$vat = $hasVat ? self::VAT : [];
			$amounts = ['amountIncludingVat' => 30.0] + ($hasVat ? ['amountExcludingVat' => 25.0, 'vat' => 5.0] : []);

			foreach([
				'une dépense' => [['source' => Cash::BUY_MANUAL], $isAccounting ? 'empty' : NULL],
				'une sortie « Autre »' => [['source' => Cash::OTHER], $isAccounting ? 'empty' : 'cashReceiptsNature'],
			] as $case => [$values, $step]) {

				$eCash = $this->createCash($eRegister, $values + $vat);

				// Une opération sans TVA garde un hors taxes que la modification vide, ce que ce cas ne juge pas
				$this->setStored($eCash, ['accountNumber' => NULL] + ($hasVat ? [] : self::WITHOUT_VAT));

				$this->assertAccepted($eCash, [], $label.$case.' telle que lue');
				$this->assertAccepted($eCash, ['description' => 'Graines de courges'], $label.$case.', un autre libellé');

				foreach(['date' => ['date' => '2026-11-12'], 'montant' => $amounts] as $changed => $changes) {

					if($step === NULL) {
						$this->assertAccepted($eCash, $changes, $label.$case.', '.$changed.', rien ne demande de numéro');
					} else {
						$this->assertJudged($eCash, $changes, ['Cash::accountNumber.'.$step], $label.$case.', '.$changed);
					}

				}

				// Une fois donné, le numéro ne se retire plus
				$this->assertAccepted($eCash, ['accountNumber' => CashSetting::CASH_RECEIPTS_EXPENSE_CLASS], $label.$case.', son numéro');

				if($isAccounting) {
					$this->assertJudged($eCash, ['accountNumber' => NULL], ['Cash::accountNumber.empty'], $label.$case.', son numéro retiré');
				}

			}

		});

	}

	/** L'apport au plan des associations sans compte de fonds propres, et l'associé d'une société, qui reste demandé. */
	public function testAStoredContributionWithoutAccount(): void {

		$this->setAssociation('2026');

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat);

			$eCash = $this->createCash($this->createRegister(), ['source' => Cash::PRIVATE, 'type' => Cash::CREDIT]);

			$this->assertAccepted($eCash, ['description' => 'Apport de novembre'], $label.'un autre libellé');
			$this->assertJudged($eCash, ['amountIncludingVat' => 30.0], ['Cash::accountNumber.empty'], $label.'montant');

			// Au plan des associations la route n'écrit pas l'associé : la dépendance se joue sur la construction
			foreach([[], ['associate']] as $changed) {

				$l = new \PropertyList('update', 'api');
				$l->setChanged($changed, $eCash);

				$fw = new \FailWatch();
				CashLib::getById($eCash['id'])->build(['accountNumber'], ['accountNumber' => NULL], $l);

				$this->assertEquals(($changed === []) ? [] : ['Cash::accountNumber.empty'], array_map(fn(array $fail) => $fail[1], $fw->get()), $label.json_encode($changed));

			}

		});

	}

	/** Une ligne validée sans numéro ne se rouvre que pour le recevoir : ce vide renvoyé reste refusé, et rien ne s'écrit. */
	public function testAReadCompletionStillAsksForTheAccount(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat);

			foreach([Cash::BUY_MANUAL => 'empty', Cash::OTHER => ($accountingMode === \financialYear\FinancialYear::ACCOUNTING) ? 'empty' : 'cashReceiptsNature'] as $source => $step) {

				$eCash = $this->createCash($this->createRegister(), ['source' => $source] + ($hasVat ? self::VAT : []));

				CashLib::validateUntilDate($eCash['register'], self::DATE);

				[$response, $writes, $isSame] = $this->putReadCounting('cash/{id}', $eCash);

				$this->assertEquals([400, ['Cash::accountNumber.'.$step], 0, TRUE], [$response['status'], array_column($response['body'], 'code'), $writes, $isSame], $label.$source.' : '.json_encode($response['body']));

				$response = $this->putRead($eCash, ['accountNumber' => CashSetting::CASH_RECEIPTS_EXPENSE_CLASS]);

				$this->assertEquals([200, CashSetting::CASH_RECEIPTS_EXPENSE_CLASS], [$response['status'], $this->read($eCash)['accountNumber']], $label.$source.', son numéro : '.json_encode($response['body']));

			}

		});

	}

	/** Un retrait bancaire validé reste ouvert au rapprochement : renvoyé tel quel, il n'écrit rien, signature comprise. */
	public function testAReadValidatedTransferWritesNothing(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat);

			$eCash = $this->createCash($this->createRegister(), ['source' => Cash::BANK_MANUAL, 'type' => Cash::CREDIT, 'accountNumber' => self::ACCOUNT_REGISTER_BANK]);

			CashLib::validateUntilDate($eCash['register'], self::DATE);

			[$response, $writes, $isSame] = $this->putReadCounting('cash/{id}', $eCash);

			$this->assertEquals([200, 0, TRUE], [$response['status'], $writes, $isSame], $label.json_encode($response['body']));

		});

	}

	/**
	 * Une opération enregistrée sans TVA avant que la structure en doive garde ses montants vides quand rien ne change. Le
	 * réglage se lit à la date de l'opération, et chaque valeur dont la TVA dépend la fait rejuger.
	 */
	public function testAStoredMissingVatIsAccepted(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat);

			foreach($hasVat ? [20.0, NULL] : [NULL] as $vatRate) {

				$labelRate = $label.'taux '.json_encode($vatRate).', ';
				$eCash = $this->createCash($this->createRegister(), ['accountNumber' => self::ACCOUNT_PURCHASE]);

				$this->setStored($eCash, ['amountExcludingVat' => NULL, 'vat' => NULL, 'vatRate' => $vatRate]);

				$this->assertAccepted($eCash, [], $labelRate.'telle que lue');
				$this->assertAccepted($eCash, ['description' => 'Graines de courges'], $labelRate.'un autre libellé');

				// Le taux vide en base est redemandé avec les montants
				$rate = ($vatRate === NULL) ? ['Cash::vatRate.empty'] : [];
				$all = ['Cash::amountExcludingVat.empty', ...$rate, 'Cash::vat.empty'];

				foreach([
					'date' => [['date' => '2026-11-12'], $all],
					'numéro' => [['accountNumber' => '606'], $all],
					'montant' => [['amountIncludingVat' => 30.0], $all],
					'taux' => [['vatRate' => 10.0], ['Cash::amountExcludingVat.empty', 'Cash::vat.empty']],
					'hors taxes' => [['amountExcludingVat' => 20.0], [...$rate, 'Cash::vat.empty']],
					'TVA' => [['vat' => 4.0], ['Cash::amountExcludingVat.empty', ...$rate]],
					// Elle se lit et ne s'écrit pas par l'API
					'autoliquidation' => [['vatAutoLiquidation' => TRUE], ['property_not_written']],
				] as $case => [$changes, $codes]) {

					if($hasVat) {
						$this->assertJudged($eCash, $changes, $codes, $labelRate.$case);
					} else if(array_intersect_key($changes, ['date' => TRUE, 'accountNumber' => TRUE, 'amountIncludingVat' => TRUE]) !== []) {
						$this->assertAccepted($eCash, $changes, $labelRate.$case.', aucune TVA à demander');
					}

				}

				// Envoyée seule, la TVA ne fait juger que le montant payé : le hors taxes vide en base ne l'en dispense pas
				if($hasVat) {

					$row = $this->getRow($eCash);
					$response = $this->put($eCash, ['vat' => 9.0]);

					$this->assertEquals([400, ['Cash::amountConsistency'], $row], [$response['status'], array_column($response['body'], 'code'), $this->getRow($eCash)], $labelRate.'la TVA seule : '.json_encode($response['body']));

				}

			}

		});

	}

	/**
	 * L'autoliquidation et le justificatif décident aussi de la TVA (`requireVat()`), et la route ne les écrit pas encore :
	 * changés dans l'envoi, ils font rejuger les trois valeurs comme les autres.
	 */
	public function testTheVatDependsOnWhatTheRouteDoesNotWrite(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat);

			$eCash = $this->createCash($this->createRegister(), ['accountNumber' => self::ACCOUNT_PURCHASE]);

			$this->setStored($eCash, ['amountExcludingVat' => NULL, 'vat' => NULL, 'vatRate' => NULL]);

			foreach([[], ['vatAutoLiquidation'], ['proofStatus']] as $changed) {

				$l = new \PropertyList('update', 'api');
				$l->setChanged($changed, $eCash);

				$fw = new \FailWatch();
				CashLib::getById($eCash['id'])->build(['amountExcludingVat', 'vatRate', 'vat'], ['amountExcludingVat' => NULL, 'vatRate' => NULL, 'vat' => NULL], $l);

				$this->assertEquals(($hasVat and $changed !== []) ? ['Cash::amountExcludingVat.empty', 'Cash::vatRate.empty', 'Cash::vat.empty'] : [], array_map(fn(array $fail) => $fail[1], $fw->get()), $label.json_encode($changed));

			}

		});

	}

	/** Une structure sans exercice comptable n'a pas de plan : la saisie relue s'y renvoie, et sa TVA suit la même règle. */
	public function testAStructureWithoutFinancialYear(): void {

		$eStructure = \structure\Structure::getConnected();

		\financialYear\FinancialYear::model()->whereId('>', 0)->delete();
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		\structure\Structure::setConnected(clone $eStructure);
		\structure\Structure::getConnected()->conf(\structure\Feature::class)['hasFinancialYears'] = FALSE;

		try {

			foreach([TRUE, FALSE] as $hasVat) {

				$label = 'sans exercice, '.($hasVat ? 'assujettie : ' : 'non assujettie : ');

				$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, $hasVat);

				$eCash = $this->createCash($this->createRegister(FALSE), $hasVat ? self::VAT : []);

				if($hasVat === FALSE) {
					$this->assertRefused('vatRate', 'Envoyez null', $eCash, ['vatRate' => 20.0], $label.'vatRate');
				}

				$response = $this->putRead($eCash);

				$this->assertEquals(200, $response['status'], $label.'la dépense relue se renvoie : '.json_encode($response['body']));
				$this->assertEquals($hasVat ? self::VAT : self::WITHOUT_VAT, array_intersect_key($this->read($eCash), self::VAT), $label.'avec sa TVA, ou sans');

			}

		} finally {
			\structure\Structure::setConnected($eStructure);
			\structure\FeatureLib::forget($eStructure);
		}

	}

}
?>
