<?php
namespace user;

/**
 * « Mes sessions » : les sessions ouvertes d'un compte puis ses appareils qui se reconnectent seuls, dans le panneau
 * de Mon compte pour son titulaire, et au-dessus de l'historique des connexions pour un administrateur. Les deux
 * listes et leurs gestes sont les mêmes ; seul l'administrateur voit l'adresse en lien vers les comptes qui l'ont
 * montrée, et ne voit aucune ligne marquée comme la sienne.
 */
class UserSessionUi {

	public function __construct() {
		\Asset::css('user', 'user.css');
	}

	public function getPanel(\Collection $cSession, \Collection $cUserAuto): \Panel {

		return new \Panel(
			id: 'panel-user-sessions',
			title: s("Mes sessions"),
			body: $this->getLists(new User(), $cSession, $cUserAuto)
		);

	}

	/**
	 * `$eUserAdmin` est le compte que l'administrateur regarde, vide sur Mon compte. `$canClose` vaut FALSE quand
	 * l'administrateur ne peut pas agir sur ce compte (`acceptAdminAccess()`) : les listes se lisent alors seules.
	 */
	public function getLists(User $eUserAdmin, \Collection $cSession, \Collection $cUserAuto, bool $canClose = TRUE): string {

		$sessions = $this->getSessions($eUserAdmin, $cSession, $canClose);
		$sessionsTitle = s("Sessions ouvertes").' '.\main\DesignUi::getCounter($cSession->count());
		$sessionsTools = $canClose ? $this->getCloseEverywhere($eUserAdmin, $cSession, $cUserAuto) : '';

		$devices = $this->getDevices($eUserAdmin, $cUserAuto, $canClose);
		$devicesTitle = s("Appareils qui se reconnectent seuls").' '.\main\DesignUi::getCounter($cUserAuto->count());

		// L'historique des connexions les suit chez l'administrateur : les trois sections y prennent le même bloc
		if($eUserAdmin->notEmpty()) {
			return \main\AdminUi::getBlock($sessions, $sessionsTitle, $sessionsTools).\main\AdminUi::getBlock($devices, $devicesTitle);
		}

		$h = \main\DesignUi::getTitle('h3', $sessionsTitle, $sessionsTools);
		$h .= $sessions;

		$h .= \main\DesignUi::getTitle('h3', $devicesTitle, class: 'mt-2');
		$h .= $devices;

		return $h;

	}

	/**
	 * Le geste qui ferme tout, à droite du titre des sessions : sur Mon compte, sauf cette session et ce navigateur ;
	 * pour l'administrateur, tout le compte.
	 */
	protected function getCloseEverywhere(User $eUserAdmin, \Collection $cSession, \Collection $cUserAuto): string {

		if($eUserAdmin->notEmpty()) {

			if($cSession->empty() and $cUserAuto->empty()) {
				return '';
			}

			return '<div><a data-ajax="/user/admin/connection:doCloseAll" post-id="'.$eUserAdmin['id'].'" class="btn btn-outline-primary btn-wrap" data-confirm="'.s("Fermer toutes les sessions du compte {value} et oublier tous ses appareils ? Cette personne devra se reconnecter avec son mot de passe.", $eUserAdmin->getName()).'">'.\Asset::icon('box-arrow-right').' '.s("Déconnecter {value} partout", $eUserAdmin->getName()).'</a></div>';

		}

		if(
			$cSession->find(fn($eSession) => $eSession['current'] === FALSE)->empty() and
			$cUserAuto->find(fn($eUserAuto) => $eUserAuto['current'] === FALSE)->empty()
		) {
			return '';
		}

		return '<div><a data-ajax="/user/settings:doCloseElsewhere" class="btn btn-outline-primary" data-confirm="'.s("Fermer toutes vos autres sessions et oublier tous vos autres appareils ? Vous restez connecté ici.").'">'.\Asset::icon('box-arrow-right').' '.s("Me déconnecter partout ailleurs").'</a></div>';

	}

	protected function getSessions(User $eUserAdmin, \Collection $cSession, bool $canClose): string {

		if($cSession->empty()) {
			return '<div class="util-empty">'.s("Aucune session ouverte.").'</div>';
		}

		$labels = [s("Lieu"), s("Ouverte le"), s("Dernière activité")];
		$rows = '';

		foreach($cSession as $eSession) {

			$eLog = $eSession['eLog'];
			$current = ($eSession['current'] and $eUserAdmin->empty());

			$since = NULL;

			if($eLog->notEmpty()) {
				$since = \util\DateUi::numeric($eLog['createdAt'], \util\DateUi::DATE_HOUR_MINUTE);
				$since .= $this->getAnnotation($eUserAdmin, ConnectionLogUi::p('action')->values[$eLog['action']]);
			}

			$rows .= $this->getRow($eUserAdmin, $labels, [
				$eLog->empty() ? s("Appareil inconnu") : $this->getDevice($eLog['device']),
				$this->getPlace($eUserAdmin, $eSession['eCountry'], $eLog->empty() ? NULL : $eLog['ip']),
				$since,
				$eSession['active'] ? s("En ce moment") : s("Vers {value}", \util\DateUi::numeric($eSession['updatedAt'], \util\DateUi::DATE_HOUR_MINUTE))
			], $current ? s("Cette session") : '', ($canClose and $current === FALSE) ? $this->getCloseSession($eUserAdmin, $eSession) : []);

		}

		return $this->getTable($eUserAdmin, $labels, $rows);

	}

	protected function getDevices(User $eUserAdmin, \Collection $cUserAuto, bool $canClose): string {

		if($cUserAuto->empty()) {
			return '<div class="util-empty">'.s("Aucun appareil ne se reconnecte seul.").'</div>';
		}

		$labels = [s("Lieu"), s("Depuis le"), s("Dernière reconnexion")];
		$rows = '';

		foreach($cUserAuto as $eUserAuto) {

			$current = ($eUserAuto['current'] and $eUserAdmin->empty());

			$rows .= $this->getRow($eUserAdmin, $labels, [
				($eUserAuto['device'] === NULL) ? s("Appareil inconnu") : $this->getDevice($eUserAuto['device']),
				$this->getPlace($eUserAdmin, $eUserAuto['eCountry'], $eUserAuto['ip']),
				$eUserAuto['createdAt'] === NULL ? NULL : \util\DateUi::numeric($eUserAuto['createdAt'], \util\DateUi::DATE_HOUR_MINUTE),
				\util\DateUi::numeric($eUserAuto['usedAt'], \util\DateUi::DATE_HOUR_MINUTE)
			], $current ? s("Ce navigateur") : '', ($canClose and $current === FALSE) ? $this->getForgetDevice($eUserAdmin, $eUserAuto) : []);

		}

		return $this->getTable($eUserAdmin, $labels, $rows);

	}

	/**
	 * Les sessions et les appareils se lisent sur les mêmes colonnes. Au téléphone, l'administrateur en parcourt des
	 * dizaines : la tête reste et le rang ouvre le menu de sa roue. Sur Mon compte, chaque valeur porte son nom.
	 */
	protected function getTable(User $eUserAdmin, array $labels, string $rows): string {

		[$place, $since, $last] = $labels;

		if($eUserAdmin->empty()) {

			$h = '<div class="util-table util-table-middle util-table-stack util-list-cards user-session-list">';

				$h .= '<div class="util-table-head">';
					$h .= '<div>'.s("Appareil").'</div>';
					$h .= '<div>'.$place.'</div>';
					$h .= '<div>'.$since.'</div>';
					$h .= '<div>'.$last.'</div>';
					$h .= '<div></div>';
				$h .= '</div>';

				$h .= $rows;

			$h .= '</div>';

			return $h;

		}

		$h = '<div class="util-table util-table-middle util-table-stack util-table-stack-compact util-table-stack-headed util-list-cards util-list-cards-subject-md-up user-session-list admin-list">';

			$h .= '<div class="util-table-head">';
				$h .= '<div class="util-table-stack-headed-subject">'.s("Appareil").'</div>';
				$h .= '<div class="util-table-stack-table-only">'.$place.'</div>';
				$h .= '<div class="util-table-stack-table-only">'.$since.'</div>';
				$h .= '<div>'.$last.'</div>';
				$h .= '<div></div>';
			$h .= '</div>';

			$h .= $rows;

		$h .= '</div>';

		return $h;

	}

	/**
	 * `$values` : l'appareil, puis une valeur par nom de `$labels`, NULL quand elle n'est pas connue. `$gesture`, vide, laisse
	 * le rang sans menu ; le plateau du glissé n'est que dans l'administration, dont la liste est en cartes.
	 */
	protected function getRow(User $eUserAdmin, array $labels, array $values, string $badge, array $gesture): string {

		[$device, $place, $since, $last] = $values;

		$items = ($gesture === []) ? '' : '<a '.attrs($gesture['attributes'] + ['class' => 'dropdown-item']).'>'.$gesture['label'].'</a>';

		if($eUserAdmin->empty()) {

			$h = '<div class="util-table-row">';

				$h .= '<div>';
					$h .= $device;
					if($badge !== '') {
						$h .= '<div><span class="badge badge-settings">'.$badge.'</span></div>';
					}
				$h .= '</div>';

				$h .= '<div data-label="'.$labels[0].'">'.($place ?? s("Inconnu")).'</div>';
				$h .= '<div data-label="'.$labels[1].'">'.($since ?? s("Inconnu")).'</div>';
				$h .= '<div data-label="'.$labels[2].'">'.$last.'</div>';

				$h .= '<div class="util-table-stack-action">'.($items === '' ? '' : \main\DesignUi::getGear($items)).'</div>';

			$h .= '</div>';

			return $h;

		}

		// Sans nom de colonne au téléphone, « Inconnu » n'y dirait pas de quoi il parle
		$details = [];

		if($place !== NULL) {
			$details[] = $place;
		}

		if($since !== NULL) {
			$details[] = $labels[1].' '.$since;
		}

		$h = '<div class="util-table-row'.($items === '' ? '' : ' util-table-row-open').'">';

			$h .= '<div class="util-list-subject">'.$device.'</div>';
			$h .= '<div'.($details === [] ? ' class="util-table-stack-table-only"' : '').'>';
				$h .= '<div class="util-table-stack-table-only">'.($place ?? s("Inconnu")).'</div>';
				$h .= '<div class="util-annotation util-table-stack-card-only">'.implode(' · ', $details).'</div>';
			$h .= '</div>';
			$h .= '<div class="util-table-stack-table-only">'.($since ?? s("Inconnu")).'</div>';
			$h .= '<div class="util-table-stack-action util-table-stack-action-text">'.$last.'</div>';
			$h .= \main\DesignUi::getListSwipe(($gesture === []) ? '' : \main\DesignUi::getListSwipeAction($gesture['icon'], $gesture['swipe'], 'primary', attrs($gesture['attributes'])), 'div');
			$h .= '<div class="util-table-stack-action">'.($items === '' ? '' : \main\DesignUi::getGear($items, $device, rowMenu: TRUE)).'</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Le geste d'une session, pour le menu de son rang et pour le plateau du glissé, où `swipe` le nomme.
	 *
	 * @return array{label: string, swipe: string, icon: string, attributes: array}
	 */
	protected function getCloseSession(User $eUserAdmin, \session\Session $eSession): array {

		if($eUserAdmin->empty()) {
			$attributes = ['data-ajax' => '/user/settings:doCloseSession', 'post-handle' => $eSession['handle']];
		} else {
			$attributes = ['data-ajax' => '/user/admin/connection:doCloseSession', 'post-id' => $eUserAdmin['id'], 'post-handle' => $eSession['handle']];
		}

		$attributes['data-confirm'] = s("Fermer cette session ? Si l'appareil se reconnecte seul, il en ouvrira une autre tant qu'il n'est pas oublié dans la liste des appareils.");

		return ['label' => s("Fermer la session"), 'swipe' => s("Fermer"), 'icon' => 'box-arrow-right', 'attributes' => $attributes];

	}

	/** Le geste d'un appareil, de la forme de `getCloseSession()`. */
	protected function getForgetDevice(User $eUserAdmin, UserAuto $eUserAuto): array {

		if($eUserAdmin->empty()) {
			$attributes = ['data-ajax' => '/user/settings:doForgetDevice', 'post-id' => $eUserAuto['id']];
		} else {
			$attributes = ['data-ajax' => '/user/admin/connection:doForgetDevice', 'post-id' => $eUserAdmin['id'], 'post-device' => $eUserAuto['id']];
		}

		$attributes['data-confirm'] = s("Oublier cet appareil ? Il ne se reconnectera plus seul. Sa session en cours reste ouverte.");

		return ['label' => s("Oublier cet appareil"), 'swipe' => s("Oublier"), 'icon' => 'x-circle', 'attributes' => $attributes];

	}

	protected function getDevice(string $device): string {

		$icon = match($device) {
			Log::WEB => 'laptop',
			Log::APP => 'app',
			Log::MOBILE_WEB => 'phone',
			Log::TABLET_WEB => 'tablet',
			Log::CRAWLER => 'robot',
		};

		return \Asset::icon($icon).' '.ConnectionLogUi::p('device')->values[$device];

	}

	protected function getPlace(User $eUserAdmin, Country $eCountry, ?string $ip): ?string {

		if($ip === NULL) {
			return NULL;
		}

		$address = $eUserAdmin->empty() ? encode($ip) : '<a href="/user/admin/?ip='.encode($ip).'">'.encode($ip).'</a>';

		if($eCountry->empty()) {
			return $address;
		}

		return encode($eCountry['name']).$this->getAnnotation($eUserAdmin, $address);

	}

	/** Chez l'administrateur, elle suit sa valeur sur la seconde ligne du rang au téléphone. */
	protected function getAnnotation(User $eUserAdmin, string $annotation): string {
		return '<div class="util-annotation'.($eUserAdmin->empty() ? '' : ' util-annotation-inline-sm-down').'">'.$annotation.'</div>';
	}

}
?>
