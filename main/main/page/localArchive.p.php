<?php
new Page(function($data) {

	if(LIME_ENV !== ENV_DEV) {
		throw new Exception('main/localArchive ne tourne que sur une installation de dev.');
	}

})
	// L'installation qui ne contient que la structure d'une archive de portabilité (\main\LocalArchiveLib), dans l'ordre
	// où docker/install.sh --archive la joue :
	//
	//   php framework/lime.php -e dev main/localArchive:empty write=1
	//       retire la démonstration du dump qui vient d'être chargé, sans write=1 ne fait rien
	//   (commune.sql chargé dans la base commune)
	//   php framework/lime.php -e dev main/localArchive:base
	//       imprime le nom de la base de la structure, où charger structure.sql
	//   php framework/lime.php -e dev main/localArchive
	//       nomme le compte de l'administrateur de la structure ; write=1 lui tire un mot de passe s'il n'en a pas,
	//       write=1 new=1 en tire un autre
	//
	// Outil permanent, hors de page/configure/ pour être publié avec install.sh. Refusé hors du dev : il vide la base
	// et imprime un mot de passe en clair.
	->cli('empty', function($data) {

		if(GET('write') !== '1') {
			echo "A JOUER\n";
			return;
		}

		foreach(\main\LocalArchiveLib::empty() as $table) {
			echo 'Table gardée telle quelle, aucun module ne la décrit : '.$table."\n";
		}

		echo "Démonstration retirée\n";

	})
	->cli('base', function($data) {

		echo \structure\StructureSetting::getDatabaseName(\main\LocalArchiveLib::getStructure())."\n";

	})
	->cli('index', function($data) {

		$eUser = \main\LocalArchiveLib::getUser(\main\LocalArchiveLib::getStructure());
		$eUserAuth = \main\LocalArchiveLib::getAuth($eUser);

		echo 'Compte : '.($eUser['firstName'] === NULL ? '' : $eUser['firstName'].' ').$eUser['lastName'].", le premier administrateur de la structure dans l'archive\n";

		if(
			GET('write') === '1' and
			($eUserAuth->empty() or GET('new') === '1')
		) {
			$password = \main\LocalArchiveLib::draw($eUser);
			$eUserAuth = \main\LocalArchiveLib::getAuth($eUser);
		} else if($eUserAuth->empty()) {
			echo "Ce compte n'a pas encore de mot de passe : relancez cette commande avec write=1 pour en tirer un\n";
			return;
		} else {
			$password = NULL;
		}

		echo 'Identifiant : '.$eUserAuth['login']."\n";

		if($eUserAuth['login'] === \main\LocalArchiveLib::getInventedEmail($eUser)) {
			echo "Cette adresse est inventée, l'archive ne contient pas celle du compte : remplacez-la par la vôtre dans les réglages du compte\n";
		}

		if($password === NULL) {
			echo "Mot de passe : celui tiré au premier passage de ce script\n";
		} else {
			echo 'Mot de passe : '.$password."\n";
		}

	});
?>
