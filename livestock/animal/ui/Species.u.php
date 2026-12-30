<?php
namespace animal;

class SpeciesUi {

	public function __construct() {

		\Asset::css('animal', 'animal.css');

	}

	public static function urlManage(\structure\Structure $eStructure): string {
		return \structure\StructureUi::url($eStructure).'/elevage/especes';
	}

	public static function urlBreeds(\structure\Structure $eStructure, Species $eSpecies): string {
		return '/animal/breed?id='.$eStructure['id'].'&species='.$eSpecies['id'];
	}

	public static function getCircle(Species $eSpecies): string {

		$eSpecies->expects(['color']);

		return '<div class="animal-circle" style="--animal-color: '.encode($eSpecies['color']).'"></div>';

	}

	public static function getPanelHeader(Species $eSpecies): string {
		return self::getCircle($eSpecies).'  '.encode($eSpecies['name']);
	}

	public function getTabs(\structure\Structure $eStructure, array $species, string $status): string {

		if($species[Species::INACTIVE] === 0) {
			return '';
		}

		$tabs = '<a href="'.self::urlManage($eStructure).'" class="tab-item '.($status === Species::ACTIVE ? 'selected' : '').'"><span><span class="tab-item-name">'.s("Espèces actives").'</span> '.\main\DesignUi::getCounter($species[Species::ACTIVE], 'solid').'</span></a>';
		$tabs .= '<a href="'.self::urlManage($eStructure).'/'.Species::INACTIVE.'" class="tab-item '.($status === Species::INACTIVE ? 'selected' : '').'"><span><span class="tab-item-name">'.s("Espèces désactivées").'</span> '.\main\DesignUi::getCounter($species[Species::INACTIVE], 'solid').'</span></a>';

		return \main\DesignUi::getPageTabs($tabs, fold: TRUE);

	}

	public function getManage(\structure\Structure $eStructure, \Collection $cSpecies): string {

		if($cSpecies->empty()) {
			return \main\DesignUi::getEmpty($eStructure->canManage() ? s("Ajoutez une espèce ou réactivez une espèce désactivée.") : s("Il n'y a aucune espèce à afficher."));
		}

		$h = '<div id="animal-species-manage">';

			// Sous 768 px, chaque espèce se lit en carte, sans tête : son nom et son interrupteur, puis ses races et sa production
			$h .= '<table class="util-table-stack util-list-cards">';
				$h .= '<thead>';
					$h .= '<tr>';
						$h .= '<th>'.s("Nom").'</th>';
						$h .= '<th class="text-center">'.s("Races").'</th>';
						$h .= '<th>'.s("Production").'</th>';
						$h .= '<th>'.s("Activé").'</th>';
						$h .= '<th></th>';
					$h .= '</tr>';
				$h .= '</thead>';

				$h .= '<tbody>';

				foreach($cSpecies as $eSpecies) {
					$h .= $this->getRow($eStructure, $eSpecies);
				}

				$h .= '</tbody>';
			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	protected function getRow(\structure\Structure $eStructure, Species $eSpecies): string {

		$h = '<tr class="util-table-row-open">';
			$h .= '<td class="util-list-subject animal-species-name">';
				$h .= self::getCircle($eSpecies);
				$h .= '<a href="'.self::urlBreeds($eStructure, $eSpecies).'" class="util-table-row-name">'.encode($eSpecies['name']).'</a>';
				if($eSpecies->isOwner() === FALSE) {
					$h .= ' <span class="animal-species-locked">'.\Asset::icon('lock-fill').'</span>';
				}
			$h .= '</td>';
			// Une espèce tait au téléphone les races et la production qu'elle n'a pas : le rang entier mène déjà aux races
			$h .= '<td class="text-center util-table-unit util-table-stack-muted'.($eSpecies['breeds'] ? '' : ' util-table-stack-table-only').'" data-unit="'.p("race", "races", $eSpecies['breeds']).'">';
				$h .= '<a href="'.self::urlBreeds($eStructure, $eSpecies).'" class="btn btn-outline-primary animal-species-breeds opacity-'.($eSpecies['breeds'] ? '100' : '25').'">'.$eSpecies['breeds'].'</a>';
			$h .= '</td>';
			$h .= '<td class="animal-species-production util-table-stack-muted'.($eSpecies['production']->empty() ? ' util-table-stack-table-only' : '').'">';
				$h .= $eSpecies['production']->empty() ? \util\TextUi::none() : encode(\structure\ProductionUi::get($eSpecies['production']['fqn']));
			$h .= '</td>';
			$h .= '<td class="text-center td-min-content util-table-stack-action util-table-stack-action-text">';
				// L'intitulé « Activé » est celui d'une colonne du bureau : au téléphone, l'interrupteur dit lui-même son état
				$h .= \util\TextUi::switch([
					'id' => 'animal-species-switch-'.$eSpecies['id'],
					'data-ajax' => '/animal/species:doUpdateStatus',
					'post-structure' => $eStructure['id'],
					'post-id' => $eSpecies['id'],
					'post-status' => ($eSpecies['status'] === Species::ACTIVE) ? Species::INACTIVE : Species::ACTIVE,
					'disabled' => ($eStructure->canManage() === FALSE)
				], $eSpecies['status'] === Species::ACTIVE, textOn: '<span class="util-table-stack-card-only">'.s("Oui").'</span>', textOff: '<span class="util-table-stack-card-only">'.s("Non").'</span>');
			$h .= '</td>';

			$urlUpdate = '/animal/species:update?structure='.$eStructure['id'].'&id='.$eSpecies['id'];

			if($eStructure->canManage()) {
				$h .= \main\DesignUi::getListSwipe(\main\DesignUi::getListSwipeAction('pencil', s("Modifier"), 'secondary', 'href="'.$urlUpdate.'"'));
			}

			$h .= '<td class="text-end td-min-content util-table-stack-action">';

				if($eStructure->canManage()) {

					// Au téléphone, le rang entier ouvre ce menu, dont la première entrée mène où le nom mène au bureau
					$items = '<a href="'.self::urlBreeds($eStructure, $eSpecies).'" class="dropdown-item">'.s("Gérer les races").'</a>';
					$items .= '<a href="'.$urlUpdate.'" class="dropdown-item">'.s("Modifier l'espèce").'</a>';

					if($eSpecies->acceptDelete()) {

						$items .= '<div class="dropdown-divider"></div>';
						$items .= '<a data-ajax="/animal/species:doDelete" data-confirm="'.s("Supprimer cette espèce ?").'" post-structure="'.$eStructure['id'].'" post-id="'.$eSpecies['id'].'" class="dropdown-item">'.s("Supprimer l'espèce").'</a>';

					}

					$h .= \main\DesignUi::getGear($items, encode($eSpecies['name']), rowMenu: TRUE);

				} else {
					$h .= '<a href="'.self::urlBreeds($eStructure, $eSpecies).'" class="util-table-stack-card-only">'.\Asset::icon('chevron-right').'</a>';
				}

			$h .= '</td>';
		$h .= '</tr>';

		return $h;

	}

	public function create(Species $eSpecies): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/animal/species:doCreate', ['data-ajax-origin' => 'panel']);

			$h .= $form->asteriskInfo();

			$h .= $form->hidden('structure', $eSpecies['structure']);
			$h .= $form->dynamicGroups($eSpecies, ['name*', 'color*', 'production']);

			$h .= $form->group(
				content: $form->submit(s("Ajouter"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-animal-species-create',
			title: s("Ajouter une espèce"),
			body: $h,
			close: 'reload'
		);

	}

	public function update(Species $eSpecies): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/animal/species:doUpdate');

			$h .= $form->hidden('structure', $eSpecies['structure']);
			$h .= $form->hidden('id', $eSpecies);
			$h .= $form->dynamicGroups($eSpecies, $eSpecies->isOwner() ? ['name', 'color', 'production'] : ['name', 'color']);

			$h .= $form->group(
				content: $form->submit(s("Enregistrer"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-animal-species-update',
			title: s("Modifier une espèce"),
			subTitle: self::getPanelHeader($eSpecies),
			body: $h,
			close: 'reload'
		);

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Species::model()->describer($property, [
			'name' => s("Nom"),
			'color' => s("Couleur"),
			'production' => s("Production"),
		]);

		switch($property) {

			case 'production' :
				// Le nom d'un atelier se lit traduit, comme partout ailleurs (`ProductionUi::get()`)
				$d->values = function(Species $e): array {

					$e->expects(['cProduction']);

					$values = [];

					foreach($e['cProduction'] as $eProduction) {
						$values[$eProduction['id']] = \structure\ProductionUi::get($eProduction['fqn']);
					}

					return $values;

				};
				$d->placeholder = s("Sans production");
				break;

		}

		return $d;

	}

}
?>
