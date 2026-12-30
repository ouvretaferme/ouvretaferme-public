<?php
namespace pass;

/**
 * Le montant de chaque date de l'onglet « Livraisons » (`DeliveryLib::getTurnovers()`), toutes taxes comprises :
 *
 * - une livraison y vaut sa part dans le prix de l'abonnement, la dernière portant le centime d'un prix qui ne se divise pas ;
 * - il ne bouge pas quand la vente d'une livraison est créée d'avance, puis livrée, et c'est elle qui dit le montant ;
 * - une livraison annulée n'y est pas, ni celle restée sur une date que son offre a fermée, avec ou sans vente ; une date où il
 *   ne reste que de celles-là n'a pas de montant ;
 * - deux requêtes, quel que soit le nombre de dates et d'abonnés.
 *
 * Les livraisons d'une autre structure sont dans `ConsoleReads`, ce que la ligne d'une date dit d'autre dans `ConsoleDates`.
 *
 * Les abonnés souscrivent le dimanche 29 novembre 2026, l'horloge y reste.
 *
 * Lancement : dev/test package=pass file=ConsoleTurnover
 */
class ConsoleTurnoverTest extends DeliveryDateFixtureTest {

	const TODAY = '2026-11-29';

	const DATES = ['2026-12-03', '2026-12-10', '2026-12-17'];

	/** 100 € en trois livraisons, deux abonnés : 33,33 € deux fois, puis 33,34 €. */
	public function testShares(): void {

		$this->subscribeDates(100.0, self::DATES, 'Rose');
		$this->subscribeDates(100.0, self::DATES, 'Luc');

		$this->assertTurnovers([66.66, 66.66, 66.68], 'la dernière date porte le centime de chacun');

	}

	/** Les deux abonnés de 100 €, au 17 décembre : les ventes créées d'avance, puis celle de Rose livrée. */
	public function testSaleKeepsAmount(): void {

		$ePass = $this->subscribeDates(100.0, self::DATES, 'Rose');
		$this->subscribeDates(100.0, self::DATES, 'Luc');

		$expected = [66.66, 66.66, 66.68];

		$this->assertTurnovers($expected, 'témoin : avant toute vente');

		$this->assertEquals(2, DeliveryLib::createSales($this->eStructure, '2026-12-17'), 'décor : une vente pour chacun');
		$this->assertTurnovers($expected, 'les ventes créées d\'avance');

		$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($ePass, '2026-12-17')), 'décor : Rose livrée');
		$this->assertTurnovers($expected, 'Rose livrée, Luc à livrer');

	}

	/** La vente de Rose, à 9,99 €, quand sa part de l'abonnement est de 10 €. */
	public function testSaleSaysAmount(): void {

		$ePass = $this->subscribeDates(30.0, self::DATES, 'Rose');

		$this->assertEquals(1, DeliveryLib::createSales($this->eStructure, '2026-12-03'), 'décor : la vente du 3');

		// Sans SaleLib : une vente créée quand les parts s'arrondissaient produit par produit garde son montant, qu'aucune route
		// n'écrit plus
		\selling\Sale::model()->update($this->getDeliveryAt($ePass, '2026-12-03')['sale'], ['priceIncludingVat' => 9.99]);

		$this->assertTurnovers([9.99, 10.0, 10.0], 'le client paie ce que dit sa vente');

	}

	/** Rose et Luc à 10 € la livraison, leurs ventes du 3 créées. Rose annule celles du 3 et du 10. */
	public function testCanceled(): void {

		$ePass = $this->subscribeDates(30.0, self::DATES, 'Rose');
		$this->subscribeDates(30.0, self::DATES, 'Luc');

		$this->assertEquals(2, DeliveryLib::createSales($this->eStructure, '2026-12-03'), 'décor : les ventes du 3');
		$this->assertTurnovers([20.0, 20.0, 20.0], 'témoin : les deux partout');

		foreach(['2026-12-03', '2026-12-10'] as $date) {
			$eDelivery = $this->getDeliveryAt($ePass, $date);
			$this->assertTrue($this->runOpen(fn() => DeliveryLib::cancel(DeliveryLib::getById($eDelivery['id']))), 'décor : celle du '.$date.' annulée');
		}

		$this->assertTurnovers([10.0, 10.0, 20.0], 'sans celles de Rose, avec ou sans vente');

	}

	/**
	 * L'offre de Rose et d'Ana ferme les trois dates, où leurs livraisons de 10 € restent, celle d'Ana du 10 livrée avant. Luc,
	 * d'une autre offre, attend 20 € le 3 et le 10. Les ventes du 3 sont créées avant la fermeture.
	 */
	public function testClosedDate(): void {

		$ePass = $this->subscribeDates(30.0, self::DATES, 'Rose');
		$ePassDone = $this->subscribe($this->loadOffer($ePass['offer']), $this->getPaid(self::TODAY), $this->createCustomer('Ana', 'Du montant'));
		$this->subscribeDates(40.0, ['2026-12-03', '2026-12-10'], 'Luc');

		$this->assertEquals(3, DeliveryLib::createSales($this->eStructure, '2026-12-03'), 'décor : les ventes du 3');
		$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($ePassDone, '2026-12-10')), 'décor : Ana livrée le 10');
		$this->assertTurnovers([40.0, 40.0, 20.0], 'témoin : tous comptent');

		// Écrit sans DeliveryLib::closeDate(), qui refuserait sans date où reporter les livraisons
		Offer::model()->update($ePass['offer'], ['closedDates' => self::DATES]);

		$this->assertTurnovers([20.0, 30.0, NULL], 'Luc, avec Ana livrée le 10, et rien le 17');

	}

	/** Un abonné sur une, trois, puis trente dates, et dix abonnés sur trois dates, dont une a ses ventes. */
	public function testQueries(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$eOffer = $this->createOffer(['deliveries' => 30, 'price' => 300.0]);
		$dates = $this->getDeliveries($this->subscribe($eOffer))->makeArray(fn(Delivery $e) => $e['date']);

		$this->assertEquals(1, DeliveryLib::createSales($this->eStructure, $dates[0]), 'décor : la vente de la première date');

		$cOffer = OfferLib::getByStructure($this->eStructure);

		$read = function(array $dates) use($cOffer): array {

			$queries = $this->countQueries(function() use($dates, $cOffer, &$turnovers) {
				$turnovers = DeliveryLib::getTurnovers($this->eStructure, $dates, $cOffer);
			});

			return [array_sum($turnovers), $queries];

		};

		$this->assertEquals([10.0, 2], $read(array_slice($dates, 0, 1)), 'une date');
		$this->assertEquals([30.0, 2], $read(array_slice($dates, 0, 3)), 'trois dates');
		$this->assertEquals([300.0, 2], $read($dates), 'trente dates');

		for($i = 2; $i <= 10; $i++) {
			$this->subscribe($eOffer, [], $this->createCustomer('Abonné', 'Numéro '.$i));
		}

		$this->assertEquals([300.0, 2], $read(array_slice($dates, 0, 3)), 'trois dates et dix abonnés');
		$this->assertEquals([0, 0], $read([]), 'aucune date, aucune requête');

	}

	// Un abonné neuf, réglé, à une offre neuve qui livre à ces seules dates
	private function subscribeDates(float $price, array $dates, string $firstName): Pass {

		$this->setClock(self::TODAY);

		$eCustomer = $this->createCustomer($firstName, 'Du montant');
		$eOffer = $this->createOffer(['name' => 'Panier '.$firstName, 'price' => $price, 'deliveries' => count($dates), 'frequency' => NULL, 'weekday' => NULL, 'dates' => $dates]);

		// Aucun acompte n'attend de facture finale : ses livraisons s'annulent (`Delivery::acceptCancel()`)
		return $this->subscribe($eOffer, $this->getPaid(self::TODAY), $eCustomer);

	}

	/**
	 * La colonne « Montant » de l'onglet, date par date dans l'ordre de `DATES`, `NULL` pour une cellule vide.
	 *
	 * @param list<?float> $expected
	 */
	private function assertTurnovers(array $expected, string $message): void {

		$html = $this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id'], 'tab' => 'deliveries'])[1];

		$this->assertEquals(
			array_combine(
				array_map($this->getShortDate(...), self::DATES),
				array_map(fn(?float $amount) => ($amount === NULL) ? '' : \util\TextUi::money($amount).' '.s("TTC"), $expected)
			),
			array_column(array_merge(...array_column($this->getConsoleDates($html), 1)), 3, 1),
			$message
		);

	}

}
?>
