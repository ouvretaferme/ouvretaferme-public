<?php
namespace pass;

class DataObserverLib {

	public static function getAnonymizeRules(): array {

		return [
			'pass\\Offer' => [
				'name' => [\data\AnonymizeSetting::KEEP, 'intitulé d\'une offre d\'abonnement'],
				'description' => [\data\AnonymizeSetting::CLEAR, 'présentation d\'une offre d\'abonnement, qui peut nommer la structure ou une personne'],
				'dates' => [\data\AnonymizeSetting::KEEP, 'dates de livraison d\'une offre, un réglage'],
				'closedDates' => [\data\AnonymizeSetting::KEEP, 'dates fermées d\'une offre, un réglage'],
				'shops' => [\data\AnonymizeSetting::KEEP, 'identifiants des boutiques où une offre est en vente'],
				'key' => [\data\AnonymizeSetting::SECRET, 'jeton qui ouvre la page où un client souscrit à une offre'],
			],
			'pass\\Pass' => [
				'canceledReason' => [\data\AnonymizeSetting::CLEAR, 'texte libre sur la résiliation d\'un abonnement'],
				'cardExternalId' => [\data\AnonymizeSetting::CLEAR, 'autorisation de la carte d\'un client chez le prestataire, qui la débite avec la clé de la plateforme'],
			],
			'pass\\PassProduct' => [
				'name' => [\data\AnonymizeSetting::KEEP, 'nom de produit figé à la souscription'],
			],
		];

	}

}
?>
