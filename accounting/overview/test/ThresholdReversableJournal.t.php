<?php
namespace overview;

/**
 * Les recettes du seuil du micro-BA (`ThresholdLib::getMicroBaReceipts()`) et les journaux extournables, en comptabilité
 * complète tenue en trésorerie : une vente compte une seule fois, l'année de son encaissement (BOI-BA-REG-10-20-10 § 1 et
 * § 80). Le seuil du réel normal a une autre lecture, celle des créances acquises (article 69 du CGI, V).
 *
 * Les attendus sont posés à la main. Les créances sont saisies par le formulaire du journal, au 701 que le micro-BA
 * retient, et l'ouverture de 2027 les contrepasse.
 *
 * Lancement : dev/test package=overview file=ThresholdReversableJournal
 */
class ThresholdReversableJournalTest extends \preaccounting\DepositInvoicingFixtureTest {

	const ACCOUNT = '701';
	const ACCOUNT_GRANT = '748';

	/** @var array<int, float> les recettes de la structure avant le cas */
	private array $receiptsBefore;

	/**
	 * Vente de 165,50, dont 150,00 hors taxes : 99,30 reçus en mai, puis la créance de 66,20 constatée à la clôture. Les
	 * 30,00 reçus en décembre sont importés après elle, et une écriture saisie à la main ramène la créance à 36,20.
	 */
	public function testACorrectedReceivableDoesNotLowerTheReceipts(): void {

		$this->eachCashKeeping(function(string $label, bool $hasVat, string $vatChargeability) {

			$this->start($vatChargeability, '2026-05-10 12:00:00');

			$eProduct = new \product\Product();
			$eSale = $this->createSaleWithItems([
				[105.50, $hasVat ? 5.5 : 0.0, $eProduct, self::ACCOUNT],
				[60.00, $hasVat ? 20.0 : 0.0, $eProduct, self::ACCOUNT],
			], ['hasVat' => $hasVat], withPayment: FALSE);

			$this->paySale($eSale, 99.30);
			$this->import('2026-05-01', 'sale');

			$this->setClock('2026-12-29 12:00:00');
			$hash = $this->accrue($eSale);

			$this->assertEquals([2026 => $hasVat ? 90.00 : 99.30, 2027 => 0.0], $this->getReceipts(), $label.' : la créance de clôture n\'est pas une recette');

			$this->setClock('2026-12-30 12:00:00');
			$this->paySale($eSale, 30.00);
			$this->import('2026-12-01', 'sale');

			$this->enter('2026-12-31', $this->getReversableJournal(), $hasVat ? [
				[$this->getLabel($hash, self::ACCOUNT), \journal\Operation::DEBIT, 27.19],
				[$this->getLabel($hash, \account\AccountSetting::VAT_CLASS), \journal\Operation::DEBIT, 2.81],
				[$this->getLabel($hash, '411'), \journal\Operation::CREDIT, 30.00],
			] : [
				[$this->getLabel($hash, self::ACCOUNT), \journal\Operation::DEBIT, 30.00],
				[$this->getLabel($hash, '411'), \journal\Operation::CREDIT, 30.00],
			]);

			$this->closeAndOpen([$this->getReversableJournal()]);

			$this->setClock('2027-01-20 12:00:00');
			$this->paySale($eSale, 36.20);
			$this->import('2027-01-01', 'sale');

			$this->assertEquals($hasVat ? [2026 => 117.19, 2027 => 32.81] : [2026 => 129.30, 2027 => 36.20], $this->getReceipts(), $label.' : les sommes reçues chaque année');

		});

	}

	/**
	 * Créance de 120,00 saisie à la main le dernier jour, réglée en janvier : comptée au règlement. Le journal est celui de
	 * la clôture, puis un journal que la structure a créé et dit extournable.
	 */
	public function testAReceivableEnteredByHandCountsOnceSettled(): void {

		$this->eachCashKeeping(function(string $label, bool $hasVat, string $vatChargeability) {

			foreach([TRUE, FALSE] as $isCustom) {

				$labelJournal = $label.' / '.($isCustom ? 'journal créé par la structure' : 'journal de la clôture');

				$this->start($vatChargeability, '2026-12-31 12:00:00');

				$eJournalCode = $isCustom ? $this->createReversableJournal() : $this->getReversableJournal();

				$this->enterSale('2026-12-31', '411', $eJournalCode, $hasVat);

				$this->assertEquals([2026 => 0.0, 2027 => 0.0], $this->getReceipts(), $labelJournal.' : rien n\'est encaissé en 2026');

				$this->closeAndOpen([$eJournalCode]);

				$this->setClock('2027-01-20 12:00:00');
				$this->enterSale('2027-01-20', '512', $this->getJournal(\journal\JournalSetting::JOURNAL_CODE_SELL), $hasVat);

				$this->assertEquals([2026 => 0.0, 2027 => $hasVat ? 100.00 : 120.00], $this->getReceipts(), $labelJournal.' : la vente compte à son règlement');

			}

		});

	}

	/** Hors d'un journal extournable, une vente compte : encaissée, au compte d'un client une fois payée, sans journal. */
	public function testAnOrdinaryJournalStaysCounted(): void {

		$this->eachCashKeeping(function(string $label, bool $hasVat, string $vatChargeability) {

			$this->start($vatChargeability, '2026-12-31 12:00:00');

			// Sans ce journal, aucun journal extournable n'existe peut-être, et le cas n'écarterait rien
			$this->getReversableJournal();

			$amount = $hasVat ? 100.00 : 120.00;

			$this->enterSale('2026-12-31', '512', $this->getJournal(\journal\JournalSetting::JOURNAL_CODE_SELL), $hasVat);
			$this->assertEquals([2026 => $amount, 2027 => 0.0], $this->getReceipts(), $label.' : la vente encaissée');

			$this->enterSale('2026-12-31', '411', $this->getJournal(\journal\JournalSetting::JOURNAL_CODE_SELL), $hasVat);
			$this->assertEquals([2026 => $amount, 2027 => 0.0], $this->getReceipts(), $label.' : la vente au compte du client, pas encore payée');

			$this->settle('2026-12-31');
			$this->assertEquals([2026 => 2 * $amount, 2027 => 0.0], $this->getReceipts(), $label.' : la vente au compte du client, payée');

			$cOperation = $this->enterSale('2026-12-31', '411', new \journal\JournalCode(), $hasVat);

			// Un compte peut donner son journal à la ligne : le cas veut celles qui n'en ont pas
			\journal\Operation::model()->whereId('IN', $cOperation)->update(['journalCode' => NULL]);
			$this->settle('2026-12-31');
			$this->assertEquals([2026 => 3 * $amount, 2027 => 0.0], $this->getReceipts(), $label.' : la vente sans journal');

		});

	}

	/** Une vente encaissée reste une recette de son année, même saisie dans un journal extournable. */
	public function testACollectedSaleStaysCountedInAReversableJournal(): void {

		$this->eachCashKeeping(function(string $label, bool $hasVat, string $vatChargeability) {

			$this->start($vatChargeability, '2026-12-31 12:00:00');

			$amount = $hasVat ? 100.00 : 120.00;
			$expected = 0.0;

			foreach(['512' => 'en banque', '531' => 'en caisse', '108' => 'par l\'exploitant', '455' => 'par un associé'] as $class => $collected) {

				$this->enterSale('2026-12-31', (string)$class, $this->getReversableJournal(), $hasVat);
				$expected += $amount;

				$this->assertEquals([2026 => $expected, 2027 => 0.0], $this->getReceipts(), $label.' : encaissée '.$collected);

			}

			$this->closeAndOpen([$this->getReversableJournal()]);

			$this->assertEquals([2026 => $expected, 2027 => 0.0], $this->getReceipts(), $label.' : l\'ouverture de 2027 ne la retire pas');

		});

	}

	/** Vente payée pour moitié dans la même écriture d'un journal extournable : la moitié reçue compte, l'autre une fois payée. */
	public function testAPartlyCollectedSaleStaysCounted(): void {

		$this->eachCashKeeping(function(string $label, bool $hasVat, string $vatChargeability) {

			$this->start($vatChargeability, '2026-12-31 12:00:00');

			$this->enter('2026-12-31', $this->getReversableJournal(), $hasVat ? [
				['512', \journal\Operation::DEBIT, 60.00],
				['411', \journal\Operation::DEBIT, 60.00],
				[self::ACCOUNT, \journal\Operation::CREDIT, 100.00],
				['44571', \journal\Operation::CREDIT, 20.00],
			] : [
				['512', \journal\Operation::DEBIT, 60.00],
				['411', \journal\Operation::DEBIT, 60.00],
				[self::ACCOUNT, \journal\Operation::CREDIT, 120.00],
			]);

			$amount = $hasVat ? 100.00 : 120.00;

			$this->assertEquals([2026 => $amount / 2, 2027 => 0.0], $this->getReceipts(), $label.' : la moitié reçue compte en 2026');

			$this->settle('2026-12-31', 60.00);
			$this->assertEquals([2026 => $amount, 2027 => 0.0], $this->getReceipts(), $label.' : toute la vente, une fois payée');

		});

	}

	/** Vente encaissée, dont 40,00 sont reportés au 487 dans un journal extournable : la somme reçue compte entière. */
	public function testADeferredPartDoesNotLowerTheReceipts(): void {

		$this->eachCashKeeping(function(string $label, bool $hasVat, string $vatChargeability) {

			$this->start($vatChargeability, '2026-12-31 12:00:00');

			$this->enterSale('2026-12-31', '512', $this->getJournal(\journal\JournalSetting::JOURNAL_CODE_SELL), $hasVat);
			$this->enter('2026-12-31', $this->getReversableJournal(), [
				[self::ACCOUNT, \journal\Operation::DEBIT, 40.00],
				['487', \journal\Operation::CREDIT, 40.00],
			]);

			$this->assertEquals([2026 => $hasVat ? 100.00 : 120.00, 2027 => 0.0], $this->getReceipts(), $label.' : le report ne baisse pas la recette');

		});

	}

	/**
	 * Aide de 1 423,75 saisie à recevoir le dernier jour, versée en janvier : comptée à son versement. Le journal est celui
	 * de la clôture, puis un journal que la structure a créé et dit extournable. Les écrans ne lisent pas les exercices à
	 * l'engagement : ce cas y éprouve la méthode seule.
	 */
	public function testAGrantToReceiveCountsOnceReceived(): void {

		$played = [];

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType, string $vatChargeability) use(&$played) {

			if($accountingMode !== \financialYear\FinancialYear::ACCOUNTING) {
				return;
			}

			$played[] = [$accountingType, $hasVat];

			foreach([TRUE, FALSE] as $isCustom) {

				$this->start($vatChargeability, '2026-12-31 12:00:00', $accountingType);

				$eJournalCode = $isCustom ? $this->createReversableJournal() : $this->getReversableJournal();

				$this->enter('2026-12-31', $eJournalCode, [
					['441', \journal\Operation::DEBIT, 1423.75],
					[self::ACCOUNT_GRANT, \journal\Operation::CREDIT, 1423.75],
				]);
				$this->closeAndOpen([$eJournalCode], self::ACCOUNT_GRANT);

				$this->setClock('2027-01-20 12:00:00');
				$this->enter('2027-01-20', $this->getJournal(\journal\JournalSetting::JOURNAL_CODE_SELL), [
					['512', \journal\Operation::DEBIT, 1423.75],
					[self::ACCOUNT_GRANT, \journal\Operation::CREDIT, 1423.75],
				]);

				$this->assertEquals([2026 => 0.0, 2027 => 1423.75], $this->getReceipts(), $label.($isCustom ? ', journal créé par la structure' : ', journal de la clôture').' : l\'aide compte l\'année de son versement');

			}

		});

		$this->assertAccrualAndCashPlayed($played);

	}

	/**
	 * Le réel normal suit les créances acquises (article 69 du CGI, V) : la créance saisie dans un journal extournable y
	 * reste une recette de 2026, son extourne et sa facture s'annulent en 2027.
	 */
	public function testTheRealNormalKeepsTheAcquiredReceivable(): void {

		$played = [];

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType, string $vatChargeability) use(&$played) {

			if($accountingMode !== \financialYear\FinancialYear::ACCOUNTING) {
				return;
			}

			$played[] = [$accountingType, $hasVat];

			$this->start($vatChargeability, '2026-12-31 12:00:00', $accountingType);
			$before = $this->readRealNormalReceipts();

			$this->enterSale('2026-12-31', '411', $this->getReversableJournal(), $hasVat);
			$this->closeAndOpen([$this->getReversableJournal()]);

			$this->setClock('2027-01-20 12:00:00');
			$this->enterSale('2027-01-20', '411', $this->getJournal(\journal\JournalSetting::JOURNAL_CODE_SELL), $hasVat);

			$after = $this->readRealNormalReceipts();

			$this->assertEquals([2026 => $hasVat ? 100.00 : 120.00, 2027 => 0.0], [2026 => round($after[2026] - $before[2026], 2), 2027 => round($after[2027] - $before[2027], 2)], $label.' : la créance compte l\'année où elle est acquise');

		});

		$this->assertAccrualAndCashPlayed($played);

	}

	/** @param list<array{string, bool}> $played les tenues jouées, avec TVA ou non */
	private function assertAccrualAndCashPlayed(array $played): void {

		foreach([\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::CASH] as $accountingType) {
			foreach([TRUE, FALSE] as $hasVat) {
				$this->assertTrue(in_array([$accountingType, $hasVat], $played, TRUE), $accountingType.', '.($hasVat ? 'avec' : 'sans').' TVA : jouée');
			}
		}

	}

	/** La comptabilité complète en trésorerie : TVA à l'encaissement, TVA sur les débits, puis sans TVA. */
	private function eachCashKeeping(\Closure $scenario): void {

		$played = [];

		$this->eachKeeping(function(string $keeping, bool $hasVat, string $accountingMode, string $accountingType) use($scenario, &$played) {

			if($accountingMode !== \financialYear\FinancialYear::ACCOUNTING or $accountingType !== \financialYear\FinancialYear::CASH) {
				return;
			}

			foreach($hasVat ? [\structure\Configuration::CASH, \structure\Configuration::DEBIT] : [\structure\Configuration::CASH] as $vatChargeability) {
				$played[] = [$hasVat, $vatChargeability];
				$scenario($keeping.($hasVat ? ', TVA '.$vatChargeability : ''), $hasVat, $vatChargeability);
			}

		});

		$this->assertEquals([[TRUE, \structure\Configuration::CASH], [TRUE, \structure\Configuration::DEBIT], [FALSE, \structure\Configuration::CASH]], $played, 'les trois tenues sont jouées');

	}

	private function start(string $vatChargeability, string $clock, string $accountingType = \financialYear\FinancialYear::CASH): void {

		$this->restart();
		$this->setVatChargeability($vatChargeability);

		// Sans build() : le formulaire fige la tenue d'un exercice dès sa première écriture
		\financialYear\FinancialYear::model()
			->whereStartDate('2027-01-01')
			->update([
				'accountingMode' => \financialYear\FinancialYear::ACCOUNTING,
				'accountingType' => $accountingType,
				'status' => \financialYear\FinancialYear::OPEN,
				'closeDate' => NULL,
				'openDate' => NULL,
			]);

		// Sans build() : le micro-BA ne se saisit plus sur un exercice du décor qui a des écritures
		\financialYear\FinancialYear::model()
			->whereStartDate('IN', ['2026-01-01', '2027-01-01'])
			->update(['taxSystem' => \financialYear\FinancialYear::MICRO_BA]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->setClock($clock);
		$this->receiptsBefore = $this->readReceipts();

	}

	/** @return array<int, float> les recettes que le cas ajoute à chaque année */
	private function getReceipts(): array {

		$receipts = [];

		foreach($this->readReceipts() as $year => $amount) {
			$receipts[$year] = round($amount - $this->receiptsBefore[$year], 2);
		}

		return $receipts;

	}

	private function readReceipts(): array {

		$cFinancialYearByYear = [];
		$cFinancialYear = new \Collection();

		foreach([2026, 2027] as $year) {
			$eFinancialYear = $this->financialYearByYear((string)$year);
			$cFinancialYearByYear[$year] = new \Collection([$eFinancialYear]);
			$cFinancialYear[$eFinancialYear['id']] = $eFinancialYear;
		}

		return array_map(
			fn(array $reading) => $reading['receipts'],
			ThresholdLib::getMicroBaReceipts($cFinancialYearByYear, \journal\IncomeBookLib::getCategoriesByClass($cFinancialYear))['years']
		);

	}

	/** @return array<int, float> les recettes que le seuil du réel normal lit pour chaque exercice */
	private function readRealNormalReceipts(): array {

		$receipts = [];

		foreach([2026, 2027] as $year) {
			$eFinancialYear = $this->financialYearByYear((string)$year);
			$receipts[$year] = ThresholdLib::getIncomeByFinancialYear(new \Collection([$eFinancialYear['id'] => $eFinancialYear]))[$eFinancialYear['id']][\financialYear\Income::AGRICULTURAL];
		}

		return $receipts;

	}

	/** La créance de la vente, écrite par le point de clôture : l'empreinte de son groupe. */
	private function accrue(\selling\Sale $eSale): string {

		$eStructure = $this->getStructureAccounting();
		$eFinancialYear = $this->financialYearByYear('2026');
		$cAccount = \account\AccountLib::deferred($eStructure, $eFinancialYear);

		$candidates = array_values(array_filter(
			\financialYear\ClosingAccrualLib::getCandidates($eStructure, $eFinancialYear, $cAccount),
			fn(array $candidate) => $candidate['source'] === \financialYear\ClosingAccrualLib::SOURCE_SALE and $candidate['id'] === $eSale['id']
		));

		$this->assertDecorPresent(count($candidates) === 1, 'la vente est proposée à la clôture');
		$this->assertEquals(66.20, $candidates[0]['amountIncludingVat'], 'la créance est du reste dû');

		$candidates[0]['isChecked'] = TRUE;

		\financialYear\ClosingAccrualLib::writeEntry(
			$eFinancialYear,
			\financialYear\ReconciliationLib::getEntryHolder($eFinancialYear, \financialYear\ReconciliationLib::CHECK_ACCRUAL, \financialYear\ReconciliationLib::CHECK_ACCRUAL),
			$candidates,
			\financialYear\ClosingAccrualLib::getEntryData($candidates, [], new \Collection(), $cAccount, $eFinancialYear)['entry'],
			'Constatation du décor'
		);

		return \financialYear\ReconciliationLib::getEntryHash(\financialYear\ReconciliationLib::getByCheck($eFinancialYear, \financialYear\ReconciliationLib::CHECK_ACCRUAL));

	}

	/** Le compte de la créance que la correction reprend. */
	private function getLabel(string $hash, string $class): string {

		return \journal\Operation::model()
			->select('accountLabel')
			->whereHash($hash)
			->whereAccountLabel('LIKE', $class.'%')
			->get()['accountLabel'];

	}

	/** Une vente de 120,00, dont 20,00 de TVA pour une structure assujettie, face au compte donné. */
	private function enterSale(string $date, string $counterpart, \journal\JournalCode $eJournalCode, bool $hasVat): \Collection {

		return $this->enter($date, $eJournalCode, $hasVat ? [
			[$counterpart, \journal\Operation::DEBIT, 120.00],
			[self::ACCOUNT, \journal\Operation::CREDIT, 100.00],
			['44571', \journal\Operation::CREDIT, 20.00],
		] : [
			[$counterpart, \journal\Operation::DEBIT, 120.00],
			[self::ACCOUNT, \journal\Operation::CREDIT, 120.00],
		]);

	}

	/** Le règlement en banque de la vente que porte le compte du client. */
	private function settle(string $date, float $amount = 120.00): void {

		$this->enter($date, $this->getJournal(\journal\JournalSetting::JOURNAL_CODE_SELL), [
			['512', \journal\Operation::DEBIT, $amount],
			['411', \journal\Operation::CREDIT, $amount],
		]);

	}

	/**
	 * Une écriture saisie par le formulaire du journal.
	 *
	 * @param list<array{string, string, float}> $lines le compte, le sens et le montant de chaque ligne
	 */
	private function enter(string $date, \journal\JournalCode $eJournalCode, array $lines): \Collection {

		$input = [
			'financialYear' => $this->financialYearByYear(substr($date, 0, 4))['id'],
			'journalCode' => $eJournalCode->empty() ? '' : $eJournalCode['id'],
		];

		foreach($lines as $position => [$class, $type, $amount]) {

			$eAccount = $this->findAccount($class);

			$input['date'][$position] = $date;
			$input['accountNumber'][$position] = $eAccount['class'];
			$input['accountLabel'][$position] = \account\AccountLabelLib::pad($class);
			$input['description'][$position] = 'Écriture du décor';
			$input['document'][$position] = 'DECOR';
			$input['thirdParty'][$position] = $this->getThirdParty()['id'];
			$input['type'][$position] = $type;
			$input['amount'][$position] = $amount;
			$input['vatRate'][$position] = 0;
			$input['vatValue'][$position] = 0;
			$input['vatRule'][$position] = '';

		}

		$this->setAdminOnline();

		$fw = new \FailWatch();
		$cOperation = \journal\OperationLib::prepareOperations($this->getStructureAccounting(), $input, 'create');

		$this->assertTrue($fw->ok(), 'la saisie passe : '.json_encode($fw->get()));
		$this->assertDecorPresent($cOperation->count() === count($lines), 'chaque ligne est écrite');

		return $cOperation;

	}

	/** Le compte du plan qui porte ce numéro, ou le plus proche au-dessus : un libellé de compte est plus long que sa classe. */
	private function findAccount(string $accountLabel): \account\Account {

		foreach(range(min(strlen($accountLabel), 5), 3) as $length) {

			$eAccount = \account\AccountLib::askByClass(substr($accountLabel, 0, $length), $this->getFinancialYear());

			if($eAccount->notEmpty()) {
				return $eAccount;
			}

		}

		return $this->openAccount(substr($accountLabel, 0, 3), 'Compte du décor');

	}

	private function getReversableJournal(): \journal\JournalCode {
		return \journal\JournalCodeLib::askReversable();
	}

	private function getJournal(string $code): \journal\JournalCode {

		$eJournalCode = \journal\JournalCodeLib::askByCode($code);

		$this->assertDecorPresent($eJournalCode->notEmpty() and $eJournalCode['isReversable'] === FALSE, 'le journal '.$code.', qui n\'est pas extournable');

		return $eJournalCode;

	}

	private function createReversableJournal(): \journal\JournalCode {

		$eJournalCode = new \journal\JournalCode();

		$fw = new \FailWatch();
		$eJournalCode->build(\journal\JournalCodeLib::getPropertiesCreate(), ['code' => 'DXT', 'name' => 'Extournes du décor', 'isReversable' => TRUE, 'isDisplayed' => TRUE]);
		$this->assertTrue($fw->ok(), 'le journal est accepté : '.json_encode($fw->get()));

		\journal\JournalCodeLib::create($eJournalCode);

		return $eJournalCode;

	}

	/** 2026 clos, 2027 ouvert en contrepassant les journaux donnés, que l'écran coche d'office. */
	private function closeAndOpen(array $journalCodes, string $account = self::ACCOUNT): void {

		$eFinancialYear = $this->financialYearByYear('2026');

		\journal\OperationLib::setNumbers($eFinancialYear);

		// Sans `build()` ni la clôture entière : le cas ne regarde que l'ouverture qui suit un exercice clos
		\financialYear\FinancialYear::model()->whereId($eFinancialYear['id'])->update(['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => '2027-01-05']);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->setAdminOnline();

		$operationLast = \journal\Operation::model()->getValue(new \Sql('MAX(id)', 'int'));

		\financialYear\FinancialYearLib::openFinancialYear($this->financialYearByYear('2027'), array_map(fn(\journal\JournalCode $eJournalCode) => (string)$eJournalCode['id'], $journalCodes));
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->assertDecorPresent(
			\journal\Operation::model()
				->whereId('>', $operationLast)
				->whereAccountLabel('LIKE', $account.'%')
				->whereType(\journal\Operation::DEBIT)
				->whereIsOpening(FALSE)
				->exists(),
			'l\'ouverture contrepasse le produit du journal extournable'
		);

	}

}
?>
