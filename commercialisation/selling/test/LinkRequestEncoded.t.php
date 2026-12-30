<?php
namespace selling;

class LinkRequestEncodedTest extends \Test {

	/**
	 * Les liens qui recopient une adresse reçue la passent par attr() : un guillemet arrivé brut, que seul le navigateur
	 * encodait avant l'envoi, ne ferme pas l'attribut. L'adresse décodée reste celle qui a été reçue.
	 */
	public function testAQuoteInTheRequestStaysInsideTheAttribute(): void {

		$query = '/vente?q="><img src=x onerror=alert(1)>';

		$method = new \ReflectionMethod(\shop\DateUi::class, 'getTargetedLink');
		$h = $method->invoke(NULL, $query);

		$this->assertFalse(str_contains($h, '"><img'), 'date de boutique : le guillemet reste dans l\'attribut');
		$this->assertEquals(2, substr_count($h, encode($query)), 'date de boutique : href et data-ajax portent l\'adresse encodée, entière');

		$eProduct = new \product\Product(['id' => 1, 'variants' => 2]);

		$method = new \ReflectionMethod(AnalyzeUi::class, 'getBestProductVariantsToggle');
		$h = $method->invoke(new AnalyzeUi(), $eProduct, new \product\Unit(), 'famille', $query);

		$this->assertFalse(str_contains($h, '"><img'), 'variantes d\'un produit : le guillemet reste dans data-ajax');
		$this->assertTrue(preg_match('/data-ajax="([^"]*)"/', $h, $match) === 1, 'variantes d\'un produit : data-ajax présent');
		$this->assertTrue(str_starts_with(html_entity_decode($match[1]), $query), 'variantes d\'un produit : l\'adresse décodée est celle reçue');

		$h = \main\OmniboxUi::get(tokens: [['label' => 'Net', 'url' => $query]], clear: $query, folded: TRUE);

		$this->assertFalse(str_contains($h, '"><img'), 'recherche : le guillemet reste dans l\'attribut');
		$this->assertTrue(str_contains($h, attr('href', $query)), 'recherche : un jeton porte l\'adresse encodée, entière');

		$column = '"><img src=x onerror=alert(1)>';

		$method = new \ReflectionMethod(\product\VariantUi::class, 'getListVariantsToggle');
		$h = $method->invoke(NULL, $eProduct, FALSE, $column);

		$this->assertFalse(str_contains($h, '"><img'), 'variantes de la liste des produits : la colonne reste dans data-ajax');
		$this->assertTrue(preg_match('/data-ajax="([^"]*)"/', $h, $match) === 1, 'variantes de la liste des produits : data-ajax présent');
		$this->assertTrue(str_ends_with(html_entity_decode($match[1]), '&column='.$column), 'variantes de la liste des produits : la colonne décodée est inchangée');

	}

}
