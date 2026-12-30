<?php
namespace preaccounting;

/**
 * Le compte choisi dans la fenêtre des opérations bancaires, de son enregistrement jusqu'à l'écriture de l'import : le
 * taux et la règle de TVA qu'il prend du libellé ou du compte, en trésorerie et au livre des recettes, avec et sans TVA.
 * L'engagement, qui peut refuser le compte, est dans `BankAccrualTest`, et le taux choisi avec lui dans `BankHistoryTest`.
 *
 * L'opération du décor fait 42 € : 35,00 et 7,00 à 20 %, 38,18 et 3,82 à 10 %.
 *
 * Lancer : php framework/lime.php -e dev dev/test package=preaccounting file=BankChosenAccount
 */
class BankChosenAccountTest extends BankSourceFixtureTest {

	private const ACCOUNT_CHOSEN = '626';
	private const ACCOUNT_EXEMPT = '616';
	private const ACCOUNT_LOAN = '164';
	private const ACCOUNT_DISPOSAL = '757';
	private const ACCOUNT_ASSET = '2154';
	private const ACCOUNT_PRODUCT = '707';

	public function testEachRegimeTheChosenAccountTakesTheVatOfTheLabel(): void {

		if($this->requireChosenDecor() === FALSE) {
			return;
		}

		$deductible = \journal\Operation::VAT_STD_DEDUCTIBLE;
		$autoLiquidation = \journal\Operation::VAT_AUTO_LIQUIDATION;

		$cases = [
			'libellé inconnu, le taux du compte' => [[], self::ACCOUNT_CHOSEN, [20.0, $deductible], ['445 debit 7.00', '626 debit 35.00']],
			'un seul taux, celui du libellé' => [[[10.0, $deductible]], self::ACCOUNT_CHOSEN, [10.0, $deductible], ['445 debit 3.82', '626 debit 38.18']],
			'fournisseur sans TVA, aucune TVA' => [[[0.0, NULL]], self::ACCOUNT_CHOSEN, [0.0, $deductible], ['626 debit 42.00']],
			'deux taux, celui du compte' => [[[10.0, $deductible], [5.5, $deductible]], self::ACCOUNT_CHOSEN, [20.0, $deductible], ['445 debit 7.00', '626 debit 35.00']],
			'compte exonéré, aucune TVA' => [[[20.0, $deductible]], self::ACCOUNT_EXEMPT, [0.0, \journal\Operation::VAT_0], ['616 debit 42.00']],
			'emprunt, aucune TVA' => [[[20.0, $deductible]], self::ACCOUNT_LOAN, [0.0, NULL], ['164 debit 42.00']],
			'autoliquidation, la somme payée est hors taxes' => [[[20.0, $autoLiquidation]], self::ACCOUNT_CHOSEN, [20.0, $autoLiquidation], ['445 credit 8.40', '445 debit 8.40', '626 debit 42.00']],
			'autoliquidation à deux taux, celui du compte' => [[[10.0, $autoLiquidation], [5.5, $autoLiquidation]], self::ACCOUNT_CHOSEN, [20.0, $autoLiquidation], ['445 credit 8.40', '445 debit 8.40', '626 debit 42.00']],
		];

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($cases) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			foreach($cases as $case => [$rates, $accountNumber, $expectedVat, $expectedLines]) {

				$memo = $this->getMemo();

				foreach($hasVat ? $rates : [] as [$vatRate, $vatRule]) {
					$this->createHistory($memo, self::ACCOUNT_PURCHASE, $vatRate, $vatRule);
				}

				$this->assertChosen(
					$regime.', '.$case,
					$this->createCandidate($memo),
					$accountNumber,
					$hasVat ? $expectedVat : [0.0, NULL],
					$hasVat ? $expectedLines : [$accountNumber.' debit 42.00']
				);

			}

		});

	}

	/** Un remboursement s'inscrit au crédit du compte choisi, une recette sur son compte de produit avec sa TVA collectée. */
	public function testEachRegimeAReceiptGoesToTheCreditOfTheChosenAccount(): void {

		if($this->requireChosenDecor() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			foreach([
				[self::ACCOUNT_CHOSEN, 20.0, \journal\Operation::VAT_STD_DEDUCTIBLE, ['445 credit 7.00', '626 credit 35.00']],
				[self::ACCOUNT_PRODUCT, 20.0, \journal\Operation::VAT_STD_COLLECTED, ['445 credit 7.00', '707 credit 35.00']],
			] as [$accountNumber, $vatRate, $vatRule, $expectedLines]) {

				$eCashflow = $this->createBankCashflow(\bank\Cashflow::CREDIT, self::AMOUNT, $this->getMemo());
				$eCashflow['suggestedMethod'] = $this->getMethod();

				// Par le modèle, comme createCandidate()
				\bank\Cashflow::model()->select('suggestedMethod')->update($eCashflow);

				$this->assertChosen(
					$regime.', '.$accountNumber,
					$eCashflow,
					$accountNumber,
					$hasVat ? [$vatRate, $vatRule] : [0.0, NULL],
					$hasVat ? $expectedLines : [$accountNumber.' credit 42.00']
				);

			}

		});

	}

	/** Un compte qui demande plus qu'une écriture, ou que le plan n'admet pas, est refusé sous son champ, et rien n'est gardé. */
	public function testAnAccountTheImportCannotWriteIsRefused(): void {

		if($this->requireChosenDecor() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		[$from] = $this->getPeriod();
		$eCashflow = $this->createCandidate($this->getMemo());

		$check = function(string $accountNumber, string $refusal, string $message) use($eCashflow, $from): void {

			$this->assertEquals(\FailAction::class, $this->runSaveAccounts([$eCashflow], $from, [$eCashflow['id'] => $accountNumber]), $message.' : refusé');
			$this->assertEquals('preaccounting\Cashflow::importAccountNumber.'.$refusal.' importAccountNumber['.$eCashflow['id'].']', $this->refusal, $message.' : sous son champ');
			$this->assertEquals(NULL, \bank\CashflowLib::getById($eCashflow['id'])['importAccountNumber'], $message.' : rien n\'est gardé');

		};

		$check('699999', 'notExists', 'un compte absent du plan');
		$check(self::ACCOUNT_ASSET, 'check', 'une immobilisation, sans sa fiche');
		$check(self::ACCOUNT_DISPOSAL, 'check', 'une cession, sans le bien cédé');

		\account\Account::model()
			->whereClass(self::ACCOUNT_CHOSEN)
			->update(['status' => \account\Account::INACTIVE]);

		// Le plan se garde le temps d'une page, et toutes celles du test sont dans le même processus
		new \ReflectionProperty(\account\AccountLib::class, 'cAccountByKey')->setValue(NULL, []);

		$check(self::ACCOUNT_CHOSEN, 'check', 'un compte désactivé');

	}

	/** Le justificatif donne la TVA quand le compte en admet une ; une assurance n'en a pas. */
	public function testAReadProofGivesItsVatToTheChosenAccount(): void {

		if($this->requireChosenDecor() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		foreach([10.0 => ['445 debit 3.82', '626 debit 38.18'], 20.0 => ['445 debit 7.00', '626 debit 35.00']] as $vatRate => $expectedLines) {

			$base = round(self::AMOUNT / (1 + $vatRate / 100), 2);

			$eCashflow = $this->createCandidate($this->getMemo());
			$this->attachProof($this->createProof(['nature' => \proof\Proof::RECEIPT, 'vatByRate' => [['rate' => (float)$vatRate, 'base' => $base, 'amount' => round(self::AMOUNT - $base, 2)]]]), $eCashflow);

			$this->assertChosen('justificatif à '.$vatRate.' %', $eCashflow, self::ACCOUNT_CHOSEN, [(float)$vatRate, \journal\Operation::VAT_STD_DEDUCTIBLE], $expectedLines);

		}

	}

	/** L'import d'un fournisseur en autoliquidation écrit la somme payée au compte, et la TVA en plus des deux côtés. */
	public function testAnAutoLiquidatedPurchaseIsImportedAtItsAmount(): void {

		if($this->requireChosenDecor() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		$memo = $this->getMemo();

		for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
			$this->createHistory($memo, self::ACCOUNT_PURCHASE, 20.0, \journal\Operation::VAT_AUTO_LIQUIDATION);
		}

		[$from, $to] = $this->getPeriod();
		$eCashflow = $this->createCandidate($memo);

		$this->assertEquals(1, $this->importOnly($eCashflow, $from, $to), 'l\'import écrit l\'opération');

		$amounts = [];

		foreach(\journal\OperationCashflowLib::getOperationsByCashflows([$eCashflow['id']]) as $eOperation) {
			$amounts[] = substr($eOperation['accountLabel'], 0, 3).' '.$eOperation['type'].' '.number_format($eOperation['amount'], 2, '.', '');
		}

		sort($amounts);

		$this->assertEquals(['445 credit 8.40', '445 debit 8.40', '512 credit 42.00', '601 debit 42.00'], $amounts, 'la charge et la banque portent la somme payée');

	}

	/**
	 * Dans l'aperçu d'un mois, le compte changé rend les écritures de l'opération à ce compte sans rien enregistrer ;
	 * « Enregistrer sans importer » garde le compte, et un champ vidé écarte l'opération du mois.
	 */
	public function testPreviewChangesOrDeclinesAnOperation(): void {

		if($this->requireChosenDecor() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		[$from] = $this->getPeriod();
		$month = substr($from, 0, 7);

		$eCashflow = $this->createCandidate($this->getMemo());
		$eCashflowOther = $this->createCandidate($this->getMemo());

		$this->assertEquals(\ReloadLayerAction::class, $this->runSaveAccounts([$eCashflow, $eCashflowOther], $from, [$eCashflow['id'] => self::ACCOUNT_CHOSEN, $eCashflowOther['id'] => self::ACCOUNT_CHOSEN], vatRates: [$eCashflow['id'] => '10']), 'les deux opérations ont leur compte');

		$read = fn(\bank\Cashflow $e): array => array_values(\bank\Cashflow::model()->select('importAccountNumber', 'importVatRate', 'declined')->whereId($e)->get()->extracts(['importAccountNumber', 'importVatRate', 'declined']));
		$initial = $read($eCashflow);
		$this->assertEquals([self::ACCOUNT_CHOSEN, 10.0, FALSE], $initial, 'le compte et le taux de départ');

		$try = function(string $accountNumber) use($eCashflow, $from): array {

			$data = new \stdClass();
			$action = $this->runPage('preaccounting/bank', 'doTryAccount', 'POST', ['id' => (string)$eCashflow['id'], 'from' => $from, 'accountNumber' => $accountNumber], $data);

			return [$action, isset($data->eCashflow) ? array_column($data->eCashflow['operations'], FecLib::FEC_COLUMN_ACCOUNT_LABEL) : $this->refusal];

		};

		$this->assertEquals([\ViewAction::class, ['61600000', '51200000']], $try(self::ACCOUNT_EXEMPT), 'un compte exonéré n\'a pas de ligne de TVA');
		$this->assertEquals(\FailAction::class, $try(self::ACCOUNT_ASSET)[0], 'une immobilisation demande plus qu\'une écriture');
		$this->assertEquals($initial, $read($eCashflow), 'l\'essai n\'enregistre rien');

		$save = fn(array $accountNumbers): string => $this->runPage('preaccounting/import', 'doSaveAccounts', 'POST', ['month' => $month, 'importAccountNumber' => $accountNumbers], new \stdClass());

		$this->assertEquals(\FailAction::class, $save([$eCashflow['id'] => self::ACCOUNT_ASSET, $eCashflowOther['id'] => '']), 'un compte refusé');
		$this->assertEquals([$initial, FALSE], [$read($eCashflow), $read($eCashflowOther)[2]], 'retient les deux opérations');

		$this->assertEquals(\ReloadAction::class, $save([$eCashflow['id'] => self::ACCOUNT_EXEMPT, $eCashflowOther['id'] => '']), 'un compte changé, une opération écartée');
		$this->assertEquals([self::ACCOUNT_EXEMPT, NULL, FALSE], $read($eCashflow), 'le taux choisi pour l\'ancien compte part avec lui');
		$this->assertTrue($read($eCashflowOther)[2], 'l\'autre ne sera pas importée');

		$this->assertEquals(\FailAction::class, $save([$eCashflowOther['id'] => self::ACCOUNT_EXEMPT]), 'une opération écartée n\'est plus dans l\'aperçu');
		$this->assertTrue(str_contains($this->refusal, 'Import::accountGone'), 'rendu : '.$this->refusal);

	}

	private function requireChosenDecor(): bool {

		return (
			$this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) and
			$this->requireAccount(self::ACCOUNT_CHOSEN) and
			$this->requireAccount(self::ACCOUNT_EXEMPT) and
			$this->requireAccount(self::ACCOUNT_LOAN) and
			$this->requireAccount(self::ACCOUNT_DISPOSAL) and
			$this->requireAccount(self::ACCOUNT_ASSET) and
			$this->requireAccount(self::ACCOUNT_PRODUCT)
		);

	}

	/** La fenêtre garde le compte, l'import le lit avec sa TVA, et l'écrit. */
	private function assertChosen(string $case, \bank\Cashflow $eCashflow, string $accountNumber, array $expectedVat, array $expectedLines): void {

		[$from, $to] = $this->getPeriod();

		$this->assertEquals(\ReloadLayerAction::class, $this->runSaveAccounts([$eCashflow], $from, [$eCashflow['id'] => $accountNumber]), $case.' : la fenêtre s\'enregistre'.($this->refusal ?? ''));

		$proposal = $this->getCandidate($eCashflow)['proposal'];

		$this->assertEquals([$accountNumber, ...$expectedVat], [$proposal['accountNumber'], $proposal['vatRate'], $proposal['vatRule']], $case.' : le compte, le taux et la règle');
		$this->assertEquals(1, $this->importOnly($eCashflow, $from, $to), $case.' : l\'import l\'écrit');

		$lines = [];

		foreach(\journal\OperationCashflowLib::getOperationsByCashflows([$eCashflow['id']]) as $eOperation) {
			if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], (string)\account\AccountSetting::FINANCIAL_GENERAL_CLASS) === FALSE) {
				$lines[] = substr($eOperation['accountLabel'], 0, 3).' '.$eOperation['type'].' '.number_format($eOperation['amount'], 2, '.', '');
			}
		}

		sort($lines);

		$this->assertEquals($expectedLines, $lines, $case.' : les lignes écrites');

	}

}
?>
