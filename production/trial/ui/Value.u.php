<?php
namespace trial;

class ValueUi {

	/**
	 * La carte d'une variété : son état en tête, puis dans le pli « Variété cultivée » et une ligne par
	 * critère. Les cases se postent ensemble, chacune à l'index de sa variété et de son critère (`Value::getIndex()`).
	 * Chaque champ s'enregistre aussi à son changement (`TrialEntry`, entry.js).
	 *
	 * L'enregistrement ne rend jamais les champs de la carte : on continue d'y écrire pendant que la
	 * requête part, et un champ remplacé perdrait ce qui est en train d'être tapé. Il rend ce que
	 * l'écriture fait changer autour d'eux, chacun sous son id : l'état (`getState()`), la ligne
	 * « Variété cultivée » (`getGrown()`) et ce que la case affiche sous son champ (`getInfo()`).
	 */
	public function getVariety(Participant $eParticipant, Variety $eVariety, \Collection $cCriterion, bool $corrected, bool $open = FALSE): string {

		$canWrite = $corrected ? $eParticipant->assertCorrect() : $eParticipant->assertWrite();

		$h = '<div id="trial-entry-variety-'.$eVariety['id'].'" class="util-deck'.($open ? ' util-deck-open' : '').'">';

			// L'état garde sa colonne même vide : l'enregistrement la remplace par son id (`getState()`).
			$h .= \main\DesignUi::getDeckHeadVisual('', encode($eVariety['name']), after: $this->getState($eVariety, $cCriterion), titleAttributes: ['class' => 'text-break'], toggle: \main\DesignUi::getDeckToggle());

			$h .= '<div class="util-deck-fold">';

				$h .= $this->getGrown($eParticipant, $eVariety, $corrected);

				if($eVariety['notGrown'] === FALSE) {
					$h .= $this->getForm($eParticipant, $eVariety, $cCriterion, $corrected, $canWrite);
				}

			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	public function getState(Variety $eVariety, \Collection $cCriterion): string {

		return '<div id="trial-entry-state-'.$eVariety['id'].'" class="util-deck-aside">'.$this->getStateBadge($eVariety, $cCriterion).'</div>';

	}

	public static function getNotGrown(): string {
		return '<span class="badge badge-neutral badge-dot">'.s("Non cultivée").'</span>';
	}

	protected function getStateBadge(Variety $eVariety, \Collection $cCriterion): string {

		if($eVariety['notGrown']) {
			return self::getNotGrown();
		}

		if($eVariety['filled'] === $cCriterion->count()) {
			return '<span class="badge badge-success badge-dot">'.s("Complète").'</span>';
		}

		if($eVariety['filled'] === 0) {
			return '';
		}

		return s("{filled} / {total} critères", ['filled' => $eVariety['filled'], 'total' => $cCriterion->count()]);

	}

	// La confirmation du bouton dit combien de cases « non cultivée » effacerait : elle suit chaque écriture.
	public function getGrown(Participant $eParticipant, Variety $eVariety, bool $corrected): string {

		$canWrite = $corrected ? $eParticipant->assertCorrect() : $eParticipant->assertWrite();

		$h = '<div id="trial-entry-grown-'.$eVariety['id'].'" class="util-deck-row flex-justify-space-between flex-align-center">';
			$h .= '<span class="util-deck-row-name">'.s("Variété cultivée").'</span>';
			$h .= $canWrite ?
				$this->getGrownSwitch($eParticipant, $eVariety, $corrected) :
				'<span>'.($eVariety['notGrown'] ? s("Non") : s("Oui")).'</span>';
		$h .= '</div>';

		return $h;

	}

	protected function getGrownSwitch(Participant $eParticipant, Variety $eVariety, bool $corrected): string {

		$attributes = [
			'data-ajax' => $corrected ? '/trial/participant:doCorrectNotGrown' : '/trial/participant:doUpdateNotGrown',
			'post-id' => $eParticipant['id'],
			'post-variety' => $eVariety['id'],
			'post-not-grown' => $eVariety['notGrown'] ? '0' : '1',
		];

		if(
			$eVariety['notGrown'] === FALSE and
			$eVariety['erased'] > 0
		) {
			$attributes['data-confirm'] = p("Marquer {variety} comme non cultivée ? Sa valeur sera effacée.", "Marquer {variety} comme non cultivée ? Ses {value} valeurs seront effacées.", $eVariety['erased'], [
				'variety' => $eVariety['name'],
			]);
		}

		return \util\TextUi::switch($attributes, $eVariety['notGrown'] === FALSE, s("Oui"), s("Non"));

	}

	protected function getForm(Participant $eParticipant, Variety $eVariety, \Collection $cCriterion, bool $corrected, bool $canWrite): string {

		$form = new \util\FormUi();

		// Sans `data-ajax-form`, dont l'envoi ne passerait pas par la file de `TrialEntry`.
		$attributes = $canWrite ? [
			'class' => 'trial-entry-form',
			'data-url' => $corrected ? '/trial/value:doCorrect' : '/trial/value:doSave',
			'onsubmit' => 'TrialEntry.submit(this)',
		] : [];

		$h = $form->open(NULL, $attributes);

			$h .= $form->hidden('participant', $eParticipant);
			$h .= $form->hidden('variety', $eVariety);

			foreach($cCriterion as $criterionId => $eCriterion) {

				$eValue = $eVariety['cValue']->offsetExists($criterionId) ? $eVariety['cValue'][$criterionId] : new Value();
				$cPhoto = $eVariety['ccPhoto']->offsetExists($criterionId) ? $eVariety['ccPhoto'][$criterionId] : new \Collection();

				$h .= $form->hidden('criteria[]', $criterionId);
				$h .= $this->getRow($form, $eParticipant, $eVariety, $eCriterion, $eValue, $cPhoto, $corrected, $canWrite);

			}

			if($canWrite) {
				$h .= '<div class="util-deck-row">';
					// Le champ quitté par ce clic s'enregistre d'abord, et `Ajax.Query` désactive pendant ce temps les boutons
					// d'envoi du formulaire : le clic serait perdu.
					$h .= $form->button(s("Sauvegarder"), ['class' => 'btn btn-primary btn-lg', 'onclick' => 'TrialEntry.submit(this.form)']);
				$h .= '</div>';
			}

		$h .= $form->close();

		return $h;

	}

	protected function getRow(\util\FormUi $form, Participant $eParticipant, Variety $eVariety, Criterion $eCriterion, Value $eValue, \Collection $cPhoto, bool $corrected, bool $canWrite): string {

		$index = Value::getIndex($eVariety, $eCriterion);

		// Une ligne de deck aligne ses enfants en rangée : la pile qui la remplit met le champ, la
		// remarque et les photos sous le nom, et le refus passe sous la pile.
		$h = '<div class="util-deck-row flex-wrap util-refusal-row" data-wrapper="'.$this->getWrappers($eVariety, $eCriterion).'">';
			$h .= '<div class="util-stack util-stack-xs trial-entry-row">';

				$h .= '<div class="flex-justify-space-between flex-align-center flex-wrap trial-entry-row-head">';
					$h .= '<div class="util-deck-row-name text-break">';
						$h .= ($eCriterion['overall'] ? s("Note globale") : encode($eCriterion['name']));
						if($eCriterion['type'] === Criterion::PHOTO) {
							$h .= ' <span class="util-annotation">'.p("{value} photo au plus", "{value} photos au plus", Photo::MAX).'</span>';
						}
					$h .= '</div>';
					if($this->isInline($eCriterion, $canWrite)) {
						$h .= '<div>'.$this->getField($form, $eVariety, $eCriterion, $eValue, $canWrite).'</div>';
					}
				$h .= '</div>';

				if($this->isInline($eCriterion, $canWrite) === FALSE) {
					$h .= '<div>'.$this->getField($form, $eVariety, $eCriterion, $eValue, $canWrite).'</div>';
				}

				$h .= $this->getInfo($eVariety, $eCriterion);

				// Le taux de sucre proposé aux arbres fruitiers demande comment il a été mesuré.
				if($eCriterion['hasNote']) {

					if($canWrite) {
						$h .= '<div>'.$form->textarea('note['.$index.']', $eValue->empty() ? NULL : $eValue['note'], ['rows' => 1, 'placeholder' => $eCriterion->isSugar() ? s("Comment l'avez-vous mesuré ?") : s("Votre remarque")]).'</div>';
					} else if($eValue->notEmpty() and $eValue['note'] !== NULL) {
						// Une remarque figée se lit : elle n'a pas de champ à tenir, seulement son texte.
						$h .= '<div class="util-annotation">'.\util\TextUi::multiline($eValue['note']).'</div>';
					}

				}

				if($eCriterion->acceptPhotos()) {
					$h .= '<div>'.new PhotoUi()->getGallery($eParticipant, $eVariety, $eCriterion, $cPhoto, $corrected, $canWrite).'</div>';
				}

			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * Ce que la case affiche sous son champ, d'après ce qui est enregistré : le rendement calculé et la
	 * mention de correction. Le bloc reste en place, masqué, quand il n'a rien à dire, pour que
	 * l'enregistrement trouve où le rendre.
	 */
	public function getInfo(Variety $eVariety, Criterion $eCriterion): string {

		$eValue = $eVariety['cValue']->offsetExists($eCriterion['id']) ? $eVariety['cValue'][$eCriterion['id']] : new Value();

		$h = '';

		if($eCriterion['type'] === Criterion::YIELD) {

			$yield = $eValue->empty() ? NULL : $eValue->getYield();

			if($yield !== NULL) {
				$h .= '<div class="util-annotation">'.s("soit {value}", '<b>'.self::getYield($eCriterion, $yield).'</b>').'</div>';
			}

		}

		if(
			$eValue->notEmpty() and
			$eValue->isCorrected()
		) {
			$h .= '<div class="util-annotation">'.s("Corrigée par l'équipe de l'essai").'</div>';
		}

		return '<div id="trial-entry-info-'.$eVariety['id'].'-'.$eCriterion['id'].'"'.($h === '' ? ' class="hide"' : '').'>'.$h.'</div>';

	}

	// Les champs courts tiennent à droite du nom, les autres passent dessous. Une valeur figée n'a plus de champ à loger.
	protected function isInline(Criterion $eCriterion, bool $canWrite): bool {

		if($canWrite === FALSE) {
			return FALSE;
		}

		return match($eCriterion['type']) {
			Criterion::RATING, Criterion::NUMBER, Criterion::DATE, Criterion::BOOLEAN => TRUE,
			Criterion::YIELD, Criterion::SYMPTOM, Criterion::CHOICE_SINGLE, Criterion::CHOICE_MULTIPLE, Criterion::TEXT, Criterion::PHOTO => FALSE,
		};

	}

	// Les erreurs d'une case se rattachent à sa ligne, sous les noms que `buildIndex()` leur donne.
	protected function getWrappers(Variety $eVariety, Criterion $eCriterion): string {

		$index = Value::getIndex($eVariety, $eCriterion);

		$properties = Value::getPropertiesByCriterion($eCriterion);
		$properties[] = 'choices';

		return implode(' ', array_map(fn(string $property) => $property.'['.$index.']', $properties));

	}

	/**
	 * Le champ d'une case, selon le type du critère. Seule méthode à rendre un champ : la valeur
	 * reprise des séries viendra s'y poser.
	 */
	public function getField(\util\FormUi $form, Variety $eVariety, Criterion $eCriterion, Value $eValue, bool $canWrite): string {

		$index = Value::getIndex($eVariety, $eCriterion);

		$value = fn(string $property) => $eValue->empty() ? NULL : $eValue[$property];

		// Une valeur figée est du texte, jamais un contrôle désactivé. La note et les photos ont déjà leur lecture.
		if($canWrite === FALSE and in_array($eCriterion['type'], [Criterion::RATING, Criterion::PHOTO], TRUE) === FALSE) {
			return $this->getFrozen($eCriterion, $eValue);
		}

		return match($eCriterion['type']) {

			Criterion::RATING => $this->getRatingField($form, $index, $value('rating'), $canWrite),

			Criterion::SYMPTOM => $this->getSymptomField($form, $index, $value('rating')),

			Criterion::NUMBER => $eCriterion['unit'] === NULL ?
				$form->text('number['.$index.']', $value('number'), ['inputmode' => 'decimal']) :
				$form->inputGroup(
					$form->text('number['.$index.']', $value('number'), ['inputmode' => 'decimal']).
					$form->unit(encode($eCriterion['unit']))
				),

			Criterion::YIELD => '<div class="flex-align-center flex-wrap trial-entry-yield">'.
				$form->inputGroup(
					$form->text('weight['.$index.']', $value('weight'), ['inputmode' => 'decimal']).
					$form->unit(s("kg récoltés"))
				).
				$form->inputGroup(
					$form->text('quantity['.$index.']', $value('quantity'), ['inputmode' => match($eCriterion['yieldBasis']) {
						Criterion::SQUARE_METER => 'decimal',
						Criterion::PLANT => 'numeric',
					}]).
					$form->unit(match($eCriterion['yieldBasis']) {
						Criterion::SQUARE_METER => s("m²"),
						Criterion::PLANT => $eCriterion['trial']->isFruit() ? s("arbres") : s("plants"),
					})
				).
			'</div>',

			Criterion::DATE => $form->date('date['.$index.']', $value('date')),

			Criterion::CHOICE_SINGLE => $form->radios(
				'choices['.$index.'][]',
				$eCriterion['cCriterionChoice']->makeArray(fn(CriterionChoice $eCriterionChoice) => encode($eCriterionChoice['name']), preserveKeys: TRUE),
				($eValue->empty() or $eValue['cValueChoice']->empty()) ? '' : $eValue['cValueChoice']->first()['choice']['id'],
				['columns' => 1, 'placeholder' => s("Sans réponse")]
			),

			Criterion::CHOICE_MULTIPLE => $form->checkboxes(
				'choices['.$index.'][]',
				$eCriterion['cCriterionChoice']->makeArray(fn(CriterionChoice $eCriterionChoice) => encode($eCriterionChoice['name']), preserveKeys: TRUE),
				$eValue->empty() ? [] : $eValue['cValueChoice']->getKeys(),
				['columns' => 1]
			),

			// Le choix vide prend l'id de « non » (`inputRadio()` suffixe crc32('') = 0) : il reçoit le sien.
			Criterion::BOOLEAN => $form->yesNo('boolean['.$index.']', $value('boolean'), [
				'required' => FALSE,
				'placeholder' => s("Sans réponse"),
				'callbackRadioAttributes' => fn($option) => ($option === NULL) ? ['id' => 'boolean['.$index.']Empty'] : [],
			]),

			Criterion::TEXT => $form->textarea('text['.$index.']', $value('text'), ['rows' => 2, 'placeholder' => s("Ce que vous avez observé")]),

			Criterion::PHOTO => '',

		};

	}

	/**
	 * La valeur d'une case qui ne se saisit plus (essai clôturé, lecture seule), dans le type du critère :
	 * la valeur telle qu'elle a été saisie, sans champ désactivé. Une case vide le dit.
	 */
	protected function getFrozen(Criterion $eCriterion, Value $eValue): string {

		if($eValue->empty()) {
			return $this->getNoAnswer();
		}

		$text = match($eCriterion['type']) {
			Criterion::SYMPTOM => ($eValue['rating'] === NULL) ? '' : s("{value} sur 5", '<b>'.$eValue['rating'].'</b>').'<div class="util-annotation">'.SynthesisUi::getTypeLabel($eCriterion).'</div>',
			Criterion::NUMBER => ($eValue['number'] === NULL) ? '' : \util\TextUi::number((float)$eValue['number'], NULL).(($eCriterion['unit'] === NULL) ? '' : ' '.encode($eCriterion['unit'])),
			Criterion::YIELD => implode(', ', array_filter([
				($eValue['weight'] === NULL) ? '' : \util\TextUi::number((float)$eValue['weight'], NULL).' '.s("kg récoltés"),
				($eValue['quantity'] === NULL) ? '' : \util\TextUi::number((float)$eValue['quantity'], NULL).' '.match($eCriterion['yieldBasis']) {
					Criterion::SQUARE_METER => s("m²"),
					Criterion::PLANT => $eCriterion['trial']->isFruit() ? s("arbres") : s("plants"),
				},
			])),
			Criterion::DATE => ($eValue['date'] === NULL) ? '' : \util\DateUi::numeric($eValue['date']),
			Criterion::BOOLEAN => ($eValue['boolean'] === NULL) ? '' : ($eValue['boolean'] ? s("Oui") : s("Non")),
			Criterion::CHOICE_SINGLE, Criterion::CHOICE_MULTIPLE => encode(SynthesisUi::getChoiceNames($eCriterion, $eValue['cValueChoice'])),
			Criterion::TEXT => ($eValue['text'] === NULL) ? '' : \util\TextUi::multiline($eValue['text']),
			Criterion::RATING, Criterion::PHOTO => '',
		};

		return ($text === '') ? $this->getNoAnswer() : '<div>'.$text.'</div>';

	}

	protected function getNoAnswer(): string {

		return '<span class="util-annotation">'.s("Sans réponse").'</span>';

	}

	// Une note qui ne se saisit pas se lit, elle ne se présente pas en étoiles cliquables.
	protected function getRatingField(\util\FormUi $form, string $index, ?int $rating, bool $canWrite): string {

		if($canWrite) {
			return \main\DesignUi::getRatingField($form, 'rating['.$index.']', $rating);
		}

		return ($rating === NULL) ? $this->getNoAnswer() : \main\DesignUi::getRating($rating);

	}

	/**
	 * Une note de symptômes en cinq cases numérotées, les deux bouts de l'échelle nommés dessous : elle
	 * se lit à l'envers d'une note, que des étoiles diraient d'autant meilleure qu'elle est haute.
	 */
	protected function getSymptomField(\util\FormUi $form, string $index, ?int $rating): string {

		$h = '<div>';
			$h .= $form->segments('rating['.$index.']', array_combine(range(1, 5), range(1, 5)), $rating, [
				'class' => 'util-segments-scale',
			]);
			$h .= '<div class="util-segments-scale-ends util-annotation"><span>'.s("Aucun symptôme").'</span><span>'.s("Attaque très forte").'</span></div>';
		$h .= '</div>';

		return $h;

	}

	public static function getYield(Criterion $eCriterion, float $yield): string {

		return match($eCriterion['yieldBasis']) {
			Criterion::SQUARE_METER => s("{value} kg/m²", \util\TextUi::number($yield, 2)),
			Criterion::PLANT => $eCriterion['trial']->isFruit() ?
				s("{value} kg/arbre", \util\TextUi::number($yield, 2)) :
				s("{value} kg/plant", \util\TextUi::number($yield, 2)),
		};

	}

}
?>
