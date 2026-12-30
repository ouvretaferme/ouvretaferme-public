<?php
namespace shop;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Une boutique réservée à certains clients se règle sur la page de la boutique. Un groupe ne s'y choisit que s'il a la
 * grille tarifaire de la boutique : la recherche suit la grille choisie à l'écran, avant tout enregistrement.
 *
 * Lancement : dev/test package=shop file=ShopLimit
 */
class ShopLimitTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;
	use \util\ScreenNodeFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new ShopModel();
	}

	public function testGroupSearchFollowsThePriceGrid(): void {

		$eShop = $this->createShop('Boutique du décor réservée', ['type' => Shop::PRIVATE]);

		$played = $this->playScreen(
			['framework/util/static/js/form.js', 'commercialisation/shop/static/js/manage.js'],
			['shop' => $this->renderUpdate($eShop)],
			[],
			'
				const getSearch = () => JSON.parse(get(`[data-autocomplete-field="limitGroups[]"]`).dataset.autocompleteBody);
				open(screens.shop);
				const searches = [getSearch()];
				click(get(`[name="type"][value="pro"]`));
				searches.push(getSearch());
				click(get(`[name="type"][value="private"]`));
				searches.push(getSearch());
				return searches;
			'
		);

		$this->assertEquals([
			['structure' => $this->eStructure['id'], 'type' => Shop::PRIVATE],
			['structure' => $this->eStructure['id'], 'type' => Shop::PRO],
			['structure' => $this->eStructure['id'], 'type' => Shop::PRIVATE],
		], $played, 'la recherche ne propose que les groupes de la grille choisie');

	}

	/** Un refus se lit sous le champ qu'il vise, que l'écran trouve par son `data-wrapper`. */
	public function testRefusalsHaveTheirField(): void {

		$html = $this->renderUpdate($this->createShop('Boutique du décor réservée'));

		foreach(['limitCustomers', 'limitGroups'] as $property) {
			$this->assertEquals(1, preg_match('/data-wrapper="'.$property.'"/', $html), 'la place du refus de '.$property);
		}

	}

	private function renderUpdate(Shop $eShop): string {

		$action = $this->replayPage('shop/configuration', 'update', 'GET', $this->getAdmin(), ['id' => $eShop['id']]);

		$this->assertTrue($action instanceof \ViewAction, 'le réglage de la boutique s\'ouvre ('.$this->describeThrown($action).')');

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		$html = new ShopUi()->update($data->e, $data->eStructure, $data->cCustomize, $data->eSaleExample);

		$this->assertEquals(1, preg_match('/<form [^>]*\/shop\/configuration:doUpdate".*?<\/form>/s', $html, $matches), 'le formulaire du réglage');

		return $matches[0] ?? '';

	}

}
?>
