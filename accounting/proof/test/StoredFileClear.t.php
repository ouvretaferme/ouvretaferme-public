<?php
namespace proof;

/**
 * `StoredFileTest::clear()`, que `tearDown()` appelle même quand `setUp()` s'est arrêté avant `record()` : sans
 * enregistrement, il ne lève pas et laisse le driver des médias en place, sans quoi son erreur s'afficherait à la
 * place de celle de `setUp()`. Après un enregistrement, il rend le driver d'avant.
 *
 * Aucun fichier n'est écrit.
 *
 * Lancement : dev/test package=proof file=StoredFileClear
 */
class StoredFileClearTest extends \Test {

	private \storage\DriverLib $driver;

	public function setUp(): void {
		$this->driver = \media\MediaSetting::$mediaDriver;
	}

	public function tearDown(): void {
		\media\MediaSetting::$mediaDriver = $this->driver;
	}

	public function testClearWithoutRecordKeepsTheDriver(): void {

		$raised = NULL;

		try {
			StoredFileTest::clear();
		} catch(\Throwable $e) {
			$raised = $e->getMessage();
		}

		$this->assertEquals(NULL, $raised, 'rien n\'est levé à la place de l\'erreur de setUp()');
		$this->assertTrue(\media\MediaSetting::$mediaDriver === $this->driver, 'le driver des médias reste celui de l\'application');

	}

	public function testClearAfterRecordRestoresTheDriver(): void {

		StoredFileTest::record();

		$this->assertFalse(\media\MediaSetting::$mediaDriver === $this->driver, 'témoin : l\'enregistrement remplace le driver');

		StoredFileTest::clear();

		$this->assertTrue(\media\MediaSetting::$mediaDriver === $this->driver, 'le driver d\'avant est rendu');

		StoredFileTest::clear();

		$this->assertTrue(\media\MediaSetting::$mediaDriver === $this->driver, 'un second appel ne le change plus');

	}

}
?>
