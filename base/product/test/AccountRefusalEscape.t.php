<?php
namespace product;

/**
 * Le numéro de compte saisi sur la fiche d'un produit s'affiche en texte dans le refus qui le cite.
 *
 * `text8` ne borne pas les caractères du compte, et la phrase d'un refus se pose en HTML.
 *
 * Lancement : dev/test package=product file=AccountRefusalEscape
 */
class AccountRefusalEscapeTest extends \catalog\CatalogFixtureTest {

	/** Commence par la classe des comptes de tiers, qui n'admet qu'une TVA à zéro. */
	const ACCOUNT = '4<img src=x onerror=zz(1)>';

	protected function getTransactionModel(): \ModuleModel {
		return new ProductModel();
	}

	public function testAccountNumberIsEscaped(): void {

		foreach(['privateAccountNumber', 'proAccountNumber'] as $property) {

			$eProduct = new Product([
				'structure' => \structure\StructureLib::getById($this->eStructure['id']),
				'vat' => ProductLib::getDefaultVat($this->eStructure)
			]);

			$fw = new \FailWatch();
			$eProduct->build([$property], [$property => self::ACCOUNT]);

			$name = 'Product::'.$property.'.checkVatThirdParty';
			$messages = array_column($fw->format(), 1, 0);

			$this->assertTrue($fw->has($name), $property.' : le compte de tiers est refusé avec une TVA non nulle, '.json_encode($messages));
			$this->assertTrue(str_contains($messages[$name] ?? '', encode(self::ACCOUNT)), $property.' : le compte saisi est cité en texte, '.($messages[$name] ?? ''));
			$this->assertFalse(str_contains($messages[$name] ?? '', '<img'), $property.' : le compte saisi ne devient pas une balise');

		}

	}

}
?>
