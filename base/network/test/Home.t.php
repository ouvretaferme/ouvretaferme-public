<?php
namespace network;

require_once __DIR__.'/../../../commercialisation/quotation/test/QuotationBaseFixture.php';

/**
 * L'accueil d'un réseau lu par son équipe (`/groupe/{id}`) : qui est arrivé et qui est parti depuis trente jours
 * (`\learning\NetworkHomeLib::getMoves()`), ce qu'on peut créer de là (`getCreations()`), et le moment où l'appel à inviter
 * et le parcours de démarrage le laissent paraitre (`\structure\StructureCommunityLib::getStateManage()`, `hasStarted()`).
 *
 * Décor : celui de `ProducerDecorTest`, sous une horloge posée en 2030, où les membres du décor ne sont plus des arrivées, et le
 * réseau G5, dont l'administrateur est le seul membre.
 *
 * Lancement : dev/test package=network file=Home
 */
class HomeTest extends ProducerDecorTest {

	use \quotation\QuotationBaseFixture;

	const NOW = '2030-06-15 10:00:00';

	/** Administrateur de G4 et de G5, seul membre de G5. */
	const ADMIN = 'decor.c.admin@example.org';

	public function init(): void {

		parent::init();

		// Le retrait d'un membre ouvre la base du réseau, migrée ici une fois, hors de toute transaction : la
		// recopie qui y pose ses tables est du DDL.
		\structure\FixtureLib::connect($this->eStructureNetwork, migrate: TRUE);

	}

	/** Une arrivée se lit sur l'adhésion, un départ sur la fiche, que la personne parte ou que l'équipe la retire. */
	public function testArrivalsAndDepartures(): void {

		$this->setClock(self::NOW);

		$eUserAdvisor = $this->getUser(self::ADVISOR);

		$this->assertEquals([0, 0, []], $this->readMoves($eUserAdvisor), 'le témoin : rien n\'a bougé, les membres du décor sont anciens');

		$this->setClock('2030-06-15 11:00:00');
		$eUserLeft = $this->createMember('member', new \Collection([$this->eStructureNetwork]));
		$eUserRemoved = $this->createMember('member', new \Collection([$this->eStructureNetwork]));

		$this->setClock('2030-06-15 12:00:00');
		$eUserArrived = $this->createMember('member', new \Collection([$this->eStructureNetwork]));

		$this->assertEquals(3, $this->readMoves($eUserAdvisor)[0], 'trois arrivées');

		$this->setClock('2030-06-16 09:00:00');
		\structure\MemberLib::leave(\structure\MemberLib::getByUserAndStructure($eUserLeft, $this->eStructureNetwork));

		$this->setClock('2030-06-16 10:00:00');
		\structure\MemberLib::deleteInternal(\structure\MemberLib::getByUserAndStructure($eUserRemoved, $this->eStructureNetwork));

		$this->assertEquals('2030-06-16 09:00:00', $this->getSheet($eUserLeft)['leftAt'], 'partie d\'elle-même, sa fiche est datée');
		$this->assertEquals('2030-06-16 10:00:00', $this->getSheet($eUserRemoved)['leftAt'], 'retirée par l\'équipe, de même');

		$this->assertEquals([1, 2, [
			['Person', $this->getSheet($eUserRemoved)['id'], '2030-06-16 10:00:00'],
			['Person', $this->getSheet($eUserLeft)['id'], '2030-06-16 09:00:00'],
			['Member', $this->getMembership($eUserArrived)['id'], '2030-06-15 12:00:00']
		]], $this->readMoves($eUserAdvisor), 'une arrivée et deux départs, le dernier mouvement d\'abord');

		$this->assertEquals([0, 2], array_slice($this->readMoves($eUserArrived, 'advisor'), 0, 2), 'une personne de l\'équipe qui lit ne se voit pas arriver');

	}

	/** Revenue, une personne n'est plus partie, et compte comme une arrivée. */
	public function testReturnClearsTheDeparture(): void {

		$this->setClock(self::NOW);

		$eUserAdvisor = $this->getUser(self::ADVISOR);
		$eUser = $this->createMember('member', new \Collection([$this->eStructureNetwork]));

		\structure\MemberLib::leave(\structure\MemberLib::getByUserAndStructure($eUser, $this->eStructureNetwork));

		$this->assertEquals([0, 1], array_slice($this->readMoves($eUserAdvisor), 0, 2), 'le cas : elle est partie');

		$this->setClock('2030-06-20 10:00:00');
		$this->join($eUser, 'member');

		$this->assertEquals(NULL, $this->getSheet($eUser)['leftAt'], 'sa fiche n\'a plus de date de départ');
		$this->assertEquals([1, 0], array_slice($this->readMoves($eUserAdvisor), 0, 2), 'l\'accueil la voit arriver, plus partir');

	}

	/** L'état de la fiche et sa date décident d'un départ, jamais son compte. */
	public function testTheAccountDoesNotDecide(): void {

		$this->setClock(self::NOW);

		$eUserAdvisor = $this->getUser(self::ADVISOR);
		$eUser = $this->createMember('member', new \Collection([$this->eStructureNetwork]));

		\structure\MemberLib::leave(\structure\MemberLib::getByUserAndStructure($eUser, $this->eStructureNetwork));

		$ePersonLeft = $this->getSheet($eUser);

		PersonLib::detachByUser($eUser);

		$this->assertTrue($this->getSheet($eUser)->empty(), 'le cas : son compte fermé, la fiche n\'en a plus');
		$this->assertEquals([0, 1, [['Person', $ePersonLeft['id'], self::NOW]]], $this->readMoves($eUserAdvisor), 'elle reste partie');

		// Retirées de l'annuaire sans avoir été membres, l'une sans compte, l'autre avec le sien
		$ePersonAlone = $this->createSheet('zzTest Jamais membre');
		$ePersonAccount = $this->createSheet('zzTest Avec un compte');

		// Hors Lib : `attachByUser()` ne rattache qu'à la connexion d'un compte vérifié, que ce cas n'a pas à jouer.
		Person::model()->update($ePersonAccount, ['user' => $this->getUser(self::ADMIN)]);

		foreach([$ePersonAlone, $ePersonAccount] as $ePerson) {

			$action = $this->replayPage('network/person', 'doUpdateStatus', 'POST', $eUserAdvisor, ['id' => (string)$ePerson['id'], 'status' => Person::INACTIVE]);

			$this->assertEquals(\RedirectAction::class, get_class($action), 'la page retire la fiche');

			$ePersonWritten = Person::model()->select(['status', 'leftAt'])->whereId($ePerson['id'])->get();

			$this->assertEquals([Person::INACTIVE, NULL], [$ePersonWritten['status'], $ePersonWritten['leftAt']], 'ancienne, sans date de départ');

		}

		$this->assertEquals([0, 1], array_slice($this->readMoves($eUserAdvisor), 0, 2), 'et l\'accueil n\'en dit rien');

	}

	/** Trente jours, trois rangs, un seul réseau. */
	public function testBounds(): void {

		$this->setClock(self::NOW);

		$eUserAdvisor = $this->getUser(self::ADVISOR);

		// Hors Lib : les dates de part et d'autre de la borne ne s'obtiennent pas d'un départ joué maintenant.
		$leave = fn(Person $ePerson, ?string $leftAt) => Person::model()->update($ePerson, ['status' => Person::INACTIVE, 'leftAt' => $leftAt]);
		$enter = fn(\user\User $eUser, string $createdAt) => \structure\Member::model()->update($this->getMembership($eUser), ['createdAt' => $createdAt]);

		$ePersonIn = $this->createSheet('zzTest Trente jours');
		$leave($ePersonIn, '2030-05-16 00:00:00');
		$leave($this->createSheet('zzTest Trente et un jours'), '2030-05-15 23:59:59');
		$leave($this->createSheet('zzTest Sans date'), NULL);

		$eUserIn = $this->createMember('member', new \Collection([$this->eStructureNetwork]));
		$eUserOut = $this->createMember('member', new \Collection([$this->eStructureNetwork]));
		$enter($eUserIn, '2030-05-16 00:00:01');
		$enter($eUserOut, '2030-05-15 23:59:59');

		$this->assertEquals([1, 1, [
			['Member', $this->getMembership($eUserIn)['id'], '2030-05-16 00:00:01'],
			['Person', $ePersonIn['id'], '2030-05-16 00:00:00']
		]], $this->readMoves($eUserAdvisor), 'le trentième jour compte entier, le trente et unième non, ni un départ sans date');

		// Quatre mouvements pour trois rangs, et un cinquième dans un autre réseau
		$leave($this->createSheet('zzTest Parti le premier'), '2030-06-01 10:00:00');
		$leave($this->createSheet('zzTest Parti le deux'), '2030-06-02 10:00:00');
		$leave($this->createSheet('zzTest Ailleurs', \structure\StructureLib::getById(\structure\FixtureLib::G4)), '2030-06-03 10:00:00');

		[$arrivals, $departures, $moves] = $this->readMoves($eUserAdvisor);

		$this->assertEquals([1, 3], [$arrivals, $departures], 'les comptes disent tout, sans l\'autre réseau');
		$this->assertEquals(['2030-06-02 10:00:00', '2030-06-01 10:00:00', '2030-05-16 00:00:01'], array_column($moves, 2), 'et la liste les trois derniers');

	}

	/** Un raccourci se montre à qui peut ouvrir sa page, et à personne d'autre. */
	public function testCreationsOpenTheirPage(): void {

		$this->setClock(self::NOW);

		$readers = [
			'l\'administratrice' => $this->createMember('admin', new \Collection([$this->eStructureNetwork])),
			'le conseiller' => $this->getUser(self::ADVISOR)
		];

		$expected = [
			'l\'administratrice' => ['/learning/course:create', '/quotation/community:openCollect', '/trial/trial:create', '/structure/invite:createMember'],
			'le conseiller' => ['/learning/course:create', '/trial/trial:create']
		];

		// En cours de mise en route, le parcours tient l'écran de l'administratrice à la place de l'accueil.
		\structure\FeatureLib::updateFeature($this->eStructureNetwork, 'hasStart', FALSE);

		foreach(['hasCommunityLearning', 'hasQuotation', 'hasCommunityTrial'] as $feature) {
			\structure\FeatureLib::updateFeature($this->eStructureNetwork, $feature, TRUE);
		}

		// Un réseau n'ouvre un relevé qu'avec une filière
		$this->seedSectorsBase();

		foreach($readers as $label => $eUser) {
			$this->assertEquals($expected[$label], $this->assertShortcuts($eUser, $label.', tout ouvert'), $label.' crée ce que son rôle lui ouvre');
		}

		$cSector = \quotation\SectorLib::getByCommunity($this->eStructureNetwork);

		foreach($cSector as $eSector) {
			\quotation\SectorLib::disable($this->eStructureNetwork, $eSector);
		}

		$this->assertEquals(array_values(array_diff($expected['l\'administratrice'], ['/quotation/community:openCollect'])), $this->assertShortcuts($readers['l\'administratrice'], 'l\'administratrice, sans filière'), 'sans filière, un réseau n\'a pas de relevé à ouvrir');

		foreach(['hasCommunityLearning', 'hasQuotation', 'hasCommunityTrial'] as $feature) {
			\structure\FeatureLib::updateFeature($this->eStructureNetwork, $feature, FALSE);
		}

		$this->assertEquals(['/structure/invite:createMember'], $this->assertShortcuts($readers['l\'administratrice'], 'l\'administratrice, tout éteint'), 'un réseau sans fonctionnalité n\'a plus qu\'à inviter');
		$this->assertEquals([], $this->assertShortcuts($readers['le conseiller'], 'le conseiller, tout éteint'), 'et un conseiller n\'y a rien à créer');

	}

	/** Seul dans son réseau, l'administrateur est appelé à inviter, sauf quand une invitation attend ou qu'une formation est publiée. */
	public function testInviteCallStops(): void {

		$this->setClock(self::NOW);

		[$eStructure, $eUserAdmin] = $this->getAlone(start: FALSE);

		$getState = fn(): string => $this->readHome($eUserAdmin, $eStructure)->onboarding['state'];

		$this->assertEquals(\structure\StructureCommunityLib::INVITE, $getState(), 'seul, il est appelé à inviter');

		$eInvite = $this->createInvite($eStructure, $eUserAdmin, 'member');

		$this->assertEquals(\structure\StructureCommunityLib::NOTHING, $getState(), 'une invitation attend sa réponse, l\'appel se tait');

		// Hors Lib : seul le temps fait expirer une invitation.
		\structure\Invite::model()->update($eInvite, ['expiresAt' => '2030-06-14']);

		$this->assertEquals(\structure\StructureCommunityLib::INVITE, $getState(), 'elle a expiré, il revient');

		$eCourse = $this->createCourse($eStructure, \learning\Course::PUBLISHED);

		$this->assertEquals(\structure\StructureCommunityLib::NOTHING, $getState(), 'une formation est publiée, il se tait');

		\learning\Course::model()->update($eCourse, ['status' => \learning\Course::DRAFT]);

		$this->assertEquals(\structure\StructureCommunityLib::INVITE, $getState(), 'repassée en brouillon, il revient');

	}

	/** L'invitation n'a qu'une place : le raccourci se tait sous l'appel à inviter, qui la porte déjà, et lui seul. */
	public function testInviteHasOnePlace(): void {

		$this->setClock(self::NOW);

		[$eStructure, $eUserAdmin] = $this->getAlone(start: FALSE);

		$getShortcuts = fn(array $input = []): array => $this->readShortcuts($this->readHome($eUserAdmin, $eStructure, $input), $eUserAdmin);

		$course = '/learning/course:create';
		$invite = '/structure/invite:createMember';

		$this->assertEquals([$course], $getShortcuts(), 'l\'appel à inviter est affiché, le raccourci se tait');

		$this->createSection($eStructure, 'zzTest Plaine', []);

		$this->assertEquals([$course], $getShortcuts(), 'le bandeau du sous-groupe créé la porte aussi');
		$this->assertEquals([$course, $invite], $getShortcuts(['demarrage' => 'fini']), 'le bandeau de fin de la mise en route prend sa place et ne la porte pas');

		$this->createInvite($eStructure, $eUserAdmin, 'member');

		$this->assertEquals([$course, $invite], $getShortcuts(), 'une invitation attend sa réponse, le raccourci est là');

	}

	/** Le parcours de démarrage laisse l'accueil à un réseau qui a publié une formation. */
	public function testStartStopsOnAPublishedCourse(): void {

		$this->setClock(self::NOW);

		[$eStructure, $eUserAdmin] = $this->getAlone(start: TRUE);

		$this->assertTrue($this->readHome($eUserAdmin, $eStructure)->start !== NULL, 'le témoin : l\'accueil ouvre le parcours');

		$eCourse = $this->createCourse($eStructure, \learning\Course::DRAFT);

		$this->assertTrue($this->readHome($eUserAdmin, $eStructure)->start !== NULL, 'un brouillon n\'y change rien');

		\learning\Course::model()->update($eCourse, ['status' => \learning\Course::PUBLISHED]);

		$data = $this->readHome($eUserAdmin, $eStructure);

		$this->assertTrue($data->start === NULL, 'une formation publiée, l\'accueil prend sa place');
		$this->assertEquals([\structure\StructureCommunityLib::NOTHING, TRUE], [$data->onboarding['state'], $data->todo !== NULL], 'sans appel à inviter, avec ce que l\'équipe a à faire');

	}

	/** Les raccourcis que l'accueil rend, dans son ordre, chacun montré si et seulement si sa page s'ouvre. */
	private function assertShortcuts(\user\User $eUser, string $label): array {

		$shown = $this->readShortcuts($this->readHome($eUser, $this->eStructureNetwork), $eUser);

		foreach([
			'/learning/course:create' => 'community',
			'/quotation/community:openCollect' => 'id',
			'/trial/trial:create' => 'community',
			'/structure/invite:createMember' => 'structure'
		] as $url => $argument) {

			[$action] = $this->openPage(substr($url, 1), [$argument => (string)$this->eStructureNetwork['id']], $eUser);

			$this->assertEquals($action instanceof \ViewAction, in_array($url, $shown, TRUE), $label.' : '.$url.' se montre si sa page s\'ouvre ('.get_class($action).')');

		}

		return $shown;

	}

	private function readHome(\user\User $eUser, \structure\Structure $eStructure, array $input = []): \stdClass {
		return $this->renderPage('groupe/'.$eStructure['id'], ['id' => (string)$eStructure['id']] + $input, $eUser);
	}

	/**
	 * Les pages qu'ouvrent les raccourcis visibles de l'accueil, rendu par sa vue. Le gabarit est celui que `CommunityAction`
	 * donne à un réseau : la vue se type par une interface, que `renderReplayed()` ne sait pas instancier.
	 */
	private function readShortcuts(\stdClass $data, \user\User $eUser): array {

		$view = $this->getView('structure/community', '/groupe/{id}');

		$template = new \NetworkTemplate();
		$template->setData($data);

		ob_start();

		try {
			$this->under($eUser, fn() => new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template));
		} finally {
			$html = ob_get_clean();
		}

		$shown = [];

		foreach(\Dom\HTMLDocument::createFromString('<!DOCTYPE html>'.$html, LIBXML_NOERROR)->querySelectorAll('.dashboard-head-shortcuts a:not(.hide)') as $a) {
			$shown[] = strtok($a->getAttribute('href'), '?');
		}

		return $shown;

	}

	/** Les arrivées, les départs, et les mouvements listés : leur module, leur identifiant, leur date. */
	private function readMoves(\user\User $eUser, ?string $role = NULL): array {

		if($role !== NULL) {
			// Hors build(), qui vérifierait le rôle parmi ceux du réseau : il en vient.
			\structure\Member::model()->update($this->getMembership($eUser), ['role' => \structure\RoleLib::getOne($this->eStructureNetwork, $role)]);
		}

		$moves = $this->readHome($eUser, $this->eStructureNetwork)->moves;

		$list = [];

		foreach($moves['cElement'] as $eElement) {
			$list[] = [($eElement instanceof \structure\Member) ? 'Member' : 'Person', $eElement['id'], $eElement['movedAt']];
		}

		return [$moves['arrivals'], $moves['departures'], $list];

	}

	/** G5 et son administrateur, seul membre, avec ou sans parcours de démarrage. */
	private function getAlone(bool $start): array {

		$eStructure = \structure\StructureLib::getById(\structure\FixtureLib::G5);

		\structure\FeatureLib::updateFeature($eStructure, 'hasStart', $start);
		\structure\FeatureLib::updateFeature($eStructure, 'hasCommunityLearning', TRUE);

		return [$eStructure, $this->getUser(self::ADMIN)];

	}

	private function getMembership(\user\User $eUser): \structure\Member {
		return \structure\MemberLib::getByUserAndStructure($eUser, $this->eStructureNetwork);
	}

	private function getSheet(\user\User $eUser): Person {
		return PersonLib::getByUser($this->eStructureNetwork, $eUser);
	}

	private function join(\user\User $eUser, string $role): void {

		// Hors build(), comme le pose `InviteLib::acceptMember()`.
		\structure\MemberLib::create(new \structure\Member([
			'user' => $eUser,
			'structure' => $this->eStructureNetwork,
			'role' => \structure\RoleLib::getOne($this->eStructureNetwork, $role),
			'status' => \structure\Member::IN
		]));

	}

	/** La fiche d'une personne que le réseau suit sans qu'elle en soit membre. */
	private function createSheet(string $lastName, \structure\Structure $eStructure = new \structure\Structure()): Person {

		$ePerson = new Person([
			'community' => $eStructure->empty() ? $this->eStructureNetwork : $eStructure,
			'firstName' => NULL,
			'lastName' => $lastName,
			'email' => NULL
		]);

		// Hors build() : le test veut une personne sans adresse, donc sans compte à rattacher.
		PersonLib::create($ePerson);

		return $ePerson;

	}

	private function createCourse(\structure\Structure $eStructure, string $status): \learning\Course {

		$eCourse = new \learning\Course([
			'community' => $eStructure,
			'createdBy' => $this->getUser(self::ADMIN),
			'type' => \learning\Course::ONLINE,
			'name' => 'zzTest Accueil',
			'status' => $status
		]);

		// Sans `CourseLib::create()` ni `build()`, qui exigent une formation à publier complète : seuls comptent ici le
		// réseau et l'état de la formation.
		\learning\Course::model()->insert($eCourse);

		return $eCourse;

	}

}
?>
