<?php
namespace journal;

Class JournalCodeUi {

	public function __construct() {

		\Asset::css('journal', 'journal-code.css');
		\Asset::js('journal', 'journal-code.js');

	}

	public function getManageTitle(\structure\Structure $eStructure): string {

		return \main\DesignUi::getPageHeader(
			s("Les journaux"),
			back: \structure\StructureUi::urlSettingsAccounting($eStructure),
			create: \main\DesignUi::getCreateButton(\structure\StructureUi::urlJournal($eStructure).'/journalCode:create', s("Créer un journal personnalisé"))
		);

	}

	public function getManage(\structure\Structure $eStructure, \Collection $cJournalCode): string {

		$content = '<div>'.s("Les écritures d'un journal <b>extournable</b> sont contrepassées à l'ouverture de l'exercice suivant. Réservez-le aux écritures à annuler en début d'exercice, comme les factures non parvenues et les factures à établir.").'</div>';
		$content .= '<div>'.s("Chaque journal où <b>Dans le livre-journal</b> est activé y a son onglet.").'</div>';
		$content .= '<div>'.s("L'équilibre d'un <b>journal de bilan</b> est vérifié sur l'ensemble du journal, pas sur chaque écriture.").'</div>';
		$content .= '<div>'.s("Avec la <b>pièce comptable automatique</b>, le numéro de pièce suivant est proposé à chaque saisie d'écriture.").'</div>';

		$h = \main\DesignUi::getCallout('info', $content);

		$h .= '<div class="util-overflow">';

			$h .= '<table id="journal-code-list" class="tr-even tr-hover">';

				$h .= '<thead>';
					$h .= '<tr>';
						$h .= '<th class="text-center td-min-content">';
							$h .= s("#");
						$h .= '</th>';
						$h .= '<th>';
							$h .= s("Code");
						$h .= '</th>';
						$h .= '<th>';
							$h .= s("Nom");
						$h .= '</th>';
						$h .= '<th class="text-center">';
							$h .= s("Couleur");
						$h .= '</th>';
						// Toujours affichée, même en comptabilité de trésorerie où l'extourne n'a pas lieu :
						// le réglage appartient au journal, pas à l'exercice qu'on regarde. Le masquer
						// empêchait de préparer ses journaux avant de passer à l'engagement, et laissait
						// invisible un réglage déjà posé.
						$h .= '<th class="text-center">';
							$h .= s("Extournable");
						$h .= '</th>';
						$h .= '<th class="text-center">';
							$h .= s("Dans le livre-journal");
						$h .= '</th>';
						$h .= '<th class="text-center">';
							$h .= s("Journal de bilan");
						$h .= '</th>';
						$h .= '<th class="text-center">';
							$h .= s("Pièce comptable automatique");
						$h .= '</th>';
						$h .= '<th class="text-center">';
							$h .= s("Comptes associés");
						$h .= '</th>';
						$h .= '<th>';
						$h .= '</th>';
					$h .= '</tr>';
				$h .= '</thead>';

				$h .= '<tbody>';

				foreach($cJournalCode as $eJournalCode) {

					$eJournalCode->setQuickAttribute('structure', $eStructure['id']);

					$h .= '<tr name="journal-code-'.$eJournalCode['id'].'">';

						$h .= '<td class="text-center td-min-content"><span class="badge badge-reference">'.encode($eJournalCode['id']).'</span></td>';
						$h .= '<td>';
							if($eJournalCode->isCustom()) {
								$h .= $eJournalCode->quick('code', encode($eJournalCode['code']));
							} else {
								$h .= encode($eJournalCode['code']);
							}
						$h .= '</td>';
						$h .= '<td>';
							$h .= $eJournalCode->quick('name', encode($eJournalCode['name']));
						$h .= '</td>';
						$h .= '<td class="text-center" data-label="'.s("Couleur").'">';

							if($eJournalCode['color'] === NULL) {

								$color = '<i>'.s("Aucune").'</i>';

							} else {

								$color = $this->getColoredButton($eJournalCode, display: 'color');

							}

							$h .= $eJournalCode->quick('color', $color);
						$h .= '</td>';

						$canUpdateNature = ($eJournalCode->canWrite() and $eJournalCode->acceptUpdateNature());

						$h .= '<td class="text-center" data-label="'.s("Extournable").'">';
							$h .= \util\TextUi::switch([
								'id' => 'isReversable-switch-'.$eJournalCode['id'],
								'disabled' => $canUpdateNature === FALSE,
								'data-ajax' => $canUpdateNature ? \structure\StructureUi::urlJournal($eStructure).'/journalCode:doUpdateIsReversable' : NULL,
								'post-id' => $eJournalCode['id'],
								'post-isReversable' => !$eJournalCode['isReversable'],
							], $eJournalCode['isReversable']);
						$h .= '</td>';

						$h .= '<td class="text-center" data-label="'.s("Dans le livre-journal").'">';
							$h .= \util\TextUi::switch([
								'id' => 'isDisplayed-switch-'.$eJournalCode['id'],
								'disabled' => $eJournalCode->canWrite() === FALSE,
								'data-ajax' => $eJournalCode->canWrite() ? \structure\StructureUi::urlJournal($eStructure).'/journalCode:doUpdateIsDisplayed' : NULL,
								'post-id' => $eJournalCode['id'],
								'post-isDisplayed' => !$eJournalCode['isDisplayed'],
							], $eJournalCode['isDisplayed']);
						$h .= '</td>';

						$h .= '<td class="text-center" data-label="'.s("Journal de bilan").'">';
							$h .= \util\TextUi::switch([
								'id' => 'isBilan-switch-'.$eJournalCode['id'],
								'disabled' => $canUpdateNature === FALSE,
								'data-ajax' => $canUpdateNature ? \structure\StructureUi::urlJournal($eStructure).'/journalCode:doUpdateIsBilan' : NULL,
								'post-id' => $eJournalCode['id'],
								'post-isBilan' => !$eJournalCode['isBilan'],
							], $eJournalCode['isBilan']);
						$h .= '</td>';

						$h .= '<td class="text-center" data-label="'.s("Pièce comptable automatique").'">';
							$h .= \util\TextUi::switch([
								'id' => 'documentNumberAuto-switch-'.$eJournalCode['id'],
								'disabled' => $eJournalCode->canWrite() === FALSE,
								'data-ajax' => $eJournalCode->canWrite() ? \structure\StructureUi::urlJournal($eStructure).'/journalCode:doUpdateDocumentNumberAuto' : NULL,
								'post-id' => $eJournalCode['id'],
								'post-documentNumberAuto' => !$eJournalCode['documentNumberAuto'],
							], $eJournalCode['documentNumberAuto']);
						$h .= '</td>';

						$h .= '<td class="text-center" data-label="'.s("Comptes associés").'">';
							$h .= '<a href="'.\structure\StructureUi::urlJournal($eStructure).'/journalCode:accounts?id='.$eJournalCode['id'].'">'.$eJournalCode['accounts'].'</a>';
						$h .= '</td>';

						$h .= '<td class="journal-code-list-delete">';
							if($eJournalCode->acceptDelete()) {
								$h .= '<a data-ajax="'.\structure\StructureUi::urlJournal($eStructure).'/journalCode:doDelete" post-id="'.$eJournalCode['id'].'" data-confirm="'.s("Supprimer ce journal ? Les comptes qui lui sont associés n'auront plus de journal.").'" class="btn btn-only-icon btn-outline-primary">'.\Asset::icon('trash').'</a>';
							}
						$h .= '</td>';

					$h .= '</tr>';
				}

				$h .= '</tbody>';
			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	public function getColoredButton(JournalCode $eJournalCode, ?string $link = NULL, string $display = 'code'): string {

		if($eJournalCode->empty()) {
			return '';
		}

		$class = 'badge badge-reference journal-code'.($display === 'name' ? ' badge-long' : '');
		$style = \util\ColorUi::getSolidStyle($eJournalCode['color'] ?? 'var(--secondary)');
		$text = encode($eJournalCode[$display]);

		if($link !== NULL) {
			return '<a class="btn btn-badge btn-xs '.$class.'" style="'.$style.'" href="'.$link.'">'.$text.'</a>';
		}

		return '<span class="'.$class.'" style="'.$style.'">'.$text.'</span>';

	}

	public function getColoredName(JournalCode $eJournalCode): string {
		return $this->getColoredButton($eJournalCode, display: 'name');
	}

	public function accounts(\structure\Structure $eStructure, JournalCode $eJournalCode, \Collection $cAccount): \Panel {

		$form = new \util\FormUi();

		$h = \main\DesignUi::getCallout('info', s("Ce journal sera proposé à la saisie d'une écriture sur l'un de ces comptes."));

		$h .= '<div class="util-block-info">'.s("Les écritures déjà saisies ne changent pas.").'</div>';

		$h .= '<span class="hide" data-warning="journal-code-overwrite" data-singular>'.s("Un de ces comptes est associé à un autre journal. L'associer plutôt à ce journal ?").'</span>';
		$h .= '<span class="hide" data-warning="journal-code-overwrite" data-plural>'.s("Certains de ces comptes sont associés à d'autres journaux. Les associer plutôt à ce journal ?").'</span>';

		$dialogOpen = $form->openAjax(
			\structure\StructureUi::urlJournal($eStructure).'/journalCode:doAccounts', [
				'id' => 'journal-code-accounts',
				'class' => 'panel-dialog',
			]
		);

		$h .= $form->hidden('id', $eJournalCode['id']);

		$h .= '<table class="tr-hover tr-even">';
			foreach($cAccount as $eAccount) {
				$h .= '<tr>';
					$h .= '<td class="text-center">';
					if($eAccount['journalCode']->notEmpty()) {
						$h .= $this->getColoredName($eAccount['journalCode']);
					}
					$h .= '</td>';
					$h .= '<td>';
					$h .= $form->checkbox('account[]', $eAccount['id'], [
						'callbackLabel' => fn($input) => $input.' '.$eAccount['class'].' - '.encode($eAccount['description']),
						'checked' => ($eAccount['journalCode']['id'] ?? NULL) === $eJournalCode['id'],
						'data-journal-current' => $eAccount['journalCode']['id'] ?? NULL,
					]);
					$h .= '</td>';
				$h .= '</tr>';
			}
		$h .= '</table>';

		$footer = '<div class="text-end">'.$form->button(s("Enregistrer les numéros de compte")).'</div>';

		return new \Panel(
			id         : 'panel-journal-code-account',
			title      : s("Modifier les numéros de compte du journal {value}", $this->getColoredName($eJournalCode)),
			dialogOpen : $dialogOpen,
			dialogClose: $form->close(),
			body       : $h,
			footer     : $footer,
		);

	}

	public function create(\structure\Structure $eStructure, JournalCode $eJournalCode): \Panel {

		$form = new \util\FormUi();

		$h = '';

		$h .= $form->openAjax(\structure\StructureUi::urlJournal($eStructure).'/journalCode:doCreate', ['id' => 'journal-code-create', 'autocomplete' => 'off']);

		$h .= $form->asteriskInfo();

		$h .= $form->dynamicGroups($eJournalCode, ['code*', 'name*', 'color', 'isDisplayed', 'isBilan', 'isReversable', 'documentNumberAuto']);

		$h .= $form->group(
			content: $form->submit(s("Créer le journal"))
		);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-journal-code-create',
			title: s("Créer un journal personnalisé"),
			body: $h
		);

	}

	public static function getBankName(): string {

		return s("Banque");

	}

	public static function getReversableName(): string {

		return s("Opérations diverses extournables");

	}

	public static function getPropertyLabel(string $property): string {
		return (string)JournalCode::model()->describer($property, self::getPropertyLabels());
	}

	private static function getPropertyLabels(): array {

		return [
			'name' => s("Nom"),
			'code' => s("Code"),
			'color' => s("Couleur"),
			'isReversable' => s("Extournable"),
			'isDisplayed' => s("Affiché dans le livre-journal"),
			'isBilan' => s("Journal de bilan"),
			'documentNumberAuto' => s("Pièce comptable automatique"),
		];

	}

	public static function p(string $property): \PropertyDescriber {

		$d = JournalCode::model()->describer($property, self::getPropertyLabels());

		switch($property) {
			case 'name' :
				$d->quickTitle = s("Nom du journal");
				$d->quickTitleIsLabel = TRUE;
				break;

			case 'documentNumberAuto' :
				$d->values = [
					true => s("Oui"),
					false => s("Non"),
				];
				$d->field = 'switch';
				$d->attributes = [
					'labelOn' => $d->values[TRUE],
					'labelOff' => $d->values[FALSE],
					'valueOn' => TRUE,
					'valueOff' => FALSE,
				];
				$d->after = \util\FormUi::info(s("Lors de la saisie d'une écriture comptable, le numéro de pièce comptable sera suggéré automatiquement d'après les autres pièces comptables déjà enregistrées."));
				break;

			case 'isReversable' :
				$d->values = [
					true => s("Oui"),
					false => s("Non"),
				];
				$d->field = 'switch';
				$d->attributes = [
					'labelOn' => $d->values[TRUE],
					'labelOff' => $d->values[FALSE],
					'valueOn' => TRUE,
					'valueOff' => FALSE,
				];
				$d->before = fn(\util\FormUi $form, $e) => ($e->isQuick() ? \util\FormUi::info(s("Les écritures d'un journal extournable sont contrepassées à l'ouverture de l'exercice suivant.")) : '');
				// Le mécanisme existe depuis longtemps et n'est utilisé par personne : 65 journaux
				// personnalisés sur la copie de production, aucun marqué extournable. Nommer son cas
				// d'usage vaut mieux que décrire son effet.
				$d->after = \util\FormUi::info(s("Réservez ce réglage aux écritures à contrepasser en début d'exercice suivant, comme les factures non parvenues et les factures à établir. Le solde d'un compte de bilan est reporté à l'exercice suivant, il n'a pas à être extourné."));
				break;

			case 'isDisplayed' :
				$d->values = [
					true => s("Oui"),
					false => s("Non"),
				];
				$d->field = 'switch';
				$d->attributes = [
					'labelOn' => $d->values[TRUE],
					'labelOff' => $d->values[FALSE],
					'valueOn' => TRUE,
					'valueOff' => FALSE,
				];
				break;

			case 'isBilan' :
				$d->values = [
					true => s("Oui"),
					false => s("Non"),
				];
				$d->field = 'switch';
				$d->attributes = [
					'labelOn' => $d->values[TRUE],
					'labelOff' => $d->values[FALSE],
					'valueOn' => TRUE,
					'valueOff' => FALSE,
				];
				$d->field = 'switch';
				$d->after = \util\FormUi::info(s("L'équilibre d'un journal de bilan est vérifié sur l'ensemble du journal, pas sur chaque écriture."));
				break;

			case 'code':
				$d->quickTitle = s("Code du journal");
				$d->quickTitleIsLabel = TRUE;
				$d->attributes = ['data-limit' => 4];
				break;

			case 'color':
				$d->quickTitle = s("Couleur du journal");
				$d->quickTitleIsLabel = TRUE;
				break;
		}
		return $d;

	}

}
