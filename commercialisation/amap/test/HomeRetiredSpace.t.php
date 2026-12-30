<?php
namespace amap;

/**
 * Ce que lit un adhérent que le bureau a sorti de l'AMAP en gardant son contrat, et ce que la fenêtre de
 * sortie en dit au bureau avant le geste.
 *
 * Bogues tenus :
 * 1. l'adhérent sorti ne sait plus quels jours venir ni ce qu'il y retire ;
 * 2. une date de la liste mène à un onglet fermé, qui ramène à la première distribution ;
 * 3. les échéances d'un contrat gardé ne se lisent nulle part, ni la façon de les régler ;
 * 4. une échéance impayée disparait avec la dernière distribution ;
 * 5. une page sans rien à montrer garde ses titres au-dessus du vide ;
 * 6. le solde de la cagnotte n'est dit ni à l'adhérent sorti, ni au bureau qui le sort, même quand plus
 *    aucun contrat ne s'y règle ;
 * 7. la fenêtre de sortie tait les échéances du contrat que le bureau s'apprête à garder ;
 * 8. l'adhérent sorti qui doit deux cotisations n'en lit qu'une, quand le bureau lui en réclame deux ;
 * 9. la page d'un adhérent sorti, second adhérent d'un partage qui court encore, lève une erreur ;
 * 10. sa carte lui demande de commander pour une date où il n'a rien, quand il ne le peut plus.
 *
 * Lancement : dev/test package=amap file=HomeRetiredSpace
 */
class HomeRetiredSpaceTest extends SubscriptionFixtureTest {

	public function testTheRetiredMemberReadsTheDistributionsLeft(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, , $eProduct, $ePoint, $cDistribution, $eCustomer, $eSubscription] = $this->keptScene();

		$this->retire($eCustomer, $eSubscription);

		$html = $this->space($eStructureAmap);

		$this->assertTrue(str_contains($html, s("Mes distributions")), 'l\'adhérent sorti ne lit pas ses distributions');
		$this->assertTrue(str_contains($html, encode($eProduct['name'])), 'le contenu du panier n\'est pas dit');
		$this->assertTrue(str_contains($html, encode($ePoint['name'])), 'le lieu de la distribution n\'est pas dit');

		$dates = array_map(fn(Distribution $eDistribution) => $this->getDeliveryDate($eDistribution), iterator_to_array($cDistribution, FALSE));

		foreach(array_slice($dates, 1) as $date) {
			$this->assertTrue(str_contains($html, 'href="'.HomeUi::url($eStructureAmap).'?date='.$date.'"'), 'la distribution du '.$date.' n\'est pas dans la liste');
		}

		$this->assertFalse(str_contains($html, HomeUi::urlDistribution($eStructureAmap)), 'un lien mène à l\'onglet Distributions, fermé à l\'adhérent sorti');
		$this->assertFalse(str_contains($html, SubscriptionUi::urlSubscription($eStructureAmap, $eSubscription)), 'un lien mène à la fiche, fermée à l\'adhérent sorti');

		$last = end($dates);

		$this->assertEquals($last, $this->viewData('amap/'.$eStructureAmap['id'], ['date' => $last])->eDistributionHome['shopDate']['deliveryDate'], 'une date de la liste ouvre une autre distribution');

	}

	public function testTheRetiredMemberIsNotAskedToOrder(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->setClock('2026-06-01 10:00:00');

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(weeks: 3);

		$this->orderByDate($eStructureAmap, $eContract);

		$eCustomer = $this->customer($eStructureAmap, 'Théo', $this->getUser($this->userEmployee), 'zztheo-commande@example.org');
		$eDistributionLast = $this->nth($cDistribution, 2);

		$eSubscription = $this->engageGrid($eStructureAmap, $eContract, $eCustomer, $ePoint, [
			$eDistributionLast['id'].'_'.$eProduct['id'] => '1'
		]);

		$card = function(string $path) use($cDistribution): Distribution {

			$this->connect($this->userEmployee);
			$this->forgetSeed();

			return $this->viewData($path, ['date' => $this->getDeliveryDate($this->nth($cDistribution, 0))])->eDistributionHome;

		};

		$this->assertEquals([$eSubscription['id']], $card('amap/'.$eStructureAmap['id'].'/distribution')['cSubscriptionOrder']->getIds(), 'témoin : l\'adhérent ne peut pas commander pour une date où il n\'a rien');

		$this->retire($eCustomer, $eSubscription);

		$eDistributionHome = $card('amap/'.$eStructureAmap['id']);

		$this->assertEquals([], $eDistributionHome['cSubscriptionOrder']->getIds(), 'l\'adhérent sorti est prié de commander quand il ne le peut plus');
		$this->assertEquals($this->getDeliveryDate($eDistributionLast), $eDistributionHome['shopDate']['deliveryDate'], 'la carte s\'ouvre sur une date où il n\'a rien');

	}

	public function testTheRetiredMemberReadsWhatToPayAndHow(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, , , , $eCustomer, $eSubscription] = $this->keptScene();

		$this->retire($eCustomer, $eSubscription);

		$cSubscriptionPayment = SubscriptionPaymentLib::getBySubscription($eSubscription);

		$this->assertEquals(2, $cSubscriptionPayment->count(), 'témoin : le contrat n\'a pas deux échéances');

		$html = $this->space($eStructureAmap);

		$this->assertTrue(str_contains($html, s("Échéances")), 'l\'adhérent sorti ne lit pas ses échéances');

		foreach($cSubscriptionPayment as $eSubscriptionPayment) {
			$this->assertTrue(str_contains($html, \util\TextUi::money($eSubscriptionPayment['amount'])), 'l\'échéance du '.$eSubscriptionPayment['dueAt'].' n\'est pas dite');
		}

		$this->assertTrue(str_contains($html, s("Moyens acceptés")), 'l\'adhérent sorti ne sait pas comment régler');
		$this->assertTrue(str_contains($html, 'La belle ferme'), 'l\'ordre du chèque n\'est pas dit');

		// Le contrat fini : une échéance impayée reste due, avec la façon de la régler.
		$this->setClock(date('Y-m-d', strtotime($eContract['endAt'].' + 5 days')).' 10:00:00');

		$html = $this->space($eStructureAmap);

		$this->assertFalse(str_contains($html, s("Mes distributions")), 'un contrat fini garde le titre des distributions');
		$this->assertTrue(str_contains($html, \util\TextUi::money($cSubscriptionPayment->last()['amount'])), 'une échéance impayée disparait avec la dernière distribution');
		$this->assertTrue(str_contains($html, 'La belle ferme'), 'la façon de régler disparait avec la dernière distribution');

		$this->connect($this->userProducer);

		foreach($cSubscriptionPayment as $eSubscriptionPayment) {
			SubscriptionPaymentLib::pay(SubscriptionPaymentLib::getForPay($eSubscriptionPayment['id']), $this->methodCash());
		}

		$html = $this->space($eStructureAmap);

		$this->assertTrue(str_contains($html, s("Vous ne faites plus partie de cette AMAP")), 'l\'adhérent sorti ne lit plus son départ');

		foreach([s("Mes distributions"), s("Échéances"), s("Mes contrats"), s("Aucune échéance")] as $text) {
			$this->assertFalse(str_contains($html, $text), 'il ne reste rien, et la page écrit « '.$text.' »');
		}

	}

	public function testTheRetiredSecondMemberReadsWhoPays(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, , , , , $eCustomer, $eSubscription] = $this->keptScene();

		$this->connect(self::USER);

		$eCustomerHolder = $this->customer($eStructureAmap, 'Basile');

		// Écrits en direct : le test ne juge ni la désignation d'un second adhérent, ni la sortie.
		Subscription::model()->update($eSubscription, ['customer' => $eCustomerHolder, 'customerSecond' => $eCustomer, 'secondPickup' => Subscription::EITHER]);
		$this->inStructure($eStructureAmap, fn() => \selling\Customer::model()->update($eCustomer, ['status' => \selling\Customer::INACTIVE]));

		$html = $this->space($eStructureAmap);

		$this->assertTrue(str_contains($html, s("Vous ne faites plus partie de cette AMAP")), 'témoin : la page n\'est pas celle d\'un adhérent sorti');
		$this->assertTrue(str_contains($html, s("Contrats partagés")) and str_contains($html, 'Basile'), 'le second adhérent sorti ne lit pas qui règle le partage');

	}

	public function testEachFeeLeftIsReadWithItsPeriod(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, , , , , $eCustomer, $eSubscription] = $this->keptScene(Contract::SCHEDULE);

		$this->connect(self::USER);

		$cMembership = new \Collection();

		// L'adhésion en cours, que la sortie arrête, et la suivante, que son règlement en partie garde
		foreach([[-30, 300, 12.0], [301, 665, 14.0]] as [$start, $end, $amount]) {

			// Sans `build()` : le test ne juge pas le formulaire du bureau.
			$eMembership = MembershipLib::getNew($eStructureAmap, $eCustomer);
			$eMembership['amount'] = $amount;
			$eMembership['startAt'] = $this->day($start);
			$eMembership['endAt'] = $this->day($end);
			MembershipLib::create($eMembership);

			$cMembership[] = $eMembership;

		}

		\payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($cMembership->last()['sale']['id']), new \Collection([new \payment\Payment([
			'method' => \payment\MethodLib::getById($this->methodCash()),
			'amountIncludingVat' => 5.0,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date()
		])]));

		$this->retire($eCustomer, $eSubscription);

		$period = MembershipUi::getPeriod(MembershipLib::getById($cMembership->first()['id']));

		$html = $this->space($eStructureAmap);

		$positions = [];

		foreach([\util\TextUi::money(12.0), $period, \util\TextUi::money(9.0)] as $text) {
			$this->assertTrue(str_contains($html, $text), 'une cotisation due ne se lit pas : '.$text);
			$positions[] = strpos($html, $text);
		}

		$ordered = $positions;
		sort($ordered);

		$this->assertEquals($ordered, $positions, 'les cotisations dues ne se lisent pas de la plus ancienne à la plus récente');

	}

	public function testTheWalletIsReadOnBothSides(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, , , , , $eCustomer, $eSubscription] = $this->keptScene(Contract::WALLET);

		$this->connect($this->userProducer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/wallet:doCredit', [
			'id' => $eSubscription['contract']['producer']['id'], 'customer' => $eSubscription['customerProducer']['id'],
			'amount' => '42.5', 'method' => $this->methodCash(), 'paidAt' => \Clock::date()
		]), 'témoin : la cagnotte ne se crédite pas');

		$html = $this->panel($eCustomer);

		$this->assertTrue(str_contains($html, \util\TextUi::money(42.5)), 'la fenêtre de sortie tait la cagnotte');

		$this->retire($eCustomer, $eSubscription);

		$this->assertTrue(str_contains($this->space($eStructureAmap), \util\TextUi::money(42.5)), 'l\'adhérent sorti ne lit pas sa cagnotte');

		// Le contrat passe au règlement à chaque livraison : plus rien ne s'y règle par la cagnotte, qui garde son argent.
		$this->tune($eSubscription['contract'], ['paymentMode' => Contract::SALE]);

		$this->assertTrue(str_contains($this->space($eStructureAmap), \util\TextUi::money(42.5)), 'l\'adhérent sorti ne lit pas l\'argent resté sur une cagnotte que son contrat ne règle plus');

		$this->connect(self::USER);
		$this->executePage('amap/customer:doRestore', ['id' => $eCustomer['id']]);

		$this->assertTrue(str_contains($this->panel($eCustomer), \util\TextUi::money(42.5)), 'la fenêtre tait une cagnotte que son contrat ne règle plus');

	}

	public function testThePanelSaysThePaymentsLeft(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, , , , , $eCustomer, $eSubscription] = $this->keptScene();

		$cSubscriptionPayment = SubscriptionPaymentLib::getBySubscription($eSubscription);

		$html = $this->panel($eCustomer);

		$this->assertTrue(str_contains($html, p("{value} échéance à régler", "{value} échéances à régler", 2)), 'la fenêtre de sortie tait les échéances du contrat');
		$this->assertTrue(str_contains($html, \util\TextUi::money($cSubscriptionPayment->sum('amount'))), 'la fenêtre ne dit pas leur montant');

		$this->connect($this->userProducer);

		SubscriptionPaymentLib::pay(SubscriptionPaymentLib::getForPay($cSubscriptionPayment->first()['id']), $this->methodCash());

		$html = $this->panel($eCustomer);

		$this->assertTrue(str_contains($html, p("{value} échéance à régler", "{value} échéances à régler", 1)), 'une échéance réglée se compte encore');
		$this->assertTrue(str_contains($html, \util\TextUi::money($cSubscriptionPayment->last()['amount'])), 'le montant compte encore l\'échéance réglée');

	}

	/** Un adhérent qui a un compte, engagé sur six distributions d'un contrat réglé par chèque ou en espèces. */
	private function keptScene(string $paymentMode = Contract::SCHEDULE): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(weeks: 6);

		$this->tune($eContract, ['paymentMode' => $paymentMode, 'paymentCheckOrder' => 'La belle ferme'] + (
			($paymentMode === Contract::SCHEDULE) ? ['paymentDates' => [$this->day(10), $this->day(30)]] : []
		));

		$eCustomer = $this->customer($eStructureAmap, 'Théo', $this->getUser($this->userEmployee), 'zztheo-garde@example.org');

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		return [$eStructureAmap, ContractLib::getById($eContract['id']), $eProduct, $ePoint, $cDistribution, $eCustomer, SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection())];

	}

	/** La sortie par la page, au nom du bureau, qui garde le contrat. */
	private function retire(\selling\Customer $eCustomer, Subscription $eSubscription): void {

		$this->connect(self::USER);

		$this->assertEquals(
			[\ReloadAction::class, NULL],
			$this->executePage('amap/customer:doRetire', ['id' => $eCustomer['id'], 'notify' => 0, 'leave' => [$eSubscription['id'] => CustomerLib::LEAVE_KEEP]]),
			'témoin : le bureau ne sort pas l\'adhérent'
		);

	}

	private function panel(\selling\Customer $eCustomer): string {

		$this->connect(self::USER);
		$this->forgetSeed();

		$data = $this->viewData('amap/customer:retire', ['id' => $eCustomer['id']]);

		return new CustomerUi()->retire($data->e, $data->referents)->body;

	}

	private function space(\structure\Structure $eStructureAmap): string {

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		return html_entity_decode($this->renderView('amap/'.$eStructureAmap['id'], 'amap/home', '/amap/{id@int}'), ENT_QUOTES);

	}

}
