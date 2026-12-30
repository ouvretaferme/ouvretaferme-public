<?php
namespace data;

/**
 * Le relevé des lignes d'une structure à supprimer (`CleanTestStructureLib::collect()`) : il suit les rattachements jusqu'au
 * bout, et ne cherche chaque ligne qu'une fois par colonne. Une colonne sans index se lit en parcourant sa table, et la
 * purge du bac à sable joue ce relevé à chaque suppression.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=data file=CleanTestStructure
 */
class CleanTestStructureTest extends \catalog\CatalogFixtureTest {

	// Hors de tout identifiant qu'une base de dev porte : le relevé ne trouve que les produits du test.
	const STRUCTURE_REMOVED = 2000000601;

	protected function getTransactionModel(): \ModuleModel {
		return \structure\Structure::model();
	}

	public function testCascadeSearchesEachRowOnce(): void {

		$this->assertFalse(\structure\Structure::model()->whereId(self::STRUCTURE_REMOVED)->exists(), 'témoin : la structure n\'existe pas');

		$eProduct = $this->createProduct('Souche');
		$eProductCopy = $this->createProduct('Copie', ['duplicateOf' => $eProduct]);
		$eProductCopySecond = $this->createProduct('Copie de la copie', ['duplicateOf' => $eProductCopy]);

		\product\Product::model()->update($eProduct, ['structure' => new \structure\Structure(['id' => self::STRUCTURE_REMOVED])]);

		$database = \structure\Structure::model()->getDatabase();
		$rows = [];
		$passes = 0;

		$queries = \Database::capture(function() use($database, &$rows, &$passes) {
			[$rows, $passes] = CleanTestStructureLib::collect($database, [self::STRUCTURE_REMOVED]);
		});

		$ids = [$eProduct['id'], $eProductCopy['id'], $eProductCopySecond['id']];

		$this->assertEquals($ids, $rows['product'], 'la cascade va jusqu\'à la copie de la copie');
		$this->assertTrue($passes > 2, 'témoin : la copie de la copie demande une passe de plus');

		$searched = [];

		foreach($queries as $query) {
			if(preg_match('/`\.`(\w+)` WHERE `(\w+)` IN \(([0-9, ]+)\)/', $query, $match) === 1) {
				$searched[$match[1].'.'.$match[2]] = array_merge($searched[$match[1].'.'.$match[2]] ?? [], array_map(intval(...), explode(', ', $match[3])));
			}
		}

		$this->assertEquals($ids, $searched['product.duplicateOf'] ?? [], 'chaque produit trouvé est cherché une fois');
		$this->assertEquals([], array_keys(array_filter($searched, fn(array $values) => count($values) !== count(array_unique($values)))), 'aucune colonne ne cherche deux fois la même ligne');

	}

}
?>
