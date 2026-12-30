<?php
/**
 * La racine du domaine des réseaux, reseau.<domaine>, que le vhost réécrit en /reseau/…
 *
 * `/{fqn}` est la page du réseau quand il propose au moins une date à venir d'une formation publiée, ou
 * qu'il a publié un essai variétal : le bandeau, « Prochaines formations », les essais publics, puis l'accès
 * aux relevés de prix s'il a une collecte ouverte au public, et l'accès à ses questions fréquentes s'il en a
 * publié. C'est la première dépendance de `base/structure` vers les packages `learning` et `trial` dans une
 * vue : la liste des dates est lue ici et rendue par `learning\DatePublicUi`, celle des essais par
 * `trial\TrialPublicUi`, comme la carte des relevés vient de `quotation`.
 *
 * Sans date à venir ni essai public, `/{fqn}` mène aux relevés de prix du réseau quand il les tient, en 302
 * et non en 301, parce que la page peut revenir dès qu'une date est publiée ; une page qui ne porterait que
 * la carte des relevés n'aurait pas de sens. Une ancienne adresse mène à l'adresse actuelle dans les deux
 * cas, vers la page du réseau ou vers ses relevés.
 */
new Page()
	->get('/reseau/', function($data) {
		throw new TemporaryRedirectAction(Lime::getUrl());
	})
	->get([[
		'/reseau/robots.txt',
		'@priority' => 1
	]], function($data) {

		// Les pages des réseaux se diffusent par leurs liens, elles n'ont rien à faire dans un moteur de recherche.
		$data = 'User-agent: *'."\n";
		$data .= 'Disallow: /'."\n";

		throw new DataAction($data, 'text/plain');

	})
	->get('/reseau/{fqn}', function($data) {

		$data->eCommunity = \structure\CommunityLib::getByAddress(GET('fqn'));
		$data->eStructure = \structure\StructureLib::getById($data->eCommunity->empty() ? NULL : $data->eCommunity['structure']['id']);

		$data->withQuotation = (
			$data->eStructure->notEmpty() and
			$data->eStructure->acceptGroupQuotationSetting() and
			$data->eStructure->acceptGroupQuotation()
		);

		$data->cCourseDated = new Collection();
		$data->cCourse = new Collection();
		$data->faqs = 0;

		if(
			$data->eStructure->notEmpty() and
			$data->eStructure->isNetwork() and
			$data->eStructure->acceptLearning()
		) {

			$data->cCourseDated = \learning\CourseLib::getDatedByCommunity($data->eStructure, \user\ConnectionLib::getOnline());
			$data->cCourse = \learning\CourseLib::getPublicOnlineByCommunity($data->eStructure);

		}

		// Un essai public ouvre la page à lui seul, d'un réseau sans formation comme d'un autre groupe (décidé le 2026-12-16).
		$data->cTrial = $data->eStructure->notEmpty() ?
			\trial\TrialLib::getPublicByCommunity($data->eStructure) :
			new Collection();

		$data->withCourses = ($data->cCourseDated->notEmpty() or $data->cCourse->notEmpty());

		if(
			$data->withCourses or
			$data->cTrial->notEmpty()
		) {

			if(GET('fqn') !== $data->eCommunity['fqn']) {
				throw new TemporaryRedirectAction(\structure\CommunityUi::url($data->eCommunity));
			}

			if($data->withCourses) {

				\learning\CourseLib::fillCounts($data->cCourse);
				// La carte du visiteur, que `getListOnline()` rend sans bande de progression : `done` n'y
				// sert qu'à `Course::isDone()`, et le compte d'un inscrit poserait l'accent d'une
				// formation terminée sur une carte qui ne dit aucune progression.
				\learning\ProgressLib::fillDone(new \user\User(), $data->cCourse);

				// La FAQ du réseau des tutoriels se lit sur `/faq`, son adresse de réseau répond 404.
				$data->faqs = ($data->eStructure['id'] === \learning\LearningSetting::$structureTutorial) ? 0 : \learning\FaqLib::countPublishedByCommunity($data->eStructure);

			}

			// La collecte que la page propose à qui n'a pas de lien : celle que l'adresse des relevés ouvrirait
			// pour une réponse neuve, vide quand le réseau n'en a aucune d'ouverte à tous.
			if($data->withQuotation) {
				$data->eStructure['eCollectPublic'] = \quotation\CollectLib::getForResponse($data->eStructure, new \quotation\Response());
			}

			throw new ViewAction($data);

		}

		if($data->withQuotation === FALSE) {

			$action = new ViewAction($data, '/error:404');
			$action->setStatusCode(404);
			throw $action;

		}

		throw new TemporaryRedirectAction(\quotation\ResponseUi::urlCommunity($data->eCommunity));

	});
?>
