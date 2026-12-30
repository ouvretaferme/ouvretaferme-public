<?php
namespace cash;

/**
 * Ce que la page d'un cahier dit de chaque mois (planche validée le 2026-12-07) :
 * - le chiffre d'une case de la frise, brouillard, import et file du mois, chaque ligne une fois (`fillMonthsRemaining()`) ;
 * - ce que la validation emporte avec le mois, ou la fin de l'exercice qui l'arrête (`getClosingScope()`) ;
 * - le mois qu'ouvre la flèche d'une année (`getYearMonth()`) ;
 * - les lignes de la file qui demandent un geste et celles qui attendent (`TodoLib::countByGesture()`).
 *
 * Le régime de la structure ne change aucune de ces données, qui ne lisent ni compte ni TVA : pas de boucle sur les
 * régimes. Les mois sont écrits à la main, à la forme de `CashLib::getMonthsByRegister()` : aucune base.
 *
 * Lancement : dev/test package=cash file=CashPageMonth
 */
class CashPageMonthTest extends \Test {

	private function getMonth(string $month, int $draft, int $import, bool $closed = FALSE, bool $closable = TRUE): array {

		return [
			'month' => $month,
			'count' => $draft,
			'draft' => $draft,
			'import' => $import,
			'closed' => $closed,
			'isClosable' => $closable,
		];

	}

	/**
	 * (a) Octobre du cahier n°1 de la structure 7 dit 15 : 13 au brouillard, 2 à importer. La file compte dans son mois
	 * seul ; une ligne d'un mois que le cahier ne porte pas n'a pas de case.
	 */
	public function testTheCaseCountsEachLineOnce(): void {

		$monthsData = [
			'2026-11' => $this->getMonth('2026-11', 0, 9),
			'2026-10' => $this->getMonth('2026-10', 13, 2),
			'2026-09' => $this->getMonth('2026-09', 0, 0, closed: TRUE),
		];

		CashLib::fillMonthsRemaining($monthsData, ['2026-10' => 3, '2026-08' => 1]);

		$this->assertEquals(18, $monthsData['2026-10']['remaining'], 'octobre compte son brouillard, son import et sa file');
		$this->assertEquals(9, $monthsData['2026-11']['remaining'], 'novembre ne reprend pas ce qui attend en octobre');
		$this->assertEquals(0, $monthsData['2026-09']['todo'], 'un mois sans ligne de la file en compte zéro');
		$this->assertFalse(array_key_exists('2026-08', $monthsData), 'une ligne d\'août, avant la vie du cahier, ne crée pas de mois');

	}

	/**
	 * (b) Novembre emporte octobre quand le cahier est validé au 30 septembre ; une plage peut changer d'année ; la fin de
	 * l'exercice arrête la validation avant la fin du mois.
	 */
	public function testWhatTheValidationCarries(): void {

		$monthsData = [
			'2026-11' => $this->getMonth('2026-11', 133, 0),
			'2026-10' => $this->getMonth('2026-10', 214, 0),
			'2026-09' => $this->getMonth('2026-09', 0, 0, closed: TRUE),
		];

		$scope = CashLib::getClosingScope(new Register(['closedAt' => '2026-09-30']), $monthsData, '2026-11', '2026-11-30');
		$this->assertEquals(['from' => '2026-10', 'to' => '2026-10', 'financialYear' => FALSE], $scope, 'novembre emporte octobre');

		$scope = CashLib::getClosingScope(new Register(['closedAt' => '2026-10-31']), $monthsData, '2026-11', '2026-11-30');
		$this->assertEquals(['from' => NULL, 'to' => NULL, 'financialYear' => FALSE], $scope, 'novembre seul');

		$scope = CashLib::getClosingScope(new Register(['closedAt' => '2025-08-31']), $monthsData, '2026-11', '2026-11-30');
		$this->assertEquals(['from' => '2025-09', 'to' => '2026-10', 'financialYear' => FALSE], $scope, 'la plage change d\'année');

		$scope = CashLib::getClosingScope(new Register(['closedAt' => '2026-08-31']), $monthsData, '2026-11', '2026-09-30');
		$this->assertEquals(['from' => NULL, 'to' => NULL, 'financialYear' => TRUE], $scope, 'l\'exercice qui finit le 30 septembre arrête la validation');

	}

	/**
	 * (c) La flèche d'une année ouvre son mois le plus récent du cahier, et reste éteinte sur une année sans mois.
	 */
	public function testTheYearArrowsOpenAMonth(): void {

		$monthsData = [
			'2026-02' => $this->getMonth('2026-02', 1, 0),
			'2026-01' => $this->getMonth('2026-01', 1, 0),
			'2025-12' => $this->getMonth('2025-12', 1, 0),
			'2025-11' => $this->getMonth('2025-11', 1, 0),
		];

		$this->assertEquals('2025-12', CashLib::getYearMonth($monthsData, 2025), '2025 s\'ouvre sur décembre');
		$this->assertEquals('2026-02', CashLib::getYearMonth($monthsData, 2026), '2026 s\'ouvre sur son dernier mois');
		$this->assertEquals(NULL, CashLib::getYearMonth($monthsData, 2024), 'une année sans mois n\'a pas de flèche');

	}

	/**
	 * La tête du cahier sépare les lignes qui demandent un geste de celles qui attendent, chacune comptée une fois. Un versement daté
	 * d'au plus `CashSetting::PAYOUT_BANK_DAYS` jours attend son mouvement bancaire, le jour de la borne compris ; la
	 * veille, il se rattache.
	 */
	public function testEachLineHasItsGesture(): void {

		$this->setClock('2026-11-10 12:00:00');

		$lines = [
			['2026-11-02 10:00:00', new Transaction(), TodoLib::GROUP_CONFIRM],
			['2026-11-02 11:00:00', new Transaction(), TodoLib::GROUP_SALE],
			['2026-11-03 10:00:00', new Transaction(), TodoLib::GROUP_CREDIT_NOTE],
			['2026-11-04 10:00:00', new Transaction(), TodoLib::GROUP_ATTACH],
			['2026-11-04 11:00:00', new Transaction(), TodoLib::GROUP_TAKEN],
			['2026-11-05 10:00:00', new Transaction(), TodoLib::GROUP_ENTER],
			['2026-11-06', new \payment\Payment(['isGroup' => TRUE]), TodoLib::GROUP_TRANSACTIONS],
			['2026-11-06', new \payment\Payment(['isGroup' => FALSE]), TodoLib::GROUP_PAYMENT],
			['2026-11-06', new \payment\Payment(['isGroup' => FALSE]), TodoLib::GROUP_IGNORE],
			['2026-12-01', new \bank\Cashflow(), TodoLib::GROUP_WAIT],
		];

		$this->assertEquals(TodoLib::GROUPS, array_values(array_intersect(TodoLib::GROUPS, array_column($lines, 2))), 'le contrôle du contrôle : une ligne de chaque groupe');
		$this->assertEquals([TodoLib::HANDLE => 9, TodoLib::WAIT => 1], TodoLib::countByGesture($lines), 'neuf à traiter, une en attente');
		$this->assertEquals([TodoLib::HANDLE => 7, TodoLib::WAIT => 1], TodoLib::countByGesture(TodoLib::getHolding($lines)), 'la vente à corriger et celle à écarter ne retiennent pas la validation, celle que des transactions paient si');
		$this->assertEquals(['2026-11' => 9, '2026-12' => 1], TodoLib::countByMonth($lines), 'chaque ligne dans le mois de sa date');

		$payout = fn(string $date) => new Transaction(['source' => Transaction::BANK_CASHFLOW, 'type' => Transaction::DEBIT, 'date' => $date, 'cCashflowPayout' => new \Collection(), 'cCashflowTaken' => new \Collection()]);

		$this->assertEquals([FALSE, TRUE], [$payout('2026-11-04 10:00:00')->isPayoutAwaited(), $payout('2026-11-05 08:00:00')->isPayoutAwaited()], 'le versement du 5 attend encore la banque, celui du 4 ne l\'attend plus');

	}

}
?>
