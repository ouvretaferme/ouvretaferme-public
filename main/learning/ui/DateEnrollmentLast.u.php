<?php
namespace learning;

/**
 * Les dernières inscriptions reçues sur les dates à venir d'un réseau et les dernières annulations,
 * chacune avec les places prises de sa date à cet instant, mêlées aux inscriptions à ses formations
 * en ligne (`NetworkHomeLib::getLastEnrollments()`) : quelques lignes sur le tableau de bord, et un
 * onglet de ses formations, à côté des prochaines dates. Une demande se confirme sur sa ligne, et le nom
 * de la formation mène à la liste des inscrits de la date ou au suivi de la formation en ligne. Sous 768 px,
 * chaque ligne se lit en rang qui mène entier à cette page (`util-table-stack-compact`).
 */
class DateEnrollmentLastUi {

	public function __construct() {
		\Asset::css('learning', 'learning.css');
		\Asset::js('learning', 'learning.js');
	}

	public static function url(\structure\Structure $eStructure): string {
		return '/groupe/'.$eStructure['id'].'/formations/inscriptions';
	}

	/**
	 * La tuile du tableau de bord, sur toute la largeur : la liste garde ses quatre colonnes.
	 * `$withLink` mène à l'onglet des inscriptions, réservé à l'équipe : l'encadrant n'a pas le lien.
	 */
	public function getDashboard(\structure\Structure $eStructure, \Collection $cEnrollmentLast, bool $withLink = TRUE): string {

		if($cEnrollmentLast->empty()) {
			return '';
		}

		$h = $this->getList($cEnrollmentLast);

		if($withLink) {
			$h .= \structure\StructureCommunityUi::getDashboardMore(self::url($eStructure), s("Toutes les inscriptions"));
		}

		return \structure\StructureCommunityUi::getDashboardTile('learning', s("Dernières inscriptions aux formations"), $h, wide: TRUE);

	}

	/**
	 * L'onglet des formations, que l'onglet nomme déjà. Vide, il dit ce qu'il lit : une inscription à
	 * une date passée n'y entre pas (`NetworkHomeLib::getLastEnrollments()`).
	 */
	public function getTab(\Collection $cEnrollmentLast): string {

		if($cEnrollmentLast->empty()) {
			return \main\DesignUi::getBlockEmpty(s("Aucune inscription à une date à venir ou à une formation en ligne"));
		}

		return '<div class="mb-2">'.$this->getList($cEnrollmentLast).'</div>';

	}

	protected function getList(\Collection $cEnrollmentLast): string {

		$h = '<div class="util-table util-table-hover learning-table-last util-table-stack util-table-stack-compact util-list-cards">';

			$h .= '<div class="util-table-head">';
				$h .= '<div>'.s("Stagiaire").'</div>';
				$h .= '<div>'.s("Formation").'</div>';
				$h .= '<div>'.s("Reçue ou annulée le").'</div>';
				$h .= '<div>'.s("Places").'</div>';
			$h .= '</div>';

			foreach($cEnrollmentLast as $eEnrollmentLast) {
				$h .= ($eEnrollmentLast instanceof Enrollment) ? $this->getOnlineRow($eEnrollmentLast) : $this->getDateRow($eEnrollmentLast);
			}

		$h .= '</div>';

		return $h;

	}

	protected function getDateRow(DateEnrollment $eDateEnrollment): string {

		$eDate = $eDateEnrollment['date'];
		$structure = DateEnrollmentUi::getStructure($eDateEnrollment);

		$hasStructure = (
			$eDateEnrollment['structure']->notEmpty() or
			$eDateEnrollment['structureName'] !== NULL
		);

		if($eDateEnrollment['status'] === DateEnrollment::CANCELED) {

			// L'annulation n'a pas de pastille, plus haute qu'une ligne de texte, qui poussait le moment contre la
			// barre des places (décidé le 2026-12-05).
			$state = '<span class="util-annotation">'.match($eDateEnrollment['canceledBy']) {
				DateEnrollment::USER => s("Annulée par le stagiaire"),
				DateEnrollment::COMMUNITY => s("Annulée par l'équipe du réseau")
			}.'</span>';
			$when = self::getWhen($eDateEnrollment['canceledAt']).'<div class="util-table-stack-table-only">'.$state.'</div>';

		} else {

			$state = ($eDateEnrollment['status'] === DateEnrollment::REQUESTED) ? self::getRequested($eDateEnrollment, '/learning/dateEnrollment:doConfirm') : '';
			$when = self::getWhen($eDateEnrollment['requestedAt'], $state);

		}

		return $this->getRow(
			$eDateEnrollment->getName(),
			$structure,
			DateEnrollmentUi::urlList($eDate),
			$eDate['course'],
			DateUpcomingUi::getDay($eDate, $hasStructure ? self::getCardStructure($structure) : '', self::getCardState($state)),
			$when,
			$this->getSeats($eDate)
		);

	}

	/**
	 * Le rang d'une inscription à une formation en ligne : « En ligne » à la place du jour, et une cellule
	 * vide à la place de la barre, une formation en ligne n'ayant pas de places. La formation mène à son
	 * suivi.
	 */
	protected function getOnlineRow(Enrollment $eEnrollment): string {

		$structure = EnrollmentUi::getStructure($eEnrollment);
		$requested = ($eEnrollment['status'] === Enrollment::REQUESTED);
		$state = $requested ? self::getRequested($eEnrollment, '/learning/enrollment:doConfirm') : '';

		$day = '<div class="learning-dates-day">';
			$day .= '<span>'.($eEnrollment['structure']->notEmpty() ? self::getCardStructure($structure).' ' : '').'<span class="util-annotation">'.s("En ligne").'</span></span>';
			$day .= self::getCardState($state);
		$day .= '</div>';

		$when = self::getWhen($eEnrollment['createdAt'], $state);

		// Dessous, la prise en charge que la demande réclame, comme l'annulation se dit sous son moment.
		if($requested and $eEnrollment['fundingRequested'] === TRUE) {
			$when .= '<div class="util-annotation util-table-stack-table-only">'.s("Prise en charge demandée").'</div>';
		}

		return $this->getRow(
			$eEnrollment['user']->getName(),
			$structure,
			ProgressUi::urlTrack($eEnrollment['course']),
			$eEnrollment['course'],
			$day,
			$when,
			'<div class="util-table-stack-table-only"></div>'
		);

	}

	/**
	 * Un rang, aux mêmes cellules pour une date et pour une formation en ligne. Au téléphone, il tient en
	 * trois lignes (décidé le 2026-12-24) : le nom et le jour de l'événement ; la formation, coupée au bord du
	 * rang, que la page ouverte donne entière ; la structure et la date suivie, l'état au bout. Une personne
	 * inscrite à titre personnel n'y a pas de structure. L'heure, la prise en charge et les places se lisent
	 * au bureau.
	 */
	protected function getRow(string $name, string $structure, string $url, Course $eCourse, string $day, string $when, string $seats): string {

		$h = '<div class="util-table-row util-table-row-open">';
			$h .= '<div>';
				$h .= '<b class="util-list-subject">'.$name.'</b>';
				$h .= '<div class="util-annotation util-text-ellipsis util-table-stack-table-only">'.$structure.'</div>';
			$h .= '</div>';
			$h .= '<div class="util-table-stack-block">';
				$h .= '<div class="learning-table-last-course"><a href="'.$url.'">'.encode($eCourse['name']).'</a></div>';
				$h .= $day;
			$h .= '</div>';
			$h .= '<div class="util-table-stack-action util-table-stack-action-text">'.$when.'</div>';
			// Le chevron est le geste propre au téléphone, sans jumeau : au bureau, le nom de la formation mène à
			// la même page, et le CSS ne tire pas d'un lien de cellule celui qui couvre le rang
			// (`util-table-row-open`). Il précède la dernière cellule, où `util-table` pose son retrait.
			$h .= '<div class="hide-md-up util-table-stack-action"><a href="'.$url.'">'.\Asset::icon('chevron-right').'</a></div>';
			$h .= $seats;
		$h .= '</div>';

		return $h;

	}

	private static function getCardStructure(string $structure): string {
		return '<span class="util-annotation util-table-stack-card-only">'.$structure.' ·</span>';
	}

	private static function getCardState(string $state): string {
		return ($state === '') ? '' : '<span class="learning-table-last-state util-table-stack-card-only">'.$state.'</span>';
	}

	/**
	 * Ce qui attend une réponse : le bouton qui confirme la demande, par la route de la liste des inscrits ou du
	 * suivi, pour qui écrit la formation. L'encadrant, qui lit la même tuile, n'a que l'état.
	 */
	private static function getRequested(DateEnrollment|Enrollment $e, string $urlConfirm): string {

		if(
			$e->canManage() and
			$e->acceptConfirm()
		) {
			return '<a data-ajax="'.$urlConfirm.'" post-id="'.$e['id'].'" class="btn btn-sm btn-outline-primary" data-waiter>'.s("Confirmer").'</a>';
		}

		return '<span class="badge badge-info">'.s("À confirmer").'</span>';

	}

	/**
	 * Le dernier événement de la ligne, celui qui la range : « 06/11 à 15:32 » pour une inscription ou pour
	 * une annulation. La liste se lit en jours proches, l'heure départage ceux d'un même jour. `$requested`
	 * (`getRequested()`) suit l'heure d'une demande.
	 */
	private static function getWhen(string $at, string $requested = ''): string {

		$h = \util\DateUi::numeric($at, \util\DateUi::DAY_MONTH);
		$h .= '<span class="util-table-stack-table-only"> '.s("à {value}", \util\DateUi::numeric($at, \util\DateUi::TIME_HOUR_MINUTE)).($requested === '' ? '' : ' '.$requested).'</span>';

		return $h;

	}

	/**
	 * La cellule des inscrits d'une date, en barre sur ses places quand elle en a, celle de la tuile
	 * des dates (`DateUpcomingUi::getFill()`), dont les bulles disent les nombres, que la ligne ne
	 * répète pas (décidé le 2026-12-05). La marque se lit sur la ligne du jour
	 * (`DateUpcomingUi::getDay()`), et une date sans plafond n'a pas de barre.
	 */
	protected function getSeats(Date $eDate): string {

		if($eDate['seats'] === NULL) {
			return '<div class="util-table-stack-table-only"></div>';
		}

		return '<div class="util-table-stack-table-only learning-table-last-seats"><div class="learning-table-last-gauge">'.DateUpcomingUi::getFill($eDate).'</div></div>';

	}

}
?>
