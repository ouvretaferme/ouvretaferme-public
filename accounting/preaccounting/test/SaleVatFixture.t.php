<?php
namespace preaccounting;

/**
 * Le décor des ventes dont le cas choisit la nature et le compte de chaque ligne : leur facture, ses règlements rapprochés et
 * importés, et la taxe lue au journal, par compte et par mois.
 *
 * Les exercices 2026 et 2027 de la structure hôte sont tenus et ouverts dans la transaction du test.
 */
abstract class SaleVatFixtureTest extends FecFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	protected const FARM = '701';
	protected const SERVICE = '706';

	/** Une vente dont chaque ligne est [montant TTC, taux, nature, compte]. */
	protected function sale(string $date, array $items, bool $hasVat = TRUE): \selling\Sale {

		$this->setClock($date.' 12:00:00');

		foreach($items as [, , , $account]) {
			$this->openAccount($account, 'Compte '.$account.' du décor');
		}

		$eSale = $this->createSaleWithItems(array_map(fn(array $item) => [$item[0], $item[1], new \product\Product(), $item[3]], $items), ['hasVat' => $hasVat, 'deliveredAt' => $date], withPayment: FALSE);

		$itemIds = \selling\Item::model()
			->select(['id'])
			->whereSale($eSale)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->getIds();

		// Sans build() : la nature vient du produit, que l'article du décor n'a pas
		foreach($itemIds as $position => $itemId) {
			\selling\Item::model()->whereId($itemId)->update(['nature' => $items[$position][2]]);
		}

		return \selling\SaleLib::getById($eSale['id']);

	}

	/** Remplace les lignes d'une vente, que son prix ou son taux ait changé. */
	protected function replaceItems(\selling\Sale $eSale, array $items): void {

		$cItemBefore = \selling\Item::model()
			->select(\selling\Item::getSelection())
			->whereSale($eSale)
			->getCollection();

		foreach($items as [, , , $account]) {
			$this->openAccount($account, 'Compte '.$account.' du décor');
		}

		$cItem = $this->createItems(\selling\SaleLib::getById($eSale['id']), array_map(fn(array $item) => [$item[0], $item[1], new \product\Product(), $item[3]], $items));

		// Sans build() : la nature vient du produit, que l'article du décor n'a pas
		foreach($cItem as $position => $eItem) {
			\selling\Item::model()->update($eItem, ['nature' => $items[$position][2]]);
		}

		foreach($cItemBefore as $eItem) {
			\selling\ItemLib::delete($eItem);
		}

	}

	/** La facture finale d'une vente. */
	protected function invoice(string $date, \selling\Sale $eSale): \selling\Invoice {

		$this->setClock($date.' 12:00:00');

		$eSale = \selling\SaleLib::getById($eSale['id']);

		$cSale = new \Collection([$eSale['id'] => $eSale]);

		$eInvoice = \selling\InvoiceLib::getNew($this->getStructureFull(), \selling\Invoice::FINAL);
		$eInvoice->merge(['customer' => $eSale['customer'], 'status' => \selling\Invoice::CONFIRMED, 'cSale' => $cSale, 'sales' => array_values($cSale->getIds())]);

		\selling\InvoiceLib::create($eInvoice);
		\selling\InvoiceLib::associateDocument($eInvoice);

		// Sans build() : la facture du décor est datée du jour
		\selling\Invoice::model()->update($eInvoice, ['date' => $date]);

		return \selling\InvoiceLib::getById($eInvoice['id']);

	}

	/**
	 * La facture d'acompte d'une vente, payée et importée le même jour.
	 *
	 * @return array{0: \selling\Invoice, 1: \payment\Payment}
	 */
	protected function deposit(string $date, \selling\Sale $eSale, float $amount): array {

		$this->setClock($date.' 12:00:00');

		$ePayment = $this->createPayment($eSale, $amount, $this->getMethodTransfer());
		$eInvoice = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePayment));

		// Sans build() : la facture d'acompte du décor est datée du jour
		\selling\Invoice::model()->update($eInvoice, ['date' => $date]);

		$this->reconcileInvoicePayment($eInvoice, $amount);
		$this->import($date);

		return [$eInvoice, $ePayment];

	}

	/** Un règlement par virement, rapproché et à importer. */
	protected function reconcile(string $date, \selling\Invoice|\selling\Sale $eDocument, float $amount): \payment\Payment {

		$this->setClock($date.' 12:00:00');

		$ePayment = $this->createPayment(($eDocument instanceof \selling\Sale) ? \selling\SaleLib::getById($eDocument['id']) : \selling\InvoiceLib::getById($eDocument['id']), $amount, $this->getMethodTransfer());
		$this->reconcilePayment($date, $eDocument, $ePayment);

		return $ePayment;

	}

	/** Le virement d'un règlement déjà noté. */
	protected function reconcilePayment(string $date, \selling\Invoice|\selling\Sale $eDocument, \payment\Payment $ePayment): void {

		$this->setClock($date.' 12:00:00');

		$isSale = ($eDocument instanceof \selling\Sale);
		$field = $isSale ? 'sale' : 'invoice';
		$eDocument = $isSale ? \selling\SaleLib::getById($eDocument['id']) : \selling\InvoiceLib::getById($eDocument['id']);
		$amount = $ePayment['amountIncludingVat'];
		$selection = \payment\Payment::getSelection() + [$field => $isSale ? \selling\Sale::getSelection() : \selling\Invoice::getSelection()];

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createCashflowOnBankAccount(($amount > 0.0) ? \bank\Cashflow::CREDIT : \bank\Cashflow::DEBIT, $amount, 'Virement du décor FEC'),
			'source' => $isSale ? \bank\Reconciliation::SALE : \bank\Reconciliation::INVOICE,
			'payment' => \payment\PaymentTransactionLib::getAll($eDocument, $selection)->find(fn(\payment\Payment $e) => $e->is($ePayment), limit: 1, default: new \payment\Payment()),
			$field => $isSale ? \selling\SaleLib::getById($eDocument['id']) : \selling\InvoiceLib::getById($eDocument['id']),
			'amount' => $amount,
		]));

	}

	protected function import(string $date, string $type = 'invoice'): void {

		$this->setClock($date.' 12:00:00');
		$this->setAdminOnline();

		ImportLib::do($this->getStructureAccounting(), $type, substr($date, 0, 7).'-01', new \cash\Register(), \invoicing\Invoicing::OUT);

	}

	protected function getHashes(array $invoices, array $payments): array {

		$hashes = [];

		foreach($invoices as $eDocument) {
			$hashes[] = ($eDocument instanceof \invoicing\Invoicing) ?
				\invoicing\InvoicingLib::getById($eDocument['id'])['accountingHash'] :
				\selling\InvoiceLib::getById($eDocument['id'])['accountingHash'];
		}

		foreach($payments as $ePayment) {

			$hash = \payment\PaymentLib::getById($ePayment['id'])['accountingHash'];

			$this->assertTrue($hash !== NULL, 'le règlement '.$ePayment['id'].' est importé');
			$hashes[] = $hash;

		}

		return array_values(array_unique(array_filter($hashes)));

	}

	protected function getVat(array $invoices, array $payments): array {
		return $this->getVatOfHashes($this->getHashes($invoices, $payments));
	}

	/** Le solde créditeur de chaque compte de taxe de vente, ou de cette classe, par mois, sans les mois à zéro. */
	protected function getVatOfHashes(array $hashes, string $class = '445'): array {

		if($hashes === []) {
			return [];
		}

		$vat = [];

		$cOperation = \journal\Operation::model()
			->select(['date', 'accountLabel', 'type', 'amount'])
			->whereHash('IN', $hashes)
			->whereAccountLabel('LIKE', $class.'%')
			->getCollection();

		foreach($cOperation as $eOperation) {

			$account = substr($eOperation['accountLabel'], 0, 5);
			$month = substr($eOperation['date'], 0, 7);

			$vat[$account][$month] = round(($vat[$account][$month] ?? 0.0) + (($eOperation['type'] === \journal\Operation::CREDIT) ? 1 : -1) * $eOperation['amount'], 2);

		}

		return self::sortVat(array_map(fn(array $byMonth) => array_filter($byMonth, fn(float $amount) => $amount !== 0.0), $vat));

	}

	protected static function sortVat(array $vat): array {

		$vat = array_filter($vat);
		ksort($vat);

		foreach(array_keys($vat) as $account) {
			ksort($vat[$account]);
		}

		return $vat;

	}

	/** Les exercices 2026 et 2027 de la structure, ouverts et tenus à l'engagement. */
	protected function prepare(
		?string $vatSystem = \financialYear\FinancialYear::REEL_NORMAL,
		string $vatChargeability = \structure\Configuration::DEBIT,
		bool $hasVat = TRUE,
	): bool {

		$this->setClock('2027-01-15 12:00:00');

		if($this->requireFinancialYear() === FALSE) {
			return FALSE;
		}

		if($this->assertDecorPresent(
			$this->getFinancialYear()['startDate'] === '2027-01-01' and \financialYear\FinancialYearLib::getFinancialYearForDate('2026-12-15', \financialYear\FinancialYearLib::getAll())['endDate'] === '2026-12-31',
			'deux exercices contigus de la structure '.static::STRUCTURE.', 2026 et 2027'
		) === FALSE) {
			return FALSE;
		}

		// Sans build() : le décor pose la tenue et rouvre un exercice que le formulaire ne rouvre pas
		\financialYear\FinancialYear::model()
			->whereEndDate('IN', ['2026-12-31', '2027-12-31'])
			->update([
				'taxSystem' => \financialYear\FinancialYear::BA_REEL_NORMAL,
				'accountingMode' => \financialYear\FinancialYear::ACCOUNTING,
				'accountingType' => \financialYear\FinancialYear::ACCRUAL,
				'status' => \financialYear\FinancialYear::OPEN,
				'vatSystem' => $vatSystem,
				'vatFrequency' => ($vatSystem === NULL) ? NULL : \financialYear\FinancialYear::MONTHLY,
			]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->setAdminOnline();

		// Sans build() : une pièce que la structure hôte porte déjà sur ces mois sort de l'import du cas, par sa date
		\invoicing\Invoicing::model()
			->whereDate('>=', '2026-12-01')
			->update(['date' => '2020-01-01']);

		\selling\Invoice::model()
			->whereStructure($this->eStructure)
			->whereDate('>=', '2026-12-01')
			->update(['date' => '2020-01-01']);

		// Sans build() : l'assujettissement et l'option se posent sans la date d'effet que le formulaire exigerait
		\structure\Configuration::model()->whereStructure($this->eStructure)->update(['hasVat' => $hasVat]);
		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;
		$this->setVatChargeability($vatChargeability);

		return TRUE;

	}

}
?>
