<?php
namespace financialYear;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le décor de la TVA à la clôture de 2026, sur F2 dont `SelfConsumptionFixtureTest` pose le régime : ventes et achats, déclarations
 * déposées puis comptabilisées, virement enregistré par la page de l'écran, clôture, réouverture et ouverture de 2027.
 */
trait ClosingVatFixture {

	use \structure\PageReplayFixture;

	const NOVEMBER = ['2026-11-01', '2026-11-30'];
	const DECEMBER = ['2026-12-01', '2026-12-31'];

	/** Formulaire, régime de TVA, fréquence et période de la dernière déclaration. */
	const FORMS = [
		'CA3 mensuelle' => [\vat\Declaration::CA3, FinancialYear::SIMPLIFIE_AGRICOLE, FinancialYear::MONTHLY, self::DECEMBER],
		'CA3 trimestrielle' => [\vat\Declaration::CA3, FinancialYear::SIMPLIFIE_AGRICOLE, FinancialYear::QUARTERLY, ['2026-10-01', '2026-12-31']],
		'CA12' => [\vat\Declaration::CA12, FinancialYear::REEL_SIMPLIFIE, FinancialYear::ANNUALLY, ['2026-01-01', '2026-12-31']],
		'CA12A' => [\vat\Declaration::CA12A, FinancialYear::SIMPLIFIE_AGRICOLE, FinancialYear::ANNUALLY, ['2026-01-01', '2026-12-31']],
	];

	private FinancialYear $eFinancialYearNext;

	/** Chaque cas repart d'une base sans écriture ni déclaration, la transaction du précédent annulée, 2027 déjà ouvert. */
	private function start(string $cerfa, string $vatSystem, string $vatFrequency, string $accountingType = FinancialYear::ACCRUAL): void {

		$this->tearDown();
		$this->setUp();
		$this->requireTransaction();

		$this->setClock('2027-01-05 10:00:00');
		$this->setRegime(FinancialYear::ACCOUNTING, TRUE, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

		// Par le modèle : l'écran ne change pas le régime d'un exercice qui a déjà ses déclarations
		FinancialYear::model()->update($this->eFinancialYear, ['vatSystem' => $vatSystem, 'vatFrequency' => $vatFrequency, 'accountingType' => $accountingType]);
		FinancialYearLib::deleteCache($this->eStructure);
		$this->eFinancialYear = FinancialYearLib::getById($this->eFinancialYear['id']);

		// La structure entière : les déclarations lisent son pays, la liquidation son plan de comptes
		$this->eStructure = \structure\StructureLib::getById(static::STRUCTURE);
		$this->eStructure['eFinancialYear'] = $this->eFinancialYear;
		\structure\Structure::setConnected($this->eStructure);
		$this->eStructure->conf()['hasVat'] = TRUE;

		// Les périodes du cas sont les seules : une déclaration du décor en serait la précédente
		\vat\DeclarationHistory::model()->whereId('!=', NULL)->delete();
		\vat\Declaration::model()->whereId('!=', NULL)->delete();

		$this->assertDecorPresent(
			\journal\Operation::model()->whereAccountLabel('LIKE', \account\AccountSetting::VAT_CLASS.'%')->count() === 0 and
			\vat\DeclarationLib::getCerfa($this->eFinancialYear) === $cerfa and
			$this->eFinancialYear['accountingType'] === $accountingType,
			'aucune écriture de TVA, le formulaire '.$cerfa.' et la tenue '.$accountingType
		);

		// Sans build() : 2027 reprend le régime de 2026
		$eFinancialYearNext = new FinancialYear([
			'startDate' => '2027-01-01',
			'endDate' => '2027-12-31',
			'status' => FinancialYear::OPEN,
		] + $this->eFinancialYear->extracts(['accountingMode', 'accountingType', 'vatSystem', 'vatFrequency', 'legalCategory', 'taxSystem', 'plan']));
		FinancialYearLib::create($eFinancialYearNext);

		$this->eFinancialYearNext = FinancialYearLib::getById($eFinancialYearNext['id']);

	}

	/** Une page qui refuse peut fermer toute la transaction : la suite s'écrirait pour de bon. */
	private function requireTransaction(): void {

		if(\journal\Operation::model()->pdo()->inTransaction() === FALSE) {
			throw new \Exception('La transaction du cas est fermée : rien de plus ne s\'écrit');
		}

	}

	private function declareForm(string $cerfa, array $period, array $input = [], FinancialYear $eFinancialYear = new FinancialYear()): \vat\Declaration {

		$this->requireTransaction();

		if($eFinancialYear->empty()) {
			$eFinancialYear = $this->eFinancialYear;
		}

		[$from, $to] = $period;
		$search = \vat\VatLib::getSearchForPeriod($from, $to);

		$eDeclaration = new \vat\Declaration([
			'financialYear' => $eFinancialYear,
			'from' => $from,
			'to' => $to,
			'limit' => $to,
			'cerfa' => $cerfa,
			'cerfaYear' => 2026,
			'data' => \vat\VatLib::getVatDataDeclaration($this->eStructure, $eFinancialYear, $search, input: $input),
			'collectedData' => \vat\VatLib::getCollectedData($this->eStructure, $eFinancialYear, $search),
			'status' => \vat\Declaration::DRAFT,
			'createdBy' => \user\ConnectionLib::getOnline(),
			'updatedBy' => \user\ConnectionLib::getOnline(),
		]);

		// Sans build() : les cases viennent du calcul, comme le brouillon que l'écran enregistre
		\vat\Declaration::model()->insert($eDeclaration);

		\vat\DeclarationLib::declare($eDeclaration);

		return \vat\Declaration::model()->select(\vat\Declaration::getSelection())->whereId($eDeclaration)->get();

	}

	/**
	 * « Créer les écritures », le jour donné, dans l'exercice que la page choisit.
	 *
	 * @return list<string> Les refus
	 */
	private function account(\vat\Declaration $eDeclaration, string $date): array {

		$this->requireTransaction();
		$this->setClock($date.' 10:00:00');

		$fw = new \FailWatch();

		try {
			\vat\VatLib::createOperations($this->eStructure, $eDeclaration, \vat\VatLib::getFinancialYearForOperations());
		} catch(\FailAction) {
			// Lu dans les refus rendus
		}

		$this->setClock('2027-01-05 10:00:00');
		$this->requireTransaction();

		return array_column($fw->get(), 1);

	}

	/** La comptabilisation passe, et ses écritures sont bien en 2027. */
	private function accountInJanuary(\vat\Declaration $eDeclaration, string $label): void {

		$collected = $this->balance($this->eFinancialYear, '44571');

		$this->assertEquals([], $this->account($eDeclaration, '2027-01-05'), $label.', la déclaration est comptabilisée');
		$this->assertEquals([$collected, -$collected], [$this->balance($this->eFinancialYear, '44571'), $this->balance($this->eFinancialYearNext, '44571')], $label.', sa liquidation est en 2027');

	}

	/** Enregistre par la page de l'écran les écritures que la clôture propose, s'il y en a. */
	private function recordProposed(string $label, ?string $destination = NULL): bool {

		$check = $this->getVatCheck($label);

		if($check['entry'] === []) {
			return FALSE;
		}

		$this->requireTransaction();

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(self::ADMIN)
			->get();

		$thrown = $this->replayPage('financialYear/index', 'doWriteReconciliationEntry', 'POST', $eUser, [
			'structure' => (string)static::STRUCTURE,
			'id' => (string)$this->eFinancialYear['id'],
			'checkKey' => ReconciliationLib::CHECK_VAT,
			'reference' => '',
			'insurance' => '0',
			// Comme le bouton de l'écran, sauf quand le cas choisit
			'destination' => $destination ?? $check['creditDestination'] ?? ReconciliationLib::VAT_REPORT,
		]);

		\structure\Structure::setConnected($this->eStructure);

		$this->assertTrue($thrown instanceof \ReloadAction, $label.', les écritures proposées sont enregistrées : '.$this->describeThrown($thrown));

		return TRUE;

	}

	/** Le point de TVA de la clôture de 2026. */
	private function getVatCheck(string $label): array {

		$eFinancialYear = FinancialYearLib::getById($this->eFinancialYear['id']);
		$checks = array_column(ClosingLib::getChecks($this->eStructure, $eFinancialYear, ClosingLib::getChecksData($this->eStructure, $eFinancialYear)), NULL, 'key');

		$this->assertTrue(isset($checks[ReconciliationLib::CHECK_VAT]), $label.', la clôture a son point de TVA');

		return $checks[ReconciliationLib::CHECK_VAT];

	}

	/** Le montant de la déclaration, saisi en face du compte. */
	private function state(string $accountLabel, float $amount): void {

		$this->requireTransaction();

		$eReconciliation = ReconciliationLib::getEntryHolder($this->eFinancialYear, ReconciliationLib::CHECK_VAT, $accountLabel);
		$eReconciliation['amount'] = $amount;
		ReconciliationLib::update($eReconciliation, ['amount']);

	}

	private function close(string $label): void {

		$this->requireTransaction();

		$fw = new \FailWatch();
		$this->assertTrue(ClosingLib::closeFinancialYear($this->eStructure, FinancialYearLib::getById($this->eFinancialYear['id'])), $label.', 2026 est clos '.json_encode($fw->get()));

		$this->requireTransaction();

	}

	private function closeAndOpen(string $label): void {

		$this->close($label);
		$this->openNext();

	}

	private function openNext(): void {

		FinancialYearLib::openFinancialYear(FinancialYearLib::getById($this->eFinancialYearNext['id']), []);

	}

	private function reclose(string $label): void {

		$this->requireTransaction();

		ClosingLib::reclose(FinancialYearLib::getById($this->eFinancialYear['id']));

		$this->requireTransaction();
		$this->assertTrue(FinancialYearLib::getById($this->eFinancialYear['id'])->isClosed(), $label.', 2026 est refermé');

	}

	private function reopen(): void {

		$this->requireTransaction();

		FinancialYearLib::reopen(FinancialYearLib::getById($this->eFinancialYear['id']));

	}

	/** @param array<string, float> $expected Les comptes que l'exercice ne solde pas, débit positif */
	private function assertYear(array $expected, string $label): void {

		$balances = $this->getBalances($this->eFinancialYear) + ['758' => $this->balance($this->eFinancialYear, '758')];

		$this->assertEquals(array_replace(array_fill_keys(array_keys($balances), 0.0), $expected), $balances, $label.', soldes de l\'exercice');

	}

	/** @param array<string, float> $expected Les comptes de TVA que 2027 ne solde pas, débit positif */
	private function assertNextYear(array $expected, string $label): void {

		$balances = $this->getBalances($this->eFinancialYearNext);

		$this->assertEquals(array_replace(array_fill_keys(array_keys($balances), 0.0), $expected), $balances, $label.', soldes de 2027');

	}

	/** @return array<string, float> Les soldes des comptes de TVA de l'exercice, débit positif */
	private function getBalances(FinancialYear $eFinancialYear): array {

		$balances = [];

		foreach(['44571', '44566', '44551', '44567', '44583', '44581'] as $class) {
			$balances[$class] = $this->balance($eFinancialYear, $class);
		}

		return $balances;

	}

	private function balance(FinancialYear $eFinancialYear, string $class): float {

		return round((float)\journal\Operation::model()
			->whereFinancialYear($eFinancialYear)
			->whereAccountLabel('LIKE', $class.'%')
			->getValue(new \Sql('SUM(IF(type = "debit", amount, -amount))', 'float')), 2);

	}

	private function writeSale(string $date, float $tax, FinancialYear $eFinancialYear = new FinancialYear()): void {

		$this->write($date, [
			['512', $tax * 6],
			['701', -$tax * 5, ['vatRate' => 20.0, 'vatAccountNumber' => \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT]],
			[\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, -$tax, ['isLinked' => TRUE]],
		], $eFinancialYear);

	}

	private function writePurchase(string $date, float $tax, FinancialYear $eFinancialYear = new FinancialYear()): void {

		$this->write($date, [
			['512', -$tax * 6],
			['6011', $tax * 5, ['vatRate' => 20.0, 'vatAccountNumber' => \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT]],
			[\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, $tax, ['isLinked' => TRUE]],
		], $eFinancialYear);

	}

	/** Une pièce, une ligne par compte et montant signé, débit positif, dans 2026 sauf exercice donné. */
	private function write(string $date, array $lines, FinancialYear $eFinancialYear = new FinancialYear()): void {

		$this->requireTransaction();

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
		$document = 'TVA-'.uniqid();
		$eOperation = new \journal\Operation();

		foreach($lines as $line) {

			[$class, $amount] = $line;
			$values = $line[2] ?? [];

			if($values['isLinked'] ?? FALSE) {
				$values = ['operation' => $eOperation['id']];
			}

			$eOperation = \journal\OperationLib::createFromValues($values + [
				'vatRule' => NULL,
				'financialYear' => ($eFinancialYear->empty() ? $this->eFinancialYear : $eFinancialYear)['id'],
				'accountNumber' => $class,
				'accountLabel' => \account\AccountLabelLib::pad($class),
				'date' => $date,
				'description' => 'TVA du cas',
				'document' => $document,
				'amount' => round(abs($amount), 2),
				'type' => ($amount > 0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT,
				'hash' => $hash,
			]);

		}

	}

}
?>
