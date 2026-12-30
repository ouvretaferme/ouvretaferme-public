<?php
namespace pass;

class PaymentObserverLib {

	/**
	 * Un crédit de cagnotte rattrape les parts des livraisons faites que le solde n'avait pas couvertes, sur chaque
	 * abonnement du client réglé par la cagnotte (`PassLib::debitWallet()`), une fois le crédit validé.
	 *
	 * Le geste qui crédite a pu lire avant de tenir la fiche du client : dans sa transaction, le réglé de la vente
	 * oublierait un règlement validé depuis cette lecture. Chaque débit a donc la sienne, qui commence par la fiche. Les
	 * crédits d'un même client dans une transaction se rattrapent en une fois, sur le solde qu'elle laisse. L'AMAP, qui
	 * règle ses ventes dans la transaction du crédit, passe toujours avant les parts, et elles laissent ce que son
	 * échéancier retient (`\payment\WalletLib::getReserved()`).
	 *
	 * Compte sur un seul serveur pour la base commune et celle de la structure, donc sur une seule transaction : ce que le
	 * geste a écrit en comptabilité est validé avec le crédit, et un débit qui échoue ne le défait pas. Sur deux serveurs,
	 * il faudrait attendre les deux validations, comme `\payment\LinkLib::deleteOverpaidByElement()`.
	 *
	 * Seul un crédit compte. Le débit d'une part n'y repasse pas : il écrit par `\payment\WalletLib::createFromPayment()`,
	 * qui ne notifie pas. L'erreur d'un débit ne remonte pas, le crédit étant validé : le geste refait créditerait deux fois.
	 * La part reste due, et la passe du matin la reprend, chaque jour (`PaymentLib::resumeWallet()`).
	 */
	public static function walletCreated(\payment\Wallet $eWallet): void {

		if(
			$eWallet['amount'] <= 0.0 or
			PassSetting::isActive($eWallet['structure']) === FALSE
		) {
			return;
		}

		$eCustomer = $eWallet['customer'];

		Pass::model()->afterCommit('pass-wallet-'.$eCustomer['id'], function() use($eCustomer): void {

			PassLib::runIsolated('Wallet parts of customer #'.$eCustomer['id'], 'not settled', function() use($eCustomer): void {

				// Clos ou résilié, un abonnement peut encore devoir les parts de livraisons faites : seules celles-là se débitent
				// (`PassLib::debitWallet()`), une livraison annulée n'en ayant pas
				$cPass = Pass::model()
					->select(['id', 'customer'])
					->join(Offer::model(), 'm1.offer = m2.id')
					->where('m1.customer', $eCustomer)
					->where('m2.paymentMode', Offer::WALLET)
					->sort(['m1.id' => SORT_ASC])
					->getCollection();

				PassLib::debitWalletCollection($cPass);

			});

		});

	}

}
?>
