<?php
new AdaptativeView('/ferme/{id}/distributions', function($data, AmapTemplate $t) {

	$t->title = s("Distributions · {value}", $data->eStructure['name']);

	$t->nav = 'amap-distribution';
	$t->subNav = 'distribution';

	$uiDistribution = new \amap\DistributionUi();

	$t->mainTitle = $uiDistribution->getTitle($data->eStructure, $data->seasonMissing, $data->hasDistribution, $data->hasUpcoming, $data->seasonCreate, $data->select, $data->months, level: $t->getTitleLevel(), help: $data->help);

	echo $uiDistribution->getCollectionUpdated($data->added, $data->notified, $data->unchanged);
	echo $uiDistribution->getPointDefault($data->eStructure, $data->ePointDefault);
	echo $uiDistribution->getSalesLeft($data->cDistributionSalesLeft);
	echo $uiDistribution->getScreen($data->eStructure, $data->cDistributionShown, $data->cDistributionFollowing, $data->cDistributionComing, $data->calendar, $data->pointLegend, $data->cDistributionCanceled, $data->cDistributionHolderOff, $data->eDistributionUnfolded, $data->duties, $data->summary, $data->seasonMissing, $data->hasDistribution, $data->seasonCreate, $data->select, $data->past, $data->hasPast);

});

new AdaptativeView('createCollection', function($data, PanelTemplate $t) {
	return new \amap\DistributionUi()->createCollection($data->eStructure, $data->calendar, $data->weekdays, $data->ePointDefault, $data->eConfiguration, $data->producers);
});

new AdaptativeView('updateDates', function($data, PanelTemplate $t) {
	return new \amap\DistributionUi()->updateDates($data->eStructure, $data->calendar, $data->weekdays, $data->ePointDefault, $data->eConfiguration);
});

/** Des dates recochées ou décochées : l'écran se recharge sur ce qui a changé, puis le panneau de leur geste s'ouvre sur elles. */
new JsonView('doUpdateDates', function($data, AjaxTemplate $t) {

	$t->ajaxRedirect($data->url, purgeLayers: TRUE);

	$cancel = array_values($data->cDistributionCancel->getIds());

	$t->js()->ajax('GET', $data->cDistributionRestore->empty() ?
		\amap\DistributionUi::urlCancelCollection($cancel) :
		\amap\DistributionUi::urlRestoreCollection(array_values($data->cDistributionRestore->getIds()), $cancel));

});

/** Le rétablissement parti de « Modifier les dates », qui a aussi décoché des dates : leur panneau suit. */
new JsonView('doRestoreCollection', function($data, AjaxTemplate $t) {

	$t->ajaxReload();
	$t->js()->success('amap', 'Distribution::restoredCollection', $data->success);
	$t->js()->ajax('GET', \amap\DistributionUi::urlCancelCollection($data->cancel));

});

new AdaptativeView('update', function($data, PanelTemplate $t) {
	return new \amap\DistributionUi()->update($data->e);
});

new AdaptativeView('updateHolders', function($data, PanelTemplate $t) {
	return new \amap\DistributionUi()->updateHolders($data->e, $data->cProducer);
});

new AdaptativeView('cancel', function($data, PanelTemplate $t) {
	return new \amap\DistributionUi()->cancel($data->e, $data->cSubscriptionDistributionDeducted, $data->amountDeducted, $data->cSubscriptionDistributionFollowing, $data->help);
});

new AdaptativeView('postpone', function($data, PanelTemplate $t) {
	return new \amap\DistributionUi()->postpone($data->e, $data->cProducer, $data->eDistributionHolder, $data->datesCreate, $data->help);
});

new AdaptativeView('cancelCollection', function($data, PanelTemplate $t) {
	return new \amap\DistributionUi()->cancelCollection($data->c, $data->cSubscriptionDistributionDeducted, $data->amountDeducted, $data->cSubscriptionDistributionFollowing, $data->cCustomerNotified, $data->cProducerNotified, $data->cCustomerUnreachable, $data->origin, $data->help, $data->cCustomerOrderNotified, $data->cDistributionEmpty);
});

new AdaptativeView('restoreCollection', function($data, PanelTemplate $t) {
	return new \amap\DistributionUi()->restoreCollection($data->c, $data->cSubscriptionDistributionLeft, $data->cCustomerNotified, $data->cProducerNotified, $data->cCustomerUnreachable, $data->cCustomerOrderNotified, $data->notify, $data->origin, $data->cancel);
});

new AdaptativeView('updateSlotCollection', function($data, PanelTemplate $t) {
	return new \amap\DistributionUi()->updateSlotCollection($data->c, $data->pointsSeveral, $data->slotShared, $data->slotOwn, $data->cCustomerNotified, $data->cCustomerOrderNotified, $data->cProducerNotified, $data->cCustomerUnreachable);
});

new JsonView('getCollectionCalendar', function($data, AjaxTemplate $t) {

	$t->push('calendar', \amap\DistributionUi::getDatesCalendar($data->calendar, checkAll: TRUE));

});

new JsonView('getUpdateCalendar', function($data, AjaxTemplate $t) {

	$t->push('calendar', \amap\DistributionUi::getDatesCalendar($data->calendar, checkAll: FALSE));

});
?>
