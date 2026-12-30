<?php
namespace preaccounting;

/**
 * Le passage de l'engagement en 2026 au livre des recettes du micro-BA en 2027 : le règlement de 2027 d'une vente
 * agricole de 2026 écrit la recette au livre (FecLib::isReceiptSettlement()), et le livre-journal de 2026 dit ce
 * qu'il faut en retirer (IncomeBookLib::getBook(), `collectedLater`).
 *
 * Les valeurs attendues viennent des textes, et non du code :
 * - la recette du micro-BA est la somme encaissée dans l'année (article 64 bis du CGI, I), au hors taxes, et elle
 *   compte pour le seuil même née d'une créance de l'année d'avant (BOI-BA-REG-10-20-10 § 80) ;
 * - 120 TTC à 20 % font une base de 100 et une taxe de 20 (CGI 266, 1, a) ;
 * - exigible à l'encaissement, la taxe d'une vente agricole l'est au règlement de 2027 (CGI 298 bis, I, 2°) et se
 *   collecte avec lui. Aux débits, elle l'était en 2026 et ne se déclare pas deux fois : la ligne de 70 porte la règle
 *   hors champ.
 *
 * Le décor est celui de F8, une EARL dont les deux exercices 2026 et 2027 sont posés par le cas, à horloge fixe.
 *
 * Lancement : dev/test package=preaccounting file=CashReceiptsSwitch
 */
class CashReceiptsSwitchTest extends FecFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F8;

	private const ACCRUAL = [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL];
	private const RECEIPTS = [\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::CASH];

	public function setUp(): void {

		$this->setClock('2027-02-10');

		parent::setUp();

	}

	/**
	 * Le règlement par virement de janvier 2027 d'une facture de décembre 2026 déjà au journal : 70 au hors taxes, sa
	 * taxe au 44571 si elle attendait au 44588, aucun tiers ni banque, au journal de vente. La recette compte au livre
	 * de 2027 et au seuil, et le livre-journal de 2026 la dit à retirer.
	 */
	public function testBankSettlementWritesTheReceipt(): void {

		$this->eachSwitch(function(string $taxSystemBefore, bool $hasVat) {

			$label = $taxSystemBefore.' / '.($hasVat ? 'assujettie' : 'non assujettie');

			$this->setSwitch($taxSystemBefore, $hasVat);

			$before = $this->read();
			$collectedBefore = \journal\IncomeBookLib::getBook(2026)['collectedLater']['total'] ?? 0.0;

			$eInvoice = $this->createInvoice2026($hasVat ? 20.0 : 0.0);
			$this->import('invoice', '2026-12-01');
			$ePayment = $this->pay($eInvoice, '2027-01-12', 120.0);
			$this->import('invoice', '2027-01-01');

			$hash = \payment\PaymentLib::getById($ePayment['id'])['accountingHash'];

			$this->assertDiffer(NULL, $hash, $label.' : le règlement entre au journal');

			$expected = $hasVat
				? [$this->label('44571') => -20.0, $this->label('70') => -100.0]
				: [$this->label('70') => -120.0];

			$this->assertEquals($expected, $this->aggregateOperations($hash), $label.' : la recette au hors taxes, sans tiers ni banque');
			$this->assertEquals(\journal\JournalSetting::JOURNAL_CODE_SELL, $this->getJournalCode($hash), $label.' : au journal de vente');
			// La taxe exigible à l'encaissement se déclare avec ce règlement, base comprise
			if($hasVat) {
				$this->assertDiffer(\journal\Operation::VAT_HC, $this->getProductVatRule($hash), $label.' : le 70 entre dans la base déclarée');
			}

			$after = $this->read();
			$receipt = $hasVat ? 100.0 : 120.0;

			$this->assertEquals($receipt, round($after['book'] - $before['book'], 2), $label.' : la recette au livre de 2027');
			$this->assertEquals($receipt, round($after['threshold'] - $before['threshold'], 2), $label.' : la recette au seuil de 2027');

			if($taxSystemBefore === \financialYear\FinancialYear::MICRO_BA) {

				$collectedLater = \journal\IncomeBookLib::getBook(2026)['collectedLater'];

				$this->assertEquals($receipt, round(($collectedLater['total'] ?? 0.0) - $collectedBefore, 2), $label.' : le livre-journal de 2026 dit le montant à retirer');
				$this->assertEquals('2027-01-12', last($collectedLater['payments'] ?? [])['paidAt'] ?? NULL, $label.' : à la date de l\'encaissement');

			}

		});

	}

	/**
	 * Un avoir émis de décembre 2026, passé par la plateforme et remboursé en janvier 2027, retire sa recette du livre de
	 * 2027, et le livre-journal de 2026 le dit : 100 de moins, comme sa facture de vente de 120 en ajoutait 100. Ses
	 * totaux sont positifs quand son remboursement est négatif. Un ancien remboursement noté en positif donne la même chose.
	 */
	public function testRefundOfAnElectronicCreditNote(): void {

		foreach([-120.0, 120.0] as $amount) {

			$this->eachSwitch(function(string $taxSystemBefore, bool $hasVat) use($amount) {

				$label = $taxSystemBefore.' / '.($hasVat ? 'assujettie' : 'non assujettie').' / règlement de '.$amount;

				$this->setSwitch($taxSystemBefore, $hasVat);

				$before = $this->read();
				$collectedBefore = \journal\IncomeBookLib::getBook(2026)['collectedLater']['total'] ?? 0.0;

				$eInvoicing = $this->createInvoicingCreditNote($this->createInvoice2026($hasVat ? 20.0 : 0.0, amount: -120.0));
				$this->import('invoicing', '2026-12-01');
				$ePayment = ($amount < 0.0) ?
					$this->refundInvoicing($eInvoicing, 120.0, '2027-01-12') :
					$this->createPaymentOnInvoicing($eInvoicing, $amount, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -120.0, 'Remboursement du décor', '2027-01-12'), ['paidAt' => '2027-01-12']);
				$this->import('invoicing', '2027-01-01');

				$expected = $hasVat
					? [$this->label('44571') => 20.0, $this->label('70') => 100.0]
					: [$this->label('70') => 120.0];

				$this->assertEquals($expected, $this->aggregateOperations(\payment\PaymentLib::getById($ePayment['id'])['accountingHash'] ?? ''), $label.' : la recette reprise au hors taxes');

				$after = $this->read();
				$receipt = $hasVat ? -100.0 : -120.0;

				$this->assertEquals($receipt, round($after['book'] - $before['book'], 2), $label.' : le livre de 2027');
				$this->assertEquals($receipt, round($after['threshold'] - $before['threshold'], 2), $label.' : le seuil de 2027');

				if($taxSystemBefore === \financialYear\FinancialYear::MICRO_BA) {
					$this->assertEquals($receipt, round((\journal\IncomeBookLib::getBook(2026)['collectedLater']['total'] ?? 0.0) - $collectedBefore, 2), $label.' : ce que le livre-journal de 2026 retire');
				}

			});

		}

	}

	/**
	 * Le même avoir remboursé en deux fois : le livre-journal de 2026 donne à chaque remboursement sa part de la recette
	 * reprise, au hors taxes.
	 */
	public function testRefundsOfAnElectronicCreditNote(): void {

		foreach([[TRUE, [-40.0, -60.0]], [FALSE, [-48.0, -72.0]]] as [$hasVat, $expected]) {

			$this->setSwitch(\financialYear\FinancialYear::MICRO_BA, $hasVat);

			$eInvoicing = $this->createInvoicingCreditNote($this->createInvoice2026($hasVat ? 20.0 : 0.0, amount: -120.0));
			$this->import('invoicing', '2026-12-01');
			$this->refundInvoicing($eInvoicing, 48.0, '2027-01-12');
			$this->refundInvoicing($eInvoicing, 72.0, '2027-01-20');

			$hash = \invoicing\InvoicingLib::getById($eInvoicing['id'])['accountingHash'];
			$payments = array_filter(\journal\IncomeBookLib::getBook(2026)['collectedLater']['payments'] ?? [], fn(array $payment) => $payment['eOperation']['hash'] === $hash);

			$this->assertEquals($expected, array_column($payments, 'amount'), $hasVat ? 'assujettie' : 'non assujettie');

		}

	}

	/**
	 * Aux débits, la taxe de la facture de décembre était exigible en 2026 : le règlement de janvier n'écrit pas de
	 * 44571, et son 70 porte la règle hors champ, hors de la base de la déclaration de 2027.
	 */
	public function testDebitTaxIsNotCollectedAgain(): void {

		$this->setSwitch(\financialYear\FinancialYear::MICRO_BA, TRUE);
		$this->setVatChargeability(\structure\Configuration::DEBIT);
		\structure\ConfigurationLib::forget($this->eStructure);

		$eInvoice = $this->createInvoice2026(20.0);
		$this->import('invoice', '2026-12-01');
		$ePayment = $this->pay($eInvoice, '2027-01-12', 120.0);
		$this->import('invoice', '2027-01-01');

		$hash = \payment\PaymentLib::getById($ePayment['id'])['accountingHash'];

		$this->assertEquals([$this->label('70') => -100.0], $this->aggregateOperations($hash), 'aux débits : 70 au hors taxes, aucune taxe');
		$this->assertEquals(\journal\Operation::VAT_HC, $this->getProductVatRule($hash), 'aux débits : la ligne porte la règle hors champ');

		$search = new \Search(['financialYear' => $this->getYear(2027)]);
		$search->set('minDate', '2027-01-01');
		$search->set('maxDate', '2027-01-31');

		$turnover = round(array_sum(\vat\VatLib::getTurnoverOperations($search)->getColumn('amount')), 2);

		$this->assertEquals(0.0, $turnover, 'aux débits : rien dans la base déclarée en janvier 2027');

	}

	/**
	 * Le règlement attend la facture de 2026 qui peut encore entrer, au réel comme au micro-BA, et l'écran et la
	 * synthèse du mois l'écartent tous les deux. Une facture qui n'entrera plus ne fait attendre personne : exercice
	 * clos, client écarté de la comptabilité, ou facture antérieure à tout exercice.
	 */
	public function testPaymentWaitsOnlyForAnImportableDocument(): void {

		foreach([\financialYear\FinancialYear::MICRO_BA, \financialYear\FinancialYear::BA_REEL_SIMPLIFIE] as $taxSystemBefore) {

			// Facture importable : elle attend
			$this->setSwitch($taxSystemBefore, TRUE);

			$eInvoice = $this->createInvoice2026(20.0);
			$ePayment = $this->pay($eInvoice, '2027-01-12', 120.0);

			$this->assertEquals(ImportLib::IGNORED_DOCUMENT_NOT_IMPORTED, $this->getScreenPayment($ePayment)['ignoredReason'], $taxSystemBefore.', facture importable : le règlement attend sa facture');
			$this->assertEquals(0, $this->countReady('2027-01', $ePayment), $taxSystemBefore.', facture importable : la synthèse ne le compte pas');

			// Exercice clos : la facture n'entrera plus, le règlement passe
			$this->closePrevious();

			$this->assertEquals(NULL, $this->getScreenPayment($ePayment)['ignoredReason'], $taxSystemBefore.', exercice clos : le règlement n\'attend plus');
			$this->assertEquals(1, $this->countReady('2027-01', $ePayment), $taxSystemBefore.', exercice clos : la synthèse le compte');

		}

		// Client écarté de la comptabilité : sa facture n'entre jamais
		$this->setSwitch(\financialYear\FinancialYear::MICRO_BA, TRUE);

		$eInvoice = $this->createInvoice2026(20.0);
		$ePayment = $this->pay($eInvoice, '2027-01-12', 120.0);

		\selling\Customer::model()->update($eInvoice['customer'], ['accountingIgnoredAt' => new \Sql('NOW()')]);

		$this->assertEquals(NULL, $this->getScreenPayment($ePayment)['ignoredReason'], 'client écarté : le règlement n\'attend pas une facture que l\'import n\'écrira pas');
		$this->assertEquals(1, $this->countReady('2027-01', $ePayment), 'client écarté : la synthèse le compte');

		\selling\Customer::model()->update($eInvoice['customer'], ['accountingIgnoredAt' => NULL]);

		// Facture antérieure à tout exercice : rien ne peut l'écrire
		$eInvoice = $this->createInvoice2026(20.0, '2025-12-15');
		$ePayment = $this->pay($eInvoice, '2027-01-12', 120.0);

		$this->assertEquals(NULL, $this->getScreenPayment($ePayment)['ignoredReason'], 'sans exercice : le règlement n\'attend pas');
		$this->assertEquals(1, $this->countReady('2027-01', $ePayment), 'sans exercice : la synthèse le compte');

	}

	/**
	 * La micro-entreprise garde la pièce de tiers : ses recettes sont les créances acquises (BOI-BIC-DECLA-10-10-20
	 * § 10), la vente de décembre est de 2026.
	 */
	public function testMicroEntrepriseKeepsTheThirdPartyPiece(): void {

		$this->setSwitch(\financialYear\FinancialYear::MICRO_ENTREPRISE, TRUE, \financialYear\FinancialYear::MICRO_ENTREPRISE);

		$eInvoice = $this->createInvoice2026(20.0);
		$this->import('invoice', '2026-12-01');
		$ePayment = $this->pay($eInvoice, '2027-01-12', 120.0);
		$this->import('invoice', '2027-01-01');

		$operations = $this->aggregateOperations(\payment\PaymentLib::getById($ePayment['id'])['accountingHash']);

		$this->assertEquals(-120.0, $operations[$this->label('411')] ?? NULL, 'micro-entreprise : le règlement solde le client');
		$this->assertEquals(NULL, $operations[$this->label('70')] ?? NULL, 'micro-entreprise : aucune recette au règlement');

	}

	/**
	 * Les deux exercices de F8, 2026 à l'engagement au régime donné, 2027 au livre des recettes, et l'assujettissement
	 * de la structure, à l'encaissement.
	 */
	private function setSwitch(string $taxSystemBefore, bool $hasVat, string $taxSystemAfter = \financialYear\FinancialYear::MICRO_BA): void {

		foreach([[2026, self::ACCRUAL, $taxSystemBefore], [2027, self::RECEIPTS, $taxSystemAfter]] as [$year, [$accountingMode, $accountingType], $taxSystem]) {

			\financialYear\FinancialYear::model()
				->whereStartDate($year.'-01-01')
				->update([
					'accountingMode' => $accountingMode,
					'accountingType' => $accountingType,
					'taxSystem' => $taxSystem,
					'status' => \financialYear\FinancialYear::OPEN,
					'closeDate' => NULL,
					'incomeTax' => 'ir',
				]);

		}

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		\structure\Configuration::model()->whereStructure($this->eStructure)->update(['hasVat' => $hasVat]);
		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;
		$this->setVatChargeability(\structure\Configuration::CASH);
		\structure\ConfigurationLib::forget($this->eStructure);

	}

	private function closePrevious(): void {

		\financialYear\FinancialYear::model()
			->whereStartDate('2026-01-01')
			->update(['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => '2027-02-01']);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	private function getYear(int $year): \financialYear\FinancialYear {

		return \financialYear\FinancialYearLib::getAll()->find(fn($eFinancialYear) => $eFinancialYear['startDate'] === $year.'-01-01', limit: 1);

	}

	/** Une facture de 120 TTC au compte 701, datée du 15 décembre 2026, sauf à en donner une autre date ou un autre montant. */
	private function createInvoice2026(float $vatRate, string $date = '2026-12-15', float $amount = 120.0): \selling\Invoice {

		$eSale = $this->createSaleWithItems([[$amount, $vatRate]], ['deliveredAt' => $date, 'hasVat' => $vatRate > 0.0], withPayment: FALSE);
		\selling\Item::model()->whereSale($eSale)->update(['accountNumber' => '701']);

		$eInvoice = $this->createInvoice($eSale);
		\selling\Invoice::model()->update($eInvoice, ['date' => $date]);

		return \selling\InvoiceLib::getById($eInvoice['id']);

	}

	/** Un règlement par virement, rapproché d'un mouvement bancaire de sa date : le décor le pose à cette date (addPaymentReconciled()). */
	private function pay(\selling\Invoice $eInvoice, string $paidAt, float $amount): \payment\Payment {

		$this->setClock($paidAt);

		$ePayment = $this->addPaymentReconciled($eInvoice, $amount);

		$this->setClock('2027-02-10');

		return $ePayment;

	}

	private function import(string $type, string $from): void {

		$this->setAdminOnline();

		ImportLib::do($this->getStructureAccounting(), $type, $from, new \cash\Register(), \invoicing\Invoicing::OUT);

	}

	/** La recette agricole du livre-journal et celle du seuil, pour 2027. */
	private function read(): array {

		$cFinancialYear = \journal\IncomeBookLib::getFinancialYears(2027);

		return [
			'book' => array_sum(array_column(\journal\IncomeBookLib::getSections('2027-01-01', '2027-12-31', $cFinancialYear), 'total')),
			'threshold' => \overview\ThresholdLib::getMicroBaReceipts([2027 => $cFinancialYear], [])['years'][2027]['receipts'],
		];

	}

	/** Le règlement tel que l'écran du mois de son règlement le montre, avec sa raison. */
	private function getScreenPayment(\payment\Payment $ePayment): \payment\Payment {

		$this->setAdminOnline();

		$cPayment = ResumeLib::getPayments($this->getStructureAccounting(), 'invoice', '2027-01-01', '2027-01-31', \invoicing\Invoicing::OUT);

		ImportLib::applyIgnoredReasons($cPayment);

		return $cPayment->find(fn($e) => $e->is($ePayment), limit: 1, default: new \payment\Payment(['ignoredReason' => 'absent de l\'écran']));

	}

	/** Les règlements du mois que la synthèse compte à importer, parmi ceux du décor qui restent sans empreinte. */
	private function countReady(string $month, \payment\Payment $ePayment): int {

		$eStructure = $this->getStructureAccounting();

		$before = (int)(ResumeLib::countNotImportedPayments($eStructure, [$month], 'invoice', \invoicing\Invoicing::OUT)[$month]['count'] ?? 0);

		\payment\Payment::model()->update($ePayment, ['status' => \payment\Payment::NOT_PAID]);
		$without = (int)(ResumeLib::countNotImportedPayments($eStructure, [$month], 'invoice', \invoicing\Invoicing::OUT)[$month]['count'] ?? 0);
		\payment\Payment::model()->update($ePayment, ['status' => \payment\Payment::PAID]);

		return $before - $without;

	}

	private function label(string $class): string {

		return \account\AccountLabelLib::pad($class);

	}

	private function getJournalCode(string $hash): ?string {

		$eOperation = \journal\Operation::model()
			->select(['journalCode' => ['code']])
			->whereHash($hash)
			->get();

		return $eOperation['journalCode']['code'] ?? NULL;

	}

	private function getProductVatRule(string $hash): ?string {

		return \journal\Operation::model()
			->whereHash($hash)
			->whereAccountLabel('LIKE', \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS.'%')
			->getValue('vatRule');

	}

}
?>
