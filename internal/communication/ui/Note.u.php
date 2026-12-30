<?php
namespace communication;

/**
 * Les notes de l'équipe Ouvretaferme, côté administration : la rédaction (R4, N19 à N24) et la liste
 * des envois (R3-B, une carte par envoi).
 *
 * Sans suffixe Ai : le cadriciel cherche le describer d'une entité dans `<Entité>Ui::p()`.
 */
class NoteUi {

	public function __construct() {

		\Asset::css('communication', 'note.css');
		\Asset::js('communication', 'note.js');

	}

	public function getList(\Collection $cNote): string {

		$h = \main\DesignUi::getPageHeader(
			s("Notifications"),
			create: \main\DesignUi::getCreateButton('/communication/admin/note:create', '<span>'.s("Rédiger <more>une notification</more>", ['more' => '<span class="hide-sm-down">']).'</span>')
		);

		if($cNote->empty()) {

			$h .= '<div class="util-block util-block-empty">';
				$h .= '<h3>'.s("Aucune notification envoyée").'</h3>';
				$h .= '<p>'.s("Une notification rédigée ici part chez les administrateurs des structures que vous choisissez.").'</p>';
			$h .= '</div>';

		} else {

			foreach($cNote as $eNote) {
				$h .= $this->getCard($eNote);
			}

		}

		return $h;

	}

	private function getCard(Note $eNote): string {

		$isOver = $eNote->isOver();

		$h = '<div class="util-deck mb-1 '.($isOver ? 'util-deck-accent-success' : 'util-deck-accent-info').'">';
			$h .= '<div class="communication-note-body">';
				$h .= '<div>';
					$h .= '<div class="util-deck-title">'.encode($eNote['title']).'</div>';
					$h .= '<div class="util-annotation">'.\util\DateUi::numeric($eNote['createdAt'], \util\DateUi::DATE).'</div>';
					$h .= '<div class="communication-note-content">'.new \editor\EditorUi()->value($eNote['content']).'</div>';
				$h .= '</div>';
				$h .= $this->getAudience($eNote);
			$h .= '</div>';
			$h .= '<div class="util-deck-band util-deck-band-state">';
				$h .= '<span class="communication-note-target">'.$this->getTarget($eNote).'</span>';
				$until = \util\DateUi::numeric($eNote['until'], \util\DateUi::DATE);
				$h .= '<span>'.($isOver ? \Asset::icon('check-lg').' '.s("Terminée le {value}", $until) : s("Visible jusqu'au {value}", $until)).'</span>';
			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * Combien d'administrateurs ont vu puis lu la note, chacun rapporté à tous ceux qui l'ont reçue.
	 */
	private function getAudience(Note $eNote): string {

		$rows = '';

		// Une note sans bouton est lue dès qu'elle est vue : ses deux nombres sont égaux
		if($eNote['buttonLabel'] !== NULL and $eNote['views'] !== NULL) {
			$rows .= \main\DesignUi::getShareRow(s("Vue"), \util\TextUi::number($eNote['views']), parts: [[$eNote['views'], 'secondary']], total: $eNote['users']);
		}

		if($eNote['reads'] !== NULL) {
			$rows .= \main\DesignUi::getShareRow(s("Lue"), \util\TextUi::number($eNote['reads']), parts: [[$eNote['reads'], 'secondary']], total: $eNote['users']);
		}

		return ($rows === '') ? '' : \main\DesignUi::getShare($rows, inline: TRUE, thin: TRUE, class: 'mb-0');

	}

	private function getTarget(Note $eNote): string {

		$users = p("{value} administrateur", "{value} administrateurs", $eNote['users'], ['value' => \util\TextUi::number($eNote['users'])]);
		$structures = p("de {value} structure", "de {value} structures", $eNote['structures'], ['value' => \util\TextUi::number($eNote['structures'])]);

		return $users.' '.$structures.' · '.$this->getCriteria($eNote);

	}

	/**
	 * Les critères de l'envoi en une ligne : les types cochés, puis les fonctionnalités, qu'une
	 * structure devait toutes utiliser (D10-A).
	 */
	private function getCriteria(Note $eNote): string {

		$labelsType = self::p('structureTypes')->values;
		$labelsFeature = self::p('features')->values;

		$h = implode(', ', array_map(fn(string $structureType) => $labelsType[$structureType], $eNote['structureTypes']));

		if($eNote['features'] !== []) {
			$h .= ' · '.s("utilise {features}", ['features' => $this->enumerate(array_map(fn(string $feature) => $labelsFeature[$feature], $eNote['features']))]);
		}

		return $h;

	}

	private function enumerate(array $labels): string {

		$last = array_pop($labels);

		if($labels === []) {
			return $last;
		}

		return s("{list} et {last}", ['list' => implode(', ', $labels), 'last' => $last]);

	}

	/**
	 * Le formulaire de rédaction, à qui puis le message (N19 à N24), et à côté ce qui partira : les destinataires
	 * comptés et l'aperçu tel qu'ils le liront. Les deux se recalculent à la saisie (`CommunicationNote`), « Envoyer »
	 * ouvre la confirmation chiffrée.
	 */
	public function create(Note $eNote, \notification\Notification $eNotificationPreview, array $recipients): string {

		$form = new \util\FormUi(['columns' => 1]);

		$h = \main\DesignUi::getPageHeader(s("Rédiger une notification"), back: '/communication/admin/note');

		$h .= $form->openAjax('/communication/admin/note:send', [
			'id' => 'communication-note-create',
			'data-preview' => '/communication/admin/note:preview',
			'onrender' => 'CommunicationNote.init(this)'
		]);

			$target = $form->dynamicGroup($eNote, 'structureTypes*');
			$target .= $form->dynamicGroup($eNote, 'features');

			$message = $form->dynamicGroups($eNote, ['title*', 'content*', 'buttonLabel', 'buttonPath'], [
				// Une seule page de rédaction : son brouillon n'a pas d'autre conteneur
				'content*' => function(\PropertyDescriber $d) {
					$d->options = ['draft' => 'communication-Note-content'] + ($d->options ?? []);
				}
			]);

			$sending = $this->getRecipients($recipients);
			$sending .= '<div class="util-stack">';
				$sending .= '<div id="communication-note-preview">'.$this->getPreview($eNotificationPreview).'</div>';
				$sending .= '<div>'.$form->submit(s("Envoyer")).'</div>';
			$sending .= '</div>';

			// L'aperçu est une notification, dont l'heure tient à côté du titre : il lui faut plus que la colonne de côté du socle
			$h .= \main\DesignUi::getLayoutAside(
				\main\AdminUi::getBlock($target, s("À qui")).\main\AdminUi::getBlock($message, s("Le message")),
				\main\AdminUi::getBlock($sending, s("Ce qui partira")),
				NULL,
				attributes: ['style' => '--aside-width: 24rem']
			);

		$h .= $form->close();

		return $h;

	}

	/**
	 * Les administrateurs sont comptés une fois, même s'ils administrent plusieurs structures : c'est
	 * le nombre de personnes qui liront la note (N21).
	 */
	public function getRecipients(array $recipients): string {

		return \main\DesignUi::getFigures([
			\main\DesignUi::getFigure(\util\TextUi::number($recipients['structures']), p("Structure", "Structures", $recipients['structures'])),
			\main\DesignUi::getFigure(\util\TextUi::number($recipients['users']), p("Administrateur", "Administrateurs", $recipients['users'])),
		], id: 'communication-note-recipients');

	}

	public function getPreview(\notification\Notification $eNotification): string {
		return new \notification\NotificationUi()->getCommonPreview($eNotification);
	}

	/**
	 * La confirmation chiffrée (N24). Le bouton reprend le formulaire resté sous le panneau
	 * (`CommunicationNote.send()`) : la note n'existe pas encore, il n'y a rien d'autre à poster.
	 */
	public function send(array $recipients, string $until): \Panel {

		return \main\DesignUi::getConfirmPanel(
			'panel-communication-note-send',
			s("Envoyer la notification"),
			p("Aux administrateurs d'une structure", "Aux administrateurs de {value} structures", $recipients['structures']),
			p("La notification partira chez un administrateur", "La notification partira chez les {value} administrateurs", $recipients['users']).' '.p("d'une structure.", "de {value} structures.", $recipients['structures']).' '.s("Elle restera {days} jours chez eux, jusqu'au {date}.", ['days' => \notification\NotificationSetting::DAYS, 'date' => \util\DateUi::textual($until, \util\DateUi::DATE)]),
			'<a onclick="CommunicationNote.send(this)" class="btn btn-primary" data-waiter="'.s("Envoi en cours...").'">'.s("Envoyer la notification").'</a>'
		);

	}

	/**
	 * Les types et leurs familles, dans l'ordre de `CommunicationSetting::NOTE_STRUCTURE_TYPES`, qui
	 * tient la correspondance avec les colonnes de `Structure`.
	 */
	public static function getStructureTypeFamilies(): array {

		return [
			s("Production") => ['producer-real', 'producer-installation', 'producer-test', 'producer-school', 'producer-learner', 'producer-project'],
			s("Commercialisation") => ['shop', 'amap'],
			s("Réseaux et groupes") => ['community-education', 'community-network'],
		];

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Note::model()->describer($property, [
			'title' => s("Titre"),
			'content' => s("Texte"),
			'buttonLabel' => s("Libellé du bouton"),
			'buttonPath' => s("Page du bouton"),
			'structureTypes' => s("Types de structure"),
			'features' => s("Utilise toutes ces fonctionnalités"),
		]);

		switch($property) {

			case 'buttonLabel' :
				$d->labelAfter = ' <span class="util-annotation">'.s("facultatif").'</span>';
				$d->placeholder = s("Connecter ma banque");
				break;

			case 'buttonPath' :
				$d->labelAfter = ' <span class="util-annotation">'.s("facultatif").'</span>';
				$d->placeholder = '/x/banque/operations';
				break;

			// Les libellés sont ceux du describer de `Structure`, pour qu'une catégorie se nomme ici
			// comme sur l'écran de la structure.
			case 'structureTypes' :

				$d->values = [];

				foreach(CommunicationSetting::NOTE_STRUCTURE_TYPES as $key => [$type, $column, $value]) {

					$d->values[$key] = match($column) {
						'producerType' => \structure\StructureUi::p('producerType')->displayValues[$value],
						'communityType' => \structure\StructureUi::p('communityType')->values[$value],
						NULL => match($type) {
							\structure\Structure::SHOP => s("Boutique"),
							\structure\Structure::AMAP => s("AMAP")
						}
					};

				}

				// Le nombre de structures actives de chaque type, posé par la page (N19).
				$d->field = function(\util\FormUi $form, Note $e) use($d) {

					$h = '';

					foreach(NoteUi::getStructureTypeFamilies() as $family => $structureTypes) {

						$values = [];

						foreach($structureTypes as $structureType) {
							$values[$structureType] = $d->values[$structureType].'<span class="util-annotation"> '.\util\TextUi::number($e['structureTypeCounts'][$structureType]).'</span>';
						}

						$h .= '<div class="communication-note-family">';
							$h .= '<div class="util-label">'.$family.'</div>';
							$h .= $form->checkboxes('structureTypes[]', $values, $e['structureTypes'], ['columns' => 2, 'all' => FALSE]);
						$h .= '</div>';

					}

					return $h;

				};

				break;

			case 'features' :

				$d->values = [
					'hasCultivations' => s("Cultures"),
					'hasSales' => s("Ventes"),
					'hasShops' => s("Boutique en ligne"),
					'hasInvoices' => s("Facturation"),
					'hasStock' => s("Stocks"),
					'hasWallet' => s("Cagnotte"),
					'hasQuotation' => s("Mercuriale"),
					'hasPurchases' => s("Achats"),
					'hasAccounting' => s("Comptabilité"),
					'hasFinancialYears' => s("Exercices comptables"),
					'hasPdp' => s("E-facturation"),
					'hasEnableBanking' => s("Connexion bancaire"),
				];

				$d->field = fn(\util\FormUi $form, Note $e) => $form->checkboxes('features[]', $d->values, $e['features'], ['columns' => 3, 'all' => FALSE]);

				break;

		}

		return $d;

	}

}
?>
