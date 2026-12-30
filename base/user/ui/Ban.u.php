<?php

namespace user;

/**
 * Banishment display.
 */
class BanUi {

	public function __construct() {

		\Asset::css('user', 'user.css');

	}

	public function create(User $eUser, $userToBanIp, $nUserOnIp): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/user/admin/ban:do');

		$type = $eUser->notEmpty() ? $form->checkbox('type[]', 'user', ['callbackLabel' => fn($input) => $input.' '.s("Utilisateur")]) : '';

		if($userToBanIp === NULL) {

			$type .= \main\DesignUi::getCallout('info', s("L'adresse IP de cet utilisateur n'a pas pu être déterminée. Il n'est donc pas possible d'ajouter un bannissement par IP."));

		} elseif($nUserOnIp < UserSetting::MAX_BAN_ON_SAME_IP) {

			$type .= $form->checkbox('type[]', 'ip', ['callbackLabel' => fn($input) => $input.' '.s("Adresse IP").' '.p("({value} personne connectée)", "({value} personnes connectées)", $nUserOnIp)]);

	} else {

			$type .= \main\DesignUi::getCallout('info', p("Le bannissement par adresse IP n'est pas possible quand plus de {value} personne est connectée sur cette même adresse.",
					"Le bannissement par adresse IP n'est pas possible quand plus de {value} personnes sont connectées sur cette même adresse.",
					UserSetting::MAX_BAN_ON_SAME_IP
				));

		}

		$h .= $form->group(
			s("Étendue du bannissement"),
			$type
		);

		$h .= $form->group(
			s("Motif"),
			$form->textarea('reason', NULL, ['placeholder' => s("Indiquez le motif du bannissement.
Attention : ce texte sera affiché à l'utilisateur.")])
		);

		if($eUser->notEmpty()) {
			$h .= $form->hidden('user', $eUser);
		}

		if($userToBanIp !== NULL) {
			$h .= $form->hidden('ip', $userToBanIp);
		}

		$h .= $this->getDurationSelect($form);

		$h .= $form->submit(\Asset::icon('slash-circle-fill').' '.s("Bannir"));

		$h .= $form->close();

		return new \Panel(
			id: 'panel-user-ban',
			title: $eUser->notEmpty() ? s("Bannir {email}", ['email' => UserUi::getEmailOrName($eUser)]) : s("Bannir l'adresse {ip}", ['ip' => encode($userToBanIp)]),
			body: $h,
			width: \Panel::SHORT
		);

	}

	public function getSearch(string $status, User $eUserSelected, int $nBan): string {

		$form = new \util\FormUi();

		$h = $form->openAjax('/user/admin/ban', ['method' => 'get', 'class' => 'util-search']);
			$h .= $form->searchField($form->select('type', [
				BanLib::ACTIVE => s("En cours"),
				BanLib::ENDED => s("Terminés"),
			], $status, ['required' => TRUE]));
			if($eUserSelected->notEmpty()) {
				$h .= $form->hidden('user', $eUserSelected);
			}
			$h .= $form->searchSubmit(
				'/user/admin/ban?type='.$status,
				$eUserSelected->notEmpty(),
				$nBan,
				resetLabel: $eUserSelected->empty() ? '' : UserUi::getEmailOrName($eUserSelected)
			);
		$h .= $form->close();

		return $h;

	}

	public function getCollection(string $status, \Collection $cBan): string {

		if($cBan->empty()) {
			return '<div class="util-empty">'.match($status) {
				BanLib::ACTIVE => s("Aucun bannissement en cours."),
				BanLib::ENDED => s("Aucun bannissement terminé."),
			}.'</div>';
		}

		// En cartes dès 991 px : le motif, une phrase, n'aurait plus que quelques mots par ligne
		$h = '<table class="util-table-stack util-table-stack-md-down util-table-stack-headed util-list-cards util-list-cards-subject-md-up admin-list">';
			$h .= '<thead class="thead-sticky">';
				$h .= '<tr>';
					$h .= '<th class="util-table-stack-headed-subject">'.s("Utilisateur ou adresse").'</th>';
					$h .= '<th class="util-table-stack-table-only">'.s("Depuis le").'</th>';
					$h .= '<th>'.s("Jusqu'au").'</th>';
					$h .= '<th class="util-table-stack-table-only">'.s("Motif").'</th>';
					$h .= '<th class="util-table-stack-table-only">'.s("Par").'</th>';
					$h .= '<th'.($status === BanLib::ACTIVE ? '' : ' class="util-table-stack-card-only"').'></th>';
				$h .= '</tr>';
			$h .= '</thead>';
			$h .= '<tbody>';

			foreach($cBan as $eBan) {

				$since = \util\DateUi::numeric($eBan['since'], \util\DateUi::DATE_HOUR_MINUTE);
				$details = s("Depuis le {date}, par {name}", ['date' => $since, 'name' => $eBan['admin']->getName()]);

				// L'adresse d'un compte suit le motif au téléphone : sous le compte, elle ferait descendre la date de fin
				if($eBan['user']->notEmpty() and $eBan['ip'] !== NULL) {
					$details = encode($eBan['ip']).' · '.$details;
				}

				$isOpen = ($status === BanLib::ACTIVE or $eBan['user']->notEmpty());

				$h .= '<tr'.($isOpen ? ' class="util-table-row-open"' : '').'>';
					$h .= '<td class="util-list-subject">'.$this->getTarget($eBan).'</td>';
					$h .= '<td class="util-table-stack-table-only">'.$since.'</td>';
					$h .= '<td class="util-table-stack-action util-table-stack-action-text">'.($eBan['until'] === NULL ? s("Indéfiniment") : \util\DateUi::numeric($eBan['until'], \util\DateUi::DATE_HOUR_MINUTE)).'</td>';
					$h .= '<td>';
						$h .= encode($eBan['reason']);
						$h .= '<div class="util-annotation util-table-stack-card-only">'.$details.'</div>';
					$h .= '</td>';
					$h .= '<td class="util-table-stack-table-only">'.$eBan['admin']->getName().'</td>';
					if($status === BanLib::ACTIVE) {
						$h .= \main\DesignUi::getListSwipe($this->getSwipe($eBan));
						$h .= '<td class="text-end util-table-stack-action">'.$this->getActions($eBan).'</td>';
					} else {
						$h .= '<td class="util-table-stack-action util-table-stack-card-only">';
							// Sans compte à ouvrir, un chevron caché garde les dates alignées d'un rang à l'autre
							$h .= $isOpen ? '<a href="'.self::urlAccount($eBan).'">'.\Asset::icon('chevron-right').'</a>' : '<span class="not-visible">'.\Asset::icon('chevron-right').'</span>';
						$h .= '</td>';
					}
				$h .= '</tr>';

			}

			$h .= '</tbody>';
		$h .= '</table>';

		return \main\AdminUi::getBlock($h);

	}

	protected function getTarget(Ban $eBan): string {

		if($eBan['user']->empty()) {
			return encode($eBan['ip']);
		}

		$h = '<a href="/user/admin/?id='.$eBan['user']['id'].'" class="util-table-row-name">'.UserUi::getEmailOrName($eBan['user']).'</a>';

		if($eBan['ip'] !== NULL) {
			$h .= '<div class="util-annotation util-table-stack-table-only">'.encode($eBan['ip']).'</div>';
		}

		return $h;

	}

	/** La page de modification et non la fiche (`/user/admin/:get`), qui ne trouve que les comptes publics : un compte banni peut être privé. */
	private static function urlAccount(Ban $eBan): string {
		return '/user/admin/:update?id='.$eBan['user']['id'];
	}

	protected function getActions(Ban $eBan): string {

		$items = '';

		if($eBan['user']->notEmpty()) {
			$items .= '<a href="'.self::urlAccount($eBan).'" class="dropdown-item hide-lg-up">'.s("Modifier l'utilisateur").'</a>'; // le CSS ne fait pas du nom du rang une entrée de sa roue
		}

		foreach($this->getGestures($eBan) as ['label' => $label, 'attributes' => $attributes]) {
			$items .= '<a '.attrs($attributes + ['class' => 'dropdown-item']).'>'.$label.'</a>';
		}

		return \main\DesignUi::getGear($items, $eBan['user']->empty() ? encode($eBan['ip']) : UserUi::getEmailOrName($eBan['user']), rowMenu: TRUE);

	}

	protected function getSwipe(Ban $eBan): string {

		$h = '';

		foreach($this->getGestures($eBan) as ['swipe' => $label, 'icon' => $icon, 'tone' => $tone, 'attributes' => $attributes]) {
			$h .= \main\DesignUi::getListSwipeAction($icon, $label, $tone, attrs($attributes));
		}

		return $h;

	}

	/**
	 * Les gestes d'un bannissement en cours, pour sa roue et pour le plateau du glissé, où `swipe` les nomme.
	 *
	 * @return array<array{label: string, swipe: string, icon: string, tone: string, attributes: array}>
	 */
	protected function getGestures(Ban $eBan): array {

		return [
			['label' => s("Changer la date de fin"), 'swipe' => s("Date de fin"), 'icon' => 'calendar-event', 'tone' => 'secondary', 'attributes' => ['href' => '/user/admin/ban:updateEndDate?id='.$eBan['id']]],
			['label' => s("Mettre fin"), 'swipe' => s("Mettre fin"), 'icon' => 'unlock', 'tone' => 'success', 'attributes' => ['data-ajax' => '/user/admin/ban:doEnd', 'post-id' => $eBan['id'], 'data-confirm' => s("Mettre fin à ce bannissement ?")]]
		];

	}

	public function updateEndDate(Ban $eBan): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/user/admin/ban:doUpdateEndDate');
			$h .= $this->getDurationSelect($form);
			$h .= $form->hidden('id', $eBan['id']);
			$h .= $form->submit(s("Enregistrer"));
		$h .= $form->close();

		return new \Panel(
			id: 'panel-user-ban-duration',
			title: s("Changer la fin du bannissement"),
			body: $h,
			width: \Panel::SHORT
		);

	}

	/**
	 * Display the ban duration select box.
	 *
	 * @param \util\FormUi $form
	 * @return string
	 */
	public function getDurationSelect(\util\FormUi $form): string {

		$list = [
			1 => $this->getDurationLabel(1, 'day'),
			3 => $this->getDurationLabel(3, 'day'),
			7 => $this->getDurationLabel(1, 'week'),
			14 => $this->getDurationLabel(2, 'week'),
			30 => $this->getDurationLabel(1, 'month'),
			90 => $this->getDurationLabel(3, 'month'),
			-1 => s("Indéfiniment")
		];

		$h = $form->group(
			s("Durée"),
			$form->select('duration', $list, NULL, ['required' => TRUE])
		);

		return $h;
	}

	public function getConnectionBanned(Ban $eBan): string {

		// Specific return for login throught networks
		if($eBan->empty()) {
			return s("Impossible de se connecter, car vous êtes banni");
		}

		// Limitless bannishement
		if($eBan['until'] === NULL) {
			return s(
				"Impossible de se connecter, car vous êtes banni pour la raison suivante : {reason}",
				['reason' => encode($eBan['reason'])]
			);
			// Regular bannishement
		} else {
			return s(
				"Impossible de se connecter, car vous êtes banni jusqu'au {date} pour la raison suivante : {reason}",
				['date' => \util\DateUi::textual($eBan['until'], \util\DateUi::DATE), 'reason' => encode($eBan['reason'])]
			);
		}

	}

	public function getSignUpBanned(Ban $eBan): string {

		if($eBan['until'] === NULL) {
			return s(
				"Impossible de créer un compte, car votre adresse IP est bannie pour la raison suivante : {reason}",
				['reason' => encode($eBan['reason'])]
			);
		} else {
			return s(
				"Impossible de créer un compte, car votre adresse IP est bannie jusqu'au {date} pour la raison suivante : {reason}",
				['date' => \util\DateUi::textual($eBan['until'], \util\DateUi::DATE), 'reason' => encode($eBan['reason'])]
			);
		}

	}

	/**
	 * Get a label for a time duration.
	 *
	 * @param int $number
	 * @param string $type
	 * @return string
	 */
	protected function getDurationLabel(int $number, string $type): string {

		switch($type) {

			case 'day' :
				return p('{value} jour', '{value} jours', $number);

			case 'week' :
				return p('{value} semaine', '{value} semaines', $number);

			case 'month' :
				return p('{value} mois', '{value} mois', $number);

		}

	}

}
?>
