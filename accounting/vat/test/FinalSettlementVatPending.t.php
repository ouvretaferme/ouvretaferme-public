<?php
namespace vat;

/**
 * La finale d'une vente à acomptes réglée en deux fois, par virement puis au cahier : le dernier règlement solde
 * exactement la taxe en attente de la facture (44588), taux par taux. Une fois la facture entièrement réglée, toute sa
 * taxe est encaissée, donc exigible (CGI, art. 269, 2, c ; CIBS, art. L214-6). Les écritures du 44588 ne portent pas de
 * taux : son solde se lit en entier, et taux par taux par la taxe que chaque taux a basculée, celle que la déclaration
 * porte.
 *
 * La vente fait 60 € à 5,5 % et 40 € à 20 %, soit 56,87 € de base et 3,13 € de taxe, puis 33,33 € et 6,67 €
 * (60 ÷ 1,055 = 56,87 ; 40 ÷ 1,2 = 33,33). Deux acomptes de 25 € le 15 mars, la finale de 50 € réglée 25 € par virement
 * puis 25 € au cahier le 15 avril, chaque règlement importé à son jour. Le règlement au cahier ventile sa part seul, sans
 * lire ce que le virement a déjà fait basculer, et arrondit : avant ce lot, 3,12 € basculés à 5,5 % pour 3,13 € dus, et
 * 6,68 € à 20 % pour 6,67 € ; le 44588 finit à zéro, le centime a changé de taux.
 *
 * Les quatre régimes rendent le dû de la vente. Aux débits, en trésorerie et au livre des recettes, rien n'attend au
 * 44588 ; sans TVA, aucune ligne de taxe. Aux encaissements, la base d'une taxe basculée se déduit de cette taxe
 * (`VatLib::getForCheck()`) : elle se lit à un centime de taxe près.
 *
 * Le décor est la structure F5, que la scène rend assujettie, à l'engagement ou au livre des recettes, dans la
 * transaction de chaque cas.
 */
class FinalSettlementVatPendingTest extends \preaccounting\FecFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	private const ACCOUNTS = ['0' => '708', '5.5' => '701', '20' => '707'];
	private const FIELDS = ['5.5' => '0105', '20' => '0207'];

	private const ITEMS = [[60.00, 5.5], [40.00, 20.0]];
	private const DUE = ['5.5' => [56.87, 3.13], '20' => [33.33, 6.67]];

	/**
	 * La taxe nette de la finale : celle de la vente moins celle des deux acomptes, dont chacun porte le quart de la vente,
	 * 15 € à 5,5 % et 10 € à 20 %, soit 0,78 € (15 − 15 ÷ 1,055) et 1,67 € (10 − 10 ÷ 1,2). 3,13 − 1,56 = 1,57 ; 6,67 − 3,34 = 3,33.
	 */
	private const NET = ['5.5' => 1.57, '20' => 3.33];

	/** Les deux acomptes de 25 € : au cahier comme une vente puis facturé en acompte, ou au cahier sur sa facture d'acompte ; puis par virement. */
	private const DEPOSITS = [
		'acomptes au cahier comme une vente et par virement' => ['vente', 'virement'],
		'acomptes au cahier et par virement' => ['cahier', 'virement'],
	];

	/**
	 * Les deux règlements de 25 € de la finale. `cahier sans import` : le règlement est mis au cahier, et sa ligne n'entre
	 * en comptabilité qu'à l'import suivant, après le virement saisi ensuite. Le dernier règlement par l'ordre de saisie
	 * est alors le virement, importé le premier. `import` : la finale entre au journal avant tout règlement, et sa taxe attend
	 * au 44588 aux encaissements ; sans lui, une finale réglée d'abord au cahier n'entre qu'une fois soldée, en vente
	 * directe, et rien n'attend au 44588.
	 */
	private const FINALS = [
		'finale par virement puis au cahier' => ['virement', 'cahier'],
		'finale au cahier puis par virement' => ['cahier', 'virement'],
		'finale au cahier, importée après le virement saisi ensuite' => ['cahier sans import', 'virement'],
		'finale importée, au cahier puis par virement' => ['import', 'cahier', 'virement'],
		'finale importée, au cahier, importée après le virement saisi ensuite' => ['import', 'cahier sans import', 'virement'],
	];

	private const MONTHS = ['2026-03-15', '2026-04-15'];

	private bool $hasVat;

	public function setUp(): void {
		parent::setUp();
		$this->hasVat = \structure\Structure::getConnected()->conf()['hasVat'];
	}

	public function tearDown(): void {
		parent::tearDown();
		\structure\Structure::getConnected()->conf()['hasVat'] = $this->hasVat;
	}

	public function testLastSettlementClearsVatPending(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				$isCash = ($accountingType === \financialYear\FinancialYear::ACCRUAL and $vatChargeability === \structure\Configuration::CASH);

				foreach(self::DEPOSITS as $deposit => $depositMethods) {
					foreach(self::FINALS as $final => $finalMethods) {

						$label = $accountingMode.', '.($hasVat ? 'assujettie' : 'non assujettie').', '.$keeping.', '.$deposit.', '.$final;

						if($this->prepareScene($accountingMode, $accountingType, $vatChargeability, $hasVat) === FALSE) {
							return;
						}

						$before = $hasVat ? $this->getYearDeclarations() : [];
						$operationLast = $this->getOperationLast();

						$this->setClock(self::MONTHS[0].' 12:00:00');

						$eSale = $this->createSaleWithItems($this->getItems(self::ITEMS), ['hasVat' => $hasVat], withPayment: FALSE);

						foreach($depositMethods as $method) {
							$this->payDeposit($eSale, $method);
						}

						$this->setClock(self::MONTHS[1].' 12:00:00');

						$eInvoiceFinal = $this->createInvoice($eSale);

						foreach($finalMethods as $method) {
							$this->payFinal($eInvoiceFinal, $method);
						}

						if(in_array('cahier sans import', $finalMethods, TRUE)) {
							$this->assertTrue($this->isCashImportedAfterTransfer($eInvoiceFinal), $label.' : la ligne de caisse entre au journal après le virement');
						}

						$balances = $this->getBalances($operationLast);

						if($hasVat === FALSE) {

							$this->assertEquals([], $balances['445'], $label.' : aucune ligne de taxe');
							$this->assertEquals(100.0, $balances['70'], $label.' : le 70 porte la vente TTC');
							continue;

						}

						$this->assertEquals(0.0, $balances['44588'], $label.' : 44588 soldé');

						$this->assertEquals(round(self::DUE['5.5'][0] + self::DUE['20'][0], 2), $balances['70'], $label.' : le 70 porte la base de la vente');

						// La ligne de caisse du dernier règlement porte le reste de la taxe nette de la finale, que le cahier affiche : la
						// ventilation ne dépend pas de la tenue, et seul l'encaissement écrit au 44571 la taxe du virement au jour du virement
						if($isCash and $final === 'finale par virement puis au cahier') {

							$settled = $this->getFinalSettledVat($eInvoiceFinal);

							foreach(self::NET as $vatRate => $net) {
								$this->assertEquals($net, round(($settled['virement'][$vatRate] ?? 0.0) + ($settled['cahier'][$vatRate] ?? 0.0), 2), $label.' : virement et ligne de caisse font la taxe nette à '.$vatRate.' %');
							}

						}

						$after = $this->getYearDeclarations();

						foreach(['CA3', 'CA12A'] as $cerfa) {

							foreach(self::DUE as $vatRate => [$base, $tax]) {

								$field = self::FIELDS[$vatRate];

								$baseDeclared = round(($after[$cerfa][$field.'-base'] ?? 0.0) - ($before[$cerfa][$field.'-base'] ?? 0.0), 2);
								$taxDeclared = round(($after[$cerfa][$field] ?? 0.0) - ($before[$cerfa][$field] ?? 0.0), 2);

								$this->assertEquals($tax, $taxDeclared, $label.', '.$cerfa.' : taxe à '.$vatRate.' %, '.$taxDeclared.' pour un dû de '.$tax);

								if($isCash) {
									$this->assertTrue(abs($baseDeclared - $base) <= round(0.01 / ((float)$vatRate / 100), 2) + 0.001, $label.', '.$cerfa.' : base à '.$vatRate.' %, '.$baseDeclared.' pour un dû de '.$base);
								} else {
									$this->assertEquals($base, $baseDeclared, $label.', '.$cerfa.' : base à '.$vatRate.' %');
								}

							}

						}

					}
				}

			}

		});

	}

	/** Les tenues d'un régime : `[type de comptabilité, exigibilité de la TVA]`. */
	private function getKeepings(string $accountingMode): array {

		return match($accountingMode) {
			\financialYear\FinancialYear::ACCOUNTING => [
				'engagement, débits' => [\financialYear\FinancialYear::ACCRUAL, \structure\Configuration::DEBIT],
				'engagement, encaissements' => [\financialYear\FinancialYear::ACCRUAL, \structure\Configuration::CASH],
				'trésorerie' => [\financialYear\FinancialYear::CASH, \structure\Configuration::CASH],
			],
			\financialYear\FinancialYear::CASH_RECEIPTS => [
				'livre des recettes' => [\financialYear\FinancialYear::CASH, \structure\Configuration::CASH],
			],
		};

	}

	/** Une transaction neuve par cas, les deux mois posés dans la tenue du cas. */
	private function prepareScene(string $accountingMode, string $accountingType, string $vatChargeability, bool $hasVat): bool {

		$this->tearDown();
		$this->setUp();

		foreach(self::MONTHS as $date) {

			$this->setClock($date.' 12:00:00');

			if($this->requireFinancialYear() === FALSE) {
				return FALSE;
			}

			$this->setAccountingMode($accountingMode);
			$this->setAccountingType($accountingType);

			foreach(self::ACCOUNTS as $account) {
				$this->openAccount($account, 'Produits '.$account.' du décor');
			}

			$this->setAdminOnline();
			$this->setHasVat($hasVat);
			$this->setVatChargeability($vatChargeability);

		}

		return TRUE;

	}

	/** Un acompte de 25 €, sa facture d'acompte, son règlement, puis l'import du mois. */
	private function payDeposit(\selling\Sale $eSale, string $method): void {

		if($method === 'virement') {

			$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 25.00, $this->getMethodTransfer());
			$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePayment));
			$this->reconcile($eInvoiceDeposit, $ePayment, 25.00);

		} else if($method === 'vente') {

			$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 25.00);

			$eSaleRatio = \selling\SaleLib::getById($eSale['id']);
			$eSaleRatio['cItem'] = \selling\ItemLib::getBySale($eSaleRatio);

			foreach(\payment\PaymentTransactionLib::getRatios($eSaleRatio, \payment\PaymentLib::getById($ePayment['id'])) as $ratio) {
				$this->createCashOnRegister($eSaleRatio, $ePayment, $ratio);
			}

			$this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, \payment\PaymentLib::getById($ePayment['id'])));

		} else {

			$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 25.00);
			$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePayment));
			$this->settleRegister(\selling\InvoiceLib::getById($eInvoiceDeposit['id']), $ePayment);

		}

		$this->importMonth();

	}

	/**
	 * Un pas de la finale (FINALS) : `import`, l'import du mois sans règlement ; sinon un règlement de 25 €, par virement ou
	 * au cahier, puis l'import du mois, sauf pour `cahier sans import`.
	 */
	private function payFinal(\selling\Invoice $eInvoiceFinal, string $method): void {

		if($method === 'import') {
			$this->importMonth();
			return;
		}

		$eInvoiceFinal = \selling\InvoiceLib::getById($eInvoiceFinal['id']);

		if($method === 'virement') {
			$ePayment = $this->createPayment($eInvoiceFinal, 25.00, $this->getMethodTransfer());
			$this->reconcile($eInvoiceFinal, $ePayment, 25.00);
		} else {
			$this->settleRegister($eInvoiceFinal, $this->createPayment($eInvoiceFinal, 25.00));
		}

		if($method !== 'cahier sans import') {
			$this->importMonth();
		}

	}

	/**
	 * Le règlement d'une facture mis au cahier comme l'écran de caisse le pose : une ligne par taux, aux montants de la
	 * ventilation du règlement (`\cash\SuggestionLib::importCreateFromRatios()`).
	 */
	private function settleRegister(\selling\Invoice $eInvoice, \payment\Payment $ePayment): void {

		$eInvoice = $this->getInvoiceForFec($eInvoice['id']);

		$cItem = new \Collection();

		foreach($eInvoice['cSale'] as $eSale) {
			$cItem->mergeCollection(\selling\ItemLib::getBySale($eSale));
		}

		$eInvoice['cItem'] = $cItem;

		foreach(\payment\PaymentTransactionLib::getRatios($eInvoice, \payment\PaymentLib::getById($ePayment['id'])) as $ratio) {
			$this->createCashOnRegister(\selling\InvoiceLib::getById($eInvoice['id']), $ePayment, $ratio);
		}

	}

	private function createCashOnRegister(\selling\Sale|\selling\Invoice $eDocument, \payment\Payment $ePayment, array $ratio): void {

		$source = ($eDocument instanceof \selling\Sale) ? \cash\Cash::SELL_SALE : \cash\Cash::SELL_INVOICE;
		$field = ($eDocument instanceof \selling\Sale) ? 'sale' : 'invoice';

		$eCash = new \cash\Cash([
			'register' => \cash\RegisterLib::getById($this->getRegister()['id']),
			'date' => \Clock::date(),
			'source' => $source,
			'type' => \cash\Cash::CREDIT,
			'amountIncludingVat' => $ratio['amountIncludingVat'],
			'amountExcludingVat' => $ratio['amountExcludingVat'],
			'vat' => $ratio['vat'],
			'vatRate' => $ratio['vatRate'],
			'hasVat' => ($ratio['vatRate'] > 0),
			'description' => 'Ligne du décor ('.$source.')',
			$field => $eDocument,
			'payment' => $ePayment,
			'customer' => $eDocument['customer'],
		]);

		\cash\SuggestionLib::importCreate($eCash);
		\cash\CashLib::validateUntilDate($eCash['register'], \Clock::date());

	}

	private function reconcile(\selling\Invoice $eInvoice, \payment\Payment $ePayment, float $amount): void {

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, $amount, 'Virement du décor FEC'),
			'source' => \bank\Reconciliation::INVOICE,
			'payment' => \payment\PaymentTransactionLib::getAll($eInvoice, \payment\Payment::getSelection() + ['invoice' => \selling\Invoice::getSelection()])->find(fn(\payment\Payment $e) => $e->is($ePayment), limit: 1, default: new \payment\Payment()),
			'invoice' => \selling\InvoiceLib::getById($eInvoice['id']),
			'amount' => $amount,
		]));

	}

	/**
	 * L'import des factures puis du cahier du mois, comme l'écran de précomptabilité le lance, le plan comptable relu à
	 * chaque import (`\account\AccountLib::deferred()`).
	 */
	private function importMonth(): void {

		$eStructure = $this->getStructureAccounting();
		\account\AccountLib::emptyCache($eStructure, $eStructure['eFinancialYear']);

		\preaccounting\ImportLib::do($eStructure, 'invoice', substr(\Clock::date(), 0, 7).'-01', new \cash\Register(), \invoicing\Invoicing::OUT);
		$this->importCash();

	}

	private function getOperationLast(): int {
		return (int)\journal\Operation::model()->getValue(new \Sql('MAX(id)', 'int'));
	}

	/**
	 * Depuis `$operationLast` : le 44588 et le 70, au crédit ; les lignes de taxe (445), par compte.
	 *
	 * @return array{44588: float, 70: float, 445: array<string, float>}
	 */
	private function getBalances(int $operationLast): array {

		$balances = ['44588' => 0.0, '70' => 0.0, '445' => []];

		foreach(\journal\Operation::model()->select(['accountLabel', 'type', 'amount'])->whereId('>', $operationLast)->getCollection() as $eOperation) {

			$amount = (($eOperation['type'] === \journal\Operation::CREDIT) ? 1 : -1) * (float)$eOperation['amount'];

			if(str_starts_with($eOperation['accountLabel'], \account\AccountSetting::VAT_SELL_PENDING_CLASS)) {
				$balances['44588'] = round($balances['44588'] + $amount, 2);
			}

			if(str_starts_with($eOperation['accountLabel'], '445')) {
				$balances['445'][$eOperation['accountLabel']] = round(($balances['445'][$eOperation['accountLabel']] ?? 0.0) + $amount, 2);
			}

			if(str_starts_with($eOperation['accountLabel'], '70')) {
				$balances['70'] = round($balances['70'] + $amount, 2);
			}

		}

		return $balances;

	}

	/** La première écriture des lignes de caisse de la finale suit la dernière de son virement. */
	private function isCashImportedAfterTransfer(\selling\Invoice $eInvoiceFinal): bool {

		$hashesTransfer = \payment\Payment::model()
			->whereInvoice($eInvoiceFinal)
			->whereMethod($this->getMethodTransfer())
			->getColumn('accountingHash');

		$hashesCash = \cash\Cash::model()
			->whereInvoice($eInvoiceFinal)
			->getColumn('accountingHash');

		if(in_array(NULL, $hashesTransfer, TRUE) or in_array(NULL, $hashesCash, TRUE) or $hashesTransfer === [] or $hashesCash === []) {
			return FALSE;
		}

		$lastTransfer = \journal\Operation::model()->whereHash('IN', $hashesTransfer)->getValue(new \Sql('MAX(id)', 'int'));
		$firstCash = \journal\Operation::model()->whereHash('IN', $hashesCash)->getValue(new \Sql('MIN(id)', 'int'));

		return ($firstCash > $lastTransfer);

	}

	/**
	 * La taxe des règlements de la finale, par taux : celle que le virement a écrite au 44571, et celle des lignes de caisse
	 * telles que le cahier les porte.
	 *
	 * @return array{virement: array<string, float>, cahier: array<string, float>}
	 */
	private function getFinalSettledVat(\selling\Invoice $eInvoiceFinal): array {

		$settled = ['virement' => [], 'cahier' => []];

		$hashes = \payment\Payment::model()
			->whereInvoice($eInvoiceFinal)
			->whereMethod($this->getMethodTransfer())
			->getColumn('accountingHash');

		$cOperation = \journal\Operation::model()
			->select(['type', 'amount', 'vatRate'])
			->whereHash('IN', $hashes)
			->whereAccountLabel('LIKE', \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT.'%')
			->getCollection();

		foreach($cOperation as $eOperation) {
			$vatRate = (string)(float)$eOperation['vatRate'];
			$settled['virement'][$vatRate] = round(($settled['virement'][$vatRate] ?? 0.0) + (($eOperation['type'] === \journal\Operation::CREDIT) ? 1 : -1) * (float)$eOperation['amount'], 2);
		}

		foreach(\cash\Cash::model()->select(['vat', 'vatRate'])->whereInvoice($eInvoiceFinal)->getCollection() as $eCash) {
			$vatRate = (string)(float)$eCash['vatRate'];
			$settled['cahier'][$vatRate] = round(($settled['cahier'][$vatRate] ?? 0.0) + (float)$eCash['vat'], 2);
		}

		return $settled;

	}

	/** La taxe de l'année : la somme des CA3 mensuelles des deux mois, et la CA12A annuelle. */
	private function getYearDeclarations(): array {

		$ca3 = [];

		$this->setVatSettings(\financialYear\FinancialYear::REEL_NORMAL, \financialYear\FinancialYear::MONTHLY);

		foreach(self::MONTHS as $date) {

			$this->setClock($date.' 12:00:00');

			foreach($this->getDeclaration() as $field => $value) {
				if(is_numeric($value)) {
					$ca3[$field] = round(($ca3[$field] ?? 0.0) + $value, 2);
				}
			}

		}

		$this->setVatSettings(\financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, \financialYear\FinancialYear::ANNUALLY);

		return [
			'CA3' => $ca3,
			'CA12A' => array_filter($this->getDeclaration(), is_numeric(...)),
		];

	}

	/** La déclaration de la période du jour, par les appels de l'écran (`accounting/vat/page/vat.p.php`). */
	private function getDeclaration(): array {

		$eStructure = $this->getStructureAccounting();

		$allPeriods = VatLib::getAllPeriodForDeclaration($eStructure, $eStructure['eFinancialYear']);
		$period = array_find($allPeriods, fn(array $period) => $period['from'] <= \Clock::date() and $period['to'] >= \Clock::date());

		if($period === NULL) {
			throw new \Exception('No period for today, '.count($allPeriods).' found');
		}

		$vatParameters = VatLib::extractCurrentPeriod($allPeriods, $period['from']);
		$search = VatLib::getSearchForPeriod($vatParameters['from'], $vatParameters['to']);
		$eFinancialYearCerfa = VatLib::getFinancialYearForCerfa($vatParameters);

		return VatLib::getVatDataDeclaration($eStructure, $vatParameters['financialYear'], $search, precision: 2, eFinancialYearCerfa: $eFinancialYearCerfa);

	}

	/** Le régime de TVA de l'exercice du jour. */
	private function setVatSettings(string $vatSystem, string $vatFrequency): void {

		// Sans build() : le décor pose deux constantes du module, il n'y a ni saisie ni borne à valider
		\financialYear\FinancialYear::model()
			->whereStartDate('<=', \Clock::date())
			->whereEndDate('>=', \Clock::date())
			->update(['vatSystem' => $vatSystem, 'vatFrequency' => $vatFrequency]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** Les articles de la vente, un produit par taux sur son compte de produit. */
	private function getItems(array $items): array {

		$hasVat = \structure\Structure::getConnected()->conf()['hasVat'];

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

	/** L'assujettissement de la structure, écrit en base et relu par la structure connectée, qui le mémoïse. */
	private function setHasVat(bool $hasVat): void {

		// Sans build() : le décor pose un booléen déjà typé, il n'y a ni saisie ni borne à valider
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;

	}

}
?>
