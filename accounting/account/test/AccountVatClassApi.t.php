<?php
namespace account;

/**
 * Le compte de TVA d'un numéro de compte, par l'API (`POST account`, `PUT account/{id}`), qui passe par le même
 * `build()` que l'écran : la cohérence entre la classe du compte et sa TVA, et la forme du numéro, s'y jugent
 * pareil (cf `AccountVatClass.t.php` pour l'écran).
 *
 * Le décor : F5, exercice ouvert, plan agricole. Tout se passe dans la transaction du test.
 *
 * Lancement : dev/test package=account file=AccountVatClassApi
 */
class AccountVatClassApiTest extends \dev\ApiTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	protected function getTransactionModel(): \ModuleModel {
		return new AccountModel();
	}

	public function testCreate(): void {

		$eFinancialYear = \financialYear\FinancialYearLib::getLastOpen();

		$body = [
			'financialYear' => $eFinancialYear['id'],
			'class' => $this->getUnusedClass($eFinancialYear),
			'description' => 'Achats de test API',
			'vatRate' => NULL,
			'thirdParty' => NULL,
		];

		$response = $this->callApi('POST', 'account', body: ['vatClass' => AccountSetting::VAT_SELL_CLASS_ACCOUNT] + $body);
		$this->assertEquals([400, 'Account::vatClass.consistency'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'un compte de charge refuse la TVA collectée');

		$response = $this->callApi('POST', 'account', body: ['vatClass' => '445);x();//'] + $body);
		$this->assertEquals([400, 'Account::vatClass.numeric'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'une valeur qui n\'est pas un numéro est refusée');

		$response = $this->callApi('POST', 'account', body: ['vatClass' => AccountSetting::VAT_BUY_CLASS_ACCOUNT] + $body);
		$this->assertEquals([201, AccountSetting::VAT_BUY_CLASS_ACCOUNT], [$response['status'], $response['body']['vatClass'] ?? NULL], 'la TVA déductible passe');

	}

	public function testUpdate(): void {

		$eFinancialYear = \financialYear\FinancialYearLib::getLastOpen();

		$create = $this->callApi('POST', 'account', body: [
			'financialYear' => $eFinancialYear['id'],
			'class' => $this->getUnusedClass($eFinancialYear),
			'description' => 'Achats de test API',
			'vatClass' => AccountSetting::VAT_BUY_CLASS_ACCOUNT,
			'vatRate' => NULL,
			'thirdParty' => NULL,
		]);

		$this->assertEquals(201, $create['status'], 'le compte de départ se crée');

		$id = $create['body']['id'];

		// Un PUT porte toutes les propriétés modifiables du compte (`AccountLib::getPropertiesUpdate()`)
		$body = [
			'thirdParty' => NULL,
			'status' => Account::ACTIVE,
			'journalCode' => NULL,
			'description' => 'Achats de test API',
			'vatRate' => NULL,
		];

		$response = $this->callApi('PUT', 'account/{id}', body: ['vatClass' => AccountSetting::VAT_SELL_CLASS_ACCOUNT] + $body, get: ['id' => $id]);
		$this->assertEquals([400, 'Account::vatClass.consistency'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'la modification refuse la TVA collectée sur un compte de charge');

		$response = $this->callApi('PUT', 'account/{id}', body: ['vatClass' => "445);document.title='x';//"] + $body, get: ['id' => $id]);
		$this->assertEquals([400, 'Account::vatClass.numeric'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'et une valeur qui n\'est pas un numéro');

		$this->assertEquals(AccountSetting::VAT_BUY_CLASS_ACCOUNT, Account::model()->whereId($id)->getValue('vatClass'), 'rien n\'est écrit');

		$response = $this->callApi('PUT', 'account/{id}', body: ['vatClass' => AccountSetting::VAT_BUY_CLASS_ACCOUNT] + $body, get: ['id' => $id]);
		$this->assertEquals(200, $response['status'], 'la TVA déductible relue passe');

	}

	/**
	 * Un compte dont la TVA incohérente précède les contrôles se renomme par l'API sans corriger sa TVA, et ne
	 * reçoit pas pour autant une autre valeur incohérente.
	 */
	public function testUpdateKeepsIncoherentVat(): void {

		$eFinancialYear = \financialYear\FinancialYearLib::getLastOpen();

		$eAccount = new Account([
			'financialYear' => $eFinancialYear,
			'class' => $this->getUnusedClass($eFinancialYear),
			'description' => 'Achats de test API',
			'visible' => TRUE,
			'custom' => TRUE,
			'vatClass' => AccountSetting::VAT_SELL_CLASS_ACCOUNT,
			'vatRate' => NULL,
			'status' => Account::ACTIVE,
			// SPECIAL(user) ne se peuple pas hors session web
			'createdBy' => \user\User::model()->select(['id'])->sort(['id' => SORT_ASC])->get(),
		]);

		// Sans build() : le compte porte la TVA incohérente d'avant les contrôles, que l'API ne pourrait plus poser
		AccountLib::create($eAccount);

		$body = [
			'thirdParty' => NULL,
			'status' => Account::ACTIVE,
			'journalCode' => NULL,
			'description' => 'Achats de test API renommés',
			'vatRate' => NULL,
		];

		$response = $this->callApi('PUT', 'account/{id}', body: ['vatClass' => AccountSetting::VAT_SELL_CLASS_ACCOUNT] + $body, get: ['id' => $eAccount['id']]);
		$this->assertEquals(200, $response['status'], 'le libellé change, la TVA déjà en base renvoyée telle quelle');
		$this->assertEquals('Achats de test API renommés', Account::model()->whereId($eAccount['id'])->getValue('description'), 'et s\'écrit');

		$response = $this->callApi('PUT', 'account/{id}', body: ['vatClass' => '445'] + $body, get: ['id' => $eAccount['id']]);
		$this->assertEquals(400, $response['status'], 'une autre TVA hors règle, saisie, est refusée');

	}

	private function getUnusedClass(\financialYear\FinancialYear $eFinancialYear): string {

		for($i = 10; $i < 100; $i++) {

			$class = '6019'.$i;

			if(Account::model()->whereClass($class)->whereFinancialYear($eFinancialYear)->exists() === FALSE) {
				return $class;
			}

		}

		throw new \Exception('Aucun numéro libre sous 6019');

	}

}
?>
