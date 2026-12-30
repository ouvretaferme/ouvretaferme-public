<?php
namespace work;

/**
 * Test bout-en-bout de l'API publique work\Action (production/work/api/Action_0_1beta.a.php),
 * via \ApiRoute::run() (cf \dev\ApiTest pour le principe : bypass OAuth + mock php://input).
 *
 * Lancement : dev/test package=work file=ActionApi
 */
class ActionApiTest extends \dev\ApiTest {

	protected function getTransactionModel(): \ModuleModel {
		return new ActionModel();
	}

	protected function createCategory(): Category {

		$eCategory = new Category([
			'name' => 'Test API Category for Action',
			'structure' => $this->eStructure
		]);

		CategoryLib::create($eCategory);

		return $eCategory;

	}

	public function testList(): void {

		$response = $this->callApi('GET', 'actionList', get: ['start' => 1, 'limit' => 20]);

		$this->assertEquals(200, $response['status']);
		$this->assertTrue(array_key_exists('count', $response['body']));
		$this->assertTrue(array_key_exists('list', $response['body']));

	}

	public function testCreateReadUpdateDelete(): void {

		$eCategory = $this->createCategory();

		$create = $this->callApi('POST', 'action', body: [
			'name' => 'Test API Action',
			'categories' => [$eCategory['id']],
			'color' => '#112233'
		]);

		$this->assertEquals(201, $create['status']);
		$this->assertEquals('Test API Action', $create['body']['name'] ?? NULL);
		$this->assertEquals([$eCategory['id']], $create['body']['categories'] ?? NULL);
		$this->assertTrue(($create['body']['id'] ?? NULL) > 0);

		$id = $create['body']['id'];

		$read = $this->callApi('GET', 'action/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $read['status']);
		$this->assertEquals('Test API Action', $read['body']['name'] ?? NULL);
		$this->assertEquals([], $read['body']['methods'] ?? NULL);

		// L'action créée n'a pas de fqn (isProtected() === FALSE) : le jeu complet de propriétés
		// s'applique (cf ActionLib::getPropertiesUpdate()). pace/soil sont de toute façon forcés à
		// NULL/FALSE par Action::build() tant qu'aucune catégorie de fqn CATEGORIE_CULTURE n'est liée.
		$update = $this->callApi('PUT', 'action/{id}', body: [
			'name' => 'Test API Action 2',
			'categories' => [$eCategory['id']],
			'favorite' => TRUE,
			'color' => '#445566',
			'pace' => NULL,
			'soil' => FALSE
		], get: ['id' => $id]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals('Test API Action 2', $update['body']['name'] ?? NULL);
		$this->assertEquals(TRUE, $update['body']['favorite'] ?? NULL);

		$delete = $this->callApi('DELETE', 'action/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $delete['status']);

		$readAfterDelete = $this->callApi('GET', 'action/{id}', get: ['id' => $id]);

		$this->assertEquals(404, $readAfterDelete['status']);
		$this->assertEquals('not_found', $readAfterDelete['body'][0]['code'] ?? NULL);

	}

	/** Ce que porte l'intervention en base, à comparer avant et après un appel. */
	private function readAction(int $id): array {

		return Action::model()
			->select('name', 'favorite', 'color', 'pace', 'soil', 'categories')
			->whereId($id)
			->get()
			->extracts(['name', 'favorite', 'color', 'pace', 'soil', 'categories']);

	}

	/**
	 * Le calcul de productivité et le travail du sol ne valent que pour une intervention de la catégorie Culture : une
	 * intervention libre les change avec sa catégorie, que l'écran poste toujours avec eux.
	 */
	public function testFreeActionChangesCategoriesPaceAndSoilTogether(): void {

		$eCategoryCulture = CategoryLib::getByStructure($this->eStructure, fqn: CATEGORIE_CULTURE);

		if($this->assertDecorPresent($eCategoryCulture->notEmpty(), 'la catégorie Culture sur F1') === FALSE) {
			return;
		}

		$eCategory = $this->createCategory();

		$id = $this->callApi('POST', 'action', body: [
			'name' => 'Test API Action',
			'categories' => [$eCategoryCulture['id']],
			'color' => '#112233'
		])['body']['id'];

		$values = [
			'categories' => [$eCategoryCulture['id']],
			'pace' => Action::BY_AREA,
			'soil' => TRUE,
		];

		$before = $this->readAction($id);

		foreach([
			['pace'],
			['soil'],
			['categories'],
			['pace', 'soil'],
			['categories', 'pace'],
			['categories', 'soil'],
			['color', 'pace'],
		] as $properties) {

			$label = implode(' et ', $properties);

			$response = $this->callApi('PUT', 'action/{id}', body: ['properties' => $properties] + array_intersect_key($values + ['color' => '#445566'], array_flip($properties)), get: ['id' => $id]);

			$this->assertEquals(400, $response['status'], $label.' sans le reste du groupe : refusé');
			$this->assertEquals('property_together', $response['body'][0]['code'] ?? NULL, $label.' : le refus dit que les champs vont ensemble');

			$this->assertEquals([], array_filter(array_keys($values), fn(string $property) => str_contains($response['body'][0]['message'] ?? '', $property) === FALSE), $label.' : le message nomme les trois');
			$this->assertEquals($before, $this->readAction($id), $label.' : rien n\'est écrit');

		}

		// L'ordre des noms ne compte pas : la catégorie se juge avant ce qui dépend d'elle
		$response = $this->callApi('PUT', 'action/{id}', body: ['properties' => ['soil', 'pace', 'categories']] + $values, get: ['id' => $id]);

		$this->assertEquals(200, $response['status'], 'les trois ensemble : acceptés');
		$this->assertEquals(array_replace($before, $values), $this->readAction($id), 'et écrits, le reste gardé');

		$response = $this->callApi('PUT', 'action/{id}', body: ['properties' => ['soil', 'pace', 'categories'], 'categories' => [$eCategory['id']]] + $values, get: ['id' => $id]);

		$this->assertEquals(400, $response['status'], 'hors de la catégorie Culture, les deux champs sont refusés');
		$this->assertEquals(['Action::pace.unavailable', 'Action::soil.unavailable'], array_column($response['body'], 'code'));
		$this->assertEquals(array_replace($before, $values), $this->readAction($id), 'rien n\'est écrit');

		$response = $this->callApi('PUT', 'action/{id}', body: ['properties' => ['soil', 'pace', 'categories'], 'categories' => [$eCategory['id']], 'pace' => NULL, 'soil' => FALSE], get: ['id' => $id]);

		$this->assertEquals(200, $response['status'], 'le même envoi avec null et false est accepté');
		$this->assertEquals([NULL, FALSE], array_values(array_intersect_key($this->readAction($id), ['pace' => TRUE, 'soil' => TRUE])), 'hors de la catégorie Culture, ni calcul de productivité ni travail du sol');

		$this->assertEquals(200, $this->callApi('PUT', 'action/{id}', body: ['properties' => ['color'], 'color' => '#445566'], get: ['id' => $id])['status'], 'un champ hors du groupe se change seul');

	}

	/**
	 * Une intervention fournie par le logiciel ne change pas de catégorie : l'écran poste son calcul de productivité
	 * sans elle, et l'API l'écrit de même, seul ou dans une modification complète.
	 */
	public function testProtectedActionChangesPaceWithoutCategories(): void {

		$eAction = ActionLib::getByStructure($this->eStructure, fqn: ACTION_PLANTATION);

		if($this->assertDecorPresent($eAction->notEmpty() and $eAction->isProtected(), 'la plantation sur F1') === FALSE) {
			return;
		}

		$get = ['id' => $eAction['id']];
		$before = $this->readAction($eAction['id']);

		foreach([Action::BY_AREA, Action::BY_HARVEST, NULL, Action::BY_PLANT] as $pace) {

			$response = $this->callApi('PUT', 'action/{id}', body: ['properties' => ['pace'], 'pace' => $pace], get: $get);

			$this->assertEquals(200, $response['status'], 'pace seule, '.($pace ?? 'vide').' : acceptée');
			$this->assertEquals(array_replace($before, ['pace' => $pace]), $this->readAction($eAction['id']), 'pace seule, '.($pace ?? 'vide').' : écrite, le reste gardé');

		}

		$values = [
			'name' => 'Test API Plantation',
			'favorite' => ($before['favorite'] === FALSE),
			'color' => '#445566',
			'pace' => Action::BY_AREA,
		];

		$response = $this->callApi('PUT', 'action/{id}', body: $values, get: $get);

		$this->assertEquals(200, $response['status'], 'modification complète : acceptée');
		$this->assertEquals($values, array_intersect_key($this->readAction($eAction['id']), $values), 'modification complète : écrite');

		foreach(['categories' => [$this->createCategory()['id']], 'soil' => TRUE] as $property => $value) {

			$response = $this->callApi('PUT', 'action/{id}', body: ['properties' => [$property], $property => $value], get: $get);

			$this->assertEquals(400, $response['status'], $property.' : refusé');
			$this->assertEquals('property_not_allowed', $response['body'][0]['code'] ?? NULL, $property.' : ne se modifie pas');

		}

		$after = $this->readAction($eAction['id']);

		$this->assertEquals([$before['categories'], $before['soil']], [$after['categories'], $after['soil']], 'la catégorie et le travail du sol restent');

	}

	public function testNotFound(): void {

		$response = $this->callApi('GET', 'action/{id}', get: ['id' => 999999999]);

		$this->assertEquals(404, $response['status']);
		$this->assertEquals('api_error', $response['body'][0]['type'] ?? NULL);
		$this->assertEquals('not_found', $response['body'][0]['code'] ?? NULL);

	}

	/** Une catégorie se désigne par son identifiant, nombre ou texte : une autre valeur se refuse au lieu d'en prendre une autre. */
	public function testCategoriesAreIdentifiers(): void {

		$eCategory = $this->createCategory();
		$body = ['name' => 'Test API Action '.uniqid(), 'color' => '#112233'];

		$create = $this->callApi('POST', 'action', body: $body + ['categories' => [(string)$eCategory['id']]]);

		$this->assertEquals([201, [$eCategory['id']]], [$create['status'], $create['body']['categories'] ?? NULL], 'un identifiant en texte est pris : '.json_encode($create['body']));

		$id = $create['body']['id'];
		$count = Action::model()->whereStructure($this->eStructure)->count();

		foreach([[$eCategory['id'].'abc'], [$eCategory['id'] + 0.9], [[$eCategory['id']]], [TRUE], TRUE, [$eCategory['id'], 'abc'], [NULL]] as $categories) {

			$label = json_encode($categories);

			$response = $this->callApi('POST', 'action', body: $body + ['categories' => $categories]);
			$this->assertEquals([400, ['Action::categories.ids']], [$response['status'], array_column($response['body'], 'code')], 'création avec '.$label);

			$response = $this->callApi('PUT', 'action/{id}', body: ['properties' => ['categories', 'pace', 'soil'], 'categories' => $categories, 'pace' => NULL, 'soil' => FALSE], get: ['id' => $id]);
			$this->assertEquals([400, ['Action::categories.ids']], [$response['status'], array_column($response['body'], 'code')], 'modification avec '.$label);

		}

		$this->assertEquals($count, Action::model()->whereStructure($this->eStructure)->count(), 'aucune action créée par un envoi refusé');
		$this->assertEquals([$eCategory['id']], Action::model()->select('categories')->whereId($id)->get()['categories'], 'l\'action garde sa catégorie');

		foreach([[999999999], []] as $categories) {

			$response = $this->callApi('POST', 'action', body: $body + ['categories' => $categories]);

			$this->assertEquals([400, ['Action::categories.known']], [$response['status'], array_column($response['body'], 'code')], json_encode($categories));
			$this->assertEquals(AlertUi::getError('Action::categories.known', []), $response['body'][0]['message'] ?? NULL, 'le refus a sa phrase');

		}

	}

	public function testValidationError(): void {

		// 'categories' vide est rejeté par Action::build() (callback 'categories.check')
		$response = $this->callApi('POST', 'action', body: [
			'name' => 'Test API Action',
			'categories' => [],
			'color' => '#112233'
		]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('resource_error', $response['body'][0]['type'] ?? NULL);

	}

}
?>
