<?php
/**
 * L'adresse de l'ancienne candidature à l'essai de l'outil AMAP : la création est ouverte à tous depuis le 2026-12-27,
 * et un lien gardé dans un message mène à elle.
 */
new Page(fn() => \user\ConnectionLib::checkLogged())
	->get(['index', 'create'], fn($data) => throw new PermanentRedirectAction('/demarrer/amap'));
?>
