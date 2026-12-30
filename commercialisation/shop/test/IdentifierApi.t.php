<?php
namespace shop;

require_once __DIR__.'/../../../framework/dev/test/BooleanIdentifierFixture.php';
require_once __DIR__.'/ShareFixture.php';

/**
 * Un booléen envoyé à la place de la boutique est refusé par chaque route qui la lit dans le corps avant toute
 * construction : la date de vente, le rayon et le rattachement d'un catalogue.
 *
 * La boutique du décor prend le numéro 0, que désigne `false` : le numéro 1 est celui d'une autre structure de la base
 * commune.
 *
 * Lancement : dev/test package=shop file=IdentifierApi
 */
class IdentifierApiTest extends \catalog\CatalogFixtureTest {

	use \dev\BooleanIdentifierFixture;
	use ShareFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new DateModel();
	}

	/** La boutique sous le numéro 0, qui en désignait peut-être une autre au cas précédent. */
	private function renumberShop(Shop $eShop, array $references = []): void {

		$this->renumber(new ShopModel(), $eShop, $references, id: 0);

		ShareLib::clearCache($eShop);

	}

	private function getCatalog(): \catalog\Catalog {

		return $this->once('catalog', function() {

			$eCatalog = new \catalog\Catalog(['structure' => $this->eStructure]);
			$eCatalog->build(\catalog\CatalogLib::getPropertiesCreate(), ['name' => 'Catalogue du décor '.uniqid(), 'type' => \catalog\Catalog::PRIVATE, 'availability' => \catalog\Catalog::CUSTOM], new \PropertyList('create'));

			\catalog\CatalogLib::create($eCatalog);

			// CatalogLib::getByStructure() passe par le cache par structure de CatalogCrud : vidé pour voir le catalogue créé
			new \ReflectionProperty(\catalog\CatalogCrud::class, 'cache')->setValue(NULL, []);

			return $eCatalog;

		});

	}

	/** Une boutique collective, tenue par la structure donnée. */
	private function createShopShared(\structure\Structure $eStructure): Shop {

		$eShop = new Shop([
			'name' => 'Boutique collective du décor',
			'fqn' => 'identifier-api-'.uniqid(),
			'structure' => $eStructure,
			'type' => Shop::PRIVATE,
			'shared' => TRUE,
			'sharedGroup' => Shop::DEPARTMENT,
			'customDisplay' => Shop::LINE,
			'productInput' => Shop::PLUS_MINUS
		]);

		// Sans build() : il jugerait l'adresse, le paiement et le partage que règle le gérant ; le cas ne se sert que de la boutique
		$this->inStructure($eStructure, fn() => ShopLib::create($eShop));

		return $eShop;

	}

	public function testDateShop(): void {

		$body = [
			'source' => 'date-catalog',
			'catalogs' => [$this->getCatalog()['id']],
			'orderStartAt' => date('Y-m-d H:i:00', \Clock::shift('+1 day')),
			'orderEndAt' => date('Y-m-d H:i:00', \Clock::shift('+7 days')),
			'deliveryDate' => date('Y-m-d', \Clock::shift('+10 days')),
			'points' => [$this->getPoint()['id']]
		];

		$this->renumberShop($this->getShop());

		$this->assertBooleanRefused('shopDate', $body, 'shop', 'unknown_shop', fn() => new DateModel()->whereStructure($this->eStructure), id: 0);

	}

	public function testDepartmentShop(): void {

		$eShop = $this->createShopShared($this->eStructure);

		$this->renumberShop($eShop);

		$this->assertBooleanRefused('shopDepartment', [
			'name' => 'Légumes',
			'icon' => 'panier'
		], 'shop', 'unknown_shop', fn() => new DepartmentModel()->whereShop($eShop), id: 0);

	}

	/** La boutique d'une autre structure, que celle du test a rejointe : la route la lit sans la borner à la structure, puis juge la participation. */
	public function testRangeShop(): void {

		$eStructureHolder = \structure\StructureLib::getById(\structure\FixtureLib::F2);

		if($this->assertDecorPresent($eStructureHolder->notEmpty(), 'la seconde structure') === FALSE) {
			return;
		}

		$eCatalog = $this->getCatalog();
		$eShop = $this->createShopShared($eStructureHolder);

		$this->joinAsProducer($eShop, $this->eStructure);
		$this->renumberShop($eShop, [[new ShareModel(), 'shop']]);

		$this->assertBooleanRefused('shopRange', [
			'catalog' => $eCatalog['id'],
			'status' => Range::MANUAL,
			'datesList' => []
		], 'shop', 'unknown_shop', fn() => new RangeModel()->whereStructure($this->eStructure), id: 0);

	}

}
?>
