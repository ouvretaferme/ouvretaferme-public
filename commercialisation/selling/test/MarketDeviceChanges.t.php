<?php
namespace selling;

/**
 * Les changements d'un marché qu'un écran de la caisse relit (`marketDevice:changes`, `\api\LiveLib`) : chaque geste qui
 * change ce que la caisse montre avance le dernier changement de son marché, et de lui seul. Le signe de vie d'un
 * poste ne l'avance pas, sans quoi deux postes ouverts se relanceraient l'un l'autre à chaque partage. Sans écran qui
 * relit, rien ne s'écrit.
 *
 * La transaction du test est la base de la pile : chaque rappel `afterCommit()` part à l'appel, comme au commit du
 * geste en production.
 *
 * Lancement : dev/test package=selling file=MarketDeviceChanges
 */
class MarketDeviceChangesTest extends MarketDeviceDraftFixtureTest {

	const KEY_THIRD = '3c2d1e0f-9a8b-4c6d-8e4f-5a3b2c1d0e93';

	/** @var Sale[] Les marchés du cas, dont le témoin Redis s'efface en tearDown() */
	protected array $markets = [];

	public function setUp(): void {

		parent::setUp();

		// L'écoute vit dans Redis, hors de la transaction du test : une relecture d'un autre test sur la même structure
		// (le banc d'attaque passe par `marketDevice:changes`) la laisse posée pour getMarketChangesListen() secondes
		\Cache::redis()->delete(\api\LiveLib::getListenKey($this->eStructure['id']));

	}

	public function tearDown(): void {

		\Cache::redis()->delete(\api\LiveLib::getListenKey($this->eStructure['id']));

		foreach($this->markets as $eSaleMarket) {
			\Cache::redis()->delete(\api\LiveLib::getLastKey($this->eStructure['id'], 'market', $eSaleMarket['id']));
		}

		$this->markets = [];

		parent::tearDown();

	}

	protected function openMarket(): Sale {

		$eSaleMarket = parent::openMarket();

		$this->markets[] = $eSaleMarket;

		return $eSaleMarket;

	}

	protected function listen(): void {
		\api\LiveLib::listen($this->eStructure['id'], SellingSetting::getMarketChangesListen());
	}

	protected function getLast(Sale $eSaleMarket): int {
		return \api\LiveLib::getLast($this->eStructure['id'], 'market', $eSaleMarket['id']);
	}

	/** Joue `$gesture` et dit s'il a avancé le dernier changement de `$eSaleMarket` et celui de `$eSaleMarketOther`. */
	protected function assertMoves(string $case, Sale $eSaleMarket, Sale $eSaleMarketOther, \Closure $gesture, bool $moves = TRUE): void {

		$last = $this->getLast($eSaleMarket);
		$lastOther = $this->getLast($eSaleMarketOther);

		$gesture();

		$this->assertEquals($moves, $this->getLast($eSaleMarket) !== $last, $case.($moves ? ' avance' : ' n\'avance pas').' le marché du geste');
		$this->assertEquals($lastOther, $this->getLast($eSaleMarketOther), $case.' n\'avance pas un autre marché');

	}

	protected function readChanges(Sale $eSaleMarket, \user\User $eUser): array {
		return new \ReflectionProperty(\JsonAction::class, 'data')->getValue($this->executePage('changes', ['market' => $eSaleMarket['id']], $eUser, 'GET'));
	}

	public function testNothingWithoutListener(): void {

		$this->setClock('2026-10-30 11:53:00');

		$eSaleMarket = $this->openMarket();
		$eMarketDevice = $this->takeDevice($eSaleMarket, self::KEY);

		$this->share($eMarketDevice, [$this->getDraft($eSaleMarket, 1)]);

		$this->assertEquals(0, \api\WebhookEvent::model()->whereReference($this->eStructure['id'])->whereResource('market')->whereElement($eSaleMarket['id'])->count(), 'sans écran qui relit, aucun changement ne s\'écrit');
		$this->assertEquals(0, $this->getLast($eSaleMarket));

	}

	public function testShareMovesOnlyWhenADraftChanges(): void {

		$this->setClock('2026-10-30 11:53:00');

		$eSaleMarket = $this->openMarket();
		$eSaleMarketOther = $this->openMarket();
		$eMarketDevice = $this->takeDevice($eSaleMarket, self::KEY);

		$this->listen();

		$this->assertMoves('un partage qui change une vente', $eSaleMarket, $eSaleMarketOther, fn() => $this->share($eMarketDevice, [$this->getDraft($eSaleMarket, 1)]));
		$this->assertMoves('un second partage aux mêmes révisions', $eSaleMarket, $eSaleMarketOther, fn() => $this->share($eMarketDevice, [$this->getDraft($eSaleMarket, 1)]), FALSE);
		$this->assertMoves('une révision de plus', $eSaleMarket, $eSaleMarketOther, fn() => $this->share($eMarketDevice, [$this->getDraft($eSaleMarket, 1, 2)]));
		$this->assertMoves('une vente qui quitte la liste', $eSaleMarket, $eSaleMarketOther, fn() => $this->share($eMarketDevice, []));
		$this->assertMoves('un partage vide de plus', $eSaleMarket, $eSaleMarketOther, fn() => $this->share($eMarketDevice, []), FALSE);

	}

	public function testTransferAndPullMove(): void {

		$this->setClock('2026-10-30 11:53:00');

		$eSaleMarket = $this->openMarket();
		$eSaleMarketOther = $this->openMarket();
		$eMarketDevice = $this->takeDevice($eSaleMarket, self::KEY);
		$eMarketDeviceTarget = $this->takeDevice($eSaleMarket, self::KEY_OTHER);

		$this->listen();

		$this->share($eMarketDeviceTarget, []);
		$this->share($eMarketDevice, [$this->getDraft($eSaleMarket, 1), $this->getDraft($eSaleMarket, 2)]);

		$this->assertMoves('un transfert', $eSaleMarket, $eSaleMarketOther, function() use($eMarketDevice, $eMarketDeviceTarget, $eSaleMarket) {

			$fw = new \FailWatch();

			MarketDeviceDraftLib::transfer($eMarketDevice, $eMarketDeviceTarget, $this->getDraft($eSaleMarket, 1));

			$this->assertTrue($fw->ok(), 'le transfert passe : '.json_encode($fw->get()));

		});

		// Le poste qui tient la vente 2 se tait, l'autre la prend
		$this->setClock($this->getSilentTime());
		$this->share($eMarketDeviceTarget, []);

		$id = MarketDeviceDraft::model()
			->whereMarketDevice($eMarketDevice)
			->whereDraft(2)
			->getValue('id');

		$this->assertMoves('une reprise', $eSaleMarket, $eSaleMarketOther, function() use($eMarketDeviceTarget, $id) {

			$fw = new \FailWatch();

			$this->assertTrue(MarketDeviceDraftLib::pull($eMarketDeviceTarget, new MarketDeviceDraft(['id' => $id, 'revision' => 1]))->notEmpty(), 'la reprise rend la vente');
			$this->assertTrue($fw->ok(), 'la reprise passe : '.json_encode($fw->get()));

		});

	}

	public function testSalesAndDevicesMove(): void {

		$this->setClock('2026-10-30 11:53:00');

		$eSaleMarket = $this->openMarket();
		$eSaleMarketOther = $this->openMarket();

		$this->listen();

		$eMarketDevice = NULL;

		$this->assertMoves('un poste pris', $eSaleMarket, $eSaleMarketOther, function() use($eSaleMarket, &$eMarketDevice) {
			$eMarketDevice = $this->takeDevice($eSaleMarket, self::KEY);
		});

		$eSale = NULL;

		$this->assertMoves('une vente payée', $eSaleMarket, $eSaleMarketOther, function() use($eSaleMarket, &$eSale) {
			$eSale = $this->createSaleFromDevice($eSaleMarket, self::KEY);
		});

		$this->assertMoves('une vente annulée', $eSaleMarket, $eSaleMarketOther, function() use($eSale) {

			$eSale = SaleLib::getById($eSale['id']);
			$eSale['preparationStatus'] = Sale::CANCELED;

			SaleLib::update($eSale, ['preparationStatus']);

		});

		$this->assertMoves('un poste rendu', $eSaleMarket, $eSaleMarketOther, fn() => $this->returnService($eMarketDevice, 1));

		$eMarketDeviceLost = $this->takeDevice($eSaleMarket, self::KEY_THIRD);

		$this->assertMoves('la clôture du marché', $eSaleMarket, $eSaleMarketOther, function() use($eSaleMarket, $eMarketDeviceLost) {

			$fw = new \FailWatch();

			MarketLib::close(SaleLib::getById($eSaleMarket['id']), [$eMarketDeviceLost['id']]);

			$this->assertTrue($fw->ok(), 'le marché se clôture : '.json_encode($fw->get()));

		});

		$this->assertMoves('un poste déclaré perdu', $eSaleMarket, $eSaleMarketOther, function() use($eMarketDeviceLost) {

			$fw = new \FailWatch();

			MarketDeviceLib::declareLost(new MarketDevice(['id' => $eMarketDeviceLost['id'], 'structure' => $this->eStructure]), $this->getAdmin());

			$this->assertTrue($fw->ok(), 'le poste est déclaré perdu : '.json_encode($fw->get()));

		});

	}

	public function testRoute(): void {

		$eSaleMarket = $this->openMarket();

		$data = $this->readChanges($eSaleMarket, $this->getUser());

		$this->assertEquals(['denied' => TRUE], $data, 'un compte hors de la structure est refusé, sans rien dire du marché');
		$this->assertFalse(\Cache::redis()->exists(\api\LiveLib::getListenKey($this->eStructure['id'])), 'et ne fait rien écrire');

		$data = $this->readChanges($eSaleMarket, $this->getAdmin());

		$this->assertEquals([
			'last' => 0,
			'delay' => SellingSetting::MARKET_CHANGES_DELAY,
			'steps' => SellingSetting::MARKET_CHANGES_STEPS,
			'silence' => SellingSetting::MARKET_DEVICE_SILENCE,
		], $data, 'le dernier changement d\'un marché sans geste, et les paliers des relectures');

		$ttl = \Cache::redis()->getClient()->ttl(\api\LiveLib::getListenKey($this->eStructure['id']));

		$this->assertTrue($ttl > 0 and $ttl <= SellingSetting::getMarketChangesListen(), 'la relecture fait écrire les changements de la structure, pour un temps : '.$ttl);

		// L'intervalle le plus long qu'un écran prenne, échecs compris (getChangesDelay(), marketDeviceShare.js)
		$longest = max(array_merge(array_column(SellingSetting::MARKET_CHANGES_STEPS, 1), [SellingSetting::MARKET_CHANGES_DELAY]));

		$this->assertTrue(SellingSetting::getMarketChangesListen() > $longest, 'l\'écoute dure plus que l\'intervalle le plus long des relectures : un changement entre deux relectures espacées s\'écrit');

		$this->takeDevice($eSaleMarket, self::KEY);

		$this->assertTrue($this->readChanges($eSaleMarket, $this->getAdmin())['last'] > 0, 'le poste pris avance le marché que la route rend');

	}

}
?>
