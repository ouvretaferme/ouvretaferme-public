<?php
namespace preaccounting;

/**
 * L'écriture d'un avoir part au compte de l'article qu'il rend, et solde celle de la vente compte par compte.
 *
 * Le client (411) est crédité par le débit « de l'une des subdivisions du compte 70 pour le montant des factures
 * d'avoir » (PCG, art. 1214-41). On en déduit que c'est la subdivision où la vente est passée. Le compte de l'article
 * est à chaque fois un autre que celui de son produit, vers lequel l'avoir partirait sans cette reprise.
 *
 * À l'engagement, l'avoir est importé au journal ; en trésorerie, c'est son remboursement ; au livre des recettes aussi,
 * où toute vente va au 70 et l'article garde son compte pour le jour où la structure passe en comptabilité.
 *
 * Lancement : dev/test package=preaccounting file=CreditNoteAccount
 */
class CreditNoteAccountTest extends FecFixtureTest {

	/** Le compte du produit, et celui choisi sur la vente. */
	private const ACCOUNT_PRODUCT = '7011';
	private const ACCOUNT_CHOSEN = '7088';
	private const ACCOUNT_THIRD_PARTY = '467';
	private const ACCOUNT_MISSING = '70799999';

	public function testEachRegime(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->openAccounts();

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat);

			$eSale = $this->createSaleWithAccount($hasVat ? 20.0 : 0.0, self::ACCOUNT_CHOSEN);
			$eSaleCredit = $this->createCreditNote($eSale);

			$this->assertEquals([self::ACCOUNT_CHOSEN], $this->getAccountNumbers($eSaleCredit), $label.' : l\'article de l\'avoir porte le compte de la vente');

			if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {

				$ePayment = $this->createRefund($eSaleCredit);

				$fec = $this->aggregateFec($this->generateRefund($ePayment));
				$this->assertEquals($hasVat ? 100.0 : 120.0, $this->sumFromClass($fec, '70'), $label.' : l\'avoir diminue les ventes');
				$this->assertEquals(0.0, $this->sumFromClass($fec, self::ACCOUNT_CHOSEN), $label.' : au seul compte 70');
				$this->assertSaleVatRule($this->importRefund($eSaleCredit, $ePayment), $hasVat, $label.', remboursement');

				return;

			}

			$this->import();

			$this->assertReversed($eSale, $eSaleCredit, $hasVat ? 100.0 : 120.0, self::ACCOUNT_CHOSEN, $label);
			$this->assertSaleVatRule((string)\selling\SaleLib::getById($eSale['id'])['accountingHash'], $hasVat, $label.', vente');
			$this->assertSaleVatRule((string)\selling\SaleLib::getById($eSaleCredit['id'])['accountingHash'], $hasVat, $label.', avoir');

		});

	}

	/** Une comptabilité tenue en trésorerie n'écrit l'avoir qu'à son remboursement, avec TVA et sans. */
	public function testCashRefund(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->openAccounts();

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			// Le livre des recettes, tenu lui aussi à l'encaissement, est joué par `testEachRegime()`
			if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
				return;
			}

			$label = $hasVat ? 'TVA' : 'sans TVA';

			$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat, \financialYear\FinancialYear::CASH);

			$eSaleCredit = $this->createCreditNote($this->createSaleWithAccount($hasVat ? 20.0 : 0.0, self::ACCOUNT_CHOSEN));
			$ePayment = $this->createRefund($eSaleCredit);

			$fec = $this->aggregateFec($this->generateRefund($ePayment));

			$this->assertEquals($hasVat ? 100.0 : 120.0, $this->sumFromClass($fec, self::ACCOUNT_CHOSEN), $label.' : le remboursement est au débit du compte de la vente');
			$this->assertEquals($hasVat ? 20.0 : 0.0, $this->sumFromClass($fec, '445'), $label.' : la taxe');
			$this->assertEquals(0.0, $this->sumFromClass($fec, self::ACCOUNT_PRODUCT), $label.' : rien au compte du produit');
			$this->assertSaleVatRule($this->importRefund($eSaleCredit, $ePayment), $hasVat, $label.', remboursement');

		});

	}

	/** Une somme due à un tiers, à taux nul, n'est pas reprise sur une vente. */
	public function testThirdPartyAccount(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->openAccounts();
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		$eSale = $this->createSaleWithAccount(0.0, self::ACCOUNT_THIRD_PARTY);
		$eSaleCredit = $this->createCreditNote($eSale);

		$this->import();

		$this->assertReversed($eSale, $eSaleCredit, 120.0, self::ACCOUNT_THIRD_PARTY, '467');

	}

	/**
	 * Le plan de l'exercice n'a plus le compte de la vente : l'avoir se crée, et l'import l'écarte pour compte manquant,
	 * sans l'écrire au compte du produit.
	 */
	public function testAccountMissingFromPlan(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->openAccounts();
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		$this->assertTrue(\account\AccountLib::askByClass(self::ACCOUNT_MISSING, $this->getFinancialYear())->empty(), 'témoin : le plan n\'a pas le compte');

		$eSaleCredit = $this->createCreditNote($this->createSaleWithAccount(20.0, self::ACCOUNT_MISSING));
		$eSaleOther = $this->createSaleWithAccount(20.0, self::ACCOUNT_PRODUCT);

		$this->assertEquals([self::ACCOUNT_MISSING], $this->getAccountNumbers($eSaleCredit), 'l\'avoir se crée au compte de la vente');

		$labels = array_column($this->generateSale($this->getSaleForFec($eSaleCredit['id'])), FecLib::FEC_COLUMN_ACCOUNT_LABEL);
		$this->assertTrue(in_array('', array_map(strval(...), $labels), TRUE), 'une ligne attend son compte : '.json_encode($labels));

		$this->import();

		$this->assertDiffer(NULL, \selling\SaleLib::getById($eSaleOther['id'])['accountingHash'], 'témoin : l\'import écrit une vente du même mois');
		$this->assertEquals(NULL, \selling\SaleLib::getById($eSaleCredit['id'])['accountingHash'], 'l\'import écarte l\'avoir');

	}

	/** En comptabilité, le formulaire d'une vente lit un compte posté : celui d'un avoir ne le lit pas, produit changé compris. */
	public function testPostedAccountIsIgnored(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->openAccounts();
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		$eSale = $this->createSaleWithAccount(20.0, self::ACCOUNT_CHOSEN);
		$eSaleCredit = $this->createCreditNote($eSale, ['product' => $this->createProduct('Autre produit du décor')['id'], 'accountNumber' => self::ACCOUNT_PRODUCT]);

		$this->assertEquals(NULL, \selling\Item::model()->whereSale($eSaleCredit)->getValue('accountNumber'), 'ni le compte posté, ni celui de l\'ancien produit');

	}

	/** Les écritures de l'avoir sont celles de la vente, au sens opposé, avec `$amount` au compte `$class`. */
	private function assertReversed(\selling\Sale $eSale, \selling\Sale $eSaleCredit, float $amount, string $class, string $label): void {

		$saleHash = \selling\SaleLib::getById($eSale['id'])['accountingHash'];
		$creditHash = \selling\SaleLib::getById($eSaleCredit['id'])['accountingHash'];

		if($this->assertTrue($saleHash !== NULL and $creditHash !== NULL, $label.' : la vente et l\'avoir sont importés') === FALSE) {
			return;
		}

		$sale = $this->aggregateOperations($saleHash);
		$credit = $this->aggregateOperations($creditHash);

		ksort($sale);
		ksort($credit);

		$this->assertEquals($amount, $this->sumFromClass($credit, $class), $label.' : le compte de la vente est débité');
		$this->assertEquals(-$amount, $this->sumFromClass($sale, $class), $label.' : il avait été crédité par la vente');
		$this->assertEquals(array_map(fn(float $value) => -$value, $sale), $credit, $label.' : l\'avoir solde la vente compte par compte');

	}

	private function openAccounts(): void {

		$this->openAccount(self::ACCOUNT_PRODUCT, 'Ventes du produit du décor');
		$this->openAccount(self::ACCOUNT_CHOSEN, 'Ventes au compte choisi du décor');
		$this->openAccount(self::ACCOUNT_THIRD_PARTY, 'Autres comptes débiteurs ou créditeurs');

	}

	/** 120 € d'un produit qui a son propre compte, l'article portant `$accountNumber`. */
	private function createSaleWithAccount(float $vatRate, string $accountNumber): \selling\Sale {

		$eProduct = $this->createProduct('Produit du décor '.uniqid());
		$eProduct['privateAccountNumber'] = self::ACCOUNT_PRODUCT;
		$eProduct['proAccountNumber'] = self::ACCOUNT_PRODUCT;
		\product\ProductLib::update($eProduct, ['privateAccountNumber', 'proAccountNumber']);

		$eSale = $this->createSaleWithItems([[120.0, $vatRate, \product\ProductLib::getById($eProduct['id'])]], withPayment: FALSE);

		// Sans build() : une vente d'un mois échu, seul importé, que le formulaire daterait du jour
		$deliveredAt = $this->getFinancialYear()['startDate'];
		\selling\Sale::model()->update($eSale, ['deliveredAt' => $deliveredAt]);

		foreach(\selling\ItemLib::getBySale($eSale) as $eItem) {
			// Sans build(), fermé au livre des recettes : l'article tient son compte d'un exercice en comptabilité
			\selling\Item::model()->update($eItem, ['accountNumber' => $accountNumber, 'deliveredAt' => $deliveredAt]);
		}

		return \selling\SaleLib::getById($eSale['id']);

	}

	/** L'avoir de toute la vente, comme le panneau le poste, sans compte, `$inputItem` changeant ce que l'article envoie. */
	private function createCreditNote(\selling\Sale $eSale, array $inputItem = []): \selling\Sale {

		$eItem = \selling\ItemLib::getBySaleForCreditNote($eSale)->first();

		$input = [
			'deliveredAt' => $eSale['deliveredAt'],
			'preparationStatus' => \selling\Sale::DELIVERED,
		];

		foreach($inputItem + [
			'product' => $eItem['product']['id'],
			'organic' => \product\Product::NO,
			'qualities' => [],
			'name' => $eItem['name'],
			'packaging' => '',
			'locked' => \selling\Item::PRICE,
			'unit' => '',
			'unitPrice' => $eItem['unitPrice'],
			'unitPriceDiscount' => '',
			'number' => 1.0,
			'price' => '',
			'vatRate' => $eItem['vatRate'],
		] as $property => $value) {
			$input[$property][$eItem['id']] = $value;
		}

		$fw = new \FailWatch();

		$eSaleCredit = \selling\SaleLib::buildCreditNote($eSale, $input);
		\selling\SaleLib::creditNote($eSaleCredit);

		$this->assertTrue($fw->ok(), 'l\'avoir s\'écrit : '.json_encode($fw->get()));

		return \selling\SaleLib::getById($eSaleCredit['id']);

	}

	private function getAccountNumbers(\selling\Sale $eSale): array {

		return \selling\Item::model()
			->whereSale($eSale)
			->getColumn('accountNumber');

	}

	private function createRefund(\selling\Sale $eSaleCredit): \payment\Payment {

		return $this->createPayment($eSaleCredit, $eSaleCredit['priceIncludingVat'], $this->getMethodTransfer());

	}

	/** L'empreinte de la pièce du remboursement, importé une fois rapproché du virement qui le porte. */
	private function importRefund(\selling\Sale $eSaleCredit, \payment\Payment $ePayment): string {

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -120.00, 'Remboursement de l\'avoir du décor'),
			'source' => \bank\Reconciliation::SALE,
			'payment' => \payment\Payment::model()->select(\payment\Payment::getSelection() + ['sale' => \selling\Sale::getSelection()])->whereId($ePayment['id'])->get(),
			'sale' => \selling\SaleLib::getById($eSaleCredit['id']),
			'amount' => -120.00,
		]));

		$this->import(\Clock::date());

		return (string)\payment\PaymentLib::getById($ePayment['id'])['accountingHash'];

	}

	/** Les lignes FEC du remboursement de l'avoir. */
	private function generateRefund(\payment\Payment $ePayment): array {

		$cPayment = \payment\Payment::model()
			->select(ResumeLib::getPaymentSelection())
			->whereId($ePayment['id'])
			->getCollection();

		[$fec, ] = new FecPaymentLib($this->getAccounts(), $cPayment)->generate();

		return $fec;

	}

	/** L'import du mois de ce jour, le premier de l'exercice par défaut, où le décor date ses ventes. */
	private function import(string $date = ''): void {

		$this->setAdminOnline();

		ImportLib::do($this->getStructureAccounting(), 'sale', substr(($date !== '') ? $date : $this->getFinancialYear()['startDate'], 0, 7).'-01', $this->getRegister(), \invoicing\Invoicing::OUT);

	}

}
?>
