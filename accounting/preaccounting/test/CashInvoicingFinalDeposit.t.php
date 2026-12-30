<?php
namespace preaccounting;

/**
 * Une finale électronique réglée au cahier de caisse, dont l'acompte est réglé au cahier ou en banque, et passé ou non par la
 * plateforme. L'acompte réglé au cahier sur la vente s'écrit en vente, sa taxe au 44571 : la ligne de caisse de la finale n'a que
 * la taxe du reste à payer (`FecInvoicingLib::getDepositTakeover()`), comme son règlement en banque.
 *
 * Montants posés à la main. Une vente de 200 €, dont 100 € d'acompte :
 * - à 20 %, 33,33 € de taxe, dont 16,67 € à l'acompte et 16,66 € au reste ;
 * - 100 € à 5,5 % et 100 € à 20 %, 5,21 + 16,67 = 21,88 €. L'acompte a la moitié de chaque taxe, 2,61 + 8,34 €, et le reste
 *   2,60 + 8,33 € ;
 * - la même, l'acompte tout à 5,5 %, soit 5,22 € : le reste a 5,21 - 5,22 = -0,01 € à 5,5 %, et les 16,67 € du taux de 20 %.
 * Un premier règlement de 40 € a 40 % de la taxe du reste, à chaque taux, et le second ce qui en reste. Quel que soit le chemin, la
 * vente finit à sa taxe, et rien ne reste au 4191, au 44587 ni au 44588.
 *
 * Lancement : dev/test package=preaccounting file=CashInvoicingFinalDeposit
 */
class CashInvoicingFinalDepositTest extends DepositInvoicingFixtureTest {

	private const CLASSES = ['44571' => '44571', '44587' => '44587', '44588' => '44588', '4191' => '4191'];

	private const ONCE = 'en une fois';
	private const TWICE = 'en deux fois';
	private const THEN_BANK = 'cahier puis banque';

	private const ONE_RATE = [[200.00, 20.0]];
	private const TWO_RATES = [[100.00, 5.5], [100.00, 20.0]];

	/** Les lignes de la vente à l'acompte puis à la finale, la taxe de la finale, puis celle de chaque ligne du cahier, par taux. */
	private const SALES = [
		'un taux' => [self::ONE_RATE, self::ONE_RATE, 33.33, [
			self::ONCE => [[20.0, 16.66]],
			self::TWICE => [[20.0, 6.66], [20.0, 10.00]],
			self::THEN_BANK => [[20.0, 6.66]],
		]],
		'deux taux' => [self::TWO_RATES, self::TWO_RATES, 21.88, [
			self::ONCE => [[5.5, 2.60], [20.0, 8.33]],
			self::TWICE => [[5.5, 1.04], [20.0, 3.33], [5.5, 1.56], [20.0, 5.00]],
			self::THEN_BANK => [[5.5, 1.04], [20.0, 3.33]],
		]],
		'deux taux, acompte à 5,5 %' => [[[200.00, 5.5]], self::TWO_RATES, 21.88, [
			self::ONCE => [[5.5, -0.01], [20.0, 16.67]],
			self::TWICE => [[5.5, 0.0], [20.0, 6.67], [5.5, -0.01], [20.0, 10.00]],
			self::THEN_BANK => [[5.5, 0.0], [20.0, 6.67]],
		]],
	];

	/**
	 * L'acompte validé au cahier, pas encore importé : la taxe que son import écrit, puis celle de la finale. L'import relit la vente
	 * du jour. L'acompte de 100 € tout à 5,5 %, 5,22 €, sur la vente passée à deux taux n'écrit donc que la moitié de 5,21 €, soit
	 * 2,61 €. La finale retire ce qui est écrit : 5,21 - 2,61 = 2,60 € à 5,5 %, et les 16,67 € du taux de 20 %, 21,88 € en tout. Le jour
	 * où l'import écrira les 5,22 € de la ligne, la finale aura -0,01 € et 16,67 €, comme après un acompte déjà importé.
	 */
	private const NOT_IMPORTED = [
		'un taux' => [16.67, [[20.0, 16.66]]],
		'deux taux' => [10.95, [[5.5, 2.60], [20.0, 8.33]]],
		'deux taux, acompte à 5,5 %' => [2.61, [[5.5, 2.60], [20.0, 16.67]]],
	];

	public function testFinalInTheRegister(): void {
		$this->checkFinal([self::ONCE => [100.00], self::TWICE => [40.00, 60.00]]);
	}

	/** Le premier règlement au cahier, le second par virement. */
	public function testFinalInTheRegisterThenInBank(): void {
		$this->checkFinal([self::THEN_BANK => [40.00]], bank: 60.00);
	}

	/** La ligne de l'acompte est validée au cahier et pas encore importée : la finale lit la taxe que son import écrira (NOT_IMPORTED). */
	public function testDepositNotImported(): void {
		$this->checkFinal([self::ONCE => [100.00]], isDepositImported: FALSE);
	}

	/**
	 * L'acompte est validé au cahier et pas encore importé, puis la vente perd le taux de 5,5 %. Sa ligne n'écrira aucune taxe à ce
	 * taux, et la finale n'en retire aucune :
	 * - la vente à 5,5 % passée à 20 % : la finale a ses 33,33 € ;
	 * - 100 € à 5,5 % et 100 € à 20 % passés à 200 € à 20 % : la ligne à 20 % écrira 16,67 €, et la finale a 16,66 €.
	 *
	 * La taxe est juste, le reste ne l'est pas encore. L'import de la ligne au taux disparu débite la caisse sans rien créditer : 100 €
	 * de la vente à un taux, 50 € de celle à deux taux. Il manque donc 100 € à la vente à un taux, 66,67 € au lieu de 166,67 €, et la
	 * clôture refuse l'écriture déséquilibrée. Au livre des recettes, cette ligne reste à importer. Ces montants sont faux et connus :
	 * le lot ligne-caisse-taux-disparu les corrige et change ces attentes.
	 */
	public function testDepositRateGone(): void {

		$this->eachKeeping(function(string $label, bool $hasVat) {

			if($hasVat === FALSE) {
				return;
			}

			foreach(['un taux' => [[[200.00, 5.5]], 33.33], 'deux taux' => [self::TWO_RATES, 16.66]] as $labelSale => [$itemsBefore, $vat]) {
				foreach([TRUE, FALSE] as $isElectronic) {
					foreach([TRUE, FALSE] as $isFinalInRegister) {

						$labelCase = $label.', '.$labelSale.', acompte '.($isElectronic ? 'électronique' : 'papier').', finale '.($isFinalInRegister ? 'au cahier' : 'en banque');

						$eInvoicingFinal = $this->createFinalAfterDeposit($itemsBefore, self::ONE_RATE, $isElectronic, isDepositInRegister: TRUE, isDepositImported: FALSE);

						if($isFinalInRegister) {
							$this->payFinalInRegister($eInvoicingFinal, 100.00);
							$this->assertEquals([[20.0, $vat]], $this->getVatByLine($eInvoicingFinal), $labelCase.' : la taxe au cahier');
						} else {
							$this->payFinal($eInvoicingFinal, 100.00);
						}

						$this->import('2026-06-01');
						$this->importCash();
						$this->setClock('2026-05-28 12:00:00');
						$this->importCash();
						$this->setClock('2026-06-10 12:00:00');
						$this->import('2026-06-01');
						$this->importCash();

						$this->assertEquals(['44571' => 33.33, '44587' => 0.0, '44588' => 0.0, '4191' => 0.0], $this->getBalances(self::CLASSES), $labelCase);

						$isLedger = str_starts_with($label, 'livre des recettes') === FALSE;

						$this->assertEquals([
							'vente' => ($labelSale === 'un taux') ? 66.67 : 166.67,
							'caisse' => $isLedger ? ($isFinalInRegister ? -200.0 : -100.0) : 0.0,
						], $this->getBalances(['vente' => '7', 'caisse' => '5113']), $labelCase.' : la vente et la caisse, montants connus et faux');

						$this->assertEquals($isLedger ? 0 : 1, \cash\Cash::model()
							->whereSource(\cash\Cash::SELL_SALE)
							->whereVatRate(5.5)
							->whereAccountingHash(NULL)
							->count(), $labelCase.' : la ligne au taux disparu, à importer ou non');

					}
				}
			}

		});

	}

	/** Deux acomptes, 60 € au cahier (10,00 €) et 40 € par virement (6,67 €) : 33,33 - 16,67 = 16,66 € au reste. */
	public function testTwoDeposits(): void {

		$this->eachKeeping(function(string $label, bool $hasVat) {

			foreach([TRUE, FALSE] as $isElectronic) {

				$this->restart();
				$this->setClock('2026-05-10 12:00:00');

				$eSale = $this->createSaleWithItems(self::ONE_RATE, ['hasVat' => $hasVat], withPayment: FALSE);
				$this->getRegister();

				$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 60.00, $this->getMethod());
				$this->register(\cash\Cash::SELL_SALE, $ePayment);

				foreach([$this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePayment)), $this->createDepositPaid($eSale, 40.00)] as $eInvoiceDeposit) {
					if($isElectronic) {
						$this->transmit($eInvoiceDeposit);
					}
				}

				$this->import('2026-05-01');
				$this->importCash();

				$this->setClock('2026-06-10 12:00:00');
				$eInvoicingFinal = $this->createElectronicFinal(\selling\SaleLib::getById($eSale['id']));
				$this->payFinalInRegister($eInvoicingFinal, 100.00);

				$this->import('2026-06-01');
				$this->importCash();

				$labelCase = $label.', acomptes '.($isElectronic ? 'électroniques' : 'papier');

				$this->assertEquals([[$hasVat ? 20.0 : 0.0, $hasVat ? 16.66 : 0.0]], $this->getVatByLine($eInvoicingFinal), $labelCase.' : la taxe au cahier');
				$this->assertEquals(['44571' => $hasVat ? 33.33 : 0.0, '44587' => 0.0, '44588' => 0.0, '4191' => 0.0], $this->getBalances(self::CLASSES), $labelCase);

			}

		});

	}

	/** La ligne de l'acompte est supprimée du cahier avant d'être validée : la finale reprend l'acompte par sa facture, à la même taxe. */
	public function testDepositLineDeleted(): void {

		$this->eachKeeping(function(string $label, bool $hasVat) {

			if($hasVat === FALSE) {
				return;
			}

			foreach([TRUE, FALSE] as $isElectronic) {

				$this->restart();
				$this->setClock('2026-05-10 12:00:00');

				$eSale = $this->createSaleWithItems(self::ONE_RATE, ['hasVat' => TRUE], withPayment: FALSE);
				$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 100.00, $this->getMethod());

				$this->setAdminOnline();
				\cash\SuggestionLib::import(\cash\RegisterLib::getById($this->getRegister()['id']), \cash\Cash::SELL_SALE, $ePayment['id']);
				$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePayment));

				if($isElectronic) {
					$this->transmit($eInvoiceDeposit);
				}

				\cash\CashLib::delete(\cash\Cash::model()->select(\cash\Cash::getSelection())->wherePayment($ePayment)->get());

				$this->setClock('2026-06-10 12:00:00');
				$eInvoicingFinal = $this->createElectronicFinal(\selling\SaleLib::getById($eSale['id']));
				$this->payFinalInRegister($eInvoicingFinal, 100.00);

				$this->assertEquals([[20.0, 16.66]], $this->getVatByLine($eInvoicingFinal), $label.', acompte '.($isElectronic ? 'électronique' : 'papier'));

			}

		});

	}

	/**
	 * Une ligne validée quand le cahier ne lisait pas l'acompte a la taxe de toute la finale, 33,33 € au lieu de 16,66 €. L'import n'y
	 * touche pas : la structure l'a signée, et l'écart se corrige par une écriture.
	 */
	public function testLineValidatedBefore(): void {

		$this->eachKeeping(function(string $label, bool $hasVat) {

			if($hasVat === FALSE) {
				return;
			}

			$eInvoicingFinal = $this->createFinalAfterDeposit(self::ONE_RATE, self::ONE_RATE, isElectronic: TRUE, isDepositInRegister: TRUE);

			$eMethod = $this->getMethod();
			$ePayment = $this->createPaymentOnInvoicing($eInvoicingFinal, 100.00, new \bank\Cashflow(), ['method' => $eMethod, 'methodName' => $eMethod['name']]);
			$eRegister = \cash\RegisterLib::getById($this->getRegister()['id']);

			\cash\SuggestionLib::importCreate(new \cash\Cash([
				'register' => $eRegister,
				'date' => \Clock::date(),
				'source' => \cash\Cash::INVOICING,
				'type' => \cash\Cash::CREDIT,
				'invoicing' => $eInvoicingFinal,
				'payment' => $ePayment,
				'amountIncludingVat' => 100.00,
				'amountExcludingVat' => 66.67,
				'vat' => 33.33,
				'vatRate' => 20.0,
				'description' => 'Ligne validée avant',
			]));
			\cash\CashLib::validateUntilDate($eRegister, \Clock::date());

			$this->import('2026-06-01');
			$this->importCash();

			$this->assertEquals([[20.0, 33.33]], $this->getVatByLine($eInvoicingFinal), $label);

		});

	}

	private function checkFinal(array $settlements, float $bank = 0.0, bool $isDepositImported = TRUE): void {

		$this->eachKeeping(function(string $label, bool $hasVat) use($settlements, $bank, $isDepositImported) {

			foreach(self::SALES as $labelSale => [$itemsBefore, $items, $vat, $vatByLine]) {
				foreach([TRUE, FALSE] as $isElectronic) {
					foreach($isDepositImported ? [TRUE, FALSE] : [TRUE] as $isDepositInRegister) {
						foreach($settlements as $labelSettlement => $amounts) {

							$labelCase = $label.', '.$labelSale.', acompte '.($isElectronic ? 'électronique' : 'papier').' '.($isDepositInRegister ? 'au cahier' : 'en banque').', finale '.$labelSettlement;

							$eInvoicingFinal = $this->createFinalAfterDeposit($itemsBefore, $items, $isElectronic, $isDepositInRegister, $isDepositImported);

							foreach($amounts as $amount) {
								$this->payFinalInRegister($eInvoicingFinal, $amount);
							}

							$lines = $isDepositImported ? $vatByLine[$labelSettlement] : self::NOT_IMPORTED[$labelSale][1];

							$this->assertEquals($hasVat ? $lines : [], $hasVat ? $this->getVatByLine($eInvoicingFinal) : array_filter($this->getVatByLine($eInvoicingFinal), fn(array $line) => $line[1] !== 0.0), $labelCase.' : la taxe au cahier');

							if($bank !== 0.0) {
								$this->payFinal($eInvoicingFinal, $bank);
							}

							if($isDepositImported === FALSE) {
								$this->setClock('2026-05-28 12:00:00');
								$this->importCash();
								$this->assertEquals($hasVat ? self::NOT_IMPORTED[$labelSale][0] : 0.0, $this->getBalances(self::CLASSES)['44571'], $labelCase.' : la taxe que l\'import de l\'acompte écrit');
								$this->setClock('2026-06-10 12:00:00');
							}

							$this->import('2026-06-01');
							$this->importCash();

							$this->assertEquals(['44571' => $hasVat ? $vat : 0.0, '44587' => 0.0, '44588' => 0.0, '4191' => 0.0], $this->getBalances(self::CLASSES), $labelCase);

						}
					}
				}
			}

		});

	}

	/** Un acompte de 100 € de mai, importé ou non, puis la finale électronique de juin. */
	private function createFinalAfterDeposit(array $itemsBefore, array $items, bool $isElectronic, bool $isDepositInRegister, bool $isDepositImported = TRUE): \invoicing\Invoicing {

		$this->restart();
		$this->setClock('2026-05-10 12:00:00');

		$eSale = $this->createSaleWithItems($itemsBefore, ['hasVat' => \structure\Structure::getConnected()->conf()['hasVat']], withPayment: FALSE);
		$this->getRegister();

		if($isDepositInRegister) {
			$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 100.00, $this->getMethod());
			$this->register(\cash\Cash::SELL_SALE, $ePayment);
			$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePayment));
		} else {
			$eInvoiceDeposit = $this->createDepositPaid($eSale, 100.00);
		}

		if($isElectronic) {
			$this->transmit($eInvoiceDeposit);
		}

		if($isDepositImported) {
			$this->import('2026-05-01');
			$this->importCash();
		}

		if($itemsBefore !== $items) {

			$cItemBefore = \selling\Item::model()
				->select(\selling\Item::getSelection())
				->whereSale($eSale)
				->getCollection();

			$this->createItems(\selling\SaleLib::getById($eSale['id']), $items);

			foreach($cItemBefore as $eItem) {
				\selling\ItemLib::delete($eItem);
			}

		}

		$this->setClock('2026-06-10 12:00:00');

		return $this->createElectronicFinal(\selling\SaleLib::getById($eSale['id']));

	}

	/** Le taux et la taxe de chaque ligne du cahier qui règle la finale. */
	private function getVatByLine(\invoicing\Invoicing $eInvoicing): array {

		$lines = [];

		foreach(\cash\Cash::model()
			->select(['vatRate', 'vat'])
			->whereInvoicing($eInvoicing)
			->sort(['id' => SORT_ASC])
			->getCollection() as $eCash) {
			$lines[] = [(float)$eCash['vatRate'], (float)$eCash['vat']];
		}

		return $lines;

	}

}
?>
