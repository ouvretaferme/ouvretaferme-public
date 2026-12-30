<?php
namespace pass;

class OfferProductLib extends OfferProductCrud {

	// Le contenu d'une offre, ses produits lus comme ceux qu'elle peut contenir (`OfferLib::getProducts()`), pour les rangs du panneau
	public static function getByOffer(Offer $eOffer): \Collection {

		$select = OfferProduct::getSelection();
		$select['product'] = \product\Product::getSelectionWithoutPlant();

		return OfferProduct::model()
			->select($select)
			->whereOffer($eOffer)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	// Pose sur chaque offre de la console son contenu (`cOfferProduct`), chaque produit avec son unité, en une lecture
	public static function fillByOffers(\Collection $cOffer): void {

		if($cOffer->empty()) {
			return;
		}

		$select = OfferProduct::getSelection();
		$select['product']['unit'] = \product\Unit::getSelection();

		$ccOfferProduct = OfferProduct::model()
			->select($select)
			->whereOffer('IN', $cOffer)
			->sort(['id' => SORT_ASC])
			->getCollection(index: ['offer', 'id']);

		foreach($cOffer as $eOffer) {
			$eOffer['cOfferProduct'] = $ccOfferProduct[$eOffer['id']] ?? new \Collection();
		}

	}

}
?>
