<?php
new AdaptativeView('/ferme/{id}/adherents', function($data, AmapTemplate $t) {

	$t->title = s("Adhérents · {value}", $data->eStructure['name']);

	$t->nav = 'amap-customer';
	$t->subNav = 'customer';

	$uiCustomer = new \amap\CustomerUi();

	$t->mainTitle = $uiCustomer->getTitle($data->eStructure, $data->counts, $data->customersFound, $data->status, $data->months, $data->monthCurrent, level: $t->getTitleLevel(), help: $data->help, omnibox: $uiCustomer->getOmnibox($data->eStructure, $data->counts, $data->status, $data->search));

	$t->mainFilter = $uiCustomer->getFilters($data->eStructure, $data->counts, $data->status);
	$t->mainFigures = $uiCustomer->getFigures($data->eStructure, $data->membershipAmount, $data->membershipAmountRetired, $data->search);

	echo $uiCustomer->getWithout($data->eStructure, $data->counts, $data->status, $data->search, $data->without);
	echo $uiCustomer->getList($data->eStructure, $data->cCustomer, $data->counts, $data->status, $data->page, $data->columns, $data->membershipCreate, search: $data->search, list: TRUE, eConfiguration: $data->eConfiguration);

});

new AdaptativeView('create', function($data, PanelTemplate $t) {
	return new \amap\CustomerUi()->create($data->e, $data->eConfiguration, $data->households);
});

/**
 * « Ajouter et saisir le suivant » : le panneau se rend vidé à sa place, et la liste se recharge dessous
 * sans le fermer. Le succès nomme l'adhérent ajouté, ce qu'un rechargement par `ReloadAction` perdrait
 * au chargement complet de la page, une adresse ne portant pas les options d'un message.
 */
new AdaptativeView('doCreate', function($data, AjaxTemplate $t) {

	$t->qs('#panel-amap-customer-create')->replacePanel(new \amap\CustomerUi()->create($data->e, $data->eConfiguration, $data->households));
	$t->qs('#panel-amap-customer-create [name="firstName"]')->focus();
	$t->js()->success('amap', 'Customer::created', ['name' => $data->eCustomerCreated->getName()]);
	$t->ajaxReload(purgeLayers: FALSE);

});

new AdaptativeView('/adherent/{id}', function($data, AmapTemplate $t) {

	$t->title = s("Adhérent {value}", $data->e->getName());

	$t->nav = 'amap-customer';
	$t->subNav = NULL;

	$uiCustomer = new \amap\CustomerUi();

	$t->mainTitle = $uiCustomer->getOneTitle($data->e, $data->membership, level: $t->getTitleLevel());
	echo $uiCustomer->getOne($data->e, $data->duties, $data->membershipCreate);
	echo new \amap\WalletUi()->getByMember($data->e['cCustomerWallet']);
	echo $uiCustomer->getOneTabs($data->e, $data->duties);
	echo new \amap\MembershipUi()->getHistory($data->cMembership);

});

new AdaptativeView('update', function($data, PanelTemplate $t) {
	return new \amap\CustomerUi()->update($data->e);
});

/**
 * Sur la fiche, la ligne de l'adresse est seule remplacée quand l'adhérent avait une adresse, en a encore
 * une et n'avait aucune invitation : le bloc « Pas d'adresse e-mail », la ligne « Compte » et l'invitation
 * de la roue de la tête lisent l'adresse et l'invitation, et la page se recharge dans tous les autres cas.
 *
 * Dans la liste « Dans l'AMAP », chaque ligne a sa case, la sortie de l'AMAP en étant toujours un
 * geste (`CustomerUi::getBatchAccepted()`) : la ligne la garde cochée, seuls ses gestes changent, et la
 * barre se recompte.
 */
new AdaptativeView('doUpdateEmail', function($data, AjaxTemplate $t) {

	if($data->origin === 'customer') {

		if($data->e['oldEmail'] !== NULL and $data->e['email'] !== NULL and $data->eInviteBefore->empty()) {
			$t->qs('#'.\amap\CustomerUi::getFieldId($data->e, 'email'))->outerHtml(new \amap\CustomerUi()->getEmailField($data->e, 'customer'));
		} else {
			$t->ajaxReload(purgeLayers: FALSE);
		}

		return;

	}

	$eCustomerBefore = new \selling\Customer(['email' => $data->e['oldEmail']] + $data->e->getArrayCopy());

	$payment = $data->eConfiguration->notEmpty();

	$batchBefore = \amap\CustomerUi::getBatchAccepted($eCustomerBefore, $data->membershipCreate, TRUE, $payment);
	$batch = \amap\CustomerUi::getBatchAccepted($data->e, $data->membershipCreate, TRUE, $payment);

	$t->qs('#'.\amap\CustomerUi::getNameId($data->e))->outerHtml(new \amap\CustomerUi()->getNameCell($data->e, 'list'));

	// Une adresse écrite ajoute des gestes sans en retirer : la case, déjà là, ne change que de gestes.
	if($batch !== $batchBefore) {
		$t->qs('#'.\amap\CustomerUi::getSelectId($data->e).' [name="batch[]"]')->setAttribute('data-batch', implode(' ', $batch));
		$t->js()->eval('AmapCustomer.changeSelection()');

	}

	$without = '#'.\amap\CustomerUi::getWithoutId('withoutEmail');

	$t->qs($without.' .util-counter')->innerHtml((string)$data->without['withoutEmail']);

	if($data->without['withoutEmail'] > 0) {
		$t->qs($without)->removeClass('hide');
	} else {
		$t->qsa($without.':not(.is-active)')->addClass('hide');
	}

});

new AdaptativeView('doUpdatePhone', function($data, AjaxTemplate $t) {
	$t->qs('#'.\amap\CustomerUi::getFieldId($data->e, 'phone'))->outerHtml(new \amap\CustomerUi()->getPhoneField($data->e));
});

new AdaptativeView('retire', function($data, PanelTemplate $t) {
	return new \amap\CustomerUi()->retire($data->e, $data->referents);
});

new AdaptativeView('restore', function($data, PanelTemplate $t) {
	return new \amap\CustomerUi()->restore($data->e, $data->origin, $data->alone);
});

new AdaptativeView('retireCollection', function($data, PanelTemplate $t) {
	return new \amap\CustomerUi()->retireCollection($data->cCustomerRetire, $data->cCustomerStay, $data->referents);
});

// Personne n'est sorti : le panneau de la sortie, encore ouvert, est remplacé sur place par le message.
new AdaptativeView('doRetireCollection', function($data, AjaxTemplate $t) {
	$t->qs('#panel-amap-customer-retire-collection')->replacePanel(new \amap\CustomerUi()->retireCollectionNone($data->cCustomerStay));
});

new AdaptativeView('createMembershipCollection', function($data, PanelTemplate $t) {
	return new \amap\MembershipUi()->createCollection($data->e, $data->c, $data->cMethod);
});
?>
