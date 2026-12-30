<?php
namespace selling;

/**
 * Les frais de livraison d'une vente portent le client de la vente, comme ses autres lignes.
 *
 * Relevé par l'audit des données le 2026-12-20 : la ligne des frais naissait sans client
 * (`ItemLib::createShipping()`), et les chiffres par client (`AnalyzeLib::getCustomerMonths()`, qui
 * filtre les lignes sur leur client) laissaient les frais de livraison dehors.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=selling file=ItemShippingCustomer
 */
class ItemShippingCustomerTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new ItemModel();
	}

	private function getShippingItem(Sale $eSale): Item {
		return ItemLib::getBySale(SaleLib::getById($eSale['id']))->find(fn(Item $eItem) => $eItem->isShipping())->first() ?? new Item();
	}

	public function testShippingItemCarriesTheSaleCustomer(): void {

		$eSale = $this->createSale(properties: ['preparationStatus' => Sale::CONFIRMED, 'shipping' => 4.5]);
		$eSale = SaleLib::getById($eSale['id']);

		$eItemShipping = $this->getShippingItem($eSale);

		$this->assertTrue($eItemShipping->notEmpty(), 'la vente porte une ligne de frais de livraison');
		$this->assertTrue($eSale['customer']->notEmpty(), 'la vente a un client');
		$this->assertTrue($eItemShipping['customer']->is($eSale['customer']), 'la ligne de frais porte le client de la vente');

	}

	public function testShippingAddedLaterCarriesTheSaleCustomer(): void {

		$eSale = $this->createSale(properties: ['preparationStatus' => Sale::CONFIRMED]);
		$this->createItem($eSale, $this->getProduct());

		$eSale = SaleLib::getById($eSale['id']);
		$eSale['shipping'] = 6.0;
		SaleLib::update($eSale, ['shipping']);

		$this->assertTrue($this->getShippingItem($eSale)['customer']->is($eSale['customer']), 'les frais posés après coup portent aussi le client de la vente');

	}

}
