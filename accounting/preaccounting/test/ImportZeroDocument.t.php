<?php
namespace preaccounting;

/**
 * Une vente réglée par virement rapproché ou par la cagnotte, puis vidée de ses articles : elle vaut 0 € et garde
 * son règlement. L'écran d'import du mois le garde en attente sous le motif qui nomme la vente à corriger
 * (`ImportLib::IGNORED_ZERO_DOCUMENT`), comme une ligne du cahier de caisse, et le reste du mois s'importe ; l'export
 * ne l'a pas et le nomme sous le même motif. Avant, la répartition du règlement divisait par le total nul, et tout
 * l'écran tombait sur « Division by zero ».
 *
 * Le rang dit alors deux montants qui se contredisent, et le geste qui les accorde : un libellé posé sur le mauvais des
 * deux, ou un lien vers le mauvais document, ferait corriger autre chose. C'est ce que les textes rendus éprouvent ici.
 *
 * Lancement : dev/test package=preaccounting file=ImportZeroDocument
 */
class ImportZeroDocumentTest extends FecFixtureTest {

	/** Le compte des encaissements par cagnotte, un compte client du plan de la structure de référence (classe 41 exigée). */
	private const ACCOUNT_WALLET = '4197';

	private \user\User $eUserInitial;

	/** Le rang mène à la vente si la personne connectée accède aux ventes. */
	public function setUp(): void {

		parent::setUp();

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($this->getAuthor());

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);

		parent::tearDown();

	}

	private function getAuthor(): \user\User {
		return \user\User::model()->select(\user\User::getSelection())->whereEmail(\structure\FixtureLib::AUTHOR)->get();
	}

	/** Le règlement rapproché d'un mouvement bancaire, aux quatre régimes. */
	public function testBankPaymentOfEmptiedSaleWaits(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = 'banque, '.$accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->setRegime($accountingMode);

			$eSale = $this->createSaleWithItems([[15.83, $hasVat ? 5.5 : 0.0]], withPayment: FALSE);
			$ePayment = $this->reconcileSalePayment($eSale, 15.83, 15.83);

			$this->emptySale($eSale);

			// À l'engagement, l'écran ne montre pas l'opération bancaire d'un règlement
			$this->assertZeroRow($this->getPaymentScreen('sale', $ePayment), 'vente', 15.83, 'Corrigez la vente pour pouvoir importer ce règlement', \selling\SaleUi::url($eSale), $label, hasCashflow: $this->getStructureAccounting()['eFinancialYear']->isAccrualEnabled() === FALSE);

			$this->assertPaymentWaits('sale', $ePayment, $label);

		});

	}

	/** Le règlement par la cagnotte du client, aux quatre régimes. */
	public function testWalletPaymentOfEmptiedSaleWaits(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = 'cagnotte, '.$accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->setRegime($accountingMode);
			$this->setWalletCustomerAccountNumber(self::ACCOUNT_WALLET);

			$eSale = $this->createSaleWithItems([[15.83, $hasVat ? 5.5 : 0.0]], withPayment: FALSE);

			// Le mode cagnotte n'accepte qu'un client dont la cagnotte est ouverte, ce que le règlement lit sur le client de sa vente
			\payment\WalletLib::enable(\selling\CustomerLib::getById($eSale['customer']['id']), 200.00);

			$eSale = \selling\SaleLib::getById($eSale['id']);
			$eSale['customer'] = \selling\CustomerLib::getById($eSale['customer']['id']);

			$ePayment = $this->createPayment($eSale, 15.83, $this->getMethodWallet());

			if($this->assertTrue($ePayment['methodWallet']->notEmpty(), $label.' : décor, le règlement a débité la cagnotte du client') === FALSE) {
				return;
			}

			$this->emptySale($eSale);

			$this->assertZeroRow($this->getPaymentScreen('wallet', $ePayment), 'vente', 15.83, 'Corrigez la vente pour pouvoir importer ce règlement', \selling\SaleUi::url($eSale), $label, hasCashflow: FALSE);

			$this->assertPaymentWaits('wallet', $ePayment, $label);

		});

	}

	/** L'export du mois n'a pas le règlement, et le nomme avec le même motif, aux quatre régimes. */
	public function testExportNamesPaymentOfEmptiedSale(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = 'export, '.$accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->setRegime($accountingMode);

			$eSale = $this->createSaleWithItems([[15.83, $hasVat ? 5.5 : 0.0]], withPayment: FALSE);
			$ePayment = $this->createPayment($eSale, 15.83, $this->getMethodTransfer());

			$this->emptySale($eSale);

			$fecSaleLib = new FecSaleLib(
				$this->getAccounts(),
				eStructure: $this->getStructureAccounting(),
				search: $this->getSearch(),
				eSale: $this->getSaleForFec($eSale['id']),
			);

			try {
				[$fec, ] = $fecSaleLib->generate();
			} catch(\DivisionByZeroError $error) {
				$this->assertEquals(NULL, $error->getMessage(), $label.' : l\'export passe la vente à 0 €');
				return;
			}

			$this->assertEquals([], $fec, $label.' : la vente à 0 € ne produit aucune écriture');
			$this->assertEquals(FecLib::MISSING_ZERO_DOCUMENT, $fecSaleLib->getExcludedByPayment()[$ePayment['id']]['missing'] ?? NULL, $label.' : le règlement manque au fichier sous le motif de la vente à 0 €');

			// L'encart de l'export lit le motif de l'écran d'import, sous un règlement qui ne figure pas dans le fichier
			$this->assertEquals('Corrigez la vente pour pouvoir exporter ce règlement', strip_tags(new SaleUi()->getIgnoredReasonText(ImportLib::IGNORED_ZERO_DOCUMENT, $ePayment, $this->getStructureAccounting())), $label.' : l\'encart de l\'export dit le geste de l\'export');

			\user\ConnectionLib::setOnline(new \user\User());
			$text = new SaleUi()->getIgnoredReasonText(ImportLib::IGNORED_ZERO_DOCUMENT, $ePayment, $this->getStructureAccounting());
			\user\ConnectionLib::setOnline($this->getAuthor());

			$this->assertEquals('Ce règlement ne peut pas être exporté, la vente vaut 0 €', $text, $label.' : sans accès aux ventes, l\'état sans le geste ni le lien');

			// Un export filtré sur un autre mode de règlement ne le nomme pas, comme il n'écrirait pas ses lignes
			$fecSaleLibCheck = new FecSaleLib(
				$this->getAccounts(),
				eStructure: $this->getStructureAccounting(),
				search: $this->getSearch(),
				eSale: $this->getSaleForFec($eSale['id']),
			);

			$fecSaleLibCheck->generate(eMethod: $this->getMethodCheck());

			$this->assertEquals([], $fecSaleLibCheck->getExcludedByPayment(), $label.' : filtré sur les chèques, l\'export ne nomme pas le virement');

		});

	}

	/**
	 * Un règlement groupé : le virement en solde d'autres, et garde sa ligne sous celle du règlement. Une vente
	 * ordinaire, réglée du même mois, garde son montant seul.
	 */
	public function testGroupedCashflowKeepsItsLine(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setTreasury();

		$eSale = $this->createSaleWithItems([[15.83, 5.5]], withPayment: FALSE);
		$ePayment = $this->reconcileSalePayment($eSale, 15.83, 40.00);

		$eSaleOrdinary = $this->createSaleWithItems([[15.83, 5.5]], withPayment: FALSE);
		$ePaymentOrdinary = $this->reconcileSalePayment($eSaleOrdinary, 15.83, 15.83);

		$this->emptySale($eSale);

		$ePaymentGrouped = $this->getPaymentScreen('sale', $ePayment);

		if($this->assertTrue($ePaymentGrouped->notEmpty(), 'le règlement groupé est à l\'écran') === FALSE) {
			return;
		}

		$xpath = $this->getRow($ePaymentGrouped);

		$this->assertEquals([
			'Total de la vente '.$this->getMoney(0.00),
			'Réglé '.$this->getMoney(15.83),
			$this->getMoney(40.00),
		], $this->getAmountLines($xpath), 'le virement de 40 € garde sa ligne');
		$this->assertEquals(0, $xpath->query('//*[@data-sheet-amount]/..//a')->length, 'son lien n\'est pas à côté du règlement');

		$ePaymentScreen = $this->getPaymentScreen('sale', $ePaymentOrdinary);
		$html = new SaleUi()->getTableRow($this->getStructureAccounting(), $ePaymentScreen, TRUE);
		[, $amount, , ] = new SaleUi()->computeReferenceAmountDateCustomer($ePaymentScreen, \bank\BankSetting::DEFAULT_AMOUNT_DIFFERENCE_RECONCILIATION_AUTOMATIC, FALSE, TRUE);

		$this->assertEquals(NULL, $ePaymentScreen['ignoredReason'], 'le règlement ordinaire s\'importe');
		$this->assertTrue(str_contains($html, 'preaccounting-import-list-amount text-end t-highlight">'.$amount.'<a '), 'sa cellule du montant reste celle de toute opération');
		$this->assertTrue(str_contains($html, 'data-sheet-amount') === FALSE, 'elle n\'a pas les deux montants d\'une vente à 0 €');

	}

	/**
	 * Une vente vidée n'a pas de total, NULL : elle n'attend plus rien, réglée ou non, et la lire ne lève aucun
	 * avertissement, qui partirait au journal des erreurs à chaque affichage de l'écran.
	 */
	public function testEmptiedSaleOwesNothing(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setTreasury();

		$eSale = $this->createSaleWithItems([[15.83, 5.5]], withPayment: FALSE);
		$ePayment = $this->reconcileSalePayment($eSale, 15.83, 15.83);
		$this->emptySale($eSale);

		$eSaleUnpaid = $this->createSaleWithItems([[15.83, 5.5]], withPayment: FALSE);
		$this->emptySale($eSaleUnpaid);
		$eSaleUnpaid = $this->getSaleForFec($eSaleUnpaid['id']);

		if($this->assertDecorPresent($eSaleUnpaid['priceIncludingVat'] === NULL, 'une vente vidée a un total NULL') === FALSE) {
			return;
		}

		// En CLI, un avertissement PHP ne fait pas échouer le cas : il faut le recueillir pour le voir
		$warnings = [];

		set_error_handler(function(int $code, string $message, string $file, int $line) use(&$warnings): bool {
			$warnings[] = $message.' ('.basename($file).':'.$line.')';
			return TRUE;
		});

		try {
			$ePaymentScreen = $this->getPaymentScreen('sale', $ePayment);
			$ratiosByVat = new RatioTransactionLib($eSaleUnpaid, $this->getAccounts(), cPayment: new \Collection(), isAccrual: TRUE)->getByVat();
		} finally {
			restore_error_handler();
		}

		$this->assertEquals([], $warnings, 'aucun avertissement PHP');
		$this->assertEquals(FALSE, $ePaymentScreen['partial'] ?? NULL, 'le règlement de la vente vidée n\'est pas partiel');
		$this->assertEquals([], $ratiosByVat, 'la vente vidée sans règlement n\'a rien à répartir');

	}

	/** La facture de vente à 0 €, réglée par virement. */
	public function testZeroInvoiceRow(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setTreasury();

		$eInvoice = $this->createInvoice($this->createSaleWithItems([[15.83, 5.5]], withPayment: FALSE));
		$ePayment = $this->addPaymentReconciled($eInvoice, 15.83);

		// Aucun geste du produit ne vide une facture confirmée : l'état est posé tel que l'écran le lirait
		\selling\Invoice::model()->update($eInvoice, ['priceIncludingVat' => 0.0, 'netPriceIncludingVat' => 0.0]);

		$this->assertZeroRow($this->getPaymentScreen('invoice', $ePayment), 'facture', 15.83, 'Corrigez la facture pour pouvoir importer ce règlement', \selling\InvoiceUi::url($eInvoice), 'facture de vente');

	}

	/**
	 * La facture électronique à 0 € : émise, son règlement garde sa facture de vente à côté et mène pourtant à elle ;
	 * reçue, le virement sort en négatif d'un règlement positif, et c'est la même opération.
	 */
	public function testZeroInvoicingRow(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setTreasury();

		$cases = [
			['invoice', \invoicing\Invoicing::OUT, $this->createInvoicing($this->createInvoice($this->createSaleWithItems([[15.83, 5.5]], withPayment: FALSE))), \bank\Cashflow::CREDIT, 15.83, 'facture émise'],
			['invoicing', \invoicing\Invoicing::IN, $this->createInvoicingIn(15.83, 5.5), \bank\Cashflow::DEBIT, -15.83, 'facture reçue'],
		];

		foreach($cases as [$type, $direction, $eInvoicing, $cashflowType, $cashflowAmount, $label]) {

			$ePayment = $this->createPaymentOnInvoicing($eInvoicing, 15.83, $this->createCashflowOnBankAccount($cashflowType, $cashflowAmount, 'Virement du décor'));

			\bank\ReconciliationLib::create(new \bank\Reconciliation([
				'cashflow' => \bank\CashflowLib::getById($ePayment['cashflow']['id']),
				'source' => \bank\Reconciliation::INVOICING,
				'payment' => $ePayment,
				'invoicing' => $eInvoicing,
				'amount' => 15.83,
			]));

			// Les totaux viennent de la plateforme, aucun geste du produit ne les change
			\invoicing\Invoicing::model()->update($eInvoicing, ['priceIncludingVat' => 0.0, 'netPriceIncludingVat' => 0.0]);

			// Reçue, la facture n'offre aucun geste sur son règlement, né du rapprochement : le rang mène à l'opération
			[$reason, $url] = match($direction) {
				\invoicing\Invoicing::OUT => ['Corrigez le règlement pour pouvoir l\'importer', \invoicing\InvoicingUi::url($eInvoicing)],
				\invoicing\Invoicing::IN => ['Annulez le rapprochement de ce règlement, la facture vaut 0 €', \bank\CashflowUi::url($ePayment['cashflow'])],
			};

			$this->assertZeroRow($this->getPaymentScreen($type, $ePayment, $direction), 'facture', 15.83, $reason, $url, $label);

		}

	}

	/** La ligne du cahier, où le motif est né : son montant est celui du règlement, sans signe comme au cahier, et une sortie se dit remboursée. */
	public function testZeroCashRow(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setTreasury();

		$eSale = $this->createSaleWithItems([[15.83, 5.5]]);
		$eCash = $this->createCashSelling($eSale, \payment\PaymentLib::getById($eSale['cPayment']->first()['id']), 15.83, 5.5);

		$this->emptySale($eSale);

		$search = new \Search();
		$search->set('from', \Clock::date());
		$search->set('to', \Clock::date());

		$eCashScreen = CashLib::getForAccountingCheck($this->getStructureAccounting(), $search, TRUE)
			->find(fn($e) => $e->is($eCash), limit: 1, default: new \cash\Cash());

		if($this->assertTrue($eCashScreen->notEmpty(), 'la ligne est parmi les opérations à importer') === FALSE) {
			return;
		}

		$eCashScreen['operations'] = [];
		$eCashScreen['ignoredReason'] = ImportLib::IGNORED_ZERO_DOCUMENT;

		$this->assertZeroRow($eCashScreen, 'vente', 15.83, 'Corrigez la vente pour pouvoir importer ce règlement', \selling\SaleUi::url($eSale), 'cahier', hasCashflow: FALSE);

		$eCashScreen['type'] = \cash\Cash::DEBIT;

		$this->assertZeroRow($eCashScreen, 'vente', 15.83, 'Corrigez la vente pour pouvoir importer ce règlement', \selling\SaleUi::url($eSale), 'remboursement au cahier', hasCashflow: FALSE, paidLabel: 'Remboursé');

	}

	/**
	 * Ce que le rang dit du règlement : le total du document, ce qui a été réglé, le geste qui le libère et son lien,
	 * sans l'écart, que les deux montants disent déjà.
	 */
	private function assertZeroRow(\Element $eElement, string $document, float $paid, string $reason, string $url, string $label, bool $hasCashflow = TRUE, string $paidLabel = 'Réglé'): void {

		if($this->assertTrue($eElement->notEmpty(), $label.' : l\'opération est à l\'écran') === FALSE) {
			return;
		}

		$xpath = $this->getRow($eElement);

		$this->assertEquals([
			'Total de la '.$document.' '.$this->getMoney(0.00),
			$paidLabel.' '.$this->getMoney($paid),
		], $this->getAmountLines($xpath), $label.' : le total puis le règlement');

		$this->assertEquals($hasCashflow ? 1 : 0, $xpath->query('//*[@data-sheet-amount]/..//a')->length, $label.' : le lien vers l\'opération bancaire');
		$this->assertEquals($this->getMoney($paid), $xpath->query('//*[@data-sheet-amount]')->item(0)?->textContent, $label.' : le montant que la feuille du téléphone prend pour titre');
		$this->assertEquals(0, $xpath->query('//a[contains(@href, "updatePreaccounting")]')->length, $label.' : pas d\'écart');

		$reasonNode = $xpath->query('//div[@class="preaccounting-import-ignored-reason"]')->item(0);

		if($this->assertTrue($reasonNode !== NULL, $label.' : la ligne dit pourquoi le règlement attend') === FALSE) {
			return;
		}

		$this->assertEquals($reason, trim($reasonNode->textContent), $label.' : le geste qui libère le règlement');
		$this->assertEquals($url, $xpath->query('.//a', $reasonNode)->item(0)?->getAttribute('href'), $label.' : son lien');

	}

	/** La comptabilité complète tenue en trésorerie : un règlement y entre par son opération bancaire, que l'écran montre. */
	private function setTreasury(): void {

		$this->setAccountingMode(\financialYear\FinancialYear::ACCOUNTING);
		$this->setAccountingType(\financialYear\FinancialYear::CASH);

	}

	private function getMoney(float $amount): string {
		return \util\TextUi::money($amount, precision: 2);
	}

	private function getRow(\Element $eElement): \DOMXPath {

		$document = new \DOMDocument();
		$document->loadHTML('<?xml encoding="UTF-8">'.new SaleUi()->getTableRow($this->getStructureAccounting(), $eElement, TRUE), LIBXML_NOERROR);

		return new \DOMXPath($document);

	}

	/** Les lignes de la cellule du montant, hors du chevron du téléphone et du nom des icônes. */
	private function getAmountLines(\DOMXPath $xpath): array {

		$lines = [];

		foreach($xpath->query('//div[contains(@class, "preaccounting-import-list-amount")]/div') as $line) {

			$text = '';

			foreach($xpath->query('.//text()[not(ancestor::a)]', $line) as $node) {
				$text .= $node->textContent;
			}

			$lines[] = trim($text);

		}

		return $lines;

	}

	/** Le règlement tel que l'écran du mois le montre, sa raison posée. */
	private function getPaymentScreen(string $type, \payment\Payment $ePayment, string $direction = \invoicing\Invoicing::OUT): \payment\Payment {

		try {
			$cPayment = ResumeLib::getPayments($this->getStructureAccounting(), $type, substr(\Clock::date(), 0, 7).'-01', \Clock::date(), $direction);
		} catch(\DivisionByZeroError $error) {
			$this->assertEquals(NULL, $error->getMessage(), 'l\'écran du mois se lit malgré le document à 0 €');
			return new \payment\Payment();
		}

		ImportLib::applyIgnoredReasons($cPayment);

		return $cPayment->find(fn($e) => $e->is($ePayment), limit: 1, default: new \payment\Payment());

	}

	private function reconcileSalePayment(\selling\Sale $eSale, float $amount, float $cashflowAmount): \payment\Payment {

		$this->createPayment($eSale, $amount, $this->getMethodTransfer());

		$ePayment = \payment\PaymentTransactionLib::getAll($eSale, \payment\Payment::getSelection() + ['sale' => \selling\Sale::getSelection()])->first();

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, $cashflowAmount, 'Virement client du décor'),
			'source' => \bank\Reconciliation::SALE,
			'payment' => $ePayment,
			'sale' => $eSale,
			'amount' => $amount,
		]));

		return $ePayment;

	}

	/**
	 * L'écran du mois garde le règlement sous son motif et sans écriture, puis l'import du mois passe sans lever et
	 * ne l'écrit pas.
	 */
	private function assertPaymentWaits(string $type, \payment\Payment $ePayment, string $label): void {

		$month = substr(\Clock::date(), 0, 7).'-01';

		$ePaymentScreen = $this->getPaymentScreen($type, $ePayment);

		if($this->assertTrue($ePaymentScreen->notEmpty(), $label.' : le règlement est à l\'écran du mois') === FALSE) {
			return;
		}

		$this->assertEquals([], $ePaymentScreen['operations'], $label.' : le règlement ne produit aucune écriture');
		$this->assertEquals(ImportLib::IGNORED_ZERO_DOCUMENT, ImportLib::getIgnoredReason($ePaymentScreen), $label.' : le règlement attend que la vente soit corrigée');

		$this->setAdminOnline();
		ImportLib::do($this->getStructureAccounting(), $type, $month, $this->getRegister(), \invoicing\Invoicing::OUT);

		$this->assertEquals(NULL, \payment\PaymentLib::getById($ePayment['id'])['accountingHash'], $label.' : l\'import du mois ne l\'écrit pas');

	}

	/** Le geste constaté par l'audit : chaque article retiré de la vente déjà réglée (`ItemLib::delete()`). */
	private function emptySale(\selling\Sale $eSale): void {

		$cItem = \selling\Item::model()
			->select(\selling\Item::getSelection())
			->whereSale($eSale)
			->getCollection();

		foreach($cItem as $eItem) {
			\selling\ItemLib::delete($eItem);
		}

	}

}
?>
