<?php
namespace cash;

/**
 * Le champ du compte d'un cahier est une autocomplétion : un numéro tapé sans être choisi dans la liste ne
 * poste rien. Le refus le dit (`Register::accountNumber.chosen`), au lieu de demander un compte « parmi les
 * comptes 53, 511, 517 » à qui vient d'en taper un en 511. La liste propose aussi de créer un numéro absent
 * du plan (`RegisterLib::getAccountCreatable()`), que l'enregistrement du cahier écrit au plan, au réglage comme
 * à la création. Le message de mauvaise classe reste pour un compte choisi hors des classes.
 *
 * Le compte de banque par défaut a le même champ : un numéro tapé sans être choisi est refusé à part
 * (`Register::bankAccountNumber.chosen`), sans création, son enregistrement n'écrivant rien au plan.
 *
 * Lancement : dev/test package=cash file=RegisterAccountChosen
 */
class RegisterAccountChosenTest extends RegisterFixtureTest {

	protected function getMethod(): \payment\Method {
		return $this->once('method', fn() => $this->createMethod());
	}

	public function setUp(): void {

		parent::setUp();

		// Le compte d'un cahier se crée au plan au nom de qui enregistre le cahier
		$this->setAdminOnline();

		\financialYear\FinancialYear::model()->update($this->financialYearByYear('2026'), ['accountingMode' => \financialYear\FinancialYear::ACCOUNTING]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** Un numéro en 511 que le plan ne porte pas et qu'aucune écriture n'emploie. */
	private function getAccountNumberAbsent(): string {

		for($number = 90001; ; $number++) {

			$accountNumber = '511'.$number;

			if(
				RegisterLib::getAccountCreatable($accountNumber, new Register()) !== NULL
			) {
				return $accountNumber;
			}

		}

	}

	/** Une écriture saisie sans cahier sur ce compte, dans l'exercice en cours. */
	private function createOperationOn(string $accountNumber): void {

		$eFinancialYear = $this->financialYearByYear('2026');

		// Sans build() : une saisie se construit en pièce entière (`OperationLib::prepareOperations()`), et le décor ne
		// veut qu'une écriture sur ce compte
		\journal\OperationLib::create(new \journal\Operation([
			'accountNumber' => \account\AccountSetting::CASH_SUB_ACCOUNT_CLASS,
			'accountLabel' => \account\AccountLabelLib::pad($accountNumber),
			'date' => $eFinancialYear['startDate'],
			'paymentDate' => NULL,
			'description' => 'Décor du compte de cahier',
			'document' => NULL,
			'documentDate' => NULL,
			'amount' => 10.0,
			'type' => \journal\Operation::DEBIT,
			'financialYear' => $eFinancialYear,
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
		]));

	}

	/**
	 * Le réglage du cahier tel que le formulaire le poste. Une clé absente de `$input` est un champ dont la liste
	 * n'a rien reçu : le texte tapé reste dans le champ visible, qui ne porte pas le nom de la propriété.
	 */
	private function buildUpdate(Register $eRegister, array $input, ?string $origin = NULL): array {

		$fw = new \FailWatch();

		$eRegister->build(['hasAccounts', 'accountNumber', 'bankAccountNumber'], ['hasAccounts' => TRUE] + $input, new \PropertyList('update', $origin));

		return array_column($fw->get(), 1);

	}

	public function testATypedNumberNotChosenIsRefusedAsSuch(): void {

		$eRegister = $this->createRegister(hasAccounts: TRUE);

		$fails = $this->buildUpdate($eRegister, ['bankAccountNumber' => self::ACCOUNT_REGISTER_BANK]);

		$this->assertEquals(['Register::accountNumber.chosen'], $fails, 'un numéro tapé sans être choisi est refusé comme tel');

		$fails = $this->buildUpdate($eRegister, ['accountNumber' => '', 'bankAccountNumber' => self::ACCOUNT_REGISTER_BANK]);

		$this->assertEquals(['Register::accountNumber.chosen'], $fails, 'un champ vidé aussi');

	}

	public function testAChosenAccountOutsideTheClassesKeepsItsMessage(): void {

		$eRegister = $this->createRegister(hasAccounts: TRUE);

		$fails = $this->buildUpdate($eRegister, ['accountNumber' => self::ACCOUNT_REGISTER_BANK, 'bankAccountNumber' => self::ACCOUNT_REGISTER_BANK]);

		$this->assertEquals(['Register::accountNumber.accounts'], $fails, 'un compte choisi hors des classes garde le message des classes');

	}

	public function testAnExistingAccountChosenPasses(): void {

		$eRegister = $this->createRegister(hasAccounts: TRUE);

		$fails = $this->buildUpdate($eRegister, ['accountNumber' => self::ACCOUNT_REGISTER, 'bankAccountNumber' => self::ACCOUNT_REGISTER_BANK]);

		$this->assertEquals([], $fails, 'le compte existant du cahier passe');

	}

	public function testANumberAbsentFromThePlanIsCreatedOnUpdate(): void {

		$eRegister = $this->createRegister(hasAccounts: TRUE);
		$accountNumber = $this->getAccountNumberAbsent();

		$eFinancialYear = \financialYear\FinancialYearLib::getOpenFinancialYears()->last();
		$this->assertTrue(\account\AccountLib::askByClass($accountNumber, $eFinancialYear)->empty(), $accountNumber.' n\'est pas au plan');

		$fails = $this->buildUpdate($eRegister, ['accountNumber' => $accountNumber, 'bankAccountNumber' => self::ACCOUNT_REGISTER_BANK]);
		$this->assertEquals([], $fails, 'le numéro choisi par « Créer le compte » passe');

		RegisterLib::update($eRegister, ['hasAccounts', 'accountNumber', 'bankAccountNumber']);

		$this->assertEquals($accountNumber, RegisterLib::getById($eRegister['id'])['accountNumber'], 'le cahier prend le numéro');

		\account\AccountLib::emptyCache($this->eStructure, $eFinancialYear);
		$this->assertTrue(\account\AccountLib::askByClass($accountNumber, $eFinancialYear)->notEmpty(), 'et l\'enregistrement l\'a créé au plan');

		$this->assertEquals(NULL, RegisterLib::getAccountCreatable($accountNumber, new Register()), 'la liste ne propose plus de le créer');

	}

	public function testTheListProposesOnlyACreatableNumber(): void {

		// Le cahier du décor écrit son compte au plan
		$this->createRegister(hasAccounts: TRUE);
		$accountNumber = $this->getAccountNumberAbsent();

		$this->assertEquals($accountNumber, RegisterLib::getAccountCreatable($accountNumber, new Register()), 'un numéro de 511 absent du plan se propose');
		$this->assertEquals(NULL, RegisterLib::getAccountCreatable(self::ACCOUNT_REGISTER, new Register()), 'pas un compte que le plan porte');
		$this->assertEquals(NULL, RegisterLib::getAccountCreatable('51290001', new Register()), 'ni hors des classes du cahier');
		$this->assertEquals(NULL, RegisterLib::getAccountCreatable('511', new Register()), 'ni plus court que le plan ne l\'accepte (`Account::class.size`)');
		$this->assertEquals(NULL, RegisterLib::getAccountCreatable('511900001', new Register()), 'ni plus long');
		$this->assertEquals(NULL, RegisterLib::getAccountCreatable('5119a001', new Register()), 'ni autre chose que des chiffres');
		$this->assertEquals(NULL, RegisterLib::getAccountCreatable('caisse', new Register()), 'ni un mot');

		// L'enregistrement refuserait un numéro qui couvre le compte d'un cahier actif (`held`), ou un compte
		// qu'une écriture emploie (`used`) : la liste ne le propose pas
		$accountHeld = RegisterLib::getAccountNumberFree('5119', new Register());
		$eRegisterHolder = new Register([
			'paymentMethod' => $this->createMethod(),
			'hasAccounts' => TRUE,
			'accountNumber' => $accountHeld,
			'bankAccountNumber' => self::ACCOUNT_REGISTER_BANK,
		]);
		RegisterLib::create($eRegisterHolder);

		$this->assertEquals(NULL, RegisterLib::getAccountCreatable(mb_substr($accountHeld, 0, 7), new Register()), 'ni un numéro qui couvre le compte '.$accountHeld.' d\'un cahier actif');
		$this->assertEquals(mb_substr($accountHeld, 0, 7), RegisterLib::getAccountCreatable(mb_substr($accountHeld, 0, 7), $eRegisterHolder), 'mais ce cahier peut le prendre pour lui-même');

		$accountUsed = $this->getAccountNumberAbsent();
		$this->createOperationOn($accountUsed);
		$this->assertEquals(NULL, RegisterLib::getAccountCreatable(mb_substr($accountUsed, 0, 7), new Register()), 'ni un numéro qui couvre le compte '.$accountUsed.' qu\'une écriture emploie');

		$item = \account\AccountUi::getAutocompleteCreatable($accountNumber);

		$this->assertEquals($accountNumber, $item['value'], 'l\'élément de la liste poste le numéro');
		$this->assertTrue($item['created'], 'et se signale à créer, pour la ligne qui l\'annonce');

		$body = (RegisterUi::p('accountNumber')->autocompleteBody)(new \util\FormUi(), new Register());
		$this->assertTrue($body['registerAccountCreate'], 'le champ du compte demande la proposition à la recherche');
		$this->assertFalse(array_key_exists('registerAccountFor', $body), 'sans cahier à la création');

		$body = (RegisterUi::p('accountNumber')->autocompleteBody)(new \util\FormUi(), $eRegisterHolder);
		$this->assertEquals($eRegisterHolder['id'], $body['registerAccountFor'], 'et avec le cahier réglé, que la proposition ne compte pas parmi ceux qui tiennent le numéro');
		$this->assertFalse(array_key_exists('register', $body), 'pas sous `register`, qui classerait les contreparties du cahier en tête de liste');

	}

	/** Un client de l'API n'a pas de liste : son oubli garde le code d'avant, `.accounts`. */
	public function testTheApiKeepsTheAccountsCode(): void {

		$eRegister = $this->createRegister(hasAccounts: TRUE);

		$fails = $this->buildUpdate($eRegister, ['bankAccountNumber' => self::ACCOUNT_REGISTER_BANK], 'api');
		$this->assertEquals(['Register::accountNumber.accounts'], $fails, 'le compte de la caisse oublié par l\'API');

		$fails = $this->buildUpdate($eRegister, ['accountNumber' => self::ACCOUNT_REGISTER], 'api');
		$this->assertEquals(['Register::bankAccountNumber.accounts'], $fails, 'le compte de banque oublié par l\'API au réglage');

		$fails = $this->buildUpdate($eRegister, ['accountNumber' => self::ACCOUNT_REGISTER, 'bankAccountNumber' => self::ACCOUNT_REGISTER_BANK], 'api');
		$this->assertEquals([], $fails, 'les deux comptes envoyés passent');

	}

	public function testTheBankAccountNotChosenIsRefusedAsSuch(): void {

		$eRegister = $this->createRegister(hasAccounts: TRUE);

		$fails = $this->buildUpdate($eRegister, ['accountNumber' => self::ACCOUNT_REGISTER]);
		$this->assertEquals(['Register::bankAccountNumber.chosen'], $fails, 'un compte de banque tapé sans être choisi est refusé comme tel');

		$fails = $this->buildUpdate($eRegister, ['accountNumber' => self::ACCOUNT_REGISTER, 'bankAccountNumber' => '627']);
		$this->assertEquals(['Register::bankAccountNumber.accounts'], $fails, 'un compte choisi hors des classes garde son message');

		$eRegisterNew = new Register();
		$fw = new \FailWatch();
		$eRegisterNew->build(['paymentMethod', 'hasAccounts', 'accountNumber', 'bankAccountNumber'], [
			'paymentMethod' => $this->getMethod()['id'],
			'hasAccounts' => TRUE,
			'accountNumber' => $this->getAccountNumberAbsent(),
		], new \PropertyList('create'));
		$this->assertTrue($fw->ok(), 'à la création, le compte de banque reste facultatif, lu : '.json_encode($fw->get()));

	}

	/** Un message peut être une closure : elle se déballe, sans quoi une closure vide passerait pour un texte. */
	public function testTheRefusalsHaveAMessage(): void {

		foreach([
			'Register::accountNumber.chosen' => new Register(['isCashReceipts' => FALSE]),
			'Register::bankAccountNumber.chosen' => new Register(['isCashReceipts' => FALSE]),
		] as $fqn => $e) {

			$message = AlertUi::getError($fqn);

			if($message instanceof \Closure) {
				$message = $message($e, NULL);
			}

			$this->assertTrue(is_string($message) and str_contains($message, 'dans la liste'), 'le fail '.$fqn.' dit de choisir dans la liste, lu : '.json_encode($message));

		}

		foreach([FALSE, TRUE] as $isCashReceipts) {
			$this->assertTrue(str_contains(AlertUi::getError('Register::accountNumber.chosen')(new Register(['isCashReceipts' => $isCashReceipts]), NULL), 'Créer le compte'), 'et le compte de la caisse renvoie à « Créer le compte »');
		}
		$this->assertFalse(str_contains(AlertUi::getError('Register::bankAccountNumber.chosen')(new Register(['isCashReceipts' => TRUE]), NULL), '<a'), 'le livre des recettes, qui ne montre pas le plan, n\'y renvoie pas');

	}

}
?>
