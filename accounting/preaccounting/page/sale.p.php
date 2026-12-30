<?php

// La synthèse ouverte sur un mois, avec le compte rendu de ce qui vient d'y entrer
$report = function(\stdClass $data, string $month, int $imported): void {

	$url = \preaccounting\PreaccountingUi::urlMonth($data->eStructure, $month, $data->eStructure['eFinancialYear']);

	// Rien n'entre quand la génération écarte tout, ou quand le mois vient d'être importé depuis un autre onglet
	if($imported === 0) {
		throw new RedirectAction($url.'&imported=0');
	}

	// Une adresse ne porte pas le nombre d'opérations : le message suit la navigation ajax
	$t = new AjaxTemplate();
	$t->ajaxRedirect($url, purgeLayers: TRUE);
	$t->js()->success('preaccounting', 'Preaccounting::importedCount', ['count' => $imported]);

	throw new JsonAction($t->pushInstructions()->getOutput());

};

$loadSaleAccount = function(\stdClass $data): void {

	// Ce qui donne son compte à un article vendu, quel que soit l'étage : la catégorie de produit, ou le
	// produit lui-même. Les deux se pèsent ensemble parce qu'un seul suffit à faire marcher l'import, et
	// que la bande d'orientation ne s'adresse qu'à celui qui n'en a aucun.
	//
	// ⚠️ L'ordre n'est pas indifférent : `or` court-circuite, donc la structure déjà paramétrée par
	// catégorie ne paie pas la requête sur ses produits.
	//
	// ⚠️ La colonne est nullable et vaut NULL sur 3 879 des 6 242 structures : son défaut `PHP([])` ne
	// s'applique qu'à la construction, jamais aux lignes déjà écrites. Comparer sans replier ramenait
	// « paramétré » pour exactement les structures qui ne le sont pas. Même repli qu'AccountLib:119.
	$data->hasSaleAccount = (
		($data->eStructure->conf(\account\Configuration::class)['profileAccountNumber'] ?? []) !== []
		or \product\ProductLib::hasAccountByStructure($data->eStructure)
	);

	// Posé pour toutes les sources, l'écran de synthèse comme celui d'un mois : ils ouvrent la même
	// impasse et portent la même bande.
	$data->productsActive = \product\ProductLib::countActiveByStructure($data->eStructure);

};

new Page(function($data) use($loadSaleAccount) {

	\structure\StructureLib::load($data, accounting: TRUE);

	$data->eStructure->validate('canObserveAccounting');

	if($data->eStructure->usesAccounting() === FALSE) {
		throw new RedirectAction('/comptabilite/parametrer?structure='.$data->eStructure['id']);
	}

	$loadSaleAccount($data);

})
	->get('/@/import/ventes:synthese', function($data) {

		$data->summary = \preaccounting\ResumeLib::getImportSummary($data->eStructure);

		// La valeur des ventes d'un client déclaré vient du point de clôture, pas de l'import : l'écran dit où la saisir
		$data->hasSelfConsumption = \selling\CustomerLib::getSelfConsumptionByStructure($data->eStructure)->notEmpty();

		if($data->summary['total'] === 0) {

			$data->emptyReason = \preaccounting\ResumeLib::getEmptyReason($data->eStructure, $data->summary);

			// La bande sans trace ne propose que ce que l'écran visé laissera faire : chaque geste reprend la
			// garde de la route où il mène.
			if($data->emptyReason['reason'] === \preaccounting\ResumeLib::EMPTY_NO_TRACE) {

				$eBankAccount = $data->emptyReason['eBankAccount'];

				if($eBankAccount->empty()) {

					$data->eStructure['canCreateBankAccount'] = new \bank\BankAccount()->canCreate();
					$data->eStructure['canCreateRegister'] = new \cash\Register()->canCreate();
					// Un cahier archivé ne reçoit plus rien : seul un cahier actif dispense d'en configurer un.
					$data->eStructure['hasRegister'] = \cash\RegisterLib::getActive()->notEmpty();

				} else {

					$eBankAccount['canImport'] = (
						$data->eStructure->canManageAccounting() and
						$eBankAccount->acceptImport()
					);

					// La garde de /bank/account:connect, et celle d'EnableBanking qui la suit : une structure de
					// formation, ou de test sur le bac à sable, ne se relie à aucune banque.
					$eBankAccount['canConnect'] = (
						$data->eStructure->canManageAccounting() and
						$data->eStructure->acceptRealService() and
						$data->eStructure->acceptRealAccounting() and
						$eBankAccount->acceptConnectEnableBanking() and
						\bank\BankAccountLib::acceptConnection()
					);

				}

			}

		} else {

			// Sans article qui attend un compte, la bande demanderait un geste sans usage. Un exercice clos ne reçoit
			// plus aucun import
			$data->hasItemMissingAccount = (
				$data->eStructure['eFinancialYear']->acceptAccountingWrite() and
				\preaccounting\ResumeLib::hasItemMissingAccount($data->summary)
			);

		}

		// Une seule porte de TVA, en tête : tant qu'elle n'est pas répondue, aucun mois ne propose d'importer
		$data->hasVatGate = \financialYear\HasVatLib::prepare($data, $data->eStructure['eFinancialYear'], 'import');
		$data->importRefusal = \preaccounting\ResumeLib::getImportRefusal($data->eStructure, $data->hasVatGate);

		$month = GET('month', '?string');

		$data->grid = \preaccounting\ResumeLib::getImportGrid($data->summary, $data->importRefusal === \preaccounting\ResumeLib::REFUSAL_CLOSED);

		// Un mois d'un autre exercice est ignoré et non refusé : des liens d'autres écrans mènent ici avec un mois que
		// l'exercice affiché n'a pas toujours
		$data->month = ($month !== NULL and array_key_exists($month, $data->grid['months'])) ? $month : NULL;

		$data->imported = ($data->month !== NULL) ? GET('imported', '?int') : NULL;

		throw new ViewAction($data);

	})
	->get('/@/import/ventes:regulariser', function($data) {

		$data->summary = \preaccounting\ResumeLib::getImportSummary($data->eStructure);

		$data->month = GET('month', '?string');
		[$from, $to] = \preaccounting\ResumeLib::getPendingPeriod($data->month, $data->summary);

		$data->cPayment = \preaccounting\ResumeLib::getPendingPayments($data->eStructure, $from, $to);
		$data->cSale = \preaccounting\ResumeLib::getUnpaidSales($data->eStructure, $from, $to);

		$data->cPaymentBySale = \preaccounting\ResumeLib::getPaymentsBySale($data->cSale);

		$data->cRegister = \cash\RegisterLib::getActive();
		$data->eStructure['cPaymentMethod'] = \cash\RegisterLib::getPaymentMethods($data->eStructure);

		throw new ViewAction($data);

	})
	->get('/@/import/ventes', function($data) {

		[$from] = \preaccounting\PreaccountingLib::determineFromTo($data->eStructure['eFinancialYear'], GET('from', '?string'), NULL);
		$to = date('Y-m-d', strtotime($from.' + 1 MONTH - 1 DAY'));

		$data->eRegister = new \cash\Register();

		// La source, normalisée une fois et transmise : `type=invoicing` continue d'arriver depuis les
		// liens du produit, et rien en aval ne doit relire l'URL pour la retrouver.
		$data->type = \preaccounting\ImportLib::normalizeSaleType(GET('type'));

		// L'ancienne source de l'autoconsommation : un lien gardé mène au point de clôture, d'où vient la valeur de ces ventes
		if($data->type === 'selfConsumption') {
			throw new RedirectAction(\financialYear\ClosingSelfConsumptionUi::url($data->eStructure, $data->eStructure['eFinancialYear']));
		}

		$data->isAccrual = $data->eStructure['eFinancialYear']->isAccrualEnabled();
		$data->cDocument = new Collection();

		// Liste des écritures
		switch($data->type) {

			case 'invoice':
			case 'sale':
				$data->cDocument = \preaccounting\ResumeLib::getMonthDocuments($data->eStructure, $data->type, $from, $to, \invoicing\Invoicing::OUT);
				$data->cOperation = \preaccounting\ResumeLib::getMonthPayments($data->eStructure, $data->type, $data->cDocument, $from, $to, \invoicing\Invoicing::OUT);
				\preaccounting\ResumeLib::addTakeovers($data->eStructure, $data->eStructure['eFinancialYear'], $data->type, $data->cDocument, $data->cOperation, $from, $to, \invoicing\Invoicing::OUT);
				break;

			case 'cash':
				$data->eRegister = \cash\RegisterLib::getById(GET('register'));
				if($data->eRegister->empty()) {
					throw new NotExistsAction();
				}
				$data->cOperation = \preaccounting\ResumeLib::getCash($data->eStructure, $data->eRegister, $from, FALSE);
				break;

			case 'wallet':
				// Issu des wallet + des paiements
				$data->cOperation = \preaccounting\ResumeLib::getWallets($data->eStructure, $from, $to)
					->mergeCollection(\preaccounting\ResumeLib::getPayments($data->eStructure, $data->type, $from, $to, \invoicing\Invoicing::OUT));
				break;

			// Une adresse sans source, ou d'une source que l'écran ne connaît pas, n'a jamais été produite par le
			// produit et ne se devine pas : la synthèse liste toutes les sources du mois
			default:
				throw new RedirectAction(\structure\StructureUi::urlBase($data->eStructure).'/import/ventes:synthese');

		}

		// Ce que l'import laissera de côté, décidé par le même code que doImport
		\preaccounting\ImportLib::applyIgnoredReasons($data->cDocument);
		\preaccounting\ImportLib::applyIgnoredReasons($data->cOperation, $data->cDocument);
		$data->nImportable = \preaccounting\ImportLib::countImportable($data->cDocument, $data->cOperation);
		$data->sections = \preaccounting\ImportLib::getSectionsBlocked($data->cDocument, $data->cOperation);

		$data->hasVatGate = \financialYear\HasVatLib::prepare($data, $data->eStructure['eFinancialYear'], 'saleImport');

		// Numéros de compte manquants
		$hasEmptyAccounts = (
			\preaccounting\ImportLib::hasEmptyAccount($data->cDocument) or
			\preaccounting\ImportLib::hasEmptyAccount($data->cOperation)
		);

		// Le cahier ne passe pas par le libellé vide : une saisie manuelle sans compte ne produit
		// aucune ligne, donc rien à y lire. C'est la génération qui a nommé ce qui lui manquait.
		if($data->type === 'cash') {

			$data->cItemMissingAccount = \preaccounting\ResumeLib::getMissingCashItems($data->cOperation);

		} else if($hasEmptyAccounts) {

			$data->cItemMissingAccount = match($data->type) {

				'invoice', 'sale', 'wallet' => \preaccounting\ResumeLib::getMissingAccounts($data->eStructure, $data->type, $from, $to, \invoicing\Invoicing::OUT),

			};

		} else {
			$data->cItemMissingAccount = new Collection();
		}

		$data->hasProducts = \preaccounting\SaleAccountLib::hasProducts($data->cItemMissingAccount);

		// Au livre des recettes, l'import écrit la caisse sur le compte du plan (FecCashLib)
		$data->needsCashData = (
			$data->type === 'cash' and
			\financialYear\FinancialYearLib::getFinancialYearForDateOrLast($from)->isCashReceipts() === FALSE and
			($data->eRegister['accountNumber'] === NULL or $data->eRegister['bankAccountNumber'] === NULL)
		);

		if($data->needsCashData) {
			$data->eRegister['cashAccountTransfers'] = \cash\RegisterLib::getCashAccountTransfers($data->eRegister);
		}

		$data->from = $from;
		$data->to = $to;

		// Les comptes de la cagnotte se règlent ici quand ils manquent : leur formulaire se rend par le
		// describer de selling, dont les champs de compte cherchent dans la structure de la ligne, que
		// porte une lecture propre au formulaire.
		$data->eSellingConfiguration = \selling\ConfigurationLib::readByStructure($data->eStructure);

		throw new ViewAction($data);

	})
;

new Page(function($data) {

	\structure\StructureLib::load($data, accounting: TRUE);

	// Avant l'exercice : son absence ou sa clôture diraient à un non-membre que la structure tient l'offre et la comptabilité
	$data->eStructure->validate('canManageAccounting');

	if($data->eStructure->usesAccounting() === FALSE) {
		throw new RedirectAction('/comptabilite/parametrer?structure='.$data->eStructure['id']);
	}

	if($data->eStructure['eFinancialYear']->acceptAccountingWrite() === FALSE) {
		throw new NotExpectedAction('Financial year is closed');
	}

})
	/**
	 * Le compte d'un ou plusieurs rangs, posé là où la cascade d'écriture le range — sur le produit,
	 * sur l'article ou sur la ligne de facture.
	 *
	 * ⚠️ Une route à nous et non le panneau des produits : celui-ci rend un champ `proAccountNumber`
	 * masqué mais présent, donc il poste une valeur vide et l'efface. Une garde protégerait d'un
	 * formulaire mal formé ; une route dédiée n'en produit pas.
	 *
	 * ⚠️ Le client n'envoie que son intention — les lignes du rang et le compte choisi. Ce qui est
	 * écrit se décide sur la liste relue, jamais sur ce que la page affichait.
	 */
	->get('updateAccounts', function($data) {

		[$from] = \preaccounting\PreaccountingLib::determineFromTo($data->eStructure['eFinancialYear'], GET('from', '?string'), NULL);
		$to = date('Y-m-d', strtotime($from.' + 1 MONTH - 1 DAY'));

		// Le type de l'écran des ventes, qui porte les deux stades de la facture : cette route ne
		// s'ouvre que depuis lui.
		$cItemMissing = \preaccounting\ResumeLib::getMissingAccounts(
			$data->eStructure, 'invoice', $from, $to,
			\invoicing\Invoicing::OUT
		);

		$data->cRow = \preaccounting\SaleAccountLib::getRows($cItemMissing, GET('ids', 'array'));

		$fw = new FailWatch();

		if($data->cRow->empty()) {
			Fail::log('preaccounting\Sale::rowGone');
		}

		$fw->validate();

		$data->products = \preaccounting\SaleAccountLib::countProductsToWrite(
			\preaccounting\SaleAccountLib::getTargets($data->cRow)
		);

		$data->invoices = \preaccounting\SaleAccountLib::countInvoices($data->cRow);

		$data->from = $from;

		throw new ViewAction($data);

	})
	->post('doUpdateAccount', function($data) {

		[$from] = \preaccounting\PreaccountingLib::determineFromTo($data->eStructure['eFinancialYear'], POST('from', '?string'), NULL);
		$to = date('Y-m-d', strtotime($from.' + 1 MONTH - 1 DAY'));

		// Le type de l'écran des ventes, qui porte les deux stades de la facture : cette route ne
		// s'ouvre que depuis lui.
		$cItemMissing = \preaccounting\ResumeLib::getMissingAccounts(
			$data->eStructure, 'invoice', $from, $to,
			\invoicing\Invoicing::OUT
		);

		$cRow = \preaccounting\SaleAccountLib::getRows($cItemMissing, POST('lines', 'array'));

		$fw = new FailWatch();

		// ⚠️ Le nom est préfixé du paquet : Fail::log() le déduit sinon du backtrace, et cette route
		// vit sous un `new Page(` nu — le message partirait chercher un `\AlertUi` inexistant et
		// l'échec s'afficherait sans un mot.
		if($cRow->empty()) {
			Fail::log('preaccounting\Sale::rowGone');
		}

		$fw->validate();

		\preaccounting\SaleAccountLib::updateAccounts(
			$data->eStructure,
			\preaccounting\SaleAccountLib::getTargets($cRow),
			POST('privateAccountNumber')
		);

		throw new ReloadAction('preaccounting', 'Sale::accountUpdated');

	})
	/**
	 * Le compte d'un rang, choisi dans sa cellule. Le rang reste affiché pour que le choix se corrige,
	 * et c'est la liste des opérations à importer qui se repeint.
	 */
	->post('doChooseAccount', function($data) {

		[$from] = \preaccounting\PreaccountingLib::determineFromTo($data->eStructure['eFinancialYear'], POST('from', '?string'), NULL);
		$to = date('Y-m-d', strtotime($from.' + 1 MONTH - 1 DAY'));

		// La clé du rang ne sert qu'à retrouver sa cellule, et elle revient du POST : bornée à la forme de
		// ResumeLib::getCoupleKey() avant d'entrer dans un sélecteur.
		$data->row = POST('row', 'string', '');

		if(preg_match('/^(item|line)-[0-9]+$/', $data->row) !== 1) {
			throw new NotExpectedAction('Invalid row');
		}

		if(POST('correction', 'bool')) {

			$data->targets = \preaccounting\SaleAccountLib::getTargetsByKeys(POST('targetProducts', 'array'), POST('targetItems', 'array'), POST('targetLines', 'array'));

			if($data->targets['columns'] === [] and $data->targets['items'] === [] and $data->targets['lines'] === []) {
				throw new NotExpectedAction('No target');
			}

		} else {

			$cItemMissing = \preaccounting\ResumeLib::getMissingAccounts(
				$data->eStructure, 'invoice', $from, $to,
				\invoicing\Invoicing::OUT
			);

			$cRow = \preaccounting\SaleAccountLib::getRows($cItemMissing, POST('lines', 'array'));

			$fw = new FailWatch();

			if($cRow->empty()) {
				Fail::log('preaccounting\Sale::rowGone');
			}

			$fw->validate();

			$data->targets = \preaccounting\SaleAccountLib::getTargets($cRow);

		}

		$data->accountNumber = POST('privateAccountNumber', '?string');

		\preaccounting\SaleAccountLib::updateAccounts($data->eStructure, $data->targets, $data->accountNumber, removable: POST('correction', 'bool'));

		$data->eAccount = ($data->accountNumber === NULL) ? new \account\Account() : \account\AccountLib::askByClass($data->accountNumber, $data->eStructure['eFinancialYear']);

		$data->cDocument = \preaccounting\ResumeLib::getMonthDocuments($data->eStructure, 'invoice', $from, $to, \invoicing\Invoicing::OUT);
		$data->cOperation = \preaccounting\ResumeLib::getMonthPayments($data->eStructure, 'invoice', $data->cDocument, $from, $to, \invoicing\Invoicing::OUT);
		\preaccounting\ResumeLib::addTakeovers($data->eStructure, $data->eStructure['eFinancialYear'], 'invoice', $data->cDocument, $data->cOperation, $from, $to, \invoicing\Invoicing::OUT);

		\preaccounting\ImportLib::applyIgnoredReasons($data->cDocument);
		\preaccounting\ImportLib::applyIgnoredReasons($data->cOperation, $data->cDocument);
		$data->nImportable = \preaccounting\ImportLib::countImportable($data->cDocument, $data->cOperation);
		$data->sections = \preaccounting\ImportLib::getSectionsBlocked($data->cDocument, $data->cOperation);

		$data->from = $from;

		throw new ViewAction($data);

	})
	->post('doChooseAccounts', function($data) {

		$month = \preaccounting\PurchaseLib::getMonthInFinancialYear($data->eStructure['eFinancialYear'], POST('from', '?string'));

		if($month === NULL) {
			throw new NotExistsAction();
		}

		[$type, $eRegister] = \preaccounting\SaleAccountLib::readSource(POST('type', '?string'), POST('register', '?string'));

		if($type === 'cash') {
			[$cItem, $cCash] = \preaccounting\SaleAccountLib::getMissingCash($data->eStructure, $month[0], $eRegister);
		} else {
			$cItem = \preaccounting\SaleAccountLib::getMissingRows($data->eStructure, $type, $month[0], $eRegister);
			$cCash = new Collection();
		}

		\preaccounting\SaleAccountLib::updateRows($data->eStructure, $cItem, POST('privateAccountNumber', 'array'), POST('privateAccountQuery', 'array'), $cCash, POST('accountNumber', 'array'), POST('accountQuery', 'array'));

		throw new ReloadLayerAction('preaccounting', 'Preaccounting::accountsChosen');

	})
	/**
	 * Le compte des articles vendus d'un cahier de caisse, posé par la même cascade que les ventes.
	 *
	 * ⚠️ La liste se relit par la génération des lignes, jamais par une requête à part : c'est elle
	 * qui a nommé les articles qui lui manquaient, et un article réglé entre-temps n'y est plus.
	 *
	 * ⚠️ Les ventes filles d'un marché portent le profil `sale-market`, que la route par nom de
	 * `selling/item` exclut. L'écriture par identifiant les atteint, et n'écrit que ce que le rang
	 * montre.
	 */
	->get('updateCashAccounts', function($data) {

		$data->eRegister = \cash\RegisterLib::getById(GET('register'));

		if($data->eRegister->empty()) {
			throw new NotExistsAction();
		}

		[$data->from] = \preaccounting\PreaccountingLib::determineFromTo($data->eStructure['eFinancialYear'], GET('from', '?string'), NULL);

		$data->cItem = \preaccounting\SaleAccountLib::getCashItems($data->eStructure, $data->eRegister, $data->from, GET('ids', 'array'));

		$fw = new FailWatch();

		if($data->cItem->empty()) {
			Fail::log('preaccounting\Sale::rowGone');
		}

		$fw->validate();

		$data->names = array_values(array_unique($data->cItem->getColumn('name')));

		$data->products = \preaccounting\SaleAccountLib::countProductsToWrite(
			\preaccounting\SaleAccountLib::getTargetsFromItems($data->cItem)
		);

		throw new ViewAction($data);

	})
	->post('doUpdateCashAccount', function($data) {

		$eRegister = \cash\RegisterLib::getById(POST('register'));

		if($eRegister->empty()) {
			throw new NotExistsAction();
		}

		[$from] = \preaccounting\PreaccountingLib::determineFromTo($data->eStructure['eFinancialYear'], POST('from', '?string'), NULL);

		$cItem = \preaccounting\SaleAccountLib::getCashItems($data->eStructure, $eRegister, $from, POST('ids', 'array'));

		$fw = new FailWatch();

		if($cItem->empty()) {
			Fail::log('preaccounting\Sale::rowGone');
		}

		$fw->validate();

		\preaccounting\SaleAccountLib::updateAccounts(
			$data->eStructure,
			\preaccounting\SaleAccountLib::getTargetsFromItems($cItem),
			POST('privateAccountNumber')
		);

		throw new ReloadAction('preaccounting', 'Sale::accountUpdated');

	})
	->get('updateWalletAccount', function($data) {

		$data->eWallet = \payment\WalletLib::getById(GET('id'), \payment\Wallet::getSelection() + [
			'customer' => ['name', 'legalName', 'type'],
		])->validate('canUpdate', 'acceptUpdateAccount');

		if($data->eWallet['structure']->is($data->eStructure) === FALSE) {
			throw new NotExpectedAction('Wallet of another structure');
		}

		if($data->eWallet['accountNumber'] === NULL) {
			$data->eWallet['accountNumber'] = \account\AccountLib::askByClass(match($data->eWallet['source']) {
				\payment\Wallet::IN_MANUAL => \account\AccountSetting::CHARGES_OTHER_CLASS,
				\payment\Wallet::OUT_MANUAL => \account\AccountSetting::PRODUCT_OTHER_CLASS,
			});
		}

		throw new ViewAction($data);

	})
	->post('doUpdateWalletAccount', function($data) {

		$eWallet = \payment\WalletLib::getById(POST('id'))->validate('canUpdate', 'acceptUpdateAccount');

		if($eWallet['structure']->is($data->eStructure) === FALSE) {
			throw new NotExpectedAction('Wallet of another structure');
		}

		$fw = new FailWatch();

		$eWallet->build(['accountNumber'], $_POST);

		$fw->validate();

		\payment\WalletLib::update($eWallet, ['accountNumber']);

		throw new ReloadAction('preaccounting', 'Sale::accountUpdated');

	})
	->post('doImport', function($data) {

		if($data->eStructure['eFinancialYear']->acceptAccountingWrite() === FALSE) {
			throw new NotExpectedAction('Financial year is closed');
		}

		$from = POST('from');
		// Normalisé comme au GET : un bouton qui aurait été rendu sous `type=invoicing` n'importerait
		// sinon que la moitié des lignes que l'écran affichait, sans la moindre erreur.
		$type = \preaccounting\ImportLib::normalizeSaleType(POST('type'));
		$months = \preaccounting\PreaccountingLib::extractMonths($data->eStructure['eFinancialYear']['startDate'], $data->eStructure['eFinancialYear']['endDate']);

		if(
			mb_strlen($from) !== 10 or
			\util\DateLib::isValid($from) === FALSE or
			in_array(mb_substr($from, 0, 7), $months) === FALSE
		) {
			throw new NotExistsAction();
		}

		$fw = new FailWatch();

		\financialYear\HasVatLib::check($data->eStructure, $data->eStructure['eFinancialYear']);

		$fw->validate();

		if($type === 'cash') {
			$eRegister = \cash\RegisterLib::getById(POST('register'));
			if($eRegister->empty()) {
				throw new NotExistsAction();
			}
		} else {
			$eRegister = new \cash\Register();
		}

		$hasIgnored = \preaccounting\ImportLib::do($data->eStructure, $type, $from, $eRegister, \invoicing\Invoicing::OUT);

		$fw->validate();

		\securing\LogLib::createByValues(\securing\LogSetting::EVENT_PREACCOUNTING_IMPORT, $from);

		if($hasIgnored) {
			throw new ReloadAction('preaccounting', 'Preaccounting::importedWithIgnored');

		}
		// L'exercice du mois importé, et non celui qu'on consultait : l'import a pu l'ouvrir lui-même
		// au livre des recettes, et l'écran de synthèse retomberait alors sur le précédent, vide de ce
		// qui vient d'être importé.
		$eFinancialYearImported = \financialYear\FinancialYearLib::getByDate($from);

		throw new RedirectAction(\preaccounting\PreaccountingUi::urlMonth($data->eStructure, mb_substr($from, 0, 7), $eFinancialYearImported).'&success=preaccounting\\Preaccounting::imported');

	})
	/**
	 * Le bouton d'un mois, dans la synthèse ou sur sa page : toutes ses sources d'un geste, puis la synthèse
	 * ouverte sur ce mois avec ce qui est entré. Ce compte se lit sur l'exercice entier et non sur le mois, car à
	 * l'engagement le mois importe aussi les règlements d'autres mois que ses documents soldent.
	 *
	 * Un échec en cours de route laisse en place l'écran d'où part le geste, sur ce qui reste à importer : les
	 * sources qui précèdent celle qui a échoué sont entrées.
	 */
	->post('doImportMonth', function($data) use($report, $loadSaleAccount) {

		if($data->eStructure['eFinancialYear']->acceptAccountingWrite() === FALSE) {
			throw new NotExpectedAction('Financial year is closed');
		}

		$summaryBefore = \preaccounting\ResumeLib::getImportSummary($data->eStructure);

		$data->month = POST('month');

		if(array_key_exists($data->month, $summaryBefore['months']) === FALSE) {
			throw new NotExistsAction();
		}

		$fw = new FailWatch();

		\financialYear\HasVatLib::check($data->eStructure, $data->eStructure['eFinancialYear']);

		$fw->validate();

		// Les comptes changés dans l'aperçu : enregistrés avant l'import, qui les lit
		$accountNumbers = [POST('privateAccountNumber', 'array'), POST('accountNumber', 'array'), POST('importAccountNumber', 'array')];

		if($accountNumbers !== [[], [], []]) {

			\preaccounting\ImportAccountLib::save($data->eStructure, \preaccounting\ImportLib::getMonth($data->eStructure, $summaryBefore['months'][$data->month]), ...$accountNumbers);

			$summaryBefore = \preaccounting\ResumeLib::getImportSummary($data->eStructure);

		}

		// Il ne reste rien quand les opérations du mois viennent d'être écartées
		if(array_key_exists($data->month, $summaryBefore['months'])) {
			\preaccounting\ImportLib::doMonth($data->eStructure, $summaryBefore['months'][$data->month]);
		}

		$summary = \preaccounting\ResumeLib::getImportSummary($data->eStructure);

		// Le mois cliqué a son compte rendu même quand rien n'y est entré
		$data->imported = $summary['imported'] - $summaryBefore['imported'];

		$fw->validate(onKo: function(FailWatch $fw) use($data, $summary, $report, $loadSaleAccount) {

			$data->fw = $fw;
			$data->isGrid = (POST('origin') === 'grid');

			// La synthèse se repeint même quand plus rien n'est importable : l'erreur s'affiche à côté de ce qui est entré
			if($data->isGrid) {

				$data->summary = $summary;
				$data->hasItemMissingAccount = \preaccounting\ResumeLib::hasItemMissingAccount($summary);
				$loadSaleAccount($data);
				$data->importRefusal = \preaccounting\ResumeLib::getImportRefusal($data->eStructure, FALSE);
				$data->grid = \preaccounting\ResumeLib::getImportGrid($summary, FALSE);

				throw new ViewAction($data);

			}

			$data->sources = \preaccounting\ImportLib::getMonth($data->eStructure, $summary['months'][$data->month]);

			// La source en échec peut ne plus rien avoir d'importable : la page n'aurait alors qu'un bouton
			// vide à montrer, et la synthèse dit déjà ce qui est entré
			if($data->sources === []) {
				$report($data, $data->month, $data->imported);
			}

			\preaccounting\ImportAccountLib::prepare($data->eStructure, $data->sources);

			$data->count = array_sum(array_column($data->sources, 'count'));

			throw new ViewAction($data);

		});

		$report($data, $data->month, $data->imported);

	})
	/**
	 * Tous les mois prêts d'un geste, puis la synthèse ouverte sur le dernier. Un échec ouvre le mois où l'import
	 * s'est arrêté, ceux qui le précèdent étant entrés.
	 */
	->post('doImportAll', function($data) use($report, $loadSaleAccount) {

		$fw = new FailWatch();

		\financialYear\HasVatLib::check($data->eStructure, $data->eStructure['eFinancialYear']);

		$fw->validate();

		$summaryBefore = \preaccounting\ResumeLib::getImportSummary($data->eStructure);
		$monthsReady = \preaccounting\ResumeLib::getImportGrid($summaryBefore, FALSE)['monthsReady'];

		// Tout a pu être importé depuis un autre onglet
		if($monthsReady === []) {
			throw new RedirectAction(\preaccounting\PreaccountingUi::urlSummary($data->eStructure));
		}

		$monthStopped = \preaccounting\ImportLib::doMonths($data->eStructure, $summaryBefore['months']);

		$summary = \preaccounting\ResumeLib::getImportSummary($data->eStructure);

		$imported = $summary['imported'] - $summaryBefore['imported'];

		$fw->validate(onKo: function(FailWatch $fw) use($data, $summary, $imported, $monthStopped, $loadSaleAccount) {

			$data->fw = $fw;
			$data->imported = $imported;
			$data->summary = $summary;
			$data->hasItemMissingAccount = \preaccounting\ResumeLib::hasItemMissingAccount($summary);
			$loadSaleAccount($data);
			$data->importRefusal = \preaccounting\ResumeLib::getImportRefusal($data->eStructure, FALSE);
			$data->grid = \preaccounting\ResumeLib::getImportGrid($summary, FALSE);
			$data->month = $monthStopped;

			throw new ViewAction($data);

		});

		$report($data, last($monthsReady), $imported);

	})
;

// ⚠️ Le règlement, la vente et le client des trois pages qui suivent vivent dans la base commune :
// `canWrite()` les juge sur leur propre structure, jamais sur celle de l'URL. Chaque mise à l'écart
// borne donc l'élément à la structure ouverte, sans quoi un membre de deux structures écarterait de
// la comptabilité de l'une une pièce de l'autre. Le droit sur celle-ci se juge avant son exercice, comme plus haut.
new \payment\PaymentPage(function($data) {

	\structure\StructureLib::load($data, accounting: TRUE);

	$data->eStructure->validate('canManageAccounting');

	// ⚠️ Écarter un règlement ou une vente n'écrit aucun compte, mais décide de ce que l'import
	// prendra : c'est une écriture sur le périmètre de l'exercice, donc la même garde que les
	// routes qui posent un compte. Sans elle, `getImportSummary()` lit `startDate` sur un exercice
	// absent et rend un 500 au lieu d'un refus.
	if($data->eStructure->usesAccounting() === FALSE or $data->eStructure['eFinancialYear']->acceptAccountingWrite() === FALSE) {
		throw new NotExpectedAction('Financial year is closed or missing');
	}

})
	// Les mises à l'écart sont journalisées dans les pages de la précomptabilité et non dans les Libs
	// de payment et de selling : ignoreAccounting() y sert tout le produit, alors que le geste ne dit
	// quelque chose qu'à la comptabilité, dont il décide du périmètre.
	->write('doIgnoreAccounting', function($data) {

		$data->e->validateProperty('structure', $data->eStructure);

		\payment\PaymentLib::ignoreAccounting($data->e);

		\securing\LogLib::createByValues(\securing\LogSetting::EVENT_PREACCOUNTING_IGNORE, [
			'type' => 'payment',
			'label' => NULL,
			'amount' => $data->e['amountIncludingVat'],
			'date' => $data->e['paidAt'],
		]);

		throw preaccountingSaleGetReload('Payment::accountingIgnored');

	}, addValidate: ['acceptAccountingIgnore'])
	->post('doIgnoreAccountingAll', function($data) {

		$summary = \preaccounting\ResumeLib::getImportSummary($data->eStructure);
		[$from, $to] = \preaccounting\ResumeLib::getPendingPeriod(POST('month', '?string'), $summary);

		// Une fenêtre de l'import ne montre que les pièces d'une sorte, et n'écarte qu'elles. Sans sorte, le geste vient
		// de l'écran qui les montre toutes.
		$type = POST('type', '?string');

		if($type !== NULL and in_array($type, ['invoice', 'sale', 'wallet', 'unpaid'], TRUE) === FALSE) {
			throw new NotExpectedAction('Invalid type');
		}

		if($type === 'unpaid') {
			$cPayment = new Collection();
		} else {
			$cPayment = \preaccounting\ResumeLib::getPendingPayments($data->eStructure, $from, $to, $type);
		}

		foreach($cPayment as $ePayment) {
			\payment\PaymentLib::ignoreAccounting($ePayment);
		}

		if($type === NULL or $type === 'unpaid') {
			$cSale = \preaccounting\ResumeLib::getUnpaidSales($data->eStructure, $from, $to);
		} else {
			$cSale = new Collection();
		}

		foreach($cSale as $eSale) {
			\selling\SaleLib::ignoreAccounting($eSale);
		}

		// Le lot porte son propre événement plutôt qu'une ligne par pièce : c'est la période qui se
		// relit ensuite, et le geste est unique.
		\securing\LogLib::createByValues(\securing\LogSetting::EVENT_PREACCOUNTING_IGNORE_ALL, [
			'from' => $from,
			'to' => $to,
			'nPayment' => $cPayment->count(),
			'nSale' => $cSale->count(),
		]);

		if($cSale->empty()) {
			$fqn = ($cPayment->count() === 1) ? 'Payment::accountingIgnored' : 'Payment::accountingIgnoredAll';
		} else if($cPayment->empty()) {
			$fqn = ($cSale->count() === 1) ? 'Sale::accountingIgnored' : 'Sale::accountingIgnoredAll';
		} else {
			$fqn = 'Preaccounting::accountingIgnoredAll';
		}

		throw preaccountingSaleGetReload($fqn);

	})
;

new \selling\SalePage(function($data) {

	\structure\StructureLib::load($data, accounting: TRUE);

	$data->eStructure->validate('canManageAccounting');

	// ⚠️ Écarter un règlement ou une vente n'écrit aucun compte, mais décide de ce que l'import
	// prendra : c'est une écriture sur le périmètre de l'exercice, donc la même garde que les
	// routes qui posent un compte. Sans elle, `getImportSummary()` lit `startDate` sur un exercice
	// absent et rend un 500 au lieu d'un refus.
	if($data->eStructure->usesAccounting() === FALSE or $data->eStructure['eFinancialYear']->acceptAccountingWrite() === FALSE) {
		throw new NotExpectedAction('Financial year is closed or missing');
	}

})
	->write('doIgnoreSaleAccounting', function($data) {

		$data->e->validateProperty('structure', $data->eStructure);

		\selling\SaleLib::ignoreAccounting($data->e);

		\securing\LogLib::createByValues(\securing\LogSetting::EVENT_PREACCOUNTING_IGNORE, [
			'type' => 'sale',
			'label' => $data->e['document'],
			'amount' => $data->e['priceIncludingVat'],
			'date' => $data->e['deliveredAt'],
		]);

		throw preaccountingSaleGetReload('Sale::accountingIgnored');

	}, addValidate: ['acceptAccountingIgnore']);

new \selling\CustomerPage(function($data) {

	\structure\StructureLib::load($data, accounting: TRUE);

	$data->eStructure->validate('canManageAccounting');

	// ⚠️ Écarter un règlement ou une vente n'écrit aucun compte, mais décide de ce que l'import
	// prendra : c'est une écriture sur le périmètre de l'exercice, donc la même garde que les
	// routes qui posent un compte. Sans elle, `getImportSummary()` lit `startDate` sur un exercice
	// absent et rend un 500 au lieu d'un refus.
	if($data->eStructure->usesAccounting() === FALSE or $data->eStructure['eFinancialYear']->acceptAccountingWrite() === FALSE) {
		throw new NotExpectedAction('Financial year is closed or missing');
	}

})
	->write('doIgnoreCustomerAccounting', function($data) {

		$data->e->validateProperty('structure', $data->eStructure);

		\selling\CustomerLib::ignoreAccounting($data->e);

		\securing\LogLib::createByValues(\securing\LogSetting::EVENT_PREACCOUNTING_IGNORE, [
			'type' => 'customer',
			'label' => $data->e['name'],
			'amount' => NULL,
			'date' => NULL,
		]);

		throw preaccountingSaleGetReload('Customer::accountingIgnored');

	}, addValidate: ['acceptAccountingIgnore']);

// Une pièce écartée depuis une fenêtre de l'import n'en relit que la liste, sans fermer la fenêtre
function preaccountingSaleGetReload(string $fqn): ReloadAction {

	if(\Route::getRequestedOrigin() === 'panel') {
		return new ReloadLayerAction('preaccounting', $fqn);
	}

	return new ReloadAction('preaccounting', $fqn);

}
?>
