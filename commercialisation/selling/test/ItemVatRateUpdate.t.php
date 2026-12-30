<?php
namespace selling;

/**
 * Le taux de TVA d'un article changé seul, comme le fait la liste des articles d'une vente : les totaux de la vente
 * suivent ce taux, que l'article calcule son montant, sa quantité ou son prix unitaire.
 *
 * Lancement : dev/test package=selling file=ItemVatRateUpdate
 */
class ItemVatRateUpdateTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new ItemModel();
	}

	/**
	 * Une vente de deux articles à 5,5 % : 2 x 3,32 €, dont le taux va changer, et 1 x 4,00 €, qui garde le sien.
	 */
	private function createSaleOfTwoItems(string $taxes, string $locked): Item {

		$eSale = $this->createSale(properties: ['taxes' => $taxes, 'preparationStatus' => Sale::CONFIRMED]);
		$this->assertTrue($eSale['hasVat'], 'la vente du décor porte la TVA');

		$eItem = $this->createItem($eSale, $this->getProduct(), number: 2.0, unitPrice: 3.32)->first();
		$this->createItem($eSale, $this->getProduct(), number: 1.0, unitPrice: 4.0);

		Item::model()->update($eItem, ['locked' => $locked]);

		return ItemLib::getById($eItem['id']);

	}

	private function updateVatRate(Item $eItem, string $vatRate): void {

		$fw = new \FailWatch();

		$properties = new \PropertyList('update');
		$eItem->build(['vatRate'], ['vatRate' => $vatRate], $properties);

		ItemLib::updateUnderLock($eItem, $properties->getBuilt());

		$this->assertTrue($fw->ok(), 'le taux est accepté : '.json_encode($fw->get()));

	}

	/** Les totaux relus en base, la TVA rangée par taux */
	private function getTotals(Item $eItem): array {

		$eSale = Sale::model()
			->select(['vatByRate', 'priceExcludingVat', 'vat', 'priceIncludingVat'])
			->whereId($eItem['sale'])
			->get();

		$vatByRate = [];

		foreach($eSale['vatByRate'] as $rate) {
			$vatByRate[(string)$rate['vatRate']] = $rate['vat'];
		}

		ksort($vatByRate);

		return [$vatByRate, $eSale['priceExcludingVat'], $eSale['vat'], $eSale['priceIncludingVat']];

	}

	public function testVatRateAloneRecalculatesTheSale(): void {

		$cases = [
			// 6,64 / 1,2 = 5,53 et 4,00 / 1,055 = 3,79
			Sale::INCLUDING => [[['5.5' => 0.55], 10.09, 0.55, 10.64], [['5.5' => 0.21, '20' => 1.11], 9.32, 1.32, 10.64]],
			// 6,64 x 0,2 = 1,33 et 4,00 x 0,055 = 0,22
			Sale::EXCLUDING => [[['5.5' => 0.59], 10.64, 0.59, 11.23], [['5.5' => 0.22, '20' => 1.33], 10.64, 1.55, 12.19]],
		];

		foreach($cases as $taxes => [$before, $after]) {

			foreach([Item::PRICE, Item::NUMBER, Item::UNIT_PRICE] as $locked) {

				$eItem = $this->createSaleOfTwoItems($taxes, $locked);
				$this->assertEquals($before, $this->getTotals($eItem), $taxes.'/'.$locked.' : la vente est à 5,5 % avant le geste');

				$this->updateVatRate($eItem, '20');

				$this->assertEquals($after, $this->getTotals($eItem), $taxes.'/'.$locked.' : la vente suit le taux de son article');

				$eItemUpdated = ItemLib::getById($eItem['id']);

				$this->assertEquals(20.0, $eItemUpdated['vatRate'], $taxes.'/'.$locked.' : le taux est écrit');
				$this->assertEquals([2.0, 3.32, 6.64], [$eItemUpdated['number'], $eItemUpdated['unitPrice'], $eItemUpdated['price']], $taxes.'/'.$locked.' : ni la quantité ni les prix ne bougent');
				$this->assertEquals(
					($taxes === Sale::INCLUDING) ? [5.53, 6.64] : [6.64, 7.97],
					[round($eItemUpdated['netPriceExcludingVat'], 2), round($eItemUpdated['netPriceIncludingVat'], 2)],
					$taxes.'/'.$locked.' : les montants nets de l\'article suivent son taux'
				);

			}

		}

	}

}
?>
