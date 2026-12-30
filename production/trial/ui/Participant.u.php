<?php
namespace trial;

class ParticipantUi {

	public function __construct() {

		\Asset::css('trial', 'trial.css');
		\Asset::js('main', 'drop.js');
		\Asset::js('trial', 'entry.js');

	}

	public static function urlEntry(Trial $eTrial): string {
		return TrialUi::url($eTrial, 'entry');
	}

	// Ce que le bouton qui mène à la saisie propose, d'après où elle en est.
	public static function getEntryLabel(Participant $eParticipant): string {

		if($eParticipant->isEntryPending() === FALSE) {
			return s("Relire ma saisie");
		}

		return $eParticipant->isStarted() ? s("Reprendre ma saisie") : s("Commencer ma saisie");

	}

	public static function getEntryState(Trial $eTrial, Participant $eParticipant): string {

		if($eParticipant->isDeclined()) {
			return s("Vous ne participez pas");
		}

		if($eParticipant->isFinished()) {
			return s("Votre saisie est terminée");
		}

		return $eParticipant->isStarted() ?
			p("Votre saisie, {value} variété sur {total}", "Votre saisie, {value} variétés sur {total}", $eParticipant['varietiesFilled'], ['total' => $eTrial['varieties']]) :
			s("Votre saisie n'est pas commencée");

	}

	public static function getEntryAccent(Participant $eParticipant): string {

		if($eParticipant->isFinished()) {
			return ' util-deck-accent-success';
		}

		return $eParticipant->isEntryPending() ? ' util-deck-accent-todo' : '';

	}

	public static function urlCorrect(Participant $eParticipant): string {
		return TrialUi::url($eParticipant['trial'], 'participants').'/'.$eParticipant['id'];
	}

	/**
	 * L'onglet Participants de l'équipe : un seul tableau, le statut de chacun dans sa colonne.
	 * `$ccStructure` porte les fermes rattachées au groupe, indexées par compte. Une colonne de cases
	 * ouvre la barre des actions groupées tant que l'équipe a une action à y faire (`getBatch()`).
	 *
	 * Au téléphone, un rang ouvre le menu de sa roue, et l'appui long le coche (`DesignUi::getListPress()`). Rien n'y
	 * glisse : le menu n'a que deux gestes, le premier ouvre la saisie et le second retire de l'essai.
	 */
	public function getList(Trial $eTrial, \Collection $cParticipant, \Collection $ccStructure): string {

		$h = '<div id="trial-participants">';

			$h .= \main\DesignUi::getTitle(
				'h3',
				s("Participants"),
				$eTrial->assertInvite() ? '<a href="/trial/participant:create?trial='.$eTrial['id'].'" class="btn btn-outline-primary">'.\Asset::icon('person-plus').' '.s("Inviter des participants").'</a>' : ''
			);

			if($cParticipant->empty()) {

				$h .= \main\DesignUi::getBlockEmpty(s("Aucun participant dans cet essai"));

			} else {

				$batch = $eTrial->assertRemind();

				$h .= '<div class="util-table util-table-stack util-table-stack-compact util-list-cards trial-table-participants'.($batch ? ' trial-table-batch' : '').'"'.($batch ? ' data-batch="#batch-trial-participant" '.\main\DesignUi::getListPress() : '').'>';

					// Au téléphone, la carte cache la case du rang : celle de la tête passe dans la barre (`getBatch()`).
					$h .= '<div class="util-table-head util-table-stack-table-only">';
						if($batch) {
							$h .= '<div>'.\main\DesignUi::getCheckbox('label', $this->getBatchAll()).'</div>';
						}
						$h .= '<div>'.s("Participant").'</div>';
						$h .= '<div>'.s("Statut").'</div>';
						$h .= '<div></div>';
					$h .= '</div>';

					foreach($cParticipant as $eParticipant) {

						$userId = $eParticipant['user']['id'];
						$cStructure = $ccStructure->offsetExists($userId) ? $ccStructure[$userId] : new \Collection();

						$url = $eParticipant->assertCorrect() ? self::urlCorrect($eParticipant) : NULL;

						if($cStructure->empty()) {
							$name = $eParticipant['user']->getName();
						} else {
							$name = encode(implode(', ', $cStructure->getColumn('name')));
						}

						$gear = $this->getGear($eParticipant, $name);

						$check = $batch ? $this->getBatchCheckbox($eParticipant) : '';

						$h .= '<div class="util-table-row '.\main\DesignUi::getListPressIdle($check).($gear === '' ? '' : ' util-table-row-open').'">';

							if($batch) {
								$h .= '<div>'.$check.'</div>';
							}

							$h .= '<div>';
								$h .= ($url === NULL) ? '<b'.($eParticipant->isDeclined() ? ' class="color-muted"' : '').'>'.$name.'</b>' : '<a href="'.$url.'" class="util-table-row-name"><b>'.$name.'</b></a>';
								if($cStructure->notEmpty()) {
									$h .= '<div class="util-annotation">'.$eParticipant['user']->getName().'</div>';
								}
								if($eParticipant['anonymous']) {
									$h .= '<div class="util-annotation">'.s("Anonyme dans le fichier exporté").'</div>';
								}
							$h .= '</div>';

							$status = self::getStatus($eTrial, $eParticipant);
							$h .= '<div>';
								$h .= ($url === NULL) ? $status : '<a href="'.$url.'" class="util-table-row-name">'.$status.'</a>';
								if($eParticipant['remindedAt'] !== NULL and $eParticipant->isFinished() === FALSE and $eParticipant->isDeclined() === FALSE) {
									$h .= '<div class="util-annotation">'.s("Relancé le {value}", \util\DateUi::numeric($eParticipant['remindedAt'], \util\DateUi::DAY_MONTH)).'</div>';
								}
							$h .= '</div>';

							$h .= '<div class="text-end util-table-stack-action">'.$gear.'</div>';

						$h .= '</div>';

					}

				$h .= '</div>';

				if($batch) {
					$h .= $this->getBatch($eTrial);
				}

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Une ligne porte dans `data-batch` les actions groupées qui la concernent, et n'a de case que si
	 * elle en porte une : une action à venir y ajoute son mot et son entrée dans `getBatch()`.
	 */
	protected function getBatchCheckbox(Participant $eParticipant): string {

		$batch = [];

		if($eParticipant->isFinished() === FALSE and $eParticipant->isDeclined() === FALSE) {
			$batch[] = 'accept-remind';
		}

		if($batch === []) {
			return '';
		}

		return \main\DesignUi::getCheckbox('label', new \util\FormUi()->inputCheckbox('batch[]', $eParticipant['id'], [
			'oninput' => 'TrialParticipants.changeSelection()',
			'data-batch' => implode(' ', $batch)
		]));

	}

	protected function getBatchAll(): string {

		return new \util\FormUi()->inputCheckbox(NULL, '1', [
			'class' => 'batch-all',
			'oninput' => 'TrialParticipants.toggleSelection(this)'
		]);

	}

	/**
	 * La relance ouvre le panneau de `TrialUi::remind()`, qui ne coche que les participants sélectionnés.
	 */
	protected function getBatch(Trial $eTrial): string {

		$menu = '<label class="batch-item hide-md-up">'; // au bureau, la case est en tête de sa colonne, et le CSS ne la sort pas de la liste
			$menu .= $this->getBatchAll();
			$menu .= '<span>'.s("Tout sélectionner").'</span>';
		$menu .= '</label>';

		$menu .= '<a data-ajax="/trial/trial:remind?id='.$eTrial['id'].'" data-ajax-method="get" data-batch-test="accept-remind" data-batch-contains="get" data-batch-not-contains="hide" class="batch-item">';
			$menu .= \Asset::icon('envelope');
			$menu .= '<span>'.s("Relancer").'</span>';
		$menu .= '</a>';

		return \util\BatchUi::group('batch-trial-participant', $menu, title: s("Pour les participants sélectionnés"), hide: 'TrialParticipants.hideSelection()');

	}

	public static function getStatus(Trial $eTrial, Participant $eParticipant): string {

		if($eTrial->isDraft()) {
			return '<span class="badge badge-neutral badge-outline badge-dot">'.s("Invitation prévue au démarrage").'</span>';
		}

		if($eParticipant->isDeclined()) {
			return '<span class="badge badge-neutral badge-text-sm-down">'.s("Ne participe pas").'</span>';
		}

		if($eParticipant->isFinished()) {
			return '<span class="badge badge-success badge-dot badge-text-sm-down">'.s("Terminé").'</span>';
		}

		// Une fois l'essai clôturé, plus rien n'est en cours ni à venir.
		if($eParticipant->isStarted()) {

			$badge = $eTrial->isClosed() ?
				'<span class="badge badge-neutral badge-dot badge-text-sm-down">'.s("Non terminé").'</span>' :
				'<span class="badge badge-info badge-dot badge-text-sm-down">'.s("En cours").'</span>';

			return $badge.' <span class="util-annotation">'.self::getProgressCount($eTrial, $eParticipant).'</span>';

		}

		return '<span class="badge badge-neutral badge-outline badge-dot">'.($eTrial->isClosed() ? s("Non commencé") : s("Pas encore commencé")).'</span>';

	}

	public static function getProgress(Trial $eTrial, Participant $eParticipant): string {
		return p("En cours, {value} variété sur {total}", "En cours, {value} variétés sur {total}", $eParticipant['varietiesFilled'], ['total' => $eTrial['varieties']]);
	}

	public static function getProgressCount(Trial $eTrial, Participant $eParticipant): string {
		return p("{value} variété sur {total}", "{value} variétés sur {total}", $eParticipant['varietiesFilled'], ['total' => $eTrial['varieties']]);
	}

	/** `$name`, déjà échappé, nomme le menu qu'ouvre le rang au téléphone. */
	protected function getGear(Participant $eParticipant, string $name): string {

		$items = '';

		if($eParticipant->assertCorrect()) {
			$items .= '<a href="'.self::urlCorrect($eParticipant).'" class="dropdown-item">'.s("Voir sa saisie").'</a>';
		}

		if($eParticipant->assertDelete()) {

			if($items !== '') {
				$items .= '<div class="dropdown-divider"></div>';
			}

			$items .= '<a data-ajax="/trial/participant:doDelete" post-id="'.$eParticipant['id'].'" data-confirm="'.encode(s("Retirer ce participant ? Ses valeurs et ses photos seront effacées pour de bon.")).'" class="dropdown-item">'.s("Retirer de l'essai").'</a>';

		}

		return ($items === '') ? '' : \main\DesignUi::getGear($items, $name, rowMenu: TRUE);

	}

	/**
	 * Le panneau d'invitation : les membres du groupe, ceux déjà dans l'essai cochés et grisés, ceux qui ont répondu ne pas
	 * participer grisés sans être cochés.
	 */
	public function create(Trial $eTrial, \Collection $cUserCandidate, \Collection $cParticipant, \Collection $ccStructure): \Panel {

		$form = new \util\FormUi();

		$users = $cParticipant->getColumnCollection('user')->getIds();
		$usersDeclined = $cParticipant->find(fn(Participant $eParticipant) => $eParticipant->isDeclined())->getColumnCollection('user')->getIds();

		$values = [];

		foreach($cUserCandidate as $userId => $eUser) {

			$cStructure = $ccStructure->offsetExists($userId) ? $ccStructure[$userId] : new \Collection();

			$label = ($cStructure->empty()) ?
				$eUser->getName() :
				encode(implode(', ', $cStructure->getColumn('name'))).' <span class="util-annotation">'.$eUser->getName().'</span>';

			if(in_array($userId, $usersDeclined, TRUE)) {
				$label .= ' <span class="util-annotation">'.s("· ne participe pas").'</span>';
			} else if(in_array($userId, $users, TRUE)) {
				$label .= ' <span class="util-annotation">'.s("· déjà dans l'essai").'</span>';
			}

			$values[$userId] = $label;

		}

		$h = $form->openAjax('/trial/participant:doCreateCollection', ['id' => 'trial-invite']);

			$h .= $form->hidden('trial', $eTrial);

			if($values === []) {
				$h .= \main\DesignUi::getBlockEmpty(s("Aucun membre dans {this}", ['this' => \structure\StructureUi::getText($eTrial['community'], 'this')]));
			} else {

				$h .= $form->group(
					s("Membres").\util\FormUi::info(s("Seules les personnes qui ont déjà rejoint {the} peuvent participer.", ['the' => \structure\StructureUi::getText($eTrial['community'], 'the')])),
					$form->checkboxes('users[]', $values, array_diff($users, $usersDeclined), [
						'callbackCheckboxAttributes' => fn(string $label, int $userId) => in_array($userId, $users, TRUE) ? ['disabled' => 'disabled'] : [],
						'columns' => 1,
					]),
					['wrapper' => 'users']
				);

				$h .= $form->group(
					content: $form->submit(s("Inviter"))
				);

			}

		$h .= $form->close();

		return new \Panel(
			id: 'panel-trial-invite',
			title: s("Inviter des participants"),
			body: $h
		);

	}

	/** L'en-tête de la saisie de qui a quitté le groupe, hors des onglets de l'essai. */
	public function getEntryHeader(Participant $eParticipant): string {

		$eTrial = $eParticipant['trial'];

		$items = $this->getEntryItems($eParticipant);

		return \main\DesignUi::getPageHeader(
			encode($eTrial['name']),
			context: encode($eTrial['community']['name']),
			state: TrialUi::getStatus($eTrial),
			settings: ($items === '') ? '' : \main\DesignUi::getGear($items),
		);

	}

	/** Ce que le participant trouve sous « Ma saisie », d'après sa réponse à l'invitation. */
	public function getMine(Trial $eTrial, Participant $eParticipant, \Collection $cVariety, \Collection $cCriterion): string {

		if($eParticipant->isStarted()) {
			return $this->getEntry($eParticipant, $cVariety, $cCriterion, corrected: FALSE);
		}

		// Clôturé, l'essai ne se commence plus : le lien de l'invitation mène encore ici, et le dit.
		if($eParticipant->acceptStart() === FALSE) {
			return '<div class="util-block-info">'.s("L'essai est clôturé, vous ne pouvez plus commencer votre saisie.").'</div>';
		}

		return $eParticipant->isDeclined() ?
			$this->getDeclined($eParticipant) :
			$this->getWelcome($eTrial, $eParticipant);

	}

	protected function getDeclined(Participant $eParticipant): string {

		$h = '<div class="util-block">';
			$h .= '<h3>'.s("Vous ne participez pas à cet essai").'</h3>';
			$h .= '<p>'.s("Vous ne recevrez plus de relance.").'</p>';
			$h .= $this->getStartButton($eParticipant);
		$h .= '</div>';

		return $h;

	}

	protected function getStartButton(Participant $eParticipant, string $class = ''): string {
		return '<a data-ajax="/trial/participant:doStart" post-id="'.$eParticipant['id'].'" class="btn btn-primary'.$class.'">'.s("Commencer ma saisie").'</a>';
	}

	/**
	 * L'invitation : ce qui est demandé, les consignes, le choix de l'anonymat, puis les deux réponses possibles.
	 */
	protected function getWelcome(Trial $eTrial, Participant $eParticipant): string {

		$h = '<div class="trial-entry util-stack">';

			$h .= '<div>';
				$h .= $eTrial['community']->isNetwork() ?
					s("L'équipe du réseau vous invite à cet essai.") :
					s("L'équipe du groupe vous invite à cet essai.");
				$h .= ' '.s("Vous aurez {varieties} à noter sur {criteria}.", [
					'varieties' => '<b>'.p("{value} variété", "{value} variétés", $eTrial['varieties']).'</b>',
					'criteria' => '<b>'.p("{value} critère", "{value} critères", $eTrial['criteria']).'</b>',
				]);
			$h .= '</div>';

			$h .= $this->getInstructions($eTrial, open: TRUE);

			$h .= $this->getAnonymous($eParticipant, started: FALSE);

			$h .= '<div class="flex-buttons">';
				$h .= $this->getStartButton($eParticipant, ' btn-lg');
				$h .= '<a data-ajax="/trial/participant:doDecline" post-id="'.$eParticipant['id'].'" class="btn btn-outline-primary btn-lg">'.s("Ne pas participer").'</a>';
			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	public function getInstructions(Trial $eTrial, bool $open = FALSE): string {

		$hasDescription = ($eTrial['description'] !== NULL);
		$hasDeadline = ($eTrial['deadline'] !== NULL and $eTrial->isClosed() === FALSE);

		if($hasDescription === FALSE and $hasDeadline === FALSE) {
			return '';
		}

		$content = '';

		if($hasDescription) {
			$content .= new \editor\EditorUi()->value($eTrial['description']);
		}

		if($hasDeadline) {
			$content .= '<p>'.s("À remplir avant le {value}.", \util\DateUi::numeric($eTrial['deadline'])).'</p>';
		}

		$h = '<div class="util-deck'.($open ? ' util-deck-open' : '').'">';
			$h .= \main\DesignUi::getDeckHeadVisual('', s("Les consignes"), toggle: \main\DesignUi::getDeckToggle());
			$h .= '<div class="util-deck-fold">';
				$h .= '<div class="util-deck-content">'.$content.'</div>';
			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * L'équipe lit toujours le vrai nom (`Participant::getName()`) : la saisie et l'invitation le disent, que le
	 * participant ou l'essai entier soit anonyme ou non.
	 */
	public static function getTeamNotice(Trial $eTrial): string {

		return $eTrial['community']->isNetwork() ?
			s("L'équipe du réseau voit votre nom avec vos valeurs, vos remarques et vos photos.") :
			s("L'équipe du groupe voit votre nom avec vos valeurs, vos remarques et vos photos.");

	}

	public static function getAnonymousNotice(): string {
		return s("Les noms des participants sont masqués dans le fichier exporté par l'équipe.");
	}

	/**
	 * Qui lira les résultats après la clôture, et sous quelle forme : tout le monde, ou les participants. Un essai
	 * privé peut devenir public à tout moment, clôturé compris, et la phrase le dit à qui saisit avant.
	 */
	public static function getResultsNotice(Trial $eTrial): string {

		return $eTrial['public'] ?
			s("Aucun nom n'est affiché sur la page publique de l'essai.") :
			s("Après la clôture, les participants voient les moyennes calculées sur au moins {value} fermes. L'équipe peut aussi rendre l'essai public. Aucun nom n'est affiché.", TrialSetting::FLOOR);

	}

	/**
	 * Ce que voit le participant de son nom. Sur un essai anonyme, la phrase le dit et rien ne se
	 * choisit. Le nom d'emprunt ne sort que dans l'export : la page publique n'affiche aucun nom.
	 *
	 * Une fois la saisie commencée (`$started`), il reste ce qui vaut pour chaque valeur à écrire, qui la lit et sous
	 * quel nom. Ce qu'il advient des résultats se lit avant de commencer, et dans l'invitation.
	 */
	public function getAnonymous(Participant $eParticipant, bool $started): string {

		$eTrial = $eParticipant['trial'];

		if($eTrial['anonymous']) {
			return '<p class="util-annotation">'.self::getAnonymousNotice().' '.self::getTeamNotice($eTrial).'</p>';
		}

		$h = '<div id="trial-entry-anonymous">';

			$h .= '<p class="util-annotation">';

				if($eParticipant['anonymous'] === FALSE) {
					$h .= self::getTeamNotice($eTrial).($started ? '' : ' '.self::getResultsNotice($eTrial));
				} else {
					$h .= s("Vous paraissez sous le nom de {value} dans le fichier exporté par l'équipe.", encode($eParticipant->getName())).' '.self::getTeamNotice($eTrial);
				}

			$h .= '</p>';

			if($started === FALSE and $eParticipant->acceptUpdateAnonymous()) {
				$h .= '<div class="flex-align-center trial-entry-anonymous-switch">';
					$h .= \util\TextUi::switch([
						'data-ajax' => '/trial/participant:doUpdateAnonymous',
						'post-id' => $eParticipant['id'],
						'post-anonymous' => $eParticipant['anonymous'] ? '0' : '1',
					], $eParticipant['anonymous']);
					$h .= '<span>'.s("Masquer mon nom dans le fichier exporté").'</span>';
				$h .= '</div>';
			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * La saisie : une carte par variété, puis le pied qui dit ce qui reste à remplir. L'équipe qui corrige lit en tête
	 * de qui est la saisie.
	 */
	public function getEntry(Participant $eParticipant, \Collection $cVariety, \Collection $cCriterion, bool $corrected): string {

		$h = '<div class="trial-entry util-stack">';

			if($corrected) {
				$h .= '<div>';
					$h .= \main\DesignUi::getTitle('h2', $eParticipant->getName());
					$h .= '<div class="util-annotation">'.s("Vos corrections paraissent au participant comme faites par l'équipe.").'</div>';
				$h .= '</div>';
			}

			$h .= $this->getInstructions($eParticipant['trial']);

			if($eParticipant['trial']->isClosed()) {
				$h .= '<div class="util-block-info">'.s("L'essai est clôturé, la saisie ne peut plus être modifiée.").'</div>';
			}

			$h .= '<div id="trial-entry-varieties" class="util-stack">';
				foreach($cVariety as $eVariety) {
					$h .= new ValueUi()->getVariety($eParticipant, $eVariety, $cCriterion, $corrected);
				}
			$h .= '</div>';

			$h .= $this->getFooter($eParticipant, $corrected);

			if($corrected === FALSE) {
				$h .= $this->getAnonymous($eParticipant, started: TRUE);
			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les gestes du participant sur sa participation, dans la roue de la tête. Avant de commencer, la page les porte
	 * elle-même : « Quitter l'essai », qui efface sa ligne, y ferait double emploi avec « Ne pas participer », qui la garde.
	 */
	public function getEntryItems(Participant $eParticipant): string {

		if($eParticipant->isStarted() === FALSE) {
			return '';
		}

		$items = '';

		if($eParticipant->acceptUpdateAnonymous()) {
			$items .= '<a data-ajax="/trial/participant:doUpdateAnonymous" post-id="'.$eParticipant['id'].'" post-anonymous="'.($eParticipant['anonymous'] ? '0' : '1').'" class="dropdown-item">'.($eParticipant['anonymous'] ? s("Afficher mon nom dans le fichier exporté") : s("Masquer mon nom dans le fichier exporté")).'</a>';
		}

		if($eParticipant->assertDelete()) {

			if($items !== '') {
				$items .= '<div class="dropdown-divider"></div>';
			}

			$items .= '<a data-ajax="/trial/participant:doDelete" post-id="'.$eParticipant['id'].'" data-confirm="'.encode(s("Quitter l'essai ? Vos valeurs et vos photos seront effacées pour de bon.")).'" class="dropdown-item">'.s("Quitter l'essai").'</a>';
		}

		return $items;

	}

	/**
	 * `varietiesEmpty` compte les variétés sans valeur ni déclarées non cultivées, posé par
	 * `ParticipantLib::prepareEntry()`.
	 */
	public function getFooter(Participant $eParticipant, bool $corrected): string {

		$empty = $eParticipant['varietiesEmpty'];

		$h = '<div id="trial-entry-footer" class="util-stack util-stack-xs">';

			if($corrected === FALSE) {

				if($eParticipant->isFinished()) {

					$h .= '<div class="util-block-success mb-0">';
						$h .= $eParticipant->acceptWrite() ?
							s("Vous avez terminé votre essai. Vous pouvez encore modifier vos valeurs jusqu'à sa clôture.") :
							s("Vous avez terminé votre essai.");
					$h .= '</div>';

				} else if($eParticipant->acceptFinish()) {

					$h .= '<div>';
						$h .= ($empty === 0) ?
							'<a data-ajax="/trial/participant:doFinish" post-id="'.$eParticipant['id'].'" class="btn btn-primary btn-lg">'.s("J'ai terminé mon essai").'</a>' :
							'<a class="btn btn-primary btn-lg disabled">'.s("J'ai terminé mon essai").'</a>';
					$h .= '</div>';

				}

			}

			if($empty > 0) {
				$h .= '<p class="util-annotation">'.p("{value} variété n'a encore aucune valeur.", "{value} variétés n'ont encore aucune valeur.", $empty).'</p>';
			}

		$h .= '</div>';

		return $h;

	}

}
?>
