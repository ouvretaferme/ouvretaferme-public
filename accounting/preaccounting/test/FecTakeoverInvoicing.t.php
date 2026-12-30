<?php
namespace preaccounting;

/**
 * La pièce propre de la reprise des acomptes d'une finale passée par la plateforme agréée (`FecTakeoverLib::generate()`).
 * La plateforme rend des lignes sans compte : le produit repris va au compte de l'article que chaque ligne désigne. L'import
 * d'un mois écrit la pièce de toute finale de l'exercice qui l'attend, et une erreur sur l'une d'elles l'annule en entier.
 *
 * Montants posés à la main. La vente vaut 331,00 TTC : un article de 211,00 à 5,5 %, au 701 (200,00 et 11,00 de taxe), et un
 * article de 120,00 à 20 %, au 707 (100,00 et 20,00). L'acompte en est la moitié, 165,50 : 100,00 et 5,50 à 5,5 %, 50,00 et
 * 10,00 à 20 %, soit 150,00 et 15,50. La finale garde l'autre moitié à régler. Sans TVA, le produit est le TTC.
 *
 * Chaque cas se joue aux débits et aux encaissements à l'engagement, en trésorerie et au livre des recettes, assujettie ou
 * non, sauf la finale soldée par ses acomptes, jouée hors engagement seulement : c'est là qu'elle attend une pièce propre.
 *
 * Lancement : dev/test package=preaccounting file=FecTakeoverInvoicing
 */
class FecTakeoverInvoicingTest extends DepositInvoicingFixtureTest {

	private const ACCOUNT_REDUCED = '701';
	private const ACCOUNT_NORMAL = '707';

	private const CLASSES = [
		'advance' => \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS,
		'vatAdvance' => \account\AccountSetting::VAT_TO_REGULATE_DEPOSIT_CLASS,
		'vat' => \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT,
		'vatPending' => \account\AccountSetting::VAT_SELL_PENDING_CLASS,
		'sold' => \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS,
		'soldReduced' => self::ACCOUNT_REDUCED,
		'soldNormal' => self::ACCOUNT_NORMAL,
	];

	/** La finale est réglée le mois d'après : la pièce reprend l'acompte en juin, le règlement écrit le reste en juillet. */
	public function testAFinalNotPaidYet(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType, string $vatChargeability) {

			$isAccrual = ($accountingType === \financialYear\FinancialYear::ACCRUAL);
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			$eSale = $this->startWithDeposits($hasVat, [165.50]);

			$this->setClock('2026-06-10 12:00:00');
			$eInvoicingFinal = $this->createElectronicFinal($eSale);
			$this->import('2026-06-01');

			if($isAccrual and $hasVat and $vatChargeability === \structure\Configuration::CASH) {
				$expected = self::getExpected($isCashReceipts, 15.50, 200.00, 100.00, vatPending: 15.50);
			} else if($isAccrual) {
				$expected = self::getWhole($isCashReceipts, $hasVat);
			} else {
				$expected = self::getHalf($isCashReceipts, $hasVat);
			}

			$this->assertEquals($expected, $this->getBalances(self::CLASSES), $label.' : l\'acompte repris, la finale à régler');
			$this->assertPiece($isAccrual ? [] : ['2026-06-10'], $eInvoicingFinal, $label);

			$this->setClock('2026-07-05 12:00:00');
			$this->payFinal($eInvoicingFinal, 165.50);
			$this->import('2026-07-01');

			$this->assertEquals(self::getWhole($isCashReceipts, $hasVat), $this->getBalances(self::CLASSES), $label.' : la vente entière une fois la finale réglée');

		});

	}

	/** Les acomptes soldent la finale, qui n'aura jamais de règlement. À l'engagement, elle n'attend pas de pièce propre. */
	public function testAFinalCoveredByItsDeposits(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) {

			if($accountingType === \financialYear\FinancialYear::ACCRUAL) {
				return;
			}

			$eSale = $this->startWithDeposits($hasVat, [165.50, 165.50]);

			$this->setClock('2026-06-10 12:00:00');
			$eInvoicingFinal = $this->createElectronicFinal($eSale);
			$this->import('2026-06-01');

			$this->assertEquals(self::getWhole($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS, $hasVat), $this->getBalances(self::CLASSES), $label.' : la vente entière');
			$this->assertPiece(['2026-06-10'], $eInvoicingFinal, $label);

		});

	}

	/**
	 * Le règlement est importé depuis la vente avant que la finale existe, et passe à elle avec son empreinte : elle est déjà
	 * en comptabilité sans sa reprise. La pièce s'écrit à l'import d'un mois où cette vente n'a plus rien.
	 */
	public function testAFinalImportedBeforeTheNextMonth(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode) {

			$eSale = $this->startWithDeposits($hasVat, [165.50]);

			$this->paySale($eSale, 165.50);
			$this->import('2026-05-01', 'sale');

			$this->setClock('2026-06-10 12:00:00');
			$eInvoicingFinal = $this->createElectronicFinal($eSale);

			$this->setClock('2026-07-05 12:00:00');
			$this->import('2026-07-01');

			$this->assertEquals(self::getWhole($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS, $hasVat), $this->getBalances(self::CLASSES), $label.' : la vente entière');
			$this->assertPiece(['2026-06-10'], $eInvoicingFinal, $label);

		});

	}

	/**
	 * La finale est réglée au cahier de caisse. À l'engagement, sa pièce n'entre jamais (`FecLib::acceptAccrualDocument()`) et
	 * la pièce propre porte la reprise. Dans les autres tenues, c'est la ligne du cahier.
	 */
	public function testAFinalPaidInTheRegister(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) {

			$eSale = $this->startWithDeposits($hasVat, [165.50]);
			$this->getRegister();

			$this->setClock('2026-06-10 12:00:00');
			$eInvoicingFinal = $this->createElectronicFinal($eSale);
			$this->payFinalInRegister($eInvoicingFinal, 165.50);

			$this->import('2026-06-01');
			$this->importCash();

			$this->assertEquals(self::getWhole($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS, $hasVat), $this->getBalances(self::CLASSES), $label.' : la vente entière');
			$this->assertPiece(($accountingType === \financialYear\FinancialYear::ACCRUAL) ? ['2026-06-10'] : [], $eInvoicingFinal, $label);

		});

	}

	/** La vente et ses acomptes passés par la plateforme, réglés et importés en mai. */
	private function startWithDeposits(bool $hasVat, array $amounts): \selling\Sale {

		$this->restart();
		$this->setClock('2026-05-10 12:00:00');

		$this->openAccount(self::ACCOUNT_REDUCED, 'Produits à taux réduit du décor');
		$this->openAccount(self::ACCOUNT_NORMAL, 'Produits à taux normal du décor');

		$eSale = $this->createSaleWithItems([
			[211.00, $hasVat ? 5.5 : 0.0, new \product\Product(), self::ACCOUNT_REDUCED],
			[120.00, $hasVat ? 20.0 : 0.0, new \product\Product(), self::ACCOUNT_NORMAL],
		], ['hasVat' => $hasVat], withPayment: FALSE);

		foreach($amounts as $amount) {
			$this->transmit($this->createDepositPaid($eSale, $amount));
		}

		$this->import('2026-05-01');

		return $eSale;

	}

	/** Les dates des écritures de la pièce propre de la finale, aucune quand une autre pièce porte la reprise. */
	private function assertPiece(array $dates, \invoicing\Invoicing $eInvoicingFinal, string $label): void {

		$found = \journal\Operation::model()
			->whereDocument($eInvoicingFinal['number'].FecTakeoverLib::DOCUMENT_SUFFIX)
			->getColumn('date');

		$this->assertEquals($dates, array_values(array_unique($found)), $label.' : la date de la pièce propre');

	}

	private static function getWhole(bool $isCashReceipts, bool $hasVat): array {
		return $hasVat ? self::getExpected($isCashReceipts, 31.00, 200.00, 100.00) : self::getExpected($isCashReceipts, 0.0, 211.00, 120.00);
	}

	private static function getHalf(bool $isCashReceipts, bool $hasVat): array {
		return $hasVat ? self::getExpected($isCashReceipts, 15.50, 100.00, 50.00) : self::getExpected($isCashReceipts, 0.0, 105.50, 60.00);
	}

	/** Les soldes attendus une fois l'acompte repris. Le livre des recettes écrit toute vente au 70. */
	private static function getExpected(bool $isCashReceipts, float $vat, float $soldReduced, float $soldNormal, float $vatPending = 0.0): array {

		return [
			'advance' => 0.0,
			'vatAdvance' => 0.0,
			'vat' => $vat,
			'vatPending' => $vatPending,
			'sold' => round($soldReduced + $soldNormal, 2),
			'soldReduced' => $isCashReceipts ? 0.0 : $soldReduced,
			'soldNormal' => $isCashReceipts ? 0.0 : $soldNormal,
		];

	}

}
?>
