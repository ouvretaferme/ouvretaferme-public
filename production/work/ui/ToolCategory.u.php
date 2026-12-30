<?php
namespace work;

class ToolCategoryUi {

	/**
	 * Le nom qu'une catégorie du logiciel reçoit quand elle entre chez une structure, qui peut ensuite la renommer.
	 */
	public static function getName(string $fqn): string {

		return match($fqn) {
			'engin' => s("Engin à moteur"),
			'outil-attele' => s("Outil attelé"),
			'pulverisateur' => s("Pulvérisateur"),
			'outil-main' => s("Outil à main"),
			'bache' => s("Bâche et paillage"),
			'voile' => s("Voile, filet et arceau"),
			'palissage' => s("Palissage"),
			'plateau' => s("Plateau de semis"),
			'semis' => s("Semis et plantation"),
			'irrigation' => s("Irrigation"),
			'recolte' => s("Récolte et conditionnement"),
			'taille' => s("Taille et greffe"),
			'grain' => s("Stockage des grains"),
			'vendange' => s("Vendange"),
			'cuverie' => s("Cuverie"),
			'sechage' => s("Séchage"),
			'cloture' => s("Clôture"),
			'mangeoire' => s("Mangeoire et abreuvoir"),
			'contention' => s("Contention et pesée"),
			'traite' => s("Traite"),
			'abri' => s("Abri des animaux"),
			'ruche' => s("Ruche"),
			'hausse' => s("Hausse et cadre"),
			'miel' => s("Extraction du miel"),
			'tenue' => s("Tenue de protection"),
			'cuisson' => s("Cuisson"),
			'froid' => s("Froid"),
			'bocal' => s("Mise en bocal"),
		};

	}

	public static function p(string $property): \PropertyDescriber {

		return ToolCategory::model()->describer($property, [
			'name' => s("Nom de la catégorie"),
			'fqn' => s("Nom qualifié"),
			'position' => s("Position"),
		]);

	}

}
?>
