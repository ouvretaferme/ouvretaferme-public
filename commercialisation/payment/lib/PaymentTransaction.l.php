<?php
namespace payment;

class PaymentTransactionLib {

	use \Notifiable;

	private static bool $recalculate = TRUE;

	// Le recalcul en cours est celui d'une relecture après validation, qui ne s'en redemande pas une autre
	private static bool $isRecheck = FALSE;

	/**
	 * Vérification intégrale des données car le build() ne fait pas les vérifications métier
	 * Trop de comportements différents avec le paiement en ligne et la caisse enregistreuse
	 *
	 * `$origin` dit d'où viennent les règlements : `form` du formulaire des règlements, `api` de l'API publique, `reader`
	 * des règlements gardés par un envoi au TPE (`\sumup\ReaderCheckout.payments`), rejoués quand le TPE a payé, et
	 * NULL de ce que le code pose lui-même, comme l'import d'un ticket. Le formulaire et l'API rattachent une carte
	 * SumUp déclarée payée à sa transaction (`searchSumupTransaction()`). Le rejeu reprend celle choisie à l'envoi : il
	 * écrit sous le verrou de l'élément, et SumUp ne s'appelle jamais sous un verrou.
	 *
	 * `$readerPosition` désigne la carte SumUp que le TPE paie. Elle ne cherche pas de transaction, puisque c'est celle
	 * du TPE qui la paiera, et sa date est celle du paiement au TPE, que seul le rejeu connaît.
	 *
	 * `$isUnchanged` dit qu'une liste de l'API redit les règlements tels qu'ils sont enregistrés. Ils reviennent alors sans
	 * être jugés : dans une liste qui change, un règlement non payé perd son montant, ou devient payé à côté d'un autre.
	 */
	public static function prepare(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e, array $input, ?string $origin = NULL, ?int $readerPosition = NULL, ?bool &$isUnchanged = NULL): \Collection {

		$isUnchanged = FALSE;

		// L'API et le rejeu portent une liste de règlements, le formulaire un tableau par propriété indexé par position,
		// plus une ligne vide en dernier qui sert de gabarit au navigateur.
		if($origin === 'api' or $origin === 'reader') {

			// L'état complet voulu se dit, même vide (`[]`) : un corps qui ne le porte pas effacerait tous les règlements
			if(($input['payments'] ?? NULL) === NULL) {
				Payment::fail('payments.missing');
				return new \Collection();
			}

			// Un `id` mal écrit ne retrouve pas son règlement, qui serait remplacé, ou doublé s'il est figé
			if(
				is_array($input['payments']) === FALSE or
				array_all($input['payments'], fn(mixed $payment): bool => (
					is_array($payment) and
					(($payment['id'] ?? '') === '' or \Filter::check('serial32', $payment['id']))
				)) === FALSE
			) {
				Payment::fail('payments.list');
				return new \Collection();
			}

			$input = self::getInputByList($input['payments']);

		}

		$keys = ['id', 'method', 'status', 'amountIncludingVat', 'paidAt'];

		if(array_intersect($keys, array_keys($input)) !== $keys) {
			Payment::fail('unexpected');
			return new \Collection();
		}

		if($e instanceof \invoicing\Invoicing) {
			if($e['invoice']->notEmpty()) {
				$eStructure = $e['invoice']['structure'];
				$eCustomer = $e['invoice']['customer'];
			} else {
				$eStructure = \structure\Structure::getConnected();
				$eCustomer = new \selling\Customer();
			}
		} else {
			$eStructure = $e['structure'];
			$eCustomer = $e['customer'];
		}

		$eMethodOnline = MethodLib::getByFqn($eStructure, MethodLib::ONLINE_CARD);
		$methodsContract = ($e instanceof \selling\Sale) ? \amap\SaleLib::getPaymentMethodsAccepted($e) : NULL;

		// L'étape `passWallet` du moyen de chaque ligne lit le mode de règlement de l'offre de la vente, lu ici une fois pour toutes
		if($e instanceof \selling\Sale) {
			\pass\PaymentLib::fillPaymentMode(new \Collection([$e]));
		}
		$eMethodSumup = MethodLib::getByFqn($eStructure, MethodLib::SUMUP_CARD);

		// Une facture reçue ne se paie pas par SumUp
		$searchTransactions = (
			in_array($origin, ['form', 'api'], TRUE) and
			$e instanceof \invoicing\Invoicing === FALSE and
			TerminalLib::acceptTransactions($eStructure)
		);

		// Deux cartes SumUp du même montant et du même jour ne prennent pas la même transaction
		$externalIdsChosen = [];

		$cPaymentCurrent = PaymentTransactionLib::getAll($e, index: 'id');
		$cPaymentNew = new \Collection();

		// Lu avant la boucle, qui modifie ces règlements sur place
		$paidTotalBefore = self::sumPaid($cPaymentCurrent);
		$amountsCurrent = $cPaymentCurrent->getColumn('amountIncludingVat', 'id');
		$refundsBefore = self::getRefundsBefore($e, $cPaymentCurrent);

		$ids = array_slice($input['payment'], 0, -1, preserve_keys: TRUE);

		if(
			$readerPosition !== NULL and
			array_key_exists($readerPosition, $ids) === FALSE
		) {
			Payment::fail('unexpected');
			return new \Collection();
		}

		if($origin === 'api') {

			$cPaymentReplaceable = $cPaymentCurrent->find(fn(Payment $ePayment) => $ePayment->acceptReplace());
			$isUnchanged = self::isListUnchanged($input, $ids, $cPaymentReplaceable);

			if($isUnchanged) {
				return $cPaymentReplaceable;
			}

		}

		// Les lignes que montre le panneau : celles qu'il poste, et celles qui ne se modifient plus, qu'il ne poste pas
		$payments = count($ids) + $cPaymentCurrent
			->find(fn(Payment $ePaymentCurrent) => $ePaymentCurrent->acceptUpdate() === FALSE)
			->count();

		foreach($ids as $position => $id) {

			$isExisting = $cPaymentCurrent->offsetExists($id);

			$ePaymentNew = $isExisting ?
				$cPaymentCurrent[$id] :
				new Payment(['externalId' => NULL]);

			// Le formulaire ne poste pas un règlement qui ne se modifie plus (`getNotUpdatablePayment()`), qui reste tel
			// quel : seule l'API peut le renvoyer
			if(
				$isExisting and
				$ePaymentNew->acceptUpdate() === FALSE
			) {
				\Fail::log('Payment::notUpdatable', wrapper: 'payment['.$position.']');
				return new \Collection();
			}

			// Un règlement déjà payé, au TPE ou déclaré avant, le reste
			$isPaidAlready = (
				$isExisting and
				$ePaymentNew['status'] === Payment::PAID
			);

			// Comparé avant que la ligne ne modifie le règlement
			$isLineUnchanged = (
				$isExisting and
				self::isLineUnchanged($input, $position, $ePaymentNew)
			);

			// Un règlement en échec ne le devient que par le prestataire ou par `PaymentLib::unpay()` : seul celui qui l'est
			// déjà le reste
			$isFailedAlready = (
				$isExisting and
				$ePaymentNew['status'] === Payment::FAILED
			);

			$statusBefore = $isExisting ? $ePaymentNew['status'] : NULL;

			// Une carte SumUp déclarée payée avant que sa transaction ne soit exigée ne la cherche pas tant que rien ne change
			$paidBefore = $isPaidAlready ? [
				'method' => $ePaymentNew['method'],
				'amountIncludingVat' => $ePaymentNew['amountIncludingVat'],
				'paidAt' => $ePaymentNew['paidAt'],
			] : NULL;

			$ePaymentNew->merge([
				'structure' => $eStructure,
				'customer' => $eCustomer,
			]);

			if($e instanceof \selling\Sale) {
				$ePaymentNew['sale'] = $e;
				$ePaymentNew['source'] = Payment::SALE;
			} else if($e instanceof \selling\Invoice) {
				$ePaymentNew['invoice'] = $e;
				$ePaymentNew['source'] = Payment::INVOICE;
			} else if($e instanceof \invoicing\Invoicing) {
				$ePaymentNew['invoicing'] = $e;
				$ePaymentNew['invoice'] = $e['invoice'];
				$ePaymentNew['source'] = Payment::INVOICING;
			}

			$l = new \PropertyList()->setWrapper(fn(string $property) => $property.'['.$position.']');

			$method = var_filter($input['method'][$position] ?? NULL, '?int');

			// Un montant posté qui n'est pas un nombre (« abc », « 1e9 », un booléen ou un tableau de
			// l'API) se lirait 0, et la ligne sauterait comme un règlement sans montant : celui qu'elle
			// portait serait effacé sans un mot. Seule une case vide vaut « pas de montant ».
			$amountPosted = $input['amountIncludingVat'][$position] ?? NULL;

			if(
				$amountPosted !== NULL and
				$amountPosted !== '' and
				var_filter($amountPosted, '?float') === NULL
			) {
				Payment::fail('amountIncludingVat.check', wrapper: 'amountIncludingVat['.$position.']');
				return new \Collection();
			}

			$amount = var_filter($amountPosted, '?float', default: 0.0);
			$paidAt = var_filter($input['paidAt'][$position] ?? NULL, '?string');
			$transaction = var_filter($input['transaction'][$position] ?? NULL, '?string');

			if($paidAt > \Clock::date()) {
				\Fail::log('Payment::future');
				return new \Collection();
			}

			$fw = new \FailWatch();

			$eMethodBefore = $ePaymentNew->exists() ? $ePaymentNew['method'] : new Method();

			// Un règlement par carte en ligne n'est posé que par l'encaissement Stripe : ni une ligne neuve ni un autre mode ne
			// le deviennent. Refusé avant `build()`, qui le refuse aussi, pour dire au remboursement où se trouve le bouton
			if(
				$eMethodOnline->notEmpty() and
				$method === $eMethodOnline['id'] and
				$eMethodBefore->is($eMethodOnline) === FALSE
			) {

				if($amount < 0) {
					\Fail::log('Payment::method.onlineRefund', [$e instanceof \selling\Sale and OnlineRefundLib::isOffered($e)], wrapper: 'payment['.$position.']');
				} else {
					\Fail::log('Payment::method.online', [$e], wrapper: 'payment['.$position.']');
				}

				return new \Collection();

			}

			$ePaymentNew->build(['method'], [
				'method' => $method
			], $l);

			$fw->validate();

			// Un règlement déjà enregistré garde son moyen, comme il garde un moyen que la structure a
			// désactivé depuis : le panneau le lui propose encore (`PaymentTransactionUi::getUpdatePayment()`).
			if(
				$methodsContract !== NULL and
				$ePaymentNew['method']->is($eMethodBefore) === FALSE and
				in_array($ePaymentNew['method']['id'], $methodsContract, TRUE) === FALSE
			) {
				\Fail::log('Payment::method.contract', wrapper: 'payment['.$position.']');
				return new \Collection();
			}

			$ePaymentNew['position'] = $position;
			$ePaymentNew['transactions'] = [];

			if($position === $readerPosition) {

				// Seule une carte SumUp encore à payer part au TPE
				if(
					$ePaymentNew['method']->is($eMethodSumup) === FALSE or
					$isPaidAlready
				) {
					Payment::fail('unexpected');
					return new \Collection();
				}

				if(TerminalLib::checkAmount($amount, $position) === FALSE) {
					return new \Collection();
				}

				$ePaymentNew['status'] = Payment::PAID;
				$ePaymentNew->build(['amountIncludingVat', 'paidAt'], [
					'amountIncludingVat' => $amount,
					'paidAt' => ($origin === 'reader') ? $paidAt : \Clock::date()
				], $l);

				$cPaymentNew[] = $ePaymentNew;

				continue;

			}

			// Le formulaire poste la valeur de l'interrupteur, ou le statut enregistré qu'il n'a pas touché, et une
			// ligne neuve une valeur vide. Un autre statut se refuse : rangé non payé, il effacerait le montant
			$status = $input['status'][$position] ?? NULL;

			// Un client de l'API dit le statut de chaque règlement : oublié, il rangerait non payé un règlement seul, qui
			// perdrait son montant et sa date
			if(
				$origin === 'api' and
				($status === NULL or $status === '')
			) {
				Payment::fail('status.missing', ['payments['.$position.'].status'], wrapper: 'status['.$position.']');
				return new \Collection();
			}

			if(
				in_array($status, [NULL, '', Payment::PAID, Payment::NOT_PAID, Payment::FAILED], TRUE) === FALSE or
				($status === Payment::FAILED and $isFailedAlready === FALSE)
			) {
				Payment::fail('status.check', wrapper: 'status['.$position.']');
				return new \Collection();
			}

			// Plusieurs règlements sont tous payés, l'écran n'affichant plus leur statut (`payment.css`). Un règlement déjà en
			// échec, dont le statut enregistré est reposté tel quel, le reste
			if($status === Payment::FAILED) {
				$ePaymentNew['status'] = Payment::FAILED;
			} else if($payments > 1 or $status === Payment::PAID) {
				$ePaymentNew['status'] = Payment::PAID;
			} else {
				$ePaymentNew['status'] = Payment::NOT_PAID;
			}

			// Un règlement par carte en ligne que Stripe n'atteste pas encore (`acceptUpdate()`) revient tel qu'il est : le passer
			// payé ou en changer le montant dirait encaissé chez Stripe ce qui ne l'a pas été. Il change de mode ou se supprime
			if(
				$isExisting and
				$ePaymentNew['method']->is($eMethodOnline) and
				(
					$ePaymentNew['status'] !== $statusBefore or (
						$isPaidAlready and
						($paidAt === NULL or self::isPaidUnchanged($paidBefore, $ePaymentNew['method'], $amount, $paidAt) === FALSE)
					)
				)
			) {

				if($payments > 1 and $isPaidAlready === FALSE) {
					\Fail::log('Payment::method.onlineWaiting', wrapper: 'payment['.$position.']');
				} else {
					\Fail::log('Payment::method.online', [$e], wrapper: 'payment['.$position.']');
				}

				return new \Collection();

			}

			// Il doit y avoir un montant pour un règlement payé. Une ligne neuve sans montant n'est pas un
			// règlement et saute, mais un règlement enregistré qui perd le sien serait effacé avec elle :
			// il se refuse. Celui qu'une vente à 0 € a enregistré payé à 0 (`updatePaid()`) reste s'il revient tel
			// quel : sauté, `replaceCollection()` le supprimerait. Un client de l'API dit ce 0 : sans montant, ou avec un
			// blanc que `var_filter()` lit 0, l'entrée se refuse, neuve comme enregistrée, au lieu de sauter derrière un 200.
			if(
				$amount === 0.0 and
				$ePaymentNew['status'] === Payment::PAID
			) {

				if(
					(
						$origin === 'api' and
						cast($amountPosted, 'string') === ''
					) or (
						$isExisting and
						($ePaymentNew['amountIncludingVat'] === NULL or round($ePaymentNew['amountIncludingVat'], 2) !== 0.0)
					)
				) {
					Payment::fail('amountIncludingVat.empty', wrapper: 'amountIncludingVat['.$position.']');
					return new \Collection();
				}

				if($isPaidAlready and $isLineUnchanged) {
					$cPaymentNew[] = $ePaymentNew;
				}

				continue;

			}

			switch($ePaymentNew['status']) {

				// Le panneau poste un montant qu'il cache tant que le règlement est non payé : seul celui déjà enregistré reste
				case Payment::NOT_PAID :
					if($isLineUnchanged === FALSE) {
						$ePaymentNew['amountIncludingVat'] = NULL;
					}
					$ePaymentNew['paidAt'] = NULL;
					break;

				case Payment::PAID :
					$ePaymentNew->build(['amountIncludingVat', 'paidAt'], [
						'amountIncludingVat' => $amount,
						'paidAt'=> $paidAt
					], $l);

					// Sans montant, la ligne refusée fausserait les totaux jugés ensuite
					if($l->isInvalid('amountIncludingVat')) {
						return new \Collection();
					}

					break;

				// Un règlement refusé garde le montant enregistré par le prestataire ou par `PaymentLib::unpay()`, sans date :
				// le montant posté n'est pas lu
				case Payment::FAILED :
					$ePaymentNew['paidAt'] = NULL;
					break;

			}

			if(
				$ePaymentNew['status'] === Payment::PAID and
				$ePaymentNew['method']->is($eMethodSumup)
			) {

				if($origin === 'reader') {

					if($transaction !== NULL) {
						$ePaymentNew['externalId'] = $transaction;
					}

				} else if(
					$searchTransactions and
					$amount > 0.0 and
					$paidAt !== NULL and
					\util\DateLib::isValid($paidAt) and
					self::isPaidUnchanged($paidBefore, $ePaymentNew['method'], $amount, $paidAt) === FALSE
				) {
					self::searchSumupTransaction($eStructure, $ePaymentNew, $amount, $paidAt, $transaction, $externalIdsChosen, $origin);
				}

			}

			$cPaymentNew[] = $ePaymentNew;

		}

		$eSalePass = self::getPassSale($e);

		// Jugé avant le total : un règlement reçu corrigé en négatif le fausse aussi, et c'est la ligne qui est à corriger
		if(
			in_array($origin, ['form', 'api'], TRUE) and
			self::checkPassSaleReceived($eSalePass, $cPaymentNew, $amountsCurrent) === FALSE
		) {
			return new \Collection();
		}

		$paidRefused = $eSalePass->empty() ? NULL : self::getPaidRefused($eSalePass, $cPaymentNew, $cPaymentCurrent->find(fn(Payment $ePayment) => $ePayment->acceptReplace() === FALSE), $refundsBefore, self::getPaidElsewhere($e, $eSalePass));

		if($paidRefused !== NULL) {
			Payment::fail(...self::getPassRefusal($eSalePass, ...$paidRefused));
			return new \Collection();
		}

		if(
			$e instanceof \selling\Sale and
			self::acceptDepositsPaid($e, $cPaymentNew, $cPaymentCurrent->find(fn(Payment $ePayment) => $ePayment->acceptReplace() === FALSE), $paidTotalBefore) === FALSE
		) {

			if($eSalePass->empty() and $e['accountingHash'] !== NULL) {
				Payment::fail('depositAccounted');
			} else {
				Payment::fail('depositInvoiced', [\selling\InvoiceLib::getDepositsToCredit($e), $eSalePass]);
			}

			return new \Collection();

		}

		return $cPaymentNew;

	}

	/**
	 * Un acompte facturé ne se rend que par l'avoir de sa facture, qui porte son remboursement
	 * (`\selling\InvoiceLib::createDepositCreditNote()`) : la taxe facturée reste due sans lui (CGI, art. 272, 1, et CGI,
	 * art. 283, 3 ; repris au 1er janvier 2027 par CIBS, art. L212-9, et CIBS, art. L215-11). Les règlements du formulaire ne
	 * font donc pas descendre le réglé de la vente sous ses factures d'acompte, avoirs déduits. Un trop-perçu se rend, une
	 * vente déjà dessous se corrige vers le haut, et une ligne négative non payée compte comme les autres : elle se
	 * passerait payée ensuite sans revenir ici.
	 *
	 * Rien n'est à rejuger sous le verrou : une facture d'acompte ou son avoir, créés entretemps, changent l'empreinte que
	 * `replaceCollection()` compare (`getState()`).
	 */
	private static function acceptDepositsPaid(\selling\Sale $eSale, \Collection $cPaymentNew, \Collection $cPaymentKept, float $paidBefore): bool {

		$refundPlanned = $cPaymentNew->sum(fn(Payment $ePayment) => (
			($ePayment['status'] === Payment::NOT_PAID) ? min(0.0, $ePayment['amountIncludingVat'] ?? 0.0) : 0.0
		));

		$paid = round(self::sumPaid($cPaymentNew) + self::sumPaid($cPaymentKept) + $refundPlanned, 2);

		if($paid >= $paidBefore) {
			return TRUE;
		}

		$deposits = \selling\InvoiceLib::getDepositsAmount($eSale);

		// Sans acompte facturé, l'avoir d'une vente se rembourse par ce même règlement négatif
		return ($deposits <= 0.0 or $paid >= $deposits);

	}

	private static function sumPaid(\Collection $cPayment): float {

		return round($cPayment->sum(fn(Payment $ePayment) => ($ePayment['status'] === Payment::PAID) ? $ePayment['amountIncludingVat'] : 0.0), 2);

	}

	/**
	 * Ce que des règlements rendent au client, la somme de leurs montants négatifs : `paid` par les seuls règlements payés,
	 * `planned` avec ceux qui ne le sont pas encore. Une écriture rend de l'argent quand cette somme descend sous celle des
	 * règlements en base, et non dès qu'un remboursement déjà noté s'y trouve.
	 *
	 * @return array{paid: float, planned: float}
	 */
	private static function sumRefunds(\Collection $cPayment): array {

		$sum = fn(array $statuses) => round($cPayment->sum(fn(Payment $ePayment) => (
			in_array($ePayment['status'], $statuses, TRUE) ? min(0.0, $ePayment['amountIncludingVat'] ?? 0.0) : 0.0
		)), 2);

		return [
			'paid' => $sum([Payment::PAID]),
			'planned' => $sum([Payment::PAID, Payment::NOT_PAID]),
		];

	}

	/**
	 * Ce que rendent au client les règlements en base (`sumRefunds()`), ou `NULL` sur une facture électronique, où la garde
	 * juge toute écriture comme un remboursement et la refuse comme une échéance réglée en partie : un règlement déclaré qui
	 * s'en retire annonce à la plateforme un encaissement négatif (`\invoicing\EventLib::uncashPayments()`).
	 */
	private static function getRefundsBefore(\Element $e, \Collection $cPaymentCurrent): ?array {
		return ($e instanceof \invoicing\Invoicing) ? NULL : self::sumRefunds($cPaymentCurrent);
	}

	/**
	 * Le réglé que la garde de la vente (`\selling\Sale::acceptPaidAmount()`) refuse sur les règlements du formulaire, avec
	 * ceux qu'il ne reposte pas et que `replaceCollection()` garde, faute de pouvoir les remplacer
	 * (`Payment::acceptReplace()`), ou `NULL`. Une ligne non payée compte aussi pour son montant : le rapprochement bancaire
	 * ou le cahier de caisse la passeraient payée tel quel (`updateCashflow()`). `$refundsBefore` est ce que rendaient les
	 * règlements en base (`getRefundsBefore()`). Avec `$withRefund`, l'avoir d'une livraison ne rend pas non plus davantage
	 * que ce qui y reste à rendre (`\pass\PaymentLib::acceptCreditNoteRefund()`).
	 *
	 * @return ?array{float, ?bool} Le réglé refusé, puis si ces règlements rendent plus au client que ceux en base
	 */
	private static function getPaidRefused(\selling\Sale $eSale, \Collection $cPaymentNew, \Collection $cPaymentKept, ?array $refundsBefore, float $paidElsewhere, bool $withRefund = FALSE): ?array {

		$paid = $paidElsewhere;
		$planned = $paidElsewhere;

		foreach([$cPaymentNew, $cPaymentKept] as $cPayment) {
			foreach($cPayment as $ePayment) {

				switch($ePayment['status']) {

					case Payment::PAID :
						$paid += $ePayment['amountIncludingVat'];
						$planned += $ePayment['amountIncludingVat'];
						break;

					case Payment::NOT_PAID :
						$planned += $ePayment['amountIncludingVat'] ?? 0.0;
						break;

				}

			}
		}

		$isCreditNoteRefund = ($withRefund and $eSale->isPassCreditNote());

		$refundsNew = self::sumRefunds($cPaymentNew);
		$refundsKept = self::sumRefunds($cPaymentKept);

		foreach(['paid' => $paid, 'planned' => $planned] as $state => $amount) {

			$isRefund = ($refundsBefore === NULL) ? NULL : (round($refundsNew[$state] + $refundsKept[$state], 2) < $refundsBefore[$state]);

			if(
				$eSale->acceptPaidAmount($amount, $isRefund ?? TRUE) === FALSE or
				($isCreditNoteRefund and \pass\PaymentLib::acceptCreditNoteRefund($eSale, $amount) === FALSE)
			) {
				return [$amount, $isRefund];
			}

		}

		return NULL;

	}

	/**
	 * La vente d'abonnement que l'élément règle, lue en base, ou une vente vide : la souscription, ou l'avoir d'une de ses
	 * livraisons (`\pass\PassLib::refund()`), chacun gardé par `\selling\Sale::acceptPaidAmount()`. Une fois la facture
	 * créée (`\selling\InvoiceLib::createFinal()`), ses règlements passent sur elle, qui ne reprend que la souscription, puis
	 * sur sa facture électronique quand elle en a une (`\invoicing\InvoicingLib::afterCreate()`). Lue sous verrou
	 * (`$forUpdate`), elle sérialise les écritures de règlements de l'abonnement (`lockPassSubscription()`).
	 */
	public static function getPassSale(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e, bool $forUpdate = FALSE): \selling\Sale {

		$eSale = self::getSaleSettled($e, $forUpdate);

		if($eSale->empty()) {
			return new \selling\Sale();
		}

		$mSale = \selling\Sale::model()
			->select(['id', 'structure', 'pass', 'duplicateOf', 'invoice', 'priceIncludingVat', 'paymentStatus'])
			->whereId($eSale);

		$eSale = $forUpdate ? $mSale->getForUpdate() : $mSale->get();

		if($eSale->empty() or $eSale['pass']->empty()) {
			return new \selling\Sale();
		}

		return $eSale;

	}

	// Le refus de la garde pour le cahier de caisse, qui ne donne pas le réglé refusé
	public static function getPassFail(\selling\Sale $eSalePass): string {
		return self::getPassRefusal($eSalePass)[0];
	}

	/**
	 * Le refus de la garde sur le réglé `$paid`, et les montants que son message donne. Un réglé refusé au-dessus de ce que
	 * le client doit, livraisons annulées déduites, se dit trop haut (`\pass\PaymentLib::getOverpaidAmounts()`). En
	 * dessous, c'est un remboursement (`$isRefund`) plus grand que ce que le client a payé, ou une échéance réglée en
	 * partie. Une souscription réglée par la cagnotte ne reçoit que ses débits, et l'avoir d'une livraison ne rend pas plus
	 * que son montant (`\pass\PaymentLib::acceptCreditNoteAmount()`), ni, à l'écran et par l'API, plus que ce qui y reste à
	 * rendre (`\pass\PaymentLib::acceptCreditNoteRefund()`).
	 *
	 * Sans `$paid`, seul l'état de l'abonnement répond : résilié, il n'attend plus d'échéance, et un encaissement n'y est
	 * refusé que s'il passe ce que le client doit.
	 *
	 * @return array{string, array}
	 */
	private static function getPassRefusal(\selling\Sale $eSalePass, ?float $paid = NULL, ?bool $isRefund = NULL): array {

		if($eSalePass->isPassSubscription() === FALSE) {
			return ['passCreditNote', []];
		}

		\pass\PaymentLib::fillPaymentMode(new \Collection([$eSalePass]));

		if($eSalePass->isPassWallet()) {
			return ['method.passWallet', []];
		}

		if($paid === NULL) {

			$status = \pass\Pass::model()
				->whereId($eSalePass['pass'])
				->getValue('status');

			return [($status === \pass\Pass::CANCELED) ? 'passTooHigh' : 'passPartial', []];

		}

		$overpaid = \pass\PaymentLib::getOverpaidAmounts($eSalePass, $paid);

		if($overpaid !== []) {
			return ['passTooHigh', $overpaid];
		}

		$isRefundTooHigh = (
			$isRefund === TRUE and
			round($paid + \pass\PaymentLib::getRefundedOnCreditNotes(\pass\PaymentLib::getCreditNotes($eSalePass)), 2) < 0.0
		);

		return [$isRefundTooHigh ? 'passRefundTooHigh' : 'passPartial', []];

	}

	// La vente que règle l'élément, par sa facture quand il en est une, ou une vente vide
	public static function getSaleSettled(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e, bool $forUpdate = FALSE): \selling\Sale {

		$get = fn(\ModuleModel $m) => $forUpdate ? $m->getForUpdate() : $m->get();

		if($e instanceof \selling\Sale) {
			return $e;
		}

		if($e instanceof \invoicing\Invoicing) {

			$eInvoicing = $get(\invoicing\Invoicing::model()
				->select(['invoice'])
				->whereId($e));

			if($eInvoicing->empty() or $eInvoicing['invoice']->empty()) {
				return new \selling\Sale();
			}

			$eInvoice = $eInvoicing['invoice'];

		} else {
			$eInvoice = $e;
		}

		$eInvoice = $get(\selling\Invoice::model()
			->select(['sales'])
			->whereId($eInvoice));

		if($eInvoice->empty() or count($eInvoice['sales']) !== 1) {
			return new \selling\Sale();
		}

		return new \selling\Sale(['id' => first($eInvoice['sales'])]);

	}

	/**
	 * Ce que la souscription a de réglé hors de l'élément : la garde des échéances (`\pass\PaymentLib::acceptPaidAmount()`)
	 * se juge sur toute la vente, alors que la facture finale ne porte que le règlement qui la solde, ceux d'avant
	 * restant sur leur facture d'acompte. Chaque règlement garde sa vente (`associateDepositInvoice()`).
	 */
	private static function getPaidElsewhere(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e, \selling\Sale $eSale): float {

		if($e instanceof \selling\Sale) {
			return 0.0;
		}

		$ids = self::getAll($e, ['id'])->getIds();

		$paid = 0.0;

		foreach(Payment::model()
			->select(['id', 'amountIncludingVat'])
			->whereSale($eSale)
			->whereStatus(Payment::PAID)
			->getCollection() as $ePayment) {

			if(in_array($ePayment['id'], $ids, TRUE) === FALSE) {
				$paid += $ePayment['amountIncludingVat'];
			}

		}

		return round($paid, 2);

	}

	/**
	 * L'abonnement que règle l'élément, lu avant la transaction (`\pass\PassLib::getBySale()`), puis sa facture et sa
	 * vente, verrouillés dans cet ordre, celui de `\pass\PassLib::cancel()` et de `refundOverpaid()`, en premières
	 * lectures de la transaction. Sous REPEATABLE READ,
	 * la première lecture simple fixe l'instantané que liront toutes les suivantes : prise avant d'obtenir le verrou,
	 * elle laisserait le réglé d'avant l'écriture qu'on attendait. Pour une souscription, deux écritures de règlements
	 * simultanées, chacune une échéance, ne se jugent donc pas sur le même réglé (`acceptPaidWith()`), et la facture que le
	 * producteur crée (`\selling\InvoiceLib::create()`) les compte toutes. Un appelant qui ouvre sa transaction avant de
	 * régler prend lui-même ce verrou en tête (`\bank\ReconciliationLib`, `\cash\TransactionLib::reconciliateWithElement()`),
	 * sans quoi la lecture du lien fixe l'instantané. Ceux qui tiennent déjà la pièce, le lien ou le règlement quand ils
	 * règlent le prennent aussi avant eux : `\sumup\ReaderCheckoutLib`, `\sumup\LinkLib::settle()` et les appelants de
	 * `\cash\TransactionLib::reconciliate()`.
	 */
	private static function lockPassSubscription(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e, \pass\Pass $ePass): void {

		if($ePass->notEmpty()) {
			\pass\PassLib::lock($ePass);
		}

		self::getPassSale($e, forUpdate: TRUE);

	}

	/**
	 * La garde de la souscription (`\selling\Sale::acceptPaidAmount()`) sur ce que l'élément aurait de réglé si `$cPayment`
	 * s'ajoutait à ses règlements, chacun remplaçant celui de même identifiant. `$paid` reçoit ce réglé et `$isRefund` si
	 * `$cPayment` rend de l'argent au client (`getRefundsBefore()`), que le message d'un refus lit (`getPassRefusal()`).
	 */
	private static function acceptPaidWith(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e, \Collection $cPayment, ?float &$paid = NULL, ?bool &$isRefund = NULL): bool {

		$eSale = self::getPassSale($e);

		if($eSale->empty()) {
			return TRUE;
		}

		// Réglée par la cagnotte, la souscription ne reçoit que ses débits (`WalletLib::debitSale()`) : un règlement d'un autre
		// moyen, ou dont le moyen n'est pas encore choisi, est refusé, au cahier de caisse et au rapprochement bancaire qui
		// écrivent sans le formulaire et son étape `passWallet`, comme au lien de paiement et au TPE
		\pass\PaymentLib::fillPaymentMode(new \Collection([$eSale]));

		if($eSale->isPassWallet()) {

			$eMethodWallet = MethodLib::getByFqn($eSale['structure'], MethodLib::WALLET);

			if($cPayment->find(fn(Payment $ePayment) => $ePayment['method']->empty() or $ePayment['method']->is($eMethodWallet) === FALSE)->notEmpty()) {
				return FALSE;
			}

		}

		$replaced = [];

		foreach($cPayment as $ePayment) {
			if($ePayment->exists()) {
				$replaced[] = $ePayment['id'];
			}
		}

		$cPaymentCurrent = self::getAll($e, ['id', 'status', 'amountIncludingVat']);
		$cPaymentKept = $cPaymentCurrent->find(fn(Payment $ePayment) => in_array($ePayment['id'], $replaced, TRUE) === FALSE);

		$paid = round(self::getPaidElsewhere($e, $eSale) + self::sumPaid($cPaymentKept) + self::sumPaid($cPayment), 2);

		$refunds = round(self::sumRefunds($cPaymentKept)['paid'] + self::sumRefunds($cPayment)['paid'], 2);
		$refundsBefore = self::getRefundsBefore($e, $cPaymentCurrent);
		$isRefund = ($refundsBefore === NULL) ? NULL : ($refunds < $refundsBefore['paid']);

		return $eSale->acceptPaidAmount($paid, $isRefund ?? TRUE);

	}

	/**
	 * Un montant de plus encaissé sur l'élément, que sa souscription d'abonnement accepte (`acceptPaidWith()`) : le lien
	 * de paiement et l'envoi au TPE le lisent avant de partir, le prestataire encaissant ensuite sans refus possible, et
	 * le cahier de caisse avant d'écrire le règlement d'un rapprochement. Sans `$eMethod`, le moyen n'est pas choisi : la
	 * souscription d'un abonnement réglé par la cagnotte, qui n'accepte que la cagnotte, le refuse.
	 */
	public static function acceptAmountAdded(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e, float $amount, Method $eMethod = new Method()): bool {

		return self::acceptPaidWith($e, new \Collection([
			new Payment([
				'method' => $eMethod,
				'status' => Payment::PAID,
				'amountIncludingVat' => $amount,
			])
		]));

	}

	/**
	 * Un règlement existant, payé à ce montant ou au sien (`$amount` NULL), que sa vente accepte (`acceptPaidWith()`) : le
	 * rapprochement bancaire (`updateCashflow()`) et un justificatif à commission le lisent avant de l'écrire. `$paid` et
	 * `$isRefund` reçoivent ce qu'`acceptPaidWith()` a jugé.
	 */
	public static function acceptPaidAmount(Payment $ePayment, ?float $amount = NULL, ?float &$paid = NULL, ?bool &$isRefund = NULL): bool {

		$ePaymentRead = Payment::model()
			->select(['id', 'source', 'sale', 'invoice', 'invoicing', 'method', 'status', 'amountIncludingVat'])
			->whereId($ePayment)
			->get();

		if($ePaymentRead->empty()) {
			return TRUE;
		}

		$eElement = match($ePaymentRead['source']) {
			Payment::SALE => $ePaymentRead['sale'],
			Payment::INVOICE => $ePaymentRead['invoice'],
			Payment::INVOICING => $ePaymentRead['invoicing'],
			Payment::WALLET => new \selling\Sale(),
		};

		if($eElement->empty()) {
			return TRUE;
		}

		// Une ligne non payée peut ne porter aucun montant
		$amount ??= $ePaymentRead['amountIncludingVat'] ?? 0.0;

		// Un règlement déjà payé à ce montant ne change rien à sa vente
		if(
			$ePaymentRead['status'] === Payment::PAID and
			round($ePaymentRead['amountIncludingVat'], 2) === round($amount, 2)
		) {
			return TRUE;
		}

		return self::acceptPaidWith($eElement, new \Collection([
			new Payment([
				'id' => $ePaymentRead['id'],
				'method' => $ePaymentRead['method'],
				'status' => Payment::PAID,
				'amountIncludingVat' => $amount,
			])
		]), $paid, $isRefund);

	}

	/**
	 * La liste de l'API et du rejeu d'un envoi au TPE, dans la forme du formulaire.
	 */
	private static function getInputByList(array $list): array {

		$input = ['id' => [], 'payment' => [], 'method' => [], 'status' => [], 'amountIncludingVat' => [], 'paidAt' => [], 'transaction' => []];

		foreach(array_values($list) as $position => $payment) {

			$input['id'][$position] = $payment['id'] ?? NULL;
			// En entier : le texte « 05 » ne retrouverait pas le règlement 5
			$input['payment'][$position] = (($payment['id'] ?? '') === '') ? '' : (int)$payment['id'];
			$input['method'][$position] = $payment['method'] ?? NULL;
			$input['status'][$position] = $payment['status'] ?? NULL;
			$input['amountIncludingVat'][$position] = $payment['amountIncludingVat'] ?? NULL;
			$input['paidAt'][$position] = $payment['paidAt'] ?? NULL;
			$input['transaction'][$position] = $payment['transaction'] ?? NULL;

		}

		// Le gabarit que le formulaire poste en dernier et que `prepare()` écarte
		$input['payment'][] = '';

		return $input;

	}

	/** La liste dit chaque règlement remplaçable, et eux seuls, tel qu'il est enregistré. */
	private static function isListUnchanged(array $input, array $ids, \Collection $cPayment): bool {

		return (
			$ids !== [] and
			count($ids) === $cPayment->count() and
			array_diff($cPayment->getIds(), $ids) === [] and
			array_all($ids, fn(int $id, int $position) => self::isLineUnchanged($input, $position, $cPayment[$id]))
		);

	}

	/**
	 * La ligne redit le règlement tel qu'il est enregistré. Un montant se compare à ce que `prepare()` en lirait, sauf un
	 * blanc, qu'elle lit 0 et qui ne dit pas un règlement à 0.
	 */
	private static function isLineUnchanged(array $input, int $position, Payment $ePayment): bool {

		$amount = $input['amountIncludingVat'][$position] ?? NULL;

		return (
			var_filter($input['method'][$position] ?? NULL, '?int') === ($ePayment['method']->empty() ? NULL : $ePayment['method']['id']) and
			($input['status'][$position] ?? NULL) === $ePayment['status'] and
			var_filter($input['paidAt'][$position] ?? NULL, '?string') === $ePayment['paidAt'] and
			(
				($ePayment['amountIncludingVat'] === NULL) ?
					in_array($amount, [NULL, ''], TRUE) :
					(var_filter($amount, '?float') === $ePayment['amountIncludingVat'] and cast($amount, 'string') !== '')
			)
		);

	}

	/**
	 * Les règlements préparés, dans la forme de la liste de l'API, que l'envoi au TPE garde pour son rejeu
	 * (`\sumup\ReaderCheckout.payments`) : ce qu'un rejeu doit retrouver, et rien de ce qu'il relit lui-même. `reader`
	 * désigne la carte que le TPE paie (`$readerPosition`).
	 */
	public static function getList(\Collection $cPayment, ?int $readerPosition = NULL): array {

		$list = [];

		foreach($cPayment as $ePayment) {

			$list[] = [
				'id' => $ePayment->exists() ? $ePayment['id'] : NULL,
				'method' => $ePayment['method']['id'],
				'status' => $ePayment['status'],
				'amountIncludingVat' => $ePayment['amountIncludingVat'],
				'paidAt' => $ePayment['paidAt'],
				'transaction' => $ePayment['externalId'],
				'reader' => ($ePayment['position'] === $readerPosition),
			];

		}

		return $list;

	}

	private static function isPaidUnchanged(?array $paidBefore, Method $eMethod, float $amount, string $paidAt): bool {

		return (
			$paidBefore !== NULL and
			$paidBefore['method']->is($eMethod) and
			round($paidBefore['amountIncludingVat'], 2) === round($amount, 2) and
			$paidBefore['paidAt'] === $paidAt
		);

	}

	/**
	 * Une carte SumUp déclarée payée se rattache à une transaction libre de son montant et de son jour
	 * (`TerminalLib::getFreeTransactions()`) : aucune la refuse, une seule s'y rattache d'office, et parmi plusieurs, celle
	 * postée par `transaction` quand elle en fait partie. Sinon, le formulaire propose le choix sur la ligne
	 * (`transactions`), et l'API nomme les identifiants à poster.
	 */
	private static function searchSumupTransaction(\structure\Structure $eStructure, Payment $ePayment, float $amount, string $paidAt, ?string $transaction, array &$externalIdsChosen, string $origin): void {

		$wrapper = 'payment['.$ePayment['position'].']';

		$transactions = TerminalLib::getFreeTransactions($eStructure, $amount, $paidAt);

		if($transactions === NULL) {
			\Fail::log('Payment::externalId.unreachable', wrapper: $wrapper);
			return;
		}

		$transactions = array_values(array_filter($transactions, fn(array $transaction) => in_array($transaction['paymentExternalId'], $externalIdsChosen, TRUE) === FALSE));

		$externalIds = array_column($transactions, 'paymentExternalId');

		if($externalIds === []) {
			\Fail::log('Payment::externalId.notFound', wrapper: $wrapper);
			return;
		}

		if(count($externalIds) === 1) {
			$externalId = $externalIds[0];
		} else if(in_array($transaction, $externalIds, TRUE)) {
			$externalId = $transaction;
		} else {

			$ePayment['transactions'] = $transactions;

			if($origin === 'api') {
				\Fail::log('Payment::externalId.chooseApi', [$externalIds], wrapper: $wrapper);
			} else {
				\Fail::log('Payment::externalId.choose', wrapper: $wrapper);
			}

			return;

		}

		$ePayment['externalId'] = $externalId;
		$externalIdsChosen[] = $externalId;

	}

	/**
	 * L'empreinte des règlements d'une vente ou d'une facture, électronique comprise, que l'appelant lit avant `prepare()` et passe à
	 * `replaceCollection()`. Deux remplacements simultanés préparent chacun le leur sur le même état : le second,
	 * qui attend le verrou du premier, trouve l'état changé et se refuse au lieu d'effacer ce que le premier a écrit.
	 * Le panneau des règlements la prend à son ouverture : ce qu'une autre personne ajoute tant qu'il reste ouvert se
	 * refuse de même.
	 * Elle porte aussi ce qui fige un règlement (`Payment::acceptReplace()`), qu'un encaissement peut changer entre-temps.
	 * Relue dans la transaction qui écrit, l'empreinte se lit sous verrou (`$forUpdate`), l'élément déjà tenu, pour rendre
	 * la dernière version validée. Les règlements se verrouillent alors par leur identifiant : par leur vente, celle qui
	 * n'en a aucun tiendrait l'intervalle de l'index où s'insèrent ceux des ventes voisines, et deux premiers règlements
	 * simultanés s'interbloqueraient.
	 * Ces identifiants se lisent dans la vue de la transaction. Ouverte avant que l'élément soit tenu (`$viewBefore`), elle
	 * ignore un règlement noté depuis, que seule la lecture verrouillante par la vente rend.
	 */
	public static function getState(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e, bool $forUpdate = FALSE, bool $viewBefore = FALSE): string {

		$ids = ($forUpdate and $viewBefore === FALSE) ? self::getAll($e, ['id'])->getIds() : NULL;

		if($e instanceof \invoicing\Invoicing) {
			Payment::model()->whereStructure(\structure\Structure::getConnected());
		}

		Payment::model()
			->select(['id', 'method', 'status', 'amountIncludingVat', 'paidAt', 'updatable', 'locked', 'closed', 'externalId'])
			->whereSale($e, if: $e instanceof \selling\Sale)
			->whereInvoice($e, if: $e instanceof \selling\Invoice)
			->whereInvoicing($e, if: $e instanceof \invoicing\Invoicing)
			->sort(['id' => SORT_ASC]);

		if($ids !== NULL) {
			Payment::model()
				->whereId('IN', $ids)
				->option('index-force', ['id']);
		}

		if($forUpdate) {
			Payment::model()->option('for-update');
		}

		$cPayment = Payment::model()->getCollection();

		$state = [];

		foreach($cPayment as $ePayment) {
			$state[] = $ePayment->extracts(['id', 'status', 'amountIncludingVat', 'paidAt', 'updatable', 'locked', 'closed', 'externalId']) + ['method' => $ePayment['method']['id']];
		}

		return hash('sha256', json_encode($state));

	}

	/**
	 * Parmi des ventes que l'appelant tient, avec leur `paymentStatus` lu sous ce verrou, celles qui peuvent porter un
	 * règlement. Elles seules se verrouillent par leur vente : une vente sans règlement tiendrait l'intervalle de l'index
	 * où s'insèrent ceux des ventes voisines (`getState()`).
	 *
	 * Un règlement noté sur la vente depuis que la transaction a fixé sa vue n'y paraît pas, mais il a changé le statut de
	 * la vente avec lui. Le statut seul ne suffit pas non plus : une vente facturée n'en a pas, quand sa facture ou elle
	 * porte un règlement.
	 */
	public static function filterWithPayment(\Collection $cSale): \Collection {

		$cSale->expects(['paymentStatus']);

		if($cSale->empty()) {
			return $cSale;
		}

		$salesPayment = Payment::model()
			->select('sale')
			->whereSale('IN', $cSale)
			->getColumn('sale')
			->getIds();

		return $cSale->find(fn(\selling\Sale $eSale) => (
			$eSale['paymentStatus'] !== NULL or
			in_array($eSale['id'], $salesPayment)
		));

	}
	/**
	 * Le document peut-il porter un règlement ? Il est verrouillé ici, et son statut lu sous ce verrou
	 * (`filterWithPayment()`). À demander avant de modifier ou de supprimer des règlements par leur vente ou leur facture.
	 */
	public static function hasPaymentForUpdate(\selling\Sale|\selling\Invoice $e): bool {

		if($e instanceof \selling\Sale) {

			$eSaleLocked = \selling\Sale::model()
				->select(['id', 'paymentStatus'])
				->whereId($e['id'])
				->getForUpdate();

			return (
				$eSaleLocked->notEmpty() and
				self::filterWithPayment(new \Collection([$eSaleLocked]))->notEmpty()
			);

		}

		$eInvoiceLocked = \selling\Invoice::model()
			->select(['id', 'paymentStatus'])
			->whereId($e['id'])
			->getForUpdate();

		return (
			$eInvoiceLocked->notEmpty() and
			(
				$eInvoiceLocked['paymentStatus'] !== NULL or
				Payment::model()
					->whereInvoice($eInvoiceLocked)
					->exists()
			)
		);

	}

	/**
	 * Le réglé d'une souscription d'abonnement que la cagnotte règle, sa vente tenue ici : ce que la cagnotte ne règle pas
	 * une seconde fois (`\pass\PassLib::debitWallet()`, `WalletLib::debitSale()`), et ce dont elle rend l'excédent
	 * (`\pass\PassLib::refundWallet()`).
	 *
	 * Les règlements se verrouillent par leur identifiant, comme dans `getState()` : par leur vente, la lecture tiendrait
	 * l'intervalle de l'index où s'insèrent ceux des ventes voisines, et un débit voisin, qui tient déjà la signature que
	 * celui-ci attend, s'interbloquerait avec lui.
	 *
	 * Les identifiants se lisent dans la vue de la transaction, qui ignore un règlement validé depuis qu'elle est fixée.
	 * L'appelant tient donc la fiche du client avant sa première lecture simple : seule la cagnotte règle une telle
	 * souscription (`acceptPaidWith()`), et elle ne le fait que sous cette fiche. Ne vaut pour aucune autre vente, que la
	 * caisse et la banque règlent sans la tenir.
	 */
	public static function getPaidForUpdate(\selling\Sale $eSale): float {

		if(\selling\Sale::model()->lockForUpdate($eSale) === FALSE) {
			return 0.0;
		}

		$ids = Payment::model()
			->whereSale($eSale)
			->getColumn('id');

		// Le statut se juge sous le verrou : la vue peut dater d'avant un règlement passé à payé
		return round(Payment::model()
			->select(['id', 'amountIncludingVat'])
			->whereId('IN', $ids)
			->whereSale($eSale)
			->whereStatus(Payment::PAID)
			->option('index-force', ['id'])
			->option('for-update')
			->getCollection()
			->sum('amountIncludingVat'), 2);

	}

	public static function getAll(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e, ?array $selection = NULL, mixed $index = NULL): \Collection {

		$selection ??= Payment::getSelection();

		if($e instanceof \invoicing\Invoicing) {
			Payment::model()->whereStructure(\structure\Structure::getConnected());
		}

		return Payment::model()
			->select($selection)
			->whereSale($e, if: $e instanceof \selling\Sale)
			->whereInvoice($e, if: $e instanceof \selling\Invoice)
			->whereInvoicing($e, if: $e instanceof \invoicing\Invoicing)
			->sort(['id' => SORT_ASC])
			->getCollection(index: $index);

	}

	public static function getAllByElements(\Collection $cInvoice, \Collection $cSale, \Collection $cInvoicing): \Collection {

		$selection = Payment::getSelection() + [
			'cashflow' => ['id', 'date', 'memo', 'amount', 'account' => ['accountNumber']],
			'methodWallet' => ['amount', 'source'],
		];

		if($cInvoice->empty()) {

			$cPaymentInvoice = new \Collection();

		} else {

			$cPaymentInvoice = Payment::model()
				->select($selection)
				->where(fn() => 'm1.invoice IN ('.join(', ', $cInvoice->getIds()).')', if: $cInvoice->notEmpty())
				->sort(['id' => SORT_ASC])
				->getCollection(index: ['invoice', 'id']);

		}

		if($cSale->empty()) {

			$cPaymentSale = new \Collection();

		} else {

			$cPaymentSale = Payment::model()
				->select($selection)
				->where(fn() => 'm1.sale IN ('.join(', ', $cSale->getIds()).')', if: $cSale->notEmpty())
				->sort(['id' => SORT_ASC])
				->getCollection(index: ['sale', 'id']);

		}

		if($cInvoicing->empty()) {

			$cPaymentInvoicing = new \Collection();

		} else {

			$cPaymentInvoicing = Payment::model()
				->select($selection)
				->whereStructure(\structure\Structure::getConnected())
				->where(fn() => 'm1.invoicing IN ('.join(', ', $cInvoicing->getIds()).')', if: $cInvoicing->notEmpty())
				->sort(['id' => SORT_ASC])
				->getCollection(index: ['invoicing', 'id']);

		}

		return new \Collection([
			Payment::INVOICE => $cPaymentInvoice,
			Payment::SALE => $cPaymentSale,
			Payment::INVOICING => $cPaymentInvoicing,
		]);

	}

	public static function getNotPaid(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e): Payment {

		if($e instanceof \invoicing\Invoicing) {
			Payment::model()->whereStructure(\structure\Structure::getConnected());
		}

		return Payment::model()
			->select(Payment::getSelection())
			->whereSale($e, if: $e instanceof \selling\Sale)
			->whereInvoice($e, if: $e instanceof \selling\Invoice)
			->whereInvoicing($e, if: $e instanceof \invoicing\Invoicing)
			->whereStatus(Payment::NOT_PAID)
			->get();

	}

	public static function getByMethod(\selling\Sale|\selling\Invoice $e, \payment\Method $eMethod): Payment {

		return Payment::model()
			->select(Payment::getSelection())
			->whereSale($e, if: $e instanceof \selling\Sale)
			->whereInvoice($e, if: $e instanceof \selling\Invoice)
			->whereMethod($eMethod)
			->sort(['createdAt' => SORT_DESC])
			->get();
	}

	public static function delegateBySale(): PaymentModel {

		return Payment::model()
			->select(Payment::getSelection() + PaymentMarketLib::selectSales() + OnlineRefundLib::selectCharge() + TerminalLib::selectCheckout())
			->sort(['id' => SORT_ASC])
			->delegateCollection('sale', 'id');

	}

	public static function delegateByInvoice(): PaymentModel {

		return Payment::model()
			->select(Payment::getSelection() + OnlineRefundLib::selectCharge() + TerminalLib::selectCheckout())
			->sort(['id' => SORT_ASC])
			->delegateCollection('invoice', 'id');

	}

	public static function delegateByFinalInvoice(): PaymentModel {

		return Payment::model()
			->select(Payment::getSelection() + OnlineRefundLib::selectCharge() + TerminalLib::selectCheckout())
			->sort(['id' => SORT_ASC])
			->delegateCollection('invoiceFinal', 'id');

	}

	public static function delegateByInvoicing(): PaymentModel {

		return Payment::model()
			->select(Payment::getSelection() + OnlineRefundLib::selectCharge() + TerminalLib::selectCheckout())
			->whereStructure(\structure\Structure::getConnected())
			->sort(['id' => SORT_ASC])
			->delegateCollection('invoicing', 'id');

	}

	/**
	 * Ajoute un paiement
	 * Si les modes de règlement sont fournis, ils doivent être garantis par une transaction
	 */
	public static function createForTransaction(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e, Payment $ePayment): void {

		if($e instanceof \selling\Sale or $e instanceof \selling\Invoice) {

			$e->expects(['structure', 'customer']);

			$ePayment->merge([
				'customer' => $e['customer'],
				'structure' => $e['structure'],
			]);

		}

		if($e instanceof \selling\Sale) {

			$ePayment['sale'] = $e;
			$ePayment['source'] = Payment::SALE;

		} else if($e instanceof \selling\Invoice) {

			switch($e['profile']) {

				case \selling\Invoice::FINAL :

					$ePayment['invoice'] = $e;
					$ePayment['invoiceProfile'] = Payment::FINAL;
					$ePayment['invoiceFinal'] = $e;

					if(count($e['sales']) === 1) {
						$ePayment['sale'] = new \selling\Sale(['id' => first($e['sales'])]);
					} else {
						$ePayment['sale'] = new \selling\Sale();
					}

					break;

				case \selling\Invoice::DEPOSIT :
					throw new \UnsupportedException();

			}

			$ePayment['source'] = Payment::INVOICE;

		} else if($e instanceof \invoicing\Invoicing) {

			$eStructure = \structure\Structure::getConnected();

			$ePayment->merge([
				'customer' => $e['invoice']->notEmpty() ? $e['invoice']['customer'] : new \selling\Customer(),
				'structure' => $eStructure,
			]);

			$ePayment['invoicing'] = $e;
			$ePayment['source'] = Payment::INVOICING;

			// La vente de sa facture, comme la garde un règlement que l'envoi a porté sur la facture électronique
			// (`associateInvoicing()`) : un abonnement compte ses règlements et ses remboursements par elle
			// (`\pass\PaymentLib::getPaid()`, `getCreditNotes()`), quelle que soit la voie qui les note
			$ePayment['sale'] = self::getSaleSettled($e);

		}

		PaymentLib::create($ePayment);

	}

	public static function createCollectionForTransaction(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e, \Collection $cPayment): void {

		foreach($cPayment as $ePayment) {
			self::createForTransaction($e, $ePayment);
		}

	}

	/**
	 * `$state` est l'empreinte que l'appelant a lue avant `prepare()` (`getState()`) : relue sous le verrou de l'élément,
	 * une empreinte changée dit qu'un autre remplacement est passé entre-temps, et rien ne s'écrit.
	 *
	 * Des règlements que la liste redit sans les changer (`$isUnchanged`, rendu par `prepare()`) ne s'écrivent pas, et la
	 * pièce garde son statut enregistré, même quand il ne suit plus ses règlements.
	 */
	public static function replaceCollection(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e, \Collection $cPayment, array $updateAdditional = [], ?string $state = NULL, bool $isUnchanged = FALSE): void {

		$cPayment->expects([
			'method', 'amountIncludingVat', 'status'
		]);

		if(
			$e instanceof \selling\Invoice and
			$e['profile'] === \selling\Invoice::DEPOSIT
		) {
			throw new \UnsupportedException();
		}

		if($e instanceof \invoicing\Invoicing) {
			$eStructure = \structure\Structure::getConnected();
		} else {
			$eStructure = $e['structure'];
		}

		$ePass = \pass\PassLib::getBySale(self::getSaleSettled($e, FALSE));

		// L'appelant qui a ouvert sa transaction a pu y lire avant que l'élément soit tenu (`\ApiRoute::writeRoute()`)
		$viewBefore = Payment::model()->inCallerTransaction();

		Payment::model()->beginTransaction();

			self::lockPassSubscription($e, $ePass);

			if(
				$e instanceof \invoicing\Invoicing === FALSE and
				TerminalLib::checkNotSentByElement($e) === FALSE
			) {
				Payment::model()->commit();
				return;
			}

			if(
				$state !== NULL and
				(
					self::getState($e, forUpdate: TRUE, viewBefore: $viewBefore) !== $state or
					self::checkUnderLock($e, fn($eElement) => $eElement->acceptUpdatePayment()) === FALSE
				)
			) {
				Payment::fail('concurrent');
				Payment::model()->commit();
				return;
			}

			if($isUnchanged) {
				Payment::model()->commit();
				return;
			}

			if(
				in_array('externalId', $updateAdditional, TRUE) and
				self::checkExternalIdsFree($eStructure, $cPayment) === FALSE
			) {
				Payment::model()->commit();
				return;
			}

			// On maintient une liste des paiements à mettre à jour
			$cPaymentCurrent = PaymentTransactionLib::getAll($e, index: 'id');
			$cPaymentToDelete = $cPaymentCurrent->find(fn($ePayment) => $ePayment->acceptReplace());

			$eSalePass = self::getPassSale($e);

			// L'écran et l'API corrigent les règlements d'un abonnement soldé et n'y ajoutent rien. Il se lit sur sa finale, ou
			// sur sa vente et ses avoirs tant qu'il n'est pas facturé (`checkPassSaleAdded()`). Une pièce hors abonnement et une
			// correction ne coûtent aucune lecture de plus
			$cPaymentAdded = ($state !== NULL and $ePass->notEmpty()) ? self::getPaymentsAdded($cPayment, $cPaymentCurrent) : new \Collection();

			if($cPaymentAdded->notEmpty()) {

				if(
					$e instanceof \selling\Invoice and
					$e->acceptUpdatePaymentUnsettled() === FALSE
				) {
					Payment::fail('passSettled');
					Payment::model()->commit();
					return;
				}

				if(
					$e instanceof \selling\Sale and
					self::checkPassSaleAdded($e, $cPaymentAdded) === FALSE
				) {
					Payment::model()->commit();
					return;
				}

			}

			// La garde de `prepare()` rejouée sous le verrou : un appelant sans `$state` a pu la juger sur des règlements
			// qu'un autre remplacement a changés depuis. Ce qui reste à rendre sur un avoir ne se juge qu'ici, à l'écran et par
			// l'API : il change avec les règlements de l'abonnement, qui ne sont pas dans l'empreinte de l'avoir
			$paidRefused = $eSalePass->empty() ? NULL : self::getPaidRefused($eSalePass, $cPayment, $cPaymentCurrent->find(fn(Payment $ePayment) => $ePayment->acceptReplace() === FALSE), self::getRefundsBefore($e, $cPaymentCurrent), self::getPaidElsewhere($e, $eSalePass), withRefund: $state !== NULL);

			if($paidRefused !== NULL) {
				Payment::fail(...self::getPassRefusal($eSalePass, ...$paidRefused));
				Payment::model()->commit();
				return;
			}

			// L'écran et l'API, seuls à passer `$state`, ne défont pas un choix du trop-perçu que la comptabilité a déjà
			// écrit. Les autres appelants ne peuvent pas refuser : `OverpaidLib::reset()` laisse alors le choix figé
			if(
				$state !== NULL and
				$e instanceof \invoicing\Invoicing === FALSE and
				OverpaidLib::acceptPayments($e, $cPaymentCurrent->find(fn(Payment $ePayment) => $ePayment->acceptReplace() === FALSE), $cPayment) === FALSE
			) {
				Payment::fail('overpaidAllocationFrozen');
				Payment::model()->commit();
				return;
			}

			self::withoutRecalculate(function() use($e, $eStructure, $cPayment, $cPaymentToDelete, $updateAdditional): void {

				if($cPayment->notEmpty()) {

					foreach($cPayment as $ePayment) {

						if($ePayment->exists()) {

							// Un règlement se juge tel que la base le porte, où `$cPaymentToDelete` l'a lu : `prepare()` peut
							// rattacher une carte SumUp déclarée payée à sa transaction, ce qui la fige une fois écrite
							if($cPaymentToDelete->offsetExists($ePayment['id']) === FALSE) {
								throw new \UnsupportedException();
							}

							// Propriétés nécessaires pour la mise à jour
							if($e instanceof \selling\Sale) {
								$ePayment['sale'] = $e;
							} else if($e instanceof \selling\Invoice) {
								$ePayment['invoice'] = $e;
							} else if($e instanceof \invoicing\Invoicing) {
								$ePayment['invoicing'] = $e;
								$ePayment['updatable'] = FALSE;
								$updateAdditional[] = 'updatable';
							}

							$cPaymentToDelete->offsetUnset($ePayment['id']);

							PaymentLib::update($ePayment, array_merge(['method', 'amountIncludingVat', 'status', 'paidAt'], $updateAdditional));

						} else {
							self::createForTransaction($e, $ePayment);
						}

						self::notify('paymentReplaced', $e, $ePayment);

					}

				}

				if($cPaymentToDelete->notEmpty()) {

					self::notify('paymentsRemoved', $eStructure, $e, $cPaymentToDelete);

					PaymentLib::deleteCollection($e, $cPaymentToDelete);

				}

			});

			PaymentTransactionLib::recalculate($e);

			self::notify('paymentsReplaced', $eStructure, $e);

		Payment::model()->commit();

	}

	/**
	 * Ce que l'écran et l'API n'ajoutent pas à la vente d'un abonnement sans facture ni à ses avoirs, que la garde des
	 * montants accepterait (`\pass\PaymentLib::getPaidAmountAccepted()`) :
	 * - soldé, un règlement, jusqu'au prix sur un abonnement en cours, et un remboursement sur un abonnement résilié ;
	 * - à trop-perçu, un remboursement sur la vente : il se note sur ses avoirs, par « Noter le remboursement » de la fiche
	 *   (`\pass\PassLib::refundOverpaid()`) ou par leurs propres règlements, qu'un administrateur seul écrit
	 *   (`\selling\Sale::canUpdatePayment()`), ce que dit le refus.
	 *
	 * Un règlement négatif ne reprend donc sur la vente un chèque revenu impayé, que la comptabilité a figé, que si
	 * l'abonnement n'est ni soldé ni à trop-perçu.
	 */
	private static function checkPassSaleAdded(\selling\Sale $eSale, \Collection $cPaymentAdded): bool {

		['settled' => $settled, 'overpaid' => $overpaid] = \pass\PaymentLib::getCoverageBySale($eSale);

		if($settled !== []) {
			Payment::fail('passSaleSettled');
			return FALSE;
		}

		if(
			$overpaid === [] or
			$eSale->isPassCreditNote() or
			$cPaymentAdded->contains(fn(Payment $ePayment) => ($ePayment['amountIncludingVat'] ?? 0.0) < 0.0) === FALSE
		) {
			return TRUE;
		}

		Payment::fail('passRefundRecord');

		return FALSE;

	}

	/**
	 * Un règlement reçu pour un abonnement, sur sa vente, sa facture ou sa facture électronique, ne se corrige pas en montant
	 * négatif, à l'écran comme par l'API et quel que soit l'état de l'abonnement : il noterait un remboursement que la vente
	 * ou la facture soldée refuse à une ligne ajoutée (`checkPassSaleAdded()`, `\selling\Invoice::acceptUpdatePaymentUnsettled()`).
	 * Son montant se corrige à la baisse, et une ligne déjà négative se corrige encore. La garde des montants
	 * (`\pass\PaymentLib::getPaidAmountAccepted()`) ne lit que le total, et ne voit pas une ligne changer de sens. Les
	 * montants lus sont ceux que l'écriture trouve sous le verrou : l'empreinte des règlements (`getState()`) les porte.
	 *
	 * @param array<int, ?float> $amountsCurrent Le montant de chaque règlement enregistré, par identifiant
	 */
	private static function checkPassSaleReceived(\selling\Sale $eSalePass, \Collection $cPayment, array $amountsCurrent): bool {

		if($eSalePass->empty() or $eSalePass->isPassSubscription() === FALSE) {
			return TRUE;
		}

		foreach($cPayment as $ePayment) {

			if(
				$ePayment->exists() and
				($amountsCurrent[$ePayment['id']] ?? 0.0) > 0.0 and
				($ePayment['amountIncludingVat'] ?? 0.0) < 0.0
			) {
				Payment::fail('passReceivedNegative', wrapper: 'payment['.$ePayment['position'].']');
				return FALSE;
			}

		}

		return TRUE;

	}

	// Les règlements que la pièce n'a pas encore, et ceux en attente ou en échec qui deviennent payés
	private static function getPaymentsAdded(\Collection $cPayment, \Collection $cPaymentCurrent): \Collection {

		return $cPayment->find(fn(Payment $ePayment) => (
			$ePayment->exists() === FALSE or
			(
				$ePayment['status'] === Payment::PAID and
				$cPaymentCurrent[$ePayment['id']]['status'] !== Payment::PAID
			)
		));

	}

	/**
	 * Une transaction SumUp ne paie qu'un règlement (`externalId` est unique) : celle qu'un autre enregistrement a prise
	 * depuis la recherche de `prepare()` se refuse sur sa ligne, avant toute écriture. Les enregistrements d'une même
	 * structure passent un par un sous le verrou de son compte SumUp, pour que le second lise l'écriture du premier au
	 * lieu de buter sur l'index unique, ce qui lèverait une exception au milieu des écritures.
	 *
	 * Les règlements portent `externalId` quand l'appelant demande de l'écrire (`$updateAdditional`).
	 */
	private static function checkExternalIdsFree(\structure\Structure $eStructure, \Collection $cPayment): bool {

		$cPaymentExternal = $cPayment->find(fn(Payment $ePayment) => $ePayment['externalId'] !== NULL);

		if($cPaymentExternal->empty()) {
			return TRUE;
		}

		TerminalLib::lockAccount($eStructure);

		$paymentsWritten = $cPaymentExternal->find(fn(Payment $ePayment) => $ePayment->exists())->getIds();

		$externalIdsTaken = Payment::model()
			->whereExternalId('IN', $cPaymentExternal->getColumn('externalId'))
			->whereId('NOT IN', $paymentsWritten, if: $paymentsWritten !== [])
			->getColumn('externalId');

		foreach($cPaymentExternal as $ePayment) {

			if(in_array($ePayment['externalId'], $externalIdsTaken, TRUE)) {
				\Fail::log('Payment::externalId.notFound', wrapper: 'payment['.$ePayment['position'].']');
			}

		}

		return ($externalIdsTaken === []);

	}

	public static function updateCashflow(Payment $ePayment, \bank\Cashflow $eCashflow, bool $updatable = TRUE): void {

		$ePayment->expects(['closed', 'locked', 'cash', 'invoicing']);

		$ePayment['cashflow'] = $eCashflow;
		$properties = ['cashflow'];

		$ePayment->expects(['source', 'sale', 'invoice', 'invoicing']);

		$eElement = match($ePayment['source']) {
			Payment::SALE => $ePayment['sale'],
			Payment::INVOICE => $ePayment['invoice'],
			Payment::INVOICING => $ePayment['invoicing'],
			Payment::WALLET => new \selling\Sale(),
		};

		$ePass = $eElement->empty() ? new \pass\Pass() : \pass\PassLib::getBySale(self::getSaleSettled($eElement, FALSE));

		Payment::model()->beginTransaction();

		// `PaymentLib::update()` n'accepte d'écrire sur un règlement clos ou verrouillé que le seul
		// rattachement bancaire, et sort sans rien dire dès qu'une autre propriété l'accompagne :
		// une propriété de plus ici ferait donc perdre le rattachement lui-même.
		if($ePayment['closed'] === FALSE and $ePayment['locked'] === FALSE) {

			// Le verrou de la souscription, pris avant tout règlement, dans l'ordre de `replaceCollection()` : verrouiller
			// le règlement d'abord ferait attendre deux gestes l'un sur l'autre
			if($eElement->notEmpty()) {
				self::lockPassSubscription($eElement, $ePass);
			}

			// Le règlement passe payé à son montant : une ligne non payée d'une souscription d'abonnement ne la règle pas
			// en partie
			if(self::acceptPaidAmount($ePayment, paid: $paid, isRefund: $isRefund) === FALSE) {

				Payment::model()->commit();

				[$fail, $arguments] = self::getPassRefusal(self::getPassSale($eElement), $paid, $isRefund);
				throw new \FailAction('payment\Payment::'.$fail, $arguments);

			}

			$ePayment['status'] = Payment::PAID;
			$properties[] = 'status';

			if($eCashflow->notEmpty()) {

				$ePayment['paidAt'] = $eCashflow['date'];
				$ePayment['updatable'] = FALSE;

				$properties[] = 'paidAt';
				$properties[] = 'updatable';

			} else if($ePayment['cash']->empty() and $ePayment['invoicing']->empty()) {

				// Le cahier de caisse (cash\TransactionLib) et la facture électronique (replaceCollection())
				// figent aussi le règlement, pour leur compte : détacher de la banque ne les libère pas
				$ePayment['updatable'] = $updatable;
				$properties[] = 'updatable';

			}

		}

		PaymentLib::update($ePayment, $properties);

		Payment::model()->commit();

	}

	/**
	 * Découpe le règlement payé d'une vente ou d'une facture en autant de règlements du même mode que de montants, dans leur
	 * ordre : le premier reste le règlement lui-même, les suivants naissent à sa date. Leur somme est celle du
	 * règlement, la pièce reste donc réglée de même. Une vente scellée se signe de nouveau, sa signature portant
	 * le montant de chaque règlement (`\selling\SaleLib::getSignatureData()`).
	 *
	 * L'appelant a relu le règlement sous verrou et l'a trouvé libre : ni rattaché, ni clos, ni verrouillé, ni
	 * écrit en comptabilité, ni transmis à la plateforme agréée.
	 *
	 * @param float[] $amounts
	 * @return \Collection Les règlements dans l'ordre des montants
	 */
	public static function split(\selling\Sale|\selling\Invoice $e, Payment $ePayment, array $amounts): \Collection {

		$ePayment->expects(['source', 'sale', 'invoice', 'method', 'amountIncludingVat', 'status', 'paidAt', 'closed', 'locked', 'accountingHash', 'partnerId']);

		$source = ($e instanceof \selling\Sale) ? Payment::SALE : Payment::INVOICE;

		if(
			count($amounts) < 2 or
			min($amounts) <= 0.0 or
			round(array_sum($amounts), 2) !== round($ePayment['amountIncludingVat'], 2) or
			$ePayment['source'] !== $source or
			$ePayment[$source]->is($e) === FALSE or
			$ePayment['status'] !== Payment::PAID or
			$ePayment->acceptReconciliate() === FALSE or
			$ePayment['closed'] or
			$ePayment['locked'] or
			$ePayment['accountingHash'] !== NULL or
			$ePayment['partnerId'] !== NULL
		) {
			throw new \UnsupportedException();
		}

		Payment::model()->beginTransaction();

			$cPayment = self::withoutRecalculate(function() use($e, $ePayment, $amounts): \Collection {

				$cPayment = new \Collection();

				$ePayment['amountIncludingVat'] = round(array_shift($amounts), 2);
				PaymentLib::update($ePayment, ['amountIncludingVat']);

				$cPayment[] = $ePayment;

				foreach($amounts as $amount) {

					$ePaymentSplit = new Payment([
						'method' => $ePayment['method'],
						'amountIncludingVat' => round($amount, 2),
						'status' => Payment::PAID,
						'paidAt' => $ePayment['paidAt'],
					]);

					self::createForTransaction($e, $ePaymentSplit);

					$cPayment[] = $ePaymentSplit;

				}

				return $cPayment;

			});

			self::recalculate($e);

			if($e instanceof \selling\Sale and $e['secured']) {
				\selling\SaleLib::sign(\selling\SaleLib::getById($e['id']));
			}

		Payment::model()->commit();

		return $cPayment;

	}

	/**
	 * Ajoute des règlements, qui remplacent les règlements non payés de l'élément. Ceux d'une vente facturée sont passés à
	 * sa facture, qui se recalcule sans eux.
	 *
	 * Un règlement partiel d'une souscription d'abonnement est refusé (`acceptPaidWith()`), sauf quand le prestataire a
	 * déjà encaissé le montant de lui-même (`$collected`) : le paiement d'un lien (`LinkLib::paymentSucceed()`) et le
	 * rejeu d'une transaction du TPE (`\sumup\ReaderCheckoutLib`). Le refuser laisserait l'argent chez le prestataire
	 * sans règlement, et le webhook ou le rejeu reviendrait sans fin. Ces deux voies sont gardées en amont : le lien
	 * d'une souscription porte des échéances entières ou tout le reste dû (`Link::amountIncludingVat`), et le montant
	 * que le panneau « Encaisser au TPE » envoie aussi (`\sumup\ReaderCheckout::amount`). La part d'un débit de carte
	 * (`\stripe\PassCardLib`) passe de même : elle existe déjà chez Stripe, au montant que `\pass\PaymentLib::lockCard()` a
	 * lu. Le cahier de caisse n'en profite pas : c'est l'utilisateur qui y attribue une transaction à un document, et la
	 * refuser la laisse en attente (`\cash\TransactionLib::reconciliateWithElement()`).
	 */
	public static function addCollection(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e, \Collection $cPayment, bool $collected = FALSE): void {

		if($cPayment->empty()) {
			return;
		}

		$cPayment->expects([
			'method', 'amountIncludingVat', 'status'
		]);

		$ePass = \pass\PassLib::getBySale(self::getSaleSettled($e, FALSE));

		Payment::model()->beginTransaction();

			self::lockPassSubscription($e, $ePass);

			// Sous le verrou : deux ajouts simultanés, un lien et le cahier de caisse, se jugent chacun sur le réglé de l'autre
			if(
				$collected === FALSE and
				self::acceptPaidWith($e, $cPayment, $paid, $isRefund) === FALSE
			) {

				// Rien n'est écrit : `commit()` ferme ce niveau, quand `rollBack()` déferait aussi la transaction d'un appelant
				Payment::model()->commit();

				[$fail, $arguments] = self::getPassRefusal(self::getPassSale($e), $paid, $isRefund);
				throw new \FailAction('payment\Payment::'.$fail, $arguments);

			}

			$cPaymentNotPaid = self::getAll($e)->find(fn(Payment $ePayment) => $ePayment['status'] === Payment::NOT_PAID);

			foreach($cPaymentNotPaid as $ePaymentNotPaid) {

				if(
					$e instanceof \selling\Sale and
					$ePaymentNotPaid['source'] !== Payment::SALE
				) {
					PaymentLib::delete($ePaymentNotPaid);
				} else {
					PaymentLib::deleteInternal($ePaymentNotPaid);
				}

			}

			self::withoutRecalculate(function() use($e, $cPayment): void {

				foreach($cPayment as $ePayment) {
					self::createForTransaction($e, $ePayment);
				}

			});

			PaymentTransactionLib::recalculate($e);

		Payment::model()->commit();

	}

	public static function updateNotPaidMethod(\selling\Sale|\selling\Invoice $e, \payment\Method $eMethod): void {

		if($eMethod->acceptManualUpdate() === FALSE) {
			throw new \UnsupportedException();
		}

		$ePass = \pass\PassLib::getBySale(self::getSaleSettled($e, FALSE));

		Payment::model()->beginTransaction();

			// Les verrous de « Marquer payé » (`updatePaid()`), pris dans le même ordre : l'abonnement, sa vente, puis la
			// vente ou la facture, dont un règlement payé entre-temps n'est pas remplacé par un règlement non payé
			self::lockPassSubscription($e, $ePass);

			if(
				$e->model()->reloadForUpdate($e, ['paymentStatus']) === FALSE or
				$e['paymentStatus'] === \selling\Sale::PAID or
				$e['paymentStatus'] === \selling\Sale::PARTIAL_PAID or
				$e['paymentStatus'] === \selling\Sale::OVERPAID
			) {
				Payment::model()->commit();
				return;
			}

			if($e['paymentStatus'] === \selling\Sale::NEVER_PAID) {

				self::reset($e, NULL);

			} else {

				if($eMethod->empty()) {
					self::deleteAll($e);
				} else {

					$cPayment = new \Collection([
						new Payment([
							'method' => $eMethod,
							'status' => Payment::NOT_PAID,
							'paidAt' => NULL,
							'amountIncludingVat' => NULL,
						])
					]);

					self::replaceCollection($e, $cPayment);

				}

			}

		Payment::model()->commit();

	}

	/**
	 * « Marquer payé » sur une carte SumUp d'une structure reliée à SumUp cherche sa transaction comme le formulaire
	 * (`prepare()`), avant la transaction SQL de `updatePaid()` : SumUp ne fait attendre aucun verrou. Rend la
	 * transaction à rattacher, un tableau vide quand il n'y a rien à chercher, et NULL quand le règlement ne se marque
	 * pas payé : aucune transaction libre, ou plusieurs, entre lesquelles le formulaire des règlements fait choisir.
	 * La transaction se cherche au jour du paiement, aujourd'hui sauf quand le geste groupé en indique un autre.
	 */
	public static function searchPaid(\selling\Sale|\selling\Invoice $e, ?string $paidAt = NULL): ?array {

		$ePayment = self::getNotPaid($e);

		if(
			$ePayment->empty() or
			$ePayment['method']->empty() or
			$ePayment['method']['fqn'] !== MethodLib::SUMUP_CARD
		) {
			return [];
		}

		if(TerminalLib::acceptTransactions($e['structure']) === FALSE) {
			return [];
		}

		// Une facture finale ne doit que son net, ses acomptes étant réglés sur leurs propres factures, et celle d'un
		// abonnement que ce que dit sa fiche, les avoirs de ses livraisons déduits (`getRemainingByElement()`)
		$e->model()
			->select('paymentAmount', 'priceIncludingVat', ...(($e instanceof \selling\Invoice) ? ['netPriceIncludingVat'] : []))
			->get($e);

		$amount = self::getRemainingByElement($e);

		if($amount <= 0.0) {
			return [];
		}

		$transactions = TerminalLib::getFreeTransactions($e['structure'], $amount, $paidAt ?? \Clock::date());

		if($transactions === NULL) {
			$e::fail('paymentTerminalUnreachable', [$e]);
			return NULL;
		}

		if($transactions === []) {
			$e::fail('paymentTerminalNotFound', [$e]);
			return NULL;
		}

		if(count($transactions) > 1) {
			$e::fail('paymentTerminalChoose', [$e]);
			return NULL;
		}

		return $transactions[0];

	}

	/**
	 * `$transaction` est celle que `searchPaid()` a trouvée : le règlement relu sous le verrou doit toujours en avoir le
	 * montant, et elle ne doit pas avoir été prise entre-temps, sous le verrou du compte SumUp comme au formulaire
	 * (`checkExternalIdsFree()`). Le règlement est daté de `$paidAt`, aujourd'hui quand il n'est pas donné. `$amountSeen` est
	 * ce que le panneau annonçait rendre sur l'avoir d'une livraison, en centimes, `NULL` pour toute autre pièce et pour un
	 * appelant sans écran (`\pass\PassLib::isRefundChanged()`).
	 */
	public static function updatePaid(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e, array $transaction = [], ?string $paidAt = NULL, ?int $amountSeen = NULL): void {

		$ePass = \pass\PassLib::getBySale(self::getSaleSettled($e, FALSE));

		Payment::model()->beginTransaction();

			self::lockPassSubscription($e, $ePass);

			if(
				$e instanceof \invoicing\Invoicing === FALSE and
				TerminalLib::checkNotSentByElement($e) === FALSE
			) {
				Payment::model()->commit();
				return;
			}

			$ePayment = self::getNotPaid($e);

			// Seul Stripe dit payée une carte en ligne (décidé le 2026-12-02), comme au formulaire des règlements (`prepare()`)
			if(
				$ePayment->notEmpty() and
				$ePayment['method']->notEmpty() and
				$ePayment['method']->isOnline()
			) {
				Payment::fail('method.online', [$e], wrapper: 'ids');
				Payment::model()->commit();
				return;
			}

			if($ePayment->notEmpty()) {

				$e->model()
					->select('paymentAmount', 'priceIncludingVat', ...(($e instanceof \selling\Sale) ? [] : ['netPriceIncludingVat']), ...(($e instanceof \invoicing\Invoicing) ? ['direction', 'amountDueForPayment', 'paymentDepositAmount'] : []))
					->get($e);

				// Une facture de vente ne doit que son net, moins les avoirs des livraisons d'un abonnement, une facture
				// électronique ce qui la solde, son reste dû quand elle est reçue avec acompte : la comptabilité le lit,
				// `getRemainingByElement()` ne recevant qu'une vente ou une facture de vente
				$amount = ($e instanceof \invoicing\Invoicing) ? \bank\Reconciliation::getAmountLeft($e) : self::getRemainingByElement($e);

				// Les avoirs des livraisons d'un abonnement couvrent tout ce que sa vente ou sa facture demande encore, ou l'avoir
				// n'a rien à rendre au client : le règlement vaudrait 0 €. Le lot l'a écarté sans verrou
				// (`PaymentPageLib::fillFinals()`), et il se rejuge ici. Une pièce qui vaut elle-même 0 €, article offert ou remise
				// entière, n'est dite payée que par un règlement de ce montant, et le garde
				if(
					$e instanceof \invoicing\Invoicing === FALSE and
					$amount === 0.0 and
					self::getOwedByElement($e) !== 0.0
				) {
					Payment::fail('passNothingOwed', [$e], wrapper: 'ids');
					Payment::model()->commit();
					return;
				}

				if(\pass\PassLib::isRefundChanged(-$amount, $amountSeen)) {
					\pass\Pass::fail('refund.changed', [$e], wrapper: 'ids');
					Payment::model()->commit();
					return;
				}

				$ePayment['amountIncludingVat'] = $amount;
				$ePayment['status'] = Payment::PAID;
				$ePayment['paidAt'] = $paidAt ?? \Clock::date();

				$properties = ['amountIncludingVat', 'status', 'paidAt'];

				if($transaction !== []) {

					TerminalLib::lockAccount($e['structure']);

					if(
						$ePayment['method']['fqn'] !== MethodLib::SUMUP_CARD or
						round($ePayment['amountIncludingVat'], 2) !== round($transaction['amount'], 2) or
						Payment::model()
							->whereExternalId($transaction['paymentExternalId'])
							->exists()
					) {
						$e::fail('paymentTerminalNotFound', [$e]);
						Payment::model()->commit();
						return;
					}

					$ePayment['externalId'] = $transaction['paymentExternalId'];
					$properties[] = 'externalId';

				}

				if($e instanceof \selling\Sale) {
					$ePayment['sale'] = $e;
				} else if($e instanceof \selling\Invoice) {
					$ePayment['invoice'] = $e;
				} else if($e instanceof \invoicing\Invoicing) {
					$ePayment['invoicing'] = $e;
				}

				PaymentLib::update($ePayment, $properties);

			}

		Payment::model()->commit();

	}

	/**
	 * L'état d'une vente ou d'une facture, rejugé sur sa ligne relue sous verrou : celui que l'appelant a lu a pu changer
	 * avant la transaction. Une facture reçue n'est pas relue ici.
	 */
	private static function checkUnderLock(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e, \Closure $accept): bool {

		if($e instanceof \invoicing\Invoicing) {
			return TRUE;
		}

		$eElement = $e->model()
			->select($e::getSelection())
			->whereId($e)
			->getForUpdate();

		return ($eElement->notEmpty() and $accept($eElement));

	}

	/**
	 * `$checkReplace` est demandé par l'écran et l'API : un règlement noté par une autre personne depuis que l'appelant a
	 * lu l'élément se refuse au lieu de s'effacer.
	 */
	public static function updateNeverPaid(\selling\Sale|\selling\Invoice $e, bool $checkReplace = FALSE): void {

		Payment::model()->beginTransaction();

			if(TerminalLib::checkNotSentByElement($e) === FALSE) {
				Payment::model()->commit();
				return;
			}

			if(
				$checkReplace and
				self::checkUnderLock($e, fn($eElement) => $eElement->acceptReplacePayment()) === FALSE
			) {
				Payment::fail('concurrent');
				Payment::model()->commit();
				return;
			}

			self::deleteAll($e, recalculate: FALSE);
			self::reset($e, \selling\Sale::NEVER_PAID);

		Payment::model()->commit();

	}

	public static function updateCustomer(\selling\Sale|\selling\Invoice $e, \selling\Customer $eCustomer): void {

		if(self::hasPaymentForUpdate($e) === FALSE) {
			return;
		}

		Payment::model()
			->whereSale($e, if: $e instanceof \selling\Sale)
			->whereInvoice($e, if: $e instanceof \selling\Invoice)
			->update([
				'customer' => $eCustomer,
			]);

	}

	public static function deleteAll(\selling\Sale|\selling\Invoice $e, bool $recalculate = TRUE, bool $checkReplace = FALSE): void {

		$e->expects(['id']);

		Payment::model()->beginTransaction();

			if(TerminalLib::checkNotSentByElement($e) === FALSE) {
				Payment::model()->commit();
				return;
			}

			if(
				$checkReplace and
				self::checkUnderLock($e, fn($eElement) => $eElement->acceptReplacePayment()) === FALSE
			) {
				Payment::fail('concurrent');
				Payment::model()->commit();
				return;
			}

			// On expire toutes les sessions paiement en ligne
			$cPayment = self::getAll($e)->find(fn($ePayment) => $ePayment->acceptDelete());

			if($cPayment->empty()) {
				Payment::model()->commit();
				return;
			}

			self::withoutRecalculate(function() use($e, $cPayment): void {

				foreach($cPayment as $ePayment) {

					// Besoin de reporter les propriétés pour la suppression
					if($e instanceof \selling\Sale) {
						$ePayment['sale'] = $e;
					} else if($e instanceof \selling\Invoice) {
						$ePayment['invoice'] = $e;
					}


					if(
						$ePayment['status'] === Payment::NOT_PAID and
						$ePayment['onlineCheckoutId'] !== NULL
					) {
						PaymentOnlineLib::closeCheckout($ePayment);
					}

				}

				PaymentLib::deleteCollection($e, $cPayment);

			});

			if($recalculate) {
				PaymentTransactionLib::recalculate($e);
			}

		Payment::model()->commit();

	}

	/**
	 * Les règlements se clôturent par leur identifiant, comme dans `getState()`. Une facture électronique est numérotée dans la base
	 * de sa structure : par ce numéro, l'écriture tiendrait l'intervalle de l'index où les autres structures rangent les leurs.
	 */
	public static function closeAll(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e): void {

		$e->expects(['id']);

		Payment::model()->beginTransaction();

			$cPayment = self::getAll($e, ['id']);

			if($cPayment->notEmpty()) {

				Payment::model()
					->whereId('IN', $cPayment)
					->update([
						'closed' => TRUE,
						'closedAt' => new \Sql('NOW()'),
					]);

			}

		Payment::model()->commit();

	}

	/**
	 * Enregistre le règlement d'une facture électronique que son émetteur annonce encaissée.
	 *
	 * Le moyen de paiement (BT-81) est facultatif dans la norme, y compris sur une facture réglée :
	 * sans lui, il n'y a pas de mode de règlement à écrire, et le paiement se saisit au rapprochement
	 * bancaire. Le paiement créé ne porte ni cashflow ni cash, il reste donc à rapprocher.
	 *
	 * Il porte ce que les règlements saisis doivent atteindre (`getRequiredAmount()`), contre quoi
	 * `recalculate()` les juge : sans l'acompte d'une facture reçue avec reste dû, et ce qu'une facture
	 * arrivée réglée déclare réglé plutôt que son net.
	 */
	public static function createFromInvoicing(\invoicing\Invoicing $eInvoicing, \structure\Structure $eStructure, string $methodFqn): bool {

		$eInvoicing->expects([
			'direction', 'priceIncludingVat', 'netPriceIncludingVat', 'amountDueForPayment', 'paymentDepositAmount', 'pdpPaidAt'
		]);

		// La facture peut déjà porter le règlement que son utilisateur a saisi : le sien fait foi. Le
		// règlement prévu à la réception, non payé, ne compte pas : addCollection() le remplace.
		// La structure borne la recherche : les factures sont numérotées par base, donc un même
		// invoicing.id désigne une facture différente dans chaque structure.
		$alreadyPaid = Payment::model()
			->whereStructure($eStructure)
			->whereInvoicing($eInvoicing)
			->whereStatus('!=', Payment::NOT_PAID)
			->count();

		if($alreadyPaid > 0) {
			return FALSE;
		}

		$eMethod = self::getMethodForInvoicing($eStructure, $methodFqn);

		if($eMethod->empty()) {
			return FALSE;
		}

		$ePayment = new Payment([
			'method' => $eMethod,
			'status' => Payment::PAID,
			'amountIncludingVat' => $eInvoicing->getRequiredAmount(),
			'paidAt' => $eInvoicing['pdpPaidAt'],
		]);

		self::addCollection($eInvoicing, new \Collection([$ePayment]));

		return TRUE;

	}

	/**
	 * Enregistre le moyen de paiement qu'une facture reçue annonce (BT-81), en règlement non payé.
	 * Rien n'est fait si la facture porte déjà un règlement, quel qu'il soit. Rend TRUE quand le règlement est écrit.
	 */
	public static function createNotPaidFromInvoicing(\invoicing\Invoicing $eInvoicing, \structure\Structure $eStructure, string $methodFqn): bool {

		$hasPayment = Payment::model()
			->whereStructure($eStructure)
			->whereInvoicing($eInvoicing)
			->exists();

		if($hasPayment) {
			return FALSE;
		}

		$eMethod = self::getMethodForInvoicing($eStructure, $methodFqn);

		if($eMethod->empty()) {
			return FALSE;
		}

		self::createForTransaction($eInvoicing, new Payment([
			'method' => $eMethod,
			'status' => Payment::NOT_PAID,
		]));

		return TRUE;

	}

	// Inactifs compris : la facture dit comment elle se règle, pas ce que la structure propose
	private static function getMethodForInvoicing(\structure\Structure $eStructure, string $methodFqn): Method {

		return MethodLib::getByStructure($eStructure, online: NULL, onlyActive: FALSE)
			->find(fn(Method $e) => $e['fqn'] === $methodFqn, limit: 1, default: new Method());

	}

	public static function associateInvoicing(\invoicing\Invoicing $eInvoicing): void {

		$eInvoicing->expects([
			'invoice'
		]);

		if(self::hasPaymentForUpdate($eInvoicing['invoice']) === FALSE) {
			return;
		}

		Payment::model()
			->whereInvoice($eInvoicing['invoice'])
			->update([
				'source' => Payment::INVOICING,
				'invoicing' => $eInvoicing
			]);

	}

	public static function associateFinalInvoice(\selling\Invoice $eInvoice): void {

		$eInvoice->expects([
			'sales',
			'cSale'
		]);

		$cSale = $eInvoice['cSale'];
		$nSale = $eInvoice['cSale']->count();

		if($nSale !== count($eInvoice['sales'])) {

			throw new \IntegrityException('Mismatch sale number', [
				'expected' => $nSale,
				'found' => count($eInvoice['sales']),
			]);

		}

		Payment::model()->beginTransaction();

			// On garde les paiements de la vente
			if($nSale === 1) {

				if(self::hasPaymentForUpdate($cSale->first())) {

					Payment::model()
						->whereSale('IN', $eInvoice['sales'])
						->whereSource(Payment::SALE)
						->update([
							'source' => Payment::INVOICE,
							'invoiceProfile' => Payment::FINAL,
							'invoice' => $eInvoice,
							'invoiceFinal' => $eInvoice
						]);

					Payment::model()
						->whereSale('IN', $eInvoice['sales'])
						->whereSource(Payment::INVOICE)
						->whereInvoiceProfile(Payment::DEPOSIT)
						->update([
							'invoiceFinal' => $eInvoice
						]);

				}

				self::recalculate($eInvoice);

			}
			// On crée des paiements spécifiques à la facture
			else {

				$cPayment = $cSale->first()['cPayment'];

				if($cPayment->count() > 1) {
					throw new \IntegrityException('Only one payment expected', [
						'found' => $cPayment->count()
					]);
				}

				$cPayment->setColumn('customer', $eInvoice['customer']);

				$cPaymentCopy = new \Collection();

				foreach($cPayment as $ePayment) {
					$cPaymentCopy[] = $ePayment
						->getCopy(['method', 'status', 'amountIncludingVat', 'paidAt', 'closed', 'closedAt', 'methodWallet', 'updatable', 'cashflow'])
						->setVirtual(TRUE);
				}

				self::createCollectionForTransaction($eInvoice, $cPaymentCopy);

			}

		Payment::model()->commit();

	}

	public static function dissociateFinalInvoice(\selling\Invoice $eInvoice): void {

		$eInvoice->expects(['sales']);

		$nSale = count($eInvoice['sales']);

		Payment::model()->beginTransaction();

			if($nSale === 1) {

				Payment::model()
					->whereSale('IN', $eInvoice['sales'])
					->whereSource(Payment::INVOICE)
					->whereInvoiceProfile(Payment::FINAL)
					->update([
						'source' => Payment::SALE,
						'invoiceProfile' => NULL,
						'invoice' => new \selling\Invoice(),
						'invoiceFinal' => new \selling\Invoice(),
					]);

				Payment::model()
					->whereSale('IN', $eInvoice['sales'])
					->whereSource(Payment::INVOICE)
					->whereInvoiceProfile(Payment::DEPOSIT)
					->update([
						'invoiceFinal' => new \selling\Invoice(),
					]);

			} else {

				self::deleteAll($eInvoice, recalculate: FALSE);

			}

			// Un règlement saisi sur la facture revient à la vente, qui ne l'a jamais compté : son état de paiement se
			// refait sur ses règlements, et une vente dont la facture a effacé les siens n'en garde plus aucun
			$cSale = \selling\Sale::model()
				->select(\selling\Sale::getSelection())
				->whereId('IN', $eInvoice['sales'])
				->getCollection();

			foreach($cSale as $eSale) {
				self::recalculate($eSale);
			}

		Payment::model()->commit();
	}

	public static function associateDepositInvoice(\selling\Invoice $eInvoice): void {

		$eInvoice->expects([
			'depositPayment'
		]);

		Payment::model()
			->update($eInvoice['depositPayment'], [
				'source' => Payment::INVOICE,
				'invoiceProfile' => Payment::DEPOSIT,
				'invoice' => $eInvoice
			]);

		PaymentLib::close($eInvoice['depositPayment']);

		self::recalculate($eInvoice);

	}

	public static function dissociateDepositInvoice(\selling\Invoice $eInvoice): void {

		$eInvoice->expects([
			'depositPayment'
		]);

		Payment::model()
			->update($eInvoice['depositPayment'], [
				'source' => Payment::SALE,
				'invoiceProfile' => NULL,
				'invoice' => new \selling\Invoice()
			]);

	}

	/**
	 * Le reste à payer d'une vente ou d'une facture, calculé sans rien lire d'un prestataire. Celui d'une facture se
	 * lit net de ses acomptes, comme son état de paiement (`recalculate()`).
	 */
	public static function getOwedByElement(\selling\Sale|\selling\Invoice $eElement): float {

		// Une vente sans article n'a pas de prix, et rien à encaisser
		$required = ($eElement instanceof \selling\Invoice) ? $eElement['netPriceIncludingVat'] : ($eElement['priceIncludingVat'] ?? 0.0);

		return round($required - ($eElement['paymentAmount'] ?? 0.0), 2);

	}

	/**
	 * Le reste à payer d'une vente ou d'une facture, net de l'avoir des livraisons d'un abonnement : cet avoir a sa propre
	 * facture, et la souscription ne doit que ce que dit sa fiche (`\pass\PaymentLib::getRemaining()`), quand
	 * `getOwedByElement()` compte encore son prix. L'avoir, sur sa vente comme sur sa facture, ne rend, en négatif, que ce
	 * que le trop-perçu y rembourse (`\pass\PaymentLib::getCreditNotesParts()`), et non son montant. Toute autre pièce doit le
	 * reste de `getOwedByElement()`, que les listes lisent à chaque ligne : celui-ci relit la vente et l'abonnement en base.
	 */
	public static function getRemainingByElement(\selling\Sale|\selling\Invoice $eElement): float {

		$eSale = self::getPassSale($eElement);

		if($eSale->notEmpty()) {

			if($eSale->isPassSubscription()) {
				return \pass\PaymentLib::getRemaining($eSale);
			}

			return -(\pass\PaymentLib::getCreditNotesParts(new \Collection([$eSale]))[$eSale['id']]['refund'] ?? 0.0);

		}

		return self::getOwedByElement($eElement);

	}

	/**
	 * Le montant à proposer au règlement d'une vente ou d'une facture : ce qui manque à l'échéance suivante d'un abonnement
	 * (`\pass\PaymentLib::getNext()`), et le reste à payer (`getRemainingByElement()`) quand il n'y en a pas.
	 */
	public static function getNextByElement(\selling\Sale|\selling\Invoice $eElement): float {

		$eSale = self::getPassSale($eElement);

		$next = $eSale->notEmpty() ? \pass\PaymentLib::getNext($eSale) : NULL;

		return $next ?? self::getRemainingByElement($eElement);

	}

	/**
	 * Joue `$callback`, qui écrit plusieurs règlements d'un même élément, sans le recalculer à chacun : l'appelant le
	 * recalcule une fois, après. Le recalcul revient à son état d'avant même si une écriture lève, sans quoi un
	 * traitement qui passe à l'élément suivant (import du cahier, synchronisation) ne recalculerait plus rien.
	 */
	public static function withoutRecalculate(\Closure $callback): mixed {

		$recalculate = self::$recalculate;

		self::$recalculate = FALSE;

		try {
			return $callback();
		} finally {
			self::$recalculate = $recalculate;
		}

	}

	public static function recalculate(\selling\Sale|\selling\Invoice|\payment\Wallet|\invoicing\Invoicing $e, ?\Collection $cPayment = NULL): void {

		if(self::$recalculate === FALSE) {
			return;
		}

		if($e instanceof \selling\Sale) {

			$e->expects([
				'profile',
				'secured', 'closed'
			]);

			\selling\Sale::model()
				->select('priceIncludingVat', 'paymentStatus', 'overpaidAllocation')
				->get($e);

			$requiredAmount = $e['priceIncludingVat'];

		} else if($e instanceof \selling\Invoice) {

			$e->expects([
				'profile', 'sales'
			]);

			\selling\Invoice::model()
				->select('netPriceIncludingVat', 'paymentStatus', 'overpaidAllocation')
				->get($e);

			$requiredAmount = $e['netPriceIncludingVat'];

		} else if($e instanceof \invoicing\Invoicing) {

			$e->expects([
				'invoice'
			]);

			\invoicing\Invoicing::model()
				->select('direction', 'priceIncludingVat', 'netPriceIncludingVat', 'amountDueForPayment', 'paymentDepositAmount', 'paymentStatus')
				->get($e);

			// Une facture reçue avec acompte est soldée par un règlement de son reste dû
			$requiredAmount = $e->getRequiredAmount();

		} else {
			return;
		}

		self::recheckAfterCommit($e);

		$cPayment ??= self::getAll($e);

		if($cPayment->empty()) {

			// Pas de mode de règlement, on replace la vente à l'état NULL
			if($e['paymentStatus'] !== NULL) {

				self::reset($e, NULL);

			}

			if($e instanceof \invoicing\Invoicing) {
				self::recalculateInvoiceByInvoicing($e);
			} else {
				self::recalculateOverpaid($e);
			}

			return;

		}

		$paidAmount = NULL;
		$paidAt = NULL;

		$paid = 0;
		$notPaid = 0;
		$failed = 0;

		foreach($cPayment as $ePayment) {

			switch($ePayment['status']) {

				case Payment::PAID :

					$paidAmount ??= 0.0;
					$paidAmount += $ePayment['amountIncludingVat'];

					$paidAt ??= $ePayment['paidAt'];
					$paidAt = max($ePayment['paidAt'], $paidAt);

					$paid++;
					break;

				case Payment::NOT_PAID :
					$notPaid++;
					break;

				case Payment::FAILED :
					$failed++;
					break;

			}

		}

		// Cas impossible sauf en cas de bug technique
		if(
			(
				$e instanceof \selling\Invoice or
				($e instanceof \selling\Sale and $e['profile'] !== \selling\Sale::SALE_MARKET)
			) and
			$notPaid >= 2
		) {
			throw new \Exception('Too many not paid payment methods for '.$e->getModule().' '.$e['id']);
		}

		if($paidAmount !== NULL) {
			$paidAmount = round($paidAmount, 2);
		}

		if($paid === 0) {
			$e['paymentStatus'] = ($failed > 0) ? \selling\Sale::FAILED : \selling\Sale::NOT_PAID;
		} else {

			$e['paymentStatus'] = self::getStatusForAmount($paidAmount, (float)$requiredAmount);

			if($e['paymentStatus'] === \selling\Sale::NOT_PAID) {
				$paidAmount = NULL;
				$paidAt = NULL;
			}

		}

		if(
			$failed > 0 and
			($paid > 0 or $notPaid > 0)
		) {

			PaymentLib::deleteFailed($e);

		}

		$e['paymentAmount'] = $paidAmount;
		$e['paidAt'] = $paidAt;

		$properties = ['paymentStatus', 'paymentAmount', 'paidAt'];

		if($e instanceof \selling\Sale) {
			\selling\SaleLib::update($e, $properties);
			self::recalculateOverpaid($e);
		} else if($e instanceof \selling\Invoice) {
			\selling\InvoiceLib::update($e, $properties);
			self::recalculateOverpaid($e);
		} else if($e instanceof \invoicing\Invoicing) {
			\invoicing\InvoicingLib::update($e, $properties);
			self::recalculateInvoiceByInvoicing($e);
		}

	}

	/**
	 * Le statut d'un document dont les règlements payés font `$paidAmount`. Des règlements qui se compensent ne règlent rien :
	 * le document n'est pas payé, et ne porte alors ni montant réglé ni date.
	 */
	public static function getStatusForAmount(float $paidAmount, float $requiredAmount): string {

		// Un avoir se règle en négatif : les montants se comparent dans le sens du document, et un avoir remboursé en
		// partie est payé partiellement, pas trop-perçu (même sens que `\preaccounting\RatioTransactionLib::isOverpaid()`)
		$sign = ($requiredAmount < 0.0) ? -1 : 1;

		if($paidAmount === 0.0 and $requiredAmount !== 0.0) {
			return \selling\Sale::NOT_PAID;
		} else if($paidAmount * $sign < $requiredAmount * $sign) {
			return \selling\Sale::PARTIAL_PAID;
		} else if($paidAmount * $sign > $requiredAmount * $sign) {
			return \selling\Sale::OVERPAID;
		} else {
			return \selling\Sale::PAID;
		}

	}

	/**
	 * Relit le montant réglé du document une fois la transaction validée, et le recalcule quand il n'est pas la somme de ses
	 * règlements.
	 *
	 * La vue de la transaction peut dater d'avant un règlement validé depuis sur le même document : la banque et la caisse
	 * lisent avant de le verrouiller. Payé en entier, il resterait réglé en partie. Chercher ses règlements sous verrou les
	 * montrerait tous, mais tiendrait l'intervalle de l'index où s'insèrent ceux des documents voisins (`getState()`).
	 */
	private static function recheckAfterCommit(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e): void {

		// Hors transaction, le recalcul lit déjà tout ce qui est validé
		if(self::$isRecheck or Payment::model()->inCallerTransaction() === FALSE) {
			return;
		}

		$module = $e->getModule();
		$eElementCommitted = new $module(['id' => $e['id']]);

		Payment::model()->afterCommit('payment-recheck-'.$module.'-'.$e['id'], function() use($eElementCommitted): void {

			// Le geste est validé, une exception le dirait refusé (`Module::afterCommit()`) : le document garde le montant du geste
			try {
				self::recheck($eElementCommitted);
			} catch(\Throwable $exception) {
				trigger_error($eElementCommitted->getModule().' #'.$eElementCommitted['id'].' paid amount not checked: '.$exception->getMessage(), E_USER_WARNING);
			}

		});

	}

	private static function recheck(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e): void {

		if(self::isPaidAmountExact($e)) {
			return;
		}

		$isRecheck = self::$isRecheck;

		self::$isRecheck = TRUE;

		$e::model()->beginTransaction();

		try {

			// Verrouillé avant toute lecture simple, le document se lit dans une vue qui date d'après le dernier geste qui l'a réglé
			if(
				$e::model()->lockForUpdate($e) and
				self::isPaidAmountExact($e) === FALSE
			) {
				self::recalculate($e::model()
					->select($e::getSelection())
					->whereId($e)
					->get());
			}

		} catch(\Throwable $exception) {
			$e::model()->rollBack();
			throw $exception;
		} finally {
			self::$isRecheck = $isRecheck;
		}

		$e::model()->commit();

	}

	private static function isPaidAmountExact(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e): bool {

		$amount = $e::model()
			->whereId($e)
			->getValue('paymentAmount');

		$paid = self::getAll($e, ['status', 'amountIncludingVat'])
			->find(fn($ePayment) => $ePayment['status'] === Payment::PAID)
			->sum('amountIncludingVat');

		return round($amount ?? 0.0, 2) === round($paid ?? 0.0, 2);

	}

	/**
	 * Un choix sur le trop-perçu que les règlements ont pu défaire : `OverpaidLib::reset()` le relit sous verrou et
	 * juge seul s'il l'est. Ce chemin ne refuse rien, les appelants qui le peuvent l'ont fait avant
	 * (`replaceCollection()`).
	 */
	private static function recalculateOverpaid(\selling\Sale|\selling\Invoice $e): void {

		if($e['overpaidAllocation'] !== NULL) {
			OverpaidLib::reset($e);
		}

	}

	/**
	 * Le règlement d'une facture transmise par la plateforme se saisit sur son Invoicing, mais la
	 * facture de vente reste la référence partout ailleurs — badge de retard, relances, en-tête des
	 * impayés, tous adossés à `selling\Invoice.paymentStatus`. Sans ce report, une facture réglée
	 * resterait indéfiniment « non payée » et en retard.
	 *
	 * Il n'y a rien à recopier : `build()` pose les deux références sur le règlement, la facture se
	 * recalcule donc à partir de ses propres règlements. Pas de récursion, le sens inverse
	 * (facture → invoicing) n'existe pas.
	 */
	protected static function recalculateInvoiceByInvoicing(\invoicing\Invoicing $e): void {

		$e->expects(['invoice']);

		if($e['invoice']->empty()) {
			return;
		}

		$eInvoice = \selling\Invoice::model()
			->select(\selling\Invoice::getSelection())
			->whereId($e['invoice'])
			->get();

		if($eInvoice->empty()) {
			return;
		}

		self::recalculate($eInvoice);

	}

	public static function getRatios(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e, Payment $ePayment): array {

		if($e instanceof \invoicing\Invoicing) {
			$eStructure = \structure\Structure::getConnected();
			// Le découpage par compte lit l'article de chaque ligne, qui demande la facture entière et non son seul id
			\preaccounting\InvoicingLib::attachItemsToLines(new \Collection([$e]));
		} else {
			$eStructure = $e['structure'];
		}
		$cAccount = self::getRatioAccounts($eStructure);
		if($e instanceof \invoicing\Invoicing) {
			$fecInvoicing = new \preaccounting\FecInvoicingLib($cAccount, cInvoicing: new \Collection([$e]));
			$itemsDeposit = $fecInvoicing->getDepositTakeover($e);
			$vatDeposit = $fecInvoicing->getDepositVat($e);
		} else if($e instanceof \selling\Invoice) {
			// La finale ventile le net de ses acomptes, comme son import (\preaccounting\FecCashLib) : son dernier règlement
			// prend le reste de cette taxe, et non celui de toute la facture
			$itemsDeposit = new \preaccounting\FecInvoiceLib($cAccount, eInvoice: $e)->getDepositTakeoverForRatio($e);
			$vatDeposit = 0.0;
		} else {
			$itemsDeposit = [];
			$vatDeposit = 0.0;
		}

		$ratios = new \preaccounting\RatioTransactionLib($e, $cAccount, itemsDeposit: $itemsDeposit, vatDeposit: $vatDeposit);
		$ratioByPayment = $ratios->filterByPayment($ePayment);
		$overpayment = $ratios->getOverpayment();

		$amounts = [];

		foreach($ratioByPayment as $ratio) {

			$vatRate = (string)$ratio['vatRate'];

			$amounts[$vatRate] ??= [
				'amountExcludingVat' => 0.0,
				'vat' => 0.0
			];

			foreach($ratio['splitByPayments'] as $ratioByPayment) {

				$amounts[$vatRate]['amountExcludingVat'] += $ratioByPayment['amountExcludingVat'];
				$amounts[$vatRate]['vat'] += $ratioByPayment['vat'];

			}

		}

		// Le règlement d'une facture électronique est ventilé au signe de ses totaux dans les deux sens : un achat
		// sort de la caisse, et un avoir aux totaux positifs (type 381) rend ce que sa facture réclamait
		$sign = ($e instanceof \invoicing\Invoicing and $e->isBuyer() !== $e->isReversedEntry()) ? -1 : 1;

		// Le trop-perçu est celui du règlement et non d'un taux, et le cahier en fait une ligne par taux qui le porte
		$vatRateOverpayment = array_key_first($amounts);

		foreach($amounts as $vatRate => $amount) {

			$amounts[$vatRate]['amountExcludingVat'] = $sign * round($amount['amountExcludingVat'], 2);
			$amounts[$vatRate]['hasVat'] = $e['hasVat'];
			$amounts[$vatRate]['vat'] = $sign * round($amount['vat'], 2);
			$amounts[$vatRate]['vatRate'] = (float)$vatRate;
			$amounts[$vatRate]['amountIncludingVat'] = $sign * round($amount['amountExcludingVat'] + $amount['vat'], 2);
			$amounts[$vatRate]['overpayment'] = ($vatRate === $vatRateOverpayment) ? ($overpayment['splitByPayments'][$ePayment['id']] ?? NULL) : NULL;

		}

		return $amounts;

	}

	/**
	 * Le compte du pourboire de `$e` à chacun de ses taux, pour le règlement `$ePayment` : celui de la pièce de banque
	 * (`\preaccounting\RatioLib::getTipAccount()`), que le cahier reprend.
	 *
	 * @return array<string, string> Le compte, par taux
	 */
	public static function getTipAccounts(\selling\Sale|\selling\Invoice $e, Payment $ePayment, bool $isCashReceipts): array {

		// Au livre des recettes, la vente s'écrit au compte des ventes et non à celui de l'article : le pourboire le suit
		$ratios = new \preaccounting\RatioTransactionLib($e, self::getRatioAccounts($e['structure']), $isCashReceipts);

		$accounts = [];

		foreach(OverpaidLib::getTipByVat($e, 1.0) as ['vatRate' => $vatRate]) {
			$accounts[(string)$vatRate] = $ratios->getTipAccount($vatRate, $ePayment['id']);
		}

		return $accounts;

	}

	private static function getRatioAccounts(\structure\Structure $eStructure): \Collection {

		if($eStructure->conf(\structure\Feature::class)['hasFinancialYears']) {
			return \account\AccountLib::deferred($eStructure, \financialYear\FinancialYearLib::getLastFinancialYear());
		} else {
			return \company\GenericAccountLib::askAll(\company\CompanySetting::DEFAULT_PLAN);
		}

	}

	protected static function reset(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e, ?string $paymentStatus): void {

		if($paymentStatus !== NULL and $paymentStatus !== \selling\Sale::NEVER_PAID) {
			throw new \UnsupportedException();
		}

		$e['paymentStatus'] = $paymentStatus;
		$e['paymentAmount'] = NULL;
		$e['paidAt'] = NULL;

		$properties = ['paymentStatus', 'paymentAmount', 'paidAt'];

		if($e instanceof \selling\Sale) {
			\selling\SaleLib::update($e, $properties);
		} else if($e instanceof \selling\Invoice) {
			\selling\InvoiceLib::update($e, $properties);
		} else if($e instanceof \invoicing\Invoicing) {
			\invoicing\InvoicingLib::update($e, $properties);
		}

	}

}
?>
