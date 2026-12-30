<?php
namespace vat;

/**
 * La base et la taxe déclarées, taux par taux, d'un règlement importé avant la facture qu'il paie
 * (\preaccounting\FecPaymentLib::isAdvancePayment()). La CA3 lit la taxe au 44571, et le 3517-AGR la calcule, base × taux :
 * une base au mauvais taux y fausse la taxe, même quand le 44571 est juste.
 *
 * Montants posés à la main. 100 € à 5,5 % ont 94,79 € de base et 5,21 € de taxe, 100 € à 20 % en ont 83,33 € et 16,67 €. Tout
 * est reçu en décembre, l'acompte compris, et la facture est de janvier : décembre déclare la vente entière et janvier rien.
 *
 * Lancement : dev/test package=vat file=FinalAdvanceDeclaration
 */
class FinalAdvanceDeclarationTest extends \preaccounting\SaleVatFixtureTest {

	private const DATE_DEPOSIT = '2026-12-05';
	private const DATE_ADVANCE = '2026-12-15';
	private const DATE_INVOICE = '2027-01-20';

	/**
	 * La base et la taxe à 5,5 %, puis à 20 %, sur la CA3 comme sur le 3517-AGR, et la taxe déduite à part, où va celle d'un taux
	 * dont la base est négative (`CerfaLib::carryCreditNotes()`).
	 */
	private const FIELDS = ['0105-base', '0105', '0207-base', '0207', '0059'];

	private const REDUCED = [100.00, 5.5, \selling\Item::GOOD, self::FARM];
	private const NORMAL = [100.00, 20.0, \selling\Item::SERVICE, self::SERVICE];

	/**
	 * L'acompte n'a payé qu'un des deux taux de la facture : le règlement de décembre prend le prix de chacun que l'acompte a
	 * laissé, et non la moitié des deux.
	 *
	 * - 50 € à 5,5 %, soit 47,39 et 2,61 € : restent 47,40 et 2,60 €, puis 83,33 et 16,67 €.
	 * - 50 € à 20 %, soit 41,67 et 8,33 € : restent 94,79 et 5,21 €, puis 41,66 et 8,34 €.
	 * - 100 € à 5,5 %, tout ce taux : restent 83,33 et 16,67 €.
	 */
	public function testDepositAtOneRate(): void {

		$this->eachKeeping(function(string $label) {

			foreach([
				'50 € à 5,5 %' => [[200.00, 5.5, \selling\Item::GOOD, self::FARM], 50.00, [150.00]],
				'50 € à 5,5 %, en deux fois' => [[200.00, 5.5, \selling\Item::GOOD, self::FARM], 50.00, [60.00, 90.00]],
				'50 € à 20 %' => [[200.00, 20.0, \selling\Item::SERVICE, self::SERVICE], 50.00, [150.00]],
				'100 € à 5,5 %' => [self::REDUCED, 100.00, [100.00]],
			] as $labelDeposit => [$itemBefore, $deposit, $advances]) {

				$this->restart();
				$before = $this->getDeclarations();

				$eSale = $this->sale(self::DATE_INVOICE, [$itemBefore]);
				$this->deposit(self::DATE_DEPOSIT, $eSale, $deposit);
				$this->replaceItems($eSale, [self::REDUCED, self::NORMAL]);
				$this->payBeforeTheInvoice($this->invoice(self::DATE_INVOICE, $eSale), $advances);

				$this->assertEquals([
					'CA3' => ['2026-12' => [94.79, 5.21, 83.33, 16.67, 0.0], '2027-01' => [0.0, 0.0, 0.0, 0.0, 0.0]],
					'3517-AGR' => ['2026-12' => [94.79, 5.21, 83.33, 16.67, 0.0], '2027-01' => [0.0, 0.0, 0.0, 0.0, 0.0]],
				], $this->getDeclared($before), $label.', acompte de '.$labelDeposit);

			}

		});

	}

	/**
	 * L'acompte de 100 € à 5,5 % est réglé au cahier de caisse, qui l'écrit en vente. Rien n'en est repris au 4191 : la facture et le
	 * règlement de décembre ne lisent que sa taxe, et se partagent encore à moitié entre les deux taux. La facture reprend ce
	 * que ce règlement a déclaré, sa base à 5,5 % comprise, qui n'a pourtant aucune taxe.
	 *
	 * Limite : 94,79 + 50,00 = 144,79 € de base à 5,5 % au lieu de 94,79 €, et 33,33 € à 20 % au lieu de 83,33 €. La CA3 déclare les
	 * 21,88 € dus, et le 3517-AGR 14,63 €. Reçus après la facture, les 100 € donnent les mêmes bases.
	 */
	public function testDepositPaidInTheRegister(): void {

		$this->eachKeeping(function(string $label) {

			$this->restart();
			$before = $this->getDeclarations();

			$eSale = $this->sale(self::DATE_INVOICE, [self::REDUCED]);

			$this->setClock(self::DATE_DEPOSIT.' 12:00:00');
			$ePayment = $this->createPayment($eSale, 100.00, $this->getMethod());

			$eRegister = \cash\RegisterLib::getById($this->getRegister()['id']);
			$this->setAdminOnline();
			\cash\SuggestionLib::import($eRegister, \cash\Cash::SELL_SALE, $ePayment['id']);
			\cash\CashLib::validateUntilDate($eRegister, \Clock::date());

			// Sans build() : la facture d'acompte du décor est datée du jour
			\selling\Invoice::model()->update($this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePayment)), ['date' => self::DATE_DEPOSIT]);
			$this->importCash();

			$this->replaceItems($eSale, [self::REDUCED, self::NORMAL]);
			$this->payBeforeTheInvoice($this->invoice(self::DATE_INVOICE, $eSale), [100.00]);

			$this->assertEquals([
				'CA3' => ['2026-12' => [144.79, 5.21, 33.33, 16.67, 0.0], '2027-01' => [0.0, 0.0, 0.0, 0.0, 0.0]],
				'3517-AGR' => ['2026-12' => [144.79, 7.96, 33.33, 6.67, 0.0], '2027-01' => [0.0, 0.0, 0.0, 0.0, 0.0]],
			], $this->getDeclared($before), $label);

		});

	}

	/**
	 * Après un acompte de 50 € à 5,5 %, 60 € sont importés depuis la vente, qui ne lit pas l'acompte, et 90 € depuis la facture. Les
	 * premiers se partagent à moitié entre les deux taux, au lieu de 20 et 40 €.
	 *
	 * Limite : 10 € sont déclarés à 5,5 % au lieu de 20 %, soit 104,79 et 73,33 € de base en décembre. La CA3 déclare les 21,88 € dus,
	 * et le 3517-AGR 20,43 €. Sous les débits, la facture de janvier ajoute ces 10 € à 20 % et les retire à 5,5 % : le
	 * 3517-AGR déclare 2,00 € de plus et en déduit 0,55 € à la ligne 20, soit 21,88 € sur les deux mois.
	 */
	public function testFirstAdvanceImportedFromTheSale(): void {

		$this->eachKeeping(function(string $label, string $vatChargeability) {

			$this->restart();
			$before = $this->getDeclarations();

			$eSale = $this->sale(self::DATE_INVOICE, [[200.00, 5.5, \selling\Item::GOOD, self::FARM]]);
			$this->deposit(self::DATE_DEPOSIT, $eSale, 50.00);
			$this->replaceItems($eSale, [self::REDUCED, self::NORMAL]);

			$this->reconcile(self::DATE_ADVANCE, $eSale, 60.00);
			$this->import(self::DATE_ADVANCE, 'sale');
			$this->payBeforeTheInvoice($this->invoice(self::DATE_INVOICE, $eSale), [90.00]);

			$isRestored = ($vatChargeability === \structure\Configuration::DEBIT);

			$this->assertEquals([
				'CA3' => ['2026-12' => [104.79, 5.21, 73.33, 16.67, 0.0], '2027-01' => [0.0, 0.0, $isRestored ? 10.0 : 0.0, 0.0, 0.0]],
				'3517-AGR' => ['2026-12' => [104.79, 5.76, 73.33, 14.67, 0.0], '2027-01' => [0.0, 0.0, $isRestored ? 10.0 : 0.0, $isRestored ? 2.0 : 0.0, $isRestored ? 0.55 : 0.0]],
			], $this->getDeclared($before), $label);

		});

	}

	/**
	 * Une vente de 120 € à 20 % et un retour de 21,10 € à 5,5 %, sans acompte. Les 98,90 € reçus en décembre en ont toute la
	 * taxe, 20,00 - 1,10 = 18,90 €, et la facture de janvier la reprend au même montant.
	 */
	public function testReturnAtAnotherRate(): void {

		$this->eachKeeping(function(string $label) {

			$this->restart();

			$eSale = $this->sale(self::DATE_INVOICE, [
				[120.00, 20.0, \selling\Item::GOOD, self::FARM],
				[-21.10, 5.5, \selling\Item::GOOD, self::FARM],
			]);
			$eInvoice = $this->invoice(self::DATE_INVOICE, $eSale);
			$payments = $this->payBeforeTheInvoice($eInvoice, [98.90]);

			$this->assertEquals(['44571' => ['2026-12' => 18.90], '44587' => ['2026-12' => -18.90, '2027-01' => 18.90]], $this->getVat([$eInvoice], $payments), $label);
			$this->assertEquals([], array_filter(array_map(fn(array $byMonth) => round(array_sum($byMonth), 2), $this->getVatOfHashes($this->getHashes([$eInvoice], $payments), '4191'))), $label.' : rien ne reste au 4191');

		});

	}

	private function eachKeeping(\Closure $scenario): void {

		foreach([
			'encaissements' => [\financialYear\FinancialYear::REEL_NORMAL, \structure\Configuration::CASH],
			'débits' => [\financialYear\FinancialYear::REEL_NORMAL, \structure\Configuration::DEBIT],
		] as $label => [$vatSystem, $vatChargeability]) {

			$this->keeping = [$vatSystem, $vatChargeability];
			$scenario($label, $vatChargeability);

		}

	}

	private array $keeping;

	private function restart(): void {

		$this->tearDown();
		$this->setUp();

		[$vatSystem, $vatChargeability] = $this->keeping;

		if($this->prepare(vatSystem: $vatSystem, vatChargeability: $vatChargeability) === FALSE) {
			throw new \Exception('Missing financial years');
		}

	}

	/**
	 * Les règlements de décembre, puis la facture, chacun importé avec son mois.
	 *
	 * @return list<\payment\Payment>
	 */
	private function payBeforeTheInvoice(\selling\Invoice $eInvoice, array $amounts): array {

		$payments = array_map(fn(float $amount) => $this->reconcile(self::DATE_ADVANCE, $eInvoice, $amount), $amounts);

		$this->import(self::DATE_ADVANCE);
		$this->import(self::DATE_INVOICE);

		return $payments;

	}

	/** Ce que la scène ajoute à chaque formulaire, par mois. */
	private function getDeclared(array $before): array {

		$declared = [];

		foreach($this->getDeclarations() as $form => $byMonth) {
			foreach($byMonth as $month => $values) {
				$declared[$form][$month] = array_map(fn(float $after, float $value) => round($after - $value, 2), $values, $before[$form][$month]);
			}
		}

		return $declared;

	}

	/** Les deux formulaires de décembre et de janvier, sur les mêmes écritures. */
	private function getDeclarations(): array {

		$declarations = [];

		foreach([self::DATE_ADVANCE, self::DATE_INVOICE] as $date) {

			$this->setClock($date.' 12:00:00');

			foreach([
				'CA3' => [\financialYear\FinancialYear::REEL_NORMAL, \financialYear\FinancialYear::MONTHLY],
				'3517-AGR' => [\financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, \financialYear\FinancialYear::ANNUALLY],
			] as $form => [$vatSystem, $vatFrequency]) {

				$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate($date, \financialYear\FinancialYearLib::getAll());
				$eFinancialYearCerfa = (clone $eFinancialYear)->merge(['vatSystem' => $vatSystem, 'vatFrequency' => $vatFrequency]);

				$values = VatLib::getVatDataDeclaration(
					$this->getStructureAccounting(),
					$eFinancialYear,
					VatLib::getSearchForPeriod(substr($date, 0, 7).'-01', substr($date, 0, 7).'-31'),
					precision: 2,
					eFinancialYearCerfa: $eFinancialYearCerfa,
				);

				$declarations[$form][substr($date, 0, 7)] = array_map(fn(string $field) => (float)($values[$field] ?? 0.0), self::FIELDS);

			}

		}

		return $declarations;

	}

}
?>
