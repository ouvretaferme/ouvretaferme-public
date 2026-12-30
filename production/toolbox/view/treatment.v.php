<?php
new AdaptativeView('/ferme/{id}/outils/traitement', function($data, StructureTemplate $t) {

	$t->nav = 'farm';
	$t->subNav = 'treatment';

	$t->title = $data->start ? s("Registre phytosanitaire") : s("Registre phytosanitaire {value}", $data->year);

	$uiTreatment = new \toolbox\TreatmentUi();

	$t->mainTitle = $uiTreatment->getHeader($data->eStructure, $data->years, $data->year, $data->search, $data->start);

	echo \toolbox\TreatmentUi::getTabs($data->eStructure, 'treatments');

	if($data->start) {
		echo $uiTreatment->getStart($data->eStructure);
	} else if($data->cTask->empty() and $data->search->empty()) {
		echo $uiTreatment->getEmptyYear($data->eStructure, $data->eAction, $data->year);
	} else {
		echo $uiTreatment->getReprise($data->eToolReprise);
		echo '<div class="util-stack">';
			echo $uiTreatment->getNav($data->eStructure, $data->eAction, $data->year, $data->search);
			echo $uiTreatment->getBook($data->eStructure, $data->year, $data->search, $data->tasksByMonth, $data->missing);
		echo '</div>';
	}

});

new AdaptativeView('complete', function($data, PanelTemplate $t) {
	return new \toolbox\TreatmentUi()->complete($data->eStructure, \toolbox\TreatmentUi::getCompleteState($data->origin, $data->week, $data->eSeries, $data->year, $data->search), $data->cTaskSelected, $data->cTaskProduct, $data->eTask, $data->origin);
});

/**
 * Le carnet se rend de nouveau. Coché au planning ou dans sa série, le traitement complété se recoche avec le jour
 * choisi, par la voie de l'écran qui l'a coché : la Semaine et le Jour par leur file d'envoi, qui porte l'état de
 * l'écran, la série par sa coche.
 */
new JsonView('doComplete', function($data, AjaxTemplate $t) {

	// Le carnet arrive avec la réponse : le panneau ne le recharge pas en plus, même après un lieu posé (treatment.js).
	if($data->origin === NULL) {
		$t->qs('#panel-treatment-complete')->setAttribute('data-close', 'passthrough');
	}

	$t->js()->closePanel('#panel-treatment-complete');

	$eTask = $data->cTaskSelected->first();

	switch($data->origin) {

		case NULL :
			$t->qs('#treatment-book')->outerHtml(new \toolbox\TreatmentUi()->getBook($data->eStructure, $data->year, $data->search, $data->tasksByMonth, $data->missing));
			$t->js()->success('toolbox', 'Treatment::completed', ['number' => $data->cTaskSelected->count()]);
			break;

		case 'week' :
			$t->js()->eval('PlanningTask.doneById('.$eTask['id'].', '.json_encode($data->doneDate).')');
			break;

		case 'day' :
			$t->js()->eval('PlanningTaskDay.doneById('.$eTask['id'].')');
			break;

		case 'series' :
			$body = \series\TaskUi::getDoneBody($eTask, $data->week, $data->eSeries);
			$t->js()->ajax('post', '/series/task:doUpdateDoneCollection', array_merge(...array_map(fn(array $pair) => [$pair[0] => $pair[1]], $body)) + ['doneDate' => $data->doneDate ?? '']);
			break;

	}

});

new AdaptativeView('getPdf', function($data, PdfTemplate $t) {

	$uiTreatmentPdf = new \toolbox\TreatmentPdfUi();

	$t->title = s("Registre phytosanitaire");

	echo \main\PdfUi::getHeader();
	echo \main\PdfUi::getStructure($data->e, $t->title, s("Année {value}", $data->year));
	echo $uiTreatmentPdf->getFigures($data->year, $data->cTask, $data->cTaskWithout);
	echo $uiTreatmentPdf->getMonths($data->year, $data->tasksByMonth);
	echo \main\PdfUi::getFooter($data->e, note: s("Registre phytosanitaire édité le {date}.", ['date' => \util\DateUi::numeric(\Clock::date(), \util\DateUi::DATE)]));

});
new JsonView('query', function($data, AjaxTemplate $t) {

	$t->push('results', \main\OmniboxUi::getSearchResults(
		\toolbox\TreatmentUi::getSearchQuery($data->search),
		\toolbox\TreatmentUi::getSearchFields($data->search, $data->searchPlant, $data->searchTool),
		\toolbox\TreatmentUi::urlSearch($data->eStructure, $data->year, $data->search),
		$data->query
	));

});
?>
