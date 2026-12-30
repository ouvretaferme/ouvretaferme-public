<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * L'ordre des ventes sur la synthèse d'un jour (`selling/item:summary`), ouverte depuis le chiffre du jour ou depuis une
 * sélection de ventes : par nom de client, puis de la plus ancienne vente à la plus récente, et le même dans le tableau
 * « État des ventes » et dans l'onglet « Par vente ».
 *
 * Lancement : dev/test package=selling file=SummaryOrder
 */
class SummaryOrderTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	/** Un jour d'une année que la structure n'a jamais servie : seules les ventes du test s'y trouvent. */
	private const DELIVERED_DAY = '2012-08-25';

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	public function testSalesAreSortedByCustomer(): void {

		$eSaleTen = $this->createSaleNamed($this->getCustomerOther(), 'Panier 10');
		$eSaleTwoFirst = $this->createSaleNamed($this->getCustomerPro(), 'Panier 2');
		$eSaleAccent = $this->createSaleNamed($this->getCustomerInGroup(), 'Épicerie');
		$eSaleTwoSecond = $this->createSaleNamed($this->getCustomerPro(), 'Panier 2');

		$expected = [$eSaleAccent['id'], $eSaleTwoFirst['id'], $eSaleTwoSecond['id'], $eSaleTen['id']];

		foreach([
			'le jour' => ['date' => self::DELIVERED_DAY],
			'une sélection' => ['ids' => [$eSaleTen['id'], $eSaleTwoFirst['id'], $eSaleAccent['id'], $eSaleTwoSecond['id']]],
		] as $label => $input) {

			$thrown = $this->replayPage('selling/item', 'summary', 'GET', $this->getAdmin(), $input + [
				'structure' => (string)$this->eStructure['id'],
			]);

			if($this->assertTrue($thrown instanceof \ViewAction, $label.', la synthèse ne s\'ouvre pas : '.$this->describeThrown($thrown)) === FALSE) {
				return;
			}

			$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

			$this->assertEquals($expected, array_values($data->cSale->getIds()), $label.', le tableau des ventes');
			$this->assertEquals($expected, array_keys($data->ccItemSale->getArrayCopy()), $label.', l\'onglet par vente');

		}

	}

	private function createSaleNamed(Customer $eCustomer, string $name): Sale {

		Customer::model()->update($eCustomer, ['name' => $name]);

		$eSale = $this->createSale($eCustomer, [
			'deliveredAt' => self::DELIVERED_DAY,
			'preparationStatus' => Sale::DELIVERED,
		]);

		$this->createItem($eSale, $this->getProduct(), number: 1.0, unitPrice: 2.0);

		return $eSale;

	}

}
