<?php
namespace trial;

class VarietyUi {

	public function __construct() {

		\Asset::css('trial', 'trial.css');
		\Asset::js('trial', 'trial.js');

	}

	/**
	 * Les variétés de l'essai, rangées à la poignée tant qu'il se prépare, et le champ d'ajout en
	 * dernière ligne tant qu'il reste de la place.
	 *
	 * Au téléphone, un rang ouvre le menu de sa roue. Rien n'y glisse : le menu n'a que « Renommer » et le retrait.
	 */
	public function getList(Trial $eTrial, \Collection $cVariety): string {

		$compose = $eTrial->assertCompose();

		$h = '<div id="trial-varieties">';

			$h .= \main\DesignUi::getTitle('h3', s("Variétés"));

			if($cVariety->empty() and $compose === FALSE) {
				$h .= \main\DesignUi::getBlockEmpty(s("Aucune variété dans cet essai"));
				$h .= '</div>';
				return $h;
			}

			if($compose) {
				$attributes = ' '.\main\SortUi::getAttributes('/trial/trial:doUpdateVarietyPositions').' post-id="'.$eTrial['id'].'"';
			} else {
				$attributes = '';
			}

			$h .= '<div class="util-table util-table-middle util-table-stack util-table-stack-compact util-list-cards trial-table-varieties'.($compose ? ' trial-table-sortable' : '').'"'.$attributes.'>';

				$h .= '<div class="util-table-head">'.($compose ? '<div></div>' : '').'<div>'.s("Variété").'</div><div></div></div>';

				foreach($cVariety as $eVariety) {

					$h .= '<div class="util-table-row'.($compose ? ' util-table-row-open util-table-stack-lead' : '').'" data-sort-id="'.$eVariety['id'].'">';
						if($compose) {
							$h .= '<div class="util-table-stack-lead-cell">'.\main\DesignUi::getDragHandle().'</div>';
						}
						$h .= '<div><span data-sort-number>'.($eVariety['position'] + 1).'</span>. '.encode($eVariety['name']).($eVariety->isFree() ? ' <span class="badge badge-neutral badge-text-sm-down">'.s("Nom libre").'</span>' : '').'</div>';
						$h .= '<div class="text-end util-table-stack-action">'.($compose ? $this->getGear($eVariety) : '').'</div>';
					$h .= '</div>';

				}

				if($eTrial->assertCreateVariety()) {
					$h .= $this->getCreate($eTrial);
				}

			$h .= '</div>';

			// Ce qui ferme l'ajout se dit à la place de la ligne qu'il retire.
			if($compose and $eTrial->acceptCreateVariety() === FALSE) {
				$h .= '<p class="util-annotation">';
					$h .= ($eTrial['plant']['status'] === \reference\Plant::ACTIVE) ?
						s("Un essai compte {value} variétés au plus.", TrialSetting::VARIETIES_MAX) :
						AlertUi::getError('Variety::plant.missing', []);
				$h .= '</p>';
			}

		$h .= '</div>';

		return $h;

	}

	protected function getGear(Variety $eVariety): string {

		$items = '<a href="/trial/variety:update?id='.$eVariety['id'].'" class="dropdown-item">'.s("Renommer").'</a>';
		$items .= '<div class="dropdown-divider"></div>';
		$items .= '<a data-ajax="/trial/variety:doDelete" post-id="'.$eVariety['id'].'" data-confirm="'.encode(s("Retirer cette variété de l'essai ?")).'" class="dropdown-item">'.s("Retirer de l'essai").'</a>';

		return \main\DesignUi::getGear($items, encode($eVariety['name']), rowMenu: TRUE);

	}

	// Une variété choisie s'ajoute seule, un nom libre par Entrée (`TrialVarietyForm`).
	protected function getCreate(Trial $eTrial): string {

		$form = new \util\FormUi();

		$eVariety = new Variety([
			'trial' => $eTrial
		]);

		$h = $form->openAjax('/trial/variety:doCreate', ['id' => 'trial-variety-create', 'class' => 'util-table-row util-table-add-entry', 'onrender' => 'TrialVarietyForm.start(this)']);

			$h .= '<div class="trial-table-add-field">';
				$h .= $form->inputGroup($form->dynamicField($eVariety, 'name'));
				$h .= $form->hidden('trial', $eTrial);
			$h .= '</div>';

		$h .= $form->close();

		return $h;

	}

	public function update(Variety $eVariety): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/trial/variety:doUpdate');

			$h .= $form->hidden('id', $eVariety);
			$h .= $form->group(
				self::p('name')->label.' '.\util\FormUi::asterisk(),
				$form->inputGroup($form->dynamicField($eVariety, 'name')),
				['data-wrapper' => 'name']
			);

			$h .= $form->group(
				content: $form->submit(s("Renommer"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-trial-variety-update',
			title: s("Renommer la variété"),
			body: $h
		);

	}

	/**
	 * Les variétés trouvées, puis le nom tapé quand aucune ne le porte, dans les mots du champ (`FormUi`) : sans cette ligne,
	 * un nom contenu dans celui d'une variété connue ne s'ajouterait que par Entrée. Il ne se dit pas libre :
	 * `VarietyLib::prepareReference()` peut y reconnaitre une variété connue sous une autre graphie.
	 */
	public static function getResults(\Collection $cPlantVariety, string $query): array {

		$results = $cPlantVariety->makeArray(fn(\reference\PlantVariety $ePlantVariety) => self::getAutocomplete($ePlantVariety));

		if(
			$query === '' or
			$results === [] or
			in_array(mb_strtolower($query), array_map(mb_strtolower(...), array_column($results, 'value')), TRUE)
		) {
			return $results;
		}

		return [
			...$results,
			['value' => $query, 'itemHtml' => '<div>'.s("Sélectionner {value}", '« '.encode($query).' »').'</div>', 'itemText' => $query]
		];

	}

	public static function getAutocomplete(\reference\PlantVariety $ePlantVariety): array {

		return [
			'value' => $ePlantVariety['name'],
			'itemHtml' => '<div>'.encode($ePlantVariety['name']).'</div>',
			'itemText' => $ePlantVariety['name'],
		];

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Variety::model()->describer($property, [
			'name' => s("Variété"),
		]);

		switch($property) {

			case 'name' :
				$d->field = 'autocomplete';
				$d->autocompleteTextual = TRUE;
				$d->autocompleteUrl = '/trial/trial:queryVariety';
				$d->autocompleteBody = fn(\util\FormUi $form, Variety $e) => ['trial' => $e['trial']['id']];
				$d->autocompleteResults = fn(string|\reference\PlantVariety $value) => is_string($value) ?
					['value' => $value, 'itemHtml' => encode($value), 'itemText' => $value] :
					VarietyUi::getAutocomplete($value);
				// « Renommer » garde son bouton : le choix d'un nom n'y vaut que dans l'ajout.
				$d->autocompleteDispatch = fn(\util\FormUi $form, Variety $e) => $e->exists() ? NULL : '#trial-variety-create';
				$d->placeholder = fn(Variety $e) => s("Variété de {plant} ou nom libre", ['plant' => mb_strtolower($e['trial']['plant']['name'])]);
				break;

		}

		return $d;

	}

}
?>
