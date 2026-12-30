<?php
namespace preaccounting;

/**
 * Deux imports du même mois lancés ensemble n'écrivent chaque pièce qu'une fois.
 *
 * `ImportLib::do()` lit son lot dans l'instantané de sa transaction : la seconde requête lit les mêmes documents
 * et règlements sans empreinte que la première, puis attend son COMMIT au premier verrou et écrit à son tour.
 * Le cas rejoue cet entrelacement sur une seule connexion : le lot est lu avant l'import, l'import passe, puis
 * le lot lu avant s'écrit par les méthodes de `do()`, comme le ferait la seconde requête après son attente.
 * Sur une seule connexion, une lecture simple voit aussi ce qui vient d'être écrit : le cas prouve que la garde
 * relit avant d'écrire, pas qu'elle attend le verrou.
 *
 * Lancement : dev/test package=preaccounting file=ImportConcurrent
 */
class ImportConcurrentTest extends FecFixtureTest {

	private const ITEMS = [[60.00, 5.5], [40.00, 20.0]];

	/** Les lignes de produit qu'un import de la facture écrit : une par taux. */
	private const INCOME_LINES = 2;

	/** À l'engagement, la pièce de la facture entre une fois. */
	public function testDocumentImportedMeanwhile(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		[$eInvoice] = $this->createInvoiceReconciled(self::ITEMS, 100.00);

		$this->importInterleaved(substr($this->getFinancialYear()['startDate'], 0, 7).'-01');

		$this->assertEquals(self::INCOME_LINES, $this->countIncomeOperations($eInvoice), 'une ligne de produit par taux, pas deux');
		$this->assertEquals(1, $this->countGroups($eInvoice), 'un seul groupe d\'écritures pour la pièce de la facture');

	}

	/** En trésorerie, le règlement porte le produit et entre une fois. */
	public function testPaymentImportedMeanwhile(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS);

		[$eInvoice, $ePayment] = $this->createInvoiceReconciled(self::ITEMS, 100.00);

		$this->importInterleaved(substr(\Clock::date(), 0, 7).'-01');

		$this->assertDiffer(NULL, \payment\PaymentLib::getById($ePayment['id'])['accountingHash'], 'le règlement est importé');
		$this->assertEquals(self::INCOME_LINES, $this->countIncomeOperations($eInvoice), 'une ligne de produit par taux, pas deux');
		$this->assertEquals(1, $this->countGroups($eInvoice), 'un seul groupe d\'écritures pour le règlement');

	}

	/**
	 * Le lot d'un mois lu comme `do()` le lit, puis l'import par `do()`, puis l'écriture du lot lu avant par les
	 * méthodes privées que `do()` appelle : celle de la seconde requête, qui a lu avant le COMMIT de la première.
	 */
	private function importInterleaved(string $from): void {

		$this->setAdminOnline();

		$eStructure = $this->getStructureAccounting();
		$eFinancialYear = \financialYear\FinancialYearLib::getOpenFinancialYearByDate($from);
		$to = $this->invoke('getMonthEnd', $from);
		$direction = \invoicing\Invoicing::OUT;

		$cDocument = $this->invoke('getDocumentsForImport', $eStructure, $eFinancialYear, 'invoice', $from, $to, $direction);
		$cOperation = $this->invoke('getOperationsForImport', $eStructure, 'invoice', $from, $to, $this->getRegister(), $direction, $cDocument, TRUE);

		$this->assertTrue($cDocument->count() + $cOperation->count() > 0, 'le mois a quelque chose à importer');

		ImportLib::do($eStructure, 'invoice', $from, $this->getRegister(), $direction);

		$cAccount = \account\AccountLib::deferred($eStructure, $eFinancialYear);
		$cPaymentMethod = \payment\MethodLib::getByStructure($eStructure, NULL, FALSE);
		$creditNoteLinks = $this->invoke('getCreditNoteLinks', $eStructure, $cDocument);

		foreach($cDocument->find(fn($eDocument) => ImportLib::getIgnoredReason($eDocument) === NULL) as $eDocument) {
			$this->invoke('importDocument', $eStructure, $eFinancialYear, $eDocument, $eDocument['operations'], $cAccount, $cPaymentMethod, $creditNoteLinks);
		}

		foreach($cOperation->find(fn($ePayment) => ImportLib::getIgnoredReason($ePayment) === NULL) as $ePayment) {
			$this->invoke('importPayment', $eFinancialYear, $ePayment, $ePayment['operations'], $cAccount, $cPaymentMethod);
		}

	}

	private function invoke(string $method, mixed ...$arguments): mixed {

		return new \ReflectionMethod(ImportLib::class, $method)->invoke(NULL, ...$arguments);

	}

	/** Les lignes de produit (classe 70) écrites pour cette facture, tous groupes confondus. */
	private function countIncomeOperations(\selling\Invoice $eInvoice): int {

		return \journal\Operation::model()
			->whereAccountLabel('LIKE', \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS.'%')
			->whereDocument($eInvoice['number'])
			->count();

	}

	/** Les groupes d'écritures qui portent un produit de cette facture. */
	private function countGroups(\selling\Invoice $eInvoice): int {

		return count(array_unique(\journal\Operation::model()
			->whereAccountLabel('LIKE', \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS.'%')
			->whereDocument($eInvoice['number'])
			->getColumn('hash')));

	}

}
?>
