<?php
namespace structure;

class ProducerSurveyUi {

	public function update(ProducerSurvey $eProducerSurvey): \Panel {

		$form = new \util\FormUi();

		$h = '<p class="mb-2">'.s("Répondez à quatre questions pour aider l'équipe de {siteName} à connaitre les formations dont vous pourriez avoir besoin, pour le logiciel et pour la conduite de votre structure.").'</p>';

		$h .= $form->openAjax('/structure/producerSurvey:doUpdate');

			$h .= $form->asteriskInfo();

			$h .= $form->dynamicGroups($eProducerSurvey, ['network*', 'accounting*', 'training', 'funding']);

			$h .= $form->group(
				content: $form->submit(s("Envoyer"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-producer-survey-update',
			title: s("Vos besoins de formation"),
			body: $h
		);

	}

	public static function p(string $property): \PropertyDescriber {

		$d = ProducerSurvey::model()->describer($property, [
			'network' => s("Êtes-vous membre du réseau bio GAB - GRAB/FRAB - FNAB ?"),
			'accounting' => s("Comment tenez-vous votre comptabilité ?"),
			'training' => s("Des formations en visio proposées sur {siteName} vous intéresseraient-elles ?"),
			'funding' => s("Comment financeriez-vous ces formations ?"),
		]);

		switch($property) {

			case 'network' :
				$d->field = 'yesNo';
				break;

			case 'accounting' :
				$d->field = 'radio';
				$d->values = [
					ProducerSurvey::AFOCG => s("AFOCG"),
					ProducerSurvey::ACCOUNTANT => s("Cabinet comptable"),
					ProducerSurvey::MANAGEMENT_CENTER => s("Centre de gestion"),
					ProducerSurvey::SELF => s("Vous-même"),
					ProducerSurvey::OTHER => s("Autre"),
				];
				$d->attributes = ['columns' => 2, 'required' => TRUE];
				break;

			case 'training' :
				$d->values = [
					ProducerSurvey::CROP => s("Production végétale"),
					ProducerSurvey::ANIMAL => s("Production animale"),
					ProducerSurvey::AGRONOMY => s("Agronomie et environnement"),
					ProducerSurvey::PROCESSING => s("Transformation et qualité"),
					ProducerSurvey::SALES => s("Vente et commercialisation"),
					ProducerSurvey::ACCOUNTING => s("Comptabilité et gestion"),
					ProducerSurvey::STRATEGY => s("Stratégie d'entreprise"),
					ProducerSurvey::INSTALLATION => s("Installation et transmission"),
					ProducerSurvey::SOFTWARE => s("Logiciel {siteName}"),
				];
				$d->field = fn(\util\FormUi $form, ProducerSurvey $e) => $form->checkboxes('training[]', $d->values, $e['training'], ['all' => FALSE, 'columns' => 2]);
				$d->labelAfter = \util\FormUi::info(s("Cochez les thématiques qui vous intéressent, ou aucune."));
				break;

			case 'funding' :
				$d->values = [
					ProducerSurvey::VIVEA => s("Formations finançables par VIVEA"),
					ProducerSurvey::PERSONAL => s("Financement personnel"),
				];
				$d->field = fn(\util\FormUi $form, ProducerSurvey $e) => $form->checkboxes('funding[]', $d->values, $e['funding'], ['all' => FALSE]);
				break;

		}

		return $d;

	}

}
?>
