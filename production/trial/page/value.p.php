<?php
/**
 * L'écran part à chaque champ quitté : un essai clôturé ou des essais désactivés pendant la saisie se
 * disent, au lieu de la page introuvable que rendrait `validate:`. Un droit perdu reste une erreur.
 */
$refuseStale = fn(?string $test) => throw match($test) {
	'acceptWrite', 'acceptCorrect' => new FailAction('trial\Value::trial.closed'),
	default => new NotAllowedAction(error: 'can not validate '.$test)
};

/**
 * L'écriture des cases d'une variété, par le participant (`doSave`) ou par l'équipe qui corrige
 * (`doCorrect`). Les critères viennent de l'essai, jamais du POST : seuls ceux qu'il nomme et que
 * l'essai porte se construisent. Les cases des autres critères s'écrivent même quand l'équipe en a
 * retiré un depuis l'ouverture de l'écran, et la réponse dit alors ce retrait, au champ quitté comme
 * au bouton.
 *
 * Sans retrait, la réponse ne rend que ce que l'écriture change autour des champs de la carte, et le
 * pied de la saisie (`ValueUi::getVariety()`).
 */
new \trial\ParticipantPage()
	->getElement(fn() => trialValueGetParticipant('participant.left'))
	->write('doSave', function($data) {

		trialValueSave($data, corrected: FALSE);

	}, validate: ['canWrite', 'acceptWrite', 'onFail' => $refuseStale]);

new \trial\ParticipantPage()
	->getElement(fn() => trialValueGetParticipant('participant.deleted'))
	->write('doCorrect', function($data) {

		trialValueSave($data, corrected: TRUE);

	}, validate: ['canCorrect', 'acceptCorrect', 'onFail' => $refuseStale]);

// Le participant retiré pendant la saisie n'a plus de ligne : `write()` rendrait une page introuvable avant de lire `onFail`.
function trialValueGetParticipant(string $refusal): \trial\Participant {

	$eParticipant = \trial\ParticipantLib::getById(POST('participant'));

	if($eParticipant->empty()) {
		throw new FailAction('trial\Value::'.$refusal);
	}

	return $eParticipant;

}

function trialValueSave(stdClass $data, bool $corrected): void {

	$eParticipant = $data->e;

	$eVariety = \trial\VarietyLib::getById(POST('variety'))
		->validateProperty('trial', $eParticipant['trial']);

	$criteria = array_unique(POST('criteria', 'int[]'));

	$cCriterionPosted = \trial\CriterionLib::getByTrial($eParticipant['trial'])
		->find(fn(\trial\Criterion $eCriterion) => in_array($eCriterion['id'], $criteria, TRUE));

	$fw = new FailWatch();

	$values = \trial\ValueLib::buildForVariety($eParticipant, $eVariety, $cCriterionPosted, $_POST);

	$fw->validate();

	\trial\ValueLib::saveForVariety($eParticipant, $eVariety, $values, $corrected);

	$fw->validate();

	// Après l'écriture : le critère retiré n'a plus de case, et les autres viennent d'être enregistrées.
	if($cCriterionPosted->count() < count($criteria)) {
		throw new FailAction('trial\Value::criterion.deleted');
	}

	[$cVariety, $data->cCriterion] = \trial\ParticipantLib::prepareEntry($eParticipant);

	$data->eVariety = $cVariety[$eVariety['id']];
	$data->cCriterionPosted = $cCriterionPosted;
	$data->corrected = $corrected;

	// Un champ quitté s'enregistre sans rien dire ; le bouton de la carte attend une réponse (`TrialEntry`).
	$data->submitted = POST('submitted', 'bool');

	throw new ViewAction($data);

}
?>
