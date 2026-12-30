<?php
namespace preaccounting;

/**
 * Les ventes importées que la structure avait peut-être déjà enregistrées : l'écriture de l'import et la sienne, saisie
 * dans Ouvretaferme ou reprise d'un fichier FEC, comptent alors deux fois le même produit.
 *
 * Rien ne le prouve dans les écritures : cette lecture rapproche des montants, des pièces, des clients et des opérations
 * bancaires, et la structure décide. Elle n'écrit rien.
 */
Class SaleEnteredLib {

	/** Supprimer l'écriture saisie : elle n'a pas de TVA. */
	const GESTURE_DELETE = 'delete';

	/** La structure seule sait si la TVA de l'écriture saisie est déclarée, et le geste en dépend. */
	const GESTURE_ASK = 'ask';

	/** Garder l'écriture saisie, dont la TVA est déclarée, et annuler celle de l'import par une écriture. */
	const GESTURE_KEEP = 'keep';

	/** Garder l'écriture saisie, qui ne se supprime plus et dont la TVA n'est dans aucune déclaration, et annuler celle de l'import. */
	const GESTURE_KEEP_FROZEN = 'keepFrozen';

	/** L'import n'a pas le paiement, que l'écriture saisie a : ignorer ce règlement, garder la saisie et annuler l'import sans toucher à la TVA déclarée. */
	const GESTURE_KEEP_PAYMENT = 'keepPayment';

	/** L'import n'a pas encore le paiement, déjà rapproché : supprimer l'écriture saisie, puis importer le paiement. */
	const GESTURE_DELETE_PAYMENT = 'deletePayment';

	/** Ce qui empêche les gestes ci-dessus d'être justes : la vente est alors montrée sans geste. */
	const CASE_BANKED_TWICE = 'bankedTwice'; // Le même encaissement a été relevé deux fois
	const CASE_MEANS = 'means'; // L'une des deux écritures dit la banque et l'autre la caisse
	const CASE_IMPORT_UNPAID = 'importUnpaid'; // L'encaissement n'est que dans l'écriture saisie
	const CASE_SETTLED_APART = 'settledApart'; // Le paiement de l'écriture saisie a sa propre écriture
	const CASE_FEC = 'fec'; // L'écriture vient d'un fichier FEC : ce qui en a déjà été déclaré n'est pas connu
	const CASE_LOST = 'lost'; // La vente saisie a été passée en perte
	const CASE_AMOUNT = 'amount'; // L'une des deux écritures enregistre plus que cette vente
	const CASE_VAT_AMOUNT = 'vatAmount'; // Au même total, la TVA des deux écritures est différente
	const CASE_VAT_MONTH = 'vatMonth'; // La TVA de l'import est collectée un autre mois que celui de la vente, avec le paiement
	const CASE_FROZEN = 'frozen'; // L'écriture saisie ne peut plus être supprimée
	const CASE_OTHER_YEAR = 'otherYear'; // À l'engagement, l'écriture saisie est le produit de son exercice
	const CASE_CLOSED = 'closed'; // L'exercice de l'écriture importée est clos
	const CASE_LINES = 'lines'; // L'une des deux écritures a d'autres lignes que la vente et son encaissement
	const CASE_VAT_PENDING = 'vatPending'; // La TVA de l'import attend l'encaissement, une écriture saisie la passerait en TVA collectée ; ou celle de la saisie, que la déclaration ne prendrait jamais
	const CASE_NOT_COUNTED = 'notCounted'; // L'import est rattaché à une déclaration qui ne l'a pas compté, et aucune autre ne le prendra
	const CASE_RECTIFICATION = 'rectification'; // La TVA en trop ne sera pas reprise par la prochaine déclaration

	/** Ce que les deux écritures ont de pareil, en plus du montant. */
	const REASON_BANK = 'bank';
	const REASON_NUMBER_CUSTOMER = 'numberCustomer';
	const REASON_NUMBER = 'number';
	const REASON_CUSTOMER = 'customer';
	const REASON_DAY = 'day';
	const REASON_GROUPED = 'grouped'; // Une seule écriture saisie pour plusieurs règlements de ce jour
	const REASON_PAYMENT = 'payment'; // Le jour est celui d'un paiement que l'import n'a pas

	/** Les écritures que la structure a saisies ou reprises d'un fichier FEC */
	const HASH_LETTERS_ENTERED = [
		\journal\JournalSetting::HASH_LETTER_WRITE,
		\journal\JournalSetting::HASH_LETTER_CASHFLOW,
		\journal\JournalSetting::HASH_LETTER_ATTACH,
		\journal\JournalSetting::HASH_LETTER_FEC_IMPORT,
	];

	/** La TVA d'une vente, celle qui attend encore le paiement comprise */
	const VAT_CLASSES = [\account\AccountSetting::VAT_SELL_CLASS_PREFIX, \account\AccountSetting::VAT_SELL_PENDING_CLASS];

	/** En face d'une vente : le client, la banque, la caisse, ou la personne qui a gardé l'argent */
	const DEBIT_CLASSES = [
		\account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS,
		\account\AccountSetting::BANK_ACCOUNT_CLASS,
		\account\AccountSetting::CASH_ACCOUNT_CLASS,
		\account\AccountSetting::OWNER_S_ACCOUNT_CLASS,
		\account\AccountSetting::ASSOCIATE_ACCOUNT_CLASS,
	];

	/** Au-delà d'un an, un même client et un même montant sont deux ventes */
	const DAYS_MAX = 366;

	/** Reconnue par son seul client, une écriture plus ancienne que la livraison et le paiement de ce nombre de jours est une autre vente */
	const DAYS_AHEAD_MAX = 60;

	/** Une vente dont l'import n'a que cette part du hors taxe est payée en plusieurs fois, ou un acompte */
	const SHARE_MIN = 0.95;

	/** Ce qu'une écriture groupée peut réunir de règlements, et ceux d'un même jour parmi lesquels les chercher : au-delà, une somme juste ne prouve plus rien */
	const GROUPED_MAX = 4;
	const GROUPED_CANDIDATES_MAX = 15;

	/**
	 * Les ventes importées qu'une écriture saisie de l'exercice ou du précédent a peut-être déjà enregistrées, dès que l'une
	 * des deux écritures est de l'exercice.
	 *
	 * Le point des sommes encore dues d'un exercice précédent montre déjà certaines de ces ventes : une écriture de
	 * $hashesDue est laissée à ce point, sauf quand la structure l'a vérifié avant que l'import n'arrive, puisque l'import ne
	 * le rouvre pas.
	 *
	 * @param string[] $hashesDue Les écritures que montre le point des sommes encore dues
	 * @param ?string $dueCheckedAt Quand la structure a vérifié ce point
	 * @return array<int, array{eDocument: \Element, eCustomer: \Element, amount: float, reason: string, gesture: ?string, case: ?string, eOperationEntered: \journal\Operation, eOperationImported: \journal\Operation, isUnpaid: bool, isImportPaid: bool, isDeclared: bool, isDeclaredTwice: bool, ePayment: \payment\Payment, reversal: list<array>}>
	 */
	public static function getImported(\structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYear, array $hashesDue = [], ?string $dueCheckedAt = NULL): array {

		$cFinancialYear = new \Collection([$eFinancialYear['id'] => $eFinancialYear]);
		$eFinancialYearPrevious = \financialYear\FinancialYearLib::getPreviousFinancialYear($eFinancialYear);

		if($eFinancialYearPrevious->notEmpty()) {
			$cFinancialYear[$eFinancialYearPrevious['id']] = $eFinancialYearPrevious;
		}

		['entered' => $entered, 'reversals' => $reversals] = self::getEntered($cFinancialYear);

		if($entered === []) {
			return [];
		}

		$documents = self::getDocuments($eStructure, $entered) + self::getPartialPayments($eStructure, $entered);
		$documents = self::fillPaymentsPending($eStructure, self::fillImports($eStructure, $documents, $cFinancialYear));

		$matches = [];
		$hashesReversed = [];

		if(array_any($documents, fn(array $document) => $document['imports'] !== [])) {

			$candidates = array_filter($entered, fn(array $group) => array_any($documents, fn(array $document) => self::isAmount($document, $group)));
			$candidates = self::fillCashflows(self::withoutLinked($eStructure, $candidates));

			[$candidates, $hashesReversed, $reversals] = self::cancel($candidates, $reversals, $documents, self::match($documents, $candidates));

			$matches = self::match($documents, $candidates);

		}

		$matches = [...$matches, ...self::getGrouped($eStructure, $entered, $reversals, $matches, $cFinancialYear)];
		$sales = [];

		foreach($matches as $match) {

			['document' => $document, 'entered' => $group] = $match;

			if(
				$document['imports'] === [] or
				array_intersect_key($document['imports'], $hashesReversed) !== [] or
				self::isPart($document) or
				array_any([$group, ...$document['imports']], fn(array $e) => $e['eFinancialYear']->is($eFinancialYear)) === FALSE
			) {
				continue;
			}

			$createdAt = max(array_map(fn(array $import) => $import['cOperation']->first()['createdAt'], $document['imports']));

			if(in_array($group['hash'], $hashesDue, TRUE) and ($dueCheckedAt === NULL or $createdAt <= $dueCheckedAt)) {
				continue;
			}

			$sales[] = $match;

		}

		return self::fillGestures($eStructure, $sales, $cFinancialYear);

	}

	/**
	 * Les écritures de vente saisies ou reprises, sans les à-nouveaux ni celles que l'ouverture suivante a extournées, et les
	 * écritures de sens contraire qui en annulent une, saisie ou importée.
	 */
	private static function getEntered(\Collection $cFinancialYear): array {

		$cOperation = \journal\Operation::model()
			->select(['id', 'hash', 'accountLabel', 'date', 'type', 'amount', 'description', 'document', 'lettering', 'journalCode' => ['isReversable'], 'financialYear', 'thirdParty'])
			->whereFinancialYear('IN', $cFinancialYear)
			->whereIsOpening(FALSE)
			->where('RIGHT(hash, 1) IN ("'.implode('", "', [...self::HASH_LETTERS_ENTERED, \journal\JournalSetting::HASH_LETTER_RETAINED]).'")')
			->or(
				fn() => $this->whereAccountLabel('LIKE', \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS.'%'),
				fn() => $this->whereAccountLabel('LIKE', \account\AccountSetting::VAT_SELL_CLASS_PREFIX.'%'),
				fn() => $this->whereAccountLabel('LIKE', \account\AccountSetting::VAT_SELL_PENDING_CLASS.'%'),
				fn() => $this->whereAccountLabel('LIKE', '41%'),
			)
			->sort(['date' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

		$isRetained = fn(\journal\Operation $eOperation): bool => str_ends_with($eOperation['hash'], \journal\JournalSetting::HASH_LETTER_RETAINED);
		$cOperationEntered = $cOperation->find(fn(\journal\Operation $eOperation) => $isRetained($eOperation) === FALSE);

		$groups = array_diff_key(
			self::getGroups($cOperationEntered, $cFinancialYear),
			self::getHashesReversedByOpening($cOperationEntered, $cOperation->find($isRetained), $cFinancialYear)
		);

		return [
			'entered' => array_filter($groups, fn(array $group) => $group['amountExcludingVat'] > 0.0),
			'reversals' => array_filter($groups, fn(array $group) => $group['amountExcludingVat'] < 0.0),
		];

	}

	/** Les lignes d'écritures, réunies par écriture. */
	private static function getGroups(\Collection $cOperation, \Collection $cFinancialYear): array {

		$groups = [];

		foreach($cOperation as $eOperation) {

			$hash = $eOperation['hash'];
			$amount = ($eOperation['type'] === \journal\Operation::CREDIT) ? $eOperation['amount'] : -1 * $eOperation['amount'];

			$groups[$hash] ??= [
				'hash' => $hash,
				'date' => $eOperation['date'],
				'eFinancialYear' => $cFinancialYear[$eOperation['financialYear']['id']],
				'amounts' => [],
				'amountExcludingVat' => 0.0,
				'vat' => 0.0,
				'eThirdParty' => new \thirdParty\ThirdParty(),
				'numbers' => [],
				'cashflows' => [],
				'cOperation' => new \Collection(),
			];

			$groups[$hash]['cOperation'][] = $eOperation;

			if($groups[$hash]['eThirdParty']->empty()) {
				$groups[$hash]['eThirdParty'] = $eOperation['thirdParty'];
			}

			$groups[$hash]['numbers'] = array_unique([...$groups[$hash]['numbers'], ...self::getNumbers($eOperation['document'])]);

			if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS)) {
				$groups[$hash]['amounts'][] = $amount;
				$groups[$hash]['amountExcludingVat'] = round($groups[$hash]['amountExcludingVat'] + $amount, 2);
			} else if(\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], self::VAT_CLASSES)) {
				$groups[$hash]['vat'] = round($groups[$hash]['vat'] + $amount, 2);
			}

		}

		return $groups;

	}

	/** Le numéro d'une pièce sans sa ponctuation, que la structure recopie rarement à l'identique ; aucun quand il n'a pas de chiffre. */
	private static function getNumbers(?string $document): array {

		$number = mb_strtoupper(preg_replace('/[^\p{L}\d]/u', '', $document ?? ''));

		return (preg_match('/\d/', $number) === 1) ? [$number] : [];

	}

	/**
	 * Les écritures dont l'ouverture de l'exercice suivant a extourné chaque produit, en clés. L'extourne ne garde pas le lien
	 * vers son écriture : elle en a le compte, le montant, le client et le début du libellé, coupé quand il
	 * est trop long (`OpeningReversalLib::getDescription()`).
	 */
	private static function getHashesReversedByOpening(\Collection $cOperation, \Collection $cOperationReversal, \Collection $cFinancialYear): array {

		$isReversed = [];

		foreach($cOperation as $eOperation) {

			if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS) === FALSE) {
				continue;
			}

			$eFinancialYear = $cFinancialYear[$eOperation['financialYear']['id']];
			$startDate = date('Y-m-d', strtotime($eFinancialYear['endDate'].' + 1 day'));

			$isLineReversed = (
				$eOperation['journalCode']->notEmpty() and
				$eOperation['journalCode']['isReversable'] and
				$cOperationReversal->contains(fn(\journal\Operation $e) => (
					$e['date'] === $startDate and
					$e['type'] !== $eOperation['type'] and
					$e['accountLabel'] === $eOperation['accountLabel'] and
					$e['amount'] === $eOperation['amount'] and
					$e['thirdParty']->is($eOperation['thirdParty']) and
					(str_starts_with($e['description'], $eOperation['description']) or \financialYear\OpeningReversalLib::isDescriptionOf($e['description'], $eOperation['description'], $eFinancialYear))
				))
			);

			$isReversed[$eOperation['hash']] = ($isLineReversed and ($isReversed[$eOperation['hash']] ?? TRUE));

		}

		return array_filter($isReversed);

	}

	/**
	 * Les ventes et les factures du même montant qu'une des écritures, importées ou non : une écriture n'enregistre qu'une
	 * vente, et celle qui n'est pas importée peut être la sienne.
	 */
	private static function getDocuments(\structure\Structure $eStructure, array $entered): array {

		$excluding = array_values(array_unique(array_merge(...array_map(fn(array $group) => [...$group['amounts'], $group['amountExcludingVat']], array_values($entered)))));
		$including = array_values(array_unique(array_map(fn(array $group) => round($group['amountExcludingVat'] + $group['vat'], 2), $entered)));

		$whereAmount = fn(\ModuleModel $model): \ModuleModel => $model
			->wherePriceExcludingVat('>', 0)
			->or(
				fn() => $this->wherePriceExcludingVat('IN', $excluding),
				fn() => $this->wherePriceIncludingVat('IN', $including),
			);

		$documents = [];

		$cInvoice = $whereAmount(\selling\Invoice::model())
			->select(['id', 'number', 'profile', 'date', 'priceExcludingVat', 'priceIncludingVat', 'accountingHash', 'customer' => ['name', 'thirdParty']])
			->whereStructure($eStructure)
			->whereStatus('NOT IN', [\selling\Invoice::DRAFT, \selling\Invoice::CANCELED])
			->whereProfile(\selling\Invoice::FINAL)
			->getCollection();

		foreach($cInvoice as $eInvoice) {
			$documents['invoice'.$eInvoice['id']] = self::getDocument('invoice', $eInvoice['id'], $eInvoice, $eInvoice['date'], $eInvoice['number'], $eInvoice['customer']);
		}

		$cSale = $whereAmount(\selling\Sale::model())
			->select(['id', 'document', 'profile', 'preparationStatus', 'compositionEndAt', 'deliveredAt', 'priceExcludingVat', 'priceIncludingVat', 'invoice', 'accountingHash', 'customer' => ['name', 'thirdParty']])
			->whereStructure($eStructure)
			->wherePreparationStatus(\selling\Sale::DELIVERED)
			->whereProfile('IN', [\selling\Sale::SALE, \selling\Sale::SALE_MARKET, \selling\Sale::MARKET, \selling\Sale::PASS])
			->whereDeliveredAt('!=', NULL)
			->getCollection();

		foreach($cSale as $eSale) {

			$isInvoiced = $eSale['invoice']->notEmpty();
			$source = $isInvoiced ? 'invoice'.$eSale['invoice']['id'] : 'sale'.$eSale['id'];

			// La facture d'une seule vente est la même pièce, que la structure date parfois de sa livraison
			if(isset($documents[$source]) and $documents[$source]['eDocument']['priceExcludingVat'] === $eSale['priceExcludingVat']) {
				$documents[$source]['dates'][] = $eSale['deliveredAt'];
			} else {
				$documents['sale'.$eSale['id']] = self::getDocument($isInvoiced ? 'invoice' : 'sale', $isInvoiced ? $eSale['invoice']['id'] : $eSale['id'], $eSale, $eSale['deliveredAt'], (string)$eSale['document'], $eSale['customer']);
			}

		}

		$cInvoicing = $whereAmount(\invoicing\Invoicing::model())
			->select(['id', 'number', 'direction', 'profile', 'type', 'date', 'priceExcludingVat', 'priceIncludingVat', 'accountingHash', 'buyer' => ['name']])
			->whereDirection(\invoicing\Invoicing::OUT)
			->whereProfile(\invoicing\Invoicing::FINAL)
			->whereDate('!=', NULL)
			->getCollection();

		// Une facture transmise par la plateforme est déjà lue sous sa facture de vente
		$cInvoiceSent = $cInvoicing->empty() ? new \Collection() : \selling\Invoice::model()
			->select(['id', 'invoicing'])
			->whereStructure($eStructure)
			->whereInvoicing('IN', $cInvoicing)
			->getCollection(index: 'invoicing');

		foreach($cInvoicing as $eInvoicing) {

			if($cInvoiceSent->offsetExists($eInvoicing['id']) === FALSE) {
				$documents['invoicing'.$eInvoicing['id']] = self::getDocument('invoicing', $eInvoicing['id'], $eInvoicing, $eInvoicing['date'], $eInvoicing['number'], $eInvoicing['buyer']);
			}

		}

		return $documents;

	}

	/**
	 * Une vente réglée par plusieurs moyens est importée règlement par règlement : la structure a pu enregistrer ses seules
	 * espèces, et le total de la vente n'est alors dans aucune écriture.
	 */
	private static function getPartialPayments(\structure\Structure $eStructure, array $entered): array {

		$amounts = array_values(array_unique(array_map(self::getAmountIncludingVat(...), $entered)));
		$documents = self::getPayments($eStructure, fn(\ModuleModel $model) => $model->whereAmountIncludingVat('IN', $amounts));

		$documents = array_filter($documents, fn(array $document) => $document['amountIncludingVat'] !== $document['eDocument']['priceIncludingVat']);

		return array_map(fn(array $document) => ['isPart' => TRUE] + $document, $documents);

	}

	/** Les règlements importés, chacun avec sa vente ou sa facture. */
	private static function getPayments(\structure\Structure $eStructure, \Closure $where): array {

		$cPayment = $where(\payment\Payment::model())
			->select([
				'id', 'amountIncludingVat', 'paidAt', 'accountingHash',
				'sale' => ['document', 'profile', 'preparationStatus', 'compositionEndAt', 'deliveredAt', 'priceExcludingVat', 'priceIncludingVat', 'invoice', 'accountingHash', 'customer' => ['name', 'thirdParty']],
				'invoice' => ['number', 'profile', 'date', 'priceExcludingVat', 'priceIncludingVat', 'accountingHash', 'customer' => ['name', 'thirdParty']],
			])
			->whereStructure($eStructure)
			->whereSource('IN', [\payment\Payment::SALE, \payment\Payment::INVOICE, \payment\Payment::INVOICING])
			->whereStatus(\payment\Payment::PAID)
			->whereAccountingHash('!=', NULL)
			->wherePaidAt('!=', NULL)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$documents = [];

		foreach($cPayment as $ePayment) {

			$eSale = $ePayment['sale'];
			$eInvoice = $ePayment['invoice'];

			if($eInvoice->notEmpty()) {
				$document = self::getDocument('invoice', $eInvoice['id'], $eInvoice, $ePayment['paidAt'], $eInvoice['number'], $eInvoice['customer']);
			} else if($eSale->notEmpty() and $eSale['invoice']->empty()) {
				$document = self::getDocument('sale', $eSale['id'], $eSale, $ePayment['paidAt'], (string)$eSale['document'], $eSale['customer']);
			} else {
				continue;
			}

			$documents['payment'.$ePayment['id']] = [
				'amountIncludingVat' => $ePayment['amountIncludingVat'],
				'accountingHash' => $ePayment['accountingHash'],
			] + $document;

		}

		return $documents;

	}

	/** La pièce que l'import lit : une vente facturée s'importe par sa facture. */
	private static function getDocument(string $sourceType, int $sourceId, \Element $eDocument, string $date, ?string $number, \Element $eCustomer): array {

		if($eCustomer instanceof \thirdParty\ThirdParty) {
			$eThirdParty = $eCustomer;
		} else {
			$eThirdParty = $eCustomer->empty() ? new \thirdParty\ThirdParty() : $eCustomer['thirdParty'];
		}

		return [
			'source' => $sourceType.$sourceId,
			'sourceType' => $sourceType,
			'sourceId' => $sourceId,
			'eDocument' => $eDocument,
			'amountIncludingVat' => $eDocument['priceIncludingVat'],
			'accountingHash' => NULL,
			'eCustomer' => $eCustomer,
			'eThirdParty' => $eThirdParty,
			'dates' => [$date],
			'datesPaid' => [],
			'paymentsPending' => [],
			'numbers' => self::getNumbers($number),
			'cashflows' => [],
			'imports' => [],
		];

	}

	/**
	 * Les écritures importées de chaque vente : la sienne et celles de ses règlements, par la caisse aussi. Un acompte n'en
	 * est pas une, son encaissement n'étant pas le produit de la vente.
	 */
	private static function fillImports(\structure\Structure $eStructure, array $documents, \Collection $cFinancialYear): array {

		$imports = self::getImports($eStructure, $documents);

		if($imports === []) {
			return $documents;
		}

		$cOperation = \journal\Operation::model()
			->select(['id', 'hash', 'operation', 'accountNumber', 'accountLabel', 'date', 'type', 'amount', 'vatRate', 'vatRule', 'document', 'financialYear', 'thirdParty' => ['name'], 'vatDeclaration' => ['declaredAt'], 'vatRectifiedAt', 'createdAt', 'account?' => fn($e) => \account\Account::delegate($e, 'accountNumber')])
			->whereFinancialYear('IN', $cFinancialYear)
			->whereHash('IN', array_values(array_unique(array_merge(...array_map(array_keys(...), array_values($imports))))))
			->sort(['date' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

		$groups = self::fillCashflows(self::getGroups($cOperation, $cFinancialYear));

		foreach($documents as $key => $document) {

			$documentImports = array_intersect_key($groups, $imports[$document['source']] ?? []);

			// L'écriture d'un règlement en enregistre parfois plusieurs : elle ne dit alors rien du sien
			if($document['accountingHash'] !== NULL) {
				$documentImports = array_filter(
					array_intersect_key($documentImports, [$document['accountingHash'] => TRUE]),
					fn(array $group) => self::getAmountIncludingVat($group) === $document['amountIncludingVat']
				);
			}

			$documents[$key]['imports'] = $documentImports;
			$documents[$key]['datesPaid'] = array_values(array_intersect_key($imports[$document['source']] ?? [], $documentImports));

			foreach($documentImports as $group) {
				$documents[$key]['numbers'] = array_unique([...$documents[$key]['numbers'], ...$group['numbers']]);
				$documents[$key]['cashflows'] += $group['cashflows'];
			}

		}

		return $documents;

	}

	/** Par pièce, la date de chaque écriture que l'import a passée pour elle, sous son empreinte. */
	private static function getImports(\structure\Structure $eStructure, array $documents): array {

		$imports = [];
		$ids = ['invoice' => [], 'sale' => [], 'invoicing' => []];

		foreach($documents as $document) {

			$ids[$document['sourceType']][] = $document['sourceId'];

			if($document['eDocument']['accountingHash'] !== NULL) {
				$imports[$document['source']][$document['eDocument']['accountingHash']] = $document['dates'][0];
			}

		}

		if($ids['invoice'] !== []) {

			$cSaleInvoiced = \selling\Sale::model()
				->select(['id', 'invoice'])
				->whereStructure($eStructure)
				->whereInvoice('IN', $ids['invoice'])
				->getCollection(index: 'id');

			// Une facture électronique s'importe sous sa facture transmise, qui a la marque à sa place
			$cInvoiceSent = \selling\Invoice::model()
				->select(['id', 'date', 'invoicing' => ['accountingHash']])
				->whereStructure($eStructure)
				->whereId('IN', $ids['invoice'])
				->whereInvoicing('!=', NULL)
				->getCollection(index: 'invoicing');

		} else {
			$cSaleInvoiced = new \Collection();
			$cInvoiceSent = new \Collection();
		}

		foreach($cInvoiceSent as $eInvoice) {
			if($eInvoice['invoicing']['accountingHash'] !== NULL) {
				$imports['invoice'.$eInvoice['id']][$eInvoice['invoicing']['accountingHash']] = $eInvoice['date'];
			}
		}

		$idsInvoicing = [...$ids['invoicing'], ...$cInvoiceSent->getColumnCollection('invoicing')->getIds()];

		$idsSale = [...$ids['sale'], ...$cSaleInvoiced->getIds()];

		$getSource = function(\Element $e) use($cSaleInvoiced, $cInvoiceSent): ?string {

			if($e['invoice']->notEmpty()) {
				return 'invoice'.$e['invoice']['id'];
			} else if($e['invoicing']->notEmpty() and $cInvoiceSent->offsetExists($e['invoicing']['id'])) {
				return 'invoice'.$cInvoiceSent[$e['invoicing']['id']]['id'];
			} else if($e['invoicing']->notEmpty()) {
				return 'invoicing'.$e['invoicing']['id'];
			} else if($e['sale']->empty()) {
				return NULL;
			} else if($cSaleInvoiced->offsetExists($e['sale']['id'])) {
				return 'invoice'.$cSaleInvoiced[$e['sale']['id']]['invoice']['id'];
			} else {
				return 'sale'.$e['sale']['id'];
			}

		};

		$whereDocument = fn(\ModuleModel $model): \ModuleModel => $model
			->whereAccountingHash('!=', NULL)
			->or(
				fn() => $this->whereInvoice('IN', $ids['invoice'] ?: [0]),
				fn() => $this->whereSale('IN', $idsSale ?: [0]),
				fn() => $this->whereInvoicing('IN', $idsInvoicing ?: [0]),
			);

		$cPayment = $whereDocument(\payment\Payment::model())
			->select(['id', 'source', 'sale', 'invoice', 'invoicing', 'invoiceProfile', 'invoiceFinal', 'paidAt', 'accountingHash'])
			->whereStructure($eStructure)
			->whereSource('!=', \payment\Payment::WALLET)
			->getCollection(index: 'id');

		$isDeposit = fn(\payment\Payment $ePayment): bool => (
			$ePayment['invoiceProfile'] === \payment\Payment::DEPOSIT or
			($ePayment['invoiceFinal']->notEmpty() and $ePayment['invoice']->notEmpty() and $ePayment['invoiceFinal']->is($ePayment['invoice']) === FALSE)
		);

		foreach($cPayment as $ePayment) {

			$source = $getSource($ePayment);

			if($source !== NULL and $isDeposit($ePayment) === FALSE) {
				$imports[$source][$ePayment['accountingHash']] = $ePayment['paidAt'];
			}

		}

		$cCash = $whereDocument(\cash\Cash::model())
			->select(['id', 'date', 'sale', 'invoice', 'invoicing', 'payment', 'accountingHash'])
			->getCollection();

		foreach($cCash as $eCash) {

			$source = $getSource($eCash);

			if(
				$source !== NULL and
				($eCash['payment']->empty() or $cPayment->offsetExists($eCash['payment']['id']) === FALSE or $isDeposit($cPayment[$eCash['payment']['id']]) === FALSE)
			) {
				$imports[$source][$eCash['accountingHash']] = $eCash['date'];
			}

		}

		return $imports;

	}

	/**
	 * À l'engagement, la vente est importée sans attendre son paiement : le jour d'un paiement pas importé est celui où la structure
	 * a pu l'enregistrer. Un autre paiement du même montant ce jour-là, et rien ne dit plus de quelle vente il s'agit. Ailleurs,
	 * l'import n'enregistre que ce qui est payé, et un paiement pas importé n'est compté nulle part.
	 */
	private static function fillPaymentsPending(\structure\Structure $eStructure, array $documents): array {

		$documentsAccrual = array_filter($documents, fn(array $document) => (
			$document['accountingHash'] === NULL and
			array_any($document['imports'], fn(array $group) => $group['eFinancialYear']->isAccrualEnabled())
		));

		if($documentsAccrual === []) {
			return $documents;
		}

		$cPayment = \payment\Payment::model()
			->select(['id', 'amountIncludingVat', 'paidAt', 'accountingHash', 'accountingIgnoredAt', 'cashflow' => ['date'], 'cash', 'methodWallet', 'sale' => ['invoice'], 'invoice', 'invoicing'])
			->whereStructure($eStructure)
			->whereSource('!=', \payment\Payment::WALLET)
			->whereStatus(\payment\Payment::PAID)
			->whereAmountIncludingVat('IN', array_values(array_unique(array_column($documentsAccrual, 'amountIncludingVat'))))
			->wherePaidAt('!=', NULL)
			->getCollection();

		$payments = [];

		foreach($cPayment as $ePayment) {
			$payments[$ePayment['paidAt'].' '.$ePayment['amountIncludingVat']][] = $ePayment;
		}

		$paymentsPending = [];

		foreach($payments as $paymentsSame) {

			$ePayment = $paymentsSame[0];

			if(count($paymentsSame) > 1 or $ePayment['accountingHash'] !== NULL) {
				continue;
			}

			if($ePayment['invoice']->notEmpty()) {
				$source = 'invoice'.$ePayment['invoice']['id'];
			} else if($ePayment['invoicing']->notEmpty()) {
				$source = 'invoicing'.$ePayment['invoicing']['id'];
			} else if($ePayment['sale']->empty()) {
				continue;
			} else {
				$source = $ePayment['sale']['invoice']->empty() ? 'sale'.$ePayment['sale']['id'] : 'invoice'.$ePayment['sale']['invoice']['id'];
			}

			$paymentsPending[$source][] = $ePayment;

		}

		foreach($documentsAccrual as $key => $document) {
			foreach($paymentsPending[$document['source']] ?? [] as $ePayment) {
				if($ePayment['amountIncludingVat'] === $document['amountIncludingVat']) {
					$documents[$key]['paymentsPending'][$ePayment['paidAt']] = $ePayment;
				}
			}
		}

		return $documents;

	}

	/** Les écritures saisies qu'aucune pièce n'a déjà. */
	private static function withoutLinked(\structure\Structure $eStructure, array $entered): array {

		if($entered === []) {
			return [];
		}

		$hashes = array_keys($entered);

		return array_diff_key($entered, array_flip(array_merge(
			\payment\Payment::model()->whereStructure($eStructure)->whereAccountingHash('IN', $hashes)->getColumn('accountingHash'),
			\selling\Sale::model()->whereStructure($eStructure)->whereAccountingHash('IN', $hashes)->getColumn('accountingHash'),
			\selling\Invoice::model()->whereStructure($eStructure)->whereAccountingHash('IN', $hashes)->getColumn('accountingHash'),
			\payment\Wallet::model()->whereStructure($eStructure)->whereAccountingHash('IN', $hashes)->getColumn('accountingHash'),
			\invoicing\Invoicing::model()->whereAccountingHash('IN', $hashes)->getColumn('accountingHash'),
			\cash\Cash::model()->whereAccountingHash('IN', $hashes)->getColumn('accountingHash'),
			\bank\Reconciliation::model()->whereAccountingHash('IN', $hashes)->getColumn('accountingHash'),
		)));

	}

	/** Une écriture a le hors taxe de la vente sur une ligne ou en tout, ou son montant toutes taxes comprises. */
	private static function isAmount(array $document, array $group): bool {

		return (
			($document['accountingHash'] === NULL and in_array($document['eDocument']['priceExcludingVat'], [...$group['amounts'], $group['amountExcludingVat']], TRUE)) or
			self::getAmountIncludingVat($group) === $document['amountIncludingVat']
		);

	}

	private static function getAmountIncludingVat(array $group): float {
		return round($group['amountExcludingVat'] + $group['vat'], 2);
	}

	private static function fillCashflows(array $groups): array {

		if($groups === []) {
			return [];
		}

		$cOperationCashflow = \journal\OperationCashflow::model()
			->select(['hash', 'cashflow' => ['date', 'amount', 'name', 'import' => ['source']]])
			->whereHash('IN', array_keys($groups))
			->getCollection();

		foreach($cOperationCashflow as $eOperationCashflow) {
			$groups[$eOperationCashflow['hash']]['cashflows'][$eOperationCashflow['cashflow']['id']] = $eOperationCashflow['cashflow'];
		}

		return $groups;

	}

	/**
	 * Le même encaissement, venu de deux relevés : même date, même montant et même libellé. Un fichier et la connexion à la
	 * banque n'ont pas toujours le même libellé pour une opération : la date et le montant suffisent alors.
	 */
	private static function isBankedTwice(array $cashflows, array $cashflowsOther): bool {

		return array_any($cashflows, fn(\bank\Cashflow $eCashflow) => array_any($cashflowsOther, fn(\bank\Cashflow $eCashflowOther) => (
			$eCashflowOther->is($eCashflow) === FALSE and
			$eCashflowOther['date'] === $eCashflow['date'] and
			$eCashflowOther['amount'] === $eCashflow['amount'] and
			$eCashflowOther['import']->is($eCashflow['import']) === FALSE and
			(
				(($eCashflow['name'] ?? '') !== '' and $eCashflowOther['name'] === $eCashflow['name']) or
				(($eCashflowOther['import']['source'] ?? NULL) === \bank\Import::ENABLE_BANKING) !== (($eCashflow['import']['source'] ?? NULL) === \bank\Import::ENABLE_BANKING)
			)
		)));

	}

	/**
	 * Une vente au plus par écriture et une écriture au plus par vente, les plus sûres d'abord : la même opération bancaire, le
	 * même encaissement relevé deux fois, le même numéro de pièce, le même jour, puis le même client un autre jour.
	 *
	 * @return list<array{document: array, entered: array, reason: string, isBankedTwice: bool, importsEntered: array, groupSize: ?int, groupReversed: int}>
	 */
	private static function match(array $documents, array $entered): array {

		$pairs = [];

		foreach($documents as $key => $document) {

			foreach($entered as $hash => $group) {

				if(self::isAmount($document, $group) === FALSE) {
					continue;
				}

				$isSameCustomer = ($document['eThirdParty']->notEmpty() and $group['eThirdParty']->is($document['eThirdParty']));
				$isSameBank = (array_intersect_key($document['cashflows'], $group['cashflows']) !== []);
				$isBankedTwice = ($isSameBank === FALSE and self::isBankedTwice($document['cashflows'], $group['cashflows']));
				$isSameDay = in_array($group['date'], [...$document['dates'], ...$document['datesPaid']], TRUE);
				// Une facture payée en plusieurs fois a son numéro sur chaque paiement, parfois du même montant
				$isSameNumber = (
					array_intersect($document['numbers'], $group['numbers']) !== [] and
					(($document['isPart'] ?? FALSE) === FALSE or $isSameDay or $isSameBank or $isBankedTwice)
				);
				$days = min(array_map(fn(string $date) => (int)round(abs(strtotime($group['date']) - strtotime($date)) / 86400), $document['dates']));

				$daysAhead = (int)round((strtotime(min([...$document['dates'], ...$document['datesPaid']])) - strtotime($group['date'])) / 86400);

				// Deux opérations bancaires sont deux encaissements, sauf quand la pièce est la même
				$isOtherBank = ($isSameBank === FALSE and $isBankedTwice === FALSE and $document['cashflows'] !== [] and $group['cashflows'] !== []);

				if($isSameBank) {
					$rank = 0;
				} else if($isBankedTwice) {
					$rank = 1;
				} else if($isSameNumber and $isSameCustomer) {
					$rank = 2;
				} else if($isSameNumber and $days <= self::DAYS_MAX) {
					$rank = 3;
				} else if($isOtherBank) {
					continue;
				} else if($isSameDay) {
					$rank = 4;
				} else if($isSameCustomer and $days <= self::DAYS_MAX and $daysAhead <= self::DAYS_AHEAD_MAX and $document['accountingHash'] === NULL) {
					$rank = 5;
				} else if(
					isset($document['paymentsPending'][$group['date']]) and
					array_any($document['imports'], fn(array $import) => $import['amountExcludingVat'] === $group['amountExcludingVat'] and $import['vat'] === $group['vat'])
				) {
					$rank = 6;
				} else {
					continue;
				}

				if($isSameBank) {
					$reason = self::REASON_BANK;
				} else if($isSameNumber) {
					$reason = $isSameCustomer ? self::REASON_NUMBER_CUSTOMER : self::REASON_NUMBER;
				} else if($rank === 6) {
					$reason = self::REASON_PAYMENT;
				} else {
					$reason = $isSameCustomer ? self::REASON_CUSTOMER : self::REASON_DAY;
				}

				$pairs[] = [$rank, $isSameCustomer ? 0 : 1, $days, $document['imports'] === [] ? 0 : 1, $key, $hash, $reason, $isBankedTwice];

			}

		}

		sort($pairs);

		$matches = [];
		$hashes = [];

		foreach($pairs as [, , , , $key, $hash, $reason, $isBankedTwice]) {

			$document = $documents[$key];

			if(isset($matches[$key]) or in_array($hash, $hashes, TRUE)) {
				continue;
			}

			// Une vente et son règlement ont la même écriture importée : elle n'est montrée qu'une fois. Deux ventes importées
			// ensemble l'ont aussi, et chacune est montrée
			if(array_any($matches, fn(array $match) => (
				($document['accountingHash'] !== NULL or $match['document']['accountingHash'] !== NULL) and
				array_intersect_key($document['imports'], $match['document']['imports']) !== []
			))) {
				continue;
			}

			$matches[$key] = ['document' => $document, 'entered' => $entered[$hash], 'reason' => $reason, 'isBankedTwice' => $isBankedTwice, 'importsEntered' => $document['imports'], 'groupSize' => NULL, 'groupReversed' => 0];
			$hashes[] = $hash;

		}

		return array_values($matches);

	}

	/**
	 * Une seule écriture saisie pour plusieurs règlements du même jour, importés chacun de leur côté. La somme est le seul
	 * indice : rien n'est montré quand une autre combinaison de règlements la donne aussi.
	 *
	 * @param array $matches Les ventes déjà reconnues une à une
	 */
	private static function getGrouped(\structure\Structure $eStructure, array $entered, array $reversals, array $matches, \Collection $cFinancialYear): array {

		$entered = array_filter(
			array_diff_key($entered, array_flip(array_map(fn(array $match) => $match['entered']['hash'], $matches))),
			fn(array $group) => $group['cOperation']->find(fn(\journal\Operation $e) => \account\AccountLabelLib::isFromClass($e['accountLabel'], '41'))->empty()
		);

		if($entered === []) {
			return [];
		}

		$dates = array_values(array_unique(array_column($entered, 'date')));
		$documents = self::getPayments($eStructure, fn(\ModuleModel $model) => $model->wherePaidAt('IN', $dates));
		$cents = [];

		foreach($documents as $key => $document) {
			$cents[$document['dates'][0]][$key] = (int)round($document['amountIncludingVat'] * 100);
		}

		$combinations = [];

		foreach($entered as $hash => $group) {

			$combination = self::getOnlyCombination($cents[$group['date']] ?? [], (int)round(self::getAmountIncludingVat($group) * 100));

			if($combination !== NULL) {
				$combinations[$hash] = $combination;
			}

		}

		if($combinations === []) {
			return [];
		}

		$documents = self::fillImports($eStructure, array_intersect_key($documents, array_flip(array_merge(...array_values($combinations)))), $cFinancialYear);
		[$entered, $hashesReversed] = self::cancel(self::withoutLinked($eStructure, array_intersect_key($entered, $combinations)), $reversals, $documents, array_map(fn(array $document) => ['document' => $document], array_values($documents)));

		$hashesImported = array_merge(...array_map(fn(array $match) => $match['document']['imports'], $matches));

		$grouped = [];

		foreach(self::fillCashflows($entered) as $hash => $group) {

			$documentsOfGroup = array_map(fn(string $key): array => $documents[$key], $combinations[$hash]);

			$isSameBank = fn(array $document): bool => array_intersect_key($document['cashflows'], $group['cashflows']) !== [];
			$isBankedTwice = fn(array $document): bool => $isSameBank($document) === FALSE and self::isBankedTwice($document['cashflows'], $group['cashflows']);

			if(array_any($documentsOfGroup, fn(array $document) => (
				$document['imports'] === [] or
				array_intersect_key($document['imports'], $hashesImported) !== [] or
				($document['cashflows'] !== [] and $group['cashflows'] !== [] and $isSameBank($document) === FALSE and $isBankedTwice($document) === FALSE)
			))) {
				continue;
			}

			$groupReversed = count(array_filter($documentsOfGroup, fn(array $document) => array_intersect_key($document['imports'], $hashesReversed) !== []));

			$importsEntered = array_merge(...array_column($documentsOfGroup, 'imports'));

			foreach($documentsOfGroup as $document) {

				$hashesImported += $document['imports'];

				// Annulée une à une par la structure : les autres ventes de l'écriture restent comptées deux fois
				if(array_intersect_key($document['imports'], $hashesReversed) !== []) {
					continue;
				}

				$grouped[] = ['document' => $document, 'entered' => $group, 'reason' => $isSameBank($document) ? self::REASON_BANK : self::REASON_GROUPED, 'isBankedTwice' => $isBankedTwice($document), 'importsEntered' => $importsEntered, 'groupSize' => count($documentsOfGroup), 'groupReversed' => $groupReversed];

			}

		}

		return $grouped;

	}

	/**
	 * Les règlements dont la somme est ce montant, s'il n'y a qu'une façon d'y arriver.
	 *
	 * @param array<string, int> $cents
	 * @return ?list<string>
	 */
	public static function getOnlyCombination(array $cents, int $total): ?array {

		if(count($cents) < 2 or count($cents) > self::GROUPED_CANDIDATES_MAX) {
			return NULL;
		}

		$found = [];
		$combinations = [[[], 0]];

		foreach($cents as $key => $amount) {

			foreach($combinations as [$keys, $sum]) {

				$keys[] = $key;
				$sum += $amount;

				if($sum === $total and count($keys) > 1) {
					$found[] = $keys;
				}

				if(count($keys) < self::GROUPED_MAX) {
					$combinations[] = [$keys, $sum];
				}

			}

		}

		return (count($found) === 1) ? $found[0] : NULL;

	}

	/**
	 * Ce qu'une écriture de sens contraire a annulé : l'écriture importée du même jour, que le point fait annuler à sa date,
	 * sinon la dernière écriture saisie de ce montant, la structure corrigeant ce qu'elle vient de saisir.
	 *
	 * Deux ventes du même jour peuvent avoir le même montant : le client, le numéro de pièce et la TVA les départagent, sinon
	 * c'est celle que le point montrait, la structure ayant suivi le geste donné.
	 *
	 * @param array $matches Les ventes que le point montrerait sans les écritures de sens contraire
	 * @return array{array, array<string, bool>, array} Les écritures saisies qui restent, les empreintes des importées annulées, et
	 * les écritures de sens contraire qui n'ont annulé ni une saisie ni une vente montrée
	 */
	private static function cancel(array $entered, array $reversals, array $documents, array $matches): array {

		$imports = array_merge(...array_values(array_column($documents, 'imports')));
		$importsShown = array_merge(...array_map(fn(array $match) => $match['document']['imports'], $matches));
		$hashesReversed = [];

		foreach($reversals as $key => $reversal) {

			$isCanceled = fn(array $group) => $group['amountExcludingVat'] === -1 * $reversal['amountExcludingVat'] and $group['date'] <= $reversal['date'];
			$importsCanceled = array_filter(array_diff_key($imports, $hashesReversed), $isCanceled);

			$importsSameDay = array_filter($importsCanceled, fn(array $group) => $group['date'] === $reversal['date']);
			$likeness = array_map(fn(array $group) => [
				$reversal['eThirdParty']->notEmpty() and $reversal['eThirdParty']->is($group['eThirdParty']),
				array_intersect($reversal['numbers'], $group['numbers']) !== [],
				$group['vat'] === -1 * $reversal['vat'],
				isset($importsShown[$group['hash']]),
			], $importsSameDay);
			arsort($likeness);

			$hashSameDay = array_key_first($likeness);
			$hashEntered = array_key_last(array_filter($entered, $isCanceled));

			if($hashSameDay !== NULL) {
				$hashesReversed[$hashSameDay] = TRUE;
				if(isset($importsShown[$hashSameDay])) {
					unset($reversals[$key]);
				}
			} else if($hashEntered !== NULL) {
				unset($entered[$hashEntered], $reversals[$key]);
			} else if($importsCanceled !== []) {
				$hashesReversed[array_key_last($importsCanceled)] = TRUE;
			}

		}

		return [$entered, $hashesReversed, $reversals];

	}

	/** L'import n'a passé qu'une part de la vente, ou n'a passé que l'encaissement d'une vente déjà au compte du client. */
	private static function isPart(array $document): bool {

		$amount = array_sum(array_column($document['imports'], 'amountExcludingVat'));

		if($document['accountingHash'] !== NULL) {
			return ($amount <= 0.0);
		}

		return ($amount < self::SHARE_MIN * $document['eDocument']['priceExcludingVat']);

	}

	/** Pour chaque vente, les deux écritures à comparer et le geste qui corrige, ou ce qui empêche d'en donner un. */
	private static function fillGestures(\structure\Structure $eStructure, array $sales, \Collection $cFinancialYear): array {

		if($sales === []) {
			return [];
		}

		$cOperation = \journal\Operation::model()
			->select([...\journal\Operation::getSelection(), 'vatDeclaration' => ['declaredAt'], 'createdAt', 'import'])
			->whereHash('IN', array_map(fn(array $sale) => $sale['entered']['hash'], $sales))
			->sort(['id' => SORT_ASC])
			->getCollection();

		$settlements = self::getSettlements($sales, $cFinancialYear);
		$hashesDeclaredLate = self::getHashesDeclaredLate($eStructure, [
			...$cOperation,
			...array_merge(...array_map(fn(array $group) => [...$group['cOperation']], array_merge(...array_map(fn(array $sale) => array_values($sale['document']['imports']), $sales)))),
		]);
		$rows = [];

		foreach($sales as $sale) {

			$cOperationEntered = $cOperation->find(fn(\journal\Operation $e) => $e['hash'] === $sale['entered']['hash']);
			$settlement = $settlements[$sale['entered']['hash']] ?? NULL;

			// Payée par une autre opération bancaire que celle de l'import, la vente saisie en est une autre
			if($settlement !== NULL and $settlement['isOtherBank']) {
				continue;
			}

			$sale['isMeansDifferent'] = self::isMeansDifferent([...self::getDebitAccounts($cOperationEntered)['money'], ...($settlement['accounts'] ?? [])], $sale['document']['imports']);

			if(self::isOtherMeans($sale)) {
				continue;
			}

			$rows[] = self::getRow($sale, $cOperationEntered, $settlement, $hashesDeclaredLate) + ['groupSize' => $sale['groupSize'], 'groupReversed' => $sale['groupReversed']];

		}

		return self::fillRectification(self::fillGroups($rows), $cFinancialYear);

	}

	/**
	 * Une écriture saisie pour plusieurs ventes n'est à supprimer que si chacune est en double, et a ce geste : la supprimer pour
	 * l'une d'elles emporterait les autres. Gardée, elle vaut encore pour les ventes que la structure n'a pas encore annulées.
	 */
	private static function fillGroups(array $sales): array {

		$getHashes = fn(array $sales): array => array_count_values(array_map(fn(array $sale) => $sale['eOperationEntered']['hash'], $sales));
		$shown = $getHashes($sales);
		$corrected = $getHashes(array_filter($sales, fn(array $sale) => $sale['gesture'] !== NULL));

		return array_map(function(array $sale) use($shown, $corrected): array {

			if($sale['groupSize'] === NULL or $sale['gesture'] === NULL) {
				return $sale;
			}

			$isKept = in_array($sale['gesture'], [self::GESTURE_KEEP, self::GESTURE_KEEP_FROZEN], TRUE);
			$hash = $sale['eOperationEntered']['hash'];

			if($isKept ? ($shown[$hash] === $sale['groupSize'] - $sale['groupReversed']) : ($corrected[$hash] === $sale['groupSize'])) {
				return $sale;
			}

			return ['gesture' => NULL, 'case' => self::CASE_AMOUNT, 'reversal' => []] + $sale;

		}, $sales);

	}

	/**
	 * L'une est encaissée en banque et l'autre en espèces : reliée à une opération bancaire, l'écriture en banque est une autre
	 * vente, sauf quand la pièce est la même.
	 */
	private static function isOtherMeans(array $sale): bool {

		if(in_array($sale['reason'], [self::REASON_NUMBER_CUSTOMER, self::REASON_NUMBER], TRUE)) {
			return FALSE;
		}

		return (
			$sale['isMeansDifferent'] and
			($sale['document']['cashflows'] !== [] or $sale['entered']['cashflows'] !== [])
		);

	}

	/**
	 * Les règlements que la clôture fait vérifier (`ResumeLib::getEnteredToClose()`), sans ceux qu'une vente montrée ici
	 * corrige : son écriture supprimée, l'import reprend le règlement et sort sa TVA de l'attente. Il reste quand une autre
	 * écriture l'écarte aussi de l'import, ou quand la TVA qu'il attend n'est pas celle de la vente.
	 *
	 * @param array $sales getImported()
	 */
	public static function withoutCorrected(\Collection $cPayment, array $sales): \Collection {

		$salesByPayment = [];

		foreach($sales as $sale) {
			if($sale['gesture'] === self::GESTURE_DELETE_PAYMENT) {
				$salesByPayment[$sale['ePayment']['id']] = $sale;
			}
		}

		return $cPayment->find(function(\payment\Payment $ePayment) use($salesByPayment): bool {

			$sale = $salesByPayment[$ePayment['id']] ?? NULL;

			if($sale === NULL) {
				return TRUE;
			}

			$isCorrected = (
				array_column($ePayment['cashflowEntry']['pieces'] ?? [], 'hash') === [$sale['eOperationEntered']['hash']] and
				($ePayment['vatWaiting'] === NULL or ($ePayment['vatAdvance'] === NULL and round(abs($ePayment['vatWaiting']), 2) === $sale['vatPending']))
			);

			return ($isCorrected === FALSE);

		});

	}

	private static function getRow(array $sale, \Collection $cOperationEntered, ?array $settlement, array $hashesDeclaredLate): array {

		['document' => $document, 'entered' => $entered] = $sale;

		// Le produit est dans une seule écriture importée ; les autres n'ont que l'encaissement
		$importsProduct = array_values(array_filter($document['imports'], fn(array $group) => $group['amountExcludingVat'] > 0.0));
		$import = $importsProduct[0];

		$eOperationEntered = $cOperationEntered->first();
		$accountsEntered = self::getDebitAccounts($cOperationEntered);
		$accountsImported = array_merge_recursive(...array_map(fn(array $group) => self::getDebitAccounts($group['cOperation']), array_values($document['imports'])));

		// Rattachée à une opération bancaire, une écriture reprise change d'empreinte et garde son import
		$isFec = $cOperationEntered->contains(fn(\journal\Operation $e) => ($e->isFecImported() or $e['import']->notEmpty()));
		$isUnpaid = ($accountsEntered['customer'] !== [] and $accountsEntered['money'] === []);
		$isDeclared = self::isDeclared($cOperationEntered, $hashesDeclaredLate);
		$isEditable = $cOperationEntered->find(fn(\journal\Operation $e) => $e->getWriteRefusal() !== NULL)->empty();

		if($entered['vat'] === 0.0) {
			$gesture = self::GESTURE_DELETE;
		} else {
			$gesture = $isDeclared ? self::GESTURE_KEEP : self::GESTURE_ASK;
		}

		// Une vente sans TVA garde son cas : la phrase de ce geste parle du taux
		if($isDeclared === FALSE and $isEditable === FALSE and $entered['vat'] !== 0.0 and self::isRightEntry($sale, $cOperationEntered, $settlement, $import, $hashesDeclaredLate)) {
			$gesture = self::GESTURE_KEEP_FROZEN;
		}

		$ePayment = ($sale['reason'] === self::REASON_PAYMENT) ? $document['paymentsPending'][$entered['date']] : new \payment\Payment();

		if($ePayment->notEmpty()) {
			$gesture = self::getPaymentGesture($ePayment, $cOperationEntered, $entered, $settlement, $document['imports'], $hashesDeclaredLate);
		}

		$isKept = in_array($gesture, [self::GESTURE_KEEP, self::GESTURE_KEEP_FROZEN, self::GESTURE_KEEP_PAYMENT], TRUE);
		$isCustomerOpen = ($isUnpaid and $settlement === NULL);

		$reversal = ['case' => NULL, 'lines' => []];

		if($gesture === self::GESTURE_KEEP_PAYMENT) {
			$reversal = self::getPaymentReversal($import, $entered['eFinancialYear']);
		} else if($ePayment->empty() and $gesture !== self::GESTURE_DELETE) {

			$cOperationDebit = $cOperationEntered;

			if($isCustomerOpen === FALSE) {

				$cOperationDebit = new \Collection();

				foreach($document['imports'] as $group) {
					$cOperationDebit->mergeCollection($group['cOperation']);
				}

			}

			$reversal = self::getReversal($import, $cOperationDebit, $isCustomerOpen ? $accountsEntered['customer'] : array_unique($accountsImported['money']));
		}

		if($sale['isBankedTwice']) {
			$case = self::CASE_BANKED_TWICE;
		} else if($settlement !== NULL and $settlement['isLost']) {
			$case = self::CASE_LOST;
		} else if($isFec) {
			$case = $sale['isMeansDifferent'] ? self::CASE_MEANS : self::CASE_FEC;
		} else if($ePayment->notEmpty()) {
			$case = ($gesture === NULL) ? self::CASE_IMPORT_UNPAID : $reversal['case'];
		} else if($settlement !== NULL and ($isKept === FALSE or $isEditable)) {
			$case = self::CASE_SETTLED_APART;
		} else if($accountsImported['money'] === [] and ($accountsEntered['money'] !== [] or ($accountsImported['customer'] !== [] and $accountsEntered['customer'] === []))) {
			$case = self::CASE_IMPORT_UNPAID;
		} else if($sale['isMeansDifferent']) {
			$case = self::CASE_MEANS;
		} else if(count($importsProduct) > 1 or ($sale['groupSize'] === NULL and self::isSameAmount($entered, $import, isTotal: $gesture !== self::GESTURE_DELETE) === FALSE)) {
			$case = self::CASE_AMOUNT;
		} else if($gesture !== self::GESTURE_DELETE and $entered['vat'] !== 0.0 and self::isSameVat($entered, $sale['importsEntered']) === FALSE) {
			$case = self::CASE_VAT_AMOUNT;
		} else if($gesture !== self::GESTURE_DELETE and self::isVatPending([$entered]) === FALSE and self::isVatCollectedLater($import, $document['imports'])) {
			$case = self::CASE_VAT_MONTH;
		} else if($isKept === FALSE and $isEditable === FALSE) {
			$case = self::CASE_FROZEN;
		} else if($isKept === FALSE and $entered['eFinancialYear']->isAccrualEnabled() and $entered['eFinancialYear']->is($import['eFinancialYear']) === FALSE) {
			$case = self::CASE_OTHER_YEAR;
		} else if($gesture !== self::GESTURE_DELETE and $import['eFinancialYear']->acceptAdd() === FALSE) {
			$case = self::CASE_CLOSED;
		} else if($gesture !== self::GESTURE_DELETE and (self::isVatPending($document['imports']) or self::isVatPending([$entered]))) {
			$case = self::CASE_VAT_PENDING;
		} else if($gesture !== self::GESTURE_DELETE and array_any($document['imports'], fn(array $group) => self::isNotCounted($group['cOperation'], $hashesDeclaredLate))) {
			$case = self::CASE_NOT_COUNTED;
		} else if(self::hasOtherLines($cOperationEntered)) {
			$case = self::CASE_LINES;
		} else if($gesture !== self::GESTURE_DELETE and $entered['eFinancialYear']->isCashReceipts() === FALSE and $accountsEntered['customer'] === [] and $accountsEntered['money'] === []) {
			$case = self::CASE_LINES;
		} else {
			$case = $reversal['case'];
		}

		return [
			'eDocument' => $document['eDocument'],
			'eCustomer' => $document['eCustomer'],
			'amount' => $document['amountIncludingVat'],
			'reason' => $sale['reason'],
			'gesture' => ($case === NULL) ? $gesture : NULL,
			'case' => $case,
			'eOperationEntered' => $eOperationEntered,
			'eOperationImported' => $import['cOperation']->first(),
			'isFec' => $isFec,
			'vatEntered' => self::getVatShown([$cOperationEntered]),
			'vatImported' => self::getVatShown(array_column($document['imports'], 'cOperation')),
			'isUnpaid' => $isCustomerOpen,
			'ePayment' => $ePayment,
			'vatPending' => self::getVatPending($document['imports']),
			'isImportPaid' => (self::getDebitAccounts($import['cOperation'])['money'] !== []),
			'isDeclared' => $isDeclared,
			'isDeclaredTwice' => ($isDeclared and array_any($document['imports'], fn(array $group) => self::isDeclared($group['cOperation'], $hashesDeclaredLate))),
			'reversal' => ($case === NULL) ? $reversal['lines'] : [],
		];

	}

	/**
	 * Le geste d'une vente dont le paiement, que l'écriture saisie a, n'est pas importé. Rapproché, il le sera, à la
	 * date de l'opération bancaire : la saisie est en trop, et si le mois est le même, sa TVA est remplacée au même taux dans la même
	 * période, déclarée ailleurs ou pas. Sinon la saisie garde l'encaissement et la TVA, et le règlement est à ignorer. Aucun geste quand un cahier de
	 * caisse a le paiement, quand l'encaissement manquerait, ou quand la TVA n'est pas celle qui attend au compte de l'import.
	 */
	private static function getPaymentGesture(\payment\Payment $ePayment, \Collection $cOperationEntered, array $entered, ?array $settlement, array $imports, array $hashesDeclaredLate): ?string {

		if(
			self::hasOtherLines($cOperationEntered) or
			$ePayment['cash']->notEmpty() or
			$ePayment['methodWallet']->notEmpty()
		) {
			return NULL;
		}

		$isVatPending = (self::getVatPending($imports) === $entered['vat']);

		if($ePayment['cashflow']->notEmpty()) {

			$isSameMonth = fn(string $date): bool => (substr($date, 0, 7) === substr($entered['date'], 0, 7));

			// Au compte de la TVA collectée dès la vente, elle est dans la période de la vente et non dans celle du paiement
			$isVatInMonth = (
				$isVatPending or (
					self::getVatCollected($imports) === $entered['vat'] and
					array_all($imports, fn(array $group) => $isSameMonth($group['date']))
				)
			);

			if(
				$settlement !== NULL or
				$ePayment['accountingIgnoredAt'] !== NULL or
				$isSameMonth($ePayment['cashflow']['date']) === FALSE or
				$isVatInMonth === FALSE or
				self::getAmountsByRate([$cOperationEntered]) !== self::getAmountsByRate(array_column($imports, 'cOperation')) or
				self::isDeclared($cOperationEntered, $hashesDeclaredLate) or
				$cOperationEntered->find(fn(\journal\Operation $e) => $e->getWriteRefusal() !== NULL)->notEmpty()
			) {
				return NULL;
			}

			return self::GESTURE_DELETE_PAYMENT;

		}

		// Sans TVA, la vente saisie et la vente importée resteraient toutes deux dans la base déclarée
		$isKept = (
			$isVatPending and
			$entered['eFinancialYear']->isAccrualEnabled() and
			$entered['eFinancialYear']->acceptAdd() and
			(self::getDebitAccounts($cOperationEntered)['money'] !== [] or $settlement !== NULL) and
			$entered['vat'] > 0.0 and
			self::getVatPending([$entered]) === 0.0 and
			self::isNotCounted($cOperationEntered, $hashesDeclaredLate) === FALSE
		);

		return $isKept ? self::GESTURE_KEEP_PAYMENT : NULL;

	}

	/**
	 * Une écriture saisie que personne n'a déclarée ne se garde que si elle est juste : dans l'exercice de la vente, aux montants de
	 * l'import, et avec une TVA que la prochaine déclaration peut encore prendre. L'import, lui, n'est pas déclaré.
	 */
	private static function isRightEntry(array $sale, \Collection $cOperationEntered, ?array $settlement, array $import, array $hashesDeclaredLate): bool {

		['document' => $document, 'entered' => $entered] = $sale;

		// Rattachée à une déclaration qui ne l'a pas comptée, aucune autre ne la prendra
		if($cOperationEntered->find(fn(\journal\Operation $e) => $e['vatDeclaration']->notEmpty())->notEmpty()) {
			return FALSE;
		}

		if(array_any($document['imports'], fn(array $group) => self::isDeclared($group['cOperation'], $hashesDeclaredLate))) {
			return FALSE;
		}

		if($entered['amountExcludingVat'] !== $import['amountExcludingVat'] or $entered['vat'] !== $import['vat']) {
			return FALSE;
		}

		if($entered['eFinancialYear']->isAccrualEnabled()) {
			$dates = $document['dates'];
		} else if($settlement !== NULL) {
			$dates = [$settlement['date']];
		} else if($entered['eFinancialYear']->isCashReceipts() === FALSE and self::getDebitAccounts($cOperationEntered)['money'] === []) {
			$dates = array_column($document['imports'], 'date');
		} else {
			$dates = [$entered['date']];
		}

		return array_any($dates, fn(string $date) => $entered['eFinancialYear']['startDate'] <= $date and $date <= $entered['eFinancialYear']['endDate']);

	}

	/** À l'engagement, la TVA d'une vente pas encaissée : la saisie donnée baisserait une TVA que la déclaration n'a pas encore. */
	private static function isVatPending(array $imports): bool {
		return (self::getVatPending($imports) !== 0.0);
	}

	/** La TVA de la vente a attendu un paiement importé un autre mois : à la date de la vente, l'écriture donnée la retirerait d'un mois qui ne l'a pas. */
	private static function isVatCollectedLater(array $import, array $imports): bool {

		return (
			self::isVatPending([$import]) and
			self::isVatPending($imports) === FALSE and
			array_any($imports, fn(array $group) => substr($group['date'], 0, 7) !== substr($import['date'], 0, 7))
		);

	}

	/** La TVA que des écritures laissent au compte d'attente. */
	private static function getVatPending(array $groups): float {
		return self::getVatOnClass($groups, \account\AccountSetting::VAT_SELL_PENDING_CLASS);
	}

	/** La TVA que des écritures ont collectée. */
	private static function getVatCollected(array $groups): float {
		return self::getVatOnClass($groups, \account\AccountSetting::VAT_SELL_CLASS_PREFIX);
	}

	private static function getVatOnClass(array $groups, string $class): float {

		$vat = 0.0;

		foreach($groups as $group) {
			foreach($group['cOperation'] as $eOperation) {
				if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], $class)) {
					$vat += ($eOperation['type'] === \journal\Operation::CREDIT) ? $eOperation['amount'] : -$eOperation['amount'];
				}
			}
		}

		return round($vat, 2);

	}

	/**
	 * Le hors taxe et la TVA d'écritures, par taux. Une ligne de TVA prend le taux de la vente à laquelle elle est reliée, et reste à
	 * part quand elle ne l'est pas.
	 *
	 * @param \Collection[] $operations
	 * @return array<string, array{float, float}>
	 */
	private static function getAmountsByRate(array $operations): array {

		$rates = [];
		$amounts = [];

		foreach($operations as $cOperation) {
			foreach($cOperation as $eOperation) {
				$rates[$eOperation['id']] = number_format((float)$eOperation['vatRate'], 2);
			}
		}

		foreach($operations as $cOperation) {

			foreach($cOperation as $eOperation) {

				if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS)) {
					[$rate, $column] = [$rates[$eOperation['id']], 0];
				} else if(\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], self::VAT_CLASSES)) {
					[$rate, $column] = [$eOperation['operation']->empty() ? 'unlinked' : ($rates[$eOperation['operation']['id']] ?? 'unlinked'), 1];
				} else {
					continue;
				}

				$amounts[$rate] ??= [0.0, 0.0];
				$amounts[$rate][$column] = round($amounts[$rate][$column] + (($eOperation['type'] === \journal\Operation::CREDIT) ? $eOperation['amount'] : -$eOperation['amount']), 2);

			}

		}

		ksort($amounts);

		return $amounts;

	}

	/**
	 * La TVA d'écritures telle que l'écran la compare : ses taux et son montant.
	 *
	 * @param \Collection[] $operations
	 * @return array{rates: list<float>, amount: float}
	 */
	private static function getVatShown(array $operations): array {

		$rates = [];

		foreach($operations as $cOperation) {
			foreach($cOperation as $eOperation) {
				if((float)$eOperation['vatRate'] > 0.0 and \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS)) {
					$rates[] = (float)$eOperation['vatRate'];
				}
			}
		}

		$rates = array_values(array_unique($rates));
		rsort($rates);

		return [
			'rates' => $rates,
			'amount' => round(array_sum(array_map(fn(array $amounts): float => $amounts[1], self::getAmountsByRate($operations))), 2),
		];

	}

	/** @param string[] $accountsEntered Les comptes où la vente saisie a été encaissée, par l'écriture ou par celle de son paiement */
	private static function isMeansDifferent(array $accountsEntered, array $imports): bool {

		$getMeans = fn(array $accounts): array => array_values(array_unique(array_map(
			fn(string $account): string => \account\AccountLabelLib::isFromClass($account, \account\AccountSetting::CASH_ACCOUNT_CLASS) ? \account\AccountSetting::CASH_ACCOUNT_CLASS : \account\AccountSetting::BANK_ACCOUNT_CLASS,
			$accounts
		)));

		$entered = $getMeans($accountsEntered);
		$imported = $getMeans(array_merge(...array_map(fn(array $group) => self::getDebitAccounts($group['cOperation'])['money'], array_values($imports))));

		return ($entered !== [] and $imported !== [] and array_intersect($entered, $imported) === []);

	}

	/** L'écriture saisie enregistre autre chose que la vente et son encaissement : la supprimer l'emporterait, la garder ne suffit pas. */
	private static function hasOtherLines(\Collection $cOperationEntered): bool {

		return $cOperationEntered->find(fn(\journal\Operation $e) => (
			\account\AccountLabelLib::isFromClasses($e['accountLabel'], [\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS, ...self::VAT_CLASSES]) === FALSE and
			(
				$e['type'] === \journal\Operation::CREDIT or
				\account\AccountLabelLib::isFromClasses($e['accountLabel'], self::DEBIT_CLASSES) === FALSE
			)
		))->notEmpty();

	}

	/** Les comptes que l'écriture débite, du client et de l'argent reçu. */
	private static function getDebitAccounts(\Collection $cOperation): array {

		$accounts = ['customer' => [], 'money' => []];

		foreach($cOperation as $eOperation) {

			if($eOperation['type'] === \journal\Operation::CREDIT) {
				continue;
			}

			if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS)) {
				$accounts['customer'][] = $eOperation['accountLabel'];
			} else if(\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], [\account\AccountSetting::BANK_ACCOUNT_CLASS, \account\AccountSetting::CASH_ACCOUNT_CLASS])) {
				$accounts['money'][] = $eOperation['accountLabel'];
			}

		}

		return array_map(array_unique(...), $accounts);

	}

	/**
	 * La TVA de l'écriture est dans une déclaration. Une écriture créée après le dépôt a pu être rattachée par sa seule date,
	 * sans y être comptée (`MigrateLib::do210()`) : le rattachement ne prouve alors rien.
	 */
	private static function isDeclared(\Collection $cOperation, array $hashesDeclaredLate): bool {

		return $cOperation->find(fn(\journal\Operation $e) => (
			$e['vatRectifiedAt'] !== NULL or
			($e['vatDeclaration']->notEmpty() and self::isCreatedLate($e) === FALSE) or
			in_array($e['hash'], $hashesDeclaredLate, TRUE)
		))->notEmpty();

	}

	/** Rattachée à une déclaration sans y être comptée : ni celle-ci ni une suivante n'a sa TVA, que l'annuler ferait perdre. */
	private static function isNotCounted(\Collection $cOperation, array $hashesDeclaredLate): bool {

		return (
			$cOperation->find(fn(\journal\Operation $e) => $e['vatDeclaration']->notEmpty())->notEmpty() and
			self::isDeclared($cOperation, $hashesDeclaredLate) === FALSE
		);

	}

	private static function isCreatedLate(\journal\Operation $eOperation): bool {
		return ($eOperation['vatDeclaration']->notEmpty() and $eOperation['createdAt'] > $eOperation['vatDeclaration']['declaredAt']);
	}

	/**
	 * Les écritures créées après le dépôt de la déclaration qui les a, et que ses montants contiennent pourtant : une écriture
	 * supprimée puis enregistrée de nouveau. Le rattachement ne le prouve pas, une reprise l'ayant posé sur des écritures jamais
	 * déclarées : la base et la taxe de chaque taux doivent être justes avec elles, et ne plus l'être sans chacune.
	 *
	 * @param list<\journal\Operation> $operations
	 * @return string[]
	 */
	private static function getHashesDeclaredLate(\structure\Structure $eStructure, array $operations): array {

		$operationsLate = array_filter($operations, self::isCreatedLate(...));

		if($operationsLate === []) {
			return [];
		}

		$cDeclaration = \vat\Declaration::model()
			->select(['id', 'from', 'cerfa', 'cerfaYear', 'data', 'declaredAt'])
			->whereId('IN', array_values(array_unique(array_map(fn(\journal\Operation $e) => $e['vatDeclaration']['id'], $operationsLate))))
			->getCollection(index: 'id');

		$cOperation = \journal\Operation::model()
			->select(['id', 'hash', 'operation' => ['vatRate'], 'accountLabel', 'type', 'amount', 'vatRate', 'createdAt', 'vatDeclaration' => ['declaredAt']])
			->whereVatDeclaration('IN', $cDeclaration)
			->or(
				fn() => $this->whereAccountLabel('LIKE', \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS.'%'),
				fn() => $this->whereAccountLabel('LIKE', \account\AccountSetting::VAT_SELL_CLASS_PREFIX.'%'),
			)
			->getCollection();

		$hashes = [];

		foreach($cDeclaration as $eDeclaration) {
			$hashes = [...$hashes, ...self::getHashesDeclaredLateIn($eStructure, $eDeclaration, $cOperation->find(fn(\journal\Operation $e) => $e['vatDeclaration']->is($eDeclaration)))];
		}

		return $hashes;

	}

	private static function getHashesDeclaredLateIn(\structure\Structure $eStructure, \vat\Declaration $eDeclaration, \Collection $cOperation): array {

		$totals = [];
		$late = [];

		foreach($cOperation as $eOperation) {

			$isTax = \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_SELL_CLASS_PREFIX);
			$vatRate = $isTax ? ($eOperation['operation']->empty() ? 0.0 : $eOperation['operation']['vatRate']) : $eOperation['vatRate'];

			if($vatRate === 0.0 or $vatRate === NULL) {
				continue;
			}

			$column = $isTax ? 'tax' : 'base';
			$amount = ($eOperation['type'] === \journal\Operation::CREDIT) ? $eOperation['amount'] : -1 * $eOperation['amount'];

			$totals[(string)$vatRate][$column] = ($totals[(string)$vatRate][$column] ?? 0.0) + $amount;

			if(self::isCreatedLate($eOperation)) {
				$late[$eOperation['hash']][(string)$vatRate][$column] = ($late[$eOperation['hash']][(string)$vatRate][$column] ?? 0.0) + $amount;
			}

		}

		$fields = $eDeclaration->getCerfaClass()::getTaxRates($eStructure->getVatZone());

		// Les cases sont arrondies à l'euro, et la taxe l'est après la base
		$isDeposited = function(string $vatRate, float $base, float $tax) use($eDeclaration, $fields): bool {

			$field = $fields[$vatRate] ?? NULL;

			return (
				$field !== NULL and
				isset($eDeclaration['data'][$field], $eDeclaration['data'][$field.'-base']) and
				abs(round($base - (float)$eDeclaration['data'][$field.'-base'], 2)) <= 0.5 and
				abs(round($tax - (float)$eDeclaration['data'][$field], 2)) < \vat\CerfaLib::RATE_TAX_TOLERANCE
			);

		};

		return array_keys(array_filter($late, fn(array $rates) => array_all($rates, fn(array $amounts, string $vatRate) => (
			$isDeposited($vatRate, $totals[$vatRate]['base'] ?? 0.0, $totals[$vatRate]['tax'] ?? 0.0) and
			$isDeposited($vatRate, ($totals[$vatRate]['base'] ?? 0.0) - ($amounts['base'] ?? 0.0), ($totals[$vatRate]['tax'] ?? 0.0) - ($amounts['tax'] ?? 0.0)) === FALSE
		))));

	}

	/** Au même total, un autre taux : garder la saisie laisserait une TVA fausse. Une ligne arrondie à part peut changer d'un centime. */
	private static function isSameVat(array $entered, array $imports): bool {

		$lines = array_sum(array_map(fn(array $group) => count($group['amounts']), $imports));

		return ((int)round(abs($entered['vat'] - array_sum(array_column($imports, 'vat'))) * 100) <= $lines);

	}

	/** @param bool $isTotal Le total est exigé quand la structure garde sa saisie : l'écriture donnée laisserait la différence au compte en face */
	private static function isSameAmount(array $entered, array $import, bool $isTotal): bool {

		return (
			($isTotal === FALSE and $entered['amountExcludingVat'] === $import['amountExcludingVat']) or
			round($entered['amountExcludingVat'] + $entered['vat'], 2) === round($import['amountExcludingVat'] + $import['vat'], 2)
		);

	}

	/**
	 * L'écriture qui annule celle de l'import : une ligne hors taxe par compte de vente et par taux, au débit, et en face le
	 * compte qui garde un débit en trop : celui du client quand l'écriture saisie y est restée, sinon celui de l'encaissement
	 * importé. Le montant de TVA est celui de l'import, que le taux ne redonne pas toujours au centime : l'écriture ne serait pas
	 * équilibrée. Sans taux sur la vente, la déclaration ne baisserait pas.
	 *
	 * @param \Collection $cOperationDebit Les lignes de l'écriture qui a ce compte
	 * @param string[] $accounts Ce compte, seul quand l'écriture peut être donnée
	 * @return array{case: ?string, lines: list<array{eAccount: \account\Account, vatRate: ?float, type: string, amount: float, vat: float}>}
	 */
	private static function getReversal(array $import, \Collection $cOperationDebit, array $accounts): array {

		$sales = [];
		$vats = [];

		foreach($import['cOperation'] as $eOperation) {

			$sign = ($eOperation['type'] === \journal\Operation::CREDIT) ? 1 : -1;

			if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS)) {

				$eAccount = self::getAccount($eOperation, $import['eFinancialYear']);

				// La saisie prend la règle de TVA du compte : sans taxe et sous une autre règle, elle baisserait une base que l'import n'a pas
				if(
					(float)$eOperation['vatRate'] === 0.0 and
					$eOperation['vatRule'] !== \account\AccountLib::getVatRule(\structure\Structure::getConnected(), $eAccount, $import['eFinancialYear'], $eOperation['date'])
				) {
					return ['case' => self::CASE_LINES, 'lines' => []];
				}

				$key = $eOperation['accountLabel'].' '.$eOperation['vatRate'];
				$sales[$key] ??= ['eAccount' => $eAccount, 'vatRate' => $eOperation['vatRate'], 'type' => \journal\Operation::DEBIT, 'amount' => 0.0, 'ids' => []];
				$sales[$key]['amount'] = round($sales[$key]['amount'] + $sign * $eOperation['amount'], 2);
				$sales[$key]['ids'][] = $eOperation['id'];

			} else if(\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], self::VAT_CLASSES)) {

				if($eOperation['operation']->empty()) {
					return ['case' => self::CASE_LINES, 'lines' => []];
				}

				$vats[$eOperation['operation']['id']] = round(($vats[$eOperation['operation']['id']] ?? 0.0) + $sign * $eOperation['amount'], 2);

			} else if($sign === 1) {
				return ['case' => self::CASE_LINES, 'lines' => []];
			}

		}

		$lines = [];

		foreach($sales as $line) {

			$vat = round(array_sum(array_intersect_key($vats, array_flip($line['ids']))), 2);

			// Une remise à part, ou une TVA sans taux
			if($line['amount'] <= 0.0 or $vat < 0.0 or ($vat > 0.0 and (float)$line['vatRate'] === 0.0)) {
				return ['case' => self::CASE_LINES, 'lines' => []];
			}

			unset($line['ids']);
			$lines[] = $line + ['vat' => $vat];

		}

		// Le livre des recettes n'a pas de compte en face
		if($import['eFinancialYear']->isCashReceipts()) {
			return ['case' => NULL, 'lines' => $lines];
		}

		$debits = $import['cOperation']->find(fn(\journal\Operation $e) => $e['type'] === \journal\Operation::DEBIT);
		$amount = round($import['amountExcludingVat'] + $import['vat'], 2);

		if(count($accounts) !== 1 or $debits->count() !== 1 or $debits->first()['amount'] !== $amount) {
			return ['case' => self::CASE_LINES, 'lines' => []];
		}

		$eOperationDebit = $cOperationDebit->find(fn(\journal\Operation $e) => $e['accountLabel'] === array_first($accounts), limit: 1);

		$lines[] = ['eAccount' => self::getAccount($eOperationDebit, $import['eFinancialYear']), 'vatRate' => NULL, 'type' => \journal\Operation::CREDIT, 'amount' => $amount, 'vat' => 0.0];

		// Le plan de cet exercice n'a pas le compte
		if(array_any($lines, fn(array $line) => $line['eAccount']->empty())) {
			return ['case' => self::CASE_LINES, 'lines' => []];
		}

		return ['case' => NULL, 'lines' => $lines];

	}

	/**
	 * L'inverse d'un import dont le paiement est dans l'écriture saisie : la vente, la TVA qui attend et le client, compte par
	 * compte. La vente est hors champ de TVA, sa base étant déjà déclarée par l'écriture saisie.
	 *
	 * @param \financialYear\FinancialYear $eFinancialYear L'exercice du paiement, où l'écriture est à saisir
	 * @return array{case: ?string, lines: list<array{eAccount: \account\Account, vatRate: ?float, vatRule: ?string, type: string, amount: float, vat: float}>}
	 */
	private static function getPaymentReversal(array $import, \financialYear\FinancialYear $eFinancialYear): array {

		$lines = [];

		foreach($import['cOperation'] as $eOperation) {

			$isSale = \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS);
			$isDebit = ($isSale or \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_SELL_PENDING_CLASS));

			if($isDebit === FALSE and \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS) === FALSE) {
				return ['case' => self::CASE_LINES, 'lines' => []];
			}

			$lines[$eOperation['accountLabel']] ??= [
				'eAccount' => self::getAccount($eOperation, $eFinancialYear),
				'vatRate' => NULL,
				'vatRule' => $isSale ? \journal\Operation::VAT_HC : NULL,
				'type' => $isDebit ? \journal\Operation::DEBIT : \journal\Operation::CREDIT,
				'amount' => 0.0,
				'vat' => 0.0,
			];

			$sign = ($eOperation['type'] === $lines[$eOperation['accountLabel']]['type']) ? -1 : 1;
			$lines[$eOperation['accountLabel']]['amount'] = round($lines[$eOperation['accountLabel']]['amount'] + $sign * $eOperation['amount'], 2);

		}

		// Une remise à part, ou un compte que le plan de cet exercice n'a pas
		if(array_any($lines, fn(array $line) => $line['amount'] <= 0.0 or $line['eAccount']->empty())) {
			return ['case' => self::CASE_LINES, 'lines' => []];
		}

		// La vente, puis la TVA, puis le client
		usort($lines, fn(array $a, array $b) => [$b['vatRule'] !== NULL, $b['type'] === \journal\Operation::DEBIT] <=> [$a['vatRule'] !== NULL, $a['type'] === \journal\Operation::DEBIT]);

		return ['case' => NULL, 'lines' => $lines];

	}

	/** Le compte de la ligne à saisir, tel que le plan de l'exercice le nomme. */
	private static function getAccount(\journal\Operation $eOperation, \financialYear\FinancialYear $eFinancialYear): \account\Account {
		return $eOperation['account?']()->fetch(\structure\Structure::getConnected(), $eFinancialYear);
	}

	/**
	 * Pour les ventes saisies au compte du client, l'écriture saisie qui a soldé ce compte : un paiement ou une perte.
	 *
	 * @return array<string, array{date: string, accounts: string[], isLost: bool, isOtherBank: bool}> Sous l'empreinte de la vente saisie
	 */
	private static function getSettlements(array $sales, \Collection $cFinancialYear): array {

		$amounts = array_map(fn(array $sale) => round($sale['entered']['amountExcludingVat'] + $sale['entered']['vat'], 2), $sales);
		$isCustomer = fn(\journal\Operation $e): bool => \account\AccountLabelLib::isFromClass($e['accountLabel'], '41');

		$debits = array_map(
			fn(array $sale) => $sale['entered']['cOperation']->find(fn(\journal\Operation $e) => $isCustomer($e) and $e['type'] === \journal\Operation::DEBIT),
			$sales
		);

		if(array_all($debits, fn(\Collection $c) => $c->empty())) {
			return [];
		}

		$cOperationCredit = \journal\Operation::model()
			->select(['id', 'hash', 'accountLabel', 'thirdParty', 'date', 'amount', 'lettering', 'financialYear'])
			->whereFinancialYear('IN', $cFinancialYear)
			->whereIsOpening(FALSE)
			->whereAccountLabel('LIKE', '41%')
			->whereType(\journal\Operation::CREDIT)
			->where('RIGHT(hash, 1) IN ("'.implode('", "', self::HASH_LETTERS_ENTERED).'")')
			->sort(['date' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

		$hashesBySale = [];

		foreach($sales as $position => $sale) {

			$hash = $sale['entered']['hash'];

			foreach($debits[$position] as $eOperation) {

				$hashesBySale[$hash] = [...($hashesBySale[$hash] ?? []), ...$cOperationCredit->find(fn(\journal\Operation $e) => (
					$e['hash'] !== $hash and
					(
						($eOperation['lettering'] !== NULL and $e['lettering'] === $eOperation['lettering'] and $e['financialYear']->is($eOperation['financialYear'])) or
						(
							$e['date'] >= $eOperation['date'] and
							$e['amount'] === $amounts[$position] and
							(($e['thirdParty']->notEmpty() and $sale['entered']['eThirdParty']->notEmpty()) ? $e['thirdParty']->is($sale['entered']['eThirdParty']) : $e['accountLabel'] === $eOperation['accountLabel'])
						)
					)
				))->getColumn('hash')];

			}

		}

		$hashes = array_values(array_unique(array_merge(...array_values($hashesBySale))));

		if($hashes === []) {
			return [];
		}

		$cOperation = \journal\Operation::model()
			->select(['id', 'hash', 'accountLabel', 'date', 'type', 'amount', 'document', 'financialYear', 'thirdParty'])
			->whereHash('IN', $hashes)
			->whereFinancialYear('IN', $cFinancialYear)
			->getCollection();

		$groups = self::fillCashflows(self::getGroups($cOperation, $cFinancialYear));
		$settlements = [];

		foreach($sales as $sale) {

			foreach($hashesBySale[$sale['entered']['hash']] ?? [] as $hash) {

				$cOperationDebited = $groups[$hash]['cOperation']->find(fn(\journal\Operation $e) => $e['type'] === \journal\Operation::DEBIT);
				$isLost = $cOperationDebited->find(fn(\journal\Operation $e) => \account\AccountLabelLib::isFromClasses($e['accountLabel'], [\account\AccountSetting::CHARGE_BAD_DEBT_CLASS, \account\AccountSetting::CHARGE_RECEIVABLE_LOSS_ACCOUNT_CLASS]))->notEmpty();

				if($isLost === FALSE and self::getDebitAccounts($cOperationDebited)['money'] === []) {
					continue;
				}

				$cashflows = $groups[$hash]['cashflows'];
				$cashflowsImported = $sale['document']['cashflows'];

				$settlements[$sale['entered']['hash']] = [
					'date' => $groups[$hash]['date'],
					'accounts' => self::getDebitAccounts($cOperationDebited)['money'],
					'isLost' => $isLost,
					'isOtherBank' => (
						$cashflows !== [] and
						$cashflowsImported !== [] and
						array_intersect_key($cashflows, $cashflowsImported) === [] and
						self::isBankedTwice($cashflows, $cashflowsImported) === FALSE
					),
				];

				break;

			}

		}

		return $settlements;

	}

	/**
	 * Une vente déclarée deux fois est reprise par la prochaine déclaration, et une saisie pas déclarée y entre, sauf dans les
	 * périodes qui ne se corrigent que par une rectificative : celles d'avant un remboursement obtenu, et celles d'un exercice où
	 * l'écart passe le seuil.
	 */
	private static function fillRectification(array $sales, \Collection $cFinancialYear): array {

		$dates = array_filter(array_map(fn(array $sale) => match($sale['gesture']) {
			self::GESTURE_KEEP => $sale['isDeclaredTwice'] ? $sale['eOperationImported']['date'] : NULL,
			self::GESTURE_KEEP_FROZEN => $sale['eOperationEntered']['date'],
			self::GESTURE_KEEP_PAYMENT => $sale['isDeclared'] ? NULL : $sale['eOperationEntered']['date'],
			self::GESTURE_DELETE, self::GESTURE_DELETE_PAYMENT, self::GESTURE_ASK, NULL => NULL,
		}, $sales));

		if($dates === []) {
			return $sales;
		}

		$endDate = max($cFinancialYear->getColumn('endDate'));
		$eDeclaration = \vat\DeclarationLib::getLastDeclaredBefore('9999-12-31');

		if($eDeclaration->empty()) {
			return $sales;
		}

		$from = date('Y-m-d', strtotime($eDeclaration['to'].' + 1 day'));
		$ranges = \vat\VatLib::getSearchForPeriod($from, max($from, $endDate))->get('vatRectificationRanges');

		foreach($dates as $position => $date) {

			if(array_any($ranges, fn(array $range) => $range['from'] <= $date and $date <= $range['to'])) {
				$sales[$position] = ['gesture' => NULL, 'case' => self::CASE_RECTIFICATION, 'reversal' => []] + $sales[$position];
			}

		}

		return $sales;

	}

}
?>
