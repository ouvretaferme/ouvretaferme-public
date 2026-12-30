<?php
namespace vat;

/**
 * La TVA d'un achat inscrit au compte du fournisseur devient déductible quand un règlement passe à ce compte, à
 * proportion de ce qu'il paie : elle quitte le 44586 (bien) ou le 44589 (prestation) pour le 44566 (`SettlementLib`).
 *
 * Le chemin est celui de l'écran : `bank/cashflow:doAllocate` et `doAllocateGroup`, l'import de la banque, celui d'un
 * cahier, `financialYear/index:doWriteReconciliationEntry`, `doClose` et `doOpen`. Le décor est F1, dont le journal est
 * vide : 2026 passe en trésorerie, 2027 à l'engagement. Attendus posés à la main : 120 € TTC à 20 % portent 20 € de TVA.
 * Chaque cas lit les comptes de 2027 et la taxe déductible que la déclaration de janvier 2027 compte.
 *
 * Lancement : dev/test package=vat file=SettlementFlip
 */
class SettlementFlipTest extends \proof\WritingOpenInvoiceFixtureTest {

	const BEFORE_CLOSING = 'avant la clôture';
	const AFTER_OPENING = 'après l\'ouverture';

	const GOODS = self::ACCOUNT_PURCHASE;
	const SERVICE = '6226';

	const SETTLED_AT = '2027-01-15';
	const NEXT_PERIOD = '2027-02-10';

	/** Les suites de testTheSameNumberDrawn() */
	const DRAWS = 16;

	const PURCHASE_OTHER = self::SERVICE;

	// ------ L'achat constaté à la clôture d'un exercice en trésorerie

	public function testGoodsBeforeClosing(): void {
		$this->checkAccrued(self::GOODS, self::BEFORE_CLOSING);
	}

	public function testGoodsAfterOpening(): void {
		$this->checkAccrued(self::GOODS, self::AFTER_OPENING);
	}

	public function testServiceBeforeClosing(): void {
		$this->checkAccrued(self::SERVICE, self::BEFORE_CLOSING);
	}

	public function testServiceAfterOpening(): void {
		$this->checkAccrued(self::SERVICE, self::AFTER_OPENING);
	}

	public function testGoodsImported(): void {
		$this->checkAccrued(self::GOODS, self::AFTER_OPENING, isImported: TRUE);
	}

	public function testServiceImported(): void {
		$this->checkAccrued(self::SERVICE, self::AFTER_OPENING, isImported: TRUE);
	}

	/** 60 € puis 60 € : la moitié de la taxe à chaque règlement. */
	public function testGoodsInTwoPayments(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, 'F-2026-12', 120.0, '2026-12-20');

		$this->accrue($eProof, self::GOODS);
		$this->open();

		$this->settle($eThirdParty, 60.0, [$eProof]);
		$this->assertVat(10.0, 10.0, 'la moitié payée');

		$this->settle($eThirdParty, 60.0, [$eProof]);
		$this->assertVat(20.0, 0.0, 'le reste payé');
		$this->assertEquals(0.0, $this->read()['401'], 'le fournisseur est soldé');

	}

	/** Le premier règlement passé avant la clôture, le second après l'ouverture. */
	public function testTwoPaymentsAroundTheOpening(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, 'F-2026-12', 120.0, '2026-12-20');

		$this->settle($eThirdParty, 40.0, [$eProof]);
		$this->accrue($eProof, self::GOODS);
		$this->open();
		$this->assertVat(6.67, 13.33, 'le tiers payé avant la clôture');

		$this->settle($eThirdParty, 80.0, [$eProof]);
		$this->assertVat(20.0, 0.0, 'le reste payé après l\'ouverture');

	}

	/** Trois règlements dont la ligne porte le numéro de la facture : 50, 50 puis 20 €. */
	public function testPaymentsByDocument(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::GOODS, 100.0, 20.0);

		$this->settle($eThirdParty, 50.0, document: 'F-1');
		$this->assertVat(8.33, 11.67, 'le premier règlement');

		$this->settle($eThirdParty, 50.0, document: 'f-1');
		$this->assertVat(16.67, 3.33, 'le deuxième, au même numéro en minuscules');

		$this->settle($eThirdParty, 20.0, document: 'F-1');
		$this->assertVat(20.0, 0.0, 'le dernier prend le reste');

	}

	/** Deux factures du même fournisseur au même montant : rien ne dit laquelle le règlement paie. */
	public function testWithoutProofNothingMoves(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();

		$this->accrue($this->createProof($eThirdParty, 'F-2026-12', 120.0, '2026-12-20'), self::GOODS);
		$this->accrue($this->createProof($eThirdParty, 'F-2026-13', 120.0, '2026-12-21'), self::GOODS);
		$this->open();

		$this->settle($eThirdParty, 120.0);
		$this->assertVat(0.0, 40.0, 'sans pièce, la TVA attend');

		// La pièce saisie sur la ligne du règlement suffit
		$this->settle($eThirdParty, 120.0, document: 'F-2026-13');
		$this->assertVat(20.0, 20.0, 'la pièce saisie désigne sa facture');

	}

	public function testNotSubjectToVat(): void {

		$this->start(hasVat: FALSE);

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, 'F-2026-12', 120.0, '2026-12-20', []);

		$this->accrue($eProof, self::GOODS);
		$this->open();

		$hash = $this->settle($eThirdParty, 120.0, [$eProof]);

		$this->assertVat(0.0, 0.0, 'aucune TVA');
		$this->assertEquals(2, \journal\Operation::model()->whereHash($hash)->count(), 'le règlement garde ses deux lignes');

	}

	// ------ Une facture et une pièce sans fournisseur, au 408, constatées sous le même numéro

	/**
	 * L'ouverture n'extourne que la pièce sans fournisseur (`OpeningLib::getAccrualManualIds()`) : la facture se règle à son
	 * compte, et sa TVA seule est déduite.
	 */
	public function testAwaitedInvoiceUnderTheSameNumber(): void {

		foreach([
			'au même numéro, la facture avant' => ['A', 'A', TRUE, TRUE],
			'au même numéro, la facture après' => ['A', 'A', TRUE, FALSE],
			'sans numéro, la facture avant' => [NULL, NULL, TRUE, TRUE],
			'sans numéro, la facture après' => [NULL, NULL, TRUE, FALSE],
			'à un autre numéro' => ['A', 'B', TRUE, TRUE],
			'sans TVA' => ['A', 'A', FALSE, TRUE],
		] as $case => [$number, $numberAwaited, $hasVat, $isInvoiceFirst]) {

			[$eThirdParty, $eProof] = $this->startAwaited($number, $numberAwaited, $hasVat, $isInvoiceFirst);
			$vat = $hasVat ? 1.0 : 0.0;

			$this->assertEquals([-132.0, 22.0 * $vat], [$this->read()['401'], $this->read()['waiting']], $case.' : à l\'ouverture, les dettes et la TVA des deux factures');

			$this->settle($eThirdParty, 120.0, [$eProof], (string)$number);

			$this->assertEquals(-12.0, $this->read()['401'], $case.' : la dette est réglée');
			$this->assertVat(20.0 * $vat, 2.0 * $vat, $case);

			if($hasVat) {
				$this->assertForms('2027-01-01', '2027-01-31', 20.0, 0.0, -20.0);
			}

			$this->startAgain();

		}

	}

	/**
	 * Avec une autre dette du fournisseur, la banque accepte le règlement même quand la facture a été extournée à tort : le
	 * compte finit soldé, et seules la charge et la TVA disent l'erreur.
	 */
	public function testAwaitedInvoiceBesideAnotherDebt(): void {

		foreach([TRUE, FALSE] as $isInvoiceFirst) {

			$case = 'la facture '.($isInvoiceFirst ? 'avant' : 'après');
			[$eThirdParty, $eProof] = $this->startAwaited('A', 'A', TRUE, $isInvoiceFirst, amountAwaited: 240.0, amountOther: 1200.0);

			$this->assertEquals([-1332.0, 222.0], [$this->read()['401'], $this->read()['waiting']], $case.' : à l\'ouverture, les dettes et leur TVA');

			$this->settle($eThirdParty, 120.0, [$eProof], 'A');
			$this->settle($eThirdParty, 1200.0, document: 'I');

			$this->assertEquals(-12.0, $this->read()['401'], $case.' : les deux dettes sont réglées');
			$this->assertEquals(200.0, $this->getResult(), $case.' : seule la charge de la pièce sans fournisseur est extournée');
			$this->assertVat(220.0, 2.0, $case);

			$this->startAgain();

		}

	}

	/** Impayée fin 2027, la facture reste due, et le seul résultat de 2027 est l'extourne des 50 de la pièce sans fournisseur. */
	public function testAwaitedInvoiceUnderTheSameNumberUnpaid(): void {

		foreach([TRUE, FALSE] as $isInvoiceFirst) {

			$case = 'la facture '.($isInvoiceFirst ? 'avant' : 'après');
			$this->startAwaited('A', 'A', TRUE, $isInvoiceFirst);

			// Le résultat de 2026, la perte des trois achats, doit être affecté avant de clore 2027
			$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
			$this->createLine($hash, \account\AccountSetting::LOSS_RESULT_CLASS, \journal\Operation::CREDIT, 160.0, 0.0, new \thirdParty\ThirdParty(), 'AFF-2026');
			$this->createLine($hash, \account\AccountSetting::LOSS_RETAINED_CLASS, \journal\Operation::DEBIT, 160.0, 0.0, new \thirdParty\ThirdParty(), 'AFF-2026');

			$this->setClock('2028-02-15 10:00:00');
			$this->assertEquals([], $this->run('doClose', ['id' => (string)$this->getYear(2027)['id']], 'financialYear/index'), $case.' : la clôture de 2027 passe');

			$this->assertTrue($this->getYear(2027)->isClosed(), $case.' : 2027 est clos');
			$this->assertEquals(-132.0, $this->read()['401'], $case.' : la dette est au bilan');
			$this->assertEquals(50.0, $this->getResult(), $case.' : le résultat de 2027');

			$this->startAgain();

		}

	}

	private function getResult(): float {
		return round(\overview\IncomeStatementLib::computeResult($this->getYear(2027)), 2);
	}

	/**
	 * Un fournisseur connu et sa facture de 120, une pièce sans fournisseur, au besoin une autre facture du même
	 * fournisseur au numéro I, et la facture de 12 d'un second fournisseur au numéro Z, constatées à la clôture de 2026. Sans ce
	 * second fournisseur, le premier serait donné à la pièce qui n'en a pas (`WritingLib::updateMissingThirdParty()`).
	 *
	 * @return array{\thirdParty\ThirdParty, \proof\Proof}
	 */
	private function startAwaited(?string $number, ?string $numberAwaited, bool $hasVat, bool $isInvoiceFirst, float $amountAwaited = 60.0, ?float $amountOther = NULL): array {

		$this->start($hasVat);

		$eThirdParty = $this->createSupplier();

		$create = fn(\thirdParty\ThirdParty $eThirdParty, ?string $document, float $amount): \proof\Proof => $this->createProof($eThirdParty, $document, $amount, '2026-12-20', $hasVat ? [['rate' => 20, 'base' => round($amount / 1.2, 2), 'amount' => round($amount / 6, 2)]] : []);

		$createAwaited = function() use ($create, $eThirdParty, $numberAwaited, $amountAwaited): \proof\Proof {

			$eProof = $create($eThirdParty, $numberAwaited, $amountAwaited);
			$eProof['thirdParty'] = new \thirdParty\ThirdParty();
			$eProof['thirdPartyName'] = 'Vendeur sans fiche';

			// Sans build() : ce que la lecture écrit quand elle ne reconnaît pas le fournisseur
			\proof\ProofLib::update($eProof, ['thirdParty', 'thirdPartyName']);

			return $eProof;

		};

		// La clôture écrit les pièces dans l'ordre de leur dépôt
		if($isInvoiceFirst) {
			$eProof = $create($eThirdParty, $number, 120.0);
			$eProofAwaited = $createAwaited();
		} else {
			$eProofAwaited = $createAwaited();
			$eProof = $create($eThirdParty, $number, 120.0);
		}

		$this->accrue($eProof, self::GOODS);
		$this->accrue($create($this->createSupplier(), 'Z', 12.0), self::GOODS);

		if($amountOther !== NULL) {
			$this->accrue($create($eThirdParty, 'I', $amountOther), self::GOODS);
		}

		$this->accrue($eProofAwaited, self::GOODS);

		$accountLabels = \journal\Operation::model()
			->select(['id', 'accountLabel'])
			->whereFinancialYear($this->getYear(2026))
			->where(\journal\ThirdPartyBalanceLib::getClassesCondition([self::SUPPLIER, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_TO_PAY_CLASS]))
			->sort(['id' => SORT_ASC])
			->getCollection()
			->getColumn('accountLabel');

		$this->assertEquals($isInvoiceFirst ? ['401', '408'] : ['408', '401'], array_map(fn(string $accountLabel) => substr($accountLabel, 0, 3), array_slice(array_values($accountLabels), 0, 2)), 'contrôle du décor : les deux pièces dans leur ordre');

		$this->open();

		return [$eThirdParty, $eProof];

	}

	// ------ La facture saisie à l'engagement depuis son justificatif, sa TVA en attente au 44589

	public function testRecordedInvoicePage(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, 'F-2027-01', 120.0, '2027-01-10');

		$this->record($eProof, [[self::SERVICE, 100.0, 20.0, 20.0]]);
		$this->assertVat(0.0, 20.0, 'la facture attend son règlement');

		$hash = $this->settle($eThirdParty, 120.0, [$eProof]);
		$this->assertVat(20.0, 0.0, 'la facture est payée');

		$eOperation = \journal\Operation::model()
			->select('vatRate', 'vatRule', 'document', 'thirdParty', 'operation', 'date')
			->whereHash($hash)
			->whereAccountLabel('LIKE', self::VAT_DEDUCTIBLE.'%')
			->get();

		$this->assertEquals([20.0, \journal\Operation::VAT_STD_DEDUCTIBLE, 'F-2027-01', self::SETTLED_AT], [$eOperation['vatRate'], $eOperation['vatRule'], $eOperation['document'], $eOperation['date']], 'la ligne garde son taux, sa règle et sa pièce, à la date du règlement');
		$this->assertTrue($eOperation['operation']->empty(), 'et n\'a pas d\'écriture liée');

	}

	public function testRecordedInvoiceImported(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, 'F-2027-01', 120.0, '2027-01-10');

		$this->record($eProof, [[self::SERVICE, 100.0, 20.0, 20.0]]);
		$this->createDebit($eThirdParty, 120.0, [$eProof]);
		$this->import();

		$this->assertVat(20.0, 0.0, 'l\'import paie la facture');

	}

	/** 100 € payés sur 230 € : 20 € à 20 % et 10 € à 10 %, chacun à proportion, puis le reste au centime. */
	public function testRecordedInvoiceTwoRatesInThreePayments(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, 'F-2027-01', 230.0, '2027-01-10', [['rate' => 20, 'base' => 100.0, 'amount' => 20.0], ['rate' => 10, 'base' => 100.0, 'amount' => 10.0]]);

		$this->record($eProof, [[self::SERVICE, 100.0, 20.0, 20.0], [self::SERVICE, 100.0, 10.0, 10.0]]);

		// 100 / 230 : 8,70 et 4,35
		$this->settle($eThirdParty, 100.0, [$eProof]);
		$this->assertEquals(['10' => 4.35, '20' => 8.7], $this->readRates(), 'chaque taux à proportion');

		// 200 / 230 : 17,39 et 8,70, moins ce qui précède
		$this->settle($eThirdParty, 100.0, [$eProof]);
		$this->assertEquals(['10' => 8.7, '20' => 17.39], $this->readRates(), 'le deuxième règlement');

		$this->settle($eThirdParty, 30.0, [$eProof]);
		$this->assertEquals(['10' => 10.0, '20' => 20.0], $this->readRates(), 'le dernier prend le reste');
		$this->assertVat(30.0, 0.0, 'la facture est payée');

	}

	/** Deux taux constatés à la clôture, que l'écriture de clôture ne garde pas : la pièce les donne. */
	public function testAccruedTwoRates(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, 'F-2026-12', 230.0, '2026-12-20', [['rate' => 20, 'base' => 100.0, 'amount' => 20.0], ['rate' => 10, 'base' => 100.0, 'amount' => 10.0]]);

		$this->accrue($eProof, self::GOODS);
		$this->open();
		$this->settle($eThirdParty, 230.0, [$eProof]);

		$this->assertVat(30.0, 0.0, 'la facture est payée');
		$this->assertEquals(['10' => 10.0, '20' => 20.0], $this->readRates(), 'chaque taux garde sa taxe');

	}

	/** Un bien immobilisé : 404 et 44562. */
	public function testAsset(): void {
		$this->checkAsset(\account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS);
	}

	/** Une prestation immobilisée attend au 44589 et revient au compte des immobilisations. */
	public function testAssetWaitingForPayment(): void {
		$this->checkAsset(\account\AccountSetting::VAT_BUY_PENDING_CLASS);
	}

	/** Un bien d'un fournisseur exigible au paiement attend au 44589, et revient au 44566. */
	public function testGoodsWaitingForPayment(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'BIEN-1', self::SUPPLIER, self::GOODS, 100.0, 20.0, \account\AccountSetting::VAT_BUY_PENDING_CLASS);

		$this->settle($eThirdParty, 120.0, document: 'BIEN-1');
		$this->assertVat(20.0, 0.0, 'le bien est payé');

	}

	// ------ Une dette soldée sans paiement

	/** 120 € au 401 : 100 € payés par la banque, 20 € abandonnés par le fournisseur au 75, sur lesquels aucun droit ne naît. */
	public function testDebtPartlyWaived(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);

		$eCashflow = $this->createDebit($eThirdParty, 100.0, []);
		$input = $this->getSettlementInput($eCashflow, 120.0, $eThirdParty, 'F-1');

		foreach(['accountNumber' => '758', 'accountLabel' => \account\AccountLabelLib::pad('758'), 'thirdParty' => '', 'date' => self::SETTLED_AT, 'description' => 'Abandon', 'document' => '', 'type' => \journal\Operation::CREDIT, 'amount' => '20', 'vatRate' => '0', 'vatValue' => '0', 'vatRule' => NULL] as $property => $value) {
			$input[$property][1] = $value;
		}

		$this->assertEquals([], $this->run('doAllocate', $input, 'bank/cashflow'), 'contrôle du décor : le règlement s\'enregistre');
		$this->assertVat(16.67, 3.33, 'seule la part payée bascule');

	}

	/** Une dette soldée par un produit, un effet à payer ou une autre dette du fournisseur : rien n'est payé, rien ne bascule. */
	public function testDebtSettledWithoutPayment(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();

		foreach(['F-1' => '758', 'F-2' => '403', 'F-3' => self::SUPPLIER] as $document => $account) {

			$this->createWaitingEntry($eThirdParty, $document, self::SUPPLIER, self::SERVICE, 100.0, 20.0);

			$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
			$this->createLine($hash, self::SUPPLIER, \journal\Operation::DEBIT, 120.0, 0.0, $eThirdParty, $document);
			$this->createLine($hash, $account, \journal\Operation::CREDIT, 120.0, 0.0, $eThirdParty, 'OD');

			SettlementLib::writeFlip($hash);
			$this->assertEquals(2, \journal\Operation::model()->whereHash($hash)->count(), 'contre le '.$account.', rien ne bascule');

		}

		$this->assertVat(0.0, 60.0, 'toute la TVA attend');

	}

	private function checkAsset(string $waiting): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'IMMO-1', self::ASSET_SUPPLIER, self::ASSET, 1000.0, 200.0, $waiting);

		$this->settle($eThirdParty, 1200.0, document: 'IMMO-1', supplier: self::ASSET_SUPPLIER);

		$measure = $this->read();
		$this->assertEquals([200.0, 0.0, 0.0], [$measure['44562'], $measure['44566'], $measure['waiting']], 'la TVA va au compte des immobilisations');
		$this->assertEquals(200.0, $measure['case'], 'et la déclaration la compte');

	}

	// ------ Les autres chemins du règlement

	public function testGroupOfTwoDates(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, 'F-2027-01', 120.0, '2027-01-10');

		$this->record($eProof, [[self::SERVICE, 100.0, 20.0, 20.0]]);
		$this->settleGroup($eThirdParty, [[50.0, '2027-01-14'], [70.0, '2027-01-15']], [$eProof], 2);

		$this->assertVat(20.0, 0.0, 'les deux opérations paient la facture');

		$this->assertEquals([['2027-01-14', 8.33], ['2027-01-15', 11.67]], $this->getFlipDates(), 'chacune bascule sa part');

	}

	public function testGroupOfOneDate(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, 'F-2027-01', 120.0, '2027-01-10');

		$this->record($eProof, [[self::SERVICE, 100.0, 20.0, 20.0]]);
		$this->settleGroup($eThirdParty, [[50.0, self::SETTLED_AT], [70.0, self::SETTLED_AT]], [$eProof], 1);

		$this->assertVat(20.0, 0.0, 'une seule écriture paie la facture');

	}

	public function testCashRegister(): void {
		$this->checkRegister(new \payment\Method());
	}

	/** Une carte de crédit suivie dans un cahier : le même import, un autre moyen de paiement. */
	public function testCardRegister(): void {

		$eMethod = \payment\MethodLib::getByFqn(\structure\StructureLib::getById($this->eStructure['id']), \payment\MethodLib::CARD);

		if($this->assertDecorPresent($eMethod->notEmpty(), 'le moyen de paiement carte')) {
			$this->checkRegister($eMethod);
		}

	}

	// ------ L'avoir

	/** Facture de 120 € et avoir de 24 € encore en attente, réglés pour 96 € : 16 € basculent. */
	public function testCreditNoteSettledTogether(): void {

		[$eThirdParty, $eProof, $eProofCredit] = $this->startCreditNote();

		$this->settle($eThirdParty, 96.0, [$eProof, $eProofCredit]);

		$this->assertVat(16.0, 0.0, 'le solde est payé');
		$this->assertEquals(0.0, $this->read()['401'], 'le fournisseur est soldé');

	}

	public function testCreditNoteSettledInTwoPayments(): void {

		[$eThirdParty, $eProof, $eProofCredit] = $this->startCreditNote();

		$this->settle($eThirdParty, 48.0, [$eProof, $eProofCredit]);
		$this->assertVat(8.0, 8.0, 'la moitié du solde');

		$this->settle($eThirdParty, 48.0, [$eProof, $eProofCredit]);
		$this->assertVat(16.0, 0.0, 'le reste du solde');

	}

	/** Deux montants inégaux : le payé de chaque pièce se déduit de sa TVA arrondie, et le dernier règlement prend le reste. */
	public function testCreditNoteSettledInUnequalPayments(): void {

		[$eThirdParty, $eProof, $eProofCredit] = $this->startCreditNote();

		$this->settle($eThirdParty, 23.01, [$eProof, $eProofCredit]);
		$this->settle($eThirdParty, 72.99, [$eProof, $eProofCredit]);
		$this->assertVat(16.0, 0.0, 'le solde est payé, au centime');

	}

	/** Le règlement ne porte que la facture : l'avoir, dont rien ne dit qu'il la réduit, attend. */
	public function testCreditNoteNotLinked(): void {

		[$eThirdParty, $eProof] = $this->startCreditNote();

		$this->settle($eThirdParty, 96.0, [$eProof]);

		// 96 / 120 de 20 € : le même montant, l'attente de la facture et celle de l'avoir se compensant
		$this->assertVat(16.0, 0.0, 'la facture bascule ce qui en est payé');

	}

	/** Un avoir reçu sur une facture non payée ne réduit pas une TVA jamais déduite. */
	public function testCreditNoteBeforePayment(): void {

		$this->startCreditNote();
		$this->assertVat(0.0, 16.0, 'rien n\'est déduit, rien n\'est repris');

	}

	// ------ Jamais plus que ce qui attend

	/** La structure a passé sa bascule à la main avant d'ouvrir l'exercice, sans tiers ni numéro de la facture. */
	public function testFlippedByHandBeforeOpening(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, 'F-2026-12', 120.0, '2026-12-20');

		$this->settle($eThirdParty, 120.0, [$eProof]);
		$this->createFlip(20.0, FALSE);
		$this->accrue($eProof, self::GOODS);
		$this->open();

		$this->assertVat(20.0, 0.0, 'la taxe n\'est déduite qu\'une fois');

	}

	/** L'avoir en attente réduit le solde du compte, sans réduire ce que la facture payée en entier bascule. */
	public function testInvoicePaidBesideItsCreditNote(): void {

		[$eThirdParty, $eProof] = $this->startCreditNote();

		$this->settle($eThirdParty, 120.0, [$eProof]);
		$this->assertVat(16.0, 0.0, 'l\'avoir a réduit la taxe que le paiement bascule');

	}

	/** Deux règlements avant l'ouverture : chacun bascule sa part à sa date. */
	public function testTwoPaymentsBeforeOpening(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, 'F-2026-12', 120.0, '2026-12-20');

		$this->setClock('2027-02-15 10:00:00');
		$this->settle($eThirdParty, 60.0, document: 'F-2026-12');
		$this->settle($eThirdParty, 60.0, document: 'F-2026-12', date: self::NEXT_PERIOD);
		$this->accrue($eProof, self::GOODS);
		$this->open();

		$this->assertEquals([[self::SETTLED_AT, 10.0], [self::NEXT_PERIOD, 10.0]], $this->getFlipDates(), 'la moitié à chaque date');
		$this->assertEquals(10.0, $this->read()['case'], 'janvier ne déduit que son règlement');

	}

	/** Les règlements d'autres fournisseurs ne se lisent pas à l'ouverture : 1 ou 6, autant de requêtes. */
	public function testOpeningReadsOnlyUsefulSettlements(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$hash = $this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::GOODS, 100.0, 20.0);
		\journal\Operation::model()->whereHash($hash)->update(['isOpening' => TRUE]);

		$eThirdPartyOther = $this->createSupplier();
		$count = function(): int {
			return count(\Database::capture(fn() => SettlementLib::writeOpeningFlips($this->getYear(2027))));
		};

		$this->createSettlementEntry($eThirdPartyOther, 'A-0', 10.0);
		$before = $count();

		for($i = 1; $i <= 5; $i++) {
			$this->createSettlementEntry($eThirdPartyOther, 'A-'.$i, 10.0);
		}

		$this->assertEquals($before, $count(), 'cinq règlements de plus, autant de requêtes');

	}

	/** Le numéro « 1 » porté en 2026 puis en 2027 : l'import sait laquelle des deux factures il règle, son numéro ne le dit pas. */
	public function testDocumentUsedAgainInTheNextYearImported(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();

		$this->accrue($this->createProof($eThirdParty, '1', 120.0, '2026-12-20'), self::GOODS);
		$this->open();
		$this->createWaitingEntry($eThirdParty, '1', self::SUPPLIER, self::GOODS, 50.0, 10.0);

		$this->createDebit($eThirdParty, 120.0, []);
		$this->import();

		$this->assertEquals(-60.0, $this->read()['401'], 'contrôle du décor : la facture de 2026 est payée');
		$this->assertVat(20.0, 10.0, 'sa TVA bascule, celle de 2027 attend');

	}

	// ------ Le paiement rejeté

	/** 60 € payés, rejetés, puis 120 € payés : la taxe d'une prestation est reprise au rejet. */
	public function testRejectedService(): void {
		$this->checkRejected(self::SERVICE, 0.0);
	}

	/** Celle d'un bien reste déduite, et le paiement suivant ne bascule que le reste. */
	public function testRejectedGoods(): void {
		$this->checkRejected(self::GOODS, 10.0);
	}

	/** 60 € payés et 120 € rejetés : la reprise s'arrête à ce qui a basculé. */
	public function testRejectedForMoreThanPaid(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);

		$this->settle($eThirdParty, 60.0, document: 'F-1');
		$this->settle($eThirdParty, -120.0, document: 'F-1');
		$this->assertVat(0.0, 20.0, 'toute la TVA attend, et pas plus');

	}

	public function testRejectedGoodsPaidAgainInTwoPayments(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::GOODS, 100.0, 20.0);

		$this->settle($eThirdParty, 60.0, document: 'F-1');
		$this->settle($eThirdParty, -60.0, document: 'F-1');
		$this->settle($eThirdParty, 60.0, document: 'F-1');
		$this->assertVat(10.0, 10.0, 'la moitié est déjà basculée');

		$this->settle($eThirdParty, 60.0, document: 'F-1');
		$this->assertVat(20.0, 0.0, 'le reste');

	}

	/** Le rejet ne porte pas de numéro : sa lettre le réunit au règlement rejeté, dont la bascule dit la pièce. */
	public function testRejectedFoundByLettering(): void {

		[, $settlement, , $hash] = $this->startUnmatched();

		\journal\Operation::model()
			->whereHash('IN', [$settlement, $hash])
			->whereAccountLabel('LIKE', self::SUPPLIER.'%')
			->update(['lettering' => 'ZZ']);

		SettlementLib::writeFlip($hash);
		$this->assertVat(10.0, 30.0, 'la lettre mène à la facture');

	}

	/** Sans numéro, lettre ni justificatif : le seul règlement de ce montant est celui que la banque rend. */
	public function testRejectedFoundByAmount(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->createWaitingEntry($eThirdParty, 'F-2', self::SUPPLIER, self::SERVICE, 200.0, 40.0);
		$this->settle($eThirdParty, 60.0, document: 'F-1');
		$this->settle($eThirdParty, 240.0, document: 'F-2');

		$rejection = $this->settle($eThirdParty, -60.0);
		$this->assertVat(40.0, 20.0, 'la taxe de F-1 attend de nouveau');
		$this->assertEquals('Cashflow::allocated', $this->success, 'rien à signaler');

		$this->assertDeletion($rejection, NULL);
		$this->assertVat(50.0, 10.0, 'sans le rejet, F-1 est payée à moitié');

		// Déjà repris, le règlement n'est plus celui d'un second crédit
		$this->settle($eThirdParty, -60.0);
		$this->settle($eThirdParty, -60.0);
		$this->assertVat(40.0, 20.0, 'le second crédit ne reprend rien');

	}

	/** Payé le 20/12/2025, rejeté sans numéro le 12/01/2027 : un exercice entier les sépare. */
	public function testRejectedAfterAWholeYear(): void {

		$this->start();

		$eFinancialYear = $this->getYear(2026);
		unset($eFinancialYear['id']);
		$eFinancialYear->merge(['startDate' => '2025-01-01', 'endDate' => '2025-12-31']);
		\financialYear\FinancialYear::model()->insert($eFinancialYear);

		// Une pièce d'un exercice antérieur n'est reprise qu'une fois l'exercice ouvert
		\financialYear\FinancialYear::model()->whereId($this->getYear(2027)['id'])->update(['openDate' => '2027-01-02']);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$eThirdParty = $this->createSupplier();
		$hashes = [$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0), $this->settle($eThirdParty, 120.0, document: 'F-1')];
		\journal\Operation::model()->whereHash('IN', $hashes)->update(['financialYear' => $this->getYear(2025), 'date' => '2025-12-20']);

		$this->settle($eThirdParty, -120.0, date: '2027-01-12');

		$this->assertEquals([[$hashes[1], 20.0]], array_values(array_filter($this->getFlipsOf('F-1'), fn(array $flip) => $flip[1] > 0.0)), 'le règlement garde sa bascule');
		$this->assertEquals([-20.0], array_values(array_column(array_filter($this->getFlipsOf('F-1'), fn(array $flip) => $flip[1] < 0.0), 1)), 'le rejet la reprend');

	}

	/** Déjà repris en partie, le règlement n'est pas choisi ; postérieur au crédit, il n'en est pas l'origine. */
	public function testRejectedNotFoundByAmount(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdParty, 120.0, document: 'F-1');
		$this->settle($eThirdParty, -60.0, document: 'F-1');

		$this->settle($eThirdParty, -120.0, date: '2027-01-14');
		$this->assertSilent(10.0, 10.0, 'un crédit antérieur au règlement');

		$this->settle($eThirdParty, -120.0);
		$this->assertEquals('Cashflow::allocatedRejection', $this->success, 'le doute est dit');
		$this->assertVat(10.0, 10.0, 'rien de plus n\'est repris');

	}

	/** Deux règlements du même montant : aucun n'est choisi, l'enregistrement le dit, et le numéro écrit ensuite reprend. */
	public function testRejectedAmongTwoSettlements(): void {

		[, , , $hash] = $this->startUnmatched();

		$this->assertEquals([], $this->updateSettlement($hash, ['document' => 'F-2']), 'le numéro est indiqué au panneau');
		$this->assertVat(10.0, 30.0, 'la reprise est écrite');
		$this->assertEquals([-10.0], array_column(array_filter($this->getFlipsOf('F-2'), fn(array $flip) => $flip[0] === $hash), 1), 'sur F-2');

	}

	public function testRejectedAmongTwoSettlementsInPlace(): void {

		[, , , $hash] = $this->startUnmatched();

		$this->assertEquals([], $this->updateInPlace($hash, 'F-2'), 'le numéro est indiqué sur la ligne');
		$this->assertVat(10.0, 30.0, 'la reprise est écrite');

	}

	/** Un rejet d'une partie d'un règlement, ou d'un numéro inconnu : il se peut que ce soit le sien. */
	public function testRejectedForAnotherAmountOrDocument(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdParty, 120.0, document: 'F-1');

		foreach([[-60.0, ''], [-120.0, 'REJ-7']] as [$amount, $document]) {

			$rejection = $this->settle($eThirdParty, $amount, document: $document);
			$this->assertEquals('Cashflow::allocatedRejection', $this->success, 'le doute est dit');
			$this->assertVat(20.0, 0.0, 'rien n\'est repris');
			$this->assertDeletion($rejection, NULL);

		}

	}

	/** Un encaissement du fournisseur qui n'est pas un rejet, ou dont la taxe reste acquise, ne dit rien et ne reprend rien. */
	public function testCreditThatIsNoRejection(): void {

		$this->start();

		$eThirdPartyUnpaid = $this->createSupplier();
		$this->createWaitingEntry($eThirdPartyUnpaid, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdPartyUnpaid, -120.0);
		$this->assertSilent(0.0, 20.0, 'un fournisseur sans règlement basculé');

		// Le même montant que le règlement : un avoir du même montant, puis un trop-payé
		$eThirdPartyCredit = $this->createSupplier();
		$this->createWaitingEntry($eThirdPartyCredit, 'F-2', self::SUPPLIER, self::SERVICE, 20.0, 4.0);
		$this->settle($eThirdPartyCredit, 24.0, document: 'F-2');
		$this->createCreditNoteEntry($eThirdPartyCredit, 'AV-2');
		$this->settle($eThirdPartyCredit, -24.0);
		$this->assertSilent(0.0, 20.0, 'l\'avoir remboursé sans numéro');

		$eThirdPartyTwice = $this->createSupplier();
		$this->createWaitingEntry($eThirdPartyTwice, 'F-3', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdPartyTwice, 120.0, document: 'F-3');
		$hashFree = $this->createSettlementEntry($eThirdPartyTwice, 'F-3', 120.0);
		$this->settle($eThirdPartyTwice, -120.0);
		$this->assertSilent(20.0, 20.0, 'le trop-payé rendu');

		// Un avoir remboursé alors qu'une autre facture reste due : le compte n'est pas débiteur
		$eThirdPartyDue = $this->createSupplier();
		$this->createWaitingEntry($eThirdPartyDue, 'F-4', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdPartyDue, 120.0, document: 'F-4', doubted: [$hashFree]);
		$this->createWaitingEntry($eThirdPartyDue, 'F-5', self::SUPPLIER, self::SERVICE, 500.0, 100.0);
		$this->createCreditNoteEntry($eThirdPartyDue, 'AV-5');
		$this->settle($eThirdPartyDue, -24.0);
		$this->assertSilent(40.0, 116.0, 'l\'avoir remboursé, une autre facture due');

		$eThirdPartyGoods = $this->createSupplier();
		$this->createWaitingEntry($eThirdPartyGoods, 'F-6', self::SUPPLIER, self::GOODS, 100.0, 20.0);
		$this->settle($eThirdPartyGoods, 120.0, document: 'F-6', doubted: [$hashFree]);
		$this->settle($eThirdPartyGoods, -120.0);
		$this->assertSilent(60.0, 116.0, 'le paiement d\'un bien');

		// Deux biens payés du même montant : rien ne dit lequel est rejeté, et aucun ne se reprend
		$eThirdPartyBoth = $this->createSupplier();
		foreach(['F-7', 'F-8'] as $document) {
			$this->createWaitingEntry($eThirdPartyBoth, $document, self::SUPPLIER, self::GOODS, 100.0, 20.0);
			$this->settle($eThirdPartyBoth, 120.0, document: $document, doubted: [$hashFree]);
		}
		$this->settle($eThirdPartyBoth, -120.0);
		$this->assertSilent(100.0, 116.0, 'un des deux biens');

		// Deux avoirs remboursés ensemble : aucun n'est de ce montant, le compte débiteur le dit
		$eThirdPartyCredits = $this->createSupplier();
		$this->createWaitingEntry($eThirdPartyCredits, 'F-9', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdPartyCredits, 120.0, document: 'F-9', doubted: [$hashFree]);
		$this->createCreditNoteEntry($eThirdPartyCredits, 'AV-9');
		$this->createCreditNoteEntry($eThirdPartyCredits, 'AV-10');
		$this->settle($eThirdPartyCredits, -48.0);
		$this->assertSilent(112.0, 116.0, 'deux avoirs remboursés ensemble');

	}

	private function assertSilent(float $deductible, float $waiting, string $label): void {

		$this->assertEquals('Cashflow::allocated', $this->success, $label.' : rien n\'est signalé');
		$this->assertVat($deductible, $waiting, $label);

	}

	/** Deux factures payées de 60 €, puis 60 € rendus sans numéro. */
	private function startUnmatched(): array {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->createWaitingEntry($eThirdParty, 'F-2', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$settlement = $this->settle($eThirdParty, 60.0, document: 'F-1');
		$settlementOther = $this->settle($eThirdParty, 60.0, document: 'F-2');

		$hash = $this->settle($eThirdParty, -60.0);
		$this->assertVat(20.0, 20.0, 'rien ne dit lequel est rejeté');
		$this->assertEquals('Cashflow::allocatedRejection', $this->success, 'l\'enregistrement le dit');
		$this->assertTrue(\bank\AlertUi::getSuccess($this->success) !== NULL, 'le message existe');

		return [$eThirdParty, $settlement, $settlementOther, $hash];

	}

	/** Le rejet du mois suivant se reprend à sa date : la déclaration déposée de janvier ne change pas. */
	public function testRejectedInNextPeriod(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->createWaitingEntry($eThirdParty, 'F-2', self::SUPPLIER, self::SERVICE, 200.0, 40.0);
		$this->settle($eThirdParty, 60.0, document: 'F-1');

		$eDeclaration = $this->createDeclared();
		\journal\Operation::model()->whereAccountLabel('LIKE', self::VAT_DEDUCTIBLE.'%')->update(['vatDeclaration' => $eDeclaration]);
		$lines = $this->getDeclaredLines($eDeclaration);

		$this->setClock('2027-02-20 10:00:00');
		$this->settle($eThirdParty, -60.0, document: 'F-1', date: self::NEXT_PERIOD);
		$this->settle($eThirdParty, 240.0, document: 'F-2', date: self::NEXT_PERIOD);

		$this->assertEquals($lines, $this->getDeclaredLines($eDeclaration), 'les lignes déclarées en janvier restent');
		$this->assertEquals(10.0, $this->readCase('2027-01-01', '2027-01-31'), 'janvier garde sa case');
		$this->assertEquals([40.0, 10.0], [$this->readCase('2027-02-01', '2027-02-28'), RawLib::vatReversal(VatLib::getSearchForPeriod('2027-02-01', '2027-02-28'), 2)], 'février déduit 40 et reverse 10');

	}

	/** 60 € payés en janvier, rejetés en février sans autre achat : la reprise est au reversement, la ligne déductible reste à 0. */
	public function testRejectionIsDeclaredAsAReversal(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdParty, 60.0, document: 'F-1');

		$this->setClock('2027-02-20 10:00:00');
		$this->settle($eThirdParty, -60.0, document: 'F-1', date: self::NEXT_PERIOD);

		$this->assertForms('2027-02-01', '2027-02-28', deductible: 0.0, reversal: 10.0, net: 10.0);

		$search = VatLib::getSearchForPeriod('2027-02-01', '2027-02-28');
		$detail = RawLib::getVatReversalDetail($search);
		$this->assertEquals([10.0], array_column($detail['rejection'], 'amount'), 'la reprise a son origine');
		$this->assertEquals([[], 10.0, 0], [$detail['entered'], RawLib::getVatReversalTotal($detail), RawLib::getVatReversalEntered($search)->count()], 'elle est comptée une fois, sans l\'avis d\'une saisie');

		$body = new VatUi()->getVatReversalDetail($this->getYear(2027), $detail, 10.0, 10.0)->body;
		$this->assertTrue(str_contains($body, 'Règlements rejetés'), 'le panneau la nomme');
		$this->assertFalse(str_contains($body, 'Saisies sur le compte 44552'), 'et ne la donne pas pour une saisie');

		// Un crédit saisi à la main, avec un taux mais sans rien rendre à l'attente, garde l'avis
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
		$this->createLine($hash, \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS, \journal\Operation::CREDIT, 10.0, 20.0, new \thirdParty\ThirdParty(), 'OD');
		$this->createLine($hash, '6352', \journal\Operation::DEBIT, 10.0, 0.0, new \thirdParty\ThirdParty(), 'OD');
		\journal\Operation::model()->whereHash($hash)->update(['date' => self::NEXT_PERIOD]);

		$detail = RawLib::getVatReversalDetail($search);
		$this->assertEquals([1, 1, 20.0], [count($detail['rejection']), RawLib::getVatReversalEntered($search)->count(), RawLib::getVatReversalContext($detail)['vatReversal']], 'la saisie à part, et la somme des deux');

	}

	/** Le rejet dans la période du paiement : 10 déduits, 10 reversés, et la liquidation solde les deux comptes. */
	public function testRejectionInTheSamePeriod(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdParty, 60.0, document: 'F-1');
		$this->settle($eThirdParty, -60.0, document: 'F-1');

		$this->assertForms('2027-01-01', '2027-01-31', deductible: 10.0, reversal: 10.0, net: 0.0);

		$this->assertEquals([self::VAT_DEDUCTIBLE => -10.0, \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS => 10.0], $this->liquidate(), 'les deux comptes sont soldés');

		$this->settle($eThirdParty, 120.0, document: 'F-1');
		$this->assertForms('2027-01-01', '2027-01-31', deductible: 30.0, reversal: 10.0, net: -20.0);

	}

	/** Une immobilisation est reprise au rejet, en attente du paiement ou constatée à la clôture : son compte ne dit pas si c'est un bien. */
	public function testRejectedAsset(): void {

		$this->start();

		foreach([[\account\AccountSetting::VAT_BUY_PENDING_CLASS, 'IMMO-1', 200.0], [\account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, 'IMMO-2', 400.0]] as [$waiting, $document, $reversal]) {

			$eThirdParty = $this->createSupplier();
			$this->createWaitingEntry($eThirdParty, $document, self::ASSET_SUPPLIER, self::ASSET, 1000.0, 200.0, $waiting);
			$this->settle($eThirdParty, 1200.0, document: $document, supplier: self::ASSET_SUPPLIER);
			$this->settle($eThirdParty, -1200.0, document: $document, supplier: self::ASSET_SUPPLIER);
			$this->assertEquals($reversal, RawLib::vatReversal(VatLib::getSearchForPeriod('2027-01-01', '2027-01-31'), 2), $document.' : la TVA reversée, celle de la précédente comprise');

			$this->settle($eThirdParty, 1200.0, document: $document, supplier: self::ASSET_SUPPLIER);

		}

		$measure = $this->read();
		$this->assertEquals([800.0, 0.0], [$measure['44562'], $measure['waiting']], 'payées de nouveau : chacune est déduite deux fois et reversée une fois');

	}

	/** Une prestation et une immobilisation au même taux : chacune est reprise de ce qu'elle a basculé, puis payée de nouveau. */
	public function testRejectedServiceAndAssetAtTheSameRate(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$hash = $this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0, \account\AccountSetting::VAT_BUY_PENDING_CLASS);
		$eOperationBase = $this->createLine($hash, self::ASSET, \journal\Operation::DEBIT, 200.0, 20.0, $eThirdParty, 'F-1');
		$this->createLine($hash, \account\AccountSetting::VAT_BUY_PENDING_CLASS, \journal\Operation::DEBIT, 40.0, 0.0, $eThirdParty, 'F-1', $eOperationBase);
		$this->createLine($hash, self::SUPPLIER, \journal\Operation::CREDIT, 240.0, 0.0, $eThirdParty, 'F-1');

		$this->settle($eThirdParty, 180.0, document: 'F-1');
		$this->settle($eThirdParty, -180.0, document: 'F-1');
		$this->settle($eThirdParty, 360.0, document: 'F-1');

		$measure = $this->read();
		$this->assertEquals([0.0, 60.0, 0.0], [$measure['44566'], $measure['44562'], $measure['waiting']], '30 et 60 déduits, 30 reversés');

	}

	/** Le plan de l'exercice n'a pas le 44552 : il est ajouté depuis le plan générique, et le rejet est enregistré. */
	public function testRejectionWithoutTheReversalAccount(): void {

		$this->start();

		\account\Account::model()->whereClass(\account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS)->delete();
		\account\AccountLib::emptyCache($this->eStructure, $this->getYear(2027));

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdParty, 60.0, document: 'F-1');
		$this->settle($eThirdParty, -60.0, document: 'F-1');
		$this->assertVat(0.0, 20.0, 'la reprise est enregistrée');

	}

	/** Les trois formulaires : la ligne déductible, le reversement et la TVA nette, un crédit en négatif. */
	private function assertForms(string $from, string $to, float $deductible, float $reversal, float $net): void {

		$context = VatLib::getContext(\structure\StructureLib::getById($this->eStructure['id']), $this->getYear(2027), VatLib::getSearchForPeriod($from, $to)) + ['previousCredit' => 0.0, 'refundMinimum' => 760.0];

		foreach([Ca3_2027Lib::class, Ca12_2024Lib::class, Ca12a_2025Lib::class] as $cerfaClass) {

			$data = $cerfaClass::compute($context);

			$this->assertEquals([$deductible, $reversal, $net], [round($data['0702'], 2), round($data['0600'], 2), round(($data['8900'] ?? 0.0) - ($data['0705'] ?? 0.0), 2)], $cerfaClass.' : déductible, reversement, net');

		}

	}

	/** Les deux comptes dans les écritures de liquidation de janvier, débit positif. */
	private function liquidate(): array {

		$eStructure = \structure\StructureLib::getById($this->eStructure['id']);
		// Lu sur l'exercice pour choisir le formulaire
		\financialYear\FinancialYear::model()->whereId($this->getYear(2027)['id'])->update(['vatSystem' => \financialYear\FinancialYear::REEL_NORMAL, 'vatFrequency' => \financialYear\FinancialYear::MONTHLY]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		// Sans l'enregistrer : la période déclarée ne lirait plus que les lignes de la déclaration
		$eDeclaration = new Declaration([
			'from' => '2027-01-01',
			'to' => '2027-01-31',
			'cerfa' => Declaration::CA3,
			'cerfaYear' => 2027,
			'refundEvent' => NULL,
			'financialYear' => $this->getYear(2027),
		]);
		$eDeclaration['data'] = VatLib::getVatDataDeclaration($eStructure, $this->getYear(2027), VatLib::getSearchForPeriod('2027-01-01', '2027-01-31'), precision: 2);

		['cOperation' => $cOperation] = VatLib::generateOperationsFromDeclaration($eStructure, $eDeclaration);

		$signed = [self::VAT_DEDUCTIBLE => 0.0, \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS => 0.0];

		foreach($cOperation as $eOperation) {

			if(isset($signed[$eOperation['accountNumber']])) {
				$signed[$eOperation['accountNumber']] += ($eOperation['type'] === \journal\Operation::DEBIT ? 1 : -1) * $eOperation['amount'];
			}

		}

		return $signed;

	}

	/** Le règlement et son rejet se suppriment dans l'ordre inverse de leur enregistrement. */
	public function testDeletedWithItsRejection(): void {

		[, $settlement, $rejection] = $this->startRejected();

		$this->assertDeletion($settlement, 'rejection');
		$this->assertVat(0.0, 20.0, 'le règlement reste');

		$this->assertDeletion($rejection, NULL);
		$this->assertVat(20.0, 0.0, 'sans le rejet, la bascule est de nouveau entière');

		$this->assertDeletion($settlement, NULL);
		$this->assertVat(0.0, 20.0, 'sans règlement, la TVA attend');

	}

	/** Payée de nouveau, le rejet ne part qu'après le nouveau règlement. */
	public function testDeletedRejectionAfterANewPayment(): void {

		[$eThirdParty, , $rejection] = $this->startRejected();

		$settlementNew = $this->settle($eThirdParty, 120.0, document: 'F-1', date: '2027-01-16');

		$this->assertDeletion($rejection, 'settlement');
		$this->assertVat(20.0, 0.0, 'le rejet reste');

		$this->assertDeletion($settlementNew, NULL);
		$this->assertDeletion($rejection, NULL);
		$this->assertVat(20.0, 0.0, 'le premier règlement compte seul');

	}

	/** Payée en deux fois, puis un seul des deux paiements rejeté : le premier part, le second reste couvert. */
	public function testDeletedPaymentWithAnotherLeftForTheRejection(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$first = $this->settle($eThirdParty, 60.0, document: 'F-1');
		$second = $this->settle($eThirdParty, 60.0, document: 'F-1', date: '2027-01-16');
		$this->settle($eThirdParty, -60.0, document: 'F-1', date: '2027-01-17');
		$this->assertVat(10.0, 10.0, 'contrôle du décor : un paiement sur deux est rejeté');

		$this->assertDeletion($first, NULL);
		$this->assertVat(0.0, 20.0, 'le paiement restant est celui que le rejet reprend');
		$this->assertDeletion($second, 'rejection');

	}

	/** Payée deux fois et rejetée le même jour : le hash fait l'ordre des deux règlements, et l'un des deux se supprime toujours. */
	public function testDeletedRejectionBetweenTwoPaymentsOfTheSameDay(): void {

		[$eThirdParty, $settlement, $rejection] = $this->startRejected();

		$settlementNew = $this->renameHash($this->settle($eThirdParty, 120.0, document: 'F-1'), 'a');
		$settlement = $this->renameHash($settlement, 'b');

		$this->assertDeletion($settlementNew, 'rejection');
		$this->assertDeletion($rejection, 'settlement');

		$this->assertDeletion($settlement, NULL);
		$this->assertVat(0.0, 20.0, 'le règlement restant est rejeté');

		$this->assertDeletion($settlementNew, 'rejection');
		$this->assertDeletion($rejection, NULL);
		$this->assertVat(20.0, 0.0, 'le règlement restant compte seul');

	}

	/** La facture change une fois le règlement rejeté : le rejet part toujours en premier, puis le règlement. */
	public function testDeletedAfterTheInvoiceIsReduced(): void {

		[, $settlement, $rejection, $invoice] = $this->startRejected();

		$this->assertEquals([], $this->updateInvoice($invoice, 0.5), 'la facture passe à 60 €');
		$this->assertVat(0.0, 10.0, 'contrôle du décor : la TVA de 10 € attend');

		$this->checkDeletedInOrder($settlement, $rejection, 10.0, 0.0, 0.0, 10.0);

	}

	public function testDeletedAfterACreditNoteOfTheSameDocument(): void {

		[$eThirdParty, $settlement, $rejection] = $this->startRejected();

		$this->createCreditNoteEntry($eThirdParty, 'F-1');

		$this->checkDeletedInOrder($settlement, $rejection, 16.0, 0.0, 0.0, 16.0);

	}

	public function testDeletedAfterTheInvoiceIsRenumbered(): void {

		[, $settlement, $rejection, $invoice] = $this->startRejected();

		$this->assertEquals([], $this->updateBatch([$invoice], ['document' => 'F-9']), 'la facture change de numéro');

		$this->checkDeletedInOrder($settlement, $rejection, 0.0, 20.0, 0.0, 20.0);

	}

	/** Le formulaire déduit la TVA de la facture ressaisie sans attendre son paiement, comme à toute saisie. */
	public function testDeletedAfterTheInvoiceIsRecordedAgain(): void {

		[$eThirdParty, $settlement, $rejection, $invoice] = $this->startRejected();

		$this->assertEquals([], $this->run('doDelete', ['id' => (string)\journal\OperationLib::getByHash($invoice)->first()['id']], 'journal/operation'), 'la facture se supprime');
		$this->recordByForm($eThirdParty, 'F-1');
		$this->assertVat(20.0, 0.0, 'contrôle du décor : la facture ressaisie est déduite');

		$this->checkDeletedInOrder($settlement, $rejection, 20.0, 0.0, 20.0, 0.0);

	}

	/** Renumérotée puis payée de nouveau : le premier règlement ne paie plus rien, le second seul déduit. */
	public function testDeletedAfterTheInvoiceIsRenumberedAndPaidAgain(): void {

		[$eThirdParty, $settlement, $rejection, $invoice] = $this->startRejected();

		$this->assertEquals([], $this->updateBatch([$invoice], ['document' => 'F-9']), 'la facture change de numéro');
		$this->settle($eThirdParty, 120.0, document: 'F-9', date: '2027-01-16');
		$this->assertVat(20.0, 0.0, 'contrôle du décor : payée sous son nouveau numéro');

		$this->checkDeletedInOrder($settlement, $rejection, 20.0, 0.0, 20.0, 0.0);

	}

	/** Le rejet n'est pas supprimé, il change de pièce : le règlement est compté de nouveau aussi. */
	public function testUpdatedRejectionAfterTheInvoiceIsReduced(): void {

		[, , $rejection, $invoice] = $this->startRejected();

		$this->assertEquals([], $this->updateInvoice($invoice, 0.5), 'la facture passe à 60 €');
		$this->assertEquals([], $this->updateBatch([$rejection], ['document' => 'F-9']), 'le rejet change de numéro');
		$this->assertVat(10.0, 0.0, 'le règlement compte seul');

	}

	/** Deux rejets d'un même règlement, sur une facture ramenée à 60 € : le second reste, 60 € sont payés. */
	public function testDeletedOneOfTwoRejections(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$invoice = $this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdParty, 120.0, document: 'F-1');
		$first = $this->settle($eThirdParty, -60.0, document: 'F-1', date: '2027-01-16');
		$second = $this->settle($eThirdParty, -60.0, document: 'F-1', date: '2027-01-17');

		$this->assertEquals([], $this->updateInvoice($invoice, 0.5), 'la facture passe à 60 €');

		$this->assertDeletion($first, NULL);
		$this->assertVat(10.0, 0.0, '120 payés, 60 rejetés, pour 60 dus');

		$this->assertDeletion($second, NULL);
		$this->assertVat(10.0, 0.0, 'la TVA de la facture, pas plus');

	}

	/** Déclaré, le règlement garde sa bascule : son rejet part tant que la facture la couvre. */
	public function testDeletedRejectionOfADeclaredSettlement(): void {

		[, $settlement, $rejection] = $this->startRejected();
		$this->declare($settlement);
		$before = $this->getLines($settlement);

		$this->assertDeletion($rejection, NULL);
		$this->assertVat(20.0, 0.0, 'le règlement compte seul');
		$this->assertLinesKept($before, $settlement, 'le règlement déclaré n\'est pas réécrit');

	}

	public function testDeletedRejectionOfADeclaredSettlementAboveTheInvoice(): void {

		[, $settlement, $rejection, $invoice] = $this->startRejected();
		$this->declare($settlement);

		$this->assertEquals([], $this->updateInvoice($invoice, 0.5), 'la facture passe à 60 €');

		$this->assertDeletion($rejection, 'locked');
		// La déclaration de janvier ne compte plus que ses lignes : les comptes seuls
		$measure = $this->read();
		$this->assertEquals([0.0, 10.0], [$measure[self::VAT_DEDUCTIBLE], $measure['waiting']], 'le rejet reste, rien n\'est déduit en trop');

		$this->assertEquals([], $this->updateInvoice($invoice, 2.0), 'la facture revient à 120 €');
		$this->assertDeletion($rejection, NULL);
		$this->assertVat(20.0, 0.0, 'la facture couvre de nouveau le règlement');

	}

	/** Numéroté, le règlement est retenu comme déclaré, et la modification du rejet comme sa suppression. */
	public function testUpdatedRejectionOfAValidatedSettlementAboveTheInvoice(): void {

		[, $settlement, $rejection, $invoice] = $this->startRejected();
		\journal\Operation::model()->whereHash($settlement)->update(['number' => 1]);

		$this->assertEquals([], $this->updateInvoice($invoice, 0.5), 'la facture passe à 60 €');
		$this->assertDeletion($rejection, 'locked');
		$this->assertRefused(fn() => $this->updateBatch([$rejection], ['document' => 'F-9']));

	}

	/** Un rejet partiel d'un règlement déclaré : le compte d'attente ne porte plus que la moitié de sa TVA. */
	public function testDeletedPartialRejectionOfADeclaredSettlement(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->declare($this->settle($eThirdParty, 120.0, document: 'F-1'));
		$rejection = $this->settle($eThirdParty, -60.0, document: 'F-1');

		$this->assertDeletion($rejection, NULL);
		$this->assertVat(20.0, 0.0, 'le règlement compte seul');

	}

	/** Un premier rejet déclaré reste après le règlement qu'il reprend, quand le second est supprimé. */
	public function testDeletedRejectionBesideADeclaredOne(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdParty, 120.0, document: 'F-1');
		$first = $this->settle($eThirdParty, -60.0, document: 'F-1', date: '2027-01-16');
		$second = $this->settle($eThirdParty, -60.0, document: 'F-1', date: '2027-01-17');
		\journal\Operation::model()->whereHash($first)->update(['number' => 1]);

		$this->assertDeletion($second, NULL);
		$this->assertVat(10.0, 10.0, '120 payés, 60 rejetés');

	}

	/** Le règlement a trouvé sa facture par une lettre retirée depuis : sa bascule la nomme encore. */
	public function testDeletedRejectionOfASettlementWithoutDocument(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$invoice = $this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$settlement = $this->settle($eThirdParty, 120.0);
		$this->letter([$invoice, $settlement], 'ZZ');
		SettlementLib::writeFlip($settlement);
		$this->assertVat(20.0, 0.0, 'contrôle du décor : la lettre mène à la facture');

		\journal\Operation::model()->whereLettering('ZZ')->update(['lettering' => NULL, 'letteredAt' => NULL]);

		$rejection = $this->settle($eThirdParty, -120.0, document: 'F-1');
		$this->assertVat(0.0, 20.0, 'contrôle du décor : rejeté');

		$this->assertDeletion($rejection, NULL);
		$this->assertVat(20.0, 0.0, 'le règlement compte seul');

	}

	private function declare(string $hash): void {
		\journal\Operation::model()->whereHash($hash)->whereAccountLabel('LIKE', self::VAT_DEDUCTIBLE.'%')->update(['vatDeclaration' => $this->createDeclared()]);
	}

	/** Le rejet se supprime aussi depuis le livre-journal, avec le même effet ; la dissociation est fermée à l'engagement. */
	public function testDeletedFromTheJournal(): void {

		[, , $rejection, $invoice] = $this->startRejected();
		$this->assertEquals([], $this->updateInvoice($invoice, 0.5), 'la facture passe à 60 €');

		$cOperation = \journal\OperationLib::getByHash($rejection);
		$eCashflow = $cOperation->first()['cOperationCashflow']->first()['cashflow'];

		$this->assertEquals([\NotExpectedAction::class], $this->run('doDeallocate', ['id' => (string)$eCashflow['id'], 'action' => 'dissociate'], 'bank/cashflow'), 'la dissociation est refusée');
		$this->assertVat(0.0, 10.0, 'rien ne change');

		$this->assertEquals([], $this->run('doDelete', ['id' => (string)$cOperation->first()['id']], 'journal/operation'), 'la suppression passe');
		$this->assertTrue(\journal\OperationLib::getByHash($rejection)->empty(), 'le rejet n\'est plus là');
		$this->assertVat(10.0, 0.0, 'le règlement compte seul');

	}

	/** Le règlement est retenu, le rejet part, puis le règlement. */
	private function checkDeletedInOrder(string $settlement, string $rejection, float $deductible, float $waiting, float $deductibleLast, float $waitingLast): void {

		$this->assertDeletion($settlement, 'rejection');

		$this->assertDeletion($rejection, NULL);
		$this->assertVat($deductible, $waiting, 'le règlement compte seul');

		$this->assertDeletion($settlement, NULL);
		$this->assertVat($deductibleLast, $waitingLast, 'sans règlement, ce que porte la facture');

	}

	/** Tous les montants du panneau, taxe comprise, multipliés par `$ratio`. */
	private function updateInvoice(string $hash, float $ratio): array {

		$posted = $this->getForm($hash);

		foreach($posted as $name => $value) {

			if(preg_match('/^(amount|vatValue|amountIncludingVAT)\[/', $name) === 1 and $value !== '') {
				$posted[$name] = (string)round((float)$value * $ratio, 2);
			}

		}

		return $this->run('doUpdate', $this->getInputFromForm($posted), 'journal/operation');

	}

	private function recordByForm(\thirdParty\ThirdParty $eThirdParty, string $document): void {

		$input = ['financialYear' => (string)$this->getYear(2027)['id'], 'journalCode' => (string)$this->getJournalCode(-1.0)['id']];

		foreach([
			[self::SERVICE, \journal\Operation::DEBIT, 100.0, 20.0, 20.0, \journal\Operation::VAT_STD_DEDUCTIBLE],
			[self::SUPPLIER, \journal\Operation::CREDIT, 120.0, 0.0, 0.0, \journal\Operation::VAT_HC],
		] as $index => [$account, $type, $amount, $vatRate, $vatValue, $vatRule]) {

			foreach([
				'date' => '2027-01-10', 'accountNumber' => $account, 'accountLabel' => \account\AccountLabelLib::pad($account), 'description' => 'Facture ressaisie', 'document' => $document,
				'thirdParty' => $eThirdParty['id'], 'type' => $type, 'amount' => $amount, 'vatRate' => $vatRate, 'vatValue' => $vatValue, 'vatRule' => $vatRule,
			] as $property => $value) {
				$input[$property][$index] = (string)$value;
			}

		}

		$this->assertEquals([], $this->run('doCreate', $input, 'journal/operation'), 'la facture se saisit de nouveau');

	}

	/** Un avoir de 24 €, sa TVA en attente. */
	private function createCreditNoteEntry(\thirdParty\ThirdParty $eThirdParty, string $document, string $account = self::SERVICE, string $waiting = \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, float $vat = 4.0, string $date = '2027-01-10'): string {

		$hash = $this->createWaitingEntry($eThirdParty, $document, self::SUPPLIER, $account, $vat * 5, $vat, $waiting);
		$this->reverse($hash);
		\journal\Operation::model()->whereHash($hash)->update(['date' => $date]);
		SettlementLib::writeFlip($hash);

		return $hash;

	}

	/** Deux règlements sans rejet : chacun se supprime, dans n'importe quel ordre. */
	public function testDeletedFirstOfTwoPayments(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$settlement = $this->settle($eThirdParty, 60.0, document: 'F-1');
		$this->settle($eThirdParty, 60.0, document: 'F-1');

		$this->assertDeletion($settlement, NULL);
		$this->assertVat(10.0, 10.0, 'le second règlement compte seul');

	}

	/** Ouvert puis enregistré sans rien changer, le panneau laisse le règlement, son rejet et le nouveau règlement tels quels. */
	public function testUpdatedWithoutChange(): void {
		$this->checkUpdatedWithoutChange();
	}

	/** Le compte 44566 désigne un journal que le règlement n'a pas : aucune ligne ne le prend, la banque non plus. */
	public function testUpdatedWithoutChangeNorJournal(): void {

		$this->isJournalPosted = FALSE;
		$this->checkUpdatedWithoutChange();

	}

	private function checkUpdatedWithoutChange(): void {

		[$eThirdParty, $settlement, $rejection] = $this->startRejected();
		$settlementNew = $this->settle($eThirdParty, 120.0, document: 'F-1', date: '2027-01-16');

		$this->assertTrue(\account\AccountLib::askByClass(self::VAT_DEDUCTIBLE, $this->getYear(2027))['journalCode']->notEmpty(), 'contrôle du décor : le 44566 désigne un journal');

		foreach([
			'le règlement' => [$settlement, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, \journal\Operation::DEBIT],
			'le rejet' => [$rejection, \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS, \journal\Operation::CREDIT],
			'le nouveau règlement' => [$settlementNew, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, \journal\Operation::DEBIT],
		] as $name => [$hash, $account, $type]) {

			$before = $this->getLines($hash);
			$flipped = array_values(array_filter($before, fn(array $line) => \account\AccountLabelLib::isFromClass($line['accountLabel'], $account)));
			$this->assertEquals([[$type, 20.0, 20.0]], array_map(fn(array $line) => [$line['type'], $line['amount'], $line['vatRate']], $flipped), 'contrôle du décor : '.$name.' bascule 20 € à 20 %');
			$this->assertJournal($hash, $this->isJournalPosted ? $this->getJournalCode(-1.0)['id'] : NULL, 'contrôle du décor : '.$name);

			$this->assertEquals([], $this->updateSettlement($hash), $name.' s\'enregistre');
			$this->assertLinesKept($before, $hash, $name.' garde toutes ses colonnes');

		}

		$this->assertVat(20.0, 0.0, 'la facture reste payée');

	}

	/** Un achat payé avec la facture est au journal de son compte, que la banque suit : la bascule ne le lui retire pas. */
	public function testUpdatedWithAPurchaseWithoutChange(): void {

		$this->isJournalPosted = FALSE;
		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);

		$eCashflow = $this->createDebit($eThirdParty, 125.0, []);
		$input = $this->getSettlementInput($eCashflow, 120.0, $eThirdParty, 'F-1');

		foreach(array_filter($input, fn(mixed $values) => is_array($values) and array_key_exists(0, $values)) as $property => $values) {
			$input[$property][1] = ['accountNumber' => self::GOODS, 'accountLabel' => \account\AccountLabelLib::pad(self::GOODS), 'amount' => '5'][$property] ?? $values[0];
		}

		$this->assertEquals([], $this->run('doAllocate', $input, 'bank/cashflow'), 'contrôle du décor : le règlement et l\'achat');

		$hash = $this->getHash($eCashflow);
		$before = $this->getLines($hash);
		$journals = array_column($before, 'journalCode', 'accountNumber');
		$this->assertTrue($journals[self::GOODS] !== NULL and $journals['512'] !== NULL and $journals[self::VAT_DEDUCTIBLE] === NULL, 'contrôle du décor : l\'achat et la banque ont un journal, la bascule non : '.json_encode($journals));

		$this->assertEquals([], $this->updateSettlement($hash), 'le règlement s\'enregistre');
		$this->assertLinesKept($before, $hash, 'rien ne bouge');

	}

	/** Une charge sans journal et sa TVA saisie sur une ligne à part : la banque a pris le journal de cette TVA, et le garde. */
	public function testUpdatedWithVatOfItsOwnWithoutChange(): void {

		$this->isJournalPosted = FALSE;
		$this->start();

		$eCashflow = $this->createDebit($this->createSupplier(), 120.0, []);
		$input = $this->getSettlementInput($eCashflow, 100.0, new \thirdParty\ThirdParty(), 'F-1', self::SERVICE);

		foreach(array_filter($input, fn(mixed $values) => is_array($values) and array_key_exists(0, $values)) as $property => $values) {
			$input[$property][1] = ['accountNumber' => self::VAT_DEDUCTIBLE, 'accountLabel' => \account\AccountLabelLib::pad(self::VAT_DEDUCTIBLE), 'amount' => '20'][$property] ?? $values[0];
		}

		$this->assertEquals([], $this->run('doAllocate', $input, 'bank/cashflow'), 'contrôle du décor : la charge et sa TVA');

		$hash = $this->getHash($eCashflow);
		$before = $this->getLines($hash);
		$journals = array_column($before, 'journalCode', 'accountNumber');
		$this->assertTrue($journals[self::SERVICE] === NULL and $journals['512'] !== NULL, 'contrôle du décor : la banque a un journal, la charge non : '.json_encode($journals));

		$this->assertEquals([], $this->updateSettlement($hash), 'l\'écriture s\'enregistre');
		$this->assertLinesKept($before, $hash, 'rien ne bouge');

	}

	/** Le journal choisi dans le panneau vaut pour tout le groupe, puis le journal vidé aussi. */
	public function testUpdatedJournal(): void {

		$this->isJournalPosted = FALSE;
		[, $settlement, $rejection] = $this->startRejected();

		foreach([$settlement, $rejection] as $hash) {

			foreach([$this->getJournalCode(-1.0)['id'], NULL] as $journalCode) {

				$posted = $this->getForm($hash);
				$posted['journalCode'] = (string)$journalCode;

				$this->assertEquals([], $this->run('doUpdate', $this->getInputFromForm($posted), 'journal/operation'), 'la modification passe');
				$this->assertJournal($hash, $journalCode, 'le journal choisi');

			}

		}

	}

	/** Le numéro corrigé réécrit la bascule, au journal du règlement. */
	public function testUpdatedDocumentKeepsTheJournal(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->createWaitingEntry($eThirdParty, 'F-2', self::SUPPLIER, self::SERVICE, 100.0, 20.0);

		foreach([FALSE, TRUE] as $isJournalPosted) {

			$this->isJournalPosted = $isJournalPosted;

			$hash = $this->settle($eThirdParty, 60.0, document: 'F-1');
			$this->assertEquals([], $this->updateSettlement($hash, ['document' => 'F-2']), 'la modification passe');

			$this->assertEquals([[$hash, 10.0]], array_values(array_filter($this->getFlipsOf('F-2'), fn(array $flip) => $flip[0] === $hash)), 'la bascule suit la pièce');
			$this->assertJournal($hash, $isJournalPosted ? $this->getJournalCode(-1.0)['id'] : NULL, 'le règlement et sa bascule');

		}

	}

	private function assertJournal(string $hash, ?int $journalCode, string $message): void {

		$lines = $this->getLines($hash);

		$this->assertEquals(4, count($lines), $message.' : le tiers, la banque et les deux lignes de la bascule');
		$this->assertEquals([$journalCode], array_values(array_unique(array_column($lines, 'journalCode'), SORT_REGULAR)), $message.' : un seul journal pour les quatre lignes');

	}

	/** Au 44562, la ligne suit la même règle que le 44566. */
	public function testUpdatedAssetWithoutChange(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, '2154', 100.0, 20.0);
		$hash = $this->settle($eThirdParty, 120.0, document: 'F-1');

		$before = $this->getLines($hash);
		$this->assertTrue(array_any($before, fn(array $line) => \account\AccountLabelLib::isFromClass($line['accountLabel'], \account\AccountSetting::VAT_ASSET_CLASS)), 'contrôle du décor : la TVA est au 44562');

		$this->assertEquals([], $this->updateSettlement($hash), 'le règlement s\'enregistre');
		$this->assertLinesKept($before, $hash, 'rien ne bouge');

	}

	/** Une ligne de TVA saisie à la main, seule, avec son taux : le défaut n'est pas propre à la bascule. */
	public function testUpdatedVatEntryWithoutChange(): void {

		$this->start();

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
		$this->createLine($hash, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, \journal\Operation::DEBIT, 20.0, 20.0, new \thirdParty\ThirdParty(), 'OD-1');
		$this->createLine($hash, '658', \journal\Operation::CREDIT, 20.0, 0.0, new \thirdParty\ThirdParty(), 'OD-1');

		$before = $this->getLines($hash);

		$this->assertEquals([], $this->updateSettlement($hash), 'l\'écriture s\'enregistre');
		$this->assertLinesKept($before, $hash, 'rien ne bouge');

	}

	/** Nomme les colonnes qui ont bougé, plutôt que les deux groupes entiers. */
	private function assertLinesKept(array $before, string $hash, string $message): void {

		$after = $this->getLines($hash);
		$changes = [];

		foreach($before as $index => $line) {
			foreach($line as $property => $value) {
				if(($after[$index][$property] ?? NULL) !== $value) {
					$changes[] = [$line['accountLabel'], $property, $value, $after[$index][$property] ?? NULL];
				}
			}
		}

		$this->assertEquals(count($before), count($after), $message.' : le nombre de lignes');
		$this->assertEquals([], $changes, $message);

	}

	/**
	 * Les lignes d'un groupe, toutes colonnes comprises. La date de modification n'en est pas, ni l'identifiant et la date de
	 * création de la ligne de banque, que la modification recrée.
	 */
	private function getLines(string $hash): array {

		$lines = [];

		foreach(\journal\Operation::model()->select(\journal\Operation::model()->getProperties())->whereHash($hash)->getCollection() as $eOperation) {

			$line = array_map(fn(mixed $value) => ($value instanceof \Element) ? ($value['id'] ?? NULL) : $value, $eOperation->getArrayCopy());
			unset($line['updatedAt']);

			if(\account\AccountLabelLib::isFromClass($line['accountLabel'], \account\AccountSetting::BANK_ACCOUNT_CLASS)) {
				unset($line['id'], $line['createdAt']);
			}

			ksort($line);
			$lines[] = $line;

		}

		usort($lines, fn(array $a, array $b) => [$a['accountLabel'], $a['type']] <=> [$b['accountLabel'], $b['type']]);

		return $lines;

	}

	/** Le règlement rejeté change de numéro : refusé depuis le formulaire tant que le rejet est là. */
	public function testUpdatedDocumentWithItsRejection(): void {

		[, $settlement] = $this->startRejected();

		$this->assertRefused(fn() => $this->updateSettlement($settlement, ['document' => 'F-9']));

	}

	public function testUpdatedDocumentInPlaceWithItsRejection(): void {

		[, $settlement] = $this->startRejected();

		$this->assertRefused(fn() => $this->updateInPlace($settlement, 'F-9'));

	}

	/**
	 * 120 € payés par un associé et rejetés : ramené à 60 €, le règlement aurait basculé moins que le rejet n'a repris. Le
	 * montant d'un règlement par la banque est celui de son opération.
	 */
	public function testUpdatedAmountUnderItsRejection(): void {

		[$eThirdParty, $settlement] = $this->startAssociateSettlement('F-2027-01');
		$this->settle($eThirdParty, -120.0, document: 'F-2027-01');
		$this->assertVat(0.0, 20.0, 'contrôle du décor : payée puis rejetée');

		$this->assertRefused(fn() => $this->updateSettlement($settlement, ['amount' => '60']));

	}

	/** Deux règlements changés ensemble, dont un rejeté : aucun n'est écrit. */
	public function testUpdatedInBatchWithARejection(): void {

		[$eThirdParty, $settlement] = $this->startRejected();

		$this->createWaitingEntry($eThirdParty, 'F-2', self::SUPPLIER, self::SERVICE, 50.0, 10.0);
		$settlementOther = $this->settle($eThirdParty, 60.0, document: 'F-2');

		$this->assertRefused(fn() => $this->updateBatch([$settlementOther, $settlement], ['document' => 'F-9']));

	}

	/** Le tiers changé retire les lettres avant le refus : ce retrait ne doit pas être validé seul. */
	public function testUpdatedSupplierWithItsRejectionKeepsTheLetter(): void {

		[, $settlement, $rejection] = $this->startRejected();
		$this->letter([$settlement, $rejection], 'ZZ');

		$cOperation = \journal\OperationLib::getByHashes([$settlement]);
		$input = ['thirdParty' => (string)$this->createSupplier()['id']];

		$fails = [];

		try {
			\journal\OperationLib::updateByHash($cOperation, ['thirdParty'], $input);
		} catch(\FailAction $e) {
			$fails = $this->getFailNames($e->getFailWatch());
		}

		$this->assertEquals(['Operation::updateVatFlip'], $fails, 'la modification est refusée');
		$this->assertEquals(2, \journal\Operation::model()->whereLettering('ZZ')->count(), 'le règlement et son rejet gardent leur lettre');

	}

	/** Le libellé seul passe, et le numéro une fois le rejet supprimé. */
	public function testUpdatedOnceTheRejectionIsDeleted(): void {

		[, $settlement, $rejection] = $this->startRejected();

		$this->assertEquals([], $this->updateSettlement($settlement, ['description' => 'Un autre libellé']), 'le libellé seul passe');
		$this->assertVat(0.0, 20.0, 'le libellé ne change pas la bascule');

		$this->assertDeletion($rejection, NULL);
		$this->assertVat(20.0, 0.0, 'sans le rejet, le règlement compte');

		$this->assertEquals([], $this->updateSettlement($settlement, ['document' => 'F-9']), 'le numéro passe');
		$this->assertVat(0.0, 20.0, 'le règlement ne paie plus la facture');

	}

	/** Le règlement et son rejet changés ensemble : aucun ne laisse la bascule de l'autre. */
	public function testUpdatedTogetherWithItsRejection(): void {

		[, $settlement, $rejection] = $this->startRejected();

		$this->assertEquals([], $this->updateBatch([$settlement, $rejection], ['document' => 'F-9']), 'le numéro passe');
		$this->assertVat(0.0, 20.0, 'aucune bascule ne reste seule');

	}

	/** Déplacés ensemble vers une autre facture, dans les deux ordres de hash : le règlement se réécrit avant son rejet. */
	public function testMovedWithItsRejectionSettlementFirst(): void {
		$this->checkMovedWithItsRejection(['a', 'b']);
	}

	public function testMovedWithItsRejectionRejectionFirst(): void {
		$this->checkMovedWithItsRejection(['b', 'a']);
	}

	private function checkMovedWithItsRejection(array $prefixes): void {

		[$eThirdParty, $settlement, $rejection] = $this->startRejected();
		$this->createWaitingEntry($eThirdParty, 'F-2', self::SUPPLIER, self::SERVICE, 100.0, 20.0);

		[$settlement, $rejection] = array_map($this->renameHash(...), [$settlement, $rejection], $prefixes);

		$this->assertEquals([], $this->updateBatch([$settlement, $rejection], ['document' => 'F-2']), 'le numéro passe');
		$this->assertVat(0.0, 40.0, 'les deux factures attendent');
		$this->assertEquals([[$settlement, 20.0], [$rejection, -20.0]], $this->getFlipsOf('F-2'), 'le règlement et son rejet basculent la nouvelle facture');

		$this->assertDeletion($settlement, 'rejection');
		$this->assertDeletion($rejection, NULL);
		$this->assertVat(20.0, 20.0, 'le règlement paie la nouvelle facture');

	}

	/** Le même couple au numéro d'aucune facture, donc sans bascule, puis à celui d'une facture. */
	public function testMovedToAnInvoiceWithoutFlip(): void {

		[$eThirdParty, $settlement, $rejection] = $this->startRejected();
		[$settlement, $rejection] = array_map($this->renameHash(...), [$settlement, $rejection], ['b', 'a']);

		$this->assertEquals([], $this->updateBatch([$settlement, $rejection], ['document' => 'F-9']), 'le numéro passe');
		$this->assertEquals([], $this->getFlipsOf('F-9'), 'contrôle du décor : rien ne bascule');

		$this->assertEquals([], $this->updateBatch([$settlement, $rejection], ['document' => 'F-1']), 'le numéro revient');
		$this->assertEquals([[$settlement, 20.0], [$rejection, -20.0]], $this->getFlipsOf('F-1'), 'le règlement bascule, son rejet reprend');

	}

	/** Le rejet seul change de numéro, alors que la facture a été payée de nouveau. */
	public function testUpdatedRejectionAfterANewPayment(): void {

		[$eThirdParty, , $rejection] = $this->startRejected();
		$this->settle($eThirdParty, 120.0, document: 'F-1');

		$this->assertRefused(fn() => $this->updateBatch([$rejection], ['document' => 'F-9']));

	}

	private function renameHash(string $hash, string $prefix): string {

		$hashNew = $prefix.substr($hash, 1);

		\journal\Operation::model()->whereHash($hash)->update(['hash' => $hashNew]);
		\journal\OperationCashflow::model()->whereHash($hash)->update(['hash' => $hashNew]);

		return $hashNew;

	}

	/** Les bascules à ce numéro, par groupe, la reprise négative, un règlement avant son rejet. */
	private function getFlipsOf(string $document): array {

		$flips = \journal\Operation::model()
			->select(['hash', 'type', 'amount'])
			->whereDocument($document)
			->whereOperation(NULL)
			->where(\journal\ThirdPartyBalanceLib::getClassesCondition(PendingLib::WAITING_CLASSES))
			->getCollection()
			->makeArray(fn(\journal\Operation $eOperation) => [$eOperation['hash'], ($eOperation['type'] === \journal\Operation::CREDIT) ? $eOperation['amount'] : -$eOperation['amount']]);

		usort($flips, fn(array $a, array $b) => $b[1] <=> $a[1]);

		return $flips;

	}

	private function updateBatch(array $hashes, array $values): array {

		return $this->run('doUpdateProperty', [
			'ids' => array_map(fn(string $hash) => (string)\journal\OperationLib::getByHash($hash)->first()['id'], $hashes),
			'property' => array_keys($values),
		] + $values, 'journal/operation');

	}

	private function updateInPlace(string $hash, string $document): array {

		$eOperation = \journal\OperationLib::getByHash($hash)->find(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], self::SUPPLIER))->first();

		$this->guard('modification en place');

		$result = $this->runPage('/@module/journal/Operation/doQuick', 'POST', [
			'id' => (string)$eOperation['id'],
			'property' => 'document',
			'document' => $document,
		], 'journal/operation');

		$this->message = $this->getMessage('doQuick', $result);

		return $this->getFails($result);

	}

	/** Le geste est refusé et rien n'est écrit : `runPage()` dit en levant que la page a annulé. */
	private function assertRefused(\Closure $update): void {

		$message = '';
		$operationsBefore = $this->getWritten();

		try {
			$message = 'acceptée : '.json_encode($update());
		} catch(\Exception $e) {
			$message = $e->getMessage();
		}

		$this->assertTrue(str_contains($message, 'a annulé ce qu\'elle a écrit (["Operation::updateVatFlip"])'), 'la modification est refusée, et annulée : '.$message);
		$this->assertTrue($operationsBefore !== [], 'le décor a des écritures');
		$this->assertEquals($operationsBefore, $this->getWritten(), 'aucune écriture ne change');

	}

	/** @return array<int, array> Ce qu'une modification refusée pourrait avoir changé, par écriture */
	private function getWritten(): array {

		return \journal\Operation::model()
			->select(['id', 'hash', 'document', 'date', 'accountLabel', 'thirdParty', 'type', 'amount', 'lettering'])
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\journal\Operation $eOperation) => [
				'thirdParty' => $eOperation['thirdParty']->empty() ? NULL : $eOperation['thirdParty']['id'],
			] + $eOperation->extracts(['id', 'hash', 'document', 'date', 'accountLabel', 'type', 'amount', 'lettering']));

	}

	/** Payée puis rejetée, la facture se rouvre ; le rejet supprimé, sa bascule la retient de nouveau. */
	public function testRejectionReopensTheInvoice(): void {

		[, , $rejection, $invoice] = $this->startRejected();
		$this->assertEquals([0.0, 0.0], [PendingLib::getFlipped($invoice), PendingLib::getFlipped($rejection)], 'rejetée, rien n\'est retenu');

		$this->assertDeletion($rejection, NULL);
		$this->assertEquals(20.0, PendingLib::getFlipped($invoice), 'sans le rejet, la facture est retenue');

	}

	private function startRejected(): array {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$invoice = $this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$settlement = $this->settle($eThirdParty, 120.0, document: 'F-1');
		$rejection = $this->settle($eThirdParty, -120.0, document: 'F-1');
		$this->assertVat(0.0, 20.0, 'contrôle du décor : payée puis rejetée');

		return [$eThirdParty, $settlement, $rejection, $invoice];

	}

	private function assertDeletion(string $hash, ?string $reason): void {

		$this->assertEquals($reason, SettlementLib::getDeletionRefusal($hash)['reason'] ?? NULL, 'ce qui retient la suppression');

		$eCashflow = \journal\OperationLib::getByHash($hash)->first()['cOperationCashflow']->first()['cashflow'];

		$this->assertEquals(
			($reason === NULL) ? [] : ['Operation::deleteVatFlip'],
			$this->run('doDeallocate', ['id' => (string)$eCashflow['id'], 'action' => 'delete'], 'bank/cashflow'),
			($reason === NULL) ? 'la suppression passe' : 'la suppression est refusée'
		);

	}

	private function checkRejected(string $account, float $left): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, $account, 100.0, 20.0, \account\AccountSetting::VAT_BUY_PENDING_CLASS);

		$this->settle($eThirdParty, 60.0, document: 'F-1');
		$this->assertVat(10.0, 10.0, 'la moitié payée');

		$this->settle($eThirdParty, -60.0, document: 'F-1');
		$this->assertEquals(-120.0, $this->read()['401'], 'contrôle du décor : toute la facture est due');
		$this->assertVat($left, 20.0 - $left, 'le paiement est rejeté');

		$this->settle($eThirdParty, 120.0, document: 'F-1');
		$this->assertVat(20.0, 0.0, 'payée en entier, sa taxe et pas plus');

	}

	// ------ L'avoir sous le numéro de sa facture

	public function testRefundUnderTheInvoiceDocument(): void {
		$this->checkRefund(\account\AccountSetting::VAT_BUY_PENDING_CLASS);
	}

	public function testRefundOfGoodsUnderTheInvoiceDocument(): void {
		$this->checkRefund(\account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS);
	}

	/** Une facture de 120 € payée, son avoir de 24 € remboursé : ni l'un ni l'autre n'est un rejet, chacun se supprime. */
	private function checkRefund(string $waiting): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$account = ($waiting === \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS) ? self::GOODS : self::SERVICE;
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, $account, 100.0, 20.0, $waiting);
		$settlement = $this->settle($eThirdParty, 120.0, document: 'F-1');

		$this->createCreditNoteEntry($eThirdParty, 'F-1', $account, $waiting);
		$refund = $this->settle($eThirdParty, -24.0, document: 'F-1');

		$this->assertEquals(0.0, $this->read()['401'], 'contrôle du décor : le fournisseur est soldé');
		$this->assertVat(16.0, 0.0, 'la facture payée, l\'avoir remboursé');

		$this->assertDeletion($settlement, NULL);
		$this->assertDeletion($refund, NULL);
		$this->assertVat(0.0, 16.0, 'rien n\'est réglé');

	}

	/** Le remboursement de l'avoir laisse la facture payée : son rejet reprend toute sa TVA. */
	public function testRejectionAfterARefundOfTheSameDocument(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdParty, 120.0, document: 'F-1');
		$credit = $this->createCreditNoteEntry($eThirdParty, 'F-1');
		$this->settle($eThirdParty, -24.0, document: 'F-1');

		$rejection = $this->settle($eThirdParty, -120.0, document: 'F-1');
		$this->assertVat(0.0, 16.0, 'la facture attend, nette de l\'avoir');

		$this->assertDeletion($rejection, NULL);
		$this->settle($eThirdParty, 24.0, document: 'F-1');
		$this->assertVat(16.0, 0.0, 'le remboursement rejeté, rien ne bouge');

	}

	/** Un avoir seul : la taxe d'une facture que rien ne montre a été déduite, il la reprend. Son remboursement ne bascule rien. */
	public function testRefundAndItsRejectionMoveNothing(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createCreditNoteEntry($eThirdParty, 'AV-1');
		$this->assertVat(-4.0, 0.0, 'l\'avoir reprend sa taxe');

		$refund = $this->settle($eThirdParty, -24.0, document: 'AV-1');
		$this->assertVat(-4.0, 0.0, 'remboursé');
		$this->settle($eThirdParty, 24.0, document: 'AV-1');
		$this->assertVat(-4.0, 0.0, 'le remboursement rejeté');

		$this->assertDeletion($refund, NULL);
		$this->assertVat(-4.0, 0.0, 'le remboursement supprimé avant son rejet');

	}

	// ------ L'avoir reprend la taxe déjà déduite, à sa date (BOI-TVA-DED-40-10-20, § 80)

	/** Les attendus calculés à la main, puis la facture payée et créditée dans d'autres ordres. Prestation à 20 %, 120 € TTC. */
	public function testCreditNoteReducesTheDeduction(): void {

		$this->start();

		foreach([\account\AccountSetting::VAT_BUY_PENDING_CLASS, \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS] as $waiting) {

			foreach(['F-1' => 'au numéro de la facture', 'AV-1' => 'non relié'] as $document => $label) {

				foreach([
					'payée, avoir, remboursé' => [['pay', 120.0, 20.0, 0.0], ['credit', 4.0, 16.0, 0.0], ['refund', 24.0, 16.0, 0.0]],
					'à moitié payée, avoir' => [['pay', 60.0, 10.0, 10.0], ['credit', 4.0, 10.0, 6.0]],
					'à moitié payée, avoir de 96' => [['pay', 60.0, 10.0, 10.0], ['credit', 16.0, 4.0, 0.0]],
					'avoir, payée' => [['credit', 4.0, 0.0, 16.0], ['pay', 120.0, 16.0, 0.0]],
					'avoir, le net payé' => [['credit', 4.0, 0.0, 16.0], ['pay', 96.0, 16.0, 0.0]],
					'deux avoirs, puis le reste payé' => [['pay', 60.0, 10.0, 10.0], ['credit', 4.0, 10.0, 6.0], ['credit', 8.0, 8.0, 0.0], ['pay', 60.0, 8.0, 0.0]],
					'payée, avoir, rejetée, payée' => [['pay', 120.0, 20.0, 0.0], ['credit', 4.0, 16.0, 0.0], ['pay', -120.0, 0.0, 16.0], ['pay', 120.0, 16.0, 0.0]],
					'payée, rejetée, avoir, payée' => [['pay', 120.0, 20.0, 0.0], ['pay', -120.0, 0.0, 20.0], ['credit', 4.0, 0.0, 16.0], ['pay', 120.0, 16.0, 0.0]],
					'payée, avoir, remboursé, rejetée' => [['pay', 120.0, 20.0, 0.0], ['credit', 4.0, 16.0, 0.0], ['refund', 24.0, 16.0, 0.0], ['pay', -120.0, 0.0, 16.0]],
				] as $suite => $steps) {
					$this->checkCreditNoteSteps($steps, $document, $waiting, $waiting.', '.$label.' : '.$suite);
				}

			}

		}

	}

	private function checkCreditNoteSteps(array $steps, string $document, string $waiting, string $label): void {

		$eThirdParty = $this->createSupplier();
		$account = ($waiting === \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS) ? self::GOODS : self::SERVICE;

		$before = $this->read();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, $account, 100.0, 20.0, $waiting);

		// La déduction d'un bien reste acquise au rejet : ce qu'il porte attend au 44586, et se rejoue au 44589
		if($account === self::GOODS and array_any($steps, fn(array $step) => $step[1] < 0.0)) {
			return;
		}

		foreach($steps as $index => [$step, $amount, $deductible, $waitingLeft]) {

			$date = '2027-01-'.(11 + $index);

			match($step) {
				'pay' => $this->settle($eThirdParty, $amount, document: 'F-1', date: $date),
				'refund' => $this->settle($eThirdParty, -$amount, document: $document, date: $date),
				'credit' => $this->createCreditNoteEntry($eThirdParty, $document.(($document === 'AV-1') ? '-'.$index : ''), $account, $waiting, $amount, $date),
			};

			$measure = $this->read();
			$this->assertEquals(
				[$deductible, $waitingLeft, $deductible],
				array_map(fn(string $key) => round($measure[$key] - $before[$key], 2), [self::VAT_DEDUCTIBLE, 'waiting', 'case']),
				$label.', étape '.($index + 1).' : déductible, attente, déclarée'
			);

		}

	}

	/** Le cas b : 20 au paiement, 4 en moins à l'avoir, et la taxe du paiement ne bouge pas. */
	public function testCreditNoteIsReversedAtItsOwnDate(): void {

		[$eThirdParty, , $rejection] = $this->startRejected();

		$creditNote = $this->createCreditNoteEntry($eThirdParty, 'F-1', date: '2027-02-03');
		$this->assertEquals([], $this->getReversals($creditNote), 'la taxe attend encore : rien à reprendre');

		$this->assertDeletion($rejection, NULL);

		$this->assertEquals([[self::SETTLED_AT, 20.0]], $this->getFlipDates(), 'déduite au paiement');
		$this->assertEquals([['2027-02-03', 4.0, 20.0, 'F-1', $eThirdParty['id']]], $this->getReversals($creditNote), 'reprise à l\'avoir');

	}

	/** Date, montant, taux, numéro et fournisseur de ce qu'un groupe porte au 44552. */
	private function getReversals(string $hash): array {

		return array_values(\journal\Operation::model()
			->select(['date', 'amount', 'vatRate', 'document', 'thirdParty'])
			->whereHash($hash)
			->whereAccountLabel('LIKE', \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS.'%')
			->whereType(\journal\Operation::CREDIT)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\journal\Operation $eOperation) => [$eOperation['date'], $eOperation['amount'], $eOperation['vatRate'], $eOperation['document'], $eOperation['thirdParty']->empty() ? NULL : $eOperation['thirdParty']['id']]));

	}

	public function testCreditNoteOfTwoRates(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createEntryOfRates($eThirdParty, 'F-1', [[100.0, 20.0, 20.0], [100.0, 5.5, 5.5]]);
		$this->settle($eThirdParty, 225.5, document: 'F-1');
		$this->assertVat(25.5, 0.0, 'contrôle du décor : payée');

		$creditNote = $this->createEntryOfRates($eThirdParty, 'AV-1', [[20.0, 20.0, 4.0], [40.0, 5.5, 2.2]], isCreditNote: TRUE);
		$this->assertVat(19.3, 0.0, 'chaque taux reprend sa part');
		$this->assertEquals([4.0, 2.2], array_column($this->getReversals($creditNote), 1), 'une reprise par taux');

		// Un seul des deux taux attend encore : l'avoir n'en dispose pas pour l'autre
		$eThirdPartyOther = $this->createSupplier();
		$this->createEntryOfRates($eThirdPartyOther, 'F-2', [[100.0, 20.0, 20.0]]);
		$this->settle($eThirdPartyOther, 120.0, document: 'F-2');
		$this->createEntryOfRates($eThirdPartyOther, 'F-3', [[100.0, 5.5, 5.5]]);
		$this->createEntryOfRates($eThirdPartyOther, 'AV-2', [[20.0, 20.0, 4.0]], isCreditNote: TRUE);
		$this->assertVat(35.3, 5.5, 'l\'attente à 5,5 % ne cache pas la taxe à 20 %');

	}

	/** @param list<array{float, float, float}> $lines Base, taux et taxe */
	private function createEntryOfRates(\thirdParty\ThirdParty $eThirdParty, string $document, array $lines, bool $isCreditNote = FALSE): string {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		foreach($lines as [$base, $vatRate, $vat]) {
			$eOperationBase = $this->createLine($hash, self::SERVICE, \journal\Operation::DEBIT, $base, $vatRate, $eThirdParty, $document);
			$this->createLine($hash, \account\AccountSetting::VAT_BUY_PENDING_CLASS, \journal\Operation::DEBIT, $vat, 0.0, $eThirdParty, $document, $eOperationBase);
		}

		$this->createLine($hash, self::SUPPLIER, \journal\Operation::CREDIT, array_sum(array_column($lines, 0)) + array_sum(array_column($lines, 2)), 0.0, $eThirdParty, $document);

		if($isCreditNote) {
			$this->reverse($hash);
			SettlementLib::writeFlip($hash);
		}

		return $hash;

	}

	public function testCreditNoteWithoutVat(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdParty, 120.0, document: 'F-1');

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
		$this->createLine($hash, self::SERVICE, \journal\Operation::CREDIT, 24.0, 0.0, $eThirdParty, 'F-1');
		$this->createLine($hash, self::SUPPLIER, \journal\Operation::DEBIT, 24.0, 0.0, $eThirdParty, 'F-1');
		SettlementLib::writeFlip($hash);

		$this->assertVat(20.0, 0.0, 'net de taxe, il ne réduit rien');
		$this->settle($eThirdParty, -24.0, document: 'F-1');

	}

	/** La limite écrite : une autre facture due du même fournisseur cache la reprise jusqu'à son paiement. */
	public function testCreditNoteHiddenByAnotherInvoice(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdParty, 120.0, document: 'F-1');
		$this->createWaitingEntry($eThirdParty, 'F-2', self::SUPPLIER, self::SERVICE, 100.0, 20.0);

		$this->createCreditNoteEntry($eThirdParty, 'AV-1');
		$this->assertVat(20.0, 16.0, 'l\'attente de F-2 le couvre');

		$this->settle($eThirdParty, 120.0, document: 'F-2');
		$this->assertVat(36.0, 0.0, 'F-2 payée, la taxe des trois pièces');

	}

	/** L'avoir au numéro de F-1 ne se sert pas de ce que F-2 attend. */
	public function testCreditNoteOfOneInvoiceAmongTwo(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->createWaitingEntry($eThirdParty, 'F-2', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdParty, 120.0, document: 'F-1');

		$creditNote = $this->createCreditNoteEntry($eThirdParty, 'F-1');
		$this->assertVat(16.0, 20.0, 'F-1 nette de son avoir, F-2 entière');
		$before = $this->getLines($creditNote);

		$settlement = $this->settle($eThirdParty, 60.0, document: 'F-2');
		$this->assertVat(26.0, 10.0, 'F-2 à moitié payée');

		$this->assertDeletion($settlement, NULL);
		$this->assertVat(16.0, 20.0, 'F-2 attend de nouveau');
		$this->assertLinesKept($before, $creditNote, 'l\'avoir de F-1 n\'est pas réécrit');

	}

	public function testDeletedCreditNote(): void {

		foreach(['F-1', 'AV-1'] as $document) {

			[$eThirdParty, , $creditNote] = $this->startCredited($document);

			$this->assertEquals([], $this->deleteEntry($creditNote), 'l\'avoir se supprime');
			$this->assertVat(20.0, 0.0, $document.' : la facture payée, sans avoir');

			// Enregistré avant le paiement, il avait borné la bascule
			$this->createWaitingEntry($eThirdParty, 'F-2', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
			$creditNoteOther = $this->createCreditNoteEntry($eThirdParty, ($document === 'F-1') ? 'F-2' : 'AV-2');
			$this->settle($eThirdParty, 120.0, document: 'F-2', date: '2027-01-16');
			$this->assertVat(36.0, 0.0, $document.' : la bascule de F-2 est nette de l\'avoir');

			$this->assertEquals([], $this->deleteEntry($creditNoteOther), 'le second avoir aussi');
			$this->assertVat(40.0, 0.0, $document.' : le paiement bascule toute la taxe de F-2');

			$this->restart();

		}

	}

	public function testDeletedSettlementUnderACreditNote(): void {

		foreach(['F-1', 'AV-1'] as $document) {

			[, $settlement, $creditNote] = $this->startCredited($document);

			$this->assertDeletion($settlement, NULL);
			$this->assertVat(0.0, 16.0, $document.' : rien n\'est payé, l\'avoir ne reprend plus rien');
			$this->assertEquals([], $this->getReversals($creditNote), $document.' : sa reprise est effacée');

			$this->restart();

		}

	}

	public function testUpdatedCreditNote(): void {

		foreach(['F-1', 'AV-1'] as $document) {

			[$eThirdParty, $settlement, $creditNote] = $this->startCredited($document);
			$before = $this->getLines($settlement);

			$linesCredit = $this->getLines($creditNote);
			$this->assertEquals([], $this->updateInvoice($creditNote, 1.0), 'l\'avoir s\'enregistre sans changement');
			$this->assertVat(16.0, 0.0, $document.' : rien ne bouge');
			$this->assertEquals(count($linesCredit), count($this->getLines($creditNote)), $document.' : une seule reprise');

			$this->assertEquals([], $this->updateInvoice($creditNote, 0.5), 'ramené à 12 €');
			$this->assertVat(18.0, 0.0, $document.' : la reprise suit');

			$this->assertEquals([], $this->updateInvoice($creditNote, 4.0), 'porté à 48 €');
			$this->assertVat(12.0, 0.0, $document.' : la reprise suit encore');

			$this->assertEquals([], $this->updateBatch([$creditNote], ['document' => 'AV-9']), 'renuméroté');
			$this->assertVat(12.0, 0.0, $document.' : la même taxe, reprise une fois');
			$this->assertEquals(['AV-9'], array_column($this->getReversals($creditNote), 3), $document.' : au nouveau numéro');

			$eThirdPartyOther = $this->createSupplier();
			$this->createWaitingEntry($eThirdPartyOther, 'F-8', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
			$this->assertEquals([], $this->updateBatch([$creditNote], ['thirdParty' => (string)$eThirdPartyOther['id']]), 'chez un autre fournisseur');
			$this->assertVat(20.0, 12.0, $document.' : il réduit l\'attente de l\'autre');
			$this->assertEquals([], $this->getReversals($creditNote), $document.' : et ne reprend plus rien');

			$this->assertLinesKept($before, $settlement, $document.' : le règlement n\'a pas bougé');

			$this->restart();

		}

	}

	/** Le règlement déclaré garde sa bascule, l'avoir fait la différence. */
	public function testCreditNoteOfADeclaredSettlement(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$invoice = $this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$settlement = $this->settle($eThirdParty, 120.0, document: 'F-1');
		$rejection = $this->settle($eThirdParty, -120.0, document: 'F-1');
		$this->declare($settlement);
		$before = $this->getLines($settlement);

		$creditNote = $this->createCreditNoteEntry($eThirdParty, 'F-1', date: '2027-01-18');
		$this->assertDeletion($rejection, NULL);
		$this->assertLinesKept($before, $settlement, 'le règlement déclaré n\'est pas réécrit');
		$this->assertEquals([['2027-01-18', 4.0]], array_map(fn(array $line) => [$line[0], $line[1]], $this->getReversals($creditNote)), 'l\'avoir reprend');

		$measure = $this->read();
		$this->assertEquals([16.0, 0.0], [$measure[self::VAT_DEDUCTIBLE], $measure['waiting']], 'la facture nette d\'avoir');

	}

	/** La vraie saisie : l'écran des écritures, la TVA tapée au 44589. */
	public function testCreditNoteRecordedByThePage(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0, \account\AccountSetting::VAT_BUY_PENDING_CLASS);
		$this->settle($eThirdParty, 120.0, document: 'F-1');

		$this->assertEquals([], $this->recordCreditNote($eThirdParty, 'AV-1', 20.0), 'l\'avoir s\'enregistre');
		$this->assertVat(16.0, 0.0, 'il reprend sa taxe');

		// La TVA calculée par la saisie, au 44566 : l'avoir solde la facture
		$eThirdPartyOther = $this->createSupplier();
		$this->createWaitingEntry($eThirdPartyOther, 'F-2', self::SUPPLIER, self::SERVICE, 100.0, 20.0, \account\AccountSetting::VAT_BUY_PENDING_CLASS);
		$this->settle($eThirdPartyOther, 96.0, document: 'F-2');
		$this->assertEquals([], $this->recordCreditNote($eThirdPartyOther, 'F-2', 20.0, vatValue: 4.0), 'l\'avoir s\'enregistre');
		$this->assertVat(32.0, 0.0, 'la taxe restante bascule');

	}

	/** Un avoir à l'écran des écritures, de 24 € sauf autre taxe, sa TVA tapée au 44586, ou calculée par la saisie. */
	private function recordCreditNote(\thirdParty\ThirdParty $eThirdParty, string $document, float $vatRate, float $vatValue = 0.0, float $vat = 4.0): array {

		$input = ['financialYear' => (string)$this->getYear(2027)['id'], 'journalCode' => (string)$this->getJournalCode(-1.0)['id']];

		foreach(array_values(array_filter([
			[self::SERVICE, \journal\Operation::CREDIT, $vat * 5, $vatRate, $vatValue],
			($vatValue > 0.0) ? NULL : [\account\AccountSetting::VAT_BUY_PENDING_CLASS, \journal\Operation::CREDIT, $vat, 0.0, 0.0],
			[self::SUPPLIER, \journal\Operation::DEBIT, $vat * 6, 0.0, 0.0],
		])) as $index => [$account, $type, $amount, $rate, $vatLine]) {

			foreach([
				'date' => '2027-01-18', 'accountNumber' => $account, 'accountLabel' => \account\AccountLabelLib::pad($account), 'description' => 'Avoir', 'document' => $document,
				'thirdParty' => $eThirdParty['id'], 'type' => $type, 'amount' => $amount, 'vatRate' => $rate, 'vatValue' => $vatLine, 'vatRule' => ($vatLine > 0.0) ? \journal\Operation::VAT_STD_DEDUCTIBLE : \journal\Operation::VAT_HC,
			] as $property => $value) {
				$input[$property][$index] = (string)$value;
			}

		}

		return $this->run('doCreate', $input, 'journal/operation');

	}

	/** Le détail de la ligne 14 donne à l'avoir son origine, comptée une fois et sans l'avis d'une déduction à tort. */
	public function testCreditNoteIsDeclaredAsAReversal(): void {

		$this->startCredited('F-1', self::NEXT_PERIOD);

		$this->assertForms('2027-02-01', '2027-02-28', deductible: 0.0, reversal: 4.0, net: 4.0);

		$search = VatLib::getSearchForPeriod('2027-02-01', '2027-02-28');
		$detail = RawLib::getVatReversalDetail($search);

		$this->assertEquals([4.0], array_column($detail['creditNote'], 'amount'), 'la reprise de l\'avoir');
		$this->assertEquals([[], [], [], 0], [$detail['rejection'], $detail['credit'], $detail['entered'], RawLib::getVatReversalEntered($search)->count()], 'ni un rejet, ni une saisie');
		$this->assertEquals([4.0, 4.0], [RawLib::getVatReversalTotal($detail), RawLib::getVatReversalContext($detail)['vatReversal']], 'comptée une fois');

		$body = new VatUi()->getVatReversalDetail($this->getYear(2027), $detail, 4.0, 4.0)->body;
		$this->assertEquals([TRUE, FALSE, FALSE], array_map(fn(string $title) => str_contains($body, $title), ['Avoirs de vos fournisseurs', 'Règlements rejetés', 'Saisies sur le compte 44552']), 'le panneau la nomme');

	}

	/** Les deux avoirs d'un fournisseur, repris au 44566 ou au 44552, dans un groupe et par date ; les colonnes communes à tous. */
	public function testReversalDetailInOneTable(): void {

		$row = fn(string $date, string $description, ?string $account, float $amount) => ['date' => $date, 'description' => $description, 'accountNumber' => $account, 'amount' => $amount];

		$detail = [
			'credit' => [$row('2027-01-05', 'A', '44566', 1.0), $row('2027-01-20', 'C', '44562', 3.0)],
			'disposal' => [$row('2027-01-08', 'Fiche', NULL, 5.0)],
			'selfConsumption' => [],
			'rejection' => [$row('2027-01-02', 'Rejet', '44552', 7.0)],
			'creditNote' => [$row('2027-01-10', 'B', '44552', 2.0)],
			'entered' => [],
		];

		$read = function(array $detail): array {

			$body = new VatUi()->getVatReversalDetail($this->getYear(2027), $detail, RawLib::getVatReversalTotal($detail), 18.0)->body;

			$document = new \DOMDocument();
			$document->loadHTML('<?xml encoding="utf-8"?>'.$body, LIBXML_NOERROR);
			$xpath = new \DOMXPath($document);

			$this->assertEquals(1, $xpath->query('//table')->length, 'un seul tableau');

			$rows = [];

			foreach($xpath->query('//table//tr') as $tr) {
				$cells = iterator_to_array($xpath->query('td', $tr), FALSE);
				$rows[] = [
					array_map(fn(\DOMElement $td) => trim($td->firstChild?->textContent ?? ''), $cells),
					array_sum(array_map(fn(\DOMElement $td) => (int)($td->getAttribute('colspan') ?: 1), $cells)),
				];
			}

			return $rows;

		};

		$money = \util\TextUi::money(...);

		$rows = $read($detail);
		$this->assertEquals([
			['Avoirs de vos fournisseurs'],
			['05/01/2027', 'A', '44566', $money(1.0)],
			['10/01/2027', 'B', '44552', $money(2.0)],
			['20/01/2027', 'C', '44562', $money(3.0)],
			['Sorties d\'immobilisations'],
			['08/01/2027', 'Fiche', '', $money(5.0)],
			['Règlements rejetés'],
			['02/01/2027', 'Rejet', '44552', $money(7.0)],
			['Total', $money(18.0)],
			['Montant pré-rempli, arrondi à l\'euro', $money(18.0, precision: 0)],
		], array_column($rows, 0), 'les groupes, puis le total');
		$this->assertEquals([4], array_values(array_unique(array_column($rows, 1))), 'chaque rang occupe les quatre colonnes');

		$rows = $read(['credit' => [], 'rejection' => [], 'creditNote' => []] + $detail);
		$this->assertEquals([3], array_values(array_unique(array_column($rows, 1))), 'sans aucun compte, trois colonnes');

	}

	/** 30 € payés avant la facture, puis 30 € validés ou déclarés, qui comptent les deux. */
	private function startExcess(string $account = self::SERVICE, string $document = 'F-1', bool $isLocked = TRUE, bool $isDeclared = TRUE, bool $isFromBank = TRUE): array {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$first = $isFromBank ? $this->settle($eThirdParty, 30.0, document: $document, date: '2027-01-08') : $this->createSettlementEntry($eThirdParty, $document, 30.0);
		$invoice = $this->createWaitingEntry($eThirdParty, $document, self::SUPPLIER, $account, 100.0, 20.0, \account\AccountSetting::VAT_BUY_PENDING_CLASS);
		$second = $this->settle($eThirdParty, 30.0, document: $document, doubted: $isFromBank ? [] : [$first]);

		if($isLocked and $isDeclared) {
			$this->declare($second);
		} else if($isLocked) {
			\journal\Operation::model()->whereHash($second)->update(['number' => 1]);
		}

		return [$first, $second, $eThirdParty, $invoice];

	}

	private function getExcessMessage(string $gesture, string $document = 'F-1', float $amount = 5.0): string {
		return $gesture.' La TVA que vous avez déduite sur la facture '.$document.' dépasse maintenant de '.\util\TextUi::money($amount).' celle de vos paiements. Cet écart sera pris en compte à votre prochain paiement de cette facture. Si vous ne payez plus rien, reversez ce montant sur votre prochaine déclaration, ligne « TVA antérieurement déduite à reverser ».';
	}

	private function deleteFromBank(string $hash, array $input = []): array {

		$eCashflow = \journal\OperationLib::getByHash($hash)->first()['cOperationCashflow']->first()['cashflow'];

		return $this->run('doDeallocate', ['id' => (string)$eCashflow['id'], 'action' => 'delete'] + $input, 'bank/cashflow');

	}

	private function deleteFromJournal(string $hash, array $input = []): array {
		return $this->run('doDelete', ['id' => (string)\journal\OperationLib::getByHash($hash)->first()['id'], 'hash' => $hash] + $input, 'journal/operation');
	}

	/** Figé, le second règlement garde 10 € de TVA quand le premier est supprimé : 5 € de trop, dits et non repris. */
	public function testDeletedSettlementLeavesAnExcess(): void {

		foreach([TRUE, FALSE] as $isDeclared) {

			foreach([
				'la banque' => fn(string $hash) => $this->deleteFromBank($hash),
				'la banque, depuis l\'écriture' => fn(string $hash) => $this->deleteFromBank($hash, ['origin' => 'operation']),
				'le livre-journal' => fn(string $hash) => $this->deleteFromJournal($hash),
				'le livre-journal, depuis l\'écriture' => fn(string $hash) => $this->deleteFromJournal($hash, ['origin' => 'operation']),
			] as $label => $delete) {

				$label .= $isDeclared ? ', déclaré' : ', validé';

				[$first, $second] = $this->startExcess(isDeclared: $isDeclared);

				$this->assertEquals([], $delete($first), $label.' : la suppression passe');
				$this->assertEquals($this->getExcessMessage('L\'écriture est supprimée.'), $this->message, $label.' : le message');
				$this->assertEquals([[$second, 10.0]], $this->getFlipsOf('F-1'), $label.' : la déduction reste');

				$this->restart();

			}

		}

	}

	public function testUpdatedSettlementLeavesAnExcess(): void {

		foreach([
			'le montant' => ['L\'écriture est modifiée.', 2.5, fn(string $hash) => $this->updateInvoice($hash, 0.5)],
			'le numéro' => ['L\'écriture est modifiée.', 5.0, fn(string $hash) => $this->setDocument($hash, 'F-9')],
			'le fournisseur' => ['L\'écriture est modifiée.', 5.0, fn(string $hash) => $this->updateSettlement($hash, ['thirdParty' => (string)$this->createSupplier()['id']])],
			'le fournisseur, en lot' => ['Les écritures sont modifiées.', 5.0, fn(string $hash) => $this->updateBatch([$hash], ['thirdParty' => (string)$this->createSupplier()['id']])],
			'le numéro, en lot' => ['Les écritures sont modifiées.', 5.0, fn(string $hash) => $this->updateBatch([$hash], ['document' => 'F-9'])],
			'le numéro, en place' => ['L\'écriture est modifiée.', 5.0, fn(string $hash) => $this->updateInPlace($hash, 'F-9')],
		] as $label => [$gesture, $amount, $update]) {

			// Le montant d'un règlement de la banque est celui de son opération : il ne se modifie qu'au journal
			[$first, $second] = $this->startExcess(isFromBank: $label !== 'le montant');

			$this->assertEquals([], $update($first), $label.' : la modification passe');
			$this->assertEquals($this->getExcessMessage($gesture, amount: $amount), $this->message, $label.' : le message');
			$this->assertTrue(in_array([$second, 10.0], $this->getFlipsOf('F-1'), TRUE), $label.' : la déduction reste');

			$this->restart();

		}

	}

	/** Le message ne vient que d'un geste qui rend trop forte une déduction que rien ne réécrit. */
	public function testNoExcess(): void {

		foreach([
			'le second se réécrit' => [['isLocked' => FALSE], 5.0, fn(array $hashes) => $this->deleteFromBank($hashes[0])],
			'un bien' => [['account' => self::GOODS], 10.0, fn(array $hashes) => $this->deleteFromBank($hashes[0])],
			'le libellé seul' => [[], 10.0, fn(array $hashes) => $this->updateSettlement($hashes[0], ['description' => 'Autre'])],
			'un règlement de plus, puis supprimé' => [[], 10.0, fn(array $hashes) => $this->deleteFromBank($this->settle($hashes[2], 30.0, document: 'F-1', date: '2027-01-17'))],
		] as $label => [$start, $flipped, $change]) {

			$hashes = $this->startExcess(...$start);

			$this->assertEquals([], $change($hashes), $label.' : le geste passe');
			$this->assertEquals(NULL, $this->message, $label.' : aucun message');
			$this->assertEquals([[$hashes[1], $flipped]], $this->getFlipsOf('F-1'), $label.' : la déduction');

			$this->restart();

		}

		// L'écart déjà dit n'est pas répété par un geste qui ne l'augmente pas
		[$first, , $eThirdParty, $invoice] = $this->startExcess();
		$this->assertEquals([], SettlementLib::readExcesses([$invoice])['suppliers'], 'une facture n\'est pas un paiement : rien à lire');
		$this->deleteFromBank($first);
		$third = $this->settle($eThirdParty, 12.0, document: 'F-1', date: '2027-01-17');
		$this->assertEquals([], $this->updateSettlement($third, ['description' => 'Autre']), 'le troisième s\'enregistre');
		$this->assertEquals(NULL, $this->message, 'l\'écart n\'est pas dit de nouveau');

	}

	/** Le numéro s'affiche encodé, chaque facture a sa phrase, et ce qu'un avoir a repris n'est pas à reverser de nouveau. */
	public function testExcessOfSeveralInvoices(): void {

		[$first] = $this->startExcess(document: 'F<b>1');
		$this->assertEquals([], $this->deleteFromBank($first), 'la suppression passe');
		$this->assertEquals($this->getExcessMessage('L\'écriture est supprimée.', 'F&lt;b&gt;1'), $this->message, 'le numéro est encodé');
		$this->restart();

		$this->start();
		$eThirdParty = $this->createSupplier();
		$hashes = [];

		foreach(['F-1', 'F-2'] as $document) {
			$hashes[] = $this->settle($eThirdParty, 30.0, document: $document, date: '2027-01-08');
			$this->createWaitingEntry($eThirdParty, $document, self::SUPPLIER, self::SERVICE, 100.0, 20.0, \account\AccountSetting::VAT_BUY_PENDING_CLASS);
			\journal\Operation::model()->whereHash($this->settle($eThirdParty, 30.0, document: $document))->update(['number' => 1]);
		}

		$this->assertEquals([], $this->updateBatch($hashes, ['document' => 'F-9']), 'les deux premiers renumérotés');
		$this->assertEquals([1, 1, 1], array_map(fn(string $text) => substr_count($this->message, $text), ['sur la facture F-1 dépasse', 'sur la facture F-2 dépasse', 'Ces écarts seront pris en compte']), 'une phrase par facture, puis la suite une fois');
		$this->restart();

		// 60 € payés avant, 60 € figés à 20 €, un avoir de 24 € qui en reprend 4 : 16 € déduits, 10 € payés
		$this->start();
		$eThirdParty = $this->createSupplier();
		$first = $this->settle($eThirdParty, 60.0, document: 'F-1', date: '2027-01-08');
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0, \account\AccountSetting::VAT_BUY_PENDING_CLASS);
		$this->declare($this->settle($eThirdParty, 60.0, document: 'F-1'));
		$creditNote = $this->createCreditNoteEntry($eThirdParty, 'F-1', date: '2027-01-18');
		$this->assertEquals([], $this->deleteFromBank($first), 'la suppression passe');
		$this->assertEquals([4.0], array_column($this->getReversals($creditNote), 1), 'l\'avoir reprend toujours 4 €');
		$this->assertEquals($this->getExcessMessage('L\'écriture est supprimée.', amount: 6.0), $this->message, 'ils sont déduits de l\'écart');

	}

	/** Une facture de 120 € payée, puis son avoir de 24 €. */
	private function startCredited(string $document, string $date = '2027-01-18'): array {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$settlement = $this->settle($eThirdParty, 120.0, document: 'F-1');
		$creditNote = $this->createCreditNoteEntry($eThirdParty, $document, date: $date);

		$measure = $this->read();
		$this->assertEquals([16.0, 0.0], [$measure[self::VAT_DEDUCTIBLE], $measure['waiting']], 'contrôle du décor : payée, puis l\'avoir');

		return [$eThirdParty, $settlement, $creditNote];

	}

	private function deleteEntry(string $hash): array {
		return $this->run('doDelete', ['id' => (string)\journal\OperationLib::getByHash($hash)->first()['id'], 'hash' => $hash], 'journal/operation');
	}

	private function restart(): void {
		\journal\Operation::model()->all()->delete();
		Declaration::model()->whereFrom('2027-01-01')->delete();
	}

	// ------ L'avoir qui solde sa facture, et l'avoir sans taux

	/**
	 * Les suites calculées à la main, 16 / 0 à la fin quel que soit l'ordre : l'avoir dont la TVA est déjà au 44566, au numéro de
	 * la facture, puis celui dont le taux ne se lit pas, aussi à un numéro à lui. Prestation de 120 €, avoir de 24 €.
	 */
	public function testCreditNoteCoversTheRest(): void {

		$this->start();

		foreach([
			'au 44566' => [FALSE, ['F-1'], [
				'60, avoir, 36' => [[60.0, 10.0, 10.0], [NULL, 6.0, 10.0], [36.0, 16.0, 0.0]],
				'avoir, 96' => [[NULL, -4.0, 20.0], [96.0, 16.0, 0.0]],
				'96, avoir' => [[96.0, 16.0, 4.0], [NULL, 16.0, 0.0]],
				'60, avoir, 60' => [[60.0, 10.0, 10.0], [NULL, 6.0, 10.0], [60.0, 16.0, 0.0]],
				'120, avoir, 24 rendus' => [[120.0, 20.0, 0.0], [NULL, 16.0, 0.0], [-24.0, 16.0, 0.0]],
				'96, avoir, rejet, 96' => [[96.0, 16.0, 4.0], [NULL, 16.0, 0.0], [-96.0, -4.0, 20.0], [96.0, 16.0, 0.0]],
			]],
			'sans taux' => [TRUE, ['F-1', 'AV-1'], [
				'120, avoir' => [[120.0, 20.0, 0.0], [NULL, 16.0, 0.0]],
				'avoir, 120' => [[NULL, 0.0, 16.0], [120.0, 16.0, 0.0]],
				'avoir, 96' => [[NULL, 0.0, 16.0], [96.0, 16.0, 0.0]],
				'60, avoir, 36' => [[60.0, 10.0, 10.0], [NULL, 10.0, 6.0], [36.0, 16.0, 0.0]],
			]],
		] as $kind => [$isBlind, $documents, $suites]) {

			foreach($documents as $document) {

				foreach($suites as $suite => $steps) {

					$eThirdParty = $this->createSupplier();
					$before = $this->read();
					$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);

					foreach($steps as $index => [$paid, $deductible, $waiting]) {

						$date = '2027-01-'.(11 + $index);

						if($paid === NULL) {
							$this->createUnlinkedCreditNote($eThirdParty, $document, $isBlind ? \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS : self::VAT_DEDUCTIBLE, $isBlind ? 0.0 : 20.0, $date);
						} else {
							$this->settle($eThirdParty, $paid, document: 'F-1', date: $date);
						}

						$this->assertGain($before, $deductible, $waiting, 'avoir '.$kind.' au numéro '.$document.', '.$suite.', étape '.($index + 1));

					}

				}

			}

		}

	}

	/** Un avoir de 24 € dont la TVA est tapée à part de la charge, à ce compte et à ce taux de charge. */
	private function createUnlinkedCreditNote(\thirdParty\ThirdParty $eThirdParty, string $document, string $vatAccount, float $vatRate, string $date = '2027-01-18'): string {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		$eOperationBase = $this->createLine($hash, self::SERVICE, \journal\Operation::CREDIT, 20.0, $vatRate, $eThirdParty, $document);
		$this->createLine($hash, $vatAccount, \journal\Operation::CREDIT, 4.0, 0.0, $eThirdParty, $document, ($vatAccount === self::VAT_DEDUCTIBLE) ? $eOperationBase : new \journal\Operation());
		$this->createLine($hash, self::SUPPLIER, \journal\Operation::DEBIT, 24.0, 0.0, $eThirdParty, $document);
		\journal\Operation::model()->whereHash($hash)->update(['date' => $date]);
		SettlementLib::writeFlip($hash);

		return $hash;

	}

	/** Ce que le déductible, l'attente et la déclaration ont gagné depuis `$before`. */
	private function assertGain(array $before, float $deductible, float $waiting, string $label): void {

		$measure = $this->read();

		$this->assertEquals(
			[$deductible, $waiting, $deductible],
			array_map(fn(string $key) => round($measure[$key] - $before[$key], 2), [self::VAT_DEDUCTIBLE, 'waiting', 'case']),
			$label.' : déductible, attente, déclarée'
		);

	}

	/** La taxe restante bascule dans l'avoir, à sa date : le règlement garde la sienne. L'avoir sans TVA solde de même. */
	public function testCreditNoteFlipsTheRestAtItsOwnDate(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$settlement = $this->settle($eThirdParty, 96.0, document: 'F-1');
		$before = $this->getLines($settlement);

		$creditNote = $this->createUnlinkedCreditNote($eThirdParty, 'F-1', self::VAT_DEDUCTIBLE, 20.0);
		$this->assertLinesKept($before, $settlement, 'le règlement n\'est pas réécrit');
		$this->assertEquals([[$settlement, 16.0], [$creditNote, 4.0]], $this->getFlipsOf('F-1'), 'le règlement, puis l\'avoir');
		$this->assertEquals(['2027-01-18'], array_unique(\journal\OperationLib::getByHash($creditNote)->getColumn('date')), 'à la date de l\'avoir');

		$lines = $this->getLines($creditNote);
		SettlementLib::writeFlip($creditNote);
		$this->assertLinesKept($lines, $creditNote, 'une bascule déjà écrite n\'est pas refaite');

		$eThirdPartyOther = $this->createSupplier();
		$this->createWaitingEntry($eThirdPartyOther, 'F-2', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdPartyOther, 96.0, document: 'F-2');
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
		$this->createLine($hash, self::SERVICE, \journal\Operation::CREDIT, 24.0, 0.0, $eThirdPartyOther, 'F-2');
		$this->createLine($hash, self::SUPPLIER, \journal\Operation::DEBIT, 24.0, 0.0, $eThirdPartyOther, 'F-2');
		SettlementLib::writeFlip($hash);
		$this->assertVat(36.0, 0.0, 'net de taxe, il solde la facture');

	}

	/** Ce qui n'est pas l'avoir de cette facture ne la solde pas. */
	public function testCreditNoteCoversItsInvoiceOnly(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdParty, 96.0, document: 'F-1');

		$this->createUnlinkedCreditNote($eThirdParty, 'AV-1', self::VAT_DEDUCTIBLE, 20.0);
		$this->assertVat(12.0, 4.0, 'à un autre numéro, la limite écrite');

		$this->createUnlinkedCreditNote($this->createSupplier(), 'F-1', self::VAT_DEDUCTIBLE, 20.0);
		$this->assertVat(8.0, 4.0, 'le même numéro chez un autre fournisseur');

		// Le compte d'un client en face : une compensation, pas un avoir
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
		$this->createLine($hash, '411', \journal\Operation::CREDIT, 24.0, 0.0, $eThirdParty, 'F-1');
		$this->createLine($hash, self::SUPPLIER, \journal\Operation::DEBIT, 24.0, 0.0, $eThirdParty, 'F-1');
		SettlementLib::writeFlip($hash);
		$this->assertVat(8.0, 4.0, 'une compensation ne bascule rien');

		// Deux factures au même numéro : rien ne dit laquelle il solde
		$eThirdPartyOther = $this->createSupplier();
		$this->createWaitingEntry($eThirdPartyOther, 'F-2', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->createWaitingEntry($eThirdPartyOther, 'F-2', self::SUPPLIER, self::SERVICE, 20.0, 4.0);
		$this->createUnlinkedCreditNote($eThirdPartyOther, 'F-2', self::VAT_DEDUCTIBLE, 20.0);
		$this->assertVat(4.0, 28.0, 'aucune des deux ne bascule');

		// La lettre dit laquelle est payée, pas laquelle l'avoir solde
		$this->restart();
		$this->start();
		$eThirdPartyLettered = $this->createSupplier();
		$paid = $this->createWaitingEntry($eThirdPartyLettered, 'F-3', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->createWaitingEntry($eThirdPartyLettered, 'F-3', self::SUPPLIER, self::SERVICE, 20.0, 4.0);
		$this->createUnlinkedCreditNote($eThirdPartyLettered, 'F-3', self::VAT_DEDUCTIBLE, 20.0);
		$settlement = $this->settle($eThirdPartyLettered, 96.0);
		$this->assertVat(-4.0, 24.0, 'contrôle du décor : sans lettre, rien ne bascule');
		$this->letter([$paid, $settlement], 'zz');
		SettlementLib::writeFlip($settlement);
		$this->assertVat(12.0, 8.0, 'la facture de 120 payée à 96, l\'avoir ne la solde pas');

	}

	/** La taxe restante basculée à la main avant l'avoir : il ne la bascule pas une seconde fois. */
	public function testCreditNoteAfterAnEntryByHand(): void {

		$this->start();
		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdParty, 96.0, document: 'F-1');

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
		$this->createLine($hash, self::VAT_DEDUCTIBLE, \journal\Operation::DEBIT, 4.0, 20.0, $eThirdParty, 'OD-1', vatRule: \journal\Operation::VAT_STD_DEDUCTIBLE);
		$this->createLine($hash, \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, \journal\Operation::CREDIT, 4.0, 0.0, $eThirdParty, 'OD-1');
		$this->assertVat(20.0, 0.0, 'contrôle du décor : tout est basculé');

		$this->createUnlinkedCreditNote($eThirdParty, 'F-1', self::VAT_DEDUCTIBLE, 20.0);
		$this->assertVat(16.0, 0.0, 'l\'avoir, sans rien de plus');

	}

	/** Le règlement de l'exercice précédent se retrouve encore par le montant de son rejet, sans numéro. */
	public function testRejectionOfThePreviousYear(): void {

		$this->start();
		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$settlement = $this->settle($eThirdParty, 120.0, document: 'F-1');
		$this->moveToPreviousYear($settlement);
		$this->settle($eThirdParty, -120.0);
		$this->assertEquals([[$settlement, 20.0]], array_slice($this->getFlipsOf('F-1'), 0, 1), 'contrôle du décor');
		$this->assertEquals(-20.0, last($this->getFlipsOf('F-1'))[1], 'la taxe est reprise');

	}

	/** L'avoir, ou le règlement, supprimé dans les deux ordres ; l'avoir enregistré sans changement garde ses lignes. */
	public function testDeletedCreditNoteThatCovered(): void {

		foreach(['96, avoir' => FALSE, 'avoir, 96' => TRUE] as $label => $isCreditFirst) {

			$this->start();
			$eThirdParty = $this->createSupplier();
			$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);

			$creditNote = $isCreditFirst ? $this->createUnlinkedCreditNote($eThirdParty, 'F-1', self::VAT_DEDUCTIBLE, 20.0, '2027-01-12') : NULL;
			$settlement = $this->settle($eThirdParty, 96.0, document: 'F-1');
			$creditNote ??= $this->createUnlinkedCreditNote($eThirdParty, 'F-1', self::VAT_DEDUCTIBLE, 20.0);
			$this->assertVat(16.0, 0.0, $label.' : contrôle du décor');

			$lines = $this->getLines($creditNote);
			$this->assertEquals([], $this->updateBatch([$creditNote], ['document' => 'F-1']), $label.' : enregistré sans rien changer');
			$this->assertLinesKept($lines, $creditNote, $label.' : ses lignes ne bougent pas');

			$this->assertEquals([], $this->updateBatch([$creditNote], ['document' => 'AV-9']), $label.' : renuméroté');
			$this->assertVat(12.0, 4.0, $label.' : il ne solde plus la facture');
			$this->assertEquals([], $this->updateBatch([$creditNote], ['document' => 'F-1']), $label.' : au numéro de la facture');
			$this->assertVat(16.0, 0.0, $label.' : il la solde de nouveau');

			$rejection = $this->settle($eThirdParty, -96.0, document: 'F-1', date: '2027-01-19');
			$this->assertVat(-4.0, 20.0, $label.' : le règlement est rejeté');
			$this->assertEquals([], $this->deleteEntry($creditNote), $label.' : l\'avoir se supprime, même après le rejet');
			$this->assertVat(0.0, 20.0, $label.' : la facture attend');
			$this->assertDeletion($rejection, NULL);
			$this->assertVat(16.0, 4.0, $label.' : 96 € sur 120');

			$creditNote = $this->createUnlinkedCreditNote($eThirdParty, 'F-1', self::VAT_DEDUCTIBLE, 20.0);
			$this->assertVat(16.0, 0.0, $label.' : ressaisi');
			$this->assertDeletion($settlement, NULL);
			$this->assertVat(-4.0, 20.0, $label.' : rien n\'est payé');

			$this->restart();

		}

	}

	/** Des factures à plusieurs taux et un avoir de 4 € de taxe sans taux : rien n'est deviné, jusqu'au taux ajouté. */
	public function testCreditNoteWithoutRateOfTwoRates(): void {

		foreach(['F-1', 'AV-1'] as $document) {

			$this->start();
			$eThirdParty = $this->createSupplier();
			$this->createEntryOfRates($eThirdParty, 'F-1', [[100.0, 20.0, 20.0], [100.0, 5.5, 5.5]]);

			$creditNote = $this->createUnlinkedCreditNote($eThirdParty, $document, \account\AccountSetting::VAT_BUY_PENDING_CLASS, 0.0, '2027-01-12');
			$this->assertEquals(NULL, SettlementLib::getCreditAlert(\journal\OperationLib::getByHash($creditNote)), $document.' : rien n\'est déduit, rien à dire');

			// Le net ne solde la facture qu'avec l'avoir de son numéro
			$settlement = $this->settle($eThirdParty, ($document === 'F-1') ? 201.5 : 225.5, document: 'F-1');
			$this->assertVat(0.0, 21.5, $document.' : le paiement ne déduit rien');

			// Un autre fournisseur n'en souffre pas
			$eThirdPartyOther = $this->createSupplier();
			$this->createWaitingEntry($eThirdPartyOther, 'F-2', self::SUPPLIER, self::SERVICE, 100.0, 20.0, \account\AccountSetting::VAT_BUY_PENDING_CLASS);
			$settlementOther = $this->settle($eThirdPartyOther, 120.0, document: 'F-2');
			$this->assertVat(20.0, 21.5, $document.' : sa facture bascule');
			$this->assertDeletion($settlementOther, NULL);

			$this->assertEquals([], $this->addRate($creditNote), $document.' : le taux s\'ajoute');
			$this->assertEquals([21.5, 0.0], [$this->read()[self::VAT_DEDUCTIBLE], round($this->read()['waiting'] - 20.0, 2)], $document.' : le paiement déduit alors le net');

			$this->assertDeletion($settlement, NULL);
			$this->restart();

		}

	}

	public function testCreditNoteWithoutRateAfterThePayment(): void {

		foreach(['F-1', 'AV-1'] as $document) {

			$this->start();
			$eThirdParty = $this->createSupplier();
			$this->createEntryOfRates($eThirdParty, 'F-1', [[100.0, 20.0, 20.0], [100.0, 5.5, 5.5]]);
			$this->settle($eThirdParty, 225.5, document: 'F-1');

			$creditNote = $this->createUnlinkedCreditNote($eThirdParty, $document, \account\AccountSetting::VAT_BUY_PENDING_CLASS, 0.0);
			$this->assertVat(25.5, -4.0, $document.' : la reprise attend le taux');
			$this->assertEquals('Operation::creditRateMissing', SettlementLib::getCreditAlert(\journal\OperationLib::getByHash($creditNote)), $document.' : et le message le dit');

			// L'attente en moins au compte ne retient pas la facture d'un autre fournisseur
			$eThirdPartyOther = $this->createSupplier();
			$this->createWaitingEntry($eThirdPartyOther, 'F-2', self::SUPPLIER, self::SERVICE, 100.0, 20.0, \account\AccountSetting::VAT_BUY_PENDING_CLASS);
			$this->settle($eThirdPartyOther, 120.0, document: 'F-2');
			$this->assertVat(45.5, -4.0, $document.' : la facture d\'un autre fournisseur bascule');

			$this->assertEquals([], $this->addRate($creditNote), $document.' : le taux s\'ajoute');
			$this->assertVat(41.5, 0.0, $document.' : la reprise est écrite');
			$this->assertEquals([[4.0, 20.0]], array_map(fn(array $line) => [$line[1], $line[2]], $this->getReversals($creditNote)), $document.' : à 20 %');
			$this->assertEquals(NULL, SettlementLib::getCreditAlert(\journal\OperationLib::getByHash($creditNote)), $document.' : plus rien à dire');

			$this->restart();

		}

	}

	/** La vraie saisie : le message à l'enregistrement, tant que le taux manque et que de la taxe est déjà déduite. */
	public function testCreditNoteWithoutRateRecordedByThePage(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createEntryOfRates($eThirdParty, 'F-1', [[100.0, 20.0, 20.0], [100.0, 5.5, 5.5]]);

		$this->assertEquals([], $this->recordCreditNote($eThirdParty, 'F-1', 0.0), 'l\'avoir s\'enregistre');
		$this->assertEquals('journal\\Operation::createdSeveral', $this->success, 'rien n\'est déduit : le message habituel');

		$this->settle($eThirdParty, 225.5, document: 'F-1');
		$this->createEntryOfRates($eThirdParty, 'F-2', [[100.0, 20.0, 20.0], [100.0, 5.5, 5.5]]);
		$this->settle($eThirdParty, 225.5, document: 'F-2');
		$this->assertVat(25.5, -4.0 + 25.5, 'contrôle du décor : l\'avoir de F-1 retient sa facture seule');

		$this->assertEquals([], $this->recordCreditNote($eThirdParty, 'F-2', 0.0), 'le second avoir s\'enregistre');
		$this->assertEquals('journal\\Operation::creditRateMissing', $this->success, 'F-2 est déduite : le taux est demandé');
		$creditNote = \journal\Operation::model()->select('hash')->whereDescription('Avoir')->whereDocument('F-2')->get()['hash'];

		$this->assertEquals([], $this->updateInvoice($creditNote, 1.0), 'enregistré de nouveau sans le taux');
		$this->assertEquals('journal\\Operation::creditRateMissing', $this->success, 'il est redemandé');

		$this->assertEquals([], $this->addRate($creditNote), 'le taux s\'ajoute');
		$this->assertEquals('journal\\Operation::updatedSeveral', $this->success, 'le message habituel');
		$this->assertVat(21.5, 21.5, 'la reprise est écrite');

		$this->assertEquals([], $this->recordCreditNote($eThirdParty, 'F-2', 20.0), 'un avoir avec son taux');
		$this->assertEquals('journal\\Operation::createdSeveral', $this->success, 'le message habituel');

		$this->assertTrue(\journal\AlertUi::getSuccess('Operation::creditRateMissing') !== NULL, 'le texte existe');

	}

	/** Le règlement réécrit ne prend pas la part de l'avoir en attente, qui s'écrit après lui. */
	public function testRewrittenSettlementLeavesTheRestToTheCreditNote(): void {

		$this->start();
		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->createUnlinkedCreditNote($eThirdParty, 'F-1', self::VAT_DEDUCTIBLE, 20.0);
		$settlement = $this->settle($eThirdParty, 72.0, document: 'F-1');
		$creditNote = $this->createCreditNoteEntry($eThirdParty, 'F-1', date: '2027-01-18');
		$this->assertVat(12.0, 0.0, 'soldée par 72 payés et deux avoirs de 24');

		foreach(['F-9', 'F-1'] as $document) {
			$this->assertEquals([], $this->updateBatch([$settlement], ['document' => $document]), 'le règlement au numéro '.$document);
		}

		$this->assertVat(12.0, 0.0, 'le total revient');
		$this->assertEquals([[$settlement, 12.0], [$creditNote, 4.0]], array_values(array_filter($this->getFlipsOf('F-1'), fn(array $flip) => $flip[1] > 0.0)), 'chacun garde sa part');

	}

	/** L'avoir qui portait la taxe restante se réécrit : ce qui ne tenait qu'avec elle se réécrit aussi. */
	public function testRewrittenCreditNoteThatFlippedTheRest(): void {

		// L'avoir de F-1 supprimé, celui de F-2 se réécrit, dont le règlement a été rejeté depuis
		$this->start();
		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->createWaitingEntry($eThirdParty, 'F-2', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdParty, 96.0, document: 'F-2');
		$creditNote = $this->createUnlinkedCreditNote($eThirdParty, 'F-1', self::VAT_DEDUCTIBLE, 20.0);
		$this->createUnlinkedCreditNote($eThirdParty, 'F-2', self::VAT_DEDUCTIBLE, 20.0);
		$this->settle($eThirdParty, -96.0, document: 'F-2', date: '2027-01-19');
		$this->assertVat(-8.0, 40.0, 'F-2 rejetée');
		$this->assertEquals([], $this->deleteEntry($creditNote), 'l\'avoir de F-1 se supprime');
		$this->assertVat(-4.0, 40.0, 'l\'attente de F-2 ne bouge pas');
		$this->restart();

		// 30 payés avant la facture, 30 après, soldée par ses avoirs : le second règlement supprimé, le premier déduit sa part
		$this->start();
		$eThirdParty = $this->createSupplier();
		$this->settle($eThirdParty, 30.0, document: 'F-1');
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$hash = $this->settle($eThirdParty, 30.0, document: 'F-1');

		for($i = 0; $i < 3; $i++) {
			$this->createUnlinkedCreditNote($eThirdParty, 'F-1', self::VAT_DEDUCTIBLE, 20.0);
		}

		$this->assertVat(8.0, 0.0, 'soldée par 60 payés et trois avoirs de 24');
		$this->assertDeletion($hash, NULL);
		$this->assertVat(-7.0, 15.0, '30 payés');

	}

	/** Un avoir qui solde seule sa facture ne la retient pas : elle se supprime, et sa bascule avec elle. */
	public function testCreditNoteDoesNotRetainItsInvoice(): void {

		$this->start();
		$eThirdParty = $this->createSupplier();
		$invoice = $this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 20.0, 4.0);
		$this->createUnlinkedCreditNote($eThirdParty, 'F-1', self::VAT_DEDUCTIBLE, 20.0);
		$this->assertVat(0.0, 0.0, 'la facture est annulée');

		$this->assertEquals([], $this->deleteEntry($invoice), 'la facture se supprime');
		$this->assertVat(-4.0, 0.0, 'reste la taxe de l\'avoir');

	}

	/** L'avoir qui solde la facture en bascule 4, le montant de sa propre taxe en attente : la réécriture ne lui prend pas sa ligne. */
	public function testCreditNoteKeepsItsOwnWaitingLine(): void {

		$this->start();
		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->createUnlinkedCreditNote($eThirdParty, 'F-1', self::VAT_DEDUCTIBLE, 20.0);
		$this->settle($eThirdParty, 36.0, document: 'F-1');
		$hash = $this->settle($eThirdParty, 36.0, document: 'F-1');
		$creditNote = $this->createUnlinkedCreditNote($eThirdParty, 'F-1', \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, 0.0);
		$this->assertVat(12.0, 0.0, 'soldée par 72 payés et deux avoirs de 24');

		$getWaitingIds = fn(): array => \journal\OperationLib::getByHash($creditNote)
			->find(fn(\journal\Operation $eOperation) => str_starts_with($eOperation['accountLabel'], \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS))
			->getIds();
		$waitingIds = $getWaitingIds();
		$this->assertEquals(2, count($waitingIds), 'contrôle du décor : sa taxe, puis la bascule');

		$this->assertDeletion($hash, NULL);
		$this->assertVat(2.0, 10.0, '36 payés, le premier avoir déjà déduit');
		$this->assertEquals([min($waitingIds)], $getWaitingIds(), 'sa ligne d\'origine reste, celle de la bascule part');

	}

	/** Deux taux, un avoir sur un seul : le net payé déduit toute la taxe nette, dans les deux ordres. */
	public function testCreditNoteOfOneRateAmongTwo(): void {

		foreach(['avoir, 206' => TRUE, '206, avoir' => FALSE] as $label => $isCreditFirst) {

			$this->start();
			$eThirdParty = $this->createSupplier();
			$this->createEntryOfRates($eThirdParty, 'F-1', [[100.0, 20.0, 20.0], [100.0, 10.0, 10.0]]);

			$steps = [
				fn() => $this->createEntryOfRates($eThirdParty, 'F-1', [[20.0, 20.0, 4.0]], isCreditNote: TRUE),
				fn() => $this->settle($eThirdParty, 206.0, document: 'F-1'),
			];

			foreach($isCreditFirst ? $steps : array_reverse($steps) as $step) {
				$step();
			}

			$this->assertVat(26.0, 0.0, $label);

			$this->settle($eThirdParty, -24.0, document: 'F-1', date: '2027-01-19');
			$this->assertVat(23.74, 2.26, $label.' : 24 rejetés, reste 182 payés sur 230');

			$this->restart();

		}

		// La limite écrite : à son propre numéro, rien ne dit que le net payé solde la facture
		$this->start();
		$eThirdParty = $this->createSupplier();
		$this->createEntryOfRates($eThirdParty, 'F-1', [[100.0, 20.0, 20.0], [100.0, 10.0, 10.0]]);
		$this->createEntryOfRates($eThirdParty, 'AV-1', [[20.0, 20.0, 4.0]], isCreditNote: TRUE);
		$this->settle($eThirdParty, 206.0, document: 'F-1');
		$this->assertVat(0.0, 26.0, 'avoir à son numéro');

	}

	/**
	 * F-1 payée, F-2 due et un avoir à son propre numéro : il réduit l'attente de F-2, et le message demande la facture qu'il
	 * corrige. À son numéro, la taxe de F-1 est reprise.
	 */
	public function testCreditNoteOfNoInvoiceIsAskedItsInvoice(): void {

		foreach(['24' => [4.0, 16.0, 16.0, 20.0], '120' => [20.0, 0.0, 0.0, 20.0]] as $amount => [$vat, $waiting, $deductibleLinked, $waitingLinked]) {

			$this->start();
			$eThirdParty = $this->createSupplier();
			$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0, \account\AccountSetting::VAT_BUY_PENDING_CLASS);
			$this->settle($eThirdParty, 120.0, document: 'F-1');
			$this->createWaitingEntry($eThirdParty, 'F-2', self::SUPPLIER, self::SERVICE, 100.0, 20.0, \account\AccountSetting::VAT_BUY_PENDING_CLASS);

			$this->assertEquals([], $this->recordCreditNote($eThirdParty, 'AV-1', 20.0, vat: $vat), 'l\'avoir s\'enregistre');
			$this->assertEquals('journal\\Operation::creditUnlinked', $this->success, $amount.' € : la facture est demandée');
			$this->assertVat(20.0, $waiting, $amount.' € : il réduit F-2');

			// La TVA liée à sa charge, que le panneau rend telle quelle
			$this->assertEquals([], $this->deleteEntry(\journal\Operation::model()->select('hash')->whereDescription('Avoir')->whereDocument('AV-1')->get()['hash']), 'l\'avoir se supprime');
			$creditNote = $this->createCreditNoteEntry($eThirdParty, 'AV-1', waiting: \account\AccountSetting::VAT_BUY_PENDING_CLASS, vat: $vat, date: '2027-01-18');
			$this->assertEquals([], $this->updateInvoice($creditNote, 1.0), 'enregistré de nouveau');
			$this->assertEquals('journal\\Operation::creditUnlinked', $this->success, $amount.' € : elle est redemandée');

			$this->assertEquals([], $this->setDocument($creditNote, 'F-1'), 'le numéro de la facture');
			$this->assertEquals('journal\\Operation::updatedSeveral', $this->success, $amount.' € : le message habituel');
			$this->assertVat($deductibleLinked, $waitingLinked, $amount.' € : F-1 est réduite');

			$this->restart();

		}

	}

	/** F-1 payée et déjà réduite par un avoir à son numéro, F-2 due : un second avoir, à un autre, demande encore sa facture. */
	public function testSecondCreditNoteIsAskedItsInvoice(): void {

		$this->start();
		$eThirdParty = $this->createSupplier();
		$this->createEntryOfRates($eThirdParty, 'F-1', [[100.0, 20.0, 20.0]]);
		$this->settle($eThirdParty, 120.0, document: 'F-1');
		$this->createEntryOfRates($eThirdParty, 'F-1', [[20.0, 20.0, 4.0]], isCreditNote: TRUE);
		$this->createEntryOfRates($eThirdParty, 'F-2', [[100.0, 20.0, 20.0]]);
		$this->assertVat(16.0, 20.0, 'le premier avoir a réduit F-1');

		$this->assertEquals([], $this->recordCreditNote($eThirdParty, 'AV-2', 20.0), 'le second s\'enregistre');
		$this->assertEquals('journal\\Operation::creditUnlinked', $this->success, 'la facture est demandée');
		$this->assertVat(16.0, 16.0, 'il réduit F-2');

		// La TVA liée à sa charge, que le panneau rend telle quelle
		$this->assertEquals([], $this->deleteEntry(\journal\Operation::model()->select('hash')->whereDocument('AV-2')->get()['hash']), 'l\'avoir se supprime');
		$creditNote = $this->createCreditNoteEntry($eThirdParty, 'AV-2', waiting: \account\AccountSetting::VAT_BUY_PENDING_CLASS, vat: 4.0, date: '2027-01-18');
		$this->assertEquals([], $this->setDocument($creditNote, 'F-1'), 'le numéro de la facture');
		$this->assertEquals('journal\\Operation::updatedSeveral', $this->success, 'le message habituel');
		$this->assertVat(12.0, 20.0, 'F-1 est réduite une seconde fois');

	}

	/** F-1 seule, payée et déjà réduite : le second avoir la réduit de lui-même. */
	public function testSecondCreditNoteOfTheOnlyInvoiceAsksNothing(): void {

		$this->start();
		$eThirdParty = $this->createSupplier();
		$this->createEntryOfRates($eThirdParty, 'F-1', [[100.0, 20.0, 20.0]]);
		$this->settle($eThirdParty, 120.0, document: 'F-1');
		$this->createEntryOfRates($eThirdParty, 'F-1', [[20.0, 20.0, 4.0]], isCreditNote: TRUE);

		$this->assertEquals([], $this->recordCreditNote($eThirdParty, 'AV-2', 20.0), 'le second s\'enregistre');
		$this->assertEquals('journal\\Operation::createdSeveral', $this->success, 'rien à demander');
		$this->assertVat(12.0, 0.0, 'F-1 est réduite une seconde fois');

	}

	/** F-1 à deux taux, payée, et un premier avoir sans taux à son numéro : le second a le sien, rien ne lui est redemandé. */
	public function testRateOfAnotherCreditNoteIsNotAsked(): void {

		$this->start();
		$eThirdParty = $this->createSupplier();
		$this->createEntryOfRates($eThirdParty, 'F-1', [[100.0, 20.0, 20.0], [100.0, 10.0, 10.0]]);
		$this->settle($eThirdParty, 230.0, document: 'F-1');

		$this->assertEquals([], $this->recordCreditNote($eThirdParty, 'F-1', 0.0), 'l\'avoir sans taux s\'enregistre');
		$this->assertEquals('journal\\Operation::creditRateMissing', $this->success, 'son taux est demandé');

		$this->assertEquals([], $this->recordCreditNote($eThirdParty, 'AV-9', 20.0), 'le second s\'enregistre');
		$this->assertTrue($this->success !== 'journal\\Operation::creditRateMissing', 'son taux est déjà saisi : '.$this->success);

	}

	/** Rien à demander quand la taxe est toute reprise, quand rien n'est déduit, à un autre taux, ou au numéro d'une facture. */
	public function testCreditNoteAsksNothing(): void {

		foreach([
			'F-1 seule, payée' => [[['F-1', 20.0, 120.0]], 'AV-1'],
			'F-1 seule, payée à moitié : son attente couvre l\'avoir' => [[['F-1', 20.0, 60.0]], 'AV-1'],
			'F-1 payée à moitié, F-2 due' => [[['F-1', 20.0, 60.0], ['F-2', 20.0, NULL]], 'AV-1'],
			'F-2 seule, due' => [[['F-2', 20.0, NULL]], 'AV-1'],
			'au numéro de la facture due' => [[['F-1', 20.0, 120.0], ['F-2', 20.0, NULL]], 'F-2'],
			'au numéro de la facture payée' => [[['F-1', 20.0, 120.0], ['F-2', 20.0, NULL]], 'F-1'],
			'au numéro de la facture payée à moitié' => [[['F-1', 20.0, 60.0]], 'F-1'],
			'la facture payée est à un autre taux' => [[['F-1', 10.0, 110.0], ['F-2', 20.0, NULL]], 'AV-1'],
		] as $label => [$invoices, $document]) {

			$this->start();
			$eThirdParty = $this->createSupplier();

			foreach($invoices as [$number, $vatRate, $paid]) {

				$this->createEntryOfRates($eThirdParty, $number, [[100.0, $vatRate, $vatRate]]);

				if($paid !== NULL) {
					$this->settle($eThirdParty, $paid, document: $number);
				}

			}

			$this->assertEquals([], $this->recordCreditNote($eThirdParty, $document, 20.0), $label.' : l\'avoir s\'enregistre');
			$this->assertEquals('journal\\Operation::createdSeveral', $this->success, $label);

			$this->restart();

		}

	}

	/** Le numéro changé au panneau, sur toutes les lignes. */
	private function setDocument(string $hash, string $document): array {

		$posted = $this->getForm($hash);

		foreach(preg_grep('/^document\[/', array_keys($posted)) as $name) {
			$posted[$name] = $document;
		}

		return $this->run('doUpdate', $this->getInputFromForm($posted), 'journal/operation');

	}

	/** L'autre façon d'indiquer le taux : la charge avec sa TVA, calculée par la saisie, et la ligne de TVA tapée retirée. */
	public function testCreditNoteWithoutRateReplacedByItsVat(): void {

		foreach(['F-1', 'AV-1'] as $document) {

			$this->start();
			$eThirdParty = $this->createSupplier();
			$this->createEntryOfRates($eThirdParty, 'F-1', [[100.0, 20.0, 20.0], [100.0, 5.5, 5.5]]);
			$this->settle($eThirdParty, 225.5, document: 'F-1');
			$this->assertEquals([], $this->recordCreditNote($eThirdParty, $document, 0.0), 'l\'avoir s\'enregistre');
			$this->assertVat(25.5, -4.0, $document.' : la reprise attend le taux');

			$posted = $this->getForm(\journal\Operation::model()->select('hash')->whereDescription('Avoir')->get()['hash']);

			foreach(preg_grep('/^accountLabel\[/', array_keys($posted)) as $name) {

				$index = substr($name, strlen('accountLabel'));

				if(str_starts_with($posted[$name], self::SERVICE)) {
					$posted = ['vatRate'.$index => '20', 'vatValue'.$index => '4', 'vatRule'.$index => \journal\Operation::VAT_STD_DEDUCTIBLE] + $posted;
				} else if(str_starts_with($posted[$name], \account\AccountSetting::VAT_BUY_PENDING_CLASS)) {
					$posted = array_filter($posted, fn(string $other) => str_ends_with($other, $index) === FALSE, ARRAY_FILTER_USE_KEY);
				}

			}

			$this->assertEquals([], $this->run('doUpdate', $this->getInputFromForm($posted), 'journal/operation'), $document.' : la TVA est calculée');
			$this->assertEquals('journal\\Operation::updatedSeveral', $this->success, $document.' : le message habituel');
			$this->assertVat(21.5, 0.0, $document.' : la déduction est réduite');

			$this->restart();

		}

	}

	/** Le geste que demande le message : le panneau de l'écriture, le taux de la charge. */
	private function addRate(string $creditNote, string $account = self::SERVICE): array {

		$posted = $this->getForm($creditNote);
		$isAdded = FALSE;

		foreach($posted as $name => $value) {

			if(preg_match('/^accountLabel\[(.+)\]$/', $name, $match) === 1 and str_starts_with($value, $account)) {
				$posted['vatRate['.$match[1].']'] = '20';
				$isAdded = TRUE;
			}

		}

		$this->assertTrue($isAdded, 'contrôle du décor : la ligne de charge est au formulaire');

		return $this->run('doUpdate', $this->getInputFromForm($posted), 'journal/operation');

	}

	// ------ Un règlement passé avant la facture, qui n'a rien basculé

	/**
	 * 60 € payés, la facture de 120 €, puis 60 € : le second règlement compte les deux. L'un des
	 * deux supprimé ou déplacé, l'autre déduit la moitié.
	 */
	public function testSettlementBeforeItsInvoice(): void {

		foreach([self::SERVICE => \account\AccountSetting::VAT_BUY_PENDING_CLASS, self::GOODS => \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS] as $account => $waiting) {

			foreach([
				'le premier supprimé' => [fn(array $hashes) => $this->assertDeletion($hashes[0], NULL), 10.0],
				'le premier renuméroté' => [fn(array $hashes) => $this->assertEquals([], $this->updateBatch([$hashes[0]], ['document' => 'F-9']), 'le numéro passe'), 10.0],
				'le premier à un autre fournisseur' => [fn(array $hashes) => $this->assertEquals([], $this->updateBatch([$hashes[0]], ['thirdParty' => (string)$this->createSupplier()['id']]), 'le tiers passe'), 10.0],
				'le second supprimé' => [fn(array $hashes) => $this->assertDeletion($hashes[1], NULL), 10.0],
				'le second renuméroté' => [fn(array $hashes) => $this->assertEquals([], $this->updateBatch([$hashes[1]], ['document' => 'F-9']), 'le numéro passe'), 10.0],
			] as $label => [$change, $deductible]) {

				$this->start();
				$eThirdParty = $this->createSupplier();
				$hashes = [$this->settle($eThirdParty, 60.0, document: 'F-1', date: '2027-01-08')];
				$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, (string)$account, 100.0, 20.0, $waiting);
				$hashes[] = $this->settle($eThirdParty, 60.0, document: 'F-1');
				$this->assertVat(20.0, 0.0, $label.' : contrôle du décor');

				$change($hashes);
				$this->assertVat($deductible, 20.0 - $deductible, $account.', '.$label);

				$this->settle($eThirdParty, 60.0, document: 'F-1', date: '2027-01-17');
				$this->assertVat(20.0, 0.0, $account.', '.$label.', puis 60 € de nouveau');

				$this->restart();

			}

		}

	}

	/** Le reste se partage entre plusieurs règlements suivants, et un rejet garde sa part. */
	public function testSettlementBeforeItsInvoiceAndSeveralAfter(): void {

		foreach([
			'deux règlements suivent' => [[30.0, 30.0], 10.0],
			'le suivant est rejeté' => [[60.0, -60.0], 0.0],
			'le suivant est rejeté en partie' => [[60.0, -30.0], 5.0],
		] as $label => [$payments, $deductible]) {

			$this->start();
			$eThirdParty = $this->createSupplier();
			$first = $this->settle($eThirdParty, 60.0, document: 'F-1', date: '2027-01-08');
			$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);

			foreach($payments as $index => $payment) {
				$this->settle($eThirdParty, $payment, document: 'F-1', date: '2027-01-'.(11 + $index));
			}

			$this->assertVat(10.0 + $deductible, 10.0 - $deductible, $label.' : contrôle du décor');
			$this->assertDeletion($first, NULL);
			$this->assertVat($deductible, 20.0 - $deductible, $label);

			$this->restart();

		}

	}

	/** L'avoir saisi avant la facture qu'il réduit, puis l'une des deux pièces supprimée. */
	public function testCreditNoteBeforeItsInvoice(): void {

		foreach(['F-1', 'AV-1'] as $document) {

			$this->start();
			$eThirdParty = $this->createSupplier();
			$creditNote = $this->createCreditNoteEntry($eThirdParty, $document, date: '2027-01-08');
			$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
			$settlement = $this->settle($eThirdParty, 96.0, document: 'F-1');
			$this->assertVat(16.0, 0.0, $document.' : le net payé');

			$this->assertEquals([], $this->deleteEntry($creditNote), 'l\'avoir se supprime');
			$this->assertVat(16.0, 4.0, $document.' : 96 € sur 120');
			$this->assertDeletion($settlement, NULL);
			$this->assertVat(0.0, 20.0, $document.' : rien n\'est payé');

			$this->restart();

		}

	}

	// ------ Un règlement qui paie deux factures

	/** Un virement de 240 € paie F-1 et F-2 : supprimer le rejet de l'une laisse celui de l'autre. */
	public function testDeletedRejectionsOfASettlementOfTwoInvoices(): void {

		foreach(['numéros' => FALSE, 'justificatifs' => TRUE] as $label => $hasProofs) {

			[$eThirdParty] = $this->startTwoPaid($hasProofs);

			$first = $this->settle($eThirdParty, -120.0, document: 'F-1', date: '2027-01-16');
			$second = $this->settle($eThirdParty, -120.0, document: 'F-2', date: '2027-01-17');
			$this->assertVat(0.0, 40.0, $label.' : les deux sont rejetées');

			$this->assertDeletion($first, NULL);
			$this->assertVat(20.0, 20.0, $label.' : F-1 est payée de nouveau');

			$this->assertDeletion($second, NULL);
			$this->assertVat(40.0, 0.0, $label.' : les deux le sont');

			$this->restart();

		}

	}

	public function testDeletedRejectionBesideAPartialOne(): void {

		[$eThirdParty] = $this->startTwoPaid();

		$first = $this->settle($eThirdParty, -120.0, document: 'F-1', date: '2027-01-16');
		$this->settle($eThirdParty, -60.0, document: 'F-2', date: '2027-01-17');
		$this->assertVat(10.0, 30.0, 'F-1 rejetée, F-2 à moitié');

		$creditNote = $this->createCreditNoteEntry($eThirdParty, 'F-1', date: '2027-01-18');
		$this->assertVat(10.0, 26.0, 'l\'avoir de F-1 réduit son attente');

		$this->assertDeletion($first, NULL);
		$this->assertVat(26.0, 10.0, 'F-1 nette d\'avoir, la moitié de F-2');

		$this->assertEquals([], $this->deleteEntry($creditNote), 'l\'avoir se supprime');
		$this->assertVat(30.0, 10.0, 'F-1 entière, la moitié de F-2');

	}

	public function testCreditNotesOfASettlementOfTwoInvoices(): void {

		foreach([['F-1', 'F-2', FALSE], ['AV-1', 'AV-2', FALSE], ['F-1', 'F-2', TRUE]] as [$documentFirst, $documentSecond, $hasProofs]) {

			[$eThirdParty, $settlement] = $this->startTwoPaid($hasProofs);

			$first = $this->createCreditNoteEntry($eThirdParty, $documentFirst, date: '2027-01-16');
			$this->createCreditNoteEntry($eThirdParty, $documentSecond, vat: 8.0, date: '2027-01-17');
			$this->assertVat(28.0, 0.0, $documentFirst.' : chaque avoir reprend sa taxe');

			$rejection = $this->settle($eThirdParty, -240.0, date: '2027-01-18');
			$this->assertVat(0.0, 28.0, $documentFirst.' : rejeté, tout attend, net des avoirs');

			$this->assertDeletion($rejection, NULL);
			$this->assertVat(28.0, 0.0, $documentFirst.' : le rejet supprimé');

			$this->assertEquals([], $this->deleteEntry($first), 'le premier avoir se supprime');
			$this->assertVat(32.0, 0.0, $documentFirst.' : il reste le second');

			$this->assertDeletion($settlement, NULL);
			$this->assertVat(0.0, 32.0, $documentFirst.' : rien n\'est payé');

			$this->restart();

		}

	}

	/** Un rejet, un nouveau paiement puis la suppression de l'avoir de la même facture : chaque geste retrouve le prorata payé. */
	public function testCreditNoteBetweenARejectionAndANewPayment(): void {

		[$eThirdParty] = $this->startTwoPaid();

		$creditNote = $this->createCreditNoteEntry($eThirdParty, 'F-2', vat: 8.0, date: '2027-01-16');
		$this->assertVat(32.0, 0.0, 'F-2 nette de son avoir');

		$this->settle($eThirdParty, -60.0, document: 'F-2', date: '2027-01-17');
		$this->assertVat(30.0, 2.0, 'F-2 à moitié payée, dans la limite de son net');

		$this->assertEquals([], $this->deleteEntry($creditNote), 'l\'avoir se supprime');
		$this->assertVat(30.0, 10.0, 'le rejet reprend ce que l\'avoir reprenait');

		$this->createCreditNoteEntry($eThirdParty, 'F-2', vat: 8.0, date: '2027-01-18');
		$this->settle($eThirdParty, -60.0, document: 'F-2', date: '2027-01-19');
		$this->assertVat(20.0, 12.0, 'F-2 n\'est plus payée');

		$this->settle($eThirdParty, 60.0, document: 'F-2', date: '2027-01-20');
		$this->assertVat(30.0, 2.0, 'le nouveau paiement bascule sa moitié entière');

		$this->restart();

		// Payée, créditée, rejetée en entier : la reprise de l'avoir ne diminue pas le paiement suivant
		[$eThirdParty] = $this->startTwoPaid();
		$this->createCreditNoteEntry($eThirdParty, 'F-2', vat: 8.0, date: '2027-01-16');
		$this->settle($eThirdParty, -120.0, document: 'F-2', date: '2027-01-17');
		$this->assertVat(20.0, 12.0, 'F-2 rejetée');
		$this->settle($eThirdParty, 60.0, document: 'F-2', date: '2027-01-18');
		$this->assertVat(30.0, 2.0, 'F-2 payée à moitié');

	}

	/** Un avoir que rien ne relie a borné la bascule de F-2 : ses deux factures rejetées, il ne reste rien de déduit. */
	public function testRejectionsAfterACreditNoteLimitedASettlement(): void {

		foreach([-120.0, -60.0] as $amount) {

			$this->start();

			$eThirdParty = $this->createSupplier();
			foreach(['F-1', 'F-2'] as $document) {
				$this->createWaitingEntry($eThirdParty, $document, self::SUPPLIER, self::SERVICE, 100.0, 20.0);
			}
			$this->createCreditNoteEntry($eThirdParty, 'AV-1', vat: 8.0);
			foreach(['F-1', 'F-2'] as $document) {
				$this->settle($eThirdParty, 120.0, document: $document);
			}
			$this->assertVat(32.0, 0.0, 'les deux factures nettes de l\'avoir');

			$this->settle($eThirdParty, $amount, document: 'F-1', date: '2027-01-16');
			$rejection = $this->settle($eThirdParty, -120.0, document: 'F-2', date: '2027-01-17');
			$left = 20.0 + $amount / 6;
			$this->assertVat($left, 32.0 - $left, 'F-2 rejetée, et ce qui reste payé de F-1');

			$this->assertDeletion($rejection, NULL);
			$left = min(32.0, 40.0 + $amount / 6);
			$this->assertVat($left, 32.0 - $left, 'le rejet de F-2 supprimé');

			$this->settle($eThirdParty, -120.0, document: 'F-2', date: '2027-01-17');
			$this->settle($eThirdParty, 60.0, document: 'F-1', date: '2027-01-18');
			$left = 30.0 + $amount / 6;
			$this->assertVat($left, 32.0 - $left, 'F-2 rejetée de nouveau, F-1 repayée pour moitié');

			$this->restart();

		}

	}

	/** Sous le numéro de la facture, le fournisseur ne rend un avoir qu'une fois le net payé : avant, c'est un rejet. */
	public function testRejectionUnderTheDocumentOfAnUnpaidCreditNote(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->createCreditNoteEntry($eThirdParty, 'F-1', vat: 8.0);
		$this->settle($eThirdParty, 30.0, document: 'F-1');
		$this->assertVat(5.0, 7.0, 'un quart payé');

		$this->settle($eThirdParty, -30.0, document: 'F-1');
		$this->assertVat(0.0, 12.0, 'le paiement est rejeté');

		// Un bien garde sa déduction au rejet : sans bascule qui le dise, le rejet se reconnaît au net impayé
		$this->restart();
		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::GOODS, 100.0, 20.0);
		$this->createCreditNoteEntry($eThirdParty, 'F-1', self::GOODS, vat: 8.0);

		foreach([30.0, -30.0, 30.0] as $amount) {
			$this->settle($eThirdParty, $amount, document: 'F-1');
			$this->assertVat(5.0, 7.0, $amount.' : un quart payé, et pas plus');
		}

	}

	/** L'avoir de toute la facture ne la libère pas : son paiement en a déduit la taxe. */
	public function testCreditNoteOfTheWholeInvoiceKeepsItRetained(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$invoice = $this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdParty, 120.0, document: 'F-1');
		$this->createCreditNoteEntry($eThirdParty, 'F-1', vat: 20.0);

		$this->assertVat(0.0, 0.0, 'la taxe déduite est reprise en entier');
		$this->assertEquals(20.0, PendingLib::getFlipped($invoice), 'la facture reste retenue par son règlement');

	}

	/** Repris en entier, un avoir à 20 % n'attend plus : il ne bloque pas le paiement partiel d'une facture à 5,5 %. */
	public function testCreditNoteReversedDoesNotHoldAnotherRate(): void {

		[$eThirdParty] = $this->startCredited('AV-1');

		$this->createEntryOfRates($eThirdParty, 'F-2', [[100.0, 5.5, 5.5]]);
		$this->settle($eThirdParty, 52.75, document: 'F-2', date: '2027-01-19');
		$this->assertVat(18.75, 2.75, 'la moitié de F-2');

	}

	/** Déclaré, le règlement ne se réécrit pas : chaque facture se compare à ce qu'il en a basculé. */
	public function testDeletedRejectionOfADeclaredSettlementOfTwoInvoices(): void {

		foreach([[['F-1'], 20.0, 10.0], [['F-1', 'F-2'], 0.0, 30.0]] as [$documents, $deductible, $waiting]) {

			[$eThirdParty, $settlement, $invoice] = $this->startTwoPaid();
			$rejections = array_map(fn(string $document) => $this->settle($eThirdParty, -120.0, document: $document, date: '2027-01-16'), $documents);

			$this->assertEquals([], $this->updateInvoice($invoice, 0.5), 'F-1 passe à 60 €');
			$this->declare($settlement);

			$this->assertDeletion($rejections[0], 'locked');
			$measure = $this->read();
			$this->assertEquals([$deductible, $waiting], [$measure[self::VAT_DEDUCTIBLE], $measure['waiting']], count($documents).' rejet(s) : rien n\'est déduit en trop');

			$this->restart();

		}

	}

	public function testUpdatedSettlementOfTwoInvoicesWithoutChange(): void {

		foreach([FALSE, TRUE] as $hasProofs) {

			[, $settlement] = $this->startTwoPaid($hasProofs);
			$before = $this->getLines($settlement);

			$this->assertEquals([], $this->updateSettlement($settlement), 'le règlement s\'enregistre');
			$this->assertLinesKept($before, $settlement, $hasProofs ? 'deux justificatifs' : 'deux numéros');
			$this->assertVat(40.0, 0.0, 'les deux factures restent payées');

			$this->restart();

		}

	}

	/** 240 € rendus sans numéro : un seul règlement porte ce total, ses deux factures attendent de nouveau. */
	public function testSettlementOfTwoInvoicesRejectedByAmount(): void {

		foreach([FALSE, TRUE] as $hasProofs) {

			[$eThirdParty] = $this->startTwoPaid($hasProofs);

			$rejection = $this->settle($eThirdParty, -240.0, date: '2027-01-16');
			$this->assertSilent(0.0, 40.0, 'les deux factures');

			$this->assertDeletion($rejection, NULL);
			$this->assertVat(40.0, 0.0, 'le rejet supprimé');

			$this->restart();

		}

	}

	/** @return array{\thirdParty\ThirdParty, string, string} Le fournisseur, le virement de 240 €, et la facture F-1 */
	private function startTwoPaid(bool $hasProofs = FALSE): array {

		$this->start();

		$eThirdParty = $this->createSupplier();

		if($hasProofs) {

			$proofs = array_map(fn(string $document) => $this->createProof($eThirdParty, $document, 120.0, '2027-01-10'), ['F-1', 'F-2']);
			$invoices = array_map(fn(\proof\Proof $eProof) => $this->record($eProof, [[self::SERVICE, 100.0, 20.0, 20.0]]), $proofs);
			$settlement = $this->settle($eThirdParty, 240.0, $proofs);

		} else {

			$invoices = array_map(fn(string $document) => $this->createWaitingEntry($eThirdParty, $document, self::SUPPLIER, self::SERVICE, 100.0, 20.0), ['F-1', 'F-2']);

			$eCashflow = $this->createDebit($eThirdParty, 240.0, []);
			$input = $this->getSettlementInput($eCashflow, 120.0, $eThirdParty, 'F-1');

			foreach(array_filter($input, fn(mixed $values) => is_array($values) and array_key_exists(0, $values)) as $property => $values) {
				$input[$property][1] = ($property === 'document') ? 'F-2' : $values[0];
			}

			$this->assertEquals([], $this->run('doAllocate', $input, 'bank/cashflow'), 'contrôle du décor : une ligne par facture');
			$settlement = $this->getHash($eCashflow);

		}

		$this->assertVat(40.0, 0.0, 'contrôle du décor : les deux sont payées');

		return [$eThirdParty, $settlement, $invoices[0]];

	}

	// ------ Un numéro porté par plusieurs pièces

	/**
	 * Deux fournisseurs dont la facture a le même numéro, constatées par la même écriture de clôture : 20 de taxe à 20 % pour
	 * le premier, 5 à 10 % pour le second. Chaque règlement déduit la sienne, dans un ordre comme dans l'autre.
	 */
	public function testSharedNumber(): void {

		foreach(['le second d\'abord' => [1, 0], 'le premier d\'abord' => [0, 1]] as $order => [$first, $last]) {

			[$suppliers] = $this->startShared();
			$amounts = [120.0, 55.0];
			$vats = [20.0, 5.0];

			$this->settle($suppliers[$first], $amounts[$first], document: 'A');
			$this->assertVat($vats[$first], $vats[$last], $order.', une seule payée');
			$this->assertForms('2027-01-01', '2027-01-31', $vats[$first], 0.0, -$vats[$first]);

			$this->settle($suppliers[$last], $amounts[$last], document: 'a');
			$this->assertVat(25.0, 0.0, $order.', les deux payées');

			$this->startAgain();

		}

	}

	/** Le justificatif rattaché au virement avant son enregistrement donne la facture sans que le numéro soit saisi. */
	public function testSharedNumberByProof(): void {

		[$suppliers, $proofs] = $this->startShared();

		$this->settle($suppliers[1], 55.0, [$proofs[1]]);
		$this->assertVat(5.0, 20.0, 'le second');

		$this->settle($suppliers[0], 120.0, [$proofs[0]]);
		$this->assertVat(25.0, 0.0, 'le premier');

	}

	/** Un seul virement pour deux prestations, avec une ligne par fournisseur, puis son rejet. */
	public function testSharedNumberOfOnePayment(): void {

		[$suppliers] = $this->startShared(account: self::SERVICE);

		foreach([[1, '2027-01-20', 25.0, 0.0], [-1, '2027-01-25', 0.0, 25.0]] as [$sign, $date, $deductible, $waiting]) {

			$eCashflow = $this->createDebit($suppliers[0], $sign * 175.0, [], $date);
			$input = $this->getSettlementInput($eCashflow, 120.0, $suppliers[0], 'A');
			$inputOther = $this->getSettlementInput($eCashflow, 55.0, $suppliers[1], 'A');

			foreach(array_filter($inputOther, fn(mixed $values) => is_array($values) and array_key_exists(0, $values)) as $property => $values) {
				$input[$property][1] = $values[0];
			}

			$this->assertEquals([], $this->run('doAllocate', $input, 'bank/cashflow'), 'le mouvement est enregistré');
			$this->assertVat($deductible, $waiting, ($sign === 1) ? 'les deux payées' : 'les deux rejetées');

		}

	}

	/** Le règlement d'une prestation est rejeté : sa taxe attend de nouveau, celle de l'autre fournisseur reste déduite. */
	public function testSharedNumberOfRejection(): void {

		foreach([0, 1] as $rejected) {

			[$suppliers] = $this->startShared(account: self::SERVICE);

			$this->settle($suppliers[0], 120.0, document: 'A');
			$this->settle($suppliers[1], 55.0, document: 'A');

			$this->settle($suppliers[$rejected], [-120.0, -55.0][$rejected], document: 'A', date: '2027-01-25');
			$this->assertVat([5.0, 20.0][$rejected], [20.0, 5.0][$rejected], 'le règlement '.$rejected.' rejeté');

			$this->settle($suppliers[$rejected], [120.0, 55.0][$rejected], document: 'A', date: '2027-01-28');
			$this->assertVat(25.0, 0.0, 'le règlement '.$rejected.' payé de nouveau');

			$this->startAgain();

		}

	}

	/** Deux taux sur la facture du premier, lus sur son justificatif et non sur celui de l'autre. */
	public function testSharedNumberOfTwoRates(): void {

		[$suppliers] = $this->startShared([['rate' => 20, 'base' => 50.0, 'amount' => 10.0], ['rate' => 10, 'base' => 50.0, 'amount' => 5.0]], 115.0);

		$this->settle($suppliers[0], 115.0, document: 'A');
		$this->assertVat(15.0, 5.0, 'le premier');

		$rates = $this->getRatesFlipped($suppliers[0]);
		sort($rates);
		$this->assertEquals([[10.0, 5.0], [20.0, 10.0]], $rates, 'à ses deux taux');

	}

	/** Un fournisseur aux encaissements et un autre aux débits : le règlement de l'un ne déduit pas la taxe de l'autre. */
	public function testSharedNumberOnPayment(): void {

		foreach([0, 1] as $position) {

			[$suppliers] = $this->startShared(positionOnPayment: $position);

			$this->settle($suppliers[1], 55.0, document: 'A');
			$this->assertVat(5.0, 20.0, 'le second payé, aux encaissements : '.$position);

			$this->settle($suppliers[0], 120.0, document: 'A');
			$this->assertVat(25.0, 0.0, 'les deux payés, aux encaissements : '.$position);

			$this->startAgain();

		}

	}

	/** Les avoirs des deux fournisseurs, au même numéro eux aussi : le remboursement de l'un ne reprend que sa taxe. */
	public function testSharedNumberOfCreditNotes(): void {

		$this->start();

		$suppliers = [$this->createSupplier(), $this->createSupplier()];

		$this->accrue($this->createProof($suppliers[0], 'A', 120.0, '2026-12-20'), self::GOODS);
		$this->accrue($this->createProof($suppliers[1], 'A', 55.0, '2026-12-20', [['rate' => 10, 'base' => 50.0, 'amount' => 5.0]]), self::GOODS);
		$this->accrue($this->createProof($suppliers[0], 'AV', -24.0, '2026-12-22', [['rate' => 20, 'base' => -20.0, 'amount' => -4.0]]), self::GOODS);
		$this->accrue($this->createProof($suppliers[1], 'AV', -11.0, '2026-12-22', [['rate' => 10, 'base' => -10.0, 'amount' => -1.0]]), self::GOODS);
		$this->open();

		$this->assertVat(0.0, 20.0, 'contrôle du décor');

		$this->settle($suppliers[1], 44.0, document: 'A');
		$this->assertVat(4.0, 16.0, 'le second, net de son avoir');

		$this->settle($suppliers[0], 96.0, document: 'A');
		$this->assertVat(20.0, 0.0, 'le premier, net du sien');

	}

	/** Des paiements passés en charge avec leur taxe avant l'ouverture, que la structure passe ensuite au compte du fournisseur. */
	public function testSharedNumberOfCharges(): void {

		foreach(['les deux en charge' => TRUE, 'un seul en charge' => FALSE] as $label => $isBothCharged) {

			[$suppliers, $proofs] = $this->startShared(isOpened: FALSE);

			$payments = [$this->charge($suppliers[0], $proofs[0], 100.0, 20.0, 20.0)];

			if($isBothCharged) {
				$payments[] = $this->charge($suppliers[1], $proofs[1], 50.0, 10.0, 5.0);
			}

			$this->openClosed();

			if($isBothCharged === FALSE) {
				$this->settle($suppliers[1], 55.0, document: 'A');
			}

			$this->assertVat(25.0, $isBothCharged ? 25.0 : 20.0, $label);

			foreach($payments as $index => $hash) {
				$this->passToSupplier($hash, $suppliers[$index], [120.0, 55.0][$index]);
				$this->assertVat(25.0, ($isBothCharged and $index === 0) ? 5.0 : 0.0, $label.', le paiement '.$index.' passé au 401');
			}

			$this->assertForms('2027-01-01', '2027-01-31', 25.0, 0.0, -25.0);

			$this->startAgain();

		}

	}

	/**
	 * Des règlements enregistrés sans leur bascule. Enregistrés sans rien y changer, ils restent tels quels ; supprimés puis
	 * enregistrés de nouveau, ou renumérotés, ils la reçoivent.
	 */
	public function testSharedNumberSavedAgain(): void {

		[$suppliers] = $this->startShared();

		$eCashflow = $this->createDebit($suppliers[0], 120.0, []);
		$payments = [$this->allocate($eCashflow, $suppliers[0], 'A'), $this->settle($suppliers[1], 55.0, document: 'A')];

		foreach($payments as $hash) {
			$flipIds = SettlementLib::getFlipIds($hash);
			\journal\OperationLib::deleteVatFlip(\journal\OperationLib::getByHash($hash)->find(fn(\journal\Operation $eOperation) => in_array($eOperation['id'], $flipIds, TRUE)));
		}

		$this->assertVat(0.0, 25.0, 'contrôle du décor : rien n\'est déduit');

		$this->assertEquals([], $this->updateSettlement($payments[0]), 'le premier s\'enregistre');
		$this->assertVat(0.0, 25.0, 'le premier, sans rien changer');

		$this->assertEquals([], $this->deleteFromBank($payments[0]), 'le premier se supprime');
		$this->allocate(\bank\CashflowLib::getById($eCashflow['id']), $suppliers[0], 'A');
		$this->assertVat(20.0, 5.0, 'le premier, supprimé puis enregistré');

		foreach(['A-1', 'A'] as $document) {
			$this->assertEquals([], $this->updateSettlement($payments[1], ['document' => $document]), 'le second s\'enregistre au numéro '.$document);
		}

		$this->assertVat(25.0, 0.0, 'le second, renuméroté');

	}

	/** Payées avant l'ouverture, sur ce que le fournisseur doit déjà au titre de 2027 : leur taxe est déduite à l'ouverture. */
	public function testSharedNumberPaidBeforeOpening(): void {

		[$suppliers] = $this->startShared(isOpened: FALSE);

		foreach([120.0, 55.0] as $index => $amount) {
			$this->createWaitingEntry($suppliers[$index], 'B-'.$index, self::SUPPLIER, self::SERVICE, 100.0, 20.0);
			$this->settle($suppliers[$index], $amount, document: 'A');
		}

		$this->assertVat(0.0, 40.0, 'contrôle du décor : les deux factures de 2027 attendent');

		$this->openClosed();
		$this->assertVat(25.0, 40.0, 'à l\'ouverture');
		$this->assertForms('2027-01-01', '2027-01-31', 25.0, 0.0, -25.0);

	}

	/** Dans une écriture saisie au journal, l'ordre des lignes ne dit pas de qui est la taxe : elle continue d'attendre. */
	public function testSharedNumberOfEntry(): void {

		$this->start();

		$suppliers = [$this->createSupplier(), $this->createSupplier()];
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		foreach([
			[self::SERVICE, \journal\Operation::DEBIT, 100.0, $suppliers[0]],
			[self::SUPPLIER, \journal\Operation::CREDIT, 120.0, $suppliers[0]],
			[\account\AccountSetting::VAT_BUY_PENDING_CLASS, \journal\Operation::DEBIT, 20.0, new \thirdParty\ThirdParty()],
			[self::SERVICE, \journal\Operation::DEBIT, 50.0, $suppliers[1]],
			[\account\AccountSetting::VAT_BUY_PENDING_CLASS, \journal\Operation::DEBIT, 5.0, new \thirdParty\ThirdParty()],
			[self::SUPPLIER, \journal\Operation::CREDIT, 55.0, $suppliers[1]],
		] as [$account, $type, $amount, $eThirdParty]) {
			$this->createLine($hash, $account, $type, $amount, 20.0, $eThirdParty, 'A');
		}

		$this->settle($suppliers[1], 55.0, document: 'A');
		$this->assertVat(0.0, 25.0, 'rien n\'est déduit');

	}

	/**
	 * Une facture sans fournisseur, constatée au 408, a le numéro de celles d'un ou de deux fournisseurs : l'ouverture
	 * n'extourne qu'elle, et chaque règlement déduit la taxe de sa facture.
	 */
	public function testSharedNumberWithoutSupplierReversedAlone(): void {

		foreach([self::SUPPLIER, self::ASSET_SUPPLIER] as $supplier) {
			foreach([[0, self::SHARED_ONE], [1, self::SHARED_ONE], [0, self::SHARED_TWO], [1, self::SHARED_TWO], [2, self::SHARED_TWO]] as [$position, $invoices]) {

				[$suppliers] = $this->startWithoutSupplier($position, $invoices, $supplier, isReversedWhole: FALSE);

				$label = $supplier.', '.count($invoices).' fournisseur, au rang '.$position;
				$deducted = 0.0;
				$waiting = match(count($invoices)) {
					1 => 420.0,
					2 => 425.0,
				};

				$this->assertVat(0.0, $waiting, $label.', à l\'ouverture');

				foreach($invoices as [$index, $amount, , , $vat]) {

					$this->settle($suppliers[$index], $amount, document: 'A', supplier: $supplier);
					$deducted += $vat;
					$this->assertVat($deducted, $waiting - $deducted, $label.', '.$amount.' payés');

				}

				$this->assertForms('2027-01-01', '2027-01-31', $deducted, 0.0, -$deducted);

				$this->startAgain();

			}
		}

	}

	/**
	 * La clôture ne nomme qu'un fournisseur : la pièce sans fournisseur au numéro de sa facture est contre-passée seule, reste
	 * sans fournisseur, et chaque règlement déduit sa taxe.
	 */
	public function testSharedNumberWithoutSupplierOfOnlySupplier(): void {

		foreach(['une facture' => 1.0, 'un avoir' => -1.0] as $piece => $sign) {
			foreach(['2026-12-10' => 'avant', '2026-12-12' => 'après'] as $date => $order) {

				$label = $piece.' '.$order.' celle du fournisseur';

				$this->start();

				$eThirdParty = $this->createSupplier();

				$eProof = $this->createProof($eThirdParty, 'A', $sign * 240.0, $date, [['rate' => 20, 'base' => $sign * 200.0, 'amount' => $sign * 40.0]]);
				\proof\Proof::model()->update($eProof, ['thirdParty' => NULL, 'thirdPartyName' => 'Sans fiche '.uniqid()]);

				$this->createProof($eThirdParty, 'A', 120.0, '2026-12-11');
				$this->createProof($eThirdParty, 'B-0', 1200.0, '2026-12-20', [['rate' => 20, 'base' => 1000.0, 'amount' => 200.0]]);

				$this->accrueAll(self::GOODS);
				$this->close();
				$this->openClosed();

				$this->assertTrue(\proof\ProofLib::getById($eProof['id'])['thirdParty']->empty(), $label.' : le justificatif reste sans fournisseur');
				$this->assertVat(0.0, 220.0, $label.', à l\'ouverture');

				$this->settle($eThirdParty, 120.0, document: 'A');
				$this->assertVat(20.0, 200.0, $label.', 120 € payés');

				$this->settle($eThirdParty, 1200.0, document: 'B-0', date: '2027-01-25');
				$this->assertVat(220.0, 0.0, $label.', 1 200 € payés');

				$this->assertForms('2027-01-01', '2027-01-31', 220.0, 0.0, -220.0);

				$this->startAgain();

			}
		}

	}

	/**
	 * L'exercice ouvert avant que l'ouverture lise chaque écriture seule : elle y a extourné toutes les lignes de ce numéro,
	 * et le règlement des deux fournisseurs ne prend pas la taxe d'une autre facture encore due.
	 */
	public function testSharedNumberWithoutSupplier(): void {

		foreach([self::SUPPLIER, self::ASSET_SUPPLIER] as $supplier) {

			foreach([0 => 'avant les deux autres', 1 => 'entre les deux', 2 => 'après'] as $position => $order) {

				foreach([0 => 120.0, 1 => 55.0] as $paid => $amount) {

					[$suppliers] = $this->startWithoutSupplier($position, self::SHARED_TWO, $supplier);

					$this->settle($suppliers[$paid], $amount, document: 'A', supplier: $supplier);

					$this->assertVat(0.0, 400.0, $supplier.', '.$order.', le règlement '.$paid);
					$this->assertForms('2027-01-01', '2027-01-31', 0.0, 0.0, 0.0);

					$this->startAgain();

				}

			}

		}

	}

	/** Le même numéro chez un seul fournisseur connu : sa taxe est extournée aussi, et son règlement ne prend pas celle de sa facture suivante. */
	public function testSharedNumberWithoutSupplierOfOne(): void {

		foreach([self::SUPPLIER, self::ASSET_SUPPLIER] as $supplier) {

			foreach([0 => 'avant', 1 => 'après'] as $position => $order) {

				[$suppliers] = $this->startWithoutSupplier($position, self::SHARED_ONE, $supplier);

				$this->settle($suppliers[0], 120.0, document: 'A', supplier: $supplier);
				$this->assertVat(0.0, 400.0, $supplier.', '.$order);
				$this->assertForms('2027-01-01', '2027-01-31', 0.0, 0.0, 0.0);

				$this->startAgain();

			}

		}

	}

	/**
	 * L'ouverture ne contre-passe pas cette écriture, dont la structure n'a pas coché le journal : la facture sans fournisseur
	 * termine la sienne, et chaque règlement déduit sa taxe.
	 */
	public function testSharedNumberWithoutSupplierNotReversed(): void {

		foreach([0 => 'avant', 1 => 'au milieu', 2 => 'après'] as $position => $order) {

			[$suppliers] = $this->startWithoutSupplier($position, self::SHARED_TWO, isReversed: FALSE);

			$this->settle($suppliers[1], 55.0, document: 'A');
			$this->assertVat(5.0, 460.0, $order.', le second');

			$this->settle($suppliers[0], 120.0, document: 'A');
			$this->assertVat(25.0, 440.0, $order.', les deux');
			$this->assertForms('2027-01-01', '2027-01-31', 25.0, 0.0, -25.0);

			$this->startAgain();

		}

		foreach([0 => 'avant', 1 => 'après'] as $position => $order) {

			[$suppliers] = $this->startWithoutSupplier($position, self::SHARED_ONE, isReversed: FALSE);

			$this->settle($suppliers[0], 120.0, document: 'A');
			$this->assertVat(20.0, 440.0, $order.', un seul fournisseur');

			$this->startAgain();

		}

	}

	/** Payées avant l'ouverture : elle ne contre-passe que la facture sans fournisseur, et déduit la taxe des deux autres. */
	public function testSharedNumberWithoutSupplierPaidBeforeOpening(): void {

		foreach([TRUE, FALSE] as $isReversed) {

			[$suppliers] = $this->startWithoutSupplier(0, self::SHARED_TWO, isOpened: FALSE);

			foreach([120.0, 55.0] as $index => $amount) {
				$this->createWaitingEntry($suppliers[$index], 'C-'.$index, self::SUPPLIER, self::SERVICE, 100.0, 20.0);
				$this->settle($suppliers[$index], $amount, document: 'A');
			}

			$this->assertVat(0.0, 40.0, 'contrôle du décor : les deux factures de 2027 attendent');

			$this->openClosed($isReversed);
			$this->assertVat(25.0, $isReversed ? 440.0 : 480.0, $isReversed ? 'contre-passée' : 'gardée');

			$this->startAgain();

		}

	}

	/** La contre-passation d'une dette n'est pas un avoir du fournisseur : elle ne réduit pas la taxe de son autre facture. Un avoir du même montant la réduit. */
	public function testSharedNumberWithoutSupplierOtherInvoice(): void {

		foreach([0 => 'avant', 1 => 'après'] as $position => $order) {

			[$suppliers] = $this->startWithoutSupplier($position, self::SHARED_ONE);

			$this->settle($suppliers[0], 120.0, document: 'A');
			$this->settle($suppliers[0], 1080.0, document: 'B-0', date: '2027-01-25');
			$this->assertVat(180.0, 220.0, $order.', 1 080 € payés sur 1 200 €');
			$this->assertForms('2027-01-01', '2027-01-31', 180.0, 0.0, -180.0);

			$this->startAgain();

		}

		[$suppliers] = $this->startWithoutSupplier(0, self::SHARED_ONE);

		$this->createCreditNoteEntry($suppliers[0], 'AV-0', self::GOODS, vat: 20.0);
		$this->createUntaxedDebt($suppliers[0], 120.0);
		$this->assertVat(0.0, 380.0, 'contrôle du décor : un avoir de 120 €');

		$this->settle($suppliers[0], 1200.0, document: 'B-0');
		$this->assertVat(180.0, 200.0, 'la facture payée en entier, net de l\'avoir');

	}

	/** La pièce sans fournisseur est un avoir, au débit du 408 : il termine la sienne comme une facture. */
	public function testSharedNumberWithoutSupplierCreditNote(): void {

		foreach([[0, self::SHARED_ONE], [1, self::SHARED_ONE], [0, self::SHARED_TWO], [1, self::SHARED_TWO], [2, self::SHARED_TWO]] as [$position, $invoices]) {
			foreach([TRUE, FALSE] as $isReversed) {

				[$suppliers] = $this->startWithoutSupplier($position, $invoices, isReversed: $isReversed, without: [NULL, -240.0, 20, -200.0, -40.0]);

				$label = count($invoices).' fournisseur, avoir au rang '.$position.($isReversed ? ', contre-passé' : ', gardé');
				$deducted = 0.0;
				$waiting = $isReversed ? 400.0 : 360.0 + array_sum(array_column($invoices, 4));

				foreach($invoices as [$index, $amount, , , $vat]) {

					$this->settle($suppliers[$index], $amount, document: 'A');
					$deducted += $isReversed ? 0.0 : $vat;
					$this->assertVat($deducted, $waiting - $deducted, $label.', '.$amount.' payés');

				}

				$this->startAgain();

			}
		}

	}

	/**
	 * L'avoir de 240 € sans fournisseur, au numéro de la facture de 120 € d'un fournisseur ou à un autre, et la facture B-0 de
	 * 1 200 € du même fournisseur, constatés d'un coup à la clôture.
	 */
	private function startUnnamedCreditNote(string $document, string $date, bool $isReversed): \thirdParty\ThirdParty {

		$this->start();

		$eThirdParty = $this->createSupplier();

		$this->createUnnamedCreditNote($eThirdParty, $document, $date);
		$this->createProof($eThirdParty, 'A', 120.0, '2026-12-11');
		$this->createProof($eThirdParty, 'B-0', 1200.0, '2026-12-20', [['rate' => 20, 'base' => 1000.0, 'amount' => 200.0]]);

		$this->accrueAll(self::GOODS);
		$this->close();
		$this->openClosed($isReversed);

		return $eThirdParty;

	}

	private function createUnnamedCreditNote(\thirdParty\ThirdParty $eThirdParty, string $document, string $date): void {

		$eProof = $this->createProof($eThirdParty, $document, -240.0, $date, [['rate' => 20, 'base' => -200.0, 'amount' => -40.0]]);
		\proof\Proof::model()->update($eProof, ['thirdParty' => NULL, 'thirdPartyName' => 'Sans fiche '.uniqid()]);

	}

	/**
	 * Un avoir sans fournisseur baisse le compte d'attente et n'est la pièce de personne : les factures d'un fournisseur connu
	 * sont déduites en entier à leur paiement. Après une bascule à la main, celle que le compte ne couvre plus attend.
	 */
	public function testUnnamedCreditNote(): void {

		foreach(['2026-12-10' => 'avoir en premier', '2026-12-12' => 'entre les factures', '2026-12-22' => 'en dernier'] as $date => $order) {
			foreach([TRUE, FALSE] as $isReversed) {
				foreach([FALSE, TRUE] as $isManual) {

					$label = $order.($isReversed ? ', contre-passé' : ', gardé').($isManual ? ', 20 € basculés à la main' : '');
					$waiting = $isReversed ? 220.0 : 180.0;

					$eThirdParty = $this->startUnnamedCreditNote('Z', $date, $isReversed);
					$this->assertVat(0.0, $waiting, $label.', ouvert');

					if($isManual) {
						$this->createFlip(20.0, isOpening: FALSE);
					} else {
						$this->settle($eThirdParty, 120.0, document: 'A');
					}

					$this->assertVat(20.0, $waiting - 20.0, $label.', 20 € déduits');

					$deducted = ($isManual and $isReversed === FALSE) ? 20.0 : 220.0;

					$this->settle($eThirdParty, 1200.0, document: 'B-0', date: '2027-01-25');
					$this->assertVat($deducted, $waiting - $deducted, $label.', 1 200 € payés');

					$this->assertForms('2027-01-01', '2027-01-31', $deducted, 0.0, -$deducted);

					$this->startAgain();

				}
			}
		}

	}

	/**
	 * L'avoir soldé par la structure, puis les deux factures payées : elles sont déduites une fois, que leur taxe ait été basculée
	 * à la main ou non. Remboursé à la banque, l'avoir laisse sa taxe au compte d'attente.
	 */
	public function testUnnamedCreditNoteSettled(): void {

		$waiting = \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS;
		$toPay = \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_TO_PAY_CLASS;
		$toReverse = \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS;

		foreach([
			'remboursé à la banque' => [TRUE, [], 180.0, 0.0],
			'remboursé, puis sa taxe reversée' => [TRUE, [[$waiting, \journal\Operation::DEBIT, 40.0], [$toReverse, \journal\Operation::CREDIT, 40.0]], 220.0, 40.0],
			'annulé par une écriture' => [FALSE, [[self::GOODS, \journal\Operation::DEBIT, 200.0], [$waiting, \journal\Operation::DEBIT, 40.0], [$toPay, \journal\Operation::CREDIT, 240.0]], 220.0, 0.0],
			'imputé sur un autre fournisseur, sa taxe reversée' => [FALSE, [[$toPay, \journal\Operation::CREDIT, 240.0], [self::SUPPLIER, \journal\Operation::DEBIT, 240.0], [$waiting, \journal\Operation::DEBIT, 40.0], [$toReverse, \journal\Operation::CREDIT, 40.0]], 220.0, 40.0],
			'imputé hors taxe sur un autre fournisseur' => [FALSE, [[$toPay, \journal\Operation::CREDIT, 240.0], [self::SUPPLIER, \journal\Operation::DEBIT, 200.0], [$waiting, \journal\Operation::DEBIT, 40.0]], 220.0, 0.0],
			'annulé avec un achat du même fournisseur' => [FALSE, [[self::GOODS, \journal\Operation::DEBIT, 300.0], [$waiting, \journal\Operation::DEBIT, 40.0], [$toPay, \journal\Operation::CREDIT, 240.0], [self::SUPPLIER, \journal\Operation::CREDIT, 100.0]], 220.0, 0.0],
		] as $gesture => [$isRefunded, $lines, $opened, $reversed]) {
			foreach([FALSE, TRUE] as $isManual) {

				// Remboursé seulement, l'avoir réduit toujours le compte, qui ne couvre plus la seconde facture après une bascule à la main
				if($isManual and $lines === []) {
					continue;
				}

				$label = $gesture.($isManual ? ', 20 € basculés à la main' : '');

				$eThirdParty = $this->startUnnamedCreditNote('Z', '2026-12-10', FALSE);

				if($isRefunded) {
					$this->settle(new \thirdParty\ThirdParty(), -240.0, document: 'Z', supplier: $toPay);
				}

				$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
				$eThirdPartyOther = $this->createSupplier();

				foreach($lines as [$account, $type, $amount]) {
					$this->createLine($hash, $account, $type, $amount, 0.0, $eThirdPartyOther, 'Z');
				}

				if($isManual) {
					$this->createFlip(20.0, isOpening: FALSE);
				}

				$this->settle($eThirdParty, 1200.0, document: 'B-0', date: '2027-01-24');
				$this->settle($eThirdParty, 120.0, document: 'A', date: '2027-01-25');

				$this->assertVat(220.0 - $reversed, $opened - 220.0, $label);
				$this->assertForms('2027-01-01', '2027-01-31', 220.0, $reversed, $reversed - 220.0);

				$this->startAgain();

			}
		}

	}

	/** Les achats de l'exercice, leurs règlements, un rejet et un avoir n'empêchent pas de déduire les factures en entier : ils ne touchent pas à la taxe de l'avoir. */
	public function testUnnamedCreditNoteWithPurchase(): void {

		$eThirdParty = $this->startUnnamedCreditNote('Z', '2026-12-10', FALSE);

		$eThirdPartyOther = $this->createSupplier();
		$this->createWaitingEntry($eThirdPartyOther, 'C', self::SUPPLIER, self::SERVICE, 200.0, 40.0);
		$this->settle($eThirdPartyOther, 240.0, document: 'C');
		$this->assertVat(40.0, 180.0, 'une prestation de 240 € payée');

		$this->settle($eThirdPartyOther, -240.0, document: 'C', date: '2027-01-21');
		$this->assertVat(0.0, 220.0, 'le paiement rejeté');

		$this->createCreditNoteEntry($eThirdPartyOther, 'C', self::SERVICE, vat: 40.0);
		$this->assertVat(0.0, 180.0, 'la prestation annulée par un avoir');

		$this->settle($eThirdParty, 120.0, document: 'A');
		$this->settle($eThirdParty, 1200.0, document: 'B-0', date: '2027-01-25');
		$this->assertVat(220.0, -40.0, 'puis les deux factures');

	}

	/** La clôture de l'exercice et l'extourne d'un avoir plus ancien écrivent au compte d'attente et au 408 sans rien dire de l'avoir : les factures sont déduites en entier. */
	public function testUnnamedCreditNoteWithClosingEntries(): void {

		foreach(['' => 'clôture', \journal\JournalSetting::HASH_LETTER_RETAINED => 'extourne'] as $letter => $label) {

			$eThirdParty = $this->startUnnamedCreditNote('Z', '2026-12-10', FALSE);

			$hash = substr(\journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_ACCRUAL), strlen($letter)).$letter;

			foreach([
				[self::SERVICE, \journal\Operation::DEBIT, 5.0],
				[\account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, \journal\Operation::DEBIT, 1.0],
				[\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_TO_PAY_CLASS, \journal\Operation::CREDIT, 6.0],
			] as [$account, $type, $amount]) {
				$this->createLine($hash, $account, $type, $amount, 0.0, new \thirdParty\ThirdParty(), '');
			}

			$this->assertVat(0.0, 181.0, $label);

			$this->settle($eThirdParty, 120.0, document: 'A');
			$this->settle($eThirdParty, 1200.0, document: 'B-0', date: '2027-01-25');
			$this->assertVat(220.0, -39.0, $label.', puis les deux factures');

			$this->startAgain();

		}

	}

	/** Seul à l'ouverture, l'avoir laisse déduire en entier un achat de l'exercice. */
	public function testUnnamedCreditNoteAlone(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();

		$this->createUnnamedCreditNote($eThirdParty, 'Z', '2026-12-10');
		$this->accrueAll(self::GOODS);
		$this->close();
		$this->openClosed(FALSE);

		$this->createWaitingEntry($eThirdParty, 'C', self::SUPPLIER, self::GOODS, 200.0, 40.0);
		$this->assertVat(0.0, 0.0, 'un achat de 240 € reçu');

		$this->settle($eThirdParty, 240.0, document: 'C');
		$this->assertVat(40.0, -40.0, 'et payé');

	}

	/** L'ouverture ne reprend que des pièces sans fournisseur : une fois la taxe de la facture basculée à la main, celle d'un achat de l'exercice attend. */
	public function testUnnamedCreditNoteAmongUnnamed(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();

		$this->createUnnamedCreditNote($eThirdParty, 'Z', '2026-12-10');

		$eProof = $this->createProof($eThirdParty, 'W', 360.0, '2026-12-10', [['rate' => 20, 'base' => 300.0, 'amount' => 60.0]]);
		\proof\Proof::model()->update($eProof, ['thirdParty' => NULL, 'thirdPartyName' => 'Sans fiche '.uniqid()]);

		$this->accrueAll(self::GOODS);
		$this->close();
		$this->openClosed(FALSE);
		$this->assertVat(0.0, 20.0, 'contrôle du décor : l\'avoir de 240 € et la facture de 360 €');

		// La facture de 360 € payée et basculée par la structure
		for($i = 0; $i < 3; $i++) {
			$this->createFlip(20.0, isOpening: FALSE);
		}

		$this->createWaitingEntry($eThirdParty, 'C', self::SUPPLIER, self::GOODS, 200.0, 40.0);
		$this->assertVat(60.0, 0.0, 'un achat de 240 € reçu');

		$this->settle($eThirdParty, 240.0, document: 'C');
		$this->assertVat(60.0, 0.0, 'et payé');

	}

	/** Avant l'ouverture, l'avoir de l'exercice clos n'est pas encore au compte : la taxe déjà basculée à la main n'est pas déduite une seconde fois. */
	public function testUnnamedCreditNoteBeforeOpening(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();

		$this->createUnnamedCreditNote($eThirdParty, 'Z', '2026-12-10');
		$this->accrueAll(self::GOODS);
		$this->close();

		$this->createWaitingEntry($eThirdParty, 'C', self::SUPPLIER, self::GOODS, 200.0, 40.0);
		$this->createFlip(20.0, isOpening: FALSE);
		$this->createFlip(20.0, isOpening: FALSE);

		$this->settle($eThirdParty, 240.0, document: 'C');
		$this->assertVat(40.0, 0.0, 'l\'achat de 240 € payé');

	}

	/** Avant l'ouverture encore, avec une facture de même montant : la clôture constate 0 au compte de la taxe, comme s'il s'était ouvert sur ce solde. */
	public function testUnnamedCreditNoteBeforeOpeningWithInvoice(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();

		$this->createUnnamedCreditNote($eThirdParty, 'Z', '2026-12-05');
		$this->createProof($this->createSupplier(), 'W', 240.0, '2026-12-10', [['rate' => 20, 'base' => 200.0, 'amount' => 40.0]]);
		$this->accrueAll(self::GOODS);
		$this->close();

		$this->createWaitingEntry($eThirdParty, 'N', self::SUPPLIER, self::GOODS, 200.0, 40.0);
		$hash = $this->payAtJournal($eThirdParty, 240.0);
		$this->assertVat(40.0, 0.0, 'l\'achat de 240 € réglé au journal avec sa taxe');

		$this->settle($eThirdParty, 240.0, document: 'N', doubted: [$hash]);
		$this->assertVat(40.0, 0.0, 'puis payé en banque');

	}

	/** Un achat réglé au journal avec sa taxe, sans numéro de pièce, puis payé une seconde fois en banque, n'est déduit qu'une fois, que l'avoir soit repris, contre-passé ou pas encore à l'ouverture. */
	public function testUnnamedCreditNotePaidAtJournal(): void {

		foreach([
			'avoir gardé' => [TRUE, FALSE, -40.0],
			'contre-passé' => [TRUE, TRUE, 0.0],
			'avant l\'ouverture' => [FALSE, FALSE, 0.0],
		] as $label => [$isOpened, $isReversed, $waiting]) {

			$this->start();

			$eThirdParty = $this->createSupplier();

			$this->createUnnamedCreditNote($eThirdParty, 'Z', '2026-12-10');
			$this->accrueAll(self::GOODS);
			$this->close();

			if($isOpened) {
				$this->openClosed($isReversed);
			}

			$this->createWaitingEntry($eThirdParty, 'C', self::SUPPLIER, self::GOODS, 200.0, 40.0);
			$hash = $this->payAtJournal($eThirdParty, 240.0);
			$this->assertVat(40.0, $waiting, $label.', réglé au journal');

			$this->settle($eThirdParty, 240.0, document: 'C', date: '2027-01-24', doubted: [$hash]);
			$this->assertVat(40.0, $waiting, $label.', puis payé en banque');

			$this->startAgain();

		}

	}

	/**
	 * L'avoir imputé sur un fournisseur, puis repris par une écriture qui a la forme d'un achat, dans un ordre ou dans l'autre :
	 * une facture réglée au journal avec sa taxe, puis payée en banque, n'est déduite qu'une fois.
	 */
	public function testUnnamedCreditNoteCanceledInTwoEntries(): void {

		$toPay = \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_TO_PAY_CLASS;
		$waiting = \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS;

		$entries = [
			[[self::GOODS, \journal\Operation::DEBIT, 200.0], [$waiting, \journal\Operation::DEBIT, 40.0], [self::SUPPLIER, \journal\Operation::CREDIT, 240.0]],
			[[self::SUPPLIER, \journal\Operation::DEBIT, 240.0], [$toPay, \journal\Operation::CREDIT, 240.0]],
		];

		foreach(['reprise puis imputation' => $entries, 'imputation puis reprise' => array_reverse($entries)] as $label => $lines) {

			$eThirdParty = $this->startUnnamedCreditNote('Z', '2026-12-10', FALSE);
			$eThirdPartyOther = $this->createSupplier();

			foreach($lines as $entry) {

				$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

				foreach($entry as [$account, $type, $amount]) {
					$this->createLine($hash, $account, $type, $amount, 0.0, $eThirdPartyOther, 'Z');
				}

			}

			$this->assertVat(0.0, 220.0, $label);

			$hashPaid = $this->payAtJournal($eThirdParty, 120.0);
			$this->assertVat(20.0, 200.0, $label.', 120 € réglés au journal');

			$this->settle($eThirdParty, 1200.0, document: 'B-0', date: '2027-01-24');
			$this->settle($eThirdParty, 120.0, document: 'A', date: '2027-01-25', doubted: [$hashPaid]);
			$this->assertVat(220.0, 0.0, $label.', puis tout payé en banque');

			$this->startAgain();

		}

	}

	/** Une facture électronique que la déclaration de décembre a déduite avant son règlement n'empêche pas de déduire l'autre facture en entier. */
	public function testUnnamedCreditNoteWithDeclaredInvoicing(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();

		$this->createUnnamedCreditNote($eThirdParty, 'Z', '2026-12-10');
		$eInvoicing = $this->createElectronic($eThirdParty);
		$this->createProof($eThirdParty, 'B-0', 1200.0, '2026-12-20', [['rate' => 20, 'base' => 1000.0, 'amount' => 200.0]]);

		$this->accrueAll(self::GOODS);
		$this->close();
		$this->openClosed(FALSE);
		$this->assertAccounts([0.0, 0.0, 180.0, -1320.0], 'ouvert');

		$this->declareDecember();
		$this->assertAccounts([20.0, 0.0, 160.0, -1320.0], 'la déclaration déduit la facture électronique');

		$this->settle($eThirdParty, 1200.0, document: 'B-0', date: '2027-01-24');
		$this->assertAccounts([220.0, 0.0, -40.0, -120.0], '1 200 € payés');

		$this->settle($eThirdParty, 120.0, document: $eInvoicing['number'], date: '2027-01-25');
		$this->assertAccounts([220.0, 0.0, -40.0, 0.0], 'la facture électronique payée');

	}

	/**
	 * Une facture électronique déduite par la déclaration de décembre, puis payée en charge : le dépôt de janvier rend au compte
	 * d'attente la taxe déduite deux fois. Cette écriture n'empêche pas de déduire l'autre facture en entier.
	 */
	public function testUnnamedCreditNoteWithReclassedPayment(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();

		$this->createUnnamedCreditNote($eThirdParty, 'Z', '2026-12-10');
		$eInvoicing = $this->createElectronic($eThirdParty);
		$this->createProof($eThirdParty, 'B-0', 1200.0, '2026-12-20', [['rate' => 20, 'base' => 1000.0, 'amount' => 200.0]]);

		$this->accrueAll(self::GOODS);
		$this->close();
		$this->declareDecember();
		$this->payAsCharge($eThirdParty, [[self::GOODS, 100.0, 20.0, 20.0]]);
		$this->matchPayment($eInvoicing, 'F-2026-12', 120.0);
		$this->openClosed(FALSE);
		$this->assertAccounts([40.0, 0.0, 160.0, -1320.0], 'la facture électronique payée en charge');

		$this->depositJanuary();
		$this->assertAccounts([20.0, 0.0, 180.0, -1320.0], 'le dépôt de janvier reclasse le paiement');

		$this->settle($eThirdParty, 1200.0, document: 'B-0', date: '2027-02-10');
		$this->assertAccounts([220.0, 0.0, -20.0, -120.0], '1 200 € payés');

	}

	/** L'avoir remboursé à la banque, puis sa taxe reversée en deux écritures par le compte d'un fournisseur : une facture réglée au journal n'est déduite qu'une fois. */
	public function testUnnamedCreditNoteReversedThroughSupplier(): void {

		$eThirdParty = $this->startUnnamedCreditNote('Z', '2026-12-10', FALSE);
		$eThirdPartyOther = $this->createSupplier();

		$this->settle(new \thirdParty\ThirdParty(), -240.0, document: 'Z', supplier: \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_TO_PAY_CLASS);

		foreach([
			[\account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, self::SUPPLIER],
			[self::SUPPLIER, \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS],
		] as [$debit, $credit]) {
			$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
			$this->createLine($hash, $debit, \journal\Operation::DEBIT, 40.0, 0.0, $eThirdPartyOther, 'Z');
			$this->createLine($hash, $credit, \journal\Operation::CREDIT, 40.0, 0.0, $eThirdPartyOther, 'Z');
		}

		$hashPaid = $this->payAtJournal($eThirdParty, 120.0);
		$this->assertVat(-20.0, 200.0, '120 € réglés au journal');

		$this->settle($eThirdParty, 1200.0, document: 'B-0', date: '2027-01-24');
		$this->settle($eThirdParty, 120.0, document: 'A', date: '2027-01-25', doubted: [$hashPaid]);
		$this->assertVat(180.0, 0.0, 'puis les deux factures payées');

	}

	/**
	 * L'avoir remboursé et sa taxe reversée dans une écriture qui paie aussi une facture, ou qui enregistre aussi un achat sans
	 * taxe : une facture réglée au journal n'est déduite qu'une fois.
	 */
	public function testUnnamedCreditNoteReversedWithAnotherEntry(): void {

		$waiting = \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS;
		$toPay = \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_TO_PAY_CLASS;
		$toReverse = \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS;

		foreach(['avec le règlement de A' => TRUE, 'avec un achat sans taxe' => FALSE] as $label => $isPayment) {

			$eThirdParty = $this->startUnnamedCreditNote('Z', '2026-12-10', FALSE);
			$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

			if($isPayment) {

				$this->settle(new \thirdParty\ThirdParty(), -240.0, document: 'Z', supplier: $toPay);
				$this->createUntaxedDebt($eThirdParty, 120.0);

				$this->createLine($hash, self::SUPPLIER, \journal\Operation::DEBIT, 120.0, 0.0, $eThirdParty, '');
				$this->createLine($hash, '512', \journal\Operation::CREDIT, 120.0, 0.0, $eThirdParty, '');
				$this->createLine($hash, self::VAT_DEDUCTIBLE, \journal\Operation::DEBIT, 20.0, 20.0, $eThirdParty, '', vatRule: \journal\Operation::VAT_STD_DEDUCTIBLE);
				$this->createLine($hash, $waiting, \journal\Operation::CREDIT, 20.0, 0.0, $eThirdParty, '');

			} else {

				$eThirdPartyOther = $this->createSupplier();

				$this->createLine($hash, self::GOODS, \journal\Operation::DEBIT, 120.0, 0.0, $eThirdPartyOther, 'C');
				$this->createLine($hash, self::SUPPLIER, \journal\Operation::CREDIT, 120.0, 0.0, $eThirdPartyOther, 'C');
				$this->createLine($hash, $toPay, \journal\Operation::CREDIT, 240.0, 0.0, new \thirdParty\ThirdParty(), 'Z');
				$this->createLine($hash, '512', \journal\Operation::DEBIT, 240.0, 0.0, new \thirdParty\ThirdParty(), 'Z');

			}

			$this->createLine($hash, $waiting, \journal\Operation::DEBIT, 40.0, 0.0, new \thirdParty\ThirdParty(), 'Z');
			$this->createLine($hash, $toReverse, \journal\Operation::CREDIT, 40.0, 0.0, new \thirdParty\ThirdParty(), 'Z');

			$hashPaid = $isPayment ? $hash : $this->payAtJournal($eThirdParty, 120.0);

			$this->assertVat(-20.0, 200.0, $label);

			$this->settle($eThirdParty, 1200.0, document: 'B-0', date: '2027-01-24');
			$this->settle($eThirdParty, 120.0, document: 'A', date: '2027-01-25', doubted: [$hashPaid]);
			$this->assertVat(180.0, 0.0, $label.', puis les deux factures payées');

			$this->startAgain();

		}

	}

	/** Un ancien solde au compte d'attente ne laisse pas déduire une seconde fois une facture réglée au journal. */
	public function testUnnamedCreditNoteWithFormerBalance(): void {

		$eThirdParty = $this->startUnnamedCreditNote('Z', '2026-12-10', FALSE);

		$eOperation = $this->createLine(\journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE), \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, \journal\Operation::DEBIT, 50.0, 0.0, new \thirdParty\ThirdParty(), '');
		\journal\Operation::model()->update($eOperation, ['isOpening' => TRUE]);

		$hash = $this->payAtJournal($eThirdParty, 120.0);
		$this->assertVat(20.0, 210.0, '120 € réglés au journal');

		$this->settle($eThirdParty, 1200.0, document: 'B-0', date: '2027-01-24');
		$this->settle($eThirdParty, 120.0, document: 'A', date: '2027-01-25', doubted: [$hash]);
		$this->assertVat(220.0, 10.0, 'puis les deux factures payées');

	}

	/**
	 * Le même avoir au numéro de la facture de 120 €, avec un second fournisseur connu : l'ouverture le contre-passe seul, et
	 * chaque règlement déduit sa taxe. Un exercice ouvert quand elle contre-passait tout le numéro a perdu cette facture.
	 */
	public function testUnnamedCreditNoteAtSharedNumber(): void {

		foreach([0 => 'avoir avant la facture', 1 => 'après'] as $position => $order) {
			foreach([
				'contre-passé seul' => [TRUE, FALSE, 420.0, 20.0],
				'contre-passé avec la facture' => [TRUE, TRUE, 400.0, 0.0],
				'gardé' => [FALSE, FALSE, 380.0, 20.0],
			] as $opening => [$isReversed, $isReversedWhole, $waiting, $deducted]) {

				[$suppliers] = $this->startWithoutSupplier($position, self::SHARED_ONE, isReversed: $isReversed, isReversedWhole: $isReversedWhole, without: [NULL, -240.0, 20, -200.0, -40.0]);

				$label = $order.', '.$opening;

				if($isReversedWhole) {
					$this->createUntaxedDebt($suppliers[0], 120.0);
				}

				$this->settle($suppliers[0], 120.0, document: 'A');
				$this->assertVat($deducted, $waiting - $deducted, $label.', 120 € payés');

				foreach($suppliers as $index => $eThirdParty) {
					$this->settle($eThirdParty, 1200.0, document: 'B-'.$index, date: '2027-01-2'.(5 + $index));
					$deducted += 200.0;
					$this->assertVat($deducted, $waiting - $deducted, $label.', 1 200 € payés au fournisseur '.$index);
				}

				$this->assertForms('2027-01-01', '2027-01-31', $deducted, 0.0, -$deducted);

				$this->startAgain();

			}
		}

	}

	/** La facture contre-passée, enregistrée de nouveau puis payée : sa taxe est déduite une fois. */
	public function testSharedNumberWithoutSupplierRecordedAgain(): void {

		foreach([0 => 'avant', 1 => 'après'] as $position => $order) {

			[$suppliers] = $this->startWithoutSupplier($position, self::SHARED_ONE);

			$this->createWaitingEntry($suppliers[0], 'A', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
			$this->settle($suppliers[0], 120.0, document: 'A');
			$this->assertVat(20.0, 400.0, $order.', la facture enregistrée de nouveau');

			$this->settle($suppliers[0], 1200.0, document: 'B-0', date: '2027-01-25');
			$this->assertVat(220.0, 200.0, $order.', puis la seconde facture');
			$this->assertForms('2027-01-01', '2027-01-31', 220.0, 0.0, -220.0);

			$this->startAgain();

		}

	}

	/** La contre-passation d'une ouverture qui suit un livre des recettes se lit comme avant : elle réduit la taxe déduite. */
	public function testReversalAfterBook(): void {

		$this->start();
		\financialYear\FinancialYear::model()->whereId($this->getYear(2026)['id'])->update(['accountingMode' => \financialYear\FinancialYear::CASH_RECEIPTS]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$eThirdParty = $this->createSupplier();
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_ACCRUAL.\journal\JournalSetting::HASH_LETTER_RETAINED);

		$this->createLine($hash, self::GOODS, \journal\Operation::CREDIT, 100.0, 20.0, $eThirdParty, 'A');
		$this->createLine($hash, \account\AccountSetting::VAT_BUY_PENDING_CLASS, \journal\Operation::CREDIT, 20.0, 20.0, new \thirdParty\ThirdParty(), 'A');
		$this->createLine($hash, self::SUPPLIER, \journal\Operation::DEBIT, 120.0, 0.0, $eThirdParty, 'A');

		$this->createUntaxedDebt($eThirdParty, 120.0);
		$this->createWaitingEntry($eThirdParty, 'B', self::SUPPLIER, self::SERVICE, 1000.0, 200.0);
		$this->settle($eThirdParty, 1200.0, document: 'B');
		$this->assertVat(180.0, 0.0, 'la facture de 1 200 € payée en entier');

	}

	/** L'ouverture a contre-passé tout un autre numéro, dont une dette a le même montant : la facture de celui-ci garde sa taxe. */
	public function testSharedNumberBesideReversedOne(): void {

		$this->start();

		[$eThirdParty, $eThirdPartyShared] = [$this->createSupplier(), $this->createSupplier()];

		$this->createProof($eThirdParty, 'A', 120.0, '2026-12-10');
		$this->createProof($eThirdPartyShared, 'A', 55.0, '2026-12-11', [['rate' => 10, 'base' => 50.0, 'amount' => 5.0]]);
		$this->createProof($this->createSupplier(), 'C', 120.0, '2026-12-12');

		$eProof = $this->createProof($eThirdParty, 'C', 240.0, '2026-12-13', [['rate' => 20, 'base' => 200.0, 'amount' => 40.0]]);
		\proof\Proof::model()->update($eProof, ['thirdParty' => NULL, 'thirdPartyName' => 'Sans fiche '.uniqid()]);

		$this->accrueAll(self::GOODS);
		$this->close();
		$this->openClosedReversingWholeNumber('C');
		$this->assertVat(0.0, 25.0, 'contrôle du décor : le seul numéro de la facture sans fournisseur est contre-passé, en entier');

		$this->settle($eThirdParty, 120.0, document: 'A');
		$this->assertVat(20.0, 5.0, 'la facture de 120 € payée');
		$this->assertForms('2027-01-01', '2027-01-31', 20.0, 0.0, -20.0);

		$this->settle($eThirdPartyShared, 55.0, document: 'A');
		$this->assertVat(25.0, 0.0, 'puis celle de 55 €');

	}

	/**
	 * L'extourne de la facture de 120 € retirée avec sa taxe, celle de 55 € reste : la première est de nouveau due, et sa taxe
	 * est déduite à son paiement. L'ouverture n'écrit jamais ce cas.
	 */
	public function testSharedNumberReversedInPart(): void {

		foreach([1 => 'entre les deux', 2 => 'après'] as $position => $order) {

			[$suppliers] = $this->startWithoutSupplier($position, self::SHARED_TWO);
			$this->assertEquals(2, $this->deleteReversal($suppliers[0]), 'contrôle du décor : la charge et la dette du premier');
			$this->assertEquals(1, \journal\Operation::model()
				->whereFinancialYear($this->getYear(2027))
				->whereIsOpening(FALSE)
				->whereDate('2027-01-01')
				->whereAccountLabel('LIKE', \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS.'%')
				->whereAmount(20.0)
				->delete(), 'contrôle du décor : et sa taxe');

			$this->settle($suppliers[1], 55.0, document: 'A');
			$this->assertVat(0.0, 420.0, $order.', la facture contre-passée payée');

			$this->settle($suppliers[0], 120.0, document: 'A');
			$this->assertVat(20.0, 400.0, $order.', la facture de 120 € payée');

			$this->startAgain();

		}

	}

	/** Deux dettes du même montant à ce numéro, chez un fournisseur ou chez deux : l'extourne ne dit pas laquelle elle contre-passe. */
	public function testSharedNumberWithoutSupplierOfSameAmount(): void {

		$cases = [
			'un fournisseur' => [[0, 120.0, 20, 100.0, 20.0], [0, 120.0, 20, 100.0, 20.0]],
			'deux fournisseurs' => [[0, 120.0, 20, 100.0, 20.0], [1, 120.0, 20, 100.0, 20.0]],
		];

		foreach($cases as $label => $invoices) {

			[$suppliers] = $this->startWithoutSupplier(1, $invoices);

			foreach($invoices as $position => [$index]) {
				$this->settle($suppliers[$index], 120.0, document: 'A', date: '2027-01-2'.$position);
			}

			$this->assertVat(0.0, 400.0, $label.', contre-passées');
			$this->startAgain();

		}

		// L'extourne du premier retirée : l'ouverture n'écrit jamais ce cas
		[$suppliers] = $this->startWithoutSupplier(1, $cases['deux fournisseurs']);
		$this->assertEquals(2, $this->deleteReversal($suppliers[0]), 'contrôle du décor : la charge et la dette du premier');

		foreach($suppliers as $position => $eThirdParty) {
			$this->settle($eThirdParty, 120.0, document: 'A', date: '2027-01-2'.$position);
			$this->assertVat(0.0, 400.0, 'une seule contre-passée, le règlement '.$position);
		}

		$this->startAgain();

		[$suppliers] = $this->startWithoutSupplier(1, $cases['deux fournisseurs'], isReversed: FALSE);

		foreach($suppliers as $position => $eThirdParty) {
			$this->settle($eThirdParty, 120.0, document: 'A', date: '2027-01-2'.$position);
			$this->assertVat(20.0 * ($position + 1), 480.0 - 20.0 * ($position + 1), 'aucune contre-passée, le règlement '.$position);
		}

	}

	/** Le justificatif sans fournisseur, détaché de l'écriture après la clôture, ne change rien. */
	public function testSharedNumberWithoutSupplierDetached(): void {

		foreach([self::SUPPLIER, self::ASSET_SUPPLIER] as $supplier) {

			foreach(['un fournisseur' => self::SHARED_ONE, 'deux fournisseurs' => self::SHARED_TWO] as $label => $invoices) {

				[$suppliers, $eProof] = $this->startWithoutSupplier(0, $invoices, $supplier);

				$this->assertTrue(\proof\Operation::model()->whereProof($eProof)->delete() > 0, 'contrôle du décor : le justificatif était rattaché');

				$this->settle($suppliers[0], 120.0, document: 'A', supplier: $supplier);
				$this->assertVat(0.0, 400.0, $supplier.', '.$label);

				$this->startAgain();

			}

		}

	}

	/** Le justificatif du premier est détaché après la clôture : son taux ne se lit plus, et sa taxe attend au lieu de prendre celui de l'autre. */
	public function testSharedNumberDetached(): void {

		[$suppliers, $proofs] = $this->startShared();

		\proof\Operation::model()->whereProof($proofs[0])->delete();

		$this->settle($suppliers[0], 120.0, document: 'A');
		$this->assertVat(0.0, 25.0, 'le premier');

		$this->settle($suppliers[1], 55.0, document: 'A');
		$this->assertVat(5.0, 20.0, 'le second');
		$this->assertEquals([[10.0, 5.0]], $this->getRatesFlipped($suppliers[1]), 'à son taux');

	}

	/** Un avoir de 4 € de taxe : la facture payée en entier n'en déduit que le net, et son rejet ne reprend que ce qui est encore déduit. */
	public function testSharedNumberLimitedByCreditNote(): void {

		[$suppliers] = $this->startShared(account: self::SERVICE);

		$this->createCreditNoteEntry($suppliers[0], 'AV-0');
		$this->createUntaxedDebt($suppliers[0]);
		$this->assertVat(0.0, 21.0, 'contrôle du décor');

		$this->settle($suppliers[0], 120.0, document: 'A');
		$this->assertVat(16.0, 5.0, 'la facture payée en entier, net de l\'avoir');

		$this->settle($suppliers[0], -120.0, date: '2027-01-25');
		$this->assertVat(0.0, 21.0, 'le règlement rejeté, sans numéro');

	}

	/** Deux avoirs encore dus, au même numéro chez deux fournisseurs, n'empêchent pas de déduire la facture d'un troisième. */
	public function testSharedNumberOfDueCreditNotes(): void {

		$this->start();

		foreach([1, 2] as $position) {
			$this->accrue($this->createProof($this->createSupplier(), 'AV', -120.0, '2026-12-2'.$position, [['rate' => 20, 'base' => -100.0, 'amount' => -20.0]]), self::GOODS);
		}

		$eThirdParty = $this->createSupplier();
		$this->accrue($this->createProof($eThirdParty, 'A', 120.0, '2026-12-20'), self::GOODS);
		$this->open();

		$this->assertVat(0.0, -20.0, 'contrôle du décor');

		$this->settle($eThirdParty, 120.0, document: 'A');
		$this->assertVat(20.0, -40.0, 'la facture du troisième');

	}

	/** Deux factures du même fournisseur au même numéro, constatées à la clôture : chaque règlement déduit sa taxe. */
	public function testTwiceTheNumberAtOneRate(): void {

		[$eThirdParty] = $this->startTwice([[120.0, [20 => 20.0]], [60.0, [20 => 10.0]]]);

		$this->settle($eThirdParty, 120.0, document: 'A');
		$this->assertVat(20.0, 10.0, 'la première payée');

		$this->settle($eThirdParty, 60.0, document: 'A');
		$this->assertVat(30.0, 0.0, 'les deux payées');

	}

	/** La même, à deux taux : chaque règlement déduit la taxe de la facture dont il fait le total. */
	public function testTwiceTheNumberAtTwoRates(): void {

		[$eThirdParty] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]]);

		$this->settle($eThirdParty, 120.0, document: 'A');
		$this->assertVat(20.0, 5.0, 'la première payée');

		$this->settle($eThirdParty, 55.0, document: 'A');
		$this->assertVat(25.0, 0.0, 'les deux payées');
		$this->assertEquals(['10' => 5.0, '20' => 20.0], $this->readRates(), 'chaque taux garde sa taxe');

	}

	/** La plus petite payée la première. */
	public function testTwiceTheNumberInTheOtherOrder(): void {

		[$eThirdParty] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]]);

		$this->settle($eThirdParty, 55.0, document: 'A');
		$this->assertVat(5.0, 20.0, 'la seconde payée');

		$this->settle($eThirdParty, 120.0, document: 'A');
		$this->assertVat(25.0, 0.0, 'les deux payées');
		$this->assertEquals(['10' => 5.0, '20' => 20.0], $this->readRates(), 'chaque taux garde sa taxe');

	}

	/** 60 € ne disent pas la facture payée, dont le taux change la taxe : elle attend le solde des deux. */
	public function testTwiceTheNumberPartlyPaid(): void {

		[$eThirdParty] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]]);

		$this->settle($eThirdParty, 60.0, document: 'A');
		$this->assertVat(0.0, 25.0, 'un paiement partiel');

		$this->settle($eThirdParty, 115.0, document: 'A');
		$this->assertVat(25.0, 0.0, 'le reste');
		$this->assertEquals(['10' => 5.0, '20' => 20.0], $this->readRates(), 'chaque taux garde sa taxe');

	}

	/** Les deux payées d'un seul règlement. */
	public function testTwiceTheNumberPaidAtOnce(): void {

		[$eThirdParty] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]]);

		$this->settle($eThirdParty, 175.0, document: 'A');
		$this->assertVat(25.0, 0.0, 'les deux payées');
		$this->assertEquals(['10' => 5.0, '20' => 20.0], $this->readRates(), 'chaque taux garde sa taxe');

	}

	/** À un seul taux et un seul compte, un paiement partiel porte la même taxe quelle que soit la facture : aucun centime ne se perd. */
	public function testTwiceTheNumberPartlyPaidAtOneRate(): void {

		[$eThirdParty] = $this->startTwice([[120.0, [20 => 20.0]], [60.0, [20 => 10.0]]]);

		$this->settle($eThirdParty, 70.0, document: 'A');
		$this->assertVat(11.67, 18.33, '70 € sur 180');

		$this->settle($eThirdParty, 70.0, document: 'A');
		$this->assertVat(23.33, 6.67, '140 € sur 180');

		$this->settle($eThirdParty, 40.0, document: 'A');
		$this->assertVat(30.0, 0.0, 'les deux payées');

	}

	/** Deux factures du même total et de la même taxe : la facture payée importe peu. */
	public function testTwiceTheNumberAndTheAmount(): void {

		[$eThirdParty] = $this->startTwice([[120.0, [20 => 20.0]], [120.0, [20 => 20.0]]]);

		$this->settle($eThirdParty, 120.0, document: 'A');
		$this->assertVat(20.0, 20.0, 'une payée');

		$this->settle($eThirdParty, 120.0, document: 'A');
		$this->assertVat(40.0, 0.0, 'les deux payées');

	}

	/** Deux factures du même total à deux taux : rien ne dit laquelle est payée, sauf le justificatif du règlement. */
	public function testTwiceTheAmountAtTwoRates(): void {

		foreach([[NULL, 0.0], [0, 10.0], [1, 18.33]] as [$position, $deducted]) {

			[$eThirdParty, $proofs] = $this->startTwice([[110.0, [10 => 10.0]], [110.0, [20 => 18.33]]]);
			$label = ($position === NULL) ? 'sans justificatif' : 'justificatif '.$position;

			$this->settle($eThirdParty, 110.0, ($position === NULL) ? [] : [$proofs[$position]], 'A');
			$this->assertVat($deducted, round(28.33 - $deducted, 2), $label.' : une payée');

			$this->settle($eThirdParty, 110.0, document: 'A');
			$this->assertVat(28.33, 0.0, $label.' : les deux payées');

			$this->startAgain();

		}

	}

	/** Une facture à deux taux, une autre à un seul. */
	public function testTwiceTheNumberOfAnInvoiceAtTwoRates(): void {

		[$eThirdParty] = $this->startTwice([[225.5, [20 => 20.0, '5.5' => 5.5]], [55.0, [10 => 5.0]]]);

		$this->settle($eThirdParty, 225.5, document: 'A');
		$this->assertVat(25.5, 5.0, 'la facture à deux taux');

		$this->settle($eThirdParty, 55.0, document: 'A');
		$this->assertVat(30.5, 0.0, 'les deux payées');

	}

	/** 55 € sont le total de la seconde, mais le justificatif du paiement est celui de la première : elle est payée en partie. */
	public function testTwiceTheNumberNamedByTheProof(): void {

		[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]]);

		$this->settle($eThirdParty, 55.0, [$proofs[0]], 'A');
		$this->assertVat(9.17, 15.83, '55 € sur 120');

		$this->settle($eThirdParty, 120.0, document: 'A');
		$this->assertVat(25.0, 0.0, 'les deux payées');
		$this->assertEquals(['10' => 5.0, '20' => 20.0], $this->readRates(), 'chaque taux garde sa taxe');

	}

	/** Une facture et son avoir au même numéro : la taxe nette est déduite une fois le net payé. */
	public function testTwiceTheNumberWithACreditNote(): void {

		[$eThirdParty] = $this->startTwice([[120.0, [20 => 20.0]], [-55.0, [10 => -5.0]]]);

		$this->settle($eThirdParty, 65.0, document: 'A');
		$this->assertVat(15.0, 0.0, 'le net payé');

	}

	/**
	 * Une seule facture de deux taux, dont une reprise est à un troisième : rien ne dit ce qu'elle a repris. La taxe attend même
	 * tout payé, comme avant ce lot. Ce n'est pas la règle, qui déduit toute la taxe d'une facture payée.
	 */
	public function testReversalAtAnotherRate(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createEntryOfRates($eThirdParty, 'F-1', [[100.0, 20.0, 20.0], [100.0, 5.5, 5.5]]);

		$this->settle($eThirdParty, 225.5, document: 'F-1');
		$hash = $this->settle($eThirdParty, -225.5, document: 'F-1');
		$this->assertVat(0.0, 25.5, 'le règlement rejeté');

		$this->assertEquals(1, \journal\Operation::model()
			->whereHash($hash)
			->whereAccountLabel('LIKE', \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS.'%')
			->whereVatRate(5.5)
			->update(['vatRate' => 10.0]), 'contrôle du décor : le taux d\'une reprise change');

		$this->settle($eThirdParty, 225.5, document: 'F-1');
		$this->assertVat(0.0, 25.5, 'la facture payée de nouveau');

	}

	/** Une prestation dont le règlement est rejeté : sa taxe est reprise à son taux, celle de l'autre reste déduite. */
	public function testTwiceTheNumberRejected(): void {

		foreach([[120.0, 20.0, 20.0], [55.0, 5.0, 10.0]] as [$rejected, $vat, $vatRate]) {

			[$eThirdParty] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]], self::SERVICE);

			$this->settle($eThirdParty, 55.0, document: 'A');
			$this->assertVat(5.0, 20.0, 'la seconde payée');

			$this->settle($eThirdParty, 120.0, document: 'A');
			$this->assertVat(25.0, 0.0, 'les deux payées');

			$hash = $this->settle($eThirdParty, -$rejected, document: 'A');
			$this->assertVat(25.0 - $vat, $vat, $rejected.' rejetés');
			$this->assertEquals([[$vat, $vatRate]], array_map(fn(array $line) => [$line[1], $line[2]], $this->getReversals($hash)), $rejected.' rejetés : la taxe reprise et son taux');

			$this->startAgain();

		}

	}

	/** Le justificatif de la seconde est à un autre numéro : son taux n'est pas connu, et la taxe attend que les deux soient payées. */
	public function testTwiceTheNumberWithoutItsProof(): void {

		foreach([[120.0, 55.0], [55.0, 120.0]] as $amounts) {

			[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]]);

			\proof\Proof::model()->update($proofs[1], ['number' => 'B']);

			$this->settle($eThirdParty, $amounts[0], document: 'A');
			$this->assertVat(0.0, 25.0, $amounts[0].' payés');

			$hash = $this->settle($eThirdParty, $amounts[1], document: 'A');
			$this->assertVat(25.0, 0.0, 'les deux payées');

			$this->assertEquals([
				['401', \journal\Operation::DEBIT, $amounts[1], 0.0],
				['512', \journal\Operation::CREDIT, $amounts[1], 0.0],
				['44566', \journal\Operation::DEBIT, 25.0, 20.0],
				['44586', \journal\Operation::CREDIT, 25.0, 0.0],
			], $this->readEntry($hash), 'la taxe est écrite au taux du justificatif resté');

			$this->startAgain();

		}

	}

	/** Une prestation, dont le second règlement est rejeté : la première facture reste payée, sa taxe reste déduite. */
	public function testTwiceTheNumberWithoutItsProofRejected(): void {

		[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]], self::SERVICE);

		\proof\Proof::model()->update($proofs[1], ['number' => 'B']);

		foreach([[120.0, 0.0, 25.0], [55.0, 25.0, 0.0], [-55.0, 20.0, 5.0]] as [$amount, $deducted, $waiting]) {
			$this->settle($eThirdParty, $amount, document: 'A');
			$this->assertVat($deducted, $waiting, $amount.' payés');
		}

	}

	/** @return list<array{string, string, float, float}> La classe, le sens, le montant et le taux des lignes du règlement */
	private function readEntry(string $hash): array {

		$lines = \journal\OperationLib::getByHash($hash)->makeArray(fn(\journal\Operation $eOperation) => [
			first(array_filter(['44566', '44586', '401', '512'], fn(string $class) => str_starts_with($eOperation['accountLabel'], $class))),
			$eOperation['type'], (float)$eOperation['amount'], (float)$eOperation['vatRate'],
		]);

		sort($lines);

		return $lines;

	}

	/** Le justificatif de la seconde n'est pas de son montant : la taxe attend que les deux soient payées. */
	public function testTwiceTheNumberOfAnotherAmount(): void {

		[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]]);

		\proof\Proof::model()->update($proofs[1], ['amount' => 66.0]);

		$this->settle($eThirdParty, 120.0, document: 'A');
		$this->assertVat(0.0, 25.0, 'la première payée');

		$this->settle($eThirdParty, 55.0, document: 'A');
		$this->assertVat(25.0, 0.0, 'les deux payées');

	}

	/** Un seul justificatif, dont le taux est celui des deux : la part payée est déduite. */
	public function testTwiceTheNumberAndTheAmountWithOneProof(): void {

		foreach([[[240.0, 40.0, 0.0]], [[120.0, 20.0, 20.0], [120.0, 40.0, 0.0]]] as $settlements) {

			[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [120.0, [20 => 20.0]]]);

			\proof\Proof::model()->update($proofs[1], ['number' => 'B']);

			foreach($settlements as [$amount, $deducted, $waiting]) {
				$this->settle($eThirdParty, $amount, document: 'A');
				$this->assertVat($deducted, $waiting, $amount.' payés');
			}

			$this->startAgain();

		}

	}

	/** Un fournisseur arrondit la taxe ligne par ligne : un centime d'écart sur une facture est le même taux, deux ne le sont plus. */
	public function testTwiceTheNumberWithOneProofAndRounding(): void {

		foreach(['10.01' => 15.01, '9.99' => 15.0, '10.02' => 0.0, '9.98' => 0.0] as $vat => $deducted) {

			[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [60.0, [20 => 10.0]]]);

			\proof\Proof::model()->update($proofs[1], ['number' => 'B']);

			// La constatation calcule la taxe sur le total : l'écart est posé dans l'écriture, comme la structure le corrige
			$this->assertEquals(2, $this->updateAccruedVat(10.0, (float)$vat), 'contrôle du décor : l\'écriture de clôture et son à-nouveau');

			$this->settle($eThirdParty, 90.0, document: 'A');
			$this->assertVat($deducted, round(20.0 + (float)$vat - $deducted, 2), $vat.' de taxe sur 60');

			$this->startAgain();

		}

	}

	/** Porte la taxe d'une facture constatée de $from à $to, dans l'écriture de clôture et le solde repris à l'ouverture. */
	private function updateAccruedVat(float $from, float $to): int {

		return (
			\journal\Operation::model()
				->whereFinancialYear($this->getYear(2026))
				->whereDocument('A')
				->whereAccountLabel('LIKE', \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS.'%')
				->whereAmount($from)
				->update(['amount' => $to]) +
			\journal\Operation::model()
				->whereFinancialYear($this->getYear(2027))
				->whereIsOpening(TRUE)
				->whereAccountLabel('LIKE', \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS.'%')
				->update(['amount' => new \Sql('amount + '.sprintf('%.2F', $to - $from))])
		);

	}

	/** Une facture taxée pour moitié et une autre en entier, au même taux : la part de taxe n'est pas la même dans les deux. */
	public function testTwiceTheNumberUnevenlyTaxed(): void {

		[$eThirdParty] = $this->startTwice([[120.0, [20 => 20.0]], [110.0, [20 => 10.0, 0 => 50.0]]]);

		$this->settle($eThirdParty, 50.0, document: 'A');
		$this->assertVat(0.0, 30.0, 'un paiement partiel');

		$this->settle($eThirdParty, 180.0, document: 'A');
		$this->assertVat(30.0, 0.0, 'les deux payées');

	}

	/** Deux factures identiques à deux taux : la taxe est la même, quelle que soit celle qui est payée. */
	public function testTwiceTheInvoiceAtTwoRates(): void {

		[$eThirdParty] = $this->startTwice([[225.5, [20 => 20.0, '5.5' => 5.5]], [225.5, [20 => 20.0, '5.5' => 5.5]]]);

		$this->settle($eThirdParty, 225.5, document: 'A');
		$this->assertVat(25.5, 25.5, 'une payée');

		$this->settle($eThirdParty, 225.5, document: 'A');
		$this->assertVat(51.0, 0.0, 'les deux payées');

	}

	/**
	 * 55 € font le total de la facture à 20 % : sa taxe est déduite. Le justificatif rattaché ensuite dit une partie de l'autre,
	 * à 10 % : la déduction demeure, jusqu'à ce que le règlement soit enregistré de nouveau ou que tout soit payé.
	 */
	public function testTwiceTheNumberNamedAfterwards(): void {

		[$eThirdParty, $proofs] = $this->startTwice([[120.0, [10 => 10.91]], [55.0, [20 => 9.17]]]);

		$hash = $this->settle($eThirdParty, 55.0, document: 'A');
		$this->assertVat(9.17, 10.91, 'la taxe de la facture du même total');

		$this->attachToEntry($proofs[0], $hash);
		$this->assertVat(9.17, 10.91, 'le justificatif de l\'autre rattaché');

		$this->assertEquals([], $this->deleteEntry($hash), 'le règlement est supprimé');
		$this->assertVat(0.0, 20.08, 'rien n\'est payé');

		$this->settle($eThirdParty, 55.0, [$proofs[0]], 'A');
		$this->assertVat(5.0, 15.08, 'enregistré de nouveau avec son justificatif : 55 € sur 120');

		$this->settle($eThirdParty, 120.0, document: 'A');
		$this->assertVat(20.08, 0.0, 'les deux payées');

	}

	/** La même, la déduction prise dans une déclaration : le règlement ne se supprime plus, et le solde des deux rend la taxe exacte. */
	public function testTwiceTheNumberNamedOnceDeclared(): void {

		[$eThirdParty, $proofs] = $this->startTwice([[120.0, [10 => 10.91]], [55.0, [20 => 9.17]]]);

		$hash = $this->settle($eThirdParty, 55.0, document: 'A');
		\journal\Operation::model()->whereHash($hash)->whereAccountLabel('LIKE', self::VAT_DEDUCTIBLE.'%')->update(['vatDeclaration' => $this->createDeclared()]);

		$this->attachToEntry($proofs[0], $hash);

		$measure = $this->read();
		$this->assertEquals([9.17, 10.91], [$measure[self::VAT_DEDUCTIBLE], $measure['waiting']], 'le justificatif de l\'autre rattaché');

		$this->assertTrue($this->deleteEntry($hash) !== [], 'le règlement déclaré ne se supprime pas');

		$this->settle($eThirdParty, 120.0, document: 'A');

		$measure = $this->read();
		$this->assertEquals([20.08, 0.0], [$measure[self::VAT_DEDUCTIBLE], $measure['waiting']], 'les deux payées');

	}

	private function attachToEntry(\proof\Proof $eProof, string $hash): void {

		$eProofOperation = new \proof\Operation(['proof' => $eProof, 'hash' => $hash]);

		\proof\ProofLib::attach(new \Collection(), new \Collection(), new \Collection([$eProofOperation]));

		$this->assertEquals(1, \proof\Operation::model()->whereProof($eProof)->whereHash($hash)->count(), 'contrôle du décor : le justificatif est rattaché');

	}

	/** 50 € ne disent pas la facture payée : les 55 € suivants, total de la seconde, peuvent finir la première, et la taxe attend. */
	public function testTwiceTheNumberAfterAPartialPayment(): void {

		[$eThirdParty] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]]);

		foreach([[50.0, 0.0, 25.0], [55.0, 0.0, 25.0], [70.0, 25.0, 0.0]] as [$amount, $deducted, $waiting]) {
			$this->settle($eThirdParty, $amount, document: 'A');
			$this->assertVat($deducted, $waiting, $amount.' payés');
		}

	}

	/** Un avoir sans taxe au même numéro. */
	public function testTwiceTheNumberWithAnUntaxedCreditNote(): void {

		[$eThirdParty] = $this->startTwice([[120.0, [20 => 20.0]], [-55.0, [0 => -55.0]]]);

		$this->settle($eThirdParty, 65.0, document: 'A');
		$this->assertVat(20.0, 0.0, 'le net payé');

	}

	/** Un avoir sans taxe au numéro de deux factures : le total de l'une ne dit pas laquelle est payée, la taxe attend le net. */
	public function testTwiceTheNumberAndAnUntaxedCreditNote(): void {

		[$eThirdParty] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]], [-20.0, [0 => -20.0]]]);

		$this->settle($eThirdParty, 120.0, document: 'A');
		$this->assertVat(0.0, 25.0, 'une partie est payée');

		$this->settle($eThirdParty, 35.0, document: 'A');
		$this->assertVat(25.0, 0.0, 'le net payé');

	}

	/** Le même sans justificatif, avec sa taxe : après un rejet, rien ne dit ce que le reste payé permet de déduire. */
	public function testTwiceTheNumberAndACreditNoteRejected(): void {

		[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]], [-24.0, [20 => -4.0]]], self::SERVICE);
		$this->detachAll($proofs);

		foreach([[120.0, 0.0], [31.0, 21.0], [-31.0, 0.0], [31.0, 21.0]] as [$amount, $deducted]) {
			$this->settle($eThirdParty, $amount, document: 'A');
			$this->assertVat($deducted, 21.0 - $deducted, $amount.' payés');
		}

	}

	/**
	 * Deux avoirs au même numéro, remboursés et sans justificatif : leur taux ne se lit pas. La taxe d'une facture de deux taux
	 * attend même tout payé, comme avant ce lot. Ce n'est pas la règle, qui déduit toute la taxe d'une facture payée.
	 */
	public function testTwiceTheNumberOfRefundedCreditNotes(): void {

		[$eThirdParty, $proofs] = $this->startTwice([[-24.0, [20 => -4.0]], [-11.0, [10 => -1.0]]], self::SERVICE);
		$this->detachAll($proofs);

		$this->settle($eThirdParty, -35.0, document: 'A');
		$this->assertVat(0.0, -5.0, 'les avoirs remboursés');

		$this->createEntryOfRates($eThirdParty, 'F-1', [[100.0, 20.0, 20.0], [100.0, 5.5, 5.5]]);
		$this->settle($eThirdParty, 225.5, document: 'F-1');
		$this->assertVat(0.0, 20.5, 'la facture payée');

	}

	/** Un justificatif d'une autre taxe, corrigé après le solde : le dernier règlement supprimé puis enregistré de nouveau déduit toute la taxe. */
	public function testTwiceTheNumberSettledAgain(): void {

		[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]]);

		\proof\Proof::model()->update($proofs[1], ['vatByRate' => [['rate' => 20.0, 'base' => 45.83, 'amount' => 9.17]]]);

		$this->settle($eThirdParty, 120.0, document: 'A');
		$hash = $this->settle($eThirdParty, 55.0, document: 'A');

		\proof\Proof::model()->update($proofs[1], ['vatByRate' => [['rate' => 10.0, 'base' => 50.0, 'amount' => 5.0]]]);
		$this->assertVat(0.0, 25.0, 'contrôle du décor : payées sans déduction');

		$this->assertEquals([], $this->deleteEntry($hash), 'le dernier règlement est supprimé');
		$this->assertVat(0.0, 25.0, 'la taxe attend toujours');

		$this->settle($eThirdParty, 55.0, document: 'A');
		$this->assertVat(25.0, 0.0, 'enregistré de nouveau');

	}

	/** 50 puis 125 payés, le 50 supprimé ou renuméroté : 125 ne paie ni l'une ni l'autre en entier, la taxe attend de nouveau. */
	public function testTwiceTheNumberWithASettlementLess(): void {

		foreach([
			'supprimé' => [
				fn(string $hash) => $this->deleteFromBank($hash),
				fn(string $hash, \thirdParty\ThirdParty $eThirdParty) => $this->settle($eThirdParty, 50.0, document: 'A'),
			],
			'renuméroté' => [
				fn(string $hash) => $this->setDocument($hash, 'Z'),
				fn(string $hash) => $this->setDocument($hash, 'A'),
			],
		] as $label => [$change, $restore]) {

			foreach([[self::GOODS, TRUE], [self::SERVICE, TRUE], [self::SERVICE, FALSE]] as [$account, $hasProofs]) {

				[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]], $account);

				if($hasProofs === FALSE) {
					\proof\Proof::model()->update($proofs[1], ['number' => 'B']);
				}

				$hash = $this->settle($eThirdParty, 50.0, document: 'A', date: '2027-01-08');
				$this->settle($eThirdParty, 125.0, document: 'A');
				$this->assertVat(25.0, 0.0, 'contrôle du décor : tout est payé');

				$this->assertEquals([], $change($hash), $label.' : le geste passe');
				$this->assertEquals(NULL, $this->message, $label.' : aucun message');
				$this->assertVat(0.0, 25.0, $label.' : la taxe attend');

				$restore($hash, $eThirdParty);
				$this->assertVat(25.0, 0.0, $label.', puis 50 payés de nouveau');

				$this->startAgain();

			}

		}

	}

	/**
	 * Les règlements qui restent sont figés : la déduction demeure, et le message donne ce qui dépasse les paiements comptés un
	 * par un, chacun avec son justificatif.
	 */
	public function testTwiceTheNumberLeavesAnExcess(): void {

		foreach([
			'125' => [[[50.0, NULL], [125.0, NULL]], 0, 25.0],
			'120 puis 5' => [[[120.0, NULL], [50.0, NULL], [5.0, NULL]], 1, 5.0],
			'50 de la première, puis 105' => [[[50.0, 0], [20.0, NULL], [105.0, NULL]], 1, 16.67],
			'120 en deux fois, 30 rejetés, puis 50' => [[[60.0, NULL], [60.0, NULL], [30.0, NULL], [-30.0, NULL], [5.0, NULL], [50.0, NULL]], 4, 25.0],
		] as $label => [$settlements, $position, $excess]) {

			foreach([
				'L\'écriture est supprimée.' => fn(string $hash) => $this->deleteFromBank($hash),
				'L\'écriture est modifiée.' => fn(string $hash) => $this->setDocument($hash, 'Z'),
			] as $gesture => $change) {

				[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]], self::SERVICE);
				$hashes = [];

				foreach($settlements as $day => [$amount, $proof]) {
					$hashes[] = $this->settle($eThirdParty, $amount, ($proof === NULL) ? [] : [$proofs[$proof]], 'A', date: sprintf('2027-01-%02d', $day + 6));
				}

				$this->assertVat(25.0, 0.0, 'contrôle du décor : tout est payé');

				\journal\Operation::model()->whereHash('IN', array_diff_key($hashes, [$position => NULL]))->update(['number' => 1]);

				$this->assertEquals([], $change($hashes[$position]), $label.' : le geste passe');
				$this->assertVat(25.0, 0.0, $label.' : la déduction reste');
				$this->assertEquals($this->getExcessMessage($gesture, 'A', $excess), $this->message, $label.' : le message');

				$this->startAgain();

			}

		}

	}

	/** La première payée, puis deux acomptes d'avant sa date : l'un supprimé, ce qui reste payé suffit à sa taxe, qui demeure. */
	public function testTwiceTheNumberPaidEnough(): void {

		[$eThirdParty] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]], self::SERVICE);

		$this->settle($eThirdParty, 120.0, document: 'A', date: '2027-01-12');
		$this->settle($eThirdParty, 30.0, document: 'A', date: '2027-01-06');
		$hash = $this->settle($eThirdParty, 20.0, document: 'A', date: '2027-01-08');
		$this->assertVat(20.0, 5.0, 'contrôle du décor : la première est payée');

		$this->assertEquals([], $this->deleteFromBank($hash), 'l\'acompte est supprimé');
		$this->assertVat(20.0, 5.0, 'la taxe de la première reste déduite');

	}

	/**
	 * Trois factures, dont les deux dernières font ensemble le total de la première : 120 payés sans justificatif paient l'une ou
	 * les autres, et la taxe attend.
	 */
	public function testThreeTimesTheNumber(): void {

		foreach([
			'sans justificatif' => [[120.0, [], 0.0], [120.0, [], 26.26]],
			'celui de la première' => [[120.0, [0], 20.0], [120.0, [], 26.26]],
			'ceux des deux autres' => [[120.0, [1, 2], 6.26], [120.0, [], 26.26]],
			'ceux des deux autres, au second règlement' => [[120.0, [], 0.0], [120.0, [1, 2], 26.26]],
			'un seul des deux autres' => [[120.0, [1], 0.0], [120.0, [], 26.26]],
			'60 sur les deux autres' => [[60.0, [1, 2], 0.0], [180.0, [], 26.26]],
			'chacune à son tour' => [[70.0, [], 3.65], [50.0, [], 6.26], [120.0, [], 26.26]],
		] as $label => $settlements) {

			[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [70.0, ['5.5' => 3.65]], [50.0, ['5.5' => 2.61]]]);

			foreach($settlements as [$amount, $positions, $deducted]) {
				$this->settle($eThirdParty, $amount, array_values(array_intersect_key($proofs, array_flip($positions))), 'A');
				$this->assertVat($deducted, round(26.26 - $deducted, 2), $label.', '.$amount.' payés');
			}

			$this->assertEquals(['5.5' => 6.26, '20' => 20.0], $this->readRates(), $label.' : chaque taux a sa taxe');

			$this->startAgain();

		}

	}

	/** Le justificatif rattaché après coup ne change rien au règlement enregistré ; le solde rend toute la taxe. */
	public function testThreeTimesTheNumberNamedAfterwards(): void {

		foreach([TRUE, FALSE] as $isAgain) {

			[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [70.0, ['5.5' => 3.65]], [50.0, ['5.5' => 2.61]]]);

			$hash = $this->settle($eThirdParty, 120.0, document: 'A');
			$this->attachToEntry($proofs[0], $hash);
			$this->assertVat(0.0, 26.26, 'le justificatif rattaché');

			if($isAgain) {
				$this->assertEquals([], $this->deleteEntry($hash), 'le règlement est supprimé');
				$this->settle($eThirdParty, 120.0, [$proofs[0]], 'A');
				$this->assertVat(20.0, 6.26, 'enregistré de nouveau avec son justificatif');
			}

			$this->settle($eThirdParty, 120.0, document: 'A');
			$this->assertVat(26.26, 0.0, 'tout est payé');

			$this->startAgain();

		}

	}

	/** Que 120 paient la première ou les deux suivantes, la taxe est la même : elle est déduite, à côté d'une facture à un autre taux ou non. */
	public function testTheSameVatWhicheverInvoicesArePaid(): void {

		$invoices = [[120.0, [20 => 20.0]], [72.0, [20 => 12.0]], [48.0, [20 => 8.0]]];

		foreach([
			[$invoices, 40.0, [[120.0, 20.0], [120.0, 40.0]]],
			[[...$invoices, [55.0, [10 => 5.0]]], 45.0, [[120.0, 20.0], [55.0, 25.0], [120.0, 45.0]]],
		] as [$invoicesStart, $total, $settlements]) {

			[$eThirdParty] = $this->startTwice($invoicesStart);

			foreach($settlements as [$amount, $deducted]) {
				$this->settle($eThirdParty, $amount, document: 'A');
				$this->assertVat($deducted, $total - $deducted, $amount.' payés sur '.count($invoicesStart).' factures');
			}

			$this->startAgain();

		}

	}

	/** 55 de la première par un justificatif détaché depuis, et un acompte supprimé : 55 suffisent à la taxe déduite, qui demeure. */
	public function testTwiceTheNumberPartlyPaidEnough(): void {

		[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]], self::SERVICE);

		$this->settle($eThirdParty, 55.0, [$proofs[0]], 'A', date: '2027-01-12');
		$hash = $this->settle($eThirdParty, 20.0, document: 'A', date: '2027-01-08');

		$this->assertTrue(\proof\Cashflow::model()->whereProof($proofs[0])->delete() > 0, 'contrôle du décor : le justificatif était rattaché au règlement');
		$this->assertVat(9.17, 15.83, 'contrôle du décor : 55 sur 120');

		$this->assertEquals([], $this->deleteFromBank($hash), 'l\'acompte est supprimé');
		$this->assertVat(9.17, 15.83, 'la taxe reste déduite');

	}

	/** Le règlement du milieu supprimé : ce que les deux autres paient reste déduit. */
	public function testThreeTimesTheNumberWithoutTheMiddleSettlement(): void {

		[$eThirdParty] = $this->startTwice([[120.0, [20 => 20.0]], [70.0, ['5.5' => 3.65]], [50.0, ['5.5' => 2.61]]], self::SERVICE);

		$hashes = [];

		foreach([70.0, 50.0, 120.0] as $day => $amount) {
			$hashes[] = $this->settle($eThirdParty, $amount, document: 'A', date: '2027-01-0'.($day + 6));
		}

		$this->assertVat(26.26, 0.0, 'contrôle du décor : tout est payé');

		$this->assertEquals([], $this->deleteFromBank($hashes[1]), 'le second est supprimé');
		$this->assertVat(23.65, 2.61, 'la taxe de la troisième attend');

		$this->settle($eThirdParty, 50.0, document: 'A');
		$this->assertVat(26.26, 0.0, 'payée de nouveau');

	}

	/** Après le rejet, 120 restent payés : la première facture, ou les deux autres. Toute la taxe est reprise jusqu'au solde. */
	public function testThreeTimesTheNumberRejected(): void {

		[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [70.0, ['5.5' => 3.65]], [50.0, ['5.5' => 2.61]]], self::SERVICE);

		foreach([[120.0, [$proofs[0]], 20.0], [70.0, [], 23.65], [-70.0, [], 0.0], [120.0, [], 26.26]] as [$amount, $proofsPaid, $deducted]) {
			$this->settle($eThirdParty, $amount, $proofsPaid, 'A');
			$this->assertVat($deducted, round(26.26 - $deducted, 2), $amount.' payés');
		}

	}

	/** Deux prestations au même taux, payées en partie : le rejet reprend sa part, pas davantage. */
	public function testTwiceTheNumberRejectedAtOneRate(): void {

		[$eThirdParty] = $this->startTwice([[120.0, [20 => 20.0]], [60.0, [20 => 10.0]]], self::SERVICE);

		foreach([[40.0, 6.67], [30.0, 11.67], [-30.0, 6.67], [140.0, 30.0]] as [$amount, $deducted]) {
			$this->settle($eThirdParty, $amount, document: 'A');
			$this->assertVat($deducted, round(30.0 - $deducted, 2), $amount.' payés');
		}

	}

	/** 55 de la première par son justificatif, puis 120 : leur total ne fait pas celui d'une facture de plus, même si d'autres achats attendent. */
	public function testThreeTimesTheNumberAfterAPartialPayment(): void {

		[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]], [33.0, [10 => 3.0]]]);

		$this->createWaitingEntry($this->createSupplier(), 'C', self::SUPPLIER, self::GOODS, 500.0, 100.0);

		foreach([[55.0, [$proofs[0]], 9.17], [120.0, [], 9.17], [33.0, [], 28.0]] as [$amount, $proofsPaid, $deducted]) {
			$this->settle($eThirdParty, $amount, $proofsPaid, 'A');
			$this->assertVat($deducted, round(128.0 - $deducted, 2), $amount.' payés');
		}

	}

	/**
	 * 120 payés quand seul le justificatif à 10 % était au numéro, et 17,14 déduits à ce taux, comme le logiciel l'a fait. Le
	 * justificatif revenu, les paiements suivants ne déduisent que ce qui manque, au taux de l'autre.
	 */
	public function testTwiceTheNumberOnceDeductedAtOneRate(): void {

		foreach([[self::GOODS, [[30.0, 17.14], [25.0, 25.0]]], [self::SERVICE, [[55.0, 25.0], [-55.0, 20.0], [55.0, 25.0], [-175.0, 0.0], [175.0, 25.0]]]] as [$account, $settlements]) {

			[$eThirdParty] = $this->startDeductedAtOneRate($account);

			foreach($settlements as $position => [$amount, $deducted]) {

				$this->settle($eThirdParty, $amount, document: 'A');
				$this->assertVat($deducted, round(125.0 - $deducted, 2), $amount.' payés');

				if($deducted === 25.0 and $position < 2) {
					$this->assertEquals(['10' => 17.14, '20' => 7.86], $this->readRates(), 'le reste est déduit à l\'autre taux');
				}

			}

			$this->startAgain();

		}

	}

	/** @return array{\thirdParty\ThirdParty, \proof\Proof[], string} Le fournisseur, les justificatifs et le règlement */
	private function startDeductedAtOneRate(string $account, float $paid = 120.0, float $deducted = 17.14): array {

		[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]], $account);

		$waiting = ($account === self::GOODS) ? \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS : \account\AccountSetting::VAT_BUY_PENDING_CLASS;

		$this->createWaitingEntry($this->createSupplier(), 'C', self::SUPPLIER, $account, 500.0, 100.0, $waiting);

		\proof\Proof::model()->update($proofs[0], ['number' => 'B']);
		$hash = $this->settle($eThirdParty, $paid, document: 'A');
		$this->createLine($hash, self::VAT_DEDUCTIBLE, \journal\Operation::DEBIT, $deducted, 10.0, $eThirdParty, 'A', vatRule: \journal\Operation::VAT_STD_DEDUCTIBLE);
		$this->createLine($hash, $waiting, \journal\Operation::CREDIT, $deducted, 0.0, $eThirdParty, 'A');
		\proof\Proof::model()->update($proofs[0], ['number' => 'A']);
		$this->assertVat($deducted, round(125.0 - $deducted, 2), 'contrôle du décor : '.$paid.' payés');

		return [$eThirdParty, $proofs, $hash];

	}

	/** 17,14 déduits à 10 % sur la facture à 20 %, par un règlement validé : le second règlement supprimé, rien n'est de trop. */
	public function testTwiceTheNumberOnceDeductedAtOneRateHasNoExcess(): void {

		[$eThirdParty, , $hash] = $this->startDeductedAtOneRate(self::SERVICE);

		\journal\Operation::model()->whereHash($hash)->update(['number' => 1]);

		$second = $this->settle($eThirdParty, 55.0, document: 'A');
		$this->assertVat(25.0, 100.0, 'tout est payé');

		$this->assertEquals([], $this->deleteFromBank($second), 'le second est supprimé');
		$this->assertEquals(NULL, $this->message, 'aucun message');
		$this->assertVat(17.14, 107.86, 'ce qui est validé reste');

	}

	/** Une prestation payée et déduite, puis un justificatif change de numéro ou s'en va : le rejet reprend la taxe. */
	public function testTwiceTheNumberRejectedWithoutItsProof(): void {

		$number = fn(\proof\Proof $eProof) => \proof\Proof::model()->update($eProof, ['number' => 'B']);
		$detach = fn(\proof\Proof $eProof) => \proof\Operation::model()->whereProof($eProof)->delete();

		foreach([
			'la première renumérotée' => [$number, [0], 25.0],
			'la seconde renumérotée' => [$number, [1], 25.0],
			'la première détachée' => [$detach, [0], 25.0],
			'la seconde détachée' => [$detach, [1], 25.0],
			'les deux détachées' => [$detach, [0, 1], 25.0],
		] as $label => [$remove, $positions, $deducted]) {

			[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]], self::SERVICE);

			$this->settle($eThirdParty, 120.0, document: 'A');
			$this->assertVat(20.0, 5.0, 'contrôle du décor : la première payée');

			foreach($positions as $position) {
				$remove($proofs[$position]);
			}

			$this->settle($eThirdParty, -120.0, document: 'A');
			$this->assertVat(0.0, 25.0, $label.' : le règlement rejeté');

			$this->settle($eThirdParty, 175.0, document: 'A');
			$this->assertVat($deducted, 25.0 - $deducted, $label.' : tout est payé');

			$this->startAgain();

		}

	}

	/**
	 * Sans aucun justificatif, la taxe attend tant que tout n'est pas payé, puis elle est déduite en entier, sans toucher à
	 * l'attente d'un autre achat.
	 */
	public function testTwiceTheNumberSettledWithoutAnyProof(): void {

		foreach([self::GOODS, self::SERVICE] as $account) {

			// Les deux paiements, puis la taxe des factures dont le premier fait le total
			foreach([[120.0, 55.0, 20.0], [55.0, 120.0, 5.0], [100.0, 75.0, 0.0]] as [$first, $second, $kept]) {

				$label = $account.', '.$first.' puis '.$second;

				[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]], $account);
				$this->createOtherWaiting($account);
				$this->detachAll($proofs);

				$this->settle($eThirdParty, $first, document: 'A');
				$this->assertVat(0.0, 125.0, $label.' : le premier paiement');

				$this->settle($eThirdParty, $second, document: 'A');
				$this->assertVat(25.0, 100.0, $label.' : tout est payé');
				$this->assertEquals(['20' => 25.0], $this->readRates(), $label.' : le taux le plus proche de 25 de taxe pour 150 hors taxe');

				// Un bien reste déduit (CGI, annexe II, art. 207, I)
				$left = ($account === self::GOODS) ? 25.0 : $kept;

				$this->settle($eThirdParty, -$second, document: 'A', date: '2027-01-26');
				$this->assertVat($left, 125.0 - $left, $label.' : le dernier paiement rejeté');

				$last = $this->settle($eThirdParty, $second, document: 'A', date: '2027-01-27');
				$this->assertVat(25.0, 100.0, $label.' : tout est payé de nouveau');

				if($account === self::SERVICE) {
					$this->assertEquals([], $this->deleteFromBank($last), $label.' : le dernier paiement supprimé');
					$this->assertEquals(NULL, $this->message, $label.' : aucun message');
					$this->assertVat($kept, 125.0 - $kept, $label.' : une partie est payée');
				}

				$this->startAgain();

			}

		}

	}

	/** Un justificatif présent au premier paiement, plus aucun au second : tout ce qui attend encore est déduit au solde. */
	public function testTwiceTheNumberSettledOnceItsProofsAreGone(): void {

		foreach([self::GOODS, self::SERVICE] as $account) {

			foreach([
				// Les justificatifs présents au premier paiement, les deux paiements, puis ce que déduit le premier
				[[0, 1], 120.0, 55.0, 20.0],
				[[0, 1], 55.0, 120.0, 5.0],
				[[0], 120.0, 55.0, 0.0],
				[[1], 120.0, 55.0, 0.0],
			] as [$present, $first, $second, $deducted]) {

				foreach([FALSE, TRUE] as $isRejected) {

					$label = $account.', '.count($present).' justificatif(s), '.$first.' puis '.$second.($isRejected ? ', avec un rejet' : '');

					[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]], $account);
					$this->createOtherWaiting($account);
					$this->detachAll(array_diff_key($proofs, array_flip($present)));

					$this->settle($eThirdParty, $first, document: 'A');
					$this->assertVat($deducted, 125.0 - $deducted, $label.' : le premier paiement');

					$this->detachAll($proofs);

					if($isRejected) {

						$left = ($account === self::GOODS) ? $deducted : 0.0;

						$this->settle($eThirdParty, -$first, document: 'A');
						$this->assertVat($left, 125.0 - $left, $label.' : le rejet');

						$this->settle($eThirdParty, $first, document: 'A');
						$this->assertVat($left, 125.0 - $left, $label.' : le premier paiement de nouveau');

					}

					$this->settle($eThirdParty, $second, document: 'A');
					$this->assertVat(25.0, 100.0, $label.' : tout est payé');

					$this->startAgain();

				}

			}

		}

	}

	/** À un centime du solde la taxe attend encore, et le dernier centime la déduit. */
	public function testTwiceTheNumberWithoutAnyProofAtOneCent(): void {

		foreach([self::GOODS, self::SERVICE] as $account) {

			[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]], $account);
			$this->detachAll($proofs);

			$this->settle($eThirdParty, 120.0, document: 'A');
			$this->settle($eThirdParty, 54.99, document: 'A');
			$this->assertVat(0.0, 25.0, $account.' : il manque un centime');

			$this->settle($eThirdParty, 0.01, document: 'A');
			$this->assertVat(25.0, 0.0, $account.' : le dernier centime');

			$this->startAgain();

		}

	}

	/** Presque toute exonérée, une taxe à 0,6 % de la dette est déduite au plus petit taux, jamais à zéro. */
	public function testTwiceTheNumberSettledWithoutAnyProofAtALowRate(): void {

		[$eThirdParty, $proofs] = $this->startTwice([[101.0, [0 => 95.0, 20 => 1.0]], [55.0, [0 => 55.0]]]);
		$this->detachAll($proofs);

		$this->settle($eThirdParty, 101.0, document: 'A');
		$this->assertVat(0.0, 1.0, 'une partie est payée');

		$this->settle($eThirdParty, 55.0, document: 'A');
		$this->assertVat(1.0, 0.0, 'tout est payé');
		$this->assertEquals(['2.1' => 1.0], $this->readRates(), 'le plus petit taux');

	}

	/** Un justificatif parti, un règlement supprimé : la taxe que le reste payé justifie est gardée, sans message. */
	public function testTwiceTheNumberKeepsItsDeductionWithoutAProof(): void {

		foreach([
			// Le justificatif renuméroté, les règlements, celui qui est supprimé, puis ce qui reste déduit
			[1, [120.0, 5.0], 1, 20.0],
			[0, [55.0, 5.0], 1, 5.0],
			// 130 payés ne font le total d'aucune facture, mais suffisent aux 20 de la première
			[1, [120.0, 10.0, 5.0], 2, 20.0],
			// 125 payés justifient 20,45 au plus : les 25 déduits attendent de nouveau
			[1, [50.0, 125.0], 0, 0.0],
		] as [$renumbered, $amounts, $deleted, $deducted]) {

			$label = implode(' puis ', $amounts);

			[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]], self::SERVICE);
			$hashes = array_map(fn(float $amount) => $this->settle($eThirdParty, $amount, document: 'A'), $amounts);

			\proof\Proof::model()->update($proofs[$renumbered], ['number' => 'B']);

			$this->assertEquals([], $this->deleteFromBank($hashes[$deleted]), $label.' : un règlement supprimé');
			$this->assertVat($deducted, 25.0 - $deducted, $label.' : ce qui reste déduit');

			$this->startAgain();

		}

	}

	/**
	 * 17,14 déduits par un règlement validé de 120, puis un justificatif ou les deux s'en vont : le solde n'ajoute que 7,86,
	 * et le dernier règlement supprimé ne laisse rien à reverser.
	 */
	public function testTwiceTheNumberValidatedThenWithoutItsProofs(): void {

		foreach([[0], [0, 1]] as $detached) {

			$label = count($detached).' justificatif(s) en moins';

			[$eThirdParty, $proofs, $hash] = $this->startDeductedAtOneRate(self::SERVICE);

			$this->detachAll(array_intersect_key($proofs, array_flip($detached)));
			\journal\Operation::model()->whereHash($hash)->update(['number' => 1]);

			$second = $this->settle($eThirdParty, 55.0, document: 'A');
			$this->assertVat(25.0, 100.0, $label.' : tout est payé');

			if(count($detached) === 2) {
				$this->assertEquals(['10' => 17.14, '20' => 7.86], $this->readRates(), 'le reste est déduit au taux le plus proche');
			}

			$this->assertEquals([], $this->deleteFromBank($second), $label.' : le dernier règlement supprimé');
			$this->assertEquals(NULL, $this->message, $label.' : aucun message');
			$this->assertVat(17.14, 107.86, $label.' : ce qui est validé reste');

			$this->startAgain();

		}

	}

	/**
	 * 25 déclarés en janvier. Le rejet d'un règlement en février n'en fait reverser que la taxe de sa facture, et le paiement de
	 * mars la déduit de nouveau, une seule fois.
	 */
	public function testTwiceTheNumberDeclaredThenRejected(): void {

		foreach([[], [0], [0, 1]] as $detached) {

			foreach([[55.0, 5.0], [120.0, 20.0]] as [$rejected, $vat]) {

				$label = count($detached).' justificatif(s) en moins, '.$rejected.' rejetés';

				[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]], self::SERVICE);
				$this->detachAll(array_intersect_key($proofs, array_flip($detached)));

				$hashes = [$this->settle($eThirdParty, 120.0, document: 'A'), $this->settle($eThirdParty, 55.0, document: 'A', date: '2027-01-16')];
				$this->assertVat(25.0, 0.0, $label.' : tout est payé');

				\journal\Operation::model()->whereHash('IN', $hashes)->whereAccountLabel('LIKE', self::VAT_DEDUCTIBLE.'%')->update(['vatDeclaration' => $this->createDeclared()]);

				$february = $this->settle($eThirdParty, -$rejected, document: 'A', date: '2027-02-10');
				$march = $this->settle($eThirdParty, $rejected, document: 'A', date: '2027-03-10');

				$this->assertEquals($vat, $this->getAmountOnAccount($february, \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS), $label.' : la taxe à reverser en février');
				$this->assertEquals(0.0, $this->getAmountOnAccount($march, \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS), $label.' : rien à reverser en mars');
				$this->assertEquals($vat, $this->getAmountOnAccount($march, self::VAT_DEDUCTIBLE), $label.' : la taxe déduite en mars');

				$measure = $this->read();
				$this->assertEquals([25.0, 0.0], [$measure[self::VAT_DEDUCTIBLE], $measure['waiting']], $label.' : toute la taxe, une seule fois');

				$this->startAgain();

			}

		}

	}

	private function getAmountOnAccount(string $hash, string $account): float {
		return round(array_sum(\journal\OperationLib::getByHash($hash)->find(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], $account))->getColumn('amount')), 2);
	}

	/**
	 * Le justificatif de la seconde est de son montant et d'une autre taxe : toute la taxe du numéro attend, même les deux payées
	 * (CGI, art. 271, II, 1, a), sauf s'il est seul à ce numéro. Un centime d'arrondi n'est pas une autre taxe.
	 */
	public function testTwiceTheNumberWithAnotherVatOnItsProof(): void {

		foreach([self::GOODS, self::SERVICE] as $account) {

			foreach([
				// Le justificatif de la seconde, son montant et sa taxe, les justificatifs détachés, puis la taxe déduite au solde
				'une autre taxe' => [55.0, [['rate' => 20.0, 'base' => 45.83, 'amount' => 9.17]], [], 0.0],
				'une autre taxe, seul' => [55.0, [['rate' => 20.0, 'base' => 45.83, 'amount' => 9.17]], [0], 25.0],
				'une autre taxe, détaché' => [55.0, [['rate' => 20.0, 'base' => 45.83, 'amount' => 9.17]], [1], 25.0],
				'un centime' => [55.0, [['rate' => 10.0, 'base' => 50.0, 'amount' => 5.01]], [], 25.0],
				'une autre taxe et un autre montant' => [66.0, [['rate' => 20.0, 'base' => 55.0, 'amount' => 11.0]], [], 25.0],
				'aucune taxe lue' => [55.0, [], [], 25.0],
			] as $case => [$amount, $vatByRate, $detached, $deducted]) {

				$label = $account.', '.$case;

				[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]], $account);

				\proof\Proof::model()->update($proofs[1], ['amount' => $amount, 'vatByRate' => $vatByRate]);
				$this->detachAll(array_intersect_key($proofs, array_flip($detached)));

				$this->settle($eThirdParty, 120.0, document: 'A');
				$this->assertVat(0.0, 25.0, $label.' : une partie est payée');

				$this->settle($eThirdParty, 55.0, document: 'A');
				$this->assertVat($deducted, 25.0 - $deducted, $label.' : tout est payé');

				$this->startAgain();

			}

		}

	}

	/**
	 * Déduite sans justificatif au taux le plus proche, qui n'est celui d'aucune des deux factures, la taxe est reprise au rejet
	 * quand les justificatifs sont revenus : il en reste celle de la facture encore payée.
	 */
	public function testTwiceTheNumberRejectedOnceItsProofsAreBack(): void {

		// Les justificatifs revenus
		foreach([[], [0], [1], [0, 1]] as $back) {

			$label = count($back).' justificatif(s) revenu(s)';

			[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [211.0, ['5.5' => 11.0]]], self::SERVICE);
			$this->createOtherWaiting(self::SERVICE);

			foreach($proofs as $eProof) {
				\proof\Proof::model()->update($eProof, ['number' => 'B']);
			}

			$this->settle($eThirdParty, 120.0, document: 'A');
			$this->settle($eThirdParty, 211.0, document: 'A');
			$this->assertVat(31.0, 100.0, $label.' : tout est payé');
			$this->assertEquals(['10' => 31.0], $this->readRates(), $label.' : le taux le plus proche');

			foreach($back as $position) {
				\proof\Proof::model()->update($proofs[$position], ['number' => 'A']);
			}

			$this->settle($eThirdParty, -211.0, document: 'A', date: '2027-01-26');
			$this->assertVat(20.0, 111.0, $label.' : la première reste payée');

			$this->settle($eThirdParty, 211.0, document: 'A', date: '2027-01-27');
			$this->assertVat(31.0, 100.0, $label.' : tout est payé de nouveau');

			$this->startAgain();

		}

	}

	/** Des factures de taxe seule, sans aucun justificatif : le solde déduit tout, au taux le plus haut. */
	public function testTwiceTheNumberOfVatOnlyWithoutAnyProof(): void {

		[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]]);
		$this->detachAll($proofs);

		foreach([[120.0, 20.0], [55.0, 5.0]] as [$debt, $vat]) {
			$this->assertEquals(1, \journal\Operation::model()
				->whereFinancialYear($this->getYear(2026))
				->whereThirdParty($eThirdParty)
				->whereDocument('A')
				->whereType(\journal\Operation::CREDIT)
				->whereAmount($debt)
				->update(['amount' => $vat]), 'contrôle du décor : la dette de '.$debt.' n\'est plus que sa taxe');
		}

		$this->settle($eThirdParty, 20.0, document: 'A');
		$this->assertVat(0.0, 25.0, 'une partie est payée');

		$this->settle($eThirdParty, 5.0, document: 'A');
		$this->assertVat(25.0, 0.0, 'tout est payé');
		$this->assertEquals(['20' => 25.0], $this->readRates(), 'le taux le plus haut');

	}

	/**
	 * Deux factures dont le taux ne se lit pas et qui restent à payer : le taux le plus proche du leur, 20 %, n'est pas donné à
	 * un avoir sans taux du même fournisseur. Aucune taxe n'est reprise et le taux est demandé. En trésorerie, rien n'est à dire.
	 */
	public function testTwiceTheNumberGivesNoRateToACreditNote(): void {

		foreach([\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::CASH] as $accountingType) {

			$isAccrual = ($accountingType === \financialYear\FinancialYear::ACCRUAL);

			[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]], self::SERVICE);
			$this->detachAll($proofs);

			\financialYear\FinancialYear::model()->whereId($this->getYear(2027)['id'])->update(['accountingType' => $accountingType]);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0, \account\AccountSetting::VAT_BUY_PENDING_CLASS);

			$hash = $this->createSettlementEntry($eThirdParty, 'F-1', 120.0);
			SettlementLib::writeFlip($hash);
			$this->assertEquals($isAccrual ? 20.0 : 0.0, $this->getAmountOnAccount($hash, self::VAT_DEDUCTIBLE), $accountingType.' : contrôle du décor, la taxe déduite de la troisième facture');

			$this->assertEquals([], $this->recordCreditNote($eThirdParty, 'AV-1', 0.0), $accountingType.' : l\'avoir s\'enregistre');
			$this->assertEquals($isAccrual ? 'journal\\Operation::creditRateMissing' : 'journal\\Operation::createdSeveral', $this->success, $accountingType.' : le message affiché');

			$creditNote = \journal\Operation::model()->select('hash')->whereDescription('Avoir')->whereDocument('AV-1')->get()['hash'];
			$this->assertEquals([], $this->getReversals($creditNote), $accountingType.' : aucune taxe reprise');
			$this->assertEquals(3, \journal\Operation::model()->whereHash($creditNote)->count(), $accountingType.' : l\'avoir garde ses trois lignes');

			$this->startAgain();

		}

	}

	/**
	 * Une taxe déduite au prorata du seul taux connu et déjà déclarée : un autre règlement enregistré, renuméroté puis supprimé
	 * n'en reprend rien, et le solde complète jusqu'à 25.
	 */
	public function testTwiceTheNumberDeclaredAtOneRateThenOtherSettlements(): void {

		foreach([[120.0, 17.14], [100.0, 14.29]] as [$paid, $deducted]) {

			// Les justificatifs renumérotés après la déclaration
			foreach([[], [0], [0, 1]] as $renumbered) {

				$label = $paid.' payés, '.count($renumbered).' justificatif(s) en moins';

				[$eThirdParty, $proofs, $hash] = $this->startDeductedAtOneRate(self::SERVICE, $paid, $deducted);
				$this->declare($hash);

				foreach($renumbered as $position) {
					\proof\Proof::model()->update($proofs[$position], ['number' => 'B']);
				}

				$other = $this->settle($eThirdParty, 10.0, document: 'A', date: '2027-01-18');
				$this->assertVat($deducted, round(125.0 - $deducted, 2), $label.' : 10 payés de plus');

				$this->assertEquals([], $this->setDocument($other, 'Z'), $label.' : le numéro du second règlement modifié');
				$this->assertVat($deducted, round(125.0 - $deducted, 2), $label.' : le second règlement à un autre numéro');

				$this->assertEquals([], $this->deleteFromBank($other), $label.' : le second règlement supprimé');
				$this->assertEquals(NULL, $this->message, $label.' : aucun message');
				$this->assertVat($deducted, round(125.0 - $deducted, 2), $label.' : le second règlement supprimé');

				// En février : la déclaration de janvier est faite
				$this->settle($eThirdParty, 175.0 - $paid, document: 'A', date: '2027-02-10');

				$measure = $this->read();
				$this->assertEquals([25.0, 100.0], [$measure[self::VAT_DEDUCTIBLE], $measure['waiting']], $label.' : tout est payé');

				$this->startAgain();

			}

		}

	}

	/**
	 * Trois factures dont un justificatif manque : la taxe attend tant que tout n'est pas payé, puis elle est déduite en entier. Un
	 * rejet la reprend toute quand rien ne dit quelles factures restent payées.
	 */
	public function testThreeTimesTheNumberWithoutOneProof(): void {

		foreach([0, 1, 2] as $missing) {

			[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [70.0, ['5.5' => 3.65]], [50.0, ['5.5' => 2.61]]], self::SERVICE);
			$this->detachAll([$proofs[$missing]]);

			$this->settle($eThirdParty, 120.0, document: 'A');
			$this->assertVat(0.0, 26.26, 'sans le justificatif '.$missing.' : une partie est payée');

			$this->settle($eThirdParty, 120.0, document: 'A');
			$this->assertVat(26.26, 0.0, 'sans le justificatif '.$missing.' : tout est payé');

			// 120 restent payés : la première facture, ou les deux autres
			$this->settle($eThirdParty, -120.0, document: 'A');
			$this->assertVat(0.0, 26.26, 'sans le justificatif '.$missing.' : un règlement rejeté');

			$this->startAgain();

		}

	}

	/** Le règlement au taux duquel un rejet a repris la taxe est supprimé : la reprise vaut pour l'autre taux, et le solde déduit tout. */
	public function testTwiceTheNumberDeletedAfterARejection(): void {

		[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]], self::SERVICE);

		$this->settle($eThirdParty, 55.0, document: 'A');
		$hash = $this->settle($eThirdParty, 120.0, document: 'A', date: '2027-01-16');
		$this->assertVat(25.0, 0.0, 'tout est payé');

		$this->detachAll($proofs);

		$this->settle($eThirdParty, -55.0, document: 'A', date: '2027-01-17');
		$this->assertVat(20.0, 5.0, 'les 55 rejetés');

		$this->assertEquals([], $this->deleteFromBank($hash), 'les 120 supprimés');
		$this->assertVat(0.0, 25.0, 'rien n\'est payé');

		$this->settle($eThirdParty, 175.0, document: 'A', date: '2027-01-18');
		$this->assertVat(25.0, 0.0, 'tout est payé de nouveau');

	}

	/**
	 * Des suites tirées au hasard, toujours les mêmes, de paiements, de rejets et de suppressions, les justificatifs partant et
	 * revenant : jamais plus de taxe déduite que le payé n'en justifie au mieux, et toute la taxe à chaque solde.
	 */
	public function testTheSameNumberDrawn(): void {

		$sets = [
			[[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]],
			[[120.0, [20 => 20.0]], [211.0, ['5.5' => 11.0]]],
			[[120.0, [20 => 20.0]], [70.0, ['5.5' => 3.65]], [50.0, ['5.5' => 2.61]]],
			[[120.0, [20 => 20.0]], [60.0, [20 => 10.0]]],
		];

		$randomizer = new \Random\Randomizer(new \Random\Engine\Mt19937(7));
		$settled = 0;

		for($draw = 0; $draw < self::DRAWS; $draw++) {

			$invoices = $sets[$draw % count($sets)];
			$total = array_sum(array_column($invoices, 0));
			$vat = round(array_sum(array_map(fn(array $invoice) => array_sum($invoice[1]), $invoices)), 2);

			[$eThirdParty, $proofs] = $this->startTwice($invoices, self::SERVICE);
			$this->createOtherWaiting(self::SERVICE);

			$payments = [];
			$paid = 0.0;
			$steps = [];

			for($step = 0; $step < 9; $step++) {

				if($randomizer->getInt(0, 1) === 0) {
					$position = $randomizer->getInt(0, count($proofs) - 1);
					$number = ['A', 'B'][$randomizer->getInt(0, 1)];
					\proof\Proof::model()->update($proofs[$position], ['number' => $number]);
					$steps[] = 'justificatif '.$position.' au numéro '.$number;
				}

				$date = '2027-01-'.sprintf('%02d', 6 + $step);
				$left = round($total - $paid, 2);
				$gesture = $randomizer->getInt(0, 9);

				if($payments !== [] and ($gesture < 3 or $left <= 0.0)) {

					$hash = array_keys($payments)[$randomizer->getInt(0, count($payments) - 1)];
					$amount = $payments[$hash];

					if($gesture % 2 === 0) {
						$this->settle($eThirdParty, -$amount, document: 'A', date: $date);
						$steps[] = $amount.' rejetés';
					} else if($this->deleteFromBank($hash) === []) {
						$steps[] = $amount.' supprimés';
					} else {
						// Un rejet en dépend
						continue;
					}

					unset($payments[$hash]);
					$paid = round($paid - $amount, 2);

				} else {

					if($gesture < 5) {
						$amount = $left;
					} else if($gesture < 9) {
						$amount = min($left, $invoices[$randomizer->getInt(0, count($invoices) - 1)][0]);
					} else {
						$amount = round($left * $randomizer->getInt(1, 99) / 100, 2);
					}

					$payments[$this->settle($eThirdParty, $amount, document: 'A', date: $date)] = $amount;
					$paid = round($paid + $amount, 2);
					$steps[] = $amount.' payés';

				}

				$label = 'tirage '.$draw.', '.implode(', ', $steps);
				$deducted = $this->read()[self::VAT_DEDUCTIBLE];

				// Un centime d'arrondi par facture
				$this->assertTrue($deducted <= $this->getMostVat($invoices, $paid) + 0.01 * count($invoices) + 0.001, $label.' : '.$deducted.' déduits');

				if($left > 0.0 and $paid === $total) {
					$this->assertEquals($vat, $deducted, $label.' : tout est payé');
					$settled++;
				}

			}

			$this->startAgain();

		}

		$this->assertTrue($settled >= self::DRAWS, 'contrôle du décor : '.$settled.' soldes atteints');

	}

	/** La plus grande taxe que ce montant payé peut justifier : les factures les plus taxées d'abord. */
	private function getMostVat(array $invoices, float $paid): float {

		usort($invoices, fn(array $a, array $b) => array_sum($b[1]) / $b[0] <=> array_sum($a[1]) / $a[0]);

		$most = 0.0;

		foreach($invoices as [$debt, $vats]) {
			$settled = min($paid, $debt);
			$most += array_sum($vats) * $settled / $debt;
			$paid -= $settled;
		}

		return $most;

	}

	/** Un achat de 600, dont 100 de taxe, d'un autre fournisseur et au même compte d'attente. */
	private function createOtherWaiting(string $account): void {
		$this->createWaitingEntry($this->createSupplier(), 'C', self::SUPPLIER, $account, 500.0, 100.0, ($account === self::GOODS) ? \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS : \account\AccountSetting::VAT_BUY_PENDING_CLASS);
	}

	private function detachAll(array $proofs): void {
		foreach($proofs as $eProof) {
			\proof\Operation::model()->whereProof($eProof)->delete();
		}
	}

	/** Trois factures de 10,03, dont 1,67 de taxe : au taux du seul justificatif resté, le total en donnerait 5,02 et non 5,01. */
	public function testThreeTimesTheNumberWithOneProof(): void {

		[$eThirdParty, $proofs] = $this->startTwice(array_fill(0, 3, [10.03, [20 => 1.67]]));

		foreach([1, 2] as $position) {
			\proof\Proof::model()->update($proofs[$position], ['number' => 'B']);
		}

		foreach([[10.03, 1.67], [20.06, 5.01]] as [$amount, $deducted]) {
			$this->settle($eThirdParty, $amount, document: 'A');
			$this->assertVat($deducted, round(5.01 - $deducted, 2), $amount.' payés');
		}

	}

	/** Un bien et une prestation dont la taxe attend au même compte : le rejet reprend tout, comme pour deux prestations. */
	public function testTwiceTheNumberOfGoodsAndServiceRejected(): void {

		[$eThirdParty] = $this->startTwice([[120.0, [20 => 20.0]], [60.0, [20 => 10.0], self::SERVICE]], isOpened: FALSE);

		$getWaiting = fn(string $class) => \journal\Operation::model()->whereDocument('A')->whereAccountLabel('LIKE', $class.'%');
		$eOperation = $getWaiting(\account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS)->select('accountNumber', 'accountLabel')->get();

		$this->assertEquals(1, $getWaiting(\account\AccountSetting::VAT_BUY_PENDING_CLASS)->update($eOperation->extracts(['accountNumber', 'accountLabel'])), 'contrôle du décor : la taxe de la prestation change de compte');

		$this->openClosed();

		$this->settle($eThirdParty, 180.0, document: 'A');
		$this->assertVat(30.0, 0.0, 'tout est payé');

		$this->settle($eThirdParty, -180.0, document: 'A');
		$this->assertVat(0.0, 30.0, 'le règlement rejeté');

	}

	/** Un justificatif de trop au numéro : la taxe attend. */
	public function testTwiceTheNumberWithAnotherProof(): void {

		[$eThirdParty, $proofs] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]]);

		$eProofOperation = new \proof\Operation([
			'proof' => $this->createProof($eThirdParty, 'A', 30.0, '2026-12-20', [['rate' => 20.0, 'base' => 25.0, 'amount' => 5.0]]),
			'hash' => \proof\Operation::model()->select('hash')->whereProof($proofs[0])->get()['hash'],
		]);
		\proof\Operation::model()->insert($eProofOperation);

		$this->settle($eThirdParty, 120.0, document: 'A');
		$this->assertVat(0.0, 25.0, 'la première payée');

	}

	/** Une seule facture saisie avec deux échéances au 401 : la moitié payée est déduite. */
	public function testInvoiceWithTwoDueDates(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$hash = $this->createWaitingEntry($eThirdParty, 'A', self::SUPPLIER, self::SERVICE, 100.0, 20.0, \account\AccountSetting::VAT_BUY_PENDING_CLASS);

		\journal\Operation::model()->whereHash($hash)->whereAccountLabel('LIKE', self::SUPPLIER.'%')->update(['amount' => 60.0]);
		$this->createLine($hash, self::SUPPLIER, \journal\Operation::CREDIT, 60.0, 0.0, $eThirdParty, 'A');

		$this->settle($eThirdParty, 60.0, document: 'A');
		$this->assertVat(10.0, 10.0, 'une échéance payée');

	}

	/** Un autre fournisseur au même numéro : chacun ne déduit que la taxe de ses factures. */
	public function testTwiceTheNumberBesideAnotherSupplier(): void {

		$this->start();

		[$eThirdParty, $eThirdPartyOther] = [$this->createSupplier(), $this->createSupplier()];

		foreach([
			[$eThirdParty, 120.0, ['rate' => 20, 'base' => 100.0, 'amount' => 20.0]],
			[$eThirdPartyOther, 240.0, ['rate' => 20, 'base' => 200.0, 'amount' => 40.0]],
			[$eThirdParty, 55.0, ['rate' => 10, 'base' => 50.0, 'amount' => 5.0]],
		] as [$eSupplier, $amount, $vat]) {
			$this->accrue($this->createProof($eSupplier, 'A', $amount, '2026-12-20', [$vat]), self::GOODS);
		}

		$this->open();
		$this->assertVat(0.0, 65.0, 'contrôle du décor : rien n\'est payé');

		$this->settle($eThirdParty, 55.0, document: 'A');
		$this->assertVat(5.0, 60.0, 'une des deux');

		$this->settle($eThirdPartyOther, 240.0, document: 'A');
		$this->assertVat(45.0, 20.0, 'celle de l\'autre fournisseur');

		$this->settle($eThirdParty, 120.0, document: 'A');
		$this->assertVat(65.0, 0.0, 'toutes payées');

	}

	/** Payées avant l'ouverture, une seule puis les deux : la taxe est déduite à l'ouverture. */
	public function testTwiceTheNumberPaidBeforeOpening(): void {

		foreach([[[55.0], 5.0, 20.0], [[55.0, 120.0], 25.0, 0.0], [[60.0], 0.0, 25.0]] as [$amounts, $deducted, $waiting]) {

			[$eThirdParty] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]], isOpened: FALSE);

			// Ce que le fournisseur doit déjà au titre de 2027 : la banque refuse un paiement supérieur à son solde
			$this->createUntaxedDebt($eThirdParty, 200.0);

			foreach($amounts as $amount) {
				$this->settle($eThirdParty, $amount, document: 'A');
			}

			$this->openClosed();
			$this->assertVat($deducted, $waiting, implode(' et ', $amounts).' payés avant l\'ouverture');

			$this->startAgain();

		}

	}

	/**
	 * À l'engagement dès 2026, chaque facture a sa propre écriture. Le montant dépasse la seconde : la première est payée.
	 * Le règlement suivant, sans lettre, ne dit plus laquelle a déjà été payée : sa taxe attend.
	 */
	public function testTwiceTheNumberBetweenAccrualYears(): void {

		$this->start();
		\financialYear\FinancialYear::model()->whereId($this->getYear(2026)['id'])->update(['accountingType' => \financialYear\FinancialYear::ACCRUAL]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$eThirdParty = $this->createSupplier();

		foreach([[100.0, 20.0], [50.0, 10.0]] as [$amount, $vat]) {
			$this->moveToPreviousYear($this->createWaitingEntry($eThirdParty, 'A', self::SUPPLIER, self::SERVICE, $amount, $vat, \account\AccountSetting::VAT_BUY_PENDING_CLASS));
		}

		$this->open();
		$this->assertVat(0.0, 30.0, 'contrôle du décor : rien n\'est payé');

		$this->settle($eThirdParty, 120.0, document: 'A');
		$this->assertVat(20.0, 10.0, 'la première payée');

		$this->settle($eThirdParty, 60.0, document: 'A');
		$this->assertVat(20.0, 10.0, 'les deux payées');

	}

	/** Au livre des recettes, en trésorerie ou sans TVA, un règlement ne déduit rien. */
	public function testTwiceTheNumberOutsideAccrual(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			[$eThirdParty] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0]]]);

			$this->setStructureHasVat($hasVat);
			\financialYear\FinancialYear::model()->whereId($this->getYear(2027)['id'])->update(['accountingType' => \financialYear\FinancialYear::CASH, 'accountingMode' => $accountingMode]);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$hash = $this->createSettlementEntry($eThirdParty, 'A', 175.0);
			SettlementLib::writeFlip($hash);

			$this->assertEquals(2, \journal\Operation::model()->whereHash($hash)->count(), $accountingMode.($hasVat ? ', redevable' : ', non redevable').' : le règlement garde ses deux lignes');

			$this->startAgain();

		});

	}

	/** Non redevable à la clôture comme au règlement. */
	public function testTwiceTheNumberNotSubjectToVat(): void {

		$this->start(hasVat: FALSE);

		$eThirdParty = $this->createSupplier();

		foreach([120.0, 55.0] as $amount) {
			$this->accrue($this->createProof($eThirdParty, 'A', $amount, '2026-12-20', []), self::GOODS);
		}

		$this->open();

		$hash = $this->settle($eThirdParty, 175.0, document: 'A');

		$this->assertVat(0.0, 0.0, 'aucune TVA');
		$this->assertEquals(2, \journal\Operation::model()->whereHash($hash)->count(), 'le règlement garde ses deux lignes');

	}

	/** Un bien à 20 % et une prestation à 10 %, dont la taxe n'attend pas au même compte : la prestation, puis le bien. */
	public function testTwiceTheNumberOfGoodsAndService(): void {

		[$eThirdParty] = $this->startTwice([[120.0, [20 => 20.0]], [55.0, [10 => 5.0], self::SERVICE]]);

		$this->settle($eThirdParty, 55.0, document: 'A');
		$this->assertVat(5.0, 20.0, 'la prestation payée');

		$this->settle($eThirdParty, 120.0, document: 'A');
		$this->assertVat(25.0, 0.0, 'les deux payées');

	}

	/** Les mêmes au même taux : ce qu'un règlement a déduit ne se répartit pas entre les deux comptes, la taxe attend. */
	public function testTwiceTheNumberOfGoodsAndServiceAtOneRate(): void {

		[$eThirdParty] = $this->startTwice([[120.0, [20 => 20.0]], [60.0, [20 => 10.0], self::SERVICE]]);

		$this->settle($eThirdParty, 120.0, document: 'A');
		$this->settle($eThirdParty, 60.0, document: 'A');
		$this->assertVat(0.0, 30.0, 'les deux payées');

	}

	/**
	 * Les factures d'un fournisseur au numéro « A », constatées par la clôture de 2026.
	 *
	 * @param array $invoices Le montant, la taxe par taux, et le compte s'il est propre à la facture
	 * @return array{\thirdParty\ThirdParty, \proof\Proof[]}
	 */
	private function startTwice(array $invoices, string $account = self::GOODS, bool $isOpened = TRUE): array {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$proofs = [];

		foreach($invoices as $invoice) {

			[$amount, $vats] = $invoice;

			$vatByRate = [];

			foreach($vats as $rate => $vat) {

				// Sans taxe, la base au lieu de la taxe
				if($rate === 0) {
					$vatByRate[] = ['rate' => 0.0, 'base' => $vat, 'amount' => 0.0];
					continue;
				}

				$vatByRate[] = ['rate' => (float)$rate, 'base' => round($vat * 100 / (float)$rate, 2), 'amount' => $vat];
			}

			$proofs[] = $eProof = $this->createProof($eThirdParty, 'A', $amount, '2026-12-20', $vatByRate);
			$this->accrue($eProof, $invoice[2] ?? $account);

		}

		if($isOpened === FALSE) {
			$this->close();
			return [$eThirdParty, $proofs];
		}

		$this->open();
		$this->assertVat(0.0, round(array_sum(array_map(fn(array $invoice) => array_sum(array_diff_key($invoice[1], [0 => NULL])), $invoices)), 2), 'contrôle du décor : rien n\'est payé');

		return [$eThirdParty, $proofs];

	}

	/**
	 * Un seul numéro pour les factures de deux fournisseurs dans l'écriture de clôture : 20 de taxe pour le premier, 5 à 10 %
	 * pour le second.
	 *
	 * @return array{\thirdParty\ThirdParty[], \proof\Proof[]}
	 */
	private function startShared(?array $vatByRate = NULL, float $amount = 120.0, bool $isOpened = TRUE, ?int $positionOnPayment = NULL, string $account = self::GOODS): array {

		$this->start();

		$suppliers = [$this->createSupplier(), $this->createSupplier()];

		if($positionOnPayment !== NULL) {
			\thirdParty\ThirdParty::model()->update($suppliers[$positionOnPayment], ['hasSupplierVatOnPayment' => TRUE]);
		}

		$proofs = [
			$this->createProof($suppliers[0], 'A', $amount, '2026-12-20', $vatByRate),
			$this->createProof($suppliers[1], 'A', 55.0, '2026-12-20', [['rate' => 10, 'base' => 50.0, 'amount' => 5.0]]),
		];

		foreach($proofs as $eProof) {
			$this->accrue($eProof, $account);
		}

		$this->assertEquals(1, count(array_unique(\journal\Operation::model()->select('hash')->whereFinancialYear($this->getYear(2026))->whereDocument('A')->getColumn('hash'))), 'contrôle du décor : une seule écriture de clôture');

		$isOpened ? $this->open() : $this->close();

		return [$suppliers, $proofs];

	}

	/** Les lignes de ce fournisseur dans l'extourne de l'écriture de clôture. */
	private function deleteReversal(\thirdParty\ThirdParty $eThirdParty): int {
		return \journal\Operation::model()
			->whereFinancialYear($this->getYear(2027))
			->whereIsOpening(FALSE)
			->whereDate('2027-01-01')
			->whereThirdParty($eThirdParty)
			->delete();
	}

	/** Une dette sans taxe : sans elle, la banque refuse un paiement supérieur au solde du fournisseur. */
	private function createUntaxedDebt(\thirdParty\ThirdParty $eThirdParty, float $amount = 24.0): void {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
		$this->createLine($hash, self::SERVICE, \journal\Operation::DEBIT, $amount, 0.0, $eThirdParty, 'SANS-TVA');
		$this->createLine($hash, self::SUPPLIER, \journal\Operation::CREDIT, $amount, 0.0, $eThirdParty, 'SANS-TVA');

	}

	/** Les factures au numéro de celle qui n'a pas de fournisseur : le rang du fournisseur, le montant, le taux, le hors taxe et la taxe */
	private const SHARED_ONE = [[0, 120.0, 20, 100.0, 20.0]];
	private const SHARED_TWO = [[0, 120.0, 20, 100.0, 20.0], [1, 55.0, 10, 50.0, 5.0]];

	/**
	 * Une facture de 240 € sans fournisseur au numéro de celles d'un ou de deux fournisseurs, constatées d'un coup à la clôture,
	 * et sous un autre numéro deux factures de 1 200 €, dont l'attente couvrirait une taxe déduite à tort.
	 *
	 * @param int $position Le rang de la facture sans fournisseur parmi celles de ce numéro
	 * @param list<array{int, float, int, float, float}> $invoices Les autres, dans leur ordre
	 * @param string $supplier La classe de la dette des fournisseurs connus : la clôture les constate au 401
	 * @param bool $isReversed L'ouverture contre-passe-t-elle l'écriture de clôture ?
	 * @param bool $isReversedWhole L'exercice a-t-il été ouvert quand elle contre-passait toutes les lignes du numéro ?
	 * @param array{null, float, int, float, float} $without La pièce sans fournisseur, en négatif pour un avoir
	 * @return array{\thirdParty\ThirdParty[], \proof\Proof} Les fournisseurs, puis le justificatif qui n'en a pas
	 */
	private function startWithoutSupplier(int $position, array $invoices, string $supplier = self::SUPPLIER, bool $isReversed = TRUE, bool $isOpened = TRUE, bool $isReversedWhole = TRUE, array $without = [NULL, 240.0, 20, 200.0, 40.0]): array {

		$this->start();

		$suppliers = [$this->createSupplier(), $this->createSupplier()];
		$shared = $invoices;
		array_splice($shared, $position, 0, [$without]);

		$eProofWithout = new \proof\Proof();

		foreach($shared as $rank => [$index, $amount, $rate, $base, $vat]) {

			$eProof = $this->createProof($suppliers[$index ?? 0], 'A', $amount, '2026-12-1'.$rank, [['rate' => $rate, 'base' => $base, 'amount' => $vat]]);

			if($index === NULL) {
				\proof\Proof::model()->update($eProof, ['thirdParty' => NULL, 'thirdPartyName' => 'Sans fiche '.uniqid()]);
				$eProofWithout = $eProof;
			}

		}

		foreach($suppliers as $index => $eThirdParty) {
			$this->createProof($eThirdParty, 'B-'.$index, 1200.0, '2026-12-20', [['rate' => 20, 'base' => 1000.0, 'amount' => 200.0]]);
		}

		$this->accrueAll(self::GOODS);

		if($supplier !== self::SUPPLIER) {
			\journal\Operation::model()
				->whereFinancialYear($this->getYear(2026))
				->whereAccountLabel('LIKE', self::SUPPLIER.'%')
				->update(['accountNumber' => $supplier, 'accountLabel' => \account\AccountLabelLib::pad($supplier)]);
		}

		$classes = \journal\Operation::model()->select('accountLabel')->whereFinancialYear($this->getYear(2026))->whereDocument('A')->whereAccountLabel('LIKE', \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_CLASS.'%')->sort('id')->getColumn('accountLabel');
		$expected = array_fill(0, count($shared), $supplier);
		$expected[$position] = \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_TO_PAY_CLASS;
		$this->assertEquals($expected, array_map(fn(string $accountLabel) => substr($accountLabel, 0, 3), $classes), 'contrôle du décor : les dettes de ce numéro, dans leur ordre');

		$this->close();

		if($isOpened) {

			if($isReversed and $isReversedWhole) {
				$this->openClosedReversingWholeNumber('A');
				$this->assertVat(0.0, 400.0, 'contrôle du décor : toutes les lignes de ce numéro sont extournées');
			} else {
				$this->openClosed($isReversed);
				$this->assertVat(0.0, 400.0 + ($isReversed ? 0.0 : $without[4]) + array_sum(array_column($invoices, 4)), 'contrôle du décor : '.($isReversed ? 'seule la facture sans fournisseur est' : 'aucune ligne n\'est').' extournée');
			}

		}

		return [$suppliers, $eProofWithout];

	}

	/** @return list<array{float, float}> Le taux et le montant de chaque ligne de TVA déductible de ses règlements */
	private function getRatesFlipped(\thirdParty\ThirdParty $eThirdParty): array {

		$eFinancialYear = $this->getYear(2027);

		$hashes = \journal\Operation::model()
			->select('hash')
			->whereFinancialYear($eFinancialYear)
			->whereIsOpening(FALSE)
			->whereThirdParty($eThirdParty)
			->getColumn('hash');

		return \journal\Operation::model()
			->select(['vatRate', 'amount'])
			->whereFinancialYear($eFinancialYear)
			->whereAccountLabel('LIKE', self::VAT_DEDUCTIBLE.'%')
			->whereHash('IN', $hashes)
			->getCollection()
			->makeArray(fn(\journal\Operation $eOperation) => [(float)$eOperation['vatRate'], $eOperation['amount']]);

	}

	/** Un paiement écrit en charge avec sa taxe, au numéro « A », son justificatif rattaché. */
	private function charge(\thirdParty\ThirdParty $eThirdParty, \proof\Proof $eProof, float $base, float $rate, float $vat): string {

		$eCashflow = $this->createDebit($eThirdParty, $base + $vat, [$eProof]);

		$input = $this->getSettlementInput($eCashflow, $base, $eThirdParty, 'A', self::GOODS);
		$input['vatRate'] = [(string)$rate];
		$input['vatValue'] = [(string)$vat];
		$input['vatRule'] = [\journal\Operation::VAT_STD];

		$this->assertEquals([], $this->run('doAllocate', $input, 'bank/cashflow'), 'contrôle du décor : le paiement s\'écrit en charge');

		return $this->getHash($eCashflow);

	}

	/** Le paiement en charge que la structure modifie : une seule ligne, au compte du fournisseur. */
	private function passToSupplier(string $hash, \thirdParty\ThirdParty $eThirdParty, float $amount): void {

		$input = $this->getInputFromForm($this->getForm($hash));
		$index = array_find_key($input['accountLabel'], fn(string $accountLabel) => \account\AccountLabelLib::isFromClass($accountLabel, self::GOODS));

		foreach([
			'accountNumber' => self::SUPPLIER, 'accountLabel' => $eThirdParty->getSupplierAccountLabel(),
			'amount' => (string)$amount, 'vatRate' => '0', 'vatValue' => '0', 'vatRule' => \journal\Operation::VAT_HC,
		] as $property => $value) {
			$input[$property][$index] = $value;
		}

		$this->assertEquals([], $this->run('doUpdate', $input, 'journal/operation'), 'le paiement passe au compte du fournisseur');

	}

	/** La facture « 1 » de deux fournisseurs, payées par un virement de 60 € chacune, puis le reste de la première. */
	public function testSameDocumentOfTwoSuppliers(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eThirdPartyOther = $this->createSupplier();

		foreach([$eThirdParty, $eThirdPartyOther] as $eSupplier) {
			$this->createWaitingEntry($eSupplier, '1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		}

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		foreach([$eThirdParty, $eThirdPartyOther] as $eSupplier) {
			$this->createLine($hash, self::SUPPLIER, \journal\Operation::DEBIT, 60.0, 0.0, $eSupplier, '1');
		}

		$this->createLine($hash, '512', \journal\Operation::CREDIT, 120.0, 0.0, new \thirdParty\ThirdParty(), 'VIR');
		SettlementLib::writeFlip($hash);
		$this->assertVat(20.0, 20.0, 'la moitié de chacune');

		$this->settle($eThirdParty, 60.0, document: '1');
		$this->assertVat(30.0, 10.0, 'le reste de la première');

	}

	/** Le numéro « 1 » repris par le même fournisseur : la première facture est lettrée, le règlement paie la seconde. */
	public function testDocumentUsedAgainAfterLettering(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();

		$this->record($this->createProof($eThirdParty, '1', 120.0, '2027-01-10'), [[self::SERVICE, 100.0, 20.0, 20.0]]);
		$this->createDebit($eThirdParty, 120.0, []);
		$this->import();
		$this->assertVat(20.0, 0.0, 'contrôle du décor : la première est payée et lettrée');

		$this->createWaitingEntry($eThirdParty, '1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);

		$this->settle($eThirdParty, 60.0, document: '1');
		$this->assertVat(30.0, 10.0, 'la moitié de la seconde');

		$this->settle($eThirdParty, 60.0, document: '1');
		$this->assertVat(40.0, 0.0, 'la seconde est payée');

	}

	/** Sans lettrage, rien ne dit laquelle des deux pièces est payée. */
	public function testDocumentUsedAgainWithoutLettering(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();

		$this->createWaitingEntry($eThirdParty, '1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdParty, 120.0, document: '1');
		$this->createWaitingEntry($eThirdParty, '1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->settle($eThirdParty, 120.0, document: '1');

		$this->assertVat(20.0, 20.0, 'la seconde attend');

	}

	// ------ L'avoir en attente sous un autre taux

	/** 225,50 € à deux taux, l'avoir de 120 € à 20 % : 105,50 € payés sont la part à 5,5 %, que le règlement ne dit pas. */
	public function testCreditNoteAtTheHighRate(): void {

		[$eThirdParty] = $this->startCreditNoteOfOneRate(120.0, 20.0, 20.0);

		$this->settle($eThirdParty, 105.5, document: 'F-2027-01');
		$this->assertVat(0.0, 5.5, 'rien ne bascule');

	}

	public function testCreditNoteAtTheLowRate(): void {

		[$eThirdParty] = $this->startCreditNoteOfOneRate(105.5, 5.5, 5.5);

		$this->settle($eThirdParty, 120.0, document: 'F-2027-01');
		$this->assertVat(0.0, 20.0, 'rien ne bascule');

	}

	/** L'avoir réglé avec la facture ne bloque pas : sa taxe est dans le règlement. 52,75 € sont la moitié du solde. */
	public function testCreditNoteAtAnotherRateSettledTogether(): void {

		[$eThirdParty, $eProof, $eProofCredit] = $this->startCreditNoteOfOneRate(120.0, 20.0, 20.0);

		$this->settle($eThirdParty, 52.75, [$eProof, $eProofCredit]);
		$this->assertVat(2.75, 2.75, 'la moitié de la taxe à 5,5 %');

	}

	private function startCreditNoteOfOneRate(float $amount, float $rate, float $vat): array {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, 'F-2027-01', 225.5, '2027-01-10', [['rate' => 20, 'base' => 100.0, 'amount' => 20.0], ['rate' => 5.5, 'base' => 100.0, 'amount' => 5.5]]);
		$eProofCredit = $this->createProof($eThirdParty, 'AV-2027-01', -$amount, '2027-01-12', [['rate' => $rate, 'base' => -100.0, 'amount' => -$vat]]);

		$this->record($eProof, [[self::SERVICE, 100.0, 20.0, 20.0], [self::SERVICE, 100.0, 5.5, 5.5]]);
		$this->record($eProofCredit, [[self::SERVICE, 100.0, $rate, $vat]]);

		return [$eThirdParty, $eProof, $eProofCredit];

	}

	// ------ Les tenues sans dette au fournisseur

	/** Au livre des recettes comme en trésorerie, la TVA d'un achat ne passe pas par une attente que le règlement lève. */
	public function testNothingOutsideAccrual(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			$this->start($hasVat);
			\financialYear\FinancialYear::model()->whereId($this->getYear(2027)['id'])->update(['accountingType' => \financialYear\FinancialYear::CASH, 'accountingMode' => $accountingMode]);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$eThirdParty = $this->createSupplier();
			$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);

			$hash = $this->createSettlementEntry($eThirdParty, 'F-1', 120.0);
			SettlementLib::writeFlip($hash);

			$this->assertEquals(2, \journal\Operation::model()->whereHash($hash)->count(), $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').' : le règlement garde ses deux lignes');

			\journal\Operation::model()->all()->delete();

		});

	}

	// ------ La facture retrouve sa bascule, qui interdit de la modifier (`PendingLib::getFlipped()`)

	public function testFlippedFoundByDocument(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$hashInvoice = $this->record($this->createProof($eThirdParty, 'F-2027-01', 120.0, '2027-01-10'), [[self::SERVICE, 100.0, 20.0, 20.0]]);

		$this->settle($eThirdParty, 120.0, document: 'F-2027-01');
		$this->assertEquals(20.0, PendingLib::getFlipped($hashInvoice), 'par le numéro et le fournisseur');

	}

	public function testFlippedFoundByLettering(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$hashInvoice = $this->record($this->createProof($eThirdParty, NULL, 120.0, '2027-01-10'), [[self::SERVICE, 100.0, 20.0, 20.0]]);

		$this->createDebit($eThirdParty, 120.0, []);
		$this->import();
		$this->assertEquals(20.0, PendingLib::getFlipped($hashInvoice), 'par la lettre que pose l\'import');

	}

	public function testFlippedFoundByProof(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, 'F-2027-01', 120.0, '2027-01-10');
		$hashInvoice = $this->record($eProof, [[self::SERVICE, 100.0, 20.0, 20.0]]);

		$this->settle($eThirdParty, 120.0, [$eProof]);
		$this->assertEquals(20.0, PendingLib::getFlipped($hashInvoice), 'par le justificatif du règlement');

	}

	public function testFlippedFoundByProofWithoutDocument(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, NULL, 120.0, '2027-01-10');
		$hashInvoice = $this->record($eProof, [[self::SERVICE, 100.0, 20.0, 20.0]]);

		$this->settle($eThirdParty, 120.0, [$eProof]);
		$this->assertEquals([20.0, 0.0], [PendingLib::getFlipped($hashInvoice), PendingLib::getFlipped($hashInvoice, byLettering: TRUE)], 'par le justificatif du règlement, sans numéro ni lettre');

	}

	public function testFlippedFoundWithCreditNote(): void {

		[$eThirdParty, $eProof, $eProofCredit] = $this->startCreditNote();

		$this->settle($eThirdParty, 96.0, [$eProof, $eProofCredit]);
		$this->assertEquals([16.0, 4.0], array_map(fn(\proof\Proof $e) => PendingLib::getFlipped(\proof\Operation::model()->select('hash')->whereProof($e)->getCollection()->first()['hash']), [$eProof, $eProofCredit]), 'chacune sa part d\'un règlement qui paie deux pièces');

	}

	public function testFlippedFoundAfterOpening(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, 'F-2026-12', 120.0, '2026-12-20');

		$this->settle($eThirdParty, 120.0, [$eProof]);
		$this->accrue($eProof, self::SERVICE);
		$this->open();

		$hashInvoice = \journal\Operation::model()->select('hash')->whereDocument('F-2026-12')->whereFinancialYear($this->getYear(2026))->getCollection()->first()['hash'];
		$this->assertEquals(20.0, PendingLib::getFlipped($hashInvoice), 'réglée avant l\'ouverture, d\'un exercice à l\'autre');

	}

	/** Payée, rejetée, repayée : ses deux bascules ne débordent pas sur la facture due que réunit la même lettre partielle. */
	public function testFlippedTwiceKeepsTheOtherInvoice(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$hashPaid = $this->createWaitingEntry($eThirdParty, 'FA-3', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$hashDue = $this->createWaitingEntry($eThirdParty, 'FA-4', self::SUPPLIER, self::SERVICE, 100.0, 20.0);

		$settlements = [
			$this->settle($eThirdParty, 120.0, document: 'FA-3'),
			$this->settle($eThirdParty, -120.0, document: 'FA-3', date: '2027-02-10'),
			$this->settle($eThirdParty, 120.0, document: 'FA-3', date: '2027-02-20'),
		];
		$this->letter([$hashPaid, $hashDue, ...$settlements], 'zz');

		$this->assertEquals([20.0, 0.0], [PendingLib::getFlipped($hashPaid), PendingLib::getFlipped($hashDue)], 'la facture due reste libre');

	}

	/** L'avoir payé avec deux factures réduit la bascule, écrite sous le numéro de la première : la seconde a basculé aussi. */
	public function testFlippedWithCreditNoteKeepsTheSecondInvoice(): void {
		$this->checkFlippedWithCreditNote('AV-1');
	}

	public function testFlippedWithCreditNoteOfTheSameDocument(): void {
		$this->checkFlippedWithCreditNote('FA-1');
	}

	private function checkFlippedWithCreditNote(string $documentCredit): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$hashFirst = $this->createWaitingEntry($eThirdParty, 'FA-1', self::SUPPLIER, self::SERVICE, 200.0, 40.0);
		$hashSecond = $this->createWaitingEntry($eThirdParty, 'FA-2', self::SUPPLIER, self::SERVICE, 50.0, 10.0);

		$hashCredit = $this->createWaitingEntry($eThirdParty, $documentCredit, self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$this->reverse($hashCredit);

		$hashSettlement = $this->createSettlementEntry($eThirdParty, 'FA-1', 180.0);
		$this->createSettlementFlip($hashSettlement, $eThirdParty, 'FA-1', 30.0);

		$hashes = [$hashFirst, $hashSecond, $hashCredit, $hashSettlement];

		$this->letter($hashes, 'ZZ');
		$this->assertEquals(10.0, PendingLib::getFlipped($hashSecond), $documentCredit.' : payée avec la première, la seconde est retenue');

		if($documentCredit === 'AV-1') {
			$this->letter($hashes, 'zz');
			$this->assertEquals(0.0, PendingLib::getFlipped($hashSecond), 'sous une lettre partielle, l\'avoir n\'est pas pris pour déduit');
		}

	}

	/** La facture d'un exercice antérieur, réglée cette année, sous la lettre partielle d'une facture due. */
	public function testFlippedFromOpeningKeepsTheOtherInvoice(): void {
		$this->checkFlippedFromOpening(TRUE);
	}

	/** La même, reprise d'un autre logiciel : seul l'à-nouveau en porte le numéro. */
	public function testFlippedFromOpeningOnlyKeepsTheOtherInvoice(): void {
		$this->checkFlippedFromOpening(FALSE);
	}

	private function checkFlippedFromOpening(bool $hasInvoice): void {

		$this->start();

		$eThirdParty = $this->createSupplier();

		if($hasInvoice) {
			$hashPrevious = $this->createWaitingEntry($eThirdParty, 'FA-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
			$this->moveToPreviousYear($hashPrevious);
		}

		$hashOpening = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
		$this->createLine($hashOpening, self::SUPPLIER, \journal\Operation::CREDIT, 120.0, 0.0, $eThirdParty, 'FA-1');
		\journal\Operation::model()->whereHash($hashOpening)->update(['isOpening' => TRUE]);

		$hashDue = $this->createWaitingEntry($eThirdParty, 'FA-2', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$hashSettlement = $this->createSettlementEntry($eThirdParty, 'FA-1', 120.0);
		$this->createSettlementFlip($hashSettlement, $eThirdParty, 'FA-1', 20.0);

		$this->letter([$hashOpening, $hashDue, $hashSettlement], 'zz');
		$this->assertEquals(0.0, PendingLib::getFlipped($hashDue), ($hasInvoice ? 'facture au journal' : 'à-nouveau seul').' : la facture due reste libre');

		if($hasInvoice) {
			$this->assertEquals(20.0, PendingLib::getFlipped($hashPrevious), 'la facture de l\'exercice antérieur est retenue');
		}

	}

	/** Le même numéro repris l'année suivante : la TVA de cette facture-là ne couvre pas la bascule de l'année d'avant. */
	public function testFlippedIgnoresTheNextYearInvoice(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$hashFirst = $this->createWaitingEntry($eThirdParty, 'FA-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$hashSecond = $this->createWaitingEntry($eThirdParty, 'FA-2', self::SUPPLIER, self::SERVICE, 50.0, 10.0);
		$hashSettlement = $this->createSettlementEntry($eThirdParty, 'FA-1', 180.0);
		$this->createSettlementFlip($hashSettlement, $eThirdParty, 'FA-1', 30.0);

		array_map($this->moveToPreviousYear(...), [$hashFirst, $hashSecond, $hashSettlement]);
		$this->letter([$hashFirst, $hashSecond, $hashSettlement], 'ZZ');

		$this->createWaitingEntry($eThirdParty, 'FA-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);

		$this->assertEquals(10.0, PendingLib::getFlipped($hashSecond), 'la seconde garde sa part');

	}

	/** Une bascule sans numéro ne désigne aucune facture : elle retient toutes celles de sa lettre. */
	public function testFlippedWithoutDocumentKeepsTheWholeLetter(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$hashPaid = $this->createWaitingEntry($eThirdParty, 'FA-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$hashDue = $this->createWaitingEntry($eThirdParty, 'FA-2', self::SUPPLIER, self::SERVICE, 100.0, 20.0);
		$hashSettlement = $this->createSettlementEntry($eThirdParty, 'FA-1', 120.0);
		$this->createSettlementFlip($hashSettlement, $eThirdParty, 'FA-1', 20.0);

		\journal\Operation::model()->whereHash($hashSettlement)->update(['document' => NULL]);
		$this->letter([$hashPaid, $hashDue, $hashSettlement], 'zz');

		$this->assertEquals([20.0, 20.0], [PendingLib::getFlipped($hashPaid), PendingLib::getFlipped($hashDue)], 'les deux sont retenues');

	}

	/** L'exercice passé en trésorerie déclare aussi la bascule saisie à la main : la facture de l'exercice à l'engagement est retenue. */
	public function testFlippedByHandInACashYear(): void {

		[$eThirdParty, $hashInvoice] = $this->startCashYear();

		$hashSettlement = $this->createSettlementEntry($eThirdParty, 'FA-1', 120.0);
		$this->createSettlementFlip($hashSettlement, $eThirdParty, 'FA-1', 20.0, \account\AccountSetting::VAT_BUY_PENDING_CLASS);

		$this->assertEquals(20.0, PendingLib::getFlipped($hashInvoice), 'réglée en trésorerie, la facture est retenue');

	}

	/** Réglée à l'engagement puis rejetée en trésorerie : la bascule contraire, saisie à la main, rouvre la facture. */
	public function testRejectionByHandInACashYear(): void {

		[$eThirdParty, $hashInvoice] = $this->startCashYear();

		$hashSettlement = $this->createSettlementEntry($eThirdParty, 'FA-1', 120.0);
		$this->createSettlementFlip($hashSettlement, $eThirdParty, 'FA-1', 20.0, \account\AccountSetting::VAT_BUY_PENDING_CLASS);
		$this->moveToPreviousYear($hashSettlement);

		$this->assertEquals(20.0, PendingLib::getFlipped($hashInvoice), 'contrôle du décor : réglée, la facture est retenue');

		$hashRejection = $this->createSettlementEntry($eThirdParty, 'FA-1', 120.0);
		$this->createSettlementFlip($hashRejection, $eThirdParty, 'FA-1', 20.0, \account\AccountSetting::VAT_BUY_PENDING_CLASS);
		$this->reverse($hashRejection);

		$this->assertEquals(0.0, PendingLib::getFlipped($hashInvoice), 'rejetée, la facture se rouvre');

	}

	/** 2026 à l'engagement, avec sa facture en attente au 44589, et 2027 en trésorerie. */
	private function startCashYear(): array {

		$this->start();

		\financialYear\FinancialYear::model()->whereId($this->getYear(2026)['id'])->update(['accountingType' => \financialYear\FinancialYear::ACCRUAL]);
		\financialYear\FinancialYear::model()->whereId($this->getYear(2027)['id'])->update(['accountingType' => \financialYear\FinancialYear::CASH]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$eThirdParty = $this->createSupplier();
		$hashInvoice = $this->createWaitingEntry($eThirdParty, 'FA-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0, \account\AccountSetting::VAT_BUY_PENDING_CLASS);
		$this->moveToPreviousYear($hashInvoice);

		$this->assertEquals([TRUE, FALSE], [$this->getYear(2026)->isAccrualEnabled(), $this->getYear(2027)->isAccrualEnabled()], 'contrôle du décor : l\'engagement puis la trésorerie');
		$this->assertEquals(NULL, \journal\OperationLib::getByHash($hashInvoice)->first()->getWriteRefusal(), 'contrôle du décor : rien d\'autre ne retient la facture');

		return [$eThirdParty, $hashInvoice];

	}

	private function moveToPreviousYear(string $hash): void {
		\journal\Operation::model()->whereHash($hash)->update(['financialYear' => $this->getYear(2026), 'date' => '2026-12-20']);
	}

	private function reverse(string $hash): void {
		\journal\Operation::model()->whereHash($hash)->update(['type' => new \Sql('IF(type = "debit", "credit", "debit")')]);
	}

	private function createSettlementFlip(string $hash, \thirdParty\ThirdParty $eThirdParty, string $document, float $amount, string $waiting = \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS): void {

		$this->createLine($hash, self::VAT_DEDUCTIBLE, \journal\Operation::DEBIT, $amount, 20.0, $eThirdParty, $document, vatRule: \journal\Operation::VAT_STD_DEDUCTIBLE);
		$this->createLine($hash, $waiting, \journal\Operation::CREDIT, $amount, 0.0, $eThirdParty, $document);

	}

	private function letter(array $hashes, string $lettering): void {

		\journal\Operation::model()
			->whereHash('IN', $hashes)
			->where(\journal\ThirdPartyBalanceLib::getClassesCondition(\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES))
			->update(['lettering' => $lettering]);

	}

	// ------ Le règlement défait

	public function testDeletedSettlement(): void {

		[$eThirdParty, , $hash] = $this->startSettled();

		$cOperation = \journal\OperationLib::getByHash($hash);
		$eCashflow = \bank\CashflowLib::getById($cOperation->first()['cOperationCashflow']->first()['cashflow']['id']);

		$this->guard('annulation');
		$this->assertEquals([], $this->run('doDeallocate', ['id' => (string)$eCashflow['id'], 'action' => 'delete'], 'bank/cashflow'), 'l\'annulation passe');

		$this->assertVat(0.0, 20.0, 'la TVA attend de nouveau');
		$this->assertEquals(-120.0, $this->read()['401'], 'la dette aussi');

		$this->allocate($eCashflow, $eThirdParty);
		$this->assertVat(20.0, 0.0, 'réglée de nouveau, elle bascule une fois');

	}

	/** La ligne du règlement passe du fournisseur à une charge : la TVA attend de nouveau. */
	public function testUpdatedToAnotherAccount(): void {

		[, , $hash] = $this->startSettled();

		$this->assertEquals([], $this->updateSettlement($hash, ['accountNumber' => self::PURCHASE_OTHER, 'accountLabel' => \account\AccountLabelLib::pad(self::PURCHASE_OTHER)]), 'la modification passe');
		$this->assertVat(0.0, 20.0, 'la TVA attend de nouveau');

	}

	/** Le règlement passe à un autre fournisseur. */
	public function testUpdatedToAnotherSupplier(): void {

		[, , $hash] = $this->startSettled();

		$eThirdPartyOther = $this->createSupplier();

		$this->assertEquals([], $this->updateSettlement($hash, ['thirdParty' => (string)$eThirdPartyOther['id'], 'accountLabel' => $eThirdPartyOther->getSupplierAccountLabel()]), 'la modification passe');
		$this->assertVat(0.0, 20.0, 'la TVA attend de nouveau');

	}

	/** Une modification qui ne touche pas le règlement garde la bascule, une seule fois. */
	public function testUpdatedDescription(): void {

		[, , $hash] = $this->startSettled();

		$this->assertEquals([], $this->updateSettlement($hash, ['description' => 'Un autre libellé']), 'la modification passe');
		$this->assertVat(20.0, 0.0, 'la bascule reste');

	}

	/** Le numéro oublié à l'enregistrement, ajouté ensuite. */
	public function testUpdatedDocumentAfterward(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);

		$hash = $this->settle($eThirdParty, 120.0);
		$this->assertVat(0.0, 20.0, 'sans numéro, la TVA attend');

		$this->assertEquals([], $this->updateSettlement($hash, ['document' => 'F-1']), 'la modification passe');
		$this->assertVat(20.0, 0.0, 'le numéro désigne la facture');

	}

	/** Le mauvais fournisseur choisi, puis le bon, depuis le formulaire puis dans le livre journal. */
	public function testUpdatedBackToTheSupplier(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eThirdPartyOther = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);

		$hash = $this->settle($eThirdPartyOther, 120.0, document: 'F-1');
		$this->assertVat(0.0, 20.0, 'un autre fournisseur est payé');

		$this->assertEquals([], $this->updateSettlement($hash, ['thirdParty' => (string)$eThirdParty['id'], 'accountLabel' => $eThirdParty->getSupplierAccountLabel()]), 'la modification passe');
		$this->assertVat(20.0, 0.0, 'le bon fournisseur est remis');

		foreach([[$eThirdPartyOther, 0.0], [$eThirdParty, 20.0]] as [$eThirdPartyNew, $deductible]) {

			$this->assertEquals([], $this->run('doUpdateProperty', [
				'ids' => [(string)\journal\OperationLib::getByHash($hash)->first()['id']],
				'property' => ['thirdParty'],
				'thirdParty' => (string)$eThirdPartyNew['id'],
			], 'journal/operation'), 'la modification passe');

			$this->assertVat($deductible, 20.0 - $deductible, 'le tiers changé dans le livre journal');

		}

	}

	/** La bascule suit la date du règlement, donc la période qui la déduit. */
	public function testUpdatedDate(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0);

		// Le numéro déjà sur la ligne : l'enregistrement du formulaire, qui le compléterait, ne change que la date
		$hash = $this->settle($eThirdParty, 120.0, document: 'F-1');

		$this->setClock('2027-02-15 10:00:00');
		$this->assertEquals([], $this->updateSettlement($hash, ['date' => self::NEXT_PERIOD]), 'la modification passe');

		$this->assertEquals([[self::NEXT_PERIOD, 20.0]], $this->getFlipDates(), 'la bascule est à la date du règlement');
		$this->assertEquals(0.0, $this->read()['case'], 'janvier ne déduit plus rien');

	}

	public function testAssociateSettlementUpdated(): void {
		$this->checkAssociateSettlement();
	}

	/** Une facture sans numéro : la lettre la relie au paiement de l'associé, jusqu'à ce que le montant modifié la retire. */
	public function testAssociateSettlementUpdatedWithoutDocument(): void {

		[, $hash] = $this->startAssociateSettlement(NULL);

		$this->assertEquals([], $this->updateSettlement($hash, ['description' => 'Un autre libellé']), 'le libellé passe');
		$this->assertVat(20.0, 0.0, 'libellé modifié, la bascule reste');

		$this->assertEquals([], $this->updateSettlement($hash, ['amount' => '60']), 'le montant passe à 60');
		$this->assertVat(10.0, 10.0, '60 €, la moitié de la TVA');

		$this->assertEquals([], $this->updateSettlement($hash, ['amount' => '240']), 'le montant passe à 240');
		$this->assertVat(0.0, 20.0, '240 €, plus rien ne désigne la facture');

	}

	/** Le paiement de l'associé passe à une autre facture du fournisseur : la première attend, la seconde bascule. */
	public function testAssociateSettlementUpdatedToAnotherInvoice(): void {

		[$eThirdParty, $hash] = $this->startAssociateSettlement('F-2027-01');

		$this->record($this->createProof($eThirdParty, 'F-2027-02', 60.0, '2027-01-11', [['rate' => 20, 'base' => 50.0, 'amount' => 10.0]]), [[self::SERVICE, 50.0, 20.0, 10.0]]);
		$this->assertVat(20.0, 10.0, 'contrôle du décor : la seconde facture attend');

		$this->assertEquals([], $this->updateSettlement($hash, ['document' => 'F-2027-02', 'amount' => '60']), 'la modification passe');
		$this->assertVat(10.0, 20.0, 'la bascule suit la facture payée');

	}

	/** La prestation payée par un associé, dont la bascule vient de la saisie (`WritingLib::createAssociateSettlement()`). */
	private function startAssociateSettlement(?string $document): array {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, $document, 120.0, '2027-01-10');
		$eAccountAssociate = \account\AccountLib::getOrCreateAssociate($this->createSupplier(), $this->getYear(2027));

		$hashInvoice = $this->record($eProof, [[self::SERVICE, 100.0, 20.0, 20.0]], $eAccountAssociate);
		$hash = \journal\Operation::model()
			->select('hash')
			->whereThirdParty($eThirdParty)
			->whereHash('!=', $hashInvoice)
			->get()['hash'];

		$this->assertVat(20.0, 0.0, 'payée par l\'associé, la TVA est déductible');

		return [$eThirdParty, $hash];

	}

	private function checkAssociateSettlement(): void {

		[, $hash] = $this->startAssociateSettlement('F-2027-01');

		$this->assertEquals([], $this->updateSettlement($hash, ['description' => 'Un autre libellé']), 'le libellé passe');
		$this->assertVat(20.0, 0.0, 'libellé modifié, la bascule reste');

		$this->assertEquals([], $this->updateSettlement($hash, ['amount' => '60']), 'le montant passe');
		$this->assertEquals(-60.0, $this->read()['401'], 'contrôle du décor : la moitié reste due');
		$this->assertVat(10.0, 10.0, 'la moitié payée, la moitié de la TVA attend');

		$this->assertEquals([], $this->updateSettlement($hash, ['amount' => '120']), 'le montant revient');
		$this->assertVat(20.0, 0.0, 'payée en entier, toute la TVA est déductible');

	}

	/** L'import relie le règlement à une facture sans numéro par la ligne qu'il lettre, sans justificatif commun. */
	public function testImportedWithoutDocument(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();

		$this->record($this->createProof($eThirdParty, NULL, 120.0, '2027-01-10'), [[self::SERVICE, 100.0, 20.0, 20.0]]);
		$this->createDebit($eThirdParty, 120.0, []);
		$this->import();

		$this->assertEquals(0.0, $this->read()['401'], 'contrôle du décor : la facture est payée');
		$this->assertVat(20.0, 0.0, 'la TVA est déductible');

	}

	/** Un numéro inconnu saisi sur la ligne du règlement : son lettrage dit toujours quelle facture il paie. */
	public function testUpdatedDocumentOfLetteredSettlement(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();

		$this->record($this->createProof($eThirdParty, NULL, 120.0, '2027-01-10'), [[self::SERVICE, 100.0, 20.0, 20.0]]);
		$eCashflow = $this->createDebit($eThirdParty, 120.0, []);
		$this->import();

		$this->assertEquals([], $this->run('doUpdateProperty', [
			'ids' => [(string)\journal\OperationLib::getByHash($this->getHash($eCashflow))->first()['id']],
			'property' => ['document'],
			'document' => 'VIR-15',
		], 'journal/operation'), 'la modification passe');

		$this->assertVat(20.0, 0.0, 'la TVA reste déductible');

	}

	/** Le tiers de la seule ligne du règlement, changé dans le livre journal. */
	public function testUpdatedSupplierInPlace(): void {

		[, , $hash] = $this->startSettled();

		$eOperation = \journal\OperationLib::getByHash($hash)->find(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], self::SUPPLIER))->first();

		$this->guard('modification en place');
		$this->assertEquals(\ReloadLayerAction::class, get_class($this->runPage('/@module/journal/Operation/doQuick', 'POST', [
			'id' => (string)$eOperation['id'],
			'property' => 'thirdParty',
			'thirdParty' => (string)$this->createSupplier()['id'],
		], 'journal/operation')), 'la modification passe');

		$this->assertVat(0.0, 20.0, 'la TVA attend de nouveau');

	}

	/** Le tiers du groupe changé depuis le livre journal. */
	public function testUpdatedSupplierInBatch(): void {

		[, , $hash] = $this->startSettled();

		$eThirdPartyOther = $this->createSupplier();

		$this->assertEquals([], $this->run('doUpdateProperty', [
			'ids' => [(string)\journal\OperationLib::getByHash($hash)->first()['id']],
			'property' => ['thirdParty'],
			'thirdParty' => (string)$eThirdPartyOther['id'],
		], 'journal/operation'), 'la modification passe');

		$this->assertVat(0.0, 20.0, 'la TVA attend de nouveau');

	}

	// ------ Ce que la déclaration ne compte pas

	/** Un à-nouveau et une opération diverse sans taux portent les mêmes comptes sans être une bascule. */
	public function testOpeningAndEntryWithoutRateAreNotCounted(): void {

		$this->start();

		$this->createFlip(0.0, FALSE);
		$this->createFlip(20.0, TRUE);
		$this->assertEquals(0.0, $this->read()['case'], 'ni l\'opération diverse sans taux ni l\'à-nouveau');

		$this->createFlip(20.0, FALSE);
		$this->assertEquals(20.0, $this->read()['case'], 'la bascule avec son taux compte');

	}

	/** Une charge et sa TVA passées ensemble du même côté : la pièce porte un 44586 qui ne bascule rien. */
	public function testSameSideIsNotCounted(): void {

		$this->start();
		$this->createFlip(20.0, FALSE, \journal\Operation::DEBIT);
		$this->assertEquals(0.0, $this->read()['case'], 'l\'attente du même côté n\'est pas une bascule');

	}

	private function checkAccrued(string $account, string $order, bool $isImported = FALSE): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, 'F-2026-12', 120.0, '2026-12-20');

		if($order === self::BEFORE_CLOSING) {
			$this->settle($eThirdParty, 120.0, [$eProof]);
		}

		$this->accrue($eProof, $account);
		$this->close();

		$this->openClosed();

		if($order === self::AFTER_OPENING) {

			$this->assertVat(0.0, 20.0, 'contrôle du décor : la TVA attend le règlement');

			if($isImported) {
				$this->createDebit($eThirdParty, 120.0, [$eProof]);
				$this->import();
			} else {
				$this->settle($eThirdParty, 120.0, [$eProof]);
			}

		}

		$this->assertVat(20.0, 0.0, $order);
		$this->assertEquals(0.0, $this->read()['401'], 'le fournisseur est soldé');

	}

	private function checkRegister(\payment\Method $eMethod): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, 'F-2027-01', 120.0, '2027-01-10');

		$this->record($eProof, [[self::SERVICE, 100.0, 20.0, 20.0]]);

		$eRegister = $this->createRegisterOpen(500.0, $eMethod, hasAccounts: TRUE);
		$eCash = $this->createCashForProof($eRegister, \cash\Cash::BUY_MANUAL, 120.0);

		// Par le modèle : le compte et le tiers que l'écran fait saisir
		\cash\Cash::model()->update($eCash, [
			'date' => self::SETTLED_AT,
			'accountNumber' => self::SUPPLIER,
			'thirdParty' => $eThirdParty,
			'amountExcludingVat' => 120.0,
		]);

		$eCash = \cash\CashLib::getById($eCash['id']);

		$this->assertTrue($this->attachCash($eProof, $eCash)->ok(), 'contrôle du décor : le justificatif se rattache à la ligne');

		$eStructure = \structure\Structure::getConnected();
		$eStructure['cFinancialYear'] = \financialYear\FinancialYearLib::getAll();

		$this->setAdminOnline();
		\cash\CashLib::validateUntilDate($eRegister, self::SETTLED_AT);
		\preaccounting\ImportLib::do($eStructure, 'cash', '2027-01-01', $eRegister);
		$this->guard('la suite de l\'import');

		$this->assertDiffer(NULL, \cash\CashLib::getById($eCash['id'])['accountingHash'], 'contrôle du décor : la ligne est importée');
		$this->assertEquals(0.0, $this->read()['401'], 'le fournisseur est soldé');
		$this->assertVat(20.0, 0.0, 'la ligne du cahier paie la facture');

	}

	// ------ Une correction ou un avoir au 401 entre la clôture et l'ouverture

	/**
	 * Une facture constatée en 2026 et payée en charge en 2027 est comptée deux fois. La correction, 401 au débit contre la
	 * charge et la TVA en attente, solde l'attente : la taxe du paiement reste déduite, rien ne passe au 44552. Passée avant
	 * ou après l'ouverture, elle laisse les mêmes comptes.
	 */
	public function testCorrectionWithItsRate(): void {
		$this->checkCorrection('avec son taux');
	}

	public function testCorrectionWithoutNumber(): void {
		$this->checkCorrection('sans numéro', document: '');
	}

	public function testCorrectionOfAService(): void {
		$this->checkCorrection('d\'une prestation', charge: self::SERVICE);
	}

	/** Sans taux ni justificatif : celui de la facture, à son numéro, se lit de la même façon. */
	public function testCorrectionWithoutRate(): void {
		$this->checkCorrection('sans taux', rate: 0.0);
	}

	/** Le justificatif rattaché, puis le taux donné à la charge depuis le panneau de l'écriture. */
	public function testCorrectionWhoseRateIsAddedLater(): void {
		$this->checkCorrection('taux ajouté ensuite', rate: 0.0, isUpdated: TRUE);
	}

	/** 60 € payés en charge sur 120 : la moitié se corrige, l'autre attend son paiement. */
	public function testCorrectionOfAPartialPayment(): void {
		$this->checkCorrection('d\'un paiement partiel', vat: 10.0);
	}

	private function checkCorrection(string $label, string $charge = self::GOODS, string $document = 'F-2026-12', float $rate = 20.0, float $vat = 20.0, bool $isUpdated = FALSE): void {

		foreach([FALSE, TRUE] as $isOpened) {

			$this->start();

			$eThirdParty = $this->createSupplier();
			$eProof = $this->createProof($eThirdParty, 'F-2026-12', 120.0, '2026-12-20');

			$this->accrue($eProof, $charge);
			$this->close();
			$this->payAsCharge($eThirdParty, [[$charge, $vat * 5, 20.0, $vat]], [$eProof]);

			if($isOpened) {
				$this->openClosed();
			}

			$hash = $this->correct($eThirdParty, $charge, ($charge === self::GOODS) ? \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS : \account\AccountSetting::VAT_BUY_PENDING_CLASS, $rate, $document, $vat);

			if($isUpdated) {

				$this->assertTrue($this->attachOperation($eProof, $hash)->ok(), 'contrôle du décor : le justificatif se rattache');
				$this->assertEquals([], $this->addRate($hash, $charge), $label.' : le taux s\'enregistre');

			}

			if($isOpened === FALSE) {
				$this->assertAccounts([$vat, 0.0, -$vat, $vat * 6], $label.', avant l\'ouverture');
				$this->openClosed();
			}

			$this->assertAccounts([$vat, 0.0, 20.0 - $vat, $vat * 6 - 120.0], $label.($isOpened ? ', passée après l\'ouverture' : ', une fois ouvert'));

			$this->startAgain();

		}

	}

	/** Une facture à deux taux : 20 € et 10 € de taxe, chacun soldé par la ligne de son taux. */
	public function testCorrectionOfTwoRates(): void {

		foreach([FALSE, TRUE] as $isOpened) {

			$this->start();

			$eThirdParty = $this->createSupplier();
			$eProof = $this->createProof($eThirdParty, 'F-2026-12', 230.0, '2026-12-20', [['rate' => 20, 'base' => 100.0, 'amount' => 20.0], ['rate' => 10, 'base' => 100.0, 'amount' => 10.0]]);

			$this->accrue($eProof, self::SERVICE);
			$this->close();
			$this->payAsCharge($eThirdParty, [[self::SERVICE, 100.0, 20.0, 20.0], [self::SERVICE, 100.0, 10.0, 10.0]], [$eProof]);

			if($isOpened) {
				$this->openClosed();
			}

			$this->createEntryOfRates($eThirdParty, 'F-2026-12', [[100.0, 20.0, 20.0], [100.0, 10.0, 10.0]], isCreditNote: TRUE);

			if($isOpened === FALSE) {
				$this->assertAccounts([30.0, 0.0, -30.0, 230.0], 'deux taux, avant l\'ouverture');
				$this->openClosed();
			}

			$this->assertAccounts([30.0, 0.0, 0.0, 0.0], 'deux taux'.($isOpened ? ', passée après l\'ouverture' : ', une fois ouvert'));

			$this->startAgain();

		}

	}

	/**
	 * Un avoir de 24 € sur une facture constatée, reçu avant l'ouverture : rien n'est encore déduit, il réduit l'attente. Le
	 * paiement au 401 bascule à l'ouverture ce que l'avoir en laisse.
	 */
	public function testCreditNoteBeforeOpening(): void {

		foreach([
			'non payée' => [0.0, [0.0, 0.0, 16.0, -96.0]],
			'payée de moitié' => [60.0, [10.0, 0.0, 6.0, -36.0]],
			'payée' => [120.0, [16.0, 0.0, 0.0, 24.0]],
		] as $label => [$paid, $expected]) {

			$this->start();

			$eThirdParty = $this->createSupplier();
			$eProof = $this->createProof($eThirdParty, 'F-2026-12', 120.0, '2026-12-20');

			// Avant l'ouverture, un règlement au 401 est refusé tant que la dette n'y est pas : il précède la constatation
			if($paid > 0.0) {
				$this->settle($eThirdParty, $paid, [$eProof]);
			}

			$this->accrue($eProof, self::GOODS);
			$this->close();

			$this->correct($eThirdParty, self::GOODS, \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, 20.0, 'F-2026-12', 4.0);
			$this->assertAccounts([0.0, 0.0, -4.0, $paid + 24.0], $label.', avant l\'ouverture');

			$this->openClosed();
			$this->assertAccounts($expected, $label.', une fois ouvert');

			$this->startAgain();

		}

	}

	/**
	 * Une facture constatée, payée 96 € puis soldée par un avoir de 24 € avant l'ouverture : son attente n'est pas encore
	 * arrivée, et celle d'une autre facture de 2027 n'est pas à elle. L'ouverture bascule les 16 € à la date du paiement.
	 */
	public function testCreditNoteThatSettlesBeforeOpening(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, 'F-2026-12', 120.0, '2026-12-20');

		$this->settle($eThirdParty, 96.0, [$eProof], 'F-2026-12');
		$this->accrue($eProof, self::GOODS);
		$this->close();
		$this->createWaitingEntry($this->createSupplier(), 'F-1', self::SUPPLIER, self::GOODS, 100.0, 20.0);

		$this->correct($eThirdParty, self::GOODS, \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, 20.0, 'F-2026-12', 4.0);
		$this->assertAccounts([0.0, 0.0, 16.0, 0.0], 'avant l\'ouverture');

		$this->openClosed();
		$this->assertAccounts([16.0, 0.0, 20.0, -120.0], 'une fois ouvert');
		$this->assertEquals([[self::SETTLED_AT, 16.0]], $this->getFlipDates(), 'la taxe est déduite à la date du paiement');

	}

	/** Un avoir supprimé avant l'ouverture fait réécrire celui qui reste : il attend encore, sans passer au 44552. */
	public function testCreditNoteDeletedBeforeOpening(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, 'F-2026-12', 120.0, '2026-12-20');

		$this->accrue($eProof, self::GOODS);
		$this->close();

		$hash = $this->correct($eThirdParty, self::GOODS, \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, 20.0, 'F-2026-12', 4.0);
		$this->correct($eThirdParty, self::GOODS, \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, 20.0, 'F-2026-12', 6.0);
		$this->assertAccounts([0.0, 0.0, -10.0, 60.0], 'deux avoirs');

		$this->assertEquals([], $this->deleteEntry($hash), 'la suppression passe');
		$this->assertAccounts([0.0, 0.0, -6.0, 36.0], 'le premier supprimé');

		$this->openClosed();
		$this->assertAccounts([0.0, 0.0, 14.0, -84.0], 'une fois ouvert');

	}

	/** Déduite, la taxe se reprend : après l'ouverture, et avant elle sur une facture de l'exercice. */
	public function testCreditNoteOfADeductedInvoice(): void {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, 'F-2026-12', 120.0, '2026-12-20');

		$this->accrue($eProof, self::GOODS);
		$this->open();
		$this->settle($eThirdParty, 120.0, [$eProof]);
		$this->correct($eThirdParty, self::GOODS, \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, 20.0, 'F-2026-12', 4.0);
		$this->assertAccounts([20.0, -4.0, 0.0, 24.0], 'facture de 2026, après l\'ouverture');

		$this->startAgain();

		[$eThirdParty] = $this->startSettled();
		$this->assertTrue($this->getYear(2027)['openDate'] === NULL, 'contrôle du décor : 2027 n\'est pas ouvert');
		$this->correct($eThirdParty, self::SERVICE, \account\AccountSetting::VAT_BUY_PENDING_CLASS, 20.0, 'F-2027-01', 4.0);
		$this->assertAccounts([20.0, -4.0, 0.0, 24.0], 'facture de 2027, avant l\'ouverture');

	}

	/**
	 * Une facture électronique constatée au 401 en 2026, que la déclaration de décembre déduit ensuite contre le 44586, puis
	 * payée en charge avec sa TVA : la taxe est déduite deux fois. La correction au 44566 retire la seconde. Au 44586, que la
	 * déclaration a déjà soldé, la même taxe se reprend au 44552.
	 */
	public function testCorrectionOfADeclaredInvoicing(): void {

		foreach([self::VAT_DEDUCTIBLE => [20.0, 0.0], \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS => [40.0, -20.0]] as $vatAccount => [$deductible, $reversal]) {

			foreach([FALSE, TRUE] as $isOpened) {

				$label = 'correction au '.$vatAccount;

				$this->start();

				$eThirdParty = $this->createSupplier();
				$eInvoicing = $this->createElectronic($eThirdParty);

				$this->accrue($eInvoicing, self::GOODS);
				$this->close();
				$this->declareDecember();
				$this->assertAccounts([20.0, 0.0, -20.0, 0.0], $label.' : la déclaration déduit la taxe contre le 44586');

				$this->payAsCharge($eThirdParty, [[self::GOODS, 100.0, 20.0, 20.0]]);

				if($isOpened) {
					$this->openClosed();
				}

				$this->assertAccounts([40.0, 0.0, $isOpened ? 0.0 : -20.0, $isOpened ? -120.0 : 0.0], $label.' : la taxe est déduite deux fois');

				$this->correct($eThirdParty, self::GOODS, (string)$vatAccount, 20.0, $eInvoicing['number'], 20.0);

				if($isOpened === FALSE) {
					$this->openClosed();
				}

				$this->assertAccounts([$deductible, $reversal, 0.0, 0.0], $label.($isOpened ? ', passée après l\'ouverture' : ', une fois ouvert'));

				$this->startAgain();

			}

		}

	}

	/**
	 * Une prestation de 120 € dont 60 € sont payés et 10 € de TVA déduits en 2026. En 2027, 30 € sont rejetés puis payés de
	 * nouveau, et ce paiement est supprimé. Avant l'ouverture, les 5 € de trop ne sont pas à reverser : elle les reprend au
	 * 44552. Après elle, le rejet les a déjà repris.
	 */
	public function testNoExcessBeforeOpening(): void {

		foreach([FALSE, TRUE] as $isOpened) {

			$label = $isOpened ? 'après l\'ouverture' : 'avant l\'ouverture';
			$eThirdParty = $this->startDeducted();

			if($isOpened) {
				$this->openClosed();
			}

			$this->enterPayment($eThirdParty, 30.0, isRejection: TRUE);
			$hash = $this->enterPayment($eThirdParty, 30.0);

			$this->assertEquals([], $this->deleteEntry($hash), $label.' : la suppression passe');
			$this->assertEquals(['Operation::deleted', NULL], [$this->success, $this->message], $label.' : rien n\'est à reverser');

			if($isOpened === FALSE) {
				$this->openClosed();
			}

			$this->assertAccounts([10.0, -5.0, 15.0, -90.0], $label.' : l\'écart est repris une fois');

			$this->startAgain();

		}

	}

	/** Sur une facture de 2027, l'excédent se dit aussi avant l'ouverture : elle ne le reprendra pas. */
	public function testExcessBeforeOpening(): void {

		[$first, $second] = $this->startExcess();

		$this->assertTrue($this->getYear(2027)['openDate'] === NULL, 'contrôle du décor : 2027 n\'est pas ouvert');
		$this->assertEquals([], $this->deleteFromJournal($first), 'la suppression passe');
		$this->assertEquals($this->getExcessMessage('L\'écriture est supprimée.'), $this->message, 'l\'excédent est dit');
		$this->assertEquals([[$second, 10.0]], $this->getFlipsOf('F-1'), 'la déduction reste');

	}

	/** Une prestation de 120 € de 2026, à l'engagement et clos, dont 60 € y sont payés et 10 € de TVA déduits. */
	private function startDeducted(): \thirdParty\ThirdParty {

		$this->start();

		\financialYear\FinancialYear::model()
			->whereId($this->getYear(2026)['id'])
			->update(['accountingType' => \financialYear\FinancialYear::ACCRUAL]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$eThirdParty = $this->createSupplier();
		$invoice = $this->createWaitingEntry($eThirdParty, 'F-1', self::SUPPLIER, self::SERVICE, 100.0, 20.0, \account\AccountSetting::VAT_BUY_PENDING_CLASS);
		$settlement = $this->createSettlementEntry($eThirdParty, 'F-1', 60.0);
		$this->createSettlementFlip($settlement, $eThirdParty, 'F-1', 10.0, \account\AccountSetting::VAT_BUY_PENDING_CLASS);

		$this->moveToPreviousYear($invoice);
		$this->moveToPreviousYear($settlement);

		$this->close();

		return $eThirdParty;

	}

	/** Le décor remis comme au départ, exercices compris : restart() laisse 2026 clos et 2027 ouvert. */
	private function startAgain(): void {
		$this->tearDown();
		$this->setUp();
	}

	/** @param array{float, float, float, float} $expected Le 44566, le 44552, l'attente et le 401 de 2027, débit positif */
	private function assertAccounts(array $expected, string $label): void {

		$balances = array_fill(0, 4, 0.0);

		foreach(\journal\Operation::model()->select(['accountLabel', 'type', 'amount'])->whereFinancialYear($this->getYear(2027))->getCollection() as $eOperation) {

			foreach([[self::VAT_DEDUCTIBLE], [\account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS], PendingLib::WAITING_CLASSES, [self::SUPPLIER]] as $position => $classes) {
				if(\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], $classes)) {
					$balances[$position] = round($balances[$position] + ($eOperation['type'] === \journal\Operation::DEBIT ? 1 : -1) * $eOperation['amount'], 2);
				}
			}

		}

		$this->assertEquals($expected, $balances, $label.' : 44566, 44552, attente et 401');

	}

	/**
	 * Le paiement écrit en charge depuis la banque, sans passer par le 401.
	 *
	 * @param list<array{string, float, float, float}> $lines compte, hors taxe, taux, TVA
	 */
	private function payAsCharge(\thirdParty\ThirdParty $eThirdParty, array $lines, array $proofs = []): void {

		$amount = array_sum(array_column($lines, 1)) + array_sum(array_column($lines, 3));
		$input = $this->getSettlementInput($this->createDebit($eThirdParty, $amount, $proofs), $lines[0][1], $eThirdParty, 'F-2026-12', $lines[0][0]);

		foreach($input as $property => $value) {
			if(is_array($value) and array_keys($value) === [0] and in_array($property, ['group', 'chosen'], TRUE) === FALSE) {
				$input[$property] = array_fill(0, count($lines), $value[0]);
			}
		}

		foreach($lines as $index => [, $base, $rate, $vat]) {
			$input['amount'][$index] = (string)$base;
			$input['vatRate'][$index] = (string)$rate;
			$input['vatValue'][$index] = (string)$vat;
			$input['vatRule'][$index] = \journal\Operation::VAT_STD;
		}

		$this->assertEquals([], $this->run('doAllocate', $input, 'bank/cashflow'), 'contrôle du décor : le paiement s\'écrit en charge');

	}

	/** L'écriture saisie au journal : le 401 au débit, la charge et la taxe au crédit, le taux sur la charge. */
	private function correct(\thirdParty\ThirdParty $eThirdParty, string $charge, string $vatAccount, float $rate, string $document, float $vat): string {
		return $this->enter($eThirdParty, $document, '2027-01-18', [
			[self::SUPPLIER, \journal\Operation::DEBIT, $vat * 6, 0.0],
			[$charge, \journal\Operation::CREDIT, $vat * 5, $rate],
			[$vatAccount, \journal\Operation::CREDIT, $vat, 0.0],
		]);
	}

	/** Un paiement au 401 saisi au journal, ou son rejet. */
	private function enterPayment(\thirdParty\ThirdParty $eThirdParty, float $amount, bool $isRejection = FALSE): string {
		return $this->enter($eThirdParty, 'F-1', '2027-01-10', [
			[self::SUPPLIER, $isRejection ? \journal\Operation::CREDIT : \journal\Operation::DEBIT, $amount, 0.0],
			['512', $isRejection ? \journal\Operation::DEBIT : \journal\Operation::CREDIT, $amount, 0.0],
		]);
	}

	/**
	 * Une écriture de 2027 saisie par « Enregistrer une écriture ».
	 *
	 * @param list<array{string, string, float, float}> $lines compte, sens, montant, taux
	 */
	private function enter(\thirdParty\ThirdParty $eThirdParty, string $document, string $date, array $lines): string {

		$input = ['financialYear' => (string)$this->getYear(2027)['id'], 'journalCode' => (string)$this->getJournalCode(-1.0)['id']];

		foreach($lines as $index => [$account, $type, $amount, $vatRate]) {
			foreach([
				'date' => $date, 'accountNumber' => $account,
				'accountLabel' => ($account === self::SUPPLIER) ? $eThirdParty->getSupplierAccountLabel() : \account\AccountLabelLib::pad($account),
				'description' => 'Correction', 'document' => $document, 'thirdParty' => ($account === '512') ? '' : $eThirdParty['id'],
				'type' => $type, 'amount' => $amount, 'vatRate' => $vatRate, 'vatValue' => 0.0, 'vatRule' => \journal\Operation::VAT_HC,
			] as $property => $value) {
				$input[$property][$index] = (string)$value;
			}
		}

		$getHashes = fn() => \journal\Operation::model()->select('hash')->whereDescription('Correction')->group('hash')->getColumn('hash');
		$before = $getHashes();

		$this->assertEquals([], $this->run('doCreate', $input, 'journal/operation'), 'contrôle du décor : l\'écriture s\'enregistre');

		$hashes = array_values(array_diff($getHashes(), $before));
		$this->assertEquals(1, count($hashes), 'contrôle du décor : une seule écriture');

		return $hashes[0];

	}

	/** Une facture électronique reçue de 120 €, livrée et exigible en décembre 2026. */
	private function createElectronic(\thirdParty\ThirdParty $eThirdParty): \invoicing\Invoicing {

		$partnerId = 990000000 + mt_rand(0, 9999999);

		$eInvoicing = new \invoicing\Invoicing([
			'partnerId' => $partnerId,
			'partner' => $this->getPartner(),
			'direction' => \invoicing\Invoicing::IN,
			'profile' => \invoicing\Invoicing::FINAL,
			'number' => 'AI-'.$partnerId,
			'type' => 380,
			'date' => '2026-12-15',
			'vatDueDate' => '2026-12-15',
			'status' => \invoicing\Invoicing::SYNCHRONIZED,
			'seller' => $eThirdParty,
			'buyer' => new \thirdParty\ThirdParty(),
			'invoice' => new \selling\Invoice(),
			'priceExcludingVat' => 100.0,
			'priceIncludingVat' => 120.0,
			'netPriceIncludingVat' => 120.0,
			'paymentAmount' => 0.0,
			'hasVat' => TRUE,
			'vat' => 20.0,
			'vatByRate' => [['vatRate' => 20.0, 'amount' => 100.0, 'vat' => 20.0]],
			'pdpStatus' => \invoicing\InvoicingSetting::STATUS_RECEIVED,
			'createdAt' => '2026-12-16 10:00:00',
		]);

		\invoicing\InvoicingLib::create($eInvoicing);

		\invoicing\LineLib::createIgnore(new \invoicing\Line([
			'invoicing' => $eInvoicing,
			'identifier' => '1',
			'name' => 'Ligne du décor',
			'description' => '',
			'netPriceExcludingVat' => 100.0,
			'netPriceIncludingVat' => 120.0,
			'vatRate' => 20.0,
			'accountNumber' => self::GOODS,
		]));

		$this->created[] = [\financialYear\ClosingAccrualLib::SOURCE_INVOICING, $eInvoicing['id']];

		return $eInvoicing;

	}

	/** Un règlement saisi au journal avec la taxe qu'il déduit, sans numéro de pièce, et la dette qu'un second paiement soldera : le groupe du règlement. */
	private function payAtJournal(\thirdParty\ThirdParty $eThirdParty, float $amount): string {

		$this->createUntaxedDebt($eThirdParty, $amount);

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
		$vat = $amount / 6;

		$this->createLine($hash, self::SUPPLIER, \journal\Operation::DEBIT, $amount, 0.0, $eThirdParty, '');
		$this->createLine($hash, '512', \journal\Operation::CREDIT, $amount, 0.0, $eThirdParty, '');
		$this->createLine($hash, self::VAT_DEDUCTIBLE, \journal\Operation::DEBIT, $vat, 20.0, $eThirdParty, '', vatRule: \journal\Operation::VAT_STD_DEDUCTIBLE);
		$this->createLine($hash, \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, \journal\Operation::CREDIT, $vat, 0.0, $eThirdParty, '');

		return $hash;

	}

	/** Le paiement écrit en charge depuis la banque, rapproché de sa facture électronique. */
	private function matchPayment(\invoicing\Invoicing $eInvoicing, string $document, float $amount): void {

		$eOperationCashflow = \journal\OperationCashflow::model()
			->select(['hash', 'cashflow' => ['id', 'date']])
			->whereHash('IN', \journal\Operation::model()->select('hash')->whereDocument($document)->whereFinancialYear($this->getYear(2027))->whereIsOpening(FALSE)->getColumn('hash'))
			->get();

		$ePayment = new \payment\Payment([
			'method' => $this->getMethod(),
			'methodName' => 'Virement',
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => $amount,
			'paidAt' => $eOperationCashflow['cashflow']['date'],
			'invoice' => new \selling\Invoice(),
			'cashflow' => $eOperationCashflow['cashflow'],
		]);

		\payment\PaymentTransactionLib::createForTransaction($eInvoicing, $ePayment);

		// Par le modèle : le rapprochement pose le groupe de l'écriture sur le règlement
		\payment\Payment::model()->update($ePayment, ['accountingHash' => $eOperationCashflow['hash']]);

	}

	/** La CA3 de janvier 2027, déposée avec les écritures qu'elle prend. */
	private function depositJanuary(): void {

		$eStructure = \structure\StructureLib::getById($this->eStructure['id']);
		$eFinancialYear = $this->getYear(2027);

		$eDeclaration = new Declaration([
			'from' => '2027-01-01',
			'to' => '2027-01-31',
			'limit' => '2027-02-24',
			'status' => Declaration::DRAFT,
			'cerfa' => Declaration::CA3,
			'cerfaYear' => 2027,
			'financialYear' => $eFinancialYear,
			'data' => [],
			'collectedData' => DeclarationPurchaseLib::getCollectedTaken($eStructure, $eFinancialYear, VatLib::getSearchForPeriod('2027-01-01', '2027-01-31')),
		]);

		DeclarationLib::create($eDeclaration);
		DeclarationLib::declare($eDeclaration);

	}

	/** La CA3 de décembre 2026, déposée après la clôture : son dépôt écrit la constatation en 2027. */
	private function declareDecember(): void {

		$eStructure = \structure\StructureLib::getById($this->eStructure['id']);
		$eFinancialYear = $this->getYear(2026);

		$this->assertEquals(0, Declaration::model()->whereFrom('2026-12-01')->whereTo('2026-12-31')->count(), 'contrôle du décor : décembre n\'est pas déclaré');

		// Sans build() : le cas ne regarde que ce que le dépôt écrit
		$eDeclaration = new Declaration([
			'from' => '2026-12-01',
			'to' => '2026-12-31',
			'limit' => '2027-02-24',
			'status' => Declaration::DRAFT,
			'cerfa' => Declaration::CA3,
			'cerfaYear' => 2026,
			'financialYear' => $eFinancialYear,
			'data' => [],
			'collectedData' => DeclarationPurchaseLib::getCollectedTaken($eStructure, $eFinancialYear, VatLib::getSearchForPeriod('2026-12-01', '2026-12-31')),
		]);

		DeclarationLib::create($eDeclaration);
		DeclarationLib::declare($eDeclaration);

	}

	private function startCreditNote(): array {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, 'F-2027-01', 120.0, '2027-01-10');
		$eProofCredit = $this->createProof($eThirdParty, 'AV-2027-01', -24.0, '2027-01-12', [['rate' => 20, 'base' => -20.0, 'amount' => -4.0]]);

		$this->record($eProof, [[self::SERVICE, 100.0, 20.0, 20.0]]);
		$this->record($eProofCredit, [[self::SERVICE, 20.0, 20.0, 4.0]]);

		return [$eThirdParty, $eProof, $eProofCredit];

	}

	private function startSettled(): array {

		$this->start();

		$eThirdParty = $this->createSupplier();
		$eProof = $this->createProof($eThirdParty, 'F-2027-01', 120.0, '2027-01-10');

		$this->record($eProof, [[self::SERVICE, 100.0, 20.0, 20.0]]);
		$hash = $this->settle($eThirdParty, 120.0, [$eProof]);
		$this->assertVat(20.0, 0.0, 'contrôle du décor : la facture est payée');

		return [$eThirdParty, $eProof, $hash];

	}

	/** La TVA déductible de 2027, reprises déduites, celle qui attend encore, et la taxe que la déclaration de janvier compte. */
	private function assertVat(float $deductible, float $waiting, string $label): void {

		$measure = $this->read();

		$this->assertEquals([$deductible, $waiting], [$measure[self::VAT_DEDUCTIBLE], $measure['waiting']], $label.' : la TVA déductible, puis celle qui attend');
		$this->assertEquals($deductible, $measure['case'], $label.' : la taxe déductible déclarée');

	}

	/** Les soldes de 2027, à-nouveaux compris, débit positif, et la taxe déductible de la déclaration de janvier, nets des reprises au 44552. */
	private function read(): array {

		$classes = [
			self::SUPPLIER => '401',
			self::ASSET_SUPPLIER => '404',
			self::VAT_DEDUCTIBLE => self::VAT_DEDUCTIBLE,
			\account\AccountSetting::VAT_ASSET_CLASS => \account\AccountSetting::VAT_ASSET_CLASS,
			\account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS => self::VAT_DEDUCTIBLE,
			\account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS => 'waiting',
			\account\AccountSetting::VAT_BUY_PENDING_CLASS => 'waiting',
		];

		$measure = array_fill_keys($classes, 0.0);

		foreach(\journal\Operation::model()->select(['accountLabel', 'type', 'amount'])->whereFinancialYear($this->getYear(2027))->getCollection() as $eOperation) {

			foreach($classes as $class => $key) {

				if(str_starts_with($eOperation['accountLabel'], (string)$class)) {
					$measure[$key] = round($measure[$key] + ($eOperation['type'] === \journal\Operation::DEBIT ? 1 : -1) * $eOperation['amount'], 2);
				}

			}

		}

		$measure['case'] = round(array_sum($this->readRates()) - RawLib::vatReversal(VatLib::getSearchForPeriod('2027-01-01', '2027-01-31'), 2), 2);

		return $measure;

	}

	/** La taxe déductible que compte la déclaration de janvier 2027, par taux. */
	private function readRates(): array {

		$taxes = VatLib::getForCheck(\structure\StructureLib::getById($this->eStructure['id']), VatLib::getSearchForPeriod('2027-01-01', '2027-01-31'))['taxes'];
		$rates = [];

		foreach([self::VAT_DEDUCTIBLE, \account\AccountSetting::VAT_ASSET_CLASS] as $account) {
			foreach($taxes[$account] ?? [] as $rate => $tax) {
				$rates[$rate] = round(($rates[$rate] ?? 0.0) + $tax['amount'], 2);
			}
		}

		ksort($rates);

		return $rates;

	}

	/** La date et le montant de chaque ligne de TVA déductible. */
	private function getFlipDates(): array {

		$cOperationFlip = \journal\Operation::model()
			->select('date', 'amount')
			->whereAccountLabel('LIKE', self::VAT_DEDUCTIBLE.'%')
			->sort(['date' => SORT_ASC])
			->getCollection();

		return array_map(null, $cOperationFlip->getColumn('date'), $cOperationFlip->getColumn('amount'));

	}

	private function readCase(string $from, string $to): float {
		return round(VatLib::getForCheck(\structure\StructureLib::getById($this->eStructure['id']), VatLib::getSearchForPeriod($from, $to))['taxes'][self::VAT_DEDUCTIBLE]['20']['amount'] ?? 0.0, 2);
	}

	/** La déclaration de janvier 2027, déposée. */
	private function createDeclared(): Declaration {

		$eDeclaration = new Declaration([
			'from' => '2027-01-01',
			'to' => '2027-01-31',
			'limit' => '2027-02-24',
			'status' => Declaration::DECLARED,
			'cerfa' => Declaration::CA3,
			'data' => [],
			'expertMode' => TRUE,
			'accountedWithOperations' => FALSE,
			'declaredAt' => '2027-02-05 10:00:00',
			'financialYear' => $this->getYear(2027),
			'createdBy' => \user\ConnectionLib::getOnline(),
			'updatedBy' => \user\ConnectionLib::getOnline(),
		]);

		// Insertion directe : le décor est une déclaration déjà déposée, ses cases ne sont pas ce que le cas lit
		Declaration::model()->insert($eDeclaration);

		return $eDeclaration;

	}

	private function getDeclaredLines(Declaration $eDeclaration): array {
		return \journal\Operation::model()->select(['id', 'date', 'amount', 'type'])->whereVatDeclaration($eDeclaration)->sort('id')->getCollection()->makeArray(fn(\journal\Operation $eOperation) => [$eOperation['id'], $eOperation['date'], $eOperation['amount'], $eOperation['type']]);
	}

	/** Un règlement par la banque écrit sans passer par l'écran, donc sans bascule. */
	private function createSettlementEntry(\thirdParty\ThirdParty $eThirdParty, string $document, float $amount): string {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		$this->createLine($hash, self::SUPPLIER, \journal\Operation::DEBIT, $amount, 0.0, $eThirdParty, $document);
		$this->createLine($hash, '512', \journal\Operation::CREDIT, $amount, 0.0, new \thirdParty\ThirdParty(), 'VIR');

		return $hash;

	}

	/**
	 * Un montant négatif est un paiement rejeté, que la banque rend.
	 *
	 * @param list<\proof\Proof> $proofs
	 * @param list<string> $doubted Les écritures du même montant saisies avec leur ligne de banque, que la page montre et dont la case est cochée : elles ne sont pas celle de cette opération
	 */
	private function settle(\thirdParty\ThirdParty $eThirdParty, float $amount, array $proofs = [], string $document = '', string $supplier = self::SUPPLIER, string $date = self::SETTLED_AT, array $doubted = []): string {

		return $this->allocate($this->createDebit($eThirdParty, $amount, $proofs, $date), $eThirdParty, $document, $supplier, $doubted);

	}

	private function allocate(\bank\Cashflow $eCashflow, \thirdParty\ThirdParty $eThirdParty, string $document = '', string $supplier = self::SUPPLIER, array $doubted = []): string {

		$input = $this->getSettlementInput($eCashflow, abs($eCashflow['amount']), $eThirdParty, $document, $supplier);

		if($doubted !== []) {

			$keys = array_map(fn(string $hash) => \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::BANK_LINE, \journal\Operation::model()
				->select('id')
				->whereHash($hash)
				->whereAccountLabel('LIKE', \account\AccountSetting::BANK_ACCOUNT_CLASS.'%')
				->get()), $doubted);

			$this->assertEquals($keys, array_column(\bank\WritingAlertLib::getBankLines(new \Collection([$eCashflow['id'] => \bank\CashflowLib::getById($eCashflow['id'])])), 'key'), 'contrôle du décor : les écritures que la page montre');

			$input['writingAlert'] = [...$input['writingAlert'], ...$keys];

		}

		$fails = $this->run('doAllocate', $input, 'bank/cashflow');

		if($fails !== []) {
			throw new \Exception('règlement refusé : '.json_encode($fails));
		}

		return $this->getHash($eCashflow);

	}

	/** @param list<array{float, string}> $payments */
	private function settleGroup(\thirdParty\ThirdParty $eThirdParty, array $payments, array $proofs, int $nEntry): void {

		$cashflows = array_map(fn(array $payment) => $this->createDebit($eThirdParty, $payment[0], $proofs, $payment[1]), $payments);

		$input = $this->getSettlementInput($cashflows[0], array_sum(array_column($payments, 0)), $eThirdParty);
		$input['group'] = array_map(fn(\bank\Cashflow $eCashflow) => (string)$eCashflow['id'], $cashflows);

		$fails = $this->run('doAllocateGroup', $input, 'bank/cashflow');

		if($fails !== []) {
			throw new \Exception('règlement refusé : '.json_encode($fails));
		}

		$this->assertEquals($nEntry, count(array_unique(array_map($this->getHash(...), $cashflows))), 'contrôle du décor : le nombre d\'écritures');

	}

	private function getSettlementInput(\bank\Cashflow $eCashflow, float $amount, \thirdParty\ThirdParty $eThirdParty, string $document = '', string $supplier = self::SUPPLIER): array {

		$accountLabel = ($supplier === self::SUPPLIER) ? $eThirdParty->getSupplierAccountLabel() : \account\AccountLabelLib::pad($supplier);

		$cOperation = $this->getLine($accountLabel, ($eCashflow['amount'] < 0.0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT, $amount, $eThirdParty);
		$cOperation->first()['accountNumber'] = $supplier;

		$chosen = [];

		foreach(\proof\CashflowLib::getByCashflow($eCashflow) as $eProofCashflow) {
			$chosen[] = \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::PROOF_INVOICE_CLOSED, $eProofCashflow['proof']);
		}

		$input = $this->getInput($eCashflow, $cOperation, $chosen);
		$input['financialYear'] = (string)$this->getYear(2027)['id'];
		$input['journalCode'] = $this->isJournalPosted ? (string)$this->getJournalCode(-1.0)['id'] : '';
		$input['document'] = [$document];

		return $input;

	}

	private function getHash(\bank\Cashflow $eCashflow): string {
		return \journal\OperationCashflow::model()->select('hash')->whereCashflow($eCashflow)->getCollection()->first()['hash'];
	}

	private function import(): void {

		$this->guard('import de la banque');

		$n = \preaccounting\BankLib::import(\structure\StructureLib::getById($this->eStructure['id']), '2027-01-01', '2027-01-31');

		$this->guard('la suite de l\'import');
		$this->assertEquals(1, $n, 'contrôle du décor : l\'import écrit le règlement');

	}

	/**
	 * La modification depuis le panneau : l'envoi est celui du formulaire que la page rend. `$values` change la ligne du
	 * fournisseur, et le montant suit sur celle de l'associé.
	 */
	private function updateSettlement(string $hash, array $values = []): array {

		$posted = $this->getForm($hash);
		$labels = array_filter($posted, fn(string $name) => str_starts_with($name, 'accountLabel['), ARRAY_FILTER_USE_KEY);

		foreach($labels as $name => $label) {

			$index = substr($name, strlen('accountLabel'));

			if(\account\AccountLabelLib::isFromClass($label, self::SUPPLIER)) {
				$changes = $values;
			} else if(\account\AccountLabelLib::isFromClass($label, \account\AccountSetting::ASSOCIATE_ACCOUNT_CLASS)) {
				$changes = array_intersect_key($values, ['amount' => TRUE]);
			} else {
				$changes = [];
			}

			foreach($changes as $property => $value) {
				$posted[$property.$index] = $value;
			}

		}

		return $this->run('doUpdate', $this->getInputFromForm($posted), 'journal/operation');

	}

	/** Ce que le navigateur envoie du panneau de modification quand personne n'y touche, par nom de champ. */
	private function getForm(string $hash): array {

		// Les champs de compte lisent la structure dans l'adresse, que la requête porte encore au moment de la vue
		$getBefore = $_GET;
		$_GET = ['structure' => (string)$this->eStructure['id'], 'financialYear' => (string)$this->getYear(2027)['id']];

		try {

			$action = $this->runPage('update', 'GET', ['id' => (string)\journal\OperationLib::getByHash($hash)->first()['id']] + $_GET);
			$this->assertTrue($action instanceof \ViewAction, 'le panneau de modification s\'ouvre');

			$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

			$panel = new \journal\OperationWriteUi()->getUpdate(
				$data->eStructure,
				$data->eFinancialYear,
				$data->cOperation,
				$data->cPaymentMethod,
				$data->cJournalCode,
				$data->eCashflow,
				$data->e,
				$data->hasVat,
				$data->restrictsIntracomGoods,
				$data->withoutProof,
				$data->withoutProofFound,
				$data->proofUpload,
				$data->eOperationBearer,
				$data->eProofOperationRemovable,
				$data->tosFeature,
			);

		} finally {
			$_GET = $getBefore;
		}

		$document = new \DOMDocument();
		$document->loadHTML('<?xml encoding="utf-8"?>'.$panel->dialogOpen.$panel->body.$panel->footer, LIBXML_NOERROR);

		$posted = [];

		foreach(new \DOMXPath($document)->query('//*[self::input or self::select or self::textarea][@name][not(@disabled)]') as $node) {

			$type = $node->getAttribute('type');

			if(in_array($type, ['radio', 'checkbox'], TRUE) and $node->hasAttribute('checked') === FALSE or $type === 'file') {
				continue;
			}

			// Le texte tapé d'un montant n'est pas lu : son champ caché porte la valeur
			if(str_ends_with($node->getAttribute('name'), '-calculation')) {
				continue;
			}

			$value = ($node->nodeName === 'textarea') ? $node->textContent : $node->getAttribute('value');

			if($node->nodeName === 'select') {

				$options = iterator_to_array($node->getElementsByTagName('option'), FALSE);
				$selected = array_values(array_filter($options, fn(\DOMElement $option) => $option->hasAttribute('selected'))) ?: $options;
				$value = $selected[0]->getAttribute('value');

			}

			$posted[$node->getAttribute('name')] = $value;

		}

		return $posted;

	}

	private function getInputFromForm(array $posted): array {

		parse_str(http_build_query($posted), $input);

		return $input;

	}

	private function run(string $action, array $input, string $page): array {

		$this->guard($action);

		// L'exercice affiché, que le navigateur porte dans l'adresse (FinancialYearLib::loadFinancialYear())
		$_GET['financialYear'] = (string)$this->getYear(2027)['id'];

		try {
			$result = $this->runPage($action, 'POST', $input, $page);
		} finally {
			unset($_GET['financialYear']);
		}

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->message = $this->getMessage($action, $result);
		$this->success = ($result instanceof \ReloadAction) ? new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($result) : NULL;

		// Hors de la banque, le message part dans l'adresse
		$url = ($result instanceof \RedirectAction) ?
			new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($result) :
			(($action === 'doUpdate' and $result instanceof \ViewAction) ? new \ReflectionProperty(\ViewAction::class, 'data')->getValue($result)->url ?? '' : '');

		if(preg_match('/success=([^&]+)/', $url, $match) === 1) {
			$this->success = $match[1];
		}

		if($result instanceof \RedirectAction or $result instanceof \ReloadAction or $result instanceof \JsonAction) {
			return [];
		}

		if($result instanceof \ViewAction) {

			$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($result);

			// La modification rend une vue, l'attribution aussi quand un doute la retient
			return ($action === 'doUpdate') ? [] : $this->getFailNames($data->fw);

		}

		return $this->getFails($result) ?: [get_class($result)];

	}

	/**
	 * Aucun geste ne part si la transaction de setUp() n'est plus ouverte, dans la pile du cadriciel et sur la connexion :
	 * un refus de la banque l'annule (`CashflowLib::allocate()`), et la suite s'écrirait pour de bon.
	 */
	private function guard(string $step): void {

		if($this->getTransactionModel()->inTransaction() === FALSE or $this->getTransactionModel()->pdo()->inTransaction() === FALSE) {
			throw new \Exception('transaction perdue avant : '.$step);
		}

	}

	private function start(bool $hasVat = TRUE): void {

		$this->guard('décor');

		$this->setClock('2027-01-20 10:00:00');
		$this->connectAuthor();

		if($this->assertDecorPresent(\journal\Operation::model()->count() === 0, 'le journal du décor est vide') === FALSE) {
			throw new \Exception('le journal de F1 porte des écritures');
		}

		// Sans FinancialYearLib : le cas ne porte pas sur le changement de tenue
		\financialYear\FinancialYear::model()->whereId($this->getYear(2026)['id'])->update(['accountingType' => \financialYear\FinancialYear::CASH, 'accountingMode' => \financialYear\FinancialYear::ACCOUNTING]);
		\financialYear\FinancialYear::model()->whereId($this->getYear(2027)['id'])->update(['accountingType' => \financialYear\FinancialYear::ACCRUAL, 'accountingMode' => \financialYear\FinancialYear::ACCOUNTING]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		\structure\Configuration::model()->whereStructure($this->eStructure)->update(['vatChargeability' => \structure\Configuration::CASH]);
		$this->setStructureHasVat($hasVat);

		$this->assertEquals('2027-01-01', $this->getFinancialYear()['startDate'], 'contrôle du décor : l\'exercice du jour est 2027');

	}

	private function getYear(int $year): \financialYear\FinancialYear {
		return \financialYear\FinancialYear::model()->select(\financialYear\FinancialYear::getSelection())->whereStartDate($year.'-01-01')->get();
	}

	private function createSupplier(): \thirdParty\ThirdParty {
		return $this->createThirdPartyByName('Fournisseur '.uniqid());
	}

	private function createProof(\thirdParty\ThirdParty $eThirdParty, ?string $number, float $amount, string $date, ?array $vatByRate = NULL): \proof\Proof {

		$eProof = $this->depositOk();
		$eProof['reading'] = \proof\Proof::READ;
		$eProof['nature'] = ($amount < 0.0) ? \proof\Proof::CREDIT_NOTE : \proof\Proof::INVOICE;
		$eProof['direction'] = \proof\Proof::IN;
		$eProof['number'] = $number;
		$eProof['date'] = $date;
		$eProof['amount'] = $amount;
		$eProof['vatByRate'] = $vatByRate ?? [['rate' => 20, 'base' => 100.0, 'amount' => 20.0]];
		$eProof['currency'] = 'EUR';
		$eProof['thirdParty'] = $eThirdParty;

		// Sans build() : ce que la lecture écrit
		\proof\ProofLib::update($eProof, ['reading', 'nature', 'direction', 'number', 'date', 'amount', 'vatByRate', 'currency', 'thirdParty']);

		$this->created[] = [\financialYear\ClosingAccrualLib::SOURCE_PROOF, $eProof['id']];

		return $eProof;

	}

	/** @param list<\proof\Proof> $proofs */
	private function createDebit(\thirdParty\ThirdParty $eThirdParty, float $amount, array $proofs, string $date = self::SETTLED_AT): \bank\Cashflow {

		$eCashflow = $this->createBankCashflow(($amount > 0.0) ? \bank\Cashflow::DEBIT : \bank\Cashflow::CREDIT, -$amount, 'PRLV FOURNISSEUR', $date);

		// Par le modèle : le tiers et le moyen suggérés viennent de l'import du relevé, que le décor ne joue pas
		\bank\Cashflow::model()->update($eCashflow, ['suggestedThirdParty' => $eThirdParty, 'suggestedMethod' => $this->getMethod()]);

		foreach($proofs as $eProof) {
			$this->assertTrue($this->attachCashflow($eProof, $eCashflow)->ok(), 'contrôle du décor : le justificatif se rapproche de l\'opération');
		}

		return \bank\CashflowLib::getById($eCashflow['id']);

	}

	/**
	 * La pièce saisie en 2027 depuis son justificatif, sa TVA passée au 44589 comme la saisie le fait quand le paiement
	 * vient un autre jour (`WritingLib::moveVatToPending()`).
	 *
	 * @param list<array{string, float, float, float}> $lines compte, hors taxe, taux, TVA
	 */
	private function record(\proof\Proof $eProof, array $lines, \account\Account $eAccountAssociate = new \account\Account()): string {

		$eProof = \proof\WritingLib::getProof($eProof['id']);
		$eThirdParty = \thirdParty\ThirdPartyLib::getById($eProof['thirdParty']['id']);

		[$type, $typeSupplier] = ($eProof['amount'] < 0.0)
			? [\journal\Operation::CREDIT, \journal\Operation::DEBIT]
			: [\journal\Operation::DEBIT, \journal\Operation::CREDIT];

		$lines[] = [self::SUPPLIER, abs($eProof['amount']), 0.0, 0.0];

		$input = [
			'proof' => (string)$eProof['id'],
			'paidBy' => ($eAccountAssociate->empty()) ? self::SUPPLIER : (string)$eAccountAssociate['class'],
			'financialYear' => (string)$this->getYear(2027)['id'],
			'journalCode' => (string)$this->getJournalCode(-1.0)['id'],
		];

		if($eAccountAssociate->notEmpty()) {
			$input['paidAt'] = self::SETTLED_AT;
		}

		foreach($lines as $index => [$account, $amount, $rate, $vat]) {

			$isSupplier = ($account === self::SUPPLIER);

			$input['date'][$index] = $eProof['date'];
			$input['accountNumber'][$index] = $account;
			$input['accountLabel'][$index] = $isSupplier ? $eThirdParty->getSupplierAccountLabel() : \account\AccountLabelLib::pad($account);
			$input['description'][$index] = 'Facture';
			$input['document'][$index] = ($eAccountAssociate->empty()) ? '' : (string)$eProof['number'];
			$input['thirdParty'][$index] = $isSupplier ? (string)$eThirdParty['id'] : '';
			$input['type'][$index] = $isSupplier ? $typeSupplier : $type;
			$input['amount'][$index] = (string)$amount;
			$input['vatRate'][$index] = (string)$rate;
			$input['vatValue'][$index] = (string)$vat;

		}

		$fails = $this->run('doCreate', $input, 'journal/operation');

		if($fails !== []) {
			throw new \Exception('facture refusée : '.json_encode($fails));
		}

		$hash = \proof\Operation::model()->select('hash')->whereProof($eProof)->getCollection()->first()['hash'];

		if($eAccountAssociate->notEmpty()) {
			return $hash;
		}

		$cOperationMoved = new \ReflectionMethod(\proof\WritingLib::class, 'moveVatToPending')->invoke(NULL, $hash, $this->getYear(2027), '2027-01-31');
		$this->assertEquals(count($lines) - 1, $cOperationMoved->count(), 'contrôle du décor : la TVA attend au 44589');

		return $hash;

	}

	/** Une facture saisie au journal, sans justificatif, sa TVA au 44586 liée à sa ligne. */
	private function createWaitingEntry(\thirdParty\ThirdParty $eThirdParty, string $document, string $supplier, string $account, float $amount, float $vat, string $waiting = \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS): string {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		$eOperationBase = $this->createLine($hash, $account, \journal\Operation::DEBIT, $amount, 20.0, $eThirdParty, $document);
		$this->createLine($hash, $waiting, \journal\Operation::DEBIT, $vat, 0.0, $eThirdParty, $document, $eOperationBase);
		$this->createLine($hash, $supplier, \journal\Operation::CREDIT, $amount + $vat, 0.0, $eThirdParty, $document);

		return $hash;

	}

	/** Une TVA déductible contre un 44586, dans une pièce seule. */
	private function createFlip(float $rate, bool $isOpening, string $typeWaiting = \journal\Operation::CREDIT): void {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		$this->createLine($hash, self::VAT_DEDUCTIBLE, \journal\Operation::DEBIT, 20.0, $rate, new \thirdParty\ThirdParty(), 'OD', vatRule: \journal\Operation::VAT_STD_DEDUCTIBLE);
		$this->createLine($hash, \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, $typeWaiting, 20.0, 0.0, new \thirdParty\ThirdParty(), 'OD');

		if($isOpening) {
			\journal\Operation::model()->whereHash($hash)->update(['isOpening' => TRUE]);
		}

	}

	private function createLine(string $hash, string $account, string $type, float $amount, float $rate, \thirdParty\ThirdParty $eThirdParty, string $document, \journal\Operation $eOperationLinked = new \journal\Operation(), ?string $vatRule = NULL): \journal\Operation {

		return \journal\OperationLib::createFromValues([
			'financialYear' => $this->getYear(2027)['id'],
			'date' => '2027-01-10',
			'accountNumber' => $account,
			'accountLabel' => \account\AccountLabelLib::pad($account),
			'journalCode' => NULL,
			'hash' => $hash,
			'operation' => $eOperationLinked->empty() ? NULL : $eOperationLinked['id'],
			'thirdParty' => $eThirdParty->empty() ? NULL : $eThirdParty['id'],
			'description' => 'Ligne du décor',
			'type' => $type,
			'amount' => $amount,
			'document' => $document,
			'documentDate' => '2027-01-10',
			'vatRate' => $rate,
			'vatAccountNumber' => NULL,
			'vatRule' => $vatRule,
		]);

	}

	/** La constatation d'un justificatif ou d'une facture électronique à la clôture de 2026, depuis son écran. */
	private function accrue(\proof\Proof|\invoicing\Invoicing $eElement, string $account): void {

		$this->guard('constatation');
		$this->setClock('2027-02-15 10:00:00');

		$eFinancialYear = $this->getYear(2026);
		$eStructure = \structure\StructureLib::getById($this->eStructure['id']);
		$source = ($eElement instanceof \proof\Proof) ? \financialYear\ClosingAccrualLib::SOURCE_PROOF : \financialYear\ClosingAccrualLib::SOURCE_INVOICING;

		$candidates = array_values(array_filter(
			\financialYear\ClosingAccrualLib::getCandidates($eStructure, $eFinancialYear, \account\AccountLib::deferred($eStructure, $eFinancialYear)),
			fn(array $candidate) => ($candidate['source'] === $source and $candidate['id'] === $eElement['id'])
		));

		if(count($candidates) !== 1) {
			throw new \Exception('la clôture de 2026 ne propose pas la pièce');
		}

		$this->accrued[$candidates[0]['key']] = $account;

		$this->writeAccrued($eFinancialYear);

	}

	/**
	 * Toutes les pièces que le cas a créées, cochées d'un coup à la clôture de 2026. Un test à deux connexions valide parfois
	 * les siennes sur F1 au même moment : la clôture les propose aussi, et le cas les laisse.
	 */
	private function accrueAll(string $account): void {

		$this->guard('constatation');
		$this->setClock('2027-02-15 10:00:00');

		$eFinancialYear = $this->getYear(2026);
		$eStructure = \structure\StructureLib::getById($this->eStructure['id']);

		foreach(\financialYear\ClosingAccrualLib::getCandidates($eStructure, $eFinancialYear, \account\AccountLib::deferred($eStructure, $eFinancialYear)) as $candidate) {
			if(in_array([$candidate['source'], $candidate['id']], $this->created, TRUE)) {
				$this->accrued[$candidate['key']] = $account;
			}
		}

		if(count($this->accrued) !== count($this->created)) {
			throw new \Exception('la clôture de 2026 propose '.count($this->accrued).' des '.count($this->created).' pièces du cas');
		}

		$this->writeAccrued($eFinancialYear);

	}

	private function writeAccrued(\financialYear\FinancialYear $eFinancialYear): void {

		$this->assertEquals([], $this->run('doWriteReconciliationEntry', [
			'id' => (string)$eFinancialYear['id'],
			'checkKey' => \financialYear\ReconciliationLib::CHECK_ACCRUAL,
			'reference' => '',
			'candidate' => array_keys($this->accrued),
			'accountNumber' => $this->accrued,
		], 'financialYear/index'), 'contrôle du décor : la constatation s\'écrit');

	}

	/** Les pièces cochées à la clôture : l'écran les renvoie toutes à chaque enregistrement. */
	private array $accrued = [];

	/** La source et l'identifiant de chaque pièce que le cas a créée. */
	private array $created = [];

	/** Le message du dernier geste réussi. */
	private ?string $success = NULL;

	/** Ce que ce message dit, quand il a un montant : une adresse n'en porte que la clé. */
	private ?string $message = NULL;

	/** Un règlement choisit un journal ; sans lui, aucune de ses lignes n'en a. */
	private bool $isJournalPosted = TRUE;

	public function setUp(): void {
		parent::setUp();
		$this->accrued = [];
		$this->created = [];
		$this->isJournalPosted = TRUE;
		$this->success = NULL;
		$this->message = NULL;
	}

	/** Le texte que la réponse affiche elle-même, sans passer par l'adresse. */
	private function getMessage(string $action, \Action $result): ?string {

		if($result instanceof \ReloadAction) {
			$read = fn(string $name) => new \ReflectionProperty(\ReloadAction::class, $name)->getValue($result);
			return ($read('options') === []) ? NULL : ('\\'.$read('package').'\AlertUi')::getSuccess($read('fqn'), $read('options'));
		}

		if($result instanceof \JsonAction) {
			$output = new \ReflectionProperty(\JsonAction::class, 'data')->getValue($result);
		} else if($action === 'doUpdate' and $result instanceof \ViewAction) {

			$level = ob_get_level();
			ob_start();

			try {
				new \ViewAction(new \ReflectionProperty(\ViewAction::class, 'data')->getValue($result), 'journal/operation:doUpdate')->run();
				$json = '';
			} finally {
				while(ob_get_level() > $level) {
					$json = ob_get_clean().($json ?? '');
				}
			}

			$output = json_decode($json, TRUE);

		} else {
			return NULL;
		}

		foreach($output['__instructions'] ?? [] as [$type, $instructions]) {
			foreach(($type === 'js') ? $instructions : [] as [$name, $arguments]) {
				if($name === 'success') {
					$this->assertEquals('ajaxNavigation', $output['__redirect'][0][0] ?? NULL, 'le message suit une navigation ajax');
					$this->assertFalse(str_contains($output['__redirect'][0][1], 'success='), 'et l\'adresse n\'en porte pas un autre');
					return $arguments[0];
				}
			}
		}

		return NULL;

	}

	private function open(): void {
		$this->close();
		$this->openClosed();
	}

	private function close(): void {

		$this->assertEquals([], $this->run('doClose', ['id' => (string)$this->getYear(2026)['id']], 'financialYear/index'), 'contrôle du décor : la clôture de 2026 passe');
		$this->assertTrue($this->getYear(2026)->isClosed(), 'contrôle du décor : 2026 est clos');

	}

	/** @param bool $isReversed Le journal des écritures à extourner est coché */
	private function openClosed(bool $isReversed = TRUE): void {

		$this->assertEquals([], $this->run('doOpen', ['id' => (string)$this->getYear(2027)['id'], 'journalCode' => $isReversed ? [(string)\journal\JournalCodeLib::askReversable()['id']] : []], 'financialYear/index'), 'contrôle du décor : l\'ouverture de 2027 passe');
		$this->assertTrue($this->getYear(2027)['openDate'] !== NULL, 'contrôle du décor : 2027 est ouvert');

	}

	/**
	 * 2027 ouvert comme avant que l'ouverture lise chaque écriture seule : elle extournait toutes les lignes d'un numéro dès
	 * que l'une était au 408, au 4181 ou au 4191, et les exercices déjà ouverts gardent ces lignes. Celles qu'elle n'écrit
	 * plus s'ajoutent à son groupe.
	 */
	private function openClosedReversingWholeNumber(string $document): void {

		$this->openClosed();

		$cOperation = \journal\Operation::model()
			->select(\journal\Operation::getSelection())
			->whereFinancialYear($this->getYear(2027))
			->whereIsOpening(FALSE)
			->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_ACCRUAL.\journal\JournalSetting::HASH_LETTER_RETAINED)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$eOperationReversal = $cOperation->first();
		$awaited = [];

		foreach($cOperation as $eOperation) {
			$awaited[] = $eOperation['accountLabel'].' '.$eOperation['amount'].' '.($eOperation['thirdParty']['id'] ?? '');
		}

		$nReversed = 0;

		foreach(\journal\Operation::model()
			->select(\journal\Operation::getSelection())
			->whereFinancialYear($this->getYear(2026))
			->whereDocument($document)
			->sort(['id' => SORT_ASC])
			->getCollection() as $eOperation) {

			$position = array_search($eOperation['accountLabel'].' '.$eOperation['amount'].' '.($eOperation['thirdParty']['id'] ?? ''), $awaited, TRUE);

			if($position !== FALSE) {
				unset($awaited[$position]);
				continue;
			}

			$eOperationNew = clone $eOperation;
			unset($eOperationNew['id']);

			$eOperationNew->merge([
				'type' => match($eOperation['type']) {
					\journal\Operation::DEBIT => \journal\Operation::CREDIT,
					\journal\Operation::CREDIT => \journal\Operation::DEBIT,
				},
				'number' => NULL,
				'validatedAt' => NULL,
				'operation' => new \journal\Operation(),
			]);

			foreach(['financialYear', 'hash', 'date', 'occurredAt', 'document', 'documentDate', 'journalCode'] as $property) {
				$eOperationNew[$property] = $eOperationReversal[$property];
			}

			// Sans build() : l'extourne que l'ouverture écrivait
			\journal\Operation::model()->insert($eOperationNew);
			$nReversed++;

		}

		$this->assertEquals([[], TRUE], [$awaited, $nReversed > 0], 'contrôle du décor : l\'ouverture n\'a extourné qu\'une partie des lignes de ce numéro, et aucune autre');

	}

}
?>
