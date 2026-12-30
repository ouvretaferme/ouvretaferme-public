<?php
namespace preaccounting;

/**
 * L'historique de la redevabilité de la TVA se lit une fois pour toute la source bancaire et une fois par groupe
 * d'écritures, quel que soit le nombre d'opérations ou de lignes, et chacune garde la redevabilité de sa date : un
 * changement au milieu du mois sépare deux opérations du même mois, et deux lignes du même groupe.
 *
 * Lancement : dev/test package=preaccounting file=BankVatHistory
 */
class BankVatHistoryTest extends BankSourceFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	/** Le hors taxes et la TVA de AMOUNT à VAT_RATE_HISTORY : 42 = 35 + 7. */
	private const AMOUNT_EXCLUDING_VAT = 35.0;
	private const VAT = 7.0;

	private const ACCOUNT_SUPPLIER = '401';

	/** Le jour du décor et les deux jours du même mois, de part et d'autre du changement. */
	private const DAY = '-11-25';
	private const DAY_BEFORE = '-11-05';
	private const DAY_CHANGE = '-11-15';
	private const DAY_AFTER = '-11-20';

	private string $year;

	public function setUp(): void {

		parent::setUp();

		$this->year = substr($this->getFinancialYear()['endDate'], 0, 4);
		$this->setClock($this->year.self::DAY.' 10:00:00');

	}

	/** La liste et la synthèse du mois lisent l'historique une fois, pour une opération comme pour quatre. */
	public function testEachRegimeTheSourceReadsTheHistoryOnce(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			foreach([FALSE, TRUE] as $hasHistory) {

				$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').($hasHistory ? ', historique' : ', historique vide');

				$this->setRegime($accountingMode, $hasVat);

				// Le réglage du jour contredit l'historique : seul celui-ci compte quand il existe
				if($hasHistory) {
					$this->setRegime($accountingMode, $hasVat === FALSE);
					$this->setHistory(['-01-01' => $hasVat]);
				} else {
					$this->setHistory([]);
				}

				$memo = $this->createHistories($hasVat);

				[$from, $to] = $this->getPeriod();

				$eCashflow = $this->createCandidate($memo);
				$this->attachProof($this->createProof(), $eCashflow);

				$readsOne = [
					$this->countReads(fn() => $this->getList($from, $to)),
					$this->countReads(fn() => BankLib::countByMonth($this->eStructure, $from, $to)),
				];

				for($i = 0; $i < 3; $i++) {
					$this->attachProof($this->createProof(), $this->createCandidate($memo));
				}

				$readsFour = [
					$this->countReads(fn() => $this->getList($from, $to)),
					$this->countReads(fn() => BankLib::countByMonth($this->eStructure, $from, $to)),
				];

				$this->assertEquals([1, 1], $readsOne, $label.' : une lecture pour une opération, liste puis synthèse');
				$this->assertEquals([1, 1], $readsFour, $label.' : une lecture pour quatre opérations, liste puis synthèse');

				$this->assertEquals($this->getExpected($hasVat), $this->getShown($eCashflow, $from, $to), $label.' : les lignes suivent la redevabilité');

			}

		});

	}

	/** Le changement au milieu du mois sépare ses opérations, à la liste comme à l'écriture. */
	public function testEachRegimeAChangeInTheMonthSeparatesItsOperations(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			$label = $accountingMode.', '.json_encode($hasVat === FALSE).' puis '.json_encode($hasVat);

			[$expected, $from, $to] = $this->createChange($accountingMode, $hasVat === FALSE, $hasVat);

			$this->assertEquals($expected, $this->getAllShown(array_keys($expected), $from, $to), $label.' : la liste montre chaque opération à la redevabilité de sa date');

			$others = $this->getCandidates($from, $to)->find(fn($e) => $e['reason'] === NULL and isset($expected[$e['id']]) === FALSE);
			$this->assertEquals(0, $others->count(), 'prémisse : le mois n\'a d\'opérations prêtes que celles du cas');

			$imported = 0;
			$reads = $this->countReads(function() use($from, $to, &$imported) {
				$imported = BankLib::import($this->eStructure, $from, $to);
			});

			$written = [];

			foreach(array_keys($expected) as $id) {
				$written[$id] = $this->getWritten($id);
			}

			$this->assertEquals(3, $imported, $label.' : les trois opérations s\'écrivent');
			$this->assertEquals($expected, $written, $label.' : et comme la liste les montre');

			// La garde de l'exercice non renseigné (HasVatLib::checkOperations()) relit l'historique à chaque opération, dans sa transaction
			$this->assertEquals(1 + 3, $reads, $label.' : une lecture pour l\'import, et celle de la garde à chaque opération');

		});

	}

	/** Une redevabilité non renseignée ne ventile pas de TVA, et celle qui la suit dans le mois s'applique à partir de son jour. */
	public function testAnUnansweredStartOfMonthHasNoVat(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		foreach([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH_RECEIPTS] as $accountingMode) {

			[$expected, $from, $to] = $this->createChange($accountingMode, NULL, TRUE);

			$this->assertEquals($expected, $this->getAllShown(array_keys($expected), $from, $to), $accountingMode.' : la liste suit la date de chaque opération');

		}

	}

	/** Le règlement d'une facture ouverte, à l'engagement, s'écrit par un autre chemin : il lit le même historique. */
	public function testSettlementsReadTheHistoryOnce(): void {

		if(
			$this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE or
			$this->requireAccount(self::ACCOUNT_SUPPLIER) === FALSE
		) {
			return;
		}

		foreach([TRUE, FALSE] as $hasVat) {

			$label = $hasVat ? 'assujettie' : 'non assujettie';

			$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, $hasVat, \financialYear\FinancialYear::ACCRUAL);
			$this->setHistory([]);

			[$from, $to] = $this->getPeriod();

			$cCashflow = new \Collection();

			for($i = 0; $i < 3; $i++) {
				$cCashflow[] = $this->createSettlementCandidate(100.0 + $i);
			}

			$imported = 0;
			$reads = $this->countReads(function() use($from, $to, &$imported) {
				$imported = BankLib::import($this->eStructure, $from, $to);
			});

			$this->assertEquals(3, $imported, $label.' : les trois règlements s\'écrivent');

			foreach($cCashflow as $i => $eCashflow) {
				$this->assertEquals(
					$this->sortLines([[\account\AccountLabelLib::pad(self::ACCOUNT_SUPPLIER), 100.0 + $i], [\account\AccountLabelLib::pad(\account\AccountSetting::BANK_ACCOUNT_CLASS), 100.0 + $i]]),
					$this->getWritten($eCashflow['id']),
					$label.' : le règlement solde le fournisseur, sans TVA'
				);
			}

			$this->assertEquals(1 + 3, $reads, $label.' : une lecture pour l\'import, et celle de la garde à chaque règlement');

		}

	}

	/** Un groupe saisi lit l'historique une fois, pour une ligne comme pour quatre, chacune à la redevabilité de sa date. */
	public function testEachRegimeAnEntryReadsTheHistoryOnce(): void {

		if($this->requireAccount(self::ACCOUNT_PURCHASE) === FALSE or $this->requireAccount(self::ACCOUNT_SALARY) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			$label = $accountingMode.', '.json_encode($hasVat === FALSE).' puis '.json_encode($hasVat);

			$this->setRegime($accountingMode, $hasVat);
			$this->setHistory(['-01-01' => $hasVat === FALSE, self::DAY_CHANGE => $hasVat]);

			$days = [self::DAY_BEFORE => $hasVat === FALSE, self::DAY_AFTER => $hasVat];

			// Une ligne de TVA seule là où la structure est redevable : postée ailleurs, elle serait refusée
			$lines = [];

			foreach([...array_keys($days), ...array_keys($days)] as $day) {
				$lines[] = [$day, $days[$day]];
			}

			$cOperation = new \Collection();

			$this->assertEquals(1, $this->countReads(function() use(&$cOperation, $lines) {
				$cOperation = $this->prepareEntry([$lines[0]]);
			}), $label.' : une lecture pour une ligne');

			$this->assertEquals(1, $this->countReads(function() use(&$cOperation, $lines) {
				$cOperation = $this->prepareEntry($lines);
			}), $label.' : une lecture pour quatre lignes et leurs lignes de TVA');

			$this->assertEquals(1, $this->countReads(fn() => \journal\OperationLib::createFromValues([
				'financialYear' => $this->getFinancialYear()['id'],
				'journalCode' => $this->getJournalCode(-1 * self::AMOUNT)['id'],
				'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
				'accountNumber' => self::ACCOUNT_PURCHASE,
				'accountLabel' => \account\AccountLabelLib::pad(self::ACCOUNT_PURCHASE),
				'date' => $this->year.self::DAY_AFTER,
				'description' => 'Achat du décor',
				'amount' => self::AMOUNT_EXCLUDING_VAT,
				'type' => \journal\Operation::DEBIT,
				'vatRate' => self::VAT_RATE_HISTORY,
				'vatRule' => \journal\Operation::VAT_STD_DEDUCTIBLE,
			])), $label.' : une lecture pour une écriture seule, à qui personne n\'a donné l\'historique');

			$written = [];

			foreach($cOperation as $eOperation) {
				$eOperation = \journal\OperationLib::getById($eOperation['id']);
				$written[] = [substr($eOperation['date'], 4), $eOperation['accountNumber'], (float)$eOperation['amount'], $eOperation['vatRate'], $eOperation['vatRule']];
			}

			$expected = [];

			foreach($lines as [$day, $isLiable]) {

				if($isLiable) {
					$expected[] = [$day, self::ACCOUNT_PURCHASE, self::AMOUNT_EXCLUDING_VAT, self::VAT_RATE_HISTORY, \journal\Operation::VAT_STD_DEDUCTIBLE];
					$expected[] = [$day, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, self::VAT, 0.0, \journal\Operation::VAT_STD_DEDUCTIBLE];
				} else {
					$expected[] = [$day, self::ACCOUNT_PURCHASE, self::AMOUNT_EXCLUDING_VAT, 0.0, \journal\Operation::VAT_0];
				}

			}

			$this->assertEquals($expected, $written, $label.' : chaque ligne porte le taux et la règle de sa date');

		});

	}

	/** Un historique changé entre deux gestes de la même requête se relit : rien ne le garde au-delà du geste. */
	public function testAChangeBetweenTwoGesturesIsRead(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);
		$memo = $this->createHistories(TRUE);
		$eCashflow = $this->createCandidate($memo);

		[$from, $to] = $this->getPeriod();

		foreach([TRUE, FALSE, TRUE] as $hasVat) {

			$this->setHistory(['-01-01' => $hasVat]);

			$this->assertEquals($this->getExpected($hasVat), $this->getShown($eCashflow, $from, $to), 'la liste suit '.json_encode($hasVat));

			$eOperation = $this->prepareEntry([[self::DAY_AFTER, $hasVat]])->first();

			$this->assertEquals($hasVat ? self::VAT_RATE_HISTORY : 0.0, \journal\OperationLib::getById($eOperation['id'])['vatRate'], 'l\'écriture suit '.json_encode($hasVat));

		}

	}

	/**
	 * Trois opérations d'un même libellé, avant le changement, son jour et après lui, avec les lignes attendues de chacune.
	 *
	 * @return array{0: array<int, array>, 1: string, 2: string}
	 */
	private function createChange(string $accountingMode, ?bool $hasVatBefore, bool $hasVatAfter): array {

		// L'historique du libellé, des attributions à 20 %, s'écrit sur une structure redevable
		$this->setRegime($accountingMode, TRUE);
		$this->setHistory([]);
		$memo = $this->createHistories(TRUE);

		$this->setHistory(['-01-01' => $hasVatBefore, self::DAY_CHANGE => $hasVatAfter]);

		$expected = [];

		foreach([self::DAY_BEFORE => $hasVatBefore, self::DAY_CHANGE => $hasVatAfter, self::DAY_AFTER => $hasVatAfter] as $day => $hasVat) {
			$expected[$this->createCandidate($memo, date: $this->year.$day)['id']] = $this->getExpected($hasVat === TRUE);
		}

		return [$expected, ...$this->getPeriod()];

	}

	private function getAllShown(array $ids, string $from, string $to): array {

		$shown = [];

		foreach($ids as $id) {
			$shown[$id] = $this->getShown(new \bank\Cashflow(['id' => $id]), $from, $to);
		}

		return $shown;

	}

	/** Une facture fournisseur ouverte et l'opération bancaire qui la règle. */
	private function createSettlementCandidate(float $amount): \bank\Cashflow {

		$eThirdParty = new \thirdParty\ThirdParty(['name' => 'Fournisseur du décor '.uniqid()]);
		\thirdParty\ThirdPartyLib::create($eThirdParty); // Sans build() : il ne vérifierait que le nom, que uniqid() rend unique

		\journal\OperationLib::createFromValues([
			'financialYear' => $this->getFinancialYear()['id'],
			'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_BUY)['id'],
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
			'accountNumber' => self::ACCOUNT_SUPPLIER,
			'accountLabel' => \account\AccountLabelLib::pad(self::ACCOUNT_SUPPLIER),
			'thirdParty' => $eThirdParty['id'],
			'date' => \Clock::date(),
			'paymentDate' => NULL,
			'description' => 'Facture du décor',
			'document' => 'FA-'.uniqid(),
			'documentDate' => \Clock::date(),
			'amount' => $amount,
			'type' => \journal\Operation::CREDIT,
			'vatRate' => 0,
		]);

		$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -1 * $amount, $this->getMemo());
		$eCashflow['suggestedMethod'] = $this->getMethod();

		// Par le modèle : le moyen se déduit à l'import du relevé, qu'aucun geste ne rejoue sur une opération posée
		\bank\Cashflow::model()->select('suggestedMethod')->update($eCashflow);

		$this->setSuggestedThirdParty($eCashflow, $eThirdParty);

		return $eCashflow;

	}

	/** Les attributions passées d'un libellé neuf, assez pour que la source propose leur compte. */
	private function createHistories(bool $hasVat): string {

		$memo = $this->getMemo();

		for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
			$this->createHistory($memo, self::ACCOUNT_PURCHASE, $hasVat ? self::VAT_RATE_HISTORY : 0.0);
		}

		return $memo;

	}

	/** @param array<string, ?bool> $values La redevabilité par jour de l'année du décor, à partir de ce jour */
	private function setHistory(array $values): void {

		\structure\ConfigurationHistory::model()
			->whereStructure($this->eStructure)
			->whereField('hasVat')
			->delete();

		foreach($values as $day => $hasVat) {

			// Sans build() : il vérifierait la date d'effet postée, que le cas pose lui-même
			$eConfigurationHistory = new \structure\ConfigurationHistory([
				'structure' => $this->eStructure,
				'field' => 'hasVat',
				'value' => ['hasVat' => $hasVat],
				'effectiveAt' => $this->year.$day,
			]);

			\structure\ConfigurationHistory::model()->insert($eConfigurationHistory);

		}

	}

	/** Les lectures de l'historique de la redevabilité, sans celles de l'exigibilité de la TVA, gardées dans la même table. */
	private function countReads(\Closure $run): int {

		$table = \structure\ConfigurationHistory::model()->getTable();

		return count(array_filter(\Database::capture($run), fn(string $query) => str_starts_with($query, 'SELECT') and str_contains($query, $table) and str_contains($query, '\'hasVat\'')));

	}

	/** La liste comme l'écran de la source la prépare. */
	private function getList(string $from, string $to): \Collection {

		$cCashflow = BankLib::getListed($this->getCandidates($from, $to));
		BankLib::prepareList($this->eStructure, $cCashflow, TRUE);

		return $cCashflow;

	}

	/** Le compte et le montant de chaque ligne que la liste montre, sans la banque. */
	private function getShown(\bank\Cashflow $eCashflow, string $from, string $to): array {

		$cCashflow = $this->getList($from, $to);

		if($this->assertTrue($cCashflow->offsetExists($eCashflow['id']), 'l\'opération est dans la liste') === FALSE) {
			return [];
		}

		return $this->sortLines(array_map(fn(array $entry) => [$entry[FecLib::FEC_COLUMN_ACCOUNT_LABEL], $entry[FecLib::FEC_COLUMN_DEVISE_AMOUNT]], $cCashflow[$eCashflow['id']]['operations']));

	}

	private function getWritten(int $id): array {

		$lines = [];

		foreach(\journal\OperationCashflowLib::getOperationsByCashflows([$id]) as $eOperation) {
			$lines[] = [$eOperation['accountLabel'], (float)$eOperation['amount']];
		}

		return $this->sortLines($lines);

	}

	private function getExpected(bool $hasVat): array {

		$lines = $hasVat ? [
			[\account\AccountLabelLib::pad(self::ACCOUNT_PURCHASE), self::AMOUNT_EXCLUDING_VAT],
			[\account\AccountLabelLib::pad(\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT), self::VAT],
		] : [
			[\account\AccountLabelLib::pad(self::ACCOUNT_PURCHASE), self::AMOUNT],
		];

		return $this->sortLines([...$lines, [\account\AccountLabelLib::pad(\account\AccountSetting::BANK_ACCOUNT_CLASS), self::AMOUNT]]);

	}

	private function sortLines(array $lines): array {

		sort($lines);

		return $lines;

	}

	/** Une saisie sans opération bancaire, une ligne d'achat à 20 % par jour donné. */
	private function prepareEntry(array $lines): \Collection {

		$fw = new \FailWatch();

		$cOperation = \journal\OperationLib::prepareOperations($this->eStructure, [
			'financialYear' => $this->getFinancialYear()['id'],
			'journalCode' => $this->getJournalCode(-1 * self::AMOUNT)['id'],
			'paymentMethod' => array_fill(0, count($lines), $this->getMethod()['id']),
			'paymentDate' => array_map(fn(array $line) => $this->year.$line[0], $lines),
			'date' => array_map(fn(array $line) => $this->year.$line[0], $lines),
			'accountNumber' => array_fill(0, count($lines), self::ACCOUNT_PURCHASE),
			'accountLabel' => array_fill(0, count($lines), \account\AccountLabelLib::pad(self::ACCOUNT_PURCHASE)),
			'description' => array_fill(0, count($lines), 'Achat du décor'),
			'document' => array_fill(0, count($lines), ''),
			'thirdParty' => array_fill(0, count($lines), ''),
			'type' => array_fill(0, count($lines), \journal\Operation::DEBIT),
			'amount' => array_fill(0, count($lines), self::AMOUNT_EXCLUDING_VAT),
			'vatRate' => array_fill(0, count($lines), self::VAT_RATE_HISTORY),
			'vatValue' => array_map(fn(array $line) => $line[1] ? self::VAT : 0.0, $lines),
			'vatRule' => array_fill(0, count($lines), \journal\Operation::VAT_STD_DEDUCTIBLE),
		]);

		$this->assertTrue($fw->ok() and $cOperation->notEmpty(), 'la saisie s\'écrit : '.$fw);

		return $cOperation;

	}

}
?>
