<?php
namespace work;

class SupplierUi {

	public function query(\PropertyDescriber $d, bool $multiple = FALSE) {

		$d->prepend = \Asset::icon('buildings');
		$d->field = 'autocomplete';

		$d->placeholder ??= s("Tapez le nom du fournisseur");
		$d->multiple = $multiple;
		$d->wrapper = 'supplier';

		$d->autocompleteUrl = '/work/supplier:query';
		$d->autocompleteResults = function(Supplier|\Collection $e) {
			return self::getAutocomplete($e);
		};

		$d->attributes = [
			'data-autocomplete-id' => 'supplier'
		];

	}

	public static function getAutocomplete(Supplier $eSupplier): array {

		\Asset::css('media', 'media.css');

		$item = '<div>'.encode($eSupplier['name']).'</div>';

		return [
			'value' => $eSupplier['id'],
			'itemHtml' => $item,
			'itemText' => $eSupplier['name']
		];

	}

	public static function getAutocompleteCreate(\structure\Structure $eStructure): array {

		$item = \Asset::icon('plus-circle');
		$item .= '<div>'.s("Ajouter un nouveau fournisseur").'</div>';

		return [
			'type' => 'link',
			'link' => '/work/supplier:create?structure='.$eStructure['id'],
			'itemHtml' => $item
		];

	}

	public function getManageTitle(\structure\Structure $eStructure): string {

		return \main\DesignUi::getPageHeader(
			s("Fournisseurs de semences et plants"),
			back: \structure\StructureUi::urlSettingsProduction($eStructure),
			create: \main\DesignUi::getCreateButton('/work/supplier:create?structure='.$eStructure['id'], s("Nouveau fournisseur"))
		);

	}

	public function getManage(\structure\Structure $eStructure, \Collection $cSupplier): string {

		if($cSupplier->empty()) {

			$h = \main\DesignUi::getCallout('info', s("Vous n'avez pas encore ajouté de fournisseur de semences et plants."));

		} else {

			$h = '<table class="util-table-stack util-list-cards">';
				$h .= '<thead>';
					$h .= '<tr>';
						$h .= '<th>'.s("Nom").'</th>';
						$h .= '<th></th>';
					$h .= '</tr>';
				$h .= '</thead>';

				$h .= '<tbody>';

				foreach($cSupplier as $eSupplier) {

					$urlUpdate = '/work/supplier:update?structure='.$eStructure['id'].'&id='.$eSupplier['id'];
					$delete = 'data-ajax="/work/supplier:doDelete" data-confirm="'.s("Supprimer ce fournisseur ?").'" post-structure="'.$eStructure['id'].'" post-id="'.$eSupplier['id'].'"';

					$h .= '<tr class="util-table-row-open">';
						$h .= '<td class="util-list-subject">';
							Supplier::setQuickAttribute('structure', \structure\Structure::getConnected()['id']);
							$h .= $eSupplier->quick('name', encode($eSupplier['name']));
						$h .= '</td>';

						$h .= \main\DesignUi::getListSwipe(\main\DesignUi::getListSwipeAction('pencil', s("Modifier"), 'secondary', 'href="'.$urlUpdate.'"'));

						// Les gestes de la ligne, dans le menu que le rang ouvre au téléphone. La cellule précède la dernière du
						// bureau, qui garde le retrait du bord (`tr > *:last-child`, reboot.css).
						$h .= '<td class="util-table-stack-action util-table-stack-card-only">';

							$items = '<a href="'.$urlUpdate.'" class="dropdown-item">'.s("Modifier le fournisseur").'</a>';
							$items .= '<div class="dropdown-divider"></div>';
							$items .= '<a '.$delete.' class="dropdown-item">'.s("Supprimer le fournisseur").'</a>';

							$h .= \main\DesignUi::getGear($items, encode($eSupplier['name']), rowMenu: TRUE);

						$h .= '</td>';
						$h .= '<td class="text-end util-table-stack-table-only">';

							$h .= '<a href="'.$urlUpdate.'" class="btn btn-only-icon btn-color-primary">';
								$h .= \Asset::icon('gear-fill');
							$h .= '</a> ';

							$h .= '<a '.$delete.' class="btn btn-only-icon btn-outline-primary">';
								$h .= \Asset::icon('trash-fill');
							$h .= '</a>';

						$h .= '</td>';
					$h .= '</tr>';
				}
				$h .= '</tbody>';
			$h .= '</table>';

		}

		return $h;

	}

	public function create(Supplier $eSupplier): \Panel {

		return new \Panel(
			id: 'panel-supplier-create',
			title: s("Ajouter un nouveau fournisseur"),
			body: $this->createForm($eSupplier, 'panel'),
			close: 'reload'
		);

	}

	public function createForm(Supplier $eSupplier, string $origin): string {

		$eSupplier->expects(['structure']);

		$form = new \util\FormUi();

		$h = $form->openAjax('/work/supplier:doCreate', ['data-ajax-origin' => $origin]);

			$h .= $form->asteriskInfo();

			$h .= $form->hidden('structure', $eSupplier['structure']['id']);
			$h .= $form->dynamicGroups($eSupplier, ['name*']);
			$h .= $form->group(
				content: $form->submit(s("Ajouter"))
			);

		$h .= $form->close();

		return $h;

	}

	public function update(Supplier $eSupplier): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/work/supplier:doUpdate');

			$h .= $form->hidden('structure', $eSupplier['structure']);
			$h .= $form->hidden('id', $eSupplier['id']);
			$h .= $form->dynamicGroups($eSupplier, ['name']);
			$h .= $form->group(
				content: $form->submit(s("Enregistrer"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-supplier-update',
			title: s("Modifier le fournisseur"),
			body: $h,
			close: 'reload'
		);

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Supplier::model()->describer($property, [
			'name' => s("Nom du fournisseur"),
		]);

		switch($property) {

			case 'id' :
				$d->autocompleteBody = function(\util\FormUi $form, Supplier $e) {
					$e->expects(['structure']);
					return [
						'structure' => $e['structure']->empty() ? NULL : $e['structure']['id']
					];
				};
				new SupplierUi()->query($d);
				break;

		}

		return $d;

	}


}
?>
