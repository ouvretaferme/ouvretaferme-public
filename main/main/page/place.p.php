<?php
// L'annuaire des entreprises limite l'adresse du serveur, partagée par tout le site : les recherches d'un visiteur sans
// compte se comptent, et celle de trop répond comme un numéro introuvable, que le formulaire laisse saisir à la main
$acceptCompany = fn(): bool => (\user\ConnectionLib::isLogged() or \user\ThrottleLib::acceptPlace());

new Page()
	->post('citiesByName', function($data) {

		$query = POST('query');
		$eStructure = \structure\StructureLib::getById(POST('structure'))->validate('canWrite');

		$data->locations = \main\PlaceLib::searchCitiesByName($eStructure, $query);

		throw new ViewAction($data);

	})
	->post('addressesByName', function($data) {

		$query = POST('query');
		$eStructure = \structure\StructureLib::getById(POST('structure'))->validate('canWrite');

		$data->addresses = \main\PlaceLib::searchAddressesByName($eStructure, $query);

		throw new ViewAction($data);

	})
	->post('citiesByLngLat', function($data) {

		\user\ConnectionLib::checkLogged();

		$lngLat = [POST('lng', '?float'), POST('lat', '?float')];

		if($lngLat[0] === NULL or $lngLat[1] === NULL or abs($lngLat[0]) > 180 or abs($lngLat[1]) > 90) {
			throw new NotExpectedAction('Invalid point');
		}

		throw new JsonAction([
			'city' => \main\PlaceLib::searchCityByLngLat($lngLat)
		]);

	})
	->post('altitudeByLngLat', function($data) {

		\user\ConnectionLib::checkLogged();

		$lngLat = [POST('lng', '?float'), POST('lat', '?float')];

		if($lngLat[0] === NULL or $lngLat[1] === NULL or abs($lngLat[0]) > 180 or abs($lngLat[1]) > 90) {
			throw new NotExpectedAction('Invalid point');
		}

		throw new JsonAction([
			'altitude' => \main\PlaceLib::searchAltitudeByLngLat($lngLat)
		]);

	})
	->get('siret', function($data) use($acceptCompany) {

		$siret = $acceptCompany() ? \structure\StructureLib::getSiretApi(GET('siret')) : NULL;

		if($siret !== NULL) {
			// Le SIRET rendu est celui demandé, que readCompanyApi() compare à l'établissement trouvé : ses neuf premiers chiffres font le SIREN sans dépendre d'un autre champ de l'annuaire
			$siret['vatNumber'] = \main\PlaceLib::getVatNumberBySiren(substr($siret['siret'], 0, 9));
		}

		throw new JsonAction(['result' => $siret]);

	})
	->get('siren', function($data) use($acceptCompany) {

		$siret = $acceptCompany() ? \structure\StructureLib::getSirenApi(GET('siren')) : NULL;

		throw new JsonAction(['result' => $siret]);

	});
?>
