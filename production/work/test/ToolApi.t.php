<?php
namespace work;

/**
 * Test bout-en-bout de l'API publique work\Tool (production/work/api/Tool_0_1beta.a.php),
 * via \ApiRoute::run() (cf \dev\ApiTest pour le principe : bypass OAuth + mock php://input).
 *
 * Lancement : dev/test package=work file=ToolApi
 */
class ToolApiTest extends \dev\ApiTest {

	protected function getTransactionModel(): \ModuleModel {
		return new ToolModel();
	}

	public function testList(): void {

		$response = $this->callApi('GET', 'toolList', get: ['start' => 1, 'limit' => 20]);

		$this->assertEquals(200, $response['status']);
		$this->assertTrue(array_key_exists('count', $response['body']));
		$this->assertTrue(array_key_exists('list', $response['body']));

	}

	public function testCreateReadUpdateDelete(): void {

		// action/routineName/routineValue NULL : outil "libre", pas rattaché à une routine standalone
		// (cf Tool::isStandaloneRoutine()) -> ToolLib::getPropertiesUpdate() retombe sur getPropertiesCreate().
		$create = $this->callApi('POST', 'tool', body: [
			'name' => 'Test API Tool',
			'action' => NULL,
			'stock' => 10,
			'comment' => NULL,
			'routineName' => NULL,
			'routineValue' => NULL
		]);

		$this->assertEquals(201, $create['status']);
		$this->assertEquals('Test API Tool', $create['body']['name'] ?? NULL);
		$this->assertTrue(($create['body']['id'] ?? NULL) > 0);

		$id = $create['body']['id'];

		$read = $this->callApi('GET', 'tool/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $read['status']);
		$this->assertEquals('Test API Tool', $read['body']['name'] ?? NULL);

		$update = $this->callApi('PUT', 'tool/{id}', body: [
			'name' => 'Test API Tool 2',
			'action' => NULL,
			'stock' => 20,
			'comment' => 'Updated',
			'routineName' => NULL,
			'routineValue' => NULL
		], get: ['id' => $id]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals('Test API Tool 2', $update['body']['name'] ?? NULL);
		$this->assertEquals(20, $update['body']['stock'] ?? NULL);

		$delete = $this->callApi('DELETE', 'tool/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $delete['status']);

		$readAfterDelete = $this->callApi('GET', 'tool/{id}', get: ['id' => $id]);

		$this->assertEquals(404, $readAfterDelete['status']);
		$this->assertEquals('not_found', $readAfterDelete['body'][0]['code'] ?? NULL);

	}

	/** Un matériel supprimé que des interventions citent garde sa ligne, et se lit encore : il ne se modifie plus. */
	public function testDeletedToolIsNotUpdated(): void {

		$body = [
			'name' => 'Test API Tool supprimé',
			'action' => NULL,
			'stock' => 10,
			'comment' => NULL,
			'routineName' => NULL,
			'routineValue' => NULL
		];

		$create = $this->callApi('POST', 'tool', body: $body);

		$this->assertEquals(201, $create['status']);

		$id = $create['body']['id'];

		$update = $this->callApi('PUT', 'tool/{id}', body: ['stock' => 20] + $body, get: ['id' => $id]);
		$this->assertEquals(200, $update['status'], 'un matériel actif se modifie : '.json_encode($update['body']));

		// En direct : ToolLib::delete() ne pose ce statut que sur un matériel cité ailleurs, et la fiche refuse de le poster.
		Tool::model()
			->whereId($id)
			->update(['status' => Tool::DELETED]);

		$update = $this->callApi('PUT', 'tool/{id}', body: ['stock' => 30] + $body, get: ['id' => $id]);

		$this->assertEquals(412, $update['status']);
		$this->assertEquals('accept_update', $update['body'][0]['code'] ?? NULL);
		$this->assertEquals(20, Tool::model()->whereId($id)->getValue('stock'), 'le stock d\'un matériel supprimé est réécrit');

	}

	/**
	 * Tool_0_1betaApi::getStandalonePropertiesUpdate() groupe ['routineName', 'routineValue'] : un PUT
	 * "standalone" (body['properties'] renseigné) doit pouvoir mettre à jour un champ hors groupe seul
	 * (ici 'name'), sans toucher aux autres champs déjà en base (ex. 'stock').
	 */
	public function testStandaloneUpdateSingleField(): void {

		$create = $this->callApi('POST', 'tool', body: [
			'name' => 'Test API Tool',
			'action' => NULL,
			'stock' => 10,
			'comment' => NULL,
			'routineName' => NULL,
			'routineValue' => NULL
		]);

		$id = $create['body']['id'];

		$update = $this->callApi('PUT', 'tool/{id}', body: [
			'properties' => ['name'],
			'name' => 'Test API Tool Renamed Alone'
		], get: ['id' => $id]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals('Test API Tool Renamed Alone', $update['body']['name'] ?? NULL);
		$this->assertEquals(10, $update['body']['stock'] ?? NULL);

	}

	/**
	 * 'routineName' et 'routineValue' sont groupés : un PUT standalone qui n'en cite qu'un seul doit
	 * être rejeté (les deux doivent être mis à jour ensemble), cf ModuleApi::validateStandalonePropertiesUpdate().
	 */
	public function testStandaloneUpdateGroupPartialIsRejected(): void {

		$create = $this->callApi('POST', 'tool', body: [
			'name' => 'Test API Tool',
			'action' => NULL,
			'stock' => 10,
			'comment' => NULL,
			'routineName' => NULL,
			'routineValue' => NULL
		]);

		$id = $create['body']['id'];

		$response = $this->callApi('PUT', 'tool/{id}', body: [
			'properties' => ['routineName'],
			'routineName' => NULL
		], get: ['id' => $id]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('api_error', $response['body'][0]['type'] ?? NULL);
		$this->assertEquals('property_together', $response['body'][0]['code'] ?? NULL);

	}

	/**
	 * Une propriété absente de ToolLib::getPropertiesUpdate() (ex. 'status', qui n'est modifiable par
	 * aucun chemin de l'API) doit être rejetée en standalone, pas silencieusement acceptée ou ignorée.
	 */
	public function testStandaloneUpdateUnknownPropertyIsRejected(): void {

		$create = $this->callApi('POST', 'tool', body: [
			'name' => 'Test API Tool',
			'action' => NULL,
			'stock' => 10,
			'comment' => NULL,
			'routineName' => NULL,
			'routineValue' => NULL
		]);

		$id = $create['body']['id'];

		$response = $this->callApi('PUT', 'tool/{id}', body: [
			'properties' => ['status'],
			'status' => 'inactive'
		], get: ['id' => $id]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('api_error', $response['body'][0]['type'] ?? NULL);
		$this->assertEquals('property_not_allowed', $response['body'][0]['code'] ?? NULL);

	}

	/**
	 * La taille d'un plateau de semis vit dans `routineValue` (`RoutineLib::checkTray()`) : un client qui relit le
	 * plateau puis le renvoie tel quel la garde, et un PUT qui ne donne que les mottes la remplace par la taille par
	 * défaut, `routineValue` étant remplacé en entier comme pour toute routine.
	 */
	public function testTraySizeRoundTrip(): void {

		$eAction = ActionLib::getByStructure($this->eStructure, fqn: ACTION_SEMIS_PEPINIERE);

		if($this->assertDecorPresent($eAction->notEmpty(), 'l\'action Semis en pépinière de la structure de l\'API') === FALSE) {
			return;
		}

		$create = $this->callApi('POST', 'tool', body: [
			'name' => 'Test API plateau',
			'action' => $eAction['id'],
			'stock' => NULL,
			'comment' => NULL,
			'routineName' => 'tray',
			'routineValue' => ['value' => 77, 'length' => 53, 'width' => 31]
		]);

		$this->assertEquals(201, $create['status']);
		// MySQL range les clés d'un JSON à sa façon : la valeur se compare clés triées
		$sorted = function(array $values): array {
			ksort($values);
			return $values;
		};

		$this->assertEquals(['length' => 53, 'value' => 77, 'width' => 31], $sorted($create['body']['routineValue']));

		$id = $create['body']['id'];

		$read = $this->callApi('GET', 'tool/{id}', get: ['id' => $id]);

		$update = $this->callApi('PUT', 'tool/{id}', body: [
			'name' => $read['body']['name'],
			'action' => $read['body']['action'],
			'stock' => $read['body']['stock'],
			'comment' => $read['body']['comment'],
			'routineName' => $read['body']['routineName'],
			'routineValue' => $read['body']['routineValue']
		], get: ['id' => $id]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals(['length' => 53, 'value' => 77, 'width' => 31], $sorted($update['body']['routineValue']), 'renvoyé tel quel, le plateau garde sa taille');

		$half = $this->callApi('PUT', 'tool/{id}', body: [
			'properties' => ['routineName', 'routineValue'],
			'routineName' => 'tray',
			'routineValue' => ['value' => 77, 'length' => 53]
		], get: ['id' => $id]);

		$this->assertEquals(400, $half['status'], 'une longueur sans largeur est refusée');

		$mottes = $this->callApi('PUT', 'tool/{id}', body: [
			'properties' => ['routineName', 'routineValue'],
			'routineName' => 'tray',
			'routineValue' => ['value' => 104]
		], get: ['id' => $id]);

		$this->assertEquals(200, $mottes['status']);
		$this->assertEquals(['length' => \work\Tool::TRAY_LENGTH_DEFAULT, 'value' => 104, 'width' => \work\Tool::TRAY_WIDTH_DEFAULT], $sorted($mottes['body']['routineValue'] ?? []), 'les mottes seules ramènent la taille par défaut');

	}

	/**
	 * Un matériel sans type qui devient un produit déjà enregistré sous la même AMM rejoint ce produit et s'efface
	 * (`ToolLib::update()`). La réponse rend le produit qui reste, tel qu'il était : relue sous l'ancien identifiant,
	 * elle disait introuvable alors que la réunion était faite.
	 */
	public function testToolMergedIntoProductReturnsTheProduct(): void {

		if(($decor = $this->getPhytoDecor()) === NULL) {
			return;
		}

		[$eAction, [$amm, $ammNew]] = $decor;

		$product = $this->callApi('POST', 'tool', body: ['stock' => 4, 'comment' => 'Observation du produit'] + $this->getPhytoBody('Test API produit', $eAction, $amm, 3.0));
		$this->assertEquals([201, 4, 'Observation du produit'], [$product['status'], $product['body']['stock'] ?? NULL, $product['body']['comment'] ?? NULL], 'le produit du décor : '.json_encode($product['body']));

		$cases = [
			'PUT entier' => [200, fn(int $id, string $name) => $this->callApi('PUT', 'tool/{id}', body: ['stock' => 12, 'comment' => 'Observation envoyée'] + $this->getPhytoBody($name.' renommé', $eAction, $amm, 5.0), get: ['id' => $id])],
			'PUT partiel' => [200, fn(int $id, string $name) => $this->callApi('PUT', 'tool/{id}', body: ['properties' => ['routineName', 'routineValue']] + array_intersect_key($this->getPhytoBody($name, $eAction, $amm, 5.0), ['routineName' => TRUE, 'routineValue' => TRUE]), get: ['id' => $id])],
			'POST du même nom' => [201, fn(int $id, string $name) => $this->callApi('POST', 'tool', body: $this->getPhytoBody($name, $eAction, $amm, 5.0))],
		];

		foreach($cases as $label => [$status, $write]) {

			$name = 'Test API '.$label;
			$id = $this->createTool($name, $eAction);

			$response = $write($id, $name);

			$this->assertEquals($status, $response['status'], $label.' : '.json_encode($response['body']));
			$this->assertEquals($product['body'], $response['body'], $label.' : le produit tel qu\'il était, son stock et son observation compris');
			$this->assertFalse(Tool::model()->whereId($id)->exists(), $label.' : le matériel est effacé');

		}

		$id = $this->createTool('Test API AMM neuve', $eAction);

		$response = $this->callApi('PUT', 'tool/{id}', body: $this->getPhytoBody('Test API AMM neuve', $eAction, $ammNew, 5.0), get: ['id' => $id]);

		$this->assertEquals([200, $id, $ammNew], [$response['status'], $response['body']['id'] ?? NULL, $response['body']['routineValue']['amm'] ?? NULL], 'sous une AMM neuve, le matériel devient le produit et reste sous son identifiant');

	}

	/** Suivi au carnet d'entretien, le matériel reste en base, supprimé : la réponse rendait cette ligne, pas le produit. */
	public function testFollowedToolMergedIntoProductReturnsTheProduct(): void {

		if(($decor = $this->getPhytoDecor()) === NULL) {
			return;
		}

		[$eAction, [$amm]] = $decor;

		$product = $this->callApi('POST', 'tool', body: $this->getPhytoBody('Test API produit', $eAction, $amm, 3.0));
		$this->assertEquals(201, $product['status'], 'le produit du décor : '.json_encode($product['body']));

		$id = $this->createTool('Test API suivi', $eAction);

		$equipment = $this->callApi('POST', 'equipment', body: ['tool' => $id, 'meter' => NULL, 'registration' => NULL]);
		$this->assertEquals(201, $equipment['status'], 'le carnet suit le matériel : '.json_encode($equipment['body']));

		// Le stock d'un matériel suivi au carnet ne s'écrit plus
		$body = $this->getPhytoBody('Test API suivi', $eAction, $amm, 5.0);
		unset($body['stock']);

		$response = $this->callApi('PUT', 'tool/{id}', body: $body, get: ['id' => $id]);

		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertEquals($product['body'], $response['body']);
		$this->assertEquals(Tool::DELETED, Tool::model()->whereId($id)->getValue('status'), 'le matériel suivi reste en base, supprimé');

	}

	/** L'action de traitement de la structure et deux AMM du catalogue qu'aucun de ses produits ne porte. */
	private function getPhytoDecor(): ?array {

		$eAction = ActionLib::getByStructure($this->eStructure, fqn: ACTION_TRAITEMENT);

		$ammsTool = array_keys(ToolLib::getPhytoIdsByAmm($this->eStructure));

		$amms = \reference\Phyto::model()
			->select('amm')
			->whereAmm('NOT IN', $ammsTool, if: $ammsTool !== [])
			->sort(['amm' => SORT_ASC])
			->getCollection(0, 2)
			->getColumn('amm');

		if($this->assertDecorPresent($eAction->notEmpty() and count($amms) === 2, 'l\'action de traitement de la structure et deux AMM libres') === FALSE) {
			return NULL;
		}

		return [$eAction, $amms];

	}

	private function getPhytoBody(string $name, Action $eAction, string $amm, float $dose): array {

		return [
			'name' => $name,
			'action' => $eAction['id'],
			'stock' => NULL,
			'comment' => NULL,
			'routineName' => 'phyto',
			'routineValue' => ['amm' => $amm, 'dose' => $dose, 'unit' => 'L/ha', 'water' => NULL]
		];

	}

	public function testNotFound(): void {

		$response = $this->callApi('GET', 'tool/{id}', get: ['id' => 999999999]);

		$this->assertEquals(404, $response['status']);
		$this->assertEquals('api_error', $response['body'][0]['type'] ?? NULL);
		$this->assertEquals('not_found', $response['body'][0]['code'] ?? NULL);

	}

	public function testValidationError(): void {

		$response = $this->callApi('POST', 'tool', body: [
			'name' => '',
			'action' => NULL,
			'stock' => NULL,
			'comment' => NULL,
			'routineName' => NULL,
			'routineValue' => NULL
		]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('resource_error', $response['body'][0]['type'] ?? NULL);

	}

	public function testListHidesDeleted(): void {

		$toolActive = $this->createTool('Test API Tool actif');
		$tool = $this->createTool('Test API Tool retiré');

		// build() ne construit pas `status` : `deleted` ne se pose que par ToolLib::delete(), sur un
		// matériel cité par une intervention, un itinéraire ou le carnet, que ce test n'a pas à monter.
		Tool::model()->update(new Tool(['id' => $tool]), ['status' => Tool::DELETED]);

		$ids = fn(array $response) => array_column($response['body']['list'], 'id');

		$default = $this->callApi('GET', 'toolList', get: ['limit' => 500]);

		$this->assertEquals(200, $default['status']);
		$this->assertFalse(in_array($tool, $ids($default)), 'un matériel retiré sort de la liste');
		$this->assertEquals([], array_filter(array_column($default['body']['list'], 'status'), fn($status) => $status === Tool::DELETED), 'la liste ne rend aucun matériel retiré');

		$deleted = $this->callApi('GET', 'toolList', get: ['limit' => 500, 'status' => Tool::DELETED]);

		$this->assertEquals(200, $deleted['status']);
		$this->assertTrue(in_array($tool, $ids($deleted)), '?status=deleted le retrouve');
		$this->assertEquals([Tool::DELETED], array_values(array_unique(array_column($deleted['body']['list'], 'status'))));

		$active = $this->callApi('GET', 'toolList', get: ['limit' => 500, 'status' => Tool::ACTIVE]);

		$this->assertEquals([Tool::ACTIVE], array_values(array_unique(array_column($active['body']['list'], 'status'))));
		$this->assertTrue(in_array($toolActive, $ids($active)), '?status=active rend le matériel actif');
		$this->assertFalse(in_array($tool, $ids($active)));

		$unknown = $this->callApi('GET', 'toolList', get: ['status' => 'perdu']);

		$this->assertEquals(400, $unknown['status']);

	}

	/** La correlation 'vignette' doit rendre une URL du bon média, pas un hash brut. */
	public function testVignetteUrl(): void {

		$tool = $this->createTool('Test API Tool vignette');

		$image = new \Imagick();
		$image->newImage(600, 600, new \ImagickPixel('#4a7c2f'));
		$image->setImageFormat('jpeg');

		$put = $this->callApi('PUT', 'tool/{id}/vignette', get: ['id' => $tool], body: ['content' => base64_encode($image->getImageBlob())]);

		$image->clear();

		$this->assertEquals(200, $put['status']);

		$response = $this->callApi('GET', 'tool/{id}', get: ['id' => $tool]);

		$this->assertEquals(200, $response['status']);
		$this->assertTrue(str_contains($response['body']['vignette'] ?? '', 'tool-vignette/'));

		$this->callApi('DELETE', 'tool/{id}/vignette', get: ['id' => $tool]);

	}

	private function createTool(string $name, Action $eAction = new Action()): int {

		$create = $this->callApi('POST', 'tool', body: [
			'name' => $name,
			'action' => $eAction->empty() ? NULL : $eAction['id'],
			'stock' => NULL,
			'comment' => NULL,
			'routineName' => NULL,
			'routineValue' => NULL
		]);

		$this->assertEquals(201, $create['status']);

		return $create['body']['id'];

	}

	/** Un nom plus long que le schéma ne l'admet se renvoie tel quel. */
	public function testTheReadNameTooLong(): void {

		$get = ['id' => $this->createTool('Test API Tool nom long')];
		$name = str_repeat('Tracteur ', 5).'rouge';

		Tool::model()->update(new Tool($get), ['name' => $name]);

		$read = $this->callApi('GET', 'tool/{id}', get: $get)['body'];

		$this->assertEquals($name, $read['name'], 'la base garde le nom entier');

		$response = $this->callApi('PUT', 'tool/{id}', body: ['comment' => 'Relu'] + $read, get: $get);

		$this->assertEquals([200, $name, 'Relu'], [$response['status'], $response['body']['name'] ?? NULL, $response['body']['comment'] ?? NULL], json_encode($response['body']));

		$response = $this->callApi('PUT', 'tool/{id}', body: ['name' => $name.' et vert'] + $read, get: $get);

		$this->assertEquals([400, ['Tool::name.check']], [$response['status'], array_column($response['body'], 'code')], 'un autre nom trop long');

	}

}
?>
