<?php
namespace pass;

/**
 * Un abonnement réglé en plusieurs fois (`PaymentLib`) : le prix découpé au centime inférieur, le reste sur la dernière
 * échéance, chacune un jour de livraison ; la garde qui n'accepte qu'une somme d'échéances, jugée sur toute la vente même
 * depuis la facture finale ; la facture de l'abonnement, qui reprend les factures d'acompte de ses premiers règlements
 * (`PassFixtureTest::invoicePaid()`) ; un acompte rendu par son avoir, qui remet une échéance à
 * régler ; l'export des ventes sans facture qui écarte la souscription.
 *
 * Lancement : dev/test package=pass file=Schedule
 */
class ScheduleTest extends PassFixtureTest {

	public function testBuild(): void {

		$eOffer = $this->createOffer();
		$dates = OfferLib::getDates($eOffer, OfferLib::getStarts($eOffer)[0]);

		$cPayment = PaymentLib::build(new Pass(['structure' => $this->eStructure, 'offer' => $eOffer, 'price' => 100.0, 'deliveries' => 6]), 3, $dates);

		$this->assertEquals([33.33, 33.33, 33.34], array_values($cPayment->getColumn('amount')), 'le reste va sur la dernière échéance');
		$this->assertEquals([$dates[0], $dates[2], $dates[4]], array_values($cPayment->getColumn('dueAt')), 'six livraisons en trois fois tombent aux livraisons 1, 3 et 5');

		$cPaymentOnce = PaymentLib::build(new Pass(['structure' => $this->eStructure, 'offer' => $eOffer, 'price' => 30.0, 'deliveries' => 6]), 1, $dates);

		$this->assertEquals([[30.0], [$dates[0]]], [array_values($cPaymentOnce->getColumn('amount')), array_values($cPaymentOnce->getColumn('dueAt'))], 'en une fois, le prix entier à la première livraison');

		$ePassWallet = new Pass(['structure' => $this->eStructure, 'offer' => new Offer(['paymentMode' => Offer::WALLET]), 'price' => 30.0, 'deliveries' => 6]);

		$this->assertTrue(PaymentLib::build($ePassWallet, 1, $dates)->empty(), 'réglé par la cagnotte, aucune échéance');

		$this->assertEquals(6, PaymentLib::getMax(6, 30.0));
		$this->assertEquals(Payment::model()->getPropertyRange('position')[1], PaymentLib::getMax(40, 30.0));
		$this->assertEquals(5, PaymentLib::getMax(6, 0.05), 'pas d\'échéance à 0 €');

	}

	// Une offre à nombre de livraisons, sans date : une échéance par mois, ramenée au dernier jour d'un mois plus court
	public function testBuildMonthly(): void {

		$this->setClock('2027-01-31 10:00:00');

		$eOffer = new Offer(['paymentMode' => Offer::SUBSCRIPTION]);
		$cPayment = PaymentLib::build(new Pass(['structure' => $this->eStructure, 'offer' => $eOffer, 'price' => 30.0, 'deliveries' => 10]), 3, []);

		$this->assertEquals(['2027-01-31', '2027-02-28', '2027-03-31'], array_values($cPayment->getColumn('dueAt')));

	}

	public function testSubscribeTooMany(): void {

		$this->assertTrue($this->fails(fn() => $this->subscribe($this->createOffer(), ['payments' => 7])), 'pas plus d\'échéances que de livraisons');

	}

	public function testDepositsThenFinal(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3] + $this->getPaid(\Clock::date()));

		$cPayment = PaymentLib::getByPass($ePass);
		$this->assertEquals([10.0, 10.0, 10.0], array_values($cPayment->getColumn('amount')));

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);

		$this->assertEquals(\selling\Sale::PARTIAL_PAID, $eSale['paymentStatus']);
		$this->assertTrue($eSale['invoice']->empty(), 'pas de facture finale avant le solde');
		$this->assertEquals([10.0], $this->getDepositAmounts($eSale), 'décor : la première échéance a sa facture d\'acompte');

		// Un montant qui ne couvre pas une échéance entière est refusé
		$this->assertTrue($this->addPayment($eSale, 5.0), 'un règlement qui n\'est pas une échéance est refusé');

		$this->assertFalse($this->addPayment($eSale, 10.0));
		$this->assertEquals([10.0, 10.0], $this->getDepositAmounts($eSale), 'décor : le deuxième règlement aussi');

		$ePass['sale'] = $eSale;
		PaymentLib::fill($ePass);
		$this->assertEquals([TRUE, TRUE, FALSE], array_values($ePass['cPayment']->getColumn('paid')), 'les échéances couvertes sont réglées, sans compter deux fois les acomptes');

		$this->assertFalse($this->addPayment($eSale, 10.0));

		$eSale = \selling\SaleLib::getById($eSale['id']);
		$this->assertTrue($eSale['invoice']->notEmpty(), 'décor : soldée, la facture créée');

		$eInvoice = \selling\InvoiceLib::getById($eSale['invoice']['id']);

		$this->assertEquals(2, count($eInvoice['deposits']), 'la facture finale reprend les deux acomptes');
		$this->assertEquals(20.0, $eInvoice['paymentDepositAmount']);

		// Depuis la facture finale, la garde voit aussi les règlements des acomptes
		$this->assertTrue(\payment\PaymentTransactionLib::acceptAmountAdded($eInvoice, 0.0), 'la facture finale soldée est acceptée telle quelle');

	}

	/**
	 * Un acompte dont la génération a planté ferme la facture de l'abonnement, qui ne reprend qu'un acompte généré. Une fois
	 * généré, elle se crée et reprend les deux acomptes.
	 */
	public function testDepositFailedThenFinal(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3] + $this->getPaid(\Clock::date()));
		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);

		$this->assertFalse($this->addPayment($eSale, 10.0));

		$eInvoiceFailed = \selling\Invoice::model()
			->select(['id'])
			->whereDepositSale($eSale)
			->sort(['id' => SORT_DESC])
			->get();

		\selling\Invoice::model()->update($eInvoiceFailed, [
			'status' => \selling\Invoice::CONFIRMED,
			'generation' => \selling\Invoice::PROCESSING,
			'generationAt' => date('Y-m-d H:i:s', strtotime(\Clock::datetime().' - 2 hours'))
		]);

		$this->assertFalse($this->addPayment($eSale, 10.0), 'le règlement qui solde n\'est pas refusé');

		$eSale = \selling\SaleLib::getById($eSale['id']);
		$this->assertEquals(\selling\Sale::PAID, $eSale['paymentStatus']);

		\selling\InvoiceLib::failGeneration(\selling\InvoiceLib::getById($eInvoiceFailed['id'], \selling\Invoice::getSelection()));

		$eInvoiceFailed = \selling\InvoiceLib::getById($eInvoiceFailed['id'], \selling\Invoice::getSelection());

		$this->assertEquals(\selling\Invoice::CONFIRMED, $eInvoiceFailed['status'], 'l\'acompte n\'est pas remis au brouillon');
		$this->assertEquals(\selling\Invoice::WAITING, $eInvoiceFailed['generation']);

		$this->assertEquals([\FailAction::class, ['Invoice::depositWaiting']], $this->describeAction($this->postInvoice($eSale)), 'la facture attend l\'acompte, et le dit');
		$this->assertTrue(\selling\SaleLib::getById($eSale['id'])['invoice']->empty(), 'rien n\'est écrit');

		self::setGenerated($eInvoiceFailed);

		$this->assertTrue($this->postInvoice($eSale) instanceof \RedirectAction, 'l\'acompte généré, elle se crée');

		$eSale = \selling\SaleLib::getById($eSale['id']);
		$this->assertTrue($eSale['invoice']->notEmpty(), 'elle est sur la vente');

		$eInvoice = \selling\InvoiceLib::getById($eSale['invoice']['id']);

		$this->assertEquals(\selling\Invoice::FINAL, $eInvoice['profile']);
		$this->assertEquals(2, count($eInvoice['deposits']), 'la finale reprend les deux acomptes');
		$this->assertEquals(20.0, $eInvoice['paymentDepositAmount']);

	}

	/**
	 * 100 € en trois échéances, deux réglées, puis le premier acompte rendu par son avoir : le reçu ne couvre plus que la
	 * 1re échéance, quand le cumul des règlements avait atteint la 2e. Les trois gardent leur montant et leur date, le reste
	 * du prix est à régler, et le règlement suivant couvre de nouveau la 2e.
	 */
	public function testDepositCredited(): void {

		$ePass = $this->subscribe($this->createOffer(['price' => 100.0]), ['payments' => 3] + $this->getPaid(\Clock::date()));
		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);

		$this->assertFalse($this->addPayment($eSale, 33.33));

		$this->assertEquals([[33.33, TRUE], [33.33, TRUE], [33.34, FALSE]], $this->readPayments($ePass), 'témoin : deux échéances réglées');

		$dates = array_values(PaymentLib::getByPass($ePass)->getColumn('dueAt'));

		$this->creditFirstDeposit($ePass);
		$this->generateDeposits($eSale);

		$ePassRead = PassLib::getById($ePass['id']);
		PaymentLib::fill($ePassRead);

		$this->assertEquals([[33.33, TRUE], [33.33, FALSE], [33.34, FALSE]], $this->readPayments($ePass), 'la 1re seule est réglée, aucune n\'est réduite');
		$this->assertEquals($dates, array_values($ePassRead['cPayment']->getColumn('dueAt')), 'à leurs dates');
		$this->assertEquals([33.33, 66.67], [$ePassRead['paymentPaid'], $ePassRead['paymentLeft']], 'ce qui est réglé, et le reste du prix');

		$this->assertFalse($this->addPayment(\selling\SaleLib::getById($eSale['id']), 33.33));

		$this->assertEquals([[33.33, TRUE], [33.33, TRUE], [33.34, FALSE]], $this->readPayments($ePass), 'la 2e de nouveau réglée');

	}

	/** La finale reprend l'acompte et son avoir, qui s'annulent : le client doit tout le prix. */
	public function testDepositCreditedThenFinal(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 2] + $this->getPaid(\Clock::date()));
		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);

		$this->creditFirstDeposit($ePass);
		$this->generateDeposits($eSale);

		$cInvoice = \selling\Invoice::model()
			->select(['id', 'number', 'priceIncludingVat'])
			->whereDepositSale($eSale)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$this->assertEquals([15.0, -15.0], array_values($cInvoice->getColumn('priceIncludingVat')), 'témoin : l\'acompte et son avoir');

		$this->assertFalse($this->addPayment(\selling\SaleLib::getById($eSale['id']), 30.0));

		$eSale = \selling\SaleLib::getById($eSale['id']);

		if($this->assertDecorPresent($eSale['invoice']->notEmpty(), 'la finale du décor, créée après le règlement des 30 €') === FALSE) {
			return;
		}

		$eInvoice = \selling\InvoiceLib::getById($eSale['invoice']['id'], \selling\Invoice::getSelection());

		$this->assertEquals(array_values($cInvoice->getColumn('id')), $eInvoice['deposits'], 'l\'acompte et son avoir repris');
		$this->assertEquals([0.0, 30.0], [$eInvoice['paymentDepositAmount'], $eInvoice['netPriceIncludingVat']], 'ils s\'annulent, et le client doit tout');

		\selling\SaleLib::fillForInvoice($eInvoice);

		$html = new \selling\PdfUi()->getInvoice($eInvoice, \structure\StructureLib::getById($this->eStructure['id']));

		foreach($cInvoice as $eInvoiceDeposit) {
			$this->assertTrue(str_contains($html, $eInvoiceDeposit['number']), 'le PDF nomme '.$eInvoiceDeposit['number']);
		}

	}

	// Livrée sans facture finale, la souscription sous acompte n'entre pas dans l'export des ventes sans facture
	public function testPreaccountingExcluded(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3] + $this->getPaid(\Clock::date()));

		$search = new \Search(['ids' => [$ePass['sale']['id']]]);

		$this->assertEquals(0, \preaccounting\SaleLib::filterForAccountingCheck($this->eStructure, $search)->select(['id'])->getCollection()->count());

		$ePassOnce = $this->subscribe($this->createOffer(['name' => 'Panier en une fois']), $this->getPaid(\Clock::date()), $this->getCustomerOther());

		$this->assertTrue(\selling\SaleLib::getById($ePassOnce['sale']['id'])['invoice']->notEmpty(), 'décor : en une fois, la vente facturée');

	}

	private function getDepositAmounts(\selling\Sale $eSale): array {

		return array_values(\selling\Invoice::model()
			->select(['priceIncludingVat'])
			->whereDepositSale($eSale)
			->whereProfile(\selling\Invoice::DEPOSIT)
			->sort(['id' => SORT_ASC])
			->getColumn('priceIncludingVat'));

	}

	// Un règlement noté au panneau de la vente, puis les factures du décor ; rend TRUE s'il est refusé
	private function addPayment(\selling\Sale $eSale, float $amount): bool {

		$cMethod = \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer());

		return $this->fails(fn() => self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection($eSale, new \Collection([
			new \payment\Payment([
				'structure' => $this->eStructure,
				'method' => $cMethod->first(),
				'amountIncludingVat' => $amount,
				'status' => \payment\Payment::PAID,
				'paidAt' => \Clock::date(),
			])
		]))));

	}

	private function fails(\Closure $callback): bool {

		try {
			$callback();
		} catch(\FailAction) {
			return TRUE;
		}

		return FALSE;

	}

}
?>
