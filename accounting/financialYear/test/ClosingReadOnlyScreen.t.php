<?php
namespace financialYear;

/**
 * Les points de la clôture qui passent une écriture ne demandent un geste que si l'exercice l'accepte
 * (`FinancialYear::acceptCheck()`). Terminé et ouvert, l'écran a ses cases et son bouton, et dit quoi en faire. Clos,
 * il garde le constat et ne demande plus rien.
 *
 * Les points sont composés en mémoire, sur l'exercice 2026 de F1 lu en base et jamais réécrit : ils portent ce que
 * `ClosingLib` donne à l'écran quand une pièce est apparue, ou quand un montant a changé, après le passage des
 * écritures. L'exercice y est tenu en comptabilité : au livre des recettes, aucun de ces points ne se coche.
 *
 * Lancement : dev/test package=financialYear file=ClosingReadOnlyScreen
 */
class ClosingReadOnlyScreenTest extends \account\AccountingTest {

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2027-01-15 10:00:00');

		\user\ConnectionLib::setOnline(\user\User::model()->select(\user\User::getSelection())->whereEmail(\structure\FixtureLib::AUTHOR)->get());
		\structure\Structure::setConnected(\structure\StructureLib::getById(static::STRUCTURE));

	}

	public function testNewCandidateAsksOnlyWhereItCanBeChecked(): void {

		foreach([
			[new ClosingAccrualUi(), 'Cochez-la si elle doit être constatée, puis reprenez les écritures.'],
			[new ClosingDeferralUi(), 'Cochez-la si elle doit être reportée, puis reprenez les écritures.'],
		] as [$ui, $request]) {
			$this->assertChange($ui, ['newCandidates' => 1], 'Une pièce est apparue depuis le passage des écritures.', $request);
		}

	}

	public function testDivergingTotalAsksOnlyWhereItCanBeWrittenAgain(): void {

		$this->assertChange(new ClosingAccrualUi(), ['isDiverging' => TRUE], 'Le total ne correspond plus aux écritures passées.', 'Reprenez les écritures pour les mettre à jour.');

	}

	/** Les ventes en 701 ne se répartissent que là où le tableau de répartition paraît. */
	public function testSalesAreDistributedOnlyOnScreen(): void {

		$balances = ['70100000' => ['accountLabel' => '70100000', 'description' => 'Ventes de produits finis', 'amount' => 1000.00, 'current' => 1000.00]];
		$targets = ['70110000' => ['accountLabel' => '70110000', 'description' => 'Vente de produits végétaux', 'eAccount' => new \account\Account(['class' => '7011'])]];

		foreach([
			'ouvert' => [FinancialYear::OPEN, $targets, TRUE],
			'ouvert, sans compte de répartition au plan' => [FinancialYear::OPEN, [], FALSE],
			'clos' => [FinancialYear::CLOSE, $targets, FALSE],
		] as $label => [$status, $saleTargets, $isDistributed]) {

			$check = [
				'key' => ReconciliationLib::CHECK_SALE_BREAKDOWN,
				'saleBalances' => $balances,
				'saleTargets' => $saleTargets,
				'cOperationWritten' => new \Collection(),
				'isWritten' => FALSE,
			] + ClosingSaleBreakdownLib::getEntryData($balances, $saleTargets, [], new \Collection());

			$html = new ClosingSaleBreakdownUi()->closeCheckDetail($this->eStructure, $this->getFinancialYear($status), $check);

			$this->assertEquals(
				[TRUE, $isDistributed, $isDistributed],
				[str_contains($html, 'vos ventes en compte 701 n\'y sont pas reportées.'), str_contains($html, 'Répartissez-les entre ces comptes.'), str_contains($html, 'data-sale-breakdown')],
				$label.' : le constat, la demande de répartir, les champs qui répartissent'
			);

		}

	}

	/** Le constat aux deux états de l'exercice, la demande avec le bouton qui la satisfait. */
	private function assertChange(ClosingSelectionUi $ui, array $change, string $finding, string $request): void {

		$check = $change + [
			'isWritten' => TRUE,
			'entry' => [],
			'newCandidates' => 0,
			'isDiverging' => FALSE,
			'writtenHash' => 'décor',
			'eJournalCode' => new \journal\JournalCode(),
			'cOperationWritten' => new \Collection([
				new \journal\Operation([
					'createdAt' => '2027-01-10 10:00:00',
					'date' => '2026-12-31',
					'journalCode' => new \journal\JournalCode(['code' => 'EXT']),
					'accountLabel' => '40810000',
					'thirdParty' => new \thirdParty\ThirdParty(),
					'description' => 'Écriture du décor',
					'type' => \journal\Operation::CREDIT,
					'amount' => 120.00,
				]),
			]),
		];

		foreach([FinancialYear::OPEN => TRUE, FinancialYear::CLOSE => FALSE] as $status => $isEditable) {

			$html = $ui->entryForClosing($this->eStructure, $this->getFinancialYear($status), $check);

			$this->assertEquals(
				[TRUE, $isEditable, $isEditable],
				[str_contains($html, $finding), str_contains($html, $request), str_contains($html, '<button')],
				$ui::class.', '.$status.' : le constat, la demande, le bouton'
			);

		}

	}

	private function getFinancialYear(string $status): FinancialYear {

		$eFinancialYear = new FinancialYear($this->financialYearByYear('2026')->getArrayCopy());
		$eFinancialYear['status'] = $status;
		$eFinancialYear['accountingMode'] = FinancialYear::ACCOUNTING;

		return $eFinancialYear;

	}

}
?>
