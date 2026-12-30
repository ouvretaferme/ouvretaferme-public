<?php
new AdaptativeView('create', function($data, PanelTemplate $t) {
	return new \trial\ParticipantUi()->create($data->eTrial, $data->cUserCandidate, $data->cParticipant, $data->ccStructure);
});
?>
