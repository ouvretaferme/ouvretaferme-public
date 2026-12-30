<?php
namespace trial;

class CriterionUi {

	public function __construct() {

		\Asset::css('trial', 'trial.css');
		\Asset::js('trial', 'trial.js');

	}

	public static function getName(Criterion $eCriterion): string {
		return $eCriterion['overall'] ? s("Note globale") : encode($eCriterion['name']);
	}

	/**
	 * Les critères de l'essai, rangés à la poignée tant qu'il se prépare.
	 *
	 * Au téléphone, un rang se lit en bloc et ouvre le menu de sa roue, y compris quand le critère se modifie : un critère
	 * commun et ceux d'un essai lancé n'ont pas de panneau, et tous les rangs d'une liste répondent au toucher de la même
	 * façon. Rien n'y glisse, puisque le menu n'a que « Modifier » et le retrait. La note globale n'a ni l'un ni l'autre.
	 */
	public function getList(Trial $eTrial, \Collection $cCriterion, array $proposed = []): string {

		$compose = $eTrial->assertCompose();

		$h = '<div id="trial-criteria" class="util-stack">';

			$h .= \main\DesignUi::getTitle('h3', s("Critères"), $this->getCreateButton($eTrial));

			if($compose) {
				$attributes = ' '.\main\SortUi::getAttributes('/trial/trial:doUpdateCriterionPositions').' post-id="'.$eTrial['id'].'"';
			} else {
				$attributes = '';
			}

			$h .= '<div class="util-table util-table-middle util-table-stack util-table-stack-line util-list-cards trial-table-criteria'.($compose ? ' trial-table-sortable' : '').'"'.$attributes.'>';

				$h .= '<div class="util-table-head">'.($compose ? '<div></div>' : '').'<div>'.s("Critère").'</div><div>'.s("Type").'</div><div></div></div>';

				foreach($cCriterion as $eCriterion) {

					if($eCriterion['overall']) {
						$badge = ' <span class="badge badge-neutral badge-text-sm-down">'.s("Toujours notée").'</span>';
					} else if($eCriterion->isCommon()) {
						$badge = ' <span class="badge badge-neutral badge-text-sm-down">'.s("Critère commun").'</span>';
					} else {
						$badge = '';
					}

					// La note globale ouvre toujours la liste (`CriterionLib::updatePositions()`) : sans `data-sort-id` ni
					// poignée, ni la souris ni le clavier ne la prennent, et aucun rang ne passe devant elle.
					$sortable = ($eCriterion['overall'] === FALSE);

					$gear = $eCriterion->assertDelete() ? $this->getGear($eCriterion) : '';

					// `util-table-stack-lead` garde au nom la marge de la poignée, y compris sur la note globale qui n'en a pas.
					$h .= '<div class="util-table-row'.($gear === '' ? '' : ' util-table-row-open').($compose ? ' util-table-stack-lead' : '').'"'.($sortable ? ' data-sort-id="'.$eCriterion['id'].'"' : '').'>';
						if($compose) {
							$h .= '<div>'.($sortable ? \main\DesignUi::getDragHandle() : '').'</div>';
						}
						$h .= '<div><span data-sort-number>'.($eCriterion['position'] + 1).'</span>. '.self::getName($eCriterion).$badge.'</div>';
						$h .= '<div class="util-table-stack-line-value color-muted trial-criterion-type">'.self::p('type')->values[$eCriterion['type']].$this->getTypeDetail($eCriterion).'</div>';
						$h .= '<div class="text-end util-table-stack-action">'.$gear.'</div>';
					$h .= '</div>';

				}

			$h .= '</div>';

			if(
				$eTrial->assertCreateCriterion() and
				$proposed !== []
			) {
				$h .= $this->getProposed($eTrial, $proposed);
			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Ce qui précise le type dans la liste : l'unité d'un nombre, la base d'un rendement, les choix
	 * d'un critère à choix. Au-delà de trois choix, la cellule en donne le nombre, et le panneau
	 * « Modifier » les liste.
	 */
	protected function getTypeDetail(Criterion $eCriterion): string {

		if($eCriterion['type'] === Criterion::NUMBER and $eCriterion['unit'] !== NULL) {
			$detail = encode($eCriterion['unit']);
		} else if($eCriterion['type'] === Criterion::YIELD) {
			$detail = self::getYieldBases($eCriterion['trial'])[$eCriterion['yieldBasis']];
		} else if($eCriterion['type'] === Criterion::SYMPTOM) {
			$detail = s("De 1, aucun symptôme, à 5, attaque très forte");
		} else if($eCriterion->hasChoices()) {
			$detail = ($eCriterion['cCriterionChoice']->count() > 3) ?
				p("{value} choix", "{value} choix", $eCriterion['cCriterionChoice']->count()) :
				implode(', ', array_map(encode(...), $eCriterion['cCriterionChoice']->getColumn('name')));
		} else {
			return '';
		}

		return '<div class="util-annotation trial-criterion-detail">'.$detail.'</div>';

	}

	/**
	 * Les critères proposés à l'espèce que l'essai ne porte pas encore, à cocher puis à ajouter d'un
	 * geste, aucun coché d'avance : l'essai part avec sa seule note globale (décidé le 2026-12-10).
	 */
	protected function getProposed(Trial $eTrial, array $proposed): string {

		$form = new \util\FormUi();

		$groups = [];

		foreach($proposed as $key => $definition) {
			$groups[$definition['group']][$key] = $definition;
		}

		$h = \main\DesignUi::getTitle('h3', self::getProposedTitle($eTrial['plant']));

		$h .= $form->openAjax('/trial/criterion:doCreateProposed', ['autocomplete' => 'off']);

			$h .= $form->hidden('trial', $eTrial);

			$h .= '<div class="util-stack">';

				foreach($groups as $group => $definitions) {

					$h .= '<div class="util-deck util-deck-open">';
						$h .= \main\DesignUi::getDeckHeadVisual('', match($group) {
							'tree' => s("Tous les arbres fruitiers"),
							'pome' => s("Maladies et ravageurs"),
							'stone' => s("Fruits à noyau"),
						});
						$h .= '<div class="util-deck-fold">';
							foreach($definitions as $key => $definition) {
								$h .= '<label class="util-deck-row">';
									$h .= \main\DesignUi::getCheckbox('div', $form->inputCheckbox('proposed[]', $key));
									$h .= '<span class="util-deck-row-name">'.encode($definition['name']).'</span>';
									$h .= '<span class="util-annotation">'.self::p('type')->values[$definition['type']].'</span>';
								$h .= '</label>';
							}
						$h .= '</div>';
					$h .= '</div>';

				}

				$h .= '<div>'.$form->submit(\Asset::icon('plus-circle').' '.s("Ajouter les critères cochés"), ['class' => 'btn btn-outline-primary']).'</div>';

			$h .= '</div>';

		$h .= $form->close();

		return $h;

	}

	// Une espèce sans critères à elle ne reçoit que ceux de tous les arbres fruitiers.
	protected static function getProposedTitle(\reference\Plant $ePlant): string {

		return match($ePlant['fqn']) {
			'pomme' => s("Critères proposés pour la pomme"),
			'poire' => s("Critères proposés pour la poire"),
			'coing' => s("Critères proposés pour le coing"),
			'abricot' => s("Critères proposés pour l'abricot"),
			'cerise' => s("Critères proposés pour la cerise"),
			'mirabelle' => s("Critères proposés pour la mirabelle"),
			'peche' => s("Critères proposés pour la pêche"),
			'prune' => s("Critères proposés pour la prune"),
			default => s("Critères proposés pour les arbres fruitiers"),
		};

	}

	protected function getGear(Criterion $eCriterion): string {

		$items = '';

		if($eCriterion->acceptUpdate()) {
			$items .= '<a href="/trial/criterion:update?id='.$eCriterion['id'].'" class="dropdown-item">'.s("Modifier").'</a>';
			$items .= '<div class="dropdown-divider"></div>';
		}

		// Sur un essai lancé, la page compte les valeurs que le retrait efface (`values`).
		if($eCriterion['trial']->isOpen()) {

			$message = ($eCriterion['values'] === 0) ?
				s("Retirer ce critère ? Les photos déjà posées seront effacées pour de bon.") :
				p("Retirer ce critère ? La valeur déjà saisie sera effacée pour de bon, avec les photos.", "Retirer ce critère ? Les {value} valeurs déjà saisies seront effacées pour de bon, avec les photos.", $eCriterion['values']);

			$confirm = ' data-confirm="'.encode($message).'"';

		} else {
			$confirm = '';
		}

		$items .= '<a data-ajax="/trial/criterion:doDelete" post-id="'.$eCriterion['id'].'"'.$confirm.' class="dropdown-item">'.s("Retirer de l'essai").'</a>';

		return \main\DesignUi::getGear($items, self::getName($eCriterion), rowMenu: TRUE);

	}

	/**
	 * À droite du titre de l'onglet, pour qui écrit un essai encore en préparation : le bouton qui ouvre le
	 * panneau d'ajout. Au plafond, il reste à sa place, éteint, et ce qui le rallume se dit à côté.
	 */
	protected function getCreateButton(Trial $eTrial): string {

		if($eTrial->assertCompose() === FALSE) {
			return '';
		}

		$label = \Asset::icon('plus-circle').' '.s("Ajouter un critère");

		if($eTrial->acceptCreateCriterion()) {
			return '<a href="/trial/criterion:create?trial='.$eTrial['id'].'" class="btn btn-outline-primary">'.$label.'</a>';
		}

		return '<div><span class="util-annotation">'.s("Retirez un critère pour en ajouter un autre.").'</span> <a class="btn btn-outline-primary disabled">'.$label.'</a></div>';

	}

	/**
	 * Le panneau de « Modifier le critère » à l'état neuf, avec les mêmes champs. L'enregistrement le
	 * ferme et repeint la table.
	 */
	public function create(Criterion $eCriterion): \Panel {

		$form = new \util\FormUi(['columns' => 1]);

		$h = $form->openAjax('/trial/criterion:doCreate', ['autocomplete' => 'off', 'onrender' => 'TrialCriterionForm.start(this)']);

			$h .= $form->hidden('trial', $eCriterion['trial']);
			$h .= $this->getFields($form, $eCriterion, 'trial-criterion-new');

			$h .= $form->group(
				content: $form->submit(s("Ajouter"))
			);

		$h .= $form->close();

		$h .= $this->getChoiceTemplate($form, 'trial-criterion-new');

		return new \Panel(
			id: 'panel-trial-criterion-create',
			title: s("Ajouter un critère"),
			body: $h,
			attributes: ['class' => 'util-panel-narrow']
		);

	}

	public function update(Criterion $eCriterion): \Panel {

		$form = new \util\FormUi(['columns' => 1]);

		$h = $form->openAjax('/trial/criterion:doUpdate', ['onrender' => 'TrialCriterionForm.start(this)']);

			$h .= $form->hidden('id', $eCriterion);
			$h .= $this->getFields($form, $eCriterion, 'trial-criterion');

			$h .= $form->group(
				content: $form->submit(s("Enregistrer"))
			);

		$h .= $form->close();

		$h .= $this->getChoiceTemplate($form, 'trial-criterion');

		return new \Panel(
			id: 'panel-trial-criterion-update',
			title: s("Modifier le critère"),
			body: $h,
			attributes: ['class' => 'util-panel-narrow']
		);

	}

	/**
	 * L'unité, la base et les choix ne se montrent qu'au type qui les porte (`TrialCriterionForm`),
	 * mais restent dans le formulaire sous les autres types : revenir au type retrouve ce qu'on avait
	 * écrit, et le serveur efface ce qu'un autre type ne garde pas.
	 */
	protected function getFields(\util\FormUi $form, Criterion $eCriterion, string $prefix): string {

		$h = $form->dynamicGroups($eCriterion, ['name*', 'type*']);
		$h .= $this->getDetails($form, $eCriterion, $prefix);

		return $h;

	}

	protected function getDetails(\util\FormUi $form, Criterion $eCriterion, string $prefix): string {

		$h = $form->dynamicGroups($eCriterion, ['unit', 'yieldBasis*', 'hasNote', 'hasPhotos']);

		$h .= $form->group(
			s("Choix").\util\FormUi::asterisk(),
			$this->getChoices($form, $eCriterion, $prefix),
			['data-wrapper' => 'choices']
		);

		return $h;

	}

	/**
	 * Les choix, rangés à la poignée dans l'ordre où le participant les lira. `data-index` est le
	 * prochain rang libre, jamais réutilisé, pour qu'une ligne retirée ne laisse pas deux lignes au
	 * même nom.
	 */
	protected function getChoices(\util\FormUi $form, Criterion $eCriterion, string $prefix): string {

		$cCriterionChoice = $eCriterion['cCriterionChoice'];

		$h = '<div class="util-table util-table-bordered util-table-middle trial-table-choices" '.\main\FormRowsUi::getAttributes().'>';

			$h .= '<div class="util-table-head">';
				$h .= '<div></div>';
				$h .= '<div>'.s("Libellé").'</div>';
				$h .= '<div></div>';
			$h .= '</div>';

			$index = 0;

			foreach($cCriterionChoice as $eCriterionChoice) {
				$h .= $this->getChoice($form, $eCriterionChoice, (string)$index++, $prefix);
			}

			// Une liste neuve s'ouvre sur le nombre de lignes qu'un critère demande au moins.
			while($index < Criterion::CHOICES_MIN) {
				$h .= $this->getChoice($form, new CriterionChoice(['name' => NULL]), (string)$index++, $prefix);
			}

		$h .= '</div>';

		$h .= \main\FormRowsUi::getAdd('#'.$prefix.'-choice-template', $index, Criterion::CHOICES_MAX, s("Ajouter un choix"));

		return $h;

	}

	/**
	 * Juste après son formulaire, sous l'id que le bouton d'ajout nomme (`FormRowsUi::getAdd()`) : le panneau
	 * d'ajout et celui de modification portent chacun le leur, à leurs propres ids. Hors du formulaire, sa
	 * ligne ne poste rien tant qu'elle n'a pas été posée dans la liste.
	 */
	protected function getChoiceTemplate(\util\FormUi $form, string $prefix): string {
		return '<template id="'.$prefix.'-choice-template">'.$this->getChoice($form, new CriterionChoice(['name' => NULL]), '{index}', $prefix).'</template>';
	}

	/**
	 * Chaque champ porte un id tiré du rang : `FormUi` en tirerait un au hasard, que le modèle
	 * recopierait tel quel à chaque choix ajouté. Le préfixe sépare le panneau d'ajout de celui de
	 * modification.
	 */
	protected function getChoice(\util\FormUi $form, CriterionChoice $eCriterionChoice, string $index, string $prefix): string {

		$h = '<div class="util-table-row" data-form-row>';

			$h .= '<div>'.\main\DesignUi::getDragHandle().'</div>';

			$h .= '<div data-wrapper="name['.$index.']">';
				$h .= $form->hidden('choices[id]['.$index.']', $eCriterionChoice->exists() ? $eCriterionChoice['id'] : NULL, ['id' => $prefix.'-choice-'.$index.'-id']);
				$h .= $form->text('choices[name]['.$index.']', $eCriterionChoice['name'], ['id' => $prefix.'-choice-'.$index.'-name']);
			$h .= '</div>';

			$h .= '<div>';
				$h .= '<a onclick="MainFormRows.remove(this)" class="btn btn-only-icon btn-sm btn-outline-danger">'.\Asset::icon('x-lg').'<span class="util-icon-name">'.s("Retirer le choix").'</span></a>';
			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	// Les formulaires disent la borne des photos, que la colonne de la liste n'a pas à répéter.
	public static function getTypeChoices(): array {

		return array_replace(self::p('type')->values, [
			Criterion::SYMPTOM => s("Note de symptômes, de 1 (aucun symptôme) à 5 (attaque très forte)"),
			Criterion::PHOTO => s("Photo, jusqu'à 5 par variété")
		]);

	}

	// Un essai d'arbres fruitiers compte son rendement par arbre, un essai de légumes par plant.
	public static function getYieldBases(Trial $eTrial): array {

		return [
			Criterion::SQUARE_METER => s("en kg par m²"),
			Criterion::PLANT => $eTrial->isFruit() ? s("en kg par arbre") : s("en kg par plant"),
		];

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Criterion::model()->describer($property, [
			'name' => s("Nom du critère"),
			'type' => s("Type"),
			'unit' => s("Unité"),
			'yieldBasis' => s("Rendement calculé"),
			'hasNote' => s("Permettre une remarque à côté de la valeur"),
			'hasPhotos' => s("Permettre des photos à côté de la valeur"),
		]);

		switch($property) {

			case 'type' :
				$values = [
					Criterion::RATING => s("Note de 1 à 5"),
					Criterion::SYMPTOM => s("Note de symptômes, de 1 à 5"),
					Criterion::NUMBER => s("Nombre"),
					Criterion::YIELD => s("Rendement"),
					Criterion::DATE => s("Date"),
					Criterion::CHOICE_SINGLE => s("Liste de choix, une réponse"),
					Criterion::CHOICE_MULTIPLE => s("Liste de choix, plusieurs réponses possibles"),
					Criterion::BOOLEAN => s("Oui / non"),
					Criterion::TEXT => s("Texte"),
					Criterion::PHOTO => s("Photo"),
				];
				$d->values = $values;
				// Le champ est rendu par `Closure::call()` sur le describer, où `self` ne désigne plus cette classe.
				$d->field = fn(\util\FormUi $form, Criterion $e) => $form->radios('type', CriterionUi::getTypeChoices(), $e['type'], ['columns' => 1, 'required' => TRUE]);
				break;

			case 'unit' :
				$d->placeholder = s("kg, jours, fruits par pied…");
				break;

			case 'yieldBasis' :
				$d->values = [
					Criterion::SQUARE_METER => s("en kg par m²"),
					Criterion::PLANT => s("en kg par plant"),
				];
				$d->field = fn(\util\FormUi $form, Criterion $e) => $form->radios('yieldBasis', CriterionUi::getYieldBases($e['trial']), $e['yieldBasis'], ['columns' => 1, 'required' => TRUE]);
				break;

			case 'hasNote' :
			case 'hasPhotos' :
				$d->field = 'yesNo';
				break;

		}

		return $d;

	}

}
?>
