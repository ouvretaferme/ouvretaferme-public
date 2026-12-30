<?php
namespace user;

/**
 * L'écran « Tentatives de connexion » de l'administration : les séries de connexions échouées, leurs filtres
 * et le geste de bannir.
 */
class LoginAttemptUi {

	public function getSearch(\Search $search, int $nLoginAttempt): string {

		return \main\AdminUi::getSearch($search, [
			['name' => 'ip', 'group' => s("Adresse IP"), 'text' => s("Adresse IP {value}", '{value}'), 'pattern' => \main\AdminUi::IP],
			['name' => 'login', 'group' => s("Identifiant"), 'text' => s("Identifiant contenant {value}", '{value}'), 'pattern' => \main\AdminUi::TEXT],
			['name' => 'status', 'group' => s("Série"), 'chips' => TRUE, 'values' => [
				LoginAttemptLib::FILTER_THRESHOLD => p("{value} échec et plus", "{value} échecs et plus", LoginAttemptLib::THRESHOLD),
				LoginAttemptLib::FILTER_THROTTLED => s("Refusées"),
				LoginAttemptLib::FILTER_SUCCEEDED => s("Réussies après des échecs"),
			], 'tokens' => [LoginAttemptLib::FILTER_THROTTLED => s("Séries refusées")]],
			...\main\AdminUi::getSearchPeriod($search),
		], '/user/admin/loginAttempt', s("Identifiant, IP, date"), $nLoginAttempt);

	}

	public function getCollection(\Collection $cLoginAttempt): string {

		if($cLoginAttempt->empty()) {
			return '<div class="util-empty">'.s("Aucune série de tentatives à afficher.").'</div>';
		}

		$h = '<table class="util-table-stack util-table-stack-headed util-list-cards util-list-cards-subject-md-up admin-list">';
			$h .= '<thead class="thead-sticky">';
				$h .= '<tr>';
					$h .= '<th class="util-table-stack-headed-subject">'.s("Série sur l'identifiant tenté").'</th>';
					$h .= '<th class="util-table-stack-table-only">'.s("Adresse").'</th>';
					$h .= '<th class="text-end util-table-stack-table-only">'.s("Échecs").'</th>';
					$h .= '<th class="util-table-stack-table-only">'.s("Première").'</th>';
					$h .= '<th class="util-table-stack-table-only">'.s("Dernière").'</th>';
					$h .= '<th>'.s("Issue").'</th>';
					$h .= '<th></th>';
				$h .= '</tr>';
			$h .= '</thead>';
			$h .= '<tbody>';

			foreach($cLoginAttempt as $eLoginAttempt) {

				$h .= '<tr class="util-table-row-open">';
					$h .= '<td class="util-list-subject">';
						$h .= $this->getLogin($eLoginAttempt);
						$h .= '<div class="util-annotation util-table-stack-card-only">'.encode($eLoginAttempt['ip']).' · '.p("{value} échec", "{value} échecs", $eLoginAttempt['failures']).'</div>';
					$h .= '</td>';
					$h .= '<td class="util-table-stack-table-only">'.encode($eLoginAttempt['ip']).'</td>';
					$h .= '<td class="text-end util-table-stack-table-only">'.$eLoginAttempt['failures'].'</td>';
					$h .= '<td class="util-table-stack-table-only">'.\util\DateUi::numeric($eLoginAttempt['firstAt']).'</td>';
					$h .= '<td class="util-list-state">'.\util\DateUi::numeric($eLoginAttempt['lastAt']).'</td>';
					$h .= '<td class="util-table-stack-action">'.$this->getIssue($eLoginAttempt).'</td>';
					$h .= \main\DesignUi::getListSwipe($this->getSwipe($eLoginAttempt));
					$h .= '<td class="text-end util-table-stack-action">'.$this->getBan($eLoginAttempt).'</td>';
				$h .= '</tr>';

			}

			$h .= '</tbody>';
		$h .= '</table>';

		return \main\AdminUi::getBlock($h);

	}

	protected function getLogin(LoginAttempt $eLoginAttempt): string {

		if($eLoginAttempt['user']->empty()) {
			return UserUi::getBreakableEmail($eLoginAttempt['login']).'<div class="util-annotation">'.s("Aucun compte").'</div>';
		}

		$h = '<a href="/user/admin/?id='.$eLoginAttempt['user']['id'].'" class="util-table-row-name">'.UserUi::getEmailOrName($eLoginAttempt['user']).'</a>';

		if($eLoginAttempt['user']->isSuperAccount()) {
			$h .= '<div class="font-sm"><span class="badge badge-neutral">'.s("Administrateur").'</span></div>';
		}

		return $h;

	}

	protected function getIssue(LoginAttempt $eLoginAttempt): string {

		return match($eLoginAttempt['status']) {
			LoginAttempt::THROTTLED => '<span class="badge badge-danger">'.s("Refusée").'</span>',
			LoginAttempt::SUCCEEDED => '<span class="badge badge-warning">'.\Asset::icon('key').' '.s("Réussie").'</span>',
			LoginAttempt::LINK => '<span class="badge badge-warning">'.\Asset::icon('envelope').' '.s("Réussie").'</span>',
			LoginAttempt::RUNNING => '<span class="color-muted">'.($eLoginAttempt['isOpen'] ? s("En cours") : s("Sans suite")).'</span>',
		};

	}

	protected function getBan(LoginAttempt $eLoginAttempt): string {

		$title = $eLoginAttempt['user']->empty() ? UserUi::getBreakableEmail($eLoginAttempt['login']) : UserUi::getEmailOrName($eLoginAttempt['user']);
		$items = '';

		foreach($this->getGestures($eLoginAttempt) as ['label' => $label, 'href' => $href]) {
			$items .= '<a href="'.$href.'" class="dropdown-item">'.$label.'</a>';
		}

		$h = '<div class="util-table-stack-table-only"><a href="'.self::urlBan($eLoginAttempt).'" class="btn btn-sm btn-outline-primary">'.s("Bannir").'</a></div>';
		$h .= '<div class="util-table-stack-card-only">'.\main\DesignUi::getGear($items, $title, rowMenu: TRUE).'</div>';

		return $h;

	}

	protected function getSwipe(LoginAttempt $eLoginAttempt): string {

		$h = '';

		foreach($this->getGestures($eLoginAttempt) as ['swipe' => $label, 'icon' => $icon, 'tone' => $tone, 'href' => $href]) {
			$h .= \main\DesignUi::getListSwipeAction($icon, $label, $tone, 'href="'.$href.'"');
		}

		return $h;

	}

	/**
	 * Les gestes d'une série au téléphone, pour le menu que son rang ouvre et pour le plateau du glissé, où `swipe` les
	 * nomme. Un identifiant sans compte n'a que le bannissement de son adresse.
	 *
	 * @return array<array{label: string, swipe: string, icon: string, tone: string, href: string}>
	 */
	protected function getGestures(LoginAttempt $eLoginAttempt): array {

		$gestures = [];

		if($eLoginAttempt['user']->notEmpty()) {
			$gestures[] = ['label' => s("Voir l'utilisateur"), 'swipe' => s("Utilisateur"), 'icon' => 'person-fill', 'tone' => 'secondary', 'href' => AdminUi::urlUser($eLoginAttempt['user'])];
		}

		$gestures[] = ['label' => s("Bannir"), 'swipe' => s("Bannir"), 'icon' => 'slash-circle', 'tone' => 'danger', 'href' => self::urlBan($eLoginAttempt)];

		return $gestures;

	}

	private static function urlBan(LoginAttempt $eLoginAttempt): string {

		$url = '/user/admin/ban:form?ip='.encode($eLoginAttempt['ip']);

		return $eLoginAttempt['user']->empty() ? $url : $url.'&userToBan='.$eLoginAttempt['user']['id'];

	}

}
?>
