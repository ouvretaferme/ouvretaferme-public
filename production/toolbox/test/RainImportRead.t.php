<?php
namespace toolbox;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';
require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * L'ouverture du panneau d'import des relevés de pluie (`toolbox/gauge:import`) est une lecture : une adresse ouverte,
 * qu'un lien ou un préchargement suffit à faire charger, ne vide pas le fichier qui attend son import. Même forme que
 * `series\CsvResetTest`.
 *
 * Décor : `SeriesFixtureTest`, un pluviomètre posé sur la ferme dans la transaction de la méthode.
 *
 * Lancement : dev/test package=toolbox file=RainImportRead
 */
class RainImportReadTest extends \series\SeriesFixtureTest {

	use \structure\StructureConnectionFixture;
	use \structure\PageReplayFixture;

	private Gauge $eGauge;

	public function tearDown(): void {

		if(isset($this->eGauge)) {
			RainLib::resetImport($this->eGauge);
		}

		unset($_FILES['csv']);

		parent::tearDown();

	}

	public function testReadKeepsTheFileWaiting(): void {

		$eUserAdmin = \user\TabLib::getByEmails(['decor.f1.admin@example.org'])->first() ?? new \user\User();

		if($this->assertDecorPresent($eUserAdmin->notEmpty(), 'le décor porte le compte decor.f1.admin@example.org') === FALSE) {
			return;
		}

		$this->eGauge = RainTest::place($this->eStructure);

		\Upload::simulate('csv', "date,quantity\n2025-10-03,4.2", 'test.csv');

		$fw = new \FailWatch();
		$this->assertTrue(RainLib::uploadImport($this->eGauge) and $fw->ok(), 'le fichier est lu');
		$this->assertTrue(RainLib::getImport($this->eGauge) !== NULL, 'le fichier attend son import');

		$thrown = $this->replayPage('toolbox/gauge', 'import', 'GET', $eUserAdmin, [
			'structure' => $this->eStructure['id'],
			'id' => $this->eGauge['id'],
		]);

		$this->assertTrue($thrown instanceof \ViewAction, $this->describeThrown($thrown));
		$this->assertTrue(RainLib::getImport($this->eGauge) !== NULL, 'l\'ouverture du panneau en GET a vidé le fichier en attente');

	}

}
?>
