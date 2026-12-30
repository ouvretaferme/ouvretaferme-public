<?php
new AdaptativeView('/@/cahier-de-caisse', function($data, StructureTemplate $t) {

	$t->title = s("Cahiers de caisse de {value}", $data->eStructure['name']);
	$t->canonical = \structure\StructureUi::urlCash();

	$t->nav = 'cash';

	// Sans cahier, la page porte déjà son geste, le formulaire de création sous l'affiche ou, faute de mode
	// de règlement actif, l'appel à en activer un dans l'affiche : l'en-tête ne le double pas. Sans
	// informations légales, aucun cahier ne peut se créer.
	if(
		$data->eStructure->isLegalInfo() and
		$data->canCreateRegister and
		$data->ccRegister->notEmpty()
	) {
		$create = \main\DesignUi::getCreateButton(\structure\StructureUi::urlConnected('/cash/register:create'), s("Nouveau cahier"));
	} else {
		$create = '';
	}

	$t->mainTitle = \main\DesignUi::getPageHeader(s("Cahiers de caisse"), create: $create);

	if($data->ccRegister->empty()) {
		echo new \cash\RegisterUi()->getStart($data->isWithoutMethod, $data->canActivateMethod);
	}

	if($data->eStructure->isLegalInfo() === FALSE) {

		echo '<h3>'.s("Informations requises sur votre structure").'</h3>';
		echo new \structure\StructureUi()->getLegalForm($data->eStructure);

	} else {

		if($data->ccRegister->empty()) {

			// Sans mode de règlement actif, le geste qui en active un est dans l'affiche.
			if($data->eRegisterCreate['cPaymentMethod']->notEmpty()) {
				echo '<h3>'.s("Configurer mon cahier de caisse").'</h3>';
				echo new \cash\RegisterUi()->create($data->eRegisterCreate, start: TRUE)->body;
			}

		} else {

			echo new \cash\RegisterUi()->getList($data->ccRegister);

			if(\structure\Structure::getConnected()->canManageAccounting()) {

				echo \main\DesignUi::getDeckEntry(
					\structure\StructureUi::urlConnected('/cash/archives'),
					'archive',
					'accounting',
					s("Archivage des données"),
					s("La fonction d'archivage vise à assurer la conformité fiscale vis-à-vis de l'article 286 du code général des impôts.")
				);

			}

		}

	}

});

new AdaptativeView('get', function($data, StructureTemplate $t) {

	$t->title = strip_tags(\cash\RegisterUi::getName($data->eRegisterCurrent));
	$t->canonical = \structure\StructureUi::urlCash();

	$t->nav = 'cash';

	if($data->eRegisterCurrent['operations'] > 0) {
		$search = new \cash\CashOmniboxUi(\cash\CashUi::getPrivateHolder(\Clock::date()))->get($data->eRegisterCurrent, $data->search, $data->ccCash->getFound());
	} else {
		$search = '';
	}

	$t->mainTitle = new \cash\HeaderUi()->getHeader($data->eRegisterCurrent, $search, $data->eProofOrigin, $data->monthImport, $data->eFinancialYearImport);

	if($data->openLink) {
		echo new \cash\HeaderUi()->getLinkOpen($data->eRegisterCurrent);
	}

	echo new \cash\HeaderUi()->getPartnerStart($data->eRegisterCurrent);

	// Un cahier désactivé, verrouillé ou dont le brouillard est plein le dit avant tout le reste
	if($data->eRegisterCurrent['operations'] > 0) {
		echo new \cash\CashUi()->getChoice($data->eRegisterCurrent);
	}

	// Le mois montré, où ramène un panneau ouvert d'ici quand un geste le vide
	$month = ($data->eRegisterCurrent['operations'] === 0 or $data->flow) ? NULL : $data->selectedMonth;

	echo new \cash\HeaderUi()->getRecord($data->eRegisterCurrent, $month);

	if($data->eRegisterCurrent['operations'] > 0) {

		$closing = \cash\CashUi::getClosingState($data->eRegisterCurrent, $data->ccCash, $data->monthData, $data->search);

		echo new \cash\HeaderUi()->getBlocking($data->eRegisterCurrent, $closing, $month, $data->hasVatGate);

		// Un geste parti d'un panneau recharge parfois la page entière : le panneau se rouvre de lui-même
		if($data->panel !== NULL) {
			echo new \cash\HeaderUi()->getPanelOpen($data->eRegisterCurrent, $data->panel, $month, $data->bound);
		}

		if($data->flow === FALSE) {
			echo new \cash\HeaderUi()->getTimeline($data->eRegisterCurrent, $data->monthsByYear, $data->selectedMonth, $data->yearBefore, $data->yearAfter);
		}

		echo new \cash\CashUi()->getRegularization($data->eRegisterCurrent);
		echo new \cash\HeaderUi()->getPartnerUnlinked($data->eRegisterCurrent);

		if($data->flow) {
			echo new \cash\CashUi()->getFlowList($data->eRegisterCurrent, $data->ccCash, $data->search, page: $data->page);
		} else {
			echo new \cash\CashUi()->getMonthlyList($data->eRegisterCurrent, $data->ccCash, $data->selectedMonth, $closing);
		}

	} else {

		// Un cahier relié sans opération dont le compte retire l'accès ne recevra rien avant la reconnexion
		$tile = \cash\HeaderUi::getTileReconnect($data->eRegisterCurrent);

		if($tile !== '') {
			echo \main\DesignUi::getFigures([$tile], 'mb-2', 'overflow');
		}

		echo new \cash\CashUi()->start($data->eRegisterCurrent);

	}

});

/**
 * Le panneau d'un geste de la page : le titre du mois, une tuile ou « Plus d'actions ». Il se prépare comme la page
 * (`$prepare` de `index.p.php`) ; vidé par les gestes qu'on y fait, il ramène au cahier (`panelEmpty`).
 * Tant que l'exercice d'une facture reçue ne dit pas si la structure est redevable de la TVA, l'import pose la
 * question en tête (`HasVatUi`), que la tuile « À paramétrer » ouvre : les ventes s'importent sans l'attendre.
 */
new AdaptativeView('panel', function($data, PanelTemplate $t) {

	$body = match($data->panel) {
		'import' => ($data->hasVatGate ? new \financialYear\HasVatUi()->getGate($data->eStructure, $data->eFinancialYearHasVat, $data->eConfiguration, $data->gesture, $data->isHasVatWritable) : '').new \cash\CashUi()->getImport($data->eRegisterCurrent, $data->cCashflow, $data->cInvoice, $data->cSale, $data->cWallet, $data->cInvoicing),
		'todo' => new \cash\TodoUi()->get($data->eRegisterCurrent, $data->todoGroups, $data->cSaleIgnored),
		'validate' => new \cash\CashUi()->getClosing($data->eRegisterCurrent, $data->ccCash, $data->monthData, $data->search),
	};

	return new \cash\HeaderUi()->getPanel($data->eRegisterCurrent, $data->panel, $body);

});

new JsonView('panelEmpty', function($data, AjaxTemplate $t) {

	$t->ajaxRedirect($data->url, purgeLayers: TRUE);

});

// « Afficher les autres » laisse sa place aux lignes qu'il annonce. Un groupe vidé entre-temps n'en a plus
new JsonView('todoList', function($data, AjaxTemplate $t) {

	$more = '#'.\cash\TodoUi::getMoreId($data->todoGroup);

	if(array_key_exists($data->todoGroup, $data->todoGroups)) {
		$t->qs($more)->insertAdjacentHtml('beforebegin', new \cash\TodoUi()->getRows($data->eRegisterCurrent, $data->todoGroup, $data->todoGroups[$data->todoGroup]['cElementMore'], $data->eRegisterCurrent->assertTodo() === FALSE));
	}

	$t->qs($more)->remove();

});
?>
