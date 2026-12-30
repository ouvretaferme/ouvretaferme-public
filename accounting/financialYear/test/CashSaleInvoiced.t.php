<?php
namespace financialYear;

/**
 * Une vente livrée dans l'exercice, payée au cahier de caisse au début du suivant puis facturée, à l'engagement : la clôture
 * constate la vente une fois, par sa facture, et la ligne du cahier ne s'y ajoute pas.
 *
 * Lancement : dev/test package=financialYear file=CashSaleInvoiced
 */
class CashSaleInvoicedTest extends \preaccounting\FecFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F2;

	const NOTHING = [];

	/** Payée en partie au cahier, la vente est constatée entière, et la ligne du cahier, qui la règle, ne s'y ajoute pas. */
	public function testAPaymentIsNotAccruedBesideItsSale(): void {
		$this->assertAccruedOnce(['701' => 100.0, '4181' => -120.0, '44587' => 20.0]);
	}

	/** La même vente, sa facture transmise à la plateforme. */
	public function testAPaymentIsNotAccruedBesideAnElectronicInvoice(): void {
		$this->assertAccruedOnce(['701' => 100.0, '4181' => -120.0, '44587' => 20.0], isElectronic: TRUE);
	}

	public function testAPaymentIsNotAccruedBesideItsSaleWithTaxOnDebits(): void {
		$this->assertAccruedOnce(['701' => 100.0, '4181' => -120.0, '44587' => 20.0], vatChargeability: \structure\Configuration::DEBIT);
	}

	public function testAPaymentIsNotAccruedBesideAnElectronicInvoiceWithTaxOnDebits(): void {
		$this->assertAccruedOnce(['701' => 100.0, '4181' => -120.0, '44587' => 20.0], vatChargeability: \structure\Configuration::DEBIT, isElectronic: TRUE);
	}

	/** L'option pour les débits, écrite sur les factures, ne change pas ce que la clôture constate. */
	public function testAPaymentIsNotAccruedBesideItsSaleUnderTheDebitsOption(): void {
		$this->assertAccruedOnce(['701' => 100.0, '4181' => -120.0, '44587' => 20.0], vatChargeability: \structure\Configuration::DEBIT, vatDebitsOption: TRUE);
	}

	public function testAPaymentIsNotAccruedBesideItsSaleWithoutVat(): void {
		$this->assertAccruedOnce(['701' => 120.0, '4181' => -120.0], hasVat: FALSE);
	}

	public function testAPaymentIsNotAccruedBesideAnElectronicInvoiceWithoutVat(): void {
		$this->assertAccruedOnce(['701' => 120.0, '4181' => -120.0], hasVat: FALSE, isElectronic: TRUE);
	}

	public function testAPaymentInFullIsNotAccruedBesideItsSale(): void {
		$this->assertAccruedOnce(['701' => 100.0, '4181' => -120.0, '44587' => 20.0], amounts: [120.0]);
	}

	public function testAPaymentInFullIsNotAccruedBesideAnElectronicInvoice(): void {
		$this->assertAccruedOnce(['701' => 100.0, '4181' => -120.0, '44587' => 20.0], isElectronic: TRUE, amounts: [120.0]);
	}

	public function testTwoPaymentsAreNotAccruedBesideTheirSale(): void {
		$this->assertAccruedOnce(['701' => 100.0, '4181' => -120.0, '44587' => 20.0], amounts: [12.0, 24.0]);
	}

	/** Refusée par la plateforme, la facture laisse la vente à constater, une fois. */
	public function testAPaymentIsNotAccruedBesideARejectedInvoice(): void {

		$this->begin();
		$eInvoicing = $this->transmit($this->invoice(new \Collection([$this->sellPaidInJanuary()])));

		// Sans build() : la plateforme rend ce statut, aucun formulaire ne le saisit
		\invoicing\Invoicing::model()->whereId($eInvoicing['id'])->update(['pdpStatus' => \invoicing\InvoicingSetting::DEAD_STATUSES[0]]);

		$this->assertEquals(['701' => 100.0, '4181' => -120.0, '44587' => 20.0], $this->close());

	}

	/** Un avoir de décembre baisse la vente constatée, et la ligne du cahier ne s'y ajoute pas. */
	public function testAPaymentIsNotAccruedBesideASaleWithACreditNote(): void {

		$this->begin();
		$this->sellWithCreditNotePaidInJanuary(36.0);

		$this->assertEquals(['701' => 70.0, '4181' => -84.0, '44587' => 14.0], $this->close());

	}

	/** L'avoir rend toute la vente : chacun a son écriture, et la ligne du cahier n'en a pas. */
	public function testAPaymentIsNotAccruedBesideASaleAndItsCreditNoteOfTheSameAmount(): void {

		$this->begin();
		$this->sellWithCreditNotePaidInJanuary(120.0);

		$this->assertEquals([], $this->close());

		$hash = ReconciliationLib::getEntryHash(ReconciliationLib::getByCheck($this->getYear('2026-12-15'), ReconciliationLib::CHECK_ACCRUAL));
		$cOperation = \journal\Operation::model()->select(['type', 'amount'])->whereHash($hash)->whereAccountLabel('LIKE', '701%')->sort(['type' => SORT_ASC])->getCollection();

		$this->assertEquals([[\journal\Operation::DEBIT, 100.0], [\journal\Operation::CREDIT, 100.0]], $cOperation->makeArray(fn($eOperation) => [$eOperation['type'], $eOperation['amount']]), 'le produit de la vente et celui de son avoir');

	}

	/** L'avoir remboursé au cahier en janvier est constaté avec sa vente, et son remboursement ne s'y ajoute pas. */
	public function testARefundIsNotAccruedBesideItsCreditNote(): void {

		$this->begin();

		$this->setClock('2026-12-05 10:00:00');
		$eSale = $this->createSaleWithItems([[120.0, 20.0, new \product\Product(), '701']], withPayment: FALSE);
		$this->setClock('2026-12-20 10:00:00');
		$this->createCreditNote(\selling\SaleLib::getById($eSale['id']), 36.0);

		$eSaleCreditNote = \selling\Sale::model()->select('id')->whereDuplicateOf($eSale)->get();
		$this->settleInRegister(\selling\SaleLib::getById($eSaleCreditNote['id']), -36.0, paidAt: '2027-01-09');
		$this->invoice(new \Collection([\selling\SaleLib::getById($eSale['id'])]));

		$this->assertEquals(['701' => 70.0, '4181' => -84.0, '44587' => 14.0], $this->close());

	}

	/** Sans facture, ou sous une facture au brouillon ou annulée, la ligne du cahier est seule à constater la vente. */
	public function testAPaymentWithoutInvoiceIsAccrued(): void {
		$this->assertPaymentAccrued(NULL);
	}

	public function testAPaymentIsAccruedUnderADraft(): void {
		$this->assertPaymentAccrued(\selling\Invoice::DRAFT);
	}

	public function testAPaymentIsAccruedUnderACanceledInvoice(): void {
		$this->assertPaymentAccrued(\selling\Invoice::CANCELED);
	}

	private function assertPaymentAccrued(?string $status): void {

		$this->begin();
		$eSale = $this->sellPaidInJanuary();

		if($status !== NULL) {
			// Sans build() : le décor pose l'état de la facture, que l'écran ne ramène pas au brouillon
			\selling\Invoice::model()->update($this->invoice(new \Collection([$eSale])), ['status' => $status]);
		}

		$this->assertEquals(['701' => 10.0, '4181' => -12.0, '44587' => 2.0], $this->close());

	}

	/** La ligne d'une vente sans facture reste constatée à côté d'une autre vente facturée. */
	public function testThePaymentOfAnotherSaleIsAccrued(): void {

		$this->begin();
		$eSale = $this->sellPaidInJanuary();
		$this->sellPaidInJanuary([24.0]);
		$this->invoice(new \Collection([$eSale]));

		$this->assertEquals(['701' => 120.0, '4181' => -144.0, '44587' => 24.0], $this->close());

	}

	/** Passé puis relu, le point garde la ligne du cahier cochée, et elle ne revient pas en saisie. */
	public function testAPaymentIsReadBackFromTheEntry(): void {

		$this->begin();
		$this->sellPaidInJanuary();
		$this->close();

		$this->assertEquals([[[ClosingAccrualLib::SOURCE_CASH, 12.0, TRUE]], [], FALSE], $this->readBack());

	}

	/** Une ligne du cahier citée avec une autre pièce du même client se relit aussi. */
	public function testAPaymentIsReadBackBesideAnotherDocument(): void {

		$this->begin();
		$eSale = $this->sellPaidInJanuary();

		$this->setClock('2026-12-05 10:00:00');
		$this->invoice(new \Collection([$this->createSaleWithItems([[60.0, 20.0, new \product\Product(), '701']], ['customer' => $eSale['customer']], withPayment: FALSE)]));

		$this->assertEquals(['701' => 60.0, '4181' => -72.0, '44587' => 12.0], $this->close());
		$this->assertEquals([[[ClosingAccrualLib::SOURCE_SALE, 60.0, TRUE], [ClosingAccrualLib::SOURCE_CASH, 12.0, TRUE]], [], FALSE], $this->readBack());

	}

	/** Deux opérations d'un même cahier, dont l'une a le début du numéro de l'autre : seule la constatée revient cochée. */
	public function testAnOperationIsNotTakenForAnother(): void {

		$this->begin();
		$this->sellPaidInJanuary();
		$position = \cash\Cash::model()->whereSource(\cash\Cash::SELL_SALE)->sort(['id' => SORT_DESC])->getValue('position');
		$this->sellPaidInJanuary([24.0]);

		// Sans build() : le numéro que le cahier donne à une opération bien plus tardive
		\cash\Cash::model()->whereId(\cash\Cash::model()->whereSource(\cash\Cash::SELL_SALE)->sort(['id' => SORT_DESC])->getValue('id'))->update(['position' => (int)($position.'1')]);

		$this->write(fn(array $candidate) => $candidate['amountIncludingVat'] === 24.0);

		$this->assertEquals([[[ClosingAccrualLib::SOURCE_CASH, 12.0, FALSE], [ClosingAccrualLib::SOURCE_CASH, 24.0, TRUE]], [], FALSE], $this->readBack());

	}

	/** Facturée après le passage du point, la vente remplace la ligne du cahier : le point est à reprendre, et repris il n'a qu'elle. */
	public function testASaleInvoicedAfterTheEntryTakesItsPlace(): void {

		$this->begin();
		$eSale = $this->sellPaidInJanuary();
		$this->close();
		$this->invoice(new \Collection([$eSale]));

		$this->assertEquals([[[ClosingAccrualLib::SOURCE_SALE, 120.0, TRUE]], [], TRUE], $this->readBack(), 'avant de reprendre');

		$this->write(fn(array $candidate) => $candidate['isChecked']);

		$this->assertEquals(100.0, $this->getProduct('2026-12-15'), 'le produit de 2026');
		$this->assertEquals([[[ClosingAccrualLib::SOURCE_SALE, 120.0, TRUE]], [], FALSE], $this->readBack(), 'après');

	}

	/** La ligne du cahier laissée de côté, la vente facturée depuis arrive décochée. */
	public function testASaleArrivesUncheckedWhenItsPaymentWasLeftOut(): void {

		$this->begin();
		$eSale = $this->sellPaidInJanuary();
		$this->sellPaidInJanuary([24.0]);
		$this->write(fn(array $candidate) => $candidate['amountIncludingVat'] === 24.0);
		$this->invoice(new \Collection([$eSale]));

		$this->assertEquals([[[ClosingAccrualLib::SOURCE_SALE, 120.0, FALSE], [ClosingAccrualLib::SOURCE_CASH, 24.0, TRUE]], [], FALSE], $this->readBack());

	}

	/** De deux lignes de la même vente, une seule a été constatée : la vente arrive cochée, et n'est constatée qu'une fois. */
	public function testASaleArrivesCheckedWhenOneOfItsPaymentsWasAccrued(): void {

		$this->begin();
		$eSale = $this->sellPaidInJanuary([12.0, 24.0]);
		$this->write(fn(array $candidate) => $candidate['amountIncludingVat'] === 24.0);
		$this->invoice(new \Collection([$eSale]));

		$this->assertEquals([[[ClosingAccrualLib::SOURCE_SALE, 120.0, TRUE]], [], TRUE], $this->readBack());

		$this->write(fn(array $candidate) => $candidate['isChecked']);
		$this->assertEquals(100.0, $this->getProduct('2026-12-15'), 'le produit de 2026');

	}

	/** L'avoir d'une vente constatée par sa ligne du cahier arrive coché avec elle, et la vente avec l'avoir remboursé au cahier. */
	public function testASaleArrivesCheckedWithItsCreditNote(): void {
		$this->assertCreditNoteArrivesChecked(isRefund: FALSE);
	}

	public function testASaleArrivesCheckedWithItsRefundedCreditNote(): void {
		$this->assertCreditNoteArrivesChecked(isRefund: TRUE);
	}

	private function assertCreditNoteArrivesChecked(bool $isRefund): void {

		$this->begin();

		$this->setClock('2026-12-05 10:00:00');
		$eSale = $this->createSaleWithItems([[120.0, 20.0, new \product\Product(), '701']], withPayment: FALSE);
		$this->setClock('2026-12-20 10:00:00');
		$this->createCreditNote(\selling\SaleLib::getById($eSale['id']), 36.0);

		if($isRefund) {
			$eSaleCreditNote = \selling\Sale::model()->select('id')->whereDuplicateOf($eSale)->get();
			$this->settleInRegister(\selling\SaleLib::getById($eSaleCreditNote['id']), -36.0, paidAt: '2027-01-09');
		} else {
			$this->settleInRegister(\selling\SaleLib::getById($eSale['id']), 12.0, paidAt: '2027-01-09');
		}

		$this->write(fn(array $candidate) => $candidate['source'] === ClosingAccrualLib::SOURCE_CASH);
		$this->assertDecorPresent($this->getProduct('2026-12-15') === ($isRefund ? -30.0 : 10.0), 'la ligne du cahier est constatée');

		$this->invoice(new \Collection([\selling\SaleLib::getById($eSale['id'])]));

		$this->assertEquals([[[ClosingAccrualLib::SOURCE_SALE, 120.0, TRUE], [ClosingAccrualLib::SOURCE_SALE, -36.0, TRUE]], [], TRUE], $this->readBack());

		$this->write(fn(array $candidate) => $candidate['isChecked']);
		$this->assertEquals(70.0, $this->getProduct('2026-12-15'), 'le produit de 2026');

	}

	/** Les pièces d'un client qui ne tiennent pas dans la colonne font plusieurs écritures : chacune se relit, et la facture les remplace toutes. */
	public function testPaymentsOverSeveralEntriesAreReplacedTogether(): void {

		$this->begin();
		$eSale = $this->sellPaidInJanuary(array_fill(0, 10, 6.0));
		$this->assertEquals(['701' => 50.0, '4181' => -60.0, '44587' => 10.0], $this->close());

		$hash = ReconciliationLib::getEntryHash(ReconciliationLib::getByCheck($this->getYear('2026-12-15'), ReconciliationLib::CHECK_ACCRUAL));
		$this->assertDecorPresent(count(array_unique(\journal\Operation::model()->whereHash($hash)->getColumn('document'))) > 1, 'plusieurs écritures');

		$this->assertEquals([array_fill(0, 10, [ClosingAccrualLib::SOURCE_CASH, 6.0, TRUE]), [], FALSE], $this->readBack(), 'sans facture');

		$this->invoice(new \Collection([$eSale]));
		$this->assertEquals([[[ClosingAccrualLib::SOURCE_SALE, 120.0, TRUE]], [], TRUE], $this->readBack(), 'facturée');

		$this->write(fn(array $candidate) => $candidate['isChecked']);
		$this->assertEquals(100.0, $this->getProduct('2026-12-15'), 'le produit de 2026');

	}

	/** Une ligne saisie pour le client garde son écriture à côté de la ligne du cahier, puis à côté de la vente facturée. */
	public function testAnEnteredLineOfTheSameCustomerIsKept(): void {

		$this->begin();
		$eSale = $this->sellPaidInJanuary();
		$this->writeWithEnteredLine($eSale);

		$this->assertEquals(40.0, $this->getProduct('2026-12-15'));
		$this->assertEquals([[[ClosingAccrualLib::SOURCE_CASH, 12.0, TRUE]], [[ClosingAccrualLib::SOURCE_MANUAL, 36.0, TRUE]], FALSE], $this->readBack());

		$this->invoice(new \Collection([$eSale]));
		$this->write(fn(array $candidate) => TRUE);

		$this->assertEquals(130.0, $this->getProduct('2026-12-15'));
		$this->assertEquals([[[ClosingAccrualLib::SOURCE_SALE, 120.0, TRUE]], [[ClosingAccrualLib::SOURCE_MANUAL, 36.0, TRUE]], FALSE], $this->readBack());

	}

	/** Le point passé avec ses pièces et une ligne de 36,00 saisie au nom du client de la vente. */
	private function writeWithEnteredLine(\selling\Sale $eSale): void {

		$eFinancialYear = $this->getYear('2026-12-15');
		$cAccount = \account\AccountLib::deferred($this->getStructureAccounting(), $eFinancialYear);
		$eThirdParty = \thirdParty\ThirdPartyLib::getOrCreateByCustomer(\selling\CustomerLib::getById($eSale['customer']['id']));
		$candidates = $this->getCheck()['candidates'];

		$candidates = array_merge($candidates, ClosingAccrualLib::getManualCandidates($eFinancialYear, $cAccount, TRUE, $candidates, [
			'manual' => [1],
			'family' => [ClosingAccrualLib::FAMILY_CUSTOMER],
			'thirdParty' => [$eThirdParty['id']],
			'document' => ['Travaux de décembre'],
			'accountNumber' => ['701'],
			'amount' => ['30'],
			'vat' => ['6'],
		]));

		ClosingAccrualLib::writeEntry(
			$eFinancialYear,
			ReconciliationLib::getEntryHolder($eFinancialYear, ReconciliationLib::CHECK_ACCRUAL, ReconciliationLib::CHECK_ACCRUAL),
			$candidates,
			ClosingAccrualLib::getEntryLines($candidates, $cAccount, $eFinancialYear),
			'Constatation du décor'
		);

	}

	/** « J'ai vérifié » a été coché avec la ligne du cahier : la vente qui prend sa place, une pièce pour une, fait tomber la coche. */
	public function testTheCheckFallsWhenTheSaleTakesThePlaceOfItsPayment(): void {
		$this->assertCheckFalls(12.0, isInEntry: TRUE);
	}

	public function testTheCheckFallsWhenTheSaleTakesThePlaceOfItsPaymentInFull(): void {
		$this->assertCheckFalls(120.0, isInEntry: TRUE);
	}

	/** La ligne du cahier laissée de côté, une autre vente seule au point : la facture ne change pas le montant écrit. */
	public function testTheCheckFallsWhenThePaymentWasLeftOut(): void {
		$this->assertCheckFalls(12.0, isInEntry: FALSE);
	}

	private function assertCheckFalls(float $amount, bool $isInEntry): void {

		$this->begin();
		$eSale = $this->sellPaidInJanuary([$amount]);

		if($isInEntry === FALSE) {
			$this->sellPaidInJanuary([24.0]);
		}

		$this->write(fn(array $candidate) => $isInEntry or $candidate['amountIncludingVat'] === 24.0);

		CheckLib::verify($this->getYear('2026-12-15'), ReconciliationLib::CHECK_ACCRUAL, ClosingLib::getCheckSignature($this->getCheck()));
		$this->assertEquals(FALSE, $this->isCheckChanged(), 'sans rien changer');

		$this->invoice(new \Collection([$eSale]));
		$this->assertEquals(TRUE, $this->isCheckChanged(), 'la vente facturée');

	}

	/** Une coche faite avant que la signature compte les lignes remplacées reste valable. */
	public function testACheckMadeBeforeIsKept(): void {

		$this->begin();
		$this->sellPaidInJanuary();
		$this->close();

		CheckLib::verify($this->getYear('2026-12-15'), ReconciliationLib::CHECK_ACCRUAL, ['total' => 12, 'lines' => 1]);
		$this->assertEquals(FALSE, $this->isCheckChanged());

	}

	private function isCheckChanged(): bool {

		$check = ClosingLib::withCheck($this->getCheck(), CheckLib::getByFinancialYear($this->getYear('2026-12-15')));
		$this->assertDecorPresent($check['checked'] !== NULL, 'le point est coché');

		return $check['checkedChanged'];

	}

	/** Le point tel que l'écran de clôture le relit : ses pièces, ses lignes saisies, et s'il est à reprendre. */
	private function readBack(): array {

		$check = $this->getCheck();
		$summarize = fn(array $candidates) => array_map(fn(array $candidate) => [$candidate['source'], (float)$candidate['amountIncludingVat'], $candidate['isChecked']], array_values($candidates));

		return [$summarize($check['candidates']), $summarize($check['manualCandidates']), $check['isDiverging']];

	}

	/** Le geste de l'écran : les pièces retenues, avec les lignes saisies que le point a relues. */
	private function write(\Closure $isChecked): void {

		$eFinancialYear = $this->getYear('2026-12-15');
		$check = $this->getCheck();
		$candidates = array_values(array_filter($check['candidates'], $isChecked));

		foreach($candidates as $index => $candidate) {
			$candidates[$index]['isChecked'] = TRUE;
		}

		$candidates = array_merge($candidates, $check['manualCandidates']);

		ClosingAccrualLib::writeEntry(
			$eFinancialYear,
			ReconciliationLib::getEntryHolder($eFinancialYear, ReconciliationLib::CHECK_ACCRUAL, ReconciliationLib::CHECK_ACCRUAL),
			$candidates,
			ClosingAccrualLib::getEntryLines($candidates, \account\AccountLib::deferred($this->getStructureAccounting(), $eFinancialYear), $eFinancialYear),
			'Constatation du décor'
		);

	}

	private function assertAccruedOnce(array $expected, string $vatChargeability = \structure\Configuration::CASH, bool $hasVat = TRUE, bool $isElectronic = FALSE, bool $vatDebitsOption = FALSE, array $amounts = [12.0]): void {

		$before = \structure\Structure::getConnected()->conf()->extracts(['hasVat', 'vatDebitsOption']);

		try {

			$this->begin($vatChargeability);

			// Sans build() : le décor pose l'assujettissement et l'option, sans la date d'effet que le formulaire demanderait
			\structure\Configuration::model()->whereStructure($this->eStructure)->update(['hasVat' => $hasVat, 'vatDebitsOption' => $vatDebitsOption]);
			\structure\ConfigurationLib::forget($this->eStructure);
			\structure\Structure::getConnected()->conf()->merge(['hasVat' => $hasVat, 'vatDebitsOption' => $vatDebitsOption]);

			$eInvoice = $this->invoice(new \Collection([$this->sellPaidInJanuary($amounts, $hasVat ? 20.0 : 0.0)]));

			if($isElectronic) {
				$this->transmit($eInvoice);
			}

			$this->assertEquals($expected, $this->close());
			$this->assertEquals($expected['701'], $this->getProduct('2026-12-15'), 'le produit de 2026');

		} finally {
			\structure\Structure::getConnected()->conf()->merge($before);
		}

	}

	/** Une vente de 120,00 livrée le 5 décembre 2026, dont chaque montant est mis au cahier le 9 janvier 2027. */
	private function sellPaidInJanuary(array $amounts = [12.0], float $vatRate = 20.0): \selling\Sale {

		$this->setClock('2026-12-05 10:00:00');

		$eSale = $this->createSaleWithItems([[120.0, $vatRate, new \product\Product(), '701']], withPayment: FALSE);

		foreach($amounts as $amount) {
			$this->settleInRegister(\selling\SaleLib::getById($eSale['id']), $amount, paidAt: '2027-01-09');
		}

		return \selling\SaleLib::getById($eSale['id']);

	}

	private function sellWithCreditNotePaidInJanuary(float $amount): void {

		$this->setClock('2026-12-05 10:00:00');
		$eSale = $this->createSaleWithItems([[120.0, 20.0, new \product\Product(), '701']], withPayment: FALSE);

		$this->setClock('2026-12-20 10:00:00');
		$this->createCreditNote(\selling\SaleLib::getById($eSale['id']), $amount);

		$this->settleInRegister(\selling\SaleLib::getById($eSale['id']), 12.0, paidAt: '2027-01-09');
		$this->invoice(new \Collection([\selling\SaleLib::getById($eSale['id'])]));

	}

	private function createCreditNote(\selling\Sale $eSale, float $amount): void {

		$eSale['cItem'] = \selling\ItemLib::getBySaleForCreditNote($eSale);
		$eItem = $eSale['cItem']->first();

		$input = ['deliveredAt' => \Clock::date(), 'preparationStatus' => \selling\Sale::DELIVERED];

		foreach([
			'product' => '', 'nature' => $eItem['nature'], 'organic' => \product\Product::NO, 'qualities' => [], 'name' => $eItem['name'],
			'packaging' => '', 'locked' => \selling\Item::PRICE, 'unit' => '', 'unitPrice' => $amount, 'unitPriceDiscount' => '',
			'number' => 1.0, 'price' => '', 'vatRate' => $eItem['vatRate'],
		] as $property => $value) {
			$input[$property][$eItem['id']] = $value;
		}

		$fw = new \FailWatch();
		$eSaleCreditNote = \selling\SaleLib::buildCreditNote($eSale, $input);
		\selling\SaleLib::creditNote($eSaleCreditNote);

		$this->assertDecorPresent($fw->ok(), 'un avoir accepté : '.json_encode(array_column($fw->get(), 1)));

		foreach(\selling\ItemLib::getBySale($eSaleCreditNote) as $eItemCreditNote) {
			$eItemCreditNote['sale'] = $eSaleCreditNote;
			$eItemCreditNote['accountNumber'] = '701';
			\selling\ItemLib::update($eItemCreditNote, ['accountNumber']);
		}

	}

	/** La facture passée par la plateforme, dans la forme que la synchronisation enregistre : la base hors taxe de chaque taux. */
	private function transmit(\selling\Invoice $eInvoice): \invoicing\Invoicing {

		$eInvoicing = $this->createInvoicing(\selling\InvoiceLib::getById($eInvoice['id']));

		// Sans build() : la synchronisation écrit ce que la plateforme rend, aucun formulaire ne le saisit
		\invoicing\Invoicing::model()->whereId($eInvoicing['id'])->update([
			'type' => 380,
			'profile' => \invoicing\Invoicing::FINAL,
			'buyer' => $this->getThirdParty(),
			'periodStartDate' => '2026-12-05',
			'periodEndDate' => '2026-12-05',
			'vatByRate' => array_map(fn(array $vatByRate) => [
				'vatRate' => (float)$vatByRate['vatRate'],
				'amount' => round(\invoicing\UblBuilderLib::getTaxableAmount($eInvoice, $vatByRate), 2),
				'vat' => (float)$vatByRate['vat'],
			], $eInvoice['vatByRate']),
		]);

		return \invoicing\InvoicingLib::getById($eInvoicing['id']);

	}

	private function begin(string $vatChargeability = \structure\Configuration::CASH): void {

		$this->setClock('2026-12-05 10:00:00');
		$this->setAdminOnline();

		// Sans build() : le décor pose le régime de l'exercice, que l'écran n'ouvre pas après une déclaration
		FinancialYear::model()->whereId($this->getYear('2026-12-15')['id'])->update([
			'accountingMode' => FinancialYear::ACCOUNTING,
			'accountingType' => FinancialYear::ACCRUAL,
			'vatSystem' => FinancialYear::SIMPLIFIE_AGRICOLE,
			'vatFrequency' => FinancialYear::MONTHLY,
			'status' => FinancialYear::OPEN,
			'closeDate' => NULL,
		]);

		// Sans build() : le décor pose l'assujettissement, sans la date d'effet que le formulaire demanderait
		\structure\Configuration::model()->whereStructure($this->eStructure)->update(['hasVat' => TRUE]);
		\structure\ConfigurationLib::forget($this->eStructure);
		$this->setVatChargeability($vatChargeability);

		FinancialYearLib::deleteCache($this->eStructure);

		$this->assertDecorPresent(\journal\Operation::model()->whereDate('>=', '2026-12-01')->count() === 0, 'aucune écriture depuis décembre 2026');

		foreach(['411', '4181', '4191', '44571', '44587', '44588', '4196', '471', '512', '624', '701'] as $class) {
			$this->openAccount($class, 'Compte '.$class);
		}

		$this->createNextYear(FinancialYear::ACCRUAL);

	}

	private function invoice(\Collection $cSale): \selling\Invoice {

		$this->setClock('2027-01-10 10:00:00');

		$eInvoiceBase = \selling\InvoiceLib::getNew($this->getStructureFull(), \selling\Invoice::FINAL);
		$eInvoiceBase['status'] = \selling\Invoice::CONFIRMED;

		// Le chemin de l'écran, avec ses contrôles : ce qu'il refuse de facturer n'est pas un cas
		$fw = new \FailWatch();
		$cInvoice = \selling\InvoiceLib::buildCollectionForInvoice($this->getStructureFull(), $eInvoiceBase, [implode(',', $cSale->getIds())]);

		if($this->assertDecorPresent($fw->ok(), 'une facture acceptée : '.json_encode(array_column($fw->get(), 1))) === FALSE) {
			return new \selling\Invoice();
		}

		\selling\InvoiceLib::createCollection($cInvoice);
		\selling\InvoiceLib::associateDocument($cInvoice->first());

		// Sans build() : le PDF que la file génère après l'écran, sans lequel la facture n'a ni caisse ni pourboire
		\selling\Invoice::model()->whereId($cInvoice->first()['id'])->update(['status' => \selling\Invoice::GENERATED]);

		$eInvoice = \selling\InvoiceLib::getById($cInvoice->first()['id']);

		$this->assertDecorPresent($eInvoice->notEmpty() and $eInvoice['date'] === '2027-01-10', 'la facture du 10 janvier 2027');

		return $eInvoice;

	}

	/** Un règlement en espèces, mis au cahier par le geste de l'écran puis validé. */
	private function settleInRegister(\selling\Sale $eSale, float $amount, string $paidAt): void {

		$this->setClock($paidAt.' 10:00:00');
		$this->setAdminOnline();

		$eRegister = \cash\RegisterLib::getById($this->getRegister()['id']);

		$ePayment = $this->createPayment($eSale, $amount, $this->getMethod());

		\cash\SuggestionLib::import($eRegister, \cash\Cash::SELL_SALE, $ePayment['id']);

		\cash\CashLib::validateUntilDate($eRegister, \Clock::date());

		$this->assertDecorPresent(\cash\Cash::model()->wherePayment($ePayment)->whereStatus(\cash\Cash::VALID)->count() > 0, 'le règlement est au cahier');

	}

	private function importMonth(string $from): void {

		$this->setClock('2027-02-05 10:00:00');
		$this->setAdminOnline();

		$eStructure = $this->getStructureAccounting();
		$eStructure['eFinancialYear'] = $this->getYear($from);

		\account\AccountLib::emptyCache($this->eStructure, $eStructure['eFinancialYear']);

		foreach(['invoice', 'invoicing'] as $type) {
			\preaccounting\ImportLib::do($eStructure, $type, $from, new \cash\Register());
		}

		foreach(\cash\Register::model()->getColumn('id') as $registerId) {
			\preaccounting\ImportLib::do($eStructure, 'cash', $from, \cash\RegisterLib::getById($registerId));
		}

	}

	/** Décembre importé, la constatation enregistrée telle qu'elle arrive cochée. Ses comptes, le crédit en positif. */
	private function close(): array {

		$this->importMonth('2026-12-01');

		$eFinancialYear = $this->getYear('2026-12-15');
		$check = $this->getCheck();

		$this->assertEquals($check['entry'] === [], ($check['candidates'] ?? []) === [], 'une vente sans rien à constater n\'est pas proposée');

		if($check['entry'] === [] and $check['isWritten'] === FALSE) {
			return self::NOTHING;
		}

		ClosingAccrualLib::writeEntry(
			$eFinancialYear,
			ReconciliationLib::getEntryHolder($eFinancialYear, ReconciliationLib::CHECK_ACCRUAL, ReconciliationLib::CHECK_ACCRUAL),
			$check['candidates'],
			$check['entry'],
			'Constatation du décor'
		);

		if($check['entry'] === []) {
			return self::NOTHING;
		}

		$hash = ReconciliationLib::getEntryHash(ReconciliationLib::getByCheck($eFinancialYear, ReconciliationLib::CHECK_ACCRUAL));

		return $this->getSums(fn(\journal\OperationModel $m) => $m->whereHash($hash));

	}

	/** Le point des créances et dettes tel que l'écran de clôture le lit. */
	private function getCheck(): array {

		\preaccounting\SaleLib::forgetAll();

		$eFinancialYear = $this->getYear('2026-12-15');
		$eStructure = $this->getStructureAccounting();
		$eStructure['eFinancialYear'] = $eFinancialYear;

		$checks = array_column(ClosingLib::getChecks($eStructure, $eFinancialYear, ClosingLib::getChecksData($eStructure, $eFinancialYear)), NULL, 'key');

		return $checks[ReconciliationLib::CHECK_ACCRUAL];

	}

	private function createNextYear(string $accountingType): void {

		// Sans build() : 2027 reprend le régime de 2026
		FinancialYearLib::create(new FinancialYear([
			'startDate' => '2027-01-01',
			'endDate' => '2027-12-31',
			'status' => FinancialYear::OPEN,
			'accountingType' => $accountingType,
		] + $this->getYear('2026-12-15')->extracts(['accountingMode', 'vatSystem', 'vatFrequency', 'legalCategory', 'taxSystem', 'plan'])));

		FinancialYearLib::deleteCache($this->eStructure);

	}

	private function getYear(string $date): FinancialYear {
		return FinancialYearLib::getFinancialYearForDate($date, FinancialYearLib::getAll());
	}

	private function getProduct(string $date): float {

		$sums = $this->getSums(fn(\journal\OperationModel $m) => $m
			->whereFinancialYear($this->getYear($date))
			->whereDate('>=', '2026-12-01')
			->whereAccountLabel('LIKE', '70%'));

		return round(array_sum($sums), 2);

	}

	/** Le solde de chaque compte, le crédit en positif, les comptes à zéro retirés. */
	private function getSums(\Closure $filter): array {

		$mOperation = \journal\Operation::model()->select(['id', 'accountLabel', 'type', 'amount']);
		$filter($mOperation);

		$sums = [];

		foreach($mOperation->getCollection() as $eOperation) {
			$class = rtrim($eOperation['accountLabel'], '0');
			$sums[$class] = round(($sums[$class] ?? 0.0) + ($eOperation['type'] === \journal\Operation::CREDIT ? 1 : -1) * $eOperation['amount'], 2);
		}

		$sums = array_filter($sums, fn(float $sum) => $sum !== 0.0);
		ksort($sums);

		return $sums;

	}

}
?>
