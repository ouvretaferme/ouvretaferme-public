<?php
namespace invoicing;

/**
 * La facture électronique d'une finale d'abonnement que ses avoirs soldent ne change pas de règlements, comme sa facture
 * (`\selling\Invoice::acceptUpdatePaymentUnsettled()`, lu par `Invoicing::acceptUpdatePaymentUnsettled()`).
 *
 * Relevé le 09/12/2026 par la passe sécurité du chantier abonnement : la facture refusait le panneau des règlements de la
 * finale soldée, et sa facture électronique l'ouvrait encore (`/@/invoicing/invoicing:updatePayment`), son envoi
 * compris. Le règlement qu'on y note porte sur la vente de la facture (`\payment\PaymentTransactionLib::getSaleSettled()`)
 * : un virement attendu ne s'y serait jamais dit payé. La fiche de la facture électronique dit aussi l'état de la fiche
 * de la facture, Soldée sans panneau (`\selling\InvoiceLib::fillPaymentStatusShown()`). La finale qui doit encore garde
 * son panneau : il propose, comme sa fiche réclame, les 5 € que l'avoir laisse, et non les 20 € du net transmis. Celle
 * dont l'avoir laisse un trop-perçu le dit comme sa facture, et ne propose pas de choisir un règlement qu'elle n'attend pas.
 *
 * Les règles de la vente et de la facture valent aussi pour elle : celle d'un avoir ne rend que ce qui reste à rendre au
 * client (`\payment\PaymentPageLib::getRefundLeft()`), aucun écran ne mène à son panneau quand il se refuse, et un
 * règlement reçu ne s'y corrige pas en montant négatif. Les mêmes cas sur la vente et la facture sont dans
 * `\pass\CreditNoteRefundLeftTest` et `\pass\ReceivedNegativeTest`. Seuls les refus se jouent ici, la plateforme fermée
 * (`closePlatform()`) : un règlement que la garde laisserait passer s'y déclarerait. Rendu en entier, l'avoir d'un
 * abonnement se dit Remboursé, comme sur sa facture, et celui d'une vente ordinaire garde Payé.
 *
 * La garde ne lit ni l'exercice ni le régime : elle lit la facture et ses avoirs, d'où un seul régime joué, celui de la
 * structure du décor de l'abonnement (`\pass\PassFixtureTest`), dans la transaction du cas. Aucune plateforme n'est appelée : la facture électronique est posée comme la plateforme l'écrit au
 * premier envoi, synchronisée, que la fiche ne redemande pas (`Invoicing::acceptSynchronize()`).
 *
 * Lancement : dev/test package=invoicing file=FinalSettledInvoicing
 */
class FinalSettledInvoicingTest extends \pass\PassFixtureTest {

	public function tearDown(): void {

		// Rouvre la plateforme qu'un cas a fermée (`closePlatform()`)
		new \ReflectionProperty(PlatformLib::class, 'platform')->setValue(NULL, NULL);

		parent::tearDown();

	}

	public function testSettledFinalRefusesPayments(): void {

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER);

		foreach([
			'soldée' => [2, FALSE],
			'qui doit encore' => [3, TRUE],
		] as $case => [$done, $accepted]) {

			$eInvoicing = $this->send($this->createCanceledFinal($done));

			$this->assertTrue($eInvoicing->acceptUpdatePayment(), 'la finale '.$case.' : témoin, la garde ordinaire laisse passer');
			$this->assertEquals($accepted, $eInvoicing->acceptUpdatePaymentUnsettled(), 'la finale '.$case.' : règlements ouverts');

			$input = ['id' => $eInvoicing['id'], 'structure' => $this->eStructure['id']];

			$this->assertEquals($accepted === FALSE, $this->runPage('invoicing/invoicing', '/@/invoicing/invoicing:updatePayment', 'GET', $input) instanceof \NotExpectedAction, 'la finale '.$case.' : le panneau de règlement se refuse');

			// La fiche dit l'état de la facture, Soldée ou celui de ses règlements, et n'ouvre le panneau que sur la finale qui doit encore
			[$data, $body] = $this->renderView('invoicing/invoicing', '/@/facturation-electronique/facture/{id}', $input);

			$this->assertEquals($accepted ? NULL : \selling\Sale::SETTLED, $data->e['invoice']['paymentStatusShown'], 'la finale '.$case.' : l\'état que dit la fiche');
			$this->assertEquals($accepted, str_contains($body, '/invoicing/invoicing:updatePayment?id='.$eInvoicing['id']), 'la finale '.$case.' : la fiche ouvre le panneau de règlement');

			if($accepted) {

				$this->assertEquals([s("Montant") => 30.0, s("Déjà réglé") => 10.0, s("À régler") => 5.0], $this->readInvoiceAmounts($body), 'la finale '.$case.' : la fiche réclame 5 €');

				$this->assertEquals([5.0, 5.0], $this->readPanelAmounts($this->renderPaymentPanel($eInvoicing)), 'la finale '.$case.' : son panneau propose 5 € et ne vise pas plus');

			}

			// La ligne de l'abonnement dans la liste des ventes n'ouvre pas ce panneau
			$eSale = \selling\SaleLib::getById(first($data->e['invoice']['sales']));

			$dataList = $this->getViewData($this->runOpen(fn() => $this->runPage('selling/index', '/ferme/{id}/ventes', 'GET', ['id' => $this->eStructure['id'], 'ids' => (string)$eSale['id']])));

			$this->assertEquals([$eSale['id']], $dataList->cSale->getIds(), 'la finale '.$case.' : la liste porte la souscription');

			// La vue de la liste (`:sellingSales`) ne rend que cette liste autour de son gabarit
			$bodyList = $this->runOpen(fn() => new \selling\SaleUi()->getListSales($dataList->eStructure, $dataList->cSale, $dataList->search, cPaymentMethod: $dataList->cPaymentMethod));
			$this->assertFalse(str_contains($bodyList, '/invoicing/invoicing:updatePayment?id='.$eInvoicing['id']), 'la finale '.$case.' : la liste des ventes n\'ouvre pas le panneau de règlement');

			if($accepted === FALSE) {

				// L'envoi du panneau, forgé : un virement attendu, sans montant, puis la ligne vide que le formulaire poste en dernier
				$action = $this->runPage('invoicing/invoicing', '/@/invoicing/invoicing:doUpdatePaymentCollection', 'POST', $input + [
					'payment' => ['', ''],
					'method' => [$eMethod['id'], ''],
					'status' => [\payment\Payment::NOT_PAID, ''],
					'amountIncludingVat' => ['', ''],
					'paidAt' => ['', ''],
				]);

				$this->assertTrue($action instanceof \NotExpectedAction, 'la finale soldée : l\'envoi du panneau se refuse ('.get_class($action).($action instanceof \FailAction ? ' '.json_encode($action->getFailWatch()->get()) : '').')');
				$this->assertEquals(0, $this->countPayments($eInvoicing), 'la finale soldée ne reçoit aucun règlement sur sa facture électronique');

			} else {

				// Ses 5 € notés sur sa facture électronique, elle est soldée à son tour
				$this->insertPaid($eInvoicing, 5.0);

				[$data, $body] = $this->renderView('invoicing/invoicing', '/@/facturation-electronique/facture/{id}', $input);

				$this->assertEquals(\selling\Sale::SETTLED, $data->e['invoice']['paymentStatusShown'], 'la finale '.$case.', ses 5 € notés : l\'état que dit la fiche');

			}

			$this->assertEquals(1, substr_count($this->getRecordItems($body)[s("Règlement")] ?? '', 'Soldée'), 'la finale '.$case.($accepted ? ', ses 5 € notés' : '').' : la fiche dit Soldée une seule fois');

		}

	}

	/**
	 * Une livraison faite sur six, 10 € réglés et un avoir de 25 € : 5 € reviennent au client. La fiche de la facture
	 * électronique dit ce trop-perçu et ce que l'avoir déduit, sans règlement à choisir. Avec un règlement de 2 € sur elle,
	 * 7 € lui reviennent, et la fiche ouvre le panneau qui le corrige.
	 */
	public function testOverpaidFinalShown(): void {

		$eInvoicing = $this->send($this->createCanceledFinal(1));

		$this->assertOverpaidShown($eInvoicing, FALSE, 5.0, 'sans règlement');

		$this->insertPaid($eInvoicing, 2.0);

		$this->assertOverpaidShown($eInvoicing, TRUE, 7.0, 'avec un règlement');

	}

	/**
	 * L'avoir de 25 € d'une livraison faite sur six, 10 € réglés : 5 € sont à rendre, que son panneau propose, et 6 € se
	 * refusent. Deux livraisons faites, l'avoir est déduit en entier : le panneau ne s'ouvre pas, et nomme l'avoir.
	 */
	public function testCreditNoteRefundLeft(): void {

		$eInvoicing = $this->send($this->getInvoiceCredit($this->createCanceledFinal(1)));
		$eInvoicingDeducted = $this->send($this->getInvoiceCredit($this->createCanceledFinal(2)));

		$this->closePlatform();

		$this->assertEquals([TRUE, -25.0], [$eInvoicing->isCreditNote(), $eInvoicing['priceIncludingVat']], 'témoin : la facture électronique d\'un avoir de 25 €');

		$html = $this->renderPaymentPanel($eInvoicing);

		$this->assertEquals([-5.0, -5.0], $this->readPanelAmounts($html), 'le panneau propose 5 € et les vise');
		$this->assertEquals(
			[['Payment::passCreditNote', 'Le remboursement noté sur l\'avoir d\'une livraison ne peut pas dépasser ce qui reste à rendre sur cet avoir.']],
			$this->readPanelRefusal($this->postPaymentPanel($eInvoicing, $this->payFirstLine($this->readPanelForm($html), -6.0))),
			'6 € se refusent'
		);
		$this->assertEquals(0, $this->countPayments($eInvoicing), 'rien n\'est écrit');

		$this->assertEquals(
			[['Payment::passNothingOwed', 'Il ne reste rien à rembourser sur l\'avoir '.$eInvoicingDeducted['invoice']['number'].'.']],
			$this->readPanelRefusal($this->openPaymentPanel($eInvoicingDeducted)),
			'déduit en entier, son panneau ne s\'ouvre pas'
		);

	}

	/**
	 * L'avoir qui rend 5 € propose « Choisir » sur la fiche et dans les deux listes. Déduit en entier, il se dit Déduit, une
	 * fois, sans rien qui ouvre le panneau que `testCreditNoteRefundLeft()` voit se refuser.
	 */
	public function testCreditNoteShown(): void {

		$eInvoicing = $this->send($this->getInvoiceCredit($this->createCanceledFinal(1)));
		$eInvoicingDeducted = $this->send($this->getInvoiceCredit($this->createCanceledFinal(2)));

		$this->closePlatform();

		foreach($this->renderPaymentZones($eInvoicing) as $screen => $html) {
			$this->assertEquals([TRUE, TRUE, 0], $this->readPaymentZone($eInvoicing, $html), '5 € à rendre, '.$screen.' : « Choisir » ouvre le panneau');
		}

		foreach($this->renderPaymentZones($eInvoicingDeducted) as $screen => $html) {
			$this->assertEquals([FALSE, FALSE, 1], $this->readPaymentZone($eInvoicingDeducted, $html), 'déduit en entier, '.$screen.' : Déduit, sans panneau à ouvrir');
		}

	}

	/**
	 * Les 5 € de l'avoir, notés rendus sur sa facture électronique puis corrigés une première fois, ce qui les fige
	 * (`\payment\PaymentTransactionLib::replaceCollection()`) : plus rien n'est à rendre, et le panneau s'ouvre encore pour
	 * supprimer ce remboursement. Importé en comptabilité, il ne s'y fait plus rien : aucun écran ne l'ouvre, et il se refuse.
	 */
	public function testCreditNoteCorrectedRefund(): void {

		$eInvoicing = $this->send($this->getInvoiceCredit($this->createCanceledFinal(1)));
		$this->insertPaid($eInvoicing, -5.0);

		$this->closePlatform();

		$ePayment = \payment\PaymentTransactionLib::getAll($eInvoicing)->first();

		// Sans build() ni panneau, qui déclarerait la correction à la plateforme
		\payment\Payment::model()->update($ePayment, ['updatable' => FALSE]);

		foreach($this->renderPaymentZones($eInvoicing) as $screen => $html) {
			$this->assertTrue($this->readPaymentZone($eInvoicing, $html)[0], 'corrigé une fois, '.$screen.' : le lien du panneau');
		}

		$this->assertTrue(str_contains($this->renderPaymentPanel($eInvoicing), '"/payment/payment:doDelete" post-id="'.$ePayment['id'].'"'), 'corrigé une fois : le panneau propose de le supprimer');

		// Sans build() : l'import en comptabilité pose cette propriété, que le formulaire n'écrit pas
		\payment\Payment::model()->update($ePayment, ['closed' => TRUE]);

		foreach($this->renderPaymentZones($eInvoicing) as $screen => $html) {
			$this->assertFalse($this->readPaymentZone($eInvoicing, $html)[0], 'importé en comptabilité, '.$screen.' : aucun lien');
		}

		$this->assertEquals(
			[['Payment::passNothingOwed', 'Il ne reste rien à rembourser sur l\'avoir '.$eInvoicing['invoice']['number'].'.']],
			$this->readPanelRefusal($this->openPaymentPanel($eInvoicing)),
			'importé en comptabilité : le panneau se refuse'
		);

	}

	/** Un abonnement de 30 € réglé en une fois, une livraison annulée : son avoir de 5 €, rendu en entier, se dit Remboursé. */
	public function testCreditNoteRefunded(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => \pass\Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL] + $this->getPaid(\Clock::date()));
		$this->assertTrue(\pass\DeliveryLib::cancel($this->getDeliveries($ePass)->last()), 'décor : une livraison annulée');

		$eInvoice = \selling\InvoiceLib::getById(\selling\SaleLib::getById($ePass['sale']['id'])['invoice']['id']);
		$eInvoiceCredit = $this->getInvoiceCredit($eInvoice);

		// La facture d'un avoir attend le numéro de celle qu'il corrige
		self::setGenerated($eInvoice);
		self::setGenerated($eInvoiceCredit);

		$this->assertPaidShown('Remboursé', -5.0, $eInvoiceCredit);

	}

	/** L'avoir de 12 € d'une vente ordinaire, rendu en entier, garde Payé : sa facture électronique n'est pas celle d'un abonnement. */
	public function testOrdinaryCreditNotePaid(): void {
		$this->assertPaidShown('Payé', -12.0, $this->createOrdinaryInvoice($this->createCreditNoteOf($this->createOrdinarySale())));
	}

	/** 15 € dus, 10 € réglés avant la facture et 2 € sur la facture électronique : ces 2 € ne se corrigent pas en -1 €. */
	public function testReceivedNotNegative(): void {

		$eInvoicing = $this->send($this->createCanceledFinal(3));
		$this->insertPaid($eInvoicing, 2.0);

		$this->closePlatform();

		$this->assertTrue(\selling\SaleLib::getById(first($eInvoicing['invoice']['sales']))->acceptPaidAmount(9.0), 'témoin : la garde des montants accepte 9 € reçus');

		$input = $this->readPanelForm($this->renderPaymentPanel($eInvoicing));
		$this->assertEquals(2.0, (float)$input['amountIncludingVat'][0], 'témoin : le panneau montre les 2 €');

		$input['amountIncludingVat'][0] = '-1';

		$this->assertEquals(
			[['Payment::passReceivedNegative', 'Un règlement reçu ne peut pas être négatif. Corrigez son montant, ou supprimez-le si vous ne l\'avez pas reçu.']],
			$this->readPanelRefusal($this->postPaymentPanel($eInvoicing, $input)),
			'2 € corrigés en -1 €'
		);
		$this->assertEquals([2.0], \payment\PaymentTransactionLib::getAll($eInvoicing)->makeArray(fn(\payment\Payment $ePayment) => $ePayment['amountIncludingVat']), 'le règlement garde ses 2 €');

	}

	// Une plateforme qui ne répond rien et dont aucune facture ne vient : rien ne lui est déclaré
	private function closePlatform(): void {

		$operations = array_fill_keys(PlatformLib::OPERATIONS, fn() => NULL);
		$operations['isConnectedPartner'] = fn(int $partner): bool => FALSE;

		new \ReflectionProperty(PlatformLib::class, 'platform')->setValue(NULL, $operations);

	}

	// La facture de l'avoir que la résiliation a créé, d'après la finale qu'il corrige
	private function getInvoiceCredit(\selling\Invoice $eInvoice): \selling\Invoice {

		$eSaleCredit = \selling\Sale::model()
			->select(['id', 'invoice'])
			->whereDuplicateOf(new \selling\Sale(['id' => first($eInvoice['sales'])]))
			->get();

		return \selling\InvoiceLib::getById($eSaleCredit['invoice']['id']);

	}

	/**
	 * La zone de règlement de la facture électronique, sur la fiche et dans les deux listes des ventes et des factures.
	 *
	 * @return array<string, string>
	 */
	private function renderPaymentZones(Invoicing $eInvoicing): array {

		$input = ['id' => (string)$this->eStructure['id']];

		[, $body] = $this->renderView('invoicing/invoicing', '/@/facturation-electronique/facture/{id}', ['id' => $eInvoicing['id'], 'structure' => $this->eStructure['id']]);

		$dataSale = $this->getViewData($this->runOpen(fn() => $this->runPage('selling/index', '/ferme/{id}/ventes', 'GET', $input + ['ids' => (string)first($eInvoicing['invoice']['sales'])])));
		$dataInvoice = $this->getViewData($this->runOpen(fn() => $this->runPage('selling/index', '/ferme/{id}/factures', 'GET', $input + ['ids' => (string)$eInvoicing['invoice']['id']])));

		return [
			'la fiche' => $this->getRecordItems($body)[s("Règlement")] ?? '',
			'la liste des ventes' => $this->findRendered($this->runOpen(fn() => new \selling\SaleUi()->getListSales($dataSale->eStructure, $dataSale->cSale, $dataSale->search, cPaymentMethod: $dataSale->cPaymentMethod)), 'td.sale-item-payment-type')->innerHTML,
			'la liste des factures' => $this->findRendered($this->runOpen(fn() => new \selling\InvoiceUi()->getList($dataInvoice->cInvoice, $dataInvoice->cPaymentMethod)), 'td.invoice-list-payment')->innerHTML,
		];

	}

	/**
	 * @return array{0: bool, 1: bool, 2: int} Le lien du panneau, « Choisir », et combien de fois la zone dit Déduit
	 */
	private function readPaymentZone(Invoicing $eInvoicing, string $html): array {
		return [str_contains($html, '/invoicing/invoicing:updatePayment?id='.$eInvoicing['id']), str_contains($html, '>Choisir<'), substr_count($html, 'Déduit')];
	}

	private function openPaymentPanel(Invoicing $eInvoicing): \Action {
		return $this->runPage('invoicing/invoicing', '/@/invoicing/invoicing:updatePayment', 'GET', ['id' => $eInvoicing['id'], 'structure' => $this->eStructure['id']]);
	}

	private function renderPaymentPanel(Invoicing $eInvoicing): string {

		$data = $this->getViewData($this->openPaymentPanel($eInvoicing));

		return $this->runOpen(fn() => new InvoicingUi()->updatePayment($data->e, $data->cInvoiceDeposit))->body;

	}

	private function postPaymentPanel(Invoicing $eInvoicing, array $input): \Action {
		return $this->runPage('invoicing/invoicing', '/@/invoicing/invoicing:doUpdatePaymentCollection', 'POST', ['id' => $eInvoicing['id'], 'structure' => $this->eStructure['id']] + $input);
	}

	private function countPayments(Invoicing $eInvoicing): int {
		return \payment\Payment::model()->whereStructure($this->eStructure)->whereInvoicing($eInvoicing)->count();
	}

	// `$amount`, le montant de l'avoir, noté sur sa facture électronique : l'état que disent la fiche et les deux listes
	private function assertPaidShown(string $label, float $amount, \selling\Invoice $eInvoiceCredit): void {

		$eInvoicing = $this->send(\selling\InvoiceLib::getById($eInvoiceCredit['id']));

		$this->closePlatform();

		$this->assertEquals([TRUE, $amount], [$eInvoicing->isCreditNote(), $eInvoicing['priceIncludingVat']], 'témoin : la facture électronique d\'un avoir, et son montant');

		$this->insertPaid($eInvoicing, $amount);
		\payment\PaymentTransactionLib::recalculate($eInvoicing);

		$this->assertEquals(
			[Invoicing::PAID, \selling\Invoice::PAID],
			[InvoicingLib::getById($eInvoicing['id'])['paymentStatus'], \selling\InvoiceLib::getById($eInvoiceCredit['id'])['paymentStatus']],
			'témoin : la facture électronique et sa facture sont réglées en entier'
		);

		foreach($this->renderPaymentZones($eInvoicing) as $screen => $html) {
			$this->assertEquals([$label], $this->readPaymentStates($html), $screen);
		}

	}

	/**
	 * Les états que dit une zone de règlement, sans leur date. Au téléphone, la liste des factures rend la marque une seconde
	 * fois.
	 *
	 * @return list<string>
	 */
	private function readPaymentStates(string $html): array {

		$states = [];

		foreach(self::parseRendered($html)->querySelectorAll('.badge.payment-status') as $badge) {
			$states[] = preg_replace('/ le \d.*$/', '', $badge->textContent);
		}

		return array_values(array_unique($states));

	}

	// La rangée du règlement sur la fiche de la facture électronique : le lien du panneau, le trop-perçu, et les 25 € que
	// l'avoir déduit
	private function assertOverpaidShown(Invoicing $eInvoicing, bool $withLink, float $overpaid, string $case): void {

		[, $body] = $this->renderView('invoicing/invoicing', '/@/facturation-electronique/facture/{id}', ['id' => $eInvoicing['id'], 'structure' => $this->eStructure['id']]);

		$payment = $this->getRecordItems($body)[s("Règlement")] ?? '';

		$this->assertEquals($withLink, str_contains($body, '/invoicing/invoicing:updatePayment?id='.$eInvoicing['id']), $case.' : le lien du panneau de règlement');
		$this->assertEquals(1, substr_count($payment, 'Trop-perçu'), $case.' : la rangée dit Trop-perçu une seule fois');
		$this->assertTrue(str_contains($payment, '>'.\util\TextUi::money($overpaid).'<'), $case.' : le trop-perçu');
		$this->assertTrue(str_contains($payment, s("{deducted} déduits par l'avoir {creditNotes}", ['deducted' => \util\TextUi::money(25.0), 'creditNotes' => ''])), $case.' : ce que l\'avoir déduit');

	}

	/**
	 * Un règlement payé sur la facture électronique. Il porte la facture et sa vente, comme l'écrit le panneau
	 * (`\payment\PaymentTransactionLib::prepare()`) : la fiche et l'abonnement le comptent par elles.
	 */
	private function insertPaid(Invoicing $eInvoicing, float $amount): void {

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER);

		// Écrit sans build() ni `PaymentTransactionLib`, qui déclare l'encaissement à la plateforme
		$ePayment = new \payment\Payment([
			'source' => \payment\Payment::INVOICING,
			'sale' => new \selling\Sale(['id' => first($eInvoicing['invoice']['sales'])]),
			'invoice' => $eInvoicing['invoice'],
			'invoicing' => $eInvoicing,
			'customer' => $eInvoicing['invoice']['customer'],
			'structure' => $this->eStructure,
			'method' => $eMethod,
			'methodName' => $eMethod['name'],
			'amountIncludingVat' => $amount,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date(),
		]);
		\payment\Payment::model()->insert($ePayment);

	}

	/**
	 * La facture électronique de la finale ou d'un avoir, comme la plateforme l'écrit à son premier envoi, liée à sa facture.
	 */
	private function send(\selling\Invoice $eInvoice): Invoicing {

		// Sans build() : la facture électronique naît de la réponse de la plateforme, que le décor remplace ici
		$eInvoicing = new Invoicing([
			'partnerId' => 990000000 + mt_rand(1000, 9999999),
			'partner' => 1,
			'direction' => Invoicing::OUT,
			'processingRule' => InvoicingSetting::PROCESSING_RULE_B2B,
			'profile' => Invoicing::FINAL,
			'number' => $eInvoice['number'],
			'type' => $eInvoice->isCreditNote() ? 381 : 380,
			'date' => $eInvoice['date'],
			'status' => Invoicing::SYNCHRONIZED,
			'seller' => new \thirdParty\ThirdParty(),
			'buyer' => new \thirdParty\ThirdParty(),
			'invoice' => $eInvoice,
			'priceExcludingVat' => $eInvoice['priceExcludingVat'],
			'priceIncludingVat' => $eInvoice['priceIncludingVat'],
			'netPriceIncludingVat' => $eInvoice['priceIncludingVat'],
			'amountDueForPayment' => $eInvoice['priceIncludingVat'],
			'hasVat' => $eInvoice['hasVat'],
			'vat' => $eInvoice['vat'],
			'pdpStatus' => InvoicingSetting::STATUS_RECEIVED,
			'createdAt' => \Clock::datetime(),
		]);

		InvoicingLib::create($eInvoicing);

		// Sans build() : la plateforme pose le lien à l'envoi (`InvoicingLib::afterCreate()`), aucun formulaire
		\selling\Invoice::model()->update($eInvoice, ['invoicing' => $eInvoicing]);

		$eInvoicing = InvoicingLib::getById($eInvoicing['id']);
		$eInvoicing['invoice'] = \selling\InvoiceLib::getById($eInvoice['id']);

		return $eInvoicing;

	}

}
?>
