<?php
namespace bank;

class CashflowLib extends CashflowCrud {

	const PAGE_SIZE = 200;

	// L'ordre du relevé : dans une même journée, la banque numérote ses lignes par apiOrder.
	const SORT = ['date' => SORT_DESC, 'bookingDate' => SORT_DESC, 'apiOrder' => SORT_ASC, 'fitid' => SORT_DESC];

	public static function getImportData(Cashflow $eCashflow): void {

		$eCashflow['import'] = \bank\Import::model()
			->select(\bank\Import::getSelection() + ['account' => \bank\BankAccount::getSelection()])
			->whereId($eCashflow['import']['id'])
			->get();

	}

	public static function getLast(BankAccount $eBankAccount): ?string {

		return Cashflow::model()
			->whereAccount($eBankAccount)
			->sort(['date' => SORT_DESC])
			->getValue('date');

	}
	public static function countSuggestionWaitingByImport(Import $eImport): int {

		return Cashflow::model()
			->whereIsSuggestionCalculated(FALSE)
			->whereImport($eImport)
			->count();

	}

	public static function getFirstDate(): ?string {

		return Cashflow::model()
			->whereStatus('!=', Cashflow::DELETED)
			->whereDate('!=', NULL)
			->sort(['date' => SORT_ASC])
			->getValue('date');

	}

	public static function getMonthsByAccount(BankAccount $eBankAccount): array {

		if($eBankAccount->empty()) {
			return [];
		}

		$month = new \Sql('DATE_FORMAT(date, "%Y-%m-01")', 'string');

		return Cashflow::model()
			->select(['month' => $month])
			->whereAccount($eBankAccount)
			->whereStatus('!=', Cashflow::DELETED)
			->whereDate('!=', NULL)
			->group($month)
			->sort(new \Sql('month DESC'))
			->getCollection()
			->getColumn('month');

	}

	public static function getSearch(array $filters, BankAccount $eBankAccount, \financialYear\FinancialYear $eFinancialYear, Import $eImport, ?string $date = NULL, ?string $fitid = NULL, float $margin = 0.0, string $sort = 'date-'): \Search {

		$search = new \Search([
			'date' => $date,
			'fitid' => $fitid,
			'memo' => $filters['memo'] ?? NULL,
			'annotation' => $filters['annotation'] ?? NULL,
			'annotated' => $filters['annotated'] ?? NULL,
			'status' => $filters['status'] ?? NULL,
			'from' => $filters['periodStart'] ?? NULL,
			'to' => $filters['periodEnd'] ?? NULL,
			'periodStart' => $filters['periodStart'] ?? NULL,
			'periodEnd' => $filters['periodEnd'] ?? NULL,
			'type' => $filters['type'] ?? NULL,
			'reconciliationStatus' => $filters['reconciliationStatus'] ?? NULL,
			'proof' => $filters['proof'] ?? NULL,
			'id' => $filters['id'] ?? NULL,
			'ids' => isset($filters['ids']) ? array_map(intval(...), explode(',', $filters['ids'])) : NULL,
			'import' => $eImport,
			'financialYear' => $eFinancialYear,
		], $sort);

		if(isset($filters['amount'])) {

			$amount = (float)$filters['amount'];

			$search->set('amountMin', $amount - $margin);
			$search->set('amount', $amount);

			if($margin) {
				$search->set('amountMax', $amount + $margin);
			} else {
				$search->set('amountMax', (int)$amount + 1);
			}
		}

		$search->set('bankAccount', $eBankAccount);

		return $search;

	}

	public static function applySearch(\Search $search): CashflowModel {

		if(($search->has('amountMin') and $search->has('amountMax'))) {
			Cashflow::model()
				->or(
					fn() => $this->where('amount BETWEEN '.(float)$search->get('amountMin').' AND '.(float)$search->get('amountMax'), if: ($search->has('amountMin') and $search->has('amountMax'))),
					fn() => $this->where('amount BETWEEN '.(-1 * $search->get('amountMax')).' AND '.(-1 * $search->get('amountMin')), if: ($search->has('amountMin') and $search->has('amountMax'))),
				);
		}

		if($search->get('financialYear') !== NULL and $search->get('financialYear')->notEmpty()) {
			Cashflow::model()
				->whereDate('>=', fn() => $search->get('financialYear')['startDate'], if: $search->get('financialYear')->notEmpty())
				->whereDate('<=', fn() => $search->get('financialYear')['endDate'], if: $search->get('financialYear')->notEmpty());
		}

		if(in_array($search->get('reconciliationStatus'), [Cashflow::TOTAL, Cashflow::PARTIAL])) {
			Cashflow::model()->whereReconciliationStatus($search->get('reconciliationStatus'));
		} else if($search->get('reconciliationStatus') === 'none') {
			Cashflow::model()->whereReconciliationStatus(NULL);
		}

		if($search->get('annotation')) {

			$mAnnotation = Annotation::model()
				->whereCashflow(new \Sql('m1.id'))
				->whereText('LIKE', '%'.$search->get('annotation').'%');

			Cashflow::model()->where($mAnnotation->existsSql());

		}

		if($search->get('proof') === 'todo') {
			\proof\CashflowLib::applyToJustify(Cashflow::model());
		} else if($search->get('proof') === 'done') {
			\proof\CashflowLib::applyJustified(Cashflow::model());
		} else if($search->get('proof') === 'missing') {
			\proof\CashflowLib::applyWithoutProof(Cashflow::model());
		}

		if($search->get('annotated') === 'yes') {
			Cashflow::model()->where(Annotation::model()->whereCashflow(new \Sql('m1.id'))->existsSql());
		} else if($search->get('annotated') === 'no') {
			Cashflow::model()->where('NOT '.Annotation::model()->whereCashflow(new \Sql('m1.id'))->existsSql());
		}

		return Cashflow::model()
			->whereId('=', $search->get('id'), if: $search->get('id'))
			->whereId('IN', $search->get('ids'), if: $search->get('ids'))
			->whereImport('=', $search->get('import'), if: $search->has('import') and $search->get('import')->notEmpty())
			->whereDate('LIKE', '%'.$search->get('date').'%', if: $search->get('date'))
			->whereDate('>=', $search->get('from'), if: $search->get('from'))
			->whereDate('<=', $search->get('to'), if: $search->get('to'))
			->whereFitid('LIKE', '%'.$search->get('fitid').'%', if: $search->get('fitid'))
			// Le nom aussi : il tient lieu de libellé quand la banque n'en donne pas (`Cashflow::getMemo()`)
			->or(
				fn() => $this->whereMemo('LIKE', '%'.$search->get('memo').'%'),
				fn() => $this->whereName('LIKE', '%'.$search->get('memo').'%'),
				if: $search->get('memo')
			)
			->whereCreatedAt('<=', $search->get('createdAt'), if: $search->get('createdAt'))
			->whereType($search->get('type'), if: $search->has('type') and $search->get('type'))
			->whereStatus('=', $search->get('status'), if: $search->get('status'))
			->whereStatus('!=', Cashflow::DELETED, if: empty($search->get('status')))
			->whereAccount('=', fn() => $search->get('bankAccount')['id'], if: $search->get('bankAccount') and $search->get('bankAccount')->exists())
		;

	}

	public static function getAll(\Search $search, ?int $page, bool $hasSort): array {

		$maxByPage = self::PAGE_SIZE;

		// Beaucoup d'opérations partagent une date ou un libellé : sans l'id pour les départager, MySQL les ordonne
		// autrement d'une page à l'autre, et une opération manque à toutes les pages quand une autre y figure deux fois
		self::applySearch($search)
			->select(Cashflow::getSelection())
			->option('count')
			->sort((($hasSort === TRUE) ? $search->buildSort() ?? [] : self::SORT) + ['id' => SORT_DESC]);

		if($page === NULL) {
			$cCashflow = Cashflow::model()->getCollection();
		} else {
			$cCashflow = Cashflow::model()->getCollection($page * $maxByPage, $maxByPage);
		}

		$nCashflow = Cashflow::model()->found();
		$nPage = ceil($nCashflow / $maxByPage);

		return [
			$cCashflow,
			$nCashflow,
			$nPage,
		];
	}

	/**
	 * Le montant de toutes les opérations d'une recherche, et non de la seule page.
	 */
	public static function getAmount(\Search $search): float {

		return (float)self::applySearch($search)->getValue(new \Sql('SUM(m1.amount)', 'float'));

	}

	public static function getGapsByPage(BankAccount $eBankAccount, \Search $search, ?int $page, int $nPage, \Collection $cCashflow): array {

		$gaps = ['before' => [], 'end' => []];

		$isFiltered = (
			$search->getSort() !== 'date-' or
			$search->notEmpty(['bankAccount'])
		);

		if($eBankAccount->empty() or $isFiltered) {
			return $gaps;
		}

		// Une page au-delà de la dernière (une adresse gardée, par exemple, après la suppression
		// d'opérations) n'affiche aucune opération : les trous restent sur la vraie dernière page
		if($page !== NULL and $page > 0 and $page >= $nPage) {
			return $gaps;
		}

		$isLastPage = ($page === NULL or $page >= $nPage - 1);
		$page ??= 0;

		$dateBefore = ($page > 0) ?
			self::applySearch($search)
				->select('date')
				->sort(['date' => SORT_DESC])
				->getCollection($page * self::PAGE_SIZE - 1, 1)
				->first()['date'] :
			NULL;

		foreach(array_reverse(ImportLib::getGapsByAccount($eBankAccount)) as $gap) {

			if($dateBefore !== NULL and $dateBefore <= $gap['to']) {
				continue;
			}

			$eCashflowAfter = $cCashflow->find(fn(Cashflow $eCashflow) => $eCashflow['date'] <= $gap['to'], limit: 1);

			if($eCashflowAfter->notEmpty()) {
				$gaps['before'][$eCashflowAfter['id']][] = $gap;
			} else if($isLastPage) {
				$gaps['end'][] = $gap;
			}

		}

		return $gaps;

	}

	/**
	 * Pose sur des opérations lues par une sélection réduite ce que lit une ligne de
	 * `CashflowUi::getChoice()` : ce qui y est rattaché, et le libellé découpé (`MemoLib::attach()`).
	 */
	public static function fillForChoice(\structure\Structure $eStructure, \Collection $cCashflow): void {

		if($cCashflow->empty()) {
			return;
		}

		$cCashflowFilled = Cashflow::model()
			->select([
				'id', 'remittance', 'transactionCode',
				'cOperationCashflow' => \journal\OperationCashflowLib::delegateByCashflow(),
				'cReconciliation' => ReconciliationLib::delegateByCashflow(),
			])
			->whereId('IN', $cCashflow->getIds())
			->getCollection(index: 'id');

		foreach($cCashflow as $eCashflow) {
			$eCashflow->merge($cCashflowFilled[$eCashflow['id']]->extracts(['remittance', 'transactionCode', 'cOperationCashflow', 'cReconciliation']));
		}

		MemoLib::attach($eStructure, $cCashflow);

	}

	/**
	 * Ce que la liste des opérations et la page d'une opération lisent sur chaque opération, en une requête par
	 * genre pour toute la collection : écart comptable, annotations, libellé découpé, factures électroniques à
	 * rapprocher, justificatifs, groupes d'écritures, lettrages, emprunt, suggestion de rapprochement, et ce
	 * qu'une opération doit remplir pour entrer dans une saisie groupée. L'exercice qui porte une date ne se
	 * cherche pas depuis une UI, d'où ces drapeaux posés ici. `$waiting` est la répartition des rapprochements
	 * à faire (`\preaccounting\ReconciliateLib::getWaitingIds()`).
	 *
	 * @return bool une opération de la collection porte une ligne de tiers lettrable
	 */
	public static function prepareList(\structure\Structure $eStructure, \Collection $cCashflow, array $waiting): bool {

		\journal\OperationLib::fillForAttach($eStructure['cFinancialYear']);
		\journal\OperationLib::fillFreeBankLine($cCashflow);
		self::attachAccountingGap($cCashflow);
		AnnotationLib::attach($cCashflow);
		MemoLib::attach($eStructure, $cCashflow);
		ReconciliationLib::attachInvoicingAccounted($cCashflow);
		\cash\SuggestionLib::attachStripePayout($cCashflow);

		if($eStructure->canProof()) {
			\proof\CashflowLib::fillCashflows($cCashflow);
		}

		// Le groupe d'écritures qu'un détachement emporte se compte hash par hash : une requête pour toute la
		// collection plutôt qu'une par opération
		$nOperationGroup = \journal\OperationLib::countGroupOperationsByCashflow($cCashflow);

		\journal\ThirdPartyBalanceLib::attachLetterings($cCashflow);

		// L'emprunt qu'une opération rapprochée paie, reconnu à l'échéance comme sur la fiche de l'emprunt : le compte
		// d'emprunt seul nommerait tous les emprunts qui le partagent. Les comptes se lisent sur les opérations : des
		// opérations désignées par leurs identifiants peuvent en mêler plusieurs, ou n'en avoir aucun.
		$loans = [];

		if(\loan\LoanSetting::acceptLinks($eStructure)) {

			$cBankAccount = new \Collection();

			foreach($cCashflow as $eCashflow) {
				if($eCashflow['account']->notEmpty()) {
					$cBankAccount[$eCashflow['account']['id']] = $eCashflow['account'];
				}
			}

			foreach($cBankAccount as $eBankAccount) {
				$loans += \loan\DueLib::getLoansByCashflow($eBankAccount);
			}

		}

		foreach($cCashflow as $eCashflow) {

			$eCashflow['nOperationGroup'] = $nOperationGroup[$eCashflow['id']] ?? 0;
			$eCashflow['eLoan'] = $loans[$eCashflow['id']] ?? new \loan\Loan();
			$eCashflow['reconciliateConfidence'] = $waiting['cashflow'][$eCashflow['id']] ?? NULL;

			$eCashflow['canAllocateGroup'] = (
				$eCashflow['account']->notEmpty() and
				$eCashflow['account']['accountNumber'] !== NULL and
				$eCashflow->acceptAllocateGroup() and
				$eStructure['cFinancialYear']->contains(fn(\financialYear\FinancialYear $eFinancialYear) => (
					$eFinancialYear->acceptAdd() and (
						\financialYear\FinancialYearLib::isDateInFinancialYear($eCashflow['date'], $eFinancialYear) or
						$eFinancialYear['accountingType'] === \financialYear\FinancialYear::ACCRUAL
					)
				))
			);

			// L'exercice de la date, que la liste affiche quel que soit l'exercice consulté : un lien vers un écran
			// de l'exercice part de lui. Sans exercice, `getFinancialYearForDate()` les relirait tous en base.
			$eCashflow['eFinancialYearDate'] = $eStructure['cFinancialYear']->empty() ?
				new \financialYear\FinancialYear() :
				\financialYear\FinancialYearLib::getFinancialYearForDate($eCashflow['date'], $eStructure['cFinancialYear']);

			// Clos ou ouvert, un exercice qui contient la date la couvre : seule une date hors de tous les
			// exercices en appelle un nouveau. Une structure sans exercice ne crée pas le sien d'ici.
			$eCashflow['isFinancialYearMissing'] = (
				$eStructure['cFinancialYear']->notEmpty() and
				$eCashflow['eFinancialYearDate']->empty()
			);

			$eCashflow['isFinancialYearCreatable'] = (
				$eCashflow['isFinancialYearMissing'] and
				\financialYear\FinancialYearLib::getMissingNearest($eCashflow['date'])['isCreatable']
			);

		}

		$eStructure['canCreateFinancialYear'] = (\financialYear\FinancialYearLib::getOpenFinancialYears()->count() < \financialYear\FinancialYearSetting::MAX_FINANCIAL_YEAR_OPEN);

		return $cCashflow->contains(fn(Cashflow $eCashflow) => $eCashflow['hasThirdPartyLine']);

	}

	/**
	 * Ce que lit la page d'une opération bancaire, en plus de ce que lit son rang de la liste (`prepareList()`) :
	 * l'import qui l'a apportée, les écritures de ses groupes ligne à ligne, son historique, et le document que
	 * la page des rapprochements lui donne (`$eCashflowWaiting`, `\preaccounting\ReconciliateLib::getWaitingCashflow()`),
	 * vide sans suggestion. L'indice seul, que lit la liste, ne lui sert pas.
	 */
	public static function prepareRead(\structure\Structure $eStructure, Cashflow $eCashflow, Cashflow $eCashflowWaiting): void {

		self::prepareList($eStructure, new \Collection([$eCashflow['id'] => $eCashflow]), \preaccounting\ReconciliateLib::WAITING_NONE);

		$eCashflow['eCashflowWaiting'] = $eCashflowWaiting;

		// L'historique compte les justificatifs rattachés : sans module des justificatifs, il n'y en a pas
		if($eStructure->canProof() === FALSE) {
			$eCashflow['cProofCashflow'] = new \Collection();
		}

		$eCashflow['import'] = ImportLib::getById($eCashflow['import']['id'], ['source', 'createdAt', 'processedAt', 'createdBy' => ['firstName', 'lastName']]);

		$hashes = array_values(array_unique(array_filter($eCashflow['cOperationCashflow']->getColumnCollection('operation')->getColumn('hash'))));
		$eCashflow['cOperationGroup'] = ($hashes === []) ? new \Collection() : \journal\OperationLib::getByHashes($hashes);

		$eCashflow['history'] = self::getHistory($eCashflow);

	}

	/**
	 * Les étapes de l'historique d'une opération bancaire, de la plus récente à la plus ancienne, datées par
	 * les objets qui lui sont reliés et non par un journal (décidé le 2026-11-30) : l'import qui l'a apportée,
	 * chaque rapprochement, chaque groupe d'écritures et chaque justificatif rattaché. La suppression n'écrit
	 * que le statut de l'opération (`deleteCashflow()`) : son étape n'a pas de date et passe en tête. Une écriture
	 * seulement rattachée existait avant son rattachement, et le lien n'est pas daté (`OperationCashflow`) : de même.
	 *
	 * @return list<array{type: string, date: ?string, user: \user\User, eReconciliation?: Reconciliation, hash?: string, eProofCashflow?: \proof\Cashflow}>
	 */
	public static function getHistory(Cashflow $eCashflow): array {

		$history = [];

		// L'instant que la page des imports donne à une synchronisation (`ImportUi::getImportRow()`), pour y retrouver le rang
		$history[] = ['type' => 'import', 'date' => $eCashflow['import']['processedAt'] ?? $eCashflow['import']['createdAt'], 'user' => $eCashflow['import']['createdBy']];

		foreach($eCashflow['cReconciliation'] as $eReconciliation) {
			$history[] = ['type' => 'reconciliation', 'date' => $eReconciliation['createdAt'], 'user' => new \user\User(), 'eReconciliation' => $eReconciliation];
		}

		$hashes = [];
		$links = [];

		foreach($eCashflow['cOperationGroup'] as $eOperation) {

			if(isset($hashes[$eOperation['hash']])) {
				continue;
			}

			$hashes[$eOperation['hash']] = TRUE;

			if($eOperation->isOnlyLinked()) {
				$links[] = ['type' => 'link', 'date' => NULL, 'user' => new \user\User(), 'hash' => $eOperation['hash']];
				continue;
			}

			$history[] = ['type' => 'operations', 'date' => $eOperation['createdAt'], 'user' => $eOperation['createdBy'], 'hash' => $eOperation['hash']];

		}

		foreach($eCashflow['cProofCashflow'] as $eProofCashflow) {
			$history[] = ['type' => 'proof', 'date' => $eProofCashflow['createdAt'], 'user' => new \user\User(), 'eProofCashflow' => $eProofCashflow];
		}

		usort($history, fn(array $row1, array $row2) => strcmp($row2['date'], $row1['date']));
		array_unshift($history, ...$links);

		if($eCashflow['status'] === Cashflow::DELETED) {
			array_unshift($history, ['type' => 'deleted', 'date' => NULL, 'user' => new \user\User()]);
		}

		return $history;

	}

	public static function attachAccountingGap(\Collection $cCashflow): void {

		\proof\CashflowLib::fillCommission($cCashflow);

		$cPayment = new \Collection();

		$ccElement = [
			\payment\Payment::INVOICE => new \Collection(),
			\payment\Payment::SALE => new \Collection(),
			\payment\Payment::INVOICING => new \Collection(),
		];

		foreach($cCashflow as $eCashflow) {

			$eCashflow['accountingGap'] = 0.0;

			if($eCashflow->acceptManageAccountingGapAutomatically() === FALSE) {
				continue;
			}

			$eReconciliation = $eCashflow['cReconciliation']->find(fn($e) => (
				$e['payment']->notEmpty() and
				array_key_exists($e['payment']['source'], $ccElement)
			), limit: 1, default: new Reconciliation());

			if($eReconciliation->empty()) {
				continue;
			}

			$ePayment = $eReconciliation['payment'];
			$ePayment['cashflow'] = $eCashflow;

			$eElement = $eReconciliation[$ePayment['source']];
			$ePayment->setElement($eElement);
			$ccElement[$ePayment['source']][$eElement['id']] = $eElement;

			$cPayment[] = $ePayment;

		}

		if($cPayment->empty()) {
			return;
		}

		$cccPaymentBySource = \payment\PaymentTransactionLib::getAllByElements($ccElement[\payment\Payment::INVOICE], $ccElement[\payment\Payment::SALE], $ccElement[\payment\Payment::INVOICING]);

		\preaccounting\FecPaymentLib::fillEntryDate($cPayment, \financialYear\FinancialYearLib::getAll());

		foreach($cPayment as $ePayment) {

			$eElement = $ePayment->getElement();
			$eElement['cPayment'] = $cccPaymentBySource[$ePayment['source']][$eElement['id']];

			$gap = $ePayment->getAccountingGap();

			// Une écriture importée peut être passée sans l'écart que le calcul du jour lui donnerait
			if($ePayment['accountingHash'] === NULL or self::isGapRecorded($ePayment['cashflow'], $gap)) {
				$ePayment['cashflow']['accountingGap'] = $gap;
			}

		}

	}

	/**
	 * L'écriture importée d'un règlement porte-t-elle son écart ? La banque y est alors écrite au montant de l'opération.
	 * Le livre des recettes n'a pas cette ligne, et l'écart s'y lit au compte où il l'écrit
	 * (`\account\AccountLib::getGapAccountNumber()`).
	 */
	private static function isGapRecorded(Cashflow $eCashflow, float $gap): bool {

		if($eCashflow->getRecordedAmount() === round($eCashflow['amount'], 2)) {
			return TRUE;
		}

		$class = ($gap > 0.0) ? \account\AccountSetting::CHARGES_OTHER_CLASS : \account\AccountSetting::PRODUCT_OTHER_CLASS;

		return $eCashflow['cOperationCashflow']->contains(fn($e) => (
			round($e['operation']['amount'], 2) === abs($gap) and
			\account\AccountLabelLib::isFromClass($e['operation']['accountLabel'], $class)
		));

	}

	/**
	 * Empreinte du libellé, sur laquelle se reconnaissent les mouvements qui se répètent (échéance
	 * mensuelle, cotisation, versement d'une plateforme). Même calcul que pour les tiers, pour que
	 * les deux apprentissages se fassent sur la même notion de « même libellé ».
	 *
	 * Elle est NULL sur les libellés purement bancaires (« Remise carte carte 0000001 000 ») :
	 * `ThirdPartyLib::EXCLUDED_WORDS` écarte « carte », « vir », « prelevement »… puisqu'ils
	 * n'identifient aucun tiers. Ce n'est pas une perte pour la déduction du moyen de paiement — ce
	 * sont exactement les libellés que les motifs de `MethodLib` savent lire. Chacun son terrain :
	 * l'empreinte sert là où le libellé ne nomme pas le moyen.
	 */
	public static function getFingerprint(Cashflow $eCashflow): ?string {

		$fingerprint = \thirdParty\ThirdPartyLib::fingerprint(
			trim(($eCashflow['memo'] ?? '').' '.($eCashflow['name'] ?? ''))
		);

		return ($fingerprint === '') ? NULL : $fingerprint;

	}

	/**
	 * Le compte de charge que ce mouvement appelle, appris de ceux qui lui ressemblent.
	 *
	 * Deux sources, dans cet ordre : l'empreinte du libellé, puis le tiers calculé. Chacune rend le
	 * compte majoritaire de ses écritures de charge déjà comptabilisées, à condition d'être assez
	 * fournie et assez nette, selon les seuils SUGGESTION_* de BankSetting.
	 *
	 * Ne regarde que la classe 6 : sans ce filtre, le compte de banque l'emporte, puisqu'il figure
	 * sur chaque mouvement (mesuré sur l'empreinte « norver tallende » : 51210000 à 94 devant
	 * 60614000 à 93).
	 *
	 * Rend le compte et son motif, ou deux valeurs nulles.
	 */
	public static function suggestChargeAccount(Cashflow $eCashflow): array {

		$silence = ['accountLabel' => NULL, 'reason' => NULL];

		if($eCashflow->empty()) {
			return $silence;
		}

		if($eCashflow['fingerprint'] !== NULL) {

			$accountLabel = self::getDominantChargeAccount(
				\journal\Operation::model()
					->join(\journal\OperationCashflow::model(), 'm1.id = m2.operation')
					->join(Cashflow::model(), 'm2.cashflow = m3.id')
					->where('m3.fingerprint', $eCashflow['fingerprint']),
				BankSetting::SUGGESTION_FINGERPRINT_MIN,
				BankSetting::SUGGESTION_FINGERPRINT_RATIO
			);

			if($accountLabel !== NULL) {

				// Le motif nomme ce qui a déclenché, pas ce qui serait le plus joli : c'est
				// l'empreinte du libellé qui a décidé ici, c'est donc elle qu'on montre.
				return ['accountLabel' => $accountLabel, 'reason' => $eCashflow['fingerprint']];

			}

		}

		$accountLabel = self::suggestChargeAccountByThirdParty($eCashflow['suggestedThirdParty']);

		if($accountLabel !== NULL) {
			return ['accountLabel' => $accountLabel, 'reason' => $eCashflow['suggestedThirdParty']['name']];
		}

		return $silence;

	}

	public static function suggestChargeAccountByThirdParty(\thirdParty\ThirdParty $eThirdParty): ?string {

		if($eThirdParty->empty()) {
			return NULL;
		}

		return self::suggestChargeAccountsByThirdParties([$eThirdParty['id']])[$eThirdParty['id']] ?? NULL;

	}

	/**
	 * Le compte habituel de chacun de ces tiers, en une requête pour une page qui en montre plusieurs : la règle
	 * est celle de `suggestChargeAccountByThirdParty()`, qui passe par ici. Un tiers sans compte assez net est absent.
	 *
	 * @return array<int, string> le compte, par id de tiers
	 */
	public static function suggestChargeAccountsByThirdParties(array $thirdParties): array {

		if($thirdParties === []) {
			return [];
		}

		$cOperationCounter = self::selectChargeCounters(\journal\Operation::model()->whereThirdParty('IN', array_values(array_unique($thirdParties))), ['thirdParty'])
			->group(['m1.thirdParty', 'm1.accountLabel'])
			->getCollection();

		$totals = [];

		foreach($cOperationCounter as $eOperationCounter) {
			$totals[$eOperationCounter['thirdParty']['id']][$eOperationCounter['accountLabel']] = $eOperationCounter['total'];
		}

		$accounts = [];

		foreach($totals as $thirdParty => $totalsByAccount) {

			$accountLabel = self::chooseDominantAccount($totalsByAccount, BankSetting::SUGGESTION_THIRD_PARTY_MIN, BankSetting::SUGGESTION_THIRD_PARTY_RATIO);

			if($accountLabel !== NULL) {
				$accounts[$thirdParty] = $accountLabel;
			}

		}

		return $accounts;

	}

	/**
	 * Le compte majoritaire d'un ensemble d'écritures de charge, s'il est assez net pour être suivi.
	 */
	private static function getDominantChargeAccount(\journal\OperationModel $mOperation, int $min, float $ratio): ?string {

		$cOperationCounter = self::selectChargeCounters($mOperation)
			->group('m1.accountLabel')
			->getCollection();

		$totals = [];

		foreach($cOperationCounter as $eOperationCounter) {
			$totals[$eOperationCounter['accountLabel']] = $eOperationCounter['total'];
		}

		return self::chooseDominantAccount($totals, $min, $ratio);

	}

	/** Le décompte des écritures de charge par compte, la TVA mise à part. */
	private static function selectChargeCounters(\journal\OperationModel $mOperation, array $properties = []): \journal\OperationModel {

		return $mOperation
			->select([...$properties, 'accountLabel', 'total' => new \Sql('COUNT(*)', 'int')])
			->where('m1.accountLabel', 'LIKE', \account\AccountSetting::CHARGE_ACCOUNT_CLASS.'%')
			->where('m1.accountLabel', 'NOT LIKE', \account\AccountSetting::VAT_CLASS.'%');

	}

	/**
	 * Le compte le plus employé, s'il l'est assez souvent et assez nettement.
	 *
	 * @param array<string, int> $totals le nombre d'écritures, par compte
	 */
	private static function chooseDominantAccount(array $totals, int $min, float $ratio): ?string {

		if($totals === []) {
			return NULL;
		}

		arsort($totals);

		$accountLabel = array_key_first($totals);
		$first = $totals[$accountLabel];

		if($first < $min or $first / array_sum($totals) < $ratio) {
			return NULL;
		}

		return (string)$accountLabel;

	}

	/**
	 * Les opérations déjà affectées dont l'affectation peut servir de point de départ à celle-ci, au
	 * plus BankSetting::SIMILAR_MAX. Chacune porte en `ePattern` la trame que ses écritures décrivent
	 * (PatternDraftLib), prête à être rejouée sur le montant de l'opération en cours.
	 *
	 * Le rang départage d'abord, la date ensuite : libellé identique aux chiffres près, même empreinte,
	 * même IBAN, même tiers détecté, puis empreinte voisine. La seconde opération n'est proposée que si
	 * ses comptes diffèrent de la première, sinon elle la répéterait.
	 */
	public static function getSimilar(Cashflow $eCashflow, \financialYear\FinancialYear $eFinancialYear, string $search = ''): \Collection {

		$cCashflowCandidate = self::getSimilarCandidates($eCashflow, $search);

		self::attachSimilarPatterns($cCashflowCandidate, $eFinancialYear);

		$cCashflowSimilar = new \Collection();
		$accounts = [];

		foreach($cCashflowCandidate as $eCashflowCandidate) {

			if($eCashflowCandidate['ePattern']->empty()) {
				continue;
			}

			$key = self::getSimilarAccounts($eCashflowCandidate['ePattern']);

			if(in_array($key, $accounts, TRUE)) {
				continue;
			}

			$accounts[] = $key;
			$cCashflowSimilar[$eCashflowCandidate['id']] = $eCashflowCandidate;

			if($cCashflowSimilar->count() === BankSetting::SIMILAR_MAX) {
				break;
			}

		}

		return $cCashflowSimilar;

	}

	/**
	 * L'opération similaire choisie dans le panneau, revérifiée : déjà affectée, dans le même sens, et
	 * dont les écritures décrivent toujours une trame applicable à l'exercice. Elle peut avoir été
	 * dissociée ou réaffectée depuis l'ouverture de la liste.
	 */
	public static function getSimilarById(Cashflow $eCashflow, int $id, \financialYear\FinancialYear $eFinancialYear): Cashflow {

		$cCashflowCandidate = Cashflow::model()
			->select(self::getSimilarSelection())
			->whereId($id)
			->whereId('!=', $eCashflow['id'])
			->whereStatus(Cashflow::ALLOCATED)
			->whereType($eCashflow['type'])
			->getCollection(index: 'id');

		if($cCashflowCandidate->empty()) {
			return new Cashflow();
		}

		self::attachSimilarPatterns($cCashflowCandidate, $eFinancialYear);

		$eCashflowSimilar = $cCashflowCandidate->first();

		if($eCashflowSimilar['ePattern']->empty()) {
			return new Cashflow();
		}

		return $eCashflowSimilar;

	}

	private static function getSimilarSelection(): array {
		return ['id', 'date', 'amount', 'memo', 'name', 'fingerprint', 'thirdPartyIban', 'suggestedThirdParty'];
	}

	/**
	 * Les opérations examinées, dans l'ordre où elles seraient proposées. Une structure compte au plus
	 * quelques milliers d'opérations bancaires (2 261 mesurées en dev le 17/10/2026) : le classement se
	 * fait en PHP, le rang par libellé voisin ne s'écrivant pas en SQL.
	 */
	private static function getSimilarCandidates(Cashflow $eCashflow, string $search): \Collection {

		$eCashflow->expects(['id', 'type', 'memo', 'name', 'fingerprint', 'thirdPartyIban', 'suggestedThirdParty']);

		$cCashflow = Cashflow::model()
			->select(self::getSimilarSelection())
			->whereStatus(Cashflow::ALLOCATED)
			->whereType($eCashflow['type'])
			->whereId('!=', $eCashflow['id'])
			->sort(['date' => SORT_DESC, 'id' => SORT_DESC])
			->getCollection(index: 'id');

		$label = self::getSimilarLabel($eCashflow->getMemo());
		$words = ($eCashflow['fingerprint'] === NULL) ? [] : explode(' ', $eCashflow['fingerprint']);
		$searchWords = array_filter(explode(' ', self::getSimilarSearch($search)), fn(string $searchWord) => $searchWord !== '');

		$ranks = [];
		$neighbours = [];

		foreach($cCashflow as $id => $eCashflowCandidate) {

			if($searchWords !== []) {

				$memo = self::getSimilarSearch($eCashflowCandidate->getMemo());

				foreach($searchWords as $searchWord) {
					if(str_contains($memo, $searchWord) === FALSE) {
						continue 2;
					}
				}

			}

			$neighbours[$id] = 0.0;

			if($label !== '' and self::getSimilarLabel($eCashflowCandidate->getMemo()) === $label) {
				$ranks[$id] = 1;
			} else if($eCashflow['fingerprint'] !== NULL and $eCashflowCandidate['fingerprint'] === $eCashflow['fingerprint']) {
				$ranks[$id] = 2;
			} else if($eCashflow['thirdPartyIban'] !== NULL and $eCashflowCandidate['thirdPartyIban'] === $eCashflow['thirdPartyIban']) {
				$ranks[$id] = 3;
			} else if($eCashflow['suggestedThirdParty']->notEmpty() and $eCashflowCandidate['suggestedThirdParty']->is($eCashflow['suggestedThirdParty'])) {
				$ranks[$id] = 4;
			} else if($words !== [] and $eCashflowCandidate['fingerprint'] !== NULL) {

				$neighbour = self::getSimilarNeighbour($words, explode(' ', $eCashflowCandidate['fingerprint']));

				if($neighbour >= BankSetting::SIMILAR_NEIGHBOUR) {
					$ranks[$id] = 5;
					$neighbours[$id] = $neighbour;
				}

			}

		}

		// La collection est triée de la plus récente à la plus ancienne : à rang égal, l'ordre des clés
		// la conserve, sauf entre voisines, où la plus proche passe devant
		$positions = array_flip(array_keys($ranks));

		uksort($ranks, fn(int $id1, int $id2) => [$ranks[$id1], -$neighbours[$id1], $positions[$id1]] <=> [$ranks[$id2], -$neighbours[$id2], $positions[$id2]]);

		$cCashflowCandidate = new \Collection();

		foreach(array_slice(array_keys($ranks), 0, BankSetting::SIMILAR_CANDIDATES) as $id) {
			$cCashflowCandidate[$id] = $cCashflow[$id];
		}

		return $cCashflowCandidate;

	}

	/**
	 * Le libellé débarrassé de ce qui change d'une opération à l'autre pour un même partenaire : dates,
	 * numéros de facture ou de carte, casse, accents et ponctuation.
	 */
	private static function getSimilarLabel(string $memo): string {

		$label = iconv('UTF-8', 'ASCII//TRANSLIT', mb_strtolower($memo, 'UTF-8'));

		return trim(preg_replace('/[^a-z]+/', ' ', $label));

	}

	/**
	 * Le libellé tel qu'on le tape pour le retrouver : casse, accents et ponctuation ignorés, mais les
	 * chiffres gardés, puisqu'une référence ou une date tapée doit pouvoir le désigner. La translittération
	 * d'ICU ne dépend pas de la locale du processus, quand `iconv()` rend « ? » pour un accent sous la locale C.
	 */
	private static function getSimilarSearch(string $memo): string {

		// Construit une fois : la recherche passe ici pour chaque opération de la structure
		static $transliterator = \Transliterator::create('Any-Latin; Latin-ASCII; Lower()');

		$label = $transliterator->transliterate($memo);

		return trim(preg_replace('/[^a-z0-9]+/', ' ', $label));

	}

	private static function getSimilarNeighbour(array $words, array $wordsCandidate): float {

		$union = count(array_unique(array_merge($words, $wordsCandidate)));

		return count(array_intersect(array_unique($words), array_unique($wordsCandidate))) / $union;

	}

	/**
	 * Pose sur chaque opération la trame que ses écritures décrivent, ou une trame vide quand elles ne
	 * se rejouent pas : immobilisation, ouverture, auto-liquidation, déséquilibre (PatternDraftLib), ou
	 * compte absent de l'exercice en cours. Deux requêtes pour toutes les opérations.
	 */
	private static function attachSimilarPatterns(\Collection $cCashflow, \financialYear\FinancialYear $eFinancialYear): void {

		foreach($cCashflow as $eCashflow) {
			$eCashflow['ePattern'] = new \journal\Pattern();
		}

		if($cCashflow->empty()) {
			return;
		}

		$cOperationCashflow = \journal\OperationCashflow::model()
			->select(['cashflow', 'operation' => ['hash']])
			->whereCashflow('IN', $cCashflow)
			->getCollection();

		// Les écritures d'une opération sont celles de ses groupes entiers : la ligne de banque que la
		// liaison désigne, et toutes celles qui partagent son hash, contrepartie comprise
		$hashesByCashflow = [];

		foreach($cOperationCashflow as $eOperationCashflow) {
			$hashesByCashflow[$eOperationCashflow['cashflow']['id']][$eOperationCashflow['operation']['hash']] = TRUE;
		}

		$hashes = array_merge(...array_map(array_keys(...), array_values($hashesByCashflow)));

		$cOperation = \journal\OperationLib::getByHashes($hashes);

		$cOperationByHash = [];

		foreach($cOperation as $eOperation) {
			$cOperationByHash[$eOperation['hash']] ??= new \Collection();
			$cOperationByHash[$eOperation['hash']][$eOperation['id']] = $eOperation;
		}

		foreach($hashesByCashflow as $id => $hashesCashflow) {

			$cOperationSimilar = new \Collection();

			foreach(array_keys($hashesCashflow) as $hash) {
				$cOperationSimilar->mergeCollection($cOperationByHash[$hash], reindex: FALSE);
			}

			$ePattern = \journal\PatternDraftLib::getDraft($cOperationSimilar, $refusal);

			if(
				$refusal !== NULL or
				\journal\PatternLib::hasMissingAccount($ePattern, $eFinancialYear) or
				($eFinancialYear->isAccrualEnabled() and self::isSupplierSettlement($ePattern))
			) {
				continue;
			}

			// La pièce comptable désigne le justificatif de l'opération d'origine, pas celui de celle-ci
			$ePattern['document'] = NULL;
			$ePattern['eJournalCode'] = $cOperationSimilar->first()['journalCode'];

			$cCashflow[$id]['ePattern'] = $ePattern;

		}

	}

	/**
	 * Le règlement d'une facture fournisseur ne se rejoue pas à l'engagement : il soldait une dette que sa
	 * facture avait inscrite, et repris sur une autre opération il débiterait le fournisseur sans facture en
	 * face. En trésorerie, il se rejoue comme toute pièce (décidé le 2026-11-09).
	 */
	private static function isSupplierSettlement(\journal\Pattern $ePattern): bool {

		if($ePattern['privateAccountLabel'] !== NULL) {
			return FALSE;
		}

		return $ePattern['cPatternLine']->find(fn(\journal\PatternLine $ePatternLine) => \account\AccountLabelLib::isFromClasses($ePatternLine['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES) === FALSE)->empty();

	}

	/**
	 * Ce qui distingue deux affectations : leurs comptes, hors trésorerie et hors comptes de TVA, que
	 * le brouillon a repliés sur les lignes de charge ou de produit.
	 */
	private static function getSimilarAccounts(\journal\Pattern $ePattern): string {

		$accounts = $ePattern['cPatternLine']->getColumn('accountLabel');

		if($ePattern['privateAccountLabel'] !== NULL) {
			$accounts[] = $ePattern['privateAccountLabel'];
		}

		sort($accounts);

		return implode(' ', $accounts);

	}

	/**
	 * Le moyen suggéré est modifiable à l'écran (édition rapide, `->quick()` de `cashflow.p.php`).
	 * Dès que quelqu'un y a touché, la déduction ne le remplace plus — d'où le marqueur posé ici,
	 * qui est le passage obligé de toute mise à jour venant du produit.
	 *
	 * `refreshSuggestedMethod()`, qui écrit au nom de la déduction et non de l'utilisateur, court-
	 * circuite volontairement cette méthode.
	 */
	public static function update(Cashflow $e, array $properties): void {

		if(in_array('suggestedMethod', $properties, TRUE)) {

			$e['isSuggestedMethodEdited'] = TRUE;
			$properties[] = 'isSuggestedMethodEdited';

		}

		if(in_array('proofStatus', $properties, TRUE)) {

			self::prepareProofReason($e);
			$properties = array_values(array_unique([...$properties, 'proofReason', 'proofReasonText']));

		}

		Cashflow::model()->beginTransaction();

			parent::update($e, $properties);

			if(in_array('proofStatus', $properties, TRUE) and $e['proofStatus'] === Cashflow::NOT_REQUIRED) {
				\proof\SuggestionLib::deleteByCashflow(new \Collection([$e]), \proof\Suggestion::PROPOSED);
			}

			if(in_array('proofStatus', $properties, TRUE)) {
				\proof\MatchLib::push(\structure\Structure::getConnected());
			}

		Cashflow::model()->commit();

	}

	private static function prepareProofReason(Cashflow $e): void {

		if($e['proofStatus'] !== Cashflow::MISSING) {
			$e['proofReason'] = NULL;
		}

		if($e['proofReason'] !== Cashflow::OTHER) {
			$e['proofReasonText'] = NULL;
		}

	}

	/**
	 * Rejoue la déduction sur les mouvements encore à rapprocher qui partagent l'empreinte ou le
	 * code opération de celui qu'on vient de comptabiliser ou de rapprocher.
	 *
	 * Sans ce rappel, `suggestedMethod` resterait ce qu'il était le jour de l'import : l'utilisateur
	 * qui comptabilise la première échéance d'une série en verrait onze autres rester vides, alors
	 * qu'il vient précisément d'apprendre au produit quoi en faire. Le périmètre est celui de ce que
	 * la comptabilisation a appris — cette empreinte, ce code — et rien d'autre.
	 */
	public static function refreshSuggestedMethod(Cashflow $eCashflow): void {

		$fingerprint = $eCashflow['fingerprint'] ?? NULL;
		$transactionCode = $eCashflow['transactionCode'] ?? NULL;
		$eBankAccount = $eCashflow['account'] ?? new BankAccount();

		$conditions = [];

		if($fingerprint !== NULL) {
			$conditions[] = fn() => $this->whereFingerprint($fingerprint);
		}

		if($transactionCode !== NULL and $eBankAccount->notEmpty()) {
			$conditions[] = fn() => $this->whereTransactionCode($transactionCode)->whereAccount($eBankAccount);
		}

		if($conditions === []) {
			return;
		}

		$cCashflow = Cashflow::model()
			->select(Cashflow::getSelection())
			->whereStatus(Cashflow::WAITING)
			->whereIsSuggestedMethodEdited(FALSE)
			->whereId('!=', $eCashflow['id'])
			->or(...$conditions)
			->getCollection();

		self::writeSuggestedMethod($cCashflow);

	}

	/**
	 * Rejoue la déduction sur les mouvements encore à rapprocher auxquels elle n'avait rien su dire.
	 *
	 * Ce que la déduction sait lire change avec le code, et `suggestedMethod` reste sinon ce qu'il
	 * était le jour de l'import : sans ce rattrapage, une lecture nouvelle ne profite qu'aux
	 * mouvements à venir. Le périmètre s'arrête aux trous — un moyen déjà posé, même par la
	 * déduction, n'est pas rediscuté, et un choix de l'utilisateur encore moins.
	 *
	 * Rend le nombre de mouvements qui ont gagné un moyen.
	 */
	public static function refreshSuggestedMethodWaiting(): int {

		$cCashflow = Cashflow::model()
			->select(Cashflow::getSelection())
			->whereStatus(Cashflow::WAITING)
			->whereIsSuggestedMethodEdited(FALSE)
			->whereSuggestedMethod(NULL)
			->getCollection();

		return self::writeSuggestedMethod($cCashflow);

	}

	/**
	 * Rejoue la déduction sur une collection et n'écrit que ce qu'elle change, sur le mouvement comme
	 * sur ses suggestions de rapprochement encore en attente.
	 */
	private static function writeSuggestedMethod(\Collection $cCashflow): int {

		if($cCashflow->empty()) {
			return 0;
		}

		$before = [];

		foreach($cCashflow as $e) {
			$before[$e['id']] = $e['suggestedMethod']->empty() ? NULL : $e['suggestedMethod']['id'];
		}

		\bank\MethodLib::suggestMethodCollection(
			$cCashflow,
			\payment\MethodLib::deferred(\structure\Structure::getConnected())
		);

		$written = 0;

		foreach($cCashflow as $e) {

			// Une déduction muette n'efface jamais une suggestion déjà posée : elle n'a rien appris,
			// elle n'a donc rien à retirer.
			if($e['suggestedMethod']->empty()) {
				continue;
			}

			if($e['suggestedMethod']['id'] === $before[$e['id']]) {
				continue;
			}

			// parent::update() et non self::update() : cette écriture est celle de la déduction, elle
			// ne doit pas se faire passer pour un choix de l'utilisateur.
			parent::update($e, ['suggestedMethod']);

			\preaccounting\SuggestionLib::updatePaymentMethodByCashflow($e, $before[$e['id']]);

			$written++;

		}

		return $written;

	}

	public static function insertMultiple(\Collection $cCashflow): array {

		if($cCashflow->notEmpty()) {

		$cCashflowAlreadyImported = Cashflow::model()
			->select(['id', 'fitid'])
			->whereFitid('IN', $cCashflow->getColumn('fitid'))
			->whereAccount($cCashflow->first()['account'])
			->getCollection(NULL, NULL, 'fitid');

		} else {
			$cCashflowAlreadyImported = new \Collection();
		}

		$cCashflowFiltered = $cCashflow->find(fn($e) => $cCashflowAlreadyImported->offsetExists($e['fitid']) === FALSE);

		// L'empreinte et le moyen suggéré se calculent ici plutôt que dans chaque parseur : ils ne
		// dépendent que du mouvement, et l'apprentissage a besoin de voir tout le lot d'un coup.
		foreach($cCashflowFiltered as $eCashflow) {
			$eCashflow['fingerprint'] = self::getFingerprint($eCashflow);
		}

		\bank\MethodLib::suggestMethodCollection(
			$cCashflowFiltered,
			\payment\MethodLib::deferred(\structure\Structure::getConnected())
		);

		Cashflow::model()->option('add-ignore')->insert($cCashflowFiltered);

		foreach($cCashflow as $eCashflow) {
			if($cCashflowAlreadyImported->offsetExists($eCashflow['fitid'])) {
				Cashflow::model()->update($cCashflowAlreadyImported[$eCashflow['fitid']], [
					'apiOrder' => $eCashflow['apiOrder'],
					'bookingDate' => $eCashflow['bookingDate'],
				]);
			}
		}

		$imported = $cCashflowFiltered->getColumn('fitid');

		return ['alreadyImported' => $cCashflowAlreadyImported->getColumn('fitid'), 'imported' => $imported];

	}

	public static function getEquivalentCandidates(BankAccount $eBankAccount, string $from, string $to): \Collection {

		return Cashflow::model()
			->select(['id', 'date', 'bookingDate', 'type', 'amount', 'import', 'fingerprint'])
			->whereAccount($eBankAccount)
			->whereStatus('!=', Cashflow::DELETED)
			// Une opération s'apparie sur sa date de valeur ou sur sa date d'opération (StatementReadLib::getEquivalents())
			->where('(m1.date BETWEEN '.Cashflow::model()->format($from).' AND '.Cashflow::model()->format($to).' OR m1.bookingDate BETWEEN '.Cashflow::model()->format($from).' AND '.Cashflow::model()->format($to).')')
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	/**
	 * Une opération liée porte un travail fait ailleurs (écriture, rapprochement, caisse) : supprimer ce
	 * qui la contient, un relevé (R-22) ou un compte (R-40), le déferait sans que personne le voie.
	 */
	public static function whereLinked(CashflowModel $mCashflow): CashflowModel {

		$links = [
			'm1.status = \''.Cashflow::ALLOCATED.'\'',
			Reconciliation::model()->whereCashflow(new \Sql('m1.id'))->existsSql(),
			\journal\OperationCashflow::model()->whereCashflow(new \Sql('m1.id'))->existsSql(),
			\cash\Cash::model()->whereCashflow(new \Sql('m1.id'))->whereStatus('!=', \cash\Cash::DELETED)->existsSql(),
			\cash\Transaction::model()->whereCashflow(new \Sql('m1.id'))->existsSql(),
		];

		return $mCashflow->where('('.implode(' OR ', $links).')');

	}

	public static function getByFitids(BankAccount $eBankAccount, array $fitids): \Collection {

		if($fitids === []) {
			return new \Collection();
		}

		return Cashflow::model()
			->select(Cashflow::getSelection())
			->whereAccount($eBankAccount)
			->whereFitid('IN', $fitids)
			->getCollection();

	}

	/**
	 * Les dates extrêmes des mouvements réellement importés, pour la création d'exercice qui suit
	 * un import. Sur les fitid rendus par insertMultiple() et non sur l'en-tête du relevé :
	 * l'en-tête OFX annonce une période, seuls les mouvements insérés font foi.
	 */
	public static function getImportedPeriod(\Collection $cCashflow, array $fitids): array {

		$fitidsImported = array_flip($fitids);
		$dates = [];

		foreach($cCashflow as $eCashflow) {

			if($eCashflow['date'] === NULL) {
				continue;
			}

			if(isset($fitidsImported[$eCashflow['fitid']])) {
				$dates[] = substr($eCashflow['date'], 0, 10);
			}
		}

		if($dates === []) {
			return [];
		}

		return ['from' => min($dates), 'to' => max($dates)];

	}


	/**
	 * $operationIdsCreated nomme les écritures que l'appelant vient de créer dans la transaction en cours
	 * (`doAllocateGroup`) : à l'engagement, elles seules reçoivent leur ligne de banque ici, comme celles d'une
	 * opération seule la reçoivent de `prepareOperations()`. Une écriture antérieure au geste n'y figure jamais.
	 *
	 * $isLink vaut pour le lien choisi à l'écran (`link()`), pas pour la reprise d'un FEC, dont les pièces sont numérotées
	 * dès l'import et prennent la date de l'opération bancaire.
	 */
	public static function attach(Cashflow $eCashflow, \Collection $cOperation, \thirdParty\ThirdParty $eThirdParty, bool $createBankOperation = TRUE, array $operationIdsCreated = [], bool $isLink = FALSE): void {

		// Une opération garde le lien de ses rapprochements importés quand son autre écriture est dissociée : elle ne prend
		// alors que son reste, et rien quand ses écritures le dépassent
		if(
			$eCashflow['status'] !== Cashflow::WAITING or
			(\journal\OperationLib::countByCashflow($eCashflow) > 0 and self::getReconciliationMissing($eCashflow['id']) * $eCashflow['amount'] <= 0.0)
		) {
			throw new \NotExpectedAction('Cashflow #'.$eCashflow['id'].' already attached');
		}

		// À l'engagement, une écriture qui existait avant le geste ne se rattache que sans contrepartie, à une pièce qui porte
		// déjà sa ligne de banque (`link()`, FecAttachLib). Il n'écrit aucune écriture, il lie l'opération bancaire à cette
		// ligne, lettrage du tiers compris. Une pièce d'import FEC en est une même quand sa ligne 512 est sur un autre
		// compte de la classe que celui de la banque : FecAttachLib l'a appariée à l'opération, au montant.
		$isLinkWithoutEntry = (
			$createBankOperation === FALSE and (
				\journal\OperationLib::carriesBankLine($eCashflow, $cOperation, self::getReconciliationMissing($eCashflow['id'])) or
				$cOperation->contains(fn(\journal\Operation $eOperation) => mb_substr($eOperation['hash'], -1) !== \journal\JournalSetting::HASH_LETTER_FEC_IMPORT) === FALSE
			)
		);

		if($isLinkWithoutEntry === FALSE and $cOperation->contains(fn(\journal\Operation $eOperation) => (
			$eOperation->acceptCashflowLinkEdit() === FALSE and
			in_array($eOperation['id'], $operationIdsCreated, TRUE) === FALSE
		))) {
			throw new \NotExpectedAction('Cashflow #'.$eCashflow['id'].' cannot be attached on an accrual financial year');
		}

		// La contrepartie de banque s'écrit dans l'exercice de l'écriture. Un lien sans contrepartie reste permis :
		// une reprise FEC lie les opérations bancaires d'un exercice que le cabinet a clos.
		if($createBankOperation and $cOperation->contains(fn(\journal\Operation $eOperation) => $eOperation['financialYear']->acceptAdd() === FALSE)) {
			throw new \NotExpectedAction('Cashflow #'.$eCashflow['id'].' cannot be attached on a closed financial year');
		}

		Cashflow::model()->beginTransaction();

		// Une écriture créée dans la transaction de l'appelant n'est connue que de lui
		if($operationIdsCreated === []) {
			\journal\OperationLib::lockUnchanged($cOperation, $eCashflow);
		}

		// Le statut lu plus haut vient d'avant la transaction : un autre geste a pu attribuer l'opération depuis
		if(self::lockWaiting(new \Collection([$eCashflow])) === FALSE) {
			throw new \NotExpectedAction('Cashflow #'.$eCashflow['id'].' already attached');
		}

		\journal\OperationLib::attachOperationsToCashflow($eCashflow, $cOperation, $eThirdParty, $createBankOperation, $isLink);

		$properties = ['status', 'updatedAt'];
		$eCashflow['status'] = Cashflow::ALLOCATED;
		$eCashflow['updatedAt'] = Cashflow::model()->now();

		Cashflow::model()
			->select($properties)
			->whereId($eCashflow['id'])
			->update($eCashflow->extracts(['status', 'updatedAt']));

		// Dans la transaction : ce que la comptabilisation vient d'apprendre ne vaut que si elle aboutit
		self::refreshSuggestedMethod($eCashflow);

		Cashflow::model()->commit();

		\securing\LogLib::createByValues(\securing\LogSetting::EVENT_CASHFLOW_ATTACH, ['cashflow' => $eCashflow, 'nOperation' => $cOperation->count()]);
	}

	/**
	 * À l'engagement, lie une opération bancaire à une pièce qui porte déjà sa ligne de banque : aucune écriture n'est
	 * créée ni supprimée, et le lettrage ne change pas. Aucun texte lu ne traite de ce lien au relevé ; le lettrage, lui,
	 * apparie deux écritures (BOI-CF-IOR-60-40-20), d'où la déduction qu'un lien ne le touche pas.
	 *
	 * L'exercice se verrouille en premier, comme la clôture, la numérotation et la reprise d'un FEC, puis l'opération,
	 * puis la pièce et ses liens : ce que la page a jugé avant la transaction se relit sous ces verrous. `$wrapper` est le
	 * champ du formulaire où s'affiche le refus.
	 */
	public static function link(Cashflow $eCashflow, \journal\Operation $eOperation, string $wrapper): void {

		$eOperation->expects(['hash', 'financialYear']);

		$fw = new \FailWatch();

		Cashflow::model()->beginTransaction();

			\financialYear\FinancialYear::model()
				->whereId($eOperation['financialYear'])
				->getForUpdate();

			if(self::lockWaiting(new \Collection([$eCashflow])) === FALSE) {
				throw new \NotExpectedAction('Cashflow #'.$eCashflow['id'].' already attached');
			}

			\financialYear\FinancialYearLib::deleteCache(\structure\Structure::getConnected());

			$cOperation = \journal\OperationLib::lockForLink($eCashflow, $eOperation['hash']);

			if($cOperation->empty()) {
				throw new \NotExpectedAction('Cashflow #'.$eCashflow['id'].' has no free bank line in entry '.$eOperation['hash']);
			}

			// Un rapprochement validé pendant l'attente laisse l'opération en attente, avec un reste plus petit que la ligne de
			// banque : `attach()` ne le juge pas sur une pièce reprise d'un FEC
			\journal\OperationLib::validateLink(self::getById($eCashflow['id']), $cOperation, $wrapper);

			try {
				$fw->validate();
			} catch(\FailAction $action) {
				// Rien n'est écrit : `commit()` ferme ce niveau, quand `rollBack()` déferait aussi la transaction d'un appelant
				Cashflow::model()->commit();
				throw $action;
			}

			// Le tiers de la pièce reste le sien : le lien n'en écrit aucun
			self::attach($eCashflow, $cOperation, new \thirdParty\ThirdParty(), createBankOperation: FALSE, isLink: TRUE);

		Cashflow::model()->commit();

	}

	/**
	 * Remet à rapprocher les opérations bancaires dont les écritures viennent d'être retirées, liens compris :
	 * statut en attente, puis propositions recalculées par `OperationLib::recalculateSuggestions()`, qui laisse en
	 * l'état une opération rapprochée d'une pièce, comme la suppression d'un groupe (`OperationLib::deleteGroup()`).
	 *
	 * Une opération que ses autres écritures enregistrent en entier reste affectée : en attente, elle se saisirait une
	 * seconde fois.
	 */
	public static function release(\Collection $cCashflow): void {

		$coveredIds = \preaccounting\CashflowEntryLib::getCoveredIds($cCashflow);
		$cCashflow = $cCashflow->find(fn(Cashflow $eCashflow) => in_array($eCashflow['id'], $coveredIds, TRUE) === FALSE);

		if($cCashflow->empty()) {
			return;
		}

		Cashflow::model()
			->whereId('IN', $cCashflow)
			->update(['status' => Cashflow::WAITING]);

		\journal\OperationLib::recalculateSuggestions($cCashflow);

	}

	/**
	 * L'exercice où s'écrit l'opération bancaire : l'exercice ouvert qui contient sa date, quel que soit
	 * celui que la page affiche, et l'exercice affiché quand aucun exercice ouvert ne la contient. Une
	 * écriture appartient à l'exercice de sa date (`OperationLib::prepareOperations()`), et le formulaire
	 * borne ses dates à l'exercice qu'il reçoit : ouvert sur un autre, il refuse la date de paiement,
	 * qui est celle du mouvement, et ne se valide jamais.
	 */
	public static function getFinancialYear(Cashflow $eCashflow, \financialYear\FinancialYear $eFinancialYearViewed, \Collection $cFinancialYear): \financialYear\FinancialYear {

		$eFinancialYearDate = \financialYear\FinancialYearLib::getFinancialYearForDate($eCashflow['date'], $cFinancialYear);

		return ($eFinancialYearDate->notEmpty() and $eFinancialYearDate->acceptAdd()) ? $eFinancialYearDate : $eFinancialYearViewed;

	}

	/* Les opérations bancaires d'une saisie groupée, la plus ancienne en tête : c'est elle qui donne au
	 * formulaire sa date, son libellé et son sens. L'opération d'où part la saisie en fait toujours
	 * partie, et une sélection vide la laisse seule : les deux chemins n'en font alors plus qu'un.
	 *
	 */
	public static function getForAllocateGroup(array $group, Cashflow $eCashflow): \Collection {

		$ids = array_diff(self::parseGroup($group, $eCashflow), [$eCashflow['id']]);

		if($ids === []) {
			return new \Collection([$eCashflow['id'] => $eCashflow]);
		}

		$select = Cashflow::getSelection();
		$select['import'] = Import::getSelection() + ['account' => BankAccount::getSelection()];

		// Même compte et même sens que l'opération de départ : la contrepartie de banque se déduit du
		// compte, et le total affiché à l'utilisateur ne se lit que si tout va dans la même direction.
		$cCashflow = Cashflow::model()
			->select($select)
			->whereId('IN', $ids)
			->whereAccount($eCashflow['account'])
			->whereType($eCashflow['type'])
			->getCollection(NULL, NULL, 'id')
			->find(fn(Cashflow $e) => $e->acceptAllocateGroup());

		$cCashflow[$eCashflow['id']] = $eCashflow;

		return $cCashflow->sort(['date' => SORT_ASC]);

	}

	/* Les identifiants demandés dans une sélection groupée, celui d'où part la saisie compris. Les
	 * comparer à ce que getForAllocateGroup() retient dit combien d'opérations ont été écartées, et
	 * c'est ce nombre que le panneau annonce.
	 */
	public static function parseGroup(array $group, Cashflow $eCashflow): array {

		$ids = array_filter(array_map(intval(...), $group));
		$ids[] = $eCashflow['id'];

		return array_values(array_unique($ids));

	}

	/**
	 * Les opérations attendent encore leurs écritures, relues sous verrou dans la transaction qui va les
	 * écrire : `acceptAllocate()` les juge avant elle, et le panneau, un groupe ou la fiche d'un justificatif
	 * qui se croisent écriraient deux fois la même opération.
	 */
	public static function lockWaiting(\Collection $cCashflow): bool {

		return Cashflow::model()
			->whereId('IN', $cCashflow)
			->whereStatus(Cashflow::WAITING)
			->option('for-update')
			->count() === $cCashflow->count();

	}

	/** Le refus de `Cashflow::getAllocateRefusal()`, dit avant `acceptAllocate()`, qui répondrait par une erreur sans phrase. */
	public static function validateAllocate(Cashflow $e): void {

		$refusal = $e->getAllocateRefusal();

		if($refusal !== NULL) {
			throw new \FailAction('bank\Cashflow::allocate.'.$refusal);
		}

	}

	/** Le refus de rattacher, dit avant `Cashflow::acceptAttach()` : une opération que ses écritures dépassent n'a plus de reste à prendre. */
	public static function validateAttach(Cashflow $e): void {

		self::validateAllocate($e);

		if($e->acceptAttach() === FALSE) {
			throw new \FailAction('bank\Cashflow::allocate.reconciliated');
		}

	}

	/**
	 * Écrit l'attribution d'une opération bancaire, depuis son panneau ou depuis le rapprochement d'un justificatif au
	 * livre des recettes (`\proof\WritingLib::getAtOnce()`) : `$input` porte les écritures au format de
	 * `\journal\OperationLib::prepareOperations()`, `$grid` la grille telle que postée, que lisent le verrou des
	 * fournisseurs, le traitement sans justificatif et la bascule de TVA d'une immobilisation. `$eFinancialYear` est
	 * l'exercice où l'opération s'écrit (`getFinancialYear()`), `$withoutProof` dit qu'elle attend un traitement sans
	 * justificatif.
	 *
	 * Un refus annule la transaction et lève aussitôt : sous la transaction d'un appelant, elle défait aussi ce qu'il
	 * a écrit avant (`rollBack()`, framework/core/Module.php), et rien ne doit plus s'écrire hors transaction. Les
	 * doutes que l'écran doit montrer avec ce refus se lisent ensuite sur `$e['writingAlerts']` (`WritingAlertLib::check()`).
	 */
	public static function allocate(\structure\Structure $eStructure, Cashflow $e, \financialYear\FinancialYear $eFinancialYear, array $input, bool $withoutProof, array $grid): \Collection {

		$fw = new \FailWatch();

		$e['writingAlerts'] = [];

		\journal\Operation::model()->beginTransaction();

		// Le premier verrou de la transaction, avant toute lecture qui en figerait l'instantané
		self::lockSupplierDebt($eFinancialYear, $grid);

		// prepareOperations() lève depuis son propre FailWatch : la transaction ne lui survit pas
		try {
			$cOperation = \journal\OperationLib::prepareOperations($eStructure, $input, eCashflow: $e, manualFrom: \journal\CashReceiptsBookLib::FROM_BANK);
		} catch(\FailAction $action) {
			\journal\Operation::model()->rollBack();
			throw $action;
		}

		if($cOperation->empty() === TRUE) {
			\Fail::log('Cashflow::allocate.noOperation');
		} else if($withoutProof and ($grid['missingTreatment'] ?? NULL) === \proof\WithoutProofLib::CHARGE) {
			\journal\OperationLib::markWithoutProof($cOperation->first()['hash']);
		}

		self::checkSupplierDebt($eFinancialYear, $cOperation);

		if($fw->ok()) {
			$e['writingAlerts'] = WritingAlertLib::check($eFinancialYear, new \Collection([$e['id'] => $e]), $cOperation, abs($e['amount']), WritingAlertLib::getChosen($grid));
		}

		if($fw->ok()) {
			\asset\AssetLib::writeVatFlip($cOperation, $e, $grid);
			\vat\SettlementLib::writeFlip($cOperation->first()['hash']);
		}

		\financialYear\HasVatLib::checkOperations($eStructure, $cOperation);

		$fw->validate(onKo: fn() => \journal\Operation::model()->rollBack());

		\preaccounting\SuggestionLib::deleteBy($e, new \selling\Invoice());

		\journal\Operation::model()->commit();

		return $cOperation;

	}

	/**
	 * Les fournisseurs des lignes 401 ou 404 postées, verrouillés avant toute lecture de la transaction qui
	 * les écrit. Deux attributions du même fournisseur se suivent alors, et la dette que lit
	 * checkSupplierDebt() voit le règlement de l'autre : l'instantané de la transaction se prend à sa
	 * première lecture simple, après ce verrou. Une seule requête, dans l'ordre des ids, pour que deux
	 * attributions à plusieurs fournisseurs ne s'attendent pas l'une l'autre. Rien à verrouiller hors de
	 * l'engagement, où checkSupplierDebt() ne juge rien.
	 *
	 * Le fournisseur d'une ligne de charge ou d'immobilisation aussi : la saisie d'une facture depuis sa fiche le
	 * verrouille (`\proof\WritingLib::lockProof()`), et `WritingAlertLib::check()` voit alors la facture
	 * enregistrée pendant que la grille se postait.
	 */
	public static function lockSupplierDebt(\financialYear\FinancialYear $eFinancialYear, array $input): void {

		if($eFinancialYear->isAccrualEnabled() === FALSE) {
			return;
		}

		$accountLabels = var_filter($input['accountLabel'] ?? [], 'array');
		$accountNumbers = var_filter($input['accountNumber'] ?? [], 'array');
		$thirdParties = [];

		// Le compte d'une ligne se lit d'abord dans son libellé, que la grille pose quand un sous-compte est choisi
		foreach(var_filter($input['thirdParty'] ?? [], 'array') as $index => $thirdParty) {

			$account = (string)($accountLabels[$index] ?? '') ?: (string)($accountNumbers[$index] ?? '');

			if((int)$thirdParty > 0 and \account\AccountLabelLib::isFromClasses($account, [...\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES, (string)\account\AccountSetting::CHARGE_ACCOUNT_CLASS, (string)\account\AccountSetting::ASSET_GENERAL_CLASS])) {
				$thirdParties[] = (int)$thirdParty;
			}

		}

		if($thirdParties === []) {
			return;
		}

		\thirdParty\ThirdParty::model()
			->select('id')
			->whereId('IN', array_values(array_unique($thirdParties)))
			->sort('id')
			->option('for-update')
			->getCollection();

	}

	/**
	 * Une opération bancaire règle au 401 ou au 404 une dette qu'une facture ou un à-nouveau a inscrite : ce
	 * que la saisie débite à un fournisseur, net de ce qu'elle lui crédite, doit être couvert par ce qui lui
	 * reste dû. Sans dette en face, le débit laisserait le fournisseur débiteur et la charge jamais passée.
	 *
	 * À l'engagement seulement. En trésorerie, le 401 reste ouvert depuis l'opération bancaire, et un
	 * fournisseur débiteur ressort au grand livre et, en comptabilité complète, à la clôture
	 * (`abnormalBalance`) (décidé le 2026-11-09).
	 *
	 * Rien ne se juge tant que l'exercice précédent, tenu en trésorerie, reste ouvert : c'est sa clôture qui
	 * inscrira au 401 les dettes de son dernier jour (`ClosingAccrualLib::getCandidates()`). Ce que la dette
	 * du fournisseur ne couvre pas, les à-nouveaux sans tiers du compte collectif le couvrent ensuite, une
	 * fois pour tout le groupe (décidé le 2026-11-09).
	 */
	public static function checkSupplierDebt(\financialYear\FinancialYear $eFinancialYear, \Collection $cOperation): void {

		if($eFinancialYear->isAccrualEnabled() === FALSE or $cOperation->empty()) {
			return;
		}

		$eFinancialYearPrevious = \financialYear\FinancialYearLib::getPreviousFinancialYear($eFinancialYear);

		if($eFinancialYearPrevious->notEmpty() and $eFinancialYearPrevious->isClosed() === FALSE and $eFinancialYearPrevious->isAccrualEnabled() === FALSE) {
			return;
		}

		$suppliers = [];

		foreach($cOperation as $eOperation) {

			if(\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES) === FALSE) {
				continue;
			}

			$key = $eOperation['thirdParty']->empty() ? 0 : $eOperation['thirdParty']['id'];

			$suppliers[$key] ??= [
				'eThirdParty' => $eOperation['thirdParty'],
				'accountLabels' => [],
				'debit' => 0.0,
			];

			$suppliers[$key]['accountLabels'][$eOperation['accountLabel']] = $eOperation['accountLabel'];
			$suppliers[$key]['debit'] += match($eOperation['type']) {
				\journal\Operation::DEBIT => $eOperation['amount'],
				\journal\Operation::CREDIT => -$eOperation['amount'],
			};

		}

		$hash = $cOperation->first()['hash'];
		$missing = 0.0;
		$uncovered = [];

		foreach($suppliers as $key => $supplier) {

			$debit = round($supplier['debit'], 2);

			if($debit <= 0.0) {
				continue;
			}

			$eThirdParty = $supplier['eThirdParty']->empty() ? new \thirdParty\ThirdParty() : \thirdParty\ThirdPartyLib::getById($supplier['eThirdParty']['id'], ['id', 'name', 'supplierAccountNumber']);

			$balance = \journal\ThirdPartyBalanceLib::getSupplierBalance($eThirdParty, array_values($supplier['accountLabels']), $hash);

			if($balance < $debit) {
				$missing += $debit - max($balance, 0.0);
				$uncovered[$key] = [$eThirdParty, round($balance, 2), $debit];
			}

		}

		// Pas de verrou sur le collectif : pris après l'insertion, il fait s'attendre deux règlements concurrents, et la
		// course laisse au pire un fournisseur débiteur, que la clôture remonte (abnormalBalance)
		if($missing > 0.0 and round($missing, 2) > \journal\ThirdPartyBalanceLib::getSupplierCollectiveBalance($hash)) {

			// Le message ne chiffre l'écart que d'un fournisseur nommé : une ligne sans tiers ou plusieurs fournisseurs
			// à découvert n'ont pas un solde unique à montrer
			$arguments = (count($uncovered) === 1 and array_key_first($uncovered) !== 0) ? array_first($uncovered) : [];

			\Fail::log('Cashflow::allocate.supplierDebt', $arguments);

		}

	}

	// Ce que le groupe attend d'écritures : ce qui reste à rapprocher sur chacune de ses opérations.
	public static function getGroupAmount(\Collection $cCashflow): float {

		return round($cCashflow->sum(fn(Cashflow $eCashflow) => $eCashflow->getReconciliationMissing()), 2);

	}

	/**
	 * La grille d'une saisie groupée, partagée en une écriture par opération bancaire quand leurs dates diffèrent : une
	 * écriture n'a qu'une date (LPF, art. A47 A-1), et chaque règlement prend celle de son relevé. De même date, le
	 * groupe reste une seule écriture, qui se rattache à toutes ses opérations.
	 *
	 * Chaque montant et chaque TVA se partage au prorata de ce qui reste à rapprocher sur les opérations. Le prorata se
	 * cumule : une écriture reçoit l'arrondi de la part cumulée jusqu'à elle, moins ce que les précédentes ont reçu.
	 * L'écart d'une écriture se pose sur sa plus grande ligne, pour qu'elle s'équilibre sur sa ligne de banque, et la
	 * dernière reçoit le reste de chaque ligne, pour que les écritures redonnent la grille au centime. Une part reste
	 * entre zéro et ce qui reste de sa ligne, même quand la ligne a déjà reçu l'écart d'une écriture précédente : ce
	 * qu'elle ne peut pas prendre passe à la ligne suivante par ordre de taille, puis aux TVA.
	 *
	 * @return array<int, array{cCashflow: \Collection, input: array}> Dans l'ordre du groupe
	 */
	public static function splitGroupInput(\Collection $cCashflow, array $input): array {

		if(count(array_unique($cCashflow->getColumn('date'))) === 1) {
			return [['cCashflow' => $cCashflow, 'input' => $input]];
		}

		$amounts = array_map(floatval(...), var_filter($input['amount'] ?? [], 'array'));
		$vatValues = array_map(floatval(...), var_filter($input['vatValue'] ?? [], 'array'));
		$types = var_filter($input['type'] ?? [], 'array');

		$sign = fn(int|string $index) => ($types[$index] ?? NULL) === \journal\Operation::CREDIT ? -1.0 : 1.0;
		$signed = fn(array $amounts, array $vatValues) => array_sum(array_map(fn($index) => $sign($index) * ($amounts[$index] + ($vatValues[$index] ?? 0.0)), array_keys($amounts)));

		$total = self::getGroupAmount($cCashflow);
		$grid = round($signed($amounts, $vatValues), 2);

		$bound = fn(float $value, float $left) => round(max(min(0.0, $left), min(max(0.0, $left), $value)), 2);

		$left = ['amount' => $amounts, 'vatValue' => $vatValues];
		$parts = [];
		$last = $cCashflow->count() - 1;

		$cumulated = 0.0;
		$gridGiven = 0.0;
		$position = -1;

		foreach($cCashflow as $eCashflow) {

			$position++;

			$part = $input;
			$part['date'] = array_fill_keys(array_keys($amounts), $eCashflow['date']);
			$part['paymentDate'] = array_fill_keys(array_keys($amounts), $eCashflow['date']);

			if($position === $last) {

				$part['amount'] = array_map(fn($value) => round($value, 2), $left['amount']);
				$part['vatValue'] = array_map(fn($value) => round($value, 2), $left['vatValue']);

			} else {

				$cumulated += $eCashflow->getReconciliationMissing();
				$ratio = $cumulated / $total;

				// Ce que les écritures précédentes ont reçu d'une ligne : sa valeur, moins ce qu'il en reste
				foreach(['amount' => $amounts, 'vatValue' => $vatValues] as $field => $values) {

					$part[$field] = [];

					foreach($values as $index => $value) {
						$part[$field][$index] = $bound(round($value * $ratio, 2) - ($value - $left[$field][$index]), $left[$field][$index]);
					}

				}

				$target = round(round($grid * $ratio, 2) - $gridGiven, 2);
				$gridGiven = round($gridGiven + $target, 2);

				$gap = round($target - $signed($part['amount'], $part['vatValue']), 2);

				if($gap !== 0.0) {

					foreach(['amount', 'vatValue'] as $field) {

						$sizes = array_map(abs(...), $part[$field]);
						arsort($sizes);

						foreach(array_keys($sizes) as $index) {

							$value = $bound($part[$field][$index] + $sign($index) * $gap, $left[$field][$index]);
							$gap = round($gap - $sign($index) * ($value - $part[$field][$index]), 2);
							$part[$field][$index] = $value;

						}

					}

				}

				foreach(['amount', 'vatValue'] as $field) {
					foreach($part[$field] as $index => $value) {
						$left[$field][$index] -= $value;
					}
				}

			}

			$parts[] = ['cCashflow' => new \Collection([$eCashflow['id'] => $eCashflow]), 'input' => self::removeEmptyShares($part, $amounts, $vatValues)];

		}

		return $parts;

	}

	/**
	 * Une ligne dont l'écriture ne reçoit rien, ni montant ni TVA, n'y est pas écrite : une ligne de 0,01 € partagée sur
	 * deux opérations n'appartient qu'à l'une. Une ligne saisie à zéro reste, comme dans une écriture qui ne se partage
	 * pas. Les autres lignes gardent leur rang, que `prepareOperations()` parcourt tel quel : il nomme leurs erreurs, et
	 * le panneau les pose sous la ligne saisie. `group` est la seule liste postée qui ne suit pas les lignes.
	 */
	private static function removeEmptyShares(array $part, array $amounts, array $vatValues): array {

		$removed = array_filter(
			array_keys($part['amount']),
			fn($index) => (
				$part['amount'][$index] === 0.0 and
				($part['vatValue'][$index] ?? 0.0) === 0.0 and
				round($amounts[$index] + ($vatValues[$index] ?? 0.0), 2) !== 0.0
			)
		);

		foreach($part as $field => $values) {

			if(is_array($values) and $field !== 'group') {
				$part[$field] = array_diff_key($values, array_flip($removed));
			}

		}

		return $part;

	}

	/**
	 * Partagée, une ligne qui désigne une immobilisation porterait son lien sur deux écritures. Seul le règlement d'une
	 * cession au 462 se partage, chaque écriture réglant sa part de la créance (`AssetLib::writeVatFlip()`).
	 */
	public static function checkAssetSplit(\Collection $cCashflow, array $input): void {

		if(count(array_unique($cCashflow->getColumn('date'))) === 1) {
			return;
		}

		$accountLabels = var_filter($input['accountLabel'] ?? [], 'array');

		foreach(var_filter($input['asset'] ?? [], 'array') as $index => $asset) {

			if(
				$asset !== NULL and $asset !== '' and
				\account\AccountLabelLib::isFromClass((string)($accountLabels[$index] ?? ''), \account\AccountSetting::RECEIVABLES_ON_ASSET_DISPOSAL_CLASS) === FALSE
			) {
				Cashflow::fail('allocateGroup.assetSplit', wrapper: 'asset['.$index.']');
			}

		}

	}

	/* Rattache un même groupe d'écritures à plusieurs opérations bancaires, l'une après l'autre : chacune
	 * reçoit sa propre contrepartie de banque, du montant qui lui reste.
	 * Les écritures sont relues à chaque tour, sans quoi la contrepartie posée au tour précédent serait
	 * rattachée à son tour à l'opération suivante.
	 * $areCreated : l'appelant vient de créer ces écritures dans la transaction en cours (`attach()`).
	 */
	public static function attachOperations(\Collection $cCashflow, array $operationIds, \thirdParty\ThirdParty $eThirdParty, bool $areCreated = FALSE): void {

		\journal\Operation::model()->beginTransaction();

		foreach($cCashflow as $eCashflow) {
			self::attach($eCashflow, \journal\OperationLib::getOperationsForAttach($operationIds), $eThirdParty, operationIdsCreated: $areCreated ? $operationIds : []);
		}

		\journal\Operation::model()->commit();

	}

	public static function deleteCasfhlow(Cashflow $eCashflow): void {

		$eCashflow->expects(['id']);

		Cashflow::model()->beginTransaction();

			// Les conditions peuvent n'écrire aucune ligne, et update() rend le nombre de lignes affectées : c'est lui
			// qui dit si l'opération a bien quitté le rapprochement. Une opération rapprochée garde son règlement payé,
			// et le rapprochement posé entre la page et cette ligne se relit ici, dans la même requête
			$deleted = Cashflow::model()
				->whereStatus(Cashflow::WAITING)
				->whereId($eCashflow['id'])
				->where('NOT '.new ReconciliationModel()->whereCashflow(new \Sql('m1.id'))->existsSql())
				->update(['status' => Cashflow::DELETED]);

			\preaccounting\Suggestion::model()->whereCashflow($eCashflow)->delete();

			if($deleted > 0) {
				\securing\LogLib::createByValues(\securing\LogSetting::EVENT_CASHFLOW_DELETE, $eCashflow);
				\proof\CashflowLib::deleteByCashflow(new \Collection([$eCashflow]));
			}

		Cashflow::model()->commit();
	}

	/**
	 * Les opérations bancaires de l'exercice par compte bancaire, et parmi elles celles qui attendent
	 * encore leur écriture, encaissements et paiements à part.
	 *
	 * Un compte sans opération en attente reste dans la liste : la clôture le confronte quand même à
	 * son relevé, même si son 512 est soldé. Le sens se lit sur le signe du montant et non sur le
	 * type, qui connaît une troisième valeur, OTHER, que la banque n'oriente pas.
	 *
	 * Chaque compte porte aussi son 512 à huit chiffres, `accountLabel`, NULL quand il n'a pas de
	 * numéro : le compte bancaire n'en garde que la racine saisie, et c'est sous la forme de la
	 * balance qu'il se rapproche.
	 */
	public static function getWaitingByAccount(\financialYear\FinancialYear $eFinancialYear): \Collection {

		$waiting = 'm1.status = "'.Cashflow::WAITING.'"';

		$cCashflow = self::applySearch(new \Search(['financialYear' => $eFinancialYear]))
			->select([
				'account' => ['accountNumber', 'description', 'status'],
				'nWaiting' => new \Sql('SUM('.$waiting.')', 'int'),
				'nCredit' => new \Sql('SUM('.$waiting.' AND m1.amount >= 0)', 'int'),
				'credit' => new \Sql('SUM(IF('.$waiting.' AND m1.amount >= 0, m1.amount, 0))', 'float'),
				'nDebit' => new \Sql('SUM('.$waiting.' AND m1.amount < 0)', 'int'),
				'debit' => new \Sql('-SUM(IF('.$waiting.' AND m1.amount < 0, m1.amount, 0))', 'float'),
			])
			->group('account')
			->sort(['account' => SORT_ASC])
			->getCollection();

		foreach($cCashflow as $eCashflow) {
			$eCashflow['accountLabel'] = ($eCashflow['account']->empty() or $eCashflow['account']['accountNumber'] === NULL)
				? NULL
				: \account\AccountLabelLib::pad($eCashflow['account']['accountNumber']);
		}

		// Les opérations sans compte bancaire après les comptes : MySQL range NULL en tête, alors que
		// cette ligne est le reste de ce que les comptes n'ont pas pris.
		return $cCashflow->sort(fn(\bank\Cashflow $eCashflow1, \bank\Cashflow $eCashflow2) => $eCashflow1['account']->empty() <=> $eCashflow2['account']->empty());

	}

	/**
	 * Les rapprochements d'une vente ou d'une facture posés sur les opérations de l'exercice sans écriture. Ni la saisie
	 * d'une écriture ni la suppression ne sont proposées à ces opérations (`Cashflow::acceptAllocate()`, `acceptDelete()`).
	 * La sélection est celle que lit `Reconciliation::acceptDelete()`. Un rapprochement de caisse n'en est pas : ses
	 * écritures viennent de l'import du cahier.
	 */
	public static function getWaitingReconciled(\financialYear\FinancialYear $eFinancialYear): \Collection {

		return Reconciliation::model()
			->select([
				'id', 'source', 'cashflow', 'accountingHash',
				'payment' => ['closed'],
				'invoice' => ['invoicing' => ['pdpStatus']],
				'invoicing' => ['pdpStatus'],
			])
			->join(Cashflow::model(), 'm1.cashflow = m2.id')
			->where('m1.source', 'IN', [Reconciliation::SALE, Reconciliation::INVOICE, Reconciliation::INVOICING])
			->where('m2.status', '=', Cashflow::WAITING)
			->where('m2.date', '>=', $eFinancialYear['startDate'])
			->where('m2.date', '<=', $eFinancialYear['endDate'])
			->getCollection();

	}

	/* Opérations bancaires auxquelles rattacher une écriture : celles qui sont encore en attente et à qui il
	 * reste un montant à rattacher, sur l'exercice de l'écriture.
	 * Sans mots-clés, rien n'est proposé.
	 * Les opérations déjà cochées sont toujours renvoyées, même si elles sortent de la recherche, pour que
	 * la sélection en cours survive à un changement de mots-clés.
	 */
	public static function getForAttachQuery(string $query, \financialYear\FinancialYear $eFinancialYear, array $selectedIds = []): \Collection {

		if($eFinancialYear->empty()) {
			return new \Collection();
		}

		$match = self::buildMemoMatch($query);

		if($match === NULL) {

			$cCashflow = new \Collection();

		} else {

			$cCashflow = self::getAttachableModel()
				->select(Cashflow::getSelection())
				->where($match)
				->whereDate('>=', $eFinancialYear['startDate'])
				->whereDate('<=', $eFinancialYear['endDate'])
				// L'identifiant départage, parce que la liste est coupée : trier par la seule date
				// laisse MySQL choisir lesquelles des opérations d'un même jour franchissent
				// MAX_FOR_ATTACH, et deux recherches identiques n'en proposent alors pas la même.
				// Mesuré sur vingt-deux opérations libres du 02/09/2026 pour vingt places.
				->sort(['date' => SORT_DESC, 'id' => SORT_DESC])
				->getCollection(0, BankSetting::MAX_FOR_ATTACH, 'id');

		}

		$selectedIds = array_diff(array_filter($selectedIds), $cCashflow->getIds());

		if($selectedIds !== []) {

			$cCashflowSelected = self::getAttachableModel()
				->select(Cashflow::getSelection())
				->whereId('IN', $selectedIds)
				->getCollection(NULL, NULL, 'id');

			$cCashflow->mergeCollection($cCashflowSelected, reindex: FALSE);

		}

		return $cCashflow
			->find(fn(Cashflow $eCashflow) => $eCashflow->acceptAttach())
			->sort(['date' => SORT_DESC, 'id' => SORT_DESC]);

	}

	/**
	 * À l'engagement, les opérations bancaires en attente qui répondent à une ligne de banque libre de la pièce, sans mot
	 * à chercher : le compte, le montant, le sens et l'exercice les désignent (`OperationLib::getFreeBankLines()`). Une
	 * opération rapprochée en partie se juge sur ce qui lui reste.
	 */
	public static function getForLink(\Collection $cOperationGroup): \Collection {

		$cOperationBank = $cOperationGroup->find(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::BANK_ACCOUNT_CLASS));

		if($cOperationBank->empty()) {
			return new \Collection();
		}

		$accountLabels = $cOperationBank->getColumn('accountLabel');

		$cBankAccount = BankAccount::model()
			->select(['id', 'accountNumber'])
			->whereAccountNumber('!=', NULL)
			->getCollection()
			->find(fn(BankAccount $eBankAccount) => in_array(\account\AccountLabelLib::pad($eBankAccount['accountNumber']), $accountLabels, TRUE));

		if($cBankAccount->empty()) {
			return new \Collection();
		}

		$amounts = [];

		foreach($cOperationBank as $eOperation) {
			$amounts[] = $eOperation->getSignedAmount();
		}

		$eFinancialYear = $cOperationGroup->first()['financialYear'];

		$cCashflow = self::getAttachableModel()
			->select(Cashflow::getSelection())
			->whereAccount('IN', $cBankAccount)
			->whereDate('>=', $eFinancialYear['startDate'])
			->or(
				fn() => $this->whereAmount('IN', $amounts),
				fn() => $this->whereReconciliationStatus(Cashflow::PARTIAL),
			)
			->sort(['date' => SORT_DESC, 'id' => SORT_DESC])
			->getCollection(NULL, NULL, 'id');

		$freeBankLines = \journal\OperationLib::getFreeBankLines($cCashflow, [$cOperationGroup->first()['hash']]);

		return $cCashflow->find(fn(Cashflow $eCashflow) => array_key_exists($eCashflow['id'], $freeBankLines));

	}

	/**
	 * Les opérations bancaires que l'envoi accepte encore, comme les juge `Cashflow::acceptAttach()` : rapprochée en
	 * entier, une opération reste en attente, mais plus rien ne lui reste à rattacher. Le reste d'une opération que des
	 * écritures enregistrent en partie se calcule : l'appelant le lit sur chacune.
	 */
	private static function getAttachableModel(): CashflowModel {

		return new CashflowModel()
			->whereStatus(Cashflow::WAITING)
			->or(
				fn() => $this->whereReconciliationStatus(NULL),
				fn() => $this->whereReconciliationStatus(Cashflow::PARTIAL),
			);

	}

	private static function buildMemoMatch(string $query): ?string {

		$query = trim(preg_replace('/[+\-><\(\)~*\"@%]+/', ' ', $query));

		$words = array_filter(preg_split('/\s+/', $query));

		if($words === []) {
			return NULL;
		}

		$keywords = [];

		foreach($words as $word) {
			$keywords[] = '*'.$word.'*';
		}

		return 'MATCH(m1.memo, m1.name) AGAINST ('.Cashflow::model()->format(implode(' ', $keywords)).' IN BOOLEAN MODE) > 0';

	}

	public static function associateCash(Cashflow $e, \cash\Cash $eCash) {

		ReconciliationLib::createForCash($e, $eCash);

	}

	/**
	 * Une ligne de caisse déjà en comptabilité quand on la rapproche : ses écritures sont celles de
	 * l'opération bancaire, qui passe attribuée, comme si le rapprochement avait précédé l'import
	 * (`preaccounting\ImportLib::importCash()`). Sinon l'opération resterait sans écriture, et aucun geste
	 * ne lui en donnerait plus, sa ligne de caisse étant rapprochée.
	 */
	public static function attachAccountedCash(Cashflow $eCashflow, \cash\Cash $eCash): void {

		$eCash->expects(['accountingHash']);

		$cOperation = \journal\Operation::model()
			->select('id')
			->whereHash($eCash['accountingHash'])
			->getCollection();

		Cashflow::model()->beginTransaction();

			// L'appelant a lu le statut avant la transaction : un autre geste a pu attribuer l'opération depuis
			if(self::lockWaiting(new \Collection([$eCashflow])) === FALSE) {
				Cashflow::model()->commit();
				throw new \NotExpectedAction('Cashflow #'.$eCashflow['id'].' already attached');
			}

			foreach($cOperation as $eOperation) {

				\journal\OperationCashflowLib::create(new \journal\OperationCashflow([
					'operation' => $eOperation,
					'cashflow' => $eCashflow,
					'hash' => $eCash['accountingHash'],
				]));

			}

			$eCashflow['status'] = Cashflow::ALLOCATED;
			$eCashflow['updatedAt'] = Cashflow::model()->now();

			Cashflow::model()
				->select(['status', 'updatedAt'])
				->update($eCashflow);

		Cashflow::model()->commit();

	}

	public static function restoreCashStatus(int $id): void {

		Cashflow::model()
			->whereId($id)
			->whereCashStatus(Cashflow::IGNORED)
			->update([
				'cashStatus' => Cashflow::WAITING
			]);

	}

	public static function associateWallet(Cashflow $e, \payment\Wallet $eWallet) {

		ReconciliationLib::createForWallet($e, $eWallet);

	}

	public static function getReconciliationMissing(int $id, ?string $hashRewritten = NULL): float {

		// Car utilisé dans SuggestionLib::getWaiting en callback => Ne pas pourrir le modèle utilisé là bas.
		$eCashflow = new CashflowModel()
			->select(Cashflow::getSelection())
			->whereId($id)
			->get();

		return $eCashflow->getReconciliationMissing($hashRewritten);

	}

}
?>
