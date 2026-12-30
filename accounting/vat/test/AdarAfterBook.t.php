<?php
namespace vat;

/**
 * Assiette de la taxe sur le chiffre d'affaires des exploitants agricoles l'année qui suit un livre des recettes
 * (AdarLib::getTaxableBase()).
 *
 * Une vente de décembre encore due à la fin du livre n'y est écrite nulle part. L'ouverture de la comptabilité la
 * contre-passe, et son règlement entre au produit : elle compte l'année de son encaissement, puisque « Seules les recettes
 * encaissées doivent être prises en compte » (BOI-TCA-CAEA, § 110), et pas du tout tant que rien n'est payé.
 *
 * Joué par le chemin du produit : la facture, l'ouverture par OpeningLib::open(), les règlements importés par ImportLib::do().
 * Décor à des années lointaines sur F5, dans la transaction du harnais, annulée après chaque méthode.
 *
 * Lancement : dev/test package=vat file=AdarAfterBook
 */
class AdarAfterBookTest extends \financialYear\EntryBalanceBookFixtureTest {

	/**
	 * Une facture de 1 000 € hors taxes de décembre, réglée pour moitié en février puis en mars : 0, 500 puis 1 000. Après un
	 * exercice déjà en comptabilité, que ce décor clôt sans rien constater, les montants sont les mêmes.
	 *
	 * Ils ne changent pas quand la structure passe à l'impôt sur les sociétés après l'ouverture. Un avoir de 200 € de décembre
	 * remboursé en avril baisse ensuite la base de 200 €, sauf après un exercice en comptabilité, qui l'avait déjà compté.
	 */
	public function testASaleCountsTheYearItIsPaid(): void {

		$this->setAdminOnline();

		$year = 1972;

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use(&$year) {

			foreach([\financialYear\FinancialYear::MICRO_BA, \financialYear\FinancialYear::BA_REEL_SIMPLIFIE] as $taxSystem) {

				$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').', vers '.$taxSystem;
				$isBook = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

				[$eFinancialYearPrevious, $eFinancialYearNext] = $this->createYears($year);

				// Sans build() : le cas veut l'exercice précédent dans le mode du parcours et le suivant dans le régime
				// demandé, ce que l'écran des paramètres ne change pas une fois l'exercice créé.
				\financialYear\FinancialYear::model()->update($eFinancialYearPrevious, ['accountingMode' => $accountingMode]);
				\financialYear\FinancialYear::model()->update($eFinancialYearNext, ['taxSystem' => $taxSystem]);
				$eFinancialYearPrevious['accountingMode'] = $accountingMode;
				$eFinancialYearNext['taxSystem'] = $taxSystem;

				\financialYear\FinancialYearLib::deleteCache($this->eStructure);

				if($hasVat) {
					$this->setHasVat($eFinancialYearPrevious);
					$this->setHasVat($eFinancialYearNext);
				}

				$this->setClock($year.'-12-10 12:00:00');
				$eInvoice = $this->createInvoice($this->createSaleWithItems([$hasVat ? [1200.00, 20.0] : [1000.00, 0.0]], ['hasVat' => $hasVat], withPayment: FALSE));

				$this->closePreviousYear($eFinancialYearPrevious);

				$corrections = $isBook ?
					\financialYear\EntryBalanceLib::buildCorrections($eFinancialYearPrevious, $eFinancialYearNext, $this->getBankInput(\financialYear\EntryBalanceLib::getProposal($eFinancialYearPrevious, $eFinancialYearNext))) :
					[];

				$this->openFinancialYear($eFinancialYearPrevious, $eFinancialYearNext, $corrections);

				$this->assertEquals($isBook ? -1000.0 : 0.0, $this->getSold($eFinancialYearNext), $label.' : contrôle du décor, seule l\'ouverture qui suit un livre contre-passe la vente');
				$this->assertEquals(0.0, round(AdarLib::getTaxableBase($eFinancialYearNext), 2), $label.' : rien n\'est payé');

				foreach(['02' => 500.0, '03' => 1000.0] as $month => $expected) {

					$this->setClock(($year + 1).'-'.$month.'-01 12:00:00');
					$this->payInvoice($eInvoice, $hasVat ? 600.00 : 500.00);
					$this->import(($year + 1).'-'.$month.'-01');

					$this->assertEquals($expected, round(AdarLib::getTaxableBase($eFinancialYearNext), 2), $label.' : '.$expected.' € encaissés');

				}

				if($taxSystem === \financialYear\FinancialYear::BA_REEL_SIMPLIFIE) {

					// Sans build() : le cas veut le seul impôt, que l'écran des paramètres laisse changer sur un exercice ouvert
					\financialYear\FinancialYear::model()->update($eFinancialYearNext, ['incomeTax' => \financialYear\FinancialYear::IS]);
					$eFinancialYearNext['incomeTax'] = \financialYear\FinancialYear::IS;
					\financialYear\FinancialYearLib::deleteCache($this->eStructure);

					$this->assertEquals(1000.0, round(AdarLib::getTaxableBase($eFinancialYearNext), 2), $label.' : passée à l\'impôt sur les sociétés après l\'ouverture');

				}

				$this->insertSold($eFinancialYearNext, \journal\Operation::CREDIT, 200.00, \journal\JournalSetting::HASH_LETTER_RETAINED, $hasVat);
				$this->insertSold($eFinancialYearNext, \journal\Operation::DEBIT, 200.00, \journal\JournalSetting::HASH_LETTER_CASHFLOW, $hasVat);

				$this->assertEquals($isBook ? 800.0 : 1000.0, round(AdarLib::getTaxableBase($eFinancialYearNext), 2), $label.' : un avoir de décembre remboursé');

				$year += 2;

			}

		});

	}

	/**
	 * Une ligne au 70, avec la règle de TVA de la structure. Hors build() : l'ouverture écrit l'extourne d'un avoir sans passer
	 * par un formulaire, et le cas ne mesure que son sens et son empreinte. La transaction de la méthode emporte la ligne.
	 */
	private function insertSold(\financialYear\FinancialYear $eFinancialYear, string $type, float $amount, string $letter, bool $hasVat): void {

		$account = \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS.'1';
		$date = substr($eFinancialYear['startDate'], 0, 4).'-04-01';

		$eOperation = new \journal\Operation([
			'financialYear' => $eFinancialYear,
			'accountNumber' => $account,
			'accountLabel' => \account\AccountLabelLib::pad($account),
			'date' => $date,
			'occurredAt' => $date,
			'description' => 'Avoir du décor',
			'amount' => $amount,
			'type' => $type,
			'vatRate' => $hasVat ? 20.00 : 0.00,
			'vatRule' => $hasVat ? \journal\Operation::VAT_STD : \journal\Operation::VAT_0,
			'hash' => \journal\OperationLib::generateHash($letter),
		]);

		\journal\Operation::model()->insert($eOperation);

	}

	/** Le solde du compte 70 sur l'exercice, au crédit. */
	private function getSold(\financialYear\FinancialYear $eFinancialYear): float {

		$cOperation = \journal\Operation::model()
			->select(['type', 'amount'])
			->whereFinancialYear($eFinancialYear)
			->whereAccountLabel('LIKE', \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS.'%')
			->getCollection();

		$amount = 0.0;

		foreach($cOperation as $eOperation) {
			$amount += ($eOperation['type'] === \journal\Operation::CREDIT) ? $eOperation['amount'] : -1 * $eOperation['amount'];
		}

		return round($amount, 2);

	}

	private function payInvoice(\selling\Invoice $eInvoice, float $amount): void {

		$this->createPayment($eInvoice, $amount, $this->getMethodTransfer());

		$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);

		$ePayment = \payment\PaymentTransactionLib::getAll($eInvoice, \payment\Payment::getSelection() + ['invoice' => \selling\Invoice::getSelection()])
			->find(fn($ePayment) => $ePayment['cashflow']->empty(), limit: 1, default: new \payment\Payment());

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, $amount, 'Virement du décor', \Clock::date()),
			'source' => \bank\Reconciliation::INVOICE,
			'payment' => $ePayment,
			'invoice' => $eInvoice,
			'amount' => $amount,
		]));

	}

	private function import(string $from): void {

		$this->setAdminOnline();

		\preaccounting\ImportLib::do($this->getStructureAccounting(), 'invoice', $from, $this->getRegister(), \invoicing\Invoicing::OUT);

	}

}
?>
