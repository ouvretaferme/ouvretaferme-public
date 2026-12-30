<?php
namespace pass;

/**
 * Le bloc qu'un site internet pose pour une offre et son lien d'abonnement, mis en forme par la feuille des widgets de
 * `website`. Tout visiteur du site le lit, robots compris : il ne porte ni les coordonnées du producteur, ni le numéro de
 * l'offre.
 */
class WidgetUi {

	public function getOffer(Offer $eOffer): string {

		\Asset::css('website', 'widget.css');

		$url = \Lime::getUrl().OfferShareUi::url($eOffer);

		// Les livraisons, les dates et le prix de la première livraison proposée, ceux que « S'abonner » ouvre
		$eOfferPublic = (clone $eOffer)->merge([
			'deliveries' => $eOffer['publicDeliveries'],
			'dates' => $eOffer['publicDates'],
			'price' => $eOffer['publicPrice'],
		]);

		$h = '<div class="website-widget-shop">';

			$h .= '<h3>';
				$h .= '<a href="'.$url.'">'.encode($eOffer['name']).'</a>';
			$h .= '</h3>';

			$h .= '<div class="website-widget-header-block website-widget-header-period">';
				$h .= '<h4>📅 '.OfferUi::getDeliveriesPrice($eOfferPublic).'</h4>';
				$h .= '<div class="website-widget-header-date-day">'.OfferUi::getRhythm($eOfferPublic).'</div>';
				$h .= '<div>'.OfferUi::getProducts($eOffer).' '.s("par livraison").'</div>';
			$h .= '</div>';

			$h .= '<div class="website-widget-shop-order">';
				$h .= '<a href="'.$url.'">&gt;  '.s("S'abonner").'  &lt;</a>';
			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

}
?>
