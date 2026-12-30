<?php
namespace vat;

/**
 * Le taux 0 sous la règle de la TVA collectée, dans les cases des opérations non imposables : ligne 02 de la CA12A, lignes
 * E2 et F8 de la CA3.
 *
 * La notice du 3517-AGR demande en ligne 02 « les opérations exonérées de TVA constituant votre chiffre d'affaires », et le
 * chiffre d'affaires s'arrête aux comptes 70 (PCG, art. 821-2), réduits de l'escompte accordé du 665 (PCG, art. 1221-66).
 * La règle collectée se pose sur bien d'autres comptes : variations de stock, transferts de charges, reprises, produits
 * financiers, qui n'entrent dans aucune des deux cases.
 *
 * Une aide du 74 au taux 0 n'est pas une vente : elle entre en ligne 02, dont la notice cite « notamment les primes et aides
 * diverses », et la CA3, dont la ligne E2 ne dit rien des aides, la montre dans un avis.
 *
 * Chaque cas s'écrit sur son propre jour et se lit seul, au centime et à l'euro de la déclaration, dans tous les
 * millésimes, aux trois tenues d'une structure assujettie. La reprise d'un acompte taxé écrite au taux 0 est éprouvée par DepositTakeoverDeclaration.
 *
 * Décor : structure F5, rendue assujettie le temps du test, rien ne persiste en base.
 *
 * Lancement : dev/test package=vat file=ZeroRatedSales
 */
class ZeroRatedSalesTest extends \preaccounting\FecFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	private const CA3 = [Ca3_2025Lib::class, Ca3_2026Lib::class, Ca3_2027Lib::class];
	private const CA12A = [Ca12a_2025Lib::class, Ca12a_2026Lib::class];

	public function testStockIncrease(): void {
		$this->assertNonTaxable([['713', 8208.64, 'credit']], 0.0, 0.0, 'variation de stock créditrice');
	}

	public function testStockDecreaseBesideSale(): void {
		$this->assertNonTaxable([['713', 8209.0, 'debit'], ['701', 922.45, 'credit']], 922.45, 0.0, 'variation de stock débitrice à côté d\'une vente à 0 %');
	}

	public function testStockDecreaseAlone(): void {
		$this->assertNonTaxable([['713', 8209.0, 'debit']], 0.0, 0.0, 'variation de stock débitrice seule');
	}

	public function testOtherProducts(): void {

		foreach(['666', '712', '752', '754', '756', '758', '764', '766', '775', '781', '787', '791'] as $class) {
			$this->assertNonTaxable([[$class, 100.0, 'credit'], ['707', 30.55, 'credit']], 30.55, 0.0, 'compte '.$class.' à côté d\'une vente à 0 %');
		}

	}

	/** La cession garde sa ligne et son alerte, et ne prend rien à la vente. */
	public function testDisposalBesideSale(): void {

		$this->assertNonTaxable([['757', 400.0, 'credit'], ['701', 300.0, 'credit']], 300.0, 0.0, 'cession à 0 % à côté d\'une vente à 0 %', function(array $data, string $cerfa, string $label): void {

			if($cerfa === Declaration::CA3) {
				$this->assertEquals(400.0, $data['0981'], $label.' : ligne A2');
				$this->assertEquals(400.0, $data['unlined-disposal'], $label.' : la cession à 0 % est signalée');
			} else {
				$this->assertEquals(400.0, $data['0970-base'], $label.' : ligne 10');
			}

		});

	}

	public function testDisposalAlone(): void {
		$this->assertNonTaxable([['757', 400.0, 'credit']], 0.0, 0.0, 'cession à 0 % seule');
	}

	public function testCreditNoteBesideSale(): void {
		$this->assertNonTaxable([['701', 300.0, 'credit'], ['701', 120.3, 'debit']], 179.7, 0.0, 'avoir à 0 % sous les ventes');
	}

	public function testCreditNoteAlone(): void {
		$this->assertNonTaxable([['701', 120.3, 'debit'], ['713', 500.0, 'credit']], 0.0, 120.3, 'avoir à 0 % seul, à côté d\'une variation de stock');
	}

	public function testRebate(): void {
		$this->assertNonTaxable([['701', 100.0, 'credit'], ['709', 20.15, 'debit']], 79.85, 0.0, 'remise du 709 à 0 %');
	}

	/** Le 665 réduit la vente sous les deux règles, et le 713 qui l'accompagne n'y change rien. */
	public function testCashDiscount(): void {

		foreach([\journal\Operation::VAT_STD, \journal\Operation::VAT_STD_COLLECTED] as $vatRule) {
			$this->assertNonTaxable(
				[['701', 100.0, 'credit', 0.0, $vatRule], ['665', 2.0, 'debit', 0.0, $vatRule], ['713', 640.0, 'credit']],
				98.0, 0.0, 'escompte accordé à 0 % en règle '.$vatRule
			);
		}

	}

	public function testCashDiscountAlone(): void {
		$this->assertNonTaxable([['665', 2.0, 'debit']], 0.0, 2.0, 'escompte accordé à 0 % seul');
	}

	public function testCashDiscountAtATaxedRate(): void {

		$this->assertNonTaxable(
			[['701', 100.0, 'credit', 5.5], ['665', 2.0, 'debit', 5.5]],
			0.0, 0.0, 'escompte accordé à 5,5 %',
			function(array $data, string $cerfa, string $label): void {

				$this->assertEquals(98.0, $data['0105-base'], $label.' : base à 5,5 %');

				if($cerfa === Declaration::CA3) {
					$this->assertEquals(98.0, $data['0979'], $label.' : ligne A1');
				}

			}
		);

	}

	public function testSaleUnderTheStandardRule(): void {

		$this->assertNonTaxable(
			[['701', 100.4, 'credit', 0.0, \journal\Operation::VAT_STD], ['707', 50.0, 'credit'], ['713', 640.0, 'debit']],
			150.4, 0.0, 'vente à 0 % en règle '.\journal\Operation::VAT_STD
		);

	}

	/** Une vente taxée, une vente exonérée et une vente à 0 % : chacune dans sa case, la variation de stock dans aucune. */
	public function testTaxedSaleUnchanged(): void {

		$this->assertNonTaxable(
			[['701', 1000.0, 'credit', 5.5], ['713', 640.0, 'debit'], ['701', 50.0, 'credit', 0.0, \journal\Operation::VAT_0], ['707', 10.0, 'credit']],
			60.0, 0.0, 'vente à 5,5 %, vente exonérée et vente à 0 %',
			fn(array $data, string $cerfa, string $label) => $this->assertEquals(1000.0, $data['0105-base'], $label.' : base à 5,5 %')
		);

	}

	/** L'aide au taux 0 d'une règle taxée, ou à un taux que la déclaration y ramène, à côté d'une vente à 0 %. */
	public function testSubsidyAtZeroUnderATaxedRule(): void {

		foreach([\journal\Operation::VAT_STD, \journal\Operation::VAT_STD_COLLECTED] as $vatRule) {
			foreach([0.0, 0.86] as $vatRate) {
				$this->assertSubsidy(
					[['741', 100.0, 'credit', $vatRate, $vatRule], ['441', 100.0, 'debit', 0.0, NULL]],
					100.0, [], [74 => 100.0], [100.0], 'aide à '.$vatRate.' % en règle '.$vatRule
				);
			}
		}

	}

	public function testSubsidyAtATaxedRate(): void {

		foreach([\journal\Operation::VAT_STD, \journal\Operation::VAT_STD_COLLECTED] as $vatRule) {
			$this->assertSubsidy(
				[['741', 100.0, 'credit', 5.5, $vatRule], ['441', 100.0, 'debit', 0.0, NULL]],
				0.0, [], [], [], 'aide à 5,5 % en règle '.$vatRule
			);
		}

	}

	/** L'aide à 5,5 % et l'aide à 0 % de la même règle : la seconde seule entre. */
	public function testSubsidiesAtBothRates(): void {

		$this->assertSubsidy(
			[['741', 100.0, 'credit', 5.5], ['742', 60.0, 'credit'], ['441', 160.0, 'debit', 0.0, NULL]],
			60.0, [], [74 => 60.0], [60.0], 'aides à 5,5 % et à 0 %'
		);

	}

	/** La règle hors chiffre d'affaires reste écartée, au même taux 0 que l'aide d'une règle taxée. */
	public function testSubsidyOutOfTurnover(): void {

		$this->assertSubsidy(
			[['741', 100.0, 'credit', 0.0, \journal\Operation::VAT_HCA], ['742', 60.0, 'credit'], ['441', 160.0, 'debit', 0.0, NULL]],
			60.0, [], [74 => 60.0], [60.0], 'aide hors chiffre d\'affaires et aide à 0 %'
		);

	}

	public function testInvestmentGrantAtZeroUnderATaxedRule(): void {

		foreach([\journal\Operation::VAT_STD, \journal\Operation::VAT_STD_COLLECTED] as $vatRule) {
			$this->assertSubsidy(
				[['747', 1200.0, 'credit', 0.0, $vatRule], ['441', 1200.0, 'debit', 0.0, NULL]],
				0.0, [747 => 1200.0], [74 => 1200.0], [], 'quote-part du 747 à 0 % en règle '.$vatRule
			);
		}

	}

	public function testSubsidyOutOfScope(): void {

		foreach([\journal\Operation::VAT_HC, \journal\Operation::VAT_0, NULL] as $vatRule) {
			$this->assertSubsidy(
				[['741', 100.0, 'credit', 0.0, $vatRule], ['441', 100.0, 'debit', 0.0, NULL]],
				100.0, [], [74 => 100.0], [100.0], 'aide en règle '.($vatRule ?? 'absente')
			);
		}

	}

	/**
	 * Une aide à côté d'une vente à 0 % de 10,45 : la vente en E2 et en ligne 02, l'aide en ligne 02 seulement.
	 *
	 * @param float $subsidy Part de l'aide en ligne 02 de la CA12A
	 * @param array $unverifiedCa12a Avis des subventions écartées, par compte
	 * @param array $toReceive Montants montrés comme aides à recevoir
	 */
	private function assertSubsidy(array $lines, float $subsidy, array $unverifiedCa12a, array $unverifiedCa3, array $toReceive, string $case): void {

		$lines[] = ['707', 10.45, 'credit'];

		$this->eachBookkeeping($lines, function(\financialYear\FinancialYear $eFinancialYear, \Search $search, string $label) use($subsidy, $unverifiedCa12a, $unverifiedCa3, $toReceive, $case): void {

			$label = $case.', '.$label;
			$eStructure = $this->getStructureAccounting();
			$context = VatLib::getContext($eStructure, $eFinancialYear, $search, 2) + ['refundMinimum' => 0];

			foreach(self::CA12A as $class) {
				$this->assertEquals(round(10.45 + $subsidy, 2), (float)self::computeCerfa($class, $context, 2)['0033'], $label.', '.$class.' : ligne 02');
			}

			foreach(self::CA3 as $class) {
				$data = self::computeCerfa($class, $context, 2);
				$this->assertEquals(10.45, (float)$data['0033'], $label.', '.$class.' : ligne E2');
				$this->assertEquals(0.0, (float)$data['0039'], $label.', '.$class.' : ligne F8');
			}

			$this->assertEquals($unverifiedCa12a, RawLib::getUnverifiedSubsidies(Declaration::CA12A, $search, $eStructure, 2), $label.' : avis de la CA12A');
			$this->assertEquals($unverifiedCa3, RawLib::getUnverifiedSubsidies(Declaration::CA3, $search, $eStructure, 2), $label.' : avis de la CA3');
			$this->assertEquals($toReceive, array_values(RawLib::getSubsidiesToReceive($search, $eStructure, 2)->getColumn('amount')), $label.' : aides à recevoir');

		});

	}

	/**
	 * @param array $lines Compte, montant, sens, puis taux et règle quand ce ne sont ni 0 ni la TVA collectée
	 * @param float $nonTaxable Ligne 02 de la CA12A et ligne E2 de la CA3
	 * @param float $regularization Ligne F8 de la CA3
	 */
	private function assertNonTaxable(array $lines, float $nonTaxable, float $regularization, string $case, ?\Closure $assertMore = NULL): void {

		$this->eachBookkeeping($lines, function(\financialYear\FinancialYear $eFinancialYear, \Search $search, string $label) use($nonTaxable, $regularization, $case, $assertMore): void {

			foreach([2, 0] as $precision) {

				$context = VatLib::getContext($this->getStructureAccounting(), $eFinancialYear, $search, $precision) + ['refundMinimum' => 0];

				foreach([Declaration::CA3 => self::CA3, Declaration::CA12A => self::CA12A] as $cerfa => $classes) {

					foreach($classes as $class) {

						$labelClass = $case.', '.$label.', '.$class.', précision '.$precision;
						$data = self::computeCerfa($class, $context, $precision);

						$this->assertEquals(round($nonTaxable, $precision), (float)$data['0033'], $labelClass.' : opérations non imposables (0033)');

						if($cerfa === Declaration::CA3) {
							$this->assertEquals(round($regularization, $precision), (float)$data['0039'], $labelClass.' : régularisations (F8)');
						}

						if($assertMore !== NULL) {
							$assertMore($data, $cerfa, $labelClass);
						}

					}

				}

			}

		});

	}

	/** @param class-string<CerfaLib> $class */
	private static function computeCerfa(string $class, array $context, int $precision): array {
		return $class::compute($context, [], $precision);
	}

	/** Les lignes seules sur leur jour, aux trois tenues d'une structure assujettie. */
	private function eachBookkeeping(array $lines, \Closure $scenario): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		\structure\Structure::getConnected()->conf()['hasVat'] = TRUE;

		foreach([
			[\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL],
			[\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH],
			[\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::CASH],
		] as [$accountingMode, $accountingType]) {

			$eFinancialYear = $this->getFinancialYear();
			\financialYear\FinancialYear::model()->update($eFinancialYear, ['accountingMode' => $accountingMode, 'accountingType' => $accountingType]);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$date = $eFinancialYear['endDate'];
			\journal\Operation::model()->whereDate($date)->delete();

			$this->insertLines($lines, $eFinancialYear, $date);

			$scenario($eFinancialYear, VatLib::getSearchForPeriod($date, $date), $accountingMode.' '.$accountingType);

		}

	}

	private function insertLines(array $lines, \financialYear\FinancialYear $eFinancialYear, string $date): void {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		foreach($lines as $line) {

			[$class, $amount, $type] = $line;

			$eOperation = new \journal\Operation([
				'financialYear' => $eFinancialYear,
				'accountNumber' => $class,
				'accountLabel' => \account\AccountLabelLib::pad($class),
				'date' => $date,
				'occurredAt' => $date,
				'description' => 'Taux 0',
				'amount' => $amount,
				'type' => $type,
				'vatRate' => $line[3] ?? 0.0,
				'vatRule' => array_key_exists(4, $line) ? $line[4] : \journal\Operation::VAT_STD_COLLECTED,
				'hash' => $hash,
			]);
			\journal\Operation::model()->insert($eOperation);

		}

	}

}
?>
