<?php
new Page()
	// L'index par besoin en texte, pour qu'un agent le lise en entier sans navigateur, à la place de la vue
	// agents de la page, qu'aucun contexte ne tient. Rendu à chaque lecture, il ne retarde jamais sur les fiches.
	//
	//   php framework/lime.php -e dev design/finder
	->cli('index', function($data) {

		$designUi = new \design\DesignUi();

		$families = $designUi->families();
		$entries = \design\FinderLib::getEntries($families, $designUi->getFinderRows(), $designUi->fiches());

		echo new \design\FinderUi()->getText($families, $entries);

	})
	// Le fichier du produit qui pose le plus le composant de chaque section qu'un écran pose, à lire quand on cherche
	// l'écran analogue : l'index lu en entier ne le porte pas, pour tenir sous FinderLib::LIMIT.
	//
	//   php framework/lime.php -e dev design/finder:screens
	->cli('screens', function($data) {

		$designUi = new \design\DesignUi();

		$families = $designUi->families();
		$entries = \design\FinderLib::getEntries($families, $designUi->getFinderRows(), $designUi->fiches());

		echo new \design\FinderUi()->getScreens(\design\FinderLib::getScreens($entries));

	});
?>
