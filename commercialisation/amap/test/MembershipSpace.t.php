<?php
namespace amap;

/**
 * L'onglet Adhésion de Mon espace (mon-espace-onglets L5), en deux tuiles, la cotisation et la charte.
 *
 * Ce qui s'y prouve :
 * 1. l'état de la cotisation : à régler, en entier ou en partie, dans la teinte orangée du badge du bureau ; sans
 *    adhésion ou expirée, à traiter ; valide ou à venir, rien à faire, et « réglée » seulement quand la vente l'est ;
 * 2. la page prépare l'adhésion que la liste des adhérents retient, et le geste d'adhésion n'est attendu que de qui
 *    n'en a pas de valide ;
 * 3. l'acceptation de la charte se lit à la signature d'une souscription de l'adhérent, titulaire ou second adhérent
 *    d'un partage, jamais à celle d'un autre adhérent, et le tableau de bord la lit au même endroit que l'onglet.
 *
 * 4. une demande que le bureau n'a pas encore tranchée se lit, avec sa date et le lien pour la modifier, sur Mon
 *    espace, l'onglet Contrats et l'onglet Adhésion : la demander une seconde fois n'y est plus proposé ;
 * 5. une adhésion gratuite n'a pas de vente : l'onglet s'ouvre quand même, avec son montant de 0,00 €.
 *
 * Décor : `SubscriptionFixtureTest`, une saison de huit distributions hebdomadaires, sa charte rédigée, et Lison,
 * adhérente qui a son compte.
 *
 * Lancement : dev/test package=amap file=MembershipSpace
 */
class MembershipSpaceTest extends SubscriptionFixtureTest {

	/** Point 1. */
	public function testTheFeeFigureSaysItsState(): void {

		$this->setClock('2026-12-10 09:00:00');

		$retained = fn(string $status, string $startAt, string $endAt, \selling\Sale $eSale) => new Membership(['id' => 1, 'status' => $status, 'startAt' => $startAt, 'endAt' => $endAt, 'due' => FALSE, 'sale' => $eSale]);
		$salePaid = new \selling\Sale(['id' => 5, 'paymentStatus' => \selling\Sale::PAID]);

		$eMembershipDue = new Membership(['id' => 2, 'due' => TRUE, 'remaining' => 20.0, 'partial' => FALSE, 'sale' => new \selling\Sale(['id' => 6, 'priceIncludingVat' => 20.0])]);
		$eMembershipPartial = new Membership(['id' => 3, 'due' => TRUE, 'remaining' => 8.0, 'partial' => TRUE, 'sale' => new \selling\Sale(['id' => 7, 'priceIncludingVat' => 20.0])]);

		$this->assertEquals('warning', MembershipUi::getSpaceFigure($eMembershipDue)[2], 'une cotisation à régler ne prend pas la teinte orangée du badge du bureau');
		$this->assertEquals('warning', MembershipUi::getSpaceFigure($eMembershipPartial)[2], 'une cotisation réglée en partie ne prend pas la teinte orangée');
		$this->assertEquals('todo', MembershipUi::getSpaceFigure(new Membership())[2], 'un adhérent sans adhésion n\'a rien à faire');
		$this->assertEquals('todo', MembershipUi::getSpaceFigure($retained(Membership::EXPIRED, '2025-11-01', '2026-10-31', $salePaid))[2], 'une adhésion expirée n\'attend rien');

		[$valuePaid, , $tonePaid] = MembershipUi::getSpaceFigure($retained(Membership::VALID, '2026-11-01', '2027-10-31', $salePaid));

		$this->assertEquals('success', $tonePaid, 'une adhésion valide attend un geste');
		$this->assertTrue(MembershipUi::getStatus($retained(Membership::VALID, '2026-11-01', '2027-10-31', $salePaid)) !== $valuePaid, 'une adhésion dont la vente est payée ne se dit pas réglée');

		$this->assertEquals('success', MembershipUi::getSpaceFigure($retained(Membership::VALID, '2027-01-01', '2027-12-31', $salePaid))[2], 'une adhésion à venir attend un geste');

		// Une vente à laquelle l'AMAP a renoncé, ou une adhésion sans vente, n'est pas due sans être réglée.
		foreach([new \selling\Sale(['id' => 8, 'paymentStatus' => \selling\Sale::NEVER_PAID]), new \selling\Sale()] as $eSale) {

			$eMembership = $retained(Membership::VALID, '2026-11-01', '2027-10-31', $eSale);

			$this->assertEquals(MembershipUi::getStatus($eMembership), MembershipUi::getSpaceFigure($eMembership)[0], 'une adhésion dont la vente n\'est pas payée se dit réglée');

		}

	}

	/** Point 2. */
	public function testTheTabPreparesTheRetainedMembership(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eCustomer] = $this->membershipScene();

		$data = $this->viewData(ltrim(HomeUi::urlSpace($eStructureAmap, 'membership'), '/'));

		$this->assertTrue($data->cMembership->empty(), 'un adhérent sans adhésion en a une');
		$this->assertTrue($this->invites($data), 'un adhérent sans adhésion n\'est pas invité à adhérer');

		$this->connect(self::USER);

		$eMembership = MembershipLib::getNew($eStructureAmap, $eCustomer);
		$eMembership['amount'] = NULL;
		$eMembership['startAt'] = $this->day(-10);
		$eMembership['endAt'] = $this->day(300);

		MembershipLib::create($eMembership);

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$data = $this->viewData(ltrim(HomeUi::urlSpace($eStructureAmap, 'membership'), '/'));

		$this->assertEquals([$eMembership['id']], array_values($data->cMembership->getIds()), 'l\'onglet ne lit pas l\'adhésion qui court');
		$this->assertTrue($data->cMembership->first()->offsetExists('amount') and $data->cMembership->first()->offsetExists('sale'), 'l\'onglet ne lit ni le montant ni le règlement de l\'adhésion');
		$this->assertFalse($this->invites($data), 'un adhérent à l\'adhésion valide est invité à adhérer');

	}

	/** Point 5. */
	public function testAFreeMembershipOpensItsTab(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eCustomer] = $this->membershipScene();

		$this->connect(self::USER);

		// Celle qui court et celle qui la suit
		foreach([[-10, 300], [301, 600]] as [$startDays, $endDays]) {

			$eMembership = MembershipLib::getNew($eStructureAmap, $eCustomer);
			$eMembership['amount'] = 0.0;
			$eMembership['startAt'] = $this->day($startDays);
			$eMembership['endAt'] = $this->day($endDays);

			MembershipLib::create($eMembership);

			$this->assertTrue($eMembership['sale']->empty(), 'témoin : une adhésion gratuite a une vente');

		}

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$tab = $this->flatten($this->renderRoute(ltrim(HomeUi::urlSpace($eStructureAmap, 'membership'), '/')));

		$this->assertEquals(2, substr_count($tab, '0,00 €'), 'l\'onglet ne montre pas les deux adhésions gratuites : '.$tab);
		$this->assertFalse(str_contains($tab, 'Réglé'), 'une adhésion gratuite se dit réglée : '.$tab);

		$this->connect(self::USER);
		$this->forgetSeed();

		foreach([
			'la liste des adhérents' => 'ferme/'.$eStructureAmap['id'].'/adherents',
			'la fiche de l\'adhérente' => 'adherent/'.$eCustomer['id'],
		] as $screen => $path) {
			$this->assertTrue(str_contains($this->flatten($this->renderRoute($path)), 'Lison'), $screen.' ne s\'ouvre pas avec une adhésion gratuite');
		}

	}

	/** L'onglet Adhésion mène au formulaire d'adhésion, ou au bureau quand l'AMAP ne l'a pas ouvert. */
	private function invites(\stdClass $data): bool {

		$html = new MembershipUi()->getSpace($data->eStructure, $data->eConfiguration, $data->cMembership, $data->charterAcceptedAt);

		return str_contains($html, 'href="'.MembershipUi::getAsk($data->eStructure, $data->eConfiguration)[0].'"');

	}

	/** Point 4. */
	public function testAWaitingRequestReplacesTheInvitationToAsk(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap] = $this->membershipScene();

		$eConfiguration = ConfigurationLib::readByStructure($eStructureAmap);
		$eConfiguration['features'] = [...$eConfiguration['features'], 'form'];
		$eConfiguration['formFields'] = [];

		// Sans `build()` : il ne vérifierait que la bascule d'une fonctionnalité à la fois, et le décor veut cette liste.
		ConfigurationLib::update($eConfiguration, ['features', 'formFields']);

		$this->setMembershipPrice($eStructureAmap, 25.0);

		foreach(['home', 'contract', 'membership'] as $page) {
			$this->assertEquals([TRUE, FALSE], $this->asked($eStructureAmap, $page), 'témoin : sans demande, la page '.$page.' n\'invite pas à adhérer');
		}

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage('amap/'.$eStructureAmap['id'].'/adherer/:doCreate', [
			'firstName' => 'Lison',
			'lastName' => 'zzTest',
			'email' => self::EMAIL_EMPLOYEE,
			'phone' => '0639980001',
			'price' => (string)MembershipPriceLib::getByAmap($eStructureAmap)->first()['id']
		]), 'témoin : la demande de Lison est refusée');

		$eMembershipRequest = MembershipRequest::model()
			->select(['id', 'confirmedAt', 'status'])
			->whereAmap($eStructureAmap)
			->sort(['id' => SORT_DESC])
			->get();

		$this->assertTrue($eMembershipRequest['confirmedAt'] !== NULL and $eMembershipRequest['status'] === MembershipRequest::WAITING, 'témoin : la demande de Lison n\'attend pas le bureau');

		foreach(['home', 'contract', 'membership'] as $page) {
			$this->assertEquals([FALSE, TRUE], $this->asked($eStructureAmap, $page), 'la page '.$page.' invite à redemander l\'adhésion, ou tait la demande qui attend');
		}

	}

	/** La page invite à demander l'adhésion, et la page dit la demande qui attend, avec sa date et de quoi la modifier. */
	private function asked(\structure\Structure $eStructureAmap, string $page): array {

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$html = html_entity_decode($this->renderRoute(ltrim(HomeUi::urlSpace($eStructureAmap, $page), '/')), ENT_QUOTES);

		return [
			str_contains($html, s("Demander mon adhésion")),
			str_contains($html, s("Modifier ma demande")) and str_contains($html, \util\DateUi::numeric(\Clock::date(), \util\DateUi::DATE))
		];

	}

	/** Point 3. */
	public function testTheCharterAcceptanceIsReadOnTheAdherentsSignature(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		// Sans cotisation : une AMAP qui en demande une refuse la souscription de qui n'a pas adhéré.
		[$eStructureAmap, $eCustomer, $eContract, $eProduct, $ePoint, $cDistribution] = $this->membershipScene(fee: FALSE);

		$this->connect(self::USER);

		$eCustomerOther = $this->customer($eStructureAmap, 'Basile');
		$eSubscriptionOther = $this->engage($eStructureAmap, $eContract, $eCustomerOther, $eProduct, $ePoint, $cDistribution);

		$this->assertTrue((bool)$this->signed($eSubscriptionOther)['acceptCharter'], 'témoin : la signature de Basile n\'accepte pas la charte');
		$this->assertEquals(NULL, SubscriptionLib::getCharterAcceptedAt($eCustomer), 'la signature d\'un autre adhérent vaut acceptation de la charte');

		// Second adhérent du partage de Basile, Lison a accepté la charte avec lui.
		$eSubscriptionOther['customerSecond'] = $eCustomer;
		SubscriptionLib::update($eSubscriptionOther, ['customerSecond']);

		$this->assertEquals($this->signed($eSubscriptionOther)['signedAt'], SubscriptionLib::getCharterAcceptedAt($eCustomer), 'le second adhérent d\'un partage n\'a pas accepté la charte');

		$eSubscriptionOther['customerSecond'] = new \selling\Customer();
		SubscriptionLib::update($eSubscriptionOther, ['customerSecond']);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$data = $this->viewData(ltrim(HomeUi::urlSpace($eStructureAmap, 'membership'), '/'));

		$this->assertEquals($this->signed($eSubscription)['signedAt'], $data->charterAcceptedAt, 'l\'onglet ne lit pas l\'acceptation donnée à la signature');

		$data = $this->viewData(ltrim(HomeUi::url($eStructureAmap), '/'));

		$this->assertEquals($this->signed($eSubscription)['signedAt'], $data->charterAcceptedAt, 'le tableau de bord ne lit pas l\'acceptation au même endroit que l\'onglet');

	}

	/**
	 * L'AMAP du décor a sa charte et demande une cotisation (`$fee`), Lison y a son compte et ne tient rien. Le test
	 * se joue au nom de Lison.
	 */
	private function membershipScene(bool $fee = TRUE): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$this->connect(self::USER);

		$eConfiguration = ConfigurationLib::readByStructure($eStructureAmap);
		$eConfiguration['features'] = array_values(array_unique([...array_diff($eConfiguration['features'], ['membership']), ...($fee ? ['membership'] : []), 'charter']));

		// Sans `build()` : il ne vérifierait que la bascule d'une fonctionnalité à la fois, et le décor veut cette liste.
		ConfigurationLib::update($eConfiguration, ['features']);

		$eCustomer = $this->customer($eStructureAmap, 'Lison', $this->getUser($this->userEmployee));

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		return [$eStructureAmap, $eCustomer, $eContract, $eProduct, $ePoint, $cDistribution];

	}

	private function signed(Subscription $eSubscription): Subscription {

		return Subscription::model()
			->select(['acceptCharter', 'signedAt'])
			->whereId($eSubscription['id'])
			->get();

	}

}
?>
