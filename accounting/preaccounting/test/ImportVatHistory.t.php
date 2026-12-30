<?php
namespace preaccounting;

/**
 * L'import d'un mois lit l'historique de la redevabilité de la TVA une fois pour toutes ses écritures, et donne à chaque
 * ligne la règle de TVA de sa date : un changement au milieu du mois sépare deux lignes de caisse, et deux lignes de la
 * même pièce.
 *
 * Une pièce qui porte sa TVA reçoit sa règle du document (ImportLib::hasVatLine()), et ne lit cet historique que pour ses
 * lignes sans règle, la banque par exemple. Les ventes du décor n'ont donc pas de TVA, sauf dans les deux cas d'une sortie
 * de la TVA : une vente livrée avant elle, et une facture qui mentionne la taxe, la gardent à l'import.
 *
 * Lancement : dev/test package=preaccounting file=ImportVatHistory
 */
class ImportVatHistoryTest extends FecFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	private const MONTH = '2026-12';
	private const DAY_CHANGE = '2026-12-10';
	private const ACCOUNT_WALLET = '758';

	/** Les jours des ventes, avant le changement, son jour et après lui, et si elles tombent après. */
	private const DAYS = [
		'2026-12-04' => FALSE,
		'2026-12-09' => FALSE,
		self::DAY_CHANGE => TRUE,
		'2026-12-18' => TRUE,
	];

	public function testEachRegimeTheMonthReadsTheHistoryOnce(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			$this->setRegime($accountingMode);

			foreach([FALSE, TRUE] as $hasHistory) {

				$label = $accountingMode.($hasHistory ? ', '.json_encode($hasVat === FALSE).' puis '.json_encode($hasVat) : ', '.json_encode($hasVat).', historique vide');

				$this->setHasVat($hasVat, $hasHistory);

				$eRegisterOne = $this->createRegisterWithSales([self::DAY_CHANGE]);
				$readsOne = $this->countReads(fn() => $this->importRegister($eRegisterOne));

				$eRegister = $this->createRegisterWithSales(array_keys(self::DAYS));
				$readsFour = $this->countReads(fn() => $this->importRegister($eRegister));

				$expected = [];

				foreach(self::DAYS as $date => $isAfter) {
					$expected[$date] = $this->getRule(($hasHistory and $isAfter === FALSE) ? $hasVat === FALSE : $hasVat);
				}

				$received = [];

				foreach(\cash\Cash::model()->select('accountingHash', 'date')->whereRegister($eRegister)->whereSource(\cash\Cash::SELL_MANUAL)->sort('date')->getCollection() as $eCash) {
					$received[$eCash['date']] = $this->getSaleOperation($eCash['accountingHash'])['vatRule'];
				}

				$this->assertEquals($expected, $received, $label.' : chaque écriture porte la règle de sa date');
				$this->assertEquals([1, 1], [$readsOne, $readsFour], $label.' : une lecture pour une vente comme pour quatre');

			}

		});

	}

	/** Les factures, à leur écriture ou à leur règlement selon le régime, et les cagnottes : chaque source lit une fois. */
	public function testEachRegimeEverySourceReadsTheHistoryOnce(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			$this->setRegime($accountingMode);
			$this->setHasVat($hasVat, TRUE);
			$this->setWalletCustomerAccountNumber(\account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS);
			$this->setAdminOnline();

			// À l'engagement la facture entre au mois de sa date, le premier de l'exercice, au livre des recettes à son règlement
			$monthInvoice = match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => substr($this->getFinancialYear()['startDate'], 0, 7),
				\financialYear\FinancialYear::CASH_RECEIPTS => self::MONTH,
			};

			foreach([1, 3] as $count) {

				$label = $accountingMode.', '.json_encode($hasVat).', '.$count;
				$invoices = [];
				$wallets = [];

				for($i = 0; $i < $count; $i++) {

					$invoices[] = $this->createInvoiceReconciled([[60.00, 0.0]], 60.00);

					$eWallet = new \payment\Wallet([
						'customer' => $this->getCustomer(),
						'structure' => $this->getStructureFull(),
						'source' => \payment\Wallet::IN_MANUAL,
						'amount' => 30.0,
						'accountNumber' => self::ACCOUNT_WALLET,
					]);
					\payment\WalletLib::create($eWallet);
					$wallets[] = $eWallet['id'];

				}

				$readsInvoice = $this->countReads(fn() => ImportLib::do($this->getStructureAccounting(), 'invoice', $monthInvoice.'-01', $this->getRegister()));
				$readsWallet = $this->countReads(fn() => ImportLib::do($this->getStructureAccounting(), 'wallet', self::MONTH.'-01', $this->getRegister()));

				foreach($invoices as [$eInvoice, $ePayment]) {
					$hash = match($accountingMode) {
						\financialYear\FinancialYear::ACCOUNTING => \selling\InvoiceLib::getById($eInvoice['id'])['accountingHash'],
						\financialYear\FinancialYear::CASH_RECEIPTS => \payment\PaymentLib::getById($ePayment['id'])['accountingHash'],
					};
					$this->assertTrue($hash !== NULL, $label.' : la facture est importée');
				}

				$this->assertEquals($count, \payment\Wallet::model()->whereId('IN', $wallets)->whereAccountingHash('!=', NULL)->count(), $label.' : les cagnottes sont importées');
				$this->assertEquals([1, 1], [$readsInvoice, $readsWallet], $label.' : une lecture par source, factures puis cagnottes');

			}

		});

	}

	/** Deux lignes d'une même pièce de part et d'autre du changement : chacune la règle de sa date. */
	public function testEachRegimeTwoLinesOfOnePieceFollowTheirDates(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			$label = $accountingMode.', '.json_encode($hasVat === FALSE).' puis '.json_encode($hasVat);

			$this->setRegime($accountingMode);
			$this->setHasVat($hasVat, TRUE);
			$this->setAdminOnline();

			$eStructure = $this->getStructureAccounting();
			$eFinancialYear = \financialYear\FinancialYearLib::getOpenFinancialYearByDate(self::DAY_CHANGE);
			$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_IMPORT_SELLING);

			$eRegister = $this->createRegisterWithSales([self::DAY_CHANGE]);

			$cOperation = new \ReflectionMethod(ImportLib::class, 'getOperationsForImport')->invoke(NULL, $eStructure, 'cash', self::MONTH.'-01', self::MONTH.'-31', $eRegister, \invoicing\Invoicing::OUT, new \Collection(), TRUE);
			$line = array_find($cOperation->last()['operations'], fn(array $line) => \account\AccountLabelLib::isFromClass($line[FecLib::FEC_COLUMN_ACCOUNT_LABEL], self::ACCOUNT_SALE));

			$fecData = [];

			foreach(array_keys(self::DAYS) as $date) {
				$fecData[] = [FecLib::FEC_COLUMN_DATE => str_replace('-', '', $date)] + $line;
			}

			$reads = $this->countReads(fn() => new \ReflectionMethod(ImportLib::class, 'createOperations')->invoke(NULL,
				$eFinancialYear, $fecData, \account\AccountLib::deferred($eStructure, $eFinancialYear), \payment\MethodLib::getByStructure($eStructure, NULL, FALSE),
				new \journal\Operation(['hash' => $hash, 'thirdParty' => new \thirdParty\ThirdParty()]), new \bank\Cashflow()
			));

			$expected = [];

			foreach(self::DAYS as $date => $isAfter) {
				$expected[$date] = $this->getRule($isAfter ? $hasVat : $hasVat === FALSE);
			}

			$received = [];

			foreach(\journal\Operation::model()->select('date', 'vatRule')->whereHash($hash)->sort('date')->getCollection() as $eOperation) {
				$received[$eOperation['date']] = $eOperation['vatRule'];
			}

			$this->assertEquals($expected, $received, $label.' : chaque ligne porte la règle de sa date');
			$this->assertEquals(1, $reads, $label.' : une lecture pour les quatre lignes');

		});

	}

	/**
	 * Une vente de 120,00 TTC à 20 % livrée avant la sortie de la TVA et importée après : 120,00 / 1,2 = 100,00 au produit
	 * et 20,00 de TVA collectée, payée avant comme après la sortie. La taxe suit la livraison (BOI-TVA-DECLA-40-10-20,
	 * § 190, et BOI-TVA-SECT-80-10-20-20, § 190).
	 */
	public function testSaleDeliveredBeforeTheExitKeepsItsVat(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		// Le solde de chaque compte, débit moins crédit : le livre des recettes n'écrit pas la caisse
		$expectedByMode = [
			\financialYear\FinancialYear::ACCOUNTING => ['44571000' => -20.00, '51130000' => 120.00, '70700000' => -100.00],
			\financialYear\FinancialYear::CASH_RECEIPTS => ['44571000' => -20.00, '70000000' => -100.00],
		];

		foreach($expectedByMode as $accountingMode => $expected) {

			$this->setRegime($accountingMode);

			foreach(self::DAYS as $paidAt => $isAfter) {

				$label = $accountingMode.', payée le '.$paidAt.($isAfter ? ', après la sortie' : ', avant la sortie');

				$this->setHasVat(TRUE, FALSE);

				$eSale = $this->createSaleWithItems([[120.00, 20.0]], ['deliveredAt' => array_key_first(self::DAYS)], withPayment: FALSE);

				$this->setHasVat(FALSE, TRUE);

				$eRegister = $this->createRegisterWithPayment($eSale, $paidAt);
				$this->importRegister($eRegister);

				$hash = (string)\cash\Cash::model()
					->whereRegister($eRegister)
					->whereSource(\cash\Cash::SELL_SALE)
					->getValue('accountingHash');

				$this->assertEquals($expected, $this->aggregateOperations($hash), $label);
				$this->assertEquals([\journal\Operation::VAT_STD_COLLECTED], $this->getProductRules([$hash]), $label.' : le produit se déclare taxé');

			}

		}

	}

	/**
	 * La même vente livrée après la sortie, mais sur une facture émise qui mentionne la taxe : 100,00 au produit et 20,00
	 * de TVA, facturée avant comme après la sortie. Qui mentionne la taxe sur une facture la doit du seul fait de sa
	 * facturation (CGI, art. 283, 3 ; repris au 1er janvier 2027 par CIBS, art. L212-9, et CIBS, art. L215-11).
	 */
	public function testInvoiceWithVatKeepsItAfterTheExit(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		// Facture et règlement ensemble, ce que le règlement solde s'annulant
		$expectedByMode = [
			\financialYear\FinancialYear::ACCOUNTING => ['44571000' => -20.00, '51200000' => 120.00, '70700000' => -100.00],
			\financialYear\FinancialYear::CASH_RECEIPTS => ['44571000' => -20.00, '70000000' => -100.00],
		];

		foreach($expectedByMode as $accountingMode => $expected) {

			$this->setRegime($accountingMode);

			foreach(self::DAYS as $date => $isAfter) {

				$label = $accountingMode.', facturée le '.$date.($isAfter ? ', après la sortie' : ', avant la sortie');

				$this->setHasVat(TRUE, FALSE);

				$eSale = $this->createSaleWithItems([[120.00, 20.0]], ['deliveredAt' => array_key_last(self::DAYS)], withPayment: FALSE);
				$eInvoice = $this->createInvoice($eSale);

				\selling\Invoice::model()->update($eInvoice, ['date' => $date]);

				$ePayment = $this->addPaymentReconciled($eInvoice, 120.00);

				$this->setHasVat(FALSE, TRUE);
				$this->setAdminOnline();

				ImportLib::do($this->getStructureAccounting(), 'invoice', self::MONTH.'-01', $this->getRegister());

				$hashes = array_filter([
					\selling\InvoiceLib::getById($eInvoice['id'])['accountingHash'],
					\payment\PaymentLib::getById($ePayment['id'])['accountingHash'],
				]);

				$received = [];

				foreach($hashes as $hash) {
					foreach($this->aggregateOperations($hash) as $accountLabel => $amount) {
						$received[$accountLabel] = round(($received[$accountLabel] ?? 0.0) + $amount, 2);
					}
				}

				ksort($received, SORT_STRING);

				$this->assertEquals($expected, array_filter($received), $label);
				$this->assertEquals([\journal\Operation::VAT_STD_COLLECTED], $this->getProductRules($hashes), $label.' : le produit se déclare taxé');

			}

		}

	}

	/** Un cahier neuf où le règlement de la vente entre par ses suggestions, à sa date, puis se valide. */
	private function createRegisterWithPayment(\selling\Sale $eSale, string $date): \cash\Register {

		// Les comptes de caisse et de banque du décor
		$this->getRegister();

		$eRegister = $this->createRegisterOpen(self::INITIAL_BALANCE, $this->getMethod(), TRUE);

		$ePayment = new \payment\Payment([
			'method' => $this->getMethod(),
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => $eSale['priceIncludingVat'],
			'paidAt' => $date,
		]);

		\payment\PaymentTransactionLib::createForTransaction($eSale, $ePayment);

		\cash\SuggestionLib::import(\cash\RegisterLib::getById($eRegister['id']), \cash\Cash::SELL_SALE, $ePayment['id']);
		\cash\CashLib::validateUntilDate($eRegister, \Clock::date());

		return $eRegister;

	}

	/**
	 * Un cahier neuf et une vente saisie sans TVA à chaque date, dans l'ordre : sa règle ne vient que de la redevabilité et
	 * du compte. Un cahier par import, une date validée ne recevant plus de ligne.
	 */
	private function createRegisterWithSales(array $dates): \cash\Register {

		// Les comptes de caisse et de banque du décor
		$this->getRegister();

		$eRegister = $this->createRegisterOpen(self::INITIAL_BALANCE, $this->getMethod(), TRUE);

		foreach($dates as $date) {

			\cash\CashLib::create(new \cash\Cash($this->splitVat(50.00, 0.0) + [
				'register' => $eRegister,
				'date' => $date,
				'source' => \cash\Cash::SELL_MANUAL,
				'type' => \cash\Cash::CREDIT,
				'amountIncludingVat' => 50.00,
				'accountNumber' => self::ACCOUNT_SALE,
				'description' => 'Vente du '.$date,
			]));

		}

		\cash\CashLib::validateUntilDate($eRegister, \Clock::date());

		return $eRegister;

	}

	private function importRegister(\cash\Register $eRegister): void {

		$this->setAdminOnline();

		ImportLib::do($this->getStructureAccounting(), 'cash', self::MONTH.'-01', $eRegister);

	}

	private function getSaleOperation(string $hash): \journal\Operation {

		return \journal\Operation::model()
			->select(\journal\Operation::getSelection())
			->whereHash($hash)
			->whereAccountLabel('LIKE', self::ACCOUNT_SALE.'%')
			->get();

	}

	/** La règle de TVA de chaque ligne de produit de ces pièces, écrite au 707 en comptabilité et au 70 au livre des recettes. */
	private function getProductRules(array $hashes): array {

		// Ligne à ligne : getColumn() écarte les NULL, et une ligne de produit sans règle ne s'y lirait pas
		return \journal\Operation::model()
			->select('vatRule')
			->whereHash('IN', $hashes)
			->whereAccountLabel('LIKE', \account\AccountSetting::PRODUCT_ACCOUNT_CLASS.'%')
			->getCollection()
			->makeArray(fn(\journal\Operation $eOperation) => $eOperation['vatRule']);

	}

	private function getRule(bool $hasVat): string {
		return $hasVat ? \journal\Operation::VAT_STD_COLLECTED : \journal\Operation::VAT_0;
	}

	/** Le réglage du jour et, avec un historique, la redevabilité contraire jusqu'au jour du changement. */
	private function setHasVat(bool $hasVat, bool $hasHistory): void {

		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\ConfigurationLib::forget($this->eStructure);

		\structure\ConfigurationHistory::model()
			->whereStructure($this->eStructure)
			->whereField('hasVat')
			->delete();

		foreach($hasHistory ? ['2026-01-01' => $hasVat === FALSE, self::DAY_CHANGE => $hasVat] : [] as $effectiveAt => $value) {

			// Sans build() : il vérifierait la date d'effet postée, que le cas pose lui-même
			$eConfigurationHistory = new \structure\ConfigurationHistory([
				'structure' => $this->eStructure,
				'field' => 'hasVat',
				'value' => ['hasVat' => $value],
				'effectiveAt' => $effectiveAt,
			]);

			\structure\ConfigurationHistory::model()->insert($eConfigurationHistory);

		}

	}

	/** Les lectures de l'historique de la redevabilité, sans celles de l'exigibilité de la TVA, gardées dans la même table. */
	private function countReads(\Closure $run): int {

		$table = \structure\ConfigurationHistory::model()->getTable();

		return count(array_filter(\Database::capture($run), fn(string $query) => str_starts_with($query, 'SELECT') and str_contains($query, $table) and str_contains($query, '\'hasVat\'')));

	}

}
?>
