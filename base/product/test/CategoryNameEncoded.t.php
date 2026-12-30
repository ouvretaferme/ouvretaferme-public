<?php
namespace product;

/**
 * Le nom saisi d'une catégorie s'écrit encodé dans les listes de cases qui le proposent.
 *
 * Passée sans fonction de rendu, une collection d'éléments donne à `radios()` et `checkboxes()` le second champ de
 * l'élément, son nom, qu'elles posent tel quel dans la page. Le nom d'une catégorie de produit ou d'intervention se
 * saisit au web comme par l'API : un nom en balisage s'exécutait dans la session de chaque membre qui ouvrait le
 * formulaire d'un produit ou d'une intervention.
 *
 * Le rendu s'éprouve ici parce que l'échappement est un contrat que l'œil ne voit pas : rien n'y touche la base.
 *
 * Lancement : dev/test package=product file=CategoryNameEncoded
 */
class CategoryNameEncodedTest extends \Test {

	private const NAME = '<img src=x onerror=alert(1)>';

	public function testProductCategoryRadio(): void {

		$eProduct = new Product([
			'category' => new Category(),
			'cCategory' => new \Collection([
				1 => new Category(['id' => 1, 'name' => self::NAME]),
			]),
		]);

		$h = new \util\FormUi()->dynamicField($eProduct, 'category');

		$this->assertEquals(0, substr_count($h, self::NAME), 'le nom d\'une catégorie de produit sort en balisage');
		$this->assertEquals(1, substr_count($h, encode(self::NAME)), 'le nom d\'une catégorie de produit sort encodé');

	}

	public function testActionCategoryCheckboxes(): void {

		$eAction = new \work\Action([
			'categories' => [],
			'cCategory' => new \Collection([
				1 => new \work\Category(['id' => 1, 'name' => self::NAME, 'fqn' => NULL]),
			]),
		]);

		$h = new \util\FormUi()->dynamicField($eAction, 'categories');

		$this->assertEquals(0, substr_count($h, self::NAME), 'le nom d\'une catégorie d\'intervention sort en balisage');
		$this->assertTrue(substr_count($h, encode(self::NAME)) >= 1, 'le nom d\'une catégorie d\'intervention sort encodé');

	}

}
?>
