<?php
namespace preaccounting;

/**
 * Le règlement dont une écriture enregistre déjà l'opération bancaire (`CashflowEntryLib`) : une facture réglée par un
 * virement rapproché, puis la pièce d'un FEC repris, ou une saisie, rattachée à ce virement. L'import ne réécrit pas la
 * banque, la synthèse ne compte pas le règlement, et la clôture le montre tant que la vente ou l'achat manque peut-être.
 *
 * Chaque cas pose la tenue et l'assujettissement dont il a besoin sur l'exercice 2026 de F5. La pièce du FEC se rattache
 * par `FecAttachLib::attach()`, comme à la fin d'un import ; l'import, la dissociation et la suppression passent par leur
 * page. Sur une seule connexion, testEntryAttachedMeanwhile() prouve que la garde relit avant d'écrire, pas qu'elle
 * attend le verrou.
 *
 * Lancement : dev/test package=preaccounting file=CashflowEntry
 */
class CashflowEntryTest extends FecFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	const AUTHOR = 'decor.f5.admin@example.org';

	// Ni à l'écran du mois, ni à la clôture
	private const HIDDEN = 'absent';

	// Une ligne à l'écran du mois et à la clôture
	private const TO_CHECK = 'à vérifier';

	private const ITEMS_VAT = [[120.00, 20.0]];
	private const ITEMS_NO_VAT = [[120.00, 0.0]];

	// Ce que la ligne d'un règlement à importer dit de ses écritures à venir
	private const ROW_ADVANCE = 'entre en acompte au compte';
	private const ROW_GAP = 'Écart de';
	private const ROW_TO_IMPORT = [self::ROW_ADVANCE, self::ROW_GAP];

	/** L'argent est écrit par la pièce du FEC : en trésorerie et au livre, le règlement n'écrit plus rien, son voisin si. */
	public function testPaymentIsNotImportedAcrossRegimes(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.', '.($hasVat ? 'assujettie' : 'non assujettie').' : ';

			$this->setTenue($accountingMode, \financialYear\FinancialYear::CASH, $hasVat);

			[$ePayment, $eCashflow] = $this->createPaymentReconciled($hasVat);
			[$ePaymentOther] = $this->createPaymentReconciled($hasVat);

			$this->assertEquals(NULL, $this->readPayment($ePayment)['ignoredReason'], $label.'sans pièce, il est à importer');

			$todo = $this->countTodo();

			$cOperation = $this->attachFec($eCashflow, '411', 120.00, $this->createThirdParty());

			$this->assertEquals(ImportLib::IGNORED_ALREADY_ENTERED, $this->readPayment($ePayment)['ignoredReason'], $label.'l\'écran l\'écarte');
			$this->assertEquals(NULL, $this->readPayment($ePaymentOther)['ignoredReason'], $label.'son voisin reste à importer');
			$this->assertEquals($todo - 1, $this->countTodo(), $label.'la synthèse en compte un de moins');

			$this->importSales($ePayment['paidAt']);

			$this->assertEquals(NULL, $this->getHash($ePayment), $label.'l\'import ne l\'écrit pas');
			$this->assertDiffer(NULL, $this->getHash($ePaymentOther), $label.'l\'import écrit son voisin');
			$this->assertFalse(ResumeLib::hasImportablePayments($this->getStructureAccounting(), $this->getFinancialYear()), $label.'la banque ne propose plus d\'importer');
			$this->assertEquals([$cOperation->first()['hash']], $this->getLinkedHashes($eCashflow), $label.'l\'opération bancaire garde sa seule pièce');

		});

	}

	/** Une pièce du FEC qui porte la banque et la vente, comme un cabinet tient la trésorerie : la vente est déjà enregistrée, rien n'est à vérifier. */
	public function testEntryOfTheSaleItself(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.', '.($hasVat ? 'assujettie' : 'non assujettie').' : ';

			$this->setTenue($accountingMode, \financialYear\FinancialYear::CASH, $hasVat);

			[$ePayment, $eCashflow] = $this->createPaymentReconciled($hasVat);

			$todo = $this->countTodo();

			$this->attachFecEntry($eCashflow, $this->createEntry(\journal\JournalSetting::HASH_LETTER_FEC_IMPORT, array_merge([
				[\journal\Operation::DEBIT, \account\AccountSetting::BANK_ACCOUNT_CLASS, 120.00],
			], $hasVat ? [
				[\journal\Operation::CREDIT, self::ACCOUNT_SALE, 100.00],
				[\journal\Operation::CREDIT, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, 20.00],
			] : [
				[\journal\Operation::CREDIT, self::ACCOUNT_SALE, 120.00],
			])));

			$this->assertEquals(self::HIDDEN, $this->getState($ePayment), $label.'la vente est dans la pièce, l\'écran et la clôture ne montrent rien');
			$this->assertEquals($todo - 1, $this->countTodo(), $label.'la synthèse ne le compte plus');

			$this->importSales($ePayment['paidAt']);

			$this->assertEquals(NULL, $this->getHash($ePayment), $label.'l\'import ne l\'écrit pas');

		});

	}

	/** Le compte du client dit s'il faut vérifier : soldé, il ne demande rien ; créditeur ou sans tiers, si. */
	public function testBalanceOfTheThirdParty(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, TRUE);

		$eThirdPartySettled = $this->createThirdParty();
		$this->createFecSale($eThirdPartySettled, 120.00);

		$eThirdPartyDebtor = $this->createThirdParty();
		$this->createFecSale($eThirdPartyDebtor, 200.00);

		$eThirdPartyPartial = $this->createThirdParty();
		$this->createFecSale($eThirdPartyPartial, 119.99);

		foreach([
			['client soldé', $eThirdPartySettled, self::HIDDEN],
			['client débiteur', $eThirdPartyDebtor, self::HIDDEN],
			['client créditeur d\'un centime', $eThirdPartyPartial, self::TO_CHECK],
			['client créditeur', $this->createThirdParty(), self::TO_CHECK],
			['pièce sans tiers', new \thirdParty\ThirdParty(), self::TO_CHECK],
		] as [$label, $eThirdParty, $expected]) {

			[$ePayment, $eCashflow] = $this->createPaymentReconciled(TRUE);
			$this->attachFec($eCashflow, '411', 120.00, $eThirdParty);

			$this->assertEquals($expected, $this->getState($ePayment), $label);

		}

	}

	/** Deux règlements d'un même client dont une seule vente est enregistrée : le compte ne dit pas laquelle manque, les deux sont à vérifier. */
	public function testTwoPaymentsOneSaleEntered(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, TRUE);

		$eThirdParty = $this->createThirdParty();
		$this->createFecSale($eThirdParty, 120.00);

		[$ePaymentFirst, $eCashflowFirst] = $this->createPaymentReconciled(TRUE);
		[$ePaymentSecond, $eCashflowSecond] = $this->createPaymentReconciled(TRUE);

		$this->attachFec($eCashflowFirst, '411', 120.00, $eThirdParty);
		$this->assertFalse($this->isShownAtClosing($ePaymentFirst), 'une vente, un règlement : rien à vérifier');

		$this->attachFec($eCashflowSecond, '411', 120.00, $eThirdParty);

		$this->assertTrue($this->isShownAtClosing($ePaymentFirst), 'le premier est à vérifier');
		$this->assertTrue($this->isShownAtClosing($ePaymentSecond), 'le second aussi');

		// Le FEC suivant apporte la vente qui manquait
		$this->createFecSale($eThirdParty, 120.00);

		$this->assertFalse($this->isShownAtClosing($ePaymentFirst), 'la vente arrivée, le premier n\'est plus à vérifier');
		$this->assertFalse($this->isShownAtClosing($ePaymentSecond), 'ni le second');
		$this->assertEquals(self::HIDDEN, $this->getState($ePaymentSecond), 'l\'import ne le propose pas');

	}

	/** Un chèque encaissé suit le compte des chèques ; la vente d'un versement d'espèces est à la caisse, et se vérifie toujours. */
	public function testCheckAndCash(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, TRUE);

		$this->openAccount(\account\AccountSetting::CHECK_TO_COLLECT_CLASS, 'Chèques à encaisser');

		[$ePaymentCheck, $eCashflowCheck] = $this->createPaymentReconciled(TRUE);
		$this->attachFec($eCashflowCheck, \account\AccountSetting::CHECK_TO_COLLECT_CLASS, 120.00);

		$this->assertEquals(self::TO_CHECK, $this->getState($ePaymentCheck), 'le chèque encaissé sans sa remise est à vérifier');

		// Le chèque reçu contre la vente
		$this->createEntry(\journal\JournalSetting::HASH_LETTER_FEC_IMPORT, [
			[\journal\Operation::DEBIT, \account\AccountSetting::CHECK_TO_COLLECT_CLASS, 120.00],
			[\journal\Operation::CREDIT, self::ACCOUNT_SALE, 120.00],
		]);

		$this->assertEquals(self::HIDDEN, $this->getState($ePaymentCheck), 'le compte des chèques soldé, il n\'y a plus rien à vérifier');

		[$ePaymentCash, $eCashflowCash] = $this->createPaymentReconciled(TRUE);
		$this->attachFec($eCashflowCash, '531', 120.00);

		$this->assertEquals(self::TO_CHECK, $this->getState($ePaymentCash), 'le versement d\'espèces est à vérifier');

	}

	/** L'achat au compte du fournisseur suit la même règle que la vente. */
	public function testPurchase(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, TRUE);

		$eThirdParty = $this->createThirdParty();

		[$ePayment, $eCashflow] = $this->createPurchaseReconciled();

		$this->assertEquals(NULL, $this->readPayment($ePayment)['ignoredReason'], 'sans pièce, l\'achat est à importer');

		$this->attachFec($eCashflow, '401', -120.00, $eThirdParty);

		$this->assertEquals(self::TO_CHECK, $this->getState($ePayment), 'le fournisseur débiteur est à vérifier');

		$this->executePageAction('preaccounting/purchase:doImport', ['from' => $this->getMonth($ePayment['paidAt'])]);

		$this->assertEquals(NULL, $this->getHash($ePayment), 'l\'import ne l\'écrit pas');

		$this->createEntry(\journal\JournalSetting::HASH_LETTER_FEC_IMPORT, [
			[\journal\Operation::DEBIT, self::ACCOUNT_PURCHASE, 100.00],
			[\journal\Operation::DEBIT, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, 20.00],
			[\journal\Operation::CREDIT, '401', 120.00],
		], $eThirdParty);

		$this->assertEquals(self::HIDDEN, $this->getState($ePayment), 'l\'achat enregistré, il n\'est plus à vérifier');

		[$ePaymentDouble, $eCashflowDouble] = $this->createPurchaseReconciled();

		$this->executePageAction('preaccounting/purchase:doImport', ['from' => $this->getMonth($ePaymentDouble['paidAt'])]);
		$this->link($eCashflowDouble, $this->createFecBank('401', -120.00, $eThirdParty));

		$this->assertEquals(\ReloadAction::class, $this->executePageAction('journal/operation:doDelete', ['id' => $this->getOperation((string)$this->getHash($ePaymentDouble))['id']]), 'l\'achat compté deux fois, son écriture importée se supprime');
		$this->assertEquals(\bank\Cashflow::ALLOCATED, \bank\CashflowLib::getById($eCashflowDouble['id'])['status'], 'l\'autre écriture enregistre l\'opération en entier, elle reste affectée');

	}

	/** Une pièce qui n'enregistre que le reste de l'opération laisse son règlement à importer ; une pièce entière, ou qui dépasse le reste, écarte les siens ; l'écriture d'un règlement n'écarte pas son voisin. */
	public function testPartialEntry(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, TRUE);

		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC');
		$ePayment = $this->reconcile($eCashflow, 50.00);

		$this->attachFec($eCashflow, '411', 70.00, $this->createThirdParty());

		$this->assertEquals([NULL, NULL], [$this->readPayment($ePayment)['cashflowEntry'], $this->readPayment($ePayment)['ignoredReason']], 'le règlement de 50,00 € n\'est pas dans la pièce de 70,00 €');

		$this->importSales($ePayment['paidAt']);

		$this->assertDiffer(NULL, $this->getHash($ePayment), 'l\'import l\'écrit');

		$eCashflowShared = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC');
		$ePaymentFirst = $this->reconcile($eCashflowShared, 50.00);
		$ePaymentSecond = $this->reconcile($eCashflowShared, 70.00);

		$this->attachFec($eCashflowShared, '411', 120.00, $this->createThirdParty());

		foreach([$ePaymentFirst, $ePaymentSecond] as $ePaymentShared) {
			$this->assertEquals(ImportLib::IGNORED_ALREADY_ENTERED, $this->readPayment($ePaymentShared)['ignoredReason'], 'la pièce de 120,00 € couvre le règlement de '.$ePaymentShared['amountIncludingVat'].' €');
		}

		$eCashflowExceeded = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC');
		$ePaymentExceeded = $this->reconcile($eCashflowExceeded, 50.00);

		// L'appariement d'un FEC ne prend qu'une pièce au montant de l'opération (FecAttachLib) : ce lien s'écrit en base
		$this->link($eCashflowExceeded, $this->createFecBank('411', 100.00, $this->createThirdParty()));

		$this->assertEquals(self::TO_CHECK, $this->getState($ePaymentExceeded), 'avec la pièce de 100,00 €, l\'importer écrirait 150,00 € pour 120,00 € reçus');

		$eCashflowSplit = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC');
		$ePaymentImported = $this->reconcile($eCashflowSplit, 50.00);
		$ePaymentWaiting = $this->reconcile($eCashflowSplit, 70.00);

		$this->importPayment($this->readPayment($ePaymentImported));

		$this->assertDiffer(NULL, $this->getHash($ePaymentImported), 'le premier règlement est importé');
		$this->assertEquals([NULL, NULL], [$this->readPayment($ePaymentWaiting)['cashflowEntry'], $this->readPayment($ePaymentWaiting)['ignoredReason']], 'l\'écriture d\'un règlement importé n\'écarte pas le second de la même opération');

	}

	/**
	 * Au livre des recettes, le rattachement ne juge pas le montant : une recette plus petite que l'opération, et plus
	 * grande que son reste, ne dit pas où est le règlement. Il est à vérifier, et une recette du reste le laisse à importer.
	 */
	public function testEntryLargerThanTheRemainder(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([TRUE, FALSE] as $hasVat) {

			$this->setTenue(\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::CASH, $hasVat);

			foreach([
				'une recette du reste' => [[200.00], 100.00, 'à importer'],
				'une recette plus grande que le reste' => [[200.00], 150.00, self::TO_CHECK],
				'une recette plus grande que le reste de deux règlements' => [[100.00, 50.00], 200.00, self::TO_CHECK],
				'une recette de toute l\'opération' => [[200.00], 300.00, self::HIDDEN],
			] as $label => [$amounts, $amountEntry, $expected]) {

				$label .= $hasVat ? ', avec TVA' : ', sans TVA';

				$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 300.00, 'Virement du décor FEC');
				$payments = array_map(fn(float $amount) => $this->reconcile($eCashflow, $amount), $amounts);

				$result = $this->executePageAction('bank/cashflow:doAttach', [
					'id' => $eCashflow['id'],
					'operations' => $this->createEntry(\journal\JournalSetting::HASH_LETTER_WRITE, [[\journal\Operation::CREDIT, self::ACCOUNT_SALE, $amountEntry]])->getIds(),
				]);

				$this->assertEquals(\ReloadAction::class, $result, $label.' : la page la rattache');

				foreach($payments as $ePayment) {

					$this->assertEquals($expected, $this->getState($ePayment, withClosing: $expected !== 'à importer'), $label.', règlement de '.$ePayment['amountIncludingVat'].' €');

					if($expected === self::TO_CHECK) {
						$this->assertTextEnds('vérifiez la vente et son montant', $this->getReasonText($ePayment), $label);
					}

				}

			}

		}

	}

	/** Au livre des recettes, une dépense plus grande que le reste de l'opération se vérifie avec son montant. */
	public function testPurchaseLargerThanTheRemainder(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::CASH, TRUE);

		[$ePayment, $eCashflow] = $this->createPurchaseReconciled();

		$this->link($eCashflow, $this->createEntry(\journal\JournalSetting::HASH_LETTER_WRITE, [[\journal\Operation::DEBIT, '601', 90.00]]));

		$this->assertEquals(self::TO_CHECK, $this->getState($ePayment), 'une dépense de 90,00 € sur 120,00 € payés');
		$this->assertTextEnds('vérifiez l\'achat et son montant', $this->getReasonText($ePayment), 'la dépense');

	}

	/**
	 * Une écriture rattachée à plusieurs opérations n'enregistre de chacune que son reste : le règlement rapproché de l'une
	 * n'y est pas, et s'importe. En trésorerie, où l'argent se lit sur la ligne de banque de chaque opération, le même geste
	 * sert de témoin.
	 */
	public function testEntryOfSeveralCashflows(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::ACCOUNTING] as $accountingMode) {

			$this->setTenue($accountingMode, \financialYear\FinancialYear::CASH, TRUE);

			foreach(['journal/operations:doAttach', 'bank/cashflow:doAllocateGroup'] as $path) {

				foreach([
					'une recette plus petite que l\'opération' => [300.00, 200.00, 50.00],
					'une recette plus grande que l\'opération' => [300.00, 200.00, 250.00],
					'une dépense, pour un remboursement' => [-300.00, -200.00, -250.00],
				] as $label => [$amount, $amountReconciled, $amountOther]) {

					$label = $accountingMode.', '.$path.', '.$label;

					$cCashflow = $this->createCashflows([$amount, $amountOther]);
					$eCashflow = $cCashflow->first();
					$ePayment = $this->reconcile($eCashflow, $amountReconciled);

					$this->attachTogether($path, $cCashflow, $amount - $amountReconciled + $amountOther, $label);

					$this->assertEquals('à importer', $this->getState($ePayment, withClosing: FALSE), $label.' : le règlement n\'est pas dans l\'écriture');
					$this->assertFalse($this->isShownAtClosing($ePayment), $label.' : la clôture ne le montre pas');

					$this->importPayment($this->readPayment($ePayment));

					$this->assertEquals($amount + $amountOther, $this->getEnteredAmount($eCashflow), $label.' : avec lui, tout l\'argent des deux opérations est écrit, une fois');

					$this->assertEquals(\ReloadAction::class, $this->executePageAction('journal/operation:doDelete', ['id' => $this->getOperation((string)$this->getHash($ePayment))['id']]), $label.' : son écriture se supprime');
					$this->assertEquals(\bank\Cashflow::WAITING, \bank\CashflowLib::getById($eCashflow['id'])['status'], $label.' : l\'opération n\'est plus écrite en entier');
					$this->assertEquals('à importer', $this->getState($ePayment, withClosing: FALSE), $label.' : le règlement revient à l\'import');

				}

			}

		}

	}

	/**
	 * Au livre des recettes, une recette plus grande que les restes de ses opérations enregistre aussi une part de leurs
	 * règlements. Rien ne dit lesquels : tous sont à vérifier, tant que la recette n'enregistre pas toutes les opérations en entier.
	 */
	public function testEntryLargerThanSeveralRemainders(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::CASH, TRUE);

		foreach([
			'plus que les deux restes' => [[300.00, 50.00], [200.00, 0.00], 160.00, self::TO_CHECK],
			'tout l\'argent des deux opérations' => [[300.00, 50.00], [200.00, 0.00], 350.00, self::HIDDEN],
			'les restes de deux opérations rapprochées' => [[300.00, 80.00], [200.00, 50.00], 130.00, 'à importer'],
			'plus que les restes de deux opérations rapprochées' => [[300.00, 80.00], [200.00, 50.00], 330.00, self::TO_CHECK],
			'tout l\'argent de deux opérations rapprochées' => [[300.00, 80.00], [200.00, 50.00], 380.00, self::HIDDEN],
		] as $label => [$amounts, $amountsReconciled, $amountEntry, $expected]) {

			$cCashflow = $this->createCashflows($amounts);
			$payments = [];

			foreach($cCashflow as $position => $eCashflow) {
				if($amountsReconciled[$position] !== 0.00) {
					$payments[] = $this->reconcile($eCashflow, $amountsReconciled[$position]);
				}
			}

			$this->attachTogether('journal/operations:doAttach', $cCashflow, $amountEntry, $label);

			foreach($payments as $ePayment) {
				$this->assertEquals($expected, $this->getState($ePayment, withClosing: $expected !== 'à importer'), $label.', règlement de '.$ePayment['amountIncludingVat'].' €');
			}

		}

	}

	/** Une écriture rattachée à deux opérations sans rapprochement : rien n'est à vérifier, et la dissocier les rend toutes les deux. */
	public function testEntryOfSeveralCashflowsWithoutReconciliation(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::ACCOUNTING] as $accountingMode) {

			$this->setTenue($accountingMode, \financialYear\FinancialYear::CASH, TRUE);

			foreach(['journal/operations:doAttach', 'bank/cashflow:doAllocateGroup'] as $path) {

				$label = $accountingMode.', '.$path;
				$countBefore = $this->getClosingCheck('paymentEntered')['count'] ?? 0;

				$cCashflow = $this->createCashflows([100.00, 50.00]);
				$this->attachTogether($path, $cCashflow, 150.00, $label);

				$getStates = fn(): array => array_map(function(int $id) {
					$eCashflowRead = \bank\CashflowLib::getById($id);
					return [$eCashflowRead['status'], $eCashflowRead->getReconciliationMissing()];
				}, array_values($cCashflow->getIds()));

				$this->assertEquals([[\bank\Cashflow::ALLOCATED, 0.0], [\bank\Cashflow::ALLOCATED, 0.0]], $getStates(), $label.' : il ne reste rien à traiter');
				$this->assertEquals($countBefore, $this->getClosingCheck('paymentEntered')['count'] ?? 0, $label.' : la clôture n\'a rien à en dire');

				$this->assertEquals(\ReloadAction::class, $this->executePageAction('bank/cashflow:doDeallocate', ['id' => $cCashflow->first()['id'], 'action' => 'dissociate']), $label.' : elle se dissocie');
				$this->assertEquals([[\bank\Cashflow::WAITING, 100.0], [\bank\Cashflow::WAITING, 50.0]], $getStates(), $label.' : les deux opérations sont à traiter');

			}

		}

	}

	/**
	 * Annuler une vente dont la facture est transmise retire le rapprochement, et le règlement garde son opération
	 * (\bank\ReconciliationLib::deleteByPayment()). La structure a écrit l'opération à la main : en entier, le règlement n'a
	 * plus rien à écrire ; en partie, il est à vérifier, l'import soldant tout le reste de l'opération. Sans écriture, il
	 * s'importe comme avant.
	 */
	public function testPaymentWithoutReconciliation(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			'en trésorerie' => \financialYear\FinancialYear::ACCOUNTING,
			'au livre' => \financialYear\FinancialYear::CASH_RECEIPTS,
		] as $tenue => $accountingMode) {

			$this->setTenue($accountingMode, \financialYear\FinancialYear::CASH, TRUE);

			foreach([
				'écrite en entier après le retrait' => [300.00, NULL, 300.00, TRUE, self::HIDDEN, 300.00],
				'le reste écrit avant le retrait' => [100.00, NULL, 200.00, FALSE, self::TO_CHECK, 200.00],
				'une part écrite après le retrait' => [100.00, NULL, 250.00, TRUE, self::TO_CHECK, 250.00],
				'écrite à côté d\'un règlement rapproché' => [100.00, 200.00, 100.00, TRUE, self::HIDDEN, 300.00],
				'sans écriture' => [100.00, NULL, 0.0, TRUE, 'à importer', 300.00],
			] as $label => [$amount, $amountReconciled, $amountEntry, $isReleasedFirst, $expected, $amountImported]) {

				$label .= ', '.$tenue;

				$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 300.00, 'Virement du décor FEC');
				$ePayment = $this->reconcile($eCashflow, $amount);
				$ePaymentReconciled = ($amountReconciled === NULL) ? NULL : $this->reconcile($eCashflow, $amountReconciled);

				if($isReleasedFirst) {
					\bank\ReconciliationLib::deleteByPayment($ePayment);
				}

				if($amountEntry === 300.00) {
					$this->assertEquals(\ReloadAction::class, $this->executePageAction('bank/cashflow:doAllocate', $this->getAllocateInput($eCashflow, $amountEntry)), $label.' : la banque l\'écrit');
				} else if($amountEntry === 250.00 and $accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
					// En trésorerie, le rattachement ne prend qu'une pièce au montant du reste : ce lien s'écrit en base
					$this->link($eCashflow, $this->createFecBank(self::ACCOUNT_SALE, $amountEntry));
				} else if($amountEntry > 0.0) {
					$this->assertEquals(\ReloadAction::class, $this->executePageAction('bank/cashflow:doAttach', [
						'id' => $eCashflow['id'],
						'thirdParty' => $this->createThirdParty()['id'],
						'operations' => $this->createEntry(\journal\JournalSetting::HASH_LETTER_WRITE, [[\journal\Operation::CREDIT, self::ACCOUNT_SALE, $amountEntry]])->getIds(),
					]), $label.' : la page la rattache');
				}

				if($isReleasedFirst === FALSE) {
					\bank\ReconciliationLib::deleteByPayment($ePayment);
				}

				$this->assertDecorPresent(
					\payment\PaymentLib::getById($ePayment['id'])['cashflow']->is($eCashflow) and \bank\Reconciliation::model()->wherePayment($ePayment)->exists() === FALSE,
					$label.' : le règlement garde l\'opération sans son rapprochement'
				);

				$this->assertEquals($amountEntry, ($amountEntry === 0.0) ? 0.0 : $this->getEnteredAmount($eCashflow), $label.' : la saisie');
				$this->assertEquals($expected, $this->getState($ePayment, withClosing: $expected !== 'à importer'), $label);

				if($ePaymentReconciled !== NULL) {
					$this->assertEquals('à importer', $this->getState($ePaymentReconciled, withClosing: FALSE), $label.' : le règlement rapproché s\'importe');
				}

				$this->importSales($ePayment['paidAt']);

				$this->assertEquals($amountImported, $this->getEnteredAmount($eCashflow), $label.' : ce que les écritures comptent après l\'import');
				$this->assertEquals($expected === self::TO_CHECK, $this->isShownAtClosing($ePayment), $label.' : la clôture');

			}

		}

	}

	/**
	 * Un règlement dont le rapprochement est retiré, puis un autre rapproché de toute l'opération, ou de plus qu'elle avec un
	 * avoir : il n'en reste rien, et la pièce du FEC qui la couvre en entier écarte aussi le premier, à
	 * vérifier parce que son argent n'y est pas.
	 */
	public function testPaymentWithoutReconciliationNorRemainder(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			'en trésorerie' => \financialYear\FinancialYear::ACCOUNTING,
			'au livre' => \financialYear\FinancialYear::CASH_RECEIPTS,
		] as $tenue => $accountingMode) {

			$this->setTenue($accountingMode, \financialYear\FinancialYear::CASH, TRUE);

			foreach([
				'aucun reste' => 300.00,
				'un reste à l\'inverse de l\'opération' => 250.00,
			] as $label => $amountCashflow) {

				$label .= ', '.$tenue;

				$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, $amountCashflow, 'Virement du décor FEC');

				$ePayment = $this->reconcile($eCashflow, 100.00);
				\bank\ReconciliationLib::deleteByPayment($ePayment);

				$ePaymentReconciled = $this->reconcile($eCashflow, 300.00);

				$this->attachFec($eCashflow, self::ACCOUNT_SALE, $amountCashflow);

				$this->assertEquals([self::TO_CHECK, self::HIDDEN], [$this->getState($ePayment), $this->getState($ePaymentReconciled)], $label.' : la pièce écarte les deux règlements, et le premier reste à vérifier');

				$this->importSales($ePayment['paidAt']);

				$this->assertEquals($amountCashflow, $this->getEnteredAmount($eCashflow), $label.' : l\'argent reçu, une seule fois');

			}

		}

	}

	/**
	 * Une recharge de cagnotte dont une pièce du FEC enregistre déjà le virement : la synthèse et la clôture se lisent sans
	 * elle, et sa source la compte toujours à importer.
	 */
	public function testWalletTopUpIsNotRead(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL] as $accountingType) {

			$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, $accountingType, TRUE);

			[$ePayment, $eCashflow] = $this->createTopUpReconciled();

			$todo = $this->countTodo('wallet');

			$this->attachFec($eCashflow, '411', 120.00, $this->createThirdParty());

			$this->assertEquals($todo, $this->countTodo('wallet'), $accountingType.' : la synthèse s\'affiche et compte encore la recharge');
			$this->assertFalse($this->isShownAtClosing($ePayment), $accountingType.' : la clôture s\'affiche sans elle');

		}

	}

	/**
	 * Aux encaissements, un règlement de 100,00 € sans rapprochement, sur une opération de 300,00 € qu'un autre règlement
	 * prend en entier : sa TVA reste en attente, et la déclaration ne compte que les 50,00 € de l'argent reçu. Un
	 * remboursement compris dans l'opération y a son argent, et sa TVA sort.
	 */
	public function testPaymentWithoutRemainderKeepsItsVatWaiting(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
		$this->setVatChargeability(\structure\Configuration::CASH);

		foreach([
			'importé avant l\'autre' => [300.00, 100.00, '2026-10-10', NULL, 50.00],
			'importé après l\'autre' => [300.00, 100.00, '2026-10-20', NULL, 50.00],
			'un remboursement compris dans l\'opération' => [200.00, -100.00, '2026-10-10', ['44571000' => 16.67, '44588000' => -16.67], 33.33],
		] as $label => [$amountCashflow, $amount, $paidAt, $expected, $expectedDeclared]) {

			$this->setClock('2026-10-15 10:00:00');

			$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, $amountCashflow, 'Virement du décor FEC');

			$ePayment = $this->reconcile($eCashflow, $amount);
			\bank\ReconciliationLib::deleteByPayment($ePayment);

			// Sans build() : l'import prend les règlements d'un mois dans l'ordre où ils sont notés
			\payment\Payment::model()->update($ePayment, ['paidAt' => $paidAt]);

			$ePaymentReconciled = $this->reconcile($eCashflow, 300.00);

			$this->attachFec($eCashflow, '411', $amountCashflow, $this->createThirdParty());

			$declared = $this->getDeclaredSales('2026-10-31')['tax'];

			// Les factures, puis la TVA de leurs règlements
			$this->importSales('2026-10-15');
			$this->importSales('2026-10-15');

			$hash = $this->getHash($ePayment);

			$this->assertEquals($expected, ($hash === NULL) ? NULL : $this->aggregateOperations($hash), $label.' : ce que l\'import écrit du règlement sans rapprochement');
			$this->assertEquals(['44571000' => -50.00, '44588000' => 50.00], $this->aggregateOperations((string)$this->getHash($ePaymentReconciled)), $label.' : la TVA du règlement rapproché');
			$this->assertEquals($expectedDeclared, round($this->getDeclaredSales('2026-10-31')['tax'] - $declared, 2), $label.' : la TVA déclarée est celle de l\'argent reçu');
			$this->assertEquals($amountCashflow, $this->getBankAmount($eCashflow), $label.' : l\'argent, une seule fois');

			if($expected === NULL) {
				$this->assertEquals(self::TO_CHECK, $this->getState($ePayment), $label.' : le règlement est à vérifier');
				$this->assertTextEnds('vérifiez la vente et sa TVA de '.\util\TextUi::money(16.67).' restée en attente', $this->getReasonText($ePayment), $label.' : la ligne dit la TVA qui attend');
			}

		}

	}

	/** À l'engagement, l'opération écrite en partie ne dit pas que le client a payé : la TVA du règlement reste en attente. */
	public function testPaymentWithoutReconciliationKeepsItsVatWaiting(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
		$this->setVatChargeability(\structure\Configuration::CASH);

		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 300.00, 'Virement du décor FEC');
		$ePayment = $this->reconcile($eCashflow, 120.00);

		$this->link($eCashflow, $this->createFecBank('411', 180.00, $this->createThirdParty()));

		\bank\ReconciliationLib::deleteByPayment($ePayment);

		$this->importSales($ePayment['paidAt']);

		$this->assertEquals([NULL, 180.00], [$this->getHash($ePayment), $this->getBankAmount($eCashflow)], 'l\'import n\'écrit ni la banque ni la TVA');
		$this->assertEquals(self::TO_CHECK, $this->getState($ePayment), 'le règlement est à vérifier');
		$this->assertTextEnds('vérifiez la vente et sa TVA de '.\util\TextUi::money(20.00).' restée en attente', $this->getReasonText($ePayment), 'la ligne dit la TVA qui attend');

	}

	/**
	 * Un exercice rouvert garde ses écritures validées. Une opération de 300,00 € dont une écriture enregistre 100,00 €
	 * n'y reçoit que 200,00 € de rapprochements, et le règlement s'importe. Au livre des recettes, la recette qui dépasse
	 * le reste laisse les règlements à vérifier.
	 */
	public function testReopenedFinancialYear(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$reopen = function(): void {

			$this->setStatus(\financialYear\FinancialYear::CLOSE);
			\financialYear\FinancialYearLib::reopen($this->getFinancialYear());

		};

		$createSale = fn(float $amount): \Collection => $this->createEntry(\journal\JournalSetting::HASH_LETTER_WRITE, [[\journal\Operation::CREDIT, self::ACCOUNT_SALE, $amount]]);

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, TRUE);

		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 300.00, 'Virement du décor FEC');
		$cOperation = $this->attachFec($eCashflow, '411', 100.00, $this->createThirdParty());

		// Validée par la clôture, sans la clôture entière
		$number = (int)\journal\Operation::model()->getValue(new \Sql('MAX(number)', 'int'));
		\journal\Operation::model()->whereHash($cOperation->first()['hash'])->update(['number' => $number + 1]);

		$reopen();

		$this->assertFalse(\bank\CashflowLib::getById($eCashflow['id'])->acceptReconciliate(), 'rattachée, l\'opération refuse les factures');

		// Remise à traiter, comme après la suppression d'une seconde écriture
		\bank\Cashflow::model()->update($eCashflow, ['status' => \bank\Cashflow::WAITING]);

		$ePayment = $this->reconcile($eCashflow, 200.00);
		$eCashflowRead = \bank\CashflowLib::getById($eCashflow['id']);

		$this->assertEquals([0.0, FALSE], [$eCashflowRead->getReconciliationMissing(), $eCashflowRead->acceptReconciliate()], 'la facture de 200,00 € prend le reste, celle de 100,00 € est refusée');
		$this->assertEquals('à importer', $this->getState($ePayment, withClosing: FALSE), 'le règlement de 200,00 € reste à importer');

		$this->importSales($ePayment['paidAt']);

		$this->assertDiffer(NULL, $this->getHash($ePayment), 'l\'import l\'écrit');
		$this->assertEquals(300.00, $this->getBankAmount($eCashflow), 'la banque est écrite une fois');
		$this->assertDiffer(\ReloadAction::class, $this->executePageAction('journal/operation:doDelete', ['id' => $cOperation->first()['id']]), 'l\'écriture d\'avant la clôture ne se supprime pas');

		$this->setTenue(\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::CASH, TRUE);

		$eCashflowBefore = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 300.00, 'Virement du décor FEC');
		$payments = [$this->reconcile($eCashflowBefore, 100.00), $this->reconcile($eCashflowBefore, 50.00)];

		$this->assertEquals(\ReloadAction::class, $this->executePageAction('bank/cashflow:doAttach', ['id' => $eCashflowBefore['id'], 'operations' => $createSale(200.00)->getIds()]), 'une recette de 200,00 € avant la clôture');

		$reopen();

		$eCashflowAfter = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 300.00, 'Virement du décor FEC');
		$payments[] = $this->reconcile($eCashflowAfter, 200.00);

		$this->assertEquals(\ReloadAction::class, $this->executePageAction('bank/cashflow:doAttach', ['id' => $eCashflowAfter['id'], 'operations' => $createSale(150.00)->getIds()]), 'une recette de 150,00 € après la réouverture');

		foreach($payments as $ePaymentReceipts) {
			$this->assertEquals(self::TO_CHECK, $this->getState($ePaymentReceipts), 'rouvert, le règlement de '.$ePaymentReceipts['amountIncludingVat'].' € se vérifie');
		}

	}

	/**
	 * À l'engagement, seule la banque contre le client est déjà écrite : la TVA qui attendait l'encaissement passe au
	 * collecté à la date du règlement, et la déclaration du mois la compte. Aux débits et sans TVA, rien ne reste à écrire.
	 */
	public function testAccrualWritesOnlyTheVat(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			['encaissements', TRUE, \structure\Configuration::CASH, ['44571000' => -20.00, '44588000' => 20.00], [100.00, 20.00]],
			['non assujettie', FALSE, \structure\Configuration::CASH, NULL, [0.0, 0.0]],
			// En dernier : revenue aux encaissements, sa facture redonnerait une TVA à écrire
			['débits', TRUE, \structure\Configuration::DEBIT, NULL, [0.0, 0.0]],
		] as [$label, $hasVat, $vatChargeability, $expected, $expectedDeclared]) {

			$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, $hasVat);
			$this->setVatChargeability($vatChargeability);

			[$ePayment, $eCashflow] = $this->createPaymentReconciled($hasVat);
			$cOperation = $this->attachFec($eCashflow, '411', 120.00, $this->createThirdParty());

			if($expected !== NULL) {
				$this->assertEquals(ImportLib::IGNORED_DOCUMENT_NOT_IMPORTED, $this->readPayment($ePayment)['ignoredReason'], $label.' : la TVA attend l\'import de la facture');
			}

			$this->importSales($this->getFinancialYear()['startDate']);

			$this->assertEquals(($expected === NULL) ? ImportLib::IGNORED_ALREADY_ENTERED : NULL, $this->readPayment($ePayment)['ignoredReason'], $label.' : l\'écran');

			$declaredBefore = $this->getDeclaredSales($ePayment['paidAt']);

			$this->importSales($ePayment['paidAt']);

			$hash = $this->getHash($ePayment);
			$declared = $this->getDeclaredSales($ePayment['paidAt']);

			$this->assertEquals($expected, ($hash === NULL) ? NULL : $this->aggregateOperations($hash), $label.' : ce que l\'import écrit');
			$this->assertEquals($expectedDeclared, [round($declared['amount'] - $declaredBefore['amount'], 2), round($declared['tax'] - $declaredBefore['tax'], 2)], $label.' : la déclaration du mois');
			$this->assertEquals([$cOperation->first()['hash']], $this->getLinkedHashes($eCashflow), $label.' : l\'opération bancaire garde sa seule pièce');

			if($expected !== NULL) {
				$this->assertEquals([$ePayment['paidAt']], array_unique(\journal\Operation::model()->whereHash($hash)->getColumn('date')), $label.' : à la date du règlement');
				$this->assertEquals(0.0, \bank\CashflowLib::getReconciliationMissing($eCashflow['id']), $label.' : la TVA seule ne se compte pas comme de l\'argent reçu');
			}

		}

	}

	/**
	 * Un acompte aux encaissements, facturé et importé le mois d'avant sa réception. Sa facture met 20,00 € au crédit du 44588
	 * et autant au débit du 44587, que la facture finale reprendra : la TVA attend au 44588, et le règlement l'en sort. La
	 * pièce au compte du client n'a rien d'autre à vérifier : sans cette TVA, l'écran ne dirait rien du règlement.
	 */
	public function testDepositWritesOnlyTheVat(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach(['au compte du client' => TRUE, 'au compte d\'un autre' => FALSE] as $label => $isCustomer) {

			$this->setClock('2026-10-31 10:00:00');
			$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
			$this->setVatChargeability(\structure\Configuration::CASH);

			[$ePayment, $eCashflow] = $this->createDepositReconciled('2026-11-02', TRUE);

			$this->importSales('2026-10-31');
			$hashInvoice = $this->getInvoiceHash($ePayment);

			$this->assertEquals(['41100000' => 120.00, '41910000' => -120.00, '44587000' => 20.00, '44588000' => -20.00], $this->aggregateOperations($hashInvoice), $label.' : octobre importe la facture');
			$this->assertEquals(NULL, $this->getHash($ePayment), $label.' : octobre laisse son règlement');

			$this->setClock('2026-11-05 10:00:00');
			$this->attachFec($eCashflow, '411', 120.00, $isCustomer ? $this->getCustomerThirdParty($ePayment) : $this->createThirdParty());

			$this->assertVatOnly($ePayment, $eCashflow, $hashInvoice, 20.00, $label);
			$this->assertEquals($isCustomer ? self::HIDDEN : self::TO_CHECK, $this->isShownAtClosing($ePayment) ? self::TO_CHECK : self::HIDDEN, $label.' : ce que la clôture montre ensuite');

		}

	}

	/**
	 * Un acompte de 120,00 € réglé, envoyé puis rejeté sans son contenu : sa facture électronique n'a pas d'acheteur, et son tiers
	 * est celui du client de la facture de vente. Importé en octobre, l'acompte reste dû quand la pièce de banque est au compte d'un
	 * autre. Pas importé, il n'y a pas de tiers à comparer : la pièce est à vérifier parce que son compte reste créditeur.
	 *
	 * Un tiers du même nom et d'un autre SIREN prend les écritures sans être rattaché au client (`ThirdPartyLib::getOrCreateByCustomer()`) :
	 * comme pour une facture de vente, la pièce est comparée à lui.
	 */
	public function testDepositRejectedWithoutItsContent(): void {

		if($this->requireDecor() === FALSE or $this->requirePartner() === FALSE) {
			return;
		}

		foreach([
			'au compte du client' => [TRUE, FALSE, TRUE, self::HIDDEN],
			'au compte d\'un autre' => [TRUE, FALSE, FALSE, self::TO_CHECK],
			'au compte d\'un autre, acompte pas importé, client sans tiers' => [FALSE, FALSE, FALSE, self::TO_CHECK],
			'au compte du tiers de même nom, client sans tiers après l\'import' => [TRUE, TRUE, TRUE, self::HIDDEN],
			'au compte d\'un autre, client sans tiers après l\'import' => [TRUE, TRUE, FALSE, self::TO_CHECK],
		] as $label => [$isImported, $isHomonym, $isCustomer, $expected]) {

			$this->tearDown();
			$this->setUp();

			$this->setClock('2026-10-31 10:00:00');
			$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, FALSE);

			[$ePayment, $eCashflow] = $this->createDepositReconciled('2026-11-02');
			$eInvoice = \selling\InvoiceLib::getById($ePayment['invoice']['id']);
			$eCustomer = \selling\CustomerLib::getById($eInvoice['customer']['id']);

			if($isHomonym) {

				// Sans build() : le cas ne regarde que deux SIREN qui diffèrent, et non leur saisie
				$eThirdPartyHomonym = new \thirdParty\ThirdParty(['name' => $eCustomer->getName(), 'siren' => '000000018', 'siret' => NULL]);
				\thirdParty\ThirdPartyLib::create($eThirdPartyHomonym);
				\selling\Customer::model()->update($eCustomer, ['siret' => '00000002600013']);

			}

			if($isImported) {
				$this->importSales('2026-10-31');
			}

			$eThirdParty = \selling\CustomerLib::getById($eCustomer['id'])['thirdParty'];
			$this->assertDecorPresent($eThirdParty->notEmpty() === ($isImported and $isHomonym === FALSE), $label.' : le tiers du client, créé à l\'import');

			$eInvoicing = $this->createInvoicing($eInvoice);

			// Sans build() : ce que l'envoi enregistre (`\pdp\SuperpdpBuilderLib::buildInvoiceSkeleton()`), puis le rejet que la
			// synchronisation écrit d'une réponse sans contenu
			\invoicing\Invoicing::model()->update($eInvoicing, [
				'profile' => \invoicing\Invoicing::DEPOSIT,
				'date' => NULL,
				'type' => NULL,
				'buyer' => NULL,
				'pdpStatus' => \invoicing\InvoicingSetting::STATUS_API_REJECTED,
			]);
			\invoicing\Line::model()->whereInvoicing($eInvoicing)->delete();

			$this->assertDecorPresent(\payment\PaymentLib::getById($ePayment['id'])['source'] === \payment\Payment::INVOICING, 'le règlement passé sur la facture électronique');

			$this->setClock('2026-11-05 10:00:00');
			$this->attachFec($eCashflow, '411', 120.00, $isCustomer ? ($isHomonym ? $eThirdPartyHomonym : $eThirdParty) : $this->createThirdParty());

			// Ce que la facture électronique ne lirait pas de son client vaudrait NULL : seul l'avertissement le dirait
			$warnings = [];

			set_error_handler(function(int $code, string $message) use(&$warnings): bool {
				$warnings[] = $message;
				return TRUE;
			});

			try {
				$isShown = $this->isShownAtClosing($ePayment);
			} finally {
				restore_error_handler();
			}

			$this->assertEquals($expected, $isShown ? self::TO_CHECK : self::HIDDEN, $label.' : ce que la clôture montre');
			$this->assertEquals([], $warnings, $label.' : aucun avertissement');

		}

	}

	/** L'avoir d'un acompte importé, remboursé le mois suivant : sa TVA attend au débit du 44588, et le remboursement la rend au collecté. */
	public function testDepositCreditNoteWritesOnlyTheVat(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setClock('2026-10-15 10:00:00');
		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
		$this->setVatChargeability(\structure\Configuration::CASH);

		[$ePaymentDeposit, ] = $this->createDepositReconciled('2026-10-15', TRUE);
		$this->importSales('2026-10-15');

		$this->setClock('2026-10-31 10:00:00');

		\selling\InvoiceLib::createDepositCreditNote(\selling\InvoiceLib::getById($ePaymentDeposit['invoice']['id']), new \payment\Payment([
			'method' => $this->getMethodTransfer(),
			'paidAt' => '2026-10-31',
		]), '2026-10-31');

		$eInvoice = \selling\Invoice::model()
			->select(\selling\Invoice::getSelection())
			->whereCreditNoteOf($ePaymentDeposit['invoice'])
			->get();

		\selling\InvoiceLib::associateDocument($eInvoice);

		$ePayment = \payment\PaymentLib::getById($eInvoice['depositPayment']['id']);
		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -120.00, 'Virement du décor FEC', '2026-11-02');
		$this->createReconciliation($ePayment['source'], $ePayment, $eCashflow);
		$ePayment = \payment\PaymentLib::getById($ePayment['id']);

		$this->importSales('2026-10-31');
		$hashInvoice = $this->getInvoiceHash($ePayment);

		$this->assertEquals(['41100000' => -120.00, '41910000' => 120.00, '44587000' => -20.00, '44588000' => 20.00], $this->aggregateOperations($hashInvoice), 'octobre importe l\'avoir');
		$this->assertEquals(NULL, $this->getHash($ePayment), 'octobre laisse son remboursement');

		$this->setClock('2026-11-05 10:00:00');
		$this->attachFec($eCashflow, '411', -120.00, $this->getCustomerThirdParty($ePayment));

		$this->assertVatOnly($ePayment, $eCashflow, $hashInvoice, -20.00, 'le remboursement');

	}

	/** Une facture finale de 240,00 € qui reprend un acompte de 120,00 € : le règlement du reste sort la TVA du reste, 20,00 € et non 40,00 €. */
	public function testFinalWritesOnlyTheVatOfTheRemainder(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setClock('2026-10-15 10:00:00');
		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
		$this->setVatChargeability(\structure\Configuration::CASH);
		$this->setAdminOnline();

		$eSale = $this->createSaleWithItems([[240.00, 20.0]], withPayment: FALSE);
		[$ePaymentDeposit, ] = $this->createDepositReconciled('2026-10-15', TRUE, $eSale);
		$this->importSales('2026-10-15');

		$this->setClock('2026-10-31 10:00:00');

		// Une finale ne reprend qu'un acompte dont la facture est générée
		$this->setInvoiceGenerated(\selling\InvoiceLib::getById($ePaymentDeposit['invoice']['id']));

		$eInvoice = $this->createInvoice($eSale);
		$this->assertDecorPresent((float)$eInvoice['netPriceIncludingVat'] === 120.00, 'une finale dont il reste 120,00 € à payer');

		$this->importSales('2026-10-31');

		$this->setClock('2026-11-02 10:00:00');

		$ePayment = \payment\PaymentLib::getById($this->createPayment($eInvoice, 120.00, $this->getMethodTransfer())['id']);
		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC');
		$this->createReconciliation($ePayment['source'], $ePayment, $eCashflow);
		$ePayment = \payment\PaymentLib::getById($ePayment['id']);

		$hashInvoice = $this->getInvoiceHash($ePayment);

		$this->attachFec($eCashflow, '411', 120.00, $this->getCustomerThirdParty($ePayment));

		$this->assertVatOnly($ePayment, $eCashflow, $hashInvoice, 20.00, 'le reste');

		$vat = [];

		foreach([$this->getInvoiceHash($ePaymentDeposit), $this->getHash($ePaymentDeposit), $hashInvoice, $this->getHash($ePayment)] as $hash) {
			foreach($this->aggregateOperations((string)$hash) as $accountLabel => $balance) {
				if(str_starts_with((string)$accountLabel, '445')) {
					$vat[$accountLabel] = round(($vat[$accountLabel] ?? 0.0) + $balance, 2);
				}
			}
		}

		ksort($vat);

		$this->assertEquals(['44571000' => -40.00, '44587000' => 0.0, '44588000' => 0.0], $vat, 'la vente entière : sa TVA est collectée, et plus rien n\'attend');

	}

	/** L'import d'un règlement reçu en novembre dont la pièce est déjà au compte d'un tiers : la TVA seule, sortie du 44588 et déclarée ce mois. */
	private function assertVatOnly(\payment\Payment $ePayment, \bank\Cashflow $eCashflow, string $hashInvoice, float $vat, string $label): void {

		$this->assertEquals([NULL, abs($vat)], [$this->readPayment($ePayment, '2026-11-02')['ignoredReason'], $this->getVatAtClosing($ePayment)], $label.' : novembre propose sa TVA, et la clôture en dit le montant');

		$declared = $this->getDeclaredSales('2026-11-30')['tax'];

		$this->importSales('2026-11-02');

		$operations = $this->aggregateOperations((string)$this->getHash($ePayment));

		$this->assertEquals(['44571000' => -$vat, '44588000' => $vat], $operations, $label.' : l\'import n\'écrit que la TVA');
		$this->assertEquals(0.0, round(($this->aggregateOperations($hashInvoice)['44588000'] ?? 0.0) + ($operations['44588000'] ?? 0.0), 2), $label.' : plus rien n\'attend au 44588');
		$this->assertEquals($vat, round($this->getDeclaredSales('2026-11-30')['tax'] - $declared, 2), $label.' : la déclaration de novembre la compte');
		$this->assertEquals((float)$eCashflow['amount'], $this->getBankAmount($eCashflow), $label.' : l\'argent, une seule fois');

	}

	/** L'achat à l'engagement dont la TVA attendait le paiement : elle passe au compte déductible, la banque et le fournisseur sont déjà écrits. */
	public function testAccrualPurchaseWritesOnlyTheVat(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);

		[$ePayment, $eCashflow] = $this->createPurchaseReconciled(self::VAT_DUE_ON_PAYMENT);
		$cOperation = $this->attachFec($eCashflow, '401', -120.00, $this->createThirdParty());

		// La facture et son règlement sont du même mois : le premier import écrit les deux
		$this->executePageAction('preaccounting/purchase:doImport', ['from' => $this->getMonth($ePayment['paidAt'])]);

		$hash = $this->getHash($ePayment);

		$this->assertDiffer(NULL, $hash, 'le règlement est importé pour sa TVA');
		$this->assertEquals(['44566000' => 20.00, '44589000' => -20.00], $this->aggregateOperations((string)$hash), 'la seule TVA');
		$this->assertEquals([$cOperation->first()['hash']], $this->getLinkedHashes($eCashflow), 'l\'opération bancaire garde sa seule pièce');

	}

	/** Tant que l'exercice n'a pas ses à-nouveaux, la vente facturée l'année d'avant compte dans le solde du client. */
	public function testSaleOfThePreviousYear(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, TRUE);

		$eFinancialYear = $this->getFinancialYear();
		$eThirdParty = $this->createThirdParty();

		$this->setClock('2025-12-20 10:00:00');

		if($this->assertDecorPresent($this->getFinancialYear()['endDate'] === '2025-12-31', 'l\'exercice 2025 de la structure '.static::STRUCTURE) === FALSE) {
			return;
		}

		// Clos dans le décor, qui n'y écrit plus
		$this->setStatus(\financialYear\FinancialYear::OPEN);
		$this->createFecSale($eThirdParty, 120.00);
		$this->setStatus(\financialYear\FinancialYear::CLOSE);

		$this->setClock('2026-12-20 10:00:00');

		[$ePayment, $eCashflow] = $this->createPaymentReconciled(TRUE);
		$this->attachFec($eCashflow, '411', 120.00, $eThirdParty);

		foreach([[FALSE, self::HIDDEN], [TRUE, self::TO_CHECK]] as [$hasOpeningBalance, $expected]) {

			\financialYear\FinancialYear::model()->update($eFinancialYear, ['hasOpeningBalance' => $hasOpeningBalance]);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$this->assertEquals($expected, $this->getState($ePayment), $hasOpeningBalance ? 'à-nouveaux passés sans ce client, son compte est créditeur' : 'à-nouveaux à venir, la vente de 2025 solde le client');

		}

	}

	/**
	 * Un client sans tiers rattaché : l'import prend le tiers de son SIREN, sinon celui de son nom, qu'il ne rattache pas quand leurs
	 * SIREN diffèrent (`ThirdPartyLib::getOrCreateByCustomer()`). La pièce passée au compte de ce tiers solde le document, celle
	 * passée au compte d'un autre le laisse dû. Aux débits, aucune TVA n'est à écrire.
	 */
	public function testEntryOfACustomerWithoutThirdParty(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			'facture importée, tiers du même nom' => [TRUE, FALSE, TRUE],
			'facture à importer, tiers du même SIREN' => [TRUE, TRUE, FALSE],
			'vente à importer, tiers du même SIREN' => [FALSE, TRUE, FALSE],
		] as $kind => [$isInvoice, $isSameSiren, $isImported]) {

			foreach(['au compte de ce tiers' => self::HIDDEN, 'au compte d\'un autre' => self::TO_CHECK] as $path => $expected) {

				$label = $kind.', pièce '.$path;

				$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
				$this->setVatChargeability(\structure\Configuration::DEBIT);

				[$eCustomer, $eThirdParty] = $this->createCustomerWithoutThirdParty($isSameSiren);
				[$ePayment, $eCashflow] = $this->createPaymentOfCustomer($eCustomer, $isInvoice);

				if($isImported) {

					$this->importSales($this->getFinancialYear()['startDate']);

					$cOperation = \journal\OperationLib::getByHash($this->getInvoiceHash($ePayment));
					$this->assertTrue($cOperation->contains(fn(\journal\Operation $eOperation) => $eOperation['thirdParty']->is($eThirdParty)), $label.' : la facture est au compte du tiers');

				}

				$this->attachFec($eCashflow, '411', 120.00, ($expected === self::HIDDEN) ? $eThirdParty : $this->createThirdParty());

				$thirdParties = \thirdParty\ThirdParty::model()->count();

				$this->assertEquals($expected, $this->getState($ePayment), $label.' : l\'écran du mois et la clôture');
				$this->assertEquals([$thirdParties, TRUE], [\thirdParty\ThirdParty::model()->count(), \selling\CustomerLib::getById($eCustomer['id'])['thirdParty']->empty()], $label.' : aucun tiers créé ni rattaché');

			}

		}

	}

	/**
	 * D'anciennes ventes n'ont pas de client. À l'engagement, la pièce au compte d'un tiers ne se compare alors à aucun : elle
	 * est à vérifier, même au compte d'un tiers qui porte le nom rendu pour un client absent.
	 */
	public function testEntryOfASaleWithoutCustomer(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, FALSE);

		$eThirdPartyAnonymous = new \thirdParty\ThirdParty(['name' => new \selling\Customer()->getName()]);
		\thirdParty\ThirdPartyLib::create($eThirdPartyAnonymous);

		foreach(['un tiers' => $this->createThirdParty(), 'le tiers « Anonyme »' => $eThirdPartyAnonymous] as $label => $eThirdParty) {

			[$ePayment, $eCashflow] = $this->createSalePaymentReconciled(FALSE);

			// Écrit en base : l'écran ne crée plus de vente sans client
			\selling\Sale::model()
				->whereId($ePayment['sale']['id'])
				->update(['customer' => new \selling\Customer()]);

			$this->createFecSale($eThirdParty, 120.00);
			$this->attachFec($eCashflow, '411', 120.00, $eThirdParty);

			$this->assertEquals(self::TO_CHECK, $this->getState($ePayment), 'la pièce au compte de '.$label);

			$this->importSales($ePayment['paidAt']);

			$this->assertEquals(120.00, $this->getEnteredAmount($eCashflow), 'la pièce au compte de '.$label.' : la banque compte l\'opération une fois');

		}

	}

	/**
	 * L'acompte noté le 31/12 et reçu le 02/01, à l'engagement : sa pièce est de janvier, où celle du FEC enregistre déjà le
	 * virement. Janvier l'écarte et la clôture de 2027 le montre ; décembre et la clôture de 2026 n'en disent rien.
	 */
	public function testEntryOfThePaymentReceivedNextYear(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setClock('2027-01-05 10:00:00');

		if($this->assertDecorPresent($this->getFinancialYear()['startDate'] === '2027-01-01', 'l\'exercice 2027 de la structure '.static::STRUCTURE) === FALSE) {
			return;
		}

		foreach(['2027-01-05', '2026-12-31'] as $date) {
			$this->setClock($date.' 10:00:00');
			$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, FALSE);
			$this->setStatus(\financialYear\FinancialYear::OPEN);
		}

		[$ePayment, $eCashflow] = $this->createDepositReconciled('2027-01-02');

		$this->assertEquals(['2026-12-31', '2027-01-02'], [$ePayment['paidAt'], $eCashflow['date']], 'décor : le règlement garde la date où il est noté');

		$this->importSales('2026-12-31');
		$todoDecember = $this->countTodo();

		$this->setClock('2027-01-05 10:00:00');
		$todoJanuary = $this->countTodo();

		$this->assertEquals(NULL, $this->readPayment($ePayment, '2027-01-02')['ignoredReason'], 'sans pièce, il est à importer en janvier');
		$this->assertTrue(ResumeLib::hasImportablePayments($this->getStructureAccounting(), $this->getFinancialYear()), 'sans pièce, la banque propose de l\'importer');

		$this->attachFec($eCashflow, '411', 120.00, $this->createThirdParty());

		$this->assertEquals(ImportLib::IGNORED_ALREADY_ENTERED, $this->readPayment($ePayment, '2027-01-02')['ignoredReason'], 'janvier l\'écarte');
		$this->assertEquals($todoJanuary - 1, $this->countTodo(), 'la synthèse de janvier en compte un de moins');
		$this->assertFalse(ResumeLib::hasImportablePayments($this->getStructureAccounting(), $this->getFinancialYear()), 'la banque ne propose plus d\'importer');
		$this->assertEquals('2027-01-02', $this->getAtClosing($ePayment)['entryDate'] ?? NULL, 'la clôture de 2027 le montre à la date du virement');

		$this->importSales('2027-01-02');
		$this->assertEquals(NULL, $this->getHash($ePayment), 'l\'import de janvier ne l\'écrit pas');

		$this->setClock('2026-12-31 10:00:00');

		$this->assertEquals(self::HIDDEN, $this->readPayment($ePayment)['ignoredReason'], 'décembre ne le montre pas');
		$this->assertEquals($todoDecember, $this->countTodo(), 'la synthèse de décembre ne change pas');
		$this->assertFalse($this->isShownAtClosing($ePayment), 'la clôture de 2026 ne le montre pas');

	}

	/** La pièce du FEC dissociée ou supprimée rend le règlement à l'import, qui l'écrit alors en entier. */
	public function testUnlinkedEntryGivesThePaymentBack(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, TRUE);

		foreach(['dissociate', 'delete'] as $action) {

			[$ePayment, $eCashflow] = $this->createPaymentReconciled(TRUE);
			$this->attachFec($eCashflow, '411', 120.00, $this->createThirdParty());

			$this->assertEquals(ImportLib::IGNORED_ALREADY_ENTERED, $this->readPayment($ePayment)['ignoredReason'], $action.' : écarté avant le geste');

			$this->assertEquals(\ReloadAction::class, $this->executePageAction('bank/cashflow:doDeallocate', ['id' => $eCashflow['id'], 'action' => $action]), $action.' : la page accepte');

			$this->assertEquals(NULL, $this->readPayment($ePayment)['ignoredReason'], $action.' : le règlement est de nouveau à importer');

			$this->importSales($ePayment['paidAt']);

			$this->assertEquals(['44571000' => -20.00, '51200000' => 120.00, '70700000' => -100.00], $this->aggregateOperations((string)$this->getHash($ePayment)), $action.' : l\'import l\'écrit en entier');

		}

	}

	/** La pièce est rattachée après la lecture du lot : l'import relit, n'écrit rien et le dit. Rien n'a changé, il écrit. */
	public function testEntryAttachedMeanwhile(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, TRUE);

		[$ePayment, $eCashflow] = $this->createPaymentReconciled(TRUE);
		[$ePaymentOther] = $this->createPaymentReconciled(TRUE);

		$ePaymentRead = $this->readPayment($ePayment);
		$ePaymentOtherRead = $this->readPayment($ePaymentOther);

		$cOperation = $this->attachFec($eCashflow, '411', 120.00, $this->createThirdParty());

		$fw = new \FailWatch();

		$this->importPayment($ePaymentRead);

		$this->assertTrue($fw->has('Import::cashflowEntryChanged'), 'le refus est nommé');
		$this->assertEquals(NULL, $this->getHash($ePayment), 'rien n\'est écrit');
		$this->assertEquals([$cOperation->first()['hash']], $this->getLinkedHashes($eCashflow), 'l\'opération bancaire garde sa seule pièce');

		$fw = new \FailWatch();

		$this->importPayment($ePaymentOtherRead);

		$this->assertTrue($fw->ok(), 'le voisin, que rien n\'a changé, est accepté : '.$fw);
		$this->assertDiffer(NULL, $this->getHash($ePaymentOther), 'il est écrit');

	}

	/** L'exercice clos : le règlement est écarté pour l'écriture qu'il a déjà, avant le motif de l'exercice clos. */
	public function testClosedFinancialYear(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL] as $accountingType) {

			$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, $accountingType, TRUE);
			$this->setVatChargeability(\structure\Configuration::CASH);

			[$ePayment, $eCashflow] = $this->createPaymentReconciled(TRUE);
			$this->attachFec($eCashflow, '411', 120.00, $this->createThirdParty());

			$this->setStatus(\financialYear\FinancialYear::CLOSE);

			$this->assertEquals(ImportLib::IGNORED_ALREADY_ENTERED, $this->readPayment($ePayment)['ignoredReason'], $accountingType.' : le motif');
			$this->assertEquals(self::TO_CHECK, $this->getState($ePayment), $accountingType.' : la facture n\'y entrera plus, la vente est à vérifier');

			$this->setStatus(\financialYear\FinancialYear::OPEN);

		}

	}

	/**
	 * Exercice clos à l'engagement, la facture importée et la TVA de son règlement restée en attente : le motif donne ce qui
	 * reste en attente et demande de vérifier la déclaration. Une bascule saisie à la main sous le numéro de la
	 * facture l'a soldé, et rien n'est demandé.
	 */
	public function testClosedFinancialYearGivesTheVatLeft(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
		$this->setVatChargeability(\structure\Configuration::CASH);

		[$ePayment, $eCashflow] = $this->createPaymentReconciled(TRUE);
		$this->importSales($this->getFinancialYear()['startDate']);
		$this->attachFec($eCashflow, '411', 120.00, $this->getCustomerThirdParty($ePayment));

		$this->assertTextEnds('vérifiez la vente et sa TVA de '.\util\TextUi::money(20.00).' restée en attente', $this->getClosedText($ePayment), 'la TVA en attente est à vérifier, avec son montant');

		$this->createFlip($this->readPayment($ePayment)['invoice']['number'], [
			[\journal\Operation::DEBIT, \account\AccountSetting::VAT_SELL_PENDING_CLASS, 20.00],
			[\journal\Operation::CREDIT, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, 20.00],
		]);

		$this->assertEquals('', $this->getClosedText($ePayment), 'une fois la TVA passée à la main, rien n\'est demandé');

	}

	/**
	 * Une facture reçue, exercice clos à l'engagement : une prestation attend au 44589 où sa pièce l'a mise, un bien de
	 * l'année d'avant au 44586 où la clôture en trésorerie l'a constaté, sans pièce de la facture. Tant que l'exercice est
	 * ouvert, la clôture signale les deux.
	 */
	public function testClosedFinancialYearGivesThePurchaseVatLeft(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);

		$eFinancialYear = $this->getFinancialYear();
		$eFinancialYearPrevious = \financialYear\FinancialYearLib::getFinancialYearForDate('2025-12-15', \financialYear\FinancialYearLib::getAll());

		if($this->assertDecorPresent($eFinancialYearPrevious->notEmpty(), 'l\'exercice 2025 de la structure '.static::STRUCTURE) === FALSE) {
			return;
		}

		\financialYear\FinancialYear::model()
			->whereId($eFinancialYearPrevious['id'])
			->update(['accountingMode' => \financialYear\FinancialYear::ACCOUNTING, 'accountingType' => \financialYear\FinancialYear::CASH, 'status' => \financialYear\FinancialYear::CLOSE]);
		\financialYear\FinancialYearLib::deleteCache($this->getStructureAccounting());

		foreach([
			[\account\AccountSetting::VAT_BUY_PENDING_CLASS, self::VAT_DUE_ON_PAYMENT + ['date' => $eFinancialYear['startDate']]],
			[\account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, ['vatDueDateCode' => \invoicing\InvoicingSetting::VAT_DUE_DATE_UBL_INVOICE_ISSUE, 'date' => '2025-12-15']],
		] as [$account, $properties]) {

			[$ePayment, $eCashflow] = $this->createPurchaseReconciled($properties);
			$cOperation = $this->attachFec($eCashflow, '401', -120.00, $this->createThirdParty());

			if($properties['date'] === $eFinancialYear['startDate']) {
				$this->executePageAction('preaccounting/purchase:doImport', ['from' => $eFinancialYear['startDate']]);
			} else {

				// La clôture est seule à écrire la constatation (`ClosingAccrualLib::writeEntry()`), et aucun formulaire ne la construit
				\financialYear\AccrualLib::create(new \financialYear\Accrual([
					'financialYear' => $eFinancialYearPrevious,
					'type' => \financialYear\Accrual::SUPPLIER,
					'invoicing' => $ePayment['invoicing'],
					'invoice' => new \selling\Invoice(),
					'sale' => new \selling\Sale(),
					'amountExcludingVat' => 100.00,
					'vat' => 20.00,
				]));

			}

			$this->assertEquals(20.00, $this->getVatAtClosing($ePayment), $account.' : la clôture la signale');

			// Au nom du fournisseur, la pièce ne laisse à vérifier que la TVA
			$eThirdParty = \invoicing\InvoicingUi::getThirdPartyCounterpart($this->readPayment($ePayment)['invoicing']);
			\journal\Operation::model()->whereHash($cOperation->first()['hash'])->update(['thirdParty' => $eThirdParty]);

			$this->assertTextEnds('vérifiez l\'achat et sa TVA de '.\util\TextUi::money(20.00).' restée en attente', $this->getClosedText($ePayment), $account.' : la TVA en attente est à vérifier, avec son montant');

			$this->createFlip($this->readPayment($ePayment)['invoicing']['number'], [
				[\journal\Operation::DEBIT, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, 20.00],
				[\journal\Operation::CREDIT, $account, 20.00],
			]);

			$this->assertEquals('', $this->getClosedText($ePayment), $account.' : une fois passée à la main, rien n\'est demandé');
			$this->assertEquals(NULL, $this->getVatAtClosing($ePayment), $account.' : ni à la clôture');

		}

	}

	/**
	 * Une vente livrée et réglée pour moitié par un acompte, que la clôture d'un exercice en trésorerie constate pour son
	 * reste. À l'engagement, l'acompte se rend en deux avoirs par leur page : chacun cite la vente, et sa TVA se déduit une
	 * fois, sans toucher à la constatation, que prend l'acompte suivant.
	 */
	public function testDepositCreditNotesOfAnAccruedSale(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[[$eSale], $eThirdParty] = $this->createAccruedSales([self::ITEMS_VAT], \structure\Configuration::CASH, deposit: 60.00);

		$getAccrued = fn() => (\financialYear\AccrualLib::getBySale([$eSale['id']])[$eSale['id']] ?? new \Collection())->makeArray(fn(\financialYear\Accrual $eAccrual) => $eAccrual->extracts(['amountExcludingVat', 'vat']));

		$this->assertDecorPresent($getAccrued() === [['amountExcludingVat' => 50.00, 'vat' => 10.00]], 'le reste de la vente constaté par la clôture : '.json_encode($getAccrued()));

		$eInvoiceDeposit = \selling\Invoice::model()
			->select(\selling\Invoice::getSelection())
			->whereDepositSale($eSale)
			->get();

		$this->setClock('2026-10-31 10:00:00');

		foreach([1 => 60.00, 2 => 30.00] as $position => $toCredit) {

			$this->assertEquals(\RedirectAction::class, $this->executePageAction('selling/invoice:doCreateDepositCreditNote', [
				'id' => $eInvoiceDeposit['id'],
				'method' => $this->getMethodTransfer()['id'],
				'paidAt' => '2026-10-31',
				'amount' => 30.00,
				'depositToCredit' => $toCredit,
			]), 'avoir '.$position.' : la page le crée');

		}

		$cInvoice = \selling\Invoice::model()
			->select(\selling\Invoice::getSelection())
			->whereCreditNoteOf($eInvoiceDeposit)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$this->assertEquals(2, $cInvoice->count(), 'les deux avoirs de l\'acompte');

		$refunds = [];

		foreach($cInvoice as $eInvoice) {
			\selling\InvoiceLib::associateDocument($eInvoice);
			$refunds[] = $this->reconcileEntered($eInvoice['depositPayment'], -30.00, $eThirdParty);
		}

		$this->assertEquals([5.00, 5.00], array_map(fn(array $refund) => $this->getVatAtClosing($refund[0]), $refunds), 'la clôture signale la TVA de chaque avoir');

		$this->importSales('2026-10-31');

		foreach($refunds as $index => $refund) {
			$this->assertEquals('', $this->getInvoiceHash($refund[0]), 'avoir '.($index + 1).' : la vente constatée, il n\'a pas de pièce à lui');
			$this->assertVatOnce($refund, ['44571000' => 5.00, '44588000' => -5.00], 'avoir '.($index + 1));
		}

		$this->assertEquals([['amountExcludingVat' => 50.00, 'vat' => 10.00]], $getAccrued(), 'la vente reste constatée');

		$this->setClock('2026-11-15 10:00:00');

		$deposit = $this->createDepositEntered($eSale, $eThirdParty);

		$this->assertEquals(10.00, $this->getVatAtClosing($deposit[0]), 'l\'acompte suivant : la clôture signale la TVA constatée pour la vente');

		$this->importSales('2026-11-15');

		$this->assertVatOnce($deposit, ['44571000' => -10.00, '44588000' => 10.00], 'l\'acompte suivant');

	}

	/**
	 * Une facture de 2026 pour une vente de 2025 que la clôture a constatée et une autre : sa pièce n'entre que pour
	 * l'autre, et ses règlements sortent la TVA des deux, y compris quand l'autre est un avoir.
	 */
	public function testInvoiceOfAnAccruedSaleAndAnother(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			'une vente, un règlement' => [120.00, [[240.00, 40.00]]],
			'une vente, deux règlements' => [120.00, [[120.00, 20.00], [120.00, 20.00]]],
			'un avoir de 24,00' => [-24.00, [[96.00, 16.00]]],
		] as $label => [$amountOther, $expected]) {

			[[$eSale], $eThirdParty] = $this->createAccruedSales([self::ITEMS_VAT], \structure\Configuration::CASH);

			$eInvoice = $this->createInvoiceOfSales([$eSale, $this->createSaleWithItems([[$amountOther, 20.0]], ['hasVat' => TRUE], withPayment: FALSE)]);

			$this->importSales('2026-10-15');

			$this->assertDecorPresent(
				($this->aggregateOperations((string)\selling\InvoiceLib::getById($eInvoice['id'])['accountingHash'])['41100000'] ?? NULL) === $amountOther,
				$label.' : la pièce de la facture ne porte que l\'autre'
			);

			$payments = array_map(fn(array $line) => $this->reconcileEntered($this->createPayment($eInvoice, $line[0], $this->getMethodTransfer()), $line[0], $eThirdParty), $expected);

			$this->assertEquals(array_column($expected, 1), array_map(fn(array $payment) => $this->getVatAtClosing($payment[0]), $payments), $label.' : la clôture en donne le montant');

			$this->importSales('2026-10-15');

			foreach($payments as $index => $payment) {
				$this->assertVatOnce($payment, ['44571000' => -$expected[$index][1], '44588000' => $expected[$index][1]], $label.' : règlement '.($index + 1));
			}

		}

	}

	/**
	 * La même facture, réglée avant que l'import l'ait écrite : sa pièce n'a pas encore mis en attente la TVA de l'autre
	 * vente. L'écran du mois attend la facture au lieu de faire passer à la main les 20,00 € de la seule vente constatée, et
	 * l'import écrit ensuite les 40,00 €.
	 */
	public function testInvoiceOfAnAccruedSaleBeforeItsImport(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[[$eSale], $eThirdParty] = $this->createAccruedSales([self::ITEMS_VAT], \structure\Configuration::CASH);

		$eInvoice = $this->createInvoiceOfSales([$eSale, $this->createSaleWithItems(self::ITEMS_VAT, ['hasVat' => TRUE], withPayment: FALSE)]);
		$payment = $this->reconcileEntered($this->createPayment($eInvoice, 240.00, $this->getMethodTransfer()), 240.00, $eThirdParty);

		$this->assertEquals('écran : '.ImportLib::IGNORED_DOCUMENT_NOT_IMPORTED.', clôture : '.self::HIDDEN, $this->getState($payment[0]), 'la facture entre d\'abord');

		$this->importSales('2026-10-15');

		$this->assertVatOnce($payment, ['44571000' => -40.00, '44588000' => 40.00], 'la facture importée avec son règlement');

	}

	/**
	 * Une vente constatée, réglée par un acompte facturé, puis par un second acompte ou sur la vente elle-même, le même
	 * mois ou non. La TVA de l'acompte est déjà sortie à la main : l'import ne la sort pas une seconde fois, et ses
	 * documents réunis déclarent les 20,00 € de la vente.
	 */
	public function testDepositsOfAnAccruedSaleFlippedByHand(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			'second acompte le même mois' => ['2026-10-15', TRUE],
			'second acompte un autre mois' => ['2026-11-15', TRUE],
			'reste sur la vente le même mois' => ['2026-10-15', FALSE],
			'reste sur la vente un autre mois' => ['2026-11-15', FALSE],
		] as $label => [$date, $isDeposit]) {

			[[$eSale], $eThirdParty] = $this->createAccruedSales([self::ITEMS_VAT], \structure\Configuration::CASH);

			$deposit = $this->createDepositEntered($eSale, $eThirdParty);

			$this->setClock($date.' 10:00:00');

			$remainder = $isDeposit ?
				$this->createDepositEntered($eSale, $eThirdParty) :
				$this->reconcileEntered($this->createPayment($eSale, 60.00, $this->getMethodTransfer()), 60.00, $eThirdParty);

			$getVat = fn() => [$this->getVatAtClosing($deposit[0]), $this->getVatAtClosing($remainder[0])];

			$this->assertEquals([10.00, 10.00], $getVat(), $label.' : la clôture donne la TVA de chaque règlement');

			$this->flipByHand($deposit[0], \account\AccountSetting::VAT_SELL_PENDING_CLASS, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, 10.00);

			$this->assertEquals([NULL, 10.00], $getVat(), $label.' : celle de l\'acompte est déjà sortie');

			$this->importSales($date, $isDeposit ? 'invoice' : 'sale');
			$this->importSales('2026-10-15');

			$this->assertVatOnce($deposit, [], $label.' : l\'acompte');
			$this->assertVatOnce($remainder, ['44571000' => -10.00, '44588000' => 10.00], $label.' : le reste');

		}

	}

	/**
	 * TVA sur les débits : l'acompte importé dans l'exercice en trésorerie a mis sa TVA au 44587, et la clôture y constate
	 * celle du reste. Réglé sur la vente, le reste sort sa TVA, que celle de l'acompte n'annule pas.
	 */
	public function testAccruedRemainderOnDebits(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[[$eSale], $eThirdParty] = $this->createAccruedSales([self::ITEMS_VAT], \structure\Configuration::DEBIT, deposit: 60.00);

		$payment = $this->reconcileEntered($this->createPayment($eSale, 60.00, $this->getMethodTransfer()), 60.00, $eThirdParty);

		$this->assertEquals(10.00, $this->getVatAtClosing($payment[0]), 'la clôture donne la TVA du reste');

		$this->importSales('2026-10-15', 'sale');

		$this->assertVatOnce($payment, ['44571000' => -10.00, '44587000' => 10.00], 'le reste');

	}

	/**
	 * Une vente que deux clôtures en trésorerie de suite ont constatée, l'ouverture de 2026 ayant extourné la première
	 * (financialYear\ClosingAccrualPreviousTest) : 20,00 € attendent, et non 40,00. Sortis à la main, l'import ne les sort pas
	 * une seconde fois.
	 */
	public function testSaleAccruedByTwoClosings(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[[$eSale], $eThirdParty] = $this->createAccruedSales([self::ITEMS_VAT], \structure\Configuration::CASH);

		$eFinancialYearAccrued = $this->getFinancialYear();
		$this->setCashYear($eFinancialYearAccrued, \financialYear\FinancialYear::CLOSE);

		// La clôture de 2026 ne propose la vente qu'une fois l'ouverture jouée : le décor pose sa trace comme elle
		\financialYear\AccrualLib::create(new \financialYear\Accrual([
			'financialYear' => $eFinancialYearAccrued,
			'type' => \financialYear\Accrual::CUSTOMER,
			'invoicing' => new \invoicing\Invoicing(),
			'invoice' => new \selling\Invoice(),
			'sale' => $eSale,
			'amountExcludingVat' => 100.00,
			'vat' => 20.00,
		]));

		$this->setClock('2027-02-10 10:00:00');
		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);

		$payment = $this->reconcileEntered($this->createPayment($eSale, 120.00, $this->getMethodTransfer()), 120.00, $eThirdParty);

		$this->assertEquals(20.00, $this->getVatAtClosing($payment[0]), 'la clôture donne la TVA de la vente');

		$this->createFlip(\selling\SaleLib::getById($eSale['id'])['document'], [
			[\journal\Operation::DEBIT, \account\AccountSetting::VAT_SELL_PENDING_CLASS, 20.00],
			[\journal\Operation::CREDIT, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, 20.00],
		]);

		$this->assertEquals(NULL, $this->getVatAtClosing($payment[0]), 'elle est déjà sortie');

		$this->importSales('2027-02-10', 'sale');

		$this->assertVatOnce($payment, [], 'le règlement');

	}

	/**
	 * 120,00 € reçus en décembre 2026 pour une vente livrée en janvier 2027, déjà en comptabilité : la TVA est due dès
	 * l'encaissement (CGI, art. 269, 2, a et 298 bis, I, 2° ; repris au 1er janvier 2027 par CIBS, art. L214-2), et aucun import
	 * ne l'écrit avant celui de la vente. La structure la passe elle-même, sous le numéro que l'import de la vente lira, ou
	 * sous celui de la vente quand elle est facturée ensuite : janvier ne la passe pas une seconde fois.
	 */
	public function testPaymentBeforeTheFinancialYearOfItsSale(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([\payment\Payment::SALE, \payment\Payment::INVOICE] as $source) {

			[$eSale, $eThirdParty] = $this->createSaleOfNextYear(\structure\Configuration::CASH);
			$payment = $this->reconcileEntered($this->createPayment($eSale, 120.00, $this->getMethodTransfer()), 120.00, $eThirdParty);
			$label = 'vente importée par '.$source;

			$this->assertEquals([self::TO_CHECK, 20.00], [$this->getState($payment[0]), $this->getAtClosing($payment[0])['vatWaiting'] ?? NULL], $label.' : à vérifier, à l\'écran et à la clôture');
			$this->assertTextEnds(self::getAdvanceText('la vente '.$eSale['document'], '20,00 € à 20 %'), strip_tags($this->getReasonText($payment[0])), $label.' : la ligne dit la TVA, son taux, le numéro et les deux comptes');

			$this->flipVat((string)$eSale['document'], 5.00);
			$this->assertEquals([self::TO_CHECK, 15.00], [$this->getState($payment[0]), $this->getAtClosing($payment[0])['vatWaiting'] ?? NULL], $label.' : une part passée à la main, le reste à vérifier');
			$this->assertTextEnds(self::getAdvanceText('la vente '.$eSale['document'], '15,00 € à 20 %'), strip_tags($this->getReasonText($payment[0])), $label.' : le reste garde son taux');

			$this->flipVat((string)$eSale['document'], 15.00);
			$this->assertEquals(self::HIDDEN, $this->getState($payment[0]), $label.' : toute la TVA passée à la main, rien à vérifier');

			$this->importSales('2026-12-20', 'sale');
			$this->assertEquals(NULL, $this->getHash($payment[0]), $label.' : l\'import de décembre n\'écrit rien');

			// Une vente sans facture entre une fois son mois échu (`SaleLib::getAccrualImportLimit()`)
			$this->setClock(($source === \payment\Payment::SALE) ? '2027-02-05 10:00:00' : '2027-01-10 10:00:00');

			$eDocument = ($source === \payment\Payment::SALE) ? $eSale : $this->createInvoice($eSale);
			$this->importSales('2027-01-10', $source);

			$this->assertDecorPresent((($source === \payment\Payment::SALE) ? \selling\SaleLib::getById($eDocument['id']) : \selling\InvoiceLib::getById($eDocument['id']))['accountingHash'] !== NULL, $label.' : le document est importé en janvier');

			$this->setClock('2026-12-20 10:00:00');
			$ePayment = \payment\PaymentLib::getById($payment[0]['id']);

			$this->assertEquals(self::HIDDEN, $this->getState($ePayment), $label.' : son document importé, rien à vérifier');
			$this->importSales('2026-12-20', $source);
			$this->assertEquals(NULL, $this->getHash($ePayment), $label.' : la TVA n\'est pas passée une seconde fois');

		}

	}

	/** Deux règlements de 60,00 € de la même vente : la TVA d'un seul, passée à la main, laisse celle de l'autre à vérifier. */
	public function testPaymentsBeforeTheFinancialYearOfTheirSale(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$eSale, $eThirdParty] = $this->createSaleOfNextYear(\structure\Configuration::CASH);
		$payments = array_map(fn(float $amount) => $this->reconcileEntered($this->createPayment($eSale, $amount, $this->getMethodTransfer()), $amount, $eThirdParty), [60.00, 60.00]);
		$getVat = fn() => array_map(fn(array $payment) => $this->getAtClosing($payment[0])['vatWaiting'] ?? NULL, $payments);

		$this->assertEquals([10.00, 10.00], $getVat(), 'chacun sa part');

		$this->flipVat((string)$eSale['document'], 10.00);
		$this->assertEquals([NULL, 10.00], $getVat(), 'la TVA d\'un seul est passée');

		$this->flipVat((string)$eSale['document'], 10.00);
		$this->assertEquals([NULL, NULL], $getVat(), 'la TVA des deux est passée');

	}

	/**
	 * La moitié d'une vente reçue avant son exercice, déjà en comptabilité, sa TVA passée à la main sous le numéro de la vente :
	 * une fois la vente importée, cette TVA reste celle du premier règlement, et l'autre moitié ne sort que la sienne.
	 */
	public function testHalfOfASaleBeforeItsFinancialYear(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$dates = ['2026-12-01', '2027-01-01', '2027-02-01'];

		foreach([\financialYear\FinancialYear::OPEN, \financialYear\FinancialYear::CLOSE] as $status) {
			foreach(['importé' => FALSE, 'déjà en comptabilité' => TRUE] as $labelRest => $isRestEntered) {

				$label = '2026 '.$status.', le reste '.$labelRest;

				[$eSale, $eThirdParty] = $this->createSaleOfNextYear(\structure\Configuration::CASH);
				$before = $this->getDeclaredTaxes($dates);

				[$ePayment, ] = $this->reconcileEntered($this->createPayment($eSale, 60.00, $this->getMethodTransfer()), 60.00, $eThirdParty);
				$this->assertEquals([self::TO_CHECK, 10.00], [$this->getState($ePayment), $this->readPayment($ePayment)['vatWaiting'] ?? NULL], $label.' : sa part à vérifier');

				$this->flipVat((string)$eSale['document'], 10.00);
				$this->assertEquals(self::HIDDEN, $this->getState($ePayment), $label.' : passée à la main, rien à vérifier');

				$this->setStatus($status);
				$this->setClock('2027-02-10 10:00:00');
				$this->importSales('2027-01-10', 'sale');
				$this->assertDecorPresent(\selling\SaleLib::getById($eSale['id'])['accountingHash'] !== NULL, $label.' : la vente est importée en janvier');

				if($status === \financialYear\FinancialYear::CLOSE) {
					$this->assertEquals([NULL, NULL], $this->getVatNextYear($ePayment, '2027-01-01'), $label.' : janvier et la clôture de 2027 ne la redemandent pas');
				} else {
					$this->setClock('2026-12-20 10:00:00');
					$this->assertEquals(self::HIDDEN, $this->getState($ePayment), $label.' : décembre ne la propose pas une seconde fois');
					$this->importSales('2026-12-20', 'sale');
					$this->assertEquals(NULL, $this->getHash($ePayment), $label.' : ni ne l\'écrit');
					$this->setClock('2027-02-10 10:00:00');
				}

				$ePaymentRest = $this->createPayment($eSale, 60.00, $this->getMethodTransfer());

				if($isRestEntered) {
					$this->reconcileEntered($ePaymentRest, 60.00, $eThirdParty);
				} else {
					$this->createReconciliation(\payment\Payment::SALE, \payment\PaymentLib::getById($ePaymentRest['id']), $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 60.00, 'Virement du décor FEC'));
				}

				$this->importSales('2027-02-10', 'sale');

				$this->assertEquals([10.00, 0.00, 10.00], array_map(fn(float $tax, float $taxBefore) => round($tax - $taxBefore, 2), $this->getDeclaredTaxes($dates), $before), $label.' : chaque moitié déclarée au mois de son règlement');

			}
		}

	}

	/**
	 * Deux moitiés d'une vente reçues avant son exercice, dont la structure passe la TVA à la date de chaque opération, en
	 * commençant par l'une ou l'autre : chaque écriture éteint la ligne de son règlement, et elle seule.
	 */
	public function testVatEnteredForThePaymentOfAnotherMonth(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([['2026-12-20', '2026-11-20'], ['2026-11-20', '2026-12-20'], ['2026-12-20', '2026-12-10']] as $dates) {

			[$eSale, $payments] = $this->createEnteredPayments(array_fill_keys(array_reverse($dates), 60.00));
			$before = $this->getDeclaredTaxes(['2026-11-01', '2026-12-01']);

			[$first, $second] = $dates;
			$label = $first.' puis '.$second;

			$this->assertEquals([10.00, 10.00], [$this->getVatRead($payments[$first]), $this->getVatRead($payments[$second])], $label.' : chacun montre la sienne');

			$this->flipVatOn($first, $eSale['document'], 10.00);
			$this->assertEquals([NULL, 10.00], [$this->getVatRead($payments[$first]), $this->getVatRead($payments[$second])], $label.' : la première passée, l\'autre reste');
			$this->assertEquals([FALSE, TRUE], [$this->isShownAtClosing($payments[$first]), $this->isShownAtClosing($payments[$second])], $label.' : la clôture de même');

			$this->flipVatOn($second, $eSale['document'], 10.00);
			$this->assertEquals([NULL, NULL], [$this->getVatRead($payments[$first]), $this->getVatRead($payments[$second])], $label.' : les deux passées');

			$this->setClock('2027-02-05 10:00:00');
			$this->importSales('2027-01-10', 'sale');
			$this->assertEquals([self::HIDDEN, self::HIDDEN], array_values(array_map(fn(\payment\Payment $ePayment) => $this->getState($ePayment, withClosing: FALSE), $payments)), $label.' : la vente importée, aucun mois ne la propose');

			$isSameMonth = (substr($first, 0, 7) === substr($second, 0, 7));
			$this->assertEquals($isSameMonth ? [0.00, 20.00] : [10.00, 10.00], $this->getDeclaredSince($before, ['2026-11-01', '2026-12-01']), $label.' : chacune déclarée à son mois');

		}

	}

	/** Deux règlements de novembre dont la TVA est passée, puis annulée pour l'un le mois suivant : celle du second est à passer de nouveau. */
	public function testVatEnteredForOneOfTwoPaymentsOfAMonth(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			'chacune passée à sa date' => [['2026-11-10', 10.00], ['2026-11-20', 10.00], ['2026-12-31', -10.00]],
			'les deux passées en fin de mois' => [['2026-11-30', 20.00], ['2026-12-31', -10.00]],
		] as $label => $flips) {

			[$eSale, $payments] = $this->createEnteredPayments(['2026-11-10' => 60.00, '2026-11-20' => 60.00]);

			foreach($flips as [$date, $amount]) {
				$this->flipVatOn($date, $eSale['document'], $amount);
			}

			$this->assertEquals([NULL, 10.00], array_values(array_map($this->getVatRead(...), $payments)), $label.' : il reste celle d\'un règlement');

		}

	}

	/** La TVA de décembre déplacée au 44587 n'est pas déclarée : celle passée en novembre ne la couvre pas. */
	public function testVatMovedForThePaymentOfAnotherMonth(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$eSale, $payments] = $this->createEnteredPayments(['2026-11-20' => 60.00, '2026-12-20' => 60.00]);
		$this->flipVatOn('2026-11-20', $eSale['document'], 10.00);

		$this->setClock('2026-12-20 10:00:00');
		$this->createFlip((string)$eSale['document'], [
			[\journal\Operation::DEBIT, \account\AccountSetting::VAT_SELL_PENDING_CLASS, 10.00],
			[\journal\Operation::CREDIT, \account\AccountSetting::VAT_CHARGES_TO_COLLECT_CLASS, 10.00],
		]);

		$this->assertEquals([NULL, 10.00], array_values(array_map($this->getVatRead(...), $payments)), 'décembre reste à passer');

	}

	/** 120,00 € reçus en novembre, dont 60,00 rendus en décembre : la TVA du règlement passée le jour du remboursement n'est pas redemandée. */
	public function testVatEnteredOnTheDayOfARefund(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$eSale, $payments, $eThirdParty] = $this->createEnteredPayments(['2026-11-20' => 120.00]);
		$ePayment = $payments['2026-11-20'];

		// Lié sans rapprochement : l'écran ne rapproche un remboursement sans avoir que d'un trop-perçu à rendre, dont la TVA est nulle
		$this->setClock('2026-12-20 10:00:00');
		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -60.00, 'Virement rendu du décor FEC');
		\payment\Payment::model()->update($this->createPayment($eSale, -60.00, $this->getMethodTransfer()), ['cashflow' => $eCashflow]);
		$this->attachFec($eCashflow, '411', -60.00, $eThirdParty);

		$this->assertEquals(20.00, $this->getVatRead($ePayment), 'novembre demande la sienne');

		$this->flipVatOn('2026-12-20', $eSale['document'], 20.00);
		$this->assertEquals(NULL, $this->getVatRead($ePayment), 'passée en décembre, novembre ne la demande plus');

	}

	/** Un achat payé en deux fois, la TVA du second passée à sa date : l'import n'écrit que celle du premier. */
	public function testVatEnteredForThePaymentOfAPurchase(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$eInvoicing, $payments] = $this->createEnteredPurchase(120.00, self::VAT_DUE_ON_PAYMENT, ['2026-11-20' => 60.00, '2026-12-20' => 60.00]);

		$this->flipPurchaseVatOn('2026-12-20', $eInvoicing, 10.00);
		$this->assertEquals(self::HIDDEN, $this->getState($payments['2026-12-20'], withClosing: FALSE), 'décembre n\'a plus rien à écrire');
		$this->importPurchases('2026-12-20');
		$this->assertEquals(NULL, $this->getHash($payments['2026-12-20']), 'et l\'import n\'écrit rien');

		$this->assertImportWrites($payments['2026-11-20'], ['44566000' => 10.00, '44589000' => -10.00], fn() => $this->importPurchases('2026-11-20'), 'novembre');

	}

	/**
	 * Deux règlements dont l'un vaut cent fois l'autre : passée pour le grand, la TVA ne couvre pas un centime de celle du
	 * petit, dans les deux ordres. La vente déclare toute sa TVA.
	 */
	public function testVatEnteredForAMuchLargerPayment(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			'un taux' => [[[10100.00, 5.5]], 521.33, 5.21],
			'deux taux' => [[[2020.00, 20.0], [8080.00, 5.5]], 750.40, 7.50],
		] as $rates => [$items, $vatLarge, $vatSmall]) {

			foreach([['2026-11-20', '2026-12-20'], ['2026-12-20', '2026-11-20']] as [$dateLarge, $dateSmall]) {

				$label = $rates.', le grand reçu le '.$dateLarge;
				$amounts = [$dateLarge => 10000.00, $dateSmall => 100.00];
				ksort($amounts);

				[$eSale, $payments] = $this->createEnteredPayments($amounts, $items);
				$before = $this->getDeclaredTaxes(['2026-11-01', '2026-12-01']);
				$getVat = fn() => [$this->getVatRead($payments[$dateLarge]), $this->getVatRead($payments[$dateSmall])];

				$this->assertEquals([$vatLarge, $vatSmall], $getVat(), $label.' : chacun montre la sienne');

				$this->flipVatOn($dateLarge, $eSale['document'], $vatLarge);
				$this->assertEquals([NULL, $vatSmall], $getVat(), $label.' : celle du grand passée, celle du petit reste entière');

				$this->flipVatOn($dateSmall, $eSale['document'], $vatSmall);
				$this->assertEquals([NULL, NULL], $getVat(), $label.' : les deux passées');
				$this->assertEquals(round($vatLarge + $vatSmall, 2), round(array_sum($this->getDeclaredSince($before, ['2026-11-01', '2026-12-01'])), 2), $label.' : toute la TVA de la vente est déclarée');

			}

		}

		// La vente ou l'avoir importé, l'import écrit celle du petit en entier
		foreach(['la vente' => 1, 'l\'avoir' => -1] as $label => $sign) {

			[$eSale, $payments] = $this->createEnteredPayments(['2026-11-20' => $sign * 10000.00, '2026-12-20' => $sign * 100.00], [[$sign * 10100.00, 5.5]]);
			$this->flipVatOn('2026-11-20', $eSale['document'], $sign * 521.33);
			$this->setClock('2027-02-05 10:00:00');
			$this->importSales('2027-01-10', 'sale');
			$this->setClock('2026-12-28 10:00:00');
			$this->assertImportWrites($payments['2026-12-20'], ['44571000' => $sign * -5.21, '44588000' => $sign * 5.21], fn() => $this->importSales('2026-12-20', 'sale'), $label.' importé');

		}

	}

	/**
	 * La même proportion sur la finale d'une vente dont l'acompte est importé, 10 100,00 € à payer sur 10 220,00 : la part de
	 * chacun est celle du net, même quand l'acompte n'a pas les taux de la finale.
	 */
	public function testVatEnteredForAMuchLargerPaymentOfAFinal(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			'un taux' => [[[10220.00, 5.5]], [], 521.33, 5.21],
			'un acompte au seul taux de 20 %' => [[[1220.00, 20.0]], [[9000.00, 5.5]], 646.05, 6.47],
		] as $label => [$items, $itemsAdded, $vatLarge, $vatSmall]) {

			$this->setClock('2026-10-15 10:00:00');
			$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
			$this->setVatChargeability(\structure\Configuration::CASH);
			$this->setAdminOnline();

			$eSale = $this->createSaleWithItems($items, withPayment: FALSE);
			[$ePaymentDeposit, ] = $this->createDepositReconciled('2026-10-15', TRUE, $eSale);
			$this->importSales('2026-10-15');

			$this->setClock('2026-10-31 10:00:00');
			$this->setInvoiceGenerated(\selling\InvoiceLib::getById($ePaymentDeposit['invoice']['id']));

			if($itemsAdded !== []) {
				$this->createItems(\selling\SaleLib::getById($eSale['id']), $itemsAdded);
			}

			$eInvoice = $this->createInvoice($eSale);
			$this->assertDecorPresent((float)$eInvoice['netPriceIncludingVat'] === 10100.00, $label.' : une finale dont il reste 10 100,00 € à payer');
			$this->importSales('2026-10-31');

			$payments = [];

			foreach(['2026-11-20' => 10000.00, '2026-12-20' => 100.00] as $date => $amount) {
				$this->setClock($date.' 10:00:00');
				[$payments[$date], ] = $this->reconcileEntered($this->createPayment($eInvoice, $amount, $this->getMethodTransfer()), $amount, $this->getCustomerThirdParty($ePaymentDeposit));
			}

			$this->assertEquals([$vatLarge, $vatSmall], array_values(array_map($this->getVatOfRow(...), $payments)), $label.' : la part de chacun');

			$this->flipVatOn('2026-11-20', $eInvoice['number'], $vatLarge);
			$this->flipVatOn('2026-11-20', $eInvoice['number'], $vatSmall);
			$this->assertEquals(self::HIDDEN, $this->getState($payments['2026-12-20'], withClosing: FALSE), $label.' : les deux passées le même jour, il ne reste pas un centime');

			$this->flipVatOn('2026-11-20', $eInvoice['number'], -1 * $vatSmall);
			$this->setClock('2026-12-28 10:00:00');
			$this->assertImportWrites($payments['2026-12-20'], ['44571000' => -1 * $vatSmall, '44588000' => $vatSmall], fn() => $this->importSales('2026-12-20'), $label.', celle du grand seule passée');

		}

	}

	/** Un achat dont la TVA d'une seule ligne attend le règlement : la part de chacun est celle de cette ligne, pas celle de la facture. */
	public function testVatEnteredForAMuchLargerPaymentOfAPurchase(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$eInvoicing, $payments] = $this->createEnteredPurchase(10100.00, [
			'priceExcludingVat' => 9342.10,
			'vat' => 757.90,
			'vatByRate' => [
				['vatRate' => 20.0, 'amount' => 1683.33, 'vat' => 336.67],
				['vatRate' => 5.5, 'amount' => 7658.77, 'vat' => 421.23],
			],
		], ['2026-11-20' => 10000.00, '2026-12-20' => 100.00], accountOfTheFirstRate: '615');

		$this->assertEquals([-333.34, -3.33], array_values(array_map($this->getVatOfRow(...), $payments)), 'la seule TVA de la prestation');

		$this->flipPurchaseVatOn('2026-11-20', $eInvoicing, 333.34);
		$this->setClock('2026-12-28 10:00:00');
		$this->assertImportWrites($payments['2026-12-20'], ['44566000' => 3.33, '44589000' => -3.33], fn() => $this->importPurchases('2026-12-20'), 'l\'achat');

	}

	/**
	 * Un achat du 10 octobre, importé, et ses règlements, tous déjà en comptabilité.
	 *
	 * @param array<string, float> $amounts Par date
	 * @return array{0: \invoicing\Invoicing, 1: array<string, \payment\Payment>}
	 */
	private function createEnteredPurchase(float $amountIncludingVat, array $properties, array $amounts, ?string $accountOfTheFirstRate = NULL): array {

		$this->setClock('2026-10-10 10:00:00');
		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
		$this->setAdminOnline();

		$eInvoicing = $this->createInvoicingIn($amountIncludingVat, 20.0, $properties + ['paymentAmount' => 0.0]);

		if($accountOfTheFirstRate !== NULL) {
			\invoicing\Line::model()
				->whereInvoicing($eInvoicing)
				->whereVatRate(20.0)
				->update(['accountNumber' => $accountOfTheFirstRate]);
		}

		$this->importPurchases('2026-10-10');

		$payments = [];

		foreach($amounts as $date => $amount) {

			$this->setClock($date.' 10:00:00');

			$eReconciliation = new \bank\Reconciliation([
				'cashflow' => $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -1 * $amount, 'Prélèvement du décor FEC'),
				'source' => \bank\Reconciliation::INVOICING,
				'invoicing' => \invoicing\InvoicingLib::getById($eInvoicing['id']),
				'paymentMethod' => $this->getMethodTransfer(),
				'amount' => -1 * $amount,
			]);
			\bank\ReconciliationLib::create($eReconciliation);

			$this->attachFec($eReconciliation['cashflow'], '401', -1 * $amount, $this->getThirdParty());
			$payments[$date] = \payment\PaymentLib::getById(\bank\ReconciliationLib::getById($eReconciliation['id'])['payment']['id']);

		}

		return [$eInvoicing, $payments];

	}

	private function importPurchases(string $date): void {
		$this->executePageAction('preaccounting/purchase:doImport', ['from' => $this->getMonth($date)]);
	}

	private function flipPurchaseVatOn(string $date, \invoicing\Invoicing $eInvoicing, float $amount): void {

		$this->setClock($date.' 10:00:00');
		$this->createFlip($eInvoicing['number'], [
			[\journal\Operation::DEBIT, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, $amount],
			[\journal\Operation::CREDIT, \account\AccountSetting::VAT_BUY_PENDING_CLASS, $amount],
		]);

	}

	/** La TVA que l'import écrirait pour ce règlement, au débit de l'attente si elle est positive. */
	private function getVatOfRow(\payment\Payment $ePayment): float {

		$vat = 0.0;

		foreach($this->readPayment($ePayment)['operations'] as $line) {
			if(\account\AccountLabelLib::isFromClasses($line[FecLib::FEC_COLUMN_ACCOUNT_LABEL], CashflowEntryLib::VAT_WAITING_CLASSES)) {
				$vat += (float)$line[FecLib::FEC_COLUMN_DEBIT] - (float)$line[FecLib::FEC_COLUMN_CREDIT];
			}
		}

		return round($vat, 2);

	}

	/** L'écran propose ce règlement à l'import, qui n'écrit que ces comptes. */
	private function assertImportWrites(\payment\Payment $ePayment, array $expected, \Closure $import, string $label): void {

		$this->assertEquals('à importer', $this->getState($ePayment, withClosing: FALSE), $label.' : l\'import a sa TVA à écrire');
		$import();
		$this->assertEquals($expected, $this->aggregateOperations((string)$this->getHash($ePayment)), $label.' : il l\'écrit en entier');

	}

	/**
	 * L'écriture n'a pas la date de l'opération, ou une autre l'a annulée : l'écran demande encore ce que le mois du règlement
	 * n'a pas déclaré. La structure passe ce qu'il demande, et chaque mois déclare la TVA de son règlement.
	 */
	public function testVatEnteredOnAnotherDate(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			'passée à la fin du mois' => [[['2026-12-31', 10.00]], ['2026-11-20' => 10.00, '2026-12-20' => NULL]],
			'annulée le même mois et repassée' => [[['2026-11-20', 10.00], ['2026-11-25', -10.00], ['2026-12-20', 10.00]], ['2026-11-20' => 10.00, '2026-12-20' => NULL]],
			'annulée le mois suivant et repassée' => [[['2026-11-20', 10.00], ['2026-12-31', -10.00], ['2026-12-20', 10.00]], ['2026-11-20' => NULL, '2026-12-20' => 10.00]],
		] as $label => [$flips, $expected]) {

			[$eSale, $payments] = $this->createEnteredPayments(['2026-11-20' => 60.00, '2026-12-20' => 60.00]);
			$before = $this->getDeclaredTaxes(['2026-11-01', '2026-12-01']);

			foreach($flips as [$date, $amount]) {
				$this->flipVatOn($date, $eSale['document'], $amount);
			}

			$this->assertEquals($expected, array_map($this->getVatRead(...), $payments), $label.' : ce qui reste à passer');

			foreach(array_filter($expected) as $date => $amount) {
				$this->flipVatOn($date, $eSale['document'], $amount);
			}

			$this->assertEquals([NULL, NULL], array_values(array_map($this->getVatRead(...), $payments)), $label.' : passé, plus rien');
			$this->assertEquals([10.00, 10.00], $this->getDeclaredSince($before, ['2026-11-01', '2026-12-01']), $label.' : chaque mois déclare la sienne');

		}

		// Les deux passées en une écriture, au jour du premier
		[$eSale, $payments] = $this->createEnteredPayments(['2026-11-20' => 60.00, '2026-12-20' => 60.00]);
		$this->flipVatOn('2026-11-20', $eSale['document'], 20.00);
		$this->assertEquals([NULL, NULL], array_values(array_map($this->getVatRead(...), $payments)), 'une écriture pour les deux');

		// Une seule passée, un autre mois que les leurs. Le règlement de décembre est noté le premier
		[$eSale, $payments] = $this->createEnteredPayments(['2026-12-20' => 60.00, '2026-11-20' => 60.00]);
		$this->flipVatOn('2027-01-05', $eSale['document'], 10.00);
		$this->assertEquals([10.00, NULL], array_values(array_map($this->getVatRead(...), $payments)), 'le premier reçu a la sienne');

	}

	/** L'écriture de banque de décembre passe elle-même sa TVA, sous le numéro de la vente : novembre garde la sienne à passer. */
	public function testVatEnteredByTheEntryOfThePayment(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$eSale, $payments, $eThirdParty] = $this->createEnteredPayments(['2026-11-20' => 60.00]);

		$this->setClock('2026-12-20 10:00:00');
		$ePayment = \payment\PaymentLib::getById($this->createPayment($eSale, 60.00, $this->getMethodTransfer())['id']);
		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 60.00, 'Virement du décor FEC');
		$this->createReconciliation(\payment\Payment::SALE, $ePayment, $eCashflow);

		$cOperation = $this->createEntry(\journal\JournalSetting::HASH_LETTER_FEC_IMPORT, [
			[\journal\Operation::DEBIT, \account\AccountSetting::BANK_ACCOUNT_CLASS, 60.00],
			[\journal\Operation::CREDIT, '411', 60.00],
			[\journal\Operation::DEBIT, \account\AccountSetting::VAT_SELL_PENDING_CLASS, 10.00],
			[\journal\Operation::CREDIT, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, 10.00],
		], $eThirdParty);
		\journal\Operation::model()->whereId('IN', $cOperation->getIds())->update(['document' => $eSale['document']]);
		$this->link($eCashflow, $cOperation);

		$this->assertEquals([10.00, NULL], [$this->getVatRead($payments['2026-11-20']), $this->getVatRead($ePayment)], 'avant l\'import de la vente');

		$this->setClock('2027-02-05 10:00:00');
		$this->importSales('2027-01-10', 'sale');
		$this->setClock('2026-12-28 10:00:00');
		$this->assertEquals('à importer', $this->getState($payments['2026-11-20'], withClosing: FALSE), 'la vente importée, l\'import a la TVA de novembre à écrire');

	}

	/**
	 * 2026 clos, la TVA de ses règlements est passée au premier jour de 2027. Elle est la leur, même quand un règlement de
	 * janvier 2027 est déjà en comptabilité : l'import écrit encore celle de janvier.
	 */
	public function testVatEnteredAfterTheClosing(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$getVatClosed = fn(array $payments) => array_map(fn(\payment\Payment $ePayment) => $this->getVatNextYear($ePayment, '2027-01-01')[0], $payments);

		foreach([
			'une écriture au premier jour' => [[['2027-01-01', 10.00]], ['2026-12-20' => 10.00, '2026-11-20' => NULL]],
			'les deux au premier jour' => [[['2027-01-01', 10.00], ['2027-01-01', 10.00]], ['2026-12-20' => NULL, '2026-11-20' => NULL]],
			'celle de décembre passée avant la clôture' => [[['2026-12-31', 10.00]], ['2026-12-20' => NULL, '2026-11-20' => 10.00]],
		] as $label => [$flips, $expected]) {

			// Noté le premier, le règlement de décembre est reçu le second
			[$eSale, $payments] = $this->createEnteredPayments(['2026-12-20' => 60.00, '2026-11-20' => 60.00]);

			foreach($flips as [$date, $amount]) {
				$this->flipVatOn($date, $eSale['document'], $amount);
			}

			$this->closeAndImport();
			$this->assertEquals($expected, $getVatClosed($payments), $label);

		}

		[$eSale, $payments, $eThirdParty] = $this->createEnteredPayments(['2026-12-20' => 60.00]);
		$this->closeAndImport();
		$before = $this->getDeclaredTaxes(['2027-01-01', '2027-02-01']);

		foreach(['2027-01-15', '2027-02-10'] as $date) {
			$this->setClock($date.' 10:00:00');
			[$payments[$date], ] = $this->reconcileEntered($this->createPayment($eSale, 30.00, $this->getMethodTransfer()), 30.00, $eThirdParty);
		}

		$this->flipVatOn('2027-02-20', $eSale['document'], 5.00);
		$this->flipVatOn('2027-01-01', $eSale['document'], 10.00);
		$this->setClock('2027-02-25 10:00:00');

		$this->assertEquals([NULL], $getVatClosed([$payments['2026-12-20']]), 'décembre est passé au premier jour de janvier');
		$this->assertEquals(['à importer', self::HIDDEN], [$this->getState($payments['2027-01-15'], withClosing: FALSE), $this->getState($payments['2027-02-10'], withClosing: FALSE)], 'janvier a encore sa TVA à écrire, février a la sienne');

		$this->importSales('2027-01-15', 'sale');
		$this->importSales('2027-02-10', 'sale');
		$this->assertEquals([15.00, 5.00], $this->getDeclaredSince($before, ['2027-01-01', '2027-02-01']), 'janvier déclare sa part et celle de décembre, février la sienne');

	}

	/** 2026 se clôt, et l'import de janvier écrit la vente. */
	private function closeAndImport(): void {

		$this->setClock('2026-12-20 10:00:00');
		$this->setStatus(\financialYear\FinancialYear::CLOSE);
		$this->setClock('2027-02-10 10:00:00');
		$this->importSales('2027-01-10', 'sale');

	}

	/**
	 * Une vente du 10 janvier 2027 et ses règlements, tous déjà en comptabilité.
	 *
	 * @param array<string, float> $amounts Par date, dans l'ordre où la structure les a notés
	 * @param list<array{0: float, 1: float}> $items
	 * @return array{0: \selling\Sale, 1: array<string, \payment\Payment>, 2: \thirdParty\ThirdParty}
	 */
	private function createEnteredPayments(array $amounts, array $items = self::ITEMS_VAT): array {

		[$eSale, $eThirdParty] = $this->createSaleOfNextYear(\structure\Configuration::CASH, $items);
		$payments = [];

		foreach($amounts as $date => $amount) {
			$this->setClock($date.' 10:00:00');
			[$payments[$date], ] = $this->reconcileEntered($this->createPayment($eSale, $amount, $this->getMethodTransfer()), $amount, $eThirdParty);
		}

		return [$eSale, $payments, $eThirdParty];

	}

	private function flipVatOn(string $date, int|string $document, float $amount): void {

		$this->setClock($date.' 10:00:00');
		$this->flipVat((string)$document, $amount);

	}

	/** La TVA que l'écran du mois du règlement demande de passer. */
	private function getVatRead(\payment\Payment $ePayment): ?float {
		return $this->readPayment($ePayment)['vatWaiting'] ?? NULL;
	}

	/** @return list<float> Ce que chaque mois déclare de plus */
	private function getDeclaredSince(array $before, array $dates): array {
		return array_map(fn(float $tax, float $taxBefore) => round($tax - $taxBefore, 2), $this->getDeclaredTaxes($dates), $before);
	}

	/** Une partie de la TVA du règlement passée à la main : l'import, qui écrirait sa part entière, laisse le reste à vérifier. */
	public function testPartOfTheVatEntered(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$eSale, $eThirdParty] = $this->createSaleOfNextYear(\structure\Configuration::CASH);
		[$ePayment, ] = $this->reconcileEntered($this->createPayment($eSale, 60.00, $this->getMethodTransfer()), 60.00, $eThirdParty);

		$this->flipVat((string)$eSale['document'], 4.00);
		$this->assertEquals(6.00, $this->readPayment($ePayment)['vatWaiting'] ?? NULL, 'le reste avant l\'import de la vente');

		$this->setClock('2027-02-05 10:00:00');
		$this->importSales('2027-01-10', 'sale');
		$this->setClock('2026-12-20 10:00:00');

		$this->assertEquals([self::TO_CHECK, 6.00], [$this->getState($ePayment), $this->readPayment($ePayment)['vatWaiting'] ?? NULL], 'le même après lui');
		$this->importSales('2026-12-20', 'sale');
		$this->assertEquals(NULL, $this->getHash($ePayment), 'l\'import n\'écrit rien');

		$this->flipVat((string)$eSale['document'], 6.00);
		$this->assertEquals(self::HIDDEN, $this->getState($ePayment), 'le reste passé, rien à vérifier');

	}

	/**
	 * La TVA passée à la main ne va qu'aux règlements dont une pièce a l'argent sans en déclarer la TVA. Le premier est à
	 * importer, l'import a écrit la TVA du premier, ou la pièce du premier l'a collectée : elle est celle du second.
	 */
	public function testVatEnteredGoesToThePaymentsWithoutTheirs(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach(['à importer', 'sa TVA importée', 'sa pièce collecte'] as $first) {

			[$eSale, $eThirdParty] = $this->createSaleOfNextYear(\structure\Configuration::CASH);
			$before = array_sum($this->getDeclaredTaxes(['2026-12-01', '2027-01-01']));

			$ePaymentFirst = \payment\PaymentLib::getById($this->createPayment($eSale, 36.00, $this->getMethodTransfer())['id']);
			$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 36.00, 'Virement du décor FEC');
			$this->createReconciliation(\payment\Payment::SALE, $ePaymentFirst, $eCashflow);

			if($first === 'sa TVA importée') {
				$this->attachFec($eCashflow, '411', 36.00, $eThirdParty);
			} else if($first === 'sa pièce collecte') {
				$this->link($eCashflow, $this->createEntry(\journal\JournalSetting::HASH_LETTER_FEC_IMPORT, [
					[\journal\Operation::DEBIT, \account\AccountSetting::BANK_ACCOUNT_CLASS, 36.00],
					[\journal\Operation::CREDIT, '411', 30.00],
					[\journal\Operation::CREDIT, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, 6.00],
				], $eThirdParty));
			}

			$this->setClock('2027-02-05 10:00:00');
			$this->importSales('2027-01-10', 'sale');
			$this->setClock('2026-12-21 10:00:00');

			if($first === 'sa TVA importée') {
				$this->importSales('2026-12-21', 'sale');
				$this->assertDecorPresent($this->getHash($ePaymentFirst) !== NULL, 'la TVA du premier est importée');
			}

			[$ePayment, ] = $this->reconcileEntered($this->createPayment($eSale, 36.00, $this->getMethodTransfer()), 36.00, $eThirdParty);
			$this->assertEquals('à importer', $this->getState($ePayment, withClosing: FALSE), $first.' : le second a sa TVA à écrire');

			// Un autre mois que le leur : le premier reçu passerait d'abord
			$this->flipVatOn('2027-01-05', $eSale['document'], 6.00);
			$this->setClock('2026-12-21 10:00:00');
			$this->assertEquals(self::HIDDEN, $this->getState($ePayment), $first.' : passée à la main, il n\'a plus rien');

			$this->importSales('2026-12-21', 'sale');
			$this->assertEquals(NULL, $this->getHash($ePayment), $first.' : l\'import n\'écrit rien pour lui');

			$this->assertEquals(
				($first === 'sa pièce collecte') ? 6.00 : 12.00,
				round(array_sum($this->getDeclaredTaxes(['2026-12-01', '2027-01-01'])) - $before, 2),
				$first.' : la TVA des deux règlements, une fois chacune, sans celle d\'une pièce sans taux'
			);

		}

	}

	/** Reçu dans un exercice en trésorerie, le premier règlement a sa TVA déclarée par sa recette : celle passée à la main est au second. */
	public function testVatEnteredAfterACashFinancialYear(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$eSale, $eThirdParty] = $this->createSaleOfNextYear(\structure\Configuration::CASH);
		$this->reconcileEntered($this->createPayment($eSale, 60.00, $this->getMethodTransfer()), 60.00, $eThirdParty);
		$this->setCashYear($this->getFinancialYear(), \financialYear\FinancialYear::OPEN);

		$this->setClock('2027-02-10 10:00:00');
		$this->importSales('2027-01-10', 'sale');
		[$ePayment, ] = $this->reconcileEntered($this->createPayment($eSale, 60.00, $this->getMethodTransfer()), 60.00, $eThirdParty);
		$this->assertEquals('à importer', $this->getState($ePayment, withClosing: FALSE), 'le second a sa TVA à écrire');

		// Un autre mois que ceux des deux règlements : le premier reçu passerait d'abord
		$this->flipVatOn('2027-01-20', $eSale['document'], 10.00);
		$this->assertEquals(self::HIDDEN, $this->getState($ePayment, withClosing: FALSE), 'passée à la main, il n\'a plus rien');

	}

	/** Déplacée du 44588 au 44587 sous le numéro de la vente, la TVA n'est pas déclarée : elle reste à vérifier. */
	public function testVatMovedIsNotEntered(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$eSale, $eThirdParty] = $this->createSaleOfNextYear(\structure\Configuration::CASH);
		[$ePayment, ] = $this->reconcileEntered($this->createPayment($eSale, 120.00, $this->getMethodTransfer()), 120.00, $eThirdParty);

		$this->createFlip((string)$eSale['document'], [
			[\journal\Operation::DEBIT, \account\AccountSetting::VAT_SELL_PENDING_CLASS, 20.00],
			[\journal\Operation::CREDIT, \account\AccountSetting::VAT_CHARGES_TO_COLLECT_CLASS, 20.00],
		]);

		$this->assertEquals([self::TO_CHECK, 20.00], [$this->getState($ePayment), $this->readPayment($ePayment)['vatWaiting'] ?? NULL], 'avant l\'import de la vente');

		$this->createFlip((string)$eSale['document'], [
			[\journal\Operation::DEBIT, \account\AccountSetting::VAT_CHARGES_TO_COLLECT_CLASS, 20.00],
			[\journal\Operation::CREDIT, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, 20.00],
		]);

		$this->assertEquals(self::HIDDEN, $this->getState($ePayment), 'sortie du 44587, elle est déclarée');

		// La moitié réglée est déclarée, et l'autre moitié, déplacée, n'est pas la sienne
		[$eSale, $eThirdParty] = $this->createSaleOfNextYear(\structure\Configuration::CASH);
		[$ePayment, ] = $this->reconcileEntered($this->createPayment($eSale, 60.00, $this->getMethodTransfer()), 60.00, $eThirdParty);
		$this->flipVat((string)$eSale['document'], 10.00);

		$this->setClock('2027-02-05 10:00:00');
		$this->importSales('2027-01-10', 'sale');
		$this->setClock('2026-12-20 10:00:00');

		$this->createFlip((string)$eSale['document'], [
			[\journal\Operation::DEBIT, \account\AccountSetting::VAT_SELL_PENDING_CLASS, 10.00],
			[\journal\Operation::CREDIT, \account\AccountSetting::VAT_CHARGES_TO_COLLECT_CLASS, 10.00],
		]);

		$this->assertEquals(self::HIDDEN, $this->getState($ePayment), 'la TVA du règlement est déjà déclarée');

	}

	/**
	 * Un avoir rendu avant sa date : la TVA de la vente ne se reprend qu'à la plus tardive des deux (CGI, art. 272, 1), et rien
	 * n'est demandé avant elle, ni montant ni compte. Son exercice venu, elle attend comme une autre.
	 */
	public function testRefundBeforeTheFinancialYearOfItsCreditNote(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([\financialYear\FinancialYear::OPEN, \financialYear\FinancialYear::CLOSE] as $status) {

			$this->setAccrualNextYear(\structure\Configuration::CASH);

			$eSale = $this->createSaleWithItems([[-60.00, 20.0]], ['hasVat' => TRUE, 'deliveredAt' => '2027-01-10'], withPayment: FALSE);
			$eThirdParty = $this->createThirdParty();
			\selling\Customer::model()->update($eSale['customer'], ['thirdParty' => $eThirdParty]);

			[$ePayment, ] = $this->reconcileEntered($this->createPayment($eSale, -60.00, $this->getMethodTransfer()), -60.00, $eThirdParty);

			$ePaymentRead = $this->readPayment($ePayment);
			$this->assertEquals([NULL, NULL, []], [$ePaymentRead['vatWaiting'] ?? NULL, $ePaymentRead['vatAdvance'] ?? NULL, $ePaymentRead['operations']], '2026 '.$status.' : aucune TVA à l\'écran');
			$this->assertEquals(NULL, $this->getAtClosing($ePayment)['vatWaiting'] ?? NULL, '2026 '.$status.' : ni à la clôture');
			$this->assertFalse(str_contains($this->getReasonText($ePayment), '445'), '2026 '.$status.' : ni compte à passer');

			$this->setStatus($status);
			$this->setClock('2027-02-05 10:00:00');
			$this->importSales('2027-01-10', 'sale');
			$this->assertDecorPresent(\selling\SaleLib::getById($eSale['id'])['accountingHash'] !== NULL, '2026 '.$status.' : l\'avoir est importé en janvier');

			if($status === \financialYear\FinancialYear::CLOSE) {
				$this->assertEquals([10.00, 10.00], $this->getVatNextYear($ePayment, '2027-01-01'), 'l\'avoir importé, sa TVA est restée en attente');

				$declared = $this->getDeclaredTaxes(['2027-01-01'])[0];
				$this->setClock('2027-01-10 10:00:00');
				$this->flipVat((string)$eSale['document'], -10.00);
				$this->assertEquals([[NULL, NULL], -10.00], [$this->getVatNextYear($ePayment, '2027-01-01'), round($this->getDeclaredTaxes(['2027-01-01'])[0] - $declared, 2)], 'passée à la date de l\'avoir, elle est reprise en janvier');
			} else {
				$this->setClock('2026-12-20 10:00:00');
				$this->assertEquals('à importer', $this->getState($ePayment, withClosing: FALSE), 'l\'avoir importé, l\'import a sa TVA à écrire');
			}

		}

	}

	/** Un achat que le fournisseur rembourse avant son avoir : rien n'est demandé non plus. */
	public function testPurchaseRefundedBeforeTheFinancialYearOfItsCreditNote(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setAccrualNextYear(\structure\Configuration::CASH);
		$this->setAdminOnline();

		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC');
		$eReconciliation = new \bank\Reconciliation([
			'cashflow' => $eCashflow,
			'source' => \bank\Reconciliation::INVOICING,
			'invoicing' => $this->createInvoicingIn(-120.00, 20.0, ['type' => 381, 'date' => '2027-01-10', 'paymentAmount' => 0.0] + self::VAT_DUE_ON_PAYMENT),
			'paymentMethod' => $this->getMethodTransfer(),
			'amount' => 120.00,
		]);
		\bank\ReconciliationLib::create($eReconciliation);
		$ePayment = \payment\PaymentLib::getById(\bank\ReconciliationLib::getById($eReconciliation['id'])['payment']['id']);

		$this->attachFec($eCashflow, '401', 120.00, $this->createThirdParty());

		$ePaymentRead = $this->readPayment($ePayment);
		$this->assertDecorPresent($ePaymentRead['cashflowEntry'] !== NULL, 'l\'écriture enregistre le remboursement');
		$this->assertEquals([NULL, NULL, []], [$ePaymentRead['vatWaiting'] ?? NULL, $ePaymentRead['vatAdvance'] ?? NULL, $ePaymentRead['operations']], 'aucune TVA à l\'écran');
		$this->assertFalse(str_contains($this->getReasonText($ePayment), '445'), 'ni compte à passer');
		$this->assertEquals(NULL, $this->getAtClosing($ePayment)['vatWaiting'] ?? NULL, 'ni à la clôture');

	}

	/**
	 * La phrase dit la TVA de chaque taux, que la déclaration lit à part. Une part passée à la main ne dit pas son taux : seul
	 * le total du reste est sûr. Un document sans numéro est nommé sans lui.
	 */
	public function testRatesOfTheAdvance(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setAccrualNextYear(\structure\Configuration::CASH);

		$eSale = $this->createSaleWithItems([[60.00, 20.0], [105.50, 5.5]], ['hasVat' => TRUE, 'deliveredAt' => '2027-01-10'], withPayment: FALSE);
		$eThirdParty = $this->createThirdParty();
		\selling\Customer::model()->update($eSale['customer'], ['thirdParty' => $eThirdParty]);
		[$ePayment, ] = $this->reconcileEntered($this->createPayment($eSale, 165.50, $this->getMethodTransfer()), 165.50, $eThirdParty);
		$getText = fn() => strip_tags($this->getReasonText($ePayment));

		$this->assertTextEnds(self::getAdvanceText('la vente '.$eSale['document'], '10,00 € à 20 % et 5,50 € à 5,5 %'), $getText(), 'deux taux');

		\selling\Sale::model()->update($eSale, ['document' => NULL]);
		$this->assertTextEnds(self::getAdvanceText('la vente', '10,00 € à 20 % et 5,50 € à 5,5 %'), $getText(), 'une vente sans numéro');
		\selling\Sale::model()->update($eSale, ['document' => $eSale['document']]);

		// Une seule des deux lignes passée : l'autre reste à vérifier, et l'import n'écrit pas la première une seconde fois
		$this->flipVat((string)$eSale['document'], 10.00);
		$this->assertTextEnds(self::getAdvanceText('la vente '.$eSale['document'], '5,50 €'), $getText(), 'un taux oublié, le total du reste');

		$this->setClock('2027-02-05 10:00:00');
		$this->importSales('2027-01-10', 'sale');
		$this->setClock('2026-12-28 10:00:00');
		$this->importSales('2026-12-20', 'sale');
		$this->assertEquals([NULL, self::TO_CHECK, 5.50], [$this->getHash($ePayment), $this->getState($ePayment), $this->readPayment($ePayment)['vatWaiting'] ?? NULL], 'un taux oublié, la vente importée');

	}

	/** Ce que la ligne demande de passer pour un acompte. */
	private static function getAdvanceText(string $document, string $amount): string {
		return 'déclarez à la date de l\'opération la TVA de '.$document.', '.$amount.', au débit du 44588 et au crédit du 44571';
	}

	private function getDeclaredTaxes(array $dates): array {
		return array_map(fn(string $date) => (float)$this->getDeclaredSales($date)['tax'], $dates);
	}

	/** L'exercice de la vente n'est pas encore créé : la TVA est due tout autant. */
	public function testPaymentBeforeAFinancialYearNotCreated(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setClock('2027-12-20 10:00:00');
		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
		$this->setVatChargeability(\structure\Configuration::CASH);
		$this->setAdminOnline();

		$this->assertDecorPresent(\financialYear\FinancialYearLib::getFinancialYearForDate('2028-01-10', \financialYear\FinancialYearLib::getAll())->empty(), 'aucun exercice 2028');

		$eSale = $this->createSaleWithItems(self::ITEMS_VAT, ['hasVat' => TRUE, 'deliveredAt' => '2028-01-10'], withPayment: FALSE);
		$eThirdParty = $this->createThirdParty();
		\selling\Customer::model()->update($eSale['customer'], ['thirdParty' => $eThirdParty]);
		$payment = $this->reconcileEntered($this->createPayment($eSale, 120.00, $this->getMethodTransfer()), 120.00, $eThirdParty);

		$this->assertEquals([self::TO_CHECK, 20.00], [$this->getState($payment[0]), $this->getAtClosing($payment[0])['vatWaiting'] ?? NULL], 'à vérifier, à l\'écran et à la clôture');

	}

	/**
	 * Le même règlement, laissé sans sa TVA à la clôture de 2026 : la vente importée la met en attente, et l'import n'écrit
	 * plus en 2026. L'écran de janvier et la clôture de 2027 la montrent, jusqu'à ce que la structure la passe.
	 */
	public function testVatWaitingOfAClosedFinancialYear(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$eSale, $eThirdParty] = $this->createSaleOfNextYear(\structure\Configuration::CASH);
		$payment = $this->reconcileEntered($this->createPayment($eSale, 120.00, $this->getMethodTransfer()), 120.00, $eThirdParty);

		// Une facture de 2026, que la clôture de 2026 montre déjà
		$eInvoice = $this->createInvoice($this->createSaleWithItems(self::ITEMS_VAT, ['hasVat' => TRUE], withPayment: FALSE));
		$this->importSales('2026-12-20');
		$paymentInvoice = $this->reconcileEntered($this->createPayment($eInvoice, 120.00, $this->getMethodTransfer()), 120.00, $this->createThirdParty());
		$this->assertDecorPresent(($this->getAtClosing($paymentInvoice[0])['vatWaiting'] ?? NULL) === 20.00, 'la clôture de 2026 montre la TVA de la facture');

		$this->setStatus(\financialYear\FinancialYear::CLOSE);
		$this->setClock('2027-02-05 10:00:00');

		$this->assertEquals([NULL, NULL], $this->getVatNextYear($payment[0], '2027-01-01'), 'la vente pas encore importée, rien n\'attend');

		$this->importSales('2027-01-10', 'sale');

		$this->assertEquals([20.00, 20.00], $this->getVatNextYear($payment[0], '2027-01-01'), 'la vente importée, à l\'écran de janvier et à la clôture de 2027');
		$this->assertEquals([NULL, 20.00], $this->getVatNextYear($payment[0], '2027-02-01'), 'février ne la répète pas');
		$this->assertEquals([NULL, NULL], $this->getVatNextYear($paymentInvoice[0], '2027-01-01'), 'ni la TVA que la clôture de 2026 a montrée');

		$this->flipVat((string)$eSale['document'], 20.00);

		$this->assertEquals([NULL, NULL], $this->getVatNextYear($payment[0], '2027-01-01'), 'passée en 2027, elle n\'attend plus');

	}

	/**
	 * Un exercice clos ne montre au suivant que la TVA d'un règlement déjà en comptabilité par une autre écriture que l'import :
	 * ni celle d'un règlement que l'import a écrit ou que rien n'a enregistré, ni celle d'une vente payée l'année suivante, ni
	 * celle d'un exercice tenu en trésorerie, dont la déclaration lit l'encaissement.
	 */
	public function testNothingOfAClosedFinancialYearToCheck(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$eSaleNextYear, ] = $this->createSaleOfNextYear(\structure\Configuration::CASH);
		$createSale = fn(string $date) => $this->createSaleWithItems(self::ITEMS_VAT, ['hasVat' => TRUE, 'deliveredAt' => $date], withPayment: FALSE);
		$pay = function(\selling\Sale|\selling\Invoice $eDocument): \payment\Payment {
			$ePayment = $this->createPayment($eDocument, 120.00, $this->getMethodTransfer());
			$this->createReconciliation($ePayment['source'], $ePayment, $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC'));
			return $ePayment;
		};

		$eInvoiceDecember = $this->createInvoice($createSale('2026-12-20'));
		$payments = ['réglé et importé en décembre' => $pay($this->createInvoice($createSale('2026-12-20'))), 'importé avant l\'exercice de sa vente' => $pay($eSaleNextYear)];

		$this->importSales('2026-12-20');
		$this->importSales('2026-12-20', 'sale');

		foreach($payments as $label => $ePayment) {
			$this->assertDecorPresent($this->getHash($ePayment) !== NULL, $label);
		}

		$payments['jamais importé'] = $pay($createSale('2027-01-10'));

		$eSaleEntered = $createSale('2027-01-10');
		$eThirdParty = $this->createThirdParty();
		\selling\Customer::model()->update($eSaleEntered['customer'], ['thirdParty' => $eThirdParty]);
		[$ePaymentEntered, ] = $this->reconcileEntered($this->createPayment($eSaleEntered, 120.00, $this->getMethodTransfer()), 120.00, $eThirdParty);

		$eFinancialYearClosed = $this->getFinancialYear();
		$this->setStatus(\financialYear\FinancialYear::CLOSE);

		$this->setClock('2027-01-12 10:00:00');
		$payments['reçu après la clôture'] = $pay($eInvoiceDecember);

		$this->setClock('2027-02-05 10:00:00');

		foreach(['avant', 'après'] as $moment) {

			foreach($payments as $label => $ePayment) {
				$this->assertEquals([FALSE, FALSE], $this->isShownNextYear($ePayment), $label.', '.$moment.' l\'import de janvier');
			}

			$this->importSales('2027-01-10');
			$this->importSales('2027-01-10', 'sale');

		}

		$this->assertEquals([TRUE, TRUE], $this->isShownNextYear($ePaymentEntered), 'déjà en comptabilité par la pièce d\'un FEC');

		$this->setCashYear($eFinancialYearClosed, \financialYear\FinancialYear::CLOSE);

		$this->assertEquals([FALSE, FALSE], $this->isShownNextYear($ePaymentEntered), 'l\'exercice clos en trésorerie');

	}

	/**
	 * La ligne d'un règlement dit l'acompte ou l'écart que l'import écrira. Une écriture a déjà l'argent : elle ne les dit
	 * plus, qu'elle demande de vérifier ou que l'import n'ait que la TVA à écrire.
	 */
	public function testRowOfAnEnteredPayment(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([\payment\Payment::SALE, \payment\Payment::INVOICE] as $source) {

			[$eSale, $eThirdParty] = $this->createSaleOfNextYear(\structure\Configuration::CASH);
			$this->setClock('2027-01-10 10:00:00');
			$eDocument = ($source === \payment\Payment::SALE) ? $eSale : $this->createInvoice($eSale);
			$this->setClock('2026-12-20 10:00:00');
			$ePayment = \payment\PaymentLib::getById($this->createPayment($eDocument, 120.00, $this->getMethodTransfer())['id']);
			$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC');
			$this->createReconciliation($source, $ePayment, $eCashflow);

			$this->assertRowEntered($ePayment, fn() => $this->attachFec($eCashflow, '411', 120.00, $eThirdParty), self::ROW_ADVANCE.' 4191', 'déclarez à la date de l\'opération', 'vente de l\'exercice suivant, réglée par '.$source);

		}

		// Son document importé avant elle, la même ligne ne propose que la TVA
		[$eSale, $eThirdParty] = $this->createSaleOfNextYear(\structure\Configuration::CASH);
		$ePayment = $this->reconcileEntered($this->createPayment($eSale, 120.00, $this->getMethodTransfer()), 120.00, $eThirdParty)[0];
		$this->setClock('2027-02-05 10:00:00');
		$this->importSales('2027-01-10', 'sale');
		$this->setClock('2026-12-20 10:00:00');
		$this->assertEquals('à importer', $this->getState($ePayment, withClosing: FALSE), 'la vente importée, décembre n\'a que la TVA à écrire');

		$this->setAccrualNextYear(\structure\Configuration::CASH);
		[$ePayment, $eCashflow] = $this->createPurchaseReconciled(['date' => '2027-01-10'] + self::VAT_DUE_ON_PAYMENT);
		$this->assertRowEntered($ePayment, fn() => $this->attachFec($eCashflow, '401', -120.00), self::ROW_ADVANCE.' 409', 'vérifiez l\'achat', 'achat de l\'exercice suivant');

		foreach([
			[\financialYear\FinancialYear::CASH, new \thirdParty\ThirdParty(), self::TO_CHECK, 'vérifiez la vente'],
			[\financialYear\FinancialYear::ACCRUAL, $this->createThirdParty(), 'à importer', NULL],
		] as [$accountingType, $eThirdParty, $state, $text]) {

			$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, $accountingType, TRUE);
			$this->setVatChargeability(\structure\Configuration::CASH);

			[, $ePayment] = $this->createInvoiceReconciled(self::ITEMS_VAT, 118.00);
			$eCashflow = \bank\CashflowLib::getById($ePayment['cashflow']['id']);

			if($accountingType === \financialYear\FinancialYear::ACCRUAL) {
				$this->importSales($this->getFinancialYear()['startDate']);
			}

			$this->assertRowEntered($ePayment, fn() => $this->attachFec($eCashflow, '411', 118.00, $eThirdParty), self::ROW_GAP.' 2,00 €', $text, 'écart de 2,00 €, '.$accountingType);
			$this->assertEquals($state, $this->getState($ePayment, withClosing: FALSE), 'écart de 2,00 €, '.$accountingType);

		}

	}

	/** La ligne dit ce texte avant l'écriture ; après elle, seulement ce qui reste à faire. */
	private function assertRowEntered(\payment\Payment $ePayment, \Closure $attach, string $before, ?string $after, string $label): void {

		$this->assertTrue(str_contains($this->getRow($this->readPayment($ePayment)), $before), $label.' : à importer, la ligne dit ce que l\'import écrira');

		$attach();

		$ePaymentRead = $this->readPayment($ePayment);

		$this->assertDecorPresent($ePaymentRead['cashflowEntry'] !== NULL, $label.' : l\'écriture enregistre le règlement');

		if($after !== NULL) {
			$this->assertTrue(str_contains($this->getRow($ePaymentRead), $after), $label.' : la ligne demande de vérifier');
		}

	}

	/** Aux débits, la vente écrit sa TVA au collecté : une écriture de plus à la main la déclarerait deux fois, rien n'est demandé. */
	public function testPaymentBeforeTheFinancialYearOfItsSaleOnDebits(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$eSale, $eThirdParty] = $this->createSaleOfNextYear(\structure\Configuration::DEBIT);
		$payment = $this->reconcileEntered($this->createPayment($eSale, 120.00, $this->getMethodTransfer()), 120.00, $eThirdParty);

		$this->assertEquals(self::HIDDEN, $this->getState($payment[0]), 'rien à vérifier');
		$this->importSales('2026-12-20', 'sale');
		$this->assertEquals(NULL, $this->getHash($payment[0]), 'l\'import n\'écrit rien');

	}

	/** L'acompte d'un achat livré l'exercice suivant : la déduction attend la facture, rien n'est demandé. */
	public function testPurchasePaidBeforeItsFinancialYear(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setAccrualNextYear(\structure\Configuration::CASH);

		[$ePayment, $eCashflow] = $this->createPurchaseReconciled(['date' => '2027-01-10'] + self::VAT_DUE_ON_PAYMENT);
		$this->attachFec($eCashflow, '401', -120.00, $this->createThirdParty());

		$ePaymentAdvance = \payment\PaymentLib::getById($ePayment['id']);
		$ePaymentAdvance['invoicing'] = InvoicingLib::getByIds([$ePaymentAdvance['invoicing']['id']])->first();
		$ePaymentAdvance['cashflow'] = \bank\CashflowLib::getById($eCashflow['id']);
		$this->assertDecorPresent(FecPaymentLib::isAdvancePayment($ePaymentAdvance), 'l\'achat est payé avant son exercice');

		$ePaymentRead = $this->readPayment($ePayment);
		$this->assertEquals([NULL, []], [$ePaymentRead['vatWaiting'] ?? NULL, $ePaymentRead['operations']], 'aucune TVA à déduire n\'est demandée');
		$this->assertTrue($this->getAtClosing($ePayment)->empty() or $this->getAtClosing($ePayment)['vatWaiting'] === NULL, 'ni à la clôture');

	}

	/** L'écriture de la banque a elle-même collecté la TVA du règlement : elle n'est pas demandée une seconde fois. */
	public function testVatOfTheEntryBeforeTheFinancialYearOfItsSale(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$eSale, $eThirdParty] = $this->createSaleOfNextYear(\structure\Configuration::CASH);

		$ePayment = $this->createPayment($eSale, 120.00, $this->getMethodTransfer());
		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC');

		$this->createReconciliation(\payment\Payment::SALE, $ePayment, $eCashflow);
		$this->link($eCashflow, $this->createEntry(\journal\JournalSetting::HASH_LETTER_FEC_IMPORT, [
			[\journal\Operation::DEBIT, \account\AccountSetting::BANK_ACCOUNT_CLASS, 120.00],
			[\journal\Operation::CREDIT, '411', 100.00],
			[\journal\Operation::CREDIT, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, 20.00],
		], $eThirdParty));

		$this->assertEquals(self::HIDDEN, $this->getState($ePayment), 'rien à vérifier');
		$this->importSales('2026-12-20', 'sale');
		$this->assertEquals(NULL, $this->getHash($ePayment), 'l\'import n\'écrit rien');

	}

	/** Exercice ouvert à l'engagement : la clôture signale la TVA d'un règlement qui reste à importer, jusqu'à son import. */
	public function testClosingShowsTheVatToImport(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
		$this->setVatChargeability(\structure\Configuration::CASH);

		[$ePayment, $eCashflow] = $this->createPaymentReconciled(TRUE);
		$cOperation = $this->attachFec($eCashflow, '411', 120.00, $this->createThirdParty());

		$this->assertFalse($this->isShownAtClosing($ePayment), 'la facture reste à importer avant');

		$this->importSales($this->getFinancialYear()['startDate']);

		// Au nom du client, la pièce ne laisse à vérifier que la TVA
		\journal\Operation::model()->whereHash($cOperation->first()['hash'])->update(['thirdParty' => $this->getCustomerThirdParty($ePayment)]);

		$this->assertEquals(20.00, $this->getVatAtClosing($ePayment), 'la TVA du règlement est à importer');
		$this->assertEquals(\financialYear\ClosingLib::STATUS_WATCH, $this->getClosingCheck('paymentEntered')['status'] ?? NULL, 'le point ne bloque pas');

		$this->importSales($ePayment['paidAt']);

		$this->assertFalse($this->isShownAtClosing($ePayment), 'importée, elle n\'y est plus');

	}

	/**
	 * Une fois la seule TVA du règlement importée, la pièce du FEC ne se supprime plus avant elle, par le journal comme par
	 * le retrait du FEC. La TVA supprimée, le règlement redevient à importer et la pièce se supprime.
	 */
	public function testEntryIsKeptWhileItsVatIsImported(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
		$this->setVatChargeability(\structure\Configuration::CASH);

		foreach(['rapproché : ' => TRUE, 'rapprochement retiré : ' => FALSE] as $label => $isReconciled) {

			[$ePayment, $eCashflow] = $this->createPaymentReconciled(TRUE);

			if($isReconciled === FALSE) {
				\bank\ReconciliationLib::deleteByPayment($ePayment);
			}

			$cOperation = $this->attachFec($eCashflow, '411', 120.00, $this->createThirdParty());

			$eImport = $this->createImport($cOperation);
			$getRefusal = fn() => \financialYear\ImportLib::getWithdrawal($eImport, $this->getFinancialYear())['refusals']['vatSettlement'] ?? 0;

			$this->assertEquals(0, $getRefusal(), $label.'sans TVA importée, rien ne retient le FEC');

			$this->importSales($this->getFinancialYear()['startDate']);
			$this->importSales($ePayment['paidAt']);

			$hashVat = $this->getHash($ePayment);

			if($this->assertDiffer(NULL, $hashVat, $label.'la TVA est importée') === FALSE) {
				return;
			}

			$this->assertEquals(1, $getRefusal(), $label.'le retrait du FEC est refusé');

			$this->assertEquals(\FailAction::class.' journal\\Operation::deleteVatSettlement', $this->executePageAction('journal/operation:doDelete', ['id' => $cOperation->first()['id']]), $label.'le journal refuse');
			$this->assertEquals(2, \journal\Operation::model()->whereHash($cOperation->first()['hash'])->count(), $label.'la pièce est entière');

			$this->assertEquals(\ReloadAction::class, $this->executePageAction('journal/operation:doDelete', ['id' => $this->getOperation((string)$hashVat)['id']]), $label.'la TVA se supprime');

			$this->assertEquals([NULL, NULL], [$this->getHash($ePayment), $this->readPayment($ePayment)['ignoredReason']], $label.'le règlement est de nouveau à importer');
			$this->assertEquals(\bank\Cashflow::ALLOCATED, \bank\CashflowLib::getById($eCashflow['id'])['status'], $label.'l\'opération bancaire garde son état');

			$this->assertEquals(\ReloadAction::class, $this->executePageAction('journal/operation:doDelete', ['id' => $cOperation->first()['id']]), $label.'la pièce se supprime ensuite');

		}

	}

	/**
	 * L'écriture importée d'un règlement rapproché se modifie au livre-journal, son libellé puis ses montants. Sa ligne de
	 * banque est retirée puis réécrite : elle garde le montant de ce règlement. Quand l'opération bancaire en règle un
	 * second, la part du second reste prise, qu'elle soit écrite en banque ou seulement au livre des recettes.
	 */
	public function testImportedSettlementIsUpdated(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			'à l\'engagement' => [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL],
			'en trésorerie' => [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH],
			'au livre des recettes' => [\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::CASH],
		] as $tenue => [$accountingMode, $accountingType]) {

			$this->setTenue($accountingMode, $accountingType, FALSE);

			foreach([
				'seul sur l\'opération' => NULL,
				'avec un second règlement' => 80.00,
			] as $label => $amountOther) {

				$label = $tenue.', '.$label;

				$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00 + ($amountOther ?? 0.0), 'Virement du décor FEC');
				$ePayment = $this->reconcile($eCashflow, 120.00);
				$ePaymentOther = ($amountOther === NULL) ? NULL : $this->reconcile($eCashflow, $amountOther);

				$this->importSales($ePayment['paidAt']);

				$hash = (string)$this->getHash($ePayment);
				$getOther = fn(): array => ($ePaymentOther === NULL) ? [] : $this->readLines((string)$this->getHash($ePaymentOther));
				$other = $getOther();

				$this->assertDecorPresent($hash !== '' and ($ePaymentOther === NULL or $other !== []), $label.' : les règlements sont importés');

				foreach([
					'le libellé' => [120.00],
					'les montants' => [100.00, 20.00],
				] as $change => $amounts) {

					$labelCase = $label.', '.$change.' : ';

					$this->assertEquals(\ViewAction::class, $this->executePageAction('journal/operation:doUpdate', $this->getUpdateInput($hash, $eCashflow, $amounts, 'Libellé corrigé, '.$change)), $labelCase.'la modification est enregistrée');

					$lines = $this->readLines($hash);
					$linesBank = array_filter($lines, fn(array $line) => str_starts_with($line[0], \account\AccountSetting::BANK_ACCOUNT_CLASS));

					$this->assertEquals([[\journal\Operation::DEBIT, 120.00]], array_map(fn(array $line) => [$line[1], $line[2]], array_values($linesBank)), $labelCase.'la banque est au montant de ce règlement');
					$this->assertEquals(
						array_map(fn(float $amount) => [\journal\Operation::CREDIT, $amount, 'Libellé corrigé, '.$change], $amounts),
						array_map(fn(array $line) => [$line[1], $line[2], $line[3]], array_values(array_diff_key($lines, $linesBank))),
						$labelCase.'les autres lignes sont celles du formulaire'
					);

					$this->assertEquals($other, $getOther(), $labelCase.'l\'écriture du second règlement ne change pas');
					$this->assertEquals(0.0, \bank\CashflowLib::getReconciliationMissing($eCashflow['id']), $labelCase.'il ne reste rien à rapprocher');

				}

			}

		}

	}

	/**
	 * La pièce qui enregistre déjà un règlement, son compte puis son libellé corrigés au livre-journal : sa ligne de banque
	 * est retirée puis réécrite au même montant, même quand elle n'est qu'une part de l'opération ou qu'une seconde pièce
	 * en a le reste. Un autre total est refusé, l'argent de l'opération étant pris. Une pièce qui n'enregistre pas le
	 * règlement ne prend pas sa part.
	 */
	public function testEnteredPieceIsUpdated(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			'à l\'engagement' => [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL],
			'en trésorerie' => [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH],
			'au livre des recettes' => [\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::CASH],
		] as $tenue => [$accountingMode, $accountingType]) {

			$this->setTenue($accountingMode, $accountingType, FALSE);

			$accountNumber = ($accountingType === \financialYear\FinancialYear::ACCRUAL) ? '411' : self::ACCOUNT_SALE;
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			// Le livre des recettes ramène la ligne au compte entier, les deux autres tenues gardent le compte détaillé
			$accountNumberUpdated = $isCashReceipts ? '758' : $accountNumber;
			$accountLabel = $isCashReceipts ? \account\AccountLabelLib::pad('758') : substr(\account\AccountLabelLib::pad($accountNumber), 0, -1).'1';
			$hashLetter = \journal\JournalSetting::HASH_LETTER_WRITE;

			foreach([
				'une pièce du FEC' => [120.00, 120.00, [120.00], \journal\JournalSetting::HASH_LETTER_FEC_IMPORT, TRUE],
				'une saisie' => [120.00, 120.00, [120.00], $hashLetter, TRUE],
				'deux pièces' => [120.00, 120.00, [70.00, 50.00], $hashLetter, TRUE],
				'une part de l\'opération' => [25.00, 20.00, [10.00], $hashLetter, TRUE],
				'une part à côté d\'une seconde pièce' => [25.00, 20.00, [10.00, 8.00], $hashLetter, TRUE],
				'une pièce qui n\'enregistre pas le règlement' => [300.00, 200.00, [100.00], $hashLetter, FALSE],
			] as $label => [$amountCashflow, $amount, $amountsEntry, $hashLetterEntry, $isEntered]) {

				$label = $tenue.', '.$label;

				$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, $amountCashflow, 'Virement du décor FEC');
				$ePayment = $this->reconcile($eCashflow, $amount);

				$hashes = [];

				foreach($amountsEntry as $amountEntry) {

					$cOperation = $this->createEntry($hashLetterEntry, [
						[\journal\Operation::DEBIT, \account\AccountSetting::BANK_ACCOUNT_CLASS, $amountEntry],
						[\journal\Operation::CREDIT, $accountNumber, $amountEntry],
					], $this->createThirdParty());

					$this->link($eCashflow, $cOperation);
					$hashes[] = $cOperation->first()['hash'];

				}

				$hash = $hashes[0];
				$other = array_map($this->readLines(...), array_slice($hashes, 1));

				$getEntered = fn(): bool => in_array($this->getState($ePayment, withClosing: FALSE), ['absent', self::TO_CHECK], TRUE);
				$this->assertEquals($isEntered, $getEntered(), $label.' : la pièce tient lieu de l\'import');

				if($isEntered) {
					$this->importSales($ePayment['paidAt']);
				}

				foreach(['le compte' => 'Pièce du décor', 'le libellé' => 'Libellé corrigé'] as $change => $description) {

					$labelCase = $label.', '.$change.' : ';

					$input = $this->getUpdateInput($hash, $eCashflow, [$amountsEntry[0]], $description);
					$input['accountNumber'][0] = $accountNumberUpdated;
					$input['accountLabel'][0] = $accountLabel;

					$this->assertEquals(\ViewAction::class, $this->executePageAction('journal/operation:doUpdate', $input), $labelCase.'la modification est enregistrée');

					$lines = array_map(fn(array $line) => str_starts_with($line[0], \account\AccountSetting::BANK_ACCOUNT_CLASS) ? [\account\AccountSetting::BANK_ACCOUNT_CLASS, $line[1], $line[2]] : $line, $this->readLines($hash));
					sort($lines);

					$expected = [[\account\AccountSetting::BANK_ACCOUNT_CLASS, \journal\Operation::DEBIT, $amountsEntry[0]], [$accountLabel, \journal\Operation::CREDIT, $amountsEntry[0], $description]];
					sort($expected);

					$this->assertEquals($expected, $lines, $labelCase.'la banque garde son montant, l\'autre ligne est celle du formulaire');
					$this->assertEquals($other, array_map($this->readLines(...), array_slice($hashes, 1)), $labelCase.'la seconde pièce ne change pas');
					$this->assertEquals([NULL, $isEntered], [$this->getHash($ePayment), $getEntered()], $labelCase.'elle en tient toujours lieu, ou pas');

				}

				$before = $this->readLines($hash);

				$this->assertTrue(str_contains($this->executePageAction('journal/operation:doUpdate', $this->getUpdateInput($hash, $eCashflow, [$amountCashflow + 10.00], 'Autre total')), 'Operation::cashflow.unbalanced'), $label.' : un autre total est refusé');
				$this->assertEquals($before, $this->readLines($hash), $label.' : la pièce refusée ne change pas');

			}

			// Comptée deux fois, l'opération garde son écriture importée, et la pièce liée ensuite son montant
			$label = $tenue.', le règlement importé avant la pièce : ';

			$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC');
			$ePayment = $this->reconcile($eCashflow, 120.00);
			$this->importSales($ePayment['paidAt']);

			$hashImport = (string)$this->getHash($ePayment);
			$import = $this->readLines($hashImport);

			$cOperation = $this->createEntry($hashLetter, [
				[\journal\Operation::DEBIT, \account\AccountSetting::BANK_ACCOUNT_CLASS, 120.00],
				[\journal\Operation::CREDIT, $accountNumber, 120.00],
			], $this->createThirdParty());

			$this->link($eCashflow, $cOperation);
			$hash = $cOperation->first()['hash'];

			$this->assertEquals(\ViewAction::class, $this->executePageAction('journal/operation:doUpdate', $this->getUpdateInput($hash, $eCashflow, [120.00], 'Libellé corrigé')), $label.'la modification est enregistrée');

			$lines = array_map(fn(array $line) => [$line[1], $line[2]], $this->readLines($hash));
			sort($lines);

			$this->assertEquals([[\journal\Operation::CREDIT, 120.00], [\journal\Operation::DEBIT, 120.00]], $lines, $label.'la pièce garde ses montants');
			$this->assertTrue(in_array('Libellé corrigé', array_column($this->readLines($hash), 3), TRUE), $label.'le libellé change');
			$this->assertEquals([$hashImport, $import], [$this->getHash($ePayment), $this->readLines($hashImport)], $label.'l\'écriture importée ne change pas');

			// Trop grande, la pièce est ramenée au reste de l'opération, qui n'est alors comptée qu'une fois. En trésorerie et au
			// livre des recettes, l'import a déjà écrit ce reste en écart : il n'en laisse rien
			foreach(['non importé' => FALSE, 'importé' => TRUE] as $label => $isImported) {

				$label = $tenue.', la pièce trop grande, le règlement '.$label.' : ';
				$isAccepted = ($isImported === FALSE or $accountingType === \financialYear\FinancialYear::ACCRUAL);

				$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 200.00, 'Virement du décor FEC');
				$ePayment = $this->reconcile($eCashflow, 120.00);

				if($isImported) {
					$this->importSales($ePayment['paidAt']);
				}

				$cOperation = $this->createEntry($hashLetter, [
					[\journal\Operation::DEBIT, \account\AccountSetting::BANK_ACCOUNT_CLASS, 200.00],
					[\journal\Operation::CREDIT, $accountNumber, 200.00],
				], $this->createThirdParty());

				$this->link($eCashflow, $cOperation);

				$hash = $cOperation->first()['hash'];
				$before = $this->readLines($hash);

				// Le second envoi trouve la pièce déjà au reste
				foreach(['ramenée au reste', 'le reste envoyé de nouveau'] as $change) {

					$action = $this->executePageAction('journal/operation:doUpdate', $this->getUpdateInput($hash, $eCashflow, [80.00], 'Le reste'));

					if($isAccepted === FALSE) {

						$this->assertTrue(str_contains($action, 'Operation::cashflow.unbalanced'), $label.$change.', refusée');
						$this->assertEquals($before, $this->readLines($hash), $label.$change.', la pièce ne change pas');

						continue;

					}

					$this->assertEquals(\ViewAction::class, $action, $label.$change.', acceptée');

					$amounts = array_map(fn(array $line) => [$line[1], $line[2]], $this->readLines($hash));
					sort($amounts);

					$this->assertEquals([[\journal\Operation::CREDIT, 80.00], [\journal\Operation::DEBIT, 80.00]], $amounts, $label.$change.', la pièce est au reste');

				}

				if($isAccepted) {

					if($isImported === FALSE) {
						$this->importSales($ePayment['paidAt']);
					}

					$this->assertTrue(is_string($this->getHash($ePayment)), $label.'le règlement est importé');
					$this->assertEquals(200.00, $this->getEnteredAmount($eCashflow), $label.'l\'argent reçu est écrit une seule fois');

					$this->assertEquals(\ViewAction::class, $this->executePageAction('journal/operation:doUpdate', $this->getUpdateInput($hash, $eCashflow, [80.00], 'Libellé corrigé')), $label.'la pièce juste se modifie encore');
					$this->assertEquals(200.00, $this->getEnteredAmount($eCashflow), $label.'et l\'argent reçu reste écrit une seule fois');

				}

			}

			// Deux pièces couvrent le règlement : le reste de la première est au sens contraire, et son montant n'est pas repris
			$label = $tenue.', deux pièces justes : ';

			$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC');
			$ePayment = $this->reconcile($eCashflow, 120.00);
			$hashes = [];

			foreach([70.00, 50.00] as $amountEntry) {

				$cOperation = $this->createEntry($hashLetter, [
					[\journal\Operation::DEBIT, \account\AccountSetting::BANK_ACCOUNT_CLASS, $amountEntry],
					[\journal\Operation::CREDIT, $accountNumber, $amountEntry],
				], $this->createThirdParty());

				$this->link($eCashflow, $cOperation);
				$hashes[] = $cOperation->first()['hash'];

			}

			$this->assertTrue(str_contains($this->executePageAction('journal/operation:doUpdate', $this->getUpdateInput($hashes[0], $eCashflow, [50.00], 'Trop petite')), 'Operation::cashflow.unbalanced'), $label.'un autre total est refusé');
			$this->assertEquals(120.00, $this->getBankAmount($eCashflow), $label.'la banque ne change pas');

			// Le rapprochement retiré avec sa facture ne prend rien, et la pièce du reste ne se complète pas de cet argent, qui
			// manque à la banque. Un second règlement reste à importer
			foreach(['seul' => NULL, 'avec un second règlement' => 80.00] as $label => $amountOther) {

				$label = $tenue.', sans rapprochement, '.$label.' : ';
				$amountEntry = 200.00 - ($amountOther ?? 0.0);

				$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 300.00, 'Virement du décor FEC');
				$ePayment = $this->reconcile($eCashflow, 100.00);
				$ePaymentOther = ($amountOther === NULL) ? NULL : $this->reconcile($eCashflow, $amountOther);

				$cOperation = $this->createEntry($hashLetter, [
					[\journal\Operation::DEBIT, \account\AccountSetting::BANK_ACCOUNT_CLASS, $amountEntry],
					[\journal\Operation::CREDIT, $accountNumber, $amountEntry],
				], $this->createThirdParty());

				$this->link($eCashflow, $cOperation);
				\bank\ReconciliationLib::deleteByPayment($ePayment);

				$this->assertEquals(self::TO_CHECK, $this->getState($ePayment, withClosing: FALSE), $label.'le règlement est à vérifier');

				$hash = $cOperation->first()['hash'];

				$this->assertTrue(str_contains($this->executePageAction('journal/operation:doUpdate', $this->getUpdateInput($hash, $eCashflow, [$amountEntry + 100.00], 'Avec la vente')), 'Operation::cashflow.unbalanced'), $label.'la pièce ne se complète pas');
				$this->assertEquals([$amountEntry, 100.00], [$this->getBankAmount($eCashflow), \bank\CashflowLib::getReconciliationMissing($eCashflow['id'])], $label.'il reste l\'argent de ce règlement');

				$this->importSales($ePayment['paidAt']);

				$this->assertEquals(NULL, $this->getHash($ePayment), $label.'ce règlement n\'est pas importé');
				$this->assertTrue($this->getEnteredAmount($eCashflow) <= 300.00, $label.'rien n\'est écrit au-delà de l\'argent reçu');

				if($ePaymentOther !== NULL) {
					$this->assertTrue(is_string($this->getHash($ePaymentOther)), $label.'le second règlement est importé');
				}

			}

		}

	}

	/** Importé avec sa banque avant que la pièce soit rattachée, le règlement a sa vente : la clôture ne le montre pas. */
	public function testPaymentAlreadyImportedIsNotShownAtClosing(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, TRUE);

		[$ePayment, $eCashflow] = $this->createPaymentReconciled(TRUE);

		$this->importSales($ePayment['paidAt']);

		$cOperation = $this->createFecBank('411', 120.00, $this->createThirdParty());

		// Le rattachement refuse une opération affectée : le doublon des reprises d'avant ce refus s'écrit en base
		$this->link($eCashflow, $cOperation);

		$this->assertEquals(2, count($this->getLinkedHashes($eCashflow)), 'l\'opération bancaire a ses deux pièces');
		$this->assertFalse($this->isShownAtClosing($ePayment), 'il n\'est pas à vérifier');

	}

	/**
	 * Une opération comptée deux fois, un règlement importé et la pièce du FEC, dont l'écriture importée est supprimée :
	 * la pièce qui reste la couvre en entier. L'opération ne redevient pas à traiter, et ni la saisie, ni le rattachement,
	 * ni un second rapprochement ne peuvent l'écrire de nouveau.
	 */
	public function testDeletedDoubleDoesNotReopenTheCashflow(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, TRUE);

		[$ePayment, $eCashflow] = $this->createDouble();

		$this->assertEquals(\ReloadAction::class, $this->executePageAction('journal/operation:doDelete', ['id' => $this->getOperation((string)$this->getHash($ePayment))['id']]), 'l\'écriture importée se supprime');

		$eCashflowRead = \bank\CashflowLib::getById($eCashflow['id']);

		$this->assertEquals(\bank\Cashflow::ALLOCATED, $eCashflowRead['status'], 'l\'opération bancaire reste affectée');
		$this->assertEquals([FALSE, FALSE], [$eCashflowRead->acceptAllocate(), $eCashflowRead->acceptReconciliate()], 'elle ne se saisit ni ne se rapproche');

		$this->assertEquals(\RedirectAction::class, $this->executePageAction('bank/cashflow:allocate', ['id' => $eCashflow['id']], 'GET'), 'le panneau de saisie ne s\'ouvre pas');
		$this->executePageAction('bank/cashflow:doAllocate', $this->getAllocateInput($eCashflow, 50.00));

		$eThirdParty = $this->createThirdParty();
		$cOperation = $this->createEntry(\journal\JournalSetting::HASH_LETTER_WRITE, [[\journal\Operation::CREDIT, self::ACCOUNT_SALE, 120.00]], $eThirdParty);
		$this->executePageAction('bank/cashflow:doAttach', ['id' => $eCashflow['id'], 'thirdParty' => $eThirdParty['id'], 'operations' => $cOperation->getIds()]);

		$this->assertEquals(120.00, $this->getBankAmount($eCashflow), 'la banque est écrite une fois');
		$this->assertEquals(ImportLib::IGNORED_ALREADY_ENTERED, $this->readPayment($ePayment)['ignoredReason'], 'le règlement est écarté de l\'import');

	}

	/** Le geste inverse : la pièce du FEC dissociée, l'écriture importée garde l'opération, et la couvre. */
	public function testDissociatedDoubleKeepsTheImport(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, TRUE);

		[$ePayment, $eCashflow] = $this->createDouble();

		$this->assertEquals(\ReloadAction::class, $this->executePageAction('bank/cashflow:doDeallocate', ['id' => $eCashflow['id'], 'action' => 'dissociate']), 'la pièce du FEC se dissocie');

		$eCashflowRead = \bank\CashflowLib::getById($eCashflow['id']);

		$this->assertEquals([(string)$this->getHash($ePayment)], $this->getLinkedHashes($eCashflow), 'l\'écriture importée reste liée');
		$this->assertEquals([\bank\Cashflow::ALLOCATED, FALSE], [$eCashflowRead['status'], $eCashflowRead->acceptAllocate()], 'l\'opération ne se saisit pas une seconde fois');

	}

	/**
	 * Hors d'un doublon, supprimer ou dissocier une écriture rend l'opération bancaire comme avant : tout son montant quand
	 * c'était la seule, le reste quand un rapprochement ou d'autres pièces en gardent une part, reçue ou payée.
	 */
	public function testRemovedEntryReleasesTheCashflow(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$waiting = \bank\Cashflow::WAITING;

		foreach([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH_RECEIPTS] as $accountingMode) {

			$this->setTenue($accountingMode, \financialYear\FinancialYear::CASH, TRUE);

			foreach([
				'une seule écriture' => [120.00, NULL, [[self::ACCOUNT_SALE, 120.00]], [$waiting, 120.00, NULL, 0]],
				'un rapprochement partiel' => [120.00, 50.00, [[self::ACCOUNT_SALE, 70.00]], [$waiting, 70.00, \bank\Cashflow::PARTIAL, 0]],
				'plusieurs groupes' => [120.00, NULL, [[self::ACCOUNT_SALE, 20.00], [self::ACCOUNT_SALE, 40.00], [self::ACCOUNT_SALE, 60.00]], [$waiting, 20.00, NULL, 2]],
				'un avoir remboursé' => [-60.00, NULL, [[self::ACCOUNT_SALE, -60.00]], [$waiting, -60.00, NULL, 0]],
				'un achat' => [-120.00, NULL, [['601', -120.00]], [$waiting, -120.00, NULL, 0]],
			] as $label => [$amount, $reconciled, $entries, $expected]) {

				$gestures = (count($entries) === 1) ? ['journal', 'delete', 'dissociate'] : ['journal'];

				foreach($gestures as $gesture) {

					$eCashflow = $this->createCashflowOnBankAccount(($amount > 0.0) ? \bank\Cashflow::CREDIT : \bank\Cashflow::DEBIT, $amount, 'Mouvement du décor FEC');

					if($reconciled !== NULL) {
						$this->reconcile($eCashflow, $reconciled);
					}

					$cOperation = new \Collection();

					foreach($entries as [$accountNumber, $amountEntry]) {
						$cOperation = $cOperation->empty() ? $this->createFecBank($accountNumber, $amountEntry) : $cOperation->mergeCollection($this->createFecBank($accountNumber, $amountEntry));
					}

					$this->link($eCashflow, $cOperation);
					\bank\Cashflow::model()->update($eCashflow, ['status' => \bank\Cashflow::ALLOCATED]);

					if($gesture === 'journal') {
						$result = $this->executePageAction('journal/operation:doDelete', ['id' => $cOperation->first()['id']]);
					} else {
						$result = $this->executePageAction('bank/cashflow:doDeallocate', ['id' => $eCashflow['id'], 'action' => $gesture]);
					}

					$labelCase = $accountingMode.', '.$label.', '.$gesture.' : ';

					$this->assertEquals(\ReloadAction::class, $result, $labelCase.'le geste passe');

					$eCashflowRead = \bank\CashflowLib::getById($eCashflow['id']);

					$this->assertEquals(
						$expected,
						[$eCashflowRead['status'], $eCashflowRead->getReconciliationMissing(), $eCashflowRead['reconciliationStatus'], count($this->getLinkedHashes($eCashflow))],
						$labelCase.'ce qui reste à traiter'
					);
					$this->assertTrue($eCashflowRead->acceptAllocate(), $labelCase.'l\'opération se saisit de nouveau');

				}

			}

			$eOperation = $this->createEntry(\journal\JournalSetting::HASH_LETTER_WRITE, [
				[\journal\Operation::DEBIT, '601', 30.00],
				[\journal\Operation::CREDIT, '401', 30.00],
			], $this->createThirdParty())->first();

			$this->assertEquals(\ReloadAction::class, $this->executePageAction('journal/operation:doDelete', ['id' => $eOperation['id']]), $accountingMode.', une écriture sans banque : le geste passe');
			$this->assertEquals(0, \journal\Operation::model()->whereId($eOperation)->count(), $accountingMode.', une écriture sans banque : elle est supprimée');

		}

	}

	/** L'écriture importée d'un achat rapproché se supprime : l'opération attend de nouveau son import, sans se saisir. */
	public function testRemovedPurchaseImportWaitsForItsImport(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, TRUE);

		[$ePayment, $eCashflow] = $this->createPurchaseReconciled();

		$this->executePageAction('preaccounting/purchase:doImport', ['from' => $this->getMonth($ePayment['paidAt'])]);

		$hash = $this->getHash($ePayment);

		if($this->assertDiffer(NULL, $hash, 'l\'achat est importé') === FALSE) {
			return;
		}

		$this->assertEquals(\ReloadAction::class, $this->executePageAction('journal/operation:doDelete', ['id' => $this->getOperation($hash)['id']]), 'son écriture se supprime');

		$eCashflowRead = \bank\CashflowLib::getById($eCashflow['id']);

		$this->assertEquals(
			[\bank\Cashflow::WAITING, \bank\Cashflow::TOTAL, FALSE, NULL],
			[$eCashflowRead['status'], $eCashflowRead['reconciliationStatus'], $eCashflowRead->acceptAllocate(), $this->getHash($ePayment)],
			'l\'opération attend, rapprochée, et le règlement est rendu à l\'import'
		);

	}

	/**
	 * Rapprochée en partie et importée, l'opération dont l'autre écriture est dissociée garde le lien de l'import : le
	 * journal la propose de nouveau, et le rattachement n'écrit que son reste.
	 */
	public function testRemainderIsAttachedAgain(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH_RECEIPTS] as $accountingMode) {

			$this->setTenue($accountingMode, \financialYear\FinancialYear::CASH, TRUE);

			$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC');
			$ePayment = $this->reconcile($eCashflow, 45.00);

			// Cochée et non cherchée par son libellé : l'index de texte ne lit pas une ligne de la transaction du test
			$getProposed = fn(): array => \bank\CashflowLib::getForAttachQuery('', $this->getFinancialYear(), [$eCashflow['id']])->getIds();

			$eThirdParty = $this->createThirdParty();
			$getInput = fn(): array => [
				'operations' => $this->createEntry(\journal\JournalSetting::HASH_LETTER_WRITE, [[\journal\Operation::CREDIT, self::ACCOUNT_SALE, 75.00]])->getIds(),
				'thirdParty' => $eThirdParty['id'],
			];

			$this->assertEquals(\ReloadAction::class, $this->executePageAction('bank/cashflow:doAttach', ['id' => $eCashflow['id']] + $getInput()), $accountingMode.' : le reste se rattache');

			$this->importSales($ePayment['paidAt']);

			$this->assertEquals([2, $this->getHash($ePayment) !== NULL], [count($this->getLinkedHashes($eCashflow)), TRUE], $accountingMode.' : le règlement de 45,00 € est importé à côté');
			$this->assertEquals(\ReloadAction::class, $this->executePageAction('bank/cashflow:doDeallocate', ['id' => $eCashflow['id'], 'action' => 'dissociate']), $accountingMode.' : le reste se dissocie');

			$eCashflowRead = \bank\CashflowLib::getById($eCashflow['id']);

			$this->assertEquals([\bank\Cashflow::WAITING, 75.00], [$eCashflowRead['status'], $eCashflowRead->getReconciliationMissing()], $accountingMode.' : il reste 75,00 € à traiter');
			$this->assertEquals([$eCashflow['id']], $getProposed(), $accountingMode.' : le journal propose l\'opération');
			$this->assertEquals(\ReloadAction::class, $this->executePageAction('journal/operations:doAttach', ['cashflow' => [$eCashflow['id']]] + $getInput()), $accountingMode.' : et la rattache');

			$eCashflowRead = \bank\CashflowLib::getById($eCashflow['id']);

			$this->assertEquals(\bank\Cashflow::ALLOCATED, $eCashflowRead['status'], $accountingMode.' : il ne reste rien');
			$this->assertEquals([], $getProposed(), $accountingMode.' : le journal ne la propose plus');

			if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
				$this->assertEquals(120.00, $this->getBankAmount($eCashflow), 'la banque est écrite une fois');
			}

			// L'état qu'une dissociation laissait avant que release() lise les autres écritures
			\bank\Cashflow::model()->update($eCashflow, ['status' => \bank\Cashflow::WAITING]);

			$this->assertEquals([], $getProposed(), $accountingMode.' : en attente mais écrite en entier, elle n\'est pas proposée');

		}

	}

	/**
	 * À l'engagement, une écriture qui porte sa ligne de banque se rattache à la main, sans contrepartie. Une opération
	 * rapprochée en entier refuse ce rattachement, et l'import l'écrit. Rapprochée en partie, elle prend l'écriture de son
	 * reste, et l'import n'écrit que le règlement. Rattachée d'abord, elle refuse le rapprochement.
	 */
	public function testManualLinkOnAccrual(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);

		$createPiece = fn(float $amount): \Collection => $this->createEntry(\journal\JournalSetting::HASH_LETTER_WRITE, [
			[\journal\Operation::DEBIT, $this->getBankAccount()['accountNumber'], $amount],
			[\journal\Operation::CREDIT, '411', $amount],
		], $this->createThirdParty());

		$attach = fn(\bank\Cashflow $eCashflow, \Collection $cOperation): string => $this->executePageAction('bank/cashflow:doAttach', ['id' => $eCashflow['id'], 'operations' => $cOperation->getIds()]);

		[$ePayment, $eCashflow] = $this->createPaymentReconciled(TRUE);

		$this->assertDiffer(\ReloadAction::class, $attach($eCashflow, $createPiece(120.00)), 'rapprochée en entier, l\'opération refuse l\'écriture');
		$this->assertEquals([], $this->getLinkedHashes($eCashflow), 'aucun lien n\'est posé');

		// La facture d'abord : son règlement l'attend
		$this->importSales($this->getFinancialYear()['startDate']);
		$this->importSales($ePayment['paidAt']);

		$this->assertEquals([[(string)$this->getHash($ePayment)], 120.00], [$this->getLinkedHashes($eCashflow), $this->getBankAmount($eCashflow)], 'l\'import écrit seul la banque');

		$eCashflowPartial = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC');
		$ePaymentPartial = $this->reconcile($eCashflowPartial, 50.00);
		$cOperationPartial = $createPiece(70.00);

		$this->assertEquals(\ReloadAction::class, $attach($eCashflowPartial, $cOperationPartial), 'rapprochée en partie, elle prend l\'écriture de son reste');

		$this->importSales($ePaymentPartial['paidAt']);

		$this->assertDiffer(NULL, $this->getHash($ePaymentPartial), 'le règlement s\'importe à côté');
		$this->assertEquals([2, 120.00], [count($this->getLinkedHashes($eCashflowPartial)), $this->getBankAmount($eCashflowPartial)], 'la banque est écrite une fois');

		$this->assertDiffer(\ReloadAction::class, $this->executePageAction('bank/cashflow:doDeallocate', ['id' => $eCashflowPartial['id'], 'action' => 'dissociate']), 'l\'engagement ne dissocie pas');
		$this->assertEquals(\ReloadAction::class, $this->executePageAction('journal/operation:doDelete', ['id' => $cOperationPartial->first()['id']]), 'l\'écriture se supprime');

		$eCashflowRead = \bank\CashflowLib::getById($eCashflowPartial['id']);

		$this->assertEquals([\bank\Cashflow::WAITING, 70.00, [(string)$this->getHash($ePaymentPartial)]], [$eCashflowRead['status'], $eCashflowRead->getReconciliationMissing(), $this->getLinkedHashes($eCashflowPartial)], 'son reste est à traiter, l\'import garde le sien');

		$cOperationAgain = $createPiece(70.00);

		$this->assertTrue(\bank\CashflowLib::getForLink($cOperationAgain)->offsetExists($eCashflowPartial['id']), 'le journal la propose de nouveau à une écriture de 70,00 €');

		\journal\OperationLib::fillFreeBankLine(new \Collection([$eCashflowRead]));

		$this->assertTrue($eCashflowRead['hasFreeBankLine'], 'la banque la propose aussi');
		$this->assertEquals(\ReloadAction::class, $attach($eCashflowRead, $cOperationAgain), 'et elle se rattache');
		$this->assertEquals([2, 120.00], [count($this->getLinkedHashes($eCashflowPartial)), $this->getBankAmount($eCashflowPartial)], 'la banque reste écrite une fois');

		$eCashflowLinked = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC');
		$cOperationLinked = $createPiece(120.00);

		$this->assertEquals([\ReloadAction::class, FALSE], [$attach($eCashflowLinked, $cOperationLinked), \bank\CashflowLib::getById($eCashflowLinked['id'])->acceptReconciliate()], 'rattachée d\'abord, elle refuse le rapprochement');
		$this->assertEquals(\ReloadAction::class, $this->executePageAction('journal/operation:doDelete', ['id' => $cOperationLinked->first()['id']]), 'son écriture se supprime');
		$this->assertTrue(\bank\CashflowLib::getById($eCashflowLinked['id'])->acceptReconciliate(), 'et elle se rapproche de nouveau');

	}

	/** La pièce qui reste ne couvre qu'une part de l'opération : l'autre part redevient à traiter. */
	public function testDeletedPartReopensTheCashflow(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, TRUE);

		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC');
		$cOperationKept = $this->createFecBank('411', 50.00, $this->createThirdParty());
		$cOperationDeleted = $this->createFecBank('411', 70.00, $this->createThirdParty());

		$this->link($eCashflow, $cOperationKept);
		$this->link($eCashflow, $cOperationDeleted);
		\bank\Cashflow::model()->update($eCashflow, ['status' => \bank\Cashflow::ALLOCATED]);

		$this->assertEquals(\ReloadAction::class, $this->executePageAction('journal/operation:doDelete', ['id' => $cOperationDeleted->first()['id']]), 'une des deux pièces se supprime');

		$eCashflowRead = \bank\CashflowLib::getById($eCashflow['id']);

		$this->assertEquals([\bank\Cashflow::WAITING, 70.00], [$eCashflowRead['status'], $eCashflowRead->getReconciliationMissing()], 'le reste est à traiter');

	}

	/** Le motif tient en une phrase, avec le seul lien vers l'écriture. Sans TVA en attente, elle ne donne pas de montant, et une structure non assujettie n'y lit rien de la TVA. */
	public function testReasonLinksTheEntry(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			'vente' => [TRUE, FALSE, 'vérifiez la vente, sa TVA et le compte du client'],
			'achat' => [TRUE, TRUE, 'vérifiez l\'achat, sa TVA et le compte du fournisseur'],
			'vente sans TVA' => [FALSE, FALSE, 'vérifiez la vente et le compte du client'],
			'achat sans TVA' => [FALSE, TRUE, 'vérifiez l\'achat et le compte du fournisseur'],
		] as $label => [$hasVat, $isPurchase, $expected]) {

			$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, $hasVat);

			[$ePayment, $eCashflow] = $isPurchase ? $this->createPurchaseReconciled() : $this->createPaymentReconciled($hasVat);
			$cOperation = $this->attachFec($eCashflow, $isPurchase ? '401' : '411', $isPurchase ? -120.00 : 120.00, $this->createThirdParty());

			foreach(['exercice ouvert' => $this->getReasonText($ePayment), 'exercice clos' => $this->getClosedText($ePayment)] as $status => $text) {
				$this->assertEquals([1, TRUE], [substr_count($text, '<a '), str_contains($text, '/livre-journal?hash='.$cOperation->first()['hash'].'"')], $label.', '.$status.' : le seul lien, vers l\'écriture');
				$this->assertTextEnds($expected, $text, $label.', '.$status);
			}

		}

	}

	/** Un compte qui n'est ni le tiers ni la vente ne dit pas que la vente est enregistrée : elle se vérifie, dans toutes les tenues en trésorerie. */
	public function testEntryOnAnotherAccount(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setTenue($accountingMode, \financialYear\FinancialYear::CASH, $hasVat);

			foreach(['108' => 'Compte de l\'exploitant', '455' => 'Associé', '164' => 'Emprunt', '4191' => 'Avance reçue'] as $accountNumber => $description) {

				$this->openAccount((string)$accountNumber, $description);

				[$ePayment, $eCashflow] = $this->createPaymentReconciled($hasVat);
				$this->attachFec($eCashflow, (string)$accountNumber, 120.00);

				$label = $accountingMode.', '.($hasVat ? 'assujettie' : 'non assujettie').', compte '.$accountNumber.' : ';

				$this->assertEquals(self::TO_CHECK, $this->getState($ePayment), $label.'la vente est à vérifier');

				$this->importSales($ePayment['paidAt']);

				$this->assertEquals(NULL, $this->getHash($ePayment), $label.'l\'import n\'écrit pas la banque une seconde fois');

			}

		});

	}

	/**
	 * La clôture signale les mêmes règlements que l'écran du mois : ni celui d'une vente ou d'une facture annulée, ni celui
	 * d'une vente déjà facturée, que l'import ne prend plus. Un règlement importé dont l'opération a été saisie une seconde
	 * fois reste signalé quand sa vente est annulée : son argent est deux fois au journal.
	 */
	public function testDocumentNoLongerImported(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			[\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH],
			[\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL],
			[\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::CASH],
		] as [$accountingMode, $accountingType]) {

			foreach([TRUE, FALSE] as $hasVat) {

				$this->setTenue($accountingMode, $accountingType, $hasVat);
				$this->openAccount('108', 'Compte de l\'exploitant');

				$labelTenue = $accountingMode.', '.$accountingType.', '.($hasVat ? 'assujettie' : 'non assujettie').', ';

				$eInvoice = $this->createInvoice($this->createSaleWithItems($hasVat ? self::ITEMS_VAT : self::ITEMS_NO_VAT, ['hasVat' => $hasVat], withPayment: FALSE));

				foreach([
					'vente annulée' => [\payment\Payment::SALE, ['preparationStatus' => \selling\Sale::CANCELED]],
					'vente déjà facturée' => [\payment\Payment::SALE, ['invoice' => $eInvoice]],
					'facture annulée' => [\payment\Payment::INVOICE, ['status' => \selling\Invoice::CANCELED]],
				] as $state => [$source, $values]) {

					[$ePayment, $eCashflow] = ($source === \payment\Payment::SALE) ? $this->createSalePaymentReconciled($hasVat) : $this->createPaymentReconciled($hasVat);
					$this->attachFec($eCashflow, '108', 120.00);

					$this->assertEquals(self::TO_CHECK, $this->getState($ePayment), $labelTenue.$state.' : à vérifier avant');

					// Sans SaleLib ni InvoiceLib, qui détachent le règlement de son opération ou le rendent à la vente : le cas veut un
					// règlement resté sur son document
					match($source) {
						\payment\Payment::SALE => \selling\Sale::model()->update($ePayment['sale'], $values),
						\payment\Payment::INVOICE => \selling\Invoice::model()->update($ePayment['invoice'], $values),
					};

					$this->assertEquals(self::HIDDEN, $this->getState($ePayment), $labelTenue.$state.' : ni à l\'écran ni à la clôture');

				}

				[$ePayment, $eCashflow] = $this->createSalePaymentReconciled($hasVat);

				// À l'engagement, la vente entre au mois de sa livraison, avant son règlement
				$this->importSales($this->getFinancialYear()['startDate'], 'sale');
				$this->importSales($ePayment['paidAt'], 'sale');

				$this->assertDecorPresent($this->getHash($ePayment) !== NULL, $labelTenue.'le règlement de la vente importé');

				// L'écriture importée, dissociée de l'opération avant qu'une autre y soit rattachée
				\journal\OperationCashflow::model()
					->whereCashflow($eCashflow)
					->delete();
				$this->link($eCashflow, $this->createFecBank('108', 120.00));

				$this->assertTrue($this->isShownAtClosing($ePayment), $labelTenue.'importé puis saisi une seconde fois : la clôture le montre');

				$eSale = \selling\SaleLib::getById($ePayment['sale']['id']);

				$this->assertTrue($eSale->acceptStatusCanceled(), $labelTenue.'une vente au règlement importé peut être annulée');
				\selling\SaleLib::updatePreparationStatus($eSale, \selling\Sale::CANCELED);

				$this->assertEquals(\selling\Sale::CANCELED, \selling\SaleLib::getById($eSale['id'])['preparationStatus'], $labelTenue.'la vente est annulée');
				$this->assertTrue($this->isShownAtClosing($ePayment), $labelTenue.'vente annulée après l\'import : la clôture le montre encore');

			}

		}

	}

	/** Un encaissement passé en charge n'est pas la vente, ni un paiement passé en produit l'achat ; une charge ou une immobilisation est l'achat. */
	public function testEntryOfTheOtherDirection(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, TRUE);
		$this->openAccount('2154', 'Matériel');

		[$ePayment, $eCashflow] = $this->createPaymentReconciled(TRUE);
		$this->attachFec($eCashflow, self::ACCOUNT_PURCHASE, 120.00);

		$this->assertEquals(self::TO_CHECK, $this->getState($ePayment), 'l\'encaissement en diminution d\'une charge');

		foreach([
			[self::ACCOUNT_PURCHASE, self::HIDDEN],
			['2154', self::HIDDEN],
			[self::ACCOUNT_SALE, self::TO_CHECK],
		] as [$accountNumber, $expected]) {

			[$ePayment, $eCashflow] = $this->createPurchaseReconciled();
			$this->attachFec($eCashflow, $accountNumber, -120.00);

			$this->assertEquals($expected, $this->getState($ePayment), 'le paiement au compte '.$accountNumber);

		}

	}

	/** La TVA déduite sur la commission n'est pas celle de la vente, qui quitte l'attente ; une TVA collectée par la pièce l'est, et l'import n'en écrit pas une seconde. */
	public function testVatOfTheEntry(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
		$this->setVatChargeability(\structure\Configuration::CASH);
		$this->openAccount('627', 'Services bancaires');

		foreach([
			'la commission' => [
				[[\journal\Operation::DEBIT, '627', 1.67], [\journal\Operation::DEBIT, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, 0.33], [\journal\Operation::CREDIT, '411', 122.00]],
				['44571000' => -20.00, '44588000' => 20.00], self::HIDDEN,
			],
			'la vente' => [
				[[\journal\Operation::CREDIT, '411', 100.00], [\journal\Operation::CREDIT, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, 20.00]],
				NULL, self::TO_CHECK,
			],
		] as $label => [$lines, $expected, $state]) {

			[$ePayment, $eCashflow] = $this->createPaymentReconciled(TRUE);
			$this->importSales($this->getFinancialYear()['startDate']);

			$this->link($eCashflow, $this->createEntry(\journal\JournalSetting::HASH_LETTER_FEC_IMPORT, array_merge([
				[\journal\Operation::DEBIT, \account\AccountSetting::BANK_ACCOUNT_CLASS, 120.00],
			], $lines), $this->getCustomerThirdParty($ePayment)));

			$this->assertEquals(($expected === NULL) ? NULL : 20.00, $this->getVatAtClosing($ePayment), $label.' : ce que la clôture dit à importer');

			$this->importSales($ePayment['paidAt']);

			$hash = $this->getHash($ePayment);

			$this->assertEquals($expected, ($hash === NULL) ? NULL : $this->aggregateOperations($hash), $label.' : ce que l\'import écrit');
			$this->assertEquals($state, $this->getState($ePayment), $label.' : ce qui reste à vérifier');

		}

	}

	/**
	 * À l'engagement, la facture importée porte la vente : passée au compte de son client, la pièce la solde ; passée
	 * ailleurs, c'est le compte du client qui se vérifie, et jamais la vente, qui serait enregistrée deux fois.
	 */
	public function testEntryOfAnImportedInvoice(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
		$this->setVatChargeability(\structure\Configuration::CASH);
		$this->openAccount('108', 'Compte de l\'exploitant');

		foreach([
			'son client' => ['411', TRUE, TRUE, self::HIDDEN],
			'un autre tiers' => ['411', FALSE, TRUE, self::TO_CHECK],
			'sans tiers' => ['411', NULL, TRUE, self::TO_CHECK],
			'l\'exploitant' => ['108', NULL, TRUE, self::TO_CHECK],
			'la vente elle-même' => [self::ACCOUNT_SALE, NULL, TRUE, self::TO_CHECK],
			'la vente elle-même, sans TVA' => [self::ACCOUNT_SALE, NULL, FALSE, self::TO_CHECK],
		] as $label => [$accountNumber, $isCustomer, $hasVat, $expected]) {

			[$ePayment, $eCashflow] = $this->createPaymentReconciled($hasVat);
			$this->importSales($this->getFinancialYear()['startDate']);

			$eThirdParty = match($isCustomer) {
				TRUE => $this->getCustomerThirdParty($ePayment),
				FALSE => $this->createThirdParty(),
				NULL => new \thirdParty\ThirdParty(),
			};

			$this->attachFec($eCashflow, $accountNumber, 120.00, $eThirdParty);
			$this->importSales($ePayment['paidAt']);

			$this->assertEquals($expected, $this->isShownAtClosing($ePayment) ? self::TO_CHECK : self::HIDDEN, $label.' : la clôture');

			if($isCustomer === TRUE) {

				$balance = round(\journal\Operation::model()
					->select(['type', 'amount'])
					->whereThirdParty($eThirdParty)
					->where('accountLabel LIKE "411%"')
					->getCollection()
					->sum(fn(\journal\Operation $eOperation) => ($eOperation['type'] === \journal\Operation::DEBIT) ? $eOperation['amount'] : -$eOperation['amount']), 2);

				$this->assertEquals(0.0, $balance, $label.' : son compte est soldé, la vente enregistrée une fois');

			}

		}

	}

	/** Une facture à deux taux, réglée en deux opérations déjà écrites : chaque règlement sort sa part de TVA, et rien ne reste en attente. */
	public function testTwoRatesInTwoPayments(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
		$this->setVatChargeability(\structure\Configuration::CASH);
		$this->setAdminOnline();

		[$eInvoice, $ePaymentFirst] = $this->createInvoiceReconciled([[120.00, 20.0], [105.50, 5.5]], 100.00);
		$payments = [$ePaymentFirst, $this->addPaymentReconciled($eInvoice, 125.50)];

		foreach($payments as $ePayment) {
			$this->attachFec(\bank\CashflowLib::getById($ePayment['cashflow']['id']), '411', $ePayment['amountIncludingVat'], $this->createThirdParty());
		}

		$this->importSales($this->getFinancialYear()['startDate']);

		$this->assertEquals(25.50, round(array_sum(array_map($this->getVatAtClosing(...), $payments)), 2), 'la clôture dit à importer la TVA des deux taux');

		$this->importSales($payments[0]['paidAt']);

		$pending = $collected = 0.0;

		foreach($payments as $ePayment) {

			$lines = $this->aggregateOperations((string)$this->getHash($ePayment));

			$pending += $lines['44588000'] ?? 0.0;
			$collected -= $lines['44571000'] ?? 0.0;

		}

		$this->assertEquals([25.50, 25.50], [round($pending, 2), round($collected, 2)], 'l\'import la sort de l\'attente en entier');
		$this->assertEquals([NULL, NULL], array_map($this->getVatAtClosing(...), $payments), 'il n\'en reste rien à importer');

	}

	/** Deux pièces se partagent l'opération : la plus petite se lit aussi, et rattachée entre la lecture et l'écriture, elle arrête l'import. */
	public function testTwoEntries(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, TRUE);
		$this->openAccount('108', 'Compte de l\'exploitant');

		$eThirdParty = $this->createThirdParty();
		$this->createFecSale($eThirdParty, 80.00);

		[$ePayment, $eCashflow] = $this->createPaymentReconciled(TRUE);

		$this->link($eCashflow, $this->createFecBank('411', 80.00, $eThirdParty));
		$cOperationOther = $this->createFecBank('108', 40.00);
		$this->link($eCashflow, $cOperationOther);

		$this->assertEquals(self::TO_CHECK, $this->getState($ePayment), 'la seconde pièce est à vérifier');
		$this->assertTrue(str_contains($this->getReasonText($ePayment), $cOperationOther->first()['hash']), 'l\'écran mène à elle');

		[$ePayment, $eCashflow] = $this->createPaymentReconciled(TRUE);

		$this->link($eCashflow, $this->createFecBank('108', 40.00));
		$cOperationLargest = $this->createFecBank('108', 80.00);
		$this->link($eCashflow, $cOperationLargest);

		$this->assertTrue(str_contains($this->getReasonText($ePayment), $cOperationLargest->first()['hash']), 'de deux pièces à vérifier, l\'écran mène à la plus grosse');

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
		$this->setVatChargeability(\structure\Configuration::CASH);

		[$ePayment, $eCashflow] = $this->createPaymentReconciled(TRUE);
		$this->importSales($this->getFinancialYear()['startDate']);
		$this->link($eCashflow, $this->createFecBank('411', 120.00, $this->getCustomerThirdParty($ePayment)));

		$ePaymentRead = $this->readPayment($ePayment);

		$this->link($eCashflow, $this->createEntry(\journal\JournalSetting::HASH_LETTER_FEC_IMPORT, [
			[\journal\Operation::DEBIT, \account\AccountSetting::BANK_ACCOUNT_CLASS, 40.00],
			[\journal\Operation::CREDIT, self::ACCOUNT_SALE, 33.33],
			[\journal\Operation::CREDIT, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, 6.67],
		]));

		$fw = new \FailWatch();

		$this->importPayment($ePaymentRead);

		$this->assertTrue($fw->has('Import::cashflowEntryChanged'), 'une seconde pièce change ce que l\'import a lu');
		$this->assertEquals(NULL, $this->getHash($ePayment), 'rien n\'est écrit');

		$this->importSales($ePayment['paidAt']);

		$this->assertEquals(NULL, $this->getHash($ePayment), 'la seconde pièce porte de la TVA collectée, l\'import n\'en ajoute pas');

	}

	/** Exercice ouvert, la TVA du règlement déjà passée à la main sous le numéro de la facture : elle n'est proposée ni à l'écran, ni par la synthèse, ni à la clôture, et l'import ne l'écrit pas. */
	public function testVatAlreadyFlippedByHand(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
		$this->setVatChargeability(\structure\Configuration::CASH);

		foreach([
			'toute la TVA' => [20.00, self::HIDDEN],
			'une part' => [5.00, self::TO_CHECK],
		] as $label => [$amount, $expected]) {

			[$ePayment, $eCashflow] = $this->createPaymentReconciled(TRUE);
			$this->importSales($this->getFinancialYear()['startDate']);
			$this->attachFec($eCashflow, '411', 120.00, $this->getCustomerThirdParty($ePayment));

			$todo = $this->countTodo();

			$this->createFlip($this->readPayment($ePayment)['invoice']['number'], [
				[\journal\Operation::DEBIT, \account\AccountSetting::VAT_SELL_PENDING_CLASS, $amount],
				[\journal\Operation::CREDIT, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, $amount],
			]);

			$this->assertEquals($expected, $this->getState($ePayment), $label.' : l\'écran et la clôture');
			$this->assertEquals($todo - 1, $this->countTodo(), $label.' : la synthèse');
			$this->assertEquals(NULL, $this->getVatAtClosing($ePayment), $label.' : la clôture ne la dit pas à importer');

			$this->importSales($ePayment['paidAt']);

			$this->assertEquals(NULL, $this->getHash($ePayment), $label.' : l\'import n\'écrit rien');

		}

	}

	/**
	 * La structure a déplacé au 44587 la TVA que la facture importée avait mise au 44588 : le règlement ne la trouve plus,
	 * et aucune déclaration ne la prend. L'import n'écrit rien depuis ce compte, la structure la vérifie.
	 */
	public function testVatMovedToAnotherAccount(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
		$this->setVatChargeability(\structure\Configuration::CASH);

		foreach([
			'dans la facture' => [$this->moveVatInInvoice(...), self::TO_CHECK],
			'par une écriture' => [$this->moveVatByEntry(...), self::TO_CHECK],
			'par une écriture, au 44580' => [
				fn(\payment\Payment $ePayment, float $amount) => $this->flipByHand($ePayment, \account\AccountSetting::VAT_SELL_PENDING_CLASS, \account\AccountSetting::VAT_TO_REGULATE_CLASS, $amount),
				self::TO_CHECK,
			],
			'dans la facture, puis déclarée à la main' => [$this->moveVatInInvoice(...), self::HIDDEN],
			'par une écriture, puis déclarée à la main' => [$this->moveVatByEntry(...), self::HIDDEN],
		] as $label => [$move, $expected]) {

			[$ePayment, $eCashflow] = $this->createPaymentReconciled(TRUE);
			$this->importSales($this->getFinancialYear()['startDate']);
			$this->attachFec($eCashflow, '411', 120.00, $this->getCustomerThirdParty($ePayment));

			$move($ePayment, 20.00);

			if($expected === self::HIDDEN) {
				$this->flipByHand($ePayment, \account\AccountSetting::VAT_CHARGES_TO_COLLECT_CLASS, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, 20.00);
			}

			$this->assertEquals($expected, $this->getState($ePayment), $label.' : l\'écran et la clôture');

			if($expected === self::TO_CHECK) {
				$this->assertTextEnds('vérifiez la vente et sa TVA de '.\util\TextUi::money(20.00).' restée en attente', $this->getReasonText($ePayment), $label.' : la ligne dit la TVA qui attend');
			}

			$this->importSales($ePayment['paidAt']);

			$this->assertEquals(NULL, $this->getHash($ePayment), $label.' : l\'import n\'écrit rien');

		}

		// Le premier règlement a déjà sorti sa part du 44588
		[$eInvoice, $ePaymentFirst] = $this->createInvoiceReconciled(self::ITEMS_VAT, 60.00);
		$this->importSales($this->getFinancialYear()['startDate']);
		$this->attachFec(\bank\CashflowLib::getById($ePaymentFirst['cashflow']['id']), '411', 60.00, $this->getCustomerThirdParty($ePaymentFirst));
		$this->importSales($ePaymentFirst['paidAt']);

		$this->assertDecorPresent($this->getHash($ePaymentFirst) !== NULL, 'la TVA du premier règlement est importée');

		$this->moveVatInInvoice($ePaymentFirst, 20.00);

		$ePaymentSecond = $this->addPaymentReconciled($eInvoice, 60.00);
		$this->attachFec(\bank\CashflowLib::getById($ePaymentSecond['cashflow']['id']), '411', 60.00, $this->getCustomerThirdParty($ePaymentSecond));

		$this->assertEquals(self::TO_CHECK, $this->getState($ePaymentSecond), 'déplacée entre deux règlements : l\'écran et la clôture');
		$this->assertTextEnds('vérifiez la vente et sa TVA de '.\util\TextUi::money(10.00).' restée en attente', $this->getReasonText($ePaymentSecond), 'déplacée entre deux règlements : la part du second');

		// Les deux règlements attendent, la moitié de la TVA est déplacée
		[$eInvoice, $ePaymentFirst] = $this->createInvoiceReconciled(self::ITEMS_VAT, 60.00);
		$payments = [$ePaymentFirst, $this->addPaymentReconciled($eInvoice, 60.00)];
		$this->importSales($this->getFinancialYear()['startDate']);

		foreach($payments as $ePayment) {
			$this->attachFec(\bank\CashflowLib::getById($ePayment['cashflow']['id']), '411', 60.00, $this->getCustomerThirdParty($ePayment));
		}

		$this->moveVatByEntry($ePaymentFirst, 10.00);
		$this->assertEquals(['à importer', self::TO_CHECK], array_map(fn(\payment\Payment $ePayment) => $this->getState($ePayment, withClosing: FALSE), $payments), 'la moitié déplacée : un seul règlement a sa TVA à écrire');

	}

	/**
	 * Les factures d'un acompte et de sa finale ont aussi au 44587 une TVA qui n'attend pas leur règlement : seule celle
	 * que la structure y a déplacée est à vérifier.
	 */
	public function testDepositVatMovedToAnotherAccount(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			'déplacée' => [\account\AccountSetting::VAT_CHARGES_TO_COLLECT_CLASS, self::TO_CHECK],
			'déclarée à la main' => [\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, self::HIDDEN],
		] as $label => [$accountNumber, $expected]) {

			$this->setClock('2026-10-31 10:00:00');
			$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
			$this->setVatChargeability(\structure\Configuration::CASH);
			$this->setAdminOnline();

			$eSale = $this->createSaleWithItems([[240.00, 20.0]], withPayment: FALSE);
			[$ePaymentDeposit, $eCashflowDeposit] = $this->createDepositReconciled('2026-11-02', TRUE, $eSale);
			$this->importSales('2026-10-31');

			// Une finale ne reprend qu'un acompte dont la facture est générée
			$this->setInvoiceGenerated(\selling\InvoiceLib::getById($ePaymentDeposit['invoice']['id']));

			$eInvoice = $this->createInvoice($eSale);
			$this->importSales('2026-10-31');

			$this->setClock('2026-11-02 10:00:00');

			$ePayment = \payment\PaymentLib::getById($this->createPayment($eInvoice, 120.00, $this->getMethodTransfer())['id']);
			$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC');
			$this->createReconciliation($ePayment['source'], $ePayment, $eCashflow);
			$ePayment = \payment\PaymentLib::getById($ePayment['id']);

			$this->assertDecorPresent(($this->aggregateOperations($this->getInvoiceHash($ePayment))['44587000'] ?? 0.0) === -20.00, 'la finale reprend au 44587 la TVA de l\'acompte');

			$this->attachFec($eCashflowDeposit, '411', 120.00, $this->getCustomerThirdParty($ePaymentDeposit));
			$this->attachFec($eCashflow, '411', 120.00, $this->getCustomerThirdParty($ePayment));

			foreach(['l\'acompte' => $ePaymentDeposit, 'la finale' => $ePayment] as $document => $ePaymentDocument) {

				$this->flipByHand($ePaymentDocument, \account\AccountSetting::VAT_SELL_PENDING_CLASS, $accountNumber, 20.00);

				$this->assertEquals($expected, $this->getState($ePaymentDocument, date: '2026-11-02'), $document.', sa TVA '.$label.' : l\'écran et la clôture');

			}

		}

		// Au 44571 dans la facture d'acompte, sa TVA est déclarée : seule reste celle du 44587, en sens contraire
		$this->setClock('2026-10-31 10:00:00');
		[$ePayment, $eCashflow] = $this->createDepositReconciled('2026-11-02', TRUE);
		$this->importSales('2026-10-31');

		\journal\Operation::model()
			->whereHash($this->getInvoiceHash($ePayment))
			->whereAccountLabel(\account\AccountLabelLib::pad(\account\AccountSetting::VAT_SELL_PENDING_CLASS))
			->update(['accountNumber' => \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, 'accountLabel' => \account\AccountLabelLib::pad(\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT)]);

		$this->setClock('2026-11-02 10:00:00');
		$this->attachFec($eCashflow, '411', 120.00, $this->getCustomerThirdParty($ePayment));

		$this->assertEquals(self::HIDDEN, $this->getState($ePayment, date: '2026-11-02'), 'l\'acompte dont la TVA est déclarée dans sa facture');

	}

	/** Un règlement qui dépasse son opération de l'écart que la structure accepte n'est pas compté deux fois pour autant. */
	public function testAcceptedDifference(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, TRUE);

		$difference = \structure\Structure::getConnected()->conf(\account\Configuration::class)['reconciliationDifferenceAmountMax'];

		if($this->assertDecorPresent($difference > 0.0, 'un écart de rapprochement accepté') === FALSE) {
			return;
		}

		foreach([[$difference, 'à importer'], [$difference + 0.01, self::TO_CHECK]] as [$excess, $expected]) {

			$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC');
			$ePayment = $this->reconcile($eCashflow, round(50.00 + $excess, 2));

			$this->link($eCashflow, $this->createFecBank('411', 70.00, $this->createThirdParty()));

			$this->assertEquals($expected, $this->getState($ePayment, withClosing: $expected !== 'à importer'), 'un dépassement de '.$excess.' €');

		}

	}

	/** La TVA du règlement validée ou déclarée ne se supprime plus : le refus ne demande pas de la supprimer. */
	public function testFrozenVatKeepsTheEntry(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
		$this->setVatChargeability(\structure\Configuration::CASH);

		[$ePayment, $eCashflow] = $this->createPaymentReconciled(TRUE);
		$cOperation = $this->attachFec($eCashflow, '411', 120.00, $this->createThirdParty());

		$this->importSales($this->getFinancialYear()['startDate']);
		$this->importSales($ePayment['paidAt']);

		$hash = $this->getHash($ePayment);

		if($this->assertDiffer(NULL, $hash, 'la TVA est importée') === FALSE) {
			return;
		}

		$this->assertEquals(CashflowEntryLib::VAT_SETTLEMENT_WRITTEN, CashflowEntryLib::getVatSettlement($cOperation), 'elle peut être supprimée');

		$eImport = $this->createImport($cOperation);

		// Sans la validation entière, qui numérote tout l'exercice : le cas ne regarde que la lecture du numéro
		$number = (int)\journal\Operation::model()->getValue(new \Sql('MAX(number)', 'int'));

		foreach(\journal\Operation::model()->whereHash($hash)->getColumn('id') as $id) {
			\journal\Operation::model()->whereId($id)->update(['number' => ++$number]);
		}

		$this->assertEquals(CashflowEntryLib::VAT_SETTLEMENT_FROZEN, CashflowEntryLib::getVatSettlement($cOperation), 'validée, elle ne peut plus l\'être');
		$this->assertEquals(\FailAction::class.' journal\\Operation::deleteVatSettlement', $this->executePageAction('journal/operation:doDelete', ['id' => $cOperation->first()['id']]), 'le journal garde l\'écriture de l\'argent');
		$this->assertEquals(\FailAction::class.' journal\\Operation::deleteVatSettlement', $this->executePageAction('bank/cashflow:doDeallocate', ['id' => $eCashflow['id'], 'action' => 'delete']), 'la banque aussi');
		$this->assertEquals([2, [$cOperation->first()['hash']]], [\journal\Operation::model()->whereHash($cOperation->first()['hash'])->count(), $this->getLinkedHashes($eCashflow)], 'elle est entière et rattachée');
		$this->assertEquals([0, 1], array_values(array_replace(['vatSettlement' => 0, 'vatSettlementFrozen' => 0], array_intersect_key(\financialYear\ImportLib::getWithdrawal($eImport, $this->getFinancialYear())['refusals'], ['vatSettlement' => TRUE, 'vatSettlementFrozen' => TRUE]))), 'le FEC ne se retire plus, sans conseil de la supprimer');

	}

	/** Les espaces insécables d'un montant et les entités ne comptent pas. */
	private function assertTextEnds(string $expected, string $text, string $message): void {

		$normalize = fn(string $value) => preg_replace('/\s+/u', ' ', html_entity_decode($value));

		$this->assertTrue(str_ends_with($normalize($text), $normalize($expected)), $message.' : '.$text);

	}

	private function requireDecor(): bool {

		return (
			$this->requireFinancialYear() and
			$this->assertDecorPresent([$this->getFinancialYear()['startDate'], $this->getFinancialYear()['endDate']] === ['2026-01-01', '2026-12-31'], 'l\'exercice 2026 de la structure '.static::STRUCTURE)
		);

	}

	private function setTenue(string $accountingMode, string $accountingType, bool $hasVat): void {

		$this->setAccountingMode($accountingMode);
		$this->setAccountingType($accountingType);

		// Sans build() : le cas pose l'assujettissement, que le formulaire de la configuration n'a pas à valider ici
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;

	}

	private function setStatus(string $status): void {

		// Sans build() ni la clôture entière : le cas ne regarde que la lecture de l'exercice
		\financialYear\FinancialYear::model()->update($this->getFinancialYear(), ['status' => $status]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/**
	 * Une facture de 120,00 € datée du premier jour de l'exercice, réglée le jour même par un virement rapproché.
	 *
	 * @return array{0: \payment\Payment, 1: \bank\Cashflow}
	 */
	private function createPaymentReconciled(bool $hasVat): array {

		$this->setAdminOnline();

		[, $ePayment] = $this->createInvoiceReconciled($hasVat ? self::ITEMS_VAT : self::ITEMS_NO_VAT, 120.00);

		return [$ePayment, \bank\CashflowLib::getById($ePayment['cashflow']['id'])];

	}

	/**
	 * Une vente de 120,00 € sans facture, livrée le premier jour de l'exercice, réglée le jour même par un virement rapproché.
	 *
	 * @return array{0: \payment\Payment, 1: \bank\Cashflow}
	 */
	private function createSalePaymentReconciled(bool $hasVat): array {

		$this->setAdminOnline();

		$eSale = $this->createSaleWithItems($hasVat ? self::ITEMS_VAT : self::ITEMS_NO_VAT, ['hasVat' => $hasVat, 'deliveredAt' => $this->getFinancialYear()['startDate']], withPayment: FALSE);
		$ePayment = $this->createPayment($eSale, 120.00, $this->getMethodTransfer());
		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC');

		$this->createReconciliation(\bank\Reconciliation::SALE, $ePayment, $eCashflow);

		return [\payment\PaymentLib::getById($ePayment['id']), \bank\CashflowLib::getById($eCashflow['id'])];

	}

	/**
	 * Une facture d'acompte de 120,00 € du jour, sur cette vente ou une neuve, réglée par un virement reçu à cette date et rapproché.
	 *
	 * @return array{0: \payment\Payment, 1: \bank\Cashflow}
	 */
	private function createDepositReconciled(string $date, bool $hasVat = FALSE, \selling\Sale $eSale = new \selling\Sale()): array {

		$this->setAdminOnline();

		if($eSale->empty()) {
			$eSale = $this->createSaleWithItems($hasVat ? self::ITEMS_VAT : self::ITEMS_NO_VAT, ['hasVat' => $hasVat], withPayment: FALSE);
		}

		$ePayment = $this->createPayment($eSale, 120.00, $this->getMethodTransfer());
		$this->createInvoiceDeposit($eSale, $ePayment);

		$ePayment = \payment\PaymentLib::getById($ePayment['id']);
		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC', $date);

		$this->createReconciliation($ePayment['source'], $ePayment, $eCashflow);

		return [\payment\PaymentLib::getById($ePayment['id']), \bank\CashflowLib::getById($eCashflow['id'])];

	}

	/**
	 * Une recharge de 120,00 € de la cagnotte du client, par un virement rapproché.
	 *
	 * @return array{0: \payment\Payment, 1: \bank\Cashflow}
	 */
	private function createTopUpReconciled(): array {

		$this->setAdminOnline();

		$eCustomer = \selling\CustomerLib::getById($this->getCustomer()['id']);

		if($eCustomer['wallet'] === NULL) {
			\payment\WalletLib::enable($eCustomer, 0.0);
		}

		$eWallet = new \payment\Wallet([
			'structure' => $this->getStructureFull(),
			'customer' => $eCustomer,
			'source' => \payment\Wallet::IN_PAYMENT,
			'amount' => 120.00,
			'payment' => new \payment\Payment([
				'method' => $this->getMethodTransfer(),
				'paidAt' => \Clock::date(),
			]),
		]);

		\payment\WalletLib::create($eWallet);

		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Recharge du décor FEC');

		$this->createReconciliation(\bank\Reconciliation::WALLET, \payment\PaymentLib::getById($eWallet['payment']['id']), $eCashflow);

		return [\payment\PaymentLib::getById($eWallet['payment']['id']), \bank\CashflowLib::getById($eCashflow['id'])];

	}

	/** Le rapprochement par le formulaire de l'écran. */
	private function createReconciliation(string $source, \payment\Payment $ePayment, \bank\Cashflow $eCashflow): void {

		$fw = new \FailWatch();

		$eReconciliation = new \bank\Reconciliation(['source' => $source]);
		$eReconciliation->build(['cashflow', 'payment', 'paymentMethod'], [
			'cashflow' => $eCashflow['id'],
			'payment' => $ePayment['id'],
			'paymentMethod' => $ePayment['method']['id'],
		]);

		$this->assertTrue($fw->ok(), 'décor : le formulaire accepte le rapprochement '.json_encode($fw->get()));

		$eReconciliation->merge(['source' => $source, 'amount' => $ePayment['amountIncludingVat']]);

		\bank\ReconciliationLib::create($eReconciliation);

	}

	/** Une facture de ce montant réglée par une part de l'opération bancaire. */
	private function reconcile(\bank\Cashflow $eCashflow, float $amount): \payment\Payment {

		$this->setAdminOnline();

		$eInvoice = $this->createInvoice($this->createSaleWithItems([[$amount, 20.0]], withPayment: FALSE));
		$ePayment = $this->createPayment($eInvoice, $amount, $this->getMethodTransfer());

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => \bank\CashflowLib::getById($eCashflow['id']),
			'source' => \bank\Reconciliation::INVOICE,
			'payment' => \payment\PaymentTransactionLib::getAll($eInvoice, \payment\Payment::getSelection() + ['invoice' => \selling\Invoice::getSelection()])->find(fn(\payment\Payment $e) => $e->is($ePayment), limit: 1, default: new \payment\Payment()),
			'invoice' => \selling\InvoiceLib::getById($eInvoice['id']),
			'amount' => $amount,
		]));

		return \payment\PaymentLib::getById($ePayment['id']);

	}

	/**
	 * Une opération de 120,00 € rapprochée d'un règlement de 50,00 €, importé avec le reste en attente au 471, puis liée à la
	 * pièce du FEC qui l'enregistre aussi. Le rattachement refuse une opération déjà affectée : le lien des reprises d'avant
	 * ce refus s'écrit en base.
	 *
	 * @return array{0: \payment\Payment, 1: \bank\Cashflow}
	 */
	private function createDouble(): array {

		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC');
		$ePayment = $this->reconcile($eCashflow, 50.00);

		$this->importSales($ePayment['paidAt']);

		$this->link($eCashflow, $this->createFecBank('411', 120.00, $this->createThirdParty()));

		$this->assertDecorPresent(count($this->getLinkedHashes($eCashflow)) === 2, 'l\'opération bancaire liée à ses deux pièces');

		return [$ePayment, $eCashflow];

	}

	private function createCashflows(array $amounts): \Collection {
		return new \Collection(array_map(fn(float $amount) => $this->createCashflowOnBankAccount(($amount > 0.0) ? \bank\Cashflow::CREDIT : \bank\Cashflow::DEBIT, $amount, 'Virement du décor FEC'), $amounts));
	}

	/** Une seule écriture pour plusieurs opérations : rattachée à toutes depuis le journal, ou saisie pour toutes depuis la banque. */
	private function attachTogether(string $path, \Collection $cCashflow, float $amount, string $label): void {

		[$type, $accountNumber] = ($amount > 0.0) ? [\journal\Operation::CREDIT, self::ACCOUNT_SALE] : [\journal\Operation::DEBIT, self::ACCOUNT_PURCHASE];

		$result = $this->executePageAction($path, match($path) {
			'journal/operations:doAttach' => [
				'cashflow' => $cCashflow->getIds(),
				'operations' => $this->createEntry(\journal\JournalSetting::HASH_LETTER_WRITE, [[$type, $accountNumber, abs($amount)]])->getIds(),
				'thirdParty' => $this->createThirdParty()['id'],
			],
			'bank/cashflow:doAllocateGroup' => [
				'group' => $cCashflow->getIds(),
				'accountNumber' => [$accountNumber],
				'accountLabel' => [\account\AccountLabelLib::pad($accountNumber)],
				'type' => [$type],
			] + $this->getAllocateInput($cCashflow->first(), abs($amount)),
		});

		$this->assertEquals(\ReloadAction::class, $result, $label.' : la page rattache l\'écriture');

		foreach($cCashflow as $eCashflow) {
			$this->assertDecorPresent(count($this->getLinkedHashes($eCashflow)) === 1, $label.' : une écriture liée à l\'opération '.$eCashflow['id']);
		}

	}

	/** Les recettes moins les dépenses des écritures liées à l'opération, hors de la banque. */
	private function getEnteredAmount(\bank\Cashflow $eCashflow): float {

		return round(\journal\Operation::model()
			->select(['accountLabel', 'type', 'amount'])
			->whereHash('IN', $this->getLinkedHashes($eCashflow))
			->getCollection()
			->find(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::BANK_ACCOUNT_CLASS) === FALSE)
			->sum(fn(\journal\Operation $eOperation) => ($eOperation['type'] === \journal\Operation::CREDIT) ? $eOperation['amount'] : -$eOperation['amount']), 2);

	}

	private function link(\bank\Cashflow $eCashflow, \Collection $cOperation): void {

		foreach($cOperation as $eOperation) {

			$eOperationCashflow = new \journal\OperationCashflow([
				'operation' => $eOperation,
				'cashflow' => $eCashflow,
				'hash' => $eOperation['hash'],
			]);

			\journal\OperationCashflow::model()->insert($eOperationCashflow);

		}

	}

	private function getOperation(string $hash): \journal\Operation {

		return \journal\Operation::model()
			->select(['id'])
			->whereHash($hash)
			->sort(['id' => SORT_ASC])
			->get();

	}

	/** L'argent écrit au compte de banque par les pièces liées à l'opération, au débit s'il est positif. */
	private function getBankAmount(\bank\Cashflow $eCashflow): float {

		return round(\journal\OperationCashflow::model()
			->select(['operation' => ['accountLabel', 'type', 'amount']])
			->whereCashflow($eCashflow)
			->getCollection()
			->getColumnCollection('operation')
			->find(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::BANK_ACCOUNT_CLASS))
			->sum(fn(\journal\Operation $eOperation) => ($eOperation['type'] === \journal\Operation::DEBIT) ? $eOperation['amount'] : -$eOperation['amount']) ?? 0.0, 2);

	}

	/** La saisie d'une vente depuis l'opération bancaire, telle que son panneau la poste. */
	private function getAllocateInput(\bank\Cashflow $eCashflow, float $amount): array {

		return [
			'id' => $eCashflow['id'],
			'financialYear' => $this->getFinancialYear()['id'],
			'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_SELL)['id'] ?? NULL,
			'paymentMethod' => $this->getMethodTransfer()['id'],
			'paymentDate' => $eCashflow['date'],
			'date' => [$eCashflow['date']],
			'accountNumber' => [self::ACCOUNT_SALE],
			'accountLabel' => [\account\AccountLabelLib::pad(self::ACCOUNT_SALE)],
			'description' => ['Vente du décor'],
			'document' => [''],
			'thirdParty' => [$this->createThirdParty()['id']],
			'type' => [\journal\Operation::CREDIT],
			'amount' => [$amount],
			'vatRate' => ['0'],
			'vatValue' => ['0'],
			// Une vente sans taux se saisit avec une règle sans TVA : « Avec TVA » est refusé (`Operation::vatRate.missing`)
			'vatRule' => [\journal\Operation::VAT_0],
		];

	}

	/** @return array{0: \payment\Payment, 1: \bank\Cashflow} */
	private function createPurchaseReconciled(array $properties = []): array {

		$this->setAdminOnline();

		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -120.00, 'Prélèvement du décor FEC');

		$eReconciliation = new \bank\Reconciliation([
			'cashflow' => $eCashflow,
			'source' => \bank\Reconciliation::INVOICING,
			'invoicing' => $this->createInvoicingIn(120.00, 20.0, $properties + ['paymentAmount' => 0.0]),
			'paymentMethod' => $this->getMethodTransfer(),
			'amount' => -120.00,
		]);

		\bank\ReconciliationLib::create($eReconciliation);

		return [\payment\PaymentLib::getById(\bank\ReconciliationLib::getById($eReconciliation['id'])['payment']['id']), $eCashflow];

	}

	/** L'import de FEC dont ces écritures viennent. */
	private function createImport(\Collection $cOperation): \financialYear\Import {

		$eImport = new \financialYear\Import([
			'financialYear' => $this->getFinancialYear(),
			'filename' => 'fec-rattache.txt',
			'status' => \financialYear\Import::DONE,
			'content' => '',
			'rules' => [],
			'createdBy' => \user\ConnectionLib::getOnline(),
		]);

		\financialYear\Import::model()->insert($eImport);
		\journal\Operation::model()->whereHash($cOperation->first()['hash'])->update(['import' => $eImport]);

		return $eImport;

	}

	/** Le tiers que l'import de la facture a donné à son client. */
	private function getCustomerThirdParty(\payment\Payment $ePayment): \thirdParty\ThirdParty {

		$eThirdParty = \selling\Invoice::model()
			->select(['customer' => ['thirdParty']])
			->whereId(\payment\PaymentLib::getById($ePayment['id'])['invoice']['id'])
			->get()['customer']['thirdParty'];

		$this->assertDecorPresent($eThirdParty->notEmpty(), 'le tiers du client, créé à l\'import de sa facture');

		return $eThirdParty;

	}

	/**
	 * Un client que rien ne rattache à son tiers : celui du même SIREN, sous un autre nom, ou celui du même nom, dont le SIREN est autre.
	 *
	 * @return array{0: \selling\Customer, 1: \thirdParty\ThirdParty}
	 */
	private function createCustomerWithoutThirdParty(bool $isSameSiren): array {

		$name = 'Client sans tiers '.uniqid();
		$siren = random_int(100000000, 499999999);

		$eThirdParty = new \thirdParty\ThirdParty(['name' => $isSameSiren ? 'Tiers du SIREN '.uniqid() : $name, 'siren' => (string)$siren]);
		\thirdParty\ThirdPartyLib::create($eThirdParty); // Sans build() : il refuserait un SIREN tiré au hasard

		$eCustomer = new \selling\Customer([
			'structure' => $this->getStructureFull(),
			'type' => \selling\Customer::PRO,
			'destination' => \selling\Customer::INDIVIDUAL,
			'commercialName' => $name,
			'email' => 'cashflow-entry-'.uniqid().'@example.org',
			'siret' => ($isSameSiren ? $siren : $siren + 1).'00017',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
			'thirdParty' => new \thirdParty\ThirdParty(),
		]);

		\selling\CustomerLib::create($eCustomer); // Sans build() : le formulaire demande une adresse, que rien ne lit ici

		return [\selling\CustomerLib::getById($eCustomer['id']), $eThirdParty];

	}

	/**
	 * Une vente de 120,00 € à ce client, facturée ou non, du premier jour de l'exercice, réglée par un virement du jour et rapprochée.
	 *
	 * @return array{0: \payment\Payment, 1: \bank\Cashflow}
	 */
	private function createPaymentOfCustomer(\selling\Customer $eCustomer, bool $isInvoice): array {

		$this->setAdminOnline();

		$startDate = $this->getFinancialYear()['startDate'];
		$eSale = $this->createSaleWithItems(self::ITEMS_VAT, ['customer' => $eCustomer, 'type' => $eCustomer['type'], 'deliveredAt' => $startDate], withPayment: FALSE);

		if($isInvoice) {

			$eInvoice = $this->createInvoice($eSale);
			\selling\Invoice::model()->update($eInvoice, ['date' => $startDate]);

			$ePayment = $this->addPaymentReconciled($eInvoice, 120.00);

		} else {
			$ePayment = $this->createPayment($eSale, 120.00, $this->getMethodTransfer());
			$this->createReconciliation(\bank\Reconciliation::SALE, $ePayment, $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC'));
		}

		$ePayment = \payment\PaymentLib::getById($ePayment['id']);

		return [$ePayment, \bank\CashflowLib::getById($ePayment['cashflow']['id'])];

	}

	private function createThirdParty(): \thirdParty\ThirdParty {

		$eThirdParty = new \thirdParty\ThirdParty(['name' => 'Tiers <rattaché> '.uniqid()]);
		\thirdParty\ThirdPartyLib::create($eThirdParty); // Sans build() : il ne vérifierait que le nom, que uniqid() rend unique

		return $eThirdParty;

	}

	/**
	 * Une pièce du jour, une ligne par compte, sous une même empreinte. Le tiers est porté par ses lignes de tiers.
	 *
	 * @param list<array{0: string, 1: string, 2: float}> $lines Type, compte et montant
	 */
	private function createEntry(string $hashLetter, array $lines, \thirdParty\ThirdParty $eThirdParty = new \thirdParty\ThirdParty()): \Collection {

		$hash = \journal\OperationLib::generateHash($hashLetter);
		$document = 'FEC-'.uniqid();

		foreach($lines as [$type, $accountNumber, $amount]) {

			\journal\OperationLib::createFromValues([
				'financialYear' => $this->getFinancialYear()['id'],
				'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_BANK)['id'] ?? NULL,
				'hash' => $hash,
				'accountNumber' => $accountNumber,
				'accountLabel' => \account\AccountLabelLib::pad($accountNumber),
				'thirdParty' => \account\AccountLabelLib::isFromClasses($accountNumber, \account\AccountSetting::THIRD_ACCOUNT_DEBT_CLASSES) ? ($eThirdParty['id'] ?? NULL) : NULL,
				'date' => \Clock::date(),
				'paymentDate' => NULL,
				'description' => 'Pièce du décor',
				'document' => $document,
				'documentDate' => \Clock::date(),
				'amount' => $amount,
				'type' => $type,
				'vatRate' => 0,
			]);

		}

		return \journal\OperationLib::getByHash($hash);

	}

	/** La vente d'un FEC, au débit du client. */
	private function createFecSale(\thirdParty\ThirdParty $eThirdParty, float $amount): void {

		$this->createEntry(\journal\JournalSetting::HASH_LETTER_FEC_IMPORT, [
			[\journal\Operation::DEBIT, '411', $amount],
			[\journal\Operation::CREDIT, self::ACCOUNT_SALE, $amount],
		], $eThirdParty);

	}

	/** La banque d'un FEC contre un compte : un encaissement s'il est positif, un paiement sinon. */
	private function createFecBank(string $accountNumber, float $amount, \thirdParty\ThirdParty $eThirdParty = new \thirdParty\ThirdParty()): \Collection {

		return $this->createEntry(\journal\JournalSetting::HASH_LETTER_FEC_IMPORT, [
			[($amount > 0.0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT, \account\AccountSetting::BANK_ACCOUNT_CLASS, abs($amount)],
			[($amount > 0.0) ? \journal\Operation::CREDIT : \journal\Operation::DEBIT, $accountNumber, abs($amount)],
		], $eThirdParty);

	}

	/** La pièce de banque d'un FEC, rattachée à l'opération comme le fait la fin d'un import. */
	private function attachFec(\bank\Cashflow $eCashflow, string $accountNumber, float $amount, \thirdParty\ThirdParty $eThirdParty = new \thirdParty\ThirdParty()): \Collection {

		$cOperation = $this->createFecBank($accountNumber, $amount, $eThirdParty);

		$this->attachFecEntry($eCashflow, $cOperation);

		return $cOperation;

	}

	private function attachFecEntry(\bank\Cashflow $eCashflow, \Collection $cOperation): void {

		$attached = \bank\FecAttachLib::attach(['matched' => [[
			'eOperation' => $cOperation->first(),
			'eCashflow' => \bank\CashflowLib::getById($eCashflow['id']),
		]]]);

		$this->assertDecorPresent($attached === 1 and count($this->getLinkedHashes($eCashflow)) === 1, 'la pièce du FEC rattachée à l\'opération bancaire');

	}

	/** @return list<string> Les empreintes des pièces liées à l'opération bancaire */
	private function getLinkedHashes(\bank\Cashflow $eCashflow): array {

		return array_values(array_unique(\journal\OperationCashflow::model()
			->whereCashflow($eCashflow)
			->getColumn('hash')));

	}

	/**
	 * La modification d'une écriture liée à une opération bancaire, telle que son panneau la poste : sans la ligne de banque,
	 * et avec une ligne neuve quand il y a plus de montants que de lignes.
	 */
	private function getUpdateInput(string $hash, \bank\Cashflow $eCashflow, array $amounts, string $description): array {

		$cOperation = \journal\OperationLib::getByHash($hash)->find(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::BANK_ACCOUNT_CLASS) === FALSE);
		$eOperationFirst = $cOperation->first();
		$ids = array_values($cOperation->getIds());

		$input = [
			'hash' => $hash,
			'financialYear' => $eOperationFirst['financialYear']['id'],
			'cashflow' => $eCashflow['id'],
			'journalCode' => $eOperationFirst['journalCode']['id'] ?? '',
			'paymentMethod' => $this->getMethodTransfer()['id'],
			'paymentDate' => $eOperationFirst['paymentDate'] ?? $eOperationFirst['date'],
			'id' => $ids,
		];

		foreach($amounts as $index => $amount) {

			$input['amount'][$index] = $amount;

			foreach([
				'date' => $eOperationFirst['date'],
				'accountNumber' => $eOperationFirst['accountNumber'],
				'accountLabel' => $eOperationFirst['accountLabel'],
				'description' => $description,
				'document' => $eOperationFirst['document'] ?? '',
				'thirdParty' => $eOperationFirst['thirdParty']['id'] ?? '',
				'type' => \journal\Operation::CREDIT,
				'vatRate' => '0',
				'vatRule' => $eOperationFirst['vatRule'] ?? '',
				'vatValue' => '0',
			] as $property => $value) {
				$input[$property][$index] = $value;
			}

		}

		return $input;

	}

	/** @return list<array{0: string, 1: string, 2: float, 3: string}> Le compte, le sens, le montant et le libellé de chaque ligne */
	private function readLines(string $hash): array {

		return array_values(\journal\Operation::model()
			->select(['id', 'accountLabel', 'type', 'amount', 'description'])
			->whereHash($hash)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\journal\Operation $eOperation) => [$eOperation['accountLabel'], $eOperation['type'], (float)$eOperation['amount'], $eOperation['description']]));

	}

	private function getHash(\payment\Payment $ePayment): ?string {
		return \payment\PaymentLib::getById($ePayment['id'])['accountingHash'];
	}

	private function getInvoiceHash(\payment\Payment $ePayment): string {
		return (string)\selling\InvoiceLib::getById(\payment\PaymentLib::getById($ePayment['id'])['invoice']['id'])['accountingHash'];
	}

	private function getMonth(string $date): string {
		return substr($date, 0, 7).'-01';
	}

	/** Le règlement rapproché d'une opération bancaire de ce montant, que la pièce d'un FEC enregistre au nom du client. */
	private function reconcileEntered(\payment\Payment $ePayment, float $amount, \thirdParty\ThirdParty $eThirdParty): array {

		$ePayment = \payment\PaymentLib::getById($ePayment['id']);
		$eCashflow = $this->createCashflowOnBankAccount(($amount < 0.0) ? \bank\Cashflow::DEBIT : \bank\Cashflow::CREDIT, $amount, 'Virement du décor FEC');

		$this->createReconciliation($ePayment['source'], $ePayment, $eCashflow);
		$this->attachFec($eCashflow, '411', $amount, $eThirdParty);

		return [\payment\PaymentLib::getById($ePayment['id']), \bank\CashflowLib::getById($eCashflow['id'])];

	}

	/**
	 * Des ventes livrées en décembre 2025, en trésorerie, que la page de clôture constate pour ce qui en reste dû, puis
	 * octobre 2026, à l'engagement. L'acompte sur la première est facturé et importé avant cette clôture.
	 *
	 * @param list<list<array{0: float, 1: float}>> $sales Les articles de chaque vente
	 * @return array{0: list<\selling\Sale>, 1: \thirdParty\ThirdParty} Les ventes, et le tiers de leur client
	 */
	private function createAccruedSales(array $sales, string $vatChargeability, float $deposit = 0.0): array {

		$eFinancialYearAccrued = \financialYear\FinancialYearLib::getFinancialYearForDate('2025-12-10', \financialYear\FinancialYearLib::getAll());

		$this->assertDecorPresent($eFinancialYearAccrued->notEmpty(), 'l\'exercice 2025 de la structure '.static::STRUCTURE);

		$this->setClock('2026-10-15 10:00:00');
		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
		$this->setVatChargeability($vatChargeability);
		$this->setCashYear($eFinancialYearAccrued, \financialYear\FinancialYear::OPEN);

		$this->setClock('2025-12-10 10:00:00');
		$this->setAdminOnline();

		$accrued = array_map(fn(array $items) => $this->createSaleWithItems($items, ['hasVat' => TRUE], withPayment: FALSE), $sales);

		$eThirdParty = $this->createThirdParty();
		\selling\Customer::model()->update($accrued[0]['customer'], ['thirdParty' => $eThirdParty]);

		if($deposit > 0.0) {

			$ePayment = $this->createPayment($accrued[0], $deposit, $this->getMethodTransfer());
			$this->setInvoiceGenerated($this->createInvoiceDeposit($accrued[0], $ePayment));

			$ePayment = \payment\PaymentLib::getById($ePayment['id']);
			$this->createReconciliation($ePayment['source'], $ePayment, $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, $deposit, 'Virement du décor FEC'));

			$this->importSales('2025-12-10');
			$this->assertDecorPresent($this->getHash($ePayment) !== NULL, 'l\'acompte importé en trésorerie');

		}

		$this->setClock('2026-10-15 10:00:00');

		$this->executePageAction('financialYear/index:doWriteReconciliationEntry', [
			'id' => $eFinancialYearAccrued['id'],
			'checkKey' => \financialYear\ReconciliationLib::CHECK_ACCRUAL,
			'candidate' => array_map(fn(\selling\Sale $eSale) => \financialYear\ClosingAccrualLib::FAMILY_CUSTOMER.'-'.\financialYear\ClosingAccrualLib::SOURCE_SALE.'-'.$eSale['id'], $accrued),
		]);

		$this->assertDecorPresent(\financialYear\AccrualLib::getBySale(array_map(fn(\selling\Sale $eSale) => $eSale['id'], $accrued))->count() === count($accrued), 'les ventes constatées par la clôture');

		$this->setCashYear($eFinancialYearAccrued, \financialYear\FinancialYear::CLOSE);

		return [$accrued, $eThirdParty];

	}

	/** Un acompte de 60,00 € du jour sur cette vente, facturé, que la pièce d'un FEC enregistre déjà. */
	private function createDepositEntered(\selling\Sale $eSale, \thirdParty\ThirdParty $eThirdParty): array {

		$ePayment = $this->createPayment($eSale, 60.00, $this->getMethodTransfer());
		$this->createInvoiceDeposit($eSale, $ePayment);

		return $this->reconcileEntered($ePayment, 60.00, $eThirdParty);

	}

	/** Une facture de plusieurs ventes d'un même client, comme `createInvoice()` en fait une d'une vente. */
	private function createInvoiceOfSales(array $sales): \selling\Invoice {

		$cSale = new \Collection(array_map(fn(\selling\Sale $eSale) => \selling\SaleLib::getById($eSale['id']), $sales));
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

	/** L'import n'a écrit que la TVA de ce règlement, ou rien, et l'opération bancaire garde l'argent de la seule pièce du FEC. */
	private function assertVatOnce(array $payment, array $expected, string $label): void {

		[$ePayment, $eCashflow] = $payment;

		$this->assertEquals($expected, $this->aggregateOperations((string)$this->getHash($ePayment)), $label.' : l\'import n\'écrit que sa TVA encore en attente');
		$this->assertEquals((float)$eCashflow['amount'], $this->getBankAmount($eCashflow), $label.' : l\'argent, une seule fois');

	}

	/**
	 * Une vente, de 120,00 € par défaut, livrée en janvier 2027, encaissée en décembre 2026, à l'engagement les deux années.
	 *
	 * @param list<array{0: float, 1: float}> $items
	 * @return array{0: \selling\Sale, 1: \thirdParty\ThirdParty} La vente, et le tiers de son client
	 */
	private function createSaleOfNextYear(string $vatChargeability, array $items = self::ITEMS_VAT): array {

		$this->setAccrualNextYear($vatChargeability);

		$eSale = $this->createSaleWithItems($items, ['hasVat' => TRUE, 'deliveredAt' => '2027-01-10'], withPayment: FALSE);
		$eThirdParty = $this->createThirdParty();
		\selling\Customer::model()->update($eSale['customer'], ['thirdParty' => $eThirdParty]);

		return [$eSale, $eThirdParty];

	}

	/** Le 20 décembre 2026, 2026 et 2027 ouverts à l'engagement. */
	private function setAccrualNextYear(string $vatChargeability): void {

		foreach(['2027-01-10', '2026-12-20'] as $date) {
			$this->setClock($date.' 10:00:00');
			$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);
			$this->setStatus(\financialYear\FinancialYear::OPEN);
		}

		$this->setVatChargeability($vatChargeability);
		$this->setAdminOnline();

	}

	/**
	 * Un règlement est-il laissé de côté par l'écran de janvier 2027, puis montré par la clôture de 2027 ?
	 *
	 * @return array{0: bool, 1: bool}
	 */
	private function isShownNextYear(\payment\Payment $ePayment): array {

		$cPayment = ResumeLib::getMonthPayments($this->getStructureAccounting(), $ePayment['source'], new \Collection(), '2027-01-01', '2027-01-31', \invoicing\Invoicing::OUT);

		ImportLib::applyIgnoredReasons($cPayment);

		return [
			$cPayment->find(fn(\payment\Payment $e) => ($e->is($ePayment) and $e['ignoredReason'] !== NULL))->notEmpty(),
			$this->getAtClosing($ePayment)->notEmpty(),
		];

	}

	/**
	 * La TVA en attente du règlement d'une vente ou d'une facture d'un exercice clos, à l'écran d'un mois de l'exercice du jour et à sa clôture.
	 *
	 * @return array{0: ?float, 1: ?float} NULL quand le règlement n'y est pas
	 */
	private function getVatNextYear(\payment\Payment $ePayment, string $from): array {

		$eStructure = $this->getStructureAccounting();
		$cPayment = ResumeLib::getMonthPayments($eStructure, $ePayment['source'], new \Collection(), $from, date('Y-m-t', strtotime($from)), \invoicing\Invoicing::OUT);

		ImportLib::applyIgnoredReasons($cPayment);

		$ePaymentRead = $cPayment->find(fn(\payment\Payment $e) => ($e->is($ePayment) and $e['ignoredReason'] === ImportLib::IGNORED_ALREADY_ENTERED), limit: 1, default: new \payment\Payment());

		if($ePaymentRead->notEmpty()) {
			$this->assertRow($ePaymentRead);
		}

		return [
			$ePaymentRead['vatWaiting'] ?? NULL,
			$this->getAtClosing($ePayment)['vatWaiting'] ?? NULL,
		];

	}

	/** La TVA d'un document, que la structure passe elle-même de l'attente au compte de TVA. */
	private function flipVat(string $document, float $amount): void {

		[$pending, $collected] = ($amount > 0.0) ? [\journal\Operation::DEBIT, \journal\Operation::CREDIT] : [\journal\Operation::CREDIT, \journal\Operation::DEBIT];

		$this->createFlip($document, [
			[$pending, \account\AccountSetting::VAT_SELL_PENDING_CLASS, abs($amount)],
			[$collected, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, abs($amount)],
		]);

		// Le taux de la phrase, et la règle que la saisie propose pour ce compte
		\journal\Operation::model()
			->whereDocument($document)
			->whereAccountLabel('LIKE', \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT.'%')
			->update(['vatRate' => 20.00, 'vatRule' => \journal\Operation::VAT_STD_COLLECTED]);

	}

	private function setCashYear(\financialYear\FinancialYear $eFinancialYear, string $status): void {

		\financialYear\FinancialYear::model()
			->whereId($eFinancialYear['id'])
			->update(['accountingMode' => \financialYear\FinancialYear::ACCOUNTING, 'accountingType' => \financialYear\FinancialYear::CASH, 'status' => $status]);

		\financialYear\FinancialYearLib::deleteCache($this->getStructureAccounting());

	}

	/** Le règlement tel que l'écran du mois le montre : celui de cette date, ou à défaut celui où il est noté. */
	private function readPayment(\payment\Payment $ePayment, ?string $date = NULL): \payment\Payment {

		$this->setAdminOnline();

		[$type, $direction] = match($ePayment['source']) {
			\payment\Payment::INVOICING => ['invoicing', \invoicing\Invoicing::IN],
			\payment\Payment::INVOICE => ['invoice', \invoicing\Invoicing::OUT],
			\payment\Payment::SALE => ['sale', \invoicing\Invoicing::OUT],
		};

		$from = $this->getMonth($date ?? $ePayment['paidAt']);

		$cPayment = ResumeLib::getPayments($this->getStructureAccounting(), $type, $from, date('Y-m-t', strtotime($from)), $direction);

		ImportLib::applyIgnoredReasons($cPayment);

		$ePaymentRead = $cPayment->find(fn(\payment\Payment $e) => $e->is($ePayment), limit: 1, default: new \payment\Payment([
			'ignoredReason' => self::HIDDEN,
			'cashflowEntry' => NULL,
			'operations' => [],
		]));

		if($ePaymentRead['cashflowEntry'] !== NULL) {
			$this->assertRow($ePaymentRead);
		}

		return $ePaymentRead;

	}

	/** La ligne de l'écran ne dit pas ce que l'import n'écrira pas pour un règlement dont une écriture a déjà l'argent : un acompte, un écart. */
	private function assertRow(\payment\Payment $ePaymentRead): void {

		$row = $this->getRow($ePaymentRead);

		$this->assertEquals([], array_values(array_filter(self::ROW_TO_IMPORT, fn(string $text) => str_contains($row, $text))), 'la ligne ne dit que ce qui reste à faire : '.$row);

	}

	private function getRow(\payment\Payment $ePaymentRead): string {
		return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(new SaleUi()->getTableRow($this->getStructureAccounting(), $ePaymentRead, TRUE)), ENT_QUOTES));
	}

	/** Les règlements de factures du mois du jour que la synthèse compte à importer, ou les opérations d'une autre source. */
	private function countTodo(string $type = 'invoice'): int {

		$sources = ResumeLib::getImportSummary($this->getStructureAccounting(), $this->getFinancialYear())['months'][\Clock::month()]['sources'];

		return array_find($sources, fn(array $source) => $source['type'] === $type)['todo'];

	}

	/** Le bouton d'import des factures du mois de cette date, ou des ventes sans facture. */
	private function importSales(string $date, string $type = 'invoice'): void {

		$action = $this->executePageAction('preaccounting/sale:doImport', ['type' => $type, 'from' => $this->getMonth($date)]);

		$this->assertTrue(in_array($action, [\RedirectAction::class, \ReloadAction::class], TRUE), 'le mois du '.$date.' est importé : '.$action);

	}

	/** L'écriture d'un règlement lu avant, par la méthode privée que l'import appelle. */
	private function importPayment(\payment\Payment $ePayment): void {

		$eStructure = $this->getStructureAccounting();
		$eFinancialYear = $this->getFinancialYear();

		new \ReflectionMethod(ImportLib::class, 'importPayment')->invoke(
			NULL,
			$eFinancialYear,
			$ePayment,
			$ePayment['operations'],
			\account\AccountLib::deferred($eStructure, $eFinancialYear),
			\payment\MethodLib::getByStructure($eStructure, NULL, FALSE),
		);

	}

	/** Le motif que l'écran du mois donne à un règlement laissé de côté, vide quand l'import le prend ou que l'écran ne le montre pas. */
	private function getReasonText(\payment\Payment $ePayment): string {

		$ePaymentRead = $this->readPayment($ePayment);

		return in_array($ePaymentRead['ignoredReason'], [NULL, self::HIDDEN], TRUE) ? '' : new SaleUi()->getIgnoredReasonText($ePaymentRead['ignoredReason'], $ePaymentRead, $this->getStructureAccounting());

	}

	/** Le même motif, l'exercice clos le temps de la lecture. */
	private function getClosedText(\payment\Payment $ePayment): string {

		$this->setStatus(\financialYear\FinancialYear::CLOSE);
		$text = $this->getReasonText($ePayment);
		$this->setStatus(\financialYear\FinancialYear::OPEN);

		return $text;

	}

	/** La TVA que l'import écrira pour ce règlement, NULL quand la clôture ne le montre pas ou qu'il n'a rien à écrire. */
	private function getVatAtClosing(\payment\Payment $ePayment): ?float {

		$ePaymentClosing = $this->getAtClosing($ePayment);

		return ($ePaymentClosing->empty() or $ePaymentClosing['operations'] === []) ? NULL : $ePaymentClosing['vatWaiting'];

	}

	/** Une bascule de TVA saisie à la main sous le numéro d'une facture. */
	private function createFlip(string $document, array $lines): void {

		\journal\Operation::model()
			->whereId('IN', $this->createEntry(\journal\JournalSetting::HASH_LETTER_WRITE, $lines)->getIds())
			->update(['document' => $document]);

	}

	/** De la TVA du document change de compte, par une écriture saisie sous son numéro. */
	private function flipByHand(\payment\Payment $ePayment, string $accountFrom, string $accountTo, float $amount): void {

		$this->createFlip(\selling\InvoiceLib::getById($ePayment['invoice']['id'])['number'], [
			[\journal\Operation::DEBIT, $accountFrom, $amount],
			[\journal\Operation::CREDIT, $accountTo, $amount],
		]);

	}

	private function moveVatByEntry(\payment\Payment $ePayment, float $amount): void {
		$this->flipByHand($ePayment, \account\AccountSetting::VAT_SELL_PENDING_CLASS, \account\AccountSetting::VAT_CHARGES_TO_COLLECT_CLASS, $amount);
	}

	/** Par la page de l'écriture : la vente n'y calcule plus sa TVA, une ligne au 44587 la remplace. */
	private function moveVatInInvoice(\payment\Payment $ePayment, float $amount): void {

		$hash = $this->getInvoiceHash($ePayment);
		$cOperation = \journal\OperationLib::getByHash($hash)->find(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_CLASS) === FALSE);

		$lines = [];

		foreach($cOperation as $eOperation) {
			$lines[] = [$eOperation['id'], $eOperation['accountNumber'], $eOperation['accountLabel'], $eOperation['type'], (float)$eOperation['amount']];
		}

		$lines[] = [NULL, \account\AccountSetting::VAT_CHARGES_TO_COLLECT_CLASS, \account\AccountLabelLib::pad(\account\AccountSetting::VAT_CHARGES_TO_COLLECT_CLASS), \journal\Operation::CREDIT, $amount];

		$eOperationFirst = $cOperation->first();
		$input = [
			'hash' => $hash,
			'financialYear' => $eOperationFirst['financialYear']['id'],
			'journalCode' => $eOperationFirst['journalCode']['id'] ?? '',
			'paymentMethod' => '',
			'paymentDate' => '',
		];

		foreach($lines as $index => [$id, $accountNumber, $accountLabel, $type, $amountLine]) {

			// Le formulaire ne poste pas d'identifiant pour une ligne neuve
			if($id !== NULL) {
				$input['id'][$index] = $id;
			}

			foreach([
				'date' => $eOperationFirst['date'], 'accountNumber' => $accountNumber, 'accountLabel' => $accountLabel,
				'description' => $eOperationFirst['description'], 'document' => $eOperationFirst['document'],
				'thirdParty' => $eOperationFirst['thirdParty']['id'] ?? '', 'type' => $type, 'amount' => $amountLine,
				'vatRate' => '0', 'vatValue' => '0',
			] as $property => $value) {
				$input[$property][$index] = $value;
			}

		}

		$result = $this->executePageAction('journal/operation:doUpdate', $input);

		$this->assertDecorPresent(
			$this->aggregateOperations($this->getInvoiceHash($ePayment)) == ['41100000' => 120.00, '44587000' => -$amount, '70700000' => -100.00],
			'la page déplace la TVA de la facture : '.$result.' '.json_encode($this->aggregateOperations($this->getInvoiceHash($ePayment)))
		);

	}

	/** Un point de la clôture, tel que sa page le construit. */
	private function getClosingCheck(string $key): ?array {

		$eStructure = $this->getStructureAccounting();
		$eFinancialYear = $this->getFinancialYear();

		return array_find(
			\financialYear\ClosingLib::getChecks($eStructure, $eFinancialYear, \financialYear\ClosingLib::getChecksData($eStructure, $eFinancialYear)),
			fn(array $check) => $check['key'] === $key
		);

	}

	private function isShownAtClosing(\payment\Payment $ePayment): bool {
		return $this->getAtClosing($ePayment)->notEmpty();
	}

	/** Le règlement tel que la clôture le montre, vide quand elle ne le montre pas. */
	private function getAtClosing(\payment\Payment $ePayment): \payment\Payment {
		return ResumeLib::getEnteredToClose($this->getStructureAccounting(), $this->getFinancialYear())->find(fn(\payment\Payment $e) => $e->is($ePayment), limit: 1, default: new \payment\Payment());
	}

	/** Ce que l'écran du mois et la clôture disent ensemble d'un règlement qui n'a plus rien à importer. */
	private function getState(\payment\Payment $ePayment, bool $withClosing = TRUE, ?string $date = NULL): string {

		$ePaymentRead = $this->readPayment($ePayment, $date);

		$screen = match($ePaymentRead['ignoredReason']) {
			ImportLib::IGNORED_ALREADY_ENTERED => ($ePaymentRead['entryCheck'] === NULL) ? 'écarté sans rien à vérifier' : self::TO_CHECK,
			NULL => 'à importer',
			default => $ePaymentRead['ignoredReason'],
		};

		if($withClosing === FALSE) {
			return $screen;
		}

		$closing = $this->isShownAtClosing($ePayment) ? self::TO_CHECK : self::HIDDEN;

		return ($screen === $closing) ? $screen : 'écran : '.$screen.', clôture : '.$closing;

	}

	/** Les ventes à 20 % que compte la déclaration du mois de cette date. */
	private function getDeclaredSales(string $date): array {

		$check = \vat\VatLib::getForCheck($this->getStructureAccounting(), \vat\VatLib::getSearchForPeriod($this->getMonth($date), date('Y-m-t', strtotime($date))));

		return ($check['sales']['20'] ?? []) + ['amount' => 0.0, 'tax' => 0.0];

	}

}
?>
