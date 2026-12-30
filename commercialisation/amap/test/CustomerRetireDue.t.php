<?php
namespace amap;

require_once __DIR__.'/MembershipDueFixture.t.php';

/**
 * La cotisation d'un adhérent que le bureau sort de l'AMAP. Le départ n'efface pas une dette, et ne laisse
 * pas derrière lui une année que personne n'a payée.
 *
 * Ce que ce test tient :
 * - la cotisation due reste dans « à encaisser », le jour de la sortie et une fois l'adhésion expirée ;
 * - l'onglet « Anciens adhérents » la dit à régler avec ce qui en reste, et « Marquer réglée » la règle ;
 * - la liste dit à part ce que doivent les anciens adhérents, et ni le tableau de bord ni le jeton « Cotisation
 *   à régler » ne les comptent ;
 * - un ancien adhérent qui ne doit rien n'y porte aucun état, le jour de sa sortie compris ;
 * - un adhérent présent dont l'adhésion a expiré sans être réglée ne redevient pas débiteur ;
 * - une adhésion à venir non réglée est supprimée avec sa vente, une réglée ou réglée en partie reste ;
 * - un règlement arrivé après l'ouverture de la fenêtre garde l'adhésion ;
 * - sortir puis revenir ne laisse qu'une adhésion à venir ;
 * - la sortie de plusieurs adhérents suit la même règle ;
 * - la fenêtre dit la cotisation due, et ce que devient l'adhésion à venir ;
 * - la sortie ne redemande que la cotisation de sa dernière adhésion : celle d'une année passée, que l'AMAP ne
 *   demandait plus, renaissait avec le départ, même quand la dernière était réglée ;
 * - « Réintégrer », dans la liste et sur la fiche, dit avant le geste la cotisation que le retour ne redemandera
 *   plus, comme l'acceptation de la demande d'un ancien adhérent : elle quittait « à encaisser » sans un mot.
 *
 * Lancement : dev/test package=amap file=CustomerRetireDue
 */
class CustomerRetireDueTest extends MembershipDueFixtureTest {

	public function testTheFeeStaysDueAfterTheDeparture(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], ['check']);
		$eMembership = $this->adhere($eStructure, 'Marc', 'Foyer', $this->shift('-30 days'), $this->shift('+300 days'), \payment\MethodLib::getByFqn($eStructure, 'check'));

		$this->assertEquals(15.0, $this->listData($eStructure)->membershipAmount, 'témoin : la cotisation de Marc n\'est pas à encaisser');

		$this->retire($eMembership['customer']);

		$this->assertDue($eStructure, $eMembership, 'le jour de la sortie');

		$this->setClock($this->shift('+1 day').' 08:00:00');
		MembershipLib::expireByAmap($eStructure);

		$this->assertEquals(Membership::EXPIRED, $this->readStatus($eMembership), 'témoin : l\'adhésion de Marc n\'a pas expiré');
		$this->assertDue($eStructure, $eMembership, 'une fois l\'adhésion expirée');

		$html = $this->renderRoute('ferme/'.$eStructure['id'].'/adherents?status=inactive');

		$this->assertTrue(str_contains($html, 'data-ajax="/amap/customer:doPayMembershipCollection" post-ids="'.$eMembership['customer']['id'].'"'), 'l\'ancien adhérent n\'a pas « Marquer réglée »');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/customer:doPayMembershipCollection', ['ids' => [$eMembership['customer']['id']]]), 'la cotisation d\'un ancien adhérent ne se règle pas');

		$data = $this->listData($eStructure, ['status' => \selling\Customer::INACTIVE]);

		$this->assertEquals(0.0, $data->membershipAmount, 'une cotisation réglée après la sortie reste à encaisser');
		$this->assertEquals(NULL, $this->findCustomer($data->cCustomer, $eMembership)['membershipPayment'], 'l\'ancien adhérent qui a réglé porte encore un état');

	}

	public function testTheListTellsFormerMembersFromPresentOnes(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0, 'Solidaire' => 7.0], ['check']);
		$eMembership = $this->adhere($eStructure, 'Marc', 'Foyer', $this->shift('-30 days'), $this->shift('+300 days'));
		$eMembershipPresent = $this->adhere($eStructure, 'Lucie', 'Solidaire', $this->shift('-30 days'), $this->shift('+300 days'));

		$this->assertEquals(2, MembershipLib::countDueByAmap($eStructure), 'témoin : les deux cotisations ne sont pas à régler');

		$this->retire($eMembership['customer']);

		$data = $this->listData($eStructure);

		$this->assertEquals([22.0, 15.0], [$data->membershipAmount, $data->membershipAmountRetired], 'la part des anciens adhérents n\'est pas la seule cotisation de Marc');

		// Le tableau de bord et le jeton ne comptent que les adhérents présents, où mène leur lien.
		$dataDue = $this->listData($eStructure, ['membershipDue' => 1]);

		$this->assertEquals(1, MembershipLib::countDueByAmap($eStructure), 'le tableau de bord compte la cotisation d\'un ancien adhérent');
		$this->assertEquals([1, 1], [$dataDue->without['membershipDue'], $dataDue->cCustomer->getFound()], 'le jeton compte ou montre un ancien adhérent');
		$this->assertTrue($this->findCustomer($dataDue->cCustomer, $eMembershipPresent)->notEmpty(), 'le jeton ne montre pas Lucie');

	}

	public function testAFormerMemberWhoOwesNothingHasNoState(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], ['check']);
		$eMembership = $this->adhere($eStructure, 'Marc', 'Foyer', $this->shift('-30 days'), $this->shift('+300 days'), \payment\MethodLib::getByFqn($eStructure, 'check'));

		$this->pay($eMembership);

		$this->assertEquals(Membership::PAYMENT_PAID, $this->findCustomer($this->listData($eStructure)->cCustomer, $eMembership)['membershipPayment'], 'témoin : la cotisation de Marc n\'est pas réglée');

		$this->retire($eMembership['customer']);

		$data = $this->listData($eStructure, ['status' => \selling\Customer::INACTIVE]);

		$this->assertTrue($this->findCustomer($data->cCustomer, $eMembership)->notEmpty(), 'témoin : Marc n\'est pas parmi les anciens adhérents');
		$this->assertEquals([], $data->columns, 'l\'onglet des anciens adhérents ouvre une colonne que personne ne remplit');

	}

	public function testAPresentMemberIsNotAskedAnExpiredFee(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], ['check']);
		$eMembership = $this->adhere($eStructure, 'Marc', 'Foyer', $this->shift('-30 days'), $this->shift('+10 days'));

		$this->assertEquals(15.0, $this->listData($eStructure)->membershipAmount, 'témoin : la cotisation de Marc n\'est pas à encaisser');

		$this->setClock($this->shift('+11 days').' 08:00:00');
		MembershipLib::expireByAmap($eStructure);

		$this->assertEquals(Membership::EXPIRED, $this->readStatus($eMembership), 'témoin : l\'adhésion de Marc n\'a pas expiré');
		$this->assertEquals(0.0, $this->listData($eStructure)->membershipAmount, 'l\'adhésion expirée d\'un adhérent présent redevient à encaisser');

	}

	public function testAnUnpaidUpcomingMembershipIsDeleted(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructure, $eMembership, $eMembershipNext] = $this->renewed();

		$panel = $this->panel($eMembership['customer']);

		$this->assertTrue(str_contains($panel, $this->period($eMembershipNext)), 'la fenêtre ne dit pas quelle adhésion est supprimée');
		$this->assertTrue(str_contains($panel, 'sera supprimée'), 'la fenêtre ne dit pas que l\'adhésion à venir est supprimée');

		$this->retire($eMembership['customer']);

		$this->assertEquals(Membership::CANCELED, $this->readStatus($eMembershipNext), 'l\'adhésion à venir non réglée survit à la sortie');
		$this->assertEquals(\selling\Sale::CANCELED, \selling\SaleLib::getById($eMembershipNext['sale']['id'])['preparationStatus'], 'la vente de l\'adhésion supprimée reste ouverte');
		$this->assertEquals(0.0, $this->listData($eStructure)->membershipAmount, 'l\'adhésion supprimée reste à encaisser');

		// Le retour : l'AMAP l'enregistre de nouveau, et l'année abandonnée ne décale pas la sienne.
		$this->assertEquals($this->shift('+1 day'), MembershipLib::getDefaultPeriod(ConfigurationLib::readByStructure($eStructure), \selling\CustomerLib::getById($eMembership['customer']['id']), \Clock::date())[0], 'l\'adhésion de retour commence après l\'année abandonnée');

	}

	public function testAPaidUpcomingMembershipStays(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructure, $eMembership, $eMembershipNext] = $this->renewed();

		$this->pay($eMembershipNext);

		$panel = $this->panel($eMembership['customer']);

		$this->assertTrue(str_contains($panel, $this->period($eMembershipNext)), 'la fenêtre ne dit pas quelle adhésion est gardée');
		$this->assertFalse(str_contains($panel, 'sera supprimée'), 'la fenêtre annonce la suppression d\'une adhésion réglée');

		$this->retire($eMembership['customer']);

		$this->assertEquals(Membership::VALID, $this->readStatus($eMembershipNext), 'une adhésion à venir déjà réglée disparait avec la sortie');

	}

	public function testAPartlyPaidUpcomingMembershipStaysDue(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructure, $eMembership, $eMembershipNext] = $this->renewed();

		$this->payPartly($eMembershipNext, \payment\MethodLib::getByFqn($eStructure, 'check'), 5.0);

		$panel = $this->panel($eMembership['customer']);

		$this->assertTrue(str_contains($panel, \util\TextUi::money(10.0)), 'la fenêtre ne dit pas ce qui reste à régler');

		$this->retire($eMembership['customer']);

		$this->assertEquals(Membership::VALID, $this->readStatus($eMembershipNext), 'une adhésion à venir réglée en partie disparait avec la sortie');
		$this->assertEquals(10.0, $this->listData($eStructure)->membershipAmount, 'le reste d\'une adhésion gardée n\'est plus à encaisser');
		$this->assertEquals([], $this->restoreSays($eStructure, $eMembership), '« Réintégrer » dit perdu le reste d\'une adhésion à venir, que le retour laisse à régler');

	}

	public function testAPaymentReceivedMeanwhileKeepsTheMembership(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructure, $eMembership, $eMembershipNext] = $this->renewed();

		$eCustomer = \selling\CustomerLib::getById($eMembership['customer']['id']);
		CustomerLib::prepareRetire($eStructure, $eCustomer);

		$this->assertEquals([$eMembershipNext['id']], $eCustomer['cMembershipDelete']->getIds(), 'témoin : l\'adhésion à venir ne se supprime pas');

		$this->pay($eMembershipNext);

		$this->assertTrue(CustomerLib::retire($eStructure, $eCustomer, [], FALSE), 'témoin : la sortie est refusée');
		$this->assertEquals(Membership::VALID, $this->readStatus($eMembershipNext), 'la sortie supprime une adhésion réglée entre-temps');

	}

	public function testSeveralDeparturesFollowTheSameRule(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructure, $eMembership, $eMembershipNext] = $this->renewed();
		$eMembershipOther = $this->adhere($eStructure, 'Sonia', 'Foyer', $this->shift('-30 days'), $this->shift('+300 days'), \payment\MethodLib::getByFqn($eStructure, 'check'));

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/customer:doRetireCollection', [
			'ids' => [$eMembership['customer']['id'], $eMembershipOther['customer']['id']],
			'notify' => 0
		]), 'la sortie des deux adhérents est refusée');

		$this->assertEquals(Membership::CANCELED, $this->readStatus($eMembershipNext), 'l\'adhésion à venir non réglée survit à une sortie en lot');
		$this->assertEquals(15.0, $this->listData($eStructure)->membershipAmount, 'une sortie en lot efface la cotisation due');

	}

	public function testThePanelSaysTheFeeThatStaysDue(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], ['check']);
		$eMembership = $this->adhere($eStructure, 'Marc', 'Foyer', $this->shift('-30 days'), $this->shift('+300 days'), \payment\MethodLib::getByFqn($eStructure, 'check'));

		$this->assertTrue(str_contains($this->panel($eMembership['customer']), \util\TextUi::money(15.0)), 'la fenêtre tait la cotisation due');

		$this->pay($eMembership);

		$this->assertFalse(str_contains($this->panel($eMembership['customer']), \util\TextUi::money(15.0)), 'la fenêtre réclame une cotisation réglée');

	}

	/** Marc a réglé son adhésion en cours, et la suivante est enregistrée sans être réglée. */
	public function testOnlyTheLastMembershipIsStillAsked(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], ['check']);

		$eMembershipPast = $this->adhere($eStructure, 'Marc', 'Foyer', $this->shift('-400 days'), $this->shift('-36 days'));
		$eMembership = $this->adhereAgain($eStructure, $eMembershipPast, 'Foyer', $this->shift('-35 days'), $this->shift('+330 days'));

		$this->assertEquals([Membership::EXPIRED, 15.0], [$this->readStatus($eMembershipPast), $this->listData($eStructure)->membershipAmount], 'témoin : l\'année passée se demande encore à un adhérent présent');

		$panel = $this->panel($eMembership['customer']);
		$this->assertTrue(str_contains($panel, \util\TextUi::money(15.0)) and str_contains($panel, \util\TextUi::money(30.0)) === FALSE, 'la fenêtre compte la cotisation d\'une année passée');

		$this->retire($eMembership['customer']);
		$this->assertEquals([15.0, [$eMembership['id']]], $this->due($eStructure, $eMembership['customer']), 'le départ redemande la cotisation d\'une année passée');

		$this->setClock($this->shift('+1 day').' 08:00:00');
		MembershipLib::expireByAmap($eStructure);

		$this->assertEquals([15.0, [$eMembership['id']]], $this->due($eStructure, $eMembership['customer']), 'le lendemain du départ, la dernière cotisation n\'est plus due, ou celle d\'une année passée renait');

	}

	public function testASettledLastMembershipLeavesNothingToAsk(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], ['check']);

		$eMembershipPast = $this->adhere($eStructure, 'Marc', 'Foyer', $this->shift('-400 days'), $this->shift('-36 days'));
		$eMembership = $this->adhereAgain($eStructure, $eMembershipPast, 'Foyer', $this->shift('-35 days'), $this->shift('+330 days'), \payment\MethodLib::getByFqn($eStructure, 'check'));
		$this->pay($eMembership);

		$this->assertFalse(str_contains($this->panel($eMembership['customer']), 'reste à régler'), 'la fenêtre redemande une année passée à qui a réglé la dernière');

		$this->retire($eMembership['customer']);
		$this->assertEquals([0.0, []], $this->due($eStructure, $eMembership['customer']), 'le départ redemande une année passée à qui a réglé la dernière');

	}

	public function testTheLastMembershipIsAskedEvenWhenItEndedBefore(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], ['check']);

		$eMembership = $this->adhere($eStructure, 'Marc', 'Foyer', $this->shift('-400 days'), $this->shift('-36 days'));

		// Une adhésion que le bureau a retirée n'est pas la dernière
		$eMembershipCanceled = $this->adhereAgain($eStructure, $eMembership, 'Foyer', $this->shift('-35 days'), $this->shift('+330 days'));
		$this->executePage('amap/membership:doDelete', ['id' => $eMembershipCanceled['id']]);

		$this->assertTrue(str_contains($this->panel($eMembership['customer']), \util\TextUi::money(15.0)), 'la fenêtre tait la cotisation d\'une adhésion finie, que le départ fait redemander');

		$this->retire($eMembership['customer']);
		$this->assertEquals([15.0, [$eMembership['id']]], $this->due($eStructure, $eMembership['customer']), 'le départ oublie la cotisation de la dernière adhésion');

	}

	public function testAnUpcomingMembershipKeptDoesNotHideTheLastOne(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], ['check']);

		$eMembership = $this->adhere($eStructure, 'Marc', 'Foyer', $this->shift('-30 days'), $this->shift('+300 days'));
		$eMembershipNext = $this->adhereAgain($eStructure, $eMembership, 'Foyer', $this->shift('+301 days'), $this->shift('+665 days'));
		$this->payPartly($eMembershipNext, \payment\MethodLib::getByFqn($eStructure, 'check'), 5.0);

		$this->retire($eMembership['customer']);

		$this->setClock($this->shift('+1 day').' 08:00:00');
		MembershipLib::expireByAmap($eStructure);

		$this->assertEquals([25.0, [$eMembership['id'], $eMembershipNext['id']]], $this->due($eStructure, $eMembership['customer']), 'l\'adhésion à venir gardée efface la cotisation de celle que le départ a arrêtée');

	}

	public function testTheReturnSaysTheFeeNoLongerAsked(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], ['check']);
		$eMethod = \payment\MethodLib::getByFqn($eStructure, 'check');

		$eMembership = $this->adhere($eStructure, 'Marc', 'Foyer', $this->shift('-30 days'), $this->shift('+300 days'));
		$eMembershipPaid = $this->adhere($eStructure, 'Nadia', 'Foyer', $this->shift('-30 days'), $this->shift('+300 days'), $eMethod);

		$this->payPartly($eMembership, $eMethod, 5.0);
		$this->pay($eMembershipPaid);

		$this->retire($eMembership['customer']);
		$this->retire($eMembershipPaid['customer']);

		$expected = 'Réintégrer '.$eMembership['customer']->getName().' ? Sa cotisation, qui reste à régler pour '.\util\TextUi::money(10.0).', ne sera plus demandée.';

		$this->assertEquals([[$expected], []], [$this->restoreSays($eStructure, $eMembership), $this->restoreSays($eStructure, $eMembershipPaid)], 'le jour du départ, « Réintégrer » tait la cotisation abandonnée, ou en dit une à qui ne doit rien');

		$this->setClock($this->shift('+1 day').' 08:00:00');
		MembershipLib::expireByAmap($eStructure);

		$this->assertEquals([[$expected], []], [$this->restoreSays($eStructure, $eMembership), $this->restoreSays($eStructure, $eMembershipPaid)], 'le lendemain, « Réintégrer » tait la cotisation abandonnée, ou en dit une à qui ne doit rien');

		// Avec une adresse, le panneau qui demande s'il faut prévenir l'adhérent porte la même phrase.
		$this->inStructure($eStructure, fn() => \selling\Customer::model()->update($eMembership['customer'], ['email' => 'zztest.reintegrer.du@example.org']));
		$this->inStructure($eStructure, fn() => \selling\Customer::model()->update($eMembershipPaid['customer'], ['email' => 'zztest.reintegrer.regle@example.org']));

		$panel = function(\selling\Customer $eCustomer): string {
			$this->forgetSeed();
			$data = NULL;
			$this->renderRoute('amap/customer:restore?id='.$eCustomer['id'], $data);
			return new CustomerUi()->restore($data->e, $data->origin, $data->alone)->body;
		};

		$dropped = 'Sa cotisation, qui reste à régler pour '.\util\TextUi::money(10.0).', ne sera plus demandée.';

		$this->assertEquals(
			[TRUE, FALSE],
			[str_contains($panel($eMembership['customer']), $dropped), str_contains($panel($eMembershipPaid['customer']), 'ne sera plus demandée')],
			'le panneau tait la cotisation abandonnée, ou en dit une à qui a réglé'
		);

		$this->executePage('amap/customer:doRestore', ['id' => $eMembership['customer']['id'], 'origin' => 'customer']);
		$this->assertEquals([0.0, []], $this->due($eStructure, $eMembership['customer']), 'la cotisation dite abandonnée est encore demandée');

	}

	public function testTheAcceptanceSaysTheFeeNoLongerAsked(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], ['check']);

		$eMembership = $this->adhere($eStructure, 'Marc', 'Foyer', $this->shift('-30 days'), $this->shift('+300 days'));
		$this->retire($eMembership['customer']);

		$this->setClock($this->shift('+1 day').' 08:00:00');
		MembershipLib::expireByAmap($eStructure);

		$eMembershipRequest = $this->ask($eStructure, $eMembership['customer'], 'Marc');
		$eMembershipRequestNew = $this->ask($eStructure, new \selling\Customer(), 'Colin');

		$expected = 'Sa précédente cotisation, qui reste à régler pour '.\util\TextUi::money(15.0).', ne sera plus demandée.';

		$this->assertTrue(str_contains($this->acceptPanel('accept', ['id' => $eMembershipRequest['id']]), $expected), 'l\'acceptation tait la cotisation abandonnée');
		$this->assertFalse(str_contains($this->acceptPanel('accept', ['id' => $eMembershipRequestNew['id']]), 'précédente cotisation'), 'l\'acceptation d\'une personne nouvelle parle d\'une cotisation passée');

		$eConfiguration = ConfigurationLib::readByStructure($eStructure);
		$eConfigurationOff = clone $eConfiguration;
		$eConfigurationOff['features'] = array_values(array_diff($eConfiguration['features'], ['membership']));
		ConfigurationLib::update($eConfigurationOff, ['features']);
		$this->forgetSeed();

		$this->assertFalse(str_contains($this->acceptPanel('accept', ['id' => $eMembershipRequest['id']]), 'précédente cotisation'), 'une AMAP qui ne gère plus les adhésions lit une cotisation à l\'acceptation');

		ConfigurationLib::update($eConfiguration, ['features']);
		$this->forgetSeed();

		$this->assertEquals(1, substr_count($this->acceptPanel('acceptCollection', ['ids' => [$eMembershipRequest['id'], $eMembershipRequestNew['id']]]), $expected), 'l\'acceptation de plusieurs demandes tait la cotisation abandonnée, ou la dit pour chacun');

	}

	/**
	 * Ce que l'AMAP demande encore à cet adhérent : la somme de la tête de liste, et ses adhésions dues.
	 *
	 * @return array{0: float, 1: list<int>}
	 */
	private function due(\structure\Structure $eStructure, \selling\Customer $eCustomer): array {
		return [$this->listData($eStructure)->membershipAmount, MembershipLib::getAllDueByCustomer($eStructure, $eCustomer)->getIds()];
	}

	/**
	 * La question que « Réintégrer » pose dans la liste et sur la fiche, une seule quand les deux disent la même ;
	 * vide quand le bouton réintègre sans rien demander.
	 *
	 * @return list<string>
	 */
	private function restoreSays(\structure\Structure $eStructure, Membership $eMembership): array {

		$says = [];

		foreach(['ferme/'.$eStructure['id'].'/adherents?status=inactive', 'adherent/'.$eMembership['customer']['id']] as $path) {

			$this->forgetSeed();

			$this->assertEquals(1, preg_match('/<a data-ajax="\/amap\/customer:doRestore" post-id="'.$eMembership['customer']['id'].'"[^>]*>/', $this->renderRoute($path), $match), 'témoin : « Réintégrer » manque sur '.$path);

			if(preg_match('/data-confirm="([^"]*)"/', $match[0] ?? '', $matchConfirm)) {
				$says[] = html_entity_decode($matchConfirm[1], ENT_QUOTES);
			}

		}

		$this->assertTrue(count($says) !== 1, 'la liste et la fiche ne posent pas la même question');

		return array_values(array_unique($says));

	}

	/** La demande d'adhésion d'une personne, à l'adresse de sa fiche quand elle en a une, confirmée par son e-mail. */
	private function ask(\structure\Structure $eStructure, \selling\Customer $eCustomer, string $firstName): MembershipRequest {

		$email = 'zztest.'.strtolower($firstName).'-retour@example.org';

		// L'adresse de la fiche, que `adhere()` crée sans. Écrite en direct : le test ne juge pas le formulaire de la fiche.
		if($eCustomer->notEmpty()) {
			$this->inStructure($eStructure, fn() => \selling\Customer::model()->update($eCustomer, ['email' => $email]));
		}

		$eMembershipRequest = $this->receive($eStructure, [
			'firstName' => $firstName,
			'email' => $email,
			'method' => (string)\payment\MethodLib::getByFqn($eStructure, 'check')['id']
		]);

		$this->assertTrue($eMembershipRequest['customer']->is($eCustomer), 'témoin : la demande de '.$firstName.' n\'est pas rattachée à sa fiche');

		return $eMembershipRequest;

	}

	/** Le texte du panneau d'acceptation, d'une demande ou de plusieurs, tel que la page le rend. */
	private function acceptPanel(string $page, array $input): string {

		$data = new \stdClass();
		$this->executePageAction('amap/membershipRequest:'.$page, $input, 'GET', $data);

		$panel = $this->getView('amap/membershipRequest', $page);
		$body = new \ReflectionProperty(\View::class, 'callback')->getValue($panel)->call($panel, $data, new \PanelTemplate())->body;

		return html_entity_decode(strip_tags((string)$body), ENT_QUOTES);

	}

	private function renewed(): array {

		$eStructure = $this->settle(['Foyer' => 15.0], ['check']);

		$eMembership = $this->adhere($eStructure, 'Marc', 'Foyer', $this->shift('-30 days'), $this->shift('+300 days'), \payment\MethodLib::getByFqn($eStructure, 'check'));
		$this->pay($eMembership);

		return [$eStructure, $eMembership, $this->adhereAgain($eStructure, $eMembership, 'Foyer', $this->shift('+301 days'), $this->shift('+665 days'))];

	}

	private function retire(\selling\Customer $eCustomer): void {

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/customer:doRetire', ['id' => $eCustomer['id'], 'notify' => 0]), 'la sortie est refusée');

	}

	/** La fenêtre de sortie, telle que le bureau la lit. */
	private function panel(\selling\Customer $eCustomer): string {

		$this->forgetSeed();

		$action = $this->executePageAction('amap/customer:retire', ['id' => $eCustomer['id']], 'GET');

		$this->assertTrue($action instanceof \ViewAction, 'témoin : la fenêtre de sortie ne s\'ouvre pas');

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		return html_entity_decode((string)new CustomerUi()->retire($data->e, $data->referents)->body, ENT_QUOTES);

	}

	private function period(Membership $eMembership): string {
		return \util\DateUi::numeric($eMembership['startAt'], \util\DateUi::DATE).' au '.\util\DateUi::numeric($eMembership['endAt'], \util\DateUi::DATE);
	}

	private function readStatus(Membership $eMembership): string {
		return Membership::model()->select('status')->whereId($eMembership['id'])->get()['status'];
	}

	private function assertDue(\structure\Structure $eStructure, Membership $eMembership, string $when): void {

		$this->assertEquals(15.0, $this->listData($eStructure)->membershipAmount, 'la cotisation sort de « à encaisser » '.$when);

		$data = $this->listData($eStructure, ['status' => \selling\Customer::INACTIVE]);
		$eCustomer = $this->findCustomer($data->cCustomer, $eMembership);

		$this->assertEquals([15.0, Membership::PAYMENT_DUE], [$eCustomer['membershipRemaining'] ?? NULL, $eCustomer['membershipPayment'] ?? NULL], 'l\'ancien adhérent ne se lit pas à régler '.$when);
		$this->assertEquals(15.0, MembershipLib::getDueByCustomer($eStructure, $eMembership['customer'])['remaining'] ?? NULL, 'l\'espace de l\'ancien adhérent tait sa cotisation '.$when);

	}

}
