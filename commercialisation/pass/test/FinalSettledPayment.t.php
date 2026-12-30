<?php
namespace pass;

/**
 * La finale d'un abonnement que ses avoirs soldent n'attend plus de règlement (`\selling\Invoice::acceptUpdatePaymentUnsettled()`) :
 * elle se dit Soldée sans panneau de règlement (`FinalSettled.t.php`), et un règlement attendu qu'on y poserait ne se
 * dirait jamais payé, le réglé d'un abonnement résilié ne passant pas ce qui reste dû
 * (`PaymentLib::getPaidAmountAccepted()`). Quand elle n'a pas de règlement à elle, son panneau, le mode de règlement choisi
 * en groupe et la route `invoice/{id}/payments` de l'API refusent donc de changer ses règlements ; celui qu'elle porte se
 * corrige (`FinalSettledCorrect.t.php`). La finale qui doit encore les accepte, et reçoit le virement attendu. Celle à
 * trop-perçu reçoit par l'API le remboursement des 5 € de trop, ou un virement attendu qui ne la fait pas relancer ; sans
 * règlement à elle, son panneau ne s'ouvre pas, et le mode de règlement choisi en groupe s'y refuse.
 *
 * L'offre : 30 € pour six livraisons à la demande, 5 € par livraison, en trois échéances de 10 €, la première réglée.
 *
 * Lancement : dev/test package=pass file=FinalSettledPayment
 */
class FinalSettledPaymentTest extends PassFixtureTest {

	public function testSettledFinalRefusesPayments(): void {

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER);

		// Un virement attendu, sans montant, et le remboursement des 5 € de trop
		$expected = ['method' => $eMethod['id'], 'amountIncludingVat' => NULL, 'status' => \payment\Payment::NOT_PAID];
		$refund = ['method' => $eMethod['id'], 'amountIncludingVat' => -5.0, 'status' => \payment\Payment::PAID, 'paidAt' => \Clock::date()];

		foreach([
			'soldée' => [2, $expected, FALSE, FALSE, 412],
			'à trop-perçu' => [1, $refund, TRUE, FALSE, 200],
			'qui doit encore' => [3, $expected, TRUE, TRUE, 200],
		] as $case => [$done, $payment, $accepted, $isOpen, $status]) {

			$body = ['payments' => [$payment]];

			$eInvoice = $this->createCanceledFinal($done);

			$this->assertEquals($accepted, $eInvoice->acceptUpdatePaymentUnsettled(), 'la finale '.$case.' : règlements ouverts');

			$this->assertEquals($isOpen === FALSE, $this->runPage('selling/invoice', 'updatePayment', 'GET', ['id' => $eInvoice['id']]) instanceof \NotExpectedAction, 'la finale '.$case.' : le panneau de règlement se refuse');

			$response = $this->callApi('PATCH', 'invoice/{id}/payments', body: $body, get: ['id' => $eInvoice['id']]);

			$this->assertEquals($status, $response['status'], 'la finale '.$case.' : l\'API répond '.json_encode($response['body']));

			// L'appel à l'API a remplacé l'utilisateur en ligne
			\user\ConnectionLib::setOnline($this->getAdmin());

			// Le mode de règlement choisi en groupe, là où un virement est attendu : la finale à trop-perçu n'attend rien
			if($payment === $expected) {

				$action = $this->runPage('selling/invoice', 'doUpdatePaymentNotPaidCollection', 'POST', ['ids' => [$eInvoice['id']], 'paymentMethod' => $eMethod['id']]);

				$this->assertTrue($accepted ? $action instanceof \ReloadAction : $this->describeAction($action) === [\FailAction::class, ['Payment::passNothingOwed']], 'la finale '.$case.' : le mode de règlement choisi en groupe : '.json_encode($this->describeAction($action)));

			}

			if($accepted === FALSE) {
				$this->assertConcurrent($this->runPage('selling/invoice', 'doUpdatePaymentCollection', 'POST', ['id' => $eInvoice['id'], 'method' => [$eMethod['id']], 'amountIncludingVat' => [''], 'status' => [\payment\Payment::NOT_PAID]]), 'la finale soldée : l\'envoi du panneau se refuse');
				$this->assertEquals('accept_update_payment', $response['body'][0]['code'] ?? NULL, 'la finale soldée : refus de l\'état');
				$this->assertEquals(0, \payment\Payment::model()->whereInvoice($eInvoice)->count(), 'la finale soldée ne reçoit aucun règlement');
			}

		}

	}

	/**
	 * Un virement attendu, sans montant, ne fait pas monter les 10 € réglés pour 5 € dus, et l'API le pose sur la finale à
	 * trop-perçu. La facture devient non payée en base, mais dit toujours ses 5 € de trop. Échue depuis la veille, elle ne se
	 * relance pas pour autant.
	 */
	public function testOverpaidFinalAwaitsTransfer(): void {

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER);
		$eInvoice = $this->createCanceledFinal(1);

		$response = $this->callApi('PATCH', 'invoice/{id}/payments', body: ['payments' => [
			['method' => $eMethod['id'], 'amountIncludingVat' => NULL, 'status' => \payment\Payment::NOT_PAID],
		]], get: ['id' => $eInvoice['id']]);

		// L'appel à l'API a remplacé l'utilisateur en ligne
		\user\ConnectionLib::setOnline($this->getAdmin());

		$this->assertEquals(200, $response['status'], 'l\'API répond '.json_encode($response['body']));
		$this->assertEquals([[\payment\Payment::NOT_PAID, NULL]], $this->readElementPayments($eInvoice), 'le virement est attendu, sans montant');

		// Sans build() : le décor veut une facture échue la veille, ce qu'aucun formulaire ne date
		\selling\Invoice::model()->update($eInvoice, [
			'date' => date('Y-m-d', strtotime(\Clock::date().' - 2 days')),
			'dueDate' => date('Y-m-d', strtotime(\Clock::date().' - 1 day'))
		]);

		$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);
		$cInvoice = new \Collection([$eInvoice['id'] => $eInvoice]);

		if($this->assertDecorPresent([$eInvoice['status'], $eInvoice['paymentStatus'], $eInvoice['remindedAt']] === [\selling\Invoice::GENERATED, \selling\Invoice::NOT_PAID, NULL], 'en base, une facture non payée qui attend sa 1re relance') === FALSE) {
			return;
		}

		\selling\InvoiceLib::fillPaymentStatusShown($cInvoice);

		$this->assertEquals([\selling\Sale::OVERPAID, 5.0], [$eInvoice['paymentStatusShown'], $eInvoice['overpaidShown']], 'la facture dit toujours 5 € de trop-perçu');

		$eStructure = \structure\StructureLib::getById($this->eStructure['id']);
		$inReminder = fn() => \selling\InvoiceLib::getForReminder($eStructure, \selling\Invoice::REMINDER_FIRST)->contains(fn(\selling\Invoice $eInvoiceReminder) => $eInvoiceReminder->is($eInvoice));

		$this->assertFalse($inReminder(), 'la file de la 1re relance ne la retient pas');

		$fw = new \FailWatch();

		$this->assertTrue(\selling\InvoiceLib::reminderCollection($eStructure, $cInvoice, \selling\Invoice::REMINDER_FIRST)->empty(), 'le geste de la relance ne la prend pas');
		$this->assertTrue($fw->has('Invoice::noReminderFirst'), 'et dit qu\'aucune facture n\'attend la relance');

		// Sans build() : aucun geste du produit n'annule l'avoir d'une résiliation
		\selling\Sale::model()
			->whereDuplicateOf(new \selling\Sale(['id' => first($eInvoice['sales'])]))
			->update(['preparationStatus' => \selling\Sale::CANCELED]);

		$this->assertTrue($inReminder(), 'témoin : sans son avoir, elle attend sa 1re relance');

	}

	/**
	 * Une finale soldée peut ne porter aucun réglé net, son règlement remboursé (/facture 70005 en dev, +60 € et -60 €) :
	 * elle se dit alors non payée, et « Ne sera pas payée », la suppression des règlements et le « Payé » groupé
	 * passeraient la garde ordinaire. Ils la refusent, et la finale qui doit encore les garde. Le refus de « Payé » nomme la
	 * facture : une liste ouverte avant l'annulation des livraisons y mène encore.
	 */
	public function testSettledNotPaidRefusesGestures(): void {

		foreach([
			'soldée' => [2, FALSE],
			'qui doit encore' => [3, TRUE],
		] as $case => [$done, $accepted]) {

			$eInvoice = $this->createCanceledFinal($done);

			// Sans build() : l'état de paiement que la finale de 70005 porte, sans rejouer le remboursement qui l'y mène. La
			// finale garde ses 10 € réglés, que 70005 n'a plus : les gardes ne lisent que l'état de paiement, et la règle des
			// finales soldées traite non payé et payé en partie de même (`PaymentLib::getFinalsSettledFrom()`)
			\selling\Invoice::model()->update($eInvoice, ['paymentStatus' => \selling\Invoice::NOT_PAID]);

			$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);

			$this->assertEquals([TRUE, TRUE], [$eInvoice->acceptNeverPaid(), $eInvoice->acceptPayPayment()], 'la finale '.$case.' : témoin, la garde ordinaire laisse passer');

			$refusal = [\FailAction::class, ['Payment::passNothingOwed']];

			$this->assertEquals($accepted ? [\ViewAction::class] : $refusal, $this->describeAction($this->runPage('selling/invoice', 'updatePaymentStatusCollection', 'GET', ['ids' => [$eInvoice['id']]])), 'la finale '.$case.' : le panneau du Payé groupé');

			if($accepted === FALSE) {

				$this->assertEquals($refusal, $this->describeAction($this->runPage('selling/invoice', 'doUpdatePaymentStatusCollection', 'POST', ['ids' => [$eInvoice['id']], 'paidAt' => \Clock::date()])), 'la finale soldée : le Payé groupé se refuse, même sans règlement attendu');
				$this->assertConcurrent($this->runPage('selling/invoice', 'doDeletePaymentCollection', 'POST', ['id' => $eInvoice['id']]), 'la finale soldée : la suppression des règlements se refuse');
				$this->assertConcurrent($this->runPage('selling/invoice', 'doUpdateNeverPaid', 'POST', ['id' => $eInvoice['id']]), 'la finale soldée : « Ne sera pas payée » se refuse');

			}

			$response = $this->callApi('PATCH', 'invoice/{id}/neverPaid', get: ['id' => $eInvoice['id']]);

			$this->assertEquals($accepted ? 200 : 412, $response['status'], 'la finale '.$case.' : l\'API de « Ne sera pas payée » répond '.json_encode($response['body']));

			// L'appel à l'API a remplacé l'utilisateur en ligne
			\user\ConnectionLib::setOnline($this->getAdmin());

		}

	}

	private function assertConcurrent(\Action $action, string $message): void {
		$this->assertTrue($action instanceof \FailAction and $action->getFailWatch()->has('Payment::concurrent'), $message.' : '.get_class($action));
	}

}
?>
