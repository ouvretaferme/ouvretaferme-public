<?php
namespace selling;

/**
 * La liste des marchés se trie par point de vente (`SaleLib::getMarketsByStructure()`), dans les deux sens : l'en-tête
 * « Point de vente » envoie `name`, que la lecture doit admettre, sans quoi le clic ne change rien.
 *
 * Les marchés naissent dans un ordre qui n'est pas celui des noms.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=selling file=MarketSort
 */
class MarketSortTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	public function testPointOfSaleSortsTheMarkets(): void {

		$ids = [];

		foreach(['zzB', 'zzC', 'zzA'] as $name) {

			$eCustomer = new Customer([
				'structure' => $this->eStructure,
				'type' => Customer::PRIVATE,
				'destination' => Customer::COLLECTIVE,
				'name' => $name,
				'invoiceCountry' => \user\CountryLib::getByCode('FR'),
				'deliveryCountry' => \user\CountryLib::getByCode('FR'),
			]);

			CustomerLib::create($eCustomer);

			$ids[$name] = $this->createMarket(['customer' => $eCustomer])['id'];

		}

		foreach([
			'name' => ['zzA', 'zzB', 'zzC'],
			'name-' => ['zzC', 'zzB', 'zzA'],
		] as $sort => $expected) {

			$cSale = SaleLib::getMarketsByStructure($this->eStructure, 0, 1000, new \Search([], $sort));

			$order = array_values(array_filter($cSale->getIds(), fn(int $id) => in_array($id, $ids, TRUE)));

			$this->assertEquals(array_map(fn(string $name) => $ids[$name], $expected), $order, 'tri '.$sort);

		}

	}

}
