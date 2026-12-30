<?php
namespace preaccounting;

/**
 * La vente et son avoir du même montant, encore dus au dernier jour : la clôture écrit l'une puis l'autre
 * (`ClosingAccrualLib::getEntryLines()`), alors que leur somme est nulle. Sans ces lignes, l'exercice suivant ne sait
 * pas ce qui a été constaté.
 *
 * Le point se passe par `doWriteReconciliationEntry` et l'exercice s'ouvre par `doOpen`, les pages que l'écran envoie. Le
 * remboursement d'une vente impayée reprend 20,00 au 44571 : c'est un autre défaut, attendu ici tel qu'il est.
 *
 * Lancement : dev/test package=preaccounting file=CreditNoteCompensated
 */
class CreditNoteCompensatedTest extends SaleAccountedFixtureTest {

	private const array SALE = ['411 D 120.00', '707 C 100.00', '44588 C 20.00'];
	private const array CREDIT_NOTE = ['411 C 120.00', '707 D 100.00', '44588 D 20.00'];

	private const array REFUNDED = ['411' => 120.00, '44571' => 20.00, '44588' => -20.00, '512' => -120.00];
	private const array PAID = ['411' => -120.00, '44571' => -20.00, '44588' => 20.00, '512' => 120.00];

	private int $operationLast = 0;

	public function setUp(): void {

		parent::setUp();

		$this->operationLast = \journal\Operation::model()
			->select(['last' => new \Sql('MAX(id)', 'int')])
			->get()['last'] ?? 0;

	}

	/**
	 * 2026 en trésorerie, 2027 à l'engagement, l'avoir remboursé en janvier.
	 * Bug nommé : le remboursement retire 100,00 au produit de 2027, pour une vente et un avoir de 2026.
	 */
	public function testCashThenAccrualRefunded(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL);
		[, $eSaleCreditNote] = $this->closePair();

		$this->settle($eSaleCreditNote, -120.00, '2027-01-20');
		$this->assertEquals(self::REFUNDED, $this->sumByAccount(2027), 'les soldes de 2027, sans produit');

	}

	/**
	 * Un seul client au point, dont la vente et l'avoir s'annulent.
	 * Bug nommé : l'écran refuse les deux cases cochées, « noAccrualToWrite », et rien ne peut être constaté.
	 */
	public function testPairAlone(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL);
		$sales = $this->createPair();
		$this->setClock('2027-01-05 10:00:00');

		$this->assertTrue(str_contains($this->describeThrown($this->replayAccrual(2026, [])), 'noAccrualToWrite'), 'rien de coché : l\'écran refuse');
		$this->assertTrue($this->replayAccrual(2026, $sales) instanceof \ReloadAction, 'les deux cochées : l\'écran enregistre');
		$this->assertEquals([TRUE, TRUE], array_column($this->filterCandidates($this->getCheck(2026), $sales), 'isChecked'), 'relues cochées');

	}

	/**
	 * La même, la vente encaissée en janvier.
	 * Bug nommé : le paiement ajoute 100,00 au produit de 2027.
	 */
	public function testCashThenAccrualPaid(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL);
		[$eSale] = $this->closePair();

		$this->settle($eSale, 120.00, '2027-01-20');
		$this->assertEquals(self::PAID, $this->sumByAccount(2027), 'les soldes de 2027, sans produit');

	}

	/**
	 * Les deux réglés, l'un après l'autre.
	 * Bug nommé : le client garde un solde.
	 */
	public function testCashThenAccrualBothSettled(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL);
		[$eSale, $eSaleCreditNote] = $this->closePair();

		$this->settle($eSale, 120.00, '2027-01-20');
		$this->settle($eSaleCreditNote, -120.00, '2027-02-20');
		$this->assertEquals([], $this->sumByAccount(2027), 'tout est à zéro');

	}

	/**
	 * Deux ans en trésorerie : l'ouverture extourne les deux écritures, et les deux pièces reviennent à la clôture suivante.
	 * Bug nommé : l'une des deux seulement est extournée, et 2027 porte 100,00 de produit.
	 */
	public function testCashTwice(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::CASH);
		$sales = $this->closePair();

		$this->assertEquals(6, $this->getOperations(2027)->count(), 'les lignes extournées');
		$this->assertEquals([], $this->sumByAccount(2027), 'leur somme');

		$this->setClock('2028-01-05 10:00:00');
		$this->assertEquals([120.00, -120.00], array_column($this->getCandidates(2027, $sales), 'amountIncludingVat'), 'proposées de nouveau');

	}

	/**
	 * À l'engagement, la facture et l'avoir de janvier prennent la suite de ce que la clôture a constaté.
	 * Bug nommé : l'extourne et l'import comptent la vente deux fois.
	 */
	public function testAccrualTwice(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::ACCRUAL);

		$sales = $this->createPair();
		$this->setClock('2027-01-05 10:00:00');
		$this->createInvoice($this->readSale($sales[0]));

		$this->pass(2026, $sales, ['4181 D 120.00', '707 C 100.00', '44587 C 20.00', '4181 C 120.00', '707 D 100.00', '44587 D 20.00']);
		$this->close(2026);
		$this->open(2027);

		$this->settle($sales[1], -120.00, '2027-01-20');
		$this->assertEquals(self::REFUNDED, $this->sumByAccount(2027), 'les soldes de 2027, sans produit');

	}

	/**
	 * La vente facturée en janvier et son avoir sans facture d'avoir, encore à établir : l'avoir reste au 4181, en moins de la vente.
	 * Bug nommé : le séparer de sa vente change un solde du bilan de 2026, ou en laisse un à l'ouverture de 2027.
	 */
	public function testToEstablish(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::ACCRUAL);

		$sales = $this->createPair();
		$this->setClock('2027-01-05 10:00:00');
		$this->createInvoice($this->readSale($sales[0]));

		$this->pass(2026, $sales, ['4181 D 120.00', '707 C 100.00', '44587 C 20.00', '4181 C 120.00', '707 D 100.00', '44587 D 20.00']);
		$this->assertEquals([], $this->sumByAccount(2026), 'le bilan de 2026, comme sans ces lignes');

		$this->close(2026);
		$this->open(2027);
		$this->assertEquals([], $this->sumByAccount(2027), 'l\'ouverture de 2027');

	}

	/**
	 * Le recul du lot précédent : 2027 en trésorerie, 2028 à l'engagement, l'avoir remboursé en 2028.
	 * Bug nommé : 2028 perd 100,00 de produit.
	 */
	public function testCashTwiceThenAccrualRefunded(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::CASH);
		$sales = $this->closePair();

		$this->setClock('2028-01-05 10:00:00');
		$this->pass(2027, $sales, [...self::SALE, ...self::CREDIT_NOTE]);
		$this->create2028();
		$this->close(2027);
		$this->open(2028);

		$this->settle($sales[1], -120.00, '2028-01-20');
		$this->assertEquals(self::REFUNDED, $this->sumByAccount(2028), 'les soldes de 2028, sans produit');

	}

	/**
	 * Une vente de 120,00, deux avoirs de 60,00.
	 * Bug nommé : seul l'avoir du même montant que la vente est reconnu.
	 */
	public function testTwoCreditNotes(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL);

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$sales = [$eSale, $this->createCreditNoteAt($eSale, '2026-12-20', 60.00), $this->createCreditNoteAt($eSale, '2026-12-21', 60.00)];

		$this->setClock('2027-01-05 10:00:00');
		$this->pass(2026, $sales, [...self::SALE, ...self::CREDIT_NOTE]);
		$this->close(2026);
		$this->open(2027);

		$this->settle($sales[2], -60.00, '2027-01-20');
		$this->assertEquals(['411' => 60.00, '44571' => 10.00, '44588' => -10.00, '512' => -60.00], $this->sumByAccount(2027), 'un seul des deux remboursé');

	}

	/**
	 * La facture et la facture d'avoir, envoyées toutes les deux en décembre.
	 * Bug nommé : la séparation ne vaut que pour une vente sans facture.
	 */
	public function testInvoices(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL);

		$sales = $this->createPair();
		$this->createInvoice($this->readSale($sales[0]));
		$this->createInvoice($this->readSale($sales[1]));
		$sales = array_map($this->readSale(...), $sales);

		$this->setClock('2027-01-05 10:00:00');
		$this->pass(2026, $sales, [...self::SALE, ...self::CREDIT_NOTE]);
		$this->close(2026);
		$this->open(2027);

		$this->settle($sales[1], -120.00, '2027-01-20');
		$this->assertEquals(self::REFUNDED, $this->sumByAccount(2027), 'les soldes de 2027, sans produit');

	}

	/**
	 * Le point repassé, puis l'exercice clos, rouvert, repassé.
	 * Bug nommé : chaque passage ajoute ses lignes à celles d'avant.
	 */
	public function testPassedAgain(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL);
		$sales = $this->createPair();
		$this->setClock('2027-01-05 10:00:00');

		foreach(['une fois', 'deux fois'] as $label) {
			$this->pass(2026, $sales, [...self::SALE, ...self::CREDIT_NOTE], $label);
		}

		$this->close(2026);
		$this->setStatus2026(\financialYear\FinancialYear::OPEN);
		$this->pass(2026, $sales, [...self::SALE, ...self::CREDIT_NOTE], 'rouvert');
		$this->assertEquals(6, $this->getOperations(2026)->count(), 'les seules lignes de 2026');

	}

	/**
	 * Un point passé avant cette règle, exercice encore ouvert : la vente et son avoir ont leur trace et aucune ligne, à
	 * côté de la vente d'un autre client.
	 * Bug nommé : l'écran demande de reprendre une écriture que rien n'a changée, ou perd la paire quand on la recoche.
	 */
	public function testPassedBefore(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL);

		$sales = $this->createPair();
		$eSaleOther = $this->createSaleOfAnother();
		$this->setClock('2027-01-05 10:00:00');

		$this->writeWithoutPair([...$sales, $eSaleOther], $eSaleOther);

		$check = $this->getCheck(2026);
		$this->assertEquals([FALSE, FALSE, TRUE], array_column($this->filterCandidates($check, [...$sales, $eSaleOther]), 'isChecked'), 'relu : la paire décochée, l\'autre vente cochée');
		$this->assertEquals([FALSE, 0], [$check['isDiverging'], $check['newCandidates']], 'rien à reprendre, aucune pièce neuve');

		$this->pass(2026, [...$sales, $eSaleOther], [...self::SALE, ...self::CREDIT_NOTE, ...self::OTHER], 'repassé, la paire recochée');

		$this->close(2026);
		$this->open(2027);
		$this->settle($sales[1], -120.00, '2027-01-20');
		$this->assertEquals(['12' => -56.87] + self::REFUNDED, $this->sumByAccount(2027), 'les soldes de 2027, sans produit ; au 12, le résultat de 2026');

	}

	/**
	 * Le même point, laissé tel quel, puis l'exercice clos.
	 * Bug nommé : la règle neuve change une année que personne n'a repassée.
	 */
	public function testPassedBeforeAndLeft(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL);

		$sales = $this->createPair();
		$eSaleOther = $this->createSaleOfAnother();
		$this->setClock('2027-01-05 10:00:00');

		$this->writeWithoutPair([...$sales, $eSaleOther], $eSaleOther);
		$this->close(2026);
		$this->open(2027);

		$this->settle($sales[1], -120.00, '2027-01-20');
		$this->assertEquals(['12' => -56.87] + self::REFUNDED, $this->sumByAccount(2027), 'la trace suffit au règlement');

	}

	/**
	 * L'avoir décoché une fois le point passé.
	 * Bug nommé : son écriture et sa trace restent.
	 */
	public function testCreditNoteUnchecked(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL);
		$sales = $this->createPair();
		$this->setClock('2027-01-05 10:00:00');

		$this->pass(2026, $sales, [...self::SALE, ...self::CREDIT_NOTE]);
		$this->pass(2026, [$sales[0]], self::SALE, 'l\'avoir décoché');
		$this->assertEquals([TRUE, FALSE], array_column($this->filterCandidates($this->getCheck(2026), $sales), 'isChecked'), 'relu');

	}

	/**
	 * L'avoir, puis la vente, marqués « Ne sera pas payé » une fois le point passé.
	 * Bug nommé : les lignes de l'un partent sans celles de l'autre, et 2026 a 100,00 de produit en trop.
	 */
	public function testNeverPaidAfter(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL);
		$sales = $this->createPair();
		$this->setClock('2027-01-05 10:00:00');
		$this->pass(2026, $sales, [...self::SALE, ...self::CREDIT_NOTE]);

		foreach(['l\'avoir' => $sales[1], 'la vente' => $sales[0]] as $label => $eSale) {
			$this->markNeverPaid($eSale);
			$this->assertEquals(FALSE, $this->getCheck(2026)['isDiverging'], $label.' marqué : rien à reprendre');
		}

		$this->close(2026);
		$this->open(2027);
		$this->assertEquals([[], []], [$this->sumByAccount(2026), $this->sumByAccount(2027)], 'aucun solde en 2026 ni en 2027');

	}

	/**
	 * L'avoir de 120,00 d'une vente encaissée et une vente de 60,00 encore due, du même client : une seule écriture, de -60,00.
	 * Bug nommé : son montant négatif la fait passer pour un avoir disparu, et le point se dit à reprendre alors que rien n'a changé.
	 */
	public function testNegativeGroup(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL);

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$this->settle($eSale, 120.00, '2026-12-12');
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20', 120.00);
		$eSaleOwed = $this->createSaleDelivered([[60.00, 20.0]], ['deliveredAt' => '2026-12-21']);
		$this->setClock('2027-01-05 10:00:00');

		$this->pass(2026, [$eSaleOwed, $eSaleCreditNote], ['411 C 60.00', '707 D 50.00', '44588 D 10.00']);
		$this->assertEquals([], $this->getCheck(2026)['manualCandidates'], 'aucune ligne saisie');

	}

	/**
	 * La facture d'avoir faite en janvier, le point déjà passé : l'avoir est toujours dû, sous un autre numéro.
	 * Bug nommé : le point se dit à reprendre, et le repasser sans l'avoir laisse 100,00 de produit en trop en 2026.
	 */
	public function testCreditNoteInvoicedAfter(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL);
		$sales = $this->createPair();
		$this->setClock('2027-01-05 10:00:00');
		$this->pass(2026, $sales, [...self::SALE, ...self::CREDIT_NOTE]);

		$this->setClock('2027-01-10 10:00:00');
		$this->createInvoice($this->readSale($sales[1]));

		$check = $this->getCheck(2026);
		$this->assertEquals([[-100.00], FALSE], [array_column($check['manualCandidates'], 'amountExcludingVat'), $check['isDiverging']], 'ses lignes se relisent, rien à reprendre');

	}

	/**
	 * Un avoir seul au point, sa vente encaissée, marqué « Ne sera pas payé » ensuite : il revient en ligne saisie, que l'on décoche
	 * pour repasser le point.
	 * Bug nommé : la taxe de l'avoir reste au 44588, ou la déclaration de décembre change, une fois ses lignes parties.
	 */
	public function testNeverPaidUnchecked(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL);

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$this->settle($eSale, 120.00, '2026-12-12');
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20', 120.00);
		$this->setClock('2027-01-05 10:00:00');

		$before = $this->getSalesDeclared('2026-12');
		$this->assertEquals([100.00, 20.00], $before, 'décembre, la vente encaissée');

		$this->pass(2026, [$eSaleCreditNote], self::CREDIT_NOTE);
		$this->assertEquals(['411' => -120.00, '44571' => -20.00, '44588' => 20.00, '512' => 120.00], $this->sumByAccount(2026), 'l\'avoir constaté');

		$this->markNeverPaid($eSaleCreditNote);
		$this->assertEquals([-100.00], array_column($this->getCheck(2026)['manualCandidates'], 'amountExcludingVat'), 'il revient en ligne saisie');

		$this->pass(2026, [], [], 'la ligne décochée');
		$this->assertEquals(['44571' => -20.00, '512' => 120.00, '707' => -100.00], $this->sumByAccount(2026), 'le produit et la taxe de la vente seule');
		$this->assertEquals($before, $this->getSalesDeclared('2026-12'), 'décembre, inchangé');

	}

	/**
	 * TVA sur les débits, option écrite, sans facture puis avec une facture et un avoir de décembre. La taxe attend au 44587
	 * dans les deux cas, et le remboursement de janvier en retire 20,00 : c'est le défaut du remboursement d'une vente
	 * impayée, que la séparation ne change pas.
	 * Bug nommé : les deux écritures changent la base ou la taxe déclarée en décembre ou en janvier.
	 */
	public function testVatOnDebits(): void {

		$this->setVatOnDebits();
		$this->assertDeclared($this->createPair());

	}

	public function testVatOnDebitsInvoiced(): void {

		$this->setVatOnDebits();

		$sales = $this->createPair();
		$this->createInvoice($this->readSale($sales[0]));
		$this->createInvoice($this->readSale($sales[1]));

		$this->assertDeclared(array_map($this->readSale(...), $sales));

	}

	private function setVatOnDebits(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL);
		$this->setVatChargeability(\structure\Configuration::DEBIT);
		\structure\Configuration::model()->whereStructure($this->eStructure)->update(['vatDebitsOption' => TRUE]);
		\structure\Structure::getConnected()->conf()['vatDebitsOption'] = TRUE;
		\financialYear\FinancialYear::model()->whereStartDate('IN', ['2026-01-01', '2027-01-01'])->update(['vatSystem' => \financialYear\FinancialYear::REEL_NORMAL, 'vatFrequency' => \financialYear\FinancialYear::MONTHLY]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** L'avoir remboursé en janvier : la déclaration de décembre avant et après la clôture, celle de janvier, les soldes. */
	private function assertDeclared(array $sales): void {

		$this->setClock('2027-01-05 10:00:00');

		$before = $this->getSalesDeclared('2026-12');
		$this->pass(2026, $sales, ['411 D 120.00', '707 C 100.00', '44587 C 20.00', '411 C 120.00', '707 D 100.00', '44587 D 20.00']);
		$this->assertEquals([0.00, 0.00], $before, 'décembre, avant la clôture');
		$this->assertEquals($before, $this->getSalesDeclared('2026-12'), 'décembre, après la clôture');

		$this->close(2026);
		$this->open(2027);
		$this->settle($sales[1], -120.00, '2027-01-20');
		$this->assertEquals([-100.00, -20.00], $this->getSalesDeclared('2027-01'), 'janvier');
		$this->assertEquals(['411' => 120.00, '44571' => 20.00, '44587' => -20.00, '512' => -120.00], $this->sumByAccount(2027), 'les soldes de 2027');

	}

	/**
	 * Un groupe qui garde une ligne ne change pas : un avoir partiel, un avoir à un autre taux, deux ventes sans avoir.
	 * Bug nommé : la séparation fait dire à reprendre un point déjà passé.
	 */
	public function testNotCompensated(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL);

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);
		$eSaleReduced = $this->createSaleDelivered([[48.00, 5.5]], ['deliveredAt' => '2026-12-11']);
		$eSaleCreditNote = $this->createCreditNoteAt($eSale, '2026-12-20', 48.00);
		$this->setClock('2027-01-05 10:00:00');

		$this->pass(2026, [$eSale, $eSaleReduced], ['411 D 168.00', '707 C 145.50', '44588 C 22.50'], 'deux ventes');
		$this->pass(2026, [$eSale, $eSaleCreditNote], ['411 D 72.00', '707 C 60.00', '44588 C 12.00'], 'un avoir partiel');
		$this->pass(2026, [$eSaleReduced, $eSaleCreditNote], ['707 C 5.50', '44588 D 5.50'], 'le même montant, deux taux');

	}

	/**
	 * L'avoir dont une part se déduit de la vente et l'autre reste due au client, au 4198 : chaque compte a ses écritures.
	 * Bug nommé : la vente et la part déduite disparaissent, ou le 4198 se mêle au 4181.
	 */
	public function testCreditNoteOwed(): void {

		$candidate = $this->getAccrualCandidate(20.00);
		$cAccount = \account\AccountLib::deferred($this->getStructureAccounting(), $this->getFinancialYearOf(2026));

		$credit = fn(float $amount, string $counterpart): array => [
			'amountIncludingVat' => -$amount,
			'counterpartLabel' => \account\AccountLabelLib::pad($counterpart),
			'accounts' => array_map(fn(array $byAccount) => ['amountExcludingVat' => -round($amount / 1.2, 2), 'vat' => -round($amount - round($amount / 1.2, 2), 2)] + $byAccount, $candidate['accounts']),
		] + $candidate;

		$getLines = fn(array $candidates): array => array_map($this->describe(...), \financialYear\ClosingAccrualLib::getEntryLines($candidates, $cAccount, $this->getFinancialYearOf(2026)));

		$this->assertEquals([
			'4181 D 20.00', '707 C 16.67', '44587 C 3.33',
			'4181 C 20.00', '707 D 16.67', '44587 D 3.33',
			'4198 C 28.00', '707 D 23.33', '44587 D 4.67',
		], $getLines([$candidate, $credit(20.00, '4181'), $credit(28.00, '4198')]), 'la part déduite au 4181, le reste au 4198');

		$this->assertEquals([
			'4181 D 20.00', '707 C 16.67', '44587 C 3.33',
			'4198 C 20.00', '707 D 16.67', '44587 D 3.33',
		], $getLines([$candidate, $credit(20.00, '4198')]), 'le même montant sur deux comptes');

	}

	/**
	 * Une vente à 0,00, et un avoir dont l'arrondi ne laisse qu'un centime sans produit ni taxe : rien à séparer.
	 * Bug nommé : la séparation reprend le même groupe sans fin, et la clôture s'arrête.
	 */
	public function testNoAmount(): void {

		$candidate = $this->getAccrualCandidate(20.00);
		$candidate['accounts'] = array_map(fn(array $byAccount) => ['amountExcludingVat' => 0.00, 'vat' => 0.00] + $byAccount, $candidate['accounts']);
		$cAccount = \account\AccountLib::deferred($this->getStructureAccounting(), $this->getFinancialYearOf(2026));

		foreach([0.00, -0.01] as $amount) {
			$this->assertEquals([], \financialYear\ClosingAccrualLib::getEntryLines([['amountIncludingVat' => $amount] + $candidate], $cAccount, $this->getFinancialYearOf(2026)), 'un montant de '.$amount);
		}

	}

	/**
	 * Un exercice du 1er avril au 31 mars, en trésorerie puis à l'engagement : la vente et l'avoir de décembre sont dus au
	 * 31 mars, l'avoir est remboursé en avril.
	 * Bug nommé : le remboursement retire 100,00 au produit de l'exercice ouvert le 1er avril.
	 */
	public function testShiftedYear(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL);

		foreach([2027, 2026] as $year) {
			\financialYear\FinancialYear::model()
				->whereStartDate($year.'-01-01')
				->update(['startDate' => $year.'-04-01', 'endDate' => ($year + 1).'-03-31']);
		}

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$sales = $this->createPair();

		$this->setClock('2027-04-05 10:00:00');
		$this->pass(2026, $sales, [...self::SALE, ...self::CREDIT_NOTE]);
		$this->close(2026);
		$this->open(2027);

		$this->assertEquals([], $this->sumByAccount(2027), 'la clôture du 31 mars et l\'ouverture ne laissent rien');
		$this->settle($sales[1], -120.00, '2027-04-20');
		$this->assertEquals(self::REFUNDED, $this->sumByAccount(2027), 'les soldes après le remboursement, sans produit');

	}

	/**
	 * Un abonnement de 240,00 en 24 paniers, trois livrés, résilié : la clôture constate les 30,00 livrés, et l'avoir des
	 * 210,00 annulés n'est pas une pièce à elle. À côté, une vente et son avoir.
	 * Bug nommé : l'avoir de l'abonnement est constaté en plus, ou l'abonnement perd ses lignes dans la séparation.
	 */
	public function testSubscription(): void {

		$this->setAccountingTypes(\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL);

		$this->setClock('2026-12-05 10:00:00');
		$this->setAdminOnline();

		$eSalePass = $this->createPassSale(24, 3, TRUE, [[240.00, 5.5]]);
		$eDeliveryEnd = \pass\DeliveryLib::getByPass($eSalePass['pass'])->find(fn(\pass\Delivery $eDelivery) => $eDelivery['status'] === \pass\Delivery::DONE)->last();

		$this->assertTrue(\pass\PassLib::cancel(new \pass\Pass(['id' => $eSalePass['pass']['id'], 'canceledReason' => NULL, 'cancelEnd' => $eDeliveryEnd['id']])), 'décor : l\'abonnement est résilié');

		$eSaleCreditPass = \selling\Sale::model()->select(['id', 'priceIncludingVat'])->whereDuplicateOf($eSalePass)->get();
		$this->assertEquals(-210.00, $eSaleCreditPass['priceIncludingVat'], 'décor : l\'avoir des paniers annulés');

		$sales = $this->createPair();
		$this->setClock('2027-01-05 10:00:00');

		$candidates = array_values(array_filter($this->getCheck(2026)['candidates'], fn(array $candidate) => in_array($candidate['eSale']['id'] ?? NULL, [$eSalePass['id'], $eSaleCreditPass['id']], TRUE)));
		$this->assertEquals([[$eSalePass['id'], 30.00]], array_map(fn(array $candidate) => [$candidate['id'], $candidate['amountIncludingVat']], $candidates), 'les trois paniers livrés, et l\'avoir n\'est pas proposé');

		$thrown = $this->replayPage('financialYear/index', 'doWriteReconciliationEntry', 'POST', $this->getAuthor(), [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$this->getFinancialYearOf(2026)['id'],
			'checkKey' => \financialYear\ReconciliationLib::CHECK_ACCRUAL,
			'candidate' => [...array_column($candidates, 'key'), ...array_column($this->getCandidates(2026, $sales), 'key')],
		]);
		$this->assertTrue($thrown instanceof \ReloadAction, 'la page enregistre ('.$this->describeThrown($thrown).')');

		$check = $this->getCheck(2026);
		$this->assertEquals([FALSE, 0], [$check['isDiverging'], $check['newCandidates']], 'rien à reprendre');

		$lines = array_values(array_map($this->describe(...), $check['cOperationWritten']->getArrayCopy()));
		$this->assertEquals([], array_values(array_diff([...self::SALE, ...self::CREDIT_NOTE, '4181 D 30.00'], $lines)), 'les lignes de la paire et des paniers livrés, lues '.json_encode($lines));
		$this->assertEquals(9, count($lines), 'aucune autre ligne');

		$this->close(2026);
		$this->open(2027);

		$before = $this->sumByAccount(2027);
		$this->settle($sales[1], -120.00, '2027-01-20');
		$after = $this->sumByAccount(2027);

		$this->assertEquals($before['707'] ?? 0.0, $after['707'] ?? 0.0, 'le remboursement ne prend pas de produit, avant '.json_encode($before).', après '.json_encode($after));

	}

	private const array OTHER = ['411 D 60.00', '707 C 56.87', '44588 C 3.13'];

	/** La vente du 10 décembre et son avoir du 20, du même montant. */
	private function createPair(): array {

		$eSale = $this->createSaleDelivered(properties: ['deliveredAt' => '2026-12-10']);

		return [$eSale, $this->createCreditNoteAt($eSale, '2026-12-20', 120.00)];

	}

	/** La paire constatée fin 2026, l'exercice clos et 2027 ouvert. */
	private function closePair(): array {

		$sales = $this->createPair();

		$this->setClock('2027-01-05 10:00:00');
		$this->pass(2026, $sales, [...self::SALE, ...self::CREDIT_NOTE]);
		$this->close(2026);
		$this->open(2027);

		return $sales;

	}

	private function createCreditNoteAt(\selling\Sale $eSale, string $date, float $amount): \selling\Sale {

		$this->setClock($date.' 10:00:00');

		return $this->createCreditNote($eSale, $amount);

	}

	private function createSaleOfAnother(): \selling\Sale {
		return $this->transferSale($this->createSaleDelivered([[60.00, 5.5]], ['deliveredAt' => '2026-12-11']));
	}

	private function setAccountingTypes(string $type2026, string $type2027): void {

		foreach(['2026-01-01' => $type2026, '2027-01-01' => $type2027] as $startDate => $accountingType) {
			\financialYear\FinancialYear::model()->whereStartDate($startDate)->update(['accountingType' => $accountingType, 'hasOpeningBalance' => $startDate < '2027-01-01', 'openDate' => NULL]);
		}

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	private function getFinancialYearOf(int $year): \financialYear\FinancialYear {
		return \financialYear\FinancialYearLib::getFinancialYearForDate($year.'-12-31', \financialYear\FinancialYearLib::getAll());
	}

	/** Le point des pièces en attente, comme l'écran le lit. */
	private function getCheck(int $year): array {

		SaleLib::forgetAll();

		$eStructure = $this->getStructureAccounting();
		$eFinancialYear = $this->getFinancialYearOf($year);

		return array_find(
			\financialYear\ClosingLib::getChecks($eStructure, $eFinancialYear, \financialYear\ClosingLib::getChecksData($eStructure, $eFinancialYear)),
			fn(array $check) => $check['key'] === \financialYear\ReconciliationLib::CHECK_ACCRUAL
		);

	}

	/** Les pièces de ces ventes, dans leur ordre, qu'elles soient à leur nom ou à celui de leur facture. */
	private function filterCandidates(array $check, array $sales): array {

		return array_map(fn(\selling\Sale $eSale) => array_find($check['candidates'], fn(array $candidate) => (
			($candidate['source'] === \financialYear\ClosingAccrualLib::SOURCE_SALE and $candidate['id'] === $eSale['id']) or
			($candidate['source'] === \financialYear\ClosingAccrualLib::SOURCE_INVOICE and $eSale['invoice']->notEmpty() and $candidate['id'] === $eSale['invoice']['id'])
		)), $sales);

	}

	private function getCandidates(int $year, array $sales): array {
		return $this->filterCandidates($this->getCheck($year), $sales);
	}

	/** Le geste de l'écran, ces seules pièces cochées. */
	private function replayAccrual(int $year, array $sales): \Throwable {

		SaleLib::forgetAll();

		return $this->replayPage('financialYear/index', 'doWriteReconciliationEntry', 'POST', $this->getAuthor(), [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$this->getFinancialYearOf($year)['id'],
			'checkKey' => \financialYear\ReconciliationLib::CHECK_ACCRUAL,
			'candidate' => array_column($this->getCandidates($year, $sales), 'key'),
		]);

	}

	/** Le point passé par l'écran avec ces seules pièces cochées : ses lignes, puis ce que l'écran en relit. */
	private function pass(int $year, array $sales, array $lines, string $label = 'le point'): void {

		$thrown = $this->replayAccrual($year, $sales);

		$this->assertTrue($thrown instanceof \ReloadAction, $label.' : la page l\'enregistre ('.$this->describeThrown($thrown).')');

		$check = $this->getCheck($year);

		$this->assertEquals($lines, array_values(array_map($this->describe(...), $check['cOperationWritten']->getArrayCopy())), $label.' : les lignes écrites');
		$this->assertEquals(array_fill(0, count($sales), TRUE), array_column($this->filterCandidates($check, $sales), 'isChecked'), $label.' : les pièces se relisent cochées');
		$this->assertEquals(FALSE, $check['isDiverging'], $label.' : rien à reprendre');
		$this->assertEquals(count($sales), \financialYear\Accrual::model()->whereFinancialYear($this->getFinancialYearOf($year))->count(), $label.' : une trace par pièce');

	}

	/** « Ne sera pas payé », par le geste de la fiche. */
	private function markNeverPaid(\selling\Sale $eSale): void {

		$eSale = $this->readSale($eSale);
		$this->assertTrue($eSale->acceptNeverPaid(), 'décor : le geste est ouvert');

		\payment\PaymentTransactionLib::updateNeverPaid($eSale, checkReplace: TRUE);

	}

	/** L'état d'avant la règle : toutes les pièces ont leur trace, seule celle-ci a ses lignes. */
	private function writeWithoutPair(array $sales, \selling\Sale $eSaleWritten): void {

		$eFinancialYear = $this->getFinancialYearOf(2026);
		$check = \financialYear\ReconciliationLib::CHECK_ACCRUAL;
		$candidates = array_map(fn(array $candidate) => ['isChecked' => TRUE] + $candidate, $this->getCandidates(2026, $sales));

		\financialYear\ClosingAccrualLib::writeEntry(
			$eFinancialYear,
			\financialYear\ReconciliationLib::getEntryHolder($eFinancialYear, $check, $check),
			$candidates,
			\financialYear\ClosingAccrualLib::getEntryLines(array_filter($candidates, fn(array $candidate) => $candidate['id'] === $eSaleWritten['id']), \account\AccountLib::deferred($this->getStructureAccounting(), $eFinancialYear), $eFinancialYear),
			\financialYear\FinancialYearUi::getReconciliationDescription($check, $eFinancialYear)
		);

	}

	private function close(int $year): void {

		// Sans la clôture : ses autres points ne regardent pas ces pièces
		\financialYear\FinancialYear::model()->whereId($this->getFinancialYearOf($year)['id'])->update(['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => \Clock::date()]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	private function setStatus2026(string $status): void {

		\financialYear\FinancialYear::model()->whereStartDate('2026-01-01')->update(['status' => $status]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** L'ouverture par la page, tous les journaux extournables cochés. */
	private function open(int $year): void {

		$thrown = $this->replayPage('financialYear/index', 'doOpen', 'POST', $this->getAuthor(), [
			'id' => (string)$this->getFinancialYearOf($year)['id'],
			'journalCode' => array_map(strval(...), \journal\JournalCode::model()->select(['id'])->whereIsReversable(TRUE)->getCollection()->getIds()),
		], ['structure' => (string)$this->eStructure['id']]);

		$this->assertTrue($thrown instanceof \RedirectAction, $year.' s\'ouvre ('.$this->describeThrown($thrown).')');

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	private function create2028(): void {

		// Sans build() : 2028 reprend le régime de 2027, à l'engagement
		\financialYear\FinancialYearLib::create(new \financialYear\FinancialYear([
			'startDate' => '2028-01-01',
			'endDate' => '2028-12-31',
			'status' => \financialYear\FinancialYear::OPEN,
			'accountingType' => \financialYear\FinancialYear::ACCRUAL,
		] + $this->getFinancialYearOf(2027)->extracts(['accountingMode', 'vatSystem', 'vatFrequency', 'legalCategory', 'taxSystem', 'plan'])));

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** Le règlement rapproché de la banque, puis son mois importé. */
	private function settle(\selling\Sale $eSale, float $amount, string $date): void {

		$this->setClock($date.' 10:00:00');
		$eSale = $this->readSale($eSale);
		$eCashflow = $this->createCashflowOnBankAccount($amount > 0 ? \bank\Cashflow::CREDIT : \bank\Cashflow::DEBIT, $amount, 'Virement du décor');

		if($eSale['invoice']->empty()) {
			$this->createSettlementReconciled($eSale, $amount, $eCashflow);
		} else {
			$this->settleInvoice(\selling\InvoiceLib::getById($eSale['invoice']['id']), $amount, $eCashflow);
		}

		$month = substr($date, 0, 7).'-01';

		$this->setClock(date('Y-m-d', strtotime($month.' + 1 MONTH')).' 10:00:00');
		SaleLib::forgetAll();
		$this->importSales($month, 'invoice');
		$this->importSales($month);

	}

	private function settleInvoice(\selling\Invoice $eInvoice, float $amount, \bank\Cashflow $eCashflow): void {

		$ePayment = $this->createPayment($eInvoice, $amount, $this->getMethodTransfer());

		// Sans build() : le cas veut ce rapprochement-là, que le formulaire écrit à l'identique
		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => \bank\CashflowLib::getById($eCashflow['id']),
			'source' => \bank\Reconciliation::INVOICE,
			'payment' => \payment\PaymentTransactionLib::getAll($eInvoice, \payment\Payment::getSelection() + ['invoice' => \selling\Invoice::getSelection()])->find(fn($e) => $e->is($ePayment), limit: 1),
			'invoice' => $eInvoice,
			'amount' => $amount,
		]));

	}

	/** La base et la taxe à 20 % que compte la déclaration du mois. */
	private function getSalesDeclared(string $month): array {

		$sales = \vat\VatLib::getForCheck($this->getStructureAccounting(), \vat\VatLib::getSearchForPeriod($month.'-01', date('Y-m-t', strtotime($month.'-01'))))['sales']['20'] ?? [];

		return [round($sales['amount'] ?? 0.0, 2) + 0.0, round($sales['tax'] ?? 0.0, 2) + 0.0];

	}

	/** Ce que la scène a écrit dans l'année, les à-nouveaux de la structure mis à part. */
	private function getOperations(int $year): \Collection {

		return \journal\Operation::model()
			->select(['accountLabel', 'type', 'amount'])
			->whereId('>', $this->operationLast)
			->whereDate('BETWEEN', [$year.'-01-01', $year.'-12-31'])
			->whereIsOpening(FALSE)
			->getCollection();

	}

	private function sumByAccount(int $year): array {

		$balances = [];

		foreach($this->getOperations($year) as $eOperation) {
			$account = rtrim($eOperation['accountLabel'], '0');
			$balances[$account] = round(($balances[$account] ?? 0.0) + ($eOperation['type'] === \journal\Operation::DEBIT ? $eOperation['amount'] : -$eOperation['amount']), 2);
		}

		ksort($balances, SORT_STRING);

		return array_filter($balances, fn(float $balance) => abs($balance) >= 0.01);

	}

	private function describe(array|\journal\Operation $line): string {
		return rtrim($line['accountLabel'], '0').' '.($line['type'] === \journal\Operation::DEBIT ? 'D' : 'C').' '.sprintf('%.2f', $line['amount']);
	}

	/** Une vente non facturée fin 2026, à l'engagement, telle que la clôture la propose. */
	private function getAccrualCandidate(float $amount): array {

		$this->setAccountingTypes(\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::ACCRUAL);

		$eSale = $this->createSaleDelivered([[$amount, 20.0]], ['deliveredAt' => '2026-12-10']);
		$this->setClock('2027-01-05 10:00:00');
		$this->createInvoice($this->readSale($eSale));

		return $this->getCandidates(2026, [$eSale])[0];

	}

}
?>
