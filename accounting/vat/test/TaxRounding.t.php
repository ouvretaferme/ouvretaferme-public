<?php
namespace vat;

/**
 * L'arrondi à l'euro des taxes et des bases que les formulaires isolent : achats autoliquidés, cessions, retraits,
 * autoconsommation (`RawLib::roundByRate()`).
 *
 * Une taxe s'arrondit une fois, dans sa case, sur le total de ses écritures : « la TVA due au titre de chaque taux ou de
 * chaque reversement est arrondie à l'unité la plus proche » (notice 3517-AGR). Une base s'arrondit par nature et par taux.
 *
 * Test auto-contenu : écrit ses pièces sur une date isolée, dans la transaction annulée de `AccountingTest`.
 *
 * Lancement : dev/test package=vat file=TaxRounding
 */
class TaxRoundingTest extends \account\AccountingTest {

	const DATE = '2026-08-27'; // fenêtre isolée : aucune autre écriture ce jour-là

	const GOODS = '602';
	const SERVICES = '613';

	private \financialYear\FinancialYear $eFinancialYear;

	public function init(): void {

		parent::init();

		// Les déclarations lisent le pays, le régime et l'assujettissement : la structure entière
		$this->eStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(static::STRUCTURE)
			->get();

	}

	public function setUp(): void {

		parent::setUp();

		// Les écritures portent leur auteur, l'utilisateur connecté, que la ligne de commande n'a pas
		\user\ConnectionLib::setOnline(\asset\AssetFixtureTest::getUserByStructure($this->eStructure));

		$this->eFinancialYear = $this->findFinancialYearByYear('2026');

	}

	/**
	 * Joue le scénario sur les trois formulaires, en engagement, en trésorerie et au livre des recettes. Une structure non
	 * assujettie n'a pas de déclaration.
	 */
	private function eachForm(\Closure $scenario): void {

		if($this->assertDecorPresent($this->eFinancialYear->notEmpty(), 'un exercice 2026 sur la structure '.static::STRUCTURE) === FALSE) {
			return;
		}

		$played = 0;

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($scenario, &$played) {

			if($hasVat === FALSE) {
				return;
			}

			$accountingTypes = match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => [\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::CASH],
				\financialYear\FinancialYear::CASH_RECEIPTS => [\financialYear\FinancialYear::CASH],
			};

			foreach($accountingTypes as $accountingType) {

				$this->applyRegime($this->eFinancialYear, $accountingMode, $hasVat, $accountingType);

				foreach([Declaration::CA3, Declaration::CA12, Declaration::CA12A] as $cerfa) {

					$this->reset();
					$this->setVatSettings($cerfa);
					$scenario($cerfa, $accountingMode, $cerfa.' '.$accountingMode.' '.$accountingType);
					$played++;

				}

			}

		});

		$this->reset();
		$this->assertEquals(9, $played, 'trois formulaires, trois tenues');

	}

	/** Le régime de TVA du formulaire. Sans build() : l'écran le refuserait sur un exercice qui a des déclarations. */
	private function setVatSettings(string $cerfa): void {

		[$vatSystem, $vatFrequency] = match($cerfa) {
			Declaration::CA3 => [\financialYear\FinancialYear::REEL_NORMAL, \financialYear\FinancialYear::MONTHLY],
			Declaration::CA12 => [\financialYear\FinancialYear::REEL_SIMPLIFIE, \financialYear\FinancialYear::ANNUALLY],
			Declaration::CA12A => [\financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, \financialYear\FinancialYear::ANNUALLY],
		};

		$this->eFinancialYear->merge(['vatSystem' => $vatSystem, 'vatFrequency' => $vatFrequency]);

		\financialYear\FinancialYear::model()
			->select('vatSystem', 'vatFrequency')
			->update($this->eFinancialYear);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** Écriture de masse hors Lib : les pièces ne sortent qu'au rollback de la méthode, et le cas suivant doit repartir sans elles. */
	private function reset(): void {
		\journal\Operation::model()->whereDate(self::DATE)->delete();
	}

	private function write(string $accountNumber, float $amount, float $vatRate, string $vatRule, string $hash, \journal\Operation $eOperationLinked = new \journal\Operation()): \journal\Operation {

		return \journal\OperationLib::createFromValues([
			'financialYear' => $this->eFinancialYear['id'],
			'date' => self::DATE,
			'description' => 'Arrondi',
			'hash' => $hash,
			'accountNumber' => $accountNumber,
			'accountLabel' => \account\AccountLabelLib::pad($accountNumber),
			'amount' => abs($amount),
			'type' => $amount > 0 ? \journal\Operation::DEBIT : \journal\Operation::CREDIT,
			'vatRate' => $vatRate,
			'vatRule' => $vatRule,
		] + ($eOperationLinked->empty() ? [] : ['operation' => $eOperationLinked['id']]));

	}

	private function generateHash(): string {
		return \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
	}

	/** Un achat autoliquidé, ou son avoir quand la taxe est négative : la charge, sa taxe déductible et sa taxe due. */
	private function writePurchase(string $accountNumber, float $tax, float $vatRate = 20.0, ?float $base = NULL): void {

		$hash = $this->generateHash();

		$eOperation = $this->write($accountNumber, $base ?? round($tax * 100 / $vatRate, 2), $vatRate, \journal\Operation::VAT_AUTO_LIQUIDATION, $hash);
		$this->write(\account\AccountSetting::VAT_DEDUCTIBLE_INTRACOM_CLASS, $tax, 0.0, \journal\Operation::VAT_AUTO_LIQUIDATION, $hash, $eOperation);
		$this->write(\account\AccountSetting::VAT_TO_PAY_INTRACOM_CLASS, -$tax, 0.0, \journal\Operation::VAT_AUTO_LIQUIDATION, $hash, $eOperation);

	}

	/** Un produit et sa taxe collectée, ou son avoir quand la taxe est négative. */
	private function writeSale(string $accountNumber, float $tax, string $hash, float $vatRate = 20.0): \journal\Operation {

		$eOperation = $this->write($accountNumber, -round($tax * 100 / $vatRate, 2), $vatRate, \journal\Operation::VAT_STD, $hash);
		$this->write(\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, -$tax, $vatRate, \journal\Operation::VAT_STD, $hash, $eOperation);

		return $eOperation;

	}

	private function getDeclaration(string $cerfa, array $data = []): Declaration {

		return new Declaration([
			'from' => self::DATE,
			'to' => self::DATE,
			'cerfa' => $cerfa,
			'refundEvent' => NULL,
			'cerfaYear' => $cerfa === Declaration::CA3 ? 2026 : 2025,
			'data' => $data,
			'financialYear' => $this->eFinancialYear,
		]);

	}

	private function getCells(string $cerfa, int $precision = 0): array {

		$search = new \Search(['minDate' => self::DATE, 'maxDate' => self::DATE, 'financialYear' => new \financialYear\FinancialYear()]);

		return VatLib::getVatDataDeclaration($this->eStructure, $this->eFinancialYear, $search, precision: $precision, input: [], eDeclaration: $this->getDeclaration($cerfa));

	}

	/** Les cases attendues, une par une, pour que l'échec nomme la sienne. */
	private function assertCells(array $expected, array $cells, string $label): void {

		foreach($expected as $field => $amount) {
			$this->assertEquals($amount, (float)($cells[$field] ?? 0.0), $label.', case '.$field);
		}

	}

	/** Les cases de la base et de la taxe d'un achat autoliquidé à 20 %, selon sa nature. */
	private function getPurchaseFields(string $cerfa, string $accountNumber): array {

		return match($cerfa) {
			Declaration::CA3 => ['0207-base', '0207'],
			Declaration::CA12 => $accountNumber === self::GOODS ? ['0207-base', '0207'] : ['0044-base', '0044'],
			Declaration::CA12A => $accountNumber === self::GOODS ? ['0031-base', '0031'] : ['0044-base', '0044'],
		};

	}

	/**
	 * Douze taxes de 10,40 font 124,80, donc 125 et pas 120. Dix de 0,40 font 4, et pas 0. La taxe déduite est la même :
	 * rien à payer et aucun crédit.
	 */
	public function testEveryPurchaseCounts(): void {

		foreach([self::GOODS, self::SERVICES] as $accountNumber) {

			$this->eachForm(function(string $cerfa, string $accountingMode, string $label) use($accountNumber) {

				[$fieldBase, $fieldTax] = $this->getPurchaseFields($cerfa, $accountNumber);

				foreach([[12, 10.40, 624.0, 125.0], [10, 0.40, 20.0, 4.0]] as [$number, $tax, $expectedBase, $expectedTax]) {

					$this->reset();

					for($i = 0; $i < $number; $i++) {
						$this->writePurchase($accountNumber, $tax);
					}

					$cells = $this->getCells($cerfa);
					$case = $label.' '.$accountNumber.', '.$number.' taxes de '.$tax;

					$this->assertCells([$fieldBase => $expectedBase, $fieldTax => $expectedTax, '0702' => $expectedTax, '8900' => 0.0, '0705' => 0.0], $cells, $case);

					if($cerfa === Declaration::CA3) {
						$this->assertCells([
							'0031' => $accountNumber === self::GOODS ? $expectedBase : 0.0,
							'0044' => $accountNumber === self::SERVICES ? $expectedBase : 0.0,
							'0035' => $accountNumber === self::GOODS ? $expectedTax : 0.0,
							'0979' => 0.0,
						], $cells, $case);
					}

				}

			});

		}

	}

	/** Une taxe de 40,30 et l'avoir de 10,60 : 29,70, donc 30 et pas 29. */
	public function testCreditNoteIsNotRoundedAlone(): void {

		$this->eachForm(function(string $cerfa, string $accountingMode, string $label) {

			$this->writePurchase(self::GOODS, 40.30);
			$this->writePurchase(self::GOODS, -10.60);

			[$fieldBase, $fieldTax] = $this->getPurchaseFields($cerfa, self::GOODS);

			$this->assertCells([$fieldBase => 149.0, $fieldTax => 30.0], $this->getCells($cerfa), $label);

		});

	}

	/**
	 * Une vente, un achat de biens et un achat de prestations de 10,40 de taxe chacun, au même taux. La ligne du taux de la CA3
	 * réunit les trois, 31,20, donc 31 et pas 30 ; celle du 3517-S réunit la vente et les biens, 20,80, donc 21 et pas 20.
	 */
	public function testALineWithSeveralNaturesIsRoundedOnce(): void {

		$this->eachForm(function(string $cerfa, string $accountingMode, string $label) {

			$this->writeSale('701', 10.40, $this->generateHash());
			$this->writePurchase(self::GOODS, 10.40);
			$this->writePurchase(self::SERVICES, 10.40);

			$this->assertCells(match($cerfa) {
				Declaration::CA3 => ['0207-base' => 156.0, '0207' => 31.0, '16-number' => 31.0, '0035' => 10.0, '0979' => 52.0],
				Declaration::CA12 => ['0207-base' => 104.0, '0207' => 21.0, '0044-base' => 52.0, '0044' => 10.0],
				Declaration::CA12A => ['0207-base' => 52.0, '0207' => 10.0, '0207-accounted' => 10.0, '0031' => 10.0, '0044' => 10.0],
			}, $this->getCells($cerfa), $label);

		});

	}

	/**
	 * Des biens à deux taux, 10,40 de taxe chacun. La ligne 17 de la CA3 suit les deux lignes qu'elle rappelle, 10 et 10 : sur
	 * son propre total elle dirait 21, plus que la ligne 16, et le contrôle 254 refuserait l'envoi. La ligne 13 du 3517-AGR est
	 * la seule à recevoir ces taxes, et s'arrondit sur leur total. Au centime, un avoir à l'autre taux se retranche sans laisser de
	 * décimale de plus.
	 */
	public function testGoodsAtTwoRates(): void {

		$this->eachForm(function(string $cerfa, string $accountingMode, string $label) {

			$this->writePurchase(self::GOODS, 10.40);
			$this->writePurchase(self::GOODS, 10.40, 10.0);

			$this->assertCells(match($cerfa) {
				Declaration::CA3 => ['0207' => 10.0, '0151' => 10.0, '16-number' => 20.0, '0035' => 20.0, '0031' => 156.0, '0979' => 0.0],
				Declaration::CA12 => ['0207' => 10.0, '0151' => 10.0],
				Declaration::CA12A => ['0031-base' => 156.0, '0031' => 21.0],
			}, $this->getCells($cerfa), $label);

			$this->reset();
			$this->writePurchase(self::GOODS, 40.30);
			$this->writePurchase(self::GOODS, -5.20, 10.0);

			$this->assertCells(match($cerfa) {
				Declaration::CA3 => ['0207' => 40.3, '0035' => 35.1],
				Declaration::CA12 => ['0207' => 40.3],
				Declaration::CA12A => ['0031' => 35.1],
			}, $this->getCells($cerfa, 2), $label.', au centime');

		});

	}

	/**
	 * 3,76, 20,08 et 34,66 font 58,50, qui s'arrondit à 59. Additionnés en flottants, dans n'importe quel ordre, ils donnent un
	 * peu moins, et la case dirait 58. Trois achats à un taux, puis une vente, un bien et une prestation, puis trois taux.
	 */
	public function testHalfAnEuroIsRoundedUp(): void {

		$this->eachForm(function(string $cerfa, string $accountingMode, string $label) {

			[$fieldBase, $fieldTax] = $this->getPurchaseFields($cerfa, self::GOODS);

			foreach([3.76, 20.08, 34.66] as $tax) {
				$this->writePurchase(self::GOODS, $tax);
			}

			$this->assertCells([$fieldBase => 293.0, $fieldTax => 59.0], $this->getCells($cerfa), $label.', trois achats');

			$this->reset();
			$this->writeSale('701', 3.76, $this->generateHash());
			$this->writePurchase(self::GOODS, 20.08);
			$this->writePurchase(self::SERVICES, 34.66);

			$this->assertCells(match($cerfa) {
				Declaration::CA3 => ['0207' => 59.0],
				Declaration::CA12 => ['0207' => 24.0, '0044' => 35.0],
				Declaration::CA12A => ['0207-accounted' => 4.0, '0031' => 20.0, '0044' => 35.0],
			}, $this->getCells($cerfa), $label.', trois natures');

			$this->reset();
			$this->writePurchase(self::GOODS, 3.76);
			$this->writePurchase(self::GOODS, 20.08, 10.0);
			$this->writePurchase(self::GOODS, 34.66, 5.5);

			$this->assertCells(match($cerfa) {
				Declaration::CA3 => ['0207' => 4.0, '0151' => 20.0, '0105' => 35.0, '0035' => 59.0],
				Declaration::CA12 => ['0207' => 4.0, '0151' => 20.0, '0105' => 35.0],
				Declaration::CA12A => ['0031' => 59.0],
			}, $this->getCells($cerfa), $label.', trois taux');

		});

	}

	/**
	 * Des biens achetés sur plusieurs comptes au même taux : leur base s'arrondit une fois, sur leur total. 100,40 deux fois font
	 * 200,80, donc 201 et pas 200 ; 3,76, 20,08 et 34,66 font 58,50, donc 59.
	 */
	public function testBasesOfSeveralAccountsAreRoundedOnce(): void {

		$this->eachForm(function(string $cerfa, string $accountingMode, string $label) {

			[$fieldBase, $fieldTax] = $this->getPurchaseFields($cerfa, self::GOODS);

			foreach([[[100.40, 100.40], 201.0, 40.0], [[3.76, 20.08, 34.66], 59.0, 12.0]] as [$bases, $expectedBase, $expectedTax]) {

				$this->reset();

				foreach($bases as $position => $base) {
					$this->writePurchase(['601', '602', '607'][$position], round($base * 0.2, 2), base: $base);
				}

				$this->assertCells([$fieldBase => $expectedBase, $fieldTax => $expectedTax], $this->getCells($cerfa), $label.', '.implode(' et ', $bases));

			}

		});

	}

	/** Le même demi-euro sur la TVA déductible, dont une case additionne les comptes et les taux. */
	public function testHalfAnEuroOfDeductibleTaxIsRoundedUp(): void {

		$context = ['taxes' => ['44566' => ['20.0' => ['amount' => 3.76], '10.0' => ['amount' => 20.08], '5.5' => ['amount' => 34.66]]]];

		$this->assertEquals(59.0, CerfaLib::accountTaxUnder($context, \account\AccountSetting::VAT_BUY_CLASS_PREFIX, [], 0), '58,50 à l\'euro');
		$this->assertEquals(58.50, CerfaLib::accountTaxUnder($context, \account\AccountSetting::VAT_BUY_CLASS_PREFIX, [], 2), '58,50 au centime');

	}

	/**
	 * Sans aucune vente, la ligne A1 de la CA3 vaut 0 : elle est ce qui reste du cadre B une fois les achats retirés. Deux
	 * natures au même taux, puis deux taux d'une même nature : arrondies ligne par ligne, ces bases lui donneraient -1.
	 */
	public function testPurchasesLeaveNothingInSales(): void {

		$this->eachForm(function(string $cerfa, string $accountingMode, string $label) {

			if($cerfa !== Declaration::CA3) {
				return;
			}

			$this->writePurchase(self::GOODS, 20.12, base: 100.60);
			$this->writePurchase(self::SERVICES, 20.12, base: 100.60);

			$this->assertCells(['0207-base' => 202.0, '0031' => 101.0, '0044' => 101.0, '0979' => 0.0, '0207' => 40.0], $this->getCells($cerfa), $label.', deux natures');

			$this->reset();
			$this->writePurchase(self::GOODS, 20.08, base: 100.40);
			$this->writePurchase(self::GOODS, 10.04, 10.0, base: 100.40);

			$this->assertCells(['0207-base' => 100.0, '0151-base' => 100.0, '0031' => 200.0, '0979' => 0.0], $this->getCells($cerfa), $label.', deux taux');

		});

	}

	/**
	 * Un avoir de 0,30 de taxe sur les ventes, à côté de 10,60 de taxe autoliquidée : 10,30, donc 10 à payer. L'avoir
	 * passe en déduction pour l'euro que l'arrondi lui donne, et le total reste juste.
	 */
	public function testSmallSaleCreditNoteBesidePurchase(): void {

		$this->eachForm(function(string $cerfa, string $accountingMode, string $label) {

			$this->writeSale('701', -0.30, $this->generateHash());
			$this->writePurchase(self::GOODS, 10.60);

			if($cerfa === Declaration::CA12A) {
				$this->assertCells(['0031' => 11.0, '0207' => 0.0, '0059' => 0.0], $this->getCells($cerfa), $label);
				return;
			}

			$cells = $this->getCells($cerfa);

			$this->assertCells(['0207' => 11.0, '0059' => 1.0], $cells, $label);
			$this->assertEquals(10.0, $cells['0207'] - $cells['0059'], $label.', dû net de l\'avoir');

		});

	}

	/** Un avoir de 0,30 de taxe seul : sa case vaut 0, et non -0, que l'écran afficherait avec son signe. */
	public function testNoCellShowsMinusZero(): void {

		foreach([self::GOODS, self::SERVICES] as $accountNumber) {

			$this->eachForm(function(string $cerfa, string $accountingMode, string $label) use($accountNumber) {

				$this->writePurchase($accountNumber, -0.30, base: -0.40);

				$cells = $this->getCells($cerfa);
				$minus = array_keys(array_filter($cells, fn(mixed $value) => is_float($value) and (string)$value === '-0'));

				$this->assertEquals([], $minus, $label.' '.$accountNumber.', cases à -0');

			});

		}

	}

	/**
	 * Dix cessions, dix retraits et dix valeurs d'autoconsommation de 0,40 de taxe : 4 dans la ligne de chacun, et rien dans la
	 * ligne du taux, d'où le 3517-S et le 3517-AGR les retirent. Deux bases de 10,40 font 21, et pas 20, qu'elles soient au même
	 * taux ou que l'une soit à l'ancien taux de 19,6 %, déclaré dans la ligne du taux en vigueur le plus proche.
	 */
	public function testDisposalsWithdrawalsAndSelfConsumption(): void {

		$this->eachForm(function(string $cerfa, string $accountingMode, string $label) {

			foreach([
				'cessions' => ['757', '0970'],
				'retraits' => ['757', '0980'],
				'autoconsommation' => ['73', '0980'],
			] as $nature => [$accountNumber, $field]) {

				foreach([
					'dix de 0,40' => [array_fill(0, 10, [0.40, 20.0]), 20.0],
					'deux de 2,08' => [array_fill(0, 2, [2.08, 20.0]), 21.0],
					'deux taux' => [[[2.08, 20.0], [2.04, 19.6]], 21.0],
				] as $amounts => [$sales, $expectedBase]) {

					$this->reset();
					$hash = $this->generateHash();

					if($nature === 'autoconsommation') {
						$this->createSelfConsumption($hash);
					}

					foreach($sales as [$tax, $vatRate]) {

						$eOperation = $this->writeSale($accountNumber, $tax, $hash, $vatRate);

						if($nature === 'retraits') {
							$this->attach($eOperation, $this->createAsset(\asset\Asset::WITHDRAWAL), \journal\OperationAsset::DISPOSAL);
						}

					}

					$this->assertCells($cerfa === Declaration::CA3
						? ['0207-base' => $expectedBase, '0207' => 4.0, '0981' => $expectedBase, '0979' => 0.0]
						: ['0207-base' => 0.0, '0207' => 0.0, $field.'-base' => $expectedBase, $field => 4.0],
					$this->getCells($cerfa), $label.', '.$nature.', '.$amounts);

				}

			}

		});

	}

	/** Dix cessions dont la taxe attendait et devient exigible au règlement : leur bascule seule, 4 dans la ligne des cessions. */
	public function testDisposalsSettledLater(): void {

		$this->eachForm(function(string $cerfa, string $accountingMode, string $label) {

			for($i = 0; $i < 10; $i++) {

				$hash = $this->generateHash();

				$this->write(\account\AccountSetting::VAT_SELL_PENDING_CLASS, 0.40, 0.0, \journal\Operation::VAT_STD_COLLECTED, $hash);
				$eOperation = $this->write(\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, -0.40, 20.0, \journal\Operation::VAT_STD_COLLECTED, $hash);

				$this->attach($eOperation, $this->createAsset(\asset\Asset::SALE), \journal\OperationAsset::SETTLEMENT);

			}

			$this->assertCells($cerfa === Declaration::CA3
				? ['0207-base' => 20.0, '0207' => 4.0, '0981' => 20.0, '0979' => 0.0]
				: ['0207-base' => 0.0, '0207' => 0.0, '0970-base' => 20.0, '0970' => 4.0],
			$this->getCells($cerfa), $label);

		});

	}

	/** Au livre des recettes, dix apports puis dix retraits que seule leur fiche porte : 4 dans leur ligne. */
	public function testSheetsWithoutOperation(): void {

		$this->eachForm(function(string $cerfa, string $accountingMode, string $label) {

			if($accountingMode !== \financialYear\FinancialYear::CASH_RECEIPTS) {
				return;
			}

			foreach([\asset\Asset::CONTRIBUTION => '0970', \asset\Asset::WITHDRAWAL => '0980'] as $disposalReason => $field) {

				$assets = [];

				for($i = 0; $i < 10; $i++) {
					$assets[] = $this->createAsset($disposalReason, 2.0)['id'];
				}

				$this->assertCells($cerfa === Declaration::CA3
					? ['0207-base' => 20.0, '0207' => 4.0, '0981' => 20.0, '0979' => 0.0]
					: [$field.'-base' => 20.0, $field => 4.0],
				$this->getCells($cerfa), $label.', '.$disposalReason);

				\asset\Asset::model()->whereId('IN', $assets)->delete();

			}

		});

	}

	/**
	 * Une cession du jour et une cession réglée plus tard, 10,40 chacune, à côté d'une vente de 2,00 : 20,80 font 21 et pas 20,
	 * et la taxe de la vente, 0,40, reste à 0 dans la ligne du taux une fois celle des cessions retirée.
	 */
	public function testDisposalsOfBothOriginsBesideASale(): void {

		$this->eachForm(function(string $cerfa, string $accountingMode, string $label) {

			$this->writeSale('757', 2.08, $this->generateHash());
			$this->writeSale('701', 0.40, $this->generateHash());

			$hash = $this->generateHash();

			$this->write(\account\AccountSetting::VAT_SELL_PENDING_CLASS, 2.08, 0.0, \journal\Operation::VAT_STD_COLLECTED, $hash);
			$eOperation = $this->write(\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, -2.08, 20.0, \journal\Operation::VAT_STD_COLLECTED, $hash);

			$this->attach($eOperation, $this->createAsset(\asset\Asset::SALE), \journal\OperationAsset::SETTLEMENT);

			$this->assertCells($cerfa === Declaration::CA3
				? ['0207-base' => 23.0, '0207' => 5.0, '0981' => 21.0, '0979' => 2.0]
				: ['0207-base' => 2.0, '0207' => 0.0, '0970-base' => 21.0, '0970' => 4.0],
			$this->getCells($cerfa), $label);

			if($cerfa === Declaration::CA12A) {
				// 4,56 au 4457 moins 4,16 de cessions : arrondi avant la soustraction, le repère du taux afficherait 1
				$this->assertEquals(0.0, $this->getCells($cerfa)['0207-accounted'] ?? NULL, $label.', la taxe du compte à côté de la ligne');
			}

		});

	}

	/** Au livre des recettes, 0,40 de taxe au journal et 0,40 sur une fiche sans écriture : 0,80 font 1 dans leur ligne, et pas 0. */
	public function testASheetBesideAnOperation(): void {

		$this->eachForm(function(string $cerfa, string $accountingMode, string $label) {

			if($accountingMode !== \financialYear\FinancialYear::CASH_RECEIPTS) {
				return;
			}

			foreach([\asset\Asset::CONTRIBUTION => '0970', \asset\Asset::WITHDRAWAL => '0980'] as $disposalReason => $field) {

				$this->reset();

				$eOperation = $this->writeSale('757', 0.40, $this->generateHash());
				$assets = [$this->createAsset($disposalReason, 2.0)['id']];

				if($disposalReason === \asset\Asset::WITHDRAWAL) {

					$eAsset = $this->createAsset(\asset\Asset::WITHDRAWAL);
					$this->attach($eOperation, $eAsset, \journal\OperationAsset::DISPOSAL);
					$assets[] = $eAsset['id'];

				}

				$this->assertCells($cerfa === Declaration::CA3
					? ['0207-base' => 4.0, '0207' => 1.0, '0981' => 4.0, '0979' => 0.0]
					: ['0207-base' => 0.0, '0207' => 0.0, $field.'-base' => 4.0, $field => 1.0],
				$this->getCells($cerfa), $label.', '.$disposalReason);

				\asset\Asset::model()->whereId('IN', $assets)->delete();

			}

		});

	}

	/**
	 * Une déclaration enregistrée quand la taxe s'arrondissait achat par achat : 120 au lieu de 125. L'écran et l'envoi comparent
	 * la photo à la comptabilité et nomment la case, et la liquidation solde le 4452 au centime, l'écart de 5 allant au 758.
	 */
	public function testDeclarationSavedBefore(): void {

		$this->eachForm(function(string $cerfa, string $accountingMode, string $label) {

			for($i = 0; $i < 12; $i++) {
				$this->writePurchase(self::GOODS, 10.40);
			}

			[, $fieldTax] = $this->getPurchaseFields($cerfa, self::GOODS);

			// La ligne 17 de la CA3 rappelle la taxe des biens
			$fields = ($cerfa === Declaration::CA3) ? [$fieldTax, '0035'] : [$fieldTax];

			$search = new \Search(['minDate' => self::DATE, 'maxDate' => self::DATE, 'financialYear' => new \financialYear\FinancialYear()]);
			$eDeclaration = $this->getDeclaration($cerfa);
			$eDeclaration['collectedData'] = array_fill_keys($fields, 120.0) + VatLib::getCollectedData($this->eStructure, $this->eFinancialYear, $search, 0, $eDeclaration);

			foreach(['l\'écran' => FALSE, 'l\'envoi' => TRUE] as $reader => $sending) {

				$changes = VatLib::getAccountingChanges($this->eStructure, $search, $eDeclaration, sending: $sending);
				$this->assertEquals(array_fill_keys($fields, [120.0, 125.0]), array_map(fn(array $change) => [$change['before'], $change['after']], $changes), $label.', les cases que nomme '.$reader);

			}

			$eDeclaration['data'] = $eDeclaration->getCerfaClass()::compute(
				VatLib::getContext($this->eStructure, $this->eFinancialYear, $search) + ['refundMinimum' => 0],
				[$fieldTax => 120.0],
			);

			$cOperation = VatLib::generateOperationsFromDeclaration($this->eStructure, $eDeclaration)['cOperation'];
			$signed = [];

			foreach($cOperation as $eOperation) {
				$signed[$eOperation['accountNumber']] = round(($signed[$eOperation['accountNumber']] ?? 0.0) + ($eOperation['type'] === \journal\Operation::DEBIT ? 1 : -1) * $eOperation['amount'], 2);
			}

			$this->assertEquals(124.80, $signed[\account\AccountSetting::VAT_TO_PAY_INTRACOM_CLASS] ?? 0.0, $label.', le 4452 soldé');
			$this->assertEquals(-124.80, $signed[\account\AccountSetting::VAT_DEDUCTIBLE_INTRACOM_CLASS] ?? 0.0, $label.', le 445662 soldé');
			$this->assertEquals(-5.0, $signed[\account\AccountSetting::PRODUCT_OTHER_CLASS] ?? 0.0, $label.', l\'écart au 758');
			$this->assertEquals(0.0, VatLib::getOperationsBalance($cOperation), $label.', liquidation équilibrée');

		});

	}

	/**
	 * Une fiche sortie du bilan à la date du cas. Sans build() : le panneau Céder ne laisse pas choisir un état et son motif
	 * sans écrire la pièce, que ce décor pose à part ou veut absente.
	 */
	private function createAsset(string $disposalReason, ?float $amountSold = NULL): \asset\Asset {

		$eAsset = new \asset\Asset([
			'accountNumber' => '2154',
			'accountLabel' => \account\AccountLabelLib::pad('2154'),
			'value' => 100.0,
			'description' => 'Arrondi',
			'economicMode' => \asset\Asset::LINEAR,
			'economicDuration' => 60,
			'fiscalMode' => \asset\Asset::LINEAR,
			'fiscalDuration' => 60,
			'acquisitionDate' => '2024-01-01',
			'startDate' => '2024-01-01',
			'endDate' => '2028-12-31',
			'endedDate' => self::DATE,
			'disposalReason' => $disposalReason,
			'amountSold' => $amountSold,
			'vatRate' => 20.0,
			'status' => \asset\Asset::SOLD,
		]);

		\asset\Asset::model()->insert($eAsset);

		return $eAsset;

	}

	/** Le lien que la sortie pose entre son écriture et la fiche, écrit ici sans le geste qui l'accompagne. */
	private function attach(\journal\Operation $eOperation, \asset\Asset $eAsset, string $mode): void {

		$eOperationAsset = new \journal\OperationAsset([
			'operation' => $eOperation,
			'asset' => $eAsset,
			'amount' => $eOperation['amount'],
			'mode' => $mode,
		]);

		\journal\OperationAsset::model()->insert($eOperationAsset);

	}

	/**
	 * Le relevé d'autoconsommation dont le groupe d'écritures porte `$hash` : sans lui, le 73 n'est pas reconnu. Sans build() : le
	 * formulaire demande un client de la structure et ses produits, que la lecture du 73 n'ouvre pas.
	 */
	private function createSelfConsumption(string $hash): void {

		\financialYear\SelfConsumption::model()->whereFinancialYear($this->eFinancialYear)->wherePeriodEnd(self::DATE)->delete();

		$eSelfConsumption = new \financialYear\SelfConsumption([
			'financialYear' => $this->eFinancialYear,
			'customer' => new \selling\Customer(['id' => 1]),
			'vatRate' => 20.0,
			'periodEnd' => self::DATE,
			'value' => 20.0,
			'hash' => $hash,
		]);

		\financialYear\SelfConsumption::model()->insert($eSelfConsumption);

	}

}
?>
