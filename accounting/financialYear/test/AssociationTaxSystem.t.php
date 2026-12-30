<?php
namespace financialYear;

/**
 * Au plan des associations, ni micro-BA ni impôt sur le revenu, dans les quatre régimes. Les valeurs attendues viennent
 * des textes :
 * - le micro-BA détermine le bénéfice imposable des exploitants agricoles, et leurs recettes se portent sur la
 *   déclaration de l'impôt sur le revenu (CGI, art. 64 bis, I et III) ;
 * - une association relève de l'impôt sur les sociétés, ou en est exonérée (CGI, art. 206, 1 et 1 bis).
 *
 * Un exercice déjà enregistré au plan des associations avec l'un de ces choix le garde : son régime se fige à la
 * première écriture, et le refuser rendrait l'exercice impossible à enregistrer.
 *
 * Les exercices sont posés en mémoire, rien ne s'écrit en base. Lancement : dev/test package=financialYear
 * file=AssociationTaxSystem
 */
class AssociationTaxSystemTest extends \account\AccountingTest {

	/** Les refus que `build()` lève sur un exercice neuf, pour ce régime, cet impôt et ce plan. */
	private function failsForNew(string $accountingMode, string $taxSystem, ?string $incomeTax, string $plan): array {

		$eFinancialYear = new FinancialYear([
			'accountingMode' => $accountingMode,
			'legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_AUTRE,
		]);

		$fw = new \FailWatch();

		$eFinancialYear->build(['taxSystem', 'incomeTax', 'plan'], [
			'taxSystem' => $taxSystem,
			'incomeTax' => $incomeTax,
			'plan' => $plan,
		], new \PropertyList('create'));

		return array_column($fw->get(), 1);

	}

	/**
	 * Les refus que `build()` lève sur un exercice enregistré avec `$stored`, pour la liste et les valeurs envoyées. La
	 * copie d'avant la modification (`eOld`) est posée comme la page la pose.
	 */
	private function failsForStored(string $accountingMode, array $stored, array $properties, array $input): array {

		$eFinancialYear = new FinancialYear($stored + [
			'id' => 1,
			'accountingMode' => $accountingMode,
			'accountingType' => FinancialYear::CASH,
			'legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_AUTRE,
			'nOperation' => 1,
		]);
		$eFinancialYear['eOld'] = clone $eFinancialYear;

		$fw = new \FailWatch();

		$eFinancialYear->build($properties, $input, new \PropertyList('update'));

		return array_column($fw->get(), 1);

	}

	public function testNewFinancialYear(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').' : ';

			$this->assertEquals(['FinancialYear::taxSystem.association'], $this->failsForNew($accountingMode, FinancialYear::MICRO_BA, NULL, FinancialYear::ASSOCIATION), $regime.'micro-BA au plan des associations');
			$this->assertEquals(['FinancialYear::incomeTax.association'], $this->failsForNew($accountingMode, FinancialYear::BA_REEL_SIMPLIFIE, FinancialYear::IR, FinancialYear::ASSOCIATION), $regime.'impôt sur le revenu au plan des associations');
			$this->assertEquals([], $this->failsForNew($accountingMode, FinancialYear::BA_REEL_SIMPLIFIE, FinancialYear::IS, FinancialYear::ASSOCIATION), $regime.'réel simplifié à l\'impôt sur les sociétés au plan des associations');
			$this->assertEquals([], $this->failsForNew($accountingMode, FinancialYear::BA_REEL_NORMAL, FinancialYear::IS, FinancialYear::ASSOCIATION), $regime.'réel normal à l\'impôt sur les sociétés au plan des associations');

			// Hors du plan des associations, rien ne change
			$this->assertEquals([], $this->failsForNew($accountingMode, FinancialYear::MICRO_BA, NULL, FinancialYear::AGRICULTURAL), $regime.'micro-BA au plan agricole');
			$this->assertEquals([], $this->failsForNew($accountingMode, FinancialYear::BA_REEL_SIMPLIFIE, FinancialYear::IR, FinancialYear::AGRICULTURAL), $regime.'impôt sur le revenu au plan agricole');
			$this->assertEquals([], $this->failsForNew($accountingMode, FinancialYear::BA_REEL_SIMPLIFIE, FinancialYear::IR, FinancialYear::GENERAL), $regime.'impôt sur le revenu au plan général');

		});

	}

	public function testStoredFinancialYear(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').' : ';

			$microBa = ['taxSystem' => FinancialYear::MICRO_BA, 'incomeTax' => NULL, 'plan' => FinancialYear::ASSOCIATION];
			$ir = ['taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE, 'incomeTax' => FinancialYear::IR, 'plan' => FinancialYear::ASSOCIATION];
			$is = ['taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE, 'incomeTax' => FinancialYear::IS, 'plan' => FinancialYear::ASSOCIATION];

			// La liste d'un exercice qui a des écritures, sans le plan (`FinancialYearLib::getPropertiesUpdate()`)
			$this->assertEquals([], $this->failsForStored($accountingMode, $microBa, ['taxSystem', 'incomeTax'], ['taxSystem' => FinancialYear::MICRO_BA, 'incomeTax' => NULL]), $regime.'le micro-BA enregistré au plan des associations se garde');
			$this->assertEquals([], $this->failsForStored($accountingMode, $ir, ['incomeTax'], ['incomeTax' => FinancialYear::IR]), $regime.'l\'impôt sur le revenu enregistré au plan des associations se garde');
			$this->assertEquals(['FinancialYear::incomeTax.association'], $this->failsForStored($accountingMode, $is, ['incomeTax'], ['incomeTax' => FinancialYear::IR]), $regime.'l\'impôt sur les sociétés enregistré ne repasse pas à l\'impôt sur le revenu');

			// La liste d'un exercice sans écriture, avec le plan : un exercice au plan agricole n'emporte pas son micro-BA ni son
			// impôt sur le revenu au plan des associations. Un livre des recettes ne se tient qu'au micro, et un réel s'y
			// refuse d'abord (`taxSystem.cashReceipts`)
			$agricultural = ['plan' => FinancialYear::AGRICULTURAL, 'nOperation' => 0];
			$realRefused = ($accountingMode === FinancialYear::CASH_RECEIPTS) ? ['FinancialYear::taxSystem.cashReceipts'] : [];

			$this->assertEquals(['FinancialYear::taxSystem.association'], $this->failsForStored($accountingMode, $agricultural + $microBa, ['taxSystem', 'incomeTax', 'plan'], ['taxSystem' => FinancialYear::MICRO_BA, 'incomeTax' => NULL, 'plan' => FinancialYear::ASSOCIATION]), $regime.'micro-BA emporté au plan des associations');
			$this->assertEquals([...$realRefused, 'FinancialYear::incomeTax.association'], $this->failsForStored($accountingMode, $agricultural + $ir, ['taxSystem', 'incomeTax', 'plan'], ['taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE, 'incomeTax' => FinancialYear::IR, 'plan' => FinancialYear::ASSOCIATION]), $regime.'impôt sur le revenu emporté au plan des associations');
			$this->assertEquals($realRefused, $this->failsForStored($accountingMode, $agricultural + $ir, ['taxSystem', 'incomeTax', 'plan'], ['taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE, 'incomeTax' => FinancialYear::IS, 'plan' => FinancialYear::ASSOCIATION]), $regime.'passage au plan des associations à l\'impôt sur les sociétés');

		});

	}

	/**
	 * Le formulaire d'un exercice qui suit une association au micro-BA ou à l'impôt sur le revenu ne les recopie pas :
	 * le régime reste à choisir. L'impôt sur les sociétés, seul choix d'impôt à ce plan, se propose quelle que soit la forme.
	 */
	public function testProposals(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').' : ';

			$eFinancialYearNeighbour = new FinancialYear(['id' => 1, 'taxSystem' => FinancialYear::MICRO_BA, 'plan' => FinancialYear::ASSOCIATION, 'accountingMode' => $accountingMode]);

			$eFinancialYear = new FinancialYear(['startDate' => '2027-01-01', 'endDate' => '2027-12-31', 'taxSystem' => FinancialYear::MICRO_BA, 'incomeTax' => NULL, 'plan' => FinancialYear::ASSOCIATION, 'legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_AUTRE]);
			FinancialYearLib::proposeTaxSystem($this->eStructure, $eFinancialYear, $eFinancialYearNeighbour);

			$this->assertEquals([NULL, NULL], [$eFinancialYear['taxSystem'], $eFinancialYear['taxSystemProposal']], $regime.'le micro-BA du voisin ne se recopie pas au plan des associations');

			$eFinancialYear = new FinancialYear(['taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE, 'incomeTax' => FinancialYear::IR, 'plan' => FinancialYear::ASSOCIATION, 'legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_AUTRE]);
			FinancialYearLib::proposeIncomeTax($eFinancialYear);

			// La forme « autre » ne propose aucun impôt (`FinancialYear::INCOME_TAX_BY_LEGAL_CATEGORY`), le plan propose l'IS
			$this->assertEquals([FinancialYear::IS, TRUE], [$eFinancialYear['incomeTax'], $eFinancialYear['isIncomeTaxProposed']], $regime.'l\'impôt sur le revenu du voisin ne se recopie pas au plan des associations, l\'impôt sur les sociétés se propose');

			// Une EARL que la forme met à l'impôt sur le revenu (`FinancialYear::INCOME_TAX_BY_LEGAL_CATEGORY`)
			$eFinancialYear = new FinancialYear(['taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE, 'incomeTax' => NULL, 'plan' => FinancialYear::ASSOCIATION, 'legalCategory' => 6598]);
			FinancialYearLib::proposeIncomeTax($eFinancialYear);

			$this->assertEquals([FinancialYear::IS, TRUE], [$eFinancialYear['incomeTax'], $eFinancialYear['isIncomeTaxProposed']], $regime.'au plan des associations, l\'impôt sur les sociétés se propose à la place de celui de la forme');

			// Un exercice enregistré sans impôt, sans `eOld` comme sur la page de la liasse
			$eFinancialYear = new FinancialYear(['id' => 1, 'taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE, 'incomeTax' => NULL, 'plan' => FinancialYear::ASSOCIATION, 'legalCategory' => 6598]);
			FinancialYearLib::proposeIncomeTax($eFinancialYear);

			$this->assertEquals([FinancialYear::IS, TRUE], [$eFinancialYear['incomeTax'], $eFinancialYear['isIncomeTaxProposed']], $regime.'un exercice enregistré au plan des associations se voit proposer l\'impôt sur les sociétés, pas l\'impôt sur le revenu de sa forme');

			// Celui qui l'a enregistré le garde
			$eFinancialYear = new FinancialYear(['id' => 1, 'taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE, 'incomeTax' => FinancialYear::IR, 'plan' => FinancialYear::ASSOCIATION, 'legalCategory' => 6598]);
			FinancialYearLib::proposeIncomeTax($eFinancialYear);

			$this->assertEquals([FinancialYear::IR, FALSE], [$eFinancialYear['incomeTax'], $eFinancialYear['isIncomeTaxProposed']], $regime.'l\'impôt sur le revenu enregistré au plan des associations reste');

			$eFinancialYear = new FinancialYear(['taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE, 'incomeTax' => NULL, 'plan' => FinancialYear::AGRICULTURAL, 'legalCategory' => 6598]);
			FinancialYearLib::proposeIncomeTax($eFinancialYear);

			$this->assertEquals([FinancialYear::IR, TRUE], [$eFinancialYear['incomeTax'], $eFinancialYear['isIncomeTaxProposed']], $regime.'au plan agricole, la forme propose toujours l\'impôt sur le revenu');

		});

	}

}
?>
