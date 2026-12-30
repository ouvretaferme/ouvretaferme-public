<?php
// La vue et le texte où cherche le champ « Trouver un composant », que le sommaire porte sur chaque page lue par un
// humain : un agent lit la page entière, sans bascule ni champ.
$designReading = function($data): void {

	$data->view = GET('vue', [\design\DesignUi::PREVIEW, \design\DesignUi::DESCRIPTION], \design\DesignUi::PREVIEW);
	$data->search = [];

	if($data->forAgents === FALSE) {
		$designUi = new \design\DesignUi();
		$fiches = $designUi->fiches();
		$families = $designUi->families();
		$data->search = \design\FinderLib::getSearch(\design\FinderLib::getEntries($families, $designUi->getFinderRows(), $fiches), $fiches, $families);
	}

};

new Page(function($data) {

	// Réservée à l'équipe ; la communauté en lit les composants dans Construire (`/communaute/construire/design`).
	if(\design\DesignLib::canRead(LIME_ENV, $data->eUserOnline, \user\ConnectionLib::isSuper()) === FALSE) {
		\user\ConnectionLib::checkLogged();
		throw new RedirectAction(Lime::getUrl());
	}

	// La base des liens est un état de la classe, que Construire pose pour ses propres pages.
	\design\NavigationUi::setBase('');

})
	->get('/design/', function($data) use ($designReading) {

		$data->forDev = get_exists('dev');
		$data->forTests = get_exists('tests');
		// L'onglet d'un package fermé dont la clé est dans l'adresse, sous la garde de la page entière
		$data->extraTab = array_find(array_keys(\design\DesignUi::getExtraTabs()), fn(string $key) => get_exists($key));

		$data->forAgents = ($data->forDev or $data->extraTab !== NULL) ? NULL : get_exists('agents');
		$data->section = GET('section');
		// La page entière d'un coup, pour qui la mesure sans la faire défiler (`widths.js`)
		$data->deferred = (get_exists('tout') === FALSE);

		if($data->section !== '') {

			$redirect = new \design\DesignUi()->getSectionRedirect($data->section, $data->forAgents === TRUE, TRUE);

			if($redirect !== NULL) {
				throw new RedirectAction($redirect);
			}

		}

		if($data->forTests) {
			$data->decorStructures = \design\DecorLib::getStructures();
			$data->decorUsers = \design\DecorLib::getUsers();
		}

		// Les onglets de l'équipe ne sont pas des pages de composants
		if($data->forDev === FALSE and $data->extraTab === NULL and $data->forTests === FALSE) {
			$designReading($data);
		}

		throw new ViewAction($data);

	})
	->get('/design/famille', function($data) {

		$data->family = GET('cle');
		$data->view = GET('vue', [\design\DesignUi::PREVIEW, \design\DesignUi::DESCRIPTION], \design\DesignUi::PREVIEW);

		if(new \design\DesignUi()->hasFamily($data->family) === FALSE) {
			throw new NotExistsAction();
		}

		throw new ViewAction($data);

	})
	->get('/design/abonnements', function($data) use ($designReading) {

		$data->forAgents = get_exists('agents');
		$designReading($data);

		throw new ViewAction($data);

	})
	->get('/design/web-mobile', function($data) use ($designReading) {

		$data->forAgents = get_exists('agents');
		$designReading($data);

		throw new ViewAction($data);

	});

?>
