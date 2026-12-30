<?php
namespace quotation;

require_once __DIR__.'/QuotationBaseFixture.php';

/**
 * Le décor des tests de l'entrée des relevés d'un groupe (CommunityEntry).
 * L'invitation d'une ferme par le réseau (CommunityInvite) le partage.
 *
 * Un réseau aux relevés allumés, administré par un utilisateur fictif, et un second utilisateur
 * fictif, simple membre, qui y a rattaché trois fermes dont une ne contribue pas. Tout est semé dans
 * `init()` hors transaction et retrouvé par son nom, parce que `StructureLib::create()` émet un
 * `CREATE DATABASE` qui validerait la transaction d'une méthode. Les adresses sont en example.org.
 * Ce que chaque méthode écrit vit dans sa transaction, annulée à la fin, y compris les filières et les
 * cotations de base qu'elle pose quand la base ne les porte pas (`QuotationBaseFixture`).
 */
abstract class CommunityDecorTest extends \Test {

	use QuotationBaseFixture;

	const EMAIL_ADMIN = 'zztest.entree.admin@example.org';
	const EMAIL_MEMBER = 'zztest.entree.membre@example.org';

	const NAME_NETWORK = 'zzTest entrée réseau';
	const NAME_PRODUCER_FIRST = 'zzTest entrée ferme une';
	const NAME_PRODUCER_SECOND = 'zzTest entrée ferme deux';
	const NAME_PRODUCER_SILENT = 'zzTest entrée ferme retirée';

	protected \user\User $eUserInitial;
	protected \user\User $eUserAdmin;
	protected \user\User $eUserMember;

	protected \structure\Structure $eStructureNetwork;

	/** @var array<string, \structure\Structure> Les fermes semées, par nom */
	protected array $producers = [];

	/** La raison du refus, quand le semis n'a pas pu aller au bout. */
	protected ?string $seedFailure = NULL;

	public function init(): void {

		$this->eUserInitial = \user\ConnectionLib::getOnline();

		// Une exception qui sort de init() interrompt le fichier sans bilan : le refus se garde et
		// chaque méthode le rend en échec nommé.
		try {
			$this->seed();
		} catch(\Throwable $e) {
			$this->seedFailure = $e->getMessage().' ('.$e->getFile().':'.$e->getLine().')';
		}

		\user\ConnectionLib::setOnline($this->eUserInitial);
		$this->forgetMemoization();

	}

	public function finalize(): void {
		\user\ConnectionLib::setOnline($this->eUserInitial);
	}

	public function setUp(): void {

		Collect::model()->beginTransaction();

		// Redis vit hors de la transaction, et le réseau du décor est le même pour tous les lancements : sans
		// préfixe, deux tests joués ensemble partageraient ses verrous et le compte de ses invitations.
		\RedisCache::setPrefix($this->getRedisPrefix());

		$this->forgetMemoization();

		// Une collecte demande des filières et une cotation de saison. Les six filières, parce qu'une filière
		// unique cochée seule vaudrait « toutes »
		$this->seedSectorsBase();
		$this->getQuotationBaseInSeason((int)\Clock::format('n'));

	}

	public function tearDown(): void {

		if(Collect::model()->pdo()->inTransaction()) {
			Collect::model()->rollBack();
		}

		\RedisCache::setPrefix('');

		$client = \Cache::redis()->getClient();
		$keys = $client->keys($this->getRedisPrefix().'*');

		if($keys !== []) {
			$client->del(...$keys);
		}

		$this->forgetMemoization();

		\user\ConnectionLib::setOnline($this->eUserInitial);

	}

	private function getRedisPrefix(): string {
		return 'quotation-community-decor-'.getmypid().':';
	}

	/**
	 * Les rôles du lecteur, le groupe d'une structure et les rattachements d'un lecteur se mémoïsent
	 * dans le processus : un lecteur connecté après un autre lirait les droits du premier.
	 */
	protected function forgetMemoization(): void {

		foreach([\structure\Structure::class, \structure\ConfigurationLib::class, \structure\FeatureLib::class, \structure\MemberLib::class, \structure\AffiliationLib::class] as $class) {

			foreach(new \ReflectionClass($class)->getProperties(\ReflectionProperty::IS_STATIC) as $property) {

				if($property->getDeclaringClass()->getName() === $class and $property->hasDefaultValue()) {
					$property->setValue(NULL, $property->getDefaultValue());
				}

			}

		}

	}

	protected function assertSeed(): bool {

		if($this->seedFailure !== NULL) {
			$this->assertFail('semis du décor refusé : '.$this->seedFailure);
			return FALSE;
		}

		return TRUE;

	}

	/**
	 * Le gel de la nuit, joué sous la transaction de la méthode. `CollectLib::freeze()` reprend toutes
	 * les collectes finies de la dev et non celles du décor seules ; une qui lève fait `rollBack()`,
	 * qui vide toute la pile, celle de `setUp()` comprise, et ce que la méthode écrit ensuite reste en
	 * base sans aucune erreur. La méthode s'arrête donc là, en échec.
	 */
	protected function freezeInTransaction(): void {

		CollectLib::freeze();

		if($this->assertTrue(Collect::model()->inTransaction(), 'le gel a refermé la transaction du test : une collecte réelle de la dev a levé et son rollBack() a vidé la pile (voir devError)') === FALSE) {
			throw new \Exception('méthode arrêtée après le gel, ses écritures suivantes partiraient en base hors transaction');
		}

	}

	protected function sorted(array $values): array {
		sort($values);
		return $values;
	}

	protected function getPath(): string {
		return 'groupe/'.$this->eStructureNetwork['id'].'/releves-de-prix';
	}

	protected function getUrl(): string {
		return CommunityUi::url($this->eStructureNetwork);
	}

	/** Un prix de vente directe qu'une ferme donne ce jour. */
	protected function createPrice(\structure\Structure $eStructureProducer, Quotation $eQuotation): void {

		// Sans build() : il jugerait un prix saisi, que le test fixe à une valeur valide
		SuggestionLib::create(new Suggestion([
			'structure' => $eStructureProducer,
			'quotation' => $eQuotation,
			'type' => Suggestion::PRIVATE,
			'price' => 3.0,
			'startsAt' => \Clock::date(),
			'endsAt' => SuggestionLib::getValidUntil(),
		]));

	}

	/** La réponse d'une ferme : un prix, sans lequel qui la gère ne la lit pas répondue, puis sa confirmation. */
	protected function answer(\structure\Structure $eStructureProducer): void {

		$this->createPrice($eStructureProducer, $this->createQuotationBase('zzTest prix donné '.uniqid(), range(1, 12), Sector::VEGETABLE));

		SubmissionLib::confirm($eStructureProducer, new \Collection());

	}

	/**
	 * Une collecte écrite par le Lib, demandée ou non. La demande est posée sur la ligne et non par
	 * `CollectLib::request()`, qui écrirait aux fermes du décor : seule la date compte ici.
	 *
	 * Elle n'a pas de périmètre, donc elle vise tout le réseau, et son décompte de réponses n'est
	 * pas posé : `fillAnswers()` et `addAnswers()` le posent sur les collectes qu'un écran rend.
	 */
	protected function seedCollect(string $endsAt, bool $requested, string $name = 'zzTest collecte'): Collect {

		$eCollect = new Collect([
			'community' => $this->eStructureNetwork,
			'name' => $name,
			'endsAt' => $endsAt,
			'requestedAt' => $requested ? \Clock::datetime() : NULL,
		]);

		CollectLib::create($eCollect);

		// Relue comme une route la relit : l'écriture laisse `createdAt` à l'état de `NOW()` sur
		// l'élément, que la fenêtre d'une collecte lit en date, et elle ne pose ni `cSection` ni
		// `cSector`, que la réduction du périmètre lit sans garde.
		return CollectLib::getByIdForCommunity($this->eStructureNetwork, $eCollect['id']);

	}

	/**
	 * Une route de lecture jouée comme `HttpRoute` la résout, par le lecteur donné, forme de
	 * `structure\CommunityAddressTest::callRoute()`. Rend la donnée que la page a préparée, avec
	 * la classe de l'action levée et, pour une redirection, son adresse et son statut.
	 */
	protected function callRoute(\user\User $eUser, string $path, array $get = []): \stdClass {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		\user\ConnectionLib::setOnline($eUser);
		$this->forgetMemoization();

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'GET');

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [$get, [], $get];

		$data = new \stdClass();

		try {
			\Page::execute(\Route::getCompatiblePages($path), $data);
			$data->action = 'aucune action';
		} catch(\RedirectAction|\PermanentRedirectAction $action) {
			$data->action = get_class($action);
			$data->url = new \ReflectionProperty($action, 'url')->getValue($action);
			$data->httpStatus = new \ReflectionProperty($action, 'httpStatus')->getValue($action);
		} catch(\Action $action) {
			$data->action = get_class($action);
			// Un fichier remis hors de l'écran se juge sur ce qu'il porte, que seule l'action détient.
			$data->thrown = $action;
		} finally {
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
			\user\ConnectionLib::setOnline($this->eUserInitial);
			$this->forgetMemoization();
		}

		return $data;

	}

	protected function seed(): void {

		$this->eUserAdmin = $this->seedUser(self::EMAIL_ADMIN, 'Administrateur');
		$this->eUserMember = $this->seedUser(self::EMAIL_MEMBER, 'Membre');

		\user\ConnectionLib::setOnline($this->eUserAdmin);

		$this->eStructureNetwork = $this->seedStructure(self::NAME_NETWORK, $this->eUserAdmin, \structure\Structure::COMMUNITY);

		$eFeature = \structure\FeatureLib::readByStructure($this->eStructureNetwork);

		if($eFeature['hasQuotation'] === FALSE) {
			$eFeature['hasQuotation'] = TRUE;
			\structure\FeatureLib::update($eFeature, ['hasQuotation']);
		}

		$this->seedMember($this->eUserMember, $this->eStructureNetwork, 'member');

		\user\ConnectionLib::setOnline($this->eUserMember);
		$this->forgetMemoization();

		$this->eStructureNetwork = $this->seedStructure(self::NAME_NETWORK, $this->eUserAdmin, \structure\Structure::COMMUNITY);

		foreach([
			self::NAME_PRODUCER_FIRST => TRUE,
			self::NAME_PRODUCER_SECOND => TRUE,
			self::NAME_PRODUCER_SILENT => FALSE,
		] as $name => $contributes) {

			$eStructureProducer = $this->seedStructure($name, $this->eUserMember, \structure\Structure::PRODUCER);

			$this->seedProduction($eStructureProducer);
			$this->seedAffiliation($eStructureProducer, $contributes);

			$this->producers[$name] = $eStructureProducer;

		}

	}

	/** Retrouvé par son adresse, que la contrainte d'unicité de `user.email` rend sûre. */
	protected function seedUser(string $email, string $lastName): \user\User {

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail($email)
			->get();

		if($eUser->notEmpty()) {
			return $eUser;
		}

		$eUser = new \user\User([
			'firstName' => 'zzTest',
			'lastName' => $lastName,
			'email' => $email,
			'visibility' => \user\User::PRIVATE,
			'roleCustomer' => FALSE,
			'roleProducer' => TRUE,
			'roleConsultant' => FALSE,
			'roleTeacher' => FALSE
		]);

		$fw = new \FailWatch();

		\user\UserLib::create($eUser);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('création de '.$email.' refusée : '.json_encode($fw->get())));

		return \user\UserLib::getById($eUser['id'], \user\User::getSelection());

	}

	/** Créée comme par l'écran de démarrage, retrouvée par son nom aux lancements suivants. */
	protected function seedStructure(string $name, \user\User $eUserOwner, string $type): \structure\Structure {

		$eStructure = \structure\Structure::model()
			->select(['id'])
			->whereName($name)
			->get();

		if($eStructure->empty()) {

			$eStructure = new \structure\Structure(['type' => $type, 'owner' => $eUserOwner]);

			$input = [
				'name' => $name,
				'isLegal' => 0,
				'legalEmail' => 'zztest.entree@example.org',
				'legalCountry' => \user\UserSetting::FR,
				'startedAt' => date('Y'),
				'organic' => \structure\Structure::NO,
				'qualities' => [],
			];

			if($type === \structure\Structure::PRODUCER) {
				$input['producerType'] = \structure\Structure::REAL;
			} else {
				$input['communityType'] = \structure\Structure::NETWORK;
			}

			$fw = new \FailWatch();

			$eStructure->build(\structure\StructureLib::getPropertiesCreate()($eStructure), $input, new \PropertyList('create'));

			$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('création de « '.$name.' » refusée : '.json_encode($fw->get())));

			\structure\StructureLib::create($eStructure);

		}

		return \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId($eStructure['id'])
			->get();

	}

	/**
	 * Une ferme ne contribue aux relevés que si elle peut saisir ses prix, ce qui demande une
	 * production cotée (`CommunityLib::fillContributes()`) : sans elle, aucune collecte du décor
	 * n'attendrait ses fermes.
	 */
	protected function seedProduction(\structure\Structure $eStructureProducer): void {

		$eProduction = \structure\Production::model()
			->select(['id'])
			->whereStructure($eStructureProducer)
			->whereFqn('maraichage')
			->get();

		if($eProduction->notEmpty()) {
			return;
		}

		$fw = new \FailWatch();

		$eProduction = new \structure\Production(['structure' => $eStructureProducer]);
		$eProduction->build(\structure\ProductionLib::getPropertiesCreate(), ['fqn' => 'maraichage', 'organic' => \structure\Production::NO], new \PropertyList('create'));

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('atelier de « '.$eStructureProducer['name'].' » refusé : '.json_encode($fw->get())));

		\structure\ProductionLib::create($eProduction);

	}

	/** Remet aussi d'aplomb une adhésion sortie ou d'un autre rôle. */
	protected function seedMember(\user\User $eUser, \structure\Structure $eStructure, string $role): void {

		$eMember = \structure\Member::model()
			->select(\structure\Member::getSelection())
			->whereUser($eUser)
			->whereStructure($eStructure)
			->get();

		$eRole = \structure\RoleLib::getOne($eStructure, $role);

		if($eMember->empty()) {

			$fw = new \FailWatch();

			\structure\MemberLib::create(new \structure\Member([
				'user' => $eUser,
				'structure' => $eStructure,
				'role' => $eRole,
				'status' => \structure\Member::IN
			]));

			$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('adhésion de '.$eUser['email'].' refusée : '.json_encode($fw->get())));

			return;

		}

		if($eMember['status'] !== \structure\Member::IN or $eMember['role']->is($eRole) === FALSE) {

			$eMember['status'] = \structure\Member::IN;
			$eMember['role'] = $eRole;

			\structure\MemberLib::update($eMember, ['status', 'role']);

		}

	}

	protected function seedAffiliation(\structure\Structure $eStructureProducer, bool $contributes): void {

		$affiliations = \structure\Affiliation::model()
			->whereStructureProducer($eStructureProducer)
			->whereStructureCommunity($this->eStructureNetwork)
			->count();

		if($affiliations === 0) {

			$fw = new \FailWatch();

			\structure\AffiliationLib::create(new \structure\Affiliation([
				'user' => $this->eUserMember,
				'structureProducer' => $eStructureProducer,
				'structureCommunity' => $this->eStructureNetwork,
				'contributesQuotation' => TRUE
			]));

			$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('rattachement de « '.$eStructureProducer['name'].' » refusé : '.json_encode($fw->get())));

		}

		\structure\AffiliationLib::setContribution($eStructureProducer, $this->eStructureNetwork, $contributes);

	}

}
?>
