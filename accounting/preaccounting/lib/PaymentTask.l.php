<?php
namespace preaccounting;

/**
 * La fenêtre de l'import où les règlements d'un mois se rapprochent, chacun dans sa ligne, par un seul enregistrement.
 */
class PaymentTaskLib {

	/**
	 * Les règlements d'un mois que la fenêtre montre : ceux qui se traitent dans un cahier de caisse ont leur ligne sur
	 * la page de l'import. Le mois en cours n'en a aucun, il a le droit d'avoir des ventes pas encore passées en caisse.
	 */
	public static function getPayments(\structure\Structure $eStructure, string $from, string $to, string $type): \Collection {

		if($from >= \Clock::month().'-01') {
			return new \Collection();
		}

		$cPayment = ResumeLib::getPendingPayments($eStructure, $from, $to, $type);

		if($cPayment->empty()) {
			return $cPayment;
		}

		$registersByMethod = self::getRegistersByMethod(\cash\RegisterLib::getActive());
		$cMethodCreatable = \cash\RegisterLib::getPaymentMethods($eStructure);

		return $cPayment->find(fn($ePayment) => self::isRegisterMethod($ePayment['method'], $registersByMethod, $cMethodCreatable) === FALSE);

	}

	/**
	 * Les opérations bancaires que chaque règlement peut choisir, dans les trente jours autour de lui, et celle que la
	 * fenêtre propose : la seule du même montant, quand rien d'autre ne peut y prétendre (getClaims()).
	 *
	 * Pose `cCashflow`, `eCashflowProposed` et `isSplittable`. Un règlement qui ne passe pas par la banque n'a rien à choisir.
	 */
	public static function fillCashflows(\structure\Structure $eStructure, \Collection $cPayment): void {

		foreach($cPayment as $ePayment) {
			$ePayment['cCashflow'] = new \Collection();
			$ePayment['eCashflowProposed'] = new \bank\Cashflow();
			$ePayment['isSplittable'] = self::isSplittable($ePayment);
		}

		$cPaymentBank = $cPayment->find(fn($ePayment) => self::isReconciliable($ePayment), clone: FALSE);

		if($cPaymentBank->empty()) {
			return;
		}

		$dates = $cPaymentBank->getColumn('paidAt');
		$cCashflow = self::getCashflows(min($dates), max($dates));

		$claims = self::getClaims($eStructure, $cCashflow, min($dates), max($dates));
		$suggestions = self::getSuggestions($cCashflow);

		foreach($cPaymentBank as $ePayment) {
			$ePayment['cCashflow'] = $cCashflow->find(fn($eCashflow) => self::acceptCashflow($ePayment, $eCashflow));
		}

		foreach($cPaymentBank as $ePayment) {

			$cCashflowSame = $ePayment['cCashflow']->find(fn($eCashflow) => self::isSameAmount($ePayment, $eCashflow));

			if($cCashflowSame->count() !== 1) {
				continue;
			}

			$eCashflowSame = $cCashflowSame->first();

			if(
				array_diff($claims[$eCashflowSame['id']] ?? [], [$ePayment['id']]) === [] and
				array_all($suggestions[$eCashflowSame['id']] ?? [], fn($eSuggestion) => self::isSameDocument($ePayment, $eSuggestion))
			) {
				$ePayment['eCashflowProposed'] = $eCashflowSame;
			}

		}

	}

	/**
	 * Les règlements en attente qui peuvent prétendre à chaque opération par leur montant, tous mois et tous types confondus,
	 * ceux d'un cahier compris : la fenêtre n'en montre qu'une partie. Les espèces et les cagnottes n'arrivent pas en banque
	 * une par une.
	 *
	 * @return array<int, list<int>> les règlements, par opération
	 */
	private static function getClaims(\structure\Structure $eStructure, \Collection $cCashflow, string $from, string $to): array {

		if($cCashflow->empty()) {
			return [];
		}

		// Une opération est à trente jours au plus d'un règlement de la fenêtre, et à trente jours au plus de son rival
		$cPayment = ResumeLib::getPendingPayments(
			$eStructure,
			date('Y-m-d', strtotime($from.' - 60 days')),
			date('Y-m-d', strtotime($to.' + 60 days'))
		)->find(fn($ePayment) => $ePayment['method']->empty() or in_array($ePayment['method']['fqn'], [\payment\MethodLib::CASH, \payment\MethodLib::WALLET], TRUE) === FALSE);

		$claims = [];

		foreach($cPayment as $ePayment) {
			foreach($cCashflow as $eCashflow) {
				if(self::isSameAmount($ePayment, $eCashflow) and self::isNear($ePayment, $eCashflow)) {
					$claims[$eCashflow['id']][] = $ePayment['id'];
				}
			}
		}

		return $claims;

	}

	/** Les factures que la banque propose déjà pour ces opérations, réglées ou non. */
	private static function getSuggestions(\Collection $cCashflow): array {

		$cSuggestion = Suggestion::model()
			->select('cashflow', 'invoice', 'invoicing')
			->whereCashflow('IN', $cCashflow->getIds())
			->whereStatus(Suggestion::WAITING)
			->getCollection();

		$suggestions = [];

		foreach($cSuggestion as $eSuggestion) {
			$suggestions[$eSuggestion['cashflow']['id']][] = $eSuggestion;
		}

		return $suggestions;

	}

	private static function isSameDocument(\payment\Payment $ePayment, Suggestion $eSuggestion): bool {

		return (
			$eSuggestion['invoice']->is($ePayment['invoice']) and
			$eSuggestion['invoicing']->is($ePayment['invoicing'])
		);

	}

	/**
	 * Enregistre la fenêtre en une fois : les règlements dont une opération a été choisie se rapprochent, ceux que la roue
	 * écarte sont ignorés. Une ligne laissée vide reste à traiter, et un seul refus n'enregistre rien.
	 *
	 * @param array $choices Les opérations choisies, par règlement
	 * @param array $ignores `payment` ou `customer`, par règlement
	 * @return array{0: \Collection, 1: \Collection, 2: \Collection} les rapprochements, les règlements et les clients ignorés
	 */
	public static function save(\structure\Structure $eStructure, \Collection $cPayment, array $choices, array $ignores): array {

		$fw = new \FailWatch();

		$choices = array_filter(array_map(fn(mixed $ids): array => array_values(array_unique(array_filter(array_map(intval(...), (array)$ids)))), $choices));
		$choices = array_diff_key($choices, $ignores);

		$cPaymentById = new \Collection();

		foreach($cPayment as $ePayment) {
			$cPaymentById[$ePayment['id']] = $ePayment;
		}

		if($choices === [] and $ignores === []) {
			\Fail::log('bank\Reconciliation::cashflow.selectedOne', wrapper: 'cashflow['.array_key_first($cPaymentById->getArrayCopy()).']');
		}

		// Une ligne réglée depuis l'affichage, ou une opération choisie deux fois, que la fenêtre retire des autres lignes
		$cashflowIds = array_merge(...array_values($choices));

		if(
			array_any(array_keys($choices + $ignores), fn($paymentId) => $cPaymentById->offsetExists($paymentId) === FALSE) or
			count($cashflowIds) !== count(array_unique($cashflowIds))
		) {
			\Fail::log('bank\Reconciliation::concurrent');
		}

		$fw->validate();

		foreach($ignores as $paymentId => $ignore) {
			match($ignore) {
				'payment' => $cPaymentById[$paymentId]->validate('canWrite', 'acceptAccountingIgnore'),
				'customer' => $eStructure->validate('canWriteSelling'),
				default => throw new \NotExpectedAction('Invalid ignore')
			};
		}

		self::checkWriting($choices);

		$cReconciliation = new \Collection();
		$cPaymentIgnored = new \Collection();
		$cCustomerIgnored = new \Collection();

		\bank\Reconciliation::model()->beginTransaction();

		try {

			foreach($choices as $paymentId => $ids) {

				$cReconciliation->mergeCollection(
					(count($ids) === 1) ?
						self::reconciliateOne($paymentId, $ids[0]) :
						self::reconciliateSeveral($paymentId, $ids)
				);

				$fw->validate();

			}

			foreach($ignores as $paymentId => $ignore) {

				$ePayment = $cPaymentById[$paymentId];

				if($ignore === 'payment') {
					\payment\PaymentLib::ignoreAccounting($ePayment);
					$cPaymentIgnored[] = $ePayment;

				} else {
					self::ignoreCustomer($eStructure, self::getCustomer($ePayment), $cCustomerIgnored);
				}

			}

		} catch(\Throwable $e) {
			\bank\Reconciliation::model()->rollBack();
			throw $e;
		}

		\bank\Reconciliation::model()->commit();

		return [$cReconciliation, $cPaymentIgnored, $cCustomerIgnored];

	}

	/** Un client que plusieurs lignes de la fenêtre écartent ne l'est qu'une fois. */
	public static function ignoreCustomer(\structure\Structure $eStructure, \selling\Customer $eCustomer, \Collection $cCustomerIgnored): void {

		$eStructure->validate('canWriteSelling');

		if($eCustomer->empty()) {
			throw new \NotExpectedAction('Missing customer');
		}

		if($cCustomerIgnored->offsetExists($eCustomer['id'])) {
			return;
		}

		$eCustomer->validate('acceptAccountingIgnore');

		\selling\CustomerLib::ignoreAccounting($eCustomer);
		$cCustomerIgnored[$eCustomer['id']] = $eCustomer;

	}

	/** Une écriture du même montant est peut-être déjà au journal : le doute se lève depuis le panneau de l'opération. */
	private static function checkWriting(array $choices): void {

		$fw = new \FailWatch();

		foreach($choices as $paymentId => $ids) {

			$writingAlerts = \bank\WritingAlertLib::getBankLines(self::selectCashflows($ids));

			if($writingAlerts !== []) {

				$eSuggestion = new Suggestion([
					'cashflow' => $writingAlerts[0]['eCashflow'],
					'payment' => new \payment\Payment(['id' => $paymentId]),
				]);

				\Fail::log('preaccounting\Suggestion::bankLine', [$eSuggestion, $writingAlerts[0]['eOperation']], 'cashflow['.$paymentId.']');

			}

		}

		$fw->validate();

	}

	private static function getCustomer(\payment\Payment $ePayment): \selling\Customer {

		return match($ePayment['source']) {
			\payment\Payment::INVOICE => $ePayment['invoice']['customer'],
			\payment\Payment::SALE => $ePayment['sale']->getAccountingCustomer(),
			\payment\Payment::WALLET => $ePayment['wallet']['customer'],
			\payment\Payment::INVOICING => new \selling\Customer(),
		};

	}

	private static function selectCashflows(array $ids): \Collection {

		$cCashflow = \bank\Cashflow::model()
			->select(\bank\Cashflow::getSelection())
			->whereId('IN', $ids)
			->getCollection(index: 'id');

		\proof\CashflowLib::fillCommission($cCashflow);

		return $cCashflow;

	}

	private static function reconciliateOne(int $paymentId, int $cashflowId): \Collection {

		$ePayment = \bank\ReconciliationLib::getPendingPayment($paymentId);
		$eCashflow = \bank\CashflowLib::getById($cashflowId);

		if(
			$ePayment->empty() or
			$eCashflow->empty() or
			$eCashflow->acceptReconciliate() === FALSE
		) {
			\Fail::log('bank\Reconciliation::concurrent', wrapper: 'cashflow['.$paymentId.']');
			return new \Collection();
		}

		// Plus petite que le règlement d'une vente, l'opération n'en solde qu'une part, et le reste attend la suivante
		if(
			$ePayment->acceptReconciliateSplit() and
			$ePayment->canWrite() and
			round(abs($ePayment['amountIncludingVat']) - abs($eCashflow->getReconciliationMissing()), 2) > 0.0
		) {
			return self::reconciliateSeveral($paymentId, [$cashflowId]);
		}

		$eReconciliation = new \bank\Reconciliation([
			'source' => $ePayment['source'],
			'payment' => new \payment\Payment(),
		]);

		$fw = new \FailWatch();

		$eReconciliation->build(\bank\ReconciliationLib::getPropertiesCreate(), [
			'source' => $ePayment['source'],
			'cashflow' => $eCashflow['id'],
			'payment' => $ePayment['id'],
			'paymentMethod' => $ePayment['method']['id'],
			'amount' => min(round(abs($ePayment['amountIncludingVat']), 2), round(abs($eCashflow->getReconciliationMissing()), 2)),
		]);

		$fw->validate();

		\bank\ReconciliationLib::create($eReconciliation);

		return new \Collection([$eReconciliation]);

	}

	private static function reconciliateSeveral(int $paymentId, array $cashflowIds): \Collection {

		$ePayment = \bank\ReconciliationLib::getPendingPayment($paymentId);

		if(
			$ePayment->empty() or
			$ePayment->canWrite() === FALSE or
			$ePayment->acceptReconciliateSplit() === FALSE
		) {
			\Fail::log('bank\Reconciliation::payment.split', wrapper: 'cashflow['.$paymentId.']');
			return new \Collection();
		}

		$cCashflow = self::selectCashflows($cashflowIds);

		if($cCashflow->count() !== count($cashflowIds)) {
			\Fail::log('bank\Reconciliation::concurrent', wrapper: 'cashflow['.$paymentId.']');
			return new \Collection();
		}

		return \bank\ReconciliationLib::createForPayment($ePayment, $cCashflow);

	}

	/** @return array<int, \cash\Register> le cahier actif qui reprend les règlements d'un moyen de paiement, par moyen */
	public static function getRegistersByMethod(\Collection $cRegister): array {

		$registers = [];

		foreach($cRegister as $eRegister) {

			foreach([$eRegister['paymentMethod']['id'], ...\cash\RegisterMethodLib::getByRegister($eRegister)] as $methodId) {

				// Un cahier tenu à la main passe avant celui qu'un partenaire alimente, comme `RegisterLib::getByPaymentMethod()`
				if(array_key_exists($methodId, $registers) === FALSE or $registers[$methodId]->isFedByPartner()) {
					$registers[$methodId] = $eRegister;
				}

			}

		}

		return $registers;

	}

	/**
	 * Le règlement se traite dans un cahier de caisse : l'un d'eux reprend ce moyen, ou aucun relevé bancaire ne le
	 * montrera et le cahier reste à créer.
	 *
	 * @param $cMethodCreatable `RegisterLib::getPaymentMethods()`
	 */
	public static function isRegisterMethod(\payment\Method $eMethod, array $registersByMethod, \Collection $cMethodCreatable): bool {

		if($eMethod->empty()) {
			return FALSE;
		}

		return (
			array_key_exists($eMethod['id'], $registersByMethod) or (
				$cMethodCreatable->offsetExists($eMethod['id']) and
				in_array($eMethod['fqn'], [...\payment\MethodLib::BANK, \payment\MethodLib::CARD], TRUE) === FALSE
			)
		);

	}

	/** Un virement, un prélèvement ou une carte sans cahier : les autres moyens passent par un cahier de caisse. */
	public static function isReconciliable(\payment\Payment $ePayment): bool {

		return (
			$ePayment['method']->notEmpty() and
			in_array($ePayment['method']['fqn'], [...\payment\MethodLib::BANK, ...\payment\MethodLib::CARDS], TRUE) and
			$ePayment['status'] === \payment\Payment::PAID and
			$ePayment->acceptReconciliateCashflow()
		);

	}

	/** Clôturé, comptabilisé ou transmis, un règlement garde son montant : il ne se rapproche que d'une opération qui le solde. */
	private static function isSplittable(\payment\Payment $ePayment): bool {

		return (
			self::isReconciliable($ePayment) and
			$ePayment->acceptReconciliateSplit() and
			$ePayment->canWrite() and
			$ePayment['closed'] === FALSE and
			$ePayment['locked'] === FALSE and
			$ePayment['accountingHash'] === NULL and
			$ePayment['partnerId'] === NULL
		);

	}

	private static function getCashflows(string $from, string $to): \Collection {

		$cCashflow = \bank\Cashflow::model()
			->select(\bank\Cashflow::getSelection())
			->whereStatus(\bank\Cashflow::WAITING)
			->where('m1.reconciliationStatus IS NULL OR m1.reconciliationStatus = '.\bank\Cashflow::model()->format(\bank\Cashflow::PARTIAL))
			->whereDate('>=', date('Y-m-d', strtotime($from.' - 30 days')))
			->whereDate('<=', date('Y-m-d', strtotime($to.' + 30 days')))
			->sort(['date' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection(index: 'id');

		\proof\CashflowLib::fillCommission($cCashflow);
		\cash\SuggestionLib::attachStripePayout($cCashflow);

		return $cCashflow->find(fn($eCashflow) => $eCashflow->acceptReconciliateDocument());

	}

	private static function acceptCashflow(\payment\Payment $ePayment, \bank\Cashflow $eCashflow): bool {

		$amount = round(abs($ePayment['amountIncludingVat']), 2);
		$missing = round(abs($eCashflow->getReconciliationMissing()), 2);

		if(self::isNear($ePayment, $eCashflow) === FALSE) {
			return FALSE;
		}

		// Seul le règlement d'une vente se découpe sur plusieurs opérations plus petites que lui
		if($ePayment['isSplittable']) {
			return ($eCashflow->getCommission() === 0.0 or $amount <= $eCashflow->getReconciliationPaymentMax());
		}

		return ($amount <= $eCashflow->getReconciliationPaymentMax());

	}

	/** Dans le même sens, à trente jours l'un de l'autre au plus. */
	private static function isNear(\payment\Payment $ePayment, \bank\Cashflow $eCashflow): bool {

		return (
			$eCashflow['type'] === (($ePayment['amountIncludingVat'] > 0.0) ? \bank\Cashflow::CREDIT : \bank\Cashflow::DEBIT) and
			$eCashflow['date'] >= date('Y-m-d', strtotime($ePayment['paidAt'].' - 30 days')) and
			$eCashflow['date'] <= date('Y-m-d', strtotime($ePayment['paidAt'].' + 30 days'))
		);

	}

	private static function isSameAmount(\payment\Payment $ePayment, \bank\Cashflow $eCashflow): bool {
		return (round(abs($ePayment['amountIncludingVat']), 2) === round(abs($eCashflow->getReconciliationMissing()), 2));
	}

}
?>
