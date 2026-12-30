<?php
namespace cash;

/**
 * Le taux de TVA d'une vente omise, dans l'écriture qui corrige l'écart d'un cahier (`LedgerGapLib::getCorrection()`) :
 * laissé vide, il est refusé, parce que la vente partirait sans 4457 et ne figurerait sur aucune ligne de la
 * déclaration. Un 0 saisi passe, une vente exonérée existe.
 *
 * Sur F7 : 30 € dans la caisse au premier jour de 2026, absents de l'exercice 2025 clos. Au livre des recettes, la caisse
 * n'a pas de compte à comparer, donc pas de correction : les cas parcourent les deux tenues de la comptabilité complète.
 *
 * Lancement : dev/test package=cash file=LedgerGapSaleVatRate
 */
class LedgerGapSaleVatRateTest extends \preaccounting\FecFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F7;

	/** L'assujettissement mémoïsé avant que setHasVat() le change, rendu en fin de cas. */
	private ?bool $hasVatSaved = NULL;

	public function tearDown(): void {

		if($this->hasVatSaved !== NULL) {
			\structure\Structure::getConnected()->conf()['hasVat'] = $this->hasVatSaved;
			$this->hasVatSaved = NULL;
		}

		parent::tearDown();

	}

	public function testEmptyRefusedAccrual(): void {
		$this->emptyRefused(\financialYear\FinancialYear::ACCRUAL);
	}

	public function testEmptyRefusedCash(): void {
		$this->emptyRefused(\financialYear\FinancialYear::CASH);
	}

	private function emptyRefused(string $accountingType): void {

		$correction = $this->createCorrection($accountingType, TRUE);

		if($correction === NULL) {
			return;
		}

		$this->assertEquals(['Operation::vatRate.empty'], $this->getSaveRefusals($correction, $this->getInput($correction, '')), 'le taux laissé vide');

	}

	public function testZeroAcceptedAccrual(): void {
		$this->rateAccepted(\financialYear\FinancialYear::ACCRUAL, TRUE, '0', 0.0);
	}

	public function testZeroAcceptedCash(): void {
		$this->rateAccepted(\financialYear\FinancialYear::CASH, TRUE, '0', 0.0);
	}

	/** 30 € TTC à 5,5 % : 28,44 € hors taxe et 1,56 € de TVA. */
	public function testRateAcceptedAccrual(): void {
		$this->rateAccepted(\financialYear\FinancialYear::ACCRUAL, TRUE, '5.5', 1.56);
	}

	public function testRateAcceptedCash(): void {
		$this->rateAccepted(\financialYear\FinancialYear::CASH, TRUE, '5.5', 1.56);
	}

	/** Une structure non redevable n'a pas de champ de taux : rien n'est posté, rien n'est demandé. */
	public function testWithoutVatAccrual(): void {
		$this->rateAccepted(\financialYear\FinancialYear::ACCRUAL, FALSE, NULL, 0.0);
	}

	public function testWithoutVatCash(): void {
		$this->rateAccepted(\financialYear\FinancialYear::CASH, FALSE, NULL, 0.0);
	}

	private function rateAccepted(string $accountingType, bool $hasVat, ?string $vatRate, float $vat): void {

		$correction = $this->createCorrection($accountingType, $hasVat);

		if($correction === NULL) {
			return;
		}

		$input = $this->getInput($correction, $vatRate);

		if($vat !== 0.0) {
			$input['amount'][1] = (string)round(30.00 - $vat, 2);
			$input['vatValue'][1] = (string)$vat;
		}

		$result = \journal\OperationCreateLib::create($this->getStructureAccounting(), LedgerGapLib::prepareCorrection($correction, $input), NULL, \journal\JournalSetting::HASH_LETTER_CASH_LEDGER, $correction['occurredAt'], [$correction['accountLabel'] => $correction['amount']]);

		$search = new \Search(['minDate' => $correction['date'], 'maxDate' => $correction['date'], 'financialYear' => new \financialYear\FinancialYear()]);

		$this->assertEquals(($vat === 0.0) ? 2 : 3, \journal\OperationLib::getByHash($result['cOperation']->first()['hash'])->count(), 'le compte du cahier, la vente et sa TVA quand elle en a une');
		$this->assertEquals($vat, \vat\VatLib::getCashLedgerSaleTax($search, 2), 'la TVA de la vente omise, pour la ligne des insuffisances');

	}

	/** La même vente sans taux, saisie au journal hors d'une correction de cahier, garde sa tolérance. */
	public function testOrdinaryEntryUnchanged(): void {

		$correction = $this->createCorrection(\financialYear\FinancialYear::ACCRUAL, TRUE);

		if($correction === NULL) {
			return;
		}

		$input = LedgerGapLib::prepareCorrection($correction, $this->getInput($correction, ''));
		$input['accountNumber'][0] = $this->openAccount('4671', 'Débiteur du décor')['class'];
		$input['accountLabel'][0] = \account\AccountLabelLib::pad('4671');

		$result = \journal\OperationCreateLib::create($this->getStructureAccounting(), $input);

		$this->assertEquals(2, $result['cOperation']->count(), 'les deux lignes écrites');

	}

	/** Une modification ne vide pas non plus le taux d'une correction écrite. */
	public function testUpdateEmptyRefused(): void {

		$correction = $this->createCorrection(\financialYear\FinancialYear::ACCRUAL, TRUE);

		if($correction === NULL) {
			return;
		}

		$input = LedgerGapLib::prepareCorrection($correction, $this->getInput($correction, '0'));
		$result = \journal\OperationCreateLib::create($this->getStructureAccounting(), $input, NULL, \journal\JournalSetting::HASH_LETTER_CASH_LEDGER, $correction['occurredAt'], [$correction['accountLabel'] => $correction['amount']]);

		$input['hash'] = $result['cOperation']->first()['hash'];
		$input['id'] = array_values($result['cOperation']->getIds());
		$input['vatRate'][1] = '';

		$fw = new \FailWatch();

		try {
			\journal\OperationLib::prepareOperations($this->getStructureAccounting(), $input, 'update', manualFrom: \journal\CashReceiptsBookLib::FROM_JOURNAL);
		} catch(\FailAction) {
		}

		$this->assertEquals(['Operation::vatRate.empty'], array_column($fw->get(), 1), 'le taux vidé');

	}

	/** Une contrepartie qui n'est pas une vente ne demande pas de taux. */
	public function testContributionUnchanged(): void {

		$correction = $this->createCorrection(\financialYear\FinancialYear::ACCRUAL, TRUE);

		if($correction === NULL) {
			return;
		}

		$input = $this->getInput($correction, '');
		$input['accountNumber'][1] = $this->openAccount('108', 'Compte de l\'exploitant')['class'];
		$input['accountLabel'][1] = \account\AccountLabelLib::pad('108');
		$input['vatRule'][1] = '';

		$this->assertEquals([], $this->getSaveRefusals($correction, $input), 'un apport sans taux');

	}

	/** Un produit de classe 7 qui n'est pas une vente, une subvention d'exploitation, ne demande pas de taux. */
	public function testSubsidyUnchanged(): void {

		$correction = $this->createCorrection(\financialYear\FinancialYear::ACCRUAL, TRUE);

		if($correction === NULL) {
			return;
		}

		$input = $this->getInput($correction, '');
		$input['accountNumber'][1] = $this->openAccount('74', 'Subvention du décor')['class'];
		$input['accountLabel'][1] = \account\AccountLabelLib::pad('74');

		$this->assertEquals([], $this->getSaveRefusals($correction, $input), 'une subvention sans taux');

	}

	/** La correction de 30 € que le cahier demande, dans la tenue `$accountingType` des deux exercices. NULL quand le décor manque. */
	private function createCorrection(string $accountingType, bool $hasVat): ?array {

		if($this->requireFinancialYear() === FALSE) {
			return NULL;
		}

		// Sans build(), qui refuserait un exercice ouvert avant un exercice qui existe déjà : le cas veut un passé, clos
		\financialYear\FinancialYearLib::create(new \financialYear\FinancialYear([
			'startDate' => '2025-01-01',
			'endDate' => '2025-12-31',
			'status' => \financialYear\FinancialYear::OPEN,
			'taxSystem' => \financialYear\FinancialYear::MICRO_BA,
			'plan' => \financialYear\FinancialYear::AGRICULTURAL,
			'accountingMode' => \financialYear\FinancialYear::ACCOUNTING,
			'accountingType' => $accountingType,
			'legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL,
		]));

		// Sans ClosingLib, qui écrirait la clôture entière : le cas ne regarde que le statut et la date de clôture
		\financialYear\FinancialYear::model()
			->whereStartDate('2025-01-01')
			->update(['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => '2026-03-31']);

		$this->setAdminOnline();

		// Sans build(), qui contrôlerait que le compte est libre et de la classe du mode : le décor choisit le sien
		$eRegister = new Register([
			'paymentMethod' => $this->getMethod(),
			'hasAccounts' => TRUE,
			'accountNumber' => '5315',
			'bankAccountNumber' => self::ACCOUNT_REGISTER_BANK,
		]);

		RegisterLib::create($eRegister);

		CashLib::create(new Cash([
			'register' => $eRegister,
			'date' => '2026-01-01',
			'type' => Cash::CREDIT,
			'source' => Cash::INITIAL,
			'amountIncludingVat' => 30.00,
		]));

		$this->setAccountingMode(\financialYear\FinancialYear::ACCOUNTING);
		$this->setAccountingType($accountingType);
		$this->setHasVat($hasVat);

		$correction = LedgerGapLib::getCorrection(RegisterLib::getById($eRegister['id']), LedgerGapLib::OPENING_CLOSED, NULL);

		if($this->assertDecorPresent($correction !== NULL and $correction['hasVatSale'] === $hasVat and $correction['hasVat'] === $hasVat, 'une vente omise, la structure '.($hasVat ? '' : 'non ').'redevable à ses deux dates') === FALSE) {
			return NULL;
		}

		return $correction;

	}

	/** L'entrée que le formulaire poste pour une vente omise, au taux `$vatRate`, NULL quand il n'a pas de champ de TVA. */
	private function getInput(array $correction, ?string $vatRate): array {

		$input = [
			'financialYear' => $correction['eFinancialYear']['id'],
			'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD)['id'],
		];

		foreach(LedgerGapLib::getCorrectionOperations($correction, LedgerGapLib::ORIGIN_SALE)->getArrayCopy() as $index => $eOperation) {

			$input['date'][$index] = $correction['date'];
			$input['accountNumber'][$index] = $eOperation['account']['class'];
			$input['accountLabel'][$index] = $eOperation['accountLabel'];
			$input['description'][$index] = 'Correction du décor';
			$input['type'][$index] = $eOperation['type'];
			$input['amount'][$index] = (string)$eOperation['amount'];
			$input['document'][$index] = '';
			$input['thirdParty'][$index] = '';
			$input['paymentDate'][$index] = '';
			$input['paymentMethod'][$index] = '';

			if($vatRate !== NULL) {
				$input['amountIncludingVAT'][$index] = (string)$eOperation['amount'];
				$input['vatValue'][$index] = '0';
				$input['vatRate'][$index] = ($index === 1) ? $vatRate : '0';
				$input['vatRule'][$index] = $eOperation['vatRule'] ?? '';
			}

		}

		return $input;

	}

	/**
	 * Les refus de l'enregistrement, lus sur `prepareOperations()`, qui les pose, avec ce que `OperationCreateLib::create()`
	 * lui passe.
	 */
	private function getSaveRefusals(array $correction, array $input): array {

		$fw = new \FailWatch();

		try {
			\journal\OperationLib::prepareOperations(
				$this->getStructureAccounting(),
				LedgerGapLib::prepareCorrection($correction, $input),
				hashLetter: \journal\JournalSetting::HASH_LETTER_CASH_LEDGER,
				manualFrom: \journal\CashReceiptsBookLib::FROM_JOURNAL,
				cashLedgerAmounts: [$correction['accountLabel'] => $correction['amount']]
			);
		} catch(\FailAction) {
		}

		return array_column($fw->get(), 1);

	}

	private function setHasVat(bool $hasVat): void {

		$this->hasVatSaved ??= \structure\Structure::getConnected()->conf()['hasVat'];

		// Sans build() : il n'y vérifierait que la présence de la valeur, que le test pose toujours
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;

		\financialYear\FinancialYearLib::deleteCache(\structure\Structure::getConnected());

	}

}
?>
