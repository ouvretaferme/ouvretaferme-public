<?php
namespace pass;

// Le widget qu'une structure pose sur son site internet pour une de ses offres (`@abonnement=12`)
class WidgetLib {

	/**
	 * Un code suit le lien de l'offre : il ne rend rien tant qu'elle n'en a pas d'ouvert, et porte le nouveau après
	 * « Désactiver le lien » sans se recopier.
	 *
	 * @param array<string, ?int> $values L'offre désignée par chaque code de la page
	 * @return array<string, \Closure>
	 */
	public static function getOffers(\website\Website $eWebsite, array $values): array {

		$cOffer = OfferLib::getLinkedByIds($eWebsite['structure'], array_values(array_unique(array_filter($values, fn(?int $id) => $id !== NULL))));

		return array_map(fn(?int $id) => fn() => ($id !== NULL and $cOffer->offsetExists($id)) ? new WidgetUi()->getOffer($cOffer[$id]) : '', $values);

	}

}
?>
