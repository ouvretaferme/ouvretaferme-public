<?php
namespace pass;

/**
 * La liste de la page d'une date, lue dans la page rendue :
 *
 * - les livraisons à faire, puis les livrées, les unes et les autres dans l'ordre des noms, toutes visibles à l'ouverture ;
 *   l'état se lit sur le menu de la ligne, et « résilié » à la suite du nom ;
 * - tout coché, « Livré » n'annonce, ne compte et n'écrit que celles à faire ;
 * - au téléphone, le menu reste sur la carte, « Repasser à Confirmé » est aussi au glissé d'une livrée, et la fiche que sa
 *   ligne ouvre y mène, par « Corriger » sur cette livraison ;
 * - l'échéance qui tombe d'ici la date réglée, le règlement dit la prochaine, à sa date ; sinon, ce qui est à régler ;
 * - les livraisons restées sur une date fermée, qu'un acompte facturé empêche d'annuler, se lisent en autant de requêtes à
 *   douze qu'à trois.
 *
 * Les abonnés souscrivent le dimanche 29 novembre 2026, à une offre qui livre chaque jeudi à partir du 10 décembre.
 *
 * Lancement : dev/test package=pass file=DeliveryDateList
 */
class DeliveryDateListTest extends DeliveryDateFixtureTest {

	const TODAY = '2026-11-29';
	const DATE = '2026-12-10';

	public function testPlannedThenDone(): void {

		[$eDeliveryFirst] = $this->subscribeThursday();

		$this->assertEquals([['Ana AUBERT', FALSE], ['Luc MOREL', FALSE], ['Zoé PETIT', FALSE]], $this->readCustomers(), 'témoin : rien de livré, l\'ordre des noms');

		$this->assertTrue(DeliveryLib::done($eDeliveryFirst), 'décor : la première livrée');

		$this->assertEquals([['Luc MOREL', FALSE], ['Zoé PETIT', FALSE], ['Ana AUBERT', FALSE]], $this->readCustomers(), 'la livrée passe après, et reste visible');

	}

	// Résilié après sa livraison du jour, un abonné se lit « résilié », à côté d'un abonné en cours livré comme lui
	public function testDoneThenCanceled(): void {

		[$eDeliveryCanceled, $eDeliveryActive] = $this->subscribeThursday();

		$this->assertTrue(DeliveryLib::done($eDeliveryCanceled), 'décor : la première livrée');
		$this->assertTrue(DeliveryLib::done($eDeliveryActive), 'décor : la deuxième aussi');
		$this->assertTrue($this->runOpen(fn() => PassLib::cancel(new Pass(['id' => $eDeliveryCanceled['pass']['id'], 'canceledReason' => NULL, 'cancelEnd' => $eDeliveryCanceled['id']]))), 'décor : le premier abonnement résilié après elle');

		$this->assertEquals([['Zoé PETIT', FALSE], ['Ana AUBERT résilié', FALSE], ['Luc MOREL', FALSE]], $this->readCustomers(), 'le résilié se dit, l\'abonné en cours non');

	}

	/** Les cases de la page, toutes envoyées comme « Tout sélectionner » les coche, une livraison sur trois étant déjà livrée. */
	public function testDoneAllSelected(): void {

		[$eDeliveryDone, $eDeliverySecond, $eDeliveryThird] = $this->subscribeThursday();

		$this->assertTrue(DeliveryLib::done($eDeliveryDone), 'décor : la première livrée');

		// Sans DeliveryLib : le marquage se date de l'horloge de MySQL, et un second se confondrait avec le premier
		Delivery::model()->update($eDeliveryDone, ['doneAt' => self::DATE.' 08:00:00']);

		$ids = [];
		$accepts = [];

		foreach(self::parseRendered($this->renderDate(self::DATE)[1])->querySelectorAll('.pass-delivery-list input[name="batch[]"]:not([disabled])') as $field) {
			$ids[] = (int)$field->getAttribute('value');
			$accepts[] = in_array('accept-delivered', explode(' ', $field->getAttribute('data-batch')), TRUE);
		}

		$this->assertEquals([$eDeliverySecond['id'], $eDeliveryThird['id'], $eDeliveryDone['id']], $ids, 'les trois se cochent');
		$this->assertEquals([TRUE, TRUE, FALSE], $accepts, 'la barre en annonce deux à marquer');

		$this->assertEquals(2, $this->getViewData($this->runDone($ids))->done, 'le message en compte deux');
		$this->assertEquals([Delivery::DONE, Delivery::DONE], [$this->getStatus($eDeliverySecond), $this->getStatus($eDeliveryThird)], 'livrées toutes les deux');
		$this->assertEquals(self::DATE.' 08:00:00', $this->getDeliveryAt($eDeliveryDone['pass'], self::DATE)['doneAt'], 'et l\'heure de la première n\'a pas bougé');

	}

	/** Le 17 décembre, Ana est livrée pour la seconde fois, et Luc, abonné de ce jour-là, est encore à livrer. */
	public function testUndoOnPhone(): void {

		$this->setClock(self::TODAY);

		$dateSecond = '2026-12-17';

		$eOffer = $this->createOfferThursday(4);
		$ePass = $this->subscribe($eOffer, ['startAt' => self::DATE], $this->createCustomer('Ana', 'Aubert'));
		$this->subscribe($eOffer, ['startAt' => $dateSecond], $this->createCustomer('Luc', 'Morel'));

		foreach([self::DATE, $dateSecond] as $date) {
			$this->setClock($date);
			$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($ePass, $date)), 'décor : Ana livrée le '.$date);
		}

		$html = $this->renderDate($dateSecond)[1];

		$this->assertEquals([
			['Luc MOREL', 'Confirmé', []],
			['Ana AUBERT', 'Livré', ['Repasser à Confirmé']],
		], array_map(fn(array $row) => [
			$row[0][0],
			// Le bouton du menu, avant ses entrées
			explode(' ', end($row[0]))[0],
			$row[2],
		], $this->getPhoneRows($html, 'pass-delivery-list')), 'l\'état sur la carte, ce qui corrige au glissé');

		$url = $this->findRendered($html, '.pass-delivery-list > .util-table-row-open > .util-table-stack-action > a[href^="'.PassUi::url($ePass).'?"]')->getAttribute('href');

		$input = [];
		parse_str(parse_url($url, PHP_URL_QUERY), $input);

		$record = $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']] + $input)[1];
		$urlCorrect = DeliveryUi::urlCorrect($this->getDeliveryAt($ePass, $dateSecond));

		$this->assertEquals([s("Corriger")], array_values(array_map(
			fn(array $row) => end($row[0]),
			array_filter($this->getPhoneRows($record, 'pass-record-deliveries'), fn(array $row) => str_starts_with($row[0][0], self::readRendered(mb_ucfirst(PassUi::getDate($dateSecond)))))
		)), 'la ligne ouvre la fiche, où « Corriger » se lit sur la livraison du 17');
		$this->assertEquals(s("Corriger"), self::readElement($this->findRendered($record, '.pass-record-deliveries a[href="'.$urlCorrect.'"]')), 'et mène à elle, non à celle du 10');

		parse_str(parse_url($urlCorrect, PHP_URL_QUERY), $input);

		$block = $this->findRendered($this->renderPanel('pass/delivery', 'correct', $input), '[data-delivery]:not(.hide)');

		$this->assertEquals([$input['id'], s("Remettre à livrer")], [$block->getAttribute('data-delivery'), self::readElement($block->querySelector('[data-ajax-submit="/pass/delivery:doUndo"]'))], 'le panneau s\'ouvre sur elle, et la remet à livrer');

	}

	/** 30 € en trois échéances, aux livraisons des 10 et 24 décembre et du 7 janvier, la première réglée à la souscription. */
	public function testPaymentNext(): void {

		$this->setClock(self::TODAY);

		$this->subscribe($this->createOfferThursday(6), ['startAt' => self::DATE, 'payments' => 3] + $this->getPaid(self::TODAY), $this->createCustomer('Ana', 'Aubert'), invoiced: FALSE);

		$this->setClock(self::DATE);

		$this->assertEquals([["Prochaine échéance le\u{A0}24/12/2026", FALSE]], $this->readPaymentCells(self::DATE), 'le 10, la prochaine échéance, qui ne demande rien ce jour-là');
		$this->assertEquals([[\util\TextUi::money(10.0).' à régler', TRUE]], $this->readPaymentCells('2026-12-24'), 'le 24, son montant, au bout du nom sur la carte du téléphone');

	}

	/**
	 * Deux offres dont toutes les dates sont passées, qui ont fermé la première avec 3 et 12 livraisons à faire. Chaque
	 * abonné a réglé la première de ses deux échéances, facturée en acompte : sa livraison ne s'annule pas avant la facture.
	 */
	public function testDepositQueries(): void {

		$this->subscribeClosed(3, [self::DATE, '2026-12-17']);
		$this->subscribeClosed(12, ['2026-12-11', '2026-12-18']);

		$this->setClock('2026-12-25');

		// Une première lecture charge ce que la requête garde ensuite, comme les exercices de la structure
		$this->renderDate(self::DATE);

		$read = function(string $date): array {

			$html = '';
			$queries = $this->countQueries(function() use($date, &$html) {
				$html = $this->renderDate($date)[1];
			});

			return [substr_count($html, '>'.s("Acompte facturé").'<'), $queries];

		};

		[$rowsFew, $queriesFew] = $read(self::DATE);
		[$rowsMany, $queriesMany] = $read('2026-12-11');

		$this->assertEquals([3, 12], [$rowsFew, $rowsMany], 'décor : chaque ligne lit son acompte facturé');
		$this->assertEquals($queriesFew, $queriesMany, 'douze livraisons, autant de requêtes que trois');

	}

	/**
	 * Trois abonnés livrés le 10 décembre, l'horloge à ce jour.
	 *
	 * @return list<Delivery> Leur livraison du 10, dans l'ordre des noms
	 */
	private function subscribeThursday(): array {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOfferThursday(4);
		$deliveries = [];

		foreach([['Ana', 'Aubert'], ['Luc', 'Morel'], ['Zoé', 'Petit']] as [$firstName, $lastName]) {
			$deliveries[] = $this->getDeliveryAt($this->subscribe($eOffer, ['startAt' => self::DATE], $this->createCustomer($firstName, $lastName)), self::DATE);
		}

		$this->setClock(self::DATE);

		return $deliveries;

	}

	private function subscribeClosed(int $number, array $dates): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(['name' => 'Colis des fêtes', 'deliveries' => 2, 'frequency' => NULL, 'weekday' => NULL, 'dates' => $dates, 'price' => 20.0]);

		for($i = 0; $i < $number; $i++) {
			$this->subscribe($eOffer, ['payments' => 2] + $this->getPaid(self::TODAY), $this->createCustomer('Abonné', 'Numéro '.$i));
		}

		// Sans `DeliveryLib::closeDate()`, qui décalerait ces livraisons à la seconde date
		Offer::model()->update($eOffer, ['closedDates' => [$dates[0]]]);

	}

	private function createOfferThursday(int $deliveries): Offer {
		return $this->createOffer(['name' => 'Panier du jeudi', 'deliveries' => $deliveries, 'weekday' => 4]);
	}

	/**
	 * La cellule du client de chaque ligne, dans l'ordre de la page, et si la ligne est masquée.
	 *
	 * @return list<array{0: string, 1: bool}>
	 */
	private function readCustomers(): array {
		return $this->readListRows(self::DATE, fn(\Dom\Element $row) => [self::readElement($row->children[1]), $row->closest('.hide') !== NULL]);
	}

	/**
	 * La cellule du règlement de chaque ligne, et si la carte du téléphone la met au bout du nom.
	 *
	 * @return list<array{0: string, 1: bool}>
	 */
	private function readPaymentCells(string $date): array {
		return $this->readListRows($date, fn(\Dom\Element $row) => [self::readElement($row->children[3]), $row->children[3]->matches('.util-table-stack-action')]);
	}

	private function readListRows(string $date, \Closure $read): array {
		return array_map($read, iterator_to_array(self::parseRendered($this->renderDate($date)[1])->querySelectorAll('.pass-delivery-list > .util-table-row'), FALSE));
	}

}
?>
