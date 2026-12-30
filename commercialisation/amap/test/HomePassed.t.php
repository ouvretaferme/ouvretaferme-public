<?php
namespace amap;

/**
 * Les distributions passées d'un adhérent, dans l'onglet Distributions de son espace, qui disait « Aucune
 * distribution » à la fin d'une saison et ne disait rien d'un panier retiré.
 *
 * Ce qui s'y prouve :
 * 1. sans date à venir, l'onglet ouvre la dernière, d'où les flèches mènent aux précédentes, et le dit au-dessus de chacune ;
 * 2. une date à venir, le jour même compris, garde l'onglet ; le tableau de bord n'ouvre jamais une date passée ;
 * 3. un panier que la feuille a noté retiré se dit retiré, un panier reporté compris, et rien ne se dit d'un autre ;
 * 4. sa vente se dit réglée une fois la date passée, si elle l'est en entier et si le contrat se règle à chaque
 *    distribution ;
 * 5. le second adhérent lit le retrait et non le règlement ;
 * 6. une commande par date de plusieurs produits le dit une fois.
 *
 * Décor : `BalanceFixtureTest`.
 *
 * Lancement : dev/test package=amap file=HomePassed
 */
class HomePassedTest extends BalanceFixtureTest {

	/** Points 1 et 2. */
	public function testTheTabOpensTheLastDateWhenNoneIsToCome(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, , , $cDistribution] = $this->memberScene(3);

		$dates = [];

		foreach([0, 1, 2] as $position) {
			$dates[] = $this->getDeliveryDate($this->nth($cDistribution, $position));
		}

		$this->setClock($dates[2].' 08:00:00');

		$tab = $this->tab($eStructureAmap);

		$this->assertTrue(str_contains($tab, DistributionUi::getDayTitle($dates[2])), 'le jour de la dernière distribution, l\'onglet ne l\'ouvre pas');
		$this->assertFalse(str_contains($tab, 'Aucune distribution'), 'le jour même, la distribution compte déjà pour passée');

		$this->setClock(new \DateTimeImmutable($dates[2])->modify('+1 day')->format('Y-m-d').' 08:00:00');

		$tab = $this->tab($eStructureAmap);

		$this->assertTrue(str_contains($tab, 'Aucune distribution à venir'), 'l\'onglet ne dit pas que plus aucune distribution n\'est à venir');
		$this->assertTrue(str_contains($tab, DistributionUi::getDayTitle($dates[2])), 'l\'onglet n\'ouvre pas la dernière distribution');
		$this->assertTrue(str_contains($tab, 'href="'.HomeUi::urlDistribution($eStructureAmap, $dates[1]).'"'), 'la dernière distribution ne mène pas à la précédente');

		$this->assertTrue(str_contains($this->tab($eStructureAmap, $dates[1]), 'Aucune distribution à venir'), 'l\'onglet ouvert sur une distribution plus ancienne ne dit plus que rien n\'est à venir');

		$this->connect($this->userEmployee);
		$this->forgetSeed();
		$this->renderRoute(ltrim(HomeUi::urlSpace($eStructureAmap, 'home'), '/'), $data);

		$this->assertTrue($data->eDistributionHome->empty(), 'le tableau de bord ouvre une distribution passée');

	}

	/** Points 3 et 4. */
	public function testAPassedBasketSaysItsPickupAndItsPayment(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eSubscription, $cDistribution] = $this->memberScene(3);

		$eDistribution = $this->nth($cDistribution, 0);
		$date = $this->getDeliveryDate($eDistribution);

		$this->setClock($date.' 18:00:00');
		$this->connect($this->userProducer);
		$this->deliver($eContract, $eDistribution);

		$says = fn(): array => array_values(array_filter(['Panier retiré et réglé', 'Panier retiré', 'Panier réglé'], fn(string $text) => str_contains($this->tab($eStructureAmap, $date), $text)));

		$this->assertEquals([], $says(), 'un panier que personne n\'a noté retiré dit quelque chose');

		$this->collect($eContract, $eDistribution, $eSubscription);

		$this->assertEquals(['Panier retiré'], $says(), 'le panier retiré ne se dit pas retiré');

		$this->pay($eSubscription, $eDistribution, 1.0);
		$this->setClock(new \DateTimeImmutable($date)->modify('+1 day')->format('Y-m-d').' 08:00:00');

		$this->assertEquals(['Panier retiré'], $says(), 'une vente réglée en partie se dit réglée');

		$this->pay($eSubscription, $eDistribution, 11.5);

		$this->assertEquals(['Panier retiré et réglé', 'Panier retiré'], $says(), 'le panier retiré et réglé ne se dit pas les deux');

		$this->setClock($date.' 20:00:00');

		$this->assertEquals(['Panier retiré'], $says(), 'le jour même, la carte dit réglé en plus de la somme du jour');

		$this->setClock(new \DateTimeImmutable($date)->modify('+1 day')->format('Y-m-d').' 08:00:00');
		$this->collect($eContract, $eDistribution, $eSubscription, 'doCollectCancel');

		$this->assertEquals(['Panier réglé'], $says(), 'un panier dont l\'émargement est annulé se dit encore retiré');

		$this->tune($eContract, ['paymentMode' => Contract::WALLET]);

		$this->assertEquals([], $says(), 'un contrat réglé par la cagnotte dit sa distribution réglée');

	}

	/** Point 3, le panier reporté. */
	public function testAPostponedBasketIsCollectedWithTheOther(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eSubscription, $cDistribution] = $this->memberScene(3);

		$this->tune($eContract, ['absence' => Contract::POSTPONE]);

		$eDistribution = $this->nth($cDistribution, 1);
		$date = $this->getDeliveryDate($eDistribution);

		$this->connect(self::USER);

		// Sans build() : le report est éprouvé par `DistributionPostponeTest`, seul compte ici le panier qu'il amène.
		SubscriptionDistribution::model()
			->whereSubscription($eSubscription)
			->whereDistribution($this->nth($cDistribution, 0))
			->update(['status' => SubscriptionDistribution::ABSENT, 'postponedTo' => $eDistribution]);

		$this->setClock($date.' 18:00:00');
		$this->connect($this->userProducer);
		$this->deliver($eContract, $eDistribution);
		$this->collect($eContract, $eDistribution, $eSubscription);

		$this->assertTrue(str_contains($this->tab($eStructureAmap, $date), 'Panier retiré'), 'les deux paniers retirés ne se disent pas retirés');

		// Le panier reporté laissé seul : la feuille d'un autre jour a pu noter le premier avant le report.
		SubscriptionDistribution::model()
			->whereSubscription($eSubscription)
			->whereDistribution($this->nth($cDistribution, 0))
			->update(['collectedAt' => NULL]);

		$this->assertFalse(str_contains($this->tab($eStructureAmap, $date), 'Panier retiré'), 'le panier reporté qui reste se dit retiré avec l\'autre');

		// Le panier reporté arrive aussi à une date que la souscription ne retient pas, où elle n'a pas de ligne à elle.
		SubscriptionDistribution::model()
			->whereSubscription($eSubscription)
			->whereDistribution($eDistribution)
			->delete();

		$this->assertFalse(str_contains($this->tab($eStructureAmap, $date), 'Panier retiré'), 'le panier reporté seul se dit retiré sans avoir été noté');

		SubscriptionDistribution::model()
			->whereSubscription($eSubscription)
			->whereDistribution($this->nth($cDistribution, 0))
			->update(['collectedAt' => \Clock::datetime()]);

		$this->assertTrue(str_contains($this->tab($eStructureAmap, $date), 'Panier retiré'), 'le panier reporté seul ne se dit pas retiré');

	}

	/** Point 5. */
	public function testTheSecondMemberReadsThePickupOnly(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eSubscription, $cDistribution, $eCustomer] = $this->memberScene(3, 'Alice');

		// Sans build() : la désignation est éprouvée par `SubscriptionInvitationTest`, seul compte ici ce qu'il lit.
		Subscription::model()->update($eSubscription, ['customerSecond' => $eCustomer, 'secondPickup' => Subscription::EITHER]);

		$eDistribution = $this->nth($cDistribution, 0);
		$date = $this->getDeliveryDate($eDistribution);

		$this->setClock($date.' 18:00:00');
		$this->connect($this->userProducer);
		$this->deliver($eContract, $eDistribution);
		$this->collect($eContract, $eDistribution, $eSubscription);
		$this->pay($eSubscription, $eDistribution, 12.5);

		$this->setClock(new \DateTimeImmutable($date)->modify('+1 day')->format('Y-m-d').' 08:00:00');

		$tab = $this->tab($eStructureAmap, $date);

		$this->assertTrue(str_contains($tab, 'Panier retiré'), 'le second adhérent ne lit pas que le panier est retiré');
		$this->assertFalse(str_contains($tab, 'réglé'), 'le second adhérent lit le règlement du titulaire');

	}

	/** Point 6. */
	public function testAnOrderByDateSaysItOnce(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(3, 12.5);
		[$eProductSecond] = $this->orderByDate($eStructureAmap, $eContract);

		$eDistribution = $this->nth($cDistribution, 0);
		$date = $this->getDeliveryDate($eDistribution);

		$eSubscription = $this->engageGrid($eStructureAmap, $eContract, $this->member($eStructureAmap), $ePoint, [
			$eDistribution['id'].'_'.$eProduct['id'] => 1,
			$eDistribution['id'].'_'.$eProductSecond['id'] => 1
		]);

		$this->setClock($date.' 18:00:00');
		$this->connect($this->userProducer);
		$this->deliver($eContract, $eDistribution);
		$this->collect($eContract, $eDistribution, $eSubscription);
		$this->pay($eSubscription, $eDistribution, 17.5);

		$this->setClock(new \DateTimeImmutable($date)->modify('+1 day')->format('Y-m-d').' 08:00:00');

		$this->assertEquals(1, substr_count($this->tab($eStructureAmap, $date), 'Panier retiré et réglé'), 'une commande de deux produits ne se dit pas retirée et réglée une fois');

	}

	/**
	 * L'adhérente qui a son compte, ou, quand un titulaire est nommé, la souscription de ce titulaire et la fiche de
	 * l'adhérente à côté.
	 *
	 * @return array{\structure\Structure, Contract, Subscription, \Collection, \selling\Customer}
	 */
	private function memberScene(int $weeks, ?string $holder = NULL): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene($weeks, 12.5);

		$eCustomer = $this->member($eStructureAmap);
		$eCustomerHolder = ($holder === NULL) ? $eCustomer : $this->customer($eStructureAmap, $holder);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomerHolder, $eProduct, $ePoint, $cDistribution);

		return [$eStructureAmap, $eContract, $eSubscription, $cDistribution, $eCustomer];

	}

	private function member(\structure\Structure $eStructureAmap): \selling\Customer {
		return $this->customer($eStructureAmap, 'Morgane', $this->getUser($this->userEmployee), 'zztest.morgane@example.org');
	}

	private function tab(\structure\Structure $eStructureAmap, ?string $date = NULL): string {

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$html = $this->renderRoute(ltrim(HomeUi::urlDistribution($eStructureAmap, $date), '/'));

		$this->connect($this->userProducer);

		return $html;

	}

	private function collect(Contract $eContract, Distribution $eDistribution, Subscription $eSubscription, string $action = 'doCollect'): void {

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage('amap/sheet:'.$action, [
			'id' => $this->structureFirst,
			'origin' => Contract::PRODUCER,
			'distribution' => $eDistribution['id'],
			'producer' => $this->producer($eContract)['id'],
			'subscription' => $eSubscription['id']
		]), 'témoin : la feuille n\'émarge pas');

	}

	private function pay(Subscription $eSubscription, Distribution $eDistribution, float $amount): void {

		$sale = \selling\Item::model()
			->whereSubscription($eSubscription)
			->whereShopDate($eDistribution['shopDate'])
			->getValue('sale');

		\payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($sale['id']), new \Collection([
			new \payment\Payment(['method' => \payment\MethodLib::getByFqn($this->getStructure($this->structureFirst), \payment\MethodLib::CASH), 'amountIncludingVat' => $amount, 'status' => \payment\Payment::PAID, 'paidAt' => \Clock::date()])
		]));

	}

}
