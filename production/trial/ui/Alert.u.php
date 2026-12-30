<?php
namespace trial;

class AlertUi {

	public static function getError(string $fqn, array $options): mixed {

		return match($fqn) {

			'Trial::plant.check' => s("Choisissez l'espèce de l'essai dans la liste."),
			'Trial::plant.active' => s("Cette espèce n'est plus proposée. Choisissez-en une autre dans la liste."),
			'Trial::plant.proposed' => s("Un essai porte sur une espèce légumière ou fruitière, hors vigne. Choisissez-en une dans la liste."),
			'Trial::plant.varieties' => s("Retirez d'abord les variétés de l'essai pour pouvoir changer d'espèce."),
			'Trial::season.check', 'Trial::season.range' => s("Choisissez la saison de l'essai dans la liste."),
			'Trial::name.check' => s("Donnez un titre à l'essai, en 100 caractères au plus."),
			'Trial::description.check' => s("Le message ne doit pas dépasser 2048 caractères."),
			'Trial::presentation.check' => s("La description ne doit pas dépasser 2048 caractères."),
			'Trial::public.check' => s("Répondez par oui ou par non."),
			'Trial::funders.check' => s("Les financeurs ne sont pas enregistrés. Rechargez la page."),
			'Trial::funders.duplicate' => s("Deux financeurs de la liste ont le même nom."),
			'Trial::deadline.check' => s("Cette date n'est pas valide."),
			'Trial::deadline.required' => s("Les relances partent avant la date limite de saisie. Indiquez-la, ou ne relancez pas."),
			'Trial::reminder.check', 'Trial::anonymous.check' => s("Répondez par oui ou par non."),
			'Trial::reminderDays.check' => s("Indiquez un nombre entier de jours, de 1 à 365."),
			'Trial::reminderDays.passed' => s("La relance tomberait aujourd'hui ou avant. Choisissez moins de jours, reportez la date limite ou ne relancez pas."),
			'Trial::reminderDays.required' => s("Indiquez combien de jours avant la date limite part la relance."),
			'Trial::positions' => s("La liste a changé depuis que vous l'avez ouverte. Rechargez la page avant de la ranger."),
			'Trial::anonymous.started' => s("Les participants ont commencé leur saisie sous la promesse de l'anonymat. L'essai reste anonyme."),
			'Trial::start.check' => s("Ajoutez au moins une variété avant de démarrer l'essai."),
			'Trial::start.status' => s("Cet essai a déjà été démarré."),
			'Trial::start.participants' => s("Invitez au moins un participant avant de démarrer l'essai."),
			'Trial::delete.started' => s("Cet essai a été démarré, vous ne pouvez plus le supprimer. Rechargez la page."),
			'Trial::close.check' => s("Seul un essai en cours peut être clôturé."),
			'Trial::reopen.check' => s("Seul un essai clôturé peut être rouvert."),
			'Trial::reminderSubject.required' => s("Indiquez l'objet de l'e-mail."),
			'Trial::reminderSubject.check' => s("L'objet ne doit pas dépasser {value} caractères.", TrialSetting::REMINDER_SUBJECT_MAX),
			'Trial::reminderMessage.required' => s("Écrivez le message de la relance."),
			'Trial::reminderMessage.check' => s("Le message ne doit pas dépasser {value} caractères.", TrialSetting::REMINDER_MESSAGE_MAX),
			'Trial::reminderParticipants.none' => s("Aucune relance n'est partie, car les participants choisis ont déjà été relancés aujourd'hui ou n'ont plus d'adresse active."),
			'Trial::reminderParticipants.check' => s("Cochez au moins un participant qui n'a pas terminé."),

			'Funder::name.check' => s("Indiquez le nom du financeur, en {value} caractères au plus.", Funder::model()->getPropertyRange('name')[1]),
			'Funder::name.duplicate' => s("Ce financeur est déjà sur la liste."),
			'Funder::trial.check' => s("Cet essai n'existe plus."),
			'Funder::trial.max' => s("Un essai ne peut pas avoir plus de {value} financeurs.", TrialSetting::FUNDERS_MAX),

			'Variety::name.check' => s("Indiquez le nom de la variété, en 50 caractères au plus."),
			'Variety::name.duplicate' => s("Cette variété est déjà dans l'essai."),
			'Variety::trial.started' => s("L'essai est en cours, vous ne pouvez plus retirer ses variétés."),
			'Variety::trial.max' => s("Un essai ne peut pas avoir plus de {value} variétés.", TrialSetting::VARIETIES_MAX),
			'Variety::plant.missing' => s("L'espèce de cet essai n'est plus proposée dans la bibliothèque. Les variétés de l'essai restent, mais vous ne pouvez plus en ajouter."),

			'Variety::create.started', 'Criterion::create.started' => s("Cet essai a été démarré, vous ne pouvez plus y ajouter de variété ni de critère. Rechargez la page."),

			'Criterion::type.check' => s("Choisissez le type du critère."),
			'Criterion::name.check', 'Criterion::name.required' => s("Indiquez le nom du critère, en 50 caractères au plus."),
			'Criterion::name.duplicate' => s("L'essai a déjà un critère de ce nom."),
			'Criterion::unit.check' => s("L'unité ne doit pas dépasser 20 caractères."),
			'Criterion::yieldBasis.check', 'Criterion::yieldBasis.required' => s("Choisissez comment le rendement est calculé."),
			'Criterion::choices.count' => s("Proposez entre {min} et {max} choix.", ['min' => Criterion::CHOICES_MIN, 'max' => Criterion::CHOICES_MAX]),
			'Criterion::choices.duplicate' => s("Deux choix ont le même libellé. Modifiez-en un."),
			'CriterionChoice::name.check' => s("Écrivez chaque choix, en {value} caractères au plus.", \util\TextUi::number(CriterionChoice::model()->getPropertyRange('name')[1])),
			'Criterion::trial.closed' => s("L'essai est clôturé, vous ne pouvez plus retirer ses critères."),
			'Criterion::trial.max' => s("Un essai ne peut pas avoir plus de {value} critères, note globale comprise.", TrialSetting::CRITERIA_MAX),
			'Criterion::hasNote.check', 'Criterion::hasPhotos.check' => s("Répondez par oui ou par non."),
			'Criterion::proposed.empty' => s("Cochez au moins un critère."),
			'Criterion::proposed.carried' => s("L'essai a déjà les critères cochés."),
			'Criterion::proposed.check' => s("Ce critère n'est pas proposé pour cette espèce."),
			'Criterion::proposed.max' => ($options['value'] === 0) ?
				s("Un essai ne peut pas avoir plus de {value} critères, note globale comprise.", TrialSetting::CRITERIA_MAX) :
				p("Cet essai peut encore recevoir {value} critère, cochez-en moins.", "Cet essai peut encore recevoir {value} critères, cochez-en moins.", $options['value']),

			'Participant::user.empty' => s("Cochez au moins une personne à inviter."),
			'Participant::user.candidate' => fn(Trial $eTrial) => s("Une des personnes cochées n'est plus membre {of}. Rechargez la liste.", ['of' => \structure\StructureUi::getText($eTrial['community'], 'of')]),
			'Participant::user.duplicate' => s("Une des personnes cochées participe déjà à l'essai."),
			'Participant::trial.closed' => s("L'essai est clôturé, il n'accueille plus de participant."),
			'Participant::anonymous.check' => s("Répondez par oui ou par non."),
			'Participant::start.changed', 'Participant::decline.changed', 'Participant::finish.changed' => s("L'essai ou votre saisie a changé depuis que vous avez ouvert cette page. Rechargez-la pour continuer."),

			'Value::trial.closed', 'Photo::trial.closed', 'ParticipantVariety::trial.closed' => s("Cette saisie est fermée."),
			'Value::participant.deleted', 'Photo::participant.deleted', 'ParticipantVariety::participant.deleted' => s("Ce participant ne fait plus partie de l'essai."),
			'Value::participant.left' => s("Vous ne participez plus à cet essai."),
			'Value::criterion.deleted' => s("Un critère vient d'être retiré de l'essai. Les autres valeurs de cette variété sont enregistrées. Rechargez la page pour continuer."),
			'Photo::criterion.deleted' => s("Un critère vient d'être retiré de l'essai. Rechargez la page pour reprendre la saisie."),
			'Value::variety.trial' => s("Cette variété ne fait pas partie de l'essai."),
			'Value::variety.notGrown', 'Photo::variety.notGrown' => s("Cette variété est déclarée non cultivée. Indiquez qu'elle a été cultivée avant de la renseigner."),
			'Value::rating.check' => s("Choisissez une note de 1 à 5."),
			'Value::number.check' => s("Indiquez un nombre, avec {value} décimales au plus.", Value::model()->getPropertyDecimal('number')),
			'Value::number.max' => s("Indiquez un nombre plus petit."),
			'Value::weight.check' => s("Indiquez un poids en kg, sans valeur négative et avec {value} décimales au plus.", Value::model()->getPropertyDecimal('weight')),
			'Value::weight.max' => s("Indiquez un poids plus petit."),
			'Value::quantity.check' => s("Indiquez une quantité supérieure à 0, avec {value} décimales au plus.", Value::model()->getPropertyDecimal('quantity')),
			'Value::quantity.max' => s("Indiquez une quantité plus petite."),
			'Value::quantity.plants' => s("Indiquez un nombre entier de plants."),
			'Value::date.check' => s("Cette date n'est pas valide."),
			'Value::boolean.check' => s("Répondez par oui ou par non."),
			'Value::text.check', 'Value::note.check' => s("Écrivez 1000 caractères au plus."),
			'Value::choices.check' => s("Choisissez dans la liste."),
			'Value::choices.single' => s("Choisissez une seule réponse."),

			'Photo::variety.trial' => s("Cette variété ne fait pas partie de l'essai."),
			'Photo::criterion.photos' => s("Vous ne pouvez pas ajouter de photo à ce critère."),
			'Photo::hash.check', 'Photo::hash.owner' => s("Envoyez d'abord une photo."),
			'Photo::hash.used' => s("Cette photo est déjà posée."),
			'Photo::hash.max' => s("Vous pouvez poser {value} photos au plus par variété et par critère.", Photo::MAX),
			'Photo::caption.check' => s("La légende ne doit pas dépasser {value} caractères.", Photo::model()->getPropertyRange('caption')[1]),
			'Photo::takenAt.check' => s("Cette date n'est pas valide."),
			'Photo::takenAt.future' => s("La photo ne peut pas être prise dans le futur."),

			default => NULL

		};

	}

	public static function getSuccess(string $fqn, array $options = []): ?string {

		return match($fqn) {

			'Trial::created' => s("L'essai est créé. Ajoutez maintenant ses variétés."),
			'Trial::updated' => s("L'essai est enregistré."),
			'Trial::deleted' => s("L'essai est supprimé."),
			'Criterion::created' => s("Le critère est ajouté."),
			'Criterion::createdProposed' => p("Le critère est ajouté.", "Les {value} critères sont ajoutés.", $options['value']),
			'Trial::closed' => s("L'essai est clôturé. Les participants ne peuvent plus saisir."),
			'Trial::reopened' => s("L'essai est rouvert. Les participants peuvent de nouveau saisir."),
			'Trial::reminded' => s("La relance est envoyée."),
			'Trial::started' => s("L'essai est démarré. Les invitations partent dans les minutes qui viennent."),
			'Participant::created' => s("Les participants sont ajoutés à l'essai."),
			'Participant::deleted' => s("Le participant est retiré de l'essai, avec sa saisie."),
			'Participant::left' => s("Vous avez quitté l'essai."),
			'Participant::finished' => s("Votre essai est terminé. Merci pour votre saisie."),
			'Value::saved' => s("Votre saisie est enregistrée."),
			'Value::corrected' => s("La correction est enregistrée."),

			default => NULL

		};

	}

}
?>
