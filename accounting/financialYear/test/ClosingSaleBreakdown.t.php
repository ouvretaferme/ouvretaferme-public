<?php
namespace financialYear;

/**
 * La ventilation des ventes de produits finis (correctif 701) : la règle de refus d'un compte de
 * vente, et le point de clôture qui répartit ce qui est passé en 701 entre 7011 et 7014.
 *
 * Aucune base : la balance, le groupe passé et le plan arrivent en argument, comme `getChecksData()`
 * les donne au point.
 *
 * Lancement : dev/test package=financialYear file=ClosingSaleBreakdown
 */
class ClosingSaleBreakdownTest extends \Test {

	/** 701 et ses subdivisions hors 7011 à 7014 sont refusés comme compte de vente, sur six comme sur huit chiffres. */
	public function testRefusedAccounts(): void {

		foreach(['701', '70100000', '701001', '70100100', '7015', '70150000', '7010'] as $class) {
			$this->assertTrue(\account\SaleBreakdownLib::isRefused($class), $class.' est refusé');
		}

		foreach(['7011', '70110000', '701101', '7014', '70140000', '706', '70600000', '', NULL] as $class) {
			$this->assertFalse(\account\SaleBreakdownLib::isRefused($class), var_export($class, TRUE).' est accepté');
		}

	}

	/** La règle ne vaut qu'au plan agricole et au réel ; au journal, seul 701 lui-même est refusé. */
	public function testRequiredByPlanAndRegime(): void {

		$cases = [
			[FinancialYear::AGRICULTURAL, FinancialYear::BA_REEL_SIMPLIFIE, TRUE],
			[FinancialYear::AGRICULTURAL, FinancialYear::BA_REEL_NORMAL, TRUE],
			[FinancialYear::AGRICULTURAL, FinancialYear::MICRO_BA, FALSE],
			[FinancialYear::GENERAL, FinancialYear::BA_REEL_SIMPLIFIE, FALSE],
		];

		foreach($cases as [$plan, $taxSystem, $expected]) {

			$eFinancialYear = new FinancialYear(['id' => 1, 'plan' => $plan, 'taxSystem' => $taxSystem]);

			$this->assertEquals($expected, \account\SaleBreakdownLib::isRequired($eFinancialYear), $plan.' / '.$taxSystem);
			$this->assertEquals($expected, \account\SaleBreakdownLib::isRefusedForJournal($eFinancialYear, '701'), $plan.' / '.$taxSystem.' : 701 au journal');
			$this->assertFalse(\account\SaleBreakdownLib::isRefusedForJournal($eFinancialYear, '701001'), $plan.' / '.$taxSystem.' : une subdivision reste libre au journal');

		}

		$this->assertFalse(\account\SaleBreakdownLib::isRequired(new FinancialYear()), 'sans exercice, rien n\'est exigé');

	}

	/** Les soldes à ventiler : 701 et ses subdivisions non ventilées, jamais 7011 à 7014. */
	public function testBalances(): void {

		$balances = ClosingSaleBreakdownLib::getBalances($this->trialBalance(), new \Collection(), $this->plan());

		$this->assertEquals(['70100000', '70100100'], array_map(strval(...), array_keys($balances)), 'les deux comptes non ventilés');
		$this->assertEquals([3700.30, 885.99], array_column($balances, 'amount'), 'leur solde créditeur, signé comme une vente');
		$this->assertEquals('701', $balances['70100000']['eAccount']['class'], 'le compte du plan retrouvé par son numéro');

	}

	/** Les comptes de destination : 7011 à 7014 et leurs subdivisions, sur leur numéro complet. */
	public function testTargets(): void {

		$targets = ClosingSaleBreakdownLib::getTargets($this->plan());

		$this->assertEquals(['70110000', '70110100', '70120000', '70130000', '70140000'], array_map(strval(...), array_keys($targets)), 'les numéros complets, clés entières comme PHP les convertit');

	}

	/** Un montant posté hors des comptes proposés n'entre pas ; la virgule décimale est lue. */
	public function testPostedAmounts(): void {

		$targets = ClosingSaleBreakdownLib::getTargets($this->plan());

		$amounts = ClosingSaleBreakdownLib::getPostedAmounts($targets, [
			'70120000' => '1250',
			'70130000' => '3336,29',
			'70140000' => '',
			'70600000' => '100',
			'70110000' => ['1'],
		]);

		$this->assertEquals(['70120000' => 1250.00, '70130000' => 3336.29], $amounts);

	}

	/** Tant que tout n'est pas réparti, aucune écriture ; réparti, les sources au débit, les destinations au crédit. */
	public function testEntryOnlyWhenFullyDistributed(): void {

		$balances = ClosingSaleBreakdownLib::getBalances($this->trialBalance(), new \Collection(), $this->plan());
		$targets = ClosingSaleBreakdownLib::getTargets($this->plan());

		$partial = ClosingSaleBreakdownLib::getEntryData($balances, $targets, ['70120000' => 1250.00], new \Collection());

		$this->assertEquals([4586.29, 3336.29, []], [$partial['total'], $partial['remaining'], $partial['entry']], 'une répartition partielle ne donne pas d\'écriture');

		$full = ClosingSaleBreakdownLib::getEntryData($balances, $targets, ['70120000' => 1250.00, '70130000' => 3336.29], new \Collection());

		$this->assertEquals(0.0, $full['remaining'], 'rien ne reste');
		$this->assertEquals([
			['70100000', \journal\Operation::DEBIT, 3700.30],
			['70100100', \journal\Operation::DEBIT, 885.99],
			['70120000', \journal\Operation::CREDIT, 1250.00],
			['70130000', \journal\Operation::CREDIT, 3336.29],
		], array_map(fn($line) => [$line['accountLabel'], $line['type'], $line['amount']], $full['entry']), 'le reclassement complet');
		$this->assertFalse($full['isDiverging'], 'sans groupe, rien ne diverge');

	}

	/**
	 * Un retour qui dépasse les ventes (PCG, art. 1214-41) laisse un compte débiteur, ventilé puis relu dans l'autre sens.
	 * Chaque cas pose la balance d'avant, passe l'écriture que le point donne, puis relit le point deux fois : les mêmes
	 * montants à ventiler, la même répartition, et plus rien à passer.
	 */
	public function testReadBackSignedAmounts(): void {

		$targets = ClosingSaleBreakdownLib::getTargets($this->plan());

		foreach([
			'un compte débiteur seul' => [
				['70100000' => -100.00],
				['70120000' => -100.00],
				[['70100000', \journal\Operation::CREDIT, 100.00], ['70120000', \journal\Operation::DEBIT, 100.00]],
			],
			'un débiteur et un créditeur' => [
				['70100000' => 300.50, '70100100' => -100.25],
				['70120000' => 200.25],
				[['70100000', \journal\Operation::DEBIT, 300.50], ['70100100', \journal\Operation::CREDIT, 100.25], ['70120000', \journal\Operation::CREDIT, 200.25]],
			],
			'une part négative parmi des positives' => [
				['70100000' => 300.00],
				['70120000' => 350.00, '70130000' => -50.00],
				[['70100000', \journal\Operation::DEBIT, 300.00], ['70120000', \journal\Operation::CREDIT, 350.00], ['70130000', \journal\Operation::DEBIT, 50.00]],
			],
		] as $label => [$initial, $amounts, $expected]) {

			$trialBalance = [];

			foreach($initial as $accountLabel => $amount) {
				$trialBalance[$accountLabel] = ['accountLabel' => 'Ventes', 'debit' => max(0.0, -$amount), 'credit' => max(0.0, $amount)];
			}

			$balances = ClosingSaleBreakdownLib::getBalances($trialBalance, new \Collection(), $this->plan());
			$data = ClosingSaleBreakdownLib::getEntryData($balances, $targets, $amounts, new \Collection());

			$this->assertEquals($expected, array_map(fn(array $line) => [$line['accountLabel'], $line['type'], $line['amount']], $data['entry']), $label.' : l\'écriture');

			$cOperationWritten = new \Collection(array_map(fn(array $line) => $this->operation(...$line), $expected));

			foreach($expected as [$accountLabel, $type, $amount]) {
				$trialBalance[$accountLabel] ??= ['accountLabel' => 'Ventes', 'debit' => 0.0, 'credit' => 0.0];
				$trialBalance[$accountLabel][$type === \journal\Operation::DEBIT ? 'debit' : 'credit'] += $amount;
			}

			foreach(['relu', 'relu une seconde fois'] as $read) {

				$balances = ClosingSaleBreakdownLib::getBalances($trialBalance, $cOperationWritten, $this->plan());
				$written = ClosingSaleBreakdownLib::getWrittenAmounts($targets, $cOperationWritten);
				$data = ClosingSaleBreakdownLib::getEntryData($balances, $targets, $written, $cOperationWritten);

				$this->assertEquals(array_values($initial), array_column($balances, 'amount'), $label.', '.$read.' : ce qui était à ventiler');
				$this->assertEquals($amounts, $written, $label.', '.$read.' : la répartition');
				$this->assertEquals([0.0, FALSE], [$data['remaining'], $data['isDiverging']], $label.', '.$read.' : plus rien à répartir, et le groupe est à jour');

			}

		}

	}

	/**
	 * Le groupe passé est la mémoire de la répartition : ses crédits se relisent comme montants, et ses
	 * débits rajoutés au solde du moment redonnent ce qui était à ventiler.
	 */
	public function testReadBackFromWrittenGroup(): void {

		$cOperationWritten = new \Collection([
			$this->operation('70100000', \journal\Operation::DEBIT, 3700.30),
			$this->operation('70100100', \journal\Operation::DEBIT, 885.99),
			$this->operation('70120000', \journal\Operation::CREDIT, 1250.00),
			$this->operation('70130000', \journal\Operation::CREDIT, 3336.29),
		]);

		$trialBalance = [
			'70100000' => ['accountLabel' => 'Ventes de produits finis', 'debit' => 3700.30, 'credit' => 3700.30],
			'70100100' => ['accountLabel' => 'Vente produits resto', 'debit' => 885.99, 'credit' => 885.99],
			'70120000' => ['accountLabel' => 'Vente de produits animaux', 'debit' => 0.0, 'credit' => 1250.00],
		];

		$balances = ClosingSaleBreakdownLib::getBalances($trialBalance, $cOperationWritten, $this->plan());
		$targets = ClosingSaleBreakdownLib::getTargets($this->plan());
		$amounts = ClosingSaleBreakdownLib::getWrittenAmounts($targets, $cOperationWritten);

		$this->assertEquals([3700.30, 885.99], array_column($balances, 'amount'), 'ce qui était à ventiler, reconstitué');
		$this->assertEquals(['70120000' => 1250.00, '70130000' => 3336.29], $amounts, 'la répartition relue');

		$data = ClosingSaleBreakdownLib::getEntryData($balances, $targets, $amounts, $cOperationWritten);

		$this->assertFalse($data['isDiverging'], 'le groupe est à jour');

		// Une vente passée en 701 après le reclassement
		$trialBalance['70100000']['credit'] += 100.00;

		$balances = ClosingSaleBreakdownLib::getBalances($trialBalance, $cOperationWritten, $this->plan());
		$data = ClosingSaleBreakdownLib::getEntryData($balances, $targets, $amounts, $cOperationWritten);

		$this->assertEquals([4686.29, 100.00, TRUE], [$data['total'], $data['remaining'], $data['isDiverging']], 'la vente arrivée après rouvre le point');

	}

	private function plan(): \Collection {

		$cAccount = new \Collection();

		foreach([
			'701' => 'Ventes de produits finis',
			'7011' => 'Vente de produits végétaux',
			'701101' => 'Légumes',
			'7012' => 'Vente de produits animaux',
			'7013' => 'Vente de produits transformés',
			'7014' => 'Vente d\'animaux',
			'706' => 'Prestations de services',
		] as $class => $description) {
			$cAccount[$class] = new \account\Account(['id' => (int)$class, 'class' => (string)$class, 'description' => $description]);
		}

		return $cAccount;

	}

	private function trialBalance(): array {

		return [
			'70100000' => ['accountLabel' => 'Ventes de produits finis', 'debit' => 0.0, 'credit' => 3700.30],
			'70100100' => ['accountLabel' => 'Vente produits resto', 'debit' => 0.0, 'credit' => 885.99],
			'70110000' => ['accountLabel' => 'Vente de produits végétaux', 'debit' => 0.0, 'credit' => 12000.00],
		];

	}

	private function operation(string $accountLabel, string $type, float $amount): \journal\Operation {

		return new \journal\Operation(['accountLabel' => $accountLabel, 'type' => $type, 'amount' => $amount]);

	}

}
?>
