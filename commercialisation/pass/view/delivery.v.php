<?php
new AdaptativeView('/ferme/{id}/abonnements/livraisons/{date}', function($data, StructureTemplate $t) {

	$t->title = s("Livraisons du {value}", \pass\PassUi::getDate($data->date));
	$t->canonical = \pass\DeliveryUi::urlDate($data->eStructure, $data->date);

	$t->nav = 'selling';
	$t->subNav = 'pass';

	$t->mainTitle = \pass\DeliveryUi::getDateTitle($data->eStructure, $data->date, $data->cDelivery, $data->cOfferClosed);

	echo new \pass\DeliveryUi()->getDate($data->eStructure, $data->date, $data->due, $data->cDelivery, $data->products, $data->cOfferClosed, $data->owed, $data->creatable, $data->closable, $data->search);

});

new AdaptativeView('closeDate', function($data, PanelTemplate $t) {
	return new \pass\DeliveryUi()->closeDate($data->eStructure, $data->eOffer, $data->date, $data->late, $data->closableDates, $data->cDelivery, $data->done, $data->cOfferRefused, $data->cOfferCount);
});

new AdaptativeView('reopenDate', function($data, PanelTemplate $t) {
	return new \pass\DeliveryUi()->reopenDate($data->eStructure, $data->eOffer, $data->reopenDates);
});

/**
 * Au stand, les abonnés se marquent l'un après l'autre dans la page de la date, qui se relit à sa place avec la
 * recherche gardée dans son adresse.
 */
new JsonView('doDone', function($data, AjaxTemplate $t) {

	$t->js()->success('pass', 'Delivery::done', ['customer' => $data->e['pass']['customer']->getName()]);
	$t->ajaxReloadLayer();

});

/**
 * « Remettre à livrer » s'ouvre par-dessus la liste de la date ou la fiche de l'abonnement. Relire le calque relirait
 * le panneau lui-même, dont l'adresse est en tête de l'historique et que le geste vient de fermer : il se ferme, et sa
 * fermeture relit ce qu'il couvrait, la liste à sa place avec sa recherche, ou la fiche.
 */
new JsonView('doUndo', function($data, AjaxTemplate $t) {

	// Remise à livrer depuis « Corriger une livraison » ou depuis son propre panneau
	$panel = (POST('origin') === 'correct') ? '#panel-pass-correct' : '#panel-pass-undo';

	$t->qs($panel)->setAttribute('data-close', 'reload');
	$t->js()->success('pass', 'Delivery::undo', ['customer' => $data->e['pass']['customer']->getName()]);
	$t->js()->closePanel($panel);

});

// Le même panneau, ouvert sur la page de la date ou sur l'onglet des dates, dont le message mène à la date
new JsonView('undoCollection', function($data, AjaxTemplate $t) {
	$t->pushPanel(new \pass\DeliveryUi()->undoCollection($data->eStructure, $data->date, $data->ids, $data->idsPrepared, $data->origin, $data->cDelivery, $data->cDeliveryUndone, $data->cDeliveryPrepared, $data->cDeliveryLeft));
});

new JsonView('cancelCollection', function($data, AjaxTemplate $t) {
	$t->pushPanel(new \pass\DeliveryUi()->cancelCollection($data->eStructure, $data->date, $data->from, $data->ids, $data->cDelivery, $data->cDeliveryRefused, $data->effects, $data->left));
});

new JsonView('doUpdateCanceledCollection', function($data, AjaxTemplate $t) {

	// Le refus s'affiche une fois la page relue : la fermeture du panneau l'emporterait
	if($data->done === 0) {
		$t->ajaxReload();
		$t->js()->errors($data->fw);
		return;
	}

	$t->qs('#panel-pass-delivery-cancel')->setAttribute('data-close', 'reload');
	$t->js()->success('pass', 'Delivery::canceledCollection', ['date' => $data->date, 'count' => $data->done, 'skipped' => $data->skipped, 'failed' => $data->failed, 'creditNotes' => $data->creditNotes, 'amount' => $data->amount]);
	$t->js()->closePanel('#panel-pass-delivery-cancel');

});

/**
 * Un changement d'état sur des livraisons. Le message nomme la date depuis l'onglet, et le client depuis la page d'une date quand
 * il n'y en a qu'un ; pour Préparé, que le menu montre déjà, il ne dit que les livraisons restées en l'état. Un panneau se ferme,
 * et sa fermeture relit ce qu'il couvrait (`doUndo`).
 */
new JsonView(['doUpdateDeliveredCollection', 'doUpdatePreparedCollection', 'doUpdateConfirmedCollection'], function($data, AjaxTemplate $t) {

	if($data->status !== \selling\Sale::PREPARED or $data->skipped > 0) {

		$options = ['status' => $data->status, 'count' => $data->done, 'skipped' => $data->skipped];

		if($data->origin === 'dates') {
			$t->js()->success('pass', 'Delivery::statusDates', $options + ['structure' => $data->eStructure, 'dates' => $data->dates]);
		} else {
			$t->js()->success('pass', 'Delivery::statusCollection', $options + ['customer' => ($data->done === 1) ? $data->cDeliveryUpdated->first()['pass']['customer']->getName() : NULL]);
		}

	}

	if($data->isPanel) {
		$t->qs('#panel-pass-undo')->setAttribute('data-close', 'reload');
		$t->js()->closePanel('#panel-pass-undo');
	} else {
		$t->ajaxReloadLayer();
	}

});

new HtmlView('getPdf', function($data, PdfTemplate $t) {

	$t->title = \pass\DeliveryUi::getPdfFilename($data->date);

	echo new \pass\DeliveryUi()->getPdf($data->eStructure, $data->date, $data->ccDelivery, $data->deliveries, $data->unpaid, $data->products, $data->cOfferClosed, $data->phone);

});

new HtmlView('getPdfDates', function($data, PdfTemplate $t) {

	$t->title = \pass\DeliveryUi::getPdfDatesFilename(array_keys($data->sheets));

	echo new \pass\DeliveryUi()->getPdfDates($data->eStructure, $data->sheets, $data->phone);

});

new AdaptativeView('createSales', function($data, PanelTemplate $t) {
	return new \pass\DeliveryUi()->createSales($data->eStructure, $data->date, $data->cDelivery, $data->cDeliveryOther);
});

new AdaptativeView('undo', function($data, PanelTemplate $t) {
	return new \pass\DeliveryUi()->undo($data->e, $data->eDeliveryUndone);
});

new AdaptativeView('correct', function($data, PanelTemplate $t) {
	return new \pass\DeliveryUi()->correct($data->cDelivery[$data->e['id']], $data->cDelivery, $data->cDeliveryUndone);
});

new AdaptativeView('summary', function($data, PanelTemplate $t) {
	return new \pass\DeliveryUi()->getSummary($data->dates, $data->turnovers, $data->ccItemProduct, $data->ccItemCustomer);
});

new AdaptativeView('cancel', function($data, PanelTemplate $t) {
	return new \pass\DeliveryUi()->cancel($data->e, $data->cDelivery, $data->planned, $data->done, $data->last, $data->origin);
});

new AdaptativeView('move', function($data, PanelTemplate $t) {
	return new \pass\DeliveryUi()->move($data->e, $data->cDelivery, $data->takenDates);
});
?>
