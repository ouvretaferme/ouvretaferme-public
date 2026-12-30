<?php
namespace financialYear;

/**
 * Les comptes par étape de ClosingLib::summarizeChecks() quand un point à vérifier est coché : il ne se
 * compte plus à vérifier, et son étape peut être faite. Tout se joue en mémoire, sans base.
 *
 * Contre-épreuve : le `if($isVerified and …)` retiré de summarizeChecks(), testCheckedWatch() et
 * testMixed() rougissent (1 à vérifier au lieu de 0, 2 au lieu de 1) ; `or $hasVerified` retiré de
 * FinancialYearUi::closeVerdict(), testVerdictTitle() rougit. Le `acceptReClose()` retiré de getVerdictReady(),
 * testVerdictNamesTheGestureOfThePage() rougit.
 *
 * Lancement : dev/test package=financialYear file=ClosingVerifiedCount
 */
class ClosingVerifiedCountTest extends \Test {

	public function init(): void {

		// acceptReClose() demande si la structure est une structure de test
		\structure\Structure::setConnected(new \structure\Structure(['id' => 1, 'type' => \structure\Structure::PRODUCER, 'producerType' => NULL]));

	}

	private function financialYear(?string $closeDate = NULL, string $accountingMode = FinancialYear::ACCOUNTING): FinancialYear {

		return new FinancialYear(['id' => 1, 'status' => FinancialYear::OPEN, 'closeDate' => $closeDate, 'accountingMode' => $accountingMode]);

	}

	private function check(string $status, bool $isChecked = FALSE, bool $isChanged = FALSE, string $phase = ClosingLib::PHASE_ENTRY): array {

		return [
			'key' => 'document',
			'phase' => $phase,
			'status' => $status,
			'weight' => 1,
			'checked' => $isChecked ? new Check() : NULL,
			'checkedChanged' => $isChanged,
		];

	}

	/** Les comptes qui décident du titre d'une étape, et de ce qu'elle est faite ou non. */
	private function counts(array $summary, string $phase = ClosingLib::PHASE_ENTRY): array {

		$counts = $summary['phases'][$phase];

		return [$counts[ClosingLib::STATUS_BLOCKING], $counts[ClosingLib::STATUS_WATCH], $counts['verified'], $counts['total']];

	}

	/** Le seul point à vérifier de l'étape, coché. */
	public function testCheckedWatch(): void {

		$summary = ClosingLib::summarizeChecks([$this->check(ClosingLib::STATUS_WATCH, isChecked: TRUE), $this->check(ClosingLib::STATUS_OK)]);

		$this->assertEquals([0, 0, 1, 2], $this->counts($summary), 'ni bloquant ni à vérifier, un coché, deux points au verdict');
		$this->assertEquals([], $summary['watch'], 'et il n\'est plus nommé parmi les points à vérifier');

	}

	/** Décoché, ou coché sur des chiffres qui ont changé depuis, le point reste à vérifier. */
	public function testUncheckedWatch(): void {

		$summary = ClosingLib::summarizeChecks([$this->check(ClosingLib::STATUS_WATCH)]);

		$this->assertEquals([0, 1, 0, 1], $this->counts($summary), 'jamais coché : à vérifier');
		$this->assertEquals(1, count($summary['watch']), 'et nommé');

		$summary = ClosingLib::summarizeChecks([$this->check(ClosingLib::STATUS_WATCH, isChecked: TRUE, isChanged: TRUE)]);

		$this->assertEquals([0, 1, 0, 1], $this->counts($summary), 'coche périmée : à vérifier');
		$this->assertEquals(1, count($summary['watch']), 'et nommé');

	}

	/** Cochés et non cochés ensemble : un coché sort du compte à vérifier, un bloquant se compte toujours. */
	public function testMixed(): void {

		$summary = ClosingLib::summarizeChecks([
			$this->check(ClosingLib::STATUS_WATCH, isChecked: TRUE),
			$this->check(ClosingLib::STATUS_WATCH),
			$this->check(ClosingLib::STATUS_BLOCKING),
			$this->check(ClosingLib::STATUS_OK),
			$this->check(ClosingLib::STATUS_WATCH, isChecked: TRUE, phase: ClosingLib::PHASE_RECONCILIATION),
		]);

		$this->assertEquals([1, 1, 1, 4], $this->counts($summary), 'un bloquant, un à vérifier, un coché, quatre points au verdict');
		$this->assertEquals(1, $summary['blocking'], 'le bloquant bloque');
		$this->assertEquals([0, 1, 1, 1], $this->counts($summary, ClosingLib::PHASE_RECONCILIATION), 'l\'étape de comparaison garde son compte');

	}

	/** « Tout est conforme » se dit quand le calcul seul le trouve : un point coché à la main n'en est pas. */
	public function testVerdictTitle(): void {

		$getVerdict = fn(array $checks): string => new FinancialYearUi()->closeVerdict($this->financialYear(), ClosingLib::summarizeChecks($checks), '');

		$verdict = $getVerdict([$this->check(ClosingLib::STATUS_WATCH, isChecked: TRUE), $this->check(ClosingLib::STATUS_OK)]);

		$this->assertTrue(str_contains($verdict, 'Tout est prêt pour la clôture'), 'un point coché : prêt');
		$this->assertFalse(str_contains($verdict, 'Tout est conforme'), 'et pas conforme');

		$verdict = $getVerdict([$this->check(ClosingLib::STATUS_OK)]);

		$this->assertTrue(str_contains($verdict, 'Tout est conforme'), 'aucun point coché, rien à vérifier : conforme');

		foreach([1 => 'Il reste 1 point à traiter', 2 => 'Il reste 2 points à traiter'] as $count => $title) {
			$verdict = $getVerdict(array_fill(0, $count, $this->check(ClosingLib::STATUS_BLOCKING) + ['count' => 3]));
			$this->assertEquals($title, trim(strip_tags($verdict)), $count.' point(s) : leur nombre, sans autre phrase');
		}

	}

	/** Un exercice rouvert se referme : le verdict ne propose de clôturer qu'un exercice qui ne l'a jamais été. */
	public function testVerdictNamesTheGestureOfThePage(): void {

		$checks = [$this->check(ClosingLib::STATUS_WATCH) + ['count' => 1], $this->check(ClosingLib::STATUS_OK)];

		foreach([
			'au réel, jamais clos' => [NULL, FinancialYear::ACCOUNTING, 'Tout est prêt pour la clôture'],
			'au réel, rouvert' => ['2026-01-20', FinancialYear::ACCOUNTING, 'Tout est prêt pour refermer l\'exercice'],
			'au livre, jamais clos' => [NULL, FinancialYear::CASH_RECEIPTS, 'Tout est prêt pour la clôture'],
			'au livre, rouvert' => ['2026-01-20', FinancialYear::CASH_RECEIPTS, 'Tout est prêt pour refermer l\'année'],
		] as $label => [$closeDate, $accountingMode, $title]) {

			$verdict = new FinancialYearUi()->closeVerdict($this->financialYear($closeDate, $accountingMode), ClosingLib::summarizeChecks($checks), '');

			$this->assertTrue(str_contains($verdict, '<div class="financial-year-verdict-title">'.$title.'</div>'), $label.' : le titre, lu '.strip_tags($verdict));
			$this->assertTrue(str_contains($verdict, '>1 point reste à vérifier.<'), $label.' : la phrase, lue '.strip_tags($verdict));

		}

	}

}
