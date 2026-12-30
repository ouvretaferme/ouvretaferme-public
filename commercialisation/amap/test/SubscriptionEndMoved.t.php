<?php
namespace amap;

/**
 * Un panier déplacé et la fin de sa souscription : résiliation, arrêt accepté, changement de formule signé.
 *
 * Ce qui s'y prouve :
 * 1. un panier avancé reste au contrat dès que la distribution qui le sert est gardée, même si la sienne tombe après
 *    la fin : il a été remis, et la souscription doit ce que sa vente a facturé ;
 * 2. un panier reporté reste au contrat dès que sa distribution est gardée, et la vente de la date qui l'accueille ne
 *    perd que les paniers qui sortent, dans la quantité que la base porte ;
 * 3. une vente qui ne perd rien ne retient pas le geste, même livrée ; une vente livrée qui perd un panier le refuse ;
 * 4. le panneau « Résilier », celui de l'arrêt, la carte de la demande et la fiche du brouillon annoncent ce que le geste
 *    écrit, avec le jour du panier reporté qui se sert encore après la fin ;
 * 5. un panier déduit, que plus rien ne sert, suit sa propre date ;
 * 6. une demande ne part pas d'une distribution dont le panier est servi plus tôt : l'arrêt n'y retirerait rien, et la
 *    nouvelle formule n'y servirait personne ;
 * 7. un changement de formule laisse le panier avancé à l'ancienne souscription, à son prix, et la nouvelle le compte
 *    parmi les absences d'avant elle ; cette absence ne s'annule plus, sa date étant à la nouvelle formule ;
 * 8. un panier reporté dont la distribution est annulée passe à la nouvelle formule, et aucune demande ne part d'une
 *    distribution annulée.
 *
 * Décor : `SubscriptionFixtureTest`, une saison de 20 semaines à 12,50 € le panier réglée par la cagnotte, l'absence
 * reportée, et la souscription d'Agathe, reliée au compte salarié du décor. Les distributions se citent par leur rang,
 * le premier étant 0.
 *
 * Lancement : dev/test package=amap file=SubscriptionEndMoved
 */
class SubscriptionEndMovedTest extends SubscriptionFixtureTest {

	private array $devSendOnly = [];

	public function setUp(): void {

		parent::setUp();

		// Aucun courriel réel : la demande, l'accord et la signature écrivent aux deux parties.
		$this->devSendOnly = \mail\MailSetting::$devSendOnly;
		\mail\MailSetting::$devSendOnly = [];

	}

	public function tearDown(): void {

		\mail\MailSetting::$devSendOnly = $this->devSendOnly;

		parent::tearDown();

	}

	public function testAnAdvancedBasketStaysInTheTerminatedSeason(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, , $cDistribution] = $this->movedScene(from: 3, to: 2);

		$this->sell($eContract, $this->nth($cDistribution, 2));

		$this->assertEquals([2.0, 25.0], $this->saleAt($eSubscription, $this->nth($cDistribution, 2)), 'témoin : la vente du rang 2 ne porte pas le panier avancé');

		$canceled = $this->canceled($eSubscription, $this->nth($cDistribution, 2));

		$this->assertEquals([4, 50.0, []], [$canceled['billedLeft'], $canceled['amountAfter'], $canceled['cSaleBlocking']->getIds()], 'le panneau retire le panier avancé que la vente du rang 2 sert');

		$this->terminate($eSubscription, $this->nth($cDistribution, 2));

		$this->assertEquals([0, 1, 2, 3], $this->ranks($eSubscription, $cDistribution), 'la résiliation retire le panier avancé');
		$this->assertEquals(50.0, $this->amount($eSubscription), 'le montant n\'est pas celui que le panneau annonçait');
		$this->assertEquals([2.0, 25.0], $this->saleAt($eSubscription, $this->nth($cDistribution, 2)), 'la vente du rang 2 a changé');

	}

	/** La vente de la distribution qui accueille le panier n'est pas née quand la souscription prend fin. */
	public function testAnAdvancedBasketIsStillServedAfterTheTermination(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, , $cDistribution] = $this->movedScene(from: 5, to: 4);

		$this->terminate($eSubscription, $this->nth($cDistribution, 4));

		$this->assertEquals([[0, 1, 2, 3, 4, 5], 75.0], [$this->ranks($eSubscription, $cDistribution), $this->amount($eSubscription)], 'la résiliation retire le panier avancé');

		$this->sell($eContract, $this->nth($cDistribution, 4));

		$this->assertEquals([2.0, 25.0], $this->saleAt($eSubscription, $this->nth($cDistribution, 4)), 'la vente du rang 4 ne sert pas le panier avancé');

	}

	/** Les deux dates du panier tombent après la fin : il sort, et la vente née d'avance se vide. */
	public function testAMovedBasketLeavesWhenBothItsDatesFollowTheEnd(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, , $cDistribution] = $this->movedScene(from: 6, to: 5);

		$this->sell($eContract, $this->nth($cDistribution, 5));

		$this->assertEquals([2.0, 25.0], $this->saleAt($eSubscription, $this->nth($cDistribution, 5)), 'témoin : la vente du rang 5 ne porte pas les deux paniers');

		$this->assertEquals([5, 62.5], array_values(array_intersect_key($this->canceled($eSubscription, $this->nth($cDistribution, 4)), ['billedLeft' => TRUE, 'amountAfter' => TRUE])), 'le panneau garde un panier servi après la fin');

		$this->terminate($eSubscription, $this->nth($cDistribution, 4));

		$this->assertEquals([[0, 1, 2, 3, 4], 62.5], [$this->ranks($eSubscription, $cDistribution), $this->amount($eSubscription)], 'le panier servi après la fin reste au contrat');
		$this->assertEquals(NULL, $this->saleAt($eSubscription, $this->nth($cDistribution, 5)), 'la vente du rang 5 garde une ligne de la souscription');

	}

	public function testTheHostSaleOnlyLosesTheBasketsThatLeave(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, , $cDistribution] = $this->movedScene(from: 2, to: 5);

		$this->sell($eContract, $this->nth($cDistribution, 5));

		$this->assertEquals([2.0, 25.0], $this->saleAt($eSubscription, $this->nth($cDistribution, 5)), 'témoin : la vente du rang 5 ne porte pas les deux paniers');

		$canceled = $this->canceled($eSubscription, $this->nth($cDistribution, 3));

		$this->assertEquals(
			[4, 50.0, [$this->getDeliveryDate($this->nth($cDistribution, 5))], []],
			[$canceled['billedLeft'], $canceled['amountAfter'], $canceled['postponed'], $canceled['cSaleBlocking']->getIds()],
			'le panneau n\'annonce pas le panier reporté qui se sert encore'
		);

		$this->terminate($eSubscription, $this->nth($cDistribution, 3));

		$this->assertEquals([[0, 1, 2, 3], 50.0], [$this->ranks($eSubscription, $cDistribution), $this->amount($eSubscription)], 'la saison n\'est pas celle que le panneau annonçait');
		$this->assertEquals([1.0, 12.5], $this->saleAt($eSubscription, $this->nth($cDistribution, 5)), 'la vente du rang 5 ne garde pas le panier reporté');

		$this->sell($eContract, $this->nth($cDistribution, 5));

		$this->assertEquals([1.0, 12.5], $this->saleAt($eSubscription, $this->nth($cDistribution, 5)), 'la création des ventes sert le panier reporté une seconde fois');

	}

	/** Livrée, la vente à deux paniers en perdrait un : la fin se refuse, et le panneau la nomme avant le geste. */
	public function testADeliveredSaleThatLosesABasketRefusesTheEnd(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, , $cDistribution] = $this->movedScene(from: 2, to: 5);

		$eDistribution = $this->nth($cDistribution, 5);

		$this->sell($eContract, $eDistribution);
		$this->deliver($eSubscription, $eDistribution);

		$canceled = $this->canceled($eSubscription, $this->nth($cDistribution, 3));

		$this->assertEquals($this->sales($eSubscription, $eDistribution)->getIds(), $canceled['cSaleBlocking']->getIds(), 'le panneau ne nomme pas la vente livrée');

		$this->connect($this->userProducer);

		$action = $this->executePageAction('amap/subscription:doCancel', ['id' => $eSubscription['id'], 'canceledBy' => Subscription::PRODUCER, 'endAt' => $this->getDeliveryDate($this->nth($cDistribution, 3)), 'canceledReason' => '']);

		$this->assertEquals(['Subscription::endAt.sales'], array_column($action->getFailWatch()->format(), 0), 'la vente livrée laisse passer la résiliation');
		$this->assertEquals([20, 2.0], [count($this->ranks($eSubscription, $cDistribution)), $this->saleAt($eSubscription, $eDistribution)[0]], 'le refus a écrit');

	}

	/**
	 * La date d'accueil n'est pas retenue par Agathe : sa vente ne porte que le panier reporté, qui reste. Livrée, elle
	 * ne retient donc rien. Seul le report d'une livraison par le producteur mène un panier sur une telle date, et le
	 * décor écrit la ligne qu'il laisse.
	 */
	public function testADeliveredSaleThatLosesNothingLetsTheEndPass(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, , $cDistribution] = $this->endScene(without: 5);

		$eDistribution = $this->nth($cDistribution, 5);

		$eSubscriptionDistribution = $this->lineAt($eSubscription, $this->nth($cDistribution, 2));
		$eSubscriptionDistribution['status'] = SubscriptionDistribution::ABSENT;
		$eSubscriptionDistribution['postponedTo'] = $eDistribution;
		SubscriptionDistributionLib::update($eSubscriptionDistribution, ['status', 'postponedTo']);

		$this->sell($eContract, $eDistribution);
		$this->deliver($eSubscription, $eDistribution);

		$this->assertEquals([1.0, 12.5], $this->saleAt($eSubscription, $eDistribution), 'témoin : la vente du rang 5 ne porte pas le seul panier reporté');
		$this->assertEquals([], $this->canceled($eSubscription, $this->nth($cDistribution, 3))['cSaleBlocking']->getIds(), 'le panneau nomme une vente qui ne perd rien');

		$this->terminate($eSubscription, $this->nth($cDistribution, 3));

		$this->assertEquals([[0, 1, 2, 3], 50.0], [$this->ranks($eSubscription, $cDistribution), $this->amount($eSubscription)], 'la saison ne garde pas ses quatre paniers');
		$this->assertEquals([1.0, 12.5], $this->saleAt($eSubscription, $eDistribution), 'la vente livrée a changé');

	}

	/**
	 * Le dernier panier est avancé au rang 18, que le bureau annule puis rétablit : sans distribution après elle, il est
	 * déduit. Il garde sa date d'accueil pour la trace, et rien ne le sert plus avant la fin.
	 */
	public function testADeductedBasketLeavesWithItsOwnDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, , $cDistribution] = $this->movedScene(from: 19, to: 18);

		$this->connect(self::USER);

		foreach(['amap/distribution:doCancelCollection', 'amap/distribution:doRestoreCollection'] as $route) {
			$this->assertEquals([\ReloadAction::class, NULL], $this->executePage($route, ['ids' => [$this->nth($cDistribution, 18)['id']]]), 'témoin : le rang 18 ne s\'annule pas ou ne se rétablit pas');
		}

		$eSubscriptionDistribution = $this->lineAt($eSubscription, $this->nth($cDistribution, 19));

		$this->assertEquals([SubscriptionDistribution::DEDUCTED, $this->nth($cDistribution, 18)['id']], [$eSubscriptionDistribution['status'], $eSubscriptionDistribution['postponedTo']['id']], 'témoin : le panier avancé n\'est pas déduit');

		$this->terminate($eSubscription, $this->nth($cDistribution, 18));

		$this->assertEquals(range(0, 18), $this->ranks($eSubscription, $cDistribution), 'la résiliation garde un panier déduit d\'après elle');

	}

	/** La fiche ouverte tient une quantité que le producteur a pu changer depuis : la vente ne perd que celle de la base. */
	public function testTheQuantityLostIsTheOneOfTheDatabase(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, , $cDistribution] = $this->movedScene(from: 2, to: 5);

		$this->sell($eContract, $this->nth($cDistribution, 5));

		$eSubscriptionStale = $this->read($eSubscription);
		$eSubscriptionStale['number'] = 3.0;

		SubscriptionLib::cancel($eSubscriptionStale, ['endAt' => $this->getDeliveryDate($this->nth($cDistribution, 3)), 'canceledReason' => '', 'canceledBy' => Subscription::PRODUCER]);

		$this->assertEquals([1.0, 12.5], $this->saleAt($eSubscription, $this->nth($cDistribution, 5)), 'la vente perd la quantité que la fiche ouverte tenait');

	}

	public function testAnAcceptedStopKeepsTheAdvancedBasket(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, , $cDistribution] = $this->movedScene(from: 5, to: 2);

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 2)).' 08:00:00');
		$this->sell($eContract, $this->nth($cDistribution, 2));

		$eSubscriptionRequest = $this->requested($eSubscription, ['type' => SubscriptionRequest::STOP, 'distribution' => $this->nth($cDistribution, 3)['id']]);

		$eSubscriptionRequestRead = $this->prepared($eSubscriptionRequest);

		$this->assertEquals(
			[$this->getDeliveryDate($this->nth($cDistribution, 3)), 16, 50.0, 200.0],
			[$eSubscriptionRequestRead['eDistributionFirst']['shopDate']['deliveryDate'], $eSubscriptionRequestRead['basketsAfter'], $eSubscriptionRequestRead['amountSeasonCanceled'], $eSubscriptionRequestRead['amountDeducted']],
			'la carte de l\'arrêt retire le panier avancé'
		);

		$this->accept($eSubscriptionRequest);

		$this->assertEquals([[0, 1, 2, 5], 50.0], [$this->ranks($eSubscription, $cDistribution), $this->amount($eSubscription)], 'l\'arrêt n\'écrit pas ce que la carte annonçait');
		$this->assertEquals([2.0, 25.0], $this->saleAt($eSubscription, $this->nth($cDistribution, 2)), 'la vente du rang 2 a changé');

	}

	/** Le dernier panier est servi au rang 17 : le rang 19 ne se propose pas, et rien ne se retire plus au jour du rang 18. */
	public function testAStopStartsWhereABasketStillLeaves(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, , $cDistribution] = $this->movedScene(from: 19, to: 17);

		$eProducer = $this->producer($eContract);

		$this->requested($eSubscription, ['type' => SubscriptionRequest::STOP, 'distribution' => $this->nth($cDistribution, 17)['id']]);

		$ranks = fn(): array => $this->ranksOf(SubscriptionRequestLib::getNewStop($this->read($eSubscription))['cDistributionOpen'], $cDistribution);

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 15)).' 08:00:00');

		SubscriptionRequestLib::fillWaitingByProducers(new \Collection([$eProducer['id'] => $eProducer]));

		$this->assertEquals([[16, 17, 18], 1], [$ranks(), $eProducer['requestsWaiting']], 'le panneau propose la date d\'un panier servi plus tôt, ou la demande n\'attend pas');

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 18)).' 08:00:00');

		SubscriptionRequestLib::fillWaitingByProducers(new \Collection([$eProducer['id'] => $eProducer]));

		$this->assertEquals([[], 0], [$ranks(), $eProducer['requestsWaiting']], 'le panneau propose un arrêt qui ne retirerait rien, ou la demande attend encore');

	}

	/** Deux paniers reportés au même jour donnaient deux lignes identiques, lues comme un doublon. */
	public function testTheBasketsServedTheSameDayTakeOneRow(): void {

		$this->assertEquals(
			[['Panier reporté', 'servi le 18/02/2027'], ['Paniers reportés', '2 paniers, servis le 25/02/2027']],
			SubscriptionRequestUi::getPostponedServed(['2027-02-18', '2027-02-25', '2027-02-25'])
		);
		$this->assertEquals([], SubscriptionRequestUi::getPostponedServed([]), 'une ligne s\'écrit sans panier reporté');

	}

	public function testAnAcceptedStopLeavesThePostponedBasketInItsSale(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, , $cDistribution] = $this->movedScene(from: 2, to: 6);

		$this->sell($eContract, $this->nth($cDistribution, 6));

		$eSubscriptionRequest = $this->requested($eSubscription, ['type' => SubscriptionRequest::STOP, 'distribution' => $this->nth($cDistribution, 4)['id']]);

		// La demande ouverte tient une quantité que le producteur a pu changer depuis.
		$eSubscriptionRequestStale = $this->prepared($eSubscriptionRequest);

		// La cagnotte ne se lit que pour le panneau de l'adhérent (`stop`)
		$eSubscriptionRequestStale['wallet'] = FALSE;

		$served = 'servi le '.\util\DateUi::numeric($this->getDeliveryDate($this->nth($cDistribution, 6)), \util\DateUi::DATE);

		$this->assertEquals([$this->getDeliveryDate($this->nth($cDistribution, 6))], $eSubscriptionRequestStale['postponed'], 'la demande tait le panier reporté qui se sert encore après la fin');
		$this->assertTrue(str_contains(new SubscriptionRequestUi()->stop($eSubscriptionRequestStale)->body, $served), 'l\'adhérent ne lit pas dans son arrêt le panier qui l\'attend encore');
		$this->assertTrue(str_contains(new SubscriptionRequestUi()->getProducer(new \Collection([$eSubscriptionRequestStale])), $served), 'le producteur ne lit pas sur la demande le panier qu\'il doit encore');

		$eSubscriptionRequestStale['subscription']['number'] = 3.0;

		SubscriptionRequestLib::accept($eSubscriptionRequestStale);

		$this->assertEquals([[0, 1, 2, 3], 50.0], [$this->ranks($eSubscription, $cDistribution), $this->amount($eSubscription)], 'l\'arrêt ne garde pas les quatre premiers rangs');
		$this->assertEquals([1.0, 12.5], $this->saleAt($eSubscription, $this->nth($cDistribution, 6)), 'la vente du rang 6 ne garde pas le seul panier reporté');

	}

	/**
	 * La demande est acceptée, puis le panier du rang 5 avancé au rang 2, et la signature vient le jour où il est servi :
	 * la nouvelle formule part du rang 3, et le rang 5 reste à l'ancienne, au prix de sa vente.
	 */
	public function testASignedChangeLeavesTheAdvancedBasketToTheOldFormula(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eProductOther, $cDistribution] = $this->endScene();

		$eSubscriptionNew = $this->changed($eSubscription, $eProductOther);

		$this->move($eSubscription, $this->nth($cDistribution, 5), $this->nth($cDistribution, 2));

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 2)).' 08:00:00');
		$this->sell($eContract, $this->nth($cDistribution, 2));

		$eSubscriptionRequest = SubscriptionRequestLib::getAcceptedForSignature($this->read($eSubscriptionNew));

		$this->assertEquals(
			[$this->getDeliveryDate($this->nth($cDistribution, 3)), 210.0],
			[$eSubscriptionRequest['eDistributionFirst']['shopDate']['deliveryDate'], $eSubscriptionRequest['change']['amountSeason']],
			'la carte de la signature compte le panier avancé à la nouvelle formule'
		);

		$this->sign($eSubscriptionNew);

		$this->assertEquals([[0, 1, 2, 5], 50.0], [$this->ranks($eSubscription, $cDistribution), $this->amount($eSubscription)], 'l\'ancienne souscription perd le panier avancé que sa vente a servi');
		$this->assertEquals([[3, 4, ...range(6, 19)], 160.0], [$this->ranks($eSubscriptionNew, $cDistribution), $this->amount($eSubscriptionNew)], 'la nouvelle formule porte un panier servi avant elle');
		$this->assertEquals([2.0, 25.0], $this->saleAt($eSubscription, $this->nth($cDistribution, 2)), 'la vente du rang 2 a changé');
		$this->assertEquals([1, $this->getDeliveryDate($this->nth($cDistribution, 3))], [$this->read($eSubscriptionNew)['absencesSigned'], $this->read($eSubscriptionNew)['startAt']], 'l\'absence du rang 5 ne suit pas l\'adhérent');

	}

	/**
	 * Les rangs 3 et 5 sont avancés au rang 2. Le brouillon garde leurs lignes jusqu'à sa signature, l'adhérent pouvant
	 * encore annuler ses absences. Accepté quand la vente du rang 2 est née, il commence au rang 4, le premier où il
	 * sert un panier, et n'annonce que ce que sa signature engagera.
	 */
	public function testTheDraftOfAChangeDoesNotCountABasketServedBeforeIt(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eProductOther, $cDistribution] = $this->movedScene(from: 3, to: 2);

		$this->move($eSubscription, $this->nth($cDistribution, 5), $this->nth($cDistribution, 2));

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 2)).' 08:00:00');
		$this->sell($eContract, $this->nth($cDistribution, 2));

		$eSubscriptionNew = $this->read($this->changed($eSubscription, $eProductOther));

		$this->assertEquals($this->getDeliveryDate($this->nth($cDistribution, 4)), $eSubscriptionNew['startAt'], 'la nouvelle formule commence un jour où elle ne sert rien');

		$cSubscriptionDistribution = SubscriptionDistributionLib::getBySubscription($eSubscriptionNew);
		SubscriptionDistributionLib::fillInContract($eSubscriptionNew, $cSubscriptionDistribution);

		[, $cSubscriptionDistributionSigned] = SubscriptionLib::fillAmountsSigned($eSubscriptionNew, $cSubscriptionDistribution);

		$this->assertEquals(15, $cSubscriptionDistributionSigned->count(), 'le brouillon annonce un panier servi avant lui');

		$this->sign($eSubscriptionNew);

		$this->assertEquals([[0, 1, 2, 3, 5], [4, ...range(6, 19)]], [$this->ranks($eSubscription, $cDistribution), $this->ranks($eSubscriptionNew, $cDistribution)], 'la signature n\'engage pas ce que le brouillon annonçait');

	}

	/** Le panier du rang 2 est reporté au rang 6, dont la vente est née d'avance : elle ne perd que le panier du rang 6. */
	public function testASignedChangeLeavesThePostponedBasketInItsSale(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eProductOther, $cDistribution] = $this->movedScene(from: 2, to: 6);

		$eSubscriptionNew = $this->changed($eSubscription, $eProductOther);

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 2)).' 08:00:00');
		$this->sell($eContract, $this->nth($cDistribution, 6));

		$this->connect($this->userEmployee);

		// La fiche ouverte tient une quantité que le producteur a pu changer depuis.
		$eSubscriptionRequestStale = SubscriptionRequestLib::getAcceptedForSignature($eSubscriptionNew);
		$eSubscriptionRequestStale['subscription']['number'] = 3.0;

		SubscriptionRequestLib::sign($eSubscriptionRequestStale, $eSubscriptionNew, $this->consent());

		$this->assertEquals([[0, 1, 2], 37.5], [$this->ranks($eSubscription, $cDistribution), $this->amount($eSubscription)], 'l\'ancienne souscription ne garde pas ses trois premiers rangs');
		$this->assertEquals([1.0, 12.5], $this->saleAt($eSubscription, $this->nth($cDistribution, 6)), 'la vente du rang 6 ne garde pas le panier reporté de l\'ancienne formule');

		$this->sell($eContract, $this->nth($cDistribution, 6));

		$this->assertEquals([[1.0, 12.5], [1.0, 10.0]], [$this->saleAt($eSubscription, $this->nth($cDistribution, 6)), $this->saleAt($eSubscriptionNew, $this->nth($cDistribution, 6))], 'le rang 6 ne sert pas un panier de chaque formule');

	}

	/** Le panier du rang 4 est reporté au rang 6, puis le bureau annule le rang 4 : la nouvelle formule sert ce panier au rang 6. */
	public function testASignedChangeServesTheBasketWhoseDateIsCanceled(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eProductOther, $cDistribution] = $this->movedScene(from: 4, to: 6);

		$this->cancel($this->nth($cDistribution, 4));

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 2)).' 08:00:00');

		$eSubscriptionNew = $this->changed($eSubscription, $eProductOther);
		$eSubscriptionRequest = SubscriptionRequestLib::getAcceptedForSignature($this->read($eSubscriptionNew));

		$this->assertEquals(
			[$this->getDeliveryDate($this->nth($cDistribution, 3)), 207.5],
			[$eSubscriptionRequest['eDistributionFirst']['shopDate']['deliveryDate'], $eSubscriptionRequest['change']['amountSeason']],
			'témoin : la carte de la signature ne compte pas le panier reporté'
		);

		$this->sign($eSubscriptionNew);

		$this->assertEquals([[0, 1, 2], 37.5], [$this->ranks($eSubscription, $cDistribution), $this->amount($eSubscription)], 'l\'ancienne souscription garde un panier de la nouvelle');
		$this->assertEquals([range(3, 19), 170.0], [$this->ranks($eSubscriptionNew, $cDistribution), $this->amount($eSubscriptionNew)], 'la nouvelle formule perd le panier dont la distribution est annulée');

		$this->sell($eContract, $this->nth($cDistribution, 6));

		$this->assertEquals([2.0, 20.0], $this->saleAt($eSubscriptionNew, $this->nth($cDistribution, 6)), 'le rang 6 ne sert pas le panier reporté');

	}

	/** L'annulation tombe entre l'accord du producteur et la signature de l'adhérent. */
	public function testADraftKeepsTheBasketWhoseDateIsCanceledBeforeItsSignature(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, $eProductOther, $cDistribution] = $this->endScene();

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 2)).' 08:00:00');

		$eSubscriptionNew = $this->changed($eSubscription, $eProductOther);

		$this->move($eSubscription, $this->nth($cDistribution, 4), $this->nth($cDistribution, 6));
		$this->cancel($this->nth($cDistribution, 4));

		$this->sign($eSubscriptionNew);

		$this->assertEquals([range(3, 19), 170.0], [$this->ranks($eSubscriptionNew, $cDistribution), $this->amount($eSubscriptionNew)], 'la signature perd le panier annulé depuis l\'accord');

	}

	/** La première distribution qui vient est annulée, son panier reporté : un changement et un arrêt partent de la suivante. */
	public function testARequestDoesNotStartOnACanceledDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, $eProductOther, $cDistribution] = $this->movedScene(from: 3, to: 6);

		$this->cancel($this->nth($cDistribution, 3));

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 2)).' 08:00:00');

		$eSubscriptionRequest = $this->prepared($this->requested($eSubscription, ['product' => $eProductOther['id'], 'parts' => '1']));

		$this->assertEquals($this->getDeliveryDate($this->nth($cDistribution, 4)), $eSubscriptionRequest['eDistributionFirst']['shopDate']['deliveryDate'], 'la demande part d\'une distribution annulée');
		$this->assertEquals(range(4, 19), $this->ranksOf($eSubscriptionRequest['cDistributionOpen'], $cDistribution), 'l\'arrêt propose une distribution annulée');

	}

	/** Le producteur annule lui-même sa livraison du rang 3, que la distribution garde : la demande part de la suivante. */
	public function testARequestDoesNotStartOnADeliveryTheProducerCanceled(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eProductOther, $cDistribution] = $this->movedScene(from: 3, to: 6);

		// Sans `cancelDelivery()` : seul l'état compte ici
		DistributionHolder::model()
			->whereDistribution($this->nth($cDistribution, 3))
			->whereProducer($eContract['producer'])
			->update(['status' => DistributionHolder::CANCELED]);

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 2)).' 08:00:00');

		$eSubscriptionRequest = $this->prepared($this->requested($eSubscription, ['product' => $eProductOther['id'], 'parts' => '1']));

		$this->assertEquals($this->getDeliveryDate($this->nth($cDistribution, 4)), $eSubscriptionRequest['eDistributionFirst']['shopDate']['deliveryDate'], 'la demande part d\'une livraison annulée');

	}

	/** Le panier du rang 5, avancé au rang 2, reste à l'ancienne formule : son absence ne s'annule plus, le rang 5 est à la nouvelle. */
	public function testAnAbsenceAfterTheEndIsNotCanceled(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eProductOther, $cDistribution] = $this->movedScene(from: 5, to: 2);

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 2)).' 08:00:00');
		$this->sell($eContract, $this->nth($cDistribution, 2));

		$this->assertTrue($this->lineAt($eSubscription, $this->nth($cDistribution, 5))->acceptKeep(), 'témoin : l\'absence ne s\'annule pas avant le changement');

		$this->sign($this->changed($eSubscription, $eProductOther));

		$this->assertFalse($this->lineAt($eSubscription, $this->nth($cDistribution, 5))->acceptKeep(), 'l\'absence s\'annule après la fin de la souscription');

	}

	/** La souscription d'Agathe, le panier d'un rang déplacé à un autre par son geste d'absence. */
	private function movedScene(int $from, int $to): array {

		$scene = $this->endScene();

		[, $eSubscription, , $cDistribution] = $scene;

		$this->move($eSubscription, $this->nth($cDistribution, $from), $this->nth($cDistribution, $to));

		return $scene;

	}

	/** Le bureau annule cette distribution. */
	private function cancel(Distribution $eDistribution): void {

		$this->connect(self::USER);

		DistributionLib::cancelCollection(DistributionLib::getByIds([$eDistribution['id']]));

	}

	private function move(Subscription $eSubscription, Distribution $eDistribution, Distribution $eDistributionHost): void {

		$this->connect($this->userProducer);

		SubscriptionDistributionLib::absent($this->lineAt($eSubscription, $eDistribution), ['postponedTo' => (string)$eDistributionHost['id']]);

	}

	/** Le contrat, la souscription d'Agathe sur toutes ses distributions, ou toutes sauf un rang, et une seconde formule à 10 €. */
	private function endScene(?int $without = NULL): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(weeks: 20, privatePrice: 12.5);

		$this->tune($eContract, ['paymentMode' => Contract::WALLET]);

		$eProductOther = $this->formula($eContract, 10.0);

		$cDistributionKept = ($without === NULL) ? $cDistribution : $cDistribution->find(fn(Distribution $eDistribution) => $eDistribution->is($this->nth($cDistribution, $without)) === FALSE);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe', $this->getUser($this->userEmployee)), $eProduct, $ePoint, $cDistributionKept);

		return [
			ContractLib::getById($eContract['id'], Contract::getSelection()),
			$this->read($eSubscription),
			$this->inStructure($eProductOther['structure'], fn() => \product\ProductLib::getById($eProductOther['id'])),
			$cDistribution
		];

	}

	private function read(Subscription $eSubscription): Subscription {
		return SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection());
	}

	private function lineAt(Subscription $eSubscription, Distribution $eDistribution): SubscriptionDistribution {

		return SubscriptionDistribution::model()
			->select(SubscriptionDistribution::getSelection())
			->whereSubscription($eSubscription)
			->whereDistribution($eDistribution)
			->get();

	}

	private function sell(Contract $eContract, Distribution $eDistribution): void {

		$this->connect($this->userProducer);

		SaleLib::createByDistribution($this->producer($eContract), $eDistribution);

	}

	private function deliver(Subscription $eSubscription, Distribution $eDistribution): void {

		$this->connect($this->userProducer);

		$this->updatePreparationStatus($this->sales($eSubscription, $eDistribution)->first(), \selling\Sale::DELIVERED);

	}

	private function sales(Subscription $eSubscription, Distribution $eDistribution): \Collection {
		return SaleLib::getBySubscriptionAndDistributions($eSubscription, new \Collection([$eDistribution]));
	}

	/** La quantité et le prix des lignes que la vente de cette distribution porte pour la souscription, `NULL` sans aucune. */
	private function saleAt(Subscription $eSubscription, Distribution $eDistribution): ?array {

		$cSale = $this->sales($eSubscription, $eDistribution);

		if($cSale->empty()) {
			return NULL;
		}

		$cItem = $cSale->first()['cItemSubscription'];

		return [$cItem->sum('number'), $cItem->sum('price')];

	}

	/** Ce que le panneau « Résilier » du producteur annonce pour cette dernière distribution. */
	private function canceled(Subscription $eSubscription, Distribution $eDistribution): array {

		$this->connect($this->userProducer);

		return $this->viewData('amap/subscription:cancel', ['id' => $eSubscription['id'], 'origin' => Subscription::PRODUCER, 'endAt' => $this->getDeliveryDate($eDistribution)])->e['canceled'];

	}

	private function terminate(Subscription $eSubscription, Distribution $eDistribution): void {

		$this->connect($this->userProducer);

		$this->assertEquals(
			[\ReloadAction::class, NULL],
			$this->executePage('amap/subscription:doCancel', ['id' => $eSubscription['id'], 'canceledBy' => Subscription::PRODUCER, 'endAt' => $this->getDeliveryDate($eDistribution), 'canceledReason' => '']),
			'la résiliation est refusée'
		);

	}

	/** La demande qu'Agathe pose depuis sa fiche. */
	private function requested(Subscription $eSubscription, array $input): SubscriptionRequest {

		$this->connect($this->userEmployee);

		$this->assertEquals([\RedirectAction::class, NULL], $this->executePage('amap/subscriptionRequest:doCreate', ['subscription' => $eSubscription['id']] + $input), 'la demande est refusée');

		return $this->readRequest(SubscriptionRequestLib::getWaitingBySubscription($eSubscription));

	}

	private function readRequest(SubscriptionRequest $eSubscriptionRequest): SubscriptionRequest {
		return SubscriptionRequestLib::getById($eSubscriptionRequest['id'], SubscriptionRequest::getSelection());
	}

	/** La demande avec les chiffres que sa carte montre au producteur. */
	private function prepared(SubscriptionRequest $eSubscriptionRequest): SubscriptionRequest {

		$this->connect($this->userProducer);

		$eSubscriptionRequestRead = $this->readRequest($eSubscriptionRequest);

		SubscriptionRequestLib::prepareChange($eSubscriptionRequestRead);

		return $eSubscriptionRequestRead;

	}

	private function accept(SubscriptionRequest $eSubscriptionRequest): void {

		$this->connect($this->userProducer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionRequest:doAccept', ['id' => $eSubscriptionRequest['id']]), 'l\'accord est refusé');

	}

	/** Le brouillon que l'accord d'un changement vers cette formule ouvre. */
	private function changed(Subscription $eSubscription, \product\Product $eProduct): Subscription {

		$eSubscriptionRequest = $this->requested($eSubscription, ['product' => $eProduct['id'], 'parts' => '1']);

		$this->accept($eSubscriptionRequest);

		return $this->read($this->readRequest($eSubscriptionRequest)['subscriptionNew']);

	}

	private function sign(Subscription $eSubscriptionNew): void {

		$this->connect($this->userEmployee);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscription:doSign', ['id' => $eSubscriptionNew['id']] + $this->consent()), 'la signature est refusée');

	}

	/** Les rangs des distributions que la souscription garde. */
	private function ranks(Subscription $eSubscription, \Collection $cDistribution): array {
		return $this->ranksOf(SubscriptionDistributionLib::getBySubscription($eSubscription)->getColumnCollection('distribution'), $cDistribution);
	}

	private function ranksOf(\Collection $cDistributionRead, \Collection $cDistribution): array {

		$ranks = array_map(fn(int $id) => array_search($id, $cDistribution->getIds(), TRUE), $cDistributionRead->getIds());
		sort($ranks);

		return $ranks;

	}

	/** Le montant de la souscription sur les distributions qu'elle garde. */
	private function amount(Subscription $eSubscription): float {

		$eSubscriptionRead = $this->read($eSubscription);

		SubscriptionDistributionLib::fillAmountsBySubscriptions(new \Collection([$eSubscriptionRead['id'] => $eSubscriptionRead]));

		return round($eSubscriptionRead['amount'], 2);

	}

}
?>
