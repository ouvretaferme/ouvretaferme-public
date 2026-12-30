<?php
namespace financialYear;

/**
 * La finale due au dernier jour d'un exercice en trésorerie, quand un de ses acomptes est resté papier et que la finale est
 * passée par la plateforme agréée. Ses 30,00 d'acomptes sont encaissés : la créance est ce que le client doit encore, 19,56,
 * soit 17,91 et 1,65 de taxe, et non les 49,56 de la vente. Le décor et ses montants sont ceux de
 * `\preaccounting\PaperDepositFixtureTest`.
 *
 * La reprise des acomptes est importée avant : la créance d'une finale qui l'attend n'est pas proposée (`ClosingTakeoverTest`).
 *
 * L'engagement et le livre des recettes n'ont pas de créance à constater : ils ne proposent rien.
 *
 * Lancement : dev/test package=financialYear file=ClosingAccrualPaperDeposit
 */
class ClosingAccrualPaperDepositTest extends \preaccounting\PaperDepositFixtureTest {

	/** 30,00 papier, puis 20,00 papier et 10,00 électroniques : la créance est la même. */
	public function testAnElectronicFinalOwesWhatItsDepositsLeave(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) {

			foreach(['acompte papier' => [[30.00, FALSE]], 'acomptes papier et électronique' => [[20.00, FALSE], [10.00, TRUE]], 'acompte électronique' => [[30.00, TRUE]]] as $name => $deposits) {

				$this->restart();

				$eSale = $this->playDeposits($hasVat, $deposits);
				$eInvoicing = $this->createElectronicFinal($eSale);

				$this->assertReceivable($eInvoicing['number'], $hasVat ? [19.56, 17.91, 1.65] : [19.56, 19.56, 0.0], $accountingMode === FinancialYear::ACCOUNTING and $accountingType === FinancialYear::CASH, $label.' / '.$name);

			}

		});

	}

	/** L'acompte papier est envoyé avant la finale électronique, ou après, et la plateforme ne l'a pas encore rendu : la créance est la même. */
	public function testAnElectronicFinalOwesTheSameOnceItsDepositIsSent(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) {

			foreach([TRUE, FALSE] as $isCited) {

				$this->restart();

				$eSale = $this->playDeposits($hasVat, [[30.00, FALSE]]);
				$eInvoiceDeposit = \selling\Invoice::model()->select(['id'])->whereDepositSale($eSale)->get();

				if($isCited) {
					$this->send($eInvoiceDeposit);
				}

				$eInvoicing = $this->createElectronicFinal($eSale);

				if($isCited === FALSE) {
					$this->send($eInvoiceDeposit);
				}

				$this->assertReceivable($eInvoicing['number'], $hasVat ? [19.56, 17.91, 1.65] : [19.56, 19.56, 0.0], $accountingMode === FinancialYear::ACCOUNTING and $accountingType === FinancialYear::CASH, $label.' / envoyé '.($isCited ? 'avant' : 'après').' la finale');

			}

		});

	}

	/** L'acompte a deux factures électroniques, et la finale cite celle que la vente ne désigne plus, ou les deux : la créance est la même. */
	public function testAnElectronicFinalOwesTheSameWithADepositSentTwice(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) {

			foreach(['la première citée' => [1, [0]], 'les deux citées' => [1, [0, 1]], 'la seconde citée' => [0, [1]]] as $name => [$designated, $cited]) {

				$this->restart();

				$invoicings = [];
				$eSale = $this->playDeposits($hasVat, [[30.00, FALSE]], function(\selling\Invoice $eInvoice) use(&$invoicings, $designated): void {
					$invoicings = $this->transmitTwice($eInvoice, $designated);
				});
				$eInvoicing = $this->cite($this->createElectronicFinal($eSale), array_map(fn(int $position) => $invoicings[$position], $cited));

				$this->assertReceivable($eInvoicing['number'], $hasVat ? [19.56, 17.91, 1.65] : [19.56, 19.56, 0.0], $accountingMode === FinancialYear::ACCOUNTING and $accountingType === FinancialYear::CASH, $label.' / '.$name);

			}

		});

	}

	/**
	 * Deux finales dues à la même clôture : chaque règlement d'acompte compte pour la sienne. La première a 20,00 et 10,00
	 * d'acomptes papier, la seconde 20,00, dont le client doit encore 29,56, soit 27,07 et 2,49 de taxe.
	 */
	public function testTwoElectronicFinalsOweTheirOwnRest(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) {

			$this->restart();

			$eSaleFirst = $this->playDeposits($hasVat, [[20.00, FALSE], [10.00, FALSE]]);
			$eSaleSecond = $this->playDeposits($hasVat, [[20.00, FALSE]]);

			$eInvoicingFirst = $this->createElectronicFinal($eSaleFirst);
			$eInvoicingSecond = $this->createElectronicFinal($eSaleSecond);

			$isExpected = ($accountingMode === FinancialYear::ACCOUNTING and $accountingType === FinancialYear::CASH);

			$this->assertReceivable($eInvoicingFirst['number'], $hasVat ? [19.56, 17.91, 1.65] : [19.56, 19.56, 0.0], $isExpected, $label.' / première finale');
			$this->assertReceivable($eInvoicingSecond['number'], $hasVat ? [29.56, 27.07, 2.49] : [29.56, 29.56, 0.0], $isExpected, $label.' / seconde finale');

		});

	}

	/**
	 * L'inverse : la finale est restée papier, son acompte est passé par la plateforme. Son règlement ne nomme que l'acompte,
	 * et la liste de la finale (`invoice.deposits`) le retrouve.
	 */
	public function testAPaperFinalOwesWhatItsDepositsLeave(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) {

			foreach(['acompte électronique' => [[30.00, TRUE]], 'acomptes papier et électronique' => [[20.00, FALSE], [10.00, TRUE]], 'acompte papier' => [[30.00, FALSE]]] as $name => $deposits) {

				$this->restart();

				$eInvoice = $this->setInvoiceGenerated($this->createInvoice($this->playDeposits($hasVat, $deposits)));

				$this->assertReceivable($eInvoice['number'], $hasVat ? [19.56, 17.91, 1.65] : [19.56, 19.56, 0.0], $accountingMode === FinancialYear::ACCOUNTING and $accountingType === FinancialYear::CASH, $label.' / '.$name);

			}

		});

	}

	/**
	 * La vente de novembre, ses acomptes importés, et l'horloge au jour de sa finale.
	 *
	 * @param ?\Closure $beforeImport Reçoit chaque facture d'acompte
	 */
	private function playDeposits(bool $hasVat, array $deposits, ?\Closure $beforeImport = NULL): \selling\Sale {

		$this->setClock('2026-11-10 12:00:00');

		$eSale = $this->createDepositSale($hasVat);

		// Sans build() : le décor livre la vente du jour, et celle-ci l'est à la date de sa finale
		\selling\Sale::model()->update($eSale, ['deliveredAt' => '2026-12-20']);

		foreach($deposits as [$amount, $isElectronic]) {

			$eInvoice = $this->createDeposit($eSale, $amount, $isElectronic);

			if($beforeImport !== NULL) {
				$beforeImport($eInvoice);
			}

		}

		$this->import('2026-11-01');

		$this->setClock('2026-12-20 12:00:00');

		return $eSale;

	}

	/** @param array{float, float, float} $due le TTC, le hors taxe et la taxe de la créance, quand la tenue en constate une */
	private function assertReceivable(string $document, array $due, bool $isExpected, string $label): void {

		$this->import('2026-12-01');

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$eFinancialYear = FinancialYearLib::getByDate('2026-12-20');
		$eStructure = $this->getStructureAccounting();
		$eStructure['eFinancialYear'] = $eFinancialYear;

		$candidates = array_values(array_filter(
			ClosingAccrualLib::getCandidates($eStructure, $eFinancialYear, \account\AccountLib::deferred($eStructure, $eFinancialYear)),
			fn(array $candidate) => $candidate['document'] === $document
		));

		$this->assertEquals(
			$isExpected ? [$due] : [],
			array_map(fn(array $candidate) => [$candidate['amountIncludingVat'], $candidate['amountExcludingVat'], $candidate['vat']], $candidates),
			$label.' : '.($isExpected ? 'la créance est le reste à payer' : 'aucune créance à constater')
		);

	}

}
?>
