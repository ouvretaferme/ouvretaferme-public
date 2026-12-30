<?php
namespace trial;

class TrialUi {

	public function __construct() {

		\Asset::css('trial', 'trial.css');
		\Asset::js('trial', 'trial.js');

	}

	public static function urlCommunity(\structure\Structure $eStructure): string {
		return \structure\StructureUi::urlCommunityTrial($eStructure);
	}

	/**
	 * L'adresse de l'essai seule ouvre l'onglet que son état et le lecteur demandent (`trial.p.php`) :
	 * le tableau de la synthèse pour l'équipe sur un essai en cours ou clôturé, sa saisie puis les résultats pour un
	 * participant, les variétés sinon.
	 */
	public static function url(Trial $eTrial, string $tab = 'home'): string {

		$url = \structure\StructureUi::urlCommunityTrial($eTrial['community']).'/'.$eTrial['id'];

		return match($tab) {
			'home', 'synthesis', 'results' => $url,
			'entry' => $url.'/saisie',
			'byCriterion', 'resultsByCriterion' => $url.'/par-critere',
			'byParticipant' => $url.'/par-participant',
			'varieties' => $url.'/varietes',
			'criteria' => $url.'/criteres',
			'participants' => $url.'/participants',
			'settings' => $url.'/reglages',
		};

	}

	public function getListHeader(\structure\Structure $eStructure, bool $canCreate, bool $hasTrials): string {

		// Sans essai, l'appel à créer le premier vit dans le bloc vide, et ne se double pas en tête.
		$create = ($canCreate and $hasTrials) ?
			\main\DesignUi::getCreateButton('/trial/trial:create?community='.$eStructure['id'], s("Créer un essai")) :
			'';

		return \main\DesignUi::getPageHeader(s("Essais variétaux"), create: $create);

	}

	/**
	 * Les essais du groupe, rangés par état, ceux où l'on saisit d'abord. `$cParticipantOnline` porte, par essai, la
	 * participation de la personne connectée.
	 */
	public function getList(\structure\Structure $eStructure, \Collection $cTrial, bool $enabled, bool $canCreate, \Collection $cParticipantOnline): string {

		if($enabled === FALSE) {
			return \main\DesignUi::getBlockEmpty(s("Les essais variétaux ne sont pas ouverts dans {this}.", ['this' => \structure\StructureUi::getText($eStructure, 'this')]));
		}

		$cTrialDraft = $cTrial->find(fn(Trial $eTrial) => $eTrial['status'] === Trial::DRAFT);
		$cTrialOpen = $cTrial->find(fn(Trial $eTrial) => $eTrial['status'] === Trial::OPEN);
		$cTrialClosed = $cTrial->find(fn(Trial $eTrial) => $eTrial['status'] === Trial::CLOSED);

		if($cTrialDraft->empty() and $cTrialOpen->empty() and $cTrialClosed->empty()) {

			if($canCreate) {

				return \main\DesignUi::getBlockEmpty(
					s("Aucun essai dans {this}", ['this' => \structure\StructureUi::getText($eStructure, 'this')]),
					s("Dans un essai, plusieurs producteurs notent les mêmes variétés d'une espèce sur une saison. Vous choisissez l'espèce, les variétés et les critères, puis vous invitez des membres {of}.", ['of' => \structure\StructureUi::getText($eStructure, 'of')]),
					'<a href="/trial/trial:create?community='.$eStructure['id'].'" class="btn btn-primary">'.s("Créer un essai").'</a>',
					cta: TRUE
				);

			} else {
				return \main\DesignUi::getBlockEmpty(s("Aucun essai en cours ni clôturé dans {this}", ['this' => \structure\StructureUi::getText($eStructure, 'this')]));
			}

		}

		$h = '';

		foreach([
			[s("En cours"), $cTrialOpen],
			[s("En préparation"), $cTrialDraft],
			[s("Clôturés"), $cTrialClosed],
		] as [$title, $cTrialState]) {

			if($cTrialState->empty()) {
				continue;
			}

			$h .= \main\DesignUi::getTitle('h3', $title.' '.\main\DesignUi::getCounter($cTrialState->count()));
			$h .= '<div class="util-cards util-cards-1">';

				foreach($cTrialState as $eTrial) {
					$h .= $this->getDeck($eTrial, eParticipantOnline: $cParticipantOnline->offsetExists($eTrial['id']) ? $cParticipantOnline[$eTrial['id']] : new Participant(), forTeam: $canCreate);
				}

			$h .= '</div>';

		}

		return '<div class="util-stack">'.$h.'</div>';

	}

	/**
	 * La tuile du tableau de bord du groupe, que seule l'équipe reçoit : les essais en cours, et où en sont leurs saisies.
	 */
	public function getDashboard(\structure\Structure $eStructure, \Collection $cTrialOpen, int $trials): string {

		$h = \structure\StructureCommunityUi::getDashboardFigure($trials, p("essai en cours", "essais en cours", $trials));

		$rows = '';

		foreach($cTrialOpen as $eTrial) {

			$link = '<a href="'.self::url($eTrial).'">'.encode($eTrial['name']).'</a>';

			// Toutes les fermes invitées ont refusé : l'essai n'a aucune saisie à attendre.
			if($eTrial['participants'] === 0) {

				$rows .= \main\DesignUi::getShareRow($link, s("Aucun participant"), tone: 'muted');

			} else {

				$rows .= \main\DesignUi::getShareRow(
					$link,
					s("{value} sur {total}", ['value' => $eTrial['participantsFinished'], 'total' => $eTrial['participants']]),
					s("Saisies terminées"),
					[[$eTrial['participantsFinished'], 'chart']],
					(float)$eTrial['participants']
				);

			}

		}

		$h .= \main\DesignUi::getShare($rows, thin: TRUE, class: 'mt-1');

		$h .= \structure\StructureCommunityUi::getDashboardMore(self::urlCommunity($eStructure), s("Tous les essais"));

		return \structure\StructureCommunityUi::getDashboardTile('trial', s("Essais variétaux"), $h);

	}

	/**
	 * La carte d'un essai, dans la liste du groupe ou, menant à sa page publique, sur la page publique du groupe. Pour
	 * qui y participe, une bande dit où en est sa saisie et y mène. Pour l'équipe (`$forTeam`), un essai en cours dit
	 * combien de saisies sont terminées.
	 */
	public function getDeck(Trial $eTrial, ?string $url = NULL, Participant $eParticipantOnline = new Participant(), bool $forTeam = FALSE): string {

		$progress = '';

		if($eTrial->isDraft()) {
			$scope = p("{value} variété", "{value} variétés", $eTrial['varieties']).' · '.p("{value} critère", "{value} critères", $eTrial['criteria']);
		} else {

			$facts = [p("{value} variété", "{value} variétés", $eTrial['varieties'])];

			if($eTrial['participants'] === 0) {
				$facts[] = s("Aucun participant");
			} else if($forTeam and $eTrial->isOpen()) {
				$facts[] = p("{value} saisie terminée sur {total}", "{value} saisies terminées sur {total}", $eTrial['participantsFinished'], ['total' => $eTrial['participants']]);
				$progress = \main\DesignUi::getProgress([[$eTrial['participantsFinished'], 'chart']], (float)$eTrial['participants']);
			} else {
				$facts[] = p("{value} participant", "{value} participants", $eTrial['participants']);
			}

			if($eTrial->isOpen() and $eTrial['deadline'] !== NULL) {
				$facts[] = s("Jusqu'au {value}", \util\DateUi::numeric($eTrial['deadline'], \util\DateUi::DATE));
			} else if($eTrial->isClosed() and $eTrial['closedAt'] !== NULL) {
				$facts[] = s("Clôturé le {value}", \util\DateUi::numeric($eTrial['closedAt'], \util\DateUi::DATE));
			}

			$scope = implode(' · ', $facts);

		}

		$vignette = \plant\PlantUi::getVignette($eTrial['plant'], '2rem');

		if(
			$eParticipantOnline->notEmpty() and
			$eParticipantOnline->assertEntry()
		) {

			$h = '<div class="util-deck util-deck-line'.ParticipantUi::getEntryAccent($eParticipantOnline).'">';
				$h .= \main\DesignUi::getDeckHeadVisual(
					$vignette,
					encode($eTrial['name']),
					$scope,
					'chevron-right',
					more: $progress,
					arrowUrl: self::url($eTrial),
					arrowAttributes: ['class' => 'util-deck-line-open']
				);
				$h .= '<div class="util-deck-band util-deck-band-state flex-justify-space-between">';
					$h .= '<span>'.ParticipantUi::getEntryState($eTrial, $eParticipantOnline).'</span>';
					if($eParticipantOnline->isDeclined() === FALSE) {
						$h .= '<a href="'.ParticipantUi::urlEntry($eTrial).'" class="btn btn-sm btn-light">'.ParticipantUi::getEntryLabel($eParticipantOnline).'</a>';
					}
				$h .= '</div>';
			$h .= '</div>';

			return $h;

		}

		$h = '<a href="'.($url ?? self::url($eTrial)).'" class="util-deck">';
			$h .= \main\DesignUi::getDeckHeadVisual($vignette, encode($eTrial['name']), $scope, 'chevron-right', more: $progress);

			if($eTrial->isDraft()) {
				$h .= '<div class="util-deck-band util-deck-band-state">';
					$h .= ($eTrial['participants'] === 0) ?
						s("Aucun participant invité") :
						p("{value} participant, invitation prévue au démarrage", "{value} participants, invitation prévue au démarrage", $eTrial['participants']);
				$h .= '</div>';
			}

		$h .= '</a>';

		return $h;

	}

	public static function getReminder(Trial $eTrial): string {

		if($eTrial['reminderDays'] === 1) {
			return s("La veille de la date limite");
		}

		return s("{value} jours avant la date limite", $eTrial['reminderDays']);

	}

	public static function getStatus(Trial $eTrial): string {

		return match($eTrial['status']) {
			Trial::DRAFT => '<span class="badge badge-draft badge-dot">'.s("En préparation").'</span>',
			Trial::OPEN => '<span class="badge badge-info badge-dot">'.($eTrial['deadline'] === NULL ? s("En cours") : s("En cours jusqu'au {value}", \util\DateUi::numeric($eTrial['deadline'], \util\DateUi::DAY_MONTH))).'</span>',
			Trial::CLOSED => '<span class="badge badge-success badge-dot">'.($eTrial['closedAt'] === NULL ? s("Clôturé") : s("Clôturé le {value}", \util\DateUi::numeric($eTrial['closedAt'], \util\DateUi::DAY_MONTH))).'</span>',
		};

	}

	/**
	 * La roue porte les gestes de l'équipe sur l'essai et, sur l'onglet de la saisie, ceux du participant sur la sienne
	 * (`$eParticipantEntry`, vide ailleurs). La page publique se donne à tout lecteur de l'essai, `$eCommunity` portant son
	 * adresse quand elle est ouverte.
	 */
	public function getHeader(Trial $eTrial, Participant $eParticipantEntry, \structure\Community $eCommunity): string {

		$tools = '';
		$context = '';

		if($eTrial->assertCompose()) {
			$tools .= self::getStart($eTrial);
			$context = self::getStartMissing($eTrial);
		} else if($eTrial->assertRemind()) {
			$tools .= self::getRemindButton($eTrial);
		} else if($eTrial->isClosed() and $eTrial->assertExport()) {
			$tools .= '<a href="/trial/trial:export?id='.$eTrial['id'].'" data-ajax-download data-waiter class="btn btn-secondary">'.\Asset::icon('download').' '.s("Exporter").'</a>';
		}

		if($eCommunity->notEmpty()) {
			$tools .= '<a href="'.TrialPublicUi::url($eCommunity, $eTrial).'" target="_blank" class="btn btn-outline-secondary">'.\Asset::icon('box-arrow-up-right').'<span> '.s("La page publique").'</span></a>';
		}

		$items = '';

		if($eTrial->assertUpdate()) {

			$items .= '<a href="/trial/trial:update?id='.$eTrial['id'].'" class="dropdown-item">'.s("Modifier l'essai").'</a>';

			if($eTrial->assertClose()) {
				$items .= '<a data-ajax="/trial/trial:doClose" post-id="'.$eTrial['id'].'" data-confirm="'.encode($this->getCloseConfirm($eTrial)).'" class="dropdown-item">'.s("Clôturer l'essai").'</a>';
			} else if($eTrial->assertReopen()) {
				$items .= '<a data-ajax="/trial/trial:doReopen" post-id="'.$eTrial['id'].'" data-confirm="'.encode(s("Rouvrir l'essai ? Les participants pourront de nouveau saisir.")).'" class="dropdown-item">'.s("Rouvrir l'essai").'</a>';
			}

			if($eTrial->assertDelete()) {
				$items .= '<div class="dropdown-divider"></div>';
				$items .= self::getDelete($eTrial);
			}

		}

		if($eParticipantEntry->notEmpty()) {

			$itemsEntry = new ParticipantUi()->getEntryItems($eParticipantEntry);

			if($items !== '' and $itemsEntry !== '') {
				$items .= '<div class="dropdown-divider"></div>';
			}

			$items .= $itemsEntry;

		}

		return \main\DesignUi::getPageHeader(
			encode($eTrial['name']),
			context: $context,
			state: self::getStatus($eTrial),
			back: self::urlCommunity($eTrial['community']),
			tools: $tools,
			settings: ($items === '') ? '' : \main\DesignUi::getGear($items),
			backLabel: s("Essais variétaux")
		);

	}

	/**
	 * Démarrer un essai en préparation. Le bouton reste en place, éteint, tant qu'il manque quelque chose, et
	 * `getStartMissing()` dit quoi. Ajouter ou retirer une variété ou un critère redessine les deux (`variety.v.php`,
	 * `criterion.v.php`), un participant recharge la page.
	 */
	public static function getStart(Trial $eTrial): string {

		if($eTrial->assertStart() === FALSE) {
			return '<a id="trial-start" class="btn btn-secondary disabled">'.s("Démarrer l'essai").'</a>';
		}

		$confirm = p("Démarrer l'essai ? Le participant reçoit son invitation maintenant.", "Démarrer l'essai ? Les {value} participants reçoivent leur invitation maintenant.", $eTrial['participants']);

		return '<a id="trial-start" data-ajax="/trial/trial:doStart" post-id="'.$eTrial['id'].'" data-confirm="'.encode($confirm).'" class="btn btn-secondary">'.s("Démarrer l'essai").'</a>';

	}

	// La note globale ne se retire pas : un essai a toujours de quoi être noté, et rien n'est à dire des critères.
	public static function getStartMissing(Trial $eTrial): string {

		if($eTrial['varieties'] === 0) {
			$missing = ($eTrial['participants'] === 0) ?
				s("Ajoutez au moins une variété et invitez au moins un participant avant de démarrer l'essai.") :
				s("Ajoutez au moins une variété avant de démarrer l'essai.");
		} else if($eTrial['participants'] === 0) {
			$missing = s("Invitez au moins un participant avant de démarrer l'essai.");
		} else {
			return '<span id="trial-start-missing" class="hide"></span>';
		}

		return '<span id="trial-start-missing">'.$missing.'</span>';

	}

	// La confirmation nomme ce qui part avec l'essai : elle se redessine avec ses variétés et ses critères, comme getStart().
	public static function getDelete(Trial $eTrial): string {

		$confirm = s("Supprimer l'essai {name} ? {varieties} et {criteria} seront perdus.", [
			'name' => $eTrial['name'],
			'varieties' => p("{value} variété", "{value} variétés", $eTrial['varieties']),
			'criteria' => p("{value} critère", "{value} critères", $eTrial['criteria']),
		]);

		return '<a id="trial-delete" data-ajax="/trial/trial:doDelete" post-id="'.$eTrial['id'].'" data-confirm="'.encode($confirm).'" class="dropdown-item">'.s("Supprimer l'essai").'</a>';

	}

	// Clôturer arrête ceux qui n'ont pas terminé et, une seule fois, publie les résultats. Un essai resté privé ouvre ses
	// moyennes à ses participants, et n'en a aucune quand ils sont moins nombreux que le seuil.
	protected function getCloseConfirm(Trial $eTrial): string {

		$sentences = [s("Clôturer l'essai ? Les participants ne pourront plus saisir.")];

		if($eTrial['participantsUnfinished'] > 0) {
			$sentences[] = p("{value} participant n'a pas terminé.", "{value} participants n'ont pas terminé.", $eTrial['participantsUnfinished']);
		}

		if($eTrial->acceptPublish()) {
			$sentences[] = s("Les résultats deviennent publics, sans le nom des participants.");
		} else if(
			$eTrial->acceptPublicRead() === FALSE and
			$eTrial['participants'] >= TrialSetting::FLOOR
		) {
			$sentences[] = s("Les participants verront les moyennes calculées sur au moins {value} fermes, sans aucun nom.", TrialSetting::FLOOR);
		}

		return implode(' ', $sentences);

	}

	public static function getRemindButton(Trial $eTrial): string {
		return '<a href="/trial/trial:remind?id='.$eTrial['id'].'" class="btn btn-secondary">'.s("Relancer les participants").'</a>';
	}

	public function getTabs(Trial $eTrial, string $selected, Participant $eParticipantOnline, bool $withResults): string {

		$tabs = [];

		if($eTrial->assertSynthesis()) {
			$tabs['synthesis'] = s("Synthèse");
		// La synthèse porte déjà ces moyennes, sans seuil : l'équipe qui participe n'a qu'elle.
		} else if($withResults) {
			$tabs['results'] = s("Résultats");
		}

		if(
			$eParticipantOnline->notEmpty() and
			$eParticipantOnline->assertEntry()
		) {
			$tabs['entry'] = s("Ma saisie");
		}

		$tabs += [
			'varieties' => s("Variétés").' '.\main\DesignUi::getCounter($eTrial['varieties'], attributes: ['id' => 'trial-tab-varieties']),
			'criteria' => s("Critères").' '.\main\DesignUi::getCounter($eTrial['criteria'], attributes: ['id' => 'trial-tab-criteria']),
		];

		if($eTrial->assertParticipants()) {
			$tabs['participants'] = s("Participants").' '.\main\DesignUi::getCounter($eTrial['participants'], attributes: ['id' => 'trial-tab-participants']);
		}

		$tabs['settings'] = s("Réglages");

		$h = '';

		// Une vue ou une page ouverte depuis un onglet le garde sélectionné.
		$selected = match($selected) {
			'byCriterion', 'byParticipant' => 'synthesis',
			'resultsByCriterion' => 'results',
			'correction' => 'participants',
			default => $selected
		};

		foreach($tabs as $tab => $label) {
			$h .= '<a href="'.self::url($eTrial, $tab).'" class="tab-item'.($tab === $selected ? ' selected' : '').'">'.$label.'</a>';
		}

		return $h;

	}

	/**
	 * Tout ce que la création et « Modifier l'essai » règlent, sous les mêmes noms. `$eCommunity` porte l'adresse publique
	 * du groupe quand la page publique de l'essai est ouverte. La description et les financeurs sont ceux de cette page : une
	 * ferme les y lit une fois l'essai clôturé, pas avant. Le reste de l'équipe apprend de qui a créé l'essai
	 * (`$eUserAuthor`) qu'il est seul à les modifier (`Trial::canWritePresentation()`).
	 */
	public function getSettings(Trial $eTrial, \Collection $cFunder, \structure\Community $eCommunity, \user\User $eUserAuthor): string {

		$none = '<span class="util-empty">'.s("Aucun").'</span>';
		$noneFeminine = '<span class="util-empty">'.s("Aucune").'</span>';

		$items = '<ul class="util-record-list">';
			$items .= \main\DesignUi::getRecordItem(s("Espèce"), \main\DesignUi::getVignette('span', \plant\PlantUi::getVignette($eTrial['plant'], '1.5rem'), '<span>'.encode($eTrial['plant']['name']).'</span>'));
			$items .= \main\DesignUi::getRecordItem(s("Saison"), (string)$eTrial['season']);
			// Clôturé, l'essai n'attend plus de saisie : ni date limite, ni relance à venir.
			if($eTrial->isClosed()) {
				$items .= \main\DesignUi::getRecordItem(s("Date de clôture"), \util\DateUi::numeric($eTrial['closedAt'], \util\DateUi::DATE));
			} else {
				$items .= \main\DesignUi::getRecordItem(s("Date limite de saisie"), $eTrial['deadline'] === NULL ? $noneFeminine : \util\DateUi::numeric($eTrial['deadline'], \util\DateUi::DATE));
				$items .= \main\DesignUi::getRecordItem(s("Relance automatique"), $eTrial['reminder'] ? self::getReminder($eTrial) : $noneFeminine);
			}
			$items .= \main\DesignUi::getRecordItem(s("Noms des participants"), $eTrial['anonymous'] ? s("Ils sont masqués dans le fichier exporté par l'équipe") : s("Chaque participant peut rester anonyme dans le fichier exporté par l'équipe"));
			if($eTrial->canWrite()) {
				$items .= \main\DesignUi::getRecordItem(s("Page publique"), $this->getPublicState($eTrial, $eCommunity));
				$items .= \main\DesignUi::getRecordItem(s("Description"), $eTrial['presentation'] === NULL ? $noneFeminine : new \editor\EditorUi()->value($eTrial['presentation']));
				$items .= \main\DesignUi::getRecordItem(s("Financeurs"), $cFunder->empty() ? $none : encode(implode(', ', $cFunder->getColumn('name'))));
			}
			$items .= \main\DesignUi::getRecordItem(s("Message aux participants"), $eTrial['description'] === NULL ? $none : new \editor\EditorUi()->value($eTrial['description']));
		$items .= '</ul>';

		$h = '<div class="util-stack">';
			$h .= \main\DesignUi::getTitle('h3', s("Réglages"), $eTrial->assertUpdate() ? '<a href="/trial/trial:update?id='.$eTrial['id'].'" class="btn btn-outline-primary">'.s("Modifier").'</a>' : '');
			$h .= \main\DesignUi::getRecord($items);
			if($eTrial->assertUpdate() and $eTrial->canWritePresentation() === FALSE and $eUserAuthor->notEmpty()) {
				$h .= '<p class="util-annotation">'.s("La page publique, la description et les financeurs ne sont modifiables que par {value}, qui a créé l'essai.", $eUserAuthor->getName()).'</p>';
			}
		$h .= '</div>';

		return $h;

	}

	// La page publique s'ouvre à la clôture, et reste ouverte quand l'essai se rouvre (`Trial::acceptPublicRead()`).
	protected function getPublicState(Trial $eTrial, \structure\Community $eCommunity): string {

		if($eTrial['public'] === FALSE) {
			return '<span class="util-empty">'.s("Aucune, les résultats restent dans {this}", ['this' => \structure\StructureUi::getText($eTrial['community'], 'this')]).'</span>';
		}

		if($eCommunity->empty()) {
			return s("Ouverte à tous après la clôture, sans le nom des participants");
		}

		return s("<link>Ouverte à tous</link>, sans le nom des participants", ['link' => '<a href="'.TrialPublicUi::url($eCommunity, $eTrial).'" target="_blank">']);

	}

	/**
	 * Le fil des deux étapes de la création, `util-steps` comme le tunnel des relevés (`ContributeUi::getSteps()`).
	 * L'essai est créé à la fin de la première : la seconde ne revient pas en arrière.
	 */
	protected function getSteps(int $current): string {

		\Asset::css('util', 'steps.css');

		$h = '<div class="util-steps">';

			foreach([1 => s("L'essai"), 2 => s("Invitation et financeurs")] as $index => $label) {

				$state = ($index < $current) ? 'done' : (($index === $current) ? 'active' : '');

				$h .= '<div class="util-steps-step '.$state.'">';
					$h .= '<div class="util-steps-label">'.$label.'</div>';
					$h .= '<div class="util-steps-who"></div>';
					$h .= '<div class="util-steps-circle">'.($state === 'done' ? \Asset::icon('check-lg') : $index).'</div>';
				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * La description publique et son réglage public, que seul le créateur de l'essai règle (`Trial::canWritePresentation()`).
	 */
	protected function getPresentationSection(): array {

		return [
			'title' => s("Description de l'essai"),
			'fields' => ['presentation', 'public'],
		];

	}

	// Le message aux participants, sous son titre de section : le libellé du champ se raccourcit.
	protected function getMessageCallback(): \Closure {

		return function(\PropertyDescriber $d) {
			$d->label = s("Message");
			$d->after = $this->getDescriptionTemplate();
		};

	}

	/**
	 * La première étape : l'essai et sa description publique. L'essai se crée à l'envoi, puis l'invitation s'ouvre.
	 */
	public function create(Trial $eTrial): \Panel {

		// Les libellés au-dessus des champs, sur une colonne étroite : l'œil lit chaque champ sous son libellé (décidé le 2026-12-09)
		$form = new \util\FormUi(['columns' => 1]);

		$h = $this->getSteps(1);

		$h .= $form->openAjax('/trial/trial:doCreate', [
			'id' => 'trial-form',
			'data-name' => s("Essai {plant} {season}", ['plant' => '{plant}', 'season' => '{season}']),
			'onrender' => 'TrialForm.start(this)'
		]);

			$h .= $form->hidden('community', $eTrial['community']);

			$h .= $form->layout($eTrial, [
				[
					'title' => s("L'essai"),
					'fields' => ['plant*', 'season*', 'name*'],
				],
				$this->getPresentationSection(),
			]);

			$h .= $form->group(
				content: $form->submit(s("Continuer"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-trial-create',
			title: s("Créer un essai"),
			body: '<div class="util-stack">'.$h.'</div>',
			attributes: ['class' => 'util-panel-narrow']
		);

	}

	/**
	 * La seconde étape, sur l'essai créé : le message aux participants, le calendrier et les financeurs. Elle arrive
	 * remplie, le message d'après l'espèce et la saison, la relance dès que la date limite le permet
	 * (`TrialForm.refresh()`). Fermée sans l'envoyer, elle laisse l'essai en préparation, à régler depuis ses réglages.
	 */
	public function invitation(Trial $eTrial, array $properties, \Collection $cFunder): \Panel {

		$form = new \util\FormUi(['columns' => 1]);

		$h = $this->getSteps(2);

		$h .= $form->openAjax('/trial/trial:doUpdateInvitation', [
			'id' => 'trial-form',
			'data-deadline' => (int)($eTrial['deadline'] !== NULL),
			'data-reminder-auto' => (int)($eTrial['deadline'] === NULL),
			'onrender' => 'TrialForm.start(this)'
		]);

			$h .= $form->hidden('id', $eTrial);

			$sections = [
				[
					'title' => s("Message aux participants"),
					'fields' => ['description'],
				],
				[
					'title' => s("Calendrier et relance"),
					'fields' => ['deadline', 'reminder', 'reminderDays'],
				],
			];

			if(in_array('funders', $properties, TRUE)) {
				$sections[] = [
					'title' => s("Financeurs"),
					'fields' => [\util\FormUi::html(new FunderUi()->getField($form, $eTrial, $cFunder))],
				];
			}

			$h .= $form->layout($eTrial, $sections, [
				'description' => function(\PropertyDescriber $d) {
					$d->label = s("Message");
					$d->default = fn(Trial $e) => $e['description'] ?? $this->getDescriptionDefault($e);
				},
			]);

			$h .= $form->group(
				content: $form->submit(s("Créer l'essai"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-trial-invitation',
			title: s("Créer un essai"),
			body: '<div class="util-stack">'.$h.'</div>',
			attributes: ['class' => 'util-panel-narrow']
		);

	}

	/**
	 * Le message proposé, une ligne par paragraphe. La date limite n'y est pas : elle se saisit plus bas, et la saisie et
	 * les e-mails la donnent toujours à jour.
	 */
	protected static function getDescriptionLines(string $plant, string $season): array {

		return [
			s("Bonjour,"),
			s("Cet essai porte sur l'espèce {plant} pour la saison {season}.", ['plant' => $plant, 'season' => $season]),
			s("Notez chaque variété sur les critères proposés, une fois la récolte terminée."),
		];

	}

	// Le message déjà écrit de l'invitation, dans la forme que l'éditeur enregistre.
	protected function getDescriptionDefault(Trial $eTrial): string {
		return '<main><p>'.implode('</p><p>', array_map(encode(...), self::getDescriptionLines(mb_lcfirst($eTrial['plant']['name']), (string)$eTrial['season']))).'</p></main>';
	}

	/**
	 * Le même message, posé dans l'éditeur par `TrialForm.template()` depuis « Modifier l'essai ». L'espèce et la saison
	 * s'y écrivent quand le formulaire les porte déjà ; sans elle, l'espèce reste entre crochets, à remplir avant d'envoyer.
	 */
	protected function getDescriptionTemplate(): string {

		// Les marques restent dans le texte, que `TrialForm.template()` remplace
		$template = implode("\n", self::getDescriptionLines('{plant}', '{season}'));

		return \util\FormUi::getFieldAction('<a class="trial-form-template" onclick="TrialForm.template(this)" data-template="'.encode($template).'" data-blank-plant="'.encode(s("[espèce]")).'" data-replace="'.encode(s("Remplacer le message déjà écrit par le texte modèle ?")).'">'.s("Partir d'un modèle").'</a>');

	}

	/**
	 * Tout l'essai dans un panneau, rangé comme la création. La description, la case et les financeurs n'y paraissent
	 * que pour le créateur de l'essai (`TrialLib::getPropertiesUpdate()`).
	 */
	public function update(Trial $eTrial, array $properties, \Collection $cFunder): \Panel {

		$form = new \util\FormUi(['columns' => 1]);

		$h = $form->openAjax('/trial/trial:doUpdate', [
			'id' => 'trial-form',
			'data-touched' => '1',
			'data-plant' => $eTrial['plant']['name'],
			'data-deadline' => (int)($eTrial['deadline'] !== NULL),
			'onrender' => 'TrialForm.start(this)'
		]);

			$h .= $form->hidden('id', $eTrial);

			$keep = fn(array $fields) => array_values(array_filter($fields, fn(string $field) => in_array(rtrim($field, '*'), $properties, TRUE)));

			$sections = [
				[
					'title' => s("L'essai"),
					'fields' => $keep(['plant*', 'season*', 'name*', 'anonymous']),
				],
			];

			if(in_array('presentation', $properties, TRUE)) {
				$sections[] = $this->getPresentationSection();
			}

			$sections[] = [
				'title' => s("Message aux participants"),
				'fields' => ['description'],
			];

			$sections[] = [
				'title' => s("Calendrier et relance"),
				'fields' => ['deadline', 'reminder', 'reminderDays'],
			];

			if(in_array('funders', $properties, TRUE)) {
				$sections[] = [
					'title' => s("Financeurs"),
					'fields' => [\util\FormUi::html(new FunderUi()->getField($form, $eTrial, $cFunder))],
				];
			}

			$h .= $form->layout($eTrial, $sections, [
				'description' => $this->getMessageCallback(),
			]);

			$h .= $form->group(
				content: $form->submit(s("Enregistrer"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-trial-update',
			title: s("Modifier l'essai"),
			body: $h
		);

	}

	/**
	 * La relance de l'équipe. L'objet et le message repartent toujours du texte de Ouvretaferme
	 * (décidé le 2026-11-13). Un participant déjà relancé aujourd'hui ne se coche pas : il ne recevrait
	 * rien de plus. Ouvert depuis les participants cochés de la liste, il ne coche qu'eux (`selected`).
	 */
	public function remind(Trial $eTrial, \Collection $cParticipant): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/trial/trial:doRemind', ['id' => 'trial-remind', 'onrender' => 'TrialRemind.start(this)']);

			$h .= $form->hidden('id', $eTrial);

			$h .= $form->group(
				s("Objet"),
				$form->text('reminderSubject', MailUi::getReminderSubject($eTrial)),
				['wrapper' => 'reminderSubject']
			);

			$h .= $form->group(
				s("Message"),
				$form->textarea('reminderMessage', MailUi::getReminderMessage($eTrial)).
				\util\FormUi::info(s("Chaque e-mail commence par le nom du participant, et finit par son avancement et le bouton « Participer à l'essai ».")),
				['wrapper' => 'reminderMessage']
			);

			if($cParticipant->empty()) {
				$h .= '<p class="util-annotation">'.s("Tous les participants ont terminé.").'</p>';
			} else {

				$values = [];
				$checked = [];
				$reminded = [];

				foreach($cParticipant as $participantId => $eParticipant) {

					if($eParticipant['remindedToday']) {
						$state = s("Relancé aujourd'hui");
						$reminded[] = $participantId;
					} else {

						if($eParticipant['selected']) {
							$checked[] = $participantId;
						}

						$state = $eParticipant->isStarted() ? ParticipantUi::getProgress($eTrial, $eParticipant) : s("Pas encore commencé");

					}

					$values[$participantId] = $eParticipant['user']->getName().' <span class="util-annotation">'.$state.'</span>';

				}

				$h .= $form->group(
					p("{value} participant n'a pas terminé", "{value} participants n'ont pas terminé", $cParticipant->count()),
					$form->checkboxes('reminderParticipants[]', $values, $checked, [
						'callbackCheckboxAttributes' => fn(string $label, int $participantId) => in_array($participantId, $reminded, TRUE) ? ['disabled' => 'disabled'] : [],
						'columns' => 1,
					]),
					['wrapper' => 'reminderParticipants']
				);

				$h .= $form->group(
					content: $form->submit(p("Envoyer la relance à {value} participant", "Envoyer la relance à {value} participants", count($checked)), [
						'data-one' => s("Envoyer la relance à {value} participant", ['value' => '%']),
						'data-many' => s("Envoyer la relance à {value} participants", ['value' => '%']),
					])
				);

			}

		$h .= $form->close();

		return new \Panel(
			id: 'panel-trial-remind',
			title: s("Relancer les participants"),
			body: $h
		);

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Trial::model()->describer($property, [
			'plant' => s("Espèce"),
			'season' => s("Saison"),
			'name' => s("Titre"),
			'description' => s("Message aux participants"),
			'presentation' => s("Description"),
			'public' => s("Rendre l'essai public"),
			'deadline' => s("Date limite de saisie"),
			'reminder' => s("Relancer automatiquement par e-mail les participants qui n'ont pas terminé"),
			'reminderDays' => s("Date de relance"),
			'anonymous' => s("Masquer les noms des participants dans le fichier exporté par l'équipe"),
		]);

		switch($property) {

			case 'plant' :
				$d->placeholder = s("Tapez les premières lettres, ex. chou");
				new \plant\PlantUi()->query($d);
				// La recherche du référentiel commun, et non celle des espèces de la structure.
				$d->autocompleteUrl = '/trial/trial:queryPlant';
				$d->autocompleteBody = fn(\util\FormUi $form, Trial $e) => ['community' => $e['community']['id']];
				$d->autocompleteDispatch = '#trial-form';
				break;

			case 'season' :
				$d->field = 'select';
				$d->values = function(Trial $e) {

					$values = [];

					foreach($e->getSeasons() as $season) {
						$values[$season] = match($season - \Clock::year()) {
							1 => s("{value} (saison à venir)", $season),
							0 => s("{value} (saison en cours)", $season),
							default => (string)$season
						};
					}

					return $values;

				};
				$d->attributes = ['required' => TRUE];
				break;

			case 'description' :
				$d->labelAfter = ' <span class="util-annotation">'.s("recommandé").'</span>'.\util\FormUi::info(s("Dites ce que vous attendez des participants."));
				$d->options = ['intro' => FALSE];
				$d->placeholder = s("Par exemple, notez chaque variété sur les critères proposés une fois la récolte terminée.");
				break;

			case 'presentation' :
				$d->labelAfter = ' <span class="util-annotation">'.s("recommandée").'</span>';
				$d->options = ['intro' => FALSE];
				$d->placeholder = s("Par exemple, les variétés comparées, pourquoi elles, et ce que l'essai cherche à savoir.");
				break;

			case 'deadline' :
				$d->attributes = ['class' => 'trial-form-deadline'];
				$d->labelAfter = ' <span class="util-annotation">'.s("facultative, recommandée").'</span>'.\util\FormUi::info(s("Les participants voient cette date."));
				break;

			case 'reminder' :
				$d->field = 'yesNo';
				$d->after = \util\FormUi::info(s("Indiquez une date limite de saisie pour programmer la relance."), 'trial-form-reminder-deadline');
				break;

			case 'reminderDays' :
				$d->group = ['class' => 'trial-form-reminder-days'];
				$d->append = s("jours avant la date limite");
				// La date d'envoi se calcule à l'écran d'après la date limite et le nombre de jours (`TrialForm.refresh()`)
				$d->after = \util\FormUi::info(s("soit le {value}", ['value' => '<span data-trial-remind-on></span>']), 'trial-form-remind-on hide');
				break;

			case 'anonymous' :
				$d->field = 'yesNo';
				break;

			case 'public' :
				$d->field = 'yesNo';
				$d->labelAfter = \util\FormUi::info(s("Une fois l'essai clôturé, tout le monde pourra lire sa description et ses résultats, sans le nom des participants."));
				break;

		}

		return $d;

	}

}
?>
