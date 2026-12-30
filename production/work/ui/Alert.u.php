<?php
namespace work;

class AlertUi {

	public static function getError(string $fqn, array $options): mixed {

		return match($fqn) {

			'Action::deleteMandatory' => s("Cette action ne peut pas être supprimée."),
			'Action::deleteUsed' => s("Cette action est utilisée dans vos interventions, désactivez-la plutôt."),
			'Action::deleteUsedSequence' => s("Cette action est utilisée dans vos itinéraires techniques, désactivez-la plutôt."),
			'Action::categories.ids' => s("Indiquez chaque catégorie par son identifiant."),
			'Action::categories.known' => s("Choisissez au moins une catégorie, parmi celles de votre ferme."),
			'Action::pace.unavailable' => s("Avec une action hors de la catégorie Culture, envoyez null."),
			'Action::soil.unavailable' => s("Avec une action hors de la catégorie Culture, envoyez false."),

			'Category::deleteMandatory' => s("Cette catégorie ne peut pas être supprimée."),
			'Category::deleteUsed' => s("Vous ne pouvez pas supprimer cette catégorie, des interventions y sont encore rattachées."),
			'Category::limitReached' => s("Vous avez atteint la limite de catégories que vous pouvez créer !"),

			'Method::action.check', 'Method::action.owned' => s("Intervention non reconnue sur votre ferme."),

			'Supplier::deleteUsed' => s("Ce fournisseur est indiqué sur des variétés, retirez-le de ces variétés avant de le supprimer."),

			'Tool::category.check', 'Tool::category.owned' => s("Cette catégorie n'existe plus, choisissez-en une autre."),
			'Tool::category.product' => s("Laissez la catégorie vide pour un intrant ou un produit phytosanitaire."),
			'Tool::name.check' => s("Indiquez un nom de {max} caractères au plus.", ['max' => Tool::model()->getPropertyRange('name')[1]]),
			'Tool::name.duplicate' => s("Vous avez déjà créé un élément de même nom."),
			'Tool::deletedDuplicate' => s("Vous avez déjà supprimé un matériel de même nom. Renommez celui-ci avant de le supprimer."),
			'Tool::status.check' => s("Ce statut n'existe pas pour un matériel."),
			'Tool::stock.check' => s("Le stock doit être un nombre entier positif."),
			'Tool::stock.followed' => s("Laissez le stock vide pour un matériel suivi au carnet d'entretien."),
			'Tool::routineValue.tray' => s("Vous devez indiquer un nombre de mottes par plateau."),
			'Tool::routineValue.traySize' => s("Indiquez la longueur et la largeur du plateau, en centimètres entiers jusqu'à {max}.", ['max' => Tool::TRAY_SIZE_MAX]),
			'Tool::routineValue.phytoAmm' => s("Ce produit n'est plus dans le catalogue E-Phy."),
			'Tool::routineValue.phytoDose' => s("Vous devez indiquer une dose par défaut."),
			'Tool::routineValue.phytoWater' => s("Le volume de bouillie doit être un nombre de litres par hectare."),
			'Tool::routineValue.sprayer' => s("Vous devez indiquer la contenance de la cuve."),
			'Tool::routineValue.unavailable' => fn(Tool $eTool) => match($eTool['routineName']) {
				NULL => s("Avec routineName à null, envoyez null."),
				'fertilizer' => s("Envoyez les seules clés n, p, k et mgo, en nombres positifs."),
				'tray' => s("Envoyez les seules clés value, length et width."),
				'phyto' => s("Envoyez les seules clés amm, dose, unit et water, et water à null avec un produit prêt à l'emploi."),
				'sprayer' => s("Envoyez la seule clé capacity.")
			},
			'Tool::routineName.routine' => s("Choisissez un type de matériel et une action qui vont ensemble."),

			'ToolCategory::name.check' => s("Indiquez un nom de {max} caractères au plus.", ['max' => ToolCategory::model()->getPropertyRange('name')[1]]),
			'ToolCategory::name.duplicate' => s("Une autre catégorie a déjà ce nom."),
			'ToolCategory::limitReached' => s("Vous avez déjà {max} catégories, supprimez-en une pour en ajouter une autre.", ['max' => WorkSetting::TOOL_CATEGORIES_LIMIT]),

			default => null

		};

	}

	public static function getSuccess(string $fqn): ?string {

		return match($fqn) {

			'Action::created' => s("L'intervention a bien été créée."),
			'Action::updated' => s("L'intervention a bien été mise à jour."),
			'Action::updatedActive' => s("L'intervention a bien été réactivée."),
			'Action::updatedInactive' => s("L'intervention a bien été désactivée."),
			'Action::deleted' => s("L'intervention a bien été supprimée."),

			'Method::created' => s("La méthode a bien été créée."),
			'Method::deleted' => s("La méthode a bien été supprimée."),

			'Category::created' => s("La catégorie a bien été créée."),
			'Category::updated' => s("La catégorie a bien été mise à jour."),
			'Category::deleted' => s("La catégorie a bien été supprimée."),

			'Tool::created' => s("L'élément a bien été créé."),
			'Tool::updated' => s("L'élément a bien été mis à jour."),
			'Tool::deleted' => s("L'élément a bien été supprimé."),

			'Supplier::created' => s("Le fournisseur a bien été créé."),
			'Supplier::updated' => s("Le fournisseur a bien été mis à jour."),
			'Supplier::deleted' => s("Le fournisseur a bien été supprimé."),

			default => null

		};


	}

}
?>
