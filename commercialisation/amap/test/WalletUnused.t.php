<?php
namespace amap;

/**
 * L'argent qui reste en cagnotte quand plus aucun contrat ne s'y règle : un contrat passé à un autre mode de
 * règlement, ou une seule souscription.
 *
 * Ce qui s'y prouve :
 * 1. la cagnotte garde son rang chez le producteur, à part de « À rendre », et « Rendre » va jusqu'au solde ;
 * 2. le contrat remis en cagnotte retrouve sa cagnotte comme avant ;
 * 3. une souscription qui déroge seule laisse son argent, celle qui garde la cagnotte n'en laisse pas ;
 * 4. la cagnotte qu'une autre AMAP du même producteur règle encore ne se rend pas ici ;
 * 5. un solde passé sous zéro se lit en retard, et « Créditer » s'ouvre au producteur, pas au bureau ;
 * 6. ce qu'une vente livrée demande encore à la cagnotte ne se rend pas ;
 * 7. un trop-versé d'échéances reste à rendre, une seule fois ;
 * 8. l'adhérent lit son solde dans ses règlements, sans recharge ni demande, et rien d'une cagnotte vide ;
 * 9. avant le changement de règlement, l'écran compte les adhérents et l'argent concernés ;
 * 10. le bureau ne lit pas ces cagnottes ;
 * 11. les deux pages Règlements s'ouvrent et portent le solde, chez le producteur et chez l'adhérent ;
 * 12. une cagnotte qu'aucun contrat ne règle n'en nomme aucun, même en retard, et un trop-versé garde le sien ;
 * 13. l'argent de la cagnotte n'est pas annoncé avant qu'un autre règlement soit choisi ;
 * 14. au producteur qui quitte l'AMAP, ce que ses souscriptions en cours ne prendront pas est à rendre, sauf la
 *     cagnotte qui règle aussi une autre de ses AMAP ;
 * 15. le référent, qui ouvre les réglages du contrat, n'y lit pas l'argent des cagnottes, que le bureau y lit.
 *
 * Décor : `WalletOverpaidFixture`, huit distributions à 10 €.
 *
 * Lancement : dev/test package=amap file=WalletUnused
 */
class WalletUnusedTest extends WalletOverpaidFixtureTest {

	const UNUSED = [0.0, [['unused', NULL]]];

	public function init(): void {

		parent::init();

		$this->seedAmapBlank();

	}

	public function testAnInvoicedContractLeavesItsWalletToTheProducer(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription] = $this->walletScene(50.0);

		$before = $this->toReturn($eContract, $eSubscription);
		$this->assertEquals([0.0, [['nothing', NULL]]], $before, 'témoin : la cagnotte du contrat n\'est pas rangée sans rien à régler');

		$this->tune($eContract, ['paymentMode' => Contract::INVOICE, 'invoicing' => Contract::MONTHLY]);

		$this->assertEquals(self::UNUSED, $this->toReturn($eContract, $eSubscription), 'les 50 € disparaissent quand le contrat passe à la facture');
		$this->assertTrue(str_contains($this->history($eContract, $eSubscription), $this->money(50.0)), 'l\'historique ne dit pas le solde');
		$this->assertFalse(str_contains($this->history($eContract, $eSubscription), s("à rendre")), 'l\'historique dit une somme à rendre');

		$this->assertEquals([\FailAction::class, 'WalletRefund::amount.tooMuch'], $this->refund($eContract, $eSubscription, '50.01'), '« Rendre » dépasse le solde libre');
		$this->assertEquals([50.0, 0.0, 50.0], $this->shares($eSubscription), 'un montant refusé est sorti de la cagnotte');

		$this->assertEquals([\ReloadAction::class, NULL], $this->refund($eContract, $eSubscription, '20.00'), '« Rendre » refuse une partie du solde');
		$this->assertEquals(self::UNUSED, $this->toReturn($eContract, $eSubscription), 'le reste du solde disparait');

		$this->tune($eContract, ['paymentMode' => Contract::WALLET]);

		$this->assertEquals($before, $this->toReturn($eContract, $eSubscription), 'le contrat remis en cagnotte ne retrouve pas son rang');
		$this->assertEquals([30.0, 3], [$this->coverage($eSubscription)['balanceFree'], $this->coverage($eSubscription)['coveredCount']], 'le contrat remis en cagnotte ne compte plus sur son solde');
		$this->assertEquals([\FailAction::class, 'WalletRefund::amount.empty'], $this->refund($eContract, $eSubscription, '5.00'), '« Rendre » prend l\'argent d\'un contrat en cagnotte');

		$this->tune($eContract, ['paymentMode' => Contract::INVOICE, 'invoicing' => Contract::MONTHLY]);

		$this->assertEquals([\ReloadAction::class, NULL], $this->refund($eContract, $eSubscription, '30.00'), '« Rendre » refuse tout le solde');
		$this->assertEquals([], $this->toReturn($eContract, $eSubscription)[1], 'une cagnotte vide garde un rang');

	}

	public function testASubscriptionAloneLeavesItsWallet(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eSubscriptionOther] = $this->walletScene(50.0, other: 25.0);

		$this->derogate($eSubscription, Contract::SALE);

		$this->assertEquals(self::UNUSED, $this->toReturn($eContract, $eSubscription), 'la dérogation fait disparaitre l\'argent de l\'adhérente');
		$this->assertEquals([0.0, [['nothing', NULL]]], $this->toReturn($eContract, $eSubscriptionOther), 'la cagnotte que le contrat règle encore change de rang');

	}

	public function testLeavingTheAmapLeavesWhatNothingWillTake(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription] = $this->walletScene(100.0);
		$eProducer = $this->producer($eContract);

		$this->assertEquals(['amount' => 20.0, 'customers' => 1], WalletLib::getReturnableAfterLeave($eProducer), 'ce que les huit paniers ne prendront pas n\'est pas à rendre');

		$this->tune($eContract, ['paymentMode' => Contract::SALE]);

		$this->assertEquals(['amount' => 100.0, 'customers' => 1], WalletLib::getReturnableAfterLeave($eProducer), 'la cagnotte que le contrat ne règle plus n\'est pas toute à rendre');

		$this->tune($eContract, ['paymentMode' => Contract::WALLET]);
		$this->elsewhere($eContract, $eSubscription);

		$this->assertEquals(['amount' => 0.0, 'customers' => 0], WalletLib::getReturnableAfterLeave($eProducer), 'l\'argent qui règle l\'autre AMAP se dit à rendre en quittant celle-ci');

	}

	public function testAWalletSettledInAnotherAmapIsNotReturnedHere(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription] = $this->walletScene(50.0);
		$this->tune($eContract, ['paymentMode' => Contract::SALE]);

		$this->assertEquals(self::UNUSED, $this->toReturn($eContract, $eSubscription), 'témoin : sans l\'autre AMAP, la cagnotte n\'a pas son rang');

		$eSubscriptionElsewhere = $this->elsewhere($eContract, $eSubscription);

		$this->assertEquals([], $this->toReturn($eContract, $eSubscription)[1], 'l\'argent qui règle l\'autre AMAP se propose à rendre ici');
		$this->assertEquals([\FailAction::class, 'WalletRefund::amount.empty'], $this->refund($eContract, $eSubscription, '10.00'), '« Rendre » prend l\'argent qui règle l\'autre AMAP');
		$this->assertEquals(0, $this->getSpace($eSubscription)->count(), 'l\'adhérent lit ici une cagnotte qui règle l\'autre AMAP');

		$this->move($eSubscription, \payment\Wallet::OUT_MANUAL, 70.0);

		$this->assertEquals([], $this->toReturn($eContract, $eSubscription)[1], 'le solde négatif de l\'autre AMAP se demande ici');

		$this->derogate($eSubscriptionElsewhere, Contract::SALE);

		$this->assertEquals(['late'], array_column($this->toReturn($eContract, $eSubscription)[1], 0), 'la dérogation dans l\'autre AMAP ne rend pas la cagnotte à ce rattachement');

	}

	public function testANegativeWalletIsLateAndIsCredited(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription] = $this->walletScene(10.0);
		$this->move($eSubscription, \payment\Wallet::OUT_MANUAL, 25.0);
		$this->tune($eContract, ['paymentMode' => Contract::SALE]);

		$this->assertEquals([['late', 15.0]], $this->toReturn($eContract, $eSubscription)[1], 'le solde négatif ne se lit pas en retard');
		$this->assertEquals([\FailAction::class, 'WalletRefund::amount.empty'], $this->refund($eContract, $eSubscription, '5.00'), '« Rendre » creuse un solde négatif');

		$html = $this->table($eContract);
		$this->assertTrue(str_contains($html, s("En retard")), 'témoin : le tableau ne porte pas le groupe en retard');
		$this->assertFalse(str_contains($html, s("déjà livré")), 'le tableau dit déjà livré ce qu\'aucune livraison ne demande');

		$input = ['id' => $this->producer($eContract)['id'], 'customer' => $this->customerProducer($eSubscription)['id']];
		$values = ['amount' => '15.00', 'method' => $this->methodCash(), 'description' => 'zzTest solde négatif', 'paidAt' => $this->day(-1)];

		// Le propriétaire de l'AMAP n'a aucun rôle chez le producteur.
		$this->connect(self::USER);
		$this->assertEquals(\NotExistsAction::class, $this->executePage('amap/wallet:credit', $input, 'GET')[0], 'le bureau ouvre une cagnotte qu\'il ne lit pas');
		$this->assertEquals(\NotExistsAction::class, $this->executePage('amap/wallet:doCredit', $input + $values)[0], 'le bureau crédite une cagnotte qu\'il ne lit pas');

		$this->connect($this->userProducer);
		$data = $this->viewData('amap/wallet:credit', $input);
		$this->assertFalse(str_contains($this->read(new WalletUi()->credit($data->e, $data->eCustomer, $data->eWallet)->body), s("déjà livrées")), 'le panneau demande l\'argent de livraisons qui n\'existent pas');
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/wallet:doCredit', $input + $values), 'le producteur ne remet pas la cagnotte à zéro');
		$this->assertEquals(\NotExistsAction::class, $this->executePage('amap/wallet:credit', $input, 'GET')[0], '« Créditer » reste ouvert sur une cagnotte que rien ne règle');
		$this->connect(self::USER);

		$this->assertEquals([0.0, 0.0, 0.0], $this->shares($eSubscription), 'le crédit n\'a pas soldé la cagnotte');
		$this->assertEquals([], $this->toReturn($eContract, $eSubscription)[1], 'une cagnotte soldée garde un rang');

	}

	/**
	 * Une ligne ajoutée par le producteur à la vente d'un panier réglé par ses échéances, que la cagnotte règle.
	 */
	public function testWhatADeliveredSaleStillOwesIsNotReturned(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution);
		$eSale = $this->deliver($eContract, $this->nth($cDistribution, 0), $eSubscription);

		$this->credit($eSubscription, 15.0);

		$this->assertEquals([\ReloadAction::class, NULL], $this->refund($eContract, $eSubscription, '1.00'), 'témoin : une cagnotte que rien ne demande ne se rend pas');

		// Une ligne s'ajoute avant la livraison, qu'il faut donc défaire
		$this->updatePreparationStatus($eSale, \selling\Sale::CONFIRMED);

		$this->connect($this->userProducer);
		$this->itemOutside($eSale, 4.0);
		$this->connect(self::USER);

		$this->updatePreparationStatus(\selling\Sale::model()->select(\selling\Sale::getSelection())->whereId($eSale)->get(), \selling\Sale::DELIVERED);

		$this->assertEquals([14.0, 4.0], [$this->coverage($eSubscription)['balanceFree'], $this->coverage($eSubscription)['unpaid']], 'témoin : la ligne ajoutée n\'est pas demandée à la cagnotte');
		$this->assertEquals([\FailAction::class, 'WalletRefund::amount.tooMuch'], $this->refund($eContract, $eSubscription, '10.01'), '« Rendre » prend l\'argent d\'une vente livrée');
		$this->assertEquals([\ReloadAction::class, NULL], $this->refund($eContract, $eSubscription, '10.00'), '« Rendre » garde plus que ce que la vente livrée demande');

	}

	public function testAnOverpaymentKeepsItsOnlyRow(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();
		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution);

		$this->payFirst($eSubscription);

		$this->assertEquals([], $this->toReturn($eContract, $eSubscription)[1], 'l\'argent des livraisons à venir se propose à rendre');

		$this->credit($eSubscription, 15.0);

		$this->assertEquals([['unused', NULL]], $this->toReturn($eContract, $eSubscription)[1], 'les 15 € versés à côté des échéances n\'ont pas leur rang');
		$this->assertEquals([\FailAction::class, 'WalletRefund::amount.tooMuch'], $this->refund($eContract, $eSubscription, '15.01'), '« Rendre » prend l\'argent des échéances');

		$this->cancelBefore($eSubscription, $this->nth($cDistribution, 0));

		$this->assertEquals([self::DUE, [['toReturn', self::DUE]]], $this->toReturn($eContract, $eSubscription), 'le trop-versé change de rang, ou en a deux');
		$this->assertEquals([\FailAction::class, 'WalletRefund::amount.tooMuch'], $this->refund($eContract, $eSubscription, '40.01'), '« Rendre » dépasse le trop-versé');

	}

	public function testTheMemberReadsTheBalanceWithoutRefill(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription] = $this->walletScene(50.0);
		$this->tune($eContract, ['paymentMode' => Contract::SALE]);

		$cCustomer = $this->getSpace($eSubscription);

		$this->assertEquals(1, $cCustomer->count(), 'l\'adhérent ne lit plus ses 50 €');
		$this->assertEquals([50.0, FALSE, FALSE], [$cCustomer->first()['balanceFree'], $cCustomer->first()['refill'], $cCustomer->first()['due']], 'l\'adhérent lit une recharge ou une demande');

		$this->assertEquals(0, $this->getSpace($eSubscription, FALSE)->count(), 'l\'accueil montre une cagnotte que rien ne règle');

		$this->move($eSubscription, \payment\Wallet::OUT_MANUAL, 50.0);
		$this->assertEquals(0, $this->getSpace($eSubscription)->count(), 'l\'adhérent lit une cagnotte vide');

		$this->move($eSubscription, \payment\Wallet::OUT_MANUAL, 5.0);
		$this->assertEquals([-5.0, FALSE, FALSE], array_map(fn(string $property) => $this->getSpace($eSubscription)->first()[$property], ['balanceFree', 'refill', 'due']), 'l\'adhérent ne lit pas son solde négatif, ou des distributions déjà livrées à recharger');

	}

	public function testThePagesShowTheBalance(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription] = $this->walletScene(50.0, eUser: $this->getUser($this->userEmployee));
		$this->tune($eContract, ['paymentMode' => Contract::SALE]);

		$eProducer = $this->producer($eContract);

		$this->connect($this->userProducer);
		$html = $this->renderRoute('ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].'/reglements?mode=wallet');

		$this->assertTrue(str_contains($this->read($html), $this->money(50.0)), 'la page du producteur ne porte pas le solde');
		$this->assertTrue(str_contains($html, WalletUi::urlRefund($eProducer, $eSubscription['customerProducer'])), 'la page du producteur n\'ouvre pas « Rendre »');

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$html = $this->renderRoute(ltrim(HomeUi::urlSpace($eProducer['amap'], 'payment'), '/'));

		$this->assertTrue(str_contains($this->read($html), $this->money(50.0)), 'la page de l\'adhérent ne porte pas son solde');

		$this->connect(self::USER);

	}

	public function testTheChangeSaysWhatWouldBeLeft(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eSubscriptionOther] = $this->walletScene(50.0, other: 25.0);

		$this->assertEquals(['customers' => 2, 'amount' => 75.0], $this->leftByContract($eContract), 'le contrat ne compte pas les cagnottes de ses adhérents');
		$this->assertEquals(['customers' => 1, 'amount' => 25.0], $this->leftBySubscription($eSubscriptionOther), 'la souscription ne dit pas son argent, ou dit celui des autres');

		$this->derogate($eSubscription, Contract::SALE);
		$this->assertEquals(['customers' => 1, 'amount' => 25.0], $this->leftByContract($eContract), 'le contrat compte une souscription qui n\'est plus en cagnotte');
		$this->assertEquals([], $this->leftBySubscription($eSubscription), 'une souscription hors cagnotte annonce de l\'argent');

		$this->derogate($eSubscription, Contract::WALLET);
		$this->assertEquals(['customers' => 1, 'amount' => 25.0], $this->leftByContract($eContract), 'le contrat compte une souscription qui garderait sa cagnotte');

		$this->elsewhere($eContract, $eSubscriptionOther);
		$this->assertEquals([], $this->leftByContract($eContract), 'l\'argent qui règle une autre AMAP est annoncé');
		$this->assertEquals([], $this->leftBySubscription($eSubscriptionOther), 'la souscription annonce l\'argent qui règle une autre AMAP');

		$this->assertEquals(['customers' => 1, 'amount' => 50.0], $this->leftBySubscription($eSubscription), 'témoin : une dérogation en cagnotte ne dit pas son argent');
		$this->move($eSubscription, \payment\Wallet::OUT_MANUAL, 60.0);
		$this->assertEquals([], $this->leftBySubscription($eSubscription), 'un solde négatif est annoncé comme de l\'argent');

	}

	public function testTheScreensOfTheChangeSayTheMoney(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription] = $this->walletScene(50.0);

		$this->connect($this->userProducer);

		$path = '/ferme/'.$this->structureFirst.'/amap/'.$this->producer($eContract)['id'].'/contrats/'.$eContract['id'].'/reglages';

		$this->assertTrue(str_contains($this->read($this->renderRoute($path)), $this->money(50.0)), 'les réglages du contrat ne disent pas l\'argent des cagnottes');
		$this->assertTrue(str_contains($this->panelPayment($eSubscription), $this->money(50.0)), 'le panneau de la souscription ne dit pas l\'argent de la cagnotte');

		$this->tune($eContract, ['paymentMode' => Contract::SALE]);

		$this->assertFalse(str_contains($this->read($this->renderRoute($path)), $this->money(50.0)), 'les réglages d\'un contrat hors cagnotte annoncent de l\'argent');
		$this->assertFalse(str_contains($this->panelPayment($eSubscription), $this->money(50.0)), 'le panneau d\'une souscription hors cagnotte annonce de l\'argent');

	}

	public function testTheMoneyWaitsForAnotherPaymentMode(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription] = $this->walletScene(50.0);

		$this->connect($this->userProducer);

		$forms = [
			'les réglages du contrat' => $this->renderRoute('/ferme/'.$this->structureFirst.'/amap/'.$this->producer($eContract)['id'].'/contrats/'.$eContract['id'].'/reglages'),
			'le panneau de la souscription' => new SubscriptionUi()->updatePayment($this->viewData('amap/subscription:updatePayment', ['id' => $eSubscription['id'], 'origin' => Subscription::PRODUCER])->e)->body
		];

		foreach($forms as $name => $html) {
			$this->assertEquals(1, preg_match('/<div[^>]*data-wrapper="walletLeft"[^>]*>/', $html, $matches), $name.' : l\'argent de la cagnotte n\'a pas son groupe');
			$this->assertTrue(str_contains($matches[0], 'hide'), $name.' : l\'argent est annoncé alors que le contrat garde la cagnotte');
		}

	}

	public function testTheReferentDoesNotReadTheMoneyInTheSettings(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract] = $this->walletScene(50.0);

		$eUserReferent = $this->getUser($this->userEmployee);
		$eProducer = $this->producer($eContract);

		$this->connect(self::USER);
		$this->customer($this->getStructure($this->amap), 'zzReferent', $eUserReferent, self::EMAIL_EMPLOYEE);
		ReferentLib::create(new Referent(['producer' => $eProducer, 'user' => $eUserReferent]));

		$path = 'ferme/'.$eProducer['amap']['id'].'/producteurs/'.$eProducer['id'].'/contrats/'.$eContract['id'].'/reglages';

		$this->assertTrue(str_contains($this->read($this->renderRoute($path)), $this->money(50.0)), 'témoin : le bureau ne lit pas l\'argent des cagnottes');

		$this->connect($eUserReferent['id']);

		$html = $this->renderRoute($path);

		$this->assertTrue(str_contains($html, 'name="paymentMode"'), 'témoin : le référent ne lit pas le règlement du contrat');
		$this->assertFalse(str_contains($this->read($html), $this->money(50.0)), 'le référent lit l\'argent des cagnottes');

	}

	public function testAWalletWithoutContractNamesNone(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eContractBasile, $eSubscriptionBasile, $eContractClarisse] = $this->namesScene(Contract::SALE);

		$this->credit($eSubscription, 50.0);

		$this->assertEquals([['unused', NULL, FALSE], ['nothing', NULL, TRUE]], $this->groups($eContract), 'le groupe des cagnottes sans contrat en nomme un');
		$this->assertNames($eContract, [$eContractBasile, $eContractClarisse], [$eContract]);

		$this->move($eSubscription, \payment\Wallet::OUT_MANUAL, 60.0);

		$this->assertEquals([['late', NULL, FALSE], ['nothing', NULL, TRUE]], $this->groups($eContract), 'un retard qu\'aucun contrat en cagnotte ne porte en nomme un');
		$this->assertNames($eContract, [$eContractBasile, $eContractClarisse], [$eContract]);

		$this->move($eSubscriptionBasile, \payment\Wallet::OUT_MANUAL, 60.0);

		$this->assertEquals([['late', NULL, TRUE], ['nothing', $eContractClarisse['name'], FALSE]], $this->groups($eContract), 'deux retards, dont un seul a son contrat, ne le disent pas rang par rang');
		$this->assertNames($eContract, [$eContractBasile, $eContractClarisse], [$eContract]);

	}

	public function testASingleContractIsNotNamed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription] = $this->walletScene(50.0, other: 25.0);
		$this->derogate($eSubscription, Contract::SALE);

		$this->assertEquals([['unused', NULL, FALSE], ['nothing', NULL, FALSE]], $this->groups($eContract), 'le seul contrat en cagnotte est nommé parce qu\'une cagnotte n\'en a aucun');

	}

	public function testAnOverpaymentNamesItsContract(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eContractBasile, , $eContractClarisse, $cDistribution] = $this->namesScene(Contract::SCHEDULE);

		$this->payFirst($eSubscription);
		$this->cancelBefore($eSubscription, $this->nth($cDistribution, 0));

		$this->assertEquals([['toReturn', $eContract['name'], FALSE], ['nothing', NULL, TRUE]], $this->groups($eContract), 'le trop-versé ne dit plus de quel contrat il vient');
		$this->assertNames($eContract, [$eContract, $eContractBasile, $eContractClarisse], []);

	}

	public function testTheBureauDoesNotReadIt(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eSubscriptionOther] = $this->walletScene(50.0, other: 25.0);
		$this->derogate($eSubscription, Contract::SALE);

		$eProducer = $this->producer($eContract);
		WalletLib::fillByProducer($eProducer);

		$customers = [];

		foreach(SubscriptionPaymentLib::getModesByProducer($eProducer, TRUE)['wallet']['groups'] as $group) {
			foreach($group['rows'] as $row) {
				$customers[] = $row['eCustomer']['id'];
			}
		}

		$this->assertEquals([$this->customerProducer($eSubscriptionOther)['id']], $customers, 'le bureau lit la cagnotte que le contrat ne règle plus');

	}

	/**
	 * Un contrat en cagnotte dont Agathe a crédité `$amount`, et Basile `$other`. Rend le contrat et les
	 * souscriptions, sans livraison faite.
	 */
	private function walletScene(float $amount, float $other = 0.0, \user\User $eUser = new \user\User()): array {

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$this->tune($eContract, ['paymentMode' => Contract::WALLET]);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe', $eUser), $eProduct, $ePoint, $cDistribution);
		$this->credit($eSubscription, $amount);

		if($other === 0.0) {
			return [$eContract, $eSubscription];
		}

		$eSubscriptionOther = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Basile'), $eProduct, $ePoint, $cDistribution);
		$this->credit($eSubscriptionOther, $other);

		return [$eContract, $eSubscription, $eSubscriptionOther];

	}

	/**
	 * Le contrat d'Agathe, réglé par `$paymentMode`, et deux contrats en cagnotte du même producteur, l'un à Basile,
	 * l'autre à Clarisse, qui y ont chacun 50 €. Sans deux contrats, le tableau n'en nomme aucun.
	 */
	private function namesScene(string $paymentMode): array {

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution);

		if($paymentMode !== Contract::SCHEDULE) {
			$this->tune($eContract, ['paymentMode' => $paymentMode]);
		}

		$eContractBasile = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->tune($eContractBasile, ['paymentMode' => Contract::WALLET]);

		$eSubscriptionBasile = $this->engage($eStructureAmap, $eContractBasile, $this->customer($eStructureAmap, 'Basile'), $eProduct, $ePoint, $cDistribution);
		$this->credit($eSubscriptionBasile, 50.0);

		$eContractClarisse = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->tune($eContractClarisse, ['paymentMode' => Contract::WALLET]);

		$this->credit($this->engage($eStructureAmap, $eContractClarisse, $this->customer($eStructureAmap, 'Clarisse'), $eProduct, $ePoint, $cDistribution), 50.0);

		return [$eContract, $eSubscription, $eContractBasile, $eSubscriptionBasile, $eContractClarisse, $cDistribution];

	}

	/** Les groupes du tableau « Cagnotte » du producteur : type, contrat du groupe, et si chaque rang dit le sien. */
	private function groups(Contract $eContract): array {

		$eProducer = $this->producer($eContract);
		WalletLib::fillByProducer($eProducer);

		return array_map(
			fn(array $group) => [$group['type'], $group['contract'], $group['withContract']],
			SubscriptionPaymentLib::getModesByProducer($eProducer, FALSE)['wallet']['groups']
		);

	}

	/** Les contrats que le tableau « Cagnotte » nomme, et ceux qu'il tait. */
	private function assertNames(Contract $eContract, array $contractsNamed, array $contractsSilent): void {

		$table = $this->table($eContract);

		foreach($contractsNamed as $eContractNamed) {
			$this->assertTrue(str_contains($table, $eContractNamed['name']), 'le tableau tait le contrat « '.$eContractNamed['name'].' »');
		}

		foreach($contractsSilent as $eContractSilent) {
			$this->assertFalse(str_contains($table, $eContractSilent['name']), 'le tableau nomme « '.$eContractSilent['name'].' », que la cagnotte ne règle pas');
		}

	}

	/** Le règlement de cette seule souscription. */
	private function derogate(Subscription $eSubscription, string $paymentMode): void {
		// Sans `build()`, qui juge les droits et les échéances du geste : seul le mode qui en résulte compte ici.
		Subscription::model()->update($eSubscription, ['paymentMode' => $paymentMode]);
	}

	/** Le même producteur livre une seconde AMAP, où la même fiche règle un contrat par la cagnotte. */
	private function elsewhere(Contract $eContract, Subscription $eSubscription): Subscription {

		$eStructureAmapBlank = $this->getStructure($this->amapBlank);

		$eProducerBlank = new Producer([
			'amap' => $eStructureAmapBlank,
			'producer' => $this->getStructure($this->structureFirst),
			'user' => $this->getUser($this->userProducer)
		]);

		$this->createProducer($eProducerBlank, $this->getUser($this->userProducer));

		$eContractBlank = $this->contract(Producer::model()->select(Producer::getSelection())->whereId($eProducerBlank)->get(), $eContract['startAt'], $eContract['endAt']);
		$this->tune($eContractBlank, ['paymentMode' => Contract::WALLET]);
		$this->open($eContractBlank);

		// Posée par le modèle, sans `build()` ni signature, qui vérifieraient la grille, les dates et la charte du
		// contrat : le test ne veut qu'une souscription de l'autre AMAP réglée par cette fiche.
		$eSubscriptionBlank = new Subscription([
			'contract' => $eContractBlank,
			'customer' => $this->customer($eStructureAmapBlank, 'Agathe'),
			'customerProducer' => $this->customerProducer($eSubscription),
			'shopPoint' => Subscription::model()->select(['shopPoint'])->whereId($eSubscription)->get()['shopPoint'],
			'startAt' => $eContractBlank['startAt'],
			'endAt' => $eContractBlank['endAt'],
			'status' => Subscription::SIGNED,
			'signedAt' => \Clock::datetime()
		]);

		Subscription::model()->insert($eSubscriptionBlank);

		return $eSubscriptionBlank;

	}

	/** Les cagnottes de l'onglet Règlements de l'adhérent, ou de son accueil. */
	private function getSpace(Subscription $eSubscription, bool $tab = TRUE): \Collection {

		return WalletLib::getForHome(
			new \Collection([$eSubscription['id'] => $eSubscription]),
			Subscription::model()->select(['customer'])->whereId($eSubscription)->get()['customer'],
			new \selling\Customer(),
			withRemaining: $tab
		);

	}

	private function leftByContract(Contract $eContract): array {
		return WalletLib::getLeftByContract(ContractLib::getById($eContract['id'], Contract::getSelection()));
	}

	private function leftBySubscription(Subscription $eSubscription): array {
		return WalletLib::getLeftBySubscription(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()));
	}

	private function panelPayment(Subscription $eSubscription): string {
		return $this->read(new SubscriptionUi()->updatePayment($this->viewData('amap/subscription:updatePayment', ['id' => $eSubscription['id'], 'origin' => Subscription::PRODUCER])->e)->body);
	}

	/** Le tableau « Cagnotte » du producteur, en texte. */
	private function table(Contract $eContract): string {

		$eProducer = $this->producer($eContract);
		WalletLib::fillByProducer($eProducer);

		return $this->read(new WalletUi()->getModeTable($eProducer, SubscriptionPaymentLib::getModesByProducer($eProducer, FALSE)['wallet']['groups'], FALSE));

	}

	private function refund(Contract $eContract, Subscription $eSubscription, string $amount): array {

		$this->connect($this->userProducer);

		$response = $this->executePage('amap/wallet:doRefund', [
			'id' => $this->producer($eContract)['id'],
			'customer' => $this->customerProducer($eSubscription)['id'],
			'amount' => $amount,
			'method' => $this->methodCash(),
			'paidAt' => \Clock::date()
		]);

		$this->connect(self::USER);

		return $response;

	}

	private function money(float $amount): string {
		return $this->read(\util\TextUi::money($amount));
	}

}
