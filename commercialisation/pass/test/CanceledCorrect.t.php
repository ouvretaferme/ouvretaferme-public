<?php
namespace pass;

/**
 * Sur un abonnement résilié à trop-perçu, un règlement noté se corrige et le trop-perçu se rend en plusieurs fois : la
 * garde des montants (`PaymentLib::getPaidAmountAccepted()`) accepte tout enregistrement qui ne fait pas monter le réglé.
 * Une hausse reste refusée par chaque voie, l'écran, l'API, la banque, la caisse, le lien de paiement et le TPE. Un
 * abonnement en cours garde ses paliers.
 *
 * Le réglé auquel la garde compare se lit avant l'écriture qu'elle juge, et sous verrou dans la transaction qui écrit. La
 * course de deux connexions n'est pas jouée, le verrou se lit aux requêtes.
 *
 * L'offre : 30 € pour six livraisons à la demande, 5 € par livraison, en trois échéances de 10 €.
 *
 * Lancement : dev/test package=pass file=CanceledCorrect
 */
class CanceledCorrectTest extends PassFixtureTest {

	private \user\User $eUserInitial;

	public function setUp(): void {

		parent::setUp();

		// Le panneau et l'API demandent qui écrit dans les ventes de la structure
		$this->eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\User::model()->select('id')->whereEmail(\structure\FixtureLib::AUTHOR)->get());
		\structure\MemberLib::clearCache();

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);
		\structure\MemberLib::clearCache();

		parent::tearDown();

	}

	/** Avec 30 € réglés pour 15 € dus, le règlement s'enregistre tel quel, change de date puis de mode, et l'API le corrige aussi. */
	public function testDateAndMethodChange(): void {

		$this->setClock(\Clock::datetime());

		$eInvoice = $this->createOverpaid();
		$eMethodCheck = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::CHECK);

		if($this->assertDecorPresent($eMethodCheck->notEmpty(), 'la structure accepte les chèques') === FALSE) {
			return;
		}

		$transfer = $this->getTransfer()['id'];
		$check = $eMethodCheck['id'];
		$today = \Clock::date();
		$yesterday = date('Y-m-d', \Clock::shift('-1 day'));

		$this->assertSaved($this->postPanel($this->openPanel($eInvoice)), 'le panneau sans rien changer');
		$this->assertEquals([[$transfer, 30.0, $today]], $this->readWritten($eInvoice), 'le virement du jour reste');

		$input = $this->openPanel($eInvoice);
		$input['paidAt'][0] = $yesterday;

		$this->assertSaved($this->postPanel($input), 'la veille');
		$this->assertEquals([[$transfer, 30.0, $yesterday]], $this->readWritten($eInvoice), 'le virement change de date');

		$input = $this->openPanel($eInvoice);
		$input['method'][0] = (string)$check;

		$this->assertSaved($this->postPanel($input), 'un chèque');
		$this->assertEquals([[$check, 30.0, $yesterday]], $this->readWritten($eInvoice), 'le règlement change de mode');

		$payments = $this->getApiPayments($eInvoice);
		$payments[0]['paidAt'] = $today;

		$this->assertEquals([200, []], $this->patchInvoice('payments', $eInvoice, ['payments' => $payments]), 'l\'API');
		$this->assertEquals([[$check, 30.0, $today]], $this->readWritten($eInvoice), 'l\'API change la date');
		$this->assertEquals(15.0, $this->readOverpaid($eInvoice), 'le trop-perçu reste de 15 €');

	}

	/** Les 15 € de trop se rendent en plusieurs fois, par le panneau, par l'API et par `addCollection()`. */
	public function testOverpaidPartlyRefunded(): void {

		$eInvoice = $this->createOverpaid();

		$this->assertSaved($this->postPanel($this->addLine($this->openPanel($eInvoice), -5.0)), '5 € rendus par le panneau');
		$this->assertEquals([[\payment\Payment::PAID, 30.0], [\payment\Payment::PAID, -5.0]], $this->readElementPayments($eInvoice), 'le remboursement est noté');
		$this->assertEquals(10.0, $this->readOverpaid($eInvoice), 'il reste 10 € à rendre');

		$refund = ['method' => $this->getTransfer()['id'], 'amountIncludingVat' => -4.0, 'status' => \payment\Payment::PAID, 'paidAt' => \Clock::date()];

		$this->assertEquals([200, []], $this->patchInvoice('payments', $eInvoice, ['payments' => [...$this->getApiPayments($eInvoice), $refund]]), '4 € rendus par l\'API');
		$this->assertEquals(6.0, $this->readOverpaid($eInvoice), 'il reste 6 € à rendre');

		$this->assertEquals(NULL, $this->getRefusal(fn() => $this->pay($eInvoice, -3.0)), '3 € rendus par `addCollection()`');
		$this->assertEquals([[\payment\Payment::PAID, 30.0], [\payment\Payment::PAID, -5.0], [\payment\Payment::PAID, -4.0], [\payment\Payment::PAID, -3.0]], $this->readElementPayments($eInvoice), 'les trois remboursements sont notés');
		$this->assertEquals(3.0, $this->readOverpaid($eInvoice), 'il reste 3 € à rendre');

	}

	/** Porter le règlement de 30 à 35 € augmenterait le trop-perçu, et le refus nomme les 15 € dus et les 35 €. */
	public function testAmountRaised(): void {

		$eInvoice = $this->createOverpaid();

		$input = $this->openPanel($eInvoice);
		$this->assertEquals('30.00', $input['amountIncludingVat'][0], 'témoin : la première ligne porte les 30 €');

		$input['amountIncludingVat'][0] = '35';

		$this->assertEquals($this->getTooHigh(15.0, 35.0), $this->readPanelRefusal($this->postPanel($input)), '35 € au lieu de 30 €');
		$this->assertEquals([[\payment\Payment::PAID, 30.0]], $this->readElementPayments($eInvoice), 'le règlement garde ses 30 €');

	}

	/**
	 * 1 € de plus que les 30 € réglés se refuse par chaque voie qui note un règlement ou qui l'annonce. Jouée après
	 * l'écriture, la garde lirait un réglé de 31 € et les laisserait toutes passer.
	 */
	public function testNothingAdded(): void {

		$eInvoice = $this->createOverpaid();
		$refusal = $this->getTooHigh(15.0, 31.0);

		$this->assertEquals($refusal, $this->readPanelRefusal($this->postPanel($this->addLine($this->openPanel($eInvoice), 1.0))), 'le panneau');

		$added = ['method' => $this->getTransfer()['id'], 'amountIncludingVat' => 1.0, 'status' => \payment\Payment::PAID, 'paidAt' => \Clock::date()];

		$this->assertEquals([400, $this->getApiRefusal($refusal)], $this->patchInvoice('payments', $eInvoice, ['payments' => [...$this->getApiPayments($eInvoice), $added]]), 'l\'API');
		$this->assertEquals($refusal, $this->getRefusal(fn() => $this->pay($eInvoice, 1.0)), 'le rapprochement bancaire, un règlement qu\'il crée');

		$ePayment = \payment\PaymentTransactionLib::getAll($eInvoice)->first();

		$this->assertEquals(
			[TRUE, FALSE],
			[\payment\PaymentTransactionLib::acceptPaidAmount($ePayment, 25.0), \payment\PaymentTransactionLib::acceptPaidAmount($ePayment, 31.0)],
			'la commission d\'un justificatif, le règlement ramené à 25 €, puis porté à 31 €'
		);

		$fw = new \FailWatch();
		\payment\PaymentTransactionLib::replaceCollection($eInvoice, new \Collection([$this->getPayment(31.0)]));

		$this->assertEquals($refusal, $this->readFails($fw), 'un remplacement rejugé sous le verrou');

		// Le refus précède toute écriture du rapprochement, qui n'a lu que ces propriétés de la transaction
		$eTransaction = new \cash\Transaction([
			'register' => new \cash\Register(['paymentMethod' => new \payment\Method()]),
			'type' => \cash\Transaction::CREDIT,
			'amount' => 1.0,
		]);

		$this->assertEquals(
			[['Payment::passTooHigh', 'Ce règlement dépasse ce que le client doit encore pour cet abonnement.']],
			$this->getRefusal(fn() => \cash\TransactionLib::reconciliateWithElement($eTransaction, \cash\Cash::SELL_INVOICE, $eInvoice)),
			'le cahier de caisse'
		);

		$this->assertEquals(
			[TRUE, FALSE],
			[\payment\PaymentTransactionLib::acceptAmountAdded($eInvoice, -1.0), \payment\PaymentTransactionLib::acceptAmountAdded($eInvoice, 1.0)],
			'la garde du lien de paiement et du TPE, pour 1 € rendu, puis 1 € de plus'
		);

		$this->assertEquals([[\payment\Payment::PAID, 30.0]], $this->readElementPayments($eInvoice), 'rien n\'est écrit');

	}

	/** Sans trop-perçu, 10 € d'acompte et 5 € sur la finale couvrent les 15 € dus. Le règlement de 5 € se garde et ne passe pas à 6 €. */
	public function testSettledAmountRaised(): void {

		$eInvoice = $this->createCanceledFinal(3);
		$this->pay($eInvoice, 5.0);

		if($this->assertDecorPresent($this->readElementPayments($eInvoice) === [[\payment\Payment::PAID, 5.0]] and PaymentLib::getPaid($this->getSale($eInvoice)) === 15.0, 'résilié, 15 € réglés pour 15 € dus') === FALSE) {
			return;
		}

		$input = $this->openPanel($eInvoice);
		$input['amountIncludingVat'][0] = '6';

		$this->assertEquals($this->getTooHigh(15.0, 16.0), $this->readPanelRefusal($this->postPanel($input)), '6 € au lieu de 5 €');
		$this->assertEquals([[\payment\Payment::PAID, 5.0]], $this->readElementPayments($eInvoice), 'le règlement garde ses 5 €');

		$this->assertSaved($this->postPanel($this->openPanel($eInvoice)), 'les 5 € gardés');

	}

	/** Un abonnement en cours se règle toujours par échéances entières, et ses 30 € ne descendent pas à 25 €. */
	public function testRunningAmountLowered(): void {

		$ePass = $this->subscribeCount();
		$this->paySale($ePass, 30.0);

		$eInvoice = $this->getFinalGenerated($ePass);

		if($this->assertDecorPresent(PassLib::getById($ePass['id'])['status'] === Pass::ACTIVE and $this->readElementPayments($eInvoice) === [[\payment\Payment::PAID, 30.0]], 'un abonnement en cours, 30 € réglés sur sa finale') === FALSE) {
			return;
		}

		$input = $this->openPanel($eInvoice);
		$input['amountIncludingVat'][0] = '25';

		$this->assertEquals(
			[['Payment::passPartial', 'Un abonnement est réglé pour son montant entier, ou par échéances entières s\'il est réglé en plusieurs fois.']],
			$this->readPanelRefusal($this->postPanel($input)),
			'25 € au lieu de 30 €'
		);
		$this->assertEquals([[\payment\Payment::PAID, 30.0]], $this->readElementPayments($eInvoice), 'le règlement garde ses 30 €');

	}

	/** Une autre fenêtre retire les 30 € pendant que le panneau reste ouvert. L'enregistrer les ferait revenir, pour 15 € dus. */
	public function testPaymentRemovedMeanwhile(): void {

		$eInvoice = $this->createOverpaid();
		$input = $this->openPanel($eInvoice);

		$inputOther = $this->openPanel($eInvoice);

		foreach(self::FIELDS as $property) {
			unset($inputOther[$property][0]);
		}

		$this->assertSaved($this->postPanel($inputOther), 'l\'autre fenêtre retire le règlement');
		$this->assertEquals([], $this->readElementPayments($eInvoice), 'témoin : plus aucun règlement');

		$this->assertEquals($this->getTooHigh(15.0, 30.0), $this->readPanelRefusal($this->postPanel($input)), 'les 30 € du panneau resté ouvert');
		$this->assertEquals([], $this->readElementPayments($eInvoice), 'rien n\'est écrit');

	}

	/**
	 * L'enregistrement du panneau relit le réglé dans sa transaction, sous verrou et après l'abonnement : la vue de la
	 * transaction garderait un règlement qu'une autre a retiré depuis, et laisserait remonter le réglé. Seuls les règlements
	 * de la vente se verrouillent, par leur identifiant. Un montant qui ne dépasse pas le dû ne lit rien de plus.
	 */
	public function testPaidReadUnderLock(): void {

		$eInvoice = $this->createOverpaid();
		$eSale = $this->getSale($eInvoice);

		$queriesOutside = \Database::capture(fn() => $this->assertTrue(PaymentLib::acceptPaidAmount($eSale, 30.0), 'témoin : 30 € acceptés'));
		$this->assertEquals(NULL, $this->findLockOn($queriesOutside), 'hors transaction, aucun verrou');

		$capturePanel = function(string $amount) use($eInvoice): array {

			$input = $this->openPanel($eInvoice);
			$input['amountIncludingVat'][0] = $amount;

			return \Database::capture(fn() => $this->assertSaved($this->postPanel($input), $amount.' €'));

		};

		// Le réglé de la souscription est la seule somme de règlements que l'enregistrement verrouille
		$findPaid = fn(array $queries, string $index = '') => $this->findQuery($queries, fn(string $query) => (
			$this->isLock($query, \payment\Payment::model()) and
			str_contains($query, 'SUM(amountIncludingVat)') and
			str_contains($query, $index)
		));

		$queriesAboveDue = $capturePanel('30');

		$pass = $this->findLockOn($queriesAboveDue, Pass::model());
		$paid = $findPaid($queriesAboveDue);

		$this->assertTrue($pass !== NULL and $paid !== NULL and $pass < $paid, 'l\'abonnement, puis les règlements : '.json_encode([$pass, $paid]));
		$this->assertDiffer(NULL, $findPaid($queriesAboveDue, 'FORCE INDEX(PRIMARY)'), 'les règlements par leur identifiant');

		$queriesDue = $capturePanel('15');

		$this->assertEquals([TRUE, NULL], [$this->findLockOn($queriesDue, Pass::model()) !== NULL, $findPaid($queriesDue)], '15 €, le dû : l\'abonnement seul');

	}

	/** Retirer le remboursement de 5 € ferait remonter le réglé de 25 à 30 €, pour 15 € dus. */
	public function testRefundWithdrawn(): void {

		$eInvoice = $this->createOverpaid();
		$this->pay($eInvoice, -5.0);

		$input = $this->openPanel($eInvoice);

		$this->assertEquals(['30.00', '-5.00'], array_slice($input['amountIncludingVat'], 0, 2), 'témoin : les deux règlements sont dans le panneau');

		foreach(self::FIELDS as $property) {
			unset($input[$property][1]);
		}

		$this->assertEquals($this->getTooHigh(15.0, 30.0), $this->readPanelRefusal($this->postPanel($input)), 'le panneau');
		$this->assertEquals([400, $this->getApiRefusal($this->getTooHigh(15.0, 30.0))], $this->patchInvoice('payments', $eInvoice, ['payments' => array_slice($this->getApiPayments($eInvoice), 0, 1)]), 'l\'API');
		$this->assertEquals([[\payment\Payment::PAID, 30.0], [\payment\Payment::PAID, -5.0]], $this->readElementPayments($eInvoice), 'le remboursement reste noté');

	}

	/** Les 30 € réglés d'un coup émettent la finale, et la résiliation après trois livraisons faites laisse 15 € dus. */
	private function createOverpaid(): \selling\Invoice {

		$ePass = $this->subscribeCount();
		$this->paySale($ePass, 30.0);

		$eInvoice = $this->cancelAfter($ePass, 3);

		$this->assertDecorPresent(
			$this->readElementPayments($eInvoice) === [[\payment\Payment::PAID, 30.0]] and
			$this->readOverpaid($eInvoice) === 15.0,
			'une finale réglée de 30 €, à trop-perçu de 15 €'
		);

		return $eInvoice;

	}

	private function subscribeCount(): Pass {
		return $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL, 'payments' => 3]);
	}

	// Les `$done` premières livraisons faites, l'abonnement résilié à la dernière d'entre elles, et sa finale générée
	private function cancelAfter(Pass $ePass, int $done): \selling\Invoice {

		$cDelivery = $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] <= $done);

		foreach($cDelivery as $eDelivery) {
			$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : la livraison '.$eDelivery['position'].' faite');
		}

		$this->assertTrue(PassLib::cancel(new Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Déménagement',
			'cancelEnd' => $cDelivery->last()['id']
		])), 'décor : résilié');

		$this->assertDecorPresent(PassLib::getById($ePass['id'])['status'] === Pass::CANCELED, 'plus rien à livrer');

		return $this->getFinalGenerated($ePass);

	}

	// La finale, générée quand la passe des factures ne l'a pas prise ici : son panneau de règlement l'attend
	private function getFinalGenerated(Pass $ePass): \selling\Invoice {

		$eInvoice = \selling\InvoiceLib::getById(\selling\SaleLib::getById($ePass['sale']['id'])['invoice']['id']);

		if($eInvoice['status'] === \selling\Invoice::CONFIRMED) {
			self::setGenerated($eInvoice);
		}

		return \selling\InvoiceLib::getById($eInvoice['id']);

	}

	private function getSale(\selling\Invoice $eInvoice): \selling\Sale {
		return \selling\SaleLib::getById(first($eInvoice['sales']));
	}

	// Un règlement noté sur la souscription, avant que sa finale n'existe
	private function paySale(Pass $ePass, float $amount): void {
		self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($ePass['sale']['id']), new \Collection([$this->getPayment($amount)])));
	}

	// Un règlement noté sur la finale. Le rapprochement bancaire et le cahier de caisse passent par là pour l'argent reçu
	private function pay(\selling\Invoice $eInvoice, float $amount): void {
		\payment\PaymentTransactionLib::addCollection($eInvoice, new \Collection([$this->getPayment($amount)]));
	}

	private function getPayment(float $amount): \payment\Payment {

		return new \payment\Payment([
			'structure' => $this->eStructure,
			'method' => $this->getTransfer(),
			'amountIncludingVat' => $amount,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date(),
		]);

	}

	// Le moyen, le montant et la date de chaque règlement de la finale
	private function readWritten(\selling\Invoice $eInvoice): array {

		return \payment\PaymentTransactionLib::getAll($eInvoice)->makeArray(fn(\payment\Payment $ePayment) => [
			$ePayment['method']['id'], $ePayment['amountIncludingVat'], $ePayment['paidAt']
		]);

	}

	private function readOverpaid(\selling\Invoice $eInvoice): ?float {
		return \selling\InvoiceLib::getFinalsShown(new \Collection([$eInvoice['id'] => \selling\InvoiceLib::getById($eInvoice['id'])]))['overpaid'][$eInvoice['id']]['overpaid'] ?? NULL;
	}

	private function openPanel(\selling\Invoice $eInvoice): array {
		return $this->readPanelForm($this->renderPanel('selling/invoice', 'updatePayment', ['id' => (string)$eInvoice['id']]));
	}

	private function postPanel(array $input): \Action {
		return $this->runOpen(fn() => $this->runPage('selling/invoice', 'doUpdatePaymentCollection', 'POST', $input));
	}

	// Les refus d'un geste, ou `NULL` s'il passe
	private function getRefusal(\Closure $gesture): ?array {

		try {
			$gesture();
		} catch(\FailAction $action) {
			return $this->readPanelRefusal($action);
		}

		return NULL;

	}

	private function readFails(\FailWatch $fw): array {
		return array_map(fn(array $fail) => [$fail[0], $fail[1]], $fw->format());
	}

	// Le refus d'un réglé trop haut, qui nomme ce que le client doit et ce qu'il aurait payé
	private function getTooHigh(float $due, float $paid): array {

		return [[
			'Payment::passTooHigh',
			'Le client ne doit que '.\util\TextUi::money($due).' en tout pour cet abonnement. Avec ces règlements, il aurait payé '.\util\TextUi::money($paid).'.'
		]];

	}

	// L'API rend ses messages avec des espaces ordinaires, là où l'écran garde l'insécable d'un montant (`\Api::getTextMessage()`)
	private function getApiRefusal(array $refusal): array {
		return array_map(fn(array $line) => str_replace("\u{00A0}", ' ', $line), $refusal);
	}

}
?>
