<?php

new AdaptativeView('/design/', function($data, BaseTemplate $t) {

	if($data->forDev) {

		$t->title = s("Travailler avec les agents");
		$t->header = \design\NavigationUi::getHeader($t->title, \design\NavigationUi::DEV);

		echo new \design\DevUi()->all();

	} else if($data->extraTab !== NULL) {

		$t->title = \design\DesignUi::getExtraTabs()[$data->extraTab];
		$t->header = \design\NavigationUi::getHeader($t->title, '/?'.$data->extraTab);

		echo \design\DesignUi::getExtraPanel($data->extraTab);

	} else if($data->forTests) {

		$t->title = s("Le décor des tests");
		$t->header = \design\NavigationUi::getHeader($t->title, \design\NavigationUi::TESTS, $data->forAgents);

		echo new \design\DecorUi()->all($data->decorStructures, $data->decorUsers, $data->forAgents);

	} else if($data->section !== '') {

		$designUi = new \design\DesignUi();

		$t->title = $designUi->getSectionTitle($data->section);
		$t->header = \design\NavigationUi::getHeader($t->title, '/', $data->forAgents, $data->section);

		echo $data->forAgents ? $designUi->one($data->section, TRUE) : $designUi->one($data->section, view: $data->view, search: $data->search);

	} else {

		$t->title = s("Design system de {siteName}");

		// Un agent lit la page sans script : il la reçoit entière, sans bascule ni chargement à l'approche.
		if($data->forAgents) {
			$t->header = \design\NavigationUi::getHeader($t->title, '/', TRUE);
			echo new \design\DesignUi()->all(TRUE);
		} else {
			$t->header = \design\NavigationUi::getHeader($t->title, '/', FALSE);
			echo new \design\DesignUi()->all(FALSE, view: $data->view, deferred: $data->deferred, search: $data->search);
		}

	}

});

new JsonView('/design/famille', function($data, AjaxTemplate $t) {

	$t->qs('[data-design-family="'.$data->family.'"]')->innerHtml(new \design\DesignUi()->family($data->family, $data->view));

});

new AdaptativeView('/design/abonnements', function($data, BaseTemplate $t) {

	$t->title = s("Abonnements");
	$t->header = \design\NavigationUi::getHeader($t->title, \design\NavigationUi::SUBSCRIPTIONS, $data->forAgents);

	echo $data->forAgents ? new \design\DesignUi()->all(TRUE, \design\NavigationUi::SUBSCRIPTIONS) : new \design\DesignUi()->all(FALSE, \design\NavigationUi::SUBSCRIPTIONS, view: $data->view, search: $data->search);

});

new AdaptativeView('/design/web-mobile', function($data, BaseTemplate $t) {

	$t->title = s("Web mobile");
	$t->header = \design\NavigationUi::getHeader($t->title, \design\NavigationUi::WEB_MOBILE, $data->forAgents);

	echo $data->forAgents ? new \design\DesignUi()->all(TRUE, \design\NavigationUi::WEB_MOBILE) : new \design\DesignUi()->all(FALSE, \design\NavigationUi::WEB_MOBILE, view: $data->view, search: $data->search);

});
