<?php
namespace structure;

require_once __DIR__.'/PageReplayFixture.php';

/**
 * L'appel à inviter n'a pas sa place sur l'onglet Membres (lot membres-sans-accueil du chantier
 * INRAE) : le bouton d'invitation est déjà dans le titre de cet onglet. Les autres écrans du groupe
 * le gardent.
 *
 * Décor : le groupe silencieux G5, dont le lecteur principal est l'administrateur et le seul membre,
 * sans sous-groupe, c'est-à-dire exactement l'état `INVITE` (`StructureCommunityLib::getStateManage()`).
 *
 * La forme de l'appel se lit sur les pages rendues avec leur gabarit : l'affiche ouvre l'accueil et une page sans autre
 * contenu, le bloc court précède une liste (décidé le 2026-12-27).
 *
 * Lancement : dev/test package=structure file=CommunityOnboarding
 */
class CommunityOnboardingTest extends CommunityRouteTest {

	use PageReplayFixture;

	public function setUp(): void {

		parent::setUp();

		// `run()` lit le groupe sur cette propriété : G4 a plusieurs membres, donc aucun appel à inviter.
		$this->communitySharing = $this->communitySilent;

		// Le décor laisse G5 en mise en route, qui tait l'appel à l'action hors de l'accueil.
		if($this->hasDecor()) {
			FeatureLib::updateFeature($this->getStructure($this->communitySilent), 'hasStart', FALSE);
			$this->forgetStatics();
		}

	}

	public function testMembersHideInvite(): void {

		$data = $this->run('membres', $this->user);

		$this->assertTrue($data instanceof \stdClass, 'la page Membres de G5 n\'a pas rendu sa vue');
		$this->assertEquals(StructureCommunityLib::NOTHING, $data->onboarding['state'], 'Membres affiche encore l\'appel à inviter');

	}

	public function testFarmsKeepInvite(): void {

		$data = $this->run('fermes', $this->user);

		$this->assertTrue($data instanceof \stdClass, 'la page Fermes de G5 n\'a pas rendu sa vue');
		$this->assertEquals(StructureCommunityLib::INVITE, $data->onboarding['state'], 'Fermes a perdu l\'appel à inviter : le contrôle de Membres ne prouve plus rien');

	}

	/**
	 * Le bloc vide de l'onglet Fermes ne demande pas de ferme à qui l'accueil n'en demande pas :
	 * l'encadrant ne s'y voit plus proposer d'en créer une, l'administrateur garde le geste.
	 * Relevé le 2026-12-11 par la relecture de G199b.
	 */
	public function testFarmsEmptyAsksFarmOnlyOfAdmin(): void {

		$this->communitySharing = FixtureLib::G3;

		$eStructure = $this->getStructure(FixtureLib::G3);

		$eRoleSupervisor = RoleLib::getOne($eStructure, 'supervisor');
		$eRoleAdmin = RoleLib::getOne($eStructure, 'admin');

		if($this->assertDecorPresent($eRoleSupervisor->notEmpty() and $eRoleAdmin->notEmpty(), 'G3 porte les rôles fixes Encadrant et Administrateur') === FALSE) {
			return;
		}

		$eUserSupervisor = $this->createUser('decor.onboarding.carte.encadrant@example.org', $eStructure, $eRoleSupervisor);
		$eUserAdmin = $this->createUser('decor.onboarding.carte.admin@example.org', $eStructure, $eRoleAdmin);

		$html = $this->renderFarmsEmpty($eUserSupervisor);

		$this->assertTrue($html !== '', 'l\'encadrant ne voit plus le bloc vide : le cas ne prouve plus rien');
		$this->assertFalse(str_contains($html, 'href="/demarrer/ferme"'), 'le bloc vide propose à l\'encadrant de créer une ferme');

		$this->forgetStatics();

		$this->assertTrue(str_contains($this->renderFarmsEmpty($eUserAdmin), 'href="/demarrer/ferme"'), 'l\'administrateur ne se voit plus proposer de créer une ferme : le cas de l\'encadrant ne prouve plus rien');

	}

	/**
	 * Le bloc que `community.v.php` rend pour ce lecteur sur un groupe sans ferme, d'après ce que la
	 * route `/fermes` a préparé. Le groupe du décor en a : les listes sont vidées au rendu.
	 */
	private function renderFarmsEmpty(\user\User $eUser): string {

		$data = $this->run('fermes', $eUser['id']);

		// `run()` rend la main hors connexion, et le bloc vide lit l'adhésion du lecteur.
		\user\ConnectionLib::setOnline($eUser);
		$this->forgetStatics();

		$class = StructureUi::getClass($data->eStructure);

		$html = new $class()->getStructures(
			$data->eStructure,
			$data->eCommunity,
			new \Collection(),
			new \Collection(),
			new \Collection(),
			$data->eStructure->canManage(),
			$data->hasShareable,
			$data->hasProducer,
			onboarding: ($data->onboarding['state'] !== StructureCommunityLib::NOTHING)
		);

		\user\ConnectionLib::setOnline(new \user\User());

		return $html;

	}

	/** Une invitation partie est le geste demandé : l'appel se tait sur chaque écran tant qu'elle attend sa réponse. */
	public function testPendingInvitationSilencesTheCall(): void {

		$eStructure = $this->getStructure($this->communitySilent);

		\user\ConnectionLib::setOnline(\user\UserLib::getById($this->user, \user\User::getSelection()));

		$cRole = RoleLib::getByStructure($eStructure);

		$eInvite = new Invite([
			'structure' => $eStructure,
			'type' => Invite::MEMBER,
			'cRole' => $cRole,
			'cSection' => new \Collection(),
		]);

		$fw = new \FailWatch();

		$eInvite->build(['memberRole', 'memberSection', 'email'], [
			'memberRole' => RoleLib::getOne($eStructure, 'member')['id'],
			'memberSection' => '',
			'email' => 'decor.onboarding.invite@example.org',
		]);

		$this->assertTrue($fw->ok(), 'l\'invitation du décor est refusée par build()');

		$this->assertEquals(StructureCommunityLib::INVITE, $this->run('fermes', $this->user)->onboarding['state'], 'le témoin : sans invitation, Fermes appelle à inviter');

		\user\ConnectionLib::setOnline(\user\UserLib::getById($this->user, \user\User::getSelection()));

		InviteLib::create($eInvite);

		$this->assertEquals(StructureCommunityLib::NOTHING, $this->run('fermes', $this->user)->onboarding['state'], 'une invitation attend, Fermes appelle encore à inviter');
		$this->assertEquals(StructureCommunityLib::NOTHING, $this->run('membres', $this->user)->onboarding['state'], 'et Membres aussi');

	}

	/**
	 * Un groupe de formation sans promotion : l'affiche ouvre l'accueil et l'onglet Fermes, qui n'a rien d'autre à montrer. Le
	 * bloc court laisse la liste des membres en haut de l'écran.
	 */
	public function testSectionForm(): void {

		$this->communitySharing = FixtureLib::G2;

		$eUser = $this->placeMember(FixtureLib::G2, 'admin');
		$gesture = ['Créez votre première promotion', ['/groupe/'.FixtureLib::G2.'/sous-groupes']];

		$this->assertForms($eUser, [
			'' => ['affiche', 'tableau-formation', ...$gesture],
			'fermes' => ['affiche', 'tableau-formation', ...$gesture],
			'membres' => ['bloc', '', ...$gesture],
		]);

	}

	/**
	 * Seul dans son réseau : l'affiche ouvre l'accueil, et l'onglet Fermes quand aucune ferme n'y est. Membres n'appelle pas à
	 * inviter, son titre en porte déjà le bouton.
	 */
	public function testInviteForm(): void {

		$eUser = \user\UserLib::getById($this->user, \user\User::getSelection());
		$gesture = ['Inviter des membres', ['/structure/invite:createMember?structure='.$this->communitySharing]];

		$this->assertForms($eUser, [
			'' => ['affiche', 'enveloppe', ...$gesture],
			'fermes' => ['bloc', '', ...$gesture],
			'membres' => ['aucun', '', '', []],
		]);

		// Par le modèle : le décor vide le groupe de ses fermes, sans jouer le départ de chacune
		Affiliation::model()
			->whereStructureCommunity($this->getStructure($this->communitySharing))
			->delete();

		$this->assertForms($eUser, ['fermes' => ['affiche', 'enveloppe', ...$gesture]]);

	}

	/** Un groupe de formation dont chaque promotion est close invite des étudiants. */
	public function testInviteStudentsForm(): void {

		// Hors build() : le type d'un groupe du décor, que ce cas change le temps de la transaction
		Structure::model()->update($this->getStructure($this->communitySharing), ['communityType' => Structure::EDUCATION]);
		$this->createSection($this->communitySharing, Section::CLOSED);

		$gesture = ['Inviter des étudiants', ['/structure/invite:createMember?structure='.$this->communitySharing]];

		$this->assertForms(\user\UserLib::getById($this->user, \user\User::getSelection()), [
			'' => ['affiche', 'enveloppe', ...$gesture],
			'fermes' => ['bloc', '', ...$gesture],
			'membres' => ['aucun', '', '', []],
		]);

	}

	/** Une promotion vient d'être créée : le bandeau garde sa forme, et son bouton la couleur des autres appels. */
	public function testSectionCreatedForm(): void {

		$eSection = $this->createSection($this->communitySharing, Section::OPEN);

		foreach(['', 'fermes'] as $path) {

			$main = $this->renderMain($path, \user\UserLib::getById($this->user, \user\User::getSelection()));
			$buttons = iterator_to_array($main->querySelectorAll('.util-block-info-actions a.btn-primary'));

			$this->assertEquals(0, $main->querySelectorAll('.util-start-poster')->length, '/'.$path.' : pas d\'affiche');
			$this->assertEquals(1, count($buttons), '/'.$path.' : un seul bouton plein');
			$this->assertTrue(str_starts_with($buttons[0]->getAttribute('href'), '/structure/invite:createMember?structure='.$this->communitySharing), '/'.$path.' : il invite');
			$this->assertTrue(str_contains($main->querySelector('.util-block-info-title')->textContent, $eSection['name']), '/'.$path.' : le bandeau nomme le sous-groupe');

		}

	}

	/** L'étudiant qui a une ferme la partage : l'affiche sur les pages sans autre contenu, le bloc court au-dessus des membres. */
	public function testShareForm(): void {

		$this->communitySharing = FixtureLib::G2;

		$eUser = \user\UserLib::getByEmail('decor.f1.admin@example.org');
		$this->placeMember(FixtureLib::G2, 'student', $eUser);

		$gesture = ['Partagez votre ferme avec le groupe', ['/groupe/'.FixtureLib::G2.'/mes-fermes', '/demarrer/ferme?producerType='.Structure::LEARNER]];

		$this->assertForms($eUser, [
			'' => ['affiche', 'personnes', ...$gesture],
			'fermes' => ['affiche', 'personnes', ...$gesture],
			'membres' => ['bloc', '', ...$gesture],
		]);

	}

	/** L'étudiant sans ferme en crée une ; le producteur d'un réseau aussi, au-dessus des fermes déjà partagées. */
	public function testFarmForm(): void {

		$this->communitySharing = FixtureLib::G2;

		$gesture = ['Créez votre ferme', ['/demarrer/ferme?producerType='.Structure::LEARNER]];
		$eUser = $this->placeMember(FixtureLib::G2, 'student');

		$this->assertForms($eUser, [
			'' => ['affiche', 'ferme-ateliers', ...$gesture],
			'membres' => ['bloc', '', ...$gesture],
		]);

		$this->communitySharing = FixtureLib::G3;

		$this->assertForms($this->placeMember(FixtureLib::G3, 'member'), [
			'fermes' => ['bloc', '', 'Créez votre ferme', ['/demarrer/ferme?network='.FixtureLib::G3]],
			'membres' => ['aucun', '', '', []],
		]);

	}

	/**
	 * Chaque page, rendue avec son gabarit, porte l'appel à l'action attendu une seule fois : sa forme, l'ami de l'affiche,
	 * son titre et l'adresse de ses gestes, le premier seul en bouton plein. Le bloc court précède un contenu, l'affiche peut
	 * tenir seule la page.
	 *
	 * @param array<string, array{0: string, 1: string, 2: string, 3: string[]}> $expected
	 */
	private function assertForms(\user\User $eUser, array $expected): void {

		foreach($expected as $path => [$form, $friend, $title, $urls]) {

			$main = $this->renderMain($path, $eUser);

			$posters = iterator_to_array($main->querySelectorAll('.util-start-poster'));
			$blocks = array_values(array_filter(iterator_to_array($main->querySelectorAll('.util-block-info')), fn(\Dom\Element $node) => $node->querySelector('.util-block-info-actions') !== NULL));

			$this->assertEquals(match($form) {
				'affiche' => [1, 0],
				'bloc' => [0, 1],
				'aucun' => [0, 0]
			}, [count($posters), count($blocks)], '/'.$path.' : '.$form);

			$node = $posters[0] ?? $blocks[0] ?? NULL;

			if($form === 'aucun' or $node === NULL) {
				continue;
			}

			$links = iterator_to_array($node->querySelectorAll('a.btn'));

			$this->assertEquals($title, trim($node->querySelector('.util-start-title, .util-block-info-title')->textContent), '/'.$path.' : le titre');
			$this->assertEquals($urls, array_map(fn(\Dom\Element $link) => $link->getAttribute('href'), $links), '/'.$path.' : les gestes');
			$this->assertEquals([0], array_keys(array_filter($links, fn(\Dom\Element $link) => $link->classList->contains('btn-primary'))), '/'.$path.' : le premier seul est plein');

			if($form === 'affiche') {
				$this->assertTrue(str_contains($node->querySelector('.util-start-friend')->getAttribute('src'), '/friends/'.$friend.'.svg'), '/'.$path.' : l\'ami');
			} else {
				// Une carte seule n'a pas de texte
				$this->assertTrue($node->nextElementSibling->childElementCount > 0, '/'.$path.' : le bloc précède un contenu');
			}

		}

	}

	/** Le `main` de la page, telle que le lecteur la reçoit : le gabarit pose l'appel à l'action au-dessus de la vue. */
	private function renderMain(string $path, \user\User $eUser): \Dom\Element {

		$this->forgetStatics();

		// Ce que le démarrage de l'application pose avant toute page (`main/Lime.s.php`), et que le rejeu ne pose pas
		$data = new \stdClass();
		$data->userDeletedAt = NULL;
		$data->hasLearning = FALSE;
		$data->hasCommunityHome = FALSE;
		$data->notificationsUnseen = [$this->communitySharing => 0];
		$data->tos = NULL;
		$data->tip = NULL;

		\user\ConnectionLib::setOnline($eUser);

		$data->ccStructureUser = StructureLib::getOnline();
		$data->nStructureUser = $data->ccStructureUser->countByDepth();

		$action = $this->replayPage(rtrim('groupe/'.$this->communitySharing.'/'.$path, '/'), NULL, 'GET', $eUser, ['id' => (string)$this->communitySharing], data: $data, rethrow: TRUE);

		new \ReflectionProperty(\ViewAction::class, 'view')->setValue($action, $this->getView(\Page::getRequest(), \Page::getName()));

		$level = ob_get_level();
		ob_start();

		try {
			$action->run();
		} finally {

			$html = '';

			while(ob_get_level() > $level) {
				$html = ob_get_clean().$html;
			}

			\user\ConnectionLib::setOnline(new \user\User());

		}

		return \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('main');

	}

	/** Le groupe hors de sa mise en route, qui tait l'appel, et `$eUser`, ou un compte neuf, membre sous le rôle `$fqn`. */
	private function placeMember(int $structure, string $fqn, \user\User $eUser = new \user\User()): \user\User {

		$eStructure = $this->getStructure($structure);
		$eRole = RoleLib::getOne($eStructure, $fqn);

		$this->assertTrue($eRole->notEmpty(), 'décor : le rôle '.$fqn.' de la structure '.$structure);

		FeatureLib::updateFeature($eStructure, 'hasStart', FALSE);

		if($eUser->empty()) {
			return $this->createUser('decor.onboarding.forme.'.$fqn.'@example.org', $eStructure, $eRole);
		}

		// Hors build(), comme `createUser()` : un membre entre par une invitation
		MemberLib::create(new Member([
			'user' => $eUser,
			'structure' => $eStructure,
			'role' => $eRole,
			'status' => Member::IN
		]));

		return $eUser;

	}

	private function createSection(int $structure, string $status): Section {

		$eSection = new Section([
			'structure' => $this->getStructure($structure),
			'name' => 'zzTest forme',
			'users' => [],
			'status' => $status
		]);

		// Hors build() : le sous-groupe n'est que le décor de l'appel, son nom n'est pas saisi
		SectionLib::create($eSection);

		return $eSection;

	}

	/**
	 * Le conseiller d'un réseau encadre le groupe, il n'y apporte pas de ferme : l'accueil ne lui
	 * demande ni d'en créer une, ni d'en partager une. Relevé le 2026-10-07 par la recette à froid
	 * côté réseau, où il lisait « Créez votre ferme ».
	 */
	public function testAdvisorIsNotAskedForFarm(): void {

		$this->communitySharing = FixtureLib::G3;

		$eUser = \user\User::model()
			->select('id')
			->whereEmail('decor.g3.conseiller@example.org')
			->get();

		$this->assertTrue($eUser->notEmpty(), 'le conseiller de G3 manque au décor');

		$data = $this->run('fermes', $eUser['id']);

		$this->assertTrue($data instanceof \stdClass, 'la page Fermes de G3 n\'a pas rendu sa vue');
		$this->assertEquals(StructureCommunityLib::NOTHING, $data->onboarding['state'], 'l\'accueil demande une ferme au conseiller');

	}

	/**
	 * L'encadrant d'un réseau y vient pour ses formations : l'accueil ne lui demande pas de créer une
	 * ferme. Le droit en décide, pas le nom du rôle : un producteur du même réseau, sans ferme lui
	 * non plus, garde la demande. Relevé le 2026-12-10 par les glaçons des formations.
	 */
	public function testSupervisorIsNotAskedForFarm(): void {

		$this->communitySharing = FixtureLib::G3;

		$eStructure = $this->getStructure(FixtureLib::G3);

		$eRoleSupervisor = RoleLib::getOne($eStructure, 'supervisor');
		$eRoleMember = RoleLib::getOne($eStructure, 'member');

		if($this->assertDecorPresent($eRoleSupervisor->notEmpty() and $eRoleMember->notEmpty(), 'G3 porte les rôles fixes Encadrant et Producteur') === FALSE) {
			return;
		}

		$eUserSupervisor = $this->createUser('decor.onboarding.encadrant@example.org', $eStructure, $eRoleSupervisor);
		$eUserMember = $this->createUser('decor.onboarding.producteur@example.org', $eStructure, $eRoleMember);

		$this->assertEquals(StructureCommunityLib::NOTHING, $this->run('fermes', $eUserSupervisor['id'])->onboarding['state'], 'l\'accueil demande une ferme à l\'encadrant');

		$this->forgetStatics();

		$this->assertEquals(StructureCommunityLib::FARM, $this->run('fermes', $eUserMember['id'])->onboarding['state'], 'le producteur sans ferme ne se voit plus demander d\'en créer une : le cas de l\'encadrant ne prouve plus rien');

		// Un rôle sur mesure qui écrit les formations, sans administrer le réseau, suit le même droit.
		// Hors build() : le rôle n'est que le décor de l'accueil, ses règles sont éprouvées par RoleLearning.
		$eRoleWriter = new Role([
			'structure' => $eStructure,
			'name' => 'zzTest Formations',
			'learning' => Role::FULL
		]);

		RoleLib::create($eRoleWriter);

		$eUserWriter = $this->createUser('decor.onboarding.formations@example.org', $eStructure, $eRoleWriter);

		$this->forgetStatics();

		$this->assertEquals(StructureCommunityLib::NOTHING, $this->run('fermes', $eUserWriter['id'])->onboarding['state'], 'l\'accueil demande une ferme à qui écrit les formations');

	}

	/**
	 * Un compte fictif, sans ferme, membre de `$eStructure` sous `$eRole`.
	 */
	private function createUser(string $email, Structure $eStructure, Role $eRole): \user\User {

		$eUser = new \user\User([
			'firstName' => 'zzTest',
			'lastName' => 'Accueil',
			'email' => $email,
			'visibility' => \user\User::PRIVATE,
			'roleCustomer' => FALSE,
			'roleProducer' => TRUE,
			'roleConsultant' => FALSE,
			'roleTeacher' => FALSE
		]);

		// Hors build() : le compte n'est que le décor de l'accueil, ses règles sont éprouvées par le package user.
		\user\UserLib::create($eUser);

		// Hors build(), comme le pose InviteLib::accept() : un membre entre par une invitation, aucun
		// formulaire ne le construit.
		MemberLib::create(new Member([
			'user' => $eUser,
			'structure' => $eStructure,
			'role' => $eRole,
			'status' => Member::IN
		]));

		return $eUser;

	}

}
?>
