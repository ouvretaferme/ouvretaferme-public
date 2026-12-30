<?php
/**
 * Relance les participants qui n'ont pas terminé, le nombre de jours choisi pour l'essai avant la date
 * limite, sur les essais dont la relance automatique est allumée. Une fois par jour
 * suffit, la règle portant sur des jours ; chaque relance se réserve avant son envoi
 * (`ParticipantLib::remind()`), donc une passe rejouée le même jour n'envoie rien de plus.
 */
new Page()
	->cron('index', function($data) {

		\trial\TrialLib::remindAll();

	}, interval: '45 7 * * *');
?>
