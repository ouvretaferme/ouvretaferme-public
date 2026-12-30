<?php
namespace external;

class ProductLib {

	/**
	 * Une ligne ou une correspondance retenue cite le produit : il passe en supprimé au lieu de partir, pour
	 * que la ligne le lise désactivé et le nomme (R-13), et que la correspondance ne désigne pas une ligne
	 * absente. Elles vivent dans la base de la structure, que seule une structure dont la base porte déjà
	 * les tables du package a, et qui s'ouvre sans migrer : une suppression de produit n'a pas à en jouer.
	 */
	public static function isProductUsed(\product\Product $eProduct): bool {

		$eProduct->expects(['structure']);

		// Cette seule base : relever toutes celles qui portent la table prend plusieurs secondes sur un serveur qui en a beaucoup
		$base = \structure\StructureSetting::getDatabaseName($eProduct['structure']);

		if(
			\data\SchemaLib::hasDatabase($base) === FALSE or
			\data\SchemaLib::hasTable($base, Mapping::model()->getTable()) === FALSE
		) {
			return FALSE;
		}

		\structure\StructureLib::connectDatabase(\structure\StructureLib::getById($eProduct['structure']['id']), migrate: FALSE);

		return (
			Mapping::model()
				->whereProduct($eProduct)
				->exists() or
			Line::model()
				->whereProduct($eProduct)
				->exists()
		);

	}

}
?>
