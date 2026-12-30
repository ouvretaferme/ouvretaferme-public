<?php
namespace amap;

/**
 * Ce que les échéances réglées ont versé de trop, quand le contrat qu'elles règlent baisse après coup :
 * l'argent quitte la part réservée à l'échéancier (`WalletLib::getEnvelopesByCustomers()`), et se lit à
 * rendre quand aucun contrat ne l'attend plus.
 *
 * Ce qui s'y prouve, sur 80 € en deux échéances de 40 € (huit distributions à 10 €) :
 * 1. l'échéance réglée d'une souscription résiliée avant tout panier, rendue par le producteur, ne se
 *    réclame pas une seconde fois au contrat en cagnotte qui suit ;
 * 2. résiliée après deux distributions, la souscription garde le prix des deux et libère le reste ;
 * 3. une échéance réglée d'avance sur une souscription en cours reste réservée, livraisons comprises ;
 * 4. une livraison réglée autrement ne garde pas l'argent des échéances, et sa vente annulée ne le libère pas
 *    une seconde fois ;
 * 5. un trop-versé ne se cache pas derrière un autre échéancier encore à régler ;
 * 6. sans aucun contrat en cagnotte, seul le trop-versé est à rendre, jamais ce que l'adhérent a versé
 *    d'avance à côté, et le bureau, qui ne lit pas les échéances, n'en voit rien ;
 * 7. un ancien adhérent encore servi garde ce que ses distributions prendront, le reste est à rendre ;
 * 8. un contrat en cagnotte résilié rend tout son solde, le trop-versé d'un échéancier résilié compris ;
 * 9. un contrat en cagnotte qui court ne rend rien, et une fois fini, le seul trop-versé, s'il y en a un ;
 * 10. « Résilier » compte de haut en bas ce que la date choisie laisse, et dit si le trop-versé est à rendre ;
 * 11. le solde se lit en deux parts, ce qui est libre et ce que les échéances réservent, sur chaque écran qui
 *     le montre et dans l'export du bilan, et d'un seul tenant quand rien n'est réservé ;
 * 12. l'historique d'un adhérent sans contrat en cagnotte dit ce que le producteur a à lui rendre ;
 * 13. la page Règlements servie au producteur range cet adhérent à rendre, son nom menant à sa souscription.
 *
 * Lancement : dev/test package=amap file=WalletOverpaid
 */
class WalletOverpaidTest extends WalletOverpaidFixtureTest {

	public function testAPaymentGivenBackIsNotAskedAgain(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eCustomer = $this->customer($eStructureAmap, 'Agathe');
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->payFirst($eSubscription);
		$this->assertEquals([self::DUE, self::DUE, 0.0], $this->shares($eSubscription), 'témoin : l\'échéance réglée d\'une souscription en cours n\'est pas réservée');

		$this->cancelBefore($eSubscription, $this->nth($cDistribution, 0));
		$this->assertEquals([self::DUE, 0.0, self::DUE], $this->shares($eSubscription), 'l\'échéance réglée d\'une souscription résiliée avant tout panier reste réservée');

		$this->giveBack($eSubscription, self::DUE);

		$eContractWallet = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->tune($eContractWallet, ['paymentMode' => Contract::WALLET]);
		$this->engage($eStructureAmap, $eContractWallet, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$eCustomerProducer = $this->coverage($eSubscription);

		$this->assertEquals(80.0, $eCustomerProducer['upcomingAmount'], 'témoin : la cagnotte ne règle pas les huit distributions du second contrat');
		$this->assertEquals([0.0, 0.0], [$eCustomerProducer['balance'], $eCustomerProducer['balanceFree']], 'l\'argent rendu manque encore au solde libre');
		$this->assertEquals(self::PRICE, $eCustomerProducer['missing'], 'l\'argent rendu se réclame en plus de la prochaine distribution');

	}

	public function testTheDeliveriesTakenStayReserved(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution);

		$this->payFirst($eSubscription);
		$this->cancelBefore($eSubscription, $this->nth($cDistribution, 2));

		$this->assertEquals([self::DUE, 20.0, 20.0], $this->shares($eSubscription), 'les deux distributions prises ne sont pas seules réservées');

		// La livraison prend sa part à l'argent réservé, et ce qui est en trop ne bouge pas.
		$eSale = $this->deliver($eContract, $this->nth($cDistribution, 0), $eSubscription);

		$this->assertEquals(\selling\Sale::PAID, $eSale['paymentStatus'], 'la distribution prise n\'est pas réglée par l\'argent réservé');
		$this->assertEquals([30.0, 10.0, 20.0], $this->shares($eSubscription), 'la livraison change ce qui est versé en trop');

	}

	public function testAPaymentMadeInAdvanceStaysReserved(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution);

		$this->payFirst($eSubscription);
		$this->payFirst($eSubscription);

		$this->assertEquals([80.0, 80.0, 0.0], $this->shares($eSubscription), 'les deux échéances réglées d\'avance se lisent en trop');

		$this->deliver($eContract, $this->nth($cDistribution, 0), $eSubscription);

		$this->assertEquals([70.0, 70.0, 0.0], $this->shares($eSubscription), 'une livraison réglée rend l\'avance en trop');

	}

	public function testADeliveryPaidOtherwiseFreesItsMoney(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution);

		// Livrée avant la première échéance réglée, la vente attend, et le producteur l'encaisse en espèces.
		$eSale = $this->deliver($eContract, $this->nth($cDistribution, 0), $eSubscription);
		$this->assertTrue($eSale['paymentStatus'] !== \selling\Sale::PAID, 'témoin : la livraison se règle sans échéance réglée');

		$this->inStructure($eSale['structure'], fn() => SaleLib::pay(new \Collection([$eSale['id'] => $eSale]), \payment\MethodLib::getById($this->methodCash())));

		$this->payFirst($eSubscription);
		$this->payFirst($eSubscription);

		$this->assertEquals([80.0, 70.0, 10.0], $this->shares($eSubscription), 'la livraison encaissée en espèces garde l\'argent d\'une échéance');

		// Annulée, la vente ne sert plus son panier, que le contrat ne compte plus.
		$this->updatePreparationStatus($eSale, \selling\Sale::CANCELED);

		$this->assertEquals([80.0, 70.0, 10.0], $this->shares($eSubscription), 'une livraison encaissée puis annulée libère deux fois son prix');

	}

	public function testAnotherScheduleDoesNotHideWhatIsOverpaid(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eCustomer = $this->customer($eStructureAmap, 'Agathe');
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->payFirst($eSubscription);

		$eContractOther = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->tune($eContractOther, ['paymentMode' => Contract::SCHEDULE, 'paymentDates' => $eContract['paymentDates']]);
		$this->engage($eStructureAmap, $eContractOther, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->cancelBefore($eSubscription, $this->nth($cDistribution, 1));

		$this->assertEquals([self::DUE, 10.0, 30.0], $this->shares($eSubscription), 'le contrat encore à régler prend l\'argent versé en trop sur un autre');

	}

	public function testOnlyTheOverpaidIsToReturnWithoutWallet(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution);

		$this->payFirst($eSubscription);
		$this->credit($eSubscription, 15.0);

		$this->assertEquals([0.0, [['unused', NULL]]], $this->toReturn($eContract, $eSubscription), 'témoin : une souscription en cours a quelque chose à rendre');

		$this->cancelBefore($eSubscription, $this->nth($cDistribution, 2));

		$this->assertEquals([55.0, 20.0, 35.0], $this->shares($eSubscription), 'témoin : les 15 € versés à côté ne sont pas au solde libre');
		$this->assertEquals([20.0, [['toReturn', 20.0]]], $this->toReturn($eContract, $eSubscription), 'le trop-versé n\'est pas seul à rendre');

		$eProducer = $this->producer($eContract);
		WalletLib::fillByProducer($eProducer);

		$this->assertEquals([[], 0], [SubscriptionPaymentLib::getModesByProducer($eProducer, TRUE), SubscriptionPaymentLib::getCustomersByProducer($eProducer, TRUE)->count()], 'le bureau lit ce que des échéances ont versé en trop');

	}

	public function testThePaymentsPageLeadsToTheMemberWithoutWallet(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution);

		$this->payFirst($eSubscription);
		$this->cancelBefore($eSubscription, $this->nth($cDistribution, 2));

		$eProducer = $this->producer($eContract);
		$path = 'ferme/'.$eProducer['producer']['id'].'/amap/'.$eProducer['id'];

		$this->connect($this->userProducer);
		$html = $this->renderRoute($path.'/reglements?mode=wallet');
		$this->connect(self::USER);

		$this->assertTrue(str_contains($this->read($html), 'À rendre'), 'témoin : la page ne range personne à rendre');
		$this->assertTrue(str_contains($html, '<a href="/'.$path.'/souscriptions/'.$eSubscription['id'].'" class="util-list-subject util-table-row-name">'), 'le nom de l\'adhérent ne mène pas à sa souscription');

	}

	public function testTheCancelPanelSaysWhatIsToReturn(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eCustomer = $this->customer($eStructureAmap, 'Agathe');
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->assertEquals([
			['Distributions', '2 sur 8'],
			['Montant du contrat', '80,00 € 20,00 €'],
			['Reste à régler', '20,00 €']
		], $this->panelCanceled($eSubscription, $this->getDeliveryDate($this->nth($cDistribution, 1))), 'une souscription dont rien n\'est réglé a du déjà réglé');

		$this->payFirst($eSubscription);

		$this->assertEquals([
			['Distributions', '6 sur 8'],
			['Montant du contrat', '80,00 € 60,00 €'],
			['Déjà réglé', '40,00 €'],
			['Reste à régler', '20,00 €']
		], $this->panelCanceled($eSubscription, $this->getDeliveryDate($this->nth($cDistribution, 5))), 'le panneau ne compte pas ce que la souscription a réglé');

		$this->assertEquals([
			['Distributions', '2 sur 8'],
			['Montant du contrat', '80,00 € 20,00 €'],
			['Déjà réglé', '40,00 €'],
			['À rendre à l\'adhérent', '20,00 €']
		], $this->panelCanceled($eSubscription, $this->getDeliveryDate($this->nth($cDistribution, 1))), 'le panneau ne dit pas ce que la résiliation laisse à rendre');

		$eContractWallet = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->tune($eContractWallet, ['paymentMode' => Contract::WALLET]);
		$this->engage($eStructureAmap, $eContractWallet, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->assertEquals([
			['Distributions', '2 sur 8'],
			['Montant du contrat', '80,00 € 20,00 €'],
			['Déjà réglé', '40,00 €'],
			['Réglé en trop', '20,00 € dans la cagnotte de l\'adhérent']
		], $this->panelCanceled($eSubscription, $this->getDeliveryDate($this->nth($cDistribution, 1))), 'le trop-versé que la cagnotte règle ailleurs est annoncé à rendre');

	}

	public function testTheBalanceReadsInTwoParts(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eCustomer = $this->customer($eStructureAmap, 'Agathe');
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$eContractWallet = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->tune($eContractWallet, ['paymentMode' => Contract::WALLET]);
		$eSubscriptionWallet = $this->engage($eStructureAmap, $eContractWallet, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->credit($eSubscription, 15.0);

		foreach($this->balances($eContract, $eSubscription, $eSubscriptionWallet, $this->nth($cDistribution, 0)) as $name => $html) {
			$this->assertTrue(str_contains($html, '15,00'), 'témoin : '.$name.' ne dit pas le solde');
			$this->assertFalse(str_contains($html, 'réservés aux échéances'), $name.' dit réservé un argent qu\'aucune échéance n\'a versé');
		}

		$this->payFirst($eSubscription);

		$this->assertEquals([55.0, 40.0, 15.0], $this->shares($eSubscription), 'témoin : l\'échéance réglée n\'est pas réservée à côté des 15 €');

		foreach($this->balances($eContract, $eSubscription, $eSubscriptionWallet, $this->nth($cDistribution, 0)) as $name => $html) {

			$whole = ($name === 'la souscription à l\'échéancier');

			$this->assertEquals([$whole, $whole === FALSE], [str_contains($html, '55,00'), str_contains($html, '15,00')], $name.' ne dit pas le bon solde');
			$this->assertTrue(str_contains($html, '40,00 € réservés aux échéances'), $name.' ne dit pas ce que les échéances réservent');

		}

		// La jauge ne se remplit que du solde libre : 5 € des 10 € de la prochaine distribution, et non 45 €.
		$this->giveBack($eSubscription, 10.0);

		$eProducer = $this->producer($eContract);
		WalletLib::fillByProducer($eProducer);
		$group = array_find(SubscriptionPaymentLib::getModesByProducer($eProducer, FALSE)['wallet']['groups'], fn(array $group) => $group['type'] === 'toCredit');

		$this->assertEquals([5.0, ['done' => 50.0, 'missing' => 50.0]], [$group['rows'][0]['amount'], $group['rows'][0]['gauge']], 'la jauge compte l\'argent réservé aux échéances');

		// Le solde après crédit se calcule dans la page, sur celui que porte le rang.
		$panel = new WalletUi()->creditCollection($eProducer, WalletLib::getForCreditCollection($eProducer), WalletLib::prepareCredit($eProducer, new \selling\Customer()));

		$this->assertTrue(str_contains($panel->body, 'data-balance="5"'), 'le solde après crédit part d\'un argent réservé aux échéances');

	}

	public function testTheExportSplitsTheBalance(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eCustomer = $this->customer($eStructureAmap, 'Agathe');
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$eContractWallet = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->tune($eContractWallet, ['paymentMode' => Contract::WALLET]);
		$this->engage($eStructureAmap, $eContractWallet, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->credit($eSubscription, 15.0);

		$eContractWallet = ContractLib::getById($eContractWallet['id'], Contract::getSelection());

		$export = fn(): array => new CsvUi()->getExportProducerBalance(BalanceLib::getByContract($eContractWallet, wallets: TRUE)['cSubscription'], TRUE);

		$this->assertEquals([[s("Cagnotte"), s("Ce qui reste")], '15'], [array_slice($export()[0], 5), $export()[1][5]], 'l\'export sans argent réservé a une colonne de plus, ou un autre solde');

		$this->payFirst($eSubscription);

		$lines = $export();

		$this->assertEquals([s("Cagnotte"), s("Réservé aux échéances"), s("Ce qui reste")], array_slice($lines[0], 5), 'l\'export ne dit pas l\'argent réservé aux échéances');
		$this->assertEquals(['15', '40'], array_slice($lines[1], 5, 2), 'l\'export ne sépare pas le solde libre et l\'argent réservé');
		$this->assertEquals(count($lines[0]), count($lines[1]), 'une ligne de l\'export n\'a pas autant de cellules que l\'en-tête');

	}

	public function testTheHistorySaysWhatIsToReturn(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution);

		$this->payFirst($eSubscription);

		$this->assertFalse(str_contains($this->history($eContract, $eSubscription), 'à rendre'), 'une échéance réglée d\'avance est à rendre');

		$this->cancelBefore($eSubscription, $this->nth($cDistribution, 2));

		$this->assertTrue(str_contains($this->history($eContract, $eSubscription), '20,00 € à rendre'), 'l\'historique ne dit pas ce que le producteur a à rendre');

	}

	public function testAFormerMemberStillServedKeepsItsDeliveries(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();
		$this->tune($eContract, ['paymentMode' => Contract::WALLET]);

		$eCustomer = $this->customer($eStructureAmap, 'Agathe');
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		// Sans `CustomerLib::update()` ni `build()`, pour la raison de
		// `SubscriptionPaymentCustomersTest::testAFormerMemberKeepsALineAndHisBalanceIsToReturn()`.
		\selling\Customer::model()->update($eCustomer, ['status' => \selling\Customer::INACTIVE]);

		$this->credit($eSubscription, 60.0);
		$this->assertEquals([0.0, [['nothing', NULL]]], $this->toReturn($eContract, $eSubscription), 'l\'argent que huit distributions à 10 € attendent est à rendre');

		$this->credit($eSubscription, 40.0);
		$this->assertEquals([20.0, [['toReturn', 20.0]]], $this->toReturn($eContract, $eSubscription), 'ce que les distributions ne prendront pas n\'est pas seul à rendre');

	}

	public function testACanceledWalletIsToReturn(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();
		$paymentDates = $eContract['paymentDates'];
		$this->tune($eContract, ['paymentMode' => Contract::WALLET]);

		$eCustomer = $this->customer($eStructureAmap, 'Agathe');
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->credit($eSubscription, 37.0);
		$this->assertEquals([0.0, [['nothing', NULL]]], $this->toReturn($eContract, $eSubscription), 'témoin : la cagnotte d\'un contrat en cours est à rendre');

		$this->cancelBefore($eSubscription, $this->nth($cDistribution, 1));
		$this->assertEquals([27.0, [['toReturn', 27.0]]], $this->toReturn($eContract, $eSubscription), 'la cagnotte d\'un contrat résilié ne rend pas ce que la distribution prise ne coûte pas');

		$eContractSchedule = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->tune($eContractSchedule, ['paymentMode' => Contract::SCHEDULE, 'paymentDates' => $paymentDates]);
		$eSubscriptionSchedule = $this->engage($eStructureAmap, $eContractSchedule, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->payFirst($eSubscriptionSchedule);
		$this->cancelBefore($eSubscriptionSchedule, $this->nth($cDistribution, 0));

		$this->deliver($eContract, $this->nth($cDistribution, 0), $eSubscription);

		$this->assertEquals([67.0, [['toReturn', 67.0]]], $this->toReturn($eContract, $eSubscription), 'le trop-versé d\'un échéancier résilié cache le solde du contrat en cagnotte');

	}

	public function testAWalletContractKeepsItsBalanceUntilItsEnd(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eCustomer = $this->customer($eStructureAmap, 'Agathe');
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->payFirst($eSubscription);
		$this->cancelBefore($eSubscription, $this->nth($cDistribution, 0));

		$eContractWallet = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->tune($eContractWallet, ['paymentMode' => Contract::WALLET]);
		$this->engage($eStructureAmap, $eContractWallet, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->credit($eSubscription, 100.0);

		$this->assertEquals([0.0, [['nothing', NULL]]], $this->toReturn($eContract, $eSubscription), 'le trop-versé d\'un contrat résilié est à rendre pendant que la cagnotte règle un autre contrat');

		$this->setClock(new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 7)))->modify('+10 days')->format('Y-m-d').' 08:00:00');

		// Les 100 € versés dans la cagnotte y restent, pour la boutique ou la saison suivante.
		$this->assertEquals([self::DUE, [['toReturn', self::DUE]]], $this->toReturn($eContract, $eSubscription), 'le trop-versé n\'est pas seul à rendre après la fin du contrat en cagnotte');

	}

	public function testAFinishedWalletContractKeepsItsBalance(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();
		$this->tune($eContract, ['paymentMode' => Contract::WALLET]);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution);

		$this->credit($eSubscription, 15.0);
		$this->setClock(new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 7)))->modify('+10 days')->format('Y-m-d').' 08:00:00');

		$this->assertEquals([15.0, 0.0, 15.0], $this->shares($eSubscription), 'témoin : la cagnotte n\'a pas 15 € de libres');
		$this->assertEquals([0.0, [['nothing', NULL]]], $this->toReturn($eContract, $eSubscription), 'le solde d\'un contrat en cagnotte fini est à rendre');

	}

	/** L'argent que le producteur rend, noté comme il le note à la main sur la cagnotte. */
	private function giveBack(Subscription $eSubscription, float $amount): void {
		$this->move($eSubscription, \payment\Wallet::OUT_MANUAL, $amount);
	}

	/** Le texte de chaque écran qui montre le solde de l'adhérent, par le nom de l'écran. */
	private function balances(Contract $eContract, Subscription $eSubscription, Subscription $eSubscriptionWallet, Distribution $eDistribution): array {

		$eProducer = $this->producer($eContract);
		$eCustomerProducer = $this->customerProducer($eSubscription);

		WalletLib::fillByProducer($eProducer);

		$uiWallet = new WalletUi();

		$eCustomerWallet = WalletLib::getBySubscription(SubscriptionLib::getById($eSubscriptionWallet['id']), new \selling\Customer());

		$eSubscriptionSchedule = SubscriptionLib::getById($eSubscription['id']);
		$eSubscriptionSchedule['contract']['cMethodAccepted'] = ContractLib::getPaymentMethods($eSubscriptionSchedule['contract']);

		$eContractWallet = ContractLib::getById(SubscriptionLib::getById($eSubscriptionWallet['id'])['contract']['id'], Contract::getSelection());

		$html = [
			'la souscription en cagnotte' => $uiWallet->getFigures($eCustomerWallet, FALSE, TRUE),
			'Mon espace' => $uiWallet->getHome(WalletLib::getForHome(new \Collection([$eSubscriptionWallet['id'] => $eSubscriptionWallet]), $eSubscriptionSchedule['customer'], new \selling\Customer())->first(), '/'),
			'la souscription à l\'échéancier' => WalletUi::getBalanceList(WalletLib::getScheduleBySubscription($eSubscriptionSchedule, new \selling\Customer()), FALSE),
			'le tableau du producteur' => $uiWallet->getModeTable($eProducer, SubscriptionPaymentLib::getModesByProducer($eProducer, FALSE)['wallet']['groups'], FALSE),
			'le tableau du bureau' => $uiWallet->getModeTable($eProducer, SubscriptionPaymentLib::getModesByProducer($eProducer, TRUE)['wallet']['groups'], TRUE),
			'la fiche de l\'adhérent' => $uiWallet->getByMember(WalletLib::getByMember($eSubscriptionSchedule['customer'], SubscriptionLib::getByAmapAndCustomer($eProducer['amap'], $eSubscriptionSchedule['customer']))),
			'le crédit' => $uiWallet->credit($eProducer, $eProducer['cCustomerWallet'][$eCustomerProducer['id']], WalletLib::prepareCredit($eProducer, new \selling\Customer()))->body,
			'le crédit de plusieurs cagnottes' => $uiWallet->creditCollection($eProducer, WalletLib::getForCreditCollection($eProducer), WalletLib::prepareCredit($eProducer, new \selling\Customer()))->body,
			'le bilan du contrat' => new BalanceUi()->getProducerBalance($eContractWallet, BalanceLib::getByContract($eContractWallet, wallets: TRUE)),
			'la feuille du jour' => $this->sheet($eProducer, $eDistribution, $eSubscriptionWallet)
		];

		return array_map($this->read(...), $html) + ['l\'historique' => $this->history($eContract, $eSubscription)];

	}

	/** Le règlement de la souscription sur la feuille du jour du producteur. */
	private function sheet(Producer $eProducer, Distribution $eDistribution, Subscription $eSubscription): string {

		$this->connect($this->userProducer);
		$data = $this->viewData('ferme/'.$eProducer['producer']['id'].'/amap/'.$eProducer['id'].'/distributions/'.$eDistribution['id'].'/feuille');
		$this->connect(self::USER);

		$eProducerRow = $data->cProducer[$eProducer['id']];

		return SheetUi::getPayment($data->eDistribution, $eProducerRow, $eProducerRow['cSubscription'][$eSubscription['id']], TRUE, $data->gestures);

	}

}
?>
