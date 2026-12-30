<?php
namespace amap;

require_once __DIR__.'/../../../base/mail/test/RefusedMailFixture.php';

/**
 * La demande d'adhésion d'une personne sortie de l'AMAP, que sa fiche retirée attend.
 *
 * Ce qui s'y prouve :
 * 1. acceptée, avec ou sans cotisation, la demande réintègre la personne avant d'écrire son adhésion :
 *    sa fiche redevient active, aucune autre n'est créée, et la vente de la cotisation passe ;
 * 2. le numéro de téléphone de la demande va sur la fiche réintégrée, et la personne ne reçoit pas l'e-mail de la
 *    réintégration par le bureau : l'acceptation la prévient, avec l'invitation à créer le compte qu'elle n'a pas.
 *    Une invitation qui court encore est renvoyée, et une fiche déjà rattachée à un compte n'en reçoit aucune ;
 * 3. en lot, elle entre avec une demande ordinaire ;
 * 4. le panneau dit le retour, seul et en lot, et compte la personne dans la capacité de l'AMAP ;
 * 5. un refus levé pendant la boucle d'un lot nomme la demande qui l'arrête et dit combien ont été
 *    acceptées avant elle, les demandes déjà passées restant acceptées (arbitrage du 23/11) ;
 * 6. une demande qu'un autre membre du bureau accepte pendant la boucle n'est nommée que par ce refus.
 *
 * L'annulation qui attend le producteur est dans `SubscriptionCancelRequestTest`, l'invitation à partager
 * dans `MembershipRequestCoveredTest`.
 *
 * Décor : `MembershipRequestFixtureTest`, le formulaire allumé sans champ facultatif.
 *
 * Lancement : dev/test package=amap file=MembershipRequestReturn
 */
class MembershipRequestReturnTest extends MembershipRequestFixtureTest {

	use \mail\RefusedMailFixture;

	public function testAFormerMemberReturnsWithoutAContribution(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$eCustomer = $this->former($eStructure, 'marc');
		$eMembershipRequest = $this->request($eStructure, 'marc');

		$this->assertTrue($eMembershipRequest['customer']->is($eCustomer), 'témoin : la demande n\'est pas rattachée à la fiche de l\'ancien adhérent');
		$this->assertEquals(NULL, $eMembershipRequest['amount'], 'témoin : la demande porte une cotisation');

		$households = $this->countHouseholds($eStructure);

		$subjects = $this->subjectsOf($this->email('marc'), fn() => $this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id'], 'amount' => '']), 'le bureau n\'accepte pas la demande'));

		$this->assertReturned($eStructure, $eMembershipRequest, $eCustomer, NULL);
		$this->assertEquals(2, count($subjects), 'l\'ancien adhérent sans compte ne reçoit pas l\'e-mail de l\'acceptation et l\'invitation qu\'il annonce : '.implode(' | ', $subjects));
		$this->assertInvited($eStructure, $eCustomer, $this->email('marc'));
		$this->assertEquals($households + 1, $this->countHouseholds($eStructure), 'l\'AMAP ne compte pas l\'adhérent revenu');

	}

	/** Le lien d'une invitation déjà partie, qu'un e-mail de re-souscription peut porter, reste celui de la fiche. */
	public function testAnInvitationStillRunningIsSentAgain(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$eCustomer = $this->createCustomer($eStructure, 'Basile', $this->email('basile'));

		$this->inStructure($eStructure, fn() => \structure\InviteLib::create(new \structure\Invite([
			'structure' => $eStructure,
			'type' => \structure\Invite::CUSTOMER,
			'email' => $this->email('basile'),
			'sendMail' => FALSE,
			'eCustomer' => $eCustomer
		])));

		$eInvite = $this->assertInvited($eStructure, $eCustomer, $this->email('basile'));

		$eMembershipRequest = $this->request($eStructure, 'basile');

		$subjects = $this->subjectsOf($this->email('basile'), fn() => $this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id'], 'amount' => '']), 'le bureau n\'accepte pas la demande'));

		$this->assertEquals(2, count($subjects), 'la personne ne reçoit pas de nouveau son invitation : '.implode(' | ', $subjects));
		$this->assertTrue($this->assertInvited($eStructure, $eCustomer, $this->email('basile'))->is($eInvite), 'l\'acceptation remplace l\'invitation qui courait, dont le lien ne vaut plus rien');

		// Expirée, elle est remplacée
		\structure\Invite::model()->update($eInvite, ['expiresAt' => new \Sql('CURDATE() - INTERVAL 1 DAY')]);
		$eMembershipRequest = $this->request($eStructure, 'basile');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id'], 'amount' => '']), 'le bureau n\'accepte pas la seconde demande');
		$this->assertTrue($this->assertInvited($eStructure, $eCustomer, $this->email('basile'))->acceptExpired(), 'la personne reçoit une invitation expirée');

	}

	/** Le compte de la fiche a une autre adresse que la demande : il existe, et l'e-mail n'en promet pas un second. */
	public function testACustomerLinkedToAnotherAddressIsNotInvited(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$eCustomer = $this->createCustomer($eStructure, 'Basile', $this->email('basile'));
		$eMembershipRequest = $this->request($eStructure, 'basile');

		// Hors des Lib : `associateUser()` alignerait l'adresse de la fiche, et le cas veut les deux
		\selling\Customer::model()->update($eCustomer, ['user' => $this->getUser($this->userEmployee)]);

		$subjects = $this->subjectsOf($this->email('basile'), fn() => $this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id'], 'amount' => '']), 'le bureau n\'accepte pas la demande'));

		$this->assertEquals(1, count($subjects), 'une fiche qui a son compte reçoit une invitation à en créer un : '.implode(' | ', $subjects));

		$content = \mail\Email::model()->select(['html'])->whereTo($this->email('basile'))->sort(['id' => SORT_DESC])->get()['html'];
		$this->assertTrue(str_contains($content, HomeUi::urlEnter($eStructure)), 'l\'e-mail promet une invitation à la place de l\'entrée');

	}

	public function testAFormerMemberReturnsWithTheContribution(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: [], amount: 25.0);

		$eCustomer = $this->former($eStructure, 'marc');
		$eMembershipRequest = $this->request($eStructure, 'marc', ['phone' => '0639980077']);

		$this->assertTrue($eMembershipRequest['customer']->is($eCustomer), 'témoin : la demande n\'est pas rattachée à la fiche de l\'ancien adhérent');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id'], 'amount' => '25']), 'le bureau n\'accepte pas la demande');

		$eMembership = $this->assertReturned($eStructure, $eMembershipRequest, $eCustomer, 25.0);

		$this->assertTrue($eMembership['sale']->notEmpty(), 'la cotisation n\'a pas sa vente');
		$this->assertEquals($eMembershipRequest['phone'], $this->customerRead($eStructure, $eCustomer)['phone'], 'le numéro de la demande n\'est pas sur la fiche réintégrée');

	}

	public function testTheBarAcceptsAFormerMemberWithAnOrdinaryRequest(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: [], amount: 25.0);

		$eCustomer = $this->former($eStructure, 'marc');
		$eMembershipRequestAgathe = $this->request($eStructure, 'agathe');
		$eMembershipRequestMarc = $this->request($eStructure, 'marc');

		$ids = [$eMembershipRequestAgathe['id'], $eMembershipRequestMarc['id']];

		$this->assertEquals(
			[\ReloadAction::class, 'MembershipRequest::acceptedCollection', NULL],
			$this->actionOutcome('amap/membershipRequest:doAcceptCollection', ['ids' => $ids, 'amounts' => array_fill_keys($ids, '25')]),
			'le bureau n\'accepte pas les deux demandes'
		);

		$this->assertReturned($eStructure, $eMembershipRequestMarc, $eCustomer, 25.0);
		$this->assertEquals(MembershipRequest::ACCEPTED, MembershipRequestLib::getById($eMembershipRequestAgathe['id'])['status'], 'la demande ordinaire n\'est pas acceptée');

	}

	/** L'AMAP est au maximum de ses places : le retour en prend une de plus, que le panneau annonce. */
	public function testThePanelsAnnounceTheReturn(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: [], amount: 25.0);

		$this->former($eStructure, 'marc');
		$this->createCustomer($eStructure, 'Basile', $this->email('basile'));

		$eMembershipRequestMarc = $this->request($eStructure, 'marc');
		$eMembershipRequestBasile = $this->request($eStructure, 'basile');

		$households = $this->countHouseholds($eStructure);
		$this->configure($eStructure, fields: [], amount: 25.0, capacity: $households);

		$panel = $this->panel($eMembershipRequestMarc);

		$this->assertTrue(str_contains($panel, s("{name} fera de nouveau partie de l'AMAP, avec sa fiche d'ancien adhérent.", ['name' => '<b>Marc zzTest D3</b>'])), 'le panneau tait que la personne revient dans l\'AMAP');
		$this->assertTrue(str_contains($panel, (string)($households + 1)), 'le panneau ne compte pas l\'adhérent qui revient');

		$panel = $this->panel($eMembershipRequestBasile);

		$this->assertTrue(str_contains($panel, '<b>Basile zzTest D3</b> adhérera'), 'témoin : le panneau d\'un adhérent présent ne dit plus ce qu\'il fait');
		$this->assertFalse(str_contains($panel, 'redeviendra'), 'le panneau annonce le retour d\'une personne qui n\'est pas sortie');

		$panel = $this->panelCollection([$eMembershipRequestMarc, $eMembershipRequestBasile]);

		$this->assertEquals(1, substr_count($panel, s("Sa fiche d'ancien adhérent sera reprise.")), 'le lot ne dit pas quelle personne revient dans l\'AMAP');
		$this->assertEquals(1, substr_count($panel, '<b>Basile zzTest D3</b> adhérera'), 'le lot fait entrer un adhérent déjà présent');

	}

	/**
	 * La demande de Zoé, sans tarif, passait quand le panneau s'est construit, son adhésion courant encore :
	 * c'est `accept()` qui la refuse, une fois celle d'Agathe acceptée.
	 */
	public function testARefusalInTheMiddleOfTheBatchNamesTheRequest(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure, fields: []);
		$eMembershipRequestZoe = $this->request($eStructure, 'zoe', ['firstName' => '<i>Zoé</i>']);

		$this->configure($eStructure, fields: [], amount: 25.0);
		$eMembershipRequestAgathe = $this->request($eStructure, 'agathe');
		$eMembershipRequestCamille = $this->request($eStructure, 'camille');

		$c = MembershipRequestLib::getByIds([$eMembershipRequestAgathe['id'], $eMembershipRequestZoe['id'], $eMembershipRequestCamille['id']]);
		MembershipRequestLib::prepareCollection($c, ConfigurationLib::readByStructure($eStructure));

		// L'ordre d'arrivée met Zoé en tête, et c'est au milieu que le lot doit s'arrêter ici.
		$cMembershipRequest = new \Collection([
			$c->find(fn(MembershipRequest $e) => $e->is($eMembershipRequestAgathe))->first(),
			$c->find(fn(MembershipRequest $e) => $e->is($eMembershipRequestZoe))->first(),
			$c->find(fn(MembershipRequest $e) => $e->is($eMembershipRequestCamille))->first()
		]);

		$fails = [];

		try {
			MembershipRequestLib::acceptCollection($cMembershipRequest, [$eMembershipRequestAgathe['id'] => 25.0, $eMembershipRequestCamille['id'] => 25.0], []);
		} catch(\FailAction $action) {
			$fails = array_column($action->getFailWatch()->format(), 1, 0);
		}

		$this->assertEquals(['MembershipRequest::priceName.check', 'MembershipRequest::accept.stopped'], array_keys($fails), 'le lot arrêté ne dit pas sur quelle demande');
		$this->assertTrue(str_contains($fails['MembershipRequest::accept.stopped'] ?? '', encode('<i>Zoé</i> zzTest D3')), 'le refus ne nomme pas la demande qui arrête le lot');
		$this->assertTrue(str_contains($fails['MembershipRequest::accept.stopped'] ?? '', s("La demande reçue avant est acceptée. Rechargez la page pour répondre aux autres.")), 'le refus tait la demande déjà acceptée');

		$this->assertEquals(
			[MembershipRequest::ACCEPTED, MembershipRequest::WAITING, MembershipRequest::WAITING],
			array_map(fn(MembershipRequest $e) => MembershipRequestLib::getById($e['id'])['status'], [$eMembershipRequestAgathe, $eMembershipRequestZoe, $eMembershipRequestCamille]),
			'le lot arrêté ne garde pas la demande déjà acceptée, ou passe la suivante'
		);

	}

	public function testARequestAnsweredDuringTheBatchIsNamedOnce(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure, fields: []);
		$eMembershipRequest = $this->request($eStructure, 'agathe');

		// Deux lectures de la même demande : quand la seconde vient, la première a répondu, comme un autre membre du bureau
		$cMembershipRequest = new \Collection([
			MembershipRequestLib::getByIds([$eMembershipRequest['id']])->first(),
			MembershipRequestLib::getByIds([$eMembershipRequest['id']])->first()
		]);
		MembershipRequestLib::prepareCollection($cMembershipRequest, ConfigurationLib::readByStructure($eStructure));

		$fails = [];

		try {
			MembershipRequestLib::acceptCollection($cMembershipRequest, [], []);
		} catch(\FailAction $action) {
			$fails = array_column($action->getFailWatch()->get(), 1);
		}

		$this->assertEquals(['MembershipRequest::status.answered'], $fails, 'le lot dit non acceptée une demande qu\'un autre vient d\'accepter');
		$this->assertEquals(MembershipRequest::ACCEPTED, MembershipRequestLib::getById($eMembershipRequest['id'])['status'], 'témoin : la demande n\'est pas acceptée');

	}

	/** Une fiche saisie par le bureau, puis sortie de l'AMAP par sa page. */
	private function former(\structure\Structure $eStructure, string $name): \selling\Customer {

		$eCustomer = $this->createCustomer($eStructure, ucfirst($name), $this->email($name));

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/customer:doRetire', ['id' => $eCustomer['id'], 'notify' => 0, 'origin' => '']), 'témoin : le bureau ne sort pas la personne de l\'AMAP');
		$this->assertEquals(\selling\Customer::INACTIVE, $this->customerRead($eStructure, $eCustomer)['status'], 'témoin : la fiche n\'est pas retirée');

		return $eCustomer;

	}

	/** La demande est acceptée sur la fiche d'origine, réintégrée, avec une adhésion valide et une seule. */
	private function assertReturned(\structure\Structure $eStructure, MembershipRequest $eMembershipRequest, \selling\Customer $eCustomer, ?float $amount): Membership {

		$eMembershipRequest = MembershipRequestLib::getById($eMembershipRequest['id']);

		$this->assertEquals(MembershipRequest::ACCEPTED, $eMembershipRequest['status'], 'la demande n\'est pas acceptée');
		$this->assertTrue($eMembershipRequest['customer']->is($eCustomer), 'la demande acceptée quitte la fiche de l\'ancien adhérent');
		$this->assertEquals(\selling\Customer::ACTIVE, $this->customerRead($eStructure, $eCustomer)['status'], 'l\'ancien adhérent reste sorti de l\'AMAP');
		$this->assertEquals(1, \selling\Customer::model()->whereStructure($eStructure)->whereEmail($eMembershipRequest['email'])->count(), 'une seconde fiche est créée');

		$cMembership = MembershipLib::getByCustomer($eCustomer)->find(fn(Membership $eMembership) => $eMembership['status'] === Membership::VALID);

		$this->assertEquals(1, $cMembership->count(), 'l\'ancien adhérent n\'a pas son adhésion, ou en a deux');

		$eMembership = $cMembership->first();

		$this->assertEquals($amount, $eMembership['amount'], 'l\'adhésion ne porte pas la cotisation annoncée');

		return $eMembership;

	}

	/** L'invitation qui attend sur la fiche, à cette adresse. */
	private function assertInvited(\structure\Structure $eStructure, \selling\Customer $eCustomer, string $email): \structure\Invite {

		$eInvite = $this->inStructure($eStructure, fn() => \selling\CustomerInviteLib::getByCustomer(\selling\CustomerLib::getById($eCustomer['id'])));

		$this->assertTrue($eInvite->notEmpty() and $eInvite['email'] === $email, 'la fiche sans compte n\'a pas d\'invitation à cette adresse');

		return $eInvite;

	}

	/** Les objets des e-mails enregistrés pour cette adresse pendant le geste, sans qu'aucun parte chez le fournisseur. */
	private function subjectsOf(string $email, \Closure $gesture): array {

		$this->expectRefusedMail();

		$last = (int)\mail\Email::model()->select(['id' => new \Sql('MAX(id)', 'int')])->get()['id'];
		$devSendOnly = \mail\MailSetting::$devSendOnly;

		\mail\MailSetting::$devSendOnly = [$email];
		\util\CurlLib::setLocked(TRUE);

		try {
			$gesture();
		} finally {
			\util\CurlLib::setLocked(FALSE);
			\mail\MailSetting::$devSendOnly = $devSendOnly;
		}

		return array_values(\mail\Email::model()
			->select(['subject'])
			->where('id', '>', $last)
			->whereTo($email)
			->getCollection()
			->getColumn('subject'));

	}

	private function customerRead(\structure\Structure $eStructure, \selling\Customer $eCustomer): \selling\Customer {
		return $this->inStructure($eStructure, fn() => \selling\CustomerLib::getById($eCustomer['id']));
	}

	/** Une demande déposée et confirmée au nom de `$name`, sous l'adresse que `former()` donne à sa fiche. */
	private function request(\structure\Structure $eStructure, string $name, array $fields = []): MembershipRequest {

		$eMembershipRequest = $this->receive($eStructure, $fields + ['firstName' => ucfirst($name), 'email' => $this->email($name)]);

		\user\ConnectionLib::setOnline($this->getUser(self::USER));

		return $eMembershipRequest;

	}

	private function email(string $name): string {
		return 'zztest.retour-'.$name.'@example.org';
	}

	private function panel(MembershipRequest $eMembershipRequest): string {

		$data = $this->read('amap/membershipRequest:accept', ['id' => $eMembershipRequest['id']]);

		return new MembershipRequestUi()->accept($data->e, $data->e['eConfiguration'], $data->households, $data->counts[MembershipRequest::WAITING], $data->cContractFull, $data->e['cSubscriptionInvitation'])->body;

	}

	private function panelCollection(array $membershipRequests): string {

		$data = $this->read('amap/membershipRequest:acceptCollection', ['ids' => array_map(fn(MembershipRequest $eMembershipRequest) => $eMembershipRequest['id'], $membershipRequests)]);

		return new MembershipRequestUi()->acceptCollection($data->c, $data->cMembershipRequest, $data->cMembershipRequest->first()['eConfiguration'], $data->households, $data->counts[MembershipRequest::WAITING])->body;

	}

	/** Ce que la page d'un panneau prépare pour lui. */
	private function read(string $route, array $input): \stdClass {
		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($this->executePageAction($route, $input, 'GET'));
	}

}
?>
