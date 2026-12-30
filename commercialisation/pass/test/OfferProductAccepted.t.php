<?php
namespace pass;

/**
 * Les produits qui peuvent entrer dans une offre se choisissent par deux chemins : la requête du contenu
 * (`OfferLib::getProductIds()`), et l'élément déjà lu, pour « Créer un abonnement » (`Offer::acceptProduct()`). Les deux
 * rendent les mêmes, sur un décor qui porte un produit par raison de refus, et jugent les mêmes colonnes : une condition
 * ajoutée d'un seul côté rougit, même sans produit pour elle dans le décor.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=pass file=OfferProductAccepted
 */
class OfferProductAcceptedTest extends PassFixtureTest {

	// Ce qui décide qu'un produit de la structure entre dans une offre
	const COLUMNS = [
		'status' => \product\Product::ACTIVE,
		'variants' => 0,
		'profile' => \product\Product::PLANT,
		'private' => TRUE,
		'privatePrice' => 3.0,
	];

	public function testBothRulesAgree(): void {

		$create = function(string $name, array $values = []): int {

			$eProduct = $this->createProduct($name);

			// Sans ProductLib, qui refuserait certains de ces états : seul compte celui que la base porte
			if($values !== []) {
				\product\Product::model()->update($eProduct, $values);
			}

			return $eProduct['id'];

		};

		$eProductVariant = $this->createProduct('Produit à variantes');

		$accepted = [
			'vendu aux particuliers à un prix' => $create('Carottes'),
			'offert' => $create('Persil', ['privatePrice' => 0.0]),
			'non vendu aux pros' => $create('Radis', ['pro' => FALSE, 'proPrice' => NULL]),
			'composé' => $create('Colis', ['profile' => \product\Product::COMPOSITION]),
			'panier' => $create('Panier', ['profile' => \product\Product::BASKET]),
			'variante' => $eProductVariant['id'],
		];

		$refused = [
			'désactivé' => $create('Navets', ['status' => \product\Product::INACTIVE]),
			'supprimé' => $create('Choux', ['status' => \product\Product::DELETED]),
			'réservé à un usage du produit' => $create('Cotisation', ['status' => \product\Product::SPECIAL]),
			'famille' => \product\VariantLib::enable($eProductVariant, name: 'Œufs')['id'],
			'service' => $create('Taille', ['profile' => \product\Product::SERVICE]),
			'frais de livraison' => $create('Livraison', ['profile' => \product\Product::SHIPPING]),
			'abonnement' => $create('Abonnement', ['profile' => \product\Product::PASS]),
			'non vendu aux particuliers' => $create('Blettes', ['private' => FALSE]),
			'sans prix particulier' => $create('Fenouil', ['privatePrice' => NULL]),
		];

		$cProduct = \product\Product::model()
			->select(\product\Product::getSelectionWithoutPlant())
			->whereStructure($this->eStructure)
			->getCollection(index: 'id');

		foreach($accepted as $case => $id) {
			$this->assertTrue(Offer::acceptProduct($cProduct[$id]), $case.' : entre dans une offre');
		}

		foreach($refused as $case => $id) {
			$this->assertFalse(Offer::acceptProduct($cProduct[$id]), $case.' : n\'y entre pas');
		}

		$idsByElement = $cProduct->find(fn(\product\Product $e) => Offer::acceptProduct($e))->getIds();
		$idsByQuery = OfferLib::getProductIds($this->eStructure);

		sort($idsByElement);
		sort($idsByQuery);

		$this->assertEquals($idsByQuery, $idsByElement, 'la requête et l\'élément rendent les mêmes produits');

	}

	public function testBothRulesReadTheSameColumns(): void {

		$sql = (string)OfferLib::filterProducts(new \product\ProductModel(), $this->eStructure)->select('id')->getSql();
		$where = preg_split('/\bWHERE\b/', $sql, 2)[1] ?? '';

		$read = array_values(array_filter(
			\product\Product::model()->getProperties(),
			fn(string $property) => str_contains($where, '`'.$property.'`')
		));

		$expected = ['structure', ...array_keys(self::COLUMNS)];

		sort($read);
		sort($expected);

		$this->assertEquals($expected, $read, 'la requête : ces colonnes, et la structure. '.$sql);

		// Lire une colonne que l'élément ne porte pas avertit seulement : l'avertissement devient ici un échec qui la nomme
		set_error_handler(fn(int $level, string $message) => throw new \Exception($message));

		try {
			$accepted = Offer::acceptProduct(new \product\Product(self::COLUMNS));
		} catch(\Exception $e) {
			$accepted = $e->getMessage();
		} finally {
			restore_error_handler();
		}

		$this->assertEquals(TRUE, $accepted, 'l\'élément : ces colonnes lui suffisent');

	}

}
?>
