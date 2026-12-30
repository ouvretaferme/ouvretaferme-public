<?php
namespace structure;

require_once __DIR__.'/PageReplayFixture.php';

/**
 * Le décor des comptes qui perdent leurs clés d'API et leurs applications : une personne administratrice de deux
 * structures, ses jetons, ses demandes et son bannissement.
 *
 * Un trait, pour les deux classes qui n'ont pas à hériter l'une de l'autre. Il vit hors d'un `.t.php`, que le lanceur
 * instancierait (`TestLib::browse()`) : chaque fichier qui en fait `use` le charge d'abord par `require_once`.
 */
trait ApiKeyAccountFixture {

	use PageReplayFixture;

	const NOW = '2026-12-01 10:00:00';

	const IP = '203.0.113.92';

	/** Le droit que porte chaque demande d'application */
	const SCOPE = 'production.tasks:read';

	/** L'id du code témoin, validé en base par une seconde connexion */
	private ?int $witness = NULL;

	private Structure $eStructureOther;

	private \user\User $eUser;

	private ?\Closure $mailerInitial = NULL;

	/** @var array<int, array{string, string}> l'adresse et l'objet de chaque e-mail envoyé à un demandeur */
	private array $mails = [];

	private array $adminInitial = [];

	protected function getTransactionModel(): \ModuleModel {
		return new \api\AccessTokenModel();
	}

	public function init(): void {

		$this->eStructureOther = StructureLib::getById(FixtureLib::F2);

		if($this->eStructureOther->empty()) {
			throw new \Exception('Structure de référence #'.FixtureLib::F2.' introuvable : sème le décor par structure/configure/fixtureAi write=1');
		}

		// La demande de suppression ouvre chaque structure de la personne : migrée ici, hors de toute transaction
		FixtureLib::connect($this->eStructureOther, migrate: TRUE);

		parent::init();

	}

	public function setUp(): void {

		// Lus en premier : `tearDown()` les rend aussi quand la suite s'arrête en route
		$this->mailerInitial = new \ReflectionProperty(\api\ApiSetting::class, 'mailer')->getValue();
		$this->adminInitial = \user\UserSetting::$admin;

		parent::setUp();

		$this->setClock(self::NOW);

		$this->eUser = $this->createUser(\user\User::PUBLIC);

		// Le code d'une demande de suppression attend en session
		\session\SessionLib::clean();

		$this->mails = [];
		\api\ApiSetting::setMailer(function(string $to, array $format): void {
			$this->mails[] = [$to, $format['title']];
		});

	}

	public function tearDown(): void {

		\user\UserSetting::$admin = $this->adminInitial;
		\api\ApiSetting::setMailer($this->mailerInitial);

		\session\SessionLib::clean();

		parent::tearDown();

		// Une fois finie la transaction du test, qui peut encore le tenir
		if($this->witness !== NULL) {
			\api\AuthCode::model()->whereId($this->witness)->delete();
			$this->witness = NULL;
		}

	}

	/** La demande de la personne du test, sur le code reçu par e-mail ou sur un autre. */
	private function requestClose(bool $wrong = FALSE): bool {

		$code = \user\DropLib::sendCloseCode($this->eUser)['clearCode'];

		if($wrong) {
			$code = str_pad((string)(((int)$code + 1) % 1000000), 6, '0', STR_PAD_LEFT);
		}

		return \user\DropLib::requestClose($this->eUser, $code);

	}

	private function ban(array $type): void {

		$fw = new \FailWatch();

		\user\BanLib::createBan($this->eUser, $this->getAdmin(), $type, 'recette', 7, $fw, self::IP);

		$this->assertTrue($fw->ok(), 'le bannissement passe : '.$fw);

	}

	/**
	 * Un compte neuf, administrateur des deux structures du décor.
	 */
	private function createUser(string $visibility): \user\User {

		$eUser = new \user\User([
			'firstName' => 'zzTest',
			'lastName' => 'Clés du compte',
			'email' => 'zztest.apikeyaccount.'.uniqid().'@example.org',
			'visibility' => $visibility,
			'roleCustomer' => FALSE,
			'roleProducer' => TRUE,
			'roleConsultant' => FALSE,
			'roleTeacher' => FALSE
		]);

		// Hors build() : le domaine réservé et uniqid() assurent ce que build() vérifierait de l'adresse
		\user\UserLib::create($eUser);

		foreach([$this->eStructure, $this->eStructureOther] as $eStructure) {

			// Hors build(), comme le pose InviteLib::accept()
			MemberLib::create(new Member([
				'user' => $eUser,
				'structure' => $eStructure,
				'role' => RoleLib::getByStructure($eStructure)->find(fn(Role $eRole) => $eRole['admin'])->first(),
				'status' => Member::IN,
			]));

		}

		return $eUser;

	}

	private function createRefreshToken(\api\AccessToken $eAccessToken): void {

		$eRefreshToken = new \api\RefreshToken([
			'tokenId' => bin2hex(random_bytes(64)),
			'accessToken' => $eAccessToken,
			'expiryDateTime' => '2036-01-01 00:00:00',
		]);

		\api\RefreshToken::model()->insert($eRefreshToken);

	}

	/**
	 * Une application née de la demande de `$eUserAuthor`, ou créée par l'équipe quand il est vide.
	 */
	private function createClient(\user\User $eUserAuthor = new \user\User(), bool $isOfficial = FALSE): \api\Client {

		$eClient = new \api\Client([
			'clientId' => 'zzTest-account-'.bin2hex(random_bytes(8)),
			'name' => 'zzTest application tierce',
			'secret' => bin2hex(random_bytes(16)),
			'redirectUris' => ['https://example.org/callback'],
			'isConfidential' => TRUE,
			'isPersonal' => FALSE,
			'isOfficial' => $isOfficial,
		]);

		// Insertion directe : build() refuserait un clientId qu'aucun formulaire ne poste
		\api\Client::model()->insert($eClient);

		if($eUserAuthor->empty()) {
			return $eClient;
		}

		$this->createRequest($eUserAuthor, $eClient);

		return $eClient;

	}

	/** La demande accordée de `$eClient`, ou une demande en attente quand il est vide. */
	private function createRequest(\user\User $eUser, \api\Client $eClient = new \api\Client()): \api\ClientRequest {

		$eClientRequest = new \api\ClientRequest([
			'user' => $eUser,
			'appName' => 'zzTest application tierce',
			'description' => 'zzTest',
			'website' => 'https://example.org/',
			'privacyUrl' => 'https://example.org/confidentialite',
			'redirectUris' => ['https://example.org/callback'],
			'status' => $eClient->empty() ? \api\ClientRequest::WAITING : \api\ClientRequest::ACCEPTED,
			'client' => $eClient,
		]);

		// Insertion directe : `ClientRequestLib` prévient l'équipe à la demande et la personne à l'accord
		\api\ClientRequest::model()->insert($eClientRequest);

		$eClientRequestScope = new \api\ClientRequestScope([
			'request' => $eClientRequest,
			'scope' => \api\ScopeLib::getByNames([self::SCOPE])->first(),
			'reason' => 'zzTest',
		]);

		\api\ClientRequestScope::model()->insert($eClientRequestScope);

		return $eClientRequest;

	}

	private function getStatus(\api\Client $eClient): string {
		return \api\ClientLib::getById($eClient['id'], ['status'])['status'];
	}

	/**
	 * Insertion directe : `PersonalAccessTokenLib::issue()` signe un JWT avec la paire RSA, qui n'est pas
	 * versionnée, et rien de ce que le test mesure ne dépend de la signature.
	 */
	private function createToken(\user\User $eUser, Structure $eStructure, \api\Client $eClient, string $expiry = '2036-01-01 00:00:00'): \api\AccessToken {

		$eAccessToken = new \api\AccessToken([
			'tokenId' => bin2hex(random_bytes(64)),
			'client' => $eClient,
			'user' => $eUser,
			'reference' => $eStructure['id'] ?? NULL,
			'name' => 'zzTest clé',
			'scopes' => \api\ApiSetting::PERSONAL_SCOPE_NAMES,
			'expiryDateTime' => $expiry,
			'revoked' => FALSE,
		]);

		\api\AccessToken::model()->insert($eAccessToken);

		return $eAccessToken;

	}

	/** Une connexion passée depuis l'adresse du test. */
	private function createLog(\user\User $eUser): void {

		$eLog = new \user\Log([
			'user' => $eUser,
			'action' => \user\Log::LOGIN,
			'ip' => self::IP,
			'sid' => 'zztest'.bin2hex(random_bytes(8)),
			'device' => \user\Log::WEB,
		]);

		// Insertion directe : la trace d'une connexion nait de la connexion, qui ouvrirait une session
		\user\Log::model()->insert($eLog);

	}

	/** @return array{bool, ?string} */
	private function getRevocation(\api\AccessToken $eAccessToken): array {

		$eAccessTokenStored = \api\AccessToken::model()
			->select(['revoked', 'revokedAt'])
			->whereId($eAccessToken['id'])
			->get();

		return [$eAccessTokenStored['revoked'], $eAccessTokenStored['revokedAt']];

	}

}
?>
