<?php
namespace network;

/**
 * La page des membres sous un sous-groupe (`/groupe/{id}/membres/{section}`). L'équipe d'un réseau y lit qui y est rangé, sans
 * elle-même, avec les invitations qui y rangent et le nom du sous-groupe ; un producteur y garde l'équipe, à qui il écrit de là ;
 * l'ancienne adresse du tableau de bord d'un sous-groupe y mène. Un groupe de formation borne ses invitations de même, et y garde
 * son équipe et l'ancienne adresse.
 *
 * Décor : celui de `ProducerDecorTest`, des comptes et des sous-groupes neufs, et l'organisme de formation G2.
 *
 * Lancement : dev/test package=network file=SectionMembers
 */
class SectionMembersTest extends ProducerDecorTest {

	const TRAINER = 'decor.g2.enseignant@example.org';

	/** Le rôle borné du cas en cours, que la transaction emporte avec lui. */
	private \structure\Role $eRoleBounded;

	public function setUp(): void {

		parent::setUp();

		$this->eRoleBounded = new \structure\Role();

	}

	/** Trois personnes sont rangées dans le sous-groupe, dont un conseiller : elles seules sont listées, et le compte dit trois. */
	public function testSectionListsItsMembers(): void {

		$eUserAdmin = $this->createMember('admin', new \Collection([$this->eStructureNetwork]));
		$eUserAdvisor = $this->createMember('advisor', new \Collection([$this->eStructureNetwork]));
		$eUserFirst = $this->createMember('member', new \Collection([$this->eStructureNetwork]));
		$eUserSecond = $this->createMember('member', new \Collection([$this->eStructureNetwork]));
		$eUserElsewhere = $this->createMember('member', new \Collection([$this->eStructureNetwork]));

		$eSection = $this->createSection($this->eStructureNetwork, 'zzTest Plaine', [$eUserAdvisor, $eUserFirst, $eUserSecond]);
		$eSectionOther = $this->createSection($this->eStructureNetwork, 'zzTest Montagne', [$eUserElsewhere]);
		$eSectionEmpty = $this->createSection($this->eStructureNetwork, 'zzTest Littoral', []);

		$ePerson = $this->createPerson('zzTest Sans compte');

		$data = $this->openMembers($this->eStructureNetwork, $eUserAdmin);

		$this->assertEquals([], array_diff($this->getIds([$eUserAdmin, $eUserAdvisor, $eUserFirst, $eUserSecond, $eUserElsewhere]), $this->getUsers($data)), 'sans sous-groupe, tous les membres sont listés, équipe comprise');
		$this->assertTrue($data->cPerson->offsetExists($ePerson['id']), 'et la personne sans compte');

		$data = $this->openMembers($this->eStructureNetwork, $eUserAdmin, $eSection);

		$this->assertEquals($this->getIds([$eUserAdvisor, $eUserFirst, $eUserSecond]), $this->getUsers($data), 'le sous-groupe liste qui y est rangé, sans l\'administratrice qui le lit');
		$this->assertEquals(3, $data->members, 'et les compte');
		$this->assertTrue($data->cPerson->empty(), 'une personne sans compte n\'y est jamais rangée');

		$data = $this->openMembers($this->eStructureNetwork, $eUserAdmin, $eSectionOther);

		$this->assertEquals($this->getIds([$eUserElsewhere]), $this->getUsers($data), 'l\'autre sous-groupe liste le sien');

		$data = $this->openMembers($this->eStructureNetwork, $eUserAdmin, $eSectionEmpty);

		$this->assertEquals([], $this->getUsers($data), 'un sous-groupe vide ne liste personne');

		$data = $this->openMembers($this->eStructureNetwork, $eUserAdmin, new \structure\Section(['id' => $eSectionEmpty['id'] + 1000000]));

		$this->assertTrue($data->eSection->empty(), 'une adresse au sous-groupe inconnu n\'en choisit aucun');
		$this->assertTrue($data->cPerson->offsetExists($ePerson['id']), 'et lit tout le réseau, personnes sans compte comprises');

	}

	/** Un producteur, qui lit tout le réseau, ouvre un sous-groupe où personne de l'équipe n'est rangé : il la lit quand même. */
	public function testFarmerKeepsTheTeam(): void {

		$eUserAdmin = $this->createMember('admin', new \Collection([$this->eStructureNetwork]));
		$eUserAdvisor = $this->getUser(self::ADVISOR);
		$eUserFirst = $this->createMember('member', new \Collection([$this->eStructureNetwork]));
		$eUserReader = $this->createMember('member', new \Collection([$this->eStructureNetwork]));

		$eSection = $this->createSection($this->eStructureNetwork, 'zzTest Plaine', [$eUserFirst]);
		$eSectionReader = $this->createSection($this->eStructureNetwork, 'zzTest Montagne', [$eUserReader]);

		$team = $this->getIds([$eUserAdvisor, $eUserAdmin]);

		foreach([
			['le sien', $eSectionReader, $eUserReader],
			['un autre', $eSection, $eUserFirst]
		] as [$label, $eSectionOpened, $eUserListed]) {

			$data = $this->openMembers($this->eStructureNetwork, $eUserReader, $eSectionOpened);

			$this->assertEquals(NULL, $data->sectionScope, 'le témoin, sous '.$label.' : il n\'est borné à aucun sous-groupe');
			$this->assertEquals([...$team, $eUserListed['id']], $this->getUsers($data), 'sous '.$label.', il lit toute l\'équipe et le producteur qui y est rangé, sans celui de l\'autre');
			$this->assertEquals(1, $data->members, 'et le compte ne dit que ce dernier');

		}

	}

	/** Un lecteur borné à ses sous-groupes lit l'équipe et ses voisins, jamais une personne bornée à un autre sous-groupe. */
	public function testBoundedReaderKeepsTheTeam(): void {

		$eUserAdvisor = $this->getUser(self::ADVISOR);
		$eUserReader = $this->createBounded();
		$eUserNear = $this->createBounded();
		$eUserElsewhere = $this->createBounded();

		$eSection = $this->createSection($this->eStructureNetwork, 'zzTest Plaine', [$eUserReader, $eUserNear]);
		$eSectionOther = $this->createSection($this->eStructureNetwork, 'zzTest Montagne', [$eUserElsewhere]);

		foreach([
			['sans sous-groupe', new \structure\Section()],
			['sous le sien', $eSection],
			['sous un autre', $eSectionOther]
		] as [$label, $eSectionOpened]) {

			$data = $this->openMembers($this->eStructureNetwork, $eUserReader, $eSectionOpened);

			$this->assertEquals([$eSection['id']], $data->sectionScope, 'le témoin, '.$label.' : sa portée est son sous-groupe');
			$this->assertEquals([], array_diff($this->getIds([$eUserAdvisor, $eUserReader, $eUserNear]), $this->getUsers($data)), $label.', il lit l\'équipe et son sous-groupe');
			$this->assertFalse(in_array($eUserElsewhere['id'], $this->getUsers($data)), 'et personne d\'un autre');

		}

	}

	/** Dans un réseau, l'administrateur lit sous un sous-groupe les invitations qui y rangent, et toutes sans sous-groupe. */
	public function testInvitesOfTheSection(): void {
		$this->assertInvitesOfTheSection($this->eStructureNetwork, $this->createMember('admin', new \Collection([$this->eStructureNetwork])), 'member');
	}

	/** Dans un groupe de formation de même, promotion par promotion. */
	public function testInvitesOfThePromotion(): void {

		$eStructure = \structure\StructureLib::getById(\structure\FixtureLib::G2);
		$eUserTrainer = $this->getUser(self::TRAINER);

		if($this->assertDecorPresent($eStructure->notEmpty() and $eUserTrainer->notEmpty(), 'l\'organisme de formation G2 et son formateur') === FALSE) {
			return;
		}

		$this->assertInvitesOfTheSection($eStructure, $eUserTrainer, 'student');

	}

	/** Trois invitations : une dans chaque sous-groupe, une sans sous-groupe. */
	private function assertInvitesOfTheSection(\structure\Structure $eStructure, \user\User $eUserAdmin, string $role): void {

		$eSection = $this->createSection($eStructure, 'zzTest Plaine', []);
		$eSectionOther = $this->createSection($eStructure, 'zzTest Montagne', []);

		$eInvite = $this->createInvite($eStructure, $eUserAdmin, $role, $eSection);
		$eInviteOther = $this->createInvite($eStructure, $eUserAdmin, $role, $eSectionOther);
		$eInviteAlone = $this->createInvite($eStructure, $eUserAdmin, $role, new \structure\Section());

		$getInvites = fn(\structure\Section $eSectionOpened) => array_values(array_intersect(
			$this->getIds([$eInvite, $eInviteOther, $eInviteAlone]),
			$this->openMembers($eStructure, $eUserAdmin, $eSectionOpened)->cInvite->getIds()
		));

		$this->assertEquals($this->getIds([$eInvite, $eInviteOther, $eInviteAlone]), $getInvites(new \structure\Section()), 'sans sous-groupe, les trois invitations');
		$this->assertEquals([$eInvite['id']], $getInvites($eSection), 'sous un sous-groupe, la sienne, sans celle qui n\'en range dans aucun');
		$this->assertEquals([$eInviteOther['id']], $getInvites($eSectionOther), 'sous l\'autre, l\'autre');

	}

	/** Le seul sous-groupe d'un réseau se nomme en tête de sa page, et rien ne le nomme quand il n'est pas choisi. */
	public function testTheOnlySectionIsNamed(): void {

		$eUserAdmin = $this->createMember('admin', new \Collection([$this->eStructureNetwork]));
		$eSection = $this->createSection($this->eStructureNetwork, 'zzTest Plaine & coteaux', [$eUserAdmin]);

		$getLine = function(\structure\Section $eSectionOpened) use($eUserAdmin): string {

			$data = $this->openMembers($this->eStructureNetwork, $eUserAdmin, $eSectionOpened);

			$this->assertEquals(1, $data->cSection->count(), 'le témoin : le réseau a un seul sous-groupe');

			return new \structure\StructureNetworkUi()->getSectionLine($data->eStructure, $data->cSection, $data->cSectionClosed, $data->eSection, $data->sectionChoice, $data->sectionApply);

		};

		$this->assertTrue(str_contains($getLine($eSection), encode('zzTest Plaine & coteaux')), 'choisi, il se nomme');
		$this->assertEquals('', $getLine(new \structure\Section()), 'sans choix, la barre n\'a rien à proposer');

	}

	/** L'ancienne adresse d'un sous-groupe de réseau mène à ses membres, pour l'équipe, un producteur et un lecteur borné. */
	public function testOldAddressLeadsToTheMembers(): void {

		$eUserFarmer = $this->getUser(self::FARMER);
		$eUserBounded = $this->createBounded();

		$eSection = $this->createSection($this->eStructureNetwork, 'zzTest Plaine', [$eUserFarmer, $eUserBounded]);
		$eSectionOther = $this->createSection($this->eStructureNetwork, 'zzTest Montagne', []);

		foreach(['le conseiller' => $this->getUser(self::ADVISOR), 'un producteur' => $eUserFarmer, 'un lecteur borné' => $eUserBounded] as $label => $eUser) {

			foreach([$eSection, $eSectionOther] as $eSectionOpened) {

				[$action] = $this->openPage('groupe/'.$this->eStructureNetwork['id'].'/section/'.$eSectionOpened['id'], ['id' => (string)$this->eStructureNetwork['id'], 'section' => (string)$eSectionOpened['id']], $eUser);

				$this->assertEquals(
					[\RedirectAction::class, '/groupe/'.$this->eStructureNetwork['id'].'/membres/'.$eSectionOpened['id']],
					[get_class($action), ($action instanceof \RedirectAction) ? new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($action) : NULL],
					$label.' arrive sur les membres de '.$eSectionOpened['name']
				);

			}

		}

		[$action] = $this->openPage('groupe/'.$this->eStructureNetwork['id'].'/section/'.$eSection['id'], ['id' => (string)$this->eStructureNetwork['id'], 'section' => (string)$eSection['id']], $this->getUser(self::TRAINER));

		$this->assertFalse($action instanceof \RedirectAction, 'une personne étrangère au réseau n\'est menée nulle part');

	}

	/** L'accueil d'un réseau ne se choisit pas par sous-groupe ; pour un lecteur borné aux siens, il ne compte que ce qu'il lit. */
	public function testHomeIsTheWholeNetwork(): void {

		$eUserAdvisor = $this->getUser(self::ADVISOR);
		$eUserBounded = $this->createBounded();
		$eUserElsewhere = $this->createBounded();

		$this->createSection($this->eStructureNetwork, 'zzTest Plaine', [$eUserBounded]);
		$this->createSection($this->eStructureNetwork, 'zzTest Montagne', [$eUserElsewhere]);

		$read = fn(\user\User $eUser): \stdClass => $this->renderPage('groupe/'.$this->eStructureNetwork['id'], ['id' => (string)$this->eStructureNetwork['id']], $eUser);

		$dataAdvisor = $read($eUserAdvisor);
		$dataBounded = $read($eUserBounded);

		$this->assertFalse($dataAdvisor->sectionApply, 'le conseiller n\'y choisit pas de sous-groupe');
		$this->assertTrue($dataBounded->sectionApply, 'le lecteur borné garde le sien nommé');
		$this->assertEquals($dataAdvisor->membersTotal, $dataAdvisor->members, 'le conseiller y lit tout le réseau');
		$this->assertEquals(1, $dataBounded->members, 'le lecteur borné n\'y compte que son sous-groupe');

	}

	/** Un groupe de formation garde le tableau de bord d'une promotion, et son équipe dans la liste. */
	public function testEducationIsUnchanged(): void {

		$eStructure = \structure\StructureLib::getById(\structure\FixtureLib::G2);
		$eUserTrainer = $this->getUser(self::TRAINER);

		if($this->assertDecorPresent($eStructure->notEmpty() and $eUserTrainer->notEmpty(), 'l\'organisme de formation G2 et son formateur') === FALSE) {
			return;
		}

		$eUserStudent = $this->createMember('student', new \Collection([$eStructure]));
		$eUserElsewhere = $this->createMember('student', new \Collection([$eStructure]));
		$eSection = $this->createSection($eStructure, 'zzTest Promotion', [$eUserStudent]);

		$users = $this->getUsers($this->openMembers($eStructure, $eUserTrainer, $eSection));

		$this->assertEquals([], array_diff($this->getIds([$eUserTrainer, $eUserStudent]), $users), 'la promotion liste son étudiant et l\'équipe');
		$this->assertFalse(in_array($eUserElsewhere['id'], $users), 'sans l\'étudiant d\'une autre');

		[$action] = $this->openPage('groupe/'.$eStructure['id'].'/section/'.$eSection['id'], ['id' => (string)$eStructure['id'], 'section' => (string)$eSection['id']], $eUserTrainer);

		$this->assertEquals('CommunityAction', get_class($action), 'son tableau de bord s\'ouvre à l\'ancienne adresse');

	}

	/** Les données de la page des membres telles que la vue les reçoit, filtre compris. */
	private function openMembers(\structure\Structure $eStructure, \user\User $eUser, \structure\Section $eSection = new \structure\Section()): \stdClass {

		$path = 'groupe/'.$eStructure['id'].'/membres';
		$input = ['id' => (string)$eStructure['id']];

		if($eSection->notEmpty()) {
			$path .= '/'.$eSection['id'];
			$input['section'] = (string)$eSection['id'];
		}

		return $this->renderPage($path, $input, $eUser);

	}

	/** Les comptes listés, dans l'ordre de leur identifiant. */
	private function getUsers(\stdClass $data): array {

		$users = [];

		foreach($data->ccMember as $cMember) {
			foreach($cMember as $eMember) {
				$users[] = $eMember['user']['id'];
			}
		}

		sort($users);

		return $users;

	}

	private function getIds(array $elements): array {
		return array_map(fn(\Element $e) => $e['id'], $elements);
	}

	/** Un membre du réseau dont le rôle ne lit que ses sous-groupes. */
	private function createBounded(): \user\User {

		$eUser = $this->createMember('member', new \Collection([$this->eStructureNetwork]));

		if($this->eRoleBounded->empty()) {
			$this->eRoleBounded = $this->createRoleBounded();
		}

		$eMember = \structure\MemberLib::getByUserAndStructure($eUser, $this->eStructureNetwork);
		$eMember['role'] = $this->eRoleBounded;

		\structure\MemberLib::update($eMember, ['role']);

		return $eUser;

	}

	private function createRoleBounded(): \structure\Role {

		$eRole = new \structure\Role([
			'structure' => $this->eStructureNetwork,
			'name' => 'zzTest Membre borné',
			'sections' => \structure\Role::OWN
		]);

		// Hors build(), qui ne construit pas la portée : elle se fixe à la création du groupe, et `SectionLib::getScope()` l'admet dans un réseau.
		\structure\RoleLib::create($eRole);

		return $eRole;

	}

	private function createPerson(string $lastName): Person {

		$ePerson = new Person([
			'community' => $this->eStructureNetwork,
			'firstName' => NULL,
			'lastName' => $lastName,
			'email' => NULL
		]);

		// Hors build() : le test veut une personne sans adresse, donc sans compte à rattacher.
		PersonLib::create($ePerson);

		return $ePerson;

	}

}
?>
