<?php
namespace pass;

// Une offre d'abonnement se vend sur la page d'une boutique, qui ne nomme pas ce package : elle demande ses offres et
// prévient de son paiement par des événements, le type posé dans les métadonnées de la page de carte disant à qui
// revient la vente (`PassLib::createCardPayment()`).
class ShopObserverLib {

	public static function salePaid(?string $paymentType, \selling\Sale $eSale): void {

		if($paymentType !== 'pass') {
			return;
		}

		$ePass = PassLib::subscribeFromSale($eSale);

		// La vente reçue, et non celle que l'abonnement relit : elle porte la boutique et la structure que l'annonce lit
		if($ePass->notEmpty()) {
			PassLib::announce($ePass, $eSale);
		}

	}

	// Une carte refusée laisse la vente au panier, d'où le client retente un paiement
	public static function saleFailed(?string $paymentType, \selling\Sale $eSale): void {

	}

	public static function deleted(\shop\Shop $eShop): void {
		OfferLib::dissociateShop($eShop);
	}

	// Le client se lit après les offres : la page de la boutique sert aussi les structures qui n'en vendent aucune
	public static function getPublicOffers(\shop\Shop $eShop, \selling\Customer $eCustomer, \user\User $eUser): array {

		$cOffer = OfferLib::getPublicByShop($eShop);

		if($cOffer->notEmpty()) {

			[, $refusal] = PassLib::getShopCustomer($eCustomer, $eUser, $eShop['structure']);

			if($refusal !== NULL) {
				return ['pass' => new \Collection()];
			}

		}

		return ['pass' => $cOffer];

	}

}
?>
