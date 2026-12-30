<?php
namespace preaccounting;

/**
 * Une finale qui a déjà une facture d'acompte, et dont un autre règlement est importé avant elle, en avance
 * (FecPaymentLib::isAdvancePayment()) : dans l'exercice d'avant, ou un mois plus tôt sous l'option pour les débits. L'avance
 * n'écrit que la taxe de ce qu'elle encaisse, sa part de ce que l'acompte laisse à la finale, dont la pièce la reprend.
 *
 * Montants posés à la main. 284,30 € dont 47,38 € de taxe à 20 %, un bien de 196,80 € et un service de 87,50 €. L'acompte de
 * 100 € en a 16,67 €. Restent 184,30 € et 30,71 € de taxe, que les règlements se partagent :
 * - une avance de 55 € en paie 30,71 × 55 / 184,30 = 9,16 €, et le solde de 129,30 € les 21,55 € qui restent ;
 * - une avance des 184,30 € paie les 30,71 €, et rien ne reste ;
 * - une seconde avance de 30 € en paie 30,71 × 30 / 184,30 = 5,00 €, et le solde de 99,30 € les 16,55 € qui restent.
 *
 * Lancement : dev/test package=preaccounting file=FinalAdvance
 */
class FinalAdvanceTest extends SaleVatFixtureTest {

	/** Les dates de l'acompte, de la première avance, de la finale et du solde. */
	private const PREVIOUS_MONTH = ['2027-01-20', '2027-02-15', '2027-03-11', '2027-04-08'];
	private const PREVIOUS_YEAR = ['2026-12-05', '2026-12-15', '2027-01-20', '2027-02-10'];

	/** Le mois d'avant, sous les débits seulement : aux encaissements, la pièce du règlement fait déjà passer sa taxe. */
	public function testAdvanceOfThePreviousMonth(): void {

		$this->checkAdvances([
			'débits' => [\structure\Configuration::DEBIT, self::PREVIOUS_MONTH, [55.00], [
				'44571' => ['2027-02' => 9.16, '2027-03' => 21.55],
				'44587' => ['2027-02' => -9.16, '2027-03' => 25.83],
			]],
			'débits, deux avances' => [\structure\Configuration::DEBIT, self::PREVIOUS_MONTH, [55.00, 30.00], [
				'44571' => ['2027-02' => 14.16, '2027-03' => 16.55],
				'44587' => ['2027-02' => -14.16, '2027-03' => 30.83],
			]],
		]);

	}

	/** L'exercice d'avant, sous les débits comme aux encaissements. */
	public function testAdvanceOfThePreviousYear(): void {

		$this->checkAdvances([
			'encaissements' => [\structure\Configuration::CASH, self::PREVIOUS_YEAR, [55.00], [
				'44571' => ['2026-12' => 9.16, '2027-02' => 21.55],
				'44587' => ['2026-12' => -9.16, '2027-01' => 25.83],
				'44588' => ['2027-01' => 21.55, '2027-02' => -21.55],
			]],
			'encaissements, deux avances' => [\structure\Configuration::CASH, self::PREVIOUS_YEAR, [55.00, 30.00], [
				'44571' => ['2026-12' => 14.16, '2027-02' => 16.55],
				'44587' => ['2026-12' => -14.16, '2027-01' => 30.83],
				'44588' => ['2027-01' => 16.55, '2027-02' => -16.55],
			]],
			'débits' => [\structure\Configuration::DEBIT, self::PREVIOUS_YEAR, [55.00], [
				'44571' => ['2026-12' => 9.16, '2027-01' => 21.55],
				'44587' => ['2026-12' => -9.16, '2027-01' => 25.83],
			]],
		]);

	}

	/** Tout le net reçu avant la finale : aucun règlement ne suit, qui reprendrait une taxe écrite en trop. */
	public function testFinalPaidInAdvance(): void {

		foreach([
			'encaissements, l\'exercice d\'avant' => [\structure\Configuration::CASH, self::PREVIOUS_YEAR],
			'débits, l\'exercice d\'avant' => [\structure\Configuration::DEBIT, self::PREVIOUS_YEAR],
			'débits, le mois d\'avant' => [\structure\Configuration::DEBIT, self::PREVIOUS_MONTH],
		] as $label => [$vatChargeability, $dates]) {

			$this->tearDown();
			$this->setUp();

			if($this->prepare(vatChargeability: $vatChargeability) === FALSE) {
				return;
			}

			[$eInvoice, $payments] = $this->runAdvances($dates, [184.30], isBalanceKnown: FALSE);

			$this->assertEquals([
				'44571' => [substr($dates[1], 0, 7) => 30.71],
				'44587' => [substr($dates[1], 0, 7) => -30.71, substr($dates[2], 0, 7) => 47.38],
			], $this->getVat([$eInvoice], $payments), $label);

		}

	}

	/**
	 * L'acompte a été facturé quand la vente n'avait qu'un taux : l'avance prend, taux par taux, ce qu'il laisse à la finale.
	 * 100 € à 5,5 % ont 5,21 € de taxe et 100 € à 20 % en ont 16,67 €. L'acompte de 50 € en a facturé 2,61 € à 5,5 %, ou
	 * 8,33 € à 20 %. En deux fois, l'avance qui solde la finale prend le reste de chaque taux.
	 */
	public function testDepositAtOneRate(): void {

		$items = [
			[100.00, 5.5, \selling\Item::GOOD, self::FARM],
			[100.00, 20.0, \selling\Item::SERVICE, self::SERVICE],
		];

		foreach([
			'encaissements' => \structure\Configuration::CASH,
			'débits' => \structure\Configuration::DEBIT,
		] as $label => $vatChargeability) {

			foreach([
				'acompte à 5,5 %' => [[200.00, 5.5, \selling\Item::GOOD, self::FARM], 19.27, ['20' => 16.67, '5.5' => 2.60]],
				'acompte à 20 %' => [[200.00, 20.0, \selling\Item::SERVICE, self::SERVICE], 13.55, ['20' => 8.34, '5.5' => 5.21]],
			] as $labelDeposit => [$itemBefore, $vat, $vatByRate]) {

				foreach([[150.00], [60.00, 90.00]] as $advances) {

					$this->tearDown();
					$this->setUp();

					if($this->prepare(vatChargeability: $vatChargeability) === FALSE) {
						return;
					}

					$eInvoice = $this->invoiceAfterDeposit(self::PREVIOUS_YEAR, [$itemBefore], 50.00, $items);
					$payments = $this->settleAdvances(self::PREVIOUS_YEAR, $eInvoice, $advances, 0.0, isBalanceKnown: FALSE);

					$labelCase = $label.', '.$labelDeposit.', en '.count($advances).' avance'.(count($advances) > 1 ? 's' : '');

					$this->assertEquals(['44571' => ['2026-12' => $vat], '44587' => ['2026-12' => -$vat, '2027-01' => 21.88]], $this->getVat([$eInvoice], $payments), $labelCase);
					$this->assertEquals($vatByRate, $this->getCollectedByRate($this->getHashes([], $payments)), $labelCase.', par taux');

				}

			}

		}

	}

	/**
	 * Des avances notées avant tout import, la dernière importée d'abord, depuis la vente : elle prend le reste de la taxe au
	 * centime. Les autres, importées ensuite depuis la finale, n'ont que leur part du net, et aucun règlement ne suit. L'écart
	 * demeure au 44588 : un centime au plus par taux et par avance importée après la dernière notée. Importées dans l'ordre,
	 * elles ne laissent rien.
	 *
	 * - Un taux, 47,38 € : 16,67 € à l'acompte, 21,54 € à l'avance de 129,30 €, puis 9,16 € à celle de 55 €.
	 * - Deux taux, 20,59 et 64,17 € : 20,60 et 64,18 € collectés.
	 * - Cinq avances, 25,45 € : 4,54 € à l'acompte, 2,75 € à l'avance de 30 €, puis 4,55 € à chacune des quatre autres.
	 */
	public function testLastAdvanceImportedFirst(): void {

		foreach([
			'un taux' => [[[196.80, 20.0], [87.50, 20.0]], 100.00, [55.00, 129.30], 47.38, 0.01],
			'deux taux' => [[[395.00, 5.5], [385.00, 20.0]], 310.00, [235.00, 235.00], 84.76, -0.02],
			'cinq avances' => [[[220.00, 10.0], [60.00, 10.0]], 50.00, [50.00, 50.00, 50.00, 50.00, 30.00], 25.45, -0.04],
		] as $label => [$items, $deposit, $advances, $vat, $vatLeft]) {

			$last = array_key_last($advances);

			foreach([
				'la dernière d\'abord' => [[$last, ...range(0, $last - 1)], $vatLeft],
				'dans l\'ordre' => [range(0, $last), 0.0],
			] as $labelOrder => [$order, $vatLeftOrder]) {

				$this->tearDown();
				$this->setUp();

				if($this->prepare(vatChargeability: \structure\Configuration::CASH) === FALSE) {
					return;
				}

				$eSale = $this->sale('2027-01-20', [
					[...$items[0], \selling\Item::GOOD, self::FARM],
					[...$items[1], \selling\Item::SERVICE, self::SERVICE],
				]);
				[$eInvoiceDeposit, $ePaymentDeposit] = $this->deposit('2026-12-05', $eSale, $deposit);

				// Seule l'avance rapprochée est importée depuis la vente
				$this->setClock('2026-12-15 12:00:00');
				$payments = [];

				foreach($advances as $index => $amount) {
					$payments[] = ($index === $order[0]) ?
						$this->reconcile('2026-12-15', $eSale, $amount) :
						$this->createPayment(\selling\SaleLib::getById($eSale['id']), $amount, $this->getMethodTransfer());
				}

				$this->import('2026-12-15', 'sale');

				$eInvoice = $this->invoice('2027-01-20', $eSale);
				$this->setClock('2026-12-15 12:00:00');

				foreach(array_slice($order, 1) as $index) {
					$this->reconcileInvoicePayment($eInvoice, $advances[$index]);
					$this->import('2026-12-15');
				}

				$this->import('2027-01-20');

				$rates = count(array_unique(array_column($items, 1)));
				$max = round(0.01 * $rates * ($last - array_search($last, $order)), 2);

				$hashes = $this->getHashes([$eInvoiceDeposit, $eInvoice], [$ePaymentDeposit, ...$payments]);
				$balance = fn(string $class) => round(array_sum(array_map(array_sum(...), $this->getVatOfHashes($hashes, $class))), 2);

				$this->assertEquals($vatLeftOrder, $balance('44588'), $label.', '.$labelOrder.' : le reste au 44588');
				$this->assertTrue(abs($balance('44588')) <= $max, $label.', '.$labelOrder.' : '.$max.' € au plus');
				$this->assertEquals(round($vat - $vatLeftOrder, 2), $balance('44571'), $label.', '.$labelOrder.' : la taxe collectée');
				$this->assertEquals($vat, $balance('445'), $label.', '.$labelOrder.' : la taxe de la vente');
				$this->assertEquals(round(array_sum(array_column($items, 0)) - $vat, 2), $balance('7'), $label.', '.$labelOrder.' : le produit');
				$this->checkSettled([$eInvoiceDeposit, $eInvoice], [$ePaymentDeposit, ...$payments], $label.', '.$labelOrder);

			}

		}

	}

	/**
	 * L'acompte de 120 € a facturé 20 € de taxe à 20 %, et la vente ramenée à 211 € à 5,5 % n'en a que 11 €. Sans facture
	 * finale, l'avance de 50 € a la taxe de son taux, 50 × 5,5 / 105,5 = 2,61 €. Partager les 11 € sur les 91 € qui restent
	 * à payer lui en donnerait 6,04 €, alors que ceux de l'acompte restent dus.
	 */
	public function testAdvanceOfASaleBelowItsDeposit(): void {

		if($this->prepare(vatChargeability: \structure\Configuration::CASH) === FALSE) {
			return;
		}

		$eSale = $this->sale('2027-01-20', [[240.00, 20.0, \selling\Item::GOOD, self::FARM]]);
		$this->deposit('2026-12-05', $eSale, 120.00);
		$this->replaceItems($eSale, [[211.00, 5.5, \selling\Item::GOOD, self::FARM]]);

		$ePayment = $this->reconcile('2026-12-15', $eSale, 50.00);
		$this->import('2026-12-15', 'sale');

		$this->assertEquals(['44571' => ['2026-12' => 2.61], '44587' => ['2026-12' => -2.61]], $this->getVat([], [$ePayment]), 'l\'avance importée depuis la vente');

	}

	/**
	 * L'acompte de 120 € a facturé 20 € de taxe à 20 %, et la vente ramenée à 211 € à 5,5 % n'en a que 11 €. L'acompte garde
	 * la sienne (FecLib::isDepositVatKept()), et les 91 € qui restent en doivent 11 × 91 / 211 = 4,74 € : 24,74 € en tout. L'avance
	 * de 50 € en prend 4,74 × 50 / 91 = 2,60 €, et le solde de 41 € les 2,14 € qui restent.
	 *
	 * Importée avant que l'avance ne compte l'acompte, elle a écrit les 11 € de toute la finale : le solde en rend 6,26 €.
	 */
	public function testDepositVatAboveTheFinal(): void {

		foreach(['avance neuve' => 2.60, 'avance déjà importée pour toute la taxe' => 11.00] as $label => $vatAdvance) {

			$this->tearDown();
			$this->setUp();

			if($this->prepare(vatChargeability: \structure\Configuration::CASH) === FALSE) {
				return;
			}

			$eInvoice = $this->invoiceAfterDeposit(self::PREVIOUS_YEAR, [[240.00, 20.0, \selling\Item::GOOD, self::FARM]], 120.00, [[211.00, 5.5, \selling\Item::GOOD, self::FARM]]);

			$ePaymentAdvance = $this->reconcile('2026-12-15', $eInvoice, 50.00);
			$this->import('2026-12-15');
			$this->assertEquals(['44571' => ['2026-12' => 2.60], '44587' => ['2026-12' => -2.60]], $this->getVat([], [$ePaymentAdvance]), $label.' : la pièce de l\'avance');

			// Sans build() : la pièce que cette avance recevait quand elle prenait toute la taxe de la finale
			\journal\Operation::model()
				->whereHash('IN', $this->getHashes([], [$ePaymentAdvance]))
				->whereAccountLabel('LIKE', '445%')
				->update(['amount' => $vatAdvance]);

			$this->import('2027-01-20');
			$ePayment = $this->reconcile('2027-02-10', $eInvoice, 41.00);
			$this->import('2027-02-10');

			$vatLeft = round(4.74 - $vatAdvance, 2);

			$this->assertEquals([
				'44571' => ['2026-12' => $vatAdvance, '2027-02' => $vatLeft],
				'44587' => ['2026-12' => -$vatAdvance, '2027-01' => round(20.00 + $vatAdvance, 2)],
				'44588' => ['2027-01' => $vatLeft, '2027-02' => -$vatLeft],
			], $this->getVat([$eInvoice], [$ePaymentAdvance, $ePayment]), $label);

		}

	}

	/**
	 * Un bien de 120 € à 20 % et un bien de 105,50 € à 5,5 %, dont 25,50 € de taxe. L'acompte de 112,75 € en a facturé 12,75 €, et 10 € reçus
	 * sur la vente ensuite, 1,13 €. Le premier bien est alors ramené à 30 € : la vente n'a plus que 10,50 € de taxe et l'acompte garde la
	 * sienne. Les 22,75 € qu'il laisse à payer en doivent 0,92 € à 5,5 % et 0,84 € à 20 %. Le solde de 12,75 € prend ce que les 10 € n'ont
	 * pas déclaré, 1,76 - 1,13 = 0,63 €.
	 */
	public function testDepositVatAboveALoweredFinal(): void {

		if($this->prepare(vatChargeability: \structure\Configuration::CASH) === FALSE) {
			return;
		}

		[$dateDeposit, $dateAdvance, $dateFinal, $dateBalance] = self::PREVIOUS_MONTH;

		$eSale = $this->sale($dateFinal, [[120.00, 20.0, \selling\Item::GOOD, self::FARM], [105.50, 5.5, \selling\Item::GOOD, self::FARM]]);
		[$eInvoiceDeposit, $ePaymentDeposit] = $this->deposit($dateDeposit, $eSale, 112.75);
		$ePaymentAdvance = $this->reconcile($dateAdvance, $eSale, 10.00);
		$this->import($dateAdvance, 'sale');

		$this->replaceItems($eSale, [[30.00, 20.0, \selling\Item::GOOD, self::FARM], [105.50, 5.5, \selling\Item::GOOD, self::FARM]]);
		$eInvoice = $this->invoice($dateFinal, $eSale);
		$this->import($dateFinal);
		$ePayment = $this->reconcile($dateBalance, $eInvoice, 12.75);
		$this->import($dateBalance);

		$vat = $this->getVat([$eInvoiceDeposit, $eInvoice], [$ePaymentDeposit, $ePaymentAdvance, $ePayment]);

		$this->assertEquals(['2027-01' => 12.75, '2027-02' => 1.13, '2027-04' => 0.63], $vat['44571'], 'la taxe déclarée');

		foreach(['44587', '44588'] as $account) {
			$this->assertEquals(0.0, round(array_sum($vat[$account] ?? []), 2), 'plus aucune taxe au '.$account);
		}

	}

	/**
	 * L'acompte a facturé plus de 20 % que la finale n'en a : 100 € à 20 % pour une vente de 200 € à 5,5 % et 60 € à 20 %. Des
	 * 160 € qui restent, 200 € sont à 5,5 % et -40 € à 20 %. L'avance de 80 € écrit cette part négative, que la finale rend dans
	 * l'autre sens.
	 */
	public function testAdvanceWithANegativeRate(): void {

		foreach([
			'encaissements' => \structure\Configuration::CASH,
			'débits' => \structure\Configuration::DEBIT,
		] as $label => $vatChargeability) {

			$this->tearDown();
			$this->setUp();

			if($this->prepare(vatChargeability: $vatChargeability) === FALSE) {
				return;
			}

			$eSale = $this->sale('2027-01-20', [[260.00, 20.0, \selling\Item::SERVICE, self::SERVICE]]);
			[$eInvoiceDeposit, $ePaymentDeposit] = $this->deposit('2026-12-05', $eSale, 100.00);
			$this->replaceItems($eSale, [
				[200.00, 5.5, \selling\Item::GOOD, self::FARM],
				[60.00, 20.0, \selling\Item::SERVICE, self::SERVICE],
			]);
			$eInvoice = $this->invoice('2027-01-20', $eSale);
			$payments = $this->settleAdvances(self::PREVIOUS_YEAR, $eInvoice, [80.00], 80.00, isBalanceKnown: FALSE);

			$vat = array_map(fn(array $byMonth) => round(array_sum($byMonth), 2), $this->getVat([$eInvoiceDeposit, $eInvoice], [$ePaymentDeposit, ...$payments]));

			$this->assertEquals(['44571' => 20.43], array_filter($vat), $label);
			$this->checkSettled([$eInvoiceDeposit, $eInvoice], [$ePaymentDeposit, ...$payments], $label);

		}

	}

	/** Sans TVA, l'avance et l'acompte sont repris au 4191, et aucun compte de taxe n'est écrit. */
	public function testAdvanceWithoutVat(): void {

		if($this->prepare(vatSystem: NULL, hasVat: FALSE) === FALSE) {
			return;
		}

		[$eInvoice, $payments] = $this->runAdvances(self::PREVIOUS_YEAR, [55.00], isBalanceKnown: FALSE, hasVat: FALSE);

		$this->assertEquals([], $this->getVat([$eInvoice], $payments), 'aucune taxe');
		$this->assertEquals(['41910' => ['2026-12' => 55.00, '2027-01' => -155.00]], $this->getVatOfHashes($this->getHashes([$eInvoice], $payments), '4191'), 'l\'avance et l\'acompte repris par la finale');

	}

	/**
	 * Un achat de services de 240 € dont 40 € de taxe, réglé par 120 € d'acompte, 48 € d'avance et 72 € de solde. Sans facture,
	 * l'avance ne déduit rien. Le solde payé, les 40 € sont déduits une fois et rien n'attend plus.
	 */
	public function testPurchaseAdvance(): void {

		if($this->prepare(vatChargeability: \structure\Configuration::CASH) === FALSE) {
			return;
		}

		$this->openAccount('615', 'Entretien du décor');

		[$dateDeposit, $dateAdvance, $dateFinal, $dateBalance] = self::PREVIOUS_YEAR;

		$eInvoicingDeposit = $this->createPurchase($dateDeposit, 120.00, ['profile' => \invoicing\Invoicing::DEPOSIT, 'type' => 386]);
		$ePaymentDeposit = $this->pay($dateDeposit, $eInvoicingDeposit, 120.00);

		$eInvoicing = $this->createPurchase($dateFinal, 240.00, ['deposits' => [$eInvoicingDeposit['id']], 'netPriceIncludingVat' => 120.00, 'paymentAmount' => NULL]);

		$ePaymentAdvance = $this->pay($dateAdvance, $eInvoicing, 48.00);
		$this->assertEquals([], $this->getVat([], [$ePaymentAdvance]), 'aucune taxe déduite sans facture');
		$this->assertEquals(['40900' => ['2026-12' => -48.00]], $this->getVatOfHashes($this->getHashes([], [$ePaymentAdvance]), '409'), 'l\'avance versée');

		$this->importPurchases($dateFinal);
		$ePayment = $this->pay($dateBalance, $eInvoicing, 72.00);

		$vat = $this->getVat([$eInvoicingDeposit, $eInvoicing], [$ePaymentDeposit, $ePaymentAdvance, $ePayment]);

		$this->assertEquals(['44566' => -40.00], array_filter(array_map(fn(array $byMonth) => round(array_sum($byMonth), 2), $vat)), 'la taxe déduite');

	}

	/** Le client et ses avances sont soldés : chaque pièce est équilibrée. */
	private function checkSettled(array $invoices, array $payments, string $label): void {

		$hashes = $this->getHashes($invoices, $payments);

		foreach(['411' => 'le client', '4191' => 'les avances et l\'acompte repris'] as $class => $labelClass) {
			$this->assertEquals(0.0, round(array_sum(array_map(array_sum(...), $this->getVatOfHashes($hashes, (string)$class))), 2), $label.' : '.$labelClass);
		}

	}

	/** Chaque cas est joué deux fois : le solde noté après l'import de la finale, puis noté avant celui de l'avance. */
	private function checkAdvances(array $cases): void {

		foreach($cases as $label => [$vatChargeability, $dates, $advances, $expected]) {

			foreach(['solde noté après', 'solde déjà noté'] as $order) {

				$this->tearDown();
				$this->setUp();

				if($this->prepare(vatChargeability: $vatChargeability) === FALSE) {
					return;
				}

				[$eInvoice, $payments] = $this->runAdvances($dates, $advances, isBalanceKnown: $order === 'solde déjà noté');

				$this->assertEquals($expected, $this->getVat([$eInvoice], $payments), $label.', '.$order);

			}

		}

	}

	/**
	 * L'acompte facturé, les avances, la finale puis son solde, chacun importé avec son mois.
	 *
	 * @return array{0: \selling\Invoice, 1: list<\payment\Payment>}
	 */
	private function runAdvances(array $dates, array $advances, bool $isBalanceKnown, bool $hasVat = TRUE): array {

		$vatRate = $hasVat ? 20.0 : 0.0;

		$eInvoice = $this->invoiceAfterDeposit($dates, [
			[196.80, $vatRate, \selling\Item::GOOD, self::FARM],
			[87.50, $vatRate, \selling\Item::SERVICE, self::SERVICE],
		], 100.00, hasVat: $hasVat);

		return [$eInvoice, $this->settleAdvances($dates, $eInvoice, $advances, round(184.30 - array_sum($advances), 2), $isBalanceKnown)];

	}

	/** L'acompte facturé et importé, puis la finale de la vente, dont les lignes ont pu changer depuis. */
	private function invoiceAfterDeposit(array $dates, array $items, float $deposit, array $itemsFinal = [], bool $hasVat = TRUE): \selling\Invoice {

		[$dateDeposit, , $dateFinal] = $dates;

		$eSale = $this->sale($dateFinal, $items, $hasVat);

		$this->deposit($dateDeposit, $eSale, $deposit);

		if($itemsFinal !== []) {
			$this->replaceItems($eSale, $itemsFinal);
		}

		return $this->invoice($dateFinal, $eSale);

	}

	/**
	 * Les avances, la finale puis son solde, chacun importé avec son mois.
	 *
	 * @return list<\payment\Payment>
	 */
	private function settleAdvances(array $dates, \selling\Invoice $eInvoice, array $advances, float $balance, bool $isBalanceKnown): array {

		[, $dateAdvance, $dateFinal, $dateBalance] = $dates;

		$payments = array_map(fn(float $amount) => $this->reconcile($dateAdvance, $eInvoice, $amount), $advances);

		if($isBalanceKnown and $balance !== 0.0) {
			$payments[] = $this->reconcile($dateBalance, $eInvoice, $balance);
		}

		$this->import($dateAdvance);
		$this->import($dateFinal);

		if($isBalanceKnown === FALSE and $balance !== 0.0) {
			$payments[] = $this->reconcile($dateBalance, $eInvoice, $balance);
		}

		$this->import($dateBalance);

		return $payments;

	}

	/** La taxe collectée par ces pièces, par taux. */
	private function getCollectedByRate(array $hashes): array {

		$vatByRate = [];

		$cOperation = \journal\Operation::model()
			->select(['type', 'amount', 'operation' => ['vatRate']])
			->whereHash('IN', $hashes)
			->whereAccountLabel('LIKE', '44571%')
			->getCollection();

		foreach($cOperation as $eOperation) {
			$vatRate = (string)(float)$eOperation['operation']['vatRate'];
			$vatByRate[$vatRate] = round(($vatByRate[$vatRate] ?? 0.0) + (($eOperation['type'] === \journal\Operation::CREDIT) ? 1 : -1) * $eOperation['amount'], 2);
		}

		ksort($vatByRate, SORT_STRING);

		return $vatByRate;

	}

	/** Une facture reçue de services, dont la taxe se déduit à chaque règlement. */
	private function createPurchase(string $date, float $amount, array $properties): \invoicing\Invoicing {

		$this->setClock($date.' 12:00:00');

		$eInvoicing = $this->createInvoicingIn($amount, 20.0, $properties + ['date' => $date, 'periodEndDate' => $date]);

		// Sans build() : la ligne du décor a un compte de service, et non celui d'un achat de biens
		\invoicing\Line::model()->whereInvoicing($eInvoicing)->update(['accountNumber' => '615']);

		return $eInvoicing;

	}

	private function pay(string $date, \invoicing\Invoicing $eInvoicing, float $amount): \payment\Payment {

		$this->setClock($date.' 12:00:00');

		$ePayment = $this->createPaymentOnInvoicing($eInvoicing, $amount, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, $amount, 'Virement fournisseur du décor', $date), ['paidAt' => $date]);
		$this->importPurchases($date);

		return $ePayment;

	}

	private function importPurchases(string $date): void {

		$this->setClock($date.' 12:00:00');
		$this->setAdminOnline();

		ImportLib::do($this->getStructureAccounting(), 'invoicing', substr($date, 0, 7).'-01', new \cash\Register(), \invoicing\Invoicing::IN);

	}

}
?>
