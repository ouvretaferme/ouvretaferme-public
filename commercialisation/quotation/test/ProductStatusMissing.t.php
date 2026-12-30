<?php
namespace quotation;

/**
 * L'état d'un produit suivi, posté par l'utilisateur : un état absent est refusé sur son champ, sans erreur PHP.
 *
 * Lancement : dev/test package=quotation file=ProductStatusMissing
 */
class ProductStatusMissingTest extends \Test {

	public function testStatus(): void {

		foreach([[[], TRUE], [['status' => Product::SUGGESTED], TRUE], [['status' => Product::ACCEPTED], FALSE]] as [$input, $refused]) {

			$fw = new \FailWatch();

			// Sans build() du module, qui contrôle aussi l'unité et l'espèce : le cas ne juge que l'état
			$eProduct = new Product(['id' => 1]);
			new \ReflectionMethod(\Element::class, 'build')->invoke($eProduct, ['status'], $input);

			$this->assertEquals($refused, $fw->has('Product::status.check'), 'état posté : '.json_encode($input));

		}

	}

}
?>
