<?php
/**
 * Les formations d'un réseau sur son adresse publique, `reseau.<domaine>/{fqn}/formations` : la liste
 * des dates à venir et de ses formations en ligne, l'inscription à une date sans compte, et la page
 * d'une inscription par son jeton. L'inscription à une formation en ligne se fait sur sa fiche. Les
 * questions fréquentes du réseau, sa FAQ publiée, se lisent sur `/reseau/{fqn}/faq`.
 *
 * Aucune connexion exigée : les routes fonctionnent sans session, parce que la page s'intègre au site
 * du réseau et que le cookie `SameSite=Lax` ne part pas dans une iframe tierce. Elles la lisent quand
 * elle est là, sur l'adresse même : un compte connecté s'inscrit sans ressaisir son identité, au nom
 * d'une de ses structures. La fiche et le formulaire se servent par l'adresse, jamais par la
 * session.
 *
 * Aucun `can*` ne garde les écritures sans compte, il n'y a pas de membre à peser : c'est l'état de
 * la date qui ferme l'inscription (`DateEnrollment::acceptPublicCreate()`), et l'état de la ligne son
 * annulation (`acceptCancelMine()`) et son paiement (`acceptPay()`), le jeton tenant lieu de droit.
 * Déclarées dans `WriteRightSentinel`.
 * Une écriture pèse un droit : l'annulation de la ligne sans jeton du compte connecté, `canCancel()`.
 */

// Les réponses au questionnaire de satisfaction sont anonymes : une erreur levée pendant leur envoi
// ne les range pas dans le journal des erreurs, qui garde l'adresse, jeton compris. Hors du
// constructeur, que les constructeurs globaux précèdent (`Page::doRun()`).
\dev\ErrorPhpLib::hideParameter('survey', 'surveyOther');

// Le code personnel d'un inscrit signe sa présence : le journal des erreurs ne le garde pas
\dev\ErrorPhpLib::hideParameter('code');

/**
 * Un lien mort mène à une vraie page 404 : celui qui clique a un lien périmé dans un message ou sur
 * le site du réseau, il ne force pas une adresse. Forme de `responseAiNotFound()`.
 */
function learningPublicNotFound($data): ViewAction {

	$action = new ViewAction($data, '/error:404');
	$action->setStatusCode(404);

	return $action;

}

/**
 * Une ancienne adresse du réseau (`CommunityRedirect`) mène à la même page sous l'adresse actuelle,
 * comme la racine (`communityAddress.p.php`). Seulement sur les pages qu'un GET atteint : un envoi
 * garde l'adresse que son formulaire porte.
 */
function learningPublicCurrent($data, string $url): void {

	if(GET('fqn') !== $data->eCommunity['fqn']) {
		throw new RedirectAction(\learning\DatePublicUi::urlQuery($url, [], $data->embed), httpStatus: 'HTTP/1.1 302 Found');
	}

}

/**
 * Tout ce que lit la page d'une inscription (`DatePublicUi::getEnrollment()`), que la ligne se trouve
 * par son jeton, par le compte connecté sur l'adresse de la date, ou qu'il vienne de l'annuler.
 */
function learningPublicEnrollment(\learning\DateEnrollment $e, \structure\Structure $eStructureCommunity): void {

	$cDateEnrollment = new Collection([$e]);

	$e['losesLessons'] = \learning\DateEnrollmentLib::losesLessons($e);
	$e['eStructureCommunity'] = $eStructureCommunity;

	\learning\DateEnrollmentLib::fillLessons($cDateEnrollment);
	\learning\DateEnrollmentLib::fillLevels($e);
	\learning\DateEnrollmentLib::fillPay($cDateEnrollment);
	\learning\VisioLib::fillZoomMeetingByEnrollments($cDateEnrollment);
	\learning\DateSignatureLib::fillTodo($e);

	// Pose aussi les présences de la date, que la carte d'une date passée lit
	$e['eReview'] = \learning\ReviewLib::getForDateEnrollment($e);

}

/**
 * Les autres dates à venir de la formation d'une date, sans elle, celles où l'on peut s'inscrire
 * d'abord (`\learning\DateLib::sortByOffer()`), que la fiche propose sous l'encart : le jour est ce qui les distingue, et le visiteur à qui celui-ci ne
 * convient pas choisit sans revenir à la liste. Toutes, l'écran ne montrant que les premières et
 * dépliant les suivantes sur place.
 *
 * `publicRank` est le rang de la date parmi toutes celles à venir, `NULL` pour une date close : une
 * date choisie dans la partie dépliée garde la liste dépliée une fois affichée, sans quoi chaque essai
 * la replierait (`DatePublicUi::getOthers()`).
 */
function learningPublicOthers(\learning\Date $eDate): Collection {

	$cDate = \learning\DateLib::getPublicByCourse($eDate['course']);

	\learning\DateEnrollmentLib::fillForCourse($cDate, \user\ConnectionLib::getOnline());
	\learning\DateLib::sortByOffer($cDate);

	$rank = array_search($eDate['id'], $cDate->getIds(), TRUE);
	$eDate['publicRank'] = ($rank === FALSE) ? NULL : $rank;

	return $cDate->find(fn(\learning\Date $eDateOther) => $eDateOther->is($eDate) === FALSE);

}

/**
 * Ce qui ferme la formation d'une date au compte connecté (`userRefusal`,
 * `\learning\DateEnrollmentLib::getUserRefusal()`), que la fiche et le formulaire disent à la place de
 * leur geste. Rien sur une formation externe, dont l'inscription se juge chez l'organisme.
 */
function learningPublicRefusal(\learning\Date $eDate, \user\User $eUser): void {

	$eDate['userRefusal'] = $eDate['course']->isExternal() ? NULL : \learning\DateEnrollmentLib::getUserRefusal($eDate['course'], $eUser);

}

/**
 * Stripe refuse de s'ouvrir dans un cadre : depuis le site du réseau, le paiement prend la fenêtre
 * entière, celle qui porte l'iframe.
 */
function learningPublicPay($data, string $paymentUrl): void {

	if($data->embed) {

		$t = new AjaxTemplate();
		$t->js()->parentLocation($paymentUrl);

		throw new JsonAction($t->pushInstructions()->getOutput());

	}

	throw new RedirectAction($paymentUrl);

}

$start = function($data) {

	$data->embed = (get_exists('embed') or post_exists('embed'));

	$data->eCommunity = \structure\CommunityLib::getByAddress(GET('fqn'));
	$data->eStructureCommunity = \structure\StructureLib::getById($data->eCommunity->empty() ? NULL : $data->eCommunity['structure']['id']);

	// Un réseau fermé a supprimé ses données : aucune page publique de ses formations ne reste, ni
	// l'inscription, qu'aucun membre ne lirait, ni les pages qu'un stagiaire ouvre par son jeton.
	if(
		$data->eStructureCommunity->empty() or
		$data->eStructureCommunity->isNetwork() === FALSE or
		$data->eStructureCommunity->active() === FALSE
	) {
		throw learningPublicNotFound($data);
	}

	// Le réseau des tutoriels ne propose aucune formation à laquelle on s'inscrit : ses formations se
	// lisent sans compte depuis `/tutoriels`.
	if($data->eStructureCommunity['id'] === \learning\LearningSetting::$structureTutorial) {
		throw learningPublicNotFound($data);
	}

	if($data->eStructureCommunity->acceptLearning() === FALSE) {
		throw new NotExistsAction();
	}

	// Lu ici et posé sur le réseau : le réglage et les conditions servent à la fiche et au formulaire, et
	// `community()` les garderait en cache statique pour tout le processus.
	$data->eStructureCommunity['community'] = $data->eCommunity;

};

new Page($start)
	->get('/reseau/{fqn}/formations', function($data) {

		learningPublicCurrent($data, \learning\DatePublicUi::urlList($data->eCommunity));

		// Sans date à venir, la liste rend son état vide et non un 404 : elle est intégrée au site du
		// réseau, qui ne doit jamais montrer une erreur (arbitrage 6 du plan).
		$data->cCourseDated = \learning\CourseLib::getDatedByCommunity($data->eStructureCommunity, \user\ConnectionLib::getOnline());

		$data->cCourse = \learning\CourseLib::getPublicOnlineByCommunity($data->eStructureCommunity);
		\learning\CourseLib::fillCounts($data->cCourse);
		// La carte du visiteur, que `getListOnline()` rend sans bande de progression : `done` n'y sert
		// qu'à `Course::isDone()`, et le compte d'un inscrit poserait l'accent d'une formation terminée
		// sur une carte qui ne dit aucune progression.
		\learning\ProgressLib::fillDone(new \user\User(), $data->cCourse);

		// L'accès à la FAQ n'est pas rendu dans l'intégration, où il mènerait l'iframe du site du
		// réseau hors de sa liste : la requête n'y part pas.
		$data->faqs = $data->embed ? 0 : \learning\FaqLib::countPublishedByCommunity($data->eStructureCommunity);

		$data->diagnostic = \learning\DiagnosticLib::getCoursesByCommunity($data->eStructureCommunity)->notEmpty();
		$data->eDiagnostic = $data->diagnostic ? \learning\DiagnosticLib::getLastByUser($data->eStructureCommunity, \user\ConnectionLib::getOnline()) : new \learning\Diagnostic();

		throw new ViewAction($data);

	})
	/**
	 * Les questions fréquentes du réseau, la FAQ publiée que son équipe écrit, à côté de ses
	 * formations. Le rendu est celui de `/faq` (`FaqUi`), sous le bandeau du réseau,
	 * filtré par module et non par écran.
	 */
	->get('/reseau/{fqn}/faq', function($data) {

		learningPublicCurrent($data, \learning\DatePublicUi::urlFaq($data->eCommunity));

		$data->ccFaq = \learning\FaqLib::getPublishedByCommunity($data->eStructureCommunity);
		\learning\FaqLib::fillChapterPublic($data->ccFaq);
		$data->faqs = $data->ccFaq->countByDepth();

		// Le rail filtre par module : deux formations ont chacune leur « Module 1 », que seul le nom
		// de la formation distingue.
		$data->cccFaq = \learning\FaqLib::groupByChapter($data->ccFaq);
		$data->withCourse = (\learning\FaqLib::countCourses($data->cccFaq) > 1);

		throw new ViewAction($data);

	});

// Une page ouverte avant l'annulation de la date, la clôture ou la pause poste encore, comme celle d'un
// compte qui s'est inscrit depuis dans un autre onglet : le refus porte alors son message, là où la
// validation d'`acceptPublicCreate()` n'en a pas. Celui de la pause invite à revenir, les autres non. Une
// date annulée ou passée le dit d'abord, même en pause : elle ne rouvrira pas.
$acceptEnrollment = function(\learning\DateEnrollment $e): bool {

	if(
		$e->isOpen() or
		$e['date']['course']->isExternal() or
		$e['date']->acceptPublicEnroll($e['eStructureCommunity']) === FALSE
	) {
		throw new FailAction('learning\DateEnrollment::closed');
	}

	if($e->acceptEnd() === FALSE) {
		throw new FailAction('learning\DateEnrollment::ended');
	}

	// Un formulaire ouvert sans compte dit comment s'inscrire quand le réseau ou la formation en demande un.
	if($e->acceptAccount() === FALSE) {
		throw new FailAction('learning\DateEnrollment::accountRequired');
	}

	if($e->acceptPause() === FALSE) {
		throw new FailAction('learning\DateEnrollment::paused');
	}

	return TRUE;

};

// La date seule, et non `DateEnrollment::acceptPublicRead()` : l'inscription du compte connecté vient de
// s'ouvrir, et c'est elle qui attend son niveau.
$acceptLevel = fn(\learning\DateEnrollment $e): bool => $e['date']->acceptPublicRead($e['eStructureCommunity']);

new \learning\DateEnrollmentPage($start)
	->getCreateElement(function($data) {

		$eDate = \learning\DateLib::getById(GET('date', '?int'));

		// Un envoi parti d'une page ouverte avant la dépublication le dit, la saisie restant à l'écran. Une date
		// absente ou d'un autre réseau reçoit la même phrase : un identifiant forgé n'apprend pas qu'une
		// formation en brouillon existe.
		$getNotFound = fn() => (\Route::getRequestMethod() === 'POST')
			? new FailAction('learning\Course::unpublished')
			: learningPublicNotFound($data);

		if(
			$eDate->empty() or
			$eDate['course']['community']['id'] !== $data->eStructureCommunity['id']
		) {
			throw $getNotFound();
		}

		$eUser = \user\ConnectionLib::getOnline();

		if($eUser->notEmpty()) {

			// Un compte s'inscrit comme un visiteur, qu'il lise la formation ou non, sous son
			// identité et au nom d'une de ses structures. Les critères d'une formation de
			// `Course::hasChecks()` s'y appliquent comme sur la fiche : « Au nom de » ne propose que les
			// structures qui les remplissent, et l'étape `eligible` relit celle qui est envoyée.
			//
			// Sa ligne ouverte sur la date se lit à la place de la fiche, qu'elle vienne de cette page ou
			// de la fiche du temps où le compte était du réseau, sans jeton alors : jamais une page
			// d'erreur. Elle se lit avant `Date::acceptPublicRead()`, car une inscription survit à la
			// dépublication de sa formation (décidé le 2026-11-06), que la page publique ne montre plus
			// aux autres, et avant la date fermée, qui ne dirait pas au compte où en est sa place.
			// Seulement en GET : un envoi sur une ligne déjà ouverte reste refusé (`$acceptEnrollment`).
			$eDateEnrollmentOnline = \learning\DateEnrollmentLib::getByDateAndUser($eDate, $eUser);

			if(
				\Route::getRequestMethod() === 'GET' and
				$eDateEnrollmentOnline->notEmpty() and
				$eDateEnrollmentOnline->isOpen()
			) {
				learningPublicCurrent($data, \learning\DatePublicUi::urlDate($data->eCommunity, $eDate));

				$data->eDateEnrollment = $eDateEnrollmentOnline;

				learningPublicEnrollment($data->eDateEnrollment, $data->eStructureCommunity);

				throw new ViewAction($data, ':/reseau/{fqn}/inscription/{token}');
			}

		}

		if($eDate->acceptPublicRead($data->eStructureCommunity) === FALSE) {
			throw $getNotFound();
		}

		// La ligne du diagnostic dans le résumé de la date, et le diagnostic qui partira avec l'inscription.
		$eDate['cCourseDiagnostic'] = \learning\DiagnosticLib::getCoursesByCommunity($data->eStructureCommunity);
		$eDate['eDiagnostic'] = \learning\DiagnosticLib::getForEnrollment($eDate, $eUser);

		return \learning\DateEnrollmentLib::getPublicCreateElement($eDate, $data->eStructureCommunity, $eUser);

	})
	/**
	 * La fiche de la date à son adresse nue, celle qui se copie et se partage, et le formulaire
	 * d'inscription à `?step=2`, où mènent les gestes d'inscription et le retour de la connexion. Le
	 * formulaire garde l'adresse de l'ancienne deuxième étape : une adresse sortie dans un historique,
	 * un favori ou un message ne se rappelle pas. Il porte les engagements, que `doCreate` juge avec le
	 * reste. `?step=3`, l'adresse de l'ancienne troisième étape, mène au formulaire pour la même raison.
	 */
	->create(function($data) {

		learningPublicCurrent($data, \learning\DatePublicUi::urlDate($data->eCommunity, $data->e['date']));

		$eDate = $data->e['date'];

		\learning\DateEnrollmentLib::fillCounts(new Collection([$eDate]));

		// Date annulée ou passée, inscriptions closes ou en pause, ou date complète : la fiche se lit,
		// qui le dit à la place de tout geste, et le formulaire ne se sert pas par son adresse. La date
		// fermée passe avant tout : rien ne s'y inscrit, pas même chez l'organisme. La pause passe
		// avant le site de l'organisme, où elle n'existe pas : y mener ferait croire qu'on s'inscrit
		// ailleurs. Le site de l'organisme passe avant la date complète : il tient ses places chez lui.
		//
		// Inscription sur le site de l'organisme (lot annuaire) : la page d'une date y mène, en 302
		// parce que la formation peut rouvrir et qu'un 301 resterait dans le navigateur. Intégrée, elle
		// ne redirige pas l'iframe, que le site de l'organisme refuserait souvent de s'afficher dedans :
		// la fiche se lit, avec le lien sortant à la place du bouton d'inscription.
		if(
			$eDate->isUpcoming() === FALSE or
			$eDate->isEnrollmentEnded() or
			$eDate->isEnrollmentPaused() or
			(
				$eDate['course']->isExternal() === FALSE and
				$eDate->isComplete()
			)
		) {

			$data->step = 1;

		} else if($eDate['course']->isExternal()) {

			if($data->embed === FALSE) {
				\main\OutsideLib::check($data, $eDate->getExternalUrl());
				throw new RedirectAction($eDate->getExternalUrl(), httpStatus: 'HTTP/1.1 302 Found');
			}

			$data->step = 1;

		} else {

			$data->step = GET('step', 'int');

			if($data->step === 3) {
				throw new RedirectAction(\learning\DatePublicUi::urlQuery(\learning\DatePublicUi::urlDate($data->eCommunity, $eDate), ['step' => 2], $data->embed), httpStatus: 'HTTP/1.1 302 Found');
			}

			if($data->step !== 2) {
				$data->step = 1;
			}

		}

		$data->cChapter = new Collection();
		$data->cStaff = new Collection();
		$data->cDateOther = new Collection();

		if($data->step === 1) {

			$data->cChapter = \learning\ChapterLib::getByCourse($eDate['course']);
			$data->cStaff = \learning\StaffLib::getByCourse($eDate['course']);

			// La ligne qui situe la formation sous son titre, comme sur sa fiche : le niveau, la
			// sous-thématique et le volume du programme (`CourseUi::getFicheContext()`).
			\learning\CourseLib::fillClassification($eDate['course']);
			$eDate['course']['lessons'] = \learning\ChapterLib::countLessons($data->cChapter);
			$eDate['course']['minutes'] = \learning\ChapterLib::sumMinutes($data->cChapter);

			$data->cDateOther = learningPublicOthers($eDate);

		}

		$data->online = $data->e['user']->notEmpty();

		learningPublicRefusal($eDate, $data->e['user']);

		// Le geste de la fiche se juge sur les critères de la formation (`DatePublicUi::getSummaryButton()`).
		if(
			$data->step === 1 and
			$data->online and
			$eDate['course']->hasChecks()
		) {
			\learning\DateEnrollmentLib::fillStructuresByCourse($eDate['course'], $data->e['user']);
		}

		if($data->step === 2) {

			// « Au nom de » d'un compte, présélectionné comme sur le panneau du membre. Un visiteur
			// écrit le nom de sa structure. Sur une formation de `Course::hasChecks()`, le formulaire
			// ne se montre qu'à un compte : rien à préparer pour un visiteur, à qui il demande de se
			// connecter (`acceptPublicCreate()`).
			if($data->online) {
				\learning\DateEnrollmentLib::fillForm($data->e);
			} else {
				$data->e['trainee'] = NULL;
			}

		}

		\learning\CommunityLib::fillVatExcluded($eDate['course']);

		$data->status = \learning\DateEnrollmentLib::getStatusForNew($eDate, $data->eCommunity['learningConfirm']);

		if($data->step === 2) {
			\learning\DateEnrollmentLib::fillPaymentDue($data->e, $data->status);
			\learning\DateEnrollmentLib::fillPaymentOffline($data->e, $data->status);
		}

		throw new ViewAction($data);

	}, page: '/reseau/{fqn}/formations/{date}', validate: ['acceptPublicRead'])
	/**
	 * Une autre date de la formation choisie dans la colonne de droite de la fiche : la colonne et
	 * ce que la colonne principale dit de la date, rendus pour elle, puis son adresse dans
	 * l'historique (vue). Même élément et même porte que la page de la date, que F5 relit.
	 */
	->create(function($data) {

		learningPublicCurrent($data, \learning\DatePublicUi::urlDate($data->eCommunity, $data->e['date']));

		\learning\DateEnrollmentLib::fillCounts(new Collection([$data->e['date']]));
		\learning\CommunityLib::fillVatExcluded($data->e['date']['course']);

		$data->cDateOther = learningPublicOthers($data->e['date']);
		$data->online = $data->e['user']->notEmpty();

		learningPublicRefusal($data->e['date'], $data->e['user']);

		if(
			$data->online and
			$data->e['date']['course']->hasChecks()
		) {
			\learning\DateEnrollmentLib::fillStructuresByCourse($data->e['date']['course'], $data->e['user']);
		}

		throw new ViewAction($data);

	}, page: '/reseau/{fqn}/formations/{date}/:side', validate: ['acceptPublicRead'])
	/**
	 * Écrit par `createPublic()` et non par `doCreate()`, qui appellerait `create()` : la ligne se
	 * relit par l'adresse, se compte par le plafond, et reçoit son jeton. La réponse est l'écran
	 * « envoyé » à la place du formulaire, sans jeton ni geste d'annulation : le jeton ne part que dans
	 * l'e-mail, sans quoi quiconque tape une adresse lirait et annulerait la ligne qu'elle désigne. Un
	 * refus de `createPublic()` laisse le formulaire en place, avec le message qui le dit.
	 */
	->create(function($data) {

		// Avant de savoir si cet envoi écrira : sur un ordinateur partagé, le niveau de départ de la personne
		// suivante ne part pas sur la ligne de la précédente.
		$eDateEnrollmentWritten = \learning\DateEnrollmentLib::takeWritten();

		$fw = new FailWatch();

		$origin = $data->e['user']->empty() ? 'public' : 'publicOnline';

		$data->e->build(\learning\DateEnrollmentLib::getPropertiesCreate($origin)($data->e), $_POST, new \PropertyList('create'));

		$fw->validate();

		\learning\DateEnrollmentLib::createPublic($data->e, $eDateEnrollmentWritten);

		$fw->validate();

		\learning\DateEnrollmentLib::keepWritten($data->e);

		// Une place due se paie avant d'exister : le clic d'envoi mène au paiement, et le retour se
		// fait sur la page du reçu.
		if($data->e['paymentUrl'] !== NULL) {
			learningPublicPay($data, $data->e['paymentUrl']);
		}

		\learning\DateEnrollmentLib::fillCounts(new Collection([$data->e['date']]));
		\learning\DateEnrollmentLib::fillLessons(new Collection([$data->e]));
		\learning\DateEnrollmentLib::fillAccount($data->e);

		throw new ViewAction($data);

	}, method: 'post', page: '/reseau/{fqn}/formations/{date}/:doCreate', validate: [$acceptEnrollment, 'acceptPublicCreate'])
	/**
	 * Le niveau de départ, demandé par l'écran qui suit l'envoi, ou par celui du retour du paiement. Il
	 * ne s'écrit que sur la ligne que ce navigateur vient d'écrire (`DateEnrollmentLib::getWritten()`), et
	 * une fois. Une adresse déjà inscrite n'en a laissé aucune : rien ne s'écrit, et la réponse est la
	 * même, refus compris, sans quoi elle dirait qui est inscrit.
	 */
	->create(function($data) {

		// Jugé avant `build()` : une date commencée depuis l'envoi n'a plus d'objectif à lire, et la saisie
		// passerait pour un envoi sans aucun niveau.
		if($data->e['cObjective']->empty()) {
			throw new FailAction('learning\DateEnrollment::levels.closed');
		}

		$fw = new FailWatch();

		$data->e->build(['levels'], $_POST);

		if($data->e['cObjectiveAnswer']->empty()) {
			\learning\DateEnrollment::fail('levels.empty');
		}

		$fw->validate();

		$eDateEnrollment = \learning\DateEnrollmentLib::getWritten($data->e['date']);

		if($eDateEnrollment->notEmpty()) {

			$eDateEnrollment['cObjective'] = $data->e['cObjective'];

			\learning\ObjectiveAnswerLib::updateBefore($eDateEnrollment, $data->e['cObjectiveAnswer']);

			$fw->validate();

			\learning\DateEnrollmentLib::forgetWritten();

		}

		throw new ViewAction($data);

	}, method: 'post', page: '/reseau/{fqn}/formations/{date}/:doLevel', validate: [$acceptLevel]);

/**
 * La ligne d'un jeton, seulement sur l'adresse de son réseau : un jeton inconnu ou venu d'un autre
 * réseau rend le même 404.
 *
 * Une ligne sans compte, à l'adresse d'un compte, ne s'ouvre qu'à ce compte connecté
 * (`DateEnrollmentLib::getUserToAttach()`, décidé le 2026-12-05) : son accusé est parti à une adresse
 * dont le titulaire n'a peut-être rien demandé. Sans session, ou avec un autre compte, la page demande
 * de se connecter, sans dire l'adresse ni qu'elle a un compte, et la connexion mène à la page de la
 * date, où le compte lit sa ligne. C'est la connexion qui rattache (`UserObserverLib::logIn()`), et elle peut fondre la ligne
 * du jeton dans celle que le compte avait déjà sur la date : la page de la date lit la ligne gardée,
 * quand le jeton supprimé ne mènerait plus à rien. Rien ne s'écrit ici, ce chargeur servant aussi
 * les lectures : connecté avant que la ligne ne s'écrive, le compte la lit et l'annule par son
 * jeton, et la reprend à sa prochaine connexion.
 */
$getByToken = function($data): \learning\DateEnrollment {

	$eDateEnrollment = \learning\DateEnrollmentLib::getByToken(GET('token'));

	if(
		$eDateEnrollment->empty() or
		$eDateEnrollment['date']['course']['community']['id'] !== $data->eStructureCommunity['id']
	) {
		throw learningPublicNotFound($data);
	}

	$eUserToAttach = \learning\DateEnrollmentLib::getUserToAttach($eDateEnrollment);

	if($eUserToAttach->empty()) {
		return $eDateEnrollment;
	}

	$eUserOnline = \user\ConnectionLib::getOnline();

	if($eUserOnline->is($eUserToAttach) === FALSE) {
		$data->eDateEnrollment = $eDateEnrollment;
		$data->logged = $eUserOnline->notEmpty();
		throw new ViewAction($data, ':accountRequired');
	}

	return $eDateEnrollment;

};

new Page($start)
	->get('/reseau/{fqn}/inscription/{token}', function($data) use($getByToken) {

		$data->eDateEnrollment = $getByToken($data);

		learningPublicEnrollment($data->eDateEnrollment, $data->eStructureCommunity);

		learningPublicCurrent($data, \learning\DatePublicUi::urlEnrollment($data->eCommunity, $data->eDateEnrollment['token']));

		throw new ViewAction($data);

	})
	/**
	 * L'attestation de présence d'une formation sans leçon (lot L8f), par le jeton de la place comme
	 * l'annulation et l'avis : une place sans compte n'a pas d'autre accès. Le PDF se rend par
	 * l'adresse signée de `pdf:presence`.
	 */
	->get('/reseau/{fqn}/inscription/{token}/attestation', function($data) use($getByToken) {

		$eDateEnrollment = $getByToken($data);

		\learning\DateEnrollmentLib::fillLessons(new Collection([$eDateEnrollment]));

		$eDateEnrollment->validate('acceptPresenceAttestation', onFail: fn() => throw new FailAction('learning\DateEnrollment::attestationUnavailable'));

		$content = \main\PdfLib::build('/learning/pdf:presence?id='.$eDateEnrollment['id'], footer: \main\PdfUi::getPagingFooter());

		if($content === NULL) {
			throw new NotExistsAction();
		}

		throw new PdfAction($content, \learning\AttestationUi::getPresenceFilename($eDateEnrollment));

	});

/**
 * La ligne de la page de l'inscription, avec les objectifs de la formation et le niveau de départ
 * déjà donné (`DateEnrollmentLib::fillLevels()`), que lisent la confirmation de venue et le niveau,
 * et ce que ses ventes ont reçu (`CommunityLib::fillPaidSale()`), que lit l'annulation.
 */
$getByTokenLevels = function($data) use($getByToken): \learning\DateEnrollment {

	$eDateEnrollment = $getByToken($data);

	\learning\DateEnrollmentLib::fillLevels($eDateEnrollment);
	\learning\CommunityLib::fillPaidSale(new Collection([$eDateEnrollment]));

	return $eDateEnrollment;

};

new \learning\DateEnrollmentPage($start)
	->getElement($getByTokenLevels)
	->write('/reseau/{fqn}/inscription/{token}/:doCancel', function($data) {

		// La ligne annulée ou notée présente pendant que la page était ouverte se dit, au lieu de l'erreur que
		// rendrait `validate:`.
		$data->e->validate('acceptCancelMine', onFail: fn() => throw new FailAction('learning\DateEnrollment::changed'));

		$fw = new FailWatch();

		\learning\DateEnrollmentLib::cancel($data->e, \learning\DateEnrollment::USER);

		$fw->validate();

		throw new RedirectAction(\learning\DatePublicUi::urlQuery(\learning\DatePublicUi::urlEnrollment($data->eCommunity, $data->e['token']), [], $data->embed));

	}, validate: [])
	/**
	 * La personne ajoutée par l'équipe à une place gratuite coche, sur la page de son inscription, ce
	 * que le tunnel lui aurait fait cocher (`acceptCommit()`), et donne, si elle le veut, son niveau
	 * de départ tant que la grille est ouverte (`acceptLevel()`). Un niveau laissé vide n'efface pas
	 * celui qu'elle aurait déjà donné.
	 */
	->write('/reseau/{fqn}/inscription/{token}/:doCommit', function($data) {

		// La place annulée, ou la venue déjà confirmée ailleurs, se dit, au lieu de l'erreur que rendrait
		// `validate:`.
		$data->e->validate('acceptCommit', onFail: fn() => throw new FailAction('learning\DateEnrollment::changed'));

		$data->e['eStructureCommunity'] = $data->eStructureCommunity;

		$level = $data->e->acceptLevel();

		$fw = new FailWatch();

		$data->e->build($level ? ['committedAt', 'conditions', 'levels'] : ['committedAt', 'conditions'], $_POST);

		$fw->validate();

		\learning\DateEnrollmentLib::commit($data->e);

		$fw->validate();

		if(
			$level and
			$data->e['cObjectiveAnswer']->notEmpty()
		) {

			\learning\ObjectiveAnswerLib::updateBefore($data->e, $data->e['cObjectiveAnswer']);

			$fw->validate();

		}

		throw new RedirectAction(\learning\DatePublicUi::urlQuery(\learning\DatePublicUi::urlEnrollment($data->eCommunity, $data->e['token']), ['success' => 'learning\DateEnrollment::committed'], $data->embed));

	}, validate: [])
	/**
	 * Le niveau de départ par la page de l'inscription, jusqu'au début de la date (`acceptLevel()`) :
	 * il remplace celui déjà donné. Un envoi sans aucun cran n'écrit rien et le dit.
	 */
	->write('/reseau/{fqn}/inscription/{token}/:doLevel', function($data) {

		// Jugé avant `build()` : une date commencée ou une ligne annulée depuis l'ouverture de la page n'a
		// plus d'objectif à lire, et la saisie passerait pour un envoi sans aucun niveau.
		$data->e->validate('acceptLevel', onFail: fn() => throw new FailAction('learning\DateEnrollment::levels.closed'));

		$fw = new FailWatch();

		$data->e->build(['levels'], $_POST);

		if($data->e['cObjectiveAnswer']->empty()) {
			\learning\DateEnrollment::fail('levels.empty');
		}

		$fw->validate();

		\learning\ObjectiveAnswerLib::updateBefore($data->e, $data->e['cObjectiveAnswer']);

		$fw->validate();

		throw new RedirectAction(\learning\DatePublicUi::urlQuery(\learning\DatePublicUi::urlEnrollment($data->eCommunity, $data->e['token']), ['success' => 'learning\DateEnrollment::levels'], $data->embed));

	}, validate: []);

/**
 * Le paiement d'une place ajoutée par l'équipe, qui a déjà sa place et doit encore son prix
 * (`acceptPay()`) : le jeton tient lieu de droit, comme pour l'annulation. Stripe ramène la personne
 * sur la page de son inscription. Une place remboursée, ou à vérifier, n'a plus de bouton pour payer,
 * et y revient : son règlement se reprend avec le réseau.
 */
new \learning\DateEnrollmentPage($start)
	->getElement($getByToken)
	->write('/reseau/{fqn}/inscription/{token}/:doPay', function($data) {

		\learning\CommunityLib::fillRefunded(new Collection([$data->e]));
		\learning\CommunityLib::fillPaidSale(new Collection([$data->e]));

		if(
			$data->e->isRefunded() or
			$data->e->isPaymentUnmatched()
		) {
			throw new RedirectAction(\learning\DatePublicUi::urlQuery(\learning\DatePublicUi::urlEnrollment($data->eCommunity, $data->e['token']), [], $data->embed));
		}

		$fw = new FailWatch();

		$paymentUrl = \learning\DateEnrollmentLib::getPaymentUrl($data->e, \learning\DatePublicUi::urlEnrollment($data->eCommunity, $data->e['token']));

		$fw->validate();

		learningPublicPay($data, $paymentUrl);

	}, validate: ['acceptPay']);

/**
 * L'avis par le lien d'une inscription (lot L15c) : le jeton tient lieu de droit, comme pour
 * l'annulation : le droit se pèse sur le compte de la place (`canCreateByLink`), et l'état sur la
 * ligne et l'avis (`acceptCreate`, `acceptDelete`, et `acceptUpdate` dans `ReviewLib::update()`, qui dit
 * l'avis masqué pendant l'écriture). L'avis est celui de la personne, par son compte ou par son adresse,
 * et à défaut celui à écrire sur cette ligne (`ReviewLib::getForDateEnrollment()`). Des routes de `Page` et
 * non de `ReviewPage` : l'élément se lit par la personne et non par un identifiant, et la même route écrit
 * un avis neuf ou modifie l'existant, chacun sous son `accept*`.
 */
new Page($start)
	->get('/reseau/{fqn}/inscription/{token}/avis', function($data) use($getByToken) {

		$data->eDateEnrollment = $getByToken($data);

		learningPublicCurrent($data, \learning\ReviewUi::urlPublic($data->eCommunity, $data->eDateEnrollment['token']));

		$data->eReview = \learning\ReviewLib::getForDateEnrollment($data->eDateEnrollment);

		throw new ViewAction($data);

	})
	->post('/reseau/{fqn}/inscription/{token}/avis/:doReview', function($data) use($getByToken) {

		$data->eDateEnrollment = $getByToken($data);
		$data->eReview = \learning\ReviewLib::getForDateEnrollment($data->eDateEnrollment);

		$fw = new FailWatch();

		if($data->eReview->exists()) {

			$properties = \learning\ReviewLib::getPropertiesUpdate();
			$data->eReview->build($properties, $_POST);

			$fw->validate();

			\learning\ReviewLib::update($data->eReview, $properties);

		} else {

			$data->eReview->validate('canCreateByLink', 'acceptCreate');

			$data->eReview->build(\learning\ReviewLib::getPropertiesCreate(), $_POST, new \PropertyList('create'));

			$fw->validate();

			\learning\ReviewLib::create($data->eReview);

		}

		$fw->validate();

		$data->deleted = FALSE;

		throw new ViewAction($data);

	})
	->post('/reseau/{fqn}/inscription/{token}/avis/:doDelete', function($data) use($getByToken) {

		$data->eDateEnrollment = $getByToken($data);
		$data->eReview = \learning\ReviewLib::getForDateEnrollment($data->eDateEnrollment);

		if($data->eReview->exists() === FALSE) {
			throw new NotExpectedAction('No review to delete');
		}

		\learning\ReviewLib::delete($data->eReview);

		$data->deleted = TRUE;

		throw new ViewAction($data);

	});

/**
 * Le questionnaire de satisfaction d'une date, ouvert par le bouton de son e-mail
 * (`DateEnrollmentUi::getSurveyMail()`). Une ligne qui ne l'a pas reçu n'a pas de questionnaire : son
 * lien n'existe pas. Après une réponse ou la fermeture, la page le dit, sans erreur.
 */
$getSurveyEnrollment = function($data) use($getByToken): \learning\DateEnrollment {

	$eDateEnrollment = $getByToken($data);

	if($eDateEnrollment['surveyMailedAt'] === NULL) {
		throw learningPublicNotFound($data);
	}

	return $eDateEnrollment;

};

new Page($start)
	->get('/reseau/{fqn}/inscription/{token}/questionnaire', function($data) use($getSurveyEnrollment) {

		$data->eDateEnrollment = $getSurveyEnrollment($data);

		learningPublicCurrent($data, \learning\DatePublicUi::urlSurvey($data->eCommunity, $data->eDateEnrollment['token']));

		$data->cSurveyQuestion = $data->eDateEnrollment->acceptAnswerSurvey()
			? \learning\SurveyQuestionLib::getByDate($data->eDateEnrollment['date'])
			: new Collection();

		throw new ViewAction($data);

	})
	->post('/reseau/{fqn}/inscription/{token}/questionnaire/:doSurvey', function($data) use($getSurveyEnrollment) {

		$data->eDateEnrollment = $getSurveyEnrollment($data);

		$fw = new FailWatch();

		$cSurveyAnswer = \learning\SurveyAnswerLib::buildByQuestions(\learning\SurveyQuestionLib::getByDate($data->eDateEnrollment['date']), $_POST);

		$fw->validate();

		\learning\SurveyResponseLib::create(new \learning\SurveyResponse([
			'eDateEnrollment' => $data->eDateEnrollment,
			'cSurveyAnswer' => $cSurveyAnswer,
		]));

		$fw->validate();

		throw new ViewAction($data);

	});

/**
 * La ligne sans jeton que le compte connecté tient sur une date, venue de la fiche du temps où il
 * était du réseau : il l'annule d'ici, par le même `cancel()` que le jeton, le droit étant alors
 * celui du compte (`canCancel()`). La ligne se lit par le compte de la session, jamais par un
 * identifiant posté : sans session, ou sous un autre compte, la date n'a pas de ligne à annuler.
 */
new \learning\DateEnrollmentPage($start)
	->getElement(function($data): \learning\DateEnrollment {

		$eDate = \learning\DateLib::getById(GET('date', '?int'));

		if(
			$eDate->empty() or
			$eDate['course']['community']['id'] !== $data->eStructureCommunity['id']
		) {
			throw learningPublicNotFound($data);
		}

		$eDateEnrollment = \learning\DateEnrollmentLib::getByDateAndUser($eDate, \user\ConnectionLib::getOnline());

		if($eDateEnrollment->empty()) {
			throw learningPublicNotFound($data);
		}

		\learning\CommunityLib::fillPaidSale(new Collection([$eDateEnrollment]));

		return $eDateEnrollment;

	})
	->write('/reseau/{fqn}/formations/{date}/:doCancel', function($data) {

		// La ligne annulée ou notée présente pendant que la page était ouverte se dit, au lieu de l'erreur que
		// rendrait `validate:`.
		$data->e->validate('acceptCancelMine', onFail: fn() => throw new FailAction('learning\DateEnrollment::changed'));

		$fw = new FailWatch();

		\learning\DateEnrollmentLib::cancel($data->e, \learning\DateEnrollment::USER);

		$fw->validate();

		$data->e = \learning\DateEnrollmentLib::getById($data->e['id'], \learning\DateEnrollment::getSelection());

		learningPublicEnrollment($data->e, $data->eStructureCommunity);

		throw new ViewAction($data);

	}, validate: ['canCancel']);

/**
 * L'émargement électronique du stagiaire (planche du 18/12), sans compte : la page où il signe au doigt
 * chaque demi-journée de sa date, par le lien personnel reçu par e-mail, et celle où il se nomme après le
 * QR code de la salle, avec le code du même e-mail. Le jeton tient lieu de droit, comme sur la page de
 * l'inscription : il ne s'ouvre que sur l'adresse de son réseau, et ne montre que la personne qu'il
 * désigne. Une signature ne s'écrit que dans une demi-journée commencée, en rattrapage après sa fin, tant
 * que l'émargement n'est pas clos (`DateSignatureLib::sign()`). Un lien déjà reçu reste bon à suivre quand
 * plus rien ne se signe, et la page en donne la raison (`getSigningRefusal()`), que l'envoi d'une page
 * restée ouverte redit. Les échecs du nom et du code se comptent par poste
 * (`DateSignatureLib::identify()`). La voie notée sur la signature vient de ce que le serveur sait : le
 * code quand la personne s'est identifiée ainsi dans cette session, sinon le lien.
 */
$getSigning = function($data): \learning\DateEnrollment {

	$eDateEnrollment = \learning\DateEnrollmentLib::getBySigningToken(GET('token'));

	if(
		$eDateEnrollment->empty() or
		$eDateEnrollment['date']['course']['community']['id'] !== $data->eStructureCommunity['id'] or
		$eDateEnrollment['date']->hasSigning() === FALSE
	) {
		throw learningPublicNotFound($data);
	}

	\learning\DateSignatureLib::fillByDate($eDateEnrollment['date'], new Collection([$eDateEnrollment]));

	return $eDateEnrollment;

};

$getSigningVia = fn(\learning\DateEnrollment $eDateEnrollment): string => (
	\session\SessionLib::exists('learningSigningIdentified') and
	\session\SessionLib::get('learningSigningIdentified') === $eDateEnrollment['id']
) ? \learning\DateSignature::CODE : \learning\DateSignature::LINK;

new Page($start)
	->get('/reseau/{fqn}/emargement/{token}', function($data) use($getSigning) {

		$data->eDateEnrollment = $getSigning($data);
		$data->todo = \learning\DateSignatureLib::getTodo($data->eDateEnrollment);
		$data->slotKey = \learning\DateSignatureLib::getTodoKey($data->todo, GET('slot'));

		throw new ViewAction($data);

	})
	->post('/reseau/{fqn}/emargement/{token}/:doSign', function($data) use($getSigning, $getSigningVia) {

		$data->eDateEnrollment = $getSigning($data);

		$refusal = $data->eDateEnrollment->getSigningRefusal();
		$slots = $data->eDateEnrollment['date']['slots'];
		$slotKey = POST('slot');

		$fw = new FailWatch();

		if($refusal !== NULL) {
			\learning\DateSignatureLib::failSigner($refusal);
		} else if(isset($slots[$slotKey]) === FALSE) {
			\learning\DateSignature::fail('notOpen');
		}

		$fw->validate();

		$eDateSignature = new \learning\DateSignature();
		$eDateSignature->build(\learning\DateSignatureLib::getPropertiesCreate(), $_POST);

		$fw->validate();

		\learning\DateSignatureLib::sign($data->eDateEnrollment, $eDateSignature, $slots[$slotKey]['day'], $slots[$slotKey]['half'], $getSigningVia($data->eDateEnrollment));

		$fw->validate();

		$data->eDateSignature = $eDateSignature;

		\learning\DateSignatureLib::fillByDate($data->eDateEnrollment['date'], new Collection([$data->eDateEnrollment]));
		$data->todo = \learning\DateSignatureLib::getTodo($data->eDateEnrollment);

		throw new ViewAction($data);

	});

/**
 * L'adresse du QR code ne porte que le numéro de la date : une date sur papier ne s'y dit que si elle est
 * passée un jour à la signature électronique, seul moment où le code a pu s'afficher. Une autre reste
 * introuvable, sans quoi un numéro essayé au hasard donnerait le nom de sa formation.
 */
$getSigningDate = function($data): \learning\Date {

	$eDate = \learning\DateLib::getById(GET('date', '?int'));

	if(
		$eDate->empty() or
		$eDate['course']['community']['id'] !== $data->eStructureCommunity['id'] or
		$eDate->hasSigning() === FALSE or
		(
			$eDate->isSigningElectronic() === FALSE and
			\learning\DateSigningLogLib::existsByDate($eDate) === FALSE
		)
	) {
		throw learningPublicNotFound($data);
	}

	return $eDate;

};

new Page($start)
	->get('/reseau/{fqn}/formations/{date}/emargement', function($data) use($getSigningDate) {

		$data->eDate = $getSigningDate($data);

		throw new ViewAction($data);

	})
	->post('/reseau/{fqn}/formations/{date}/emargement/:doIdentify', function($data) use($getSigningDate) {

		$eDate = $getSigningDate($data);

		$fw = new FailWatch();

		$eDateEnrollment = \learning\DateSignatureLib::identify($eDate, POST('name'), POST('code'));

		$fw->validate();

		\session\SessionLib::set('learningSigningIdentified', $eDateEnrollment['id']);

		throw new RedirectAction(\learning\DateSignatureUi::urlSign($data->eCommunity, $eDateEnrollment['signingToken']));

	});

/**
 * Le script que le réseau colle sur son site : il pose l'iframe de la liste dans le bloc `target`,
 * et règle sa hauteur sur celle que la page lui envoie (`LearningPublic`). Modèle
 * `shop/page/public.p.php`, `embed-full.js`. En `@priority` : un fqn admet le point, et
 * `/reseau/{fqn}` prendrait sinon l'adresse.
 */
new Page()
	->get([[
		'/reseau/embed-learning.js',
		'@priority' => 1
	]], function($data) {

		$eStructureCommunity = \structure\StructureLib::getById(GET('id', '?int'));

		// Le réseau des tutoriels n'a pas de formation à laquelle on s'inscrit, donc rien à intégrer
		// sur un site : ses formations se lisent depuis `/tutoriels`.
		if(
			$eStructureCommunity->empty() or
			$eStructureCommunity->isNetwork() === FALSE or
			$eStructureCommunity['id'] === \learning\LearningSetting::$structureTutorial or
			$eStructureCommunity->acceptLearning() === FALSE
		) {
			throw new NotExistsAction();
		}

		$target = GET('target');

		if(
			$target === '' or
			toFqn($target) !== $target
		) {
			throw new NotExpectedAction();
		}

		$url = \learning\DatePublicUi::urlList(\structure\CommunityLib::getByStructure($eStructureCommunity)).'?embed=1';
		$key = random_int(0, 1000000);

		header('Content-Type: application/javascript');

		// Le message n'est lu que s'il vient de cette iframe : la page hôte en reçoit d'autres, de
		// ses propres cadres.
		echo <<<END

		const otfLearningIframe$key = document.createElement("iframe");
		otfLearningIframe$key.src = "$url";
		otfLearningIframe$key.style.width = "1px";
		otfLearningIframe$key.style.minWidth = "100%";
		otfLearningIframe$key.style.border = "none";
		otfLearningIframe$key.style.height = "500px";
		document.getElementById("$target").appendChild(otfLearningIframe$key);

		window.addEventListener("message", function(e) {

			if(e.source !== otfLearningIframe$key.contentWindow || !e.data || !e.data.learningHeight) {
				return;
			}

			otfLearningIframe$key.style.height = e.data.learningHeight + "px";

		}, false);
END;

	});
?>
