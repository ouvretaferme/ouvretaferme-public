<?php
namespace pass;

/**
 * Décor des tests d'un abonnement réglé par la cagnotte : une offre COUNT de six livraisons à 30 €, soit une part de
 * 5 € par livraison, la cagnotte du client du décor créditée au montant voulu, et la structure du décor ouverte au
 * package le temps de chaque geste, comme une route l'est (`runOpen()`).
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 */
abstract class WalletFixtureTest extends PassFixtureTest {

	const TODAY = '2026-12-05';

	protected function createWalletOffer(array $input = []): Offer {
		return $this->createOffer($input + ['type' => Offer::COUNT, 'deliveries' => 6, 'paymentMode' => Offer::WALLET]);
	}

	/** Un autre client à qui une cagnotte peut s'ouvrir. */
	protected function createCustomer(): \selling\Customer {

		$eCustomer = new \selling\Customer([
			'structure' => $this->eStructure,
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'firstName' => 'Lina',
			'lastName' => 'Roche',
			'email' => 'pass-wallet-'.uniqid().'@example.org',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		\selling\CustomerLib::create($eCustomer);

		return \selling\CustomerLib::getById($eCustomer['id']);

	}

	protected function subscribeWallet(Offer $eOffer, \selling\Customer $eCustomer = new \selling\Customer()): Pass {
		return $this->runOpen(fn() => $this->subscribe($eOffer, ['startAt' => NULL], $eCustomer));
	}

	// Le réglé de la souscription, par les règlements payés de sa vente
	protected function paid(Pass $ePass): float {

		return round(\payment\Payment::model()
			->select(['id', 'amountIncludingVat'])
			->whereSale($ePass['sale'])
			->whereStatus(\payment\Payment::PAID)
			->getCollection()
			->sum('amountIncludingVat'), 2);

	}

	protected function done(Pass $ePass, int $position): bool {
		return $this->runOpen(fn() => DeliveryLib::done($this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === $position)->first()));
	}

	protected function undo(Pass $ePass, int $position): bool {
		return $this->runOpen(fn() => DeliveryLib::undo($this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === $position)->first()));
	}

	protected function getSale(Pass $ePass): \selling\Sale {
		return \selling\SaleLib::getById($ePass['sale']['id']);
	}

}
?>
