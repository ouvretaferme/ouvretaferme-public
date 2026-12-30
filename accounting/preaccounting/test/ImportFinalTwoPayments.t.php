<?php
namespace preaccounting;

/**
 * Une facture finale qui reprend un acompte de 50 €, réglée 20 € un mois puis 30 € le mois suivant. Chaque règlement doit
 * la part du net qu'il paie de la TVA que la finale garde après ses acomptes, à chacun de ses taux, et le second ne
 * revient pas sur ce que le premier a compté (`RatioTransactionLib::getPayments()`). Importer le premier mois avant
 * l'arrivée du second règlement écrit donc les mêmes lignes qu'un import fait quand les deux sont connus.
 *
 * Montants posés à la main. La TVA d'un taux est le TTC × taux / (100 + taux), au centime ; l'acompte en porte la moitié
 * de celle de la vente au moment où il est facturé (`\selling\InvoiceLib::fillDepositForCreate()`), et le net de la
 * finale vaut 50 € dans les quatre premières scènes, donc le règlement de 20 € en doit 20 / 50 et celui de 30 € le reste :
 * - un taux, 100 € à 5,5 % : 5,21 de TVA, 2,61 à l'acompte, 2,60 à la finale, soit 1,04 puis 1,56 ;
 * - deux taux, 60 € à 5,5 % et 40 € à 20 % : 3,13 et 6,67, l'acompte 1,57 et 3,34, la finale 1,56 et 3,33, soit 0,62 et
 *   1,33 puis 0,94 et 2,00 ;
 * - vente qui baisse, acompte pris sur 100 € à 20 % (8,34), vente ramenée à 90 € à 0 % et 10 € à 20 % (1,67) : l'acompte
 *   garde sa TVA tant que sa facture n'est pas rectifiée (CGI, art. 283, 3 ; repris au 1er janvier 2027 par CIBS,
 *   art. L212-9, et CIBS, art. L215-11), et le net de la finale doit la moitié de la sienne, 0,84, soit 0,34 puis 0,50. Les
 *   deux TVA sont comparées au total et non taux par taux : aucun texte ne le dit, c'est un choix ;
 * - taux disparu, acompte pris sur 100 € à 20 % (8,34), vente ramenée à 100 € à 0 % : la même règle, la finale n'a de TVA à
 *   aucun taux, et celle de l'acompte reste due sans s'étaler en négatif sur les règlements ;
 * - net négatif, acompte pris sur 100 € à 20 % (8,34), vente ramenée à 30 € à 20 % (5,00) : la finale doit −20 € et rend
 *   3,34 de TVA, remboursés −8 € puis −12 €, soit −8 / −20 × −3,34 = −1,34 puis −2,00. Le premier remboursement ne solde
 *   pas la finale, quoique son TTC soit positif.
 *
 * L'acompte rendu avant la finale, sur 60 € à 5,5 % et 40 € à 20 % : l'avoir de 20 € sur 50 € reprend 20 / 50 de la TVA de
 * l'acompte, soit 0,63 et 1,34, et en laisse 0,94 et 2,00 ; l'avoir de 50 € la reprend entière. L'avoir se
 * date du remboursement, donc l'acompte importé avant lui ne se réécrit pas.
 *
 * Lancement : dev/test package=preaccounting file=ImportFinalTwoPayments
 */
class ImportFinalTwoPaymentsTest extends AssetPurchaseFixtureTest {

	/** Le compte de produit de chaque taux. */
	private const ACCOUNTS = ['0' => '708', '5.5' => '701', '20' => '707'];

	/**
	 * Les lignes de la vente quand l'acompte est pris, celles de la finale si elles ont changé depuis, la TVA de chaque
	 * règlement de la finale par taux, la TVA de toute la vente par taux, puis les deux règlements de la finale.
	 */
	private const SCENES = [
		'un taux' => [[[100.00, 5.5]], NULL, [['5.5' => 1.04], ['5.5' => 1.56]], ['5.5' => 5.21], [20.00, 30.00]],
		'deux taux' => [[[60.00, 5.5], [40.00, 20.0]], NULL, [['5.5' => 0.62, '20' => 1.33], ['5.5' => 0.94, '20' => 2.00]], ['5.5' => 3.13, '20' => 6.67], [20.00, 30.00]],
		'vente qui baisse' => [[[100.00, 20.0]], [[90.00, 0.0], [10.00, 20.0]], [['20' => 0.34], ['20' => 0.50]], ['20' => 9.18], [20.00, 30.00]],
		'taux disparu' => [[[100.00, 20.0]], [[100.00, 0.0]], [[], []], ['20' => 8.34], [20.00, 30.00]],
		'net négatif' => [[[100.00, 20.0]], [[30.00, 20.0]], [['20' => -1.34], ['20' => -2.00]], ['20' => 5.00], [-8.00, -12.00]],
	];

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

	/**
	 * Par la facture de vente : le premier mois importé avant que le second règlement existe écrit les mêmes lignes
	 * qu'un import des deux mois fait quand les deux règlements sont connus, et la TVA est celle de la vente.
	 */
	public function testTwoMonthsLikeOnePass(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, bool $isPaymentVat) {

			foreach(self::SCENES as $scene => [$itemsDeposit, $itemsFinal, $vatByPayment, $vatSale, [$first, $second]]) {

				$labelScene = $label.' / '.$scene;

				$byPass = [];

				foreach(['deux passes' => TRUE, 'une passe' => FALSE] as $pass => $isSecondLater) {

					$this->restart($label);

					[$dayFirst, $daySecond] = $this->getDays();

					$operationLast = $this->getOperationLast();

					$this->setClock($dayFirst.' 12:00:00');
					[$eInvoiceFinal, $ePaymentFirst] = $this->playFinal($itemsDeposit, $itemsFinal, $hasVat, $first);

					if($isSecondLater) {

						$this->importMonth($dayFirst);

						if($hasVat and $isPaymentVat) {
							$this->assertEquals($this->addVat($this->getDepositVat($itemsDeposit, $itemsFinal), $vatByPayment[0]), $this->getVatByRate($operationLast), $labelScene.' / '.$pass.' : la TVA après le premier mois, l\'acompte et le premier règlement');
						}

					}

					$this->setClock($daySecond.' 12:00:00');
					$ePaymentSecond = $this->createPayment(\selling\InvoiceLib::getById($eInvoiceFinal['id']), $second, $this->getMethodTransfer());
					$this->reconcile($eInvoiceFinal, $ePaymentSecond, $second);

					if($isSecondLater === FALSE) {
						$this->importMonth($dayFirst);
					}

					$this->importMonth($daySecond);

					$this->assertTrue($this->getPayment($ePaymentFirst)['accountingHash'] !== NULL, $labelScene.' / '.$pass.' : le premier règlement s\'importe');
					$this->assertTrue($this->getPayment($ePaymentSecond)['accountingHash'] !== NULL, $labelScene.' / '.$pass.' : le second règlement s\'importe');

					if($hasVat) {

						$this->assertEquals($vatSale, $this->getVatByRate($operationLast), $labelScene.' / '.$pass.' : la TVA de la vente, taux par taux');
						// Le 44588 de la finale suit les taux de ses lignes, sa bascule au règlement n'en porte pas : il se solde en tout
						$this->assertEquals(0.0, round(array_sum($this->getSumByRate($operationLast, \account\AccountSetting::VAT_SELL_PENDING_CLASS)), 2), $labelScene.' / '.$pass.' : la TVA en attente est soldée');

						if($isPaymentVat) {
							$this->assertEquals($vatByPayment[0], $this->getVatOfPayment($ePaymentFirst), $labelScene.' / '.$pass.' : la TVA du premier règlement');
							$this->assertEquals($vatByPayment[1], $this->getVatOfPayment($ePaymentSecond), $labelScene.' / '.$pass.' : la TVA du second règlement');
						}

					} else {
						$this->assertEquals([], $this->getVatByRate($operationLast), $labelScene.' / '.$pass.' : sans TVA, aucune ligne de taxe');
					}

					$byPass[$pass] = $this->getLines($operationLast);

				}

				$this->assertEquals($byPass['une passe'], $byPass['deux passes'], $labelScene.' : deux mois importés l\'un après l\'autre écrivent les lignes d\'une seule passe');

			}

		});

	}

	public function testDepositPartlyRefunded(): void {
		$this->assertDepositRefunded(20.00, ['5.5' => 0.94, '20' => 2.00]);
	}

	public function testDepositFullyRefunded(): void {
		$this->assertDepositRefunded(50.00, []);
	}

	/**
	 * L'avoir rend `$amount` d'un acompte de 50 €, avant que l'acompte soit importé puis après. La finale réglée, il reste la
	 * TVA de la vente, et rien au compte des avances.
	 */
	private function assertDepositRefunded(float $amount, array $vatLeft): void {

		$items = [[60.00, 5.5], [40.00, 20.0]];
		$balance = 50.00 + $amount;

		$this->eachKeeping(function(string $label, bool $hasVat) use($items, $amount, $vatLeft, $balance) {

			$byPass = [];

			foreach(['rendu après l\'import' => TRUE, 'rendu avant l\'import' => FALSE] as $pass => $isImported) {

				$labelScene = $label.' / '.$pass;

				$this->restart($label);

				[$dayFirst, $daySecond] = $this->getDays();

				$operationLast = $this->getOperationLast();

				$this->setClock($dayFirst.' 12:00:00');
				[$eSale, $eInvoiceDeposit] = $this->playDeposit($items, $hasVat);

				if($isImported) {
					$this->importMonth($dayFirst);
				}

				$this->setClock($daySecond.' 12:00:00');
				[$eInvoiceCredit, $ePaymentRefund] = $this->createDepositCreditNote($eInvoiceDeposit, $amount);
				$this->reconcile($eInvoiceCredit, $ePaymentRefund, -$amount);

				if($isImported === FALSE) {
					$this->importMonth($dayFirst);
				}

				$this->importMonth($daySecond);

				$this->assertTrue($this->getPayment($ePaymentRefund)['accountingHash'] !== NULL, $labelScene.' : le remboursement s\'importe');

				if($hasVat) {
					$this->assertEquals($vatLeft, $this->getVatByRate($operationLast), $labelScene.' : la TVA qui reste après l\'avoir');
				}

				$eInvoiceFinal = $this->createInvoice($eSale);
				$ePaymentFinal = $this->createPayment($eInvoiceFinal, $balance, $this->getMethodTransfer());
				$this->reconcile($eInvoiceFinal, $ePaymentFinal, $balance);
				$this->importMonth($daySecond);

				$this->assertTrue($this->getPayment($ePaymentFinal)['accountingHash'] !== NULL, $labelScene.' : le solde s\'importe');
				$this->assertEquals($hasVat ? ['5.5' => 3.13, '20' => 6.67] : [], $this->getVatByRate($operationLast), $labelScene.' : la TVA de la vente');
				$this->assertEquals(0.0, round(array_sum($this->getSumByRate($operationLast, \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS)), 2), $labelScene.' : le compte des avances est soldé');
				$this->assertEquals(0.0, round(array_sum($this->getSumByRate($operationLast, \account\AccountSetting::VAT_SELL_PENDING_CLASS)), 2), $labelScene.' : la TVA en attente est soldée');

				$byPass[$pass] = $this->getLines($operationLast);

			}

			$this->assertEquals($byPass['rendu avant l\'import'], $byPass['rendu après l\'import'], $label.' : importer l\'acompte avant son avoir écrit les mêmes lignes');

		});

	}

	/**
	 * Par la facture électronique : la pièce du premier règlement ne change pas quand le second arrive, et chacun porte
	 * sa part de la TVA de la finale.
	 */
	public function testInvoicingFirstPieceStable(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, bool $isPaymentVat) {

			foreach(self::SCENES as $scene => [$itemsDeposit, $itemsFinal, $vatByPayment, , [$first, $second]]) {

				$labelScene = $label.' / '.$scene.' / facture électronique';

				$this->restart($label);

				[$eInvoicingFinal, $ePaymentFirst] = $this->playInvoicingFinal($itemsDeposit, $itemsFinal, $hasVat, $first);

				$before = $this->generatePayments([$ePaymentFirst])[$ePaymentFirst['id']];

				$ePaymentSecond = $this->createPaymentOnInvoicing($eInvoicingFinal, $second, $this->createCashflowOf($second));

				$byPayment = $this->generatePayments([$ePaymentFirst, $ePaymentSecond]);

				$this->assertTrue($before !== [], $labelScene.' : le premier règlement a sa pièce');
				$this->assertEquals($before, $byPayment[$ePaymentFirst['id']], $labelScene.' : la pièce du premier règlement ne change pas quand le second arrive');

				if($hasVat and $isPaymentVat) {
					$this->assertEquals($vatByPayment[0], $this->sumVatOfLines($byPayment[$ePaymentFirst['id']]), $labelScene.' : la TVA du premier règlement');
					$this->assertEquals($vatByPayment[1], $this->sumVatOfLines($byPayment[$ePaymentSecond['id']]), $labelScene.' : la TVA du second règlement');
				}

			}

		});

	}

	/**
	 * Les quatre régimes, et pour la comptabilité d'engagement ses trois tenues de la TVA : à l'encaissement, sur les
	 * débits, et en trésorerie. `$isPaymentVat` dit si la TVA de la finale passe par ses règlements : aux débits elle est
	 * écrite par la facture, et le lot n'y change rien.
	 */
	private function eachKeeping(\Closure $scenario): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($scenario) {

			$keepings = ($accountingMode === \financialYear\FinancialYear::ACCOUNTING) ? [
				'engagement, TVA à l\'encaissement' => [\financialYear\FinancialYear::ACCRUAL, \structure\Configuration::CASH, TRUE],
				'engagement, TVA sur les débits' => [\financialYear\FinancialYear::ACCRUAL, \structure\Configuration::DEBIT, FALSE],
				'trésorerie' => [\financialYear\FinancialYear::CASH, \structure\Configuration::CASH, TRUE],
			] : [
				'livre des recettes' => [\financialYear\FinancialYear::CASH, \structure\Configuration::CASH, TRUE],
			];

			foreach($keepings as $keeping => [$accountingType, $vatChargeability, $isPaymentVat]) {

				$this->keeping = [$accountingMode, $accountingType, $vatChargeability, $hasVat];

				$scenario($keeping.($hasVat ? ', assujettie' : ', non assujettie'), $hasVat, $isPaymentVat);

			}

		});

	}

	/** @var array{string, string, string, bool} la tenue que `restart()` pose */
	private array $keeping = [];

	/** Une transaction neuve, la tenue posée, les comptes de produit ouverts. */
	private function restart(string $label): void {

		$this->tearDown();
		$this->setUp();

		[$accountingMode, $accountingType, $vatChargeability, $hasVat] = $this->keeping;

		$this->setAccountingMode($accountingMode);
		$this->setAccountingType($accountingType);
		$this->setVatChargeability($vatChargeability);
		$this->setHasVat($hasVat);
		$this->setAdminOnline();

		foreach(self::ACCOUNTS as $account) {
			$this->openAccount($account, 'Produits '.$account.' du décor');
		}

	}

	/**
	 * Le jour du premier règlement, le 1er du mois d'avant, puis le jour du second, aujourd'hui. Le premier mois d'un
	 * exercice n'a pas de mois d'avant dans l'exercice : les deux règlements tombent alors dans le même mois, et
	 * restent importés en deux passes.
	 */
	private function getDays(): array {

		$second = \Clock::date();
		$first = max(date('Y-m-d', strtotime(substr($second, 0, 7).'-01 -1 month')), $this->getFinancialYear()['startDate']);

		return [$first, $second];

	}

	/** @return array{\selling\Sale, \selling\Invoice} la vente, et son acompte de 50 € réglé, facturé et rapproché */
	private function playDeposit(array $items, bool $hasVat): array {

		$eSale = $this->createSaleWithItems($this->getItems($items, $hasVat), ['hasVat' => $hasVat], withPayment: FALSE);

		$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 50.00, $this->getMethodTransfer());
		$eInvoice = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePayment));
		$this->reconcile($eInvoice, $ePayment, 50.00);

		return [$eSale, $eInvoice];

	}

	/**
	 * La vente, son acompte de 50 € réglé et facturé, ses lignes changées si la scène le dit, puis sa finale et le
	 * premier règlement.
	 *
	 * @return array{\selling\Invoice, \payment\Payment}
	 */
	private function playFinal(array $itemsDeposit, ?array $itemsFinal, bool $hasVat, float $first): array {

		[$eSale] = $this->playDeposit($itemsDeposit, $hasVat);

		if($itemsFinal !== NULL) {

			$cItemBefore = \selling\Item::model()->select(\selling\Item::getSelection())->whereSale($eSale)->getCollection();

			$this->createItems(\selling\SaleLib::getById($eSale['id']), $this->getItems($itemsFinal, $hasVat));

			foreach($cItemBefore as $eItem) {
				\selling\ItemLib::delete($eItem);
			}

		}

		$eInvoiceFinal = $this->createInvoice($eSale);
		$ePayment = $this->createPayment($eInvoiceFinal, $first, $this->getMethodTransfer());
		$this->reconcile($eInvoiceFinal, $ePayment, $first);

		return [$eInvoiceFinal, $ePayment];

	}

	/**
	 * La même vente passée par la plateforme : l'acompte et la finale qui le cite, comme la synchronisation les écrit,
	 * puis le premier règlement de la finale.
	 *
	 * @return array{\invoicing\Invoicing, \payment\Payment}
	 */
	private function playInvoicingFinal(array $itemsDeposit, ?array $itemsFinal, bool $hasVat, float $first): array {

		$eSale = $this->createSaleWithItems($this->getItems($itemsDeposit, $hasVat), ['hasVat' => $hasVat], withPayment: FALSE);

		$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 50.00, $this->getMethodTransfer());
		$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePayment));
		$this->reconcile($eInvoiceDeposit, $ePayment, 50.00);

		if($itemsFinal !== NULL) {

			$cItemBefore = \selling\Item::model()->select(\selling\Item::getSelection())->whereSale($eSale)->getCollection();

			$this->createItems(\selling\SaleLib::getById($eSale['id']), $this->getItems($itemsFinal, $hasVat));

			foreach($cItemBefore as $eItem) {
				\selling\ItemLib::delete($eItem);
			}

		}

		$eInvoiceFinal = $this->createInvoice($eSale);

		$eInvoicingDeposit = $this->createInvoicingOf(\selling\InvoiceLib::getById($eInvoiceDeposit['id']), []);
		$eInvoicingFinal = $this->createInvoicingOf(\selling\InvoiceLib::getById($eInvoiceFinal['id']), [$eInvoicingDeposit['id']]);

		$ePayment = $this->createPaymentOnInvoicing($eInvoicingFinal, $first, $this->createCashflowOf($first));

		return [$eInvoicingFinal, $ePayment];

	}

	/**
	 * La facture électronique d'une facture du décor. Sans build() : la synchronisation écrit la pièce que rend la
	 * plateforme, la base hors taxes de chaque taux (BT-116), l'acompte (BT-3 à 386) et la finale qui cite les siens (BG-3).
	 */
	private function createInvoicingOf(\selling\Invoice $eInvoice, array $deposits): \invoicing\Invoicing {

		$eInvoicing = $this->createInvoicing($eInvoice);

		$properties = [
			'vatByRate' => array_map(fn(array $vatByRate) => [
				'vatRate' => $vatByRate['vatRate'],
				'amount' => round($vatByRate['amount'] - $vatByRate['vat'], 2),
				'vat' => $vatByRate['vat'],
			], $eInvoice['vatByRate']),
		];

		if($eInvoice['profile'] === \selling\Invoice::DEPOSIT) {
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

		return InvoicingLib::getByIds([$eInvoicing['id']])->first();

	}

	/**
	 * Les pièces des règlements d'une facture électronique, chacune générée comme l'import la génère : à l'engagement
	 * par la facture (`FecInvoicingLib`), en trésorerie et au livre des recettes par le règlement (`FecPaymentLib`), avec
	 * tous les règlements que la facture connaît.
	 *
	 * @return array<int, array> les lignes, par règlement
	 */
	private function generatePayments(array $payments): array {

		$byPayment = [];

		foreach($payments as $ePayment) {

			$cPayment = \payment\Payment::model()
				->select(ResumeLib::getPaymentSelection())
				->whereId($ePayment['id'])
				->getCollection();

			$fec = ($this->getFinancialYear()['accountingType'] === \financialYear\FinancialYear::ACCRUAL) ?
				$this->generate(InvoicingLib::getByIds([$cPayment->first()['invoicing']['id']])->first()) :
				new FecPaymentLib($this->getAccounts(), $cPayment)->generate()[0];

			$byPayment[$ePayment['id']] = array_values(array_filter($fec, fn(array $line) => (int)$line[FecLib::EXTRA_FEC_COLUMN_ELEMENT_ID] === (int)$ePayment['id']));

		}

		return $byPayment;

	}

	private function getItems(array $items, bool $hasVat): array {

		return array_map(function(array $item) use($hasVat) {

			[$amount, $vatRate] = $item;

			$vatRate = $hasVat ? $vatRate : 0.0;

			$eProduct = $this->createProduct('Produit '.uniqid());
			$eProduct['privateAccountNumber'] = self::ACCOUNTS[(string)$vatRate];
			$eProduct['proAccountNumber'] = self::ACCOUNTS[(string)$vatRate];
			\product\ProductLib::update($eProduct, ['privateAccountNumber', 'proAccountNumber']);

			return [$amount, $vatRate, $eProduct];

		}, $items);

	}

	/** La TVA de l'acompte par taux : la moitié de celle de la vente quand il est facturé, au centime. */
	private function getDepositVat(array $itemsDeposit, ?array $itemsFinal): array {

		$vat = [];

		foreach($itemsDeposit as [$amount, $vatRate]) {
			if($vatRate > 0.0) {
				$vat[(string)$vatRate] = round(round($amount * $vatRate / (100 + $vatRate), 2) / 2, 2);
			}
		}

		return $vat;

	}

	private function addVat(array $a, array $b): array {

		foreach($b as $rate => $amount) {
			$a[$rate] = round(($a[$rate] ?? 0.0) + $amount, 2);
		}

		ksort($a);

		return array_filter($a, fn(float $amount) => $amount !== 0.0);

	}

	private function importMonth(string $date): void {

		$from = substr($date, 0, 7).'-01';

		ImportLib::do($this->getStructureAccounting(), 'invoice', $from, new \cash\Register(), \invoicing\Invoicing::OUT);

	}

	/** Le virement reçu d'un règlement, ou celui envoyé d'un remboursement. */
	private function createCashflowOf(float $amount): \bank\Cashflow {
		return $this->createCashflowOnBankAccount(($amount < 0.0) ? \bank\Cashflow::DEBIT : \bank\Cashflow::CREDIT, $amount, 'Virement du décor FEC');
	}

	private function reconcile(\selling\Invoice $eInvoice, \payment\Payment $ePayment, float $amount): void {

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createCashflowOf($amount),
			'source' => \bank\Reconciliation::INVOICE,
			'payment' => \payment\PaymentTransactionLib::getAll($eInvoice, \payment\Payment::getSelection() + ['invoice' => \selling\Invoice::getSelection()])->find(fn(\payment\Payment $e) => $e->is($ePayment), limit: 1, default: new \payment\Payment()),
			'invoice' => \selling\InvoiceLib::getById($eInvoice['id']),
			'amount' => $amount,
		]));

	}

	private function getPayment(\payment\Payment $ePayment): \payment\Payment {
		return \payment\Payment::model()->select(['id', 'accountingHash'])->whereId($ePayment['id'])->get();
	}

	private function getOperationLast(): int {
		return (int)(\journal\Operation::model()->select(['last' => new \Sql('MAX(id)', 'int')])->get()['last'] ?? 0);
	}

	/** @return array<string, float> le crédit moins le débit du 44571 écrit depuis $operationLast, par taux */
	private function getVatByRate(int $operationLast): array {
		return $this->getSumByRate($operationLast, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT);
	}

	/** @return array<string, float> le crédit moins le débit d'une classe de comptes depuis $operationLast, par taux, sans les taux soldés */
	private function getSumByRate(int $operationLast, string $class): array {

		return $this->sumByRate(\journal\Operation::model()
			->select(['vatRate', 'type', 'amount', 'operation' => ['vatRate']])
			->whereId('>', $operationLast)
			->whereAccountLabel('LIKE', $class.'%')
			->getCollection());

	}

	/** @return array<string, float> le 44571 de la pièce du règlement, par taux */
	private function getVatOfPayment(\payment\Payment $ePayment): array {

		return $this->sumByRate(\journal\Operation::model()
			->select(['vatRate', 'type', 'amount', 'operation' => ['vatRate']])
			->whereHash($this->getPayment($ePayment)['accountingHash'])
			->whereAccountLabel('LIKE', \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT.'%')
			->getCollection());

	}

	/**
	 * Le crédit moins le débit d'écritures, par taux. Une ligne de taxe rattachée à sa ligne de produit en prend le taux,
	 * comme la déclaration le lit ; une ligne seule garde le sien.
	 *
	 * @return array<string, float>
	 */
	private function sumByRate(\Collection $cOperation): array {

		$amounts = [];

		foreach($cOperation as $eOperation) {

			$vatRate = $eOperation['operation']->empty() ? $eOperation['vatRate'] : $eOperation['operation']['vatRate'];
			$rate = (string)(float)$vatRate;

			$amounts[$rate] = round(($amounts[$rate] ?? 0.0) + ($eOperation['type'] === \journal\Operation::CREDIT ? $eOperation['amount'] : -$eOperation['amount']), 2);

		}

		ksort($amounts);

		return array_filter($amounts, fn(float $amount) => $amount !== 0.0);

	}

	/** @return array<string, float> le 44571 de lignes d'export, par taux */
	private function sumVatOfLines(array $lines): array {

		$amounts = [];

		foreach($lines as $line) {
			if(str_starts_with((string)$line[FecLib::FEC_COLUMN_ACCOUNT_LABEL], \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT)) {
				$rate = (string)(float)$line[FecLib::EXTRA_FEC_COLUMN_VAT_RATE];
				$amounts[$rate] = round(($amounts[$rate] ?? 0.0) + $line[FecLib::FEC_COLUMN_CREDIT] - $line[FecLib::FEC_COLUMN_DEBIT], 2);
			}
		}

		ksort($amounts);

		return array_filter($amounts, fn(float $amount) => $amount !== 0.0);

	}

	/** Les lignes écrites depuis $operationLast, sans ce qui change d'une passe à l'autre : identifiants, empreintes, horodatage. */
	private function getLines(int $operationLast): array {

		$cOperation = \journal\Operation::model()
			->select(['date', 'accountLabel', 'vatRate', 'type', 'amount'])
			->whereId('>', $operationLast)
			->sort(['date' => SORT_ASC, 'accountLabel' => SORT_ASC, 'vatRate' => SORT_ASC, 'type' => SORT_ASC, 'amount' => SORT_ASC])
			->getCollection();

		$lines = [];

		foreach($cOperation as $eOperation) {
			$lines[] = [$eOperation['date'], $eOperation['accountLabel'], (float)$eOperation['vatRate'], $eOperation['type'], (float)$eOperation['amount']];
		}

		return $lines;

	}

}
?>
