<?php
namespace selling;

/**
 * Le filtre `paymentStatus` de `saleList` et l'état que rend une vente, face à la recherche de l'écran des ventes
 * (`SaleLib::applyPaymentStatus()`). Une vente facturée se règle sur sa facture et garde en base l'état qu'elle avait
 * avant : le filtre la trouve par l'état de sa facture, et la réponse rend cet état.
 *
 * Le même filtre d'`invoiceList` et l'état que rend une facture, face à la recherche de l'écran des factures
 * (`InvoiceLib::applyPaymentStatus()`). Les factures d'abonnement que des avoirs couvrent sont dans `\pass\FinalSettledTest`.
 *
 * Lancement : dev/test package=selling file=SalePaymentStatusApi
 */
class SalePaymentStatusApiTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	/**
	 * Une vente livrée du client du décor, dans l'état de règlement voulu. Sans `build()` ni `SaleLib::create()` : l'état est
	 * un calcul des règlements (`\payment\PaymentTransactionLib::recalculate()`), que le test pose tel quel.
	 */
	private function createSaleWithStatus(?string $paymentStatus, Invoice $eInvoice = new Invoice(), float $price = 10.00, string $preparationStatus = Sale::DELIVERED, \pass\Pass $ePass = new \pass\Pass()): int {

		$eSale = new Sale([
			'structure' => $this->eStructure,
			'customer' => $this->getCustomer(),
			'profile' => Sale::SALE,
			'type' => Sale::PRIVATE,
			'taxes' => Sale::INCLUDING,
			'hasVat' => FALSE,
			'items' => 1,
			'preparationStatus' => $preparationStatus,
			'priceExcludingVat' => $price,
			'priceIncludingVat' => $price,
			'deliveredAt' => \Clock::date(),
			'paymentStatus' => $paymentStatus,
			'invoice' => $eInvoice,
			'pass' => $ePass,
		]);

		Sale::model()->insert($eSale);

		return $eSale['id'];

	}

	/** Une facture du client du décor dans l'état de règlement voulu, écrite à plat pour la même raison que la vente. */
	private function createInvoiceWithStatus(?string $paymentStatus, float $price = 10.00, string $status = Invoice::GENERATED, \structure\Structure $eStructure = new \structure\Structure()): Invoice {

		$eInvoice = new Invoice([
			'structure' => $eStructure->empty() ? $this->eStructure : $eStructure,
			'customer' => $this->getCustomer(),
			'number' => 'ZR-'.uniqid(),
			'profile' => Invoice::FINAL,
			'sales' => [],
			'taxes' => Invoice::INCLUDING,
			'hasVat' => FALSE,
			'vatByRate' => [],
			'vat' => 0.0,
			'priceExcludingVat' => $price,
			'priceIncludingVat' => $price,
			'netPriceIncludingVat' => $price,
			'status' => $status,
			'date' => \Clock::date(),
			'paymentStatus' => $paymentStatus,
		]);

		Invoice::model()->insert($eInvoice);

		return $eInvoice;

	}

	/** Un règlement payé de la vente, écrit à plat : la recherche d'un trop-perçu ne lit que son montant et son état. */
	private function createPayment(int $sale, float $amount): void {

		$eMethod = \payment\MethodLib::getForManualPayment($this->eStructure, new Customer())->first();

		$ePayment = new \payment\Payment([
			'source' => \payment\Payment::SALE,
			'sale' => new Sale(['id' => $sale]),
			'customer' => $this->getCustomer(),
			'structure' => $this->eStructure,
			'amountIncludingVat' => $amount,
			'method' => $eMethod,
			'methodName' => $eMethod['name'],
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date(),
		]);

		\payment\Payment::model()->insert($ePayment);

	}

	/** L'état rendu de chaque vente, ou facture, du client du décor que la liste filtrée trouve, par identifiant. */
	private function listStatus(string $paymentStatus, string $route = 'saleList', array $get = []): array {

		$response = $this->callApi('GET', $route, get: $get + ['customer' => $this->getCustomer()['id'], 'paymentStatus' => $paymentStatus, 'limit' => 100]);

		$this->assertEquals([200, count($response['body']['list'] ?? [])], [$response['status'], $response['body']['count'] ?? NULL], $paymentStatus.' : le total annonce les pièces rendues');

		$found = array_column($response['body']['list'], 'paymentStatus', 'id');
		ksort($found);

		return $found;

	}

	/** Une vente facturée se trouve et se lit par l'état de sa facture, la vente gardant le sien en base. */
	public function testInvoicedSaleIsReadThroughItsInvoice(): void {

		$sale = $this->createSaleWithStatus(Sale::NOT_PAID, $this->createInvoiceWithStatus(Invoice::PAID));

		$this->assertEquals([$sale => Sale::PAID], $this->listStatus(Sale::PAID), 'la vente que sa facture règle est parmi les ventes payées');
		$this->assertEquals([], $this->listStatus(Sale::NOT_PAID), 'et n\'est plus parmi les ventes non payées');

		$read = $this->callApi('GET', 'sale/{id}', get: ['id' => $sale]);

		$this->assertEquals([200, Sale::PAID], [$read['status'], $read['body']['paymentStatus'] ?? NULL], 'la vente lue seule dit le même état');
		$this->assertEquals(Sale::NOT_PAID, Sale::model()->whereId($sale)->getValue('paymentStatus'), 'l\'état de la vente en base ne bouge pas');

	}

	/** Chaque état trouve la vente sans facture et la vente facturée qui le portent, et chacune se lit dans cet état. */
	public function testEachStatusFindsWhatItReads(): void {

		$statuses = [Sale::NOT_PAID, Sale::PARTIAL_PAID, Sale::OVERPAID, Sale::PAID, Sale::NEVER_PAID, Sale::FAILED];
		$expected = [];

		foreach($statuses as $position => $status) {

			// L'état que la vente facturée garde en base est celui d'une autre ligne : le filtre qui le lirait la rangerait là
			$other = $statuses[($position + 1) % count($statuses)];

			$expected[$status] = [
				$this->createSaleWithStatus($status) => $status,
				$this->createSaleWithStatus($other, $this->createInvoiceWithStatus($status)) => $status,
			];

		}

		// Sans aucun règlement, la vente comme sa facture n'ont pas d'état : l'écran les range sous Non payé
		$expected[Sale::NOT_PAID] += [
			$this->createSaleWithStatus(NULL) => Sale::NOT_PAID,
			$this->createSaleWithStatus(Sale::PAID, $this->createInvoiceWithStatus(NULL)) => Sale::NOT_PAID,
		];

		foreach($statuses as $status) {
			$this->assertEquals($expected[$status], $this->listStatus($status), 'les ventes cherchées par '.$status);
		}

	}

	/** L'écran a une recherche Remboursé, que l'API n'a pas : un avoir remboursé y reste sous Payé. */
	public function testRefundedCreditNoteStaysPaid(): void {

		$creditNote = $this->createSaleWithStatus(Sale::PAID, price: -10.00);
		$creditNoteInvoiced = $this->createSaleWithStatus(NULL, $this->createInvoiceWithStatus(Invoice::PAID, price: -10.00), price: -10.00);

		$this->assertEquals([$creditNote => Sale::PAID, $creditNoteInvoiced => Sale::PAID], $this->listStatus(Sale::PAID), 'les avoirs remboursés, sur l\'avoir comme sur sa facture');

	}

	/** Une vente annulée que ses règlements laissent créditrice se cherche par Trop-perçu, comme à l'écran. */
	public function testCanceledSaleToRefundIsOverpaid(): void {

		$sale = $this->createSaleWithStatus(Sale::PARTIAL_PAID, preparationStatus: Sale::CANCELED);
		$this->createPayment($sale, 4.00);

		$this->createSaleWithStatus(Sale::NOT_PAID, preparationStatus: Sale::CANCELED);

		$this->assertEquals([$sale], array_keys($this->listStatus(Sale::OVERPAID)), 'l\'annulée à rembourser, et elle seule');

	}

	/**
	 * La vente d'un abonnement résilié, réglée ensuite en entier, est à trop-perçu quand la structure a les abonnements, et
	 * reste payée quand elle ne les a pas, comme à l'écran. L'abonnement n'existe pas en base : ces deux recherches ne lisent
	 * que son identifiant sur la vente.
	 */
	public function testCanceledSubscriptionIsOverpaid(): void {

		$sale = $this->createSaleWithStatus(Sale::PAID, preparationStatus: Sale::CANCELED, ePass: new \pass\Pass(['id' => 4294967295]));
		$this->createPayment($sale, 10.00);

		$structures = \pass\PassSetting::$structures;

		try {

			foreach([
				'sans les abonnements, sous Payé seulement' => [[], [[], [$sale]]],
				'avec les abonnements, sous Trop-perçu seulement' => [[$this->eStructure['id']], [[$sale], []]],
			] as $case => [$open, $expected]) {

				\pass\PassSetting::$structures = $open;

				$this->assertEquals($expected, [array_keys($this->listStatus(Sale::OVERPAID)), array_keys($this->listStatus(Sale::PAID))], $case);

			}

		} finally {
			\pass\PassSetting::$structures = $structures;
		}

	}

	/** Une facture sans aucun règlement n'a pas d'état en base : elle se cherche sous Non payé, et chaque état ne trouve que les siennes. */
	public function testInvoiceWithoutPaymentIsFoundNotPaid(): void {

		$statuses = [Invoice::NOT_PAID, Invoice::PARTIAL_PAID, Invoice::OVERPAID, Invoice::PAID, Invoice::NEVER_PAID, Invoice::FAILED];
		$expected = array_fill_keys($statuses, []);

		foreach([NULL, ...$statuses] as $status) {
			$expected[$status ?? Invoice::NOT_PAID][] = $this->createInvoiceWithStatus($status)['id'];
		}

		foreach($statuses as $status) {
			$this->assertEquals($expected[$status], array_keys($this->listStatus($status, 'invoiceList')), 'les factures cherchées par '.$status);
		}

	}

	/** L'état lu est celui qui a fait trouver la facture, dans la liste comme seule. */
	public function testInvoiceWithoutPaymentReadsNotPaid(): void {

		$eInvoice = $this->createInvoiceWithStatus(NULL);
		$eInvoicePaid = $this->createInvoiceWithStatus(Invoice::PAID);

		$read = fn(Invoice $eInvoiceRead): ?string => $this->callApi('GET', 'invoice/{id}', get: ['id' => $eInvoiceRead['id']])['body']['paymentStatus'] ?? NULL;

		$this->assertEquals([Invoice::NOT_PAID, Invoice::PAID], [$read($eInvoice), $read($eInvoicePaid)], 'lue seule, sans règlement puis payée');

		$response = $this->callApi('GET', 'invoiceList', get: ['customer' => $this->getCustomer()['id'], 'limit' => 100]);
		$list = array_column($response['body']['list'] ?? [], 'paymentStatus', 'id');
		ksort($list);

		$this->assertEquals([$eInvoice['id'] => Invoice::NOT_PAID, $eInvoicePaid['id'] => Invoice::PAID], $list, 'lue dans la liste sans filtre');
		$this->assertEquals(NULL, Invoice::model()->select(['paymentStatus'])->whereId($eInvoice)->get()['paymentStatus'], 'l\'état en base ne bouge pas');

	}

	/** L'écran range une facture d'avoir sous Remboursé ou À rembourser, que l'API n'a pas : elle y reste sous l'état de son règlement. */
	public function testCreditNoteInvoiceStaysUnderItsStatus(): void {

		$notPaid = [
			$this->createInvoiceWithStatus(NULL, price: -10.00)['id'],
			$this->createInvoiceWithStatus(Invoice::NOT_PAID, price: -10.00)['id'],
		];
		$partial = $this->createInvoiceWithStatus(Invoice::PARTIAL_PAID, price: -10.00)['id'];
		$paid = $this->createInvoiceWithStatus(Invoice::PAID, price: -10.00)['id'];

		$this->assertEquals([$notPaid, [$partial], [$paid]], [
			array_keys($this->listStatus(Invoice::NOT_PAID, 'invoiceList')),
			array_keys($this->listStatus(Invoice::PARTIAL_PAID, 'invoiceList')),
			array_keys($this->listStatus(Invoice::PAID, 'invoiceList')),
		], 'les factures d\'avoir non remboursées, remboursée en partie et remboursée');

	}

	/** Non payé rend aussi les annulées et les brouillons, que `status` écarte, et jamais la facture d'une autre structure. */
	public function testNotPaidInvoicesKeepTheOtherFilters(): void {

		$generated = $this->createInvoiceWithStatus(NULL)['id'];
		$canceled = $this->createInvoiceWithStatus(NULL, status: Invoice::CANCELED)['id'];
		$draft = $this->createInvoiceWithStatus(NULL, status: Invoice::DRAFT)['id'];
		$eInvoiceOther = $this->createInvoiceWithStatus(NULL, eStructure: \structure\StructureLib::getById(\structure\FixtureLib::F2));

		$this->assertEquals(\structure\FixtureLib::F2, Invoice::model()->select(['structure'])->whereId($eInvoiceOther)->get()['structure']['id'], 'témoin : la facture de l\'autre structure existe, au même client');
		$this->assertEquals([$generated, $canceled, $draft], array_keys($this->listStatus(Invoice::NOT_PAID, 'invoiceList')), 'sans autre filtre');
		$this->assertEquals([$generated], array_keys($this->listStatus(Invoice::NOT_PAID, 'invoiceList', ['status' => Invoice::GENERATED])), 'les seules factures générées');

	}

}
?>
