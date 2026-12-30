<?php
namespace financialYear;

/**
 * Le jour où un règlement entre en comptabilité, quand il est noté un jour et inscrit au compte bancaire un autre
 * (`\preaccounting\FecPaymentLib::getEntryDate()`). Un règlement clos garde sa date au rapprochement
 * (`\payment\PaymentTransactionLib::updateCashflow()`) : c'est celui d'une facture d'acompte.
 *
 * Un virement entre au jour de la banque. Un chèque, des espèces et une carte entrent à leur date, et au jour de la banque
 * quand l'exercice de leur date est clos. À l'engagement, tout règlement qui solde un client entre au jour de la banque.
 *
 * Lancement : dev/test package=financialYear file=PaymentBankDate
 */
class PaymentBankDateTest extends \preaccounting\FecFixtureTest {

	const BANK = '2027-03-02';
	const NOTED = '2026-12-28';

	/** Noté le 28/12/2026, reçu le 02/03/2027 : chaque mode, dans chaque tenue, 2026 ouvert, clos, puis rouvert. */
	public function testYears(): void {

		foreach($this->getModes() as $name => $mode) {

			foreach([\payment\MethodLib::TRANSFER, \payment\MethodLib::CHECK, \payment\MethodLib::CASH, \payment\MethodLib::CARD] as $fqn) {

				$label = $name.', '.$fqn;
				$isBank = ($name === 'engagement' or $fqn === \payment\MethodLib::TRANSFER);

				foreach([FALSE, TRUE] as $isImported) {

					$this->start($mode);

					$ePayment = $this->createDeposit(self::NOTED, $fqn);
					$this->bank($ePayment, self::BANK);

					$this->assertEquals([TRUE, self::NOTED, self::BANK], $this->readDates($ePayment), $label.', décor : le règlement clos garde sa date');
					$this->assertEquals($isBank ? self::BANK : self::NOTED, $this->getEntryDate($ePayment), $label.' : 2026 ouvert');

					$this->import(2026, ['2026-12']);
					$this->assertEquals($isBank ? [] : [self::NOTED], $this->getPieceDates($ePayment), $label.' : ce que décembre écrit');

					if($isBank === FALSE) {

						// La pièce est écrite : la clôture ne la déplace pas
						$this->close();
						$this->assertEquals(self::NOTED, $this->getEntryDate($ePayment), $label.' : importé en décembre, il y reste après la clôture');

						$this->start($mode);
						$ePayment = $this->createDeposit(self::NOTED, $fqn);
						$this->bank($ePayment, self::BANK);

					}

					$this->close();
					$this->assertEquals(self::BANK, $this->getEntryDate($ePayment), $label.' : 2026 clos');

					if($isImported) {
						$this->import(2027, ['2027-01', '2027-02', '2027-03']);
						$this->assertEquals([self::BANK], $this->getPieceDates($ePayment), $label.' : 2027 l\'écrit au jour de la banque');
					}

					$this->reopen();
					$this->assertEquals(($isBank or $isImported) ? self::BANK : self::NOTED, $this->getEntryDate($ePayment), $label.' : 2026 rouvert, '.($isImported ? 'après' : 'avant').' l\'import');

					$this->import(2026, ['2026-12']);
					$this->import(2027, ['2027-03']);

					$this->assertEquals([($isBank or $isImported) ? self::BANK : self::NOTED], $this->getPieceDates($ePayment), $label.' : une seule pièce');

					$count = \journal\Operation::model()->count();
					$this->import(2026, ['2026-12']);
					$this->import(2027, ['2027-03']);
					$this->assertEquals($count, \journal\Operation::model()->count(), $label.' : un second passage n\'ajoute rien');

				}

			}

		}

	}

	/** Noté le 28/06 et reçu le 03/07 du même exercice : la taxe du virement est de juillet, celle du chèque de juin. */
	public function testSameYear(): void {

		foreach($this->getModes() as $name => $mode) {

			foreach([\payment\MethodLib::TRANSFER, \payment\MethodLib::CHECK] as $fqn) {

				$isBank = ($name === 'engagement' or $fqn === \payment\MethodLib::TRANSFER);
				$date = $isBank ? '2027-07-03' : '2027-06-28';

				$this->start($mode);
				$ePayment = $this->createDeposit('2027-06-28', $fqn);
				$this->bank($ePayment, '2027-07-03');
				$this->import(2027, ['2027-06', '2027-07']);

				$this->assertEquals([$date], $this->getPieceDates($ePayment), $name.', '.$fqn.' : la date de la pièce');
				$this->assertEquals($isBank ? [0.0, 20.0] : [20.0, 0.0], [$this->getTax('2027-06'), $this->getTax('2027-07')], $name.', '.$fqn.' : la taxe déclarée en juin et en juillet');

			}

		}

	}

	/** Acompte noté en décembre et reçu en janvier : la déclaration de janvier le prend, aucune autre. */
	public function testDeclaredOnce(): void {

		foreach($this->getModes() as $name => $mode) {

			$this->start($mode);
			$ePayment = $this->createDeposit(self::NOTED, \payment\MethodLib::TRANSFER);
			$this->bank($ePayment, '2027-01-04');
			$this->import(2026, ['2026-12']);
			$this->close();
			$this->import(2027, ['2027-01', '2027-02']);

			$this->assertEquals([0.0, 20.0, 0.0], [$this->getTax('2026-12'), $this->getTax('2027-01'), $this->getTax('2027-02')], $name.' : la taxe est déclarée en janvier, une seule fois');

		}

	}

	/**
	 * Vente de 240 €, son acompte de 120 € noté avant la clôture de 2026 et reçu après : la finale, de 2027 ou de décembre
	 * 2026, reprend l'acompte, importé avant elle ou après elle. La scène où elle est importée d'abord est celle d'une
	 * structure dont la finale est entrée sans lui.
	 */
	public function testFinal(): void {

		foreach(['2027-02-10' => '2027-03-05', '2026-12-29' => '2026-12-30'] as $deliveredAt => $dateFinal) {
			$this->playFinal($deliveredAt, $dateFinal);
		}

	}

	private function playFinal(string $deliveredAt, string $dateFinal): void {

		foreach($this->getModes() as $name => $mode) {

			foreach(['acompte d\'abord' => FALSE, 'finale d\'abord' => TRUE] as $order => $isFinalFirst) {

				$label = $name.', finale du '.$dateFinal.', '.$order;

				$this->start($mode);
				$this->setClock('2026-12-20 10:00:00');

				$eSale = $this->createSaleWithItems([[240.00, 20.0]], ['deliveredAt' => $deliveredAt], withPayment: FALSE);
				$ePayment = $this->createDeposit(self::NOTED, \payment\MethodLib::TRANSFER, $eSale);

				$isFinalNextYear = ($dateFinal > '2026-12-31');

				if($isFinalNextYear) {

					$this->import(2026, ['2026-12']);
					$this->close();

					if($isFinalFirst === FALSE) {
						$this->bank($ePayment, self::BANK);
					}

				}

				$this->setClock($dateFinal.' 10:00:00');
				$eInvoiceFinal = $this->setInvoiceGenerated($this->createInvoice(\selling\SaleLib::getById($eSale['id'])));
				$ePaymentFinal = $this->createPayment($eInvoiceFinal, 120.00, $this->getMethodTransfer());

				if($isFinalNextYear === FALSE) {

					$this->import(2026, ['2026-12']);
					$this->close();

					if($isFinalFirst === FALSE) {
						$this->bank($ePayment, self::BANK);
					}

				}

				$this->bank($ePaymentFinal, '2027-03-10');

				if($isFinalFirst) {
					$this->import(2027, ['2027-01', '2027-02', '2027-03']);
					$this->bank($ePayment, self::BANK);
				}

				$this->import(2027, ['2027-01', '2027-02', '2027-03']);

				$this->assertEquals([self::BANK], $this->getPieceDates($ePayment), $label.' : l\'acompte est écrit au jour de la banque');
				$this->assertEquals([0.0, 0.0, -200.0], [$this->sumYears('4191'), $this->sumYears('44587'), $this->sumYears('7')], $label.' : ni avance ni taxe en attente ne restent, le produit est entier');

				if($mode[1] === FinancialYear::ACCOUNTING) {
					$this->assertEquals([240.0, -40.0], [$this->sumYears('512'), $this->sumYears('44571')], $label.' : la banque et la taxe');
				}

			}

		}

	}

	/** Noté le 02/01/2027 et reçu le 31/12/2026 : 2026 ouvert, un virement y entre, et un chèque reste à sa date. */
	public function testReceivedBefore(): void {

		foreach(['trésorerie', 'livre des recettes'] as $name) {

			foreach([\payment\MethodLib::TRANSFER => '2026-12-31', \payment\MethodLib::CHECK => '2027-01-02'] as $fqn => $date) {

				$this->start($this->getModes()[$name]);
				$ePayment = $this->createDeposit('2027-01-02', $fqn);
				$this->bank($ePayment, '2026-12-31');
				$this->import(2026, ['2026-12']);
				$this->import(2027, ['2027-01']);

				$this->assertEquals([$date], $this->getPieceDates($ePayment), $name.', '.$fqn);

			}

		}

	}

	/**
	 * Un virement du 31/12/2026 règle deux acomptes, l'un noté le 30/12 et l'autre le 02/01, dont la facture n'a pas encore son
	 * numéro. Décembre écrit le premier et laisse le second. Tant que 2026 est ouvert, le second est au jour de la banque. Une
	 * fois 2026 clos, rien ne s'y écrirait : il garde la date où il est noté.
	 */
	public function testClosedBank(): void {

		foreach(['trésorerie', 'livre des recettes'] as $name) {

			$this->start($this->getModes()[$name]);

			$ePaymentFirst = $this->createDeposit('2026-12-30', \payment\MethodLib::TRANSFER);
			$ePayment = $this->createDeposit('2027-01-02', \payment\MethodLib::TRANSFER, isNumbered: FALSE);

			$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 240.00, 'Mouvement du décor', '2026-12-31');
			$this->bank($ePaymentFirst, '2026-12-31', eCashflow: $eCashflow);
			$this->bank($ePayment, '2026-12-31', eCashflow: \bank\CashflowLib::getById($eCashflow['id']));
			$this->import(2026, ['2026-12']);

			$this->assertEquals([['2026-12-31'], []], [$this->getPieceDates($ePaymentFirst), $this->getPieceDates($ePayment)], $name.', décor : décembre écrit le premier et laisse le second');
			$this->assertEquals('2026-12-31', $this->getEntryDate($ePayment), $name.' : 2026 ouvert, le second est au jour de la banque');

			$this->close();

			$this->assertEquals('2027-01-02', $this->getEntryDate($ePayment), $name.' : 2026 clos, le second garde sa date');

		}

	}

	/** 2027 pas encore créé : un virement et un chèque reçus en 2027. Le virement l'attend, le chèque reste à sa date. */
	public function testNextYearMissing(): void {

		foreach(['trésorerie', 'livre des recettes'] as $name) {

			foreach([\payment\MethodLib::TRANSFER => [], \payment\MethodLib::CHECK => [self::NOTED]] as $fqn => $dates) {

				$this->start($this->getModes()[$name]);

				FinancialYear::model()->whereStartDate('2027-01-01')->delete();
				FinancialYearLib::deleteCache($this->eStructure);

				$ePayment = $this->createDeposit(self::NOTED, $fqn);
				$this->bank($ePayment, self::BANK);
				$this->import(2026, ['2026-12']);

				$this->assertEquals($dates, $this->getPieceDates($ePayment), $name.', '.$fqn);

			}

		}

	}

	/**
	 * Un règlement importé avant que l'import ne close, dont la pièce est au jour de la banque et la date notée un autre mois :
	 * la synthèse le compte au même mois qu'avant, et aucun mois ne le propose de nouveau. Témoin, le règlement clos que
	 * l'import vient d'écrire au jour de la banque.
	 */
	public function testMonthsImported(): void {

		foreach(['trésorerie', 'livre des recettes'] as $name) {

			foreach(['non clos' => [FALSE, '2027-06', '2027-07'], 'clos' => [TRUE, '2027-07', '2027-06']] as $state => [$isClosed, $month, $monthOther]) {

				$this->start($this->getModes()[$name]);

				$ePayment = $this->createDeposit('2027-06-28', \payment\MethodLib::TRANSFER);
				$this->bank($ePayment, '2027-07-03');
				$this->import(2027, ['2027-07']);

				// Sans build() : aucun geste du produit ne rouvre un règlement importé
				\payment\Payment::model()->update($ePayment, ['closed' => $isClosed]);

				$label = $name.', '.$state;
				$months = \preaccounting\ResumeLib::getImportSummary($this->getStructureOfYear(2027))['months'];

				$this->assertEquals([1, 0], [$this->countMonth($months, $month, 'imported'), $this->countMonth($months, $monthOther, 'imported')], $label.' : le mois qui le compte importé');
				$this->assertEquals([0, 0], [$this->countMonth($months, $month, 'ready'), $this->countMonth($months, $monthOther, 'ready')], $label.' : aucun mois ne le propose de nouveau');

			}

		}

	}

	/** Un avoir remboursé, noté en décembre et débité en mars : le remboursement est écrit une fois, au jour de la banque. */
	public function testRefund(): void {

		foreach($this->getModes() as $name => $mode) {

			$this->start($mode);
			$this->setClock(self::NOTED.' 10:00:00');

			$eSale = $this->createSaleWithItems([[-120.00, 20.0]], ['deliveredAt' => '2026-12-10'], withPayment: FALSE);
			$ePayment = $this->createPayment($this->setInvoiceGenerated($this->createInvoice($eSale)), -120.00, $this->getMethodTransfer());
			\payment\PaymentLib::close($ePayment);

			$this->import(2026, ['2026-12']);
			$this->close();
			$this->bank($ePayment, self::BANK, -120.00);
			$this->import(2027, ['2027-01', '2027-02', '2027-03']);

			$this->assertEquals([self::BANK], $this->getPieceDates($ePayment), $name.' : le jour du débit');
			$this->assertEquals([0.0, -20.0], [$this->getTax('2026-12'), $this->getTax('2027-03')], $name.' : la taxe est reprise en mars, une seule fois');

		}

	}

	/** @return array<string, array{0: string, 1: string}> */
	private function getModes(): array {
		return [
			'trésorerie' => [FinancialYear::CASH, FinancialYear::ACCOUNTING],
			'engagement' => [FinancialYear::ACCRUAL, FinancialYear::ACCOUNTING],
			'livre des recettes' => [FinancialYear::CASH, FinancialYear::CASH_RECEIPTS],
		];
	}

	/** Une structure assujettie, sur les exercices 2026 et 2027 ouverts, dans la tenue demandée. */
	private function start(array $mode): void {

		$this->tearDown();
		$this->setUp();

		// La scène ne garde que ses exercices, et les déclarations du décor ne prennent pas ses mois
		FinancialYear::model()->whereStartDate('NOT IN', ['2026-01-01', '2027-01-01'])->delete();
		\vat\DeclarationHistory::model()->whereId('!=', NULL)->delete();
		\vat\Declaration::model()->whereId('!=', NULL)->delete();

		// Sans build() : le décor rouvre des exercices que le formulaire ne rouvre pas
		FinancialYear::model()
			->whereStartDate('IN', ['2026-01-01', '2027-01-01'])
			->update(['accountingType' => $mode[0], 'accountingMode' => $mode[1], 'status' => FinancialYear::OPEN, 'closeDate' => NULL]);
		FinancialYearLib::deleteCache($this->eStructure);

		$this->assertEquals(['2026-01-01', '2027-01-01'], [$this->getYear(2026)['startDate'], $this->getYear(2027)['startDate']], 'décor : les exercices 2026 et 2027 de la structure hôte');

		\structure\Configuration::model()->whereStructure($this->eStructure)->update(['hasVat' => TRUE]);
		\structure\Structure::getConnected()->conf()['hasVat'] = TRUE;

		$this->setVatChargeability(\structure\Configuration::CASH);
		$this->setAdminOnline();

	}

	private function countMonth(array $months, string $month, string $key): int {
		return array_sum(array_column($months[$month]['sources'], $key));
	}

	private function getYear(int $year): FinancialYear {
		return FinancialYearLib::getFinancialYearForDate($year.'-06-30', FinancialYearLib::getAll());
	}

	private function getStructureOfYear(int $year): \structure\Structure {

		$eStructure = $this->getStructureAccounting();
		$eStructure['cFinancialYear'] = FinancialYearLib::getAll();
		$eStructure['eFinancialYear'] = $this->getYear($year);

		return $eStructure;

	}

	/** Sans la clôture entière ni l'ouverture de 2027 : la scène ne regarde que les règlements. */
	private function close(): void {

		$eFinancialYear = $this->getYear(2026);

		\journal\OperationLib::setNumbers($eFinancialYear);
		FinancialYear::model()->whereId($eFinancialYear)->update(['status' => FinancialYear::CLOSE, 'closeDate' => '2027-01-05']);
		FinancialYearLib::deleteCache($this->eStructure);

	}

	private function reopen(): void {

		FinancialYear::model()->whereId($this->getYear(2026))->update(['status' => FinancialYear::OPEN, 'closeDate' => NULL]);
		FinancialYearLib::deleteCache($this->eStructure);

	}

	/** Le règlement d'une facture d'acompte de 120 €, que la facture clôt. */
	private function createDeposit(string $date, string $fqn, \selling\Sale $eSale = new \selling\Sale(), bool $isNumbered = TRUE): \payment\Payment {

		$this->setClock($date.' 10:00:00');

		if($eSale->empty()) {
			$eSale = $this->createSaleWithItems([[120.00, 20.0]], ['deliveredAt' => \Clock::date()], withPayment: FALSE);
		}

		$eMethod = \bank\BankFixtureTest::createMethodByFqn($this->eStructure, $fqn, 'Mode '.$fqn);
		$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 120.00, $eMethod);
		$eInvoice = $this->createInvoiceDeposit($eSale, $ePayment);

		if($isNumbered) {
			$this->setInvoiceGenerated($eInvoice);
		} else {
			// Sans build() : le décor numérote la facture dès sa création, l'écran quand elle est générée
			\selling\Invoice::model()->update($eInvoice, ['number' => NULL]);
		}

		return $ePayment;

	}

	/** Le rapprochement par le formulaire de l'écran. */
	private function bank(\payment\Payment $ePayment, string $date, float $amount = 120.00, \bank\Cashflow $eCashflow = new \bank\Cashflow()): void {

		$this->setClock(max(\Clock::date(), $date).' 18:00:00');

		if($eCashflow->empty()) {
			$eCashflow = $this->createCashflowOnBankAccount(($amount > 0) ? \bank\Cashflow::CREDIT : \bank\Cashflow::DEBIT, $amount, 'Mouvement du décor', $date);
		}

		$ePayment = \payment\PaymentLib::getById($ePayment['id']);

		$fw = new \FailWatch();

		$eReconciliation = new \bank\Reconciliation(['source' => $ePayment['source']]);
		$eReconciliation->build(['cashflow', 'payment', 'paymentMethod'], [
			'cashflow' => $eCashflow['id'],
			'payment' => $ePayment['id'],
			'paymentMethod' => $ePayment['method']['id'],
		]);

		$this->assertTrue($fw->ok(), 'décor : le formulaire accepte le rapprochement '.json_encode($fw->get()));

		$eReconciliation->merge(['source' => $ePayment['source'], 'amount' => $amount]);

		\bank\ReconciliationLib::create($eReconciliation);

	}

	/** @param $types Ce qui s'importe : une facture d'acompte n'entre comme pièce qu'à l'engagement */
	private function import(int $year, array $months, array $types = ['sale', 'invoice']): void {

		foreach($months as $month) {
			foreach($types as $type) {

				$fw = new \FailWatch();
				\preaccounting\ImportLib::do($this->getStructureOfYear($year), $type, $month.'-01', new \cash\Register(), \invoicing\Invoicing::OUT);
				$this->assertTrue($fw->ok(), $month.', '.$type.' : l\'import aboutit '.json_encode($fw->get()));

			}
		}

	}

	/** @return array{0: bool, 1: string, 2: string} clos, noté le, reçu le */
	private function readDates(\payment\Payment $ePayment): array {

		$ePayment = \payment\Payment::model()->select(['closed', 'paidAt', 'cashflow' => ['date']])->whereId($ePayment['id'])->get();

		return [$ePayment['closed'], $ePayment['paidAt'], $ePayment['cashflow']['date']];

	}

	/** La date où la synthèse et l'écran proposent le règlement, clos ou rouvert depuis. */
	private function getEntryDate(\payment\Payment $ePayment): string {
		return \preaccounting\PaymentLib::getEntryDates($this->getStructureOfYear(2027))[$ePayment['id']] ?? $this->readDates($ePayment)[1];
	}

	/** @return list<string> les dates des écritures du règlement, vide tant qu'il n'est pas au journal */
	private function getPieceDates(\payment\Payment $ePayment): array {

		$hash = \payment\Payment::model()->select('accountingHash')->whereId($ePayment['id'])->get()['accountingHash'];

		return ($hash === NULL) ? [] : array_values(array_unique(\journal\Operation::model()->whereHash($hash)->getColumn('date')));

	}

	/** La taxe des ventes d'un mois, dans la déclaration. */
	private function getTax(string $month): float {

		$search = \vat\VatLib::getSearchForPeriod($month.'-01', date('Y-m-t', strtotime($month.'-01')));

		return round(array_sum(array_column(\vat\VatLib::getForCheck($this->getStructureOfYear((int)substr($month, 0, 4)), $search)['sales'], 'tax')), 2);

	}

	/** Le solde d'un compte sur 2026 et 2027 : la scène n'écrit pas de bilan d'ouverture. */
	private function sumYears(string $class): float {

		$cOperation = \journal\Operation::model()
			->select(['accountLabel', 'type', 'amount'])
			->whereFinancialYear('IN', [$this->getYear(2026), $this->getYear(2027)])
			->whereAccountLabel('LIKE', $class.'%')
			->getCollection();

		return round($cOperation->sum(fn(\journal\Operation $e) => ($e['type'] === \journal\Operation::DEBIT) ? $e['amount'] : -$e['amount']), 2);

	}

}
