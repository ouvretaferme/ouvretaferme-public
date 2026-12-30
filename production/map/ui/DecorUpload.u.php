<?php
namespace map;

/**
 * L'onglet « Importer un modèle 3D » de l'éditeur d'un bâtiment neuf (`DecorBuildingUi`) : le nom, le dépôt et l'aide,
 * ceux de l'avatar (`\scene\UploadUi`), puis le modèle vérifié, que « Vérifier le modèle » montre dans l'aperçu avant qu'on l'ajoute.
 */
class DecorUploadUi {

	// Le binaire se sert par sa route, après contrôle des droits, jamais par l'adresse du stockage
	public static function url(DecorUpload $e): string {
		return '/map/decorUpload:model?structure='.$e['structure']['id'].'&id='.$e['id'];
	}

	public function getTab(\util\FormUi $form, DecorBuilding $eDecorBuilding): string {

		$eDecorBuilding->expects(['uploadRules']);

		// Sur cet onglet, le nom n'a que le dépôt sous lui : libellé à gauche comme dans les autres formulaires, alors que la
		// composition empile ses choix sous leur libellé (`columns => 1`) pour garder leurs vignettes sur toute la largeur. Le
		// groupe vient donc d'un formulaire à deux colonnes, dans le gabarit que `FormUi::open()` pose sur un tel formulaire. Le
		// dépôt qui suit est un bloc et non un champ : il s'écarte du nom de la marge d'un bloc
		$h = '<div class="form-columns form-columns-33 form-columns-xs mb-1">';
			$h .= new \util\FormUi()->dynamicGroup($eDecorBuilding, 'name', function(\PropertyDescriber $d) {
				$d->attributes = ['placeholder' => s("Grange")];
			});
		$h .= '</div>';

		$h .= $this->getDrop($form, $eDecorBuilding);

		return $h;

	}

	protected function getDrop(\util\FormUi $form, DecorBuilding $eDecorBuilding): string {

		$rules = $eDecorBuilding['uploadRules'];

		$uploadUi = new \scene\UploadUi();

		return $uploadUi->getDrop(
			$form,
			'MapSceneBuilding',
			'/map/decorUpload:doCreate',
			'/map/decorUpload:doPreview',
			$rules,
			FALSE,
			[
				'head' => s("Glissez votre modèle 3D ici"),
				'tooHeavy' => \user\AlertUi::getAvatarUploadWeight(\util\TextUi::size('{size}'), \util\TextUi::size($rules['maxBytes'])),
				'commitment' => s("Ce modèle ne montre aucun logo ni aucune personne réelle."),
				'add' => s("Ajouter ce bâtiment"),
				'adding' => s("Ajout..."),
			],
			$uploadUi->getSkill(
				'/map/decorUpload:skill?structure='.$eDecorBuilding['structure']['id'],
				s("Téléchargez les instructions pour Claude."),
				s("Demandez-lui un bâtiment, d'après une photo ou une description.")
			),
			s("J'accepte que Ouvretaferme propose ce modèle aux autres utilisateurs, sans contrepartie.")
		);

	}


	/**
	 * L'onglet de l'équipe : les modèles à examiner, déjà montrés sur le plan de leur structure, puis ceux qui ont été
	 * examinés. Un retrait ou une sélection se fait sur la carte du modèle, et « Tout valider » garde ensuite le reste de la
	 * file affichée, dont chaque carte poste l'id : un envoi arrivé depuis attend d'avoir été vu. Le filtre « Partage
	 * accepté » restreint les deux listes, et l'adresse le garde d'une page à l'autre.
	 *
	 * Les listes ne lisent pas le hash, qui ouvre le fichier à qui le connaît par l'adresse publique du stockage. Elles ne
	 * peuvent donc pas juger l'état d'un envoi, qui se lit sur ce hash (`acceptRead()`), et choisissent leurs gestes d'après
	 * le statut et les dates ; chaque action rejuge l'état sur l'élément complet, et la condition de chaque écriture le porte.
	 */
	public function getAdmin(bool $shared, \Collection $cDecorUploadWaiting, int $nDecorUploadWaiting, \Collection $cDecorUploadExamined): string {

		\Asset::css('map', 'decorUpload.css');
		\Asset::js('map', 'decorUpload.js');

		// L'interrupteur et son libellé basculent le filtre, et la liste repart de sa première page
		$url = '/map/admin/decorUpload'.($shared ? '' : '?shared=1');

		$h = \main\DesignUi::getFilters(\main\DesignUi::getFilter(s("Partage accepté"), \util\TextUi::switch(['href' => $url], $shared), labelAttributes: ['href' => $url]), 'mb-2');

		if($cDecorUploadWaiting->empty()) {
			$waiting = \main\DesignUi::getEmpty(s("Aucun modèle à examiner."));
		} else {

			$form = new \util\FormUi();

			$waiting = $form->openAjax('/map/admin/decorUpload:doKeepAll');

				$waiting .= '<div class="util-cards util-cards-fill">';

					foreach($cDecorUploadWaiting as $eDecorUpload) {

						$waiting .= '<div class="util-card">';
							$waiting .= $form->hidden('ids[]', $eDecorUpload['eMapDecorUpload']);
							$waiting .= $this->getPreview($eDecorUpload, 'list');
							$waiting .= '<div class="mt-1">'.$this->getAbout($eDecorUpload).'</div>';
							$waiting .= '<div class="util-card-buttons util-card-foot">';
								// Ni la liste ni la carte ne lisent le hash : le geste suit l'accord et la date, l'action rejuge le reste
								if($eDecorUpload['sharedAt'] !== NULL and $eDecorUpload['chosenAt'] === NULL) {
									$waiting .= '<a '.$this->getChooseAttributes($eDecorUpload).' class="btn btn-outline-primary btn-sm">'.s("Sélectionner").'</a>';
								}
								$waiting .= '<a href="/map/admin/decorUpload:withdraw?id='.$eDecorUpload['eMapDecorUpload']['id'].'" class="btn btn-outline-primary btn-sm">'.s("Retirer").'</a>';
							$waiting .= '</div>';
						$waiting .= '</div>';

					}

				$waiting .= '</div>';

				$waiting .= '<div class="mt-2">'.$form->submit(s("Tout valider")).'</div>';

			$waiting .= $form->close();

		}

		$h .= \main\AdminUi::getBlock($waiting, s("À examiner").self::getCounter($nDecorUploadWaiting));

		if($cDecorUploadExamined->empty()) {
			return $h.\main\AdminUi::getBlock(\main\DesignUi::getEmpty(s("Aucun modèle examiné.")), s("Examinés"));
		}

		$list = '<div class="util-table util-table-middle util-table-stack util-table-stack-compact util-table-stack-headed util-list-cards util-list-cards-subject-md-up admin-list map-admin-uploads">';

			$list .= '<div class="util-table-head">';
				$list .= '<div class="util-table-stack-table-only">'.s("Modèle").'</div>';
				$list .= '<div class="util-table-stack-headed-subject">'.s("Nom").'</div>';
				$list .= '<div>'.s("État").'</div>';
				$list .= '<div></div>';
			$list .= '</div>';

			foreach($cDecorUploadExamined as $eDecorUpload) {
				$list .= $this->getExaminedRow($eDecorUpload);
			}

		$list .= '</div>';

		return $h.\main\AdminUi::getBlock($list, s("Examinés"));

	}

	/**
	 * Au téléphone, le rang ouvre son menu, dont la première entrée mène à la page qui modifie le compte de l'auteur. La
	 * carte d'un modèle gardé ne dit que son état et sa date : le panneau de retrait donne la date d'import, l'entrée
	 * « Sélectionner » le partage accepté. Un modèle retiré n'a ni l'un ni l'autre, et pas de roue au bureau : sa carte
	 * garde la ligne d'import, puis dit qui l'a examiné et le motif.
	 */
	private function getExaminedRow(DecorUpload $eDecorUpload): string {

		$name = self::getName($eDecorUpload);
		$isChosen = ($eDecorUpload['status'] === DecorUpload::KEPT and $eDecorUpload['chosenAt'] !== NULL);
		$hasGear = ($eDecorUpload['status'] === DecorUpload::KEPT);

		$moderator = $eDecorUpload[$isChosen ? 'chosenBy' : 'moderatedBy']->getName();
		$moderatedAt = \util\DateUi::numeric($eDecorUpload[$isChosen ? 'chosenAt' : 'moderatedAt'], \util\DateUi::DATE);
		$reason = ($eDecorUpload['status'] === DecorUpload::WITHDRAWN) ? self::p('reason')->values[$eDecorUpload['reason']] : '';

		$h = '<div class="util-table-row util-table-row-open util-table-stack-lead">';

			$h .= '<div class="util-table-stack-lead-cell">'.$this->getPreview($eDecorUpload, 'list').'</div>';

			$h .= '<div class="util-list-subject">';
				$h .= '<div>'.$name.'</div>';
				$h .= '<div class="util-annotation">'.encode($eDecorUpload['structure']['name']).' · <a href="'.self::urlAuthor($eDecorUpload).'" class="util-table-row-name">'.$eDecorUpload['createdBy']->getName().'</a></div>';
				$h .= '<div class="util-annotation'.($hasGear ? ' util-table-stack-table-only' : '').'">'.self::getImported($eDecorUpload).($eDecorUpload['sharedAt'] === NULL ? '' : ' · '.s("Partage accepté")).'</div>';
				if($reason !== '') {
					$h .= '<div class="util-annotation util-table-stack-card-only">'.s("Examiné par {value}", $moderator).' · '.$reason.'</div>';
				}
			$h .= '</div>';

			$h .= '<div class="util-table-stack-action">';
				$h .= $this->getState($eDecorUpload);
				$h .= '<div class="util-annotation util-table-stack-card-only">'.$moderatedAt.'</div>';
				$h .= '<div class="util-table-stack-table-only">';
					$h .= '<div class="util-annotation">'.s("Par {user} le {date}", ['user' => $moderator, 'date' => $moderatedAt]).'</div>';
					$h .= $reason;
				$h .= '</div>';
			$h .= '</div>';

			$gestures = $this->getExaminedGestures($eDecorUpload);

			$h .= \main\DesignUi::getListSwipe($this->getSwipe($gestures), 'div');

			$h .= '<div class="util-table-stack-action">';

				$items = '<a href="'.self::urlAuthor($eDecorUpload).'" class="dropdown-item hide-md-up">'.s("Modifier l'utilisateur").'</a>'; // le CSS ne fait pas du nom de l'auteur une entrée de la roue

				foreach($gestures as ['label' => $label, 'attributes' => $attributes]) {
					$items .= '<a '.$attributes.' class="dropdown-item">'.$label.'</a>';
				}

				$gear = \main\DesignUi::getGear($items, $name, rowMenu: TRUE);

				$h .= $hasGear ? $gear : '<div class="util-table-stack-card-only">'.$gear.'</div>';

			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	private function getSwipe(array $gestures): string {

		$h = '';

		foreach($gestures as ['swipe' => $label, 'icon' => $icon, 'tone' => $tone, 'attributes' => $attributes]) {
			$h .= \main\DesignUi::getListSwipeAction($icon, $label, $tone, $attributes);
		}

		return $h;

	}

	/**
	 * Les gestes sur un modèle examiné, pour sa roue et pour le plateau du glissé, où `swipe` les nomme. Un modèle retiré
	 * n'en a aucun.
	 *
	 * @return array<array{label: string, swipe: string, icon: string, tone: string, attributes: string}>
	 */
	private function getExaminedGestures(DecorUpload $eDecorUpload): array {

		if($eDecorUpload['status'] !== DecorUpload::KEPT) {
			return [];
		}

		$gestures = [];

		if($eDecorUpload['sharedAt'] !== NULL and $eDecorUpload['chosenAt'] === NULL) {
			$gestures[] = ['label' => s("Sélectionner"), 'swipe' => s("Sélectionner"), 'icon' => 'check-lg', 'tone' => 'success', 'attributes' => $this->getChooseAttributes($eDecorUpload)];
		}

		$gestures[] = ['label' => s("Retirer le modèle"), 'swipe' => s("Retirer"), 'icon' => 'trash', 'tone' => 'danger', 'attributes' => 'href="/map/admin/decorUpload:withdraw?id='.$eDecorUpload['eMapDecorUpload']['id'].'"'];

		return $gestures;

	}

	/** Un compteur à zéro s'afficherait : il n'est pas posé. */
	private static function getCounter(int $number): string {
		return ($number > 0) ? ' '.\main\DesignUi::getCounter($number) : '';
	}

	/**
	 * Le nom du bâtiment ou de l'élément qui montre le modèle, déjà échappé.
	 */
	private static function getName(DecorUpload $eDecorUpload): string {

		$eDecor = $eDecorUpload['building']->notEmpty() ? $eDecorUpload['building'] : $eDecorUpload['object'];

		return encode($eDecor['name']);

	}

	/**
	 * Le modèle à examiner : le nom, la structure, puis l'auteur et la date d'import.
	 */
	private function getAbout(DecorUpload $eDecorUpload): string {

		$h = '<b>'.self::getName($eDecorUpload).'</b>';
		$h .= '<div class="util-annotation">'.encode($eDecorUpload['structure']['name']).'</div>';
		$h .= '<div class="mt-1"><a href="'.self::urlAuthor($eDecorUpload).'">'.$eDecorUpload['createdBy']->getName().'</a></div>';
		$h .= '<div class="util-annotation">'.self::getImported($eDecorUpload).'</div>';

		return $h;

	}

	/**
	 * La page de modification du compte et non la recherche des utilisateurs (`/user/admin/?id=`), qui ne trouve que les comptes publics.
	 */
	private static function urlAuthor(DecorUpload $eDecorUpload): string {
		return '/user/admin/:update?id='.$eDecorUpload['createdBy']['id'];
	}

	private static function getImported(DecorUpload $eDecorUpload): string {
		return s("Importé le {value}", \util\DateUi::numeric($eDecorUpload['createdAt'], \util\DateUi::DATE_HOUR_MINUTE));
	}

	/**
	 * L'aperçu tourne sur lui-même (`MapDecorUploadViewer`), lu par sa route et jamais par l'adresse du stockage. Un modèle
	 * retiré n'a plus de fichier : sa vignette reste vide, la marque « Retiré » dit pourquoi. `$place` distingue le
	 * conteneur de la liste de celui du panneau de retrait, ouvert par-dessus la liste du même modèle.
	 */
	private function getPreview(DecorUpload $eDecorUpload, string $place): string {

		if($eDecorUpload['status'] === DecorUpload::WITHDRAWN) {
			return '<div class="util-preview map-admin-upload-preview util-preview-erased"></div>';
		}

		$h = '<div class="util-preview map-admin-upload-preview" data-url="'.self::url($eDecorUpload).'" data-index="'.encode(json_encode($eDecorUpload['bakedIndex'], JSON_UNESCAPED_UNICODE)).'" onrender="MapDecorUploadViewer.show(this)">';
			$h .= new \scene\SceneUi()->getContainer('map-decor-upload-'.$place.'-'.$eDecorUpload['eMapDecorUpload']['id'], []);
			$h .= '<canvas></canvas>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * « Sélectionner » envoie le remerciement : la confirmation le dit, ou dit qu'il ne partira pas faute d'adresse.
	 */
	private function getChooseAttributes(DecorUpload $eDecorUpload): string {

		$name = $eDecorUpload['createdBy']->getName();

		$confirm = ($eDecorUpload['createdBy']['email'] !== NULL) ?
			s("Sélectionner ce modèle et envoyer un remerciement à {value} ?", $name) :
			s("Sélectionner ce modèle ? {value} n'a plus d'adresse e-mail et ne recevra pas de remerciement.", $name);

		return 'data-ajax="/map/admin/decorUpload:doChoose" post-id="'.$eDecorUpload['eMapDecorUpload']['id'].'" data-confirm="'.$confirm.'"';

	}

	/**
	 * Une seule marque : « Sélectionné » remplace « Gardé », qu'il vaut.
	 */
	private function getState(DecorUpload $eDecorUpload): string {

		if($eDecorUpload['status'] === DecorUpload::WITHDRAWN) {
			return '<span class="badge badge-danger badge-text-sm-down">'.s("Retiré").'</span>';
		}

		return '<span class="badge badge-success badge-text-sm-down">'.($eDecorUpload['chosenAt'] === NULL ? s("Gardé") : s("Sélectionné")).'</span>';

	}

	public function withdraw(DecorUpload $eDecorUpload): \Panel {

		\Asset::css('map', 'decorUpload.css');
		\Asset::js('map', 'decorUpload.js');

		$form = new \util\FormUi();

		$author = $eDecorUpload['createdBy']->getName();
		$name = self::getName($eDecorUpload);
		$hasEmail = ($eDecorUpload['createdBy']['email'] !== NULL);

		$h = $form->openAjax('/map/admin/decorUpload:doWithdraw', ['class' => 'form-columns form-columns-33 form-columns-xs']);

			$h .= $form->hidden('id', $eDecorUpload['eMapDecorUpload']);

			$h .= $form->group(s("Modèle"), $this->getPreview($eDecorUpload, 'withdraw'));

			$h .= $form->dynamicGroup($eDecorUpload, 'reason');

			$h .= $form->dynamicGroup($eDecorUpload, 'reasonText', function(\PropertyDescriber $d) use($author, $hasEmail) {
				$d->labelAfter = \util\FormUi::info($hasEmail ? s("Envoyée à {value} dans l'e-mail.", $author) : s("{value} n'a plus d'adresse e-mail et ne la recevra pas.", $author));
			});

			$consequences = [
				['icon' => 'trash', 'text' => s("<b>Le modèle</b> sera effacé.")],
				$eDecorUpload['building']->notEmpty() ?
					['icon' => 'house', 'text' => s("<b>{value}</b> reprendra sa forme par défaut sur son plan.", $name)] :
					['icon' => 'box', 'text' => s("<b>{value}</b> deviendra une boite grise sur son plan.", $name)]
			];

			if($eDecorUpload['chosenAt'] !== NULL) {
				$consequences[] = ['icon' => 'x-lg', 'text' => s("<b>Le modèle</b> ne sera pas proposé aux autres utilisateurs.")];
			}

			if($hasEmail) {
				$consequences[] = ['icon' => 'envelope', 'text' => s("<b>{value}</b> recevra le motif par e-mail.", $author)];
			}

			$h .= \main\DesignUi::getWeigh('danger', 'house-x', NULL, NULL, $consequences, [s("{value} peut importer un autre modèle.", $author)], FALSE);

			$h .= $form->group(
				content: $form->submit(s("Retirer le modèle"), ['class' => 'btn btn-danger'])
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-map-decor-upload-withdraw',
			title: s("Retirer le modèle 3D"),
			subTitle: s("{name} · {structure} · importé le {date}", [
				'name' => $name,
				'structure' => encode($eDecorUpload['structure']['name']),
				'date' => \util\DateUi::numeric($eDecorUpload['createdAt'], \util\DateUi::DATE)
			]),
			body: $h
		);

	}

	/**
	 * À l'auteur, quand l'équipe retire son modèle : le motif, la précision, et ce qui lui reste possible. L'invitation à
	 * répondre ne vient qu'avec une adresse de contestation, qui reçoit la réponse ; le pied ordinaire dit alors le contraire
	 * (« une adresse qui ne reçoit pas de réponse ») et n'est pas posé.
	 */
	public function getWithdrawnMail(DecorUpload $eDecorUpload, ?string $contest): array {

		$values = [
			'name' => self::getName($eDecorUpload),
			'date' => \util\DateUi::textual($eDecorUpload['createdAt'], \util\DateUi::DATE)
		];

		if($eDecorUpload['building']->notEmpty()) {
			$heroText = s("L'équipe de Ouvretaferme a retiré le modèle 3D « {name} » que vous avez importé le {date}. Le fichier est effacé et le bâtiment reprend sa forme par défaut. Vous pouvez importer un autre modèle.", $values);
		} else {
			$heroText = s("L'équipe de Ouvretaferme a retiré le modèle 3D « {name} » que vous avez importé le {date}. Le fichier est effacé et l'élément devient une boite grise sur votre plan. Vous pouvez importer un autre modèle.", $values);
		}

		if($contest !== NULL) {
			$heroText .= ' '.s("Si vous pensez qu'il s'agit d'une erreur, répondez à cet e-mail.");
		}

		return \main\MailSoftwareUi::format(
			s("Votre modèle 3D a été retiré"),
			heroTitle: s("Votre modèle 3D a été retiré"),
			heroText: $heroText,
			facts: [s("Motif") => self::p('reason')->values[$eDecorUpload['reason']]],
			quote: \util\TextUi::multiline($eDecorUpload['reasonText']),
			footer: ($contest === NULL)
		);

	}

	/**
	 * À l'auteur, quand l'équipe sélectionne son modèle : un remerciement, sans bouton, il n'y a rien à faire après.
	 */
	public function getChosenMail(DecorUpload $eDecorUpload): array {

		return \main\MailSoftwareUi::format(
			s("Merci pour votre modèle 3D"),
			heroTitle: s("Merci pour votre modèle 3D"),
			heroText: s("L'équipe de Ouvretaferme a sélectionné le modèle 3D « {name} » que vous avez importé le {date}. Comme vous l'avez accepté, il sera proposé aux autres utilisateurs pour décorer leur plan. Merci pour ce partage.", [
				'name' => self::getName($eDecorUpload),
				'date' => \util\DateUi::textual($eDecorUpload['createdAt'], \util\DateUi::DATE)
			])
		);

	}

	public static function p(string $property): \PropertyDescriber {

		$d = DecorUpload::model()->describer($property, [
			'reason' => s("Motif"),
			'reasonText' => s("Précision"),
		]);

		switch($property) {

			case 'reason' :
				$d->field = 'radio';
				$d->values = [
					DecorUpload::PERSON => s("Il représente une personne réelle"),
					DecorUpload::BRAND => s("Il reprend une marque ou un personnage soumis à des droits"),
					DecorUpload::OFFENSIVE => s("Il est choquant ou haineux"),
					DecorUpload::OTHER => s("Autre motif")
				];
				$d->attributes = [
					'required' => TRUE
				];
				break;

			case 'reasonText' :
				$d->field = 'textarea';
				$d->attributes = [
					'data-limit' => DecorUpload::model()->getPropertyRange('reasonText')[1],
					'rows' => 4
				];
				break;

		}

		return $d;

	}

}
?>
