<?php
namespace account;

/**
 * Le compte de TVA d'un numéro de compte, par les routes du plan comptable (`account/:doCreate`,
 * `account/:doUpdate`), exécutées pour de vrai (\Page::execute).
 *
 * Deux défauts gardés :
 * - l'étape `consistency` de `vatClass` ne tournait jamais : elle attendait que `vatClass` soit construit,
 *   ce que `build()` ne pose qu'après la dernière étape de la propriété (`framework/core/Data.php`). Un compte
 *   de charge acceptait ainsi la TVA collectée, à la création comme à la modification ;
 * - `prefix` ne demandait que le début `445`, et la cellule TVA du plan recopiait la valeur dans son `onclick` :
 *   `445);…;//` s'exécutait au clic.
 *
 * Le décor : F5, exercice 2026 ouvert, plan agricole. Les comptes de test y sont créés dans la transaction.
 *
 * Lancement : dev/test package=account file=AccountVatClass
 */
class AccountVatClassTest extends AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	public function testUpdateRefusesCollectedVatOnCharge(): void {

		$eAccount = $this->createCustomAccount('6019', AccountSetting::VAT_BUY_CLASS_ACCOUNT);

		$this->assertEquals(\FailAction::class.' account\\Account::vatClass.consistency', $this->update($eAccount, AccountSetting::VAT_SELL_CLASS_ACCOUNT), 'un compte de charge refuse la TVA collectée');
		$this->assertEquals(AccountSetting::VAT_BUY_CLASS_ACCOUNT, $this->readVatClass($eAccount), 'rien n\'est écrit');

		$this->assertEquals(\ReloadAction::class, $this->update($eAccount, AccountSetting::VAT_BUY_CLASS_ACCOUNT), 'la TVA déductible passe : le contrôle ne refuse pas tout');

	}

	public function testUpdateRefusesDeductibleVatOnProduct(): void {

		$eAccount = $this->createCustomAccount('7019', AccountSetting::VAT_SELL_CLASS_ACCOUNT);

		$this->assertEquals(\FailAction::class.' account\\Account::vatClass.consistency', $this->update($eAccount, AccountSetting::VAT_BUY_CLASS_ACCOUNT), 'un compte de produit refuse la TVA déductible');
		$this->assertEquals(\ReloadAction::class, $this->update($eAccount, AccountSetting::VAT_SELL_CLASS_ACCOUNT), 'la TVA collectée passe');

	}

	/**
	 * L'escompte accordé (665) réduit une vente et porte de la TVA collectée, l'escompte obtenu (765) réduit un
	 * achat et porte de la TVA déductible (PCG, art. 1221-66, et PCG, art. 1222-76), à l'inverse de la règle de leur classe.
	 */
	public function testDiscountFollowsTheOperation(): void {

		foreach([
			AccountSetting::CHARGE_ESCOMPTES_ACCOUNT_CLASS => [AccountSetting::VAT_SELL_CLASS_ACCOUNT, AccountSetting::VAT_BUY_CLASS_ACCOUNT],
			AccountSetting::PRODUCT_ESCOMPTES_ACCOUNT_CLASS => [AccountSetting::VAT_BUY_CLASS_ACCOUNT, AccountSetting::VAT_SELL_CLASS_ACCOUNT],
		] as $class => [$vatClassAdmitted, $vatClassRefused]) {

			$eAccount = $this->createCustomAccount((string)$class, $vatClassRefused);

			$this->assertEquals(\ReloadAction::class, $this->update($eAccount, $vatClassAdmitted), $class.' : la TVA de l\'opération réduite passe');
			$this->assertEquals(\FailAction::class.' account\\Account::vatClass.consistency', $this->update($eAccount, $vatClassRefused), $class.' : la TVA de sa classe est refusée');
			$this->assertEquals($vatClassAdmitted, $this->readVatClass($eAccount), $class.' : rien n\'est écrit');

		}

	}

	public function testUpdateRefusesScript(): void {

		$eAccount = $this->createCustomAccount('6019', AccountSetting::VAT_BUY_CLASS_ACCOUNT);

		$this->assertEquals(\FailAction::class.' account\\Account::vatClass.numeric', $this->update($eAccount, "445);document.title='x';//"), 'une valeur qui n\'est pas un numéro est refusée');
		$this->assertEquals(AccountSetting::VAT_BUY_CLASS_ACCOUNT, $this->readVatClass($eAccount), 'rien n\'est écrit');

	}

	public function testUpdateRefusesUnknownVatClass(): void {

		$eAccount = $this->createCustomAccount('6019', AccountSetting::VAT_BUY_CLASS_ACCOUNT);

		$vatClass = '44569999';

		$this->assertTrue(AccountLib::askByClass($vatClass, $eAccount['financialYear'])->empty(), 'le numéro n\'est pas au plan : le contrôle a de quoi refuser');
		$this->assertEquals(\FailAction::class.' account\\Account::vatClass.unknown', $this->update($eAccount, $vatClass), 'un compte de TVA absent du plan est refusé');

	}

	/**
	 * Un compte personnalisé dont la TVA a été posée avant ces contrôles garde sa TVA tant qu'on ne la change pas :
	 * le renommer passe, la changer pour une autre valeur incohérente est refusé.
	 */
	public function testIncoherentVatKeptUntilChanged(): void {

		$eAccount = $this->createCustomAccount('6019', AccountSetting::VAT_SELL_CLASS_ACCOUNT);

		$this->assertEquals(\ReloadAction::class, $this->update($eAccount, AccountSetting::VAT_SELL_CLASS_ACCOUNT, 'Compte de test renommé'), 'le libellé change sans toucher à la TVA déjà en base');
		$this->assertEquals('Compte de test renommé', Account::model()->whereId($eAccount['id'])->getValue('description'), 'et s\'écrit');

		$vatClassOther = Account::model()
			->whereFinancialYear($eAccount['financialYear'])
			->whereClass('LIKE', AccountSetting::VAT_SELL_CLASS_PREFIX.'%')
			->whereClass('!=', AccountSetting::VAT_SELL_CLASS_ACCOUNT)
			->getValue('class');

		$this->assertTrue($vatClassOther !== NULL, 'le plan porte un second compte de TVA collectée : le refus a de quoi se juger');
		$this->assertEquals(\FailAction::class.' account\\Account::vatClass.consistency', $this->update($eAccount, $vatClassOther), 'une autre TVA incohérente, saisie, est refusée');
		$this->assertEquals(AccountSetting::VAT_SELL_CLASS_ACCOUNT, $this->readVatClass($eAccount), 'rien n\'est écrit');

	}

	public function testCreateRefusesCollectedVatOnCharge(): void {

		$eFinancialYear = $this->financialYearByYear('2026');
		$class = $this->getUnusedClass('6019', $eFinancialYear);

		$input = [
			'financialYear' => $eFinancialYear['id'],
			'class' => $class,
			'description' => 'Achats de test',
		];

		$this->assertEquals(\FailAction::class.' account\\Account::vatClass.consistency', $this->executePage('POST', 'account/:doCreate', $input + ['vatClass' => AccountSetting::VAT_SELL_CLASS_ACCOUNT]), 'à la création aussi');
		$this->assertEquals(\FailAction::class.' account\\Account::vatClass.numeric', $this->executePage('POST', 'account/:doCreate', $input + ['vatClass' => '445);x();//']), 'une valeur qui n\'est pas un numéro');
		$this->assertFalse(Account::model()->whereClass($class)->whereFinancialYear($eFinancialYear)->exists(), 'aucun compte créé');

		$this->assertEquals(\ReloadAction::class, $this->executePage('POST', 'account/:doCreate', $input + ['vatClass' => AccountSetting::VAT_BUY_CLASS_ACCOUNT]), 'la TVA déductible passe');
		$this->assertEquals(AccountSetting::VAT_BUY_CLASS_ACCOUNT, Account::model()->whereClass($class)->whereFinancialYear($eFinancialYear)->getValue('vatClass'), 'et s\'écrit');

	}

	/**
	 * La valeur déjà en base n'atteint plus le JavaScript : le lien appelle son gestionnaire avec lui-même, et la
	 * valeur voyage dans un attribut `data-` que le navigateur ne lit jamais comme du code.
	 */
	public function testVatCellKeepsValueOutOfScript(): void {

		$vatClass = "445);document.title='x';//";

		$html = new AccountUi()->getVatClass(new Account(['vatClass' => $vatClass]));

		$document = new \DOMDocument();
		$document->loadHTML('<?xml encoding="utf-8"?>'.$html);
		$node = $document->getElementsByTagName('a')->item(0);

		$this->assertEquals('AccountSettings.scrollTo(this)', $node->getAttribute('onclick'), 'le gestionnaire ne reçoit que le lien');
		$this->assertEquals($vatClass, $node->getAttribute('data-account'), 'la valeur voyage dans un attribut de donnée');
		$this->assertEquals($vatClass, $node->textContent, 'et s\'affiche telle quelle');

	}

	private function update(Account $eAccount, string $vatClass, ?string $description = NULL): string {

		return $this->executePage('POST', 'account/:doUpdate', [
			'id' => $eAccount['id'],
			'description' => $description ?? $eAccount['description'],
			'status' => Account::ACTIVE,
			'vatClass' => $vatClass,
		]);

	}

	private function readVatClass(Account $eAccount): ?string {
		return Account::model()->whereId($eAccount['id'])->getValue('vatClass');
	}

	private function getUnusedClass(string $prefix, \financialYear\FinancialYear $eFinancialYear): string {

		for($i = 10; $i < 100; $i++) {

			$class = $prefix.$i;

			if(Account::model()->whereClass($class)->whereFinancialYear($eFinancialYear)->exists() === FALSE) {
				return $class;
			}

		}

		throw new \Exception('Aucun numéro libre sous '.$prefix);

	}

	private function createCustomAccount(string $prefix, string $vatClass): Account {

		$eFinancialYear = $this->financialYearByYear('2026');

		$eAccount = new Account([
			'financialYear' => $eFinancialYear,
			'class' => $this->getUnusedClass($prefix, $eFinancialYear),
			'description' => 'Compte de test',
			'visible' => TRUE,
			'custom' => TRUE,
			'vatClass' => $vatClass,
			'vatRate' => NULL,
			'status' => Account::ACTIVE,
			// SPECIAL(user) ne se peuple pas hors session web
			'createdBy' => \user\User::model()->select(['id'])->sort(['id' => SORT_ASC])->get(),
		]);

		// Sans build() : le test pose la TVA de départ telle qu'il la veut, y compris une TVA incohérente que build()
		// refuserait, l'état d'un compte écrit avant ces contrôles ; seule la route qui suit doit la juger
		AccountLib::create($eAccount);

		return AccountLib::getById($eAccount['id']);

	}

	/**
	 * La route telle que le navigateur l'appelle, sous l'administrateur de F5. Rend la classe de l'action levée,
	 * suivie du nom du refus pour un `FailAction`, ou la classe d'une exception qui n'est pas une action, pour
	 * faire échouer l'assertion au lieu d'interrompre le fichier.
	 */
	private function executePage(string $method, string $path, array $input): string {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\User::model()->select(\user\User::getSelection())->whereEmail('decor.f5.admin@example.org')->get());

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, $method);

		$input = array_map(strval(...), $input);
		$request = $input + ['structure' => (string)static::STRUCTURE];

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [[], $input, $request];

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, $path), new \stdClass());
			return 'aucune action';
		} catch(\FailAction $action) {
			$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action);
			return \FailAction::class.' '.(is_string($fail) ? $fail : $fail->getLast());
		} catch(\Action $action) {
			return get_class($action);
		} catch(\Throwable $exception) {
			return get_class($exception).' '.$exception->getMessage();
		} finally {
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
			\user\ConnectionLib::setOnline($eUserInitial);
		}

	}

}
?>
