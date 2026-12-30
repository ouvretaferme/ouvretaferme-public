<?php
namespace selling;

/**
 * Le numéro de compte saisi sur l'article d'une vente s'affiche en texte dans le refus qui le cite.
 *
 * Même défaut que sur la fiche d'un produit (`product\AccountRefusalEscapeTest`) : la phrase se pose en HTML.
 *
 * Lancement : dev/test package=selling file=ItemAccountRefusalEscape
 */
class ItemAccountRefusalEscapeTest extends \catalog\CatalogFixtureTest {

	/** Commence par la classe des comptes de tiers, qui n'admet qu'une TVA à zéro. */
	const ACCOUNT = '4<img src=x onerror=zz(1)>';

	protected function getTransactionModel(): \ModuleModel {
		return new ItemModel();
	}

	public function testAccountNumberIsEscaped(): void {

		$eStructure = \structure\StructureLib::getById($this->eStructure['id']);

		$eItem = new Item([
			'structure' => $eStructure,
			'sale' => new Sale(['structure' => $eStructure, 'hasVat' => TRUE, 'taxes' => Sale::EXCLUDING]),
			'vatRate' => 20.0,
			'deliveredAt' => \Clock::date()
		]);

		$fw = new \FailWatch();
		$eItem->build(['accountNumber'], ['accountNumber' => self::ACCOUNT]);

		$name = 'Item::accountNumber.checkVatThirdParty';
		$messages = array_column($fw->format(), 1, 0);

		$this->assertTrue($fw->has($name), 'le compte de tiers est refusé avec une TVA non nulle : '.json_encode($messages));
		$this->assertTrue(str_contains($messages[$name] ?? '', encode(self::ACCOUNT)), 'le compte saisi est cité en texte : '.($messages[$name] ?? ''));
		$this->assertFalse(str_contains($messages[$name] ?? '', '<img'), 'le compte saisi ne devient pas une balise');

	}

}
?>
