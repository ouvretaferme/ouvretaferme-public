<?php
namespace vat;

/**
 * La taxe qu'un exercice en trésorerie a déduite avant le règlement, quand un exercice à l'engagement prend ce règlement
 * (DeclarationPurchaseLib::getContext()) : la déclaration qui le prend n'en déduit rien, déposée ou non. Un bien de 100 € HT,
 * 20 € de TVA, livré le 15/12/2026 et déduit par la CA3 de décembre (CGI, art. 271, I, 2 ; repris au 1er janvier 2027 par
 * CIBS, art. L222-2 ; CGI, art. 271, I, 3, encore applicable en 2027 ; CIBS, art. L224-2), est payé le 15/01/2027 par une
 * écriture passée en charge, qui porte la taxe au 44566.
 *
 * Sur F8, que peu de tests écrivent. Chaque cas ouvre sa transaction et y verrouille les réglages de sa structure : sur F1,
 * il attendrait chaque fois la fin des transactions des autres tests. Un cas compare les cases avant et après ses écritures.
 *
 * Lancement : dev/test package=vat file=DeclarationPurchaseAccrual
 */
class DeclarationPurchaseAccrualTest extends \preaccounting\FecFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F8;

	const string PAID_AT = '2027-01-15';
	const string ACCOUNT_ASSET = '2154';

	/**
	 * Le règlement compté dans sa période, case 0702, puis en rattrapage par la suivante, case 0059, puis hors délai, où
	 * aucune case ne le compte : la taxe déjà déduite n'est comptée nulle part, sur la CA3 comme sur les deux annuelles.
	 */
	public function testPaidInAccrualYear(): void {

		$cases = [
			'dans la période' => ['2027-01-01', '2027-01-31', Declaration::CA3, '0702'],
			'en rattrapage' => ['2027-02-01', '2027-02-28', Declaration::CA3, '0059'],
			'hors délai' => ['2030-01-01', '2030-01-31', Declaration::CA3, NULL],
			'3517-S' => ['2027-01-01', '2027-12-31', Declaration::CA12, '0702'],
			'3517-AGR' => ['2027-01-01', '2027-12-31', Declaration::CA12A, '0702'],
		];

		foreach($cases as $case => [$from, $to, $cerfa, $field]) {

			foreach([TRUE, FALSE] as $isTraced) {

				$this->play(function() use ($case, $from, $to, $cerfa, $field, $isTraced): void {

					$eInvoicing = $this->start($isTraced);

					// Le délai de la déduction court du jour de la lecture
					if($from > '2028-01-01') {
						$this->setClock('2030-02-02 10:00:00');
					}

					$before = $this->readCells($from, $to, $cerfa);

					$this->payAsCharge([[$eInvoicing, 120.0]], [[100.0, 20.0]]);
					$changed = $this->getChanged($before, $this->readCells($from, $to, $cerfa));

					if($isTraced or $field === NULL) {
						$this->assertEquals([], $changed, $case.' : aucune case ne compte la taxe déjà déduite');
					} else {
						$this->assertEquals(20.0, $changed[$field] ?? 0.0, $case.' : sans trace, le règlement fait déduire 20 en '.$field);
					}

					$caughtUp = VatLib::getCaughtUp($this->getStructureAccounting(), VatLib::getSearchForPeriod($from, $to), $this->getCerfaClass($cerfa, $from));
					$origins = array_filter(array_merge($caughtUp['deductible'], $caughtUp['lost']), fn(array $row) => $row['from'] <= self::PAID_AT and $row['to'] >= self::PAID_AT);

					$this->assertEquals(($isTraced or $from <= self::PAID_AT) ? 0.0 : 20.0, round(array_sum(array_column($origins, 'tax')), 2), $case.($isTraced ? '' : ', sans trace').' : la taxe que montre le bloc des écritures rattrapées');

				});

			}

		}

	}

	/**
	 * Ce que l'enregistrement de janvier garde, ses cases et la photo de la comptabilité, puis ce que relit la déclaration
	 * déposée. L'écriture du dépôt reporte la taxe du 44566 au 44585.
	 */
	public function testSavedThenDeposited(): void {

		$this->play(function(): void {

			$eInvoicing = $this->start(TRUE);
			$before = $this->readCells('2027-01-01', '2027-01-31', Declaration::CA3);
			$this->payAsCharge([[$eInvoicing, 120.0]], [[100.0, 20.0]]);

			$eDeclaration = $this->saveJanuary();

			foreach(['data', 'collectedData'] as $property) {
				$this->assertEquals(0.0, $this->getDeductible($eDeclaration[$property]) - round($this->getDeductible($before)), $property.' : l\'enregistrement ne garde pas la taxe déjà déduite');
			}

			$this->assertEquals([], $this->getAccountingChanges(), 'enregistrée, la comptabilité n\'a pas changé');

			$this->depositJanuary();

			$this->assertEquals([], $this->getChanged($before, $this->readCells('2027-01-01', '2027-01-31', Declaration::CA3)), 'déposée, aucune case ne la compte');
			$this->assertEquals([], $this->getAccountingChanges(), 'déposée, la comptabilité n\'a pas changé');

		});

	}

	/**
	 * Une déclaration de janvier enregistrée quand la taxe déjà déduite y comptait encore. L'écran annonce l'écart de 20 en
	 * brouillon et une fois déposée, à la case 0702.
	 */
	public function testSavedWithTheDeductedTax(): void {

		$this->play(function(): void {

			$eInvoicing = $this->start(TRUE);

			// Le règlement encore détaché de la facture donne la photo d'avant : 20 déduits
			[$ePayment] = $this->payAsCharge([[$eInvoicing, 120.0]], [[100.0, 20.0]]);
			$hash = $ePayment['accountingHash'];
			\payment\Payment::model()->whereId($ePayment)->update(['accountingHash' => NULL]);

			$this->saveJanuary();
			\payment\Payment::model()->whereId($ePayment)->update(['accountingHash' => $hash]);

			$this->assertEquals(['0702' => -20.0], $this->getAccountingChanges(), 'en brouillon, l\'écran annonce 20 de moins');

			$this->depositJanuary();
			$this->assertEquals(['0702' => -20.0], $this->getAccountingChanges(), 'déposée, l\'écran annonce 20 de moins');

		});

	}

	/**
	 * Un virement de 180 € pour deux factures : celle de décembre, que la clôture a constatée au 401 et au 44586, dont la
	 * taxe de 20 bascule au 44566, et une seconde passée en charge avec ses 10 de taxe, qu'aucune déclaration n'a déduite.
	 * La taxe déjà déduite se retire une fois, sur la bascule : les 10 de la seconde restent déduits. Seule, la bascule
	 * laisse les cases à zéro. Quand la pièce porte la même facture des deux façons, chaque moitié se retire à sa place.
	 */
	public function testFlippedOnce(): void {

		// [bascule, lignes en charge, seconde facture, taxe que janvier déduit]
		$cases = [
			'la bascule seule' => [20.0, [], FALSE, 0.0],
			'la bascule et une autre facture' => [20.0, [[50.0, 10.0]], TRUE, 10.0],
			'la même facture, de moitié' => [10.0, [[50.0, 10.0]], FALSE, 0.0],
		];

		foreach($cases as $case => [$flipped, $charges, $hasSecond, $expected]) {

			foreach([FALSE, TRUE] as $isDeposited) {

				$this->play(function() use ($case, $flipped, $charges, $hasSecond, $expected, $isDeposited): void {

					$eInvoicing = $this->start(TRUE);
					$before = $this->readCells('2027-01-01', '2027-01-31', Declaration::CA3);

					$payments = [[$eInvoicing, 120.0]];

					if($hasSecond) {
						$payments[] = [$this->createPurchase(50.0, '2027-01-10'), 60.0];
					}

					$this->payAsCharge($payments, $charges, $flipped);

					if($isDeposited) {
						$this->saveJanuary();
						$this->depositJanuary();
					}

					$changed = $this->getChanged($before, $this->readCells('2027-01-01', '2027-01-31', Declaration::CA3));
					$this->assertEquals($expected, $changed['0702'] ?? 0.0, $case.($isDeposited ? ', déposée' : '').' : la taxe déjà déduite se retire une fois');

				});

			}

		}

	}

	/**
	 * Un virement pour deux factures A et B, A réglée au compte du fournisseur, avec ou sans la bascule de sa taxe, ou passée
	 * en charge comme B. Janvier ne déduit que la taxe des factures que décembre n'a pas déduites, avant et après le dépôt,
	 * quel que soit l'ordre des règlements. Le dépôt reporte au 44585 exactement la taxe que les cases retirent.
	 */
	public function testTwoInvoicingsInOnePayment(): void {

		$goods = [[20.0, 100.0, self::ACCOUNT_PURCHASE]];
		$big = [[20.0, 400.0, self::ACCOUNT_PURCHASE]];
		$rates = [[20.0, 100.0, self::ACCOUNT_PURCHASE], [5.5, 200.0, self::ACCOUNT_PURCHASE]];
		$asset = [[20.0, 100.0, self::ACCOUNT_ASSET]];
		$mixed = [[20.0, 200.0, self::ACCOUNT_PURCHASE], [20.0, 300.0, self::ACCOUNT_ASSET]];

		$chargeGoods = ['charge', 100.0, 20.0, 20.0, self::ACCOUNT_PURCHASE];
		$chargeBig = ['charge', 400.0, 80.0, 20.0, self::ACCOUNT_PURCHASE];
		$chargeAsset = ['charge', 100.0, 20.0, 20.0, self::ACCOUNT_ASSET];
		$flip = ['flip', 20.0, 20.0, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT];
		$flipAsset = ['flip', 20.0, 20.0, \account\AccountSetting::VAT_ASSET_CLASS];

		// [facture A, facture B, A constatée à la clôture, lignes de l'écriture, puis par factures déduites en décembre, les
		// cases 0702 et 0703 de janvier]
		$cases = [
			'A au 401 sans bascule, B en charge' => [$goods, $goods, TRUE, [['supplier', 120.0], $chargeGoods], ['AB' => [0.0, 0.0], 'A' => [20.0, 0.0], 'B' => [0.0, 0.0], '' => [20.0, 0.0]]],
			'A au 401 sous son numéro, non constatée' => [$goods, $goods, FALSE, [['supplier', 120.0, 'A'], $chargeGoods], ['AB' => [0.0, 0.0], 'A' => [20.0, 0.0], 'B' => [0.0, 0.0], '' => [20.0, 0.0]]],
			'A et B en charge' => [$goods, $goods, TRUE, [$chargeGoods, $chargeGoods], ['AB' => [0.0, 0.0], 'A' => [20.0, 0.0], 'B' => [20.0, 0.0], '' => [40.0, 0.0]]],
			'A basculée, B en charge' => [$goods, $goods, TRUE, [['supplier', 120.0], $flip, $chargeGoods], ['AB' => [0.0, 0.0], 'A' => [20.0, 0.0], 'B' => [20.0, 0.0], '' => [40.0, 0.0]]],
			'A plus grande, au 401' => [$big, $goods, TRUE, [['supplier', 480.0], $chargeGoods], ['AB' => [0.0, 0.0], 'A' => [20.0, 0.0], 'B' => [0.0, 0.0]]],
			'B plus grande, en charge' => [$goods, $big, TRUE, [['supplier', 120.0], $chargeBig], ['AB' => [0.0, 0.0], 'A' => [80.0, 0.0], 'B' => [0.0, 0.0]]],
			'B plus grande, au 401 de A et en charge, non constatée' => [$goods, $big, FALSE, [['supplier', 120.0], $chargeBig], ['AB' => [0.0, 0.0], 'A' => [80.0, 0.0], 'B' => [0.0, 0.0]]],
			'deux taux en charge' => [$goods, $rates, TRUE, [['supplier', 120.0], $chargeGoods, ['charge', 200.0, 11.0, 5.5, self::ACCOUNT_PURCHASE]], ['AB' => [0.0, 0.0], 'A' => [31.0, 0.0], 'B' => [0.0, 0.0]]],
			'A en biens basculée, B en immobilisation' => [$goods, $asset, TRUE, [['supplier', 120.0], $flip, $chargeAsset], ['AB' => [0.0, 0.0], 'A' => [0.0, 20.0], 'B' => [20.0, 0.0], '' => [20.0, 20.0]]],
			'A en immobilisation basculée, B en biens' => [$asset, $goods, TRUE, [['supplier', 120.0], $flipAsset, $chargeGoods], ['AB' => [0.0, 0.0], 'A' => [20.0, 0.0], 'B' => [0.0, 20.0]]],
			'A mêlée, ses biens seuls basculés' => [$mixed, [[20.0, 50.0, self::ACCOUNT_PURCHASE]], TRUE, [['supplier', 240.0], ['flip', 40.0, 20.0, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT], ['charge', 300.0, 60.0, 20.0, self::ACCOUNT_ASSET], ['charge', 50.0, 10.0, 20.0, self::ACCOUNT_PURCHASE]], ['AB' => [0.0, 0.0], 'A' => [10.0, 0.0]]],
		];

		foreach($cases as $case => [$linesA, $linesB, $isAccrued, $entries, $expectedByDeducted]) {

			foreach($expectedByDeducted as $deducted => $expected) {

				foreach([FALSE, TRUE] as $isReversed) {
					$this->playTogether($case.', '.($deducted === '' ? 'aucune' : $deducted).' déduite'.($isReversed ? ', B avant A' : ''), ['A' => $linesA, 'B' => $linesB], str_split($deducted), $isAccrued ? ['A'] : [], $entries, $expected, isReversed: $isReversed);
				}

			}

		}

	}

	/**
	 * Le même virement dans une période qui porte 500 € de taxe d'autres achats, exactement 500 déduits quand A et B
	 * l'étaient déjà ; avec un avoir de 50 € HT sur B, déduit en décembre ou non, sur sa ligne ou net sur celle de B ; puis en trésorerie et au livre
	 * des recettes.
	 */
	public function testTwoInvoicingsWithOthers(): void {

		$goods = [[20.0, 100.0, self::ACCOUNT_PURCHASE]];
		$credit = [[20.0, 50.0, self::ACCOUNT_PURCHASE]];
		$charge = ['charge', 100.0, 20.0, 20.0, self::ACCOUNT_PURCHASE];
		$supplier = ['supplier', 120.0];

		$this->playTogether('500 d\'autres achats', ['A' => $goods, 'B' => $goods], ['A', 'B'], ['A'], [$supplier, $charge], [500.0, 0.0], others: 500.0);
		$this->playTogether('500 d\'autres achats, A seule déduite', ['A' => $goods, 'B' => $goods], ['A'], ['A'], [$supplier, $charge], [520.0, 0.0], others: 500.0);

		$entries = [$supplier, $charge, ['charge', -50.0, -10.0, 20.0, self::ACCOUNT_PURCHASE]];
		$entriesNet = [$supplier, ['charge', 50.0, 10.0, 20.0, self::ACCOUNT_PURCHASE]];

		foreach([FALSE, TRUE] as $isReversed) {
			$this->playTogether('un avoir déduit', ['A' => $goods, 'B' => $goods, 'C' => $credit], ['A', 'B', 'C'], ['A'], $entries, [500.0, 0.0], others: 500.0, isReversed: $isReversed);
			$this->playTogether('un avoir déduit, net sur la ligne', ['A' => $goods, 'B' => $goods, 'C' => $credit], ['A', 'B', 'C'], ['A'], $entriesNet, [500.0, 0.0], others: 500.0, isReversed: $isReversed);
			$this->playTogether('un avoir non déduit', ['A' => $goods, 'B' => $goods, 'C' => $credit], ['A', 'B'], ['A'], $entries, [490.0, 0.0], others: 500.0, isReversed: $isReversed);
			$this->playTogether('un avoir non déduit, net sur la ligne', ['A' => $goods, 'B' => $goods, 'C' => $credit], ['A', 'B'], ['A'], $entriesNet, [490.0, 0.0], others: 500.0, isReversed: $isReversed);
		}

		foreach([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH_RECEIPTS] as $accountingMode) {

			$isAccounting = ($accountingMode === \financialYear\FinancialYear::ACCOUNTING);
			$entriesMode = $isAccounting ? [$supplier, $charge] : [$charge, $charge];

			foreach([[['A', 'B'], 0.0], [['A'], 20.0], [[], $isAccounting ? 20.0 : 40.0]] as [$deducted, $expected]) {
				$this->playTogether($accountingMode.', '.implode('', $deducted).' déduite', ['A' => $goods, 'B' => $goods], $deducted, $isAccounting ? ['A'] : [], $entriesMode, [$expected, 0.0], accountingType: \financialYear\FinancialYear::CASH, accountingMode: $accountingMode);
			}

		}

	}

	/**
	 * La bascule d'une pièce revient à la facture dont la clôture a laissé la taxe au 44586. Une facture déduite avant la
	 * clôture n'y a rien : réglée avec une autre, elle ne prend pas la bascule de celle-ci. Une bascule sous un numéro de
	 * facture revient à cette facture. Et la pièce ne fait jamais
	 * retirer plus de taxe qu'elle n'en porte, même quand elle règle aussi un avoir.
	 */
	public function testFlipOfAnotherInvoicing(): void {

		$goods = [[20.0, 100.0, self::ACCOUNT_PURCHASE]];
		$flip = ['flip', 20.0, 20.0, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT];

		foreach([FALSE, TRUE] as $isReversed) {

			$order = $isReversed ? ', B avant A' : '';

			$this->playTogether('la bascule de B'.$order, ['A' => $goods, 'B' => $goods], ['A'], ['A', 'B'], [['supplier', 120.0], ['supplier', 120.0], $flip], [20.0, 0.0], isReversed: $isReversed, settled: ['A'], flippedName: 'B');
			$this->playTogether('la bascule de B, chaque ligne sous son numéro'.$order, ['A' => $goods, 'B' => $goods], ['A'], ['A', 'B'], [['supplier', 120.0, 'A'], ['supplier', 120.0, 'B'], $flip], [20.0, 0.0], isReversed: $isReversed, settled: ['A'], flippedName: 'B');

			$this->playTogether('la bascule sous le numéro de B, la taxe de A au 44586 aussi'.$order, ['A' => $goods, 'B' => $goods], ['A'], ['A', 'B'], [['supplier', 120.0], ['supplier', 120.0], [...$flip, 'B']], [20.0, 0.0], isReversed: $isReversed, flippedName: 'B');

			$mixed = [[20.0, 200.0, self::ACCOUNT_PURCHASE], [20.0, 300.0, self::ACCOUNT_ASSET]];
			$this->playTogether('A mêlée, toute sa taxe basculée sur le compte des biens, et un autre achat en immobilisation'.$order, ['A' => $mixed], ['A'], ['A'], [['supplier', 600.0], ['flip', 100.0, 20.0, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT], ['charge', 300.0, 60.0, 20.0, self::ACCOUNT_ASSET]], [0.0, 60.0], isReversed: $isReversed);

			$this->playTogether('la bascule de B et un avoir non déduit'.$order, ['A' => [[20.0, 500.0, self::ACCOUNT_PURCHASE]], 'B' => $goods, 'C' => [[20.0, 25.0, self::ACCOUNT_PURCHASE]]], ['A', 'B'], ['A', 'B', 'C'], [['supplier', 600.0], ['supplier', 120.0], ['supplier', -30.0], $flip], [0.0, 0.0], isReversed: $isReversed, settled: ['A'], flippedName: 'B');

		}

	}

	/**
	 * Un cas des deux tests qui précèdent, la déclaration ouverte puis déposée.
	 *
	 * @param array<string, list<array{0: float, 1: float, 2: string}>> $invoicings Les lignes de chaque facture, [taux, hors taxe, compte], C étant un avoir
	 * @param list<string> $deducted Les factures que décembre déduit
	 * @param list<string> $accrued Celles que la clôture a constatées
	 * @param array{0: float, 1: float} $expected Les cases 0702 et 0703
	 * @param list<string> $settled Celles que décembre a déduites avant la clôture, qui a soldé leur taxe au 44585
	 * @param string $flippedName La facture dont l'écriture bascule la taxe
	 */
	private function playTogether(string $case, array $invoicings, array $deducted, array $accrued, array $entries, array $expected, float $others = 0.0, bool $isReversed = FALSE, string $accountingType = \financialYear\FinancialYear::ACCRUAL, string $accountingMode = \financialYear\FinancialYear::ACCOUNTING, array $settled = [], string $flippedName = 'A'): void {

		$this->play(function() use ($case, $invoicings, $deducted, $accrued, $entries, $expected, $others, $isReversed, $accountingType, $accountingMode, $settled, $flippedName): void {

			$created = $this->createTogether($case, $invoicings, $deducted, $accrued, $accountingType, $accountingMode);

			foreach($settled as $name) {
				$this->settleClosing($created[$name]);
			}

			$before = $this->readCells('2027-01-01', '2027-01-31', Declaration::CA3);

			if($others > 0.0) {
				$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
				$this->createEntries($hash, [['charge', $others * 5, $others, 20.0, self::ACCOUNT_PURCHASE]], [], 'AUTRE');
			}

			$this->payTogether($isReversed ? array_reverse($created, TRUE) : $created, $isReversed ? array_reverse($entries) : $entries);

			$read = function() use ($before): array {
				$changed = $this->getChanged($before, $this->readCells('2027-01-01', '2027-01-31', Declaration::CA3));
				return [$changed['0702'] ?? 0.0, $changed['0703'] ?? 0.0];
			};

			$this->assertEquals($expected, $read(), $case.' : les cases 0702 et 0703');

			$ledger = $this->readVatLedger();
			$this->saveJanuary();
			$this->depositJanuary();
			$this->assertEquals($expected, $read(), $case.', déposée : les cases 0702 et 0703');

			if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {

				$charged = array_sum(array_map(fn(array $entry) => ($entry[0] === 'charge') ? $entry[2] : 0.0, $entries));
				$flipped = in_array($flippedName, $deducted, TRUE) ? 0.0 : array_sum(array_map(fn(array $entry) => ($entry[0] === 'flip') ? $entry[1] : 0.0, $entries));
				$withdrawn = round($others + $charged + $flipped - array_sum($expected), 2);

				$written = array_map(fn(float $after, float $amount) => round($after - $amount, 2), $this->readVatLedger(), $ledger);

				// Une bascule se retire des cases sans écriture : la constatation ne l'a pas débitée
				$this->assertEquals(0.0, round(array_sum($written), 2), $case.' : l\'écriture du dépôt est équilibrée entre les comptes de taxe');
				$this->assertEquals($withdrawn, $written[1], $case.' : le 44585 reçoit la taxe retirée des lignes en charge, et rien de plus');

			}

		});

	}

	/** La taxe déductible (44566 et 44562), puis la taxe déjà déduite (44585), débit moins crédit. */
	private function readVatLedger(): array {

		return array_map(function(array $classes): float {

			$balance = 0.0;

			foreach($classes as $class) {
				foreach(\journal\Operation::model()->select(['amount', 'type'])->whereAccountLabel('LIKE', $class.'%')->getCollection() as $eOperation) {
					$balance += ($eOperation['type'] === \journal\Operation::DEBIT ? 1 : -1) * (float)$eOperation['amount'];
				}
			}

			return round($balance, 2);

		}, [[\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, \account\AccountSetting::VAT_ASSET_CLASS], [\account\AccountSetting::VAT_BUY_UNPAID_DEDUCTED_CLASS]]);

	}

	/** Une facture reçue le 15/12, ou l'avoir d'une facture, dont chaque ligne a son taux et son compte. */
	private function createMixedPurchase(array $lines, \invoicing\Invoicing $eInvoicingCited = new \invoicing\Invoicing()): \invoicing\Invoicing {

		$vatByRate = [];

		foreach($lines as [$vatRate, $amount]) {
			$key = (string)$vatRate;
			$vatByRate[$key] ??= ['vatRate' => $vatRate, 'amount' => 0.0, 'vat' => 0.0];
			$vatByRate[$key]['amount'] += $amount;
			$vatByRate[$key]['vat'] = round($vatByRate[$key]['amount'] * $vatRate / 100, 2);
		}

		$vatByRate = array_values($vatByRate);
		$amount = array_sum(array_column($vatByRate, 'amount'));
		$vat = round(array_sum(array_column($vatByRate, 'vat')), 2);

		$eInvoicing = $this->createInvoicingIn(round($amount + $vat, 2), $lines[0][0], [
			'date' => '2026-12-15',
			'vatDueDate' => ($eInvoicingCited->empty()) ? '2026-12-15' : NULL,
			'paymentAmount' => 0.0,
			'priceExcludingVat' => $amount,
			'vat' => $vat,
			'vatByRate' => $vatByRate,
		] + (($eInvoicingCited->empty()) ? [] : ['type' => 381, 'raw' => ['preceding_invoice_references' => [['reference' => $eInvoicingCited['number']]]]]));

		\invoicing\Line::model()->whereInvoicing($eInvoicing)->delete();

		foreach($lines as $position => [$vatRate, $amountLine, $account]) {
			\invoicing\LineLib::createIgnore(new \invoicing\Line([
				'invoicing' => $eInvoicing,
				'identifier' => (string)($position + 1),
				'name' => 'Ligne du décor',
				'description' => '',
				'netPriceExcludingVat' => $amountLine,
				'netPriceIncludingVat' => round($amountLine * (1 + $vatRate / 100), 2),
				'vatRate' => $vatRate,
				'accountNumber' => $account,
			]));
		}

		return \invoicing\InvoicingLib::getByIds([$eInvoicing['id']])->first();

	}

	/**
	 * Les factures d'un même fournisseur, celles que décembre a déduites et les autres, et celles que la clôture a constatées.
	 *
	 * @return array<string, \invoicing\Invoicing>
	 */
	private function createTogether(string $case, array $invoicings, array $deducted, array $accrued, string $accountingType, string $accountingMode): array {

		$created = [];

		$create = function(bool $isDeducted) use (&$created, $invoicings, $deducted): void {
			foreach($invoicings as $name => $lines) {
				if(in_array($name, $deducted, TRUE) === $isDeducted) {
					$created[$name] = $this->createMixedPurchase($lines, ($name === 'C') ? $created['B'] : new \invoicing\Invoicing());
				}
			}
		};

		$this->start(FALSE, $accountingType, $accountingMode, fn() => $create(TRUE));
		$create(FALSE);

		foreach($deducted as $name) {
			if($name !== '') {
				$this->assertEquals(TRUE, DeclarationPurchase::model()->whereInvoicing($created[$name])->exists(), $case.' : contrôle du décor, décembre a déduit '.$name);
			}
		}

		foreach($accrued as $name) {
			$this->createAccrual($created[$name]);
		}

		ksort($created);

		return $created;

	}

	/** La constatation d'une facture par la clôture de 2026. */
	private function createAccrual(\invoicing\Invoicing $eInvoicing): void {

		$eAccrual = new \financialYear\Accrual([
			'financialYear' => \financialYear\FinancialYearLib::getFinancialYearForDate('2026-12-31', \financialYear\FinancialYearLib::getAll()),
			'type' => \financialYear\Accrual::SUPPLIER,
			'invoicing' => $eInvoicing,
			'amountExcludingVat' => $eInvoicing['priceExcludingVat'],
			'vat' => $eInvoicing['vat'],
		]);

		\financialYear\Accrual::model()->insert($eAccrual);

	}

	/**
	 * Le contrôle de la déclaration dit la taxe que la règle écarte parce que l'écriture ne nomme pas la facture passée au
	 * 401 (DeclarationPurchaseLib::getForCheck(), `doubtful`), dans les trois tenues et dans les deux ordres : A déduite en
	 * décembre, B non, 120 au 401 et 120 en charge. Il se tait dès que le numéro, le fournisseur, la constatation ou le
	 * montant départage, quand les deux factures sont déduites ou qu'aucune ne l'est, et une fois la déclaration déposée.
	 */
	public function testDoubtShown(): void {

		$goods = [[20.0, 100.0, self::ACCOUNT_PURCHASE]];
		$goodsLarger = [[20.0, 200.0, self::ACCOUNT_PURCHASE]];
		$entries = [['supplier', 120.0], ['charge', 100.0, 20.0, 20.0, self::ACCOUNT_PURCHASE]];

		$regimes = [
			[\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::ACCOUNTING],
			[\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCOUNTING],
			[\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::CASH_RECEIPTS],
		];

		foreach($regimes as [$accountingType, $accountingMode]) {

			foreach([FALSE, TRUE] as $isReversed) {
				$this->playDoubt($accountingType.', '.$accountingMode.($isReversed ? ', B avant A' : ''), ['A' => $goods, 'B' => $goods], ['A'], [], $entries, 20.0, $accountingType, $accountingMode, $isReversed);
			}

		}

		$taxAsset = [['supplier', 120.0], ['charge', 100.0, 20.0, 20.0, self::ACCOUNT_ASSET]];
		$half = [['supplier', 60.0], ['charge', 150.0, 30.0, 20.0, self::ACCOUNT_PURCHASE]];

		$cases = [
			['deux immobilisations', ['A' => [[20.0, 100.0, self::ACCOUNT_ASSET]], 'B' => [[20.0, 100.0, self::ACCOUNT_ASSET]]], ['A'], [], $taxAsset, 20.0],
			['la moitié d\'une facture au 401', ['A' => $goods, 'B' => $goods], ['A'], [], $half, 10.0],
			['trois factures, A et B déduites', ['A' => $goods, 'B' => $goods, 'D' => $goods], ['A', 'B'], [], [['supplier', 120.0], ['charge', 200.0, 40.0, 20.0, self::ACCOUNT_PURCHASE]], 20.0],
			['le numéro de A au 401', ['A' => $goods, 'B' => $goods], ['A'], [], [['supplier', 120.0, 'A'], $entries[1]], NULL],
			['le numéro de B au 401', ['A' => $goods, 'B' => $goods], ['A'], [], [['supplier', 120.0, 'B'], $entries[1]], NULL],
			['A constatée', ['A' => $goods, 'B' => $goods], ['A'], ['A'], $entries, NULL],
			['B constatée', ['A' => $goods, 'B' => $goods], ['A'], ['B'], $entries, NULL],
			['le montant de A', ['A' => $goodsLarger, 'B' => $goods], ['A'], [], [['supplier', 240.0], $entries[1]], NULL],
			['les deux déduites', ['A' => $goods, 'B' => $goods], ['A', 'B'], [], $entries, NULL],
			['aucune déduite', ['A' => $goods, 'B' => $goods], [], [], $entries, NULL],
			['tout au 401', ['A' => $goods, 'B' => $goods], ['A'], [], [['supplier', 240.0]], NULL],
			['tout en charge', ['A' => $goods, 'B' => $goods], ['A'], [], [['charge', 200.0, 40.0, 20.0, self::ACCOUNT_PURCHASE]], NULL],
		];

		foreach($cases as [$case, $invoicings, $deducted, $accrued, $entriesCase, $expected]) {
			$this->playDoubt($case, $invoicings, $deducted, $accrued, $entriesCase, $expected);
		}

	}

	/**
	 * La ligne de taxe que rien ne rattache à une facture : la règle la donne à celle que décembre a déduite, et le contrôle
	 * dit la taxe écartée. Un numéro sur chaque ligne la fait déduire, même quand une seule ligne au 401 règle les deux
	 * factures et n'en porte qu'un, que ce soit celui de l'une ou de l'autre.
	 */
	public function testDoubtOnTaxLine(): void {

		$goods = [[20.0, 100.0, self::ACCOUNT_PURCHASE]];
		$flip = ['flip', 20.0, 20.0, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT];
		$charges = [['charge', 100.0, 20.0, 20.0, self::ACCOUNT_PURCHASE], ['charge', 120.0, 0.0, 0.0, self::ACCOUNT_PURCHASE]];

		// [écriture, factures constatées à la clôture, celle de chaque ligne une fois numérotée, taxe déduite alors]
		$cases = [
			'tout en charge, la taxe de B' => [$charges, [], ['charge' => 'B', 'untaxed' => 'A'], 20.0],
			'tout en charge, la taxe de A' => [$charges, [], ['charge' => 'A', 'untaxed' => 'B'], 0.0],
			'240 au 401, sous le numéro de A' => [[['supplier', 240.0], $flip], [], ['supplier' => 'A', 'charge' => 'B'], 20.0],
			'240 au 401, sous le numéro de B' => [[['supplier', 240.0], $flip], [], ['supplier' => 'B', 'charge' => 'B'], 20.0],
			'240 au 401, la bascule de A' => [[['supplier', 240.0], $flip], [], ['supplier' => 'B', 'charge' => 'A'], 0.0],
			'240 au 401, constatées, sous le numéro de A' => [[['supplier', 240.0], $flip], ['A', 'B'], ['supplier' => 'A', 'charge' => 'B'], 20.0],
			'240 au 401, constatées, sous le numéro de B' => [[['supplier', 240.0], $flip], ['A', 'B'], ['supplier' => 'B', 'charge' => 'B'], 20.0],
		];

		foreach($cases as $case => [$entries, $accrued, $names, $expected]) {

			foreach([FALSE, TRUE] as $isReversed) {

				$this->play(function() use ($case, $goods, $entries, $accrued, $names, $expected, $isReversed): void {

					$created = $this->createTogether($case, ['A' => $goods, 'B' => $goods], ['A'], $accrued, \financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::ACCOUNTING);
					$before = $this->readCells('2027-01-01', '2027-01-31', Declaration::CA3);
					$readDeducted = fn(): float => $this->getChanged($before, $this->readCells('2027-01-01', '2027-01-31', Declaration::CA3))['0702'] ?? 0.0;

					$this->payTogether($isReversed ? array_reverse($created, TRUE) : $created, $isReversed ? array_reverse($entries) : $entries);

					$case .= $isReversed ? ', B avant A' : '';
					$doubtful = $this->readDoubtful();

					$this->assertEquals([[20.0], 0.0], [array_column($doubtful, 'amount'), $readDeducted()], $case.' : la taxe écartée, puis celle que janvier déduit');

					foreach($doubtful[0]['eOperation']['cOperationHash'] as $eOperation) {

						$label = $eOperation['accountLabel'];

						if(str_starts_with($label, \account\AccountSetting::BANK_ACCOUNT_CLASS)) {
							continue;
						}

						if(str_starts_with($label, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS)) {
							$line = 'supplier';
						} else if(str_starts_with($label, self::ACCOUNT_PURCHASE) and (float)$eOperation['amount'] === 120.0) {
							$line = 'untaxed';
						} else {
							$line = 'charge';
						}

						$eOperation['document'] = $created[$names[$line]]['number'];
						\journal\OperationLib::update($eOperation, ['document']);

					}

					$this->assertEquals([[], $expected], [$this->readDoubtful(), $readDeducted()], $case.', un numéro par ligne : plus de doute, et la taxe que janvier déduit');

				});

			}

		}

		// La trésorerie et le livre des recettes, tout en charge
		foreach([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH_RECEIPTS] as $accountingMode) {
			$this->playDoubt('tout en charge, '.$accountingMode, ['A' => $goods, 'B' => $goods], ['A'], [], $charges, 20.0, \financialYear\FinancialYear::CASH, $accountingMode);
		}

	}

	/** Ce que janvier déduit d'un virement de plusieurs factures, et la taxe que le contrôle dit écartée, dans les deux ordres. */
	public function testDeductedAndDoubt(): void {

		$goods = [[20.0, 100.0, self::ACCOUNT_PURCHASE]];
		$two = ['A' => $goods, 'B' => $goods];
		$three = $two + ['D' => $goods];

		$supplier = ['supplier', 120.0];
		$flip = ['flip', 20.0, 20.0, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT];
		$charge = ['charge', 100.0, 20.0, 20.0, self::ACCOUNT_PURCHASE];
		$chargeHalf = ['charge', 50.0, 10.0, 20.0, self::ACCOUNT_PURCHASE];
		$chargeTwo = ['charge', 200.0, 40.0, 20.0, self::ACCOUNT_PURCHASE];

		// [factures, déduites en décembre, constatées, soldées au 44585, écriture, part payée, taxe de janvier, taxe écartée]
		$cases = [
			'une au 401, l\'autre en charge' => [$two, ['A'], [], [], [$supplier, $charge], 1.0, 0.0, [20.0]],
			'les deux déduites' => [$two, ['A', 'B'], [], [], [$supplier, $charge], 1.0, 0.0, []],
			'aucune déduite' => [$two, [], [], [], [$supplier, $charge], 1.0, 20.0, []],
			'le numéro de B au 401' => [$two, ['A'], [], [], [['supplier', 120.0, 'B'], $charge], 1.0, 0.0, []],
			'le numéro de A au 401' => [$two, ['A'], [], [], [['supplier', 120.0, 'A'], $charge], 1.0, 20.0, []],
			'les deux constatées, une bascule et une charge' => [$two, ['A'], ['A', 'B'], [], [$supplier, $flip, $charge], 1.0, 20.0, []],
			'la moitié de chaque facture' => [$two, ['A'], [], [], [$chargeHalf, $chargeHalf], 0.5, 10.0, []],
			'la moitié de chaque facture, sur une ligne' => [$two, ['A'], [], [], [$charge], 0.5, 10.0, []],
			'trois factures, deux déduites' => [$three, ['A', 'B'], [], [], [$charge, $charge, $charge], 1.0, 20.0, []],
			'une facture de 480 déduite au 401' => [['A' => [[20.0, 400.0, self::ACCOUNT_PURCHASE]], 'B' => $goods], ['A'], [], [], [['supplier', 480.0], $charge], 1.0, 20.0, []],
			'A soldée au 44585, la bascule de B' => [$two, ['A'], ['A', 'B'], ['A'], [$supplier, $supplier, $flip], 1.0, 20.0, []],
			'A et B déduites, un avoir non déduit' => [['A' => [[20.0, 500.0, self::ACCOUNT_PURCHASE]], 'B' => $goods, 'C' => [[20.0, 25.0, self::ACCOUNT_PURCHASE]]], ['A', 'B'], ['A', 'B', 'C'], ['A'], [['supplier', 600.0], $supplier, ['supplier', -30.0], $flip], 1.0, 0.0, []],
			'un centime d\'arrondi' => [['A' => $goods, 'B' => [[20.0, 100.05, self::ACCOUNT_PURCHASE]]], ['A'], [], [], [$charge, ['charge', 100.06, 20.0, 20.0, self::ACCOUNT_PURCHASE]], 1.0, 20.0, []],
			'deux centimes' => [['A' => $goods, 'B' => [[20.0, 100.1, self::ACCOUNT_PURCHASE]]], ['A'], [], [], [$charge, ['charge', 100.12, 20.0, 20.0, self::ACCOUNT_PURCHASE]], 1.0, 20.0, [0.02]],
			'trois factures, une au 401, deux en charge' => [$three, ['A'], [], [], [$supplier, $chargeTwo], 1.0, 20.0, [20.0]],
		];

		foreach($cases as $case => [$invoicings, $deducted, $accrued, $settled, $entries, $ratio, $expected, $doubtful]) {

			foreach([FALSE, TRUE] as $isReversed) {

				$this->play(function() use ($case, $invoicings, $deducted, $accrued, $settled, $entries, $ratio, $expected, $doubtful, $isReversed): void {

					$created = $this->createTogether($case, $invoicings, $deducted, $accrued, \financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::ACCOUNTING);

					foreach($settled as $name) {
						$this->settleClosing($created[$name]);
					}

					$before = $this->readCells('2027-01-01', '2027-01-31', Declaration::CA3);
					$this->payTogether($isReversed ? array_reverse($created, TRUE) : $created, $isReversed ? array_reverse($entries) : $entries, $ratio);

					$this->assertEquals(
						[$expected, $doubtful],
						[$this->getChanged($before, $this->readCells('2027-01-01', '2027-01-31', Declaration::CA3))['0702'] ?? 0.0, array_column($this->readDoubtful(), 'amount')],
						$case.($isReversed ? ', B avant A' : '').' : la taxe de janvier, puis celle que le contrôle dit écartée'
					);

				});

			}

		}

	}

	/**
	 * Décembre déposé après la clôture : A et B sont constatées au 44586, et le dépôt y solde les 20 de A (`vatAccrued`). La
	 * bascule du virement ne peut être que celle de B, que janvier déduit, avec ou sans numéro au 401.
	 */
	public function testDepositedAfterClosing(): void {

		$goods = [[20.0, 100.0, self::ACCOUNT_PURCHASE]];
		$flip = ['flip', 20.0, 20.0, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT];

		$cases = [
			'sans numéro' => [['supplier', 120.0], ['supplier', 120.0], $flip],
			'une seule ligne au 401' => [['supplier', 240.0], $flip],
			'le numéro de chaque facture au 401' => [['supplier', 120.0, 'A'], ['supplier', 120.0, 'B'], $flip],
		];

		foreach($cases as $case => $entries) {

			foreach([FALSE, TRUE] as $isReversed) {

				$this->play(function() use ($case, $goods, $entries, $isReversed): void {

					$this->start(FALSE, create: function() use ($goods, &$created): void {

						$created['A'] = $this->createMixedPurchase($goods);
						$this->createAccrual($created['A']);
						$this->settleClosing($created['A'], \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS);

						\financialYear\FinancialYear::model()->whereEndDate('2026-12-31')->update(['status' => \financialYear\FinancialYear::CLOSE]);
						\financialYear\FinancialYearLib::deleteCache($this->eStructure);

					});

					$created['B'] = $this->createMixedPurchase($goods);
					$this->createAccrual($created['B']);
					$this->settleClosing($created['B'], \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS);

					$this->assertEquals(20.0, (float)DeclarationPurchase::model()->select('vatAccrued')->whereInvoicing($created['A'])->get()['vatAccrued'], $case.' : contrôle du décor, le dépôt a soldé le 44586 de A');

					$before = $this->readCells('2027-01-01', '2027-01-31', Declaration::CA3);
					$this->payTogether($isReversed ? array_reverse($created, TRUE) : $created, $isReversed ? array_reverse($entries) : $entries);

					$this->assertEquals(
						[20.0, []],
						[$this->getChanged($before, $this->readCells('2027-01-01', '2027-01-31', Declaration::CA3))['0702'] ?? 0.0, $this->readDoubtful()],
						$case.($isReversed ? ', B avant A' : '').' : la taxe de B déduite, sans doute'
					);

				});

			}

		}

	}

	/** Deux factures de même montant, de deux fournisseurs : celui de la ligne au 401 dit laquelle elle règle. */
	public function testDoubtLiftedBySupplier(): void {

		$goods = [[20.0, 100.0, self::ACCOUNT_PURCHASE]];
		$entries = [['supplier', 120.0], ['charge', 100.0, 20.0, 20.0, self::ACCOUNT_PURCHASE]];

		foreach(['A' => 20.0, 'B' => 0.0] as $settled => $expected) {

			$this->play(function() use ($goods, $entries, $settled, $expected): void {

				$created = $this->createTogether('deux fournisseurs', ['A' => $goods, 'B' => $goods], ['A'], [], \financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::ACCOUNTING);

				foreach(['A', 'B'] as $name) {

					$eThirdParty = new \thirdParty\ThirdParty(['name' => 'Fournisseur '.$name.' du décor']);
					\thirdParty\ThirdPartyLib::create($eThirdParty, match: FALSE);
					\invoicing\Invoicing::model()->whereId($created[$name])->update(['seller' => $eThirdParty]);
					$suppliers[$name] = $eThirdParty;

				}

				$before = $this->readCells('2027-01-01', '2027-01-31', Declaration::CA3);
				$this->payTogether($created, $entries);
				$this->assertEquals(1, count($this->readDoubtful()), 'une ligne au 401 sans fournisseur : le doute');

				\journal\Operation::model()
					->whereDate(self::PAID_AT)
					->whereDocument('VIREMENT')
					->whereAccountLabel('LIKE', \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS.'%')
					->update(['thirdParty' => $suppliers[$settled]]);

				$this->assertEquals([], $this->readDoubtful(), 'le fournisseur de '.$settled.' : pas de doute');
				$this->assertEquals($expected, $this->getChanged($before, $this->readCells('2027-01-01', '2027-01-31', Declaration::CA3))['0702'] ?? 0.0, 'le fournisseur de '.$settled.' : la taxe de l\'autre');

			});

		}

	}

	/** L'avertissement d'un cas, NULL quand il n'y en a pas, puis son absence une fois janvier déposé. */
	private function playDoubt(string $case, array $invoicings, array $deducted, array $accrued, array $entries, ?float $expected, string $accountingType = \financialYear\FinancialYear::ACCRUAL, string $accountingMode = \financialYear\FinancialYear::ACCOUNTING, bool $isReversed = FALSE): void {

		$this->play(function() use ($case, $invoicings, $deducted, $accrued, $entries, $expected, $accountingType, $accountingMode, $isReversed): void {

			$created = $this->createTogether($case, $invoicings, $deducted, $accrued, $accountingType, $accountingMode);
			$this->payTogether($isReversed ? array_reverse($created, TRUE) : $created, $entries);

			$getNumbers = fn(array $invoicings): array => array_map(fn(\invoicing\Invoicing $eInvoicing) => $eInvoicing['number'], array_values($isReversed ? array_reverse($invoicings, TRUE) : $invoicings));

			$this->assertEquals(
				($expected === NULL) ? [] : [[self::PAID_AT, $getNumbers($created), $getNumbers(array_intersect_key($created, array_flip($deducted))), $expected]],
				array_map(fn(array $doubt) => [$doubt['paymentDate'], $doubt['numbers'], $doubt['numbersDeducted'], $doubt['amount']], $this->readDoubtful()),
				$case.' : la date, les factures, celles déjà déduites et la taxe écartée'
			);

			if($expected === NULL) {
				return;
			}

			$this->saveJanuary();
			$this->assertEquals(1, count($this->readDoubtful()), $case.' : l\'avertissement tient sur la déclaration enregistrée');
			$this->depositJanuary();
			$this->assertEquals([], $this->readDoubtful(), $case.' : la déclaration déposée n\'en montre plus');

		});

	}

	private function readDoubtful(): array {
		return $this->readCheck()['doubtful'];
	}

	private function readCheck(): array {
		return DeclarationPurchaseLib::getForCheck($this->getStructureAccounting(), $this->getFinancialYearFor(Declaration::CA3), DeclarationLib::getByDates('2027-01-01', '2027-01-31'), '2027-01-01', '2027-01-31');
	}

	/**
	 * L'avertissement à l'écran, puis le geste qu'il demande : le numéro de chaque facture sur sa ligne. La facture déduite
	 * au 401, l'autre est déduite ; l'inverse, rien ne l'est. Une écriture validée, qui ne peut plus être modifiée, n'offre
	 * pas le geste.
	 */
	public function testDoubtLifted(): void {

		$goods = [[20.0, 100.0, self::ACCOUNT_PURCHASE]];
		$entries = [['supplier', 120.0], ['charge', 100.0, 20.0, 20.0, self::ACCOUNT_PURCHASE]];

		foreach(['A' => 20.0, 'B' => 0.0] as $settled => $expected) {

			$this->play(function() use ($goods, $entries, $settled, $expected): void {

				$created = $this->createTogether('le geste', ['A' => $goods, 'B' => $goods], ['A'], [], \financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::ACCOUNTING);
				$before = $this->readCells('2027-01-01', '2027-01-31', Declaration::CA3);
				$this->payTogether($created, $entries);
				$this->setAdminOnline();

				$getTab = fn(): string => new DeclarationPurchaseUi()->getTab($this->getStructureAccounting(), $this->readCheck(), new \Collection(), ['from' => '2027-01-01', 'to' => '2027-01-31'], Declaration::CA3, FALSE);
				$readDeducted = fn(): float => $this->getChanged($before, $this->readCells('2027-01-01', '2027-01-31', Declaration::CA3))['0702'] ?? 0.0;

				$eOperation = $this->readDoubtful()[0]['eOperation'];
				$cOperation = $eOperation['cOperationHash'];

				$html = $getTab();
				$this->assertEquals(0.0, $readDeducted(), 'dans le doute, rien n\'est déduit');
				$this->assertEquals([2, 1], [substr_count($html, encode($created['A']['number'])), substr_count($html, encode($created['B']['number']))], 'les deux factures sont nommées, et celle qui est déjà déduite');
				$this->assertTrue(str_contains($html, \util\TextUi::money(20.0)), 'la taxe écartée est dite');
				$this->assertEquals(1, substr_count($html, '&id='.$eOperation['id'].'"'), 'le lien vers l\'écriture');
				$this->assertFalse(str_contains($html, 'util-block-info'), 'la règle de la trésorerie n\'est pas dite à l\'engagement');

				\journal\Operation::model()->whereHash($eOperation['hash'])->update(['number' => 1]);
				$this->assertEquals(1, count($this->readDoubtful()), 'l\'avertissement tient sur une écriture validée');
				$this->assertEquals(0, substr_count($getTab(), '&id='.$eOperation['id'].'"'), 'qui n\'offre pas le geste');
				\journal\Operation::model()->whereHash($eOperation['hash'])->update(['number' => NULL]);

				\journal\Operation::model()->whereHash($eOperation['hash'])->update(['document' => $created['A']['number']]);
				$this->assertEquals(1, count($this->readDoubtful()), 'le même numéro sur toutes les lignes ne départage rien');

				$other = ($settled === 'A') ? 'B' : 'A';

				foreach($cOperation as $eOperationLine) {
					$isSupplier = str_starts_with($eOperationLine['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS);
					$eOperationLine['document'] = $created[$isSupplier ? $settled : $other]['number'];
					\journal\OperationLib::update($eOperationLine, ['document']);
				}

				$this->assertEquals([], $this->readDoubtful(), $settled.' au 401 : l\'avertissement disparaît');
				$this->assertEquals($expected, $readDeducted(), $settled.' au 401 : la taxe de l\'autre');
				$this->saveJanuary();
				$this->depositJanuary();
				$this->assertEquals($expected, $readDeducted(), $settled.' au 401, déposée');

			});

		}

	}

	/**
	 * La ligne de taxe de l'écriture de clôture d'une facture, comme ClosingAccrualLib l'écrit : au 44585 quand la facture
	 * était déjà déduite, au 44586 sinon.
	 */
	private function settleClosing(\invoicing\Invoicing $eInvoicing, string $accountNumber = \account\AccountSetting::VAT_BUY_UNPAID_DEDUCTED_CLASS): void {

		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate('2026-12-31', \financialYear\FinancialYearLib::getAll());
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_ACCRUAL);

		$eOperation = new \journal\Operation([
			'financialYear' => $eFinancialYear,
			'hash' => $hash,
			'date' => '2026-12-31',
			'occurredAt' => '2026-12-31',
			'accountNumber' => $accountNumber,
			'accountLabel' => \account\AccountLabelLib::pad($accountNumber),
			'thirdParty' => $eInvoicing['seller'],
			'description' => 'Constatation du décor',
			'document' => $eInvoicing['number'],
			'type' => \journal\Operation::DEBIT,
			'amount' => (float)$eInvoicing['vat'],
		]);

		\journal\Operation::model()->insert($eOperation);

		$eReconciliation = new \financialYear\Reconciliation([
			'financialYear' => $eFinancialYear,
			'checkKey' => \financialYear\ReconciliationLib::CHECK_ACCRUAL,
			'accountLabel' => (string)$eInvoicing['id'],
			'amount' => 0.0,
			'source' => \financialYear\Reconciliation::MANUAL,
			'hash' => $hash,
		]);

		\financialYear\Reconciliation::model()->insert($eReconciliation);

	}

	/** Un virement du 15/01/2027 qui règle les factures données, en entier ou pour une même part, C étant déduit du montant, et son écriture. */
	private function payTogether(array $invoicings, array $entries, float $ratio = 1.0): void {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
		$total = $this->createEntries($hash, $entries, $invoicings, 'VIREMENT');
		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, $total, 'Virement fournisseur du décor', self::PAID_AT);

		foreach($invoicings as $name => $eInvoicing) {
			$this->createPaymentOnInvoicing($eInvoicing, round($ratio * (float)$eInvoicing['netPriceIncludingVat'], 2), $eCashflow, ['paidAt' => self::PAID_AT, 'accountingHash' => $hash]);
		}

	}

	/**
	 * Les lignes d'une écriture, un montant négatif au crédit : `supplier`, montant et facture dont la ligne porte le
	 * numéro ; `flip`, taxe, taux et compte ; `charge`, hors taxe, taxe, taux et compte.
	 */
	private function createEntries(string $hash, array $entries, array $invoicings, string $document): float {

		$total = 0.0;
		$getType = fn(float $amount): string => ($amount < 0.0) ? \journal\Operation::CREDIT : \journal\Operation::DEBIT;

		foreach($entries as $entry) {

			if($entry[0] === 'supplier') {

				$this->createLine($hash, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS, $getType($entry[1]), abs($entry[1]), isset($entry[2]) ? $invoicings[$entry[2]]['number'] : $document);
				$total += $entry[1];

			} else if($entry[0] === 'flip') {

				[, $vat, $vatRate, $account] = $entry;
				$this->createLine($hash, $account, \journal\Operation::DEBIT, $vat, isset($entry[4]) ? $invoicings[$entry[4]]['number'] : $document, $vatRate, \journal\Operation::VAT_STD_DEDUCTIBLE);
				$this->createLine($hash, \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, \journal\Operation::CREDIT, $vat, $document);

			} else {

				[, $amount, $vat, $vatRate, $account] = $entry;
				$eOperation = $this->createLine($hash, $account, $getType($amount), abs($amount), $document, $vatRate, \journal\Operation::VAT_STD);

				if($vat !== 0.0) {
					$this->createLine($hash, \asset\AssetLib::isAsset($account) ? \account\AccountSetting::VAT_ASSET_CLASS : \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, $getType($vat), abs($vat), $document, 0.0, \journal\Operation::VAT_STD, $eOperation);
				}

				$total += $amount + $vat;

			}

		}

		$this->createLine($hash, \account\AccountSetting::BANK_ACCOUNT_CLASS, \journal\Operation::CREDIT, round($total, 2), $document);

		return round($total, 2);

	}

	/** L'exercice du règlement tenu en trésorerie ou au livre des recettes, la facture tracée ou non, et une structure non assujettie. */
	public function testOtherRegimes(): void {

		foreach([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH_RECEIPTS] as $accountingMode) {

			foreach([[TRUE, 0.0], [FALSE, 20.0]] as [$isTraced, $expected]) {

				$this->play(function() use ($accountingMode, $isTraced, $expected): void {

					$eInvoicing = $this->start($isTraced, \financialYear\FinancialYear::CASH, $accountingMode);
					$before = $this->readCells('2027-01-01', '2027-01-31', Declaration::CA3);
					$this->payAsCharge([[$eInvoicing, 120.0]], [[100.0, 20.0]]);

					$changed = $this->getChanged($before, $this->readCells('2027-01-01', '2027-01-31', Declaration::CA3));
					$this->assertEquals($expected, $changed['0702'] ?? 0.0, $accountingMode.($isTraced ? ', tracée' : ', sans trace').' : la taxe que janvier déduit');

				});

			}

		}

		$this->play(function(): void {

			$eInvoicing = $this->start(TRUE);
			$this->setHasVat(FALSE);
			$before = $this->readCells('2027-01-01', '2027-01-31', Declaration::CA3);
			$this->payAsCharge([[$eInvoicing, 120.0]], [[120.0, 0.0]]);

			$this->assertEquals($this->getDeductible($before), $this->getDeductible($this->readCells('2027-01-01', '2027-01-31', Declaration::CA3)), 'non assujettie, l\'écriture sans taxe ne change aucune déduction');

		});

	}

	/** Un cas dans une transaction à lui. */
	private function play(\Closure $case): void {

		try {
			$case();
		} finally {
			$this->tearDown();
			$this->setUp();
		}

	}

	/**
	 * Décembre 2026 en trésorerie, sa facture tracée par la CA3 déposée le 10/01 avec `$isTraced`, puis 2026 clos et 2027
	 * dans la tenue du cas. Avec `$create`, les factures de décembre du cas.
	 */
	private function start(bool $isTraced, string $accountingType = \financialYear\FinancialYear::ACCRUAL, string $accountingMode = \financialYear\FinancialYear::ACCOUNTING, ?\Closure $create = NULL): \invoicing\Invoicing {

		$this->setClock('2026-12-16 10:00:00');
		$this->setAccountingMode(\financialYear\FinancialYear::ACCOUNTING);
		$this->setAccountingType(\financialYear\FinancialYear::CASH);
		$this->setHasVat(TRUE);

		// Les déclarations de la structure de référence sur les périodes du cas
		foreach(Declaration::model()->select('id')->whereTo('>=', '2026-12-01')->getCollection() as $eDeclarationExisting) {
			DeclarationLib::delete($eDeclarationExisting);
		}

		$eInvoicing = $isTraced ? $this->createPurchase(100.0, '2026-12-15') : new \invoicing\Invoicing();

		if($create !== NULL) {
			$create();
		}

		$this->setClock('2027-01-10 10:00:00');
		$this->deposit($this->createDeclaration('2026-12-01', '2026-12-31', '2027-01-19'));

		if($isTraced) {
			$this->assertEquals(20.0, (float)(DeclarationPurchase::model()->select('vat')->whereInvoicing($eInvoicing)->get()['vat'] ?? 0.0), 'contrôle du décor : décembre a déduit les 20 de la facture');
		} else if($create === NULL) {
			$eInvoicing = $this->createPurchase(100.0, '2026-12-15');
		}

		// Sans la clôture : le cas ne regarde que le règlement qui la suit
		\financialYear\FinancialYear::model()->whereEndDate('2026-12-31')->update(['status' => \financialYear\FinancialYear::CLOSE]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->setClock('2027-02-02 10:00:00');
		$this->setAccountingMode($accountingMode);
		$this->setAccountingType($accountingType);

		return $eInvoicing;

	}

	private function setHasVat(bool $hasVat): void {

		\structure\ConfigurationHistory::model()->whereStructure($this->eStructure)->whereField('hasVat')->delete();

		// Écrite sans ConfigurationHistoryLib : le décor ne pose que la réponse à une date
		$eConfigurationHistory = new \structure\ConfigurationHistory([
			'structure' => $this->eStructure,
			'field' => 'hasVat',
			'value' => ['hasVat' => $hasVat],
			'effectiveAt' => '2000-01-01',
		]);

		\structure\ConfigurationHistory::model()->insert($eConfigurationHistory);

		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;

	}

	private function createPurchase(float $amountExcludingVat, string $deliveredAt): \invoicing\Invoicing {

		$eInvoicing = $this->createInvoicingIn(round($amountExcludingVat * 1.2, 2), 20.0, [
			'date' => $deliveredAt,
			'vatDueDate' => $deliveredAt,
			'paymentAmount' => 0.0,
		]);

		// Écrite sans LineLib::update() : le décor ne pose que le compte
		\invoicing\Line::model()
			->whereInvoicing($eInvoicing)
			->update(['accountNumber' => self::ACCOUNT_PURCHASE]);

		return \invoicing\InvoicingLib::getByIds([$eInvoicing['id']])->first();

	}

	/**
	 * Un virement du 15/01/2027 pour les factures données, [facture, montant], rapproché d'elles, et son écriture : la taxe
	 * basculée du 44586, puis les charges, [hors taxe, taxe], chaque taxe liée à la sienne.
	 *
	 * @return list<\payment\Payment>
	 */
	private function payAsCharge(array $payments, array $charges, float $flipped = 0.0): array {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
		$document = $payments[0][0]['number'];

		if($flipped > 0.0) {
			$this->createLine($hash, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS, \journal\Operation::DEBIT, round($flipped * 6, 2), $document);
			$this->createLine($hash, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, \journal\Operation::DEBIT, $flipped, $document, 20.0, \journal\Operation::VAT_STD_DEDUCTIBLE);
			$this->createLine($hash, \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, \journal\Operation::CREDIT, $flipped, $document);
		}

		foreach($charges as [$amount, $vat]) {

			$eOperation = $this->createLine($hash, self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $amount, $document, ($vat > 0.0) ? 20.0 : 0.0, \journal\Operation::VAT_STD);

			if($vat > 0.0) {
				$this->createLine($hash, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, \journal\Operation::DEBIT, $vat, $document, 0.0, \journal\Operation::VAT_STD, $eOperation);
			}

		}

		$total = round(array_sum(array_column($payments, 1)), 2);
		$this->createLine($hash, \account\AccountSetting::BANK_ACCOUNT_CLASS, \journal\Operation::CREDIT, $total, $document);

		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, $total, 'Virement fournisseur du décor', self::PAID_AT);

		return array_map(fn(array $payment) => $this->createPaymentOnInvoicing($payment[0], $payment[1], $eCashflow, ['paidAt' => self::PAID_AT, 'accountingHash' => $hash]), $payments);

	}

	private function createLine(string $hash, string $account, string $type, float $amount, string $document, float $vatRate = 0.0, ?string $vatRule = NULL, \journal\Operation $eOperationLinked = new \journal\Operation()): \journal\Operation {

		return \journal\OperationLib::createFromValues([
			'financialYear' => $this->getYearPaid()['id'],
			'date' => self::PAID_AT,
			'accountNumber' => $account,
			'accountLabel' => \account\AccountLabelLib::pad($account),
			'journalCode' => NULL,
			'hash' => $hash,
			'operation' => $eOperationLinked->empty() ? NULL : $eOperationLinked['id'],
			'thirdParty' => NULL,
			'description' => 'Ligne du décor',
			'type' => $type,
			'amount' => $amount,
			'document' => $document,
			'documentDate' => self::PAID_AT,
			'vatRate' => $vatRate,
			'vatAccountNumber' => NULL,
			'vatRule' => $vatRule,
		]);

	}

	private function createDeclaration(string $from, string $to, string $limit): Declaration {

		$this->setAdminOnline();

		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate($to, \financialYear\FinancialYearLib::getAll());

		// Posée sans build(), comme DeclarationPurchaseEntryTest : le cas ne regarde que la trace que le dépôt écrit
		$eDeclaration = new Declaration([
			'from' => $from,
			'to' => $to,
			'limit' => $limit,
			'status' => Declaration::DRAFT,
			'cerfa' => Declaration::CA3,
			'cerfaYear' => (int)mb_substr($to, 0, 4),
			'financialYear' => $eFinancialYear,
			'data' => [],
			'collectedData' => DeclarationPurchaseLib::getCollectedTaken($this->getStructureAccounting(), $eFinancialYear, VatLib::getSearchForPeriod($from, $to)),
		]);

		DeclarationLib::create($eDeclaration);

		return $eDeclaration;

	}

	private function deposit(Declaration $eDeclaration): void {
		$this->setAdminOnline();
		DeclarationLib::declare($eDeclaration);
	}

	/** Janvier 2027 enregistré comme la page l'enregistre. */
	private function saveJanuary(): Declaration {

		$this->setAdminOnline();

		$eStructure = $this->getStructureAccounting();
		$eFinancialYear = $this->getFinancialYearFor(Declaration::CA3);

		$data = VatLib::getVatDataToSave($eStructure, $eFinancialYear, VatLib::getSearchForPeriod('2027-01-01', '2027-01-31'), [], FALSE);
		DeclarationLib::saveCerfa($eStructure, $eFinancialYear, '2027-01-01', '2027-01-31', $data, '2027-02-19');

		return DeclarationLib::getByDates('2027-01-01', '2027-01-31');

	}

	private function depositJanuary(): void {
		$this->setClock('2027-02-10 10:00:00');
		$this->deposit(DeclarationLib::getByDates('2027-01-01', '2027-01-31'));
	}

	/** Les cases que l'écran dit changées depuis l'enregistrement, et leur écart. */
	private function getAccountingChanges(): array {

		$eDeclaration = DeclarationLib::getByDates('2027-01-01', '2027-01-31');
		$changes = VatLib::getAccountingChanges($this->getStructureAccounting(), VatLib::getSearchForPeriod('2027-01-01', '2027-01-31'), $eDeclaration);

		return array_map(fn(array $change) => round((float)$change['after'] - (float)$change['before'], 2), $changes);

	}

	private function getYearPaid(): \financialYear\FinancialYear {
		return \financialYear\FinancialYearLib::getFinancialYearForDate(self::PAID_AT, \financialYear\FinancialYearLib::getAll());
	}

	/** L'exercice du règlement, avec la périodicité et le régime du formulaire. */
	private function getFinancialYearFor(string $cerfa): \financialYear\FinancialYear {

		$eFinancialYear = clone $this->getYearPaid();

		[$eFinancialYear['vatFrequency'], $eFinancialYear['vatSystem']] = match($cerfa) {
			Declaration::CA3 => [\financialYear\FinancialYear::MONTHLY, \financialYear\FinancialYear::REEL_NORMAL],
			Declaration::CA12 => [\financialYear\FinancialYear::ANNUALLY, \financialYear\FinancialYear::REEL_SIMPLIFIE],
			Declaration::CA12A => [\financialYear\FinancialYear::ANNUALLY, \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE],
		};

		return $eFinancialYear;

	}

	private function getCerfaClass(string $cerfa, string $from): string {
		return new Declaration(['cerfa' => $cerfa, 'cerfaYear' => CerfaLib::getYearForPeriod($from), 'from' => $from])->getCerfaClass();
	}

	private function readCells(string $from, string $to, string $cerfa): array {
		return VatLib::getVatDataDeclaration($this->getStructureAccounting(), $this->getFinancialYearFor($cerfa), VatLib::getSearchForPeriod($from, $to), precision: 2);
	}

	/** Les cases que les écritures du cas ont changées, et leur écart. */
	private function getChanged(array $before, array $after): array {

		$changed = [];

		foreach($after as $field => $value) {

			$gap = is_numeric($value) ? round((float)$value - (float)($before[$field] ?? 0.0), 2) : 0.0;

			if($gap !== 0.0) {
				$changed[$field] = $gap;
			}

		}

		return $changed;

	}

	/** La taxe déductible des cases : immobilisations, autres biens et services, omissions. */
	private function getDeductible(array $cells): float {
		return round((float)($cells['0702'] ?? 0.0) + (float)($cells['0703'] ?? 0.0) + (float)($cells['0059'] ?? 0.0), 2);
	}

}
?>
