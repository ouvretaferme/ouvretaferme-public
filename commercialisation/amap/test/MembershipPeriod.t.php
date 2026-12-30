<?php
namespace amap;

/**
 * La période d'une adhésion neuve : elle commence le premier jour que rien ne couvre, et finit au plus
 * tard la veille de l'adhésion suivante.
 *
 * Bogues tenus :
 * 1. un ancien adhérent qui revient avec une adhésion à venir déjà réglée adhère pour l'année d'après, et
 *    rien ne le couvre jusque-là ;
 * 2. à une date fixe, l'adhésion neuve court par-dessus celle qui suit ;
 * 3. « Renouveler » propose l'année d'après à un adhérent présent dont deux adhésions laissent un trou ;
 * 4. la signature d'une souscription renouvelle hors de la période qui contient sa première distribution ;
 * 5. la fenêtre du bureau tait la période que l'acceptation enregistre, ou en dit une autre ;
 * 6. une adhésion enregistrée pendant que la fenêtre est ouverte déplace la période, et l'acceptation
 *    engage la cotisation entière sur des jours que le bureau n'a pas lus ;
 * 7. un adhérent dont l'adhésion suivante laisse un trou n'est pas relancé, ou l'e-mail lui dit la fin
 *    de l'adhésion la plus lointaine ;
 * 8. un ancien adhérent dont l'adhésion court encore revient avec une année de plus, au bout de celles
 *    qu'il doit déjà.
 *
 * Lancement : dev/test package=amap file=MembershipPeriod
 */
class MembershipPeriodTest extends MembershipDueFixtureTest {

	public function testAReturningMemberIsCoveredBeforeThePaidYear(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], ['check']);
		$eMembership = $this->adhere($eStructure, 'Marc', 'Foyer', $this->shift('-30 days'), $this->shift('+300 days'));
		$eMembershipNext = $this->adhereAgain($eStructure, $eMembership, 'Foyer', $this->shift('+301 days'), $this->shift('+665 days'));

		$this->pay($eMembershipNext);

		$eCustomer = $eMembership['customer'];

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/customer:doRetire', ['id' => $eCustomer['id'], 'notify' => 0]), 'témoin : la sortie est refusée');
		$this->assertEquals(Membership::VALID, $this->last($eCustomer)['status'], 'témoin : l\'adhésion déjà réglée ne survit pas à la sortie');

		$startAt = $this->shift('+10 days');
		$endAt = $this->shift('+300 days');

		$this->setClock($startAt.' 08:00:00');

		$eMembershipRequest = $this->ask($eStructure, $eCustomer);
		$panel = $this->panel($eMembershipRequest);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id'], 'amount' => '15']), 'le bureau n\'accepte pas la demande');

		$eMembershipReturn = $this->last($eCustomer);

		$this->assertEquals([$startAt, $endAt], [$eMembershipReturn['startAt'], $eMembershipReturn['endAt']], 'l\'ancien adhérent n\'est pas couvert dès son retour, ou jusque sur l\'année déjà réglée');
		$this->assertTrue(str_contains($panel, $this->numeric($startAt)), 'la fenêtre ne dit pas quand commence l\'adhésion enregistrée');
		$this->assertTrue(str_contains($panel, $this->numeric($endAt)), 'la fenêtre ne dit pas quand finit l\'adhésion enregistrée');

	}

	public function testAReturningMemberKeepsTheMembershipStillRunning(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], ['check']);
		$eMembership = $this->adhere($eStructure, 'Marc', 'Foyer', $this->shift('-30 days'), $this->shift('+300 days'));
		$eMembershipNext = $this->adhereAgain($eStructure, $eMembership, 'Foyer', $this->shift('+301 days'), $this->shift('+665 days'));
		$eCustomer = $eMembership['customer'];

		// Un ancien adhérent d'avant le 23/12/2026, dont la sortie laissait courir l'adhésion. Écrit en direct :
		// la sortie du produit l'arrête le jour même.
		$this->inStructure($eStructure, fn() => \selling\Customer::model()->update($eCustomer, ['status' => \selling\Customer::INACTIVE]));

		$eMembershipRequest = $this->ask($eStructure, $eCustomer);
		$panel = $this->panel($eMembershipRequest);

		$this->assertTrue(str_contains($panel, $this->numeric($this->shift('+300 days'))), 'la fenêtre ne dit pas jusqu\'à quand court l\'adhésion reprise');
		$this->assertFalse(str_contains($panel, $this->numeric($this->shift('+666 days'))), 'la fenêtre annonce une année de plus');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id']]), 'le bureau ne peut pas accepter son retour');

		$this->assertTrue($this->last($eCustomer)->is($eMembershipNext), 'le retour a enregistré une année de plus');
		$this->assertTrue(MembershipRequestLib::getById($eMembershipRequest['id'])['membership']->is($eMembership), 'la demande acceptée ne mène pas à l\'adhésion reprise');
		$this->assertEquals(\selling\Customer::ACTIVE, \selling\CustomerLib::getById($eCustomer['id'])['status'], 'l\'ancien adhérent n\'est pas revenu');

	}

	public function testTheRenewalOfAPresentMemberFillsTheGap(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], ['check']);
		$eMembership = $this->adhere($eStructure, 'Marc', 'Foyer', $this->shift('-300 days'), $this->shift('+9 days'));

		$this->adhereAgain($eStructure, $eMembership, 'Foyer', $this->shift('+60 days'), $this->shift('+300 days'));

		$this->assertEquals([$this->shift('+10 days'), $this->shift('+59 days')], $this->proposed($eStructure, $eMembership['customer']), '« Enregistrer une adhésion » ne propose pas le trou entre les deux adhésions');
		$this->assertEquals([$this->shift('+10 days'), $this->shift('+59 days')], $this->renewal($eStructure, $eMembership['customer'], \Clock::date()), 'le renouvellement ne propose pas le trou entre les deux adhésions');

		// Une première distribution après l'adhésion suivante : le renouvellement la couvre.
		$this->assertEquals([$this->shift('+301 days'), date('Y-m-d', strtotime($this->shift('+301 days').' + 1 year - 1 day'))], $this->renewal($eStructure, $eMembership['customer'], $this->shift('+310 days')), 'le renouvellement ne couvre pas la première distribution');

	}

	public function testAFixedDateStopsBeforeTheNextMembership(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], ['check'], Configuration::FIXED_DATE, $this->shift('+100 days'));
		$eMembership = $this->adhere($eStructure, 'Marc', 'Foyer', $this->shift('-300 days'), $this->shift('+9 days'));

		$this->assertEquals([$this->shift('+10 days'), $this->shift('+100 days')], $this->proposed($eStructure, $eMembership['customer']), 'témoin : sans adhésion suivante, la fin n\'est pas la date fixe');

		$this->adhereAgain($eStructure, $eMembership, 'Foyer', $this->shift('+60 days'), $this->shift('+300 days'));

		$this->assertEquals([$this->shift('+10 days'), $this->shift('+59 days')], $this->proposed($eStructure, $eMembership['customer']), 'l\'adhésion à date fixe court sur la suivante');

	}

	public function testAPeriodChangedSinceThePanelIsRefused(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], ['check']);
		$eMembership = $this->adhere($eStructure, 'Marc', 'Foyer', $this->shift('-30 days'), $this->shift('+300 days'));
		$eCustomer = $eMembership['customer'];

		$eMembershipRequest = $this->ask($eStructure, $eCustomer);

		$single = $this->periodPosted($this->panel($eMembershipRequest));
		$several = $this->periodPosted($this->panelCollection($eMembershipRequest));

		$this->assertTrue($single !== NULL and $single === $several, 'témoin : une fenêtre ne renvoie pas la période qu\'elle annonce');

		$eMembershipNext = $this->adhereAgain($eStructure, $eMembership, 'Foyer', $this->shift('+301 days'), $this->shift('+665 days'));

		$this->assertEquals(
			[\FailAction::class, 'MembershipRequest::period.changed'],
			$this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id'], 'amount' => '15', 'period' => $single]),
			'le bureau accepte une autre période que celle qu\'il a lue'
		);

		$this->assertEquals(
			[\FailAction::class, 'MembershipRequest::period.changed'],
			$this->executePage('amap/membershipRequest:doAcceptCollection', ['ids' => [$eMembershipRequest['id']], 'amounts' => [$eMembershipRequest['id'] => '15'], 'periods' => [$eMembershipRequest['id'] => $several]]),
			'l\'acceptation en lot accepte une autre période que celle que le bureau a lue'
		);

		$this->assertTrue($this->last($eCustomer)->is($eMembershipNext), 'une acceptation refusée a enregistré une adhésion');
		$this->assertEquals(MembershipRequest::WAITING, MembershipRequestLib::getById($eMembershipRequest['id'])['status'], 'une acceptation refusée a répondu à la demande');

		$period = $this->periodPosted($this->panel($eMembershipRequest));

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id'], 'amount' => '15', 'period' => $period]), 'la fenêtre rouverte ne s\'accepte pas');

		$eMembershipAccepted = $this->last($eCustomer);

		$this->assertEquals($period, $eMembershipAccepted['startAt'].' '.$eMembershipAccepted['endAt'], 'la fenêtre rouverte n\'annonce pas la période enregistrée');
		$this->assertEquals($this->shift('+666 days'), $eMembershipAccepted['startAt'], 'la nouvelle période ne suit pas l\'adhésion enregistrée entre-temps');

	}

	public function testTheReminderBeforeAGapSaysTheRunningEnd(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], ['check']);
		$eMembership = $this->adhere($eStructure, 'Marc', 'Foyer', $this->shift('-300 days'), $this->shift('+9 days'));

		$this->adhereAgain($eStructure, $eMembership, 'Foyer', $this->shift('+60 days'), $this->shift('+300 days'));

		// La relance ne vise qu'une adhésion saisie avant l'ouverture de sa fenêtre, que le décor saisit aujourd'hui.
		Membership::model()->update($eMembership, ['createdAt' => $this->shift('-300 days').' 10:00:00']);

		$eConfiguration = ConfigurationLib::readByStructure($eStructure);
		$eConfiguration['amap'] = $eStructure;

		$cMembership = MembershipLib::getRemindable($eConfiguration);

		$this->assertEquals([$eMembership['id']], array_values($cMembership->getIds()), 'un adhérent que rien ne couvre après son adhésion n\'est pas relancé');

		$eMembershipRemind = $cMembership->first();
		$eMembershipRemind['eConfiguration'] = $eConfiguration;

		$mail = implode(' ', MembershipUi::getRenewMail($eMembershipRemind, new \mail\Customize()));

		$this->assertTrue(str_contains($mail, $this->numeric($this->shift('+9 days'))), 'l\'e-mail ne dit pas la fin de l\'adhésion en cours');
		$this->assertFalse(str_contains($mail, $this->numeric($this->shift('+300 days'))), 'l\'e-mail dit la fin de l\'adhésion plus lointaine');

	}

	/** La période que « Enregistrer une adhésion » propose au bureau. */
	private function proposed(\structure\Structure $eStructure, \selling\Customer $eCustomer): array {

		$eMembership = MembershipLib::getNew($eStructure, $eCustomer);

		MembershipLib::fillDefaults($eMembership);

		return [$eMembership['startAt'], $eMembership['endAt']];

	}

	/** La période du renouvellement qui doit couvrir `$date`. */
	private function renewal(\structure\Structure $eStructure, \selling\Customer $eCustomer, string $date): array {

		$eMembership = MembershipLib::getNewRenewal($eStructure, $eCustomer, $date);

		return [$eMembership['startAt'], $eMembership['endAt']];

	}

	/** La demande d'un ancien adhérent, déposée à l'adresse de sa fiche et confirmée par son e-mail. */
	private function ask(\structure\Structure $eStructure, \selling\Customer $eCustomer): MembershipRequest {

		// L'adresse de la fiche, que `adhere()` crée sans. Écrite en direct : le test ne juge pas le formulaire de la fiche.
		$this->inStructure($eStructure, fn() => \selling\Customer::model()->update($eCustomer, ['email' => 'zzmarc-periode@example.org']));

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->pathCreate(), $this->input([
			'firstName' => 'Marc',
			'email' => 'zzmarc-periode@example.org',
			'method' => (string)\payment\MethodLib::getByFqn($eStructure, 'check')['id']
		])), 'témoin : la demande est refusée');

		$this->confirm($this->lastRequest($eStructure));

		$eMembershipRequest = $this->lastRequest($eStructure);

		$this->assertTrue($eMembershipRequest['customer']->is($eCustomer), 'témoin : la demande n\'est pas rattachée à la fiche de l\'ancien adhérent');

		return $eMembershipRequest;

	}

	/** La fenêtre où le bureau accepte la demande. */
	private function panel(MembershipRequest $eMembershipRequest): string {

		$data = new \stdClass();
		$this->executePageAction('amap/membershipRequest:accept', ['id' => $eMembershipRequest['id']], 'GET', $data);

		return new MembershipRequestUi()->accept($data->e, $data->e['eConfiguration'], $data->households, $data->counts[MembershipRequest::WAITING], $data->cContractFull, $data->e['cSubscriptionInvitation'])->body;

	}

	/** La même demande, acceptée depuis une sélection. */
	private function panelCollection(MembershipRequest $eMembershipRequest): string {

		$data = new \stdClass();
		$this->executePageAction('amap/membershipRequest:acceptCollection', ['ids' => [$eMembershipRequest['id']]], 'GET', $data);
		$panel = $this->getView('amap/membershipRequest', 'acceptCollection');

		return new \ReflectionProperty(\View::class, 'callback')->getValue($panel)->call($panel, $data, new \PanelTemplate())->body;

	}

	/** La période que la fenêtre renverra avec l'acceptation, NULL quand elle n'en porte aucune. */
	private function periodPosted(string $panel): ?string {
		return preg_match('/name="period(?:s\[\d+\])?"[^>]*value="([^"]+)"/', $panel, $match) === 1 ? $match[1] : NULL;
	}

	private function last(\selling\Customer $eCustomer): Membership {

		return Membership::model()
			->select(Membership::getSelection())
			->whereCustomer($eCustomer)
			->sort(['id' => SORT_DESC])
			->get();

	}

	private function numeric(string $date): string {
		return \util\DateUi::numeric($date, \util\DateUi::DATE);
	}

}
