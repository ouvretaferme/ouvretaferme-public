<?php
namespace bank;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le panneau « Rapprocher » d'un client professionnel montre ses factures, et replie dessous ses ventes non facturées.
 *
 * Chaque cas ouvre la page du panneau sur un virement reçu, puis lit ce qu'elle replie et ce que l'écran rend. Une
 * vente repliée garde sa case : elle se rapproche comme les autres.
 *
 * Lancement : dev/test package=bank file=ReconciliationSalesFolded
 */
class ReconciliationSalesFoldedTest extends ReconciliationFixtureTest {

	use \structure\PageReplayFixture;

	const EMAIL_ADMIN = 'decor.f1.admin@example.org';

	/** Le virement, qu'aucune pièce du décor n'égale : rien n'arrive coché. */
	const TRANSFER = 500.00;

	const SALE = 76.28;
	const SALE_OTHER = 121.87;
	const INVOICE = 137.90;

	private function setCustomerType(\selling\Sale|\selling\Invoice $eElement, string $type): \selling\Customer {

		\selling\Customer::model()
			->whereId($eElement['customer']['id'])
			->update(['type' => $type]);

		return \selling\CustomerLib::getById($eElement['customer']['id']);

	}

	private function createSaleNotInvoiced(float $amount = self::SALE): \selling\Sale {
		return $this->createSaleForExport($amount, \Clock::date(), withPayment: FALSE);
	}

	/** Le panneau ne propose que les factures dont le document est fait. */
	private function createInvoiceToSettle(float $amount): \selling\Invoice {

		$eInvoice = $this->createSellingInvoice($amount);

		\selling\Invoice::model()
			->whereId($eInvoice['id'])
			->update(['status' => \selling\Invoice::GENERATED]);

		return \selling\InvoiceLib::getById($eInvoice['id']);

	}

	/** Les données du panneau ouvert sur ce client, ou NULL quand il ne s'ouvre pas. */
	private function open(\selling\Customer $eCustomer, float $amount = self::TRANSFER, array $input = []): ?\stdClass {

		$eCashflow = $this->createBankCashflow(($amount < 0) ? Cashflow::DEBIT : Cashflow::CREDIT, $amount, 'Virement du client');

		$thrown = $this->replayPage('bank/reconciliation', 'create', 'GET', \user\UserLib::getByEmail(self::EMAIL_ADMIN), [
			'structure' => (string)$this->eStructure['id'],
			'cashflow' => (string)$eCashflow['id'],
			'customer' => (string)$eCustomer['id'],
		] + $input);

		if($this->assertTrue($thrown instanceof \ViewAction, 'le panneau s\'ouvre : '.$this->describeThrown($thrown)) === FALSE) {
			return NULL;
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

	}

	private function has(\Collection $cElement, \selling\Sale|\selling\Invoice $eElementSearched): bool {
		return $cElement->contains(fn(\Element $eElement) => ($eElement::class === $eElementSearched::class and $eElement->is($eElementSearched)));
	}

	private function render(\stdClass $data): string {

		return new ReconciliationUi()->reconciliate(
			$data->eStructure, $data->e, $data->eCustomer, $data->eThirdParty,
			$data->cElement, $data->cElementCreditNote,
			$data->customerAutoDetected, $data->thirdPartyAutoDetected, $data->cPaymentMethod,
			$data->isByAmount, $data->amountMissing, $data->gapMax, $data->paymentMax,
			$data->checked, $data->eMethodFilter, $data->ePaymentPending, $data->isReopened,
			$data->eElementChecked, $data->origin, $data->month,
			$data->cSaleFolded, $data->isSaleFoldOpen
		)->body;

	}

	private function getCheckbox(\selling\Sale|\selling\Invoice $eElement): string {
		return 'value="'.Reconciliation::getCheckboxValue($eElement).'"';
	}

	public function testSalesOfAProfessionalAreFoldedUnderInvoices(): void {

		$eSale = $this->createSaleNotInvoiced();
		$eSaleOther = $this->createSaleNotInvoiced(self::SALE_OTHER);
		$eInvoice = $this->createInvoiceToSettle(self::INVOICE);

		$data = $this->open($this->setCustomerType($eInvoice, \selling\Customer::PRO));

		if($data === NULL) {
			return;
		}

		$this->assertTrue($this->has($data->cSaleFolded, $eSale) and $this->has($data->cSaleFolded, $eSaleOther), 'les deux ventes sont repliées');
		$this->assertTrue($this->has($data->cElement, $eInvoice), 'la facture est proposée');
		$this->assertFalse($this->has($data->cSaleFolded, $eInvoice), 'et n\'est pas repliée');

		$html = $this->render($data);
		$parts = explode('util-fold-content', $html);

		if($this->assertEquals(2, count($parts), 'le panneau porte un seul pli') === FALSE) {
			return;
		}

		$this->assertTrue(str_contains($parts[0], $this->getCheckbox($eInvoice)), 'la facture est rendue avant le pli');
		$this->assertFalse(str_contains($parts[0], $this->getCheckbox($eSale)), 'aucune vente ne passe devant');

		foreach([$eSale, $eSaleOther] as $eSaleFolded) {
			$this->assertEquals(1, substr_count($parts[1], $this->getCheckbox($eSaleFolded)), 'la vente repliée garde sa case, une seule fois');
		}

	}

	public function testSalesOfAPrivateCustomerStayInTheList(): void {

		$eSale = $this->createSaleNotInvoiced();
		$eInvoice = $this->createInvoiceToSettle(self::INVOICE);

		$data = $this->open($this->setCustomerType($eInvoice, \selling\Customer::PRIVATE));

		if($data === NULL) {
			return;
		}

		$this->assertTrue($this->has($data->cElement, $eSale) and $this->has($data->cElement, $eInvoice), 'la vente et la facture sont proposées');
		$this->assertTrue($data->cSaleFolded->empty(), 'rien n\'est replié');
		$this->assertFalse(str_contains($this->render($data), 'util-fold-content'), 'et le panneau n\'a pas de pli');

	}

	public function testSalesStayVisibleWithoutInvoice(): void {

		$eSale = $this->createSaleNotInvoiced();

		$data = $this->open($this->setCustomerType($eSale, \selling\Customer::PRO));

		if($data === NULL) {
			return;
		}

		$this->assertTrue($this->has($data->cElement, $eSale), 'la vente est proposée');
		$this->assertTrue($data->cSaleFolded->empty(), 'sans facture à régler, elle n\'est pas repliée');

	}

	public function testACheckedSaleOpensTheList(): void {

		$eSale = $this->createSaleNotInvoiced();
		$eInvoice = $this->createInvoiceToSettle(self::INVOICE);
		$eCustomer = $this->setCustomerType($eInvoice, \selling\Customer::PRO);

		$data = $this->open($eCustomer, input: ['paymentMethod' => '0', 'checked' => [Reconciliation::getCheckboxValue($eInvoice)]]);

		if($data === NULL) {
			return;
		}

		$this->assertTrue($this->has($data->cSaleFolded, $eSale) and str_contains($this->render($data), 'util-fold util-fold-open') === FALSE, 'la facture cochée laisse la vente repliée');

		$data = $this->open($eCustomer, input: ['paymentMethod' => '0', 'checked' => [Reconciliation::getCheckboxValue($eSale)]]);

		if($data === NULL) {
			return;
		}

		$this->assertEquals([Reconciliation::getCheckboxValue($eSale)], array_values($data->checked), 'la vente revient cochée');
		$this->assertTrue($this->has($data->cSaleFolded, $eSale), 'sous les factures');
		$this->assertTrue(str_contains($this->render($data), 'util-fold util-fold-open'), 'dans un pli ouvert');

	}

	public function testASaleOfTheExactAmountOpensTheList(): void {

		$eSale = $this->createSaleNotInvoiced();
		$eInvoice = $this->createInvoiceToSettle(self::INVOICE);

		$data = $this->open($this->setCustomerType($eInvoice, \selling\Customer::PRO), self::SALE);

		if($data === NULL) {
			return;
		}

		$this->assertTrue($this->has($data->cElement, $eSale) and $this->has($data->cElement, $eInvoice), 'la vente et la facture sont proposées');
		$this->assertTrue(str_contains($this->render($data), 'util-fold util-fold-open'), 'la vente que le virement règle est dans un pli ouvert');

	}

	/** Seule une facture électronique émise et vivante est une facture que le client règle. */
	public function testOnlyALivingIssuedInvoicingFoldsSales(): void {

		$eSale = $this->createSaleNotInvoiced();
		$eCustomer = $this->setCustomerType($eSale, \selling\Customer::PRO);
		$eCashflow = $this->buildCashflow(Cashflow::CREDIT, self::TRANSFER);

		foreach([
			'émise' => [\invoicing\Invoicing::OUT, \invoicing\InvoicingSetting::STATUS_SENT, 1],
			'émise et rejetée' => [\invoicing\Invoicing::OUT, first(\invoicing\InvoicingSetting::DEAD_STATUSES), 0],
			'reçue' => [\invoicing\Invoicing::IN, \invoicing\InvoicingSetting::STATUS_SENT, 0],
		] as $label => [$direction, $pdpStatus, $expected]) {

			$cElement = new \Collection([
				$eSale,
				new \invoicing\Invoicing(['id' => 1, 'direction' => $direction, 'type' => 380, 'pdpStatus' => $pdpStatus]),
			]);

			$this->assertEquals($expected, ReconciliationLib::getSalesToFold($cElement, $eCustomer, $eCashflow)->count(), 'facture électronique '.$label);

		}

	}

	/** Le règlement déjà enregistré sur une vente attend son opération bancaire : il reste avec les factures. */
	public function testARecordedPaymentIsNotFolded(): void {

		$eSale = $this->createSaleForExport(self::SALE, \Clock::date());
		$eSaleNotPaid = $this->createSaleNotInvoiced(self::SALE_OTHER);
		$eInvoice = $this->createInvoiceToSettle(self::INVOICE);

		$data = $this->open($this->setCustomerType($eInvoice, \selling\Customer::PRO));

		if($data === NULL) {
			return;
		}

		$cPayment = $data->cElement->find(fn(\Element $eElement) => ($eElement instanceof \payment\Payment and $eElement['sale']->is($eSale)));

		$this->assertEquals(1, $cPayment->count(), 'le règlement de la vente est proposé');
		$this->assertEquals([$eSaleNotPaid['id']], array_values($data->cSaleFolded->getIds()), 'seule la vente sans règlement est repliée');

	}

	public function testARefundFoldsNothing(): void {

		$eSale = $this->createSaleNotInvoiced(-1 * self::SALE);
		$eInvoice = $this->createInvoiceToSettle(-1 * self::INVOICE);

		$data = $this->open($this->setCustomerType($eInvoice, \selling\Customer::PRO), -1 * self::TRANSFER);

		if($data === NULL) {
			return;
		}

		$this->assertTrue($this->has($data->cElement, $eSale) and $this->has($data->cElement, $eInvoice), 'la vente à rembourser et l\'avoir sont proposés');
		$this->assertTrue($data->cSaleFolded->empty(), 'au débit, rien n\'est replié');

	}

}
?>
