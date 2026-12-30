<?php
namespace plant;

class SizeUi {

	public function displayByPlant(\structure\Structure $eStructure, Plant $ePlant, \Collection $cSize): \Panel {

		$h = '';

		if($cSize->empty()) {
			$h .= \main\DesignUi::getEmpty(s("Vous n'avez pas encore ajouté de calibre pour cette espèce."));
			if($eStructure->canManage()) {

				$h .= '<h4>'.s("Ajouter un calibre").'</h4>';

				$eSize = new Size([
					'structure' => $eStructure,
					'plant' => $ePlant
				]);

				$h .= $this->createForm($eSize, 'inline');

			}
		} else {

			if($eStructure->canManage()) {
				$h .= '<div class="text-end mb-1">';
					$h .= '<a href="/plant/size:create?structure='.$eStructure['id'].'&plant='.$ePlant['id'].'" class="btn btn-primary">'.\Asset::icon('plus-circle').' '.s("Nouveau calibre").'</a>';
				$h .= '</div>';
			}

			$h .= '<table class="util-table-stack util-list-cards util-table-stack-bands plant-list">';
				$h .= '<thead>';
					$h .= '<tr>';
						$h .= '<th>'.s("Nom").'</th>';
						$h .= '<th>'.s("Commentaire").'</th>';
						$h .= '<th>'.s("Calcul du rendement").'</th>';
						$h .= '<th></th>';
					$h .= '</tr>';
				$h .= '</thead>';

				$h .= '<tbody>';

				foreach($cSize as $eSize) {

					$urlUpdate = '/plant/size:update?structure='.$eStructure['id'].'&id='.$eSize['id'];
					$summary = self::getSummary($eSize);

					$h .= '<tr'.($eStructure->canManage() ? ' class="util-table-row-open"' : '').'>';
						$h .= '<td class="util-list-subject">';
							$h .= encode($eSize['name']);
						$h .= '</td>';
						// Au téléphone, une seule rangée sous le nom, coupée quand le rang ouvre la modification, où tout se lit
						if($summary !== '') {
							$h .= '<td class="util-table-stack-block util-table-stack-card-only util-annotation'.($eStructure->canManage() ? ' util-text-ellipsis' : '').'">'.$summary.'</td>';
						}
						$h .= '<td class="util-table-stack-table-only">';
							if($eSize['comment'] === NULL) {
								$h .= '-';
							} else {
								$h .= new \editor\EditorUi()->value($eSize['comment']);
							}
						$h .= '</td>';
						$h .= '<td class="util-table-stack-table-only">';
							$h .= self::p('yield')->values[$eSize['yield']];
						$h .= '</td>';
						if($eStructure->canManage()) {
							$h .= '<td class="util-table-stack-action util-table-stack-card-only"><a href="'.$urlUpdate.'">'.\Asset::icon('pencil').'</a></td>';
						}
						$h .= '<td class="text-end util-table-stack-table-only">';
							if($eStructure->canManage()) {
								$h .= '<a href="'.$urlUpdate.'" class="btn btn-only-icon btn-color-primary">';
									$h .= \Asset::icon('gear-fill');
								$h .= '</a> ';
								$h .= '<a data-ajax="/plant/size:doDelete" data-confirm="'.s("Supprimer ce calibre ?").'" post-structure="'.$eStructure['id'].'" post-id="'.$eSize['id'].'" class="btn btn-only-icon btn-outline-primary">';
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
			id: 'panel-size-list',
			title: s("Les calibres"),
			subTitle: PlantUi::getPanelHeader($ePlant),
			body: $h,
			close: 'reload',
			width: \Panel::SHORT
		);

	}

	/**
	 * Ce qu'un calibre montre sous son nom au téléphone, à la place des colonnes du bureau : l'exclusion du rendement,
	 * quand elle est posée, et son commentaire. Un calibre compté dans le rendement est le cas courant et ne le dit pas.
	 */
	protected static function getSummary(Size $eSize): string {

		$summary = [];

		if($eSize['yield'] === FALSE) {
			$summary[] = s("exclu du rendement");
		}

		if($eSize['comment'] !== NULL) {

			// Un paragraphe ou un saut de ligne se lit comme une espace, pas une mise en forme, qui peut toucher une ponctuation
			$comment = trim(preg_replace('/\s+/u', ' ', strip_tags(preg_replace('/<(?!\/?(?:a|b|i|u|s|span)\b)/', ' <', $eSize['comment']))));

			if($comment !== '') {
				$summary[] = $comment;
			}

		}

		return implode(' · ', $summary);

	}

	public function create(Size $eSize): \Panel {

		return new \Panel(
			id: 'panel-size-create',
			title: s("Ajouter un calibre"),
			body: $this->createForm($eSize, 'panel'),
			close: 'reload'
		);

	}

	protected function createForm(Size $eSize, string $origin): string {

		$form = new \util\FormUi();

		$h = $form->openAjax('/plant/size:doCreate', ['data-ajax-origin' => $origin]);

			$h .= $form->hidden('structure', $eSize['structure']);
			$h .= $form->hidden('plant', $eSize['plant']);

			$h .= $form->group(
				s("Espèce"),
				$form->fake($eSize['plant']['name'])
			);
			$h .= $form->dynamicGroups(new Size(), ['name', 'yield', 'comment'], [
				'yield' => function(\PropertyDescriber $d) {
					$d->default = TRUE;
				},
				'comment' => function(\PropertyDescriber $d) use($eSize) {
					$d->options = ['draftIn' => $eSize['plant']] + ($d->options ?? []);
				}
			]);
			$h .= $form->group(
				content: $form->submit(s("Ajouter"))
			);

		$h .= $form->close();

		return $h;

	}

	public function update(Size $eSize): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/plant/size:doUpdate');

			$h .= $form->hidden('structure', $eSize['structure']);
			$h .= $form->hidden('id', $eSize['id']);

			$h .= $form->group(
				s("Espèce"),
				$form->fake($eSize['plant']['name'])
			);

			$h .= $form->dynamicGroups($eSize, ['name', 'yield', 'comment']);
			// La suppression de la liste du bureau, rendue ici pour le seul téléphone, où le rang n'ouvre que ce panneau.
			$delete = '<a data-ajax="/plant/size:doDelete" data-ajax-origin="panel" data-confirm="'.s("Supprimer ce calibre ?").'" post-structure="'.$eSize['structure']['id'].'" post-id="'.$eSize['id'].'" class="btn btn-outline-primary hide-md-up">'.s("Supprimer").'</a>';

			$h .= $form->group(
				content: \main\DesignUi::getActionBar($form->submit(s("Enregistrer")), $delete)
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-size-update',
			title: s("Modifier un calibre de la ferme"),
			body: $h,
			close: 'reload'
		);

	}

	/**
	 * Describe properties
	 */
	public static function p(string $property): \PropertyDescriber {

		$d = Size::model()->describer($property, [
			'name' => s("Nom"),
			'comment' => s("Observations"),
			'plant' => s("Espèce"),
			'structure' => s("Ferme"),
			'yield' => s("Calcul du rendement"),
		]);

		switch($property) {

			case 'yield' :
				$d->field = 'radio';
				$d->values = [
					TRUE => \Asset::icon('check-lg').' '.s("inclus"),
					FALSE => \Asset::icon('x-lg').' '.s("exclu"),
				];
				$d->required = TRUE;
				break;

		}

		return $d;

	}

}
?>
