<?php
namespace amap;

/**
 * Ce que l'adhérent doit encore, sur la tuile Règlements du tableau de bord et dans l'onglet du même nom
 * (`PaymentDueLib`) :
 *
 * 1. la vente de la prochaine distribution se lit dès la veille de sa création, au montant qu'elle aura,
 *    et sort une fois soldée ;
 * 2. réglée en partie, elle se lit à son reste sur la tuile, dans l'onglet et sur la carte du jour ;
 * 3. livrée et pas soldée, elle est en retard ; passée sans avoir été livrée, elle ne se réclame pas ;
 * 4. une facture se lit une fois émise, jamais en brouillon ;
 * 5. deux contrats du même producteur font une ligne, à la somme des deux, vente et facture ;
 * 6. une cagnotte à recharger ou une cotisation due tient la tuile hors de « Rien à régler » ;
 * 7. une distribution annulée ne demande rien, ni une vente que le producteur annule ;
 * 8. une échéance dont le chèque est reçu n'est ni due ni en retard, et une recharge ne la règle pas ;
 * 9. un contrat terminé reste lu tant qu'il lui reste une échéance ou une vente à régler ;
 * 10. le second adhérent d'un partage ne doit rien et lit qui règle ;
 * 11. la remise de la fiche se déduit de la somme annoncée comme de la vente ;
 * 12. un panier reporté se règle le jour où il se retire, même sur une date que l'adhérent n'a pas ;
 * 13. une facture émise se doit dès son émission, même quand elle porte une vente à venir, et le producteur
 *     ne la compte pas deux fois ;
 * 14. une facture qui réunit un contrat sur facture et un contrat en cagnotte se lit, chez l'adhérent comme
 *     chez son producteur, à la somme des deux, réglée en partie ou non : la cagnotte ne débite pas une vente
 *     facturée, et ne la réclame pas non plus ;
 * 15. la vente d'une distribution, elle, se lit à la seule part du contrat réglé à la distribution, avant et
 *     après sa livraison, carte du jour comprise ;
 * 16. une facture ne demande jamais la part d'un contrat à échéances, et un règlement paie d'abord le reste ;
 * 17. une vente en cagnotte que le solde ne couvrait pas se doit sur sa facture dès qu'elle est émise, et
 *     pas tant que la facture est en brouillon : le producteur la lit alors à facturer ;
 * 18. un règlement par la cagnotte paie d'abord la part des échéances, et l'excédent d'une part éteint l'autre ;
 * 19. le tableau « Sur facture » du producteur a une ligne par souscription qu'une facture émise réclame, et ces
 *     lignes font au centime la somme que lit l'adhérent, même quand aucun contrat ne se règle sur facture ;
 * 20. d'une vente qui réunit un contrat en cagnotte et un contrat réglé à la distribution, la cagnotte paie sa part
 *     à la livraison ou au crédit qui la couvre, une seule fois, et la reprend quand la vente est défaite ;
 * 21. la feuille et « Réglé » n'encaissent que l'autre part de cette vente, une seule fois ;
 * 22. avec une ligne sur facture, une telle vente n'est ni débitée ni partagée ;
 * 23. l'onglet Règlements du producteur mène à la feuille pour une telle vente, et garde « Marquer réglée » aux
 *     autres ;
 * 24. l'historique du producteur compte chaque part une fois, avant et après son règlement ;
 * 25. une vente en cagnotte réglée en partie, par la part d'un contrat que l'autre a rejoint ou par un acompte,
 *     garde son reste dû à la cagnotte, qui le débite entier ou pas du tout ;
 * 26. réunie à un contrat sur facture, la part de la cagnotte se lit à facturer jusqu'à sa facture, et l'argent qui
 *     la couvre ne se lit jamais à rendre tant qu'elle reste due ; ce que la vente a déjà reçu en est retiré.
 *
 * L'échéancier de la tuile, sans base : `HomeContracts.t.php`. La relance : `RemindUnpaid.t.php`.
 *
 * Décor : `SubscriptionFixtureTest`, dont la saison part à trente jours, une distribution par semaine, et
 * une formule à 10 €.
 *
 * Lancement : dev/test package=amap file=PaymentDue
 */
class PaymentDueTest extends SubscriptionFixtureTest {

	private const PRICE = 10.0;

	public function testTheNextSaleIsDueBeforeItIsBorn(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->modeScene(Contract::SALE);

		$this->engage($eStructureAmap, $eContract, $this->member($eStructureAmap), $eProduct, $ePoint, $cDistribution);

		$eDistribution = $this->nth($cDistribution, 0);
		$date = $this->getDeliveryDate($eDistribution);

		$this->assertDue($eStructureAmap, 'next', self::PRICE, $date, [[$date, self::PRICE]], 'avant la vente');

		$this->connect($this->userProducer);

		SaleLib::createByDistribution($this->producer($eContract), DistributionLib::getById($eDistribution['id']));

		$eSale = $this->saleOn($eDistribution);

		$this->assertEquals(self::PRICE, $eSale['priceIncludingVat'], 'témoin : la vente n\'est pas au prix de la formule');
		$this->assertDue($eStructureAmap, 'next', self::PRICE, $date, [[$date, self::PRICE]], 'la vente créée');

		$this->payPartly($eSale, 4.0);

		$this->assertDue($eStructureAmap, 'next', self::PRICE - 4.0, $date, [[$date, self::PRICE - 4.0]], 'la vente réglée en partie');
		$this->assertEquals(self::PRICE - 4.0, $this->viewData('amap/'.$eStructureAmap['id'])->eDistributionHome['cSubscriptionDistribution']->first()['amountDue'], 'la carte du jour ne dit pas le reste de la vente');

		// Sans `build()` : le règlement n'est pas ce que le cas éprouve, seulement l'état qu'il laisse.
		\selling\Sale::model()->update($eSale, ['paymentStatus' => \selling\Sale::PAID]);

		$this->assertDue($eStructureAmap, 'none', 0.0, NULL, [], 'la vente soldée');

	}

	public function testADeliveredSaleIsLateAndAnUndeliveredOneIsNotClaimed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->modeScene(Contract::SALE);

		$this->engage($eStructureAmap, $eContract, $this->member($eStructureAmap), $eProduct, $ePoint, $cDistribution);

		$eDistribution = $this->nth($cDistribution, 0);
		$date = $this->getDeliveryDate($eDistribution);
		$dateNext = $this->getDeliveryDate($this->nth($cDistribution, 1));

		$this->connect($this->userProducer);

		SaleLib::createByDistribution($this->producer($eContract), DistributionLib::getById($eDistribution['id']));

		$this->setClock($this->after($eDistribution, 1).' 09:00:00');

		$this->assertDue($eStructureAmap, 'next', self::PRICE, $dateNext, [[$dateNext, self::PRICE]], 'la vente passée que le producteur n\'a pas livrée');

		$this->connect($this->userProducer);

		$this->updatePreparationStatus($this->saleOn($eDistribution), \selling\Sale::DELIVERED);

		$payments = $this->assertDue($eStructureAmap, 'late', self::PRICE, $date, [[$date, self::PRICE], [$dateNext, self::PRICE]], 'la vente livrée hier');

		$this->assertEquals([$dateNext => self::PRICE], $payments['amountsAfter'], 'le retard ne dit pas ce que demandera la distribution suivante');

	}

	public function testAnInvoiceIsDueOnceIssued(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->modeScene(Contract::INVOICE);

		$this->engage($eStructureAmap, $eContract, $this->member($eStructureAmap), $eProduct, $ePoint, $cDistribution);

		$this->connect($this->userProducer);

		foreach([0, 1] as $position) {
			$eDistribution = $this->nth($cDistribution, $position);
			SaleLib::createByDistribution($this->producer($eContract), DistributionLib::getById($eDistribution['id']));
			$this->updatePreparationStatus($this->saleOn($eDistribution), \selling\Sale::DELIVERED);
		}

		$this->setClock($this->after($this->nth($cDistribution, 1), 2).' 09:00:00');

		$this->assertDue($eStructureAmap, 'none', 0.0, NULL, [], 'deux ventes livrées que rien ne facture encore');

		$this->invoice($this->saleOn($this->nth($cDistribution, 0)), \selling\Invoice::DRAFT);

		$this->assertDue($eStructureAmap, 'none', 0.0, NULL, [], 'la facture en brouillon');

		$this->invoice($this->saleOn($this->nth($cDistribution, 1)), \selling\Invoice::CONFIRMED);

		$this->assertDue($eStructureAmap, 'next', self::PRICE, \Clock::date(), [[\Clock::date(), self::PRICE]], 'la facture émise');

		$eInvoice = $this->tab($eStructureAmap)->pieces[0]['eInvoice'];

		$this->assertEquals($this->saleOn($this->nth($cDistribution, 1))['invoice']['id'], $eInvoice->empty() ? NULL : $eInvoice['id'], 'la ligne ne porte pas la facture émise');

		\selling\Invoice::model()->update($eInvoice, ['paymentStatus' => \selling\Invoice::PARTIAL_PAID, 'paymentAmount' => 7.5]);

		$this->assertDue($eStructureAmap, 'next', 2.5, \Clock::date(), [[\Clock::date(), 2.5]], 'la facture réglée en partie');

	}

	public function testTwoContractsOfOneProducerMakeOneLine(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->modeScene(Contract::SALE);

		$this->connect(self::USER);

		$eContractOther = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->tune($eContractOther, ['paymentMode' => Contract::SALE]);

		$eCustomer = $this->member($eStructureAmap);
		$eDistribution = $this->nth($cDistribution, 0);
		$date = $this->getDeliveryDate($eDistribution);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);
		$eSubscriptionOther = $this->engage($eStructureAmap, $eContractOther, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->assertDue($eStructureAmap, 'next', 2 * self::PRICE, $date, [[$date, 2 * self::PRICE]], 'avant la vente');

		$subscriptions = array_values($this->tab($eStructureAmap)->pieces[0]['cSubscription']->getIds());

		$this->assertEquals([], array_diff([$eSubscription['id'], $eSubscriptionOther['id']], $subscriptions), 'la ligne ne nomme pas les deux contrats');

		$this->connect($this->userProducer);

		SaleLib::createByDistribution($this->producer($eContract), DistributionLib::getById($eDistribution['id']));

		$this->assertDue($eStructureAmap, 'next', 2 * self::PRICE, $date, [[$date, 2 * self::PRICE]], 'la vente créée');
		$this->assertEquals($subscriptions, array_values($this->tab($eStructureAmap)->pieces[0]['cSubscription']->getIds()), 'la vente créée change les contrats de la ligne ou leur ordre');

		$this->connect($this->userProducer);
		$this->updatePreparationStatus($this->saleOn($eDistribution), \selling\Sale::DELIVERED);

		$this->assertDue($eStructureAmap, 'next', 2 * self::PRICE, $date, [[$date, 2 * self::PRICE]], 'la vente livrée');

	}

	public function testTwoContractsOnOneInvoiceAreBothCounted(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->modeScene(Contract::INVOICE);

		$this->connect(self::USER);

		$eContractOther = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->tune($eContractOther, ['paymentMode' => Contract::INVOICE]);

		$eCustomer = $this->member($eStructureAmap);
		$eDistribution = $this->nth($cDistribution, 0);

		$this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);
		$this->engage($eStructureAmap, $eContractOther, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->connect($this->userProducer);

		SaleLib::createByDistribution($this->producer($eContract), DistributionLib::getById($eDistribution['id']));
		$this->updatePreparationStatus($this->saleOn($eDistribution), \selling\Sale::DELIVERED);
		$this->invoice($this->saleOn($eDistribution), \selling\Invoice::CONFIRMED);

		$this->assertDue($eStructureAmap, 'next', 2 * self::PRICE, \Clock::date(), [[\Clock::date(), 2 * self::PRICE]], 'la facture des deux contrats');

	}

	/**
	 * Une cagnotte à recharger ne se compte pas dans la somme de la tuile, qui la nomme : ce qu'elle dit se lit au
	 * nom du producteur, que rien d'autre n'y porte.
	 */
	public function testAWalletToRefillIsNamedInsteadOfNothingDue(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->modeScene(Contract::WALLET);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->member($eStructureAmap), $eProduct, $ePoint, $cDistribution);

		$this->assertDue($eStructureAmap, 'none', 0.0, NULL, [], 'un contrat réglé par la cagnotte');

		$producer = encode($this->getStructure($this->structureFirst)['name']);

		$this->assertTrue(str_contains($this->tile($eStructureAmap), $producer), 'la tuile ne nomme pas la cagnotte à recharger');

		$this->credit($eSubscription, 100.0);

		$this->assertFalse(str_contains($this->tile($eStructureAmap), $producer), 'la tuile nomme une cagnotte qui règle la saison');

	}

	public function testAContributionDueIsNamedInsteadOfNothingDue(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->modeScene(Contract::WALLET);

		$eCustomer = $this->member($eStructureAmap);

		$this->credit($this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution), 100.0);

		$link = 'href="'.HomeUi::urlSpace($eStructureAmap, 'membership').'"';

		$this->assertFalse(str_contains($this->tile($eStructureAmap), $link), 'témoin : la tuile mène à l\'adhésion sans cotisation due');

		$this->connect(self::USER);

		// La vente de la cotisation ne se crée que pour une structure légale. Écrit en direct : le formulaire de
		// l'identité légale n'est pas ce que le cas éprouve.
		\structure\Structure::model()->update($eStructureAmap, ['isLegal' => TRUE]);

		// Le produit de cotisation n'est posé qu'à la création d'une AMAP, que le décor commun a précédée.
		$eConfiguration = ConfigurationLib::readByStructure($eStructureAmap);
		$eConfiguration['features'] = ['membership'];
		$eConfiguration['membershipProduct'] = ConfigurationLib::createMembershipProduct($eStructureAmap, $eStructureAmap->conf(\selling\Configuration::class)['defaultVat']);
		ConfigurationLib::update($eConfiguration, ['features', 'membershipProduct']);

		$eMembershipPrice = $this->setMembershipPrice($eStructureAmap, 23.0)->first();

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membership:doCreate', [
			'amap' => $eStructureAmap['id'],
			'customer' => $eCustomer['id'],
			'price' => (string)$eMembershipPrice['id'],
			'amount' => '23',
			'startAt' => \Clock::date(),
			'endAt' => $this->day(300),
			'method' => ''
		]), 'témoin : l\'adhésion est refusée');

		$this->assertTrue(str_contains($this->tile($eStructureAmap), $link), 'la tuile ne nomme pas la cotisation due');
		$this->assertEquals(23.0, $this->tab($eStructureAmap)->cMembershipDue->first()['remaining'] ?? NULL, 'l\'onglet ne lit pas la cotisation due');

	}

	public function testACanceledDistributionAsksNothing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->modeScene(Contract::SALE);

		$this->engage($eStructureAmap, $eContract, $this->member($eStructureAmap), $eProduct, $ePoint, $cDistribution);

		$eDistribution = $this->nth($cDistribution, 0);
		$dateNext = $this->getDeliveryDate($this->nth($cDistribution, 1));

		$this->connect($this->userProducer);

		SaleLib::createByDistribution($this->producer($eContract), DistributionLib::getById($eDistribution['id']));

		$this->connect(self::USER);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/distribution:doCancelCollection', ['ids' => [$eDistribution['id']]]), 'témoin : le bureau n\'annule pas la distribution');

		$this->assertEquals(\selling\Sale::CANCELED, $this->saleOn($eDistribution)['preparationStatus'], 'témoin : la vente de la distribution annulée ne l\'est pas');
		$this->assertDue($eStructureAmap, 'next', self::PRICE, $dateNext, [[$dateNext, self::PRICE]], 'la première distribution annulée');

	}

	public function testACanceledSaleAsksNothing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->modeScene(Contract::SALE);

		$this->engage($eStructureAmap, $eContract, $this->member($eStructureAmap), $eProduct, $ePoint, $cDistribution);

		$eDistribution = $this->nth($cDistribution, 0);
		$dateNext = $this->getDeliveryDate($this->nth($cDistribution, 1));

		$this->connect($this->userProducer);

		SaleLib::createByDistribution($this->producer($eContract), DistributionLib::getById($eDistribution['id']));

		$this->updatePreparationStatus($this->saleOn($eDistribution), \selling\Sale::CANCELED);

		$this->assertEquals(0, $this->missing($this->producer($eContract), DistributionLib::getById($eDistribution['id']))->count(), 'témoin : la vente annulée renait la nuit suivante');
		// Une date qu'aucune vente ne sert plus sort du contrat (`SubscriptionDistribution::getUnservedSql()`).
		$this->assertDue($eStructureAmap, 'next', self::PRICE, $dateNext, [[$dateNext, self::PRICE]], 'la vente que le producteur a annulée');

	}

	public function testAPaymentWhoseCheckIsReceivedIsNoLongerDue(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->modeScene(Contract::SCHEDULE);

		$this->tune($eContract, ['paymentDates' => [$this->day(10), $this->day(60)]]);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->member($eStructureAmap), $eProduct, $ePoint, $cDistribution);

		[$eSubscriptionPaymentFirst, $eSubscriptionPaymentSecond] = array_values($this->payments($eSubscription)->getArrayCopy());

		$this->setClock($this->day(11).' 09:00:00');

		$refilled = fn(): array => $this->inStructure($this->structureProducerOf($eSubscription), fn() => array_values(SubscriptionPaymentLib::getForRefill($this->customerProducer($eSubscription), forUpdate: FALSE)->getIds()));

		$this->assertDue($eStructureAmap, 'late', $eSubscriptionPaymentFirst['amount'], $eSubscriptionPaymentFirst['dueAt'], [], 'l\'échéance d\'hier');
		$this->assertEquals([$eSubscriptionPaymentFirst['id']], $refilled(), 'témoin : une recharge ne règle pas l\'échéance d\'hier');

		$this->connect($this->userProducer);

		SubscriptionPaymentLib::receiveChecks(new \Collection([SubscriptionPaymentLib::getForPay($eSubscriptionPaymentFirst['id'])]));

		$this->assertDue($eStructureAmap, 'next', $eSubscriptionPaymentSecond['amount'], $eSubscriptionPaymentSecond['dueAt'], [], 'l\'échéance dont le chèque est reçu');
		$this->assertEquals([], $refilled(), 'une recharge règle une échéance dont le chèque est reçu');
		$this->assertEquals([$eSubscriptionPaymentFirst['id'], $eSubscriptionPaymentSecond['id']], $this->scheduled($eStructureAmap), 'l\'échéance dont le chèque est reçu quitte l\'onglet');

	}

	public function testAnOverContractStaysUntilItIsSettled(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->modeScene(Contract::SCHEDULE);

		$this->tune($eContract, ['paymentDates' => [$this->day(10), $this->day(40)]]);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->member($eStructureAmap), $eProduct, $ePoint, $cDistribution);

		[$eSubscriptionPaymentFirst, $eSubscriptionPaymentSecond] = array_values($this->payments($eSubscription)->getArrayCopy());

		$this->setClock($this->day(90).' 09:00:00');

		$this->connect($this->userProducer);
		SubscriptionPaymentLib::pay(SubscriptionPaymentLib::getForPay($eSubscriptionPaymentFirst['id']), $this->methodCash());

		$this->assertDue($eStructureAmap, 'late', $eSubscriptionPaymentSecond['amount'], $eSubscriptionPaymentSecond['dueAt'], [], 'le contrat terminé avec une échéance à régler');
		$this->assertTrue($this->tab($eStructureAmap)->cSubscriptionRunning->empty(), 'témoin : le contrat court encore');
		$this->assertEquals([$eSubscriptionPaymentSecond['id']], $this->scheduled($eStructureAmap), 'l\'onglet garde l\'échéance réglée d\'un contrat terminé, ou perd celle qui reste');
		$this->assertTrue($this->tile($eStructureAmap) !== '', 'la tuile disparait avec le contrat terminé');

		$this->connect($this->userProducer);
		SubscriptionPaymentLib::pay(SubscriptionPaymentLib::getForPay($eSubscriptionPaymentSecond['id']), $this->methodCash());

		$this->assertDue($eStructureAmap, 'none', 0.0, NULL, [], 'le contrat terminé et réglé');
		$this->assertEquals([], $this->scheduled($eStructureAmap), 'un contrat terminé et réglé garde ses échéances');
		$this->assertEquals('', $this->tile($eStructureAmap), 'la tuile reste sans contrat ni reste à régler');

	}

	public function testTheSecondMemberOwesNothingAndReadsWhoPays(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->modeScene(Contract::SALE);

		$eCustomerHolder = $this->customer($eStructureAmap, 'Zénaïde');
		$eCustomerSecond = $this->member($eStructureAmap);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomerHolder, $eProduct, $ePoint, $cDistribution);

		// Sans `build()` : la désignation du second adhérent est éprouvée par `SubscriptionShareLeave.t.php`.
		$eSubscription['customerSecond'] = $eCustomerSecond;
		$eSubscription['secondPickup'] = Subscription::ALTERNATE;
		SubscriptionLib::update($eSubscription, ['customerSecond', 'secondPickup']);

		$this->assertDue($eStructureAmap, 'none', 0.0, NULL, [], 'le second adhérent');

		$data = $this->tab($eStructureAmap);

		$this->assertEquals([$eSubscription['id']], array_values($data->cSubscriptionSecond->getIds()), 'l\'onglet ne lit pas le contrat partagé');
		$this->assertTrue(str_contains($this->space($data), 'Zénaïde'), 'l\'onglet du second adhérent ne dit pas qui règle');
		$this->assertEquals([self::PRICE], array_column(PaymentDueLib::getPieces(PaymentDueLib::getSettled($data->cSubscriptionContract, $eCustomerHolder)), 'amount'), 'témoin : le titulaire ne doit rien');

	}

	public function testTheDiscountIsDeductedBeforeTheSaleIsBorn(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->modeScene(Contract::SALE);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->member($eStructureAmap), $eProduct, $ePoint, $cDistribution);

		// Sans `build()` : la remise de la fiche n'est pas ce que le cas éprouve, seulement ce qu'elle retire.
		$this->inStructure($this->structureProducerOf($eSubscription), fn() => \selling\Customer::model()->update($this->customerProducer($eSubscription), ['discount' => 15]));

		$eDistribution = $this->nth($cDistribution, 0);
		$date = $this->getDeliveryDate($eDistribution);

		$this->assertDue($eStructureAmap, 'next', 8.5, $date, [[$date, 8.5]], 'avant la vente');

		$this->connect($this->userProducer);

		SaleLib::createByDistribution($this->producer($eContract), DistributionLib::getById($eDistribution['id']));

		$this->assertEquals(8.5, $this->saleOn($eDistribution)['priceIncludingVat'], 'la vente ne porte pas la somme annoncée');
		$this->assertDue($eStructureAmap, 'next', 8.5, $date, [[$date, 8.5]], 'la vente créée');

	}

	public function testAPostponedBasketIsDueTheDayItIsPickedUp(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->modeScene(Contract::SALE);

		$eDistributionOrigin = $this->nth($cDistribution, 0);
		$eDistributionHost = $this->nth($cDistribution, 1);
		$eDistributionLast = $this->nth($cDistribution, 2);

		$date = $this->getDeliveryDate($eDistributionHost);
		$dateLast = $this->getDeliveryDate($eDistributionLast);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->member($eStructureAmap), $eProduct, $ePoint, $cDistribution, [$eDistributionOrigin['id'], $eDistributionLast['id']]);

		$this->connect($this->userProducer);

		$action = $this->executePageAction('amap/index:postponeDelivery', [
			'id' => $eContract['producer']['producer']['id'],
			'producer' => $eContract['producer']['id'],
			'distribution' => $eDistributionOrigin['id'],
			'postponedTo' => $eDistributionHost['id']
		], 'GET');

		DistributionHolderLib::postponeDelivery(new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->eDistributionHolder, ['postponedTo' => $eDistributionHost['id']], 'producer');

		$this->assertEquals([$eDistributionOrigin['id'], $eDistributionLast['id']], $this->kept($eSubscription), 'témoin : l\'adhérent a une ligne à lui sur la date qui reçoit le panier');
		$this->assertDue($eStructureAmap, 'next', self::PRICE, $date, [[$date, self::PRICE]], 'le panier reporté');

		$this->setClock($date.' 08:00:00');

		$payments = $this->assertDue($eStructureAmap, 'next', self::PRICE, $date, [[$date, self::PRICE]], 'le jour où il se retire');

		$this->assertEquals($payments['amount'], $this->viewData('amap/'.$eStructureAmap['id'])->eDistributionHome['cSubscriptionDistribution']->first()['amountDue'], 'la carte du jour ne dit pas la somme de la tuile');

		$this->setClock($this->after($eDistributionHost, 1).' 08:00:00');

		$this->assertDue($eStructureAmap, 'next', self::PRICE, $dateLast, [[$dateLast, self::PRICE]], 'le lendemain du retrait');

	}

	public function testAnInvoiceIsDueBeforeTheDateOfItsSale(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->modeScene(Contract::INVOICE);

		$this->engage($eStructureAmap, $eContract, $this->member($eStructureAmap), $eProduct, $ePoint, $cDistribution);

		$eDistribution = $this->nth($cDistribution, 0);

		$this->connect($this->userProducer);

		SaleLib::createByDistribution($this->producer($eContract), DistributionLib::getById($eDistribution['id']));
		$this->updatePreparationStatus($this->saleOn($eDistribution), \selling\Sale::DELIVERED);

		$this->assertTrue($this->getDeliveryDate($eDistribution) > \Clock::date(), 'témoin : la vente n\'est pas à venir');
		$this->assertDue($eStructureAmap, 'none', 0.0, NULL, [], 'la vente à venir que rien ne facture');

		$this->invoice($this->saleOn($eDistribution), \selling\Invoice::CONFIRMED);

		$this->assertDue($eStructureAmap, 'next', self::PRICE, \Clock::date(), [[\Clock::date(), self::PRICE]], 'la facture émise d\'avance');

		$this->connect($this->userProducer);

		$eProducer = $this->producer($eContract);

		WalletLib::fillByProducer($eProducer);

		$eCustomer = SubscriptionPaymentLib::getCustomersByProducer($eProducer, FALSE)->first();

		$this->assertEquals(3 * self::PRICE, SubscriptionLib::getAmountSum($eCustomer['cashTotal'], $eCustomer['dueTotal']), 'le producteur compte deux fois la vente facturée d\'avance');

	}

	public function testAnInvoiceSharedWithAWalletSaysTheSameSumOnBothSides(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eInvoice, $date, $cSubscription] = $this->invoicedScene([Contract::INVOICE, Contract::WALLET]);

		$this->assertEquals(2 * self::PRICE, \selling\Invoice::model()->whereId($eInvoice)->getValue('priceIncludingVat'), 'témoin : la facture ne réunit pas les deux contrats');
		$this->assertDue($eStructureAmap, 'next', 2 * self::PRICE, $date, [[$date, 2 * self::PRICE]], 'la facture émise');

		$subscriptions = $this->tab($eStructureAmap)->pieces[0]['cSubscription']->getIds();
		sort($subscriptions);

		$this->assertEquals($cSubscription->getIds(), $subscriptions, 'la ligne de la facture ne nomme pas les deux contrats qu\'elle règle');
		$this->assertEquals([2 * self::PRICE], $this->owedToProducer($eContract, 'cInvoiceOwed'), 'le producteur ne lit pas la somme de l\'adhérent');
		$this->assertEquals(['upcoming' => [self::PRICE, self::PRICE]], $this->invoiceTable($eContract), 'le tableau ne détaille pas les deux contrats de la facture');
		$this->assertEquals(0.0, $this->owedByWallet($cSubscription->last()), 'la cagnotte réclame une vente que la facture demande déjà');

		$this->payPartly($eInvoice, 8.0);

		$this->assertDue($eStructureAmap, 'next', 12.0, $date, [[$date, 12.0]], 'la facture réglée en partie');
		$this->assertEquals([12.0], $this->owedToProducer($eContract, 'cInvoiceOwed'), 'la facture réglée en partie, le producteur ne lit pas la somme de l\'adhérent');
		$this->assertEquals(['upcoming' => [6.0, 6.0]], $this->invoiceTable($eContract), 'la facture réglée en partie, le tableau ne partage pas ce qui reste');

		// Un reste impair au centime : chaque contrat arrondi de son côté en perdrait ou en gagnerait un.
		$this->payPartly($eInvoice, 3.33);

		$this->assertDue($eStructureAmap, 'next', 16.67, $date, [[$date, 16.67]], 'un reste impair au centime');
		$this->assertEquals([16.67], $this->owedToProducer($eContract, 'cInvoiceOwed'), 'un reste impair au centime, le producteur ne lit pas la somme de l\'adhérent');

		$amounts = $this->invoiceTable($eContract)['upcoming'];
		sort($amounts);

		$this->assertEquals([8.33, 8.34], $amounts, 'un reste impair au centime, les lignes ne font pas la somme de l\'adhérent');

	}

	public function testAnInvoiceNeverAsksThePartOfASchedule(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eInvoice, $date] = $this->invoicedScene([Contract::INVOICE, Contract::WALLET, Contract::SCHEDULE]);

		$this->assertDue($eStructureAmap, 'next', 2 * self::PRICE, $date, [[$date, 2 * self::PRICE]], 'la facture émise');
		$this->assertEquals([2 * self::PRICE], $this->owedToProducer($eContract, 'cInvoiceOwed'), 'le producteur ne lit pas la somme de l\'adhérent');
		$this->assertEquals(['upcoming' => [self::PRICE, self::PRICE]], $this->invoiceTable($eContract), 'le tableau ne détaille pas ce que la facture demande hors échéances');
		$this->assertEquals([[-2 * self::PRICE], []], $this->invoiceInHistory($eContract), 'l\'historique ne dit pas la somme de la facture');

		$this->payInvoice($eInvoice, self::PRICE, \payment\MethodLib::TRANSFER);

		$this->assertEquals([[-2 * self::PRICE], [self::PRICE]], $this->invoiceInHistory($eContract), 'l\'historique ne dit pas le virement entier');
		$this->assertDue($eStructureAmap, 'next', self::PRICE, $date, [[$date, self::PRICE]], 'la part du contrat sur facture réglée');
		$this->assertEquals([self::PRICE], $this->owedToProducer($eContract, 'cInvoiceOwed'), 'la part du contrat sur facture réglée, le producteur ne lit pas la somme de l\'adhérent');
		$this->assertEquals(['upcoming' => [self::PRICE / 2, self::PRICE / 2]], $this->invoiceTable($eContract), 'le tableau ne partage pas ce qui reste entre les deux contrats');

		$this->payInvoice($eInvoice, self::PRICE + 3.0, \payment\MethodLib::TRANSFER);

		$this->assertEquals([], $this->tab($eStructureAmap)->pieces, 'la facture réglée au-delà de ce qu\'elle demande se réclame encore');
		$this->assertEquals([], $this->owedToProducer($eContract, 'cInvoiceOwed'), 'le producteur réclame encore la facture réglée au-delà de ce qu\'elle demande');
		$this->assertEquals(['upcoming' => [0.0]], $this->invoiceTable($eContract), 'la cagnotte garde une ligne sur une facture dont il ne reste que les échéances');
		$this->assertEquals([[-2 * self::PRICE], [self::PRICE, self::PRICE]], $this->invoiceInHistory($eContract), 'l\'historique compte ce qui a réglé les échéances');

	}

	public function testAWalletPaymentPaysTheScheduleFirst(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eInvoice, $date] = $this->invoicedScene([Contract::INVOICE, Contract::WALLET, Contract::SCHEDULE], credit: 15.0);

		$this->payInvoice($eInvoice, self::PRICE, \payment\MethodLib::WALLET);

		$this->assertDue($eStructureAmap, 'next', 2 * self::PRICE, $date, [[$date, 2 * self::PRICE]], 'la part des échéances réglée par la cagnotte');
		$this->assertEquals([2 * self::PRICE], $this->owedToProducer($eContract, 'cInvoiceOwed'), 'la part des échéances réglée par la cagnotte, le producteur ne lit pas la somme de l\'adhérent');

		$this->payInvoice($eInvoice, 5.0, \payment\MethodLib::WALLET);

		$this->assertDue($eStructureAmap, 'next', 15.0, $date, [[$date, 15.0]], 'la cagnotte a réglé plus que la part des échéances');
		$this->assertEquals([[-2 * self::PRICE], [5.0]], $this->invoiceInHistory($eContract), 'l\'historique compte ce qui a réglé les échéances');

	}

	public function testAnUnpaidWalletSaleIsDueOnItsInvoice(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eInvoice, $date, $cSubscription] = $this->invoicedScene([Contract::WALLET], witness: function(\structure\Structure $eStructureAmap, Subscription $eSubscription): void {
			$this->assertEquals([], $this->tab($eStructureAmap)->pieces, 'témoin : la vente en cagnotte se réclame avant sa facture');
			$this->assertEquals(self::PRICE, $this->owedByWallet($eSubscription), 'témoin : la cagnotte ne réclame pas la vente livrée');
			$this->assertEquals([], $this->invoiceTable($eSubscription['contract']), 'une vente en cagnotte sans facture se lit sur facture');
		});

		$this->assertDue($eStructureAmap, 'next', self::PRICE, $date, [[$date, self::PRICE]], 'la facture émise');
		$this->assertEquals(['upcoming' => [self::PRICE]], $this->invoiceTable($eContract), 'le tableau ne montre pas la facture d\'une vente en cagnotte');
		$this->assertTrue(str_contains($this->paymentsTab($eContract), 'href="'.\selling\InvoiceUi::url($eInvoice).'"'), 'l\'onglet ne mène pas à la facture');
		$this->assertEquals([self::PRICE], $this->owedToProducer($eContract, 'cInvoiceOwed'), 'le producteur ne lit pas la somme de l\'adhérent');
		$this->assertEquals(0.0, $this->owedByWallet($cSubscription->first()), 'la cagnotte réclame encore la vente facturée');

		$this->connect($this->userProducer);

		SubscriptionLib::cancel(SubscriptionLib::getById($cSubscription->first()['id'], Subscription::getSelection()), [
			'endAt' => $date,
			'canceledReason' => 'zzTest cagnotte',
			'canceledBy' => Subscription::PRODUCER
		]);

		$eProducer = $this->producer($eContract);

		WalletLib::fillByProducer($eProducer);

		$eCustomer = SubscriptionPaymentLib::getCustomersByProducer($eProducer, FALSE)->first();

		$this->assertTrue($eProducer['cCustomerWallet']->empty(), 'témoin : la cagnotte vide de la souscription résiliée se lit encore');
		$this->assertEquals([self::PRICE, 0.0], [$eCustomer['cashTotal'], $eCustomer['dueTotal']], 'la livraison du jour se déduit de ce qui reste à venir');

		// Écrit en direct : la route de facturation refuse une échéance passée, que seul le temps amène.
		\selling\Invoice::model()->update($eInvoice, ['dueDate' => new \DateTime($date)->modify('-1 day')->format('Y-m-d')]);

		$this->assertEquals(['late' => [self::PRICE]], $this->invoiceTable($eContract), 'la facture en retard d\'une souscription résiliée quitte le tableau');

		$this->payInvoice($eInvoice, self::PRICE, \payment\MethodLib::TRANSFER);

		$this->assertDue($eStructureAmap, 'none', 0.0, NULL, [], 'la facture réglée');
		$this->assertEquals([], $this->invoiceTable($eContract), 'la facture réglée d\'une vente en cagnotte se lit encore');

	}

	/** Comme sous un contrat sur facture, la vente d'une facture en brouillon ne se réclame qu'à l'émission. */
	public function testADraftInvoiceDoesNotAskItsWalletSale(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $cDistribution, $cSubscription] = $this->besideScene([Contract::WALLET]);

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 1)).' 08:00:00');

		foreach([0, 1] as $position) {
			$eDistribution = $this->nth($cDistribution, $position);
			SaleLib::createByDistribution($this->producer($eContract), DistributionLib::getById($eDistribution['id']));
			$this->updatePreparationStatus($this->saleOn($eDistribution), \selling\Sale::DELIVERED);
		}

		$this->invoice($this->saleOn($this->nth($cDistribution, 0)), \selling\Invoice::DRAFT);
		$this->invoice($this->saleOn($this->nth($cDistribution, 1)), \selling\Invoice::CONFIRMED);

		$date = \Clock::date();
		$eSubscription = $cSubscription->first();

		$this->assertDue($eStructureAmap, 'next', self::PRICE, $date, [[$date, self::PRICE]], 'une facture émise et une en brouillon');
		$this->assertEquals(['toInvoice' => [self::PRICE], 'upcoming' => [self::PRICE]], $this->invoiceTable($eContract), 'le tableau ne range pas le brouillon à facturer, à côté de la facture émise');
		$this->assertEquals(0.0, $this->owedByWallet($eSubscription), 'la cagnotte réclame une vente facturée, qu\'elle ne débite plus');
		$this->assertEquals(
			[$this->saleOn($this->nth($cDistribution, 0))['id'] => NULL, $this->saleOn($this->nth($cDistribution, 1))['id'] => self::PRICE],
			$this->inStructure($this->structureProducerOf($eSubscription), function() use($cSubscription): array {

				$owed = [];

				foreach(SaleLib::getOwedBySubscriptions($cSubscription) as $eItem) {
					$owed[$eItem['sale']['id']] = $eItem['owed'];
				}

				return $owed;

			}),
			'la vente de la facture en brouillon se demande chez le producteur'
		);

		// Un acompte posé sur la vente du brouillon en laisse le reste à facturer
		$this->payPartly($this->saleOn($this->nth($cDistribution, 0)), 4.0);

		$this->assertEquals([self::PRICE - 4.0], $this->invoiceTable($eContract)['toInvoice'], 'le brouillon demande une part déjà réglée');

	}

	public function testASaleSharedWithAWalletSaysTheSameSumOnBothSides(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $cDistribution, $cSubscription] = $this->besideScene([Contract::SALE, Contract::WALLET]);

		$eDistribution = $this->nth($cDistribution, 0);
		$date = $this->getDeliveryDate($eDistribution);

		$this->setClock($date.' 08:00:00');

		$this->assertDue($eStructureAmap, 'next', self::PRICE, $date, [[$date, self::PRICE]], 'avant la vente');

		$this->connect($this->userProducer);

		SaleLib::createByDistribution($this->producer($eContract), DistributionLib::getById($eDistribution['id']));

		$eSale = $this->saleOn($eDistribution);

		$this->assertEquals(2 * self::PRICE, $eSale['priceIncludingVat'], 'témoin : la vente ne réunit pas les deux contrats');
		$this->assertDue($eStructureAmap, 'next', self::PRICE, $date, [[$date, self::PRICE]], 'la vente créée');
		$this->assertEquals([self::PRICE], $this->dueOfTheDay($eStructureAmap), 'la carte du jour ne dit pas la somme de la tuile');

		$this->connect($this->userProducer);
		$this->updatePreparationStatus($eSale, \selling\Sale::DELIVERED);

		$this->assertDue($eStructureAmap, 'next', self::PRICE, $date, [[$date, self::PRICE]], 'la vente livrée');
		$this->assertEquals([$cSubscription->first()['id']], array_values($this->tab($eStructureAmap)->pieces[0]['cSubscription']->getIds()), 'la ligne de la vente nomme un contrat qu\'elle ne règle pas');
		$this->assertEquals([self::PRICE], $this->dueOfTheDay($eStructureAmap), 'la vente livrée, la carte du jour ne dit pas la somme de la tuile');
		$this->assertEquals([self::PRICE], $this->owedToProducer($eContract, 'cSaleOwed'), 'le producteur ne lit pas la somme de l\'adhérent');

		$this->payPartly($eSale, 8.0);

		// Un règlement hors de la cagnotte paie d'abord la part de la distribution : 8 € sur ses 10 €.
		$this->assertDue($eStructureAmap, 'next', 2.0, $date, [[$date, 2.0]], 'la vente réglée en partie');
		$this->assertEquals([2.0], $this->dueOfTheDay($eStructureAmap), 'la vente réglée en partie, la carte du jour ne dit pas la somme de la tuile');
		$this->assertEquals([2.0], $this->owedToProducer($eContract, 'cSaleOwed'), 'la vente réglée en partie, le producteur ne lit pas la somme de l\'adhérent');

	}

	/**
	 * Une vente de 20 €, 10 € au contrat réglé à la distribution et 10 € à celui de la cagnotte, qui en a 15 :
	 * la livraison ne débite que les 10 € de la cagnotte, et « Réglé » encaisse les 10 € qui restent, une fois.
	 */
	public function testTheWalletPaysItsShareAndTheSheetTheRest(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $cDistribution, $cSubscription] = $this->besideScene([Contract::SALE, Contract::WALLET]);

		$eDistribution = $this->nth($cDistribution, 0);
		$eSubscriptionWallet = $cSubscription->last();
		$date = $this->getDeliveryDate($eDistribution);

		// De quoi payer la vente entière : seule la part de la cagnotte retient un second débit
		$this->credit($eSubscriptionWallet, 25.0);

		$eSale = $this->deliveredSale($eContract, $eDistribution);

		$this->assertEquals([10.0, \selling\Sale::PARTIAL_PAID], $this->paid($eSale), 'la cagnotte ne règle pas sa seule part de la vente');
		$this->assertEquals(15.0, $this->balance($eSubscriptionWallet), 'la cagnotte n\'a pas perdu sa seule part');
		$this->assertEquals(0.0, $this->owedByWallet($eSubscriptionWallet), 'la cagnotte réclame encore une part qu\'elle a payée');

		$this->connect($this->userProducer);
		$this->assertFalse($this->inStructure($this->getStructure($this->structureFirst), fn() => SaleLib::debitWallet($this->saleWhole($eSale))), 'un second passage débite de nouveau la vente');
		$this->assertEquals(15.0, $this->balance($eSubscriptionWallet), 'un second passage reprend dans la cagnotte');

		$this->assertDue($eStructureAmap, 'next', self::PRICE, $date, [[$date, self::PRICE]], 'la part de la cagnotte débitée');
		$this->assertEquals([self::PRICE], $this->owedToProducer($eContract, 'cSaleOwed'), 'la part de la cagnotte débitée, le producteur ne lit pas la somme de l\'adhérent');

		$eSubscriptionRow = $this->sheetRow($eContract, $eDistribution, $cSubscription->first());

		$this->assertEquals([[$eSale['id']], self::PRICE, FALSE], [array_values($eSubscriptionRow['cSalePayable']->getIds()), $eSubscriptionRow['amountPayable'], $eSubscriptionRow['salePaid']], 'la feuille ne demande pas la seule part de la distribution');
		$this->assertEquals([], $eSubscriptionRow['eSale']['cPaymentPaid']->getIds(), 'la feuille nomme la cagnotte comme moyen de la part de la distribution');

		$this->assertEquals([\ViewAction::class, NULL], $this->collect($eContract, $eDistribution, $eSubscriptionRow), '« Réglé » est refusé');
		$this->assertEquals([20.0, \selling\Sale::PAID], $this->paid($eSale), '« Réglé » n\'encaisse pas le reste de la vente');
		$this->assertEquals([[\payment\MethodLib::WALLET, 10.0], [$eSubscriptionRow['cMethod']->first()['fqn'], 10.0]], $this->settlements($eSale), 'les deux parts ne sont pas deux règlements');
		$this->assertEquals(15.0, $this->balance($eSubscriptionWallet), '« Réglé » touche à la cagnotte');

		$this->assertEquals([\FailAction::class, 'SubscriptionDistribution::pay.empty'], $this->collect($eContract, $eDistribution, $eSubscriptionRow), 'un second « Réglé » passe');
		$this->assertEquals([20.0, \selling\Sale::PAID], $this->paid($eSale), 'un second « Réglé » encaisse de nouveau');

		$this->assertDue($eStructureAmap, 'none', 0.0, NULL, [], 'les deux parts réglées');
		$this->assertEquals([], $this->owedToProducer($eContract, 'cSaleOwed'), 'les deux parts réglées, le producteur attend encore la vente');

		// Un producteur dont une page est restée ouverte rejoue le geste sur la vente que cette page portait.
		$this->connect($this->userProducer);

		$fw = new \FailWatch();
		SaleLib::pay($eSubscriptionRow['cSalePayable'], $eSubscriptionRow['cMethod']->first());

		$this->assertTrue($fw->has('SubscriptionDistribution::pay.notOwed'), 'le règlement rejoué sur la vente soldée n\'est pas refusé');
		$this->assertEquals([20.0, \selling\Sale::PAID], $this->paid($eSale), 'le règlement rejoué encaisse de nouveau');

	}

	/**
	 * La même vente devant une cagnotte vide : « Réglé » n'encaisse que la part de la distribution, la feuille et
	 * l'adhérent ne demandent plus rien, la cagnotte réclame la sienne, et le crédit qui la couvre la débite.
	 */
	public function testAnEmptyWalletOwesItsShareAloneOnceTheRestIsCollected(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $cDistribution, $cSubscription] = $this->besideScene([Contract::SALE, Contract::WALLET]);

		$eDistribution = $this->nth($cDistribution, 0);
		$eSubscriptionWallet = $cSubscription->last();

		$eSale = $this->deliveredSale($eContract, $eDistribution);

		$this->assertEquals(self::PRICE, $this->owedByWallet($eSubscriptionWallet), 'la cagnotte vide ne réclame pas sa part');

		$eSubscriptionRow = $this->sheetRow($eContract, $eDistribution, $cSubscription->first());

		$this->assertEquals(self::PRICE, $eSubscriptionRow['amountPayable'], 'la feuille demande la part de la cagnotte');
		$this->assertEquals([\ViewAction::class, NULL], $this->collect($eContract, $eDistribution, $eSubscriptionRow), '« Réglé » est refusé');
		$this->assertEquals([10.0, \selling\Sale::PARTIAL_PAID], $this->paid($eSale), '« Réglé » encaisse la part de la cagnotte');

		// Le geste rejoué depuis une page restée ouverte : la vente est encore due, mais plus à la distribution.
		$fw = new \FailWatch();
		SaleLib::pay($eSubscriptionRow['cSalePayable'], $eSubscriptionRow['cMethod']->first());

		$this->assertTrue($fw->has('SubscriptionDistribution::pay.notOwed'), 'le règlement rejoué sur la seule part de la cagnotte n\'est pas refusé');
		$this->assertEquals([[$eSubscriptionRow['cMethod']->first()['fqn'], 10.0]], $this->settlements($eSale), 'le règlement rejoué écrit un second règlement');

		$eSubscriptionRow = $this->sheetRow($eContract, $eDistribution, $cSubscription->first());

		$this->assertEquals([0.0, [], TRUE], [$eSubscriptionRow['amountPayable'], $eSubscriptionRow['cSalePayable']->getIds(), $eSubscriptionRow['salePaid']], 'la feuille demande encore la vente dont seule la cagnotte doit sa part');
		$this->assertDue($eStructureAmap, 'none', 0.0, NULL, [], 'il ne reste que la part de la cagnotte');
		$this->assertEquals([], $this->owedToProducer($eContract, 'cSaleOwed'), 'le producteur attend à la distribution la part de la cagnotte');
		$this->assertEquals(self::PRICE, $this->owedByWallet($eSubscriptionWallet), 'la cagnotte ne réclame plus sa part');

		$this->credit($eSubscriptionWallet, 9.99);

		$this->assertEquals([10.0, \selling\Sale::PARTIAL_PAID], $this->paid($eSale), 'un solde d\'un centime trop court débite la vente');

		$this->credit($eSubscriptionWallet, 0.01);

		$this->assertEquals([20.0, \selling\Sale::PAID], $this->paid($eSale), 'le crédit qui couvre la part ne solde pas la vente');
		$this->assertEquals([0.0, 0.0], [$this->balance($eSubscriptionWallet), $this->owedByWallet($eSubscriptionWallet)], 'la cagnotte ne finit pas à zéro');

	}

	/** Annulée après son débit, la vente rend à la cagnotte la part prise, et pas davantage. */
	public function testTheNextMixedSaleAsksNothingOnceItsRestIsPaid(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $cDistribution] = $this->besideScene([Contract::SALE, Contract::WALLET]);

		$eDistribution = $this->nth($cDistribution, 0);
		$date = $this->getDeliveryDate($eDistribution);

		SaleLib::createByDistribution($this->producer($eContract), DistributionLib::getById($eDistribution['id']));

		$eSale = $this->saleOn($eDistribution);

		$this->assertEquals(2 * self::PRICE, $eSale['priceIncludingVat'], 'témoin : la vente ne réunit pas les deux contrats');

		$this->payPartly($eSale, 4.0);

		$this->assertDue($eStructureAmap, 'next', self::PRICE - 4.0, $date, [[$date, self::PRICE - 4.0]], 'la vente à venir réglée en partie');

		$this->payPartly($eSale, self::PRICE);

		$this->assertDue($eStructureAmap, 'none', 0.0, NULL, [], 'la vente à venir dont il ne reste que la part de la cagnotte');

		$this->connect($this->userProducer);

		$eProducer = $this->producer($eContract);

		WalletLib::fillByProducer($eProducer);

		$groups = SubscriptionPaymentLib::getModesByProducer($eProducer, FALSE)['sale']['groups'];

		$this->assertEquals([], array_values(array_filter($groups, fn(array $group) => $group['date'] === $date)), 'le producteur attend encore un règlement à cette distribution');

	}

	public function testAMixedSaleUndoneReturnsTheShareToTheWallet(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $cDistribution, $cSubscription] = $this->besideScene([Contract::SALE, Contract::WALLET]);

		$eSubscriptionWallet = $cSubscription->last();

		$this->credit($eSubscriptionWallet, 15.0);

		$eSale = $this->deliveredSale($eContract, $this->nth($cDistribution, 0));

		$this->assertEquals(5.0, $this->balance($eSubscriptionWallet), 'témoin : la cagnotte n\'est pas débitée');

		$this->updatePreparationStatus($eSale, \selling\Sale::CONFIRMED);

		$this->assertEquals([15.0, NULL], [$this->balance($eSubscriptionWallet), $this->paid($eSale)[0]], 'la vente défaite ne rend pas la part à la cagnotte');

		$this->updatePreparationStatus($eSale, \selling\Sale::DELIVERED);

		$this->assertEquals([5.0, 10.0], [$this->balance($eSubscriptionWallet), $this->paid($eSale)[0]], 'la vente livrée de nouveau ne reprend pas la part');

	}

	/**
	 * Avec une ligne sur facture, la vente attend sa facture : ni débit à la livraison, ni part réclamée par la
	 * cagnotte, et la feuille demande la vente entière, comme avant.
	 */
	public function testASaleWithAnInvoicedContractIsNeverDebited(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $cDistribution, $cSubscription] = $this->besideScene([Contract::SALE, Contract::WALLET, Contract::INVOICE]);

		$eDistribution = $this->nth($cDistribution, 0);

		$this->credit($cSubscription[array_keys($cSubscription->getArrayCopy())[1]], 50.0);

		$eSale = $this->deliveredSale($eContract, $eDistribution);

		$this->assertEquals(3 * self::PRICE, $eSale['priceIncludingVat'], 'témoin : la vente ne réunit pas les trois contrats');
		$this->assertEquals(NULL, $this->paid($eSale)[0], 'la cagnotte débite une vente qui a une ligne sur facture');
		$this->assertEquals(3 * self::PRICE, $this->sheetRow($eContract, $eDistribution, $cSubscription->first())['amountPayable'], 'la feuille ne demande plus la vente entière');

	}

	/**
	 * L'onglet Règlements du producteur : la vente partagée avec la cagnotte se règle par la feuille de sa date, et
	 * non par « Marquer réglée », qui solderait aussi la part de la cagnotte. Qui n'écrit pas les ventes du
	 * producteur n'a aucun des deux gestes.
	 */
	public function testAMixedSaleIsSettledOnTheSheetOnly(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->assertSaleGestures([Contract::SALE, Contract::WALLET], FALSE, TRUE);

	}

	/** Le témoin : la vente du seul contrat réglé à la distribution garde « Marquer réglée ». */
	public function testAnOrdinarySaleKeepsItsGesture(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->assertSaleGestures([Contract::SALE], TRUE, FALSE);

	}

	/**
	 * L'historique chez le producteur : la vente et son règlement à la distribution y comptent leur part, le débit
	 * de la cagnotte n'y est pas un règlement de cette part, et une part que la cagnotte n'a pas payée s'y lit seule.
	 */
	public function testTheHistorySplitsAMixedSale(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $cDistribution, $cSubscription] = $this->besideScene([Contract::SALE, Contract::WALLET]);

		$eDistribution = $this->nth($cDistribution, 0);
		$eSubscriptionWallet = $cSubscription->last();
		$kinds = [PaymentHistoryLib::SALE, PaymentHistoryLib::SALE_PAID, PaymentHistoryLib::WALLET_UNPAID];

		$eSale = $this->deliveredSale($eContract, $eDistribution);

		$this->assertEquals([[-10.0], [], [-10.0]], $this->inHistory($eContract, $kinds), 'la vente due compte deux fois une part');

		$this->collect($eContract, $eDistribution, $this->sheetRow($eContract, $eDistribution, $cSubscription->first()));

		$this->assertEquals([[-10.0], [10.0], [-10.0]], $this->inHistory($eContract, $kinds), 'le règlement à la distribution ne compte pas en entier pour sa part');

		$this->credit($eSubscriptionWallet, 10.0);

		$this->assertEquals([20.0, \selling\Sale::PAID], $this->paid($eSale), 'témoin : la cagnotte n\'a pas payé sa part');
		$this->assertEquals([[-10.0], [10.0], []], $this->inHistory($eContract, $kinds), 'le débit de la cagnotte change la part de la distribution');
		$this->assertEquals([[NULL]], $this->inHistory($eContract, [PaymentHistoryLib::SALE_PAID], 'total'), 'un règlement pris en entier se dit une part');

		$eDistributionNext = $this->nth($cDistribution, 1);
		$eSaleNext = $this->deliveredSale($eContract, $eDistributionNext);

		$eStructure = $this->getStructure($this->structureFirst);

		$this->inStructure($eStructure, fn() => \payment\PaymentTransactionLib::createForTransaction(\selling\SaleLib::getById($eSaleNext['id']), new \payment\Payment([
			'method' => \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CASH),
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => 15.0,
			'paidAt' => $this->getDeliveryDate($eDistributionNext)
		])));

		$this->assertEquals([[10.0, 10.0]], $this->inHistory($eContract, [PaymentHistoryLib::SALE_PAID]), 'un règlement qui déborde compte pour plus que la part de la distribution');
		$this->assertEquals([[NULL, 15.0]], $this->inHistory($eContract, [PaymentHistoryLib::SALE_PAID], 'total'), 'un règlement qui déborde ne dit pas son montant');

	}

	/**
	 * La cagnotte a payé sa part, puis le contrat réglé à la distribution passe lui aussi à la cagnotte. Le reste
	 * de la vente sortait de tous les écrans de l'AMAP, et aucune recharge ne le débitait.
	 */
	public function testAContractThatJoinsTheWalletLeavesItsShareToTheWallet(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $cDistribution, $cSubscription] = $this->besideScene([Contract::WALLET, Contract::SALE]);

		$eSubscription = $cSubscription->first();
		$eSubscriptionJoined = $cSubscription->last();

		$this->credit($eSubscription, self::PRICE);

		$eSale = $this->deliveredSale($eContract, $this->nth($cDistribution, 0));

		$this->assertEquals([self::PRICE, \selling\Sale::PARTIAL_PAID], $this->paid($eSale), 'témoin : la cagnotte n\'a pas payé sa seule part');
		$this->assertEquals(0.0, $this->owedByWallet($eSubscription), 'témoin : la cagnotte doit encore sa part');

		$this->connect(self::USER);
		$this->tune(ContractLib::getById($eSubscriptionJoined['contract']['id']), ['paymentMode' => Contract::WALLET]);
		$this->connect($this->userProducer);

		$this->assertEquals(self::PRICE, $this->owedByWallet($eSubscription), 'la cagnotte ne doit pas la part du contrat qui la rejoint');
		$this->assertEquals(self::PRICE, round(array_sum($this->owedBySubscriptions($eSubscription, $cSubscription)), 2), 'le bilan des deux contrats ne dit pas ce reste une seule fois');

		$this->credit($eSubscription, 6.0);

		$this->assertEquals([6.0, self::PRICE], [$this->balance($eSubscription), $this->paid($eSale)[0]], 'la cagnotte débite une fraction du reste');

		$this->credit($eSubscription, 4.0);

		$this->assertEquals([0.0, [2 * self::PRICE, \selling\Sale::PAID]], [$this->balance($eSubscription), $this->paid($eSale)], 'la recharge qui couvre le reste ne le débite pas');
		$this->assertEquals([[\payment\MethodLib::WALLET, self::PRICE], [\payment\MethodLib::WALLET, self::PRICE]], $this->settlements($eSale), 'le reste ne se règle pas en un seul débit');

	}

	/** Un acompte noté depuis Ventes sur une vente en cagnotte : le reste se doit, et se débite entier. */
	public function testAWalletSalePartlyPaidByHandOwesItsRestToTheWallet(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $cDistribution, $cSubscription] = $this->besideScene([Contract::WALLET]);

		$eSubscription = $cSubscription->first();
		$eSale = $this->deliveredSale($eContract, $this->nth($cDistribution, 0));

		$this->payByHand($eSale, 3.0);

		$this->assertEquals([3.0, \selling\Sale::PARTIAL_PAID], $this->paid($eSale), 'témoin : l\'acompte n\'est pas noté');
		$this->assertEquals(self::PRICE - 3.0, $this->owedByWallet($eSubscription), 'la cagnotte ne doit pas le reste d\'une vente réglée en partie');
		$this->assertEquals([$eSubscription['id'] => self::PRICE - 3.0], $this->owedBySubscriptions($eSubscription, $cSubscription), 'le bilan du contrat ne dit pas ce reste');

		$this->credit($eSubscription, 5.0);

		$this->assertEquals([5.0, 3.0], [$this->balance($eSubscription), $this->paid($eSale)[0]], 'la cagnotte débite une fraction du reste');

		$this->credit($eSubscription, 2.5);

		$this->assertEquals([0.5, [self::PRICE, \selling\Sale::PAID]], [$this->balance($eSubscription), $this->paid($eSale)], 'la recharge ne débite pas le seul reste');

		// Le producteur ajoute 5 € de produits à la vente suivante, que l'acompte paie pour leur part
		$eDistribution = $this->nth($cDistribution, 1);

		$this->setClock($this->getDeliveryDate($eDistribution).' 18:00:00');
		$this->connect($this->userProducer);

		SaleLib::createByDistribution($this->producer($eContract), DistributionLib::getById($eDistribution['id']));

		$this->itemOutside($this->saleOn($eDistribution), 5.0);
		$this->updatePreparationStatus($this->saleOn($eDistribution), \selling\Sale::DELIVERED);
		$this->payByHand($this->saleOn($eDistribution), 3.0);

		$this->assertEquals([$eSubscription['id'] => 8.0], $this->owedBySubscriptions($eSubscription, $cSubscription), 'le contrat doit la part des produits ajoutés à la vente');

	}

	/**
	 * Le même acompte sur une vente qui réunit un contrat à échéances et un contrat en cagnotte : il paie d'abord la
	 * part de la cagnotte libre, les échéances demandant déjà la leur.
	 */
	public function testAPartPaidByHandIsTakenFromTheFreeWalletFirst(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $cDistribution, $cSubscription] = $this->besideScene([Contract::SCHEDULE, Contract::WALLET]);

		[$eSubscriptionSchedule, $eSubscriptionWallet] = [$cSubscription->first(), $cSubscription->last()];

		$eSale = $this->deliveredSale($eContract, $this->nth($cDistribution, 0));

		$this->payByHand($eSale, 4.0);

		$eSaleUnpaid = $this->inStructure($this->structureProducerOf($eSubscriptionWallet), fn() => SaleLib::getWalletUnpaidByCustomer($this->customerProducer($eSubscriptionWallet)))->first();

		$this->assertEquals([self::PRICE, self::PRICE - 4.0], [$eSaleUnpaid['schedulePart'] ?? NULL, $eSaleUnpaid['walletPart'] ?? NULL], 'l\'acompte ne paie pas d\'abord la part de la cagnotte libre');
		$this->assertEquals(
			[$eSubscriptionSchedule['id'] => self::PRICE, $eSubscriptionWallet['id'] => self::PRICE - 4.0],
			$this->owedBySubscriptions($eSubscriptionWallet, $cSubscription),
			'le reste ne se partage pas entre les échéances et la cagnotte'
		);

		$this->payByHand($eSale, self::PRICE);

		$this->assertEquals(
			[$eSubscriptionSchedule['id'] => self::PRICE - 4.0, $eSubscriptionWallet['id'] => 0.0],
			$this->owedBySubscriptions($eSubscriptionWallet, $cSubscription),
			'un acompte qui dépasse la part libre ne paie pas ensuite les échéances'
		);

	}

	/**
	 * La vente réunit un contrat en cagnotte et un contrat sur facture : jusqu'à l'émission de la facture, la part de
	 * la cagnotte, qu'elle ne débite pas, n'était dite nulle part, et le producteur la lisait à rendre une fois les
	 * contrats résiliés.
	 */
	public function testAWalletShareWaitingForItsInvoiceReadsToInvoice(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $cDistribution, $cSubscription] = $this->besideScene([Contract::WALLET, Contract::INVOICE]);

		$eSubscription = $cSubscription->first();

		$this->credit($eSubscription, 15.0);

		$eSale = $this->deliveredSale($eContract, $this->nth($cDistribution, 0));

		$this->assertEquals([NULL, 15.0], [$this->paid($eSale)[0], $this->balance($eSubscription)], 'témoin : la cagnotte débite une vente à facturer');
		$this->assertDue($eStructureAmap, 'none', 0.0, NULL, [], 'une vente qui attend sa facture');

		$this->assertEquals(['toInvoice' => [self::PRICE, self::PRICE]], $this->invoiceTable($eContract), 'le tableau « Sur facture » ne porte pas la part de la cagnotte');
		$this->assertEquals([self::PRICE, self::PRICE], $this->uninvoiced($cSubscription), 'le bilan ne dit pas à facturer la part de la cagnotte');

		$eCustomer = $this->customerRow($eContract);

		$this->assertEquals(2 * self::PRICE, $eCustomer['toInvoice'], 'la ligne de l\'adhérent ne compte pas la part de la cagnotte à facturer');
		$this->assertEquals([$cSubscription->last()['contract']['id']], array_keys($eCustomer['toInvoiceDates']), 'le contrat en cagnotte propose une période à facturer, qu\'il n\'a pas');

		$upcoming = array_filter($this->upcoming($eContract, $eSubscription), fn(array $entry) => $entry['eSubscription']->is($eSubscription));

		$this->assertEquals(['invoice' => self::PRICE], array_filter(array_column(array_map(fn(array $entry) => ['mode' => $entry['eSubscription']['dueMode'], 'amount' => $entry['amount']], $upcoming), 'amount', 'mode'), fn(string $mode) => $mode === 'invoice', ARRAY_FILTER_USE_KEY), 'l\'historique ne dit pas cette part à venir sur facture');

		foreach($cSubscription as $eSubscriptionCanceled) {
			SubscriptionLib::cancel(SubscriptionLib::getById($eSubscriptionCanceled['id'], Subscription::getSelection()), ['endAt' => \Clock::date(), 'canceledReason' => '', 'canceledBy' => Subscription::PRODUCER, 'notify' => '0']);
		}

		$this->assertEquals(15.0 - self::PRICE, $this->customerRow($eContract)['toReturn'], 'l\'argent d\'une livraison à facturer se lit à rendre');

		$this->invoice($this->saleOn($this->nth($cDistribution, 0)), \selling\Invoice::CONFIRMED);

		$this->assertEquals(15.0 - self::PRICE, $this->customerRow($eContract)['toReturn'], 'l\'argent d\'une livraison que sa facture demande se lit à rendre');

		$this->payInvoice($this->saleOn($this->nth($cDistribution, 0))['invoice'], 2 * self::PRICE, \payment\MethodLib::CASH);

		$this->assertEquals(15.0, $this->customerRow($eContract)['toReturn'], 'la facture payée autrement garde l\'argent de la cagnotte');

	}

	/**
	 * La cagnotte paie sa part d'une vente mêlée, puis l'autre contrat passe sur facture : la vente attend une
	 * facture, et la part déjà payée se lisait à facturer une seconde fois.
	 */
	public function testAPartTheWalletHasPaidIsNotInvoicedAgain(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $cDistribution, $cSubscription] = $this->besideScene([Contract::WALLET, Contract::SALE]);

		$eSubscription = $cSubscription->first();

		$this->credit($eSubscription, self::PRICE);

		$this->assertEquals(self::PRICE, $this->paid($this->deliveredSale($eContract, $this->nth($cDistribution, 0)))[0], 'témoin : la cagnotte ne paie pas sa part de la vente mêlée');

		// La seconde distribution n'est payée par personne, et attend sa facture en entier
		$this->deliveredSale($eContract, $this->nth($cDistribution, 1));

		// Pour ce seul adhérent, son contrat se réglant toujours à la distribution pour les autres
		Subscription::model()->update($cSubscription->last(), ['paymentMode' => Contract::INVOICE, 'invoicing' => Contract::MONTHLY]);

		foreach($cSubscription as $key => $eSubscriptionRead) {
			$cSubscription[$key] = SubscriptionLib::getById($eSubscriptionRead['id'], Subscription::getSelection());
		}

		$this->assertEquals([self::PRICE, 2 * self::PRICE], $this->uninvoiced($cSubscription), 'le bilan dit à facturer une part que la cagnotte a payée');
		$this->assertEquals(2 * self::PRICE, $this->customerRow($eContract)['toInvoice'], 'la ligne de l\'adhérent compte une vente que l\'écran de facturation ne propose pas');
		$this->assertEquals([self::PRICE], array_values(array_column(array_filter($this->upcoming($eContract, $eSubscription), fn(array $entry) => $entry['eSubscription']->is($eSubscription) and $entry['eSubscription']['dueMode'] === 'invoice'), 'amount')), 'l\'historique annonce à venir une part que la cagnotte a payée');
		$this->assertEquals(3 * self::PRICE, array_sum($this->invoiceTable($eContract)['toInvoice']), 'le tableau « Sur facture » compte à facturer une part que la cagnotte a payée');

		$this->assertEquals(
			array_sum(array_column(array_filter($this->upcoming($eContract, $eSubscription), fn(array $entry) => $entry['eSubscription']['dueMode'] === 'invoice'), 'amount')),
			$this->customerRow($eContract)['dueAmounts']['invoice'],
			'la ligne de l\'adhérent ne range pas sur facture ce que son historique y annonce'
		);

		// Un acompte en espèces paie d'abord le contrat sur facture, puis la cagnotte pour ce qui le dépasse
		$this->payByHand($this->saleOn($this->nth($cDistribution, 1)), self::PRICE + 4.0);

		$this->assertEquals(self::PRICE - 4.0, $this->uninvoiced($cSubscription)[0], 'la part de la cagnotte ne suit pas l\'acompte');
		$this->assertEquals([self::PRICE - 4.0], array_values(array_column(array_filter($this->upcoming($eContract, $eSubscription), fn(array $entry) => $entry['eSubscription']->is($eSubscription) and $entry['eSubscription']['dueMode'] === 'invoice'), 'amount')), 'l\'historique annonce encore la part que l\'acompte a payée');

		$this->payByHand($this->saleOn($this->nth($cDistribution, 1)), self::PRICE - 4.0);

		$this->assertEquals(NULL, $this->uninvoiced($cSubscription)[0], 'une vente réglée en entier se lit encore à facturer pour la cagnotte');
		$this->assertEquals([], array_values(array_column(array_filter($this->upcoming($eContract, $eSubscription), fn(array $entry) => $entry['eSubscription']->is($eSubscription) and $entry['eSubscription']['dueMode'] === 'invoice'), 'amount')), 'l\'historique garde une ligne pour une vente réglée en entier');
		// Une facture en brouillon ne change pas ce partage
		$eSaleDraft = $this->deliveredSale($eContract, $this->nth($cDistribution, 2));

		$this->invoice($eSaleDraft, \selling\Invoice::DRAFT);
		$this->payPartly($this->saleOn($this->nth($cDistribution, 2)), self::PRICE + 4.0);

		$this->assertEquals(self::PRICE - 4.0, $this->uninvoiced($cSubscription)[0], 'le brouillon partage l\'acompte au prorata des deux contrats');

	}

	/**
	 * L'adhérent engagé chez un même producteur sur un contrat par mode, tous au même prix : leurs ventes et
	 * leurs factures les réunissent. La cagnotte n'est jamais créditée, et les échéances tombent après la saison.
	 *
	 * @return array l'AMAP, le premier contrat, les distributions, puis les souscriptions dans l'ordre des modes
	 */
	private function besideScene(array $paymentModes): array {

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->modeScene(array_shift($paymentModes));

		$eCustomer = $this->member($eStructureAmap);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);
		$cSubscription = new \Collection([$eSubscription['id'] => $eSubscription]);

		foreach($paymentModes as $paymentMode) {

			$this->connect(self::USER);

			$eContractBeside = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
			$this->tune($eContractBeside, ['paymentMode' => $paymentMode] + ($paymentMode === Contract::SCHEDULE ? ['paymentDates' => [$this->day(60), $this->day(70)]] : []));

			$eSubscriptionBeside = $this->engage($eStructureAmap, $eContractBeside, $eCustomer, $eProduct, $ePoint, $cDistribution);
			$cSubscription[$eSubscriptionBeside['id']] = $eSubscriptionBeside;

		}

		$this->connect($this->userProducer);

		return [$eStructureAmap, $eContract, $cDistribution, $cSubscription];

	}

	/**
	 * La même scène, la vente de la première distribution livrée puis facturée le jour même.
	 *
	 * @param float $credit ce que la cagnotte reçoit une fois la facture émise, et ne peut donc plus débiter seule
	 * @param \Closure|null $witness ce qui se lit entre la livraison et la facture
	 * @return array l'AMAP, le premier contrat, la facture, sa date, puis les souscriptions dans l'ordre des modes
	 */
	private function invoicedScene(array $paymentModes, float $credit = 0.0, ?\Closure $witness = NULL): array {

		[$eStructureAmap, $eContract, $cDistribution, $cSubscription] = $this->besideScene($paymentModes);

		$eDistribution = $this->nth($cDistribution, 0);
		$date = $this->getDeliveryDate($eDistribution);

		$this->setClock($date.' 08:00:00');

		SaleLib::createByDistribution($this->producer($eContract), DistributionLib::getById($eDistribution['id']));
		$this->updatePreparationStatus($this->saleOn($eDistribution), \selling\Sale::DELIVERED);

		if($witness !== NULL) {
			$witness($eStructureAmap, $cSubscription->first());
		}

		$this->invoice($this->saleOn($eDistribution), \selling\Invoice::CONFIRMED);

		if($credit > 0.0) {
			$this->credit($cSubscription->first(), $credit);
		}

		return [$eStructureAmap, $eContract, $this->saleOn($eDistribution)['invoice'], $date, $cSubscription];

	}

	/** La ligne de l'adhérent dans l'onglet Règlements de son producteur. */
	private function customerRow(Contract $eContract): \selling\Customer {

		$this->connect($this->userProducer);

		$eProducer = $this->producer($eContract);

		WalletLib::fillByProducer($eProducer);

		return SubscriptionPaymentLib::getCustomersByProducer($eProducer, FALSE)->first();

	}

	/** Le reste à venir de l'historique de l'adhérent chez son producteur. */
	private function upcoming(Contract $eContract, Subscription $eSubscription): array {

		$this->connect($this->userProducer);

		$eProducer = $this->producer($eContract);

		WalletLib::fillByProducer($eProducer);

		return SubscriptionPaymentLib::getUpcomingByCustomer($eProducer, $this->customerProducer($eSubscription));

	}

	/** @return list<?float> ce que le bilan de chaque contrat dit à facturer, dans l'ordre des souscriptions */
	private function uninvoiced(\Collection $cSubscription): array {

		return array_values($cSubscription->makeArray(fn(Subscription $eSubscription) => (
			BalanceLib::getByContract(ContractLib::getById($eSubscription['contract']['id']), wallets: TRUE)['cSubscription'][$eSubscription['id']]['owed']['uninvoiced'] ?? NULL
		)));

	}

	/** Un règlement que le producteur note en espèces depuis la vente. */
	private function payByHand(\selling\Sale $eSale, float $amount): void {

		\payment\PaymentTransactionLib::addCollection($this->saleWhole($eSale), new \Collection([new \payment\Payment([
			'method' => \payment\MethodLib::getById($this->methodCash()),
			'amountIncludingVat' => $amount,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date()
		])]));

	}

	/** @return array<int, float> ce que la cagnotte doit encore des ventes livrées, par souscription */
	private function owedBySubscriptions(Subscription $eSubscription, \Collection $cSubscription): array {

		return $this->inStructure($this->structureProducerOf($eSubscription), fn() => SaleLib::getWalletUnpaidBySubscriptions(new \Collection($cSubscription->makeArray(function(Subscription $eSubscription, int $id) {
			return new Subscription(['id' => $id, 'customerProducer' => $this->customerProducer($eSubscription)]);
		}, TRUE))));

	}

	/** Ce que la cagnotte de cet adhérent réclame sur ses ventes livrées. */
	private function owedByWallet(Subscription $eSubscription): float {
		return $this->inStructure($this->structureProducerOf($eSubscription), fn() => SaleLib::getWalletUnpaidByCustomer($this->customerProducer($eSubscription))->sum('walletPart'));
	}

	/**
	 * Les montants des lignes du tableau « Sur facture » du producteur, par groupe, sans groupe quand le
	 * tableau ne paraît pas.
	 *
	 * @return array<string, list<float>>
	 */
	private function invoiceTable(Contract $eContract): array {

		$this->connect($this->userProducer);

		$eProducer = $this->producer($eContract);

		WalletLib::fillByProducer($eProducer);

		$amounts = [];

		foreach(SubscriptionPaymentLib::getModesByProducer($eProducer, FALSE)['invoice']['groups'] ?? [] as $group) {
			$amounts[$group['type']] = array_column([...$group['rows'], ...$group['fold']], 'amount');
		}

		return $amounts;

	}

	/** L'onglet Règlements du producteur, ouvert sur « Sur facture ». */
	private function paymentsTab(Contract $eContract): string {

		$this->connect($this->userProducer);

		return $this->renderView('ferme/'.$this->structureFirst.'/amap/'.$this->producer($eContract)['id'].'/reglements', 'amap/index', '/ferme/{id}/amap/{amap}/reglements', ['mode' => 'invoice']);

	}

	/**
	 * Ce que l'onglet Règlements du producteur dit à encaisser sur les ventes (`cSaleOwed`) ou les factures
	 * (`cInvoiceOwed`) de son seul adhérent.
	 *
	 * @return list<float>
	 */
	private function owedToProducer(Contract $eContract, string $property): array {

		$this->connect($this->userProducer);

		$eProducer = $this->producer($eContract);

		WalletLib::fillByProducer($eProducer);

		return array_values(SubscriptionPaymentLib::getCustomersByProducer($eProducer, FALSE)->first()[$property]->getColumn('owed'));

	}
	/**
	 * Les factures de l'historique de l'adhérent chez le producteur, en négatif, puis leurs règlements, dans
	 * leur ordre.
	 *
	 * @return array{list<float>, list<float>}
	 */
	private function invoiceInHistory(Contract $eContract): array {
		return $this->inHistory($eContract, [PaymentHistoryLib::INVOICE, PaymentHistoryLib::INVOICE_PAID]);
	}

	/** Les sommes de l'historique de l'adhérent chez le producteur, par genre de ligne demandé, dans leur ordre. */
	private function inHistory(Contract $eContract, array $kinds, string $key = 'amount'): array {

		$this->connect($this->userProducer);

		$eProducer = $this->producer($eContract);

		WalletLib::fillByProducer($eProducer);

		$eCustomer = SubscriptionPaymentLib::getCustomersByProducer($eProducer, FALSE)->first();
		$lines = array_reverse(PaymentHistoryLib::getByCustomer($eProducer, PaymentHistoryLib::getCustomer($eProducer, $eCustomer['id'], FALSE), FALSE)['lines']);

		return array_map(
			fn(string $kind) => array_values(array_column(array_filter($lines, fn(array $line) => $line['kind'] === $kind), $key)),
			$kinds
		);

	}

	/**
	 * Les sommes que la carte du jour de l'adhérent demande, sur l'ensemble de ses paniers.
	 *
	 * @return list<float>
	 */
	private function dueOfTheDay(\structure\Structure $eStructureAmap): array {

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$amounts = $this->viewData('amap/'.$eStructureAmap['id'])->eDistributionHome['cSubscriptionDistribution']->makeArray(fn(SubscriptionDistribution $eSubscriptionDistribution) => $eSubscriptionDistribution['amountDue']);

		return array_values(array_filter($amounts, fn(?float $amount) => $amount !== NULL));

	}

	/** Les distributions que l'adhérent a gardées à la signature. */
	private function kept(Subscription $eSubscription): array {

		return SubscriptionDistribution::model()
			->select(['distribution'])
			->whereSubscription($eSubscription)
			->whereStatus(SubscriptionDistribution::KEPT)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->getColumnCollection('distribution')
			->getIds();

	}

	/**
	 * La tuile et l'onglet, lus par leurs routes au nom de l'adhérent : la tuile dit cet état, cette somme et
	 * cette date, et l'onglet ces ventes et ces factures, chacune `[date, montant]`.
	 */
	private function assertDue(\structure\Structure $eStructureAmap, string $state, float $amount, ?string $date, array $pieces, string $when): array {

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$payments = $this->viewData('amap/'.$eStructureAmap['id'])->payments;

		$this->assertEquals([$state, $amount, $date], [$payments['state'], $payments['amount'], $payments['date']], $when.' : la tuile ne dit pas ce qui est dû');
		$this->assertEquals($pieces, array_map(fn(array $piece) => [$piece['date'], $piece['amount']], $this->tab($eStructureAmap)->pieces), $when.' : l\'onglet ne dit pas ce qui est dû');

		return $payments;

	}

	/** Ce que la route de l'onglet Règlements prépare pour l'adhérent. */
	private function tab(\structure\Structure $eStructureAmap): \stdClass {

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		return $this->viewData(ltrim(HomeUi::urlSpace($eStructureAmap, 'payment'), '/'));

	}

	/** L'onglet Règlements, rendu comme sa vue le rend. */
	private function space(\stdClass $data): string {
		return SubscriptionPaymentUi::getSpace($data->eStructure, $data->cSubscriptionPayment, $data->pieces, $data->cWalletRefund, $data->cCustomerWallet, $data->cMembershipDue, $data->cSubscriptionSecond);
	}

	/** Les échéances de l'onglet Règlements, sans les rangs d'un report. */
	private function scheduled(\structure\Structure $eStructureAmap): array {
		return array_values(array_unique($this->tab($eStructureAmap)->cSubscriptionPayment->makeArray(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['id'])));
	}

	/** La tuile Règlements, rendue comme la vue du tableau de bord la rend. */
	private function tile(\structure\Structure $eStructureAmap): string {

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$data = $this->viewData('amap/'.$eStructureAmap['id']);

		return new HomeUi()->getTilePayments($data->eStructure, $data->cSubscriptionRunning, $data->payments, $data->cCustomerWallet, $data->cMembershipDue);

	}

	/** La scène, le contrat passé au mode voulu, que `PaymentModeTest` éprouve par la route des réglages. */
	private function modeScene(string $paymentMode): array {

		$this->connect(self::USER);

		$scene = $this->scene(3, self::PRICE);

		$this->tune($scene[1], ['paymentMode' => $paymentMode]);

		return $scene;

	}

	/** L'adhérent dont on lit Mon espace, relié au compte salarié du décor. */
	private function member(\structure\Structure $eStructureAmap): \selling\Customer {
		return $this->customer($eStructureAmap, 'Agathe', $this->getUser($this->userEmployee), 'zzagathe-reglements@example.org');
	}

	/** Le jour qui suit cette distribution de tant de jours. */
	private function after(Distribution $eDistribution, int $days): string {
		return new \DateTimeImmutable($this->getDeliveryDate($eDistribution))->modify('+'.$days.' days')->format('Y-m-d');
	}

	private function saleOn(Distribution $eDistribution): \selling\Sale {

		return \selling\Sale::model()
			->select(['id', 'priceIncludingVat', 'preparationStatus', 'invoice'])
			->whereShopDate($eDistribution['shopDate'])
			->get();

	}

	private function payments(Subscription $eSubscription): \Collection {

		return SubscriptionPayment::model()
			->select(['id', 'dueAt', 'amount'])
			->whereSubscription($eSubscription)
			->sort(['dueAt' => SORT_ASC])
			->getCollection();

	}

	/** Écrit en direct : ce sont les deux colonnes que `PaymentTransactionLib::recalculate()` laisse après un règlement partiel. */
	private function payPartly(\Element $eElement, float $amount): void {
		$eElement::model()->update($eElement, ['paymentStatus' => $eElement::PARTIAL_PAID, 'paymentAmount' => $amount]);
	}

	/** Un règlement de cette facture, par l'entrée du produit : le moyen décide de la part qu'il paie d'abord. */
	private function payInvoice(\selling\Invoice $eInvoice, float $amount, string $method): void {

		$eStructure = $this->getStructure($this->structureFirst);

		$this->inStructure($eStructure, fn() => \payment\PaymentTransactionLib::createForTransaction(\selling\InvoiceLib::getById($eInvoice['id']), new \payment\Payment([
			'method' => \payment\MethodLib::getByFqn($eStructure, $method),
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => $amount,
			'paidAt' => \Clock::date()
		])));

	}

	/**
	 * La facture de cette vente, par la route que l'écran de facturation poste. La fiche légale est écrite en
	 * direct et non par `build()` : elle n'est pas ce que le test éprouve, et la facture ne veut que les trois
	 * colonnes que lit `isLegalInfo()`.
	 */
	private function invoice(\selling\Sale $eSale, string $status): void {

		\structure\Structure::model()->update($this->getStructure($this->structureFirst), [
			'legalName' => 'zzTest Fournil du Chemin creux',
			'legalCity' => 'Auch',
			'siret' => '00000000000000'
		]);

		$this->connect($this->userProducer);

		$this->assertEquals(\RedirectAction::class, $this->executePage('selling/invoice:doCreateMonthly', [
			'structure' => $this->structureFirst,
			'sales' => [(string)$eSale['id']],
			'date' => \Clock::date(),
			'dueDate' => '',
			'paymentCondition' => '',
			'header' => '',
			'footer' => '',
			'status' => $status
		])[0], 'témoin : la facture de la vente est refusée');

	}

	/** Un crédit de la cagnotte de l'adhérent chez le producteur, sans `build()` : le cas veut un solde exact. */
	private function credit(Subscription $eSubscription, float $amount): void {

		$eCustomerProducer = $this->customerProducer($eSubscription);

		$this->inStructure($this->structureProducerOf($eSubscription), function() use($eCustomerProducer, $amount) {

			$eCustomer = \selling\CustomerLib::getById($eCustomerProducer['id']);

			\payment\WalletLib::create(new \payment\Wallet([
				'customer' => $eCustomer,
				'structure' => $eCustomer['structure'],
				'source' => \payment\Wallet::IN_MANUAL,
				'amount' => $amount,
				'description' => 'zzTest règlements',
				'createdAt' => \Clock::datetime()
			]));

		});

	}

	/** La vente de cette distribution, créée puis livrée le jour même. */
	private function deliveredSale(Contract $eContract, Distribution $eDistribution): \selling\Sale {

		$this->setClock($this->getDeliveryDate($eDistribution).' 08:00:00');
		$this->connect($this->userProducer);

		SaleLib::createByDistribution($this->producer($eContract), DistributionLib::getById($eDistribution['id']));

		$eSale = $this->saleOn($eDistribution);

		$this->updatePreparationStatus($eSale, \selling\Sale::DELIVERED);

		return $eSale;

	}

	/** @return array{?float, ?string} ce que la vente a reçu, et son état de règlement */
	private function paid(\selling\Sale $eSale): array {

		$eSaleRead = $this->saleWhole($eSale);

		return [$eSaleRead['paymentAmount'], $eSaleRead['paymentStatus']];

	}

	private function saleWhole(\selling\Sale $eSale): \selling\Sale {

		return \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereId($eSale)
			->get();

	}

	/** @return list<array{string, float}> le moyen et la somme de chaque règlement payé de la vente, dans leur ordre */
	private function settlements(\selling\Sale $eSale): array {

		return array_values(\payment\Payment::model()
			->select(['method' => ['fqn'], 'amountIncludingVat'])
			->whereSale($eSale)
			->whereStatus(\payment\Payment::PAID)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\payment\Payment $ePayment) => [$ePayment['method']['fqn'], $ePayment['amountIncludingVat']]));

	}

	/** Le solde de la cagnotte de l'adhérent chez le producteur, zéro tant qu'elle n'est pas ouverte. */
	private function balance(Subscription $eSubscription): float {
		return round(\selling\Customer::model()->whereId($this->customerProducer($eSubscription))->getValue('wallet') ?? 0.0, 2);
	}

	/**
	 * Le rang de cette souscription sur la feuille du producteur. Les rattachements sont mémoïsés par processus
	 * (`ProducerLib::$cProducerByProducer`), donc ceux d'une page lue plus tôt dans la méthode.
	 */
	private function sheetRow(Contract $eContract, Distribution $eDistribution, Subscription $eSubscription): Subscription {

		$this->connect($this->userProducer);

		new \ReflectionProperty(ProducerLib::class, 'cProducerByProducer')->setValue(NULL, []);

		$eProducer = $this->producer($eContract);

		return $this->viewData('ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].'/distributions/'.$eDistribution['id'].'/feuille')->cProducer[$eProducer['id']]['cSubscription'][$eSubscription['id']];

	}

	/** « Réglé » sur ce rang de la feuille, par le premier moyen qu'il propose. */
	private function collect(Contract $eContract, Distribution $eDistribution, Subscription $eSubscriptionRow): array {

		$this->connect($this->userProducer);

		new \ReflectionProperty(ProducerLib::class, 'cProducerByProducer')->setValue(NULL, []);

		return $this->executePage('amap/sheet:doPay', [
			'id' => $this->structureFirst,
			'origin' => 'producer',
			'producer' => $this->producer($eContract)['id'],
			'distribution' => $eDistribution['id'],
			'subscription' => $eSubscriptionRow['id'],
			'method' => $eSubscriptionRow['cMethod']->first()['id']
		]);

	}

	/** Le lendemain de sa livraison, les deux gestes de la vente dans « À chaque distribution », et ceux qu'en a un lecteur. */
	private function assertSaleGestures(array $paymentModes, bool $pay, bool $paySheet): void {

		[, $eContract, $cDistribution] = $this->besideScene($paymentModes);

		$eDistribution = $this->nth($cDistribution, 0);
		$eSale = $this->deliveredSale($eContract, $eDistribution);

		// Une vente sans moyen de règlement n'a pas d'état de règlement, et « Marquer réglée » ne se propose qu'à celle
		// qui en a un (`Sale::acceptPayPayment()`) : il est posé ici comme le pose le choix d'un moyen.
		\selling\Sale::model()->update($eSale, ['paymentStatus' => \selling\Sale::NOT_PAID]);

		$this->setClock($this->after($eDistribution, 1).' 08:00:00');

		$group = $this->saleGroup($eContract);

		$this->assertEquals([TRUE, [$eSale['id']], [self::PRICE]], [$group['alert'], array_map(fn(array $row) => $row['eSale']['id'], $group['rows']), array_column($group['rows'], 'amount')], 'la vente en retard ne se lit pas à la part de la distribution');
		$this->assertEquals([$pay, $paySheet], [$group['rows'][0]['pay'], $group['rows'][0]['paySheet']], 'la vente n\'a pas son geste');

		$screen = $this->renderView('ferme/'.$this->structureFirst.'/amap/'.$this->producer($eContract)['id'].'/reglements', 'amap/index', '/ferme/{id}/amap/{amap}/reglements', ['mode' => 'sale']);

		$this->assertEquals($pay, str_contains($screen, 'updatePaymentStatusCollection'), 'l\'écran et la donnée ne disent pas le même « Marquer réglée »');
		$this->assertTrue(str_contains($screen, SheetUi::url($eDistribution, $this->producer($eContract))), 'la vente ne mène pas à sa feuille');

		$this->connect($this->userEmployee);

		$group = $this->saleGroup($eContract);

		$this->assertEquals([FALSE, FALSE], [$group['rows'][0]['pay'], $group['rows'][0]['paySheet']], 'qui n\'écrit pas les ventes du producteur a un geste de règlement');

	}

	/** Le premier groupe de « À chaque distribution » dans l'onglet Règlements du producteur, lu par le compte connecté. */
	private function saleGroup(Contract $eContract): array {

		$eProducer = $this->producer($eContract);

		WalletLib::fillByProducer($eProducer);

		return SubscriptionPaymentLib::getModesByProducer($eProducer, FALSE)['sale']['groups'][0];

	}

	private function customerProducer(Subscription $eSubscription): \selling\Customer {

		return Subscription::model()
			->select(['customerProducer'])
			->whereId($eSubscription)
			->get()['customerProducer'];

	}

}
?>
