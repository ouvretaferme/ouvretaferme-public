<?php
namespace preaccounting;

/**
 * La souscription d'un abonnement hors AMAP, dans les quatre régimes.
 *
 * La souscription est la seule écriture des abonnements qui entre en comptabilité : une vente `SALE`, livrée du jour,
 * facturée quand son règlement est noté (`\pass\PassLib::subscribe()`), avec une ligne par taux sur le produit de
 * l'offre. Les ventes de livraison ne sont pas facturées et restent hors de la préaccomptabilité, qui ne lit que les
 * ventes `SALE` et `MARKET` (`SaleLib::countDeliveredByMonth()`).
 *
 * Le prix de la souscription est un acompte sur des biens livrés plus tard, dont la taxe est exigible à
 * l'encaissement (CGI, art. 269, 2, a ; repris au 1er janvier 2027 par CIBS, art. L214-2) : la facture prend la date du
 * règlement, et ses lignes sont des biens.
 *
 * Lancement : dev/test package=preaccounting file=PassSchedule
 */
class PassScheduleTest extends FecFixtureTest {

	/**
	 * La TVA de la souscription à chaque taux, calculée à la main. Le contenu vaut 2 x 3,00 € de courgettes et 1 x 3,00 € de
	 * fleurs : les 30,00 € sont 20,00 € à 5,5 % et 10,00 € à 20 %. Le hors taxes s'arrondit d'abord, la TVA est ce qui reste :
	 * - 20,00 / 1,055 = 18,96 de hors taxes, donc 1,04 de TVA ;
	 * - 10,00 / 1,20 = 8,33 de hors taxes, donc 1,67 de TVA.
	 */
	private const array VAT_SUBSCRIPTION = ['5.5' => 1.04, '20' => 1.67];
	private const float VAT_SUBSCRIPTION_TOTAL = 2.71;

	/**
	 * La TVA d'un acompte de 10,00 €, le tiers de la souscription : 6,67 € à 5,5 % et le reste, 3,33 €, à 20 %. Sa TVA
	 * s'arrondit d'abord, et son hors taxes est ce qui reste. C'est le tiers de la TVA de la souscription, taux par taux,
	 * `round($payment['vatPart'] * $vatValues['vat'], 2)` dans `RatioTransactionLib::splitByPayments()` :
	 * - 1,04 / 3 = 0,3467, donc 0,35 ;
	 * - 1,67 / 3 = 0,5567, donc 0,56. Repartir des 3,33 € donnerait 0,555, entre 0,55 et 0,56 : la règle ne le fait pas.
	 */
	private const array VAT_DEPOSIT = ['5.5' => 0.35, '20' => 0.56];
	private const float VAT_DEPOSIT_TOTAL = 0.91;

	/** L'assujettissement de la structure avant le cas, que la transaction ne rend pas à sa mémoire. */
	private bool $hasVat;

	public function setUp(): void {

		parent::setUp();

		$this->hasVat = \structure\Structure::getConnected()->conf()['hasVat'];

		// Les acomptes que le produit génère lui-même reçoivent une page blanche pour PDF : leur rendu passerait par
		// www.dev, qui ne voit pas la transaction du test
		\main\PdfLib::setBlank(TRUE);

	}

	public function tearDown(): void {

		\main\PdfLib::setBlank(FALSE);

		parent::tearDown();

		\structure\Structure::getConnected()->conf()['hasVat'] = $this->hasVat;

	}

	/** Réglée à l'ajout, puis facturée du jour, en biens : les écritures de la souscription valent le prix de l'offre. */
	public function testSubscriptionInvoiceEachRegime(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->setRegime($accountingMode);
			$this->setHasVat($hasVat);

			// L'offre et l'abonnement portent `createdBy`
			$this->setAdminOnline();

			$ePass = $this->subscribe($this->createOffer());

			$eSale = \selling\SaleLib::getById($ePass['sale']['id']);

			$this->assertTrue($eSale['invoice']->notEmpty(), $label.' : la souscription du décor est facturée');
			$this->assertEquals(30.0, $eSale['priceIncludingVat'], $label.' : la vente vaut le prix de l\'offre');

			$cItem = \selling\Item::model()
				->select(['nature', 'vatRate'])
				->whereSale($eSale)
				->getCollection();

			$vatRates = array_map(fn(int|float $vatRate) => (float)$vatRate, $cItem->getColumn('vatRate'));
			sort($vatRates);

			$this->assertEquals($hasVat ? [5.5, 20.0] : [0.0], $vatRates, $label.' : une ligne par taux');
			$this->assertEquals([\selling\Item::GOOD], array_values(array_unique($cItem->getColumn('nature'))), $label.' : des biens');

			$eInvoice = \selling\InvoiceLib::getById($eSale['invoice']['id']);

			$this->assertEquals(\Clock::date(), $eInvoice['date'], $label.' : la facture est du jour');

			$this->assertInvoiceConsistent($accountingMode, $hasVat, $eInvoice, $label.', facture de la souscription');

		});

	}

	/**
	 * Réglée après coup, la souscription n'a pas de facture tant que le producteur ne la crée pas. Il la crée du jour, que
	 * le règlement soit du jour ou de la veille, et le règlement garde sa date.
	 */
	public function testInvoiceEachRegime(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->setRegime($accountingMode);
			$this->setHasVat($hasVat);

			// L'offre et l'abonnement portent `createdBy`
			$this->setAdminOnline();

			$eOffer = $this->createOffer();

			// Réglée du jour, après coup
			$eSale = $this->payAfter($this->subscribe($eOffer, paid: FALSE), \Clock::date());
			$eInvoice = \selling\InvoiceLib::getById($eSale['invoice']['id']);

			$this->assertEquals(\Clock::date(), $eInvoice['date'], $label.' : la facture est du jour');
			$this->assertInvoiceConsistent($accountingMode, $hasVat, $eInvoice, $label.', règlement après coup');

			// Réglée de la veille, facturée aujourd'hui
			$paidAt = date('Y-m-d', strtotime(\Clock::date().' - 1 day'));

			$eSale = $this->payAfter($this->subscribe($eOffer, paid: FALSE), $paidAt);
			$eInvoice = \selling\InvoiceLib::getById($eSale['invoice']['id']);

			$this->assertEquals($paidAt, $eSale['paidAt'], $label.' : le règlement garde sa date');
			$this->assertEquals(\Clock::date(), $eInvoice['date'], $label.' : la facture est du jour');
			$this->assertTrue($eInvoice['date'] > $paidAt, $label.' : postérieure au règlement');
			$this->assertInvoiceConsistent($accountingMode, $hasVat, $eInvoice, $label.', règlement de la veille');

		});

	}

	/**
	 * Une souscription réglée en trois fois avant le retrait des acomptes automatiques (2026-12-24) porte une facture
	 * d'acompte par règlement, du montant encaissé (BOI-TVA-BASE-20-10, § 65), que le décor crée. La facture créée au solde
	 * reprend les deux acomptes. Livrée sans facture finale, la souscription n'entre pas dans l'export des ventes sans
	 * facture, qui la compterait une seconde fois.
	 */
	public function testScheduleEachRegime(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->setRegime($accountingMode);
			$this->setHasVat($hasVat);

			// L'offre et l'abonnement portent `createdBy`
			$this->setAdminOnline();

			$ePass = $this->subscribe($this->createOffer(), payments: 3);
			$eSale = \selling\SaleLib::getById($ePass['sale']['id']);

			$this->assertTrue($eSale['invoice']->empty(), $label.' : pas de facture finale avant le solde');
			$this->assertEquals(0, SaleLib::filterForAccountingCheck($this->getStructureAccounting(), new \Search(['ids' => [$eSale['id']]]))->select(['id'])->getCollection()->count(), $label.' : hors de l\'export des ventes sans facture');

			$this->pay($eSale, 10.0);

			$cInvoiceDeposit = \selling\Invoice::model()
				->select(['id'])
				->whereDepositSale($eSale)
				->sort(['id' => SORT_ASC])
				->getCollection();

			$this->assertEquals(2, $cInvoiceDeposit->count(), $label.' : une facture d\'acompte par règlement');

			foreach($cInvoiceDeposit as $eInvoiceDeposit) {

				$eInvoiceDeposit = \selling\InvoiceLib::getById($eInvoiceDeposit['id']);

				$this->assertEquals(\selling\Invoice::DEPOSIT, $eInvoiceDeposit['profile'], $label);
				$this->assertEquals(10.0, $eInvoiceDeposit['priceIncludingVat'], $label.' : l\'acompte vaut le montant encaissé');
				$this->assertDepositFec($accountingMode, $hasVat, $eInvoiceDeposit, $label);

			}

			$this->pay($eSale, 10.0);

			$eSale = \selling\SaleLib::getById($eSale['id']);
			$this->assertTrue($eSale['invoice']->notEmpty(), $label.' : la facture finale est créée au solde');

			$eInvoice = \selling\InvoiceLib::getById($eSale['invoice']['id']);

			$this->assertEquals(2, count($eInvoice['deposits']), $label.' : la finale reprend les deux acomptes');
			$this->assertEquals(30.0, $eInvoice['priceIncludingVat'], $label.' : la finale vaut le prix');
			$this->assertEquals(10.0, $eInvoice['netPriceIncludingVat'], $label.' : reste à payer de la finale, le prix moins les acomptes');

		});

	}

	/**
	 * La même souscription, une fois importées toutes ses pièces : les deux acomptes puis la finale rendent à chaque taux la
	 * TVA de la souscription, au centime, et l'avance est soldée. Trois pièces arrondies comme un acompte en feraient
	 * 2,73 € pour 2,71 € dus : la finale porte ce que les acomptes ont laissé (`RatioTransactionLib::splitByVat()`).
	 *
	 * Le partage des 30,00 € sur les factures, dont TVA :
	 * - premier acompte : 6,67 € dont 0,35 à 5,5 %, 3,33 € dont 0,56 à 20 % ;
	 * - second acompte : 6,67 € dont 0,35 à 5,5 %, 3,33 € dont 0,56 à 20 % ;
	 * - ce que la finale ajoute aux deux acomptes : 6,66 € dont 0,34 à 5,5 %, 3,34 € dont 0,55 à 20 % ;
	 * - en tout, le total de la finale : 20,00 € dont 1,04 à 5,5 %, 10,00 € dont 1,67 à 20 %, soit 27,29 € hors taxes.
	 */
	public function testScheduleImportedEachRegime(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->openAccount(self::ACCOUNT_SALE, 'Produits du décor');

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->setRegime($accountingMode);
			$this->setHasVat($hasVat);

			// L'offre et l'abonnement portent `createdBy`
			$this->setAdminOnline();

			$eOffer = $this->createOffer();

			// Le plan agricole ne donne pas de compte d'office à un abonnement (`AccountSetting::PRODUCT_PASS_CLASSES`) : sans
			// compte sur les produits du contenu, l'import écarte les factures
			foreach($eOffer['cOfferProduct'] as $eOfferProduct) {

				$eProduct = \product\ProductLib::getById($eOfferProduct['product']['id']);
				$eProduct['privateAccountNumber'] = self::ACCOUNT_SALE;

				\product\ProductLib::update($eProduct, ['privateAccountNumber']);

			}

			$eSale = \selling\SaleLib::getById($this->subscribe($eOffer, payments: 3)['sale']['id']);

			$this->pay($eSale, 10.0);

			$cInvoiceDeposit = \selling\Invoice::model()
				->select(\selling\Invoice::getSelection())
				->whereDepositSale($eSale)
				->sort(['id' => SORT_ASC])
				->getCollection();

			$hashes = $this->importPaid($cInvoiceDeposit);

			$this->assertEquals($hasVat ? ['5.5' => 13.34, '20' => 6.66] : ['0' => 20.0], $this->getOperationsByRate($hashes, \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS), $label.' : les deux acomptes sont une avance au 4191');

			$this->pay($eSale, 10.0);

			$eInvoice = \selling\InvoiceLib::getById(\selling\SaleLib::getById($eSale['id'])['invoice']['id']);

			// Générée par la passe des factures, la finale prend son numéro, sans lequel l'import l'écarte
			// (`ImportLib::getUnnumberedInvoice()`)
			\pass\PassFixtureTest::setGenerated($eInvoice);

			// Sur les factures : la TVA de chaque acompte, et ce que la pièce de la finale en porte encore
			$class = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) ? \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT : \account\AccountSetting::VAT_SELL_PENDING_CLASS;

			$vatByPiece = $cInvoiceDeposit->makeArray(fn(\selling\Invoice $eInvoiceDeposit) => $this->getInvoiceVat($eInvoiceDeposit));
			$vatByPiece[] = $this->getLinesByRate($this->generateInvoice($this->getInvoiceForFec($eInvoice['id'])), $class);

			$this->assertEquals($cInvoiceDeposit->getIds(), $eInvoice['deposits'], $label.' : la finale reprend les deux acomptes');
			$this->assertEquals($hasVat ? [self::VAT_DEPOSIT, self::VAT_DEPOSIT, ['5.5' => 0.34, '20' => 0.55]] : [[], [], []], $vatByPiece, $label.' : la TVA de chaque acompte, puis ce que la finale y ajoute');
			$this->assertEquals($hasVat ? self::VAT_SUBSCRIPTION : [], $this->getInvoiceVat($eInvoice), $label.' : la TVA de la finale, acomptes repris');

			// Au journal, toutes pièces importées
			$hashes = [...$hashes, ...$this->importPaid(new \Collection([$eInvoice]))];

			// Jugé en tout : au journal, chaque pièce arrondit sa part du prix à chaque taux (`RatioTransactionLib::splitByPayments()`),
			// et le hors taxes d'un taux peut s'écarter d'un centime de celui de la facture
			$this->assertEquals($hasVat ? 27.29 : 30.0, round(array_sum($this->getOperationsByRate($hashes, '70')), 2), $label.' : le hors taxes de la souscription, en tout');
			$this->assertEquals($hasVat ? self::VAT_SUBSCRIPTION : [], $this->getOperationsByRate($hashes, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT), $label.' : la TVA de chaque taux au 44571');
			$this->assertEquals([], $this->getOperationsByRate($hashes, \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS), $label.' : l\'avance est soldée au 4191');
			$this->assertEquals([], $this->getOperationsByRate($hashes, \account\AccountSetting::VAT_TO_REGULATE_DEPOSIT_CLASS), $label.' : la TVA à régulariser est soldée au 44587');

			// La bascule du 44588 au règlement ne porte pas de taux : il se solde en tout
			$this->assertEquals(0.0, round(array_sum($this->getOperationsByRate($hashes, \account\AccountSetting::VAT_SELL_PENDING_CLASS)), 2), $label.' : la TVA en attente est soldée au 44588');

		});

	}

	/**
	 * Rapproche d'un mouvement bancaire le chèque de 10 € de chaque facture, puis importe le mois.
	 *
	 * @return string[] les empreintes des pièces écrites : le règlement, et la facture à l'engagement
	 */
	private function importPaid(\Collection $cInvoice): array {

		$paymentIds = [];

		foreach($cInvoice as $eInvoice) {
			$paymentIds[$eInvoice['id']] = $this->reconcileInvoicePayment($eInvoice, 10.0)['payment']['id'];
		}

		ImportLib::do($this->getStructureAccounting(), 'invoice', substr(\Clock::date(), 0, 7).'-01', new \cash\Register(), \invoicing\Invoicing::OUT);

		$hashes = [];

		foreach($paymentIds as $invoiceId => $paymentId) {

			$hashPayment = \payment\PaymentLib::getById($paymentId)['accountingHash'];

			$this->assertTrue($hashPayment !== NULL, 'le règlement de la facture est importé');

			$hashes = [...$hashes, $hashPayment, \selling\InvoiceLib::getById($invoiceId)['accountingHash']];

		}

		return array_values(array_filter($hashes));

	}

	/**
	 * Un acompte dont la génération a échoué ne fait pas refuser le règlement qui solde, et ferme la facture de
	 * l'abonnement (`InvoiceLib::handleDepositsBeforeCreate()`). La passe remet l'acompte en attente au lieu du brouillon
	 * (`InvoiceLib::failGeneration()`). Généré, il la rouvre, et elle reprend les deux acomptes, du jour quand le solde est
	 * de la veille. Le chemin passe sans erreur par l'observateur de création de facture
	 * (`\bank\SellingObserverLib::invoiceCreated()`) dans les quatre régimes.
	 */
	public function testDepositFailedEachRegime(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->setRegime($accountingMode);
			$this->setHasVat($hasVat);

			// L'offre et l'abonnement portent `createdBy`
			$this->setAdminOnline();

			$ePass = $this->subscribe($this->createOffer(), payments: 3);
			$eSale = \selling\SaleLib::getById($ePass['sale']['id']);

			$this->pay($eSale, 10.0);

			// La génération du second acompte a planté il y a deux heures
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

			$paidAt = date('Y-m-d', strtotime(\Clock::date().' - 1 day'));

			$this->pay($eSale, 10.0, $paidAt);

			$eSale = \selling\SaleLib::getById($eSale['id']);

			$this->assertEquals(\selling\Sale::PAID, $eSale['paymentStatus'], $label.' : le règlement qui solde est validé');
			$this->assertTrue($eSale['invoice']->empty(), $label.' : aucune finale ne nait du solde');
			$this->assertEquals(['Invoice::depositWaiting'], $this->invoice($ePass), $label.' : la facture attend l\'acompte');

			$eInvoiceFailed = \selling\InvoiceLib::getById($eInvoiceFailed['id'], \selling\Invoice::getSelection());

			\selling\InvoiceLib::failGeneration($eInvoiceFailed);

			$eInvoiceFailed = \selling\InvoiceLib::getById($eInvoiceFailed['id'], \selling\Invoice::getSelection());

			$this->assertEquals(\selling\Invoice::CONFIRMED, $eInvoiceFailed['status'], $label.' : l\'acompte n\'est pas remis au brouillon');
			$this->assertEquals(\selling\Invoice::WAITING, $eInvoiceFailed['generation'], $label.' : l\'acompte repart en attente');

			\pass\PassFixtureTest::setGenerated($eInvoiceFailed);

			$this->assertTrue(\selling\SaleLib::getById($eSale['id'])['invoice']->empty(), $label.' : l\'acompte généré ne crée pas la finale');
			$this->assertEquals([], $this->invoice($ePass), $label.' : le producteur la crée');

			$eSale = \selling\SaleLib::getById($eSale['id']);

			$eInvoice = \selling\InvoiceLib::getById($eSale['invoice']['id']);

			$this->assertEquals(2, count($eInvoice['deposits']), $label.' : la finale reprend les deux acomptes');
			$this->assertEquals(10.0, $eInvoice['netPriceIncludingVat'], $label.' : reste à payer de la finale, le prix moins les acomptes');
			$this->assertEquals(\Clock::date(), $eInvoice['date'], $label.' : la finale est du jour');
			$this->assertTrue($eInvoice['date'] > $paidAt, $label.' : postérieure au solde');

		});

	}

	/**
	 * Résilié avant toute livraison, l'abonnement rend ses deux acomptes de 10 € (`\pass\PassLib::cancel()`) : chaque
	 * avoir d'acompte, remboursé le jour même, passe exactement les écritures de son acompte en sens inverse, compte par
	 * compte, dans les quatre régimes. En trésorerie et au livre des recettes, l'avoir négatif ne laisse aucun reste
	 * à ventiler (`RatioTransaction`) : l'égalité au miroir le constate. Sans TVA, ni l'acompte ni l'avoir n'en portent.
	 */
	public function testDepositCreditNoteEachRegime(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->setRegime($accountingMode);
			$this->setHasVat($hasVat);

			// L'offre et l'abonnement portent `createdBy`
			$this->setAdminOnline();

			$ePass = $this->subscribe($this->createOffer(), payments: 3);
			$eSale = \selling\SaleLib::getById($ePass['sale']['id']);

			$this->pay($eSale, 10.0);

			$this->assertEquals(2, \selling\Invoice::model()
				->whereDepositSale($eSale)
				->whereStatus(\selling\Invoice::GENERATED)
				->count(), $label.' : témoin, deux acomptes émis');

			$this->assertTrue(\pass\PassLib::cancel(new \pass\Pass(['id' => $ePass['id'], 'canceledReason' => NULL, 'cancelEnd' => 0]), new \payment\Payment([
				'method' => $this->getMethodCheck(),
				'paidAt' => \Clock::date(),
			])), $label.' : résilié');

			$cInvoiceCredit = \selling\Invoice::model()
				->select(['id', 'creditNoteOf'])
				->whereDepositSale($eSale)
				->whereCreditNoteOf('!=', NULL)
				->getCollection();

			$this->assertEquals(2, $cInvoiceCredit->count(), $label.' : un avoir par acompte');

			foreach($cInvoiceCredit as $eInvoiceCredit) {

				$fecDeposit = $this->getFecRounded($eInvoiceCredit['creditNoteOf']['id']);
				$fecCredit = $this->getFecRounded($eInvoiceCredit['id']);

				$this->assertEquals(array_map(fn($value) => round(-$value, 2), $fecDeposit), $fecCredit, $label.' : l\'avoir d\'acompte passe les écritures de l\'acompte en sens inverse');
				$this->assertEquals($hasVat, ($fecCredit['44587000'] ?? 0.0) !== 0.0, $label.' : TVA sur l\'avoir selon l\'assujettissement');

			}

		});

	}

	/**
	 * La facture de l'abonnement, créée par le producteur.
	 *
	 * @return list<string> Les refus, aucun quand elle est créée
	 */
	private function invoice(\pass\Pass $ePass): array {

		$fw = new \FailWatch();

		try {
			\pass\PassFixtureTest::createInvoices($ePass['sale']);
		} catch(\Exception $e) {
			if($fw->ok()) {
				throw $e;
			}
		}

		return array_column($fw->get(), 1);

	}

	// Les écritures d'une facture, sommées par compte et arrondies au centime
	private function getFecRounded(int $invoiceId): array {

		$eInvoice = \selling\InvoiceLib::getById($invoiceId);
		\selling\InvoiceLib::associateDocument($eInvoice);

		$fec = array_map(fn($value) => round($value, 2), $this->aggregateFec($this->generateInvoice($this->getInvoiceForFec($invoiceId))));
		ksort($fec);

		return $fec;

	}

	/**
	 * Les écritures d'une facture d'acompte de 10 €, celles que le moteur passe pour tout acompte (`FecLib`) : l'avance
	 * reçue au crédit de 4191, contre le client en comptabilité d'engagement, et sa TVA, exigible à l'encaissement,
	 * au débit de 44587 et au crédit de 44588 en engagement, de 44571 au livre des recettes. Le test constate ces
	 * écritures, il ne les fonde pas.
	 */
	private function assertDepositFec(string $accountingMode, bool $hasVat, \selling\Invoice $eInvoice, string $label): void {

		\selling\InvoiceLib::associateDocument($eInvoice);

		$lines = $this->generateInvoice($this->getInvoiceForFec($eInvoice['id']));
		$fec = $this->aggregateFec($lines);

		$vat = round($eInvoice['vat'] ?? 0.0, 2);
		$cashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

		$expected = ['41910000' => -10.0];

		if($cashReceipts === FALSE) {
			$expected['41100000'] = 10.0;
		}

		if($vat > 0.0) {
			$expected['44587000'] = $vat;
			$expected[$cashReceipts ? '44571000' : '44588000'] = -$vat;
		}

		ksort($expected);
		ksort($fec);

		$this->assertEquals($expected, array_map(fn($value) => round($value, 2), $fec), $label.', facture d\'acompte : écritures');
		$this->assertVat($accountingMode, $eInvoice, $lines, $hasVat ? self::VAT_DEPOSIT : [], $hasVat ? self::VAT_DEPOSIT_TOTAL : 0.0, $label.', facture d\'acompte');

	}

	/**
	 * La TVA de la facture et celle que ses écritures créditent, chacune face à un montant écrit en clair : comparées l'une
	 * à l'autre, elles s'accorderaient aussi sur une TVA fausse.
	 *
	 * @param array<string, float> $vatByRate
	 */
	private function assertVat(string $accountingMode, \selling\Invoice $eInvoice, array $lines, array $vatByRate, float $total, string $label): void {

		$class = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) ? \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT : \account\AccountSetting::VAT_SELL_PENDING_CLASS;

		$this->assertEquals($vatByRate, $this->getInvoiceVat($eInvoice), $label.' : la TVA de chaque taux');
		$this->assertEquals($total, round($eInvoice['vat'] ?? 0.0, 2), $label.' : la TVA totale');
		$this->assertEquals($vatByRate, $this->getLinesByRate($lines, $class), $label.' : la TVA de chaque taux au crédit du '.$class);
		$this->assertEquals($total, round(array_sum($this->getLinesByRate($lines, $class)), 2), $label.' : la TVA totale au crédit du '.$class);

	}

	/**
	 * Une échéance réglée au panneau de règlement de la vente, par le mode du décor, puis les factures que le décor lui
	 * donne (`\pass\PassFixtureTest::runDepositsWithoutPdf()`).
	 */
	private function pay(\selling\Sale $eSale, float $amount, ?string $paidAt = NULL): void {

		\pass\PassFixtureTest::runDepositsWithoutPdf($this->getStructureFull(), fn() => \payment\PaymentTransactionLib::addCollection($eSale, new \Collection([
			new \payment\Payment([
				'structure' => $this->getStructureFull(),
				'method' => $this->getMethodCheck(),
				'amountIncludingVat' => $amount,
				'status' => \payment\Payment::PAID,
				'paidAt' => $paidAt ?? \Clock::date(),
			])
		])));

	}

	/** Une livraison livrée crée une vente au prorata, qui n'est ni facturée ni lue par la préaccomptabilité. */
	public function testDeliverySaleOutOfAccounting(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->setRegime($accountingMode);
			$this->setHasVat($hasVat);

			// L'offre et l'abonnement portent `createdBy`
			$this->setAdminOnline();

			$ePass = $this->subscribe($this->createOffer());

			$eDelivery = \pass\Delivery::model()
				->select(\pass\Delivery::getSelection() + ['pass' => \pass\Pass::getSelection()])
				->wherePass($ePass)
				->wherePosition(1)
				->get();

			$date = $eDelivery['date'];
			$before = SaleLib::countDeliveredByMonth($this->getStructureAccounting(), $date, $date)->sum('count');

			\pass\DeliveryLib::done($eDelivery);

			$eDelivery = \pass\DeliveryLib::getById($eDelivery['id']);
			$eSale = \selling\SaleLib::getById($eDelivery['sale']['id']);

			$this->assertEquals(\selling\Sale::PASS, $eSale['profile'], $label.' : la vente de livraison est une vente d\'abonnement');
			$this->assertTrue($eSale['invoice']->empty(), $label.' : la vente de livraison n\'est pas facturée');
			$this->assertEquals($before, SaleLib::countDeliveredByMonth($this->getStructureAccounting(), $date, $date)->sum('count'), $label.' : la préaccomptabilité ne compte pas la vente de livraison');

		});

	}

	private function assertInvoiceConsistent(string $accountingMode, bool $hasVat, \selling\Invoice $eInvoice, string $label, float $amount = 30.0): void {

		\selling\InvoiceLib::associateDocument($eInvoice);

		$eInvoice = $this->getInvoiceForFec($eInvoice['id']);

		$fec = $this->generateInvoice($eInvoice);

		// Le livre des recettes n'a pas de contrepartie client : la recette et sa TVA suivent l'encaissement
		if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {

			$totals = $this->totals($fec);

			$this->assertEquals(0.0, $totals['debit'], $label.' : aucune contrepartie client au débit');
			$this->assertEquals($amount, $totals['credit'], $label.' : produits et TVA valent le montant de la facture');
			$this->assertEquals(round($eInvoice['vat'] ?? 0.0, 2), $this->vatTotal($fec), $label.' : la TVA de la facture');

		} else {
			$this->assertSelfConsistent($fec, $eInvoice['priceIncludingVat'], $eInvoice['vat'] ?? 0.0, $label);
		}

		$this->assertVat($accountingMode, $eInvoice, $fec, $hasVat ? self::VAT_SUBSCRIPTION : [], $hasVat ? self::VAT_SUBSCRIPTION_TOTAL : 0.0, $label);

	}

	/** @return array<string, float> la TVA que la facture porte à chaque taux */
	private function getInvoiceVat(\selling\Invoice $eInvoice): array {
		return $this->sumByRate(array_map(fn(array $vat) => [$vat['vatRate'], $vat['vat']], $eInvoice['vatByRate']));
	}

	/** @return array<string, float> le crédit moins le débit d'une classe de comptes, à chaque taux, dans les lignes d'une pièce */
	private function getLinesByRate(array $lines, string $class): array {

		$lines = array_filter($lines, fn(array $line) => str_starts_with((string)$line[FecLib::FEC_COLUMN_ACCOUNT_LABEL], $class));

		return $this->sumByRate(array_map(fn(array $line) => [$line[FecLib::EXTRA_FEC_COLUMN_VAT_RATE], $line[FecLib::FEC_COLUMN_CREDIT] - $line[FecLib::FEC_COLUMN_DEBIT]], $lines));

	}

	/**
	 * Le crédit moins le débit d'une classe de comptes, à chaque taux, dans les écritures importées. Une ligne de taxe
	 * rattachée à sa ligne de produit en prend le taux, comme la déclaration le lit.
	 *
	 * @return array<string, float>
	 */
	private function getOperationsByRate(array $hashes, string $class): array {

		$cOperation = \journal\Operation::model()
			->select(['vatRate', 'type', 'amount', 'operation' => ['vatRate']])
			->whereHash('IN', $hashes)
			->whereAccountLabel('LIKE', $class.'%')
			->getCollection();

		return $this->sumByRate($cOperation->makeArray(fn(\journal\Operation $eOperation) => [
			$eOperation['operation']->empty() ? $eOperation['vatRate'] : $eOperation['operation']['vatRate'],
			($eOperation['type'] === \journal\Operation::CREDIT) ? $eOperation['amount'] : -$eOperation['amount']
		]));

	}

	/**
	 * @param array<array{?float, float}> $amounts le taux et le montant de chaque ligne
	 * @return array<string, float> la somme de chaque taux, sans les taux soldés
	 */
	private function sumByRate(array $amounts): array {

		$sums = [];

		foreach($amounts as [$vatRate, $amount]) {
			$rate = (string)(float)$vatRate;
			$sums[$rate] = round(($sums[$rate] ?? 0.0) + $amount, 2);
		}

		ksort($sums);

		return array_filter($sums, fn(float $sum) => $sum !== 0.0);

	}

	// Le règlement noté depuis la vente, par le mode du décor, puis la facture créée par le producteur
	private function payAfter(\pass\Pass $ePass, string $paidAt): \selling\Sale {

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);

		$this->assertTrue($eSale['invoice']->empty(), 'sans règlement, la souscription attend sa facture');

		\payment\PaymentTransactionLib::updateNotPaidMethod($eSale, $this->getMethodCheck());
		\payment\PaymentTransactionLib::updatePaid($eSale, [], $paidAt);

		$eSale = \selling\SaleLib::getById($eSale['id']);

		$this->assertEquals([\selling\Sale::PAID, TRUE], [$eSale['paymentStatus'], $eSale['invoice']->empty()], 'réglée, la souscription attend encore sa facture');
		$this->assertEquals([], $this->invoice($ePass), 'le producteur la crée');

		return \selling\SaleLib::getById($eSale['id']);

	}

	private function setHasVat(bool $hasVat): void {

		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;

	}

	/** Une offre à rythme de six livraisons à 30 €, d'un produit à 5,5 % et d'un produit à 20 %. */
	private function createOffer(): \pass\Offer {

		$eStructure = $this->getStructureFull();

		$eProductReduced = $this->createProduct('Courgette du décor');
		$eProductNormal = $this->createProduct('Fleurs du décor');

		// La grille porte 20 en entier : une recherche stricte de 20.0 ne le trouverait pas
		$vatRates = \product\ProductSetting::getVatRates($eStructure);
		$vat = array_find_key($vatRates, fn(int|float|null $vatRate) => (float)$vatRate === 20.0);

		// Sans build() : le décor veut un second taux, que le formulaire du produit poserait par la même colonne
		\product\Product::model()->update($eProductNormal, ['vat' => (int)$vat]);

		$this->assertEquals(
			[5.5, 20.0],
			array_map(fn(\product\Product $eProduct) => (float)$vatRates[\product\ProductLib::getById($eProduct['id'])['vat']], [$eProductReduced, $eProductNormal]),
			'décor : un produit à 5,5 % et un produit à 20 %'
		);

		$numbers = [
			$eProductReduced['id'] => 2,
			$eProductNormal['id'] => 1,
		];

		$eOffer = new \pass\Offer([
			'structure' => $eStructure,
		]);

		$fw = new \FailWatch();

		$eOffer->build(\pass\OfferLib::getPropertiesCreate(), [
			'name' => 'Panier du décor FEC',
			'type' => \pass\Offer::DATES,
			'deliveries' => 6,
			'frequency' => \pass\Offer::W1,
			'weekday' => 2,
			'dates' => NULL,
			'price' => 30.0,
			'paymentMode' => \pass\Offer::SUBSCRIPTION,
		], new \PropertyList('create'));

		$eOffer['cOfferProduct'] = \pass\OfferLib::buildProducts($eOffer, array_keys($numbers), $numbers);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('Offre refusée : '.json_encode($fw->get())));

		\pass\OfferLib::create($eOffer);

		$eOffer = \pass\OfferLib::getById($eOffer['id']);
		$eOffer['cOfferProduct'] = \pass\OfferProduct::model()
			->select(\pass\OfferProduct::getSelection())
			->whereOffer($eOffer)
			->getCollection(index: 'id');

		return $eOffer;

	}

	/**
	 * La souscription d'un client particulier, à régler, ou réglée à l'ajout par le mode du décor, avec les factures que le
	 * décor lui donne, comme pour `pay()`.
	 */
	private function subscribe(\pass\Offer $eOffer, bool $paid = TRUE, int $payments = 1): \pass\Pass {

		$ePass = new \pass\Pass([
			'structure' => $this->getStructureFull(),
			'offer' => $eOffer,
		]);

		$fw = new \FailWatch();

		$ePass->build(\pass\PassLib::getPropertiesCreate(), [
			'customer' => $this->createCustomerWithThirdParty()['id'],
			'startAt' => \pass\OfferLib::getStarts($eOffer)[0],
			'price' => $eOffer['price'],
		], new \PropertyList('create'));

		\pass\PassLib::buildPayment($ePass, ($paid ? [
			'method' => $this->getMethodCheck()['id'],
			'paidAt' => \Clock::date(),
		] : []) + ['payments' => $payments]);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('Souscription refusée : '.json_encode($fw->get())));

		\pass\PassFixtureTest::runDepositsWithoutPdf($this->getStructureFull(), fn() => \pass\PassLib::subscribe($ePass));

		return \pass\PassLib::getById($ePass['id']);

	}

}
?>
