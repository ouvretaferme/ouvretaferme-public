<?php
namespace financialYear;

/**
 * Ce que la clôture et l'ouverture lisent du plan de l'exercice qu'elles écrivent, et non de celui du dernier exercice.
 * Le virement du compte de l'exploitant prend le 108 et le 101 de l'exercice clos. Les à-nouveaux prennent le libellé du
 * plan de l'exercice ouvert, à défaut celui de l'exercice clos. Le contrôle des FEC ne retourne pas la liste mémoïsée des
 * exercices.
 *
 * Sur F1, où 2025 précède 2026 et où 2027 est le dernier exercice.
 *
 * Lancement : dev/test package=financialYear file=ClosingPlanOfYear
 */
class ClosingPlanOfYearTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F1;

	public function testOwnerAccountsComeFromTheClosedYear(): void {

		$eFinancialYear = $this->financialYearByYear('2026');

		$cOperation = ClosingLib::getMembersAccountCloseOperation($eFinancialYear, 'essai', 100.0);

		$ids = [];

		foreach($cOperation as $eOperation) {
			$ids[$eOperation['accountNumber']] = $eOperation['account']['id'];
		}

		$this->assertEquals([
			108 => $this->getAccount($eFinancialYear, '108')['id'],
			101 => $this->getAccount($eFinancialYear, '101')['id'],
		], $ids, 'le 108 et le 101 du plan de 2026');

		$this->assertTrue($this->getAccount($this->financialYearByYear('2027'), '108')['id'] !== $ids[108], 'celui de 2027 est un autre compte');

	}

	public function testOpeningNamesTheAccount(): void {

		$eFinancialYearPrevious = $this->financialYearByYear('2026');
		$eFinancialYear = $this->financialYearByYear('2027');

		$this->createEntry($eFinancialYearPrevious, '21540000', '46700000');

		foreach([[$eFinancialYearPrevious, 'Nom de 2026'], [$eFinancialYear, 'Nom de 2027']] as [$eFinancialYearPlan, $description]) {
			// Sans build() : le décor veut deux libellés au même numéro
			\account\Account::model()->whereFinancialYear($eFinancialYearPlan)->whereClass('215')->update(['description' => $description]);
		}

		$this->forgetPlans();

		$this->assertEquals('Nom de 2027', $this->getOpeningName($eFinancialYearPrevious, $eFinancialYear), 'le nom du plan de l\'exercice ouvert');

		// Un compte que le plan de l'exercice ouvert n'a pas, comme en laisse une reprise
		\account\Account::model()->whereFinancialYear($eFinancialYear)->whereClass('215')->delete();
		$this->forgetPlans();

		$this->assertEquals('Nom de 2026', $this->getOpeningName($eFinancialYearPrevious, $eFinancialYear), 'à défaut, celui du plan de l\'exercice clos');

		\account\Account::model()->whereFinancialYear($eFinancialYearPrevious)->whereClass('215')->delete();
		$this->forgetPlans();

		$this->assertEquals('', $this->getOpeningName($eFinancialYearPrevious, $eFinancialYear), 'sans compte dans aucun des deux, l\'intitulé de l\'ouverture seul');

	}

	public function testFecVerifyKeepsTheOrderOfFinancialYears(): void {

		$before = FinancialYearLib::getAll()->getIds();

		$this->assertTrue(count($before) > 1, 'F1 a plusieurs exercices');

		FecVerifyLib::verify($this->eStructure);

		$this->assertEquals($before, FinancialYearLib::getAll()->getIds(), 'la liste reste du plus récent au plus ancien');

	}

	private function getAccount(FinancialYear $eFinancialYear, string $class): \account\Account {
		return \account\Account::model()->select(['id'])->whereFinancialYear($eFinancialYear)->whereClass($class)->get();
	}

	/** Le nom que l'à-nouveau du 215 porte devant l'intitulé de l'ouverture. */
	private function getOpeningName(FinancialYear $eFinancialYearPrevious, FinancialYear $eFinancialYear): ?string {

		$suffix = new FinancialYearUi()->getOpeningDescription($eFinancialYearPrevious);

		foreach(OpeningLib::getRetainedEarnings($eFinancialYearPrevious, $eFinancialYear, '') as $eOperation) {
			if($eOperation['accountLabel'] === '21540000') {
				return ($eOperation['description'] === $suffix) ? '' : substr($eOperation['description'], 0, -strlen(' - '.$suffix));
			}
		}

		return NULL;

	}

	/** Le décor écrit le plan sous `AccountLib::deferred()`, que seule `emptyCache()` invalide. */
	private function forgetPlans(): void {

		foreach(FinancialYearLib::getAll() as $eFinancialYear) {
			\account\AccountLib::emptyCache($this->eStructure, $eFinancialYear);
		}

	}

	private function createEntry(FinancialYear $eFinancialYear, string $debit, string $credit): void {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		foreach([[$debit, \journal\Operation::DEBIT], [$credit, \journal\Operation::CREDIT]] as [$accountLabel, $type]) {

			// Sans build() : le décor pose l'écriture sans passer par la saisie, qui demanderait un tiers et une pièce
			$eOperation = new \journal\Operation([
				'financialYear' => $eFinancialYear,
				'date' => $eFinancialYear['startDate'],
				'occurredAt' => $eFinancialYear['startDate'],
				'accountNumber' => substr($accountLabel, 0, 3),
				'accountLabel' => $accountLabel,
				'journalCode' => \journal\JournalCodeLib::askByCode('OD'),
				'hash' => $hash,
				'documentDate' => $eFinancialYear['startDate'],
				'description' => 'Écriture de ClosingPlanOfYear',
				'type' => $type,
				'amount' => 10.0,
			]);

			\journal\Operation::model()->insert($eOperation);

		}

	}

}
?>
