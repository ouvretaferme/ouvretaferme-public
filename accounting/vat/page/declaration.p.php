<?php

new \vat\DeclarationPage(function($data) {

	\structure\StructureLib::load($data, accounting: TRUE);

	$data->eStructure->validate('canManageAccounting');

	if($data->eStructure->usesAccounting() === FALSE) {
		throw new RedirectAction('/comptabilite/parametrer?structure='.$data->eStructure['id']);
	}

})
	->read('updateRefund', function($data) {

		// Le montant de la case, que le formulaire n'a peut-être pas encore sauvegardé
		$data->e['refundAmount'] = GET('amount', 'int', (int)$data->e->getRefundRequested());

		if($data->e['refundMethod'] === NULL) {
			$data->e['refundMethod'] = \vat\Declaration::BANK;
		}

		if($data->e['refundPlace'] === NULL) {
			$data->e['refundPlace'] = \financialYear\FinancialYearLib::getDeclarant($data->eStructure, $data->e['financialYear'])['legalCity'];
		}

		throw new ViewAction($data);

	}, validate: ['canUpdate', 'acceptRefund'])
	/**
	 * Les refus des seuls champs déjà quittés. L'événement et le mode de remboursement sont toujours
	 * construits : les autres refus en dépendent, et ils n'en lèvent jamais.
	 */
	->write('doCheckRefund', function($data) {

		$touched = POST('touched', 'array', []);

		// L'IBAN se saisit sur le compte choisi : il ne se contrôle pas sans lui
		if(in_array('iban', $touched)) {
			$touched[] = 'refundBankAccount';
		}

		$properties = array_values(array_filter(
			\vat\DeclarationLib::getPropertiesUpdate(),
			fn($property) => in_array($property, ['refundEvent', 'refundMethod']) or in_array($property, $touched)
		));

		$fw = new FailWatch();

		$data->e->build($properties, $_POST);

		if(in_array('iban', $touched)) {
			\vat\DeclarationLib::buildRefundIban($data->e, $_POST);
		}

		$fw->validate();

		throw new VoidAction();

	}, validate: ['canUpdate', 'acceptRefund'])
	->write('doUpdateRefund', function($data) {

		$properties = \vat\DeclarationLib::getPropertiesUpdate();

		$fw = new FailWatch();

		$data->e->build($properties, $_POST);

		$eBankAccountIban = \vat\DeclarationLib::buildRefundIban($data->e, $_POST);

		$fw->validate();

		\vat\DeclarationLib::updateRefund($data->e, $properties, $eBankAccountIban);

		// updateRefund() relit sous verrou la garde lue par la page, et nomme son refus
		$fw->validate();

		$data->requestedField = $data->e->getCerfaClass()::REFUND_REQUESTED_FIELD;

		throw new ViewAction($data);

	}, validate: ['canUpdate', 'acceptRefund'])
	// Journalisé ici plutôt que dans DeclarationLib::update(), que toute écriture d'une déclaration emprunte
	->doUpdateProperties('doUpdateRefundReceived', ['refundReceived'], function($data) {

		\securing\LogLib::createByValues(\securing\LogSetting::EVENT_VAT_REFUND_RECEIVED, $data->e);

		throw new ReloadAction();

	}, validate: ['canUpdate', 'acceptUpdateRefundReceived'])
	->read('downloadRefund', function($data) {

		$content = \vat\RefundLib::generatePdf($data->eStructure, $data->e);

		throw new PdfAction($content, new \vat\RefundUi()->getFilename($data->e));

	}, validate: ['canRead', 'acceptDownloadRefund'])
	->write('doReset', function($data) {

		$fw = new FailWatch();

		// Comme le dépôt, la page ne valide pas acceptReset() : reset() le relit sous verrou et nomme le refus, qu'un
		// onglet resté ouvert pendant un dépôt doit lire, au lieu de la page d'erreur d'une garde
		\vat\DeclarationLib::reset($data->e);

		$fw->validate();

		throw new ReloadAction('vat', 'Declaration::reset');

	}, validate: ['canWrite'])
	->write('doCreateOperations', function($data) {

		$hasVatFromDate = \structure\ConfigurationLib::getConfigurationForDate($data->eStructure, 'hasVat', $data->e['from']);
		if($hasVatFromDate === FALSE) {
			throw new UnsupportedException();
		}

		$fw = new FailWatch();

		\financialYear\HasVatLib::check($data->eStructure, \financialYear\FinancialYearLib::getByDate($data->e['from']));

		$fw->validate();

		$eFinancialYear = \vat\VatLib::getFinancialYearForOperations();
		if($eFinancialYear->empty()) {
			throw new FailAction('vat\Vat::createOperations.noFinancialYear');
		}

		// La page ne valide pas acceptAccount() : createOperations() le relit sous verrou et nomme le refus, qu'un
		// second envoi parti de la même page doit lire, au lieu de la page d'erreur d'une garde
		\vat\VatLib::createOperations($data->eStructure, $data->e, $eFinancialYear);

		throw new ReloadAction('vat', 'Declaration::operationsCreated');

	}, validate: ['canWrite'])
	->write('doUpdateDeclareStatus', function($data) {

		$fw = new FailWatch();

		// La page ne valide pas acceptDeclare() : declare() le relit sous verrou et nomme le refus, qu'un onglet resté
		// ouvert pendant un dépôt ou un envoi doit lire, au lieu de la page d'erreur d'une garde
		$validated = \vat\DeclarationLib::declare($data->e);

		$fw->validate();

		// Le message ne promet de validation que si le dépôt en a fait une : jamais au livre des recettes, ni pour une
		// déclaration qui ne prend aucune écriture à valider
		if($validated) {
			throw new ReloadAction('vat', 'Declaration::status.declaredValidated');
		} else {
			throw new ReloadAction('vat', 'Declaration::status.declared');
		}
	}, validate: ['canWrite'])
	->write('doReopen', function($data) {

		$fw = new FailWatch();

		// Comme le dépôt, la réouverture se refuse sous verrou : un envoi parti depuis l'affichage de la page la ferme
		\vat\DeclarationLib::reopen($data->e);

		$fw->validate();

		throw new ReloadAction('vat', 'Declaration::reopened');
	}, validate: ['canWrite'])
	->write('doUpdateAccountStatus', function($data) {

		$fw = new FailWatch();

		// Comme la comptabilisation par ses écritures, le passage se refuse sous verrou
		\vat\DeclarationLib::account($data->e);

		$fw->validate();

		throw new ReloadAction('vat', 'Declaration::status.accounted');
	}, validate: ['canWrite'])
	->write('doUpdatePaymentStatus', function($data) {

		$fw = new FailWatch();

		// La page ne valide pas acceptPay() : pay() le relit sous verrou et nomme le refus, qu'un second envoi parti de la
		// même page doit lire, au lieu de la page d'erreur d'une garde
		\vat\DeclarationLib::pay($data->e);

		$fw->validate();

		throw new ReloadAction('vat', 'Declaration::status.paid');
	}, validate: ['canWrite'])
;
