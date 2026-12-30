<?php
namespace security;

/**
 * Les événements du journal d'accès Nginx sur l'écran « Accès » de l'administration : la recherche
 * et le tableau. Aucun geste : un bannissement du produit n'agit qu'à la connexion et à
 * l'inscription, il ne bloquerait rien devant Nginx.
 */
class AccessEventUi {

	public function __construct() {
		\Asset::css('security', 'access.css');
	}

	public function getSearch(\Search $search, ?int $nAccessEvent): string {

		return \main\AdminUi::getSearch($search, [
			['name' => 'ip', 'group' => s("Adresse IP"), 'text' => s("Adresse IP {value}", '{value}'), 'pattern' => \main\AdminUi::IP],
			['name' => 'host', 'group' => s("Hôte"), 'text' => s("Hôte contenant {value}", '{value}'), 'pattern' => \main\AdminUi::TEXT],
			['name' => 'type', 'group' => s("Événement"), 'values' => self::p('type')->values, 'chips' => TRUE],
			...\main\AdminUi::getSearchPeriod($search),
		], '/security/admin/access', s("Hôte, IP, événement, date"), $nAccessEvent);

	}

	public function getCollection(\Collection $cAccessEvent, bool $configured): string {

		if($configured === FALSE) {
			return '<div class="util-empty">'.s("Les événements ne sont pas relevés sur cette installation.").'</div>';
		}

		if($cAccessEvent->empty()) {
			return '<div class="util-empty">'.s("Aucun événement sur la période.").'</div>';
		}

		$h = '<table class="util-table-stack util-table-stack-md-down util-table-stack-headed util-list-cards util-list-cards-subject-md-up admin-list">';
			$h .= '<thead class="thead-sticky">';
				$h .= '<tr>';
					$h .= '<th>'.s("Heure").'</th>';
					$h .= '<th class="util-table-stack-headed-subject">'.s("Événement").'</th>';
					$h .= '<th class="util-table-stack-table-only">'.s("Adresse").'</th>';
					$h .= '<th class="util-table-stack-table-only">'.s("Hôte").'</th>';
					$h .= '<th class="util-table-stack-table-only">'.$this->getStatusLegend().'</th>';
					$h .= '<th class="util-table-stack-table-only">'.s("Chemin").'</th>';
					$h .= '<th class="text-end util-table-stack-table-only">'.s("Réponses").'</th>';
				$h .= '</tr>';
			$h .= '</thead>';
			$h .= '<tbody>';

			foreach($cAccessEvent as $eAccessEvent) {

				[$icon, $status] = $this->getStatus($eAccessEvent['status']);

				$h .= '<tr>';
					$h .= '<td class="td-min-content util-table-stack-action util-table-stack-action-text">'.$this->getHour($eAccessEvent).'</td>';
					$h .= '<td class="util-list-subject">'.$this->getType($eAccessEvent).'</td>';
					$h .= '<td class="util-table-stack-muted">'.encode($eAccessEvent['ip']).'</td>';
					$h .= '<td class="util-table-stack-muted">'.encode($eAccessEvent['host']).$this->getAnnotation($this->getHosts($eAccessEvent)).'</td>';
					$h .= '<td class="util-table-stack-table-only">'.$icon.'</td>';
					$h .= '<td class="util-table-stack-block security-access-path">'.encode($eAccessEvent['path']).$this->getAnnotation($this->getDetail($eAccessEvent)).'</td>';
					$h .= '<td class="td-min-content util-table-stack-muted text-end">';
						$h .= s("{count} en {status}", ['count' => $eAccessEvent['count'], 'status' => $eAccessEvent['status']]);
						// La carte n'a pas la légende du picto : elle écrit le nom de la réponse
						$h .= ($status === '') ? '' : '<span class="util-table-stack-card-only"> · '.$status.'</span>';
					$h .= '</td>';
				$h .= '</tr>';

			}

			$h .= '</tbody>';
		$h .= '</table>';

		return \main\AdminUi::getBlock($h);

	}

	protected function getHour(AccessEvent $eAccessEvent): string {

		$start = strtotime($eAccessEvent['hour']);

		return s("{date} de {from} à {to}", [
			'date' => \util\DateUi::numeric($eAccessEvent['hour'], \util\DateUi::DATE),
			'from' => date('H:i', $start),
			'to' => date('H:i', $start + 3600),
		]);

	}

	protected function getType(AccessEvent $eAccessEvent): string {

		$class = match($eAccessEvent['type']) {
			AccessEvent::SCAN, AccessEvent::GREY, AccessEvent::SPREAD => 'badge-neutral',
			AccessEvent::FLOOD, AccessEvent::SENSITIVE, AccessEvent::API => 'badge-warning',
			AccessEvent::ERROR, AccessEvent::INJECTION, AccessEvent::SCANNER => 'badge-danger',
		};

		return '<span class="badge '.$class.'">'.self::p('type')->values[$eAccessEvent['type']].'</span>';

	}

	protected function getAnnotation(string $value): string {
		return ($value === '') ? '' : '<div class="util-annotation util-annotation-inline-sm-down">'.$value.'</div>';
	}

	protected function getHosts(AccessEvent $eAccessEvent): string {

		if($eAccessEvent['hosts'] === NULL or $eAccessEvent['hosts'] <= 1) {
			return '';
		}

		return p("et {value} autre hôte", "et {value} autres hôtes", $eAccessEvent['hosts'] - 1);

	}

	/**
	 * Le picto d'une réponse au bureau, et son nom, que la légende et le téléphone écrivent.
	 *
	 * 444 est le refus de Nginx avant PHP (`framework/dev/conf/rewrite/scan.cfg`), 429 celui de sa
	 * limite de débit, dont l'algorithme est un seau qui déborde. 499, le client parti avant la
	 * réponse, ne dit rien du serveur et n'a pas de picto.
	 */
	protected function getStatus(int $status): array {

		return match($status) {
			444 => [\Asset::icon('shield-fill-check'), s("Refusée par Nginx avant PHP")],
			429 => [\Asset::icon('bucket-fill'), s("Limite de débit dépassée")],
			400 => [\Asset::icon('x-octagon'), s("Requête invalide")],
			404, 410 => [\Asset::icon('question-circle'), s("Page introuvable")],
			401, 403 => ['', s("Accès refusé")],
			499 => ['', s("Client parti avant la réponse")],
			default => match(intdiv($status, 100)) {
				5 => [\Asset::icon('server'), s("Erreur du serveur")],
				3 => ['', s("Redirection")],
				default => ['', ''],
			},
		};

	}

	/**
	 * Le menu s'ouvre sur une autre icône que le point d'interrogation, qui est déjà le picto des 404.
	 */
	protected function getStatusLegend(): string {

		$h = '<a data-dropdown="bottom-start">'.\Asset::icon('info-circle').'</a>';
		$h .= '<div class="dropdown-list">';
			$h .= '<div class="dropdown-title">'.s("Réponses du serveur").'</div>';

			foreach([444 => 444, 429 => 429, 400 => 400, 404 => s("404 et 410"), 500 => s("500 et plus")] as $status => $statuses) {
				[$icon, $name] = $this->getStatus($status);
				$h .= '<div class="dropdown-text">'.$icon.'  '.$name.' ('.$statuses.')</div>';
			}

			$h .= '<div class="dropdown-text dropdown-info">'.s("Une réponse 499, quand le client part avant la réponse, n'a pas de picto.").'</div>';
		$h .= '</div>';

		return $h;

	}

	protected function getDetail(AccessEvent $eAccessEvent): string {

		return match($eAccessEvent['type']) {
			AccessEvent::SCAN, AccessEvent::GREY => p("{value} chemin distinct", "{value} chemins distincts", $eAccessEvent['paths']),
			AccessEvent::FLOOD => s("dernier chemin refusé"),
			AccessEvent::INJECTION => p("{value} réponse en 2xx", "{value} réponses en 2xx", $eAccessEvent['successes']),
			AccessEvent::SPREAD => p("{value} adresse distincte", "{value} adresses distinctes", $eAccessEvent['ips']),
			AccessEvent::SCANNER => encode($eAccessEvent['tool']),
			AccessEvent::API => ($eAccessEvent['paths'] === NULL) ? '' : p("{value} identifiant parcouru", "{value} identifiants parcourus", $eAccessEvent['paths']),
			AccessEvent::ERROR, AccessEvent::SENSITIVE => '',
		};

	}

	public static function p(string $property): \PropertyDescriber {

		$d = AccessEvent::model()->describer($property, [
			'type' => s("Événement"),
			'ip' => s("Adresse"),
			'host' => s("Hôte"),
			'path' => s("Chemin"),
			'status' => s("Statut"),
			'hour' => s("Heure"),
			'count' => s("Réponses"),
			'hosts' => s("Hôtes distincts"),
			'paths' => s("Chemins distincts"),
			'refused' => s("Refusées par Nginx"),
			'ips' => s("Adresses distinctes"),
			'successes' => s("Réponses en 2xx"),
			'tool' => s("Outil"),
		]);

		switch($property) {

			case 'type' :
				$d->values = [
					AccessEvent::SCAN => s("Balayage"),
					AccessEvent::FLOOD => s("Rafale"),
					AccessEvent::ERROR => s("Route en erreur"),
					AccessEvent::GREY => s("Zone grise"),
					AccessEvent::INJECTION => s("Injection"),
					AccessEvent::SENSITIVE => s("Route sensible"),
					AccessEvent::SPREAD => s("Chemin balayé"),
					AccessEvent::SCANNER => s("Outil d'attaque"),
					AccessEvent::API => s("Requêtage de l'API"),
				];
				break;

		}

		return $d;

	}

}
?>
