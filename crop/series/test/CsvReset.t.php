<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';
require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le fichier d'import des cultures en attente ne s'efface que par une action postée, et seulement par qui gère la
 * structure : une adresse ouverte, qu'une image ou un lien d'une autre page peut faire charger au navigateur, le
 * laisse en place, comme une action postée par l'administrateur d'une autre structure.
 *
 * Lancement : dev/test package=series file=CsvReset
 */
class CsvResetTest extends SeriesFixtureTest {

	use \structure\StructureConnectionFixture;
	use \structure\PageReplayFixture;

	public function tearDown(): void {

		CsvLib::reset($this->eStructure);

		parent::tearDown();

	}

	public function testResetOnlyByPost(): void {

		$eUserAdmin = $this->getDecorUser('decor.f1.admin@example.org');

		if($this->assertDecorPresent($eUserAdmin->notEmpty(), 'le décor porte le compte decor.f1.admin@example.org') === FALSE) {
			return;
		}

		$key = 'import-cultivations-'.$this->eStructure['id'];

		\Cache::redis()->set($key, []);
		$this->assertEquals([], \Cache::redis()->get($key), 'le fichier en attente ne s\'est pas déposé');

		$thrown = $this->replayPage('series/csv', 'importCultivations', 'GET', $eUserAdmin, ['id' => $this->eStructure['id'], 'reset' => '']);

		$this->assertTrue($thrown instanceof \ViewAction, get_class($thrown).' : '.$thrown->getMessage());
		$this->assertEquals([], \Cache::redis()->get($key), 'l\'adresse ?reset ouverte en GET a effacé le fichier en attente');

		$thrown = $this->replayPage('series/csv', 'doResetCultivations', 'POST', $eUserAdmin, ['id' => $this->eStructure['id']]);

		$this->assertTrue($thrown instanceof \RedirectAction, get_class($thrown).' : '.$thrown->getMessage());
		$this->assertFalse(\Cache::redis()->get($key), 'l\'action postée n\'a pas effacé le fichier en attente');

	}

	public function testResetRefusedToStranger(): void {

		$eUserStranger = $this->getDecorUser('decor.f2.admin@example.org');

		if($this->assertDecorPresent($eUserStranger->notEmpty(), 'le décor porte le compte decor.f2.admin@example.org') === FALSE) {
			return;
		}

		$key = 'import-cultivations-'.$this->eStructure['id'];

		\Cache::redis()->set($key, []);

		$thrown = $this->replayPage('series/csv', 'doResetCultivations', 'POST', $eUserStranger, ['id' => $this->eStructure['id']]);

		$this->assertFalse($thrown instanceof \RedirectAction, 'l\'administrateur d\'une autre structure a vidé l\'import en attente de F1');
		$this->assertEquals([], \Cache::redis()->get($key), 'le refus a effacé le fichier en attente de F1');

	}

	private function getDecorUser(string $email): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail($email)
			->get();

	}

}
?>
