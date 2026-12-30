<?php
namespace preaccounting;

/**
 * La finale électronique d'une vente dont l'acompte a été rendu en partie, ou en deux fois. Chaque avoir est une facture à lui,
 * que la finale reprend avec l'acompte : le compte des avances et sa taxe reviennent à zéro, et la taxe déclarée est celle de la
 * vente.
 *
 * La vente de 66,20 porte 42,20 à 5,5 % et 24,00 à 20 %, soit 2,20 et 4,00 de taxe. L'acompte de 30,00 en porte 1,00 et 1,81.
 * L'avoir de 20,00 reprend 0,67 et 1,21 : il reste 0,33 et 0,60 en mai, et la finale déclare en juin 1,87 et 3,40.
 *
 * Lancement : dev/test package=preaccounting file=FinalAfterPartialCreditNote
 */
class FinalAfterPartialCreditNoteTest extends PaperDepositFixtureTest {

	/** Les avoirs de l'acompte, et la taxe par mois et par taux une fois la finale réglée. */
	const CREDITS = [
		'un avoir partiel' => [[20.00], ['2026-05 à 5.5' => 0.33, '2026-05 à 20' => 0.60, '2026-06 à 5.5' => 1.87, '2026-06 à 20' => 3.40]],
		'deux avoirs, le second du reste' => [[20.00, 10.00], ['2026-06 à 5.5' => 2.20, '2026-06 à 20' => 4.00]],
	];

	public function testThePaperCreditNotesOfAPaperDeposit(): void {
		$this->assertTaken(FALSE, FALSE);
	}

	public function testTheElectronicCreditNotesOfAPaperDeposit(): void {
		$this->assertTaken(FALSE, TRUE);
	}

	public function testTheElectronicCreditNotesOfAnElectronicDeposit(): void {
		$this->assertTaken(TRUE, TRUE);
	}

	/** Les avoirs de mai s'importent avant la finale de juin, ou après elle. */
	private function assertTaken(bool $isDepositElectronic, bool $isCreditElectronic): void {

		$this->eachKeeping(function(string $label, bool $hasVat) use($isDepositElectronic, $isCreditElectronic) {

			foreach(self::CREDITS as $name => [$amounts, $vat]) {

				foreach(['avant la finale' => TRUE, 'après la finale' => FALSE] as $order => $isBefore) {

					$labelScene = $label.' / '.$name.', importé '.$order;

					$this->restart();

					$this->setClock('2026-05-10 12:00:00');
					$eSale = $this->createSaleWithItems([[42.20, $hasVat ? 5.5 : 0.0], [24.00, $hasVat ? 20.0 : 0.0]], ['hasVat' => $hasVat], withPayment: FALSE);
					$eInvoiceDeposit = $this->createDeposit($eSale, 30.00, $isDepositElectronic);
					$this->import('2026-05-01');

					$this->setClock('2026-05-20 12:00:00');

					foreach($amounts as $amount) {

						$eInvoiceCredit = $this->createCreditNote($eInvoiceDeposit, $amount);

						if($isCreditElectronic) {
							$this->returnCreditNote($this->transmit($eInvoiceCredit));
						}

					}

					if($isBefore) {

						$this->import('2026-05-01');

						$left = round(30.00 - array_sum($amounts), 2);
						$vatLeft = $hasVat ? round(array_sum(array_filter($vat, fn($key) => str_starts_with($key, '2026-05'), ARRAY_FILTER_USE_KEY)), 2) : 0.0;
						$this->assertEquals(self::balances(advance: $left, vatAdvance: -$vatLeft, vat: $vatLeft), $this->getBalances(self::CLASSES, 2026), $labelScene.' : ce qui reste de l\'acompte');

					}

					$this->setClock('2026-06-10 12:00:00');
					$eInvoicingFinal = $this->createElectronicFinal($eSale);
					$this->assertEquals(round(36.20 + array_sum($amounts), 2), $eInvoicingFinal['invoice']['netPriceIncludingVat'], $labelScene.' : le reste à payer');
					$this->payFinal($eInvoicingFinal, round(36.20 + array_sum($amounts), 2));
					$this->import('2026-06-01');

					if($isBefore === FALSE) {
						$this->import('2026-05-01');
						$this->import('2026-06-01');
					}

					$this->assertEquals($hasVat ? self::balances(vat: 6.20, sold: 60.00) : self::balances(sold: 66.20), $this->getBalances(self::CLASSES, 2026), $labelScene.' : la vente entière, une fois');
					$this->assertEquals($hasVat ? $vat : [], $this->getVatByMonth(), $labelScene.' : la taxe déclarée');

				}

			}

		});

	}

	/**
	 * La taxe collectée par mois et par taux, au taux de l'écriture qu'elle suit, ou au sien quand elle n'en suit aucune, comme
	 * dans la déclaration.
	 *
	 * @return array<string, float>
	 */
	private function getVatByMonth(): array {

		$amounts = [];

		foreach(\journal\Operation::model()
			->select(['date', 'type', 'amount', 'vatRate', 'operation' => ['vatRate']])
			->whereId('>', $this->operationLast)
			->whereAccountLabel('LIKE', \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT.'%')
			->sort(['date' => SORT_ASC])
			->getCollection() as $eOperation) {

			$key = substr($eOperation['date'], 0, 7).' à '.(float)($eOperation['operation']->empty() ? $eOperation['vatRate'] : $eOperation['operation']['vatRate']);
			$amounts[$key] = round(($amounts[$key] ?? 0.0) + (($eOperation['type'] === \journal\Operation::CREDIT) ? 1 : -1) * $eOperation['amount'], 2);

		}

		return array_filter($amounts, fn(float $amount) => $amount !== 0.0);

	}

}
?>
