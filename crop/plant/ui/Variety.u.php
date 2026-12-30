<?php
namespace plant;

class VarietyUi {

	/**
	 * 'value' porte le nom et non l'identifiant : faute de conteneur d'items, le
	 * widget recopie 'value' dans le champ visible. L'identifiant voyage dans 'id',
	 * que le widget transmet tel quel dans l'événement de sélection.
	 */
	public static function getAutocomplete(Variety|\reference\PlantVariety $eVariety): array {

		return [
			'value' => $eVariety['name'],
			'itemHtml' => '<div>'.encode($eVariety['name']).'</div>',
			'itemText' => $eVariety['name'],
			'id' => $eVariety['id'],
		];

	}

	/**
	 * 'value' porte le nom tapé : c'est lui que le widget recopie dans le champ, et lui que le
	 * javascript envoie à la création. L'identifiant 'new' dit au formulaire qu'il n'existe pas.
	 */
	public static function getAutocompleteValidate(string $name): array {

		return [
			'class' => 'autocomplete-link',
			'value' => $name,
			'itemHtml' => \Asset::icon('plus-circle').'<div>'.s("Créer « {value} »", encode($name)).'</div>',
			'itemText' => $name,
			'id' => 'new',
		];

	}

	public static function getAutocompleteTitle(string $title): array {

		return [
			'type' => 'title',
			'itemHtml' => '<div>'.encode($title).'</div>',
			'itemText' => $title,
		];

	}

	public static function getSeedsWeight1000(Variety $e, int $seeds): ?string {

		if($e['weightSeed1000'] === NULL) {
			return NULL;
		}

		$weight = ($seeds / 1000 * $e['weightSeed1000']);

		if($weight > 1000) {
			return \product\UnitUi::getValue(ceil($weight / 100) / 10, 'kg', short: TRUE);
		} else if($weight >= 10) {
			return \product\UnitUi::getValue(ceil($weight), 'gram', short: TRUE);
		} else if($weight >= 1) {
			return \product\UnitUi::getValue(ceil($weight * 10) / 10, 'gram', short: TRUE);
		} else {
			return \product\UnitUi::getValue(ceil($weight * 100) / 100, 'gram', short: TRUE);
		}

	}

	public static function getPlantsWeight(Variety $e, int $plants): ?string {

		if($e['plant'] === NULL) {
			return NULL;
		}

		$weight = ($plants / $e['numberPlantKilogram']);

		return \product\UnitUi::getValue(ceil($weight * 10) / 10, 'kg', short: TRUE);

	}

	/**
	 * `$oepp` vient de `VarietyLib::getOeppReference()` : la culture du référentiel de l'espèce et de chaque variété.
	 */
	public function displayByPlant(\structure\Structure $eStructure, Plant $ePlant, \Collection $cVariety, array $oepp): \Panel {

		$h = '';

		if($cVariety->empty()) {
			$h .= \main\DesignUi::getEmpty(s("Vous n'avez pas encore ajouté de variété pour cette espèce."));
			if($eStructure->canManage()) {

				$h .= '<h4>'.s("Ajouter une variété").'</h4>';


				$eVariety = new Variety([
					'structure' => $eStructure,
					'plant' => $ePlant,
					'oeppInherited' => $oepp['plant'][$ePlant['id']],
				]);


				$h .= $this->createForm($eVariety, 'inline');

			}
		} else {

			if($eStructure->canManage()) {
				$h .= '<div class="text-end mb-1">';
					$h .= '<a href="/plant/variety:create?structure='.$eStructure['id'].'&plant='.$ePlant['id'].'" class="btn btn-primary">'.\Asset::icon('plus-circle').' '.s("Nouvelle variété").'</a>';
				$h .= '</div>';
			}

			Variety::setQuickAttribute('structure', $eStructure['id']);

			// Au téléphone, la tête ne sert qu'à nommer le poids, qui finit la première rangée de chaque variété
			$hasWeight = $cVariety->match(fn($eVariety) => (bool)$eVariety['weightSeed1000']);

			$h .= '<table class="util-table-stack '.($hasWeight ? 'util-table-stack-headed ' : '').'util-list-cards util-table-stack-bands">';
				$h .= '<thead>';
					$h .= '<tr>';
						$h .= '<th class="util-table-stack-headed-subject util-table-stack-card-only">'.s("Variété").'</th>';
						$h .= '<th class="text-end util-table-stack-card-only">'.self::p('weightSeed1000')->label.'</th>';
						$h .= '<th class="util-table-stack-table-only">'.s("Nom").'</th>';
						$h .= '<th class="util-table-stack-table-only">'.s("Fournisseur<br/>de semences").'</th>';
						$h .= '<th class="util-table-stack-table-only">'.s("Fournisseur<br/>de plants").'</th>';
						$h .= '<th class="util-table-stack-table-only">'.s("Semences<br/>Poids pour 1000").'</th>';
						$h .= '<th class="util-table-stack-table-only">'.s("Plants<br/>Nombre pour 1 kg").'</th>';
						$h .= '<th class="util-table-stack-table-only">'.s("Culture au registre<br/>phytosanitaire").'</th>';
						$h .= '<th'.($eStructure->canManage() ? '' : ' class="util-table-stack-table-only"').'></th>';
					$h .= '</tr>';
				$h .= '</thead>';

				$h .= '<tbody>';

				foreach($cVariety as $eVariety) {

					$supplierSeed = $eVariety['supplierSeed']->empty() ? \util\TextUi::none() : encode($eVariety['supplierSeed']['name']);
					$supplierPlant = $eVariety['supplierPlant']->empty() ? \util\TextUi::none() : encode($eVariety['supplierPlant']['name']);
					$culture = $eVariety['oepp'] ?? $oepp['variety'][$eVariety['id']] ?? $oepp['plant'][$ePlant['id']];
					$urlUpdate = '/plant/variety:update?structure='.$eStructure['id'].'&id='.$eVariety['id'];
					$measures = self::getMeasures($eVariety, ($culture === $oepp['plant'][$ePlant['id']]) ? NULL : $culture);

					$h .= '<tr'.($eStructure->canManage() ? ' class="util-table-row-open"' : '').'>';
						$h .= '<td class="util-list-subject">';
							$h .= encode($eVariety['name']);
						$h .= '</td>';
						if($eVariety['weightSeed1000']) {
							$h .= '<td class="util-table-stack-action util-table-stack-action-text util-table-stack-card-only">'.\product\UnitUi::getValue($eVariety['weightSeed1000'], 'gram', short: TRUE).'</td>';
						}
						// Au téléphone, une seule rangée sous le nom, coupée quand le rang ouvre la modification, où tout se lit
						if($measures !== '') {
							$h .= '<td class="util-table-stack-block util-table-stack-card-only util-annotation'.($eStructure->canManage() ? ' util-text-ellipsis' : '').'">'.$measures.'</td>';
						}
						$h .= '<td class="util-table-stack-table-only">';
							$h .= $eVariety->quick('supplierSeed', $supplierSeed);
						$h .= '</td>';
						$h .= '<td class="util-table-stack-table-only">';
							$h .= $eVariety->quick('supplierPlant', $supplierPlant);
						$h .= '</td>';
						$h .= '<td class="util-table-stack-table-only">';
							$h .= $eVariety->quick('weightSeed1000', $eVariety['weightSeed1000'] ? \product\UnitUi::getValue($eVariety['weightSeed1000'], 'gram') : \util\TextUi::none());
						$h .= '</td>';
						$h .= '<td class="util-table-stack-table-only">';
							$h .= $eVariety->quick('numberPlantKilogram', $eVariety['numberPlantKilogram'] ? $eVariety['numberPlantKilogram'] : \util\TextUi::none());
						$h .= '</td>';
						$h .= '<td class="util-table-stack-table-only">';
							// Hors référentiel, le registre sort le nom de l'espèce (`TreatmentLib::getCrops()`).
							$h .= ($culture === NULL) ? s("{value}, hors référentiel", ['value' => encode($ePlant['name'])]) : encode(\reference\OeppLib::CULTURES[$culture][0]);
						$h .= '</td>';
						if($eStructure->canManage()) {
							$h .= '<td class="util-table-stack-action util-table-stack-card-only"><a href="'.$urlUpdate.'">'.\Asset::icon('pencil').'</a></td>';
						}
						$h .= '<td class="text-end util-table-stack-table-only">';
							if($eStructure->canManage()) {
								$h .= '<a href="'.$urlUpdate.'" class="btn btn-only-icon btn-color-primary">';
									$h .= \Asset::icon('gear-fill');
								$h .= '</a> ';
								$h .= '<a data-ajax="/plant/variety:doDelete" data-confirm="'.s("Supprimer cette variété ?").'" post-structure="'.$eStructure['id'].'" post-id="'.$eVariety['id'].'" class="btn btn-only-icon btn-outline-primary">';
									$h .= \Asset::icon('trash-fill');
								$h .= '</a>';
							}
						$h .= '</td>';
					$h .= '</tr>';
				}
				$h .= '</tbody>';
			$h .= '</table>';

		}

		return new \Panel(
			id: 'panel-variety-list',
			title: s("Les variétés"),
			subTitle: PlantUi::getPanelHeader($ePlant),
			body: $h,
			close: 'reload'
		);

	}

	/**
	 * Ce qu'une variété montre sous son nom au téléphone, à la place des colonnes du bureau : ses seules valeurs
	 * renseignées, hors son poids, qui finit la première rangée. Le nombre de plants passe devant les fournisseurs, dont
	 * un nom long le couperait. `$culture` est le code de sa culture au registre, NULL quand elle a celle de l'espèce.
	 */
	protected static function getMeasures(Variety $eVariety, ?int $culture): string {

		$measures = [];

		if($eVariety['numberPlantKilogram']) {
			$measures[] = \util\TextUi::nonBreaking(p("{value} plant au kg", "{value} plants au kg", $eVariety['numberPlantKilogram']));
		}

		$seed = $eVariety['supplierSeed'];
		$plant = $eVariety['supplierPlant'];

		if(
			$seed->notEmpty() and
			$seed->is($plant)
		) {
			$measures[] = s("{value} en semences et plants", encode($seed['name']));
		} else {

			if($seed->notEmpty()) {
				$measures[] = encode($seed['name']);
			}

			if($plant->notEmpty()) {
				$measures[] = s("{value} en plants", encode($plant['name']));
			}

		}

		if($culture !== NULL) {
			$measures[] = s("{value} au registre phytosanitaire", encode(\reference\OeppLib::CULTURES[$culture][0]));
		}

		return implode(' · ', $measures);

	}

	public function create(Variety $eVariety): \Panel {

		return new \Panel(
			id: 'panel-variety-create',
			title: s("Ajouter une variété"),
			body: $this->createForm($eVariety, 'panel'),
			close: 'reload'
		);

	}

	protected function createForm(Variety $eVariety, string $origin): string {

		$form = new \util\FormUi();

		$h = $form->openAjax('/plant/variety:doCreate', ['data-ajax-origin' => $origin]);

			$h .= $form->hidden('structure', $eVariety['structure']);
			$h .= $form->hidden('plant', $eVariety['plant']);

			$h .= $form->group(
				s("Espèce"),
				$form->fake($eVariety['plant']['name'])
			);
			$h .= $form->dynamicGroups($eVariety, ['name', 'oepp', 'supplierSeed', 'supplierPlant', 'weightSeed1000', 'numberPlantKilogram']);

			$h .= $form->group(
				content: $form->submit(s("Ajouter"))
			);

		$h .= $form->close();

		return $h;

	}

	public function update(Variety $eVariety): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/plant/variety:doUpdate');

			$h .= $form->hidden('structure', $eVariety['structure']);
			$h .= $form->hidden('id', $eVariety['id']);

			$h .= $form->group(
				s("Espèce"),
				$form->fake($eVariety['plant']['name'])
			);

			$h .= $form->dynamicGroups($eVariety, ['name', 'oepp', 'supplierSeed', 'supplierPlant', 'weightSeed1000', 'numberPlantKilogram', 'stock']);

			// La suppression de la liste du bureau, rendue ici pour le seul téléphone, où le rang n'ouvre que ce panneau.
			$delete = '<a data-ajax="/plant/variety:doDelete" data-ajax-origin="panel" data-confirm="'.s("Supprimer cette variété ?").'" post-structure="'.$eVariety['structure']['id'].'" post-id="'.$eVariety['id'].'" class="btn btn-outline-primary hide-md-up">'.s("Supprimer").'</a>';

			$h .= $form->group(
				content: \main\DesignUi::getActionBar($form->submit(s("Enregistrer")), $delete)
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-variety-update',
			title: s("Modifier une variété de la ferme"),
			body: $h,
			close: 'reload'
		);

	}

	/**
	 * Describe properties
	 */
	public static function p(string $property): \PropertyDescriber {

		$d = Variety::model()->describer($property, [
			'fqn' => s("Nom qualifié"),
			'name' => s("Nom"),
			'oepp' => s("Culture au registre phytosanitaire"),
			'plant' => s("Espèce"),
			'structure' => s("Ferme"),
			'supplierSeed' => s("Fournisseur de semences pour cette variété"),
			'supplierPlant' => s("Fournisseur de plants pour cette variété"),
			'weightSeed1000' => s("Poids pour 1000 graines"),
			'numberPlantKilogram' => s("Nombre de plants pour 1 kg"),
			'stock' => s("Semences en stock"),
			'ratingOverall' => s("Note globale"),
			'ratingComment' => s("Commentaire"),
		]);

		// La feuille de modification rapide nomme la variété (`main\QuickSheetUi::resolve()`)
		$d->quickTitle = fn(Variety $e) => $e['name'];

		switch($property) {

			case 'ratingComment' :
				$d->attributes = ['placeholder' => s("Les observations que vous voulez partager sur cette variété")];
				break;

			case 'supplierSeed' :
			case 'supplierPlant' :
				$d->autocompleteBody = function(\util\FormUi $form, Variety $e) {
					$e->expects(['structure']);
					return [
						'structure' => $e['structure']['id'],
						'new' => TRUE
					];
				};
				new \work\SupplierUi()->query($d);
				break;

			// Le registre phytosanitaire nomme la culture traitée par le référentiel du ministère. Sans choix, la variété garde
			// celle de sa variété du référentiel ou de son espèce (`VarietyLib::getOeppInherited()`), que l'option vide nomme.
			case 'oepp' :
				$d->field = 'select';
				$d->values = array_map(fn(array $culture) => $culture[0], \reference\OeppLib::CULTURES);
				asort($d->values);
				$d->placeholder = function(Variety $e) {
					$e->expects(['plant', 'oeppInherited']);
					return ($e['oeppInherited'] === NULL) ?
						s("{value}, hors référentiel", ['value' => encode($e['plant']['name'])]) :
						s("{value}, par défaut", ['value' => encode(\reference\OeppLib::CULTURES[$e['oeppInherited']][0])]);
				};
				break;

			case 'weightSeed1000' :
				$d->unit = s("gramme(s)");
				$d->after = \util\FormUi::info(s("Adapté pour les graines"));
				break;

			case 'numberPlantKilogram' :
				$d->unit = s("plant(s)");
				$d->after = \util\FormUi::info(s("Adapté pour les tubercules ou bulbes"));
				break;

			// Le stock se range en graines. Le choix de l'unité n'apparaît que si la
			// variété porte un poids de mille graines, faute de quoi les grammes ne
			// se convertiraient pas.
			case 'stock' :

				\Asset::js('plant', 'variety.js');

				// Le champ porte tantôt des graines, tantôt des grammes : un pas entier,
				// déduit de la colonne, ferait refuser un demi-gramme au navigateur, avant
				// même que la conversion ait lieu.
				$d->attributes = ['step' => 'any'];

				$d->append = fn(\util\FormUi $form, Variety $e) => (
					$e['weightSeed1000'] === NULL ?
						$form->addon(s("graine(s)")) :
						$form->select('unit', [
							Variety::UNIT_SEED => s("graine(s)"),
							Variety::UNIT_GRAM => s("gramme(s)")
						], Variety::UNIT_SEED, [
							'required' => TRUE,
							'data-unit' => Variety::UNIT_SEED,
							'data-weight' => $e['weightSeed1000'],
							'onchange' => 'PlantVariety.convertStock(this)'
						])
				);

				$d->after = fn(\util\FormUi $form, Variety $e) => (
					$e['weightSeed1000'] === NULL ?
						'' :
						\util\FormUi::info(s("1 000 graines de cette variété pèsent {weight}.", ['weight' => self::getSeedsWeight1000($e, 1000)]))
				);
				break;

		}

		return $d;

	}

}
?>
