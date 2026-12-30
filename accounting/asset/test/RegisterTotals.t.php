<?php
namespace asset;

/**
 * Les totaux du registre des immobilisations (`AmortizationUi::addTotalLine()`) : le sous-total de chaque compte, puis
 * le total général, qui additionne les sous-totaux.
 *
 * Sur F5 : 2025 clos, 2026 et 2027 ouverts. Le registre lu est celui de 2026, montants posés à la main dans chaque cas.
 *
 * Lancement : dev/test package=asset file=RegisterTotals
 */
class RegisterTotalsTest extends AssetFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	/**
	 * Dégressif sur cinq ans, coefficient 1,75 : 35 % par an de la valeur qui reste à amortir.
	 *
	 * Au 2154, 6 000 acquis le 01/01/2025 (2 100 en 2025, puis 3 900 × 35 % = 1 365), 10 000 acquis le 01/01/2026 (3 500) et
	 * 1 200 en linéaire acquis le même jour (240). Au 2155, 3 000 en dégressif acquis le 01/01/2026 (1 050).
	 */
	public function testDegressiveValue(): void {

		if($this->requireUser() === FALSE) {
			return;
		}

		\user\ConnectionLib::setOnline($this->getUser());

		$eFinancialYear = $this->findFinancialYearByYear('2026');
		$degressive = ['economicMode' => Asset::DEGRESSIVE, 'fiscalMode' => Asset::DEGRESSIVE];

		self::asset($eFinancialYear, ['value' => 6000.0, 'acquisitionDate' => '2025-01-01', 'startDate' => '2025-01-01'] + $degressive, enteredBeforeResumeRule: TRUE);
		self::asset($eFinancialYear, ['value' => 10000.0] + $degressive);
		self::asset($eFinancialYear, ['value' => 1200.0]);
		self::asset($eFinancialYear, ['value' => 3000.0, 'accountLabel' => '21550000'] + $degressive);

		[$accounts, $general] = $this->getTotals($eFinancialYear);

		$amounts = fn(array $total) => array_map(fn($amount) => round($amount, 2), [
			$total['valueStart'], $total['valueAcquisition'],
			$total['economic']['startFinancialYearValue'], $total['economic']['currentFinancialYearAmortization'], $total['economic']['endFinancialYearValue'],
			$total['netFinancialValue'],
		]);

		$this->assertEquals(
			[
				'21540000' => [6000.0, 11200.0, 2100.0, 5105.0, 7205.0, 9995.0],
				'21550000' => [0.0, 3000.0, 0.0, 1050.0, 1050.0, 1950.0],
			],
			array_map($amounts, $accounts),
			'sous-total de chaque compte : valeur à l\'ouverture, valeur acquise dans l\'exercice, amortissements antérieurs, dotation, cumul, valeur nette'
		);

		$this->assertEquals([6000.0, 14200.0, 2100.0, 6155.0, 8255.0, 11945.0], $amounts($general), 'total général, dans le même ordre');

	}

	/**
	 * Linéaire en comptabilité et dégressif au fiscal sur cinq ans, en service le 01/01/2022, repris au 01/01/2026. Pour
	 * 10 000, le fiscal a déduit 3 500 + 2 275 + 1 478,75 + 1 373,13 (la moitié des 2 746,25 qui restent, pour deux ans) =
	 * 8 626,88 et la comptabilité 8 000 : 626,88 au 145. En 2026, la comptabilité amortit 2 000 et le fiscal les
	 * 1 373,12 qui restent : les 626,88 sont repris. Pour 20 000, 17 253,75 − 16 000 = 1 253,75, repris de même.
	 *
	 * Deux biens de 10 000 au 2154, un de 20 000 au 2155.
	 */
	public function testExcessRecovery(): void {

		if($this->requireUser() === FALSE) {
			return;
		}

		\user\ConnectionLib::setOnline($this->getUser());

		$eFinancialYear = $this->findFinancialYearByYear('2026');
		$resumed = ['acquisitionDate' => '2022-01-01', 'startDate' => '2022-01-01', 'fiscalMode' => Asset::DEGRESSIVE, 'resumeDate' => '2026-01-01'];

		self::asset($eFinancialYear, ['value' => 10000.0] + $resumed);
		self::asset($eFinancialYear, ['value' => 10000.0] + $resumed);
		self::asset($eFinancialYear, ['value' => 20000.0, 'accountLabel' => '21550000'] + $resumed);

		[$accounts, $general] = $this->getTotals($eFinancialYear);

		$amounts = fn(array $total) => array_map(fn($amount) => round($amount, 2), [
			$total['excess']['startFinancialYearValue'], $total['excess']['currentFinancialYearAmortization'],
			$total['excess']['currentFinancialYearRecovery'], $total['excess']['endFinancialYearValue'],
		]);

		$this->assertEquals(
			[
				'21540000' => [1253.76, 0.0, 1253.76, 0.0],
				'21550000' => [1253.75, 0.0, 1253.75, 0.0],
			],
			array_map($amounts, $accounts),
			'sous-total de chaque compte : dérogatoire antérieur, dotation, reprise, cumul'
		);

		$this->assertEquals([2507.51, 0.0, 2507.51, 0.0], $amounts($general), 'total général, dans le même ordre');

		// Une colonne additionnée sans partir de zéro ne lève qu'un avertissement : le total serait juste
		$this->assertEquals(array_keys(AmortizationUi::getEmptyTotalLine()['excess']), array_keys($general['excess']), 'la ligne de total ouvre chaque colonne du dérogatoire');

	}

	/** Les sous-totaux par compte et le total général, additionnés comme `AmortizationUi::getTBody()`. */
	private function getTotals(\financialYear\FinancialYear $eFinancialYear): array {

		$accounts = [];

		foreach(AmortizationLib::getByFinancialYear($eFinancialYear, 'asset') as $row) {
			$accounts[$row['accountLabel']] ??= AmortizationUi::getEmptyTotalLine();
			AmortizationUi::addTotalLine($accounts[$row['accountLabel']], $row, $eFinancialYear);
		}

		$general = AmortizationUi::getEmptyTotalLine();

		foreach($accounts as $total) {
			AmortizationUi::addTotalLine($general, $total, $eFinancialYear);
		}

		return [$accounts, $general];

	}

}
?>
