<?php
namespace dev;

/**
 * Le cache Redis d'une méthode de `TransactionTest` : vide au départ hors ce que `fillCache()` y range, ignoré des
 * autres, effacé à la fin.
 *
 * La sonde n'est pas jouée par le lanceur, chaque cas appelle lui-même ses `setUp()` et `tearDown()`.
 *
 * Lancer : dev/test package=dev file=TransactionCache
 */
class TransactionCacheTest extends \Test {

	const KEY = 'transaction-cache-test';

	private string $prefix = '';
	private TransactionCacheProbe $probe;

	public function setUp(): void {

		$this->prefix = \RedisCache::getPrefix();

		parent::setUp();

		// Le cache « commun » de ces cas porte son propre préfixe : celui de la dev n'est jamais écrit
		\RedisCache::setPrefix($this->getShared());

		$this->probe = new TransactionCacheProbe();

	}

	public function tearDown(): void {

		\user\User::model()->closeTestTransaction();

		\RedisCache::setPrefix('');

		$client = \Cache::redis()->getClient();
		$keys = $client->keys($this->getShared().'*');

		if($keys !== []) {
			$client->del(...$keys);
		}

		\RedisCache::setPrefix($this->prefix);

		parent::tearDown();

	}

	public function testAMethodIgnoresTheSharedCache(): void {

		\Cache::redis()->set(self::KEY, 'voisin', 60);

		$this->probe->setUp();
		$this->assertEquals(FALSE, \Cache::redis()->get(self::KEY), 'la valeur rangée par un voisin ne se lit pas');

		\Cache::redis()->set(self::KEY, 'méthode', 60);
		$this->assertEquals('méthode', \Cache::redis()->get(self::KEY), 'témoin : le cache de la méthode garde ce qu\'elle y range');

		$this->probe->tearDown();
		$this->assertEquals('voisin', \Cache::redis()->get(self::KEY), 'le cache commun garde sa valeur');

	}

	public function testAMethodIgnoresThePreviousOne(): void {

		$this->probe->setUp();
		\Cache::redis()->set(self::KEY, 'première', 60);
		$this->probe->tearDown();

		$this->probe->setUp();
		$value = \Cache::redis()->get(self::KEY);
		$this->probe->tearDown();

		$this->assertEquals(FALSE, $value, 'les lignes dont cette valeur venait sont annulées');

	}

	/** Une valeur que le produit ne range pas dans une transaction s'y range avant celle de la méthode, dans son cache à elle. */
	public function testFillCacheReadsBeforeTheTransaction(): void {

		$inTransaction = NULL;

		$this->probe->fill = function() use(&$inTransaction): void {
			$inTransaction = \user\User::model()->inTransaction();
			\Cache::redis()->set(self::KEY, 'préparée', 60);
		};

		$this->probe->setUp();
		$value = \Cache::redis()->get(self::KEY);
		$inTransactionAfter = \user\User::model()->inTransaction();
		$this->probe->tearDown();

		$this->assertEquals('préparée', $value, 'la méthode trouve la valeur dans son cache');
		$this->assertEquals(FALSE, $inTransaction, 'lue avant la transaction de la méthode');
		$this->assertEquals(TRUE, $inTransactionAfter, 'témoin : la méthode, elle, tourne dans sa transaction');
		$this->assertEquals(FALSE, \Cache::redis()->get(self::KEY), 'le cache commun ne la reçoit pas');

	}

	/** Un interblocage avalé fait lever `tearDown()`, et la méthode se rejoue par un second `setUp()`. */
	public function testThePrefixIsGivenBackAfterASecondSetUp(): void {

		$this->probe->fill = fn() => \Cache::redis()->set(self::KEY, 'préparée', 60);

		$this->probe->setUp();
		$first = \RedisCache::getPrefix();

		\user\User::model()->closeTestTransaction();

		$this->probe->setUp();
		$second = \RedisCache::getPrefix();
		$value = \Cache::redis()->get(self::KEY);

		$this->probe->tearDown();

		$this->assertTrue(str_starts_with($first, $this->getShared().'test-'), 'le préfixe de l\'instance reste en tête : '.$first);
		$this->assertTrue(str_starts_with($second, $this->getShared().'test-'), 'et ne se double pas : '.$second);
		$this->assertFalse($first === $second);
		$this->assertEquals('préparée', $value, 'le second cache se remplit lui aussi');
		$this->assertEquals($this->getShared(), \RedisCache::getPrefix());

	}

	public function testTheKeysOfTheProcessAreDeletedAtItsEnd(): void {

		$this->probe->setUp();
		$prefix = \RedisCache::getPrefix();
		\Cache::redis()->set(self::KEY, 'méthode', 60);
		$this->probe->tearDown();

		\Cache::redis()->set(self::KEY, 'voisin', 60);

		$this->assertEquals([TRUE, TRUE], $this->countKeys($prefix), 'témoin : les deux clés sont là');

		new \ReflectionMethod(TransactionTest::class, 'deleteCache')->invoke(NULL);

		$this->assertEquals([FALSE, TRUE], $this->countKeys($prefix), 'celle de la méthode part, celle du voisin reste');

	}

	/** Une passe tuée n'efface rien : celle d'un autre jour le fait, sans toucher à une passe en cours. */
	public function testTheKeysOfAKilledRunAreDeletedTheNextDay(): void {

		$this->probe->setUp();
		$this->probe->tearDown();

		$now = hexdec(substr(uniqid(), 0, 8));

		$old = $this->getShared().$this->getRun($now - 90000);
		$running = $this->getShared().$this->getRun($now - 3600);
		$other = $this->getShared().'test-'.dechex($now - 90000).':';

		\RedisCache::setPrefix('');

		foreach([$old, $running, $other] as $prefix) {
			\Cache::redis()->set($prefix.self::KEY, 'valeur', 60);
		}

		new \ReflectionMethod(TransactionTest::class, 'deleteCache')->invoke(NULL);

		$this->assertFalse(\Cache::redis()->exists($old.self::KEY), 'la clé d\'une passe de la veille part');
		$this->assertTrue(\Cache::redis()->exists($running.self::KEY), 'celle d\'une passe lancée il y a une heure reste');
		$this->assertTrue(\Cache::redis()->exists($other.self::KEY), 'celle qui n\'a pas la forme d\'une passe reste');

	}

	/** Le préfixe de la première méthode d'une passe lancée à cette seconde. */
	private function getRun(int $second): string {
		return 'test-'.dechex($second).substr(uniqid('', TRUE), 8).'-1:';
	}

	/** @return array{0: bool, 1: bool} */
	private function countKeys(string $prefix): array {

		\RedisCache::setPrefix('');

		return [
			\Cache::redis()->exists($prefix.self::KEY),
			\Cache::redis()->exists($this->getShared().self::KEY),
		];

	}

	private function getShared(): string {
		return 'transaction-cache-test-'.getmypid().':';
	}

}

class TransactionCacheProbe extends TransactionTest {

	public ?\Closure $fill = NULL;

	protected function fillCache(): void {

		if($this->fill !== NULL) {
			($this->fill)();
		}

	}

	protected function getTransactionModel(): \ModuleModel {
		return \user\User::model();
	}

}
?>
