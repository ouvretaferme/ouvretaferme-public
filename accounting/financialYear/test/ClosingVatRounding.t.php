<?php
namespace financialYear;

/**
 * L'arrondi de la déclaration de TVA à la clôture : sous 1 € d'écart entre le compte d'arrivée et le
 * montant déclaré, l'écriture de virement porte la différence en 658 ou 758, comme la liquidation.
 *
 * La déclaration est arrondie à l'euro le plus proche (CGI, art. 1724), ligne par ligne (notice
 * 3517-AGR-SD 2025), la comptabilité garde ses centimes. Les montants sont posés à la main : 1 557,14 €
 * de crédit pour 1 557 € déclarés, le cas qui a ouvert le lot, et les bornes du seuil, 0,99 € et 1,00 €.
 *
 * Le sens se contrôle contre `\vat\VatLib` (« Équilibrages des arrondis ») : déclarer plus de TVA due,
 * ou moins de TVA déductible donc moins de crédit, que la comptabilité est une charge (658),
 * l'inverse un produit (758).
 *
 * Un écart d'au moins 1,00 € n'est pas un arrondi. La carte dit alors comment rendre une TVA déduite à tort, et cette
 * écriture est jouée par la saisie, à l'engagement et en trésorerie.
 *
 * Les cas de la fin écrivent sur F1, exercice 2026, dans la transaction que AccountingTest annule.
 *
 * Lancement : dev/test package=financialYear file=ClosingVatRounding
 */
class ClosingVatRoundingTest extends \account\AccountingTest {

	private const DEBT = '44551000';
	private const REPORT = '44567000';
	private const REFUND = '44583000';
	private const CHARGE = '65800000';
	private const PRODUCT = '75800000';

	/** 0,14 € de crédit en trop dans la comptabilité : la créance déclarée est plus basse, l'écart est une charge. */
	public function testACreditDeclaredLowerIsACharge(): void {

		$rounding = ReconciliationLib::getVatRoundingLines([self::REFUND => self::balance('refund', self::REFUND, 1557.14, 1557.00)], self::accounts());

		$this->assertEquals([[self::CHARGE, \journal\Operation::DEBIT, 0.14], [self::REFUND, \journal\Operation::CREDIT, 0.14]], self::summary($rounding), 'le 658 au débit, le 44583 réduit d\'autant');

		$entry = ReconciliationLib::withVatRounding([
			self::line('44566000', \journal\Operation::CREDIT, 2102.58),
			self::line('44571000', \journal\Operation::DEBIT, 545.44),
			self::line(self::REFUND, \journal\Operation::DEBIT, 1557.14),
		], $rounding, self::accounts());

		$this->assertEquals([
			['44566000', \journal\Operation::CREDIT, 2102.58],
			['44571000', \journal\Operation::DEBIT, 545.44],
			[self::CHARGE, \journal\Operation::DEBIT, 0.14],
			[self::REFUND, \journal\Operation::DEBIT, 1557.00],
		], self::summary($entry), 'le 44583 reçoit le montant déclaré, en dernière ligne');

		$this->assertBalanced($entry);

	}

	/** 0,37 € de dette en trop dans la comptabilité : la dette déclarée est plus basse, l'écart est un produit. */
	public function testADebtDeclaredLowerIsAProduct(): void {

		$rounding = ReconciliationLib::getVatRoundingLines([self::DEBT => self::balance('debit', self::DEBT, 812.37, 812.00)], self::accounts());

		$entry = ReconciliationLib::withVatRounding([
			self::line('44571000', \journal\Operation::DEBIT, 3214.37),
			self::line('44566000', \journal\Operation::CREDIT, 2402.00),
			self::line(self::DEBT, \journal\Operation::CREDIT, 812.37),
		], $rounding, self::accounts());

		$this->assertEquals([
			['44571000', \journal\Operation::DEBIT, 3214.37],
			['44566000', \journal\Operation::CREDIT, 2402.00],
			[self::PRODUCT, \journal\Operation::CREDIT, 0.37],
			[self::DEBT, \journal\Operation::CREDIT, 812.00],
		], self::summary($entry), 'le 758 au crédit, le 44551 au montant déclaré');

		$this->assertBalanced($entry);

	}

	/**
	 * Les deux autres sens, déclaré au-dessus de la comptabilité, compte par compte contre la liquidation.
	 *
	 * Une dette déclarée plus haute est une TVA collectée déclarée au-delà du calculé, que la
	 * liquidation passe en 658 ; un crédit déclaré plus haut est une déductible déclarée au-delà, en 758.
	 */
	public function testDeclaredHigherFollowsTheLiquidation(): void {

		$this->assertEquals(
			[[self::CHARGE, \journal\Operation::DEBIT, 0.14], [self::DEBT, \journal\Operation::CREDIT, 0.14]],
			self::summary(ReconciliationLib::getVatRoundingLines([self::DEBT => self::balance('debit', self::DEBT, 812.86, 813.00)], self::accounts())),
			'0,14 € de dette en plus sur la déclaration : 658 au débit, 44551 crédité d\'autant'
		);

		$this->assertEquals(
			[[self::PRODUCT, \journal\Operation::CREDIT, 0.14], [self::REPORT, \journal\Operation::DEBIT, 0.14]],
			self::summary(ReconciliationLib::getVatRoundingLines([self::REPORT => self::balance('credit', self::REPORT, 1557.86, 1558.00)], self::accounts())),
			'0,14 € de crédit en plus sur la déclaration : 758 au crédit, 44567 débité d\'autant'
		);

	}

	/** Le seuil est strict : 0,99 € est un arrondi, 1,00 € n'en est plus un. */
	public function testTheLimitIsStrictlyUnderOneEuro(): void {

		$this->assertEquals(
			[[self::CHARGE, \journal\Operation::DEBIT, 0.99], [self::REFUND, \journal\Operation::CREDIT, 0.99]],
			self::summary(ReconciliationLib::getVatRoundingLines([self::REFUND => self::balance('refund', self::REFUND, 1557.99, 1557.00)], self::accounts())),
			'0,99 € : arrondi'
		);

		$this->assertEquals([], ReconciliationLib::getVatRoundingLines([self::REFUND => self::balance('refund', self::REFUND, 1558.00, 1557.00)], self::accounts()), '1,00 € : écart de fond');
		$this->assertEquals([], ReconciliationLib::getVatRoundingLines([self::REFUND => self::balance('refund', self::REFUND, 1557.00, 1558.00)], self::accounts()), '1,00 € dans l\'autre sens aussi');

	}

	/** Sans 658 ou sans 758 au plan, l'arrondi qui irait sur le compte absent n'est pas proposé, l'autre reste. */
	public function testAnAbsentAccountProposesNothing(): void {

		$withoutCharge = self::accounts();
		$withoutCharge['charge']['eAccount'] = new \account\Account();

		$withoutProduct = self::accounts();
		$withoutProduct['product']['eAccount'] = new \account\Account();

		$charge = [self::REFUND => self::balance('refund', self::REFUND, 1557.14, 1557.00)];
		$product = [self::DEBT => self::balance('debit', self::DEBT, 812.37, 812.00)];

		$this->assertEquals([], ReconciliationLib::getVatRoundingLines($charge, $withoutCharge), 'sans 658, pas de charge d\'arrondi');
		$this->assertEquals(2, count(ReconciliationLib::getVatRoundingLines($product, $withoutCharge)), 'mais le produit reste proposé');

		$this->assertEquals([], ReconciliationLib::getVatRoundingLines($product, $withoutProduct), 'sans 758, pas de produit d\'arrondi');
		$this->assertEquals(2, count(ReconciliationLib::getVatRoundingLines($charge, $withoutProduct)), 'mais la charge reste proposée');

		// Le plan se lit sur la racine exacte : un 658 retiré ne remonte pas à la classe 65
		$cAccount = new \Collection(['65' => self::account('65'), '758' => self::account('758')]);
		$accounts = ClosingLib::getVatRoundingAccounts($cAccount);

		$this->assertEquals([TRUE, '758'], [$accounts['charge']['eAccount']->empty(), $accounts['product']['eAccount']['class']], 'la classe 65 ne tient pas lieu de 658');

	}

	/** Deux lignes en écart, ou une déclaration du côté que la comptabilité ne porte pas, ne sont pas un arrondi. */
	public function testADisagreementIsNotARounding(): void {

		$this->assertEquals([], ReconciliationLib::getVatRoundingLines([
			self::DEBT => self::balance('debit', self::DEBT, 0.40, 0.00),
			self::REPORT => self::balance('credit', self::REPORT, 1557.14, 1557.00),
		], self::accounts()), 'deux lignes en écart');

		$this->assertEquals([], ReconciliationLib::getVatRoundingLines([
			self::DEBT => self::balance('debit', self::DEBT, NULL, 0.50),
		], self::accounts()), 'une dette déclarée que la comptabilité ne porte pas');

		$this->assertEquals([], ReconciliationLib::getVatRoundingLines([
			self::REFUND => self::balance('refund', self::REFUND, 1557.14, NULL),
		], self::accounts()), 'une ligne jamais confrontée');


		// 1 557,40 € déclaré pour 1 557,14 € : sous 1 €, mais à centimes
		$this->assertEquals([], ReconciliationLib::getVatRoundingLines([
			self::REPORT => self::balance('credit', self::REPORT, 1557.14, 1557.40),
		], self::accounts()), 'un montant déclaré à centimes');

	}

	/**
	 * Le point de la clôture, dans les quatre régimes : l'arrondi se propose partout où le point existe,
	 * s'enregistre avec le virement, et le point conclut ensuite à l'accord.
	 */
	public function testTheClosingPointAcrossRegimes(): void {

		$eFinancialYear = $this->financialYearByYear('2026');

		// 2 102,58 € de déductible pour 545,44 € de collectée : 1 557,14 € de crédit, déclaré 1 557 € à reporter
		$this->createEntry($eFinancialYear, '44566000', 2102.58);
		$this->createEntry($eFinancialYear, '44571000', -545.44);
		$this->state($eFinancialYear, self::REPORT, 1557.00);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eFinancialYear) {

			$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').' : ';

			$checks = $this->getChecks($eFinancialYear, $accountingMode, $hasVat);

			if($hasVat === FALSE) {
				$this->assertEquals(FALSE, isset($checks['vat']), $label.'pas de point de TVA');
				return;
			}

			$check = $checks['vat'];

			$this->assertEquals(0.14, $check['balances'][self::REPORT]['gap'], $label.'la confrontation garde l\'écart du virement');
			$this->assertEquals([[self::CHARGE, \journal\Operation::DEBIT, 0.14], [self::REPORT, \journal\Operation::CREDIT, 0.14]], self::summary($check['rounding']), $label.'un arrondi en charge');
			$this->assertEquals([self::CHARGE, \journal\Operation::DEBIT, 0.14], self::summary([$check['entry'][count($check['entry']) - 2]])[0], $label.'porté par l\'écriture proposée');
			$this->assertEquals([self::REPORT, \journal\Operation::DEBIT, 1557.00], self::summary([end($check['entry'])])[0], $label.'qui finit sur le montant déclaré');
			$this->assertEquals(1557.00, $check['accounts'][self::REPORT]['after'], $label.'et le tableau des comptes montre le 44567 au montant déclaré');
			$this->assertEquals(FALSE, isset($check['accounts'][self::CHARGE]), $label.'sans le 658, qui n\'est pas un compte de TVA');
			$this->assertEquals(self::summary($check['entry']), self::summary(ClosingLib::getVatEntryLines($check, ReconciliationLib::VAT_REPORT)), $label.'la page réécrit la même écriture');
			$this->assertEquals(3, count(ClosingLib::getVatEntryLines($check, ReconciliationLib::VAT_REFUND)), $label.'une autre destination écarte l\'arrondi');

		});


		$check = $this->getChecks($eFinancialYear, FinancialYear::ACCOUNTING, TRUE)['vat'];

		ReconciliationLib::writeEntry($eFinancialYear, ReconciliationLib::getEntryHolder($eFinancialYear, ReconciliationLib::CHECK_VAT, self::REPORT), ClosingLib::getVatEntryLines($check, ReconciliationLib::VAT_REPORT), 'Solde des comptes de TVA 2026');

		$check = $this->getChecks($eFinancialYear, FinancialYear::ACCOUNTING, TRUE)['vat'];

		$this->assertEquals([0.0, []], [$check['balances'][self::REPORT]['gap'], $check['rounding']], 'enregistrée, l\'écriture laisse le 44567 au montant déclaré');
		$this->assertEquals(0.14, $this->sumWritten($check, self::CHARGE), 'et le 658 est au journal');
		$this->assertEquals(FALSE, isset($check['accounts'][self::CHARGE]), 'sans entrer au tableau des comptes de TVA');

		// Le montant déclaré corrigé après coup en 1 557,40 € : une déclaration ne porte pas de centimes,
		// ce n'est pas un arrondi et rien ne se propose
		$this->state($eFinancialYear, self::REPORT, 1557.40);

		$check = $this->getChecks($eFinancialYear, FinancialYear::ACCOUNTING, TRUE)['vat'];

		$this->assertEquals([], $check['rounding'], 'un montant déclaré à centimes n\'est pas un arrondi');
		$this->assertEquals([], $check['entry'], 'et l\'écriture passée n\'est pas réécrite');

		// Puis en 1 558 € : 1 557,14 € en comptabilité, 0,86 € de produit, et l'écriture réenregistrée
		// ne porte plus que lui, le 658 de 0,14 € retournant au 44567
		$this->state($eFinancialYear, self::REPORT, 1558.00);

		$check = $this->getChecks($eFinancialYear, FinancialYear::ACCOUNTING, TRUE)['vat'];

		$this->assertEquals([[self::PRODUCT, \journal\Operation::CREDIT, 0.86], [self::REPORT, \journal\Operation::DEBIT, 0.86]], self::summary($check['rounding']), 'un arrondi en produit, mesuré sur le virement seul');
		$this->assertEquals([
			['44566000', \journal\Operation::CREDIT, 2102.58],
			['44571000', \journal\Operation::DEBIT, 545.44],
			[self::PRODUCT, \journal\Operation::CREDIT, 0.86],
			[self::REPORT, \journal\Operation::DEBIT, 1558.00],
		], self::summary(self::sort($check['entry'])), 'une seule ligne d\'arrondi à la place du 658');
		$this->assertEquals(1558.00, $check['accounts'][self::REPORT]['after'], 'le tableau des comptes montre le 44567 au nouveau montant déclaré');

		$this->assertBalanced($check['entry']);

		ReconciliationLib::writeEntry($eFinancialYear, ReconciliationLib::getEntryHolder($eFinancialYear, ReconciliationLib::CHECK_VAT, self::REPORT), ClosingLib::getVatEntryLines($check, ReconciliationLib::VAT_REPORT), 'Solde des comptes de TVA 2026');

		$check = $this->getChecks($eFinancialYear, FinancialYear::ACCOUNTING, TRUE)['vat'];

		$this->assertEquals([0.0, []], [$check['balances'][self::REPORT]['gap'], $check['rounding']], 'réenregistrée, l\'écriture laisse le 44567 à 1 558 €');
		$this->assertEquals([0.0, 0.86], [$this->sumWritten($check, self::CHARGE), $this->sumWritten($check, self::PRODUCT)], 'le journal ne garde que le 758');

	}

	/** Un montant déclaré saisi après le virement : l'arrondi se propose sur l'écriture déjà passée. */
	public function testTheRoundingAfterTheTransfer(): void {

		$eFinancialYear = $this->financialYearByYear('2026');


		$this->createEntry($eFinancialYear, '44566000', 2102.58);
		$this->createEntry($eFinancialYear, '44571000', -545.44);

		$check = $this->getChecks($eFinancialYear, FinancialYear::ACCOUNTING, TRUE)['vat'];

		$this->assertEquals([], $check['rounding'], 'rien de déclaré, rien à arrondir');

		ReconciliationLib::writeEntry($eFinancialYear, ReconciliationLib::getEntryHolder($eFinancialYear, ReconciliationLib::CHECK_VAT, self::REPORT), ClosingLib::getVatEntryLines($check, ReconciliationLib::VAT_REPORT), 'Solde des comptes de TVA 2026');

		$this->state($eFinancialYear, self::REPORT, 1557.00);

		$check = $this->getChecks($eFinancialYear, FinancialYear::ACCOUNTING, TRUE)['vat'];

		$this->assertEquals([0.0, TRUE], [$check['net'], $check['isWritten']], 'le virement est passé, plus rien à virer');
		$this->assertEquals(0.14, $check['balances'][self::REPORT]['gap'], 'mais le 44567 porte les centimes');
		$this->assertEquals([
			['44566000', \journal\Operation::CREDIT, 2102.58],
			['44571000', \journal\Operation::DEBIT, 545.44],
			[self::CHARGE, \journal\Operation::DEBIT, 0.14],
			[self::REPORT, \journal\Operation::DEBIT, 1557.00],
		], self::summary(self::sort($check['entry'])), 'l\'écriture passée, réécrite avec l\'arrondi');

		ReconciliationLib::writeEntry($eFinancialYear, ReconciliationLib::getEntryHolder($eFinancialYear, ReconciliationLib::CHECK_VAT, self::REPORT), ClosingLib::getVatEntryLines($check, ReconciliationLib::VAT_REPORT), 'Solde des comptes de TVA 2026');

		$check = $this->getChecks($eFinancialYear, FinancialYear::ACCOUNTING, TRUE)['vat'];

		$this->assertEquals([0.0, []], [$check['balances'][self::REPORT]['gap'], $check['rounding']], 'réenregistrée, elle s\'accorde à la déclaration');
		$this->assertEquals(0.14, $this->sumWritten($check, self::CHARGE), 'avec un seul 658');

	}

	/** À l'engagement, une TVA déduite à tort est rendue sans être comptée deux fois en charge. */
	public function testVatDeductedByMistakeAtAccrual(): void {
		$this->playVatDeductedByMistake(FinancialYear::ACCRUAL, '411', '401');
	}

	/** En trésorerie, où l'achat et la vente sont payés par la banque, la même écriture rend la même taxe. */
	public function testVatDeductedByMistakeInCash(): void {
		$this->playVatDeductedByMistake(FinancialYear::CASH, '512', '512');
	}

	/**
	 * Un achat de 120,00 €, dont 20,00 € de TVA déduits à tort sur une déclaration de 80,00 € à payer. L'écriture passe par la
	 * saisie, aux comptes que la carte nomme : l'achat finit à 120,00 €, sa TVA à 20,00 € au débit et la TVA à rendre à 20,00 € au
	 * crédit, que l'achat ait été corrigé ou non. L'écart, lui, ne part que si un compte de TVA de l'exercice est débité.
	 */
	private function playVatDeductedByMistake(string $accountingType, string $customer, string $supplier): void {

		$this->setClock('2027-01-31 10:00:00');

		// Une écriture saisie a pour auteur l'utilisateur connecté, que la ligne de commande n'a pas
		\user\ConnectionLib::setOnline(\asset\AssetFixtureTest::getUserByStructure($this->eStructure));

		foreach([
			'achat encore enregistré avec sa TVA' => ['6063', FALSE, '2026-12-20', 30.0, 30.0],
			'achat déjà corrigé' => ['6063', TRUE, '2026-12-20', 20.0, 0.0],
			'achat déjà corrigé, écriture datée de l\'exercice suivant' => ['6063', TRUE, '2027-01-12', 20.0, 20.0],
			'immobilisation déjà corrigée' => ['215', TRUE, '2026-12-20', 20.0, 0.0],
		] as $case => [$class, $isCorrected, $date, $gapBefore, $gapAfter]) {

			$this->tearDown();
			$this->setUp();

			$label = $accountingType.', '.$case;
			$vatClass = ($class === '215') ? '44562' : '44566';
			$readBalances = fn() => array_map(fn(string $balanceClass) => $this->getBalance($balanceClass), [$class, $vatClass, '44552']);

			$eFinancialYear = $this->financialYearByYear('2026');

			foreach([$eFinancialYear, $this->financialYearByYear('2027')] as $eFinancialYearPlayed) {
				$this->applyRegime($eFinancialYearPlayed, FinancialYear::ACCOUNTING, TRUE, $accountingType);
			}

			$this->enter('2026-11-05', [[$customer, 600.0], ['7011', -500.0, 100.0]]);
			$this->state($eFinancialYear, self::DEBT, 80.0);

			if($isCorrected) {
				$this->enter('2026-11-08', [[$class, 120.0], [$supplier, -120.0]]);
			} else {
				$this->enter('2026-11-08', [[$class, 100.0, 20.0], [$supplier, -120.0]]);
				// L'achat s'accorde encore à la déclaration : l'écart vient d'une vente saisie après son envoi
				$this->enter('2026-12-10', [[$customer, 180.0], ['7011', -150.0, 30.0]]);
			}

			[$gap, $card] = $this->readCard($eFinancialYear);

			$this->assertEquals([$isCorrected ? [120.0, 0.0, 0.0] : [100.0, 20.0, 0.0], $gapBefore], [$readBalances(), $gap], $label.', avant l\'écriture : l\'achat, sa TVA et la TVA à rendre, puis l\'écart');

			// Une carte qui ne nomme pas de compte de TVA fait débiter l'achat, corrigé ou non
			preg_match('/au crédit du compte n°(\d+)/u', $card, $credit);
			preg_match('/Si vous l\'avez déjà corrigé, mettez au débit son compte de TVA, n°(\d+), ou n°(\d+) pour une immobilisation/u', $card, $debit);

			$this->enter($date, [[($isCorrected and $debit !== []) ? $debit[($class === '215') ? 2 : 1] : $class, 20.0], [$credit[1], -20.0]]);

			[$gap, $card] = $this->readCard($eFinancialYear);

			$this->assertEquals([[120.0, 20.0, -20.0], $gapAfter], [$readBalances(), $gap], $label.', après l\'écriture : l\'achat, sa TVA et la TVA à rendre, puis l\'écart');
			$this->assertTrue(str_contains($card, ($gapAfter === 0.0) ? 'Votre comptabilité et votre déclaration concordent.' : 'Cet écart peut rester affiché après cette écriture.'), $label.', après l\'écriture : lu '.$card);

		}

	}

	/** L'écart avec la déclaration et le texte de la carte. */
	private function readCard(FinancialYear $eFinancialYear): array {

		$check = $this->getChecks($eFinancialYear, FinancialYear::ACCOUNTING, TRUE)['vat'];

		// getChecks() travaille sur une copie de l'exercice : l'assujettissement que la carte lit n'est posé que sur elle
		$eFinancialYear['hasVat'] = TRUE;
		$card = new \ReflectionMethod(FinancialYearUi::class, 'closeCheckVat')->invoke(new FinancialYearUi(), $this->eStructure, $eFinancialYear, $check);

		return [$check['balances'][self::DEBT]['gap'], strip_tags($card)];

	}

	/** Le solde d'un compte sur 2026 et 2027, débit moins crédit. */
	private function getBalance(string $class): float {

		return round((float)\journal\Operation::model()
			->whereAccountLabel('LIKE', $class.'%')
			->whereDate('>=', '2026-01-01')
			->getValue(new \Sql('SUM(IF(type = "debit", amount, -amount))', 'float')), 2);

	}

	/** Une écriture par la saisie du livre journal : le compte, le montant au débit ou négatif au crédit, et sa TVA à 20 % s'il en a une. */
	private function enter(string $date, array $lines): void {

		$input = ['financialYear' => $this->financialYearByYear(substr($date, 0, 4))['id']];

		foreach($lines as $index => $line) {

			[$class, $amount] = $line;
			$vatValue = $line[2] ?? 0.0;

			$input['date'][$index] = $date;
			$input['accountNumber'][$index] = $class;
			$input['accountLabel'][$index] = \account\AccountLabelLib::pad($class);
			$input['description'][$index] = 'TVA déduite à tort';
			$input['document'][$index] = '';
			$input['thirdParty'][$index] = '';
			$input['type'][$index] = ($amount > 0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT;
			$input['amount'][$index] = abs($amount);
			$input['vatRate'][$index] = ($vatValue === 0.0) ? 0.0 : 20.0;
			$input['vatValue'][$index] = $vatValue;

			if($vatValue !== 0.0) {
				$input['vatRule'][$index] = \journal\Operation::VAT_STD;
			}

		}

		$cOperation = \journal\OperationLib::prepareOperations($this->eStructure, $input, manualFrom: \journal\CashReceiptsBookLib::FROM_JOURNAL);

		$this->assertEquals(count($lines) + count(array_filter($lines, fn(array $line) => isset($line[2]))), $cOperation->count(), 'la saisie du '.$date.' écrit ses lignes, et une de TVA par ligne taxée');

	}

	private function assertBalanced(array $entry): void {

		$signed = 0.0;

		foreach($entry as $line) {
			$signed += ($line['type'] === \journal\Operation::DEBIT) ? $line['amount'] : -$line['amount'];
		}

		$this->assertEquals(0.0, round($signed, 2), 'l\'écriture tombe juste');

	}

	private function sumWritten(array $check, string $accountLabel): float {

		$amount = 0.0;

		foreach($check['written'] as $line) {
			if($line['accountLabel'] === $accountLabel) {
				$amount += $line['amount'];
			}
		}

		return round($amount, 2);

	}

	/** Les lignes dans l'ordre des comptes, la ligne d'arrivée gardée en dernier comme la page l'attend. */
	private static function sort(array $entry): array {

		$last = array_pop($entry);
		usort($entry, fn($a, $b) => strcmp($a['accountLabel'], $b['accountLabel']));
		$entry[] = $last;

		return $entry;

	}

	private static function summary(array $lines): array {
		return array_map(fn($line) => [(string)$line['accountLabel'], $line['type'], round($line['amount'], 2)], $lines);
	}

	/** Une ligne de la confrontation, comme `ClosingLib::withVatReconciliation()` la rend. */
	private static function balance(string $side, string $accountLabel, ?float $accounting, ?float $stated): array {

		return [
			'accountNumber' => $accountLabel,
			'side' => $side,
			'accounting' => $accounting,
			'stated' => $stated,
			'gap' => ReconciliationLib::getGap($accounting ?? 0.0, $stated),
			'eAccount' => self::account(substr($accountLabel, 0, 5)),
		];

	}

	private static function accounts(): array {

		return [
			'charge' => ['eAccount' => self::account('658'), 'accountLabel' => self::CHARGE],
			'product' => ['eAccount' => self::account('758'), 'accountLabel' => self::PRODUCT],
		];

	}

	private static function line(string $accountLabel, string $type, float $amount): array {
		return ReconciliationLib::line(['eAccount' => self::account(substr($accountLabel, 0, 5)), 'accountLabel' => $accountLabel], $type, $amount);
	}

	private static function account(string $class): \account\Account {
		return new \account\Account(['id' => 1, 'class' => $class, 'description' => '']);
	}

	private function getChecks(FinancialYear $eFinancialYear, string $accountingMode, bool $hasVat): array {

		$eFinancialYear = clone $eFinancialYear;
		$eFinancialYear['accountingMode'] = $accountingMode;

		$hasVatSaved = \structure\Structure::getConnected()->conf()['hasVat'];
		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;

		$checks = [];

		foreach(ClosingLib::getChecks($this->eStructure, $eFinancialYear, ClosingLib::getChecksData($this->eStructure, $eFinancialYear)) as $check) {
			$checks[$check['key']] = $check;
		}

		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVatSaved;

		return $checks;

	}

	/** Le montant déclaré, sur la ligne de rapprochement que l'écran remplit. */
	private function state(FinancialYear $eFinancialYear, string $accountLabel, float $amount): void {

		$eReconciliation = ReconciliationLib::getEntryHolder($eFinancialYear, ReconciliationLib::CHECK_VAT, $accountLabel);

		// Sans build() : il ne vérifierait que le format décimal du montant, posé ici à la main
		$eReconciliation['amount'] = $amount;
		ReconciliationLib::update($eReconciliation, ['amount']);

	}

	/** Une écriture d'une ligne sur le compte, débit moins crédit, au dixième jour de l'exercice. */
	private function createEntry(FinancialYear $eFinancialYear, string $accountLabel, float $amount): void {

		\journal\OperationLib::createCollection(new \Collection([new \journal\Operation([
			'financialYear' => $eFinancialYear,
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
			'accountNumber' => substr($accountLabel, 0, 5),
			'accountLabel' => $accountLabel,
			'thirdParty' => new \thirdParty\ThirdParty(),
			'date' => date('Y-m-d', strtotime($eFinancialYear['startDate'].' + 9 days')),
			'paymentDate' => NULL,
			'description' => 'TVA du décor',
			'document' => 'TVA-'.uniqid(),
			'amount' => abs($amount),
			'type' => ($amount > 0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT,
			'vatRate' => 0.0,
		])]));

	}

}
?>
