<?php
namespace preaccounting;

/**
 * La copie d'une vente et son avoir naissent sans rien de ce que la comptabilité et les règlements ont posé sur
 * l'original (`\selling\SaleLib::getClone()`) : ni son empreinte d'import, ni sa mise à l'écart, ni sa date de
 * règlement, ni le choix fait sur son trop-perçu.
 *
 * Avant le 2026-12-19, la copie et l'avoir d'une vente importée à l'engagement reprenaient son empreinte : l'import
 * les tenait pour écrits et ne les proposait jamais, et `Sale::isAccounted()` les disait en comptabilité, ce qui leur
 * refusait une facture d'acompte ou une facture commune à plusieurs ventes. Un avoir fait en avril sur une vente de
 * mars importée ne diminuait jamais le produit de mars.
 *
 * L'empreinte ne vient de l'import d'une vente qu'à l'engagement ; ailleurs, la vente la garde d'un exercice tenu
 * à l'engagement avant que la structure passe au livre des recettes, et le décor la pose alors à la main. Les quatre
 * régimes se parcourent donc : partout la copie naît sans empreinte, et à l'engagement elle s'importe sous la sienne.
 *
 * L'assujettissement ne change rien à ces marques. Il se lit sur la copie, qui porte la TVA ou non selon la structure
 * (`\selling\SaleLib::buildDuplicate()`), et sur la règle de TVA de ce qui s'importe.
 *
 * Lancement : dev/test package=preaccounting file=SaleCopyAccountingMarker
 */
class SaleCopyAccountingMarkerTest extends FecFixtureTest {

	private const ITEMS_VAT = [[120.00, 20.0]];
	private const ITEMS_NO_VAT = [[120.00, 0.0]];

	public function testCopiesOfAnImportedSaleEnterOnTheirOwn(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');
			$accrual = ($accountingMode === \financialYear\FinancialYear::ACCOUNTING);

			$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat);

			$eSale = $this->createSaleWithItems($hasVat ? self::ITEMS_VAT : self::ITEMS_NO_VAT, withPayment: FALSE);

			// Sans `build()` : une vente d'un mois échu, que le formulaire daterait du jour
			\selling\Sale::model()->update($eSale, ['deliveredAt' => $this->getFinancialYear()['startDate']]);

			if($accrual) {
				$this->import();
			} else {
				\selling\SaleLib::updateAccountingHash($eSale, \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_IMPORT_SELLING));
			}

			$saleHash = \selling\SaleLib::getById($eSale['id'])['accountingHash'];
			$this->assertDiffer(NULL, $saleHash, $label.' : prémisse, la vente porte une empreinte');

			$eSaleCopy = $this->duplicate($eSale);
			$eSaleCredit = $this->createCreditNote($eSale);

			$this->assertEquals($hasVat, $eSaleCopy['hasVat'], $label.' : la copie porte la TVA ou non selon la structure');
			$this->assertEquals(NULL, $eSaleCopy['accountingHash'], $label.' : la copie naît sans l\'empreinte de l\'original');
			$this->assertEquals(NULL, $eSaleCredit['accountingHash'], $label.' : l\'avoir aussi');
			$this->assertFalse($this->getSaleWithPayments($eSaleCopy)->isAccounted(), $label.' : la copie ne se dit pas en comptabilité');
			$this->assertFalse($this->getSaleWithPayments($eSaleCredit)->isAccounted(), $label.' : l\'avoir non plus');

			if($accrual === FALSE) {
				return;
			}

			$cSaleImport = SaleLib::getForAccrualImport($this->getStructureAccounting(), $this->getFinancialYear()['startDate'], $this->getFinancialYear()['endDate']);
			$this->assertTrue($cSaleImport->offsetExists($eSaleCopy['id']), $label.' : l\'import propose la copie');
			$this->assertTrue($cSaleImport->offsetExists($eSaleCredit['id']), $label.' : et l\'avoir');
			$this->assertFalse($cSaleImport->offsetExists($eSale['id']), $label.' : pas l\'original, déjà écrit');

			$this->import();

			$copyHash = \selling\SaleLib::getById($eSaleCopy['id'])['accountingHash'];
			$creditHash = \selling\SaleLib::getById($eSaleCredit['id'])['accountingHash'];

			$this->assertTrue($copyHash !== NULL and $copyHash !== $saleHash, $label.' : la copie s\'écrit sous sa propre empreinte');
			$this->assertTrue($creditHash !== NULL and $creditHash !== $saleHash and $creditHash !== $copyHash, $label.' : l\'avoir aussi');
			$this->assertEquals($saleHash, \selling\SaleLib::getById($eSale['id'])['accountingHash'], $label.' : l\'original garde la sienne');

			// Une unité de 120 € TTC, à 20 % ou à 0 % : l'avoir reprend 100 € ou 120 € de produit, au débit
			$credit = $this->aggregateOperations($creditHash);
			$this->assertEquals($hasVat ? 100.00 : 120.00, $this->sumFromClass($credit, self::ACCOUNT_SALE), $label.' : l\'avoir diminue le produit');
			$this->assertEquals(-120.00, $this->sumFromClass($credit, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS), $label.' : le client au crédit du TTC');

			foreach(['l\'original' => $saleHash, 'la copie' => $copyHash, 'l\'avoir' => $creditHash] as $name => $hash) {
				$this->assertSaleVatRule((string)$hash, $hasVat, $label.', '.$name);
			}

		});

	}

	/** La mise à l'écart est un geste sur une vente : sa copie et son avoir restent proposés. */
	public function testCopiesOfAnIgnoredSaleAreNotIgnored(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat);

			$eSale = $this->createSaleWithItems($hasVat ? self::ITEMS_VAT : self::ITEMS_NO_VAT, withPayment: FALSE);
			\selling\SaleLib::ignoreAccounting($eSale);

			$this->assertDiffer(NULL, \selling\SaleLib::getById($eSale['id'])['accountingIgnoredAt'], $label.' : prémisse, la vente est écartée');

			$eSaleCopy = $this->duplicate($eSale);

			$this->assertEquals($hasVat, $eSaleCopy['hasVat'], $label.' : la copie porte la TVA ou non selon la structure');
			$this->assertEquals(NULL, $eSaleCopy['accountingIgnoredAt'], $label.' : la copie n\'est pas écartée');
			$this->assertEquals(NULL, $this->createCreditNote($eSale)['accountingIgnoredAt'], $label.' : l\'avoir non plus');

		});

	}

	/**
	 * La date de règlement et le choix du trop-perçu suivent les règlements de la vente, que la copie ne reprend pas :
	 * sans règlement, elle n'est jamais recalculée et garderait ceux de l'original.
	 */
	public function testCopyOfAnOverpaidSaleHasNoPaymentState(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		$eSale = $this->createSaleWithItems(self::ITEMS_VAT, withPayment: FALSE);
		$this->createPayment($eSale, 130.00);

		$eSale = \selling\SaleLib::getById($eSale['id']);

		$fw = new \FailWatch();
		$eSale->build(['overpaidAllocation'], ['overpaidAllocation' => \selling\Sale::REFUND]);
		\payment\OverpaidLib::update($eSale, $eSale['overpaidAllocation']);
		$this->assertTrue($fw->ok(), 'prémisse : le choix du trop-perçu s\'écrit : '.json_encode($fw->get()));

		$eSale = \selling\SaleLib::getById($eSale['id']);
		$this->assertEquals([\selling\Sale::OVERPAID, \selling\Sale::REFUND, 10.00, \Clock::date()], [$eSale['paymentStatus'], $eSale['overpaidAllocation'], (float)$eSale['overpaidAllocationAmount'], $eSale['paidAt']], 'prémisse : 10 € trop perçus, à rendre');

		$eSaleCopy = $this->duplicate($eSale);

		$this->assertEquals([NULL, NULL, NULL, NULL], [$eSaleCopy['paymentStatus'], $eSaleCopy['paidAt'], $eSaleCopy['overpaidAllocation'], $eSaleCopy['overpaidAllocationAmount']], 'la copie n\'a ni règlement, ni date de règlement, ni trop-perçu');
		$this->assertEquals(0.0, \payment\OverpaidLib::getRefundLeft($eSaleCopy), 'rien n\'est à rendre sur la copie');

	}

	private function import(): void {

		$this->setAdminOnline();

		ImportLib::do($this->getStructureAccounting(), 'sale', substr($this->getFinancialYear()['startDate'], 0, 7).'-01', $this->getRegister(), \invoicing\Invoicing::OUT);

	}

	private function getSaleWithPayments(\selling\Sale $eSale): \selling\Sale {

		$eSale['cPayment'] = \payment\PaymentTransactionLib::getAll($eSale);

		return $eSale;

	}

	// La copie que fait le panneau « Dupliquer », datée comme l'original
	private function duplicate(\selling\Sale $eSale): \selling\Sale {

		$eSale = \selling\SaleLib::getById($eSale['id']);
		$eSale['cItem'] = \selling\ItemLib::getBySaleForDuplicate($eSale);

		$fw = new \FailWatch();

		$eSaleCopy = \selling\SaleLib::buildDuplicate($eSale, ['source' => 'sale-direct'] + $this->getInput($eSale));
		\selling\SaleLib::duplicate($eSaleCopy);

		$this->assertTrue($fw->ok(), 'la vente se copie : '.json_encode($fw->get()));

		return $this->setItemsAccount($eSaleCopy);

	}

	// L'avoir d'une unité de l'article de la vente, daté comme elle
	private function createCreditNote(\selling\Sale $eSale): \selling\Sale {

		$eSale = \selling\SaleLib::getById($eSale['id']);
		$eSale['cItem'] = \selling\ItemLib::getBySaleForCreditNote($eSale);

		$fw = new \FailWatch();

		$eSaleCredit = \selling\SaleLib::buildCreditNote($eSale, $this->getInput($eSale));
		\selling\SaleLib::creditNote($eSaleCredit);

		$this->assertTrue($fw->ok(), 'l\'avoir s\'écrit : '.json_encode($fw->get()));

		return $this->setItemsAccount($eSaleCredit);

	}

	// Ce que postent les panneaux de l'avoir et de la copie pour l'article de la vente
	private function getInput(\selling\Sale $eSale): array {

		$eItem = $eSale['cItem']->first();

		$input = [
			'deliveredAt' => $eSale['deliveredAt'],
			'preparationStatus' => \selling\Sale::DELIVERED,
		];

		foreach([
			'product' => '',
			'nature' => $eItem['nature'],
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

		return $input;

	}

	/**
	 * Le compte de vente posé sur les articles de la copie, comme `createItems()` le pose sur ceux de l'original : le
	 * panneau ne le poste pas, et l'import écarte un article sans compte ni produit.
	 */
	private function setItemsAccount(\selling\Sale $eSale): \selling\Sale {

		$eSale = \selling\SaleLib::getById($eSale['id']);

		foreach(\selling\ItemLib::getBySale($eSale) as $eItem) {

			$eItem['sale'] = $eSale;
			$eItem['accountNumber'] = self::ACCOUNT_SALE;

			\selling\ItemLib::update($eItem, ['accountNumber']);

		}

		return \selling\SaleLib::getById($eSale['id']);

	}

}
?>
