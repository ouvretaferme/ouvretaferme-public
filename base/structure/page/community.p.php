<?php
new \structure\StructurePage(function($data) {

		\user\ConnectionLib::checkLogged();

		$data->eStructure = \structure\StructureLib::getById(GET('id'))->validate('canRead');

		// Sans migrer : aucun de ses écrans ne lit la base du groupe.
		\structure\StructureLib::connectDatabase($data->eStructure, migrate: FALSE);

	})
	/**
	 * ⚠️ Deux adresses pour une route : la portée est un **segment** et non un paramètre, comme la
	 * saison du plan de culture ou la région des relevés. Le tableau de bord n'ayant pas de suffixe
	 * à lui, il prend `/section/{id}` — et l'adresse nue reste l'adresse nue.
	 *
	 * Le cast `@int` est ce qui départage les collisions : le routeur, lui, ne préfère pas un
	 * littéral à un paramètre — il range par priorité, qui vaut 5 pour tout le monde, et deux
	 * routes compatibles écrasent la même case.
	 */
	->read(['/groupe/{id}', '/groupe/{id}/section/{section@int}'], function($data) {

		// La page d'un sous-groupe de réseau est celle de ses membres : l'adresse y mène, un favori peut la porter.
		if(
			$data->eStructure->isNetwork() and
			get_exists('section')
		) {
			throw new RedirectAction(\structure\StructureUi::urlCommunityMembers($data->eStructure, new \structure\Section(['id' => GET('section', 'int')])));
		}

		// Les deux comptes se lisent avec les lectures des deux écrans qu'ils résument, jamais avec
		// une requête neuve : un chiffre calculé autrement finirait par diverger de la liste qu'il
		// annonce, et l'écran se contredirait sans que rien ne le signale. Les membres viennent de
		// CommunityAction, comme le rail.
		//
		// ⚠️ Les fermes des membres, et elles seules. La ferme projet du groupe n'appartient à
		// personne, donc à aucun sous-groupe : l'ajouter rendait un nombre qui ne se compare pas à
		// lui-même, puisque le même chiffre borné par un sous-groupe ne peut compter qu'elle. Le
		// tableau qui ventile ce total ne pouvait alors pas boucler. Le compte reste celui du
		// premier sous-onglet de l'écran des fermes, qui est aussi celui que la tuile ouvre.
		$data->farms = 0;
		$cStructure = new Collection();
		$cStructureAffiliated = new Collection();

		if($data->eStructure->acceptGroupStructure()) {
			$data->cAffiliation = \structure\AffiliationLib::getByCommunity($data->eStructure);
			$cStructureAffiliated = \structure\AffiliationLib::groupByStructure($data->cAffiliation, $data->eUserOnline);
			$cStructure = \structure\AffiliationLib::findVisible($data->eStructure, $cStructureAffiliated);
			$data->farms = $cStructure->count();
		}

		// `cSection` est chargée ici et non par CommunityAction, qui n'a pas les rattachements sous
		// la main : la tuile des fermes doit compter ce que la portée laisse voir, et seuls les
		// rattachements le disent.
		$data->cSection = \structure\SectionLib::getByStructure($data->eStructure);

		if($data->cSection->notEmpty() and $data->eStructure->acceptGroupStructure()) {

			$eSection = \structure\SectionLib::getSelected($data->cSection, GET('section'));
			$scope = \structure\SectionLib::getScope($data->eStructure);

			// ⚠️ La ventilation par sous-groupe ne se lit plus que sous portée. Le tableau qui la
			// montrait a quitté cet écran, et la seule raison qui reste de rattacher les fermes à
			// leurs sous-groupes est la tuile : sous filtre, elle doit compter ce que le filtre
			// laisse voir, sinon elle annonce le groupe entier pendant que l'écran des fermes n'en
			// montre qu'une partie. Sans portée ni choix, le compte du dessus est déjà le bon et
			// cette lecture n'a plus d'objet.
			if($eSection->notEmpty() or $scope !== NULL) {

				\structure\AffiliationLib::fillStructureMembers($data->cAffiliation, $cStructure);

				// Borné, on compte l'union de ses sous-groupes même sans choix : c'est la
				// différence entre un filtre de confort et une portée.
				$sections = $eSection->notEmpty() ? [$eSection['id']] : $scope;

				$data->farms = \structure\SectionLib::countStructures($data->eStructure, $cStructure, $data->cSection, $sections, $scope !== NULL);

			}

		}

		// Sous les deux chiffres, une tuile par onglet, rendue par les lectures de l'onglet qu'elle
		// résume. Ces tuiles sont celles du groupe entier, comme leurs onglets : aucune de ces lectures
		// ne prend la portée du sous-groupe. Le membre qui n'est pas de l'équipe n'y lit que ce qui le
		// concerne : les relevés qui attendent ses prix, les formations que le réseau lui ouvre.
		$data->cCollectOpen = new Collection();
		$data->cDateUpcoming = new Collection();
		$data->cDateChart = new Collection();
		$data->chart = ['seats' => NULL, 'max' => 1.0, 'days' => []];
		$data->datesUpcoming = 0;
		$data->cTrialOpen = new Collection();
		$data->trials = 0;
		$data->cInvite = new Collection();
		$data->invites = 0;
		$data->cEnrollmentLast = new Collection();
		$data->cCourseShared = new Collection();
		$data->shares = 0;

		// L'accueil de l'équipe d'un réseau : sa date, ce qu'elle peut créer, ce qui attend un geste, puis les
		// tuiles ci-dessous rangées dans « À suivre » avec qui arrive et qui part (`learning\NetworkHomeLib`).
		// `NULL` ailleurs, où la page garde ses tuiles seules.
		$data->today = NULL;
		$data->todo = NULL;
		$data->moves = NULL;
		$data->creations = [];

		// L'accueil de l'encadrant de formations qui n'est pas de l'équipe : la prochaine date qu'il
		// anime et les questionnaires à envoyer (`learning\NetworkHomeLib::getSupervision()`). `NULL`
		// pour qui n'encadre aucune formation du réseau.
		$data->supervision = NULL;

		// L'accueil d'un producteur du réseau : ce qui attend sa saisie, puis sa ferme (`learning\NetworkHomeLib::getMember()`).
		// `NULL` pour l'équipe, pour l'encadrant, qu'il anime une formation ou non, et pour qui lit le réseau sans en être membre.
		$data->member = NULL;

		if($data->eStructure->acceptGroupQuotation()) {
			$data->cCollectOpen = \quotation\CollectLib::getOpens(\quotation\CollectLib::getFilledByCommunity($data->eStructure, $data->eStructure->canManage(), $data->eUserOnline));
		}

		$learning = ($data->eStructure->acceptLearning() and $data->eStructure->isNetwork());

		if($data->eStructure->getMember()->isStaff()) {

			$cCourse = new Collection();

			if($learning) {

				$cCourse = \learning\CourseLib::getByCommunity($data->eStructure);

				// Le graphique de la tuile porte toutes les dates à venir avec leurs inscrits, la liste dessous
				// les premières seulement.
				$data->cDateChart = \learning\DateLib::getUpcomingByCourses($cCourse);

				\learning\DateEnrollmentLib::fillCounts($data->cDateChart);

				$data->datesUpcoming = $data->cDateChart->count();
				// `slice()` ne borne pas la longueur au nombre d'éléments : elle lirait au-delà de la dernière date.
				$data->cDateUpcoming = $data->cDateChart->slice(0, min(\learning\DateLib::DASHBOARD_MAX, $data->datesUpcoming), preserveKeys: TRUE);
				$data->chart = \learning\NetworkHomeLib::getChart($data->cDateChart);

				$data->cEnrollmentLast = \learning\NetworkHomeLib::getLastEnrollments($data->eStructure, \learning\DateEnrollmentLib::LAST_MAX);

			}

			// Un producteur lit ses propres saisies sur son accueil, l'encadrant de formations n'y suit pas les essais.
			if($data->eStructure->acceptCommunityFeature('hasCommunityTrial')) {
				$data->cTrialOpen = \trial\TrialLib::getOpenByCommunity($data->eStructure);
				$data->trials = $data->cTrialOpen->count();
				$data->cTrialOpen->cut(\trial\TrialSetting::DASHBOARD_MAX);
			}

			// Les invitations ne se lisent que pour qui peut les administrer, comme dans l'onglet : une ligne de
			// « À faire » dans un réseau, qui n'attend que les invitations restées sans réponse, la tuile Membres ailleurs.
			if($data->eStructure->canManage()) {
				$data->cInvite = \structure\InviteLib::getWaitingAddressedByStructure($data->eStructure, onlyLate: $data->eStructure->isNetwork());
				$data->invites = $data->cInvite->count();
				$data->cInvite->cut(\learning\DateLib::DASHBOARD_MAX);
			}

			if($data->eStructure->isNetwork()) {

				$data->today = \dashboard\DashboardLib::getToday();
				$data->todo = \learning\NetworkHomeLib::getTodo($cCourse, $data->cInvite, $data->invites, $data->eStructure->canManage());
				$data->creations = \learning\NetworkHomeLib::getCreations($data->eStructure);

				// Le gabarit lit la même liste, il ne la relira pas (`CommunityAction::render()`).
				$data->ccMember = \structure\MemberLib::getByStructure($data->eStructure);
				$data->moves = \learning\NetworkHomeLib::getMoves($data->eStructure, $data->eUserOnline, $data->ccMember, $data->cSection, $data->cAffiliation);

			}

		} else if($learning) {

			$cCourse = \learning\ShareLib::getNetworkCoursesByUserAndCommunity($data->eUserOnline, $data->eStructure);

			// Le bandeau ne relit pas les formations que la page vient de lire (`Lime.s.php`).
			$data->hasLearningShared = $cCourse->notEmpty();

			$data->shares = $cCourse->count();

			// L'avancement et le lien tels que l'onglet Formations les écrit, sur les seules formations
			// montrées.
			$data->cCourseShared = $cCourse->slice(0, min($cCourse->count(), \learning\DateLib::DASHBOARD_MAX), preserveKeys: TRUE);

			\learning\CourseLib::fillCounts($data->cCourseShared);
			\learning\ProgressLib::fillDone($data->eUserOnline, $data->cCourseShared);
			\learning\ShareLib::fillProposed($data->eUserOnline, $data->cCourseShared);

			// L'encadrant lit ses formations comme l'équipe lit celles du réseau, et elles seules : celles
			// qu'une fiche active de son compte encadre, dont son rôle lui ouvre les inscrits
			// (`Course::canRunDates()`), comme sur la page des dates (`learning/page/community.p.php`).
			if($data->eStructure->getMember()->isRole('learning', \structure\Role::LIMITED)) {

				$coursesRun = \learning\StaffLib::getCoursesByUser($data->eStructure, $data->eUserOnline);

				if($coursesRun !== []) {

					$cCourseRun = \learning\CourseLib::getByCommunity($data->eStructure)->find(fn(\learning\Course $eCourse) => in_array($eCourse['id'], $coursesRun, TRUE));

					$data->cDateChart = \learning\DateLib::getUpcomingByCourses($cCourseRun);

					\learning\DateEnrollmentLib::fillCounts($data->cDateChart);

					$data->datesUpcoming = $data->cDateChart->count();
					$data->cDateUpcoming = $data->cDateChart->slice(0, min(\learning\DateLib::DASHBOARD_MAX, $data->datesUpcoming), preserveKeys: TRUE);
					$data->chart = \learning\NetworkHomeLib::getChart($data->cDateChart);

					$data->cEnrollmentLast = \learning\NetworkHomeLib::getLastEnrollments($data->eStructure, \learning\DateEnrollmentLib::LAST_MAX, $cCourseRun);

					$data->today = \dashboard\DashboardLib::getToday();
					$data->supervision = \learning\NetworkHomeLib::getSupervision($cCourseRun);

				}

			}

		}

		if(
			$data->eStructure->isNetwork() and
			$data->eStructure->canParticipate() and
			$data->eStructure->getMember()->isStaff() === FALSE and
			$data->eStructure->getMember()->isRole('learning', \structure\Role::LIMITED) === FALSE
		) {
			$data->today = \dashboard\DashboardLib::getToday();
			$data->member = \learning\NetworkHomeLib::getMember($data->eStructure, $data->eUserOnline, $data->cCollectOpen, $cStructureAffiliated);
		}

		// La tuile « Ma ferme » d'un producteur porte ce que le bandeau du groupe lui proposerait.
		$data->onboardingApply = ($data->member === NULL);

		// Le parcours de mise en route ne tient que l'accueil, les autres écrans n'en disent rien.
		$data->startApply = TRUE;

		// Le filtre agit ici : les deux chiffres et le tableau des sous-groupes ventilent ce que
		// le sous-groupe choisi contient. L'accueil d'un réseau ne se choisit pas par sous-groupe, et
		// n'est filtré que pour qui est borné aux siens.
		$data->sectionApply = (
			$data->eStructure->isNetwork() === FALSE or
			\structure\SectionLib::getScope($data->eStructure) !== NULL
		);

		throw new CommunityAction($data);

	})
	/**
	 * Les fermes école, écran propre aux organismes de formation.
	 *
	 * ⚠️ Elles ne se rattachent pas : tout groupe de formation les voit toutes, et la route le
	 * dit en refusant les autres types plutôt qu'en rendant une liste vide.
	 */
	->read('/groupe/{id}/fermes/ecole', function($data) {

		$data->cStructureSchool = \structure\StructureLib::getSchools();

		// ⚠️ Tout se prépare ici, y compris les quatre chiffres : une UI ne va pas chercher sa
		// donnée, et c'est en l'oubliant qu'on avait posé deux warnings sur les saisons. La carte
		// large lit `structureSystem` pour ses valeurs et `structureProduction` pour son métier —
		// deux requêtes qu'un `foreach` dans une UI aurait multipliées par le nombre de fermes.
		foreach($data->cStructureSchool as $eStructureSchool) {

			// Les saisons déclarées et non celles de la carte, qui vivent dans la base de chaque ferme
			// école : `getSchools()` ne rend que des fermes déclarées, et leur copie aligne les deux.
			[$eStructureSchool['seasonFirst'], $eStructureSchool['seasonLast']] = \structure\SchoolLib::getSeasons($eStructureSchool['id']);

			// Nulle quand les ventes vont aussi loin que celles de la source : la carte n'annonce
			// une coupure que lorsqu'il y en a une.
			$eStructureSchool['salesUntil'] = $eStructureSchool['source']->notEmpty()
				? \structure\SchoolLib::getSalesUntil($eStructureSchool['id'], $eStructureSchool['source']['id'])
				: NULL;

			// ⚠️ Les trois destinations se préparent ici : `getProductionUrl()` pèse les droits du
			// lecteur pour choisir entre le planning et l'assolement, et une UI ne va pas chercher
			// sa donnée. Le profil ne s'ouvre que sous le drapeau, la fiche n'existant pas en
			// production — un bouton mort vaut moins que pas de bouton.
			$eStructureSchool['urls'] = array_filter([
				['color-brand', s("Profil"), \structure\StructureUi::urlProfile($eStructureSchool)],
				['production', s("Cultures"), $eStructureSchool->getProductionUrl()],
				// ⚠️ L'analyse et non la liste : une ferme école porte 366 ventes de synthèse,
				// agrégées par semaine et par produit. Les parcourir n'apprend rien — ce qui
				// s'étudie, ce sont les montants par culture et par saison, que l'analyse rend.
				['commercialisation', s("Ventes"), \structure\StructureUi::urlAnalyzeCommercialisation($eStructureSchool)]
			], fn(array $destination) => $destination[2] !== '' and $destination[2] !== NULL);

			$eSystem = \structure\SystemLib::getByStructure($eStructureSchool);
			$cProduction = \structure\ProductionLib::getByStructure($eStructureSchool);

			$eStructureSchool['place'] = $eSystem['place'] ?? NULL;

			$eStructureSchool['figures'] = \structure\ProfileLib::getSystemFigures($eSystem, $cProduction);

			// ⚠️ La carte ne montre que les ateliers de culture : c'est ce qu'on vient étudier sur
			// une ferme école. `find()` et non `filter()`, qui mute la collection en place — celle
			// que `getSystemFigures()` vient de compter pour son « 1 atelier ».
			$eStructureSchool['cProduction'] = $cProduction->find(fn($eProductionSchool) => in_array($eProductionSchool->getReference()['fqn'], ['maraichage', 'legume'], TRUE));

		}

		throw new CommunityAction($data);

	}, addValidate: ['acceptSchool'])
	/**
	 * Les fermes que la personne connectée partage avec ce groupe.
	 *
	 * Un écran et non un panneau : la liste porte deux ensembles, un geste destructeur et un
	 * assistant, et le panneau se fermait à chaque retrait — le geste renvoyait sur l'écran d'où
	 * l'on venait, pas sur la liste qu'on était en train de parcourir.
	 */
	->read('/groupe/{id}/mes-fermes', function($data) {

		$data->cStructure = \structure\StructureLib::getShareableByUser($data->eUserOnline, $data->eStructure);
		$data->cAffiliation = \structure\AffiliationLib::getByCommunity($data->eStructure);
		$data->cStructureShared = \structure\StructureLib::findSharedByUser($data->eUserOnline, \structure\AffiliationLib::groupByStructure($data->cAffiliation, $data->eUserOnline));
		$data->hasProducer = \structure\StructureLib::hasProducerByUser($data->eUserOnline);

		\structure\SystemLib::fillStructures($data->cStructureShared);

		throw new CommunityAction($data);

	}, addValidate: ['acceptGroupStructure', 'canParticipate'])
	/**
	 * Ce que la personne fait dans le groupe. `canRead()` ouvre aussi le groupe à qui observe ses fermes
	 * sans en être, et à un compte de l'équipe qui le visite : il n'y a pas de participation, donc pas de page.
	 * Le rôle dit est celui de son adhésion, sans celui que la liste des comptes de l'équipe lui prête.
	 */
	->read('/groupe/{id}/profil', function($data) {

		$data->eMemberReal = $data->eStructure->getMemberReal();

		throw new CommunityAction($data);

	}, addValidate: ['canParticipate'])
	->read('/groupe/{id}/fermes/gerer', function($data) {

		// Un réseau retire une ferme depuis sa fiche ou la liste de ses fermes : l'adresse y mène, un favori peut la porter.
		if($data->eStructure->isNetwork()) {
			throw new RedirectAction(
				$data->eStructure->getMember()->isStaff() ?
					\network\ProducerUi::urlList($data->eStructure) :
					\structure\StructureUi::urlCommunityFarms($data->eStructure)
			);
		}

		$data->eStructure->validate('canManage');

		$data->cAffiliation = \structure\AffiliationLib::getByCommunity($data->eStructure);
		$cStructure = \structure\AffiliationLib::groupByStructure($data->cAffiliation, $data->eUserOnline);

		\structure\AffiliationLib::fillStructureMembers($data->cAffiliation, $cStructure);

		\structure\AffiliationLib::fillSharing($data->eStructure, $cStructure);
		$seasons = \aggregate\VegetablePlanLib::getLastSeasons($cStructure->find(fn($eStructure) => $eStructure['sharing']['shareProduction']));

		foreach($cStructure as $eStructure) {
			$eStructure['seasonSeries'] = $seasons[$eStructure['id']] ?? NULL;
		}

		$data->cStructure = $cStructure;

		// Une ferme appartient à un membre, donc aux sous-groupes de ce membre : elle est rangée,
		// et le filtre la borne ici comme sur l'écran de consultation.
		$data->sectionApply = TRUE;

		throw new CommunityAction($data);

	})
	->read(['/groupe/{id}/fermes', '/groupe/{id}/fermes/{section@int}'], function($data) {

		$data->eCommunity = \structure\CommunityLib::getByStructure($data->eStructure);

		$data->hasShareable = FALSE;
		$data->hasProducer = FALSE;
		$data->cStructureMine = new \Collection();
		$data->cStructureMember = new \Collection();
		$data->cStructureProject = new \Collection();

		$data->hasStructures = $data->eStructure->acceptGroupStructure();

		if($data->hasStructures) {

			$data->cAffiliation = \structure\AffiliationLib::getByCommunity($data->eStructure);
			$cStructure = \structure\AffiliationLib::findVisible($data->eStructure, \structure\AffiliationLib::groupByStructure($data->cAffiliation, $data->eUserOnline));

			\structure\AffiliationLib::fillSharing($data->eStructure, $cStructure);
			$seasons = \aggregate\VegetablePlanLib::getLastSeasons($cStructure->find(fn($eStructure) => $eStructure['sharing']['shareProduction']));

			foreach($cStructure as $eStructure) {
				$eStructure['seasonSeries'] = $seasons[$eStructure['id']] ?? NULL;
			}

			$data->cStructureMine = $cStructure->find(fn($eStructure) => $eStructure['isMine']);
			$data->cStructureMember = $cStructure->find(fn($eStructure) => $eStructure['isMine'] === FALSE);

			$data->cStructureProject = \structure\StructureLib::getProjectByCommunity($data->eStructure);

			$data->hasShareable = (
				$data->eStructure->canParticipate() and
				\structure\StructureLib::getShareableByUser($data->eUserOnline, $data->eStructure)->notEmpty()
			);
			$data->hasProducer = \structure\StructureLib::hasProducerByUser($data->eUserOnline);

			$cStructureAdmin = new \Collection();

			foreach([$data->cStructureMine, $data->cStructureMember, $data->cStructureProject] as $cStructure) {
				foreach($cStructure as $eStructure) {
					$cStructureAdmin[$eStructure['id']] = $eStructure;
				}
			}

			// La carte nomme qui répond de la ferme **dans ce groupe**, et non les administrateurs
			// de la ferme : sept noms s'y affichaient, dont plusieurs n'étaient jamais entrés dans
			// le groupe. C'est la table du lien qui répond, pas une intersection.
			\structure\AffiliationLib::fillStructureMembers($data->cAffiliation, $cStructureAdmin);

			\structure\FeatureLib::memorizeByStructures($data->cStructureMine);

			// Sous le drapeau, et la condition n'est pas décorative : `UserSetting::isInraeEnabled()` est faux en
			// production, où la fiche refuse toute requête. Poser son adresse sans condition
			// remplacerait, sur un écran déjà livré, le lien vers l'espace de travail par un lien
			// mort. Les fermes des autres membres et celles d'étude n'avaient aucun lien : elles en
			// gagnent un, mais seulement là où il mène quelque part.
			//
			// Dans un réseau, le nom d'une ferme mène à la fiche que le réseau en tient.
			$cStructureAffiliated = new \Collection();

			foreach([$data->cStructureMine, $data->cStructureMember] as $cStructure) {
				foreach($cStructure as $eStructure) {
					$cStructureAffiliated[$eStructure['id']] = $eStructure;
				}
			}

			$cProducer = $data->eStructure->isNetwork() ?
				\network\ProducerLib::getReadableByStructures($data->eStructure, $cStructureAffiliated) :
				new \Collection();

			foreach([$data->cStructureMine, $data->cStructureMember, $data->cStructureProject] as $cStructure) {

				foreach($cStructure as $eStructure) {

					if($data->eStructure->isNetwork() and $cStructure !== $data->cStructureProject) {
						$eStructure['url'] = $cProducer->offsetExists($eStructure['id']) ? \network\ProducerUi::url($cProducer[$eStructure['id']]) : '';
					} else if(\user\UserSetting::isInraeEnabled($data->eUserOnline)) {
						$eStructure['url'] = \structure\StructureUi::urlProfile($eStructure);
					} else {
						$eStructure['url'] = $cStructure === $data->cStructureMine ? $eStructure->getAccessUrl() : '';
					}

				}

			}

		}

		$data->onboardingApply = TRUE;
		$data->sectionApply = TRUE;
		$data->mapApply = $data->hasStructures;

		throw new CommunityAction($data);

	})
	/**
	 * Les membres du groupe, en annuaire ou en table selon qui regarde.
	 *
	 * ⚠️ La liste des invitations, avec leurs adresses, ne se prépare que pour qui peut les administrer :
	 * l'annuaire n'en montre aucune, et la préparer pour tout le monde ferait payer une requête à chaque
	 * membre. L'équipe d'un réseau, conseiller compris, en lit seulement la marque « Invitation envoyée »
	 * de chaque fiche, sans adresse (plus bas).
	 */
	->read(['/groupe/{id}/membres', '/groupe/{id}/membres/{section@int}'], function($data) {

		$data->cSection = \structure\SectionLib::getByStructure($data->eStructure);

		// Le choix que la barre des sous-groupes montrera (`CommunityAction::prepareSection()`) : une adresse qui
		// n'en nomme aucun que le lecteur peut choisir lit tout le réseau.
		$eSection = \structure\SectionLib::getSelected(
			\structure\SectionLib::filterByScope($data->cSection, \structure\SectionLib::getScope($data->eStructure)),
			GET('section')
		);

		$data->cInvite = new \Collection();
		$data->cInviteFinished = new \Collection();

		// Lues une fois, pour qui les administre comme pour la marque des fiches de l'annuaire
		$cInvitePending = NULL;

		if($data->eStructure->canManage()) {

			$cInvitePending = \structure\InviteLib::getMembersByStructure($data->eStructure);

			// Un sous-groupe ne montre que les invitations qui y rangent.
			$cInviteShown = $eSection->empty() ?
				$cInvitePending :
				$cInvitePending->find(fn(\structure\Invite $eInvite) => $eInvite['memberSection']->is($eSection));

			[$data->cInvite, $data->cInviteFinished] = \structure\InviteLib::splitFinished($cInviteShown);

			// Le menu d'un membre dit, sur sa propre ligne, qui peut changer son rôle à sa place :
			// la réponse dépend du nombre d'administrateurs, et l'UI ne va pas le chercher.
			// Préparé sous `canManage()` comme les invitations, le menu n'existant que là.
			//
			// ⚠️ Posé sur `$data->e` et non sur `$data->eStructure` : `ModulePage` charge le sien
			// depuis `{id}`, le prélude de cette page charge l'autre, et ce sont deux instances de
			// la même ligne. Une propriété posée sur l'une est invisible depuis l'autre, et c'est
			// `$data->e` que la vue passe à l'UI.
			$data->e['admins'] = \structure\MemberLib::countAdminsByStructure($data->eStructure);

		}

		// L'équipe d'un réseau lit son annuaire : ses membres et les fiches des personnes qu'il suit sans qu'elles le
		// soient, celles-ci marquées quand une invitation les attend. Un membre y a les fermes de sa fiche, que la page
		// de son adhésion montre et modifie. Un sous-groupe ne liste que ses membres.
		$data->cPerson = new Collection();
		$data->persons = [];
		$data->personStatus = \network\Person::ACTIVE;

		if(
			$data->eStructure->isNetwork() and
			$data->eStructure->getMember()->isStaff()
		) {

			$data->personStatus = (GET('status') === \network\Person::INACTIVE) ? \network\Person::INACTIVE : \network\Person::ACTIVE;
			$data->persons = \network\PersonLib::countByCommunity($data->eStructure);

			$cPerson = \network\PersonLib::getByCommunity($data->eStructure, $data->personStatus);

			// Parmi les anciens, il n'y a que des fiches.
			if($data->personStatus === \network\Person::ACTIVE) {

				$data->ccMember = \structure\MemberLib::getByStructure($data->eStructure);

				\network\PersonLib::fillMemberPersons($data->ccMember, $cPerson);

				$cPerson = $cPerson->find(fn($ePerson) => $ePerson['member']->empty());

			}

			if($eSection->empty()) {
				$data->cPerson = $cPerson;
			}

			if($data->cPerson->notEmpty()) {
				\network\PersonLib::fillInvited($data->cPerson, $cInvitePending ?? \structure\InviteLib::getMembersByStructure($data->eStructure));
			}

		}

		$data->onboardingApply = TRUE;
		$data->onboardingHidden = [\structure\StructureCommunityLib::INVITE];

		// L'annuaire d'un réseau s'ouvre sur ses membres, et l'accueil seul propose de créer ou de partager sa
		// ferme (décidé le 2026-12-05) : au téléphone, l'appel repoussait la liste hors de l'écran.
		if($data->eStructure->isNetwork()) {
			$data->onboardingHidden[] = \structure\StructureCommunityLib::FARM;
			$data->onboardingHidden[] = \structure\StructureCommunityLib::SHARE;
		}

		$data->sectionApply = TRUE;

		throw new CommunityAction($data);

	})
	/**
	 * Le tableau de bord maraîchage du groupe.
	 *
	 * ⚠️ **L'équipe du réseau seule**, et c'est la garde qui porte tout l'écran : un producteur
	 * membre du groupe y lirait des agrégats du réseau auxquels son rattachement ne lui donne pas
	 * accès ferme par ferme. La lecture se fait sur `$eStructure->getMember()` et jamais sur
	 * `$data->eMember`, que `CommunityAction::render()` pose **après** cette closure.
	 *
	 * ⚠️ `sectionApply` est VRAI, comme la comparaison : un enseignant lit le tableau de bord de
	 * sa promotion, pas celui de l'établissement.
	 */
	->read(['/groupe/{id}/maraichage', '/groupe/{id}/maraichage/{section@int}'], function($data) {

		if($data->eStructure->acceptGroupStructure() === FALSE) {
			throw new NotAllowedAction();
		}

		if($data->eStructure->getMember()->isStaff() === FALSE) {
			throw new NotAllowedAction();
		}

		if($data->eStructure->acceptCommunityFeature('hasCommunityVegetable') === FALSE) {
			throw new FailAction('structure\Feature::disabled');
		}

		// Toutes les fermes rattachées, partageuses ou non : le tableau de bord agrège le réseau
		// entier sous un plancher, et `prepareVegetable()` ne se sert du partage que pour décider
		// si les liens vers la comparaison mènent quelque part.
		$data->cAffiliation = \structure\AffiliationLib::getByCommunity($data->eStructure);
		$data->cStructure = \structure\AffiliationLib::groupByStructure($data->cAffiliation, $data->eUserOnline);

		// ⚠️ `cUser` est ce qui rend la liste filtrable : `CommunityAction::filterStructures()`
		// range une ferme par la personne qui l'a mise dans le groupe, et saute toute collection
		// qui ne la porte pas. Sans cette pose, le sous-groupe ne bornerait rien.
		\structure\AffiliationLib::fillStructureMembers($data->cAffiliation, $data->cStructure);

		// Le groupe entier, que le filtre du sous-groupe ne touche pas : il remplace `cStructure`
		// par une collection neuve. Le bloc vide d'un sous-groupe y lit si les statistiques de tout
		// le groupe s'affichent, avant d'y renvoyer (`CommunityAction::prepareVegetable()`).
		$data->cStructureCommunity = $data->cStructure;

		$data->sectionApply = TRUE;

		// ⚠️ Les agrégats ne se lisent pas ici : `CommunityAction` filtre `cStructure` par le
		// sous-groupe **après** cette route, et les lire maintenant les prendrait sur la liste
		// entière — la population affichée sous chaque carte serait alors fausse.
		$data->vegetableApply = TRUE;

		throw new CommunityAction($data);

	})
	/**
	 * Comparer une espèce entre les fermes du groupe.
	 *
	 * ⚠️ `sectionApply` est VRAI : le sous-groupe borne les fermes comparées, et c'est ce qui rend
	 * l'écran utile à un enseignant — sa promotion, pas tout l'établissement. Les fermes arrivent
	 * donc déjà filtrées par `CommunityAction`, portée du lecteur comprise.
	 */
	->read(['/groupe/{id}/comparer', '/groupe/{id}/comparer/{section@int}'], function($data) {

		if($data->eStructure->acceptGroupStructure() === FALSE) {
			throw new NotAllowedAction();
		}

		if($data->eStructure->canCompare() === FALSE) {
			throw new NotAllowedAction();
		}

		// Toutes les fermes rattachées : le partage se filtre dans `prepareCompare()`, après que le
		// sous-groupe a réduit la liste. Filtrer ici perdrait ce second filtre, et le compte des
		// fermes comparées se dirait sur la mauvaise population.
		$data->cAffiliation = \structure\AffiliationLib::getByCommunity($data->eStructure);
		$data->cStructure = \structure\AffiliationLib::findVisible($data->eStructure, \structure\AffiliationLib::groupByStructure($data->cAffiliation, $data->eUserOnline));

		// ⚠️ `cUser` est ce qui rend la liste filtrable : `CommunityAction::filterStructures()`
		// range une ferme par la personne qui l'a mise dans le groupe, et saute toute collection
		// qui ne la porte pas. Sans cette pose, l'écran comparerait tout l'établissement à un
		// étudiant borné à sa promotion.
		\structure\AffiliationLib::fillStructureMembers($data->cAffiliation, $data->cStructure);

		// Le groupe entier, que le filtre du sous-groupe ne touche pas. Le bloc « Rien à comparer
		// pour l'instant » d'un sous-groupe y lit si la comparaison de tout le groupe a une espèce à
		// proposer, avant d'y renvoyer (`CommunityAction::hasCompareCommunity()`).
		$data->cStructureCommunity = $data->cStructure;

		$data->sectionApply = TRUE;

		// ⚠️ Les espèces et les cultures ne se lisent pas ici : `CommunityAction` filtre
		// `cStructure` par le sous-groupe **après** cette route, et les lire maintenant les
		// prendrait sur la liste entière. Elles se préparent donc dans l'action, derrière ce
		// drapeau, comme l'appel à l'action et le filtre lui-même.
		$data->compareApply = TRUE;

		throw new CommunityAction($data);

	})
	/**
	 * La gestion des sous-groupes, réservée à qui administre le groupe.
	 *
	 * ⚠️ Le sélecteur ne s'y rend pas, et `sectionApply` reste donc à FAUX : filtrer par un
	 * sous-groupe la liste de tous les sous-groupes ne rendrait qu'elle-même.
	 */
	->read('/groupe/{id}/sous-groupes', function($data) {

		$data->eStructure->validate('canManage');

		// L'écran suit sa fonctionnalité et non l'accueil des fermes : le menu ne mène plus ici
		// quand elle est éteinte, et une adresse se tape.
		if(\structure\CommunityFeatureLib::has($data->eStructure, 'hasCommunitySections') === FALSE) {
			throw new FailAction('structure\Section::disabled');
		}

		$cSection = \structure\SectionLib::getByStructure($data->eStructure);

		\structure\SectionLib::fillUsers(
			$cSection,
			\structure\MemberLib::getUsersByStructure($data->eStructure)
		);

		// Les clos ferment la liste, dans leur propre tbody : la séparation se décide ici et non
		// par un tri sur la colonne `status`, qui marcherait par accident de l'ordre alphabétique
		// de ses deux valeurs.
		$data->cSection = $cSection->find(fn(\structure\Section $eSection) => $eSection->isClosed() === FALSE);
		$data->cSectionClosed = $cSection->find(fn(\structure\Section $eSection) => $eSection->isClosed());

		// Inviter depuis une ligne, c'est faire entrer quelqu'un que ce sous-groupe borne : le rôle
		// borné voyage donc jusqu'au bouton. Aucun rôle borné, aucun préréglage — l'invitation
		// demandera lequel.
		$data->eRoleSection = \structure\RoleLib::getByStructure($data->eStructure)
			->find(fn(\structure\Role $eRole) => $eRole['sections'] === \structure\Role::OWN)
			->first() ?? new \structure\Role();

		throw new CommunityAction($data);

	});

new Page(function($data) {

		\user\ConnectionLib::checkLogged();

		$data->eStructure = \structure\StructureLib::getById(REQUEST('id'))->validate('canRead');

		if($data->eStructure->acceptGroupStructure() === FALSE) {
			throw new NotExpectedAction();
		}

	})
	->get('shareStructure', function($data) {

		// Partager une ferme, c'est participer au groupe : un compte qui le visite sans adhésion ne le peut pas.
		$data->eStructure->validate('canParticipate');

		$data->cStructure = \structure\StructureLib::getShareableByUser($data->eUserOnline, $data->eStructure);
		$data->eCommunity = \structure\CommunityLib::getByStructure($data->eStructure);
		$data->members = \structure\MemberLib::countByStructure($data->eStructure);

		// La ferme se relit dans les partageables et jamais dans la requête : System::canWrite()
		// protège l'écriture, rien ne protège l'affichage d'un identifiant forgé.
		$data->eStructureProducer = $data->cStructure[GET('structureProducer', 'int')] ?? new \structure\Structure();

		// Le panneau ne porte plus que l'assistant : sans ferme choisie, il n'a rien à conduire et
		// l'écran des fermes répond à sa place.
		if($data->eStructureProducer->empty()) {
			throw new RedirectAction(\structure\StructureUi::urlCommunityFarmsMine($data->eStructure));
		}

		$data->eSystem = \structure\SystemLib::getByStructure($data->eStructureProducer);
		$data->eSystem['structure'] = $data->eStructureProducer;
		$data->eSystem['cProduction'] = \structure\ProductionLib::getByStructure($data->eStructureProducer);

		throw new ViewAction($data);

	})
	->post('doShareStructure', function($data) {

		$data->eStructure->validate('canParticipate');

		$fw = new FailWatch();

		// ⚠️ La case ne se demande que si le groupe a écrit des règles : sans texte, elle
		// demanderait d'accepter le vide, et c'est alors cocher ses autorisations qui est l'accord.
		if(
			$data->eStructure->acceptRules() and
			\structure\CommunityLib::getByStructure($data->eStructure)['rules'] !== NULL
		) {
			\structure\StructureLib::checkCharter($_POST);
		}

		$cStructure = \structure\StructureLib::getShareableByUser($data->eUserOnline, $data->eStructure);

		$eStructureProducer = $cStructure[POST('structureProducer', 'int')] ?? new \structure\Structure();

		$propertiesProducer = [];

		if($eStructureProducer->empty()) {
			\structure\Affiliation::fail('structureProducer.check');
		} else {

			$classCommunity = \structure\StructureLib::getCommunityClass($data->eStructure);
			$propertiesProducer = $classCommunity::getPropertiesShare($eStructureProducer);

			if($propertiesProducer !== []) {
				$eStructureProducer->build($propertiesProducer, $_POST);
			}

		}

		if($fw->ok()) {

			// ⚠️ Ce que la ferme a coché, et non plus ce que le groupe demandait : c'est tout le
			// lot. Le bornage à la demande vit dans `create()`, pas ici — le POST se forge.
			$rights = [];

			foreach(array_keys(\structure\CommunityRightLib::RIGHTS) as $right) {
				$rights[$right] = POST($right, 'array', []);
			}

			\structure\AffiliationLib::create(new \structure\Affiliation([
				'user' => $data->eUserOnline,
				'structureProducer' => $eStructureProducer,
				'structureCommunity' => $data->eStructure,
			]), $rights);

			if($propertiesProducer !== []) {
				\structure\StructureLib::update($eStructureProducer, $propertiesProducer);
			}

		}

		$fw->validate();

		throw new ReloadAction('structure', 'Affiliation::created');

	})
	/**
	 * Ce qu'une ferme accorde à un groupe : un droit, un public, tout de suite.
	 *
	 * ⚠️ Le geste n'existe que **depuis la ferme** : c'est elle qui accorde, jamais le groupe, et
	 * c'est exactement ce que le gel au rattachement protège. Le contrôle est celui du retrait —
	 * la ferme se relit dans les partagées et jamais dans le POST, et être l'auteur du
	 * rattachement ne dit rien du rôle qu'on a aujourd'hui dans la ferme.
	 *
	 * ⚠️ **Une cellule à la fois, comme la demande du groupe.** Le panneau « Modifier » posait la
	 * question de tous les publics d'un coup et se refermait sur un « Enregistrer » : accorder la
	 * lecture du plan de culture à l'équipe n'a rien à voir avec l'accorder aux autres fermes, et
	 * lier ces décisions faisait dépendre quatre réponses du même geste.
	 */
	->post('doUpdateStructureRight', function($data) {

		$right = POST('right');
		$audience = POST('audience', 'int');

		if(
			in_array($right, \structure\CommunityRightLib::getRights($data->eStructure), TRUE) === FALSE or
			\structure\CommunityRightLib::isOptional($data->eStructure, $right) === FALSE
		) {
			throw new NotExpectedAction('Ce droit ne se règle pas ici');
		}

		$fw = new FailWatch();

		$cStructureShared = \structure\StructureLib::getSharedByUser($data->eUserOnline, $data->eStructure);

		$eStructureProducer = $cStructureShared[POST('structureProducer', 'int')] ?? new \structure\Structure();

		if(
			$eStructureProducer->empty() or
			\structure\MemberLib::isAdmin($data->eUserOnline, $eStructureProducer) === FALSE
		) {
			\structure\Affiliation::fail('structureProducer.remove', [$data->eStructure]);
		}

		if($fw->ok()) {

			$on = (POST('value', 'int') === 1);

			// Les rattachements se verrouillent, puis les droits de la ferme se relisent : deux publics
			// basculés ensemble partiraient sinon de la même valeur, et le second effacerait le premier.
			\structure\Affiliation::model()->beginTransaction();

				\structure\AffiliationLib::lockByCouple($eStructureProducer, $data->eStructure);

				$eStructureProducer = \structure\StructureLib::getSharedByUser($data->eUserOnline, $data->eStructure)[$eStructureProducer['id']] ?? new \structure\Structure();

				// Le rattachement a pu être retiré pendant l'attente du verrou.
				if($eStructureProducer->empty()) {
					\structure\Affiliation::model()->commit();
					\structure\Affiliation::fail('structureProducer.remove', [$data->eStructure]);
					$fw->validate();
				}

				$granted = fn(string $property) => $data->eStructure->getGrantedCommunityAudiences($property, $eStructureProducer[$property]);

				$rights = \structure\CommunityRightLib::getGrantChange($right, $audience, $on, $granted);

				\structure\AffiliationLib::setRights($eStructureProducer, $data->eStructure, $rights);

			\structure\Affiliation::model()->commit();

		}

		$fw->validate();

		throw new ReloadAction('structure', 'Affiliation::rightsUpdated');

	})
	->post('doRemoveStructure', function($data) {

		$fw = new FailWatch();

		// La ferme se relit dans les partagées et jamais dans le POST : un identifiant forgé
		// retirerait la ferme d'un tiers du groupe. Le contrôle d'administrateur double la lecture
		// et ne la répète pas — être l'auteur du rattachement ne dit rien du rôle qu'on a
		// aujourd'hui dans la ferme.
		$cStructureShared = \structure\StructureLib::getSharedByUser($data->eUserOnline, $data->eStructure);

		$eStructureProducer = $cStructureShared[POST('structureProducer', 'int')] ?? new \structure\Structure();

		if(
			$eStructureProducer->empty() or
			\structure\MemberLib::isAdmin($data->eUserOnline, $eStructureProducer) === FALSE
		) {
			\structure\Affiliation::fail('structureProducer.remove', [$data->eStructure]);
		}

		if($fw->ok()) {

			\structure\AffiliationLib::removeStructure($eStructureProducer, $data->eStructure);

		}

		$fw->validate();

		throw new ReloadAction('structure', 'Affiliation::deleted');

	});

new Page(function($data) {

		\user\ConnectionLib::checkLogged();

		$data->eStructure = \structure\StructureLib::getById(REQUEST('id'))->validate('canManage', 'isCommunity');

		$data->eCommunity = \structure\CommunityLib::getByStructure($data->eStructure);

	})
	/**
	 * Deux des trois ruptures, en panneau plutôt qu'en `data-confirm` : celui-ci passe par le
	 * `confirm()` du navigateur, qui ne rend que du texte brut.
	 *
	 * ⚠️ Les chiffres se préparent ici : le panneau les nomme, et une UI ne va pas chercher sa
	 * donnée. Ce sont les mêmes lectures que les écrans qu'ils résument — un compte calculé
	 * autrement finirait par contredire la liste qu'il annonce.
	 */
	->get('breakClose', function($data) {

		$data->farms = \structure\AffiliationLib::countStructuresByReader($data->eStructure, $data->eUserOnline);
		$data->members = \structure\MemberLib::countByStructure($data->eStructure);

		// L'abonnement que la suppression fait perdre au groupe, que le panneau dit avant son bouton.
		\structure\StructureLib::fillLostOffer($data->eStructure);

		throw new ViewAction($data);

	})
	->get('breakMember', function($data) {

		$data->eMember = \structure\MemberLib::getById(GET('member'));

		// Un membre parti n'a plus de ligne. Celui d'un autre groupe reçoit le même refus, qui ne dit donc pas s'il existe.
		if(
			$data->eMember->empty() or
			$data->eMember['structure']['id'] !== $data->eStructure['id']
		) {
			throw new FailAction('structure\Member::gone', [$data->eStructure]);
		}

		$data->cStructureShared = \structure\StructureLib::getSharedByUser($data->eMember['user'], $data->eStructure);
		$data->cSection = \structure\SectionLib::getByUser($data->eMember['user'], $data->eStructure);

		throw new ViewAction($data);

	})
	// Les départements que propose le périmètre d'intervention du profil, rappelés à chaque saisie, sous
	// la garde qui montre le champ.
	->post('queryDepartments', function($data) {

		if($data->eStructure->acceptCommunityDepartments() === FALSE) {
			throw new NotExistsAction();
		}

		$data->departments = \structure\CommunityLib::getDepartments(POST('query'), POST('exclude', 'array'));

		throw new ViewAction($data);

	})
	/**
	 * Un droit, un public, tout de suite.
	 *
	 * ⚠️ Écrite à la main là où `doUpdateProperties()` ferait l'affaire ailleurs, et pour une seule
	 * raison : le courriel se décide sur le passage de FAUX à VRAI, donc sur une **photo prise
	 * avant l'écriture**. Le gestionnaire du cadriciel ne rend la main qu'après, quand la valeur
	 * d'avant a disparu.
	 *
	 * ⚠️ **Une cellule à la fois, parce que c'est une décision à la fois.** Le tableau enregistrait
	 * ses quatre cases d'un bouton ; chacune est un réglage indépendant, et les lier faisait
	 * dépendre quatre décisions du même geste.
	 *
	 * ⚠️ Les mêmes deux gardes que l'enregistrement groupé, et pour les mêmes raisons : seuls les
	 * droits **au choix** — un droit imposé n'a pas d'interrupteur, et l'accepter ici laisserait un
	 * POST forgé vider une colonne que le type impose toujours — et seuls les droits **à public**,
	 * les autres se réglant là où ils produisent leur effet. Le public posté est borné aux publics
	 * que le type donne au droit : l'écran ne propose pas les autres, et une valeur écrite là ne se
	 * retirerait plus.
	 */
	->post('doUpdateShare', function($data) {

		$right = POST('right');
		$audience = POST('audience', 'int');

		if(
			in_array($right, \structure\CommunityRightLib::getRights($data->eStructure), TRUE) === FALSE or
			\structure\CommunityRightLib::isOptional($data->eStructure, $right) === FALSE or
			in_array($audience, $data->eStructure->getCommunityRightAudiences($right), TRUE) === FALSE
		) {
			throw new NotExpectedAction('Ce droit ne se règle pas ici');
		}

		$value = POST('value', 'int') === 1;

		// Le nombre de fermes prévenues que l'écran a fait confirmer : un envoi qui le tait n'a rien confirmé.
		$confirmed = POST('structures', '?int');

		if(
			$right === 'shareProduction' and
			$value and
			$confirmed === NULL
		) {
			throw new NotExpectedAction('Number of notified farms not confirmed');
		}

		$fw = new \FailWatch();

		// La colonne se relit sous verrou : deux publics basculés ensemble partiraient sinon de la même
		// valeur, et le second effacerait le premier. Le courriel se décide sur cette même lecture.
		\structure\Community::model()->beginTransaction();

			if(\structure\Community::model()->reloadForUpdate($data->eCommunity, [$right]) === FALSE) {
				\structure\Community::model()->commit();
				throw new NotExistsAction();
			}

			// ⚠️ Lu avant l'écriture : c'est le passage de FAUX à VRAI qui déclenche la demande aux
			// fermes, pas la valeur d'arrivée. Éteindre puis rallumer sans que rien ne change ne doit
			// pas renvoyer de courriel.
			$avant = $data->eCommunity[$right];
			$avant = ($avant instanceof \Set) ? $avant->get() : (int)$avant;

			$set = new \Set($avant);
			$set->value($audience, $value);

			// Les fermes sont prévenues sur ce qui **s'ajoute** : un public de plus est une demande neuve pour
			// elles, même si la colonne n'était pas vide.
			if(
				$right === 'shareProduction' and
				($set->get() & ~$avant) !== 0
			) {
				\structure\AffiliationLib::askProduction($data->eStructure, $confirmed);
			}

			if($fw->ok()) {
				$data->eCommunity[$right] = $set;
				\structure\CommunityLib::update($data->eCommunity, [$right]);
			}

		\structure\Community::model()->commit();

		$fw->validate();

		throw new ReloadAction('structure', 'Community::updated');

	})
	/**
	 * La première étape de la mise en route : ce que les membres liront du groupe.
	 *
	 * ⚠️ L'image n'est pas ici : `StructureLogoUi` poste pour son compte, comme sur l'écran de
	 * paramétrage. Cette action n'enregistre que la présentation.
	 */
	->post('doStartDescription', function($data) {

		$data->eStructure->validate('canManage', 'acceptPresentation');

		$fw = new \FailWatch();

		$data->eStructure->build(['description'], $_POST);

		$fw->validate();

		\structure\StructureLib::update($data->eStructure, ['description']);

		$fw->validate();

		throw new RedirectAction(\structure\CommunityStartUi::urlStep($data->eStructure, \structure\CommunityStartUi::getStepNumber($data->eStructure, 'feature'), POST('origin', \structure\CommunityStartUi::ORIGINS, \structure\CommunityStartUi::ORIGIN_HOME)));

	})
	/**
	 * La deuxième étape : une promotion par ligne, plusieurs d'un coup.
	 *
	 * Tout ou rien, comme les invitations de la dernière étape : une promotion refusée n'en laisse
	 * écrire aucune, et la liste corrigée se renvoie entière sans buter sur celles qui le seraient déjà.
	 *
	 * ⚠️ Les lignes vides se jettent avant `build()` et non par lui : « je n'ai qu'une promotion à
	 * créer » est un choix légitime, et le formulaire en propose toujours une de plus qu'on remplit.
	 *
	 * La première promotion est obligatoire (planche validée le 26/09/2026) : sans elle,
	 * personne n'a où entrer. Un envoi vide n'est donc refusé qu'au groupe qui n'en a encore aucune,
	 * et le refus se rattache au premier champ, le seul que l'écran marque obligatoire.
	 */
	->post('doStartSections', function($data) {

		$data->eStructure->validate('canManage');

		$fw = new \FailWatch();

		$names = array_filter(POST('name', 'string[]', []), fn(string $name) => $name !== '');

		if($names === [] and \structure\SectionLib::getByStructure($data->eStructure)->empty()) {
			\structure\Section::fail('name.first', wrapper: 'name[1]');
		}

		$cSection = \structure\SectionLib::prepareCollection($data->eStructure, $names);

		$fw->validate();

		\structure\SectionLib::createCollection($cSection);

		$fw->validate();

		throw new RedirectAction(\structure\CommunityStartUi::urlStep($data->eStructure, \structure\CommunityStartUi::getNextStepNumber($data->eStructure, 'feature'), POST('origin', \structure\CommunityStartUi::ORIGINS, \structure\CommunityStartUi::ORIGIN_HOME)));

	})
	/**
	 * La dernière étape : les invitations, au public ordinaire ou à l'équipe.
	 *
	 * ⚠️ Aucune invitation du parcours ne porte de sous-groupe : une promotion postée n'est jamais
	 * lue, et un POST forgé n'y rangerait personne.
	 *
	 * ⚠️ Les publics et leurs rôles sortent de `Structure::getAudienceRoles()`, la même
	 * table que l'écran : un public qu'elle ne nomme pas pour le type n'est ni proposé ni accepté.
	 *
	 * ⚠️ Le rôle se relit dans la liste des rôles du groupe et jamais dans la requête : un
	 * identifiant forgé ferait entrer un membre en administrateur.
	 */
	->post('doStartInvites', function($data) {

		$data->eStructure->validate('canManage');

		$fw = new \FailWatch();

		// ⚠️ Le public se relit dans la table des rôles du type et jamais dans la requête : elle
		// dit quels publics ce groupe propose, et c'est le même filtre que l'écran emploie.
		$roles = $data->eStructure->getAudienceRoles();

		$audience = POST('audience', 'string', 'member');

		if(array_key_exists($audience, $roles) === FALSE) {
			throw new NotExpectedAction('Ce type de groupe ne propose pas ce public');
		}

		$fqn = $roles[$audience];

		$eRole = \structure\RoleLib::getByStructure($data->eStructure)->find(fn(\structure\Role $eRole) => $eRole['fqn'] === $fqn)->first() ?? new \structure\Role();

		if($eRole->empty()) {
			throw new NotExpectedAction('Rôle '.$fqn.' absent de ce groupe');
		}

		// Tout ou rien, comme les invitations à une collecte (`quotation\InvitationLib::inviteCommunity()`) :
		// une adresse refusée n'en laisse partir aucune, et la liste corrigée se renvoie entière sans
		// buter sur celles qui seraient déjà parties.
		$cInvite = \structure\InviteLib::prepareCollection($data->eStructure, $eRole, POST('emails', 'string', ''));

		$fw->validate();

		\structure\InviteLib::createCollection($cInvite);

		// La troisième étape est la dernière : l'enregistrer termine le parcours, qui n'a plus
		// rien à proposer. Le drapeau s'éteint ici et non par un second geste de l'écran, sans
		// quoi une invitation envoyée laisserait le parcours ouvert sur une étape faite.
		$eFeature = \structure\FeatureLib::readByStructure($data->eStructure);
		$eFeature['hasStart'] = FALSE;

		\structure\FeatureLib::update($eFeature, ['hasStart']);

		$fw->validate();

		throw new RedirectAction(\structure\CommunityStartUi::urlFinish($data->eStructure, POST('origin', \structure\CommunityStartUi::ORIGINS, \structure\CommunityStartUi::ORIGIN_HOME)));

	})
	/**
	 * Le lien d'invitation d'un groupe, créé d'un clic et jamais à l'affichage.
	 *
	 * ⚠️ Sans adresse ni limite : c'est ce qui en fait un lien, réutilisable par qui l'ouvre.
	 *
	 * Le rôle est toujours celui du public ordinaire, jamais celui de l'équipe : un lien se
	 * transfère, et l'encadrement d'un groupe ne se distribue pas par un lien qu'on recopie.
	 */
	->post('doStartLink', function($data) {

		$data->eStructure->validate('canManage');

		$fw = new \FailWatch();

		$data->eInviteLink = \structure\InviteLib::createLinkByStructure($data->eStructure);

		$fw->validate();

		throw new ViewAction($data);

	})
	/**
	 * Les règles que le groupe écrit, sans courriel ni redemande.
	 *
	 * ⚠️ Rien ne se redemande quand elles changent : un texte n'ouvre aucun accès, c'est le
	 * périmètre qui le fait, et lui est gelé au rattachement. Une ferme lit toujours les règles en
	 * vigueur, elles ne sont donc pas versionnées non plus.
	 */
	->post('doUpdateRules', function($data) {

		$data->eStructure->validate('acceptRules');

		$fw = new \FailWatch();

		$data->eCommunity->build(['rules'], $_POST);

		$fw->validate();

		\structure\CommunityLib::update($data->eCommunity, ['rules']);

		$fw->validate();

		throw new ReloadAction('structure', 'Community::updated');

	})
	/**
	 * Allumer ou éteindre une fonctionnalité du groupe.
	 *
	 * ⚠️ La fonctionnalité postée se relit contre la déclaration : `accepts()` refuse ce que le
	 * type ne permet pas **et** ce qui n'est pas une fonctionnalité du tout, un POST forgé ne
	 * pouvant donc pas écrire dans une colonne voisine de `structureFeature`.
	 */
	->post('doUpdateFeature', function($data) {

		$feature = POST('feature', 'string');

		if($data->eStructure->acceptCommunityFeatureSetting($feature) === FALSE) {
			throw new NotExpectedAction('Ce type de groupe ne porte pas cette fonctionnalité');
		}

		$fw = new \FailWatch();

		$eFeature = \structure\FeatureLib::readByStructure($data->eStructure);

		// La valeur arrive sous `value` et se construit sous le nom de la colonne : l'analyseur HTML
		// abaisse les noms d'attributs, un `post-hasCommunityLearning` posterait `hascommunitylearning`.
		$eFeature->build([$feature], [$feature => POST('value')]);

		$fw->validate();

		\structure\FeatureLib::update($eFeature, [$feature]);

		throw new ReloadAction('structure', 'Community::updated');

	})
	->post('doExcludeStructure', function($data) {

		$fw = new FailWatch();

		// La ferme se relit dans celles du groupe, pour la même raison qu'au retrait côté ferme.
		// La ferme projet que le groupe possède n'y est pas : elle arrive par Structure.parent
		// et n'a aucun rattachement à supprimer.
		$cStructure = \structure\AffiliationLib::getStructuresByCommunity($data->eStructure, $data->eUserOnline);

		$eStructureProducer = $cStructure[POST('structureProducer', 'int')] ?? new \structure\Structure();

		if($eStructureProducer->empty()) {
			\structure\Affiliation::fail('structureProducer.remove', [$data->eStructure]);
		}

		if($fw->ok()) {

			\structure\AffiliationLib::excludeStructure($eStructureProducer, $data->eStructure);

		}

		$fw->validate();

		throw new ReloadAction('structure', 'Affiliation::deleted');

	});

/**
 * ⚠️ Quitter un groupe n'est pas l'administrer : ce panneau s'ouvre à tout membre, là où la
 * suppression du groupe et le retrait d'un tiers demandent `canManage`. Un bloc à part plutôt
 * qu'un contrôle assoupli, pour que la porte se lise sur la page et non dans une condition.
 */
new Page(function($data) {

		\user\ConnectionLib::checkLogged();

		$data->eStructure = \structure\StructureLib::getById(REQUEST('id'))->validate('canRead', 'isCommunity');

	})
	->get('breakLeave', function($data) {

		$data->eStructure->validate('canParticipate');

		$eMember = $data->eStructure->getMemberReal();

		$data->eMember = $eMember;
		$data->farms = \structure\AffiliationLib::countStructuresByReader($data->eStructure, $data->eUserOnline);
		$data->mine = \structure\StructureLib::getSharedByUser($data->eUserOnline, $data->eStructure)->count();

		// Le même compte que `MemberLib::leave()`, qui refusera : le panneau le dit avant.
		$data->lastAdmin = (
			$eMember['role']['admin'] and
			\structure\MemberLib::countAdminsByStructure($data->eStructure) <= 1
		);

		throw new ViewAction($data);

	});
?>
