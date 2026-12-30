<?php
new \structure\StructurePage()
	->update(function($data) {

		$data->eStructure = $data->e;
		$data->eStructure->conf()->validate('canUpdate', 'acceptUpdateVat');

		if($data->eStructure->hasAccounting()) {
			$data->eStructure['eFinancialYear'] = \financialYear\FinancialYearLib::getById(GET('financialYear'));
		}

		$data->ccConfigurationHistory = \structure\ConfigurationHistoryLib::getHistory($data->eStructure);
		$data->vatNext = \structure\ConfigurationHistoryLib::getNext($data->eStructure);

		// Les taux proposés aux ventes, qu'une structure non redevable de la TVA n'a pas à choisir ; un assujettissement encore inconnu (NULL) les propose
		$data->vatSelling = (\structure\StructureSetting::hasCommercialisationApp() and $data->eStructure->conf()['hasVat'] !== FALSE);

		$data->vatToCorrect = \structure\StructureSetting::hasCommercialisationApp() ? \selling\VatChangeLib::getToCorrect($data->eStructure) : [];

		throw new ViewAction($data);

	}, page: 'updateVat')
	->update(function($data) {

		$data->eStructure = $data->e;
		$data->eStructure->conf()->validate('canUpdate', 'acceptUpdateVat');

		if(in_array(GET('field'), ['hasVat', 'vatChargeability']) === FALSE) {
			throw new NotExistsAction();
		}

		$data->field = GET('field');

		$cConfigurationHistory = (\structure\ConfigurationHistoryLib::getHistory($data->eStructure)[$data->field] ?? new Collection());
		$data->periods = \structure\ConfigurationHistoryLib::getPeriods($data->eStructure->conf(), $data->field, $cConfigurationHistory);

		throw new ViewAction($data);

	}, page: 'updateVatHistory')
	/**
	 * Pèse un changement daté de l'onglet TVA avant son envoi : les choix de l'historique qu'il remplacera, et les
	 * déclarations de TVA touchées. Un écran resté ouvert peut peser une valeur déjà enregistrée, qui ne remplace rien.
	 */
	->update(function($data) {

		$data->eStructure = $data->e;

		$eConfiguration = $data->eStructure->conf();
		$eConfiguration->validate('canUpdate', 'acceptUpdateVat');

		$data->field = GET('field');

		$value = match($data->field) {
			'hasVat' => GET('value', 'bool'),
			'vatChargeability' => GET('value', \structure\Configuration::model()->getPropertyEnum('vatChargeability')) ?? throw new NotExistsAction(),
			default => throw new NotExistsAction(),
		};

		$effectiveAt = GET('effectiveAt');

		$isChange = (
			\util\DateLib::isValid($effectiveAt) and
			\structure\Configuration::isHistoryChange($data->eStructure, $data->field, $value, $eConfiguration[$data->field], $effectiveAt)
		);

		if($isChange) {
			$data->cConfigurationHistory = \structure\ConfigurationHistoryLib::getReplaced($data->eStructure, $data->field, $effectiveAt);
		} else {
			$data->cConfigurationHistory = new Collection();
		}

		if(
			$isChange and
			$data->field === 'hasVat' and
			\structure\StructureSetting::hasCommercialisationApp()
		) {
			$data->salesToCorrect = \selling\VatChangeLib::countAfter($data->eStructure, $value, $effectiveAt);
			$data->salesFrom = \selling\VatChangeLib::getFrom($effectiveAt);
		} else {
			$data->salesToCorrect = 0;
			$data->salesFrom = NULL;
		}

		$data->value = $value;
		$data->effectiveAt = $effectiveAt;

		if($data->cConfigurationHistory->notEmpty()) {
			$data->cDeclaration = \structure\StructureLib::getVatDeclarationsFrom($data->eStructure, $effectiveAt, ($data->field === 'hasVat') ? $value : NULL);
		} else {
			$data->cDeclaration = new Collection();
		}

		throw new ViewAction($data);

	}, page: 'vatWeigh')
	->write('doDeleteVatHistory', function($data) {

		// Le droit de la structure dit « est membre » : celui d'écrire l'historique est celui de changer le réglage
		$data->e->conf()->validate('canUpdate', 'acceptUpdateVat');

		if(
			in_array(POST('field'), ['hasVat', 'vatChargeability']) === FALSE or
			\util\DateLib::isValid(POST('date')) === FALSE
		) {
			throw new NotExistsAction();
		}

		\structure\ConfigurationHistoryLib::cancel($data->e, POST('field'), POST('date'));

		throw new ReloadAction('structure', 'ConfigurationHistory::deleted');
	})
	->write('doIgnoreVatSales', function($data) {

		// Le droit de la structure dit « est membre » : celui de ne plus signaler ses ventes est celui de changer le réglage
		$data->e->conf()->validate('canUpdate', 'acceptUpdateVat');

		if(
			\structure\StructureSetting::hasCommercialisationApp() === FALSE or
			\util\DateLib::isValid(POST('date')) === FALSE
		) {
			throw new NotExistsAction();
		}

		$direction = POST('direction', [\selling\VatChangeLib::EXCESS, \selling\VatChangeLib::MISSING], fn() => throw new NotExistsAction());
		$number = POST('number', 'int');

		if(\structure\ConfigurationHistoryLib::ignoreSales($data->e, POST('date'), $direction, $number) === FALSE) {
			throw new FailAction('structure\ConfigurationHistory::salesIgnoredAt.check');
		}

		throw new ReloadAction('structure', ($number === 1) ? 'ConfigurationHistory::salesIgnored' : 'ConfigurationHistory::salesIgnoredAll');

	})
	->update(function($data) {

		$data->e->conf()->validate('canUpdate', 'acceptUpdateVat', 'acceptUpdateVatNumber');

		$data->eStructure = $data->e;

		throw new ViewAction($data);

	}, page: 'updateVatNumber');

// Les libellés des e-mails lisent le type de la structure (`isAmap()`), qu'un délégué ne garantit pas au-delà de son id :
// la structure se relit.
new \structure\ConfigurationPage()
	->applyElement(function($data, \structure\Configuration $e) {
		$e['structure'] = \structure\StructureLib::getById($e['structure']);
	})
	->update(function($data) {

		$data->eStructure = $data->e['structure'];

		// L'heure proposée aux campagnes d'e-mailing se règle à côté de la signature, que tout e-mail de structure porte
		if(\structure\StructureSetting::hasCommercialisationApp()) {
			$data->e['eConfigurationSelling'] = $data->eStructure->conf(\selling\Configuration::class);
		}

		throw new DynamicAction($data);

	}, page: 'updateEmail')
	->write('doUpdateEmail', function($data) {

		$fw = new FailWatch();

		$data->e->build(['emailFooter'], $_POST, new \PropertyList('update'));
		$writes = \structure\StructureLib::buildEmail($data->e['structure'], $_POST);

		$fw->validate();

		\structure\ConfigurationLib::updateEmail($data->e, $writes);

		throw new ReloadAction('structure', 'Configuration::updatedEmail');

	}, validate: ['canUpdate', 'acceptUpdate']);

/**
 * Le premier jour du récapitulatif mensuel et la période de référence des contrats annualisés, réglés depuis le
 * récapitulatif (`hr\RecapUi`). `acceptUpdatePeriod()` lit les drapeaux de la structure, qu'un délégué ne garantit
 * pas au-delà de son id : la structure se relit.
 */
new \structure\ConfigurationPage()
	->applyElement(function($data, \structure\Configuration $e) {
		$e['structure'] = \structure\StructureLib::getById($e['structure']);
	})
	->update(page: 'updatePeriod', addValidate: ['acceptUpdatePeriod'])
	->doUpdateProperties('doUpdatePeriod', ['timePeriodDay', 'timeReferenceMonth'], fn() => throw new ReloadAction('structure', 'Configuration::updated'), addValidate: ['acceptUpdatePeriod']);

new \structure\ConfigurationPage()
	->applyElement(function($data, \structure\Configuration $eConfiguration) {

		$eConfiguration['structure'] = \structure\StructureLib::getById($eConfiguration['structure'])->validateVerified();

	})
	->doUpdateProperties('doUpdateVatNumber', ['vatNumber'], fn($data) => throw new ViewAction($data), addValidate: ['acceptUpdateVat', 'acceptUpdateVatNumber'])
	->doUpdateProperties('doUpdateHasVat', fn() => \structure\ConfigurationLib::getPropertiesHasVat(), fn() => throw new ReloadAction('structure', 'Configuration::updated'), addValidate: ['acceptUpdateVat'])
	->doUpdateProperties('doUpdateVat', fn() => \structure\ConfigurationLib::getPropertiesVat(), fn() => throw new ReloadAction('structure', 'Configuration::updated'), addValidate: ['acceptUpdateVat'])
	->doUpdateProperties('doUpdateVatDeclaration', ['vatChargeability'], fn() => throw new ReloadAction('structure', 'Configuration::updated'), addValidate: ['acceptUpdateVat']);
?>
