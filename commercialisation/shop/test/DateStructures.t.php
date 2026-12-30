<?php
namespace shop;

/**
 * L'onglet Producteurs d'une livraison collective (planche 21 du chantier commercialisation, validée
 * le 21/09) : un bloc par producteur, et non plus une ligne par catalogue.
 *
 * Ce qui est éprouvé est ce que l'ancienne table cachait ou répétait :
 * - un producteur sans catalogue associé a son bloc, là où il était sauté ;
 * - un producteur à deux catalogues n'est écrit qu'une fois, et ses deux commutateurs s'empilent ;
 * - un producteur dont tous les catalogues sont désactivés ne porte que ses commutateurs gris
 *   (retours du 21/09 : la mention « Rien en vente » doublait l'interrupteur) ;
 * - ni les invitations ni le geste d'inviter ne paraissent sur une livraison : ils vivent dans
 *   l'onglet Producteurs de la boutique (retours du 21/09), où une invitation en attente a sa ligne
 *   en orange, sans jamais montrer sa clé ;
 * - un producteur parti de la boutique garde son bloc sur une livraison qui porte un de ses
 *   catalogues, sans rien à activer, à ouvrir ni à retirer.
 *
 * Le rendu est interrogé sur des éléments construits à la main : la question est ce que l'écran fait
 * de la donnée, pas la façon dont la page la charge, que `ShopDeckList` couvre déjà. Aucune écriture.
 *
 * Lancement : dev/test package=shop file=DateStructures
 */
class DateStructuresTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new ShopModel();
	}

	public function testProducerWithoutCatalogHasItsBlock(): void {

		$eStructureForeign = $this->getStructureFull($this->getStructureForeign()['id']);
		$eShop = $this->getSharedShop([$this->getStructureFull($this->eStructure['id']), $eStructureForeign]);

		$eDate = $this->getDate([1]);
		$ccRange = new \Collection([
			$this->eStructure['id'] => new \Collection([$this->getRange(1, 'Paniers', 42), $this->getRange(2, 'Plants', 39)])
		]);

		$h = new DateUi()->getStructures($this->eStructure, $eShop, $eDate, new \Collection(), $ccRange);

		$titles = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$h, LIBXML_NOERROR)->querySelectorAll('.util-deck-title');

		$this->assertEquals(
			$eShop['cShare']->makeArray(fn(Share $eShare) => $eShare['structure']['name']),
			array_map(fn(\Dom\Element $title) => trim($title->firstChild->textContent), iterator_to_array($titles)),
			'l\'onglet n\'écrit pas chaque producteur une fois, avec ou sans catalogue'
		);
		$this->assertEquals(2, substr_count($h, 'id="catalog-switch-'), 'les deux catalogues n\'ont pas chacun leur commutateur');

		$eDepartment = new Department(['id' => 5, 'icon' => NULL, 'name' => 'Légumes']);
		$ccRange[$this->eStructure['id']][0]['department'] = $eDepartment;

		$hDepartment = new DateUi()->getStructures($this->eStructure, $eShop, $eDate, new \Collection([5 => $eDepartment]), $ccRange);

		$this->assertTrue(str_contains($hDepartment, 'Légumes'), 'le rayon d\'un catalogue n\'est pas écrit sur sa ligne');
		$this->assertFalse(str_contains($hDepartment, '<select'), 'la ligne d\'un catalogue porte un sélecteur de rayon');

		$producersUrl = 'href="'.ShopUi::producersUrl($this->eStructure, $eShop).'"';

		$this->assertTrue(substr_count($hDepartment, $producersUrl) > substr_count($h, $producersUrl), 'le menu d\'un producteur ne propose pas de changer son rayon');

	}

	public function testNothingOnSaleIsOnlyTheSwitch(): void {

		$eShop = $this->getSharedShop([$this->getStructureFull($this->eStructure['id'])]);

		$ccRange = new \Collection([
			$this->eStructure['id'] => new \Collection([$this->getRange(1, 'Paniers', 42)])
		]);

		$h = new DateUi()->getStructures($this->eStructure, $eShop, $this->getDate([]), new \Collection(), $ccRange);

		$this->assertEquals(1, substr_count($h, 'id="catalog-switch-1"'), 'le catalogue désactivé n\'a pas son commutateur');
		$this->assertTrue(str_contains($h, 'post-status="1"'), 'le commutateur du catalogue désactivé ne propose pas de l\'activer');
		$this->assertFalse(str_contains($h, '/shop/range:create'), 'un producteur qui a un catalogue est dit sans catalogue');

		$h = new DateUi()->getStructures($this->eStructure, $eShop, $this->getDate([]), new \Collection(), new \Collection());

		$this->assertTrue(str_contains($h, 'href="/shop/range:create?structure='.$this->eStructure['id'].'&shop='.$eShop['id'].'"'), 'la propriétaire sans catalogue n\'a pas de quoi en associer un');

	}

	// Le producteur parti n'a plus de participation à la boutique, mais la livraison porte encore son catalogue
	public function testGoneStructureStaysOnTheDateItServed(): void {

		$eStructureGone = new \structure\Structure([
			'id' => 2000000000,
			'name' => 'Producteur parti',
			'logo' => NULL,
			'defaultLogo' => NULL,
			'legalCity' => 'Riom'
		]);

		$eShop = $this->getSharedShop([
			$this->getStructureFull($this->eStructure['id']),
			$this->getStructureFull($this->getStructureForeign()['id'])
		]);

		$ccRange = new \Collection([
			$this->eStructure['id'] => new \Collection([$this->getRange(1, 'Paniers', 42)])
		]);

		$eDate = $this->getDate([1, 2]);

		$h = new DateUi()->getStructures($this->eStructure, $eShop, $eDate, new \Collection(), $ccRange);

		$this->assertEquals(2, $eDate->getShares($eShop['cShare'])->count(), 'témoin : sans catalogue d\'un autre, la livraison ne compte que les producteurs présents');
		$this->assertFalse(str_contains($h, 'Producteur parti'), 'témoin : le producteur parti ne paraît pas sur une livraison qu\'il n\'a pas servie');

		$eDate['cCatalog'] = new \Collection([
			new \catalog\Catalog(['id' => 2, 'name' => 'Miels', 'offers' => 3, 'structure' => $eStructureGone])
		]);

		$h = new DateUi()->getStructures($this->eStructure, $eShop, $eDate, new \Collection(), $ccRange);

		$this->assertEquals(3, $eDate->getShares($eShop['cShare'])->count(), 'la livraison ne compte pas le producteur parti qui l\'a servie');
		$this->assertEquals(2, $eShop['cShare']->count(), 'le producteur parti est revenu parmi les producteurs de la boutique');
		$this->assertTrue(str_contains($h, 'Producteur parti') and str_contains($h, 'Miels'), 'le producteur parti ou son catalogue manque sur la livraison qu\'il a servie');

		$this->assertEquals(1, substr_count($h, 'data-ajax="/shop/share:doDelete"'), 'le retrait ne se propose pas pour le seul autre producteur présent');

		$this->assertTrue(str_contains($h, 'href="/catalog/catalog:show?id=1"'), 'témoin : le catalogue d\'un producteur présent s\'ouvre');
		$this->assertFalse(str_contains($h, 'href="/catalog/catalog:show?id=2"'), 'le catalogue du producteur parti a un lien que Catalog::canRead() refuse');

		$this->assertEquals(1, substr_count($h, 'data-ajax="/shop/date:doUpdateCatalog"'), 'le catalogue du producteur parti se désactive encore');

	}

	public function testInvitesStayOnTheShop(): void {

		$eShop = $this->getSharedShop([$this->getStructureFull($this->eStructure['id'])]);
		$eShop['cInvite'] = new \Collection([
			$this->getInvite(1, 'producteur@example.org')
		]);

		$h = new DateUi()->getStructures($this->eStructure, $eShop, $this->getDate([]), new \Collection(), new \Collection());

		$this->assertFalse(str_contains($h, 'producteur@example.org'), 'une invitation paraît sur la livraison');
		$this->assertFalse(str_contains($h, '/structure/invite:'), 'la livraison propose d\'inviter, de renvoyer ou d\'annuler une invitation');

	}

	public function testExpiredInviteSaysSo(): void {

		$eInvite = $this->getInvite(3, NULL);
		$eInvite['expiresAt'] = '2026-09-01';

		$h = new ShareUi()->getInvites(new \Collection([$eInvite]));

		$this->assertTrue(str_contains($h, '01/09/2026') and str_contains($h, '19/09/2026') === FALSE, 'une invitation expirée se dit en attente');

	}

	public function testInvitesOnTheShopMembers(): void {

		$cInvite = new \Collection([
			$this->getInvite(1, 'producteur@example.org'),
			$this->getInvite(2, NULL)
		]);

		$h = new ShareUi()->getInvites($cInvite);

		$this->assertEquals(2, substr_count($h, '19/09/2026'), 'une invitation en attente ne dit pas son statut');
		// Une invitation sans adresse ne se transmet que par son code : chaque carte l'affiche
		$this->assertTrue(str_contains($h, 'clef-1') and str_contains($h, 'clef-2'), 'une invitation n\'affiche pas son code');
		$this->assertEquals(1, substr_count($h, 'data-ajax="/structure/invite:doResend"'), 'seule l\'invitation qui a une adresse se renvoie');
		$this->assertEquals(2, substr_count($h, 'data-ajax="/structure/invite:doDelete"'), 'une invitation ne s\'annule pas');
		$this->assertEquals('', new ShareUi()->getInvites(new \Collection()), 'aucune invitation rend quelque chose');

	}

	// ---- Décor

	private function getStructureFull(int $id): \structure\Structure {
		return \structure\StructureLib::getById($id);
	}

	private function getSharedShop(array $structures): Shop {

		$eShop = new Shop([
			'id' => 1,
			'structure' => $this->eStructure,
			'shared' => TRUE,
			'status' => Shop::OPEN,
			'cInvite' => new \Collection()
		]);

		$eShop['cShare'] = new \Collection();

		foreach($structures as $position => $eStructure) {
			$eShop['cShare'][$eStructure['id']] = new Share([
				'id' => $position + 1,
				'shop' => $eShop,
				'structure' => $eStructure,
				'position' => $position + 1
			]);
		}

		return $eShop;

	}

	private function getDate(array $catalogs): Date {

		return new Date([
			'id' => 1,
			'structure' => $this->eStructure,
			'status' => Date::ACTIVE,
			'catalogs' => $catalogs,
			'cCatalog' => new \Collection()
		]);

	}

	private function getInvite(int $id, ?string $email): \structure\Invite {

		return new \structure\Invite([
			'id' => $id,
			'structure' => $this->eStructure,
			'email' => $email,
			'key' => 'clef-'.$id,
			'type' => \structure\Invite::PRODUCER,
			'status' => \structure\Invite::PENDING,
			'limit' => 1,
			'used' => 0,
			'expiresAt' => NULL,
			'createdAt' => '2026-09-19 10:00:00'
		]);

	}

	private function getRange(int $catalog, string $name, int $offers): Range {

		return new Range([
			'id' => $catalog,
			'catalog' => new \catalog\Catalog(['id' => $catalog, 'name' => $name, 'offers' => $offers]),
			'department' => new Department()
		]);

	}

}
?>
