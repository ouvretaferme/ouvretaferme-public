<?php
namespace product;

require_once __DIR__.'/../../structure/test/StructureConnectionFixture.php';
require_once __DIR__.'/../../structure/test/PageReplayFixture.php';

/**
 * Le fichier d'import en attente ne s'efface que par une action postée : une adresse ouverte, qu'une image ou un lien
 * d'une autre page peut faire charger au navigateur, le laisse en place.
 *
 * Lancement : dev/test package=product file=CsvReset
 */
class CsvResetTest extends \catalog\CatalogFixtureTest {

	use \structure\StructureConnectionFixture;
	use \structure\PageReplayFixture;

	const EMAIL_ADMIN = 'decor.f1.admin@example.org';

	protected function getTransactionModel(): \ModuleModel {
		return new ProductModel();
	}

	public function tearDown(): void {

		CsvLib::resetProducts($this->eStructure);

		parent::tearDown();

	}

	public function testResetOnlyByPost(): void {

		$eUserAdmin = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(self::EMAIL_ADMIN)
			->get();
		$key = 'import-products-'.$this->eStructure['id'];

		\Cache::redis()->set($key, []);
		$this->assertEquals([], \Cache::redis()->get($key), 'le fichier en attente ne s\'est pas déposé');

		$thrown = $this->replayPage('product/csv', 'importProducts', 'GET', $eUserAdmin, ['id' => $this->eStructure['id'], 'reset' => '']);

		$this->assertTrue($thrown instanceof \ViewAction, get_class($thrown).' : '.$thrown->getMessage());
		$this->assertEquals([], \Cache::redis()->get($key), 'l\'adresse ?reset ouverte en GET a effacé le fichier en attente');

		$thrown = $this->replayPage('product/csv', 'doResetProducts', 'POST', $eUserAdmin, ['id' => $this->eStructure['id']]);

		$this->assertTrue($thrown instanceof \RedirectAction, get_class($thrown).' : '.$thrown->getMessage());
		$this->assertFalse(\Cache::redis()->get($key), 'l\'action postée n\'a pas effacé le fichier en attente');

	}

}
?>
