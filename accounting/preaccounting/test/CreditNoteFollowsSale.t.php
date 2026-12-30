<?php
namespace preaccounting;

/**
 * Un avoir sans facture, à l'engagement, suit la vente qu'il corrige (`SaleLib::getCreditNoteSql()`,
 * `SaleLib::getCreditNoteDates()`) : il entre quand elle est en comptabilité ou peut y entrer, à la plus tardive des
 * deux dates, et la clôture les constate ensemble. Sans elle, il attend. L'argent rendu avant elle le fait entrer à sa
 * livraison, et la vente ignorée ne le retient pas.
 *
 * La vente vaut 120,00 à 20 %, l'avoir autant sauf mention, la TVA est à l'encaissement et attend au 44588. Débit moins
 * crédit, la vente seule est 411 +120,00, 70 -100,00, 445 -20,00, et l'avoir seul l'inverse.
 *
 * Ne sont pas joués : l'abonnement (`PassCreditNoteAccrual`), l'avoir facturé, qui a sa date, et l'écriture de la clôture,
 * dont seules les pièces proposées sont lues.
 *
 * Lancement : dev/test package=preaccounting file=CreditNoteFollowsSale
 */
class CreditNoteFollowsSaleTest extends SaleAccountedFixtureTest {

	private const array SALE = ['411' => 120.00, '70' => -100.00, '445' => -20.00];
	private const array CREDIT_NOTE = ['411' => -120.00, '70' => 100.00, '445' => 20.00];
	private const array NOTHING = ['411' => 0.00, '70' => 0.00, '445' => 0.00];

	private int $operationLast = 0;

	public function setUp(): void {

		parent::setUp();

		$this->operationLast = \journal\Operation::model()
			->select(['last' => new \Sql('MAX(id)', 'int')])
			->get()['last'] ?? 0;

	}

	/**
	 * Livrés le même mois, ils entrent du même import.
	 * Bug nommé : la vente n'est pas encore au journal quand l'import lit l'avoir, qui attendrait le mois suivant.
	 */
	public function testSameMonth(): void {

		$eSale = $this->createSaleDelivered();
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-11-29');

		$this->importMonth('2026-11');

		$this->assertImported($eSale, '2026-11-28', self::SALE, 'la vente');
		$this->assertImported($eSaleCreditNote, '2026-11-29', self::CREDIT_NOTE, 'l\'avoir du même mois');
		$this->assertBalances(self::NOTHING, 'le même mois');

	}

	/** Livré le mois ou l'exercice d'après la vente, l'avoir garde sa date. */
	public function testLaterMonth(): void {

		foreach(['2026-10-15' => '2026-11-10', '2026-12-15' => '2027-01-10'] as $dateSale => $dateCreditNote) {

			$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => $dateSale]);
			$eSaleCreditNote = $this->createCreditNoteAt($eSale, $dateCreditNote);

			$this->importMonth(substr($dateSale, 0, 7));
			$this->assertImported($eSale, $dateSale, self::SALE, 'la vente du '.$dateSale);
			$this->assertWaiting($eSaleCreditNote, 'l\'avoir n\'entre pas avec le mois de la vente');

			$this->importMonth(substr($dateCreditNote, 0, 7));
			$this->assertImported($eSaleCreditNote, $dateCreditNote, self::CREDIT_NOTE, 'l\'avoir du '.$dateCreditNote);

		}

		$this->assertBalances(self::NOTHING, 'les deux ventes et leurs avoirs');

	}

	/**
	 * La vente annulée sans être entrée ne laisse rien à reprendre.
	 * Bug nommé : l'avoir entre seul et retire 100,00 de produit et 20,00 de taxe que rien n'a mis au journal.
	 */
	public function testSaleThatCannotEnter(): void {

		foreach([
			'annulée' => fn(\selling\Sale $eSale) => $this->setStatus($eSale, \selling\Sale::CANCELED),
			'jamais payée' => fn(\selling\Sale $eSale) => $this->updateSale($eSale, ['paymentStatus' => \selling\Sale::NEVER_PAID]),
			'à un professionnel, sans facture' => fn(\selling\Sale $eSale) => $this->updateSale($eSale, ['type' => \selling\Sale::PRO]),
		] as $label => $change) {

			$eSale = $this->createSaleDelivered();
			$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-11-29');

			$this->assertEquals([$eSale['id'], $eSaleCreditNote['id']], $this->getProposed('2026-11', [$eSale, $eSaleCreditNote]), 'témoin, vente '.$label.' : les deux sont proposés avant');

			$change($eSale);

			$this->assertEquals([], $this->getProposed('2026-11', [$eSale, $eSaleCreditNote]), 'vente '.$label.' : ni elle ni son avoir ne sont proposés');

			$this->importMonth('2026-11');
			$this->assertWaiting($eSaleCreditNote, 'vente '.$label);

		}

		$this->assertBalances(self::NOTHING, 'aucune vente entrée, aucun avoir');

	}

	/**
	 * La vente ignorée, ou celle d'un client ignoré, est souvent saisie par la structure elle-même : l'avoir retire ce produit.
	 * Bug nommé : l'avoir attend une vente que rien n'importera, et le produit saisi reste.
	 */
	public function testSaleIgnored(): void {

		$eSale = $this->createSaleDelivered();
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-11-29');

		// L'avoir seul change de client, pour que le filtre du sien ne réponde pas à la place de celui de la vente
		$this->updateSale($eSaleCreditNote, ['customer' => $this->createCustomerWithThirdParty()]);

		$this->assertEquals([$eSale['id'], $eSaleCreditNote['id']], $this->getProposed('2026-11', [$eSale, $eSaleCreditNote]), 'témoin : les deux sont proposés');

		\selling\Customer::model()->update($eSale['customer'], ['accountingIgnoredAt' => \Clock::datetime()]);

		$this->assertEquals([$eSaleCreditNote['id']], $this->getProposed('2026-11', [$eSale, $eSaleCreditNote]), 'client de la vente ignoré : l\'avoir seul');
		\selling\Customer::model()->update($eSale['customer'], ['accountingIgnoredAt' => NULL]);

		$eSale = $this->createSaleDelivered();
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-11-29');
		$this->updateSale($eSale, ['accountingIgnoredAt' => \Clock::datetime()]);
		$this->assertEquals([$eSaleCreditNote['id']], $this->getProposed('2026-11', [$eSale, $eSaleCreditNote]), 'vente ignorée : l\'avoir seul');

		$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::CANCELED]);
		$this->assertEquals([$eSaleCreditNote['id']], $this->getProposed('2026-11', [$eSale, $eSaleCreditNote]), 'ignorée puis annulée : l\'avoir seul');

		[$eSale, $eSaleCreditNote] = $this->createInvoicedAfter('2026-11-10', '2026-12-05');
		$this->assertEquals([], $this->getProposed('2026-11', [$eSaleCreditNote]), 'témoin : facturée en décembre, l\'avoir l\'attend');
		$this->updateSale($eSale, ['accountingIgnoredAt' => \Clock::datetime()]);
		$this->assertEquals([$eSaleCreditNote['id']], $this->getProposed('2026-11', [$eSaleCreditNote]), 'facturée en décembre et ignorée : l\'avoir à sa livraison');

	}

	/**
	 * La vente annulée après son import est au journal.
	 * Bug nommé : jugé sur l'état de la vente, l'avoir n'entre jamais et le client garde 120,00.
	 */
	public function testCanceledAfterImport(): void {

		$eSale = $this->createSaleImported();
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-05');

		// Sans Lib : l'état seul est le sujet, et le geste refuserait une vente en comptabilité
		$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::CANCELED]);

		$this->importMonth('2026-12');

		$this->assertImported($eSaleCreditNote, '2026-12-05', self::CREDIT_NOTE, 'la vente est au journal');
		$this->assertBalances(self::NOTHING, 'annulée après son import');

	}

	/** Remise à « Livré », la vente entre et son avoir avec elle. */
	public function testDeliveredAgain(): void {

		$eSale = $this->createSaleDelivered();
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-11-29');

		$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::CANCELED]);
		$this->importMonth('2026-11');
		$this->assertWaiting($eSaleCreditNote, 'vente annulée');

		$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::DELIVERED]);
		$this->importMonth('2026-11');

		$this->assertImported($eSale, '2026-11-28', self::SALE, 'vente remise à « Livré »');
		$this->assertImported($eSaleCreditNote, '2026-11-29', self::CREDIT_NOTE, 'l\'avoir entre avec elle');
		$this->assertBalances(self::NOTHING, 'remise à « Livré »');

	}

	/**
	 * L'avoir entré avant cette règle, pendant que sa vente n'était plus livrée, puis la vente remise à « Livré » : son
	 * import solde les deux, et l'avoir garde son écriture.
	 * Bug nommé : jugé sur sa vente, l'avoir déjà au journal sort du compte du mois, ou y entre une seconde fois.
	 */
	public function testCreditNoteImportedBefore(): void {

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-10-15']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-11-10');

		// L'avoir seul au journal, comme l'ancien import l'y a mis : son mois s'importe, celui de la vente non
		$this->importMonth('2026-11');
		$this->assertImported($eSaleCreditNote, '2026-11-10', self::CREDIT_NOTE, 'décor : l\'avoir seul');
		$hash = $this->readSale($eSaleCreditNote)['accountingHash'];

		$count = fn(): int => (int)SaleLib::countForAccrualImport($this->getStructureAccounting(), ['2026-11'], imported: TRUE)->sum('count');
		$countBefore = $count();

		$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::CANCELED]);
		$this->assertEquals($countBefore, $count(), 'vente annulée : l\'avoir reste compté comme importé');
		$this->assertEquals([], $this->getProposed('2026-10', [$eSale]), 'témoin : la vente annulée n\'est pas proposée');

		$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::DELIVERED]);
		$this->assertEquals([$eSale['id']], $this->getProposed('2026-10', [$eSale]), 'remise à « Livré » : elle est proposée');

		$this->importMonth('2026-10');
		$this->importMonth('2026-11');

		$this->assertImported($eSale, '2026-10-15', self::SALE, 'la vente entre à sa date');
		$this->assertEquals($hash, $this->readSale($eSaleCreditNote)['accountingHash'], 'l\'avoir garde son écriture');
		$this->assertBalances(self::NOTHING, 'l\'avoir d\'avant et sa vente');

	}

	/**
	 * La vente facturée un mois après son avoir : il entre à la date de la facture, et rien avant.
	 * Bug nommé : à sa livraison, l'avoir retire d'un mois un produit que la vente n'y a pas.
	 */
	public function testInvoicedAfterCreditNote(): void {

		[$eSale, $eSaleCreditNote] = $this->createInvoicedAfter('2026-11-10', '2026-12-05');

		$this->assertEquals([], $this->getProposed('2026-11', [$eSaleCreditNote]), 'l\'avoir n\'est pas proposé à sa livraison');
		$this->importMonth('2026-11');
		$this->assertWaiting($eSaleCreditNote, 'le mois de sa livraison');

		$this->importMonth('2026-12', 'invoice');
		$this->importMonth('2026-12');

		$this->assertImported($eSaleCreditNote, '2026-12-05', self::CREDIT_NOTE, 'l\'avoir entre à la date de la facture');
		$this->assertBalances(self::NOTHING, 'novembre', '2026-11-01', '2026-11-30');
		$this->assertBalances(self::NOTHING, 'décembre', '2026-12-01', '2026-12-31');
		$this->assertDiffer(NULL, $this->readSale($eSale)['invoice']['accountingHash'], 'témoin : la facture est au journal');

	}

	/**
	 * Le remboursement versé attend l'avoir, et l'écran mène au mois où l'avoir entre.
	 * Bug nommé : le lien ouvre le mois de la livraison, qui ne propose plus l'avoir.
	 */
	public function testRefundWaits(): void {

		[, $eSaleCreditNote] = $this->createInvoicedAfter('2026-11-10', '2026-12-05');

		$this->setClock('2026-12-10 10:00:00');
		$ePayment = $this->createSettlementReconciled($eSaleCreditNote, -120.00, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -120.00, 'Virement du décor'));

		$this->setClock('2027-01-01 10:00:00');
		$this->forgetDates();

		$cPayment = ResumeLib::getPayments($this->getStructureAccounting(), 'sale', '2026-12-01', '2026-12-31', \invoicing\Invoicing::OUT)->find(fn(\payment\Payment $e) => $e->is($ePayment));
		$this->assertEquals(1, $cPayment->count(), 'le remboursement est à l\'écran de décembre');

		ImportLib::applyIgnoredReasons($cPayment);
		$ePaymentScreen = $cPayment->first();
		$this->assertEquals([ImportLib::IGNORED_DOCUMENT_NOT_IMPORTED, '2026-12-05'], [$ePaymentScreen['ignoredReason'], $ePaymentScreen['documentDate']], 'il attend l\'avoir, à la date de la facture');
		$this->assertEquals('2026-12-05', ImportLib::getSectionsBlocked(new \Collection(), $cPayment)['waiting']['date'], 'l\'écran mène au mois de l\'avoir');

		$this->importMonth('2026-12', 'invoice');
		$this->importMonth('2026-12');

		$this->assertImported($eSaleCreditNote, '2026-12-05', self::CREDIT_NOTE, 'l\'avoir');
		$this->assertDiffer(NULL, \payment\PaymentLib::getById($ePayment['id'])['accountingHash'], 'le remboursement entre avec lui');
		$this->assertBalances(['411' => 120.00, '70' => 0.00, '445' => 0.00], 'reste la vente, que personne n\'a réglée');

	}

	/**
	 * L'argent rendu fait entrer l'avoir d'une vente annulée, à sa livraison et avant lui. Remise à « Livré », la vente entre
	 * et tout s'annule. Bug nommé : le remboursement attend sans fin un avoir qu'aucun mois ne propose, ou la vente remise à
	 * « Livré » reste sans son avoir.
	 */
	public function testRefundOfSaleCanceled(): void {

		foreach(['en entier' => 120.00, 'en partie' => 48.00] as $label => $amount) {

			$this->operationLast = \journal\Operation::model()->select(['last' => new \Sql('MAX(id)', 'int')])->get()['last'] ?? 0;

			$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
			$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-15');
			$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::CANCELED]);

			$this->assertEquals([], $this->getProposed('2026-12', [$eSaleCreditNote]), $label.', témoin : rien de rendu, l\'avoir attend');

			$this->setClock('2026-12-20 10:00:00');
			$ePayment = $this->createSettlementReconciled($eSaleCreditNote, -$amount, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -$amount, 'Virement du décor'));
			$this->importMonth('2026-12');

			$this->assertImported($eSaleCreditNote, '2026-12-15', self::CREDIT_NOTE, $label.', l\'avoir');
			$this->assertDiffer(NULL, \payment\PaymentLib::getById($ePayment['id'])['accountingHash'], $label.', le remboursement est entré');

			$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::DELIVERED]);
			$this->importMonth('2026-12');

			$this->assertImported($eSale, '2026-12-10', self::SALE, $label.', la vente remise à « Livré »');
			$this->assertBalances(['411' => $amount, '70' => 0.00, '445' => 0.00], $label.', reste l\'argent rendu');

		}

	}

	/**
	 * Rendu en décembre, l'engagement en 2026 et la trésorerie en 2027.
	 * Bug nommé : jugé sur la tenue du jour et non du mois importé, le remboursement de décembre reste bloqué.
	 */
	public function testRefundBeforeCashAccounting(): void {

		$this->setClock('2027-01-05 10:00:00');
		$this->setAccountingType(\financialYear\FinancialYear::CASH);

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-15');
		$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::CANCELED]);

		$this->setClock('2026-12-20 10:00:00');
		$ePayment = $this->createSettlementReconciled($eSaleCreditNote, -120.00, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -120.00, 'Virement du décor'));
		$this->importMonth('2026-12');

		$this->assertImported($eSaleCreditNote, '2026-12-15', self::CREDIT_NOTE, 'l\'avoir');
		$this->assertDiffer(NULL, \payment\PaymentLib::getById($ePayment['id'])['accountingHash'], 'le remboursement est entré');

	}

	/**
	 * Rendu un mois d'avant la facture, l'argent fait entrer l'avoir à sa livraison. Rendu le mois de la facture, il l'attend.
	 * Bug nommé : le remboursement de novembre attend l'import de décembre, dans un exercice qui peut être clos.
	 */
	public function testRefundBeforeTheInvoice(): void {

		foreach([
			['2026-11-20', '2026-11', \selling\Sale::DELIVERED],
			['2026-12-02', '2026-12', \selling\Sale::DELIVERED],
			// Annulée, la vente n'entrera pas : l'argent rendu ne l'attend à aucune date
			['2026-12-02', '2026-11', \selling\Sale::CANCELED],
		] as [$date, $month, $preparationStatus]) {

			[$eSale, $eSaleCreditNote] = $this->createInvoicedAfter('2026-11-10', '2026-12-05');
			$this->updateSale($eSale, ['preparationStatus' => $preparationStatus]);
			$this->setClock($date.' 10:00:00');
			$this->createSettlementReconciled($eSaleCreditNote, -120.00, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -120.00, 'Virement du décor'));

			foreach(['2026-11', '2026-12'] as $monthProposed) {
				$this->assertEquals($month === $monthProposed ? [$eSaleCreditNote['id']] : [], $this->getProposed($monthProposed, [$eSaleCreditNote]), 'vente '.$preparationStatus.', rendu le '.$date.', '.$monthProposed);
			}

		}

	}

	/**
	 * Rendu en janvier, décembre importé après lui : l'avoir est entré à sa livraison et la garde, dans les deux tenues de 2027.
	 * Bug nommé : son écriture passée, l'avoir reprend la date de sa vente, et le remboursement retire le produit une
	 * seconde fois.
	 */
	public function testRefundOfSaleCanceledKeepsItsDate(): void {

		foreach([\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::CASH] as $accountingType) {

			$this->operationLast = \journal\Operation::model()->select(['last' => new \Sql('MAX(id)', 'int')])->get()['last'] ?? 0;

			$this->setClock('2027-01-05 10:00:00');
			$this->setAccountingType($accountingType);

			$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2027-01-10']);
			$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20');
			$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::CANCELED]);

			$this->setClock('2027-01-20 10:00:00');
			$ePayment = $this->createSettlementReconciled($eSaleCreditNote, -120.00, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -120.00, 'Virement du décor'));

			$this->importMonth('2027-01');
			$this->assertEquals(NULL, \payment\PaymentLib::getById($ePayment['id'])['accountingHash'], $accountingType.', le remboursement attend l\'avoir');

			$this->importMonth('2026-12');
			$this->assertImported($eSaleCreditNote, '2026-12-20', self::CREDIT_NOTE, $accountingType.', l\'avoir');
			$this->forgetDates();
			$this->assertEquals('2026-12-20', FecLib::getDocumentDate($this->readSale($eSaleCreditNote)), $accountingType.', la date de son écriture');

			$this->importMonth('2027-01');
			$this->assertDiffer(NULL, \payment\PaymentLib::getById($ePayment['id'])['accountingHash'], $accountingType.', le remboursement est entré');
			$this->assertBalances(['411' => 0.00, '70' => 100.00, '445' => 20.00], $accountingType.', le produit retiré une seule fois');

		}

	}

	/** Entré à la date de la facture, l'avoir la garde quand un remboursement plus ancien est saisi ensuite. */
	public function testRefundEnteredAfterTheImport(): void {

		[, $eSaleCreditNote] = $this->createInvoicedAfter('2026-11-10', '2026-12-05');

		$this->importMonth('2026-12', 'invoice');
		$this->importMonth('2026-12');
		$this->assertImported($eSaleCreditNote, '2026-12-05', self::CREDIT_NOTE, 'l\'avoir');

		$this->setClock('2026-11-20 10:00:00');
		$this->createSettlementReconciled($eSaleCreditNote, -120.00, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -120.00, 'Virement du décor'));
		$this->forgetDates();

		$this->assertEquals('2026-12-05', FecLib::getDocumentDate($this->readSale($eSaleCreditNote)), 'la date de son écriture');

	}

	/**
	 * La vente en comptabilité avant sa facture, par son écriture ou par un règlement en trésorerie : l'avoir garde sa date.
	 * Bug nommé : la facture de janvier emmène l'avoir en 2027, et 2026 garde 100,00 de produit rendus.
	 */
	public function testImportedThenInvoiced(): void {

		$eSale = $this->createSaleDelivered();
		$this->importMonth('2026-11');
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20');
		$this->setClock('2027-01-10 10:00:00');
		$this->createInvoice($eSale);

		$this->importMonth('2026-12');
		$this->assertImported($eSaleCreditNote, '2026-12-20', self::CREDIT_NOTE, 'la vente a son écriture');
		$this->assertBalances(self::NOTHING, '2026', to: '2026-12-31');

		$this->setClock('2026-12-02 10:00:00');
		$this->setAccountingType(\financialYear\FinancialYear::CASH);

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$this->setClock('2026-12-12 10:00:00');
		$this->createSettlementImported($eSale, 120.00);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20');
		$this->setClock('2027-01-10 10:00:00');
		$this->createInvoice($eSale);

		$this->assertEquals([$eSaleCreditNote['id'] => -120.00], $this->getCandidates($this->getFinancialYear2026(), [$eSale, $eSaleCreditNote]), 'payée en trésorerie : la clôture constate l\'avoir');

		$this->setClock('2026-12-12 10:00:00');
		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2027-01-10']);
		$this->createSettlementImported($eSale, 120.00);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20');
		$this->assertEquals([$eSaleCreditNote['id'] => -120.00], $this->getCandidates($this->getFinancialYear2026(), [$eSale, $eSaleCreditNote]), 'payée en trésorerie et livrée en janvier, sans facture : la clôture constate l\'avoir');

	}

	/**
	 * Entré avec sa vente livrée un mois suivant, ou importé après elle, l'avoir a la même date.
	 * Bug nommé : une fois la vente au journal, l'avoir décoché revient à sa livraison, avant elle.
	 */
	public function testSaleImportedBeforeItsCreditNote(): void {

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$this->importMonth('2026-12');
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-11-20');

		$this->assertEquals([], $this->getProposed('2026-11', [$eSaleCreditNote]), 'rien avant la vente');
		$this->importMonth('2026-12');
		$this->assertImported($eSaleCreditNote, '2026-12-10', self::CREDIT_NOTE, 'à la date de la vente');

	}

	/**
	 * L'export choisit les pièces par leur livraison : l'avoir y garde la sienne.
	 * Bug nommé : le fichier de novembre a des lignes de décembre.
	 */
	public function testExport(): void {

		[, $eSaleCreditNote] = $this->createInvoicedAfter('2026-11-10', '2026-12-05');
		$this->setClock('2026-12-10 10:00:00');
		$this->createSettlementReconciled($eSaleCreditNote, -120.00, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -120.00, 'Virement du décor'));
		$this->setClock('2027-01-05 10:00:00');
		$this->forgetDates();

		$this->assertEquals('2026-12-05', FecLib::getDocumentDate($this->readSale($eSaleCreditNote)), 'témoin : l\'import le date de la facture');

		$operations = FecLib::getExport($this->getStructureAccounting(), new \Search(['from' => '2026-11-01', 'to' => '2026-11-30']), NULL, $this->getRegister()['id'])['operations'];
		$dates = array_column(array_filter($operations, fn(array $operation) => $operation[FecLib::EXTRA_FEC_COLUMN_ORIGIN] === 'sale' and $operation[FecLib::EXTRA_FEC_COLUMN_ELEMENT_ID] === $eSaleCreditNote['id']), FecLib::FEC_COLUMN_DATE);

		$this->assertEquals(['20261110'], array_values(array_unique($dates)), 'les lignes de l\'avoir');

	}

	/** Livré en novembre et daté de décembre par la facture, l'avoir et ses deux remboursements sont comptés en décembre. */
	public function testRefundsOnTheSummary(): void {

		[, $eSaleCreditNote] = $this->createInvoicedAfter('2026-11-10', '2026-12-05');

		foreach(['2026-12-02' => 50.00, '2026-12-10' => 70.00] as $date => $amount) {
			$this->setClock($date.' 10:00:00');
			$this->createSettlementReconciled($eSaleCreditNote, -$amount, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -$amount, 'Virement du décor'));
		}

		$this->setClock('2027-01-01 10:00:00');
		$this->forgetDates();

		$getSource = fn(string $month) => array_find(ResumeLib::getImportSummary($this->getStructureAccounting(), $this->getFinancialYear2026())['months'][$month]['sources'], fn(array $source) => $source['type'] === 'sale');

		$sourceNovember = $getSource('2026-11');
		$sourceDecember = $getSource('2026-12');

		$this->assertEquals([0, 1], [$sourceNovember['documents']['todo'], $sourceDecember['documents']['todo']], 'l\'avoir, le mois de la facture');
		$this->assertEquals([0, 0], [$sourceNovember['payments']['todo'], $sourceNovember['payments']['waiting']], 'aucun remboursement en novembre');
		$this->assertEquals([2, 0], [$sourceDecember['payments']['todo'], $sourceDecember['payments']['waiting']], 'décembre importe les deux');

		// Le mois en cours n'est pas échu : les remboursements attendent l'avoir, daté de ce mois
		$this->setClock('2026-12-15 10:00:00');
		$this->forgetDates();

		$paymentsDecember = $getSource('2026-12')['payments'];
		$this->assertEquals([2, ['2026-12']], [$paymentsDecember['waiting'], $paymentsDecember['waitingMonths']], 'mi-décembre, le mois que les remboursements attendent');

	}

	/** La facture électronique, dans la base de la structure, vaut l'écriture de la vente, même annulée depuis. */
	public function testElectronicInvoice(): void {

		[$eSale, $eSaleCreditNote] = $this->createInvoicedAfter('2026-11-10', '2026-12-05');

		$eInvoicing = $this->createInvoicing(\selling\InvoiceLib::getById($this->readSale($eSale)['invoice']['id']));
		$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::CANCELED]);
		$this->forgetDates();

		$this->assertEquals([], $this->getProposed('2026-12', [$eSaleCreditNote]), 'facture électronique hors du journal, vente annulée : il attend');

		\invoicing\InvoicingLib::updateAccountingHash($eInvoicing, 'jtest000000000000000');

		$this->assertEquals([$eSaleCreditNote['id']], $this->getProposed('2026-12', [$eSaleCreditNote]), 'facture électronique au journal : il est proposé');

	}

	/** Deux avoirs, l'un avant la facture, l'autre après : chacun à la plus tardive de ses deux dates. */
	public function testTwoCreditNotes(): void {

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-10-20']);
		$eSaleBefore = $this->createCreditNoteAt($eSale, '2026-10-25', 48.00);

		$this->setClock('2026-11-05 10:00:00');
		$this->createInvoice($eSale);
		$eSaleAfter = $this->createCreditNoteAt($eSale, '2026-11-20', 24.00);

		$this->importMonth('2026-10');
		$this->importMonth('2026-11', 'invoice');
		$this->importMonth('2026-11');

		$this->assertImported($eSaleBefore, '2026-11-05', ['411' => -48.00, '70' => 40.00, '445' => 8.00], 'l\'avoir d\'avant la facture');
		$this->assertImported($eSaleAfter, '2026-11-20', ['411' => -24.00, '70' => 20.00, '445' => 4.00], 'l\'avoir d\'après la facture');
		$this->assertBalances(['411' => 48.00, '70' => -40.00, '445' => -8.00], 'il reste 48,00 sur 120,00');

	}

	/**
	 * Sous l'option pour les débits, la taxe de l'avoir tombe dans la déclaration du mois de la vente.
	 * Bug nommé : novembre reprend 20,00 de taxe que décembre seulement collecte.
	 */
	public function testVatOnDebits(): void {

		$this->setVatChargeability(\structure\Configuration::DEBIT);

		$this->setVatMonthly();

		$before = [$this->getVatCollected('2026-11'), $this->getVatCollected('2026-12')];

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-10-20']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-11-10');
		$this->setClock('2026-12-05 10:00:00');
		$this->createInvoice($eSale);

		$this->importMonth('2026-11');
		$this->assertEquals($before[0], $this->getVatCollected('2026-11'), 'novembre ne reprend aucune taxe');

		$this->importMonth('2026-12', 'invoice');
		$this->assertEquals(round($before[1] + 20.00, 2), $this->getVatCollected('2026-12'), 'témoin : la facture met 20,00 de taxe en décembre');

		$this->importMonth('2026-12');
		$this->assertDiffer(NULL, $this->readSale($eSaleCreditNote)['accountingHash'], 'l\'avoir est entré');
		$this->assertEquals($before, [$this->getVatCollected('2026-11'), $this->getVatCollected('2026-12')], 'les deux déclarations sont celles d\'avant');

	}

	/**
	 * L'avoir de décembre et la facture de janvier, la clôture entre les deux : elle constate la vente et son avoir.
	 * Bug nommé : la vente seule est constatée, et l'exercice garde 100,00 de produit déjà rendus.
	 */
	public function testClosing(): void {

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20');
		$this->setClock('2027-01-10 10:00:00');
		$this->createInvoice($eSale);

		$eFinancialYear = $this->getFinancialYear2026();

		$this->assertEquals([$eSale['id'] => 120.00, $eSaleCreditNote['id'] => -120.00], $this->getCandidates($eFinancialYear, [$eSale, $eSaleCreditNote]), 'à l\'engagement, les deux sont constatés');

		$this->importMonth('2026-12');
		$this->assertWaiting($eSaleCreditNote, 'l\'avoir n\'entre pas en 2026');

		// La vente annulée n'est plus constatée : son avoir non plus
		$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::CANCELED]);
		$this->assertEquals([], $this->getCandidates($eFinancialYear, [$eSale, $eSaleCreditNote]), 'à l\'engagement, aucun des deux');

		$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::DELIVERED]);

		$this->importMonth('2027-01', 'invoice');
		$this->importMonth('2027-01');
		$this->assertImported($eSaleCreditNote, '2027-01-10', self::CREDIT_NOTE, 'en 2027, à la date de la facture');
		$this->assertBalances(self::NOTHING, 'les deux exercices');
		$this->assertEquals([$eSale['id'] => 120.00, $eSaleCreditNote['id'] => -120.00], $this->getCandidates($eFinancialYear, [$eSale, $eSaleCreditNote]), 'janvier importé avant la clôture de 2026, les deux sont constatés');

	}

	/**
	 * L'avoir livré en 2026, tenue en trésorerie, et la vente facturée en 2027, à l'engagement : les deux entrent en 2027.
	 * Bug nommé : l'exercice de la livraison juge l'avoir, qui n'entre jamais.
	 */
	public function testBookkeepingChangedBetweenTheDates(): void {

		$this->setClock('2026-12-20 10:00:00');
		$this->setAccountingType(\financialYear\FinancialYear::CASH);

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20');
		$this->setClock('2027-01-10 10:00:00');
		$this->createInvoice($eSale);

		$this->importMonth('2027-01', 'invoice');
		$this->importMonth('2027-01');

		$this->assertImported($eSaleCreditNote, '2027-01-10', self::CREDIT_NOTE, 'la tenue de 2027');
		$this->assertBalances(self::NOTHING, 'la facture et son avoir');

	}

	/** En trésorerie, l'avoir d'une vente facturée après l'exercice, ou annulée sans être entrée, n'est pas constaté seul. */
	public function testClosingOnCash(): void {

		$this->setClock('2026-12-20 10:00:00');
		$this->setAccountingType(\financialYear\FinancialYear::CASH);

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20');

		$eFinancialYear = $this->getFinancialYear2026();

		$this->assertEquals([$eSale['id'] => 120.00, $eSaleCreditNote['id'] => -120.00], $this->getCandidates($eFinancialYear, [$eSale, $eSaleCreditNote]), 'témoin : sans facture, les deux sont constatés');

		$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::CANCELED]);
		$this->assertEquals([], $this->getCandidates($eFinancialYear, [$eSale, $eSaleCreditNote]), 'vente annulée');

		$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::DELIVERED]);
		$this->setClock('2027-01-10 10:00:00');
		$this->createInvoice($eSale);
		$this->assertEquals([], $this->getCandidates($eFinancialYear, [$eSale, $eSaleCreditNote]), 'vente facturée en janvier');

	}

	/**
	 * La vente livrée avant le changement de tenue est dans le bilan d'entrée, que l'avant se tienne en trésorerie ou au
	 * livre des recettes. Annulée depuis, rien d'autre ne le dit.
	 */
	public function testBookkeepingChanged(): void {

		foreach([
			'trésorerie' => \financialYear\FinancialYear::ACCOUNTING,
			'livre des recettes' => \financialYear\FinancialYear::CASH_RECEIPTS,
		] as $label => $accountingMode) {

			$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2025-12-10']);
			$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-02-10');
			$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::CANCELED]);

			$this->setYear2025(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL);
			$this->assertEquals([], $this->getProposed('2026-02', [$eSaleCreditNote]), 'témoin, '.$label.' : 2025 à l\'engagement, la vente annulée n\'est dans aucun bilan');

			$this->setYear2025($accountingMode, \financialYear\FinancialYear::CASH);
			$this->importMonth('2026-02');
			$this->assertImported($eSaleCreditNote, '2026-02-10', self::CREDIT_NOTE, '2025 en '.$label);

		}

	}

	/** La vente au comptant est entrée par le cahier de caisse, sans écriture à elle. */
	public function testCashRegister(): void {

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-15');
		$this->setClock('2026-12-20 10:00:00');
		$this->createCashSelling($eSale, $this->createPayment($this->readSale($eSale), 120.00), 120.00, 20.0);
		$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::CANCELED]);

		$this->assertEquals([$eSaleCreditNote['id']], $this->getProposed('2026-12', [$eSaleCreditNote]), 'le cahier a la vente');

	}

	/** La facture entrée, ou réglée au cahier de caisse, vaut l'écriture de la vente, même annulée depuis. */
	public function testEnteredThroughItsInvoice(): void {

		$getInvoiced = function(): array {

			$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
			$this->setClock('2026-12-12 10:00:00');
			$eInvoice = $this->createInvoice($eSale);

			return [$eSale, $this->createCreditNoteAt($eSale, '2026-12-15'), $eInvoice];

		};

		$cancel = fn(\selling\Sale $eSale) => $this->updateSale($eSale, ['preparationStatus' => \selling\Sale::CANCELED]);

		[$eSale, $eSaleCreditNote] = $getInvoiced();
		$cancel($eSale);
		$this->assertEquals([], $this->getProposed('2026-12', [$eSaleCreditNote]), 'témoin : la facture n\'est pas entrée');

		[$eSale, $eSaleCreditNote, $eInvoice] = $getInvoiced();
		$this->importMonth('2026-12', 'invoice');
		$this->assertDiffer(NULL, \selling\InvoiceLib::getById($eInvoice['id'])['accountingHash'], 'décor : la facture est entrée');
		$cancel($eSale);
		$this->assertEquals([$eSaleCreditNote['id']], $this->getProposed('2026-12', [$eSaleCreditNote]), 'la facture entrée');

		// Une facture de deux ventes : son règlement ne nomme aucune des deux
		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$eSaleOther = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$this->setClock('2026-12-12 10:00:00');
		$eInvoice = $this->createInvoiceOfSales([$eSale, $eSaleOther]);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-15');

		$this->setClock('2026-12-20 10:00:00');
		$ePayment = $this->createPayment($eInvoice, 240.00);
		$this->assertTrue($ePayment['sale']->empty(), 'décor : le règlement ne nomme aucune vente');
		$this->createCashSelling($eInvoice, $ePayment, 240.00, 20.0);
		$cancel($eSale);
		$this->assertEquals([$eSaleCreditNote['id']], $this->getProposed('2026-12', [$eSaleCreditNote]), 'la facture réglée au cahier');

	}

	/** Du livre des recettes à la trésorerie, le bilan d'entrée a aussi la créance de la vente. */
	public function testBookkeepingChangedOnCash(): void {

		$this->setClock('2026-12-20 10:00:00');
		$this->setAccountingType(\financialYear\FinancialYear::CASH);

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2025-12-10']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20');
		$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::CANCELED]);

		$this->setYear2025(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH);
		$this->assertEquals([], $this->getCandidates($this->getFinancialYear2026(), [$eSaleCreditNote]), 'témoin : 2025 en trésorerie');

		$this->setYear2025(\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::CASH);
		$this->assertEquals([$eSaleCreditNote['id'] => -120.00], $this->getCandidates($this->getFinancialYear2026(), [$eSaleCreditNote]), '2025 au livre des recettes');

	}

	/** En trésorerie, la cagnotte tenue au 411 débite ce compte et crédite le produit : ce règlement a mis la vente au journal. */
	public function testWalletWithTheProduct(): void {

		$this->setClock('2026-12-15 10:00:00');
		$this->setAccountingType(\financialYear\FinancialYear::CASH);
		$this->setWalletCustomerAccountNumber(\account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS);

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		\payment\WalletLib::enable(\selling\CustomerLib::getById($eSale['customer']['id']), 200.00);

		$eSale = $this->readSale($eSale);
		$eSale['customer'] = \selling\CustomerLib::getById($eSale['customer']['id']);

		$ePayment = $this->createPayment($eSale, 120.00, $this->getMethodWallet());
		$this->importSales('2026-12-01', 'wallet');

		$hash = \payment\PaymentLib::getById($ePayment['id'])['accountingHash'];
		$this->assertEquals(self::SALE, $this->sumByClass(\journal\OperationLib::getByHash((string)$hash)), 'décor : le 411 de la cagnotte et le produit');

		// La livraison remise à janvier : aucun bilan d'entrée ne porte la vente
		$this->updateSale($eSale, ['deliveredAt' => '2027-01-10']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2027-01-20');
		$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::CANCELED]);

		$this->assertEquals([$eSaleCreditNote['id']], $this->getProposed('2027-01', [$eSaleCreditNote]), 'l\'avoir est proposé');

	}

	/**
	 * La vente importée, remise à « Confirmé » puis supprimée, laisse son écriture au journal.
	 * Bug nommé : l'avoir attend une vente qui n'existe plus, et 100,00 de produit et 120,00 de créance restent.
	 */
	public function testSaleDeletedAfterItsImport(): void {

		$eSale = $this->createSaleDelivered();
		$this->importMonth('2026-11');
		$this->assertImported($eSale, '2026-11-28', self::SALE, 'décor : la vente');

		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-05');
		$this->deleteSaleByGestures($eSale);

		$this->importMonth('2026-12');
		$this->assertImported($eSaleCreditNote, '2026-12-05', self::CREDIT_NOTE, 'l\'avoir');
		$this->assertBalances(self::NOTHING, 'la vente supprimée et son avoir');

	}

	/** La même, la vente constatée à la clôture d'un exercice en trésorerie que suit l'engagement : sa créance est au bilan. */
	public function testSaleDeletedAfterTheClosing(): void {

		$this->setClock('2026-12-20 10:00:00');
		$this->setAccountingType(\financialYear\FinancialYear::CASH);

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$this->writeAccrued($this->getFinancialYear2026(), [$eSale]);
		$this->closeFinancialYear();
		$this->assertBalances(self::SALE, 'décor : la vente constatée');

		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2027-01-10');
		$this->deleteSaleByGestures($eSale);

		$this->importMonth('2027-01');
		$this->assertImported($eSaleCreditNote, '2027-01-10', self::CREDIT_NOTE, 'l\'avoir');
		$this->assertBalances(self::NOTHING, 'la vente supprimée et son avoir');

	}

	/** Les deux gestes de l'écran : « Confirmé », que la livraison n'empêche pas, puis la suppression. */
	private function deleteSaleByGestures(\selling\Sale $eSale): void {

		$this->assertTrue($this->readSale($eSale)->acceptStatusConfirmed(), 'décor : la vente livrée se remet à « Confirmé »');
		$this->setStatus($eSale, \selling\Sale::CONFIRMED);

		\selling\SaleLib::delete($this->readSale($eSale));

		$this->assertFalse(\selling\Sale::model()->whereId($eSale['id'])->exists(), 'décor : la vente est supprimée');
		$this->forgetDates();

	}

	/**
	 * La vente négative sans origine, constatée fin 2026 en trésorerie, extournée, et encore due fin 2027. Elle n'a aucune vente à suivre : elle
	 * arrive cochée comme toute pièce que la clôture d'avant a constatée, qu'une facture de 2027 reste due ou non.
	 * Bug nommé : la clôture de 2027 cherche sa vente d'origine parmi les pièces dues et s'arrête sur une erreur.
	 */
	public function testNegativeSaleWithoutOriginAtTheNextClosing(): void {
		$this->playNegativeSaleAtTheNextClosing(isInvoiceDue: FALSE, isOriginDeleted: FALSE);
	}

	public function testNegativeSaleWithoutOriginAndAnInvoiceDue(): void {
		$this->playNegativeSaleAtTheNextClosing(isInvoiceDue: TRUE, isOriginDeleted: FALSE);
	}

	/**
	 * L'avoir remboursé en partie, dont la vente a été supprimée ensuite, désigne une vente qui n'existe plus.
	 * Bug nommé : le même arrêt, la vente lue étant vide.
	 */
	public function testCreditNoteOfADeletedSaleAtTheNextClosing(): void {
		$this->playNegativeSaleAtTheNextClosing(isInvoiceDue: TRUE, isOriginDeleted: TRUE);
	}

	/**
	 * Les trois mêmes, 2027 à l'engagement : la constatation reste au bilan d'entrée, et 2027 ne la reprend pas.
	 * Bug nommé : la vente négative est proposée une seconde fois, et 2027 perd 40,00 de produit.
	 */
	public function testNegativeSaleWithoutOriginThenAccrual(): void {
		$this->playNegativeSaleAtTheNextClosing(isInvoiceDue: FALSE, isOriginDeleted: FALSE, accountingType: \financialYear\FinancialYear::ACCRUAL);
	}

	public function testNegativeSaleWithoutOriginAndAnInvoiceDueThenAccrual(): void {
		$this->playNegativeSaleAtTheNextClosing(isInvoiceDue: TRUE, isOriginDeleted: FALSE, accountingType: \financialYear\FinancialYear::ACCRUAL);
	}

	public function testCreditNoteOfADeletedSaleThenAccrual(): void {
		$this->playNegativeSaleAtTheNextClosing(isInvoiceDue: TRUE, isOriginDeleted: TRUE, accountingType: \financialYear\FinancialYear::ACCRUAL);
	}

	private function playNegativeSaleAtTheNextClosing(bool $isInvoiceDue, bool $isOriginDeleted, string $accountingType = \financialYear\FinancialYear::CASH): void {

		$isAccrual = ($accountingType === \financialYear\FinancialYear::ACCRUAL);

		$this->setClock('2026-12-10 10:00:00');
		$this->setAccountingType(\financialYear\FinancialYear::CASH);

		\financialYear\FinancialYear::model()
			->whereStartDate('2027-01-01')
			->update(['accountingType' => $accountingType]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		if($isOriginDeleted) {

			$eSaleOrigin = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
			$eSale = $this->createCreditNoteAt($eSaleOrigin, '2026-12-10', 60.00);
			$this->createSettlementReconciled($eSale, -12.00, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -12.00, 'Virement du décor'));

			// Sans Lib : le cas veut une vente disparue, quel que soit le geste qui y a mené
			\selling\Sale::model()->delete($eSaleOrigin);

		} else {
			$eSale = $this->createSaleDelivered([[-48.00, 20.0]], ['deliveredAt' => '2026-12-10']);
		}

		$eFinancialYear = $this->getFinancialYear2026();

		$this->setClock('2026-12-31 10:00:00');
		$this->writeAccrued($eFinancialYear, [$eSale]);

		\financialYear\FinancialYear::model()
			->whereId($eFinancialYear)
			->update(['status' => \financialYear\FinancialYear::CLOSE]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->assertEquals($isAccrual, $this->reverseAccrued($eFinancialYear, $this->getFinancialYear2027()) === 0, 'décor : extournée en trésorerie seulement');

		$checked = $isAccrual ? [] : ['-48.00' => TRUE];

		if($isInvoiceDue) {
			$this->setClock('2027-03-10 10:00:00');
			$this->createInvoice($this->createSaleDelivered(properties: ['deliveredAt' => '2027-03-05']));
			$this->importMonth('2027-03', 'invoice');
			// Due sans règlement en banque, elle est proposée décochée
			$checked += $isAccrual ? [] : ['120.00' => FALSE];
		}

		$this->importMonth('2027-01');

		$this->setClock('2027-12-31 10:00:00');
		$this->forgetDates();

		$this->assertEquals($isAccrual ? [] : ['2026-12-10'], $this->getDocumentDates2027($eSale), 'elle garde sa propre date');
		$this->assertEquals($checked, $this->closeWithDefaults($this->getFinancialYear2027(), new \selling\Sale()), 'les pièces proposées fin 2027');
		$this->assertEquals(($isInvoiceDue and $isAccrual) ? -100.00 : 0.00, $this->sumByClass($this->getOperations('2027-01-01', '2027-12-31', $this->operationLast))['70'], 'le produit de 2027, celui de la facture importée à l\'engagement');

	}

	/** Une vente négative que rien ne rattache à une autre entre comme avant. */
	public function testNegativeSaleWithoutOrigin(): void {

		$eSale = $this->createSaleDelivered([[-120.00, 20.0]]);

		$this->importMonth('2026-11');
		$this->assertImported($eSale, '2026-11-28', self::CREDIT_NOTE, 'la vente négative');

	}

	/** Sans TVA, la vente et son avoir s'annulent sans ligne de taxe. */
	public function testWithoutVat(): void {

		$this->applyRegime($this->getFinancialYear(), \financialYear\FinancialYear::ACCOUNTING, FALSE);

		$eSale = $this->createSaleDelivered([[120.00, 0.0]], ['hasVat' => FALSE]);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-11-29');

		$this->importMonth('2026-11');

		$this->assertImported($eSale, '2026-11-28', ['411' => 120.00, '70' => -120.00, '445' => 0.00], 'la vente');
		$this->assertImported($eSaleCreditNote, '2026-11-29', ['411' => -120.00, '70' => 120.00, '445' => 0.00], 'l\'avoir');

	}

	/** En trésorerie et au livre des recettes, seul l'argent s'écrit : ni la vente ni l'avoir n'ont de ligne. */
	public function testCashAccounting(): void {

		foreach([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH_RECEIPTS] as $accountingMode) {

			$this->applyRegime($this->getFinancialYear(), $accountingMode, TRUE, \financialYear\FinancialYear::CASH);

			$eSale = $this->createSaleDelivered();
			$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-11-29');

			$this->importMonth('2026-11');

			$this->assertWaiting($eSale, $accountingMode.', la vente');
			$this->assertWaiting($eSaleCreditNote, $accountingMode.', l\'avoir');

		}

		$this->assertBalances(self::NOTHING, 'aucune ligne');

	}

	/** Le compte du mois, l'écran et l'import disent la même chose, et leurs lectures ne dépendent pas du nombre d'avoirs. */
	public function testCountAndQueries(): void {

		$countBefore = $this->countDocuments('2026-11');
		$queries = [];

		foreach([1, 3] as $more) {

			for($position = 0; $position < $more; $position++) {
				$this->createInvoicedAfter('2026-11-10', '2026-12-05');
			}

			$this->forgetDates();
			$queries[] = $this->countQueries(fn() => $this->countDocuments('2026-11'));

		}

		$this->assertEquals($queries[0], $queries[1], 'autant de lectures pour cinq avoirs que pour deux');
		$this->assertEquals($countBefore, $this->countDocuments('2026-11'), 'aucun avoir compté le mois de sa livraison');
		$this->assertEquals(4, $this->countDocuments('2026-12'), 'les quatre comptés le mois de la facture');

	}

	/** Bug nommé : chaque lecture des avoirs parcourt toutes les ventes de la structure, même quand elle n'a aucun avoir. */
	public function testQueriesWithoutCreditNote(): void {

		// Le nombre de lectures du mois, et parmi elles celles qui parcourent les ventes de la structure
		$countQueries = function(): array {

			$this->forgetDates();

			$queries = \Database::capture(fn() => $this->countDocuments('2026-11'));

			return [count($queries), count(array_filter($queries, fn(string $query) => preg_match('/duplicateOf[` ]+IS NOT NULL/', $query) === 1))];

		};

		\selling\Sale::model()
			->whereStructure($this->eStructure)
			->whereDuplicateOf('!=', NULL)
			->wherePriceIncludingVat('<', 0.0)
			->update(['duplicateOf' => NULL]);

		$countQueries();
		[$countWithout, $scansWithout] = $countQueries();

		$this->assertEquals(1, $scansWithout, 'sans avoir, les ventes de la structure sont parcourues une fois');

		$this->createInvoicedAfter('2026-11-10', '2026-12-05');

		[$countWith, $scansWith] = $countQueries();

		$this->assertEquals(1, $scansWith, 'avec un avoir, une fois aussi');
		$this->assertTrue($countWith > $countWithout, 'les lectures d\'un avoir ne partent qu\'avec lui ('.$countWithout.' puis '.$countWith.')');
		// Le compte de la période, celui des acomptes et le parcours des avoirs
		$this->assertEquals(3, $countWithout, 'sans avoir, une seule lecture de plus que la version sans cette règle');

	}

	/** Bug nommé : la liste des avoirs d'une structure contient ceux des autres. */
	public function testCreditNoteOfAnotherStructure(): void {

		[, $eSaleCreditNote] = $this->createInvoicedAfter('2026-12-20', '2027-01-10');
		$this->forgetDates();

		$eStructureOther = new \structure\Structure(['id' => $this->eStructure['id'] + 1]);

		$this->assertTrue(array_key_exists($eSaleCreditNote['id'], SaleLib::getCreditNoteDates($this->eStructure)), 'l\'avoir est daté par sa vente dans sa structure');
		$this->assertFalse(array_key_exists($eSaleCreditNote['id'], SaleLib::getCreditNoteDates($eStructureOther)), 'il est absent des avoirs d\'une autre structure');

	}

	/** Bug nommé : les dates des avoirs relues pour chacune des pièces que la clôture constate. */
	public function testQueriesOfTheClosing(): void {

		$eFinancialYear = $this->getFinancialYear2026();
		$queries = [];

		// Les réglages de la structure se lisent une fois, au premier appel qui trouve un avoir
		$this->createInvoicedAfter('2026-12-20', '2027-01-10');
		$this->getCandidates($eFinancialYear, []);

		foreach([1, 3] as $more) {

			for($position = 0; $position < $more; $position++) {
				$this->createInvoicedAfter('2026-12-20', '2027-01-10');
			}

			$queries[] = $this->countQueries(fn() => $this->getCandidates($eFinancialYear, []));

		}

		$this->assertEquals($queries[0], $queries[1], 'autant de lectures pour cinq avoirs que pour deux');

	}

	/**
	 * La vente de décembre à un professionnel, facturée en janvier : la clôture la constate avec son avoir, l'ouverture
	 * reprend les deux, et l'avoir n'entre en 2027 que par sa facture. Sans elle, le produit de 2027 est trop fort de l'avoir.
	 * Bug nommé : l'avoir repris à l'ouverture et facturé ensuite laisse un solde au 4198, ou sa taxe est comptée deux fois.
	 */
	public function testProfessionalInvoicedNextYear(): void {
		$this->playProfessionalInvoicedNextYear(120.00);
	}

	/** La même, l'avoir de 48,00 sur 120,00. */
	public function testProfessionalInvoicedNextYearInPart(): void {
		$this->playProfessionalInvoicedNextYear(48.00);
	}

	private function playProfessionalInvoicedNextYear(float $amount): void {

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10', 'type' => \selling\Sale::PRO]);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20', $amount);
		$this->assertEquals(\selling\Sale::PRO, $this->readSale($eSaleCreditNote)['type'], 'décor : l\'avoir est à un professionnel');

		$this->setClock('2027-01-10 10:00:00');
		$this->createInvoice($eSale);
		$this->forgetDates();

		$eStructure = $this->getStructureAccounting();
		$eFinancialYear = $this->getFinancialYear2026();
		$cAccount = \account\AccountLib::deferred($eStructure, $eFinancialYear);

		$candidates = [];

		foreach(\financialYear\ClosingAccrualLib::getCandidates($eStructure, $eFinancialYear, $cAccount) as $candidate) {
			if(in_array($candidate['eSale']['id'] ?? NULL, [$eSale['id'], $eSaleCreditNote['id']], TRUE)) {
				$candidates[] = ['isChecked' => TRUE] + $candidate;
			}
		}

		$this->assertEquals([120.00, -$amount], array_column($candidates, 'amountIncludingVat'), 'la vente et son avoir sont constatés');

		// Une vente et son avoir du même montant s'annulent, et une clôture sans écriture n'a rien à reprendre
		if($amount !== 120.00) {

			$check = \financialYear\ReconciliationLib::CHECK_ACCRUAL;
			$eReconciliation = \financialYear\ReconciliationLib::getEntryHolder($eFinancialYear, $check, $check);
			\financialYear\ClosingAccrualLib::writeEntry($eFinancialYear, $eReconciliation, $candidates, \financialYear\ClosingAccrualLib::getEntryLines($candidates, $cAccount, $eFinancialYear), 'Créances du décor');

			$hash = \financialYear\ReconciliationLib::getEntryHash(\financialYear\ReconciliationLib::getByCheck($eFinancialYear, $check));
			$eFinancialYearNext = \financialYear\FinancialYearLib::getFinancialYearForDate('2027-01-10', \financialYear\FinancialYearLib::getAll());
			$reversed = 0;

			foreach(\financialYear\OpeningLib::getReversableData($eFinancialYear, $eFinancialYearNext, \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED))[1] as $cOperation) {
				$cOperation = $cOperation->find(fn(\journal\Operation $eOperation) => $eOperation['eOperationReversed']['hash'] === $hash);
				$reversed += $cOperation->count();
				\financialYear\OpeningReversalLib::create($cOperation);
			}

			$this->assertTrue($reversed > 0, 'décor : l\'ouverture reprend l\'écriture');

		}

		$excludingVat = round($amount / 1.2, 2);

		$this->importMonth('2027-01', 'invoice');
		$this->importMonth('2027-01');
		$this->assertWaiting($eSaleCreditNote, 'sans facture d\'avoir');
		$this->assertEquals(-$excludingVat, $this->sumByClass($this->getOperations('2027-01-01', '2027-12-31', $this->operationLast))['70'], 'le produit de 2027, trop fort de l\'avoir');

		$this->setClock('2027-01-20 10:00:00');
		$this->createInvoice($eSaleCreditNote);
		$this->importMonth('2027-01', 'invoice');

		$this->assertEquals(0.00, $this->sumByClass($this->getOperations('2027-01-01', '2027-12-31', $this->operationLast))['70'], 'le produit de 2027, l\'avoir facturé');
		$this->assertBalances(['411' => 120.00 - $amount, '70' => $excludingVat - 100.00, '445' => round($amount - $excludingVat - 20.00, 2)], 'les deux exercices');
		$this->assertEquals([], array_intersect_key($this->sumByAccount(), ['4181' => TRUE, '4198' => TRUE, '44587' => TRUE]), 'les comptes de la clôture');

	}

	/**
	 * 2026 en trésorerie, close en ayant constaté la vente et son avoir, 2027 à l'engagement, et la vente facturée en
	 * janvier : la créance et son annulation sont au bilan d'entrée, ni la facture ni l'avoir ne reviennent.
	 * Bug nommé : l'avoir prend la date de la facture et entre une seconde fois, -100,00 de produit en 2027.
	 */
	public function testAccruedAtTheClosingOnCash(): void {

		[$eSale, $eSaleCreditNote] = $this->closeOnCash(isCreditNoteChecked: TRUE);

		$this->assertBalances(self::NOTHING, 'la clôture constate les deux');
		$this->assertEquals(6, $this->getOperations('2026-01-01', '2026-12-31', $this->operationLast)->count(), 'chacune avec ses lignes');

		$this->setClock('2027-01-10 10:00:00');
		$eInvoice = $this->createInvoice($eSale);

		$this->importMonth('2027-01', 'invoice');
		$this->assertEquals(NULL, \selling\InvoiceLib::getById($eInvoice['id'])['accountingHash'], 'la facture constatée n\'entre pas');

		$this->assertEquals([], $this->getProposed('2027-01', [$eSaleCreditNote]), 'l\'avoir constaté n\'est pas proposé');
		$this->importMonth('2027-01');
		$this->assertWaiting($eSaleCreditNote, 'l\'avoir constaté n\'entre pas');

		$this->setClock('2027-01-15 10:00:00');
		$ePayment = $this->payInvoice($eInvoice, 120.00, '2027-01-15');
		$this->importMonth('2027-01', 'invoice');
		$this->assertDiffer(NULL, \payment\PaymentLib::getById($ePayment['id'])['accountingHash'], 'la facture est réglée');

		$this->setClock('2027-01-20 10:00:00');
		$ePaymentRefund = $this->createSettlementReconciled($eSaleCreditNote, -120.00, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -120.00, 'Virement du décor'));
		$this->importMonth('2027-01');

		$hash = \payment\PaymentLib::getById($ePaymentRefund['id'])['accountingHash'];

		$this->assertDiffer(NULL, $hash, 'le remboursement entre sans attendre l\'avoir');
		$this->assertEquals(['411' => 120.00, '70' => 0.00, '445' => 0.00], $this->sumByClass(\journal\OperationLib::getByHash((string)$hash)), 'il solde la constatation, sans produit');
		$this->assertBalances(self::NOTHING, 'réglée puis remboursée, le client, le produit et la taxe', '2027-01-01');
		$this->assertBalances(self::NOTHING, 'les deux exercices ensemble');

	}

	/** L'avoir décoché à cette clôture n'est pas au bilan : il entre à la date de la facture, seul, la vente y étant déjà. */
	public function testUncheckedAtTheClosingOnCash(): void {

		[$eSale, $eSaleCreditNote] = $this->closeOnCash(isCreditNoteChecked: FALSE);

		$this->assertBalances(self::SALE, 'la clôture constate la vente seule');

		$this->setClock('2027-01-10 10:00:00');
		$this->createInvoice($eSale);

		$this->importMonth('2027-01', 'invoice');
		$this->importMonth('2027-01');

		$this->assertImported($eSaleCreditNote, '2027-01-10', self::CREDIT_NOTE, 'l\'avoir décoché');
		$this->assertBalances(self::NOTHING, 'les deux exercices ensemble');

	}

	/**
	 * La facture « Ne sera pas payée » n'entre pas, et la vente ne le dit pas.
	 * Bug nommé : l'avoir entre sans elle, -100,00 de produit que rien n'a mis en comptabilité.
	 */
	public function testInvoiceNeverPaid(): void {

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-10-20']);
		$this->setClock('2026-11-05 10:00:00');
		$eInvoice = $this->createInvoice($eSale);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-11-20');

		\payment\PaymentTransactionLib::updateNeverPaid($eInvoice);

		$this->assertDiffer(\selling\Sale::NEVER_PAID, $this->readSale($eSale)['paymentStatus'], 'témoin : la facture seule a cet état');

		$this->importMonth('2026-11', 'invoice');
		$this->importMonth('2026-11');

		$this->assertEquals(NULL, \selling\InvoiceLib::getById($eInvoice['id'])['accountingHash'], 'témoin : la facture n\'entre pas');
		$this->assertWaiting($eSaleCreditNote, 'la facture ne sera pas payée');
		$this->assertBalances(self::NOTHING, 'la facture ne sera pas payée');

	}

	/**
	 * Le règlement d'une vente la met en comptabilité quand il y écrit son produit. Un acompte est au 4191, et le règlement
	 * d'une vente annulée dont l'écriture a été supprimée est au compte du client.
	 * Bug nommé : l'avoir entre, et retire 100,00 d'un produit jamais écrit.
	 */
	public function testSettlementWithoutTheProduct(): void {

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2027-01-10']);
		$this->setClock('2026-12-15 10:00:00');
		$ePayment = $this->createSettlementImported($eSale, 50.00);
		$this->assertEquals([$ePayment['accountingHash']], FecLib::getAdvanceHashes([$ePayment['accountingHash']]), 'décor : un acompte');

		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2027-01-20');
		$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::CANCELED]);
		$this->assertEquals([], $this->getProposed('2027-01', [$eSaleCreditNote]), 'l\'acompte importé, la vente annulée');

		$this->setClock('2026-12-20 10:00:00');
		$eSale = $this->createSaleImported();
		$this->createSettlementImported($eSale, 120.00);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20');
		$this->assertEquals([$eSaleCreditNote['id']], $this->getProposed('2026-12', [$eSaleCreditNote]), 'témoin : la vente en comptabilité');

		$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::CANCELED]);
		$this->deleteSaleOperations($eSale);
		$this->assertEquals([], $this->getProposed('2026-12', [$eSaleCreditNote]), 'l\'écriture de la vente supprimée, son règlement resté');

	}

	/**
	 * Payée avant sa livraison, dans un exercice en trésorerie ou au livre des recettes : le règlement a écrit le produit, et
	 * l'avoir l'annule à l'engagement, même si la vente est annulée depuis.
	 */
	public function testSettlementWithTheProduct(): void {

		foreach([
			'trésorerie' => \financialYear\FinancialYear::ACCOUNTING,
			'livre des recettes' => \financialYear\FinancialYear::CASH_RECEIPTS,
		] as $label => $accountingMode) {

			$this->setClock('2026-12-15 10:00:00');
			$this->setAccountingMode($accountingMode);
			$this->setAccountingType(\financialYear\FinancialYear::CASH);

			$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2027-01-10']);
			$ePayment = $this->createSettlementImported($eSale, 120.00);
			$this->assertTrue($this->sumByClass(\journal\OperationLib::getByHash($ePayment['accountingHash']))['70'] < 0.0, $label.' : décor, le règlement a le produit');

			$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2027-01-20');
			$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::CANCELED]);

			$this->assertEquals([$eSaleCreditNote['id']], $this->getProposed('2027-01', [$eSaleCreditNote]), $label.' : l\'avoir est proposé');

		}

	}

	/**
	 * L'avoir entré avec la facture de janvier garde sa date quand elle est réglée en espèces, avant l'import du cahier.
	 * Bug nommé : le règlement au cahier rend à l'avoir sa livraison de 2026, et son remboursement retire le produit une
	 * seconde fois au lieu de solder le client.
	 */
	public function testInvoicePaidInCashAfterTheImport(): void {

		foreach([\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL] as $accountingType) {

			$label = '2026 en '.$accountingType;

			$this->setClock('2026-12-02 10:00:00');
			$this->setAccountingType($accountingType);
			$this->operationLast = \journal\Operation::model()->select(['last' => new \Sql('MAX(id)', 'int')])->get()['last'] ?? 0;

			$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
			$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20');
			$this->setClock('2027-01-10 10:00:00');
			$eInvoice = $this->createInvoice($eSale);

			$this->importMonth('2027-01', 'invoice');
			$this->importMonth('2027-01');
			$this->assertImported($eSaleCreditNote, '2027-01-10', self::CREDIT_NOTE, $label.', l\'avoir');

			$this->setClock('2027-02-05 10:00:00');
			$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);
			$this->createCashSelling($eInvoice, $this->createPayment($eInvoice, 120.00), 120.00, 20.0);
			$this->forgetDates();
			$this->assertEquals('2027-01-10', FecLib::getDocumentDate($this->readSale($eSaleCreditNote)), $label.', la date de son écriture');

			$this->setClock('2027-02-10 10:00:00');
			$ePayment = $this->createSettlementReconciled($eSaleCreditNote, -120.00, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -120.00, 'Virement du décor'));
			$this->importMonth('2027-02');
			$this->assertEquals(['411' => 120.00, '70' => 0.00, '445' => 0.00], $this->sumByClass(\journal\OperationLib::getByHash((string)\payment\PaymentLib::getById($ePayment['id'])['accountingHash'])), $label.', le remboursement solde le client');

			$this->setClock('2027-02-28 10:00:00');
			$this->importCash();
			$this->assertEquals(self::NOTHING, $this->sumByClass($this->getOperations('2027-01-01', '2027-12-31', $this->operationLast)), $label.', 2027');

		}

	}

	/** La vente avancée, ignorée ou supprimée après l'import : l'avoir garde la date à laquelle il est entré. */
	public function testSaleChangedAfterTheImport(): void {

		foreach([
			'avancée' => fn(\selling\Sale $eSale) => $this->updateSale($eSale, ['deliveredAt' => '2026-11-05']),
			'ignorée' => fn(\selling\Sale $eSale) => $this->updateSale($eSale, ['accountingIgnoredAt' => \Clock::datetime()]),
			'supprimée' => fn(\selling\Sale $eSale) => \selling\Sale::model()->delete($eSale),
		] as $label => $change) {

			$this->setClock('2026-11-02 10:00:00');
			$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
			$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-11-20');
			$this->importMonth('2026-12');
			$this->assertImported($eSaleCreditNote, '2026-12-10', self::CREDIT_NOTE, $label.', l\'avoir');

			$change($eSale);
			$this->forgetDates();
			$this->assertEquals('2026-12-10', FecLib::getDocumentDate($this->readSale($eSaleCreditNote)), $label.' : la date de son écriture');

		}

	}

	/**
	 * 2026 à l'engagement, 2027 en trésorerie : l'avoir de décembre d'une vente de janvier n'est entré ni en 2026 ni en 2027.
	 * Bug nommé : la clôture de 2027 cherche les avoirs livrés dans l'exercice, et le produit de 2027 est trop fort du
	 * montant de l'avoir.
	 */
	public function testClosingOnCashAfterAccrual(): void {

		$this->setClock('2027-01-05 10:00:00');
		$this->setAccountingType(\financialYear\FinancialYear::CASH);

		foreach(['facturée en janvier' => TRUE, 'livrée en janvier' => FALSE] as $label => $isInvoiced) {

			$this->setClock('2026-12-02 10:00:00');
			$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => $isInvoiced ? '2026-12-10' : '2027-01-10']);
			$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20', 48.00);
			$this->setClock('2027-01-10 10:00:00');
			$eInvoice = $isInvoiced ? $this->createInvoice($eSale) : new \selling\Invoice();

			$this->importMonth('2026-12');
			$this->assertWaiting($eSaleCreditNote, $label.', en 2026');

			$sales = $isInvoiced ? [] : [$eSale['id'] => 120.00];
			$this->assertEquals($sales + [$eSaleCreditNote['id'] => -48.00], $this->getCandidates2027([$eSale, $eSaleCreditNote]), $label.', impayée');
			$this->assertEquals(['2027-01-10'], $this->getDocumentDates2027($eSaleCreditNote), $label.', la date affichée est celle de sa vente');

			$this->setClock('2027-01-15 10:00:00');

			if($isInvoiced) {
				$this->payInvoice($eInvoice, 120.00, '2027-01-15');
			} else {
				$this->createSettlementReconciled($eSale, 120.00, $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor'));
			}

			$this->importMonth('2027-01', 'invoice');
			$this->importMonth('2027-01');
			$this->assertEquals([$eSaleCreditNote['id'] => -48.00], $this->getCandidates2027([$eSale, $eSaleCreditNote]), $label.', payée');

			$this->setClock('2027-02-10 10:00:00');
			$this->createSettlementReconciled($eSaleCreditNote, -48.00, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -48.00, 'Virement du décor'));
			$this->importMonth('2027-02');
			$this->assertEquals([], $this->getCandidates2027([$eSale, $eSaleCreditNote]), $label.', remboursée');

		}

	}

	/** L'avoir qui n'a pas attendu sa vente n'est pas proposé un exercice plus tard. */
	public function testClosingOnCashAfterAccrualWithoutWaiting(): void {

		$this->setClock('2027-01-05 10:00:00');
		$this->setAccountingType(\financialYear\FinancialYear::CASH);

		$this->setClock('2026-12-02 10:00:00');
		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20');
		$this->importMonth('2026-12');
		$this->assertImported($eSaleCreditNote, '2026-12-20', self::CREDIT_NOTE, 'l\'avoir avec sa vente');
		$this->setClock('2027-01-10 10:00:00');
		$this->createInvoice($eSale);
		$this->assertEquals([], $this->getCandidates2027([$eSale, $eSaleCreditNote]), 'en comptabilité');

		// La version d'avant l'a importé sans sa vente
		$this->updateSale($eSale, ['accountingHash' => NULL]);
		$this->assertEquals([], $this->getCandidates2027([$eSale, $eSaleCreditNote]), 'en comptabilité sans sa vente');

		$this->setClock('2026-12-02 10:00:00');
		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$this->importMonth('2026-12');
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20');
		$this->setClock('2027-01-10 10:00:00');
		$this->createInvoice($eSale);
		$this->assertEquals([], $this->getCandidates2027([$eSale, $eSaleCreditNote]), 'la vente en comptabilité avant sa facture');

		$this->setClock('2026-12-02 10:00:00');
		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20');
		$this->setClock('2027-01-10 10:00:00');
		$this->createInvoice($eSale);
		$this->updateSale($eSale, ['accountingIgnoredAt' => \Clock::datetime()]);
		$this->assertEquals([], $this->getCandidates2027([$eSale, $eSaleCreditNote]), 'la vente ignorée');

	}

	/**
	 * La vente et son avoir constatés à la clôture de 2026 à l'engagement, 2027 en trésorerie : extournés, l'avoir est
	 * encore dû fin 2027. Gardés à l'ouverture, ils sont restés dans les comptes.
	 * Bug nommé : l'avoir constaté deux fois, ou plus du tout.
	 */
	public function testClosingOnCashAfterTheAccrual(): void {

		$this->setClock('2027-01-05 10:00:00');
		$this->setAccountingType(\financialYear\FinancialYear::CASH);

		$this->setClock('2026-12-02 10:00:00');
		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20', 48.00);
		$this->setClock('2027-01-10 10:00:00');
		$this->createInvoice($eSale);
		$this->forgetDates();

		$eStructure = $this->getStructureAccounting();
		$eFinancialYear = $this->getFinancialYear2026();
		$cAccount = \account\AccountLib::deferred($eStructure, $eFinancialYear);
		$candidates = [];

		foreach(\financialYear\ClosingAccrualLib::getCandidates($eStructure, $eFinancialYear, $cAccount) as $candidate) {
			if(in_array($candidate['eSale']['id'] ?? NULL, [$eSale['id'], $eSaleCreditNote['id']], TRUE)) {
				$candidates[] = ['isChecked' => TRUE] + $candidate;
			}
		}

		$this->assertEquals([120.00, -48.00], array_column($candidates, 'amountIncludingVat'), 'la clôture de 2026');

		$check = \financialYear\ReconciliationLib::CHECK_ACCRUAL;
		\financialYear\ClosingAccrualLib::writeEntry($eFinancialYear, \financialYear\ReconciliationLib::getEntryHolder($eFinancialYear, $check, $check), $candidates, \financialYear\ClosingAccrualLib::getEntryLines($candidates, $cAccount, $eFinancialYear), 'Créances du décor');

		$this->assertEquals([], $this->getCandidates2027([$eSale, $eSaleCreditNote]), 'constaté et gardé à l\'ouverture');

		$hash = \financialYear\ReconciliationLib::getEntryHash(\financialYear\ReconciliationLib::getByCheck($eFinancialYear, $check));

		foreach(\financialYear\OpeningLib::getReversableData($eFinancialYear, $this->getFinancialYear2027(), \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED))[1] as $cOperation) {
			\financialYear\OpeningReversalLib::create($cOperation->find(fn(\journal\Operation $eOperation) => $eOperation['eOperationReversed']['hash'] === $hash));
		}

		$this->assertEquals([$eSaleCreditNote['id'] => -48.00], $this->getCandidates2027([$eSale, $eSaleCreditNote]), 'constaté puis extourné');

	}

	/**
	 * L'avoir livré un exercice avant sa vente, elle-même facturée l'exercice suivant : la clôture les constate ensemble.
	 * Bug nommé : la clôture de 2027 constate la vente sans l'avoir de décembre 2026, qui l'attendait.
	 */
	public function testClosingWithCreditNoteOfThePreviousYear(): void {

		$this->setClock('2026-12-02 10:00:00');
		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2027-01-10']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20');
		$this->setClock('2028-01-05 10:00:00');
		$this->createInvoice($eSale);

		$this->importMonth('2026-12');
		$this->importMonth('2027-01');
		$this->assertWaiting($eSaleCreditNote, 'à sa livraison comme à celle de la vente');
		$this->setClock('2028-01-10 10:00:00');
		$this->assertEquals([$eSale['id'] => 120.00, $eSaleCreditNote['id'] => -120.00], $this->getCandidates2027([$eSale, $eSaleCreditNote]), 'la clôture de 2027');

	}

	/**
	 * L'avoir de décembre 2026 constaté à la clôture de 2027, en trésorerie, puis relu à celle de 2028.
	 * Bug nommé : il n'y revient pas après l'extourne, et 2028 garde un produit de trop.
	 */
	public function testClosingOnCashTwoYearsLater(): void {

		$this->setClock('2027-01-05 10:00:00');
		$this->setAccountingType(\financialYear\FinancialYear::CASH);

		$this->setClock('2026-12-02 10:00:00');
		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20', 48.00);
		$this->setClock('2027-01-10 10:00:00');
		$this->payInvoice($this->createInvoice($eSale), 120.00, '2027-01-15');

		$this->setClock('2028-01-05 10:00:00');
		$this->forgetDates();

		$eStructure = $this->getStructureAccounting();
		$eFinancialYear = $this->getFinancialYear2027();
		$cAccount = \account\AccountLib::deferred($eStructure, $eFinancialYear);
		$candidates = array_values(array_map(
			fn(array $candidate) => ['isChecked' => TRUE] + $candidate,
			array_filter(\financialYear\ClosingAccrualLib::getCandidates($eStructure, $eFinancialYear, $cAccount), fn(array $candidate) => ($candidate['eSale']['id'] ?? NULL) === $eSaleCreditNote['id']),
		));

		$check = \financialYear\ReconciliationLib::CHECK_ACCRUAL;
		\financialYear\ClosingAccrualLib::writeEntry($eFinancialYear, \financialYear\ReconciliationLib::getEntryHolder($eFinancialYear, $check, $check), $candidates, \financialYear\ClosingAccrualLib::getEntryLines($candidates, $cAccount, $eFinancialYear), 'Créances du décor');

		$this->assertEquals([$eSaleCreditNote['id'] => -48.00], $this->getCandidates2027([$eSale, $eSaleCreditNote]), 'la clôture de 2027 relue');

		$eFinancialYear2028 = $this->createFinancialYear2028($eFinancialYear);
		$this->assertEquals([], $this->getCandidates($eFinancialYear2028, [$eSale, $eSaleCreditNote]), '2028, constaté et gardé à l\'ouverture');

		$hash = \financialYear\ReconciliationLib::getEntryHash(\financialYear\ReconciliationLib::getByCheck($eFinancialYear, $check));

		foreach(\financialYear\OpeningLib::getReversableData($eFinancialYear, $eFinancialYear2028, \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED))[1] as $cOperation) {
			\financialYear\OpeningReversalLib::create($cOperation->find(fn(\journal\Operation $eOperation) => $eOperation['eOperationReversed']['hash'] === $hash));
		}

		$this->assertEquals([$eSaleCreditNote['id'] => -48.00], $this->getCandidates($eFinancialYear2028, [$eSale, $eSaleCreditNote]), '2028, constaté puis extourné');

	}

	/**
	 * Copiée par « Dupliquer », une vente désigne aussi celle d'origine : elle ne la corrige pas et garde sa livraison.
	 * Bug nommé : la copie prend la date de la facture de l'autre, et son produit entre un mois trop tard.
	 */
	public function testDuplicatedSaleKeepsItsDate(): void {

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-10-20']);
		$eSaleCopy = $this->createSaleDelivered();
		$this->updateSale($eSaleCopy, ['duplicateOf' => $eSale]);
		$this->setClock('2026-12-05 10:00:00');
		$this->createInvoice($eSale);

		$this->importMonth('2026-11');
		$this->assertImported($eSaleCopy, '2026-11-28', self::SALE, 'la copie');

	}

	/**
	 * L'avoir de décembre et sa vente, chacun sa facture en janvier : la facture de l'avoir le date, comme celle de la vente.
	 * Bug nommé : l'avoir est constaté deux fois, par sa facture et par sa vente.
	 */
	public function testInvoicedCreditNoteAtTheClosing(): void {

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20');
		$this->setClock('2027-01-10 10:00:00');
		$this->createInvoice($eSale);
		$this->createInvoice($eSaleCreditNote);
		$this->forgetDates();

		$eStructure = $this->getStructureAccounting();
		$eFinancialYear = $this->getFinancialYear2026();
		$candidates = array_filter(
			\financialYear\ClosingAccrualLib::getCandidates($eStructure, $eFinancialYear, \account\AccountLib::deferred($eStructure, $eFinancialYear)),
			fn(array $candidate) => in_array($candidate['eSale']['id'] ?? NULL, [$eSale['id'], $eSaleCreditNote['id']], TRUE)
		);

		$this->assertEquals([120.00, -120.00], array_column($candidates, 'amountIncludingVat'), 'une fois chacun');

	}

	/**
	 * L'acompte versé sur la facture est au 4191, comme celui de la vente (`testSettlementWithoutTheProduct()`). La facture
	 * a deux ventes : le règlement de celle qui n'en a qu'une désigne aussi la vente.
	 * Bug nommé : l'avoir d'une vente annulée entre, et retire 100,00 d'un produit jamais écrit.
	 */
	public function testInvoiceSettlementWithoutTheProduct(): void {

		$this->setClock('2027-01-10 10:00:00');
		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2027-01-10']);
		$eInvoice = $this->createInvoiceOfSales([$eSale, $this->createSaleDelivered(properties: ['deliveredAt' => '2027-01-10'])]);

		$this->setClock('2026-12-15 10:00:00');
		$ePayment = $this->payInvoice($eInvoice, 50.00, '2026-12-15');
		$this->importMonth('2026-12', 'invoice');

		$hash = \payment\PaymentLib::getById($ePayment['id'])['accountingHash'];
		$this->assertDiffer(NULL, $hash, 'décor : l\'acompte est entré');
		$this->assertEquals([$hash], FecLib::getAdvanceHashes([$hash]), 'décor : un acompte');

		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2027-01-20');
		$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::CANCELED]);
		$this->assertEquals([], $this->getProposed('2027-01', [$eSaleCreditNote]), 'l\'acompte importé, la vente annulée');

	}

	/**
	 * Un remboursement noté sans être payé n'a rien rendu.
	 * Bug nommé : l'avoir d'une vente annulée entre, sans argent rendu.
	 */
	public function testRefundNotPaid(): void {

		$eSale = $this->createSaleDelivered();
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-11-29');
		$ePayment = $this->createPayment($eSaleCreditNote, -120.00, $this->getMethodTransfer());
		$this->updateSale($eSale, ['preparationStatus' => \selling\Sale::CANCELED]);
		$this->assertEquals([$eSaleCreditNote['id']], $this->getProposed('2026-11', [$eSaleCreditNote]), 'témoin : payé');

		\payment\Payment::model()->update($ePayment, ['status' => \payment\Payment::NOT_PAID, 'paidAt' => NULL]);
		$this->assertEquals([], $this->getProposed('2026-11', [$eSaleCreditNote]), 'pas payé');

	}

	/**
	 * L'avoir de janvier d'une vente de décembre retire son produit en janvier.
	 * Bug nommé : la clôture le constate avec la vente, et 2026 perd un produit rendu en 2027.
	 */
	public function testClosingWithCreditNoteOfTheNextYear(): void {

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2027-01-05');
		$this->setClock('2027-01-10 10:00:00');
		$this->createInvoice($eSale);

		$this->assertEquals([$eSale['id'] => 120.00], $this->getCandidates($this->getFinancialYear2026(), [$eSale, $eSaleCreditNote]), 'la vente seule');

	}

	/**
	 * La vente et son avoir de décembre 2026, à l'engagement et oubliés à l'import : ils sont à 2026.
	 * Bug nommé : la clôture de 2027, en trésorerie, constate l'avoir, et retire à 2027 un produit de 2026.
	 */
	public function testClosingOnCashWithPairOfThePreviousYear(): void {

		$this->setClock('2027-01-05 10:00:00');
		$this->setAccountingType(\financialYear\FinancialYear::CASH);

		$this->setClock('2026-12-02 10:00:00');
		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20');

		// Livré avant sa vente, l'avoir a la date de celle-ci, qui est à 2026 aussi
		$eSaleAfter = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$eSaleCreditNoteBefore = $this->createCreditNoteAt($eSaleAfter, '2026-12-05');

		$this->setClock('2027-06-10 10:00:00');
		$this->assertEquals([], $this->getCandidates2027([$eSale, $eSaleCreditNote]), 'aucun des deux');
		$this->assertEquals([], $this->getCandidates2027([$eSaleAfter, $eSaleCreditNoteBefore]), 'ni l\'avoir livré avant sa vente');

	}

	/**
	 * Constaté fin 2026 et gardé à l'ouverture de 2027, l'avoir est resté dans les comptes, que l'ouverture de 2026 ait
	 * extourné une autre créance ou non.
	 * Bug nommé : une extourne d'une autre année le fait revenir, et il est constaté deux fois.
	 */
	public function testClosingOnCashKeptAfterAnOlderReversal(): void {

		$this->setYear2025(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL);
		\financialYear\FinancialYear::model()
			->whereStartDate('2025-01-01')
			->update(['status' => \financialYear\FinancialYear::OPEN]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->setClock('2027-01-05 10:00:00');
		$this->setAccountingType(\financialYear\FinancialYear::CASH);

		$this->setClock('2025-12-02 10:00:00');
		$eSaleOther = $this->createSaleDelivered(properties: ['deliveredAt' => '2025-12-10']);
		$this->setClock('2026-01-10 10:00:00');
		$this->createInvoice($eSaleOther);

		$eFinancialYear2025 = \financialYear\FinancialYearLib::getFinancialYearForDate('2025-12-31', \financialYear\FinancialYearLib::getAll());
		$hash = $this->writeAccrued($eFinancialYear2025, [$eSaleOther]);
		$reversed = 0;

		foreach(\financialYear\OpeningLib::getReversableData($eFinancialYear2025, $this->getFinancialYear2026(), \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED))[1] as $cOperation) {
			$cOperation = $cOperation->find(fn(\journal\Operation $eOperation) => $eOperation['eOperationReversed']['hash'] === $hash);
			$reversed += $cOperation->count();
			\financialYear\OpeningReversalLib::create($cOperation);
		}

		$this->assertTrue($reversed > 0, 'décor : l\'ouverture de 2026 extourne l\'autre créance');

		$this->setClock('2026-12-02 10:00:00');
		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20', 48.00);
		$this->setClock('2027-01-10 10:00:00');
		$this->createInvoice($eSale);
		$this->writeAccrued($this->getFinancialYear2026(), [$eSale, $eSaleCreditNote]);

		$this->assertEquals([], $this->getCandidates2027([$eSale, $eSaleCreditNote]), 'gardé à l\'ouverture de 2027');

	}

	/**
	 * Constaté fin 2025 et gardé à l'ouverture de 2026, l'avoir est resté dans les comptes, même quand l'ouverture de 2027
	 * extourne une autre créance. Sa vente, livrée en 2025, n'est facturée qu'en 2027.
	 * Bug nommé : l'extourne de 2027 le fait revenir, et il est constaté deux fois.
	 */
	public function testClosingOnCashKeptBeforeANewerReversal(): void {

		$this->setYear2025(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL);
		\financialYear\FinancialYear::model()
			->whereStartDate('2025-01-01')
			->update(['status' => \financialYear\FinancialYear::OPEN]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->setClock('2027-01-05 10:00:00');
		$this->setAccountingType(\financialYear\FinancialYear::CASH);

		$this->setClock('2025-12-02 10:00:00');
		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2025-12-10']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2025-12-20', 48.00);
		$this->setClock('2026-12-02 10:00:00');
		$eSaleOther = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$this->setClock('2027-01-10 10:00:00');
		$this->createInvoice($eSale);
		$this->createInvoice($eSaleOther);

		$this->writeAccrued(\financialYear\FinancialYearLib::getFinancialYearForDate('2025-12-31', \financialYear\FinancialYearLib::getAll()), [$eSale, $eSaleCreditNote]);
		$this->writeAccrued($this->getFinancialYear2026(), [$eSaleOther]);

		$this->assertTrue($this->reverseAccrued($this->getFinancialYear2026(), $this->getFinancialYear2027()) > 0, 'décor : l\'ouverture de 2027 extourne l\'autre créance');
		$this->assertEquals([], $this->getCandidates2027([$eSale, $eSaleCreditNote]), 'gardé à l\'ouverture de 2026');

	}

	/**
	 * L'avoir de 48,00 constaté avec sa vente à la clôture de 2026 à l'engagement, 2027 en trésorerie.
	 * Bug nommé : encore dû fin 2027, il arrive décoché, et l'extourne laisse 40,00 de produit de trop en 2027.
	 */
	public function testAccrualThenCashNeverRefunded(): void {

		$this->assertAccrualThenCash([-60.00, 0.00], -48.00, [100.00, 20.00], ['-48.00' => TRUE], function(\selling\Sale $eSaleCreditNote, \selling\Invoice $eInvoice): void {
			$this->payInvoice($eInvoice, 120.00, '2027-01-15');
		});

	}

	/** Bug nommé : remboursé après la facture, l'avoir est retiré du produit de 2027 et constaté encore. */
	public function testAccrualThenCashRefunded(): void {

		$this->assertAccrualThenCash([-60.00, 0.00], 0.00, [60.00, 12.00], [], function(\selling\Sale $eSaleCreditNote, \selling\Invoice $eInvoice): void {
			$this->payInvoice($eInvoice, 120.00, '2027-01-15');
			$this->refund($eSaleCreditNote, '2027-02-10');
		});

	}

	/** Bug nommé : remboursé avant que la facture soit payée, l'avoir attend une vente qui n'est pas entrée. */
	public function testAccrualThenCashRefundedFirst(): void {

		$this->assertAccrualThenCash([-60.00, 0.00], 0.00, [60.00, 12.00], [], function(\selling\Sale $eSaleCreditNote, \selling\Invoice $eInvoice): void {
			$this->refund($eSaleCreditNote, '2027-01-12');
			$this->payInvoice($eInvoice, 120.00, '2027-02-15');
		});

	}

	/** Bug nommé : le client paie 72,00, et les 48,00 qui restent à la facture n'arrivent pas cochés avec l'avoir. */
	public function testAccrualThenCashNetSettlement(): void {

		$this->assertAccrualThenCash([-60.00, 0.00], 0.00, [60.00, 12.00], ['-48.00' => TRUE, '48.00' => TRUE], function(\selling\Sale $eSaleCreditNote, \selling\Invoice $eInvoice): void {
			$this->payInvoice($eInvoice, 72.00, '2027-01-15');
		});

	}

	/** Bug nommé : l'avoir arrive coché sans les 60,00 encore dus de sa vente. Le client doit 12,00. */
	public function testAccrualThenCashPartialSettlement(): void {

		$this->assertAccrualThenCash([-60.00, 0.00], 12.00, [50.00, 10.00], ['-48.00' => TRUE, '60.00' => TRUE], function(\selling\Sale $eSaleCreditNote, \selling\Invoice $eInvoice): void {
			$this->payInvoice($eInvoice, 60.00, '2027-01-15');
		});

	}

	/** La facture passée par la plateforme est la pièce proposée. Bug nommé : elle n'est pas reconnue pour celle de la vente, et l'avoir arrive coché seul. */
	public function testAccrualThenCashElectronicInvoice(): void {

		$this->assertAccrualThenCash([-60.00, 0.00], 72.00, [0.00, 0.00], ['-48.00' => TRUE, '120.00' => TRUE], function(\selling\Sale $eSaleCreditNote, \selling\Invoice $eInvoice): void {

			// Sans build() : l'acheteur d'une facture électronique vient de la plateforme, jamais d'un formulaire
			\invoicing\Invoicing::model()->update($this->createInvoicing($eInvoice), ['buyer' => \thirdParty\ThirdPartyLib::getOrCreateByCustomer($this->getCustomer())]);

		});

	}

	/** Bug nommé : l'avoir déduit de la facture de sa vente est constaté encore fin 2027. */
	public function testAccrualThenCashOnTheSameInvoice(): void {

		$this->assertAccrualThenCash([-60.00, 0.00], 0.00, [60.00, 12.00], [], function(\selling\Sale $eSaleCreditNote, \selling\Invoice $eInvoice): void {
			$this->payInvoice($eInvoice, 72.00, '2027-01-15');
		}, isInvoicedTogether: TRUE);

	}

	/** Bug nommé : l'avoir déduit de la facture d'une autre vente, de 200,00 hors taxe, est constaté encore fin 2027. */
	public function testAccrualThenCashOnAnotherInvoice(): void {

		$this->assertAccrualThenCash([-60.00, -200.00], 0.00, [260.00, 52.00], [], function(\selling\Sale $eSaleCreditNote, \selling\Invoice $eInvoice): void {

			$this->payInvoice($eInvoice, 120.00, '2027-01-15');

			$this->setClock('2027-02-05 10:00:00');
			$eSaleOther = $this->createSaleDelivered([[240.00, 20.0]], ['deliveredAt' => '2027-02-05']);
			$this->updateSale($eSaleOther, ['customer' => $eSaleCreditNote['customer']]);
			$this->payInvoice($this->createInvoiceOfSales([$eSaleOther, $eSaleCreditNote]), 192.00, '2027-02-15');

		});

	}

	/** Bug nommé : l'avoir du montant entier n'est pas constaté avec sa vente, et 100,00 de produit manquent en 2027. */
	public function testAccrualThenCashWholeCreditNote(): void {

		$this->assertAccrualThenCash([0.00, 0.00], 0.00, [0.00, 0.00], ['-120.00' => TRUE, '120.00' => TRUE], function(): void {}, amount: 120.00);

	}

	/** Bug nommé : l'avoir à 20 % retire aussi le produit à 5,5 %. */
	public function testAccrualThenCashTwoRates(): void {

		$this->assertAccrualThenCash([-160.00, 0.00], 0.00, [60.00, 12.00, 100.00, 5.50], [], function(\selling\Sale $eSaleCreditNote, \selling\Invoice $eInvoice): void {
			$this->payInvoice($eInvoice, 225.50, '2027-01-15');
			$this->refund($eSaleCreditNote, '2027-02-10');
		}, items: [[120.00, 20.0], [105.50, 5.5]]);

	}

	/** Deux exercices d'avril à mars. Bug nommé : l'extourne est cherchée au 1er janvier, et l'avoir arrive décoché. */
	public function testAccrualThenCashShiftedYear(): void {

		foreach(['2027', '2026'] as $year) {
			\financialYear\FinancialYear::model()
				->whereStartDate($year.'-01-01')
				->update(['startDate' => $year.'-04-01', 'endDate' => ($year + 1).'-03-31']);
		}

		$this->assertAccrualThenCash([-60.00, 0.00], -48.00, [100.00, 20.00], ['-48.00' => TRUE], function(\selling\Sale $eSaleCreditNote, \selling\Invoice $eInvoice): void {
			$this->payInvoice($eInvoice, 120.00, '2027-04-15');
		}, delay: '3 MONTH');

	}

	/**
	 * L'avoir constaté à la clôture de 2026 et la vente laissée décochée, tous deux encore dus fin 2027.
	 * Bug nommé : l'avoir arrive coché seul, et retire le produit d'une vente que rien ne constate.
	 */
	public function testAccrualThenCashCreditNoteAlone(): void {

		$this->assertAccrualThenCash([40.00, -40.00], 0.00, [0.00, 0.00], ['-48.00' => FALSE, '120.00' => FALSE], function(): void {}, isSaleChecked: FALSE);

	}

	/**
	 * Engagement les deux années, janvier 2027 importé avant la clôture de 2026, la CA3 de janvier encore à déposer.
	 * Bug nommé : l'avoir, déjà en comptabilité, n'est plus constaté avec sa vente, et 2026 garde 40,00 de produit rendus.
	 */
	public function testAccrualYearsImportedBeforeTheClosing(): void {
		$this->playAccrualYears(FALSE);
	}

	/** Bug nommé : la CA3 de janvier déposée, la constatation change ce qu'elle a déclaré. */
	public function testAccrualYearsDeclaredBeforeTheClosing(): void {
		$this->playAccrualYears(TRUE);
	}

	private function playAccrualYears(bool $isDeclared): void {

		\financialYear\FinancialYear::model()
			->whereStartDate('IN', ['2026-01-01', '2027-01-01'])
			->update(['vatSystem' => \financialYear\FinancialYear::REEL_NORMAL, 'vatFrequency' => \financialYear\FinancialYear::MONTHLY]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20', 48.00);
		$this->setClock('2027-01-10 10:00:00');
		$this->payInvoice($this->createInvoice($eSale), 120.00, '2027-01-15');
		$this->refund($eSaleCreditNote, '2027-01-20');

		$this->importMonth('2026-12');
		$this->importMonth('2027-01', 'invoice');
		$this->importMonth('2027-01');

		$this->assertDiffer(NULL, $this->readSale($eSaleCreditNote)['accountingHash'], 'décor : l\'avoir est entré en janvier');
		$this->assertEquals([60.00, 12.00], $this->getSalesDeclared('2027-01'), 'la CA3 de janvier avant la clôture');

		if($isDeclared) {
			$this->depositMonth('2027-01');
		}

		$eFinancialYear = $this->getFinancialYear2026();
		$eFinancialYearNext = $this->getFinancialYear2027();

		$this->assertEquals(['-48.00' => TRUE, '120.00' => TRUE], $this->closeWithDefaults($eFinancialYear, new \selling\Sale()), 'les pièces proposées fin 2026');
		$this->assertTrue($this->reverseAccrued($eFinancialYear, $eFinancialYearNext) > 0, 'décor : l\'ouverture extourne la constatation');

		$this->importMonth('2027-01', 'invoice');
		$this->importMonth('2027-01');
		$this->importMonth('2027-02');

		$this->assertEquals(['4181' => 72.00, '44587' => -12.00, '707' => -60.00], $this->sumByAccount('2026-01-01', '2026-12-31'), 'en 2026, la vente moins l\'avoir');
		$this->assertEquals(['4181' => -72.00, '44571' => -12.00, '44587' => 12.00, '512' => 72.00], $this->sumByAccount('2027-01-01', '2027-12-31'), 'en 2027, l\'argent et la taxe');
		$this->assertEquals([60.00, 12.00], $this->getSalesDeclared('2027-01'), 'la CA3 de janvier, inchangée');
		$this->assertEquals([0.00, 0.00], $this->getSalesDeclared('2026-12'), 'rien en décembre');
		$this->assertEquals([0.00, 0.00], $this->getSalesDeclared('2027-02'), 'rien en février');

	}

	/**
	 * Des avoirs qui ne corrigent pas une vente constatée fin 2026 : celle de décembre est importée et payée, et l'autre est de janvier.
	 * Bug nommé : l'avoir importé en janvier est constaté quand même, et 2026 perd un produit qu'il n'a pas rendu.
	 */
	public function testClosingWithoutTheSaleOfTheCreditNote(): void {

		$this->setClock('2026-12-10 10:00:00');
		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$this->createSettlementReconciled($eSale, 120.00, $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor'));
		$this->importMonth('2026-12');
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2027-01-05', 48.00);

		$this->setClock('2026-12-10 10:00:00');
		$eSaleNext = $this->createSaleDelivered(properties: ['deliveredAt' => '2027-01-10']);
		$eSaleCreditNoteNext = $this->createCreditNoteAt($eSaleNext, '2026-12-20', 48.00);

		// Une vente constatée : sans elle, la clôture ne cherche aucun avoir
		$eSaleOther = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$this->setClock('2027-01-10 10:00:00');
		$this->createInvoice($eSaleOther);

		$this->importMonth('2027-01', 'invoice');
		$this->importMonth('2027-01');

		$this->assertImported($eSaleCreditNote, '2027-01-05', ['411' => -48.00, '70' => 40.00, '445' => 8.00], 'l\'avoir de la vente payée');
		$this->assertImported($eSaleCreditNoteNext, '2027-01-10', ['411' => -48.00, '70' => 40.00, '445' => 8.00], 'l\'avoir de la vente de janvier');
		$this->assertEquals([$eSaleOther['id'] => 120.00], $this->getCandidates($this->getFinancialYear2026(), [$eSale, $eSaleCreditNote, $eSaleNext, $eSaleCreditNoteNext, $eSaleOther]), 'la vente facturée en janvier, seule');

	}

	/** Bug nommé : l'avoir laissé décoché à la clôture de 2026 arrive coché fin 2027, contre le choix de la structure. */
	public function testAccrualThenCashCreditNoteLeftOut(): void {

		$this->assertAccrualThenCash([-100.00, 0.00], 0.00, [100.00, 20.00], ['-48.00' => FALSE], function(\selling\Sale $eSaleCreditNote, \selling\Invoice $eInvoice): void {
			$this->payInvoice($eInvoice, 120.00, '2027-01-15');
		}, isCreditNoteChecked: FALSE);

	}

	/**
	 * L'acompte de décembre d'une vente de janvier est au 4191, sans produit : l'avoir de décembre attend la vente.
	 * Bug nommé : l'acompte date l'avoir, qui retire en décembre 100,00 d'un produit de janvier.
	 */
	public function testDepositDoesNotDateTheCreditNote(): void {

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2027-01-10']);
		$this->setClock('2026-12-15 10:00:00');
		$ePayment = $this->createSettlementImported($eSale, 50.00);
		$this->assertEquals([$ePayment['accountingHash']], FecLib::getAdvanceHashes([$ePayment['accountingHash']]), 'décor : un acompte');

		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-10');

		$this->assertEquals([], $this->getProposed('2026-12', [$eSaleCreditNote]), 'l\'avoir attend en décembre');
		$this->assertEquals([$eSaleCreditNote['id']], $this->getProposed('2027-01', [$eSaleCreditNote]), 'il entre en janvier, avec la vente');

	}

	/** La facture de la seule vente constatée fin 2026 est dite constatée. Bug nommé : la mention disparaît de toutes les factures. */
	public function testAccrualThenCashInvoiceAccrued(): void {
		$this->playInvoiceAccrued(isStraddling: FALSE);
	}

	/** Bug nommé : 240,00 de janvier 2027 sont dits constatés à la clôture de 2026, sur la facture qui les réunit à une vente de décembre. */
	public function testAccrualThenCashInvoiceOfTwoYears(): void {
		$this->playInvoiceAccrued(isStraddling: TRUE);
	}

	private function playInvoiceAccrued(bool $isStraddling): void {

		\financialYear\FinancialYear::model()
			->whereStartDate('2027-01-01')
			->update(['accountingType' => \financialYear\FinancialYear::CASH]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20', 48.00);

		$this->setClock('2027-01-10 10:00:00');
		$eInvoice = $this->createInvoiceOfSales($isStraddling ? [$eSale, $this->createSaleDelivered([[240.00, 20.0]], ['deliveredAt' => '2027-01-08'])] : [$eSale]);

		$this->closeWithDefaults($this->getFinancialYear2026(), new \selling\Sale());
		$this->reverseAccrued($this->getFinancialYear2026(), $this->getFinancialYear2027());

		$this->setClock('2027-12-31 10:00:00');
		$this->forgetDates();

		$eStructure = $this->getStructureAccounting();
		$previous = [];

		foreach(\financialYear\ClosingAccrualLib::getCandidates($eStructure, $this->getFinancialYear2027(), \account\AccountLib::deferred($eStructure, $this->getFinancialYear2027())) as $candidate) {
			$previous[$candidate['source'].' '.$candidate['id']] = [$candidate['isChecked'], $candidate['isPreviousAccrued']];
		}

		$this->assertEquals([TRUE, $isStraddling === FALSE], $previous[\financialYear\ClosingAccrualLib::SOURCE_INVOICE.' '.$eInvoice['id']], 'la facture, cochée, puis dite constatée');
		$this->assertEquals([TRUE, TRUE], $previous[\financialYear\ClosingAccrualLib::SOURCE_SALE.' '.$eSaleCreditNote['id']], 'l\'avoir, coché et dit constaté');

		$this->closeWithDefaults($this->getFinancialYear2027(), new \selling\Sale());

		$this->assertEquals([-60.00, $isStraddling ? -200.00 : 0.00], array_map(fn(string $year): float => $this->sumByClass($this->getOperations($year.'-01-01', $year.'-12-31', $this->operationLast))['70'], ['2026', '2027']), 'le produit de 2026, puis celui de 2027');

	}

	/**
	 * Vente du 10/12, avoir du 20/12, facture du 10/01, puis les règlements donnés. Les mois s'importent une fois échus,
	 * la clôture de 2026 à l'engagement est écrite et extournée, puis celle de 2027 en trésorerie, avec leurs cases d'arrivée.
	 *
	 * @param array $products Débit moins crédit au 70, en 2026 puis en 2027
	 * @param float $due Ce que le client doit fin 2027, négatif quand la structure le lui doit
	 * @param array $vat Base et taxe déclarées en 2027, au taux normal puis au taux réduit
	 * @param array $checked La case des pièces proposées à la clôture de 2027, par montant
	 * @param \Closure $settle Reçoit l'avoir et la facture
	 */
	private function assertAccrualThenCash(array $products, float $due, array $vat, array $checked, \Closure $settle, array $items = [[120.00, 20.0]], float $amount = 48.00, bool $isInvoicedTogether = FALSE, bool $isSaleChecked = TRUE, bool $isCreditNoteChecked = TRUE, string $delay = '0 MONTH'): void {

		$getDate = fn(string $date): string => date('Y-m-d', strtotime($date.' + '.$delay));

		\financialYear\FinancialYear::model()
			->whereStartDate('IN', ['2026-01-01', '2027-01-01', '2026-04-01', '2027-04-01'])
			->update(['vatSystem' => \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, 'vatFrequency' => \financialYear\FinancialYear::ANNUALLY, 'vatOptionFinancialYear' => TRUE]);

		\financialYear\FinancialYear::model()
			->whereStartDate('IN', ['2027-01-01', '2027-04-01'])
			->update(['accountingType' => \financialYear\FinancialYear::CASH]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$eSale = $this->createSaleDelivered($items, ['deliveredAt' => $getDate('2026-12-10')]);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, $getDate('2026-12-20'), $amount);

		$this->setClock($getDate('2027-01-10').' 10:00:00');
		$settle($eSaleCreditNote, $this->createInvoiceOfSales($isInvoicedTogether ? [$eSale, $eSaleCreditNote] : [$eSale]));

		foreach(['2026-12-01', '2027-01-01', '2027-02-01'] as $date) {
			$this->importMonth(substr($getDate($date), 0, 7), 'invoice');
			$this->importMonth(substr($getDate($date), 0, 7));
		}

		$eFinancialYear = $this->getFinancialYear2026();
		$eFinancialYearNext = $this->getFinancialYear2027();

		$this->closeWithDefaults($eFinancialYear, $isSaleChecked ? ($isCreditNoteChecked ? new \selling\Sale() : $eSaleCreditNote) : $eSale);

		$this->reverseAccrued($eFinancialYear, $eFinancialYearNext);

		$this->setClock($eFinancialYearNext['endDate'].' 10:00:00');

		$this->assertEquals($checked, $this->closeWithDefaults($eFinancialYearNext, new \selling\Sale()), 'les pièces proposées fin 2027');

		$balances = array_map(fn(\financialYear\FinancialYear $e): array => $this->sumByAccount($e['startDate'], $e['endDate']), [$eFinancialYear, $eFinancialYearNext]);
		$sum = fn(array $balances, string $class): float => round(array_sum(array_filter($balances, fn(int|string $account) => str_starts_with((string)$account, $class), ARRAY_FILTER_USE_KEY)), 2) + 0.0;

		$this->assertEquals($products, array_map(fn(array $balances) => $sum($balances, '70'), $balances), 'le produit de 2026, puis celui de 2027');
		$this->assertEquals($due, $sum($balances[0], '41') + $sum($balances[1], '41'), 'le solde du client');

		$search = \vat\VatLib::getSearchForPeriod($eFinancialYearNext['startDate'], $eFinancialYearNext['endDate']);
		$data = \vat\VatLib::getVatDataDeclaration($this->getStructureAccounting(), $eFinancialYearNext, $search, 2);
		$boxes = array_slice(['0207-base', '0207', '0105-base', '0105'], 0, count($vat));

		$this->assertEquals($vat, array_map(fn(string $box) => (float)($data[$box] ?? 0.0), $boxes), 'la base et la taxe déclarées en 2027');

	}

	/** L'extourne de la constatation d'un exercice à l'ouverture du suivant, et son nombre de lignes. */
	private function reverseAccrued(\financialYear\FinancialYear $eFinancialYear, \financialYear\FinancialYear $eFinancialYearNext): int {

		$hash = \financialYear\ReconciliationLib::getEntryHash(\financialYear\ReconciliationLib::getByCheck($eFinancialYear, \financialYear\ReconciliationLib::CHECK_ACCRUAL));

		$reversed = 0;

		foreach(\financialYear\OpeningLib::getReversableData($eFinancialYear, $eFinancialYearNext, \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED))[1] as $cOperation) {

			$cOperationAccrued = $cOperation->find(fn(\journal\Operation $eOperation) => $eOperation['eOperationReversed']['hash'] === $hash);

			$reversed += $cOperationAccrued->count();

			if($cOperationAccrued->notEmpty()) {
				\financialYear\OpeningReversalLib::create($cOperationAccrued);
			}

		}

		return $reversed;

	}

	/**
	 * L'écriture de clôture avec les cases d'arrivée, une vente décochée au besoin, puis l'exercice clos.
	 *
	 * @return array La case des pièces proposées, par montant toutes taxes comprises
	 */
	private function closeWithDefaults(\financialYear\FinancialYear $eFinancialYear, \selling\Sale $eSaleUnchecked): array {

		$this->forgetDates();

		$eStructure = $this->getStructureAccounting();
		$cAccount = \account\AccountLib::deferred($eStructure, $eFinancialYear);
		$checked = [];
		$candidates = [];

		foreach(\financialYear\ClosingAccrualLib::getCandidates($eStructure, $eFinancialYear, $cAccount) as $candidate) {

			$checked[sprintf('%.2f', $candidate['amountIncludingVat'])] = $candidate['isChecked'];

			if($candidate['isChecked'] and ($eSaleUnchecked->empty() or $candidate['eSale']->is($eSaleUnchecked) === FALSE)) {
				$candidates[] = $candidate;
			}

		}

		if($candidates !== []) {
			$check = \financialYear\ReconciliationLib::CHECK_ACCRUAL;
			\financialYear\ClosingAccrualLib::writeEntry($eFinancialYear, \financialYear\ReconciliationLib::getEntryHolder($eFinancialYear, $check, $check), $candidates, \financialYear\ClosingAccrualLib::getEntryLines($candidates, $cAccount, $eFinancialYear), 'Créances du décor');
		}

		\financialYear\FinancialYear::model()
			->whereId($eFinancialYear)
			->update(['status' => \financialYear\FinancialYear::CLOSE]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		ksort($checked, SORT_STRING);

		return $checked;

	}

	/** Les ventes à 20 % que compte la déclaration du mois : base et taxe. */
	private function getSalesDeclared(string $month): array {

		$sales = \vat\VatLib::getForCheck($this->getStructureAccounting(), \vat\VatLib::getSearchForPeriod($month.'-01', date('Y-m-t', strtotime($month.'-01'))))['sales']['20'] ?? [];

		return [round($sales['amount'] ?? 0.0, 2), round($sales['tax'] ?? 0.0, 2)];

	}

	/** La CA3 du mois, déposée le 5 du suivant. */
	private function depositMonth(string $month): void {

		$from = $month.'-01';
		$to = date('Y-m-t', strtotime($from));
		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate($to, \financialYear\FinancialYearLib::getAll());

		$this->setClock(date('Y-m-05', strtotime($to.' + 1 DAY')).' 10:00:00');
		$this->setAdminOnline();

		// Sans build() : le cas regarde ce que le dépôt fige, pas le formulaire
		$eDeclaration = new \vat\Declaration([
			'from' => $from,
			'to' => $to,
			'limit' => date('Y-m-19', strtotime($to.' + 1 DAY')),
			'status' => \vat\Declaration::DRAFT,
			'cerfa' => \vat\Declaration::CA3,
			'cerfaYear' => (int)substr($from, 0, 4),
			'financialYear' => $eFinancialYear,
			'data' => [],
			'collectedData' => \vat\DeclarationPurchaseLib::getCollectedTaken($this->getStructureAccounting(), $eFinancialYear, \vat\VatLib::getSearchForPeriod($from, $to)),
		]);

		\vat\DeclarationLib::create($eDeclaration);
		\vat\DeclarationLib::declare($eDeclaration);

	}

	private function refund(\selling\Sale $eSaleCreditNote, string $date): void {

		$this->setClock($date.' 10:00:00');
		$this->createSettlementReconciled($eSaleCreditNote, -48.00, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -48.00, 'Virement du décor'));

	}

	/** L'écriture de clôture de ces ventes, toutes cochées, et son empreinte. */
	private function writeAccrued(\financialYear\FinancialYear $eFinancialYear, array $sales): string {

		$this->forgetDates();

		$eStructure = $this->getStructureAccounting();
		$cAccount = \account\AccountLib::deferred($eStructure, $eFinancialYear);
		$ids = array_map(fn(\selling\Sale $eSale) => $eSale['id'], $sales);

		$candidates = array_values(array_map(
			fn(array $candidate) => ['isChecked' => TRUE] + $candidate,
			array_filter(\financialYear\ClosingAccrualLib::getCandidates($eStructure, $eFinancialYear, $cAccount), fn(array $candidate) => in_array($candidate['eSale']['id'] ?? NULL, $ids, TRUE)),
		));

		$this->assertEquals(count($sales), count($candidates), 'décor : les pièces constatées');

		$check = \financialYear\ReconciliationLib::CHECK_ACCRUAL;
		\financialYear\ClosingAccrualLib::writeEntry($eFinancialYear, \financialYear\ReconciliationLib::getEntryHolder($eFinancialYear, $check, $check), $candidates, \financialYear\ClosingAccrualLib::getEntryLines($candidates, $cAccount, $eFinancialYear), 'Créances du décor');

		return \financialYear\ReconciliationLib::getEntryHash(\financialYear\ReconciliationLib::getByCheck($eFinancialYear, $check));

	}

	/** L'exercice 2027 clos et le suivant ouvert, dans la même tenue. */
	private function createFinancialYear2028(\financialYear\FinancialYear $eFinancialYear): \financialYear\FinancialYear {

		\financialYear\FinancialYear::model()
			->whereId($eFinancialYear)
			->update(['status' => \financialYear\FinancialYear::CLOSE]);

		$eFinancialYearNext = \financialYear\FinancialYear::model()
			->select(\financialYear\FinancialYear::model()->getProperties())
			->whereId($eFinancialYear)
			->get();

		unset($eFinancialYearNext['id']);
		$eFinancialYearNext->merge([
			'startDate' => '2028-01-01',
			'endDate' => '2028-12-31',
			'status' => \financialYear\FinancialYear::OPEN,
			'openDate' => NULL,
			'closeDate' => NULL,
			'hasOpeningBalance' => FALSE,
		]);

		\financialYear\FinancialYear::model()->insert($eFinancialYearNext);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);
		\account\AccountLib::duplicateForFinancialYear($eFinancialYearNext);

		$this->setClock('2029-01-05 10:00:00');

		return \financialYear\FinancialYearLib::getFinancialYearForDate('2028-12-31', \financialYear\FinancialYearLib::getAll());

	}

	/** La vente et son avoir de décembre, à la clôture de 2026 en trésorerie, close avec les pièces cochées. */
	private function closeOnCash(bool $isCreditNoteChecked): array {

		$this->setClock('2026-12-20 10:00:00');
		$this->setAccountingType(\financialYear\FinancialYear::CASH);

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20');

		$eStructure = $this->getStructureAccounting();
		$eFinancialYear = $this->getFinancialYear2026();
		$cAccount = \account\AccountLib::deferred($eStructure, $eFinancialYear);

		$checked = [$eSale['id'] => TRUE, $eSaleCreditNote['id'] => $isCreditNoteChecked];

		$candidates = [];

		foreach(\financialYear\ClosingAccrualLib::getCandidates($eStructure, $eFinancialYear, $cAccount) as $candidate) {
			if($checked[$candidate['eSale']['id'] ?? NULL] ?? FALSE) {
				$candidates[] = ['isChecked' => TRUE] + $candidate;
			}
		}

		$this->assertEquals($isCreditNoteChecked ? 2 : 1, count($candidates), 'décor : les pièces constatées');

		$check = \financialYear\ReconciliationLib::CHECK_ACCRUAL;

		\financialYear\ClosingAccrualLib::writeEntry($eFinancialYear, \financialYear\ReconciliationLib::getEntryHolder($eFinancialYear, $check, $check), $candidates, \financialYear\ClosingAccrualLib::getEntryLines($candidates, $cAccount, $eFinancialYear), 'Créances du décor');

		$this->closeFinancialYear();

		return [$eSale, $eSaleCreditNote];

	}

	private function payInvoice(\selling\Invoice $eInvoice, float $amount, string $date): \payment\Payment {

		$ePayment = $this->createPayment($eInvoice, $amount, $this->getMethodTransfer());
		$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);

		// Sans build() : le cas veut ce rapprochement-là, que le formulaire écrit à l'identique
		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, $amount, 'Virement du décor', $date),
			'source' => \bank\Reconciliation::INVOICE,
			'payment' => \payment\PaymentTransactionLib::getAll($eInvoice, \payment\Payment::getSelection() + ['invoice' => \selling\Invoice::getSelection()])->find(fn($e) => $e->is($ePayment), limit: 1),
			'invoice' => $eInvoice,
			'amount' => $amount,
		]));

		return $ePayment;

	}

	/** La vente du 20 octobre, son avoir au jour donné et sa facture à un autre. */
	private function createInvoicedAfter(string $dateCreditNote, string $dateInvoice): array {

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-10-20']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, $dateCreditNote);

		$this->setClock($dateInvoice.' 10:00:00');
		$this->createInvoice($eSale);

		return [$eSale, $eSaleCreditNote];

	}

	/** Une facture de plusieurs ventes, que `createInvoice()` ne fait pas. */
	private function createInvoiceOfSales(array $sales): \selling\Invoice {

		$cSale = new \Collection(array_map(fn(\selling\Sale $eSale) => $this->readSale($eSale), $sales));

		$eInvoice = \selling\InvoiceLib::getNew($this->getStructureFull(), \selling\Invoice::FINAL);
		$eInvoice->merge([
			'customer' => $cSale->first()['customer'],
			'status' => \selling\Invoice::CONFIRMED,
			'cSale' => $cSale,
			'sales' => $cSale->getIds(),
		]);

		\selling\InvoiceLib::create($eInvoice);
		\selling\InvoiceLib::associateDocument($eInvoice);

		return \selling\InvoiceLib::getById($eInvoice['id']);

	}

	private function createCreditNoteAt(\selling\Sale $eSale, string $date, float $amount = 120.00): \selling\Sale {

		$this->setClock($date.' 10:00:00');

		return $this->createCreditNote($eSale, $amount);

	}

	/** Sans Lib : le cas veut cet état-là, quel que soit le geste qui y mène. */
	private function updateSale(\selling\Sale $eSale, array $values): void {

		\selling\Sale::model()->update($eSale, $values);

		$this->forgetDates();

	}

	private function setYear2025(string $accountingMode, string $accountingType): void {

		\financialYear\FinancialYear::model()
			->whereStartDate('2025-01-01')
			->update(['accountingMode' => $accountingMode, 'accountingType' => $accountingType]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** La taxe se déclare au mois : un avoir écrit un autre mois que le sien changerait de déclaration. */
	private function setVatMonthly(): void {

		\financialYear\FinancialYear::model()
			->whereStartDate('2026-01-01')
			->update(['vatSystem' => \financialYear\FinancialYear::REEL_NORMAL, 'vatFrequency' => \financialYear\FinancialYear::MONTHLY]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}


	private function getFinancialYear2026(): \financialYear\FinancialYear {
		return \financialYear\FinancialYearLib::getFinancialYearForDate('2026-12-31', \financialYear\FinancialYearLib::getAll());
	}

	private function getFinancialYear2027(): \financialYear\FinancialYear {
		return \financialYear\FinancialYearLib::getFinancialYearForDate('2027-12-31', \financialYear\FinancialYearLib::getAll());
	}

	private function getCandidates2027(array $sales): array {
		return $this->getCandidates($this->getFinancialYear2027(), $sales);
	}

	private function getDocumentDates2027(\selling\Sale $eSale): array {

		$eStructure = $this->getStructureAccounting();
		$candidates = \financialYear\ClosingAccrualLib::getCandidates($eStructure, $this->getFinancialYear2027(), \account\AccountLib::deferred($eStructure, $this->getFinancialYear2027()));

		return array_column(array_filter($candidates, fn(array $candidate) => ($candidate['eSale']['id'] ?? NULL) === $eSale['id']), 'documentDate');

	}

	/** Ce que chaque requête du navigateur relit. */
	private function forgetDates(): void {
		SaleLib::forgetAll();
	}

	/** Le mois une fois échu, dans l'exercice qui le contient. */
	private function importMonth(string $month, string $type = 'sale'): void {

		$this->setClock(date('Y-m-d', strtotime($month.'-01 + 1 MONTH')).' 10:00:00');
		$this->forgetDates();
		$this->importSales($month.'-01', $type);

	}

	/** Parmi ces ventes, celles que l'écran du mois propose. */
	private function getProposed(string $month, array $sales): array {

		$this->setClock(date('Y-m-d', strtotime($month.'-01 + 1 MONTH')).' 10:00:00');
		$this->forgetDates();

		$ids = array_map(fn(\selling\Sale $eSale) => $eSale['id'], $sales);

		return array_values(array_intersect(SaleLib::getForAccrualImport($this->getStructureAccounting(), $month.'-01', date('Y-m-t', strtotime($month.'-01')))->getIds(), $ids));

	}

	private function countDocuments(string $month): int {
		return (int)SaleLib::countForAccrualImport($this->getStructureAccounting(), [$month], imported: FALSE)->sum('count');
	}

	/** Le TTC de chacune de ces ventes que la clôture de l'exercice propose. */
	private function getCandidates(\financialYear\FinancialYear $eFinancialYear, array $sales): array {

		$this->forgetDates();

		$eStructure = $this->getStructureAccounting();
		$amounts = [];

		foreach(\financialYear\ClosingAccrualLib::getCandidates($eStructure, $eFinancialYear, \account\AccountLib::deferred($eStructure, $eFinancialYear)) as $candidate) {
			foreach($sales as $eSale) {
				if(($candidate['eSale']['id'] ?? NULL) === $eSale['id']) {
					$amounts[$eSale['id']] = $candidate['amountIncludingVat'];
				}
			}
		}

		ksort($amounts);

		return $amounts;

	}

	/** La taxe collectée d'un mois, crédit moins débit. */
	private function getVatCollected(string $month): float {

		$collected = 0.0;

		foreach($this->getOperations($month.'-01', date('Y-m-t', strtotime($month.'-01')), 0) as $eOperation) {
			if(str_starts_with($eOperation['accountLabel'], '44571')) {
				$collected += ($eOperation['type'] === \journal\Operation::CREDIT) ? $eOperation['amount'] : -$eOperation['amount'];
			}
		}

		return round($collected, 2);

	}

	private function getOperations(string $from, string $to, int $operationLast): \Collection {

		return \journal\Operation::model()
			->select(['accountLabel', 'type', 'amount', 'date'])
			->whereId('>', $operationLast)
			->whereDate('BETWEEN', [$from, $to])
			->getCollection();

	}

	private function sumByClass(\Collection $cOperation): array {

		$balances = self::NOTHING;

		foreach($cOperation as $eOperation) {

			$class = array_find(array_keys($balances), fn(int|string $class) => str_starts_with($eOperation['accountLabel'], (string)$class));

			if($class !== NULL) {
				$balances[$class] += ($eOperation['type'] === \journal\Operation::DEBIT) ? $eOperation['amount'] : -$eOperation['amount'];
			}

		}

		// Le zéro ajouté ôte son signe à un solde arrondi à -0
		return array_map(fn(float $balance) => round($balance, 2) + 0.0, $balances);

	}

	/** L'écriture d'une vente supprimée alors que son règlement est au journal : le journal ne le permet plus, des structures l'ont. */
	private function deleteSaleOperations(\selling\Sale $eSale): void {

		\journal\Operation::model()
			->whereHash($this->readSale($eSale)['accountingHash'])
			->delete();

		$this->updateSale($eSale, ['accountingHash' => NULL]);

	}

	/** Les soldes non nuls de ce que la scène a écrit, par compte sans ses zéros de fin. */
	private function sumByAccount(string $from = '2025-01-01', string $to = '2027-12-31'): array {

		$balances = [];

		foreach($this->getOperations($from, $to, $this->operationLast) as $eOperation) {
			$account = rtrim($eOperation['accountLabel'], '0');
			$balances[$account] = round(($balances[$account] ?? 0.0) + ($eOperation['type'] === \journal\Operation::DEBIT ? $eOperation['amount'] : -$eOperation['amount']), 2);
		}

		ksort($balances, SORT_STRING);

		return array_filter($balances, fn(float $balance) => $balance !== 0.0 and $balance !== -0.0);

	}

	/** Tout ce que la scène a écrit entre deux dates. */
	private function assertBalances(array $expected, string $label, string $from = '2025-01-01', string $to = '2027-12-31'): void {
		$this->assertEquals($expected, $this->sumByClass($this->getOperations($from, $to, $this->operationLast)), $label.' : les soldes');
	}

	private function assertImported(\selling\Sale $eSale, string $date, array $expected, string $label): void {

		$hash = $this->readSale($eSale)['accountingHash'];

		$this->assertDiffer(NULL, $hash, $label.' : au journal');

		$cOperation = \journal\OperationLib::getByHash((string)$hash);

		$this->assertEquals([$date], array_values(array_unique($cOperation->getColumn('date'))), $label.' : la date de l\'écriture');
		$this->assertEquals($expected, $this->sumByClass($cOperation), $label.' : les soldes de l\'écriture');

	}

	private function assertWaiting(\selling\Sale $eSale, string $label): void {
		$this->assertEquals(NULL, $this->readSale($eSale)['accountingHash'], $label.' : aucune écriture');
	}

}
?>
