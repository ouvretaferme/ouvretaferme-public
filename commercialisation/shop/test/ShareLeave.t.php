<?php
namespace shop;

/**
 * Le retrait d'un producteur d'une boutique collective, par `ShopLib::leaveShared()`.
 *
 * Ce qui s'y prouve :
 * 1. la participation disparaît et les survivantes se renumérotent sans trou, **même quand la
 *    collection de la boutique a déjà été lue dans la même requête**. C'est le cas courant et non
 *    un cas tordu : l'écran qui propose le retrait lit les participations pour les afficher.
 *    `ShareLib::getByShop()` mémoïse sa collection le temps de la requête et `ShareLib::delete()`
 *    la relit pour renuméroter, donc un cache tiède fait compter une participation qui n'existe
 *    plus et décale toutes celles qui restent ;
 * 2. retirer une structure qui ne participe pas ne touche à rien et ne lève pas ;
 * 3. les catalogues du producteur quittent les livraisons à venir et la vente en continu, une livraison
 *    passée les garde, et ceux des autres producteurs ne bougent nulle part ;
 * 4. la livraison passée, chargée comme la page la charge, nomme le producteur parti dans l'onglet
 *    Producteurs et porte sa structure pour l'onglet Produits, celle à venir plus.
 *
 * Décor : `ShopSharedFixtureTest`, deux structures productrices semées dans `init()`.
 *
 * Lancement : dev/test package=shop file=ShareLeave
 */
class ShareLeaveTest extends ShopSharedFixtureTest {

	public function testLeaveRenumbersWithWarmCache(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$eShop = $this->createSharedShop();

		$positions = $this->readPositions($eShop);

		if(count($positions) < 2) {
			$this->assertFail('la boutique ne porte pas deux participations : un retrait ne pourrait décaler personne');
			return;
		}

		$this->assertEquals(range(1, count($positions)), array_values($positions), 'les participations ne partent pas numérotées de 1 : le trou cherché ensuite ne prouverait rien');

		$structureA = $this->eStructureA['id'];

		$this->assertTrue(array_key_exists($structureA, $positions), 'la structure retirée ne participe pas : le cas ne prouve rien');

		// La lecture qui tiédit le cache, exactement comme l'écran qui montre les participations avant
		// de proposer le retrait.
		ShareLib::getByShop($eShop);

		ShopLib::leaveShared($eShop, $this->eStructureA);

		$positionsAfter = $this->readPositions($eShop);

		$this->assertFalse(array_key_exists($structureA, $positionsAfter), 'la participation retirée est encore là');
		$this->assertEquals(count($positions) - 1, count($positionsAfter), 'le retrait emporte plus d\'une participation');
		$this->assertEquals(range(1, count($positionsAfter)), array_values($positionsAfter), 'les participations qui restent gardent un trou dans leurs positions');

	}

	public function testLeaveWithoutShareWritesNothing(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$eShop = $this->createSharedShop();

		ShopLib::leaveShared($eShop, $this->eStructureA);

		$positions = $this->readPositions($eShop);

		ShopLib::leaveShared($eShop, $this->eStructureA);

		$this->assertEquals($positions, $this->readPositions($eShop), 'retirer une structure qui ne participe pas change les participations');

	}

	public function testLeaveKeepsThePastDates(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$eShop = $this->createSharedShop();

		$eCatalogA = $this->createCatalog($this->eStructureA);
		$eCatalogB = $this->createCatalog($this->eStructureB);

		$both = [$eCatalogA['id'], $eCatalogB['id']];

		$eDatePast = $this->createServedDate($eShop, -1, $both);
		$eDateToday = $this->createServedDate($eShop, 0, $both);
		$eDateNext = $this->createServedDate($eShop, 3, $both);
		$eDateContinuous = $this->createServedDate($eShop, NULL, $both);

		foreach([$eDatePast, $eDateToday, $eDateNext, $eDateContinuous] as $eDate) {
			$this->assertEquals($both, $this->readCatalogs($eDate), 'contrôle du décor : la livraison sert les deux catalogues');
		}

		ShopLib::leaveShared($eShop, $this->eStructureA);

		$this->assertFalse(array_key_exists($this->eStructureA['id'], $this->readPositions($eShop)), 'le producteur a quitté la boutique');

		$this->assertEquals($both, $this->readCatalogs($eDatePast), 'la livraison d\'hier garde les deux catalogues');
		$this->assertEquals([$eCatalogB['id']], $this->readCatalogs($eDateToday), 'celle du jour ne sert plus que le producteur resté');
		$this->assertEquals([$eCatalogB['id']], $this->readCatalogs($eDateNext), 'la livraison à venir non plus');
		$this->assertEquals([$eCatalogB['id']], $this->readCatalogs($eDateContinuous), 'ni la vente en continu, qui n\'a pas de jour de livraison');

	}

	public function testTheGoneProducerIsListedOnTheDateItServed(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$eShop = $this->createSharedShop();

		$catalogs = [$this->createCatalog($this->eStructureA)['id'], $this->createCatalog($this->eStructureB)['id']];

		$eDatePast = $this->createServedDate($eShop, -1, $catalogs);
		$eDateNext = $this->createServedDate($eShop, 3, $catalogs);

		ShopLib::leaveShared($eShop, $this->eStructureA);

		$name = encode(\structure\StructureLib::getById($this->eStructureA['id'])['name']);
		$nameKept = encode(\structure\StructureLib::getById($this->eStructureB['id'])['name']);

		$eDatePast = $this->loadDate($eShop, $eDatePast);
		$eDateNext = $this->loadDate($eShop, $eDateNext);

		$this->assertEquals([$this->eStructureB['id'], $this->eStructureA['id']], $eDatePast['cStructure']->getIds(), 'la livraison passée ne porte pas la structure du producteur parti, que ses produits vendus nomment');
		$this->assertEquals([$this->eStructureB['id']], $eDateNext['cStructure']->getIds(), 'la livraison à venir ne porte que le producteur resté');

		$past = $this->renderProducers($eDatePast);
		$next = $this->renderProducers($eDateNext);

		$this->assertTrue(str_contains($past, $nameKept), 'témoin : le producteur resté est sur la livraison passée');
		$this->assertTrue(str_contains($next, $nameKept), 'témoin : le producteur resté est sur la livraison à venir');
		$this->assertTrue(str_contains($past, $name), 'la livraison passée ne nomme pas le producteur parti qui l\'a servie');
		$this->assertFalse(str_contains($next, $name), 'la livraison à venir nomme un producteur qui ne la sert plus');

	}

	private function loadDate(Shop $eShop, Date $eDate): Date {

		$eShopLoaded = ShopLib::getById($eShop['id']);
		$eShopLoaded['cShare'] = ShareLib::getByShop($eShopLoaded);

		$eDateLoaded = DateLib::getById($eDate['id']);
		$eDateLoaded['shop'] = $eShopLoaded;

		DateLib::loadManagement($eShop['structure'], $eShopLoaded, $eDateLoaded, new \structure\Structure(), \structure\Member::CUSTOMER, 0, eStructureBound: $eShopLoaded->getStructureBound($eShop['structure']));

		return $eDateLoaded;

	}

	private function renderProducers(Date $eDate): string {

		$eShop = $eDate['shop'];

		return new DateUi()->getStructures($eShop['structure'], $eShop, $eDate, new \Collection(), RangeLib::getByShop($eShop));

	}

	private function createCatalog(\structure\Structure $eStructure): \catalog\Catalog {

		$eCatalog = new \catalog\Catalog([
			'structure' => $eStructure,
			'name' => 'Catalogue '.uniqid(),
			'type' => \catalog\Catalog::PRIVATE,
			'status' => \catalog\Catalog::ACTIVE,
		]);

		// Sans build() : il ne jugerait que le nom saisi
		\catalog\CatalogLib::create($eCatalog);

		return $eCatalog;

	}

	private function createServedDate(Shop $eShop, ?int $days, array $catalogs): Date {

		$eDate = $this->createDate($eShop, $days);

		// Sans build() : il refuserait de changer les catalogues d'une livraison passée, que le test demande
		$eDate['catalogs'] = $catalogs;
		DateLib::update($eDate, ['catalogs']);

		return $eDate;

	}

	private function readCatalogs(Date $eDate): array {

		$catalogs = DateLib::getById($eDate['id'])['catalogs'];
		sort($catalogs);

		return $catalogs;

	}

	/** Les positions de la boutique, relues en base, indexées par structure et triées par position. */
	private function readPositions(Shop $eShop): array {

		$positions = [];

		$cShare = Share::model()
			->select(['id', 'structure', 'position'])
			->whereShop($eShop)
			->sort(['position' => SORT_ASC])
			->getCollection();

		foreach($cShare as $eShare) {
			$positions[$eShare['structure']['id']] = $eShare['position'];
		}

		return $positions;

	}

}
?>
