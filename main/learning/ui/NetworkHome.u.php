<?php
namespace learning;

/**
 * L'accueil d'un réseau vu par son équipe (`/groupe/{id}`), dans la présentation de l'accueil d'une
 * structure : la date et les raccourcis en tête, puis les colonnes « À faire » et « À suivre », en
 * onglets au téléphone (`\dashboard\DashboardUi::getColumnsGrid()`). « À faire » reste affichée
 * vide, et dit qu'il n'y a rien à faire : c'est la colonne que l'équipe vient lire.
 * « À suivre » range les tuiles que l'accueil montrait avant, telles quelles, puis qui arrive et qui
 * part (`getMoves()`).
 *
 * Le nœud `#dashboard` borne les sélecteurs de `dashboard.css`, chargée par `DashboardUi`.
 */
class NetworkHomeUi {

	/**
	 * `$today` vient de `\dashboard\DashboardLib::getToday()`, `$todo` de `NetworkHomeLib::getTodo()`,
	 * `$figures` est le rendu des deux chiffres de la bande, `$follow` les tuiles de « À suivre » et
	 * `$below` la tuile des dernières inscriptions. Celle-ci est un tableau à quatre colonnes : dans
	 * une colonne de la grille, ses cellules se chevaucheraient, elle passe donc en pleine largeur sous
	 * la grille. `$creations` vient de `NetworkHomeLib::getCreations()`, `$onboarding` dit que l'appel à inviter est affiché
	 * au-dessus.
	 * Maquette « groupe-maquette-r9 ».
	 */
	public function get(\structure\Structure $eStructure, array $today, array $todo, string $figures, array $follow, string $below, array $creations, bool $onboarding): string {

		$ui = new \dashboard\DashboardUi();

		$h = '<div id="dashboard">';

			$h .= '<div class="dashboard-head-type">';
				// Les deux chiffres à droite de la semaine, où la bande les portait à droite du titre.
				$h .= \dashboard\DashboardUi::getHeadDate($today, $figures);
				$h .= $this->getShortcuts($eStructure, $creations, $onboarding);
			$h .= '</div>';

			// « Bilan » n'a rien sur un réseau : ses deux colonnes se partagent la largeur (`learning.css`).
			$h .= '<div class="dashboard-board dashboard-columns learning-home-columns">';
				$h .= $ui->getColumnsGrid($eStructure, [
					\dashboard\DashboardSetting::TODO => $this->getTodo($eStructure, $todo),
					\dashboard\DashboardSetting::FOLLOW => implode('', $follow),
					\dashboard\DashboardSetting::REVIEW => ''
				]);

				if($below !== '') {
					// L'écart des colonnes de la grille (`--space-xl`), au-dessus de la tuile comme entre deux tuiles.
					$h .= \main\DesignUi::getTiles($below, ['1'], 'mt-2');
				}
			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * L'accueil d'un encadrant de formations qui n'est pas de l'équipe : la tête datée avec les deux
	 * chiffres de la bande, la prochaine date qu'il anime (`DateUpcomingUi::getSupervisedCard()`) à côté
	 * de `$dates`, la tuile des dates à venir de ses formations, qui mène à toutes ses dates, passées
	 * comprises, puis les questionnaires qu'il a à envoyer dans la file de l'équipe. `$others` porte les
	 * tuiles de l'adhérent, `$below` ses dernières inscriptions. `$supervision` vient de
	 * `NetworkHomeLib::getSupervision()`.
	 * Planche « formations-compta-accueil-encadrant » (piste C).
	 */
	public function getSupervision(\structure\Structure $eStructure, array $today, string $figures, array $supervision, string $dates, string $others, string $below): string {

		$ui = new \dashboard\DashboardUi();

		$card = $supervision['eDateNext']->notEmpty() ? new DateUpcomingUi()->getSupervisedCard($supervision['eDateNext']) : '';

		$h = '<div id="dashboard">';

			$h .= '<div class="dashboard-head-type">';
				$h .= \dashboard\DashboardUi::getHeadDate($today, $figures);
			$h .= '</div>';

			if($card !== '' and $dates !== '') {
				$h .= \main\DesignUi::getTiles(\main\DesignUi::getTiles($card.$dates, ['2', 'even'], 'util-tile-wide'), class: 'mt-2');
			} else if($card !== '') {
				$h .= \main\DesignUi::getTiles($card, ['2'], 'mt-2');
			} else if($dates !== '') {
				// La tuile des dates, seule, prend la largeur (`DateUpcomingUi::getDashboard()`, `$wide`).
				$h .= \main\DesignUi::getTiles($dates, ['1'], 'mt-2');
			} else {
				$tile = '<div class="util-tile util-tile-wide">';
					$tile .= $this->getTitle('mortarboard-fill', s("Formations"));
					$tile .= '<div class="util-empty"><p>'.s("Les formations que vous encadrez n'ont pas de date à venir.").'</p></div>';
					$tile .= \structure\StructureCommunityUi::getDashboardMore(DateUpcomingUi::url($eStructure), s("Toutes les dates"));
				$tile .= '</div>';

				$h .= \main\DesignUi::getTiles($tile, ['1'], 'mt-2');
			}

			// Les questionnaires à envoyer des seules dates qu'il a animées, sous le geste de l'équipe. Ils
			// viennent après la prochaine séance (piste C) : une date finie n'a plus sa place sur la carte.
			if($supervision['cDateSurvey']->notEmpty()) {
				$h .= \main\DesignUi::getTiles('<div class="util-tile util-tile-wide dashboard-queue is-stacked">'.$ui->getQueueGroup($this->getTitle('mortarboard-fill', s("À faire")), $this->getSurveyLines($supervision['cDateSurvey'])).'</div>', ['1'], 'mt-2');
			}

			if($others !== '') {
				$h .= '<div class="mt-2">'.$others.'</div>';
			}

			if($below !== '') {
				$h .= \main\DesignUi::getTiles($below, ['1'], 'mt-2');
			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * L'accueil d'un producteur du réseau : la tête datée avec les deux chiffres de la bande, ce qui attend sa saisie à côté de
	 * sa ferme, de `$courses`, la tuile de ses formations, et de la présentation du réseau. Sans rien à saisir, les tuiles se
	 * partagent la largeur et la file ne parait pas : un producteur n'a pas à lire qu'il n'a rien à faire. `$member` vient de
	 * `NetworkHomeLib::getMember()`.
	 * Maquette « groupe-maquette-r3 ».
	 */
	public function getMember(\structure\Structure $eStructure, array $today, string $figures, array $member, string $courses): string {

		$todo = $this->getMemberTodo($eStructure, $member);
		$farm = $this->getMemberFarm($eStructure, $member);

		$getPresentation = function(string $class) use($eStructure): string {

			if($eStructure['description'] === NULL) {
				return '';
			}

			return '<div class="util-tile'.$class.'">'.$this->getTitle('info-circle', \structure\StructureUi::getText($eStructure, 'propertyPresentation')).new \editor\EditorUi()->value($eStructure['description']).'</div>';

		};

		$h = '<div id="dashboard">';

			$h .= '<div class="dashboard-head-type">';
				$h .= \dashboard\DashboardUi::getHeadDate($today, $figures);
			$h .= '</div>';

			if($todo !== '') {

				$h .= '<div class="dashboard-board dashboard-columns learning-home-columns">';
					$h .= new \dashboard\DashboardUi()->getColumnsGrid($eStructure, [
						\dashboard\DashboardSetting::TODO => '<div class="util-tile dashboard-queue is-stacked">'.$todo.'</div>',
						\dashboard\DashboardSetting::FOLLOW => $farm.$courses.$getPresentation(''),
						\dashboard\DashboardSetting::REVIEW => ''
					]);
				$h .= '</div>';

			} else {
				$h .= \main\DesignUi::getTiles($farm.$courses.$getPresentation(' util-tile-wide'), ['2'], 'mt-2');
			}

		$h .= '</div>';

		return $h;

	}

	/** Les relevés de prix à remplir, puis les essais à saisir, chacun en une ligne. Vide quand rien n'attend le producteur. */
	private function getMemberTodo(\structure\Structure $eStructure, array $member): string {

		$ui = new \dashboard\DashboardUi();

		$h = '';

		if($member['cCollect']->notEmpty()) {

			$count = $member['cCollect']->count();
			$eCollect = $member['cCollect']->first();

			$arguments = ['collect' => encode($eCollect['name']), 'date' => \util\DateUi::textual($eCollect['endsAt'], \util\DateUi::DAY_MONTH)];

			$h .= $ui->getQueueGroup($this->getTitle(\structure\StructureUi::getCommunityTabIcon('quotation'), s("Relevés de prix")), [
				$this->getLine(
					$count,
					p("relevé à remplir", "relevés à remplir", $count),
					($count === 1) ? s("{collect}, jusqu'au {date}", $arguments) : p("{collect}, jusqu'au {date}, et {value} autre", "{collect}, jusqu'au {date}, et {value} autres", $count - 1, $arguments),
					($count === 1) ? \quotation\CollectUi::url($eStructure, $eCollect) : \quotation\CommunityUi::url($eStructure),
					s("Saisir mes prix")
				)
			]);

		}

		if($member['cParticipant']->notEmpty()) {

			$count = $member['cParticipant']->count();
			$eParticipant = $member['cParticipant']->first();
			$trial = encode($eParticipant['trial']['name']);

			if($count > 1) {
				$why = p("{trial} et {value} autre essai", "{trial} et {value} autres essais", $count - 1, ['trial' => $trial]);
			} else {
				$why = $eParticipant->isStarted() ? s("{value}, saisie commencée", $trial) : s("{value}, saisie pas encore commencée", $trial);
			}

			$h .= $ui->getQueueGroup($this->getTitle(\structure\StructureUi::getCommunityTabIcon('trial'), s("Essais variétaux")), [
				$this->getLine(
					$count,
					p("saisie attendue", "saisies attendues", $count),
					$why,
					($count === 1) ? \trial\ParticipantUi::urlEntry($eParticipant['trial']) : \structure\StructureUi::urlCommunityTrial($eStructure),
					($count === 1) ? \trial\ParticipantUi::getEntryLabel($eParticipant) : s("Voir mes essais")
				)
			]);

		}

		return $h;

	}

	/**
	 * « Ma ferme » : celles que le producteur partage, ou le geste qui lui en donne une à partager. Vide pour qui vient au
	 * réseau pour autre chose, à qui aucune ferme n'est demandée (`StructureCommunityLib::getState()`).
	 */
	private function getMemberFarm(\structure\Structure $eStructure, array $member): string {

		$cStructureShared = $member['cStructureShared'];

		if($cStructureShared->notEmpty()) {

			$h = '';

			foreach($cStructureShared as $eStructureShared) {

				$h .= '<div'.($h === '' ? '' : ' class="mt-2"').'>';
					$h .= \structure\StructureNetworkUi::getFarm($eStructureShared, \structure\StructureNetworkUi::getFarmVisibility($eStructureShared));
					$h .= '<div class="flex-buttons mt-1"><a href="'.\structure\SystemUi::urlUpdateShare($eStructureShared['eSystem']).'" class="btn btn-sm btn-outline-primary">'.s("Décrire ma ferme").'</a></div>';
				$h .= '</div>';

			}

			$h .= \structure\StructureCommunityUi::getDashboardMore(\structure\StructureUi::urlCommunityFarmsMine($eStructure), s("Mes fermes dans ce réseau"));

			return '<div class="util-tile">'.$this->getTitle('house-door-fill', p("Ma ferme", "Mes fermes", $cStructureShared->count())).$h.'</div>';

		}

		if($member['state'] === \structure\StructureCommunityLib::SHARE) {
			$h = '<p>'.s("Vous n'avez pas partagé de ferme avec ce réseau.").'</p>';
			$h .= '<a href="'.\structure\StructureUi::urlCommunityFarmsMine($eStructure).'" class="btn btn-outline-primary">'.s("Partager une ferme").'</a>';
		} else if($member['state'] === \structure\StructureCommunityLib::FARM) {
			$h = '<p>'.s("Créez une ferme pour pouvoir la partager avec ce réseau.").($member['hasProducer'] ? ' '.s("Seul un administrateur d'une ferme peut la partager.") : '').'</p>';
			$h .= '<a href="'.\structure\StructureNetworkUi::urlCreateProducer($eStructure).'" class="btn btn-outline-primary">'.s("Créer ma ferme").'</a>';
		} else {
			return '';
		}

		return '<div class="util-tile">'.$this->getTitle('house-door-fill', s("Ma ferme")).$h.'</div>';

	}

	/**
	 * Les raccourcis, une création par fonctionnalité que le réseau a ouverte, chacune à qui la route qu'elle
	 * ouvre l'accepte (`NetworkHomeLib::getCreations()`). Les listes se rejoignent par les tuiles. L'invitation se tait sous
	 * l'appel à inviter, dont elle est déjà le bouton, et la croix qui le ferme la rend (`StructureCommunityUi::getOnboardingCreated()`).
	 */
	private function getShortcuts(\structure\Structure $eStructure, array $creations, bool $onboarding): string {

		$chip = fn(string $url, string $icon, string $label, string $class = '', array $attributes = []): string => \main\DesignUi::getChip('a', \Asset::icon($icon).' '.$label, states: ['link'], class: $class, attributes: ['href' => $url] + $attributes);

		$chips = '';

		if($creations['course']) {
			$chips .= $chip('/learning/course:create?community='.$eStructure['id'], 'plus-circle', s("Nouvelle formation"));
		}

		if($creations['collect']) {
			$chips .= $chip('/quotation/community:openCollect?id='.$eStructure['id'], \structure\StructureUi::getCommunityTabIcon('quotation'), s("Ouvrir une collecte"));
		}

		if($creations['trial']) {
			$chips .= $chip('/trial/trial:create?community='.$eStructure['id'], \structure\StructureUi::getCommunityTabIcon('trial'), s("Créer un essai"));
		}

		if($creations['member']) {
			$chips .= $chip('/structure/invite:createMember?structure='.$eStructure['id'], 'person-plus-fill', s("Inviter des membres"), $onboarding ? 'hide' : '', ['data-ref' => 'onboarding-invite']);
		}

		if($chips === '') {
			return '';
		}

		$h = '<div class="dashboard-head-shortcuts">';
			$h .= \main\DesignUi::getChips($chips, 'lg');
		$h .= '</div>';

		return $h;

	}

	/**
	 * La tuile « Membres » : qui a rejoint et qui a quitté le réseau (`NetworkHomeLib::getMoves()`), les derniers en
	 * liste. Sans mouvement, pas de tuile. Le nom mène à la page de l'adhésion ou, pour une personne partie, à sa fiche.
	 */
	public function getMoves(\structure\Structure $eStructure, array $moves): string {

		if($moves['cElement']->empty()) {
			return '';
		}

		$arrivals = p("arrivée en {days} jours", "arrivées en {days} jours", $moves['arrivals'], ['days' => $moves['days']]);

		if($moves['departures'] === 0) {
			$h = \structure\StructureCommunityUi::getDashboardFigure($moves['arrivals'], $arrivals);
		} else {
			$h = \main\DesignUi::getFiguresLine([
				\main\DesignUi::getFiguresLineItem((string)$moves['arrivals'], $arrivals),
				\main\DesignUi::getFiguresLineItem((string)$moves['departures'], p("départ", "départs", $moves['departures']))
			]);
		}

		$rows = '';

		foreach($moves['cElement'] as $eElement) {

			[$url, $name, $details] = ($eElement instanceof \structure\Member) ? $this->getArrival($eElement) : $this->getDeparture($eElement);

			$cells = '<div>';
				$cells .= '<a href="'.$url.'"><b>'.$name.'</b></a>';
				$cells .= '<div class="util-annotation">'.$details.'</div>';
			$cells .= '</div>';
			$cells .= '<span class="util-annotation">'.\util\DateUi::numeric($eElement['movedAt'], \util\DateUi::DAY_MONTH).'</span>';

			$rows .= \main\DesignUi::getRow('div', $cells);

		}

		$h .= \main\DesignUi::getRows($rows, attributes: ['style' => '--util-row-wrap: nowrap']);
		$h .= \structure\StructureCommunityUi::getDashboardMore(\structure\StructureUi::urlCommunityMembers($eStructure), s("Tous les membres"));

		return \structure\StructureCommunityUi::getDashboardTile('members', s("Membres"), $h);

	}

	/** L'adresse, le nom et le détail d'une arrivée : ses fermes, à défaut son rôle, puis ses sous-groupes. */
	private function getArrival(\structure\Member $eMember): array {

		$details = $eMember['cStructure']->notEmpty() ? $eMember['cStructure']->getColumn('name') : [$eMember['role']['name']];

		return [
			'/structure/member:show?id='.$eMember['id'],
			$eMember['user']->getName(),
			encode(implode(' · ', [...$details, ...$eMember['cSection']->getColumn('name')]))
		];

	}

	/** L'adresse, le nom et le détail d'un départ, suivi des fermes de la fiche, que le réseau peut suivre encore. */
	private function getDeparture(\network\Person $ePerson): array {

		return [
			\network\PersonUi::url($ePerson),
			encode(\network\PersonUi::getName($ePerson)),
			$ePerson['cProducer']->notEmpty() ?
				s("A quitté le réseau · {value}", encode(implode(' · ', $ePerson['cProducer']->getColumn('name')))) :
				s("A quitté le réseau")
		];

	}

	/**
	 * La file de « À faire », sous les titres de la maquette, « Formations » puis « Membres ». Sans
	 * ligne, la tuile dit qu'il n'y a rien à faire.
	 */
	private function getTodo(\structure\Structure $eStructure, array $todo): string {

		$ui = new \dashboard\DashboardUi();

		$items = [];

		if($todo['requested'] !== NULL) {

			[$url, $label] = $this->getRequestedLink($eStructure, $todo['requested']);

			$items[] = $this->getLine(
				$todo['requested']['count'],
				p("demande d'inscription à confirmer", "demandes d'inscription à confirmer", $todo['requested']['count']),
				$this->getCourses($todo['requested']['cCourse']),
				$url,
				$label
			);

		}

		if($todo['waiting'] !== NULL) {
			$items[] = $this->getLine(
				$todo['waiting']['count'],
				p("personne en liste d'attente", "personnes en liste d'attente", $todo['waiting']['count']),
				$this->getCourses($todo['waiting']['cCourse']),
				$todo['waiting']['eDate']->notEmpty() ? DateEnrollmentUi::urlList($todo['waiting']['eDate']) : DateUpcomingUi::url($eStructure).'?state='.DateLib::STATE_WAITING,
				s("Voir les inscrits")
			);
		}

		if($todo['cCourseDraft']->notEmpty()) {

			$cCourseDraft = $todo['cCourseDraft'];
			$drafts = $cCourseDraft->count();

			if($drafts === 1) {
				$eCourse = $cCourseDraft->first();
				$why = s("{course}, le {date}", ['course' => encode($eCourse['name']), 'date' => \util\DateUi::textual($eCourse['firstStartAt'], \util\DateUi::DAY_MONTH)]);
				$url = '/learning/course:publish?id='.$eCourse['id'];
				$label = s("Publier");
			} else {
				$why = $this->getCourses($cCourseDraft);
				$url = '/groupe/'.$eStructure['id'].'/formations?state='.CourseLib::STATE_DRAFT;
				// La liste des brouillons les montre tous, datés ou non, quand la ligne ne compte que les datés.
				$label = s("Voir tous les brouillons");
			}

			$items[] = $this->getLine($drafts, p("brouillon avec une date", "brouillons avec une date", $drafts), $why, $url, $label);

		}

		if($todo['reviews'] !== NULL) {
			$items[] = $this->getLine(
				$todo['reviews']['count'],
				p("avis à lire", "avis à lire", $todo['reviews']['count']),
				$this->getCourses($todo['reviews']['cCourse']),
				ReviewUi::urlInbox($eStructure),
				s("Voir les avis")
			);
		}

		array_push($items, ...$this->getSurveyLines($todo['cDateSurvey']));
		array_push($items, ...$this->getClosingLines($eStructure, $todo['cDateAttendance'], $todo['cDateCertificate'], $todo['certificateGrouped']));

		$h = '';

		if($items !== []) {
			$h .= $ui->getQueueGroup($this->getTitle('mortarboard-fill', s("Formations")), $items);
		}

		if($todo['invites'] !== NULL) {
			$h .= $ui->getQueueGroup($this->getTitle('people-fill', s("Membres")), [$this->getInvites($eStructure, $todo['invites'])]);
		}

		if($h === '') {
			return '<div class="util-tile util-tile-wide"><div class="util-empty"><p>'.s("Rien à faire aujourd'hui").'</p></div></div>';
		}

		return '<div class="util-tile util-tile-wide dashboard-queue is-stacked">'.$h.'</div>';

	}

	/**
	 * Une ligne par date dont le questionnaire attend son envoi, dans la tuile « À faire ». Le geste ouvre
	 * le panneau d'envoi, après lequel l'accueil se recharge sans la ligne.
	 */
	private function getSurveyLines(\Collection $cDate): array {

		$items = [];

		foreach($cDate as $eDate) {

			$recipients = $eDate->countSurveyRecipients();

			$items[] = $this->getLine(
				$recipients,
				p("stagiaire à qui envoyer le questionnaire", "stagiaires à qui envoyer le questionnaire", $recipients),
				$this->getDateCourse($eDate),
				'/learning/date:sendSurvey?id='.$eDate['id'],
				s("Envoyer le questionnaire")
			);

		}

		return $items;

	}

	/**
	 * Les dates VIVEA passées à clôturer (`NetworkHomeLib::getClosing()`) : une ligne par date à pointer,
	 * qui mène à sa page, puis une ligne par date qui attend ses certificats, dont le geste ouvre le
	 * panneau du mail de clôture. Tant que le PDF de VIVEA manque, elle nomme son dépôt et compte les
	 * présents qui l'attendent ; déposé, elle compte ceux qui restent à servir. Groupées
	 * (`$certificateGrouped`), une seule ligne les compte toutes et mène à leur liste. Elle les nomme date
	 * par date : deux dates d'une même formation font deux entrées, comme dans le compte.
	 */
	private function getClosingLines(\structure\Structure $eStructure, \Collection $cDateAttendance, \Collection $cDateCertificate, bool $certificateGrouped): array {

		$items = [];

		foreach($cDateAttendance as $eDate) {
			$items[] = $this->getLine(
				$eDate['confirmed'],
				p("présence à pointer", "présences à pointer", $eDate['confirmed']),
				$this->getDateCourse($eDate),
				DateEnrollmentUi::urlList($eDate),
				s("Pointer les présences")
			);
		}

		if($certificateGrouped) {

			$cCourse = new \Collection();

			foreach($cDateCertificate as $eDate) {
				$cCourse[] = $eDate['course'];
			}

			$items[] = $this->getLine(
				$cDateCertificate->count(),
				p("date dont les certificats VIVEA restent à envoyer", "dates dont les certificats VIVEA restent à envoyer", $cDateCertificate->count()),
				$this->getCourses($cCourse),
				DateUpcomingUi::url($eStructure).'?state='.DateLib::STATE_CLOSING,
				s("Voir les dates")
			);

			return $items;

		}

		foreach($cDateCertificate as $eDate) {

			$why = s("{date}, {attended}", [
				'date' => $this->getDateCourse($eDate),
				'attended' => DateUpcomingUi::getAttended($eDate)
			]);

			$items[] = ($eDate['certificateHash'] === NULL) ?
				$this->getLine($eDate['attendedVivea'], p("stagiaire attend son certificat VIVEA", "stagiaires attendent leur certificat VIVEA", $eDate['attendedVivea']), $why, DateCertificateUi::urlPanel($eDate), s("Déposer le PDF de VIVEA")) :
				$this->getLine($eDate['closingToMail'], p("stagiaire à qui envoyer les documents de fin de formation", "stagiaires à qui envoyer les documents de fin de formation", $eDate['closingToMail']), $why, DateCertificateUi::urlPanel($eDate), s("Envoyer les documents"));

		}

		return $items;

	}

	/**
	 * La formation d'une date et tous ses jours, comme le panneau d'envoi les écrit : la ligne ne vient
	 * qu'au dernier.
	 */
	private function getDateCourse(Date $eDate): string {
		return s("{course}, {days}", ['course' => encode($eDate['course']['name']), 'days' => lcfirst(DateUi::getDays($eDate, withYear: FALSE))]);
	}

	/**
	 * La ligne des invitations : la plus ancienne se renvoie d'ici quand elle est seule et que
	 * `Invite::acceptResend()` l'accepte, sinon le geste ouvre l'invitation ou la liste des membres.
	 */
	private function getInvites(\structure\Structure $eStructure, array $invites): string {

		$eInvite = $invites['eInvite'];
		$sentAt = \util\DateUi::numeric($eInvite['createdAt'], \util\DateUi::DAY_MONTH);

		if($invites['count'] > 1) {
			$why = s("la plus ancienne envoyée le {value}", $sentAt);
			$button = '<a href="'.\structure\StructureUi::urlCommunityMembers($eStructure).'" class="btn btn-outline-secondary">'.s("Voir les invitations").'</a>';
		} else {

			$why = s("envoyée le {value}", $sentAt);

			$button = $invites['resend'] ?
				'<a data-ajax="/structure/invite:doResend" post-id="'.$eInvite['id'].'" class="btn btn-outline-secondary" data-waiter>'.s("Renvoyer l'invitation").'</a>' :
				'<a href="/structure/invite:show?id='.$eInvite['id'].'" class="btn btn-outline-secondary">'.s("Voir l'invitation").'</a>';

		}

		return new \dashboard\DashboardUi()->getQueueLine($invites['count'], p("invitation sans réponse depuis une semaine", "invitations sans réponse depuis une semaine", $invites['count']), $why, NULL).$button;

	}

	/**
	 * Le geste de la ligne des demandes, sa cible et son libellé ensemble, que le libellé dise où le bouton
	 * mène (`NetworkHomeLib::REQUESTED_*`). Les libellés nomment ce que la page montre, comme les autres
	 * lignes : « Voir les inscrits » est celui de la liste d'attente, qui mène à la même liste.
	 *
	 * @return array{0: string, 1: string} l'adresse, puis le libellé
	 */
	public function getRequestedLink(\structure\Structure $eStructure, array $requested): array {

		return match($requested['target']) {
			NetworkHomeLib::REQUESTED_DATE => [DateEnrollmentUi::urlList($requested['eDate']), s("Voir les inscrits")],
			NetworkHomeLib::REQUESTED_COURSE => [ProgressUi::urlTrack($requested['eCourse']), s("Voir le suivi")],
			NetworkHomeLib::REQUESTED_ENROLLMENTS => [DateEnrollmentLastUi::url($eStructure), s("Voir les inscriptions")],
			NetworkHomeLib::REQUESTED_DATES => [DateUpcomingUi::url($eStructure).'?state='.DateLib::STATE_REQUESTED, s("Voir les dates")]
		};

	}

	private function getLine(int $count, string $what, string $why, string $url, string $label): string {
		return new \dashboard\DashboardUi()->getQueueLine($count, $what, $why, NULL).'<a href="'.$url.'" class="btn btn-outline-secondary">'.$label.'</a>';
	}

	/** Le nom de la première formation, et combien d'autres la suivent. */
	private function getCourses(\Collection $cCourse): string {

		$name = encode($cCourse->first()['name']);
		$others = $cCourse->count() - 1;

		if($others === 0) {
			return $name;
		}

		return p("{course} et {value} autre formation", "{course} et {value} autres formations", $others, ['course' => $name]);

	}

	/** Le titre d'une suite de lignes, à la pastille neutre : un réseau n'a pas d'univers de structure. */
	private function getTitle(string $icon, string $title): string {
		return '<h3 class="util-tile-title"><span class="util-icon util-icon-sm util-icon-round util-icon-muted">'.\Asset::icon($icon).'</span>'.$title.'</h3>';
	}

}
?>
