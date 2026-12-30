<?php
namespace planning;

/**
 * Une saisie de récolte dont le stock est refusé n'écrit pas la récolte.
 *
 * `series/task:doUpdateHarvestCollection` écrivait la quantité, puis jugeait le produit choisi pour le stock : un
 * produit sans stock suivi rendait le refus `Task::stock.check` après coup, la récolte restait écrite et la même
 * saisie reprise sans stock la comptait deux fois.
 *
 * Lancement : dev/test package=planning file=HarvestStockRefused
 */
class HarvestStockRefusedTest extends HarvestFixtureTest {

	public function testRefusedStockWritesNothing(): void {

		$eTask = $this->createTask($this->getCultivation(), ACTION_RECOLTE, \series\Task::TODO, \Clock::week());

		// Un produit sans stock suivi : `Product::acceptStock()` le refuse
		$eProduct = $this->createProduct('Produit sans stock', $this->getUnit('kg'));

		$action = $this->executePage('series/task:doUpdateHarvestCollection', [
			'structure' => $this->eStructure['id'],
			'ids' => [$eTask['id']],
			'harvestDate' => \Clock::date(),
			'harvestMore' => '2.5',
			'harvestUnit' => \series\Task::KG,
			'stock' => $eProduct['id'],
		], 'POST');

		$this->assertTrue(in_array('Task::stock.check', $this->getFails($action)), 'le stock refusé ne lève pas son refus : '.implode(', ', $this->getFails($action)));

		$harvest = \series\TaskLib::getById($eTask['id'])['harvest'];

		$this->assertTrue($harvest === NULL or (float)$harvest === 0.0, 'la récolte est écrite malgré le refus du stock : '.var_export($harvest, TRUE));

	}

	/**
	 * La récolte et le mouvement de stock s'enregistrent ensemble : un solde que la colonne ne peut pas porter se refuse
	 * une fois la récolte écrite, et n'en laisse pas la moitié. La même saisie reprise compterait la récolte deux fois.
	 */
	public function testFailedStockValidatesNothing(): void {

		$eTask = $this->createTask($this->getCultivation(), ACTION_RECOLTE, \series\Task::TODO, \Clock::week());
		$eProduct = $this->createProduct('Produit au stock plein', $this->getUnit('kg'), 999999.0);

		$action = $this->executePage('series/task:doUpdateHarvestCollection', [
			'structure' => $this->eStructure['id'],
			'ids' => [$eTask['id']],
			'harvestDate' => \Clock::date(),
			'harvestMore' => '2.5',
			'harvestUnit' => \series\Task::KG,
			'stock' => $eProduct['id'],
		], 'POST');

		$this->assertEquals(['Stock::balance.max'], $this->getFails($action), 'le stock plein ne refuse pas la récolte');
		$this->assertEquals(NULL, \series\TaskLib::getById($eTask['id'])['harvest'], 'la récolte est validée sans son stock');
		$this->assertEquals(0, \series\Harvest::model()->whereTask($eTask)->count(), 'le journal garde une récolte sans son stock');
		$this->assertEquals(999999.0, \product\Product::model()->whereId($eProduct['id'])->getValue('stock'), 'le stock refusé a bougé');

	}

}
?>
