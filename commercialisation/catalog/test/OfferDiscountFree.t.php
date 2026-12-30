<?php
namespace catalog;

/**
 * Une remise à 0 € offre le produit : elle s'enregistre, et seul le champ vidé la retire.
 *
 * Lancement : dev/test package=catalog file=OfferDiscountFree
 */
class OfferDiscountFreeTest extends CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new OfferModel();
	}

	public function setUp(): void {

		parent::setUp();
		$this->setAdminOnline();

	}

	public function testZeroIsADiscount(): void {

		$eOffer = $this->createOffer();

		$this->assertEquals([1.5, 0.0], $this->updatePrices($eOffer, '1.5', '0'), 'la remise à 0 € du formulaire');
		$this->assertEquals([1.5, 1.0], $this->updatePrices($eOffer, '1.5', '1'), 'une remise ordinaire');
		$this->assertEquals([NULL, 1.5], $this->updatePrices($eOffer, '1.5', ''), 'le champ vidé retire la remise');

	}

	/** Le prix initial et le prix vendu, relus après l'enregistrement du formulaire. */
	private function updatePrices(Offer $eOffer, string $price, string $priceDiscount): array {

		$fw = new \FailWatch();

		$properties = ['price', 'priceDiscount'];
		$eOffer->build($properties, ['price' => $price, 'priceDiscount' => $priceDiscount], new \PropertyList('update'));

		$this->assertTrue($fw->ok(), 'le prix est accepté '.json_encode($fw->get()));

		OfferLib::update($eOffer, $properties);

		$eOfferAfter = Offer::model()
			->select(['price', 'priceInitial'])
			->whereId($eOffer)
			->get();

		return [$eOfferAfter['priceInitial'], $eOfferAfter['price']];

	}

	private function createOffer(): Offer {

		$eCatalog = new Catalog(['structure' => $this->eStructure]);

		$fw = new \FailWatch();
		$eCatalog->build(CatalogLib::getPropertiesCreate(), ['name' => 'Remise '.uniqid(), 'type' => Catalog::PRIVATE, 'availability' => Catalog::CUSTOM], new \PropertyList('create'));

		$this->assertTrue($fw->ok(), 'le catalogue du décor est accepté '.json_encode($fw->get()));

		CatalogLib::create($eCatalog);

		// Offer::getSelection() résout le catalogue par un cache par structure
		new \ReflectionProperty(CatalogCrud::class, 'cache')->setValue(NULL, []);

		$eOffer = new Offer([
			'structure' => $this->eStructure,
			'type' => Offer::PRIVATE,
			'catalog' => $eCatalog,
			'product' => $this->getProduct(),
			'price' => 1.5,
			'priceInitial' => NULL,
			'priceSteps' => []
		]);

		OfferLib::create($eOffer);

		return Offer::model()->select(Offer::getSelection())->whereId($eOffer)->get();

	}

}
?>
