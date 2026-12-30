<?php
namespace journal;

/**
 * Le décor des tests du regroupement (`OperationMerge.t.php`, `OperationMergeDate.t.php`, `OperationMergeRefused.t.php`) :
 * F5, un exercice posé à une année lointaine sous le régime du cas, des groupes déséquilibrés, et l'envoi par la page. Chaque écriture du décor et
 * chaque envoi vérifient d'abord que la transaction du test est ouverte. Abstraite, l'exécuteur la saute.
 */
abstract class OperationMergeFixtureTest extends \proof\ProofFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	protected const YEAR = 1970;

	protected const DATE = self::YEAR.'-03-10';

	/** Le client des pièces de vente du décor, qui n'est lu que par son identifiant. */
	private const CUSTOMER = 990001;

	protected \financialYear\FinancialYear $eFinancialYear;

	public function setUp(): void {

		parent::setUp();

		\user\ConnectionLib::setOnline(\user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.f5.admin@example.org')
			->get());

	}

	/** Hors de la transaction du test, ce qui suit resterait en base : le cas s'arrête là. */
	protected function checkTransaction(): void {

		$isOpen = (Operation::model()->inTransaction() and Operation::model()->pdo()->inTransaction());

		if($this->assertTrue($isOpen, 'la transaction du test est ouverte') === FALSE) {
			throw new \Exception('Transaction du test fermée');
		}

	}

	/** Ouvre la question, puis envoie ce qu'elle envoie. */
	protected function post(array $hashes, ?string $journal): \Action {
		return $this->send($hashes, $journal, $this->readFingerprint($hashes));
	}

	/** Les groupes, l'empreinte de la question et le journal choisi, quand elle en demande un. */
	protected function send(array $hashes, ?string $journal, mixed $fingerprint): \Action {

		$this->checkTransaction();

		$input = ['hashes' => $hashes];

		if($journal !== NULL) {
			$input['journalCode'] = (string)JournalCodeLib::askByCode($journal)['id'];
		}

		if($fingerprint !== NULL) {
			$input['fingerprint'] = $fingerprint;
		}

		return $this->runPage('doMerge', 'POST', $input, 'journal/operations');

	}

	/** L'empreinte de la question, NULL quand elle ne s'ouvre pas. */
	protected function readFingerprint(array $hashes): ?string {

		$action = $this->runPage('merge', 'GET', ['hashes' => $hashes], 'journal/operations');

		if($action instanceof \FailAction) {
			return NULL;
		}

		return preg_match('/<input[^>]*name="fingerprint"[^>]*value="([^"]+)"/', $this->renderQuestion($action), $matches) ? $matches[1] : NULL;

	}

	protected function openQuestion(array $hashes): string {

		$action = $this->runPage('merge', 'GET', ['hashes' => $hashes], 'journal/operations');

		if($this->assertTrue($action instanceof \ViewAction, 'la question s\'ouvre ('.$this->describe($action).')') === FALSE) {
			throw new \Exception('Question refusée, '.$this->describe($action));
		}

		return $this->renderQuestion($action);

	}

	private function renderQuestion(\Action $action): string {

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		return new OperationWriteUi()->getMerge($data->eStructure, $data->cOperation, $data->cJournalCode, $data->dateChange, $data->fingerprint)->body;

	}

	protected function describe(\Action $action): string {
		return ($action instanceof \FailAction) ? implode(', ', array_column($action->getFailWatch()->get(), 1)) : get_class($action);
	}

	/** Un groupe, une ligne par `[compte, montant, colonnes]`, le débit positif et le crédit négatif. */
	protected function createGroup(array $lines, string $letter = JournalSetting::HASH_LETTER_WRITE, string $journal = JournalSetting::JOURNAL_CODE_OD, string $date = self::DATE): string {

		$this->checkTransaction();

		$hash = OperationLib::generateHash($letter);

		foreach($lines as $line) {

			[$class, $amount] = $line;

			OperationLib::createFromValues(($line[2] ?? []) + [
				'financialYear' => $this->eFinancialYear['id'],
				'journalCode' => JournalCodeLib::askByCode($journal)['id'],
				'hash' => $hash,
				'accountNumber' => $class,
				'accountLabel' => \account\AccountLabelLib::pad($class),
				'date' => $date,
				'description' => 'Écriture du décor',
				'type' => ($amount > 0) ? Operation::DEBIT : Operation::CREDIT,
				'amount' => abs($amount),
				'vatRate' => 0,
			]);

		}

		return $hash;

	}

	/** Sans le Lib : le cas pose l'état que la validation, l'import ou une déclaration laisse sur une écriture. */
	protected function setRows(string $hash, array $values): void {
		$this->checkTransaction();
		Operation::model()->whereHash($hash)->update($values);
	}

	protected function createLinkedCashflow(float $amount): \bank\Cashflow {

		$this->checkTransaction();

		$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, $amount, 'Débit du décor', self::DATE);

		// Sans le rattachement, qui écrirait sa contrepartie : le groupe du cas porte déjà sa ligne de banque
		\bank\Cashflow::model()->whereId($eCashflow)->update(['status' => \bank\Cashflow::ALLOCATED]);

		return $eCashflow;

	}

	/** Les pièces de la vente qui désignent un groupe d'écritures. Sans leurs Lib : le cas ne lit que ce lien. */
	protected function getSellingPieces(\structure\Structure $eStructure): array {

		$eCustomer = new \selling\Customer(['id' => self::CUSTOMER]);

		return [
			'une vente' => function(string $hash) use($eStructure, $eCustomer): void {

				$eSale = new \selling\Sale([
					'structure' => $eStructure,
					'customer' => $eCustomer,
					'taxes' => \selling\Sale::INCLUDING,
					'type' => \selling\Customer::PRIVATE,
					'hasVat' => FALSE,
					'vat' => 0.0,
					'vatByRate' => [],
					'deliveredAt' => self::DATE,
					'accountingHash' => $hash,
				]);

				\selling\Sale::model()->insert($eSale);

			},
			'une facture émise' => function(string $hash) use($eStructure, $eCustomer): void {

				$eInvoice = new \selling\Invoice([
					'structure' => $eStructure,
					'customer' => $eCustomer,
					'number' => 'FA-'.uniqid(),
					'profile' => \selling\Invoice::FINAL,
					'taxes' => \selling\Invoice::INCLUDING,
					'hasVat' => FALSE,
					'vatByRate' => [],
					'vat' => 0.0,
					'priceExcludingVat' => 171.0,
					'priceIncludingVat' => 171.0,
					'netPriceIncludingVat' => 171.0,
					'date' => self::DATE,
					'status' => \selling\Invoice::GENERATED,
					'accountingHash' => $hash,
				]);

				\selling\Invoice::model()->insert($eInvoice);

			},
			'un paiement' => function(string $hash) use($eStructure): void {

				$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::CASH);

				$ePayment = new \payment\Payment([
					'source' => \payment\Payment::SALE,
					'structure' => $eStructure,
					'amountIncludingVat' => 171.0,
					'method' => $eMethod,
					'methodName' => $eMethod['name'],
					'status' => \payment\Payment::PAID,
					'paidAt' => self::DATE,
					'accountingHash' => $hash,
				]);

				\payment\Payment::model()->insert($ePayment);

			},
			'une cagnotte' => function(string $hash) use($eStructure, $eCustomer): void {

				$eWallet = new \payment\Wallet([
					'structure' => $eStructure,
					'customer' => $eCustomer,
					'balance' => 171.0,
					'amount' => 171.0,
					'source' => \payment\Wallet::IN_MANUAL,
					'accountingHash' => $hash,
				]);

				\payment\Wallet::model()->insert($eWallet);

			},
		];

	}

	/** Toutes les colonnes de chaque ligne du groupe. */
	protected function readRows(string $hash): array {

		$properties = Operation::model()->getProperties();

		$rows = [];

		foreach(Operation::model()->select($properties)->whereHash($hash)->sort(['id' => SORT_ASC])->getCollection() as $eOperation) {

			foreach($properties as $property) {
				$value = $eOperation[$property];
				$rows[$eOperation['id']][$property] = ($value instanceof \Element) ? ($value->empty() ? NULL : $value['id']) : $value;
			}

		}

		return $rows;

	}

	/** Toutes les écritures de l'exercice, par groupe. */
	protected function readYear(): array {

		$hashes = array_values(array_unique(Operation::model()
			->select('hash')
			->whereFinancialYear($this->eFinancialYear)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->getColumn('hash')));

		return array_combine($hashes, array_map($this->readRows(...), $hashes));

	}

	protected function assertRefused(string $label, string $fail, array $hashes): void {

		$opened = $this->runPage('merge', 'GET', ['hashes' => $hashes], 'journal/operations');

		$this->assertEquals('Operation::merge.'.$fail, $this->describe($opened), $label.'la question ne s\'ouvre pas');
		$this->assertPostRefused($label, $fail, $hashes);

	}

	protected function assertPostRefused(string $label, string $fail, array $hashes, ?string $journal = NULL): void {

		$before = array_map($this->readRows(...), $hashes);

		$action = $this->post($hashes, $journal);

		$this->assertEquals('Operation::merge.'.$fail, $this->describe($action), $label.'refusées');
		$this->assertTrue(($action instanceof \FailAction and (string)current(array_column($action->getFailWatch()->format(), 1)) !== ''), $label.'avec son message');
		$this->assertEquals($before, array_map($this->readRows(...), $hashes), $label.'rien n\'est écrit');

	}

	/** Chaque groupe prend un numéro à la validation, et le FEC est équilibré par numéro, sous un seul journal. */
	protected function assertNumbered(string $label): void {

		OperationLib::lockUntilDate($this->eFinancialYear, self::YEAR.'-12-31', NULL);

		$cOperation = Operation::model()
			->select(['hash', 'number'])
			->whereFinancialYear($this->eFinancialYear)
			->getCollection();

		$numbers = [];

		foreach($cOperation as $eOperation) {
			$numbers[$eOperation['hash']][$eOperation['number']] = TRUE;
		}

		$this->assertTrue($numbers !== [], $label.'des écritures sont validées');
		$this->assertEquals(array_fill(0, count($numbers), 1), array_map(count(...), array_values($numbers)), $label.'un numéro par groupe');

		$rows = \financialYear\FecLib::generate(\financialYear\FinancialYearLib::getById($this->eFinancialYear['id']));
		$headers = array_flip(array_shift($rows));

		$balances = [];
		$journals = [];

		foreach($rows as $row) {

			$number = $row[$headers['EcritureNum']];

			$balances[$number] = round(($balances[$number] ?? 0.0) + (float)str_replace(',', '.', $row[$headers['Debit']]) - (float)str_replace(',', '.', $row[$headers['Credit']]), 2);
			$journals[$number][$row[$headers['JournalCode']]] = TRUE;

		}

		$this->assertEquals(count($numbers), count($balances), $label.'le FEC a autant d\'écritures que de groupes');
		$this->assertEquals([], array_filter($balances, fn(float $balance) => $balance !== 0.0), $label.'chacune équilibrée');
		$this->assertEquals([], array_filter($journals, fn(array $codes) => count($codes) !== 1), $label.'dans un seul journal');

	}

	protected function getBalances(): array {

		return Operation::model()
			->select(['accountLabel', 'balance' => new \Sql('SUM(IF(type = "'.Operation::DEBIT.'", amount, -amount))', 'float')])
			->whereFinancialYear($this->eFinancialYear)
			->group('accountLabel')
			->sort(['accountLabel' => SORT_ASC])
			->getCollection()
			->getColumn('balance', 'accountLabel');

	}

	/** Ce que la liste des écritures déséquilibrées dit de ce groupe : « writable » quand elle propose le regroupement. */
	protected function getPairState(string $hash): ?string {

		[$cOperation, , $gaps] = OperationLib::getUnbalanced(new \Search(['financialYear' => $this->eFinancialYear]));

		return OperationLib::getUnbalancedPairs($cOperation, $gaps)[$hash]['state'];

	}

	protected function without(array $rows, array $properties): array {
		return array_map(fn(array $row) => array_diff_key($row, array_flip($properties)), $rows);
	}

	protected function createYear(bool $hasVat, string $accountingType, string $startDate = self::YEAR.'-01-01', string $endDate = self::YEAR.'-12-31'): void {

		$this->checkTransaction();
		$this->setStructureHasVat($hasVat);

		\financialYear\FinancialYear::model()
			->whereStartDate($startDate)
			->delete();

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->eFinancialYear = \financialYear\FinancialYearLib::initializeFirst($this->eStructure, [
			'startDate' => $startDate,
			'endDate' => $endDate,
			'taxSystem' => \financialYear\FinancialYear::BA_REEL_SIMPLIFIE,
			'accountingMode' => \financialYear\FinancialYear::ACCOUNTING,
			'accountingType' => $accountingType,
			'plan' => \financialYear\FinancialYear::AGRICULTURAL,
			'legalCategory' => \structure\StructureSetting::CATEGORIE_GAEC,
		], origin: 'onboarding');

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

}
?>
