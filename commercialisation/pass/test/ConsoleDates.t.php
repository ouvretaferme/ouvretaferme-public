<?php
namespace pass;

/**
 * L'onglet « Livraisons » de la page des abonnements (`/ferme/{id}/abonnements?tab=deliveries`), une date par ligne :
 *
 * - les dates en retard d'abord, toutes, puis celles jusqu'à la fin du mois où tombe le septième jour, puis un pli fermé par
 *   mois, même au changement d'année ;
 * - une date passée où il ne reste qu'à décaler ou à annuler n'est pas en retard, ni dans son bloc ni sur l'onglet : elle est
 *   sous « Dates fermées », juste après ;
 * - chaque bloc compte les livraisons à faire, et non les dates, sans nombre quand il n'y en a aucune ;
 * - une ligne mène à la page de sa date. Elle dit ce qui y est à livrer, son montant, ce qu'il faut préparer pour ce qui est à
 *   livrer, ce qui est resté d'une date fermée et ce qui y est déjà livré ; le nombre d'une date passée est à l'encre d'alerte ;
 * - une date entièrement livrée quitte la liste, aujourd'hui compris ;
 * - le nombre de requêtes ne dépend pas du nombre de dates.
 *
 * Ce que compte une date est dans `DeliveryDate`, son montant dans `ConsoleTurnover`, l'accord d'une ligne et de la page de sa
 * date dans `DeliveryDateRecord`, et la page lue par un compte qui n'écrit pas dans `Console`.
 *
 * L'horloge est le samedi 5 décembre 2026, sauf mention.
 *
 * Lancement : dev/test package=pass file=ConsoleDates
 */
class ConsoleDatesTest extends DeliveryDateFixtureTest {

	const SUBSCRIBED = '2026-11-29';
	const TODAY = '2026-12-05';

	/** Le septième jour est le samedi 12 décembre : le bloc ouvert va jusqu'au 31, et le 1er janvier est dans son pli. */
	public function testNearMonth(): void {

		$dates = [self::TODAY, '2026-12-13', '2026-12-31', '2027-01-01'];

		$this->subscribeOnDates($dates);

		$html = $this->renderDates();

		$this->assertEquals([
			'Jusqu\'au 31 décembre 3' => [FALSE, [
				[s("Aujourd'hui"), '1', ''],
				[$this->getShortDate('2026-12-13'), '1', ''],
				[$this->getShortDate('2026-12-31'), '1', ''],
			]],
			'Janvier 2027 1' => [TRUE, [
				[$this->getShortDate('2027-01-01'), '1', ''],
			]],
		], $this->readDates($html), 'le mois entier ouvert, le suivant replié');

		$urls = array_map(fn(\Dom\Element $link) => $link->getAttribute('href'), iterator_to_array(self::parseRendered($html)->querySelectorAll('.pass-dates > .util-table-row > .util-table-stack-action > a'), FALSE));

		$this->assertEquals(array_map(fn(string $date) => DeliveryUi::urlDate($this->eStructure, $date), $dates), $urls, 'chaque ligne mène à la page de sa date');

	}

	/** Quatre lundis après la fin du mois, sur trois mois : aucun bloc ouvert. */
	public function testMonths(): void {

		$this->subscribeOnDates(['2027-01-04', '2027-02-01', '2027-02-08', '2027-03-01']);

		$this->assertEquals([
			'Janvier 2027 1' => [TRUE, [[$this->getShortDate('2027-01-04'), '1', '']]],
			'Février 2027 2' => [TRUE, [[$this->getShortDate('2027-02-01'), '1', ''], [$this->getShortDate('2027-02-08'), '1', '']]],
			'Mars 2027 1' => [TRUE, [[$this->getShortDate('2027-03-01'), '1', '']]],
		], $this->readDates($this->renderDates()), 'un pli par mois');

	}

	/** Le 24 décembre, le septième jour est le 31, et le bloc s'y arrête. Le 25, c'est le 1er janvier, et le bloc va au 31 janvier. */
	public function testYearEnd(): void {

		$this->subscribeOnDates(['2026-12-29', '2027-01-02', '2027-01-31', '2027-02-01']);

		$december = [[$this->getShortDate('2026-12-29'), '1', '']];
		$january = [[$this->getShortDate('2027-01-02'), '1', ''], [$this->getShortDate('2027-01-31'), '1', '']];
		$february = [TRUE, [[$this->getShortDate('2027-02-01'), '1', '']]];

		$this->setClock('2026-12-24');

		$this->assertEquals([
			'Jusqu\'au 31 décembre 1' => [FALSE, $december],
			'Janvier 2027 2' => [TRUE, $january],
			'Février 2027 1' => $february,
		], $this->readDates($this->renderDates()), 'le 24, janvier est dans son pli');

		$this->setClock('2026-12-25');

		$this->assertEquals([
			'Jusqu\'au 31 janvier 2027 3' => [FALSE, [...$december, ...$january]],
			'Février 2027 1' => $february,
		], $this->readDates($this->renderDates()), 'le 25, janvier est ouvert en entier');

	}

	/** Deux abonnés aujourd'hui et le 10 : une date reste tant que l'un des deux attend sa livraison. */
	public function testDoneLeaves(): void {

		$dates = [self::TODAY, self::DATE];

		$ePass = $this->subscribeOnDates($dates);
		$ePassOther = $this->subscribeOnDates($dates);

		$near = 'Jusqu\'au 31 décembre';

		foreach($dates as $date) {
			$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($ePass, $date)), 'décor : le premier livré le '.$date);
		}

		$this->assertEquals([
			$near.' 2' => [FALSE, [[s("Aujourd'hui"), '1', ''], [$this->getShortDate(self::DATE), '1', '']]],
		], $this->readDates($this->renderDates()), 'témoin : le second attend, les deux dates restent');

		$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($ePassOther, self::TODAY)), 'décor : le second livré aujourd\'hui');

		$this->assertEquals([
			$near.' 1' => [FALSE, [[$this->getShortDate(self::DATE), '1', '']]],
		], $this->readDates($this->renderDates()), 'aujourd\'hui, tout livré, n\'est plus là');

	}

	/**
	 * Trois abonnés le 10 et le 17, dont un livré d'avance, et les quatre dates d'une autre offre, toutes fermées, qui gardent
	 * chacune une livraison à annuler : deux avec les premières, deux seules. Une livraison porte une courgette et deux salades,
	 * et vaut 15 €.
	 */
	public function testDetails(): void {

		$this->setClock(self::SUBSCRIBED);

		$eOffer = $this->createDatesOffer(['2026-12-10', '2026-12-17']);
		$cPass = new \Collection();

		for($position = 1; $position <= 3; $position++) {
			$cPass[] = $this->subscribe($eOffer, [], $this->createCustomer('Client', 'Numéro '.$position));
		}

		$this->subscribeClosed(['2026-12-10', '2026-12-11', '2026-12-17', '2026-12-24']);

		$this->setClock(self::TODAY);

		foreach(['2026-12-10', '2026-12-17'] as $date) {
			$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($cPass->first(), $date)), 'décor : le '.$date.' livré d\'avance');
		}

		$cancel = '1 '.s("à annuler");
		$products = "Courgette du décor 2\u{A0}kg Salade du décor 4\u{A0}kg";
		$amount = \util\TextUi::money(45.0).' '.s("TTC");

		$this->assertEquals([
			'Jusqu\'au 31 décembre 4' => [FALSE, [
				['', $this->getShortDate('2026-12-10'), '2', $amount, $products, $cancel, ''],
				['', $this->getShortDate('2026-12-11'), '', '', '', $cancel, ''],
				['', $this->getShortDate('2026-12-17'), '2', $amount, $products, $cancel, ''],
				['', $this->getShortDate('2026-12-24'), '', '', '', $cancel, ''],
			]],
		], $this->getConsoleDates($this->renderDates()), 'le nombre et ce qu\'il faut préparer ne portent que sur les livraisons à faire, le montant sur la livrée aussi');

	}

	/**
	 * Sept dates en retard et une à venir : aucune n'est cachée, et sans date fermée, son bloc n'est pas là. Le 6, deux abonnés
	 * étaient attendus ; le second a eu sa livraison du 5.
	 */
	public function testLate(): void {

		$late = ['2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05', '2026-12-06'];

		$this->subscribeOnDates([...$late, self::DATE]);
		$ePass = $this->subscribeOnDates(['2026-12-05', '2026-12-06']);

		$this->setClock('2026-12-07');
		$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($ePass, '2026-12-05')), 'décor : le second livré le 5');

		$rows = array_map(fn(string $date) => [$this->getShortDate($date), '1', ''], $late);
		$rows[6][1] = '2';

		$html = $this->renderDates();

		$this->assertEquals([
			s("En retard").' 8' => [FALSE, $rows],
			'Jusqu\'au 31 décembre 1' => [FALSE, [[$this->getShortDate(self::DATE), '1', '']]],
		], $this->readDates($html), 'les sept, puis la prochaine');

		$warnings = array_map(fn(\Dom\Element $row) => $row->querySelector('.util-table-unit .util-deck-accent-warning') !== NULL, iterator_to_array(self::parseRendered($html)->querySelectorAll('.pass-dates .util-table-row'), FALSE));

		$this->assertEquals([...array_fill(0, 7, TRUE), FALSE], $warnings, 'et l\'alerte sur les seules dates passées');

	}

	/** Une date qui ne garde qu'une livraison à annuler, avant puis après son jour : aucun nombre à livrer, ni sur l'onglet. */
	public function testOnlyToCancel(): void {

		$this->setClock(self::SUBSCRIBED);
		$this->subscribeClosed(['2026-12-06']);

		$row = [[$this->getShortDate('2026-12-06'), '', '1 '.s("à annuler")]];

		foreach([
			self::TODAY => 'Jusqu\'au 31 décembre',
			'2026-12-07' => 'Date fermée',
		] as $today => $title) {

			$this->setClock($today);

			$html = $this->renderDates();

			$this->assertEquals([$title => [FALSE, $row]], $this->readDates($html), 'le '.$today.', la date attend un geste');
			$this->assertEquals('', $this->getConsoleTabs($html)[s("Livraisons")][2], 'le '.$today.', l\'onglet ne la compte pas en retard');

		}

	}

	/**
	 * Le 7 décembre, trois dates passées et fermées : le 3 garde une livraison à annuler, le 4 une à décaler au 10, le 5 une à
	 * annuler et celle, à faire, d'une autre offre.
	 */
	public function testPastClosed(): void {

		$this->subscribeOnDates(['2026-12-05']);

		$this->setClock(self::SUBSCRIBED);
		$this->subscribeClosed(['2026-12-03', '2026-12-05']);
		$this->subscribeClosed(['2026-12-04'], [self::DATE]);

		$this->setClock('2026-12-07');

		$html = $this->renderDates();
		$cancel = '1 '.s("à annuler");

		$this->assertEquals([
			s("En retard").' 1' => [FALSE, [[$this->getShortDate('2026-12-05'), '1', $cancel]]],
			'Dates fermées' => [FALSE, [
				[$this->getShortDate('2026-12-03'), '', $cancel],
				[$this->getShortDate('2026-12-04'), '', '1 '.s("à décaler")],
			]],
			'Jusqu\'au 31 décembre 1' => [FALSE, [[$this->getShortDate(self::DATE), '1', '']]],
		], $this->readDates($html), 'seule celle du 5, qui a une livraison à faire, est en retard');

		$this->assertEquals([s("En retard").' 1'], array_map(self::readElement(...), iterator_to_array(self::parseRendered($html)->querySelectorAll('.util-stack h3 .util-deck-accent-warning'), FALSE)), 'le titre des dates fermées n\'est pas en alerte');
		$this->assertEquals(s("{value} en retard", 1), $this->getConsoleTabs($html)[s("Livraisons")][2], 'l\'onglet compte la même');

	}

	/** Trois mardis, puis trente. */
	public function testQueriesStable(): void {

		$this->setClock(self::TODAY);

		$eCustomer = $this->createCustomer('Rose', 'Vidal');

		$count = function(): array {

			// Une première fois sans compter : la page y remplit les caches qui durent d'une requête à l'autre
			$dates = array_sum(array_map(fn(array $block) => count($block[1]), $this->getConsoleDates($this->renderDates())));

			return [$dates, $this->countQueries($this->renderDates(...))];

		};

		$this->subscribe($this->createOffer(['deliveries' => 3]), [], $eCustomer);
		[$dates, $queries] = $count();

		$this->assertEquals(3, $dates, 'décor : trois dates');

		$this->subscribe($this->createOffer(['deliveries' => 30]), [], $eCustomer);
		[$dates, $queriesAfter] = $count();

		$this->assertEquals(30, $dates, 'décor : trente dates');
		$this->assertEquals($queries, $queriesAfter, 'autant de requêtes');

	}

	// Une offre qui livre à ces seules dates
	private function createDatesOffer(array $dates): Offer {
		return $this->createOffer(['name' => 'Panier à dates', 'deliveries' => count($dates), 'frequency' => NULL, 'weekday' => NULL, 'dates' => $dates]);
	}

	// Un abonné neuf livré à chacune de ces dates, l'horloge au 5 décembre
	private function subscribeOnDates(array $dates): Pass {

		$this->setClock(self::SUBSCRIBED);

		$eCustomer = $this->createCustomer('Client', 'Des dates');
		$ePass = $this->subscribe($this->createDatesOffer($dates), [], $eCustomer);

		$this->setClock(self::TODAY);

		return $ePass;

	}

	// Un abonné dont l'offre a fermé ces dates : ses livraisons y restent, à annuler, ou à décaler si elle en garde d'ouvertes
	private function subscribeClosed(array $dates, array $datesOpen = []): void {

		$eCustomer = $this->createCustomer('Client', 'Fermé');
		$eOffer = $this->createDatesOffer([...$dates, ...$datesOpen]);

		// Aucun acompte n'attend de facture finale : ses livraisons s'annulent (`Delivery::acceptCancel()`)
		$this->subscribe($eOffer, $this->getPaid(self::SUBSCRIBED), $eCustomer);

		// Écrit sans DeliveryLib::closeDate(), qui reporterait les livraisons, ou refuserait sans date où les reporter
		Offer::model()->update($eOffer, ['closedDates' => $dates]);

	}

	private function renderDates(): string {
		return $this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id'], 'tab' => 'deliveries'])[1];
	}

	// Les blocs de l'onglet : de chaque ligne, sa date, son nombre et ce qu'elle dit au bout
	private function readDates(string $html): array {

		return array_map(
			fn(array $block) => [$block[0], array_map(fn(array $row) => [$row[1], $row[2], $row[5]], $block[1])],
			$this->getConsoleDates($html)
		);

	}

}
?>
