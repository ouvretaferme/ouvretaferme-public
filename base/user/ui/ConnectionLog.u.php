<?php
namespace user;

/**
 * L'écran « Connexions des administrateurs » de l'administration : les filtres et le tableau des connexions des
 * administrateurs.
 */
class ConnectionLogUi {

	public function getSearch(\Search $search, int $nLog, \Collection $cUserAdmin): string {

		$users = [];

		foreach($cUserAdmin as $eUser) {
			$users[$eUser['id']] = decode($eUser->getName());
		}

		return \main\AdminUi::getSearch($search, [
			['name' => 'ip', 'group' => s("Adresse IP"), 'text' => s("Adresse IP {value}", '{value}'), 'pattern' => \main\AdminUi::IP],
			['name' => 'user', 'group' => s("Administrateur"), 'values' => $users, 'chips' => TRUE],
			['name' => 'action', 'group' => s("Connexion"), 'chips' => TRUE, 'values' => [
				ConnectionLogLib::FILTER_PASSWORD => s("Mot de passe"),
				ConnectionLogLib::FILTER_AUTO => s("Reconnexion automatique"),
				ConnectionLogLib::FILTER_UNKNOWN => s("Reconnexion depuis une adresse inconnue"),
				ConnectionLogLib::FILTER_EXTERNAL => s("En tant qu'un autre compte"),
			]],
			...\main\AdminUi::getSearchPeriod($search),
		], '/user/admin/connection', s("Administrateur, IP, date"), $nLog);

	}

	public function getCollection(\Collection $cLog): string {

		if($cLog->empty()) {
			return '<div class="util-empty">'.s("Aucune connexion à afficher.").'</div>';
		}

		$h = '<table class="util-table-stack util-table-stack-headed util-list-cards util-list-cards-subject-md-up admin-list">';
			$h .= '<thead class="thead-sticky">';
				$h .= '<tr>';
					$h .= '<th>'.s("Quand").'</th>';
					$h .= '<th class="util-table-stack-headed-subject">'.s("Administrateur").'</th>';
					$h .= '<th class="util-table-stack-table-only">'.s("Connexion").'</th>';
					$h .= '<th class="util-table-stack-table-only">'.s("Appareil").'</th>';
					$h .= '<th class="util-table-stack-table-only">'.s("Adresse").'</th>';
					$h .= '<th class="util-table-stack-card-only"></th>';
				$h .= '</tr>';
			$h .= '</thead>';
			$h .= '<tbody>';

			foreach($cLog as $eLog) {

				$device = self::p('device')->values[$eLog['device']];
				$ip = encode($eLog['ip']);

				$h .= '<tr class="util-table-row-open">';
					$h .= '<td class="util-table-stack-action util-table-stack-action-text">'.\util\DateUi::numeric($eLog['createdAt']).'</td>';
					$h .= '<td class="util-list-subject"><a href="/user/admin/?id='.$eLog['eUserAdministrator']['id'].'" class="util-table-row-name">'.$eLog['eUserAdministrator']->getName().'</a></td>';
					$h .= '<td>';
						$h .= '<div class="util-table-stack-table-only">'.$this->getConnection($eLog).'</div>';
						$h .= '<div class="util-annotation util-table-stack-card-only">'.implode(' · ', [$this->getConnection($eLog, isCard: TRUE), $device, $ip]).'</div>';
					$h .= '</td>';
					$h .= '<td class="util-table-stack-table-only">'.$device.'</td>';
					$h .= '<td class="util-table-stack-table-only">'.$ip.'</td>';
					$h .= '<td class="util-table-stack-action util-table-stack-card-only"><a href="'.AdminUi::urlUser($eLog['eUserAdministrator']).'">'.\Asset::icon('chevron-right').'</a></td>';
				$h .= '</tr>';

			}

			$h .= '</tbody>';
		$h .= '</table>';

		return \main\AdminUi::getBlock($h);

	}

	public function getCollectionByUser(User $eUser, \Collection $cLog, int $nLog): string {

		if($cLog->empty()) {
			return \main\AdminUi::getBlock('<div class="util-empty">'.s("Aucune connexion à afficher.").'</div>', s("Historique des connexions"));
		}

		$h = '<table class="util-table-stack util-table-stack-headed util-list-cards util-list-cards-subject-md-up admin-list">';
			$h .= '<thead class="thead-sticky">';
				$h .= '<tr>';
					$h .= '<th>'.s("Quand").'</th>';
					$h .= '<th class="util-table-stack-headed-subject">'.s("Action").'</th>';
					$h .= '<th class="util-table-stack-table-only">'.s("Appareil").'</th>';
					$h .= '<th class="util-table-stack-table-only">'.s("Adresse").'</th>';
					$h .= '<th class="util-table-stack-card-only"></th>';
				$h .= '</tr>';
			$h .= '</thead>';
			$h .= '<tbody>';

			foreach($cLog as $eLog) {

				$eUserOther = self::getUserOther($eUser, $eLog);
				$device = $this->getDevice($eLog);
				$ip = '<a href="/user/admin/?ip='.encode($eLog['ip']).'">'.encode($eLog['ip']).'</a>';

				$h .= '<tr'.($eUserOther->empty() ? '' : ' class="util-table-row-open"').'>';
					$h .= '<td class="util-table-stack-action util-table-stack-action-text">'.\util\DateUi::numeric($eLog['createdAt']).'</td>';
					$h .= '<td class="util-list-subject">'.$this->getActionByUser($eUser, $eLog, $eUserOther).'</td>';
					$h .= '<td>';
						$h .= '<div class="util-table-stack-table-only">'.$device.'</div>';
						$h .= '<div class="util-annotation util-table-stack-card-only">'.$device.' · '.$ip.'</div>';
					$h .= '</td>';
					$h .= '<td class="util-table-stack-table-only">'.$ip.'</td>';
					$h .= '<td class="util-table-stack-action util-table-stack-card-only">';
						// Sans autre compte à ouvrir, un chevron caché garde les dates alignées d'un rang à l'autre
						$h .= $eUserOther->empty() ? '<span class="not-visible">'.\Asset::icon('chevron-right').'</span>' : '<a href="'.AdminUi::urlUser($eUserOther).'">'.\Asset::icon('chevron-right').'</a>';
					$h .= '</td>';
				$h .= '</tr>';

			}

			$h .= '</tbody>';
		$h .= '</table>';

		return \main\AdminUi::getBlock($h, s("Historique des connexions").' '.\main\DesignUi::getCounter(\util\TextUi::number($nLog)));

	}

	/**
	 * L'autre compte d'une connexion en tant que. Une ligne `LOGIN_EXTERNAL` porte le compte emprunté dans `user` et
	 * l'administrateur dans `userAction` : elle se lit depuis l'un ou depuis l'autre selon le compte affiché. Vide pour
	 * toute autre connexion, et pour celles d'avant le 15/04/2026, qui ne disent pas quel administrateur.
	 */
	private static function getUserOther(User $eUser, Log $eLog): User {

		if($eLog['action'] !== Log::LOGIN_EXTERNAL) {
			return new User();
		}

		return $eLog['userAction']->is($eUser) ? $eLog['user'] : $eLog['userAction'];

	}

	protected function getActionByUser(User $eUser, Log $eLog, User $eUserOther): string {

		if($eLog['action'] === Log::LOGIN_EXTERNAL) {

			if($eUserOther->empty()) {
				return s("Par un administrateur, en tant que ce compte");
			}

			$link = '<a href="/user/admin/?id='.$eUserOther['id'].'" class="util-table-row-name">'.$eUserOther->getName().'</a>';

			return $eLog['userAction']->is($eUser) ? s("En tant que {value}", $link) : s("Par {value}, en tant que ce compte", $link);

		}

		$h = self::p('action')->values[$eLog['action']];

		if($eLog['unknownAddress']) {
			$h .= ' <span class="badge badge-warning">'.s("Adresse jamais vue en {value} jours", ConnectionLogLib::KNOWN_ADDRESS_IN_DAYS).'</span>';
		}

		return $h;

	}

	protected function getDevice(Log $eLog): string {

		$h = self::p('device')->values[$eLog['device']];

		if($eLog['deviceVersion'] !== NULL) {
			$h .= ' <span class="color-muted">'.s("version {value}", $eLog['deviceVersion']).'</span>';
		}

		return $h;

	}

	/** Au bureau, le lien ouvre la liste ; au téléphone, la page du compte, la liste n'ayant qu'un rang à toucher encore. */
	protected function getConnection(Log $eLog, bool $isCard = FALSE): string {

		if($eLog['action'] === Log::LOGIN_EXTERNAL) {

			$url = $isCard ? AdminUi::urlUser($eLog['eUserBorrowed']) : '/user/admin/?id='.$eLog['eUserBorrowed']['id'];

			return s("En tant que {value}", '<a href="'.$url.'">'.$eLog['eUserBorrowed']->getName().'</a>');

		}

		$h = self::p('action')->values[$eLog['action']];

		if($eLog['unknownAddress']) {
			$h .= ' <span class="badge badge-warning">'.s("Adresse jamais vue en {value} jours", ConnectionLogLib::KNOWN_ADDRESS_IN_DAYS).'</span>';
		}

		return $h;

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Log::model()->describer($property, [
			'action' => s("Connexion"),
			'device' => s("Appareil"),
		]);

		switch($property) {

			case 'action' :
				$d->values = [
					Log::LOGIN => s("Mot de passe"),
					Log::LOGIN_AUTO => s("Reconnexion automatique"),
					Log::LOGIN_EXTERNAL => s("En tant qu'un autre compte"),
					Log::LOGOUT => s("Déconnexion"),
				];
				break;

			case 'device' :
				$d->values = [
					Log::WEB => s("Ordinateur"),
					Log::APP => s("Application"),
					Log::MOBILE_WEB => s("Mobile"),
					Log::TABLET_WEB => s("Tablette"),
					Log::CRAWLER => s("Robot"),
				];
				break;

		}

		return $d;

	}

}
?>
