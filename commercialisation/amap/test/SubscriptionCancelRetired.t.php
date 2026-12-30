<?php
namespace amap;

/**
 * L'annulation que le bureau demande au producteur dit qui il a retiré de l'AMAP, l'adhérent ou le
 * producteur lui-même.
 *
 * Ce qui s'y prouve :
 * 1. producteur retiré : l'e-mail et la carte du producteur, puis l'e-mail de l'accord et celui du
 *    refus à l'adhérente, disent que c'est lui qui est parti, et aucun que c'est elle ;
 * 2. adhérente retirée : les mêmes quatre textes disent que c'est elle ;
 * 3. l'adhérente sortie à son tour, l'accord garde la cause de la demande ;
 * 4. le producteur revenu, par « Réactiver » ou par une invitation acceptée, n'a plus la demande à
 *    traiter, et l'accueil où mène l'e-mail s'ouvre sans elle ;
 * 5. chaque retour ne retire que les demandes nées de son propre départ ;
 * 6. le refus se lit sur la fiche du bureau et sur celle du producteur, jusqu'au retour du producteur.
 *
 * Décor : `SubscriptionFixtureTest`, une saison de huit dates et la souscription signée de Gisèle,
 * l'horloge sur la troisième.
 *
 * Lancement : dev/test package=amap file=SubscriptionCancelRetired
 */
class SubscriptionCancelRetiredTest extends SubscriptionFixtureTest {

	private array $devSendOnly = [];

	public function setUp(): void {

		parent::setUp();

		// Aucun courriel réel : la demande et sa réponse passent par `SendLib`.
		$this->devSendOnly = \mail\MailSetting::$devSendOnly;
		\mail\MailSetting::$devSendOnly = [];

	}

	public function tearDown(): void {

		\mail\MailSetting::$devSendOnly = $this->devSendOnly;

		parent::tearDown();

	}

	public function testTheTextsSayTheProducerLeft(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, , $eSubscription] = $this->cancelScene();

		$eSubscriptionRequest = $this->retireProducer($eContract, $eSubscription);
		$producer = encode($this->getStructure($this->structureFirst)['name']);

		$this->assertSays(MailUi::getSubscriptionRequestCancelMail(SubscriptionRequestLib::getForMail($eSubscriptionRequest)), 'car vous ne faites plus partie de l\'AMAP', 'car il ne fait plus partie', 'l\'e-mail de la demande');
		$this->assertSays([$this->card($eContract)], 'Vous ne faites plus partie de l\'AMAP, qui demande d\'annuler la souscription de l\'adhérent Gisèle', 'Gisèle ZZTEST ne fait plus partie', 'la carte du producteur');

		$this->assertSays(MailUi::getSubscriptionRequestCancelRefusedMail($this->answered($eSubscriptionRequest, SubscriptionRequest::REFUSED)), $producer.' ne fait plus partie de l\'AMAP. ', 'ous sortant de l\'AMAP', 'l\'e-mail du refus');
		$this->assertSays(MailUi::getSubscriptionRequestCancelRefusedMail($this->answered($eSubscriptionRequest, SubscriptionRequest::REFUSED)), 'continue malgré la sortie du producteur', 'votre sortie', 'l\'objet du refus');

		$this->accept($eSubscriptionRequest);

		$this->assertSays(MailUi::getSubscriptionRequestCancelAcceptedMail(SubscriptionRequestLib::getForMail($eSubscriptionRequest)), $producer.' ne fait plus partie de l\'AMAP et a accepté', 'ous sortant de l\'AMAP', 'l\'e-mail de l\'accord');

	}

	public function testTheTextsSayTheMemberLeft(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eCustomer, $eSubscription] = $this->cancelScene();

		$eSubscriptionRequest = $this->retireCustomer($eCustomer, $eSubscription);

		$this->assertSays(MailUi::getSubscriptionRequestCancelMail(SubscriptionRequestLib::getForMail($eSubscriptionRequest)), 'car il ne fait plus partie de l\'AMAP', 'vous ne faites plus partie', 'l\'e-mail de la demande');
		$this->assertSays([$this->card($eContract)], 'ne fait plus partie de l\'AMAP, qui demande d\'annuler sa souscription', 'Vous ne faites plus partie', 'la carte du producteur');
		$this->assertSays(MailUi::getSubscriptionRequestCancelRefusedMail($this->answered($eSubscriptionRequest, SubscriptionRequest::REFUSED)), 'continue malgré votre sortie de l\'AMAP', 'la sortie du producteur', 'l\'e-mail du refus');

		$this->accept($eSubscriptionRequest);

		$this->assertSays(MailUi::getSubscriptionRequestCancelAcceptedMail(SubscriptionRequestLib::getForMail($eSubscriptionRequest)), 'l\'a demandé en vous sortant de l\'AMAP', 'ne fait plus partie de l\'AMAP', 'l\'e-mail de l\'accord');

	}

	/** Les deux sortis, leurs statuts ne disent plus qui a motivé la demande. */
	public function testTheCauseHoldsWhenTheMemberLeavesToo(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eCustomer, $eSubscription] = $this->cancelScene();

		$eSubscriptionRequest = $this->retireProducer($eContract, $eSubscription);

		$this->connect(self::USER);
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/customer:doRetire', ['id' => $eCustomer['id'], 'notify' => 0, 'leave' => [$eSubscription['id'] => CustomerLib::LEAVE_KEEP]]), 'témoin : la sortie de l\'adhérente est refusée');

		$this->accept($eSubscriptionRequest);

		$this->assertSays(MailUi::getSubscriptionRequestCancelAcceptedMail(SubscriptionRequestLib::getForMail($eSubscriptionRequest)), 'ne fait plus partie de l\'AMAP et a accepté', 'ous sortant de l\'AMAP', 'l\'e-mail de l\'accord');

	}

	public function testAReactivatedProducerHasNothingLeftToAnswer(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, , $eSubscription] = $this->cancelScene();

		$eSubscriptionRequest = $this->retireProducer($eContract, $eSubscription);

		$this->connect(self::USER);
		$this->assertEquals(\RedirectAction::class, get_class($this->executePageAction('amap/producer:doRestore', ['id' => $eContract['producer']['id']]) ?? new \stdClass()), 'témoin : la réactivation est refusée');

		$this->assertWithdrawn($eContract, $eSubscription, $eSubscriptionRequest);

	}

	public function testAProducerBackByInvitationHasNothingLeftToAnswer(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, , $eSubscription] = $this->cancelScene();

		$eSubscriptionRequest = $this->retireProducer($eContract, $eSubscription);

		$this->connect(self::USER);

		$eStructureAmap = $this->getStructure($this->amap);

		// Sans `build()`, qui jugerait le formulaire d'invitation : ce cas ne veut que l'invitation acceptée.
		$eInvite = new \structure\Invite([
			'structure' => $eStructureAmap,
			'type' => \structure\Invite::MEMBER,
			'memberRole' => \structure\RoleLib::getOne($eStructureAmap, 'producer'),
			'email' => NULL,
			'notifyEmail' => FALSE,
			'expiresAt' => NULL
		]);

		\structure\InviteLib::create($eInvite);

		$eInvite = \structure\InviteLib::getById($eInvite['id'], \structure\Invite::getSelection());

		$this->connect($this->userProducer);

		\structure\InviteLib::prepareShare($eInvite);

		$fw = new \FailWatch();

		$eInvite['eProducer']->build(ProducerLib::getPropertiesCreate(), ['producer' => $this->structureFirst]);

		$this->assertTrue(\structure\InviteLib::accept($eInvite, \user\ConnectionLib::getOnline(), $eInvite['eProducer']['producer']), 'témoin : l\'invitation est refusée');
		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		$this->assertWithdrawn($eContract, $eSubscription, $eSubscriptionRequest);

	}

	public function testAReturnOnlyWithdrawsItsOwnRequests(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eCustomer, $eSubscription] = $this->cancelScene();

		// Le producteur sort en demandant l'annulation, l'adhérente sort puis revient : la demande reste.
		$eSubscriptionRequest = $this->retireProducer($eContract, $eSubscription);

		$this->connect(self::USER);
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/customer:doRetire', ['id' => $eCustomer['id'], 'notify' => 0, 'leave' => [$eSubscription['id'] => CustomerLib::LEAVE_KEEP]]), 'témoin : la sortie de l\'adhérente est refusée');
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/customer:doRestore', ['id' => $eCustomer['id']]), 'témoin : la réintégration est refusée');

		$this->assertEquals(SubscriptionRequest::WAITING, $this->status($eSubscriptionRequest), 'le retour de l\'adhérente retire l\'annulation née de la sortie du producteur');

		// L'inverse : l'adhérente sort en demandant l'annulation, le producteur sort puis revient.
		$this->executePage('amap/producer:doRestore', ['id' => $eContract['producer']['id']]);
		$this->assertEquals(SubscriptionRequest::WITHDRAWN, $this->status($eSubscriptionRequest), 'témoin : le retour du producteur laisse sa demande');

		$eSubscriptionRequestCustomer = $this->retireCustomer(\selling\CustomerLib::getById($eCustomer['id']), $eSubscription);

		$this->retire($eContract, [$eSubscription['id'] => CustomerLib::LEAVE_KEEP]);
		$this->connect(self::USER);
		$this->executePage('amap/producer:doRestore', ['id' => $eContract['producer']['id']]);

		$this->assertEquals(Producer::ACTIVE, $this->producer($eContract)['status'], 'témoin : le producteur n\'est pas réactivé');
		$this->assertEquals(SubscriptionRequest::WAITING, $this->status($eSubscriptionRequestCustomer), 'le retour du producteur retire l\'annulation née de la sortie de l\'adhérente');

	}

	public function testTheRefusalIsReadUntilTheProducerReturns(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, , $eSubscription] = $this->cancelScene();

		$eSubscriptionRequest = $this->retireProducer($eContract, $eSubscription);

		$this->connect($this->userProducer);
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionRequest:doRefuse', ['id' => $eSubscriptionRequest['id'], 'refusedReason' => 'Je finis la saison']), 'témoin : le refus est refusé');

		$this->assertEquals([TRUE, TRUE], $this->refusalRead($eSubscription), 'le refus ne se lit pas sur les deux fiches, producteur puis bureau');

		$this->connect(self::USER);
		$this->executePage('amap/producer:doRestore', ['id' => $eContract['producer']['id']]);
		$this->assertEquals(Producer::ACTIVE, $this->producer($eContract)['status'], 'témoin : le producteur n\'est pas réactivé');

		$this->assertEquals([FALSE, FALSE], $this->refusalRead($eSubscription), 'le refus se lit encore après le retour du producteur');

	}

	/** `[contrat, adhérente, souscription signée]`, deux paniers livrés. */
	private function cancelScene(): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eCustomer = $this->customer($eStructureAmap, 'Gisèle', new \user\User(), 'zzgisele-annulation@example.org');
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 2)).' 08:00:00');

		return [
			ContractLib::getById($eContract['id'], Contract::getSelection()),
			\selling\CustomerLib::getById($eCustomer['id']),
			$eSubscription
		];

	}

	private function retire(Contract $eContract, array $leave): void {

		$this->connect(self::USER);

		$action = $this->executePageAction('amap/producer:doArchive', ['id' => $eContract['producer']['id'], 'origin' => 'producer', 'leave' => $leave]);

		$this->assertEquals(\RedirectAction::class, $action === NULL ? NULL : get_class($action), 'témoin : le retrait du producteur est refusé');

	}

	private function retireProducer(Contract $eContract, Subscription $eSubscription): SubscriptionRequest {

		$this->retire($eContract, [$eSubscription['id'] => CustomerLib::LEAVE_CANCEL]);

		return SubscriptionRequestLib::getWaitingBySubscription($eSubscription);

	}

	private function retireCustomer(\selling\Customer $eCustomer, Subscription $eSubscription): SubscriptionRequest {

		$this->connect(self::USER);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/customer:doRetire', ['id' => $eCustomer['id'], 'notify' => 0, 'leave' => [$eSubscription['id'] => CustomerLib::LEAVE_CANCEL]]), 'témoin : le retrait de l\'adhérente est refusé');

		return SubscriptionRequestLib::getWaitingBySubscription($eSubscription);

	}

	private function accept(SubscriptionRequest $eSubscriptionRequest): void {

		$this->connect($this->userProducer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionRequest:doAccept', ['id' => $eSubscriptionRequest['id']]), 'témoin : l\'accord est refusé');

	}

	/** La demande comme son e-mail la lit, répondue sans être écrite, pour lire les deux réponses d'une même demande. */
	private function answered(SubscriptionRequest $eSubscriptionRequest, string $status): SubscriptionRequest {

		$eSubscriptionRequestRead = SubscriptionRequestLib::getForMail($eSubscriptionRequest);
		$eSubscriptionRequestRead['status'] = $status;
		$eSubscriptionRequestRead['refusedReason'] = 'Je finis la saison';

		return $eSubscriptionRequestRead;

	}

	private function card(Contract $eContract): string {

		$this->connect($this->userProducer);

		return new SubscriptionRequestUi()->getProducerDecks(SubscriptionRequestLib::getWaitingByProducer($this->producer($eContract)));

	}

	private function status(SubscriptionRequest $eSubscriptionRequest): string {
		return SubscriptionRequestLib::getById($eSubscriptionRequest['id'], ['status'])['status'];
	}

	/** Ce que la fiche dit du refus, chez le producteur puis chez le bureau. */
	private function refusalRead(Subscription $eSubscription): array {

		$this->connect($this->userProducer);
		$dataProducer = $this->viewData(substr(SubscriptionUi::url($this->getStructure($this->structureFirst), $eSubscription), 1));

		$this->connect(self::USER);
		$dataAmap = $this->viewData(substr(SubscriptionUi::urlCollective(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection())), 1));

		return [
			str_contains(new SubscriptionRequestUi()->getRefusedProducer($dataProducer->eSubscriptionRequestRefusedCancel), 'Je finis la saison'),
			str_contains(new SubscriptionRequestUi()->getCollective($dataAmap->eSubscription, $dataAmap->eSubscriptionRequestRefusedCancel, $dataAmap->cSubscriptionRequest), 'Je finis la saison')
		];

	}

	private function assertWithdrawn(Contract $eContract, Subscription $eSubscription, SubscriptionRequest $eSubscriptionRequest): void {

		$this->assertEquals(Producer::ACTIVE, $this->producer($eContract)['status'], 'témoin : le producteur n\'est pas revenu');
		$this->assertEquals(SubscriptionRequest::WITHDRAWN, $this->status($eSubscriptionRequest), 'l\'annulation attend encore le producteur revenu');
		$this->assertEquals(Subscription::SIGNED, SubscriptionLib::getById($eSubscription['id'])['status'], 'la souscription ne continue pas');

		$this->connect($this->userProducer);

		// L'adresse du bouton de l'e-mail (`MailUi::getSubscriptionRequestCancelMail()`)
		$eProducer = $this->producer($eContract);
		$data = $this->viewData(substr(ListUi::urlAmap($eProducer['producer'], $eProducer), 1));

		$this->assertTrue($data->cSubscriptionRequest->empty(), 'l\'accueil où mène l\'e-mail propose encore de répondre');

	}

	private function assertSays(array $content, string $said, string $unsaid, string $where): void {

		$text = html_entity_decode(strip_tags(implode("\n", $content)), ENT_QUOTES);
		$text = preg_replace('/[\s\x{00A0}]+/u', ' ', $text);

		$this->assertTrue(str_contains($text, html_entity_decode($said, ENT_QUOTES)), $where.' ne dit pas « '.$said.' » : '.mb_substr($text, 0, 400));
		$this->assertFalse(str_contains($text, $unsaid), $where.' dit « '.$unsaid.' »');

	}

}
?>
