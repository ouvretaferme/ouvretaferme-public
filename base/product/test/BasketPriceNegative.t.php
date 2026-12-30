<?php
namespace product;

/**
 * Le prix d'un panier ne descend pas sous zéro, prix remisé compris, et le refus dit pourquoi : sans texte dans
 * `AlertUi`, le champ passe en rouge et rien ne l'explique. Un autre produit garde le droit à un prix négatif.
 *
 * Lancement : dev/test package=product file=BasketPriceNegative
 */
class BasketPriceNegativeTest extends \catalog\CatalogFixtureTest {

	const MESSAGE = "Indiquez un prix de panier positif ou nul.";

	protected function getTransactionModel(): \ModuleModel {
		return new ProductModel();
	}

	/** Les refus d'un envoi des quatre prix, chacun avec le texte que l'écran affiche. */
	private function getPriceRefusals(string $profile, array $prices): array {

		$eProduct = new Product([
			'id' => 1,
			'structure' => $this->eStructure,
			'profile' => $profile,
			'variantOf' => new Product(),
			'variants' => 0
		]);

		$fw = new \FailWatch();

		$eProduct->build(array_merge(['private', 'pro'], array_keys($prices)), ['private' => '1', 'pro' => '1'] + $prices, new \PropertyList('update'));

		return array_column($fw->format(), 1, 0);

	}

	public function testEachNegativePriceSaysWhy(): void {

		foreach(['private', 'pro'] as $channel) {

			$this->assertEquals(
				['Product::'.$channel.'Price.negative' => self::MESSAGE],
				$this->getPriceRefusals(Product::BASKET, [$channel.'Price' => '-5']),
				'le prix '.$channel
			);

			$this->assertEquals(
				['Product::'.$channel.'PriceDiscount.negative' => self::MESSAGE],
				$this->getPriceRefusals(Product::BASKET, [$channel.'Price' => '10', $channel.'PriceDiscount' => '-5']),
				'le prix remisé '.$channel
			);

		}

	}

	public function testZeroIsAccepted(): void {

		$this->assertEquals([], $this->getPriceRefusals(Product::BASKET, ['privatePrice' => '0', 'proPrice' => '0']), 'un panier offert');
		$this->assertEquals([], $this->getPriceRefusals(Product::BASKET, ['privatePrice' => '10', 'privatePriceDiscount' => '0']), 'un panier offert par une remise');

	}

	public function testAnotherProductMayBeNegative(): void {

		$this->assertEquals([], $this->getPriceRefusals(Product::OTHER, ['privatePrice' => '-5', 'proPrice' => '-5']), 'une consigne rendue');

	}

}
?>
