<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';

/**
 * Un client ou un groupe supprimé quitte les listes de restriction des offres, des moyens de
 * paiement et des boutiques.
 *
 * Une liste d'autorisation dont il est la dernière entrée le garde : la vider ouvrirait l'élément à
 * tous les clients, quand l'identifiant d'une fiche disparue ne l'ouvre à personne.
 *
 * Tout se joue en transaction annulée par tearDown(), la base de dev étant partagée.
 *
 * Lancement : dev/test package=selling file=CustomerRestrictionDelete
 */
class CustomerRestrictionDeleteTest extends \dev\TransactionTest {

	use \structure\StructureConnectionFixture;

	const STRUCTURE = \structure\FixtureLib::F1;

	protected \structure\Structure $eStructure;

	public function init(): void {

		$this->eStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(self::STRUCTURE)
			->get();

		if($this->eStructure->empty()) {
			throw new \Exception('Structure du décor #'.self::STRUCTURE.' introuvable : jouer structure/configure/fixtureAi');
		}

	}

	public function setUp(): void {

		parent::setUp();

		$this->openStructure($this->eStructure);

	}

	protected function getTransactionModel(): \ModuleModel {
		return Customer::model();
	}

	public function testDeleteCustomer(): void {

		$eCustomer = $this->createCustomer();
		$eCustomerKept = $this->createCustomer();

		$eOffer = $this->createOffer(['limitCustomers' => [$eCustomer['id'], $eCustomerKept['id']], 'excludeCustomers' => [$eCustomer['id']]]);
		$eOfferLast = $this->createOffer(['limitCustomers' => [$eCustomer['id']]]);
		$eMethod = $this->createMethod(['excludeCustomers' => [$eCustomer['id'], $eCustomerKept['id']]]);
		$eShop = $this->createShop(['limitCustomers' => [$eCustomer['id'], $eCustomerKept['id']]]);
		$eShopLast = $this->createShop(['limitCustomers' => [$eCustomer['id']]]);

		CustomerLib::delete($eCustomer);

		$eOffer = $this->reload(\catalog\Offer::model(), $eOffer);
		$this->assertEquals([$eCustomerKept['id']], $eOffer['limitCustomers'], 'l\'offre perd le client supprimé de ses clients autorisés');
		$this->assertEquals([], $eOffer['excludeCustomers'], 'l\'offre perd le client supprimé de ses clients exclus');

		$this->assertEquals([$eCustomer['id']], $this->reload(\catalog\Offer::model(), $eOfferLast)['limitCustomers'], 'l\'offre réservée au seul client supprimé ne s\'ouvre pas à tous');
		$this->assertEquals([$eCustomerKept['id']], $this->reload(\payment\Method::model(), $eMethod)['excludeCustomers'], 'le moyen de paiement perd le client supprimé');
		$this->assertEquals([$eCustomerKept['id']], $this->reload(\shop\Shop::model(), $eShop)['limitCustomers'], 'la boutique perd le client supprimé');
		$this->assertEquals([$eCustomer['id']], $this->reload(\shop\Shop::model(), $eShopLast)['limitCustomers'], 'la boutique réservée au seul client supprimé ne s\'ouvre pas à tous');

	}

	public function testDeleteGroup(): void {

		$eCustomerGroup = $this->createGroup();
		$eCustomer = $this->createCustomer();

		$eOffer = $this->createOffer(['limitCustomers' => [$eCustomer['id']], 'limitGroups' => [$eCustomerGroup['id']]]);
		$eMethod = $this->createMethod(['excludeGroups' => [$eCustomerGroup['id']]]);
		$eMethodLast = $this->createMethod(['limitGroups' => [$eCustomerGroup['id']]]);
		$eShop = $this->createShop(['limitCustomers' => [$eCustomer['id']], 'limitGroups' => [$eCustomerGroup['id']]]);

		CustomerGroupLib::delete($eCustomerGroup);

		$this->assertEquals([], $this->reload(\catalog\Offer::model(), $eOffer)['limitGroups'], 'l\'offre perd le groupe supprimé, le client autorisé la garde fermée aux autres');
		$this->assertEquals([], $this->reload(\payment\Method::model(), $eMethod)['excludeGroups'], 'le moyen de paiement perd le groupe exclu');
		$this->assertEquals([$eCustomerGroup['id']], $this->reload(\payment\Method::model(), $eMethodLast)['limitGroups'], 'le moyen de paiement réservé au seul groupe supprimé ne s\'ouvre pas à tous');
		$this->assertEquals([], $this->reload(\shop\Shop::model(), $eShop)['limitGroups'], 'la boutique perd le groupe supprimé');

	}

	protected function reload(\ModuleModel $mModule, \Element $e): \Element {

		return $mModule
			->select(['id', 'limitCustomers', 'limitGroups'] + ($mModule instanceof \shop\ShopModel ? [] : [3 => 'excludeCustomers', 4 => 'excludeGroups']))
			->whereId($e['id'])
			->get();

	}

	protected function createCustomer(): Customer {

		$e = new Customer([
			'structure' => $this->eStructure,
			'type' => Customer::PRIVATE,
			'destination' => Customer::INDIVIDUAL,
			'firstName' => 'Restriction',
			'lastName' => 'Test'.uniqid(),
			'invoiceCountry' => $this->eStructure['legalCountry'],
			'deliveryCountry' => $this->eStructure['legalCountry'],
			'user' => new \user\User()
		]);

		// Sans build() : le test ne lit que la suppression, pas la saisie de la fiche
		CustomerLib::create($e);

		return $e;

	}

	protected function createGroup(): CustomerGroup {

		$e = new CustomerGroup([
			'structure' => $this->eStructure,
			'name' => 'Restriction '.uniqid(),
			'type' => Customer::PRIVATE
		]);

		// Sans build() : le test ne lit que la suppression, pas la saisie du groupe
		CustomerGroupLib::create($e);

		return $e;

	}

	protected function createOffer(array $restrictions): \catalog\Offer {

		$eCatalog = new \catalog\Catalog([
			'structure' => $this->eStructure,
			'name' => 'Restriction catalogue '.uniqid(),
			'type' => \catalog\Catalog::PRIVATE,
			'availability' => \catalog\Catalog::CUSTOM
		]);

		// Sans build() : le catalogue n'est que le support de l'offre éprouvée
		\catalog\CatalogLib::create($eCatalog);

		$eProduct = new \product\Product([
			'structure' => $this->eStructure,
			'status' => \product\Product::ACTIVE,
			'profile' => \product\Product::PLANT,
			'name' => 'Restriction produit '.uniqid(),
			'unit' => \product\UnitLib::getOneByStructure($this->eStructure, 'kg'),
			'plant' => new \plant\Plant(),
			'duplicateOf' => new \product\Product(),
			'vat' => (int)array_search(5.5, \product\ProductSetting::getVatRates($this->eStructure)),
			'organic' => \product\Product::NO,
			'qualities' => new \Set([]),
			'private' => TRUE,
			'privatePrice' => 3.0,
			'pro' => FALSE,
			'proPrice' => NULL,
		]);

		// Sans build() : le produit n'est que le support de l'offre éprouvée
		\product\ProductLib::create($eProduct);

		$eOffer = new \catalog\Offer($restrictions + [
			'structure' => $this->eStructure,
			'catalog' => $eCatalog,
			'product' => $eProduct,
			'type' => \catalog\Offer::PRIVATE,
			'price' => 3.0,
			'priceInitial' => NULL
		]);

		// Sans build() : il refuse une offre à la fois réservée à des clients et fermée à d'autres,
		// que le test pose exprès pour voir les deux listes changer d'un coup
		\catalog\OfferLib::create($eOffer);

		return $eOffer;

	}

	protected function createMethod(array $restrictions): \payment\Method {

		$eMethod = new \payment\Method($restrictions + [
			'structure' => $this->eStructure,
			'name' => 'Restriction '.uniqid()
		]);

		// Sans build() : le test ne lit que les listes de restriction du mode
		\payment\MethodLib::create($eMethod);

		return $eMethod;

	}

	protected function createShop(array $restrictions): \shop\Shop {

		$eShop = new \shop\Shop($restrictions + [
			'structure' => $this->eStructure,
			'name' => 'Restriction '.uniqid(),
			'fqn' => 'restriction-'.uniqid(),
			'type' => \shop\Shop::PRIVATE,
			'shared' => FALSE,
			'createdBy' => \user\User::model()->select(['id'])->whereId('>', 0)->get()
		]);

		// Sans build() : le test ne lit que les listes d'autorisation de la boutique
		\shop\ShopLib::create($eShop);

		return $eShop;

	}

}
?>
