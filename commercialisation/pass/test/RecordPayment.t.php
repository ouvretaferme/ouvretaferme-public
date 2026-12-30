<?php
namespace pass;

/**
 * Ce que la fiche d'un abonnement dit de son règlement :
 *
 * - en plusieurs fois, réglé en partie ou pas du tout, sa rangée « Règlement » met en avant le reste dû, celui de la
 *   console et du filtre « Reste dû » (`Pass::getOwedToDate()`), et non ce qui reste à régler sur le prix : une échéance se
 *   doit dès son jour, à venir elle n'est pas encore due ; en une fois, son échéance est celle de sa première livraison
 *   (`PaymentOnce`) ;
 * - marqué « Ne sera pas payé », sur sa vente ou sur sa facture, la rangée ne demande plus rien et dit la marque ;
 * - « Résilier » se ferme sur la fiche, à l'ouverture de son panneau et à l'envoi, tant qu'une pièce de la souscription
 *   attend sa génération ; résilié, où le geste ne reviendra pas, la fiche n'en montre rien.
 *
 * Lancement : dev/test package=pass file=RecordPayment
 */
class RecordPaymentTest extends PassFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F2;

	/**
	 * 30 € en trois échéances, la première réglée à l'ajout : la veille de la deuxième, la fiche ne demande rien ; le jour
	 * même et le lendemain, elle demande cette échéance, le reste dû de la console, à régler, puis en retard.
	 */
	public function testOwedHead(): void {

		$this->setClock('2026-11-29');

		$eOffer = $this->createOffer(['name' => 'Panier du jeudi', 'deliveries' => 6, 'weekday' => 4, 'price' => 30.0]);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-03', 'payments' => 3] + $this->getPaid('2026-11-29'));

		$cPayment = PaymentLib::getByPass($ePass);
		$this->assertEquals(3, $cPayment->count(), 'décor : trois échéances');

		$dueSecond = $cPayment->find(fn(Payment $e) => $e['position'] === 2)->first()['dueAt'];

		// La veille de la deuxième échéance, rien n'est dû
		$this->setClock(date('Y-m-d', strtotime($dueSecond.' - 1 day')));

		$data = $this->getRecordPageData($ePass);
		$this->assertTrue($data->e['paymentPaid'] > 0.0 and $data->e['paymentRemaining'] > 0.0, 'décor : un premier règlement, le prix pas encore réglé');
		$this->assertEquals(0.0, $data->e['owed'], 'la veille, rien n\'est dû');

		[$head, $body] = $this->renderRecordHead($ePass);
		$this->assertEquals([s("Livraisons"), s("{value} à livrer", 6), '', FALSE], $head, 'la fiche met en avant ce qui reste à livrer');
		$this->assertEquals('Prochaine échéance le '.\util\DateUi::numeric($dueSecond).' En 3 fois, 10,00 € réglés sur 30,00 €', $this->readRecordItem($body, s("Règlement")), 'la rangée dit la prochaine échéance et le reçu');

		// Due dès son jour, la deuxième échéance le reste le lendemain, la troisième étant à venir
		foreach(['le jour même' => $dueSecond, 'le lendemain' => date('Y-m-d', strtotime($dueSecond.' + 1 day'))] as $case => $date) {

			$this->setClock($date);

			$data = $this->getRecordPageData($ePass);

			$this->assertTrue($data->e['paymentRemaining'] > 10.0, 'décor : '.$case.', la troisième échéance reste aussi à régler');
			$this->assertEquals([10.0, 10.0], [$data->e['owed'], $this->getConsoleOwed($ePass)], $case.' : la deuxième échéance, sur la fiche comme sur la console');

			$owed = ($date === $dueSecond) ? s("{value} à régler", \util\TextUi::money(10.0)) : s("{value} en retard", \util\TextUi::money(10.0));

			$this->assertEquals([s("Règlement"), $owed, PassUi::getPaymentDeadline($dueSecond), TRUE], $this->renderRecordHead($ePass)[0], $case.' : la fiche demande le reste dû, et non le reste du prix');

		}

	}

	/**
	 * 30 € en trois échéances, aucune réglée : la première passée, la fiche demande cette échéance, le reste dû de la console,
	 * et non le prix entier.
	 */
	public function testOwedHeadNothingPaid(): void {

		$this->setClock('2026-11-29');

		$eOffer = $this->createOffer(['name' => 'Panier du jeudi', 'deliveries' => 6, 'weekday' => 4, 'price' => 30.0]);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-03', 'payments' => 3]);

		$cPayment = PaymentLib::getByPass($ePass);
		$this->assertEquals(3, $cPayment->count(), 'décor : trois échéances');

		$dueFirst = $cPayment->find(fn(Payment $e) => $e['position'] === 1)->first()['dueAt'];
		$dueSecond = $cPayment->find(fn(Payment $e) => $e['position'] === 2)->first()['dueAt'];

		$this->setClock(date('Y-m-d', strtotime($dueFirst.' + 1 day')));
		$this->assertTrue(\Clock::date() < $dueSecond, 'décor : la deuxième échéance à venir');

		$data = $this->getRecordPageData($ePass);
		$owedConsole = $this->getConsoleOwed($ePass);

		$this->assertEquals(0.0, $data->e['paymentPaid'], 'décor : rien n\'est réglé');
		$this->assertEquals(10.0, $owedConsole, 'la console doit la première échéance');
		$this->assertEquals($owedConsole, $data->e['owed'], 'la fiche lit le reste dû de la console');

		$this->assertEquals([s("Règlement"), s("{value} en retard", \util\TextUi::money(10.0)), PassUi::getPaymentDeadline($dueFirst), TRUE], $this->renderRecordHead($ePass)[0], 'la fiche demande le reste dû, et non le prix entier');

	}

	/**
	 * La même, sa première échéance passée, puis « Ne sera pas payé » sur la vente : la fiche ne demande plus rien et dit la
	 * marque, là où la console ne compte plus rien. Le bloc « Règlements » ne réclame plus aucune échéance.
	 */
	public function testNeverPaidHead(): void {

		$this->setClock('2026-11-29');

		$eOffer = $this->createOffer(['name' => 'Panier du jeudi', 'deliveries' => 6, 'weekday' => 4, 'price' => 30.0]);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-03', 'payments' => 3]);

		$dueFirst = PaymentLib::getByPass($ePass)->find(fn(Payment $e) => $e['position'] === 1)->first()['dueAt'];

		$this->setClock(date('Y-m-d', strtotime($dueFirst.' + 1 day')));

		[$head, $body] = $this->renderRecordHead($ePass);

		$this->assertEquals([s("Règlement"), s("{value} en retard", \util\TextUi::money(10.0)), PassUi::getPaymentDeadline($dueFirst), TRUE], $head, 'témoin : la fiche demande la première échéance');
		$this->assertEquals(3, count($this->getRecordRows($body, 'payments')), 'témoin : le bloc dit les trois échéances');

		\payment\PaymentTransactionLib::updateNeverPaid(\selling\SaleLib::getById($ePass['sale']['id']));

		$status = \payment\PaymentTransactionUi::getPaymentStatusLabel(\selling\Sale::NEVER_PAID, isRefund: FALSE);

		[$head, $body] = $this->renderRecordHead($ePass);

		$this->assertEquals([s("Livraisons"), s("{value} à livrer", 6), '', FALSE], $head, 'la fiche ne demande plus rien');
		$this->assertTrue(str_starts_with($this->readRecordItem($body, s("Règlement")), $status), 'la rangée dit la marque');
		$this->assertEquals([], $this->getRecordRows($body, 'payments'), 'et le bloc ne réclame plus d\'échéance');
		$this->assertEquals(0.0, $this->getRecordPageData($ePass)->e['owed'], 'le reste dû de la console : rien');

	}

	/**
	 * Facturé puis résilié après une livraison, rien de réglé : il doit cette livraison, 5 € des 30 €. Sa facture marquée « Ne
	 * sera pas payée », que sa vente ne porte pas, la fiche ne demande plus rien, et la rangée « Règlement » dit la marque.
	 */
	public function testNeverPaidInvoiceHead(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL]);
		$eDelivery = $this->getDeliveries($ePass)->first();

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::done($eDelivery)), 'décor : une livraison faite');
		self::createInvoices($ePass['sale']);
		$this->assertTrue($this->runOpen(fn() => PassLib::cancel(new Pass(['id' => $ePass['id'], 'canceledReason' => NULL, 'cancelEnd' => $eDelivery['id']]))), 'décor : résilié après elle');

		$eInvoice = \selling\SaleLib::getById($ePass['sale']['id'])['invoice'];

		if($this->assertDecorPresent($eInvoice->notEmpty(), 'la facture finale') === FALSE) {
			return;
		}

		$status = \payment\PaymentTransactionUi::getPaymentStatusLabel(\selling\Sale::NEVER_PAID, isRefund: FALSE);
		$dueAt = $this->getDeliveries($ePass)->first()['date'];

		[$head, $body] = $this->renderRecordHead($ePass);

		$this->assertEquals([s("Règlement"), s("{value} à régler", \util\TextUi::money(5.0)), PassUi::getPaymentDeadline($dueAt), TRUE], $head, 'témoin : la fiche demande la livraison faite');
		$this->assertFalse(str_contains($this->getRecordItems($body)[s("Règlement")], $status), 'témoin : la rangée « Règlement » ne dit aucune marque');

		\payment\PaymentTransactionLib::updateNeverPaid(\selling\InvoiceLib::getById($eInvoice['id']));

		[$head, $body] = $this->renderRecordHead($ePass);

		$this->assertEquals(['', '', '', FALSE], $head, 'la fiche ne met plus rien en avant');
		$this->assertTrue(str_contains($this->getRecordItems($body)[s("Règlement")], $status), 'la rangée « Règlement » dit la marque');

	}

	/**
	 * Le second acompte attend sa génération : la fiche garde « Résilier » éteint, avec sa raison, le panneau rend cette
	 * raison au lieu d'annoncer des avoirs où l'acompte manque, et l'envoi est refusé sans rien écrire. L'acompte généré,
	 * le geste revient.
	 */
	public function testCancelWaiting(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL, 'payments' => 3] + $this->getPaid(\Clock::date()));
		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);

		$this->addPayment($eSale, 10.0);

		$link = 'href="/pass/pass:cancel?id='.$ePass['id'].'"';
		$waiting = s("Résilier l'abonnement").'</div><div class="util-item-more">'.s("Une facture ou un avoir de cet abonnement est en cours de création.").'</div>';

		[, $html] = $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']]);
		$this->assertTrue(str_contains($html, $link), 'témoin : les acomptes générés, la fiche ouvre le panneau');

		$eInvoice = \selling\Invoice::model()
			->select('id')
			->whereDepositSale($eSale)
			->sort(['id' => SORT_DESC])
			->get();

		// Remis en attente de la passe des factures sans `build()`, qui ne vérifierait que l'enum : `status` et
		// `generation` ne sont posés que par la passe
		\selling\Invoice::model()->update($eInvoice, ['status' => \selling\Invoice::CONFIRMED, 'generation' => \selling\Invoice::WAITING]);

		[, $html] = $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']]);
		$this->assertTrue(str_contains($html, $waiting), 'la fiche garde le geste avec sa raison');
		$this->assertFalse(str_contains($html, $link), 'éteint, sans lien vers le panneau');

		$this->runOpen(function() use($ePass) {

			$refused = [\FailAction::class, ['Pass::cancel.depositWaiting']];

			$this->assertEquals($refused, $this->describeAction($this->runPage('pass/pass', 'cancel', 'GET', ['id' => $ePass['id']])), 'le panneau dit pourquoi');
			$this->assertEquals($refused, $this->describeAction($this->runPage('pass/pass', 'doCancel', 'POST', ['id' => $ePass['id'], 'end' => 0, 'canceledReason' => ''] + $this->getPaid(\Clock::date()))), 'l\'envoi aussi');

		});

		$this->assertEquals(Pass::ACTIVE, PassLib::getById($ePass['id'])['status'], 'rien n\'est écrit');

		$this->generateDeposits($eSale);

		[, $html] = $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']]);
		$this->assertTrue(str_contains($html, $link), 'l\'acompte généré, la fiche rouvre le geste');
		$this->assertFalse(str_contains($html, $waiting), 'sans la raison');

		$this->assertTrue($this->runOpen(fn() => $this->runPage('pass/pass', 'cancel', 'GET', ['id' => $ePass['id']])) instanceof \ViewAction, 'et le panneau s\'ouvre');

	}

	/** Résilié, l'avoir de son acompte attend sa génération : la fiche ne montre ni le geste éteint, ni sa raison. */
	public function testCanceledWaiting(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL, 'payments' => 3] + $this->getPaid(\Clock::date()));

		$this->cancelUndelivered($ePass);

		$eInvoiceCredit = \selling\Invoice::model()
			->select(['generation'])
			->whereDepositSale($ePass['sale'])
			->whereCreditNoteOf('!=', NULL)
			->get();

		if($this->assertDecorPresent($eInvoiceCredit->notEmpty() and $eInvoiceCredit['generation'] === \selling\Invoice::WAITING, 'l\'avoir de l\'acompte attend sa génération') === FALSE) {
			return;
		}

		[, $html] = $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']]);

		$this->assertEquals([FALSE, FALSE], [
			str_contains($html, s("Résilier l'abonnement")),
			str_contains($html, s("Une facture ou un avoir de cet abonnement est en cours de création.")),
		], 'ni le geste, ni sa raison');

	}

	// Ce que la page de la fiche prépare pour sa vue
	private function getRecordPageData(Pass $ePass): \stdClass {
		return $this->getViewData($this->runOpen(fn() => $this->runPage('pass/pass', '/abonnement/{id}', 'GET', ['id' => (string)$ePass['id']])));
	}

	// Le reste dû de l'abonnement sous « Reste dû », dans la console
	private function getConsoleOwed(Pass $ePass): float {

		$ePassConsole = $this->getOwedPasses($this->getConsoleData()->owed)[$ePass['id']] ?? NULL;

		$this->assertDecorPresent($ePassConsole !== NULL, 'l\'abonnement est sous « Reste dû »');

		return ($ePassConsole === NULL) ? -1.0 : $ePassConsole['owed'];

	}

	// Un règlement noté au panneau de la vente, son acompte généré
	private function addPayment(\selling\Sale $eSale, float $amount): void {

		self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($eSale['id']), new \Collection([new \payment\Payment([
			'structure' => $this->eStructure,
			'method' => \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first(),
			'amountIncludingVat' => $amount,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date(),
		])])));

	}

}
?>
