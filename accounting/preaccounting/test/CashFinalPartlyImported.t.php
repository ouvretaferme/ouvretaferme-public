<?php
namespace preaccounting;

/**
 * Le règlement en espèces d'une finale à acompte, dont les deux lignes du cahier, une par taux, n'entrent pas ensemble en comptabilité.
 * La vente a 120,00 € à 20 % et 211,00 € à 5,5 % : 100,00 € et 20,00 €, puis 200,00 € et 11,00 €. L'acompte et le solde en paient chacun
 * la moitié, 165,50 € dont 15,50 € de taxe. La ligne à 20 % est de 50,00 € et 10,00 €, celle à 5,5 % de 100,00 € et 5,50 €.
 *
 * Lancement : dev/test package=preaccounting file=CashFinalPartlyImported
 */
class CashFinalPartlyImportedTest extends DepositInvoicingFixtureTest {

	private const array CLASSES = ['44571' => '44571', '70' => '70', '4191' => '4191', '44587' => '44587', '5' => '5'];
	private const string ACCOUNT = '707';
	private const string ACCOUNT_UNKNOWN = '70900000';

	/** Un compte manque à l'article d'un taux au premier import, puis il est donné : la vente entre une fois. Le livre des recettes n'en demande pas. */
	public function testAnAccountIsMissingAtOneRate(): void {

		$this->eachFinal(function(string $label, bool $isElectronic, float $vatRate, bool $isAccounting) {

			$eSale = $this->playFinal($isElectronic, $vatRate);
			$this->importAll();
			$this->assertEquals($isAccounting === FALSE, $this->getWhole($isAccounting) === $this->getBalances(self::CLASSES), $label.' : la ligne attend son compte, sauf au livre');

			$this->giveAccount($eSale);
			$this->importAll();

			$this->assertWhole($label, $isAccounting);

		});

	}

	/** La ligne d'un taux est encore en brouillon au premier import, puis elle est validée. */
	public function testOneLineIsADraft(): void {

		$this->eachFinal(function(string $label, bool $isElectronic, float $vatRate, bool $isAccounting) {

			$this->playFinal($isElectronic);
			$this->setLine($vatRate, ['status' => \cash\Cash::DRAFT]);
			$this->importAll();
			$this->assertFalse($this->getWhole($isAccounting) === $this->getBalances(self::CLASSES), $label.' : la ligne est en brouillon');

			$this->setLine($vatRate, ['status' => \cash\Cash::VALID]);
			$this->importAll();

			$this->assertWhole($label, $isAccounting);

		});

	}

	/**
	 * En trésorerie, la ligne reste en brouillon. L'avance est soldée sans l'attendre, la taxe est celle de l'acompte et de la ligne
	 * importée, et la clôture attend celle du cahier. Validé ensuite, le brouillon complète la vente.
	 */
	public function testTheDraftIsNeverValidated(): void {

		$this->eachFinal(function(string $label, bool $isElectronic, float $vatRate, bool $isAccounting, bool $isAccrual) {

			if($isAccounting === FALSE or $isAccrual) {
				return;
			}

			$this->playFinal($isElectronic);
			$this->setLine($vatRate, ['status' => \cash\Cash::DRAFT]);
			$this->importAll();

			[$amountExcludingVat, $vat] = ($vatRate === 20.0) ? [100.00, 5.50] : [50.00, 10.00];

			$this->assertEquals(
				['44571' => 15.50 + $vat, '70' => $amountExcludingVat + 150.00, '4191' => 0.00, '44587' => 0.00],
				$this->getBalances(array_diff_key(self::CLASSES, ['5' => TRUE])),
				$label.' : la taxe des lignes importées, sans celle du brouillon'
			);

			$this->assertEquals(1, \financialYear\ClosingLib::getRegistersToClose(\financialYear\FinancialYearLib::getOpenFinancialYearByDate('2026-07-10'))->count(), $label.' : le cahier du brouillon arrête la clôture');

			$this->setLine($vatRate, ['status' => \cash\Cash::VALID]);
			$this->importAll();

			$this->assertWhole($label.', brouillon validé', $isAccounting);

		});

	}

	/**
	 * La vente change de taux, la pièce propre attend la seconde ligne, puis le cahier est désactivé : cette ligne n'entrera plus. La
	 * pièce propre solde l'avance sans elle, et n'écrit pas la taxe qui lui manque.
	 */
	public function testTheRegisterIsDeactivated(): void {

		$this->eachRateChanged(function(string $label, float $vatRate) {

			[$amountExcludingVat, $vat] = ($vatRate === 20.0) ? [100.00, 5.50] : [50.00, 10.00];
			$classes = array_diff_key(self::CLASSES, ['5' => TRUE]);

			$this->assertEquals(
				['44571' => 15.50 + $vat, '70' => $amountExcludingVat, '4191' => 165.50, '44587' => -15.50],
				$this->getBalances($classes),
				$label.' : l\'avance attend la seconde ligne'
			);

			$this->setLine($vatRate, ['status' => \cash\Cash::VALID]);
			\cash\Register::model()->update($this->getRegister(), ['status' => \cash\Register::INACTIVE]);
			$this->import('2026-07-01');

			$this->assertEquals(
				['44571' => 15.50 + $vat, '70' => $amountExcludingVat + 150.00, '4191' => 0.00, '44587' => 0.00],
				$this->getBalances($classes),
				$label.' : l\'avance est soldée sans la seconde ligne'
			);

		});

	}

	/** Les deux lignes entrent ensemble. */
	public function testBothLinesAreImportedTogether(): void {

		$this->eachFinal(function(string $label, bool $isElectronic, float $vatRate, bool $isAccounting) {
			$this->playFinal($isElectronic);
			$this->importAll();
			$this->assertWhole($label, $isAccounting);
		});

	}

	/** L'acompte au cahier paie toute la vente, une de ses lignes est en brouillon quand la finale s'importe, puis elle est validée. */
	public function testTheDepositIsPartlyImported(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode) {

			if($hasVat === FALSE) {
				return;
			}

			foreach([20.0, 5.5] as $vatRate) {

				$this->restart();
				$this->setClock('2026-06-10 12:00:00');
				$eSale = $this->createTwoRates();
				$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 331.00, $this->getMethod());
				$this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePayment));
				$this->register(\cash\Cash::SELL_INVOICE, $ePayment);
				$this->setLine($vatRate, ['status' => \cash\Cash::DRAFT], '2026-06-10');
				$this->import('2026-06-01');
				$this->importCash();

				$this->setClock('2026-07-10 12:00:00');
				$this->setInvoiceGenerated($this->createInvoice($eSale));
				$this->import('2026-07-01');

				$this->setClock('2026-06-10 12:00:00');
				$this->setLine($vatRate, ['status' => \cash\Cash::VALID], '2026-06-10');
				$this->importCash();
				$this->setClock('2026-07-10 12:00:00');
				$this->import('2026-07-01');

				$this->assertWhole($label.', acompte au cahier, ligne à '.$vatRate.' %', $accountingMode === \financialYear\FinancialYear::ACCOUNTING);

			}

		});

	}

	/**
	 * Les 43,08 € de la finale : la pièce propre attend la seconde ligne, puis écrit les 12,08 € que ni l'acompte ni les lignes n'ont.
	 *
	 * Le 70 et la caisse ne sont pas comparés, parce que le produit est faux. Chaque ligne importée après le changement se répartit
	 * selon les nouveaux taux de la vente, et non selon le sien : 340,67 € ou 235,17 € au lieu de 287,92 €, et l'écriture est
	 * déséquilibrée de 52,75 €.
	 */
	public function testTheRateChangesBeforeTheSecondLine(): void {

		$this->eachRateChanged(function(string $label, float $vatRate) {

			$this->setLine($vatRate, ['status' => \cash\Cash::VALID]);
			$this->importAll();

			$this->assertEquals(['44571' => 43.08, '4191' => 0.00, '44587' => 0.00], $this->getBalances(array_diff_key(self::CLASSES, ['70' => TRUE, '5' => TRUE])), $label.' : la taxe de la finale');

		});

	}

	/**
	 * Le règlement au cahier précède la finale, et une seule de ses deux lignes est importée. La moitié des 211,00 € à 5,5 % passe
	 * ensuite à 20 % : 225,50 € à 20 % ont 37,58 € de taxe et 105,50 € à 5,5 % en ont 5,50 €, soit 43,08 €. À l'engagement, la pièce
	 * propre ne vient pas après les lignes : ces cas n'y sont pas joués.
	 */
	private function eachRateChanged(\Closure $scenario): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) use($scenario) {

			if($hasVat === FALSE or $accountingType === \financialYear\FinancialYear::ACCRUAL) {
				return;
			}

			foreach([20.0, 5.5] as $vatRate) {

				$this->restart();
				$this->setClock('2026-06-10 12:00:00');
				$eSale = $this->createSaleWithItems($this->getThreeItems(5.5), ['hasVat' => TRUE], withPayment: FALSE);
				$this->createDepositPaid($eSale, 165.50);
				$this->import('2026-06-01');

				$this->setClock('2026-07-10 12:00:00');
				$this->register(\cash\Cash::SELL_SALE, $this->createPayment(\selling\SaleLib::getById($eSale['id']), 165.50, $this->getMethod()));
				$this->setLine($vatRate, ['status' => \cash\Cash::DRAFT]);
				$this->importCash();

				$cItem = \selling\Item::model()->select(\selling\Item::getSelection())->whereSale($eSale)->getCollection();
				$this->createItems(\selling\SaleLib::getById($eSale['id']), $this->getThreeItems(20.0));

				foreach($cItem as $eItem) {
					\selling\ItemLib::delete($eItem);
				}

				$this->setInvoiceGenerated($this->createInvoice($eSale));
				$this->importAll();

				$scenario($label.', ligne à '.$vatRate.' %', $vatRate);

			}

		});

	}

	private function getThreeItems(float $vatRate): array {
		return array_map(fn(array $item) => [...$item, new \product\Product(), self::ACCOUNT], [[120.00, 20.0], [105.50, 5.5], [105.50, $vatRate]]);
	}

	private function createTwoRates(?float $vatRateMissing = NULL): \selling\Sale {

		$getAccount = fn(float $vatRate) => ($vatRate === $vatRateMissing) ? self::ACCOUNT_UNKNOWN : self::ACCOUNT;

		return $this->createSaleWithItems([
			[120.00, 20.0, new \product\Product(), $getAccount(20.0)],
			[211.00, 5.5, new \product\Product(), $getAccount(5.5)],
		], ['hasVat' => TRUE], withPayment: FALSE);

	}

	/** L'acompte de 165,50 € par virement en juin, la finale et son solde de 165,50 € au cahier en juillet. */
	private function playFinal(bool $isElectronic, ?float $vatRateMissing = NULL): \selling\Sale {

		$this->restart();
		$this->setClock('2026-06-10 12:00:00');

		$eSale = $this->createTwoRates($vatRateMissing);
		$eInvoiceDeposit = $this->createDepositPaid($eSale, 165.50);

		if($isElectronic) {
			$this->transmit($eInvoiceDeposit);
		}

		$this->import('2026-06-01');
		$this->setClock('2026-07-10 12:00:00');

		if($isElectronic) {
			$this->payFinalInRegister($this->createElectronicFinal($eSale), 165.50);
		} else {
			$eInvoice = $this->setInvoiceGenerated($this->createInvoice($eSale));
			$this->register(\cash\Cash::SELL_INVOICE, $this->createPayment(\selling\InvoiceLib::getById($eInvoice['id']), 165.50, $this->getMethod()));
		}

		return $eSale;

	}

	/** Les factures, le cahier, puis les factures : chaque bouton écrit la pièce propre des finales qui l'attendent. */
	private function importAll(): void {
		$this->import('2026-07-01');
		$this->importCash();
		$this->import('2026-07-01');
	}

	private function giveAccount(\selling\Sale $eSale): void {
		\selling\Item::model()->whereSale($eSale)->whereAccountNumber(self::ACCOUNT_UNKNOWN)->update(['accountNumber' => self::ACCOUNT]);
		\invoicing\Line::model()->whereAccountNumber(self::ACCOUNT_UNKNOWN)->update(['accountNumber' => self::ACCOUNT]);
	}

	private function getLines(string $date): \Collection {

		return \cash\Cash::model()
			->select(['id', 'vatRate'])
			->whereSource('IN', [\cash\Cash::SELL_SALE, \cash\Cash::SELL_INVOICE, \cash\Cash::INVOICING])
			->whereRegister($this->getRegister())
			->whereDate($date)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	private function setLine(float $vatRate, array $values, string $date = '2026-07-10'): void {
		$eCash = $this->getLines($date)->find(fn(\cash\Cash $eCash) => (float)$eCash['vatRate'] === $vatRate, limit: 1, default: new \cash\Cash());
		$this->assertTrue($eCash->notEmpty(), 'la ligne à '.$vatRate.' % est au cahier');
		\cash\Cash::model()->update($eCash, $values);
	}

	/** Au livre des recettes, rien n'est à la caisse. */
	private function getWhole(bool $isAccounting): array {
		return ['44571' => 31.00, '70' => 300.00, '4191' => 0.00, '44587' => 0.00, '5' => $isAccounting ? -331.00 : 0.00];
	}

	private function assertWhole(string $label, bool $isAccounting): void {
		$this->assertEquals($this->getWhole($isAccounting), $this->getBalances(self::CLASSES), $label.' : la vente entière, une fois');
	}

	private function eachFinal(\Closure $scenario): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) use($scenario) {

			if($hasVat === FALSE) {
				return;
			}

			foreach([FALSE, TRUE] as $isElectronic) {
				foreach([20.0, 5.5] as $vatRate) {
					$scenario(
						$label.', finale '.($isElectronic ? 'électronique' : 'papier').', ligne à '.$vatRate.' %',
						$isElectronic,
						$vatRate,
						$accountingMode === \financialYear\FinancialYear::ACCOUNTING,
						$accountingType === \financialYear\FinancialYear::ACCRUAL
					);
				}
			}

		});

	}

}
?>
