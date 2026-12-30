<?php
namespace pass;

/**
 * La liste « Livraisons » de la fiche d'un abonnement (`PassUi::getRecordDeliveries()`) : à la suite et par date, faites,
 * annulées et à venir. Une offre à dates a une ligne par livraison, un nombre de livraisons une seule pour celles à venir,
 * qui n'ont pas de date. Une annulée n'a pas de rang et ne compte pas dans celui des autres. La colonne de la vente n'y est
 * que si une livraison en a une. La commande du client garde sa rangée « À livrer » (`PassUi::getCountDeliveries()`) et son
 * calendrier.
 *
 * Une livraison restée sur une date fermée se lit dans `DeliveryClosedDate`.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : php framework/lime.php -e dev dev/test package=pass file=PassDeliveriesSection
 */
class PassDeliveriesSectionTest extends PassFixtureTest {

	const TODAY = '2026-11-29';

	// Quatre livraisons sans date : une seule ligne les nomme toutes, et son geste marque la première
	public function testCountUntouched(): void {

		$ePass = $this->subscribeCount();
		$body = $this->renderRecordHead($ePass)[1];

		$this->assertEquals(['À la demande 1re à 4e livraison Marquer livrée'], $this->readRecordRows($body, 'deliveries'), 'une seule ligne pour les quatre');
		$this->assertTrue(str_contains($this->getRecordRows($body, 'deliveries')[0] ?? '', 'post-id="'.$this->getDeliveryAtPosition($ePass, 1)['id'].'"'), 'dont le geste marque la première');

	}

	// La 1re livrée et la 2e annulée : l'annulée n'a pas de rang, et sans elle les deux qui restent sont la 2e et la 3e. La
	// rangée compte chaque état, et l'avoir de l'annulée se lit avec les pièces
	public function testCountDoneAndCanceled(): void {

		$ePass = $this->subscribeCount();

		$this->assertTrue(DeliveryLib::done($this->getDeliveryAtPosition($ePass, 1)), 'décor : la 1re livrée');
		$this->assertTrue(DeliveryLib::cancel(DeliveryLib::getById($this->getDeliveryAtPosition($ePass, 2)['id'])), 'décor : la 2e annulée');

		$body = $this->renderRecordHead($ePass)[1];

		$eSaleCredit = \selling\Sale::model()
			->select(['id', 'document'])
			->whereDuplicateOf($ePass['sale'])
			->get();
		$eSaleDelivery = \selling\SaleLib::getById($this->getDeliveryAtPosition($ePass, 1)['sale']['id']);

		$this->assertEquals([
			'Dimanche 29 novembre livrée 1re livraison Vente n°'.$eSaleDelivery['document'].' Corriger',
			'À la demande annulée',
			'À la demande 2e à 3e livraison Marquer livrée',
		], $this->readRecordRows($body, 'deliveries'), 'une ligne par livraison faite ou annulée, une seule pour les deux qui restent');
		$this->assertEquals('2 à livrer 1 livrée, 1 annulée', $this->readRecordItem($body, s("Livraisons")), 'la rangée compte chaque état');
		$this->assertTrue(str_contains($this->getRecordItems($body)[s("Documents")] ?? '', 'href="'.\selling\SaleUi::url($eSaleCredit).'"'), 'l\'avoir est avec les pièces');

	}

	/**
	 * Cinq livraisons, la 1re et la 3e faites, la 2e annulée : la liste suit les dates, et non les états. Une annulée n'a ni
	 * lien vers sa date, ni geste.
	 */
	public function testDatesInOrder(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribe($this->createOffer(['deliveries' => 5]), $this->getPaid(self::TODAY));

		$this->assertTrue(DeliveryLib::cancel(DeliveryLib::getById($this->getDeliveryAtPosition($ePass, 2)['id'])), 'décor : la 2e annulée');

		$this->setClock($this->getDeliveryAtPosition($ePass, 3)['date']);

		$this->assertTrue(DeliveryLib::done($this->getDeliveryAtPosition($ePass, 1)), 'décor : la 1re faite');
		$this->assertTrue(DeliveryLib::done($this->getDeliveryAtPosition($ePass, 3)), 'décor : la 3e faite');

		$rows = $this->getRecordRows($this->renderRecordHead($ePass)[1], 'deliveries');
		$states = array_map(fn(string $row) => preg_match('/<span class="color-muted">([^<]*)<\/span>/', $row, $state) === 1 ? $state[1] : '', $rows);

		$this->assertEquals([s("livrée"), s("annulée"), s("livrée"), '', ''], $states, 'par date');
		$this->assertEquals([TRUE, FALSE, TRUE, TRUE, TRUE], array_map(fn(string $row) => str_contains($row, '/livraisons/'), $rows), 'l\'annulée n\'ouvre pas la page de sa date');
		$this->assertFalse(str_contains($rows[1] ?? '', 'btn'), 'et n\'a pas de geste');

	}

	// Une offre à dates liste chacune de ses livraisons, qui mène à la page de sa date. Aucune n'a de vente, ni la liste de
	// colonne pour elle : la 1re livrée, elle parait
	public function testDatesListed(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribe($this->createOffer(['deliveries' => 3]), $this->getPaid(self::TODAY));
		$body = $this->renderRecordHead($ePass)[1];

		$dates = array_values($this->getDeliveries($ePass)->getColumn('date'));

		$this->assertEquals([
			mb_ucfirst(PassUi::getDate($dates[0])).' 1re livraison',
			mb_ucfirst(PassUi::getDate($dates[1])).' 2e livraison',
			mb_ucfirst(PassUi::getDate($dates[2])).' 3e livraison',
		], $this->readRecordRows($body, 'deliveries'), 'une ligne par livraison, avec son rang et sa date');
		$this->assertTrue(str_contains($this->getRecordRows($body, 'deliveries')[1] ?? '', 'href="'.DeliveryUi::urlDate($this->eStructure, $dates[1]).'"'), 'chacune mène à la page de sa date');
		$this->assertEquals([FALSE, TRUE], $this->readSaleColumn($body), 'aucune vente, aucune colonne');

		$this->setClock($dates[0]);
		$this->assertTrue(DeliveryLib::done($this->getDeliveryAtPosition($ePass, 1)), 'décor : la 1re livrée');

		$this->assertEquals([TRUE, FALSE], $this->readSaleColumn($this->renderRecordHead($ePass)[1]), 'une vente, la colonne');

	}

	/**
	 * Le producteur n'a plus le calendrier de l'abonnement sur sa fiche, et le client garde le sien sur sa commande.
	 */
	public function testCalendarOfCustomerOnly(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribe($this->createOffer(['deliveries' => 3]), $this->getPaid(self::TODAY));

		$this->assertTrue(str_contains($this->renderCustomerOrder($ePass), 'util-calendar'), 'témoin : le calendrier de la commande du client');
		$this->assertFalse(str_contains($this->renderRecordHead($ePass)[1], 'util-calendar'), 'aucun sur la fiche');

	}

	// Le client lit sur sa commande le nombre à livrer de son carnet, dans la rangée « À livrer »
	public function testCustomerKeepsToDeliver(): void {

		$this->assertTrue(str_contains($this->renderCustomerOrder($this->subscribeCount()), 'À livrer'), 'la rangée « À livrer »');

	}

	// La commande de la souscription, lue par son client
	private function renderCustomerOrder(Pass $ePass): string {

		$eUserOnline = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($this->getUser());

		try {
			return $this->renderView('selling/order', '/commande/{id}', ['id' => (string)$ePass['sale']['id']])[1];
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
		}

	}

	private function subscribeCount(): Pass {

		$this->setClock(self::TODAY);

		return $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 4]), ['startAt' => NULL] + $this->getPaid(self::TODAY));

	}

	private function getDeliveryAtPosition(Pass $ePass, int $position): Delivery {
		return $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === $position)->first();
	}

	// Si la liste a la colonne des ventes, puis si elle prend les pistes sans elle
	private function readSaleColumn(string $body): array {

		$list = strstr($body, 'pass-record-deliveries') ?: '';

		$this->assertDecorPresent($list !== '', 'la liste des livraisons');

		return [
			str_contains($list, '<div>'.s("Vente").'</div>'),
			str_contains($list, 'pass-record-deliveries-unsold'),
		];

	}

}
?>
