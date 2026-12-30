<?php
namespace catalog;

class AlertUi {

	public static function getError(string $fqn, array $options): mixed {

		return match($fqn) {

			'Catalog::name.comma' => s("Le nom du catalogue ne peut pas contenir de virgule."),
			'Catalog::name.duplicate' => s("Il y a déjà un catalogue avec ce nom."),

			'Offer::available.check' => s("Vous devez indiquer des limites supérieures à zéro ou laisser ce champ vide."),
			'Offer::price.source' => s("Le prix doit être déverrouillé d'abord"),
			'Offer::price.check' => s("Vous devez indiquer un prix valable."),
			'Offer::limitEndAt.consistency' => s("La date de fin ne peut pas être avant la date de début."),
			'Offer::limitMax.consistency' => s("La quantité maximale autorisée par commande ne peut pas être inférieur au minimum de commande."),
			'Offer::limitCustomers.collection' => s("Les clients choisis n'existent plus ou ne sont pas du même type que l'offre. Choisissez-en d'autres, ou videz la liste pour ne plus réserver ce produit à certains clients."),
			'Offer::limitGroups.collection' => s("Les groupes choisis n'existent plus ou ne sont pas du même type que l'offre. Choisissez-en d'autres, ou videz la liste pour ne plus réserver ce produit à certains groupes."),
			'Offer::excludeCustomers.collection' => s("Les clients choisis n'existent plus ou ne sont pas du même type que l'offre. Choisissez-en d'autres, ou videz la liste pour ne plus interdire ce produit à certains clients."),
			'Offer::excludeGroups.collection' => s("Les groupes choisis n'existent plus ou ne sont pas du même type que l'offre. Choisissez-en d'autres, ou videz la liste pour ne plus interdire ce produit à certains groupes."),
			'Offer::excludeCustomers.consistency' => s("Vous ne pouvez pas à la fois autoriser et interdire les commandes d'un produit à certains clients."),
			'Offer::limitShops.collection' => s("Les boutiques choisies ne vendent plus ce catalogue. Choisissez-en d'autres, ou videz la liste pour proposer ce produit sur toutes les boutiques."),
			'Offer::excludeShops.collection' => s("Les boutiques choisies ne vendent plus ce catalogue. Choisissez-en d'autres, ou videz la liste pour ne plus interdire ce produit sur certaines boutiques."),
			'Offer::excludeShops.consistency' => s("Vous ne pouvez pas à la fois autoriser et interdire un produit sur certaines boutiques."),
			'Offer::promotionCustom.custom' => s("Indiquez le texte de la mention personnalisée."),
			'Offer::promotionCustom.unavailable' => s("Une mention personnalisée est réservée à la promotion custom. Envoyez null, ou custom dans promotion."),
			'Offer::empty' => s("Vous n'avez sélectionné aucun produit."),
			'Offer::createCollectionError' => s("Il y a des erreurs à vérifier sur un ou plusieurs produits que vous souhaitez ajouter."),
			'Offer::priceDiscount.value' => s("Le prix remisé doit être plus avantageux que le prix de base."),
			'Offer::priceSteps.format' => s("Indiquez une quantité et un prix pour chaque palier, trois paliers au plus, chacun à partir d'une quantité différente."),
			'Offer::priceSteps.consistency' => s("Chaque palier doit être moins cher que le prix de base et que le palier qui le précède."),

			'Offer::variantsList.check' => s("Une des variantes choisies ne peut pas être vendue dans ce catalogue."),

			'Offer::product.check' => s("Ce produit ne peut pas être vendu. Pour un produit à variantes, choisissez l'une de ses variantes."),
			'Offer::product.empty' => s("Indiquez le produit de l'offre."),
			'Offer::product.offerable' => s("Ce produit ne peut pas être vendu dans ce catalogue. Activez-le et proposez-le à la clientèle du catalogue, particuliers ou professionnels."),
			'Offer::catalog.check' => s("Ce catalogue n'existe pas dans votre structure."),
			'Offer::catalog.empty' => s("Indiquez le catalogue de l'offre."),
			'Offer::catalog.deleted' => s("Choisissez un autre catalogue, celui-ci est supprimé."),
			'Offer::status.deleted' => s("Vous ne pouvez plus activer cette offre, son catalogue est supprimé."),

			default => NULL

		};

	}

	public static function getSuccess(string $fqn, array $options = []): ?string {

		return match($fqn) {

			'Catalog::synchronizedPrices' => s("Les prix du catalogue ont bien été synchronisés avec les prix de base des produits !"),
			'Catalog::duplicated' => s("Le catalogue a bien été dupliqué ici !"),
			'Catalog::created' => s("Le catalogue a bien été créé !"),
			'Catalog::updated' => s("Le catalogue a bien été mis à jour !"),
			'Catalog::deleted' => s("Le catalogue est supprimé."),

			'Offers::created' => s("Les produits ont bien été ajoutés."),
			'Offer::updated' => s("Le produit a bien été mis à jour."),
			'Offer::offerPriceUpdated' => s("Vous pouvez désormais personnaliser le prix de ce produit dans le catalogue."),
			'Offer::productPriceUpdated' => s("Le prix de base du produit s'applique désormais dans le catalogue"),
			'Offer::deleted' => s("Le produit a bien été supprimé."),

			default => NULL

		};

	}

}
?>
