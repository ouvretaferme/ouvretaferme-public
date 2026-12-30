<?php
/**
 * La veille technique (`security\SoftwareWatchLib`), chaque heure sur le salon de sécurité.
 *
 * Le message ne part que pour un constat critique ou élevé apparu depuis la veille et pas encore
 * parti : une version de sécurité ou une annonce d'éditeur se dit dans l'heure, et une seule fois.
 * Le lundi à 9 h, il reprend tout ce qui reste ouvert, classé par niveau, et il part même quand
 * rien n'est ouvert : un lundi sans message dit que la veille ne tourne plus. Le détail, faille par
 * faille, se lit par `php framework/lime.php -e prod security/software`.
 */
new Page()
	->cron('index', function($data) {

		$weekly = (date('N G', \Clock::timestamp()) === '1 9');

		['findings' => $findings, 'unread' => $unread, 'accepted' => $accepted] = \security\SoftwareWatchLib::check();

		$new = \security\SoftwareWatchLib::markSent(\security\SoftwareWatchLib::getNew($findings, date('Y-m-d', strtotime(\Clock::date().' - 1 day'))));

		if($weekly === FALSE) {

			if($new === []) {
				return;
			}

			$findings = $new;

		}

		$embeds = \security\SoftwareWatchLib::getEmbeds($findings, $unread, $accepted, $weekly);

		if($embeds === []) {
			$embeds[] = ['title' => 'Rien à signaler', 'color' => 3066993, 'description' => 'Aucune faille corrigée en attente, aucune fin de support proche, aucun retrait annoncé.'];
		}

		\communication\TeamChannelLib::send(
			$weekly ? '🛡️ **Veille technique** · le point du lundi' : '🛡️ **Veille technique** · nouveau',
			$embeds,
			\communication\TeamChannelLib::SECURITY
		);

	}, interval: '17 * * * *');
?>
