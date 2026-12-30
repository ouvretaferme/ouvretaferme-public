<?php
namespace thirdParty;

/**
 * Test bout-en-bout de l'API publique thirdParty\ThirdParty (accounting/thirdParty/api/ThirdParty_0_1beta.a.php),
 * via \ApiRoute::run() (cf \dev\ApiTest pour le principe : bypass OAuth + mock php://input).
 *
 * Lancement : dev/test package=thirdParty file=ThirdPartyApi
 */
class ThirdPartyApiTest extends \dev\ApiTest {

	protected function getTransactionModel(): \ModuleModel {
		return new ThirdPartyModel();
	}

	public function tearDown(): void {

		ThirdPartyLib::$directoryRequest = NULL;

		parent::tearDown();

	}

	/**
	 * Un tiers créé par l'API avec un SIRET, ou qui y reçoit son SIREN, est complété par l'annuaire comme à l'écran
	 * (`ThirdPartyLib::updateFromDirectoryAfterCommit()`). L'annuaire répond par `ThirdPartyLib::$directoryRequest`,
	 * aucun appel ne part.
	 */
	public function testTheDirectoryCompletesAThirdPartyOfTheApi(): void {

		$asked = [];

		ThirdPartyLib::$directoryRequest = function(array $params) use(&$asked): ?string {

			$asked[] = $params['q'];

			return json_encode(['results' => [[
				'siren' => $params['q'],
				'nom_complet' => 'SARL DE L\'ANNUAIRE',
				'nom_raison_sociale' => 'SARL DE L\'ANNUAIRE',
				'nature_juridique' => '5499',
				'statut_diffusion' => 'O',
				'siege' => ['siret' => $params['q'].'00010'],
				'dirigeants' => [],
			]]]);

		};

		$create = $this->callApi('POST', 'thirdParty', body: [
			'name' => 'Tiers annuaire API '.uniqid(),
			'legalName' => NULL,
			'siret' => '00000001800010',
			'siren' => NULL,
			'vatNumber' => NULL,
			'country' => NULL
		]);

		$this->assertEquals(201, $create['status']);
		$this->assertEquals(['000000018'], $asked, 'la création interroge l\'annuaire sur le SIREN du SIRET');
		$this->assertEquals(ThirdParty::LEGAL, ThirdParty::model()->whereId($create['body']['id'])->getValue('type'), 'et pose la nature');

		$create = $this->callApi('POST', 'thirdParty', body: [
			'name' => 'Tiers annuaire API sans SIREN '.uniqid(),
			'legalName' => NULL,
			'siret' => NULL,
			'siren' => NULL,
			'vatNumber' => NULL,
			'country' => NULL
		]);

		$this->assertEquals(['000000018'], $asked, 'un tiers sans SIREN n\'appelle rien');

		$update = $this->callApi('PUT', 'thirdParty/{id}', body: ['properties' => ['siren'], 'siren' => '000000026'], get: ['id' => $create['body']['id']]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals(['000000018', '000000026'], $asked, 'le SIREN posé par l\'API interroge l\'annuaire');
		$this->assertEquals(ThirdParty::LEGAL, ThirdParty::model()->whereId($create['body']['id'])->getValue('type'), 'et pose la nature');

	}

	public function testList(): void {

		$response = $this->callApi('GET', 'thirdPartyList', get: ['start' => 1, 'limit' => 20]);

		$this->assertEquals(200, $response['status']);
		$this->assertTrue(array_key_exists('count', $response['body']));
		$this->assertTrue(array_key_exists('list', $response['body']));

	}

	public function testCreateReadUpdateDelete(): void {

		$name = 'Tiers de test API '.uniqid();

		$create = $this->callApi('POST', 'thirdParty', body: [
			'name' => $name,
			'legalName' => NULL,
			'siret' => NULL,
			'siren' => NULL,
			'vatNumber' => NULL,
			'country' => NULL
		]);

		$this->assertEquals(201, $create['status']);
		$this->assertEquals($name, $create['body']['name'] ?? NULL);
		$this->assertTrue(($create['body']['id'] ?? NULL) > 0);
		$this->assertFalse(array_key_exists('createdAt', $create['body']));
		$this->assertFalse(array_key_exists('createdBy', $create['body']));

		$id = $create['body']['id'];

		$read = $this->callApi('GET', 'thirdParty/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $read['status']);
		$this->assertEquals($name, $read['body']['name'] ?? NULL);

		$nameUpdated = $name.' modifié';

		// country n'est pas dans ThirdPartyLib::getPropertiesUpdate('api') : non modifiable via l'API
		$update = $this->callApi('PUT', 'thirdParty/{id}', body: [
			'name' => $nameUpdated,
			'legalName' => NULL,
			'siret' => NULL,
			'siren' => NULL,
			'vatNumber' => NULL
		], get: ['id' => $id]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals($nameUpdated, $update['body']['name'] ?? NULL);

		$delete = $this->callApi('DELETE', 'thirdParty/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $delete['status']);

		$readAfterDelete = $this->callApi('GET', 'thirdParty/{id}', get: ['id' => $id]);

		$this->assertEquals(404, $readAfterDelete['status']);
		$this->assertEquals('not_found', $readAfterDelete['body'][0]['code'] ?? NULL);

	}

	/** Un tiers qu'une écriture nomme ne se supprime pas, et le refus dit la règle déclarée par la route. */
	public function testDeleteRefusesUsedThirdParty(): void {

		$create = $this->callApi('POST', 'thirdParty', body: [
			'name' => 'Tiers utilisé API '.uniqid(),
			'legalName' => NULL,
			'siret' => NULL,
			'siren' => NULL,
			'vatNumber' => NULL,
			'country' => NULL
		]);

		$id = $create['body']['id'];

		$eFinancialYear = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();

		$eOperation = new \journal\Operation([
			'financialYear' => $eFinancialYear,
			'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD_BILAN),
			'account' => \account\AccountLib::askByClass('401'),
			'accountNumber' => '401',
			'accountLabel' => \account\AccountLabelLib::pad('401'),
			'thirdParty' => new ThirdParty(['id' => $id]),
			'date' => $eFinancialYear['startDate'],
			'description' => 'Ligne du décor',
			'amount' => 10.0,
			'type' => \journal\Operation::CREDIT,
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
		]);
		$eOperation['occurredAt'] = $eOperation['date'];

		// Sans OperationLib ni build() : seule compte une écriture qui nomme le tiers, pas l'équilibre de sa pièce.
		\journal\Operation::model()->insert($eOperation);

		$delete = $this->callApi('DELETE', 'thirdParty/{id}', get: ['id' => $id]);

		$this->assertEquals(412, $delete['status']);
		$this->assertEquals('accept_delete', $delete['body'][0]['code'] ?? NULL);
		$this->assertEquals(DevObserverUi::apiRoutes()['DELETE thirdParty/{id}']['precondition']['accept_delete'], $delete['body'][0]['message'] ?? NULL);
		$this->assertTrue(ThirdParty::model()->whereId($id)->exists(), 'le tiers reste');

	}

	public function testSiretWithSpaces(): void {

		$siret = (string)random_int(10000000000000, 99999999999999);
		$siretSpaced = substr($siret, 0, 3).' '.substr($siret, 3, 3).' '.substr($siret, 6, 3).' '.substr($siret, 9);

		$create = $this->callApi('POST', 'thirdParty', body: [
			'name' => 'Tiers SIRET API '.uniqid(),
			'legalName' => NULL,
			'siret' => $siretSpaced,
			'siren' => NULL,
			'vatNumber' => NULL,
			'country' => NULL
		]);

		$this->assertEquals(201, $create['status']);
		$this->assertEquals($siret, $create['body']['siret'] ?? NULL);

		$list = $this->callApi('GET', 'thirdPartyList', get: ['start' => 1, 'limit' => 20, 'siret' => $siretSpaced]);

		$this->assertEquals(200, $list['status']);
		$this->assertEquals([$create['body']['id']], array_column($list['body']['list'] ?? [], 'id'));

	}

	/**
	 * Un SIREN compte 9 chiffres et un SIRET 14, une fois leurs espaces retirés : un SIRET écrit à la place du SIREN ne
	 * retrouverait le tiers ni à la réception d'une facture, ni à la lecture d'un justificatif.
	 */
	public function testMalformedSirenOrSiretIsRefused(): void {

		$name = 'Tiers mal formé API '.uniqid();
		$body = ['name' => $name, 'legalName' => NULL, 'siret' => NULL, 'siren' => NULL, 'vatNumber' => NULL, 'country' => NULL];

		$cases = [
			['siren', '12345678', 'huit chiffres'],
			['siren', '1234567890', 'dix chiffres'],
			['siren', '12345678A', 'une lettre'],
			['siren', '1234567-9', 'un tiret'],
			['siren', '12345678900011', 'un SIRET'],
			['siret', '1234567890001', 'treize chiffres'],
			['siret', '123456789', 'un SIREN'],
			['siret', '1234567890001A', 'une lettre'],
		];

		foreach($cases as [$property, $value, $case]) {

			$response = $this->callApi('POST', 'thirdParty', body: [$property => $value] + $body);

			$this->assertEquals([400, 'ThirdParty::'.$property.'.format'], [$response['status'], $response['body'][0]['code'] ?? NULL], $property.', '.$case.' : refusé');
			$this->assertFalse(($response['body'][0]['message'] ?? '') === '', $property.', '.$case.' : le refus a son message');

		}

		$this->assertFalse(ThirdParty::model()->whereName($name)->exists(), 'aucun refus n\'écrit de tiers');

		$siren = (string)random_int(100000000, 999999999);
		$sirenSpaced = substr($siren, 0, 3).' '.substr($siren, 3, 3).' '.substr($siren, 6);

		$create = $this->callApi('POST', 'thirdParty', body: ['siren' => $sirenSpaced] + $body);

		$this->assertEquals([201, $siren], [$create['status'], $create['body']['siren'] ?? NULL], 'le SIREN perd ses espaces');

		$update = $this->callApi('PUT', 'thirdParty/{id}', body: ['properties' => ['siren'], 'siren' => $siren.'00011'], get: ['id' => $create['body']['id']]);

		$this->assertEquals([400, 'ThirdParty::siren.format'], [$update['status'], $update['body'][0]['code'] ?? NULL], 'un SIRET à la place du SIREN : refusé');
		$this->assertEquals($siren, ThirdParty::model()->whereId($create['body']['id'])->getValue('siren'), 'le SIREN enregistré reste');

		$list = $this->callApi('GET', 'thirdPartyList', get: ['start' => 1, 'limit' => 20, 'siren' => $sirenSpaced]);

		$this->assertEquals([$create['body']['id']], array_column($list['body']['list'] ?? [], 'id'), 'la liste trouve le tiers par son SIREN écrit avec des espaces');

	}

	/**
	 * Un tiers enregistré avant la règle garde son numéro mal formé tant que personne ne le change, et le reste de sa
	 * fiche s'enregistre.
	 */
	public function testMalformedNumberAlreadyStoredIsKept(): void {

		foreach(['siren' => ['1234567', '7654321'], 'siret' => ['1234567890001', '1000987654321']] as $property => [$stored, $other]) {

			// Hors Lib : `build()` ne laisse plus écrire ce numéro
			$eThirdParty = new ThirdParty(['name' => 'Tiers ancien API '.uniqid(), $property => $stored]);

			ThirdParty::model()->insert($eThirdParty);

			$get = ['id' => $eThirdParty['id']];
			$legalName = 'Raison neuve '.uniqid();

			$kept = $this->callApi('PUT', 'thirdParty/{id}', body: ['properties' => ['legalName', $property], 'legalName' => $legalName, $property => $stored], get: $get);

			$this->assertEquals([200, $legalName, $stored], [$kept['status'], $kept['body']['legalName'] ?? NULL, $kept['body'][$property] ?? NULL], $property.' inchangé : le reste s\'enregistre');

			$changed = $this->callApi('PUT', 'thirdParty/{id}', body: ['properties' => [$property], $property => $other], get: $get);

			$this->assertEquals([400, 'ThirdParty::'.$property.'.format'], [$changed['status'], $changed['body'][0]['code'] ?? NULL], $property.' changé pour un autre mal formé : refus');

		}

	}

	public function testNotFound(): void {

		$response = $this->callApi('GET', 'thirdParty/{id}', get: ['id' => 999999999]);

		$this->assertEquals(404, $response['status']);
		$this->assertEquals('api_error', $response['body'][0]['type'] ?? NULL);
		$this->assertEquals('not_found', $response['body'][0]['code'] ?? NULL);

	}

	public function testValidationErrorDuplicateName(): void {

		$body = [
			'name' => 'Tiers en double API '.uniqid(),
			'legalName' => NULL,
			'siret' => NULL,
			'siren' => NULL,
			'vatNumber' => NULL,
			'country' => NULL
		];

		$this->assertEquals(201, $this->callApi('POST', 'thirdParty', body: $body)['status']);

		$response = $this->callApi('POST', 'thirdParty', body: $body);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('resource_error', $response['body'][0]['type'] ?? NULL);

	}

	/** Le nom normalisé suit un renommage comme une création (glaçon G1, gestion#C7). */
	public function testRenameRecalculatesNormalizedName(): void {

		$create = $this->callApi('POST', 'thirdParty', body: [
			'name' => 'Boulangerie Dupont '.uniqid(),
			'legalName' => NULL,
			'siret' => NULL,
			'siren' => NULL,
			'vatNumber' => NULL,
			'country' => NULL
		]);

		$this->assertEquals(201, $create['status']);

		$name = 'Fromagerie Martin '.uniqid();

		$update = $this->callApi('PUT', 'thirdParty/{id}', body: ['properties' => ['name'], 'name' => $name], get: ['id' => $create['body']['id']]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals(ThirdPartyLib::normalizeName($name), ThirdParty::model()->whereId($create['body']['id'])->getValue('normalizedName'), 'les mots du nouveau nom');

	}

}
?>
