<?php
namespace work;

/**
 * Le calcul de productivité et le travail du sol ne valent que pour une action de la catégorie Culture. Ailleurs, ils étaient
 * effacés derrière un 200, même relus sur l'action que l'envoi sortait de cette catégorie. Chacun est maintenant refusé sous
 * son nom.
 *
 * La création ne les écrit pas (`ActionLib::getPropertiesCreate()`), et une action fournie par le logiciel ne change pas de
 * catégorie (`ActionApiTest::testProtectedActionChangesPaceWithoutCategories()`).
 *
 * Lancement : dev/test package=work file=ActionReplacedApi
 */
class ActionReplacedApiTest extends \dev\ApiTest {

	const VALUES = ['pace' => Action::BY_AREA, 'soil' => TRUE];
	const EMPTY = ['pace' => NULL, 'soil' => FALSE];

	private Category $eCategoryCulture;
	private Category $eCategoryOther;

	protected function getTransactionModel(): \ModuleModel {
		return new ActionModel();
	}

	private function requireDecor(): bool {

		$this->eCategoryCulture = CategoryLib::getByStructure($this->eStructure, fqn: CATEGORIE_CULTURE);

		$this->eCategoryOther = new Category([
			'name' => 'Catégorie du décor '.uniqid(),
			'structure' => $this->eStructure
		]);

		CategoryLib::create($this->eCategoryOther);

		return $this->assertDecorPresent($this->eCategoryCulture->notEmpty(), 'la catégorie Culture sur F1');

	}

	private function put(int $id, array $body): array {
		return $this->callApi('PUT', 'action/{id}', body: $body, get: ['id' => $id]);
	}

	/** Les trois champs vont ensemble : une modification partielle les porte tous. */
	private function putGroup(int $id, Category $eCategory, array $values): array {
		return $this->put($id, ['properties' => ['categories', 'pace', 'soil'], 'categories' => [$eCategory['id']]] + $values);
	}

	private function read(int $id): array {
		return $this->callApi('GET', 'action/{id}', get: ['id' => $id])['body'];
	}

	/** Une action de la catégorie donnée, avec ses deux champs quand elle est en Culture. */
	private function createAction(Category $eCategory, array $values = self::EMPTY): int {

		$response = $this->callApi('POST', 'action', body: [
			'name' => 'Action du décor '.uniqid(),
			'categories' => [$eCategory['id']],
			'color' => '#112233'
		]);

		$this->assertEquals(201, $response['status'], json_encode($response['body']));

		$id = $response['body']['id'];

		$this->assertEquals(200, $this->putGroup($id, $eCategory, $values)['status']);

		return $id;

	}

	/** Les champs refusés en une réponse, chacun sous son nom et avec sa phrase. */
	private function assertRefused(array $properties, array $response, string $label): void {

		$this->assertEquals([400, array_map(fn(string $property) => 'Action::'.$property.'.unavailable', $properties)], [$response['status'], array_column($response['body'], 'code')], $label.' : '.json_encode($response['body']));

		foreach($properties as $position => $property) {
			$this->assertDiffer(\api\AlertUi::getError('Api::property.unavailable', ['property' => $property]), $response['body'][$position]['message'] ?? NULL, 'la phrase est celle du champ');
		}

	}

	/** L'action que l'envoi sort de la catégorie Culture, avec les valeurs qu'elle porte ou d'autres, et celle qui n'y est pas. */
	public function testValuesOutsideCultureAreRefused(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			'relus' => [$this->eCategoryCulture, self::VALUES],
			'neufs' => [$this->eCategoryCulture, self::EMPTY],
			'hors Culture' => [$this->eCategoryOther, self::EMPTY],
		] as $label => [$eCategory, $values]) {

			$id = $this->createAction($eCategory, $values);
			$before = $this->read($id);

			foreach([
				[['pace', 'soil'], self::VALUES],
				[['pace'], ['soil' => FALSE] + self::VALUES],
				[['soil'], ['pace' => NULL] + self::VALUES],
			] as [$properties, $sent]) {

				$this->assertRefused($properties, $this->putGroup($id, $this->eCategoryOther, $sent), $label);
				$this->assertRefused($properties, $this->put($id, ['categories' => [$this->eCategoryOther['id']]] + $sent + $before), $label.', corps complet');

			}

			$this->assertEquals($before, $this->read($id), $label.' : rien ne s\'écrit');

		}

	}

	/** Ce que les messages conseillent : l'action quitte la catégorie Culture et perd ses deux champs. */
	public function testEmptyValuesLeaveCulture(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([NULL, ''] as $pace) {
			foreach([FALSE, 0, '0'] as $soil) {

				$id = $this->createAction($this->eCategoryCulture, self::VALUES);

				$response = $this->putGroup($id, $this->eCategoryOther, ['pace' => $pace, 'soil' => $soil]);

				$this->assertEquals(200, $response['status'], json_encode([$pace, $soil, $response['body']]));
				$this->assertEquals(self::EMPTY + ['categories' => [$this->eCategoryOther['id']]], array_intersect_key($this->read($id), ['categories' => TRUE] + self::EMPTY));

			}
		}

	}

	public function testReadActionIsAccepted(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([[$this->eCategoryCulture, self::VALUES], [$this->eCategoryCulture, self::EMPTY], [$this->eCategoryOther, self::EMPTY]] as [$eCategory, $values]) {

			$id = $this->createAction($eCategory, $values);
			$read = $this->read($id);

			$response = $this->put($id, $read);

			$this->assertEquals([200, $read], [$response['status'], $this->read($id)], json_encode($response['body']));
			$this->assertEquals($values, array_intersect_key($read, $values));

		}

		// Une action de plusieurs catégories, dont Culture, garde les deux champs
		$id = $this->createAction($this->eCategoryCulture, self::VALUES);
		$response = $this->put($id, ['properties' => ['categories', 'pace', 'soil'], 'categories' => [$this->eCategoryOther['id'], $this->eCategoryCulture['id']]] + self::VALUES);

		$this->assertEquals([200, self::VALUES], [$response['status'], array_intersect_key($this->read($id), self::VALUES)], json_encode($response['body']));

	}

	/** Une catégorie refusée porte l'erreur : rien ne dit alors si les deux champs valent. */
	public function testInvalidCategoryStaysAlone(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$id = $this->createAction($this->eCategoryCulture, self::VALUES);

		foreach([[999999999], []] as $categories) {

			$response = $this->put($id, ['properties' => ['categories', 'pace', 'soil'], 'categories' => $categories] + self::VALUES);
			$this->assertEquals([400, ['Action::categories.known']], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));

		}

		$this->assertEquals(self::VALUES, array_intersect_key($this->read($id), self::VALUES));

	}

	/** Un type faux est refusé dans la catégorie Culture comme en dehors, où `pace` dit d'abord d'envoyer null. */
	public function testWrongTypeIsRefused(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$id = $this->createAction($this->eCategoryCulture, self::VALUES);

		$cases = [
			[$this->eCategoryCulture, 'Action::pace.check', 'pace', [0, 'x', ['x'], TRUE]],
			[$this->eCategoryCulture, 'Action::soil.check', 'soil', ['x', ['x'], 2]],
			[$this->eCategoryCulture, 'Action::soil.null', 'soil', [NULL]],
			[$this->eCategoryOther, 'Action::pace.unavailable', 'pace', [0, 'x']],
			[$this->eCategoryOther, 'Action::pace.check', 'pace', [['x'], TRUE]],
			[$this->eCategoryOther, 'Action::soil.check', 'soil', ['x', ['x'], 2]],
			[$this->eCategoryOther, 'Action::soil.null', 'soil', [NULL]],
		];

		foreach($cases as [$eCategory, $code, $property, $values]) {
			foreach($values as $value) {

				$response = $this->putGroup($id, $eCategory, [$property => $value] + self::EMPTY);

				$this->assertEquals([400, [$code]], [$response['status'], array_column($response['body'], 'code')], $eCategory['name'].' '.json_encode([$value, $response['body']]));

			}
		}

		$this->assertEquals(self::VALUES, array_intersect_key($this->read($id), self::VALUES), 'rien ne s\'écrit');

	}

	/** Les exemples de la référence, un par champ, composent une action qui se crée puis se modifie. */
	public function testDocumentedExampleIsAccepted(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$libModule = new \dev\ModuleLib();
		$libModule->load();

		// Toute la référence : un module seul n'y prend pas le nom qui le distingue de ses homonymes
		$spec = \dev\ApiDocLib::buildOpenApiSpec(\dev\ApiDocLib::getDocumentedModules(), $libModule);
		$schemas = $spec['components']['schemas'];

		// L'élément que la description nomme est celui que rend la liste des catégories : un client y prend ses identifiants
		preg_match('/élément `([A-Za-z]+)`/u', $schemas['ActionWrite']['properties']['categories']['items']['description'], $match);

		$this->assertEquals(
			$spec['paths']['/actionCategoryList']['get']['responses']['200']['content']['application/json']['schema']['properties']['list']['items']['$ref'],
			'#/components/schemas/'.($match[1] ?? '')
		);

		foreach([$this->eCategoryCulture, $this->eCategoryOther] as $eCategory) {

			// Les catégories viennent de la structure, les autres valeurs sont celles de l'exemple
			$getExample = fn(string $schema): array => ['categories' => [$eCategory['id']]] + array_map(fn(array $property) => $property['example'], $schemas[$schema]['properties']);

			$create = $this->callApi('POST', 'action', body: $getExample('ActionWrite'));
			$this->assertEquals(201, $create['status'], json_encode($create['body']));

			$response = $this->put($create['body']['id'], $getExample('ActionUpdate'));
			$this->assertEquals(200, $response['status'], json_encode($response['body']));

		}

	}

	/** Le panneau d'une action poste les deux champs quelle que soit la catégorie choisie : ils s'effacent sans erreur. */
	public function testScreenIsNotJudged(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eAction = ActionLib::getById($this->createAction($this->eCategoryCulture, self::VALUES), Action::getSelection());

		$fw = new \FailWatch();

		$eAction->build(['categories', 'pace', 'soil'], [
			'categories' => [(string)$this->eCategoryOther['id']],
			'pace' => Action::BY_AREA,
			'soil' => '1'
		], new \PropertyList('update'));

		$this->assertTrue($fw->ok(), json_encode($fw->format()));
		$this->assertEquals([NULL, FALSE, TRUE], [$eAction['pace'], $eAction['soil'], $eAction['oldSoil']]);

	}

}
?>
