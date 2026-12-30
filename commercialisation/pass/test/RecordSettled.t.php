<?php
namespace pass;

/**
 * Le bloc « Règlements » de la fiche d'un abonnement (`PassUi::getRecordPayments()`) : ce qui est reçu et rendu, ligne par
 * ligne, puis ce qui reste à payer.
 *
 * - Un règlement reçu en une fois tient sur une ligne, quel que soit le nombre d'échéances qu'il couvre, et l'échéance
 *   entamée ne demande que ce qui lui manque ;
 * - la cagnotte se recrédite, elle ne se rembourse pas ;
 * - une échéance en retard dit la dernière relance envoyée ;
 * - une colonne fondue, au téléphone, range le bloc avant les disques le temps qu'une somme est due.
 *
 * Le reçu et le remboursé d'un avoir, comme un règlement sans date, sont dans `RecordState`, et la carte dans `CardDebit`.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : php framework/lime.php -e dev dev/test package=pass file=RecordSettled
 */
class RecordSettledTest extends WalletFixtureTest {

	/**
	 * 90 € en trois échéances, 50 € encaissés en une fois par un prestataire, dont le montant n'est jamais refusé : une ligne
	 * de 50 €, puis les 10 € et les 30 € qui restent.
	 */
	public function testReceivedAtOnce(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'price' => 90.0]), ['startAt' => NULL, 'payments' => 3]);
		$eMethod = \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first();

		self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection($this->getSale($ePass), new \Collection([new \payment\Payment([
			'structure' => $this->eStructure,
			'method' => $eMethod,
			'amountIncludingVat' => 50.0,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date(),
		])]), collected: TRUE));

		[, $second, $third] = array_map(\util\DateUi::numeric(...), array_values(PaymentLib::getByPass($ePass)->getColumn('dueAt')));

		$body = $this->renderRecordHead($ePass)[1];

		$this->assertEquals([
			'50,00 € réglé le 05/12/2026 · '.$eMethod['name'],
			'10,00 € échéance du '.$second,
			'30,00 € échéance du '.$third,
		], $this->readRecordRows($body, 'payments'), 'une ligne reçue, puis ce qui manque à chaque échéance');
		$this->assertEquals('Prochaine échéance le '.$second.' En 3 fois, 50,00 € réglés sur 90,00 €', $this->readRecordItem($body, s("Règlement")), 'la rangée dit les mêmes 50 €');

	}

	/**
	 * Une livraison faite, remise à livrer, puis les deux annulées : la part que la cagnotte a réglée lui revient, 15 € sur 30 €.
	 */
	public function testWalletCredited(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$this->credit(25.0);
		$ePass = $this->subscribeWallet($this->createWalletOffer(['deliveries' => 2]));
		$wallet = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::WALLET)['name'];

		$this->assertTrue($this->done($ePass, 1), 'décor : la 1re faite');
		$this->assertEquals(['15,00 € réglé le 05/12/2026 · '.$wallet], $this->readRecordRows($this->renderRecordHead($ePass)[1], 'payments'), 'témoin : sa part est réglée');

		$this->assertTrue($this->undo($ePass, 1), 'décor : remise à livrer');

		foreach([1, 2] as $position) {
			$eDelivery = $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === $position)->first();
			$this->assertTrue($this->runOpen(fn() => DeliveryLib::cancel(DeliveryLib::getById($eDelivery['id']))), 'décor : la livraison '.$position.' annulée');
		}

		$this->assertEquals([
			'15,00 € réglé le 05/12/2026 · '.$wallet,
			'15,00 € recrédité le 05/12/2026 · '.$wallet,
		], $this->readRecordRows($this->renderRecordHead($ePass)[1], 'payments'), 'la part revient à la cagnotte');

	}

	/** La 1re échéance en retard, relancée une fois, puis une seconde : sa ligne dit la dernière relance et son jour. */
	public function testReminded(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		\selling\ConfigurationLib::updateProperty($this->eStructure, 'invoiceSecondReminderDays', 7);

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$ePayment = PaymentLib::getByPass($ePass)->first();
		$due = \util\DateUi::numeric($ePayment['dueAt']);

		$read = fn(): string => $this->readRecordRows($this->renderRecordHead($ePass)[1], 'payments')[0];

		$this->assertEquals('10,00 € échéance du '.$due, $read(), 'témoin : à venir');

		$first = date('Y-m-d', strtotime($ePayment['dueAt'].' + 1 day'));
		$this->setClock($first.' 12:00:00');

		$this->assertEquals('10,00 € En retard échéance du '.$due, $read(), 'témoin : en retard, sans relance');

		$this->remind($ePayment);
		$this->assertEquals('10,00 € En retard échéance du '.$due.', relance envoyée le '.\util\DateUi::numeric($first), $read(), 'relancée');

		$second = date('Y-m-d', strtotime($first.' + 8 days'));
		$this->setClock($second.' 12:00:00');
		$this->remind($ePayment);

		$this->assertEquals('10,00 € En retard échéance du '.$due.', 2e relance envoyée le '.\util\DateUi::numeric($second), $read(), 'relancée deux fois');

	}

	/** Rien n'est dû la veille de l'échéance, elle l'est à son jour : le bloc passe alors avant les disques. */
	public function testOrder(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);

		$read = fn(): string => preg_match('/^<div class="util-block bg-secondary-tint" style="order: var\(--util-layout-aside-rank-(\w+)\)">/', $this->getRecordBlock($this->renderRecordHead($ePass)[1], s("Règlements")), $rank) === 1 ? $rank[1] : '';

		$this->assertEquals('note', $read(), 'rien n\'est dû');

		$this->setClock(PaymentLib::getByPass($ePass)->first()['dueAt'].' 12:00:00');

		$this->assertEquals('alert', $read(), 'le jour de l\'échéance');

	}

	private function remind(Payment $ePayment): void {

		$action = $this->runOpen(fn() => $this->runPage('pass/payment', 'doRemind', 'POST', ['id' => (string)$ePayment['id']]));

		$this->assertTrue($action instanceof \ReloadAction, 'la relance part : '.json_encode($this->describeAction($action)));

	}

}
?>
