<?php
namespace trial;

class MailUi {

	/**
	 * L'invitation d'un participant, une fois l'essai démarré. Le nom de l'essai, du groupe et de son
	 * auteur viennent de ce que l'équipe a saisi : ils passent tous par encode(). Le nom de l'auteur
	 * ne finit pas la phrase, il peut finir lui-même par un point (« Ariane I. »).
	 */
	public function getInvitation(Participant $eParticipant, \user\User $eUserAuthor): array {

		$eTrial = $eParticipant['trial'];

		// Le nom du groupe ne s'accorde pas : il suit « réseau » ou « groupe », qui portent l'article.
		$values = [
			'trial' => $eTrial['name'],
			'community' => $eTrial['community']['name'],
		];

		$title = $eTrial['community']->isNetwork() ?
			s("Invitation à l'essai {trial} du réseau {community}", $values) :
			s("Invitation à l'essai {trial} du groupe {community}", $values);

		$content = '<p>'.s("Bonjour {value},", $eParticipant['user']->getName()).'</p>';

		$content .= '<p>';
			$content .= $eUserAuthor->empty() ?
				s("Vous avez une invitation à participer à l'essai variétal {trial}.", ['trial' => encode($eTrial['name'])]) :
				s("{author} a créé l'essai variétal {trial} et vous invite à y participer.", ['trial' => encode($eTrial['name']), 'author' => $eUserAuthor->getName()]);
			$content .= ' '.s("L'essai vous attend dans votre compte de Ouvretaferme.");
		$content .= '</p>';

		$content .= '<p>'.s("Chaque valeur est enregistrée dès que vous la saisissez, vous pouvez y revenir autant de fois que vous voulez.").'</p>';

		$content .= '<p>'.($eTrial['anonymous'] ?
			ParticipantUi::getAnonymousNotice().' '.ParticipantUi::getTeamNotice($eTrial) :
			ParticipantUi::getTeamNotice($eTrial).' '.ParticipantUi::getResultsNotice($eTrial)
		).'</p>';

		return \main\MailSoftwareUi::format(
			$title,
			$content,
			heroTitle: encode($title),
			facts: ($eTrial['deadline'] === NULL) ? NULL : self::getDeadlineFact($eTrial),
			buttonLabel: s("Participer à l'essai"),
			buttonUrl: \Lime::getUrl().ParticipantUi::urlEntry($eTrial),
			footer: FALSE
		);

	}

	/**
	 * Le texte de Ouvretaferme d'une relance : celui de la relance automatique, et celui dont repart
	 * le panneau de l'équipe.
	 */
	public static function getReminderSubject(Trial $eTrial): string {
		return s("L'essai {trial} attend encore vos notes", ['trial' => $eTrial['name']]);
	}

	public static function getReminderMessage(Trial $eTrial): string {

		$message = s("Votre saisie de l'essai n'est pas terminée. Quand chaque variété est remplie, terminez-la par « J'ai terminé mon essai ».");

		if($eTrial['deadline'] !== NULL) {
			$message .= ' '.s("Il vous reste jusqu'au {value}.", \util\DateUi::numeric($eTrial['deadline']));
		}

		return $message;

	}

	/**
	 * La relance d'un participant. L'objet et le message sont ceux que l'équipe a écrits pour cet
	 * envoi (`$eTrialSent`), ou ceux de Ouvretaferme : du texte brut dans les deux cas, encodé ici.
	 * Autour, la salutation, l'avancement et le bouton ne changent pas.
	 */
	public function getReminder(Participant $eParticipant, Trial $eTrial, Trial $eTrialSent): array {

		if($eTrialSent->empty()) {
			$subject = self::getReminderSubject($eTrial);
			$message = self::getReminderMessage($eTrial);
		} else {
			$subject = $eTrialSent['reminderSubject'];
			$message = $eTrialSent['reminderMessage'];
		}

		$content = '<p>'.s("Bonjour {value},", $eParticipant['user']->getName()).'</p>';
		$content .= '<p>'.\util\TextUi::multiline($message).'</p>';

		$facts = [
			s("Variétés renseignées") => $eParticipant['varietiesFilled'].' / '.$eTrial['varieties'],
		];

		if($eTrial['deadline'] !== NULL) {
			$facts += self::getDeadlineFact($eTrial);
		}

		return \main\MailSoftwareUi::format(
			$subject,
			$content,
			heroTitle: encode($subject),
			facts: $facts,
			buttonLabel: s("Participer à l'essai"),
			buttonUrl: \Lime::getUrl().ParticipantUi::urlEntry($eTrial),
			asideTitle: s("Vous ne cultivez pas {plant} cette saison ?", ['plant' => self::getPlantPartitive($eTrial['plant'])]),
			asideText: $eParticipant->isStarted() ?
				s("Choisissez « Quitter l'essai » dans votre saisie, vous ne recevrez plus de relance. Vos valeurs seront effacées.") :
				s("Choisissez « Ne pas participer » en ouvrant l'essai, vous ne recevrez plus de relance."),
			footer: FALSE
		);

	}

	protected static function getDeadlineFact(Trial $eTrial): array {
		return [s("À remplir avant le") => \util\DateUi::numeric($eTrial['deadline'])];
	}

	/**
	 * « de tomate », « d'ail » : une espèce sans article écrit. Une initiale en voyelle s'élide ; un h ne s'élide pas, le
	 * nom ne disant pas s'il est muet ou aspiré.
	 */
	protected static function getPlantPartitive(\reference\Plant $ePlant): string {

		$name = mb_strtolower(mb_substr($ePlant['name'], 0, 1)).mb_substr($ePlant['name'], 1);

		if(preg_match('/^[aeiouyàâäéèêëîïôöùûüœæ]/u', $name) === 1) {
			return s("d'{plant}", ['plant' => encode($name)]);
		}

		return s("de {plant}", ['plant' => encode($name)]);

	}

}
?>
