<?php
namespace learning;

/**
 * Le niveau de départ d'une personne sur les objectifs de la formation : la grille qui le demande, la
 * même après l'inscription, sur la fiche et sur la page de l'inscription, et sa lecture dans l'export.
 */
class ObjectiveAnswerUi {

	/**
	 * L'échelle fixe de l'auto-évaluation, du plus faible au plus fort, la même pour toutes les
	 * formations : un réseau compare ainsi une date à l'autre.
	 */
	public static function getLevels(): array {

		return [
			1 => s("Je ne connais pas"),
			2 => s("Je connais sans savoir faire"),
			3 => s("Je sais faire sans aide"),
			4 => s("Je pourrais l'expliquer à quelqu'un"),
		];

	}

	/**
	 * La grille, sous le titre que l'écran lui donne : les quatre crans nommés en tête de leur colonne,
	 * une ligne par objectif. Aucun cran n'est exigé, et aucun « Aucun » ne se propose : un objectif
	 * laissé sans cran ne s'écrit pas. Le champ se nomme `rating[<objectif>]` pour
	 * `ObjectiveAnswerLib::buildBefore()`, sous un `data-wrapper` du même nom.
	 */
	public function getBeforeFields(\util\FormUi $form, DateEnrollment $eDateEnrollment): string {

		$eDateEnrollment->expects(['cObjective', 'cObjectiveAnswer', 'date' => ['course' => ['community' => ['name']]]]);

		$cObjectiveAnswer = $eDateEnrollment['cObjectiveAnswer'];
		$levels = self::getLevels();

		$h = '<p class="util-annotation">'.s("Facultatif. Vos réponses sont transmises à {value}.", encode($eDateEnrollment['date']['course']['community']['name'])).'</p>';

		$h .= '<div class="learning-levels">';

			$h .= '<div class="learning-levels-head">';
				foreach($levels as $label) {
					$h .= '<span class="learning-levels-rating">'.$label.'</span>';
				}
			$h .= '</div>';

			foreach($eDateEnrollment['cObjective'] as $eObjective) {

				$name = 'rating['.$eObjective['id'].']';
				$selected = $cObjectiveAnswer->offsetExists($eObjective['id']) ? $cObjectiveAnswer[$eObjective['id']]['rating'] : NULL;

				$h .= '<div class="learning-levels-row" data-wrapper="'.$name.'">';
					$h .= '<div class="learning-levels-objective">'.encode($eObjective['label']).'</div>';
					foreach($levels as $level => $label) {
						$h .= '<label class="learning-levels-choice" '.attr('title', $label).'>'.$form->inputRadio($name, $level, NULL, $selected).'</label>';
					}
				$h .= '</div>';

			}

		$h .= '</div>';

		return $form->group(content: $h, attributes: ['data-wrapper' => 'levels']);

	}

	/**
	 * Le niveau de départ dans la fiche d'une inscription, une rangée par objectif dans l'ordre de la formation : le cran choisi
	 * sous le libellé auquel la personne a répondu, qu'un objectif retouché depuis ne change pas.
	 */
	public static function getBeforeItems(\Collection $cObjective, \Collection $cObjectiveAnswer, string $empty): string {

		$levels = self::getLevels();

		return implode('', $cObjective->makeArray(function(Objective $eObjective) use($cObjectiveAnswer, $levels, $empty) {

			if($cObjectiveAnswer->offsetExists($eObjective['id']) === FALSE) {
				return \main\DesignUi::getRecordItem(encode($eObjective['label']), $empty);
			}

			$eObjectiveAnswer = $cObjectiveAnswer[$eObjective['id']];

			return \main\DesignUi::getRecordItem(encode($eObjectiveAnswer['label']), $levels[$eObjectiveAnswer['rating']]);

		}));

	}

	/**
	 * Une colonne par objectif de l'export, sous son libellé du jour.
	 */
	public static function getExportHeader(\Collection $cObjective): array {
		return $cObjective->makeArray(fn(Objective $eObjective) => s("Niveau de départ, {value}", $eObjective['label']));
	}

	/**
	 * Le libellé du cran choisi sur chaque objectif, vide sans réponse. Un objectif retouché depuis la
	 * réponse rend aussi le libellé auquel la personne a répondu.
	 */
	public static function getExportAnswers(\Collection $cObjective, \Collection $cObjectiveAnswer): array {

		$levels = self::getLevels();

		return $cObjective->makeArray(function(Objective $eObjective) use($cObjectiveAnswer, $levels) {

			if($cObjectiveAnswer->offsetExists($eObjective['id']) === FALSE) {
				return '';
			}

			$eObjectiveAnswer = $cObjectiveAnswer[$eObjective['id']];

			if($eObjectiveAnswer['label'] === $eObjective['label']) {
				return $levels[$eObjectiveAnswer['rating']];
			}

			return s("{level}, en réponse à « {label} »", ['level' => $levels[$eObjectiveAnswer['rating']], 'label' => $eObjectiveAnswer['label']]);

		});

	}

}
?>
