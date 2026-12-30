<?php
namespace amap;

/**
 * La demande d'adhésion de quelqu'un que l'AMAP connait déjà : un adhérent présent qui renouvelle, ou un ancien
 * adhérent dont l'adhésion court encore.
 *
 * Bogues tenus :
 * 1. le formulaire annonce à un ancien adhérent encore couvert une cotisation qui ne sera pas due, et la demande en
 *    porte le montant ;
 * 2. si son adhésion finit avant la réponse du bureau, la demande sans montant fait entrer sans cotisation ;
 * 3. son espace dit qu'il ne fait plus partie de l'AMAP, sans un mot de la demande qu'il vient d'envoyer ;
 * 4. la fenêtre d'acceptation fait « entrer » un adhérent présent, seul ou en lot ;
 * 5. la file compare une demande à la fiche de la même personne.
 *
 * Lancement : dev/test package=amap file=MembershipRequestKept
 */
class MembershipRequestKeptTest extends MembershipDueFixtureTest {

	public function testAFormerMemberStillCoveredHasNothingToPay(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructure, $eCustomer, $endAt] = $this->formerScene();

		$form = $this->form($eStructure);

		$this->assertTrue(str_contains($form, 'Votre adhésion court jusqu\'au '.$this->numeric($endAt).'. Vous n\'avez pas de nouvelle cotisation à régler.'), 'le formulaire dit jusqu\'à quand il est couvert, et que rien n\'est à régler');
		$this->assertEquals([FALSE, FALSE], [str_contains($form, '15,00'), str_contains($form, 'Moyen de règlement')], 'ni tarif ni moyen');

		$eMembershipRequest = $this->send($eStructure);

		$this->assertTrue($eMembershipRequest['customer']->is($eCustomer), 'témoin : la demande est celle de sa fiche');
		$this->assertEquals([NULL, NULL], [$eMembershipRequest['amount'], $eMembershipRequest['priceName']], 'la demande part sans montant');

		// La même personne avait demandé avant, au tarif : la demande qu'elle renvoie perd sa cotisation
		$this->inStructure($eStructure, fn() => MembershipRequest::model()->update($eMembershipRequest, [
			'amount' => 15.0, 'priceName' => 'Foyer', 'method' => \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK)
		]));

		$eMembershipRequestAgain = $this->send($eStructure, ['waiting' => (string)$eMembershipRequest['id']]);

		$this->assertTrue($eMembershipRequestAgain->is($eMembershipRequest), 'témoin : le formulaire repassé modifie la même demande');
		$this->assertEquals([NULL, NULL], [$eMembershipRequestAgain['amount'], $eMembershipRequestAgain['priceName']], 'la demande modifiée garde un montant que le formulaire dit non dû');

		// Le bureau répond après la fin de l'adhésion : il choisit alors le tarif, comme pour toute demande sans cotisation
		$this->setClock(date('Y-m-d', strtotime($endAt.' + 2 days')).' 08:00:00');
		\user\ConnectionLib::setOnline($this->getUser(self::USER));

		$panel = $this->panel($eMembershipRequest);

		$this->assertTrue(str_contains($panel, 'Sa cotisation sera celle du tarif choisi.'), 'le bureau choisit le tarif une fois l\'adhésion finie');

	}

	public function testAVisitorAndAPresentMemberStillReadThePrice(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructure, $eCustomer] = $this->formerScene();

		\user\ConnectionLib::setOnline(new \user\User());

		$this->assertTrue(str_contains($this->read($this->renderRoute('amap/'.$eStructure['id'].'/adherer')), '15,00'), 'un visiteur lit le tarif');

		$this->inStructure($eStructure, fn() => \selling\Customer::model()->update($eCustomer, ['status' => \selling\Customer::ACTIVE]));

		$form = $this->form($eStructure);

		$this->assertTrue(str_contains($form, '15,00'), 'un adhérent présent renouvelle, au tarif');
		$this->assertFalse(str_contains($form, 'nouvelle cotisation à régler'), 'et ne lit pas qu\'il n\'a rien à régler');

	}

	public function testTheSpaceOfAFormerMemberSaysTheRequestIsWaiting(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructure] = $this->formerScene();

		$before = $this->space($eStructure);

		$this->assertTrue(str_contains($before, 'Vous ne faites plus partie de cette AMAP'), 'témoin : il lit son départ');
		$this->assertFalse(str_contains($before, 'demande d\'adhésion du'), 'témoin : sans demande, il n\'en lit aucune');

		$this->send($eStructure);

		$after = $this->space($eStructure);

		$this->assertTrue(str_contains($after, 'Le bureau n\'a pas encore répondu à votre demande d\'adhésion du '.$this->numeric(\Clock::date())), 'sa demande se lit, avec sa date');
		$this->assertTrue(str_contains($after, 'Modifier ma demande'), 'et se modifie');
		$this->assertTrue(str_contains($after, 'Écrire au bureau'), 'il garde l\'adresse du bureau');

		$this->configure($eStructure, features: []);

		$closed = $this->space($eStructure);

		$this->assertTrue(str_contains($closed, 'Le bureau n\'a pas encore répondu'), 'témoin : le formulaire fermé, sa demande attend toujours');
		$this->assertFalse(str_contains($closed, 'Modifier ma demande'), 'le formulaire fermé n\'est plus proposé');

	}

	public function testAPresentMemberRenewsInsteadOfEntering(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructure, $eCustomer] = $this->formerScene();

		$this->inStructure($eStructure, fn() => \selling\Customer::model()->update($eCustomer, ['status' => \selling\Customer::ACTIVE]));

		$eMembershipRequest = $this->send($eStructure, ['method' => (string)\payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK)['id']]);

		\user\ConnectionLib::setOnline($this->getUser(self::USER));

		$panel = $this->read($this->panel($eMembershipRequest));

		$this->assertTrue(str_contains($panel, 'Renouveler l\'adhésion'), 'la fenêtre renouvelle');
		$this->assertTrue(str_contains($panel, 'Marc zzTest renouvellera son adhésion au tarif « Foyer ».'), 'au tarif de la demande');
		$this->assertEquals([FALSE, FALSE], [str_contains($panel, 'Faire entrer'), str_contains($panel, 'a déjà une fiche')], 'et ne fait entrer personne');

		$eMembershipRequestNew = $this->receive($eStructure, [
			'firstName' => 'Zoé', 'lastName' => 'zzNeuve', 'email' => 'zzzoe-garde@example.org',
			'method' => (string)\payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK)['id']
		]);

		\user\ConnectionLib::setOnline($this->getUser(self::USER));

		$panelMixed = $this->read($this->panelCollection([$eMembershipRequest, $eMembershipRequestNew]));

		$this->assertTrue(str_contains($panelMixed, 'Accepter 2 demandes'), 'le lot qui porte un renouvellement accepte des demandes');
		$this->assertTrue(str_contains($panelMixed, 'Marc zzTest renouvellera son adhésion au tarif « Foyer ». Sa cotisation de 15,00 € est à encaisser par chèque.'), 'Marc renouvelle');
		$this->assertTrue(str_contains($panelMixed, 'Zoé zzNeuve deviendra adhérent au tarif « Foyer ».'), 'Zoé entre');
		$this->assertFalse(str_contains($panelMixed, 'Sa fiche existe déjà'), 'la fiche de Marc ne se dit plus');
		$this->assertTrue(str_contains($panelMixed, 'Les 2 cotisations sont à encaisser, 30,00 € en tout.'), 'les deux cotisations s\'additionnent');

		// Sur deux demandes acceptées ensemble, une seule paie : son montant se lit sur sa ligne
		$this->inStructure($eStructure, fn() => MembershipRequest::model()->update($eMembershipRequestNew, ['amount' => 0.0]));

		$this->assertFalse(str_contains($this->read($this->panelCollection([$eMembershipRequest, $eMembershipRequestNew])), 'en tout'), 'une seule cotisation ne s\'additionne pas');

		$this->inStructure($eStructure, fn() => MembershipRequest::model()->update($eMembershipRequestNew, ['amount' => 15.0]));

		// Une AMAP qui ouvre ses adhésions en ligne a déjà des adhérents, sans aucune adhésion enregistrée
		$this->inStructure($eStructure, fn() => Membership::model()->whereCustomer($eCustomer)->update(['status' => Membership::CANCELED]));

		$panelFirst = $this->read($this->panel($eMembershipRequest));

		$this->assertTrue(str_contains($panelFirst, 'Enregistrer l\'adhésion'), 'la première adhésion d\'un présent s\'enregistre');
		$this->assertTrue(str_contains($panelFirst, 'Marc zzTest adhérera au tarif « Foyer ».'), 'et il adhère, sans entrer ni renouveler');

		$this->assertTrue(str_contains($this->read($this->panelCollection([$eMembershipRequestNew])), 'Faire entrer Zoé zzNeuve dans l\'AMAP'), 'témoin : une demande neuve fait entrer');

	}

	public function testARequestIsNotComparedToItsOwnSheet(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructure, $eCustomer] = $this->formerScene();

		$method = ['method' => (string)\payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK)['id']];

		// Une première demande acceptée, que la suivante du même Marc retrouve dans la file
		$eMembershipRequestAccepted = $this->send($eStructure);

		\user\ConnectionLib::setOnline($this->getUser(self::USER));
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequestAccepted['id']]), 'témoin : la première demande est acceptée');

		$this->send($eStructure, $method);

		$waiting = $this->waiting($eStructure);

		$this->assertTrue(str_contains($waiting, 'Déjà dans l\'AMAP'), 'la file dit qu\'il est déjà dans l\'AMAP');
		$this->assertFalse(str_contains($waiting, 'Même nom que'), 'sans le comparer à lui-même');

		$this->inStructure($eStructure, fn() => \selling\Customer::model()->update($eCustomer, ['status' => \selling\Customer::INACTIVE]));

		$this->assertTrue(str_contains($this->waiting($eStructure), 'Ancien adhérent'), 'ou qu\'il est un ancien adhérent');

		// Un homonyme, sous une autre adresse, reste comparé
		$this->receive($eStructure, ['firstName' => 'Marc', 'lastName' => 'zzTest', 'email' => 'zzmarc-homonyme@example.org'] + $method);

		$this->assertTrue(str_contains($this->waiting($eStructure), 'Même nom que'), 'témoin : un homonyme est toujours signalé');

	}

	/**
	 * Marc a quitté l'AMAP, son adhésion court encore, et son compte porte l'adresse de sa fiche.
	 */
	private function formerScene(): array {

		$eStructure = $this->settle(['Foyer' => 15.0], [\payment\MethodLib::CHECK]);

		$endAt = $this->shift('+ 200 days');
		$eCustomer = $this->adhere($eStructure, 'Marc', 'Foyer', $this->shift('- 30 days'), $endAt)['customer'];

		$eUser = $this->getUser($this->userEmployee);

		// Un ancien adhérent d'avant le 23/12/2026, dont la sortie laissait courir l'adhésion. Écrit en direct : la
		// sortie du produit l'arrête le jour même.
		$this->inStructure($eStructure, fn() => \selling\Customer::model()->update($eCustomer, [
			'user' => $eUser,
			'email' => $eUser['email'],
			'status' => \selling\Customer::INACTIVE
		]));

		$this->forgetSeed();

		return [$eStructure, $eCustomer, $endAt];

	}

	private function form(\structure\Structure $eStructure): string {

		\user\ConnectionLib::setOnline($this->getUser($this->userEmployee));
		$this->forgetSeed();

		return $this->read($this->renderRoute('amap/'.$eStructure['id'].'/adherer'));

	}

	/** La demande que Marc envoie depuis son compte, confirmée. */
	private function send(\structure\Structure $eStructure, array $fields = []): MembershipRequest {

		$eUser = $this->getUser($this->userEmployee);

		\user\ConnectionLib::setOnline($eUser);
		$this->forgetSeed();

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->pathCreate(), $this->input([
			'firstName' => 'Marc',
			'lastName' => 'zzTest',
			'email' => $eUser['email']
		] + $fields)), 'témoin : la demande est refusée');

		$eMembershipRequest = $this->lastRequest($eStructure);

		if($eMembershipRequest['confirmedAt'] === NULL) {
			$this->confirm($eMembershipRequest);
			$eMembershipRequest = $this->lastRequest($eStructure);
		}

		return $eMembershipRequest;

	}

	private function space(\structure\Structure $eStructure): string {

		\user\ConnectionLib::setOnline($this->getUser($this->userEmployee));
		$this->forgetSeed();

		return $this->read($this->renderRoute('amap/'.$eStructure['id']));

	}

	private function waiting(\structure\Structure $eStructure): string {

		\user\ConnectionLib::setOnline($this->getUser(self::USER));
		$this->forgetSeed();

		return $this->read($this->renderRoute('ferme/'.$eStructure['id'].'/demandes'));

	}

	private function panel(MembershipRequest $eMembershipRequest): string {

		$data = new \stdClass();
		$this->executePageAction('amap/membershipRequest:accept', ['id' => $eMembershipRequest['id']], 'GET', $data);

		return new MembershipRequestUi()->accept($data->e, $data->e['eConfiguration'], $data->households, $data->counts[MembershipRequest::WAITING], $data->cContractFull, $data->e['cSubscriptionInvitation'])->body;

	}

	private function panelCollection(array $membershipRequests): string {

		$data = new \stdClass();
		$this->executePageAction('amap/membershipRequest:acceptCollection', ['ids' => array_map(fn(MembershipRequest $eMembershipRequest) => $eMembershipRequest['id'], $membershipRequests)], 'GET', $data);

		// Une sélection d'une seule demande ouvre son propre panneau
		$panel = $this->getView('amap/membershipRequest', count($membershipRequests) === 1 ? 'accept' : 'acceptCollection');

		return new \ReflectionProperty(\View::class, 'callback')->getValue($panel)->call($panel, $data, new \PanelTemplate())->body;

	}

	private function read(string $html): string {
		return trim(preg_replace('/[\s\x{A0}]+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES)));
	}

	private function numeric(string $date): string {
		return \util\DateUi::numeric($date, \util\DateUi::DATE);
	}

}
