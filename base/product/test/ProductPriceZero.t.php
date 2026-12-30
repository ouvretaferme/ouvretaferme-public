<?php
namespace product;

require_once __DIR__.'/../../structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Un prix à 0,00 € est un prix : la liste et la fiche l'affichent, au lieu de celui que l'autre public donnerait, et la
 * vente l'applique déjà.
 *
 * Lancement : dev/test package=product file=ProductPriceZero
 */
class ProductPriceZeroTest extends \catalog\CatalogFixtureTest {

	use \main\PhoneFixture;
	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new ProductModel();
	}

	/** Un prix affiché, sans ses taxes ni son unité, et s'il est déduit de l'autre public. */
	private function readPrice(\Dom\Element $node): array {

		return [
			preg_match('/[0-9]+,[0-9]{2,4} €/u', str_replace("\u{A0}", ' ', $node->textContent), $price) === 1 ? $price[0] : NULL,
			$node->querySelector('.asset-icon-magic') !== NULL
		];

	}

	private function replay(string $request, string $name, array $input): \stdClass {

		$action = $this->replayPage($request, $name, 'GET', \user\UserLib::getByEmail('decor.f1.admin@example.org'), $input);

		if($action instanceof \ViewAction === FALSE) {
			throw new \Exception($this->describeThrown($action));
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

	}

	private function renderList(Product $eProduct): string {

		$data = $this->replay('product/index', '/ferme/{id}/produits', ['id' => $this->eStructure['id'], 'name' => $eProduct['name']]);

		return new ProductUi()->getList($data->eStructure, $data->cProduct->find(fn(Product $e) => $e->is($eProduct)), $data->products, $data->cCategory, $data->search, page: $data->page);

	}

	/** Le rang du produit n'a que deux prix, dans l'ordre de ses colonnes. */
	private function getPricesOfList(\Dom\HTMLDocument $document): array {
		return array_combine(['Particulier', 'Pro'], array_map($this->readPrice(...), iterator_to_array($document->querySelectorAll('.product-item-price'))));
	}

	private function getPricesOfRecord(Product $eProduct): array {

		$data = $this->replay('product/product', '/produit/{id}', ['id' => $eProduct['id']]);

		$prices = [];

		foreach($this->getServedDocument(new ProductUi()->display($data->e))->querySelectorAll('.util-record-item') as $node) {

			$label = $node->querySelector('.util-record-label')->textContent;

			if(in_array($label, ['Particulier', 'Pro'], TRUE)) {
				$prices[$label] = $this->readPrice($node);
			}

		}

		return $prices;

	}

	public function testZeroIsShown(): void {

		$cases = [
			'offert aux pros' => [6.0, 0.0, ['6,00 €', FALSE], ['0,00 €', FALSE]],
			'offert aux particuliers' => [0.0, 5.0, ['0,00 €', FALSE], ['5,00 €', FALSE]],
			'sans prix pro' => [6.0, NULL, ['6,00 €', FALSE], [NULL, TRUE]],
			'sans prix pro, offert aux particuliers' => [0.0, NULL, ['0,00 €', FALSE], ['0,00 €', TRUE]],
		];

		foreach($cases as $case => [$privatePrice, $proPrice, $private, $pro]) {

			$eProduct = $this->getProductOther();

			Product::model()->update($eProduct, ['private' => TRUE, 'pro' => TRUE, 'privatePrice' => $privatePrice, 'privatePriceInitial' => NULL, 'proPrice' => $proPrice, 'proPriceInitial' => NULL]);

			$list = $this->renderList($eProduct);

			$screens = [
				'la liste' => $this->getPricesOfList($this->getDesktopDocument($list)),
				'la liste au téléphone' => $this->getPricesOfList($this->getPhoneDocument($list)),
				'la fiche' => $this->getPricesOfRecord($eProduct)
			];

			foreach($screens as $screen => $prices) {

				$this->assertEquals($private, $prices['Particulier'] ?? NULL, $case.', prix particulier sur '.$screen);

				if($pro[0] === NULL) {
					$this->assertTrue(($prices['Pro'][1] ?? FALSE) and ($prices['Pro'][0] ?? '0,00 €') !== '0,00 €', $case.', prix pro déduit sur '.$screen.' : '.json_encode($prices, JSON_UNESCAPED_UNICODE));
				} else {
					$this->assertEquals($pro, $prices['Pro'] ?? NULL, $case.', prix pro sur '.$screen);
				}

			}

		}

	}

}
