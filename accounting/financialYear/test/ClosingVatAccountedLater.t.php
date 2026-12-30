<?php
namespace financialYear;

require_once __DIR__.'/ClosingVatFixture.php';

/**
 * Une déclaration de 2026 comptabilisée en janvier 2027, avant ou après la clôture de 2026 : la TVA n'arrive qu'une fois au
 * compte dû, sur F2 dont `SelfConsumptionFixtureTest` pose le régime.
 *
 * Les écritures d'une déclaration portent la date du jour (`\vat\VatLib::createOperations()`), donc celle de l'exercice
 * suivant pour décembre, le quatrième trimestre ou l'année. La clôture ne vire alors plus cette TVA : 2026 la garde au 44571
 * et au 44566, et 2027 porte, à-nouveaux compris, la taxe due au 44551 ou le crédit au 44567 ou au 44583. Les attendus
 * viennent des montants déclarés.
 *
 * Le virement s'enregistre par la page de l'écran quand la clôture le propose. Une déclaration indiquée comptabilisée à la
 * main n'est pas jouée : le logiciel ne sait pas ce que la structure a écrit.
 *
 * Lancement : dev/test package=financialYear file=ClosingVatAccountedLater
 */
class ClosingVatAccountedLaterTest extends SelfConsumptionFixtureTest {

	use ClosingVatFixture;

	/** TVA collectée, TVA déductible, puis les comptes de 2027 qui ne sont pas soldés, débit positif. */
	const SENSES = [
		'à payer' => [100.0, 30.0, ['44551' => -70.0]],
		'en crédit' => [30.0, 100.0, ['44567' => 70.0]],
	];

	/** Comptabilisée en janvier, puis 2026 est clos avec les écritures que la clôture propose. */
	public function testAccountedThenClosed(): void {

		$this->eachCase(function(string $label, string $cerfa, array $period, array $expected) {

			$eDeclaration = $this->declareForm($cerfa, $period);

			$this->accountInJanuary($eDeclaration, $label);
			$kept = $this->getBalances($this->eFinancialYear);

			$this->assertFalse($this->recordProposed($label), $label.', la clôture ne propose plus de virer');
			$this->assertEquals([$kept, 0.0], [$this->getBalances($this->eFinancialYear), $kept['44551']], $label.', 2026 garde ses comptes de TVA');

			$this->closeAndOpen($label);
			$this->assertNextYear($expected, $label);

		});

	}

	/** Même parcours, la structure close sans enregistrer les écritures proposées. */
	public function testAccountedThenClosedWithoutTheTransfer(): void {

		$this->eachCase(function(string $label, string $cerfa, array $period, array $expected) {

			$eDeclaration = $this->declareForm($cerfa, $period);

			$this->accountInJanuary($eDeclaration, $label);
			$this->closeAndOpen($label);

			$this->assertNextYear($expected, $label);

		});

	}

	/** 2026 est clos d'abord : la comptabilisation n'a plus rien à écrire. */
	public function testClosedThenAccounted(): void {

		$this->eachCase(function(string $label, string $cerfa, array $period, array $expected) {

			$eDeclaration = $this->declareForm($cerfa, $period);

			$this->assertTrue($this->recordProposed($label), $label.', la clôture propose le virement');
			$this->closeAndOpen($label);
			$this->assertNextYear($expected, $label.', avant la comptabilisation');

			$this->assertEquals(['Vat::createOperations.liquidatedByClosing'], $this->account($eDeclaration, '2027-01-31'), $label.', la comptabilisation est refusée');
			$this->assertNextYear($expected, $label.', après la comptabilisation');

		});

	}

	/** Une vente de 20 de TVA enregistrée après la comptabilisation, que la déclaration n'a pas comptée : elle reste due. */
	public function testSaleEnteredAfterTheDeclaration(): void {

		foreach(self::FORMS as $form => [$cerfa, $vatSystem, $vatFrequency, $period]) {

			$this->start($cerfa, $vatSystem, $vatFrequency);
			$this->writeSale('2026-12-05', 100.0);
			$this->writePurchase('2026-12-08', 30.0);

			$this->accountInJanuary($this->declareForm($cerfa, $period), $form);
			$this->writeSale('2026-12-20', 20.0);
			$this->assertTrue($this->recordProposed($form), $form.', la clôture propose de virer la vente');
			$this->assertEquals(['44571' => -100.0, '44566' => 30.0, '44551' => -20.0, '44567' => 0.0, '44583' => 0.0, '44581' => 0.0], $this->getBalances($this->eFinancialYear), $form.', seuls les 20 de la vente sont virés');
			$this->assertFalse($this->recordProposed($form.', virement passé'), $form.', la clôture ne propose rien de plus');
			$this->closeAndOpen($form);

			$this->assertNextYear(['44551' => -90.0], $form.', vente tardive');

		}

	}

	/** La vente tardive reste due à côté du crédit que la déclaration a constaté. */
	public function testSaleEnteredAfterACredit(): void {

		[$cerfa, $vatSystem, $vatFrequency, $period] = self::FORMS['CA3 mensuelle'];

		$this->start($cerfa, $vatSystem, $vatFrequency);
		$this->writeSale('2026-12-05', 30.0);
		$this->writePurchase('2026-12-08', 100.0);

		$this->accountInJanuary($this->declareForm($cerfa, $period), 'crédit');
		$this->writeSale('2026-12-20', 20.0);
		$this->assertTrue($this->recordProposed('crédit, vente tardive'), 'la clôture propose de virer la vente');
		$this->closeAndOpen('crédit, vente tardive');

		$this->assertNextYear(['44551' => -20.0, '44567' => 70.0], 'crédit, vente tardive');

	}

	/** Un avoir de 5 de TVA enregistré après la comptabilisation est viré dans son sens. */
	public function testCreditNoteEnteredAfterTheDeclaration(): void {

		[$cerfa, $vatSystem, $vatFrequency, $period] = self::FORMS['CA3 mensuelle'];

		$this->start($cerfa, $vatSystem, $vatFrequency);
		$this->writeSale('2026-12-05', 100.0);
		$this->writePurchase('2026-12-08', 30.0);

		$this->accountInJanuary($this->declareForm($cerfa, $period), 'avoir');
		$this->writeSale('2026-12-20', -5.0);
		$this->assertTrue($this->recordProposed('avoir'), 'la clôture propose de virer l\'avoir');
		$this->closeAndOpen('avoir');

		$this->assertNextYear(['44551' => -70.0, '44567' => 5.0], 'avoir');

	}

	/** Le montant confronté à la déclaration est celui que la liquidation de 2027 a constaté, arrondi compris. */
	public function testTheStatedAmountAgrees(): void {

		foreach([
			'à payer' => [100.4, 30.0, '44551000', 70.0],
			'en crédit' => [30.0, 100.4, '44567000', 70.0],
			'remboursé' => [300.0, 1300.4, '44583000', 1000.0],
		] as $sense => [$collected, $deductible, $accountLabel, $amount]) {

			foreach(['CA3 mensuelle' => ['8002' => $amount], 'CA12A' => ['reimburse-d' => $amount]] as $form => $refund) {

				[$cerfa, $vatSystem, $vatFrequency, $period] = self::FORMS[$form];
				$label = $form.', '.$sense;

				$this->start($cerfa, $vatSystem, $vatFrequency);
				$this->writeSale('2026-12-05', $collected);
				$this->writePurchase('2026-12-08', $deductible);
				$this->accountInJanuary($this->declareForm($cerfa, $period, ($sense === 'remboursé') ? $refund : []), $label);

				$this->state($accountLabel, $amount);

				$check = $this->getVatCheck($label);

				$this->assertEquals([$amount, 0.0], [$check['balances'][$accountLabel]['accounting'], $check['balances'][$accountLabel]['gap']], $label.', la comptabilité et la déclaration concordent');
				$this->assertEquals([[], []], [$check['entry'], $check['rounding']], $label.', ni virement ni arrondi à passer');

			}

		}

	}

	/** La taxe sur le chiffre d'affaires des exploitants agricoles arrive au 44551 de 2027 sans se confronter à la TVA due. */
	public function testTheTurnoverTaxIsNotCompared(): void {

		[$cerfa, $vatSystem, $vatFrequency, $period] = self::FORMS['CA3 mensuelle'];

		$this->start($cerfa, $vatSystem, $vatFrequency);
		$this->writeSale('2026-12-05', 100.0);
		$this->writePurchase('2026-12-08', 30.0);
		$this->accountInJanuary($this->declareForm($cerfa, $period, ['4220' => 5.0]), 'taxe');
		$this->state('44551000', 70.0);

		$balance = $this->getVatCheck('taxe')['balances']['44551000'];
		$this->assertEquals([70.0, 0.0], [$balance['accounting'], $balance['gap']], 'la TVA due se confronte sans la taxe');

		$this->recordProposed('taxe');
		$this->closeAndOpen('taxe');
		$this->assertNextYear(['44551' => -75.0], 'la TVA et la taxe sont dues');

	}

	/** L'arrondi d'un virement déjà passé se mesure avec ce que la liquidation a constaté : 70 et 20,40, déclarés 90 puis 91. */
	public function testTheRoundingOfAWrittenTransfer(): void {

		[$cerfa, $vatSystem, $vatFrequency, $period] = self::FORMS['CA3 mensuelle'];

		$this->start($cerfa, $vatSystem, $vatFrequency);
		$this->writeSale('2026-12-05', 100.0);
		$this->writePurchase('2026-12-08', 30.0);
		$this->accountInJanuary($this->declareForm($cerfa, $period), 'arrondi');
		$this->writeSale('2026-12-20', 20.4);
		$this->state('44551000', 90.0);
		$this->assertTrue($this->recordProposed('arrondi'), 'la vente tardive est virée');
		$this->assertEquals(-20.0, $this->balance($this->eFinancialYear, '44551'), 'le virement est arrondi à 20');

		$this->state('44551000', 91.0);
		$this->assertEquals([0.6, 0.6], array_column($this->getVatCheck('arrondi corrigé')['rounding'], 'amount'), 'l\'arrondi repart de 90,40');

	}

	/** Un acompte de 40 reste au 44581 au dernier jour de 2026, et la liquidation de 2027 le solde. */
	public function testDepositStaysUntilTheLiquidation(): void {

		foreach([
			'CA12' => ['deposit' => [['paid' => 40.0, 'not-paid' => 0.0], ['paid' => 0.0, 'not-paid' => 0.0]]],
			'CA12A' => ['0018' => 40.0],
		] as $form => $input) {

			foreach([
				'déclaré' => [$input, -30.0, 0.0],
				// Payé et oublié sur la déclaration : la liquidation le passe en charge
				'oublié' => [[], -70.0, 40.0],
			] as $deposit => [$cases, $due, $charge]) {

				[$cerfa, $vatSystem, $vatFrequency, $period] = self::FORMS[$form];
				$label = $form.', acompte '.$deposit;

				$this->start($cerfa, $vatSystem, $vatFrequency);
				$this->write('2026-07-20', [['44581', 40.0], ['512', -40.0]]);
				$this->writeSale('2026-12-05', 100.0);
				$this->writePurchase('2026-12-08', 30.0);

				$this->accountInJanuary($this->declareForm($cerfa, $period, $cases), $label);
				$this->assertEquals($charge, $this->balance($this->eFinancialYearNext, '658'), $label.', la charge de la liquidation');

				$this->assertFalse($this->recordProposed($label), $label.', la clôture ne propose plus de virer');
				$this->assertEquals(40.0, $this->balance($this->eFinancialYear, '44581'), $label.', 2026 garde l\'acompte');
				$this->closeAndOpen($label);

				$this->assertNextYear(['44551' => $due], $label);

			}

		}

	}

	/** Le bilan et la 2145 de 2026 montrent la taxe collectée au passif et la déductible à l'actif, sans les compenser. */
	public function testBalanceSheetKeepsBothSides(): void {

		[$cerfa, $vatSystem, $vatFrequency, $period] = self::FORMS['CA3 mensuelle'];

		$this->start($cerfa, $vatSystem, $vatFrequency);
		$this->writeSale('2026-12-05', 100.0);
		$this->writePurchase('2026-12-08', 30.0);
		$this->accountInJanuary($this->declareForm($cerfa, $period), 'bilan');
		$this->recordProposed('bilan');
		$this->closeAndOpen('bilan');

		$eFinancialYear = FinancialYearLib::getById($this->eFinancialYear['id']);

		[$data, ] = \overview\BalanceSheetLib::getData($eFinancialYear, new FinancialYear(), isDetailed: FALSE);

		$this->assertEquals([30.0, 100.0], [$data['currentAssets']['445']['currentNet'], $data['debts']['445']['currentNet']], 'au bilan, 30 à l\'actif et 100 au passif');

		$cases = \taxReturn\TaxReturnLib::compute(\taxReturn\TaxReturnLib::getBalances($eFinancialYear), formClass: \taxReturn\Form2143_2026Lib::class)['cases'];

		$this->assertEquals([30, 100], [$cases['CD'], $cases['DV']], 'sur la 2145, 30 en autres créances et 100 en dettes fiscales et sociales');

	}

	/** La première déclaration de 2027 porte les mêmes cases, que décembre soit comptabilisé avant ou après la clôture. */
	public function testFirstDeclarationOfTheNextYear(): void {

		foreach([
			'CA3 mensuelle' => ['2027-01-01', '2027-01-31', '16-number'],
			'CA12' => ['2027-01-01', '2027-12-31', '16-number'],
			'CA12A' => ['2027-01-01', '2027-12-31', '15-number'],
		] as $form => [$from, $to, $fieldCollected]) {

			foreach(self::SENSES as $sense => [$collected, $deductible]) {

				[$cerfa, $vatSystem, $vatFrequency, $period] = self::FORMS[$form];
				$label = $form.', '.$sense;
				$cases = [];

				foreach(['avant', 'après'] as $order) {

					$this->start($cerfa, $vatSystem, $vatFrequency);
					$this->writeSale('2026-12-05', $collected);
					$this->writePurchase('2026-12-08', $deductible);
					$eDeclaration = $this->declareForm($cerfa, $period);

					if($order === 'avant') {
						$this->accountInJanuary($eDeclaration, $label);
					}

					$this->recordProposed($label.', '.$order);
					$this->closeAndOpen($label.', '.$order);

					$this->writeSale('2027-01-12', 50.0, $this->eFinancialYearNext);
					$this->writePurchase('2027-01-14', 10.0, $this->eFinancialYearNext);

					$cases[$order] = array_filter(\vat\VatLib::getVatDataDeclaration($this->eStructure, $this->eFinancialYearNext, \vat\VatLib::getSearchForPeriod($from, $to)), fn($value) => $value !== 0.0 and $value !== NULL);

				}

				$this->assertEquals([50.0, 10.0], [$cases['avant'][$fieldCollected], $cases['avant']['0702']], $label.', 50 de taxe collectée et 10 de déductible');
				$this->assertEquals($cases['après'], $cases['avant'], $label.', les mêmes cases dans les deux ordres');

			}

		}

	}

	/** 2026 viré une seconde fois avant ce lot, encore ouvert : la clôture montre le virement passé et propose son inverse. */
	public function testATransferAlreadyWrittenTwiceIsReversed(): void {

		[$cerfa, $vatSystem, $vatFrequency, $period] = self::FORMS['CA3 mensuelle'];

		$this->start($cerfa, $vatSystem, $vatFrequency);
		$this->writeSale('2026-12-05', 100.0);
		$this->writePurchase('2026-12-08', 30.0);
		$eDeclaration = $this->declareForm($cerfa, $period);

		$this->assertTrue($this->recordProposed('déjà viré'), 'le virement entier est passé');
		$written = $this->getVatCheck('déjà viré')['written'];

		// Le virement mis de côté le temps de la comptabilisation : l'état que l'ordre inverse laissait avant ce lot
		$eReconciliation = Reconciliation::model()->select(Reconciliation::getSelection())->whereFinancialYear($this->eFinancialYear)->whereCheckKey(ReconciliationLib::CHECK_VAT)->whereHash('!=', NULL)->get();
		$this->assertTrue($eReconciliation->notEmpty(), 'le virement a sa ligne de rapprochement');
		Reconciliation::model()->update($eReconciliation, ['hash' => NULL]);
		$this->assertEquals([], $this->account($eDeclaration, '2027-01-05'), 'la déclaration est comptabilisée en 2027');
		Reconciliation::model()->update($eReconciliation, ['hash' => $eReconciliation['hash']]);

		$check = $this->getVatCheck('déjà viré, comptabilisé');

		$entry = [];

		foreach($check['entry'] as $line) {
			$entry[$line['accountLabel']] = [$line['type'], $line['amount']];
		}

		$this->assertEquals([
			'44566000' => [\journal\Operation::DEBIT, 30.0],
			'44571000' => [\journal\Operation::CREDIT, 100.0],
			'44551000' => [\journal\Operation::DEBIT, 70.0],
		], $entry, 'l\'inverse du virement est proposé');
		$this->assertEquals($written, $check['written'], 'le virement passé reste montré');

	}

	/** Novembre est comptabilisé dans l'exercice, décembre en janvier : les deux sont dus une fois. */
	public function testNovemberAccountedWithinTheYear(): void {

		[$cerfa, $vatSystem, $vatFrequency] = self::FORMS['CA3 mensuelle'];

		$this->start($cerfa, $vatSystem, $vatFrequency);
		$this->writeSale('2026-11-05', 40.0);
		$this->writePurchase('2026-11-08', 10.0);
		$this->writeSale('2026-12-05', 100.0);
		$this->writePurchase('2026-12-08', 30.0);

		$this->assertEquals([], $this->account($this->declareForm($cerfa, self::NOVEMBER), '2026-12-15'), 'novembre est comptabilisé');
		$this->assertEquals([-30.0, -100.0], [$this->balance($this->eFinancialYear, '44551'), $this->balance($this->eFinancialYear, '44571')], 'en 2026, novembre au 44551 et décembre encore au 44571');

		$this->accountInJanuary($this->declareForm($cerfa, self::DECEMBER), 'décembre');
		$this->recordProposed('novembre et décembre');
		$this->closeAndOpen('novembre et décembre');

		$this->assertNextYear(['44551' => -100.0], 'novembre et décembre');

	}

	/** 2026 est rouvert et refermé, avant puis après l'ouverture de 2027 : les soldes de 2027 ne changent pas. */
	public function testReopenedThenClosedAgain(): void {

		$this->eachCase(function(string $label, string $cerfa, array $period, array $expected) {

			$this->accountInJanuary($this->declareForm($cerfa, $period), $label);
			$this->recordProposed($label);
			$this->close($label);

			$this->reopen();
			$this->assertFalse($this->recordProposed($label.', rouvert'), $label.', rouvert, rien à virer');
			$this->reclose($label.', refermé');
			$this->openNext();
			$this->assertNextYear($expected, $label.', refermé avant l\'ouverture de 2027');

			$this->reopen();
			$this->assertFalse($this->recordProposed($label.', rouvert encore'), $label.', rouvert encore, rien à virer');
			$this->reclose($label.', refermé encore');
			$this->assertNextYear($expected, $label.', refermé après l\'ouverture de 2027');

		});

	}

	/** Un crédit dont le remboursement est demandé arrive une fois au 44583, et rien n'est reporté au 44567. */
	public function testRefundedCredit(): void {

		foreach(['CA3 mensuelle', 'CA3 trimestrielle'] as $form) {

			[$cerfa, $vatSystem, $vatFrequency, $period] = self::FORMS[$form];

			$this->start($cerfa, $vatSystem, $vatFrequency);
			$this->writeSale('2026-12-05', 300.0);
			$this->writePurchase('2026-12-08', 1300.0);

			$this->accountInJanuary($this->declareForm($cerfa, $period, ['8002' => 1000.0]), $form);
			$this->assertEquals(1000.0, $this->balance($this->eFinancialYearNext, '44583'), $form.', la déclaration demande le remboursement');

			$this->recordProposed($form, ReconciliationLib::VAT_REFUND);
			$this->closeAndOpen($form);

			$this->assertNextYear(['44583' => 1000.0], $form.', remboursement demandé');

		}

	}

	/** Chaque formulaire, à payer et en crédit, à l'engagement et en trésorerie. */
	private function eachCase(\Closure $case): void {

		foreach(self::FORMS as $form => [$cerfa, $vatSystem, $vatFrequency, $period]) {

			foreach(self::SENSES as $sense => [$collected, $deductible, $expected]) {

				foreach([FinancialYear::ACCRUAL, FinancialYear::CASH] as $accountingType) {

					$this->start($cerfa, $vatSystem, $vatFrequency, $accountingType);
					$this->writeSale('2026-12-05', $collected);
					$this->writePurchase('2026-12-08', $deductible);

					$case($form.', '.$sense.', '.$accountingType, $cerfa, $period, $expected);

				}

			}

		}

	}

}
?>
