<?php
namespace pass;

/**
 * La page du jeudi 10 décembre 2026 ouverte le dimanche 1er novembre, plus loin que l'horizon de la console
 * (`PassSetting::HORIZON_DAYS`), dit déjà ce qu'elle dira la veille.
 *
 * Trois abonnés livrés le 10 paient 30 € en deux échéances, la première réglée à la souscription. La seconde tombe le
 * 3 décembre pour Ana, le 10 pour Luc et le 11 pour Zoé, à des dates que la console ne lit pas encore :
 *
 * - la liste et la rangée « Reste dû » comptent celles d'Ana et de Luc, à régler ce jour-là. Celle d'Ana n'est pas en retard,
 *   le retard se jugeant sur aujourd'hui ; celle de Zoé reste sa prochaine échéance ;
 * - la feuille de distribution et le fichier demandent les deux mêmes sommes ;
 * - la page « Reste dû » de la date a les deux lignes que la rangée annonce, chacune avec sa date ;
 * - les échéances d'une date lointaine se lisent en autant de requêtes que celles de la console.
 *
 * Lancement : dev/test package=pass file=DeliveryDateAhead
 */
class DeliveryDateAheadTest extends DeliveryDateFixtureTest {

	const TODAY = '2026-11-01';

	public function testList(): void {

		$this->subscribeInstalments();

		[$data, $html] = $this->renderDate(self::DATE);

		$payments = array_map(
			fn(\Dom\Element $row) => self::readElement($row->children[3]),
			iterator_to_array(self::parseRendered($html)->querySelectorAll('.pass-delivery-list > .util-table-row'), FALSE)
		);

		$owed = \util\TextUi::money(15.0).' à régler';

		$this->assertEquals([$owed, $owed, "Prochaine échéance le\u{A0}11/12/2026"], $payments, 'Ana et Luc doivent ce jour-là, sans retard, et Zoé le lendemain');
		$this->assertEquals([2, '2 abonnements'], [$data->owed, $this->readRecordItem($html, 'Reste dû')], 'la rangée compte les deux');

	}

	public function testSheet(): void {

		$data = $this->getRemoteData($this->subscribeInstalments());

		$html = new DeliveryUi()->getPdf($data->eStructure, $data->date, $data->ccDelivery, $data->deliveries, $data->unpaid, $data->products, $data->cOfferClosed, $data->phone);

		$payments = array_map(
			self::readElement(...),
			iterator_to_array(self::parseRendered($html)->querySelectorAll('.pass-sheet-pdf-client td:nth-child(4)'), FALSE)
		);

		$owed = 'À régler '.\util\TextUi::money(15.0);

		$this->assertEquals([$owed, $owed, 'À jour'], $payments, 'la feuille demande leur échéance à Ana et à Luc');
		$this->assertEquals(2, $data->unpaid, 'et les compte');

	}

	public function testExport(): void {

		$action = $this->runCsv($this->subscribeInstalments());

		$this->assertTrue($action instanceof \CsvAction, get_class($action));

		$lines = array_slice(new \ReflectionProperty(\CsvAction::class, 'lines')->getValue($action), 1);
		$owed = \util\TextUi::csvNumber(15.0);

		// Deux produits par livraison, la somme sur le premier
		$this->assertEquals([
			['À régler', $owed], ['À régler', NULL],
			['À régler', $owed], ['À régler', NULL],
			['À jour', NULL], ['À jour', NULL],
		], array_map(fn(array $line) => [$line[10], $line[11]], $lines), 'le fichier demande leur échéance à Ana et à Luc');

	}

	public function testOwedPage(): void {

		$this->subscribeInstalments();

		[$data, $html] = $this->renderView('pass/index', '/ferme/{id}/abonnements', [
			'id' => (string)$this->eStructure['id'],
			'tab' => 'passes',
			'due' => 'owed',
			'date' => self::DATE,
		]);

		$this->assertEquals([2, 0.0, 30.0], [$data->owed['passes'], $data->owed['totalLate'], $data->owed['totalDue']], 'autant de lignes que la rangée en annonce, sans retard');

		preg_match_all('/échéance du (\d{2}\/\d{2}\/\d{4})/', $html, $deadlines);
		$this->assertEquals(['03/12/2026', '10/12/2026'], array_values(array_unique($deadlines[1])), 'chacune avec la date de son échéance');

	}

	public function testQueries(): void {

		$this->subscribeInstalments();

		$cDelivery = DeliveryLib::getByDate($this->eStructure, self::DATE);

		$count = fn(?string $date): int => $this->countQueries(fn() => PaymentLib::fillLate(new \Collection([$cDelivery->getColumnCollection('pass', 'pass')]), $date));

		// Une première fois sans compter, pour les caches
		$count(NULL);

		$queries = $count(NULL);

		$this->assertTrue($queries > 0, 'témoin : la console lit les échéances');
		$this->assertEquals($queries, $count(self::DATE), 'la date lointaine, autant de requêtes');

	}

	/**
	 * Les trois abonnés, dans l'ordre de leur nom, l'horloge laissée au jour de leur souscription.
	 *
	 * @return list<int> Leur livraison du 10
	 */
	private function subscribeInstalments(): array {

		$this->setClock(self::TODAY.' 12:00:00');

		$ids = [];

		foreach([
			['Ana', 'Aubert', '2026-12-03', ['2026-11-12', '2026-12-03', '2026-12-10']],
			['Luc', 'Morel', '2026-12-10', ['2026-11-12', '2026-12-10', '2026-12-17']],
			['Zoé', 'Petit', '2026-12-11', ['2026-11-12', '2026-12-10', '2026-12-11', '2026-12-17']],
		] as [$firstName, $lastName, $dueAt, $dates]) {

			$eOffer = $this->createOffer(['name' => 'Colis '.$lastName, 'deliveries' => count($dates), 'frequency' => NULL, 'weekday' => NULL, 'dates' => $dates]);
			$ePass = $this->subscribe($eOffer, ['startAt' => $dates[0], 'payments' => 2] + $this->getPaid(self::TODAY), $this->createCustomer($firstName, $lastName), invoiced: FALSE);

			$this->assertDecorPresent(array_values(PaymentLib::getByPass($ePass)->getColumn('dueAt')) === [$dates[0], $dueAt], 'la seconde échéance de '.$firstName.' le '.$dueAt);

			$ids[] = $this->getDeliveryAt($ePass, self::DATE)['id'];

		}

		$this->assertDecorPresent(PassSetting::getHorizon() < '2026-12-03', 'un horizon qui s\'arrête avant ces échéances');

		return $ids;

	}

}
?>
