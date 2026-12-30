<?php
namespace dev;


/**
 * Le cache Redis, sous un préfixe propre au test
 *
 * Le Redis de la dev est partagé par toutes les sessions du poste : verrous, compteurs de limitation, cache des
 * rôles. Le test ne lit et n'écrit que sous son propre préfixe, et ne vide jamais Redis, flush() effaçant les clés
 * de tous les processus.
 */
class CacheRedisTest extends CacheTest {

	public function init() {
		\RedisCache::setPrefix($this->getPrefix());
		$this->cache = \Cache::redis();
	}

	public function finalize() {

		\RedisCache::setPrefix('');

		$client = \Cache::redis()->getClient();
		$keys = $client->keys($this->getPrefix().'*');

		if($keys !== []) {
			$client->del(...$keys);
		}

	}

	public function testAppend() {

	}

	public function testPrepend() {

	}

	/**
	 * Préfixé, flush() refuse de vider Redis plutôt que d'effacer les clés des autres processus.
	 */
	#[\Override]
	public function testFlush() {

		try {
			$this->cache->flush();
			$this->assertFail('flush() a vidé un Redis préfixé');
		} catch(\Exception $e) {
			$this->assertException($e, 'Cache is prefixed, it cannot be flushed');
		}

	}

	private function getPrefix(): string {
		return 'test-cache-redis-'.getmypid().':';
	}

}

?>
