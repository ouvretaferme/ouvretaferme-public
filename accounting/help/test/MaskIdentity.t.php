<?php
namespace help;

/**
 * Ce que le masquage lit de la structure en base (`MaskLib::getValues()`) : son identité du jour et celle que la
 * clôture a figée sur chaque exercice, qu'une pièce ancienne porte encore après un changement de raison sociale, de
 * SIRET ou d'adresse. Les valeurs sont fictives.
 *
 * Lancement : dev/test package=help file=MaskIdentity
 */
class MaskIdentityTest extends \account\AccountingTest {

	const TEXT = 'Zoé Fauchard-Test, SIRET 00000009900015, 12 chemin des Essais, Lieu-dit Testeval, 26999 Décorville';

	public function testTheIdentityOfAClosedFinancialYearIsMasked(): void {

		$this->assertEquals(self::TEXT, $this->mask(), 'sans cette identité, le texte ne porte rien de la structure');

		\financialYear\FinancialYear::model()->update($this->financialYearByYear('2025'), [
			'legalName' => 'Zoé Fauchard-Test',
			'siret' => '00000009900015',
			'legalStreet1' => '12 chemin des Essais',
			'legalStreet2' => 'Lieu-dit Testeval',
			'legalPostcode' => '26999',
			'legalCity' => 'Décorville',
		]);

		$this->assertEquals('[STRUCTURE_1], SIRET [SIREN_1], [ADRESSE_1], [ADRESSE_2], [ADRESSE_3]', $this->mask(), 'l\'identité figée sur un exercice clos');

	}

	public function testTheIdentityOfTheDayIsMasked(): void {

		\structure\Structure::model()->update($this->eStructure, [
			'legalName' => 'Zoé Fauchard-Test',
			'siret' => '00000009900015',
			'legalStreet1' => '12 chemin des Essais',
			'legalStreet2' => 'Lieu-dit Testeval',
			'legalPostcode' => '26999',
			'legalCity' => 'Décorville',
		]);

		$this->assertEquals('[STRUCTURE_1], SIRET [SIREN_1], [ADRESSE_1], [ADRESSE_2], [ADRESSE_3]', $this->mask(), 'l\'identité du jour');

	}

	private function mask(): string {

		$markers = [];

		return MaskLib::mask(self::TEXT, MaskLib::getValues($this->eStructure), $markers);

	}

}
?>
