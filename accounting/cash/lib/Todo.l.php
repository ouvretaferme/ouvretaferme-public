<?php
namespace cash;

/**
 * La file « À traiter » d'un cahier relié : ce que le partenaire de paiement a vu et que le cahier ne
 * rend pas encore, et l'inverse. Trois sortes de lignes :
 * - les transactions en attente de rapprochement (`Transaction`), un versement portant sur sa ligne le mouvement
 *   bancaire qui lui répond ;
 * - les ventes réglées par le moyen du cahier sans transaction en face (`\payment\Payment`, suggestion
 *   de `SuggestionLib::getForSaleWithoutTransaction()`), et les règlements de vente de caisse que plusieurs
 *   transactions en attente peuvent payer ensemble (`getGroups()`), que `isSuggestion` sépare des précédents ;
 * - les virements du partenaire vus au relevé bancaire sans versement en face (`\bank\Cashflow`).
 *
 * Chaque ligne va dans le groupe du geste qui la fait sortir de la file, et n'y figure qu'une fois (décidé le
 * 2026-12-24).
 */
class TodoLib {

	// Les groupes de la file, dans leur ordre à l'écran
	const GROUP_CONFIRM = 'confirm';
	const GROUP_SALE = 'sale';
	const GROUP_ENTER = 'enter';
	const GROUP_ATTACH = 'attach';
	const GROUP_TAKEN = 'taken';
	const GROUP_CREDIT_NOTE = 'credit-note';
	const GROUP_TRANSACTIONS = 'transactions';
	const GROUP_PAYMENT = 'payment';
	const GROUP_IGNORE = 'ignore';
	const GROUP_WAIT = 'wait';

	const GROUPS = [
		self::GROUP_CONFIRM, self::GROUP_SALE, self::GROUP_ENTER, self::GROUP_ATTACH, self::GROUP_TAKEN,
		self::GROUP_CREDIT_NOTE, self::GROUP_TRANSACTIONS, self::GROUP_PAYMENT, self::GROUP_IGNORE, self::GROUP_WAIT,
	];

	// Ce que la tête du cahier et le titre du mois comptent (`countByGesture()`) : les lignes qui demandent un geste, et
	// celles qui n'attendent que la banque ou la clôture d'une caisse. Le détail par groupe est dans le panneau
	const HANDLE = 'handle';
	const WAIT = 'wait';

	const GESTURES = [self::HANDLE, self::WAIT];

	/**
	 * La file par groupe, chacun avec son nombre de lignes et celles qu'il montre.
	 *
	 * Enrichir une transaction (chercher ses règlements et documents candidats) coûte une série de requêtes par ligne,
	 * environ 32 ms : 5,6 s pour les 711 transactions du cahier le plus chargé du parc au 24/09/2026. Seules le sont
	 * celles dont le groupe en dépend (`fillTransactions()` dit lesquelles), jamais toutes celles qui attendent. Les
	 * autres se rangent sur leurs seules colonnes, et la fenêtre qu'une ligne ouvre lit le reste.
	 *
	 * Un groupe montre `CashSetting::TODO_PREVIEW` lignes (`cElement`), toutes s'il n'en cachait qu'une. `cElementMore`
	 * porte les autres, que « Afficher les autres » ajoute d'un coup.
	 *
	 * `$closeDate` compte les lignes datées jusqu'à la clôture proposée, sur les mêmes lignes que la file :
	 * la carte et les lignes que son lien ouvre ne peuvent donc pas annoncer deux nombres différents
	 * (décision A du 24/09/2026, toutes natures de ligne comprises).
	 *
	 * Le jour de la plus ancienne ligne de la file (`$todoFrom`, NULL si elle est vide) se lit sur ces mêmes lignes, ventes
	 * déjà proposées retirées : le bouton « Aller au prochain mois à valider » (`CashLib::getMonthNext()`) mène au mois
	 * que la file retient, celui où la tuile « À valider » dit qu'elle attend son traitement.
	 *
	 * Sur ces mêmes lignes, le cahier reçoit ce que la frise et le titre du mois disent :
	 * - `todoByMonth`, le nombre de lignes de chaque mois (`countByMonth()`), la file entière ;
	 * - `todoGesturesAll`, les lignes qui demandent un geste et celles qui attendent (`countByGesture()`), pour la tuile ;
	 * - `todoGestures`, les mêmes jusqu'à `$boundDate`, pour le bouton du mois, zéro partout sans borne ;
	 * - `todoHolding`, celles de `todoGestures` qui retiennent la validation (`getHolding()`) ;
	 * - `todoConfirm`, ce que « Confirmer les N » prend et laisse (`getConfirm()`) ;
	 * - `todoFaces`, si la colonne d'en face porte des ventes, des mouvements bancaires ou les deux.
	 *
	 * `$bound` coupe la file à `$boundDate`, après ces comptes : le panneau ouvert depuis le titre d'un mois ou une tuile
	 * ne montre que les lignes jusqu'à ce jour, celles en attente comprises, et ses gestes de masse ne portent que sur elles.
	 *
	 * @return array{0: array<string, array{count: int, cElement: \Collection, cElementMore: \Collection}>, 1: int, 2: int, 3: ?string}
	 * les groupes qui ont des lignes, puis $nTodo, $nTodoUntilClose et $todoFrom
	 */
	public static function getByRegister(Register $eRegister, \Collection $cSaleWithoutTransaction, \Collection $cCashflowWithoutCash, ?string $closeDate = NULL, ?string $boundDate = NULL, bool $bound = FALSE): array {

		// Aucun index sur l'état : celui du cahier borne la lecture, sans rien écarter quand la structure n'a qu'un cahier relié
		$cTransaction = Transaction::model()
			->select(['id', 'date', 'status', 'source', 'type', 'amount', 'partner', 'paymentExternalId', 'description'])
			->whereRegister($eRegister)
			->whereStatus(Transaction::WAITING)
			->getCollection(index: 'id');

		foreach($cTransaction as $eTransaction) {
			$eTransaction['register'] = $eRegister;
		}

		self::fillPayouts($cTransaction, $cCashflowWithoutCash);

		[$cSaleRemaining, $cPaymentGroup, $cTransactionConfirmable] = self::fillTransactions($eRegister, $cTransaction, $cSaleWithoutTransaction);

		$lines = [];

		foreach($cTransaction as $eTransaction) {
			// Les transactions qu'une vente groupe se rapprochent depuis la ligne de cette vente
			if($eTransaction['isGrouped'] === FALSE) {
				$lines[] = [$eTransaction['date'], $eTransaction, self::getTransactionGroup($eTransaction)];
			}
		}

		foreach($cSaleRemaining as $eSuggestion) {
			// Celle que plusieurs transactions paient tient leur place dans la file : elle compte le jour où elles attendent
			$lines[] = [$eSuggestion['isGroup'] ? $eSuggestion['groupDay'] : $eSuggestion['date'], $eSuggestion, self::getSaleGroup($eSuggestion)];
		}

		foreach($cPaymentGroup as $ePayment) {
			$lines[] = [$ePayment['groupDay'], $ePayment, self::GROUP_TRANSACTIONS];
		}

		foreach($cCashflowWithoutCash as $eCashflow) {
			// Un virement qui répond à un versement est sur la ligne de ce versement
			if($eCashflow['isPayout'] === FALSE) {
				$lines[] = [$eCashflow['date'], $eCashflow, self::GROUP_WAIT];
			}
		}

		// Un jour sans heure (vente, relevé bancaire) se range avant les transactions datées à la
		// seconde du même jour ; à date égale, l'ordre d'arrivée départage
		usort($lines, fn($line1, $line2) => strcmp($line1[0], $line2[0]));

		// Une transaction est datée à la seconde, une vente ou un relevé au jour : les bornes se comparent au jour
		$getUntil = fn(?string $until): array => ($until === NULL) ? [] : array_values(array_filter($lines, fn($line) => substr($line[0], 0, 10) <= $until));

		$nTodoUntilClose = count($getUntil($closeDate));
		$linesBound = $getUntil($boundDate);

		$eRegister['todoByMonth'] = self::countByMonth($lines);
		$eRegister['todoGestures'] = self::countByGesture($linesBound);
		$eRegister['todoGesturesAll'] = self::countByGesture($lines);
		$eRegister['todoHolding'] = self::countByGesture(self::getHolding($linesBound));

		// Les tuiles et le menu comptent toute la file, quelle que soit la borne du panneau ouvert
		$eRegister['todo'] = count($lines);

		if($bound) {
			$lines = $linesBound;
		}

		$eRegister['todoPayoutsRecent'] = count(array_filter($lines, fn($line) => ($line[1] instanceof Transaction and $line[1]->isPayoutAwaited())));
		$eRegister['payoutBank'] = self::getPayoutBank(\structure\Structure::getConnected(), $eRegister['todoPayoutsRecent']);
		$eRegister['todoConfirm'] = self::getConfirm($lines, $cTransactionConfirmable, $bound ? $boundDate : NULL);
		$eRegister['todoFaces'] = [
			'bank' => array_any($lines, fn($line) => self::isBank($line[1])),
			'sale' => array_any($lines, fn($line) => self::isBank($line[1]) === FALSE),
		];

		return [
			self::cutGroups($lines),
			count($lines),
			$nTodoUntilClose,
			($lines === []) ? NULL : substr($lines[0][0], 0, 10)
		];

	}

	/**
	 * Range les lignes par groupe, dans l'ordre de `GROUPS`, et coupe chacun à ce qu'il montre. Un groupe sans ligne n'a
	 * pas de clé.
	 *
	 * @param array $lines [date, élément, groupe], triées
	 */
	private static function cutGroups(array $lines): array {

		$elements = [];

		foreach($lines as [, $eElement, $group]) {
			$elements[$group][] = $eElement;
		}

		$groups = [];

		foreach(self::GROUPS as $group) {

			if(array_key_exists($group, $elements) === FALSE) {
				continue;
			}

			$count = count($elements[$group]);
			// Le lien vers une seule ligne de plus prendrait la place de cette ligne
			$preview = ($count <= CashSetting::TODO_PREVIEW + 1) ? $count : CashSetting::TODO_PREVIEW;

			$groups[$group] = [
				'count' => $count,
				'cElement' => new \Collection(array_slice($elements[$group], 0, $preview)),
				'cElementMore' => new \Collection(array_slice($elements[$group], $preview)),
			];

		}

		return $groups;

	}

	/**
	 * Ce que « Confirmer les N » prend des lignes montrées, et pourquoi il laisse les autres propositions, que sa
	 * confirmation dit (`TransactionLib::getProposedExclusive()`) :
	 * - `count`, les transactions qu'il rapproche, et `gaps`, leurs écarts non nuls ;
	 * - `shared`, celles dont la vente est aussi proposée à une autre ;
	 * - `beyond`, celles dont l'écart dépasse le maximum, que le livre des recettes confirme une à une ;
	 * - `canceled`, celles dont un rapprochement a déjà été annulé ;
	 * - `until`, la borne du panneau, NULL quand il montre toute la file.
	 *
	 * @param array $lines [date, élément, groupe]
	 */
	private static function getConfirm(array $lines, \Collection $cTransactionConfirmable, ?string $until): array {

		$confirm = ['count' => 0, 'gaps' => [], 'shared' => 0, 'beyond' => 0, 'canceled' => 0, 'until' => $until];

		foreach($lines as [, $eTransaction, $group]) {

			if($group !== self::GROUP_CONFIRM) {
				continue;
			}

			if($cTransactionConfirmable->offsetExists($eTransaction['id'])) {

				$confirm['count']++;

				if($eTransaction['ePaymentFace']['gap'] !== 0.0) {
					$confirm['gaps'][] = $eTransaction['ePaymentFace']['gap'];
				}

			} else if($eTransaction['proposals'] > 1) {
				$confirm['shared']++;
			} else if($eTransaction['ePaymentFace']['gapBeyond']) {
				$confirm['beyond']++;
			} else {
				$confirm['canceled']++;
			}

		}

		return $confirm;

	}

	/** La colonne d'en face de cette ligne porte-t-elle un mouvement bancaire, et non une vente ? */
	private static function isBank(\Element $eElement): bool {
		return ($eElement instanceof \bank\Cashflow or ($eElement instanceof Transaction and $eElement->isPayout()));
	}

	/**
	 * Pose sur chaque transaction en attente ce qui décide de son groupe et de son texte :
	 * - `ePaymentFace`, le règlement qui lui est proposé, et `proposals`, le nombre de transactions à qui il l'est ;
	 * - `eSaleWaitingCreditNote`, la vente dont un remboursement attend l'avoir ;
	 * - `ePaymentMarketOpen`, le règlement d'une caisse enregistreuse encore ouverte qui l'attend ;
	 * - `reconciliable`, si un rapprochement manuel a quelque chose à lui proposer, et `reconciliablePartial`, si c'est
	 *   seulement en paiement partiel ;
	 * - `salesSameDay`, les ventes de son jour entre lesquelles choisir : celles payées en ligne sans transaction, et celles
	 *   dont le règlement a son montant, payées en ligne ou par carte. Pour un remboursement, les seuls avoirs de son montant ;
	 * - `isGrouped`, si elle se rapproche avec d'autres depuis la ligne d'une vente.
	 *
	 * Seules s'enrichissent celles qui peuvent recevoir une proposition (`TransactionLib::getProposableIds()`, qui
	 * comprend celles d'une caisse enregistreuse ouverte), celles qui font face à une vente de la file, les
	 * remboursements, puis celles d'un jour où une vente reste sans transaction. Les autres n'ont pas de vente ce jour.
	 *
	 * @return array{0: \Collection, 1: \Collection, 2: \Collection} les ventes sans transaction qui restent, les règlements
	 * que plusieurs transactions paient ensemble et qui n'ont pas déjà leur ligne, et les transactions que « Confirmer
	 * les N » prend, par leur identifiant
	 */
	private static function fillTransactions(Register $eRegister, \Collection $cTransaction, \Collection $cSaleWithoutTransaction): array {

		$refunds = $cTransaction->find(fn($eTransaction) => $eTransaction->isRefund())->getIds();

		$cTransactionEnriched = self::enrich($eRegister, array_values(array_unique([
			...self::getProposalCandidates($eRegister, $cSaleWithoutTransaction),
			...TransactionLib::getProposableIds($eRegister),
			...$refunds,
		])));

		$proposals = [];

		foreach($cTransactionEnriched as $eTransaction) {

			$ePaymentFace = self::getProposed($eTransaction);

			if($ePaymentFace->notEmpty()) {
				$proposals[$ePaymentFace['id']] = ($proposals[$ePaymentFace['id']] ?? 0) + 1;
			}

		}

		// R2 : une vente proposée à une transaction en attente n'est pas une vente sans transaction, elle
		// est déjà dans la file, en face de sa transaction
		$cSaleRemaining = $cSaleWithoutTransaction->find(fn($eSuggestion) => array_key_exists($eSuggestion['reference'], $proposals) === FALSE);

		self::fillSales($eRegister, $cSaleRemaining, $cTransactionEnriched);

		$transactionsProposed = $cTransactionEnriched
			->find(fn($eTransaction) => self::getProposed($eTransaction)->notEmpty())
			->getIds();

		$cPaymentGroup = self::getGroups($eRegister, $cTransaction, $cSaleRemaining, array_keys($proposals), $transactionsProposed);

		$paymentsByDay = [];
		$transactionsGrouped = [];

		foreach($cSaleRemaining as $eSuggestion) {

			$paymentsByDay[substr($eSuggestion['date'], 0, 10)][] = $eSuggestion['reference'];

			if($eSuggestion['isGroup']) {
				$transactionsGrouped = array_merge($transactionsGrouped, $eSuggestion['groupTransactions']);
			}

		}

		foreach($cPaymentGroup as $ePayment) {
			$transactionsGrouped = array_merge($transactionsGrouped, $ePayment['groupTransactions']);
		}

		$cTransactionSameDay = $cTransaction->find(fn($eTransaction) => (
			$eTransaction->isFundsMovement() === FALSE and
			array_key_exists(substr($eTransaction['date'], 0, 10), $paymentsByDay) and
			$cTransactionEnriched->offsetExists($eTransaction['id']) === FALSE and
			in_array($eTransaction['id'], $transactionsGrouped, TRUE) === FALSE
		));

		$cTransactionConfirmable = new \Collection();

		foreach(TransactionLib::getConfirmableAmong($eRegister, $cTransactionEnriched) as $eTransaction) {
			$cTransactionConfirmable[$eTransaction['id']] = $eTransaction;
		}

		$cTransactionEnriched->mergeCollection(self::enrich($eRegister, $cTransactionSameDay->getIds()), reindex: FALSE);

		foreach($cTransaction as $eTransaction) {

			$eTransaction['ePaymentFace'] = new \payment\Payment();
			$eTransaction['eSaleWaitingCreditNote'] = new \selling\Sale();
			$eTransaction['ePaymentMarketOpen'] = new \payment\Payment();
			$eTransaction['ePaymentMemorized'] = new \payment\Payment();
			$eTransaction['proposals'] = 0;
			$eTransaction['reconciliable'] = FALSE;
			$eTransaction['reconciliablePartial'] = FALSE;
			$eTransaction['salesSameDay'] = 0;
			$eTransaction['isGrouped'] = in_array($eTransaction['id'], $transactionsGrouped, TRUE);

			// Rien à lui chercher (plus haut), ou un import ou un autre onglet l'a rapprochée entre les deux lectures
			if($cTransactionEnriched->offsetExists($eTransaction['id']) === FALSE) {
				continue;
			}

			$eTransactionEnriched = $cTransactionEnriched[$eTransaction['id']];

			$eTransaction['ePaymentFace'] = self::getProposed($eTransactionEnriched);
			$eTransaction['eSaleWaitingCreditNote'] = $eTransactionEnriched['eSaleWaitingCreditNote'];
			$eTransaction['reconciliable'] = $eTransactionEnriched['reconciliable'];
			$eTransaction['reconciliablePartial'] = $eTransactionEnriched['reconciliablePartial'];

			$eTransaction['ePaymentMemorized'] = $eTransactionEnriched['ePaymentMemorized'];

			$day = substr($eTransaction['date'], 0, 10);
			$paymentsCandidate = $eTransactionEnriched['cPaymentCandidate']
				->find(fn($ePayment) => in_array($day, TransactionLib::getPaymentDays($ePayment), TRUE))
				->getIds();

			$eTransaction['salesSameDay'] = count(array_unique([
				...$paymentsCandidate,
				...($eTransaction->isRefund() ? [] : ($paymentsByDay[$day] ?? [])),
			]));

			if($eTransactionEnriched['ePaymentMemorized']->notEmpty() and $eTransactionEnriched['ePaymentMemorized']['isMarketOpen']) {
				$eTransaction['ePaymentMarketOpen'] = $eTransactionEnriched['ePaymentMemorized'];
			}

			if($eTransaction['ePaymentFace']->notEmpty()) {
				$eTransaction['proposals'] = $proposals[$eTransaction['ePaymentFace']['id']];
				// Une proposition s'écrit à la date de sa transaction, dont le régime décide de son écart (`getTransactionGroup()`)
				$eTransaction['isCashReceipts'] = RegisterLib::isCashReceiptsByDate($eRegister, substr($eTransaction['date'], 0, 10));
			}

		}

		return [$cSaleRemaining, $cPaymentGroup, $cTransactionConfirmable];

	}

	/**
	 * Met face à face les versements en attente et les mouvements bancaires que le rapprochement leur trouve sans en avoir
	 * pris aucun, parce que plusieurs conviennent ou que le seul candidat ne se prend pas d'office :
	 * - `cCashflowPayout`, les mouvements qui répondent à chaque transaction, aucun hors d'un versement ;
	 * - `cCashflowTaken`, ceux qui lui répondraient si la banque ne les avait pas déjà traités ;
	 * - `isPayout`, si un virement de la file répond à l'un de ces versements, traité ou non.
	 */
	private static function fillPayouts(\Collection $cTransaction, \Collection $cCashflow): void {

		foreach($cCashflow as $eCashflow) {
			$eCashflow['isPayout'] = FALSE;
		}

		$cashflowsByPayout = TransactionLib::getCashflowsByPayouts($cTransaction);

		foreach($cTransaction as $eTransaction) {

			$eTransaction['cCashflowPayout'] = $cashflowsByPayout[$eTransaction['id']]['free'] ?? new \Collection();
			$eTransaction['cCashflowTaken'] = $cashflowsByPayout[$eTransaction['id']]['taken'] ?? new \Collection();

			foreach(new \Collection()->mergeCollection($eTransaction['cCashflowPayout'])->mergeCollection($eTransaction['cCashflowTaken']) as $eCashflowPayout) {

				$eCashflow = $cCashflow->find(fn($eCashflow) => $eCashflow->is($eCashflowPayout), limit: 1, clone: FALSE, default: new \bank\Cashflow());

				if($eCashflow->notEmpty()) {
					$eCashflow['isPayout'] = TRUE;
				}

			}

		}

	}

	// Ce que la file propose pour aller chercher en banque un versement récent (`getPayoutBank()`)
	const BANK_REFRESH = 'refresh';
	const BANK_RECONNECT = 'reconnect';
	const BANK_IMPORT = 'import';

	/**
	 * Le geste qui rapporte de la banque le mouvement d'un versement récent, et les comptes qu'il touche, tous et non
	 * un seul : le rapprochement cherche le mouvement sur chaque compte (`TransactionLib::getCashflowsToReconciliate()`).
	 * - BANK_REFRESH : les comptes actifs connectés à la banque dont la connexion répond, aux conditions du bouton
	 *   « Actualiser » de la banque (`\account\HeaderUi::getMoreItems()`), chacun avec sa dernière synchronisation ;
	 * - BANK_RECONNECT : sans compte qui réponde, les comptes connectés dont l'accès est à renouveler ou qui ne
	 *   répondent plus, comme l'écran des opérations (`\bank\CashflowUi::getConnection()`) ;
	 * - BANK_IMPORT : sans connexion, les comptes actifs, dont un relevé s'importe.
	 *
	 * `action` est NULL sans versement récent, sans compte actif, et pour qui ne gère pas la comptabilité. Rien ne
	 * s'actualise à l'ouverture de la file, chaque actualisation interrogeant la banque (décidé le 2026-12-08).
	 *
	 * @return array{action: ?string, cBankAccount: \Collection}
	 */
	public static function getPayoutBank(\structure\Structure $eStructure, int $payouts): array {

		$none = ['action' => NULL, 'cBankAccount' => new \Collection()];

		if(
			$payouts === 0 or
			$eStructure->canManageAccounting() === FALSE
		) {
			return $none;
		}

		// Sans index sur le statut : une structure tient quelques comptes bancaires, la lecture balaie la table entière sans coût
		$cBankAccount = \bank\BankAccount::model()
			->select(\bank\BankAccount::getSelection())
			->whereStatus(\bank\BankAccount::ACTIVE)
			->sort(['accountNumber' => SORT_ASC])
			->getCollection(index: 'id');

		if($cBankAccount->empty()) {
			return $none;
		}

		if(
			\bank\AggregatorLib::exists() and
			$eStructure->conf(\structure\Feature::class)['hasEnableBanking']
		) {

			$cBankAccountConnected = $cBankAccount->find(fn($eBankAccount) => $eBankAccount->acceptRefreshEnableBanking());

			foreach($cBankAccountConnected as $eBankAccount) {
				// Une ligne par synchronisation, lue une fois par compte connecté, sans index sur `account` : une structure en connecte un ou deux
				\bank\ImportLib::fillConnection($eBankAccount);
			}

			$cBankAccountRefresh = $cBankAccountConnected->find(fn($eBankAccount) => ($eBankAccount['isEnableBankingAccessValid'] and $eBankAccount['isEnableBankingMute'] === FALSE));

			if($cBankAccountRefresh->notEmpty()) {
				return ['action' => self::BANK_REFRESH, 'cBankAccount' => $cBankAccountRefresh];
			}

			if($cBankAccountConnected->notEmpty()) {
				return ['action' => self::BANK_RECONNECT, 'cBankAccount' => $cBankAccountConnected];
			}

		}

		return ['action' => self::BANK_IMPORT, 'cBankAccount' => $cBankAccount];

	}

	/**
	 * Les lignes de la file par mois, `['2026-11' => 4]`. Un mois sans ligne n'a pas de clé.
	 *
	 * @param array $lines [date, élément, groupe] de la file
	 */
	public static function countByMonth(array $lines): array {

		$counts = [];

		foreach($lines as [$date]) {

			$month = substr($date, 0, 7);

			if(array_key_exists($month, $counts) === FALSE) {
				$counts[$month] = 0;
			}

			$counts[$month]++;

		}

		return $counts;

	}

	/**
	 * Les lignes de la file qui demandent un geste et celles qui attendent, les deux clés de `GESTURES` présentes, zéro compris.
	 *
	 * @param array $lines [date, élément, groupe] de la file
	 */
	public static function countByGesture(array $lines): array {

		$counts = array_fill_keys(self::GESTURES, 0);

		foreach($lines as [, , $group]) {
			$counts[($group === self::GROUP_WAIT) ? self::WAIT : self::HANDLE]++;
		}

		return $counts;

	}

	/**
	 * Les lignes qui retiennent la validation : une transaction ou un virement qui n'est pas au cahier. Une vente sans
	 * transaction n'en retient aucune, sauf celle que plusieurs transactions paient, dont elle tient la place dans la file.
	 *
	 * @param array $lines [date, élément, groupe] de la file
	 */
	public static function getHolding(array $lines): array {

		return array_filter($lines, fn($line) => ($line[1] instanceof \payment\Payment === FALSE or $line[1]['isGroup']));

	}

	/**
	 * Le groupe d'une transaction en attente, une fois `fillPayouts()` et `fillTransactions()` passés :
	 * - un versement se rattache à son mouvement bancaire, tout de suite s'il en a un de libre et passé
	 *   `CashSetting::PAYOUT_BANK_DAYS` jours sinon ; d'ici là il attend. Un mouvement que la banque a déjà traité se libère
	 *   d'abord, sauf aux virements internes, que la saisie solde. Le Compte pro, lui, ne passe pas toujours par une banque
	 *   suivie : son remboursement se saisit une fois ce délai passé ;
	 * - un transfert, des frais, un litige, un mouvement non reconnu se saisissent ;
	 * - un remboursement qui attend un avoir le crée ;
	 * - un paiement se confirme si une vente lui est proposée, se choisit parmi celles du jour si le rapprochement en a une
	 *   à proposer ou s'il est promis à un règlement, qu'il ne peut pas quitter (`Transaction::acceptCreateCash()`), se
	 *   saisit sinon. Un écart au-delà du maximum demande de choisir, sauf au livre des recettes, où il va en
	 *   recette ou en dépense comme les autres (`AccountLib::getGapAccountNumber()`) ;
	 * - celui d'une caisse enregistreuse ouverte attend sa clôture, celui dont le règlement n'a pas son montant l'attend.
	 */
	private static function getTransactionGroup(Transaction $eTransaction): string {

		if($eTransaction->isPayout()) {

			if($eTransaction->hasPayoutCashflows()) {
				return self::GROUP_ATTACH;
			} else if($eTransaction->hasPayoutTaken()) {
				return $eTransaction['cCashflowTaken']->contains(fn($eCashflow) => $eCashflow['taken']['gesture'] !== TransactionLib::TAKEN_TRANSFER) ? self::GROUP_TAKEN : self::GROUP_ENTER;
			} else if($eTransaction->isPayoutAwaited()) {
				return self::GROUP_WAIT;
			} else {
				return $eTransaction->isPaidByAccount() ? self::GROUP_ENTER : self::GROUP_ATTACH;
			}

		}

		if($eTransaction->isFundsMovement()) {
			return self::GROUP_ENTER;
		}

		if(
			$eTransaction['ePaymentMarketOpen']->notEmpty() or
			($eTransaction['ePaymentMemorized']->notEmpty() and $eTransaction['ePaymentMemorized']['isAmountAwaited'])
		) {
			return self::GROUP_WAIT;
		}

		if($eTransaction['eSaleWaitingCreditNote']->notEmpty()) {
			return self::GROUP_CREDIT_NOTE;
		}

		if($eTransaction['ePaymentFace']->notEmpty()) {
			return ($eTransaction['ePaymentFace']['gapBeyond'] and $eTransaction['isCashReceipts'] === FALSE) ? self::GROUP_SALE : self::GROUP_CONFIRM;
		}

		return (
			$eTransaction['reconciliable'] and
			($eTransaction['salesSameDay'] > 0 or $eTransaction['ePaymentMemorized']->notEmpty())
		) ? self::GROUP_SALE : self::GROUP_ENTER;

	}

	/**
	 * Le groupe d'une vente sans transaction (`fillSales()`), du plus sûr au plus incertain : une vente d'avant la liaison
	 * n'a rien à attendre, une transaction en attente qui l'accepte se choisit, avant même une transaction jumelle déjà
	 * prise, puisque ce choix règle la vente d'un geste (décidé le 25/09), puis la jumelle se vérifie. Plusieurs transactions
	 * du jour peuvent encore la payer ensemble, et sinon c'est le règlement qu'il faut revoir.
	 */
	private static function getSaleGroup(\payment\Payment $eSuggestion): string {

		if($eSuggestion['isBeforePartner']) {
			return self::GROUP_IGNORE;
		} else if($eSuggestion['nTransactionFacing'] > 0 or $eSuggestion['isGroup']) {
			return self::GROUP_TRANSACTIONS;
		} else {
			return self::GROUP_PAYMENT;
		}

	}

	/**
	 * Les règlements de vente de caisse que plusieurs transactions en attente peuvent payer ensemble
	 * (`TransactionLib::getGroupPaymentsByDays()`), chacun une ligne de la file, qui ouvre le rapprochement de ces
	 * transactions. Un règlement que la file porte déjà comme vente sans transaction n'a pas de seconde ligne : sa
	 * ligne reçoit la transaction qui ouvre la fenêtre. Chaque vente sans transaction porte donc `eTransactionGroup`,
	 * vide quand aucun groupe ne la paie, et `isSuggestion` sépare les deux sortes de lignes. `isGroup` dit si la ligne
	 * ouvre le groupe : une vente à qui une seule transaction répond, ou dont la jumelle est déjà rapprochée, a mieux à faire.
	 *
	 * Un règlement déjà proposé en face d'une transaction (`$paymentsProposed`) n'a pas de ligne, comme la vente sans
	 * transaction qu'il retire de la file (R2), et les transactions qui ont déjà leur vente (`$transactionsProposed`) ne
	 * se comptent pas dans un groupe : elles gardent leur ligne.
	 *
	 * @param int[] $paymentsProposed
	 * @param int[] $transactionsProposed
	 * @return \Collection les règlements qui n'ont pas déjà leur ligne
	 */
	private static function getGroups(Register $eRegister, \Collection $cTransaction, \Collection $cSaleWithoutTransaction, array $paymentsProposed, array $transactionsProposed): \Collection {

		$days = [];

		foreach($cTransaction as $eTransaction) {
			if($eTransaction->acceptReconciliateGroup()) {
				$days[] = substr($eTransaction['date'], 0, 10);
			}
		}

		$cPaymentGroup = TransactionLib::getGroupPaymentsByDays($eRegister, $days, $transactionsProposed)
			->find(fn($ePayment) => in_array($ePayment['id'], $paymentsProposed, TRUE) === FALSE);

		foreach($cSaleWithoutTransaction as $eSuggestion) {

			$eSuggestion['isSuggestion'] = TRUE;
			$eSuggestion['isGroup'] = FALSE;
			$eSuggestion['eTransactionGroup'] = new Transaction();

			if($cPaymentGroup->offsetExists($eSuggestion['reference'])) {

				$ePaymentGroup = $cPaymentGroup[$eSuggestion['reference']];

				$eSuggestion['eTransactionGroup'] = $ePaymentGroup['eTransactionGroup'];
				$eSuggestion['groupTransactions'] = $ePaymentGroup['groupTransactions'];
				$eSuggestion['groupDay'] = $ePaymentGroup['groupDay'];
				$eSuggestion['isGroup'] = (
					$eSuggestion['isBeforePartner'] === FALSE and
					$eSuggestion['nTransactionFacing'] === 0 and
					$eSuggestion['ePaymentReconciled']->empty()
				);

				$cPaymentGroup->offsetUnset($eSuggestion['reference']);

			}

		}

		foreach($cPaymentGroup as $ePayment) {
			$ePayment['isSuggestion'] = FALSE;
			$ePayment['isGroup'] = TRUE;
		}

		return $cPaymentGroup;

	}

	/**
	 * Les transactions en attente qui peuvent recevoir l'une des ventes données, enrichies comme la file les montre :
	 * chacune porte ses règlements candidats (`cPaymentCandidate`), ceux-là mêmes que le rapprochement manuel
	 * acceptera. La file et le panneau « Choisir la transaction » passent tous deux par ici, pour que le nombre
	 * annoncé sur une vente et la liste du panneau ne puissent pas diverger.
	 */
	public static function getFacing(Register $eRegister, \Collection $cSaleWithoutTransaction): \Collection {

		return self::enrich($eRegister, self::getProposalCandidates($eRegister, $cSaleWithoutTransaction));

	}

	/**
	 * « Choisir la transaction » depuis une vente de la file : la vente telle que la file la lit, et les transactions
	 * en attente qui acceptent son règlement, chacune avec l'écart qu'elle laisserait. Un règlement que la file ne
	 * porte plus (rapproché, écarté depuis un autre onglet) n'a aucune transaction à proposer, ni un cahier sans solde
	 * initial, qui n'a pas encore de file.
	 *
	 * @return array [\payment\Payment $eSuggestion, \Collection $cTransaction]
	 */
	public static function getFacingByPayment(Register $eRegister, \payment\Payment $ePayment): array {

		$eCashInitial = CashLib::getInitialByRegister($eRegister);

		if($eCashInitial->empty()) {
			return [new \payment\Payment(), new \Collection()];
		}

		$eSuggestion = SuggestionLib::getForSaleWithoutTransaction($eRegister, $eCashInitial['date'], $eRegister['closedAt'])
			->find(fn($eSuggestion) => $eSuggestion['reference'] === $ePayment['id'], limit: 1, default: new \payment\Payment());

		if($eSuggestion->empty()) {
			return [new \payment\Payment(), new \Collection()];
		}

		$amount = self::getSignedAmount($eSuggestion);
		$gapMax = (float)\structure\Structure::getConnected()->conf(\account\Configuration::class)['reconciliationDifferenceAmountMax'];

		$gapFacing = TransactionLib::getManualGapMax($eRegister->getPartner(), $eRegister['paymentMethod']);

		$cTransaction = self::getFacing($eRegister, new \Collection([$eSuggestion]))
			->find(fn($eTransaction) => self::isFacing($eTransaction, $eSuggestion, $gapFacing));

		foreach($cTransaction as $eTransaction) {
			$eTransaction['gap'] = round($eTransaction->getSignedAmount() - $amount, 2);
			$eTransaction['gapBeyond'] = (abs($eTransaction['gap']) > $gapMax);
		}

		return [$eSuggestion, $cTransaction->sort('date')];

	}

	/**
	 * Les autres transactions en attente à qui la file propose le même règlement (`proposals` de la ligne, moins celle-ci).
	 * Lu sur les propositions et non sur les ventes sans transaction, qui n'ont ni les ventes en carte d'un cahier Stripe,
	 * ni celles réglées depuis le dernier import. Le règlement d'une facture sans vente n'est proposé à aucune.
	 */
	public static function countProposedElsewhere(Transaction $e, \payment\Payment $ePayment): int {

		if($ePayment['sale']->empty()) {
			return 0;
		}

		$ePayment->expects(['paidAt', 'amountIncludingVat', 'sale' => ['deliveredAt']]);

		$eSuggestion = new \payment\Payment([
			'reference' => $ePayment['id'],
			'date' => $ePayment['paidAt'] ?? $ePayment['sale']['deliveredAt'],
			'sale' => $ePayment['sale'],
			'amountIncludingVat' => abs($ePayment['amountIncludingVat']),
		]);

		return self::enrich($e['register'], self::getProposalCandidates($e['register'], new \Collection([$eSuggestion])))
			->find(fn($eTransaction) => $eTransaction->is($e) === FALSE and self::getProposed($eTransaction)->is($ePayment))
			->count();

	}

	/**
	 * La vente qu'une fenêtre de la file ouvre, telle que la file la lit, écartée comprise (`isIgnored`). Vide quand elle n'y
	 * est plus, rapprochée ou corrigée entre-temps, et sur un cahier sans solde initial, qui n'a pas de file.
	 */
	public static function getSale(Register $eRegister, \payment\Payment $ePayment): \payment\Payment {

		$eCashInitial = CashLib::getInitialByRegister($eRegister);

		if($eCashInitial->empty()) {
			return new \payment\Payment();
		}

		foreach([\payment\Payment::WAITING, \payment\Payment::IGNORED] as $cashStatus) {

			$eSuggestion = SuggestionLib::getForSaleWithoutTransaction($eRegister, $eCashInitial['date'], $eRegister['closedAt'], $cashStatus)
				->find(fn($eSuggestion) => $eSuggestion['reference'] === $ePayment['id'], limit: 1, default: new \payment\Payment());

			if($eSuggestion->notEmpty()) {

				self::fillSales($eRegister, new \Collection([$eSuggestion]), new \Collection());

				$eSuggestion['isIgnored'] = ($cashStatus === \payment\Payment::IGNORED);

				return $eSuggestion;

			}

		}

		return new \payment\Payment();

	}

	/**
	 * Ce que la ligne d'une vente sans transaction dit d'elle (planche 1, section 6, lignes 8 à 11) :
	 * - `isBeforePartner` : la vente précède le début de la liaison (`partnerFrom`), aucune transaction ne peut donc
	 *   lui répondre ;
	 * - `eTransactionReconciled`, `ePaymentReconciled`, `eCashReconciled` : une transaction du même jour et du même
	 *   montant, déjà rapprochée d'un autre règlement, et sa ligne au cahier si elle y est déjà écrite
	 *   (`TransactionLib::importInCash()` peut ne passer que plus tard) ;
	 * - `nTransactionFacing` : les transactions en attente qui acceptent ce règlement et lui font face (`isFacing()`),
	 *   celles-là mêmes que le panneau « Choisir la transaction » liste.
	 * Trois lectures, jamais une par ligne : les transactions rapprochées, leurs règlements dans la base commune,
	 * puis leurs lignes au cahier.
	 */
	private static function fillSales(Register $eRegister, \Collection $cSale, \Collection $cTransactionFacing): void {

		if($cSale->empty()) {
			return;
		}

		$partnerFrom = self::getPartnerFrom($eRegister);

		$days = [];
		$amounts = [];

		foreach($cSale as $eSuggestion) {
			$days = array_merge($days, self::getSaleDays($eSuggestion));
			$amounts[] = $eSuggestion['amountIncludingVat'];
		}

		$cTransactionReconciled = TransactionLib::getReconciledFacing($eRegister, $days, $amounts);

		$cPaymentReconciled = new \Collection();
		$cCashReconciled = new \Collection();

		if($cTransactionReconciled->notEmpty()) {

			$cPaymentReconciled = \payment\Payment::model()
				->select(['id', 'sale' => \selling\SaleElement::getSelection()])
				->whereStructure(\structure\Structure::getConnected())
				->whereId('IN', $cTransactionReconciled->getColumnCollection('payment')->getIds())
				->getCollection(index: 'id');

			foreach(Cash::model()
				->select(['id', 'register', 'date', 'position', 'transaction'])
				->whereRegister($eRegister)
				->whereTransaction('IN', $cTransactionReconciled->getIds())
				->getCollection() as $eCash) {
				$cCashReconciled[$eCash['transaction']['id']] = $eCash;
			}

		}

		$gapFacing = TransactionLib::getManualGapMax($eRegister->getPartner(), $eRegister['paymentMethod']);

		foreach($cSale as $eSuggestion) {

			$eSuggestion['isBeforePartner'] = ($partnerFrom !== NULL and substr($eSuggestion['date'], 0, 10) < $partnerFrom);
			$eSuggestion['partnerFrom'] = $partnerFrom;
			$eSuggestion['nTransactionFacing'] = $cTransactionFacing->find(fn($eTransaction) => self::isFacing($eTransaction, $eSuggestion, $gapFacing))->count();

			$eSuggestion['eTransactionReconciled'] = new Transaction();
			$eSuggestion['ePaymentReconciled'] = new \payment\Payment();
			$eSuggestion['eCashReconciled'] = new Cash();

			$saleDays = self::getSaleDays($eSuggestion);
			$amount = TransactionLib::getAmountKey(self::getSignedAmount($eSuggestion));

			foreach($cTransactionReconciled as $eTransaction) {

				if(
					in_array(substr($eTransaction['date'], 0, 10), $saleDays, TRUE) and
					TransactionLib::getAmountKey($eTransaction->getSignedAmount()) === $amount and
					$cPaymentReconciled->offsetExists($eTransaction['payment']['id'])
				) {

					$eSuggestion['eTransactionReconciled'] = $eTransaction;
					$eSuggestion['ePaymentReconciled'] = $cPaymentReconciled[$eTransaction['payment']['id']];
					$eSuggestion['eCashReconciled'] = $cCashReconciled->offsetExists($eTransaction['id']) ? $cCashReconciled[$eTransaction['id']] : new Cash();
					break;

				}

			}

		}

	}

	/**
	 * Une transaction en attente fait face à une vente quand elle accepte son règlement (`cPaymentCandidate`) et
	 * qu'elle tombe l'un de ses jours à l'écart admis près, ou qu'elle porte l'identifiant mémorisé de ce règlement :
	 * la condition de `TransactionLib::getWaitingFacing()`, rejouée pour une seule vente. Sans elle, une vente
	 * compterait une transaction qui ne l'accepte qu'au montant exact dans les six mois
	 * (`TransactionLib::getPaymentCandidates()`), que le panneau ne liste pas.
	 */
	private static function isFacing(Transaction $eTransaction, \payment\Payment $eSuggestion, float $gap): bool {

		if(in_array($eSuggestion['reference'], $eTransaction['cPaymentCandidate']->getIds(), TRUE) === FALSE) {
			return FALSE;
		}

		if($eTransaction['paymentExternalId'] !== NULL and $eTransaction['paymentExternalId'] === $eSuggestion['externalId']) {
			return TRUE;
		}

		return (
			in_array(substr($eTransaction['date'], 0, 10), self::getSaleDays($eSuggestion), TRUE) and
			round(abs(abs($eTransaction['amount']) - $eSuggestion['amountIncludingVat']), 2) <= $gap
		);

	}

	/**
	 * Le jour depuis lequel le partenaire alimente le cahier : la date de liaison pour SumUp, le début du premier
	 * import pour Stripe, qui ne la garde pas.
	 */
	private static function getPartnerFrom(Register $eRegister): ?string {

		$eRegister->expects(['sumupFromDate']);

		if($eRegister->isSumupLinked()) {
			return $eRegister['sumupFromDate'];
		}

		$eImport = ImportLib::getFirst($eRegister, Import::STRIPE);

		return $eImport->empty() ? NULL : substr($eImport['startDate'], 0, 10);

	}

	/**
	 * Le montant d'une vente de la file au signe de sa transaction : la suggestion porte sa valeur absolue et son sens.
	 */
	private static function getSignedAmount(\payment\Payment $eSuggestion): float {

		return match($eSuggestion['type']) {
			Cash::CREDIT => $eSuggestion['amountIncludingVat'],
			Cash::DEBIT => -$eSuggestion['amountIncludingVat'],
		};

	}

	/**
	 * Les jours où un règlement répond : celui de son paiement, et celui de la livraison de sa vente.
	 */
	private static function getSaleDays(\payment\Payment $eSuggestion): array {

		return array_values(array_filter([substr($eSuggestion['date'], 0, 10), $eSuggestion['sale']['deliveredAt']]));

	}

	/**
	 * La vente que la file met en face d'une transaction, comme le faisait la liste des transactions :
	 * aucune tant qu'un avoir est attendu, le remboursement ayant alors sa propre issue.
	 */
	private static function getProposed(Transaction $eTransaction): \payment\Payment {

		$eTransaction->expects(['eSaleWaitingCreditNote', 'ePaymentProposed']);

		return $eTransaction['eSaleWaitingCreditNote']->empty() ? $eTransaction['ePaymentProposed'] : new \payment\Payment();

	}

	/**
	 * Les transactions qui peuvent se voir proposer une vente de la liste, sur-ensemble de ce que
	 * `TransactionLib::getProposedPayment()` peut rendre :
	 * - celles qui portent l'identifiant de son règlement (mémorisé), proposé quels que soient le jour et
	 *   le montant ;
	 * - les autres les jours où ce règlement répond, par son paiement ou par la livraison de sa vente
	 *   (`TransactionLib::getPaymentDays()`), et au montant d'une vente, à l'écart de
	 *   `TransactionLib::getManualGapMax()` près (écart admis d'une vente de marché). Le signe est laissé de côté, qui ne ferait que
	 *   retirer des lignes d'un sur-ensemble.
	 * L'ensemble est borné par les ventes sans transaction, jamais par les transactions en attente. Chaque vente y
	 * reçoit l'identifiant mémorisé de son règlement (`externalId`), que `isFacing()` relit.
	 */
	private static function getProposalCandidates(Register $eRegister, \Collection $cSaleWithoutTransaction): array {

		if($cSaleWithoutTransaction->empty()) {
			return [];
		}

		$externalIds = \payment\Payment::model()
			->select(['id', 'externalId'])
			->whereStructure(\structure\Structure::getConnected())
			->whereId('IN', $cSaleWithoutTransaction->getColumn('reference'))
			->whereExternalId('!=', NULL)
			->getCollection(index: 'id')
			->makeArray(fn($ePayment) => $ePayment['externalId'], preserveKeys: TRUE);

		$gap = TransactionLib::getManualGapMax($eRegister->getPartner(), $eRegister['paymentMethod']);

		$payments = [];

		foreach($cSaleWithoutTransaction as $eSuggestion) {
			$eSuggestion['externalId'] = $externalIds[$eSuggestion['reference']] ?? NULL;
			$payments[] = [
				'days' => self::getSaleDays($eSuggestion),
				'amount' => $eSuggestion['amountIncludingVat'],
				'gap' => $gap,
			];
		}

		return TransactionLib::getWaitingFacing($eRegister, $payments, array_values($externalIds))->getIds();

	}

	private static function enrich(Register $eRegister, array $transactions): \Collection {

		if($transactions === []) {
			return new \Collection();
		}

		$cTransaction = new \Collection();

		foreach(TransactionLib::getWaiting($eRegister, $transactions) as $eTransaction) {
			$cTransaction[$eTransaction['id']] = $eTransaction;
		}

		return $cTransaction;

	}

}
?>
