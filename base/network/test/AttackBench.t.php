<?php
namespace network;

require_once __DIR__.'/../../structure/test/AttackBenchFixture.php';

/**
 * Le banc d'attaque de l'annuaire d'un réseau (`structure\AttackBenchFixture`, qui dit ce que le banc joue et juge) :
 * les fiches de ferme et de personne qu'un réseau tient, leurs créations, leurs lectures et l'invitation d'une ferme
 * rattachée à partager ses données de production.
 *
 * Une fiche appartient à son réseau et non à une ferme : A est ici le réseau G3 du décor, dont l'administrateur de F1
 * devient administrateur le temps de la transaction. B, l'administrateur de F2, reste un simple membre de G3 et
 * conseiller de G4 dans le décor : il tient l'annuaire d'un autre réseau, et sa ferme est l'une de celles de G3. La
 * structure postée ne sert à aucune de ces pages, qui lisent le réseau sur la fiche, ou dans le champ `community` d'une
 * création et dans l'adresse d'une page de l'annuaire.
 *
 * Lancement : dev/test package=network file=AttackBench
 */
class AttackBenchTest extends \dev\TransactionTest {

	use \structure\AttackBenchFixture;

	const PAGES = ['base/network/page'];

	const MODULES = [Person::class, Producer::class];

	const UNCOVERED = [];

	/**
	 * Chaque geste dans l'état qu'il accepte : une ferme partie revient, une ferme rattachée qui ne partage pas ses
	 * données de production reçoit l'invitation.
	 */
	const ELEMENTS = [
		'network/producer:doRestore' => 'producerInactive',
		'network/producer:doInviteProduction' => 'producerInvitable',
	];

	/** Ce que le témoin saisit pour aller au bout, que B poste aussi. */
	const INPUTS = [
		'network/person:doUpdate' => ['firstName' => 'zzBanc', 'lastName' => 'Annuaire'],
		'network/person:doUpdateStatus' => ['status' => Person::INACTIVE],
		'network/person:doCreate' => ['firstName' => 'zzBanc', 'lastName' => 'Création'],
		'network/producer:doUpdate' => ['name' => 'zzBanc ferme corrigée'],
		'network/producer:doUpdateStatus' => ['status' => Producer::INACTIVE],
		'network/producer:doCreate' => ['name' => 'zzBanc ferme neuve', 'force' => '1'],
		'network/producer:query' => ['query' => 'zzBanc'],
		'network/producerPerson:doCreate' => ['producer' => Producer::class],
		'network/community:/groupe/{id}/personne/{person}' => ['id' => \structure\FixtureLib::G3],
		'network/community:/groupe/{id}/ferme/{producer}' => ['id' => \structure\FixtureLib::G3],
	];

	/**
	 * La création d'une ferme, qui signale ses homonymes hors de `ModulePage::doCreate()`, et la recherche d'une ferme du
	 * champ « Ferme » ouvrent le réseau posté, que B ne tient pas.
	 */
	const POSTS = [
		'network/producer:doCreate' => ['network', 'community'],
		'network/producer:query' => ['network', 'community'],
	];

	const ATTACK_A_ONLY = [];

	const EXCEPTIONS = [];

	const OUTSIDE = [];

	const BREACHES = [];

	const UNJUDGED = [];

	private array $visitorUsersInitial;

	/** Le banc rejoue aussi les lectures : le formulaire de modification d'une fiche nomme ce que B ne doit pas lire. */
	protected static function replaysReads(): bool {
		return TRUE;
	}

	protected function getTransactionModel(): \ModuleModel {
		return Producer::model();
	}

	/** Les créations désignent le réseau posté, ou la personne à laquelle on lie une ferme. */
	protected static function getCreateRoutes(): array {

		return [
			'network/person:create' => ['network', 'community'],
			'network/person:doCreate' => ['network', 'community'],
			'network/producer:create' => ['network', 'community'],
			'network/producerPerson:create' => [Person::class, 'person'],
			'network/producerPerson:doCreate' => [Person::class, 'person'],
		];

	}

	/** Les pages de l'annuaire lisent le réseau dans leur adresse, et la fiche qu'elles montrent. */
	protected static function getGetRoutes(): array {

		return [
			'network/community:/groupe/{id}/membres/fermes' => ['network', 'id'],
			'network/community:/groupe/{id}/personne/{person}' => [Person::class, 'person'],
			'network/community:/groupe/{id}/ferme/{producer}' => [Producer::class, 'producer'],
		];

	}

	/**
	 * Une fiche se relit dans le réseau de l'adresse : B y met G4, dont il tient l'annuaire comme conseiller, et y
	 * désigne une fiche de G3, que la page ne doit pas trouver.
	 */
	protected static function getStructureFields(): array {

		return [
			'network/community:/groupe/{id}/personne/{person}' => 'id',
			'network/community:/groupe/{id}/ferme/{producer}' => 'id',
		];

	}

	protected static function getStructureAimed(int $structure): ?int {

		return match($structure) {
			\structure\FixtureLib::G3 => \structure\FixtureLib::G4,
			default => NULL
		};

	}

	/** La fiche de G3 n'est pas parmi celles du réseau de l'adresse, que la page relit sans nommer l'élément de A. */
	protected function isRefusedAimedResponse(string $key, \Throwable $thrown): bool {

		return (
			$thrown instanceof \NotExistsAction and (
				$this->isThrownAt($thrown, 'base/network/page/community.p.php', 'if($data->ePerson->empty()) {', 1) or
				$this->isThrownAt($thrown, 'base/network/page/community.p.php', '$data->eProducer->canReadProfile() === FALSE', 2)
			)
		);

	}

	public function setUp(): void {

		parent::setUp();

		$this->setUpAttackers();

		// Un compte visiteur reçoit une adhésion administratrice dans toute structure (`MemberLib::getVisitor()`), et la
		// liste change d'un poste à l'autre : les droits jugés ne dépendent ainsi que du décor.
		$this->visitorUsersInitial = \structure\StructureSetting::$visitorUsers;
		\structure\StructureSetting::$visitorUsers = [];

		$eStructureNetwork = \structure\StructureLib::getById(\structure\FixtureLib::G3);

		\structure\RoleLib::deleteCache($eStructureNetwork);

		$eMember = \structure\MemberLib::getByUserAndStructure($this->eUserWitness, $eStructureNetwork);
		$eMember['role'] = \structure\RoleLib::getOne($eStructureNetwork, 'admin');
		\structure\MemberLib::update($eMember, ['role']);

		$this->clearCaches();

	}

	public function tearDown(): void {

		\structure\StructureSetting::$visitorUsers = $this->visitorUsersInitial;

		$this->clearCaches();

		parent::tearDown();

	}

	public function testInventory(): void {
		$this->assertInventory();
	}

	public function testPerson(): void {
		$this->attackModule(Person::class);
	}

	public function testProducer(): void {
		$this->attackModule(Producer::class);
	}

	public function testPosts(): void {
		$this->attackPosts();
	}

	/**
	 * L'invitation écrit sur le rattachement de la ferme et non sur la fiche : sa date se relit avec elle.
	 */
	protected function getTrace(\Element $eElement): array {

		if(
			$eElement instanceof Producer and
			$eElement['structureProducer']->notEmpty()
		) {

			return \structure\Affiliation::model()
				->select(['productionInvitedAt'])
				->whereStructureProducer($eElement['structureProducer'])
				->whereStructureCommunity($eElement['community'])
				->getCollection()
				->makeArray(fn(\structure\Affiliation $eAffiliation) => $eAffiliation['productionInvitedAt']);

		}

		return [];

	}

	protected function createElement(string $element): \Element {

		return match($element) {
			'network' => \structure\StructureLib::getById(\structure\FixtureLib::G3),
			Person::class => $this->createPerson(),
			Producer::class => $this->createProducer(),
			'producerInactive' => $this->createProducerInactive(),
			'producerInvitable' => $this->createProducerInvitable(),
		};

	}

	private function createPerson(): Person {

		// Sans build() : le banc veut une fiche sans adresse, que le formulaire accepte aussi
		$ePerson = new Person([
			'community' => \structure\StructureLib::getById(\structure\FixtureLib::G3),
			'firstName' => 'zzBanc',
			'lastName' => 'Personne',
			'email' => NULL
		]);

		PersonLib::create($ePerson);

		return PersonLib::getById($ePerson['id']);

	}

	private function createProducer(): Producer {

		// Sans build() : une fiche saisie au seul nom, comme le formulaire la pose
		$eProducer = new Producer([
			'community' => \structure\StructureLib::getById(\structure\FixtureLib::G3),
			'name' => 'zzBanc ferme',
			'postcode' => NULL,
			'country' => new \user\Country()
		]);

		ProducerLib::create($eProducer);

		return ProducerLib::getById($eProducer['id']);

	}

	/** Une ferme partie du réseau, que « Choisir » fait revenir. */
	private function createProducerInactive(): Producer {

		$eProducer = $this->createProducer();

		// Sans build() : la page ne poste que ce retrait (`Producer::status.inactive`), le banc veut son état
		$eProducer['status'] = Producer::INACTIVE;
		ProducerLib::update($eProducer, ['status']);

		return ProducerLib::getById($eProducer['id']);

	}

	/**
	 * La fiche de F2 dans G3, qui demande les données de production : F2 y est rattachée sans les partager, et n'a
	 * jamais reçu l'invitation. La fiche nait du rattachement quand la copie n'en a pas encore.
	 */
	private function createProducerInvitable(): Producer {

		$eStructureNetwork = \structure\StructureLib::getById(\structure\FixtureLib::G3);
		$eStructureProducer = \structure\StructureLib::getById(\structure\FixtureLib::F2);

		$eAffiliation = \structure\Affiliation::model()
			->select(['user', 'structureProducer', 'structureCommunity' => ['type', 'communityType']])
			->whereStructureProducer($eStructureProducer)
			->whereStructureCommunity($eStructureNetwork)
			->get();

		ProducerLib::synchronizeAffiliation($eAffiliation);

		$eProducer = Producer::model()
			->select(Producer::getSelection())
			->whereCommunity($eStructureNetwork)
			->whereStructureProducer($eStructureProducer)
			->get();

		$this->assertTrue(ProducerLib::getByIdForCommunity($eStructureNetwork, $eProducer['id'])->isProductionInvitable(), 'le décor : F2 est rattachée à G3, qui demande les données de production, sans les partager ni avoir été invitée');

		return $eProducer;

	}

	/** Les rôles et l'adhésion lus en mémoire, que le changement de rôle du témoin rend faux. */
	private function clearCaches(): void {

		foreach([\structure\Structure::class, \structure\MemberLib::class] as $class) {

			foreach(new \ReflectionClass($class)->getProperties(\ReflectionProperty::IS_STATIC) as $property) {

				if($property->getDeclaringClass()->getName() === $class and $property->hasDefaultValue()) {
					$property->setValue(NULL, $property->getDefaultValue());
				}

			}

		}

	}

}
?>
