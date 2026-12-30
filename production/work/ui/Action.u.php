<?php
namespace work;

class ActionUi {

	public function __construct() {
		\Asset::css('structure', 'action.css');
	}

	public static function getCircle(Action $eAction): string {

		$eAction->expects(['color']);

		\Asset::css('structure', 'action.css');

		return '<span class="action-circle" style="background-color: '.$eAction['color'].'"></span>';

	}

	public static function getShort(Action $eAction): string {

		$eAction->expects(['short', 'name']);

		return encode($eAction['short'] ?? strtoupper(mb_substr($eAction['name'], 0, 1)));

	}

	public static function getPanelHeader(Action $eAction): string {

		return self::getCircle($eAction, '2rem').'  '.encode($eAction['name']);

	}

	public static function text(\sequence\Flow|\series\Task $e, \Collection $cActionMain = new \Collection()): string {

		if($e instanceof \sequence\Flow) {

			$e['variety'] = new \plant\Variety();

			$e->expects(['sequence']);

		} else {
			$e->expects(['series']);
		}

		$e->expects([
			'plant',
			'action' => ['name'],
			'variety',
			'description'
		]);

		$ePlant = $e['plant'];

		$eAction = $e['action'];
		$eAction->expects(['name']);

		\Asset::css('structure', 'action.css');

		$h = '<span class="action-text">';

		if($ePlant->empty()) {

			$h .= encode($eAction['name']);

			if(
				($e instanceof \series\Task and $e['series']->notEmpty()) or
				($e instanceof \sequence\Flow and $e['sequence']->notEmpty())
			) {
				$h .= ' <span class="action-name">'.s("PARTAGÉ").'</span>';
			}

		} else {

			$ePlant->expects(['name']);

			$plant = '<span class="action-name">'.encode($ePlant['name']).'</span>';

			if($cActionMain->notEmpty()) {
				$plant .= ' '.\sequence\CropUi::start($e instanceof \series\Task ? $e['cultivation'] : $e['crop'], $cActionMain).' ';
			}

			$arguments = [
				'action' => encode($eAction['name']),
				'plant' => $plant
			];

			if($eAction['fqn'] === 'other') {

				if($e['description'] === NULL) {
					$h .= s("{action} de {plant}", $arguments);
				} else {
					$h .= $arguments['plant'];
				}

			} else {
				$h .= s("{action} de {plant}", $arguments);
			}

		}

		$h .= '</span>';

		return $h;

	}

	public function getManageTitle(\structure\Structure $eStructure): string {

		return \main\DesignUi::getPageHeader(
			s("Interventions"),
			back: \structure\StructureUi::urlSettingsProduction($eStructure),
			create: \main\DesignUi::getCreateButton('/work/action:create?structure='.$eStructure['id'], s("Nouvelle action"))
		);

	}

	public function getManage(\structure\Structure $eStructure, array $actions, \Collection $cAction, \Collection $cCategory, \Search $search): string {

		$h = '';

		if($actions[Action::INACTIVE] > 0) {

			$tabs = '<a href="/work/action:manage?structure='.$eStructure['id'].'&status='.Action::ACTIVE.'" class="tab-item '.($search->get('status') === Action::ACTIVE ? 'selected' : '').'"><span><span class="tab-item-name">'.s("Interventions actives").'</span> '.\main\DesignUi::getCounter($actions[Action::ACTIVE], 'solid').'</span></a>';
			$tabs .= '<a href="/work/action:manage?structure='.$eStructure['id'].'&status='.Action::INACTIVE.'" class="tab-item '.($search->get('status') === Action::INACTIVE ? 'selected' : '').'"><span><span class="tab-item-name">'.s("Interventions désactivées").'</span> '.\main\DesignUi::getCounter($actions[Action::INACTIVE], 'solid').'</span></a>';

			$h .= \main\DesignUi::getPageTabs($tabs, fold: TRUE);

		}

		$linkCategories = '<a href="/work/category:manage?structure='.$eStructure['id'].'" class="btn btn-outline-primary">'.s("Personnaliser les catégories").'</a>';

		$h .= '<div class="util-block-info hide-sm-down">';
			$h .= '<div class="util-block-info-text">';
			$h .= '<p>';
				$h .= s("Plusieurs interventions sont activées par défaut et ne peuvent pas être modifiées ou supprimées, mais vous pouvez en ajouter d'autres afin de refléter fidèlement votre contexte de production.").' ';
				if($cCategory->count() === 1) {
					$h .= s("Vous avez classé toutes les interventions dans une seule catégorie, nommée {value}.", '<u>'.encode($cCategory->first()['name']).'</u>');
				} else {
					$h .= s("Les interventions sont classées en plusieurs catégories distinctes : {list}.", ['list' => implode(', ', array_map(fn($value) => '<u>'.encode($value).'</u>', $cCategory->getColumn('name')))]);
				}
				$h .= '</p>';
			$h .= '</div>';
			$h .= '<div class="util-block-info-actions">'.$linkCategories.'</div>';
		$h .= '</div>';

		$h .= '<div class="hide-md-up mb-1">'.$linkCategories.'</div>'; // le bouton de l'encart, seul : aucune variante du socle ne retire le cadre et l'icône d'un util-block-info

		$methodHelp = $cAction->contains(fn($eAction) => $eAction['cMethod']->notEmpty()) ? '' : '&help';

		$h .= '<table class="util-table-stack util-list-cards action-manage">';
			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th colspan="2">'.s("Nom").'</th>';
					$h .= '<th>'.s("Catégories").'</th>';
					$h .= '<th>'.s("Méthodes de travail").'</th>';
					$h .= '<th class="text-end">'.s("Utilisations").'</th>';
					$h .= '<th></th>';
				$h .= '</tr>';
			$h .= '</thead>';

			Method::setQuickAttribute('structure', $eStructure['id']);

			$h .= '<tbody>';

			foreach($cAction as $eAction) {

				$uses = $eAction['tasks'] + $eAction['flows'];

				$categories = array_map(function($category) use($cCategory) {
					return encode($cCategory[$category]['name']);
				}, $eAction['categories']);

				$urlUpdate = '/work/action:update?structure='.$eStructure['id'].'&id='.$eAction['id'];
				$urlMethod = '/work/method:create?structure='.$eStructure['id'].'&action='.$eAction['id'].$methodHelp;
				$urlTasks = ($eAction['tasks'] !== NULL) ? '/series/analyze:tasks?id='.$eStructure['id'].'&action='.$eAction['id'] : NULL;
				$favorite = 'data-ajax="/work/action:doUpdateFavorite" post-structure="'.$eStructure['id'].'" post-id="'.$eAction['id'].'" post-favorite="'.($eAction['favorite'] ? 0 : 1).'"';

				$h .= '<tr class="util-table-row-open util-table-stack-lead">';
					$h .= '<td class="util-list-subject">';
						$h .= '<span class="util-table-stack-table-only">'.\work\ActionUi::getCircle($eAction).'</span>';
						$h .= encode($eAction['name']);
					$h .= '</td>';
					// Au téléphone, la pastille a sa cellule, et les deux rangées s'alignent sur le nom : le socle ne cale au bord du
					// rang qu'une cellule entière (`util-table-stack-lead-cell`), et celle du bureau est dans la cellule du nom.
					// Elle suit celle du nom, qui garde au bureau le retrait du bord (`tr > *:first-child`, reboot.css).
					$h .= '<td class="util-table-stack-lead-cell util-table-stack-card-only">'.\work\ActionUi::getCircle($eAction).'</td>';
					// Au téléphone, seule l'étoile d'un favori se montre : son geste est dans le menu du rang
					$h .= '<td class="td-min-content action-manage-favorite'.($eAction['favorite'] ? '' : ' util-table-stack-table-only').'">';
						$h .= '<a '.$favorite.' class="util-table-row-name">'.\Asset::icon($eAction['favorite'] ? 'star-fill' : 'star').'</a>';
					$h .= '</td>';
					$h .= '<td class="util-table-stack-block util-table-stack-muted action-manage-details">';
						$h .= implode('<span class="util-table-stack-card-only">, </span><br class="util-table-stack-table-only"/>', $categories);
						$h .= $this->getManageDetails($uses, $eAction['cMethod']);
					$h .= '</td>';
					$h .= '<td class="util-table-stack-table-only" style="max-width: 25rem">';
						$h .= '<div class="action-manage-methods">';
							foreach($eAction['cMethod'] as $eMethod) {
								$h .= '<a data-dropdown="bottom-start" class="dropdown-toggle btn btn-sm btn-outline-primary">'.encode($eMethod['name']).'</a> ';
								$h .= '<div class="dropdown-list">';
									$h .= '<div class="dropdown-title">'.encode($eMethod['name']).'</div>';
									$h .= $this->getMethodItems($eStructure, $eMethod);
								$h .= '</div>';
							}
							$h .= '<a href="'.$urlMethod.'" class="btn btn-only-icon btn-sm btn-outline-primary">'.\Asset::icon('plus').'</a>';
						$h .= '</div>';
					$h .= '</td>';
					$h .= '<td class="text-end util-table-stack-table-only">';
						if($urlTasks !== NULL) {
							$h .= '<a href="'.$urlTasks.'">'.$uses.'</a>';
						} else {
							$h .= '/';
						}
					$h .= '</td>';

					$h .= \main\DesignUi::getListSwipe(
						\main\DesignUi::getListSwipeAction('plus', s("Méthode"), 'success', 'href="'.$urlMethod.'"').
						\main\DesignUi::getListSwipeAction('pencil', s("Modifier"), 'secondary', 'href="'.$urlUpdate.'"')
					);

					$h .= '<td class="text-end util-table-stack-action" style="white-space: nowrap">';

						$items = '<a href="'.$urlUpdate.'" class="dropdown-item">'.s("Modifier l'intervention").'</a>';
						$items .= '<a href="'.$urlMethod.'" class="dropdown-item">'.s("Ajouter une méthode de travail").'</a>';

						$items .= '<div class="hide-md-up">'; // les gestes que le bureau pose sur l'étoile, sur le compte et sur chaque méthode : le CSS n'en fait pas des entrées de la roue

							if($urlTasks !== NULL) {
								$items .= '<a href="'.$urlTasks.'" class="dropdown-item">'.s("Voir les interventions").'</a>';
							}

							$items .= '<a '.$favorite.' class="dropdown-item">'.($eAction['favorite'] ? s("Retirer des favoris") : s("Ajouter aux favoris")).'</a>';

							if($eAction['cMethod']->notEmpty()) {

								$items .= '<div class="dropdown-divider"></div>';

								foreach($eAction['cMethod'] as $eMethod) {
									$items .= '<button type="button" class="dropdown-item dropdown-item-group" data-dropdown-keep '.attr('onclick', 'this.classList.toggle("dropdown-item-group-open")').'>';
										$items .= encode($eMethod['name']).' <span class="dropdown-item-group-chevron">'.\Asset::icon('chevron-down').'</span>';
									$items .= '</button>';
									$items .= '<div class="dropdown-item-group-items">'.$this->getMethodItems($eStructure, $eMethod).'</div>';
								}

							}

						$items .= '</div>';

						if($eAction->isProtected() === FALSE) {

							$items .= '<div class="dropdown-divider"></div>';

							if($uses === 0) {

								$items .= '<a data-ajax="/work/action:doDelete" data-confirm="'.s("Supprimer cette intervention ?").'" post-structure="'.$eStructure['id'].'" post-id="'.$eAction['id'].'" class="dropdown-item">';
									$items .= s("Supprimer l'intervention");
								$items .= '</a>';

							} else {

								$items .= match($eAction['status']) {
									Action::ACTIVE => '<a data-ajax="/work/action:doUpdateStatus" post-structure="'.$eStructure['id'].'" post-id="'.$eAction['id'].'" post-status="'.Action::INACTIVE.'" data-confirm="'.s("Désactiver cette intervention ?").'" post-id="'.$eAction['id'].'" class="dropdown-item">'.s("Désactiver l'intervention").'</a>',
									Action::INACTIVE => '<a data-ajax="/work/action:doUpdateStatus" post-structure="'.$eStructure['id'].'" post-id="'.$eAction['id'].'" post-status="'.Action::ACTIVE.'" post-id="'.$eAction['id'].'" class="dropdown-item">'.s("Réactiver l'intervention").'</a>'
								};
							}

						}

						$h .= \main\DesignUi::getGear($items, encode($eAction['name']), rowMenu: TRUE);

					$h .= '</td>';
				$h .= '</tr>';

			}

			$h .= '</tbody>';

		$h .= '</table>';

		return $h;

	}

	/**
	 * Ce que la seconde rangée du téléphone dit après les catégories, et que le bureau range dans deux colonnes : le
	 * CSS ne fait pas une phrase de plusieurs cellules.
	 */
	protected function getManageDetails(int $uses, \Collection $cMethod): string {

		$details = [];

		if($uses > 0) {
			$details[] = '<span class="util-unit">'.p("{value} utilisation", "{value} utilisations", $uses).'</span>';
		}

		// Une méthode dit son nom ; plusieurs se comptent, et le menu du rang les nomme
		if($cMethod->count() === 1) {
			$details[] = encode($cMethod->first()['name']);
		} else if($cMethod->count() > 1) {
			$details[] = '<span class="util-unit">'.p("{value} méthode de travail", "{value} méthodes de travail", $cMethod->count()).'</span>';
		}

		// Le point reste au bout de la ligne quand la rangée se replie
		return ($details === []) ? '' : '<span class="util-table-stack-card-only">&nbsp;· '.implode('&nbsp;· ', $details).'</span>';

	}

	protected function getMethodItems(\structure\Structure $eStructure, Method $eMethod): string {

		$h = '<a class="dropdown-item" '.$eMethod->getQuickAttributes('name').'>'.s("Renommer la méthode").'</a>';

		$h .= '<div class="dropdown-divider"></div>';

		$h .= '<a data-ajax="/work/method:doDelete" data-confirm="'.s("Supprimer définitivement cette méthode ?").'" post-structure="'.$eStructure['id'].'" post-id="'.$eMethod['id'].'" class="dropdown-item">'.s("Supprimer la méthode").'</a>';

		return $h;

	}

	public function create(\structure\Structure $eStructure, \Collection $cCategory): \Panel {

		$eAction = new Action([
			'cCategory' => $cCategory
		]);

		$form = new \util\FormUi();

		$h = $form->openAjax('/work/action:doCreate');

			$h .= $form->asteriskInfo();

			$h .= $form->hidden('structure', $eStructure['id']);
			$h .= $form->dynamicGroups($eAction, ['name*', 'categories*', 'color']);
			$h .= $form->group(
				content: $form->submit(s("Ajouter"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-action-create',
			title: s("Ajouter un nouveau type d'intervention"),
			body: $h,
			close: 'reload'
		);

	}

	public function update(Action $eAction): \Panel {

		$eAction->expects(['id', 'fqn', 'cCategory']);

		$form = new \util\FormUi();

		$h = $form->openAjax('/work/action:doUpdate');

			$h .= $form->hidden('structure', $eAction['structure']);
			$h .= $form->hidden('id', $eAction['id']);

			if($eAction->isProtected() === FALSE) {
				$properties = ['name', 'categories', 'favorite', 'color'];
			} else {
				$properties = ['name', 'favorite', 'color'];
			}

			$h .= $form->dynamicGroups($eAction, $properties);
			$h .= '<div class="util-block action-update-cultivation">';
				$h .= $form->group(content: '<h3>'.s("Paramétrage avancé").'</h3>');
				$h .= $form->dynamicGroup($eAction, 'pace');
				if($eAction->isProtected() === FALSE) {
					$h .= $form->dynamicGroup($eAction, 'soil');
				}
			$h .= '</div>';
			$h .= $form->group(
				content: $form->submit(s("Enregistrer"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-action-update',
			title: s("Modifier une intervention"),
			body: $h,
			close: 'reload'
		);

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Action::model()->describer($property, [
			'name' => s("Nom de l'intervention"),
			'short' => s("Raccourci du nom de l'intervention"),
			'fqn' => s("Nom qualifié"),
			'favorite' => s("Favori").'  '.\Asset::icon('star-fill'),
			'color' => s("Couleur"),
			'categories' => s("Catégories"),
			'pace' => s("Calcul de la productivité de l'intervention"),
			'soil' => s("Tenir compte de cette intervention pour calculer le début ou la fin de l'assolement des séries"),
			'series' => s("Activer cette intervention dans les séries")
		]);

		switch($property) {

			case 'categories' :
				$d->field = function(\util\FormUi $form, Action $e) {

					$cCategory = $e['cCategory'] ?? $e->expects(['cCategory']);

					$h = $form->checkboxes('categories[]', $cCategory, $e['categories'] ?? [], attributes: [
							'all' => TRUE,
							'callbackCheckboxAttributes' => fn($eCategory) => [
								'data-fqn' => $eCategory['fqn'],
							],
							// Le nom d'une catégorie est saisi : il s'écrit encodé, la liste le poserait tel quel.
							'callbackCheckboxContent' => fn(Category $eCategory) => encode($eCategory['name'])
						]);

					return $h;

				};
				$d->required = TRUE;
				break;

			case 'pace' :
				$d->values = [
					Action::BY_AREA => s("En fonction de la surface cultivée"),
					Action::BY_HARVEST => s("En fonction de la quantité récoltée"),
					Action::BY_PLANT => s("En fonction du nombre de plants"),
				];
				$d->placeholder = s("Non pertinent");
				$d->labelAfter = \util\FormUi::info(s("La productivité n'est calculée que pour les interventions réalisées au sein d'une série."));
				break;

			case 'soil' :
				$d->field = 'yesNo';
				$d->after = \util\FormUi::info(s("Si vous modifiez ce paramètre, seuls les plans d'assolement des saisons {value} et suivantes seront mis à jour.", \Clock::year()));
				break;

			case 'favorite' :
				$d->field = 'yesNo';
				$d->labelAfter = \util\FormUi::info(s("Les interventions en favori apparaissent en premier dans le planning."));
				break;

			case 'short' :
				$d->after = \util\FormUi::info(s("Une seule lettre affichée dans le plan d'assolement, réfléchissez bien !"));
				$d->default = fn($e) => $e['short'] ?? mb_substr($e['name'], 0, 1);
				break;

			case 'color' :
				$d->attributes['emptyColor'] = new ActionModel()->getDefaultValue('color');
				break;

		}

		return $d;

	}


}
?>
