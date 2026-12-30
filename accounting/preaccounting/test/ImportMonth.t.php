<?php
namespace preaccounting;

/**
 * Le bouton d'un mois de la synthèse : ce qu'il annonce, ce qu'il importe, et les mois que sa réponse
 * repeint.
 *
 * Le décor date les documents du premier jour de l'exercice et leurs règlements du jour. Le jour est posé
 * par `FecFixtureTest`, le 20/12/2026 : en janvier les deux mois se confondraient, et le règlement n'attendrait plus sa
 * facture dans un autre mois.
 *
 * Lancement : dev/test package=preaccounting file=ImportMonth
 */
class ImportMonthTest extends FecFixtureTest {

	private const ITEMS_VAT = [[120.00, 20.0]];
	private const ACCOUNT_WALLET = '4197';

	/** Le mois importe ce que son bouton annonce, et ce qui est entré se lit sur l'exercice entier. */
	public function testImportsWhatIsReady(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			$this->setRegime($accountingMode);
			$this->setHasVat($hasVat);
			$label = $accountingMode.' '.($hasVat ? 'assujettie' : 'non assujettie');

			$this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);

			// À l'engagement la facture entre au mois de sa date, au livre des recettes son règlement au mois du jour
			$date = substr(match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => $this->getMonthDocument(),
				\financialYear\FinancialYear::CASH_RECEIPTS => $this->getMonthPayment(),
			}, 0, 7);

			$summaryBefore = $this->getSummary();
			$month = $summaryBefore['months'][$date];

			$this->assertTrue($month['ready'] > 0, $label.' : le mois a quelque chose à importer');

			ImportLib::doMonth($this->getStructureAccounting(), $month);

			$summaryAfter = $this->getSummary();

			$this->assertEquals($month['ready'], $summaryAfter['imported'] - $summaryBefore['imported'], $label.' : le compte rendu dit ce que le bouton annonçait');
			$this->assertEquals(0, $summaryAfter['months'][$date]['ready'], $label.' : le mois n\'a plus rien de prêt');

		});

	}

	/**
	 * La page d'un mois annonce ce que son bouton importe, source par source, et une facture dont un
	 * article n'a pas de compte n'y entre que là où l'import l'écrit.
	 */
	public function testMonthPageListsWhatTheButtonImports(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			$this->setRegime($accountingMode);
			$this->setHasVat($hasVat);
			$label = $accountingMode.' '.($hasVat ? 'assujettie' : 'non assujettie');

			$this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);
			[$eInvoiceIncomplete] = $this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);

			$cItem = \selling\Item::model()
				->select(\selling\Item::getSelection())
				->whereSale('IN', \selling\Sale::model()->select('id')->whereInvoice($eInvoiceIncomplete)->getCollection())
				->getCollection();

			foreach($cItem as $eItem) {
				$eItem['accountNumber'] = NULL;
				\selling\ItemLib::update($eItem, ['accountNumber']);
			}

			$date = substr(match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => $this->getMonthDocument(),
				\financialYear\FinancialYear::CASH_RECEIPTS => $this->getMonthPayment(),
			}, 0, 7);

			$summaryBefore = $this->getSummary();
			$sources = ImportLib::getMonth($this->getStructureAccounting(), $summaryBefore['months'][$date]);
			$count = array_sum(array_column($sources, 'count'));

			$this->assertTrue($count > 0, $label.' : la page a quelque chose à annoncer');

			foreach($sources as $source) {
				$this->assertTrue($source['source']['ready'] > 0, $label.' : '.$source['source']['type'].' est une source que le bouton prend');
			}

			ImportLib::doMonth($this->getStructureAccounting(), $summaryBefore['months'][$date]);

			$summaryAfter = $this->getSummary();

			$this->assertEquals($count, $summaryAfter['imported'] - $summaryBefore['imported'], $label.' : le bouton importe ce que la page annonçait');
			$this->assertEquals([], ImportLib::getMonth($this->getStructureAccounting(), $summaryAfter['months'][$date]), $label.' : la page n\'a plus rien à annoncer');

		});

	}

	/** À l'engagement, importer la facture débloque son règlement dans le mois du jour, que la réponse repeint aussi. */
	public function testDocumentUnlocksPaymentMonth(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		if($this->assertDecorPresent($this->getMonthDocument() < $this->getMonthPayment(), 'un exercice commencé avant le mois du jour, où la facture précède son règlement') === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		$this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);

		$summaryBefore = $this->getSummary();
		$datePayment = substr($this->getMonthPayment(), 0, 7);
		$readyPayment = $summaryBefore['months'][$datePayment]['ready'];

		ImportLib::doMonth($this->getStructureAccounting(), $summaryBefore['months'][substr($this->getMonthDocument(), 0, 7)]);

		$summaryAfter = $this->getSummary();

		$this->assertEquals($readyPayment + 1, $summaryAfter['months'][$datePayment]['ready'], 'le règlement n\'attend plus sa facture');

	}

	/** La synthèse dit déjà qu'un règlement attend sa facture : la page du mois ne montre que ce qui sera importé. */
	public function testAwaitedDocumentIsNotRepeated(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		if($this->assertDecorPresent($this->getMonthDocument() < $this->getMonthPayment(), 'un exercice commencé avant le mois du jour, où la facture précède son règlement') === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		$this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);
		ImportLib::doMonth($this->getStructureAccounting(), $this->getSummary()['months'][substr($this->getMonthDocument(), 0, 7)]);

		$this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);

		$month = $this->getSummary()['months'][substr($this->getMonthPayment(), 0, 7)];
		$source = array_find(ImportLib::getMonth($this->getStructureAccounting(), $month), fn($source) => $source['source']['type'] === 'invoice');

		$this->assertEquals([1, 1], [$source['source']['ready'], $source['source']['payments']['waiting']], 'la synthèse annonce un règlement prêt et un autre qui attend');
		$this->assertEquals([1, 0], [$source['count'], $source['notReady']], 'la page ne montre que le premier');

	}

	/**
	 * Un mois compté prêt dont la génération écarte tout, ici la facture en cours de création : sa page dit que
	 * l'opération n'est pas prête, et « Tout importer » que rien n'est entré.
	 */
	public function testExcludedSourceKeepsItsPage(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS);

		$this->addPaymentReconciled($this->createInvoiceUnnumbered($this->createSaleWithItems(self::ITEMS_VAT, withPayment: FALSE)), 144.00);

		$month = \Clock::month();
		$data = new \stdClass();

		$this->assertEquals(1, $this->getSummary()['months'][$month]['ready'], 'la synthèse compte le règlement prêt');
		$this->assertEquals(\ViewAction::class, $this->executePageAction('@/import/importer', ['from' => $month.'-01'], 'GET', $data), 'la page s\'ouvre');
		$this->assertEquals([0, [1]], [$data->count, array_column($data->sources, 'notReady')], 'sans rien à importer, et le dit');

		$this->assertEquals(\RedirectAction::class, $this->executePageAction('preaccounting/sale:doImportAll', []), '« Tout importer » renvoie à la grille');
		$this->assertTrue(str_ends_with((string)$this->urlRedirected, 'month='.$month.'&imported=0'), 'qui dit que rien n\'est entré, rendu : '.$this->urlRedirected);

	}

	/** Ce qui manque au chargement sort de ce que le bouton annonce, et l'import du mois n'y touche pas. */
	public function testReadyLeavesIncompleteOut(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		[$eInvoice] = $this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);

		$cItem = \selling\Item::model()
			->select(\selling\Item::getSelection())
			->whereSale('IN', \selling\Sale::model()->select('id')->whereInvoice($eInvoice)->getCollection())
			->getCollection();

		foreach($cItem as $eItem) {
			$eItem['accountNumber'] = NULL;
			\selling\ItemLib::update($eItem, ['accountNumber']);
		}

		$date = substr($this->getMonthDocument(), 0, 7);
		$summaryBefore = $this->getSummary();

		foreach($summaryBefore['months'][$date]['sources'] as $source) {
			$this->assertTrue($source['incomplete']['operations'] <= $source['todo'], $source['type'].' : ce qui est à compléter est compris dans ce qui est à importer');
			$this->assertEquals(($source['blocked'] === NULL) ? $source['todo'] - $source['incomplete']['operations'] : 0, $source['ready'], $source['type'].' : le prêt est ce que rien n\'arrête');
		}

		ImportLib::doMonth($this->getStructureAccounting(), $summaryBefore['months'][$date]);

		$summaryAfter = $this->getSummary();
		$source = array_find($summaryAfter['months'][$date]['sources'], fn($source) => $source['type'] === 'invoice');

		$this->assertTrue($source['incomplete']['operations'] > 0, 'la facture sans compte attend toujours');

	}

	/**
	 * Une opération de caisse que la génération écarte faute de compte est à compléter, et le bouton ne
	 * l'annonce pas. Au livre des recettes, l'article prend le compte unique du livre : rien n'y manque.
	 */
	public function testCashWithoutAccountIsIncomplete(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$date = substr(\Clock::date(), 0, 7);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($date): void {

			$this->setRegime($accountingMode);
			$this->setHasVat($hasVat);
			$label = $accountingMode.' '.($hasVat ? 'assujettie' : 'non assujettie');
			$vatRate = $hasVat ? 20.0 : 0.0;

			// Une opération par régime, comptée contre ce qui manquait déjà : celle d'un régime précédent
			// reste à compléter tant que rien ne lui donne de compte
			$incompleteBefore = $this->getCashSource($date)['incomplete']['operations'] ?? 0;

			$eSale = $this->createSaleWithItems([[120.00, $vatRate, $this->createProduct('Produit du décor sans compte', \product\Product::OTHER, withAccount: FALSE)]], withPayment: FALSE);
			$eCash = $this->createCashSelling($eSale, $this->createPayment($eSale, 120.00), 120.00, $vatRate);

			// Une opération complète à côté, pour que le cahier entre dans la page du mois
			$eSaleReady = $this->createSaleWithItems([[60.00, $vatRate]], withPayment: FALSE);
			$eCashReady = $this->createCashSelling($eSaleReady, $this->createPayment($eSaleReady, 60.00), 60.00, $vatRate);

			$source = $this->getCashSource($date);

			$this->assertEquals(NULL, $source['blocked'], $label.' : le cahier du décor n\'est pas bloqué');
			$isMissing = ($accountingMode === \financialYear\FinancialYear::ACCOUNTING);

			$this->assertEquals($incompleteBefore + ($isMissing ? 1 : 0), $source['incomplete']['operations'], $label.' : ce qui est à compléter');
			$this->assertEquals($source['todo'] - $source['incomplete']['operations'], $source['ready'], $label.' : ce que le bouton annonce');

			$sources = ImportLib::getMonth($this->getStructureAccounting(), $this->getSummary()['months'][$date]);
			$cCashPage = array_find($sources, fn($source) => $source['source']['type'] === 'cash' and $source['source']['eRegister']['id'] === $this->getRegister()['id'])['cOperation'];

			$this->assertTrue($cCashPage->offsetExists($eCashReady['id']), $label.' : la page du mois annonce l\'opération complète');
			$this->assertEquals($isMissing, $cCashPage->offsetExists($eCash['id']) === FALSE, $label.' : la page du mois annonce ce que le bouton importera');

			// La source est mixte : l'écran du cahier compte ce qui reste (`sale.p.php`, même lecture que la page du mois)
			$cCashScreen = ResumeLib::getCash($this->getStructureAccounting(), $this->getRegister(), $date.'-01', FALSE);
			ImportLib::applyIgnoredReasons($cCashScreen);

			$cashSource = array_find($sources, fn($source) => $source['source']['type'] === 'cash' and $source['source']['eRegister']['id'] === $this->getRegister()['id']);

			$this->assertEquals($isMissing, ImportLib::countIgnored($cCashScreen) > 0, $label.' : l\'écran du cahier dit qu\'une opération ne peut pas être importée');

			// La synthèse l'annonce déjà : la page ne montre que ce qui sera importé
			$this->assertEquals(0, $cashSource['notReady'], $label.' : la page ne répète pas ce que la synthèse annonce');

			ImportLib::doMonth($this->getStructureAccounting(), $this->getSummary()['months'][$date]);

			$this->assertEquals($isMissing, \cash\CashLib::getById($eCash['id'])['accountingHash'] === NULL, $label.' : l\'import du mois fait ce que le bouton annonçait');

		});

	}

	/** Une opération de cagnotte sans compte dans les réglages est à compléter, à côté des règlements. */
	public function testWalletOperationWithoutAccountIsIncomplete(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		$date = substr(\Clock::date(), 0, 7);

		// Décor : un réglage vidé, que le formulaire des cagnottes refuserait une fois une cagnotte ouverte
		\selling\Configuration::model()->whereStructure($this->eStructure)->update(['walletCustomerAccountNumber' => NULL]);
		$this->getStructureFull()->conf(\selling\Configuration::class)['walletCustomerAccountNumber'] = NULL;

		$incompleteBefore = $this->getSource($date, 'wallet')['incomplete'] ?? ['operations' => 0, 'payments' => 0];

		$eWallet = new \payment\Wallet([
			'customer' => $this->getCustomer(),
			'structure' => $this->getStructureFull(),
			'source' => \payment\Wallet::IN_MANUAL,
			'amount' => 30.0,
		]);

		\payment\WalletLib::create($eWallet);

		$source = $this->getSource($date, 'wallet');

		$this->assertEquals($incompleteBefore['operations'] + 1, $source['incomplete']['operations'], 'l\'opération est à compléter');
		$this->assertEquals($incompleteBefore['payments'], $source['incomplete']['payments'], 'ce n\'est pas un règlement');
		$this->assertEquals($source['todo'] - $source['incomplete']['operations'], $source['ready'], 'ce que le bouton annonce');

	}

	/** Un règlement par cagnotte s'écrit au compte des cagnottes : sans lui, il est à compléter et non prêt. */
	public function testWalletPaymentWithoutAccountIsIncomplete(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		$date = substr(\Clock::date(), 0, 7);

		$this->setWalletCustomerAccountNumber(self::ACCOUNT_WALLET);
		$this->getStructureFull()->conf(\selling\Configuration::class)['walletCustomerAccountNumber'] = self::ACCOUNT_WALLET;

		$eSale = $this->createSaleWithItems([[60.00, 20.0]], withPayment: FALSE);

		// Le mode cagnotte n'accepte qu'un client dont la cagnotte est ouverte, ce que le règlement lit sur le client de sa vente
		\payment\WalletLib::enable(\selling\CustomerLib::getById($eSale['customer']['id']), 200.00);
		$eSale['customer'] = \selling\CustomerLib::getById($eSale['customer']['id']);

		$sourceBefore = $this->getSource($date, 'wallet') ?? ['ready' => 0, 'incomplete' => ['payments' => 0]];

		$this->createPayment($eSale, 60.00, $this->getMethodWallet());

		$source = $this->getSource($date, 'wallet');

		$this->assertEquals($sourceBefore['ready'] + 1, $source['ready'], 'avec le compte des cagnottes, le règlement est prêt');

		\selling\Configuration::model()->whereStructure($this->eStructure)->update(['walletCustomerAccountNumber' => NULL]);
		$this->getStructureFull()->conf(\selling\Configuration::class)['walletCustomerAccountNumber'] = NULL;

		$source = $this->getSource($date, 'wallet');

		$this->assertEquals(0, $source['ready'], 'sans lui, aucun règlement par cagnotte n\'est prêt');
		$this->assertEquals($source['todo'], $source['incomplete']['operations'], 'tous sont à compléter');
		$this->assertEquals($sourceBefore['incomplete']['payments'], $source['incomplete']['payments'], 'le compte manquant n\'est pas celui d\'un article');

	}

	/** Un mois dont aucune source n'est prête ne journalise aucun import. */
	public function testNothingReadyWritesNoLog(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		$month = $this->getSummary()['months'][substr($this->getMonthDocument(), 0, 7)];
		$month['sources'] = array_map(fn(array $source) => ['ready' => 0] + $source, $month['sources']);

		$countBefore = \securing\Log::model()->whereEvent(\securing\LogSetting::EVENT_PREACCOUNTING_IMPORT)->count();

		ImportLib::doMonth($this->getStructureAccounting(), $month);

		$this->assertEquals($countBefore, \securing\Log::model()->whereEvent(\securing\LogSetting::EVENT_PREACCOUNTING_IMPORT)->count(), 'rien d\'importé, rien de journalisé');

	}

	/**
	 * La page d'un mois sans rien à importer renvoie à sa carte ; avec quelque chose, elle se rend
	 * sur ce que le bouton importera, et le bouton renvoie à la carte avec son compte rendu.
	 */
	public function testMonthPageAndButton(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS);

		$month = \Clock::month();

		$this->assertEquals(\RedirectAction::class, $this->executePageAction('@/import/importer', ['from' => $month.'-01'], 'GET'), 'un mois sans rien à importer renvoie à sa carte');

		$this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);

		$data = new \stdClass();

		$this->assertEquals(\ViewAction::class, $this->executePageAction('@/import/importer', ['from' => $month.'-01'], 'GET', $data), 'la page se rend');
		$this->assertEquals($this->getMonthIds(ImportLib::getMonth($this->getStructureAccounting(), $this->getSummary()['months'][$month])), $this->getMonthIds($data->sources), 'la page montre ce que le bouton importera');

		$count = $data->count;

		$summaryBefore = $this->getSummary();

		$this->assertEquals(\JsonAction::class, $this->executePageAction('preaccounting/sale:doImportMonth', ['month' => $month]), 'le bouton renvoie à la carte');
		$this->assertEquals($count, $this->getSummary()['imported'] - $summaryBefore['imported'], 'le bouton importe ce que la page annonçait');

		$data = $this->getDataOnline();
		$this->executePageAction('@/import/ventes:synthese', ['month' => $month, 'imported' => 0], 'GET', $data);

		$this->assertEquals($month, $data->month, 'le mois importé reste ouvert');
		$this->assertEquals(0, $data->imported, 'et dit quand rien n\'est entré');

		$data = $this->getDataOnline();
		$this->executePageAction('@/import/ventes:synthese', ['month' => '1999-01', 'imported' => 0], 'GET', $data);

		$this->assertEquals(NULL, $data->imported, 'le compte rendu d\'un mois hors de la grille n\'est pas donné à un autre');

	}

	/**
	 * Les sources se lisent dans l'ordre des colonnes de la grille, pas dans celui où l'import les prend. Une source qui
	 * tient en quelques opérations est dépliée, une plus longue attend un clic, sauf seule.
	 */
	public function testMonthPageOrdersAndUnfoldsItsSources(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS);

		$month = \Clock::month();
		$getSources = fn() => ImportLib::getMonth($this->getStructureAccounting(), $this->getSummary()['months'][$month]);
		$getOpened = fn(array $sources) => array_map(fn($source) => [$source['source']['type'], $source['count'], $source['isOpen']], $sources);

		for($i = 0; $i < 5; $i++) {
			$this->createCashWithVat(\cash\Cash::SELL_MANUAL, \cash\Cash::CREDIT, 12.00, 20.0, self::ACCOUNT_SALE);
		}

		$this->assertEquals([['cash', 5, TRUE]], $getOpened($getSources()), 'seul, le cahier n\'a rien à replier');

		$this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);
		$this->createPaymentOnInvoicing($this->createInvoicingIn(120.00, 20.0), 120.00, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -120.00, 'Virement fournisseur'));

		$sources = $getSources();

		$this->assertEquals([['invoice', 1, TRUE], ['cash', 5, FALSE], [ResumeLib::SOURCE_PURCHASE, 1, TRUE]], $getOpened($sources), 'dans l\'ordre de l\'import, le cahier de cinq opérations replié');

		$names = array_map(fn($source) => new PreaccountingUi()->getSourceName($source['source']), [$sources[0], $sources[2], $sources[1]]);

		$content = new ImportUi()->getContent($this->getStructureAccounting(), $month, $sources, 7);

		preg_match_all('/<div class="util-deck-slot( util-deck-open)?">/', $content, $matches);
		$this->assertEquals([TRUE, TRUE, FALSE], array_map(fn($open) => $open !== '', $matches[1]), 'la page déplie les deux factures, pas le cahier');

		$positions = array_map(fn($name) => strpos($content, $name), $names);
		$this->assertFalse(in_array(FALSE, $positions, TRUE), 'la page nomme les trois sources');

		$positionsSorted = $positions;
		sort($positionsSorted);
		$this->assertEquals($positionsSorted, $positions, 'dans l\'ordre factures émises, factures reçues, cahier');

	}

	/**
	 * Une source qui échoue après qu'une autre est entrée laisse la page en place, sur ce qui reste : la
	 * facture réglée le 1er entre, l'opération de caisse du 20 tombe après la fin de l'exercice.
	 */
	public function testMonthFailureKeepsWhatRemains(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS);

		$month = \Clock::month();
		$eFinancialYear = $this->getFinancialYear();

		$this->setClock($month.'-01 10:00:00');
		$this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);

		$this->setClock($month.'-20 10:00:00');
		$eSale = $this->createSaleWithItems([[60.00, 20.0]], withPayment: FALSE);
		$this->createCashSelling($eSale, $this->createPayment($eSale, 60.00), 60.00, 20.0);

		$sources = ImportLib::getMonth($this->getStructureAccounting(), $this->getSummary()['months'][$month]);

		$this->assertEquals(['invoice', 'cash'], array_map(fn($source) => $source['source']['type'], $sources), 'la facture puis le cahier');

		// Sans build() : l'écran de l'exercice refuse de raccourcir un exercice qui porte des écritures,
		// et c'est cette fin au milieu du mois qui fait échouer la seconde source
		\financialYear\FinancialYear::model()->update($eFinancialYear, ['endDate' => $month.'-10']);

		try {

			$summaryBefore = $this->getSummary();
			$data = new \stdClass();

			$this->assertEquals(\ViewAction::class, $this->executePageAction('preaccounting/sale:doImportMonth', ['month' => $month], 'POST', $data), 'la page reste en place');
			$this->assertTrue($this->getSummary()['imported'] > $summaryBefore['imported'], 'la facture est entrée');
			$this->assertEquals(['cash'], array_map(fn($source) => $source['source']['type'], $data->sources), 'la page ne montre que ce qui reste');
			$this->assertEquals($sources[1]['count'], $data->count, 'le bouton annonce ce qui reste');

			// La réponse repeint la liste par le même rendu que la page : des données égales à celles d'un
			// rechargement donnent le même écran
			$dataReloaded = $this->getDataOnline();

			$this->assertEquals(\ViewAction::class, $this->executePageAction('@/import/importer', ['from' => $month.'-01'], 'GET', $dataReloaded), 'la page se recharge');
			$this->assertEquals($this->getMonthIds($dataReloaded->sources), $this->getMonthIds($data->sources), 'la page repeinte vaut la page rechargée');
			$this->assertEquals($dataReloaded->count, $data->count, 'le bouton repeint vaut le bouton rechargé');

		} finally {
			\financialYear\FinancialYear::model()->update($eFinancialYear, ['endDate' => $eFinancialYear['endDate']]);
		}

	}

	/**
	 * Une opération écartée pour une autre raison qu'un compte manquant est signalée par la page du mois, même quand la
	 * synthèse en annonce une de trop : la vente vidée après son règlement attend d'être corrigée, sans compte à choisir.
	 */
	public function testUnannouncedOperationIsNotHidden(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		foreach([FALSE, TRUE] as $isEmptied) {

			$eSale = $this->createSaleWithItems([[15.83, 5.5]]);
			$eCash = $this->createCashSelling($eSale, \payment\PaymentLib::getById($eSale['cPayment']->first()['id']), 15.83, 5.5);

			if($isEmptied) {
				foreach(\selling\Item::model()->select(\selling\Item::getSelection())->whereSale($eSale)->getCollection() as $eItem) {
					\selling\ItemLib::delete($eItem);
				}
			}

		}

		$date = substr($eCash['date'], 0, 7);
		$month = $this->getSummary()['months'][$date];
		$getCash = fn(array $month) => array_find(ImportLib::getMonth($this->getStructureAccounting(), $month), fn($source) => $source['source']['type'] === 'cash');

		$cash = $getCash($month);

		$this->assertEquals(1, $cash['notReady'], 'la vente vidée est signalée');

		// Une opération annoncée incomplète que la génération accepte
		foreach($month['sources'] as $key => $source) {
			if($source['type'] === 'cash') {
				$month['sources'][$key]['incomplete']['operations']++;
			}
		}

		$this->assertEquals(1, $getCash($month)['notReady'], 'une annonce de trop ne la cache pas');

	}

	/** Les opérations d'une page du mois, source par source, par leur classe et leur id. */
	private function getMonthIds(array $sources): array {

		return array_map(fn($source) => [
			$source['source']['type'],
			$source['count'],
			array_map(fn($eElement) => $eElement::class.' '.$eElement['id'], [...$source['cDocument'], ...$source['cOperation']]),
		], $sources);

	}

	/** L'utilisateur que l'application pose sur les données de toute page, et que la synthèse lit pour son astuce. */
	private function getDataOnline(): \stdClass {

		$data = new \stdClass();
		$data->eUserOnline = \user\User::model()->select(\user\User::getSelection())->whereEmail(\structure\FixtureLib::AUTHOR)->get();

		return $data;

	}

	/** La source du cahier du décor dans le mois, NULL tant que le cahier n'a rien dans ce mois. */
	private function getCashSource(string $date): ?array {

		return array_find($this->getSummary()['months'][$date]['sources'], fn($source) => $source['type'] === 'cash' and $source['eRegister']['id'] === $this->getRegister()['id']);

	}

	/** Une source du mois, NULL tant qu'elle n'a rien sur l'exercice. */
	private function getSource(string $date, string $type): ?array {

		return array_find($this->getSummary()['months'][$date]['sources'], fn($source) => $source['type'] === $type);

	}

	private function setHasVat(bool $hasVat): void {

		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;

	}

	private function getSummary(): array {

		return ResumeLib::getImportSummary($this->getStructureAccounting(), $this->getFinancialYear());

	}

	/** Le mois du document : le premier de l'exercice, échu par construction. */
	private function getMonthDocument(): string {

		return substr($this->getFinancialYear()['startDate'], 0, 7).'-01';

	}

	/** Le mois du mouvement bancaire : celui du jour. */
	private function getMonthPayment(): string {

		return substr(\Clock::date(), 0, 7).'-01';

	}

}
?>
