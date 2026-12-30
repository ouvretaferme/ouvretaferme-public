<?php
namespace amap;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';
require_once __DIR__.'/../../shop/test/ShareFixture.php';

/**
 * Le rattachement d'un catalogue à la boutique d'une AMAP, demandé par l'API sous le jeton d'un producteur
 * (`commercialisation/shop/api/Range_0_1beta.a.php`) :
 *
 * - le producteur sorti de l'AMAP, qui y garde sa participation le temps de livrer ses commandes, est refusé et rien
 *   n'est écrit ;
 * - le producteur actif rattache son catalogue ;
 * - celui qui est sorti d'une AMAP le rattache encore à la boutique collective d'une autre structure.
 *
 * Les écrans et leurs pages sont joués par `ProducerRetireOrder`.
 *
 * Lancement : dev/test package=amap file=ProducerRetireApi
 */
class ProducerRetireApiTest extends \dev\ApiTest {

	use \structure\StructureConnectionFixture;
	use \shop\ShareFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new ProducerModel();
	}

	/** Une boutique collective ouverte par cette structure, où celle du test entre comme producteur. */
	private function joinShop(int $structure): \shop\Shop {

		$eStructure = \structure\StructureLib::getById($structure);

		// `createdBy` se date de l'utilisateur en ligne, que la colonne exige
		\user\ConnectionLib::setOnline($this->getAdmin());

		$eShop = new \shop\Shop([
			'name' => 'Boutique '.uniqid(),
			'fqn' => 'test-producteur-sorti-'.uniqid(),
			'structure' => $eStructure,
			'type' => \shop\Shop::PRIVATE,
			'shared' => TRUE,
			'hasPoint' => FALSE
		]);

		// Sans build() : il jugerait l'adresse et le paiement que règle le gérant, le test ne joue que le rattachement
		$this->inStructure($eStructure, fn() => \shop\ShopLib::create($eShop));

		$this->joinAsProducer($eShop, $this->eStructure);

		return $eShop;

	}

	/**
	 * La participation de la structure du test à cette AMAP. Écrite sans `ProducerLib::archive()`, qui retire aussi de
	 * la boutique celui qui n'a rien à livrer : l'état posé est celui du producteur qui a encore une commande.
	 */
	private function takePart(int $amap, string $status): void {

		$eProducer = new Producer([
			'amap' => \structure\StructureLib::getById($amap),
			'producer' => $this->eStructure,
			'user' => $this->getAdmin(),
			'status' => $status
		]);

		Producer::model()->insert($eProducer);

	}

	/** Ce que l'API répond au rattachement d'un catalogue neuf, puis le nombre de rattachements de la boutique. */
	private function associate(\shop\Shop $eShop): array {

		$eCatalog = new \catalog\Catalog(['structure' => $this->eStructure]);
		$eCatalog->build(\catalog\CatalogLib::getPropertiesCreate(), ['name' => 'Catalogue '.uniqid(), 'type' => \catalog\Catalog::PRIVATE, 'availability' => \catalog\Catalog::CUSTOM], new \PropertyList('create'));
		\catalog\CatalogLib::create($eCatalog);

		// Les catalogues de la structure sont gardés en mémoire : vidés pour que l'appel lise le neuf
		new \ReflectionProperty(\catalog\CatalogCrud::class, 'cache')->setValue(NULL, []);

		$response = $this->callApi('POST', 'shopRange', [
			'shop' => $eShop['id'],
			'catalog' => $eCatalog['id'],
			'status' => \shop\Range::MANUAL,
			'datesList' => []
		]);

		return [$response['status'], \shop\Range::model()->whereShop($eShop)->count()];

	}

	public function testTheRetiredProducerIsRefused(): void {

		$eShop = $this->joinShop(\structure\FixtureLib::A1);
		$this->takePart(\structure\FixtureLib::A1, Producer::ARCHIVED);

		$this->assertEquals([412, 0], $this->associate($eShop), 'le producteur sorti remet un catalogue dans la boutique de l\'AMAP par l\'API');

	}

	public function testTheActiveProducerAssociatesItsCatalog(): void {

		$eShop = $this->joinShop(\structure\FixtureLib::A1);
		$this->takePart(\structure\FixtureLib::A1, Producer::ACTIVE);

		$this->assertEquals([201, 1], $this->associate($eShop), 'le producteur actif est refusé');

	}

	public function testTheProducerRetiredElsewhereAssociatesItsCatalog(): void {

		$eShop = $this->joinShop(\structure\FixtureLib::F2);
		$this->takePart(\structure\FixtureLib::A1, Producer::ARCHIVED);

		$this->assertEquals([201, 1], $this->associate($eShop), 'sorti d\'une AMAP, le producteur est refusé dans une boutique collective qui n\'est pas la sienne');

	}

}
?>
