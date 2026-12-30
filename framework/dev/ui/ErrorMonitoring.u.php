<?php
namespace dev;

/**
 * Monitor errors
 */
class ErrorMonitoringUi {

	public function __construct() {

		\Asset::css('dev', 'dev.css');
		\Asset::js('dev', 'dev.js');

		\Asset::css('dev', 'monitoring.css');

	}

	/**
	 * Get form to close errors by message
	 *
	 * @return string
	 */
	public function getCloseForm(): string {

		$form = new \util\FormUi();

		$h = $form->openAjax('/dev/admin/:doStatusByMessage', ['class' => 'admin-batch']);
			$h .= $form->inputGroup(
				$form->text('message', '', ['placeholder' => s("Valider les erreurs contenant...")]).
				$form->submit(\Asset::icon('check2-all'), ['class' => 'btn btn-only-icon btn-outline-primary', 'data-confirm' => s("Valider ces erreurs ?")])
			);
		$h .= $form->close();

		return $h;

	}

	/**
	 * Les erreurs rangées par état puis par jour. Le chevron d'un rang déplie sa pile et ses paramètres, et au téléphone tout
	 * le rang le fait. Une erreur demandée par son lien est seule et s'affiche dépliée.
	 *
	 * @param array $days Le nombre d'erreurs de chaque jour, par état (`ErrorMonitoringLib::countByDay()`), vide pour ne pas l'écrire
	 * @param \Closure $foldHead La tête d'un pli, à partir de son libellé
	 * @param \Closure $counter Le compteur d'un titre, à partir de son nombre
	 * @param \Closure $swipe Le geste au glissé d'un rang, à partir de son icône, son libellé, sa teinte et ses attributs
	 */
	public function getErrors(\Collection $cError, array $days, \Closure $foldHead, \Closure $counter, \Closure $swipe): string {

		$h = '<table id="errors-monitoring" class="tbody-even util-table-stack util-table-stack-md-down util-list-cards util-list-cards-subject-md-up admin-list">';

			$h .= '<thead class="thead-sticky">';
				$h .= '<tr>';
					$h .= '<th></th>';
					$h .= '<th>'.s("Type").'</th>';
					$h .= '<th>'.s("Ce qui casse").'</th>';
					$h .= '<th>'.s("Adresse").'</th>';
					$h .= '<th>'.s("Heure").'</th>';
					$h .= '<th></th>';
				$h .= '</tr>';
			$h .= '</thead>';

			$group = NULL;

			foreach($cError as $eError) {

				$date = substr($eError['createdAt'], 0, 10);

				if($group !== [$eError['status'], $date]) {
					$h .= $this->getDay($date, $eError['status'], ($days === []) ? NULL : $days[$eError['status']][$date], $counter);
					$group = [$eError['status'], $date];
				}

				// Un tbody par erreur : l'alternance compte le rang et son détail pour un
				$h .= '<tbody>';
					$h .= $this->getError($eError, $foldHead, $swipe, $cError->count() === 1);
					$h .= $this->getErrorDetail($eError);
				$h .= '</tbody>';

			}

		$h .= '</table>';

		return $h;

	}

	private function getDay(string $date, string $status, ?int $count, \Closure $counter): string {

		$h = '<tbody class="tbody-group-head">';
			$h .= '<tr class="tr-title util-table-stack-title-inline">';
				$h .= '<td colspan="5">';
					$h .= \util\DateUi::getDayName((int)date('N', strtotime($date))).' '.\util\DateUi::textual($date, \util\DateUi::DATE);
					if($status === Error::CLOSE) {
						$h .= ' <span class="util-annotation util-unit">'.s("Erreurs validées").'</span>';
					}
				$h .= '</td>';
				$h .= '<td class="text-end">';
					if($count !== NULL) {
						$h .= $counter(\util\TextUi::number($count));
					}
				$h .= '</td>';
			$h .= '</tr>';
		$h .= '</tbody>';

		return $h;

	}

	private function getError(Error $eError, \Closure $foldHead, \Closure $swipe, bool $open): string {

		$message = encode(mb_strlen($eError['message']) > 15000 ? mb_substr($eError['message'], 0, 12000).'...' : $eError['message']);

		$h = '<tr id="error-'.$eError['id'].'" class="util-fold'.($open ? ' util-fold-open' : '').' util-table-row-open util-table-row-fold'.($eError['status'] === Error::CLOSE ? ' tr-muted' : '').'">';

			$h .= '<td class="td-min-content util-table-stack-action">'.$foldHead('').'</td>';

			$h .= '<td class="td-min-content util-list-state">'.$this->getType($eError).'</td>';

			$h .= '<td class="util-list-subject">';
				$h .= '<div class="text-break">'.($eError['deprecated'] ? '<s>'.$message.'</s>' : $message).'</div>';
				$h .= $this->getFile($eError);
			$h .= '</td>';

			$h .= '<td class="dev-error-where text-break util-table-row-detail">'.$this->getWhere($eError).'</td>';

			$h .= '<td class="td-min-content util-table-stack-action util-table-stack-action-text">'.\util\DateUi::numeric($eError['createdAt'], \util\DateUi::TIME_HOUR_MINUTE).'</td>';

			if($eError['status'] === Error::OPEN) {
				$h .= $swipe('check-lg', s("Valider"), 'success', $this->getCloseAttributes($eError));
			}

			$h .= '<td id="error-status-'.$eError['id'].'" class="text-center td-min-content util-table-row-detail">'.$this->getErrorStatus($eError).'</td>';

		$h .= '</tr>';

		return $h;

	}

	private function getType(Error $eError): string {

		[$label, $tone] = match($eError['type']) {
			Error::EXCEPTION => ['Exception', 'danger'],
			Error::UNEXPECTED => ['Unexpected', 'neutral'],
			Error::INTEGRITY => ['Integrity', 'danger'],
			default => [$eError['code'], match($eError['code']) {
				'Fatal' => 'danger',
				'Warning' => 'warning',
				default => 'neutral',
			}],
		};

		return '<span class="badge badge-'.$tone.'">'.encode($label).'</span>';

	}

	/** Le dossier, que la carte du téléphone range dans le détail, puis le fichier et sa ligne. */
	private function getFile(Error $eError): string {

		if($eError['file'] === NULL and $eError['line'] === NULL) {
			return '';
		}

		$file = str_replace(LIME_DIRECTORY, '', (string)$eError['file']);
		$position = strrpos($file, '/');
		$folder = ($position === FALSE) ? '' : substr($file, 0, $position + 1);

		$h = '<div class="util-annotation mono text-break">';
			if($folder !== '') {
				$h .= '<span class="util-table-row-detail">'.encode($folder).'</span>';
			}
			$h .= '<span class="color-primary">'.encode(substr($file, strlen($folder)).($eError['line'] === NULL ? '' : ' +'.$eError['line'])).'</span>';
		$h .= '</div>';

		return $h;

	}

	/** L'adresse demandée, puis le compte et le navigateur. */
	private function getWhere(Error $eError): string {

		if($eError['type'] === Error::ANDROID or $eError['type'] === Error::IOS) {
			$h = ($this->isAndroidRobot($eError['cParameter']) ? s("[Robot Google]").' ' : '').ucfirst($eError['type']);
		} else {
			$h = encode(($eError['method'] === NULL or $eError['method'] === 'GET') ? '' : $eError['method'].' ');
			$h .= encode(mb_substr($eError['request'] ?? '', 0, 100)).(mb_strlen($eError['request'] ?? '') > 100 ? '...' : '');
		}

		$who = [];

		if($eError['user']->empty()) {
			$who[] = s("anonyme");
		} else {
			$who[] = '<a href="/user/admin/?id='.$eError['user']['id'].'">#'.$eError['user']['id'].'</a>';
		}

		$device = match($eError['device']) {
			NULL => '',
			'web' => \Asset::icon('display'),
			'mobile-web' => \Asset::icon('phone'),
			'tablet-web' => \Asset::icon('tablet'),
			'crawler' => \Asset::icon('robot'),
			default => encode($eError['device']),
		};

		$browser = trim($device.' '.encode(trim($eError['browser'] ?? '')));

		if($browser !== '') {
			$who[] = $browser;
		}

		$h .= '<div class="util-annotation">'.implode(' · ', $who).'</div>';

		return $h;

	}

	private function getErrorDetail(Error $eError): string {

		$h = '<tr class="util-table-row-detail">';
			$h .= '<td></td>';
			$h .= '<td colspan="5" class="text-break util-table-stack-block">';

				$h .= '<div class="util-stack">';

					if($eError['cTrace']->notEmpty()) {
						$h .= '<div>';
							$h .= '<h4>'.s("Pile").'</h4>';
							$h .= TraceLib::getHttp($eError['cTrace']);
						$h .= '</div>';
					}

					if($eError['data']) {
						$h .= '<div>';
							$h .= '<h4>'.s("Données").'</h4>';
							$h .= ErrorPhpLib::getData($eError['data']);
						$h .= '</div>';
					}

					if($eError['cParameter']->notEmpty()) {

						$h .= '<div>';
							$h .= '<h4>'.s("Paramètres").'</h4>';
							$h .= '<table>';

							foreach($eError['cParameter'] as $eParameter) {

								$data = unserialize($eParameter['value'], ['allowed_classes' => FALSE]);

								$h .= '<tr>';
									$h .= '<td>'.$eParameter['type'].'</td>';
									$h .= '<td>'.encode($eParameter['name']).'</td>';
									$h .= '<td>'.\util\TextUi::multiline(is_array($data) ? var_export($data, TRUE) : $data).'</td>';
								$h .= '</tr>';

							}

							$h .= '</table>';
						$h .= '</div>';

					}

					$h .= $this->getServer($eError);

					$id = 'error-link-'.$eError['id'];
					$h .= '<div>'.\util\TextUi::copy('#'.$id, s("Lien copié"), s("Copier le lien").'<span class="hide" id="'.$id.'">'.\Lime::getUrl().'/dev/admin/?id='.$eError['id'].'</span>', 'btn btn-sm btn-outline-primary').'</div>';

				$h .= '</div>';

			$h .= '</td>';
		$h .= '</tr>';

		return $h;

	}

	/** Ce qui a servi la page : le mode et sa version, le serveur, la révision, et la page d'où vient la demande. */
	private function getServer(Error $eError): string {

		$server = [strtoupper($eError['mode']).($eError['modeVersion'] === NULL ? '' : ' '.$eError['modeVersion'])];

		if($eError['server']) {
			$server[] = $eError['server'];
		}

		if($eError['tag'] !== NULL) {
			$server[] = 'TAG '.$eError['tag'];
		}

		$h = '<div class="util-annotation">';
			$h .= encode(implode(' · ', $server));
			if($eError['referer']) {
				$h .= '<div>'.s("Depuis {value}", encode($eError['referer'])).'</div>';
			}
		$h .= '</div>';

		return $h;

	}

	public function getErrorStatus(Error $eError): string {

		if($eError['status'] === Error::OPEN) {
			return '<a '.$this->getCloseAttributes($eError).' class="btn btn-sm btn-outline-primary">'.\Asset::icon('check-lg').'<span class="util-table-stack-card-only"> '.s("Valider").'</span></a>';
		} else {
			return '<span class="color-success">'.\Asset::icon('check-lg').'<span class="util-table-stack-card-only"> '.s("Validée").'</span></span>';
		}

	}

	private function getCloseAttributes(Error $eError): string {
		return 'data-ajax="/dev/admin/:doStatus" post-id="'.$eError['id'].'"';
	}

	private function isAndroidRobot(\Collection $cParameter): bool {

		if($cParameter->count() === 0) {
			return FALSE;
		}

		foreach($cParameter as $eParameter) {

			$data = unserialize($eParameter['value'], ['allowed_classes' => FALSE]);

			if($eParameter['name'] === 'PHONE_MODEL' and strtolower($data) === 'full android on emulator') {
				return TRUE;
			}

		}

		return FALSE;

	}

}
?>
