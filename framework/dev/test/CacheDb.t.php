<?php
namespace dev;


/**
 * Le cache en base, dans une transaction annulée
 *
 * La table du cache est partagée par toutes les sessions de la dev : chaque méthode s'y joue dans une transaction
 * annulée à sa fin, et flush() n'efface donc rien des autres.
 */
class CacheDbTest extends CacheTest {

	public function init() {
		$this->cache = \Cache::db();
	}

	public function setUp() {
		\util\Cache::model()->beginTransaction();
	}

	public function tearDown() {
		\util\Cache::model()->rollBack();
	}

	public function testIncrement() {
	}

	public function testDecrement() {
	}

	public function testAppend() {
	}

	public function testPrepend() {
	}

}

?>
