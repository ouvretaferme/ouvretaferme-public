<?php
namespace amap;

/**
 * Ce que « Rendre » a rendu à un adhérent (`WalletLib::refund()`), une ligne par débit de sa cagnotte. Le débit dit
 * combien, quand et par quel moyen, et `overpaid` dit quelle part vient de ce que les échéances ont versé en trop.
 *
 * Sans elle, l'argent rendu ne se distingue pas de celui que la cagnotte a dépensé : le trop-versé, qui se calcule
 * depuis les échéances, resterait à rendre tant que le solde libre porte autre chose.
 */
class WalletRefundLib extends WalletRefundCrud {

	/**
	 * Le trop-versé déjà rendu à chacune de ces fiches.
	 *
	 * @return array<int, float> par identifiant de fiche, zéro compris
	 */
	public static function getOverpaidByCustomers(\Collection $cCustomer): array {

		$overpaid = array_fill_keys($cCustomer->getIds(), 0.0);

		if($overpaid === []) {
			return $overpaid;
		}

		$cWalletRefund = WalletRefund::model()
			->select([
				'overpaid',
				'wallet' => ['customer']
			])
			->join(\payment\Wallet::model(), 'm2.id = m1.wallet')
			->where('m2.customer', 'IN', $cCustomer)
			->getCollection();

		foreach($cWalletRefund as $eWalletRefund) {
			$customer = $eWalletRefund['wallet']['customer']['id'];
			$overpaid[$customer] = round($overpaid[$customer] + $eWalletRefund['overpaid'], 2);
		}

		return $overpaid;

	}

	/**
	 * Ce que les producteurs de l'AMAP ont rendu à cet adhérent depuis un an, le plus ancien en tête : l'onglet Règlements
	 * de son espace n'en garde pas davantage. Ses fiches chez eux se lisent sur ses souscriptions, terminées et
	 * résiliées comprises, qui ne quittent pas l'AMAP de sa fiche : le second adhérent d'un partage n'a rien réglé, et
	 * rien ne lui est rendu.
	 */
	public static function getForMember(\selling\Customer $eCustomer): \Collection {

		$cCustomerProducer = Subscription::model()
			->select('customerProducer')
			->whereCustomer($eCustomer)
			->getColumn('customerProducer');

		if($cCustomerProducer->empty()) {
			return new \Collection();
		}

		return WalletRefund::model()
			->select([
				'wallet' => [
					'amount',
					'customer' => ['structure' => ['name']],
					'payment' => ['paidAt', 'method' => ['fqn', 'name']]
				]
			])
			->join(\payment\Wallet::model(), 'm2.id = m1.wallet')
			->join(\payment\Payment::model(), 'm3.id = m2.payment')
			->where('m2.customer', 'IN', $cCustomerProducer)
			->where('m3.paidAt', '>=', new \DateTimeImmutable(\Clock::date())->modify('-12 months')->format('Y-m-d'))
			->sort(new \Sql('m3.paidAt, m1.id'))
			->getCollection();

	}

	/** Les lignes de cagnotte de cette fiche que « Rendre » a écrites, par identifiant. */
	public static function getWalletIds(\selling\Customer $eCustomer): array {

		return WalletRefund::model()
			->select('wallet')
			->join(\payment\Wallet::model(), 'm2.id = m1.wallet')
			->where('m2.customer', $eCustomer)
			->getColumn('wallet')
			->getIds();

	}

}
?>
