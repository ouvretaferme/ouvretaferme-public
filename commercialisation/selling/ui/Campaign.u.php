<?php
namespace selling;

class CampaignUi {

	public function __construct() {

		\Asset::css('selling', 'campaign.css');
		\Asset::js('selling', 'campaign.js');

	}

	public static function getMailingHeader(\structure\Structure $eStructure, int $level = 1, bool $create = TRUE): string {

		return \main\DesignUi::getPageHeader(
			s("E-mailing"),
			level: $level,
			create: ($create and new Campaign(['structure' => $eStructure])->canCreate())
				? \main\DesignUi::getCreateButton('/selling/campaign:createSelect?id='.$eStructure['id'], s("Nouvelle campagne"))
				: ''
		);

	}

	/** L'écriture d'une campagne de cette source, sans titre ni contenu. */
	public static function urlCreate(Campaign $eCampaign): string {

		$eCampaign->expects(['structure', 'source']);

		$url = '/selling/campaign:create?structure='.$eCampaign['structure']['id'];

		// Une campagne dont le groupe a été supprimé se reprend en choisissant ses destinataires parmi les contacts
		if(
			$eCampaign['source'] === NULL or
			($eCampaign['source'] === Campaign::GROUP and $eCampaign['sourceGroup']->empty())
		) {
			return $url;
		}

		return $url.'&source='.$eCampaign['source'].match($eCampaign['source']) {
			Campaign::SHOP => '&sourceShop='.$eCampaign['sourceShop']['id'],
			Campaign::GROUP => '&sourceGroup='.$eCampaign['sourceGroup']['id'],
			Campaign::PERIOD => '&sourcePeriod='.$eCampaign['sourcePeriod'],
			Campaign::AMAP_CONTRACT => '&sourceContract='.$eCampaign['sourceContract'],
			Campaign::AMAP_DISTRIBUTION => '&sourceDistribution='.$eCampaign['sourceDistribution'],
			Campaign::AMAP_POINT => '&sourcePoint='.$eCampaign['sourcePoint'],
			Campaign::ALL, Campaign::NEWSLETTER, Campaign::AMAP_MEMBER, Campaign::AMAP_LAPSED, Campaign::AMAP_SELECTION => ''
		};

	}

	/**
	 * Une structure qui a des sources de l'AMAP les voit à la place des groupes, des
	 * boutiques et des anciennetés. « Autre » réunit alors les envois soumis à la limite de la semaine,
	 * d'où ce qu'il en reste.
	 */
	public function createSelect(\structure\Structure $eStructure, \Collection $cCustomerGroup, \Collection $ccShop, \Collection $cCampaignSource, int $remaining, \amap\Producer $eProducer = new \amap\Producer()): \Panel {

		if($cCampaignSource->notEmpty()) {

			$h = \amap\CampaignUi::getFamilies($cCampaignSource);

			$h .= '<div class="util-block mb-2">';

				$h .= '<h3>'.s("Autre").'</h3>';

				$h .= '<p class="color-muted">'.(($remaining > 0) ?
					p("Encore {value} e-mail cette semaine parmi les contacts.", "Encore {value} e-mails cette semaine parmi les contacts.", $remaining) :
					s("Plus aucun e-mail cette semaine parmi les contacts.")
				).'</p>';

				$h .= '<div class="campaign-list">';
					$h .= $this->getContactButtons($eStructure);
					$h .= \amap\CampaignUi::getOthers($cCampaignSource);
				$h .= '</div>';

			$h .= '</div>';

			return new \Panel(
				id: 'panel-campaign-write',
				title: s("Programmer une campagne"),
				body: $h
			);

		}

		// Venue de l'invitation à adhérer à une AMAP, la campagne la reçoit quels que soient ses destinataires.
		$amap = $eProducer->empty() ? '' : '&amap='.$eProducer['id'];

		$h = '';

		if($cCustomerGroup->notEmpty()) {

			$h .= '<div class="util-block mb-2">';

				$h .= '<h3>'.s("À destination d'un groupe de clients").'</h3>';

				$h .= '<div class="campaign-list">';
					foreach($cCustomerGroup as $eCustomerGroup) {
						$h .= '<a href="/selling/campaign:create?structure='.$eStructure['id'].'&source='.Campaign::GROUP.'&sourceGroup='.$eCustomerGroup['id'].$amap.'" class="btn color-white btn-lg" style="background-color: '.$eCustomerGroup['color'].'">'.encode($eCustomerGroup['name']).'</a>';
					}
				$h .= '</div>';

			$h .= '</div>';

		}

		if($ccShop['selling']->notEmpty()) {

			$h .= '<div class="util-block mb-2">';

				$h .= '<h3>'.s("À destination des clients ayant déjà commandé sur une boutique en ligne").'</h3>';

				if($ccShop['selling']->notEmpty()) {

					$h .= '<div class="campaign-list">';
						foreach($ccShop['selling'] as $eShop) {
							$h .= '<a href="/selling/campaign:create?structure='.$eStructure['id'].'&source='.Campaign::SHOP.'&sourceShop='.$eShop['id'].$amap.'" class="btn btn-outline-primary btn-lg">'.encode($eShop['name']).'</a>';
						}
					$h .= '</div>';

				}

			$h .= '</div>';

		}

		$h .= '<div class="util-block mb-2">';

			$h .= '<h3>'.s("À destination des clients particuliers ayant commandé il y a ...").'</h3>';

			$h .= '<div class="campaign-list">';
				$h .= '<a href="/selling/campaign:create?structure='.$eStructure['id'].'&source='.Campaign::PERIOD.'&sourcePeriod=1'.$amap.'" class="btn btn-outline-primary btn-lg">'.s("Moins de 1 mois").'</a>';
				$h .= '<a href="/selling/campaign:create?structure='.$eStructure['id'].'&source='.Campaign::PERIOD.'&sourcePeriod=3'.$amap.'" class="btn btn-outline-primary btn-lg">'.s("Moins de 3 mois").'</a>';
				$h .= '<a href="/selling/campaign:create?structure='.$eStructure['id'].'&source='.Campaign::PERIOD.'&sourcePeriod=6'.$amap.'" class="btn btn-outline-primary btn-lg">'.s("Moins de 6 mois").'</a>';
				$h .= '<a href="/selling/campaign:create?structure='.$eStructure['id'].'&source='.Campaign::PERIOD.'&sourcePeriod=12'.$amap.'" class="btn btn-outline-primary btn-lg">'.s("Moins de 1 an").'</a>';
			$h .= '</div>';

		$h .= '</div>';

		$h .= '<div class="util-block mb-2">';

			$h .= '<h3>'.s("Autre").'</h3>';

			$h .= '<div class="campaign-list">';
				$h .= $this->getContactButtons($eStructure, $amap);
			$h .= '</div>';
		$h .= '</div>';

		return new \Panel(
			id: 'panel-campaign-write',
			title: s("Programmer une campagne"),
			body: $h
		);

	}

	/** Les envois parmi les contacts, que la structure ait une AMAP ou non. */
	private function getContactButtons(\structure\Structure $eStructure, string $amap = ''): string {

		$h = '<a href="/selling/campaign:create?structure='.$eStructure['id'].$amap.'" class="btn btn-outline-primary btn-lg">';
			$h .= s("Choisir les destinataires parmi les contacts");
		$h .= '</a>';

		$h .= '<a href="/selling/campaign:create?structure='.$eStructure['id'].'&source='.Campaign::ALL.$amap.'" class="btn btn-outline-primary btn-lg">';
			$h .= s("Envoyer à tous les contacts");
		$h .= '</a>';

		$h .= '<a href="/selling/campaign:create?structure='.$eStructure['id'].'&source='.Campaign::NEWSLETTER.$amap.'" class="btn btn-outline-primary btn-lg">';
			$h .= s("Envoyer aux contacts inscrits à la newsletter");
		$h .= '</a>';

		return $h;

	}

	public function create(Campaign $eCampaign): string {

		$eCampaign->expects(['structure', 'source']);

		$form = new \util\FormUi([
			'firstColumnSize' => 25
		]);

		$eStructure = $eCampaign['structure'];

		$isAmap = Campaign::isAmapSource($eCampaign['source']);

		// Une source de l'AMAP sans destinataire n'a rien à écrire : la phrase dit pourquoi, sans formulaire.
		// `build()` refuse de même un envoi sans destinataire, par un POST forgé.
		if(
			$isAmap and
			$eCampaign['cContact']->empty()
		) {
			return $this->getAmapSentence($eCampaign);
		}

		$h = $form->openAjax('/selling/campaign:doCreate', ['id' => 'campaign-write']);

			$h .= $form->hidden('source', $eCampaign['source']);

			switch($eCampaign['source']) {

				case Campaign::GROUP :
					$h .= $form->hidden('sourceGroup', $eCampaign['sourceGroup']);
					$h .= '<div class="util-block-info">'.s("Vous allez envoyer un e-mail à tous les clients du groupe <u>{name}</u>.", ['name' => encode($eCampaign['sourceGroup']['name'])]).'</div>';
					break;

				case Campaign::SHOP :
					$h .= $form->hidden('sourceShop', $eCampaign['sourceShop']);
					$h .= '<div class="util-block-info">';
						$h .= s("Vous allez envoyer un e-mail à tous les clients que vous avez déjà livrés sur la boutique {shop}.", ['shop' => '<a href="'.\shop\ShopUi::adminUrl($eCampaign['structure'], $eCampaign['sourceShop']).'">'.encode($eCampaign['sourceShop']['name']).'</a>']);
					$h .= '</div>';
					break;

				case Campaign::PERIOD :
					$h .= $form->hidden('sourcePeriod', $eCampaign['sourcePeriod']);
					$h .= '<div class="util-block-info">'.s("Vous allez envoyer un e-mail à tous les clients ayant été livrés il y a moins de <b>{value} mois</b>.", $eCampaign['sourcePeriod']).'</div>';
					break;

				case Campaign::ALL :
					$h .= '<div class="util-block-info">'.s("Vous allez envoyer un e-mail à tous vos contacts.").'</div>';
					break;

				case Campaign::NEWSLETTER :
					$h .= '<div class="util-block-info">'.s("Vous allez envoyer un e-mail à tous vos contacts inscrits à votre newsletter.").'</div>';
					break;

				case Campaign::AMAP_CONTRACT :
					$h .= $form->hidden('sourceContract', $eCampaign['sourceContract']);
					break;

				case Campaign::AMAP_DISTRIBUTION :
					$h .= $form->hidden('sourceDistribution', $eCampaign['sourceDistribution']);
					break;

				case Campaign::AMAP_POINT :
					$h .= $form->hidden('sourcePoint', $eCampaign['sourcePoint']);
					break;

			}

			if($isAmap) {
				$h .= $this->getAmapSentence($eCampaign);
			}

			$h .= $form->asteriskInfo();

			$h .= $form->hidden('structure', $eStructure);

			$h .= $this->getWrite($form, $eCampaign);

			$content = '<div class="util-block">';
				$content .= '<p class="color-muted">'.s("Vous pourrez modifier votre campagne jusqu'à la date d'envoi que vous avez programmée.").'</p>';
				$content .= $form->submit(s("Programmer la campagne"), ['class' => 'btn btn-primary btn-lg']);
			$content .= '</div>';

			$h .= $form->group(
				content: $content
			);

		$h .= $form->close();

		return $h;

	}

	/** À qui part une campagne d'une source de l'AMAP. */
	private function getAmapSentence(Campaign $eCampaign): string {

		$recipients = $eCampaign['cContact']->count();

		return '<div class="util-block-info">'.\amap\CampaignUi::getSentence($eCampaign, $recipients).'</div>';

	}

	public function update(Campaign $eCampaign): \Panel {

		$form = new \util\FormUi([
			'firstColumnSize' => 25
		]);

		$h = $form->hidden('id', $eCampaign);
		$h .= $this->getWrite($form, $eCampaign);

		return new \Panel(
			id: 'panel-campaign-update',
			title: s("Modifier une campagne"),
			dialogOpen: $form->openAjax('/selling/campaign:doUpdate', ['class' => 'panel-dialog', 'id' => 'campaign-write']),
			dialogClose: $form->close(),
			body: $h,
			footer: $form->submit(s("Enregistrer"), ['class' => 'btn btn-primary btn-lg']),
		);

	}

	protected function getWrite(\util\FormUi $form, Campaign $eCampaign): string {

		$h = $form->dynamicGroup($eCampaign, 'scheduledAt');
		$h .= $this->getEmailFields($form, $eCampaign);
		$h .= $this->getAttachmentField($form, $eCampaign['structure'], $eCampaign['attachment']);

		$label = self::p('to')->label.'  '.\main\DesignUi::getCounter($eCampaign['cContact']->count(), attributes: ['id' => 'campaign-contacts']);

		if($eCampaign->isLimited()) {

			$remaining = $eCampaign['limit'] - $eCampaign['alreadyScheduled'];

			$label .= '<b> / <span id="campaign-limit">'.$remaining.'</span></b>';
			$label .= '<div id="campaign-limit-alert">'.$this->getAlert($eCampaign['scheduledAt'], $remaining, $eCampaign['limit']).'</div>';

		} else {
			$label .= \util\FormUi::info(s("Ces e-mails ne comptent pas dans la limite d'envoi de la semaine."));
		}

		if(
			$eCampaign->exists() and
			count($eCampaign['to']) !== $eCampaign['cContact']->count()
		) {
			$label .= \util\FormUi::info(s("Les contacts pour qui vous avez désactivé l'envoi des e-mails ainsi que ceux qui ont refusé vos communications ont été retirés de la liste."));
		}

		$h .= $form->group(
			$label,
			$form->dynamicField($eCampaign, 'to'),
			['data-wrapper' => 'to']
		);

		return $h;

	}

	/**
	 * Le fichier se téléverse dès qu'il est choisi (`SellingCampaign.uploadAttachment()`), et le
	 * formulaire de la campagne n'en poste que l'id. La croix vide l'id sans rien poster : la pièce
	 * qu'aucune campagne ne cite part au nettoyage.
	 */
	public function getAttachmentField(\util\FormUi $form, \structure\Structure $eStructure, \mail\Attachment $eAttachment): string {

		// `group()` fait désigner à son libellé le dernier champ écrit : le champ caché passe avant celui du fichier
		$hidden = $form->hidden('attachment', $eAttachment);

		$add = '<div class="'.($eAttachment->empty() ? '' : 'hide').'" data-attachment="add">';
			$add .= $form->fileButton('attachmentFile', \Asset::icon('paperclip').' '.s("Ajouter un fichier"), [
				'accept' => implode(',', SellingSetting::CAMPAIGN_ATTACHMENT_TYPES),
				'data-url' => '/selling/campaign:doUploadAttachment',
				'data-structure' => $eStructure['id'],
				'data-size-max' => SellingSetting::CAMPAIGN_ATTACHMENT_SIZE * 1024 * 1024,
				'data-size-error' => self::getAttachmentTooBig('{name}', '{size}'),
				'onchange' => 'SellingCampaign.uploadAttachment(this)',
			]);
			$add .= \util\FormUi::info(s("PDF, JPEG ou PNG, {max} Mo au plus.", ['max' => SellingSetting::CAMPAIGN_ATTACHMENT_SIZE]));
		$add .= '</div>';

		if($eAttachment->notEmpty()) {
			$add .= '<div class="flex-buttons" data-attachment="chosen">';
				$add .= '<span>'.\Asset::icon('paperclip').' <b>'.encode($eAttachment['name']).'</b> <span class="color-muted">'.\util\TextUi::size($eAttachment['size']).'</span></span>';
				$add .= '<a class="btn btn-only-icon btn-outline-danger" onclick="SellingCampaign.removeAttachment(this)">'.\Asset::icon('x-lg').'</a>';
			$add .= '</div>';
		}

		$h = '<div id="campaign-attachment">';
			$h .= $hidden;
			$h .= $form->group(
				self::p('attachment')->label,
				$add,
				['data-wrapper' => 'attachment']
			);
		$h .= '</div>';

		return $h;

	}

	/**
	 * Le refus d'un fichier trop lourd, que le navigateur reprend avant l'envoi avec `{name}` et
	 * `{size}` à remplacer : le même message, au même endroit, qu'il vienne de lui ou du serveur.
	 */
	public static function getAttachmentTooBig(string $name, int|string $size): string {

		return s("Le fichier {name} pèse {size}, au-delà des {max} Mo acceptés.", [
			'name' => encode($name),
			'size' => \util\TextUi::size($size),
			'max' => SellingSetting::CAMPAIGN_ATTACHMENT_SIZE
		]);

	}

	public function getAlert(string $date, int $remaining, int $limit): string {
		return \util\FormUi::info(s("Il vous reste {remaining} / {limit} mails à envoyer sur la semaine du {date}.", ['remaining' => $remaining, 'limit' => $limit, 'date' => \util\DateUi::numeric($date, \util\DateUi::DATE)]));
	}

	public function getEmailFields(\util\FormUi $form, Campaign $eCampaign): string {

		$h = '<div id="campaign-write-email">';

			$h .= $form->dynamicGroup($eCampaign, 'subject');

			$content = '<div class="util-block mb-0" style="max-width: '.\mail\MailSetting::MAX_WIDTH.'px">'.$form->dynamicField($eCampaign, 'content', function(\PropertyDescriber $d) use($eCampaign) {
				$d->options = ['draftIn' => $eCampaign['structure']] + ($d->options ?? []);
			}).'</div>';

			if(
				$eCampaign->exists() === FALSE and
				$eCampaign['cCampaignLast']->notEmpty()
			) {

				$action = '<a data-dropdown="bottom-end" class="dropdown-toggle">'.s("Utiliser titre et contenu d'une ancienne campagne").'</a>';
				$action .= '<div class="dropdown-list">';

					foreach($eCampaign['cCampaignLast'] as $eCampaignLast) {
						$action .= '<a data-ajax="/selling/campaign:getEmailFields?id='.$eCampaignLast['id'].'" data-ajax-method="get" class="dropdown-item" '.attr('data-subject', $eCampaignLast['subject']).' '.attr('data-content', $form->editor('content', $eCampaignLast['content'])).'>'.encode($eCampaignLast['subject']).'<br/><small>'.\util\DateUi::numeric($eCampaignLast['scheduledAt'], \util\DateUi::DATE_HOUR_MINUTE).'</small></a>';
					}

				$action .= '</div>';

				$content .= \util\FormUi::getFieldAction($action);

			}


			$h .= $form->group(
				self::p('content')->label.\structure\StructureUi::getEmailInfo($eCampaign['structure']),
				$content
			);

		$h .= '</div>';

		return $h;

	}

	/** L'état d'une campagne, à côté de son titre. */
	public static function getStatusBadge(Campaign $eCampaign): string {

		return match($eCampaign['status']) {
			Campaign::CONFIRMED => '<span class="badge badge-info">'.s("Programmée").'</span>',
			Campaign::SENT => '<span class="badge badge-success">'.s("Envoyée").'</span>',
		};

	}

	public function get(Campaign $e, \Collection $cEmail): string {

		$h = \main\DesignUi::getLayoutAside(
			$this->getRecord($e),
			'<div class="util-record-actions util-discs">'.$this->getDiscs($e).'</div>',
			'md',
			attributes: ['class' => 'mb-2']
		);

		if($e['status'] === Campaign::SENT) {
			$h .= $this->getFigures($e);
		}

		$h .= '<br/>';

		$h .= '<h2>'.s("Destinataires").'</h2>';

		if($cEmail->notEmpty()) {
			$h .= $this->getEmails($e, $cEmail);
		} else {

			$withheld = $this->getWithheldRows($e, 1);

			if($withheld !== '') {
				$h .= '<table class="util-table-stack util-list-cards mb-1"><tbody>'.$withheld.'</tbody></table>';
			}

			// Une campagne dont chaque adresse a été écartée n'a pas d'autre destinataire à montrer que ceux de ses groupes
			if(count($e['consent']) + count($e['limited']) !== $e['scheduled']) {

				if($e['status'] === Campaign::SENT) {
					$h .= \main\DesignUi::getCallout('info', s("Les informations détaillées sur les destinataires ne sont conservées que 12 mois."));
				}

				$h .= '<code>';
					$h .= encode(implode(', ', $e['to']));
				$h .= '</code>';

			}

		}

		$h .= '<br/>';

		$h .= '<h2>'.s("Contenu").'</h2>';

		$h .= '<div class="util-block" style="max-width: '.\mail\MailSetting::MAX_WIDTH.'px">'.new \editor\ReadorFormatterUi()->getFromXml($e['content'], ['isEmail' => TRUE]).'</div>';

		return $h;

	}

	protected function getRecord(Campaign $e): string {

		$items = \main\DesignUi::getRecordItem(s("Titre de l'e&#8209;mail"), '<span class="util-record-lead">'.encode($e['subject']).'</span>');
		$items .= \main\DesignUi::getRecordItem(s("Date d'envoi"), \util\DateUi::numeric($e['scheduledAt'], \util\DateUi::DATE_HOUR_MINUTE));
		$items .= \main\DesignUi::getRecordItem(s("Destinataires"), \util\TextUi::number($e['scheduled']));

		if($e['attachmentName'] !== NULL) {

			$attachment = \Asset::icon('paperclip').' '.encode($e['attachmentName']);

			// Le fichier est supprimé une fois la campagne envoyée
			if(
				$e['status'] === Campaign::CONFIRMED and
				$e['attachment']->notEmpty()
			) {
				$attachment = '<a href="/selling/campaign:downloadAttachment?id='.$e['id'].'" data-ajax-navigation="never">'.$attachment.'</a> <span class="color-muted">'.\util\TextUi::size($e['attachment']['size']).'</span>';
			}

			$items .= \main\DesignUi::getRecordItem(self::p('attachment')->label, $attachment);

		}

		return \main\DesignUi::getRecord('<ul class="util-record-list">'.$items.'</ul>', fit: 'wide');

	}

	/** Les gestes de la fiche, ceux que la liste des campagnes range dans son menu (`getMenu()`). */
	protected function getDiscs(Campaign $e): string {

		$h = '';

		if($e->acceptUpdate()) {
			$h .= \main\DesignUi::getDiscLink(s("Modifier la campagne"), 'pencil', ['href' => '/selling/campaign:update?id='.$e['id']]);
			$h .= \main\DesignUi::getDiscLink(s("Envoyer un e-mail de test"), 'envelope', $this->getTestAttributes($e));
		}

		$h .= \main\DesignUi::getDiscLink(s("Dupliquer la campagne"), 'copy', ['href' => self::urlCreate($e).'&copy='.$e['id']]);

		if($e->acceptDelete()) {
			$h .= \main\DesignUi::getDiscLink(s("Supprimer la campagne"), 'trash', $this->getDeleteAttributes($e));
		}

		return $h;

	}

	protected function getFigures(Campaign $e): string {

		$figures = [
			\main\DesignUi::getFigure(\util\TextUi::number($e['sent']), s("Envoyés"), labelTop: TRUE),
			\main\DesignUi::getFigure(\util\TextUi::number($e['delivered']), s("Reçus"), labelTop: TRUE),
			\main\DesignUi::getFigure(\util\TextUi::number($e['opened']), s("Ouverts"), labelTop: TRUE),
			\main\DesignUi::getFigure(\util\TextUi::number($e['failed']), s("Bloqués"), labelTop: TRUE),
		];

		if($e['spam'] > 0) {
			$figures[] = \main\DesignUi::getFigure(\util\TextUi::number($e['spam']), s("Signalés comme indésirables"), labelTop: TRUE);
		}

		return \main\DesignUi::getFigures($figures);

	}

	/** Un rang par adresse : celles à qui la campagne n'est pas partie, puis ce qu'il est advenu de chaque e-mail. */
	protected function getEmails(Campaign $e, \Collection $cEmail): string {

		$withheld = $this->getWithheldRows($e, 3);

		$h = '<table class="util-table-stack util-list-cards">';
			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th>'.s("E-mail").'</th>';
					$h .= '<th>'.s("État").'</th>';
					$h .= '<th>'.s("Commentaire").'</th>';
				$h .= '</tr>';
			$h .= '</thead>';

			$h .= '<tbody>';

				$h .= $withheld;

				// Seul dans son tableau, le groupe des e-mails n'a pas de titre
				if($withheld !== '') {
					$h .= $this->getEmailGroup(s("E-mails"), $cEmail->count(), 3);
				}

				foreach($cEmail as $eEmail) {

					// Un e-mail signalé indésirable a été remis : il se lit comme un e-mail reçu ou ouvert, son signalement en commentaire
					$status = $eEmail['status'];
					if($status === \mail\Email::ERROR_SPAM) {
						$status = ($eEmail['openedAt'] !== NULL) ? \mail\Email::OPENED : \mail\Email::DELIVERED;
					}

					$h .= '<tr>';
						$h .= '<td class="util-list-subject">'.encode($eEmail['to']).'</td>';
						$h .= '<td class="td-min-content util-table-stack-action util-table-stack-action-text">';

							$h .= '<span class="util-table-stack-table-only">'.self::getIcon($status).' </span>';

							$h .= match($status) {
								\mail\Email::WAITING, \mail\Email::SENDING => s("En attente"),
								\mail\Email::SENT => s("Envoyé"),
								\mail\Email::DELIVERED => s("Reçu"),
								\mail\Email::OPENED => s("Ouvert"),
								\mail\Email::ERROR_PROVIDER, \mail\Email::ERROR_BOUNCE, \mail\Email::ERROR_INVALID, \mail\Email::ERROR_BLOCKED => '<b>'.s("Bloqué").'</b>'
							};

						$h .= '</td>';
						$h .= '<td class="util-table-stack-muted">';
							if($status === \mail\Email::OPENED) {
								$h .= $this->getOpenedAt($eEmail['openedAt']);
							}
							if($eEmail->isBlocked() or $eEmail['status'] === \mail\Email::ERROR_SPAM) {
								$h .= '<div class="color-danger-on-light">'.new \mail\EmailUi()->getErrorDetail($eEmail).'</div>';
							}
						$h .= '</td>';
					$h .= '</tr>';

				}

			$h .= '</tbody>';
		$h .= '</table>';

		return $h;

	}

	/** Les adresses à qui la campagne n'est pas partie, groupées par raison. */
	protected function getWithheldRows(Campaign $e, int $columns): string {

		$h = '';

		foreach([
			[s("Refus de consentement ou envoi d'e-mail désactivé"), $e['consent']],
			[s("Limite d'envoi hebdomadaire dépassée"), $e['limited']],
		] as [$label, $emails]) {

			if($emails) {

				$h .= $this->getEmailGroup(\Asset::icon('exclamation-triangle').' '.$label, count($emails), $columns);

				foreach($emails as $email) {
					$h .= '<tr><td class="util-list-subject" colspan="'.$columns.'">'.encode($email).'</td></tr>';
				}

			}

		}

		return $h;

	}

	protected function getEmailGroup(string $label, int $count, int $columns): string {
		return '<tr class="tr-title"><td class="color-muted" colspan="'.$columns.'">'.$label.' '.\main\DesignUi::getCounter($count).'</td></tr>';
	}

	/** Le jour où un e-mail a été ouvert. Au téléphone, l'état dit déjà « Ouvert » et l'année en cours va de soi. */
	protected function getOpenedAt(string $openedAt): string {

		$date = \util\DateUi::numeric($openedAt, \util\DateUi::DATE);
		$day = \util\DateUi::numeric($openedAt, \util\DateUi::DAY_MONTH);

		if((int)substr($openedAt, 0, 4) === \Clock::year() and str_starts_with($date, $day)) {
			$date = $day.'<span class="util-table-stack-table-only">'.substr($date, strlen($day)).'</span>';
		}

		return s("<wide>Ouvert le</wide> {date}", ['wide' => '<span class="util-table-stack-table-only">', 'date' => $date]);

	}

	public static function getIcon(string $status): string {

		return match($status) {
			\mail\Email::SENT => \Asset::icon('arrow-up-circle'),
			\mail\Email::DELIVERED => \Asset::icon('arrow-down-circle'),
			\mail\Email::OPENED => \Asset::icon('envelope-open'),
			\mail\Email::ERROR_BLOCKED, \mail\Email::ERROR_BOUNCE, \mail\Email::ERROR_SPAM, \mail\Email::ERROR_INVALID, \mail\Email::ERROR_PROVIDER => \Asset::icon('exclamation-circle'),
			default => ''
		};

	}

	public function getList(\structure\Structure $eStructure, \Collection $cCampaign, int $nCampaign, int $page, array $scheduledByWeek, int $campaignLimit, int $contactLimit, array $limitOffers) {

		// Et non une page vide, que rend aussi une adresse au-delà de la dernière
		if($nCampaign === 0) {
			return $this->getEmpty($eStructure);
		}

		$h = $this->getLimits($eStructure, $scheduledByWeek, $campaignLimit, $contactLimit, $limitOffers);

		$h .= '<div class="util-table util-table-even util-table-stack campaign-table">';

			$h .= '<div class="util-table-head util-table-groups">';
				$h .= '<div></div>';
				$h .= '<div></div>';
				$h .= '<div class="campaign-table-stats util-table-veil">'.s("Statistiques *").'</div>';
				$h .= '<div></div>';
			$h .= '</div>';

			$h .= '<div class="util-table-head">';
				$h .= '<div>'.s("Date d'envoi").'</div>';
				$h .= '<div>'.s("Titre").'</div>';
				foreach([
					\mail\Email::SENT => s("Envoyés"),
					\mail\Email::DELIVERED => s("Reçus"),
					\mail\Email::OPENED => s("Ouverts"),
					\mail\Email::ERROR_BLOCKED => s("Bloqués"),
				] as $status => $label) {
					$h .= '<div class="text-center util-table-veil"><div class="campaign-table-icon font-xl">'.self::getIcon($status).'</div>'.$label.'</div>';
				}
				$h .= '<div></div>';
			$h .= '</div>';

			foreach($cCampaign as $eCampaign) {

				$h .= '<div class="util-table-row">';

					$h .= '<div>';
						$h .= '<a href="/selling/campaign:get?id='.$eCampaign['id'].'" class="btn btn-outline-primary">'.\util\DateUi::numeric($eCampaign['scheduledAt'], \util\DateUi::DATE_HOUR_MINUTE).'</a>';
					$h .= '</div>';

					$h .= '<div>';
						$h .= encode($eCampaign['subject']);

						if($eCampaign['attachmentName'] !== NULL) {
							$h .= ' <span class="badge badge-primary">'.\Asset::icon('paperclip').'</span>';
						}

						$h .= '<div class="util-annotation">';

							switch($eCampaign['source']) {

								case Campaign::SHOP :
									$h .= match($eCampaign['origin']) {
										Campaign::MANUAL => s("Pour les clients de {value}", \shop\ShopUi::link($eCampaign['sourceShop'])),
										Campaign::SHOP_OPEN => s("Ouverture des ventes envoyée chaque semaine aux clients de {value}", \shop\ShopUi::link($eCampaign['sourceShop']))
									};
									break;

								// Un groupe supprimé laisse ses campagnes sans groupe (`CampaignLib::detachGroup()`)
								case Campaign::GROUP :
									if($eCampaign['sourceGroup']->empty()) {
										$h .= s("Pour un groupe de clients supprimé");
									} else {
										$h .= s("Pour le groupe de clients {value}", '<span class="badge" style="'.\util\ColorUi::getBadgeStyle($eCampaign['sourceGroup']['color']).'">'.encode($eCampaign['sourceGroup']['name']).'</span>');
									}
									break;

								case Campaign::PERIOD :
									$h .= s("Pour les clients livrés il y a moins de {value} mois", $eCampaign['sourcePeriod']);
									break;

								case Campaign::ALL :
									$h .= s("Pour tous les contacts");
									break;

								case Campaign::NEWSLETTER :
									$h .= s("Newsletter");
									break;

								case Campaign::AMAP_MEMBER :
								case Campaign::AMAP_CONTRACT :
								case Campaign::AMAP_DISTRIBUTION :
								case Campaign::AMAP_LAPSED :
								case Campaign::AMAP_POINT :
								case Campaign::AMAP_SELECTION :
									$h .= \amap\CampaignUi::getAnnotation($eCampaign);
									break;

							}

						$h .= '</div>';

						if($eCampaign['limited']) {
							$h .= '<div class="util-annotation color-danger">'.\Asset::icon('exclamation-triangle').' '.p("Limite hebdomadaire dépassée pour {value} contact", "Limite hebdomadaire dépassée pour {value} contacts", count($eCampaign['limited'])).'</div>';
						}
						if($eCampaign['spam'] > 0) {
							$h .= '<div class="util-annotation">'.\Asset::icon('flag').' '.p("{value} e-mail signalé comme indésirable", "{value} e-mails signalés comme indésirables", $eCampaign['spam']).'</div>';
						}

					$h .= '</div>';

					$recipients = '<span class="font-xl">'.$eCampaign['recipients'].'</span>';

					switch($eCampaign['status']) {

						case Campaign::CONFIRMED :
							$h .= '<div class="campaign-item-stat util-table-veil" data-label="'.s("Envoyés").'">';
								$h .= $recipients;
							$h .= '</div>';
							$h .= '<div class="campaign-table-scheduled text-center util-table-veil color-todo">';
								$h .= \Asset::icon('alarm').' '.s("Envoi programmé le {date}", ['date' => \util\DateUi::numeric($eCampaign['scheduledAt'], \util\DateUi::DATE_HOUR_MINUTE)]);
							$h .= '</div>';
							break;

						case Campaign::SENT :
							$h .= '<div class="campaign-item-stat util-table-veil" data-label="'.s("Envoyés").'">';
								$h .= $recipients;
							$h .= '</div>';

							$h .= '<div class="campaign-item-stat util-table-veil" data-label="'.s("Reçus").'">';
								if($eCampaign['recipients'] > 0) {
									$h .= '<span>'.$eCampaign['delivered'].'</span>';
									$h .= '<div class="campaign-item-stat-percent">'.\util\TextUi::pc($eCampaign['delivered'] / $eCampaign['recipients'] * 100).'</div>';
								}
							$h .= '</div>';

							$h .= '<div class="campaign-item-stat util-table-veil" data-label="'.s("Ouverts").'">';
								if($eCampaign['delivered'] > 0) {
									$h .= '<span>'.$eCampaign['opened'].'</span>';
									$h .= '<div class="campaign-item-stat-percent">'.\util\TextUi::pc($eCampaign['opened'] / $eCampaign['delivered'] * 100).'</div>';
								}
							$h .= '</div>';

							$h .= '<div class="campaign-item-stat util-table-veil" data-label="'.s("Bloqués").'">';
								if($eCampaign['scheduled'] > 0) {
									$blocked = $eCampaign['failed'];
									$h .= '<span '.($blocked > 0 ? 'class="color-danger"' : '').'>'.$blocked.'</span>';
									$h .= '<div class="campaign-item-stat-percent">'.\util\TextUi::pc($blocked / $eCampaign['scheduled'] * 100).'</div>';
								}
							$h .= '</div>';
							break;

					}

					$h .= '<div class="util-table-stack-action">';
						$h .= $this->getMenu($eCampaign);
					$h .= '</div>';

				$h .= '</div>';

			}

		$h .= '</div>';

		if($nCampaign !== NULL and $page !== NULL) {
			$h .= \util\TextUi::pagination($page, $nCampaign / 100);
		}

		$h .= \main\DesignUi::getCallout('info', s("* Les statistiques d'e-mails reçus, lus et bloqués sont des estimations qui ne sont pas fiables à 100 %."));

		return $h;

	}

	/** Ce qu'est une campagne, pour une structure qui n'en a aucune, et le geste qui crée la première. */
	private function getEmpty(\structure\Structure $eStructure): string {

		$h = '<p>'.($eStructure->isAmap() ?
			s("Envoyez un e-mail groupé à une partie de vos contacts, aux adhérents d'un contrat pour les prévenir d'un changement à la prochaine distribution par exemple.") :
			s("Envoyez un e-mail groupé à une partie de vos contacts, aux clients d'une boutique pour annoncer la prochaine vente par exemple.")
		).'</p>';
		$h .= '<p>'.s("Les contacts pour qui vous avez désactivé l'envoi et ceux qui ont refusé vos communications n'en reçoivent pas.").'</p>';
		$h .= '<p>'.s("Un envoi non sollicité, ou un désabonnement refusé, engage votre responsabilité et vous expose à un bannissement à vie de {siteName}.").'</p>';

		return \main\DesignUi::getStartPoster(
			title: s("Les campagnes d'e-mailing"),
			word: s("campagnes d'e-mailing"),
			content: $h,
			buttons: new Campaign(['structure' => $eStructure])->canCreate()
				? '<a href="/selling/campaign:createSelect?id='.$eStructure['id'].'" class="btn btn-xl btn-primary">'.\Asset::icon('plus-circle').' '.s("Nouvelle campagne").'</a>'
				: '',
			friend: 'panneau'
		);

	}

	/**
	 * Les limites de la semaine et de la suivante, chacune face à son plafond, puis les offres qui le relèvent
	 * (`CampaignLib::getLimitOffers()`). Les deux semaines restent affichées sans envoi programmé : « 0 / 50 » dit la
	 * limite, là où un compteur absent la tairait. Une offre que la structure ne tient pas recule derrière les semaines,
	 * et ne mène à la page des offres que pour qui peut souscrire.
	 *
	 * @param array<string, array{campaign: int, contact: int}> $limitOffers
	 */
	public function getLimits(\structure\Structure $eStructure, array $scheduledByWeek, int $campaignLimit, int $contactLimit, array $limitOffers): string {

		$figures = [];

		foreach($scheduledByWeek as $week => $scheduled) {

			$figures[] = \main\DesignUi::getFigureLimit(
				$scheduled,
				$campaignLimit,
				match($week) {
					0 => s("Cette semaine"),
					1 => s("Semaine prochaine")
				},
				s("Limite atteinte"),
				annotation: p("{value} envoi par contact", "{value} envois par contact", $contactLimit),
				labelTop: TRUE
			);

		}

		foreach($limitOffers as $software => $limits) {

			$offer = first(\structure\StructureUi::getObserverEntries('getOfferUrlEntries', $eStructure, $software));

			$figures[] = \main\DesignUi::getFigure(
				value: \util\TextUi::number($limits['campaign']),
				label: $offer['inline'],
				url: $eStructure->canManage() ? $offer['url'] : NULL,
				tone: 'muted',
				annotation: p("{value} envoi par contact", "{value} envois par contact", $limits['contact']),
				labelTop: TRUE
			);

		}

		$h = '<h4>'.s("Les campagnes sont soumises aux limites hebdomadaires suivantes :").'</h4>';
		$h .= \main\DesignUi::getFigures($figures, 'mb-2');

		return $h;

	}

	public function getMenu(Campaign $eCampaign): string {

		$items = '';

		if($eCampaign->acceptUpdate()) {
			$items .= '<a href="/selling/campaign:update?id='.$eCampaign['id'].'" class="dropdown-item">'.s("Modifier la campagne").'</a> ';
			$items .= '<a '.attrs($this->getTestAttributes($eCampaign)).' class="dropdown-item">'.s("Envoyer un e-mail de test").'</a> ';
		}

		$items .= '<a href="'.self::urlCreate($eCampaign).'&copy='.$eCampaign['id'].'" class="dropdown-item">'.s("Nouvelle campagne à partir de celle-ci").'</a>';

		if($eCampaign->acceptDelete()) {
			$items .= '<div class="dropdown-divider"></div>';
			$items .= '<a '.attrs($this->getDeleteAttributes($eCampaign)).' class="dropdown-item">'.s("Supprimer la campagne").'</a>';
		}

		$title = s("Campagne du {date}", ['date' => \util\DateUi::textual($eCampaign['scheduledAt'], \util\DateUi::DATE_HOUR_MINUTE)]);

		return \main\DesignUi::getGear($items, $title);

	}

	protected function getTestAttributes(Campaign $eCampaign): array {

		return [
			'data-ajax' => '/selling/campaign:doTest',
			'post-id' => $eCampaign['id'],
			'data-confirm' => s("Envoyer un e-mail de test de cette campagne à l'adresse de votre compte ?")
		];

	}

	protected function getDeleteAttributes(Campaign $eCampaign): array {

		return [
			'data-ajax' => '/selling/campaign:doDelete',
			'post-id' => $eCampaign['id'],
			'data-confirm' => s("Supprimer cette campagne ? Ses e-mails ne seront pas envoyés.")
		];

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Campaign::model()->describer($property, [
			'scheduledAt' => s("Programmer l'envoi de l'e-mail"),
			'subject' => s("Titre de l'e-mail"),
			'content' => s("Contenu de l'e-mail"),
			'attachment' => s("Pièce jointe"),
			'to' => s("Destinataires"),
		]);

		switch($property) {

			case 'scheduledAt' :
				$d->prepend = s("Envoyer le");
				$d->after = fn(\util\FormUi $form, Campaign $e) => ($e->getMinScheduledAt() > \Clock::datetime()) ? \util\FormUi::info(s("Au plus tôt le {date}", ['date' => \util\DateUi::numeric($e->getMinScheduledAt(), \util\DateUi::DATE_HOUR_MINUTE)])) : '';
				// Ce qui reste dans la semaine ne se relit que pour une campagne qui y est soumise : l'autre
				// n'affiche pas la limite que la réponse viendrait remplacer.
				$d->attributes = function(\util\FormUi $form, Campaign $e) {
					return $e->isLimited() ? [
						'oninput' => 'SellingCampaign.changeScheduledAt('.$e['structure']['id'].', '.($e->exists() ? $e['id'] : 'null').', this.value)'
					] : [];
				};
				break;

			case 'subject' :
				$d->attributes = ['data-limit' => Campaign::model()->getPropertyRange('subject')[1]];
				break;

			case 'content' :
				$d->before = fn(\util\FormUi $form, Campaign $e) => \main\MailStructureUi::getBanner($e['structure']);
				$d->after = fn(\util\FormUi $form, Campaign $e) => '<br/>'.\main\MailStructureUi::getFooter($e['structure']).\mail\ContactUi::unsubscribe($e['structure']);
				$d->placeholder = s("Tapez votre texte ici...");
				$d->options = [
					'acceptFigure' => TRUE,
					'figureOnlyImage' => TRUE
				];
				break;

			case 'to' :
				$d->autocompleteDefault = fn(Campaign $e) => $e['cContact'] ?? new \Collection();
				$d->autocompleteDispatch = '#campaign-write';
				$d->autocompleteBody = function(\util\FormUi $form, Campaign $e) {
					$e->expects(['structure']);
					return [
						'structure' => $e['structure']['id'],
						'new' => TRUE
					];
				};
				new \mail\ContactUi()->query($d, TRUE);
				$d->wrapper = 'to';
				break;


		}

		return $d;

	}

}
?>
