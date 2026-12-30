<?php
namespace network;

require_once __DIR__.'/../../mail/test/RefusedMailFixture.php';

/**
 * L'équipe d'un réseau invite une ferme rattachée à partager ses données de production
 * (`network/producer:doInviteProduction`, `\structure\AffiliationLib::inviteProduction()`).
 *
 * Décor : le réseau G3, qui demande les données de production, sa ferme F2 rattachée sans les partager et sa ferme F1
 * qui les partage (`\structure\FixtureLib`). L'administrateur du réseau est semé en `example.org`, tout se joue dans
 * la transaction de `TransactionTest`. Pour les cas qui lisent un envoi, il est ouvert aux seules adresses des deux
 * associés de F2, sans requête vers le fournisseur : l'e-mail se lit dans `mailEmail`.
 *
 * Lancement : dev/test package=network file=ProducerInvite
 */
class ProducerInviteTest extends \dev\TransactionTest {

	use \mail\RefusedMailFixture;

	/** L'administrateur de F2, qui l'a rattachée à G3. */
	const FARMER = 'decor.f2.admin@example.org';

	/** L'administrateur de F1, membre de G3, que les cas à deux associés font entrer dans F2. */
	const ASSOCIATE = 'decor.f1.admin@example.org';

	private \structure\Structure $eStructureNetwork;
	private \structure\Structure $eStructureShared;
	private \structure\Structure $eStructureUnshared;

	protected function getTransactionModel(): \ModuleModel {
		return Producer::model();
	}

	public function init(): void {

		$this->eStructureNetwork = \structure\StructureLib::getById(\structure\FixtureLib::G3);
		$this->eStructureShared = \structure\StructureLib::getById(\structure\FixtureLib::F1);
		$this->eStructureUnshared = \structure\StructureLib::getById(\structure\FixtureLib::F2);

	}

	public function testInvite(): void {

		$this->setClock('2026-12-17 10:00:00');

		$eUserAdmin = $this->createNetworkAdmin();
		$eUserAdvisor = $this->getUser('decor.g3.conseiller@example.org');

		$eProducer = $this->getProducer($this->eStructureUnshared);

		$this->assertTrue($eProducer['linked'] and $eProducer['sharesProduction'] === FALSE, 'le cas : F2 est rattachée à G3 sans partager ses données de production');
		$this->assertEquals(NULL, $eProducer['productionInvitedAt'], 'le cas : F2 n\'a jamais été invitée');

		$this->assertEquals(\NotAllowedAction::class, $this->executeInvite($eProducer, $eUserAdvisor), 'le conseiller, qui n\'administre pas le réseau, n\'invite pas');
		$this->assertEquals([NULL], $this->getInvitedAt($this->eStructureUnshared), 'et rien n\'est posé');

		$this->assertEquals(\ReloadAction::class, $this->executeInvite($eProducer, $eUserAdmin), 'l\'administrateur du réseau invite F2');
		$this->assertEquals(['2026-12-17 10:00:00'], $this->getInvitedAt($this->eStructureUnshared), 'le rattachement garde la date de l\'invitation');

		$eProducer = $this->getProducer($this->eStructureUnshared);

		$this->assertEquals('2026-12-17 10:00:00', $eProducer['productionInvitedAt'], 'la fiche du réseau la lit');
		$this->assertTrue($eProducer->isProductionInvitable(), 'F2 reste à inviter');
		$this->assertFalse($eProducer->acceptInviteProduction(), 'mais pas avant le délai');
		$this->assertEquals(\NotExpectedAction::class, $this->executeInvite($eProducer, $eUserAdmin), 'la route refuse une seconde invitation le même jour');

		$fw = new \FailWatch();
		\structure\AffiliationLib::inviteProduction($this->eStructureUnshared, $this->eStructureNetwork);
		$this->assertTrue($fw->has('Affiliation::productionInvitedAt.tooEarly'), 'le Lib la refuse aussi, relue sous verrou, lu : '.json_encode($fw->get()));
		$this->assertEquals(['2026-12-17 10:00:00'], $this->getInvitedAt($this->eStructureUnshared), 'sans toucher à la date');

		$this->setClock('2026-12-24 09:59:59');
		$this->assertFalse($this->getProducer($this->eStructureUnshared)->acceptInviteProduction(), 'toujours refusée une seconde avant les '.\structure\Affiliation::PRODUCTION_INVITATION_DAYS.' jours');

		$this->setClock('2026-12-24 10:00:00');
		$eProducer = $this->getProducer($this->eStructureUnshared);
		$this->assertTrue($eProducer->acceptInviteProduction(), 'acceptée de nouveau au terme du délai');
		$this->assertEquals(\ReloadAction::class, $this->executeInvite($eProducer, $eUserAdmin), 'et la route invite de nouveau');
		$this->assertEquals(['2026-12-24 10:00:00'], $this->getInvitedAt($this->eStructureUnshared), 'à la nouvelle date');

	}

	public function testAlreadyShared(): void {

		$eUserAdmin = $this->createNetworkAdmin();

		$eProducer = $this->getProducer($this->eStructureShared);

		$this->assertTrue($eProducer['linked'] and $eProducer['sharesProduction'], 'le cas : F1 partage ses données de production avec G3');
		$this->assertFalse($eProducer->isProductionInvitable(), 'une ferme qui partage n\'est pas à inviter');
		$this->assertEquals(\NotExpectedAction::class, $this->executeInvite($eProducer, $eUserAdmin), 'la route refuse');

		$fw = new \FailWatch();
		\structure\AffiliationLib::inviteProduction($this->eStructureShared, $this->eStructureNetwork);
		$this->assertTrue($fw->has('Affiliation::shareProduction.granted'), 'le Lib aussi, lu : '.json_encode($fw->get()));
		$this->assertEquals([NULL], array_unique($this->getInvitedAt($this->eStructureShared)), 'sans poser de date');

	}

	/**
	 * L'associé qui a rattaché F2 le premier quitte le réseau, puis la ferme : ce qu'il accordait ne compte plus, et
	 * l'invitation va à l'associé resté. Le départ laisse son rattachement en base (`Member::OUT`).
	 */
	public function testAnAssociateWhoLeftIsNeitherReadNorWrittenTo(): void {

		$this->setClock('2026-12-17 10:00:00');
		$this->expectRefusedMail();

		$eUserAdmin = $this->createNetworkAdmin();
		$eUserFarmer = $this->getUser(self::FARMER);

		$this->affiliateAssociate();

		foreach([$this->eStructureNetwork, $this->eStructureUnshared] as $index => $eStructureLeft) {

			$this->setStatus($eUserFarmer, $this->eStructureNetwork, \structure\Member::IN);
			$this->setStatus($eUserFarmer, $this->eStructureUnshared, \structure\Member::IN);
			$this->setClock('2026-12-'.(17 + $index).' 10:00:00');

			// Hors build(), dispense des .t.php : l'accord d'un associé parti, sur son seul rattachement, et une ferme jamais invitée.
			$this->setAffiliations(['productionInvitedAt' => NULL]);
			$this->setAffiliations(['shareProduction' => new \Set(\structure\Community::STAFF)], $eUserFarmer);

			$this->assertTrue($this->getProducer($this->eStructureUnshared)['sharesProduction'], 'tant qu\'il est là, son accord vaut pour la ferme');

			$this->setStatus($eUserFarmer, $eStructureLeft, \structure\Member::OUT);

			$eProducer = $this->getProducer($this->eStructureUnshared);

			$this->assertTrue($eProducer['linked'] and $eProducer['sharesProduction'] === FALSE, 'parti, la ferme reste rattachée par l\'autre et ne partage plus');

			$sent = $this->getSent(fn() => $this->assertEquals(\ReloadAction::class, $this->executeInvite($eProducer, $eUserAdmin), 'le réseau l\'invite'));

			$this->assertEquals([self::ASSOCIATE], $sent, 'un seul e-mail, à l\'associé resté');
			$this->assertEquals(['2026-12-'.(17 + $index).' 10:00:00'], array_values(array_unique($this->getInvitedAt($this->eStructureUnshared))), 'la date se pose sur les deux rattachements');

		}

	}

	/**
	 * La ferme n'a plus de rattachement qui vaille, son seul auteur parti ou la ferme fermée depuis l'écran : l'invitation
	 * se refuse, sans rien écrire ni envoyer.
	 */
	public function testAFarmThatLeftIsRefused(): void {

		$eUserFarmer = $this->getUser(self::FARMER);

		$leave = [
			'son auteur a quitté le réseau' => [
				fn() => $this->setStatus($eUserFarmer, $this->eStructureNetwork, \structure\Member::OUT),
				fn() => $this->setStatus($eUserFarmer, $this->eStructureNetwork, \structure\Member::IN)
			],
			'la ferme est fermée' => [
				fn() => $this->setClosed(TRUE),
				fn() => $this->setClosed(FALSE)
			]
		];

		foreach($leave as $label => [$go, $back]) {

			$go();

			$fw = new \FailWatch();
			$sent = $this->getSent(fn() => \structure\AffiliationLib::inviteProduction($this->eStructureUnshared, $this->eStructureNetwork));

			$this->assertTrue($fw->has('Affiliation::structureProducer.left'), $label.' : l\'invitation est refusée, lu : '.json_encode($fw->get()));
			$this->assertEquals([], $sent, $label.' : aucun e-mail');
			$this->assertEquals([NULL], $this->getInvitedAt($this->eStructureUnshared), $label.' : aucune date');

			$back();

		}

	}

	/** Le second associé de F2 y entre et la rattache aussi à G3, dont il est déjà membre. */
	private function affiliateAssociate(): void {

		$eUser = $this->getUser(self::ASSOCIATE);

		// Hors build(), comme le pose `InviteLib::acceptMember()`.
		\structure\MemberLib::create(new \structure\Member([
			'user' => $eUser,
			'structure' => $this->eStructureUnshared,
			'role' => \structure\RoleLib::getOne($this->eStructureUnshared, 'admin'),
			'status' => \structure\Member::IN
		]));

		$fw = new \FailWatch();

		\structure\AffiliationLib::create(new \structure\Affiliation([
			'user' => $eUser,
			'structureProducer' => $this->eStructureUnshared,
			'structureCommunity' => $this->eStructureNetwork
		]), []);

		$this->assertTrue($fw->ok(), 'le second associé rattache F2, lu : '.json_encode($fw->get()));

	}

	private function setStatus(\user\User $eUser, \structure\Structure $eStructure, string $status): void {

		// Hors du Lib, dispense des .t.php : le départ d'un membre est l'état du cas, pas le geste éprouvé.
		\structure\Member::model()
			->whereUser($eUser)
			->whereStructure($eStructure)
			->update(['status' => $status]);

	}

	private function setClosed(bool $closed): void {

		// Hors du Lib, dispense des .t.php : la fermeture d'une ferme est l'état du cas, pas le geste éprouvé.
		\structure\Structure::model()
			->whereId($this->eStructureUnshared)
			->update(['status' => $closed ? \structure\Structure::CLOSED : \structure\Structure::ACTIVE]);

	}

	private function setAffiliations(array $values, \user\User $eUser = new \user\User()): void {

		\structure\Affiliation::model()
			->whereStructureProducer($this->eStructureUnshared)
			->whereStructureCommunity($this->eStructureNetwork)
			->whereUser($eUser, if: $eUser->notEmpty())
			->update($values);

	}

	/** Les adresses des deux associés à qui `$do` écrit, l'envoi ouvert à elles seules et le réseau fermé. */
	private function getSent(\Closure $do): array {

		$devSendOnly = \mail\MailSetting::$devSendOnly;
		\mail\MailSetting::$devSendOnly = [self::FARMER, self::ASSOCIATE];
		\util\CurlLib::setLocked(TRUE);

		$last = (int)\mail\Email::model()->select(['id' => new \Sql('MAX(id)', 'int')])->get()['id'];

		try {
			$do();
		} finally {
			\util\CurlLib::setLocked(FALSE);
			\mail\MailSetting::$devSendOnly = $devSendOnly;
		}

		return \mail\Email::model()
			->select(['to'])
			->where('id', '>', $last)
			->whereTo('IN', [self::FARMER, self::ASSOCIATE])
			->sort('id')
			->getCollection()
			->getColumn('to');

	}

	/**
	 * Un compte qui administre le réseau G3.
	 */
	private function createNetworkAdmin(): \user\User {

		$eUser = new \user\User([
			'firstName' => 'zzTest',
			'lastName' => 'Invite',
			'email' => 'zztest.network.invite.'.uniqid().'@example.org',
			'visibility' => \user\User::PUBLIC,
			'roleCustomer' => FALSE,
			'roleProducer' => FALSE,
			'roleConsultant' => TRUE,
			'roleTeacher' => FALSE
		]);

		// Hors build() : le domaine réservé et uniqid() assurent ce que build() vérifierait de l'adresse.
		\user\UserLib::create($eUser);

		// Hors build(), comme le pose `InviteLib::acceptMember()`.
		\structure\MemberLib::create(new \structure\Member([
			'user' => $eUser,
			'structure' => $this->eStructureNetwork,
			'role' => \structure\RoleLib::getOne($this->eStructureNetwork, 'admin'),
			'status' => \structure\Member::IN
		]));

		return \user\UserLib::getById($eUser['id']);

	}

	private function getUser(string $email): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail($email)
			->get();

	}

	/**
	 * La fiche de la ferme dans G3, telle que la page la relit : une fiche neuve faute de reprise sur cette base.
	 */
	private function getProducer(\structure\Structure $eStructureProducer): Producer {

		$read = fn() => Producer::model()
			->select(['id'])
			->whereCommunity($this->eStructureNetwork)
			->whereStructureProducer($eStructureProducer)
			->get();

		$eProducer = $read();

		if($eProducer->empty()) {

			$eAffiliation = \structure\Affiliation::model()
				->select(['user', 'structureProducer', 'structureCommunity' => ['type', 'communityType']])
				->whereStructureProducer($eStructureProducer)
				->whereStructureCommunity($this->eStructureNetwork)
				->get();

			ProducerLib::synchronizeAffiliation($eAffiliation);

			$eProducer = $read();

		}

		return ProducerLib::getByIdForCommunity($this->eStructureNetwork, $eProducer['id']);

	}

	private function getInvitedAt(\structure\Structure $eStructureProducer): array {

		return \structure\Affiliation::model()
			->select(['productionInvitedAt'])
			->whereStructureProducer($eStructureProducer)
			->whereStructureCommunity($this->eStructureNetwork)
			->getCollection()
			->makeArray(fn(\structure\Affiliation $eAffiliation) => $eAffiliation['productionInvitedAt']);

	}

	/**
	 * « Inviter à partager les données de production » posté comme le navigateur, sous `$eUser` : la classe de l'action
	 * que la route lève. Modèle de `ProducerTest::executeRetire()`.
	 */
	private function executeInvite(Producer $eProducer, \user\User $eUser): string {

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($eUser);

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'POST');

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];

		$_GET = [];
		$_POST = $_REQUEST = ['id' => (string)$eProducer['id']];

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, 'network/producer:doInviteProduction'), new \stdClass());
			return 'aucune action';
		} catch(\Action $action) {
			return get_class($action);
		} catch(\Throwable $exception) {
			return get_class($exception).' '.$exception->getMessage();
		} finally {
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
			\user\ConnectionLib::setOnline($eUserInitial);
		}

	}

}
?>
