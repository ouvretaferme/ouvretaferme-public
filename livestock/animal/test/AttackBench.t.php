<?php
namespace animal;

require_once __DIR__.'/../../../base/structure/test/AttackBenchFixture.php';

/**
 * Le banc d'attaque de `animal` (`structure\AttackBenchFixture`, qui dit ce que le banc joue et juge) : les routes
 * d'écriture d'une espèce élevée et d'une race, contre une espèce et une race de F1 jouées par l'administrateur de F2.
 * Les deux modules vivent dans la base de la structure ; le drapeau du package est ouvert par `AnimalFixtureTest`.
 *
 * Lancement : dev/test package=animal file=AttackBench
 */
class AttackBenchTest extends AnimalFixtureTest {

	use \structure\AttackBenchFixture;

	const PAGES = ['livestock/animal/page'];

	const MODULES = [
		Breed::class,
		Species::class,
		\structure\Structure::class,
	];

	const UNCOVERED = [];

	const ELEMENTS = [];

	/** La liste des races se lit sous une espèce de la structure, qu'elle reçoit dans `species`. */
	const INPUTS = [
		'animal/breed:index' => ['species' => Species::class],
	];

	const POSTS = [];

	const ATTACK_A_ONLY = [
		'animal/species:doCreate' => 'l\'espèce se crée dans la structure postée, que canManage borne',
	];

	const EXCEPTIONS = [];

	const OUTSIDE = [];

	const BREACHES = [];

	const UNJUDGED = [];

	/** Une espèce se crée sur la structure postée, une race sous une espèce de la structure, que `species` désigne. */
	protected static function getCreateRoutes(): array {
		return [
			'animal/species:doCreate' => [\structure\Structure::class, 'structure'],
			'animal/breed:doCreate' => [Species::class, 'species'],
		];
	}

	/** La liste des races ouvre la structure de l'adresse, `id`, et lit l'espèce postée dans sa base. */
	protected static function getStructureFields(): array {
		return [
			'animal/breed:index' => 'id',
		];
	}

	/** B ne doit rien lire des espèces ni des races de A, le formulaire de modification compris. */
	protected static function replaysReads(): bool {
		return TRUE;
	}

	public function setUp(): void {

		parent::setUp();

		$this->setUpAttackers();

	}

	public function testInventory(): void {
		$this->assertInventory();
	}

	public function testSpecies(): void {
		$this->attackModule(Species::class);
	}

	public function testBreed(): void {
		$this->attackModule(Breed::class);
	}

	public function testStructure(): void {
		$this->attackModule(\structure\Structure::class);
	}

	public function testPosts(): void {
		$this->attackPosts();
	}

	protected function createElement(string $element): \Element {

		$eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F1);
		$this->open($eStructure);

		return match($element) {
			\structure\Structure::class => $eStructure,
			Species::class => $this->createSpecies($eStructure, 'Espèce du banc '.uniqid()),
			Breed::class => $this->createBreed($eStructure),
		};

	}

	private function createBreed(\structure\Structure $eStructure): Breed {

		$eBreed = new Breed([
			'structure' => $eStructure,
			'species' => $this->createSpecies($eStructure, 'Espèce du banc '.uniqid()),
			'name' => 'Race du banc '.uniqid(),
		]);

		BreedLib::create($eBreed);

		return $eBreed;

	}

}
?>
