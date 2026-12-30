<?php
namespace main;

class AlertUi {

	public static function getError(string $fqn, array $options = []): mixed {

		return match($fqn) {

			'csvSize' => s("Le fichier ne peut pas dépasser 1 Mo, réduisez sa taille."),
			'csvUpload' => s("Le fichier n'a pas été reçu, envoyez-le à nouveau."),
			'csvSource' => s("Le fichier que vous avez envoyé n'est pas reconnu, vérifiez qu'il respecte bien le format demandé."),

			'Pdf::fileLocked' => s("Ce fichier est déjà en cours de génération, réactualisez la page d'ici quelques instants !"),
			'Pdf::busy' => s("La démo produit déjà des PDF pour d'autres visiteurs, réessayez dans une minute."),
			'Pdf::quota' => s("Vous avez déjà produit beaucoup de PDF sur la démo, réessayez dans une heure."),

			'WebinaireSubscription::email.duplicate' => s("Vous avez déjà inscrit cette adresse e-mail à une session"),

			'Mail::closed' => s("Aucun e-mail ne part de la copie d'hier."),

			'Placeholder::columns' => s("Remplacez la balise {value} par une des balises de colonnes que l'éditeur propose, seule dans son paragraphe.", encode($options['placeholder'])),

			default => null

		};

	}

	public static function getSuccess(string $fqn): ?string {

		return match($fqn) {

			'WebinaireSubscription::created' => s("Votre inscription au webinaire est enregistrée."),
			'WebinaireSubscription::deleted' => s("Votre inscription au webinaire a bien été annulée."),

			default => NULL

		};


	}

}
?>
