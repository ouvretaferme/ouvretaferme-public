<?php
namespace pass;

/**
 * Un abonnement se facture comme une vente, par `/selling/invoice:create` et par l'API, dès la souscription :
 *
 * - la fiche y mène par « Facturer », à un seul endroit, et l'écran propose la dernière échéance de l'abonnement ;
 * - la facture porte le jour du geste, le prix de l'abonnement et ses règlements avec leurs dates, et déduit les acomptes
 *   déjà facturés ;
 * - elle est refusée, à l'écran, à l'envoi et par l'API, à un abonnement réglé par la cagnotte, et à un avoir dont
 *   l'abonnement n'a pas la sienne ;
 * - un abonnement se facture seul et sans proforma, sans facture d'acompte, et jamais avec les ventes du mois.
 *
 * L'abonnement résilié ou annulé en entier est dans `InvoiceCanceled`, l'avoir d'une livraison dans `CancelNotInvoiced`, la
 * carte du client dans `InvoiceCard`, ce que les listes et les pages proposent dans `InvoiceOffered`, l'e-mail d'envoi dans
 * `InvoiceMail`, le paiement en cours au TPE dans `CancelTerminal`, l'ordre des verrous dans `LockOrder`.
 *
 * Lancement : dev/test package=pass file=InvoiceOrdinary
 */
class InvoiceOrdinaryTest extends InvoiceRefusedFixtureTest {

	/**
	 * Trois règlements à trente jours d'écart, puis la facture : elle porte les trois et leurs dates, sans facture d'acompte.
	 * L'écran rouvert ensuite mène à elle, et un second envoi est refusé.
	 */
	public function testCreated(): void {

		$paidAt = [];

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3] + $this->getPaid(\Clock::date()), invoiced: FALSE);
		$paidAt[] = \Clock::date();

		for($i = 0; $i < 2; $i++) {

			$this->setClock(date('Y-m-d', strtotime(\Clock::date().' + 30 days')).' 10:00:00');
			$this->addPayment($this->getSale($ePass), 10.0);
			$paidAt[] = \Clock::date();

		}

		$this->setClock(date('Y-m-d', strtotime(\Clock::date().' + 1 day')).' 10:00:00');

		$eInvoice = $this->assertInvoiced($ePass['sale'], 'la facture créée');

		$this->assertEquals([
			'profile' => \selling\Invoice::FINAL,
			'status' => \selling\Invoice::GENERATED,
			'date' => \Clock::date(),
			'priceIncludingVat' => 30.0,
			'paymentStatus' => \selling\Invoice::PAID,
			'deposits' => [],
		], $eInvoice->extracts(['profile', 'status', 'date', 'priceIncludingVat', 'paymentStatus', 'deposits']), 'du jour, au prix de l\'abonnement, réglée');

		$this->assertEquals(array_map(fn(string $date) => [$date, 10.0], $paidAt), $this->readReceived($eInvoice), 'les trois règlements, chacun à sa date');
		$this->assertEquals(0, $this->countDeposits($this->getSale($ePass)), 'aucune facture d\'acompte');

		$this->assertEquals([\RedirectAction::class, \selling\InvoiceUi::url($eInvoice), 'HTTP/1.1 302 Found'], $this->describeAction($this->openInvoice($ePass['sale'])), 'l\'écran rouvert mène à la facture');
		$this->assertEquals([\FailAction::class, ['Invoice::sales.accepted']], $this->describeAction($this->postInvoice($ePass['sale'])), 'un second envoi est refusé');
		$this->assertTrue($eInvoice->is($this->getSale($ePass)['invoice']), 'la vente garde sa facture');

	}

	/** Par l'API, la facture d'un abonnement réglé en partie, puis la facture d'avoir d'une livraison annulée. */
	public function testCreatedByApi(): void {

		$ePass = $this->subscribeCount(['payments' => 3] + $this->getPaid(\Clock::date()));

		$this->assertEquals([201, []], $this->postInvoiceByApi($ePass['sale']), 'la facture');

		$eInvoice = $this->getInvoice($ePass);

		$this->assertEquals(
			[30.0, \Clock::date(), \Clock::date(), \selling\Invoice::PARTIAL_PAID],
			array_values($eInvoice->extracts(['priceIncludingVat', 'date', 'dueDate', 'paymentStatus'])),
			'au prix de l\'abonnement, à l\'échéance demandée'
		);
		$this->assertEquals([[\Clock::date(), 10.0]], $this->readReceived($eInvoice), 'avec le règlement reçu');

		$ePassCredited = $this->subscribeCount();
		$eSaleCredit = $this->createCreditNote($ePassCredited);

		$this->assertEquals([400, ['Invoice::sales.passNotInvoiced']], $this->postInvoiceByApi($eSaleCredit), 'la facture d\'avoir est refusée avant celle de son abonnement');
		$this->assertEquals([201, []], $this->postInvoiceByApi($ePassCredited['sale']), 'la facture de cet abonnement');
		$this->assertEquals([201, []], $this->postInvoiceByApi($eSaleCredit), 'puis la facture d\'avoir');

		$eInvoiceCredit = \selling\InvoiceLib::getById(\selling\SaleLib::getById($eSaleCredit['id'])['invoice']['id'], \selling\Invoice::getSelection());

		$this->assertEquals([-5.0, NULL], [$eInvoiceCredit['priceIncludingVat'], $eInvoiceCredit['dueDate']], 'au prix de la livraison annulée, sans échéance');

	}

	/**
	 * L'écran part de la dernière échéance de l'abonnement quand elle est à venir. Passée, ou l'abonnement réglé en entier, il
	 * part de la date de la facture.
	 */
	public function testDueAt(): void {

		$ePass = $this->subscribeCount(['payments' => 3] + $this->getPaid(\Clock::date()));

		$dueLast = PaymentLib::getByPass($ePass)->last()['dueAt'];
		$this->assertDecorPresent($dueLast > \Clock::date(), 'une dernière échéance à venir');

		$this->assertDueAt($ePass, $dueLast, 'la dernière échéance à venir');

		$ePassPaid = $this->subscribeCount(['payments' => 3] + $this->getPaid(\Clock::date()));
		$this->addPayment($this->getSale($ePassPaid), 20.0);

		$this->assertDueAt($ePassPaid, \Clock::date(), 'réglé en entier avant sa dernière échéance');

		$ePassLate = $this->subscribeCount(['payments' => 3] + $this->getPaid(\Clock::date()));

		$this->setClock(date('Y-m-d', strtotime($dueLast.' + 10 days')).' 10:00:00');

		$this->assertDueAt($ePassLate, \Clock::date(), 'la dernière échéance passée');

	}

	/**
	 * À la demande et réglé en une fois, l'abonnement n'a pas d'échéance avant sa première livraison : l'écran propose le délai
	 * de la configuration, celui de toute vente.
	 */
	public function testDueAtWithoutPayments(): void {

		\selling\ConfigurationLib::updateProperty($this->eStructure, 'invoiceDue', TRUE);
		\selling\ConfigurationLib::updateProperty($this->eStructure, 'invoiceDueDays', 30);
		\selling\ConfigurationLib::updateProperty($this->eStructure, 'invoiceDueMonth', FALSE);

		try {

			$ePass = $this->subscribeCount();
			$this->assertDecorPresent(PaymentLib::getByPass($ePass)->empty(), 'aucune échéance');

			$dueAt = date('Y-m-d', strtotime(\Clock::date().' + 30 days'));

			$this->assertEquals($dueAt, $this->readDueAt($this->createOrdinarySale()), 'témoin : le délai d\'une vente');
			$this->assertDueAt($ePass, $dueAt, 'sans échéance');

		} finally {
			// La configuration est gardée en mémoire par structure, et l'annulation de la transaction n'y touche pas
			\selling\ConfigurationLib::forget($this->eStructure);
		}

	}

	/**
	 * Un acompte en attente de génération diffère la facture. Généré, elle le déduit, et ne porte que les règlements reçus
	 * depuis.
	 */
	public function testDepositsTaken(): void {

		$ePass = $this->subscribeCount(['payments' => 3] + $this->getPaid(\Clock::date()));
		self::createDeposits($this->getSale($ePass), generated: FALSE);

		$this->assertEquals([\FailAction::class, ['Invoice::depositWaiting']], $this->describeAction($this->postInvoice($ePass['sale'])), 'l\'acompte en attente, l\'envoi est refusé');
		$this->assertTrue($this->getSale($ePass)['invoice']->empty(), 'rien n\'est écrit');

		$this->generateDeposits($this->getSale($ePass));

		$deposits = $this->readDeposits($ePass);
		$this->assertDecorPresent(count($deposits) === 1, 'l\'acompte du premier règlement');

		$this->addPayment($this->getSale($ePass), 10.0);
		$this->addPayment($this->getSale($ePass), 10.0);

		$eInvoice = $this->assertInvoiced($ePass['sale'], 'la facture créée');

		$this->assertEquals(
			[30.0, 10.0, array_column($deposits, 'id')],
			[$eInvoice['priceIncludingVat'], $eInvoice['paymentDepositAmount'], $eInvoice['deposits']],
			'au prix de l\'abonnement, l\'acompte déduit'
		);
		$this->assertEquals([[\Clock::date(), 10.0], [\Clock::date(), 10.0]], $this->readReceived($eInvoice), 'avec les deux règlements reçus depuis');
		$this->assertEquals($deposits, $this->readDeposits($ePass), 'l\'acompte garde son numéro, sa date et son montant');

	}

	/** Dès la souscription, rien de réglé ni de livré, la fiche mène à l'écran, à un seul endroit. Facturé, elle ne le fait plus. */
	public function testDisc(): void {

		$ePass = $this->subscribeCount();

		$this->assertInvoiceOpened($ePass, 'rien de réglé ni de livré');

		$this->runAsSeller(function() use($ePass) {
			$this->assertEquals([], $this->readInvoiceDisc($ePass), 'le vendeur, qui ne facture pas, n\'a pas le geste');
			$this->assertEquals([\NotAllowedAction::class], $this->describeAction($this->openInvoice($ePass['sale'])), 'l\'écran lui est refusé');
			$this->assertEquals([\NotAllowedAction::class], $this->describeAction($this->postInvoice($ePass['sale'])), 'l\'envoi aussi');
		});

		$this->assertInvoiced($ePass['sale'], 'la facture créée');
		$this->assertEquals([], $this->readInvoiceDisc($ePass), 'facturé, la fiche n\'a plus le geste');

	}

	/**
	 * Un client abonné devenu point de vente ne reçoit pas de facture : la fiche de son abonnement n'a pas le geste, que
	 * l'écran refuserait.
	 */
	public function testPointOfSale(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT]), ['startAt' => NULL], eCustomerSubscribed: $this->getCustomerCollective(), invoiced: FALSE);

		$this->assertDecorPresent($ePass['customer']['destination'] === \selling\Customer::COLLECTIVE, 'un point de vente abonné');
		$this->assertEquals([], $this->readInvoiceDisc($ePass), 'la fiche n\'a pas le geste');
		$this->assertEquals([\NotExpectedAction::class], $this->describeAction($this->openInvoice($ePass['sale'])), 'l\'écran est refusé');

	}

	/** La facture acceptée, une autre est créée avant qu'elle ne s'écrive, depuis un second onglet : l'abonnement n'en a qu'une. */
	public function testInvoicedMeanwhile(): void {

		$ePass = $this->subscribeCount();

		$eInvoice = self::buildInvoiceAt($this->getSale($ePass), \Clock::date());
		$eInvoiceFirst = $this->assertInvoiced($ePass['sale'], 'décor : la facture du second onglet');
		$countInvoices = \selling\Invoice::model()->whereStructure($this->eStructure)->count();

		$fw = new \FailWatch();

		\selling\InvoiceLib::create($eInvoice);

		$this->assertEquals(['Invoice::sales.complete'], array_column($fw->get(), 1), 'la seconde est refusée');
		$this->assertTrue($eInvoiceFirst->is($this->getSale($ePass)['invoice']), 'la vente garde la première');
		$this->assertEquals($countInvoices, \selling\Invoice::model()->whereStructure($this->eStructure)->count(), 'rien n\'est écrit');

	}

	/** Réglé par la cagnotte, livraison par livraison, l'abonnement n'a pas de facture. */
	public function testWallet(): void {

		$ePass = $this->runOpen(fn() => $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'paymentMode' => Offer::WALLET]), ['startAt' => NULL]));
		$this->assertTrue($this->runOpen(fn() => DeliveryLib::done($this->getDeliveries($ePass)->first())), 'décor : une livraison faite');

		$this->assertEquals([], $this->readInvoiceDisc($ePass), 'la fiche n\'a pas le geste');
		$this->assertFalse($this->getSaleShown($ePass)->acceptGenerateInvoice(), 'la vente non plus');
		$this->assertInvoiceRefused($ePass, 'passWallet', 'réglé par la cagnotte');

		// Sans geste du produit, qui n'écrit aucun avoir sur un tel abonnement : son refus dirait sinon de créer d'abord une
		// facture que l'abonnement n'aura jamais
		$eSaleCredit = $this->runOpen(fn() => PassLib::refund(PassLib::getById($ePass['id'], Pass::getSelection()), new \Collection([$this->getDeliveries($ePass)->last()]), \Clock::date()));

		$this->assertInvoiceRefused($eSaleCredit, 'passWallet', 'son avoir');

	}

	/** Un abonnement ne se facture ni avec une vente ni avec un autre abonnement, et l'écran ne propose pas d'en ajouter. */
	public function testAlone(): void {

		$eSale = $this->getSale($this->subscribeCount());
		$eSaleOrdinary = $this->createOrdinarySale();

		foreach([
			'avec une vente' => $eSaleOrdinary,
			'avec un autre abonnement' => $this->getSale($this->subscribeCount()),
		] as $case => $eSaleOther) {

			$sales = [(string)$eSale['id'], (string)$eSaleOther['id']];
			$refused = ['Invoice::sales.passGrouped'];

			$this->assertEquals([\FailAction::class, $refused], $this->describeAction($this->postInvoice($eSale, ['sales' => $sales])), $case.' : l\'envoi est refusé');
			$this->assertEquals([400, $refused], $this->postInvoiceByApi($eSale, ['sales' => $sales]), $case.' : l\'API le refuse aussi');
			$this->assertTrue(\selling\SaleLib::getById($eSaleOther['id'])['invoice']->empty() and \selling\SaleLib::getById($eSale['id'])['invoice']->empty(), $case.' : rien n\'est écrit');

		}

		$more = 'a[href^="/selling/invoice:createCollection?"]';

		$this->assertEquals([0, 1], [$this->renderForm($eSale)->querySelectorAll($more)->length, $this->renderForm($eSaleOrdinary)->querySelectorAll($more)->length], '« Ajouter d\'autres ventes » reste à la vente seule');

	}

	/**
	 * Le remboursement noté sur la facture d'un avoir garde la vente de cet avoir : ce qui est rendu au client se lit par elle,
	 * et une facture qui en regrouperait plusieurs la perdrait.
	 */
	public function testRefundKeepsSale(): void {

		$ePass = $this->subscribeCount($this->getPaid(\Clock::date()));
		$eSaleCredit = $this->createCreditNote($ePass);

		$this->assertInvoiced($ePass['sale'], 'la facture');
		$eInvoiceCredit = $this->assertInvoiced($eSaleCredit, 'la facture d\'avoir');

		$this->assertSaved($this->runOpen(fn() => $this->runPage('pass/pass', 'doRefund', 'POST', ['id' => (string)$ePass['id']] + $this->getRefundPosted(5.0))), 'la livraison annulée remboursée');

		$this->assertEquals([[$eSaleCredit['id'], -5.0]], \payment\Payment::model()
			->select(['sale', 'amountIncludingVat'])
			->whereInvoice($eInvoiceCredit)
			->whereStatus(\payment\Payment::PAID)
			->getCollection()
			->makeArray(fn(\payment\Payment $ePayment) => [$ePayment['sale']['id'] ?? NULL, $ePayment['amountIncludingVat']]), 'le règlement porte la vente de l\'avoir');

	}

	/**
	 * Au brouillon, la facture fermerait la relance des échéances sans se relancer elle-même. Un avoir suit la même règle.
	 * L'écran n'a alors plus rien à faire choisir, et envoie la facture définitive.
	 */
	public function testDraft(): void {

		$ePass = $this->subscribeCount();
		$eSaleCredit = $this->createCreditNote($ePass);

		$refused = ['Invoice::status.pass'];

		foreach([
			'la facture' => $ePass['sale'],
			'la facture d\'avoir' => $eSaleCredit,
		] as $case => $e) {

			$eSale = $this->getSale($e);

			$this->assertEquals([\FailAction::class, $refused], $this->describeAction($this->postInvoice($eSale, ['status' => \selling\Invoice::DRAFT])), $case.' : l\'envoi est refusé');
			$this->assertEquals([400, $refused], $this->postInvoiceByApi($eSale, ['status' => \selling\Invoice::DRAFT]), $case.' : l\'API le refuse aussi');
			$this->assertTrue(\selling\SaleLib::getById($eSale['id'])['invoice']->empty(), $case.' : rien n\'est écrit');
			$this->assertEquals([[], [\selling\Invoice::CONFIRMED]], $this->readStatus($eSale), $case.' : l\'écran ne laisse rien choisir et envoie la facture définitive');

			$this->assertInvoiced($eSale, $case.' créée');

		}

		$this->assertEquals([[\selling\Invoice::CONFIRMED, \selling\Invoice::DRAFT], [\selling\Invoice::CONFIRMED]], $this->readStatus($this->createOrdinarySale()), 'témoin : une vente laisse le choix, sur la facture définitive');

	}

	/** Un abonnement réglé en partie n'a pas de facture d'acompte : la facture entière s'ouvre dès la souscription. */
	public function testDeposit(): void {

		$ePass = $this->subscribeCount(['payments' => 3] + $this->getPaid(\Clock::date()));

		$this->assertEquals([\NotExpectedAction::class], $this->describeAction($this->openDeposit($this->getSale($ePass))), 'l\'écran est refusé');

		$eSaleOrdinary = $this->createSale(properties: ['preparationStatus' => \selling\Sale::CONFIRMED]);
		$this->createItem($eSaleOrdinary, unitPrice: 12.0);
		$this->addPayment(\selling\SaleLib::getById($eSaleOrdinary['id']), 5.0);

		$this->assertTrue($this->openDeposit($eSaleOrdinary) instanceof \ViewAction, 'témoin : une vente réglée en partie et pas encore livrée');

		// La vente d'un abonnement est livrée dès la souscription : en mémoire, au statut qui ouvre l'acompte à une vente
		$eSale = $this->getSaleShown($ePass);
		$eSale['preparationStatus'] = \selling\Sale::CONFIRMED;

		$this->assertFalse($eSale->acceptGenerateDepositInvoice(), 'quel que soit le statut de la vente');

	}

	/**
	 * La facturation du mois et le choix des ventes d'un client ne proposent jamais un abonnement, même nommé dans l'adresse
	 * ou dans l'envoi.
	 */
	public function testNeverCollected(): void {

		$eSale = $this->getSale($this->subscribeCount($this->getPaid(\Clock::date())));
		$eSaleOrdinary = $this->createOrdinarySale();

		$isIn = fn(array $ids): array => [in_array($eSaleOrdinary['id'], $ids), in_array($eSale['id'], $ids)];

		$lists = \selling\SaleLib::getForMonthlyInvoice($this->eStructure, substr(\Clock::date(), 0, 7), NULL)->makeArray(fn(\selling\Sale $e) => $e['list']);
		$this->assertEquals([TRUE, FALSE], $isIn(explode(',', implode(',', $lists))), 'les ventes du mois');

		$open = fn(array $input): \stdClass => $this->getViewData($this->runPage('selling/invoice', 'createCollection', 'GET', $input + ['customer' => (string)$eSale['customer']['id'], 'since' => '36500']));

		$this->assertEquals([TRUE, FALSE], $isIn($open([])->cSaleMore->getIds()), 'les ventes proposées pour ce client');
		$this->assertEquals([$eSaleOrdinary['id']], array_values($open(['sale' => [(string)$eSale['id'], (string)$eSaleOrdinary['id']]])->cSaleSelected->getIds()), 'nommé dans l\'adresse');

		foreach([
			'accepted' => (string)$eSale['id'],
			'complete' => $eSale['id'].','.$eSaleOrdinary['id'],
		] as $refusal => $list) {

			$this->assertEquals([\FailAction::class, ['Invoice::sales.'.$refusal]], $this->describeAction($this->runPage('selling/invoice', 'doCreateMonthly', 'POST', [
				'structure' => (string)$this->eStructure['id'],
				'sales' => [$list],
				'date' => \Clock::date(),
				'dueDate' => \Clock::date(),
				'paymentCondition' => '',
				'header' => '',
				'footer' => '',
				'status' => \selling\Invoice::CONFIRMED,
			])), 'nommé dans l\'envoi du mois, '.$refusal);

		}

		$this->assertTrue($this->getSale($eSale)['invoice']->empty() and $this->getSale($eSaleOrdinary)['invoice']->empty(), 'rien n\'est écrit');

	}

	// Six livraisons de 5 € à la demande
	private function subscribeCount(array $input = []): Pass {
		return $this->subscribe($this->createOffer(['type' => Offer::COUNT]), ['startAt' => NULL] + $input, invoiced: FALSE);
	}

	// L'avoir d'une livraison annulée
	private function createCreditNote(Pass $ePass): \selling\Sale {

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::cancel($this->getDeliveries($ePass)->last())), 'décor : une livraison annulée');

		return PaymentLib::getCreditNotes($this->getSale($ePass))->last();

	}

	// La vente de la souscription, avec ce que ses écrans lisent
	private function getSaleShown(Pass $ePass): \selling\Sale {

		$eSale = $this->getSale($ePass);
		PassLib::fillInvoiceRefusals(new \Collection([$eSale]));

		return $eSale;

	}

	// La facture d'acompte du premier règlement d'une vente
	private function openDeposit(\selling\Sale $eSale): \Action {

		$ePayment = \payment\Payment::model()
			->select('id')
			->whereSale($eSale)
			->whereStatus(\payment\Payment::PAID)
			->get();

		return $this->runPage('selling/invoice', 'createDeposit', 'GET', ['payment' => (string)$ePayment['id']]);

	}

	private function renderForm(\selling\Sale $eSale): \Dom\HTMLDocument {
		return self::parseRendered($this->renderPanel('selling/invoice', 'create', ['customer' => (string)$eSale['customer']['id'], 'sale' => (string)$eSale['id']]));
	}

	private function readDueAt(\selling\Sale $eSale): string {
		return $this->renderForm($eSale)->querySelector('input[name="dueDate"]')->getAttribute('value');
	}

	/** @return array{list<string>, list<string>} Les statuts que l'écran laisse choisir, puis celui qu'il envoie si personne n'y touche */
	private function readStatus(\selling\Sale $eSale): array {

		$html = $this->renderForm($eSale);
		$read = fn(string $selector) => array_map(fn(\Dom\Element $input) => $input->getAttribute('value'), iterator_to_array($html->querySelectorAll($selector), FALSE));

		return [
			$read('[name="status"]:not([type="hidden"])'),
			$read('[name="status"]:is([type="hidden"], [checked])')
		];

	}

	private function getInvoice(Pass $ePass): \selling\Invoice {
		return \selling\InvoiceLib::getById($this->getSale($ePass)['invoice']['id'], \selling\Invoice::getSelection());
	}

	// La date et le montant de chaque règlement que la facture porte elle-même, sans ceux de ses acomptes
	private function readReceived(\selling\Invoice $eInvoice): array {

		return \payment\Payment::model()
			->select(['paidAt', 'amountIncludingVat'])
			->whereInvoice($eInvoice)
			->whereStatus(\payment\Payment::PAID)
			->sort(['paidAt' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\payment\Payment $ePayment) => [$ePayment['paidAt'], $ePayment['amountIncludingVat']]);

	}

	private function readDeposits(Pass $ePass): array {

		return \selling\Invoice::model()
			->select(['id', 'number', 'date', 'priceIncludingVat', 'status'])
			->whereDepositSale($ePass['sale'])
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\selling\Invoice $eInvoice) => $eInvoice->extracts(['id', 'number', 'date', 'priceIncludingVat', 'status']));

	}

	// L'échéance dont part l'écran, puis celle que la facture porte
	private function assertDueAt(Pass $ePass, string $expected, string $label): void {

		$dueAt = $this->readDueAt($this->getSale($ePass));

		$this->assertEquals($expected, $dueAt, $label.', à l\'écran');
		$this->assertEquals([\Clock::date(), $expected], array_values($this->assertInvoiced($ePass['sale'], $label.', la facture créée', ['dueDate' => $dueAt])->extracts(['date', 'dueDate'])), $label.', sur la facture');

	}

}
?>
