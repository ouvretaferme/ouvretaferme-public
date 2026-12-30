<?php
namespace plant;

/**
 * L'adresse du sprite des espèces (`PlantUi::getVignetteHref()`). Elle suit le contenu du fichier et non la version des
 * assets, qui ferait retélécharger tous les dessins quand un script ou une feuille change. La vignette et la page des images
 * du design system, qui écrivent leur `<use>` elles-mêmes, donnent la même, sans quoi le navigateur garderait le fichier deux
 * fois. Les écrans qui appellent `getVignetteHref()` ne sont pas rejoués ici.
 *
 * Lancement : dev/test package=plant file=PlantSprite
 */
class PlantSpriteTest extends \Test {

	private ?string $versionInitial;

	public function setUp(): void {

		parent::setUp();

		$this->versionInitial = $_SERVER['HTTP_X_ASSET_VERSION'] ?? NULL;

	}

	public function tearDown(): void {

		if($this->versionInitial === NULL) {
			unset($_SERVER['HTTP_X_ASSET_VERSION']);
		} else {
			$_SERVER['HTTP_X_ASSET_VERSION'] = $this->versionInitial;
		}

		parent::tearDown();

	}

	/** Une empreinte qui ne viendrait pas du fichier laisserait quinze jours l'ancien dessin chez qui l'a déjà chargé. */
	public function testAddressFollowsTheContent(): void {

		$content = file_get_contents(\Package::getPath('plant').'/static/image/plants.svg');

		$this->assertEquals('/static/crop/plant/image/plants.svg?'.hash('crc32b', $content).'#tomate', PlantUi::getVignetteHref('tomate'));

	}

	public function testAddressIgnoresTheVersionOfTheAssets(): void {

		$addresses = [];
		$sheets = [];

		foreach(['aaaaaaaa', 'bbbbbbbb'] as $version) {

			$_SERVER['HTTP_X_ASSET_VERSION'] = $version;

			$addresses[] = PlantUi::getVignetteHref('tomate');
			$sheets[] = \Asset::getPath('plant', 'plant.css', 'css');

		}

		$this->assertTrue($sheets[0] !== $sheets[1], 'le témoin : la version des assets a changé entre les deux lectures');
		$this->assertEquals($addresses[0], $addresses[1], 'le dessin garde son adresse');

	}

	public function testVignetteAndGalleryGiveTheSameAddress(): void {

		$expected = [PlantUi::getVignetteHref('tomate')];

		$this->assertEquals($expected, $this->getAddresses(PlantUi::getVignette(new Plant(['fqn' => 'tomate']), '2rem')), 'la vignette');
		$this->assertEquals($expected, $this->getAddresses(PlantUi::getVignette(new Plant(['fqn' => 'Tomate']), '2rem')), 'la vignette d\'un nom à majuscule');
		$this->assertEquals($expected, $this->getAddresses(new \design\DesignUi()->plants('plants.svg', ['tomate'])), 'la page des images du design system');

	}

	private function getAddresses(string $html): array {

		preg_match_all('/<use xlink:href="([^"]+)"/', $html, $matches);

		return array_map(html_entity_decode(...), $matches[1]);

	}

}
?>
