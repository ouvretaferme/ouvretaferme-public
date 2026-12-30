<?php
namespace shop;

/**
 * Un mode de livraison que des ventes ou des livraisons citent se garde une fois supprimé, avec son nom, que la base n'admet
 * qu'une fois. Le nom reste pris alors qu'aucun mode de la liste ne le porte : le refus dit qu'il est celui d'un mode supprimé.
 *
 * Lancement : dev/test package=shop file=PointNameDeleted
 */
class PointNameDeletedTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new ShopModel();
	}

	public function testTheRefusalTellsWhichPointHasTheName(): void {

		$ePoint = $this->createPoint('Marché du décor');
		$ePointOther = $this->createPoint('Ferme du décor');

		$this->assertEquals(['Point::name.duplicate'], $this->getFails(fn() => $this->createPoint('Marché du décor')), 'un mode de la liste porte le nom');

		// L'état que `PointLib::delete()` pose à un mode qu'une livraison cite
		Point::model()->update($ePoint, ['status' => Point::DELETED]);

		$this->assertEquals(['Point::name.deleted'], $this->getFails(fn() => $this->createPoint('Marché du décor')), 'un mode supprimé porte le nom');

		$ePointOther['name'] = 'Marché du décor';

		$this->assertEquals(['Point::name.deleted'], $this->getFails(fn() => PointLib::update($ePointOther, ['name'])), 'renommer se refuse de même');

		$this->assertEquals([], $this->getFails(fn() => $this->createPoint('Marché du décor bis')), 'un autre nom passe');

	}

	private function createPoint(string $name): Point {

		$ePoint = new Point([
			'structure' => $this->eStructure,
			'type' => Point::PLACE,
			'name' => $name,
			'description' => NULL,
			'place' => 'Saint-Amant-Tallende',
			'address' => NULL,
		]);

		PointLib::create($ePoint);

		return $ePoint;

	}

	private function getFails(\Closure $write): array {

		$fw = new \FailWatch();

		$write();

		return array_column($fw->get(), 1);

	}

}
?>
