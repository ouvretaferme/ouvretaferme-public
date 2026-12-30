<?php
namespace overview;

/**
 * Le bilan, le compte de résultat, l'analyse, le dossier de gestion et le registre des immobilisations d'un exercice
 * nomment chaque compte comme le plan de cet exercice, comme son archive (`\financialYear\ArchiveAccountNameTest`).
 * Ils le lisaient dans le plan du dernier exercice (`AccountLib::askByClasses()` sans exercice) : un sous-compte
 * renommé dans un plan postérieur donnait à un exercice clos le libellé d'un autre exercice, différent du bilan
 * archivé à sa clôture. Un numéro que le plan de l'exercice n'a pas garde le libellé du dernier plan.
 *
 * Les pages passent chacune l'exercice affiché à `askByClasses()` ; le cas éprouve la lecture sur les numéros
 * qu'elles lui donnent (`BalanceSheetLib::getAccountClasses()`, `IncomeStatementLib::getAccountClasses()`), que le
 * dossier de gestion reprend tels quels. Le régime n'y entre pas : la lecture du plan ne prend ni la tenue ni
 * l'assujettissement, et la matrice des quatre régimes ne la ferait pas varier.
 *
 * Sur F1 : 2025 est clos, 2026 et 2027 sont ouverts, 2027 est le dernier exercice. Le décor donne à chaque plan
 * son libellé pour les mêmes numéros, dans la transaction du test.
 *
 * Lancement : dev/test package=overview file=AccountNameOfFinancialYear
 */
class AccountNameOfFinancialYearTest extends \account\AccountingTest {

	/** Les numéros renommés : le compte de résultat les lit à trois chiffres, le bilan à deux, le registre exacts. */
	private const CLASS_INCOME = '606';
	private const CLASS_SHEET = '21';
	private const CLASS_LAND = '211';
	private const CLASS_EQUIPMENT = '2154';

	/** Un compte que le décor n'ajoute qu'au plan de 2027. */
	private const CLASS_IN_LATER_PLAN = '6068097';

	public function testStatementsReadThePlanOfTheFinancialYear(): void {

		[$eFinancialYear, $eFinancialYearLast] = $this->renameInEachPlan();

		$this->createEntry($eFinancialYear, '6068');
		$this->createEntry($eFinancialYear, self::CLASS_EQUIPMENT);

		$balanceSheet = BalanceSheetModelLib::getSheet($eFinancialYear, new \financialYear\FinancialYear(), \financialYear\DocumentLib::CLOSING, FALSE);
		$classesSheet = BalanceSheetLib::getAccountClasses($balanceSheet['balanceSheetData']);

		$resultData = IncomeStatementLib::getResultOperationsByFinancialYear($eFinancialYear, FALSE, new \financialYear\FinancialYear());
		$classesIncome = IncomeStatementLib::getAccountClasses($resultData);

		$this->assertTrue(in_array(self::CLASS_SHEET, $classesSheet), 'le bilan de 2025 nomme le '.self::CLASS_SHEET);
		$this->assertTrue(in_array((int)self::CLASS_INCOME, $classesIncome), 'le compte de résultat de 2025 nomme le '.self::CLASS_INCOME);

		foreach([[self::CLASS_SHEET, $classesSheet, 'le bilan'], [self::CLASS_INCOME, $classesIncome, 'le compte de résultat']] as [$class, $classes, $document]) {

			$this->assertEquals('Libellé de 2025 '.$class, \account\AccountLib::askByClasses($classes, $eFinancialYear)[$class]['description'] ?? NULL, $document.' de 2025 lit le plan de 2025');
			$this->assertEquals('Libellé de 2026 '.$class, \account\AccountLib::askByClasses($classes, $this->financialYearByYear('2026'))[$class]['description'] ?? NULL, $document.' de 2026 lit le plan de 2026');

			// Le témoin : sans exercice, la lecture prend le plan du dernier, ce que le décor distingue
			$this->assertEquals('Libellé de 2027 '.$class, \account\AccountLib::askByClasses($classes)[$class]['description'] ?? NULL, 'sans exercice, '.$document.' lit le plan de '.substr($eFinancialYearLast['startDate'], 0, 4));

		}

	}

	public function testAccountMissingFromThePlanOfTheFinancialYear(): void {

		[$eFinancialYear] = $this->renameInEachPlan();

		// Sans build() : un compte personnalisé que la structure aurait créé dans le seul plan de 2027
		$eAccount = new \account\Account([
			'class' => self::CLASS_IN_LATER_PLAN,
			'description' => 'Libellé de 2027 '.self::CLASS_IN_LATER_PLAN,
			'custom' => TRUE,
			'financialYear' => $this->financialYearByYear('2027'),
			'createdBy' => \user\User::model()->select(['id'])->sort(['id' => SORT_ASC])->get(),
		]);

		\account\Account::model()->insert($eAccount);

		$this->forgetPlans();

		$this->assertTrue(\account\AccountLib::deferred($this->eStructure, $eFinancialYear)->offsetExists(self::CLASS_IN_LATER_PLAN) === FALSE, 'le plan de 2025 n\'a pas le '.self::CLASS_IN_LATER_PLAN);

		$cAccount = \account\AccountLib::askByClasses([self::CLASS_INCOME, self::CLASS_IN_LATER_PLAN, '6068099'], $eFinancialYear);

		$this->assertEquals('Libellé de 2025 '.self::CLASS_INCOME, $cAccount[self::CLASS_INCOME]['description'] ?? NULL, 'un numéro du plan de 2025 garde son libellé de 2025');
		$this->assertEquals('Libellé de 2027 '.self::CLASS_IN_LATER_PLAN, $cAccount[self::CLASS_IN_LATER_PLAN]['description'] ?? NULL, 'un numéro absent du plan de 2025 prend le libellé du dernier plan');
		$this->assertEquals(2, $cAccount->count(), 'un numéro qu\'aucun plan ne porte reste sans compte');

	}

	public function testRegisterReadsThePlanOfTheFinancialYear(): void {

		[$eFinancialYear] = $this->renameInEachPlan();

		$eAssetLand = $this->createAsset($eFinancialYear, self::CLASS_LAND, \asset\Asset::WITHOUT);
		$eAssetEquipment = $this->createAsset($eFinancialYear, self::CLASS_EQUIPMENT, \asset\Asset::LINEAR);

		$cAsset = \asset\AssetLib::getAssetsByFinancialYear($eFinancialYear);

		foreach([[$eAssetLand, self::CLASS_LAND, 'un bien non amorti'], [$eAssetEquipment, self::CLASS_EQUIPMENT, 'un bien amorti']] as [$eAsset, $class, $label]) {

			$row = \asset\AmortizationLib::getRegisterRow($cAsset->find(fn(\asset\Asset $e) => $e->is($eAsset), limit: 1), $eFinancialYear);

			$this->assertEquals('Libellé de 2025 '.$class, $row['accountDescription'], 'le registre de 2025 nomme '.$label.' dans le plan de 2025');

		}

	}

	/**
	 * Chaque numéro reçoit un libellé par plan, de 2025 à 2027.
	 *
	 * @return \financialYear\FinancialYear[] 2025, puis 2027
	 */
	private function renameInEachPlan(): array {

		$eFinancialYear = $this->financialYearByYear('2025');
		$eFinancialYearLast = $this->financialYearByYear('2027');

		$this->assertTrue($eFinancialYear->isClosed(), 'l\'exercice 2025 est clos');
		$this->assertTrue(\financialYear\FinancialYearLib::getLastFinancialYear()->is($eFinancialYearLast), 'le dernier exercice est 2027');

		foreach([self::CLASS_INCOME, self::CLASS_SHEET, self::CLASS_LAND, self::CLASS_EQUIPMENT] as $class) {

			foreach([$eFinancialYear, $this->financialYearByYear('2026'), $eFinancialYearLast] as $eFinancialYearPlan) {

				$year = substr($eFinancialYearPlan['startDate'], 0, 4);

				// Sans build() : le décor renomme le compte dans un plan, ce que la saisie accepterait aussi
				$updated = \account\Account::model()
					->whereFinancialYear($eFinancialYearPlan)
					->whereClass($class)
					->update(['description' => 'Libellé de '.$year.' '.$class]);

				$this->assertEquals(1, $updated, 'le plan de '.$year.' porte le '.$class);

			}

		}

		$this->forgetPlans();

		return [$eFinancialYear, $eFinancialYearLast];

	}

	/** Le décor écrit le plan sous `AccountLib::deferred()`, que seule `emptyCache()` invalide. */
	private function forgetPlans(): void {

		foreach(\financialYear\FinancialYearLib::getAll() as $eFinancialYear) {
			\account\AccountLib::emptyCache($this->eStructure, $eFinancialYear);
		}

	}

	/** Une écriture du compte contre le 471, datée dans l'exercice. */
	private function createEntry(\financialYear\FinancialYear $eFinancialYear, string $class): void {

		$date = substr($eFinancialYear['startDate'], 0, 4).'-03-05';
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
		$eJournalCode = \journal\JournalCodeLib::askByCode('OD');

		foreach([[$class, \journal\Operation::DEBIT], ['471', \journal\Operation::CREDIT]] as [$accountNumber, $type]) {

			// Sans build() : le décor pose l'écriture d'un exercice clos, que la saisie refuserait
			$eOperation = new \journal\Operation([
				'financialYear' => $eFinancialYear,
				'date' => $date,
				'occurredAt' => $date,
				'accountNumber' => $accountNumber,
				'accountLabel' => \account\AccountLabelLib::pad($accountNumber),
				'journalCode' => $eJournalCode,
				'hash' => $hash,
				'documentDate' => $date,
				'description' => 'Écriture de AccountNameOfFinancialYear',
				'type' => $type,
				'amount' => 1000.0,
			]);

			\journal\Operation::model()->insert($eOperation);

		}

	}

	private function createAsset(\financialYear\FinancialYear $eFinancialYear, string $class, string $mode): \asset\Asset {

		$duration = ($mode === \asset\Asset::WITHOUT) ? NULL : 60;

		// Sans build() : la fiche d'un exercice clos, que le formulaire refuserait, et le Lib aussi une fois l'exercice clos
		$eAsset = new \asset\Asset([
			'accountNumber' => $class,
			'accountLabel' => \account\AccountLabelLib::pad($class),
			'value' => 1000.0,
			'residualValue' => 0.0,
			'description' => 'Fiche de AccountNameOfFinancialYear',
			'economicMode' => $mode,
			'economicDuration' => $duration,
			'fiscalMode' => $mode,
			'fiscalDuration' => $duration,
			'excessAmortization' => 0.0,
			'excessRecovery' => 0.0,
			'economicAmortization' => 0.0,
			'acquisitionVat' => TRUE,
			'acquisitionDate' => $eFinancialYear['startDate'],
			'startDate' => $eFinancialYear['startDate'],
			'status' => \asset\Asset::ONGOING,
			'createdBy' => \user\User::model()->select(['id'])->sort(['id' => SORT_ASC])->get(),
		]);

		\asset\AssetFixtureTest::beforeClosing($eFinancialYear, fn() => \asset\AssetLib::create($eAsset));

		return $eAsset;

	}

}
?>
