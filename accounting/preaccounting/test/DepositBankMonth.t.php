<?php
namespace preaccounting;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le règlement clos, noté dans un mois et reçu en banque dans un autre. Clos, il garde sa date au rapprochement
 * (`\payment\PaymentTransactionLib::updateCashflow()`), quand un règlement ordinaire prend celle de son mouvement : c'est
 * celui d'une facture d'acompte, transmise ou non, et celui que l'import a écrit avant d'être annulé.
 *
 * À l'engagement, sa pièce porte la date du mouvement : le mois du mouvement le montre, le compte et l'écrit, et le mois où
 * il est noté n'en dit rien. En trésorerie et au livre des recettes, un virement prend de même le jour de la banque, un
 * chèque et une carte gardent leur date (`PaymentBankDate`).
 *
 * Chaque rapprochement passe par le formulaire de l'écran (`Reconciliation::build()`). La structure hôte a les exercices
 * 2026 et 2027.
 *
 * Lancement : dev/test package=preaccounting file=DepositBankMonth
 */
class DepositBankMonthTest extends FecFixtureTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	private bool $hasVat;

	/** L'exercice que la personne consulte, passé à la page par `executePageAction()`. */
	private \financialYear\FinancialYear $eFinancialYearViewed;

	public function setUp(): void {

		parent::setUp();

		$this->hasVat = \structure\Structure::getConnected()->conf()['hasVat'];

	}

	public function tearDown(): void {

		unset($this->eFinancialYearViewed);

		parent::tearDown();

		\structure\MemberLib::clearCache();

		// La transaction ne rend pas la configuration à la mémoire
		if(isset($this->hasVat)) {
			\structure\Structure::getConnected()->conf()['hasVat'] = $this->hasVat;
		}

	}

	#[\Override]
	protected function getFinancialYear(): \financialYear\FinancialYear {
		return isset($this->eFinancialYearViewed) ? $this->eFinancialYearViewed : parent::getFinancialYear();
	}

	/** Noté le 31/12, reçu le 02/01 : les quatre régimes, et la comptabilité complète tenue en trésorerie. */
	public function testReceivedNextYear(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			foreach($accountingMode === \financialYear\FinancialYear::ACCOUNTING ? [\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::CASH] : [\financialYear\FinancialYear::CASH] as $accountingType) {

				$this->tearDown();
				$this->setUp();

				$label = $accountingMode.' '.$accountingType.($hasVat ? ', assujettie' : ', non assujettie');
				$isAccrual = ($accountingType === \financialYear\FinancialYear::ACCRUAL);

				$this->setYears($accountingMode, $accountingType, $hasVat);

				[$eInvoice, $ePayment] = $this->createDeposit('2026-12-31', $hasVat);
				$this->reconcile($ePayment, '2027-01-02');

				$ePayment = $this->readPayment($ePayment);
				$this->assertEquals([TRUE, '2026-12-31', '2027-01-02'], [$ePayment['closed'], $ePayment['paidAt'], $ePayment['cashflow']['date']], $label.', décor : le règlement clos garde sa date');

				$this->assertEquals(NULL, $this->import('2026-12'), $label.' : décembre s\'importe');
				$this->assertEquals($isAccrual, $this->isInvoiceImported($eInvoice), $label.' : la facture entre en décembre à l\'engagement seulement');
				$this->assertEquals([], $this->getPieceDates($ePayment), $label.' : décembre n\'écrit pas le règlement');

				$this->assertEquals(NULL, $this->import('2027-01'), $label.' : janvier s\'importe');
				$this->assertEquals(['2027-01-02'], $this->getPieceDates($ePayment), $label.' : la date de la pièce');

				if($isAccrual) {

					$piece = $this->aggregateOperations($this->readPayment($ePayment)['accountingHash']);

					$this->assertEquals(120.00, $this->sumFromClass($piece, '512'), $label.' : 120 en banque');
					$this->assertEquals(-120.00, $this->sumFromClass($piece, '411'), $label.' : le client est soldé');
					$this->assertEquals($hasVat ? -20.00 : 0.0, $this->sumFromClass($piece, '44571'), $label.' : la taxe collectée en janvier');

				}

				$count = \journal\Operation::model()->count();

				$this->import('2026-12');
				$this->import('2027-01');

				$this->assertEquals($count, \journal\Operation::model()->count(), $label.' : un second passage n\'ajoute rien');

			}

		});

	}

	/** Les deux boutons de l'import, avec une autre facture de décembre réglée en décembre, assujettie ou non. */
	public function testSharedImport(): void {

		foreach([['une source', TRUE], ['une source', FALSE], ['le mois', TRUE], ['le mois', FALSE]] as [$button, $hasVat]) {

			$this->tearDown();
			$this->setUp();
			$this->setYears(hasVat: $hasVat);
			$this->setAuthorMember();

			$label = $button.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setClock('2026-12-10 12:00:00');
			$eInvoiceOther = $this->createInvoice($this->createSaleOf($hasVat));
			$ePaymentOther = $this->createPayment($eInvoiceOther, 120.00, $this->getMethodTransfer());
			$this->reconcile($ePaymentOther, '2026-12-15');

			[$eInvoice, $ePayment] = $this->createDeposit('2026-12-31', $hasVat);
			$this->reconcile($ePayment, '2027-01-02');

			$this->setClock('2027-01-05 12:00:00');

			$this->press($button, '2026-12');

			$this->assertEquals([TRUE, ['2026-12-15']], [$this->isInvoiceImported($eInvoiceOther), $this->getPieceDates($ePaymentOther)], $label.' : l\'autre facture de décembre et son règlement sont au journal');
			$this->assertEquals([TRUE, []], [$this->isInvoiceImported($eInvoice), $this->getPieceDates($ePayment)], $label.' : la facture d\'acompte y est, son règlement attend janvier');

			$this->press($button, '2027-01');

			$this->assertEquals(['2027-01-02'], $this->getPieceDates($ePayment), $label.' : janvier écrit le règlement');

		}

	}

	/** Noté le 02/11 et reçu le 31/10 : il attend sa facture de novembre, qui l'emporte à la date du mouvement. */
	public function testReceivedBefore(): void {

		$this->setYears();

		[$eInvoice, $ePayment] = $this->createDeposit('2026-11-02');
		$this->reconcile($ePayment, '2026-10-31');

		$this->assertEquals('document-not-imported', $this->getReason('2026-10', $ePayment), 'octobre : le règlement attend sa facture');
		$this->assertEquals(NULL, $this->getReason('2026-11', $ePayment), 'novembre : il s\'importe avec elle');
		$this->assertEquals(1, $this->countRows('2026-11', $ePayment), 'novembre : une seule ligne');
		$this->assertEquals([0, 1, 0], $this->getCounts('2026-10'), 'synthèse d\'octobre : rien à importer, un règlement en attente');
		$this->assertEquals([2, 0, 0], $this->getCounts('2026-11'), 'synthèse de novembre : la facture et son règlement');

		$this->assertEquals(NULL, $this->import('2026-10'), 'octobre s\'importe');
		$this->assertEquals([], $this->getPieceDates($ePayment), 'octobre n\'écrit rien');

		$this->assertEquals(NULL, $this->import('2026-11'), 'novembre s\'importe');
		$this->assertEquals([TRUE, ['2026-10-31']], [$this->isInvoiceImported($eInvoice), $this->getPieceDates($ePayment)], 'la pièce porte la date du mouvement');

	}

	/** Noté le 02/01 et reçu le 31/12, sa facture est de janvier : l'exercice du mouvement l'écrit une fois sa facture entrée. */
	public function testReceivedPreviousYear(): void {

		$this->setYears();

		[$eInvoice, $ePayment] = $this->createDeposit('2027-01-02');
		$this->reconcile($ePayment, '2026-12-31');

		$this->assertEquals('document-not-imported', $this->getReason('2026-12', $ePayment), 'décembre : le règlement attend sa facture');
		$this->assertEquals([1, 0], [$this->countRows('2026-12', $ePayment), $this->countRows('2027-01', $ePayment)], 'une ligne, en décembre');

		$this->assertEquals([NULL, NULL], [$this->import('2026-12'), $this->import('2027-01')], 'les deux mois s\'importent');
		$this->assertEquals([TRUE, []], [$this->isInvoiceImported($eInvoice), $this->getPieceDates($ePayment)], 'janvier écrit la facture, pas le règlement');

		$this->assertEquals([1, 0, 0], $this->getCounts('2026-12'), 'synthèse de décembre : le règlement est prêt');
		$this->assertEquals(NULL, $this->import('2026-12'), 'décembre s\'importe de nouveau');
		$this->assertEquals(['2026-12-31'], $this->getPieceDates($ePayment), 'le règlement entre dans l\'exercice de son mouvement');

	}

	/** L'exercice suivant n'est pas ouvert : décembre passe, le règlement attend que la structure l'ouvre. */
	public function testNextYearNotOpened(): void {

		$this->setYears();

		$eFinancialYearNext = \financialYear\FinancialYear::model()->select(\financialYear\FinancialYear::model()->getProperties())->whereStartDate('2027-01-01')->get();
		\financialYear\FinancialYear::model()->whereStartDate('2027-01-01')->delete();
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		[$eInvoice, $ePayment] = $this->createDeposit('2026-12-31');
		$this->reconcile($ePayment, '2027-01-02');

		$this->assertEquals(0, $this->countRows('2026-12', $ePayment), 'décembre ne le montre pas');
		$this->assertEquals([1, 0, 0], $this->getCounts('2026-12'), 'synthèse de décembre : la facture seule');
		$this->assertEquals(NULL, $this->import('2026-12'), 'décembre s\'importe');
		$this->assertEquals([TRUE, []], [$this->isInvoiceImported($eInvoice), $this->getPieceDates($ePayment)], 'la facture entre, le règlement attend');
		$this->assertEquals([0, 0, 1], $this->getCounts('2026-12'), 'synthèse de décembre : rien ne reste');

		\financialYear\FinancialYear::model()->insert($eFinancialYearNext);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->assertEquals([1, [1, 0, 0]], [$this->countRows('2027-01', $ePayment), $this->getCounts('2027-01')], 'l\'exercice créé, janvier le montre et le compte');
		$this->assertEquals(NULL, $this->import('2027-01'), 'janvier s\'importe');
		$this->assertEquals(['2027-01-02'], $this->getPieceDates($ePayment), 'le règlement entre en janvier');

	}

	/** Reçu avant le premier exercice tenu : aucun mois ne le montre, et il n'entre pas. */
	public function testBeforeFirstYear(): void {

		$this->setYears();

		// 2026 reste seul : le premier exercice de la structure, et un seul ouvert
		\financialYear\FinancialYear::model()->whereStartDate('!=', '2026-01-01')->delete();
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		[, $ePayment] = $this->createDeposit('2026-01-02');
		$this->reconcile($ePayment, '2025-12-31');

		$this->assertEquals([0, [1, 0, 0]], [$this->countRows('2026-01', $ePayment), $this->getCounts('2026-01')], 'janvier ne montre et ne compte que la facture');
		$this->assertEquals(NULL, $this->import('2026-01'), 'janvier s\'importe');
		$this->assertEquals([0, 0, 1], $this->getCounts('2026-01'), 'synthèse de janvier : rien ne reste');
		$this->assertEquals([], $this->getPieceDates($ePayment), 'le règlement n\'entre pas');

	}

	/**
	 * L'acompte facturé et reçu avant le premier exercice est dans ses soldes d'ouverture : la finale le reprend, et
	 * il n'est ni encaissé ni taxé une seconde fois. Vente de 105,50 € à 5,5 %, moitié en acompte.
	 */
	public function testOpeningDeposit(): void {

		foreach(['papier' => FALSE, 'électronique' => TRUE] as $kind => $isTransmitted) {

			foreach([\structure\Configuration::CASH, \structure\Configuration::DEBIT] as $chargeability) {

				$label = $kind.', '.$chargeability;

				$this->tearDown();
				$this->setUp();
				$this->setYears();
				$this->setVatChargeability($chargeability);

				\financialYear\FinancialYear::model()->whereStartDate('!=', '2026-01-01')->delete();
				\financialYear\FinancialYearLib::deleteCache($this->eStructure);

				$operationLast = (int)\journal\Operation::model()->select(['last' => new \Sql('MAX(id)', 'int')])->get()['last'];

				$this->createOpening(['512' => 52.75, '4191' => -52.75, '44587' => 2.75, '44551' => -2.75]);

				$this->setClock('2026-01-02 12:00:00');

				$eSale = $this->createSaleWithItems([[105.50, 5.5]], ['hasVat' => TRUE, 'deliveredAt' => '2026-03-10'], withPayment: FALSE);
				$ePayment = $this->createPayment($eSale, 52.75, $this->getMethodTransfer());
				$eInvoice = $this->createInvoiceDeposit($eSale, $ePayment);

				// Sans build() : la facture porte la date de l'ancien logiciel, que le formulaire ne propose pas
				\selling\Invoice::model()->update($eInvoice, ['date' => '2025-12-31']);
				$eInvoice = $this->setInvoiceGenerated(\selling\InvoiceLib::getById($eInvoice['id']));

				if($isTransmitted) {
					$eInvoicing = $this->createInvoicing($eInvoice);
					// Sans build() : la synchronisation donne à la facture électronique la nature de sa facture
					\invoicing\Invoicing::model()->update($eInvoicing, ['profile' => \invoicing\Invoicing::DEPOSIT, 'type' => 386]);
				}

				$this->reconcile($this->readPayment($ePayment), '2025-12-31', 52.75);

				$this->assertEquals(NULL, $this->import('2026-01'), $label.' : janvier s\'importe');

				$this->setClock('2026-03-10 12:00:00');

				$eInvoiceFinal = $this->setInvoiceGenerated($this->createInvoice($eSale));

				if($isTransmitted) {
					$eInvoicingFinal = $this->createInvoicing($eInvoiceFinal);
					\invoicing\Invoicing::model()->update($eInvoicingFinal, ['deposits' => [$eInvoicing['id']]]);
					$this->createPaymentOnInvoicing(\invoicing\InvoicingLib::getById($eInvoicingFinal['id']), 52.75, $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 52.75, 'Solde du décor', '2026-03-10'));
				} else {
					$this->reconcile($this->createPayment($eInvoiceFinal, 52.75, $this->getMethodTransfer()), '2026-03-10', 52.75);
				}

				$this->assertEquals(NULL, $this->import('2026-03'), $label.' : mars s\'importe');

				$balances = [];

				foreach(\journal\Operation::model()->select(['accountLabel', 'type', 'amount'])->where('id > '.$operationLast)->getCollection() as $eOperation) {
					$class = rtrim($eOperation['accountLabel'], '0');
					$balances[$class] = round(($balances[$class] ?? 0.0) + (($eOperation['type'] === \journal\Operation::DEBIT) ? 1 : -1) * $eOperation['amount'], 2);
				}

				$balances = array_filter($balances);
				ksort($balances, SORT_STRING);

				$product = array_filter($balances, fn($class) => str_starts_with((string)$class, '7'), ARRAY_FILTER_USE_KEY);

				$this->assertEquals(['44551' => -2.75, '44571' => -2.75, '512' => 105.50], array_diff_key($balances, $product), $label.' : la banque a reçu la vente une fois, et ni client, ni avance, ni taxe en attente ne restent');
				$this->assertEquals(-100.0, array_sum($product), $label.' : le produit de la vente');

				$sales = \vat\VatLib::getForCheck($this->getStructureOf('2026-06-15'), \vat\VatLib::getSearchForPeriod('2026-01-01', '2026-12-31'))['sales'];
				$this->assertEquals([50.0, 2.75], [round($sales['5.5']['amount'], 2), round($sales['5.5']['tax'], 2)], $label.' : 2026 ne déclare que le solde');

			}

		}

	}

	/** Le message des deux pages d'import, ventes et achats, quand un règlement noté dans le mois est d'un autre : rien ne reste. */
	public function testPageMessage(): void {

		$this->setYears();
		$this->setAuthorMember();

		$this->setClock('2026-12-15 12:00:00');

		$eInvoicing = $this->createInvoicingIn(120.00, 20.0);
		$ePaymentPurchase = $this->createPaymentOnInvoicing(\invoicing\InvoicingLib::getById($eInvoicing['id']), 120.00, new \bank\Cashflow());
		$this->reconcile($ePaymentPurchase, '2027-01-02', -120.00);
		// Sans build() : l'écran n'annule pas le rapprochement d'un achat (`Reconciliation::acceptUndo()`), et la scène pose le
		// règlement clos à une autre date que son mouvement
		\payment\Payment::model()->update($ePaymentPurchase, ['closed' => TRUE, 'paidAt' => '2026-12-15']);

		[, $ePayment] = $this->createDeposit('2026-12-31');
		$this->reconcile($ePayment, '2027-01-02');

		$this->assertEquals([0, 1], [$this->countRows('2026-12', $ePaymentPurchase, 'invoicing'), $this->countRows('2027-01', $ePaymentPurchase, 'invoicing')], 'l\'achat : une ligne, en janvier');

		foreach(['sale' => ['from' => '2026-12-01', 'type' => 'invoice'], 'purchase' => ['from' => '2026-12-01']] as $page => $input) {
			$this->assertEquals('Preaccounting::imported', $this->getImportMessage('preaccounting/'.$page, $input), $page.' : l\'import est réalisé, sans rien à corriger');
		}

		$this->assertEquals([[], []], [$this->getPieceDates($ePayment), $this->getPieceDates($ePaymentPurchase)], 'décembre n\'écrit aucun des deux règlements');

	}

	/** La page d'un mois : le mois où le règlement est noté ne dit rien de lui, celui du mouvement le montre à cette date. */
	public function testMonthPage(): void {

		$this->setYears();

		[$eInvoice, $ePayment] = $this->createDeposit('2026-12-31');
		$this->reconcile($ePayment, '2027-01-02');

		$html = $this->getMonthPage('2026-12');
		$this->assertEquals([TRUE, FALSE, FALSE, FALSE], [str_contains($html, $eInvoice['number']), str_contains($html, 'Non importées'), str_contains($html, 'pas être importée'), str_contains($html, '02/01/2027')], 'décembre : la facture, et rien d\'autre');

		$this->assertEquals(NULL, $this->import('2026-12'), 'décembre s\'importe');

		$html = $this->getMonthPage('2027-01');
		$this->assertEquals([TRUE, FALSE, FALSE], [str_contains($html, '02/01/2027'), str_contains($html, '31/12/2026'), str_contains($html, 'Non importées')], 'janvier : le règlement, à la date de son mouvement');

	}

	/** Un exercice clos au 31/10 : la règle suit l'exercice, pas l'année civile. */
	public function testShiftedYear(): void {

		$this->setYears();

		\financialYear\FinancialYear::model()->whereStartDate('2026-01-01')->update(['endDate' => '2026-10-31']);
		\financialYear\FinancialYear::model()->whereStartDate('2027-01-01')->update(['startDate' => '2026-11-01', 'endDate' => '2027-10-31']);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		[$eInvoice, $ePayment] = $this->createDeposit('2026-10-31');
		$this->reconcile($ePayment, '2026-11-02');

		$this->assertEquals(NULL, $this->import('2026-10'), 'octobre s\'importe');
		$this->assertEquals([TRUE, []], [$this->isInvoiceImported($eInvoice), $this->getPieceDates($ePayment)], 'octobre écrit la facture seule');
		$this->assertEquals(NULL, $this->import('2026-11'), 'novembre s\'importe');
		$this->assertEquals(['2026-11-02'], $this->getPieceDates($ePayment), 'le règlement entre dans l\'exercice suivant');

	}

	/** La facture d'acompte transmise : la plateforme prend son règlement et le clôt (`InvoicingLib::create()`). */
	public function testTransmittedDeposit(): void {

		$this->setYears();

		[$eInvoice, $ePayment] = $this->createDeposit('2026-12-31');

		$eInvoicing = $this->createInvoicing($eInvoice);
		// Sans build() : la synchronisation donne à la facture électronique la nature de sa facture
		\invoicing\Invoicing::model()->update($eInvoicing, ['profile' => \invoicing\Invoicing::DEPOSIT]);

		$ePayment = $this->readPayment($ePayment);
		$this->assertEquals([\payment\Payment::INVOICING, TRUE], [$ePayment['source'], $ePayment['closed']], 'décor : le règlement suit la facture électronique, clos');

		$this->reconcile($ePayment, '2027-01-02');

		$this->assertEquals([0, 1], [$this->countRows('2026-12', $ePayment), $this->countRows('2027-01', $ePayment)], 'une ligne, en janvier');
		$this->assertEquals([1, 0, 0], $this->getCounts('2026-12'), 'synthèse de décembre : la facture seule');
		$this->assertEquals([0, 1, 0], $this->getCounts('2027-01'), 'synthèse de janvier : le règlement attend sa facture');
		$this->assertEquals(NULL, $this->import('2026-12'), 'décembre s\'importe');
		$this->assertEquals([1, 0, 0], $this->getCounts('2027-01'), 'synthèse de janvier : le règlement');
		$html = $this->getMonthPage('2027-01');
		$this->assertEquals([TRUE, FALSE], [str_contains($html, '02/01/2027'), str_contains($html, '31/12/2026')], 'la page de janvier le montre à la date de son mouvement');
		$this->assertEquals(NULL, $this->import('2027-01'), 'janvier s\'importe');
		$this->assertEquals(['2027-01-02'], $this->getPieceDates($ePayment), 'la pièce porte la date du mouvement');

	}

	/** Témoin : le règlement d'une facture électronique ordinaire n'est pas clos, sa date suit le mouvement. */
	public function testOrdinaryInvoicing(): void {

		$this->setYears();

		$this->setClock('2026-12-31 12:00:00');

		$eInvoicing = $this->createInvoicing($this->createInvoice($this->createSaleOf(TRUE)));
		$ePayment = $this->createPaymentOnInvoicing(\invoicing\InvoicingLib::getById($eInvoicing['id']), 120.00, new \bank\Cashflow());

		$this->reconcile($ePayment, '2027-01-02');

		$ePayment = $this->readPayment($ePayment);
		$this->assertEquals([FALSE, '2027-01-02'], [$ePayment['closed'], $ePayment['paidAt']], 'la date suit le mouvement');
		$this->assertEquals([0, 1], [$this->countRows('2026-12', $ePayment), $this->countRows('2027-01', $ePayment)], 'une ligne, en janvier');

	}

	/** Importé, annulé, puis rapproché d'un autre mouvement : l'import l'a clos, l'annulation ne le rouvre pas. */
	public function testCancelledThenReconciled(): void {

		$this->setYears();

		$this->setClock('2026-12-15 12:00:00');

		$eInvoice = $this->createInvoice($this->createSaleOf(TRUE));
		$ePayment = $this->createPayment($eInvoice, 120.00, $this->getMethodTransfer());

		$this->reconcile($ePayment, '2026-12-15');
		$this->cancelThenDetach($ePayment);

		$this->reconcile($ePayment, '2027-01-02');

		$ePayment = $this->readPayment($ePayment);
		$this->assertEquals([TRUE, '2026-12-15', '2027-01-02'], [$ePayment['closed'], $ePayment['paidAt'], $ePayment['cashflow']['date']], 'décor : le règlement clos garde sa première date');

		$this->assertEquals([0, 1], [$this->countRows('2026-12', $ePayment), $this->countRows('2027-01', $ePayment)], 'une ligne, en janvier');
		$this->assertEquals(NULL, $this->import('2026-12'), 'décembre s\'importe');
		$this->assertEquals(NULL, $this->import('2027-01'), 'janvier s\'importe');
		$this->assertEquals(['2027-01-02'], $this->getPieceDates($ePayment), 'la pièce porte la date du mouvement');

	}

	/** Un avoir remboursé, importé, annulé, puis rapproché d'un débit de janvier. */
	public function testCreditNote(): void {

		$this->setYears();

		$this->setClock('2026-12-15 12:00:00');

		$eInvoice = $this->createInvoice($this->createSaleOf(TRUE, -120.00));
		$ePayment = $this->createPayment($eInvoice, -120.00, $this->getMethodTransfer());

		$this->assertTrue($eInvoice->isCreditNote(), 'décor : la facture négative est un avoir');

		$this->reconcile($ePayment, '2026-12-15', -120.00);
		$this->cancelThenDetach($ePayment);

		$this->reconcile($ePayment, '2027-01-02', -120.00);

		$this->assertEquals('2026-12-15', $this->readPayment($ePayment)['paidAt'], 'décor : le remboursement clos garde sa première date');
		$this->assertEquals([0, 1], [$this->countRows('2026-12', $ePayment), $this->countRows('2027-01', $ePayment)], 'une ligne, en janvier');
		$this->assertEquals(NULL, $this->import('2026-12'), 'décembre s\'importe');
		$this->assertEquals([], $this->getPieceDates($ePayment), 'décembre n\'écrit pas le remboursement');
		$this->assertEquals(NULL, $this->import('2027-01'), 'janvier s\'importe');
		$this->assertEquals(['2027-01-02'], $this->getPieceDates($ePayment), 'la pièce porte la date du mouvement');
		$this->assertEquals(-120.00, $this->sumFromClass($this->aggregateOperations($this->readPayment($ePayment)['accountingHash']), '512'), 'la banque est créditée');

	}

	/** Le remboursement d'un avoir débité avant le premier exercice, puis dans un exercice clos, sur un mouvement déjà importé. */
	public function testCreditNoteOutsideYears(): void {

		foreach(['avant le premier exercice' => FALSE, 'dans un exercice clos' => TRUE] as $label => $isClosed) {

			$this->tearDown();
			$this->setUp();
			$this->setYears();

			$this->setClock('2026-12-15 12:00:00');

			$ePayment = $this->createPayment($this->createInvoice($this->createSaleOf(TRUE, -120.00)), -120.00, $this->getMethodTransfer());

			$this->reconcile($ePayment, '2026-12-15', -120.00);
			$this->cancelThenDetach($ePayment);

			$eCashflow = $this->reconcile($ePayment, '2025-12-31', -120.00);

			if($isClosed) {
				// Sans build() : la scène ne regarde que la ligne, ni la clôture ni l'autre remboursement que ce mouvement règle
				\financialYear\FinancialYear::model()->whereStartDate('2025-01-01')->update(['status' => \financialYear\FinancialYear::CLOSE]);
				\bank\Cashflow::model()->update($eCashflow, ['status' => \bank\Cashflow::ALLOCATED]);
			} else {
				\financialYear\FinancialYear::model()->whereStartDate('2025-01-01')->delete();
			}

			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$this->assertEquals(0, $this->countRows('2026-12', $ePayment), $label.' : décembre 2026 ne le montre pas');
			$this->assertEquals(NULL, $this->import('2026-12'), $label.' : décembre 2026 s\'importe');
			$this->assertEquals([], $this->getPieceDates($ePayment), $label.' : il n\'entre pas');

		}

	}

	/** Une vente déclarée en autoconsommation : son règlement ne solde pas de tiers et garde sa date, quel que soit le mouvement. */
	public function testSelfConsumption(): void {

		$this->setYears();

		if($this->assertDecorPresent($this->getAssociateAccount()->notEmpty(), 'un compte courant d\'associé au plan de la structure') === FALSE) {
			return;
		}

		$this->setClock('2026-12-15 12:00:00');

		$eSale = $this->createSaleOf(TRUE);
		// Sans build() : la nature du client se pose sur sa fiche, que la scène n'a pas à traverser
		\selling\Customer::model()->update($eSale['customer'], ['accountingNature' => \selling\Customer::SELF_CONSUMPTION, 'accountingAccountNumber' => $this->getAssociateAccount()['class']]);

		$ePayment = $this->createPayment($eSale, 120.00, $this->getMethodTransfer());

		$this->reconcile($ePayment, '2026-12-15');
		$this->cancelThenDetach($ePayment, 'sale');

		$this->reconcile($ePayment, '2027-01-02');

		$this->assertEquals('2026-12-15', $this->readPayment($ePayment)['paidAt'], 'décor : le règlement clos garde sa première date');
		$this->assertEquals(NULL, $this->import('2027-01', 'sale'), 'janvier s\'importe');
		$this->assertEquals([], $this->getPieceDates($ePayment), 'janvier ne l\'écrit pas');
		$this->assertEquals(NULL, $this->import('2026-12', 'sale'), 'décembre s\'importe');
		$this->assertEquals(['2026-12-15'], $this->getPieceDates($ePayment), 'la pièce garde la date du règlement');

	}

	/** Une vente de marché : sans tiers à solder, son règlement garde sa date, que l'exercice du mouvement existe ou non. */
	public function testMarket(): void {

		foreach(['exercice suivant ouvert' => FALSE, 'exercice suivant absent' => TRUE] as $label => $isMissing) {

			$this->tearDown();
			$this->setUp();
			$this->setYears();
			$this->setClock('2026-12-15 12:00:00');

			$eSale = $this->createSaleOf(TRUE);
			// Sans build() : une vente de marché naît d'une session de caisse, que la scène n'a pas à traverser
			\selling\Sale::model()->update($eSale, ['profile' => \selling\Sale::MARKET, 'preparationStatus' => \selling\Sale::DELIVERED, 'closed' => TRUE]);

			$ePayment = $this->createPayment($eSale, 120.00, $this->getMethodTransfer());

			$this->reconcile($ePayment, '2026-12-15');
			$this->cancelThenDetach($ePayment, 'sale');

			if($isMissing) {
				\financialYear\FinancialYear::model()->whereStartDate('2027-01-01')->delete();
				\financialYear\FinancialYearLib::deleteCache($this->eStructure);
			}

			$this->reconcile($ePayment, '2027-01-02');

			$this->assertEquals(NULL, $this->import('2026-12', 'sale'), $label.' : décembre s\'importe');
			$this->assertEquals(['2026-12-15'], $this->getPieceDates($ePayment), $label.' : la pièce garde la date du règlement');

		}

	}

	/**
	 * Un virement pour deux acomptes, importés, puis l'écriture du second supprimée : le mouvement attend de nouveau. La
	 * clôture de l'exercice laisse le premier, déjà écrit, au mois de sa pièce, et le second au mois où il est noté.
	 */
	public function testImportedThenClosed(): void {

		$this->setYears();

		[, $ePaymentFirst] = $this->createDeposit('2026-11-30');
		[, $ePaymentSecond] = $this->createDeposit('2026-11-30');
		$eCashflow = $this->reconcile($ePaymentFirst, '2026-12-02', 120.00, 240.00);
		$this->reconcile($ePaymentSecond, '2026-12-02', 120.00, eCashflow: \bank\CashflowLib::getById($eCashflow['id']));

		$this->assertEquals(NULL, $this->import('2026-11'), 'novembre s\'importe');
		$this->assertEquals(NULL, $this->import('2026-12'), 'décembre s\'importe');
		$this->assertEquals([['2026-12-02'], ['2026-12-02']], [$this->getPieceDates($ePaymentFirst), $this->getPieceDates($ePaymentSecond)], 'décor : les deux sont importés');

		\journal\OperationLib::deleteByHash($this->readPayment($ePaymentSecond)['accountingHash']);

		$this->assertEquals(\bank\Cashflow::WAITING, \bank\CashflowLib::getById($eCashflow['id'])['status'], 'décor : le mouvement attend de nouveau');

		\financialYear\FinancialYear::model()->whereStartDate('2026-01-01')->update(['status' => \financialYear\FinancialYear::CLOSE]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$entryDates = PaymentLib::getEntryDates($this->getStructureFull());

		$this->assertEquals(['2026-12-02', NULL], [$entryDates[$ePaymentFirst['id']] ?? NULL, $entryDates[$ePaymentSecond['id']] ?? NULL], 'le premier au mois de sa pièce, le second au mois où il est noté');

	}

	/**
	 * Un virement pour deux acomptes de deux exercices : décembre écrit le premier et affecte le mouvement, puis l'exercice
	 * est clos. Le second ne peut plus y entrer : janvier n'en dit rien.
	 */
	public function testSharedThenClosed(): void {

		$this->setYears();

		[, $ePaymentFirst] = $this->createDeposit('2026-12-31');
		[, $ePaymentSecond] = $this->createDeposit('2027-01-02');
		$eCashflow = $this->reconcile($ePaymentFirst, '2026-12-31', 120.00, 240.00);
		$this->reconcile($ePaymentSecond, '2026-12-31', 120.00, eCashflow: \bank\CashflowLib::getById($eCashflow['id']));

		$this->assertEquals(NULL, $this->import('2026-12'), 'décembre s\'importe');
		$this->assertEquals([['2026-12-31'], \bank\Cashflow::ALLOCATED], [$this->getPieceDates($ePaymentFirst), \bank\CashflowLib::getById($eCashflow['id'])['status']], 'décor : le premier est écrit, le mouvement affecté');

		// Sans la clôture entière : la scène ne regarde que l'import
		\financialYear\FinancialYear::model()->whereStartDate('2026-01-01')->update(['status' => \financialYear\FinancialYear::CLOSE]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->assertEquals([0, [1, 0, 0]], [$this->countRows('2027-01', $ePaymentSecond), $this->getCounts('2027-01')], 'janvier ne montre et ne compte que la facture');
		$this->assertEquals(NULL, $this->import('2027-01'), 'janvier s\'importe');
		$this->assertEquals([0, 0, 1], $this->getCounts('2027-01'), 'synthèse de janvier : rien ne reste');
		$this->assertEquals([1, 0, 2], $this->getCounts('2026-12'), 'synthèse de décembre, en lecture seule : le premier et sa facture importés, le second encore à importer');
		$this->assertEquals([], $this->getPieceDates($ePaymentSecond), 'le règlement n\'entre pas');

	}

	/**
	 * Le même mouvement, quand 2026 est en trésorerie ou au livre des recettes : la pièce du second ne prend la date du
	 * mouvement, dans l'exercice clos, qu'une fois sa facture importée. Le second est un chèque, qui garde sa date.
	 */
	public function testSharedThenClosedCash(): void {

		foreach([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH_RECEIPTS] as $accountingMode) {

			$this->tearDown();
			$this->setUp();

			$this->setYears();

			// Sans build() : le décor change la tenue d'un exercice, que le formulaire garde
			\financialYear\FinancialYear::model()
				->whereStartDate('2026-01-01')
				->update(['accountingMode' => $accountingMode, 'accountingType' => \financialYear\FinancialYear::CASH]);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			[, $ePaymentFirst] = $this->createDeposit('2026-12-31');
			[$eInvoiceSecond, $ePaymentSecond] = $this->createDeposit('2027-01-02', eMethod: $this->getMethodCheck());
			$eCashflow = $this->reconcile($ePaymentFirst, '2026-12-31', 120.00, 240.00);
			$this->reconcile($ePaymentSecond, '2026-12-31', 120.00, eCashflow: \bank\CashflowLib::getById($eCashflow['id']));

			$this->assertEquals(NULL, $this->import('2026-12'), $accountingMode.' : décembre s\'importe');
			$this->assertEquals([['2026-12-31'], []], [$this->getPieceDates($ePaymentFirst), $this->getPieceDates($ePaymentSecond)], $accountingMode.', décor : le premier seul est écrit');

			// Sans la clôture entière : la scène ne regarde que l'import
			\financialYear\FinancialYear::model()->whereStartDate('2026-01-01')->update(['status' => \financialYear\FinancialYear::CLOSE]);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$this->assertEquals(NULL, $this->import('2027-01'), $accountingMode.' : janvier s\'importe sans erreur');
			$this->assertEquals([TRUE, []], [$this->isInvoiceImported($eInvoiceSecond), $this->getPieceDates($ePaymentSecond)], $accountingMode.' : la facture est écrite, le règlement non');
			$this->assertEquals([0, [0, 0, 1]], [$this->countRows('2027-01', $ePaymentSecond), $this->getCounts('2027-01')], $accountingMode.' : janvier ne montre ni ne compte plus le règlement');

		}

	}

	/** Les règlements d'une autre structure portent les mêmes numéros de mouvement, chaque base ayant les siens. */
	public function testOtherStructure(): void {

		$this->setYears();

		[, $ePayment] = $this->createDeposit('2026-12-31');
		$eCashflow = $this->reconcile($ePayment, '2027-01-02');

		$eStructureOther = \structure\StructureLib::getById(\structure\FixtureLib::F2);

		// Sans build() : la ligne d'une autre structure, dont le mouvement porte le même numéro dans sa base
		$ePaymentOther = \payment\Payment::model()->select(\payment\Payment::model()->getProperties())->whereId($ePayment['id'])->get();
		unset($ePaymentOther['id']);
		$ePaymentOther->merge(['structure' => $eStructureOther, 'cashflow' => $eCashflow]);
		\payment\Payment::model()->insert($ePaymentOther);

		$this->assertEquals([$ePayment['id'] => '2027-01-02'], PaymentLib::getEntryDates($this->getStructureOf('2026-12-31')), 'le règlement de la structure seul');

	}

	/** Un seul mouvement pour deux factures d'acompte. */
	public function testGroupedTransfer(): void {

		$this->setYears();

		[, $ePayment] = $this->createDeposit('2026-12-30');
		[, $ePaymentOther] = $this->createDeposit('2026-12-31');

		$eCashflow = $this->reconcile($ePayment, '2027-01-02', amountCashflow: 240.00);
		$this->reconcile($ePaymentOther, '2027-01-02', eCashflow: $eCashflow);

		$this->assertEquals([2, 0, 0], $this->getCounts('2026-12'), 'synthèse de décembre : les deux factures');
		$this->assertEquals(NULL, $this->import('2026-12'), 'décembre s\'importe');
		$this->assertEquals([2, 0, 0], $this->getCounts('2027-01'), 'synthèse de janvier : les deux règlements');
		$this->assertEquals(NULL, $this->import('2027-01'), 'janvier s\'importe');
		$this->assertEquals([['2027-01-02'], ['2027-01-02']], [$this->getPieceDates($ePayment), $this->getPieceDates($ePaymentOther)], 'chaque règlement a sa pièce en janvier');

	}

	/** Le mois du mouvement compte le règlement, avant et après l'import, et le mois où il est noté ne le compte jamais. */
	public function testSummary(): void {

		$this->setYears();

		[, $ePayment] = $this->createDeposit('2026-10-31');
		$this->reconcile($ePayment, '2026-11-02');

		$this->assertEquals([1, 0, 0], $this->getCounts('2026-10'), 'octobre : la facture');
		$this->assertEquals([0, 1, 0], $this->getCounts('2026-11'), 'novembre : le règlement attend sa facture');
		$this->assertEquals(['2026-10'], $this->getSource('2026-11')['payments']['waitingMonths'], 'novembre nomme le mois de cette facture');
		$this->assertEquals(0, $this->countRows('2026-10', $ePayment), 'octobre ne montre pas le règlement');
		$this->assertEquals('document-not-imported', $this->getReason('2026-11', $ePayment), 'la ligne de novembre attend sa facture');

		$this->import('2026-10');

		$this->assertEquals([0, 0, 1], $this->getCounts('2026-10'), 'octobre importé : la facture');
		$this->assertEquals([1, 0, 0], $this->getCounts('2026-11'), 'novembre : le règlement est prêt');
		$this->assertEquals(NULL, $this->getReason('2026-11', $ePayment), 'la ligne de novembre s\'importe');

		$this->import('2026-11');

		$this->assertEquals([0, 0, 1], $this->getCounts('2026-10'), 'octobre ne compte pas le règlement de novembre');
		$this->assertEquals([0, 0, 1], $this->getCounts('2026-11'), 'novembre importé : le règlement');
		$this->assertEquals([0, 0], [$this->countRows('2026-10', $ePayment), $this->countRows('2026-11', $ePayment)], 'importé, il ne se montre plus');

	}

	/** Le mouvement tombe dans un exercice clos : la correction à passer reste ce que dit la ligne. */
	public function testClosedYear(): void {

		$this->setYears();

		[, $ePayment] = $this->createDeposit('2027-01-02');
		$this->reconcile($ePayment, '2026-12-31');

		// Sans la clôture entière : la scène ne regarde que l'import
		\financialYear\FinancialYear::model()->whereStartDate('2026-01-01')->update(['status' => \financialYear\FinancialYear::CLOSE]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->assertEquals('financial-year-closed', $this->getReason('2027-01', $ePayment), 'la ligne de janvier dit la correction');
		$this->assertEquals(0, $this->countRows('2026-12', $ePayment), 'décembre, dont l\'exercice est clos, ne la montre pas');
		$this->assertEquals([1, 0, 0], $this->getCounts('2027-01'), 'synthèse de janvier : la facture seule');
		$this->assertEquals(NULL, $this->import('2027-01'), 'janvier s\'importe');
		$this->assertEquals([], $this->getPieceDates($ePayment), 'le règlement n\'entre pas');

	}

	/** Le bandeau de la banque annonce ce qui reste à importer dans l'exercice du mouvement. */
	public function testBankBanner(): void {

		$this->setYears();

		[$previous, $next] = [$this->getYearOf('2026-12-31'), $this->getYearOf('2027-01-02')];
		$eStructure = $this->getStructureAccounting();

		$before = [ResumeLib::hasImportablePayments($eStructure, $previous), ResumeLib::hasImportablePayments($eStructure, $next)];

		if($this->assertDecorPresent($before === [FALSE, FALSE], 'la structure hôte n\'a aucun règlement à importer') === FALSE) {
			return;
		}

		// Reçu un autre mois du même exercice : l'exercice où il est à importer ne change pas, et sa date de pièce ne se lit pas
		[, $ePayment] = $this->createDeposit('2026-11-30');
		$this->reconcile($ePayment, '2026-12-02');

		$this->assertEquals([TRUE, FALSE], [ResumeLib::hasImportablePayments($eStructure, $previous), ResumeLib::hasImportablePayments($eStructure, $next)], 'le règlement est à importer en 2026');
		$this->assertEquals(7, $this->countQueries(fn() => ResumeLib::hasImportablePayments($eStructure, $previous)), 'les règlements à importer, leurs mouvements, ceux dont une écriture enregistre déjà l\'argent (trois lectures), puis le bandeau');

		\payment\Payment::model()->delete($ePayment);

		[, $ePayment] = $this->createDeposit('2026-12-31');
		$this->reconcile($ePayment, '2027-01-02');

		$this->assertEquals([FALSE, TRUE], [ResumeLib::hasImportablePayments($eStructure, $previous), ResumeLib::hasImportablePayments($eStructure, $next)], 'le règlement est à importer en 2027');

	}

	/** L'export écrit la ligne de banque au mois du mouvement, une fois sur l'exercice. */
	public function testExport(): void {

		$this->setYears();

		[$eInvoice, $ePayment] = $this->createDeposit('2026-10-31');
		$this->reconcile($ePayment, '2026-11-02');

		$this->assertEquals([[], ['2026-11-02'], []], [
			$this->exportBankDates('2026-10-01', '2026-10-31', $eInvoice),
			$this->exportBankDates('2026-11-01', '2026-11-30', $eInvoice),
			$this->exportBankDates('2026-12-01', '2026-12-31', $eInvoice),
		], 'reçu après : la ligne de banque sort en novembre seulement');

		$this->assertEquals(['2026-11-02'], $this->exportBankDates('2026-01-01', '2026-12-31', $eInvoice), 'reçu après : une fois sur l\'exercice');

		$this->tearDown();
		$this->setUp();
		$this->setYears();

		[$eInvoice, $ePayment] = $this->createDeposit('2026-12-31');
		$this->reconcile($ePayment, '2027-01-02');

		$this->assertEquals([[], ['2027-01-02']], [
			$this->exportBankDates('2026-12-01', '2026-12-31', $eInvoice),
			$this->exportBankDates('2027-01-01', '2027-01-31', $eInvoice),
		], 'd\'un exercice à l\'autre : la ligne de banque sort en janvier seulement');

		$this->tearDown();
		$this->setUp();
		$this->setYears();

		[$eInvoice, $ePayment] = $this->createDeposit('2026-11-02');
		$this->reconcile($ePayment, '2026-10-31');

		$this->assertEquals([[], ['2026-10-31'], []], [
			$this->exportBankDates('2026-10-01', '2026-10-31', $eInvoice),
			$this->exportBankDates('2026-11-01', '2026-11-30', $eInvoice),
			$this->exportBankDates('2026-12-01', '2026-12-31', $eInvoice),
		], 'reçu avant : la facture de novembre emporte sa ligne de banque, une fois');

		$this->tearDown();
		$this->setUp();
		$this->setYears();

		// La facture est d'un autre mois que la note et que la réception : seul son règlement la fait sortir
		$this->setClock('2026-09-10 12:00:00');
		$eSale = $this->createSaleOf(TRUE);
		$this->setClock('2026-11-02 12:00:00');
		$ePayment = $this->createPayment($eSale, 120.00, $this->getMethodTransfer());
		$eInvoice = $this->createInvoiceDeposit($eSale, $ePayment);
		\selling\Invoice::model()->update($eInvoice, ['date' => '2026-09-10']);
		$this->reconcile($ePayment, '2026-10-31');

		$this->assertEquals([['2026-10-31'], []], [
			$this->exportBankDates('2026-10-01', '2026-10-31', $eInvoice),
			$this->exportBankDates('2026-11-01', '2026-11-30', $eInvoice),
		], 'facture de septembre, notée en novembre, reçue en octobre : la ligne de banque sort en octobre seulement');

	}

	/** Octobre déclaré, un acompte noté le 02/11 et reçu le 31/10 : sa taxe est rattrapée une fois, en novembre. */
	public function testVatDeclared(): void {

		$this->setYears();

		\vat\DeclarationHistory::model()->whereId('!=', NULL)->delete();
		\vat\Declaration::model()->whereId('!=', NULL)->delete();

		[, $ePayment] = $this->createDeposit('2026-11-02');

		$this->setClock('2026-11-20 12:00:00');

		// Sans build() : la scène part d'une déclaration d'octobre déjà envoyée
		$eDeclaration = new \vat\Declaration([
			'from' => '2026-10-01', 'to' => '2026-10-31', 'limit' => '2026-11-19',
			'status' => \vat\Declaration::DECLARED, 'declaredAt' => '2026-11-18 10:00:00',
			'cerfa' => \vat\Declaration::CA3, 'cerfaYear' => 2026,
			'financialYear' => $this->getYearOf('2026-10-01'), 'data' => [],
		]);
		\vat\Declaration::model()->insert($eDeclaration);

		$this->reconcile($ePayment, '2026-10-31');

		$this->import('2026-10');
		$this->import('2026-11');

		$this->assertEquals(['2026-10-31'], $this->getPieceDates($ePayment), 'la pièce porte la date du mouvement');

		$search = \vat\VatLib::getSearchForPeriod('2026-11-01', '2026-11-30');
		$eStructure = $this->getStructureOf('2026-11-15');

		$sales = \vat\VatLib::getForCheck($eStructure, clone $search)['sales'];
		$caughtUp = \vat\VatLib::getCaughtUp($eStructure, clone $search, \vat\Ca3_2026Lib::class)['collected'];

		$this->assertEquals(20.0, round(array_sum(array_column($sales, 'tax')), 2), 'novembre compte la taxe une fois dans ses lignes');
		$this->assertEquals(20.0, round(array_sum(array_column($caughtUp, 'tax')), 2), 'et la dit rattrapée d\'octobre');

	}

	private function setYears(string $accountingMode = \financialYear\FinancialYear::ACCOUNTING, string $accountingType = \financialYear\FinancialYear::ACCRUAL, bool $hasVat = TRUE): void {

		// La scène ne garde que ses exercices : un règlement reçu avant eux n'en a aucun
		\financialYear\FinancialYear::model()->whereStartDate('NOT IN', ['2025-01-01', '2026-01-01', '2027-01-01'])->delete();

		// Sans build() : le décor rouvre des exercices que le formulaire ne rouvre pas
		\financialYear\FinancialYear::model()
			->whereStartDate('IN', ['2026-01-01', '2027-01-01'])
			->update(['accountingMode' => $accountingMode, 'accountingType' => $accountingType, 'status' => \financialYear\FinancialYear::OPEN]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->assertEquals(['2026-01-01', '2027-01-01'], [$this->getYearOf('2026-06-30')['startDate'], $this->getYearOf('2027-06-30')['startDate']], 'décor : les exercices 2026 et 2027 de la structure hôte');

		\structure\Configuration::model()->whereStructure($this->eStructure)->update(['hasVat' => $hasVat]);
		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;

		$this->setVatChargeability(\structure\Configuration::CASH);
		$this->setAdminOnline();

	}

	/** L'auteur du décor, sous qui `executePageAction()` joue la page, prend la place d'un administrateur de la structure. */
	private function setAuthorMember(): void {

		$eMember = \structure\Member::model()
			->select(['id'])
			->join(\structure\Role::model(), 'm1.role = m2.id AND m2.admin = 1')
			->where('m1.structure', $this->eStructure['id'])
			->where('m1.status', \structure\Member::IN)
			->sort(['m1.id' => SORT_ASC])
			->get();

		\structure\Member::model()->update($eMember, ['user' => \user\UserLib::getByEmail(\structure\FixtureLib::AUTHOR)]);

		// Une page jouée avant par un autre test a pu lire l'auteur sans cette structure
		\structure\MemberLib::clearCache();

	}

	private function createSaleOf(bool $hasVat, float $amount = 120.00): \selling\Sale {
		return $this->createSaleWithItems([[$amount, $hasVat ? 20.0 : 0.0]], ['hasVat' => $hasVat, 'deliveredAt' => \Clock::date()], withPayment: FALSE);
	}

	/** @return array{0: \selling\Invoice, 1: \payment\Payment} la facture d'acompte de 120 € du jour donné, et son règlement */
	private function createDeposit(string $date, bool $hasVat = TRUE, \payment\Method $eMethod = new \payment\Method()): array {

		$this->setClock($date.' 12:00:00');

		$eSale = $this->createSaleOf($hasVat);
		$ePayment = $this->createPayment($eSale, 120.00, $eMethod->empty() ? $this->getMethodTransfer() : $eMethod);

		return [$this->createInvoiceDeposit($eSale, $ePayment), $ePayment];

	}

	private function reconcile(\payment\Payment $ePayment, string $date, float $amount = 120.00, ?float $amountCashflow = NULL, \bank\Cashflow $eCashflow = new \bank\Cashflow()): \bank\Cashflow {

		$this->setClock(max(\Clock::date(), $date).' 18:00:00');

		if($eCashflow->empty()) {
			$eCashflow = $this->createCashflowOnBankAccount(($amount > 0) ? \bank\Cashflow::CREDIT : \bank\Cashflow::DEBIT, $amountCashflow ?? $amount, 'Virement du décor', $date);
		}

		$ePayment = \payment\PaymentLib::getById($ePayment['id']);

		$fw = new \FailWatch();

		$eReconciliation = new \bank\Reconciliation(['source' => $ePayment['source']]);
		$eReconciliation->build(\bank\ReconciliationLib::getPropertiesCreate(), [
			'source' => $ePayment['source'],
			'amount' => abs($amount),
			'cashflow' => $eCashflow['id'],
			'payment' => $ePayment['id'],
			'paymentMethod' => $ePayment['method']['id'],
		]);

		$this->assertTrue($fw->ok(), 'décor : le formulaire accepte le rapprochement '.json_encode($fw->get()));

		$eReconciliation->merge(['source' => $ePayment['source'], 'amount' => $amount]);

		\bank\ReconciliationLib::create($eReconciliation);

		return $eCashflow;

	}

	/** Importe le mois du règlement, supprime ses écritures (`/journal/operation:delete`), puis annule le rapprochement. */
	private function cancelThenDetach(\payment\Payment $ePayment, string $type = 'invoice'): void {

		$this->import('2026-12', $type);
		$this->assertEquals(['2026-12-15'], $this->getPieceDates($ePayment), 'décor : le règlement est importé une première fois');

		$ePayment = $this->readPayment($ePayment);
		$eCashflow = $ePayment['cashflow'];

		\journal\OperationLib::deleteByHash($ePayment['accountingHash']);

		$cReconciliation = \bank\ReconciliationLib::getByCashflow($eCashflow);
		$this->assertEquals(1, $cReconciliation->count(), 'décor : un rapprochement à annuler');

		$eReconciliation = $cReconciliation->first();
		$this->assertTrue($eReconciliation->acceptDelete(), 'décor : l\'écran laisse annuler le rapprochement');

		\bank\ReconciliationLib::delete($eReconciliation);

		$ePayment = $this->readPayment($ePayment);
		$this->assertEquals([TRUE, TRUE, NULL], [$ePayment['closed'], $ePayment['cashflow']->empty(), $ePayment['accountingHash']], 'décor : clos, sans mouvement ni écriture');

	}

	/** Les soldes d'ouverture de 2026, au débit, écrits sans la clôture d'un exercice que la structure n'a pas tenu. */
	private function createOpening(array $balances): void {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED);

		foreach($balances as $class => $balance) {

			$eOperation = new \journal\Operation([
				'financialYear' => $this->getYearOf('2026-01-01'),
				'hash' => $hash,
				'date' => '2026-01-01',
				'occurredAt' => '2026-01-01',
				'documentDate' => '2026-01-01',
				'accountLabel' => \account\AccountLabelLib::pad((string)$class),
				'type' => ($balance > 0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT,
				'amount' => abs($balance),
				'description' => 'À-nouveau du décor',
				'isOpening' => TRUE,
			]);

			\journal\Operation::model()->insert($eOperation);

		}

	}

	private function readPayment(\payment\Payment $ePayment): \payment\Payment {
		return \payment\Payment::model()->select(\payment\Payment::getSelection() + ['cashflow' => ['date']])->whereId($ePayment['id'])->get();
	}

	private function isInvoiceImported(\selling\Invoice $eInvoice): bool {
		return \selling\InvoiceLib::getById($eInvoice['id'])['accountingHash'] !== NULL;
	}

	/** @return list<string> les dates des écritures du règlement, vide tant qu'il n'est pas au journal */
	private function getPieceDates(\payment\Payment $ePayment): array {

		$hash = $this->readPayment($ePayment)['accountingHash'];

		return ($hash === NULL) ? [] : array_values(array_unique(\journal\Operation::model()->whereHash($hash)->getColumn('date')));

	}

	private function getYearOf(string $date): \financialYear\FinancialYear {
		return \financialYear\FinancialYearLib::getFinancialYearForDate($date, \financialYear\FinancialYearLib::getAll());
	}

	private function getStructureOf(string $date): \structure\Structure {

		$eStructure = $this->getStructureAccounting();
		$eStructure['eFinancialYear'] = $this->getYearOf($date);

		return $eStructure;

	}

	private function press(string $button, string $month): void {

		$this->eFinancialYearViewed = $this->getYearOf($month.'-01');

		$result = match($button) {
			'une source' => $this->executePageAction('preaccounting/sale:doImport', ['from' => $month.'-01', 'type' => 'invoice']),
			'le mois' => $this->executePageAction('preaccounting/sale:doImportMonth', ['month' => $month]),
		};

		unset($this->eFinancialYearViewed);

		$this->assertTrue(in_array($result, ['RedirectAction', 'JsonAction', 'ReloadAction', 'ViewAction'], TRUE), $button.', '.$month.' : la page aboutit, '.$result);

	}

	/** La clé du message que rend l'import d'une page, ce qui l'arrête sinon : `executePageAction()` ne rend que la classe de l'action. */
	private function getImportMessage(string $page, array $input): string {

		$thrown = $this->replayPage(
			$page, 'doImport', 'POST', \user\UserLib::getByEmail(\structure\FixtureLib::AUTHOR),
			$input + ['structure' => (string)static::STRUCTURE], ['financialYear' => (string)$this->getYearOf($input['from'])['id']]
		);

		if($thrown instanceof \ReloadAction) {
			return new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($thrown);
		}

		if($thrown instanceof \RedirectAction) {
			$url = new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($thrown);
			return str_contains($url, 'success=preaccounting\\') ? explode('success=preaccounting\\', $url)[1] : $url;
		}

		return $this->describeThrown($thrown);

	}

	/** La page d'un mois avant son import (`/import/importer`). */
	private function getMonthPage(string $month): string {

		$eStructure = $this->getStructureOf($month.'-01');
		$sources = ImportLib::getMonth($eStructure, ResumeLib::getImportSummary($eStructure)['months'][$month]);

		return new ImportUi()->getContent($eStructure, $month, $sources, array_sum(array_column($sources, 'count')));

	}

	/** L'import d'une source d'un mois, NULL quand il aboutit, son refus sinon. */
	private function import(string $month, string $type = 'invoice'): ?string {

		$stack = array_sum(array_column(\ModuleModel::getTransactionStates(), 'stack'));
		$fw = new \FailWatch();

		try {
			ImportLib::do($this->getStructureOf($month.'-01'), $type, $month.'-01', new \cash\Register(), \invoicing\Invoicing::OUT);
		} catch(\NotAction $action) {

			// Les transactions que l'arrêt laisse ouvertes, qu'une page fermerait en finissant
			while(array_sum(array_column(\ModuleModel::getTransactionStates(), 'stack')) > $stack) {
				\journal\Operation::model()->commit();
			}

			preg_match('/Data [^:\n]+: ([^\e\n]+)/', (string)new \ReflectionProperty(\NotAction::class, 'wrong')->getValue($action), $matches);
			return $matches[1] ?? get_class($action);

		}

		return $fw->ok() ? NULL : json_encode($fw->get());

	}

	/** Les lignes de règlement que l'écran d'un mois montre, chacune avec sa raison. */
	private function getRows(string $month, \payment\Payment $ePayment, string $type = 'invoice'): \Collection {

		$eStructure = $this->getStructureOf($month.'-01');
		$to = date('Y-m-t', strtotime($month.'-01'));
		// Un achat n'entre que par une facture reçue
		$direction = ($type === 'invoicing') ? \invoicing\Invoicing::IN : \invoicing\Invoicing::OUT;

		$cDocument = ResumeLib::getMonthDocuments($eStructure, $type, $month.'-01', $to, $direction);
		$cPayment = ResumeLib::getMonthPayments($eStructure, $type, $cDocument, $month.'-01', $to, $direction);

		ImportLib::applyIgnoredReasons($cDocument);
		ImportLib::applyIgnoredReasons($cPayment, $cDocument);

		return $cPayment->find(fn(\payment\Payment $e) => $e->is($ePayment));

	}

	private function countRows(string $month, \payment\Payment $ePayment, string $type = 'invoice'): int {
		return $this->getRows($month, $ePayment, $type)->count();
	}

	private function getReason(string $month, \payment\Payment $ePayment): ?string {

		$cPayment = $this->getRows($month, $ePayment);

		return $cPayment->empty() ? 'aucune ligne' : $cPayment->first()['ignoredReason'];

	}

	/** La ligne des factures de vente d'un mois de la synthèse. */
	private function getSource(string $month): array {
		return array_find(ResumeLib::getImportSummary($this->getStructureOf($month.'-01'))['months'][$month]['sources'], fn(array $source) => $source['type'] === 'invoice');
	}

	/** @return array{0: int, 1: int, 2: int} les opérations de factures prêtes, les règlements en attente, les opérations importées */
	private function getCounts(string $month): array {

		$source = $this->getSource($month);

		return [$source['ready'], $source['payments']['waiting'], $source['imported']];

	}

	/** Les dates des lignes de banque de la facture dans l'export d'une période, une par ligne. */
	private function exportBankDates(string $from, string $to, \selling\Invoice $eInvoice): array {

		$search = $this->getSearch();
		$search->set('from', $from);
		$search->set('to', $to);
		$search->set('customer', new \selling\Customer());

		$lines = FecLib::getExport($this->getStructureOf($from), $search, NULL, 0)['operations'];

		return array_values(array_map(
			fn(array $line) => date('Y-m-d', strtotime($line[FecLib::FEC_COLUMN_DATE])),
			array_filter($lines, fn(array $line) => str_starts_with($line[FecLib::FEC_COLUMN_ACCOUNT_LABEL], '512') and $line[FecLib::FEC_COLUMN_DOCUMENT] === $eInvoice['number'])
		));

	}

}
?>
