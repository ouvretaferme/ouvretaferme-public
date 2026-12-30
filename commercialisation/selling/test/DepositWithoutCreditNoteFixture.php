<?php
namespace selling;

/**
 * Ce que les factures d'acompte d'une vente portent, face à l'argent que la vente a gardé, et les deux chemins par
 * lesquels un règlement se note à côté de l'acompte : le panneau de règlement de la vente, et `PATCH sale/{id}/payments`.
 *
 * Un acompte rendu demande un avoir, ou un refus : les deux issues tiennent la même égalité, que
 * `assertDepositsCovered()` juge sans choisir entre elles.
 *
 * Un trait, pour les tests de `selling` et de `pass`, qui héritent tous de `\pass\PassFixtureTest`. Il vit hors d'un
 * `.t.php`, que le lanceur instancierait : chaque fichier qui en fait `use` le charge d'abord par `require_once`.
 */
trait DepositWithoutCreditNoteFixture {

	/**
	 * @return array<string, \Closure(Sale, float): string> Chaque chemin rend ce que le produit a répondu
	 */
	private function getWays(): array {

		return [
			'à l\'écran' => $this->noteOnScreen(...),
			'par l\'API' => $this->noteByApi(...),
		];

	}

	// Le panneau ouvert, « Ajouter un autre paiement », puis « Enregistrer »
	private function noteOnScreen(Sale $eSale, float $amount): string {

		$input = $this->readPanelForm($this->renderPanel('selling/sale', 'updatePayment', ['id' => (string)$eSale['id']]));

		return $this->postSale('selling/sale', 'doUpdatePaymentCollection', $this->addLine($input, $amount));

	}

	private function postSale(string $page, string $action, array $input): string {
		return json_encode($this->describeAction($this->runOpen(fn() => $this->runPage($page, $action, 'POST', $input))), JSON_UNESCAPED_UNICODE);
	}

	// L'API reçoit la liste entière : un règlement encore modifiable qui n'y figure pas serait supprimé, un règlement clos y est refusé
	private function noteByApi(Sale $eSale, float $amount): string {

		$payments = \payment\PaymentTransactionLib::getAll($eSale)
			->find(fn(\payment\Payment $ePayment) => $ePayment->acceptUpdate())
			->makeArray(fn(\payment\Payment $ePayment) => [
				'id' => $ePayment['id'],
				'method' => $ePayment['method']['id'],
				'amountIncludingVat' => $ePayment['amountIncludingVat'],
				'status' => $ePayment['status'],
				'paidAt' => $ePayment['paidAt'],
			]);

		$payments[] = [
			'method' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER)['id'],
			'amountIncludingVat' => $amount,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date(),
		];

		return $this->patchSale('payments', $eSale, ['payments' => array_values($payments)]);

	}

	// L'appel connecte le porteur du jeton : le compte d'avant est remis ensuite
	private function patchSale(string $gesture, Sale $eSale, array $body = []): string {

		$eUserOnline = \user\ConnectionLib::getOnline();

		try {
			$response = $this->callApi('PATCH', 'sale/{id}/'.$gesture, body: $body, get: ['id' => $eSale['id']]);
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
			\structure\MemberLib::clearCache();
		}

		return $response['status'].(($response['status'] === 200) ? '' : ' '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

	}

	/**
	 * La vente et ses factures d'acompte, relues en base. `invoiced` est ce que les factures d'acompte portent, leurs avoirs
	 * déduits : une facture d'acompte générée ne se retire que par un avoir, et compte encore si elle est annulée sans lui.
	 *
	 * @return array{sale: string, paymentStatus: ?string, paymentAmount: ?float, paid: float, invoiced: float, deposits: list<string>, credits: int}
	 */
	private function readDeposits(Sale $eSale): array {

		$eSaleRead = Sale::model()
			->select(['preparationStatus', 'paymentStatus', 'paymentAmount'])
			->whereId($eSale['id'])
			->get();

		$cPayment = \payment\Payment::model()
			->select(['amountIncludingVat'])
			->whereSale($eSale)
			->whereStatus(\payment\Payment::PAID)
			->getCollection();

		$cInvoice = Invoice::model()
			->select(['id', 'status', 'priceIncludingVat', 'creditNoteOf'])
			->whereDepositSale($eSale)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$cInvoiceDeposit = $cInvoice->find(fn(Invoice $eInvoice) => $eInvoice['creditNoteOf']->empty());
		$cInvoiceCredit = $cInvoice->find(fn(Invoice $eInvoice) => $eInvoice['creditNoteOf']->notEmpty() and $eInvoice['status'] !== Invoice::CANCELED);

		return [
			'sale' => $eSaleRead['preparationStatus'],
			'paymentStatus' => $eSaleRead['paymentStatus'],
			'paymentAmount' => $eSaleRead['paymentAmount'],
			'paid' => round(array_sum($cPayment->getColumn('amountIncludingVat')), 2),
			'invoiced' => round(array_sum($cInvoiceDeposit->getColumn('priceIncludingVat')) + array_sum($cInvoiceCredit->getColumn('priceIncludingVat')), 2),
			'deposits' => array_values($cInvoiceDeposit->getColumn('status')),
			'credits' => $cInvoiceCredit->count(),
		];

	}

	// `$defect` dit le défaut en une phrase, `$answer` ce que le produit a répondu au geste
	private function assertDepositsCovered(Sale $eSale, string $defect, string $answer): void {

		$deposits = $this->readDeposits($eSale);

		$this->assertTrue($deposits['invoiced'] <= $deposits['paid'], $defect.' Réponse : '.$answer.'. Relu : '.json_encode($deposits, JSON_UNESCAPED_UNICODE));

	}

}

/**
 * Une vente de 100 € hors taxes à un professionnel, 105,50 € toutes taxes, confirmée, 40 € réglés d'avance puis facturés
 * par la page « Créer une facture d'acompte ».
 */
trait DepositSaleFixture {

	const float PRICE = 105.5;
	const float DEPOSIT = 40.0;

	/** Le document de chaque acompte généré, écrit dans le stockage, que l'annulation de la transaction ne retire pas. */
	private array $hashes = [];

	public function setUp(): void {

		parent::setUp();

		\structure\FixtureLib::lockRegimeRows($this->eStructure);

	}

	public function tearDown(): void {

		foreach($this->hashes as $hash) {
			\media\MediaSetting::$mediaDriver->delete(new \media\PdfContentUi()->getBasenameByHash($hash));
		}

		$this->hashes = [];

		parent::tearDown();

	}

	private function readState(Sale $eSale): array {

		$deposits = $this->readDeposits($eSale);

		return [$deposits['paymentStatus'], $deposits['paymentAmount']];

	}

	private function createSalePaid(): Sale {

		$eSale = $this->createSale($this->getCustomerInvoiced(), [
			'preparationStatus' => Sale::CONFIRMED,
			'taxes' => Sale::EXCLUDING,
		]);

		$this->createItem($eSale, unitPrice: 100.0);

		$answer = $this->noteByApi($eSale, self::DEPOSIT);
		$eSale = SaleLib::getById($eSale['id']);

		if([$eSale['priceIncludingVat'], ...$this->readState($eSale)] !== [self::PRICE, Sale::PARTIAL_PAID, self::DEPOSIT]) {
			throw new \Exception('Décor : une vente de 105,50 €, 40 € réglés. Réponse : '.$answer.'. Relu : '.json_encode([$eSale['priceIncludingVat'], $this->readDeposits($eSale)]));
		}

		return $eSale;

	}

	private function createSaleDeposited(): Sale {

		$eSale = $this->createSalePaid();

		$answer = $this->postSale('selling/invoice', 'doCreateDeposit', [
			'payment' => (string)$eSale['cPayment']->first()['id'],
			'date' => \Clock::date(),
			// Les SIREN du client et de la structure du décor
			'customerElectronicAddress' => '0225:000000059',
			'structureElectronicAddress' => '0225:000000034',
			'header' => '',
			'footer' => '',
			'status' => Invoice::CONFIRMED,
		]);

		$this->keepDocuments($eSale);

		$deposits = $this->readDeposits($eSale);

		if([$deposits['paid'], $deposits['invoiced'], $deposits['deposits']] !== [self::DEPOSIT, self::DEPOSIT, [Invoice::GENERATED]]) {
			throw new \Exception('Décor : l\'acompte de 40 € facturé. Réponse : '.$answer.'. Relu : '.json_encode($deposits));
		}

		return SaleLib::getById($eSale['id']);

	}

	// Les documents des factures de la vente, que `tearDown()` retire du stockage
	private function keepDocuments(Sale $eSale): void {

		$cInvoice = Invoice::model()
			->select(['id', 'content'])
			->whereCustomer($eSale['customer'])
			->whereContent('!=', NULL)
			->getCollection();

		foreach($cInvoice as $eInvoice) {
			$this->hashes[] = PdfContent::model()
				->whereId($eInvoice['content'])
				->getValue('hash');
		}

	}

	/** Le professionnel du décor, avec le SIRET et l'adresse sans lesquels il ne se facture pas. */
	private function getCustomerInvoiced(): Customer {

		return $this->once('customerInvoiced', function() {

			$eCustomer = $this->getCustomerPro();
			$eCustomer->merge([
				'siret' => '00000005900014',
				'invoiceStreet1' => '1 rue du Décor',
				'invoicePostcode' => '63000',
				'invoiceCity' => 'Clermont-Ferrand',
				'destination' => Customer::INDIVIDUAL,
			]);

			// Sans build() : la fiche est posée, sa validation est éprouvée par CustomerApi
			CustomerLib::update($eCustomer, ['siret', 'invoiceStreet1', 'invoicePostcode', 'invoiceCity', 'destination']);

			return CustomerLib::getById($eCustomer['id']);

		});

	}

}
?>
