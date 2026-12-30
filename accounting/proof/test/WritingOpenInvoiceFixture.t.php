<?php
namespace proof;

/**
 * Le décor commun des cas de la facture qui attend son règlement (`WritingOpenInvoice.t.php`,
 * `WritingOpenInvoiceRefused.t.php`) : opérations bancaires au tiers reconnu, factures au compte du fournisseur,
 * justificatifs rattachés, grilles rendues et postées par la page. Abstraite, l'exécuteur la saute.
 */
abstract class WritingOpenInvoiceFixtureTest extends ProofFixtureTest {

	const DATE = '2026-10-15 10:00:00';

	const SUPPLIER = \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS;
	const ASSET_SUPPLIER = \account\AccountSetting::THIRD_ACCOUNT_ASSET_SUPPLIER_DEBT_CLASS;
	const ASSET = '2154';
	const VAT_DEDUCTIBLE = '44566';
	const SUPPLIER_DEPOSIT = '4091';

	public function setUp(): void {
		parent::setUp();
		$this->setClock(self::DATE);
	}

	/**
	 * Ce que la règle dit d'une grille, posée comme `prepareOperations()` la rend : les refus par leur nom, et les clés
	 * des doutes montrés, `$chosenShown` étant ceux dont la case reste cochée.
	 *
	 * @param list<array{0: string, 1: string, 2: \thirdParty\ThirdParty, 3?: string}> $lines classe, sens, tiers, pièce
	 */
	protected function judge(\bank\Cashflow $eCashflow, array $lines, array $chosen = [], array $chosenShown = []): array {

		$operations = [];

		foreach($lines as $line) {
			$operations[] = new \journal\Operation([
				'accountLabel' => \account\AccountLabelLib::pad($line[0]),
				'type' => $line[1],
				'thirdParty' => $line[2],
				'document' => $line[3] ?? NULL,
				'amount' => abs($eCashflow['amount']),
			]);
		}

		$fw = new \FailWatch();

		$alerts = \bank\WritingAlertLib::check($this->getFinancialYear(), new \Collection([$eCashflow['id'] => \bank\CashflowLib::getById($eCashflow['id'])]), new \Collection($operations), abs($eCashflow['amount']), $chosen);

		$keysChosen = array_column(array_filter($alerts, fn(array $alert) => $alert['isChosen']), 'key');
		$this->assertEquals($chosenShown, $keysChosen, 'les cases que l\'écran montre cochées');

		return [$this->getFailNames($fw), array_column($alerts, 'key')];

	}

	/** Le premier exercice avant celui du décor, ouvert et à l'engagement pour la durée de la transaction. */
	protected function openPrevious(): \financialYear\FinancialYear {

		$eFinancialYear = $this->getFinancialYear();
		$eFinancialYearPrevious = \financialYear\FinancialYearLib::getPreviousFinancialYear($eFinancialYear);

		// Sans FinancialYearLib : rouvrir un exercice ou le créer contrôle ce qui n'est pas l'objet du cas
		if($eFinancialYearPrevious->empty()) {

			$eFinancialYearPrevious = new \financialYear\FinancialYear([
				'startDate' => date('Y-m-d', strtotime($eFinancialYear['startDate'].' - 1 year')),
				'endDate' => date('Y-m-d', strtotime($eFinancialYear['startDate'].' - 1 day')),
				'taxSystem' => $eFinancialYear['taxSystem'],
				'accountingMode' => \financialYear\FinancialYear::ACCOUNTING,
				'accountingType' => \financialYear\FinancialYear::ACCRUAL,
				'legalCategory' => $eFinancialYear['legalCategory'],
				'status' => \financialYear\FinancialYear::OPEN,
			]);

			\financialYear\FinancialYear::model()->insert($eFinancialYearPrevious);

		} else {

			\financialYear\FinancialYear::model()->update($eFinancialYearPrevious, [
				'status' => \financialYear\FinancialYear::OPEN,
				'accountingMode' => \financialYear\FinancialYear::ACCOUNTING,
				'accountingType' => \financialYear\FinancialYear::ACCRUAL,
			]);

		}

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		return \financialYear\FinancialYearLib::getById($eFinancialYearPrevious['id']);

	}

	/** L'exercice qui suit celui du décor, ouvert et à l'engagement pour la durée de la transaction. */
	protected function openNext(): \financialYear\FinancialYear {

		$eFinancialYear = $this->getFinancialYear();
		$eFinancialYearNext = \financialYear\FinancialYearLib::getByDate(date('Y-m-d', strtotime($eFinancialYear['endDate'].' + 1 day')));

		// Sans FinancialYearLib : créer ou rouvrir un exercice contrôle ce qui n'est pas l'objet du cas
		if($eFinancialYearNext->empty()) {

			$eFinancialYearNext = new \financialYear\FinancialYear([
				'startDate' => date('Y-m-d', strtotime($eFinancialYear['endDate'].' + 1 day')),
				'endDate' => date('Y-m-d', strtotime($eFinancialYear['endDate'].' + 1 year')),
				'taxSystem' => $eFinancialYear['taxSystem'],
				'accountingMode' => \financialYear\FinancialYear::ACCOUNTING,
				'accountingType' => \financialYear\FinancialYear::ACCRUAL,
				'legalCategory' => $eFinancialYear['legalCategory'],
				'status' => \financialYear\FinancialYear::OPEN,
			]);

			\financialYear\FinancialYear::model()->insert($eFinancialYearNext);

		} else {

			\financialYear\FinancialYear::model()->update($eFinancialYearNext, [
				'status' => \financialYear\FinancialYear::OPEN,
				'accountingMode' => \financialYear\FinancialYear::ACCOUNTING,
				'accountingType' => \financialYear\FinancialYear::ACCRUAL,
			]);

		}

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		return \financialYear\FinancialYearLib::getById($eFinancialYearNext['id']);

	}

	protected function getSupplierLine(string $hash): \journal\Operation {

		return \journal\Operation::model()
			->select('id')
			->whereHash($hash)
			->where(\journal\ThirdPartyBalanceLib::getClassesCondition(\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES))
			->get();

	}

	/** @return array{\bank\Cashflow, \thirdParty\ThirdParty, float} */
	protected function createWaiting(): array {

		$amount = round(1000 + mt_rand(1, 99999) / 100, 2);
		$eThirdParty = $this->createThirdPartyByName('Fournisseur en attente '.uniqid());

		return [$this->createSuggested(\bank\Cashflow::DEBIT, $amount, $eThirdParty), $eThirdParty, $amount];

	}

	protected function createSuggested(string $type, float $amount, \thirdParty\ThirdParty $eThirdParty): \bank\Cashflow {

		$eCashflow = $this->createBankCashflow($type, ($type === \bank\Cashflow::DEBIT) ? -$amount : $amount, 'PRLV '.$eThirdParty['name']);

		// Par le modèle : le tiers et le moyen suggérés viennent de l'import du relevé, que le décor ne joue pas
		\bank\Cashflow::model()->update($eCashflow, ['suggestedThirdParty' => $eThirdParty, 'suggestedMethod' => $this->getMethod()]);

		return \bank\CashflowLib::getById($eCashflow['id']);

	}

	/** Les lignes que selectPattern rend au panneau, en rejouant une opération similaire attribuée en charge. */
	protected function choose(\bank\Cashflow $eCashflow): \Collection {

		$eCashflowBefore = $this->createBankCashflow(\bank\Cashflow::DEBIT, -110.0, 'PRLV AVANT '.uniqid(), '2026-08-06');
		$this->linkCashflow($eCashflowBefore, $this->createGroup(110.0, 'Charge', '2026-08-06', [
			[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT],
			[\account\AccountSetting::BANK_ACCOUNT_CLASS, \journal\Operation::CREDIT],
		], new \thirdParty\ThirdParty()));

		// Sans CashflowLib : l'attribution écrirait ses propres écritures, et seul compte ici le statut que lit « Repartir de »
		\bank\Cashflow::model()->update($eCashflowBefore, ['status' => \bank\Cashflow::ALLOCATED]);

		$action = $this->runPage('selectPattern', 'POST', ['id' => (string)$eCashflow['id'], 'patternNext' => '0', 'thirdParty' => '', 'similar' => (string)$eCashflowBefore['id']], 'bank/cashflow');

		if(($action instanceof \ViewAction) === FALSE) {
			$this->assertEquals([], $this->getFails($action) ?: [get_class($action)], 'selectPattern rend la grille');
			return new \Collection();
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->cPatternOperation;

	}

	/** Les lignes que selectPattern rend au panneau pour une trame d'achat à 20 %, TVA déductible comprise. */
	protected function chooseTrame(\bank\Cashflow $eCashflow): \Collection {

		$input = [
			'name' => 'Trame du décor '.uniqid(),
			'privateShare' => NULL,
			'privateAccountNumber' => NULL,
			'privateAccountLabel' => NULL,
			'accountNumber' => [self::ACCOUNT_PURCHASE],
			'accountLabel' => [\account\AccountLabelLib::pad(self::ACCOUNT_PURCHASE)],
			'description' => [NULL],
			'type' => [\journal\Operation::DEBIT],
			'amountMode' => [\journal\PatternLine::FULL],
			'amountValue' => [NULL],
			'amountFixed' => [NULL],
			'vatRate' => ['20'],
			'vatCoefficient' => ['100'],
			'vatRule' => [\journal\PatternLine::VAT_STD],
			'lineId' => [''],
		];

		$fw = new \FailWatch();

		$ePattern = new \journal\Pattern();
		$ePattern->build(\journal\PatternLib::getPropertiesCreate('fromOperations'), $input);

		$this->assertEquals([], array_column($fw->get(), 1), 'la trame du décor est acceptée');

		\journal\PatternLib::create($ePattern);

		$action = $this->runPage('selectPattern', 'POST', ['id' => (string)$eCashflow['id'], 'patternNext' => '0', 'thirdParty' => '', 'pattern' => (string)$ePattern['id']], 'bank/cashflow');

		if(($action instanceof \ViewAction) === FALSE) {
			$this->assertEquals([], $this->getFails($action) ?: [get_class($action)], 'selectPattern rend la grille de la trame');
			return new \Collection();
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->cPatternOperation;

	}

	/** La facture écrite au compte du fournisseur depuis la fiche de son justificatif, par la page. */
	protected function createJournal(Proof $eProof, \thirdParty\ThirdParty $eThirdParty): array {

		$eProofRead = WritingLib::getProof($eProof['id']);
		$amount = (string)abs($eProofRead['amount']);

		$input = [
			'proof' => (string)$eProof['id'],
			'paidBy' => self::SUPPLIER,
			'financialYear' => (string)$this->getFinancialYear()['id'],
			'journalCode' => (string)$this->getJournalCode(-1.0)['id'],
			'date' => [$eProofRead['date'], $eProofRead['date']],
			'accountNumber' => [self::ACCOUNT_PURCHASE, self::SUPPLIER],
			'accountLabel' => [\account\AccountLabelLib::pad(self::ACCOUNT_PURCHASE), $eThirdParty->getSupplierAccountLabel()],
			'description' => ['Facture', 'Facture'],
			'document' => ['', ''],
			'thirdParty' => ['', (string)$eThirdParty['id']],
			'type' => [\journal\Operation::DEBIT, \journal\Operation::CREDIT],
			'amount' => [$amount, $amount],
			'vatRate' => ['0', '0'],
			'vatValue' => ['0', '0'],
		];

		return $this->getFails($this->runPage('doCreate', 'POST', $input));

	}

	/** La grille rendue, postée à doAllocate avec les cases cochées et la pièce saisie : les refus, vide quand elle passe. */
	protected function post(\bank\Cashflow $eCashflow, \Collection $cOperation, array $chosen = [], string $document = ''): array {

		$action = $this->runPage('doAllocate', 'POST', $this->getInput($eCashflow, $cOperation, $chosen, $document), 'bank/cashflow');

		if($action instanceof \ViewAction) {
			return ['ViewAction'];
		}

		return $this->getFails($action);

	}

	/** Le corps que le panneau poste : la grille rendue, les champs communs, les cases cochées et la pièce saisie. */
	protected function getInput(\bank\Cashflow $eCashflow, \Collection $cOperation, array $chosen = [], string $document = ''): array {

		$input = [
			'id' => (string)$eCashflow['id'],
			'financialYear' => (string)$this->getFinancialYear()['id'],
			'journalCode' => (string)$this->getJournalCode(-1.0)['id'],
			'paymentMethod' => (string)$this->getMethod()['id'],
			'paymentDate' => $eCashflow['date'],
			'writingAlert' => $chosen,
		];

		foreach(array_values($cOperation->getArrayCopy()) as $index => $eOperation) {
			$input['accountNumber'][$index] = (string)$eOperation['accountNumber'];
			$input['accountLabel'][$index] = (string)$eOperation['accountLabel'];
			$input['thirdParty'][$index] = $eOperation['thirdParty']->empty() ? '' : (string)$eOperation['thirdParty']['id'];
			$input['date'][$index] = $eCashflow['date'];
			$input['description'][$index] = (string)($eOperation['description'] ?? 'Charge');
			$input['document'][$index] = $document;
			$input['type'][$index] = $eOperation['type'];
			$input['amount'][$index] = (string)$eOperation['amount'];
			$input['vatRate'][$index] = (string)($eOperation['vatRate'] ?? 0);
			$input['vatValue'][$index] = (string)($eOperation['vatAmount'] ?? 0);
			$input['vatRule'][$index] = $eOperation['vatRule'] ?? NULL;
		}

		return $input;

	}

	/**
	 * Les débits, de classe 6 et de TVA d'office, des écritures de l'opération, lues par leur `hash` : la ligne de charge peut
	 * ne porter aucun tiers.
	 */
	protected function getDebit(\bank\Cashflow $eCashflow, array $classes = ['6', '445']): float {

		$hashes = \journal\OperationCashflow::model()
			->select(['operation' => ['hash']])
			->whereCashflow($eCashflow)
			->getCollection()
			->getColumnCollection('operation')
			->getColumn('hash');

		if($hashes === []) {
			return 0.0;
		}

		$debit = 0.0;

		foreach(\journal\Operation::model()->select(['accountLabel', 'type', 'amount'])->whereHash('IN', array_unique($hashes))->getCollection() as $eOperation) {

			if(
				$eOperation['type'] === \journal\Operation::DEBIT and
				\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], $classes)
			) {
				$debit += $eOperation['amount'];
			}

		}

		return round($debit, 2);

	}

	/** Le solde débiteur du 4091 du fournisseur, tous exercices. */
	protected function getDeposit(\thirdParty\ThirdParty $eThirdParty): float {

		$balance = 0.0;

		foreach(\journal\Operation::model()->select(['type', 'amount'])->whereThirdParty($eThirdParty)->whereAccountLabel('LIKE', self::SUPPLIER_DEPOSIT.'%')->getCollection() as $eOperation) {
			$balance += ($eOperation['type'] === \journal\Operation::DEBIT) ? $eOperation['amount'] : -$eOperation['amount'];
		}

		return round($balance, 2);

	}

	/** Les charges du fournisseur, chacune avec sa date et son sens. */
	protected function getCharges(\thirdParty\ThirdParty $eThirdParty): array {

		$cOperation = \journal\Operation::model()
			->select(['date', 'type', 'amount'])
			->whereThirdParty($eThirdParty)
			->whereAccountLabel('LIKE', \account\AccountSetting::CHARGE_ACCOUNT_CLASS.'%')
			->sort(['id' => SORT_ASC])
			->getCollection();

		$charges = [];

		foreach($cOperation as $eOperation) {
			$charges[] = [$eOperation['date'], $eOperation['type'], $eOperation['amount']];
		}

		return $charges;

	}

	/** Une facture non parvenue au 408, au dernier jour de l'exercice et au journal que l'ouverture extourne. */
	protected function createAccrued(\financialYear\FinancialYear $eFinancialYear, float $amount, \thirdParty\ThirdParty $eThirdParty): void {

		$hash = $this->createOperationGroup($amount, 'Facture non parvenue', $eFinancialYear['endDate'], [
			[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT],
			[\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_TO_PAY_CLASS, \journal\Operation::CREDIT],
		], $eThirdParty, \journal\JournalSetting::HASH_LETTER_ACCRUAL);

		// Par le modèle, comme le groupe : l'exercice et le journal que la clôture poserait
		\journal\Operation::model()
			->whereHash($hash)
			->update(['financialYear' => $eFinancialYear, 'journalCode' => \journal\JournalCodeLib::askReversable()]);

	}

	/** L'extourne que l'ouverture de l'exercice du décor calcule pour ce fournisseur, écrite comme elle l'écrit. */
	protected function reverseAccrued(\financialYear\FinancialYear $eFinancialYearPrevious, \thirdParty\ThirdParty $eThirdParty): void {

		[, $ccOperation] = \financialYear\OpeningLib::getReversableData($eFinancialYearPrevious, $this->getFinancialYear(), \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED));

		foreach($ccOperation as $cOperation) {
			foreach($cOperation as $eOperation) {
				if($eOperation['thirdParty']->is($eThirdParty)) {
					\journal\Operation::model()->insert($eOperation);
				}
			}
		}

	}

	/** Une date d'avant le premier exercice de la structure, quel qu'il soit. */
	protected function getDateBeforeFirst(): string {
		return date('Y-m-d', strtotime(\financialYear\FinancialYearLib::getFirstFinancialYear()['startDate'].' - 10 days'));
	}

	/** Une ligne d'attribution, comme la grille la poserait. */
	protected function getLine(string $accountLabel, string $type, float $amount, \thirdParty\ThirdParty $eThirdParty): \Collection {

		return new \Collection([new \journal\Operation([
			'accountNumber' => \account\AccountLabelLib::isFromClasses($accountLabel, [self::SUPPLIER]) ? self::SUPPLIER : rtrim($accountLabel, '0'),
			'accountLabel' => \account\AccountLabelLib::pad($accountLabel),
			'thirdParty' => $eThirdParty,
			'description' => 'Attribution',
			'type' => $type,
			'amount' => $amount,
		])]);

	}

	/**
	 * Une pièce saisie au journal de l'exercice : chaque ligne donne son compte, son sens, son montant et sa TVA à 20 %.
	 *
	 * @param list<array{string, string, float, float}> $lines
	 */
	protected function createEntry(\financialYear\FinancialYear $eFinancialYear, string $date, string $document, \thirdParty\ThirdParty $eThirdParty, array $lines): array {

		$input = [
			'financialYear' => (string)$eFinancialYear['id'],
			'journalCode' => (string)$this->getJournalCode(-1.0)['id'],
		];

		foreach($lines as $index => [$accountLabel, $type, $amount, $vatValue]) {
			$eOperation = $this->getLine($accountLabel, $type, $amount, $eThirdParty)->first();
			$input['date'][$index] = $date;
			$input['accountNumber'][$index] = $eOperation['accountNumber'];
			$input['accountLabel'][$index] = $eOperation['accountLabel'];
			$input['description'][$index] = 'Pièce';
			$input['document'][$index] = $document;
			$input['thirdParty'][$index] = (string)$eThirdParty['id'];
			$input['type'][$index] = $type;
			$input['amount'][$index] = (string)$amount;
			$input['vatRate'][$index] = ($vatValue === 0.0) ? '0' : '20';
			$input['vatValue'][$index] = (string)$vatValue;
		}

		return $this->getFails($this->runPage('doCreate', 'POST', $input));

	}

	/** Le panneau d'attribution, à l'ouverture : la facture qu'il montre fait douter par sa date. */
	protected function isYearDoubted(\bank\Cashflow $eCashflow): bool {

		$action = $this->runPage('allocate', 'GET', ['id' => (string)$eCashflow['id'], 'financialYear' => (string)$this->getFinancialYear()['id']], 'bank/cashflow');
		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		return $data->proofWriting['isYearDoubted'];

	}

	/** Les dates des justificatifs rattachés à l'opération, telles que ses écritures les montrent. */
	protected function getProofDates(\bank\Cashflow $eCashflow): array {

		$cProof = WritingLib::getProofsByCashflows([$eCashflow['id']])[$eCashflow['id']] ?? new \Collection();

		return $cProof->getColumn('date');

	}

	protected function getDebt(\thirdParty\ThirdParty $eThirdParty): float {
		return round(\journal\ThirdPartyBalanceLib::getSupplierBalance(\thirdParty\ThirdPartyLib::getById($eThirdParty['id'], ['id', 'supplierAccountNumber']), [], ''), 2);
	}

	// Repris de FactureEnAttente, le test du constat, et de WritingAttached.t.php, où ils sont privés

	protected function requireDecor(): bool {

		return (
			$this->requireAllocationDecor(-1.0, self::ACCOUNT_PURCHASE) and
			$this->requireAccount(self::SUPPLIER) and
			$this->assertDecorPresent($this->getMethod()->notEmpty(), 'un moyen de paiement pour l\'attribution')
		);

	}

	protected function setRegime(string $accountingMode, string $accountingType, bool $hasVat): void {

		$eFinancialYear = $this->getFinancialYear();

		// Sans FinancialYearLib : le produit ne change pas la tenue d'un exercice qui porte des écritures
		\financialYear\FinancialYear::model()->update($eFinancialYear, [
			'accountingMode' => $accountingMode,
			'accountingType' => $accountingType,
		]);

		$eFinancialYear['accountingMode'] = $accountingMode;
		$eFinancialYear['accountingType'] = $accountingType;

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->setStructureHasVat($hasVat);

	}

	/** @return array{Proof, \bank\Cashflow, \thirdParty\ThirdParty} */
	protected function createAttached(bool $hasVat, ?string $date = NULL, string $nature = Proof::INVOICE): array {

		// Multiple de 0,06 € : à 20 %, hors taxe et TVA tombent au centime juste, et aucun arrondi ne sépare la pièce de la grille
		$amount = round(mt_rand(5000, 21000) * 0.06, 2);
		$eThirdParty = $this->createThirdPartyByName('Fournisseur rapproché '.uniqid());

		// Un avoir se lit en négatif, et son remboursement entre en banque
		[$sign, $type] = match($nature) {
			Proof::INVOICE => [1, \bank\Cashflow::DEBIT],
			Proof::CREDIT_NOTE => [-1, \bank\Cashflow::CREDIT],
		};

		$eProof = $this->depositOk();
		$eProof['reading'] = Proof::READ;
		$eProof['nature'] = $nature;
		$eProof['direction'] = Proof::IN;
		$eProof['number'] = 'FR-'.mt_rand(1000, 9999);
		$eProof['date'] = $date ?? \Clock::date();
		$eProof['amount'] = $sign * $amount;
		$eProof['vatByRate'] = $hasVat ? [['rate' => 20, 'base' => $sign * round($amount / 1.2, 2), 'amount' => $sign * round($amount - round($amount / 1.2, 2), 2)]] : [];
		$eProof['currency'] = 'EUR';
		$eProof['thirdParty'] = $eThirdParty;

		// Sans build() : ce que la lecture écrit (ReadLib::write()), qui n'est pas l'objet de ces cas
		ProofLib::update($eProof, ['reading', 'nature', 'direction', 'number', 'date', 'amount', 'vatByRate', 'currency', 'thirdParty']);

		$eCashflow = $this->createSuggested($type, $amount, $eThirdParty);

		$this->assertTrue($this->attachCashflow($eProof, $eCashflow)->ok(), 'contrôle du décor : le justificatif se rapproche de l\'opération');

		return [$eProof, \bank\CashflowLib::getById($eCashflow['id']), $eThirdParty];

	}

	protected function createInvoice(\thirdParty\ThirdParty $eThirdParty, float $amount, string $date = '2026-10-01', ?string $document = NULL): string {

		$hash = $this->createGroup($amount, 'Facture', $date, [
			[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT],
			[self::SUPPLIER, \journal\Operation::CREDIT],
		], $eThirdParty);

		// Par le modèle, comme le groupe : la pièce que la saisie poserait
		if($document !== NULL) {
			\journal\Operation::model()->whereHash($hash)->update(['document' => $document]);
		}

		return $hash;

	}

	protected function createGroup(float $amount, string $description, string $date, array $lines, \thirdParty\ThirdParty $eThirdParty): string {

		$hash = $this->createOperationGroup($amount, $description, $date, $lines, $eThirdParty);

		foreach($lines as [$class]) {
			\journal\Operation::model()
				->whereHash($hash)
				->whereAccountLabel(\account\AccountLabelLib::pad($class))
				->update(['accountNumber' => $class]);
		}

		return $hash;

	}

	protected function getFails(\Action $action): array {

		if(($action instanceof \FailAction) === FALSE) {
			return [];
		}

		return $this->getFailNames(new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action));

	}

	protected function getFailNames(\FailWatch $fw): array {

		return array_values(array_unique(array_map(fn(array $fail) => preg_replace('/^.*\\\\/', '', $fail[1]), $fw->get())));

	}

}
?>
