<?php
namespace preaccounting;

/**
 * Les champs de recherche de l'export de la précomptabilité à l'engagement (lot 6 de l'étude).
 *
 * - La période : un règlement sort le mois de sa date, comme à l'import (ResumeLib::getMonthPayments()),
 *   et non avec son document. Une facture du premier jour de l'exercice réglée aujourd'hui sort au
 *   premier mois, son règlement au mois du jour. Un document réglé en plusieurs fois ne fait ressortir aucun
 *   règlement déjà sorti avec un mois précédent, ni sa taxe, ni son écart.
 * - La contrepartie : à l'engagement, le reste d'un document hors pièce de tiers suit le compte client,
 *   le champ ne se propose plus (PreaccountingLib::hasCounterpartChoice()).
 * - Le client : il borne aussi les factures électroniques, par le tiers acheteur.
 *
 * Le décor demande deux mois distincts, le premier de l'exercice et celui du jour, comme
 * MonthSummaryAccrual.
 *
 * Lancement : dev/test package=preaccounting file=ExportSearchAccrual
 */
class ExportSearchAccrualTest extends FecFixtureTest {

	private const ITEMS_VAT = [[120.00, 20.0]];
	private const ITEMS_NO_VAT = [[120.00, 0.0]];

	public function testPeriodFollowsPaymentDate(): void {

		if($this->requireTwoMonths() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->setRegime($accountingMode);

			[$eInvoice, $ePayment] = $this->createInvoiceReconciled($hasVat ? self::ITEMS_VAT : self::ITEMS_NO_VAT, 120.00);

			$fecDocumentMonth = $this->export($eInvoice['customer'], $this->getFinancialYear()['startDate']);
			$fecCurrentMonth = $this->export($eInvoice['customer'], \Clock::date());

			$this->assertTrue(count($this->linesOf($fecDocumentMonth, $eInvoice['id'])) > 0, $label.' : la pièce du document sort le mois de sa date');
			$this->assertEquals(0, count($this->linesOf($fecCurrentMonth, $eInvoice['id'])), $label.' : la pièce du document ne sort pas au mois de son règlement');

			if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {

				$this->assertEquals(0, count($this->linesOf($fecDocumentMonth, $ePayment['id'])), $label.' : le règlement ne sort pas avec son document');
				$this->assertTrue(count($this->linesOf($fecCurrentMonth, $ePayment['id'])) > 0, $label.' : le règlement sort le mois de sa date');

				$fecYear = $this->export($eInvoice['customer'], $this->getFinancialYear()['startDate'], \Clock::date());

				// Le numéro d'écriture suit ce qui sort avant le règlement, il n'est pas le même d'une période à l'autre
				$withoutNumber = fn(array $lines) => array_map(fn(array $line) => array_diff_key($line, [FecLib::FEC_COLUMN_NUMBER => TRUE]), $lines);

				$this->assertEquals($withoutNumber($this->linesOf($fecCurrentMonth, $ePayment['id'])), $withoutNumber($this->linesOf($fecYear, $ePayment['id'])), $label.' : sur l\'exercice, le règlement sort une seule fois');

				$totals = $this->totals($fecCurrentMonth);
				$this->assertEquals($totals['debit'], $totals['credit'], $label.' : le mois du règlement reste équilibré');

			} else {

				$this->assertEquals(0, count($this->linesOf($fecCurrentMonth, $ePayment['id'])), $label.' : en trésorerie, rien de la facture ne sort au mois du règlement');

			}

		});

	}

	/**
	 * Un document réglé sur deux mois, daté du premier mois de l'exercice ou du mois du jour : chaque règlement sort une fois,
	 * au mois de son mouvement ou avec son document s'il le précède, et les mois mis bout à bout font l'exercice.
	 */
	public function testEachPaymentLeavesOnce(): void {

		if($this->requireTwoMonths() === FALSE) {
			return;
		}

		$startDate = $this->getFinancialYear()['startDate'];
		// Le dernier jour d'un mois et le premier du suivant : les bornes d'une période
		$monthDate = substr(\Clock::date(), 0, 7).'-01';
		$previousDate = date('Y-m-d', strtotime($monthDate.' -1 day'));

		foreach([TRUE, FALSE] as $hasVat) {

			$this->applyRegime($this->getFinancialYear(), \financialYear\FinancialYear::ACCOUNTING, $hasVat);

			$eCustomer = $this->createCustomerWithThirdParty();
			$payments = [];

			foreach(['document antérieur' => $startDate, 'document du mois' => $monthDate] as $case => $date) {

				foreach($this->createDocuments($eCustomer, $hasVat, $date) as $source => $eDocument) {

					$label = $source.', '.$case.', '.($hasVat ? 'TVA' : 'sans TVA');

					// Réglé avant son mois, le document du mois emporte son premier règlement
					$payments[$label.', premier règlement'] = [$this->pay($eDocument, 50.00, $previousDate), 50.0, ($date === $startDate) ? $previousDate : $date];
					$payments[$label.', second règlement'] = [$this->pay($eDocument, 70.00, $monthDate), 70.0, $monthDate];

				}

			}

			$fecByMonth = [];

			foreach(PreaccountingLib::splitMonths(substr($startDate, 0, 7).'-01', date('Y-m-t', strtotime(\Clock::date()))) as [$from]) {
				$fecByMonth[substr($from, 0, 7)] = $this->export($eCustomer, $from);
			}

			$fecYear = $this->export($eCustomer, $startDate, \Clock::date());

			$getBank = fn(array $fec, int $id) => $this->sumFromClass($this->aggregateFec($this->linesOf($fec, $id)), \account\AccountSetting::BANK_ACCOUNT_CLASS);

			foreach($payments as $label => [$ePayment, $amount, $date]) {

				$banks = array_filter(array_map(fn(array $fec) => $getBank($fec, $ePayment['id']), $fecByMonth));

				$this->assertEquals([substr($date, 0, 7) => $amount], $banks, $label.' : un seul mois, le bon');
				$this->assertEquals($amount, $getBank($fecYear, $ePayment['id']), $label.' : une fois sur l\'exercice');

			}

			$this->assertEquals(count($fecYear), array_sum(array_map(count(...), $fecByMonth)), ($hasVat ? 'TVA' : 'sans TVA').' : les mois ont autant de lignes que l\'exercice');

		}

	}

	/**
	 * Une vente et un achat électronique de décembre dernier, dont la TVA attend le règlement, réglés en janvier, en novembre
	 * avec 1,50 d'écart au virement, puis en décembre : la pièce de chaque règlement sort une fois, taxe et écart compris.
	 */
	public function testEachPaymentPieceLeavesOnceWithItsVat(): void {

		if($this->requireTwoMonths() === FALSE) {
			return;
		}

		$eFinancialYear = $this->getFinancialYear();
		$documentDate = date('Y-m-15', strtotime($eFinancialYear['startDate'].' - 1 DAY'));
		$eFinancialYearPrevious = \financialYear\FinancialYearLib::getFinancialYearForDate($documentDate, \financialYear\FinancialYearLib::getAll());

		if($this->assertTrue($eFinancialYearPrevious->notEmpty(), 'la structure porte un exercice qui précède celui du jour') === FALSE) {
			return;
		}

		$this->applyRegime($eFinancialYearPrevious, \financialYear\FinancialYear::ACCOUNTING, TRUE);
		$this->applyRegime($eFinancialYear, \financialYear\FinancialYear::ACCOUNTING, TRUE);
		$this->setVatChargeability(\structure\Configuration::CASH);

		$eCustomer = $this->createCustomerWithThirdParty();

		$year = substr($eFinancialYear['startDate'], 0, 4);
		$periods = [
			'exercice' => [$eFinancialYear['startDate'], $eFinancialYear['endDate']],
			'octobre et novembre' => [$year.'-10-01', $year.'-11-30'],
			'novembre et décembre' => [$year.'-11-01', $year.'-12-31'],
			'décembre' => [$year.'-12-01', $year.'-12-31'],
		];

		$documents = [
			'vente' => \selling\SaleLib::getById($this->createSaleWithItems(self::ITEMS_VAT, ['customer' => $eCustomer, 'deliveredAt' => $documentDate], withPayment: FALSE)['id']),
			'achat' => $this->createInvoicingIn(120.00, 20.0, ['seller' => $eCustomer['thirdParty'], 'date' => $documentDate] + self::VAT_DUE_ON_PAYMENT),
		];

		$payments = [];

		foreach($documents as $case => $eDocument) {
			$payments[$case] = [
				'janvier' => [$this->pay($eDocument, 50.00, $year.'-01-10'), ['exercice']],
				'novembre' => [$this->pay($eDocument, 40.00, $year.'-11-24', 38.50), ['exercice', 'octobre et novembre', 'novembre et décembre']],
				'décembre' => [$this->pay($eDocument, 30.00, \Clock::date()), ['exercice', 'novembre et décembre', 'décembre']],
			];
		}

		// Débit moins crédit : banque, tiers, taxe exigible, taxe en attente, écart
		$expected = [
			'vente' => [
				'accounts' => ['512', '411', '44571', '44588', '658'],
				'janvier' => [50.0, -50.0, -8.33, 8.33, 0.0],
				'novembre' => [38.5, -40.0, -6.67, 6.67, 1.5],
				'décembre' => [30.0, -30.0, -5.0, 5.0, 0.0],
			],
			'achat' => [
				'accounts' => ['512', '401', '44566', '44589', '758'],
				'janvier' => [-50.0, 50.0, 8.33, -8.33, 0.0],
				'novembre' => [-38.5, 40.0, 6.67, -6.67, -1.5],
				'décembre' => [-30.0, 30.0, 5.0, -5.0, 0.0],
			],
		];

		foreach($periods as $period => [$from, $to]) {

			// Le champ client de l'écran ne garde que les ventes : l'achat se lit dans l'export de toute la structure
			$fecs = ['vente' => $this->export($eCustomer, $from, $to), 'achat' => $this->export(new \selling\Customer(), $from, $to)];

			foreach($payments as $case => $casePayments) {

				foreach($casePayments as $month => [$ePayment, $periodsExpected]) {

					$aggregated = $this->aggregateFec($this->linesOf($fecs[$case], $ePayment['id']));

					$this->assertEquals(
						in_array($period, $periodsExpected) ? $expected[$case][$month] : [0.0, 0.0, 0.0, 0.0, 0.0],
						array_map(fn(string $account) => $this->sumFromClass($aggregated, $account), $expected[$case]['accounts']),
						$case.', règlement de '.$month.', export : '.$period
					);

				}

			}

		}

	}

	/** Une vente sans facture, une facture et une facture électronique émise, de 120,00 et du même client. */
	private function createDocuments(\selling\Customer $eCustomer, bool $hasVat, string $date): array {

		$items = $hasVat ? self::ITEMS_VAT : self::ITEMS_NO_VAT;

		$eInvoice = $this->createInvoice($this->createSaleWithItems($items, ['customer' => $eCustomer, 'deliveredAt' => $date], withPayment: FALSE));

		// Pas de build() : une facture générée ne change plus de date par le produit
		\selling\Invoice::model()->update($eInvoice, ['date' => $date]);

		return [
			\payment\Payment::SALE => \selling\SaleLib::getById($this->createSaleWithItems($items, ['customer' => $eCustomer, 'deliveredAt' => $date], withPayment: FALSE)['id']),
			\payment\Payment::INVOICE => \selling\InvoiceLib::getById($eInvoice['id']),
			\payment\Payment::INVOICING => $this->createInvoicingIn(120.00, $hasVat ? 20.0 : 0.0, [
				'direction' => \invoicing\Invoicing::OUT,
				'seller' => new \thirdParty\ThirdParty(),
				'buyer' => $eCustomer['thirdParty'],
				'date' => $date,
			]),
		];

	}

	/** Un règlement par virement, à la date de son mouvement bancaire, dont le montant diffère quand `$transferred` est donné. */
	private function pay(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $eDocument, float $amount, string $date, ?float $transferred = NULL): \payment\Payment {

		$type = ($eDocument instanceof \invoicing\Invoicing and $eDocument['direction'] === \invoicing\Invoicing::IN) ? \bank\Cashflow::DEBIT : \bank\Cashflow::CREDIT;

		$ePayment = new \payment\Payment([
			'method' => $this->getMethodTransfer(),
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => $amount,
			'paidAt' => $date,
			'cashflow' => $this->createCashflowOnBankAccount($type, $transferred ?? $amount, 'Virement du décor FEC', $date),
		]);

		$this->createPaymentForDocument($eDocument, $ePayment);

		return \payment\PaymentLib::getById($ePayment['id']);

	}

	public function testCounterpartFrozenAtAccrual(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->setRegime($accountingMode);

			$search = $this->getExportSearch($this->getCustomer(), \Clock::date(), \Clock::date());
			$search->set('counterpart', (string)\account\AccountSetting::WAITING_ACCOUNT_SUBCLASS);

			FecLib::getExport($this->getStructureAccounting(), $search, NULL, 0);

			if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
				$this->assertFalse($search->get('hasCounterpartChoice'), $label.' : la contrepartie ne se choisit pas');
				$this->assertEquals((string)\account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS, $search->get('counterpart'), $label.' : elle suit le compte client');
			} else {
				$this->assertTrue($search->get('hasCounterpartChoice'), $label.' : la contrepartie se choisit');
				$this->assertEquals((string)\account\AccountSetting::WAITING_ACCOUNT_SUBCLASS, $search->get('counterpart'), $label.' : le choix est gardé');
			}

		});

	}

	/** Le client borne les factures électroniques par son tiers, et seulement comme acheteur. */
	public function testCustomerFiltersElectronicInvoices(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eCustomer = $this->createCustomerWithThirdParty();

		$eSale = $this->createSaleWithItems(self::ITEMS_VAT, ['customer' => $eCustomer], withPayment: FALSE);
		$eInvoicing = $this->createInvoicing($this->createInvoice($eSale));
		$eInvoicingOther = $this->createInvoicing($this->createInvoice($this->createSaleWithItems(self::ITEMS_VAT, withPayment: FALSE)));

		// Le décor pose l'acheteur que la synchronisation lit dans le document reçu : aucun formulaire
		// ne l'écrit, build() n'a rien à vérifier ici
		\invoicing\Invoicing::model()->update($eInvoicing, ['buyer' => $eCustomer['thirdParty']]);

		$ids = fn(\selling\Customer $eCustomer) => InvoicingLib::getForExport($this->getExportSearch($eCustomer, \Clock::date(), \Clock::date()))->getIds();

		$this->assertTrue(in_array($eInvoicing['id'], $ids($eCustomer)), 'client avec tiers : sa facture électronique sort');
		$this->assertFalse(in_array($eInvoicingOther['id'], $ids($eCustomer)), 'client avec tiers : celle d\'un autre ne sort pas');

		$this->assertEquals([], $ids($this->getCustomer()), 'client sans tiers : aucune facture électronique');

		$idsAll = $ids(new \selling\Customer());

		$this->assertTrue(in_array($eInvoicing['id'], $idsAll) and in_array($eInvoicingOther['id'], $idsAll), 'sans client : toutes sortent');

	}

	/** Le décor écrit la facture au premier mois de l'exercice et le règlement au mois du jour. */
	private function requireTwoMonths(): bool {

		if($this->requireFinancialYear() === FALSE) {
			return FALSE;
		}

		return $this->assertTrue(substr($this->getFinancialYear()['startDate'], 0, 7) !== substr(\Clock::date(), 0, 7), 'l\'exercice du jour a commencé avant le mois du jour');

	}

	/** L'export de l'écran, sur les mois de ces deux dates, borné au client. */
	private function export(\selling\Customer $eCustomer, string $from, ?string $to = NULL): array {

		$search = $this->getExportSearch($eCustomer, $from, $to ?? $from);

		return FecLib::getExport($this->getStructureAccounting(), $search, NULL, 0)['operations'];

	}

	private function getExportSearch(\selling\Customer $eCustomer, string $from, string $to): \Search {

		return new \Search([
			'from' => substr($from, 0, 7).'-01',
			'to' => date('Y-m-t', strtotime($to)),
			'customer' => $eCustomer,
			'accountNumber' => NULL,
		]);

	}

	/** Les lignes qui portent cet élément : le document ou le règlement. */
	private function linesOf(array $fec, int $elementId): array {

		return array_values(array_filter($fec, fn($line) => $line[FecLib::EXTRA_FEC_COLUMN_ELEMENT_ID] === $elementId));

	}

}
