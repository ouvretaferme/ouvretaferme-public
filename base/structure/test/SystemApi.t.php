<?php
namespace structure;

/**
 * Test bout-en-bout de l'API publique structure\System (base/structure/api/System_0_1beta.a.php).
 *
 * Ressource unique par structure : pas de liste, pas de création, pas de suppression, et la route
 * ne porte pas d'id.
 *
 * Lancement : dev/test package=structure file=SystemApi
 */
class SystemApiTest extends \dev\ApiTest {

	protected function getTransactionModel(): \ModuleModel {
		return new SystemModel();
	}

	public function tearDown(): void {

		parent::tearDown();

		// Le verrou est statique : laissé posé, il jouerait pour les fichiers lancés ensuite.
		\util\CurlLib::setLocked(FALSE);

	}

	public function testRead(): void {

		$eSystem = SystemLib::getByStructure($this->eStructure);

		$response = $this->callApi('GET', 'system');

		$this->assertEquals(200, $response['status']);
		$this->assertEquals($eSystem['id'], $response['body']['id'] ?? NULL);
		$this->assertEquals($eSystem['soil'], $response['body']['soil'] ?? NULL);

	}

	public function testReadExposesNothingElse(): void {

		$response = $this->callApi('GET', 'system');

		$this->assertEquals([
			'id',
			'place', 'placeLngLat', 'totalArea', 'altitude', 'soil', 'ph',
			'hrFarmer', 'hrEmployee', 'hrOther',
			'sellingDirect', 'sellingSemi', 'sellingLong'
		], array_keys($response['body']));

	}

	public function testStandaloneUpdate(): void {

		$update = $this->callApi('PUT', 'system', body: [
			'properties' => ['altitude', 'ph'],
			'altitude' => 320,
			'ph' => 6.5
		]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals(320, $update['body']['altitude'] ?? NULL);
		$this->assertEquals(6.5, $update['body']['ph'] ?? NULL);

		$eSystem = SystemLib::getByStructure($this->eStructure);

		$this->assertEquals(320, $eSystem['altitude']);

	}

	/**
	 * La position s'envoie telle qu'elle se lit, une liste de deux nombres, et s'enregistre, une coordonnée en texte
	 * convertie. Un texte qui n'est pas une position est refusé et laisse l'enregistrée.
	 */
	public function testPlaceIsWrittenAsItIsRead(): void {

		// La commune se déduit du point par geo.api.gouv.fr : coupé, l'appel échoue sans attendre
		\util\CurlLib::setLocked(TRUE);

		$put = fn(mixed $placeLngLat, ?string $place = 'Gap') => $this->callApi('PUT', 'system', body: [
			'properties' => ['place', 'placeLngLat'],
			'place' => $place,
			'placeLngLat' => $placeLngLat
		]);

		$update = $put([6.08, 44.56]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals([6.08, 44.56], $update['body']['placeLngLat'] ?? NULL);

		$this->assertEquals(200, $put(['5.94', '44.2'])['status'], 'une coordonnée en texte');
		$this->assertEquals([5.94, 44.2], SystemLib::getByStructure($this->eStructure)['placeLngLat']);

		foreach(['Gap', NULL] as $place) {

			$refused = $put('Gap', $place);

			$this->assertEquals(400, $refused['status'], 'un texte, lieu '.var_export($place, TRUE));
			$this->assertEquals(['System::placeLngLat.check'], array_column($refused['body'], 'code'));
			$this->assertEquals([AlertUi::getError('System::placeLngLat.check', [])], array_column($refused['body'], 'message'), 'le refus dit ce que la position attend');

			foreach([['x'], [3.13], [3.13, 95]] as $malformed) {

				$refused = $put($malformed, $place);

				$this->assertEquals(400, $refused['status'], json_encode($malformed).', lieu '.var_export($place, TRUE));
				$this->assertEquals(['System::placeLngLat.check'], array_column($refused['body'], 'code'), json_encode($malformed).' : le lieu n\'est pas en cause, lieu '.var_export($place, TRUE));

			}

		}

		$this->assertEquals([5.94, 44.2], $this->callApi('GET', 'system')['body']['placeLngLat'] ?? NULL, 'la position enregistrée reste');

		$this->assertEquals(200, $put(NULL, NULL)['status']);
		$this->assertEquals(NULL, SystemLib::getByStructure($this->eStructure)['placeLngLat'], 'sans lieu, plus de position');

	}

	/** Une position ne vaut qu'avec le lieu qu'elle situe : sans lui, l'effacer derrière un 200 cacherait sa perte. */
	public function testPlaceLngLatWithoutPlaceIsRefused(): void {

		\util\CurlLib::setLocked(TRUE);

		$put = fn(mixed $place, mixed $placeLngLat) => $this->callApi('PUT', 'system', body: [
			'properties' => ['place', 'placeLngLat'],
			'place' => $place,
			'placeLngLat' => $placeLngLat
		]);

		$getPlace = function(): array {
			$eSystem = SystemLib::getByStructure($this->eStructure);
			return [$eSystem['place'], $eSystem['placeLngLat']];
		};

		$this->assertEquals(200, $put('Gap', [6.08, 44.56])['status']);
		$this->assertEquals(['Gap', [6.08, 44.56]], $getPlace());

		foreach([NULL, ''] as $place) {

			$refused = $put($place, [5.94, 44.2]);

			$this->assertEquals(400, $refused['status'], 'lieu '.var_export($place, TRUE));
			$this->assertEquals(['System::placeLngLat.unavailable'], array_column($refused['body'], 'code'), 'lieu '.var_export($place, TRUE));
			$this->assertEquals([AlertUi::getError('System::placeLngLat.unavailable', [])], array_column($refused['body'], 'message'));
			$this->assertEquals(['Gap', [6.08, 44.56]], $getPlace(), 'le lieu et la position enregistrés restent');

		}

		$this->assertEquals(200, $put(NULL, [6.08, 44.56])['status'], 'le corps relu, dont seul le lieu passe à null');
		$this->assertEquals([NULL, NULL], $getPlace(), 'la position part avec le lieu');

		$this->assertEquals(400, $put(NULL, [6.08, 44.56])['status'], 'sur une structure sans lieu, la même position est neuve');

		foreach([NULL, ''] as $placeLngLat) {
			$this->assertEquals(200, $put(NULL, $placeLngLat)['status'], 'position '.var_export($placeLngLat, TRUE));
		}

		$refused = $put(['Gap'], [6.08, 44.56]);

		$this->assertEquals(400, $refused['status']);
		$this->assertEquals(['System::place.check'], array_column($refused['body'], 'code'), 'un lieu illisible est seul en cause, la position est juste');

	}

	/** Le corps que rend GET se renvoie tel quel, que la structure ait un lieu ou non. */
	public function testReadBodyIsWrittenBack(): void {

		\util\CurlLib::setLocked(TRUE);

		foreach([['Gap', [6.08, 44.56]], [NULL, NULL]] as [$place, $placeLngLat]) {

			System::model()
				->whereStructure($this->eStructure)
				->update([
					'place' => $place,
					'placeLngLat' => $placeLngLat
				]);

			$body = $this->callApi('GET', 'system')['body'];

			$this->assertEquals([$place, $placeLngLat], [$body['place'], $body['placeLngLat']]);

			unset($body['id']);

			$update = $this->callApi('PUT', 'system', body: $body);

			$this->assertEquals(200, $update['status'], 'lieu '.var_export($place, TRUE).' : '.json_encode($update['body']));
			$this->assertEquals($body, array_diff_key($update['body'], ['id' => TRUE]));

		}

	}

	/** Le formulaire garde le point du lieu qu'on vient d'effacer : lui répondre une erreur bloquerait l'enregistrement. */
	public function testScreenErasesPlaceLngLatWithPlace(): void {

		$eSystem = SystemLib::getByStructure($this->eStructure);

		foreach([
			[['place' => '', 'placeLngLat' => '[5.94,44.2]'], [NULL, NULL]],
			[['place' => '', 'placeLngLat' => ''], [NULL, NULL]],
			[['place' => 'Gap', 'placeLngLat' => '[6.08,44.56]'], ['Gap', [6.08, 44.56]]]
		] as [$input, $expected]) {

			$fw = new \FailWatch();

			$eSystem->build(['place', 'placeLngLat'], $input, new \PropertyList('update'));

			$this->assertTrue($fw->ok(), json_encode($input));
			$this->assertEquals($expected, [$eSystem['place'], $eSystem['placeLngLat']], json_encode($input));

		}

	}

	/** La répartition des circuits de vente doit faire 100 %. */
	public function testSellingRepartitionMustSumTo100(): void {

		$response = $this->callApi('PUT', 'system', body: [
			'properties' => ['sellingDirect', 'sellingSemi', 'sellingLong'],
			'sellingDirect' => 50,
			'sellingSemi' => 30,
			'sellingLong' => 30
		]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('resource_error', $response['body'][0]['type'] ?? NULL);

		$valid = $this->callApi('PUT', 'system', body: [
			'properties' => ['sellingDirect', 'sellingSemi', 'sellingLong'],
			'sellingDirect' => 50,
			'sellingSemi' => 30,
			'sellingLong' => 20
		]);

		$this->assertEquals(200, $valid['status']);
		$this->assertEquals(50, $valid['body']['sellingDirect'] ?? NULL);

	}

	/** Les trois parts sont groupées : en modifier une seule doit être refusé. */
	public function testSellingPartialGroupIsRejected(): void {

		$response = $this->callApi('PUT', 'system', body: [
			'properties' => ['sellingDirect'],
			'sellingDirect' => 100
		]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('property_together', $response['body'][0]['code'] ?? NULL);

	}

	/**
	 * productionsList sort des propriétés modifiables quand l'origine est l'API : son callback lit
	 * $_POST, qui n'existe pas sur un appel JSON.
	 */
	public function testProductionsListIsNotWritable(): void {

		$this->assertFalse(in_array('productionsList', SystemLib::getPropertiesUpdate('api')));
		$this->assertTrue(in_array('productionsList', SystemLib::getPropertiesUpdate()));

		$response = $this->callApi('PUT', 'system', body: [
			'properties' => ['productionsList'],
			'productionsList' => []
		]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('property_not_allowed', $response['body'][0]['code'] ?? NULL, 'une propriété que le module décrit est connue, refusée comme non modifiable');

	}

	public function testWriteRoutesAreNotExposed(): void {

		foreach([['POST', 'system', 405, 'method_not_allowed'], ['DELETE', 'system', 405, 'method_not_allowed'], ['GET', 'systemList', 404, 'unknown_route']] as [$method, $route, $status, $code]) {

			$response = $this->callApi($method, $route);

			$this->assertEquals($status, $response['status']);
			$this->assertEquals($code, $response['body'][0]['code'] ?? NULL);

		}

	}

}
?>
