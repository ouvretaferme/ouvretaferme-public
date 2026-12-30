<?php
namespace design;

/**
 * La note s'écrit par `\main\DesignUi::getRating()`. Le chiffre ne s'y écrit qu'une fois, quels que soient
 * `$large` et `$withValue`, et `$withValue` n'ajoute jamais le nombre d'avis.
 *
 * Aucune écriture en base : tout se lit dans le balisage rendu.
 *
 * Lancement : dev/test package=design file=Rating
 */
class RatingTest extends \Test {

	public function testWithValue(): void {

		$withValue = \main\DesignUi::getRating(4.2, withValue: TRUE);
		$this->assertEquals(1, substr_count($withValue, '4,2'), 'le chiffre s\'écrit une fois');
		$this->assertTrue(str_contains($withValue, '<b>4,2</b>'), 'en gras, en taille normale');
		$this->assertTrue(strpos($withValue, 'util-rating-stars') < strpos($withValue, '<b>4,2</b>'), 'après les étoiles');
		$this->assertFalse(str_contains($withValue, 'avis'), 'sans le nombre d\'avis');

		$large = \main\DesignUi::getRating(4.2, large: TRUE, withValue: TRUE);
		$this->assertEquals(1, substr_count($large, '4,2'), 'avec large, le chiffre ne s\'écrit qu\'une fois');
		$this->assertFalse(str_contains($large, '<b>4,2</b>'), 'en grand, pas en gras');

		$this->assertFalse(str_contains(\main\DesignUi::getRating(4.2), '4,2'), 'sans withValue ni nombre d\'avis, rien que les étoiles');
		$this->assertEquals(1, substr_count(\main\DesignUi::getRating(4.2, 12), '<b>4,2</b>'), 'avec le nombre d\'avis, le rendu ne change pas');

	}

}
?>
