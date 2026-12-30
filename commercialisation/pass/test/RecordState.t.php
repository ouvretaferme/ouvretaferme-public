<?php
namespace pass;

/**
 * Ce que la fiche d'un abonnement dit de son règlement, dans sa seule rangée « Règlement » : la somme due ou à rendre y
 * ressort, et passe avant ce qui reste à livrer. Son titre ne dit que la fin de l'abonnement, résilié ou terminé, et son
 * jour.
 *
 * La somme réclamée est celle de la console sous « Reste dû » : les échéances de leur jour ou passées, jamais
 * celles à venir. Un trop-perçu se dit avant la marque « Ne sera pas payé », avec son geste.
 *
 * Les états de la carte se lisent dans `OwedCard`, ceux de la cagnotte dans `WalletOwed`.
 *
 * L'offre : 30 € pour six livraisons, 5 € par livraison, 10 € par échéance en trois fois. À la demande, la 1re échéance est
 * du jour de l'ajout, les autres d'un mois en un mois ; à dates, elles sont du jour des livraisons 1, 3 et 5.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : php framework/lime.php -e dev dev/test package=pass file=RecordState
 */
class RecordStateTest extends PassFixtureTest {

	const TODAY = '2026-12-05';

	/** Un même abonnement à dates, en trois fois, dont la 1re échéance vient, puis se dépasse, puis ne sera pas payée. */
	public function testStatesOfPayment(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$dueAt = $this->getPayment($ePass, 1)['dueAt'];

		$this->assertEquals(['', s("Livraisons"), s("{value} à livrer", 6)], $this->readState($ePass), 'aucune échéance due');
		$this->assertEquals('Prochaine échéance le '.\util\DateUi::numeric($dueAt).' En 3 fois, rien de réglé', $this->readPayment($ePass), 'la rangée dit la prochaine');

		$this->setClock($dueAt.' 12:00:00');

		$this->assertEquals(['', s("Règlement"), s("{value} à régler", \util\TextUi::money(10.0))], $this->readState($ePass), 'le jour de la 1re échéance');

		$this->setClock(self::addDays($dueAt, 1).' 12:00:00');

		$this->assertEquals(['', s("Règlement"), s("{value} en retard", \util\TextUi::money(10.0))], $this->readState($ePass), 'le lendemain');

		\payment\PaymentTransactionLib::updateNeverPaid(\selling\SaleLib::getById($ePass['sale']['id']));

		$this->assertEquals(['', s("Livraisons"), s("{value} à livrer", 6)], $this->readState($ePass), 'marqué, plus rien n\'est réclamé');
		$this->assertEquals($this->getNeverPaid().' En 3 fois, rien de réglé', $this->readPayment($ePass), 'et la rangée dit la marque');

	}

	/** Réglé en entier, puis à rembourser une fois une livraison annulée, puis terminé, le trop-perçu rendu. */
	public function testStatesOfSettled(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribeCount();
		$this->pay(\selling\SaleLib::getById($ePass['sale']['id']), 30.0);

		$this->assertEquals(['', s("Livraisons"), s("{value} à livrer", 6)], $this->readState($ePass), 'soldé');
		$this->assertEquals('Réglé en entier En 3 fois', $this->readPayment($ePass), 'la rangée le dit');

		$this->cancelDelivery($ePass, 6);

		$this->assertEquals(['', s("Règlement"), s("{value} à rembourser", \util\TextUi::money(5.0))], $this->readState($ePass), 'une livraison annulée');

		$this->refund($ePass, 5.0);
		$this->doneDeliveries($ePass, 5);

		$this->assertEquals([s("Terminé le {value}", \util\DateUi::numeric(self::TODAY)), '', ''], $this->readState($ePass), 'terminé');

	}

	/**
	 * Résilié après trois livraisons faites, 10 € réglés : il doit 5 €, à sa 2e échéance. Le titre dit la résiliation avant
	 * comme après, et la fiche ne réclame la somme qu'à son jour, avec la console.
	 */
	public function testCanceledOwed(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribeCount($this->getPaid(self::TODAY));

		$this->doneDeliveries($ePass, 3);
		$this->cancelAfter($ePass, 3);

		$canceled = s("Résilié le {value}", \util\DateUi::numeric(self::TODAY));

		$this->assertEquals([[10.0, TRUE], [5.0, FALSE]], $this->readPayments($ePass), 'témoin : sa 2e échéance demande 5 €');
		$this->assertEquals([$canceled, '', ''], $this->readState($ePass), 'son échéance à venir');
		$this->assertEquals(['', ''], $this->readOwed($ePass), 'son échéance à venir : ni la fiche ni la console ne la réclament');

		$this->setClock($this->getPayment($ePass, 2)['dueAt'].' 12:00:00');

		$this->assertEquals([$canceled, s("Règlement"), s("{value} à régler", \util\TextUi::money(5.0))], $this->readState($ePass), 'le jour de son échéance');
		$this->assertEquals([s("{value} à régler", \util\TextUi::money(5.0)), \util\TextUi::money(5.0)], $this->readOwed($ePass), 'le jour de son échéance : la fiche et la console disent la même somme');

	}

	/**
	 * Résilié après quatre livraisons faites, il vaut 20 € et non plus les 30 € de sa souscription : ce qu'il doit encore, son
	 * règlement entier et ce qui est à lui rendre se lisent sur cette somme. Résilié sans rien de livré, il ne vaut plus rien :
	 * l'avoir se dit tant qu'une somme est à rendre, et ni lui ni le nombre d'échéances quand il n'y a plus rien à régler.
	 */
	public function testCanceledRow(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$read = function(float $paid, ?Pass &$ePass = NULL): string {

			$ePass = $this->subscribeCount();
			$this->pay(\selling\SaleLib::getById($ePass['sale']['id']), $paid);
			$this->doneDeliveries($ePass, 4);
			$this->cancelAfter($ePass, 4);

			return $this->readPayment($ePass);

		};

		$owed = $read(10.0, $ePassOwed);

		$this->assertEquals('Prochaine échéance le '.\util\DateUi::numeric($this->getPayment($ePassOwed, 2)['dueAt']).' 20,00 € en tout après l\'avoir, 10,00 € réglés', $owed, '10 € réglés, il en doit encore 10');
		$this->assertEquals('Réglé en entier 20,00 € après l\'avoir', $read(20.0), '20 € réglés, soldé');
		$this->assertEquals('10,00 € à rembourser 20,00 € en tout après l\'avoir, 30,00 € réglés', $read(30.0), '30 € réglés, 10 à rendre');

		$ePassUntouched = $this->subscribeCount();
		$this->assertTrue(PassLib::cancel(new Pass(['id' => $ePassUntouched['id'], 'canceledReason' => NULL, 'cancelEnd' => 0])), 'décor : résilié sans livraison faite');

		$this->assertEquals('Rien à régler', $this->readPayment($ePassUntouched), 'rien de livré ni de reçu');

		$ePassRefunded = $this->createSettled(0);
		$this->assertTrue(PassLib::cancel(new Pass(['id' => $ePassRefunded['id'], 'canceledReason' => NULL, 'cancelEnd' => 0])), 'décor : facturé, résilié sans livraison faite');

		$this->assertEquals('30,00 € à rembourser Rien de dû après l\'avoir, 30,00 € réglés', $this->readPayment($ePassRefunded), 'rien de livré, 30 € à rendre');

		$this->refund($ePassRefunded, 30.0);

		$this->assertEquals('Rien à régler', $this->readPayment($ePassRefunded), 'rien de livré, tout est rendu');

	}

	/** Rien de réglé et la 1re échéance à venir : ni la fiche ni la console ne réclament, là où le prix entier reste à régler. */
	public function testUpcomingNotOwed(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);

		$this->assertEquals(30.0, $this->getRecordData($ePass)['paymentRemaining'], 'témoin : les 30 € restent à régler');
		$this->assertEquals(['', ''], $this->readOwed($ePass), 'aucune échéance due');

		$this->setClock($this->getPayment($ePass, 2)['dueAt'].' 12:00:00');

		$this->assertEquals([
			s("{value} en retard", \util\TextUi::money(10.0)).' '.s("sur {value} à régler", \util\TextUi::money(20.0)),
			\util\TextUi::money(20.0)
		], $this->readOwed($ePass), 'le jour de la 2e échéance : les deux premières, jamais la 3e');
		$this->assertEquals(PassUi::getPaymentDeadline($this->getPayment($ePass, 1)['dueAt']), $this->renderRecordHead($ePass)[0][2], 'la rangée dit la plus ancienne');

	}

	/** Réglé en une fois, 10 € déjà encaissés par un prestataire : il doit 20 €, sans échéance, depuis sa souscription. */
	public function testOwedInOnePayment(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT]), ['startAt' => NULL]);
		$this->pay(\selling\SaleLib::getById($ePass['sale']['id']), 10.0, collected: TRUE);

		$ePassRecord = $this->getRecordData($ePass);

		$this->assertTrue($ePassRecord['cPayment']->empty(), 'témoin : aucune échéance');
		$this->assertEquals([s("{value} à régler", \util\TextUi::money(20.0)), \util\TextUi::money(20.0)], $this->readOwed($ePass), 'la fiche et la console : le prix moins le reçu');
		$this->assertEquals('20,00 € à régler sans échéance En une fois, 10,00 € réglés sur 30,00 €', $this->readPayment($ePass), 'la rangée dit le reçu et le prix');

	}

	/**
	 * 30 € réglés, une livraison annulée et ses 5 € rendus, puis 10 € repris : il doit 10 €, à la 3e échéance, que la fiche
	 * et la console réclament ensemble à son jour.
	 */
	public function testOwedAfterCreditNote(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->createSettled(1);
		$this->refund($ePass, 5.0);
		$this->pay($this->getFinal($ePass), -10.0);

		$this->assertEquals([[10.0, TRUE], [10.0, TRUE], [10.0, FALSE]], $this->readPayments($ePass), 'témoin : sa 3e échéance n\'est plus réglée');
		$this->assertEquals(['', ''], $this->readOwed($ePass), 'son échéance à venir');

		$this->setClock($this->getPayment($ePass, 3)['dueAt'].' 12:00:00');

		$this->assertEquals([s("{value} à régler", \util\TextUi::money(10.0)), \util\TextUi::money(10.0)], $this->readOwed($ePass), 'le jour de son échéance');

	}

	/**
	 * Trop réglé et sa facture finale marquée « Ne sera pas payé » : en cours, terminé ou résilié, la fiche dit la somme à
	 * rendre avant la marque, et ouvre son geste. La ligne du premier dans la console dit la même somme.
	 */
	public function testOverpaidBeforeNeverPaid(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->createSettled(1);
		$ePassClosed = $this->createSettled(1);
		$this->doneDeliveries($ePassClosed, 5);
		$ePassCanceled = $this->createSettled(0);
		$this->doneDeliveries($ePassCanceled, 4);
		$this->cancelAfter($ePassCanceled, 4);

		foreach([
			'en cours' => [$ePass, '', 5.0],
			'terminé' => [$ePassClosed, s("Terminé le {value}", \util\DateUi::numeric(self::TODAY)), 5.0],
			'résilié' => [$ePassCanceled, s("Résilié le {value}", \util\DateUi::numeric(self::TODAY)), 10.0],
		] as $case => [$ePassOverpaid, $state, $overpaid]) {

			// Écrit sans build() : seul compte ici l'ordre des deux états, la marque posée depuis le panneau de règlement
			// supprimant les règlements qui le peuvent
			\selling\Invoice::model()->update($this->getFinal($ePassOverpaid), ['paymentStatus' => \selling\Invoice::NEVER_PAID]);

			$this->assertTrue($this->getRecordData($ePassOverpaid)->isNeverPaid(), $case.' : témoin, la marque est lue');
			$this->assertEquals([$state, s("Règlement"), s("{value} à rembourser", \util\TextUi::money($overpaid))], $this->readState($ePassOverpaid), $case.' : le titre et la rangée');
			$this->assertTrue(str_ends_with($this->readPayment($ePassOverpaid), ' '.$this->getNeverPaid()), $case.' : la marque après la somme');
			$this->assertTrue(str_contains($this->renderRecordHead($ePassOverpaid)[1], 'href="/pass/pass:refund?id='.$ePassOverpaid['id'].'"'), $case.' : le geste');

		}

		$this->assertTrue(str_contains($this->readConsoleRow($ePass), '5,00 € à rembourser'), 'la ligne de la console');

	}

	/**
	 * 30 € réglés, une livraison annulée, ses 5 € rendus : la rangée dit le règlement net de ce qui est rendu, et la somme
	 * des lignes du bloc « Règlements », le reçu moins le remboursé, retombe sur elle.
	 */
	public function testSettledNetOfRefund(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->createSettled(1);
		$method = \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first()['name'];

		$this->assertEquals('5,00 € à rembourser 25,00 € en tout après l\'avoir, 30,00 € réglés', $this->readPayment($ePass), 'témoin : 30 € réglés avant le remboursement');
		$this->assertEquals(['30,00 € réglé le 05/12/2026 · '.$method], $this->readRecordRows($this->renderRecordHead($ePass)[1], 'payments'), 'témoin : une ligne');

		$this->refund($ePass, 5.0);

		$body = $this->renderRecordHead($ePass)[1];

		$this->assertEquals('Réglé en entier 25,00 € après l\'avoir', $this->readPayment($ePass), 'ce que l\'abonnement vaut encore, réglé');
		$this->assertEquals([
			'30,00 € réglé le 05/12/2026 · '.$method,
			'5,00 € remboursé le 05/12/2026 · '.$method,
		], $this->readRecordRows($body, 'payments'), '30 € moins 5 €');
		$this->assertTrue(str_starts_with($this->readRecordItem($body, s("Montant")), '30,00 € 5,00 € déduits par avoir'), 'le montant garde le prix et dit ce que l\'avoir en déduit');

	}

	/** Un règlement sans date se dit sans jour, sur la fiche comme sur la commande du client. */
	public function testSettledWithoutDate(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribeCount($this->getPaid(self::TODAY));

		$method = \payment\Payment::model()
			->select(['method' => ['name']])
			->whereSale($ePass['sale'])
			->get()['method']['name'];

		$read = fn() => $this->readRecordRows($this->renderRecordHead($ePass)[1], 'payments')[0];

		$this->assertEquals('10,00 € réglé le 05/12/2026 · '.$method, $read(), 'témoin : la ligne dit le jour du règlement');

		// Sans build() : le panneau demande la date de tout règlement, que la colonne admet vide
		\payment\Payment::model()
			->whereSale($ePass['sale'])
			->update(['paidAt' => NULL]);

		$this->assertEquals('10,00 € réglé · '.$method, $read(), 'la ligne ne dit plus de jour');

		[, $html] = $this->renderCustomer($ePass);

		$this->assertEquals([TRUE, FALSE], [str_contains($html, s("Réglée")), str_contains($html, 'pass-payment-on')], 'la commande du client non plus');

	}

	// La fin de l'abonnement que dit le titre, puis le libellé et la valeur de la première rangée en avant
	private function readState(Pass $ePass): array {

		[$head, , $title] = $this->renderRecordHead($ePass);

		return [
			(preg_match('/<div class="util-page-header-context"><b>([^<]*)<\/b><\/div>/', $title, $end) === 1) ? $end[1] : '',
			$head[0],
			$head[1]
		];

	}

	private function readPayment(Pass $ePass): string {
		return $this->readRecordItem($this->renderRecordHead($ePass)[1], s("Règlement"));
	}

	// La somme que la fiche réclame en avant, puis celle de la console, vide pour celle qui n'en dit rien
	private function readOwed(Pass $ePass): array {

		[$label, $value] = $this->renderRecordHead($ePass)[0];

		$ePassConsole = $this->getOwedPasses($this->getConsoleData()->owed)[$ePass['id']] ?? NULL;

		return [
			($label === s("Règlement")) ? $value : '',
			($ePassConsole === NULL) ? '' : \util\TextUi::money($ePassConsole['owed']),
		];

	}

	// Ce que dit la ligne de l'abonnement dans l'onglet « Abonnés »
	private function readConsoleRow(Pass $ePass): string {

		[, $html] = $this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id'], 'tab' => 'passes']);

		return self::readRendered($this->findRendered($html, '.util-table-row:has(a[href="'.PassUi::url($ePass).'?origin=console"])')->innerHTML);

	}

	private function getNeverPaid(): string {
		return \payment\PaymentTransactionUi::getPaymentStatusLabel(\selling\Sale::NEVER_PAID, isRefund: FALSE);
	}

	private function getPayment(Pass $ePass, int $position): Payment {
		return PaymentLib::getByPass($ePass)->find(fn(Payment $e) => $e['position'] === $position)->first();
	}

	private function getFinal(Pass $ePass): \selling\Invoice {
		return \selling\InvoiceLib::getById(\selling\SaleLib::getById($ePass['sale']['id'])['invoice']['id']);
	}

	private function subscribeCount(array $input = []): Pass {
		return $this->subscribe($this->createOffer(['type' => Offer::COUNT]), ['startAt' => NULL, 'payments' => 3] + $input);
	}

	// En cours, 30 € réglés d'un coup, ce qui émet la finale, puis les `$canceled` dernières livraisons annulées
	private function createSettled(int $canceled): Pass {

		$ePass = $this->subscribeCount();
		$this->pay(\selling\SaleLib::getById($ePass['sale']['id']), 30.0);

		for($position = 6; $position > 6 - $canceled; $position--) {
			$this->cancelDelivery($ePass, $position);
		}

		return PassLib::getById($ePass['id']);

	}

	private function doneDeliveries(Pass $ePass, int $number): void {

		foreach($this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] <= $number and $e['status'] === Delivery::PLANNED) as $eDelivery) {
			$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : livraison faite');
		}

	}

	private function cancelDelivery(Pass $ePass, int $position): void {
		$this->assertTrue(DeliveryLib::cancel($this->getDelivery($ePass, $position)), 'décor : la livraison '.$position.' annulée');
	}

	private function cancelAfter(Pass $ePass, int $position): void {

		$this->assertTrue(PassLib::cancel(new Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Déménagement',
			'cancelEnd' => $this->getDelivery($ePass, $position)['id']
		])), 'décor : résilié après la livraison '.$position);

	}

	private function getDelivery(Pass $ePass, int $position): Delivery {
		return $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === $position)->first();
	}

	// Un règlement noté sur la vente ou sur sa finale, négatif quand il est repris au client, `$collected` pour celui
	// qu'un prestataire a déjà encaissé
	private function pay(\selling\Sale|\selling\Invoice $eElement, float $amount, bool $collected = FALSE): void {

		self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection($eElement, new \Collection([new \payment\Payment([
			'structure' => $this->eStructure,
			'method' => \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first(),
			'amountIncludingVat' => $amount,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date(),
		])]), $collected));

	}

	// « Noter le remboursement » de `$amount`, tel que son panneau le poste
	private function refund(Pass $ePass, float $amount): void {

		$action = $this->runOpen(fn() => $this->runPage('pass/pass', 'doRefund', 'POST', ['id' => (string)$ePass['id']] + $this->getRefundPosted($amount)));
		$this->assertTrue($action instanceof \ReloadAction, 'le remboursement passe : '.json_encode($this->describeAction($action)));

	}

	private static function addDays(string $date, int $days): string {
		return date('Y-m-d', strtotime($date.' '.sprintf('%+d', $days).' days'));
	}

}
?>
