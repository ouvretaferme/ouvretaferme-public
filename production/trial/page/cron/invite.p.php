<?php
/**
 * Envoie les invitations des participants d'un essai démarré, ou invités après son démarrage. Chaque
 * ligne se réserve avant son envoi (`ParticipantLib::invite()`) : deux passes qui se chevauchent
 * n'envoient pas deux fois le même e-mail.
 */
new Page()
	->cron('index', function($data) {

		\trial\ParticipantLib::inviteAll();

	}, interval: '*/5 * * * *');
?>
