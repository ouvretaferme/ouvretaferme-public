<?php
namespace financialYear;

/**
 * Deux envois simultanés de l'ouverture d'un même exercice passent tous deux `acceptOpen()`, lu hors
 * transaction, puis entrent l'un après l'autre dans celle de `FinancialYearLib::openFinancialYear()`. Le
 * second y trouve l'exercice déjà ouvert : sans relecture sous verrou, il réécrivait les à-nouveaux une
 * seconde fois. Le cas joue la course en deux appels successifs, le second sur l'exercice lu avant le
 * premier, comme la seconde requête l'a lu.
 *
 * Lancement : dev/test package=financialYear file=OpeningTwice
 */
class OpeningTwiceTest extends \account\AccountingTest {

	public function testSecondOpeningIsRefused(): void {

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

		// Un apport en banque, seul solde de bilan à reporter. Inséré par le modèle : le test veut exactement
		// cette pièce, et build() ne valide que ce qu'un formulaire poste, que le test ne poste pas.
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

		// L'exercice tel que la seconde requête l'a lu, avant que la première ouvre
		$eFinancialYearStale = FinancialYearLib::getById($cFinancialYear[1965]['id']);

		FinancialYearLib::openFinancialYear($cFinancialYear[1965], []);

		$opened = \journal\Operation::model()->whereFinancialYear($cFinancialYear[1965])->count();

		$this->assertEquals(2, $opened, 'la première ouverture reporte la banque et le capital');

		$fail = NULL;

		try {
			FinancialYearLib::openFinancialYear($eFinancialYearStale, []);
		} catch(\FailAction $e) {
			$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($e);
		}

		$this->assertEquals('financialYear\\FinancialYear::opened', $fail, 'la seconde ouverture est refusée');
		$this->assertEquals(2, \journal\Operation::model()->whereFinancialYear($cFinancialYear[1965])->count(), 'la seconde ouverture n\'écrit aucun à-nouveau');

	}

}
?>
