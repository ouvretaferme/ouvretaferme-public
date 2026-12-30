<?php
namespace structure;

/**
 * L'onglet Webhooks de la page des intégrations : une carte par abonnement, sur la carte d'une aide
 * (`production/aid/ui/Aid.u.php`, `getCard()`), puis la vue d'un abonnement, sa carte refaite et ses
 * envois. Les abonnements vivent dans `framework/api`, qui ne connait pas la structure : l'écran est ici,
 * les libellés de l'API dans `\api\WebhookUi` et `\api\WebhookDeliveryUi`.
 *
 * L'adresse s'affiche par son hôte et son chemin, en texte, jamais en lien ni dans un attribut : sa
 * requête peut porter un secret, et la page qui l'ouvrirait le donnerait au serveur d'en face.
 */
class WebhookUi {

	/**
	 * `$url` est l'adresse de la liste des abonnements sur la page qui les montre, celle où mènent leurs liens : la
	 * page des intégrations de la structure quand elle manque. Une autre page la donne (Mes accès à l'API de
	 * Construire), et la suppression la recharge au lieu de ramener aux intégrations.
	 */
	public function __construct(
		protected ?string $url = NULL
	) {
	}

	/**
	 * `$secret` est le secret de signature que la page ne montre qu'une fois, après une création ou un
	 * changement de secret : `['value' => …, 'rotated' => bool]`, NULL sinon.
	 */
	public function getList(Structure $eStructure, \Collection $cWebhook, bool $hasToken, bool $closed, ?array $secret): string {

		$h = $this->getSecret($secret);

		if($cWebhook->empty()) {

			$text = s("Un abonnement envoie un message à votre serveur à chaque événement de la structure, par exemple une commande reçue.");

			if($hasToken) {
				$buttons = ($closed === FALSE) ? $this->getCreateButton($eStructure, 'btn-primary') : '';
			} else {
				$text .= ' '.\api\AlertUi::getWebhookTokenMissing();
				$buttons = '';
			}

			return $h.\main\DesignUi::getBlockEmpty(s("Aucun abonnement"), $text, $buttons);

		}

		// Au plafond, le compte dit déjà pourquoi l'ajout ne s'offre plus
		$create = ($closed === FALSE and $hasToken and $cWebhook->count() < \api\ApiSetting::WEBHOOK_LIMIT)
			? $this->getCreateButton($eStructure, 'btn-outline-primary')
			: '';

		$h .= \main\DesignUi::getActionBar(
			'<p class="util-annotation">'.p("{value} abonnement sur {limit}", "{value} abonnements sur {limit}", $cWebhook->count(), ['limit' => \api\ApiSetting::WEBHOOK_LIMIT]).'</p>',
			$create,
			'mb-1'
		);

		// Sans clé valable, l'ajout ne s'offre pas, comme sur l'onglet vide
		if($closed === FALSE and $hasToken === FALSE) {
			$h .= '<p class="util-annotation mb-1">'.\api\AlertUi::getWebhookTokenMissing().'</p>';
		}

		$h .= '<div class="util-cards util-cards-1 mb-2">';

			foreach($cWebhook as $eWebhook) {
				$h .= $this->getCard($eStructure, $eWebhook, $closed, FALSE);
			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * La vue d'un abonnement : sa carte, qui porte tous ses gestes, puis ses envois.
	 */
	public function getView(Structure $eStructure, \api\Webhook $eWebhook, bool $closed, ?array $secret, \Collection $cWebhookDelivery, int $nWebhookDelivery, bool $failed, int $page, float $nPage): string {

		$h = $this->getSecret($secret);

		$h .= '<p class="mb-1"><a href="'.$this->getUrl($eStructure).'">'.\Asset::icon('arrow-left').' '.s("Tous les abonnements").'</a></p>';

		$h .= '<div class="util-cards util-cards-1 mb-2">'.$this->getCard($eStructure, $eWebhook, $closed, TRUE).'</div>';

		$h .= \main\DesignUi::getTitle(
			'h3',
			s("Envois des {value} derniers jours", \api\ApiSetting::WEBHOOK_RETENTION_DAYS),
			$failed ?
				'<a href="'.$this->getUrlView($eStructure, $eWebhook).'" class="btn btn-outline-primary">'.\Asset::icon('funnel').' '.s("Voir tous les envois").'</a>' :
				'<a href="'.$this->getUrlView($eStructure, $eWebhook, TRUE).'" class="btn btn-outline-primary">'.\Asset::icon('funnel').' '.s("Voir les échecs seulement").'</a>'
		);

		if($nWebhookDelivery === 0) {

			if($failed) {
				$h .= \main\DesignUi::getBlockEmpty(s("Aucun échec ces {value} derniers jours", \api\ApiSetting::WEBHOOK_RETENTION_DAYS));
			} else {
				$h .= \main\DesignUi::getBlockEmpty(s("Aucun envoi ces {value} derniers jours", \api\ApiSetting::WEBHOOK_RETENTION_DAYS));
			}

			return $h;

		}

		$h .= '<table class="util-table-stack util-list-cards apiKey-log">';

			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th>'.s("Date").'</th>';
					$h .= '<th>'.\api\WebhookDeliveryUi::p('kind')->label.'</th>';
					$h .= '<th>'.s("Tentative").'</th>';
					$h .= '<th class="text-end">'.s("Durée").'</th>';
					$h .= '<th></th>';
				$h .= '</tr>';
			$h .= '</thead>';

			$h .= '<tbody>';

				$resend = ($closed === FALSE and $eWebhook->acceptResend());

				foreach($cWebhookDelivery as $eWebhookDelivery) {
					$h .= $this->getDelivery($eStructure, $eWebhookDelivery, $resend);
				}

			$h .= '</tbody>';

		$h .= '</table>';

		$h .= \util\TextUi::pagination($page, $nPage, $this->getUrlView($eStructure, $eWebhook, $failed), argument: 'webhookPage');

		return $h;

	}

	protected function getSecret(?array $secret): string {

		if($secret === NULL) {
			return '';
		}

		return new ApiKeyUi()->getCreatedBanner(
			'webhook-secret',
			$secret['rotated'] ? s("Le secret de signature a changé") : s("L'abonnement est créé"),
			s("Copiez ce secret de signature maintenant, il ne sera plus affiché. Le serveur qui reçoit les messages en a besoin pour vérifier leur signature."),
			$secret['value'],
			s("Secret copié")
		);

	}

	/**
	 * La carte d'un abonnement. Dans la liste, le geste que son état appelle puis sa vue ; dans sa vue
	 * (`$full`), tous ses gestes et tous ses événements. Sans l'offre, il ne reste que la suspension et la
	 * suppression, que l'API n'a pas à ouvrir.
	 */
	public function getCard(Structure $eStructure, \api\Webhook $eWebhook, bool $closed, bool $full): string {

		[$label, $tint, $icon, $accent] = \api\WebhookUi::getState($eWebhook);

		$h = '<div class="util-deck util-deck-lg util-deck-flat util-tint-settings'.($accent === '' ? '' : ' util-deck-accent-'.$accent).'">';

			$kicker = '<div class="util-deck-kicker"><span class="badge badge-lg '.$tint.'">'.\Asset::icon($icon).$label.'</span></div>';

			if($eWebhook['address'] === NULL) {
				$h .= \main\DesignUi::getDeckHeadVisual('', s("Adresse illisible"), kicker: $kicker);
			} else {
				$h .= \main\DesignUi::getDeckHeadVisual(
					'',
					encode($eWebhook['address']['host']),
					kicker: $kicker,
					more: '<p class="text-break">'.encode('https://'.$eWebhook['address']['host'].$eWebhook['address']['path']).'</p>',
					titleAttributes: ['class' => 'text-break']
				);
			}

			$h .= $this->getCardCells($eWebhook, $full);

			$band = $this->getCardBand($eWebhook);

			if($band !== '') {
				$h .= '<div class="util-deck-band util-deck-band-state util-deck-band-plain">'.$band.'</div>';
			}

			$doors = $full ? $this->getViewDoors($eStructure, $eWebhook, $closed) : $this->getCardDoors($eStructure, $eWebhook, $closed);

			if($doors !== '') {
				$h .= '<div class="util-deck-band util-deck-band-doors">'.$doors.'</div>';
			}

		$h .= '</div>';

		return $h;

	}

	protected function getCardCells(\api\Webhook $eWebhook, bool $full): string {

		[$key, $keyDetail] = \api\WebhookUi::getToken($eWebhook);

		$h = '<div class="util-deck-cells">';
			$h .= \main\DesignUi::getDeckCell(\api\WebhookUi::p('types')->label, \api\WebhookUi::getEvents($eWebhook['types'], $full), 'bell');
			$h .= \main\DesignUi::getDeckCell(\api\WebhookUi::p('token')->label, $key, 'key', $keyDetail);
			if($eWebhook['lastSuccessAt'] !== NULL) {
				$h .= \main\DesignUi::getDeckCell(s("Dernier message reçu"), \api\WebhookUi::getDateTime($eWebhook['lastSuccessAt']), 'envelope-check');
			}
		$h .= '</div>';

		return $h;

	}

	/**
	 * Ce que l'état dit de plus que son badge : depuis quand, pourquoi, et ce qui sera perdu.
	 */
	protected function getCardBand(\api\Webhook $eWebhook): string {

		switch($eWebhook['status']) {

			case \api\Webhook::PENDING :
				if(\api\WebhookUi::isVerifying($eWebhook)) {
					return s("La vérification de l'adresse est en cours. Votre serveur doit renvoyer le jeton reçu.");
				}
				$eWebhookDelivery = $eWebhook['eWebhookDeliveryVerify'];
				if($eWebhookDelivery->empty() or $eWebhookDelivery['sentAt'] === NULL) {
					return s("L'adresse n'a pas renvoyé le jeton de vérification.");
				}
				return p("L'adresse n'a pas renvoyé le jeton de vérification, après {value} tentative le {date}.", "L'adresse n'a pas renvoyé le jeton de vérification, après {value} tentatives le {date}.", $eWebhookDelivery['tries'], ['date' => \api\WebhookUi::getDateTime($eWebhookDelivery['sentAt'])]);

			case \api\Webhook::ACTIVE :
				if($eWebhook->isFailing()) {
					return s("Cette adresse ne répond plus aux messages depuis le {since}. Sans réponse, l'abonnement pourra être coupé à partir du {until}.", [
						'since' => \util\DateUi::numeric($eWebhook['failingSince'], \util\DateUi::DATE),
						'until' => \util\DateUi::numeric($eWebhook->getFailureDate(), \util\DateUi::DATE)
					]);
				}
				if($eWebhook->acceptRotate() === FALSE) {
					return s("Les messages sont encore signés avec l'ancien secret jusqu'au {date}. Vous pourrez changer le secret de nouveau après cette date.", ['date' => \api\WebhookUi::getDateTime($eWebhook['secretPreviousUntil'])]);
				}
				return '';

			case \api\Webhook::PAUSED :
				$lost = s("Les événements survenus pendant la suspension ne seront pas envoyés.");
				return ($eWebhook['statusAt'] === NULL) ? $lost : s("Suspendu le {value}.", \util\DateUi::numeric($eWebhook['statusAt'], \util\DateUi::DATE)).' '.$lost;

			case \api\Webhook::DISABLED :
				$cause = \api\WebhookUi::getDisabledCause($eWebhook['disabledReason']).' '.s("Les événements survenus depuis la coupure ne seront pas envoyés.");
				return ($eWebhook['statusAt'] === NULL) ? $cause : s("Coupé le {value}.", \util\DateUi::numeric($eWebhook['statusAt'], \util\DateUi::DATE)).' '.$cause;

		}

	}

	protected function getCardDoors(Structure $eStructure, \api\Webhook $eWebhook, bool $closed): string {

		if($closed) {
			return ($eWebhook->acceptPause() ? $this->getPauseDoor($eStructure, $eWebhook) : '').$this->getDeleteDoor($eStructure, $eWebhook);
		}

		return $this->getStateDoor($eStructure, $eWebhook).'<a href="'.$this->getUrlView($eStructure, $eWebhook).'" class="btn btn-sm btn-light">'.\Asset::icon('list-ul').' '.s("Voir l'abonnement").'</a>';

	}

	protected function getViewDoors(Structure $eStructure, \api\Webhook $eWebhook, bool $closed): string {

		if($closed) {
			return $this->getCardDoors($eStructure, $eWebhook, TRUE);
		}

		$h = $this->getStateDoor($eStructure, $eWebhook);

		if($eWebhook->acceptRotate()) {
			$h .= $this->getDoor($eStructure, $eWebhook, 'doWebhookRotate', 'arrow-repeat', s("Changer le secret"), confirm: s("Changer le secret de signature ? Les messages seront encore signés avec l'ancien secret pendant {value} heures.", \api\ApiSetting::WEBHOOK_ROTATION_HOURS));
		}

		if($eWebhook->acceptPause()) {
			$h .= $this->getPauseDoor($eStructure, $eWebhook);
		}

		$h .= $this->getDeleteDoor($eStructure, $eWebhook);

		return $h;

	}

	/**
	 * Le geste que l'état appelle : l'essai d'un abonnement actif, la relance d'une vérification échouée,
	 * la reprise d'un abonnement suspendu, la réactivation d'un abonnement coupé.
	 */
	protected function getStateDoor(Structure $eStructure, \api\Webhook $eWebhook): string {

		if($eWebhook->acceptTest()) {
			return $this->getDoor($eStructure, $eWebhook, 'doWebhookTest', 'send', s("Envoyer un message d'essai"));
		} else if($eWebhook['status'] === \api\Webhook::PENDING and $eWebhook->acceptVerify()) {
			return $this->getDoor($eStructure, $eWebhook, 'doWebhookVerify', 'arrow-clockwise', s("Relancer la vérification"));
		} else if($eWebhook->acceptResume()) {
			return $this->getDoor($eStructure, $eWebhook, 'doWebhookResume', 'play-fill', s("Reprendre"));
		} else if($eWebhook->acceptEnableWithToken()) {
			return '<a href="/structure/apiKey:webhookToken?structure='.$eStructure['id'].'&id='.$eWebhook['id'].'" class="btn btn-sm btn-light">'.\Asset::icon('key').' '.s("Réactiver avec une autre clé").'</a>';
		} else if($eWebhook->acceptEnable()) {
			return $this->getDoor($eStructure, $eWebhook, 'doWebhookEnable', 'arrow-clockwise', s("Réactiver"));
		} else {
			return '';
		}

	}

	protected function getPauseDoor(Structure $eStructure, \api\Webhook $eWebhook): string {
		return $this->getDoor($eStructure, $eWebhook, 'doWebhookPause', 'pause-fill', s("Suspendre"));
	}

	protected function getDeleteDoor(Structure $eStructure, \api\Webhook $eWebhook): string {
		return $this->getDoor($eStructure, $eWebhook, 'doWebhookDelete', 'trash', s("Supprimer"), confirm: s("Supprimer cet abonnement ? Votre serveur n'en recevra plus aucun message, et vous perdrez la liste de ses envois."), danger: TRUE);
	}

	protected function getDoor(Structure $eStructure, \api\Webhook $eWebhook, string $action, string $icon, string $label, ?string $confirm = NULL, bool $danger = FALSE): string {

		$h = '<a data-ajax="/structure/apiKey:'.$action.'" post-structure="'.$eStructure['id'].'" post-id="'.$eWebhook['id'].'"'.($this->url === NULL ? '' : ' post-reload="1"').' class="btn btn-sm '.($danger ? 'btn-danger-light' : 'btn-light').'"'.($confirm === NULL ? '' : ' data-confirm="'.encode($confirm).'"').'>';
			$h .= \Asset::icon($icon).' '.$label;
		$h .= '</a>';

		return $h;

	}

	protected function getCreateButton(Structure $eStructure, string $class): string {
		return '<a href="/structure/apiKey:webhookCreate?structure='.$eStructure['id'].'" class="btn '.$class.'">'.\Asset::icon('plus-circle').' '.s("Ajouter un abonnement").'</a>';
	}

	/**
	 * Un envoi : sa date, son état et son message, la tentative où il en est, sa durée, et le renvoi d'un échec. Au
	 * téléphone, la durée se lit sous le message, après la cause d'un échec, avec le nombre de tentatives à partir de la
	 * deuxième, et le rang d'un échec ouvre le menu qui porte son renvoi.
	 */
	protected function getDelivery(Structure $eStructure, \api\WebhookDelivery $eWebhookDelivery, bool $resend): string {

		$type = \api\WebhookDeliveryUi::getMessage($eWebhookDelivery);
		$details = \api\WebhookDeliveryUi::getDetails($eWebhookDelivery);

		// Le code d'un envoi reçu s'écrit en texte au téléphone, comme celui d'un appel réussi (`ApiKeyUi::getLogStatus()`)
		if($eWebhookDelivery['status'] === \api\WebhookDelivery::SUCCESS and $eWebhookDelivery['code'] !== NULL) {
			$status = '<span class="badge badge-success badge-text-sm-down">'.$eWebhookDelivery['code'].'</span>';
		} else {
			$status = \api\WebhookDeliveryUi::getStatus($eWebhookDelivery);
		}

		$tries = s("Tentative {tries} sur {maximum}", ['tries' => $eWebhookDelivery['tries'], 'maximum' => $eWebhookDelivery->getTriesMaximum()]);
		$time = ($eWebhookDelivery['time'] === NULL) ? '' : s("{value} s", \util\TextUi::number($eWebhookDelivery['time'], 3));

		// Sans essai, pas de durée à mesurer : la cellule reste vide. Un essai qui n'a pas pu signer (secret illisible) n'a rien mesuré : son tiret reste
		$timeCell = ($time === '' and $eWebhookDelivery['tries'] > 0) ? \util\TextUi::none() : $time;

		$acceptResend = ($resend and $eWebhookDelivery->acceptResend());
		$resendLabel = s("Renvoyer");
		$resendAttributes = 'data-ajax="/structure/apiKey:doWebhookResend" post-structure="'.$eStructure['id'].'" post-id="'.$eWebhookDelivery['id'].'"';

		$h = '<tr'.($acceptResend ? ' class="util-table-row-open"' : '').'>';

			$h .= '<td class="td-min-content apiKey-log-date util-table-stack-table-only">'.\util\DateUi::numeric($eWebhookDelivery['createdAt']).'</td>';

			$h .= '<td class="util-table-stack-parts">';

				$h .= '<div class="util-list-subject apiKey-log-line">'.$status.' <span class="apiKey-log-method">'.$type.'</span></div>';

				$figures = implode(' · ', array_filter([
					$time,
					($eWebhookDelivery['tries'] > 1) ? s("{tries} tentatives sur {maximum}", ['tries' => $eWebhookDelivery['tries'], 'maximum' => $eWebhookDelivery->getTriesMaximum()]) : ''
				]));

				if($details !== []) {
					$h .= '<div class="util-annotation util-table-stack-block">'.implode(' · ', $details).($figures === '' ? '' : '<span class="util-table-stack-card-only"> · '.$figures.'</span>').'</div>';
				} else if($figures !== '') {
					$h .= '<div class="util-annotation util-table-stack-block util-table-stack-card-only">'.$figures.'</div>';
				}

			$h .= '</td>';

			$h .= '<td class="td-min-content util-table-stack-table-only">'.$tries.'</td>';
			$h .= '<td class="td-min-content text-end apiKey-log-time util-table-stack-table-only">'.$timeCell.'</td>';

			$h .= ApiKeyUi::getLogMoment($eWebhookDelivery['createdAt']);

			if($acceptResend) {
				$h .= \main\DesignUi::getListSwipe(\main\DesignUi::getListSwipeAction('arrow-clockwise', $resendLabel, 'secondary', $resendAttributes));
			}

			$h .= '<td class="td-min-content text-end util-table-stack-action">';
				if($acceptResend) {
					$h .= '<div class="util-table-stack-table-only"><a '.$resendAttributes.' class="btn btn-sm btn-outline-primary">'.\main\DesignUi::getActionLabel('arrow-clockwise', $resendLabel).'</a></div>';
					$h .= '<div class="util-table-stack-card-only">'.\main\DesignUi::getGear('<a '.$resendAttributes.' class="dropdown-item">'.$resendLabel.'</a>', $type, rowMenu: TRUE).'</div>';
				}
			$h .= '</td>';

		$h .= '</tr>';

		return $h;

	}

	/**
	 * Les cases des événements suivent la clé choisie : `apiKey.js` les redemande à chaque changement de clé
	 * (`getTypesGroup()`), et celles que la clé ne lit pas sont fermées, leur raison dessous. Sous une clé qui
	 * n'en ouvre aucune, la création est fermée.
	 */
	public function create(Structure $eStructure, \api\Webhook $eWebhook): \Panel {

		\Asset::js('structure', 'apiKey.js');

		$form = new \util\FormUi();

		$h = $form->openAjax('/structure/apiKey:doWebhookCreate', ['autocomplete' => 'off']);

			$h .= $form->hidden('structure', $eStructure);

			$h .= $form->dynamicGroups($eWebhook, ['url*', 'token*']);
			$h .= $this->getTypesGroup($eWebhook);

			$h .= $form->group(
				content: \main\DesignUi::getCallout(
					'info',
					'<p>'.s("Un message de vérification part à cette adresse dès la création. L'abonnement devient actif quand votre serveur renvoie le jeton reçu.").'</p>'.
					'<p>'.s("Le secret de signature sera affiché une seule fois, à la création.").'</p>'
				)
			);

			$h .= $form->group(
				content: $form->submit(s("Créer l'abonnement"), self::hasTypeOpen($eWebhook) ? [] : ['disabled' => TRUE])
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-webhook-create',
			title: s("Ajouter un abonnement"),
			body: $h
		);

	}

	/**
	 * Le champ des événements seul, tel que `create()` le pose, pour la clé que l'élément porte.
	 */
	public function getTypesGroup(\api\Webhook $eWebhook): string {

		if(self::hasTypeOpen($eWebhook)) {
			return new \util\FormUi()->dynamicGroup($eWebhook, 'types*');
		}

		// Aucune case ouverte : la raison une fois, à la place des cases qui la rediraient chacune
		$subjects = array_map(\api\WebhookUi::getScopeSubject(...), array_unique(array_values($eWebhook['typeScopes'])));

		$reason = match(count($subjects)) {
			1 => s("La clé choisie n'a pas accès aux {value}. Choisissez une clé qui y a accès pour recevoir ces événements.", $subjects[0]),
			2 => s("La clé choisie n'a accès ni aux {first} ni aux {second}. Choisissez une clé qui y a accès pour recevoir ces événements.", ['first' => $subjects[0], 'second' => $subjects[1]]),
			default => s("La clé choisie n'a accès aux données d'aucun de ces événements. Choisissez une autre clé."),
		};

		return new \util\FormUi()->dynamicGroup($eWebhook, 'types*', function(\PropertyDescriber $d) use ($reason) {
			$d->field = fn() => \main\DesignUi::getCallout('info', encode($reason));
			// Sans champ pour la poser, l'enveloppe que le changement de clé remplace est dite ici
			$d->wrapper = 'types';
		});

	}

	/**
	 * La clé que porte l'élément lit-elle au moins un des événements proposés : sans cela, aucune case
	 * n'est à cocher et la création ne s'offre pas.
	 */
	public static function hasTypeOpen(\api\Webhook $eWebhook): bool {

		$eWebhook->expects(['typeScopes', 'typesClosed']);

		return count($eWebhook['typesClosed']) < count($eWebhook['typeScopes']);

	}

	/**
	 * La réactivation d'un abonnement coupé pour sa clé, sous une autre clé de la structure.
	 */
	public function updateToken(Structure $eStructure, \api\Webhook $eWebhook): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/structure/apiKey:doWebhookEnable', ['autocomplete' => 'off']);

			$h .= $form->hidden('structure', $eStructure);
			$h .= $form->hidden('id', $eWebhook);

			$h .= '<p>'.s("La clé de cet abonnement est révoquée ou expirée, ou son porteur n'a plus accès à la structure. L'abonnement repart sous la clé choisie, après la vérification de son adresse.").'</p>';

			$h .= $form->dynamicGroups($eWebhook, ['token*']);

			$h .= $form->group(
				content: $form->submit(s("Réactiver"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-webhook-token',
			title: s("Réactiver avec une autre clé"),
			body: $h
		);

	}

	protected function getUrl(Structure $eStructure): string {
		return $this->url ?? self::url($eStructure);
	}

	protected function getUrlView(Structure $eStructure, \api\Webhook $eWebhook, bool $failed = FALSE): string {
		return self::setWebhook($this->getUrl($eStructure), $eWebhook, $failed);
	}

	// L'adresse de la page des intégrations peut ne porter aucun argument (`StructureUi::urlStructureApi()`).
	public static function url(Structure $eStructure): string {
		return \util\HttpUi::setArgument(StructureUi::urlStructureApi($eStructure), 'tab', 'webhooks');
	}

	public static function urlView(Structure $eStructure, \api\Webhook $eWebhook, bool $failed = FALSE): string {
		return self::setWebhook(self::url($eStructure), $eWebhook, $failed);
	}

	private static function setWebhook(string $url, \api\Webhook $eWebhook, bool $failed): string {

		$url = \util\HttpUi::setArgument($url, 'webhook', $eWebhook['id']);

		return $failed ? \util\HttpUi::setArgument($url, 'failed', 1) : $url;

	}

}
?>
