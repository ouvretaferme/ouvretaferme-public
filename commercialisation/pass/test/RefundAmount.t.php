<?php
namespace pass;

/**
 * « Résilier » et « Noter le remboursement » notent rendu le montant que leur panneau annonçait, ou rien. Un règlement
 * arrivé entre l'ouverture du panneau et sa confirmation change ce montant : le producteur n'a rendu que celui qu'il a
 * lu, et le geste est refusé sans rien écrire. Le panneau rouvert annonce le nouveau montant, et le même geste passe.
 *
 * Chaque cas poste le montant tel que le panneau rendu le porte (`getAmountPosted()`), jamais recalculé. Un règlement
 * passé au TPE entretemps est dans `CancelTerminal`.
 *
 * Sauf mention, l'offre est à 30 € pour six livraisons à la demande, 5 € par livraison, réglée en trois fois 10 €.
 *
 * Lancement : dev/test package=pass file=RefundAmount
 */
class RefundAmountTest extends InvoiceRefusedFixtureTest {

	const CHANGED = [\FailAction::class, ['Pass::refund.changed']];

	/** 19,99 € : son produit par 100 est sous 1999, et seul un arrondi le rend. */
	public function testCancel(): void {

		$ePass = $this->subscribeCount(['payments' => 2] + $this->getPaid(\Clock::date()), 39.98);

		if($this->assertDecorPresent([$this->countDeposits($this->getSale($ePass)), $this->getAmounts($ePass)] === [1, [19.99]], 'un acompte de 19,99 € facturé') === FALSE) {
			return;
		}

		$amount = $this->getAmountPosted('cancel', $ePass);

		$this->assertEquals('1999', $amount, 'le panneau poste le montant annoncé, en centimes');
		$this->assertWritten($this->cancel($ePass, $amount), 'inchangé');
		$this->assertEquals([Pass::CANCELED, [19.99, -19.99]], [PassLib::getById($ePass['id'])['status'], $this->getAmounts($ePass)], 'résilié, l\'acompte rendu');

	}

	/** Le deuxième acompte réglé après l'ouverture du panneau : noter 20 € rendus en ferait perdre 10 au client. */
	public function testCancelRaised(): void {

		$ePass = $this->subscribeCount(['payments' => 3] + $this->getPaid(\Clock::date()));

		if($this->assertDecorPresent($this->countDeposits($this->getSale($ePass)) === 1, 'un acompte facturé') === FALSE) {
			return;
		}

		$amount = $this->getAmountPosted('cancel', $ePass);
		$this->addDeposit($ePass);

		$this->assertRefused($ePass, fn() => $this->cancel($ePass, $amount), 'un acompte de plus');

		$amountReopened = $this->getAmountPosted('cancel', $ePass);

		$this->assertEquals(['1000', '2000'], [$amount, $amountReopened], 'le panneau rouvert annonce les deux acomptes');
		$this->assertWritten($this->cancel($ePass, $amountReopened), 'rouvert');
		$this->assertEquals([10.0, 10.0, -10.0, -10.0], $this->getAmounts($ePass), 'les deux acomptes rendus');

	}

	/**
	 * Sans aucune facture : une échéance réglée après l'ouverture du panneau, dont les 10 € ne suffisent plus. Rouvert, il
	 * rend les 20 € sur l'avoir de la vente, et le même panneau envoyé une seconde fois n'en écrit pas un second.
	 */
	public function testCancelNotInvoiced(): void {

		$ePass = $this->subscribeCount(['payments' => 3]);
		$this->addPayment($this->getSale($ePass), 10.0);

		$amount = $this->getAmountPosted('cancel', $ePass);
		$this->addPayment($this->getSale($ePass), 10.0);

		if($this->assertDecorPresent($this->countDeposits($this->getSale($ePass)) === 0 and $this->getSale($ePass)['invoice']->empty(), 'deux échéances réglées, sans facture') === FALSE) {
			return;
		}

		$this->assertRefused($ePass, fn() => $this->cancel($ePass, $amount), 'une échéance de plus');

		$amountReopened = $this->getAmountPosted('cancel', $ePass);

		$this->assertEquals(['1000', '2000'], [$amount, $amountReopened], 'le panneau rouvert annonce les deux échéances');
		$this->assertWritten($this->cancel($ePass, $amountReopened), 'rouvert');

		$readWritten = fn(): array => [
			\selling\Sale::model()->whereDuplicateOf($ePass['sale'])->count(),
			$this->getAmounts($ePass),
			$this->getPaidTotal($ePass),
			$this->getOverpaid($ePass),
		];

		$this->assertEquals([1, [10.0, 10.0], 0.0, 0.0], $readWritten(), 'un avoir, qui porte les 20 € rendus, et rien de plus à rendre');

		$this->assertEquals([\FailAction::class, ['Pass::cancel']], $this->describeAction($this->cancel($ePass, $amountReopened)), 'envoyé une seconde fois, il est refusé');
		$this->assertEquals([1, [10.0, 10.0], 0.0, 0.0], $readWritten(), 'et n\'écrit rien');

	}

	/** Le premier acompte rendu par son avoir après l'ouverture du panneau : il n'y a plus que 10 € à rendre. */
	public function testCancelLowered(): void {

		$ePass = $this->subscribeCount(['payments' => 3] + $this->getPaid(\Clock::date()));
		$this->addDeposit($ePass);

		if($this->assertDecorPresent($this->countDeposits($this->getSale($ePass)) === 2, 'deux acomptes facturés') === FALSE) {
			return;
		}

		$amount = $this->getAmountPosted('cancel', $ePass);

		$this->creditFirstDeposit($ePass);
		$this->generateDeposits($this->getSale($ePass));

		$this->assertRefused($ePass, fn() => $this->cancel($ePass, $amount), 'un acompte de moins');

		$amountReopened = $this->getAmountPosted('cancel', $ePass);

		$this->assertEquals(['2000', '1000'], [$amount, $amountReopened], 'le panneau rouvert n\'annonce plus que l\'acompte restant');
		$this->assertWritten($this->cancel($ePass, $amountReopened), 'rouvert');
		$this->assertEquals(Pass::CANCELED, PassLib::getById($ePass['id'])['status'], 'résilié');

	}

	/**
	 * Aucun acompte à l'ouverture du panneau, qui ne demande donc aucun mode, puis un acompte réglé. Le montant manque
	 * aussi quand le mode est posté sans lui, d'un panneau rendu avant que le montant ne parte avec.
	 */
	public function testCancelMissing(): void {

		$ePass = $this->subscribeCount(['payments' => 3]);

		$this->assertEquals(NULL, $this->getAmountPosted('cancel', $ePass), 'témoin : rien à rendre, aucun montant posté');

		$this->addDeposit($ePass);

		if($this->assertDecorPresent($this->countDeposits($this->getSale($ePass)) === 1, 'un acompte facturé') === FALSE) {
			return;
		}

		$this->assertRefused($ePass, fn() => $this->cancel($ePass, NULL), 'aucun acompte annoncé');
		$this->assertRefused($ePass, fn() => $this->post('doCancel', ['id' => (string)$ePass['id'], 'end' => '0', 'canceledReason' => ''] + $this->getPaid(\Clock::date())), 'un mode sans montant');

	}

	/**
	 * Les acomptes annoncés, puis le solde réglé et la finale créée : elle est émise, et plus aucun acompte ne se rend. Résilier en
	 * ignorant le remboursement posté laisserait croire les 10 € rendus, quand la fiche en dirait 30 à rembourser.
	 */
	public function testCancelSettled(): void {

		$ePass = $this->subscribeCount(['payments' => 3] + $this->getPaid(\Clock::date()));
		$amount = $this->getAmountPosted('cancel', $ePass);

		self::runDepositsWithoutPdf($this->eStructure, fn() => $this->addPayment($this->getSale($ePass), 20.0));

		if($this->assertDecorPresent($this->countDeposits($this->getSale($ePass)) === 1 and $this->getSale($ePass)['invoice']->notEmpty(), 'un acompte facturé, puis la finale') === FALSE) {
			return;
		}

		$this->assertRefused($ePass, fn() => $this->cancel($ePass, $amount), 'soldé');

		$amountReopened = $this->getAmountPosted('cancel', $ePass);

		$this->assertEquals(['1000', NULL], [$amount, $amountReopened], 'le panneau rouvert n\'annonce plus d\'acompte à rendre');
		$this->assertWritten($this->cancel($ePass, $amountReopened), 'rouvert');
		$this->assertEquals([[10.0, 20.0], 30.0], [$this->getAmounts($ePass), $this->getOverpaid($ePass)], 'rien n\'est noté rendu, 30 € restent à rembourser');

	}

	/**
	 * Une livraison prise, faite ou laissée à faire, n'a rien à comparer : la finale reprend l'acompte facturé, et aucun
	 * remboursement n'est noté. Le montant reste dans le bloc « Aucune livraison », dont pass.js retire les champs du
	 * formulaire quand une autre livraison est choisie.
	 */
	public function testCancelTaken(): void {

		foreach(['faite' => TRUE, 'laissée à faire' => FALSE] as $label => $done) {

			$ePass = $this->subscribeCount(['payments' => 3] + $this->getPaid(\Clock::date()));
			$eDelivery = $this->getDeliveries($ePass)->first();

			if($done) {
				$this->assertTrue($this->runOpen(fn() => DeliveryLib::done($eDelivery)), 'décor : livraison faite');
			}

			$blocks = [];

			foreach($this->getPanel('cancel', $ePass)->querySelectorAll('input[name="amount"]') as $field) {
				$blocks[] = $field->closest('[data-end]')->getAttribute('data-end');
			}

			$this->assertEquals($done ? [] : ['0'], $blocks, 'une livraison '.$label.', aucun montant dans son bloc');

			$this->assertWritten($this->cancel($ePass, NULL, $eDelivery['id']), 'une livraison '.$label);
			$this->assertEquals([TRUE, [10.0]], [PassLib::getById($ePass['id'])['canceledAt'] !== NULL, $this->getAmounts($ePass)], 'une livraison '.$label.', résilié sans remboursement noté');

		}

	}

	/** Un appelant sans écran n'a pas de montant à comparer, et ne rend pas pour autant un acompte sans dire par quel mode. */
	public function testCancelWithoutMethod(): void {

		$ePass = $this->subscribeCount(['payments' => 3] + $this->getPaid(\Clock::date()));

		if($this->assertDecorPresent($this->countDeposits($this->getSale($ePass)) === 1, 'un acompte facturé') === FALSE) {
			return;
		}

		$state = $this->getState($ePass);
		$fw = new \FailWatch();

		$this->assertFalse(PassLib::cancel(new Pass(['id' => $ePass['id'], 'canceledReason' => NULL, 'cancelEnd' => 0])), 'sans mode, refusé');
		$this->assertTrue($fw->has('Pass::cancel.refund'), 'le refus demande le mode du remboursement');
		$this->assertEquals($state, $this->getState($ePass), 'sans mode, rien n\'est écrit');

	}

	/** 4,35 € en trop, une livraison sur six à 26,10 € : son produit par 100 est sous 435, comme dans `testCancel()`. */
	public function testRefund(): void {

		$ePass = $this->subscribeCount($this->getPaid(\Clock::date()), 26.1);
		$this->cancelDelivery($ePass, 3);

		if($this->assertDecorPresent($this->getOverpaid($ePass) === 4.35, 'un trop-perçu de 4,35 €') === FALSE) {
			return;
		}

		$amount = $this->getAmountPosted('refund', $ePass);

		$this->assertEquals('435', $amount, 'le panneau poste le montant annoncé, en centimes');
		$this->assertWritten($this->refund($ePass, $amount), 'inchangé');
		$this->assertEquals([21.75, 0.0], [$this->getPaidTotal($ePass), $this->getOverpaid($ePass)], 'les 4,35 € rendus, plus de trop-perçu');

	}

	/** Une autre livraison annulée après l'ouverture du panneau : noter 10 € rendus en ferait perdre 5 au client. */
	public function testRefundRaised(): void {

		$ePass = $this->createOverpaid();
		$amount = $this->getAmountPosted('refund', $ePass);

		$this->cancelDelivery($ePass, 4);

		$this->assertRefused($ePass, fn() => $this->refund($ePass, $amount), 'un trop-perçu de plus');

		$amountReopened = $this->getAmountPosted('refund', $ePass);

		$this->assertEquals(['500', '1000'], [$amount, $amountReopened], 'le panneau rouvert annonce les deux livraisons');
		$this->assertWritten($this->refund($ePass, $amountReopened), 'rouvert');
		$this->assertEquals([20.0, 0.0], [$this->getPaidTotal($ePass), $this->getOverpaid($ePass)], 'les 10 € rendus');

	}

	/**
	 * Les 10 € du panneau remboursés dans un autre onglet, puis une troisième livraison annulée : il n'y a plus que 5 €
	 * à rendre, et le premier panneau en noterait 10.
	 */
	public function testRefundLowered(): void {

		$ePass = $this->createOverpaid();
		$this->cancelDelivery($ePass, 4);

		$amount = $this->getAmountPosted('refund', $ePass);

		$this->assertWritten($this->refund($ePass, $amount), 'décor : remboursé dans l\'autre onglet');
		$this->cancelDelivery($ePass, 5);

		$this->assertRefused($ePass, fn() => $this->refund($ePass, $amount), 'un trop-perçu de moins');
		$this->assertEquals(['1000', '500'], [$amount, $this->getAmountPosted('refund', $ePass)], 'le panneau rouvert n\'annonce que la troisième');

	}

	/** Le mode et la date sans le montant, d'un panneau rendu avant que le montant ne parte avec eux. */
	public function testRefundMissing(): void {

		$ePass = $this->createOverpaid();

		$this->assertRefused($ePass, fn() => $this->post('doRefund', ['id' => (string)$ePass['id']] + $this->getPaid(\Clock::date())), 'sans montant');

	}

	/**
	 * Un montant que le panneau ne poste jamais. Lu jusqu'au premier signe illisible, « 1000 euros » vaudrait les 1000 centimes
	 * annoncés, et le geste passerait. Le même geste avec le montant du panneau passe.
	 */
	public function testMalformed(): void {

		$ePassDeposit = $this->subscribeCount(['payments' => 3] + $this->getPaid(\Clock::date()));
		$ePassOverpaid = $this->createOverpaid();

		if($this->assertDecorPresent($this->countDeposits($this->getSale($ePassDeposit)) === 1, 'un acompte facturé') === FALSE) {
			return;
		}

		foreach([
			'un texte' => ['1000 euros', '500 euros'],
			'des euros' => ['10,00', '5,00'],
			'un négatif' => ['-1000', '-500'],
			'un tableau' => [['1000'], ['500']],
		] as $label => [$amountDeposit, $amountOverpaid]) {

			$this->assertRefused($ePassDeposit, fn() => $this->cancel($ePassDeposit, $amountDeposit), '« Résilier », '.$label);
			$this->assertRefused($ePassOverpaid, fn() => $this->refund($ePassOverpaid, $amountOverpaid), '« Noter le remboursement », '.$label);

		}

		$this->assertWritten($this->refund($ePassOverpaid, $this->getAmountPosted('refund', $ePassOverpaid)), '« Noter le remboursement », témoin');
		$this->assertWritten($this->cancel($ePassDeposit, $this->getAmountPosted('cancel', $ePassDeposit)), '« Résilier », témoin');

	}

	private function subscribeCount(array $input = [], float $price = 30.0): Pass {
		return $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6, 'price' => $price]), ['startAt' => NULL] + $input);
	}

	// Une échéance de plus réglée, sa facture d'acompte générée
	private function addDeposit(Pass $ePass): void {
		self::runDepositsWithoutPdf($this->eStructure, fn() => $this->addPayment($this->getSale($ePass), 10.0));
	}

	// Un abonnement réglé en entier, dont une livraison annulée laisse 5 € à rendre
	private function createOverpaid(): Pass {

		$ePass = $this->subscribeCount($this->getPaid(\Clock::date()));
		$this->cancelDelivery($ePass, 3);

		$this->assertEquals(5.0, $this->getOverpaid($ePass), 'décor : 5 € en trop');

		return $ePass;

	}

	private function cancelDelivery(Pass $ePass, int $position): void {

		$eDelivery = $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === $position)->first();

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::cancel($eDelivery)), 'décor : livraison annulée');

	}

	private function getOverpaid(Pass $ePass): float {
		return PaymentLib::getOverpaid(PassLib::getById($ePass['id']), $this->getSale($ePass));
	}

	// Le réglé, remboursements déduits, ceux notés sur les avoirs de livraisons compris
	private function getPaidTotal(Pass $ePass): float {
		return PaymentLib::getPaid($this->getSale($ePass));
	}

	// Le montant que le panneau rendu envoie, en centimes, NULL quand il n'en poste aucun
	private function getAmountPosted(string $action, Pass $ePass): ?string {
		return $this->getPanel($action, $ePass)->querySelector('form input[name="amount"]:not([disabled])')?->getAttribute('value');
	}

	private function getPanel(string $action, Pass $ePass): \Dom\HTMLDocument {

		$html = $this->renderPanel('pass/pass', $action, ['id' => (string)$ePass['id']]);

		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', LIBXML_NOERROR);

	}

	// « Résilier » après la livraison `$end`, 0 sans livraison prise. Sans montant annoncé, le panneau ne demande aucun mode
	private function cancel(Pass $ePass, string|array|null $amount, int $end = 0): \Action {

		return $this->post('doCancel', [
			'id' => (string)$ePass['id'],
			'end' => (string)$end,
			'canceledReason' => '',
		] + (($amount === NULL) ? [] : ['amount' => $amount] + $this->getPaid(\Clock::date())));

	}

	private function refund(Pass $ePass, string|array $amount): \Action {
		return $this->post('doRefund', ['id' => (string)$ePass['id'], 'amount' => $amount] + $this->getPaid(\Clock::date()));
	}

	private function post(string $action, array $input): \Action {
		return $this->runOpen(fn() => $this->runPage('pass/pass', $action, 'POST', $input));
	}

	private function assertWritten(\Action $action, string $label): void {
		$this->assertTrue($action instanceof \ReloadAction, $label.', le geste passe : '.json_encode($this->describeAction($action)));
	}

	private function assertRefused(Pass $ePass, \Closure $post, string $label): void {

		$state = $this->getState($ePass);

		$this->assertEquals(self::CHANGED, $this->describeAction($post()), $label.', le refus dit que le montant a changé');
		$this->assertEquals($state, $this->getState($ePass), $label.', rien n\'est écrit');

	}

	// Ce que les deux gestes écriraient : l'abonnement, ses livraisons, sa vente, et les pièces et règlements de la structure
	private function getState(Pass $ePass): array {

		$ePassRead = PassLib::getById($ePass['id']);

		return [
			'pass' => [$ePassRead['status'], $ePassRead['canceledAt'], $ePassRead['canceledReason']],
			'deliveries' => array_values($this->getDeliveries($ePass)->getColumn('status')),
			'sale' => [$this->getSale($ePass)['preparationStatus'], $this->getSale($ePass)['paymentStatus']],
			'sales' => \selling\Sale::model()->whereStructure($this->eStructure)->count(),
			'invoices' => \selling\Invoice::model()->whereStructure($this->eStructure)->count(),
			'payments' => \payment\Payment::model()->whereStructure($this->eStructure)->count(),
			'paid' => $this->getPaidTotal($ePass),
		];

	}

	// Les règlements payés de la souscription, dans l'ordre où ils ont été notés, sans ceux de ses avoirs de livraisons
	private function getAmounts(Pass $ePass): array {

		return array_values(\payment\Payment::model()
			->select(['id', 'amountIncludingVat'])
			->whereSale($ePass['sale'])
			->whereStatus(\payment\Payment::PAID)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->getColumn('amountIncludingVat'));

	}

}
?>
