<?php
namespace structure;

/**
 * Ce qu'un groupe ouvre quand il s'adresse à ses fermes rattachées : les comptes de ces fermes
 * (`AffiliationLib::getMembersByAffiliate()`), et, dans l'autre sens, les couples (ferme, groupe)
 * qui valent encore pour un lot de fermes (`getValidByStructureProducers()`). Les deux empruntent
 * `applyStillValid()` : un rattachement dont l'auteur a quitté le groupe ou la ferme ne compte plus,
 * et ce fichier le prouve sur la table, dans les deux lectures. S'y prouve aussi ce qu'un second associé garde du
 * rattachement du premier.
 *
 * Décor : le groupe partageant G4 et ses fermes (F6 et F7 rattachées par le lecteur principal, F11,
 * la ferme du second associé, rattachée par lui, F10, la ferme fermée). Isolation : une transaction
 * par méthode, annulée en `tearDown()`.
 *
 * Lancement : dev/test package=structure file=AffiliationMember
 */
class AffiliationMemberTest extends CommunityFixtureTest {

	public function setUp(): void {
		Affiliation::model()->beginTransaction();
	}

	public function tearDown(): void {
		Affiliation::model()->rollBack();
	}

	/**
	 * Un partage refusé nomme le collectif par son type : un réseau ne lit jamais « groupe ».
	 */
	public function testRefusalNamesTheCollective(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructureNetwork = $this->getGroup();
		$eStructureEducation = $this->getStructure(FixtureLib::G2);
		$eStructureFarm = $this->getStructure(self::STRUCTURE_SHARED);

		$this->assertTrue($eStructureNetwork->isNetwork(), 'G4 est un réseau');
		$this->assertFalse($eStructureEducation->isNetwork(), 'G2 est une formation');

		$this->assertEquals(
			['Affiliation::structureProducer.duplicate' => 'Vous partagez déjà cette ferme avec ce réseau.'],
			$this->getRefusals($this->getUser(), $eStructureFarm, $eStructureNetwork),
			'la ferme déjà partagée'
		);

		$this->assertEquals(
			['Affiliation::structureCommunity.notMember' => 'Vous n\'êtes pas membre du groupe.'],
			$this->getRefusals($this->getUser(), $eStructureFarm, $eStructureEducation),
			'la formation dont la personne n\'est pas membre'
		);

		$this->leave($this->getUserOther(), $eStructureNetwork);

		$this->assertEquals(
			['Affiliation::structureCommunity.notMember' => 'Vous n\'êtes pas membre du réseau.'],
			$this->getRefusals($this->getUserOther(), $this->getStructure($this->structureOtherAssociate), $eStructureNetwork),
			'le réseau que la personne vient de quitter'
		);

	}

	/**
	 * @return string[] Le message que lit la personne, par nom de refus
	 */
	private function getRefusals(\user\User $eUser, Structure $eStructureProducer, Structure $eStructureCommunity): array {

		$fw = new \FailWatch();

		AffiliationLib::create(new Affiliation([
			'user' => $eUser,
			'structureProducer' => $eStructureProducer,
			'structureCommunity' => $eStructureCommunity,
			'contributesQuotation' => FALSE
		]));

		return array_column($fw->format(), 1, 0);

	}

	private function getGroup(): Structure {
		return $this->getStructure($this->communitySharing);
	}

	private function getUser(): \user\User {
		return \user\UserLib::getById($this->user);
	}

	private function getUserOther(): \user\User {
		return \user\UserLib::getById($this->userOther);
	}

	/**
	 * Passe un compte hors d'une structure, par le Lib, comme le fait l'écran des membres.
	 */
	private function leave(\user\User $eUser, Structure $eStructure): void {

		$eMember = MemberLib::getByUserAndStructure($eUser, $eStructure);

		$this->assertTrue($eMember->notEmpty(), 'le compte '.$eUser['id'].' est membre de la structure '.$eStructure['id'].' avant de la quitter');

		$eMember['status'] = Member::OUT;
		MemberLib::update($eMember, ['status']);

	}

	/**
	 * Les comptes d'une ferme rattachée se lisent en une fois, la ferme nommée sur chaque adhésion.
	 * L'auteur du rattachement y est, puisqu'il administre la ferme ; l'administrateur du groupe qui
	 * n'est pas membre de la ferme n'y est pas.
	 */
	public function testMembersOfAffiliates(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$ccMember = AffiliationLib::getMembersByAffiliate($this->getGroup());

		$this->assertTrue($ccMember->offsetExists(self::STRUCTURE_SHARED), 'F6, rattachée par le lecteur principal, est là');
		$this->assertTrue($ccMember->offsetExists(self::STRUCTURE_SHARING_ONLY), 'F7 aussi');
		$this->assertTrue($ccMember->offsetExists($this->structureOtherAssociate), 'et celle du second associé');

		$this->assertTrue($ccMember[self::STRUCTURE_SHARED]->offsetExists($this->user), 'le lecteur principal, qui a rattaché F6, en est membre');
		$this->assertEquals(self::NAME_STRUCTURE_OTHER_ASSOCIATE, $ccMember[$this->structureOtherAssociate][$this->userOther]['structure']['name'], 'chaque adhésion nomme sa ferme');

		$this->assertFalse($ccMember[self::STRUCTURE_SHARED]->offsetExists($this->userOther), 'le second associé administre le groupe, pas F6 : il n\'y est pas');
		$this->assertFalse($ccMember->offsetExists($this->structureClosed), 'la ferme fermée n\'y est pas');
		$this->assertFalse($ccMember->offsetExists(self::STRUCTURE_SILENT), 'F8 est rattachée à un autre groupe');

	}

	/**
	 * Un rattachement dont l'auteur a quitté le groupe ne compte plus, et sa ferme sort de la liste,
	 * même si elle a toujours des membres.
	 */
	public function testAuthorOutOfGroup(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->leave($this->getUserOther(), $this->getGroup());

		$ccMember = AffiliationLib::getMembersByAffiliate($this->getGroup());

		$this->assertFalse($ccMember->offsetExists($this->structureOtherAssociate), 'le second associé a quitté le groupe : sa ferme n\'est plus rattachée');
		$this->assertTrue($ccMember->offsetExists(self::STRUCTURE_SHARED), 'F6, rattachée par le lecteur principal, reste');

	}

	/**
	 * Un membre parti de sa ferme n'est plus dans ses comptes, la ferme restant rattachée par un
	 * associé qui, lui, y est encore.
	 */
	public function testMemberOutOfFarm(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->structureOtherAssociate);

		$ccMember = AffiliationLib::getMembersByAffiliate($this->getGroup());

		$this->assertTrue($ccMember[$eStructure['id']]->offsetExists($this->user), 'le lecteur principal administre aussi la ferme du second associé');

		$this->leave($this->getUser(), $eStructure);

		$ccMember = AffiliationLib::getMembersByAffiliate($this->getGroup());

		$this->assertTrue($ccMember->offsetExists($eStructure['id']), 'la ferme reste rattachée, par le second associé');
		$this->assertFalse($ccMember[$eStructure['id']]->offsetExists($this->user), 'le lecteur principal, parti, n\'est plus dans ses comptes');
		$this->assertTrue($ccMember[$eStructure['id']]->offsetExists($this->userOther), 'le second associé y est toujours');

	}

	/**
	 * Borné aux fermes données : un lecteur qui ne veut que les siennes ne lit pas les autres.
	 */
	public function testMembersBounded(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$cStructure = new \Collection([
			self::STRUCTURE_SHARED => new Structure(['id' => self::STRUCTURE_SHARED]),
			self::STRUCTURE_SILENT => new Structure(['id' => self::STRUCTURE_SILENT])
		]);

		$ccMember = AffiliationLib::getMembersByAffiliate($this->getGroup(), $cStructure);

		$this->assertEquals([self::STRUCTURE_SHARED], $ccMember->getKeys(), 'F6 seule : F8 n\'est pas rattachée à ce groupe, F7 n\'est pas demandée');

		$cStructure = new \Collection([
			self::STRUCTURE_SILENT => new Structure(['id' => self::STRUCTURE_SILENT])
		]);

		$this->assertTrue(AffiliationLib::getMembersByAffiliate($this->getGroup(), $cStructure)->empty(), 'aucune ferme demandée n\'est rattachée : rien');

	}

	/**
	 * Les couples (ferme, groupe) qui valent pour un lot de fermes, le groupe nommé ; un couple dont
	 * l'auteur a quitté le groupe se tait.
	 */
	public function testValidCouples(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$cStructure = new \Collection([
			self::STRUCTURE_SHARED => new Structure(['id' => self::STRUCTURE_SHARED]),
			$this->structureOtherAssociate => new Structure(['id' => $this->structureOtherAssociate]),
			self::STRUCTURE_SILENT => new Structure(['id' => self::STRUCTURE_SILENT])
		]);

		$ccAffiliation = AffiliationLib::getValidByStructureProducers($cStructure);

		$communities = $ccAffiliation[self::STRUCTURE_SHARED]->getKeys();
		sort($communities);

		$this->assertEquals([$this->communitySharing, $this->communitySharingBis], $communities, 'F6 est rattachée aux deux groupes partageants, et à eux seuls');
		$this->assertEquals(self::NAME_COMMUNITY_SHARING, $ccAffiliation[self::STRUCTURE_SHARED][$this->communitySharing]['structureCommunity']['name'], 'le groupe est nommé');
		$this->assertEquals([$this->communitySilent], $ccAffiliation[self::STRUCTURE_SILENT]->getKeys(), 'F8 au groupe silencieux');
		$this->assertEquals([$this->communitySharing], $ccAffiliation[$this->structureOtherAssociate]->getKeys(), 'la ferme du second associé au groupe partageant');

		$this->leave($this->getUserOther(), $this->getGroup());

		$ccAffiliation = AffiliationLib::getValidByStructureProducers($cStructure);

		$this->assertFalse($ccAffiliation->offsetExists($this->structureOtherAssociate), 'l\'auteur parti du groupe, le couple se tait');
		$this->assertTrue($ccAffiliation->offsetExists(self::STRUCTURE_SHARED), 'les couples du lecteur principal tiennent');

		$this->assertTrue(AffiliationLib::getValidByStructureProducers(new \Collection())->empty(), 'aucune ferme, aucun couple, sans requête');

	}

	/**
	 * Les réseaux que le réglage du profil nomme comme lecteurs d'une ferme (`countNetworks()`) : ni une formation, ni un
	 * réseau que l'auteur du rattachement a quitté.
	 */
	public function testCountNetworks(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructureProducer = $this->getStructure($this->structureOtherAssociate);
		$eStructureCommunity = $this->getStructure($this->communitySharing);

		$this->assertEquals(1, AffiliationLib::countNetworks($eStructureProducer), 'la ferme n\'est rattachée qu\'à un réseau');
		$this->assertEquals(0, AffiliationLib::countNetworks(new Structure(['id' => 0])), 'une ferme sans rattachement');

		// Écriture directe d'une colonne du décor : `StructureLib::update()` refuse de changer le type d'un groupe.
		$setType = fn(string $communityType) => Structure::model()
			->whereId($eStructureCommunity['id'])
			->update(['communityType' => $communityType]);

		$setType(Structure::EDUCATION);
		$this->assertEquals(0, AffiliationLib::countNetworks($eStructureProducer), 'une formation n\'est pas un réseau');

		$setType(Structure::NETWORK);
		$this->assertEquals(1, AffiliationLib::countNetworks($eStructureProducer), 'le témoin : redevenue réseau, elle compte');

		$this->leave($this->getUserOther(), $eStructureCommunity);
		$this->assertEquals(0, AffiliationLib::countNetworks($eStructureProducer), 'l\'auteur parti du réseau, son rattachement ne compte plus');

		$names = fn(string $visibility, int $networks) => str_contains(StructureUi::getProfileAudience(new Structure(['profileVisibility' => $visibility]), $networks), 'quipe');

		$this->assertTrue($names(Structure::NONE, 1), 'un profil fermé, dans un réseau : le réglage dit que son équipe en lit une part');
		$this->assertFalse($names(Structure::NONE, 0), 'hors d\'un réseau, il ne le dit pas');
		$this->assertFalse($names(Structure::PUBLIC, 1), 'ni pour un profil ouvert à tous');

	}

	/**
	 * La liste qu'un administrateur lit dans le paramétrage de sa structure (`getCommunitiesAttached()`)
	 * ne passe pas par `applyStillValid()` : un groupe par couple, quel que soit le nombre de membres
	 * qui ont rattaché, et plus rien une fois le couple défait.
	 */
	public function testOneGroupPerCoupleWithEveryAuthor(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructureProducer = $this->getStructure($this->structureOtherAssociate);
		$eStructureCommunity = $this->getStructure($this->communitySharing);

		Affiliation::model()
			->whereStructureProducer($eStructureProducer)
			->whereStructureCommunity($eStructureCommunity)
			->delete();

		$this->assertFalse(
			AffiliationLib::getCommunitiesAttached($eStructureProducer)->offsetExists($eStructureCommunity['id']),
			'sans rattachement, le groupe n\'est pas listé'
		);

		foreach([$this->user, $this->userOther] as $user) {

			$fw = new \FailWatch();

			AffiliationLib::create(new Affiliation([
				'user' => new \user\User(['id' => $user]),
				'structureProducer' => $eStructureProducer,
				'structureCommunity' => $eStructureCommunity,
				'contributesQuotation' => TRUE
			]));

			$this->assertTrue($fw->ok(), 'rattachement par l\'utilisateur '.$user.' accepté ('.json_encode($fw->get()).')');

		}

		$cStructureCommunity = AffiliationLib::getCommunitiesAttached($eStructureProducer);

		if($this->assertTrue($cStructureCommunity->offsetExists($eStructureCommunity['id']), 'le groupe est listé') === FALSE) {
			return;
		}

		$eStructureListed = $cStructureCommunity[$eStructureCommunity['id']];

		$this->assertEquals(
			[$this->user, $this->userOther],
			$eStructureListed['cUserAffiliation']->getIds(),
			'une seule carte porte les deux membres qui ont rattaché'
		);
		$this->assertTrue($eStructureListed['contributes'], 'la contribution aux relevés est lue');

		AffiliationLib::deleteByStructures($eStructureProducer, $eStructureCommunity);

		$this->assertFalse(
			AffiliationLib::getCommunitiesAttached($eStructureProducer)->offsetExists($eStructureCommunity['id']),
			'le couple défait, le groupe n\'est plus listé'
		);

	}

	/**
	 * La contribution aux relevés de prix est celle du couple (ferme, groupe) : un associé qui rattache à son tour la
	 * ferme ne rouvre pas ce que l'autre a coupé, ni ne coupe ce que l'autre laisse ouvert.
	 */
	public function testASecondAuthorKeepsTheContribution(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructureProducer = $this->getStructure($this->structureOtherAssociate);
		$eStructureCommunity = $this->getGroup();

		foreach([FALSE, TRUE] as $contributes) {

			AffiliationLib::deleteByStructures($eStructureProducer, $eStructureCommunity);

			$this->affiliate($this->getUserOther(), $eStructureProducer, $eStructureCommunity, TRUE);
			AffiliationLib::setContribution($eStructureProducer, $eStructureCommunity, $contributes);
			$this->affiliate($this->getUser(), $eStructureProducer, $eStructureCommunity, $contributes === FALSE);

			$contributions = Affiliation::model()
				->select(['user', 'contributesQuotation'])
				->whereStructureProducer($eStructureProducer)
				->whereStructureCommunity($eStructureCommunity)
				->sort(['id' => SORT_ASC])
				->getCollection()
				->makeArray(fn(Affiliation $eAffiliation) => [$eAffiliation['user']['id'], $eAffiliation['contributesQuotation']]);

			$this->assertEquals([[$this->userOther, $contributes], [$this->user, $contributes]], array_values($contributions), 'la contribution '.($contributes ? 'ouverte' : 'coupée').' vaut pour les deux rattachements');

		}

	}

	private function affiliate(\user\User $eUser, Structure $eStructureProducer, Structure $eStructureCommunity, bool $contributes): void {

		$fw = new \FailWatch();

		AffiliationLib::create(new Affiliation([
			'user' => $eUser,
			'structureProducer' => $eStructureProducer,
			'structureCommunity' => $eStructureCommunity,
			'contributesQuotation' => $contributes
		]));

		$this->assertTrue($fw->ok(), 'le compte '.$eUser['id'].' rattache la ferme, lu : '.json_encode($fw->get()));

	}

}
?>
