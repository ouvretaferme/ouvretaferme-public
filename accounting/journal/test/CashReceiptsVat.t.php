<?php
namespace journal;

/**
 * Au livre des recettes, la TVA réglée avec le Trésor s'écrit à trois comptes, et à eux seuls : 44583 pour un
 * remboursement de crédit reçu, 44551 pour la TVA payée, 44581 pour un acompte versé. Elle est hors recettes et
 * dépenses (CGI, art. 64 bis ; BOI-BA-REG-10-20-10 § 360) : ni les totaux du livre, ni le livre-journal annuel, ni une
 * case de la déclaration de TVA ne la comptent. Refusés, ces comptes laissaient l'opération bancaire en attente, et
 * l'exercice ne se clôturait pas.
 *
 * Décor : F5, l'exercice courant posé tour à tour dans chacun des quatre régimes, dans la transaction du test. Une
 * structure sortie de la TVA est la non assujettie : elle reçoit encore son dernier remboursement.
 *
 * Lancement : dev/test package=journal file=CashReceiptsVat
 */
class CashReceiptsVatTest extends \bank\BankFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	/** Chaque compte, avec le sens où il s'écrit. */
	const ACCOUNTS = [
		'44583' => Operation::CREDIT,
		'44551' => Operation::DEBIT,
		'44581' => Operation::DEBIT,
	];

	/** Les autres comptes de TVA du plan, dont le compte entier et ceux que lit la déclaration. */
	const ACCOUNTS_REFUSED = ['445', '4452', '4455', '4456', '44562', '44566', '44567', '4457', '44571', '4458', '44586', '44587', '44588'];

	public function testTheBookReceivesThreeVatAccountsOnly(): void {

		foreach([\structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL, \structure\StructureSetting::CATEGORIE_JURIDIQUE_SARL, \structure\StructureSetting::CATEGORIE_JURIDIQUE_AUTRE, NULL] as $legalCategory) {

			foreach([FALSE, TRUE] as $fromBank) {

				$label = ', forme '.($legalCategory ?? 'inconnue').($fromBank ? ', depuis la banque' : ', au livre journal');

				foreach(array_keys(self::ACCOUNTS) as $account) {
					$this->assertTrue(CashReceiptsBookLib::acceptAccount((string)$account, FALSE, $fromBank, $legalCategory), $account.' est un compte du livre'.$label);
				}

				foreach(self::ACCOUNTS_REFUSED as $account) {
					$this->assertFalse(CashReceiptsBookLib::acceptAccount($account, FALSE, $fromBank, $legalCategory), $account.' n\'est pas un compte du livre'.$label);
				}

			}

		}

		foreach(array_keys(self::ACCOUNTS) as $account) {
			$this->assertEquals(CashReceiptsBookLib::OTHERS, CashReceiptsBookLib::getSection(\account\AccountLabelLib::pad((string)$account)), $account.' est hors recettes et dépenses');
			$this->assertEquals(CashReceiptsBookLib::VAT, CashReceiptsBookLib::getOtherNature(\account\AccountLabelLib::pad((string)$account)), $account.' est de la TVA');
		}

		foreach(self::ACCOUNTS_REFUSED as $account) {
			$this->assertEquals(NULL, CashReceiptsBookLib::getSection(\account\AccountLabelLib::pad($account)), $account.' ne se range dans aucune section');
		}

	}

	/** La recherche de compte et la saisie lisent la même liste, dans chaque régime. */
	public function testEachRegimeTheThreeAccountsAreEntered(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setRegime($accountingMode, $hasVat);
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			foreach([CashReceiptsBookLib::FROM_JOURNAL, CashReceiptsBookLib::FROM_BANK] as $manualFrom) {

				foreach(self::ACCOUNTS as $account => $type) {
					$this->assertEquals([], $this->getErrors((string)$account, $type, Operation::VAT_HC, $manualFrom), $regime.' : le '.$account.' se saisit, '.$manualFrom);
				}

				foreach(['445', '44562', '44566', '44571'] as $account) {

					$errors = $this->getErrors($account, Operation::DEBIT, Operation::VAT_HC, $manualFrom);

					$this->assertEquals($isCashReceipts, in_array('Operation::accountNumber.cashReceipts', $errors), $regime.' : le '.$account.' est refusé au livre, '.$manualFrom);

				}

			}

			if($isCashReceipts) {

				$classes = $this->searchAccounts('445');
				sort($classes);

				$this->assertEquals(['44551', '44581', '44583'], $classes, $regime.' : la recherche de compte ne propose que ces trois comptes de TVA');

			}

		});

		$this->assertTrue(str_contains(AlertUi::getError('Operation::accountNumber.cashReceipts', []), 'TVA payée ou remboursée'), 'le refus d\'un compte nomme la TVA parmi ce que le livre reçoit');

	}

	/**
	 * Une règle qui calcule de la TVA écrirait une 4456 ou une 4457 à côté du paiement, que la déclaration lirait. Une
	 * ligne en base garde sa règle sur son compte, mais ne l'emporte pas sur l'un des trois.
	 *
	 * Une non assujettie règle encore la TVA d'une période où elle était redevable. Le paiement n'a pas de TVA à lui : sa
	 * ligne est exonérée quelle que soit la règle envoyée, et rien ne la refuse.
	 */
	public function testEachRegimeAVatPaymentHasNoVat(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setRegime($accountingMode, $hasVat);
			$isRefusable = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS and $hasVat);

			// Une non assujettie peut devoir la TVA d'un achat autoliquidé sans la déduire (CGI, art. 283, 2 ; repris au 1er
			// janvier 2027 par CIBS, art. L215-5) : cette règle ne se juge ici que chez une assujettie
			$vatRuleDeposit = $hasVat ? Operation::VAT_AUTO_LIQUIDATION : Operation::VAT_STD_DEDUCTIBLE;

			foreach([
				['un remboursement en TVA collectée', $isRefusable, '44583', Operation::CREDIT, Operation::VAT_STD_COLLECTED, CashReceiptsBookLib::FROM_BANK, NULL, NULL],
				['un remboursement en TVA du compte', $isRefusable, '44583', Operation::CREDIT, Operation::VAT_STD, CashReceiptsBookLib::FROM_BANK, NULL, NULL],
				['une TVA payée en TVA déductible', $isRefusable, '44551', Operation::DEBIT, Operation::VAT_STD_DEDUCTIBLE, CashReceiptsBookLib::FROM_BANK, NULL, NULL],
				['un acompte en '.$vatRuleDeposit, $isRefusable, '44581', Operation::DEBIT, $vatRuleDeposit, CashReceiptsBookLib::FROM_BANK, NULL, NULL],
				['un remboursement exonéré', FALSE, '44583', Operation::CREDIT, Operation::VAT_0, CashReceiptsBookLib::FROM_BANK, NULL, NULL],
				['un achat en TVA déductible', FALSE, '6063', Operation::DEBIT, Operation::VAT_STD_DEDUCTIBLE, CashReceiptsBookLib::FROM_JOURNAL, NULL, NULL],
				['ce que le produit écrit lui-même', FALSE, '44551', Operation::DEBIT, Operation::VAT_STD_DEDUCTIBLE, NULL, NULL, NULL],
				['une ligne en base, sur sa règle et son compte', FALSE, '44551', Operation::DEBIT, Operation::VAT_STD_DEDUCTIBLE, CashReceiptsBookLib::FROM_JOURNAL, '44551', Operation::VAT_STD_DEDUCTIBLE],
				['un achat qui passe au 44551 avec sa règle', $isRefusable, '44551', Operation::DEBIT, Operation::VAT_STD_DEDUCTIBLE, CashReceiptsBookLib::FROM_JOURNAL, '6063', Operation::VAT_STD_DEDUCTIBLE],
			] as [$case, $isRefused, $account, $type, $vatRule, $manualFrom, $accountBefore, $vatRuleBefore]) {

				[$errors, $eOperation] = $this->buildLine($account, $type, $vatRule, $manualFrom, $accountBefore, $vatRuleBefore);

				$this->assertEquals($isRefused ? ['Operation::vatRule.cashReceiptsVat'] : [], $errors, $regime.' : '.$case.', ce qui est refusé');

				if($isRefused === FALSE) {
					$this->assertEquals($hasVat ? $vatRule : Operation::VAT_0, $eOperation['vatRule'], $regime.' : '.$case.', la règle retenue');
					$this->assertEquals($hasVat ? 20.0 : 0.0, $eOperation['vatRate'], $regime.' : '.$case.', le taux retenu');
				}

			}

		});

		$this->assertTrue(AlertUi::getError('Operation::vatRule.cashReceiptsVat', []) !== NULL, 'le refus a son message');

		// À l'engagement, le contrôle du livre ne juge ni le compte ni la règle
		foreach([TRUE, FALSE] as $hasVat) {

			$regime = $this->setRegime(\financialYear\FinancialYear::ACCOUNTING, $hasVat, \financialYear\FinancialYear::ACCRUAL).', engagement';

			foreach(['44583', '44551', '44581', '44566', '44571'] as $account) {
				$this->assertEquals([], $this->getErrors($account, Operation::DEBIT, Operation::VAT_STD_DEDUCTIBLE, CashReceiptsBookLib::FROM_JOURNAL), $regime.' : le '.$account.' se saisit sans refus');
			}

		}

	}

	/**
	 * Un remboursement de 700, un paiement de 300 et un acompte de 50, à côté d'une vente de 100 et d'un achat de 40 :
	 * le livre les montre hors recettes et dépenses, et rien d'autre ne bouge.
	 */
	public function testEachRegimeNoTotalReadsTheVatPayments(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setRegime($accountingMode, $hasVat);

			$this->line('701', Operation::CREDIT, 100.00);
			$this->line('6063', Operation::DEBIT, 40.00);

			$before = $this->book();
			$fiscalBefore = $this->fiscal();

			$refund = $this->line('44583', Operation::CREDIT, 700.00);
			$payment = $this->line('44551', Operation::DEBIT, 300.00);
			$deposit = $this->line('44581', Operation::DEBIT, 50.00);

			$after = $this->book();
			$fiscalAfter = $this->fiscal();

			foreach($fiscalBefore as $name => $value) {
				$this->assertEquals($value, $fiscalAfter[$name], $regime.' : '.$name.' ne change pas');
			}

			if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
				$this->assertEquals(0, $after[CashReceiptsBookLib::OTHERS]['cOperation']->count(), $regime.' : aucun livre');
				return;
			}

			$this->assertTrue($fiscalBefore['la Synthèse']['receipts'] >= 100.0, $regime.' : la vente du décor est dans la Synthèse comparée');

			$others = $after[CashReceiptsBookLib::OTHERS];

			foreach([$refund => 700.0, $payment => -300.0, $deposit => -50.0] as $operation => $amount) {

				if($this->assertTrue($others['cOperation']->offsetExists($operation), $regime.' : l\'écriture de '.$amount.' est au livre') === FALSE) {
					continue;
				}

				$eOperation = $others['cOperation'][$operation];

				$this->assertEquals($amount, $eOperation['amountIncludingVat'], $regime.' : ce qui entre est positif, ce qui sort négatif');
				$this->assertEquals(0.0, abs($eOperation['vatAmount']), $regime.' : sans TVA de son côté');
				$this->assertEquals(CashReceiptsBookLib::VAT, $eOperation['nature'], $regime.' : sous la TVA');

			}

			$this->assertEquals(350.0, round($others['total']['amountExcludingVat'] - $before[CashReceiptsBookLib::OTHERS]['total']['amountExcludingVat'], 2), $regime.' : 700 moins 300 moins 50');

			foreach([CashReceiptsBookLib::RECEIPTS, CashReceiptsBookLib::PURCHASES, CashReceiptsBookLib::ASSETS] as $section) {
				$this->assertEquals($before[$section]['total'], $after[$section]['total'], $regime.' : le total de '.$section.' ne change pas');
			}

			$sheets = new CashReceiptsBookUi()->getXlsx($after, $hasVat, FALSE);
			$rows = array_filter($sheets[CashReceiptsBookUi::getSectionName(CashReceiptsBookLib::OTHERS)]['rows'], fn(array $row) => in_array('TVA payée et remboursée', $row, TRUE));

			$this->assertTrue(count($rows) >= 3, $regime.' : le tableur nomme la nature de chaque ligne');

			$pdf = new CashReceiptsBookUi()->getPdf(
				\financialYear\FinancialYearLib::getIdentity($this->eStructure, $this->getFinancialYear()),
				$this->getFinancialYear(),
				[],
				new \thirdParty\ThirdParty(),
				[],
				$after,
				CashReceiptsBookLib::summarizeBook($after, TRUE),
				$hasVat
			);

			$this->assertTrue(str_contains($pdf, 'TVA payée et remboursée'), $regime.' : le PDF aussi');

		});

	}

	/**
	 * Le cas signalé : un remboursement reçu en banque. Son attribution au 44583 écrit la ligne et sa contrepartie de
	 * banque, sans ligne de TVA, et l'opération ne bloque plus la clôture. Dissociée, elle attend de nouveau et bloque.
	 */
	public function testEachRegimeTheRefundIsAllocatedThenDissociated(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setRegime($accountingMode, $hasVat);

			foreach(self::ACCOUNTS as $account => $type) {

				$account = (string)$account;
				$waiting = $this->countWaiting();

				$eCashflow = $this->createBankCashflow($type, ($type === Operation::CREDIT) ? 224.00 : -224.00, 'Trésor public (test)');

				$this->assertEquals($waiting + 1, $this->countWaiting(), $regime.' : l\'opération en attente retient la clôture');

				$cOperation = $this->allocate($eCashflow, $account);
				$accounts = array_map(strval(...), array_values($cOperation->getColumn('accountNumber')));

				$this->assertEquals(2, count($accounts), $regime.' : le '.$account.' et sa contrepartie de banque, sans autre ligne');
				$this->assertTrue(in_array($account, $accounts, TRUE), $regime.' : la ligne est au '.$account);
				$this->assertEquals(\bank\Cashflow::ALLOCATED, \bank\CashflowLib::getById($eCashflow['id'])['status'], $regime.' : l\'opération a son écriture');
				$this->assertEquals($waiting, $this->countWaiting(), $regime.' : elle ne retient plus la clôture');

				OperationLib::unlinkCashflow(\bank\CashflowLib::getById($eCashflow['id']), 'delete');

				$this->assertEquals(\bank\Cashflow::WAITING, \bank\CashflowLib::getById($eCashflow['id'])['status'], $regime.' : dissociée, l\'opération attend de nouveau');
				$this->assertEquals($waiting + 1, $this->countWaiting(), $regime.' : et retient de nouveau la clôture');
				$this->assertEquals(0, Operation::model()->whereId('IN', $cOperation->getIds())->count(), $regime.' : ses écritures sont supprimées');

			}

		});

	}

	/**
	 * Dissociée sans être supprimée, ou saisie au livre journal avant l'opération bancaire, l'écriture se propose au
	 * rattachement : au livre elle est l'écriture elle-même. Une ligne 44571 ne s'y propose jamais, et en
	 * comptabilité aucun compte de TVA.
	 */
	public function testEachRegimeTheVatPaymentIsProposedForAttach(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setRegime($accountingMode, $hasVat);
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			$refund = $this->line('44583', Operation::CREDIT, 224.00);
			$collected = $this->line('44571', Operation::CREDIT, 12.00);
			$sale = $this->line('701', Operation::CREDIT, 30.00);

			$eCashflow = $this->createBankCashflow(\bank\Cashflow::CREDIT, 224.00, 'Trésor public (test)');

			$cOperation = OperationLib::getForAttachQuery($eCashflow, new \Search([
				'query' => '',
				'thirdParty' => new \thirdParty\ThirdParty(),
				'excludedOperationIds' => [],
				'excludedPrefix' => [],
			]));

			$ids = $cOperation->getColumn('id');

			$this->assertEquals($isCashReceipts, in_array($refund, $ids), $regime.' : le remboursement est proposé au livre seulement');
			$this->assertFalse(in_array($collected, $ids), $regime.' : une TVA collectée ne l\'est pas');
			$this->assertTrue(in_array($sale, $ids), $regime.' : une vente l\'est toujours');

			if($isCashReceipts === FALSE) {
				return;
			}

			CashReceiptsBookLib::fillAttachNature($cOperation, TRUE);

			$eOperation = $cOperation->find(fn(Operation $eOperation) => $eOperation['id'] === $refund)->first();

			if($this->assertTrue($eOperation !== NULL and $eOperation->notEmpty(), $regime.' : le remboursement se retrouve') === FALSE) {
				return;
			}

			$this->assertEquals('TVA payée et remboursée', CashReceiptsBookUi::getAttachNatureName($eOperation['cashReceiptsNature']), $regime.' : la nature a son nom');
			$this->assertTrue(str_contains(OperationWriteUi::getAutocomplete($eCashflow, $eOperation)['itemHtml'], \util\TextUi::money(224.0)), $regime.' : et l\'écriture se lit dans la liste');

			\bank\CashflowLib::attachOperations(new \Collection([$eCashflow]), [$refund], new \thirdParty\ThirdParty());

			$this->assertEquals(\bank\Cashflow::ALLOCATED, \bank\CashflowLib::getById($eCashflow['id'])['status'], $regime.' : le rattachement règle l\'opération');

			OperationLib::unlinkCashflow(\bank\CashflowLib::getById($eCashflow['id']), 'dissociate');

			$this->assertEquals(\bank\Cashflow::WAITING, \bank\CashflowLib::getById($eCashflow['id'])['status'], $regime.' : dissociée, l\'opération attend de nouveau');
			$this->assertTrue(OperationLib::getById($refund)->notEmpty(), $regime.' : et l\'écriture reste au livre');

		});

	}

	/** Le remboursement écrit au livre répond à la question « l'avez-vous reçu ? » d'une déclaration antérieure. */
	public function testTheRefundAnswersTheDeclaration(): void {

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, TRUE);

		$yesterday = date('Y-m-d', strtotime(\Clock::date().' - 1 day'));

		if($this->assertDecorPresent(OperationLib::hasVatRefundAfter($yesterday) === FALSE, 'aucun remboursement après la veille sur F5 avant le cas') === FALSE) {
			return;
		}

		$this->line('44551', Operation::DEBIT, 80.00);
		$this->assertFalse(OperationLib::hasVatRefundAfter($yesterday), 'une TVA payée n\'est pas un remboursement');

		$this->line('44583', Operation::CREDIT, 224.00);
		$this->assertTrue(OperationLib::hasVatRefundAfter($yesterday), 'le remboursement reçu est vu');
		$this->assertFalse(OperationLib::hasVatRefundAfter(\Clock::date()), 'mais pas par une déclaration dont la période le contient');

	}

	/** Le livre par l'exercice, comme l'écran le lit. */
	private function book(): array {

		return CashReceiptsBookLib::getBookByFinancialYear($this->getFinancialYear(), new \Search(['financialYear' => $this->getFinancialYear()]));

	}

	/** Tout ce que la TVA réglée ne doit pas déplacer, lu par les méthodes du produit. */
	private function fiscal(): array {

		$eFinancialYear = $this->getFinancialYear();
		$cFinancialYear = new \Collection([$eFinancialYear['id'] => $eFinancialYear]);
		[$startDate, $endDate] = [$eFinancialYear['startDate'], $eFinancialYear['endDate']];

		$income = [];
		foreach(IncomeBookLib::getSections($startDate, $endDate, $cFinancialYear) as $category => $section) {
			$income[$category] = $section['total'];
		}

		$values = [
			'la Synthèse' => CashReceiptsBookLib::getSynthesis($startDate, $endDate, $cFinancialYear)['summary'],
			'le livre-journal annuel' => $income,
		];

		// Le formulaire se lit sur l'exercice : la CA3 trimestrielle, puis la CA12 agricole annuelle
		foreach([\financialYear\FinancialYear::QUARTERLY, \financialYear\FinancialYear::ANNUALLY] as $vatFrequency) {

			$eFinancialYearVat = clone $eFinancialYear;
			$eFinancialYearVat['vatSystem'] = \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE;
			$eFinancialYearVat['vatFrequency'] = $vatFrequency;

			$this->eStructure['eFinancialYear'] = $eFinancialYearVat;

			$search = new \Search(['minDate' => $startDate, 'maxDate' => $endDate, 'financialYear' => new \financialYear\FinancialYear()]);

			$values['la déclaration de TVA ('.$vatFrequency.')'] = \vat\VatLib::getVatDataDeclaration($this->eStructure, $eFinancialYearVat, $search, precision: 2);

		}

		$this->eStructure['eFinancialYear'] = $eFinancialYear;

		return $values;

	}

	/** Les opérations bancaires de l'exercice que la clôture attend. */
	private function countWaiting(): int {

		$checks = \financialYear\ClosingLib::getCashReceiptsChecks($this->eStructure, $this->getFinancialYear());

		return \financialYear\ClosingLib::countCashflowWaiting($checks['notClosedBankCashflow']);

	}

	private function line(string $account, string $type, float $amount): int {

		return OperationLib::createFromValues([
			'financialYear' => $this->getFinancialYear()['id'],
			'date' => \Clock::date(),
			'accountNumber' => $account,
			'accountLabel' => \account\AccountLabelLib::pad($account),
			'hash' => OperationLib::generateHash(JournalSetting::HASH_LETTER_WRITE),
			'description' => 'Écriture de TVA au livre (test)',
			'type' => $type,
			'amount' => $amount,
		])['id'];

	}

	/** Attribue l'opération comme le formulaire de la banque la poste (`doAllocate`), sans justificatif. */
	private function allocate(\bank\Cashflow $eCashflow, string $account): \Collection {

		$eMethod = $this->getMethod();

		$_POST = [
			'journalCode' => $this->getJournalCode($eCashflow['amount'])['id'],
			'paymentMethod' => $eMethod['id'],
		];

		$input = [
			'financialYear' => $this->getFinancialYear()['id'],
			'cashflow' => $eCashflow['id'],
			'paymentMethod' => $eMethod['id'],
			'paymentDate' => $eCashflow['date'],
			'date' => [0 => $eCashflow['date']],
			'accountNumber' => [0 => $account],
			'accountLabel' => [0 => \account\AccountLabelLib::pad($account)],
			'description' => [0 => 'Trésor public (test)'],
			'document' => [0 => ''],
			'thirdParty' => [0 => ''],
			'type' => [0 => $eCashflow['type']],
			'amount' => [0 => abs($eCashflow['amount'])],
			'vatRate' => [0 => '0'],
			'vatValue' => [0 => '0'],
			'vatRule' => [0 => Operation::VAT_HC],
		];

		$cOperation = \bank\CashflowLib::allocate($this->eStructure, $eCashflow, $this->getFinancialYear(), $input, FALSE, $input);

		$_POST = [];

		return $cOperation;

	}

	private function getErrors(string $account, string $type, string $vatRule, ?string $manualFrom): array {
		return $this->buildLine($account, $type, $vatRule, $manualFrom, NULL, NULL)[0];
	}

	/** @return array{0: string[], 1: Operation} Les refus de la ligne envoyée au taux de 20 %, tels que `build()` les pose, puis la ligne */
	private function buildLine(string $account, string $type, string $vatRule, ?string $manualFrom, ?string $accountBefore, ?string $vatRuleBefore): array {

		$eFinancialYear = $this->getFinancialYear();

		$fw = new \FailWatch();

		$eOperation = new Operation([
			'manualFrom' => $manualFrom,
			'accountNumberBefore' => $accountBefore,
			'vatRuleBefore' => $vatRuleBefore,
			'eOperationBefore' => new Operation(),
		]);

		$eOperation->build(['financialYear', 'date', 'accountNumber', 'type', 'vatRate', 'vatRule'], [
			'financialYear' => $eFinancialYear['id'],
			'date' => $eFinancialYear['startDate'],
			'accountNumber' => $account,
			'type' => $type,
			'vatRate' => 20.0,
			'vatRule' => $vatRule,
		], new \PropertyList(origin: 'entry'));

		return [array_column($fw->get(), 1), $eOperation];

	}

	private function searchAccounts(string $query): array {

		return array_values(\account\AccountLib::getAll(new \Search([
			'forReceiptAccounting' => TRUE,
			'vatOnDebits' => FALSE,
			'fromBank' => TRUE,
			'natureAccounts' => [],
			'financialYear' => $this->getFinancialYear(),
			'visible' => TRUE,
			'status' => \account\Account::ACTIVE,
		]), $query)->getColumn('class'));

	}

	private function setRegime(string $accountingMode, bool $hasVat, string $accountingType = \financialYear\FinancialYear::CASH): string {

		// Trésorerie par défaut dans les deux régimes : l'engagement ferme la dissociation et le rattachement
		$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat, $accountingType);

		$this->eStructure['eFinancialYear'] = $this->getFinancialYear();

		return $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

	}

}
?>
