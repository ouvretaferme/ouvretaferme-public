<?php
namespace api;

require_once __DIR__.'/ApiPreconditionFixture.php';

/**
 * La raison d'une 412, déclarée par la route dans la clé `precondition` de `apiRoutes()` : le refus la rend à la
 * place de son message, sous le même statut, le même type et le même code (`ApiRoute::setReason()`), et la
 * documentation la publie (`ApiDocLib::getPreconditionResponse()`).
 *
 * Le refus éprouvé est celui que le socle lève sur `Plant::acceptDelete()`, faux pour une espèce qui porte un
 * `fqn`. La déclaration vient de l'observateur de `ApiPreconditionFixture.php`, que `setUp()` inscrit après ceux
 * des packages et que `tearDown()` retire, avec la langue rétablie et le cache des routes publiées vidé.
 *
 * Lancement : dev/test package=api file=ApiPrecondition
 */
class ApiPreconditionTest extends \dev\ApiTest {

	private array $observersInitial = [];

	private string $langInitial;

	protected function getTransactionModel(): \ModuleModel {
		return new \plant\PlantModel();
	}

	public function setUp(): void {

		parent::setUp();

		$this->observersInitial = \Package::getObservers();
		$this->langInitial = \L::getLang();

		$observers = $this->observersInitial;
		$observers['ui']['dev']['apiRoutes'][] = 'apiPreconditionFixture';

		\Package::setObservers($observers);

	}

	public function tearDown(): void {

		\apiPreconditionFixture\DevObserverUi::$precondition = NULL;

		\Package::setObservers($this->observersInitial);
		\L::setLang($this->langInitial);

		self::clearRoutesPublished();

		parent::tearDown();

	}

	public function testDeclaredReasonIsTheMessage(): void {

		$ePlant = $this->createReferencedPlant();

		$this->observeFixtureOnly();

		$this->declare(NULL);
		$undeclared = $this->delete($ePlant['id']);

		$this->declare(['accept_delete' => 'Raison de la fixture']);
		$declared = $this->delete($ePlant['id']);

		$this->assertEquals(412, $undeclared['status']);
		$this->assertEquals(AlertUi::getError('Api::accept_delete', []), $undeclared['body'][0]['message'], 'sans déclaration, le message reste celui du socle');

		$this->assertEquals(412, $declared['status'], 'le statut ne change pas');
		$this->assertEquals('Raison de la fixture (fr_FR)', $declared['body'][0]['message'], 'la raison déclarée rend le message');
		$this->assertEquals(
			array_diff_key($undeclared['body'][0], ['message' => TRUE]),
			array_diff_key($declared['body'][0], ['message' => TRUE]),
			'le type, le code et la forme de l\'erreur ne changent pas'
		);

	}

	/**
	 * Le refus d'une écriture par `writeRoute()`, que sert le serveur MCP, sort sous la même raison que par
	 * `run()` : elle se pose dans `execute()`, que `run()` n'emprunte pas.
	 */
	public function testDeclaredReasonUnderWriteRoute(): void {

		$ePlant = $this->createReferencedPlant();

		$this->declare(['accept_delete' => 'Raison de la fixture']);

		$routeProperty = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethod = $routeProperty->getValue();
		$routeProperty->setValue(NULL, 'POST');

		$eAccessToken = $this->getDevAccessToken($this->eStructure['id']);
		$eAccessToken['client'] = new Client(['isOfficial' => FALSE, 'isPersonal' => FALSE]);

		try {
			\ApiRoute::writeRoute(self::VERSION, 'DELETE', 'plant/{id}', $ePlant['id'], '', $eAccessToken, ScopeLib::getNamesWithRead(ApiSetting::PERSONAL_SCOPE_NAMES));
			$e = NULL;
		} catch(\ApiException $e) {
		} finally {
			$routeProperty->setValue(NULL, $requestMethod);
			\user\ConnectionLib::unrestrict();
		}

		$this->assertEquals(['accept_delete', 412, 'Raison de la fixture (fr_FR)'], [$e?->getCode(), $e?->getStatusCode(), $e?->getOutputMessage()], 'le refus porte la raison déclarée, sous son code et son statut');

	}

	public function testOtherCodeOrStatusKeepsItsMessage(): void {

		$ePlant = $this->createReferencedPlant();

		$this->declare(['accept_update' => 'Raison d\'un autre code', 'not_found' => 'Raison d\'un autre statut']);

		$refused = $this->delete($ePlant['id']);
		$this->assertEquals(AlertUi::getError('Api::accept_delete', []), $refused['body'][0]['message'], 'un code que la route ne déclare pas garde son message');

		$missing = $this->delete(0);
		$this->assertEquals(404, $missing['status']);
		$this->assertTrue($missing['body'][0]['message'] !== 'Raison d\'un autre statut (fr_FR)', 'un refus qui n\'est pas une 412 garde son message, même sous un code déclaré');

	}

	/**
	 * Les routes publiées se gardent par langue : un processus qui change de langue rend la raison dans la
	 * nouvelle, et la première reste servie dans la sienne.
	 */
	public function testReasonFollowsTheLanguage(): void {

		$ePlant = $this->createReferencedPlant();

		$this->observeFixtureOnly();

		$this->declare(['accept_delete' => 'Raison de la fixture']);

		\L::setLang('fr_FR');
		$this->assertEquals('Raison de la fixture (fr_FR)', $this->delete($ePlant['id'])['body'][0]['message']);

		\L::setLang('en_US');
		$this->assertEquals('Raison de la fixture (en_US)', $this->delete($ePlant['id'])['body'][0]['message'], 'la raison suit la langue courante');

		\L::setLang('fr_FR');
		$this->assertEquals('Raison de la fixture (fr_FR)', $this->delete($ePlant['id'])['body'][0]['message'], 'la première langue garde sa raison');

	}

	/**
	 * La documentation lit la seule déclaration : ses codes, aucune 412 pour une liste vide, et sans
	 * déclaration la phrase générique d'un module qui peut refuser.
	 */
	public function testDocumentationReadsTheDeclaration(): void {

		$this->observeFixtureOnly();

		$this->declare(['accept_delete' => 'Raison de la fixture']);
		$this->assertEquals('- `accept_delete` : Raison de la fixture (fr_FR)', $this->getDocumented()['412']['description'] ?? NULL, 'une déclaration publie ses codes et leurs raisons');

		$this->declare([]);
		$this->assertFalse(isset($this->getDocumented()['412']), 'une déclaration vide retire la 412');

		$this->declare(NULL);
		$this->assertEquals('Condition métier interdisant la suppression.', $this->getDocumented()['412']['description'] ?? NULL, 'sans déclaration, la phrase générique reste');

	}

	private function delete(int $id): array {
		return $this->callApi('DELETE', 'plant/{id}', get: ['id' => $id]);
	}

	private function declare(?array $precondition): void {

		\apiPreconditionFixture\DevObserverUi::$precondition = $precondition;

		self::clearRoutesPublished();

	}

	/**
	 * La fixture seule déclare : les phrases des packages, lues sous une langue sans traduction en dev,
	 * lèveraient un avertissement chacune
	 */
	private function observeFixtureOnly(): void {

		$observers = \Package::getObservers();
		$observers['ui']['dev']['apiRoutes'] = ['apiPreconditionFixture'];

		\Package::setObservers($observers);

		self::clearRoutesPublished();

	}

	private static function clearRoutesPublished(): void {
		new \ReflectionProperty(\ModuleApi::class, 'routesPublished')->setValue(NULL, []);
	}

	private function getDocumented(): array {

		$libModule = new \dev\ModuleLib();
		$libModule->load();

		return \dev\ApiDocLib::buildOpenApiSpec(['plant\Plant'], $libModule)['paths']['/plant/{id}']['delete']['responses'];

	}

	private function createReferencedPlant(): \plant\Plant {

		$ePlant = new \plant\Plant([
			'name' => 'Espèce de ApiPrecondition '.uniqid(),
			'structure' => $this->eStructure,
			'cycle' => \plant\Plant::ANNUAL,
		]);

		\plant\PlantLib::create($ePlant);

		// Sans build(), qui ne construit pas fqn : seule une espèce de référence en porte un, et c'est lui qui ferme
		// sa suppression (Plant::acceptDelete())
		\plant\Plant::model()->update($ePlant, ['fqn' => 'api-precondition-'.uniqid()]);

		return $ePlant;

	}

}
?>
