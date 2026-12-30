<?php
namespace animal;

class BreedUi {

	public function __construct() {

		\Asset::css('animal', 'animal.css');
		\Asset::js('animal', 'animal.js');

	}

	public function display(\structure\Structure $eStructure, Species $eSpecies, \Collection $cBreed): \Panel {

		if($cBreed->empty()) {
			$h = \main\DesignUi::getBlockEmpty('', $eStructure->canManage() ? s("Ajoutez la première race de cette espèce.") : s("Il n'y a aucune race pour cette espèce."), after: $eStructure->canManage() ? $this->getTable($eStructure, $eSpecies, $cBreed, TRUE) : '');
		} else {
			$h = $this->getTable($eStructure, $eSpecies, $cBreed, FALSE);
		}

		return new \Panel(
			id: 'panel-animal-breed-list',
			title: s("Les races"),
			subTitle: SpeciesUi::getPanelHeader($eSpecies),
			body: $h,
			close: 'reload'
		);

	}

	protected function getTable(\structure\Structure $eStructure, Species $eSpecies, \Collection $cBreed, bool $open): string {

		$h = '<div class="util-table util-table-stack util-list-cards animal-breed-list">';

			foreach($cBreed as $eBreed) {

				$urlUpdate = '/animal/breed:update?structure='.$eStructure['id'].'&id='.$eBreed['id'];

				$h .= '<div class="util-table-row'.($eStructure->canManage() ? ' util-table-row-open' : '').'">';
					$h .= '<div>'.encode($eBreed['name']).'</div>';

					if($eStructure->canManage()) {
						$h .= \main\DesignUi::getListSwipe(\main\DesignUi::getListSwipeAction('pencil', s("Modifier"), 'secondary', 'href="'.$urlUpdate.'"'), 'div');
					}

					$h .= '<div class="text-end util-table-stack-action">';

						if($eStructure->canManage()) {

							$items = '<a href="'.$urlUpdate.'" class="dropdown-item">'.s("Modifier la race").'</a>';
							$items .= '<div class="dropdown-divider"></div>';
							$items .= '<a data-ajax="/animal/breed:doDelete" data-confirm="'.s("Supprimer cette race ?").'" post-structure="'.$eStructure['id'].'" post-id="'.$eBreed['id'].'" class="dropdown-item">'.s("Supprimer la race").'</a>';

							$h .= \main\DesignUi::getGear($items, encode($eBreed['name']), rowMenu: TRUE);

						}

					$h .= '</div>';
				$h .= '</div>';

			}

			if($eStructure->canManage()) {

				if($open === FALSE) {
					$h .= \main\DesignUi::getTableAdd(s("Ajouter une race"), 'plus-circle', ['data-animal-breed-add']);
				}

				$h .= $this->getEntry($eStructure, $eSpecies, $open);

			}

		$h .= '</div>';

		return $h;

	}

	// La ligne de saisie qui finit la table, ouverte à la place de son lien (animal.js), ou d'emblée sur une table vide.
	protected function getEntry(\structure\Structure $eStructure, Species $eSpecies, bool $open): string {

		$form = new \util\FormUi();

		$h = $form->openAjax('/animal/breed:doCreate', ['class' => 'util-table-row util-table-add-entry'.($open ? '' : ' hide'), 'autocomplete' => 'off']);
			$h .= '<div>'.$form->text('name', NULL, ['placeholder' => s("Nom de la race")]).'</div>';
			$h .= '<div class="util-table-add-actions">';
				$h .= $form->hidden('structure', $eStructure);
				$h .= $form->hidden('species', $eSpecies);
				$h .= $form->submit(s("Ajouter"));
				if($open === FALSE) {
					$h .= '<a class="btn btn-outline-primary" data-animal-breed-cancel>'.s("Annuler").'</a>';
				}
			$h .= '</div>';
		$h .= $form->close();

		return $h;

	}

	public function update(Breed $eBreed): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/animal/breed:doUpdate');

			$h .= $form->hidden('structure', $eBreed['structure']);
			$h .= $form->hidden('id', $eBreed);
			$h .= $form->dynamicGroups($eBreed, ['name']);

			$h .= $form->group(
				content: $form->submit(s("Enregistrer"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-animal-breed-update',
			title: s("Modifier une race"),
			subTitle: encode($eBreed['species']['name']),
			body: $h,
			close: 'reload'
		);

	}

	public static function p(string $property): \PropertyDescriber {

		return Breed::model()->describer($property, [
			'name' => s("Nom"),
			'species' => s("Espèce"),
		]);

	}

}
?>
