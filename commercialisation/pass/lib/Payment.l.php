<?php
namespace pass;

/**
 * Les échéances d'un abonnement, une seule quand il se règle en une fois (`Pass::isPaidOnce()`). Une échéance n'a aucun lien
 * vers un règlement : elle est réglée quand les règlements payés de la souscription couvrent les échéances jusqu'à elle
 * (`fill()`).
 */
class PaymentLib extends PaymentCrud {

	// La durée du lien de paiement qui remplace un débit refusé (`fallBackCard()`)
	const CARD_LINK_DAYS = 30;

	// L'heure du débit du matin, celle de `pass/cron/payment:card` dans les crontabs
	const CARD_HOUR = '07:00';

	// L'heure de l'e-mail du jour de l'échéance, celle de `pass/cron/payment:due` dans les crontabs
	const DUE_HOUR = '08:00';

	// L'événement d'historique de la vente quand le règlement d'un nombre de livraisons est demandé au client (`recordClaim()`)
	const CLAIM_EVENT = 'pass-payment-requested';

	// Une échéance tombe un jour de livraison et vaut au moins un centime : il n'y en a pas plus que de livraisons ni que de centimes
	public static function getMax(int $deliveries, float $price): int {
		return min($deliveries, Payment::model()->getPropertyRange('position')[1], (int)round($price * 100));
	}

	// Le nombre d'échéances d'une souscription en boutique : celui de l'offre, sauf quand il reste au client moins de
	// livraisons que d'échéances
	public static function getNumber(Offer $eOffer, int $deliveries, float $price): int {
		return min($eOffer['payments'], self::getMax($deliveries, $price));
	}

	/**
	 * Le prix découpé en `$number` échéances au centime inférieur, la dernière prenant le reste, comme les parts de vente
	 * des livraisons (`DeliveryLib::getShares()`). L'échéance de rang `i` tombe le jour de la livraison de rang
	 * `floor((i - 1) × livraisons / échéances) + 1` : 6 livraisons en 3 fois, aux livraisons 1, 3 et 5. Une offre sans
	 * date (COUNT) prend une échéance par mois depuis le jour de l'ajout, au même quantième, ramené au dernier jour d'un
	 * mois plus court. En une fois, l'échéance est le prix entier, le jour de la première livraison ; sans date, elle attend
	 * la première livraison faite (`followFirstDelivery()`). Une offre réglée par la cagnotte n'a aucune échéance.
	 *
	 * @param array $dates Les dates des livraisons, vides sur une offre COUNT
	 * @param string|null $from Le jour de la 1re échéance d'une offre COUNT, celui de l'ajout quand il est vide :
	 * la reprise des échéances (`restore()`) le relit sur l'échéance qui reste
	 */
	public static function build(Pass $e, int $number, array $dates, ?string $from = NULL): \Collection {

		$e->expects(['structure', 'price', 'deliveries', 'offer' => ['paymentMode']]);

		$cPayment = new \Collection();

		if(
			$e['offer']->isWallet() or
			($number === 1 and $dates === [])
		) {
			return $cPayment;
		}

		$amount = floor(round($e['price'] * 100 / $number, 6)) / 100;
		$rest = round($e['price'] - $amount * ($number - 1), 2);

		for($position = 1; $position <= $number; $position++) {

			$dueAt = ($dates === []) ?
				self::getMonthly($from ?? \Clock::date(), $position - 1) :
				$dates[intdiv(($position - 1) * $e['deliveries'], $number)];

			$cPayment[] = new Payment([
				'structure' => $e['structure'],
				'position' => $position,
				'dueAt' => $dueAt,
				'amount' => ($position === $number) ? $rest : $amount,
			]);

		}

		return $cPayment;

	}

	private static function getMonthly(string $from, int $months): string {

		$date = new \DateTimeImmutable($from);
		$month = new \DateTimeImmutable($date->format('Y-m-01'))->modify('+'.$months.' month');

		$day = min((int)$date->format('d'), (int)$month->format('t'));

		return $month->format('Y-m-').sprintf('%02d', $day);

	}

	/**
	 * L'échéance d'un abonnement réglé en une fois suit sa première livraison : chaque geste qui date, décale ou annule une
	 * livraison l'appelle, sous le verrou de l'abonnement qu'il tient et avant la troncature (`truncate()`), qui lit la
	 * ligne. « Résilier » ne l'appelle pas : il annule les dernières livraisons, et garde la première dès qu'il en garde
	 * une. En plusieurs fois, les dates annoncées à la souscription ne bougent pas.
	 */
	public static function followFirstDelivery(Pass $e): void {
		self::followFirstDeliveries(new \Collection([$e]));
	}

	/**
	 * `followFirstDelivery()` pour les abonnés de toute une date (`DeliveryLib::closeDate()`), en deux lectures pour tous et
	 * une écriture au plus par abonné. La première livraison est la plus ancienne des dates non annulées, faites comprises.
	 * Une offre à la demande n'en a pas avant sa première livraison faite, et son échéance nait et se retire avec elle. Un
	 * abonnement dont toutes les livraisons sont annulées garde son échéance où elle est : elle porte ce qu'il doit encore.
	 */
	public static function followFirstDeliveries(\Collection $cPass): void {

		$cPassOnce = $cPass->find(fn(Pass $e) => $e->isPaidOnce(), clone: FALSE);

		if($cPassOnce->empty()) {
			return;
		}

		// Une lecture verrouillante : fermer une date fixe l'instantané de sa transaction avant de verrouiller les
		// abonnements, et une annulation validée entre les deux n'y serait pas
		$ccDelivery = Delivery::model()
			->select(['pass', 'position', 'date', 'status'])
			->wherePass('IN', $cPassOnce)
			->option('for-update')
			->getCollection(NULL, NULL, ['pass', 'position']);

		$cPayment = Payment::model()
			->select(['id', 'pass', 'dueAt'])
			->wherePass('IN', $cPassOnce)
			->getCollection(index: 'pass');

		foreach($cPassOnce as $ePass) {

			$cDeliveryKept = $ccDelivery[$ePass['id']]->find(fn(Delivery $eDelivery) => $eDelivery['status'] !== Delivery::CANCELED);

			if($cDeliveryKept->empty()) {
				continue;
			}

			$dates = $cDeliveryKept->getColumn('date');
			$ePayment = $cPayment[$ePass['id']] ?? new Payment();

			if($dates === []) {

				if($ePayment->notEmpty()) {
					self::delete($ePayment);
				}

			} else if($ePayment->empty()) {

				$ePaymentNew = self::build($ePass, 1, [min($dates)])->first();
				$ePaymentNew['pass'] = $ePass;

				self::create($ePaymentNew);

			} else {
				self::updateDueAt($ePass, $ePayment, min($dates));
			}

		}

	}

	/**
	 * Parmi ces abonnements, ceux dont l'échéance passerait à un jour à venir si leur première livraison était celle de
	 * `$dates` : le client en reçoit alors l'e-mail ce jour-là, même s'il a déjà reçu le premier (`updateDueAt()`).
	 *
	 * @param array<int, ?string> $dates Une date par abonnement
	 */
	public static function getPostponed(\Collection $cPass, array $dates): \Collection {

		$cPassOnce = $cPass->find(fn(Pass $e) => ($e->isPaidOnce() and ($dates[$e['id']] ?? NULL) !== NULL));

		if($cPassOnce->empty()) {
			return new \Collection();
		}

		$passes = Payment::model()
			->select(['pass', 'dueAt'])
			->wherePass('IN', $cPassOnce)
			->getCollection()
			->find(fn(Payment $e) => (
				$dates[$e['pass']['id']] > $e['dueAt'] and
				$dates[$e['pass']['id']] > \Clock::date()
			))
			->getColumnCollection('pass')
			->getIds();

		return $cPassOnce->find(fn(Pass $e) => in_array($e['id'], $passes, TRUE));

	}

	/**
	 * L'échéance prend la date de la première livraison. Portée à un jour à venir, elle perd l'e-mail et les relances de
	 * l'ancienne : l'e-mail du jour part à la nouvelle date (`emailDueByStructure()`).
	 *
	 * Facturé, l'abonnement garde le délai que le client a reçu : l'échéance recule avec la livraison et ne se rapproche
	 * jamais (C. civ., art. 1305-3). La facture émise ne change dans aucun des deux cas.
	 */
	private static function updateDueAt(Pass $ePass, Payment $ePayment, string $dueAt): void {

		$ePass->expects(['sale' => ['invoice']]);

		if(
			$dueAt === $ePayment['dueAt'] or
			($dueAt < $ePayment['dueAt'] and $ePass['sale']['invoice']->notEmpty())
		) {
			return;
		}

		$ePayment['dueAt'] = $dueAt;
		$properties = ['dueAt'];

		if($dueAt > \Clock::date()) {

			$ePayment->merge([
				'emailedAt' => NULL,
				'remindedAt' => NULL,
				'secondRemindedAt' => NULL,
			]);

			$properties = ['dueAt', 'emailedAt', 'remindedAt', 'secondRemindedAt'];

		}

		self::update($ePayment, $properties);

	}

	/**
	 * L'échéance que porte la facture créée aujourd'hui sur la vente `$eSale` avant d'être réglée en entier : la dernière de
	 * l'abonnement, le client ne devant pas tout avant ce terme (C. civ., art. 1103 et 1305-2). NULL quand la vente est
	 * déjà réglée, seule ou une fois ses avoirs déduits (`getCoverageBySale()`), que l'abonnement n'a pas d'échéance ou que
	 * la dernière n'est plus à venir : la facture garde alors sa date. Une échéance passée ne donne pas de nouveau délai au
	 * client : l'abonnement garde la sienne, et son retard.
	 */
	public static function getFinalDueAt(Pass $e, \selling\Sale $eSale): ?string {

		$eSale->expects(['paymentStatus']);

		if(
			in_array($eSale['paymentStatus'], [\selling\Sale::PAID, \selling\Sale::OVERPAID], TRUE) or
			self::getCoverageBySale($eSale)['covered'] !== []
		) {
			return NULL;
		}

		$dueAt = Payment::model()
			->wherePass($e)
			->getValue(new \Sql('MAX(dueAt)'));

		return ($dueAt !== NULL and $dueAt > \Clock::date()) ? $dueAt : NULL;

	}

	public static function getByPass(Pass $e): \Collection {

		return Payment::model()
			->select(PaymentElement::getSelection())
			->wherePass($e)
			->sort(['position' => SORT_ASC])
			->getCollection(index: 'position');

	}

	/**
	 * Les échéances de l'abonnement, chacune avec `paid` et `paidAt` : elle est réglée quand le total des règlements
	 * payés de la souscription couvre les échéances jusqu'à elle, comme le retard (`fillLate()`), et prend la date du
	 * règlement qui l'a couverte sans que le cumul, dans l'ordre des dates, repasse ensuite dessous : un règlement négatif
	 * rend son échéance à régler, et celui qui la règle de nouveau lui donne sa date. Les règlements se lisent sur la vente
	 * seule, comme son montant réglé (`\payment\PaymentTransactionLib::recalculate()`) : un règlement repris par une facture
	 * d'acompte ou par la facture finale garde sa vente, le lire aussi sur la facture le compterait deux fois. La structure
	 * de l'abonnement les borne aussi : la vente d'un abonnement n'a de règlements que de sa structure, et rien ne doit en
	 * compter d'autres.
	 *
	 * La base garde l'échéancier que la souscription ou la dernière troncature (`truncate()`) a écrit. Résilié, ou lu après
	 * ses avoirs (`isNetOfCreditNotes()`), l'abonnement ne demande plus que ce qu'il doit encore : un règlement retiré
	 * après la troncature, par un remboursement, un règlement négatif ou un rapprochement défait, ne rend pas à régler une
	 * échéance qui n'est plus due (`applyTruncation()`). En cours sans facture finale ni avoir, le dû ne compte que les
	 * acomptes (`getDue()`), et l'échéancier se lit tel qu'il est écrit. Résilié, l'arrondi du prix que porte la dernière
	 * échéance ne se lit pas à part (`mergeRounding()`).
	 */
	public static function fill(Pass $e): void {

		$e->expects(['structure', 'status', 'sale' => ['invoice', 'priceIncludingVat'], 'price']);

		$settled = self::fillWritten($e);

		if($e['cPayment']->empty()) {
			return;
		}

		if($e['cPayment']->contains(fn(Payment $ePayment) => $ePayment['paid'] === FALSE)) {

			$cSaleCredit = self::getCreditNotes($e['sale']);

			if($e['status'] === Pass::CANCELED or self::isNetOfCreditNotes($e['sale'], $cSaleCredit->notEmpty())) {
				self::applyTruncation($e['cPayment'], $e['price'], self::getDue($e, $e['sale']), $e['paymentPaid'], abs(self::getRefundedOnCreditNotes($cSaleCredit)));
			}

		}

		if($e['status'] === Pass::CANCELED) {
			self::mergeRounding($e['cPayment']);
		}

		$due = 0.0;

		foreach($e['cPayment'] as $ePayment) {

			$due = round($due + $ePayment['amount'], 2);

			// L'échéance lit le statut et la structure de son abonnement pour dire sa relance (`Payment::getPendingReminder()`)
			$ePayment['pass'] = $e;

			$ePayment['paidAt'] = NULL;
			$ePayment['late'] = ($ePayment['paid'] === FALSE and $ePayment['dueAt'] < \Clock::date());

			if($ePayment['paid']) {

				foreach(array_reverse($settled) as [$covered, $paidAt]) {

					if($covered < $due) {
						break;
					}

					$ePayment['paidAt'] = $paidAt;

				}

			}

		}

		$e['paymentTotal'] = $due;
		$e['paymentRemaining'] = round($e['price'] - $e['paymentPaid'], 2);

		// Ce que les échéances demandent encore, que le client lit sous son échéancier : une livraison annulée avec son
		// avoir ou une résiliation les ramène au dû, quand le prix reste celui de la souscription
		$e['paymentLeft'] = max(0.0, round($due - $e['paymentPaid'], 2));

	}

	/**
	 * L'arrondi que `build()` donne à la dernière échéance, joint en mémoire à la précédente quand les acomptes rendus à la
	 * résiliation l'en ont laissé seul : 33,34 € gardés sur 33,33, 33,33 et 33,34 se lisent en une échéance réglée, et non
	 * 33,33 € puis 0,01 €. Il fait toujours moins d'un centime par échéance. Une petite échéance encore due reste à part,
	 * la fiche la réclame, comme celle dont le débit n'a pas d'issue connue (`Payment::isCardAwaited()`).
	 */
	private static function mergeRounding(\Collection $cPayment): void {

		if($cPayment->count() < 2) {
			return;
		}

		$ePaymentLast = $cPayment->last();

		if(
			$ePaymentLast['paid'] === FALSE or
			$ePaymentLast->isCardAwaited() or
			round($ePaymentLast['amount'] * 100) >= Payment::model()->getPropertyRange('position')[1]
		) {
			return;
		}

		$cPayment->offsetUnset($ePaymentLast['position']);

		$ePaymentKept = $cPayment->last();
		$ePaymentKept['amount'] = round($ePaymentKept['amount'] + $ePaymentLast['amount'], 2);

	}

	/**
	 * L'échéancier écrit en base (`cPayment`) et, quand il n'est pas vide, le reçu de la souscription (`paymentPaid`),
	 * chaque échéance avec ce qui lui manque (`fillMissing()`). `truncate()` le réécrit, `fill()` dit ce qui en est demandé.
	 *
	 * @return list<array{float, string}> Le réglé cumulé à chaque règlement, dans l'ordre des dates, et la date de celui-ci
	 */
	private static function fillWritten(Pass $e): array {

		$e->expects(['structure', 'sale']);

		$e['cPayment'] = self::getByPass($e);

		if($e['cPayment']->empty()) {
			return [];
		}

		$cPaymentPaid = \payment\Payment::model()
			->select(['amountIncludingVat', 'paidAt'])
			->whereStructure($e['structure'])
			->whereSale($e['sale'])
			->whereStatus(\payment\Payment::PAID)
			->sort(['paidAt' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

		$settled = [];
		$total = 0.0;

		foreach($cPaymentPaid as $ePaymentPaid) {
			$total = round($total + $ePaymentPaid['amountIncludingVat'], 2);
			$settled[] = [$total, $ePaymentPaid['paidAt']];
		}

		$e['paymentPaid'] = $total;

		self::fillMissing($e['cPayment'], $total);

		return $settled;

	}

	/**
	 * Ce qu'il manque à chaque échéance pour être réglée (`missing`), les règlements `$paid` les couvrant dans leur ordre,
	 * et si elle l'est (`paid`). Le cumul les compte toutes : `$cPayment` est l'échéancier entier de l'abonnement, trié par
	 * position.
	 */
	private static function fillMissing(\Collection $cPayment, float $paid): void {

		$due = 0.0;

		foreach($cPayment as $ePayment) {

			$due = round($due + $ePayment['amount'], 2);

			$ePayment['missing'] = min($ePayment['amount'], max(0.0, round($due - $paid, 2)));
			$ePayment['paid'] = ($ePayment['missing'] === 0.0);

		}

	}

	/**
	 * Ce que la carte fait de chaque échéance de l'abonnement, `$paid` étant le réglé de sa vente et `$eLink` le lien de
	 * paiement actif sur elle ou sur sa facture, vide sans lien. `cardDebitAt`, le jour du débit de celles que la carte
	 * prendra, comme le débit les choisit (`Payment::acceptCardDebit()`) : jamais tentée, sans e-mail parti, qui se règle
	 * alors comme il le dit, à venir ou due depuis l'accord, les précédentes réglées ou débitées avant elle, et sans lien
	 * de paiement actif sur la vente ou sa facture. Une carte enregistrée après le débit du matin ne règle l'échéance du
	 * jour que le lendemain, dernier jour où elle la prend (`getCardDebitLimit()`). Les autres restent à régler, sans date
	 * de débit. `cardLinked`, celle que le lien réglé couvrirait. `cardSuspended`, celle que la carte prendrait à son
	 * tour, et que le lien actif retient seul : aucun débit à confirmer ne la précède, et la carte ou le lien règlent
	 * chacune des échéances d'avant. `cardRetained`, celle que la carte enregistrée prendrait, retenue derrière un débit à
	 * confirmer, tant qu'il n'est pas trop tard pour elle. La carte d'un abonnement marqué « Ne sera pas payé » n'en prend
	 * aucune, ni à une date, ni après un lien, ni derrière un débit à confirmer.
	 */
	public static function fillCardDebits(Pass $ePass, \Collection $cPayment, \payment\Link $eLink, float $paid): void {

		$ePass->expects(['cardExternalId', 'cardConsentAt', 'cardStoppedAt']);

		$consentDate = $ePass->getCardConsentDate();
		$neverPaid = $ePass->isNeverPaid();

		$debitable = ($eLink->empty() and $neverPaid === FALSE);
		$suspendable = ($eLink->notEmpty() and $neverPaid === FALSE);
		$due = 0.0;

		// Un débit resté sans réponse du prestataire avant l'échéance lue
		$unconfirmed = FALSE;

		foreach($cPayment as $ePayment) {

			$due = round($due + $ePayment['amount'], 2);

			// Le lien réglé couvre les échéances dans leur ordre, comme tout règlement (`fill()`)
			$ePayment['cardLinked'] = (
				$eLink->notEmpty() and
				round($paid + $eLink['amountIncludingVat'], 2) >= $due
			);

			$ePayment['cardDebitAt'] = NULL;
			$ePayment['cardSuspended'] = FALSE;
			$ePayment['cardRetained'] = FALSE;

			if($ePayment['paid']) {
				continue;
			}

			$debitAt = self::getCardDebitDate($ePayment['dueAt']);

			$ePayment['cardRetained'] = (
				$unconfirmed and
				$neverPaid === FALSE and
				$debitAt !== NULL and
				$ePass->hasCard() and
				$ePayment['card'] === NULL and
				$ePayment['emailedAt'] === NULL and
				$ePayment['cardLinked'] === FALSE
			);

			$unconfirmed = ($unconfirmed or $ePayment->isCardUnconfirmed());

			$acceptDebit = (
				$debitAt !== NULL and
				$ePayment['card'] === NULL and
				$ePayment['emailedAt'] === NULL and
				$ePayment['dueAt'] >= $consentDate
			);

			$ePayment['cardSuspended'] = ($suspendable and $acceptDebit);

			// Derrière un débit à confirmer, ou une échéance que ni la carte ni le lien ne règlent, ce n'est pas le lien qui
			// arrête la carte
			$suspendable = (
				$suspendable and
				$unconfirmed === FALSE and
				($acceptDebit or $ePayment['cardLinked'])
			);

			if($debitable and $acceptDebit) {
				$ePayment['cardDebitAt'] = $debitAt;
			} else {
				// Une échéance que la carte ne prend pas retient les suivantes, que le débit ne prend qu'après elle
				$debitable = FALSE;
			}

		}

	}

	/**
	 * L'e-mail du jour de l'échéance, le matin (`pass/cron/payment`), pour les structures ouvertes qui ont une
	 * échéance de ce jour ou de la veille. Il ne part que le jour même, son texte disant que l'échéance tombe aujourd'hui, ou
	 * le lendemain pour un nombre de livraisons réglé en une fois, dont l'échéance nait souvent après l'heure de l'e-mail
	 * (`isCountEmailLate()`).
	 *
	 * @return int le nombre d'échéances dont l'e-mail est parti
	 */
	public static function emailDue(): int {

		$sent = 0;

		$cStructure = self::getStructures(Payment::model()->whereDueAt('IN', [\Clock::date(), self::getYesterday()]));

		foreach($cStructure as $eStructure) {

			if($eStructure->active()) {
				$sent += self::emailDueByStructure($eStructure);
			}

		}

		return $sent;

	}

	/**
	 * Les échéances du jour de la structure, d'un abonnement en cours ou terminé : une offre COUNT a des échéances
	 * mensuelles après sa dernière livraison. Une échéance déjà couverte par les règlements n'en reçoit pas, donc jamais
	 * la 1re réglée à l'ajout. Réglé en une fois et marqué « Ne sera pas payé », l'abonnement n'en reçoit pas non plus :
	 * l'e-mail demanderait ce que la structure ne réclame plus. Une échéance qui échoue ne prive pas les suivantes de leur
	 * tour.
	 */
	public static function emailDueByStructure(\structure\Structure $eStructure): int {

		$cPass = Pass::model()
			->select(Pass::getSelection())
			->whereId('IN', new PaymentModel()
				->select('pass')
				->whereStructure($eStructure)
				->whereDueAt('IN', [\Clock::date(), self::getYesterday()])
				->whereEmailedAt(NULL)
				->getSql())
			->whereStatus('IN', [Pass::ACTIVE, Pass::CLOSED])
			->getCollection();

		$sent = 0;

		foreach($cPass as $ePass) {

			if(
				$ePass->isPaidOnce() and
				$ePass->isNeverPaid()
			) {
				continue;
			}

			try {
				self::fill($ePass);
			}
			catch(\Throwable $exception) {
				trigger_error('Due emails of pass #'.$ePass['id'].' not read: '.$exception->getMessage(), E_USER_WARNING);
				continue;
			}

			foreach($ePass['cPayment'] as $ePayment) {

				// Une échéance débitée ce matin sur la carte reçoit son e-mail, qui dit le montant débité. Celle que la carte
				// débite encore, ou débitera demain matin, reçoit le sien de l'issue du débit (`emailCardResult()`)
				if(
					(
						$ePayment['dueAt'] !== \Clock::date() and
						self::isCardEmailDropped($ePass, $ePayment) === FALSE and
						self::isCountEmailLate($ePass, $ePayment) === FALSE
					) or
					$ePayment['emailedAt'] !== NULL or
					($ePayment['paid'] and $ePayment['card'] !== Payment::PAID) or
					self::isCardEmailHeld($ePass, $ePayment)
				) {
					continue;
				}

				$ePayment['cardDebited'] = self::getCardDebited($ePayment);

				try {

					if(
						self::isCountOnce($ePass) and
						self::isAlreadyClaimed($ePass)
					) {
						continue;
					}

					if(self::emailPayment($ePass, $ePayment)) {
						$sent++;
					}

				}
				catch(\Throwable $exception) {
					trigger_error('Due email of pass payment #'.$ePayment['id'].' not sent: '.$exception->getMessage(), E_USER_WARNING);
				}

			}

		}

		return $sent;

	}

	/**
	 * Les parts restées dues que le solde couvre, réglées chaque matin avant l'e-mail de cagnotte basse
	 * (`pass/cron/wallet:low`), structure par structure, dans sa base. Un crédit validé reste acquis quand le débit qui le suit
	 * échoue (`PaymentObserverLib::walletCreated()`), et un solde se libère aussi sans crédit, par la part rendue d'une
	 * livraison remise à livrer : sans cette reprise, la part attendrait un autre crédit ou une autre livraison faite.
	 */
	public static function resumeWallet(): void {

		foreach(self::getStructures(Pass::model()) as $eStructure) {

			\structure\StructureLib::runInStructurePass($eStructure, 'PaymentLib::resumeWallet', migrate: FALSE, closure: function() use($eStructure): void {
				PassLib::debitWalletCollection(self::getWalletDue($eStructure));
			});

		}

	}

	/**
	 * Les abonnements de la structure dont une part de livraison faite reste à régler par la cagnotte. Terminé ou résilié, un
	 * abonnement la doit encore. Lus sans verrou : une ligne n'est qu'une candidate, que `PassLib::debitWallet()` relit sous
	 * le verrou de la fiche du client, et la fiche d'un client à jour ne se verrouille pas.
	 *
	 * Seuls se lisent ceux dont la vente se débite encore (`\payment\WalletLib::debitSale()`) : ni les abonnements soldés,
	 * qui s'accumulent d'année en année, ni ceux marqués « Ne sera pas payé ».
	 */
	public static function getWalletDue(\structure\Structure $eStructure): \Collection {

		$cPass = self::selectWallet($eStructure)
			->whereSale('IN', new \selling\SaleModel()
				->select('id')
				->whereStructure($eStructure)
				->or(
					fn() => $this->wherePaymentStatus(NULL),
					fn() => $this->wherePaymentStatus('IN', [\selling\Sale::NOT_PAID, \selling\Sale::PARTIAL_PAID])
				)
				->getSql())
			->getCollection();

		self::fillSettledByPasses($cPass);
		self::fillWalletDueByPasses($cPass);

		return $cPass->find(fn(Pass $ePass) => $ePass['walletDue'] > 0.0);

	}

	// Les abonnements de la structure réglés par la cagnotte, en cours, terminés ou résiliés : l'appelant les restreint
	private static function selectWallet(\structure\Structure $eStructure): PassModel {

		return Pass::model()
			->select(Pass::getSelection())
			->whereStructure($eStructure)
			->whereOffer('IN', new OfferModel()
				->select('id')
				->whereStructure($eStructure)
				->wherePaymentMode(Offer::WALLET)
				->getSql())
			->sort(['id' => SORT_ASC]);

	}

	/**
	 * L'e-mail de cagnotte basse, le matin (`pass/cron/wallet:low`), pour les structures ouvertes qui ont un
	 * abonnement en cours.
	 *
	 * @return int le nombre d'abonnements dont l'e-mail est parti
	 */
	public static function emailWalletLow(): int {

		$sent = 0;

		foreach(self::getStructures(Pass::model()->whereStatus(Pass::ACTIVE)) as $eStructure) {

			if($eStructure->active()) {
				$sent += self::emailWalletLowByStructure($eStructure);
			}

		}

		return $sent;

	}

	/**
	 * Les abonnements en cours d'une offre réglée par la cagnotte dont le solde libre ne couvre plus les parts dues et
	 * les deux prochaines livraisons (`fillWalletLow()`). L'e-mail part une fois, puis un crédit de la cagnotte le réarme :
	 * il repart quand le dernier crédit est postérieur au dernier envoi. Un abonnement qui échoue ne prive pas les
	 * suivants de leur tour.
	 */
	public static function emailWalletLowByStructure(\structure\Structure $eStructure): int {

		$cPass = self::selectWallet($eStructure)
			->whereStatus(Pass::ACTIVE)
			->getCollection();

		$sent = 0;

		foreach($cPass as $ePass) {

			try {

				if($ePass->acceptWalletEmail() === FALSE) {
					continue;
				}

				self::fillWalletLow($ePass);

				if(
					$ePass['walletMissing'] > 0.0 and
					self::emailWallet($ePass)
				) {
					$sent++;
				}

			}
			catch(\Throwable $exception) {
				trigger_error('Wallet low email of pass #'.$ePass['id'].' not sent: '.$exception->getMessage(), E_USER_WARNING);
			}

		}

		return $sent;

	}

	/**
	 * Ce que la cagnotte doit couvrir : les parts des livraisons faites que la cagnotte n'a pas réglées, puis les parts
	 * des deux prochaines livraisons à faire, chacune dans `cDeliveryWallet` avec son montant (`walletAmount`) et son
	 * état (`walletDue`). `walletBalance` est le solde de la cagnotte, `walletMissing` ce qui manque à son solde libre de la cagnotte, net de ce que les autres
	 * usages y retiennent (`\payment\WalletLib::getReserved()`), et `walletRefill` dit si le client peut la recharger
	 * par carte, depuis son compte. `walletPublic` dit si la structure montre le solde à ses clients : éteint, l'e-mail
	 * le tait.
	 */
	public static function fillWalletLow(Pass $ePass): void {

		$ePass->expects(['structure', 'sale', 'price', 'deliveries', 'customer' => ['wallet', 'user']]);

		$cDelivery = DeliveryLib::getByPass($ePass);

		$cDeliveryDone = $cDelivery->find(fn(Delivery $eDelivery) => $eDelivery['status'] === Delivery::DONE);
		$cDeliveryNext = $cDelivery->find(fn(Delivery $eDelivery) => $eDelivery['status'] === Delivery::PLANNED, limit: 2);

		$paid = \payment\Payment::model()
			->select(['id', 'amountIncludingVat'])
			->whereSale($ePass['sale'])
			->whereStatus(\payment\Payment::PAID)
			->getCollection()
			->sum('amountIncludingVat');

		$cDeliveryWallet = new \Collection();

		// Les parts dans l'ordre du débit, faites puis à faire, chacune celle de sa position (`PassLib::debitWallet()`)
		$positions = [];

		foreach($cDeliveryDone as $eDelivery) {

			$positions[] = $eDelivery['position'];

			$share = DeliveryLib::getCumulatedByPositions($ePass, [$eDelivery['position']]);
			$unpaid = round(min($share, DeliveryLib::getCumulatedByPositions($ePass, $positions) - $paid), 2);

			if($unpaid > 0.0) {
				$eDelivery['walletAmount'] = $unpaid;
				$eDelivery['walletDue'] = TRUE;
				$cDeliveryWallet[$eDelivery['id']] = $eDelivery;
			}

		}

		foreach($cDeliveryNext as $eDelivery) {

			$positions[] = $eDelivery['position'];

			$eDelivery['walletAmount'] = DeliveryLib::getCumulatedByPositions($ePass, [$eDelivery['position']]);
			$eDelivery['walletDue'] = FALSE;
			$cDeliveryWallet[$eDelivery['id']] = $eDelivery;

		}

		$eCustomer = $ePass['customer'];
		$eCustomer['structure'] = $ePass['structure'];

		$needed = max(0.0, DeliveryLib::getCumulatedByPositions($ePass, $positions) - $paid);
		// Une fiche sans cagnotte ouverte n'a rien pour régler ses parts
		$balance = ($eCustomer['wallet'] === NULL) ? 0.0 : $eCustomer['wallet'];
		$available = $balance - \payment\WalletLib::getReserved($eCustomer);

		$ePass['cDeliveryWallet'] = $cDeliveryWallet;
		$ePass['walletBalance'] = $balance;
		$ePass['walletPublic'] = $ePass['structure']->conf(\selling\Configuration::class)['walletPublic'];
		$ePass['walletMissing'] = round(max(0.0, $needed - $available), 2);
		$ePass['walletRefill'] = (
			$eCustomer['user']->notEmpty() and
			$eCustomer->acceptPublicWalletOnline()
		);

	}

	/**
	 * Ce que le client d'un abonnement en cours réglé par la cagnotte lit sur la commande de sa souscription, à partir de ce que
	 * la page a déjà lu (`PassLib::fillDeliveries()`, les règlements de la vente `$eSale`) : la part d'une livraison
	 * `walletShare`, ou NULL quand la dernière prend un reste et que les parts diffèrent, le nombre de livraisons faites
	 * que la cagnotte a réglées en entier `walletDone`, dans l'ordre du débit (`PassLib::debitWallet()`), et son solde
	 * `walletBalance`, que la structure choisit de montrer à ses clients (`walletPublic`), NULL sinon.
	 *
	 * Une livraison faite reste due quand le solde libre de la cagnotte ne couvre pas sa part entière, et le prochain
	 * crédit la règle (`PaymentObserverLib::walletCreated()`) : `walletDue` compte ces livraisons, `walletLeft` dit ce
	 * qu'elles demandent, `walletShort` que le solde libre ne couvre pas la plus ancienne, et `walletRefill` que le client qui lit peut
	 * recharger sa cagnotte par carte depuis son compte, la porte de `/payment/wallet:refill`.
	 */
	public static function fillWalletCustomer(Pass $ePass, \selling\Sale $eSale): void {

		$ePass->expects(['price', 'deliveries', 'cDelivery', 'cDeliveryDone']);
		$eSale->expects(['cPayment', 'structure', 'customer' => ['wallet', 'user']]);

		$shares = [];

		foreach($ePass['cDelivery'] as $eDelivery) {
			if($eDelivery['status'] !== Delivery::CANCELED) {
				$shares[] = DeliveryLib::getCumulatedByPositions($ePass, [$eDelivery['position']]);
			}
		}

		$paid = $eSale['cPayment']
			->find(fn(\payment\Payment $ePayment) => $ePayment['status'] === \payment\Payment::PAID)
			->sum('amountIncludingVat');

		$positions = $ePass['cDeliveryDone']->getColumn('position');
		sort($positions);

		$done = 0;

		foreach($positions as $index => $position) {
			if(round(DeliveryLib::getCumulatedByPositions($ePass, array_slice($positions, 0, $index + 1)) - $paid, 2) <= 0.0) {
				$done++;
			}
		}

		$ePass['walletShare'] = (count(array_unique($shares)) === 1) ? $shares[0] : NULL;
		$ePass['walletDone'] = $done;
		$ePass['walletPublic'] = $eSale['structure']->conf(\selling\Configuration::class)['walletPublic'];
		// Une fiche sans cagnotte ouverte n'a rien à débiter, comme dans l'e-mail de cagnotte basse (`fillWalletLow()`)
		$balance = ($eSale['customer']['wallet'] === NULL) ? 0.0 : $eSale['customer']['wallet'];

		$ePass['walletBalance'] = $ePass['walletPublic'] ? $balance : NULL;

		$ePass['walletDue'] = count($positions) - $done;
		$ePass['walletLeft'] = round(max(0.0, DeliveryLib::getCumulatedByPositions($ePass, $positions) - $paid), 2);
		$ePass['walletShort'] = FALSE;
		$ePass['walletRefill'] = FALSE;

		if($ePass['walletDue'] > 0) {

			$eCustomer = $eSale['customer'];
			$eCustomer['structure'] = $eSale['structure'];

			// Le débit va par parts entières, de la plus ancienne : la cagnotte ne règle rien tant que son solde libre
			// ne couvre pas ce que demande la première livraison due
			$first = round(DeliveryLib::getCumulatedByPositions($ePass, array_slice($positions, 0, $done + 1)) - $paid, 2);

			$ePass['walletShort'] = (round($balance - \payment\WalletLib::getReserved($eCustomer), 2) < $first);
			$ePass['walletRefill'] = (
				$eCustomer->canPublic() and
				$eCustomer->acceptPublicWalletOnline()
			);

		}

	}

	/**
	 * L'e-mail de cagnotte basse, réservé avant l'envoi comme celui d'une échéance (`emailPayment()`) : la réservation ne
	 * passe que si la date d'envoi n'a pas bougé depuis la lecture, et un échec d'envoi la défait.
	 */
	private static function emailWallet(Pass $ePass): bool {

		$emails = $ePass['customer']->getDocumentEmails(\selling\Pdf::INVOICE);

		if($emails === []) {
			return FALSE;
		}

		// Ce qui reste à livrer, que l'e-mail dit, se lit avant la réservation de l'envoi
		PassLib::fillNext(new \Collection([$ePass['id'] => $ePass]));

		Pass::model()->beginTransaction();

		try {

			if(PassLib::reserveWalletEmail($ePass) === FALSE) {
				Pass::model()->commit();
				return FALSE;
			}

			self::send($ePass, MailUi::getWalletLowMail($ePass), $emails);

		}
		catch(\Throwable $exception) {
			Pass::model()->rollBack();
			throw $exception;
		}

		Pass::model()->commit();

		return TRUE;

	}

	/**
	 * L'e-mail du jour de l'échéance attend l'issue du débit : la carte le tient en cours ou illisible, ou le retentera
	 * demain matin, enregistrée pour cette échéance, que ce soit après le débit du matin ou après un débit libéré. Un
	 * débit que le lendemain refuse encore (`Payment::acceptCardDebit()`) envoie l'e-mail à son tour
	 * (`emailCardResult()`), un jour plus tard ; une carte retirée d'ici là, le lendemain à 08:00 (`isCardEmailDropped()`).
	 * Le client ne reçoit jamais « à régler » pour une échéance que sa carte débite ensuite.
	 */
	private static function isCardEmailHeld(Pass $ePass, Payment $ePayment): bool {

		return (
			in_array($ePayment['card'], [Payment::PROCESSING, Payment::UNKNOWN], TRUE) or
			(
				$ePayment['card'] === NULL and
				$ePass->hasCard() and
				$ePayment['dueAt'] >= substr($ePass['cardConsentAt'], 0, 10)
			)
		);

	}

	/**
	 * L'échéance d'hier dont l'e-mail attendait le débit de ce matin (`isCardEmailHeld()`), et dont la carte a été
	 * retirée après le débit d'hier : aucun débit ne vient, l'e-mail ordinaire part ce matin.
	 */
	private static function isCardEmailDropped(Pass $ePass, Payment $ePayment): bool {

		return (
			$ePayment['dueAt'] === self::getYesterday() and
			$ePayment['card'] === NULL and
			$ePass['cardStoppedAt'] !== NULL and
			$ePass['cardStoppedAt'] >= $ePayment['dueAt'].' '.self::CARD_HOUR
		);

	}

	// Un nombre de livraisons réglé en une fois, dont l'échéance nait et s'efface avec la première livraison
	private static function isCountOnce(Pass $ePass): bool {
		return ($ePass->isPaidOnce() and $ePass['offer']->isCount());
	}

	/**
	 * L'échéance d'hier d'un nombre de livraisons réglé en une fois : elle nait quand le producteur marque la première
	 * livraison, d'ordinaire après l'heure de l'e-mail du jour, qui part alors le lendemain.
	 */
	private static function isCountEmailLate(Pass $ePass, Payment $ePayment): bool {
		return ($ePayment['dueAt'] === self::getYesterday() and self::isCountOnce($ePass));
	}

	/**
	 * Le règlement d'un nombre de livraisons réglé en une fois a déjà été demandé au client, ou il est en cours au TPE.
	 * L'échéance ne le dit pas toujours : « Remettre à livrer » l'efface avec les dates de son e-mail et de sa relance
	 * (`followFirstDeliveries()`), que l'historique de la vente garde (`recordClaim()`). Une fois facturé, c'est la facture qui
	 * se relance, et un lien de paiement envoyé demande la même somme tant qu'il est valide.
	 *
	 * Sans l'événement, l'e-mail ne laisserait pas de trace : il ne part pas, et la passe continue pour les autres abonnés.
	 */
	private static function isAlreadyClaimed(Pass $ePass): bool {

		$ePass->expects(['structure', 'sale' => ['structure', 'invoice']]);

		$eEvent = \selling\Event::model()
			->select('id')
			->whereFqn(self::CLAIM_EVENT)
			->get();

		if($eEvent->empty()) {
			throw new \Exception('Missing event \''.self::CLAIM_EVENT.'\', run data/upgrade');
		}

		$eSale = $ePass['sale'];
		$eInvoice = $eSale['invoice'];

		return (
			\selling\History::model()
				->whereSale($eSale)
				->whereEvent($eEvent)
				->exists() or
			\payment\TerminalLib::isSentBySale($eSale) or
			(
				$eInvoice->notEmpty() and
				\selling\Invoice::model()
					->whereId($eInvoice)
					->whereRemindedAt('!=', NULL)
					->exists()
			) or
			\payment\Link::model()
				->whereStructure($ePass['structure'])
				->or(
					fn() => $this->whereSale($eSale),
					fn() => $this->whereInvoice('IN', new \Collection($eInvoice->empty() ? [] : [$eInvoice]))
				)
				->whereStatus(\payment\Link::ACTIVE)
				->whereValidUntil('>=', \Clock::date())
				->whereSentToClientAt('!=', NULL)
				->exists()
		);

	}

	/**
	 * L'historique de la vente garde qu'un nombre de livraisons réglé en une fois a été demandé au client, par l'e-mail de
	 * l'échéance ou une relance. Dans la transaction qui réserve l'envoi : la trace et la réservation tiennent ou tombent
	 * ensemble.
	 */
	private static function recordClaim(Pass $ePass): void {

		if(self::isCountOnce($ePass)) {
			\selling\HistoryLib::createByElement($ePass['sale'], self::CLAIM_EVENT);
		}

	}

	private static function getYesterday(): string {
		return date('Y-m-d', strtotime(\Clock::date().' - 1 day'));
	}

	// Le montant que la carte a débité, que l'e-mail de l'échéance dit
	private static function getCardDebited(Payment $ePayment): ?float {

		if($ePayment['card'] !== Payment::PAID) {
			return NULL;
		}

		return (float)\payment\Payment::model()
			->whereId($ePayment['cardPayment'])
			->whereStructure($ePayment['structure'])
			->getValue('amountIncludingVat');

	}

	/**
	 * L'e-mail d'une échéance dont le débit se tranche après l'e-mail du jour (`DUE_HOUR`), qui l'a laissée à son issue
	 * (`isCardEmailHeld()`) : débitée, il dit le montant ; libérée sans autre débit à venir, ou encore illisible après la
	 * reprise de nuit (`$retried`), c'est l'e-mail ordinaire, qui n'invite pas à régler un débit illisible. Un débit qui
	 * devient illisible attend cette reprise, qui le tranche le plus souvent en refus, avec son propre e-mail. Un débit
	 * encore en cours attend son issue, une échéance libérée dont la carte reste enregistrée attend la passe du lendemain,
	 * qui la débite ou, quand il est trop tard pour elle (`getCardDebitLimit()`), envoie l'e-mail ordinaire ici, et un refus
	 * a son propre e-mail (`fallBackCard()`). Avant l'heure de l'e-mail du jour, celui-ci s'en charge. D'une
	 * structure fermée, le client ne reçoit pas l'e-mail d'une échéance libérée, qui l'inviterait à régler ; celui d'un débit
	 * abouti ou illisible part, comme celui d'un refus, qui l'invite à voir avec le producteur, sans lien de paiement neuf.
	 *
	 * L'e-mail d'un débit illisible a mis le client en garde : l'issue que la reprise de nuit lui trouve en envoie un
	 * second. Libérée, l'échéance se règle alors comme il le dit, la carte ne prenant plus une échéance réclamée. Réglée
	 * autrement, ou sur un abonnement marqué « Ne sera pas payé » (`Pass::isNeverPaid()`), elle ne reçoit que l'e-mail
	 * d'un débit abouti : les autres inviteraient à régler. Avec Stripe, seul le refus mène aujourd'hui à ce second
	 * e-mail : la reprise de nuit (`\stripe\PassCardLib::resumeUnknown()`) annule la part et conclut au refus, ou laisse
	 * le débit illisible, et ne sait pas conclure un encaissement. Le débit abouti et la libération ne s'y rendent pas.
	 */
	private static function emailCardResult(Payment $e, string $outcome, bool $retried): void {

		$ePass = PassLib::getById($e['pass']['id'], Pass::getSelection());

		if($ePass->empty()) {
			return;
		}

		self::fill($ePass);

		$ePayment = $ePass['cPayment']->find(fn(Payment $ePaymentPass) => $ePaymentPass->is($e))->first() ?? new Payment();

		$concluded = ($retried and in_array($outcome, [PassCardLib::PAID, PassCardLib::RELEASED], TRUE));

		if(
			$ePayment->empty() or
			($ePass->isNeverPaid() and $ePayment['card'] !== Payment::PAID) or
			($ePayment['emailedAt'] !== NULL and $concluded === FALSE) or
			$ePayment['dueAt'] > \Clock::date() or
			($ePayment['dueAt'] === \Clock::date() and substr(\Clock::datetime(), 11, 5) < self::DUE_HOUR) or
			in_array($ePass['status'], [Pass::ACTIVE, Pass::CLOSED], TRUE) === FALSE
		) {
			return;
		}

		$send = match($ePayment['card']) {
			Payment::PAID => TRUE,
			Payment::UNKNOWN => ($retried and $ePayment['paid'] === FALSE),
			Payment::PROCESSING, Payment::FAILED => FALSE,
			NULL => (
				$ePass['structure']->active() and
				$ePayment['paid'] === FALSE and
				($outcome !== PassCardLib::RELEASED or $ePass->hasCard() === FALSE or $ePayment['emailedAt'] !== NULL)
			),
		};

		if($send === FALSE) {
			return;
		}

		$ePayment['cardDebited'] = self::getCardDebited($ePayment);

		self::emailPayment($ePass, $ePayment, $concluded);

	}

	/**
	 * L'e-mail d'une échéance, réservé avant l'envoi comme la relance des impayés d'une AMAP
	 * (`\amap\DistributionLib::reserveUnpaidEmail()`) : une seconde passe qui croise la première ne le renvoie pas.
	 * L'envoi n'écrit que l'e-mail en attente (`\mail\SendLib`), dans la même transaction : un échec défait aussi la
	 * réservation, et l'échéance repart à la passe suivante du jour.
	 */
	private static function emailPayment(Pass $ePass, Payment $ePayment, bool $concluded = FALSE): bool {

		$emails = $ePass['customer']->getDocumentEmails(\selling\Pdf::INVOICE);

		if($emails === []) {
			return FALSE;
		}

		// Se lit avant la réservation de l'envoi
		self::fillDue($ePass);

		Payment::model()->beginTransaction();

		try {

			if(self::reserveEmail($ePayment, $concluded) === FALSE) {
				Payment::model()->commit();
				return FALSE;
			}

			self::recordClaim($ePass);
			self::send($ePass, MailUi::getDueMail($ePass, $ePayment, $ePayment['cardDebited']), $emails);

		}
		catch(\Throwable $exception) {
			Payment::model()->rollBack();
			throw $exception;
		}

		Payment::model()->commit();

		return TRUE;

	}

	// Ce que l'e-mail d'une échéance dit de l'abonnement en plus de ses échéances (`fill()`) : ce qui reste à livrer, et le
	// mode de règlement relu de sa vente
	public static function fillDue(Pass $ePass): void {

		PassLib::fillNext(new \Collection([$ePass['id'] => $ePass]));
		PassLib::fillPaymentWay($ePass);

	}

	/**
	 * Un e-mail par échéance, sauf l'issue d'un débit illisible (`$concluded`), que le client reçoit après la mise en
	 * garde : le prestataire ne la rend qu'à la passe qui l'a écrite sous le verrou, et `PassCardLib::SKIPPED` à une passe
	 * qui la croise, donc une seule fois. Une échéance décalée depuis sa lecture (`followFirstDelivery()`) ne se réserve pas :
	 * l'e-mail dirait l'ancienne date. Celle que le producteur vient de relancer non plus.
	 */
	private static function reserveEmail(Payment $ePayment, bool $concluded): bool {

		$ePayment['emailedAt'] = \Clock::datetime();

		return (Payment::model()
			->select(['emailedAt'])
			->whereEmailedAt(NULL, if: $concluded === FALSE)
			->whereRemindedAt($ePayment['remindedAt'], if: $concluded === FALSE)
			->whereDueAt($ePayment['dueAt'])
			->update($ePayment) === 1);

	}

	/**
	 * La relance d'une échéance passée et non réglée, envoyée par le producteur depuis la fiche, la 1re puis la 2e
	 * (`Payment::getPendingReminder()`), jamais celle que la carte du client va débiter ni celle d'un abonnement marqué
	 * « Ne sera pas payé » (`Payment::acceptRemind()`). La vente de la souscription se relit sous verrou, comme chez
	 * chaque écrivain de ses règlements : un règlement noté en même temps est vu avant de relancer. La date de la relance
	 * se réserve avant l'envoi : deux clics ne font partir qu'une relance, et une échéance décalée depuis sa lecture
	 * (`followFirstDelivery()`) ne se relance pas, le client recevrait l'ancienne date. Un refus ne suit aucune écriture : il
	 * valide la transaction, qui ne fait que lever le verrou, au lieu de la défaire, ce qui viderait aussi celle de
	 * l'appelant.
	 */
	public static function remind(Payment $ePayment): void {

		$ePayment->expects(['id', 'pass', 'position']);

		// Lue avant la transaction, dont le verrou de la vente doit être la première lecture : le lien d'un abonnement à sa
		// vente ne change jamais (`PassLib::getBySale()`)
		$eSale = PassLib::getById($ePayment['pass']['id'], ['sale'])['sale'];

		\selling\Sale::model()->beginTransaction();

		// Une lecture qui lève défait la transaction, qui ne porte encore que le verrou de la vente
		try {

			\selling\Sale::model()->lockForUpdate($eSale);

			$ePass = PassLib::getById($ePayment['pass']['id'], Pass::getSelection());

			PassLib::fillCard($ePass);

			// Vide quand l'échéance n'est plus demandée depuis que la page s'est ouverte (`fill()`)
			$ePaymentRead = $ePass['cPayment']->find(fn(Payment $ePaymentPass) => $ePaymentPass->is($ePayment))->first() ?? new Payment();

			$reminder = ($ePaymentRead->notEmpty() and $ePaymentRead->acceptRemind()) ? $ePaymentRead->getPendingReminder() : NULL;
			$emails = $ePass['customer']->getDocumentEmails(\selling\Pdf::INVOICE);

		}
		catch(\Throwable $exception) {
			\selling\Sale::model()->rollBack();
			throw $exception;
		}

		$fw = new \FailWatch();

		if($reminder === NULL) {
			Payment::fail('noReminder');
		} else if($emails === []) {
			\selling\Pdf::fail('noCustomerEmail');
		}

		$fw->validate(onKo: fn() => \selling\Sale::model()->commit());

		$property = match($reminder) {
			\selling\Invoice::REMINDER_FIRST => 'remindedAt',
			\selling\Invoice::REMINDER_SECOND => 'secondRemindedAt',
		};

		$ePaymentRead[$property] = \Clock::date();

		$mPayment = Payment::model()
			->select([$property])
			->whereDueAt($ePaymentRead['dueAt']);

		if($reminder === \selling\Invoice::REMINDER_FIRST) {
			$mPayment->whereRemindedAt(NULL);
		} else {
			$mPayment->whereSecondRemindedAt(NULL);
		}

		if($mPayment->update($ePaymentRead) !== 1) {
			Payment::fail('noReminder');
		}

		$fw->validate(onKo: fn() => \selling\Sale::model()->commit());

		try {
			self::recordClaim($ePass);
			self::send($ePass, MailUi::getReminderMail($ePass, $ePaymentRead, $reminder), $emails);
		}
		catch(\Throwable $exception) {
			\selling\Sale::model()->rollBack();
			throw $exception;
		}

		\selling\Sale::model()->commit();

	}

	// Un message par adresse, pour qu'aucun destinataire ne voie les autres, comme la relance d'une facture
	public static function send(Pass $ePass, array $content, array $emails): void {

		$eStructure = $ePass['structure'];

		foreach($emails as $email) {

			new \mail\SendLib()
				->setStructure($eStructure)
				->setCustomer($ePass['customer'])
				->setFromName($eStructure['name'])
				->setTo($email)
				->setReplyTo($eStructure['legalEmail'])
				->setContent(...$content)
				->send();

		}

	}

	/**
	 * Ce que les abonnés de la console et de la liste de préparation doivent déjà. Une échéance est à régler le jour même
	 * et en retard le lendemain, sauf celle que la carte tient (`Payment::isCardHeld()`). Chaque abonnement reçoit :
	 * - `owed`, le reste dû : ce qui manque aux échéances à régler et en retard ; sans échéance, à la demande avant la
	 *   première livraison faite, tout son reste depuis la souscription ; réglé par la cagnotte, ce que doivent ses
	 *   livraisons faites (`walletDue`, `fillWalletDueByPasses()`) ; marqué « Ne sera pas payé » (`Pass::isNeverPaid()`),
	 *   rien ;
	 * - `owedLate`, la part en retard de `owed`, `paymentLate`, la date de sa première échéance, NULL sans retard, et
	 *   `cPaymentLate`, ses échéances ;
	 * - `paymentDue`, la date de la première échéance à régler et non en retard, NULL quand aucune ne tombe ce jour ;
	 * - `cPaymentNext`, les échéances ni réglées, ni dues, ni à confirmer, jusqu'à `PassSetting::HORIZON_DAYS` jours, ou
	 *   jusqu'à `$date` quand elle est plus loin ;
	 * - `paymentNext`, la date de la première d'entre elles, aussi loin qu'elle soit, NULL sans échéance à venir ;
	 * - `ePaymentToConfirm`, la première échéance dont le débit est à vérifier (`Payment::isCardToConfirm()`), y compris
	 *   celle d'un abonnement soldé, résilié et remboursé avant que l'issue du débit soit connue.
	 *
	 * Deux requêtes pour toute la liste, sur les seuls abonnés qui doivent encore quelque chose
	 * (`fillSettledByPasses()`, posé sur chacun pour sa rangée) : un abonnement soldé ne doit rien, même si sa vente
	 * reste « Payée partiellement ». Les échéances à venir se lisent aussi : sans elles, un abonné qui n'a pas d'échéance ne
	 * se distinguerait pas de celui dont aucune n'est encore due. Les livraisons faites des abonnés réglés
	 * par la cagnotte se lisent en une requête de plus, comme les liens de paiement des abonnés qui ont une carte et les
	 * débits sans issue connue des abonnés soldés qui en ont donné une (`getAwaited()`).
	 *
	 * `$date` est la date de livraison dont la page, la feuille ou l'export lit ces abonnements : ce qui sera dû ce jour-là
	 * (`Pass::getOwedOn()`) se lit aussi loin qu'elle soit. Le retard reste celui d'aujourd'hui.
	 */
	public static function fillLate(\Collection $ccPass, ?string $date = NULL): void {

		$cPassAll = new \Collection();

		foreach($ccPass as $cPass) {
			$cPassAll->mergeCollection($cPass, reindex: FALSE);
		}

		self::fillSettledByPasses($cPassAll);
		self::fillWalletDueByPasses($cPassAll);

		$cPassRead = new \Collection();
		$cPassSettled = new \Collection();

		foreach($cPassAll as $ePass) {

			$ePass['owed'] = 0.0;
			$ePass['owedLate'] = 0.0;
			$ePass['paymentLate'] = NULL;
			$ePass['cPaymentLate'] = new \Collection();
			$ePass['paymentDue'] = NULL;
			$ePass['paymentNext'] = NULL;
			$ePass['cPaymentNext'] = new \Collection();
			$ePass['ePaymentToConfirm'] = new Payment();

			// Avant la cagnotte : la souscription qu'elle règle se marque aussi « Ne sera pas payé »
			if($ePass->isNeverPaid()) {
				continue;
			}

			// Réglé par la cagnotte, il doit les livraisons faites qu'elle n'a pas réglées, comme sur sa fiche : sa vente
			// n'est payée qu'à la dernière livraison débitée, et ses livraisons à venir ne sont pas une dette
			if($ePass['offer']->isWallet()) {
				$ePass['owed'] = $ePass['walletDue'];
				continue;
			}

			if($ePass['isSettled'] === FALSE) {
				$cPassRead[$ePass['id']] = $ePass;
			} else if($ePass['cardConsentAt'] !== NULL) {
				$cPassSettled[$ePass['id']] = $ePass;
			}

		}

		foreach(self::getAwaited($cPassSettled) as $ePass) {
			$cPassRead[$ePass['id']] = $ePass;
		}

		if($cPassRead->empty()) {
			return;
		}

		$ccPayment = Payment::model()
			->select(['pass', 'position', 'dueAt', 'amount', 'card', 'cardAt', 'emailedAt', 'remindedAt', 'secondRemindedAt'])
			->wherePass('IN', $cPassRead)
			->sort(['position' => SORT_ASC])
			->getCollection(NULL, NULL, ['pass', 'position']);

		$today = \Clock::date();
		$horizon = max(PassSetting::getHorizon(), $date ?? $today);

		// La console est celle d'une seule structure, qui borne les règlements comme dans `fill()`
		$paid = ($ccPayment->empty()) ? [] : \payment\Payment::model()
			->select(['sale', 'total' => new \Sql('SUM(amountIncludingVat)', 'float')])
			->whereStructure($cPassRead->first()['structure'])
			->whereSale('IN', $cPassRead->getColumnCollection('sale'))
			->whereStatus(\payment\Payment::PAID)
			->group('sale')
			->getCollection(index: 'sale')
			->makeArray(fn(\payment\Payment $ePayment) => round($ePayment['total'], 2), preserveKeys: TRUE);

		$cPassCard = $cPassRead->find(fn(Pass $ePass) => $ePass->hasCard());

		$cLink = $cPassCard->empty() ?
			new \Collection() :
			\payment\LinkLib::getActiveBySales($cPassCard->first()['structure'], $cPassCard->getColumnCollection('sale'));

		foreach($cPassRead as $passId => $ePass) {

			if($ccPayment->offsetExists($passId) === FALSE) {
				$ePass['owed'] = $ePass->getSettledRemaining();
				continue;
			}

			$cPayment = $ccPayment[$passId];
			$covered = $paid[$ePass['sale']['id']] ?? 0.0;

			self::fillMissing($cPayment, $covered);

			// Le même échéancier que celui de la fiche (`fill()`), sur le dû et le réglé net déjà lus pour toute la liste. En
			// cours sans avoir de livraison, `settledDue` est le prix, et rien n'en est retiré
			self::applyTruncation($cPayment, $ePass['price'], $ePass['settledDue'], $covered, round($covered - $ePass['paid'], 2));

			foreach($cPayment as $ePayment) {
				$ePayment['pass'] = $ePass;
			}

			self::fillCardDebits($ePass, $cPayment, $cLink[$ePass['sale']['id']] ?? new \payment\Link(), $covered);

			foreach($cPayment as $ePayment) {

				if($ePayment->isCardToConfirm()) {

					if($ePass['ePaymentToConfirm']->empty()) {
						$ePass['ePaymentToConfirm'] = $ePayment;
					}

				} else if($ePayment['paid']) {
					continue;
				} else if($ePayment->isOwed()) {

					$ePass['owed'] = round($ePass['owed'] + $ePayment['missing'], 2);

					if($ePayment['dueAt'] < $today) {
						$ePass['owedLate'] = round($ePass['owedLate'] + $ePayment['missing'], 2);
						$ePass['paymentLate'] ??= $ePayment['dueAt'];
						$ePass['cPaymentLate'][] = $ePayment;
					} else {
						$ePass['paymentDue'] ??= $ePayment['dueAt'];
					}

				} else {

					$ePass['paymentNext'] ??= $ePayment['dueAt'];

					if($ePayment['dueAt'] <= $horizon) {
						$ePass['cPaymentNext'][] = $ePayment;
					}

				}

			}

		}

	}

	/**
	 * Ce que la relance de chaque finale réclame à la place de ses échéances (`Payment::acceptRemind()`), lu comme sur la
	 * console (`fillLate()`), indexé par facture :
	 * - `amount`, la part en retard à ce jour, 0 quand rien n'est en retard, les autres valeurs ne disant alors rien ;
	 * - `dueAt` et `lastDueAt`, le jour de la plus ancienne échéance en retard et celui de la plus récente ;
	 * - `count`, le nombre d'échéances en retard ;
	 * - `position`, le rang de l'échéance en retard, sur `payments` échéances, NULL en une fois et quand la somme réclamée
	 *   n'est pas la sienne : plusieurs sont en retard, ou tout le reste dû la dépasse ;
	 * - `remindedAt`, le jour de la dernière relance envoyée pour l'une d'elles avant la facture, NULL sans relance.
	 *
	 * Sans échéance à venir ni débit à confirmer, la part en retard est tout le reste dû (`Pass::getSettledRemaining()`), que
	 * les échéances ne disent pas toujours : à la demande et sans livraison faite, l'abonnement n'en a pas encore, et un
	 * remboursement noté sur un avoir n'en rouvre aucune (`getTruncationTarget()`). Quand aucune n'est en retard, la date
	 * d'échéance de la facture en tient lieu.
	 *
	 * Les factures sont d'une seule structure, comme la console. Un nombre constant de requêtes, aucune sans facture.
	 *
	 * @return array<int, array{amount: float, dueAt: string, lastDueAt: string, count: int, position: ?int, payments: int, remindedAt: ?string}>
	 */
	public static function getLateByInvoices(\Collection $cInvoice): array {

		if($cInvoice->empty()) {
			return [];
		}

		$cPass = Pass::model()
			->select([
				'id', 'structure', 'status', 'price', 'deliveries', 'payments', 'cardExternalId', 'cardConsentAt', 'cardStoppedAt',
				'offer' => ['paymentMode'],
				'sale' => ['priceIncludingVat', 'paymentStatus', 'invoice' => ['paymentStatus', 'dueDate']]
			])
			->whereSale('IN', new \selling\SaleModel()
				->select('id')
				->whereInvoice('IN', $cInvoice)
				->getSql())
			->getCollection();

		self::fillLate(new \Collection([$cPass]));

		$late = [];

		foreach($cPass as $ePass) {

			$eInvoice = $ePass['sale']['invoice'];
			$cPaymentLate = $ePass['cPaymentLate'];
			$hasLate = $cPaymentLate->notEmpty();

			$isAllDue = (
				$ePass->isNeverPaid() === FALSE and
				$ePass['paymentDue'] === NULL and
				$ePass['paymentNext'] === NULL and
				$ePass['ePaymentToConfirm']->empty() and
				($hasLate or $eInvoice['dueDate'] < \Clock::date())
			);

			$amount = $isAllDue ? $ePass->getSettledRemaining() : $ePass['owedLate'];

			$late[$eInvoice['id']] = [
				'amount' => $amount,
				'dueAt' => $ePass['paymentLate'] ?? $eInvoice['dueDate'],
				'lastDueAt' => $hasLate ? $cPaymentLate->last()['dueAt'] : $eInvoice['dueDate'],
				'count' => $cPaymentLate->count(),
				'position' => ($cPaymentLate->count() === 1 and $ePass['payments'] > 1 and $amount === $ePass['owedLate']) ? $cPaymentLate->first()['position'] : NULL,
				'payments' => $ePass['payments'],
				'remindedAt' => max([NULL, ...$cPaymentLate->makeArray(fn(Payment $ePayment) => $ePayment['secondRemindedAt'] ?? $ePayment['remindedAt'])])
			];

		}

		return $late;

	}

	/**
	 * Parmi des abonnements soldés, ceux dont un débit de carte n'a pas d'issue connue (`Payment::isCardAwaited()`) : le
	 * remboursement d'un abonnement résilié le solde pendant que le débit attend.
	 */
	private static function getAwaited(\Collection $cPass): \Collection {

		if($cPass->empty()) {
			return $cPass;
		}

		$passIds = Payment::model()
			->select('pass')
			->wherePass('IN', $cPass)
			->whereCard('IN', [Payment::PROCESSING, Payment::UNKNOWN])
			->getColumn('pass')
			->getIds();

		// Les abonnements eux-mêmes, où `fillLate()` pose l'échéance à confirmer
		return $cPass->find(fn(Pass $ePass) => in_array($ePass['id'], $passIds, TRUE), clone: FALSE);

	}

	/**
	 * Parmi des ventes, celles dont l'abonnement a un débit de la carte sans issue connue (`Pass::isCardAwaited()`) : ni lien
	 * de paiement ni TPE n'y encaissent (`\selling\Sale::acceptPaymentOutsideDebit()`). Deux requêtes quel que soit leur
	 * nombre, aucune sans vente.
	 *
	 * @return list<int>
	 */
	public static function getSalesCardAwaited(array $sales): array {

		if($sales === []) {
			return [];
		}

		return Pass::model()
			->select([
				'id', 'sale',
				'cPayment' => Payment::model()
					->select(['id', 'card'])
					->delegateCollection('pass')
			])
			->whereSale('IN', $sales)
			->getCollection()
			->find(fn(Pass $ePass) => $ePass->isCardAwaited())
			->getColumnCollection('sale')
			->getIds();

	}

	/**
	 * Le montant que proposent le panneau de règlement de la souscription, celui du lien de paiement et celui du TPE
	 * (`\payment\PaymentTransactionLib::getNextByElement()`) : ce qui manque pour couvrir la première échéance non réglée
	 * (`getNextPayment()`). NULL pour une vente qui n'est pas une souscription en plusieurs fois, ou dont toutes les
	 * échéances sont réglées.
	 */
	public static function getNext(\selling\Sale $eSale): ?float {

		$ePayment = self::getNextPayment($eSale);

		return $ePayment->empty() ? NULL : $ePayment['amountLeft'];

	}

	/**
	 * La première échéance non réglée d'une souscription en plusieurs fois, qui est aussi la plus en retard puisque les
	 * échéances se couvrent dans l'ordre, avec `amountLeft`, ce qui manque pour la couvrir : le panneau de règlement
	 * ouvert depuis la fiche la nomme et propose ce montant. Vide pour une vente qui n'est pas une souscription en
	 * plusieurs fois, ou dont toutes les échéances sont réglées : réglée en une fois, la souscription se règle pour tout ce
	 * qu'elle doit encore, et le panneau garde « Ne sera pas payée », qu'il retire à une échéance.
	 */
	public static function getNextPayment(\selling\Sale $eSale): Payment {

		$eSale->expects(['pass', 'duplicateOf']);

		if($eSale->isPassSubscription() === FALSE) {
			return new Payment();
		}

		$eSale->expects(['structure', 'priceIncludingVat']);

		$ePass = Pass::model()
			->select(['id', 'status', 'payments', 'offer' => ['paymentMode']])
			->whereId($eSale['pass'])
			->get();

		if($ePass->isPaidOnce()) {
			return new Payment();
		}

		$ePass->merge([
			'structure' => $eSale['structure'],
			'sale' => $eSale,
			'price' => $eSale['priceIncludingVat'],
		]);

		self::fill($ePass);

		$due = 0.0;

		foreach($ePass['cPayment'] as $ePayment) {

			$due = round($due + $ePayment['amount'], 2);

			if($ePayment['paid'] === FALSE) {

				$ePayment['amountLeft'] = round($due - $ePass['paymentPaid'], 2);

				return $ePayment;

			}

		}

		return new Payment();

	}

	/**
	 * Ce que la souscription doit encore, lu comme sur la fiche de son abonnement (`Pass::getSettledRemaining()`) : net de
	 * l'avoir des livraisons annulées et de ce qui en a été rendu, que sa facture ne porte pas.
	 */
	public static function getRemaining(\selling\Sale $eSale): float {

		$eSale->expects(['pass', 'invoice', 'priceIncludingVat']);

		$ePass = Pass::model()
			->select(['id', 'structure', 'status', 'offer' => ['paymentMode']])
			->whereId($eSale['pass'])
			->get();

		$ePass['sale'] = $eSale;

		self::fillSettledByPasses(new \Collection([$ePass]));

		return $ePass->getSettledRemaining();

	}

	/**
	 * Le réglé qui couvre chaque échéance d'une souscription en plusieurs fois, dans l'ordre : le panneau de règlement en
	 * tire le montant d'un règlement ajouté, celui qui mène le total renseigné à l'échéance suivante. Vide pour une vente
	 * qui n'est pas une souscription en plusieurs fois.
	 */
	public static function getSteps(\selling\Sale $eSale): array {

		$eSale->expects(['pass', 'duplicateOf']);

		if($eSale->isPassSubscription() === FALSE) {
			return [];
		}

		return self::getStepsByPass($eSale['pass']);

	}

	/**
	 * Les marches de réglé d'une souscription : le cumul des parts de ses livraisons sur une offre réglée par la cagnotte
	 * (`DeliveryLib::getCumulatedByPositions()`), que la cagnotte seule débite (`\selling\Sale::acceptManualPayment()`),
	 * et le cumul de ses échéances sinon. Les parts se cumulent dans l'ordre où `PassLib::debitWallet()` les débite, les
	 * livraisons faites puis celles à faire, chacune par position : chaque débit tombe sur une marche, une livraison
	 * annulée comprise. Réglée en une fois, la souscription n'a pas de marche : elle se règle pour son montant entier.
	 */
	private static function getStepsByPass(Pass $ePass): array {

		$ePassRead = Pass::model()
			->select(['id', 'price', 'deliveries', 'payments', 'offer' => ['paymentMode']])
			->whereId($ePass)
			->get();

		if($ePassRead->notEmpty() and $ePassRead->isPaidOnce()) {
			return [];
		}

		if($ePassRead->notEmpty() and $ePassRead['offer']->isWallet()) {

			$cDelivery = Delivery::model()
				->select(['position', 'status'])
				->wherePass($ePassRead)
				->whereStatus('IN', [Delivery::DONE, Delivery::PLANNED])
				->sort(['position' => SORT_ASC])
				->getCollection();

			$positions = array_merge(
				$cDelivery->find(fn(Delivery $eDelivery) => $eDelivery['status'] === Delivery::DONE)->getColumn('position'),
				$cDelivery->find(fn(Delivery $eDelivery) => $eDelivery['status'] === Delivery::PLANNED)->getColumn('position')
			);

			$steps = [];

			for($number = 1; $number <= count($positions); $number++) {
				$steps[] = DeliveryLib::getCumulatedByPositions($ePassRead, array_slice($positions, 0, $number));
			}

			return $steps;

		}

		$steps = [];
		$due = 0.0;

		foreach(Payment::model()
			->select(['amount'])
			->wherePass($ePass)
			->sort(['position' => SORT_ASC])
			->getColumn('amount') as $amount) {

			$due = round($due + $amount, 2);
			$steps[] = $due;

		}

		return $steps;

	}

	/**
	 * Si la souscription se lit après ses avoirs de livraisons (`PassLib::refund()`) : avec sa facture finale, ou dès son
	 * premier avoir, que la vente porte sans attendre de facture. Le client doit alors son prix moins eux. Avant, il ne
	 * doit que ce que ses factures d'acompte demandent.
	 */
	private static function isNetOfCreditNotes(\selling\Sale $eSale, bool $hasCreditNote): bool {

		$eSale->expects(['invoice']);

		return ($eSale['invoice']->notEmpty() or $hasCreditNote);

	}

	// Le prix de la souscription moins ses avoirs de livraisons (`getCreditNotes()`), ce qu'elle doit lue après eux (`getDue()`)
	public static function getPriceCredited(\selling\Sale $eSale, \Collection $cSaleCredit): float {

		$eSale->expects(['priceIncludingVat']);

		return round($eSale['priceIncludingVat'] + array_sum($cSaleCredit->getColumn('priceIncludingVat')), 2);

	}

	// Ce que le client a réglé au-delà de ce que dit sa fiche (`fillSettledByPasses()`), négatif du reste dû qu'elle montre
	// (`Pass::getSettledRemaining()`). Un avoir de plus rend ce qui en dépasse et baisse ce reste (`DeliveryLib::fillRefunds()`)
	public static function getAdvance(Pass $e): float {

		// La fiche pose son réglé et son dû sur l'abonnement : la copie garde à celui de l'appelant les siens
		$ePass = clone $e;

		self::fillSettledByPasses(new \Collection([$ePass]));

		return round($ePass['settledPaid'] - $ePass['settledDue'], 2);

	}

	/**
	 * Ce que doit le client d'un abonnement. Lu après ses avoirs (`isNetOfCreditNotes()`), la souscription moins ses avoirs
	 * de livraisons (`PassLib::refund()`) ; sinon, la somme de ses factures d'acompte, dont les avoirs d'acompte
	 * retranchent ce qui est rendu (`\selling\InvoiceLib::createDepositCreditNote()`).
	 */
	public static function getDue(Pass $e, \selling\Sale $eSale): float {

		$eSale->expects(['id', 'invoice', 'priceIncludingVat']);

		$credited = \selling\SaleLib::whereCreditNote(\selling\Sale::model(), 'm')
			->whereDuplicateOf($eSale)
			->wherePass($e)
			->getValue(new \Sql('SUM(m1.priceIncludingVat)', 'float'));

		if(self::isNetOfCreditNotes($eSale, $credited !== NULL)) {
			return round($eSale['priceIncludingVat'] + ($credited ?? 0.0), 2);
		}

		$due = \selling\Invoice::model()
			->whereDepositSale($eSale)
			->whereStatus('!=', \selling\Invoice::CANCELED)
			->getValue(new \Sql('SUM(priceIncludingVat)', 'float'));

		return round($due ?? 0.0, 2);

	}

	/**
	 * Ce que la fiche dit du réglé, rapporté au dû (`settledPaid`, `settledDue`), et si elle le lit après l'avoir
	 * (`credited`). Résilié, ou en cours avec l'avoir de livraisons annulées, c'est le réglé net des remboursements sur le
	 * dû après l'avoir, les montants de la tête (`getPaid()`, `getDue()`) : le réglé de la souscription sur son prix
	 * compterait l'acompte rendu, et un dû que la résiliation a réduit. Sinon, le réglé sur le prix : sans avoir de
	 * livraison, aucun remboursement n'est noté hors de la souscription, et ce réglé est aussi celui des échéances
	 * (`fill()`). En cours sans avoir ni finale, le dû ne compte que les acomptes.
	 *
	 * L'état de règlement de la fiche (`settledStatus`) est celui de l'abonnement quand il a un trop-perçu : la pièce
	 * qui porte les règlements n'en est qu'une part, et dirait « Payé partiellement » d'une vente dont l'acompte a été
	 * rendu. C'est aussi le sien quand ses avoirs couvrent la finale, ou la vente qui n'en a pas (`isFinalCovered()`) :
	 * la pièce garde son état en base, « Payé partiellement » ou « Non payé », et l'abonnement est payé (`finalCovered`).
	 * Sans rien de réglé, il n'y a pas de paiement à dire, et la fiche n'en dit aucun. Sinon, c'est celui de la pièce
	 * (`NULL`). La fiche lue après l'avoir (`credited`) chiffre le trop-perçu dans sa tête, net des avoirs, et la pièce ne
	 * le chiffre pas une seconde fois.
	 *
	 * `isSettled` dit si l'abonnement ne doit plus rien, d'après ce qu'il doit encore (`Pass::getSettledRemaining()`) et
	 * jamais d'après l'état de la vente : la finale émise reçoit les règlements sans que cet état soit récrit. La vente
	 * reste « Payée » quand un règlement est repris sur la finale, et « Payée partiellement » quand le solde est noté sur
	 * la finale, ou quand la résiliation a retiré l'échéance qui restait.
	 *
	 * `$cSaleCredit` porte les avoirs de livraisons déjà lus (`getCreditNotes()`) ; `NULL` les relit.
	 */
	public static function fillSettled(Pass $e, \selling\Sale $eSale, ?\Collection $cSaleCredit = NULL): void {

		$e->expects(['status', 'paid', 'due', 'overpaid']);

		$eSale->expects(['invoice', 'priceIncludingVat']);

		$hasCreditNote = ($cSaleCredit ?? self::getCreditNotes($eSale))->notEmpty();

		$e['finalCovered'] = self::isFinalCovered($eSale, $e['paid'], $e['due'], $hasCreditNote);

		if($e['overpaid'] > 0) {
			$e['settledStatus'] = \selling\Sale::OVERPAID;
		} else if(
			$e['finalCovered'] and
			$e['paid'] > 0.0
		) {
			$e['settledStatus'] = \selling\Sale::PAID;
		} else {
			$e['settledStatus'] = NULL;
		}

		$e['credited'] = (
			$e['status'] === Pass::CANCELED or
			(
				self::isNetOfCreditNotes($eSale, $hasCreditNote) and
				$e['due'] < $eSale['priceIncludingVat']
			)
		);

		$e['settledPaid'] = $e['paid'];
		$e['settledDue'] = $e['credited'] ? $e['due'] : $eSale['priceIncludingVat'];
		$e['isSettled'] = ($e->getSettledRemaining() === 0.0);

	}

	/**
	 * Ce que dit la fiche du règlement (`fillSettled()`), posé sur chaque abonnement d'une liste : la console, la feuille
	 * de distribution, son export, la vente de livraison et la liste des ventes. Quatre requêtes quel que soit le nombre
	 * d'abonnements, aucune sur une liste vide. Un même abonnement peut y venir plusieurs fois, une par livraison : chacun
	 * reçoit les mêmes valeurs.
	 */
	public static function fillSettledByPasses(\Collection $cPass): void {

		$cPass->expects(['structure', 'status', 'sale' => ['invoice', 'priceIncludingVat']]);

		if($cPass->empty()) {
			return;
		}

		$cSale = new \Collection();

		foreach($cPass as $ePass) {
			$cSale[$ePass['sale']['id']] = $ePass['sale'];
		}

		$ccSaleCredit = self::getCreditNotesBySales($cSale);
		$settled = self::getSettledBySales($cSale, $ccSaleCredit, $cPass->getColumnCollection('structure'));

		foreach($cPass as $ePass) {

			['paid' => $paid, 'due' => $due] = $settled[$ePass['sale']['id']];

			$cSaleCredit = $ccSaleCredit[$ePass['sale']['id']];

			$ePass['paid'] = $paid;
			$ePass['due'] = $due;
			$ePass['overpaid'] = self::getOverpaidFrom($ePass, $ePass['sale'], $cSaleCredit, $paid, $due);

			self::fillSettled($ePass, $ePass['sale'], $cSaleCredit);

		}

	}

	/**
	 * Ce que doivent encore les livraisons faites d'un abonnement réglé par la cagnotte (`walletDue`), comme sur sa fiche :
	 * leurs parts moins le réglé (`fillSettledByPasses()`), 0 pour un abonnement réglé autrement. La vente de souscription
	 * ne dit pas cet état, elle n'est payée qu'à la dernière livraison débitée. Chacun reçoit aussi `nextPosition`, la
	 * position de sa prochaine livraison à faire, dont `Pass::getWalletMissing()` lit la part, NULL s'il n'en reste aucune
	 * ou s'il est réglé autrement. Une requête pour toute la liste, aucune sans abonnement réglé par la cagnotte.
	 */
	public static function fillWalletDueByPasses(\Collection $cPass): void {

		$cPass->expects(['price', 'deliveries', 'paid', 'offer' => ['paymentMode']]);

		$cPassWallet = $cPass->find(fn(Pass $ePass) => $ePass['offer']->isWallet());

		$positionsDone = [];
		$positionsPlanned = [];

		if($cPassWallet->notEmpty()) {

			$cDelivery = Delivery::model()
				->select(['pass', 'position', 'status'])
				->wherePass('IN', $cPassWallet)
				->whereStatus('!=', Delivery::CANCELED)
				->getCollection();

			foreach($cDelivery as $eDelivery) {

				$passId = $eDelivery['pass']['id'];

				if($eDelivery['status'] === Delivery::DONE) {
					$positionsDone[$passId][] = $eDelivery['position'];
				} else {
					$positionsPlanned[$passId][] = $eDelivery['position'];
				}

			}

		}

		foreach($cPass as $ePass) {

			$ePass['walletDue'] = $ePass['offer']->isWallet() ?
				max(0.0, round(DeliveryLib::getCumulatedByPositions($ePass, $positionsDone[$ePass['id']] ?? []) - $ePass['paid'], 2)) :
				0.0;

			$ePass['nextPosition'] = isset($positionsPlanned[$ePass['id']]) ? min($positionsPlanned[$ePass['id']]) : NULL;

		}

	}

	/**
	 * Ce que le client a réglé au-delà de ce qu'il doit, à lui rendre : après une résiliation, ou une livraison annulée
	 * sur un abonnement qui court. Sans facture finale ni avoir, ce qu'il doit est ce que ses acomptes ont facturé.
	 *
	 * Un abonnement qui court n'a de trop-perçu que lu après ses avoirs (`isNetOfCreditNotes()`) : avant, le réglé dépasse
	 * ce que ses acomptes portent, sans rien à rendre.
	 *
	 * `$cSaleCredit` porte les avoirs de livraisons déjà lus (`getCreditNotes()`), transmis à `getPaid()`.
	 */
	public static function getOverpaid(Pass $e, \selling\Sale $eSale, ?\Collection $cSaleCredit = NULL): float {

		$eSale->expects(['invoice']);

		$cSaleCredit ??= self::getCreditNotes($eSale);

		if(self::hasOverpaid($e, $eSale, $cSaleCredit) === FALSE) {
			return 0.0;
		}

		return max(0.0, round(self::getPaid($eSale, $cSaleCredit) - self::getDue($e, $eSale), 2));

	}

	/**
	 * Si les avoirs de livraisons couvrent la finale de la souscription : ils ont ramené le dû sous le prix, et le réglé
	 * net des remboursements (`getPaid()`) atteint ce dû (`getDue()`). La finale garde son état de règlement en base,
	 * qui dit l'argent reçu sur elle : la facture électronique, les filtres du rapprochement bancaire et le recalcul des
	 * règlements (`\payment\PaymentTransactionLib::recalculate()`) le lisent, et une compensation par les avoirs y
	 * serait fausse. Rien n'y reste pourtant à encaisser. Sans avoir, la finale est une facture comme une autre et son
	 * état dit ce qu'elle attend. La vente qui a un avoir (`$hasCreditNote`) et pas encore de finale se lit de même.
	 */
	public static function isFinalCovered(\selling\Sale $eSale, float $paid, float $due, bool $hasCreditNote = FALSE): bool {

		$eSale->expects(['invoice', 'priceIncludingVat']);

		return (
			self::isNetOfCreditNotes($eSale, $hasCreditNote) and
			$due < $eSale['priceIncludingVat'] and
			$paid >= $due
		);

	}

	/**
	 * Les finales que leurs avoirs couvrent (`isFinalCovered()`) parmi des factures, quelles qu'elles soient, indexées
	 * par leur identifiant. Une facture qui porte une autre vente que la souscription n'est jamais couverte : elle
	 * attend aussi le règlement de cette vente, comme pour `\selling\InvoiceLib::getSettled()`. Une facture hors
	 * abonnement ne coûte que la première requête. `applyFinalsNotCovered()` en est le pendant dans une requête.
	 */
	public static function getFinalsCovered(\Collection $cInvoice): \Collection {

		if($cInvoice->empty()) {
			return new \Collection();
		}

		$cSale = \selling\Sale::model()
			->select(['id', 'structure', 'pass', 'invoice', 'priceIncludingVat', 'duplicateOf'])
			->whereInvoice('IN', $cInvoice)
			->getCollection();

		$sales = [];

		foreach($cSale as $eSale) {
			$sales[$eSale['invoice']['id']] = ($sales[$eSale['invoice']['id']] ?? 0) + 1;
		}

		$cInvoiceCovered = new \Collection();

		foreach($cSale as $eSale) {

			if(
				$sales[$eSale['invoice']['id']] === 1 and
				$eSale['pass']->notEmpty() and
				$eSale['duplicateOf']->empty() and
				self::isFinalCovered($eSale, self::getPaid($eSale), self::getDue($eSale['pass'], $eSale))
			) {
				$cInvoiceCovered[$eSale['invoice']['id']] = $eSale['invoice'];
			}

		}

		return $cInvoiceCovered;

	}

	/**
	 * Écarte d'une requête sur les factures la finale que ses avoirs couvrent (`getFinalsCovered()`) : la relance, les
	 * tuiles, la recherche et la notification d'échéance n'ont rien à y encaisser, quel que soit l'état que ses
	 * règlements lui laissent en base.
	 *
	 * Se pose sur une requête de tête, dont `$alias` nomme la table des factures (`m` pour `m1`) : ses propres
	 * sous-requêtes prennent les préfixes `s`, `t` et `u`, qu'une requête citée par une autre occupe déjà.
	 */
	public static function applyFinalsNotCovered(\selling\InvoiceModel $mInvoice, string $alias): void {
		$mInvoice->where('NOT '.self::getFinalCoveredSql(self::getFinalId($alias), 'covered'));
	}

	/**
	 * Ne retient d'une requête sur les factures que la finale que ses avoirs soldent (`getFinalsSettled()`) : couverte,
	 * le réglé net égal au dû, sans trop-perçu à rendre. Même alias et même place que `applyFinalsNotCovered()`.
	 */
	public static function applyFinalsSettled(\selling\InvoiceModel $mInvoice, string $alias): void {
		$mInvoice->where(self::getFinalCoveredSql(self::getFinalId($alias), 'settled'));
	}

	/**
	 * Ne retient d'une requête sur les factures que la finale à trop-perçu (`getFinalsSettled()`) : couverte, le réglé
	 * net au-delà du dû. Même alias et même place que `applyFinalsNotCovered()`. Une finale qui ne sera pas payée n'est
	 * pas à trop-perçu, et la requête l'écarte elle-même par l'état de la facture.
	 */
	public static function applyFinalsOverpaid(\selling\InvoiceModel $mInvoice, string $alias): void {
		$mInvoice->where(self::getFinalCoveredSql(self::getFinalId($alias), 'overpaid'));
	}

	/** Écarte d'une requête sur les factures la finale à trop-perçu, le pendant de `applyFinalsOverpaid()`. */
	public static function applyFinalsNotOverpaid(\selling\InvoiceModel $mInvoice, string $alias): void {
		$mInvoice->where('NOT '.self::getFinalCoveredSql(self::getFinalId($alias), 'overpaid'));
	}

	/**
	 * Écarte d'une requête sur les ventes la souscription que ses avoirs couvrent (`getCoverageBySales()`), facturée ou pas
	 * encore : la liste des ventes la dit Soldée ou Trop-perçu (`\selling\SaleLib::fillPaymentStatusShown()`), et aucune
	 * valeur de recherche qui attend un règlement ne la retient. Se pose sur la requête de tête, sur la vente `m1`.
	 *
	 * La finale couverte ne porte que sa souscription : sur une requête de ventes, c'est la vente `m1` elle-même. Une
	 * vente sans abonnement n'en est donc jamais une, et le dire d'abord épargne la règle à chacune des autres ventes.
	 */
	public static function applySubscriptionsNotCovered(\selling\SaleModel $mSale, \structure\Structure $eStructure): void {

		$covered = self::getFinalCoveredSql(self::getSubscriptionInvoice($eStructure), 'covered');

		$mSale->or(
			fn() => $this->wherePass(NULL),
			fn() => $this->where('NOT '.$covered)
		);

	}

	/**
	 * Ne retient d'une requête sur les ventes que la souscription à trop-perçu (`applyFinalsOverpaid()`). Même place que
	 * `applySubscriptionsNotCovered()`.
	 */
	public static function applySubscriptionsOverpaid(\selling\SaleModel $mSale, \structure\Structure $eStructure): void {

		$mSale
			->wherePass('!=', NULL)
			->where(self::getFinalCoveredSql(self::getSubscriptionInvoice($eStructure), 'overpaid'));

	}

	/**
	 * Ne retient d'une requête sur les ventes que la souscription soldée (`applyFinalsSettled()`). Même place que
	 * `applySubscriptionsNotCovered()`.
	 */
	public static function applySubscriptionsSettled(\selling\SaleModel $mSale, \structure\Structure $eStructure): void {

		$mSale
			->wherePass('!=', NULL)
			->where(self::getFinalCoveredSql(self::getSubscriptionInvoice($eStructure), 'settled'));

	}

	/**
	 * Écarte d'une requête sur les ventes payées en base la souscription que la liste des ventes ne dit pas Payé, même
	 * place : à trop-perçu, ou, sans facture, soldée par ses avoirs, qui ne changent pas l'état de ses règlements, et
	 * annulée, qui ne doit plus rien de ce qu'elle a reçu.
	 */
	public static function applySubscriptionsNotOverpaid(\selling\SaleModel $mSale, \structure\Structure $eStructure): void {

		$invoice = self::getSubscriptionInvoice($eStructure);
		$overpaid = self::getFinalCoveredSql($invoice, 'overpaid');

		if($invoice !== NULL) {

			$mSale->or(
				fn() => $this->wherePass(NULL),
				fn() => $this->where('NOT '.$overpaid)
			);

			return;

		}

		$covered = self::getFinalCoveredSql($invoice, 'covered');

		$mSale->or(
			fn() => $this->wherePass(NULL),
			fn() => $this
				->whereInvoice('!=', NULL)
				->where('NOT '.$overpaid),
			fn() => $this
				->whereInvoice(NULL)
				->wherePreparationStatus('!=', \selling\Sale::CANCELED)
				->where('NOT '.$covered)
		);

	}

	// La vente elle-même (NULL), que ses avoirs peuvent couvrir avant sa facture. Une structure sans la fonctionnalité
	// Abonnements ne cherche une souscription que par sa facture (décidé le 2026-12-26)
	private static function getSubscriptionInvoice(\structure\Structure $eStructure): ?string {
		return PassSetting::isActive($eStructure) ? NULL : 'm1.invoice';
	}

	// La facture de la requête de tête que `$alias` nomme
	private static function getFinalId(string $alias): string {

		return match($alias) {
			'm' => 'm1.id'
		};

	}

	/**
	 * `isFinalCovered()` écrit en SQL, sur la facture `$invoiceId` de la requête de tête, elle-même (`m1.id`) ou celle
	 * d'une vente (`m1.invoice`) : elle ne porte qu'une vente, une souscription d'abonnement dont les avoirs de
	 * livraisons ramènent le dû sous le prix, et que le réglé net des remboursements notés sur ses avoirs atteint
	 * (`covered`), égale (`settled`) ou dépasse (`overpaid`). Sans `$invoiceId`, la souscription est la vente `m1` de la
	 * requête de tête, facturée ou pas encore. Chaque somme suit sa lecture en PHP, pour que les deux
	 * écritures de la règle rendent la même chose :
	 * - les avoirs du dû sont ceux du même abonnement, comme `getDue()` (`wherePass()`) ;
	 * - le réglé de la souscription est borné par sa structure, comme `getPaid()` ;
	 * - les remboursements sont ceux des avoirs de tout abonnement, chacun borné par la structure de l'avoir et compté
	 *   jusqu'au montant de l'avoir, comme `getCreditNotes()` et `getRefundedOnCreditNotes()`.
	 * Les montants sont des décimaux, et les sommes en base restent exactes sans arrondi.
	 */
	private static function getFinalCoveredSql(?string $invoiceId, string $rule): \Sql {

		// L'opérateur se choisit parmi des littéraux : une chaine reçue ne compose jamais ce SQL
		$comparison = match($rule) {
			'covered' => '>=',
			'settled' => '=',
			'overpaid' => '>'
		};

		$paid = new \payment\PaymentModel()
			->select(['paid' => new \Sql('COALESCE(SUM(t1.amountIncludingVat), 0)')])
			->whereSale(new \Sql('s1.id'))
			->whereStructure(new \Sql('s1.structure'))
			->whereStatus(\payment\Payment::PAID)
			->getSql('t');

		return self::getFinalCreditedModel($invoiceId)
			->where($paid.' - '.self::getRefundedSql().' '.$comparison.' s1.priceIncludingVat + '.self::getCreditedSql())
			->existsSql('s');

	}

	// La souscription `s1` que porte seule la facture `$invoiceId` de la requête de tête, ou, sans elle, la vente `m1` si sa
	// facture n'en porte pas d'autre, et dont les avoirs de livraisons ramènent le dû sous le prix
	private static function getFinalCreditedModel(?string $invoiceId): \selling\SaleModel {

		// La colonne se choisit parmi des littéraux : une chaine reçue ne compose jamais ce SQL
		$invoice = match($invoiceId) {
			'm1.id', 'm1.invoice' => new \Sql($invoiceId),
			NULL => new \Sql('s1.invoice')
		};

		$other = new \selling\SaleModel()
			->whereInvoice($invoice)
			->whereId('!=', new \Sql('s1.id'))
			->existsSql('t');

		$mSale = new \selling\SaleModel();

		if($invoiceId === NULL) {
			$mSale->whereId(new \Sql('m1.id'));
		} else {
			$mSale->whereInvoice($invoice);
		}

		return $mSale
			->wherePass('!=', NULL)
			->whereDuplicateOf(NULL)
			->where('NOT '.$other)
			->where(self::getCreditedSql().' < 0');

	}

	// Ce que les avoirs de livraisons retirent du prix de la souscription `s1`, en négatif
	private static function getCreditedSql(): \Sql {

		return \selling\SaleLib::whereCreditNote(new \selling\SaleModel(), 't')
			->select(['credited' => new \Sql('COALESCE(SUM(t1.priceIncludingVat), 0)')])
			->whereDuplicateOf(new \Sql('s1.id'))
			->wherePass(new \Sql('s1.pass'))
			->getSql('t');

	}

	// Ce que ses avoirs de livraisons ont rendu au client, en positif
	private static function getRefundedSql(): \Sql {

		$paid = new \payment\PaymentModel()
			->select(['paid' => new \Sql('COALESCE(SUM(u1.amountIncludingVat), 0)')])
			->whereSale(new \Sql('t1.id'))
			->whereStructure(new \Sql('t1.structure'))
			->whereStatus(\payment\Payment::PAID)
			->getSql('u');

		return \selling\SaleLib::whereCreditNote(new \selling\SaleModel(), 't')
			->select(['refunded' => new \Sql('COALESCE(SUM(LEAST(GREATEST(0, -'.$paid.'), -t1.priceIncludingVat)), 0)')])
			->whereDuplicateOf(new \Sql('s1.id'))
			->wherePass('!=', NULL)
			->getSql('t');

	}

	/**
	 * Parmi des souscriptions facturées, celles dont la finale est soldée (`settled`) : ses avoirs de livraisons la
	 * couvrent (`isFinalCovered()`) et déduisent ce que les règlements n'en ont pas payé. Indexé par souscription : le
	 * réglé net des remboursements (`paid`), ce que les avoirs déduisent du prix de la finale (`deducted`), le nombre
	 * de ceux qui n'ont pas été rendus au client (`count`, comme dans `owed`), les numéros des factures de tous
	 * (`creditNotes`) et le jour où elle l'est devenue (`settledAt`), le plus tardif du dernier règlement de la finale et
	 * des factures des avoirs. Tant que l'une de ces factures attend sa génération, ni les numéros ni le jour ne se
	 * disent. Une finale réglée en entier par ses règlements n'y est pas : aucun avoir n'y déduit rien. Une finale qui
	 * n'attend plus de règlement en base, Payé ou Ne sera pas payée, non plus.
	 *
	 * Une finale couverte dont le réglé dépasse le dû attend que le surplus soit rendu : elle est à trop-perçu
	 * (`overpaid`), chiffré comme sur la fiche de l'abonnement (`getOverpaid()`), sauf quand elle ne sera pas payée. Ce que
	 * ses avoirs déduisent (`deducted`), leur nombre et leurs numéros s'y lisent comme dans `owed`, ci-dessous : le prix,
	 * moins ce que le client a payé, moins ce déduit, rend le trop-perçu.
	 *
	 * Une finale qui attend encore un règlement en base et que rien ne couvre doit un reste (`owed`) : ce qui manque au dû
	 * (`remaining`), comme sur la fiche de l'abonnement (`Pass::getSettledRemaining()`), ce que ses avoirs déduisent de son
	 * prix (`deducted`), sans ce qu'ils ont déjà rendu au client, et le nombre de ceux qui en déduisent encore (`count`) :
	 * un avoir rendu en entier n'y est plus. Les numéros sont ceux de tous ses avoirs, dits ou tus comme dans `settled`.
	 * Celle qui ne sera pas payée en garde un : son panneau de règlement revient sur ce choix.
	 *
	 * `covered` nomme les souscriptions dont la finale est couverte, quel que soit son état : celles de `settled` et de
	 * `overpaid`, et celle qui ne sera pas payée. Ce sont les finales de `getFinalsCovered()`, lues ici pour une liste
	 * entière.
	 *
	 * L'avoir rectifie la facture, il ne la paie pas (CGI, art. 289, I, 5 ; repris au 1er janvier 2027 par
	 * CIBS, art. L216-25) : la finale garde en base l'état de ses règlements, et cette lecture ne sert que ce qu'un écran
	 * en dit. Quatre requêtes quel que soit le nombre de souscriptions, aucune sans vente facturée.
	 *
	 * @return array{covered: list<int>, settled: array<int, array{paid: float, deducted: float, count: int, creditNotes: list<string>, settledAt: ?string}>, overpaid: array<int, array{overpaid: float, deducted: float, count: int, creditNotes: list<string>}>, owed: array<int, array{remaining: float, deducted: float, count: int, creditNotes: list<string>}>}
	 */
	public static function getFinalsSettled(\Collection $cSale): array {

		$cSale->expects(['invoice']);

		return self::getCoverageBySales($cSale->find(fn(\selling\Sale $eSale) => $eSale['invoice']->notEmpty()));

	}

	/**
	 * Ce que les avoirs de livraisons font de chaque souscription d'une liste, facturée ou pas encore, dans les réponses de
	 * `getFinalsSettled()` : couverte, soldée, à trop-perçu, ou ce qu'elle doit encore. Sans facture, la souscription porte
	 * ses règlements, et rien ne la couvre, ne la solde ni ne lui laisse un reste tant qu'aucun avoir ne la corrige. Quatre
	 * requêtes quel que soit le nombre de souscriptions, aucune sans souscription.
	 *
	 * @return array{covered: list<int>, settled: array<int, array>, overpaid: array<int, array>, owed: array<int, array>}
	 */
	public static function getCoverageBySales(\Collection $cSale): array {

		$cSale->expects(['id', 'structure', 'invoice', 'priceIncludingVat']);

		$ccSaleCredit = self::getCreditNotesBySales($cSale);

		$cSaleNet = $cSale->find(fn(\selling\Sale $eSale) => self::isNetOfCreditNotes($eSale, $ccSaleCredit[$eSale['id']]->notEmpty()));

		if($cSaleNet->empty()) {
			return ['covered' => [], 'settled' => [], 'overpaid' => [], 'owed' => []];
		}

		$paidDue = self::getSettledBySales($cSaleNet, $ccSaleCredit, $cSaleNet->getColumnCollection('structure'));

		return self::getFinalsSettledFrom($cSaleNet, $ccSaleCredit, $paidDue);

	}

	/**
	 * `getCoverageBySales()` pour l'abonnement d'une seule vente, sa souscription ou l'avoir d'une de ses livraisons.
	 *
	 * @return array{covered: list<int>, settled: array<int, array>, overpaid: array<int, array>, owed: array<int, array>}
	 */
	public static function getCoverageBySale(\selling\Sale $eSale): array {
		return self::getCoverageBySales(self::getSubscriptionsBySales(new \Collection([$eSale])));
	}

	/**
	 * Ce que les gestes groupés lisent de chaque vente d'un lot, sous les noms que la liste des factures pose sur les siennes
	 * (`\selling\InvoiceLib::fillPaymentStatusShown()`) : `finalCovered`, une vente qui n'attend plus de règlement, la
	 * souscription que ses avoirs couvrent ou l'avoir qui n'a rien à rendre au client, `owedShown`, ce que doit encore la
	 * souscription qu'un avoir corrige, et `refundLeftShown`, ce qui reste à rendre sur l'avoir (`getCreditNotesParts()`) :
	 * ce que « Payé » note (`\payment\PaymentTransactionLib::getRemainingByElement()`). Un nombre constant de requêtes,
	 * aucune sans vente d'abonnement.
	 */
	public static function fillCoverageBySales(\Collection $cSale): void {

		$cSaleSubscription = $cSale->find(fn(\selling\Sale $eSale) => $eSale->isPassSubscription());
		$cSaleCredit = $cSale->find(fn(\selling\Sale $eSale) => $eSale->isPassCreditNote());

		['covered' => $covered, 'owed' => $owed] = self::getCoverageBySales(self::getSubscriptionsBySales($cSaleSubscription));

		$parts = self::getCreditNotesParts($cSaleCredit);

		foreach($cSale as $eSale) {

			if($eSale->isPassCreditNote()) {

				$refund = $parts[$eSale['id']]['refund'] ?? 0.0;

				$eSale['finalCovered'] = ($refund === 0.0);
				$eSale['owedShown'] = NULL;
				$eSale['refundLeftShown'] = $refund;

			} else {

				$eSale['finalCovered'] = in_array($eSale['id'], $covered, TRUE);
				$eSale['owedShown'] = $owed[$eSale['id']] ?? NULL;
				$eSale['refundLeftShown'] = NULL;

			}

		}

	}

	// Les souscriptions de ventes d'abonnement, la vente elle-même ou celle que l'avoir corrige, telles que
	// `getCoverageBySales()` les lit
	private static function getSubscriptionsBySales(\Collection $cSale): \Collection {

		$cSale->expects(['duplicateOf']);

		if($cSale->empty()) {
			return new \Collection();
		}

		return \selling\Sale::model()
			->select(['id', 'structure', 'invoice' => ['paymentStatus', 'paidAt'], 'priceIncludingVat', 'paymentStatus', 'paidAt'])
			->whereId('IN', array_unique($cSale->makeArray(fn(\selling\Sale $eSale) => $eSale['duplicateOf']->empty() ? $eSale['id'] : $eSale['duplicateOf']['id'])))
			->getCollection(index: 'id');

	}

	// La règle de `getFinalsSettled()` sur des avoirs, un réglé et un dû déjà lus, par souscription : celle qui a sa finale,
	// ou celle qu'un avoir corrige avant elle et qui porte alors ses règlements (`getCoverageBySales()`)
	private static function getFinalsSettledFrom(\Collection $cSaleNet, \Collection $ccSaleCredit, array $paidDue): array {

		$covered = [];
		$settled = [];
		$overpaid = [];
		$owed = [];
		$paidAt = [];

		foreach($cSaleNet as $eSale) {

			$isInvoiced = $eSale['invoice']->notEmpty();

			$eElement = $isInvoiced ? $eSale['invoice'] : $eSale;
			$eElement->expects(['paymentStatus', 'paidAt']);

			['paid' => $paid, 'due' => $due] = $paidDue[$eSale['id']];

			$isAwaiting = in_array($eElement['paymentStatus'], [NULL, \selling\Invoice::NOT_PAID, \selling\Invoice::PARTIAL_PAID, \selling\Invoice::FAILED], TRUE);

			// Ce que les avoirs déduisent du prix, sans ce qu'ils ont déjà rendu au client, et combien en déduisent encore
			$deduction = [
				'deducted' => round($eSale['priceIncludingVat'] - $due + self::getRefundedOnCreditNotes($ccSaleCredit[$eSale['id']]), 2),
				'count' => $ccSaleCredit[$eSale['id']]->find(fn(\selling\Sale $eSaleCredit) => $eSaleCredit['refunded'] < abs($eSaleCredit['priceIncludingVat']))->count(),
				'creditNotes' => []
			];

			if(self::isFinalCovered($eSale, $paid, $due, $ccSaleCredit[$eSale['id']]->notEmpty()) === FALSE) {

				$remaining = round($due - $paid, 2);

				if(
					($isAwaiting or $eElement['paymentStatus'] === \selling\Invoice::NEVER_PAID) and
					$remaining > 0.0
				) {
					$owed[$eSale['id']] = ['remaining' => $remaining] + $deduction;
				}

				continue;

			}

			$covered[] = $eSale['id'];

			if($eElement['paymentStatus'] === \selling\Invoice::NEVER_PAID) {
				continue;
			}

			// Un trop-perçu attend d'être rendu : la finale n'est pas soldée
			if(round($paid - $due, 2) > 0.0) {
				$overpaid[$eSale['id']] = ['overpaid' => round($paid - $due, 2)] + $deduction;
				continue;
			}

			$deducted = round($eSale['priceIncludingVat'] - $paid, 2);

			// Payée en base, la finale le dit elle-même, et une finale que ses règlements paient en entier n'a rien de déduit.
			// La souscription sans finale garde tout ce qu'elle a reçu quand le remboursement est noté sur l'avoir : Payée en
			// base, elle est pourtant soldée par ses avoirs, et un règlement de plus serait à rendre
			if(
				($isInvoiced and $isAwaiting === FALSE) or
				$deducted <= 0.0
			) {
				continue;
			}

			$settled[$eSale['id']] = ['paid' => $paid, 'deducted' => $deducted, 'count' => $deduction['count'], 'creditNotes' => [], 'settledAt' => NULL];
			$paidAt[$eSale['id']] = $eElement['paidAt'];

		}

		$saleIds = array_keys($settled + $overpaid + $owed);
		$cInvoiceCredit = new \Collection();

		foreach($saleIds as $saleId) {
			foreach($ccSaleCredit[$saleId] as $eSaleCredit) {
				if($eSaleCredit['invoice']->notEmpty()) {
					$cInvoiceCredit[$eSaleCredit['invoice']['id']] = $eSaleCredit['invoice'];
				}
			}
		}

		$cInvoiceCreditRead = $cInvoiceCredit->empty() ? new \Collection() : \selling\Invoice::model()
			->select(['id', 'number', 'date'])
			->whereId('IN', $cInvoiceCredit)
			->getCollection(index: 'id');

		foreach($saleIds as $saleId) {

			$creditNotes = [];
			$dates = [];

			foreach($ccSaleCredit[$saleId] as $eSaleCredit) {

				$eInvoiceCredit = $eSaleCredit['invoice']->notEmpty() ? ($cInvoiceCreditRead[$eSaleCredit['invoice']['id']] ?? new \selling\Invoice()) : new \selling\Invoice();

				$creditNotes[] = $eInvoiceCredit->empty() ? NULL : $eInvoiceCredit['number'];
				$dates[] = $eInvoiceCredit->empty() ? NULL : $eInvoiceCredit['date'];

			}

			// Un avoir sans numéro attend sa génération, ou sa facture n'est plus en base : la liste se nomme entière ou pas
			// du tout, et le jour qui solde la finale ne se dit pas tant que celui de l'avoir manque
			if(in_array(NULL, $creditNotes, TRUE)) {
				continue;
			}

			if(array_key_exists($saleId, $owed)) {
				$owed[$saleId]['creditNotes'] = $creditNotes;
				continue;
			}

			if(array_key_exists($saleId, $overpaid)) {
				$overpaid[$saleId]['creditNotes'] = $creditNotes;
				continue;
			}

			$settled[$saleId]['creditNotes'] = $creditNotes;
			$settled[$saleId]['settledAt'] = max(array_filter([$paidAt[$saleId], ...$dates], fn(?string $date) => $date !== NULL));

		}

		return ['covered' => $covered, 'settled' => $settled, 'overpaid' => $overpaid, 'owed' => $owed];

	}

	/**
	 * Ce que le client a réglé sur la souscription, remboursements déduits : ceux de la souscription et ceux notés sur
	 * ses avoirs de livraisons (`PassLib::refundOverpaid()`).
	 *
	 * `$cSaleCredit` porte ces avoirs quand l'appelant les a déjà lus (`getCreditNotes()`) ; `NULL` les relit, une
	 * collection vide voulant dire que la souscription n'en a aucun.
	 *
	 * Dans la transaction qui écrit, le réglé se lit sous verrou (`$forUpdate`), l'abonnement déjà tenu, pour rendre la
	 * dernière version validée. Les règlements se verrouillent alors par leur identifiant, lu dans la vue de la
	 * transaction, comme dans `\payment\PaymentTransactionLib::getState()` : par leur vente, l'intervalle de l'index
	 * arrêterait les ventes voisines, et un règlement noté depuis compterait ici sans compter dans ce que l'appelant a lu.
	 */
	public static function getPaid(\selling\Sale $eSale, ?\Collection $cSaleCredit = NULL, bool $forUpdate = FALSE): float {

		$eSale->expects(['structure']);

		// Comme dans `fill()` : la vente d'un abonnement n'a de règlements que de sa structure, rien ne doit en compter d'autres
		$getPayments = fn() => \payment\Payment::model()
			->whereStructure($eSale['structure'])
			->whereSale($eSale)
			->whereStatus(\payment\Payment::PAID);

		if($forUpdate) {

			$ids = $getPayments()->getColumn('id');

			$mPayment = $getPayments()
				->whereId('IN', $ids)
				->option('index-force', ['id'])
				->option('for-update');

		} else {
			$mPayment = $getPayments();
		}

		$paid = $mPayment->getValue(new \Sql('SUM(amountIncludingVat)', 'float'));

		return round(($paid ?? 0.0) + self::getRefundedOnCreditNotes($cSaleCredit ?? self::getCreditNotes($eSale)), 2);

	}

	/**
	 * Les règlements que `getPaid()` additionne, un par ligne et du plus ancien au plus récent, avec leur mode : ceux de la
	 * souscription, et les remboursements notés sur ses avoirs de livraisons (`getCreditNotes()`), en négatif. Un
	 * remboursement noté au-delà du montant de son avoir y est entier, quand le total ne le compte que jusqu'à ce montant
	 * (`getRefundedOnCreditNotes()`).
	 */
	public static function getReceived(\selling\Sale $eSale, \Collection $cSaleCredit): \Collection {

		$eSale->expects(['structure']);

		return \payment\Payment::model()
			->select(['id', 'amountIncludingVat', 'paidAt', 'method' => ['fqn', 'name']])
			->whereStructure($eSale['structure'])
			->whereSale('IN', new \Collection([$eSale['id'] => $eSale])->mergeCollection($cSaleCredit, reindex: FALSE))
			->whereStatus(\payment\Payment::PAID)
			->sort(['paidAt' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection(index: 'id');

	}

	/**
	 * Ce que le client a réglé (`settledReceived`) et ce qui lui est rendu (`settledRefunded`), d'après les règlements de la
	 * fiche (`getReceived()`). La rangée « Règlement » les dit à part quand le rendu passe le réglé. Le rendu est l'écart
	 * avec le net de `fillSettled()` : comme lui, il ne compte chaque remboursement que jusqu'au montant de son avoir.
	 */
	public static function fillReceived(Pass $e): void {

		$e->expects(['cPaymentReal', 'settledPaid']);

		$e['settledReceived'] = round($e['cPaymentReal']->sum(fn(\payment\Payment $ePayment) => max(0.0, $ePayment['amountIncludingVat'])), 2);
		$e['settledRefunded'] = round($e['settledReceived'] - $e['settledPaid'], 2);

	}

	/**
	 * Ce que le prestataire de la carte a déjà rendu au client, ou perdu en contestation, sur ce qui reste à lui rembourser
	 * (`lostToNote`) : à noter, et non à rendre une seconde fois. `lostToNoteDispute` dit si une contestation perdue y entre.
	 *
	 * Un remboursement noté se déduit dans tous les modes, qui ne disent pas toujours qui a rendu l'argent. La somme peut donc
	 * être trop basse, jamais trop haute, ce qui cacherait de l'argent encore dû au client.
	 *
	 * `lostOwed` dit si ce qui est rendu ou perdu attend encore un avoir, d'après les règlements déjà lus de la vente.
	 *
	 * `$refunded` porte ce qui est déjà noté (`fillReceived()`) ; `NULL` le lit, une fois une perte trouvée.
	 */
	public static function fillLostToNote(Pass $e, \selling\Sale $eSale, ?float $refunded = NULL): void {

		$e->expects(['overpaid']);

		$e['lostToNote'] = 0.0;
		$e['lostToNoteDispute'] = FALSE;
		$e['lostOwed'] = (array_sum(array_column(\payment\OnlineRefundLib::getOwedByElement($eSale), 'owed')) > 0.0);

		if($e['overpaid'] <= 0.0) {
			return;
		}

		$loss = \payment\OnlineRefundLib::getLostBySales(new \Collection([$eSale['id'] => $eSale]))[$eSale['id']] ?? NULL;

		if($loss === NULL) {
			return;
		}

		$refunded ??= self::getRefundedNoted($eSale);

		$e['lostToNote'] = round(min($e['overpaid'], max(0.0, $loss['lost'] - $refunded)), 2);
		$e['lostToNoteDispute'] = $loss['disputeLost'];

	}

	// `settledRefunded` de `fillReceived()`, sans la fiche qui porte les règlements
	private static function getRefundedNoted(\selling\Sale $eSale): float {

		$cSaleCredit = self::getCreditNotes($eSale);

		$ePass = new Pass([
			'cPaymentReal' => self::getReceived($eSale, $cSaleCredit),
			'settledPaid' => self::getPaid($eSale, $cSaleCredit),
		]);

		self::fillReceived($ePass);

		return $ePass['settledRefunded'];

	}

	// Les remboursements notés sur les avoirs de livraisons d'une souscription (`getCreditNotes()`), en négatif, chacun
	// compté jusqu'au montant de son avoir : au-delà, il ne rend rien que l'avoir fonde (`acceptCreditNoteAmount()`)
	public static function getRefundedOnCreditNotes(\Collection $cSaleCredit): float {

		$refunded = 0.0;

		foreach($cSaleCredit as $eSaleCredit) {
			$refunded += min($eSaleCredit['refunded'], abs($eSaleCredit['priceIncludingVat']));
		}

		return round(-$refunded, 2);

	}

	// Ce que les avoirs de livraisons d'une souscription ont rendu au client, en positif
	private static function getRefunded(\selling\Sale $eSale): float {
		return abs(self::getRefundedOnCreditNotes(self::getCreditNotes($eSale)));
	}

	/**
	 * Le réglé que l'avoir d'une livraison annulée accepte (`\selling\Sale::acceptPaidAmount()`), d'où que vienne le
	 * remboursement : il ne rend pas plus que son montant, et un réglé positif n'a pas de sens sur un avoir. Son panneau et
	 * l'API s'arrêtent à ce qui y reste à rendre (`acceptCreditNoteRefund()`).
	 */
	public static function acceptCreditNoteAmount(\selling\Sale $eSaleCredit, float $amount): bool {

		$eSaleCredit->expects(['priceIncludingVat']);

		$amount = round($amount, 2);
		$price = round($eSaleCredit['priceIncludingVat'], 2);

		return ($amount >= $price and $amount <= 0.0);

	}

	/**
	 * Le réglé que l'écran et l'API notent sur l'avoir d'une livraison : pas plus que ce qui y est déjà rendu et ce qui y
	 * reste à rendre (`getCreditNotesParts()`), le reste de l'avoir étant déduit de ce que doit l'abonnement. Un
	 * remboursement déjà noté se corrige donc à la baisse, même quand le trop-perçu a baissé depuis.
	 *
	 * La banque et le cahier de caisse gardent la seule borne du montant de l'avoir (`acceptCreditNoteAmount()`) : l'argent
	 * y est déjà sorti, et un refus laisserait le mouvement sans pièce. Ce qu'ils rendent de trop, le client le doit de
	 * nouveau, et la fiche le réclame. « Noter le remboursement » (`PassLib::refundOverpaid()`) note les parts elles-mêmes.
	 */
	public static function acceptCreditNoteRefund(\selling\Sale $eSaleCredit, float $amount): bool {

		$parts = self::getCreditNotesParts(new \Collection([$eSaleCredit]))[$eSaleCredit['id']] ?? ['refund' => 0.0, 'refunded' => 0.0];

		return (round(-$amount, 2) <= round($parts['refunded'] + $parts['refund'], 2));

	}

	/**
	 * Les avoirs de livraisons de la souscription (`PassLib::refund()`), du plus ancien au plus récent, chacun avec sa
	 * facture et `refundable`, ce qui n'y est pas encore rendu au client.
	 */
	public static function getCreditNotes(\selling\Sale $eSale): \Collection {

		return self::getCreditNotesBySales(new \Collection([$eSale['id'] => $eSale]))[$eSale['id']];

	}

	// Les avoirs de livraisons de chaque souscription (`getCreditNotes()`), indexés par souscription, en un nombre de
	// requêtes qui ne dépend pas du leur. Avec `$date`, ceux dont la facture est datée au plus tard de ce jour, comme la
	// clôture les lit (`\financialYear\ClosingAccrualLib`), ou après lui avec l'opérateur `>`, et ce qui y était rendu ce
	// jour-là
	private static function getCreditNotesBySales(\Collection $cSale, ?string $date = NULL, string $operator = '<='): \Collection {

		$ccSaleCredit = new \Collection()->setDepth(2);

		foreach($cSale as $eSale) {
			$ccSaleCredit[$eSale['id']] = new \Collection();
		}

		if($cSale->empty()) {
			return $ccSaleCredit;
		}

		$mSaleCredit = \selling\SaleLib::whereCreditNote(\selling\Sale::model(), 'm')
			->select(['id', 'structure', 'priceIncludingVat', 'invoice', 'duplicateOf'])
			->whereDuplicateOf('IN', $cSale)
			->wherePass('!=', NULL);

		if($date !== NULL) {
			$mSaleCredit->whereInvoice('IN', new \selling\InvoiceModel()
				->select('id')
				->whereStructure('IN', $cSale->getColumnCollection('structure'))
				->whereDate($operator, $date)
				->getSql());
		}

		$cSaleCredit = $mSaleCredit
			->sort(['id' => SORT_ASC])
			->getCollection(index: 'id');

		if($cSaleCredit->empty()) {
			return $ccSaleCredit;
		}

		$paidBySale = self::getPaidBySales($cSaleCredit, $cSaleCredit->getColumnCollection('structure'), $date);

		foreach($cSaleCredit as $eSaleCredit) {

			$paid = $paidBySale[$eSaleCredit['id']] ?? 0.0;
			// Un encaissement noté sur l'avoir n'en fait pas rendre plus que son montant : à une date, il peut y être sans le
			// remboursement noté avec lui
			$eSaleCredit['refundable'] = max(0.0, min(abs($eSaleCredit['priceIncludingVat']), round($paid - $eSaleCredit['priceIncludingVat'], 2)));
			$eSaleCredit['refunded'] = max(0.0, round(-$paid, 2));

			$ccSaleCredit[$eSaleCredit['duplicateOf']['id']][$eSaleCredit['id']] = $eSaleCredit;

		}

		return $ccSaleCredit;

	}

	/**
	 * Le réglé de chaque vente, indexé par son identifiant, une vente sans règlement payé n'y étant pas. Les règlements
	 * sont bornés par les structures des ventes, comme dans `fill()`.
	 *
	 * Avec `$date`, les règlements se lisent un à un, chacun compté à la date que lui donne l'import en comptabilité :
	 * celle de son mouvement bancaire, qui vit dans la base de la structure et qu'aucune somme en base ne peut donc lire.
	 *
	 * @return array<int, float>
	 */
	private static function getPaidBySales(\Collection $cSale, \Collection $cStructure, ?string $date): array {

		$mPayment = \payment\Payment::model()
			->whereStructure('IN', $cStructure)
			->whereSale('IN', $cSale)
			->whereStatus(\payment\Payment::PAID);

		if($date === NULL) {
			return $mPayment
				->select(['sale', 'paid' => new \Sql('SUM(amountIncludingVat)', 'float')])
				->group('sale')
				->getCollection()
				->getColumn('paid', 'sale');
		}

		$cPayment = $mPayment
			->select([
				'id', 'source', 'amountIncludingVat', 'paidAt',
				'sale' => ['deliveredAt'],
				'invoice' => ['date'],
				'invoicing' => ['date'],
				'cashflow' => ['date'],
			])
			->getCollection();

		$paid = [];

		foreach($cPayment as $ePayment) {

			if(\preaccounting\FecPaymentLib::getPaymentDate($ePayment) > $date) {
				continue;
			}

			$saleId = $ePayment['sale']['id'];
			$paid[$saleId] = round(($paid[$saleId] ?? 0.0) + $ePayment['amountIncludingVat'], 2);

		}

		return $paid;

	}

	/**
	 * Les avoirs de livraisons de la souscription (`getCreditNotes()`), chacun avec `refund`, la part du trop-perçu que
	 * « Noter le remboursement » (`PassLib::refundOverpaid()`) note sur lui.
	 */
	public static function getCreditNotesRefund(\selling\Sale $eSale, float $overpaid): \Collection {

		$cSaleCredit = self::getCreditNotes($eSale);

		self::fillRefund($cSaleCredit, $overpaid);

		return $cSaleCredit;

	}

	// Répartit le trop-perçu sur les avoirs d'une souscription (`refund`), du plus ancien au plus récent, chacun à
	// concurrence de ce qui n'y est pas encore rendu
	private static function fillRefund(\Collection $cSaleCredit, float $overpaid): void {

		$remaining = $overpaid;

		foreach($cSaleCredit as $eSaleCredit) {
			$eSaleCredit['refund'] = max(0.0, min($remaining, $eSaleCredit['refundable']));
			$remaining = round($remaining - $eSaleCredit['refund'], 2);
		}

	}

	/**
	 * Le trop-perçu de chaque souscription (`getOverpaid()`), indexé par son identifiant, en lectures groupées : le réglé
	 * (`getPaid()`) et le dû (`getDue()`) de chacune, sur ses avoirs de livraisons (`getCreditNotesBySales()`). Chaque
	 * vente porte `pass` avec son état et le mode de règlement de son offre. Avec `$date`, `$ccSaleCredit`
	 * est déjà lu à ce jour, et le réglé l'est aussi.
	 */
	private static function getOverpaidBySales(\Collection $cSale, \Collection $ccSaleCredit, ?string $date): array {

		$settled = self::getSettledBySales($cSale, $ccSaleCredit, $cSale->getColumnCollection('structure'), $date);
		$overpaid = [];

		// Les appelants passent des ventes indexées ou non par leur identifiant : la boucle part de la collection
		foreach($cSale as $eSale) {
			['paid' => $paid, 'due' => $due] = $settled[$eSale['id']];
			$overpaid[$eSale['id']] = self::getOverpaidFrom($eSale['pass'], $eSale, $ccSaleCredit[$eSale['id']], $paid, $due);
		}

		return $overpaid;

	}

	// La règle de `getOverpaid()` sur un réglé et un dû déjà lus
	private static function getOverpaidFrom(Pass $ePass, \selling\Sale $eSale, \Collection $cSaleCredit, float $paid, float $due): float {

		if(self::hasOverpaid($ePass, $eSale, $cSaleCredit) === FALSE) {
			return 0.0;
		}

		return max(0.0, round($paid - $due, 2));

	}

	/**
	 * Un trop-perçu se lit sur un abonnement résilié, ou qui court avec sa finale ou un avoir (`getOverpaid()`). Jamais
	 * réglé par la cagnotte : sa vente n'est réglée que des parts débitées aux livraisons faites, acquises, sans facture
	 * qui dirait un dû à leur opposer.
	 */
	private static function hasOverpaid(Pass $ePass, \selling\Sale $eSale, \Collection $cSaleCredit): bool {

		$ePass->expects(['status', 'offer' => ['paymentMode']]);

		return (
			$ePass['offer']->isWallet() === FALSE and
			($ePass['status'] === Pass::CANCELED or self::isNetOfCreditNotes($eSale, $cSaleCredit->notEmpty()))
		);

	}

	/**
	 * Le réglé (`getPaid()`) et le dû (`getDue()`) de chaque souscription, indexés par son identifiant, sur ses avoirs de
	 * livraisons déjà lus (`getCreditNotesBySales()`), en un nombre de requêtes qui ne dépend pas de celui des
	 * souscriptions. Les règlements sont bornés par les structures des abonnements, comme dans `fill()`, et par `$date`
	 * quand elle est donnée (`getPaidBySales()`).
	 *
	 * @return array<int, array{paid: float, due: float}>
	 */
	private static function getSettledBySales(\Collection $cSale, \Collection $ccSaleCredit, \Collection $cStructure, ?string $date = NULL): array {

		$paidBySale = self::getPaidBySales($cSale, $cStructure, $date);

		$isNet = fn(\selling\Sale $eSale) => self::isNetOfCreditNotes($eSale, $ccSaleCredit[$eSale['id']]->notEmpty());

		$cSaleDeposit = $cSale->find(fn(\selling\Sale $eSale) => $isNet($eSale) === FALSE);

		$cInvoiceDeposit = $cSaleDeposit->empty() ? new \Collection() : \selling\Invoice::model()
			->select(['depositSale', 'due' => new \Sql('SUM(priceIncludingVat)', 'float')])
			->whereDepositSale('IN', $cSaleDeposit)
			->whereStatus('!=', \selling\Invoice::CANCELED)
			->group('depositSale')
			->getCollection(index: 'depositSale');

		$settled = [];

		foreach($cSale as $eSale) {

			$cSaleCredit = $ccSaleCredit[$eSale['id']];

			$paid = round(($paidBySale[$eSale['id']] ?? 0.0) + self::getRefundedOnCreditNotes($cSaleCredit), 2);

			if($isNet($eSale)) {
				$due = self::getPriceCredited($eSale, $cSaleCredit);
			} else {
				$due = round($cInvoiceDeposit->offsetExists($eSale['id']) ? $cInvoiceDeposit[$eSale['id']]['due'] : 0.0, 2);
			}

			$settled[$eSale['id']] = ['paid' => $paid, 'due' => $due];

		}

		return $settled;

	}

	/**
	 * Ce que devient chaque avoir de livraisons d'un abonnement, en montants positifs toutes taxes comprises dont la somme
	 * est le total de l'avoir : `refund`, ce qui reste à rendre au client, `refunded`, ce qui lui est déjà rendu, et
	 * `deducted`, ce qui est déduit de ce que doit la souscription. Un avoir de 60,00 € peut ainsi laisser 6,66 € à rendre,
	 * rien de rendu et 53,34 € déduits.
	 *
	 * Le tableau couvre tout avoir de livraisons, d'une résiliation comme d'une livraison annulée (`PassLib::refund()`).
	 * Un avoir qui n'est pas celui d'un abonnement n'y est pas, ni un trop-perçu qu'aucun avoir ne fonde : il se rend sur
	 * la finale (`PassLib::refundOverpaid()`). Ce qui est rendu au-delà du montant d'un avoir n'est dans aucune part, ni un
	 * encaissement noté sur lui. Seuls les règlements payés comptent. L'état « Ne sera pas payée » d'un avoir n'est pas lu :
	 * il ne dit pas que le client a renoncé à la somme, et l'avoir garde donc ses parts.
	 *
	 * Avec `$date`, les parts sont celles de ce jour-là. Y sont les avoirs dont la facture est datée au plus tard de `$date`,
	 * et comptent les règlements de la souscription et de ses avoirs que l'import en comptabilité date au plus tard de
	 * `$date` (`\preaccounting\FecPaymentLib::getPaymentDate()`). Un règlement se lit à son état d'aujourd'hui : refusé
	 * depuis, il ne compte plus, même à une `$date` antérieure au refus. Ni `Pass.canceledAt` ni les factures d'acompte ne
	 * sont lus : un avoir de livraisons qui a sa facture suppose la finale, et le trop-perçu se lit sur elle, que
	 * l'abonnement coure ou non (`hasOverpaid()`). Un avoir sans facture n'est dans aucun de ces tableaux datés.
	 *
	 * Un remboursement peut précéder la facture de son avoir. Tant que `$date` est entre les deux, l'argent est sorti et
	 * l'avoir n'est pas dans le tableau : le remboursement s'impute sur les avoirs de la même souscription qui y sont, du
	 * plus ancien au plus récent, dans la limite de ce qui y reste à rendre, et cette part passe de `refund` à `refunded`.
	 * Ce qu'aucun d'eux ne peut recevoir n'est dans aucune part non plus.
	 *
	 * Le mouvement bancaire qui date un règlement vit dans la base de la structure : `$date` ne se donne que pour des avoirs
	 * d'une seule structure, celle dont la base est ouverte, et la méthode lève sinon. Les avoirs hors abonnement sont
	 * écartés avant cette vérification : seuls, ils rendent un tableau vide. Sans `$date`, les avoirs peuvent être de
	 * plusieurs structures. Le nombre de requêtes ne dépend pas du nombre d'avoirs.
	 *
	 * @param \Collection $cSaleCredit Des ventes d'avoir, chacune avec `duplicateOf`
	 * @return array<int, array{refund: float, refunded: float, deducted: float}> Sous l'identifiant de la vente d'avoir
	 */
	public static function getCreditNotesParts(\Collection $cSaleCredit, ?string $date = NULL): array {

		$cSaleCredit->expects(['id', 'duplicateOf']);

		$parts = [];

		foreach(self::getCreditNotesWithParts($cSaleCredit, $date) as $eSaleCredit) {
			$parts[$eSaleCredit['id']] = $eSaleCredit->extracts(['refund', 'refunded', 'deducted']);
		}

		return $parts;

	}

	/**
	 * Parmi des avoirs de livraisons, ceux qui ne sont pas encore rendus et que le trop-perçu de leur abonnement ne
	 * rembourse pas (`getCreditNotesRefund()`), indexés par leur identifiant. Un tel avoir ne rend pas d'argent au
	 * client : il est déduit de ce que doit la souscription, que la finale le compense (`isFinalCovered()`) ou qu'il
	 * reste à la régler.
	 */
	public static function getCreditNotesDeducted(\Collection $cSaleCredit): \Collection {
		return self::getCreditNotesWithParts($cSaleCredit)->find(fn(\selling\Sale $eSaleCredit) => self::isDeducted($eSaleCredit));
	}

	/**
	 * Les avoirs de livraisons d'une structure que le trop-perçu ne rembourse pas (`getCreditNotesDeducted()`). Les
	 * souscriptions se lisent depuis les abonnements, que la structure borne par index.
	 */
	public static function getCreditNotesDeductedByStructure(\structure\Structure $eStructure): \Collection {

		$cSalePass = Pass::model()
			->whereStructure($eStructure)
			->getColumn('sale');

		return self::getCreditNotesWithPartsBySales($cSalePass)->find(fn(\selling\Sale $eSaleCredit) => self::isDeducted($eSaleCredit));

	}

	/**
	 * Un avoir déduit n'a rien à rendre au client, et une part au moins en est déduite de ce que doit la souscription : un
	 * avoir rendu en entier n'a pas de part déduite. L'avoir vient avec ses parts (`getCreditNotesWithParts()`).
	 */
	public static function isDeducted(\selling\Sale $eSaleCredit): bool {

		return (
			$eSaleCredit['deducted'] > 0.0 and
			$eSaleCredit['refund'] <= 0.0
		);

	}

	/**
	 * Les avoirs reçus, avec leur facture et leurs parts (`getCreditNotesParts()`). Elles se calculent sur tous les avoirs de
	 * leur souscription, qui se partagent son trop-perçu.
	 */
	public static function getCreditNotesWithParts(\Collection $cSaleCredit, ?string $date = NULL): \Collection {

		$credits = $cSaleCredit->getIds();

		return self::getCreditNotesWithPartsBySales($cSaleCredit->getColumnCollection('duplicateOf'), $date)
			->find(fn(\selling\Sale $eSaleCredit) => in_array($eSaleCredit['id'], $credits, TRUE));

	}

	/**
	 * Les avoirs de livraisons des souscriptions données, indexés par leur identifiant, chacun avec ses parts
	 * (`getCreditNotesParts()`), en un nombre de requêtes qui ne dépend pas de leur nombre. Une vente reçue qui n'est pas
	 * celle d'un abonnement n'en a aucun.
	 */
	private static function getCreditNotesWithPartsBySales(\Collection $cSaleOrigin, ?string $date = NULL): \Collection {

		$cSaleCreditParts = new \Collection();

		if($cSaleOrigin->empty()) {
			return $cSaleCreditParts;
		}

		$cSale = \selling\Sale::model()
			->select(['id', 'structure', 'invoice', 'priceIncludingVat', 'pass' => ['status', 'offer' => ['paymentMode']]])
			->whereId('IN', $cSaleOrigin)
			->wherePass('!=', NULL)
			->getCollection();

		if($cSale->empty()) {
			return $cSaleCreditParts;
		}

		if($date !== NULL) {

			foreach($cSale as $eSale) {
				if(\structure\Structure::isConnected($eSale['structure']) === FALSE) {
					throw new \Exception('Database of structure #'.$eSale['structure']['id'].' is not connected');
				}
			}

		}

		$ccSaleCredit = self::getCreditNotesBySales($cSale, $date);
		$overpaid = self::getOverpaidBySales($cSale, $ccSaleCredit, $date);
		$ccSaleCreditAfter = ($date !== NULL) ? self::getCreditNotesBySales($cSale, $date, '>') : new \Collection();

		foreach($ccSaleCredit as $saleId => $cSaleCredit) {

			self::fillRefund($cSaleCredit, $overpaid[$saleId]);

			// L'argent sorti au plus tard à `$date` sur un avoir facturé après n'est plus à rendre sur ceux de ce jour-là
			$refundedAhead = -self::getRefundedOnCreditNotes($ccSaleCreditAfter[$saleId] ?? new \Collection());

			foreach($cSaleCredit as $eSaleCredit) {

				$total = abs($eSaleCredit['priceIncludingVat']);

				$imputed = min($refundedAhead, $eSaleCredit['refund']);
				$refundedAhead = round($refundedAhead - $imputed, 2);

				// Un avoir ne rend pas plus que son montant (`getRefundedOnCreditNotes()`), et `refund` s'arrête à ce qui n'y est
				// pas encore rendu (`fillRefund()`)
				$eSaleCredit['refund'] = round($eSaleCredit['refund'] - $imputed, 2);
				$eSaleCredit['refunded'] = round(min($eSaleCredit['refunded'], $total) + $imputed, 2);
				$eSaleCredit['deducted'] = round($total - $eSaleCredit['refunded'] - $eSaleCredit['refund'], 2);

				$cSaleCreditParts[$eSaleCredit['id']] = $eSaleCredit;

			}

		}

		return $cSaleCreditParts;

	}

	/**
	 * Ce que la fiche dit des avoirs de livraisons : leur nombre, ce qui est remboursé de chacun, et l'avoir qui porte
	 * plusieurs livraisons, celui d'une résiliation, que la fiche dit une fois, à la résiliation. Celui d'une résiliation
	 * qui n'annule qu'une livraison reste sur sa rangée. Les avoirs sont ceux de `getCreditNotes()`, que la fiche lit une
	 * fois pour la tête et pour eux.
	 */
	public static function fillCreditNotes(Pass $e, \Collection $cSaleCredit, \Collection $cDelivery): void {

		$e['creditNotes'] = $cSaleCredit->count();
		$e['creditNoteCanceled'] = new \selling\Sale();

		$cDeliveryCredited = $cDelivery->find(fn(Delivery $eDelivery) => (
			$eDelivery['status'] === Delivery::CANCELED and
			$eDelivery['creditNote']->notEmpty()
		));

		$deliveries = array_count_values($cDeliveryCredited->getColumnCollection('creditNote')->getIds());

		foreach($cDeliveryCredited as $eDelivery) {

			$eSaleCreditNote = $eDelivery['creditNote'];
			$eSaleCreditNote['refunded'] = $cSaleCredit->offsetExists($eSaleCreditNote['id']) ? $cSaleCredit[$eSaleCreditNote['id']]['refunded'] : 0.0;
			$eSaleCreditNote['shared'] = ($deliveries[$eSaleCreditNote['id']] > 1);

			if($eSaleCreditNote['shared']) {
				$e['creditNoteCanceled'] = $eSaleCreditNote;
			}

		}

	}

	/**
	 * Ce que valent les échéances d'un abonnement résilié, ou qui a sa finale ou un avoir, écrites (`truncate()`) comme
	 * lues (`fill()`) : elles demandent au-delà du reçu ce que sa fiche dit rester dû (`Pass::getSettledRemaining()`), sans
	 * descendre sous ce que la souscription a reçu (`paymentPaid`), ni monter au-dessus du prix. Une échéance que les
	 * règlements couvrent n'est donc ni retirée ni réduite : elle reste la trace de ce qui a été réglé, et un remboursement
	 * noté sur la souscription baisse ce reçu, donc la cible.
	 *
	 * L'échéancier ne demande jamais plus que ce que la base garde : une cible au-dessus n'ajoute ni ne relève aucune
	 * échéance, et il demande alors moins que ce que la fiche dit rester dû.
	 *
	 * @param float|null $paid Le reçu de la souscription, NULL quand l'abonnement n'a pas d'échéance : rien n'est à
	 * garder et la cible est le dû
	 * @param float $refunded Ce que ses avoirs de livraisons ont rendu, en positif : le reçu le compte encore, et les
	 * échéances le portent en plus du dû
	 */
	public static function getTruncationTarget(float $price, float $due, ?float $paid, float $refunded): float {

		if($paid === NULL) {
			return $due;
		}

		return round(min($price, max($due + $refunded, $paid)), 2);

	}

	/**
	 * Ce que ramener les échéances `$cPayment`, qui disent si elles sont réglées (`fillMissing()`), à `$target`
	 * (`getTruncationTarget()`) en ferait, sans rien écrire : en partant de la dernière, retirées tant qu'elles dépassent, la
	 * suivante réduite du reste. `truncate()` l'écrit, `applyTruncation()` le lit, le panneau « Résilier » l'annonce
	 * (`PassLib::getCancelEffects()`).
	 *
	 * @return array{amounts: array<int, float>, removed: float, cPaymentUnpaid: \Collection, unpaid: float, reduced: bool}
	 * `amounts`, le montant d'après de chaque échéance touchée par sa position, zéro quand elle est retirée ;
	 * `removed`, le montant ôté ; `cPaymentUnpaid` et `unpaid`, les échéances touchées que les règlements ne couvraient
	 * pas et ce qui leur est ôté ; `reduced`, si la première d'entre elles est réduite et non retirée.
	 */
	public static function getTruncation(\Collection $cPayment, float $target): array {

		$excess = round($cPayment->sum('amount') - $target, 2);

		$amounts = [];
		$removed = 0.0;
		$cPaymentUnpaid = new \Collection();
		$unpaid = 0.0;
		$reduced = FALSE;

		foreach($cPayment->reverse() as $ePayment) {

			if($excess <= 0.0) {
				break;
			}

			$amount = min($ePayment['amount'], $excess);
			$excess = round($excess - $amount, 2);

			$amounts[$ePayment['position']] = round($ePayment['amount'] - $amount, 2);
			$removed = round($removed + $amount, 2);

			if($ePayment['paid'] === FALSE) {
				$cPaymentUnpaid[] = $ePayment;
				$unpaid = round($unpaid + $amount, 2);
				$reduced = ($amount < $ePayment['amount']);
			}

		}

		return [
			'amounts' => $amounts,
			'removed' => $removed,
			'cPaymentUnpaid' => $cPaymentUnpaid,
			'unpaid' => $unpaid,
			'reduced' => $reduced,
		];

	}

	/**
	 * Les échéances `$cPayment` ramenées à ce que l'abonnement doit encore (`getTruncationTarget()`), en mémoire : la base
	 * garde les siennes, et un remboursement noté par erreur puis retiré rend l'échéance réglée qu'il avait fait sortir.
	 * Une échéance ramenée à rien sort de l'échéancier, sauf celle dont le débit n'a pas d'issue connue
	 * (`Payment::isCardAwaited()`) : elle y reste, à montant nul, et la reprise la retrouve pour la conclure (`lockCard()`).
	 * Une échéance touchée garde à part le montant de la base, `amountWritten` (`Payment::getCardAmount()`).
	 */
	private static function applyTruncation(\Collection $cPayment, float $price, float $due, float $paid, float $refunded): void {

		$truncation = self::getTruncation($cPayment, self::getTruncationTarget($price, $due, $paid, $refunded));

		foreach($truncation['amounts'] as $position => $amount) {

			if(
				$amount === 0.0 and
				$cPayment[$position]->isCardAwaited() === FALSE
			) {
				$cPayment->offsetUnset($position);
			} else {
				$cPayment[$position]['amountWritten'] = $cPayment[$position]['amount'];
				$cPayment[$position]['amount'] = $amount;
			}

		}

		self::fillMissing($cPayment, $paid);

	}

	/**
	 * Une échéance ne s'ajoute pas et ne monte pas sur un abonnement dont la carte débite les échéances
	 * (`Payment::acceptUpdateAmount()`). Les appelants sont la souscription, sur un abonnement né sans carte, et la reprise
	 * des échéances (`restore()`) : un refus y est un défaut, il lève.
	 */
	public static function create(Payment $e): void {

		$e->expects(['pass', 'amount']);

		self::checkAmount($e, 0.0);

		parent::create($e);

	}

	public static function update(Payment $e, array $properties): void {

		if(in_array('amount', $properties, TRUE)) {

			$e->expects(['pass']);

			self::checkAmount($e, (float)Payment::model()
				->whereId($e)
				->getValue('amount'));

		}

		parent::update($e, $properties);

	}

	// Sur une copie : l'abonnement relu ne porte que la carte, l'élément de l'appelant garde le sien
	private static function checkAmount(Payment $e, float $amountBefore): void {

		$ePaymentChecked = new Payment([
			'amount' => $e['amount'],
			'amountBefore' => $amountBefore,
			'pass' => Pass::model()
				->select(['cardExternalId', 'cardStoppedAt'])
				->whereId($e['pass'])
				->get()
		]);

		if($ePaymentChecked->acceptUpdateAmount() === FALSE) {
			throw new \Exception('Amount of pass payment rises on pass #'.$e['pass']['id'].' whose card is registered');
		}

	}

	/**
	 * Les échéances d'un abonnement résilié, ou dont une livraison est annulée, ramenées à
	 * min(prix, max(dû + rendu sur les avoirs, reçu)) (`getTruncationTarget()`). Appelé sous le verrou de l'abonnement. Les
	 * échéances se relisent sur une copie de l'abonnement, que les écritures ne rendent pas : l'appelant qui en a lu les
	 * relit. Elles se lisent telles que la base les garde (`fillWritten()`) : `fill()` les rendrait déjà ramenées, et rien ne
	 * s'écrirait.
	 *
	 * Jamais sur un abonnement en cours sans facture finale ni avoir (`isNetOfCreditNotes()`) : son dû ne compte que les
	 * acomptes (`getDue()`), et les échéances encore à régler partiraient.
	 *
	 * Une échéance dont le débit n'a pas d'issue connue (`Payment::isCardAwaited()`) n'est pas retirée : un débit sans
	 * réponse a pu aboutir, et la reprise ne le cherche que par son échéance (`getCardPending()`). Elle prend son montant
	 * d'après, nul compris, et se retire quand le débit se conclut sans rien prendre (`concludeCard()`).
	 */
	public static function truncate(Pass $e, float $due): void {

		$ePass = new Pass($e->extracts(['id', 'structure', 'sale', 'price']));

		self::fillWritten($ePass);

		if($ePass['cPayment']->empty()) {
			return;
		}

		$truncation = self::getTruncation($ePass['cPayment'], self::getTruncationTarget($ePass['price'], $due, $ePass['paymentPaid'], self::getRefunded($ePass['sale'])));

		foreach($truncation['amounts'] as $position => $amount) {

			$ePayment = $ePass['cPayment'][$position];

			if(
				$amount === 0.0 and
				$ePayment->isCardAwaited() === FALSE
			) {
				self::delete($ePayment);
			} else {
				$ePayment['amount'] = $amount;
				self::update($ePayment, ['amount']);
			}

		}

	}

	/**
	 * La reprise d'un abonnement dont une résiliation ou une livraison annulée a retiré ou réduit des échéances réglées,
	 * quand la troncature ramenait les échéances au dû sans regarder le reçu. L'abonnement est abimé quand ses échéances
	 * font moins que le reçu de la souscription, borné au prix (`isDamaged()`), la sélection de
	 * `commercialisation/pass/migration/2026-12-02-abonnement-echeances-reglees.php`.
	 *
	 * Sous le verrou de l'abonnement, le test est refait et la reprise sort sans écrire s'il ne l'est plus. Sinon les
	 * échéances de la souscription sont refaites par `build()` : celles qui restent reprennent leur montant et gardent
	 * leur date et leurs envois, celles qui manquent sont insérées, à la date de leur livraison (offre DATES) ou au mois
	 * de la 1re (offre COUNT). La cible de la troncature d'aujourd'hui (`truncate()`) s'applique ensuite.
	 *
	 * @return bool TRUE quand les échéances ont été reprises
	 */
	public static function restore(Pass $e): bool {

		Pass::model()->beginTransaction();

		try {

			$ePass = Pass::model()
				->select(['id', 'structure', 'offer' => ['type', 'paymentMode'], 'sale', 'price', 'deliveries', 'payments', 'createdAt'])
				->whereId($e)
				->getForUpdate();

			$cPayment = self::getByPass($ePass);

			if(self::isDamaged($ePass, $cPayment) === FALSE) {
				Pass::model()->commit();
				return FALSE;
			}

			// Les échéances suivent les dates de la souscription : une livraison décalée compte à sa date d'origine
			$dates = $ePass['offer']->isCount() ? [] : Delivery::model()
				->select(['date', 'dateInitial'])
				->wherePass($ePass)
				->sort(['position' => SORT_ASC])
				->getCollection()
				->makeArray(fn(Delivery $eDelivery) => $eDelivery['dateInitial'] ?? $eDelivery['date']);

			// Une échéance d'offre COUNT tombe un mois après la précédente : la 1re, toujours la dernière retirée, dit le jour
			$from = $cPayment->offsetExists(1) ? $cPayment[1]['dueAt'] : substr($ePass['createdAt'], 0, 10);

			foreach(self::build($ePass, $ePass['payments'], $dates, $from) as $ePaymentBuilt) {

				$position = $ePaymentBuilt['position'];

				if($cPayment->offsetExists($position) === FALSE) {
					$ePaymentBuilt['pass'] = $ePass;
					self::create($ePaymentBuilt);
				} else if($cPayment[$position]['amount'] !== $ePaymentBuilt['amount']) {
					$cPayment[$position]['amount'] = $ePaymentBuilt['amount'];
					self::update($cPayment[$position], ['amount']);
				}

			}

			$eSale = \selling\Sale::model()
				->select(['id', 'invoice', 'priceIncludingVat'])
				->whereId($ePass['sale'])
				->get();

			self::truncate($ePass, self::getDue($ePass, $eSale));

		}
		catch(\Throwable $exception) {
			Pass::model()->rollBack();
			throw $exception;
		}

		Pass::model()->commit();

		return TRUE;

	}

	// Réglé en plusieurs fois, l'abonnement a des échéances qui font moins que le reçu de sa souscription, borné au prix
	private static function isDamaged(Pass $ePass, \Collection $cPayment): bool {

		if($ePass['payments'] <= 1) {
			return FALSE;
		}

		$paid = \payment\Payment::model()
			->whereStructure($ePass['structure'])
			->whereSale($ePass['sale'])
			->whereStatus(\payment\Payment::PAID)
			->getValue(new \Sql('SUM(amountIncludingVat)', 'float'));

		return (round($cPayment->sum('amount'), 2) < round(min($ePass['price'], $paid ?? 0.0), 2));

	}

	/**
	 * La cagnotte règle la vente d'abonnement que règle un élément (`\payment\PaymentTransactionLib::getPassSale()`),
	 * sauf quand son offre ne la fait pas régler par elle, à la souscription comme après : seule une offre réglée par la
	 * cagnotte la débite (`PassLib::debitWallet()`). Le panneau des règlements la retire de ses moyens
	 * (`\payment\PaymentPageLib::updatePayment()`), et l'étape `passOrdinary` de `\payment\Payment` refuse le règlement
	 * qu'une requête poserait quand même. Sans vente d'abonnement, la cagnotte reste un moyen comme un autre.
	 */
	public static function acceptWallet(\selling\Sale $eSale): bool {

		// Une facture qui grouperait la souscription avec d'autres ventes arriverait ici sans vente d'abonnement
		// (`\payment\PaymentTransactionLib::getSaleSettled()`), mais elle ne se construit pas : un abonnement est seul dans
		// sa facture (`\selling\Invoice::sales.passGrouped`)
		if($eSale->empty()) {
			return TRUE;
		}

		$eSale->expects(['pass']);

		if($eSale['pass']->empty()) {
			return TRUE;
		}

		self::fillPaymentMode(new \Collection([$eSale]));

		return $eSale->isPassWallet();

	}

	/**
	 * Le mode de règlement attendu à la naissance d'une souscription ou de l'avoir d'une de ses livraisons : le mode par
	 * défaut du client, sauf la cagnotte, que seule l'offre choisit (`acceptWallet()`). Une offre réglée par la cagnotte n'en
	 * a aucun : le client lirait sinon les coordonnées d'un virement qu'il n'a pas à faire.
	 */
	public static function getDefaultMethod(Offer $eOffer, \selling\Customer $eCustomer): \payment\Method {

		if($eOffer->isWallet()) {
			return new \payment\Method();
		}

		$eMethod = \payment\MethodLib::getDefaultForCustomer($eCustomer);

		if(
			$eMethod->notEmpty() and
			$eMethod['fqn'] === \payment\MethodLib::WALLET
		) {
			return new \payment\Method();
		}

		return $eMethod;

	}

	/**
	 * Le mode de règlement de l'offre de chaque vente d'abonnement, ce que lit `\selling\Sale::isPassWallet()`, en une
	 * lecture pour toute la liste, avant qu'un écran, l'export comptable ou une étape de règlement ne le lise vente par vente.
	 * Une vente sans abonnement n'en demande pas.
	 */
	public static function fillPaymentMode(\Collection $cSale): void {

		$cSale->expects(['pass']);

		$cSalePass = $cSale->find(fn(\selling\Sale $eSale) => $eSale['pass']->notEmpty());

		if($cSalePass->empty()) {
			return;
		}

		$cPass = Pass::model()
			->select(['id', 'offer' => ['paymentMode']])
			->whereId('IN', $cSalePass->getColumnCollection('pass'))
			->getCollection(index: 'id');

		self::setPaymentMode($cSalePass, $cPass);

	}

	/**
	 * Pose sur l'abonnement de chaque vente le mode de règlement de son offre, lu dans `$cPass` : la lecture de
	 * `fillPaymentMode()`, ou celle des abonnements de la liste des ventes (`PassLib::fillBySales()`).
	 */
	public static function setPaymentMode(\Collection $cSale, \Collection $cPass): void {

		foreach($cSale as $eSale) {

			if($eSale['pass']->empty()) {
				continue;
			}

			$eOffer = $cPass[$eSale['pass']['id']]['offer'];

			// Une offre que la sélection de la vente charge déjà garde ses autres colonnes, le mode s'y ajoute
			if($eSale['pass']->offsetExists('offer')) {
				$eSale['pass']['offer']['paymentMode'] = $eOffer['paymentMode'];
			} else {
				$eSale['pass']['offer'] = $eOffer;
			}

		}

	}

	/**
	 * Le jour où la carte débitera une échéance qui n'a pas encore été tentée : le matin de sa date, ou le prochain
	 * matin quand sa date est passée ou que le débit du jour est passé (`CARD_HOUR`). NULL quand ce matin vient trop tard
	 * pour elle (`getCardDebitLimit()`).
	 */
	public static function getCardDebitDate(string $dueAt): ?string {

		if($dueAt > \Clock::date()) {
			return $dueAt;
		}

		$debitAt = (substr(\Clock::datetime(), 11, 5) < self::CARD_HOUR) ?
			\Clock::date() :
			date('Y-m-d', strtotime(\Clock::date().' + 1 day'));

		return ($debitAt <= self::getCardDebitLimit($dueAt)) ? $debitAt : NULL;

	}

	/**
	 * Le dernier jour où la carte prend une échéance : le lendemain de sa date, qui rattrape une carte enregistrée après le
	 * débit du matin, un débit libéré ou une passe manquée. Plus tard, comme quand la marque « Ne sera pas payé » est défaite
	 * des jours après, le client serait débité d'une échéance passée sans en avoir été prévenu : elle reste à régler, avec
	 * son e-mail (`emailCardResult()`).
	 */
	public static function getCardDebitLimit(string $dueAt): string {
		return date('Y-m-d', strtotime($dueAt.' + 1 day'));
	}

	/**
	 * Les échéances que la carte débite ce matin dans la structure (`pass/cron/payment:card`) : dues, jamais tentées, sur
	 * un abonnement dont la carte est enregistrée et que la structure n'a pas marqué « Ne sera pas payé ». Une ligne n'est
	 * qu'une candidate, le reste se juge sous le verrou de l'abonnement (`Payment::acceptCardDebit()`). Une carte
	 * enregistrée pendant la passe (`$startedAt`) attend la suivante : l'accord lui a promis le débit du lendemain
	 * (`getCardDebitDate()`).
	 *
	 * Une échéance passée depuis plus d'un jour (`getCardDebitLimit()`) reste candidate : son débit refusé sous le verrou
	 * fait partir l'e-mail ordinaire (`emailCardResult()`), que l'e-mail du jour n'envoie plus (`emailDueByStructure()`).
	 *
	 * La marque se lit sur les abonnements et non dans la requête : une vente sans aucun règlement a un état `NULL`, qu'un
	 * `!=` en SQL écarterait avec elle.
	 */
	public static function getCardDue(\structure\Structure $eStructure, string $startedAt): \Collection {

		return Payment::model()
			->select(['id', 'pass' => ['sale' => ['paymentStatus', 'invoice' => ['paymentStatus']]], 'structure', 'position'])
			->whereStructure($eStructure)
			->whereDueAt('<=', \Clock::date())
			->whereCard(NULL)
			->whereEmailedAt(NULL)
			->wherePass('IN', new PassModel()
				->select('id')
				->whereStructure($eStructure)
				->whereStatus('IN', [Pass::ACTIVE, Pass::CLOSED])
				->whereCardExternalId('!=', NULL)
				->whereCardStoppedAt(NULL)
				->whereCardConsentAt('<', $startedAt)
				->getSql())
			->sort(['pass' => SORT_ASC, 'position' => SORT_ASC])
			->getCollection()
			->find(fn(Payment $ePayment) => $ePayment['pass']->isNeverPaid() === FALSE);

	}

	/**
	 * Les débits à reprendre dans la structure (`pass/cron/payment:cardResume` pour ceux restés en cours,
	 * `cardCustomers` pour les illisibles, dont la part se cherche chaque nuit).
	 */
	public static function getCardPending(\structure\Structure $eStructure, string $card): \Collection {

		return Payment::model()
			->select(['id', 'pass', 'structure', 'position'])
			->whereStructure($eStructure)
			->whereCard($card)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	/**
	 * L'échéance relue sous le verrou de son abonnement, puis de la facture et de la vente de la souscription, premières
	 * lectures de la transaction de l'appelant, dans l'ordre des autres écrivains de ses règlements (`PassLib::lock()`,
	 * `\payment\PaymentTransactionLib::lockPassSubscription()`) : sous REPEATABLE READ, la première lecture fixe
	 * l'instantané, qui voit alors un règlement, une résiliation ou un retrait validés pendant l'attente. Elle porte son
	 * abonnement, `paid` et `late` (`fill()`), et ce que le débit lit : `previousPaid`, les précédentes réglées ;
	 * `cardAmount`, ce qui manque au réglé pour la couvrir, jamais plus que son montant puisque les précédentes le sont ;
	 * `saleLinked`, un lien de paiement actif sur la vente ou sa facture ; `saleSent`, un envoi qui y attend au TPE. Vide
	 * quand l'échéance n'existe plus, ou n'est plus demandée (`fill()`).
	 */
	public static function lockCard(Payment $e): Payment {

		$e->expects(['pass']);

		PassLib::lock($e['pass']);

		$ePass = Pass::model()
			->select(['id', 'structure', 'customer', 'sale' => ['structure', 'invoice', 'priceIncludingVat'], 'price', 'payments', 'status', 'cardExternalId', 'cardConsentAt', 'cardStoppedAt', 'offer' => ['name', 'paymentMode']])
			->whereId($e['pass'])
			->get();

		if($ePass->empty()) {
			return new Payment();
		}

		// « Ne sera pas payé » s'écrit sur la vente ou sur sa facture sans le verrou de l'abonnement
		// (`\payment\PaymentTransactionLib::updateNeverPaid()`) : seules ces deux lectures verrouillantes le voient, l'instantané
		// étant déjà fixé
		if($ePass['sale']['invoice']->notEmpty()) {
			\selling\Invoice::model()->reloadForUpdate($ePass['sale']['invoice'], ['paymentStatus']);
		}

		\selling\Sale::model()->reloadForUpdate($ePass['sale'], ['paymentStatus']);

		self::fill($ePass);

		$ePaymentLocked = $ePass['cPayment']->find(fn(Payment $ePayment) => $ePayment->is($e))->first() ?? new Payment();

		if($ePaymentLocked->empty()) {
			return $ePaymentLocked;
		}

		$due = 0.0;
		$previousPaid = TRUE;

		foreach($ePass['cPayment'] as $ePayment) {

			$due = round($due + $ePayment['amount'], 2);

			if($ePayment->is($ePaymentLocked)) {
				break;
			}

			$previousPaid = ($previousPaid and $ePayment['paid']);

		}

		$ePaymentLocked['previousPaid'] = $previousPaid;
		$ePaymentLocked['cardAmount'] = max(0.0, round($due - $ePass['paymentPaid'], 2));
		$ePaymentLocked['saleLinked'] = \payment\LinkLib::getActiveBySales($ePass['structure'], new \Collection([$ePass['sale']]))->notEmpty();
		$ePaymentLocked['saleSent'] = \payment\TerminalLib::isSentByElement($ePass['sale']);

		return $ePaymentLocked;

	}

	/**
	 * Le premier temps du débit : sous le verrou, l'échéance relue passe en cours, une seule fois, avec l'heure qui
	 * borne sa reprise. Rend l'échéance relue, son abonnement et `cardAmount` compris, ou une échéance vide quand elle
	 * n'est plus à débiter.
	 */
	public static function startCard(Payment $e): Payment {

		Pass::model()->beginTransaction();

		try {

			$ePaymentLocked = self::lockCard($e);

			if(
				$ePaymentLocked->empty() or
				$ePaymentLocked->acceptCardDebit() === FALSE
			) {
				Pass::model()->commit();
				return new Payment();
			}

			$ePaymentLocked['card'] = Payment::PROCESSING;
			$ePaymentLocked['cardAt'] = \Clock::datetime();
			$ePaymentLocked['cardFailure'] = NULL;

			self::update($ePaymentLocked, ['card', 'cardAt', 'cardFailure']);

		}
		catch(\Throwable $exception) {
			Pass::model()->rollBack();
			throw $exception;
		}

		Pass::model()->commit();

		return $ePaymentLocked;

	}

	/**
	 * Le débit en cours ne se débite plus, sa part réservée se libère : l'échéance n'existe plus, n'est plus en cours,
	 * ne doit plus le montant réservé (une résiliation, un règlement noté pendant le débit), le client a retiré sa
	 * carte pendant le débit (code monétaire et financier, art. L133-7), ou la structure a marqué l'abonnement « Ne sera
	 * pas payé ». Lu sur l'échéance relue sous le verrou (`lockCard()`).
	 */
	public static function isCardReleased(Payment $ePaymentLocked, float $amount): bool {

		return (
			$ePaymentLocked->empty() or
			$ePaymentLocked['card'] !== Payment::PROCESSING or
			$ePaymentLocked['pass']['cardStoppedAt'] !== NULL or
			$ePaymentLocked['pass']->isNeverPaid() or
			$ePaymentLocked['paid'] or
			$ePaymentLocked['cardAmount'] !== $amount
		);

	}

	/**
	 * L'issue d'un débit, sous le verrou de l'appelant (`lockCard()`) : payé ou refusé, avec sa raison ; illisible ; ou
	 * libéré sans rien débiter, et l'échéance perd son débit. Refusé ou libéré, l'échéance que la troncature a ramenée à
	 * rien (`truncate()`) se retire : elle ne restait que pour lui. Le règlement que le débit a écrit reste à l'appelant.
	 *
	 * Payé sur un abonnement que la structure a marqué « Ne sera pas payé » pendant le débit, il retire la carte. Le règlement
	 * lève la marque, le reste redevient dû, et la carte le prendrait à sa date alors que la structure n'attendait plus rien
	 * (décidé le 2026-12-25). Le client peut en enregistrer une autre.
	 */
	public static function concludeCard(Payment $ePaymentLocked, string $outcome, ?string $failure = NULL): void {

		if($ePaymentLocked->empty()) {
			return;
		}

		// Le montant se relit en base : `fill()` ramène à rien une échéance que la base garde entière, et qui se lit de nouveau
		// quand le remboursement qui l'a fait sortir est supprimé
		if(
			in_array($outcome, [PassCardLib::FAILED, PassCardLib::RELEASED], TRUE) and
			Payment::model()
				->whereId($ePaymentLocked)
				->getValue('amount') === 0.0
		) {
			self::delete($ePaymentLocked);
			return;
		}

		switch($outcome) {

			case PassCardLib::PAID :

				$ePaymentLocked['card'] = Payment::PAID;
				self::update($ePaymentLocked, ['card']);

				// La marque lue sous le verrou, d'avant le règlement qui la lève
				if($ePaymentLocked['pass']->isNeverPaid()) {
					PassLib::stopCard($ePaymentLocked['pass']);
				}

				break;

			case PassCardLib::FAILED :
				$ePaymentLocked['card'] = Payment::FAILED;
				$ePaymentLocked['cardFailure'] = $failure ?? Payment::OTHER;
				self::update($ePaymentLocked, ['card', 'cardFailure']);
				break;

			case PassCardLib::UNKNOWN :
				$ePaymentLocked['card'] = Payment::UNKNOWN;
				self::update($ePaymentLocked, ['card']);
				break;

			case PassCardLib::RELEASED :
				$ePaymentLocked['card'] = NULL;
				$ePaymentLocked['cardAt'] = NULL;
				$ePaymentLocked['cardPayment'] = new \payment\Payment();
				self::update($ePaymentLocked, ['card', 'cardAt', 'cardPayment']);
				break;

			default :
				throw new \Exception('Unexpected card outcome '.$outcome);

		}

	}

	/**
	 * Le débit du matin (`pass/cron/payment:card`), avant l'e-mail de l'échéance, structure par structure, dans sa base.
	 * Une échéance qui échoue ne prive pas les suivantes de leur tour (`PassLib::runIsolated()`), et un refus mène au repli
	 * (`fallBackCard()`). Sans prestataire, rien ne se débite, ni pour une structure fermée.
	 *
	 * La base s'ouvre migrée, comme pour la génération d'une facture (`\selling\InvoiceLib::generateWaiting()`) : le débit
	 * d'une facture envoyée à la plateforme agréée y lit et y écrit sa facture électronique.
	 *
	 * @return int le nombre d'échéances débitées
	 */
	public static function debitCards(): int {

		if(PassCardLib::getProvider() === NULL) {
			return 0;
		}

		$debited = 0;

		// La date que l'accord annonce bascule à CARD_HOUR pile (`getCardDebitDate()`) : une carte enregistrée entre cette
		// heure et le départ de la passe attend le lendemain, comme il le lui dit
		$startedAt = min(\Clock::datetime(), \Clock::date().' '.self::CARD_HOUR.':00');

		foreach(self::getStructures(Pass::model()->whereStatus('IN', [Pass::ACTIVE, Pass::CLOSED]))->find(fn(\structure\Structure $eStructure) => $eStructure->active()) as $eStructure) {

			\structure\StructureLib::runInStructurePass($eStructure, 'PaymentLib::debitCards', migrate: TRUE, closure: function() use($eStructure, $startedAt, &$debited): void {

				foreach(self::getCardDue($eStructure, $startedAt) as $ePayment) {

					PassLib::runIsolated('Card debit of pass payment #'.$ePayment['id'], 'failed', function() use($ePayment, &$debited): void {

						$outcome = PassCardLib::debit($ePayment);

						if($outcome === PassCardLib::PAID) {
							$debited++;
						}

						self::followCard($ePayment, $outcome);

					});

				}

			});

		}

		return $debited;

	}

	/**
	 * Les débits restés en cours, chaque heure, ou illisibles, chaque nuit, repris par le prestataire
	 * (`PassCardLib::resume()`), structure par structure, dans sa base. Une structure fermée en est aussi : un débit parti
	 * avant sa fermeture a une issue, tant que le prestataire y est encore relié. Les structures se lisent des échéances à
	 * reprendre, quel que soit l'état de leur abonnement : sans débit en attente, aucune base ne s'ouvre. Elle s'ouvre migrée,
	 * comme pour le débit (`debitCards()`).
	 */
	public static function resumeCards(string $card): void {

		if(PassCardLib::getProvider() === NULL) {
			return;
		}

		foreach(self::getStructures(Payment::model()->whereCard($card)) as $eStructure) {

			\structure\StructureLib::runInStructurePass($eStructure, 'PaymentLib::resumeCards', migrate: TRUE, closure: function() use($eStructure, $card): void {

				foreach(self::getCardPending($eStructure, $card) as $ePayment) {

					PassLib::runIsolated('Card debit of pass payment #'.$ePayment['id'], 'not resumed', function() use($ePayment, $card): void {
						self::followCard($ePayment, PassCardLib::resume($ePayment), $card === Payment::UNKNOWN);
					});

				}

			});

		}

	}

	/**
	 * Les structures d'une passe, lues des abonnements ou des échéances que `$mElement` retient, jamais du parc. L'index de la
	 * structure (`pass.yml`) couvre l'état d'un abonnement et la date d'une échéance. Il ne couvre pas l'état d'un débit
	 * (`Payment.card`), que `resumeCards()` cherche en lisant toutes les échéances.
	 */
	public static function getStructures(PassModel|PaymentModel $mElement): \Collection {

		return $mElement
			->select(['structure' => \structure\StructureElement::getSelection()])
			->whereStructure('IN', PassSetting::$structures, if: PassSetting::$structures !== NULL)
			->group('structure')
			->getCollection()
			->getColumnCollection('structure');

	}

	// Après l'issue, hors de toute transaction : le repli d'un refus, le producteur prévenu d'un débit illisible, et
	// l'e-mail de l'échéance quand celui du jour l'a laissé à l'issue
	private static function followCard(Payment $ePayment, string $outcome, bool $retried = FALSE): void {

		match($outcome) {
			PassCardLib::FAILED => self::fallBackCard($ePayment, $retried),
			PassCardLib::UNKNOWN => NotificationLib::cardFailed($ePayment),
			PassCardLib::PAID, PassCardLib::RELEASED, PassCardLib::WAITING, PassCardLib::SKIPPED => NULL,
		};

		if($outcome !== PassCardLib::FAILED) {
			self::emailCardResult($ePayment, $outcome, $retried);
		}

	}

	/**
	 * Le repli d'un débit refusé : un lien de paiement au montant de l'échéance (`createCardFallbackLink()`), quand un
	 * prestataire de lien la sert et que la structure n'est pas fermée, et l'e-mail d'échec au client, qui réserve l'e-mail du
	 * jour de l'échéance ; le producteur prévenu.
	 * Au second refus de suite sur la même carte, la carte est retirée, et l'e-mail le dit. Une échéance réglée autrement
	 * avant la lecture du refus ne reçoit rien. Quand un prestataire de lien la sert, celle réglée avant le verrou ou
	 * pendant la création du lien ne reçoit rien non plus, même quand sa carte vient d'être retirée. `$retried` : le
	 * débit était illisible (`resumeCards()`).
	 */
	public static function fallBackCard(Payment $e, bool $retried = FALSE): void {

		$ePass = PassLib::getById($e['pass']['id'], Pass::getSelection());

		self::fill($ePass);

		$ePayment = $ePass['cPayment']->find(fn(Payment $ePaymentPass) => $ePaymentPass->is($e))->first() ?? new Payment();

		if(
			$ePayment->empty() or
			$ePayment['card'] !== Payment::FAILED
		) {
			return;
		}

		NotificationLib::cardFailed($ePayment);

		$stopped = FALSE;

		if(self::isCardFailedTwice($ePass, $ePayment)) {
			$stopped = PassLib::stopCard($ePass);
		}

		$eLink = new \payment\Link();

		// Ce qui reste dû sur l'échéance, relu sous verrou quand un prestataire de lien la sert, NULL sinon
		$owed = NULL;

		// Le montant se lit sous les verrous des règlements, rendus avant la création du lien, qui reprend celui de
		// l'abonnement et le garde pendant l'appel au prestataire (`\payment\LinkLib::create()`). Puis le montant se rejuge
		if(
			$ePass['structure']->active() and
			\payment\LinkLib::getPartners($ePass['structure']) !== []
		) {

			$amount = self::getCardFallbackAmount($ePass, $e);
			$owed = $amount;

			if($amount > 0.0) {

				$eLink = self::createCardFallbackLink($ePass, $ePayment, $amount);

				// Un règlement noté depuis la lecture du montant couvre cette échéance et laisse le lien actif, tant que les
				// suivantes doivent autant que lui (`\payment\LinkLib::deleteOverpaidByElement()`) : un lien qui demande plus que
				// ce qui reste sur celle-ci se retire ici. Le reste se relit aussi quand le lien a échoué, pour l'e-mail
				$owed = self::getCardFallbackAmount($ePass, $e);

				if(
					$eLink->notEmpty() and
					$owed < $amount
				) {

					try {
						\payment\LinkLib::delete($eLink);
					}
					catch(\Exception $exception) {
						trigger_error('Payment link #'.$eLink['id'].' still active for pass payment #'.$ePayment['id'].' paid meanwhile: '.$exception->getMessage(), E_USER_WARNING);
					}

					$eLink = new \payment\Link();

				}

			}

		}

		if($stopped) {

			PassLib::forgetCard($ePass);

			// L'e-mail ne propose une autre carte que si la commande la propose, le lien de repli posé et la carte retirée
			$ePass = PassLib::getById($ePass['id'], Pass::getSelection());
			PassLib::fillCard($ePass);

		}

		if(
			$ePayment['paid'] === FALSE and
			($owed === NULL or $owed > 0.0)
		) {
			self::emailCardFailed($ePass, $ePayment, $eLink, $stopped, $retried);
		}

	}

	/**
	 * Le lien de paiement d'un débit refusé, posé sur la vente, ou sur sa facture une fois émise : une vente facturée ne
	 * reçoit plus de lien (`\selling\Sale::acceptPaymentLink()`). Il remplace le lien actif de cette pièce. Vide quand la
	 * facture n'en reçoit pas, sans PDF généré ou suivie par une facture électronique, quand le débit d'une autre échéance
	 * n'a pas d'issue connue, et quand le prestataire échoue, au retrait du lien actif, qui reste alors seul, ou à la
	 * création du nouveau : l'e-mail part sans lien.
	 */
	private static function createCardFallbackLink(Pass $ePass, Payment $ePayment, float $amount): \payment\Link {

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);

		$eLink = new \payment\Link([
			'partner' => first(\payment\LinkLib::getPartners($ePass['structure'])),
			'amountIncludingVat' => $amount,
			'validUntil' => date('Y-m-d', \Clock::shift('NOW + '.self::CARD_LINK_DAYS.' DAYS')),
		]);

		if($eSale['invoice']->notEmpty()) {

			$eInvoice = \selling\InvoiceLib::getById($eSale['invoice']['id']);

			// Jugé avant le retrait : le lien déjà posé sur la facture reste quand aucun ne le remplace
			if($eInvoice->acceptPaymentLink() === FALSE) {
				return new \payment\Link();
			}

			$eLink['source'] = \payment\Link::INVOICE;
			$eLink['invoice'] = $eInvoice;

		} else {

			$eLink['source'] = \payment\Link::SALE;
			$eLink['sale'] = $eSale;

		}

		// Jugé avant le retrait, comme la facture : `LinkLib::create()` le refuserait après
		if($eLink->getElement()->acceptPaymentOutsideDebit() === FALSE) {
			return new \payment\Link();
		}

		try {
			\payment\LinkLib::deleteByElement($eLink->getElement());
			\payment\LinkLib::create($eLink);
		}
		catch(\Exception $exception) {
			trigger_error('Payment link not created for pass payment #'.$ePayment['id'].': '.$exception->getMessage(), E_USER_WARNING);
			return new \payment\Link();
		}

		return $eLink;

	}

	/**
	 * Ce qui manque pour couvrir l'échéance refusée, comme le panneau de règlement le propose (`getNext()`) : le lien
	 * d'une échéance entière tombe sur une marche que la souscription accepte. Rien quand l'échéance est réglée.
	 *
	 * Le montant se lit sous les verrous que prend tout règlement de l'abonnement (`\payment\PaymentTransactionLib`) :
	 * un règlement noté depuis la lecture du refus est compté, et le lien ne demande pas une somme déjà réglée.
	 */
	private static function getCardFallbackAmount(Pass $ePass, Payment $e): float {

		\payment\Payment::model()->beginTransaction();

		try {

			PassLib::lock($ePass);
			\payment\PaymentTransactionLib::getPassSale($ePass['sale'], forUpdate: TRUE);

			self::fill($ePass);

			$ePaymentLocked = $ePass['cPayment']->find(fn(Payment $ePaymentPass) => $ePaymentPass->is($e))->first() ?? new Payment();

			$amount = 0.0;

			if($ePaymentLocked->notEmpty() and $ePaymentLocked['paid'] === FALSE) {
				$amount = round($ePass['cPayment']
					->find(fn(Payment $ePaymentPass) => $ePaymentPass['position'] <= $ePaymentLocked['position'])
					->sum('amount') - $ePass['paymentPaid'], 2);
			}

		}
		catch(\Throwable $exception) {

			// Un appelant qui attrape l'exception et continue écrirait la suite dans la transaction restée ouverte
			\payment\Payment::model()->rollBack();
			throw $exception;

		}

		\payment\Payment::model()->commit();

		return $amount;

	}

	/**
	 * Le second refus de suite de la même carte : cette échéance et la dernière tentée avant elle depuis l'accord sont
	 * refusées par la banque. Un prestataire injoignable n'est pas un refus de la carte.
	 */
	private static function isCardFailedTwice(Pass $ePass, Payment $ePayment): bool {

		if(self::isCardRefused($ePayment) === FALSE) {
			return FALSE;
		}

		$cPaymentTried = $ePass['cPayment']->find(fn(Payment $ePaymentPass) => (
			$ePaymentPass['position'] < $ePayment['position'] and
			$ePaymentPass['card'] !== NULL and
			$ePass['cardConsentAt'] !== NULL and
			$ePaymentPass['cardAt'] >= $ePass['cardConsentAt']
		));

		return (
			$cPaymentTried->notEmpty() and
			self::isCardRefused($cPaymentTried->last())
		);

	}

	public static function isCardRefused(Payment $ePayment): bool {

		return (
			$ePayment['card'] === Payment::FAILED and
			$ePayment['cardFailure'] !== Payment::UNREACHABLE
		);

	}

	/**
	 * L'e-mail d'un débit refusé, qui réserve celui du jour de l'échéance (`emailedAt`) : le client ne reçoit pas, une
	 * heure après, un e-mail qui ne parle pas du refus. Comme `emailPayment()`, l'envoi n'écrit que l'e-mail en attente.
	 */
	private static function emailCardFailed(Pass $ePass, Payment $ePayment, \payment\Link $eLink, bool $stopped, bool $retried): void {

		$emails = $ePass['customer']->getDocumentEmails(\selling\Pdf::INVOICE);

		if($emails === []) {
			return;
		}

		Payment::model()->beginTransaction();

		try {

			if(self::reserveEmail($ePayment, $retried) === FALSE) {
				Payment::model()->commit();
				return;
			}

			self::send($ePass, MailUi::getCardFailedMail($ePass, $ePayment, $eLink, $stopped), $emails);

		}
		catch(\Throwable $exception) {
			Payment::model()->rollBack();
			throw $exception;
		}

		Payment::model()->commit();

	}

	/**
	 * Le montant réglé qu'une souscription en plusieurs fois accepte : rien, la somme des échéances jusqu'à l'une d'elles,
	 * ou plus que le prix. Une échéance réglée en partie ne saurait dire laquelle des suivantes l'est. Une souscription
	 * réglée en une fois l'est pour son montant entier (`getStepsByPass()`). Les échéances se couvrent par le reçu, que les
	 * avoirs n'ont pas baissé, comme l'échéancier les lit (`fillWritten()`).
	 *
	 * Net de ce que les avoirs ont rendu, le réglé ne passe sous zéro que si l'écriture ne rend rien de plus au client
	 * (`$isRefund` faux) : un chèque revenu impayé se retire après un remboursement, et le client règle ensuite de nouveau
	 * ce qu'il doit. Le montant seul ne distingue pas ce chèque retiré d'un remboursement plus grand que ce que le client a
	 * payé. Seul l'appelant qui lit le signe des lignes le sait (`\payment\PaymentTransactionLib`), les autres jugent un
	 * remboursement.
	 */
	public static function acceptPaidAmount(\selling\Sale $eSale, float $amount, bool $isRefund = TRUE): bool {

		return self::getPaidAmountAccepted($eSale)($amount, $isRefund);

	}

	/**
	 * La garde d'`acceptPaidAmount()`, lue une fois pour plusieurs montants, où chaque appel relirait l'abonnement, la
	 * vente, ses avoirs et ses échéances. `$status` est le statut d'abonnement à juger, celui relu par défaut : la remise
	 * d'un résilié juge son réglé comme s'il était déjà remis en cours (`PassLib::fillUndoCanceled()`).
	 */
	public static function getPaidAmountAccepted(\selling\Sale $eSale, ?string $status = NULL): \Closure {

		$eSale->expects(['pass', 'priceIncludingVat']);

		// Résilié, l'abonnement n'attend plus d'échéance : le réglé ne passe pas ce qui reste dû (`getDue()`), et un
		// remboursement ne le fait pas passer sous zéro. Ce qu'un prestataire encaisse après coup reste un trop-perçu
		// (`\payment\PaymentTransactionLib::addCollection()`, `$collected`). Au-dessus de ce dû, le réglé ne monte pas,
		// mais il peut rester ce qu'il est, pour corriger la date ou le mode d'un règlement, et baisser, pour rendre une
		// partie du trop-perçu (décidé le 2026-12-23)
		// Relu sous verrou, celui que le règlement a pris avant la vente (`PassLib::lock()`) : une lecture simple
		// rendrait l'instantané de la transaction, d'avant une résiliation validée. Hors transaction, la garde est jouée
		// avant l'écriture qu'elle annonce (`\payment\PaymentTransactionLib::prepare()`, le cahier de caisse, le lien de
		// paiement, le terminal SumUp, le justificatif) et il n'y a pas de verrou à prendre. L'écriture qui la rejoue le fait
		// sous verrou (`replaceCollection()`, `addCollection()`)
		Pass::model()
			->select(['id', 'status', 'price', 'deliveries', 'offer' => ['paymentMode']])
			->whereId($eSale['pass']);

		$forUpdate = Pass::model()->inCallerTransaction();
		$ePass = $forUpdate ? Pass::model()->getForUpdate() : Pass::model()->get();

		$status ??= $ePass['status'];

		$eSaleDue = \selling\Sale::model()
			->select(['id', 'structure', 'invoice', 'priceIncludingVat'])
			->whereId($eSale)
			->get();

		// Réglé par la cagnotte, sans facture ni avoir : résilié, il ne doit plus que les parts de ses livraisons faites
		if(
			$status === Pass::CANCELED and
			$ePass['offer']->isWallet()
		) {

			$due = DeliveryLib::getCumulatedByPositions($ePass, Delivery::model()
				->wherePass($ePass)
				->whereStatus(Delivery::DONE)
				->getColumn('position'));

		} else {
			$due = self::getDue($ePass, $eSaleDue);
		}

		// Le réglé se juge net de ce que les avoirs de livraisons ont déjà rendu (`getPaid()`, `PassLib::refundOverpaid()`)
		$cSaleCredit = self::getCreditNotes($eSaleDue);
		$refunded = self::getRefundedOnCreditNotes($cSaleCredit);

		// Résilier sans livraison prise rembourse chaque acompte avant d'écrire son avoir
		// (`\selling\InvoiceLib::createDepositCreditNote()`) : ce remboursement se juge sur ce qui restera dû une fois l'avoir
		// compté. Un règlement resté sans facture laisse alors le réglé au-dessus, que `PassLib::cancel()` rend juste après
		// sur l'avoir de la vente. Un résilié n'a d'acompte sans avoir que pendant ce geste, qui les corrige tous
		$cInvoiceDeposit = ($status === Pass::CANCELED) ? PassLib::getDepositsRefunded($eSaleDue) : new \Collection();
		$paid = $cInvoiceDeposit->empty() ? 0.0 : self::getPaid($eSaleDue, $cSaleCredit);

		// Les échéances et le réglé d'un trop-perçu ne se lisent que pour un montant qui ne se juge pas sans eux, une fois
		$steps = NULL;
		$paidAboveDue = NULL;

		return function(float $amount, bool $isRefund = TRUE) use ($eSale, $status, $forUpdate, $eSaleDue, $cSaleCredit, $due, $refunded, $cInvoiceDeposit, $paid, &$steps, &$paidAboveDue): bool {

			$received = round($amount, 2);
			$amount = round($received + $refunded, 2);

			if($status === Pass::CANCELED) {

				// L'avoir baisse le dû du montant que le remboursement retire au réglé : les comparer avant suffit
				if($cInvoiceDeposit->contains(fn(\selling\Invoice $eInvoiceDeposit) => $amount === round($paid - $eInvoiceDeposit['priceIncludingVat'], 2))) {
					return ($paid >= $due);
				}

				if($amount < 0.0) {
					return ($isRefund === FALSE);
				}

				if($amount <= $due) {
					return TRUE;
				}

				// Lu avant l'écriture que la garde juge : après elle, le règlement ajouté compterait déjà dans le réglé
				$paidAboveDue ??= self::getPaid($eSaleDue, $cSaleCredit, $forUpdate);

				return ($amount <= $paidAboveDue);

			}

			// En cours, le remboursement du trop-perçu d'une livraison annulée ramène le réglé à ce qui reste dû après
			// l'avoir (`PassLib::refundOverpaid()`, `getOverpaid()`)
			if(
				$amount === 0.0 or
				($amount === $due and self::isNetOfCreditNotes($eSaleDue, $cSaleCredit->notEmpty())) or
				$amount >= round($eSale['priceIncludingVat'], 2)
			) {
				return TRUE;
			}

			if($isRefund and $amount < 0.0) {
				return FALSE;
			}

			// Le seul règlement reçu retiré ne laisse aucune échéance réglée en partie
			if($isRefund === FALSE and $received <= 0.0) {
				return TRUE;
			}

			$steps ??= self::getStepsByPass($eSale['pass']);

			return in_array($received, $steps, TRUE);

		};

	}

	/**
	 * Ce que le client doit pour l'abonnement (`getDue()`) et ce qu'il aurait payé, remboursements déduits (`getPaid()`), si
	 * sa souscription avait reçu `$amount` et que ce montant laissait un trop-perçu (`getOverpaid()`) ; vide sinon. Le
	 * montant que la garde refuse (`getPaidAmountAccepted()`) est alors trop haut, et non une échéance réglée en partie.
	 *
	 * @return array{}|array{float, float}
	 */
	public static function getOverpaidAmounts(\selling\Sale $eSale, float $amount): array {

		$eSale->expects(['pass']);

		$ePass = Pass::model()
			->select(['id', 'status', 'offer' => ['paymentMode']])
			->whereId($eSale['pass'])
			->get();

		$eSaleDue = \selling\Sale::model()
			->select(['id', 'structure', 'invoice', 'priceIncludingVat'])
			->whereId($eSale)
			->get();

		$cSaleCredit = self::getCreditNotes($eSaleDue);
		$due = self::getDue($ePass, $eSaleDue);
		$paid = round($amount + self::getRefundedOnCreditNotes($cSaleCredit), 2);

		return (self::getOverpaidFrom($ePass, $eSaleDue, $cSaleCredit, $paid, $due) > 0.0) ? [$due, $paid] : [];

	}

}
?>
