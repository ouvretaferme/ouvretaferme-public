<?php
namespace selling;

/**
 * Un partage défait par un `rollBack()` de l'appelant n'écrit aucun changement : le rappel posé par `\api\LiveLib::emit()`
 * sur le modèle des événements s'oublie avec les ventes en cours, les deux modèles partageant la pile de leur serveur
 * (`ModuleModel::rollBack()`).
 *
 * Lancement : dev/test package=selling file=MarketDeviceChangesRollBack
 */
class MarketDeviceChangesRollBackTest extends MarketDeviceDraftFixtureTest {

	protected Sale $eSaleMarket;

	public function setUp(): void {

		parent::setUp();

		$this->eSaleMarket = new Sale();

	}

	public function tearDown(): void {

		\Cache::redis()->delete(\api\LiveLib::getListenKey($this->eStructure['id']));

		if($this->eSaleMarket->notEmpty()) {
			\Cache::redis()->delete(\api\LiveLib::getLastKey($this->eStructure['id'], 'market', $this->eSaleMarket['id']));
		}

		parent::tearDown();

	}

	public function testRollBackForgetsTheChange(): void {

		$this->setClock('2026-10-30 11:53:00');

		$this->eSaleMarket = $this->openMarket();
		$eMarketDevice = $this->takeDevice($this->eSaleMarket, self::KEY);

		\api\LiveLib::listen($this->eStructure['id'], SellingSetting::getMarketChangesListen());

		MarketDeviceDraft::model()->beginTransaction();

			$this->share($eMarketDevice, [$this->getDraft($this->eSaleMarket, 1)]);

			$this->assertEquals(1, MarketDeviceDraft::model()->whereMarketDevice($eMarketDevice)->count(), 'contrôle du décor : la vente est partagée dans la transaction');

		MarketDeviceDraft::model()->rollBack();

		$this->assertEquals(0, MarketDeviceDraft::model()->whereMarketDevice($eMarketDevice)->count(), 'contrôle du décor : le partage est défait');
		$this->assertEquals(0, \api\WebhookEvent::model()->whereReference($this->eStructure['id'])->whereResource('market')->whereElement($this->eSaleMarket['id'])->count(), 'aucun changement ne s\'écrit');
		$this->assertFalse(\Cache::redis()->exists(\api\LiveLib::getLastKey($this->eStructure['id'], 'market', $this->eSaleMarket['id'])), 'ni son témoin');
		$this->assertEquals(0, array_sum(array_column(\ModuleModel::getTransactionStates(), 'stack')), 'aucune transaction ne reste ouverte');

	}

}
?>
