<?php
namespace financialYear;

/**
 * L'écran de clôture calcule au plus une fois le bilan de clôture de l'exercice, que lisent le point des capitaux propres
 * d'une société commerciale et celui de la part des dettes à plus d'un an.
 *
 * Le bilan relit toutes les écritures de l'exercice. Il se reconnaît à la lecture des amortissements et dépréciations,
 * subventions comprises, qu'il est seul à faire : le nombre de ces lectures est le nombre de bilans calculés.
 *
 * Sur F5, exercice 2026 ouvert, dont le 101 porte 20 000 € de capital.
 *
 * Lancement : dev/test package=financialYear file=ClosingSheetOnce
 */
class ClosingSheetOnceTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	const SHEET_QUERY = 'SUBSTRING(accountLabel, 1, 4) AS `class`, SUM(IF(accountLabel LIKE "1%"';

	const LIMITED_COMPANY = 5710;

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2027-03-01 10:00:00');

	}

	public function testSheetIsComputedOnceForBothChecks(): void {

		$eStructure = \structure\StructureLib::getById(self::STRUCTURE);
		$eFinancialYear = $this->financialYearByYear('2026');

		[$sheetsNone, $data] = $this->readChecks($eStructure, $eFinancialYear, 6598, NULL);

		$this->assertEquals([NULL, NULL], [$data['equityHalfCapital'], $data['debtTerm']], 'une EARL sans part saisie n\'a aucun des deux points');
		$this->assertEquals(0, $sheetsNone, 'et l\'écran ne calcule aucun bilan');

		[$sheetsEquity, $data] = $this->readChecks($eStructure, $eFinancialYear, self::LIMITED_COMPANY, NULL);

		$this->assertEquals(20000.0, $data['equityHalfCapital']['capital'], 'une SAS compare ses capitaux propres à son capital');
		$this->assertEquals(NULL, $data['debtTerm'], 'sans part saisie, rien à vérifier sur les dettes');
		$this->assertEquals(1, $sheetsEquity, 'un bilan pour les capitaux propres');

		[$sheetsDebt, $data] = $this->readChecks($eStructure, $eFinancialYear, 6598, 1.0);

		$this->assertEquals(NULL, $data['equityHalfCapital'], 'une EARL n\'a pas le point des capitaux propres');
		$this->assertEquals(1.0, $data['debtTerm']['beyond'], 'la part saisie se vérifie');
		$this->assertEquals(1, $sheetsDebt, 'un bilan pour la part des dettes, que rien n\'a calculé avant');

		$debtTermAlone = $data['debtTerm'];

		[$sheetsBoth, $data] = $this->readChecks($eStructure, $eFinancialYear, self::LIMITED_COMPANY, 1.0);

		$this->assertEquals(1, $sheetsBoth, 'un seul bilan pour les deux points');
		$this->assertEquals($debtTermAlone, $data['debtTerm'], 'et le même plafond des dettes que calculé seul');

		// Capital de 20 000 €, résultat de 2025 de 3 000 € au 120, et 2026 sans mouvement de capitaux propres : le résultat de
		// l'exercice s'y ajoute, seul chiffre lu ailleurs
		$this->assertEquals(round(23000.0 + \overview\IncomeStatementLib::computeResult($eFinancialYear), 2), round($data['equityHalfCapital']['equity'], 2), 'les capitaux propres sont ceux du bilan');

	}

	/** Au livre des recettes, il n'y a pas de bilan : aucun des deux points n'en calcule un. */
	public function testNoSheetInCashReceipts(): void {

		$eStructure = \structure\StructureLib::getById(self::STRUCTURE);
		$eFinancialYear = $this->financialYearByYear('2026');

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eStructure, $eFinancialYear) {

			\structure\Configuration::model()->whereStructure($eStructure)->update(['hasVat' => $hasVat]);
			\structure\ConfigurationLib::forgetAll();

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			[$sheets, $data] = $this->readChecks($eStructure, $eFinancialYear, self::LIMITED_COMPANY, 1.0, $accountingMode);

			$hasSheet = ($accountingMode === FinancialYear::ACCOUNTING);

			$this->assertEquals([$hasSheet, $hasSheet], [$data['equityHalfCapital'] !== NULL, $data['debtTerm'] !== NULL], $label.' : les deux points');
			$this->assertEquals($hasSheet ? 1 : 0, $sheets, $label.' : les bilans calculés pour eux');

		});

		\structure\ConfigurationLib::forgetAll();

	}

	/**
	 * Sans build() : la forme juridique et le régime d'un exercice ouvert ne se changent pas dans le produit, et le cas veut
	 * les mêmes écritures sous chacun. Annulé avec la transaction.
	 *
	 * @return array{0: int, 1: array} Le nombre de bilans calculés et ce que l'écran prépare
	 */
	private function readChecks(\structure\Structure $eStructure, FinancialYear $eFinancialYear, int $legalCategory, ?float $debtBeyondOneYear, string $accountingMode = FinancialYear::ACCOUNTING): array {

		$eFinancialYear['legalCategory'] = $legalCategory;
		$eFinancialYear['debtBeyondOneYear'] = $debtBeyondOneYear;
		$eFinancialYear['accountingMode'] = $accountingMode;

		FinancialYear::model()->update($eFinancialYear, $eFinancialYear->extracts(['legalCategory', 'debtBeyondOneYear', 'accountingMode']));
		FinancialYearLib::deleteCache($eStructure);

		$data = [];

		$queries = \Database::capture(function() use($eStructure, $eFinancialYear, &$data) {
			$data = ClosingLib::getChecksData($eStructure, $eFinancialYear);
		});

		return [count(array_filter($queries, fn(string $query) => str_contains($query, self::SHEET_QUERY))), $data];

	}

}
?>
