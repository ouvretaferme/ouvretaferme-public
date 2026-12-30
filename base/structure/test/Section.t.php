<?php
namespace structure;

require_once __DIR__.'/PageReplayFixture.php';
require_once __DIR__.'/../../../main/main/test/ListSwipeFixture.php';

/**
 * Les sous-groupes, dont l'appartenance est une liste d'ids d'utilisateur rangée dans une colonne
 * `json`.
 *
 * C'est cette forme qui est éprouvée ici : un id dans du `json` n'est ni une clé
 * étrangère ni un index, personne ne le retire à notre place, et le filtre qui le cherche ne peut
 * pas être un `LIKE`. Six choses s'y prouvent :
 *
 * 1. l'appartenance s'écrit sans doublon et se relit ;
 * 2. la lecture distingue 12 de 120 et de 112 — un `LIKE '%12%'` rendrait les trois ;
 * 3. le retrait borne sa portée : un sous-groupe nommé, ou tous ceux du groupe, jamais ceux d'un
 *    autre groupe, et la suppression d'un sous-groupe libère les invitations qui le visaient, refusée
 *    tant qu'une collecte de prix le vise ;
 * 4. un geste enregistré recharge la liste, qui montre le nom et l'effectif, et le dit ;
 * 5. le panneau qui compose un sous-groupe nomme les fermes que chaque personne partage avec ce groupe ;
 * 6. le menu d'un rang porte à lui seul tous les gestes du sous-groupe, seul accès du téléphone, et un sous-groupe
 *    clos se rouvre.
 *
 * Chaque contrôle qui attend un ensemble vide est précédé de son pendant non vide : un test qui ne
 * trouve rien ne prouve rien tant qu'il n'a pas montré qu'il sait trouver.
 *
 * Décor : les sous-groupes se rangent dans les deux groupes partageants du décor des tests, G4 et
 * G6, le second bornant la portée des retraits. Isolation : une transaction par
 * méthode, annulée en tearDown(). Les sous-groupes sont créés par le test.
 *
 * Lancement : dev/test package=structure file=Section
 */
class SectionTest extends CommunityFixtureTest {

	use PageReplayFixture;
	use \main\ListSwipeFixture;

	/**
	 * Ids d'utilisateur choisis pour le piège du `LIKE` : 12 est une sous-chaîne de 120 et de 112.
	 * Ils n'ont pas à exister en base, la liste ne portant que des entiers.
	 */
	const USER_SUBSTRING = 12;
	const USER_SUFFIX = 120;
	const USER_PREFIX = 112;

	public function setUp(): void {
		Section::model()->beginTransaction();
	}

	public function tearDown(): void {
		Section::model()->rollBack();
	}

	private function getUser(int $id): \user\User {
		return new \user\User(['id' => $id]);
	}

	private function createSection(int $structure, string $name): Section {

		$eSection = new Section([
			'structure' => $this->getStructure($structure),
			'name' => $name,
			'status' => Section::OPEN
		]);

		SectionLib::create($eSection);

		return $eSection;

	}

	private function getSection(Section $eSection): Section {

		return Section::model()
			->select(Section::getSelection())
			->whereId($eSection)
			->get();

	}

	/** La liste montre le nom, l'effectif et le statut : un retour en arrière les laisserait à leur ancienne valeur. */
	public function testEverySaveReloadsTheList(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eSection = $this->createSection($this->communitySharing, 'Promotion 2026');
		$eUser = \user\UserLib::getById($this->user);

		FeatureLib::updateFeature($this->getStructure($this->communitySharing), 'hasCommunitySections', TRUE);

		foreach([
			'doUpdate' => ['name' => 'Promotion 2027'],
			'doCompose' => ['users' => [(string)$this->user]],
			'doUpdateStatus' => ['status' => Section::CLOSED]
		] as $name => $input) {

			$thrown = $this->replayPage('structure/section', $name, 'POST', $eUser, ['id' => (string)$eSection['id']] + $input);

			$this->assertTrue($thrown instanceof \ReloadAction, $name.' recharge la liste : '.$this->describeThrown($thrown));

			if($thrown instanceof \ReloadAction) {
				$this->assertEquals('Section::updated', new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($thrown), $name.' dit que le sous-groupe est enregistré');
			}

		}

		$eSection = $this->getSection($eSection);

		$this->assertEquals(['Promotion 2027', [$this->user], Section::CLOSED], [$eSection['name'], $eSection['users'], $eSection['status']], 'les trois gestes sont écrits');

	}

	/**
	 * Au téléphone, le nom et « Inviter des membres » ne s'ouvrent plus depuis le rang, qui ouvre son menu : un geste
	 * absent du menu n'y aurait plus d'accès. Le bureau garde le nom et le bouton, vers les mêmes adresses.
	 */
	public function testRowMenuCarriesEveryGesture(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eSection = $this->createSection($this->communitySharing, 'Promotion 2026');
		$row = $this->getRow($eSection);
		$id = (string)$eSection['id'];

		$urlInvite = '/structure/invite:createMember?structure='.$this->communitySharing.'&memberSection='.$id;

		$this->assertEquals([
			['/structure/section:update?id='.$id, NULL],
			[$urlInvite, NULL],
			['/structure/section:compose?id='.$id, NULL],
			['/structure/section:doUpdateStatus', Section::CLOSED],
			['/structure/section:doDelete', NULL],
		], $this->getMenu($row), 'renommer, inviter, composer, clôturer, supprimer');

		$this->assertEquals('/structure/section:update?id='.$id, $row->querySelector('.section-line-name a')->getAttribute('href'), 'le nom renomme au bureau');
		$this->assertEquals($urlInvite, $row->querySelector('.section-line-actions a.btn')->getAttribute('href'), 'le bouton invite au bureau');

		$this->assertSwipe(['Composer' => '/structure/section:compose?id='.$id, 'Inviter' => $urlInvite], $row, 'le glissé d\'un sous-groupe');

	}

	/**
	 * Un sous-groupe clos reste dans la liste, et son menu le rouvre au lieu de le clore une seconde fois. Son rang ne
	 * propose plus d'inviter, ni par le bouton, ni par le menu, ni par le glissé.
	 */
	public function testClosedRowReopens(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eSection = $this->createSection($this->communitySharing, 'Promotion 2026');
		$invites = 'a[href^="/structure/invite:createMember"]';

		$this->assertEquals(3, $this->getRow($eSection)->querySelectorAll($invites)->length, 'ouvert, le rang invite par son bouton, son menu et son glissé');

		$eSection['status'] = Section::CLOSED;
		SectionLib::update($eSection, ['status']);

		$row = $this->getRow($eSection);

		$this->assertTrue(in_array(['/structure/section:doUpdateStatus', Section::OPEN], $this->getMenu($row)), 'le menu rouvre un sous-groupe clos');
		$this->assertEquals(0, $row->querySelectorAll($invites)->length, 'clos, il n\'invite plus nulle part');

	}

	/** Le rang d'un sous-groupe dans la liste que sa page prépare et que la vue rend. */
	private function getRow(Section $eSection): \Dom\Element {

		$eStructure = $this->getStructure($this->communitySharing);
		$cSection = SectionLib::getByStructure($eStructure);

		SectionLib::fillUsers($cSection, MemberLib::getUsersByStructure($eStructure));

		$html = new SectionUi()->getManage(
			$eStructure,
			$cSection->find(fn(Section $e) => $e->isClosed() === FALSE),
			$cSection->find(fn(Section $e) => $e->isClosed())
		);

		foreach(\Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', LIBXML_NOERROR)->querySelectorAll('.section-list tbody tr') as $row) {

			if($row->querySelector('a[href="/structure/section:compose?id='.$eSection['id'].'"]') !== NULL) {
				return $row;
			}

		}

		throw new \Exception('Le sous-groupe '.$eSection['id'].' n\'est pas dans la liste');

	}

	/**
	 * Ce que chaque entrée du menu ouvre ou envoie, avec le statut qu'elle demande.
	 *
	 * @return list<array{0: string, 1: ?string}>
	 */
	private function getMenu(\Dom\Element $row): array {

		return array_map(
			fn($item) => [$item->getAttribute('href') ?? $item->getAttribute('data-ajax'), $item->getAttribute('post-status')],
			iterator_to_array($row->querySelectorAll('.dropdown-list > a.dropdown-item'))
		);

	}

	/** Composer nomme les fermes de chaque personne, celles rattachées à ce groupe et pas les autres. */
	public function testComposeNamesTheFarms(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eSection = $this->createSection($this->communitySharing, 'Promotion 2026');

		FeatureLib::updateFeature($this->getStructure($this->communitySharing), 'hasCommunitySections', TRUE);

		$thrown = $this->replayPage('structure/section', 'compose', 'GET', \user\UserLib::getById($this->user), ['id' => (string)$eSection['id']]);

		if($this->assertTrue($thrown instanceof \ViewAction, 'le panneau s\'ouvre, lu : '.$this->describeThrown($thrown)) === FALSE) {
			return;
		}

		$e = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown)->e;
		$values = SectionUi::getUserValues($e['cMemberStructure'], $e['ccStructure']);

		$this->assertEquals([TRUE, FALSE], [
			str_contains($values[$this->user], FixtureLib::DECOR[self::STRUCTURE_SHARING_ONLY]['name']),
			str_contains($values[$this->user], FixtureLib::DECOR[self::STRUCTURE_SILENT]['name'])
		], 'la ferme de ce groupe, pas celle que la même personne apporte à un autre, lu : '.$values[$this->user]);

	}

	/**
	 * Un administrateur éteint les sous-groupes pendant que leur écran est ouvert : aucun geste n'écrit
	 * plus, chacun le dit, et les mêmes envois passent une fois la fonctionnalité rallumée. Le droit se
	 * juge avant et reste une erreur.
	 */
	public function testDisabledFeatureStopsEveryWrite(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eSection = $this->createSection($this->communitySharing, 'Promotion 2026');
		$eUser = \user\UserLib::getById($this->user);
		$id = ['id' => (string)$eSection['id']];

		$posts = [
			'doCreate' => ['structure' => (string)$this->communitySharing, 'name' => 'Promotion neuve'],
			'doUpdate' => $id + ['name' => 'Promotion 2027'],
			'doCompose' => $id + ['users' => [(string)$this->user]],
			'doUpdateStatus' => $id + ['status' => Section::CLOSED],
			'doDelete' => $id,
		];

		FeatureLib::updateFeature($eStructure, 'hasCommunitySections', FALSE);

		foreach($posts as $name => $input) {

			$thrown = $this->replayPage('structure/section', $name, 'POST', $eUser, $input);
			$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Section::disabled'), $name.' refuse par sa raison, lu : '.$this->describeThrown($thrown));

		}

		foreach(['create' => ['structure' => (string)$this->communitySharing], 'update' => $id, 'compose' => $id] as $name => $input) {

			$thrown = $this->replayPage('structure/section', $name, 'GET', $eUser, $input);
			$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Section::disabled'), $name.' dit pourquoi le panneau ne s\'ouvre pas, lu : '.$this->describeThrown($thrown));

		}

		MemberLib::clearCache();

		$eUserMember = \user\UserLib::getByEmail('decor.f1.admin@example.org');
		$this->assertTrue($eStructure->getMemberBy($eUserMember)->notEmpty(), 'le compte est membre du groupe');

		$thrown = $this->replayPage('structure/section', 'doUpdate', 'POST', $eUserMember, $posts['doUpdate']);
		$this->assertTrue($thrown instanceof \NotAllowedAction, 'un membre qui n\'administre pas le groupe reste refusé sans explication, lu : '.$this->describeThrown($thrown));

		MemberLib::clearCache();

		$eSectionRead = $this->getSection($eSection);

		$this->assertEquals(['Promotion 2026', [], Section::OPEN], [$eSectionRead['name'], $eSectionRead['users'], $eSectionRead['status']], 'rien n\'est écrit');
		$this->assertFalse(in_array('Promotion neuve', SectionLib::getByStructure($eStructure)->getColumn('name'), TRUE), 'aucun sous-groupe n\'est créé');

		FeatureLib::updateFeature($eStructure, 'hasCommunitySections', TRUE);

		foreach($posts as $name => $input) {

			$thrown = $this->replayPage('structure/section', $name, 'POST', $eUser, $input);
			$this->assertTrue($thrown instanceof \ReloadAction, $name.' passe, les sous-groupes rallumés, lu : '.$this->describeThrown($thrown));

		}

	}

	public function testAssociateIsIdempotent(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eSection = $this->createSection($this->communitySharing, 'Promotion 2026');
		$eUser = $this->getUser(self::USER_SUBSTRING);

		$this->assertEquals([], $this->getSection($eSection)['users']);

		SectionLib::associateUser($eSection, $eUser);

		$this->assertEquals([self::USER_SUBSTRING], $this->getSection($eSection)['users']);

		// Le second appel ne doit rien ajouter : l'écriture se garde elle-même par un
		// JSON_CONTAINS = 0, jamais par une relecture de la liste.
		SectionLib::associateUser($eSection, $eUser);

		$this->assertEquals([self::USER_SUBSTRING], $this->getSection($eSection)['users']);

	}

	/** Le point qui interdit un LIKE : 12 se retrouve dans 120 et dans 112. */
	public function testReadDoesNotMatchSubstring(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);

		$eSectionSuffix = $this->createSection($this->communitySharing, 'Promotion 120');
		$eSectionPrefix = $this->createSection($this->communitySharing, 'Promotion 112');

		SectionLib::associateUser($eSectionSuffix, $this->getUser(self::USER_SUFFIX));
		SectionLib::associateUser($eSectionPrefix, $this->getUser(self::USER_PREFIX));

		// Le contrôle sait trouver : chacun des deux se retrouve depuis son propre id.
		$this->assertEquals([$eSectionSuffix['id']], SectionLib::getByUser($this->getUser(self::USER_SUFFIX), $eStructure)->getIds());
		$this->assertEquals([$eSectionPrefix['id']], SectionLib::getByUser($this->getUser(self::USER_PREFIX), $eStructure)->getIds());

		// Et il ne trouve pas 12, qui n'a été rangé nulle part.
		$this->assertTrue(SectionLib::getByUser($this->getUser(self::USER_SUBSTRING), $eStructure)->empty());

	}

	public function testReadFindsEverySection(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);

		$eSectionFirst = $this->createSection($this->communitySharing, 'Promotion A');
		$eSectionSecond = $this->createSection($this->communitySharing, 'Groupe de travail B');
		$eSectionOther = $this->createSection($this->communitySharing, 'Promotion C');

		$eUser = $this->getUser(self::USER_SUBSTRING);

		SectionLib::associateUser($eSectionFirst, $eUser);
		SectionLib::associateUser($eSectionSecond, $eUser);

		// Une personne appartient à autant de sous-groupes qu'il le faut : le rangement ne ferme rien.
		$cSection = SectionLib::getByUser($eUser, $eStructure);

		$this->assertEquals(2, $cSection->count());
		$this->assertTrue($cSection->offsetExists($eSectionFirst['id']));
		$this->assertTrue($cSection->offsetExists($eSectionSecond['id']));
		$this->assertFalse($cSection->offsetExists($eSectionOther['id']));

	}

	public function testDissociateFromOneSection(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);

		$eSectionFirst = $this->createSection($this->communitySharing, 'Promotion A');
		$eSectionSecond = $this->createSection($this->communitySharing, 'Promotion B');

		$eUser = $this->getUser(self::USER_SUBSTRING);

		SectionLib::associateUser($eSectionFirst, $eUser);
		SectionLib::associateUser($eSectionSecond, $eUser);

		SectionLib::dissociateUser($eUser, $eStructure, $eSectionFirst);

		$this->assertEquals([], $this->getSection($eSectionFirst)['users']);
		$this->assertEquals([self::USER_SUBSTRING], $this->getSection($eSectionSecond)['users']);

	}

	/**
	 * Le retrait sans sous-groupe nommé vide tous ceux du groupe : c'est ce qu'appelle
	 * MemberLib::delete(). Il doit écrire sur plusieurs lignes, là où un Element passé à update()
	 * y ajouterait un AND id = <id> et n'en toucherait qu'une.
	 */
	public function testDissociateFromEverySection(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);

		$eSectionFirst = $this->createSection($this->communitySharing, 'Promotion A');
		$eSectionSecond = $this->createSection($this->communitySharing, 'Promotion B');

		$eUser = $this->getUser(self::USER_SUBSTRING);

		SectionLib::associateUser($eSectionFirst, $eUser);
		SectionLib::associateUser($eSectionSecond, $eUser);

		$this->assertEquals(2, SectionLib::getByUser($eUser, $eStructure)->count());

		SectionLib::dissociateUser($eUser, $eStructure);

		$this->assertTrue(SectionLib::getByUser($eUser, $eStructure)->empty());
		$this->assertEquals([], $this->getSection($eSectionFirst)['users']);
		$this->assertEquals([], $this->getSection($eSectionSecond)['users']);

	}

	/** Deux groupes peuvent ranger la même personne : le retrait ne déborde pas sur l'autre. */
	public function testDissociateStaysInStructure(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eSection = $this->createSection($this->communitySharing, 'Promotion A');
		$eSectionBis = $this->createSection($this->communitySharingBis, 'Promotion A');

		$eUser = $this->getUser(self::USER_SUBSTRING);

		SectionLib::associateUser($eSection, $eUser);
		SectionLib::associateUser($eSectionBis, $eUser);

		SectionLib::dissociateUser($eUser, $this->getStructure($this->communitySharing));

		$this->assertEquals([], $this->getSection($eSection)['users']);
		$this->assertEquals([self::USER_SUBSTRING], $this->getSection($eSectionBis)['users']);

	}

	/** Le même nom se réutilise d'un groupe à l'autre, jamais deux fois dans le même. */
	public function testNameIsUniquePerStructure(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->createSection($this->communitySharing, 'Promotion A');
		$this->createSection($this->communitySharingBis, 'Promotion A');

		$fw = new \FailWatch();

		$this->createSection($this->communitySharing, 'Promotion A');

		$this->assertTrue($fw->has('Section::name.duplicate'), json_encode($fw->get()));

	}

	/** Deux suppressions du même sous-groupe, lu par deux requêtes simultanées, ne le décomptent qu'une fois. */
	public function testDeleteTwiceCountsOnce(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->createSection($this->communitySharing, 'Promotion A');
		$eSection = $this->createSection($this->communitySharing, 'Promotion B');

		$eStructure = $this->getStructure($this->communitySharing);
		$sections = Community::model()->whereStructure($eStructure)->getValue('sections');

		$eSectionRead = $this->getSection($eSection);
		$eSectionReadAgain = $this->getSection($eSection);

		SectionLib::delete($eSectionRead);
		SectionLib::delete($eSectionReadAgain);

		$this->assertEquals($sections - 1, Community::model()->whereStructure($eStructure)->getValue('sections'));

	}

	/**
	 * L'invitation en attente perd sa destination et reste valable : elle fait entrer dans le
	 * groupe, le sous-groupe n'en était que le rangement. Aucune clé étrangère réelle dans ce
	 * schéma, donc rien ne le ferait à la place de SectionLib::delete().
	 */
	public function testDeleteReleasesInvites(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eSection = $this->createSection($this->communitySharing, 'Promotion A');
		$eSectionOther = $this->createSection($this->communitySharing, 'Promotion B');

		// Fixture posée par le modèle : InviteLib::create() envoie un courriel, que ce contrôle
		// n'a pas à déclencher pour observer une colonne.
		$eInvite = new Invite([
			'structure' => $this->getStructure($this->communitySharing),
			'type' => Invite::MEMBER,
			'memberSection' => $eSection
		]);

		Invite::model()->insert($eInvite);

		$eInviteOther = new Invite([
			'structure' => $this->getStructure($this->communitySharing),
			'type' => Invite::MEMBER,
			'memberSection' => $eSectionOther
		]);

		Invite::model()->insert($eInviteOther);

		SectionLib::delete($eSection);

		$cInvite = Invite::model()
			->select(['id', 'memberSection', 'status'])
			->whereId('IN', [$eInvite['id'], $eInviteOther['id']])
			->getCollection(index: 'id');

		$this->assertTrue($cInvite[$eInvite['id']]['memberSection']->empty());
		$this->assertEquals(Invite::PENDING, $cInvite[$eInvite['id']]['status']);

		// Le contrôle sait trouver une destination : celle de l'autre invitation n'a pas bougé.
		$this->assertEquals($eSectionOther['id'], $cInvite[$eInviteOther['id']]['memberSection']['id']);

	}

	/**
	 * Une collecte de prix vise les fermes de ses sous-groupes : celui qu'elle vise ne se supprime pas,
	 * sans quoi elle ne viserait plus personne. La collecte est fictive, sa ligne de périmètre ne
	 * portant que son id.
	 */
	public function testDeleteRefusedWhileCollectTargets(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eSection = $this->createSection($this->communitySharing, 'Promotion A');

		// Hors build(), dispense des .t.php : son contrôle relit le sous-groupe sur le réseau d'une collecte, qui est fictive ici
		\quotation\CollectSectionLib::create(new \quotation\CollectSection([
			'collect' => new \quotation\Collect(['id' => 4000000000]),
			'section' => $eSection
		]));

		$fw = new \FailWatch();

		SectionLib::delete($this->getSection($eSection));

		$this->assertTrue($fw->has('Section::deleteCollect'), 'la suppression est refusée');
		$this->assertTrue($this->getSection($eSection)->notEmpty(), 'le sous-groupe reste');
		$this->assertTrue(Section::model()->inTransaction(), 'la transaction de l\'appelant reste ouverte');

	}

	/**
	 * Le POST est contournable : build() n'accepte que des utilisateurs du groupe, et le contrôle
	 * vit sur l'élément pour que l'API l'emprunte aussi.
	 */
	public function testBuildKeepsOnlyStructureUsers(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);

		$users = Member::model()
			->whereStructure($eStructure)
			->whereStatus(Member::IN)
			->getColumn('user')
			->getIds();

		$this->assertTrue($users !== []);

		$eSection = $this->createSection($this->communitySharing, 'Promotion A');
		$eSection['structure'] = $eStructure;

		$fw = new \FailWatch();

		// Le contrôle sait accepter : un utilisateur du groupe passe, mêlé à un intrus.
		$eSection->build(['users'], ['users' => [(string)$users[0], '999999999']], new \PropertyList('update'));

		$this->assertTrue($fw->ok(), json_encode($fw->get()));
		$this->assertEquals([$users[0]], $eSection['users']);

	}

}
?>
