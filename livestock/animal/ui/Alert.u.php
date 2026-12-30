<?php
namespace animal;

class AlertUi {

	public static function getError(string $fqn, array $options = []): mixed {

		return match($fqn) {

			'Species::name.check' => s("Donnez un nom à l'espèce, en 50 caractères au plus."),
			'Species::name.duplicate' => s("Vous avez déjà une espèce de ce nom."),
			'Species::color.check' => s("Choisissez une couleur."),
			'Species::production.check' => s("Choisissez une production d'élevage."),
			'Species::deleteUsed' => s("Supprimez d'abord les races de cette espèce, ou désactivez-la si elle vient du référentiel."),

			'Breed::name.check' => s("Donnez un nom à la race, en 50 caractères au plus."),
			'Breed::name.duplicate' => s("Vous avez déjà une race de ce nom pour cette espèce."),

			default => NULL

		};

	}

	public static function getSuccess(string $fqn): ?string {

		return match($fqn) {

			'Species::created' => s("L'espèce est ajoutée."),
			'Species::updated' => s("L'espèce est modifiée."),
			'Species::updatedActive' => s("L'espèce est réactivée."),
			'Species::updatedInactive' => s("L'espèce est désactivée."),
			'Species::deleted' => s("L'espèce est supprimée."),

			'Breed::created' => s("La race est ajoutée."),
			'Breed::updated' => s("La race est modifiée."),
			'Breed::deleted' => s("La race est supprimée."),

			default => NULL

		};

	}

}
?>
