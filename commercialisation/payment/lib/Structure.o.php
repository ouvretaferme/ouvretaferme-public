<?php
namespace payment;

class StructureObserverLib {

	public static function createStructure(\structure\Structure $eStructure): void {
		MethodLib::duplicateForStructure($eStructure);
	}

	public static function getDemoModulesExclude(): array {

		return [
			// Un lien de paiement encaisse sur le compte de la structure d'origine tant qu'il est valide
			'payment\\Link',
			// Le rattachement d'une vente à une place de formation, dont la copie écarte le package learning
			'payment\\DateEnrollmentSale',
		];

	}

	public static function getDemoPropertiesExclude(): array {

		return [
			'payment\\Payment' => ['onlineCheckoutId', 'externalId', 'cash', 'register'],
		];

	}

	// Ce que la démonstration montre bien que l'anonymisation ne le garde pas en clair (décidé le 2026-11-14)
	public static function getDemoPropertiesShow(): array {

		return [
			'payment\\Method' => [
				'name' => 'intitulé du moyen de paiement, lu sur chaque règlement',
			],
		];

	}

	public static function closeStructure(\structure\Structure $eStructure) {

		// Une AMAP fermée garde sa boutique et ce qui court (`shop\StructureObserverLib`) : elle garde de
		// quoi l'encaisser jusqu'à sa fin (`amap\CloseLib::finish()`).
		if($eStructure->isAmap()) {
			return;
		}

		// Un compte délié chez son prestataire ne se relie pas de lui-même : un observateur suivant qui lève défait la
		// fermeture, et la structure restée ouverte doit garder ses connexions
		foreach([Link::STRIPE, Link::SUMUP] as $partner) {
			\structure\Structure::model()->afterCommit('payment-close-'.$partner.'-'.$eStructure['id'], fn() => PartnerLib::deleteAfterClose($eStructure, $partner));
		}

	}

}
?>
