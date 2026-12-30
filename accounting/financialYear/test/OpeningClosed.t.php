<?php
namespace financialYear;

/**
 * Un exercice clos sans bilan d'ouverture (le premier clôturé dans le logiciel, ou un exercice déposé clos par
 * un import de FEC sans à-nouveaux) passait `acceptOpen()`, qui ne lisait pas son statut. L'ouverture y écrivait
 * ses à-nouveaux puis repassait le statut à OPEN : l'exercice était rouvert sans `acceptReOpen()` ni la trace de
 * la réouverture. Le cas vérifie que l'écran comme `openFinancialYear()` refusent l'exercice clos sans rien écrire,
 * et que l'exercice rouvert, qui garde sa date de clôture, reçoit encore son bilan d'ouverture (PCG art. 112-2),
 * comme l'exercice jamais clos.
 *
 * Le livre des recettes n'entre pas dans le cas : il n'a pas de bilan d'ouverture, `acceptOpen()` le refuse
 * quel que soit son statut.
 *
 * Lancement : dev/test package=financialYear file=OpeningClosed
 */
class OpeningClosedTest extends \account\AccountingTest {

	public function testClosedIsRefused(): void {

		$eFinancialYear = $this->createFinancialYears(FinancialYear::CLOSE, TRUE);

		$this->assertFalse($eFinancialYear->acceptOpen(), 'l\'écran ne propose pas l\'ouverture d\'un exercice clos');

		// L'exercice reçu est celui que l'écran a lu : openFinancialYear() ne passe pas par acceptOpen(), et la relecture
		// sous verrou est la seule garde des appelants qui ne le posent pas, comme d'une clôture validée entre les deux.
		$fail = NULL;

		try {
			FinancialYearLib::openFinancialYear($eFinancialYear, []);
		} catch(\FailAction $e) {
			$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($e);
		}

		$eFinancialYearRead = FinancialYearLib::getById($eFinancialYear['id']);

		$this->assertEquals('financialYear\\FinancialYear::closedConcurrent', $fail, 'l\'ouverture d\'un exercice clos est refusée');
		$this->assertEquals(0, \journal\Operation::model()->whereFinancialYear($eFinancialYear)->count(), 'aucun à-nouveau n\'est écrit dans l\'exercice clos');
		$this->assertEquals(FinancialYear::CLOSE, $eFinancialYearRead['status'], 'l\'exercice reste clos');
		$this->assertTrue($eFinancialYearRead['openDate'] === NULL, 'l\'exercice clos ne reçoit pas de date d\'ouverture');

	}

	public function testReopenedIsOpened(): void {

		$this->assertOpened($this->createFinancialYears(FinancialYear::OPEN, TRUE), 'rouvert');

	}

	public function testOpenIsOpened(): void {

		$this->assertOpened($this->createFinancialYears(FinancialYear::OPEN, FALSE), 'jamais clos');

	}

	private function assertOpened(FinancialYear $eFinancialYear, string $label): void {

		$this->assertTrue($eFinancialYear->acceptOpen(), 'l\'écran propose l\'ouverture d\'un exercice '.$label);

		FinancialYearLib::openFinancialYear($eFinancialYear, []);

		$eFinancialYearRead = FinancialYearLib::getById($eFinancialYear['id']);

		$this->assertEquals(2, \journal\Operation::model()->whereFinancialYear($eFinancialYear)->count(), 'l\'ouverture d\'un exercice '.$label.' reporte la banque et le capital');
		$this->assertEquals(FinancialYear::OPEN, $eFinancialYearRead['status'], 'l\'exercice '.$label.' reste ouvert');
		$this->assertTrue($eFinancialYearRead['openDate'] !== NULL, 'l\'ouverture d\'un exercice '.$label.' est datée');

	}

	/**
	 * 1964 clos, qui porte un apport en banque, seul solde de bilan à reporter, et 1965 dans l'état demandé.
	 */
	private function createFinancialYears(string $status, bool $hasClosed): FinancialYear {

		// createdBy vaut l'utilisateur connecté, que la ligne de commande n'a pas.
		$eUser = \user\User::model()
			->select(['id'])
			->whereId(\structure\Member::model()->select('user')->whereStructure($this->eStructure)->getValue('user'))
			->get();

		\user\ConnectionLib::setOnline($eUser);

		// Années lointaines, hors de celles de la structure de référence
		$cFinancialYear = new \Collection();

		foreach([1964, 1965] as $year) {

			$cFinancialYear[$year] = FinancialYearLib::initializeFirst($this->eStructure, [
				'startDate' => $year.'-01-01',
				'endDate' => $year.'-12-31',
				'taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE,
				'accountingMode' => FinancialYear::ACCOUNTING,
				'accountingType' => FinancialYear::ACCRUAL,
				'plan' => FinancialYear::AGRICULTURAL,
				'legalCategory' => \structure\StructureSetting::CATEGORIE_GAEC,
			], origin: 'onboarding');

		}

		// Inséré par le modèle : le test veut exactement cette pièce, et build() ne valide que ce qu'un formulaire
		// poste, que le test ne poste pas.
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_IMPORT_SELLING);

		foreach([['51200000', \journal\Operation::DEBIT], ['10100000', \journal\Operation::CREDIT]] as [$accountLabel, $type]) {

			$eOperation = new \journal\Operation([
				'financialYear' => $cFinancialYear[1964],
				'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD),
				'accountNumber' => substr($accountLabel, 0, 3),
				'accountLabel' => $accountLabel,
				'date' => '1964-06-01',
				'occurredAt' => '1964-06-01',
				'description' => 'Apport',
				'document' => 'A-1',
				'documentDate' => '1964-06-01',
				'amount' => 1000.00,
				'type' => $type,
				'number' => 4242,
				'hash' => $hash,
				'createdBy' => $eUser,
			]);

			\journal\Operation::model()->insert($eOperation);

		}

		// Le statut et la date de clôture s'écrivent par le modèle, comme l'import d'un FEC avec status=closed les
		// pose (ImportLib) : une clôture par le produit demanderait ses documents et ses archives, que le cas ne
		// juge pas, et une clôture au réel exige elle-même le bilan d'ouverture dont l'exercice est ici privé.
		FinancialYear::model()->update($cFinancialYear[1964], ['status' => FinancialYear::CLOSE, 'closeDate' => new \Sql('NOW()')]);

		FinancialYear::model()->update($cFinancialYear[1965], ['status' => $status] + ($hasClosed ? ['closeDate' => new \Sql('NOW()')] : []));

		FinancialYearLib::deleteCache($this->eStructure);

		return FinancialYearLib::getById($cFinancialYear[1965]['id']);

	}

}
?>
