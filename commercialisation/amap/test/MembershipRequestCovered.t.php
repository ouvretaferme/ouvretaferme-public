<?php
namespace amap;

/**
 * La demande d'adhésion d'un foyer dont le bureau a déjà enregistré l'adhésion, sur la fiche qu'il a
 * saisie à son adresse, que son compte ne porte pas encore.
 *
 * Ce qui s'y prouve :
 * 1. venue d'une invitation à partager, que l'invitée à l'adresse non vérifiée a dû demander,
 *    l'acceptation par le bureau n'écrit pas de seconde adhésion :
 *    la demande reprend celle qui court, la dernière quand deux périodes se suivent, aucun tarif
 *    n'est à choisir, même arrivée sur une file pleine qui ne fige aucun montant, l'onglet des acceptées ne montre aucune cotisation, et l'invitée entre dans le
 *    partage ;
 * 2. la même demande arrivée quand il restait des places porte un montant, que l'acceptation n'écrit
 *    pas : le panneau ne le poste pas et l'acceptation passe ;
 * 3. l'adhésion que le bureau annule pendant que le panneau est ouvert rend la cotisation due, sans
 *    que le panneau l'ait annoncée : l'acceptation est refusée, et le panneau rouvert l'annonce ;
 * 4. venue du formulaire public sans invitation, elle renouvelle l'adhésion au lendemain de son
 *    échéance (CL-74), et l'onglet des acceptées montre la cotisation demandée ;
 * 5. venue d'une invitation reçue après la sortie de l'AMAP, l'invitée paie une nouvelle cotisation,
 *    redevient adhérente avec sa fiche et entre dans le partage ;
 * 6. la même, dont l'adhésion court encore : la carte de l'invitation ne lui demande aucune cotisation,
 *    et sa demande n'en porte aucune.
 *
 * Décor : `SubscriptionFixtureTest`, la souscription d'Agathe reliée au compte salarié du décor ;
 * l'invitée est le compte producteur, qui n'a aucun droit sur l'AMAP.
 *
 * Lancement : dev/test package=amap file=MembershipRequestCovered
 */
class MembershipRequestCoveredTest extends SubscriptionFixtureTest {

	public function testTheInvitationTakesTheRunningMembership(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		// La souscription s'engage avant que le collectif n'exige l'adhésion : la titulaire n'a pas à adhérer pour le décor.
		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe', $this->getUser($this->userEmployee)), $eProduct, $ePoint, $cDistribution);

		$this->requireMembership($eStructureAmap);

		[$eCustomerInvited, $eMembership] = $this->recorded($eStructureAmap, 'Ines', periods: 2);

		// La file pleine à l'arrivée de la demande : la réception ne fige aucun montant
		// (`MembershipRequestLib::isMembershipAsked()`), et seule l'adhésion qui court dit alors
		// qu'aucun tarif n'est à choisir. Sans `build()`, qui jugerait le formulaire des réglages : le
		// décor veut une capacité, pas ce formulaire.
		$eConfiguration = ConfigurationLib::readByStructure($eStructureAmap);
		$eConfiguration['formCapacity'] = \selling\CustomerLib::getCountsByStructure($eStructureAmap)[\selling\Customer::ACTIVE];

		ConfigurationLib::update($eConfiguration, ['formCapacity']);

		$eMembershipRequest = $this->askInvited($eStructureAmap, $eSubscription);

		$this->assertTrue($eMembershipRequest['customer']->is($eCustomerInvited), 'témoin : la demande n\'est pas rattachée à la fiche saisie par le bureau');

		$this->connect(self::USER);

		$eMembershipRequestPanel = $this->viewData('amap/membershipRequest:accept', ['id' => $eMembershipRequest['id']])->e;

		$this->assertEquals(NULL, $eMembershipRequestPanel['amount'], 'témoin : la demande arrivée sur une file pleine porte un montant');
		$this->assertTrue($eMembershipRequestPanel['eConfiguration']->hasMembershipPrice(), 'témoin : le collectif ne déclare aucun tarif');
		$this->assertTrue($eMembershipRequestPanel->isMembershipCovered(), 'le panneau du bureau ne sait pas que l\'adhésion court déjà');
		$this->assertFalse($eMembershipRequestPanel->isPriceChosenOnAccept($eMembershipRequestPanel['eConfiguration']), 'le bureau doit choisir un tarif pour une adhésion qui court déjà');
		$this->assertEquals($eMembership['endAt'], $eMembershipRequestPanel['eMembershipCurrent']['endAt'], 'le panneau du bureau ne montre pas l\'échéance de la dernière période');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id']]), 'le bureau n\'accepte pas la demande');

		$this->assertEquals(2, Membership::model()->whereCustomer($eCustomerInvited)->whereStatus(Membership::VALID)->count(), 'une troisième adhésion s\'écrit derrière les deux périodes que le bureau a saisies');
		$this->assertEquals(
			[MembershipRequest::ACCEPTED, $eMembership['id']],
			[MembershipRequestLib::getById($eMembershipRequest['id'], ['status'])['status'], MembershipRequestLib::getById($eMembershipRequest['id'], ['membership'])['membership']['id']],
			'la demande acceptée ne reprend pas l\'adhésion qui court'
		);
		$this->assertTrue(SubscriptionLib::getById($eSubscription['id'], ['customerSecond'])['customerSecond']->is($eCustomerInvited), 'l\'invitée n\'entre pas dans le partage');
		$this->assertTrue($this->accepted($eStructureAmap, $eMembershipRequest)['membershipReused'], 'l\'onglet des acceptées montre une cotisation que l\'acceptation n\'a pas demandée');

	}

	public function testTheAmountOfACoveredRequestIsNeitherPostedNorWritten(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe', $this->getUser($this->userEmployee)), $eProduct, $ePoint, $cDistribution);

		$this->requireMembership($eStructureAmap);

		[$eCustomerInvited, $eMembership] = $this->recorded($eStructureAmap, 'Ines');

		$eMembershipRequest = $this->askInvited($eStructureAmap, $eSubscription);

		$this->connect(self::USER);

		[$eMembershipRequestPanel, $body] = $this->openPanel($eMembershipRequest);

		$this->assertEquals([25.0, TRUE], [$eMembershipRequestPanel['amount'], $eMembershipRequestPanel->isMembershipCovered()], 'témoin : la demande ne porte pas de montant, ou aucune adhésion ne la couvre');
		$this->assertFalse(str_contains($body, 'name="amount"'), 'le panneau poste un montant qu\'il n\'annonce pas');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id']]), 'le bureau n\'accepte pas la demande');

		$this->assertEquals([$eMembership['id']], Membership::model()->whereCustomer($eCustomerInvited)->whereStatus(Membership::VALID)->getColumn('id'), 'une seconde adhésion s\'écrit au montant de la demande');

	}

	public function testAMembershipCanceledUnderThePanelIsNotAcceptedInSilence(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe', $this->getUser($this->userEmployee)), $eProduct, $ePoint, $cDistribution);

		$this->requireMembership($eStructureAmap);

		[$eCustomerInvited, $eMembership] = $this->recorded($eStructureAmap, 'Ines');

		$eMembershipRequest = $this->askInvited($eStructureAmap, $eSubscription);

		$this->connect(self::USER);

		[, $body] = $this->openPanel($eMembershipRequest);

		$this->assertFalse(str_contains($body, 'name="amount"'), 'témoin : le panneau d\'une demande couverte annonce une cotisation');

		// Le lot lu par la page avant l'annulation, pour que seule la relecture de sa boucle la voie
		$cMembershipRequest = MembershipRequestLib::getByIds([$eMembershipRequest['id']]);
		MembershipRequestLib::prepareCollection($cMembershipRequest, ConfigurationLib::readByStructure($eStructureAmap));

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membership:doDelete', ['id' => $eMembership['id']]), 'témoin : le bureau n\'annule pas l\'adhésion');

		$this->assertEquals([\FailAction::class, 'MembershipRequest::amount.changed'], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id']]), 'la cotisation devenue due s\'écrit sans que le bureau l\'ait lue');

		$fails = [];

		try {
			MembershipRequestLib::acceptCollection($cMembershipRequest, [], []);
		} catch(\FailAction $action) {
			$fails = array_column($action->getFailWatch()->get(), 1);
		}

		$this->assertEquals(['MembershipRequest::amount.changed'], $fails, 'le lot passe la cotisation devenue due, ou nomme deux fois la demande');

		$this->assertEquals(MembershipRequest::WAITING, MembershipRequestLib::getById($eMembershipRequest['id'], ['status'])['status'], 'l\'acceptation refusée a tranché la demande');
		$this->assertEquals(0, Membership::model()->whereCustomer($eCustomerInvited)->whereStatus(Membership::VALID)->count(), 'l\'acceptation refusée a écrit une adhésion');

		[, $body] = $this->openPanel($eMembershipRequest);

		$this->assertTrue(str_contains($body, 'name="amount"'), 'le panneau rouvert n\'annonce pas la cotisation');

	}

	public function testThePublicFormStillRenews(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap] = $this->scene();

		$this->requireMembership($eStructureAmap);

		[$eCustomer, $eMembership] = $this->recorded($eStructureAmap, 'Ines');

		// Sans `build()`, qui jugerait le formulaire posté : `MembershipRequestTest` l'éprouve, ce cas ne
		// veut qu'une demande confirmée du formulaire public, à l'adresse de la fiche.
		$eMembershipRequest = MembershipRequestLib::getNew($eStructureAmap, ConfigurationLib::readByStructure($eStructureAmap));
		$eMembershipRequest->merge([
			'firstName' => 'Ines',
			'lastName' => 'ZZTEST',
			'email' => self::EMAIL_PRODUCER,
			'phone' => '0639980304',
			'priceName' => $eMembershipRequest['eConfiguration']['cMembershipPrice']->first()['name'],
			'method' => new \payment\Method()
		]);
		MembershipRequestLib::create($eMembershipRequest);
		MembershipRequestLib::confirm($eMembershipRequest);

		[$eMembershipRequestPanel, $body] = $this->openPanel($eMembershipRequest);

		$this->assertFalse($eMembershipRequestPanel->isMembershipCovered(), 'une demande sans invitation reprend l\'adhésion au lieu de la renouveler');
		$this->assertTrue(str_contains($body, 'name="amount"'), 'le panneau ne poste pas le montant qu\'il annonce');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id'], 'amount' => (string)$eMembershipRequest['amount']]), 'le bureau n\'accepte pas la demande');

		$this->assertEquals(
			[date('Y-m-d', strtotime($eMembership['endAt'].' + 1 day'))],
			Membership::model()
				->whereCustomer($eCustomer)
				->whereStatus(Membership::VALID)
				->whereId('!=', $eMembership['id'])
				->getColumn('startAt'),
			'la demande du formulaire public ne renouvelle pas l\'adhésion au lendemain de son échéance (CL-74)'
		);

		$this->assertFalse($this->accepted($eStructureAmap, $eMembershipRequest)['membershipReused'], 'l\'onglet des acceptées tait la cotisation que le renouvellement a demandée');

	}

	public function testAFormerMemberReturnsIntoTheSharedContract(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe', $this->getUser($this->userEmployee)), $eProduct, $ePoint, $cDistribution);

		$this->requireMembership($eStructureAmap);

		[$eCustomerInvited] = $this->recorded($eStructureAmap, 'Ines');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/customer:doRetire', ['id' => $eCustomerInvited['id'], 'notify' => 0, 'origin' => '']), 'témoin : le bureau ne sort pas l\'invitée de l\'AMAP');

		// Le lendemain : l'adhésion que la sortie termine court jusqu'au soir.
		$this->setClock(date('Y-m-d', strtotime(\Clock::date().' + 1 day')).' 10:00:00');

		$eMembershipRequest = $this->askInvited($eStructureAmap, $eSubscription);

		$this->assertTrue($eMembershipRequest['customer']->is($eCustomerInvited), 'témoin : la demande n\'est pas rattachée à la fiche de l\'ancienne adhérente');

		$this->connect(self::USER);

		[$eMembershipRequestPanel] = $this->openPanel($eMembershipRequest);

		$this->assertFalse($eMembershipRequestPanel->isMembershipCovered(), 'témoin : l\'adhésion terminée par la sortie court encore');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id'], 'amount' => (string)$eMembershipRequestPanel['amount']]), 'le bureau n\'accepte pas la demande');

		$this->assertEquals(\selling\Customer::ACTIVE, \selling\CustomerLib::getById($eCustomerInvited['id'])['status'], 'l\'ancienne adhérente reste sortie de l\'AMAP');
		$this->assertTrue(SubscriptionLib::getById($eSubscription['id'])['customerSecond']->is($eCustomerInvited), 'l\'ancienne adhérente n\'entre pas dans le contrat à partager');

	}

	public function testAFormerMemberStillCoveredPaysNothingToShare(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe', $this->getUser($this->userEmployee)), $eProduct, $ePoint, $cDistribution);

		$this->requireMembership($eStructureAmap);

		[$eCustomerInvited, $eMembership] = $this->recorded($eStructureAmap, 'Ines');

		// Une ancienne adhérente d'avant le 23/12/2026, dont la sortie laissait courir l'adhésion. Écrit en direct :
		// la sortie du produit l'arrête le jour même.
		$this->inStructure($eStructureAmap, fn() => \selling\Customer::model()->update($eCustomerInvited, ['status' => \selling\Customer::INACTIVE]));

		$eMembershipRequest = $this->askInvited($eStructureAmap, $eSubscription);

		$this->assertTrue($eMembershipRequest['customer']->is($eCustomerInvited), 'témoin : la demande n\'est pas rattachée à la fiche de l\'ancienne adhérente');

		$eMembershipRequestStored = MembershipRequestLib::getById($eMembershipRequest['id']);

		$this->assertEquals([NULL, NULL], [$eMembershipRequestStored['amount'], $eMembershipRequestStored['priceName']], 'la demande de l\'invitée porte une cotisation qu\'elle ne doit pas');

		$eSubscriptionInvitation = SubscriptionInvitationLib::getRunningBySubscription($eSubscription);
		$eSubscriptionInvitation['eConfiguration'] = ConfigurationLib::readByStructure($eStructureAmap);

		$eMembershipRequestCard = SubscriptionInvitationLib::getNewMembershipRequest($eSubscriptionInvitation, $this->getUser($this->userProducer), $eStructureAmap);

		$this->assertTrue(
			str_contains(new MembershipRequestUi()->getMembershipKept($eMembershipRequestCard), \util\DateUi::numeric($eMembership['endAt'], \util\DateUi::DATE)),
			'la carte ne dit pas à l\'invitée jusqu\'à quand court son adhésion'
		);

	}

	/**
	 * La fiche que le bureau saisit à l'adresse du compte producteur, sans compte rattaché, et les
	 * périodes d'adhésion qu'il y enregistre bout à bout, la dernière rendue.
	 */
	private function recorded(\structure\Structure $eStructureAmap, string $firstName, int $periods = 1): array {

		$eCustomer = $this->customer($eStructureAmap, $firstName, email: self::EMAIL_PRODUCER);

		$this->connect(self::USER);

		$startAt = \Clock::date();

		for($period = 0; $period < $periods; $period++) {

			$endAt = date('Y-m-d', strtotime($startAt.' + 1 year - 1 day'));

			$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membership:doCreate', [
				'amap' => $eStructureAmap['id'],
				'customer' => $eCustomer['id'],
				'price' => (string)MembershipPriceLib::getByAmap($eStructureAmap)->first()['id'],
				'amount' => '25',
				'startAt' => $startAt,
				'endAt' => $endAt,
				'method' => ''
			]), 'témoin : le bureau n\'enregistre pas l\'adhésion');

			$startAt = date('Y-m-d', strtotime($endAt.' + 1 day'));

		}

		$eMembership = Membership::model()
			->select(['id', 'endAt'])
			->whereCustomer($eCustomer)
			->sort(['endAt' => SORT_DESC])
			->get();

		return [$eCustomer, $eMembership];

	}

	/** L'invitation du titulaire, puis la demande d'adhésion que l'invitée doit déposer pour y entrer. */
	private function askInvited(\structure\Structure $eStructureAmap, Subscription $eSubscription): MembershipRequest {

		$this->connect($this->userEmployee);

		$this->assertEquals([\RedirectAction::class, NULL], $this->executePage('amap/subscriptionInvitation:doCreate', [
			'subscription' => $eSubscription['id'],
			'email' => self::EMAIL_PRODUCER,
			'pickup' => SubscriptionInvitation::ALTERNATE
		]), 'témoin : l\'invitation du titulaire est refusée');

		// Sans `UserLib`, dont seul le lien signé de l'e-mail vérifie l'adresse : une adresse vérifiée
		// prendrait la fiche à l'acceptation de l'invitation (`SubscriptionInvitationLib::prepareAnswer()`),
		// et seule une adresse non vérifiée fait encore arriver la demande au bureau.
		\user\User::model()->update(new \user\User(['id' => $this->userProducer]), ['verified' => FALSE]);

		$this->connect($this->userProducer);

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage('amap/'.$eStructureAmap['id'].'/partager/:doAsk', [
			'token' => SubscriptionInvitationLib::getRunningBySubscription($eSubscription)['token'],
			'firstName' => 'Ines',
			'lastName' => 'ZZTEST',
			'phone' => '0639980304',
			'price' => (string)MembershipPriceLib::getByAmap($eStructureAmap)->first()['id']
		]), 'témoin : la demande d\'adhésion de l\'invitée est refusée');

		return $this->waitingByEmail($eStructureAmap);

	}

	/**
	 * Le panneau d'acceptation du bureau : la demande que sa page a préparée, et son corps.
	 *
	 * @return array{0: MembershipRequest, 1: string}
	 */
	private function openPanel(MembershipRequest $eMembershipRequest): array {

		$data = $this->viewData('amap/membershipRequest:accept', ['id' => $eMembershipRequest['id']]);

		return [$data->e, new MembershipRequestUi()->accept($data->e, $data->e['eConfiguration'], $data->households, $data->counts[MembershipRequest::WAITING], $data->cContractFull, $data->e['cSubscriptionInvitation'])->body];

	}

	/** La demande telle que l'onglet des acceptées la reçoit de sa page. */
	private function accepted(\structure\Structure $eStructureAmap, MembershipRequest $eMembershipRequest): MembershipRequest {

		return $this->viewData('ferme/'.$eStructureAmap['id'].'/demandes', ['tab' => MembershipRequest::ACCEPTED])->cMembershipRequest->find(fn(MembershipRequest $e) => $e->is($eMembershipRequest))->first();

	}

	private function waitingByEmail(\structure\Structure $eStructureAmap): MembershipRequest {

		return MembershipRequest::model()
			->select(['id', 'customer'])
			->whereAmap($eStructureAmap)
			->whereEmail(self::EMAIL_PRODUCER)
			->whereStatus(MembershipRequest::WAITING)
			->get();

	}

	/**
	 * Sans `build()`, qui ne vérifierait que l'appartenance des valeurs à leurs listes : le décor veut
	 * un état des réglages, pas le formulaire du bureau.
	 */
	private function requireMembership(\structure\Structure $eStructureAmap): void {

		$eConfiguration = ConfigurationLib::readByStructure($eStructureAmap);
		$eConfiguration['features'] = ['membership', 'form'];
		$eConfiguration['membershipPer'] = Configuration::HOUSEHOLD;
		$eConfiguration['formFields'] = [];
		$eConfiguration['charter'] = NULL;

		ConfigurationLib::update($eConfiguration, ['features', 'membershipPer', 'formFields', 'charter']);

		$this->setMembershipPrice($eStructureAmap, 25.0);

	}

}
?>
