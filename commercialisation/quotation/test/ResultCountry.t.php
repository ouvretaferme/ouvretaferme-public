<?php
namespace quotation;

/**
 * Les zones de l'écran des résultats se déduisent du pays de la structure, lu en base.
 *
 * La page reçoit sa structure de `StructureLib::getById()`, dont la sélection ne porte que l'identifiant du pays :
 * un pays lu sur cet élément retomberait sur le défaut français, et une structure belge verrait les prix de France.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=quotation file=ResultCountry
 */
class ResultCountryTest extends \dev\TransactionTest {

	const STRUCTURE = \structure\FixtureLib::F1;

	protected function getTransactionModel(): \ModuleModel {
		return \structure\Structure::model();
	}

	public function testBelgianStructureReadsBelgianPrices(): void {

		$this->moveTo('BE', '4000');

		$eStructure = \structure\StructureLib::getById(self::STRUCTURE);

		$this->assertEquals(['country' => 'BE', 'region' => NULL], ResultLib::getStructureAreas($eStructure), 'une structure belge lit les prix de Belgique, sans région');

	}

	public function testFrenchStructureReadsFrenchPrices(): void {

		$this->moveTo('FR', '63450');

		$eStructure = \structure\StructureLib::getById(self::STRUCTURE);

		$this->assertEquals(['country' => 'FR', 'region' => 'AUV'], ResultLib::getStructureAreas($eStructure), 'témoin : une structure du Puy-de-Dôme lit les prix de France et d\'Auvergne');

	}

	private function moveTo(string $code, string $postcode): void {

		$eCountry = \user\Country::model()
			->select(['id'])
			->whereCode($code)
			->get();

		// Sans build() : le test veut exactement ce pays et ce code postal, que le décor pose sans passer par un formulaire
		\structure\Structure::model()->update(new \structure\Structure(['id' => self::STRUCTURE]), [
			'legalCountry' => $eCountry,
			'legalPostcode' => $postcode,
		]);

	}

}
