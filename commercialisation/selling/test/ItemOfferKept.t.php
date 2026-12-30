<?php
namespace selling;

/**
 * Un article commandé en boutique garde son offre, ou son catalogue, quand le producteur corrige sa quantité au pavé de la
 * vente (`ItemLib::checkNewItems()`, `updateSaleCollection()`), qui efface la ligne et la recrée. Sans ce lien, l'annulation
 * de la commande ne rend rien à la vente en ligne, et le client qui la modifie ne retrouve plus sa ligne.
 *
 * Corriger une vente ne remet pas à jour le disponible de la boutique (`ItemLib::delete()`) : le pavé suit cette règle.
 *
 * Lancement : dev/test package=selling file=ItemOfferKept
 */
class ItemOfferKeptTest extends StallFixtureTest {

	public function testTheOfferOfADateIsKept(): void {

		$eOffer = $this->createProductOffer($this->getProduct());
		\catalog\Offer::model()->update($eOffer, ['available' => 8.0]);

		$eItem = $this->order(['offer' => $eOffer]);

		$eItemSaved = $this->correct($eItem, '5');

		$this->assertTrue($eItemSaved['offer']->is($eOffer), 'l\'article garde l\'offre de la livraison');
		$this->assertEquals(8.0, $this->getAvailable($eOffer), 'la correction ne touche pas au disponible');

		\catalog\OfferLib::addAvailable(new \Collection([$eItemSaved]));

		$this->assertEquals(13.0, $this->getAvailable($eOffer), 'l\'annulation rend la quantité de la commande');

	}

	public function testTheCatalogIsKept(): void {

		$eCatalog = new \catalog\Catalog(['structure' => $this->eStructure, 'name' => 'Catalogue du décor '.uniqid(), 'type' => \catalog\Catalog::PRIVATE, 'availability' => \catalog\Catalog::CUSTOM]);
		\catalog\CatalogLib::create($eCatalog);

		// L'article retrouve son catalogue par CatalogLib::ask(), qui garde la liste d'une structure le temps du processus : lue par
		// une classe de test jouée avant celle-ci, elle ne porte pas ce catalogue
		new \ReflectionProperty(\catalog\CatalogCrud::class, 'cache')->setValue(NULL, []);

		$eOffer = $this->createProductOffer($this->getProduct());
		\catalog\Offer::model()->update($eOffer, ['catalog' => $eCatalog, 'available' => 8.0]);

		$eItem = $this->order(['catalog' => $eCatalog]);

		$eItemSaved = $this->correct($eItem, '5');

		$this->assertTrue($eItemSaved['catalog']->is($eCatalog), 'l\'article garde son catalogue');
		$this->assertEquals(8.0, $this->getAvailable($eOffer), 'la correction ne touche pas au disponible');

	}

	/** Un article ajouté à la main n'a ni offre ni catalogue, et n'en gagne pas. */
	public function testAnItemWithoutOfferStaysWithout(): void {

		$eItemSaved = $this->correct($this->order([]), '5');

		$this->assertTrue($eItemSaved['offer']->empty() and $eItemSaved['catalog']->empty());

	}

	/** Un article d'une vente, avec ce que la boutique y pose à la commande : l'offre d'une livraison, ou un catalogue. */
	private function order(array $values): Item {

		$eItem = $this->createItem($this->createSaleDraft($this->getCustomerOther()), $this->getProduct(), number: 2.0, unitPrice: 3.0)->first();

		if($values !== []) {
			Item::model()->update($eItem, $values);
		}

		return $eItem;

	}

	private function correct(Item $eItem, string $number): Item {

		$id = $eItem['id'];
		$eSale = SaleLib::getById($eItem['sale']['id']);

		$fw = new \FailWatch();

		$cItem = ItemLib::checkNewItems($eSale, [
			'type' => [$id => 'standalone'],
			'locked' => [$id => Item::PRICE],
			'number' => [$id => $number],
			'unitPrice' => [$id => '3'],
			'unitPriceDiscount' => [$id => ''],
			'price' => [$id => ''],
		])->validate('assertWrite');

		$this->assertEquals([], $fw->get(), 'témoin : la correction est acceptée');

		ItemLib::updateSaleCollection($eSale, $cItem);

		$eItemSaved = ItemLib::getBySale($eSale)->first();

		$this->assertEquals((float)$number, (float)$eItemSaved['number'], 'témoin : la quantité est corrigée');

		return $eItemSaved;

	}

	private function getAvailable(\catalog\Offer $eOffer): float {
		return (float)\catalog\Offer::model()->whereId($eOffer)->getValue('available');
	}

}
?>
