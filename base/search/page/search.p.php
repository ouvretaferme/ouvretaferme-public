<?php
/**
 * « Chercher une page » : la feuille ou la page des écrans trouvés, puis les résultats de chaque lettre tapée
 * ensuite. Les deux routes lisent en GET et n'écrivent rien.
 *
 * Elles s'ouvrent à `canRead()`, comme l'accueil, et ne rendent que ce que le menu du lecteur lui ouvre : la
 * liste vient des mêmes règles (`SearchUi::getEntries()`). Une structure sans recherche, un groupe, un réseau
 * ou une AMAP, est refusée par le prédicat qui retire aussi la loupe et le champ (`SearchSetting::isEnabled()`).
 *
 * Rechargée hors ajax, l'adresse rend la page sous le gabarit d'une ferme, avec son menu : elle se partage et
 * se retrouve au retour d'un résultat.
 */
$find = function($data) {

	$data->eStructure = $data->e;

	if(\search\SearchSetting::isEnabled($data->eStructure) === FALSE) {
		throw new NotExpectedAction('Search is closed for this structure');
	}

	$data->query = \search\SearchLib::getQuery(GET('q'));
	// Le texte tel que le champ l'a envoyé, que la liste rend pour qu'Entrée la reconnaisse (`SearchUi::getResults()`) :
	// lu par une fonction, que `GET()` ne coupe pas comme il coupe une chaîne
	$data->received = GET('q', fn($value) => is_string($value), '');

	// « Voir les N autres » redemande la liste entière ; sans lui, la liste s'arrête à `SearchSetting::RESULTS_FIRST`
	$data->all = GET('all', 'bool');

	// Les ressources d'aide ne se lisent que pour un texte qui porte un mot, et sur le réseau des tutoriels ouvert aux
	// formations : sans lui, /tutoriels et /faq n'existent pas, et la recherche n'y mène pas. Le réseau seul se lit pour
	// tout texte, une fois par lettre : « Questions fréquentes » sort sous « rien trouvé », un mot ou non
	$data->cLesson = new Collection();
	$data->cFaq = new Collection();
	$data->excerpts = [];
	$data->hasFaq = FALSE;

	if($data->query === '') {
		return;
	}

	$eStructureTutorial = \learning\CourseLib::getTutorialCommunity();

	$data->hasFaq = $eStructureTutorial->notEmpty();

	if(\search\SearchLib::hasWord($data->query)) {

		$data->cLesson = \learning\LessonLib::getWrittenTutorial($eStructureTutorial, \search\SearchSetting::$courseBuild);
		\learning\LessonLib::fillFeature($data->cLesson);

		$data->cFaq = \learning\FaqLib::getPublishedQuestionsByCommunity($eStructureTutorial);
		// Le texte des blocs se lit par un `LIKE '%…%'`, qu'aucun index ne sert : la lecture parcourt les blocs de
		// leçon des formations retenues, bornés par le réseau des tutoriels, et c'est la requête que la recherche de
		// /tutoriels et de /aide envoie
		$data->excerpts = \learning\LessonLib::getExcerpts($data->cLesson, $data->query);

	}

};

new \structure\StructurePage()
	->read('/ferme/{id}/chercher', function($data) use($find) {

		$find($data);

		// Une adresse redessinée (retour arrière, rechargement après un geste) porte `x-requested-history`, comme
		// `Root::buildAjaxScroll()` le lit : elle rend la page et non la feuille. Rendue en feuille, la feuille s'ouvrait
		// sur l'écran quitté, champ du pied vide, et `SearchField.shown()` la refermait aussitôt sur la mauvaise adresse.
		if(
			Route::getRequestedWith() !== 'ajax' or
			server_exists('HTTP_X_REQUESTED_HISTORY')
		) {
			throw new ViewAction($data, ':page');
		}

		throw new ViewAction($data);

	})
	->read('query', function($data) use($find) {

		$find($data);

		throw new ViewAction($data);

	});
?>
