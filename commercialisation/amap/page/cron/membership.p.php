<?php
new Page()
	// Chaque geste sous sa garde : celui qui échoue se journalise, et les suivants se jouent la même nuit.
	->cron('expire', function($data) {

		\structure\StructureLib::runIsolated('amap/cron/membership:expire: memberships', fn() => \amap\MembershipLib::expire());

		// Dans le même passage de minuit : une demande non confirmée expire comme une adhésion, et une
		// ligne de crontab de plus ne servirait qu'à la même heure.
		\structure\StructureLib::runIsolated('amap/cron/membership:expire: unconfirmed requests', fn() => \amap\MembershipRequestLib::purgeUnconfirmed());

		// Dans une AMAP fermée, le producteur qui a livré son dernier panier la quitte le lendemain, et
		// l'AMAP est finie quand le dernier l'a fait, le même jour qu'une adhésion qui n'a plus de quoi
		// servir : la même passe, pour la même raison.
		\structure\StructureLib::runIsolated('amap/cron/membership:expire: idle producers', fn() => \amap\CloseLib::archiveIdleAll());
		\structure\StructureLib::runIsolated('amap/cron/membership:expire: closed AMAPs', fn() => \amap\CloseLib::finishAll());

	}, interval: '0 0 * * *')
	->cron('remind', function($data) {

		\amap\MembershipLib::remind();

	}, interval: '0 8 * * *');
?>
