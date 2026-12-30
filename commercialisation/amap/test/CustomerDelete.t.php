<?php
namespace amap;

/**
 * La suppression d'une fiche client que l'AMAP nomme encore : une souscription, une adhésion, une
 * demande, une liste d'attente ou une permanence la retient, sans qu'aucune vente existe. Un réglage
 * de la fiche ou un lien vers celle d'un producteur ne la retient pas.
 *
 * php framework/lime.php -e dev dev/test package=amap file=CustomerDelete
 */
class CustomerDeleteTest extends SubscriptionFixtureTest {

	private ?array $devSendOnly = NULL;

	public function setUp(): void {

		parent::setUp();

		// Aucun courriel réel : la souscription et la liste d'attente écrivent à l'adhérent.
		$this->devSendOnly = \mail\MailSetting::$devSendOnly;
		\mail\MailSetting::$devSendOnly = [];

	}

	public function tearDown(): void {

		\mail\MailSetting::$devSendOnly = $this->devSendOnly;

		parent::tearDown();

	}

	public function testASubscriptionKeepsItsThreeCustomers(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eCustomer = $this->customer($eStructureAmap, 'Titulaire', email: 'zztitulaire-suppression@example.org');
		$eCustomerSecond = $this->customer($eStructureAmap, 'Second', email: 'zzsecond-suppression@example.org');

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		Subscription::model()->update($eSubscription, ['customerSecond' => $eCustomerSecond]);

		$eCustomerProducer = SubscriptionLib::getById($eSubscription['id'], ['customerProducer' => ['id']])['customerProducer'];

		$this->assertTrue($eCustomerProducer->notEmpty(), 'la souscription n\'a pas de fiche chez le producteur');
		$this->assertEquals(0, \selling\Sale::model()->whereCustomer($eCustomerProducer)->count(), 'une vente retient déjà la fiche du producteur');

		$this->assertKept($eCustomer, 'Customer::deletedMember', 'le titulaire');
		$this->assertKept($eCustomerSecond, 'Customer::deletedMember', 'le second titulaire');
		$this->assertKept($eCustomerProducer, 'Customer::deletedContract', 'la fiche chez le producteur');

		// Une souscription annulée reste dans l'historique du contrat, avec le nom de l'adhérent.
		Subscription::model()->update($eSubscription, ['status' => Subscription::CANCELED]);

		$this->assertKept($eCustomer, 'Customer::deletedMember', 'le titulaire d\'une souscription annulée');
		$this->assertKept($eCustomerProducer, 'Customer::deletedContract', 'la fiche du producteur d\'une souscription annulée');

	}

	public function testThePageRefusesOnBothSides(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eCustomer = $this->customer($eStructureAmap, 'Page', email: 'zzpage-suppression@example.org');
		$eCustomerFree = $this->customer($eStructureAmap, 'Libre', email: 'zzlibre-suppression@example.org');

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);
		$eCustomerProducer = SubscriptionLib::getById($eSubscription['id'], ['customerProducer' => ['id']])['customerProducer'];

		$this->connect($this->userProducer);
		$this->assertEquals([\FailAction::class, 'Customer::deletedContract'], $this->executePage('selling/customer:doDelete', ['id' => $eCustomerProducer['id']]), 'la page du producteur');

		$this->connect(self::USER);
		$this->assertEquals([\FailAction::class, 'Customer::deletedMember'], $this->executePage('selling/customer:doDelete', ['id' => $eCustomer['id']]), 'la route appelée dans l\'AMAP');

		$this->assertTrue(\selling\Customer::model()->exists($eCustomerProducer), 'la page a supprimé la fiche du producteur');
		$this->assertTrue(\selling\Customer::model()->exists($eCustomer), 'la route a supprimé la fiche de l\'adhérent');

		// Le témoin : la même route supprime une fiche que rien ne nomme.
		$this->assertEquals(\RedirectAction::class, $this->executePage('selling/customer:doDelete', ['id' => $eCustomerFree['id']])[0], 'une fiche libre n\'est plus supprimée');
		$this->assertFalse(\selling\Customer::model()->exists($eCustomerFree), 'la fiche libre est toujours là');

	}

	public function testAMembershipKeepsItsCustomer(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		$eStructureAmap = $this->getStructure($this->amap);
		$eCustomer = $this->customer($eStructureAmap, 'Adhesion');

		$eMembership = MembershipLib::getNew($eStructureAmap, $eCustomer);
		$eMembership['amount'] = NULL;
		$eMembership['startAt'] = date('Y-m-d', \Clock::shift('-400 days'));
		$eMembership['endAt'] = date('Y-m-d', \Clock::shift('-40 days'));
		MembershipLib::create($eMembership);

		$this->assertKept($eCustomer, 'Customer::deletedMember', 'l\'adhésion terminée');

	}

	public function testARequestKeepsItsCustomer(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		$eStructureAmap = $this->getStructure($this->amap);
		$eCustomer = $this->customer($eStructureAmap, 'Demande');

		// Par le modèle : `MembershipRequestLib::create()` est le formulaire public, et la fiche n'y est
		// posée qu'à l'accord du bureau.
		$eMembershipRequest = new MembershipRequest([
			'amap' => $eStructureAmap,
			'firstName' => 'Demande',
			'lastName' => 'zzTest',
			'email' => 'zzdemande-suppression@example.org',
			'phone' => '0600000000',
			'status' => MembershipRequest::ACCEPTED,
			'confirmedAt' => \Clock::datetime(),
			'customer' => $eCustomer
		]);
		MembershipRequest::model()->insert($eMembershipRequest);

		$this->assertKept($eCustomer, 'Customer::deletedMember', 'la demande d\'adhésion');

	}

	public function testAWaitingListAndAnInvitationKeepTheirCustomer(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eCustomerWaiting = $this->customer($eStructureAmap, 'Attente');

		// Par le modèle : `ContractWaitingLib::create()` exige un contrat complet, que ce cas n'éprouve pas.
		$eContractWaiting = new ContractWaiting([
			'contract' => $eContract,
			'customer' => $eCustomerWaiting
		]);
		ContractWaiting::model()->insert($eContractWaiting);

		$this->assertKept($eCustomerWaiting, 'Customer::deletedMember', 'la liste d\'attente');

		$eCustomer = $this->customer($eStructureAmap, 'Titulaire', email: 'zztitulaire-partage@example.org');
		$eCustomerInvited = $this->customer($eStructureAmap, 'Invite');

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		// Par le modèle : `SubscriptionInvitationLib::create()` envoie l'invitation, et la fiche n'y est
		// posée qu'à son acceptation.
		$eSubscriptionInvitation = new SubscriptionInvitation([
			'subscription' => $eSubscription,
			'email' => 'zzinvite-suppression@example.org',
			'pickup' => SubscriptionInvitation::ALTERNATE,
			'payment' => SubscriptionInvitation::HOLDER,
			'status' => SubscriptionInvitation::ACCEPTED,
			'expiresAt' => date('Y-m-d', \Clock::shift('+7 days')),
			'customer' => $eCustomerInvited
		]);
		SubscriptionInvitation::model()->insert($eSubscriptionInvitation);

		$this->assertKept($eCustomerInvited, 'Customer::deletedMember', 'l\'invitation à partager un contrat');

	}

	public function testADutyKeepsItsCustomer(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, , , , $cDistribution] = $this->scene();

		$eCustomer = $this->customer($eStructureAmap, 'Permanence');

		$eDuty = new Duty([
			'distribution' => $cDistribution->last(),
			'name' => 'Accueil',
			'places' => 2
		]);
		DutyLib::create($eDuty);

		$eVolunteer = VolunteerLib::getNew(DutyLib::getById($eDuty['id']));
		$eVolunteer['customer'] = $eCustomer;
		VolunteerLib::create($eVolunteer);

		$this->assertKept($eCustomer, 'Customer::deletedMember', 'la permanence');

		VolunteerLib::delete($eVolunteer);

		$this->assertDeleted($eCustomer, 'la permanence quittée');

	}

	public function testASettingOrALinkKeepsNothing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		$eStructureAmap = $this->getStructure($this->amap);

		$eCustomer = $this->customer($eStructureAmap, 'Reglage');
		$eCustomerProducer = $this->customer($this->getStructure($this->structureFirst), 'Origine');

		DutyExemptionLib::exempt($eCustomer);
		RemindStopLib::stop($eCustomer);

		CustomerLinkLib::create(new CustomerLink([
			'customer' => $eCustomer,
			'producer' => $this->getStructure($this->structureFirst),
			'customerProducer' => $eCustomerProducer
		]));

		$this->assertTrue(DutyExemptionLib::isExempt($eCustomer), 'la dispense n\'est pas posée');
		$this->assertTrue(RemindStopLib::getByCustomer($eCustomer)->notEmpty(), 'le rappel coupé n\'est pas posé');
		$this->assertEquals(1, CustomerLink::model()->whereCustomer($eCustomer)->count(), 'le lien n\'est pas posé');

		$this->assertDeleted($eCustomerProducer, 'la fiche d\'origine d\'un lien');
		$this->assertDeleted($eCustomer, 'une fiche qui n\'a que des réglages');

	}

	private function assertKept(\selling\Customer $eCustomer, string $fail, string $case): void {

		$fw = $this->delete($eCustomer);

		$this->assertTrue($fw->has($fail), $case.' : '.json_encode($fw->get()).' au lieu de '.$fail);
		$this->assertTrue(\selling\Customer::model()->exists($eCustomer), $case.' : la fiche est supprimée');

	}

	private function assertDeleted(\selling\Customer $eCustomer, string $case): void {

		$fw = $this->delete($eCustomer);

		$this->assertTrue($fw->ok(), $case.' : la suppression est refusée, '.json_encode($fw->get()));
		$this->assertFalse(\selling\Customer::model()->exists($eCustomer), $case.' : la fiche est toujours là');

	}

	private function delete(\selling\Customer $eCustomer): \FailWatch {

		$eCustomer = \selling\CustomerLib::getById($eCustomer['id']);

		return $this->inStructure($eCustomer['structure'], function() use($eCustomer) {

			$fw = new \FailWatch();

			\selling\CustomerLib::delete($eCustomer);

			return $fw;

		});

	}

}
?>
