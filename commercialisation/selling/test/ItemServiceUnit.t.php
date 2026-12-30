<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * L'unité choisie sur une prestation de service ajoutée à une vente sans produit : le formulaire la propose, et la ligne
 * s'enregistre avec elle.
 *
 * Le pendant par l'API, et le service tiré d'un produit, qui prend l'unité de sa fiche, sont dans `ItemReplacedApi`.
 *
 * Lancement : dev/test package=selling file=ItemServiceUnit
 */
class ItemServiceUnitTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new ItemModel();
	}

	/** La page d'ajout et son envoi, rejoués par la personne qui administre la structure du décor. */
	private function replayItem(string $name, string $method, array $input): \Action {

		return $this->replayPage('selling/item', $name, $method, \user\UserLib::getByEmail('decor.f1.admin@example.org'), $input);

	}

	/** Une ligne par article et une colonne par propriété, comme le formulaire les envoie. */
	private function addService(Sale $eSale, string $unit): \Action {

		return $this->replayItem('doCreateCollection', 'POST', ['sale' => $eSale['id']] + array_map(fn(string $value) => [$value], [
			'product' => '',
			'locked' => Item::PRICE,
			'nature' => Item::SERVICE,
			'name' => 'Taille de haie',
			'unit' => $unit,
			'unitPrice' => '35',
			'number' => '3',
			'price' => '',
			'vatRate' => '20',
		]));

	}

	private function getItems(Sale $eSale): \Collection {

		return Item::model()
			->select('id', 'nature', 'product', 'unit', 'number', 'unitPrice', 'price')
			->whereSale($eSale)
			->getCollection();

	}

	/** Une unité propre à la structure, une unité commune à toutes, et aucune unité : la ligne garde ce qui a été choisi. */
	public function testChosenUnitIsSaved(): void {

		$eUnitOwn = $this->createUnit('heure du décor');

		foreach(['propre à la structure' => $eUnitOwn, 'commune' => $this->getUnitKg(), 'aucune' => new \product\Unit()] as $case => $eUnit) {

			$eSale = $this->createSale($this->getCustomerOther(), ['preparationStatus' => Sale::DRAFT]);

			$form = $this->replayItem('create', 'GET', ['sale' => $eSale['id'], 'nature' => Item::SERVICE]);
			$cUnit = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($form)->eItem['cUnit'];

			$this->assertTrue($eUnit->empty() or $cUnit->contains(fn(\product\Unit $eUnitProposed) => $eUnitProposed->is($eUnit)), $case.' : témoin, le formulaire propose l\'unité');

			$this->assertEquals(\ReloadAction::class, get_class($this->addService($eSale, $eUnit->empty() ? '' : (string)$eUnit['id'])), $case);

			$cItem = $this->getItems($eSale);

			$this->assertEquals(1, $cItem->count(), $case);

			$eItem = $cItem->first();

			$this->assertEquals([Item::SERVICE, TRUE], [$eItem['nature'], $eItem['product']->empty()], $case.' : témoin, un service sans produit');
			$this->assertEquals([3.0, 35.0, 105.0], [$eItem['number'], $eItem['unitPrice'], $eItem['price']], $case);
			$this->assertEquals($eUnit->empty() ? NULL : $eUnit['id'], $eItem['unit']->empty() ? NULL : $eItem['unit']['id'], $case.' : l\'unité enregistrée est celle choisie');

		}

	}

	/** L'unité d'une autre structure se refuse, et la ligne ne se crée pas. */
	public function testForeignUnitIsRefused(): void {

		$eSale = $this->createSale($this->getCustomerOther(), ['preparationStatus' => Sale::DRAFT]);

		$fw = new \FailWatch();

		$this->addService($eSale, (string)$this->getUnitForeign()['id']);

		$this->assertTrue($fw->has('Item::unit.check'), json_encode($fw->get()));
		$this->assertEquals(0, $this->getItems($eSale)->count());

	}

}
