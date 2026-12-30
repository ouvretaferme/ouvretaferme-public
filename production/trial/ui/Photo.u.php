<?php
namespace trial;

class PhotoUi {

	/**
	 * Les photos d'une case, puis la tuile d'ajout tant que le plafond n'est pas atteint. La galerie
	 * se rend seule en réponse à un ajout ou à un retrait.
	 */
	public function getGallery(Participant $eParticipant, Variety $eVariety, Criterion $eCriterion, \Collection $cPhoto, bool $corrected, bool $canWrite): string {

		$ui = new PhotoFileUi();

		$h = '';

		foreach($cPhoto as $ePhoto) {

			$h .= '<div class="util-previews-item">';

				$h .= '<a href="'.$ui->getUrlByHash($ePhoto['hash'], 'l').'" target="_blank" class="util-preview util-preview-photo">';
					$h .= '<img src="'.$ui->getUrlByHash($ePhoto['hash'], 'm').'" loading="lazy"/>';
				$h .= '</a>';

				$h .= '<div class="util-stack">';
					$h .= '<div>';
						if($ePhoto['caption'] !== NULL) {
							$h .= '<div class="text-break">'.encode($ePhoto['caption']).'</div>';
						}
						$h .= '<div class="util-annotation">'.\util\DateUi::numeric($ePhoto['takenAt']).'</div>';
					$h .= '</div>';
					if($canWrite) {
						$h .= '<div><a href="/trial/photo:'.($corrected ? 'updateCorrect' : 'update').'?id='.$ePhoto['id'].'" class="btn btn-sm btn-outline-primary">'.s("Modifier").'</a></div>';
					}
				$h .= '</div>';

				if($canWrite) {
					$h .= \main\DesignUi::getPreviewsRemove(s("Retirer la photo"), [
						'data-ajax' => '/trial/photo:'.($corrected ? 'doCorrectDelete' : 'doDelete'),
						'post-id' => (string)$ePhoto['id'],
						'data-confirm' => s("Retirer cette photo ?"),
					]);
				}

			$h .= '</div>';

		}

		if(
			$canWrite and
			$cPhoto->count() < Photo::MAX
		) {

			// Le dépôt de plusieurs fichiers ouvre un panneau par fichier, dans la place qui reste (`TrialPhotoDrop`, `entry.js`).
			$h .= \main\DesignUi::getPreviewsAdd('camera', s("Ajouter"), url: '/trial/photo:create?participant='.$eParticipant['id'].'&variety='.$eVariety['id'].'&criterion='.$eCriterion['id'].($corrected ? '&corrected=1' : ''), attributes: [
				'data-remaining' => (string)(Photo::MAX - $cPhoto->count()),
				'data-surplus-one' => s("Une photo n'a pas été ajoutée, car un critère est limité à {value} photos.", Photo::MAX),
				'data-surplus-many' => s("{value} photos n'ont pas été ajoutées, car un critère est limité à {max} photos.", ['value' => '%', 'max' => Photo::MAX]),
			]);

		}

		return \main\DesignUi::getPreviews($h, large: TRUE, attributes: ['id' => self::getId($eVariety, $eCriterion)]);

	}

	public static function getId(Variety $eVariety, Criterion $eCriterion): string {
		return 'trial-photos-'.$eVariety['id'].'-'.$eCriterion['id'];
	}

	public function create(Photo $ePhoto, bool $corrected): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/trial/photo:'.($corrected ? 'doCorrectCreate' : 'doCreate'), ['id' => 'trial-photo-create']);

			$h .= $form->hidden('participant', $ePhoto['participant']);
			$h .= $form->hidden('variety', $ePhoto['variety']);
			$h .= $form->hidden('criterion', $ePhoto['criterion']);

			$h .= $form->dynamicGroups($ePhoto, ['hash', 'caption', 'takenAt']);

			$h .= $form->group(
				content: $form->submit(s("Ajouter la photo"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-trial-photo-create',
			title: s("Ajouter une photo"),
			body: $h
		);

	}

	public function update(Photo $ePhoto, bool $corrected): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/trial/photo:'.($corrected ? 'doCorrectUpdate' : 'doUpdate'), ['id' => 'trial-photo-update']);

			$h .= $form->hidden('id', $ePhoto);

			$h .= $form->dynamicGroups($ePhoto, ['caption', 'takenAt']);

			$h .= $form->group(
				content: $form->submit(s("Enregistrer"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-trial-photo-update',
			title: s("Modifier la photo"),
			body: $h
		);

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Photo::model()->describer($property, [
			'hash' => s("Photo"),
			'caption' => s("Légende"),
			'takenAt' => s("Date de la photo"),
		]);

		switch($property) {

			case 'hash' :
				$d->field = fn(\util\FormUi $form, Photo $e) => new PhotoFileUi()->getHashCamera('hash', 'trial-photo-hash', $e['hash'], '10rem', '10rem');
				break;

			case 'caption' :
				$d->placeholder = s("Facultative");
				break;

		}

		return $d;

	}

}
?>
