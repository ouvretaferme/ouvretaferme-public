<?php
new \bank\BankAccountPage(function($data) {

	\structure\StructureLib::load($data, accounting: TRUE, closed: 'bank');

	$data->eStructure->validate('canObserveAccounting');

})
	->get('/@/banque/operations', function($data) {

		\bank\ImportLib::checkForReconciliation($data->eStructure);

		// Le bouton, les marques et la page des rapprochements lisent la même répartition, que seul voit
		// canManageAccounting() : la page s'ouvre aussi à l'observateur
		$waiting = $data->eStructure->canManageAccounting() ? \preaccounting\ReconciliateLib::getWaitingIds($data->eStructure) : \preaccounting\ReconciliateLib::WAITING_NONE;

		[$data->omniboxContext, $data->omniboxFilters] = new \bank\CashflowOmniboxUi()->readQuery($_GET);

		if($data->eStructure->canProof() === FALSE) {
			unset($data->omniboxFilters['proof']);
		}

		$isToJustify = in_array($data->omniboxFilters['proof'] ?? NULL, ['todo', 'missing'], TRUE);

		$data->eImport = \bank\ImportLib::getById($data->omniboxFilters['import'] ?? NULL);
		$data->idsReason = GET('idsReason', [\bank\CashflowOmniboxUi::IDS_UNPROPOSED, \bank\CashflowOmniboxUi::IDS_TIES], \bank\CashflowOmniboxUi::IDS_UNPROPOSED);
		$data->eImportCurrent = \bank\ImportLib::getLastImport();

		$data->cBankAccount = \bank\BankAccountLib::getList();
		$data->canCreateBankAccount = new \bank\BankAccount()->canCreate();

		$data->eCashflowSelected = \bank\CashflowLib::getById($data->omniboxFilters['id'] ?? NULL);

		$bankAccountViewed = \structure\MemberLib::getViewCached($data->eStructure, 'viewAccountingBankAccount');

		if(get_exists('bankAccount')) {

			$eBankAccount = \bank\BankAccountLib::getById(GET('bankAccount'));
			\structure\MemberLib::setViewCached('viewAccountingBankAccount', $data->eStructure, $eBankAccount);

		} else if(
			$data->eCashflowSelected->notEmpty() and
			$data->cBankAccount->offsetExists($data->eCashflowSelected['account']['id'])
		) {

			$eBankAccount = $data->cBankAccount->offsetGet($data->eCashflowSelected['account']['id']);
			\structure\MemberLib::setViewCached('viewAccountingBankAccount', $data->eStructure, $eBankAccount);

		} else if(
			$bankAccountViewed !== NULL and
			$data->cBankAccount->offsetExists($bankAccountViewed)
		) {

			$eBankAccount = $data->cBankAccount->offsetGet($bankAccountViewed);

		} else if($data->cBankAccount->notEmpty()) {

			$eBankAccount = $data->cBankAccount->first();
			\structure\MemberLib::setViewCached('viewAccountingBankAccount', $data->eStructure, $eBankAccount);

		} else {

			$eBankAccount = new \bank\BankAccount();

		}

		$eImportLast = \bank\ImportLib::getLastByAccount($eBankAccount, \bank\Import::ENABLE_BANKING);

		$isEnableBankingMute = \bank\BankAccountLib::isConnectionMute($eBankAccount, $eImportLast);

		// Poser une propriété sur un compte vide le rendrait notEmpty(), et la recherche irait
		// ensuite filtrer sur un identifiant de compte qui n'existe pas.
		if($eBankAccount->notEmpty()) {
			$eBankAccount['isEnableBankingMute'] = $isEnableBankingMute;
			$eBankAccount['isEnableBankingAccessValid'] = \bank\BankAccountLib::isAccessValid($eBankAccount);
			$eBankAccount['nImportReading'] = \bank\ImportLib::countReading($eBankAccount);
			$eBankAccount['nImportPending'] = $data->eStructure->canManageAccounting() ? \bank\ImportLib::countPending($eBankAccount) : 0;

			if($data->eStructure->canManageAccounting()) {
				$eBankAccount['hasCashflowLinked'] = \bank\BankAccountLib::hasCashflowLinked($eBankAccount);
			}

		}

		// Si la mise à jour quotidienne a échoué on la relance manuellement, sauf quand la connexion
		// est perdue : la relance échouerait à chaque affichage de la page, en tenant l'utilisateur.
		if(
			LIME_ENV === ENV_PROD and
			\bank\AggregatorLib::exists() and
			$eBankAccount->notEmpty() and
			$eBankAccount['enableBankingAccountId'] !== NULL and
			$isEnableBankingMute === FALSE and
			($data->eImportCurrent->empty() or
			$data->eImportCurrent['processedAt'] < date('Y-m-d H:i:s', \Clock::shift(\Clock::datetime().' - 1 day'))) and
			\bank\AggregatorLib::reserveRetry($data->eStructure, $eBankAccount)
		) {

			$fw = new FailWatch();

			\bank\AggregatorLib::importForAccount($data->eStructure, $eBankAccount, automatic: TRUE);

			if($fw->ok()) {
				$data->eImportCurrent = \bank\ImportLib::getLastImport();
			}

		}

		if($data->eCashflowSelected->notEmpty() and $data->eCashflowSelected['account']->is($eBankAccount) === FALSE) {
			$data->eCashflowSelected = new \bank\Cashflow();
		}

		$status = $data->omniboxFilters['status'] ?? NULL;

		if($data->eCashflowSelected->notEmpty() and $data->eCashflowSelected['status'] === \bank\Cashflow::DELETED) {
			$status = \bank\Cashflow::DELETED;
			unset($data->omniboxFilters['status']);
		}

		$filters = $data->omniboxFilters;
		$filters['status'] = $status;
		$filters['id'] = $data->eCashflowSelected->empty() ? NULL : $data->eCashflowSelected['id'];

		// Des opérations désignées par leurs identifiants, comme celles que l'import en comptabilité n'a pas pu
		// proposer, se montrent toutes, quel que soit leur compte. L'écran ne se donne alors pour aucun compte :
		// ni onglet, ni solde, ni import, et chaque ligne nomme le sien.
		$isAllBankAccounts = (($data->omniboxFilters['ids'] ?? NULL) !== NULL);
		$data->eBankAccountShown = $isAllBankAccounts ? new \bank\BankAccount() : $eBankAccount;

		// Une connexion qui aboutit reprend sans écran le compte des à-nouveaux (BankAccountLib::getOpeningClass()) :
		// l'accueil de la connexion le dit, pour que la structure le change s'il est celui d'un autre compte bancaire,
		// tant qu'aucune écriture ne l'a fixé (acceptUpdateAccountNumber())
		$data->openingBalanceConnected = NULL;

		if(
			GET('start-success') === 'EnableBanking::connected' and
			$data->eBankAccountShown->notEmpty() and
			\bank\BankAccountLib::hasCashflowLinked($data->eBankAccountShown) === FALSE
		) {
			$data->openingBalanceConnected = \bank\BankAccountLib::getOpeningBalance($data->eBankAccountShown);
		}

		// La tuile des paiements à rapprocher compte les opérations du compte affiché, toutes sans compte
		$data->nSuggestion = $data->eBankAccountShown->empty() ? count($waiting['cashflow']) : ($waiting['bankAccount'][$data->eBankAccountShown['id']] ?? 0);

		$search = \bank\CashflowLib::getSearch(
			$filters,
			$data->eBankAccountShown,
			$data->eStructure->usesAccounting() ? \financialYear\FinancialYearLib::getById(GET('year')) : new \financialYear\FinancialYear(),
			$data->eImport,
			date: \bank\Cashflow::GET('date', 'date'),
			fitid: GET('fitid'),
			margin: GET('margin', 'float', 0),
			sort: GET('sort', default: 'date-')
		);

		$data->eBankAccount = $eBankAccount;

		$hasSort = get_exists('sort');
		$data->search = clone $search;

		$data->page = GET('page', 'int');

		[$data->cCashflow, $data->nCashflow, $data->nPage] = \bank\CashflowLib::getAll($search, $data->page, $hasSort);

		// La bande d'un compte sans opération remplace l'import de l'en-tête : décidé une fois ici, les deux
		// ne peuvent ni le perdre ni le doubler. Le compte se lit sur le total, pas sur la page : une page
		// au-delà de la dernière n'affiche aucune opération sur un compte qui en porte.
		$data->isStart = ($isAllBankAccounts === FALSE and $data->nCashflow === 0 and $data->search->empty(['ids', 'bankAccount']));
		// Où ramène l'import de la bande : ici, sauf venu de l'appel d'un cahier Stripe ou SumUp. Le
		// paramètre ne peut pas s'appeler `origin` : la réécriture des écrans de structure pose son propre
		// `origin=internal` (main/main/conf/rewrite), qui recouvre celui du lien
		$data->origin = GET('importOrigin', ['register'], 'operations');
		$data->canImport = (
			$data->eStructure->canManageAccounting() and
			$eBankAccount->notEmpty() and
			$eBankAccount->acceptImport()
		);
		// La bande d'un compte sans opération pousse d'abord à le relier à sa banque, sous les gardes de
		// /bank/account:connect et d'EnableBanking : une structure de formation, ou de test sur le bac à sable,
		// ne se relie à aucune banque
		$data->canConnect = (
			$data->isStart and
			$data->eStructure->canManageAccounting() and
			$data->eStructure->acceptRealService() and
			$data->eStructure->acceptRealAccounting() and
			$eBankAccount->acceptConnectEnableBanking() and
			\bank\BankAccountLib::acceptConnection()
		);
		// Un compte relié à sa banque reçoit ses opérations par la synchronisation, l'en-tête ne lui
		// propose donc pas de relevé. La bande garde la règle de la route d'import : sur un compte qui
		// n'a encore aucune opération, elle est le seul accès à l'import.
		$data->canImportFromHeader = (
			$data->canImport and
			$isAllBankAccounts === FALSE and
			$eBankAccount['enableBankingAccountId'] === NULL
		);
		$data->amountToJustify = $isToJustify ? \bank\CashflowLib::getAmount($search) : NULL;
		$data->gaps = \bank\CashflowLib::getGapsByPage($eBankAccount, $data->search, $data->page, $data->nPage, $data->cCashflow);

		$data->hasLettering = \bank\CashflowLib::prepareList($data->eStructure, $data->cCashflow, $waiting);

		// Le compte de l'onglet, pour la bande d'import : sur le compte vide d'une structure qui vient de supprimer le
		// sien, la propriété n'existe pas
		$hasAccountNumber = ($eBankAccount->notEmpty() and $eBankAccount['accountNumber'] !== NULL);

		// Le règlement qu'un écran de précomptabilité a désigné : la liste devient alors le choix de
		// l'opération bancaire qui lui correspond, et non le tableau de gestion habituel.
		$data->ePaymentPending = \bank\ReconciliationLib::getPendingPayment(GET('payment', '?int'));

		if($data->ePaymentPending->notEmpty()) {
			[$data->ePaymentPending['eCustomer'], $data->ePaymentPending['eThirdParty']] = \bank\ReconciliationLib::getCounterpartByPayment($data->ePaymentPending);
		}

		// Le mois que la précomptabilité régularise : il n'a rien à faire dans la recherche, il n'est là
		// que pour ramener l'utilisateur d'où il vient une fois le rapprochement fait.
		$data->month = \preaccounting\ResumeLib::readPendingMonth(GET('month', '?string'));

		$data->cImportWaiting = \bank\ImportLib::getWaitingImports();
		if($data->eImportCurrent->notEmpty()) {
			$data->eImportCurrent['nCashflowWaiting'] = \bank\CashflowLib::countSuggestionWaitingByImport($data->eImportCurrent);
		}

		$data->eStructure['canEnableBanking'] = \bank\BankAccountLib::acceptConnection();

		// Le compte comptable en premier : sans lui aucune écriture ne sort des opérations bancaires, et
		// la bande qui le réclame s'affiche juste en dessous. Inviter à importer avant qu'il soit posé
		// propose un geste que le suivant contredit.
		$data->showImportBanner = (
			$hasAccountNumber
			and $data->eStructure['eFinancialYear']->notEmpty()
			and \preaccounting\ResumeLib::hasImportedPayments($data->eStructure) === FALSE
			and \preaccounting\ResumeLib::hasImportablePayments($data->eStructure, $data->eStructure['eFinancialYear'])
		);

		throw new ViewAction($data);

	})
	->post('query', function($data) {

		\user\ConnectionLib::checkLogged();

		[$data->omniboxContext, $data->omniboxFilters] = new \bank\CashflowOmniboxUi()->readQuery($_POST);

		// Le compte vient de la boîte et non de la vue du membre : la vue porte le dernier compte
		// ouvert, qui n'est pas forcément celui de l'onglet d'où l'on tape.
		$cBankAccount = \bank\BankAccountLib::getList();
		$bankAccount = POST('bankAccount', 'int');

		$eBankAccount = $cBankAccount->offsetExists($bankAccount) ? $cBankAccount[$bankAccount] : new \bank\BankAccount();

		$data->months = \bank\CashflowLib::getMonthsByAccount($eBankAccount);
		$data->query = POST('query', '?string') ?? '';

		throw new ViewAction($data);

	});

// La page d'une opération bancaire s'ouvre à qui lit la liste : l'observateur la voit sans geste
new \bank\CashflowPage(function($data) {

	\structure\StructureLib::load($data, accounting: TRUE, closed: 'bank');

	$data->eStructure->validate('canObserveAccounting');

})
	->read('/@/banque/operation/{id}', function($data) {

		// La suggestion et ses gestes vont à qui gère la comptabilité, comme la page des rapprochements
		$eCashflowWaiting = $data->eStructure->canManageAccounting() ? \preaccounting\ReconciliateLib::getWaitingCashflow($data->eStructure, $data->e) : new \bank\Cashflow();

		\bank\CashflowLib::prepareRead($data->eStructure, $data->e, $eCashflowWaiting);

		// Ouverte depuis le rapprochement manuel d'un justificatif, la page ramène à sa fiche
		$data->eProofOrigin = \proof\CandidateLib::getProofOrigin();

		throw new ViewAction($data);

	});

// Le panneau d'une opération qui n'attend plus d'écriture laisse la place à la liste : ouvert seul, il se recharge après son
// propre envoi. La navigation ajax y garde le message du geste, qu'une redirection perdrait en chargeant une autre page
$validatePanel = function(\stdClass $data): void {

	if($data->e->acceptAllocate()) {
		return;
	}

	$data->url = \structure\StructureUi::urlBankOperations($data->eStructure);

	if(Route::getRequestedWith() === 'ajax') {
		throw new ViewAction($data, ':panelClosed');
	}

	// Redirection provisoire, cette adresse rouvre le panneau quand l'opération attend de nouveau une écriture
	throw new RedirectAction($data->url, httpStatus: 'HTTP/1.1 302 Found');

};

new \bank\CashflowPage(function($data) {

	\structure\StructureLib::load($data, accounting: TRUE);
	$data->eStructure->validate('canManageAccounting', 'usesAccounting');

})
	->applyElement(function($data, \bank\Cashflow $e) {

		if(
			$data->eStructure['eFinancialYear']['accountingType'] === \financialYear\FinancialYear::CASH and
			\financialYear\FinancialYearLib::isDateInFinancialYear($e['date'], $data->eStructure['eFinancialYear']) === FALSE
		) {
			throw new NotExistsAction();
		}

		// Une opération nouvelle attend le numéro de sa banque pour s'écrire. Celle qu'un import FEC a déjà rapprochée a sa
		// ligne de banque : le panneau qui modifie ou dissocie ses écritures passe par ces pages
		if($e['account']['accountNumber'] === NULL and $e['status'] !== \bank\Cashflow::ALLOCATED) {
			throw new NotExistsAction();
		}

		$data->eStructure['eFinancialYear'] = \bank\CashflowLib::getFinancialYear($e, $data->eStructure['eFinancialYear'], $data->eStructure['cFinancialYear']);

	})
	->quick(['suggestedThirdParty', 'suggestedMethod'])
	->read('allocate', function($data) use($validatePanel) {

		$validatePanel($data);

		if(\financialYear\HasVatLib::prepare($data, \financialYear\FinancialYearLib::getByDate($data->e['date']), 'cashflowAllocate')) {
			throw new ViewAction($data, 'financialYear/hasVat:panel');
		}

		$group = GET('group', 'array', []);

		$data->cCashflowGroup = \bank\CashflowLib::getForAllocateGroup($group, $data->e);
		$data->amount = abs(\bank\CashflowLib::getGroupAmount($data->cCashflowGroup));
		$data->nCashflowDiscarded = count(\bank\CashflowLib::parseGroup($group, $data->e)) - $data->cCashflowGroup->count();

		$data->ePatternSelected = \journal\PatternLib::getById(GET('pattern', '?int'));

		$data->patternOverflow = NULL;

		$data->cPatternOperation = \journal\PatternLib::apply(
			$data->ePatternSelected,
			$data->amount,
			$data->e->getMemo(),
			$data->cCashflowGroup->last()['date'],
			$data->eStructure['eFinancialYear'],
			$data->patternOverflow,
			eThirdPartySuggested: $data->e['suggestedThirdParty']
		);

		if($data->cPatternOperation->empty()) {
			$data->ePatternSelected = new \journal\Pattern();
		}

		// L'échéance d'un emprunt passe après la trame choisie et avant le justificatif, sauf quand celui-ci est demandé (C2)
		$data->loanDue = [];

		if(
			$data->cPatternOperation->empty() and
			$data->cCashflowGroup->count() === 1 and
			GET('proof') !== 'used' and
			\loan\LoanSetting::isActive($data->eStructure)
		) {

			$data->loanDue = \loan\DueLib::getByCashflow($data->e, $data->amount, $data->eStructure['eFinancialYear']);

			if($data->loanDue !== []) {

				$data->cPatternOperation = \journal\PatternLib::replay(
					\loan\DueLib::getPattern($data->loanDue['eLoan'], $data->loanDue['due'], $data->loanDue['part'], $data->eStructure['eFinancialYear']),
					$data->amount,
					$data->e->getMemo(),
					$data->cCashflowGroup->last()['date'],
					$data->eStructure['eFinancialYear'],
					$data->patternOverflow,
					eThirdPartySuggested: $data->e['suggestedThirdParty']
				);

				// Un compte de la trame manque au plan : la saisie reste ordinaire
				if($data->cPatternOperation->empty()) {
					$data->loanDue = [];
				}

			}

		}

		$data->proofWriting = $data->eStructure->canProof()
			? \proof\WritingLib::prepareCashflow($data->e, $data->cCashflowGroup, $data->amount, (GET('proof') !== 'none' and $data->loanDue === []), $data->eStructure['eFinancialYear'])
			: NULL;

		$chargeRefusal = ($data->proofWriting === NULL) ? NULL : \preaccounting\BankLib::getChargeRefusal($data->eStructure, $data->e, $data->eStructure['eFinancialYear']);
		$data->proofWriting = \proof\WritingLib::applyChargeRefusal($data->eStructure, $data->proofWriting, $chargeRefusal, $data->e);
		$data->chargeRefusal = NULL;

		$data->cProof = $data->eStructure->canProof() ? \proof\WritingLib::getByCashflows($data->cCashflowGroup) : new Collection();

		if($data->proofWriting !== NULL and $data->proofWriting['used'] and $data->ePatternSelected->empty()) {
			$data->cPatternOperation = \proof\WritingLib::getOperationsWriting($data->proofWriting, $data->amount, $data->e['type'], $data->e->getMemo(), $data->cCashflowGroup->last()['date'], $data->eStructure['eFinancialYear']);
		}

		// Depuis l'écran de la banque, le panneau reprend le compte que l'historique propose, après la trame,
		// l'échéance d'emprunt et le justificatif, qui disent chacun plus que lui. Un justificatif qui confirme
		// la ligne n'en dit pas le compte : celui de l'historique s'y pose, comme à l'import
		if(
			GET('origin') === 'bank-history' and
			$data->cCashflowGroup->count() === 1
		) {

			// Un refus de la charge directe vient du classement que getAllocateOperations() referait pour ne rien rendre
			if($data->cPatternOperation->empty()) {

				if($chargeRefusal === NULL) {
					$data->cPatternOperation = \preaccounting\BankLib::getAllocateOperations($data->eStructure, $data->e, $data->amount, $data->eStructure['eFinancialYear']);
				}

				// Sans justificatif, aucun autre champ ne dit pourquoi l'écriture reste vide
				if($data->proofWriting === NULL and $data->cPatternOperation->empty()) {
					$chargeRefusal = \preaccounting\BankLib::getChargeRefusal($data->eStructure, $data->e, $data->eStructure['eFinancialYear']);
					$data->chargeRefusal = $chargeRefusal;
				}

			} else if($data->proofWriting !== NULL and $data->proofWriting['used'] and $data->ePatternSelected->empty()) {
				\preaccounting\BankLib::applyAllocateAccount($data->eStructure, $data->e, $data->cPatternOperation, $data->eStructure['eFinancialYear']);
			}

		}

		// Le journal que l'enregistrement prendrait, d'où que vienne le compte de l'écriture préremplie
		$data->eJournalCode = \journal\OperationLib::getJournalCodeByDefault($data->cPatternOperation, $data->eStructure['eFinancialYear']);

		// Un justificatif d'achat repris, ou réglé à l'engagement par l'opération, met l'écriture au journal des achats,
		// comme sa saisie depuis le journal (`journal/page/operation.p.php`)
		if(
			$data->eJournalCode->empty() and
			$data->proofWriting !== NULL and
			($data->proofWriting['fill'] === \proof\WritingLib::INVOICE_FIRST or $data->proofWriting['used']) and
			$data->proofWriting['cProof']->count() === 1 and
			$data->proofWriting['eProof']['direction'] === \proof\Proof::IN and
			in_array($data->proofWriting['eProof']['nature'], [\proof\Proof::INVOICE, \proof\Proof::CREDIT_NOTE, \proof\Proof::RECEIPT, \proof\Proof::PAYMENT_SCHEDULE], TRUE)
		) {
			$data->eJournalCode = \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_BUY);
		}

		$data->isCommon = (\journal\OperationLib::hasDivergentValues($data->cPatternOperation, ['date', 'document', 'thirdParty']) === FALSE);

		// Payment methods
		$data->cPaymentMethod = \payment\MethodLib::getByStructure($data->eStructure, NULL, FALSE, NULL);
		$data->cJournalCode = \journal\JournalCodeLib::deferred();

		// Le prochain numéro de pièce, que le champ reprend quand le journal choisi les numérote seul.
		// Calculé comme à la saisie manuelle (journal/page/operation.p.php) : le chemin bancaire ne le
		// faisait pas, et choisir un tel journal n'y remplissait donc jamais la pièce comptable.
		$data->nextDocument = $data->cJournalCode->find(fn(\journal\JournalCode $eJournalCode) => $eJournalCode['documentNumberAuto'])->notEmpty()
			? \journal\OperationLib::getNextDocument($data->eStructure['eFinancialYear'])
			: NULL;

		['accountLabel' => $accountLabel, 'reason' => $data->suggestionReason] = \bank\CashflowLib::suggestChargeAccount($data->e);

		$data->ePatternSuggested = ($accountLabel === NULL or $chargeRefusal !== NULL or $data->ePatternSelected->notEmpty() or $data->cPatternOperation->notEmpty())
			? new \journal\Pattern()
			: \journal\PatternLib::suggest($accountLabel, $data->amount, $data->eStructure['eFinancialYear']);

		$data->hasVat = \structure\ConfigurationLib::getHasVatByDate($data->eStructure, $data->e['date']);
		$data->restrictsIntracomGoods = (\vat\DeclarationLib::getCerfa($data->eStructure['eFinancialYear']) === \vat\Declaration::CA12);

		$data->withoutProof = ($data->cCashflowGroup->count() === 1 and $data->e->canProofStatus() and $data->e->acceptWithoutProof())
			? \proof\WithoutProofLib::prepare($data->eStructure, $data->eStructure['eFinancialYear'])
			: NULL;

		if($data->eStructure['eFinancialYear']->isCashReceipts()) {

			// Les comptes que le rattachement propose d'office, un d'achat et un de vente
			$data->cAccount = \account\AccountLib::askByClasses(array_map(strval(...), \journal\CashReceiptsBookLib::DEFAULT_ACCOUNTS), $data->eStructure['eFinancialYear']);

		} else {

			$data->cAccount = new Collection();

		}

		// Le compte d'une écriture sur un 16 ou un 661 renvoie à ses emprunts, ou à leur saisie. L'échéancier
		// d'emprunt relève de la comptabilité complète, le livre des recettes n'y renvoie pas.
		$data->eStructure['loansLink'] = (
			$data->eStructure['eFinancialYear']->isCashReceipts() === FALSE and
			\loan\LoanSetting::acceptLinks($data->eStructure)
		);
		$data->eStructure['cLoan'] = $data->eStructure['loansLink'] ? \loan\LoanLib::getWithAccount() : new Collection();
		$data->eStructure['loanCreate'] = ($data->eStructure['loansLink'] and new \loan\Loan()->assertCreate());

		// L'échéance reconnue nomme son emprunt : les autres emprunts de son compte ne la concernent pas
		if($data->loanDue !== []) {

			$eLoanDue = $data->loanDue['eLoan'];

			$data->eStructure['cLoan'] = $data->eStructure['cLoan']->find(fn(\loan\Loan $eLoan) => (
				$eLoan->is($eLoanDue) or
				$eLoan['accountLabel'] !== $eLoanDue['accountLabel']
			));

		}

		throw new ViewAction($data);

	})
	->write('addAllocate', function($data) {

		$data->index = POST('index');
		$eThirdParty = post_exists('thirdParty') ? \thirdParty\ThirdPartyLib::getById(POST('thirdParty')) : new \thirdParty\ThirdParty();
		$data->eOperation = new \journal\Operation([
			'account' => new \account\Account(),
			'thirdParty' => $eThirdParty,
			'cOperationCashflow' => new Collection(['cashflow' => $data->e]),
			'cJournalCode' => \journal\JournalCodeLib::deferred(),
		]);

		$data->cPaymentMethod = \payment\MethodLib::getByStructure($data->eStructure, NULL, FALSE, NULL);
		$data->hasVat = \structure\ConfigurationLib::getHasVatByDate($data->eStructure, $data->e['date']);
		$data->restrictsIntracomGoods = (\vat\DeclarationLib::getCerfa($data->eStructure['eFinancialYear']) === \vat\Declaration::CA12);

		throw new ViewAction($data);

	}, addValidate: ['acceptAddAllocate'])
	->write('selectPattern', function($data) {

		$data->cCashflowGroup = \bank\CashflowLib::getForAllocateGroup(POST('group', 'array', []), $data->e);

		$data->ePatternSelected = \journal\PatternLib::getById(POST('pattern', '?int'));

		$data->patternOverflow = NULL;

		$amount = abs(\bank\CashflowLib::getGroupAmount($data->cCashflowGroup));

		$data->cPatternOperation = \journal\PatternLib::apply(
			$data->ePatternSelected,
			$amount,
			$data->e->getMemo(),
			$data->cCashflowGroup->last()['date'],
			$data->eStructure['eFinancialYear'],
			$data->patternOverflow,
			eThirdPartyEntered: \thirdParty\ThirdPartyLib::getById(POST('thirdParty', '?int')),
			eThirdPartySuggested: $data->e['suggestedThirdParty']
		);

		// Une opération similaire se rejoue comme une trame : ses écritures en décrivent une (PatternDraftLib),
		// que le montant de l'opération en cours redistribue
		$similar = POST('similar', '?int');

		$data->eCashflowSimilar = ($similar !== NULL)
			? \bank\CashflowLib::getSimilarById($data->e, $similar, $data->eStructure['eFinancialYear'])
			: new \bank\Cashflow();

		if($data->eCashflowSimilar->notEmpty()) {

			$data->cPatternOperation = \journal\PatternLib::replay(
				$data->eCashflowSimilar['ePattern'],
				$amount,
				$data->e->getMemo(),
				$data->cCashflowGroup->last()['date'],
				$data->eStructure['eFinancialYear'],
				$data->patternOverflow,
				eThirdPartyEntered: \thirdParty\ThirdPartyLib::getById(POST('thirdParty', '?int')),
				eThirdPartySuggested: $data->e['suggestedThirdParty']
			);

		}

		$fw = new FailWatch();

		if($data->ePatternSelected->notEmpty() and $data->ePatternSelected['status'] !== \journal\Pattern::ACTIVE) {
			\journal\Pattern::fail('patternInactive', wrapper: 'patternChoice');
		}

		if($data->patternOverflow !== NULL) {
			\journal\Pattern::fail('patternOverflow', $data->patternOverflow, wrapper: 'patternChoice');
		}

		// Dissociée ou réaffectée depuis l'ouverture de la liste, l'opération ne décrit plus rien à rejouer
		if($similar !== NULL and $data->eCashflowSimilar->empty()) {
			\bank\Cashflow::fail('similarUnavailable', wrapper: 'patternChoice');
		}

		$fw->validate();

		$data->proofWriting = $data->eStructure->canProof()
			? \proof\WritingLib::prepareCashflow($data->e, $data->cCashflowGroup, $amount, (POST('proof') === 'used' and $data->cPatternOperation->empty()), $data->eStructure['eFinancialYear'])
			: NULL;

		$chargeRefusal = ($data->proofWriting === NULL) ? NULL : \preaccounting\BankLib::getChargeRefusal($data->eStructure, $data->e, $data->eStructure['eFinancialYear']);
		$data->proofWriting = \proof\WritingLib::applyChargeRefusal($data->eStructure, $data->proofWriting, $chargeRefusal, $data->e);

		if($data->cPatternOperation->empty()) {

			$data->ePatternSelected = new \journal\Pattern();

			if($data->proofWriting !== NULL and $data->proofWriting['used']) {

				$data->cPatternOperation = \proof\WritingLib::getOperationsWriting($data->proofWriting, $amount, $data->e['type'], $data->e->getMemo(), $data->cCashflowGroup->last()['date'], $data->eStructure['eFinancialYear']);

			} else {

				// À l'engagement, la grille vidée garde le tiers et le numéro de la pièce que l'opération règle, comme à l'ouverture du panneau
				$isInvoiceFirst = ($data->proofWriting !== NULL and $data->proofWriting['fill'] === \proof\WritingLib::INVOICE_FIRST and $data->proofWriting['cProof']->count() === 1);

				$data->cPatternOperation = new Collection([new \journal\Operation([
					'account' => new \account\Account(),
					'thirdParty' => $isInvoiceFirst ? $data->proofWriting['eProof']['thirdParty'] : new \thirdParty\ThirdParty(),
					'document' => $isInvoiceFirst ? $data->proofWriting['eProof']->getNumberDocument() : NULL,
					'cOperationCashflow' => new Collection(['cashflow' => $data->e]),
					'cJournalCode' => \journal\JournalCodeLib::deferred(),
					'isRequested' => FALSE,
					'amountIncludingVAT' => '',
				])]);

			}

		}

		$data->patternNext = POST('patternNext', 'int', 0);
		$data->patternRemove = \journal\PatternLib::parseRemovedIndexes(POST('patternRemove', '?string'));
		$data->isAssociate = FALSE;

		// L'opération similaire impose son journal. Sinon, un choix qui remplit la grille depuis sa première
		// ligne montre celui que l'enregistrement prendrait ; ajouté sous des lignes déjà saisies, il n'en pose pas.
		if($data->eCashflowSimilar->notEmpty() and $data->eCashflowSimilar['ePattern']['eJournalCode']->notEmpty()) {
			$data->eJournalCode = $data->eCashflowSimilar['ePattern']['eJournalCode'];
		} else if($data->patternNext === 0) {
			$data->eJournalCode = \journal\OperationLib::getJournalCodeByDefault($data->cPatternOperation, $data->eStructure['eFinancialYear']);
		} else {
			$data->eJournalCode = new \journal\JournalCode();
		}

		$data->cPaymentMethod = \payment\MethodLib::getByStructure($data->eStructure, NULL, FALSE, NULL);
		$data->hasVat = \structure\ConfigurationLib::getHasVatByDate($data->eStructure, $data->e['date']);
		$data->restrictsIntracomGoods = (\vat\DeclarationLib::getCerfa($data->eStructure['eFinancialYear']) === \vat\Declaration::CA12);

		throw new ViewAction($data);

	}, addValidate: [\bank\CashflowLib::validateAllocate(...), 'acceptAllocate'])
	->write('selectWithoutProof', function($data) {

		$treatment = POST('missingTreatment');

		if(in_array($treatment, [\proof\WithoutProofLib::NOT_CHARGE, \proof\WithoutProofLib::CHARGE], TRUE) === FALSE) {
			throw new NotExpectedAction('Invalid treatment');
		}

		$kind = \proof\WithoutProofLib::getKind($data->eStructure['eFinancialYear']);
		$cAccount = \proof\WithoutProofLib::getAccounts($kind, $data->eStructure['eFinancialYear']);

		$accountNumber = POST('missingAccount');

		$data->isAssociate = ($treatment === \proof\WithoutProofLib::NOT_CHARGE and $accountNumber === \proof\WritingLib::ASSOCIATE and $kind !== \proof\WithoutProofLib::INDIVIDUAL);

		if($data->isAssociate) {
			$accountNumber = '';
		} else if($cAccount->offsetExists($accountNumber) === FALSE) {
			$accountNumber = ($cAccount->count() === 1) ? $cAccount->first()['class'] : '';
		}

		['accountLabel' => $accountLabelSuggested] = \bank\CashflowLib::suggestChargeAccount($data->e);

		$data->cPaymentMethod = \payment\MethodLib::getByStructure($data->eStructure, NULL, FALSE, NULL);
		$data->hasVat = \structure\ConfigurationLib::getHasVatByDate($data->eStructure, $data->e['date']);

		if(POST('for') === 'update') {

			$eOperationUpdated = \proof\WithoutProofLib::getOperationForUpdate($data->e, POST('operation', 'int'));

			if($eOperationUpdated->empty()) {
				throw new NotExpectedAction('Operation not in cashflow');
			}

			$data->eFinancialYear = $eOperationUpdated['financialYear'];

			// L'écriture garde sa date, qui décide de sa période de TVA : celle de la banque ne sert qu'à la création
			$data->hasVat = \structure\ConfigurationLib::getHasVatByDate($data->eStructure, $eOperationUpdated['date']);

			$data->eOperation = \proof\WithoutProofLib::getOperation($treatment, $accountNumber, $accountLabelSuggested, $data->e['type'], abs($data->e['amount']), $eOperationUpdated['description'], $eOperationUpdated['date'], $data->eFinancialYear);
			$data->eOperation['document'] = $eOperationUpdated['document'];
			$data->eOperation['id'] = $eOperationUpdated['id'];
			$data->eOperation['thirdParty'] = $eOperationUpdated['thirdParty'];
			$data->eOperation['isRequested'] = TRUE;
			$data->eOperation['cExpense'] = \asset\ExpenseLib::getByOperation($eOperationUpdated);

			$data->restrictsIntracomGoods = (\vat\DeclarationLib::getCerfa($data->eFinancialYear) === \vat\Declaration::CA12);

			throw new ViewAction($data, ':selectWithoutProofUpdate');

		}

		$data->cCashflowGroup = new Collection([$data->e['id'] => $data->e]);

		$data->proofWriting = NULL;

		$data->ePatternSelected = new \journal\Pattern();
		$data->eCashflowSimilar = new \bank\Cashflow();
		$data->cPatternOperation = new Collection([
			\proof\WithoutProofLib::getOperation(
				$treatment,
				$accountNumber,
				$accountLabelSuggested,
				$data->e['type'],
				abs($data->e['amount']),
				$data->e->getMemo(),
				$data->e['date'],
				$data->eStructure['eFinancialYear']
			)
		]);

		// Revenue à « Un associé », la ligne de l'associé reprend celui que son champ a gardé
		$data->eThirdParty = $data->isAssociate ? \thirdParty\ThirdPartyLib::getById(POST('associate', '?int')) : new \thirdParty\ThirdParty();
		['eAccount' => $data->eAccount, 'nextClass' => $data->nextClass, 'accountLabel' => $accountLabel] = \proof\WritingLib::getAssociateLine($data->eThirdParty, $data->eStructure['eFinancialYear']);

		if($data->eThirdParty->notEmpty()) {
			$data->cPatternOperation->first()['thirdParty'] = $data->eThirdParty;
			$data->cPatternOperation->first()['accountLabel'] = $accountLabel;
		}

		$data->patternNext = 0;
		$data->patternRemove = \journal\PatternLib::parseRemovedIndexes(POST('patternRemove', '?string'));
		$data->eJournalCode = \journal\OperationLib::getJournalCodeByDefault($data->cPatternOperation, $data->eStructure['eFinancialYear']);

		$data->restrictsIntracomGoods = (\vat\DeclarationLib::getCerfa($data->eStructure['eFinancialYear']) === \vat\Declaration::CA12);

		throw new ViewAction($data, ':selectPattern');

	}, addValidate: ['canProofStatus', 'acceptWithoutProof'])
	->write('doAllocate', function($data) {

		\bank\CashflowLib::getImportData($data->e);

		$fw = new FailWatch();

		$withoutProof = ($data->e->canProofStatus() and $data->e->acceptWithoutProof());

		if(
			$withoutProof and
			in_array(POST('missingTreatment'), [\proof\WithoutProofLib::NOT_CHARGE, \proof\WithoutProofLib::CHARGE], TRUE) === FALSE
		) {
			\bank\Cashflow::fail('missingTreatment.check', wrapper: 'missingTreatment');
		}

		$isAssociate = ($withoutProof and POST('missingTreatment') === \proof\WithoutProofLib::NOT_CHARGE and POST('missingAccount') === \proof\WritingLib::ASSOCIATE);

		if($isAssociate) {

			if(\proof\WithoutProofLib::getKind($data->eStructure['eFinancialYear']) === \proof\WithoutProofLib::INDIVIDUAL) {
				throw new NotExpectedAction('Payer');
			}

			// Une trame remplace la ligne de l'associé sans défaire ce choix, et une autre ligne prend alors son rang : le compte de
			// l'associé ne va qu'à la ligne que la page a déclarée comme la sienne
			$associates = array_intersect_key(\proof\WritingLib::getAssociates($_POST), POST('associateLine', 'array'));

		} else {
			\journal\OperationLib::checkAccountNumbers($_POST);
		}

		// prepareOperations() lève depuis son propre FailWatch, qui ne rend que ses erreurs : celles de la page se valident avant
		$fw->validate();

		// La saisie d'associé réécrit la grille en écritures, et le verrou des fournisseurs comme la bascule de TVA lisent la grille postée
		$input = $isAssociate ? \proof\WritingLib::createAssociate($_POST, $associates) : $_POST;

		// Un doute que l'enregistrement a trouvé sans choix posté se montre avec sa case, à côté du refus ; un refus de
		// la même règle retire la case qu'un envoi précédent avait posée
		try {
			$cOperation = \bank\CashflowLib::allocate($data->eStructure, $data->e, $data->eStructure['eFinancialYear'], $input, $withoutProof, $_POST);
		} catch(\FailAction $action) {

			$data->fw = $action->getFailWatch();

			if($data->e['writingAlerts'] === [] and \bank\WritingAlertLib::isRefused($data->fw) === FALSE) {
				throw $action;
			}

			$data->writingAlerts = $data->e['writingAlerts'];

			throw new ViewAction($data, ':doAllocateAlert');

		}

		$ePattern = \journal\PatternLib::getById(POST('pattern', '?int'));

		if($ePattern->notEmpty()) {
			\journal\PatternLib::incrementUsed($ePattern);
		}

		// Même enchaînement qu'à la saisie d'une écriture : l'utilisateur vient de désigner une
		// immobilisation sur un produit de cession, et le bien est toujours au bilan.
		$eOperationAssetToDispose = \asset\AssetLib::getPendingDisposal($cOperation);

		if($eOperationAssetToDispose->notEmpty()) {
			throw new RedirectAction(
				\structure\StructureUi::urlConnected('/asset/:dispose', $data->eStructure)
				.'&id='.$eOperationAssetToDispose['asset']['id']
			);
		}

		throw new ReloadAction('bank', \vat\SettlementLib::isRejectionUnmatched($cOperation) ? 'Cashflow::allocatedRejection' : 'Cashflow::allocated');

	}, addValidate: [\bank\CashflowLib::validateAllocate(...), 'acceptAllocate'])
	/* Une écriture qui règle plusieurs opérations bancaires d'un coup, saisie en partant du relevé.
	 *
	 * Le chemin est l'exact miroir de celui du livre journal : les écritures naissent d'abord sans
	 * contrepartie de trésorerie, puis chaque opération bancaire vient poser la sienne en s'y
	 * rattachant, du montant qui lui reste. Passer par prepareOperations() avec une seule opération
	 * bancaire ne le permettrait pas : il en déduit une contrepartie unique et refuse le groupe
	 * qu'elle laisse déséquilibré.
	 */
	->write('doAllocateGroup', function($data) {

		$cCashflow = \bank\CashflowLib::getForAllocateGroup(POST('group', 'array', []), $data->e);

		$fw = new FailWatch();

		if($cCashflow->count() < 2) {
			\Fail::log('Cashflow::allocateGroup.tooSmall');
		}

		\journal\OperationLib::checkAccountNumbers($_POST);

		// Exigé comme sur une opération seule : c'est ce que le FEC transporte en mode de règlement, et
		// prepareOperations() ne le réclame que sur le chemin qui lui passe une opération bancaire. Il se borne
		// ici à la structure, avant la transaction : un refus levé par prepareOperations() en sort sans l'annuler.
		if(\payment\MethodLib::deferred($data->eStructure)->offsetExists(POST('paymentMethod', 'int')) === FALSE) {
			\Fail::log('Cashflow::allocateGroup.paymentMethod');
		}

		\bank\CashflowLib::checkAssetSplit($cCashflow, $_POST);

		$fw->validate();

		// Le mode de paiement est saisi une fois pour tout le groupe, comme sur une opération seule, et la date de
		// règlement est celle des opérations : la grille n'écrit ni l'un ni l'autre, ils se posent donc à la main sur
		// chaque ligne. Des opérations de même date font une seule écriture, à leur date ; sinon chaque écriture
		// reprend celle de son opération (`CashflowLib::splitGroupInput()`).
		$input = $_POST;
		$amounts = $input['amount'] ?? [];
		$input['paymentDate'] = array_fill_keys(array_keys($amounts), $cCashflow->last()['date']);
		$input['paymentMethod'] = array_fill_keys(array_keys($amounts), POST('paymentMethod'));

		\journal\Operation::model()->beginTransaction();

			// Les fournisseurs d'abord, avant toute lecture qui figerait l'instantané, puis les opérations du
			// groupe, que prepareOperations() ne reçoit pas : la fiche d'un justificatif verrouille l'opération
			// avant d'écrire, un statut relu après les insertions la croiserait
			\bank\CashflowLib::lockSupplierDebt($data->eStructure['eFinancialYear'], $input);

			$cOperation = new \Collection();

			if(\bank\CashflowLib::lockWaiting($cCashflow) === FALSE) {
				\Fail::log('Operation::cashflow.notWaiting');
			} else {

				// Une écriture par opération quand leurs dates diffèrent, chacune à la date de son relevé. Chacune s'écrit
				// entière avant la suivante, comme des gestes faits l'un après l'autre : le solde du fournisseur et ce que
				// la cession laisse à basculer se lisent sur les écritures déjà écrites, jamais sur les suivantes.
				foreach(\bank\CashflowLib::splitGroupInput($cCashflow, $input) as $part) {

					$cOperationPart = \journal\OperationLib::prepareOperations($data->eStructure, $part['input'], manualFrom: \journal\CashReceiptsBookLib::FROM_BANK);

					if($cOperationPart->empty()) {
						\Fail::log('Cashflow::allocate.noOperation');
						break;
					}

					// Le partage pose sur chaque écriture le montant de son opération : un écart dit que la grille
					// n'égale pas le total du groupe
					if(\journal\OperationLib::getAmountLeftToAttach($cOperationPart) !== \bank\CashflowLib::getGroupAmount($part['cCashflow'])) {
						\Fail::log('Cashflow::allocateGroup.unbalanced');
					}

					\journal\OperationLib::validateAttachBankAccount($part['cCashflow'], \journal\OperationLib::getGroupsForAttach($cOperationPart->getIds()));

					\bank\CashflowLib::checkSupplierDebt($data->eStructure['eFinancialYear'], $cOperationPart);

					\financialYear\HasVatLib::checkOperations($data->eStructure, $cOperationPart);

					if($fw->ok()) {

						\bank\CashflowLib::attachOperations(
							$part['cCashflow'],
							$cOperationPart->getIds(),
							\journal\OperationLib::getThirdPartyByHashes([$cOperationPart->first()['hash']]),
							areCreated: TRUE
						);

						// Le rattachement a donné un nouveau hash à l'écriture, en base seulement, et la bascule s'écrit
						// sous celui que portent ses lignes
						$cOperationPart->setColumn('hash', \journal\OperationLib::getById($cOperationPart->first()['id'])['hash']);

						// La TVA d'une cession devient exigible à chaque encaissement (CGI, art. 298 bis, I, 2°) : chaque
						// écriture bascule la part de son règlement, la dernière le reste. La bascule se rattache à la
						// dernière opération de l'écriture et vient après ses contreparties : ses deux lignes se compensent,
						// elles n'ont pas leur place dans le montant que chaque opération vient rattacher.
						\asset\AssetLib::writeVatFlip($cOperationPart, $part['cCashflow']->last(), $part['input']);
						\vat\SettlementLib::writeFlip($cOperationPart->first()['hash']);

						$cOperation->mergeCollection($cOperationPart);

					} else {
						// Une écriture refusée arrête le partage : les suivantes ne s'écriraient que pour être annulées
						break;
					}

				}

			}

			// Le groupe règle ensemble une facture ouverte : le doute se juge au total, sur toutes ses écritures
			$data->writingAlerts = [];

			if($fw->ok()) {
				$data->writingAlerts = \bank\WritingAlertLib::check($data->eStructure['eFinancialYear'], $cCashflow, $cOperation, abs(\bank\CashflowLib::getGroupAmount($cCashflow)), \bank\WritingAlertLib::getChosen($_POST));
			}

			if($fw->ok()) {

				foreach($cCashflow as $eCashflow) {
					\preaccounting\SuggestionLib::deleteBy($eCashflow, new \selling\Invoice());
				}

			}

		if($fw->ko()) {
			\journal\Operation::model()->rollBack();
		} else {
			\journal\Operation::model()->commit();
		}

		if($data->writingAlerts !== [] or \bank\WritingAlertLib::isRefused($fw)) {
			$data->fw = $fw;
			throw new ViewAction($data, ':doAllocateAlert');
		}

		$fw->validate();

		$ePattern = \journal\PatternLib::getById(POST('pattern', '?int'));

		if($ePattern->notEmpty()) {
			\journal\PatternLib::incrementUsed($ePattern);
		}

		// Même enchaînement qu'à la saisie d'une écriture seule : l'utilisateur vient de désigner une
		// immobilisation sur un produit de cession, et le bien est toujours au bilan.
		$eOperationAssetToDispose = \asset\AssetLib::getPendingDisposal($cOperation);

		if($eOperationAssetToDispose->notEmpty()) {
			throw new RedirectAction(
				\structure\StructureUi::urlConnected('/asset/:dispose', $data->eStructure)
				.'&id='.$eOperationAssetToDispose['asset']['id']
			);
		}

		throw new ReloadAction('bank', \vat\SettlementLib::isRejectionUnmatched($cOperation) ? 'Cashflow::allocatedGroupRejection' : 'Cashflow::allocatedGroup');

	}, addValidate: [\bank\CashflowLib::validateAllocate(...), 'acceptAllocate'])
	->read('attach', function($data) use($validatePanel) {

		$validatePanel($data);

		$data->isLink = \journal\OperationLib::acceptLinkByDate($data->e);

		if($data->isLink === FALSE and $data->eStructure['eFinancialYear']->isAccrualEnabled()) {
			throw new NotExpectedAction('Cashflow #'.$data->e['id'].' is not dated in an accrual financial year');
		}

		$data->eThirdParty = \thirdParty\ThirdPartyLib::getById(GET('thirdParty'));

		// Le doute d'un doublon ouvre le panneau sur l'écriture qu'il a trouvée (`WritingAlertLib::getBankLines()`)
		$data->cOperationSelected = $data->isLink ?
			\journal\OperationLib::getForLinkSelected($data->e, GET('operations', 'array')) :
			new Collection();

		throw new ViewAction($data);

	})
	->read('calculateAttach', function($data) {

		$data->eThirdParty = \thirdParty\ThirdPartyLib::getById(GET('thirdParty'));

		$data->cOperationSelected = \journal\OperationLib::getByIds(GET('operations', 'array'));
		\journal\CashReceiptsBookLib::fillAttachNature($data->cOperationSelected, $data->eStructure['eFinancialYear']->isCashReceipts());

		$hashes = array_unique($data->cOperationSelected->getColumn('hash'));
		$cOperationAll = new Collection();
		foreach($hashes as $hash) {
			$cOperationAll->mergeCollection(\journal\OperationLib::getByHash($hash));
		}
		$data->cOperation = $cOperationAll;

		// Le panneau montre à l'engagement chaque ligne de l'écriture choisie
		foreach($data->cOperationSelected as $eOperation) {
			$eOperation['cOperationLine'] = $data->cOperation->find(fn($e) => $e['hash'] === $eOperation['hash']);
		}

		$data->isLink = \journal\OperationLib::acceptLinkByDate($data->e);
		$data->isLinkAccepted = ($data->isLink and $data->cOperation->notEmpty() and \journal\OperationLib::getLinkRefusal($data->e, $data->cOperation) === NULL);

		$data->isAttachAccepted = \journal\OperationLib::acceptAttach(new Collection([$data->e]), $data->cOperation);

		$getTotal = fn(Collection $cOperation): float => round($cOperation->sum(fn($e) => $e['type'] === \journal\Operation::CREDIT ? -1 * $e['amount'] : $e['amount']), 2);

		$data->totalBank = $getTotal($data->cOperation->find(fn($e) => \account\AccountLabelLib::isFromClass($e['accountLabel'], \account\AccountSetting::BANK_ACCOUNT_CLASS)));
		$data->isAttachBalanced = (round($data->e['amount'] + $getTotal($data->cOperation), 2) === 0.0);

		throw new ViewAction($data);

	}, addValidate: [\bank\CashflowLib::validateAttach(...), 'acceptAttach'])
	->write('doAttach', function($data) {

		\bank\CashflowLib::getImportData($data->e);

		$fw = new FailWatch();

		if(post_exists('operations') === FALSE) {
			\bank\Cashflow::fail('operationsRequiredForAttach', wrapper: 'operation');
		}

		$cOperationGroup = \journal\OperationLib::getGroupsForAttach(POST('operations', 'array'));

		// À l'engagement, le rattachement n'écrit rien : ni tiers à choisir, ni exercice ouvert à exiger
		if(\journal\OperationLib::isLinkSubmitted($data->e, $cOperationGroup)) {

			if(post_exists('operations')) {
				\journal\OperationLib::validateLink($data->e, $cOperationGroup, 'operation');
			}

			$fw->validate();

			\bank\CashflowLib::link($data->e, $cOperationGroup->first(), 'operation');

			// Ouvert depuis l'alerte d'un panneau sans page dessous (`CashflowAttach.setOrigin()`) : celui d'un justificatif ou
			// d'un rapprochement, rechargé, rejouerait un formulaire que l'opération n'accepte plus
			if(POST('origin') === 'panel') {
				throw new RedirectAction(\bank\CashflowUi::url($data->e).'?success=bank\\Cashflow::attached');
			}

			throw new ReloadAction('bank', 'Cashflow::attached');

		}

		$cOperation = \journal\OperationLib::getOperationsForAttach(POST('operations', 'array'));

		// Au livre, le tiers est facultatif : chaque écriture rattachée en répond par son propre exercice, jamais par
		// l'exercice affiché ni par ce qui est posté
		$eThirdParty = \thirdParty\ThirdPartyLib::getById(POST('thirdParty'));
		$isCashReceipts = \journal\OperationLib::isCashReceiptsForAttach($cOperation);

		if($eThirdParty->empty() and $isCashReceipts === FALSE) {
			\bank\Cashflow::fail('thirdPartyRequiredForAttach', wrapper: 'third-party');
		}

		if($cOperation->contains(fn(\journal\Operation $eOperation) => $eOperation['financialYear']->acceptAdd() === FALSE)) {
			\bank\Cashflow::fail('operationsClosedForAttach', [$isCashReceipts], wrapper: 'operation');
		}

		$cCashflow = new Collection([$data->e]);

		\journal\OperationLib::validateAttachBankAccount($cCashflow, $cOperationGroup);
		\journal\OperationLib::validateAttach($cCashflow, $cOperationGroup);

		$fw->validate();

		\bank\CashflowLib::attach($data->e, $cOperation, $eThirdParty);

		throw new ReloadAction('bank', 'Cashflow::attached');

	}, addValidate: [\bank\CashflowLib::validateAttach(...), 'acceptAttach']);

new \bank\CashflowPage(function($data) {

	\structure\StructureLib::load($data, accounting: TRUE);
	$data->eStructure->validate('hasAccounting', 'canManageAccounting');

})
	->write('doDelete', function($data) {

		\bank\CashflowLib::deleteCasfhlow($data->e);

		throw new ReloadAction('bank', 'Cashflow::deleted');

	}, validate: ['canDelete', 'acceptDelete'])
	->doUpdateProperties('undoDelete', ['status'],
		function($data) {

			\securing\LogLib::createByValues(\securing\LogSetting::EVENT_CASHFLOW_UNDELETE, $data->e);

			throw new ReloadAction('bank', 'Cashflow::undeleted');

		},
		validate: ['acceptUndoDelete']
	)
	->read('updateProofStatus', function($data) {

		$data->hasVat = \structure\ConfigurationLib::getHasVatByDate($data->eStructure, $data->e['date']);

		throw new ViewAction($data);

	}, validate: ['canProofStatus', 'acceptProofStatus'])
	->doUpdateProperties('doUpdateProofStatus', ['proofStatus', 'proofReason', 'proofReasonText'], function($data) {

		throw new ReloadAction('bank', match($data->e['proofStatus']) {
			\bank\Cashflow::NOT_REQUIRED => 'Cashflow::proofNotRequired',
			\bank\Cashflow::MISSING => 'Cashflow::proofMissing',
			NULL => 'Cashflow::proofUnmarked',
		});

	}, validate: ['canProofStatus', 'acceptProofStatus'])
	->read('deAllocate', function($data) {

		$data->action = GET('action');

		if($data->e->extractNotReconciliatedCashflowOperations()->empty()) {
			throw new NotExistsAction();
		}

		$data->cCashflowOther = \journal\OperationLib::getCashflowsForUnlink($data->e);
		$data->cOperation = \journal\OperationLib::getOperationsForUnlink($data->e);

		if($data->cOperation->empty()) {
			throw new NotExistsAction();
		}

		// Le geste emporte tous les groupes du mouvement, pas seulement le premier. Le menu d'une écriture ne lit que
		// son propre groupe, et y mène aussi quand un autre groupe de l'opération est verrouillé : le refus se dit.
		if($data->cOperation->contains(fn($eOperation) => $eOperation->acceptWrite() === FALSE)) {
			$fw = new FailWatch();
			\bank\Cashflow::fail('deallocateLocked');
			$fw->validate();
		}

		if($data->action === 'dissociate' and $data->cOperation->contains(fn($eOperation) => $eOperation->acceptCashflowLinkEdit() === FALSE)) {
			throw new NotExpectedAction('Dissociate is closed on an accrual financial year');
		}

		$ePayment = \preaccounting\PaymentLib::getByHash($data->eStructure, $data->cOperation->first()['hash']);
		$data->eInvoice = $ePayment['invoice'] ?? new \selling\Invoice();

		throw new ViewAction($data);

	}, addValidate: ['acceptDeallocate'])
	->write('doDeallocate', function($data) {

		$fw = new FailWatch();

		if($data->e->exists() === FALSE) {
			\bank\Cashflow::fail('internal');
		}

		$action = POST('action');
		if(in_array($action, ['dissociate', 'delete']) === FALSE) {
			throw new NotExpectedAction('Unable to do nothing but dissociate nor delete');
		}

		$cOperation = \journal\OperationLib::getOperationsForUnlink($data->e);

		if($cOperation->contains(fn($eOperation) => $eOperation->acceptWrite() === FALSE)) {
			\bank\Cashflow::fail('deallocateLocked');
		}

		$fw->validate();

		$excessesBefore = \vat\SettlementLib::readExcesses(($action === 'delete') ? \journal\OperationLib::getHashes($cOperation) : []);

		\journal\OperationLib::unlinkCashflow($data->e, $action);

		$excesses = \vat\SettlementLib::getNewExcesses($excessesBefore);

		// Ouvert depuis la page d'une écriture que le geste vient de supprimer : recharger l'URL courante rejouerait la
		// page d'une écriture qui n'existe plus. Le livre journal de son exercice est le lieu qui la contenait.
		if($action === 'delete' and POST('origin') === 'operation' and $cOperation->notEmpty()) {

			$url = \structure\StructureUi::urlFinancialYear($cOperation->first()['financialYear'], $data->eStructure).'/journal/livre-journal';

			// Une adresse ne porte pas le montant ni la facture : le message suit la navigation ajax
			if($excesses !== []) {

				$t = new AjaxTemplate();
				$t->ajaxRedirect($url, purgeLayers: TRUE);
				$t->js()->success('journal', 'Operation::deletedVatExcess', ['excesses' => $excesses]);

				throw new JsonAction($t->pushInstructions()->getOutput());

			}

			throw new RedirectAction($url.'?success=bank\\Cashflow::deallocated.delete');

		}

		// Ouvert depuis la file « À traiter » d'un cahier de caisse, dont le versement attend ce virement
		$eRegister = (POST('origin') === 'panel') ? \cash\RegisterLib::getById(POST('register', 'int')) : new \cash\Register();

		if($eRegister->notEmpty()) {

			$url = \structure\StructureUi::urlCash($eRegister, $data->eStructure).'&panel=todo';

			if($excesses !== []) {

				$t = new AjaxTemplate();
				$t->ajaxRedirect($url, purgeLayers: TRUE);
				$t->js()->success('journal', 'Operation::deletedVatExcess', ['excesses' => $excesses]);

				throw new JsonAction($t->pushInstructions()->getOutput());

			}

			throw new RedirectAction($url.'&success=bank\\Cashflow::deallocated.'.$action);

		}

		if($excesses !== []) {
			throw new ReloadAction('journal', 'Operation::deletedVatExcess', ['excesses' => $excesses]);
		}

		throw new ReloadAction('bank', 'Cashflow::deallocated.'.$action);

	}, addValidate: ['acceptDeallocate'])
	->read('cash', function($data) {

		$data->cRegister = \cash\RegisterLib::getForCashflow($data->e);
		$data->cCashMatch = \cash\SuggestionLib::getCashForCashflow($data->e);

		throw new ViewAction($data);

	}, addValidate: ['acceptCashCreate'])
	->write('doCash', function($data) {

		$cRegister = \cash\RegisterLib::getForCashflow($data->e);

		$register = POST('register', 'int');
		$amount = POST('amountIncludingVat', 'float');

		if($cRegister->offsetExists($register)) {

			$fw = new FailWatch();

				\cash\SuggestionLib::import($cRegister[$register], \cash\Cash::BANK_CASHFLOW, $data->e['id'], $amount);

			$fw->validate();

			\securing\LogLib::createByValues(
				\securing\LogSetting::EVENT_CASHFLOW_IMPORT_CASH,
				['register' => $cRegister[$register], 'cashflow' => $data->e]
			);

			throw new ReloadAction('bank', 'Cashflow::cashCreated');

		} else {
			throw new FailAction('bank\Cashflow::register.check');
		}

	}, addValidate: ['acceptCashCreate'])
	->write('doReconcileCash', function($data) {

		$eCash = \cash\CashLib::getById(POST('cash', 'int'))->validate('acceptReconcile');
		$eRegister = \cash\RegisterLib::getById($eCash['register']['id']);

		\cash\SuggestionLib::associateExisting($eCash, $data->e);

		\securing\LogLib::createByValues(
			\securing\LogSetting::EVENT_CASHFLOW_IMPORT_CASH,
			['register' => $eRegister, 'cashflow' => $data->e]
		);

		throw new ReloadAction('bank', 'Cashflow::cashCreated');

	}, addValidate: ['acceptCashCreate']);

new \payment\WalletPage(function($data) {

	\structure\StructureLib::load($data, accounting: TRUE);
	$data->eStructure->validate('hasAccounting', 'canManageAccounting');

})
	->getCreateElement(function($data) {

		$eCashflow = \bank\CashflowLib::getById(INPUT('cashflow'))->validate('acceptWalletCreate');

		$data->source = INPUT('source', match($eCashflow['type']) {
			\bank\Cashflow::DEBIT => [\payment\Wallet::OUT_PAYMENT],
			\bank\Cashflow::CREDIT => [\payment\Wallet::IN_PAYMENT]
		}, fn() => throw new NotExpectedAction());

		$eCustomer = new \selling\Customer();

		$eWallet = new \payment\Wallet([
			'structure' => $data->eStructure,
			'customer' => $eCustomer,
			'source' => $data->source,
			'cashflow' => $eCashflow,
			'amount' => abs($eCashflow['amount']),
		]);

		return $eWallet;

	})
	->create(function($data) {

		if($data->e->requirePayment()) {

			$cMethod = \payment\MethodLib::getForBank($data->e['structure']);
			$eCashflow = $data->e['cashflow'];

			$data->e['payment'] = new \payment\Payment([
				'customer' => $data->e['customer'],
				'status' => \payment\Payment::PAID,
				'paidAt' => $eCashflow['date'],
				'cashflow' => $eCashflow,
				'method' => $eCashflow['suggestedMethod'],
				'cMethod' => $cMethod
			]);

		}

		throw new ViewAction($data);

	}, page: 'wallet')
	// Journalisée ici plutôt que dans WalletLib : la cagnotte s'alimente aussi depuis la vente et le
	// règlement en ligne, gestes de commercialisation qui ne regardent aucun compte de la structure.
	->doCreate(function($data) {

		\securing\LogLib::createByValues(\securing\LogSetting::EVENT_CASHFLOW_WALLET, [
			'cashflow' => $data->e['cashflow'],
			'amount' => $data->e['amount'],
		]);

		throw new ReloadAction('bank', 'Cashflow::walletCreated');

	}, propertiesCreate: fn(\payment\Wallet $eWallet) => array_merge(['customer'], \payment\WalletLib::getPropertiesCreate()($eWallet)), page: 'doWallet');

?>
