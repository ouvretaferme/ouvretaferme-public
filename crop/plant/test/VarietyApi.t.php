<?php
namespace plant;

/**
 * Test bout-en-bout de l'API publique plant\Variety (crop/plant/api/Variety_0_1beta.a.php),
 * via \ApiRoute::run() (cf \dev\ApiTest pour le principe : bypass OAuth + mock php://input).
 *
 * L'espèce et la variété lues sont celles du décor (`PlantFixtureTest`), posées dans la
 * transaction de la méthode ; la liste ne s'affirme que sur la variété que le cas a posée.
 *
 * Lancement : dev/test package=plant file=VarietyApi
 */
class VarietyApiTest extends PlantFixtureTest {

	public function testList(): void {

		$eVariety = $this->getVariety();

		$response = $this->callApi('GET', 'plantVarietyList', get: ['start' => 1, 'limit' => 20]);

		$this->assertEquals(200, $response['status']);
		$this->assertTrue(array_key_exists('count', $response['body']));
		$this->assertTrue(array_key_exists('list', $response['body']));

		$filtered = $this->callApi('GET', 'plantVarietyList', get: ['ids' => [$eVariety['id']]]);

		$this->assertEquals(200, $filtered['status']);
		$this->assertEquals(1, $filtered['body']['count']);
		$this->assertEquals([$eVariety['id']], array_column($filtered['body']['list'], 'id'), 'la variété du décor est dans la liste');

	}

	public function testCreate(): void {

		$ePlant = $this->createPlant();

		$create = $this->callApi('POST', 'plantVariety', body: [
			'plant' => $ePlant['id'],
			'name' => 'Test API Variety',
			'supplierSeed' => NULL,
			'supplierPlant' => NULL,
			'weightSeed1000' => NULL,
			'numberPlantKilogram' => NULL
		]);

		$this->assertEquals(201, $create['status']);
		$this->assertEquals('Test API Variety', $create['body']['name'] ?? NULL);
		$this->assertEquals($ePlant['id'], $create['body']['plant'] ?? NULL);
		$this->assertTrue(($create['body']['id'] ?? NULL) > 0);

	}

	/**
	 * 'plant' fait partie de VarietyLib::getPropertiesCreate() (cf commit "Fix Api create() variety")
	 * et Variety::build() le vérifie via 'plant.check' : sans lui, la création doit être rejetée
	 * plutôt que de planter avec une \ElementException (bug initial de Variety_0_1betaApi::getNewElement()).
	 */
	public function testCreateMissingPlantIsRejected(): void {

		$response = $this->callApi('POST', 'plantVariety', body: [
			'name' => 'Test API Variety',
			'supplierSeed' => NULL,
			'supplierPlant' => NULL,
			'weightSeed1000' => NULL,
			'numberPlantKilogram' => NULL
		]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('resource_error', $response['body'][0]['type'] ?? NULL);

	}

	public function testReadUpdateDelete(): void {

		$eVariety = $this->getVariety();

		$id = $eVariety['id'];

		$read = $this->callApi('GET', 'plantVariety/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $read['status']);
		$this->assertEquals($eVariety['name'], $read['body']['name'] ?? NULL);
		$this->assertEquals($eVariety['plant']['id'], $read['body']['plant'] ?? NULL);

		// Les sept propriétés de VarietyLib::getPropertiesUpdate() sont envoyées. Une modification complète exige chacune
		// de celles que la lecture rend, et `unit`, qu'aucune ne rend, peut manquer (`dev:ApiWriteOnly`).
		$update = $this->callApi('PUT', 'plantVariety/{id}', body: [
			'name' => 'Test API Variety 2',
			'supplierSeed' => NULL,
			'supplierPlant' => NULL,
			'weightSeed1000' => 3.5,
			'numberPlantKilogram' => 100,
			'unit' => 'seed',
			'stock' => 42
		], get: ['id' => $id]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals('Test API Variety 2', $update['body']['name'] ?? NULL);
		$this->assertEquals(100, $update['body']['numberPlantKilogram'] ?? NULL);

		// `stock` se relit : c'est ce que l'exposer veut dire.
		$this->assertEquals(42, $update['body']['stock'] ?? NULL);

		$delete = $this->callApi('DELETE', 'plantVariety/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $delete['status']);

		$readAfterDelete = $this->callApi('GET', 'plantVariety/{id}', get: ['id' => $id]);

		$this->assertEquals(404, $readAfterDelete['status']);
		$this->assertEquals('not_found', $readAfterDelete['body'][0]['code'] ?? NULL);

	}

	public function testNotFound(): void {

		$response = $this->callApi('GET', 'plantVariety/{id}', get: ['id' => 999999999]);

		$this->assertEquals(404, $response['status']);
		$this->assertEquals('api_error', $response['body'][0]['type'] ?? NULL);
		$this->assertEquals('not_found', $response['body'][0]['code'] ?? NULL);

	}

	public function testValidationError(): void {

		$response = $this->callApi('POST', 'plantVariety', body: [
			'name' => '',
			'supplierSeed' => NULL,
			'supplierPlant' => NULL,
			'weightSeed1000' => NULL,
			'numberPlantKilogram' => NULL
		]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('resource_error', $response['body'][0]['type'] ?? NULL);

	}

	/**
	 * `unit` dit dans quelle unité le stock est envoyé, et l'API convertit comme le formulaire.
	 *
	 * Le stock se range toujours en graines. Envoyé en grammes, il est divisé par le poids de
	 * mille graines : 42 g pour un poids de 3,5 g / 1000 font 12 000 graines. C'est la seule
	 * raison d'être de `unit`, et la preuve que l'exposer sert à autre chose qu'à satisfaire
	 * `convertProperties()`.
	 *
	 * ⚠️ La conversion remplace le cast au lieu de le suivre (`module/Variety.e.php:98`) :
	 * convertir un entier déjà arrondi ferait tomber à zéro un demi-gramme de tomate, qui vaut
	 * pourtant cent cinquante graines.
	 */
	public function testStockConvertsFromTheGivenUnit(): void {

		$ePlant = $this->createPlant();

		$create = $this->callApi('POST', 'plantVariety', body: [
			'plant' => $ePlant['id'],
			'name' => 'Test API Variety stock',
			'supplierSeed' => NULL,
			'supplierPlant' => NULL,
			'weightSeed1000' => 3.5,
			'numberPlantKilogram' => NULL
		]);

		$id = $create['body']['id'];

		$body = [
			'name' => 'Test API Variety stock',
			'supplierSeed' => NULL,
			'supplierPlant' => NULL,
			'weightSeed1000' => 3.5,
			'numberPlantKilogram' => NULL,
			'unit' => 'seed',
			'stock' => 42
		];

		$seed = $this->callApi('PUT', 'plantVariety/{id}', body: $body, get: ['id' => $id]);

		$this->assertEquals(200, $seed['status']);
		$this->assertEquals(42, $seed['body']['stock'] ?? NULL);

		$gram = $this->callApi('PUT', 'plantVariety/{id}', body: ['unit' => 'gram'] + $body, get: ['id' => $id]);

		$this->assertEquals(200, $gram['status']);
		$this->assertEquals(12000, $gram['body']['stock'] ?? NULL);

		// 1 g pour 3,5 g les mille graines font 285,7 graines : la conversion garde 285
		$gramPartial = $this->callApi('PUT', 'plantVariety/{id}', body: ['unit' => 'gram', 'stock' => 1] + $body, get: ['id' => $id]);

		$this->assertEquals(200, $gramPartial['status']);
		$this->assertEquals(285, $gramPartial['body']['stock'] ?? NULL);

		// Et le pendant qui prouve que le contrôle sait refuser : une unité inconnue est rejetée.
		$wrong = $this->callApi('PUT', 'plantVariety/{id}', body: ['unit' => 'kilogram'] + $body, get: ['id' => $id]);

		$this->assertEquals(400, $wrong['status']);

	}

	/**
	 * Une mise à jour partielle qui porte `stock` sans `unit` envoie des graines, l'unité que rend la lecture : une valeur
	 * lue se renvoie telle quelle, même quand le poids de mille graines de la variété permettrait de la convertir.
	 *
	 * Le lanceur ne fait pas échouer la passe sur un avertissement PHP : les deux cas les comptent après chaque envoi.
	 */
	public function testStockWithoutUnitIsInSeeds(): void {

		$id = $this->getVariety()['id'];

		$this->assertEquals(200, $this->updatePartially($id, ['weightSeed1000' => 3.5])['status']);

		$cases = [
			'sans unité' => [['stock' => 42], 42],
			'en grammes' => [['unit' => 'gram', 'stock' => 42], 12000],
			'la valeur que la lecture vient de rendre, sans unité' => [['stock' => 12000], 12000],
			'unité à null' => [['unit' => NULL, 'stock' => 43], 43],
		];

		foreach($cases as $label => [$body, $stock]) {

			$update = $this->updatePartially($id, $body);

			$this->assertEquals(200, $update['status'], $label.' : '.json_encode($update['body']));
			$this->assertEquals($stock, $this->callApi('GET', 'plantVariety/{id}', get: ['id' => $id])['body']['stock'] ?? NULL, $label.', relu');
			$this->assertEquals(0, $update['warnings'], $label.', aucun avertissement PHP');

		}

	}

	/**
	 * Une unité refusée ne donne que son refus : la valeur envoyée dans cette unité ne se juge pas en graines. Des grammes
	 * sans poids de mille graines ne se convertissent pas.
	 */
	public function testStockIsRefusedForOneReason(): void {

		$id = $this->getVariety()['id'];

		$this->assertEquals(200, $this->updatePartially($id, ['stock' => 42])['status']);

		$cases = [
			'unité inconnue' => [['unit' => 'kilogram', 'stock' => 0.5], 'Variety::unit.check'],
			'grammes sans poids de mille graines' => [['unit' => 'gram', 'stock' => 42], 'Variety::stock.cast'],
			'texte sans unité' => [['stock' => 'x'], 'Variety::stock.check'],
		];

		foreach($cases as $label => [$body, $code]) {

			$update = $this->updatePartially($id, $body);

			$this->assertEquals(400, $update['status'], $label.' : '.json_encode($update['body']));
			$this->assertEquals([$code], array_column($update['body'], 'code'), $label);
			$this->assertEquals(0, $update['warnings'], $label.', aucun avertissement PHP');

		}

		$this->assertEquals(42, $this->callApi('GET', 'plantVariety/{id}', get: ['id' => $id])['body']['stock'] ?? NULL, 'aucun refus n\'a rien écrit');

	}

	/**
	 * Une propriété de la modification que `properties` ne nomme pas et que la lecture ne rend pas (`unit`) est refusée, à `null`
	 * comme à une autre valeur : elle passait derrière un 200 sans être écrite. L'élément renvoyé tel qu'il est lu reste accepté.
	 */
	public function testUnreadPropertyIsNamedOrRefused(): void {

		$id = $this->getVariety()['id'];
		$read = $this->callApi('GET', 'plantVariety/{id}', get: ['id' => $id])['body'];

		$this->assertFalse(array_key_exists('unit', $read), 'la lecture ne rend pas unit');

		foreach([NULL, 'seed'] as $unit) {

			$refused = $this->callApi('PUT', 'plantVariety/{id}', body: ['properties' => ['name'], 'name' => 'Variété refusée', 'unit' => $unit], get: ['id' => $id]);

			$this->assertEquals([400, ['property_not_written']], [$refused['status'], array_column($refused['body'], 'code')], json_encode($unit).' : '.json_encode($refused['body']));
			$this->assertEquals('Cette requête n\'écrit pas la propriété unit, retirez-la du corps, ou nommez-la dans properties si elle est modifiable', $refused['body'][0]['message'] ?? NULL);

		}

		$this->assertEquals($read, $this->callApi('GET', 'plantVariety/{id}', get: ['id' => $id])['body'], 'le refus n\'écrit rien');

		$same = $this->callApi('PUT', 'plantVariety/{id}', body: ['properties' => ['name'], 'name' => 'Variété renommée'] + $read, get: ['id' => $id]);

		$this->assertEquals([200, 'Variété renommée'], [$same['status'], $same['body']['name'] ?? NULL], json_encode($same['body']));

	}

	/** @return array La réponse de la route, et sous `warnings` les avertissements PHP que l'envoi a levés. */
	private function updatePartially(int $id, array $body): array {

		$warnings = \dev\ErrorPhpLib::countErrors();

		$response = $this->callApi('PUT', 'plantVariety/{id}', body: ['properties' => array_keys($body)] + $body, get: ['id' => $id]);

		return $response + ['warnings' => \dev\ErrorPhpLib::countErrors() - $warnings];

	}

}
?>
