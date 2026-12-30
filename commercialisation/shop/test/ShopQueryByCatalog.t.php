<?php
namespace shop;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/ShareFixture.php';

/**
 * La recherche des boutiques d'un catalogue (`shop/index:queryByCatalog`), qui sert le champ d'autorisation et
 * d'exclusion d'une offre, rend toutes les boutiques de la structure du catalogue qui le prennent, personnelles
 * comprises. Elle s'ouvre à qui modifie les offres de cette structure, pas au partenaire d'une boutique collective
 * qui lit le catalogue (`Catalog::canRead()`) : il y apprenait le nom des boutiques qu'il ne rejoint pas.
 *
 * Décor : une boutique collective de F2, où F1 et F2 vendent chacune un catalogue, et une boutique personnelle de F2
 * qui prend le sien, posées dans la transaction de chaque méthode.
 *
 * Lancement : dev/test package=shop file=ShopQueryByCatalog
 */
class ShopQueryByCatalogTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;
	use ShareFixture;

	const STRUCTURE = \structure\FixtureLib::F2;

	const EMAIL_HOLDER = 'decor.f2.admin@example.org';
	const EMAIL_PARTNER = 'decor.f1.admin@example.org';

	private \user\User $eUserInitial;

	protected function getTransactionModel(): \ModuleModel {
		return new ShopModel();
	}

	public function init(): void {

		parent::init();

		$this->eUserInitial = \user\ConnectionLib::getOnline();

	}

	public function tearDown(): void {

		$this->connect($this->eUserInitial);

		parent::tearDown();

	}

	public function testPartnerRefused(): void {

		[$eCatalog, $eShopPrivate] = $this->createDecor();

		$eUser = $this->connect($this->getUserByEmail(self::EMAIL_PARTNER));

		if($this->assertDecorPresent($eCatalog->canRead() and $eCatalog['structure']->canWriteSelling() === FALSE, self::EMAIL_PARTNER.' lit le catalogue de F2 par la boutique collective, sans vendre pour F2') === FALSE) {
			return;
		}

		$thrown = $this->replayQuery($eUser, $eCatalog);

		$this->assertTrue($thrown instanceof \NotAllowedAction, 'le partenaire ne cherche pas les boutiques du catalogue de F2 : '.get_class($thrown));

	}

	public function testHolderServed(): void {

		[$eCatalog, $eShopPrivate] = $this->createDecor();

		$eUser = $this->connect($this->getUserByEmail(self::EMAIL_HOLDER));

		$thrown = $this->replayQuery($eUser, $eCatalog);

		$this->assertTrue($thrown instanceof \ViewAction, 'qui vend pour F2 cherche les boutiques de son catalogue : '.get_class($thrown));

		if($thrown instanceof \ViewAction) {
			$this->assertTrue(new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown)->cShop->contains(fn(Shop $eShop) => $eShop->is($eShopPrivate)), 'et y trouve sa boutique personnelle');
		}

	}

	private function replayQuery(\user\User $eUser, \catalog\Catalog $eCatalog): \Throwable {

		return $this->replayPage('shop/index', 'queryByCatalog', 'POST', $eUser, [
			'catalog' => (string)$eCatalog['id'],
			'query' => '',
		]);

	}

	/** @return array{0: \catalog\Catalog, 1: Shop} Le catalogue de F2, et la boutique personnelle de F2 qui le prend */
	private function createDecor(): array {

		$eStructurePartner = \structure\StructureLib::getById(\structure\FixtureLib::F1);

		$eShopShared = $this->createShop('Boutique collective '.uniqid(), ['shared' => TRUE, 'hasPoint' => FALSE]);
		$eShopPrivate = $this->createShop('Boutique personnelle '.uniqid());

		$eCatalog = $this->createCatalog($this->eStructure);
		$this->createRange($eShopShared, $this->eStructure, $eCatalog);

		// Une boutique personnelle prend un catalogue par ses livraisons, sans gamme
		$eDate = new Date([
			'shop' => $eShopPrivate,
			'type' => Date::PRIVATE,
			'structure' => $this->eStructure,
			'status' => Date::ACTIVE,
			'orderStartAt' => new \DateTimeImmutable(\Clock::datetime())->modify('-1 day')->format('Y-m-d H:i:s'),
			'orderEndAt' => new \DateTimeImmutable(\Clock::datetime())->modify('+2 days')->format('Y-m-d H:i:s'),
			'deliveryDate' => new \DateTimeImmutable(\Clock::date())->modify('+3 days')->format('Y-m-d'),
			'points' => [],
			'catalogs' => [$eCatalog['id']],
			'source' => 'date-catalog',
		]);

		// Sans build() : il jugerait les dates de commande et de livraison saisies, que le test fixe à des valeurs valides
		DateLib::create($eDate);


		$this->joinAsProducer($eShopShared, $this->eStructure);
		$this->joinAsProducer($eShopShared, $eStructurePartner);
		$this->createRange($eShopShared, $eStructurePartner, $this->createCatalog($eStructurePartner));

		return [\catalog\CatalogLib::getById($eCatalog['id']), $eShopPrivate];

	}

	private function createRange(Shop $eShop, \structure\Structure $eStructure, \catalog\Catalog $eCatalog): void {

		$this->inStructure($eStructure, fn() => RangeLib::create(new Range([
			'shop' => $eShop,
			'structure' => $eStructure,
			'catalog' => $eCatalog,
			'status' => Range::MANUAL,
			'cDate' => new \Collection(),
		])));

	}

	private function createCatalog(\structure\Structure $eStructure): \catalog\Catalog {

		$eCatalog = new \catalog\Catalog([
			'structure' => $eStructure,
			'name' => 'Catalogue '.uniqid(),
			'type' => \catalog\Catalog::PRIVATE,
			'status' => \catalog\Catalog::ACTIVE,
		]);

		// Sans build() : il ne jugerait que le nom saisi
		$this->inStructure($eStructure, fn() => \catalog\CatalogLib::create($eCatalog));

		return $eCatalog;

	}

	private function getUserByEmail(string $email): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail($email)
			->get();

	}

	/** Les adhésions et les catalogues partenaires de la personne précédente resteraient en mémoire. */
	private function connect(\user\User $eUser): \user\User {

		\user\ConnectionLib::setOnline($eUser);
		\structure\MemberLib::clearCache();
		new \ReflectionProperty(RangeLib::class, 'cCatalogOnline')->setValue(NULL, NULL);

		return $eUser;

	}

}
?>
