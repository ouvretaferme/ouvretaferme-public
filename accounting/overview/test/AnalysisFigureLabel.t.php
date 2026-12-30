<?php
namespace overview;

/**
 * Sur l'onglet Trésorerie des analyses, chaque compte garde sa carte et se distingue des autres : il porte le nom de sa
 * banque, sinon celui du plan, suivi de son numéro dès qu'il y a plusieurs comptes. La légende du graphique porte les
 * mêmes noms que les cartes.
 *
 * Ces noms sont saisis par les membres de la structure : écrits tels quels, ils exécutaient chez les autres membres le
 * script qu'un membre y avait mis.
 *
 * La lecture en base se joue sur F7, dans la transaction de la méthode.
 *
 * Lancement : dev/test package=overview file=AnalysisFigureLabel
 */
class AnalysisFigureLabelTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F7;

	public function testNamesAreEscaped(): void {

		$accounts = $this->fill(
			['512' => 1200.0, '514' => 50.0, '530' => 80.0],
			['514' => '<script>alert(2)</script>Chèques', '530' => 'Caisse & co'],
			[['<script>alert(1)</script>"Banque"', '512']]
		);

		$html = new AnalysisUi()->getTreasuryFigures($accounts, NULL);

		$this->assertFalse(str_contains($html, '<script>'), 'balise d\'un nom écrite telle quelle dans une carte');
		$this->assertTrue(str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'nom de la banque échappé absent');
		$this->assertTrue(str_contains($html, '&lt;script&gt;alert(2)&lt;/script&gt;Chèques'), 'libellé du plan échappé absent');
		$this->assertTrue(str_contains($html, 'Caisse &amp; co'), 'esperluette non échappée');

		$this->assertFalse(str_contains($this->getChart($accounts), '<script>'), 'balise d\'un nom écrite telle quelle dans la légende');
		$this->assertEquals('<script>alert(1)</script>"Banque" (512)', $this->readLegend($accounts)[0] ?? NULL, 'la légende garde le nom saisi entier');

	}

	public function testEachBankNamesItsAccount(): void {

		$this->assertNames(
			['Crédit du décor (5121)' => '1200', 'Livret du décor (51211)' => '345', 'Caisse du décor (531)' => '80'],
			$this->fill(
				['5121' => 1200.0, '51211' => 345.0, '531' => 80.0],
				['512' => 'Banques', '51211' => 'Banques Livret du décor', '531' => 'Caisse du décor'],
				// Le numéro d'une banque s'écrit avec ou sans ses zéros de remplissage
				[['Crédit du décor', '51210000'], ['Livret du décor', '51211'], ['Banque sans numéro', NULL]]
			),
			'le nom de chaque banque, et celui du plan pour la caisse'
		);

	}

	public function testAccountMissingFromThePlanTakesItsParent(): void {

		$this->assertNames(
			['Comptes en euros (51214)' => '1200', 'Banques (5122)' => '345', '541' => '7'],
			$this->fill(
				['51214' => 1200.0, '5122' => 345.0, '541' => 7.0],
				['51' => 'Établissements financiers', '512' => 'Banques', '5121' => 'Comptes en euros'],
				[]
			),
			'le libellé du parent le plus proche, ou le numéro seul sans aucun parent'
		);

	}

	public function testPlanNumberWrittenWithItsZeros(): void {

		$this->assertNames(
			['Banque du plan (5121)' => '1200', 'Caisse (53)' => '80'],
			$this->fill(
				['5121' => 1200.0, '53' => 80.0],
				['512' => 'Banques', '51210' => 'Banque du plan', '530' => 'Caisse'],
				[]
			),
			'un compte du plan se retrouve sous 51210 comme sous 5121'
		);

	}

	/** Un numéro repris l'année suivante sous un autre nom : l'exercice affiché garde le sien. */
	public function testPlanOfTheYearComesFirst(): void {

		$this->assertNames(
			['Compte courant (5121)' => '1200', 'Banques (5122)' => '345', 'Coffre (541)' => '7'],
			$this->fill(
				['5121' => 1200.0, '5122' => 345.0, '541' => 7.0],
				['512' => 'Banques', '5121' => 'Compte courant'],
				[],
				['51210' => 'Nouveau compte', '5122' => 'Livret ouvert depuis', '541' => 'Coffre']
			),
			'le plan de l\'exercice d\'abord, celui du dernier exercice à défaut'
		);

		$this->assertEquals(1, $this->countLastPlanReads(['5121' => 1200.0, '541' => 7.0]), 'un compte absent du plan de l\'exercice : le dernier plan est lu');
		$this->assertEquals(0, $this->countLastPlanReads(['5121' => 1200.0, '5122' => 345.0]), 'chaque compte nommé par le plan de l\'exercice : le dernier plan n\'est pas lu');

	}

	public function testSharedNumberKeepsThePlanName(): void {

		$this->assertNames(
			['Banques (512)' => '1200', 'Livret du décor (51211)' => '345'],
			$this->fill(
				['512' => 1200.0, '51211' => 345.0],
				['512' => 'Banques'],
				[['Crédit du décor', '512'], ['Épargne du décor', '51200000'], ['Livret du décor', '51211']]
			),
			'le solde commun à deux banques n\'en nomme aucune'
		);

	}

	public function testSingleAccountKeepsItsNameAlone(): void {

		$this->assertEquals(
			['Crédit du décor' => '1200'],
			$this->readFigures($this->fill(['512' => 1200.0], ['512' => 'Banques'], [['Crédit du décor', '512']])),
			'une banque seule, sans numéro ni total'
		);

		$this->assertEquals(
			['Caisse du décor' => '80'],
			$this->readFigures($this->fill(['531' => 80.0], ['531' => 'Caisse du décor'], [['Crédit du décor', '512']])),
			'une caisse seule, sans numéro ni total'
		);

	}

	/**
	 * Un compte courant et un livret nommés pareil : la carte du second remplaçait celle du premier, et le total ne se
	 * retrouvait plus dans les cartes.
	 */
	public function testAccountsOfTheSameNameKeepTheirCard(): void {

		$this->assertNames(
			['Banque du décor (5121)' => '1200', 'Banque du décor (5122)' => '345', 'Trésorerie totale (532)' => '7'],
			$this->fill(
				['5121' => 1200.0, '5122' => 345.0, '532' => 7.0],
				['5122' => 'Banque du décor', '532' => 'Trésorerie totale'],
				[['Banque du décor', '5121']]
			),
			'une carte par compte, puis le total'
		);

	}

	/** Le plan de l'exercice et les banques lus en base, comme la page les demande. */
	public function testAccountsAreReadFromTheStructure(): void {

		$eFinancialYear = $this->findFinancialYearByYear('2026');

		if($this->assertDecorPresent($eFinancialYear->notEmpty() and $this->findFinancialYearByYear('2027')->notEmpty(), 'F7 tient les exercices 2026 et 2027') === FALSE) {
			return;
		}

		foreach(AnalysisLib::TREASURY_ACCOUNTS as $class) {
			\journal\Operation::model()->whereFinancialYear($eFinancialYear)->whereAccountLabel('LIKE', $class.'%')->delete();
			\account\Account::model()->whereClass('LIKE', $class.'%')->delete();
		}

		\bank\BankAccount::model()->all()->delete();

		// Sans `build()` ni les Lib : le formulaire refuse une banque sur un numéro que le plan ne porte pas, ce qu'une
		// structure d'avant cette règle garde, et le cas ne regarde que la lecture
		$eFinancialYearLast = $this->findFinancialYearByYear('2027');

		foreach([
			['512', 'Banques', $eFinancialYear],
			['51230', 'Livret du plan', $eFinancialYear],
			['51230000', 'Livret renommé', $eFinancialYearLast],
			['541', 'Coffre ouvert depuis', $eFinancialYearLast],
		] as [$class, $description, $eFinancialYearPlan]) {

			$eAccount = new \account\Account([
				'class' => $class,
				'description' => $description,
				'financialYear' => $eFinancialYearPlan,
				'createdBy' => new \user\User(['id' => 1]),
			]);

			\account\Account::model()->insert($eAccount);

		}

		foreach([
			['Crédit du décor', '5121', \bank\BankAccount::ACTIVE],
			['Ancienne banque du décor', '5122', \bank\BankAccount::INACTIVE],
		] as [$description, $accountNumber, $status]) {
			$eBankAccount = new \bank\BankAccount(['description' => $description, 'accountNumber' => $accountNumber, 'status' => $status]);
			\bank\BankAccount::model()->insert($eBankAccount);
		}

		foreach(['51210000' => 400.0, '51220000' => 300.0, '51230000' => 200.0, '51240000' => 100.0, '54100000' => 50.0] as $accountLabel => $amount) {

			$eOperation = new \journal\Operation([
				'accountNumber' => '512',
				'accountLabel' => (string)$accountLabel,
				'date' => $eFinancialYear['startDate'],
				'occurredAt' => $eFinancialYear['startDate'],
				'description' => 'Solde du décor',
				'amount' => $amount,
				'type' => \journal\Operation::DEBIT,
				'financialYear' => $eFinancialYear,
				'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
			]);

			\journal\Operation::model()->insert($eOperation);

		}

		\account\AccountLib::emptyCache($this->eStructure, $eFinancialYear);
		\account\AccountLib::emptyCache($this->eStructure, $eFinancialYearLast);

		$this->assertNames(
			['Crédit du décor (5121)' => '400', 'Ancienne banque du décor (5122)' => '300', 'Livret du plan (5123)' => '200', 'Banques (5124)' => '100', 'Coffre ouvert depuis (541)' => '50'],
			AnalysisLib::getTreasuryAccounts($eFinancialYear),
			'la banque active, la banque désactivée, le compte du plan, le parent, et le dernier plan à défaut'
		);

	}

	/** @param array<string, float> $balances Le solde de chaque compte, dans un exercice dont le plan ne tient que le 512 */
	private function countLastPlanReads(array $balances): int {

		$reads = 0;

		AnalysisLib::fillTreasuryAccounts(
			array_map(fn(float $balance) => ['balance' => $balance, 'months' => [$balance]], $balances),
			new \Collection(['512' => new \account\Account(['id' => 1, 'class' => '512', 'description' => 'Banques'])]),
			function() use(&$reads) {
				$reads++;
				return new \Collection();
			},
			new \Collection()
		);

		return $reads;

	}

	/**
	 * @param array<string, float> $balances Le solde de chaque compte, par numéro sans zéros de remplissage
	 * @param array<string, string> $plan Le libellé de chaque compte du plan de l'exercice, par numéro
	 * @param list<array{string, ?string}> $banks Le nom et le numéro de chaque banque
	 * @param array<string, string> $planLast Le plan du dernier exercice
	 */
	private function fill(array $balances, array $plan, array $banks, array $planLast = []): array {

		$getPlan = function(array $plan): \Collection {

			$cAccount = new \Collection();

			foreach($plan as $class => $description) {
				$cAccount[$class] = new \account\Account(['id' => $cAccount->count() + 1, 'class' => (string)$class, 'description' => $description]);
			}

			return $cAccount;

		};

		$cBankAccount = new \Collection();

		foreach($banks as [$description, $accountNumber]) {
			$cBankAccount[] = new \bank\BankAccount(['id' => $cBankAccount->count() + 1, 'description' => $description, 'accountNumber' => $accountNumber]);
		}

		return AnalysisLib::fillTreasuryAccounts(
			array_map(fn(float $balance) => ['balance' => $balance, 'months' => [$balance]], $balances),
			$getPlan($plan),
			fn() => $getPlan($planLast),
			$cBankAccount
		);

	}

	/** Une carte par nom attendu, puis le total des soldes, et les mêmes noms dans la légende du graphique. */
	private function assertNames(array $expected, array $accounts, string $message): void {

		$this->assertEquals($expected + ['Trésorerie totale' => (string)array_sum($expected)], $this->readFigures($accounts), $message);
		$this->assertEquals(array_map(strval(...), array_keys($expected)), $this->readLegend($accounts), $message.' (légende du graphique)');

	}

	/** Le montant de chaque carte sous son libellé, chiffres seuls. */
	private function readFigures(array $accounts): array {

		preg_match_all('/<div class="util-figure-value">(.*?)<\/div><div class="util-figure-label">(.*?)<\/div>/s', new AnalysisUi()->getTreasuryFigures($accounts, NULL), $matches);

		return array_combine(
			array_map(html_entity_decode(...), $matches[2]),
			array_map(fn(string $value) => preg_replace('/[^0-9]/', '', html_entity_decode(strip_tags($value))), $matches[1])
		);

	}

	private function readLegend(array $accounts): array {

		preg_match_all('/"label":("(?:[^"\\\\]|\\\\.)*")/', html_entity_decode($this->getChart($accounts), ENT_QUOTES), $matches);

		return array_map(json_decode(...), $matches[1]);

	}

	private function getChart(array $accounts): string {

		return new AnalysisUi()->getTreasuryCharts($accounts, NULL, [['period' => '2026-01', 'in' => 1632.0, 'out' => 0.0, 'balance' => 1632.0]], [], new \financialYear\FinancialYear(), new \financialYear\FinancialYear());

	}

}
?>
