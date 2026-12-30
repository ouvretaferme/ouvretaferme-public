<?php
namespace financialYear;

/**
 * Règle de TVA déduite du compte (\account\AccountLib::getVatRule()), partagée par les imports et la saisie.
 *
 * Sans `vatRule`, une écriture n'existe pas pour la déclaration : \vat\VatLib::getTurnoverOperations()
 * ne retient que VAT_STD et VAT_STD_COLLECTED, et getForCheck() filtre les lignes de TVA sur la même
 * colonne. Un compte de vente qui ressortirait sans règle ferait disparaître le chiffre d'affaires
 * importé de la CA3 / CA12 — c'est ce que faisait l'import FEC, qui ne posait pas la colonne.
 *
 * L'import lit l'historique d'assujettissement une fois pour le fichier, et l'applique à la date de chaque ligne.
 *
 * Lancement : dev/test package=financialYear file=ImportVatRule
 */
class ImportVatRuleTest extends \account\AccountingTest {

	private FinancialYear $eFinancialYear;

	public function init(): void {

		parent::init();

		$this->eFinancialYear = FinancialYearLib::getAll()->first();

	}

	private function getVatRule(string $class): ?string {

		$eAccount = \account\Account::model()
			->select(['id', 'class', 'vatClass'])
			->whereFinancialYear($this->eFinancialYear)
			->whereClass($class)
			->get();

		if($eAccount->empty()) {
			throw new \Exception('Compte '.$class.' absent du plan de la structure de référence');
		}

		return \account\AccountLib::getVatRule($this->eStructure, $eAccount, $this->eFinancialYear, $this->eFinancialYear['startDate']);

	}

	/** Traite un FEC de `$number` ventes au comptant et rend ses requêtes. */
	private function treat(string $prefix, int $number): array {

		$lines = ['JournalCode|JournalLib|EcritureNum|EcritureDate|CompteNum|CompteLib|CompAuxNum|CompAuxLib|PieceRef|PieceDate|EcritureLib|Debit|Credit'];

		for($position = 1; $position <= $number; $position++) {
			$date = ($position % 2 === 0) ? '20260310' : '20260910';
			$lines[] = 'OD|OD|'.$position.'|'.$date.'|5120000|Banque|||V'.$position.'|'.$date.'|'.$prefix.'|10,00|0,00';
			$lines[] = 'OD|OD|'.$position.'|'.$date.'|7010000|Ventes|||V'.$position.'|'.$date.'|'.$prefix.'|0,00|10,00';
		}

		$eImport = new Import([
			'financialYear' => $this->financialYearByYear('2026'),
			'filename' => $prefix.'.txt',
			'status' => Import::CREATED,
			'financialYearStatus' => NULL,
			'content' => implode("\n", $lines),
			'rules' => [],
			'warningOpening' => FALSE,
			'warningResume' => FALSE,
			'createdBy' => new \user\User(['id' => 1]),
		]);

		// Sans ImportLib::create() : le traitement part d'un import dont l'étape des journaux est passée
		Import::model()->insert($eImport);

		$eImport = ImportLib::getById($eImport['id']);
		$isTreated = FALSE;

		$queries = \Database::capture(function() use($eImport, &$isTreated) {
			$isTreated = ImportLib::treatImport($this->eStructure, $eImport);
		});

		$this->assertTrue($isTreated, $prefix.' : le fichier est écrit');

		return $queries;

	}

	private function countHistoryReads(array $queries): int {
		return count(array_filter($queries, fn(string $query) => str_contains($query, \structure\ConfigurationHistory::model()->getTable())));
	}

	public function testHistoryIsReadOnceForTheFile(): void {

		// Une première passe remplit ce que le processus garde en mémoire
		$this->treat('zzVatRuleA', 1);

		$few = $this->countHistoryReads($this->treat('zzVatRuleB', 2));
		$many = $this->countHistoryReads($this->treat('zzVatRuleC', 20));

		$this->assertTrue($few > 0, 'le contrôle du contrôle : la lecture de l\'historique se voit');
		$this->assertEquals($few, $many, 'autant de lectures pour 4 lignes que pour 40');

	}

	/** Chaque ligne prend la règle de sa date, quand l'assujettissement commence en cours d'exercice. */
	public function testRuleFollowsTheDateOfTheLine(): void {

		\structure\ConfigurationHistory::model()
			->whereStructure($this->eStructure)
			->whereField('hasVat')
			->delete();

		foreach(['2026-01-01' => FALSE, '2026-07-01' => TRUE] as $effectiveAt => $hasVat) {

			// Sans ConfigurationHistoryLib::create(), qui réécrit la configuration courante de la structure
			$eConfigurationHistory = new \structure\ConfigurationHistory([
				'structure' => $this->eStructure,
				'field' => 'hasVat',
				'value' => ['hasVat' => $hasVat],
				'effectiveAt' => $effectiveAt,
				'createdBy' => new \user\User(['id' => 1]),
			]);
			\structure\ConfigurationHistory::model()->insert($eConfigurationHistory);

		}

		$this->treat('zzVatRuleD', 2);

		$rules = [];

		$cOperation = \journal\Operation::model()
			->select(['id', 'date', 'vatRule'])
			->whereDescription('zzVatRuleD')
			->whereAccountLabel('LIKE', '701%')
			->getCollection();

		foreach($cOperation as $eOperation) {
			$rules[$eOperation['date']] = $eOperation['vatRule'];
		}

		ksort($rules);

		$this->assertEquals([
			'2026-03-10' => \journal\Operation::VAT_0,
			'2026-09-10' => \journal\Operation::VAT_STD_COLLECTED,
		], $rules);

	}

	/** Le cas qui décide de l'entrée dans le chiffre d'affaires déclaré. */
	public function testProductAccountIsCollected(): void {

		$this->assertEquals(\journal\Operation::VAT_STD_COLLECTED, $this->getVatRule('701'));

	}

	public function testChargeAccountIsDeductible(): void {

		$this->assertEquals(\journal\Operation::VAT_STD_DEDUCTIBLE, $this->getVatRule('601'));

	}

	/**
	 * Les cotisations personnelles de l'exploitant sont hors champ, comme le sous-compte d'un associé, qui
	 * suit la racine 646 du plan agricole sans que le plan de la structure le porte.
	 */
	public function testPersonalSocialChargeIsOutOfScope(): void {

		$this->assertEquals(\journal\Operation::VAT_HC, $this->getVatRule(\account\AccountSetting::PERSONAL_SOCIAL_CHARGE_CLASS));

		$eAccountAssociate = new \account\Account(['class' => '64610000', 'vatClass' => NULL]);

		$this->assertEquals(\journal\Operation::VAT_HC, \account\AccountLib::getVatRule($this->eStructure, $eAccountAssociate, $this->eFinancialYear, $this->eFinancialYear['startDate']));

	}

	/**
	 * Salaires, rémunération de l'exploitant et charges de sécurité sociale, mutuelle à part, sont hors champ
	 * comme 646, là où la classe 6 les rangeait en TVA déductible. Le numéro d'une structure (64111000) suit
	 * sa racine.
	 */
	public function testPayrollChargeIsOutOfScope(): void {

		foreach([\account\AccountSetting::EMPLOYEE_SALARY_CLASS, '6411', \account\AccountSetting::EMPLOYEE_SOCIAL_CHARGE_CLASS, '6451'] as $class) {
			$this->assertEquals(\journal\Operation::VAT_HC, $this->getVatRule($class), $class);
		}

		foreach(['64111000', '64400000', '64500000'] as $class) {

			$eAccount = new \account\Account(['class' => $class, 'vatClass' => NULL]);

			$this->assertEquals(\journal\Operation::VAT_HC, \account\AccountLib::getVatRule($this->eStructure, $eAccount, $this->eFinancialYear, $this->eFinancialYear['startDate']), $class);

		}

	}

	/** Une cotisation de mutuelle paie une assurance : exonérée comme 616, et non hors champ comme le reste du 645. */
	public function testMutualChargeIsExempt(): void {

		$this->assertEquals(\journal\Operation::VAT_0, $this->getVatRule(\account\AccountSetting::EMPLOYEE_MUTUAL_CHARGE_CLASS));

		$eAccount = new \account\Account(['class' => '64520000', 'vatClass' => NULL]);

		$this->assertEquals(\journal\Operation::VAT_0, \account\AccountLib::getVatRule($this->eStructure, $eAccount, $this->eFinancialYear, $this->eFinancialYear['startDate']));

	}

	/**
	 * Écritures d'inventaire, impôts, reclassements et répartitions de résultat sont hors champ, sous-comptes
	 * compris. Les taxes spécifiques (634) et les autres charges sociales (6471) restent déductibles, comme
	 * un achat (60611) : l'exclusion du 634 précède sa racine 63 dans la table.
	 */
	public function testNoOperationAccountIsOutOfScope(): void {

		$classes = [
			'603' => \journal\Operation::VAT_HC, '6031' => \journal\Operation::VAT_HC,
			'71' => \journal\Operation::VAT_HC, '712' => \journal\Operation::VAT_HC, '71300000' => \journal\Operation::VAT_HC,
			'68' => \journal\Operation::VAT_HC, '68112000' => \journal\Operation::VAT_HC,
			'78' => \journal\Operation::VAT_HC, '781' => \journal\Operation::VAT_HC,
			'79' => \journal\Operation::VAT_HC, '791' => \journal\Operation::VAT_HC,
			'63' => \journal\Operation::VAT_HC, '6311' => \journal\Operation::VAT_HC, '6352' => \journal\Operation::VAT_HC,
			'69' => \journal\Operation::VAT_HC, '695' => \journal\Operation::VAT_HC,
			'649' => \journal\Operation::VAT_HC, '6472' => \journal\Operation::VAT_HC,
			'654' => \journal\Operation::VAT_HC, '655' => \journal\Operation::VAT_HC, '656' => \journal\Operation::VAT_HC,
			'657' => \journal\Operation::VAT_HC, '666' => \journal\Operation::VAT_HC,
			'764' => \journal\Operation::VAT_0, '76400000' => \journal\Operation::VAT_0,
			'634' => \journal\Operation::VAT_STD_DEDUCTIBLE, '6341' => \journal\Operation::VAT_STD_DEDUCTIBLE,
			'6471' => \journal\Operation::VAT_STD_DEDUCTIBLE, '60611' => \journal\Operation::VAT_STD_DEDUCTIBLE,
		];

		foreach($classes as $class => $rule) {

			$eAccount = new \account\Account(['class' => (string)$class, 'vatClass' => NULL]);

			$this->assertEquals($rule, \account\AccountLib::getVatRule($this->eStructure, $eAccount, $this->eFinancialYear, $this->eFinancialYear['startDate']), (string)$class);

		}

	}

	/** Les lignes de TVA elles-mêmes sont filtrées sur vatRule par VatLib::getForCheck(). */
	public function testVatCollectedAccount(): void {

		$this->assertEquals(\journal\Operation::VAT_STD_COLLECTED, $this->getVatRule('44571'));

	}

	public function testVatDeductibleAccount(): void {

		$this->assertEquals(\journal\Operation::VAT_STD_DEDUCTIBLE, $this->getVatRule('44566'));

	}

	/**
	 * Capitaux, stocks et trésorerie ne sont jamais des opérations taxables : aucune règle ne leur est
	 * posée, pas même « hors champ » — ils ne relèvent pas du champ de la TVA.
	 */
	public function testCapitalAccountHasNoRule(): void {

		$this->assertEquals(NULL, $this->getVatRule('10'));

	}

	public function testStockAccountHasNoRule(): void {

		$this->assertEquals(NULL, $this->getVatRule('31'));

	}

	public function testFinancialAccountHasNoRule(): void {

		$this->assertEquals(NULL, $this->getVatRule('512'));

	}

	/** La classe 2 reste dans le champ : une acquisition d'immo porte sa TVA déductible (44562). */
	public function testAssetVatAccountKeepsRule(): void {

		$this->assertEquals(\journal\Operation::VAT_STD_DEDUCTIBLE, $this->getVatRule('44562'));

	}

	/** Compte inconnu au moment de l'import : rien à déduire, plutôt que de déduire faux. */
	public function testUnknownAccountHasNoRule(): void {

		$this->assertEquals(
			NULL,
			\account\AccountLib::getVatRule($this->eStructure, new \account\Account(), $this->eFinancialYear, $this->eFinancialYear['startDate'])
		);

	}

}
?>
