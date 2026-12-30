<?php
namespace preaccounting;

/**
 * Le hors taxes et la TVA par taux d'une vente réglée par acomptes puis par une finale, une fois exportées toutes ses
 * pièces, aux quatre tenues, par la facture de vente puis par la facture électronique. Chaque taux porte ce que la vente y
 * porte, que l'acompte ait été facturé aux taux de la finale ou à d'autres. Quand les acomptes ont facturé plus de TVA que la
 * finale, chacun garde son produit et sa TVA à son taux (`FecLib::isDepositVatKept()`).
 *
 * Montants posés à la main, un compte de produit par taux. La TVA d'un taux est le TTC x taux / (100 + taux), arrondi au
 * centime : 66,68 € à 5,5 % font 3,48 € de TVA et 63,20 € de hors taxes.
 *
 * Lancement : dev/test package=preaccounting file=DepositTakeoverRates
 */
class DepositTakeoverRatesTest extends AssetPurchaseFixtureTest {

	/** Le compte de produit de chaque taux. */
	private const ACCOUNTS = ['0' => '708', '5.5' => '701', '20' => '707'];

	/** L'assujettissement de la structure avant le cas, que la transaction ne rend pas à sa mémoire. */
	private bool $hasVat;

	public function setUp(): void {

		parent::setUp();

		$this->hasVat = \structure\Structure::getConnected()->conf()['hasVat'];

	}

	public function tearDown(): void {

		parent::tearDown();

		\structure\Structure::getConnected()->conf()['hasVat'] = $this->hasVat;

	}

	public function testEachRateFindsTheSale(): void {

		$this->assertSales([
			'mêmes taux, moitié de chacun' => [[[[105.50, 5.5], [120.00, 20.0]], 112.75], [112.75], ['5.5' => 100.00, '20' => 100.00], ['5.5' => 5.50, '20' => 20.00]],
			'mêmes taux' => [[[[60.00, 5.5], [40.00, 20.0]], 50.00], [50.00], ['5.5' => 56.87, '20' => 33.33], ['5.5' => 3.13, '20' => 6.67]],
			'acompte à 5,5 %, vente en partie à 0 % depuis' => [[[[100.00, 5.5]], 50.00, [[33.32, 0.0], [66.68, 5.5]]], [50.00], ['0' => 33.32, '5.5' => 63.20], ['5.5' => 3.48]],
			'acompte à 0 %, vente taxée en partie depuis' => [[[[100.00, 0.0]], 50.00, [[33.32, 0.0], [66.68, 5.5]]], [50.00], ['0' => 33.32, '5.5' => 63.20], ['5.5' => 3.48]],
			'taux ajouté après l\'acompte' => [[[[105.50, 5.5]], 50.00, [[105.50, 5.5], [60.00, 20.0]]], [115.50], ['5.5' => 100.00, '20' => 50.00], ['5.5' => 5.50, '20' => 10.00]],
			'remise à un autre taux' => [[[[110.00, 5.5], [-10.00, 20.0]], 50.00], [50.00], ['5.5' => 104.27, '20' => -8.33], ['5.5' => 5.73, '20' => -1.67]],
			'finale réglée en deux fois' => [[[[100.00, 5.5]], 50.00, [[33.32, 0.0], [66.68, 5.5]]], [20.00, 30.00], ['0' => 33.32, '5.5' => 63.20], ['5.5' => 3.48]],
		]);

	}

	/** Chaque acompte se reprend pour sa part, et l'avoir d'un acompte retire ce que la reprise de l'acompte reconnait. */
	public function testSeveralDeposits(): void {

		$this->assertSales([
			'deux acomptes aux taux de la vente' => [[[[60.00, 5.5], [40.00, 20.0]], 33.33, 21.07], [45.60], ['5.5' => 56.87, '20' => 33.33], ['5.5' => 3.13, '20' => 6.67]],
			// 30,00 € à 5,5 %, puis 25,00 € à 20 %, sur une vente qui porte ensuite les trois taux
			'deux acomptes à deux taux' => [[[[100.00, 5.5]], 30.00, [[100.00, 20.0]], 25.00, [[20.00, 0.0], [50.00, 5.5], [30.00, 20.0]]], [45.00], ['0' => 20.00, '5.5' => 47.39, '20' => 25.00], ['5.5' => 2.61, '20' => 5.00]],
			'avoir d\'une part de l\'acompte' => [[[[105.50, 5.5]], 50.00, -20.00], [75.50], ['5.5' => 100.00], ['5.5' => 5.50]],
			'avoir d\'une part, à deux taux' => [[[[60.00, 5.5], [40.00, 20.0]], 50.00, -20.00], [70.00], ['5.5' => 56.87, '20' => 33.33], ['5.5' => 3.13, '20' => 6.67]],
			'deux avoirs, le second du reste, à deux taux' => [[[[60.00, 5.5], [40.00, 20.0]], 50.00, -17.77, -32.23], [100.00], ['5.5' => 56.87, '20' => 33.33], ['5.5' => 3.13, '20' => 6.67]],
			'acompte et son avoir' => [[[[105.50, 5.5]], 50.00, -50.00], [105.50], ['5.5' => 100.00], ['5.5' => 5.50]],
		]);

	}

	/**
	 * La vente baisse au taux de l'acompte sans le quitter : l'acompte garde la TVA qu'il a facturée tant que sa facture n'est
	 * pas rectifiée (CGI, art. 283, 3 ; repris au 1er janvier 2027 par CIBS, art. L212-9, et CIBS, art. L215-11). Sa TVA et
	 * celle de la finale sont comparées au total et non taux par taux : aucun texte ne le dit, c'est un choix.
	 *
	 * L'acompte de 50,00 € garde 41,66 € de produit et 8,34 € de TVA, la moitié des 16,67 € de la vente d'alors. Le reste paie
	 * la moitié de la finale : 45,00 € à 0 % et 5,00 € à 20 %, dont 0,84 € de TVA, la moitié de 1,67 €.
	 */
	public function testRateLowered(): void {

		$this->assertSales([
			'taux baissé sous l\'acompte' => [[[[100.00, 20.0]], 50.00, [[90.00, 0.0], [10.00, 20.0]]], [50.00], ['0' => 45.00, '20' => 45.82], ['20' => 9.18]],
		]);

	}

	/**
	 * La finale ne porte plus le taux de l'acompte : il garde de même son produit et sa TVA au taux disparu, tant que sa
	 * facture n'est pas rectifiée (CGI, art. 283, 3 ; repris au 1er janvier 2027 par CIBS, art. L212-9, et CIBS,
	 * art. L215-11), et le reste n'a que les taux de la finale. Des 16,67 € de TVA d'une vente de 100,00 €, l'acompte de
	 * 50,00 € a facturé 8,34 €, celui de 30,00 € 5,00 €.
	 */
	public function testRateGone(): void {

		$this->assertSales([
			'taux disparu, finale à 0 %' => [[[[100.00, 20.0]], 50.00, [[100.00, 0.0]]], [50.00], ['0' => 50.00, '20' => 41.66], ['20' => 8.34]],
			// Les acomptes gardent 25,00 et 5,00 € à 20 %, 18,96 et 1,04 € à 5,5 %. Le reste paie la moitié de la finale, 20,00 € à
			// 0 %, puis 28,43 et 1,57 € à 5,5 %
			'taux disparu, deux acomptes' => [[[[100.00, 20.0]], 30.00, [[100.00, 5.5]], 20.00, [[40.00, 0.0], [60.00, 5.5]]], [50.00], ['0' => 20.00, '5.5' => 47.39, '20' => 25.00], ['5.5' => 2.61, '20' => 5.00]],
		]);

	}

	/**
	 * Le partage tombe entre deux centimes, la vente listant son taux le plus haut en premier : 20,00 € sur 33,33, 33,33 et
	 * 33,34 € font trois fois 6,67 €, un centime de trop. Le taux le plus haut le rend, dans la reprise comme dans la finale.
	 */
	public function testRemainderOnHighestRate(): void {

		$this->assertSales([
			'reste au taux le plus haut' => [[[[33.34, 20.0], [33.33, 5.5], [33.33, 0.0]], 20.00], [80.00], ['0' => 33.33, '5.5' => 31.59, '20' => 27.78], ['5.5' => 1.74, '20' => 5.56]],
		]);

	}

	/** Le taux de l'acompte reste sur la vente, mais ses articles s'y annulent : la finale ne le porte plus. */
	public function testRateCancelled(): void {

		$this->assertSales([
			'taux annulé' => [[[[100.00, 20.0]], 50.00, [[100.00, 0.0], [10.00, 20.0], [-10.00, 20.0]]], [50.00], ['0' => 50.00, '20' => 41.66], ['20' => 8.34]],
		]);

	}

	/**
	 * Plusieurs comptes au même taux : la reprise et la finale rendent à chacun le hors taxes de ses articles, que le partage
	 * tombe entre deux centimes ou que l'acompte ait presque tout payé.
	 */
	public function testSeveralAccounts(): void {

		$this->assertSales([
			'trois comptes' => [[[[33.33, 0.0, '701'], [33.33, 0.0, '707'], [33.34, 0.0, '708']], 20.00], [80.00], ['0' => 100.00], [], ['701' => 33.33, '707' => 33.33, '708' => 33.34]],
			'deux comptes, 0,03 € à régler' => [[[[60.00, 0.0, '701'], [40.00, 0.0, '708']], 99.97], [0.03], ['0' => 100.00], [], ['701' => 60.00, '708' => 40.00]],
		]);

	}

	/**
	 * La vente est ramenée à 0 € après l'acompte, ses articles s'annulant au même taux : la reprise n'écrit aucune ligne, et
	 * l'avance reste ouverte avec sa TVA tant que l'argent n'est pas rendu. L'engagement n'est pas joué, son export ne sort
	 * pas pour une telle finale.
	 */
	public function testFinalAtZero(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		foreach(self::ACCOUNTS as $account) {
			$this->openAccount($account, 'Produits '.$account.' du décor');
		}

		foreach([
			'trésorerie' => \financialYear\FinancialYear::ACCOUNTING,
			'livre des recettes' => \financialYear\FinancialYear::CASH_RECEIPTS,
		] as $keeping => $accountingMode) {

			$this->setAccountingMode($accountingMode);
			$this->setAccountingType(\financialYear\FinancialYear::CASH);
			$this->setHasVat(TRUE);
			$this->setVatChargeability(\structure\Configuration::CASH);

			$cInvoice = $this->play([[[100.00, 5.5]], 50.00, [[40.00, 5.5], [-40.00, 5.5]]], []);

			foreach($this->getLinesByChain($cInvoice) as $chain => $lines) {

				$label = $keeping.' / finale à 0 € / '.$chain;

				$this->assertEquals(['5.5' => 50.00], $this->sumByRate($lines, ['4191']), $label.' : l\'avance reste au 4191');
				$this->assertEquals(['5.5' => -2.61], $this->sumByRate($lines, ['44587']), $label.' : sa TVA reste au 44587');
				$this->assertEquals(['5.5' => 2.61], $this->sumByRate($lines, ['44571', '44588']), $label.' : la TVA de l\'acompte reste due');
				$this->assertEquals([], $this->sumByRate($lines, ['70']), $label.' : aucun produit');
				$this->assertEquals([], array_filter($lines, fn(array $line) => $line[FecLib::FEC_COLUMN_DOCUMENT] === $cInvoice->last()['number']), $label.' : la finale n\'écrit aucune ligne');

				if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
					$this->assertBalanced($lines, $label);
				}

			}

		}

	}

	/** @param array $scenes par cas, les étapes et les règlements de play(), puis le hors taxes et la TVA de la vente par taux, et son hors taxes par compte */
	private function assertSales(array $scenes): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		foreach(self::ACCOUNTS as $account) {
			$this->openAccount($account, 'Produits '.$account.' du décor');
		}

		foreach([
			'engagement, TVA à l\'encaissement' => [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, \structure\Configuration::CASH],
			'engagement, TVA sur les débits' => [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, \structure\Configuration::DEBIT],
			'trésorerie' => [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, \structure\Configuration::CASH],
			'livre des recettes' => [\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::CASH, \structure\Configuration::CASH],
		] as $keeping => [$accountingMode, $accountingType, $vatChargeability]) {

			$this->setAccountingMode($accountingMode);
			$this->setAccountingType($accountingType);
			$this->setHasVat(TRUE);
			$this->setVatChargeability($vatChargeability);

			foreach($scenes as $scene => $sceneExpected) {

				[$steps, $balances, $amountsExpected, $vatExpected] = $sceneExpected;

				$cInvoice = $this->play($steps, $balances);

				foreach($this->getLinesByChain($cInvoice) as $chain => $lines) {

					$label = $keeping.' / '.$scene.' / '.$chain;

					$this->assertEquals($amountsExpected, $this->sumByRate($lines, ['70']), $label.' : le hors taxes par taux');
					$this->assertEquals($vatExpected, $this->sumByRate($lines, ['44571', '44588']), $label.' : la TVA par taux');
					$this->assertEquals([], $this->sumByRate($lines, ['4191', '44587']), $label.' : l\'acompte et sa TVA à régulariser sont soldés');

					// Le livre des recettes n'écrit pas la trésorerie : la pièce n'y a pas de contrepartie, et toute vente y est au
					// même compte
					if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
						$this->assertBalanced($lines, $label);

						// Le décor passe une facture électronique en une ligne par taux, donc à un seul compte
						foreach(($chain === 'facture') ? $sceneExpected[4] ?? [] : [] as $account => $amountExpected) {
							$this->assertEquals($amountExpected, array_sum($this->sumByRate($lines, [(string)$account])), $label.' : le hors taxes du compte '.$account);
						}
					}

				}

			}

		}

	}

	private function assertBalanced(array $lines, string $label): void {

		foreach($this->getGapsByDocument($lines) as $document => $gap) {
			$this->assertEquals(0.0, $gap, $label.' : la pièce '.$document.' est équilibrée');
		}

	}

	/** @return array<string, array> les lignes de la vente, par la facture de vente puis par la facture électronique */
	private function getLinesByChain(\Collection $cInvoice): array {

		return [
			'facture' => $this->getExportLines($cInvoice),
			'facture électronique' => $this->getInvoicingLines($cInvoice),
		];

	}

	/** @return array<string, float> le crédit moins le débit des comptes de ces classes, par taux, sans les taux soldés */
	private function sumByRate(array $lines, array $classes): array {

		$amounts = [];

		foreach($lines as $line) {
			if(array_any($classes, fn(string $class) => str_starts_with((string)$line[FecLib::FEC_COLUMN_ACCOUNT_LABEL], $class))) {
				$rate = (string)(float)$line[FecLib::EXTRA_FEC_COLUMN_VAT_RATE];
				$amounts[$rate] = round(($amounts[$rate] ?? 0.0) + $line[FecLib::FEC_COLUMN_CREDIT] - $line[FecLib::FEC_COLUMN_DEBIT], 2);
			}
		}

		ksort($amounts);

		return array_filter($amounts, fn(float $amount) => $amount !== 0.0);

	}

	/** @return array<string, float> le débit moins le crédit de chaque pièce, par numéro */
	private function getGapsByDocument(array $lines): array {

		$gaps = [];

		foreach($lines as $line) {
			$document = $line[FecLib::FEC_COLUMN_DOCUMENT];
			$gaps[$document] = round(($gaps[$document] ?? 0.0) + $line[FecLib::FEC_COLUMN_DEBIT] - $line[FecLib::FEC_COLUMN_CREDIT], 2);
		}

		return $gaps;

	}

	/**
	 * Les factures d'acompte et la finale d'une vente. `$steps` enchaine les lignes `[TTC, taux, compte]` de la vente, le compte étant celui du taux par défaut, posées à la
	 * place des précédentes, et le montant de chaque acompte, négatif pour l'avoir qui rend ce montant du dernier ; `$balances` règle la finale.
	 */
	private function play(array $steps, array $balances): \Collection {

		$eSale = $this->createSaleWithItems($this->getItems(array_shift($steps)), withPayment: FALSE);
		$cInvoice = new \Collection();

		foreach($steps as $step) {

			if(is_array($step)) {

				$cItemBefore = \selling\Item::model()->select(\selling\Item::getSelection())->whereSale($eSale)->getCollection();

				$this->createItems(\selling\SaleLib::getById($eSale['id']), $this->getItems($step));

				foreach($cItemBefore as $eItem) {
					\selling\ItemLib::delete($eItem);
				}

			} else {

				if($step < 0.0) {
					[$eInvoice, $ePayment] = $this->createDepositCreditNote($cInvoice->find(fn(\selling\Invoice $eInvoice) => $eInvoice['creditNoteOf']->empty())->last(), -$step);
				} else {
					$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), $step, $this->getMethodTransfer());
					$eInvoice = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePayment));
				}

				$this->reconcile($eInvoice, $ePayment, $step);
				$cInvoice[$eInvoice['id']] = \selling\InvoiceLib::getById($eInvoice['id']);

			}

		}

		$eInvoiceFinal = $this->createInvoice($eSale);

		foreach($balances as $balance) {
			$ePayment = $this->createPayment($eInvoiceFinal, $balance, $this->getMethodTransfer());
			$this->reconcile($eInvoiceFinal, $ePayment, $balance);
		}

		$cInvoice[$eInvoiceFinal['id']] = \selling\InvoiceLib::getById($eInvoiceFinal['id']);

		return $cInvoice;

	}

	private function reconcile(\selling\Invoice $eInvoice, \payment\Payment $ePayment, float $amount): void {

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createCashflowOnBankAccount($amount < 0.0 ? \bank\Cashflow::DEBIT : \bank\Cashflow::CREDIT, $amount, 'Virement du décor FEC'),
			'source' => \bank\Reconciliation::INVOICE,
			'payment' => \payment\PaymentTransactionLib::getAll($eInvoice, \payment\Payment::getSelection() + ['invoice' => \selling\Invoice::getSelection()])->find(fn(\payment\Payment $e) => $e->is($ePayment), limit: 1, default: new \payment\Payment()),
			'invoice' => \selling\InvoiceLib::getById($eInvoice['id']),
			'amount' => $amount,
		]));

	}

	private function getItems(array $items): array {

		return array_map(function(array $item) {

			[$amount, $vatRate] = $item;
			$account = $item[2] ?? self::ACCOUNTS[(string)$vatRate];

			$eProduct = $this->createProduct('Produit '.uniqid());
			$eProduct['privateAccountNumber'] = $account;
			$eProduct['proAccountNumber'] = $account;
			\product\ProductLib::update($eProduct, ['privateAccountNumber', 'proAccountNumber']);

			return [$amount, $vatRate, $eProduct];

		}, $items);

	}

	/** Les lignes des factures dans le fichier que la structure télécharge, par le chemin de la page d'export. */
	private function getExportLines(\Collection $cInvoice): array {

		$search = new \Search([
			'from' => \Clock::date(),
			'to' => \Clock::date(),
		]);

		$operations = FecLib::getExport($this->getStructureAccounting(), $search, NULL, 0)['operations'];

		return array_values(array_filter($operations, fn(array $line) => in_array($line[FecLib::FEC_COLUMN_DOCUMENT], $cInvoice->getColumn('number'))));

	}

	/** Les lignes des mêmes factures passées par la plateforme, l'acompte puis la finale qui le cite. */
	private function getInvoicingLines(\Collection $cInvoice): array {

		$deposits = [];
		$lines = [];

		foreach($cInvoice as $eInvoice) {

			$eInvoicing = $this->createInvoicing($eInvoice);

			// Sans build() : la synchronisation écrit la pièce que rend la plateforme, la base hors taxes de chaque taux
			// (BT-116), l'acompte (BT-3 à 386) et la finale qui cite les siens (BG-3)
			$properties = [
				'vatByRate' => array_map(fn(array $vatByRate) => [
					'vatRate' => $vatByRate['vatRate'],
					'amount' => round($vatByRate['amount'] - $vatByRate['vat'], 2),
					'vat' => $vatByRate['vat'],
				], $eInvoice['vatByRate']),
			];

			if($eInvoice['profile'] === \selling\Invoice::DEPOSIT) {
				$deposits[] = $eInvoicing['id'];
				$properties += ['profile' => \invoicing\Invoicing::DEPOSIT, 'type' => 386];
			} else {
				$properties += ['deposits' => $deposits];
			}

			\invoicing\Invoicing::model()->update($eInvoicing, $properties);

			foreach($properties['vatByRate'] as $vatByRate) {
				\invoicing\Line::model()
					->whereInvoicing($eInvoicing)
					->whereVatRate($vatByRate['vatRate'])
					->update(['netPriceExcludingVat' => $vatByRate['amount'], 'accountNumber' => self::ACCOUNTS[(string)(float)$vatByRate['vatRate']]]);
			}

			array_push($lines, ...$this->generate(InvoicingLib::getByIds([$eInvoicing['id']])->first()));

		}

		return $lines;

	}

}
?>
