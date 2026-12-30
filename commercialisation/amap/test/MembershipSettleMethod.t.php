<?php
namespace amap;

/**
 * Le moyen d'une cotisation : l'AMAP qui demande une cotisation en accepte au moins un, et « Marquer réglée » le
 * demande quand il manque.
 *
 * Ce qui s'y prouve :
 *
 * 1. un tarif supérieur à zéro sans aucun moyen coché est refusé sur « Moyens acceptés », sans rien écrire. Sans
 *    tarif, ou à un tarif de zéro, il n'y a rien à encaisser et les réglages s'enregistrent ;
 * 2. une cotisation due sans moyen annoncé se marque réglée avec celui qui est choisi dans le même geste, et le
 *    règlement écrit porte ce moyen. Sans choix, le geste est refusé et rien n'est écrit ;
 * 3. en lot, le moyen choisi ne sert qu'aux cotisations qui n'en ont pas : celle qui en a un le garde. Dans la roue, il
 *    vaut pour toutes celles que l'adhérent doit, la confirmation le nomme, et rien n'est réglé si l'une l'est déjà en
 *    partie. La liste dit tous les moyens attendus ;
 * 4. un moyen que l'AMAP n'accepte pas est refusé ;
 * 5. la roue et la barre proposent les moyens acceptés quand il en manque un, et, dans une AMAP qui n'en accepte
 *    aucun, le lien vers ses réglages, que la fiche de l'adhérent propose aussi ;
 * 6. une cotisation réglée au-delà de son montant le dit : au bureau ce qui est de trop, à l'adhérent ce qu'il a
 *    versé ;
 * 7. avec deux adhésions, chaque geste de la roue dit la période qu'il touche : « Marquer réglée » vise celle qui est
 *    due, « Modifier » et « Supprimer » celle qui court ;
 * 8. le moyen que le bureau note sur la vente, même hors de ceux que l'AMAP accepte, est celui que lit l'adhérent, à la
 *    place de ce qu'il avait annoncé ou de la liste des moyens acceptés.
 *
 * Décor : `MembershipDueFixtureTest`.
 *
 * Lancement : dev/test package=amap file=MembershipSettleMethod
 */
class MembershipSettleMethodTest extends MembershipDueFixtureTest {

	public function testAPaidPriceAsksForAtLeastOneMethod(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], [\payment\MethodLib::CHECK]);
		$eMethodCheck = \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK);

		$this->assertEquals([\FailAction::class, 'Configuration::membershipMethods.empty'], $this->executePage('amap/configuration:doUpdateMembership', $this->settings($eStructure, ['Foyer' => '20'])), 'un tarif de 20,00 € sans moyen est refusé');
		$this->assertTrue(AlertUi::getError('Configuration::membershipMethods.empty') !== NULL, 'et le refus a son message');

		$this->forgetSeed();

		$this->assertEquals([15.0], MembershipPriceLib::getByAmap($eStructure)->getColumn('amount'), 'le tarif d\'avant reste');
		$this->assertEquals([$eMethodCheck['id']], ConfigurationLib::readByStructure($eStructure)['membershipMethods'], 'et le moyen d\'avant aussi');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/configuration:doUpdateMembership', $this->settings($eStructure, ['Offerte' => '0'])), 'un tarif de zéro ne demande aucun moyen');
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/configuration:doUpdateMembership', $this->settings($eStructure, ['' => ''])), 'ni une AMAP sans tarif');

		$this->assertEquals([\FailAction::class, 'Configuration::membershipMethods.empty'], $this->executePage('amap/configuration:doUpdateMembership', $this->settings($eStructure, ['Offerte' => '0', 'Foyer' => '15'])), 'un seul tarif payant suffit à en demander un');

	}

	public function testMarkingPaidTakesTheChosenMethodWhenNoneWasAnnounced(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], [\payment\MethodLib::CASH, \payment\MethodLib::CHECK]);
		$eMethodCash = \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CASH);
		$eMethodCheck = \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK);
		$eMethodTransfer = \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::TRANSFER);

		$eMembershipSilent = $this->adhere($eStructure, 'Lucie', 'Foyer', \Clock::date(), $this->shift('+ 1 year - 1 day'));
		$eMembershipAnnounced = $this->adhere($eStructure, 'Marc', 'Foyer', \Clock::date(), $this->shift('+ 1 year - 1 day'), $eMethodCheck);

		$ids = [$eMembershipSilent['customer']['id'], $eMembershipAnnounced['customer']['id']];

		$this->assertEquals([\FailAction::class, 'Membership::method.accepted'], $this->executePage('amap/customer:doPayMembershipCollection', ['ids' => $ids]), 'sans moyen, le geste en demande un');
		$this->assertEquals([[], []], [$this->paid($eMembershipSilent), $this->paid($eMembershipAnnounced)], 'rien n\'est réglé');

		$this->assertEquals([\FailAction::class, 'Membership::method.accepted'], $this->executePage('amap/customer:doPayMembershipCollection', ['ids' => $ids, 'method' => (string)$eMethodTransfer['id']]), 'le virement n\'est pas accepté par l\'AMAP');
		$this->assertEquals([[], []], [$this->paid($eMembershipSilent), $this->paid($eMembershipAnnounced)], 'et rien n\'est réglé non plus');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/customer:doPayMembershipCollection', ['ids' => $ids, 'method' => (string)$eMethodCash['id']]), 'avec les espèces, les deux se règlent');

		$this->assertEquals([[$eMethodCash['id'], 15.0]], $this->paid($eMembershipSilent), 'Lucie a réglé en espèces, le moyen choisi');
		$this->assertEquals([[$eMethodCheck['id'], 15.0]], $this->paid($eMembershipAnnounced), 'Marc par chèque, le moyen qu\'il avait annoncé');

	}

	public function testTheGearSettlesBothFeesWithTheChosenMethodAndTheBarKeepsTheKnownOne(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], [\payment\MethodLib::CASH, \payment\MethodLib::CHECK]);
		$eMethodCash = \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CASH);
		$eMethodCheck = \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK);

		[$eMembershipSilent, $eMembershipAnnounced] = $this->oweTwice($eStructure, 'Nadia', $eMethodCheck);
		$id = $eMembershipSilent['customer']['id'];

		$html = html_entity_decode($this->listScreen($eStructure), ENT_QUOTES);

		$this->assertTrue(str_contains($html, 'Noter les 2 cotisations réglées aujourd\'hui par espèces ?'), 'la confirmation de la roue nomme le moyen');
		$this->assertTrue(preg_match('/post-ids="'.$id.'" post-method="'.$eMethodCash['id'].'" post-replace="1"/', $html) === 1, 'et la roue l\'envoie pour les deux cotisations');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/customer:doPayMembershipCollection', ['ids' => [$id], 'method' => (string)$eMethodCash['id'], 'replace' => '1']), 'la roue règle les deux');
		$this->assertEquals([[[$eMethodCash['id'], 15.0]], [[$eMethodCash['id'], 15.0]]], [$this->paid($eMembershipSilent), $this->paid($eMembershipAnnounced)], 'en espèces, le chèque annoncé compris');
		$this->assertEquals([$eMethodCash['id'], $eMethodCash['id']], [$this->announced($eMembershipSilent), $this->announced($eMembershipAnnounced)], 'et les deux adhésions disent les espèces');

		[$eMembershipSilent, $eMembershipAnnounced] = $this->oweTwice($eStructure, 'Lucie', $eMethodCheck);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/customer:doPayMembershipCollection', ['ids' => [$eMembershipSilent['customer']['id']], 'method' => (string)$eMethodCash['id']]), 'la barre règle les deux');
		$this->assertEquals([[[$eMethodCash['id'], 15.0]], [[$eMethodCheck['id'], 15.0]]], [$this->paid($eMembershipSilent), $this->paid($eMembershipAnnounced)], 'et celle annoncée par chèque le reste');

	}

	public function testTheGearRefusesEverythingWhenOneFeeIsPartlyPaid(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], [\payment\MethodLib::CASH, \payment\MethodLib::CHECK]);
		$eMethodCash = \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CASH);
		$eMethodCheck = \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK);

		[$eMembershipSilent, $eMembershipPartial] = $this->oweTwice($eStructure, 'Nadia', $eMethodCheck);
		$this->payPartly($eMembershipPartial, $eMethodCheck, 5.0);

		$id = $eMembershipSilent['customer']['id'];

		$this->assertFalse(str_contains($this->listScreen($eStructure), 'post-ids="'.$id.'" post-method="'.$eMethodCash['id'].'" post-replace="1"'), 'la roue ne propose pas ce qui serait refusé');

		$this->assertEquals([\FailAction::class, 'amap\Membership::payCollection'], $this->executePage('amap/customer:doPayMembershipCollection', ['ids' => [$id], 'method' => (string)$eMethodCash['id'], 'replace' => '1']), 'une cotisation réglée en partie ne se règle pas par ce geste');
		$this->assertEquals([[], [[$eMethodCheck['id'], 5.0]]], [$this->paid($eMembershipSilent), $this->paid($eMembershipPartial)], 'et l\'autre n\'est pas réglée non plus');

	}

	public function testTheListSaysEveryMethodAwaited(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], [\payment\MethodLib::CASH, \payment\MethodLib::CHECK]);
		$eMethodCash = \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CASH);
		$eMethodCheck = \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK);

		$this->oweTwice($eStructure, 'Nadia', $eMethodCheck, $eMethodCash);

		$this->assertTrue(str_contains($this->read($this->listScreen($eStructure)), 'Espèces, Chèque'), 'les deux moyens attendus se lisent, dans l\'ordre des périodes');

		$this->settle(['Foyer' => 15.0], [\payment\MethodLib::CASH, \payment\MethodLib::CHECK]);

		$eMembership = $this->oweTwice($eStructure, 'Lucie', $eMethodCheck, $eMethodCheck)[0];

		$this->assertEquals([$eMethodCheck['id']], $this->findCustomer($this->listData($eStructure)->cCustomer, $eMembership)['cMembershipMethod']->getIds(), 'un moyen commun aux deux ne se lit qu\'une fois');

	}

	public function testTheGearAndTheBarOfferTheMethodsWhenOneIsMissing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], [\payment\MethodLib::CASH, \payment\MethodLib::CHECK]);
		$eMethodCash = \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CASH);

		$eMembership = $this->adhere($eStructure, 'Lucie', 'Foyer', \Clock::date(), $this->shift('+ 1 year - 1 day'));

		$html = $this->listScreen($eStructure);

		$this->assertTrue(str_contains($html, 'data-ajax="/amap/customer:doPayMembershipCollection" post-ids="'.$eMembership['customer']['id'].'" post-method="'.$eMethodCash['id'].'"'), 'la roue de Lucie propose de marquer réglée en espèces');
		$this->assertTrue(preg_match('/data-batch="[^"]*\bask-method\b/', $html) === 1, 'sa case dit à la barre qu\'il manque un moyen');
		$this->assertFalse(str_contains($html, ConfigurationUi::urlMembership($eStructure).'" class="dropdown-item"'), 'témoin : aucun lien vers les réglages, l\'AMAP accepte des moyens');

		$this->settle(['Foyer' => 15.0], []);

		$html = $this->listScreen($eStructure);

		$this->assertFalse(str_contains($html, 'data-ajax="/amap/customer:doPayMembershipCollection" post-ids="'.$eMembership['customer']['id'].'"'), 'sans moyen accepté, la roue ne marque rien réglé');
		$this->assertTrue(str_contains($html, ConfigurationUi::urlMembership($eStructure).'" class="dropdown-item"'), 'elle mène aux réglages de la cotisation');

	}

	public function testTheHistoryLeadsToTheSettingsWithoutAnyMethod(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], [\payment\MethodLib::CHECK]);
		$eMembership = $this->adhere($eStructure, 'Lucie', 'Foyer', \Clock::date(), $this->shift('+ 1 year - 1 day'));

		$link = ConfigurationUi::urlMembership($eStructure).'" class="btn btn-sm btn-outline-primary"';

		$this->assertFalse(str_contains($this->history($eMembership), $link), 'témoin : l\'AMAP accepte le chèque, sa vente se règle d\'ici');

		$this->settle(['Foyer' => 15.0], []);

		$this->assertTrue(str_contains($this->history($eMembership), $link), 'sans moyen accepté, la cotisation due mène aux réglages au lieu d\'une case vide');

	}

	public function testAnOverpaidFeeSaysWhatWasReceived(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], [\payment\MethodLib::CHECK]);
		$eMethodCheck = \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK);

		$eMembershipOverpaid = $this->adhere($eStructure, 'Alice', 'Foyer', \Clock::date(), $this->shift('+ 1 year - 1 day'), $eMethodCheck);
		$eMembershipExact = $this->adhere($eStructure, 'Marc', 'Foyer', \Clock::date(), $this->shift('+ 1 year - 1 day'), $eMethodCheck);

		$this->payAmount($eMembershipOverpaid, $eMethodCheck, 20.0);
		$this->pay($eMembershipExact);

		$this->assertEquals([\selling\Sale::OVERPAID, \selling\Sale::PAID], [
			\selling\SaleLib::getById($eMembershipOverpaid['sale']['id'])['paymentStatus'],
			\selling\SaleLib::getById($eMembershipExact['sale']['id'])['paymentStatus']
		], 'témoin : Alice a versé 20,00 € pour 15,00 €, Marc le compte juste');

		$html = $this->read($this->listScreen($eStructure));

		$this->assertEquals(1, substr_count($html, '5,00 € de trop'), 'la liste du bureau dit les 5,00 € d\'Alice, et rien pour Marc');

		$this->assertTrue(str_contains($this->space($eStructure, $eMembershipOverpaid), 'Montant 15,00 € Réglé 20,00 €'), 'Alice lit ce qu\'elle a versé à côté du montant');
		$this->assertTrue(str_contains($this->space($eStructure, $eMembershipExact), 'Montant 15,00 €'), 'témoin : Marc lit son montant');
		$this->assertFalse(str_contains($this->space($eStructure, $eMembershipExact), 'Réglé 15,00 €'), 'et pas deux fois la même somme');

	}

	public function testTheGearNamesThePeriodOfEachGestureWithTwoMemberships(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], [\payment\MethodLib::CHECK]);
		$eMethodCheck = \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK);

		$eMembershipRunning = $this->adhere($eStructure, 'Nadia', 'Foyer', \Clock::date(), $this->shift('+ 1 year - 1 day'), $eMethodCheck);
		$this->pay($eMembershipRunning);

		$running = strip_tags(MembershipUi::getPeriod($eMembershipRunning));

		$html = $this->read($this->listScreen($eStructure));

		$this->assertTrue(str_contains($html, 'Modifier l\'adhésion'), 'témoin : la roue modifie l\'adhésion');
		$this->assertFalse(str_contains($html, 'Modifier l\'adhésion '.$running), 'avec une seule adhésion, le geste ne redit pas sa période');

		$eMembershipNext = $this->adhereAgain($eStructure, $eMembershipRunning, 'Foyer', $this->shift('+ 1 year'), $this->shift('+ 2 years - 1 day'));
		$next = strip_tags(MembershipUi::getPeriod($eMembershipNext));

		$html = $this->read($this->listScreen($eStructure));

		$this->assertTrue(str_contains($html, 'Marquer réglée avec '.$next), '« Marquer réglée » vise la suivante, seule due');
		$this->assertTrue(str_contains($html, 'Modifier l\'adhésion '.$running), '« Modifier l\'adhésion » vise celle qui court');
		$this->assertTrue(str_contains($html, 'Supprimer l\'adhésion '.$running), 'et « Supprimer l\'adhésion » aussi');

	}

	/** Les adhésions de la fiche d'un adhérent, comme sa vue les rend. */
	public function testTheMemberReadsTheMethodNotedByTheOffice(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], [\payment\MethodLib::CHECK, \payment\MethodLib::CASH]);
		$eMethodTransfer = \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::TRANSFER);
		$eMethodCash = \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CASH);

		$eMembershipNone = $this->adhere($eStructure, 'Lucie', 'Foyer', \Clock::date(), $this->shift('+ 1 year - 1 day'));
		$eMembershipCheck = $this->adhere($eStructure, 'Marc', 'Foyer', \Clock::date(), $this->shift('+ 1 year - 1 day'), \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK));

		$this->assertEquals([TRUE, TRUE], [
			str_contains($this->space($eStructure, $eMembershipNone), 'Chèque à l\'ordre de'),
			str_contains($this->space($eStructure, $eMembershipNone), 'Espèces Auprès du bureau')
		], 'témoin : sans moyen noté, Lucie lit ceux que l\'AMAP accepte');
		$this->assertTrue(str_contains($this->space($eStructure, $eMembershipCheck), 'Chèque à l\'ordre de'), 'témoin : Marc lit le chèque qu\'il a annoncé');

		// Le geste « Choisir » de l'historique, qui pose le moyen sur la vente et laisse l'adhésion telle quelle
		\payment\PaymentTransactionLib::updateNotPaidMethod(\selling\SaleLib::getById($eMembershipNone['sale']['id']), $eMethodTransfer);
		\payment\PaymentTransactionLib::updateNotPaidMethod(\selling\SaleLib::getById($eMembershipCheck['sale']['id']), $eMethodCash);

		$spaceNone = $this->space($eStructure, $eMembershipNone);
		$spaceCheck = $this->space($eStructure, $eMembershipCheck);

		$this->assertTrue(str_contains($spaceNone, 'Virement bancaire Auprès du bureau'), 'Lucie lit le virement que le bureau a noté, sans IBAN dans les réglages');
		$this->assertEquals([FALSE, FALSE], [str_contains($spaceNone, 'Chèque à'), str_contains($spaceNone, 'Espèces Auprès')], 'et plus la liste des moyens acceptés');
		$this->assertTrue(str_contains($spaceCheck, 'Espèces Auprès du bureau'), 'Marc lit les espèces que le bureau a notées');
		$this->assertFalse(str_contains($spaceCheck, 'Chèque à'), 'et plus le chèque qu\'il avait annoncé');

		$this->assertTrue(str_contains($this->read($this->listScreen($eStructure)), 'Virement bancaire'), 'la liste du bureau dit le virement');

		// Le rappel n'explique le virement que si l'AMAP le reçoit : les réglages en mémoire suffisent à le demander
		$eConfiguration = ConfigurationLib::readByStructure($eStructure);
		$eConfiguration['membershipMethods'] = [$eMethodTransfer['id'], $eMethodCash['id']];
		$eConfiguration['membershipIban'] = 'FR7630006000011234567890189';

		$this->assertEquals([TRUE, FALSE], [
			RemindLib::isMembershipTransfer($eConfiguration, MembershipLib::getDueByCustomer($eStructure, $eMembershipNone['customer'])),
			RemindLib::isMembershipTransfer($eConfiguration, MembershipLib::getDueByCustomer($eStructure, $eMembershipCheck['customer']))
		], 'le rappel de Lucie explique le virement que le bureau a noté, celui de Marc non');

	}

	private function history(Membership $eMembership): string {

		$this->forgetSeed();

		return $this->renderRoute('adherent/'.$eMembership['customer']['id']);

	}

	/** L'onglet Adhésion de l'espace d'un adhérent, en texte. */
	private function space(\structure\Structure $eStructure, Membership $eMembership): string {

		$eConfiguration = ConfigurationLib::readByStructure($eStructure);
		$eConfiguration['eMembershipRequestWaiting'] = new MembershipRequest();
		$cMembershipDue = MembershipLib::getAllDueByCustomer($eStructure, $eMembership['customer']);

		foreach($cMembershipDue as $eMembershipDue) {
			MembershipLib::fillSettleMethods($eMembershipDue, $eConfiguration);
		}

		$cMembership = MembershipLib::getForSpace($eStructure, $eMembership['customer'], $cMembershipDue);

		return $this->read(new MembershipUi()->getSpace($eStructure, $eConfiguration, $cMembership, NULL));

	}

	private function read(string $html): string {
		return trim(preg_replace('/[\s\x{A0}]+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES)));
	}

	/** Un règlement reçu, du montant donné, comme le formulaire des règlements de la vente l'écrit. */
	private function payAmount(Membership $eMembership, \payment\Method $eMethod, float $amount): void {

		\payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($eMembership['sale']['id']), new \Collection([
			new \payment\Payment([
				'method' => $eMethod,
				'amountIncludingVat' => $amount,
				'status' => \payment\Payment::PAID,
				'paidAt' => \Clock::date()
			])
		]));

	}

	/** Ce que la page Cotisation poste, sans aucun moyen coché. */
	private function settings(\structure\Structure $eStructure, array $prices): array {

		return [
			'amap' => $eStructure['id'],
			'name' => array_map(fn($name): string => (string)$name, array_keys($prices)),
			'amount' => array_values($prices),
			'membershipPer' => Configuration::HOUSEHOLD,
			'membershipRenewAt' => Configuration::ANNIVERSARY,
			'membershipRenewDate' => '',
			'membershipPaidOn' => Configuration::ACCEPTED,
			'membershipMethods' => [],
			'membershipCheckOrder' => '',
			'membershipIban' => '',
			'membershipTransferLabel' => '',
			'emailMembership' => '0',
			'emailMembershipDays' => '30'
		];

	}

	/** L'adhésion qui court, due sans moyen sauf `$eMethodRunning`, et la suivante, due sous `$eMethodNext`. */
	private function oweTwice(\structure\Structure $eStructure, string $firstName, \payment\Method $eMethodNext, \payment\Method $eMethodRunning = new \payment\Method()): array {

		$eMembershipRunning = $this->adhere($eStructure, $firstName, 'Foyer', \Clock::date(), $this->shift('+ 1 year - 1 day'), $eMethodRunning);
		$eMembershipNext = $this->adhereAgain($eStructure, $eMembershipRunning, 'Foyer', $this->shift('+ 1 year'), $this->shift('+ 2 years - 1 day'), $eMethodNext);

		return [$eMembershipRunning, $eMembershipNext];

	}

	/** Le moyen que l'adhésion porte en base. */
	private function announced(Membership $eMembership): ?int {
		return Membership::model()->select('method')->whereId($eMembership['id'])->get()['method']['id'] ?? NULL;
	}

	/** Les règlements reçus de la cotisation, relus en base : le moyen et le montant de chacun. */
	private function paid(Membership $eMembership): array {

		return \payment\Payment::model()
			->select(['method', 'amountIncludingVat'])
			->whereSale($eMembership['sale'])
			->whereStatus(\payment\Payment::PAID)
			->getCollection()
			->makeArray(fn(\payment\Payment $ePayment): array => [$ePayment['method']['id'], $ePayment['amountIncludingVat']]);

	}

	private function listScreen(\structure\Structure $eStructure): string {

		$this->forgetSeed();

		return $this->renderRoute('ferme/'.$eStructure['id'].'/adherents');

	}

}
