<?php
namespace util;

/**
 * Le passage du hors taxes au toutes taxes comprises, et le retour, dans AmountUi. Le navigateur s'éprouve à part
 * (`AmountJs.t.php`), contre le même calcul en entiers.
 *
 * 21 € HT à 5,5 % font 1,155 € de TVA, arrondis à 1,16 €, et 22,16 € TTC : c'est ce que rend la vente, et ce que
 * refait le destinataire d'une facture électronique (BR-S-09). Multiplié par 1 + 5,5 / 100, le hors taxes
 * donnait 22,154999… en flottant, arrondis à 22,15 €, et la facture portait 1,15 € de TVA.
 *
 * Dans l'autre sens, 2,01 € TTC à 20 % font 1,675 € HT, arrondis à 1,68 € : divisé par 1,2, le flottant donnait
 * 1,67499… et 1,67 €.
 *
 * Lancement : dev/test package=util file=Amount
 */
class AmountTest extends \Test {

	const array RATES = [20.0, 12.0, 10.0, 8.5, 5.5, 2.1, 1.75, 1.05, 0.9];

	public function testHalfCentRoundsUp(): void {

		$this->assertEquals(22.16, AmountUi::fromExcluding(21.0, 5.5), '21 € HT à 5,5 %');
		$this->assertEquals(1.16, AmountUi::vatFromExcluding(21.0, 5.5), '1,155 € de TVA');

		$this->assertEquals(-22.16, AmountUi::fromExcluding(-21.0, 5.5), 'un avoir, au même centime');
		$this->assertEquals(-1.16, AmountUi::vatFromExcluding(-21.0, 5.5), 'la TVA d\'un avoir');

	}

	/** Le HT s'arrondit d'abord et la TVA est ce qui reste : 0,69 € TTC font 0,575 € HT, donc 0,58 € et 0,11 € de TVA. */
	public function testExcludingRoundsFirst(): void {

		foreach([
			[0.69, 20.0, 0.58, 0.11],
			[2.01, 20.0, 1.68, 0.33],
			[100.05, 20.0, 83.38, 16.67],
			[10.55, 5.5, 10.0, 0.55],
			[12.0, 0.0, 12.0, 0.0],
			[-2.01, 20.0, -1.68, -0.33],
			[10.555, 20.0, 8.8, 1.76],
			[1.005, 20.0, 0.84, 0.17],
		] as [$including, $vatRate, $excluding, $vat]) {

			$this->assertEquals($excluding, AmountUi::fromIncluding($including, $vatRate), 'le HT de '.$including.' € à '.$vatRate.' %');
			$this->assertEquals($vat, AmountUi::vatFromIncluding($including, $vatRate), 'la TVA de '.$including.' € à '.$vatRate.' %');

		}

	}

	/** Le HT au centime, calculé ici en centimes entiers, et la TVA qui le complète, sur tous les montants de 0,01 € à 1 000 €. */
	public function testEveryCentOfIncludingMatchesDecimalArithmetic(): void {

		$failures = [];

		foreach(self::RATES as $vatRate) {

			$divisor = 10000 + (int)round($vatRate * 100);

			for($cents = 1; $cents <= 100000; $cents++) {

				$excludingCents = intdiv(2 * $cents * 10000 + $divisor, 2 * $divisor);

				$including = $cents / 100;

				if(
					AmountUi::fromIncluding($including, $vatRate) !== (float)($excludingCents / 100) or
					AmountUi::vatFromIncluding($including, $vatRate) !== (float)(($cents - $excludingCents) / 100)
				) {
					$failures[] = $including.' € à '.$vatRate.' %';
				}

			}

		}

		$this->assertEquals([], array_slice($failures, 0, 5), count($failures).' montants s\'écartent du calcul décimal');

	}

	/**
	 * Le TTC égale le HT plus la TVA (BR-CO-15), et la TVA le HT multiplié par le taux, arrondi au centime
	 * (BR-S-09), calculé ici en centimes entiers, sur les taux français et belges et tous les montants de 0,01 € à 1 000 €.
	 */
	public function testEveryCentMatchesDecimalArithmetic(): void {

		$failures = [];

		foreach(self::RATES as $vatRate) {

			$basis = (int)round($vatRate * 100);

			for($cents = 1; $cents <= 100000; $cents++) {

				$product = $cents * $basis;
				$vatCents = intdiv($product, 10000) + (($product % 10000 >= 5000) ? 1 : 0);

				$excluding = $cents / 100;

				if(
					(int)round(AmountUi::vatFromExcluding($excluding, $vatRate) * 100) !== $vatCents or
					(int)round(AmountUi::fromExcluding($excluding, $vatRate) * 100) !== $cents + $vatCents
				) {
					$failures[] = $excluding.' € à '.$vatRate.' %';
				}

			}

		}

		$this->assertEquals([], array_slice($failures, 0, 5), count($failures).' montants s\'écartent du calcul décimal');

	}

}
?>
