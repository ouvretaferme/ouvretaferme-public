<?php
namespace toolbox;

/**
 * Un nom ou une unité qui porte une apostrophe ou une esperluette se lit tel qu'il est écrit dans les confirmations de
 * « Modifier les paniers » et de « Recomposer les paniers », que l'attribut échappe et que le navigateur affiche en
 * texte, et dans le choix du produit vendu, que l'écran échappe. Aucun test ne touche la base.
 *
 * Lancement : dev/test package=toolbox file=CompositionText
 */
class CompositionTextTest extends \Test {

	public function testConfirmations(): void {

		$eCompositionFormula = new CompositionFormula([
			'name' => 'Panier d\'été & co',
			'weeksAmended' => [12],
			'summary' => ['weeks' => 3],
			'formulasOther' => ['L\'essentiel'],
		]);

		$this->assertTrue(str_contains(CompositionFormulaUi::getRecomposeLoss($eCompositionFormula) ?? '', '« Panier d\'été & co »'), 'la perte annoncée par « Modifier les paniers »');

		$confirm = CompositionFormulaUi::getReplayConfirm($eCompositionFormula) ?? '';

		$this->assertTrue(str_contains($confirm, '« Panier d\'été & co »'), 'la confirmation de « Recomposer les paniers »');
		$this->assertTrue(str_contains($confirm, '« L\'essentiel » ne bouge pas'), 'et l\'autre taille du plan');

	}

	public function testCandidateUnit(): void {

		$eProduct = new \product\Product([
			'price' => 4.5,
			'unit' => new \product\Unit(['id' => 1, 'singular' => 'plateau d\'œufs', 'short' => 'pl']),
		]);

		$this->assertTrue(str_ends_with(str_replace("\u{00A0}", ' ', CompositionSaleUi::getCandidatePrice($eProduct)), 'plateau d\'œufs'), 'l\'unité du prix : '.CompositionSaleUi::getCandidatePrice($eProduct));

	}

}
?>
