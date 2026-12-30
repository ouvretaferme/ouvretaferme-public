<?php
namespace user;

class UserAvatarUploadUi {

	public function __construct() {

		\Asset::css('user', 'admin.css');
		\Asset::js('user', 'avatarUpload.js');

	}

	/**
	 * Le binaire du modèle se lit par cette route, après contrôle des droits (`avatarUpload.p.php`), jamais par
	 * l'adresse du stockage, qui le servirait à qui connait son hash. Une scène nomme la structure où elle le montre, qui
	 * ouvre la lecture aux autres membres (`UserAvatarUpload::canReadByStructure()`) ; l'éditeur de l'auteur n'en nomme pas.
	 */
	public static function url(UserAvatarUpload $e, \structure\Structure $eStructure = new \structure\Structure()): string {

		$url = '/user/avatar/modele/'.$e['id'];

		if($eStructure->notEmpty()) {
			$url .= '?structure='.$eStructure['id'];
		}

		return $url;

	}

	/**
	 * L'onglet de l'équipe : les modèles à examiner, déjà montrés dans les scènes, puis ceux qui ont été examinés, qu'une
	 * roue retire encore quand ils ont été gardés. Un retrait se fait sur la carte du modèle, et « Tout valider » garde
	 * ensuite le reste de la file affichée, dont chaque carte poste l'id : un envoi arrivé depuis attend d'avoir été vu.
	 *
	 * Le hash ne quitte jamais le Lib : il ouvre le fichier à qui le connaît, par l'adresse publique du stockage. La liste ne
	 * peut donc pas juger l'état d'un envoi, qui se lit sur ce hash (`acceptRead()`), et choisit ses gestes d'après le statut ;
	 * « Tout valider » porte l'état dans la condition de chaque écriture, le retrait rejuge `acceptWithdraw()` sous verrou.
	 */
	public function getAdmin(\Collection $cUserAvatarUploadWaiting, int $nUserAvatarUploadWaiting, \Collection $cUserAvatarUploadExamined): string {

		if($cUserAvatarUploadWaiting->empty()) {
			$waiting = \main\DesignUi::getEmpty(s("Aucun modèle à examiner."));
		} else {

			$form = new \util\FormUi();

			$waiting = $form->openAjax('/user/admin/avatarUpload:doKeepAll');

				$waiting .= '<div class="util-cards util-cards-fill">';

					foreach($cUserAvatarUploadWaiting as $eUserAvatarUpload) {

						$waiting .= '<div class="util-card">';
							$waiting .= $form->hidden('ids[]', $eUserAvatarUpload);
							$waiting .= $this->getPreview($eUserAvatarUpload, 'list');
							$waiting .= '<div class="mt-1">';
								$waiting .= '<a href="'.self::urlAuthor($eUserAvatarUpload).'"><b>'.$eUserAvatarUpload['user']->getName().'</b></a>';
								$waiting .= $this->getImported($eUserAvatarUpload);
							$waiting .= '</div>';
							$waiting .= '<div class="util-card-buttons util-card-foot">';
								$waiting .= '<a href="/user/admin/avatarUpload:withdraw?id='.$eUserAvatarUpload['id'].'" class="btn btn-outline-primary btn-sm">'.s("Retirer").'</a>';
							$waiting .= '</div>';
						$waiting .= '</div>';

					}

				$waiting .= '</div>';

				$waiting .= '<div class="mt-2">'.$form->submit(s("Tout valider")).'</div>';

			$waiting .= $form->close();

		}

		$h = \main\AdminUi::getBlock($waiting, s("À examiner").self::getCounter($nUserAvatarUploadWaiting));

		if($cUserAvatarUploadExamined->empty()) {
			return $h.\main\AdminUi::getBlock(\main\DesignUi::getEmpty(s("Aucun modèle examiné.")), s("Examinés"));
		}

		$list = '<div class="util-table util-table-middle util-table-stack util-table-stack-compact util-table-stack-headed util-list-cards util-list-cards-subject-md-up admin-list user-admin-uploads">';

			$list .= '<div class="util-table-head">';
				$list .= '<div class="util-table-stack-table-only">'.s("Modèle").'</div>';
				$list .= '<div class="util-table-stack-headed-subject">'.s("Auteur").'</div>';
				$list .= '<div>'.s("État").'</div>';
				$list .= '<div></div>';
			$list .= '</div>';

			foreach($cUserAvatarUploadExamined as $eUserAvatarUpload) {
				$list .= $this->getExaminedRow($eUserAvatarUpload);
			}

		$list .= '</div>';

		return $h.\main\AdminUi::getBlock($list, s("Examinés"));

	}

	/** Un compteur à zéro s'afficherait : il n'est pas posé. */
	private static function getCounter(int $number): string {
		return ($number > 0) ? ' '.\main\DesignUi::getCounter($number) : '';
	}

	/**
	 * Au téléphone, le rang ouvre un menu dont la page de modification du compte est la première entrée. Un modèle déjà
	 * retiré n'a que cette entrée, et pas de roue au bureau.
	 */
	private function getExaminedRow(UserAvatarUpload $eUserAvatarUpload): string {

		$name = $eUserAvatarUpload['user']->getName();
		$hasGear = ($eUserAvatarUpload['status'] === UserAvatarUpload::KEPT);

		$moderator = $eUserAvatarUpload['moderatedBy']->getName();
		$moderatedAt = \util\DateUi::numeric($eUserAvatarUpload['moderatedAt'], \util\DateUi::DATE);
		$reason = ($eUserAvatarUpload['status'] === UserAvatarUpload::WITHDRAWN) ? self::p('reason')->values[$eUserAvatarUpload['reason']] : '';

		$h = '<div class="util-table-row util-table-row-open util-table-stack-lead">';

			$h .= '<div class="util-table-stack-lead-cell">'.$this->getPreview($eUserAvatarUpload, 'list').'</div>';

			$h .= '<div class="util-list-subject">';
				$h .= '<a href="'.self::urlAuthor($eUserAvatarUpload).'" class="util-table-row-name">'.$name.'</a>';
				// Au téléphone, le panneau de retrait donne la date d'import d'un modèle gardé. Un modèle retiré n'a plus ce panneau
				$h .= $this->getImported($eUserAvatarUpload, $hasGear ? 'util-table-stack-table-only' : '');
				if($hasGear === FALSE) {
					$h .= '<div class="util-annotation util-table-stack-card-only">'.s("Examiné par {value}", $moderator).' · '.$reason.'</div>';
				}
			$h .= '</div>';

			$h .= '<div class="util-table-stack-action">';
				$h .= match($eUserAvatarUpload['status']) {
					UserAvatarUpload::KEPT => '<span class="badge badge-success badge-text-sm-down">'.s("Gardé").'</span>',
					UserAvatarUpload::WITHDRAWN => '<span class="badge badge-danger badge-text-sm-down">'.s("Retiré").'</span>'
				};
				$h .= '<div class="util-annotation util-table-stack-card-only">'.$moderatedAt.'</div>';
				$h .= '<div class="util-table-stack-table-only">';
					$h .= '<div class="util-annotation">'.s("Par {user} le {date}", ['user' => $moderator, 'date' => $moderatedAt]).'</div>';
					$h .= $reason;
				$h .= '</div>';
			$h .= '</div>';

			$urlWithdraw = '/user/admin/avatarUpload:withdraw?id='.$eUserAvatarUpload['id'];

			if($hasGear) {
				$h .= \main\DesignUi::getListSwipe(\main\DesignUi::getListSwipeAction('trash', s("Retirer"), 'danger', 'href="'.$urlWithdraw.'"'), 'div');
			}

			$h .= '<div class="util-table-stack-action">';

				$items = '<a href="'.self::urlAuthor($eUserAvatarUpload).'" class="dropdown-item hide-md-up">'.s("Modifier l'utilisateur").'</a>'; // le CSS ne fait pas du nom du rang une entrée de sa roue

				if($hasGear) {
					$items .= '<a href="'.$urlWithdraw.'" class="dropdown-item">'.s("Retirer le modèle").'</a>';
				}

				$gear = \main\DesignUi::getGear($items, $name, rowMenu: TRUE);

				$h .= $hasGear ? $gear : '<div class="util-table-stack-card-only">'.$gear.'</div>';

			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * La page de modification du compte et non la recherche des utilisateurs (`/user/admin/?id=`), qui ne trouve que les
	 * comptes publics.
	 */
	private static function urlAuthor(UserAvatarUpload $eUserAvatarUpload): string {
		return '/user/admin/:update?id='.$eUserAvatarUpload['user']['id'];
	}

	private function getImported(UserAvatarUpload $eUserAvatarUpload, string $class = ''): string {
		return '<div class="util-annotation'.($class === '' ? '' : ' '.$class).'">'.s("Importé le {value}", \util\DateUi::numeric($eUserAvatarUpload['createdAt'], \util\DateUi::DATE_HOUR_MINUTE)).'</div>';
	}

	/**
	 * L'aperçu tourne et enchaîne les poses du modèle (`UserAvatarUploadViewer`), lu par sa route et jamais par l'adresse du
	 * stockage. Un modèle retiré n'a plus de fichier : sa vignette reste vide, la marque « Retiré » dit pourquoi. `$place`
	 * distingue le conteneur de la liste de celui du panneau de retrait, ouvert par-dessus la liste du même modèle.
	 */
	private function getPreview(UserAvatarUpload $eUserAvatarUpload, string $place): string {

		if($eUserAvatarUpload['status'] === UserAvatarUpload::WITHDRAWN) {
			return '<div class="util-preview util-preview-photo util-preview-erased"></div>';
		}

		$h = '<div class="util-preview util-preview-photo" data-url="'.self::url($eUserAvatarUpload).'" data-index="'.encode(json_encode($eUserAvatarUpload['bakedIndex'], JSON_UNESCAPED_UNICODE)).'" onrender="UserAvatarUploadViewer.show(this)">';
			$h .= new \scene\SceneUi()->getContainer('user-avatar-upload-'.$place.'-'.$eUserAvatarUpload['id'], []);
			$h .= '<canvas></canvas>';
		$h .= '</div>';

		return $h;

	}

	public function withdraw(UserAvatarUpload $eUserAvatarUpload): \Panel {

		$form = new \util\FormUi();

		$name = $eUserAvatarUpload['user']->getName();
		$hasEmail = ($eUserAvatarUpload['user']['email'] !== NULL);

		$h = $form->openAjax('/user/admin/avatarUpload:doWithdraw', ['class' => 'form-columns form-columns-33 form-columns-xs']);

			$h .= $form->hidden('id', $eUserAvatarUpload);

			$h .= $form->group(s("Modèle"), $this->getPreview($eUserAvatarUpload, 'withdraw'));

			$h .= $form->dynamicGroup($eUserAvatarUpload, 'reason');

			$h .= $form->dynamicGroup($eUserAvatarUpload, 'reasonText', function(\PropertyDescriber $d) use($name, $hasEmail) {
				$d->labelAfter = \util\FormUi::info($hasEmail ? s("Envoyée à {value} dans l'e-mail.", $name) : s("{value} n'a plus d'adresse e-mail et ne la recevra pas.", $name));
			});

			$consequences = [
				['icon' => 'trash', 'text' => s("<b>Le modèle</b> sera effacé.")],
				['icon' => 'person', 'text' => s("<b>{value}</b> retrouvera son avatar composé dans toutes les scènes.", $name)]
			];

			if($hasEmail) {
				$consequences[] = ['icon' => 'envelope', 'text' => s("<b>{value}</b> recevra le motif par e-mail.", $name)];
			}

			$h .= \main\DesignUi::getWeigh('danger', 'person-x', NULL, NULL, $consequences, [s("{value} peut importer un autre modèle.", $name)], FALSE);

			$h .= $form->group(
				content: $form->submit(s("Retirer le modèle"), ['class' => 'btn btn-danger'])
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-user-avatar-upload-withdraw',
			title: s("Retirer le modèle 3D"),
			subTitle: s("{user} · importé le {date}", [
				'user' => $name,
				'date' => \util\DateUi::numeric($eUserAvatarUpload['createdAt'], \util\DateUi::DATE)
			]),
			body: $h,
			width: \Panel::SHORT
		);

	}

	/**
	 * À l'auteur, quand l'équipe retire son modèle : le motif, la précision, et ce qui lui reste possible. L'invitation à
	 * répondre ne vient qu'avec une adresse de contestation, qui reçoit la réponse ; le pied ordinaire dit alors le contraire
	 * (« une adresse qui ne reçoit pas de réponse ») et n'est pas posé.
	 */
	public function getWithdrawnMail(UserAvatarUpload $eUserAvatarUpload, ?string $contest): array {

		$heroText = s("L'équipe de Ouvretaferme a retiré le modèle 3D que vous avez importé le {value} pour votre avatar, et le fichier est effacé. Vous pouvez importer un autre modèle.", \util\DateUi::textual($eUserAvatarUpload['createdAt'], \util\DateUi::DATE));

		if($contest !== NULL) {
			$heroText .= ' '.s("Si vous pensez qu'il s'agit d'une erreur, répondez à cet e-mail.");
		}

		return \main\MailSoftwareUi::format(
			s("Votre modèle 3D a été retiré"),
			heroTitle: s("Votre modèle 3D a été retiré"),
			heroText: $heroText,
			facts: [s("Motif") => self::p('reason')->values[$eUserAvatarUpload['reason']]],
			quote: \util\TextUi::multiline($eUserAvatarUpload['reasonText']),
			buttonLabel: s("Modifier mon avatar"),
			buttonUrl: \Lime::getUrl().'/user/avatar',
			footer: ($contest === NULL)
		);

	}

	public static function p(string $property): \PropertyDescriber {

		$d = UserAvatarUpload::model()->describer($property, [
			'reason' => s("Motif"),
			'reasonText' => s("Précision"),
		]);

		switch($property) {

			case 'reason' :
				$d->field = 'radio';
				$d->values = [
					UserAvatarUpload::PERSON => s("Il représente une autre personne"),
					UserAvatarUpload::BRAND => s("Il reprend une marque ou un personnage soumis à des droits"),
					UserAvatarUpload::OFFENSIVE => s("Il est choquant ou haineux"),
					UserAvatarUpload::OTHER => s("Autre motif")
				];
				$d->attributes = [
					'required' => TRUE
				];
				break;

			case 'reasonText' :
				$d->field = 'textarea';
				$d->attributes = [
					'data-limit' => UserAvatarUpload::model()->getPropertyRange('reasonText')[1],
					'rows' => 4
				];
				break;

		}

		return $d;

	}

}
?>
