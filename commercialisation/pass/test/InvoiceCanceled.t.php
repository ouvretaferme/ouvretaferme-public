<?php
namespace pass;

/**
 * La facture d'un abonnement résilié sans facture, puis la facture d'avoir de chacun de ses avoirs, créées une par une par
 * leur écran. Elles disent ce que la résiliation a déjà réglé entre la structure et son client. La page de la facture garde
 * une rangée « Avoir à facturer » tant qu'une facture d'avoir manque. Toutes ses livraisons annulées, l'abonnement n'a rien à
 * facturer, sauf un acompte que sa facture reprend.
 *
 * L'abonnement en cours : `InvoiceOrdinary`. Une livraison annulée, l'abonnement continuant : `CancelNotInvoiced`. L'e-mail
 * qui envoie la facture : `InvoiceMail`.
 *
 * L'offre : 240 € pour vingt-quatre livraisons de 10 € à la demande, réglée en trois fois 80 €, la première échéance le jour
 * de la souscription.
 *
 * Lancement : dev/test package=pass file=InvoiceCanceled
 */
class InvoiceCanceledTest extends CreditNoteFixtureTest {

	/**
	 * Le dû, le reste et le trop-perçu ne changent ni avec la facture ni avec la facture d'avoir. La facture se règle à la
	 * dernière échéance que la résiliation laisse.
	 */
	public function testCreated(): void {

		// Les règlements et les livraisons faites ; puis l'avoir, le net, le reste à régler, ce qui est à rendre, et l'échéance de
		// l'abonnement que prend la facture, NULL quand elle garde sa date
		$cases = [
			'rien de réglé, 3 livrées' => [[], 3, -210.0, 30.0, 30.0, 0.0, NULL],
			'soldé, 8 livrées' => [[80.0], 8, -160.0, 80.0, 0.0, 0.0, NULL],
			'50 € de trop, 3 livrées' => [[80.0], 3, -210.0, 30.0, 0.0, 50.0, NULL],
			'80 € réglés, 10 livrées' => [[80.0], 10, -140.0, 100.0, 20.0, 0.0, 1],
		];

		foreach($cases as $case => [$payments, $done, $credit, $net, $remaining, $overpaid, $due]) {

			$ePass = $this->subscribeThree();

			foreach($payments as $amount) {
				$this->addPayment($this->getSale($ePass), $amount);
			}

			$dates = array_values(PaymentLib::getByPass($ePass)->getColumn('dueAt'));
			$this->assertDecorPresent($dates[0] === \Clock::date() and $dates[1] > $dates[0] and $dates[2] > $dates[1], $case.' : trois échéances, la première du jour');

			$this->done($ePass, $done);
			$this->assertCanceled($ePass, 0.0, $case);

			$record = [$net, $remaining, $overpaid];

			$this->assertEquals($record, $this->readRecord($ePass), $case.' : décor, la fiche avant');
			$paymentsBefore = $this->readPaymentsOn($ePass);

			$this->assertEquals([s("Facturer") => TRUE], $this->readInvoiceDisc($ePass), $case.' : la fiche offre le geste');

			$dueAt = $this->getViewData($this->openInvoice($ePass['sale']))->e['passDueDate'];

			$this->assertInvoiced($ePass['sale'], $case.' : la facture créée', ['dueDate' => $dueAt]);

			$this->assertEquals([[240.0, \Clock::date(), ($due === NULL) ? \Clock::date() : $dates[$due]], []], $this->readInvoices($ePass), $case.' : au prix de l\'abonnement, sa facture d\'avoir à créer');
			$this->assertEquals($record, $this->readRecord($ePass), $case.' : la fiche dit les mêmes montants entre les deux');
			$this->assertEquals([], $this->readInvoiceDisc($ePass), $case.' : facturé, la fiche n\'a plus le geste');

			$eSaleCredit = $this->getCreditNotes($ePass)->first();

			$this->assertEquals([$this->getCreateUrl($eSaleCredit)], $this->readCreditToInvoice($ePass), $case.' : la page de la facture mène à la facture d\'avoir');

			$this->assertInvoiced($eSaleCredit, $case.' : la facture d\'avoir créée');

			$this->assertEquals([[$credit, \Clock::date(), NULL]], $this->readInvoices($ePass)[1], $case.' : du même jour, sans échéance');
			$this->assertEquals([], $this->readCreditToInvoice($ePass), $case.' : la page de la facture n\'a plus rien à facturer');
			$this->assertEquals($record, $this->readRecord($ePass), $case.' : la fiche dit les mêmes montants, après');
			$this->assertEquals($paymentsBefore, $this->readPaymentsOn($ePass), $case.' : les mêmes règlements');

		}

	}

	/** Une livraison annulée, puis l'abonnement résilié : une facture d'avoir par avoir. */
	public function testTwoCreditNotes(): void {

		$ePass = $this->subscribeThree();

		$this->done($ePass, 3);
		$this->assertTrue($this->cancelDelivery($ePass, self::DELIVERIES), 'décor : une livraison annulée');
		$this->assertCanceled($ePass, 0.0, 'décor');

		$this->assertInvoiced($ePass['sale'], 'la facture créée');

		$cSaleCredit = $this->getCreditNotes($ePass);
		$urls = $this->readCreditToInvoice($ePass);

		$this->assertEquals([TRUE, TRUE, 2], [
			in_array($this->getCreateUrl($cSaleCredit->first()), $urls, TRUE),
			in_array($this->getCreateUrl($cSaleCredit->last()), $urls, TRUE),
			count($urls)
		], 'la page de la facture a une rangée par avoir');

		$this->assertInvoiced($cSaleCredit->first(), 'la première facture d\'avoir');
		$this->assertEquals([$this->getCreateUrl($cSaleCredit->last())], $this->readCreditToInvoice($ePass), 'la seconde reste à créer');

		$this->assertInvoiced($cSaleCredit->last(), 'la seconde facture d\'avoir');

		$this->assertEquals([
			[240.0, \Clock::date(), \Clock::date()],
			[[-10.0, \Clock::date(), NULL], [-200.0, \Clock::date(), NULL]],
		], $this->readInvoices($ePass), 'une facture d\'avoir par avoir');

		$this->assertEquals([30.0, 30.0, 0.0], $this->readRecord($ePass), 'le client doit les trois livraisons faites');

	}

	/**
	 * 240 € pour huit livraisons, réglés d'avance, résilié en gardant les deux premières, aucune faite : le client doit 60 € et
	 * les a réglés, que les 180 € de l'avoir lui soient déjà rendus ou non. L'abonnement se facture sans attendre une livraison.
	 */
	public function testDeliveriesKept(): void {

		foreach(['avoir à rembourser' => 0.0, 'avoir remboursé' => 180.0] as $case => $refunded) {

			$ePass = $this->subscribeCount(self::PRICE, 8, 3);
			$this->addPayment($this->getSale($ePass), 240.0);
			$this->cancelAfter($ePass, 2);

			if($refunded > 0.0) {
				$this->assertRefunded($ePass, $refunded, $case);
			}

			$record = [60.0, 0.0, 180.0 - $refunded];

			$this->assertEquals($record, $this->readRecord($ePass), $case.' : décor, les 60 € dus sont réglés');
			$this->assertEquals([s("Facturer") => TRUE], $this->readInvoiceDisc($ePass), $case.' : la fiche offre le geste');

			$this->assertInvoiced($ePass['sale'], $case.' : la facture créée');
			$this->assertInvoiced($this->getCreditNotes($ePass)->first(), $case.' : la facture d\'avoir créée');

			$this->assertEquals([[240.0, \Clock::date(), \Clock::date()], [[-180.0, \Clock::date(), NULL]]], $this->readInvoices($ePass), $case.' : la facture d\'avoir est celle des six livraisons annulées');
			$this->assertEquals($record, $this->readRecord($ePass), $case.' : la fiche dit les mêmes montants, après');

		}

	}

	/**
	 * L'écran ouvert sur une livraison gardée et réglée, elle s'annule avant l'envoi : il n'y a plus rien à facturer, et rien
	 * ne change de ce que doit le client.
	 */
	public function testKeptCanceledMeanwhile(): void {

		$ePass = $this->subscribeThree();
		$this->addPayment($this->getSale($ePass), 240.0);
		$this->cancelAfter($ePass, 1);

		$this->assertTrue($this->openInvoice($ePass['sale']) instanceof \ViewAction, 'témoin : l\'écran s\'ouvre');

		$this->assertTrue($this->cancelDelivery($ePass, 1), 'décor : la livraison gardée annulée');

		$readState = fn(): array => [$this->readPaymentsOn($ePass), $this->readRecord($ePass)];
		$before = $readState();

		$this->assertEquals([], $this->readInvoiceDisc($ePass), 'la fiche n\'a plus le geste');
		$this->assertInvoiceRefused($ePass, 'passCanceled', 'la livraison gardée annulée');
		$this->assertEquals($before, $readState(), 'rien ne change de ce que doit le client');

	}

	/**
	 * Toutes les livraisons annulées, il n'y a rien à facturer : la vente annulée ne se facture pas plus qu'une autre, et celle
	 * que son avoir corrige en entier le dit. L'avoir le dit aussi, la facture qu'il attendrait ne se créant jamais.
	 */
	public function testNeverOffered(): void {

		$ePassCanceled = $this->subscribeThree();
		$this->assertCanceled($ePassCanceled, 0.0, 'rien de réglé ni de livré');

		$this->assertEquals(\selling\Sale::CANCELED, $this->getSale($ePassCanceled)['preparationStatus'], 'décor : la vente est annulée');
		$this->assertEquals([], $this->readInvoiceDisc($ePassCanceled), 'la vente annulée : la fiche n\'a pas le geste');
		$this->assertEquals([\NotExistsAction::class], $this->describeAction($this->openInvoice($ePassCanceled['sale'])), 'la vente annulée : l\'écran n\'existe pas');
		$this->assertEquals([\FailAction::class, ['Invoice::sales.accepted']], $this->describeAction($this->postInvoice($ePassCanceled['sale'])), 'la vente annulée : l\'envoi est refusé');

		$ePassRefunded = $this->subscribeThree();
		$this->addPayment($this->getSale($ePassRefunded), 80.0);
		$this->assertCanceled($ePassRefunded, 80.0, '80 € réglés, rien de livré');

		$this->assertEquals([\selling\Sale::DELIVERED, [0.0, 0.0, 0.0]], [$this->getSale($ePassRefunded)['preparationStatus'], $this->readRecord($ePassRefunded)], 'décor : la vente reste, corrigée en entier');
		$this->assertEquals([], $this->readInvoiceDisc($ePassRefunded), '80 € réglés, rien de livré : la fiche n\'a pas le geste');
		$this->assertInvoiceRefused($ePassRefunded, 'passCanceled', '80 € réglés, rien de livré');
		$this->assertInvoiceRefused($this->getCreditNotes($ePassRefunded)->first(), 'passCanceled', 'son avoir');

	}

	/**
	 * Toutes les livraisons annulées alors qu'un acompte est facturé : la facture le reprend, puis chaque avoir a la sienne,
	 * sans quoi la taxe de l'acompte resterait due.
	 */
	public function testDepositToTake(): void {

		$ePass = $this->subscribeCount(self::PRICE, 3, 3);
		$this->addPayment($this->getSale($ePass), 80.0);

		foreach([3, 2, 1] as $position) {
			$this->assertTrue($this->cancelDelivery($ePass, $position), 'décor : la livraison '.$position.' annulée');
		}

		$this->assertInvoiceRefused($ePass, 'passCanceled', 'témoin : sans acompte');

		self::createDeposits($ePass['sale']);

		$this->assertEquals([s("Facturer") => TRUE], $this->readInvoiceDisc($ePass), 'la fiche offre le geste');
		$this->assertInvoiceRefused($this->getCreditNotes($ePass)->first(), 'passNotInvoiced', 'un avoir, qui attend cette facture');

		$eInvoice = $this->assertInvoiced($ePass['sale'], 'la facture créée');

		$this->assertEquals([240.0, 80.0, 1], [$eInvoice['priceIncludingVat'], $eInvoice['paymentDepositAmount'], count($eInvoice['deposits'])], 'au prix de l\'abonnement, l\'acompte déduit');

		foreach($this->getCreditNotes($ePass) as $eSaleCredit) {
			$this->assertInvoiced($eSaleCredit, 'une facture d\'avoir créée');
		}

		$credited = [-80.0, \Clock::date(), NULL];

		$this->assertEquals([[240.0, \Clock::date(), \Clock::date()], [$credited, $credited, $credited]], $this->readInvoices($ePass), 'les trois factures d\'avoir rendent tout l\'abonnement');
		$this->assertEquals([0.0, 0.0, 80.0], $this->readRecord($ePass), 'rien n\'est dû, et l\'acompte est à rendre');

	}

	/**
	 * La page de la facture demande la facture d'avoir tant qu'elle manque, que le client soit remboursé ou non, et sans rien
	 * ajouter une fois qu'il l'est.
	 */
	public function testCreditToInvoice(): void {

		$ePass = $this->subscribeThree();
		$this->addPayment($this->getSale($ePass), 80.0);
		$this->done($ePass, 3);
		$this->assertCanceled($ePass, 0.0, 'décor');
		$this->assertInvoiced($ePass['sale'], 'décor : la facture');

		$eSaleCredit = $this->getCreditNotes($ePass)->first();
		$urls = [$this->getCreateUrl($eSaleCredit)];
		$row = $this->readCreditRow($ePass);

		$this->assertEquals([TRUE, $urls], [$row !== '', $this->readCreditToInvoice($ePass)], '50 € à rendre, la page demande la facture d\'avoir');

		$this->assertRefunded($ePass, 50.0, 'les 50 €');
		$this->assertEquals([$row, $urls], [$this->readCreditRow($ePass), $this->readCreditToInvoice($ePass)], 'rendus en entier, la rangée reste la même');

		$this->assertInvoiced($eSaleCredit, 'la facture d\'avoir créée');
		$this->assertEquals(['', []], [$this->readCreditRow($ePass), $this->readCreditToInvoice($ePass)], 'la rangée disparait');

	}

	// Résilié sans rien rendre au geste, les `$position` premières livraisons gardées
	private function cancelAfter(Pass $ePass, int $position): void {

		$this->assertTrue($this->runOpen(fn() => PassLib::cancel(new Pass([
			'id' => $ePass['id'],
			'canceledReason' => NULL,
			'cancelEnd' => $this->getDeliveries($ePass)->find(fn(Delivery $eDelivery) => $eDelivery['position'] === $position)->first()['id'],
		]))), 'décor : résilié après la livraison '.$position);

	}

	private function getCreateUrl(\selling\Sale $eSale): string {
		return '/selling/invoice:create?customer='.$eSale['customer']['id'].'&sale='.$eSale['id'];
	}

	private function renderInvoice(Pass $ePass): string {
		return $this->renderView('selling/invoice', '/facture/{id}', ['id' => (string)$this->getSale($ePass)['invoice']['id']])[1];
	}

	// La rangée « Avoir à facturer » de la page de la facture, vide quand la page ne l'a pas
	private function readCreditRow(Pass $ePass): string {
		return $this->readRecordItem($this->renderInvoice($ePass), s("Avoir à facturer"));
	}

	/** @return list<string> Où mènent les gestes des rangées « Avoir à facturer » de la page de la facture */
	private function readCreditToInvoice(Pass $ePass): array {

		$links = self::parseRendered($this->renderInvoice($ePass))->querySelectorAll('.util-record-item-todo a[href^="/selling/invoice:create?"]');

		return array_map(fn(\Dom\Element $link) => $link->getAttribute('href'), iterator_to_array($links, FALSE));

	}

	/**
	 * Le montant, la date et l'échéance de la facture de l'abonnement, NULL sans elle, puis de la facture d'avoir de chacun de
	 * ses avoirs qui en a une.
	 *
	 * @return array{0: ?array, 1: list<array>}
	 */
	private function readInvoices(Pass $ePass): array {

		$read = fn(\selling\Sale $eSale): ?array => $eSale['invoice']->empty() ? NULL : array_values(
			\selling\InvoiceLib::getById($eSale['invoice']['id'], \selling\Invoice::getSelection())->extracts(['priceIncludingVat', 'date', 'dueDate'])
		);

		return [
			$read($this->getSale($ePass)),
			array_values(array_filter($this->getCreditNotes($ePass)->makeArray($read), fn(?array $invoice) => $invoice !== NULL)),
		];

	}

}
?>
