<?php
namespace preaccounting;

/**
 * La facture d'un abonnement reprend ce que la comptabilité a déjà de lui :
 *
 * - chaque règlement entre en produit et en taxe à sa date, sans facture, et la facture créée ensuite n'ajoute aucune pièce,
 *   ni dans son exercice ni dans le précédent ; un règlement pas encore importé entre une fois, à sa date ;
 * - les avoirs de livraisons annulées reçoivent leur facture d'avoir après elle, et leur remboursement garde sa marque
 *   d'import ;
 * - à l'engagement, la vente importée donne sa pièce à la facture. Facturée l'exercice suivant avant tout import, elle quitte
 *   le mois de la souscription, et la clôture constate ses livraisons faites.
 *
 * La souscription porte 240 - 240 / 1,055 = 12,51 € de TVA et 227,49 € hors taxes, une échéance le tiers.
 *
 * Ne sont pas joués : une facture d'acompte reprise par la facture (`\vat\DepositTakeoverDeclarationTest`), les dates des
 * livraisons que le document imprime (`\pass\InvoiceOrdinaryTest`), et la TVA sur les débits.
 *
 * Lancement : dev/test package=preaccounting file=PassInvoice
 */
class PassInvoiceTest extends PassNotInvoicedFixtureTest {

	/**
	 * Trois échéances, la facture créée entre la deuxième et la troisième : 80,00 € et 4,17 € de TVA à chaque règlement, au
	 * mois où il est reçu. La facture porte les deux premiers à leurs dates et ne laisse que le troisième à régler.
	 */
	public function testThreePayments(): void {

		if($this->prepare(['2026-11', '2027-01', '2027-02', '2027-03']) === FALSE) {
			return;
		}

		$eSale = $this->subscribe(1, '2026-11-15', dueAt: ['2026-11-15', '2027-01-15', '2027-03-15']);

		$this->assertFalse($this->reload($eSale)['secured'], 'décor : la vente n\'est pas sécurisée avant son premier règlement');

		$ePaymentFirst = $this->receive($eSale, self::INSTALLMENT, '2026-11-15');

		$this->assertEquals([TRUE, FALSE], [
			$this->reload($eSale)['secured'],
			\selling\Invoice::model()->whereDepositSale($eSale)->exists(),
		], 'le premier règlement sécurise la vente, sans facture d\'acompte');

		$this->import('sale', '2026-11');
		$this->assertBalances(self::RECEIVED, 'première échéance');

		$ePaymentSecond = $this->receive($eSale, self::INSTALLMENT, '2027-01-15');
		$this->assertProposed('2027-01', [$eSale], [80.0], [], 'la vente est de novembre, son règlement de janvier');
		$this->import('sale', '2027-01');

		$balances = ['70' => -151.66, '44571' => -8.34, '512' => 160.00];
		$this->assertBalances($balances, 'deux échéances');

		$operationLast = $this->getOperationLast();
		$eInvoice = $this->invoice($eSale, '2027-02-01');

		$this->assertEquals([
			'date' => '2027-02-01',
			'dueDate' => '2027-03-15',
			'priceIncludingVat' => 240.0,
			'vat' => 12.51,
			'paymentStatus' => \selling\Invoice::PARTIAL_PAID,
			'paymentAmount' => 160.0,
		], $eInvoice->extracts(['date', 'dueDate', 'priceIncludingVat', 'vat', 'paymentStatus', 'paymentAmount']), 'la facture du jour, 80,00 € à régler à la dernière échéance');

		$this->assertEquals([
			[$ePaymentFirst['id'], '2026-11-15', 80.0],
			[$ePaymentSecond['id'], '2027-01-15', 80.0],
		], \payment\Payment::model()
			->select(['id', 'paidAt', 'amountIncludingVat'])
			->whereInvoice($eInvoice)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\payment\Payment $ePayment) => [$ePayment['id'], $ePayment['paidAt'], $ePayment['amountIncludingVat']]), 'elle porte les deux règlements reçus, à leurs dates');

		$this->assertNotImported($eSale, ['2026-11', '2027-01', '2027-02'], $operationLast, 'la facture n\'ajoute aucune pièce');
		$this->assertBalances(self::RECEIVED, 'l\'exercice 2026 est intact', to: '2026-12-31');

		$this->receive($eInvoice, self::INSTALLMENT, '2027-03-15');
		$this->assertProposed('2027-03', [$eSale], [80.0], [], 'la troisième échéance, sur la facture');
		$this->import('invoice', '2027-03');

		$this->assertBalances(['70' => -227.49, '44571' => -12.51, '512' => 240.00], 'l\'abonnement entier');
		$this->assertDeclared(['2026-11' => [75.83, 4.17], '2027-01' => [75.83, 4.17], '2027-03' => [75.83, 4.17]], 'trois échéances');

	}

	/** Un règlement de 2026 que rien n'a importé quand la facture se crée en 2027 : il entre une fois, à sa date, par elle. */
	public function testCreatedBeforeImport(): void {

		if($this->prepare(['2026-11', '2027-02']) === FALSE) {
			return;
		}

		$eSale = $this->subscribe(1, '2026-11-15');
		$this->receive($eSale, self::INSTALLMENT, '2026-11-15');

		$this->invoice($eSale, '2027-02-01');

		$this->assertProposed('2026-11', [$eSale], [80.0], [], 'le règlement reste à importer à son mois');
		$this->import('sale', '2026-11');
		$this->import('invoice', '2026-11');

		$this->assertBalances(self::RECEIVED, 'en 2026', to: '2026-12-31');
		$this->assertNotImported($eSale, ['2026-11', '2027-02'], $this->getOperationLast(), 'il n\'entre qu\'une fois');
		$this->assertDeclared(['2026-11' => [75.83, 4.17]], 'facture créée avant l\'import');

	}

	/**
	 * Tout réglé, une livraison annulée et 10,00 € rendus, le tout importé, puis facturés : la facture de 240,00 €
	 * et la facture d'avoir de 10,00 € reprennent ces règlements sans les réécrire, et rien n'est à rendre, avant ni après.
	 */
	public function testAfterDeliveryCanceled(): void {

		if($this->prepare(['2027-01', '2027-02']) === FALSE) {
			return;
		}

		$eSale = $this->subscribe(1, '2027-01-05');
		$this->receive($eSale, self::PRICE, '2027-01-05');
		$this->import('sale', '2027-01');

		$this->setClock('2027-02-10 10:00:00');

		$eDelivery = \pass\DeliveryLib::getByPass($eSale['pass'])
			->find(fn(\pass\Delivery $eDelivery) => $eDelivery['status'] === \pass\Delivery::PLANNED)
			->last();

		$this->play(fn() => \pass\DeliveryLib::cancel($eDelivery), 'une livraison s\'annule');

		$this->refund($eSale, '2027-02-12');

		$eSaleCredit = $this->getCreditNote($eSale);
		$this->reconcile($eSaleCredit);
		$this->import('sale', '2027-02');

		// 12,51 - 0,52 € de taxe et 227,49 - 9,48 € hors taxes
		$balances = ['70' => -218.01, '44571' => -11.99, '512' => 230.00];
		$this->assertBalances($balances, 'réglé, puis 10,00 € rendus');

		$before = $this->readPayments($eSale, $eSaleCredit);

		$this->assertEquals([[240.0, TRUE], [-10.0, TRUE]], array_map(fn(array $payment) => [$payment[1], $payment[4] !== NULL], $before), 'décor : les deux règlements sont importés');
		$this->assertEquals([230.0, 230.0], $this->readDue($eSale), 'dû et réglé, avant la facture');

		$operationLast = $this->getOperationLast();
		$eInvoice = $this->invoice($eSale, '2027-02-20');
		$eInvoiceCredit = $this->reload($eSaleCredit)['invoice'];

		if($this->assertTrue($eInvoiceCredit->notEmpty(), 'l\'avoir reçoit sa facture d\'avoir') === FALSE) {
			return;
		}

		\pass\PassFixtureTest::setGenerated(\selling\InvoiceLib::getById($eInvoiceCredit['id']));

		$this->assertEquals([
			[240.0, 227.49, 12.51],
			[-10.0, -9.48, -0.52],
		], array_map(
			fn(\selling\Invoice $e) => array_values($e->extracts(['priceIncludingVat', 'priceExcludingVat', 'vat'])),
			[$eInvoice, \selling\InvoiceLib::getById($eInvoiceCredit['id'])]
		), 'la facture au prix de l\'abonnement et la facture d\'avoir');

		$this->assertEquals($before, $this->readPayments($eSale, $eSaleCredit), 'les mêmes règlements, à leur date, avec leur mouvement et leur marque d\'import');
		$this->assertEquals([230.0, 230.0], $this->readDue($eSale), 'dû et réglé, après la facture');

		$this->assertNotImported($eSale, ['2027-01', '2027-02'], $operationLast, 'les deux factures n\'ajoutent aucune pièce');
		$this->assertBalances($balances, 'après les factures');
		$this->assertDeclared(['2027-01' => [227.49, 12.51], '2027-02' => [-9.48, -0.52]], 'une livraison annulée');

	}

	/**
	 * À l'engagement, la vente et son règlement importés, puis la facture créée l'année suivante : elle prend l'empreinte de la
	 * vente et n'écrit rien. La clôture de 2026 reporte les 21 livraisons qui restent, comme sans facture.
	 */
	public function testAccrualAfterImport(): void {

		if($this->prepare(['2026-10', '2027-01'], accountingType: \financialYear\FinancialYear::ACCRUAL) === FALSE) {
			return;
		}

		$eSale = $this->subscribe(3, '2026-10-05');
		$this->receive($eSale, self::INSTALLMENT, '2026-10-05');
		$this->import('sale', '2026-10');

		// La TVA attend au 44588 les encaissements, qui la font passer au 44571 : 12,51 - 4,17 € y restent
		$balances = ['411' => 160.00, '70' => -227.49, '44588' => -8.34, '44571' => -4.17, '512' => 80.00];
		$this->assertBalances($balances, 'la vente et son règlement');

		$operationLast = $this->getOperationLast();
		$eInvoice = $this->invoice($eSale, '2027-01-15');

		$this->assertEquals($this->reload($eSale)['accountingHash'], $eInvoice['accountingHash'], 'la facture prend l\'empreinte de la vente');
		$this->assertNotImported($eSale, ['2026-10', '2027-01'], $operationLast, 'la facture n\'ajoute aucune pièce');
		$this->assertBalances($balances, 'l\'exercice 2026 est intact', to: '2026-12-31');

		$this->assertEquals([[], [199.05]], $this->readClosing($eSale), 'la clôture reporte les 21 livraisons qui restent, 227,49 - 28,44 €');

	}

	/**
	 * À l'engagement, la facture créée l'année suivante avant tout import : la vente n'est plus à importer en octobre, et la
	 * clôture de 2026 constate ses trois livraisons faites, 30,00 € dont 1,56 € de TVA. Ses pièces importées ensuite font les
	 * mêmes soldes qu'une vente importée avant sa facture.
	 */
	public function testAccrualBeforeImport(): void {

		if($this->prepare(['2026-10', '2027-01'], accountingType: \financialYear\FinancialYear::ACCRUAL) === FALSE) {
			return;
		}

		$eSale = $this->subscribe(3, '2026-10-05');
		$this->receive($eSale, self::INSTALLMENT, '2026-10-05');

		$this->invoice($eSale, '2027-01-15');

		$this->import('sale', '2026-10');
		$this->assertBalances([], 'la vente facturée a quitté l\'import d\'octobre');
		$this->assertEquals([[[\financialYear\ClosingAccrualLib::SOURCE_PASS, 28.44, 1.56]], []], $this->readClosing($eSale), 'la clôture constate les trois livraisons faites, et ne reporte rien');

		$this->import('invoice', '2027-01');
		$this->import('invoice', '2026-10');

		$this->assertBalances(['411' => 160.00, '70' => -227.49, '44588' => -8.34, '44571' => -4.17, '512' => 80.00], 'la facture et le règlement');

	}

	/** Plus rien à importer de l'abonnement les mois donnés, et un import relancé n'écrit rien après `$operationLast`. */
	private function assertNotImported(\selling\Sale $eSale, array $months, int $operationLast, string $label): void {

		foreach($months as $month) {

			$this->assertProposed($month, [$eSale], [], [], $label);

			foreach(['sale', 'invoice'] as $type) {
				$this->import($type, $month);
			}

		}

		$this->assertEquals($operationLast, $this->getOperationLast(), $label.', import relancé');

	}

	/** Les règlements de la souscription et de ses avoirs : identifiant, montant, date, mouvement de banque et marque d'import. */
	private function readPayments(\selling\Sale ...$sales): array {

		return \payment\Payment::model()
			->select(['id', 'amountIncludingVat', 'paidAt', 'cashflow', 'accountingHash'])
			->whereSale('IN', array_map(fn(\selling\Sale $eSale) => $eSale['id'], $sales))
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\payment\Payment $ePayment) => [$ePayment['id'], $ePayment['amountIncludingVat'], $ePayment['paidAt'], $ePayment['cashflow']['id'] ?? NULL, $ePayment['accountingHash']]);

	}

	/** Ce que l'abonnement doit, net de ses avoirs, et ce qu'il a réglé, net de ce qui lui a été rendu. */
	private function readDue(\selling\Sale $eSale): array {

		$ePass = \pass\PassLib::getById($eSale['pass']['id']);
		$eSale = $this->reload($eSale);

		return [\pass\PaymentLib::getDue($ePass, $eSale), \pass\PaymentLib::getPaid($eSale, \pass\PaymentLib::getCreditNotes($eSale))];

	}

	/**
	 * Ce que la clôture de 2026 propose de la souscription : ses créances, source, hors taxe et taxe, puis ses reports hors
	 * taxe.
	 */
	private function readClosing(\selling\Sale $eSale): array {

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$eStructure = $this->getStructureAccounting();
		$eStructure['eFinancialYear'] = \financialYear\FinancialYearLib::getFinancialYearForDate('2026-12-31', $eStructure['cFinancialYear']);

		$cAccount = \account\AccountLib::deferred($eStructure, $eStructure['eFinancialYear']);

		$accruals = array_filter(
			\financialYear\ClosingAccrualLib::getCandidates($eStructure, $eStructure['eFinancialYear'], $cAccount),
			fn(array $candidate) => $candidate['id'] === $eSale['id'] and in_array($candidate['source'], [
				\financialYear\ClosingAccrualLib::SOURCE_PASS,
				\financialYear\ClosingAccrualLib::SOURCE_PASS_DEPOSIT,
				\financialYear\ClosingAccrualLib::SOURCE_SALE,
			], TRUE)
		);

		$deferrals = array_filter(
			\financialYear\ClosingDeferralLib::getCandidates($eStructure, $eStructure['eFinancialYear'], $cAccount),
			fn(array $candidate) => $candidate['source'] === \financialYear\ClosingDeferralLib::SOURCE_PASS and $candidate['id'] === $eSale['id']
		);

		return [
			array_map(fn(array $candidate) => [$candidate['source'], $candidate['amountExcludingVat'], $candidate['vat']], array_values($accruals)),
			array_column($deferrals, 'amountExcludingVat'),
		];

	}

}
?>
