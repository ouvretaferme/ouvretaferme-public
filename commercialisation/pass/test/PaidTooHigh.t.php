<?php
namespace pass;

/**
 * Un règlement qui porterait ce que le client a payé au-dessus de ce qu'il doit, ses livraisons annulées déduites
 * (`PaymentLib::getPaidAmountAccepted()`), se refuse en disant ce dû et ce que le client aurait payé
 * (`Payment::passTooHigh`), résilié ou en cours : le refus d'une échéance réglée en partie (`Payment::passPartial`)
 * demanderait le montant entier d'un abonnement qui ne le doit plus. Il se lit par chaque voie qui écrit un règlement : le
 * panneau, l'API, le rapprochement bancaire et le cahier de caisse, qui ne donne pas les montants.
 *
 * En cours, un réglé qui atteint le prix est accepté quoi que doive le client (`testNetOfTheInvoice()`). Résilié à
 * trop-perçu, un enregistrement qui ne fait pas monter le réglé passe (`CanceledCorrect.t.php`).
 *
 * L'offre : 30 € pour six livraisons à la demande, 5 € par livraison, en trois échéances de 10 €.
 *
 * Lancement : dev/test package=pass file=PaidTooHigh
 */
class PaidTooHighTest extends PassFixtureTest {

	/**
	 * 10 € réglés pour 5 € dus : l'enregistrement du panneau refuse un règlement de plus, et note le remboursement des 5 € de
	 * trop. La route de la vente s'arrête avant de juger le montant : une vente facturée ne change de règlements
	 * que par sa facture.
	 */
	public function testPanelAndApi(): void {

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER);
		$eInvoice = $this->createCanceledFinal(1);

		$refusal = [['Payment::passTooHigh', 'Le client ne doit que 5,00 € en tout pour cet abonnement. Avec ces règlements, il aurait payé 11,00 €.']];

		$action = $this->postPanel($eInvoice, $eMethod, ['amountIncludingVat' => ['1'], 'status' => [\payment\Payment::PAID], 'paidAt' => [\Clock::date()]]);

		$this->assertEquals($refusal, ($action instanceof \FailAction) ? $this->readFails($action->getFailWatch()) : $this->describeAction($action), 'le panneau : 1 € de plus');

		$response = $this->callApi('PATCH', 'invoice/{id}/payments', body: ['payments' => [
			['method' => $eMethod['id'], 'amountIncludingVat' => 5.0, 'status' => \payment\Payment::PAID, 'paidAt' => \Clock::date()],
		]], get: ['id' => $eInvoice['id']]);

		// L'appel à l'API a remplacé l'utilisateur en ligne
		\user\ConnectionLib::setOnline($this->getAdmin());

		$this->assertEquals(
			[400, [['Payment::passTooHigh', 'Le client ne doit que 5,00 € en tout pour cet abonnement. Avec ces règlements, il aurait payé 15,00 €.']]],
			[$response['status'], array_map(fn(array $error) => [$error['code'], $this->getSpaced($error['message'])], $response['body'])],
			'l\'API : 5 € de plus'
		);

		$response = $this->callApi('PATCH', 'sale/{id}/payments', body: ['payments' => [
			['method' => $eMethod['id'], 'amountIncludingVat' => 5.0, 'status' => \payment\Payment::PAID, 'paidAt' => \Clock::date()],
		]], get: ['id' => first($eInvoice['sales'])]);

		\user\ConnectionLib::setOnline($this->getAdmin());

		$this->assertEquals([412, 'accept_update_payment'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'l\'API, par la vente');

		$this->assertEquals([], $this->readAmounts($eInvoice), 'la finale n\'a reçu aucun règlement');

		$action = $this->postPanel($eInvoice, $eMethod, ['amountIncludingVat' => ['-5'], 'status' => [\payment\Payment::PAID], 'paidAt' => [\Clock::date()]]);

		$this->assertTrue($action instanceof \ReloadAction, 'le panneau : le remboursement des 5 € passe : '.json_encode($this->describeAction($action)));
		$this->assertEquals([-5.0], $this->readAmounts($eInvoice), 'il est noté sur la finale');

	}

	/** Résilié sans livraison ni règlement, l'abonnement ne doit rien. */
	public function testNothingDue(): void {

		$ePass = $this->subscribeCount();

		$this->assertTrue(PassLib::cancel(new Pass(['id' => $ePass['id'], 'canceledReason' => 'Déménagement', 'cancelEnd' => 0])), 'décor : résilié');

		$this->assertEquals(
			[['Payment::passTooHigh', 'Le client ne doit rien pour cet abonnement. Avec ces règlements, il aurait payé 10,00 €.']],
			$this->getRefusal(fn() => $this->pay($this->getSale($ePass), 10.0)),
			'10 € notés sur la vente'
		);

	}

	/**
	 * En cours, 30 € réglés, une livraison annulée et ses 5 € rendus sur l'avoir, puis 10 € repris sur la finale : 15 €
	 * réglés pour 25 € dus. Le refus d'un montant trop haut compte le remboursement noté sur l'avoir, et une échéance réglée
	 * en partie garde le sien. Retirer tous les règlements passe : rien n'est rendu de plus au client
	 * (`BouncedAfterRefund.t.php`).
	 */
	public function testRunning(): void {

		$ePass = $this->subscribeCount();
		$this->pay($this->getSale($ePass), 30.0);

		$eDelivery = $this->getDeliveries($ePass)->last();
		$this->assertTrue(DeliveryLib::cancel($eDelivery), 'décor : la dernière livraison annulée');

		$action = $this->runOpen(fn() => $this->runPage('pass/pass', 'doRefund', 'POST', ['id' => (string)$ePass['id']] + $this->getRefundPosted(5.0)));
		$this->assertTrue($action instanceof \ReloadAction, 'décor : 5 € rendus : '.json_encode($this->describeAction($action)));

		$eInvoice = \selling\InvoiceLib::getById($this->getSale($ePass)['invoice']['id']);
		$this->pay($eInvoice, -10.0);

		$eSale = $this->getSale($ePass);

		if($this->assertDecorPresent(PassLib::getById($ePass['id'])['status'] === Pass::ACTIVE and PaymentLib::getPaid($eSale) === 15.0, 'un abonnement en cours, 15 € réglés net des 5 € rendus') === FALSE) {
			return;
		}

		$partial = [['Payment::passPartial', 'Un abonnement est réglé pour son montant entier, ou par échéances entières s\'il est réglé en plusieurs fois.']];

		$input = ['id' => $eInvoice['id'], 'payment' => [''], 'method' => [], 'status' => [], 'amountIncludingVat' => [], 'paidAt' => []];

		// 3 € à la place des deux règlements : les 5 € rendus sur l'avoir laisseraient le réglé sous zéro
		foreach([
			'le panneau' => fn() => \payment\PaymentTransactionLib::prepare($eInvoice, [
				'payment' => ['', ''],
				'method' => [$this->getPayment(3.0)['method']['id']],
				'status' => [\payment\Payment::PAID],
				'amountIncludingVat' => ['3'],
				'paidAt' => [\Clock::date()],
			] + $input),
			'le remplacement par 3 €' => fn() => \payment\PaymentTransactionLib::replaceCollection($eInvoice, new \Collection([$this->getPayment(3.0)])),
		] as $case => $gesture) {

			$fw = new \FailWatch();
			$gesture();

			$this->assertEquals($partial, $this->readFails($fw), $case);
			$this->assertEquals([30.0, -10.0], $this->readAmounts($eInvoice), $case.' : la finale garde ses règlements');

		}

		foreach([
			'3 €, sous l\'échéance suivante' => [3.0, $partial],
			'12 €, 2 € de trop' => [12.0, [['Payment::passTooHigh', 'Le client ne doit que 25,00 € en tout pour cet abonnement. Avec ces règlements, il aurait payé 27,00 €.']]],
			'10 €, ce qui reste dû' => [10.0, NULL],
		] as $case => [$amount, $refusal]) {
			$this->assertEquals($refusal, $this->getRefusal(fn() => $this->pay($eInvoice, $amount)), $case);
		}

		$fw = new \FailWatch();
		\payment\PaymentTransactionLib::replaceCollection($eInvoice, \payment\PaymentTransactionLib::prepare($eInvoice, $input));

		$this->assertEquals([[], []], [$this->readFails($fw), $this->readAmounts($eInvoice)], 'le panneau vidé retire tous les règlements');

	}

	/**
	 * Résilié avec deux livraisons encore à faire, 10 € réglés pour 15 € dus : 12 € de plus sont refusés, 20 € sont acceptés.
	 * Ces 20 € sont le net écrit sur le PDF de la finale, que son avoir ne change pas : le client peut les virer, et le
	 * producteur doit pouvoir noter l'argent reçu. La fiche de l'abonnement dit alors les 15 € de trop et propose d'en noter
	 * le remboursement.
	 */
	public function testNetOfTheInvoice(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL, 'payments' => 3] + $this->getPaid(\Clock::date()));
		$cDelivery = $this->getDeliveries($ePass);

		$this->assertTrue(DeliveryLib::done($cDelivery->find(fn(Delivery $e) => $e['position'] === 1)->first()), 'décor : la première livraison faite');

		$this->assertTrue(PassLib::cancel(new Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Déménagement',
			'cancelEnd' => $cDelivery->find(fn(Delivery $e) => $e['position'] === 3)->first()['id']
		])), 'décor : résilié après la troisième, à venir');

		$eInvoice = \selling\InvoiceLib::getById($this->getSale($ePass)['invoice']['id']);

		if($this->assertDecorPresent([Pass::ACTIVE, 20.0] === [PassLib::getById($ePass['id'])['status'], $eInvoice['netPriceIncludingVat']], 'l\'abonnement court encore, sa finale émise au net de 20 €') === FALSE) {
			return;
		}

		$this->assertEquals(
			[['Payment::passTooHigh', 'Le client ne doit que 15,00 € en tout pour cet abonnement. Avec ces règlements, il aurait payé 22,00 €.']],
			$this->getRefusal(fn() => $this->pay($eInvoice, 12.0)),
			'12 €, ni ce qui reste dû ni le net'
		);

		$this->assertEquals(NULL, $this->getRefusal(fn() => $this->pay($eInvoice, 20.0)), '20 €, le net de la facture');
		$this->assertEquals([20.0], $this->readAmounts($eInvoice), 'seuls les 20 € sont notés sur la finale');

		[, $body] = $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']]);
		$item = $this->readRecordItem($body, s("Règlement"));

		$this->assertTrue(str_starts_with($item, '15,00 € à rembourser'), 'la fiche dit 15 € à rembourser : '.$item);
		$this->assertTrue(str_contains($this->getRecordBlock($body, s("Règlements")), 'href="/pass/pass:refund?id='.$ePass['id'].'"'), 'et propose de noter le remboursement');

	}

	/**
	 * 10 € réglés pour 15 € dus, et 10 € attendus sur la finale. Le rapprochement bancaire refuse de passer cette ligne
	 * payée comme de créer un autre règlement, `replaceCollection()` le rejuge sous le verrou, et le panneau compte la ligne
	 * qu'il ne reposte pas.
	 */
	public function testReconciliation(): void {

		$eInvoice = $this->createCanceledFinal(3);
		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER);

		// Sans build(), qui ne pose pas de montant sur une ligne non payée : le décor reprend celle d'un paiement en ligne en attente
		$ePayment = new \payment\Payment([
			'source' => \payment\Payment::INVOICE,
			'invoice' => $eInvoice,
			'sale' => new \selling\Sale(['id' => first($eInvoice['sales'])]),
			'customer' => $eInvoice['customer'],
			'structure' => $this->eStructure,
			'method' => $eMethod,
			'methodName' => $eMethod['name'],
			'status' => \payment\Payment::NOT_PAID,
			'amountIncludingVat' => 10.0,
		]);

		\payment\Payment::model()->insert($ePayment);

		$refusal = [['Payment::passTooHigh', 'Le client ne doit que 15,00 € en tout pour cet abonnement. Avec ces règlements, il aurait payé 20,00 €.']];

		// Une opération bancaire que le rapprochement lirait : seules sa date et son identifiant sont lus
		$eCashflow = new \bank\Cashflow(['id' => 999999999, 'date' => \Clock::date()]);

		$this->assertEquals($refusal, $this->getRefusal(fn() => \payment\PaymentTransactionLib::updateCashflow(\payment\PaymentLib::getById($ePayment['id']), $eCashflow)), 'la ligne attendue, rapprochée');
		$this->assertEquals($refusal, $this->getRefusal(fn() => $this->pay($eInvoice, 10.0)), 'un règlement que le rapprochement crée');

		$fw = new \FailWatch();
		\payment\PaymentTransactionLib::replaceCollection($eInvoice, new \Collection([$this->getPayment(10.0)]));

		$this->assertEquals($refusal, $this->readFails($fw), 'un remplacement rejugé sous le verrou');
		$this->assertEquals(\payment\Payment::NOT_PAID, \payment\PaymentLib::getById($ePayment['id'])['status'], 'la ligne attendue le reste');

		// Sans build() : seule la clôture d'un exercice pose cette propriété
		\payment\Payment::model()->update($ePayment, ['closed' => TRUE]);

		$action = $this->postPanel($eInvoice, $eMethod, ['amountIncludingVat' => ['5'], 'status' => [\payment\Payment::PAID], 'paidAt' => [\Clock::date()]]);

		$this->assertEquals([['Payment::passTooHigh', 'Le client ne doit que 15,00 € en tout pour cet abonnement. Avec ces règlements, il aurait payé 25,00 €.']], ($action instanceof \FailAction) ? $this->readFails($action->getFailWatch()) : $this->describeAction($action), 'le panneau : les 5 € encore dus, avec les 10 € d\'un exercice clos qu\'il garde');

	}

	/** Le cahier de caisse ne donne pas les montants : le refus d'un abonnement résilié le dit sans eux. */
	public function testRegister(): void {

		$eInvoiceCanceled = $this->createCanceledFinal(3);
		$eSale = $this->getSale($this->subscribeCount());

		foreach([
			'résilié, 10 € pour 5 € encore dus' => [\cash\Cash::SELL_INVOICE, $eInvoiceCanceled, 10.0, [['Payment::passTooHigh', 'Ce règlement dépasse ce que le client doit encore pour cet abonnement.']]],
			'en cours, 4 € d\'une échéance de 10 €' => [\cash\Cash::SELL_SALE, $eSale, 4.0, [['Payment::passPartial', 'Un abonnement est réglé pour son montant entier, ou par échéances entières s\'il est réglé en plusieurs fois.']]],
		] as $case => [$source, $eElement, $amount, $refusal]) {

			// Le refus précède toute écriture du rapprochement, qui n'a lu que ces propriétés de la transaction
			$eTransaction = new \cash\Transaction([
				'register' => new \cash\Register(['paymentMethod' => new \payment\Method()]),
				'type' => \cash\Transaction::CREDIT,
				'amount' => $amount,
			]);

			$this->assertEquals($refusal, $this->getRefusal(fn() => \cash\TransactionLib::reconciliateWithElement($eTransaction, $source, $eElement)), $case);

		}

	}

	// Le panneau de règlement de la facture, tel qu'il poste sa seule ligne ; la dernière clé est celle de sa ligne modèle
	private function postPanel(\selling\Invoice $eInvoice, \payment\Method $eMethod, array $input): \Action {
		return $this->runPage('selling/invoice', 'doUpdatePaymentCollection', 'POST', ['id' => $eInvoice['id'], 'payment' => ['', ''], 'method' => [$eMethod['id']]] + $input);
	}

	// Un règlement noté sur la vente ou sur sa finale, comme le rapprochement bancaire le crée
	private function pay(\selling\Sale|\selling\Invoice $eElement, float $amount): void {
		self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection($eElement, new \Collection([$this->getPayment($amount)])));
	}

	private function getPayment(float $amount): \payment\Payment {

		return new \payment\Payment([
			'structure' => $this->eStructure,
			'method' => \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first(),
			'amountIncludingVat' => $amount,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date(),
		]);

	}

	private function subscribeCount(): Pass {
		return $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL, 'payments' => 3]);
	}

	private function getSale(Pass $ePass): \selling\Sale {
		return \selling\SaleLib::getById($ePass['sale']['id']);
	}

	private function readAmounts(\selling\Invoice $eInvoice): array {
		return array_values(\payment\PaymentTransactionLib::getAll($eInvoice)->getColumn('amountIncludingVat'));
	}

	// Les refus d'un geste (`readFails()`), ou `NULL` s'il passe
	private function getRefusal(\Closure $gesture): ?array {

		try {
			$gesture();
		} catch(\FailAction $action) {
			return $this->readFails($action->getFailWatch());
		}

		return NULL;

	}

	// Le code de chaque refus et le texte que lit l'utilisateur
	private function readFails(\FailWatch $fw): array {
		return array_map(fn(array $fail) => [$fail[0], $this->getSpaced($fail[1])], $fw->format());
	}

	// Les espaces insécables qu'un montant porte, en espaces ordinaires
	private function getSpaced(string $text): string {
		return strtr($text, ["\u{00A0}" => ' ', "\u{202F}" => ' ']);
	}

}
?>
