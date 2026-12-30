<?php
namespace animal;

/**
 * Le décor des tests du package animal : F1 du décor (`\structure\FixtureLib`), où Alice gère et Bruno écrit sans gérer,
 * et F2, une autre structure. Tout se joue dans une transaction annulée après chaque méthode, et le drapeau du package
 * (`AnimalSetting::$open`) se rend tel quel au produit.
 *
 * Lancement : aucun, la classe est abstraite.
 */
abstract class AnimalFixtureTest extends \dev\TransactionTest {

	protected ?\Closure $openInitial = NULL;
	protected array $packages = [];

	/**
	 * Le package ne s'enregistre qu'à la connexion d'une structure : la transaction s'ouvre sur le référentiel, en base
	 * commune, et tient sur toutes les bases du serveur, celle de la structure comprise.
	 */
	protected function getTransactionModel(): \ModuleModel {
		return \reference\AnimalSpecies::model();
	}

	public function setUp(): void {

		// Avant ce qui peut lever : tearDown() rend ces valeurs au produit même quand setUp() s'interrompt.
		$this->packages = \Database::getPackages();
		$this->openInitial = AnimalSetting::$open;

		parent::setUp();

		AnimalSetting::$open = fn(): bool => TRUE;

	}

	public function tearDown(): void {

		AnimalSetting::$open = $this->openInitial;

		\user\ConnectionLib::setOnline(new \user\User());
		\structure\StructureLib::disconnectDatabase($this->packages);

		parent::tearDown();

	}

	protected function open(\structure\Structure $eStructure): void {

		\structure\StructureLib::disconnectDatabase($this->packages);
		\structure\StructureLib::connectDatabase($eStructure, migrate: FALSE);

	}

	/** @return array{0: \structure\Structure, 1: \user\User, 2: \user\User} F1, Alice qui la gère, Bruno qui y écrit sans la gérer */
	protected function getF1(): array {

		$eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F1);
		$eUserManager = \user\UserLib::getByEmail(\structure\FixtureLib::AUTHOR);
		$eUserMember = \user\UserLib::getByEmail('decor.f1.planning@example.org');

		if($this->assertDecorPresent(
			$eStructure->notEmpty() and
			$eStructure->canManageBy($eUserManager) and
			$eUserMember->notEmpty() and
			$eStructure->canManageBy($eUserMember) === FALSE,
			'la structure F1 du décor, Alice qui la gère et Bruno qui ne la gère pas'
		) === FALSE) {
			return [new \structure\Structure(), new \user\User(), new \user\User()];
		}

		$this->open($eStructure);

		return [$eStructure, $eUserManager, $eUserMember];

	}

	/** Une espèce privée de la structure ouverte, posée dans la transaction. */
	protected function createSpecies(\structure\Structure $eStructure, string $name): Species {

		$eSpecies = new Species([
			'structure' => $eStructure,
			'name' => $name,
			'fqn' => NULL,
			'color' => '#1f6f8f',
			'production' => new \reference\Production(),
		]);

		SpeciesLib::create($eSpecies);

		return $eSpecies;

	}

	/** Une copie du référentiel de la structure ouverte, recopiée au besoin. */
	protected function getCopy(\structure\Structure $eStructure, string $fqn): Species {

		SpeciesLib::duplicateMissing($eStructure);

		return Species::model()
			->select(Species::getSelection())
			->whereStructure($eStructure)
			->whereFqn($fqn)
			->get();

	}

	/**
	 * Joue une route du package sous un compte, et rend l'action qu'elle lève.
	 *
	 * @param string $page `species` ou `breed`
	 */
	protected function runPage(string $page, string $action, string $requestMethod, \user\User $eUser, array $post = [], array $get = [], array $arguments = []): \Action {

		\user\ConnectionLib::setOnline($eUser);

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$method = new \ReflectionProperty(\Route::class, 'requestMethod');
		$methodBefore = $method->getValue();
		$method->setValue(NULL, $requestMethod);

		[$getBefore, $postBefore, $requestBefore] = [$_GET, $_POST, $_REQUEST];
		$_GET = array_map(strval(...), $get);
		$_POST = array_map(strval(...), $post);
		$_REQUEST = $_GET + $_POST;

		$data = new \stdClass();
		$data->eUserOnline = $eUser;

		try {
			\Page::execute([['animal/'.$page, $action, array_map(strval(...), $arguments), NULL]], $data);
		} catch(\Action $action) {
			return $action;
		} finally {
			[$_GET, $_POST, $_REQUEST] = [$getBefore, $postBefore, $requestBefore];
			$method->setValue(NULL, $methodBefore);
			\dev\ErrorPhpLib::resetHiddenParameters();
			\structure\StructureLib::disconnectDatabase($this->packages);
		}

		throw new \Exception('The page '.$page.':'.$action.' ended without an action');

	}

}
?>
