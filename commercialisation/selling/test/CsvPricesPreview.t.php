<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * L'aperçu d'un fichier de prix rend comme du texte ce que le fichier porte.
 *
 * Le fichier est gardé pour la structure, pas pour la personne qui le dépose : ses collègues ouvrent le même aperçu.
 *
 * Lancement : dev/test package=selling file=CsvPricesPreview
 */
class CsvPricesPreviewTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new ItemModel();
	}

	public function tearDown(): void {

		CsvLib::resetPrices($this->eStructure);

		parent::tearDown();

	}

	/** Une cible inconnue de chaque type, et une référence inconnue, écrites avec des balises. */
	public function testUnknownTargetsAreText(): void {

		$html = $this->getPreview([
			['REF', 'group', '<b>groupe</b>', '1', ''],
			['REF', 'customer', '<b>client</b>', '1', ''],
			['REF', 'catalog', '<b>catalogue</b>', '1', ''],
			['REF', 'product', '<b>produit</b>', '1', ''],
			['<b>reference</b>', '<b>type</b>', '<b>cible</b>', '1', ''],
		]);

		// Une fois dans la liste des valeurs non reconnues, une fois sur la ligne du fichier
		foreach(['groupe', 'client', 'catalogue'] as $target) {
			$this->assertEquals(2, substr_count($html, '&lt;b&gt;'.$target.'&lt;/b&gt;'), 'la cible « '.$target.' » se lit sur sa ligne et en tête');
		}

		foreach(['produit', 'cible', 'reference'] as $value) {
			$this->assertTrue(str_contains($html, '&lt;b&gt;'.$value.'&lt;/b&gt;'), 'la valeur « '.$value.' » se lit dans l\'aperçu');
		}

		foreach(['groupe', 'client', 'catalogue', 'produit', 'reference', 'type', 'cible'] as $value) {
			$this->assertFalse(str_contains($html, '<b>'.$value), 'la balise de « '.$value.' » n\'est pas rendue');
		}

	}

	/** Un tableur de prix cite souvent le même client à chaque ligne : il ne se lit qu'une fois, connu ou non. */
	public function testACustomerIsReadOnceForAllItsLines(): void {

		$getImport = fn(int $lines): array => array_fill(0, $lines, ['reference' => 'REF', 'type' => 'customer', 'target' => ['INCONNU'], 'price' => 1.0, 'price_discount' => NULL]);

		$countQueries = function(int $lines) use($getImport): int {

			\Cache::redis()->set('import-prices-'.$this->eStructure['id'], $getImport($lines));

			return $this->countQueries(function() use($lines) {
				$this->assertEquals($lines, count(CsvLib::getPrices($this->eStructure)['import']), $lines.' ligne(s) lues');
			});

		};

		$number = $countQueries(1);

		$this->assertTrue($number > 0, 'l\'aperçu lit la base');
		$this->assertEquals($number, $countQueries(20), 'vingt lignes du même client');

	}

	/** L'aperçu que la page rend du fichier déposé par la sienne. */
	private function getPreview(array $lines): string {

		$content = implode("\r\n", array_map(fn(array $line) => implode(';', $line), [['reference', 'type', 'target', 'price', 'price_discount'], ...$lines]));

		\Upload::simulate('csv', $content, 'prix.csv');

		$input = ['id' => (string)$this->eStructure['id']];

		$this->replayPage('selling/csv', 'doImportPrices', 'POST', $this->getAdmin(), $input);

		$thrown = $this->replayPage('selling/csv', 'importPrices', 'GET', $this->getAdmin(), $input);

		if($thrown instanceof \ViewAction === FALSE) {
			$this->assertFail('l\'aperçu s\'ouvre ('.$this->describeThrown($thrown).')');
			return '';
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

		return new CsvUi()->getPrices($data->eStructure, $data->data);

	}

}
