<?php
namespace pass;

/**
 * Ce que le client lit en tête de la commande de sa souscription (`selling/page/order.p.php`, /commande/{id}) : son
 * numéro de client, celui de sa fiche que la structure imprime sur ses factures, et non l'identifiant interne de la
 * fiche ; et, l'abonnement résilié, ce qu'il doit après l'avoir des livraisons retirées, comme la tête de la fiche de
 * la structure (`PaymentLib::fillSettledByPasses()`), le prix venant en précision. Sans facture, l'état du règlement se
 * juge sur ce même dû, et non sur le prix.
 *
 * La donnée se lit dans ce que la page prépare. Le rendu de l'en-tête et du montant n'est lu que pour la valeur
 * montrée, que le client lit et que la donnée seule ne prouve pas ; libellés et mise en page se jugent dans Chrome.
 *
 * Lancement : dev/test package=pass file=OrderCanceledDue
 */
class OrderCanceledDueTest extends PassFixtureTest {

	// Six livraisons à 30 €, réglées en une fois, résilié après la troisième faite : l'abonnement doit 15 €
	public function testCanceledLeadsWithDue(): void {

		$ePass = $this->subscribe($this->createOffer(), $this->getPaid(\Clock::date()));

		$cDelivery = DeliveryLib::getByPass($ePass);

		foreach([1, 2, 3] as $position) {
			$this->assertTrue(DeliveryLib::done($cDelivery->find(fn(Delivery $e) => $e['position'] === $position)->first()), 'décor : la livraison '.$position.' faite');
		}

		[$data, $html] = $this->renderOrder($ePass);

		$this->assertEquals(30.0, $data->e['priceIncludingVat'], 'témoin : la souscription vaut 30 €');
		$this->assertTrue(str_contains($this->getAmount($html), \util\TextUi::money(30.0)), 'témoin : en cours, la tête dit le prix');

		$this->assertTrue(PassLib::cancel(new Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Motif du producteur',
			'cancelEnd' => $cDelivery->find(fn(Delivery $e) => $e['position'] === 3)->first()['id'],
		])), 'décor : résilié après la 3e');

		[$data, $html] = $this->renderOrder($ePass);
		$ePassRecord = $this->runAs($this->getAdmin(), fn() => $this->getRecordData($ePass));

		$this->assertEquals(15.0, $ePassRecord['due'], 'témoin : la fiche de la structure dit 15 € dus');
		$this->assertEquals(15.0, $data->ePass['due'], 'la commande prépare le même dû');
		$this->assertTrue($data->ePass['credited'], 'et le lit après l\'avoir');

		$amount = $this->getAmount($html);

		$this->assertTrue(str_starts_with($amount, \util\TextUi::money(15.0)), 'la tête dit le dû en premier : '.$amount);
		$this->assertTrue(str_contains($amount, \util\TextUi::money(30.0)), 'puis le prix en précision');

		// Un abonnement en cours peut porter un avoir sans être résilié : la tête garde alors le prix, sans parler de
		// résiliation. Le cas se pose sur la donnée de la page, la résiliation seule retirée
		$data->ePass['canceledAt'] = NULL;

		$amountActive = $this->getAmount(new \selling\OrderUi()->displaySale($data->e, TRUE, $data->ePass));

		$this->assertTrue(str_starts_with($amountActive, \util\TextUi::money(30.0)), 'sans résiliation, la tête dit le prix : '.$amountActive);
		$this->assertFalse(str_contains($amountActive, \util\TextUi::money(15.0)), 'et pas le dû');

	}

	/**
	 * Sans facture, résilié après la troisième livraison : 15 € dus pour un prix de 30 €. La vente garde « Payé
	 * partiellement » en base une fois les 15 € réglés, et la commande dit au client qu'il n'a plus rien à régler. Ce qu'il
	 * doit encore, ce qui est à lui rendre et la commande d'un abonnement que rien ne corrige se disent comme avant.
	 */
	public function testCanceledSettled(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3], invoiced: FALSE);
		$this->pay($ePass, 10.0);

		$this->assertEquals([\selling\Sale::PARTIAL_PAID, TRUE, FALSE], $this->readStatus($ePass), 'témoin : en cours, 10 € réglés sur 30 €');

		$this->cancelDelivered($ePass, 3);

		$this->assertEquals([\selling\Sale::PARTIAL_PAID, TRUE, FALSE], $this->readStatus($ePass), 'résilié, 10 € réglés sur 15 € dus');

		$this->pay($ePass, 5.0);

		[$data, $html] = $this->renderOrder($ePass);

		$this->assertEquals([\selling\Sale::PARTIAL_PAID, TRUE], [$data->e['paymentStatus'], $data->e['invoice']->empty()], 'témoin : la vente, sans facture, garde son état');
		$this->assertEquals(s("Montant après la résiliation"), $this->getAmountLabel($html), 'la tête dit ce qui est dû');
		$this->assertTrue(str_starts_with($this->getAmount($html), \util\TextUi::money(15.0)), 'soit 15 €');
		$this->assertEquals([\selling\Sale::SETTLED, FALSE, TRUE], $this->readStatus($ePass), 'et le règlement, qu\'il n\'y a plus rien à régler');

		$ePassOverpaid = $this->subscribe($this->createOffer(), ['payments' => 3], invoiced: FALSE);
		$this->pay($ePassOverpaid, 20.0);
		$this->cancelDelivered($ePassOverpaid, 3);

		$this->assertEquals([\selling\Sale::OVERPAID, FALSE, FALSE], $this->readStatus($ePassOverpaid), 'résilié, 20 € réglés sur 15 € dus');

		$ePassPaid = $this->subscribe($this->createOffer(), invoiced: FALSE);
		$this->pay($ePassPaid, 30.0);

		$this->assertEquals([\selling\Sale::PAID, FALSE, FALSE], $this->readStatus($ePassPaid), 'en cours, réglé en entier : l\'état de la vente');

	}

	/**
	 * Jamais réglé et résilié avant sa 1re livraison : la vente est annulée, sans avoir. Un lien de paiement réglé ensuite
	 * est tout entier à rendre, et la commande le dit en trop-perçu, comme la fiche.
	 */
	public function testCanceledSalePaid(): void {

		$ePass = $this->subscribe($this->createOffer(), invoiced: FALSE);

		$this->assertTrue(PassLib::cancel(new Pass(['id' => $ePass['id'], 'canceledReason' => NULL, 'cancelEnd' => 0])), 'décor : résilié avant toute livraison');
		$this->assertEquals(\selling\Sale::CANCELED, \selling\SaleLib::getById($ePass['sale']['id'])['preparationStatus'], 'témoin : la vente est annulée');

		$this->pay($ePass, 30.0, collected: TRUE);

		[$data] = $this->renderOrder($ePass);

		$this->assertEquals(\selling\Sale::PAID, $data->e['paymentStatus'], 'témoin : la vente se dit payée en base');
		$this->assertEquals(30.0, $this->runAs($this->getAdmin(), fn() => $this->getRecordData($ePass))['overpaid'], 'témoin : la fiche dit 30 € à rendre');
		$this->assertEquals([\selling\Sale::OVERPAID, FALSE, FALSE], $this->readStatus($ePass), 'la commande dit le trop-perçu');

	}

	// Résilié avant sa 1re livraison, l'abonnement ne doit plus rien : la tête nomme ce montant pour ne pas contredire le
	// total des articles commandés, la commande dit le jour de la résiliation, et les six livraisons annulées s'accordent
	public function testCanceledBeforeDeliveries(): void {

		$ePass = $this->subscribe($this->createOffer(), $this->getPaid(\Clock::date()));

		[$data, $html] = $this->renderOrder($ePass);

		$this->assertEquals(s("Montant"), $this->getAmountLabel($html), 'témoin : en cours, la tête dit le montant');
		$this->assertEquals('', PassUi::getCustomerCanceled($data->ePass, TRUE), 'témoin : en cours, rien à dire de la résiliation');

		$this->assertTrue(PassLib::cancel(new Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Motif du producteur',
			'cancelEnd' => 0,
		])), 'décor : résilié avant toute livraison');

		[$data, $html] = $this->renderOrder($ePass);

		$this->assertEquals(Pass::CANCELED, $data->ePass['status'], 'témoin : l\'abonnement est terminé');
		$this->assertEquals([0.0, 30.0], [$data->ePass['due'], $data->e['priceIncludingVat']], 'témoin : plus rien de dû sur un prix de 30 €');

		$this->assertEquals(s("Montant après la résiliation"), $this->getAmountLabel($html), 'la tête dit que son montant suit la résiliation');
		$this->assertTrue(str_starts_with($this->getAmount($html), \util\TextUi::money(0.0)), 'et le dû en premier');

		$canceled = strip_tags(PassUi::getCustomerCanceled($data->ePass, TRUE));
		$this->assertTrue(str_contains($canceled, s("Résilié le {value}", \util\DateUi::numeric(substr($data->ePass['canceledAt'], 0, 10), \util\DateUi::DATE))), 'la commande dit le jour de la résiliation : '.$canceled);

		$deliveries = strip_tags($this->runAs($this->getUser(), fn() => new PassUi()->getDeliveries($data->ePass, $data->calendar, canWrite: FALSE, customer: TRUE)));
		$this->assertTrue(str_contains($deliveries, p("Annulée", "Annulées", 6).p("{value} livraison", "{value} livraisons", 6)), 'les six annulées, au pluriel : '.$deliveries);

	}

	// Le numéro de la fiche client, encodé, et aucune rangée quand la fiche n'en a pas
	public function testCustomerNumber(): void {

		$ePass = $this->subscribe($this->createOffer(), $this->getPaid(\Clock::date()));

		$eCustomer = $this->getCustomer();

		// Écriture directe : le numéro se calcule à la création de la fiche ; le décor veut un numéro qui se distingue de
		// l'identifiant et porte un caractère à encoder
		\selling\Customer::model()->update($eCustomer, ['number' => 'C<7>']);

		[$data] = $this->renderOrder($ePass);

		$this->assertEquals('C<7>', $data->e['customer']['number'], 'la commande prépare le numéro de la fiche');

		$header = new \selling\OrderUi()->getStructureHeader($data->eStructure, $data->e['customer']);

		$this->assertTrue(str_contains($header, '<dd>'.encode('C<7>').'</dd>'), 'l\'en-tête montre ce numéro, encodé');
		$this->assertFalse(str_contains($header, '<dd>'.$eCustomer['id'].'</dd>'), 'et non l\'identifiant interne');

		$data->e['customer']['number'] = NULL;

		$headerEmpty = new \selling\OrderUi()->getStructureHeader($data->eStructure, $data->e['customer']);

		$this->assertTrue(str_contains($headerEmpty, encode($data->e['customer']->getName())), 'témoin : sans numéro, l\'en-tête nomme le compte');
		$this->assertFalse(str_contains($headerEmpty, s("Numéro de client")), 'sans numéro, pas de rangée');

	}

	// Un règlement noté sur la souscription, ou encaissé de lui-même par le prestataire (`$collected`), l'abonnement résilié
	private function pay(Pass $ePass, float $amount, bool $collected = FALSE): void {

		\payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($ePass['sale']['id']), new \Collection([
			new \payment\Payment([
				'structure' => $this->eStructure,
				'method' => $this->getTransfer(),
				'amountIncludingVat' => $amount,
				'status' => \payment\Payment::PAID,
				'paidAt' => \Clock::date(),
			])
		]), $collected);

	}

	/**
	 * L'état de règlement que la commande retient, puis si elle dit « Payé partiellement » et « Rien à régler ».
	 *
	 * @return array{0: ?string, 1: bool, 2: bool}
	 */
	private function readStatus(Pass $ePass): array {

		[$data, $html] = $this->renderOrder($ePass);

		return [
			$data->e->getPaymentStatusShown(),
			str_contains($html, \selling\SaleUi::p('paymentStatus')->values[\selling\Sale::PARTIAL_PAID]),
			str_contains($html, s("Rien à régler"))
		];

	}

	// Le contenu de la rangée « Montant », la première de la commande
	private function getAmount(string $html): string {

		if(preg_match('/<div class="util-record-value">(.*?)<\/div><\/li>/s', $html, $match) !== 1) {
			$this->assertTrue(FALSE, 'la commande n\'a pas de rangée Montant');
			return '';
		}

		return trim(strip_tags($match[1]));

	}

	// Le libellé de la rangée « Montant »
	private function getAmountLabel(string $html): string {

		if(preg_match('/<div class="util-record-label">(.*?)<\/div>/s', $html, $match) !== 1) {
			$this->assertTrue(FALSE, 'la commande n\'a pas de rangée Montant');
			return '';
		}

		return trim(strip_tags($match[1]));

	}

	/**
	 * La commande de la souscription, rendue par sa page pour le client du décor : les données de la vue et le rendu de
	 * la commande seule, sans l'en-tête de la structure.
	 *
	 * @return array{0: \stdClass, 1: string}
	 */
	private function renderOrder(Pass $ePass): array {

		return $this->runAs($this->getUser(), function() use($ePass) {
			[$data] = $this->renderView('selling/order', '/commande/{id}', ['id' => (string)$ePass['sale']['id']]);
			return [$data, new \selling\OrderUi()->displaySale($data->e, TRUE, $data->ePass)];
		});

	}

	private function runAs(\user\User $eUser, \Closure $run): mixed {

		$eUserOnline = \user\ConnectionLib::getOnline();

		try {
			\user\ConnectionLib::setOnline($eUser);
			return $run();
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
		}

	}

}
?>
