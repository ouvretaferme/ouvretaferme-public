<?php
namespace proof;

/**
 * Une facture de décembre 2026, constatée à la clôture parce qu'elle restait due, puis payée en janvier 2027.
 * L'ouverture de 2027 contre-passe la constatation, et le paiement s'enregistre depuis le justificatif, une seule fois
 * (`WritingLib::getHashesReversed()`) :
 * - au compte de l'exploitant ou d'un salarié, avec et sans TVA, et pour un avoir, dans l'autre sens ;
 * - par la banque et la caisse, dont le panneau reprend les montants de la pièce ;
 * - à l'engagement, au compte du fournisseur, avec la TVA d'un bien et celle d'une prestation, et sans TVA ;
 * - en passant de la trésorerie à l'engagement, seulement pour une pièce constatée au 408.
 *
 * Tant que la constatation compte, la saisie reste refusée : avant l'ouverture, quand le journal des constatations y a été
 * décoché, quand 2026 est rouvert, et quand la clôture de 2027 l'a constatée à son tour. Au livre des recettes, la clôture ne
 * constate aucune dette et la saisie n'est pas proposée.
 *
 * Le paiement par un associé, sur un bien et une prestation, est éprouvé par `financialYear\ClosingInvoicePaidNextYear`.
 *
 * Le bouton se lit sur la fiche (`proof/proof:index`), et la saisie passe par `journal/operation:doCreate`.
 *
 * Lancement : dev/test package=proof file=WritingAccrued
 */
class WritingAccruedTest extends WritingOpenInvoiceFixtureTest {

	const DATE_INVOICE = '2026-12-20';
	const DATE_JANUARY = '2027-01-05';

	const GOODS = '602';
	const SERVICE = '6226';

	const OWNER = '108';
	const EMPLOYEE = '421';

	const REFUSED = ['Operation::proof.notWritable'];

	private \thirdParty\ThirdParty $eThirdPartySupplier;
	private \thirdParty\ThirdParty $eThirdPartyPayer;

	public function testPaidByEachPersonWithVat(): void {
		$this->playPersons(TRUE);
	}

	public function testPaidByEachPersonWithoutVat(): void {
		$this->playPersons(FALSE);
	}

	private function playPersons(bool $hasVat): void {

		$this->start(hasVat: $hasVat);

		$proofs = [
			self::OWNER => $this->depositInvoice($hasVat),
			self::EMPLOYEE => $this->depositInvoice($hasVat),
		];

		$this->close($proofs);

		foreach($proofs as $payer => $eProof) {
			$this->assertRefused($eProof, (string)$payer, $hasVat, 'avant l\'ouverture');
		}

		$this->open();

		foreach($proofs as $payer => $eProof) {

			$payer = (string)$payer;
			$hashes = $this->getHashes($eProof);

			$this->assertTrue($this->isOffered($eProof), $payer.' : la fiche propose la saisie');
			$this->assertEquals([], $this->write($eProof, $payer, $hasVat), $payer.' : la saisie passe');

			$this->assertEquals($this->getExpected($payer, $hasVat), $this->getLines($eProof, 2027), $payer.' : la charge, sa TVA et le payeur');
			$this->assertEquals([], array_diff($hashes, $this->getHashes($eProof)), $payer.' : le justificatif garde sa constatation');
			$this->assertEquals(2, count($this->getHashes($eProof)), $payer.' : et prend l\'écriture du paiement');

			$this->assertRefused($eProof, $payer, $hasVat, 'une fois saisie');

		}

		$this->assertEquals([0.0, 0.0], [$this->getBalance(2027, '6'), $this->getBalance(2027, '401')], 'la charge reste à 2026, et la dette est soldée');
		$this->assertEquals([$hasVat ? 40.0 : 0.0, 0.0, 0.0], [$this->getBalance(2027, '44566'), $this->getBalance(2027, '44586'), $this->getBalance(2027, '44589')], 'la TVA est déduite une fois, sans reste en attente');

	}

	/** La moitié payée compte pour la moitié de la charge et de la TVA. */
	public function testAPartialPaymentIsWrittenInProportion(): void {

		$this->start();
		$eProof = $this->depositInvoice(TRUE);
		$this->close([$eProof]);
		$this->open();

		$this->assertEquals([], $this->write($eProof, WritingLib::ASSOCIATE, TRUE, amount: 60.0), 'la saisie de la moitié passe');
		$this->assertEquals([
			'2027-01-05 44566 debit 10.00',
			'2027-01-05 455 credit 60.00',
			'2027-01-05 602 debit 50.00',
		], $this->getLines($eProof, 2027), 'la charge et la TVA de la moitié payée');

		$this->assertEquals([-50.0, 10.0], [$this->getBalance(2027, '6'), $this->getBalance(2027, '44566')], 'le reste n\'est pas payé');

	}

	/**
	 * Le lot n'écrit pas une pièce datée d'un exercice clos, constatée ou non : sa date se saisit pièce par pièce. Sa raison
	 * le dit, là où la constatation la faisait passer pour déjà écrite.
	 */
	public function testTheBatchLeavesItToItsOwnEntry(): void {

		$this->start();
		$eProof = $this->depositInvoice(TRUE);
		$eProofLeft = $this->depositInvoice(TRUE);

		$this->close([$eProof, $eProofLeft]);

		$ePattern = $this->createPattern();

		$check = function() use($eProof, $eProofLeft, $ePattern): array {

			$written = WritingBatchLib::write($this->getStructureNow(), [$eProof['id'], $eProofLeft['id']], $ePattern, self::EMPLOYEE, $this->eThirdPartyPayer);
			$this->assertEquals([], $written['written'], 'le lot n\'écrit rien');

			return [$written['ignored'][$eProof['id']]['reason'], $written['ignored'][$eProofLeft['id']]['reason']];

		};

		$this->assertEquals([WritingBatchLib::WRITTEN, WritingBatchLib::WRITTEN], $check(), 'avant l\'ouverture, déjà prises en compte');

		$this->open();
		$this->assertEquals([WritingBatchLib::CLOSED, WritingBatchLib::CLOSED], $check(), 'après l\'ouverture, leur date est à saisir');

		$this->assertEquals([], $this->write($eProof, self::EMPLOYEE, TRUE), 'la saisie de la première passe');
		$this->assertEquals([WritingBatchLib::WRITTEN, WritingBatchLib::CLOSED], $check(), 'seule la première est écrite');

	}

	/** Une saisie au journal, que seuls son numéro et son tiers relient à la pièce. */
	public function testWrittenAtTheJournalIsFoundByItsNumber(): void {

		$this->start();
		$eProof = $this->depositInvoice(TRUE);
		$this->close([$eProof]);
		$this->open();

		$this->assertTrue(WritingLib::getOperationByNumber(WritingLib::getProof($eProof['id']))->empty(), 'la constatation contre-passée n\'est pas l\'écriture de la pièce');

		$this->assertEquals([], $this->write($eProof, self::OWNER, TRUE, isFromProof: FALSE), 'la saisie au journal passe');

		$this->assertTrue(WritingLib::getOperationByNumber(WritingLib::getProof($eProof['id']))->notEmpty(), 'la saisie au journal est retrouvée');
		$this->assertFalse($this->isOffered($eProof), 'la fiche ne propose plus la saisie');

	}

	public function testPaidByTheBank(): void {

		$this->start();
		$eProof = $this->depositInvoice(TRUE);
		$this->close([$eProof]);

		$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'PRLV '.uniqid(), self::DATE_JANUARY);
		$this->assertTrue($this->attachCashflow($eProof, $eCashflow)->ok(), 'le justificatif se rapproche de l\'opération');

		$isWritten = fn() => WritingLib::getProofsByCashflows([$eCashflow['id']])[$eCashflow['id']][$eProof['id']]['written'];

		$this->assertTrue($isWritten(), 'avant l\'ouverture, la constatation compte');
		$this->open();
		$this->assertFalse($isWritten(), 'après l\'ouverture, le panneau reprend les montants de la pièce');

		$this->assertEquals([], $this->allocate($eCashflow), 'l\'attribution passe');

		$hash = \journal\OperationCashflow::model()->select(['operation' => ['hash']])->whereCashflow($eCashflow)->get()['operation']['hash'];

		$this->assertEquals($this->getExpected('512', TRUE), $this->getLinesByHash([$hash]), 'la charge, sa TVA et la banque');
		$this->assertFalse($this->isOffered($eProof), 'la fiche ne propose pas une seconde saisie');
		$this->assertEquals([0.0, 20.0], [$this->getBalance(2027, '6'), $this->getBalance(2027, '44566')], 'la charge reste à 2026, la TVA est déduite une fois');

	}

	/** Rapprochée de l'opération, la facture s'enregistre aussi depuis sa fiche, payée par elle. */
	public function testPaidByTheBankFromTheProof(): void {

		$this->start();
		$eProof = $this->depositInvoice(TRUE);
		$this->close([$eProof]);

		$eCashflow = $this->createPayment();
		$this->assertTrue($this->attachCashflow($eProof, $eCashflow)->ok(), 'le justificatif se rapproche de l\'opération');

		$this->assertRefused($eProof, WritingLib::CASHFLOW, TRUE, 'avant l\'ouverture');
		$this->open();

		$this->assertTrue($this->isOffered($eProof), 'la fiche propose la saisie');
		$this->assertEquals([], $this->write($eProof, WritingLib::CASHFLOW, TRUE), 'la saisie passe');
		$this->assertEquals([0.0, 20.0, -120.0], [$this->getBalance(2027, '6'), $this->getBalance(2027, '44566'), $this->getBalance(2027, '512')], 'la charge reste à 2026, la TVA est déduite une fois');
		$this->assertRefused($eProof, WritingLib::CASHFLOW, TRUE, 'une fois saisie');

	}

	/** À l'engagement, rapprochée de l'opération qui la règle, la facture reste à saisir au compte du fournisseur. */
	public function testAccrualReconciledWithTheBank(): void {

		$this->start(\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::ACCRUAL);
		$eProof = $this->depositInvoice(TRUE);
		$this->close([$eProof], isManual: TRUE);
		$this->assertTrue($this->attachCashflow($eProof, $this->createPayment())->ok(), 'le justificatif se rapproche de l\'opération');

		$this->assertFalse($this->isOffered($eProof), 'avant l\'ouverture, la fiche ne propose pas la saisie');
		$this->open();
		$this->assertTrue($this->isOffered($eProof), 'après l\'ouverture, elle la propose');

	}

	public function testPaidInCash(): void {

		$this->start();
		$eProof = $this->depositInvoice(TRUE);
		$this->close([$eProof]);

		$eCash = $this->createCashForProof($this->createRegisterOpen(500.0), \cash\Cash::BUY_MANUAL, 120.0);
		$this->assertTrue($this->attachCash($eProof, $eCash)->ok(), 'le justificatif se rattache à la ligne de caisse');

		$this->assertEquals([WritingLib::WRITTEN, NULL], $this->getCashWriting($eCash), 'avant l\'ouverture, rien n\'est repris');
		$this->open();

		[$fill, $rateKept] = $this->getCashWriting($eCash);
		$this->assertTrue($fill !== WritingLib::WRITTEN, 'après l\'ouverture, la pièce se reprend');
		$this->assertEquals(20.0, (float)$rateKept, 'avec son taux');
		$this->assertFalse($this->isOffered($eProof), 'la fiche ne propose pas une seconde saisie');

	}

	/** Un avoir dû au 31 décembre, remboursé en janvier à l'exploitant : les mêmes comptes, dans l'autre sens. */
	public function testCreditNote(): void {

		$this->start();
		$eProof = $this->depositInvoice(TRUE, nature: Proof::CREDIT_NOTE);
		$this->close([$eProof]);

		$this->assertEquals([
			'2026-12-31 401 debit 120.00',
			'2026-12-31 44586 credit 20.00',
			'2026-12-31 602 credit 100.00',
		], $this->getLines($eProof, 2026), 'la clôture constate l\'avoir, en moins de la charge et de la TVA');
		$this->assertRefused($eProof, self::OWNER, TRUE, 'avant l\'ouverture');

		$this->open();

		$this->assertEquals([
			'2027-01-01 401 credit 120.00',
			'2027-01-01 44586 debit 20.00',
			'2027-01-01 602 debit 100.00',
		], $this->getLinesReversed(), 'l\'ouverture contre-passe l\'avoir');
		$this->assertTrue($this->isOffered($eProof), 'la fiche propose la saisie');

		$proofWriting = WritingLib::prepareJournal(WritingLib::getProof($eProof['id']), $this->getYear(2027));
		$this->assertEquals([TRUE, [\journal\Operation::CREDIT]], [$proofWriting['credit'], array_values(array_unique($proofWriting['cOperationCharge']->getColumn('type')))], 'la saisie proposée met la charge au crédit');

		$this->assertEquals([], $this->write($eProof, self::OWNER, TRUE, isCredit: TRUE), 'la saisie passe');
		$this->assertEquals([
			'2027-01-05 108 debit 120.00',
			'2027-01-05 44566 credit 20.00',
			'2027-01-05 602 credit 100.00',
		], $this->getLines($eProof, 2027), 'la charge, sa TVA et le remboursement, à l\'inverse d\'une facture');
		$this->assertEquals([-100.0, 0.0, 0.0, 0.0, -20.0], [$this->getBalance(2026, '6'), $this->getBalance(2027, '6'), $this->getBalance(2027, '401'), $this->getBalance(2027, '44586'), $this->getBalance(2027, '44566')], 'la charge de 2026 est réduite une fois, l\'avoir est soldé, et la TVA est reprise une fois');
		$this->assertRefused($eProof, self::OWNER, TRUE, 'une fois saisi');

	}

	/** La taxe d'une facture n'est pas récupérée par une structure qui n'est pas redevable : elle reste dans la charge. */
	public function testInvoiceWithVatWhenNotLiable(): void {

		$this->start(hasVat: FALSE);
		$eProof = $this->depositInvoice(TRUE);
		$this->close([$eProof]);
		$this->open();

		$this->assertTrue($this->isOffered($eProof), 'la fiche propose la saisie');
		$this->assertEquals([], $this->write($eProof, self::OWNER, FALSE), 'la saisie passe');
		$this->assertEquals($this->getExpected(self::OWNER, FALSE), $this->getLines($eProof, 2027), 'la charge porte les 120 €');
		$this->assertEquals([120.0, 0.0, 0.0, 0.0], [$this->getBalance(2026, '6'), $this->getBalance(2027, '6'), $this->getBalance(2026, '445'), $this->getBalance(2027, '445')], 'la charge reste à 2026, sans TVA');
		$this->assertRefused($eProof, self::OWNER, FALSE, 'une fois saisie');

	}

	/** La TVA d'un fournisseur aux encaissements, un exploitant agricole par exemple, est déduite au paiement, comme les autres en trésorerie. */
	public function testSupplierWithVatOnPayment(): void {

		$this->start();
		$this->eThirdPartySupplier['hasSupplierVatOnPayment'] = TRUE;
		\thirdParty\ThirdPartyLib::update($this->eThirdPartySupplier, ['hasSupplierVatOnPayment']);

		$eProof = $this->depositInvoice(TRUE);
		$this->close([$eProof]);
		$this->assertEquals(0.0, $this->getBalance(2026, '44566'), 'rien n\'est déduit avant le paiement');
		$this->open();

		$this->assertEquals([], $this->write($eProof, self::OWNER, TRUE), 'la saisie passe');
		$this->assertEquals($this->getExpected(self::OWNER, TRUE), $this->getLines($eProof, 2027), 'la charge, et la TVA déduite au jour du paiement');
		$this->assertEquals([0.0, 0.0], [$this->getBalance(2027, '44586'), $this->getBalance(2027, '44589')], 'aucune TVA ne reste en attente');

	}

	public function testAccrualGoods(): void {
		$this->playAccrual(self::GOODS);
	}

	public function testAccrualService(): void {
		$this->playAccrual(self::SERVICE);
	}

	public function testAccrualWithoutVat(): void {
		$this->playAccrual(self::GOODS, FALSE);
	}

	private function playAccrual(string $charge, bool $hasVat = TRUE): void {

		$this->start(\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::ACCRUAL, $hasVat);
		$eProof = $this->depositInvoice($hasVat);
		$this->close([$eProof], $charge, isManual: TRUE, hasVat: $hasVat);
		$this->assertRefused($eProof, self::SUPPLIER, $hasVat, 'avant l\'ouverture', $charge);
		$this->open();

		$this->assertTrue($this->isOffered($eProof), 'la fiche propose la saisie');
		$this->assertEquals([], $this->write($eProof, self::SUPPLIER, $hasVat, $charge), 'la saisie passe');

		$this->assertEquals([0.0, -120.0, $hasVat ? 20.0 : 0.0], [$this->getBalance(2027, '6'), $this->getBalance(2027, '401'), $this->getBalance(2027, '445')], 'la charge reste à 2026, la dette attend son règlement, et la TVA est comptée une fois');

		$eProofTwin = $this->depositInvoice($hasVat);
		$this->assertEquals([], $this->write($eProofTwin, self::SUPPLIER, $hasVat, $charge), 'une facture sans constatation se saisit');
		$this->assertEquals($this->getLines($eProofTwin, 2027), $this->getLines($eProof, 2027), 'aux mêmes comptes, TVA comprise');
		$this->assertRefused($eProof, self::SUPPLIER, $hasVat, 'une fois saisie', $charge);

	}

	/** La dette au 401 n'est pas contre-passée : charge et TVA sont déjà dans les comptes. */
	public function testFromCashToAccrualTheDebtStillCounts(): void {

		$this->start(\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL);
		$eProof = $this->depositInvoice(TRUE);
		$eProofUnknown = $this->depositInvoice(TRUE, hasThirdParty: FALSE);
		$this->close([$eProof, $eProofUnknown]);
		$this->open();

		$this->assertEquals([-120.0, 0.0], [$this->getBalance(2027, '401'), $this->getBalance(2027, '408')], 'seule la dette au 408 est contre-passée');
		$this->assertRefused($eProof, self::OWNER, TRUE, 'dette au 401');

		$this->assertTrue($this->isOffered($eProofUnknown), 'constatée au 408, la pièce se saisit');
		$this->assertEquals([], $this->write($eProofUnknown, self::OWNER, TRUE), 'la saisie passe');
		$this->assertEquals(0.0, $this->getBalance(2027, '6'), 'la charge reste à 2026');
		$this->assertFalse($this->isOffered($eProofUnknown), 'une seule fois');

	}

	public function testReversalLeftOutAtTheOpening(): void {

		$this->start();
		$eProof = $this->depositInvoice(TRUE);
		$this->close([$eProof]);
		$this->open(isReversed: FALSE);

		$this->assertEquals(-120.0, $this->getBalance(2027, '401'), 'la dette n\'est pas contre-passée');
		$this->assertRefused($eProof, self::OWNER, TRUE, 'journal décoché');

	}

	public function testReopenedThenClosedAgain(): void {

		$this->start();
		$eProof = $this->depositInvoice(TRUE);
		$this->close([$eProof]);
		$this->open();

		// Par le modèle : l'écran ne rouvre pas un exercice dont le suivant est ouvert (FinancialYear::getReOpenLock())
		$setStatus = function(string $status): void {
			\financialYear\FinancialYear::model()->update($this->getYear(2026), ['status' => $status]);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);
		};

		$setStatus(\financialYear\FinancialYear::OPEN);
		$this->assertRefused($eProof, self::OWNER, TRUE, '2026 rouvert');

		$setStatus(\financialYear\FinancialYear::CLOSE);
		$this->assertTrue($this->isOffered($eProof), 'la fiche propose la saisie');
		$this->assertEquals([], $this->write($eProof, self::OWNER, TRUE), 'la saisie passe');

	}

	/**
	 * Toujours due à la clôture de 2027, la facture y est constatée une seconde fois. La première constatation est
	 * contre-passée, la seconde ne l'est qu'à l'ouverture de 2028.
	 */
	public function testTheSecondClosingCountsUntilTheNextOpening(): void {

		$this->start();
		$eProof = $this->depositInvoice(TRUE);
		$this->close([$eProof]);
		$this->open();
		$this->assertTrue($this->isOffered($eProof), '2027 ouvert, constatée une fois : la fiche propose la saisie');

		$eFinancialYear = $this->getYear(2027);
		$eFinancialYearNext = $this->getYear(2027);
		unset($eFinancialYearNext['id']);
		$eFinancialYearNext->merge([
			'startDate' => '2028-01-01',
			'endDate' => '2028-12-31',
			'openDate' => NULL,
			'closeDate' => NULL,
			'hasOpeningBalance' => FALSE,
		]);

		// Sans build() : l'exercice du décor suit 2027 avec les mêmes réglages, que le formulaire demanderait de nouveau
		\financialYear\FinancialYear::model()->insert($eFinancialYearNext);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);
		$this->setClock('2028-02-15 10:00:00');

		$this->assertEquals([], $this->run('financialYear/index', 'doWriteReconciliationEntry', [
			'id' => (string)$eFinancialYear['id'],
			'checkKey' => \financialYear\ReconciliationLib::CHECK_ACCRUAL,
			'reference' => '',
		] + $this->getInputProposed([$eProof], self::GOODS, 2027)), 'la seconde constatation est enregistrée');
		$this->assertEquals(2, count($this->getHashes($eProof)), 'le justificatif est rattaché à ses deux constatations');

		$this->assertRefused($eProof, self::OWNER, TRUE, 'constatée en 2027');

		// Par le modèle : la clôture de 2027 demande des contrôles que ce cas n'éprouve pas
		\financialYear\FinancialYear::model()->update($eFinancialYear, ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => '2028-02-15']);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->assertTrue(WritingLib::getProof($eProof['id'])['written'], '2028 pas encore ouvert : la seconde constatation compte');
		$this->assertFalse($this->isOffered($eProof), '2028 pas encore ouvert : la fiche ne propose pas la saisie');

		$this->open(year: 2028);
		$this->assertFalse(WritingLib::getProof($eProof['id'])['written'], '2028 ouvert : le paiement reste à écrire');
		$this->assertTrue($this->isOffered($eProof), '2028 ouvert : la fiche propose la saisie');
		$this->assertEquals([100.0, 0.0, -100.0], [$this->getBalance(2026, '6'), $this->getBalance(2027, '6'), $this->getBalance(2028, '6')], 'la charge reste à 2026, et l\'extourne de 2028 attend le paiement');

	}

	/** Au livre des recettes, la clôture ne constate aucune dette, et une facture d'achat n'ouvre pas cette saisie. */
	public function testCashReceipts(): void {

		$this->start();
		$eProof = $this->depositInvoice(TRUE);
		$this->assertTrue($this->isOffered($eProof), 'en comptabilité complète, la fiche propose la saisie');

		\financialYear\FinancialYear::model()
			->whereId('IN', [$this->getYear(2026)['id'], $this->getYear(2027)['id']])
			->update(['accountingMode' => \financialYear\FinancialYear::CASH_RECEIPTS]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$eFinancialYear = $this->getYear(2026);
		$eStructure = \structure\StructureLib::getById($this->eStructure['id']);

		$this->assertEquals([], \financialYear\ClosingAccrualLib::getCandidates($eStructure, $eFinancialYear, \account\AccountLib::deferred($eStructure, $eFinancialYear)), 'la clôture ne propose aucune dette');
		$this->assertRefused($eProof, self::OWNER, TRUE, 'au livre des recettes');

	}

	/** La lecture d'une pièce qui n'est pas écrite reste la même, et celle d'une pièce écrite cherche sa constatation, une requête de plus. */
	public function testNoQueryWithoutAccrual(): void {

		$this->start();
		$eProof = $this->depositInvoice(TRUE);

		$this->assertEquals(2, $this->countQueries(fn() => WritingLib::getProof($eProof['id'])), 'la lecture d\'une pièce qui n\'est pas écrite');

		$this->assertEquals([], $this->write($eProof, self::OWNER, TRUE), 'la saisie passe');
		$this->assertEquals(3, $this->countQueries(fn() => WritingLib::getProof($eProof['id'])), 'celle d\'une pièce écrite cherche une constatation');

	}

	private function getExpected(string $account, bool $hasVat): array {

		$lines = array_values(array_filter([
			$hasVat ? self::DATE_JANUARY.' 44566 debit 20.00' : NULL,
			self::DATE_JANUARY.' '.$account.' credit 120.00',
			self::DATE_JANUARY.' 602 debit '.($hasVat ? '100.00' : '120.00'),
		]));

		sort($lines);

		return $lines;

	}

	/** Ni bouton sur la fiche, ni saisie postée, ni écriture. */
	private function assertRefused(Proof $eProof, string $payer, bool $hasVat, string $message, string $charge = self::GOODS): void {

		$before = \journal\Operation::model()->count();

		$this->assertFalse($this->isOffered($eProof), $message.' : la fiche ne propose pas la saisie');
		$this->assertEquals(self::REFUSED, $this->write($eProof, $payer, $hasVat, $charge, isRefused: TRUE), $message.' : la saisie est refusée');
		$this->assertEquals($before, \journal\Operation::model()->count(), $message.' : rien n\'est écrit');

	}

	private function start(string $accountingType = \financialYear\FinancialYear::CASH, string $accountingTypeNext = \financialYear\FinancialYear::CASH, bool $hasVat = TRUE): void {

		$this->setClock('2027-02-15 10:00:00');
		$this->connectAuthor();

		if($this->assertDecorPresent(\journal\Operation::model()->count() === 0, 'le journal du décor est vide') === FALSE) {
			throw new \Exception('le journal de F1 porte des écritures');
		}

		foreach([2026 => $accountingType, 2027 => $accountingTypeNext] as $year => $type) {

			// Sans FinancialYearLib : ni la tenue ni la forme ne sont l'objet de ces cas. Une forme qui ne tranche pas
			// propose à la fois l'exploitant et un associé (WithoutProofLib::getKind())
			\financialYear\FinancialYear::model()->update($this->getYear($year), [
				'accountingMode' => \financialYear\FinancialYear::ACCOUNTING,
				'accountingType' => $type,
				'legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_AUTRE,
			]);

		}

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);
		$this->setStructureHasVat($hasVat);

		$this->eThirdPartySupplier = $this->createThirdPartyByName('Fournisseur '.uniqid());
		$this->eThirdPartyPayer = $this->createThirdPartyByName('Payeur '.uniqid());

	}

	private function getYear(int $year): \financialYear\FinancialYear {
		return \financialYear\FinancialYear::model()->select(\financialYear\FinancialYear::getSelection())->whereStartDate($year.'-01-01')->get();
	}

	private function getStructureNow(): \structure\Structure {

		$eStructure = $this->getStructureFull();
		$eStructure['eFinancialYear'] = $this->getYear(2027);

		return $eStructure;

	}

	private function depositInvoice(bool $hasVat, bool $hasThirdParty = TRUE, string $nature = Proof::INVOICE): Proof {

		// Un avoir se lit en négatif
		$sign = ($nature === Proof::CREDIT_NOTE) ? -1 : 1;

		$eProof = $this->depositOk();
		$eProof['reading'] = Proof::READ;
		$eProof['nature'] = $nature;
		$eProof['direction'] = Proof::IN;
		$eProof['number'] = 'F-'.uniqid();
		$eProof['date'] = self::DATE_INVOICE;
		$eProof['amount'] = $sign * 120.0;
		$eProof['vatByRate'] = $hasVat ? [['rate' => 20, 'base' => $sign * 100.0, 'amount' => $sign * 20.0]] : [];
		$eProof['currency'] = 'EUR';
		$eProof['thirdParty'] = $hasThirdParty ? $this->eThirdPartySupplier : new \thirdParty\ThirdParty();

		// Sans build() : ce que la lecture écrit (ReadLib::write())
		ProofLib::update($eProof, ['reading', 'nature', 'direction', 'number', 'date', 'amount', 'vatByRate', 'currency', 'thirdParty']);

		return $eProof;

	}

	/**
	 * Les factures constatées à ce compte de charge, puis la clôture de 2026. En trésorerie, elles sont proposées, et la
	 * clôture leur rattache leur justificatif. À l'engagement (`$isManual`), elles sont saisies à la main, et la
	 * structure les rattache.
	 */
	private function close(array $proofs, string $charge = self::GOODS, bool $isManual = FALSE, bool $hasVat = TRUE): void {

		$eFinancialYear = $this->getYear(2026);

		$this->assertEquals([], $this->run('financialYear/index', 'doWriteReconciliationEntry', [
			'id' => (string)$eFinancialYear['id'],
			'checkKey' => \financialYear\ReconciliationLib::CHECK_ACCRUAL,
			'reference' => '',
		] + ($isManual ? $this->getInputManual($proofs, $charge, $hasVat) : $this->getInputProposed($proofs, $charge))), 'la constatation est enregistrée');

		if($isManual) {

			$hash = \journal\Operation::model()->whereFinancialYear($eFinancialYear)->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_ACCRUAL)->getValue('hash');

			foreach($proofs as $eProof) {
				$this->assertTrue($this->attachOperation($eProof, $hash)->ok(), 'le justificatif se rattache à la constatation');
			}

		}

		$this->assertEquals([], $this->run('financialYear/index', 'doClose', ['id' => (string)$eFinancialYear['id']]), 'la clôture de 2026 passe');
		$this->assertTrue($this->getYear(2026)->isClosed(), '2026 est clos');

		foreach($proofs as $eProof) {
			$this->assertEquals([\journal\JournalSetting::HASH_LETTER_ACCRUAL], array_map(fn(string $hash) => substr($hash, -1), $this->getHashes($eProof)), 'le justificatif est rattaché à sa seule constatation');
		}

	}

	/** Les factures dues que la clôture en trésorerie propose, toutes retenues. */
	private function getInputProposed(array $proofs, string $charge, int $year = 2026): array {

		$eFinancialYear = $this->getYear($year);
		$eStructure = \structure\StructureLib::getById($this->eStructure['id']);

		$candidates = array_filter(
			\financialYear\ClosingAccrualLib::getCandidates($eStructure, $eFinancialYear, \account\AccountLib::deferred($eStructure, $eFinancialYear)),
			fn(array $candidate) => $candidate['source'] === \financialYear\ClosingAccrualLib::SOURCE_PROOF
		);

		$ids = array_column($candidates, 'id');
		$expected = array_values(array_map(fn(Proof $eProof) => $eProof['id'], $proofs));
		sort($ids);
		sort($expected);

		$this->assertEquals($expected, $ids, 'la clôture propose les factures dues');

		$keys = array_column($candidates, 'key');

		return ['candidate' => $keys, 'accountNumber' => array_fill_keys($keys, $charge)];

	}

	private function getInputManual(array $proofs, string $charge, bool $hasVat): array {

		$input = [];

		foreach(array_values($proofs) as $index => $eProof) {
			$input['manual'][$index] = '1';
			$input['family'][$index] = \financialYear\ClosingAccrualLib::FAMILY_SUPPLIER;
			$input['thirdParty'][$index] = (string)$this->eThirdPartySupplier['id'];
			$input['document'][$index] = $eProof['number'];
			$input['accountNumber'][$index] = $charge;
			$input['amount'][$index] = $hasVat ? '100' : '120';
			$input['vat'][$index] = $hasVat ? '20' : '0';
		}

		return $input;

	}

	private function open(bool $isReversed = TRUE, int $year = 2027): void {

		$this->assertEquals([], $this->run('financialYear/index', 'doOpen', [
			'id' => (string)$this->getYear($year)['id'],
			'journalCode' => $isReversed ? [(string)\journal\JournalCodeLib::askReversable()['id']] : [],
		]), 'l\'ouverture de '.$year.' passe');
		$this->assertTrue($this->getYear($year)['openDate'] !== NULL, $year.' est ouvert');

	}

	private function run(string $page, string $action, array $input, bool $isRefused = FALSE): array {

		$result = $isRefused ?
			$this->runPageRolledBack($action, 'POST', $input, $page) :
			$this->runPage($action, 'POST', $input, $page);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		if($result instanceof \RedirectAction or $result instanceof \ReloadAction) {
			return [];
		}

		return $this->getFails($result) ?: [get_class($result)];

	}

	/** « Créer les écritures comptables » est-il sur la fiche ? */
	private function isOffered(Proof $eProof): bool {

		$action = $this->runPage('index', 'GET', ['id' => (string)$eProof['id']], 'proof/proof');

		if(($action instanceof \ViewAction) === FALSE) {
			throw new \Exception('la fiche ne s\'ouvre pas : '.get_class($action));
		}

		$eProofShown = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->e;

		return isset(new ProofUi()->getGestures($eProofShown, FALSE, 'proof')['writing']);

	}

	private function write(Proof $eProof, string $payer, bool $hasVat, string $charge = self::GOODS, float $amount = 120.0, bool $isFromProof = TRUE, bool $isCredit = FALSE, bool $isRefused = FALSE): array {

		$isSupplier = ($payer === self::SUPPLIER);
		$isAssociate = ($payer === WritingLib::ASSOCIATE);
		$accountLabel = $isSupplier ? $this->eThirdPartySupplier->getSupplierAccountLabel() : \account\AccountLabelLib::pad($payer);
		$excludingVat = $hasVat ? round($amount / 1.2, 2) : $amount;

		$input = [
			'proof' => (string)$eProof['id'],
			'paidBy' => $payer,
			'financialYear' => (string)$this->getYear(2027)['id'],
			'journalCode' => (string)$this->getJournalCode(-1.0)['id'],
			'date' => [self::DATE_JANUARY, self::DATE_JANUARY],
			'accountNumber' => $isAssociate ? [1 => $charge] : [$payer, $charge],
			'accountLabel' => $isAssociate ? [1 => \account\AccountLabelLib::pad($charge)] : [$accountLabel, \account\AccountLabelLib::pad($charge)],
			'description' => ['Facture', 'Facture'],
			'document' => [$eProof['number'], $eProof['number']],
			'thirdParty' => [
				0 => match($payer) {
					self::EMPLOYEE => (string)$this->eThirdPartyPayer['id'],
					self::SUPPLIER => (string)$this->eThirdPartySupplier['id'],
					default => '',
				},
				1 => $eProof['thirdParty']->empty() ? '' : (string)$eProof['thirdParty']['id'],
			],
			'type' => $isCredit ? [\journal\Operation::DEBIT, \journal\Operation::CREDIT] : [\journal\Operation::CREDIT, \journal\Operation::DEBIT],
			'amount' => [(string)$amount, (string)$excludingVat],
			'vatRate' => ['0', $hasVat ? '20' : '0'],
			'vatValue' => ['0', $hasVat ? (string)round($amount - $excludingVat, 2) : '0'],
			'vatRule' => [NULL, \journal\Operation::VAT_STD],
		];

		if($isAssociate) {
			$input['paidAt'] = self::DATE_JANUARY;
			$input['associate'] = [(string)$this->eThirdPartyPayer['id']];
		}

		// La banque vient de l'opération : la grille ne porte que la charge
		if($payer === WritingLib::CASHFLOW) {
			foreach(['date', 'accountNumber', 'accountLabel', 'description', 'document', 'thirdParty', 'type', 'amount', 'vatRate', 'vatValue', 'vatRule'] as $property) {
				$input[$property] = [$input[$property][1]];
			}
		}

		if($isFromProof === FALSE) {
			unset($input['proof'], $input['paidBy']);
		}

		return $this->run('journal/operation', 'doCreate', $input, $isRefused);

	}

	/** Le prélèvement de janvier, au tiers et au moyen de paiement reconnus. */
	private function createPayment(): \bank\Cashflow {

		$eCashflow = $this->createSuggested(\bank\Cashflow::DEBIT, 120.0, $this->eThirdPartySupplier);
		\bank\Cashflow::model()->update($eCashflow, ['date' => self::DATE_JANUARY]);

		return \bank\CashflowLib::getById($eCashflow['id']);

	}

	private function allocate(\bank\Cashflow $eCashflow): array {

		return $this->run('bank/cashflow', 'doAllocate', [
			'id' => (string)$eCashflow['id'],
			'financialYear' => (string)$this->getYear(2027)['id'],
			'journalCode' => (string)$this->getJournalCode(-1.0)['id'],
			'paymentMethod' => (string)$this->getMethod()['id'],
			'paymentDate' => $eCashflow['date'],
			'accountNumber' => [self::GOODS],
			'accountLabel' => [\account\AccountLabelLib::pad(self::GOODS)],
			'thirdParty' => [(string)$this->eThirdPartySupplier['id']],
			'date' => [$eCashflow['date']],
			'description' => ['Facture'],
			'document' => [''],
			'type' => [\journal\Operation::DEBIT],
			'amount' => ['100'],
			'vatRate' => ['20'],
			'vatValue' => ['20'],
			'vatRule' => [\journal\Operation::VAT_STD],
		]);

	}

	private function getCashWriting(\cash\Cash $eCash): array {

		$proofWriting = WritingLib::prepareCash($eCash, TRUE);

		return [$proofWriting['fill'], $proofWriting['rateKept']];

	}

	private function createPattern(): \journal\Pattern {

		$fw = new \FailWatch();

		$ePattern = new \journal\Pattern();
		$ePattern->build(\journal\PatternLib::getPropertiesCreate('fromOperations'), [
			'name' => 'Trame du décor '.uniqid(),
			'privateShare' => NULL,
			'privateAccountNumber' => NULL,
			'privateAccountLabel' => NULL,
			'accountNumber' => [self::GOODS],
			'accountLabel' => [\account\AccountLabelLib::pad(self::GOODS)],
			'description' => [NULL],
			'type' => [\journal\Operation::DEBIT],
			'amountMode' => [\journal\PatternLine::FULL],
			'amountValue' => [NULL],
			'amountFixed' => [NULL],
			'vatRate' => ['20'],
			'vatCoefficient' => ['100'],
			'vatRule' => [\journal\PatternLine::VAT_STD],
			'lineId' => [''],
		]);

		$this->assertEquals([], array_column($fw->get(), 1), 'la trame du décor est acceptée');

		\journal\PatternLib::create($ePattern);

		return \journal\PatternLib::getById($ePattern['id']);

	}

	/** @return list<string> Les groupes d'écritures qui portent le justificatif */
	private function getHashes(Proof $eProof): array {
		return array_values(array_unique(Operation::model()->whereProof($eProof)->sort(['id' => SORT_ASC])->getColumn('hash')));
	}

	/** Les lignes des écritures du justificatif dans l'exercice : date, compte, sens et montant. */
	private function getLines(Proof $eProof, int $year): array {
		return $this->getLinesByHash($this->getHashes($eProof), $year);
	}

	/** Les lignes que l'ouverture de 2027 a contre-passées. */
	private function getLinesReversed(): array {

		return $this->getLinesByHash(array_values(array_unique(\journal\Operation::model()
			->whereFinancialYear($this->getYear(2027))
			->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_ACCRUAL.\journal\JournalSetting::HASH_LETTER_RETAINED)
			->getColumn('hash'))));

	}

	private function getLinesByHash(array $hashes, int $year = 2027): array {

		$lines = array_values(\journal\Operation::model()
			->select(['date', 'accountLabel', 'type', 'amount'])
			->whereHash('IN', $hashes)
			->whereFinancialYear($this->getYear($year))
			->getCollection()
			->makeArray(function(\journal\Operation $eOperation) {

				$account = rtrim($eOperation['accountLabel'], '0');

				foreach(['401', '455'] as $class) {
					if(str_starts_with($account, $class)) {
						$account = $class;
					}
				}

				return $eOperation['date'].' '.$account.' '.$eOperation['type'].' '.number_format($eOperation['amount'], 2, '.', '');

			}));

		sort($lines);

		return $lines;

	}

	/** Le solde des comptes de l'exercice, à-nouveaux compris, débit positif. */
	private function getBalance(int $year, string $class): float {

		$balance = 0.0;

		foreach(\journal\Operation::model()->select(['type', 'amount'])->whereFinancialYear($this->getYear($year))->whereAccountLabel('LIKE', $class.'%')->getCollection() as $eOperation) {
			$balance += ($eOperation['type'] === \journal\Operation::DEBIT) ? $eOperation['amount'] : -$eOperation['amount'];
		}

		return round($balance, 2);

	}

}
?>
