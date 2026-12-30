<?php
namespace toolbox;

/**
 * Le poids d'une unité lu sur les cultures de la saison (`CompositionLib::getCultivatedWeights()`) divise ensuite le
 * stock de l'espèce (`getStockCaps()`). Un « Poids d'une unité » saisi à 0 sur une culture, ou sous le gramme et
 * arrondi à 0, rendait un poids nul, et la proposition des paniers levait `DivisionByZeroError`. Un poids nul ne
 * compte plus : l'espèce garde la médiane des poids qui pèsent, ou n'a pas de poids cultivé.
 *
 * Sans base : les cultures sont passées telles que `getCultivationsWeighed()` les rend.
 *
 * Lancement : dev/test package=toolbox file=CompositionWeightZero
 */
class CompositionWeightZeroTest extends \Test {

	const SEASON = 2026;

	public function testZeroWeightIsNotAWeight(): void {

		$weights = CompositionLib::getCultivatedWeights(new \structure\Structure(['id' => 1]), self::SEASON, [
			['season' => self::SEASON, 'plant' => 1, 'unitWeight' => 0.0, 'bunchWeight' => NULL],
			['season' => self::SEASON, 'plant' => 1, 'unitWeight' => 0.0004, 'bunchWeight' => NULL],
			['season' => self::SEASON, 'plant' => 2, 'unitWeight' => 0.0, 'bunchWeight' => NULL],
			['season' => self::SEASON, 'plant' => 2, 'unitWeight' => 0.4, 'bunchWeight' => NULL],
		]);

		$this->assertFalse(isset($weights[1]), 'une espèce dont les poids sont nuls n\'a pas de poids cultivé');
		$this->assertEquals(0.4, $weights[2]['one'] ?? NULL, 'le poids nul ne tire pas la médiane');

	}

}
?>
