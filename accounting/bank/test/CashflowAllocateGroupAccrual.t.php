<?php
namespace bank;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * « Créer de nouvelles écritures » depuis plusieurs opérations bancaires, la page rejouée entière, dans chaque régime et
 * chaque tenue. À l'engagement, elle aboutit comme depuis une opération seule : les écritures que le geste vient de
 * créer reçoivent une ligne de banque par opération. Une écriture qui existait avant le geste, sans ligne de banque,
 * garde son refus (`CashflowLib::attach()`).
 *
 * Montants : deux débits de 30 et 70 €, donc 100 € à répartir, et deux lignes de banque de 30 et 70 €. À la même
 * date, une seule écriture. À deux dates, une écriture par opération, chacune à la date de son relevé : deux débits de
 * 50 € sur une charge de 83,33 € HT et 16,67 € de TVA donnent 41,66 + 8,34 puis 41,67 + 8,33. L'arrondi de la TVA
 * (8,335) se compense sur le HT de la première, et la dernière prend le reste.
 *
 * Lancement : dev/test package=bank file=CashflowAllocateGroupAccrual
 */
class CashflowAllocateGroupAccrualTest extends BankFixtureTest {

	use \structure\PageReplayFixture;

	private const AMOUNT_FIRST = 30.0;
	private const AMOUNT_SECOND = 70.0;
	private const AMOUNT = 100.0;
	private const AMOUNT_HALF = 50.0;

	private const ACCOUNT_CHARGE = '627';
	private const SUPPLIER = \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS;

	public function testGroupIsWrittenInEveryRegime(): void {

		if($this->requireGroupDecor() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$accountingTypes = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS)
				? [\financialYear\FinancialYear::CASH]
				: [\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::CASH];

			foreach($accountingTypes as $accountingType) {

				$this->setRegime($accountingMode, $accountingType, $hasVat);

				$regime = $accountingMode.', '.$accountingType.($hasVat ? ', assujettie' : ', non assujettie');

				$this->checkCharge($regime, $hasVat);
				$this->checkChargeSplit($regime, $hasVat);
				$this->checkSmallLineSplit($regime, $hasVat);

				if($accountingType === \financialYear\FinancialYear::ACCRUAL) {
					$this->checkSupplierSettlement($regime);
					$this->checkSupplierSettlementSplit($regime);
				}

			}

		});

	}

	/** Les lignes d'une charge, TVA comprise quand la structure est assujettie, et une ligne de banque par opération. */
	private function checkCharge(string $regime, bool $hasVat): void {

		$amount = $hasVat ? 83.33 : self::AMOUNT;
		$vat = round(self::AMOUNT - $amount, 2);

		[$thrown, $cashflows] = $this->allocateGroup(self::ACCOUNT_CHARGE, new \thirdParty\ThirdParty(), $amount, $vat);

		if($this->assertAllocated($thrown, $regime.' : la charge') === FALSE) {
			return;
		}

		$this->checkPiece($cashflows, $hasVat ? 2 : 1, $regime.' : la charge');

	}

	/**
	 * Deux opérations à deux dates : une écriture par opération, chacune à une seule date, la sienne, TVA comprise. La TVA
	 * de chaque règlement tombe ainsi dans la période de son opération, et les deux écritures redonnent la grille saisie.
	 */
	private function checkChargeSplit(string $regime, bool $hasVat): void {

		$amount = $hasVat ? 83.33 : self::AMOUNT;
		$vat = round(self::AMOUNT - $amount, 2);

		[$thrown, $cashflows] = $this->allocateGroup(self::ACCOUNT_CHARGE, new \thirdParty\ThirdParty(), $amount, $vat, [self::AMOUNT_HALF, self::AMOUNT_HALF], $this->getSplitDates());

		if($this->assertAllocated($thrown, $regime.' : la charge à deux dates') === FALSE) {
			return;
		}

		$expected = $hasVat ? [[41.66, 8.34], [41.67, 8.33]] : [[50.0, 0.0], [50.0, 0.0]];

		foreach($this->checkSplitPieces($cashflows, $regime.' : la charge à deux dates') as $position => $cOperation) {

			$label = $regime.' : la charge, écriture du '.$cashflows[$position]['date'];

			$this->assertEquals($expected[$position], [
				round($cOperation->find(fn(\journal\Operation $e) => \account\AccountLabelLib::isFromClass($e['accountLabel'], self::ACCOUNT_CHARGE))->sum(fn(\journal\Operation $e) => (float)$e['amount']), 2),
				round($cOperation->find(fn(\journal\Operation $e) => \account\AccountLabelLib::isFromClass($e['accountLabel'], \account\AccountSetting::VAT_CLASS))->sum(fn(\journal\Operation $e) => (float)$e['amount']), 2),
			], $label.' : sa part de la charge et de la TVA');

		}

	}

	/**
	 * Une ligne de 0,01 € saisie en premier, avant la charge, sur deux opérations de 50 € à deux dates : la première
	 * écriture prend le centime, la seconde n'a plus rien de cette ligne et ne l'écrit pas, au lieu d'une ligne à 0,00 €.
	 * Placée en premier, la ligne retirée laisse sa place vide : la charge garde son rang, son libellé et sa TVA. Assujettie,
	 * 83,32 € HT et 16,67 € de TVA donnent 41,65 + 8,34 puis 41,67 + 8,33 ; sinon 49,99 puis 50 €.
	 */
	private function checkSmallLineSplit(string $regime, bool $hasVat): void {

		$amount = $hasVat ? 83.32 : 99.99;
		$vat = round(self::AMOUNT - 0.01 - $amount, 2);

		$cashflows = [
			$this->createBankCashflow(Cashflow::DEBIT, -self::AMOUNT_HALF, 'Premier du groupe', $this->getSplitDates()[0]),
			$this->createBankCashflow(Cashflow::DEBIT, -self::AMOUNT_HALF, 'Second du groupe', $this->getSplitDates()[1]),
		];

		$account = \account\AccountLabelLib::pad(self::ACCOUNT_CHARGE);

		// Les lignes postées remplacent la ligne unique du panneau : replayAllocation() complète l'envoi sans les écraser
		$thrown = $this->replayAllocation('doAllocateGroup', $cashflows[0], [
			'group' => array_map(fn(Cashflow $e) => (string)$e['id'], $cashflows),
			'date' => [$cashflows[0]['date'], $cashflows[0]['date']],
			'accountNumber' => [self::ACCOUNT_CHARGE, self::ACCOUNT_CHARGE],
			'accountLabel' => [$account, $account],
			'description' => ['Petite ligne', 'Charge'],
			'document' => ['', ''],
			'thirdParty' => ['', ''],
			'type' => [\journal\Operation::DEBIT, \journal\Operation::DEBIT],
			'amount' => ['0.01', (string)$amount],
			'vatRate' => ['0', $hasVat ? '20' : '0'],
			'vatRule' => [\journal\Operation::VAT_HC, $hasVat ? \journal\Operation::VAT_STD : \journal\Operation::VAT_HC],
			'vatValue' => ['0', (string)$vat],
		], self::ACCOUNT_CHARGE, new \thirdParty\ThirdParty(), $amount, $vat);

		$label = $regime.' : une ligne de 0,01 € à deux dates';

		if($this->assertAllocated($thrown, $label) === FALSE) {
			return;
		}

		$expected = $hasVat ?
			[[['Petite ligne', 0.01], ['Charge', 41.65]], [['Charge', 41.67]]] :
			[[['Petite ligne', 0.01], ['Charge', 49.99]], [['Charge', 50.0]]];

		$expectedVat = $hasVat ? [8.34, 8.33] : [0.0, 0.0];

		$pieces = $this->checkSplitPieces($cashflows, $label);

		$this->assertEquals(2, count($pieces), $label.' : deux écritures');

		foreach($pieces as $position => $cOperation) {

			$pieceLabel = $label.', écriture du '.$cashflows[$position]['date'];

			$this->assertEquals([], array_values(array_map(
				fn(\journal\Operation $e) => $e['accountLabel'],
				iterator_to_array($cOperation->find(fn(\journal\Operation $e) => round((float)$e['amount'], 2) === 0.0))
			)), $pieceLabel.' : aucune ligne à 0,00 €');

			$this->assertEquals($expected[$position], array_values(array_map(
				fn(\journal\Operation $e) => [$e['description'], round((float)$e['amount'], 2)],
				iterator_to_array($cOperation->find(fn(\journal\Operation $e) => \account\AccountLabelLib::isFromClass($e['accountLabel'], self::ACCOUNT_CHARGE)))
			)), $pieceLabel.' : chaque ligne saisie avec sa part, sous son libellé');

			$this->assertEquals($expectedVat[$position], round($cOperation->find(fn(\journal\Operation $e) => \account\AccountLabelLib::isFromClass($e['accountLabel'], \account\AccountSetting::VAT_CLASS))->sum(fn(\journal\Operation $e) => (float)$e['amount']), 2), $pieceLabel.' : la TVA de la charge seule');

		}

	}

	/** Le règlement d'une facture du fournisseur par deux opérations à deux dates : rien ne reste dû, chaque écriture s'équilibre. */
	private function checkSupplierSettlementSplit(string $regime): void {

		$eThirdParty = $this->createThirdPartyByName('Fournisseur à deux dates '.uniqid());
		$this->createInvoice($eThirdParty);

		[$thrown, $cashflows] = $this->allocateGroup(self::SUPPLIER, $eThirdParty, self::AMOUNT, 0.0, [self::AMOUNT_HALF, self::AMOUNT_HALF], $this->getSplitDates());

		if($this->assertAllocated($thrown, $regime.' : le règlement groupé à deux dates') === FALSE) {
			return;
		}

		foreach($this->checkSplitPieces($cashflows, $regime.' : le règlement groupé à deux dates') as $position => $cOperation) {
			$this->assertEquals([self::AMOUNT_HALF], array_values(array_map(floatval(...), $cOperation->find(fn(\journal\Operation $e) => \account\AccountLabelLib::isFromClass($e['accountLabel'], self::SUPPLIER))->getColumn('amount'))), $regime.' : le règlement, écriture du '.$cashflows[$position]['date'].' : sa part au 401');
		}

		$this->assertEquals(0.0, \journal\ThirdPartyBalanceLib::getSupplierBalance($eThirdParty, [\account\AccountLabelLib::pad(self::SUPPLIER)], ''), $regime.' : règlement à deux dates, plus rien n\'est dû au fournisseur');

	}

	/**
	 * Les écritures d'un groupe à deux dates, une par opération : chacune n'a qu'une date et qu'un numéro, s'équilibre sur
	 * sa ligne de banque et n'est liée qu'à son opération. Les rend dans l'ordre des opérations.
	 *
	 * @return \Collection[]
	 */
	private function checkSplitPieces(array $cashflows, string $label): array {

		$hashes = array_map(fn(Cashflow $e) => $this->getCashflowHash($e['id']), $cashflows);

		$this->assertEquals(count($cashflows), count(array_unique($hashes)), $label.' : une écriture par opération');

		$pieces = [];

		foreach($cashflows as $position => $eCashflow) {

			$cOperation = \journal\OperationLib::getByHash($hashes[$position]);
			$pieceLabel = $label.', écriture du '.$eCashflow['date'];

			$dates = [];
			$numbers = [];
			$paymentDates = [];

			foreach($cOperation as $eOperation) {
				$dates[] = $eOperation['date'];
				$numbers[] = $eOperation['number'];
				$paymentDates[] = $eOperation['paymentDate'];
			}

			$this->assertEquals([$eCashflow['date']], array_values(array_unique($dates)), $pieceLabel.' : une seule date, celle de son opération, TVA comprise');
			$this->assertEquals(1, count(array_unique($numbers, SORT_REGULAR)), $pieceLabel.' : un seul numéro');
			$this->assertEquals([$eCashflow['date']], array_values(array_unique($paymentDates)), $pieceLabel.' : payée à la date de son opération');
			$this->assertEquals(0.0, round($cOperation->sum(fn(\journal\Operation $e) => $e->getSignedAmount()), 2), $pieceLabel.' : équilibrée');
			$this->assertEquals(
				[[\journal\Operation::CREDIT, self::AMOUNT_HALF]],
				array_values(array_map(fn(\journal\Operation $e) => [$e['type'], (float)$e['amount']], iterator_to_array($cOperation->find(fn(\journal\Operation $e) => \account\AccountLabelLib::isFromClass($e['accountLabel'], \account\AccountSetting::BANK_ACCOUNT_CLASS))))),
				$pieceLabel.' : une ligne de banque, au montant de son opération'
			);
			$this->assertEquals(Cashflow::ALLOCATED, CashflowLib::getById($eCashflow['id'])['status'], $pieceLabel.' : l\'opération est attribuée');
			$this->assertEquals($cOperation->count(), \journal\OperationCashflow::model()->whereCashflow($eCashflow)->count(), $pieceLabel.' : l\'opération n\'est liée qu\'à son écriture');

			$pieces[$position] = $cOperation;

		}

		return $pieces;

	}

	/** Deux dates de l'exercice, dans deux mois et deux trimestres : la TVA de chaque écriture se déclare dans le sien. */
	private function getSplitDates(): array {
		return [mb_substr($this->getFinancialYear()['startDate'], 0, 7).'-05', mb_substr($this->getFinancialYear()['endDate'], 0, 7).'-20'];
	}

	/**
	 * Le règlement au 401 d'une facture du fournisseur : il s'écrit comme depuis une opération seule. Ni l'un ni l'autre
	 * ne lettre la facture à l'écriture du règlement (`letterSettled()` ne passe que par la précomptabilité et les
	 * justificatifs) : le cas pose cette absence des deux côtés, pour qu'un lettrage apparu sur un seul chemin le fasse
	 * rougir.
	 */
	private function checkSupplierSettlement(string $regime): void {

		$eThirdPartySingle = $this->createThirdPartyByName('Fournisseur seul '.uniqid());
		$hashInvoiceSingle = $this->createInvoice($eThirdPartySingle);
		$eCashflowSingle = $this->createBankCashflow(Cashflow::DEBIT, -self::AMOUNT, 'Règlement seul');

		$thrown = $this->replayAllocation('doAllocate', $eCashflowSingle, [], self::SUPPLIER, $eThirdPartySingle, self::AMOUNT, 0.0);

		if($this->assertAllocated($thrown, $regime.' : le règlement depuis une opération seule') === FALSE) {
			return;
		}

		$eThirdParty = $this->createThirdPartyByName('Fournisseur du groupe '.uniqid());
		$hashInvoice = $this->createInvoice($eThirdParty);

		[$thrown, $cashflows] = $this->allocateGroup(self::SUPPLIER, $eThirdParty, self::AMOUNT, 0.0);

		if($this->assertAllocated($thrown, $regime.' : le règlement groupé') === FALSE) {
			return;
		}

		$hash = $this->checkPiece($cashflows, 1, $regime.' : le règlement groupé');

		$this->assertEquals([[NULL], [NULL]], $this->getLetterings([$hashInvoiceSingle, $this->getCashflowHash($eCashflowSingle['id'])]), $regime.' : depuis une opération seule, ni la facture ni le règlement ne sont lettrés');
		$this->assertEquals([[NULL], [NULL]], $this->getLetterings([$hashInvoice, $hash]), $regime.' : depuis un groupe non plus');

		$this->assertEquals(0.0, \journal\ThirdPartyBalanceLib::getSupplierBalance($eThirdParty, [\account\AccountLabelLib::pad(self::SUPPLIER)], ''), $regime.' : plus rien n\'est dû au fournisseur');

	}

	/**
	 * Une ligne de quelques centimes partagée entre quatre opérations égales : le prorata cumulé ne lui donne jamais une
	 * part négative, que `prepareOperations()` refuserait une fois les écritures précédentes rattachées. Chaque écriture
	 * s'équilibre sur son opération, et les quatre redonnent la grille. Une écriture qui ne reçoit rien de la ligne ne
	 * l'écrit pas, et les autres lignes y gardent leur rang ; une ligne saisie à zéro reste. Sans base : le partage ne lit
	 * que les opérations.
	 */
	public function testSplitNeverGivesANegativeShare(): void {

		$cCashflow = new \Collection();

		foreach(['2026-03-05', '2026-04-05', '2026-05-05', '2026-06-05'] as $position => $date) {
			$cCashflow[$position + 1] = new Cashflow([
				'id' => $position + 1,
				'date' => $date,
				'type' => Cashflow::DEBIT,
				'amount' => -10.0,
				'cReconciliation' => new \Collection(),
				'cOperationCashflow' => new \Collection(),
			]);
		}

		$parts = CashflowLib::splitGroupInput($cCashflow, [
			'description' => ['Petite ligne', 'Grande ligne', 'Ligne à zéro'],
			'type' => [\journal\Operation::DEBIT, \journal\Operation::DEBIT, \journal\Operation::DEBIT],
			'amount' => ['0.02', '39.98', '0'],
			'vatValue' => ['0', '0', '0'],
		]);

		$this->assertEquals(4, count($parts), 'une écriture par opération');

		// Une écriture qui ne reçoit rien de la petite ligne ne l'écrit pas : sa part se lit sous son libellé, nulle à défaut
		$shares = array_map(fn(array $part) => (float)array_sum(array_intersect_key($part['input']['amount'], array_flip(array_keys($part['input']['description'], 'Petite ligne', TRUE)))), $parts);

		$this->assertEquals([], array_filter($shares, fn(float $share) => $share < 0.0), 'aucune part négative de la ligne de 0,02 : '.implode(' ; ', $shares));
		$this->assertEquals(0.02, round(array_sum($shares), 2), 'les parts redonnent la ligne de 0,02');
		$this->assertEquals([10.0, 10.0, 10.0, 10.0], array_map(fn(array $part) => round(array_sum($part['input']['amount']), 2), $parts), 'chaque écriture égale son opération');
		$this->assertEquals([[2], [2], [2], [2]], array_map(fn(array $part) => array_keys(array_filter($part['input']['amount'], fn(float $amount) => $amount === 0.0)), $parts), 'aucune ligne à 0,00 € que le partage aurait vidée, la ligne saisie à zéro reste');
		$this->assertEquals([[0, 1, 2], [1, 2], [0, 1, 2], [1, 2]], array_map(fn(array $part) => array_keys($part['input']['description']), $parts), 'chaque ligne écrite garde le rang de sa saisie, qui nomme ses erreurs');
		$this->assertEquals([[0, 1, 2], [1, 2], [0, 1, 2], [1, 2]], array_map(fn(array $part) => array_keys($part['input']['amount']), $parts), 'les montants suivent les mêmes rangs');

	}

	/**
	 * Une ligne qui a déjà reçu l'écart d'une écriture ne passe pas sous zéro à la suivante : 7,66, 0,02 et 61,18 €
	 * partageaient une ligne en 2,67 puis -0,01, et `prepareOperations()` refusait une ligne saisie positive. Sans base.
	 */
	public function testSplitAfterAGapStaysPositive(): void {

		$cases = [
			'écart sur un hors taxes' => [[7.66, 0.02, 61.18], ['19.10', '14.40', '23.88'], ['3.82', '2.88', '4.78']],
			// Les hors taxes de la troisième écriture sont à zéro : l'écart ne peut se reprendre que sur une TVA
			'écart sur une TVA' => [[0.03, 53.33, 0.01, 21.61], ['15.01', '28.71', '22.52'], ['3.00', '5.74', '0.00']],
		];

		foreach($cases as $label => [$missing, $amounts, $vatValues]) {

			$cCashflow = new \Collection();

			foreach($missing as $position => $amount) {
				$cCashflow[$position + 1] = new Cashflow([
					'id' => $position + 1,
					'date' => '2026-0'.($position + 3).'-05',
					'type' => Cashflow::DEBIT,
					'amount' => -$amount,
					'cReconciliation' => new \Collection(),
					'cOperationCashflow' => new \Collection(),
				]);
			}

			$parts = CashflowLib::splitGroupInput($cCashflow, [
				'description' => ['Ligne 1', 'Ligne 2', 'Ligne 3'],
				'type' => [\journal\Operation::DEBIT, \journal\Operation::DEBIT, \journal\Operation::DEBIT],
				'amount' => $amounts,
				'vatValue' => $vatValues,
			]);

			$shares = array_merge(...array_map(fn(array $part) => [...array_values($part['input']['amount']), ...array_values($part['input']['vatValue'])], $parts));

			$this->assertTrue(min($shares) >= 0.0, $label.' : aucune part négative : '.implode(' ; ', $shares));
			$this->assertEquals($missing, array_map(fn(array $part) => round(array_sum($part['input']['amount']) + array_sum($part['input']['vatValue']), 2), $parts), $label.' : chaque écriture égale son opération');

			foreach(['amount' => $amounts, 'vatValue' => $vatValues] as $field => $values) {
				foreach($values as $index => $value) {
					$this->assertEquals((float)$value, round(array_sum(array_map(fn(array $part) => $part['input'][$field][$index] ?? 0.0, $parts)), 2), $label.' : la ligne '.($index + 1).' est rendue au centime ('.$field.')');
				}
			}

		}

	}

	/** À l'engagement, « Rattacher » reste fermé : l'écriture existait avant le geste. */
	public function testExistingOperationsStayRefused(): void {

		if($this->requireGroupDecor() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);

		$eThirdParty = $this->createThirdPartyByName('Tiers du rattachement '.uniqid());

		$eOperation = $this->createCharge();
		$eOperationOther = $this->createCharge();

		$cCashflow = new \Collection([CashflowLib::getById($this->createBankCashflow(Cashflow::DEBIT, -self::AMOUNT, 'À rattacher')['id'])]);

		foreach($cCashflow as $eCashflow) {
			CashflowLib::getImportData($eCashflow);
		}

		$this->checkWriteRefused(fn() => CashflowLib::attachOperations($cCashflow, [$eOperation['id']], $eThirdParty), 'une écriture antérieure au geste est refusée');

		$this->checkWriteRefused(
			fn() => CashflowLib::attach($cCashflow->first(), \journal\OperationLib::getOperationsForAttach([$eOperation['id'], $eOperationOther['id']]), $eThirdParty, operationIdsCreated: [$eOperation['id']]),
			'une seule écriture antérieure parmi celles du geste suffit au refus'
		);

		foreach([
			'bank/cashflow' => ['id' => (string)$cCashflow->first()['id']],
			'journal/operations' => ['cashflow' => [(string)$cCashflow->first()['id']]],
		] as $page => $input) {

			$states = \ModuleModel::getTransactionStates();

			$thrown = $this->replayPage($page, 'doAttach', 'POST', \user\UserLib::getByEmail(\structure\FixtureLib::AUTHOR), $input + [
				'structure' => (string)$this->eStructure['id'],
				'operations' => [(string)$eOperation['id']],
				'thirdParty' => (string)$eThirdParty['id'],
			]);

			$this->closeStack($states, $page.':doAttach, '.$this->describeThrown($thrown));

			$this->assertEquals(['Operation::attach.bankLineMissing'], ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : [], $page.':doAttach refuse une écriture sans ligne de banque, '.$this->describeThrown($thrown));

		}

		$this->assertEquals(0, \journal\OperationCashflow::model()->whereCashflow($cCashflow->first())->count(), 'aucune écriture n\'est liée');

	}

	/** La pièce écrite depuis les deux opérations. Rend son hash. */
	private function checkPiece(array $cashflows, int $nLine, string $label): string {

		$hash = $this->getCashflowHash($cashflows[0]['id']);
		$cOperation = \journal\OperationLib::getByHash($hash);

		$isBank = fn(\journal\Operation $e) => \account\AccountLabelLib::isFromClass($e['accountLabel'], \account\AccountSetting::BANK_ACCOUNT_CLASS);
		$cOperationBank = $cOperation->find($isBank);

		$this->assertEquals($nLine + 2, $cOperation->count(), $label.' : les lignes saisies et une ligne de banque par opération');
		$this->assertEquals(0.0, round($cOperation->sum(fn(\journal\Operation $e) => $e->getSignedAmount()), 2), $label.' : la pièce est équilibrée');

		$banks = [];

		foreach($cOperationBank as $eOperation) {
			$banks[] = [$eOperation['type'], (float)$eOperation['amount'], $eOperation['date']];
		}

		sort($banks);

		$this->assertEquals([
			[\journal\Operation::CREDIT, self::AMOUNT_FIRST, $cashflows[0]['date']],
			[\journal\Operation::CREDIT, self::AMOUNT_SECOND, $cashflows[1]['date']],
		], $banks, $label.' : chaque ligne de banque au montant et à la date de son opération');

		foreach($cOperation as $eOperation) {
			$this->assertEquals($this->getMethod()['id'], $eOperation['paymentMethod']->empty() ? NULL : $eOperation['paymentMethod']['id'], $label.', compte '.$eOperation['accountLabel'].' : le mode de paiement choisi, comme depuis une opération seule');
			$this->assertTrue($eOperation['paymentDate'] !== NULL, $label.', compte '.$eOperation['accountLabel'].' : une date de paiement');
		}

		foreach($cashflows as $eCashflow) {

			$this->assertEquals(Cashflow::ALLOCATED, CashflowLib::getById($eCashflow['id'])['status'], $label.' : l\'opération est attribuée');
			$this->assertEquals($nLine + 1, \journal\OperationCashflow::model()->whereCashflow($eCashflow)->whereHash($hash)->count(), $label.' : l\'opération est liée aux lignes saisies et à sa ligne de banque');

		}

		return $hash;

	}

	private function assertAllocated(\Throwable $thrown, string $label): bool {
		return $this->assertTrue($thrown instanceof \ReloadAction, $label.' s\'enregistre, '.$this->describeThrown($thrown));
	}

	/** @return array{0: \Throwable, 1: array<int, Cashflow>} */
	private function allocateGroup(string $account, \thirdParty\ThirdParty $eThirdParty, float $amount, float $vat, array $amounts = [self::AMOUNT_FIRST, self::AMOUNT_SECOND], array $dates = ['', '']): array {

		$cashflows = [
			$this->createBankCashflow(Cashflow::DEBIT, -$amounts[0], 'Premier du groupe', $dates[0]),
			$this->createBankCashflow(Cashflow::DEBIT, -$amounts[1], 'Second du groupe', $dates[1]),
		];

		$thrown = $this->replayAllocation('doAllocateGroup', $cashflows[0], ['group' => array_map(fn(Cashflow $e) => (string)$e['id'], $cashflows)], $account, $eThirdParty, $amount, $vat);

		return [$thrown, $cashflows];

	}

	/** Le panneau d'attribution posté d'une seule ligne, depuis une opération ou depuis un groupe. */
	private function replayAllocation(string $action, Cashflow $eCashflow, array $input, string $account, \thirdParty\ThirdParty $eThirdParty, float $amount, float $vat): \Throwable {

		$states = \ModuleModel::getTransactionStates();

		$thrown = $this->replayPage('bank/cashflow', $action, 'POST', \user\UserLib::getByEmail(\structure\FixtureLib::AUTHOR), $input + [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$eCashflow['id'],
			'financialYear' => (string)$this->getFinancialYear()['id'],
			'journalCode' => (string)$this->getJournalCode(-1.0)['id'],
			'paymentMethod' => (string)$this->getMethod()['id'],
			'paymentDate' => $eCashflow['date'],
			'date' => [$eCashflow['date']],
			'accountNumber' => [$account],
			'accountLabel' => [\account\AccountLabelLib::pad($account)],
			'description' => ['Saisie depuis la banque'],
			'document' => [''],
			'thirdParty' => [$eThirdParty->empty() ? '' : (string)$eThirdParty['id']],
			'type' => [\journal\Operation::DEBIT],
			'amount' => [(string)$amount],
			'vatRate' => [$vat > 0.0 ? '20' : '0'],
			'vatRule' => [$vat > 0.0 ? \journal\Operation::VAT_STD : \journal\Operation::VAT_HC],
			'vatValue' => [(string)$vat],
		]);

		$this->closeStack($states, 'bank/cashflow:'.$action.', '.$this->describeThrown($thrown));

		return $thrown;

	}

	private function getCashflowHash(int $cashflowId): string {
		return \journal\OperationCashflow::model()->select('hash')->whereCashflow($cashflowId)->get()['hash'];
	}

	/** Les lettres des lignes 401 de ces pièces, pièce par pièce. */
	private function getLetterings(array $hashes): array {

		// Ligne à ligne : getColumn() écarte les NULL, et une absence de lettre ne s'y lirait pas.
		return array_map(fn(string $hash) => array_values(array_map(
			fn(\journal\Operation $e) => $e['lettering'],
			iterator_to_array(\journal\OperationLib::getByHash($hash)
				->find(fn(\journal\Operation $e) => \account\AccountLabelLib::isFromClass($e['accountLabel'], self::SUPPLIER)))
		)), $hashes);

	}

	private function createThirdPartyByName(string $name): \thirdParty\ThirdParty {

		$eThirdParty = new \thirdParty\ThirdParty(['name' => $name]);

		\thirdParty\ThirdPartyLib::create($eThirdParty);

		return \thirdParty\ThirdPartyLib::getById($eThirdParty['id']);

	}

	private function createInvoice(\thirdParty\ThirdParty $eThirdParty): string {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		$this->createLine($hash, self::ACCOUNT_CHARGE, \journal\Operation::DEBIT, $eThirdParty);
		$this->createLine($hash, self::SUPPLIER, \journal\Operation::CREDIT, $eThirdParty);

		return $hash;

	}

	private function createCharge(): \journal\Operation {
		return $this->createLine(\journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE), self::ACCOUNT_CHARGE, \journal\Operation::DEBIT);
	}

	private function createLine(string $hash, string $account, string $type, \thirdParty\ThirdParty $eThirdParty = new \thirdParty\ThirdParty()): \journal\Operation {

		return \journal\OperationLib::createFromValues([
			'financialYear' => $this->getFinancialYear()['id'],
			'date' => \Clock::date(),
			'accountNumber' => $account,
			'accountLabel' => \account\AccountLabelLib::pad($account),
			'journalCode' => $this->getJournalCode(-1.0)['id'],
			'hash' => $hash,
			'thirdParty' => $eThirdParty->empty() ? NULL : $eThirdParty['id'],
			'description' => 'Écriture antérieure au geste',
			'type' => $type,
			'amount' => self::AMOUNT,
		]);

	}

	private function setRegime(string $accountingMode, string $accountingType, bool $hasVat): void {

		// Sans build() : le produit ne change pas de régime en cours d'exercice, et chaque cas en parcourt un
		\financialYear\FinancialYear::model()
			->whereId($this->getFinancialYear())
			->update(['accountingMode' => $accountingMode]);

		$this->getFinancialYear()['accountingMode'] = $accountingMode;

		$this->setAccountingType($accountingType);
		$this->setStructureHasVat($hasVat);

	}

	private function requireGroupDecor(): bool {

		return (
			$this->requireAllocationDecor(-1.0, self::ACCOUNT_CHARGE) and
			$this->requireAccount(self::SUPPLIER)
		);

	}

	/** La tenue de l'exercice du décor, écrite en base pour la durée de la transaction, comme `CashflowLinkAccrualTest`. */
	private function setAccountingType(string $accountingType): void {

		\financialYear\FinancialYear::model()
			->whereId($this->getFinancialYear())
			->update(['accountingType' => $accountingType]);

		$this->getFinancialYear()['accountingType'] = $accountingType;

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	// Sans build() : le cas bascule l'assujettissement sans la date d'effet que le formulaire exigerait
	private function setStructureHasVat(bool $hasVat): void {

		\structure\Configuration::model()->whereStructure($this->eStructure)->update(['hasVat' => $hasVat]);
		\structure\ConfigurationHistory::model()->whereStructure($this->eStructure)->whereField('hasVat')->delete();

		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/**
	 * Une page qui lève dans sa transaction la laisse ouverte, et la fin de la requête l'annule : le test redescend à
	 * l'étage où il l'a trouvée, comme `assertWriteRefused()`.
	 */
	private function closeStack(array $states, string $gesture): void {

		$this->checkTransaction($states, $gesture);

		$statesAfter = \ModuleModel::getTransactionStates();

		foreach($states as $server => ['stack' => $stack]) {

			for($level = $statesAfter[$server]['stack']; $level > $stack; $level--) {
				\journal\Operation::model()->commit();
			}

		}

	}

	/**
	 * Un geste qui annule ce qu'il a écrit arrête la méthode, qui jugerait la suite sur un geste défait. La connexion se
	 * contrôle aussi, une instruction DDL validant la transaction sans toucher à la pile.
	 */
	private function checkTransaction(array $states, string $gesture): void {

		$statesAfter = \ModuleModel::getTransactionStates();

		foreach($states as $server => ['stack' => $stack, 'base' => $base]) {

			['stack' => $level, 'base' => $baseAfter, 'connection' => $connection] = $statesAfter[$server];

			if($level > 0 and $connection === FALSE) {
				throw new \Exception('la transaction du test n\'est plus ouverte sur la connexion : '.$gesture);
			}

			// La hauteur ne suffit pas : une transaction que la page ouvre après son annulation la ramène à celle du test
			if($level < $stack or $baseAfter < $base) {
				throw new \Exception('le geste a annulé ce qu\'il a écrit : '.$gesture);
			}

		}

	}

	/** `assertWriteRefused()` ne voit pas une annulation de la pile : elle se contrôle avant toute autre écriture. */
	private function checkWriteRefused(\Closure $write, string $message): void {

		$states = \ModuleModel::getTransactionStates();

		$this->assertWriteRefused($write, $message);
		$this->checkTransaction($states, $message);

	}

}
?>
