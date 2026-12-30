<?php
namespace structure;

require_once __DIR__.'/PageReplayFixture.php';

/**
 * Rejoindre un réseau depuis son invitation, avec une ferme, sans ferme ou sans compte (décidé le 2026-12-24).
 *
 * Un compte créé depuis l'invitation d'un réseau y revient au lieu d'y entrer tout de suite : c'est là que la personne dit
 * quelle ferme elle partage. Son type de compte vient du rôle invité, jamais de la requête. Une ferme créée depuis
 * l'invitation y revient cochée, et l'accès de l'équipe à la production ne s'ouvre que sur un « oui ».
 *
 * Chaque geste passe par sa page. L'écran se lit pour ce qu'il promet : l'adresse invitée qui ne se montre plus, la ferme
 * cochée, un geste proposé ou non.
 *
 * Décor : le réseau G4, qui demande la production, et la ferme F4, que son administrateur n'a rattachée à aucun groupe.
 * Ce compte planifie aussi chez F5, sans l'administrer. Le groupe de formation G2 est le témoin des autres invitations.
 * Isolation : une transaction par méthode, annulée en tearDown() (`CommunityRouteTest`). Les compteurs d'un poste vivent
 * dans Redis : ils se jouent sur une adresse IP de test (TEST-NET-3) et s'effacent en sortant.
 *
 * Lancement : dev/test package=structure file=InviteNetwork
 */
class InviteNetworkTest extends CommunityRouteTest {

	use PageReplayFixture;

	const IP = '203.0.113.83';

	/** Administre F4, qu'aucun groupe n'a, et planifie chez F5 sans l'administrer. */
	const FARMER = 'decor.f4.admin@example.org';

	private ?string $ipBefore;

	public function setUp(): void {

		$this->ipBefore = $_SERVER['REMOTE_ADDR'] ?? NULL;
		$_SERVER['REMOTE_ADDR'] = self::IP;
		$this->clearThrottle();

		parent::setUp();

	}

	public function tearDown(): void {

		parent::tearDown();

		$this->clearThrottle();
		ProductionLib::deleteCache($this->getStructure(FixtureLib::F4));
		\session\SessionLib::clean();
		\user\ConnectionLib::setOnline(new \user\User());

		if($this->ipBefore === NULL) {
			unset($_SERVER['REMOTE_ADDR']);
		} else {
			$_SERVER['REMOTE_ADDR'] = $this->ipBefore;
		}

	}

	/**
	 * Le type du compte vient du rôle invité, un cas par rôle. Le type posté est chaque fois l'autre, et la page appelée
	 * celle des clients : ni l'un ni l'autre n'y changent rien.
	 */
	public function testTheAccountTypeComesFromTheInvitedRole(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);

		foreach([
			'member' => 'roleProducer',
			'supervisor' => 'roleConsultant',
			'advisor' => 'roleConsultant',
			'admin' => 'roleConsultant'
		] as $role => $type) {

			$email = 'zztest.g283.'.$role.'@example.org';
			$eInvite = $this->createInvite($eStructure, $role, $email);

			$url = $this->signUp('/inscription/client', $email, [
				'invite' => $eInvite['key'],
				($type === 'roleProducer') ? 'roleConsultant' : 'roleProducer' => '1'
			]);

			$this->assertTrue(str_starts_with($url, $eInvite->getLink().'&success='), $role.' : l\'inscription ramène à l\'invitation : '.$url);

			$eUser = $this->getUser($email);

			if($eUser->empty()) {
				$this->assertFail($role.' : le compte n\'est pas créé');
				continue;
			}

			$types = array_values(array_filter(['roleCustomer', 'roleProducer', 'roleConsultant', 'roleTeacher'], fn(string $property) => $eUser[$property]));

			$this->assertEquals([$type], $types, $role.' : le type du compte');
			$this->assertFalse($this->isIn($eUser, $eStructure), $role.' : et l\'inscription seule ne fait pas entrer dans le réseau');
			$this->assertEquals(0, $this->reload($eInvite)['used'], $role.' : l\'invitation n\'a pas servi');

		}

	}

	/** Retirée pendant que la personne remplit le formulaire, l'invitation n'empêche pas le compte de se créer. */
	public function testAnInvitationWithdrawnMeanwhileStillCreatesTheAccount(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eInvite = $this->createInvite($this->getStructure($this->communitySharing), 'member', 'zztest.g283.retiree@example.org');
		$page = $this->getSignUpPage($eInvite);

		if($this->assertEquals('/inscription/producteur', $page, 'le formulaire vise la page du type de compte') === FALSE) {
			return;
		}

		InviteLib::delete($eInvite);

		$url = $this->signUp($page, 'zztest.g283.retiree@example.org', ['invite' => $eInvite['key']]);

		$this->assertTrue(str_starts_with($url, \Lime::getHostUrl().'?success='), 'l\'inscription mène à l\'accueil : '.$url);
		$this->assertTrue($this->getUser('zztest.g283.retiree@example.org')->notEmpty(), 'et le compte est créé');

	}

	public function testOtherGroupsStillTakeInAtSignUp(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure(FixtureLib::G2);
		$email = 'zztest.g283.eleve@example.org';
		$eInvite = $this->createInvite($eStructure, 'student', $email);

		$url = $this->signUp('/inscription/producteur', $email, ['invite' => $eInvite['key']]);

		$this->assertFalse(str_contains($url, 'invitation'), 'un groupe de formation ne renvoie pas à l\'invitation : '.$url);
		$this->assertTrue($this->isIn($this->getUser($email), $eStructure), 'il fait entrer dès l\'inscription');

	}

	/** L'adresse invitée se montre à qui ouvre une invitation qui vaut encore, et à personne ensuite. */
	public function testAnInvitationThatEndedHidesItsAddress(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$email = 'zztest.g283.cachee@example.org';
		$eUserFarmer = $this->getUser(self::FARMER);

		foreach([
			'expirée' => ['expiresAt' => date('Y-m-d', \Clock::shift('- 1 day'))],
			'épuisée' => ['used' => 1, 'limit' => 1],
			'retirée' => NULL
		] as $label => $values) {

			$eInvite = $this->createInvite($this->getStructure($this->communitySharing), 'member', $email);

			foreach(['sans compte' => new \user\User(), 'sous un autre compte' => $eUserFarmer] as $who => $eUser) {
				$this->assertTrue(str_contains((string)$this->open($eInvite, $eUser), $email), 'témoin '.$who.' : une invitation en cours dit à qui elle est réservée');
			}

			if($values === NULL) {
				InviteLib::delete($eInvite);
			} else {
				$eInvite->merge($values);
				InviteLib::update($eInvite, array_keys($values));
			}

			foreach(['sans compte' => new \user\User(), 'sous un autre compte' => $eUserFarmer] as $who => $eUser) {

				$html = $this->open($eInvite, $eUser);

				$this->assertTrue($html !== NULL and $html !== '', $label.', '.$who.' : la page se rend');
				$this->assertFalse(str_contains((string)$html, $email), $label.', '.$who.' : l\'adresse ne se montre plus');

			}

			Invite::model()->whereEmail($email)->delete();

		}

	}

	/** Sous un autre compte que l'invité, la page n'offre que d'en changer, et ramène ensuite à l'invitation. */
	public function testAnotherAccountIsOfferedToSwitch(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eUserFarmer = $this->getUser(self::FARMER);

		$html = (string)$this->open($this->createInvite($eStructure, 'member', self::FARMER), $eUserFarmer);

		$this->assertTrue(str_contains($html, 'data-ajax-form="/structure/invite:doJoin"'), 'témoin : l\'invité peut rejoindre');
		$this->assertFalse(str_contains($html, '/user/log:out'), 'témoin : et n\'a pas à changer de compte');

		$eInvite = $this->createInvite($eStructure, 'member', 'zztest.g283.autre@example.org');
		$html = (string)$this->open($eInvite, $eUserFarmer);

		$this->assertFalse(str_contains($html, 'data-ajax-form="/structure/invite:doJoin"'), 'un autre compte ne peut pas rejoindre');
		$this->assertTrue(str_contains($html, 'data-ajax="/user/log:out" post-redirect="'.encode($eInvite->getLink()).'"'), 'il change de compte et retrouve l\'invitation');

	}

	/**
	 * Une ferme créée depuis l'invitation y revient cochée. À plusieurs fermes, seule l'adresse la désigne : celle d'un
	 * autre compte n'y est ni cochée ni nommée.
	 */
	public function testAFarmCreatedFromTheInvitationComesBackTicked(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eUser = $this->getUser(self::FARMER);
		$eInvite = $this->createInvite($eStructure, 'member');

		$action = $this->saveProductions(FixtureLib::F4, $eUser, $eInvite['key']);

		$this->assertEquals([\RedirectAction::class, $eInvite->getLink().'&structureProducer='.FixtureLib::F4], $action, 'la ferme créée ramène à l\'invitation');

		$eInviteOther = $this->createInvite($this->getStructure(FixtureLib::G2), 'student');
		$action = $this->saveProductions(FixtureLib::F4, $eUser, $eInviteOther['key']);

		$this->assertEquals([\RedirectAction::class, StructureUi::urlStart($this->getStructure(FixtureLib::F4), $eInviteOther['key'])], $action, 'l\'invitation d\'un autre groupe garde son chemin');

		$this->administrate(FixtureLib::F5, $eUser);

		$this->assertEquals([FixtureLib::F4 => FALSE, FixtureLib::F5 => FALSE, 0 => FALSE], $this->getFarms($this->open($eInvite, $eUser)), 'à deux fermes, aucune n\'est cochée d\'avance');
		$this->assertEquals([FixtureLib::F4 => FALSE, FixtureLib::F5 => TRUE, 0 => FALSE], $this->getFarms($this->open($eInvite, $eUser, ['structureProducer' => FixtureLib::F5])), 'celle que l\'adresse désigne l\'est');

		$html = (string)$this->open($eInvite, $eUser, ['structureProducer' => FixtureLib::F1]);

		$this->assertEquals([FixtureLib::F4 => FALSE, FixtureLib::F5 => FALSE, 0 => FALSE], $this->getFarms($html), 'la ferme d\'un autre compte n\'est pas proposée');
		$this->assertFalse(str_contains($html, encode(FixtureLib::DECOR[FixtureLib::F1]['name'])), 'ni nommée');

	}

	public function testNoAccessIsGivenWithoutAYes(): void {

		$this->assertAccess(['shareProduction' => ['']], 0, '« Non » ne donne aucun accès');

	}

	public function testAYesOnlyOpensToTheTeam(): void {

		$this->assertAccess(['shareProduction' => [(string)Community::STAFF]], Affiliation::STAFF, '« Oui » donne l\'accès à l\'équipe, et à elle seule');

	}

	/** La question de l'accès suit la demande du réseau. */
	public function testTheAccessQuestionFollowsTheNetwork(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eUser = $this->getUser(self::FARMER);
		$eInvite = $this->createInvite($eStructure, 'member');

		$html = (string)$this->open($eInvite, $eUser);

		$this->assertTrue(str_contains($html, 'name="shareProduction[]"'), 'un réseau qui demande la production pose la question');
		$this->assertTrue(preg_match('/data-share="'.FixtureLib::F4.'">Les membres du réseau verront/', $html) === 1, 'et la phrase de la ferme parle du réseau, pas du groupe');

		// Hors du Lib : le cas éprouve l'écran d'un réseau qui ne demande rien, pas le réglage qui l'écrit
		Community::model()
			->whereStructure($eStructure)
			->update(['shareProduction' => new \Set()]);

		$this->forgetMemoized();

		$html = (string)$this->open($eInvite, $eUser);

		$this->assertEquals([FixtureLib::F4 => TRUE, 0 => FALSE], $this->getFarms($html), 'sans la demander, il propose toujours la ferme, cochée puisqu\'elle est seule');
		$this->assertFalse(str_contains($html, 'name="shareProduction[]"'), 'et ne pose pas la question');

	}

	/** Sans ferme, le réseau se rejoint quand même. Des conditions publiées s'acceptent d'abord, une seule fois. */
	public function testJoiningWithoutAFarmAsksTheTermsOnce(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eStructureBis = $this->getStructure($this->communitySharingBis);
		$eUser = $this->createUser('zztest.g283.sansferme@example.org');
		$eInvite = $this->createInvite($eStructure, 'member');

		$html = (string)$this->open($eInvite, $eUser);

		$this->assertTrue(str_contains($html, 'href="/demarrer/ferme?inviteKey='.$eInvite['key'].'"'), 'sans ferme, la page propose d\'en créer une');

		// Une installation sans conditions générales ne demande rien à accepter
		$terms = (\user\UserSetting::TOS_URL !== NULL);
		$this->assertEquals($terms, str_contains($html, 'name="tos"'), 'les conditions se demandent quand il y en a');

		if($terms) {

			$action = $this->postAs('structure/invite:doJoin', $eUser['id'], ['key' => $eInvite['key'], 'do' => '1']);

			$this->assertEquals([\FailAction::class, ['User::tos.accepted']], [$action[0], array_column($action[1] ?? [], 0)], 'sans les accepter, l\'entrée est refusée');
			$this->assertFalse($this->isIn($eUser, $eStructure), 'et rien n\'est écrit');

		}

		$action = $this->postAs('structure/invite:doJoin', $eUser['id'], ['key' => $eInvite['key'], 'do' => '1'] + ($terms ? ['tos' => '1'] : []));

		$this->assertEquals([\RedirectAction::class, StructureUi::url($eStructure).'?success=structure\\Invite::joinedNetwork'], $action, 'le réseau s\'ouvre');
		$this->assertTrue($this->isIn($eUser, $eStructure), 'où la personne est entrée');

		$eInviteBis = $this->createInvite($eStructureBis, 'member');

		$this->assertFalse(str_contains((string)$this->open($eInviteBis, $eUser), 'name="tos"'), 'une seconde invitation ne les redemande pas');

		$action = $this->postAs('structure/invite:doJoin', $eUser['id'], ['key' => $eInviteBis['key'], 'do' => '1']);

		$this->assertEquals(\RedirectAction::class, $action[0], 'et s\'accepte sans elles : '.json_encode($action[1]));

	}

	/** L'équipe d'un réseau entre sans qu'une ferme à créer lui soit proposée. */
	public function testTheTeamIsNotAskedForAFarm(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eUser = $this->createUser('zztest.g283.equipe@example.org');

		foreach(['member' => TRUE, 'supervisor' => FALSE, 'advisor' => FALSE, 'admin' => FALSE] as $role => $isAsked) {

			$html = (string)$this->open($this->createInvite($eStructure, $role, $eUser['email']), $eUser);

			$this->assertTrue(str_contains($html, 'data-ajax-form="/structure/invite:doJoin"'), $role.' peut rejoindre');
			$this->assertEquals($isAsked, str_contains($html, '/demarrer/ferme'), $role.' : la création d\'une ferme');

		}

	}

	/** Déjà membre, le lien mène au réseau, comme l'ancienne page de bienvenue. */
	public function testAMemberIsLedToTheNetwork(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eInvite = $this->createInvite($eStructure, 'member');
		$eUserMember = $this->getUser('decor.f1.admin@example.org');

		$this->assertEquals('redirection '.StructureUi::url($eStructure).'?success=structure\\Invite::alreadyMember', $this->open($eInvite, $eUserMember), 'l\'invitation mène au réseau');
		$this->assertEquals('redirection '.StructureUi::url($eStructure), $this->open($eInvite, $eUserMember, page: 'structure/invite:welcome'), 'la page de bienvenue aussi');

	}

	/**
	 * Une personne invitée par e-mail entre par le lien partagé : son accueil ne lui montre plus l'invitation, que rien n'y
	 * retirerait. Celle d'un autre réseau y reste.
	 */
	public function testAnInvitationLeavesTheHomeOnceTheNetworkIsJoined(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eUser = $this->getUser(self::FARMER);

		$eInvite = $this->createInvite($eStructure, 'member', self::FARMER);
		$eInviteOther = $this->createInvite($this->getStructure(FixtureLib::G5), 'member', self::FARMER);
		$eInviteLink = $this->createInvite($eStructure, 'member');

		$this->assertEquals([$eInvite['id'], $eInviteOther['id']], $this->getHomeInvites($eUser, [$eInvite, $eInviteOther]), 'l\'accueil montre les deux invitations');

		$action = $this->postAs('structure/invite:doJoin', $eUser['id'], [
			'key' => $eInviteLink['key'],
			'do' => '1',
			'tos' => '1',
			'structureProducer' => ''
		]);

		$this->assertEquals(\RedirectAction::class, $action[0], 'la personne entre par le lien');
		$this->assertTrue($this->isIn($eUser, $eStructure), 'elle est membre');
		$this->assertEquals(Invite::PENDING, $this->reload($eInvite)['status'], 'l\'invitation à son adresse est toujours en attente');

		$this->assertEquals([$eInviteOther['id']], $this->getHomeInvites($eUser, [$eInvite, $eInviteOther]), 'l\'accueil ne montre plus que celle du réseau à rejoindre');

	}

	/** Une invitation se refuse par la personne invitée, et un lien, qui n'est à personne, par aucun invité. */
	public function testOnlyTheInvitedPersonRefuses(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eUser = $this->getUser(self::FARMER);
		$refusal = 'data-ajax="/structure/invite:doDelete"';

		$eInviteLink = $this->createInvite($eStructure, 'member');
		$eInviteOther = $this->createInvite($eStructure, 'member', 'zztest.g283.refus@example.org');
		$eInvite = $this->createInvite($eStructure, 'member', self::FARMER);

		$this->assertTrue(str_contains((string)$this->open($eInvite, $eUser), $refusal), 'la personne invitée peut refuser');
		$this->assertFalse(str_contains((string)$this->open($eInviteLink, $eUser), $refusal), 'un lien ne propose pas de refuser');

		foreach(['un lien' => $eInviteLink, 'l\'invitation d\'une autre adresse' => $eInviteOther] as $label => $eInviteForeign) {

			$action = $this->postAs('structure/invite:doDelete', $eUser['id'], ['id' => (string)$eInviteForeign['id'], 'origin' => 'invitation']);

			$this->assertEquals(\NotAllowedAction::class, $action[0], $label.' ne se refuse pas');
			$this->assertTrue($this->reload($eInviteForeign)->notEmpty(), $label.' est toujours là');

		}

		$action = $this->postAs('structure/invite:doDelete', $eUser['id'], ['id' => (string)$eInvite['id'], 'origin' => 'invitation']);

		$this->assertEquals([\RedirectAction::class, \Lime::getHostUrl().'?success=structure\\Invite::refused'], $action, 'refusée, l\'invitation ramène à l\'accueil');
		$this->assertTrue($this->reload($eInvite)->empty(), 'et n\'existe plus');

		$eInvite = $this->createInvite($eStructure, 'member', self::FARMER);

		// Hors du Lib, qui écrit les adresses en minuscules : le cas éprouve une invitation enregistrée avant cette règle.
		Invite::model()->update($eInvite, ['email' => mb_strtoupper(self::FARMER)]);

		$this->assertTrue(str_contains((string)$this->open($this->reload($eInvite), $eUser), $refusal), 'saisie en majuscules, l\'adresse est la même');

		$action = $this->postAs('structure/invite:doDelete', $eUser['id'], ['id' => (string)$eInvite['id'], 'origin' => 'invitation']);

		$this->assertEquals(\RedirectAction::class, $action[0], 'et l\'invitation se refuse aussi : '.json_encode($action[1] ?? NULL));

	}

	/** La ferme F4 entre dans le réseau avec cette réponse sur sa production : l'accès écrit, et où la personne arrive. */
	private function assertAccess(array $input, int $expected, string $label): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eUser = $this->getUser(self::FARMER);
		$eInvite = $this->createInvite($eStructure, 'member');

		$action = $this->postAs('structure/invite:doJoin', $eUser['id'], $input + [
			'key' => $eInvite['key'],
			'do' => '1',
			'tos' => '1',
			'structureProducer' => (string)FixtureLib::F4
		]);

		$this->assertEquals([\RedirectAction::class, StructureUi::url($eStructure).'?success=structure\\Invite::joinedNetwork'], $action, 'la personne arrive sur le réseau');

		$cAffiliation = Affiliation::model()
			->select(['structureProducer', 'shareProduction', 'shareProductionExport'])
			->whereUser($eUser)
			->whereStructureCommunity($eStructure)
			->getCollection();

		$this->assertEquals([FixtureLib::F4], array_values($cAffiliation->getColumnCollection('structureProducer')->getIds()), 'sa ferme y entre');
		$this->assertEquals([$expected, 0], [$cAffiliation->first()['shareProduction']->get(), $cAffiliation->first()['shareProductionExport']->get()], $label);

	}

	/** La page de l'invitation sous ce compte : son contenu, ou « redirection » et l'adresse où elle mène. */
	private function open(Invite $eInvite, \user\User $eUser, array $get = [], string $page = '/invitation'): string {

		$data = new \stdClass();
		$action = $this->replayPage($page, NULL, 'GET', $eUser, ['key' => $eInvite['key']] + array_map(strval(...), $get), data: $data, rethrow: TRUE);

		$this->forgetStatics();

		if($action instanceof \RedirectAction) {
			return 'redirection '.new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($action);
		}

		if($action instanceof \ViewAction === FALSE) {
			return get_class($action);
		}

		// L'écran se rend pour la personne qui l'ouvre
		\user\ConnectionLib::setOnline($eUser);

		try {
			return new InviteUi()->check($data->eInvite);
		} finally {
			\user\ConnectionLib::setOnline(new \user\User());
			$this->forgetStatics();
		}

	}

	/** Parmi ces invitations, celles que l'accueil de ce compte prépare. */
	private function getHomeInvites(\user\User $eUser, array $invites): array {

		// Ce que `main\PageLib::common()` pose avant toute page, et que l'accueil lit
		$data = new \stdClass();
		$data->ccStructureUser = StructureLib::getByUser($eUser, withFeature: TRUE, index: ['type', 'id']);
		$data->nStructureUser = $data->ccStructureUser->countByDepth();
		$data->hasLearning = FALSE;
		$data->hasCommunityHome = FALSE;
		$data->notificationsUnseen = [];

		$action = $this->replayPage('', NULL, 'GET', $eUser, [], data: $data, rethrow: TRUE);

		$this->forgetStatics();

		$this->assertTrue($action instanceof \ViewAction, 'l\'accueil s\'ouvre : '.$this->describeThrown($action));

		return array_values(array_intersect(array_map(fn(Invite $eInvite) => $eInvite['id'], $invites), $data->cInvite->getIds()));

	}

	/** Les réponses à « Quelle ferme partagez-vous ? », chacune cochée ou non. */
	private function getFarms(string $html): array {

		$farms = [];

		preg_match_all('/<input[^>]*name="structureProducer"[^>]*>/', $html, $inputs);

		foreach($inputs[0] as $input) {
			preg_match('/value="(\d+)"/', $input, $value);
			$farms[(int)$value[1]] = (preg_match('/\schecked\b/', $input) === 1);
		}

		return $farms;

	}

	/** Le choix des ateliers, dernière étape de la création d'une ferme. */
	private function saveProductions(int $structure, \user\User $eUser, string $key): array {

		$eSystem = System::model()
			->select(['id'])
			->whereStructure($structure)
			->get();

		return $this->postAs('structure/system:doUpdateProductions', $eUser['id'], [
			'id' => (string)$eSystem['id'],
			'inviteKey' => $key,
			'fqn' => ['maraichage' => 'maraichage'],
			'organic' => ['maraichage' => Production::NO]
		]);

	}

	/** La page où le formulaire d'inscription ouvert par l'invitation envoie. */
	private function getSignUpPage(Invite $eInvite): ?string {

		$getBefore = $_GET;
		$_GET = ['invite' => $eInvite['key']];

		$data = new \stdClass();
		$data->eUser = \user\UserLib::getNew();
		$data->source = NULL;
		$data->__page = ['name' => '/inscription'];

		try {

			\user\ConnectionLib::loadSignUp($data);

			$html = new \user\UserUi()->signUp(\user\UserUi::urlSignUp($data->eUser), $data->eUser, $data->eInvite);

		} finally {
			$_GET = $getBefore;
		}

		return (preg_match('/<form[^>]*data-ajax-form="([^"]*)"/', $html, $match) === 1) ? $match[1] : NULL;

	}

	/** Une inscription par sa page, et l'adresse où elle envoie. */
	private function signUp(string $page, string $email, array $input): string {

		$password = bin2hex(random_bytes(12));

		$this->clearThrottle();

		$action = $this->replayPage('user/signUp', $page, 'POST', new \user\User(), $input + [
			'type' => \user\User::PRIVATE,
			'firstName' => 'zzTest',
			'lastName' => 'G283',
			'email' => $email,
			'deliveryCountry' => \user\CountryLib::getByCode('FR')['id'],
			'password' => $password,
			'passwordBis' => $password,
			'tos' => '1'
		], rethrow: TRUE);

		\session\SessionLib::clean();
		$this->clearThrottle();
		$this->forgetStatics();

		if($action instanceof \RedirectAction) {
			return new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($action);
		}

		if($action instanceof \FailAction) {
			$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action);
			return 'refus '.(is_string($fail) ? $fail : implode(', ', array_column($fail->format(), 0)));
		}

		return get_class($action);

	}

	private function clearThrottle(): void {

		foreach(['sign-up-ip', 'invite-ip'] as $counter) {
			\user\ThrottleLib::clear($counter, self::IP);
		}

	}

	private function getUser(string $email): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail($email)
			->get();

	}

	private function createUser(string $email): \user\User {

		$eUser = new \user\User([
			'firstName' => 'zzTest',
			'lastName' => 'G283',
			'email' => $email,
			'visibility' => \user\User::PRIVATE,
			'roleCustomer' => FALSE,
			'roleProducer' => TRUE,
			'roleConsultant' => FALSE,
			'roleTeacher' => FALSE
		]);

		// Hors build() : le compte n'est que le décor d'une entrée dans le réseau, ses règles sont éprouvées par le package user.
		\user\UserLib::create($eUser);

		return \user\UserLib::getById($eUser['id'], \user\User::getSelection());

	}

	/** Le compte devient administrateur d'une ferme où il a un autre rôle. */
	private function administrate(int $structure, \user\User $eUser): void {

		$eMember = Member::model()
			->select(['id'])
			->whereStructure($structure)
			->whereUser($eUser)
			->whereStatus(Member::IN)
			->get();

		$eMember['role'] = RoleLib::getOne($this->getStructure($structure), 'admin');

		// Hors du Lib, qui préviendrait l'équipe du changement : seul le rôle compte pour la liste des fermes à partager
		Member::model()
			->select(['role'])
			->update($eMember);

		$this->forgetMemoized();

	}

	private function isIn(\user\User $eUser, Structure $eStructure): bool {

		return Member::model()
			->whereStructure($eStructure)
			->whereUser($eUser)
			->whereStatus(Member::IN)
			->exists();

	}

	private function reload(Invite $eInvite): Invite {
		return InviteLib::getById($eInvite['id'], Invite::getSelection());
	}

	/** Une invitation à ce rôle, réservée à l'adresse ou ouverte à qui en a le lien. */
	private function createInvite(Structure $eStructure, string $role, ?string $email = NULL): Invite {

		$eInvite = new Invite([
			'structure' => $eStructure,
			'type' => Invite::MEMBER,
			'memberRole' => RoleLib::getOne($eStructure, $role),
			'email' => $email,
			'limit' => NULL,
			'expiresAt' => NULL,
			'notifyEmail' => FALSE,
			'sendMail' => FALSE
		]);

		// Hors build(), qui refuserait un lien d'administrateur et une adresse déjà membre : le décor pose l'invitation que
		// le cas éprouve.
		InviteLib::create($eInvite);

		return $this->reload($eInvite);

	}

}
?>
