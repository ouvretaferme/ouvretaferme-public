<?php
/**
 * Le rappel d'une date, chaque matin, aux personnes confirmées dont la date commence dans un ou deux
 * jours (`DateEnrollmentLib::remind()`). Deux matins pour une date : le second rattrape un passage
 * manqué, et la ligne déjà rappelée n'en reçoit pas un second. Une personne qui n'a pas
 * encore reçu le lien, qu'il reste à poser ou qu'il soit posé sans lui être parti
 * (`DateEnrollment::isLinkAwaited()`), est rappelée quand même : l'e-mail dit que le lien suit sans le
 * montrer. La passe de 9 h le rejoue, pour les personnes que celle de 7 h 30 n'a pas rappelées : une
 * passe tombée la veille d'une date n'a plus de matin suivant.
 *
 * L'invitation à donner son avis, chaque matin, aux personnes confirmées d'une date terminée la
 * veille ou l'avant-veille (`DateEnrollmentLib::invite()`, lot L15c), sur le même principe. Jamais
 * lancée à la main en dev : elle balaie toute la base.
 *
 * La nuit, les inscriptions parties payer sans paiement perdent leur lien au bout d'un jour, et
 * s'effacent avec leur vente au bout de deux (`DateEnrollmentLib::purgePaying()`), puis celles des
 * dates d'un réseau finies depuis `LearningSetting::ANONYMIZE_YEARS` ans s'anonymisent
 * (`DateEnrollmentLib::anonymizeAll()`), les
 * diagnostics du même âge qu'aucune inscription ne garde s'effacent (`DiagnosticLib::purgeAnonymized()`),
 * puis les feuilles d'émargement déposées de ces dates (`DateSheetLib::purgeAnonymized()`), et leurs
 * signatures électroniques avec leur journal (`DateSignatureLib::purgeAnonymized()`). Les passes
 * partagent la même ligne de la crontab, qu'une passe de plus ferait bouger sur le serveur.
 */
new Page()
	->cron('remind', function($data) {

		if(\learning\LearningSetting::isActiveAnywhere() === FALSE) {
			return;
		}

		\learning\DateEnrollmentLib::remind();

	}, interval: '30 7 * * *')
	->cron('invite', function($data) {

		if(\learning\LearningSetting::isActiveAnywhere() === FALSE) {
			return;
		}

		\learning\DateEnrollmentLib::invite(\learning\DateEnrollmentLib::getReviewable());
		\learning\DateEnrollmentLib::remind();

	}, interval: '0 9 * * *')
	->cron('purgePaying', function($data) {

		if(\learning\LearningSetting::isActiveAnywhere() === FALSE) {
			return;
		}

		\learning\DateEnrollmentLib::purgePaying();
		\learning\DateEnrollmentLib::anonymizeAll();
		\learning\DiagnosticLib::purgeAnonymized();
		\learning\DateSheetLib::purgeAnonymized();
		\learning\DateSignatureLib::purgeAnonymized();

	}, interval: '15 4 * * *');
?>
