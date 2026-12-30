<?php
/**
 * Le catalogue : les formations publiées de l'équipe Ouvretaferme et celles des réseaux que l'équipe
 * y a acceptées, rangées par thématique.
 *
 * Il s'ouvre sans compte. Le visiteur y voit aussi les formations réservées aux comptes, avec leur
 * cadenas : leur carte le mène à la fiche, qui le dit à son tour avant le bouton de connexion. Le
 * compte connecté y lit en plus où il en est de chacune.
 *
 * La recherche et les filtres de mode, de thématique, de sous-thématique et de niveau passent par l'adresse : un catalogue
 * filtré se partage et se recharge tel quel.
 *
 * Deux onglets (planche catalogue-attractif v3) : Formations, ouvert par défaut, et Prochaines dates
 * (`tab=dates`), l'agenda des formations datées, qui ne paraît que si une formation du catalogue a
 * une date à venir. Les filtres valent pour les deux, et l'adresse garde l'onglet.
 */
new Page(function($data) {

		if(\learning\LearningSetting::$active === FALSE) {
			throw new NotExistsAction();
		}

	})
	->get('/formations', function($data) {

		$eUser = \user\ConnectionLib::getOnline();

		$data->cTheme = \learning\ThemeLib::getAll();
		$data->cLevel = \learning\LevelLib::getAll();

		$eTheme = $data->cTheme->offsetExists(GET('theme', 'int')) ? $data->cTheme[GET('theme', 'int')] : new \learning\Theme();
		$eLevel = $data->cLevel->offsetExists(GET('level', 'int')) ? $data->cLevel[GET('level', 'int')] : new \learning\Level();

		// Une sous-thématique ne vaut que sous sa thématique : celle d'une autre, que l'adresse garde
		// quand la liste des thématiques renvoie le formulaire, est ignorée. Changer de thématique
		// vide donc le filtre de sous-thématique, sans script.
		$data->cSubtheme = \learning\SubthemeLib::getByTheme($eTheme);
		$eSubtheme = $data->cSubtheme->offsetExists(GET('subtheme', 'int')) ? $data->cSubtheme[GET('subtheme', 'int')] : new \learning\Subtheme();

		$cCourse = \learning\CourseLib::getCatalog();

		$data->catalog = $cCourse->count();

		// Les compteurs se posent sur tout le catalogue, avant les filtres : l'onglet Prochaines dates
		// paraît dès qu'une formation du catalogue a une date à venir, qu'un filtre la garde ou non,
		// pour que la barre d'onglets ne disparaisse pas sous un filtre.
		\learning\CourseLib::fillCounts($cCourse);

		// Les dates comptées comme l'agenda les montre, celles en pause écartées : l'onglet ne paraît jamais vide.
		$data->hasAgenda = \learning\DateLib::getAgenda($cCourse)->notEmpty();
		$data->tab = ($data->hasAgenda and GET('tab') === 'dates') ? 'dates' : 'formations';

		$text = mb_substr(trim(GET('search')), 0, \learning\CourseLib::SEARCH_LENGTH);

		$words = \learning\CourseLib::getSearchWords($text);

		$data->search = new \Search([
			'tab' => ($data->tab === 'dates') ? $data->tab : NULL,
			'search' => $text,
			'type' => GET('type', array_keys(\learning\CourseLib::SEARCH_TYPES)),
			'theme' => $eTheme,
			'subtheme' => $eSubtheme,
			'level' => $eLevel
		]);

		$data->isFiltered = $data->search->notEmpty(['tab']);

		// Une formation sans thématique, ou sans niveau, ce qu'une formation publiée a le droit d'être, n'entre dans
		// aucune sélection : elle ne paraît que sous « Tous ».
		$cCourse = $cCourse->find(fn(\learning\Course $eCourse) => (
			($eTheme->empty() or $eCourse['theme']->is($eTheme)) and
			($eLevel->empty() or $eCourse['level']->is($eLevel)) and
			($eSubtheme->empty() or $eCourse['subtheme']->is($eSubtheme)) and
			$eCourse->isFound($words, $data->search->get('type'))
		));

		$data->courses = $cCourse->count();
		$data->isLogged = $eUser->notEmpty();

		// Une formation trouvée par le lieu d'une date ne montre ici que cette date
		$cDateAgenda = \learning\DateLib::getAgenda($cCourse)->find(fn(\learning\Date $eDate) => $eDate->isFound($words, $data->search->get('type')));

		$data->dates = $cDateAgenda->count();

		if($data->tab === 'dates') {

			// L'agenda s'arrête à la fin du mois suivant, le reste derrière « Voir les autres dates ».
			// Quand rien ne tombe avant, il montre tout plutôt qu'un onglet vide et un bouton.
			$bound = date('Y-m-01', \Clock::shift('first day of +2 months'));

			$cDateShown = GET('all', 'bool')
				? $cDateAgenda
				: $cDateAgenda->find(fn(\learning\Date $eDate) => $eDate['startAt'] < $bound);

			if($cDateShown->empty()) {
				$cDateShown = $cDateAgenda;
			}

			foreach($cDateShown as $eDate) {
				\learning\DateEnrollmentLib::fillPublicUrl($eDate['course'], new Collection([$eDate]));
			}

			$data->ccDateMonth = \learning\DateLib::groupByMonth($cDateShown);
			$data->datesRemaining = $data->dates - $cDateShown->count();

			throw new ViewAction($data);

		}

		\learning\ProgressLib::fillDone($eUser, $cCourse);

		// Sans filtre, « Premiers pas » ouvre la page, dans l'ordre où l'équipe les a choisies, et
		// chaque rangée de thématique montre trois formations qui n'en sont pas. « Voir les N
		// formations » compte la thématique entière, celles de « Premiers pas » comprises : c'est ce
		// que montre la thématique filtrée, où plus rien n'est tronqué.
		if($data->isFiltered) {
			$data->cCourseFeatured = new \Collection();
			$cCourseRows = $cCourse;
		} else {
			$data->cCourseFeatured = $cCourse->find(fn(\learning\Course $eCourse) => $eCourse['featured'])->sort(['featuredAt' => SORT_ASC, 'id' => SORT_ASC]);
			$cCourseRows = $cCourse->find(fn(\learning\Course $eCourse) => $eCourse['featured'] === FALSE);
		}

		$data->cThemeCatalog = \learning\CourseLib::groupByTheme($cCourseRows, $data->cTheme);

		foreach($data->cThemeCatalog as $eTheme) {

			$eTheme['courses'] = $cCourse->find(fn(\learning\Course $eCourse) => $eCourse['theme']->is($eTheme))->count();
			$eTheme['more'] = ($data->isFiltered === FALSE and $eTheme['cCourse']->count() > \learning\CourseLib::CATALOG_ROW);

			if($eTheme['more']) {
				$eTheme['cCourse'] = $eTheme['cCourse']->slice(0, \learning\CourseLib::CATALOG_ROW);
			}

		}

		throw new ViewAction($data);

	})
	/**
	 * Comment les avis sont publiés (D111-17), liée depuis la mention de chaque fiche. Ouverte sans
	 * compte, comme le catalogue.
	 */
	->get('/formations/avis', function($data) {

		throw new ViewAction($data);

	});
?>
