<?php
namespace amap;

/**
 * Ce qu'un adhérent doit encore à ses producteurs, tous contrats réunis. La tuile Règlements du tableau de
 * bord et l'onglet du même nom le lisent ici, pour dire la même somme. Seuls comptent les contrats dont il
 * est le titulaire, en cours ou terminés avec un reste : le second adhérent d'un partage ne règle rien.
 *
 * Est dû, à sa date :
 * - sous l'échéancier, chaque échéance ni réglée ni couverte par un chèque reçu
 *   (`SubscriptionPayment::isRemaining()`) ;
 * - à chaque distribution, une vente livrée et pas soldée, et celle de la prochaine distribution, née ou
 *   non (`SaleLib::getPlannedBySubscriptions()`), à la date de sa distribution, celle d'un panier reporté
 *   comprise ;
 * - sur facture, une facture émise et pas soldée, à son échéance, même quand elle porte une vente à venir.
 *
 * La cagnotte à recharger garde sa carte (`WalletLib::getForHome()`), et la cotisation son onglet. Le pendant
 * du producteur est `SubscriptionPaymentLib::getDueByProducer()`.
 */
class PaymentDueLib {

	/** Les souscriptions que cet adhérent règle, parmi celles qu'il tient ou partage. */
	public static function getSettled(\Collection $cSubscription, \selling\Customer $eCustomer): \Collection {

		return $cSubscription->find(fn(Subscription $eSubscription) => (
			$eSubscription->isEngaged() and
			$eSubscription['customer']->is($eCustomer)
		));

	}

	/**
	 * Les échéances de l'échéancier que l'onglet liste (`SubscriptionPaymentLib::getDueBySubscriptions()`) :
	 * toutes sur un contrat en cours, celles qui restent à régler sur un contrat terminé ou résilié, et celles dont le
	 * chèque est à remplacer ou à rendre, réglées à un autre moyen comprises.
	 */
	public static function getScheduled(\Collection $cSubscription): \Collection {

		return SubscriptionPaymentLib::getDueBySubscriptions($cSubscription)->find(fn(SubscriptionPayment $eSubscriptionPayment) => (
			$eSubscriptionPayment->isRemaining() or
			$eSubscriptionPayment->isCheckExceeding() or
			$eSubscriptionPayment->isCheckKept() or
			SubscriptionLib::isRunning($eSubscriptionPayment['subscription'])
		));

	}

	/**
	 * Les ventes et les factures que ces souscriptions doivent encore, dans l'ordre des dates. Une ligne par
	 * facture, et une par producteur et par date de distribution, une vente réunissant les contrats d'un même
	 * producteur. Chacune avec `date`, `amount`, `cSubscription`, les souscriptions qu'elle règle, et
	 * `eInvoice`, vide pour une vente.
	 *
	 * `amount` est la part de ces souscriptions dans ce qui reste dû, celle que le producteur lit dans son
	 * onglet Règlements. Une vente ou une facture peut porter un contrat réglé par un échéancier, que
	 * l'adhérent paie à part, et des achats faits hors de l'AMAP : ni l'un ni les autres n'y entrent. Un
	 * contrat réglé par la cagnotte n'y entre que par une facture émise, qu'elle ne débite plus (décision du
	 * 2026-12-22).
	 *
	 * @return list<array{date: string, amount: float, cSubscription: \Collection, eInvoice: \selling\Invoice}>
	 */
	public static function getPieces(\Collection $cSubscription): array {

		$pieces = [];

		// `$part` nomme la part ajoutée : celle d'une vente à venir se rend entière pour chacune de ses souscriptions, et ne se compte qu'une fois.
		$add = function(string $key, string $part, string $date, float $amount, Subscription $eSubscription, \selling\Invoice $eInvoice) use (&$pieces): void {

			$pieces[$key] ??= ['date' => $date, 'amounts' => [], 'subscriptions' => [], 'eInvoice' => $eInvoice];
			$pieces[$key]['amounts'][$part] = $amount;
			$pieces[$key]['subscriptions'][$eSubscription['id']] = TRUE;

		};

		foreach(self::getOwed($cSubscription) as ['eItem' => $eItem, 'eSubscription' => $eSubscription, 'eInvoice' => $eInvoice, 'date' => $date]) {
			$add($eInvoice->empty() ? self::getSaleKey($eSubscription, $date) : 'invoice-'.$eInvoice['id'], 'item-'.$eItem['id'], $date, $eItem['owed'], $eSubscription, $eInvoice);
		}

		$cSubscriptionSale = $cSubscription->find(fn(Subscription $eSubscription) => SubscriptionLib::getPaymentMode($eSubscription)[0] === Contract::SALE);

		SubscriptionDistributionLib::fillSubscriptionsNextDistribution($cSubscriptionSale);

		$cSubscriptionNext = $cSubscriptionSale->find(fn(Subscription $eSubscription) => $eSubscription['eDistributionNext']->notEmpty());

		foreach(SaleLib::getNextSalesBySubscriptions($cSubscriptionNext) as ['eSale' => $eSale, 'cSubscription' => $cSubscriptionBySale, 'amount' => $amount]) {

			foreach($cSubscriptionBySale as $eSubscription) {
				$date = $eSubscription['eDistributionNext']['shopDate']['deliveryDate'];
				$add(self::getSaleKey($eSubscription, $date), 'sale-'.$eSale['id'], $date, $amount, $eSubscription, new \selling\Invoice());
			}

		}

		$cDistribution = new \Collection();

		foreach($cSubscriptionNext as $eSubscription) {
			$cDistribution[$eSubscription['eDistributionNext']['id']] = $eSubscription['eDistributionNext'];
		}

		$planned = SaleLib::getPlannedBySubscriptions($cSubscriptionNext, $cDistribution);

		foreach($cSubscriptionNext as $eSubscription) {

			$eDistribution = $eSubscription['eDistributionNext'];

			if(isset($planned[$eDistribution['id']][$eSubscription['id']])) {
				$date = $eDistribution['shopDate']['deliveryDate'];
				$add(self::getSaleKey($eSubscription, $date), 'subscription-'.$eSubscription['id'], $date, $planned[$eDistribution['id']][$eSubscription['id']], $eSubscription, new \selling\Invoice());
			}

		}

		$due = [];

		foreach($pieces as ['date' => $date, 'amounts' => $amounts, 'subscriptions' => $subscriptions, 'eInvoice' => $eInvoice]) {

			$amount = round(SubscriptionLib::getAmountSum(...array_values($amounts)), 2);

			if($amount > 0.0) {
				$due[] = [
					'date' => $date,
					'amount' => $amount,
					// Dans l'ordre reçu : la vente créée ne change pas celui des contrats qu'elle réunit.
					'cSubscription' => $cSubscription->find(fn(Subscription $eSubscription) => isset($subscriptions[$eSubscription['id']]), clone: FALSE),
					'eInvoice' => $eInvoice
				];
			}

		}

		usort($due, fn(array $piece1, array $piece2) => $piece1['date'] <=> $piece2['date']);

		return $due;

	}

	/**
	 * Ce qui est en retard sur chacune de ces souscriptions, posé dans `late` : `amount`, ce qui reste à régler sur les
	 * dates passées, et `since`, la plus ancienne. `NULL` quand rien n'est en retard, et pour une souscription qu'un autre
	 * adhérent règle. Leur somme est posée dans `late` sur la fiche de l'adhérent. Ce sont les échéances et les pièces de
	 * son onglet Règlements, où un chèque reçu ne demande plus rien : la fiche du bureau dit la même somme que lui.
	 */
	public static function fillLate(\Collection $cSubscription, \selling\Customer $eCustomer): void {

		$cSubscriptionSettled = self::getSettled($cSubscription, $eCustomer);
		$today = \Clock::date();
		$amounts = [];
		$total = [];

		foreach(self::getScheduled($cSubscriptionSettled) as $eSubscriptionPayment) {
			if($eSubscriptionPayment->isLate()) {
				$amounts[$eSubscriptionPayment['subscription']['id']][$eSubscriptionPayment['dueAt']][] = $eSubscriptionPayment['amount'];
			}
		}

		foreach(self::getOwed($cSubscriptionSettled) as ['eItem' => $eItem, 'eSubscription' => $eSubscription, 'date' => $date]) {
			if($date < $today) {
				$amounts[$eSubscription['id']][$date][] = $eItem['owed'];
			}
		}

		foreach($cSubscription as $eSubscription) {

			$amountsByDate = $amounts[$eSubscription['id']] ?? [];
			$amount = round(SubscriptionLib::getAmountSum(...array_merge(...array_values($amountsByDate))), 2);

			$eSubscription['late'] = NULL;

			if($amount > 0.0) {

				$since = min(array_keys($amountsByDate));

				$eSubscription['late'] = [
					'amount' => $amount,
					'since' => $since,
					'withYear' => DistributionLib::isOutsideYear($since, $today)
				];

			}

			$total[] = $eSubscription['late']['amount'] ?? 0.0;

		}

		$eCustomer['late'] = round(SubscriptionLib::getAmountSum(...$total), 2);

	}

	/**
	 * Les lignes livrées ou facturées que ces souscriptions doivent encore, chacune avec le jour où elle est due :
	 * l'échéance de sa facture, vide sur une vente, sinon le jour de sa distribution.
	 *
	 * @return list<array{eItem: \selling\Item, eSubscription: Subscription, eInvoice: \selling\Invoice, date: string}>
	 */
	private static function getOwed(\Collection $cSubscription): array {

		$owed = [];

		foreach(SaleLib::getOwedBySubscriptions($cSubscription, untilToday: FALSE) as $eItem) {

			// La pièce n'est pas à régler, ou aucune facture émise ne la porte encore.
			if($eItem['owed'] === NULL) {
				continue;
			}

			$eInvoice = ($eItem['ePayer'] instanceof \selling\Invoice) ? $eItem['ePayer'] : new \selling\Invoice();

			$owed[] = [
				'eItem' => $eItem,
				'eSubscription' => $cSubscription[$eItem['subscription']['id']],
				'eInvoice' => $eInvoice,
				'date' => $eInvoice->empty() ? $eItem['ePayer']['shopDate']['deliveryDate'] : ($eInvoice['dueDate'] ?? $eInvoice['date'])
			];

		}

		return $owed;

	}

	private static function getSaleKey(Subscription $eSubscription, string $date): string {

		return 'sale-'.$eSubscription['customerProducer']['id'].'-'.$date;

	}

	/**
	 * Ce que la tuile Règlements du tableau de bord dit de ces échéances et de ces pièces : le retard, somme de
	 * ce qui est passé et date du plus ancien, sinon la prochaine date et sa somme, puis les deux dates qui
	 * suivent (`amountsAfter`, par date). `state` vaut `late`, `next` ou `none`. `withYear` et `datesWithYear`, parmi
	 * ces deux dates, disent lesquelles s'écrivent avec leur année (`DistributionLib::isOutsideYear()`).
	 *
	 * @param list<array{date: string, amount: float}> $pieces celles de `getPieces()`
	 */
	public static function getHome(\Collection $cSubscriptionPayment, array $pieces): array {

		$amounts = [];

		foreach($cSubscriptionPayment as $eSubscriptionPayment) {
			if($eSubscriptionPayment->isRemaining()) {
				$amounts[$eSubscriptionPayment['dueAt']][] = $eSubscriptionPayment['amount'];
			}
		}

		foreach($pieces as ['date' => $date, 'amount' => $amount]) {
			$amounts[$date][] = $amount;
		}

		ksort($amounts);

		$amounts = array_map(fn(array $amountsByDate) => round(SubscriptionLib::getAmountSum(...$amountsByDate), 2), $amounts);

		$amountsLate = array_filter($amounts, fn(string $date) => $date < \Clock::date(), ARRAY_FILTER_USE_KEY);
		$amountsUpcoming = array_diff_key($amounts, $amountsLate);
		$datesWithYear = array_values(array_filter(array_keys($amountsUpcoming), fn(string $date) => DistributionLib::isOutsideYear($date, \Clock::date())));

		if($amountsLate !== []) {

			return [
				'state' => 'late',
				'amount' => round(SubscriptionLib::getAmountSum(...array_values($amountsLate)), 2),
				'date' => array_key_first($amountsLate),
				'withYear' => DistributionLib::isOutsideYear(array_key_first($amountsLate), \Clock::date()),
				'amountsAfter' => array_slice($amountsUpcoming, 0, 2),
				'datesWithYear' => $datesWithYear
			];

		}

		if($amountsUpcoming !== []) {

			$date = array_key_first($amountsUpcoming);

			return [
				'state' => 'next',
				'amount' => $amountsUpcoming[$date],
				'date' => $date,
				'withYear' => in_array($date, $datesWithYear, TRUE),
				'amountsAfter' => array_slice($amountsUpcoming, 1, 2),
				'datesWithYear' => $datesWithYear
			];

		}

		return [
			'state' => 'none',
			'amount' => 0.0,
			'date' => NULL,
			'amountsAfter' => []
		];

	}

}
?>
