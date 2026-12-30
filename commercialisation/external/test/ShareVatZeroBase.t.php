<?php
namespace external;

/**
 * La TVA d'un taux ne se répartit pas sur des lignes dont les montants s'annulent : leur somme vaut zéro
 * au centime, mais pas en virgule flottante (10,10 + 10,20 − 20,30 rend −3,6e-15), et le prorata divisait
 * alors par ce reste (`ReadLib::shareVat()`). Le centime de TVA imprimé en trop, que la lecture rencontre sur
 * un arrondi par ligne, devenait des milliards d'euros sur chaque ligne. Sans base, chaque ligne garde la TVA
 * de son taux.
 *
 * Lancement : dev/test package=external file=ShareVatZeroBase
 */
class ShareVatZeroBaseTest extends \Test {

	public function testLinesThatCancelOutKeepTheVatOfTheirRate(): void {

		$lines = [
			['amount' => 10.1, 'rate' => 20.0, 'vat' => NULL],
			['amount' => 10.2, 'rate' => 20.0, 'vat' => NULL],
			['amount' => -20.3, 'rate' => 20.0, 'vat' => NULL],
		];

		$vatRates = [
			['rate' => 20.0, 'base' => NULL, 'vat' => 0.01],
		];

		$lines = ReadLib::shareVat($lines, Document::EXCLUDING, $vatRates);

		$this->assertEquals([2.02, 2.04, -4.06], array_column($lines, 'vat'));

	}

}
