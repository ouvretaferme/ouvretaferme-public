<?php
namespace vat;

/**
 * La liquidation d'une déclaration qui régularise une période déjà déposée : une taxe omise en ligne 5B de la CA3 ou 4B
 * du 3517-AGR, une taxe déclarée en trop en ligne 2C ou 2B (BOI-TVA-DECLA-20-20-20-10, § 240 à 250). La structure passe
 * la pièce dans la période ouverte : 44571 au crédit contre le produit pour une omission, au débit pour un excédent.
 *
 * Ce que la liquidation doit écrire (règle relue le 2026-12-15) :
 * - une omission avec sa pièce solde le 44571 de la pièce contre le 44551, sans 658 ;
 * - un excédent avec sa pièce crédite le 44571 de la pièce, en contrepartie du crédit de TVA au 44567 ;
 * - sans pièce, la case n'a rien à solder : l'omission passe en charge (658), comme avant, et l'excédent en produit
 *   (758), au lieu d'une écriture refusée comme déséquilibrée.
 *
 * Chaque cas de liquidation se joue en trésorerie et à l'engagement : la pièce est la même dans les deux. Sa lecture à
 * côté d'un acompte et de sa reprise se joue aussi en TVA sur les débits, sans TVA et au livre des recettes, qui ne
 * liquide pas (Declaration::acceptAccount()).
 *
 * Décor : structure F5, rendue assujettie le temps du test, rien ne persiste en base.
 */
class LiquidationRegularizationTest extends \preaccounting\FecFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	private const INSUFFICIENT = [['707', 2.61, 'debit', 0.0], ['44571', 2.61, 'credit', 5.5]];
	private const EXCESS = [['44571', 2.61, 'debit', 5.5], ['707', 2.61, 'credit', 0.0]];

	/**
	 * La reprise d'un acompte de 66,20 €, saisie taux par taux comme l'import l'écrit, ou en trois lignes hors champ de la TVA.
	 * Au 7011 : au plan agricole et au réel, la saisie refuse le 701 (`SaleBreakdownLib::isRefusedForJournal()`).
	 */
	private const TAKEOVERS = [
		'taux par taux' => [
			['4191', 'debit', 42.20, 5.5, \journal\Operation::VAT_STD_COLLECTED],
			['44587', 'credit', 2.20, 0.0, NULL],
			['7011', 'credit', 40.00, 5.5, \journal\Operation::VAT_STD_COLLECTED],
			['4191', 'debit', 24.00, 20.0, \journal\Operation::VAT_STD_COLLECTED],
			['44587', 'credit', 4.00, 0.0, NULL],
			['7011', 'credit', 20.00, 20.0, \journal\Operation::VAT_STD_COLLECTED],
		],
		'en trois lignes' => [
			['4191', 'debit', 66.20, 0.0, \journal\Operation::VAT_HC],
			['7011', 'credit', 60.00, 0.0, \journal\Operation::VAT_HC],
			['44587', 'credit', 6.20, 0.0, NULL],
		],
	];

	public function testCa3InsufficientWithEntry(): void {
		$this->assertLiquidation(\financialYear\FinancialYear::CASH, Declaration::CA3, '0602', self::INSUFFICIENT, ['44551' => -2.61, '44571' => 2.61]);
	}

	public function testCa3InsufficientWithEntryAccrual(): void {
		$this->assertLiquidation(\financialYear\FinancialYear::ACCRUAL, Declaration::CA3, '0602', self::INSUFFICIENT, ['44551' => -2.61, '44571' => 2.61]);
	}

	public function testCa3InsufficientWithoutEntry(): void {
		$this->assertLiquidation(\financialYear\FinancialYear::CASH, Declaration::CA3, '0602', [], ['44551' => -2.61, '658' => 2.61]);
	}

	public function testCa3InsufficientWithoutEntryAccrual(): void {
		$this->assertLiquidation(\financialYear\FinancialYear::ACCRUAL, Declaration::CA3, '0602', [], ['44551' => -2.61, '658' => 2.61]);
	}

	public function testCa3ExcessWithEntry(): void {
		$this->assertLiquidation(\financialYear\FinancialYear::CASH, Declaration::CA3, '0603', self::EXCESS, ['44567' => 2.61, '44571' => -2.61]);
	}

	public function testCa3ExcessWithEntryAccrual(): void {
		$this->assertLiquidation(\financialYear\FinancialYear::ACCRUAL, Declaration::CA3, '0603', self::EXCESS, ['44567' => 2.61, '44571' => -2.61]);
	}

	public function testCa3ExcessWithoutEntry(): void {
		$this->assertLiquidation(\financialYear\FinancialYear::CASH, Declaration::CA3, '0603', [], ['44567' => 2.61, '758' => -2.61]);
	}

	public function testCa3ExcessWithoutEntryAccrual(): void {
		$this->assertLiquidation(\financialYear\FinancialYear::ACCRUAL, Declaration::CA3, '0603', [], ['44567' => 2.61, '758' => -2.61]);
	}

	public function testCa12aInsufficientWithEntry(): void {
		$this->assertLiquidation(\financialYear\FinancialYear::CASH, Declaration::CA12A, '0602', self::INSUFFICIENT, ['44551' => -2.61, '44571' => 2.61]);
	}

	public function testCa12aInsufficientWithEntryAccrual(): void {
		$this->assertLiquidation(\financialYear\FinancialYear::ACCRUAL, Declaration::CA12A, '0602', self::INSUFFICIENT, ['44551' => -2.61, '44571' => 2.61]);
	}

	public function testCa12aExcessWithEntry(): void {
		$this->assertLiquidation(\financialYear\FinancialYear::CASH, Declaration::CA12A, '0603', self::EXCESS, ['44567' => 2.61, '44571' => -2.61]);
	}

	public function testCa12aExcessWithEntryAccrual(): void {
		$this->assertLiquidation(\financialYear\FinancialYear::ACCRUAL, Declaration::CA12A, '0603', self::EXCESS, ['44567' => 2.61, '44571' => -2.61]);
	}

	public function testCa12aExcessWithoutEntry(): void {
		$this->assertLiquidation(\financialYear\FinancialYear::CASH, Declaration::CA12A, '0603', [], ['44567' => 2.61, '758' => -2.61]);
	}

	public function testCa12aExcessWithoutEntryAccrual(): void {
		$this->assertLiquidation(\financialYear\FinancialYear::ACCRUAL, Declaration::CA12A, '0603', [], ['44567' => 2.61, '758' => -2.61]);
	}

	/**
	 * Un 4457 sans vente liée qui ne porte pas de produit n'est pas une pièce de régularisation : un report à nouveau ou une
	 * liquidation repris d'un FEC ont cette forme. La case passe alors en charge, comme sans pièce.
	 */
	public function testCa3InsufficientIgnoresEntryWithoutProduct(): void {
		$this->assertLiquidation(\financialYear\FinancialYear::CASH, Declaration::CA3, '0602', [['471', 2.61, 'debit', 0.0, NULL], ['44571', 2.61, 'credit', 5.5]], ['44551' => -2.61, '658' => 2.61], isSettled: FALSE);
	}

	public function testCa3InsufficientIgnoresEntryWithoutProductAccrual(): void {
		$this->assertLiquidation(\financialYear\FinancialYear::ACCRUAL, Declaration::CA3, '0602', [['471', 2.61, 'debit', 0.0, NULL], ['44571', 2.61, 'credit', 5.5]], ['44551' => -2.61, '658' => 2.61], isSettled: FALSE);
	}

	/**
	 * Une taxe déclarée deux fois se répare en deux pièces saisies à la main, sur les trois formulaires : la reprise de
	 * l'acompte, sans taxe, puis la taxe en trop contre le produit, que la structure reporte en ligne 2C de la CA3, 2B du
	 * 3517-AGR ou AE du 3517-S.
	 *
	 * Calcul posé à la main, pour une vente de 105,50 € à 5,5 % et de 60,00 € à 20 %, 150,00 € hors taxes et 15,50 € de taxe :
	 *  - l'acompte de 66,20 €, 42,20 à 5,5 % (40,00 et 2,20) et 24,00 à 20 % (20,00 et 4,00), a déclaré 6,20 € ;
	 *  - le reste de la vente, 99,30 €, est entré pour 83,80 € de produit et 15,50 € de taxe au lieu de 90,00 et 9,30 : la
	 *    taxe de l'acompte est déclarée une seconde fois, et l'acompte est resté au 4191 ;
	 *  - la reprise rend 60,00 € au produit, la taxe en trop 6,20 € : 83,80 + 60,00 + 6,20 = 150,00.
	 */
	public function testTwoPiecesRepairATaxDeclaredTwice(): void {

		foreach([Declaration::CA3, Declaration::CA12A, Declaration::CA12] as $cerfa) {
			foreach([\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL] as $accountingType) {
				foreach(self::TAKEOVERS as $name => $takeover) {

					$this->tearDown();
					$this->setUp();

					$label = $cerfa.' '.$accountingType.', reprise '.$name;

					$this->setHasVat(TRUE);
					$this->setAdminOnline();

					$eFinancialYear = $this->getFinancialYear();
					$eFinancialYearBefore = \financialYear\FinancialYearLib::getPreviousFinancialYear($eFinancialYear);

					if($this->assertDecorPresent($eFinancialYear->notEmpty() and $eFinancialYearBefore->notEmpty(), 'deux exercices qui se suivent') === FALSE) {
						return;
					}

					// Sans build() : le cas pose la tenue d'un exercice qui a déjà des écritures, ce que l'écran refuserait
					\financialYear\FinancialYear::model()
						->whereId('IN', [$eFinancialYearBefore['id'], $eFinancialYear['id']])
						->update(['accountingMode' => \financialYear\FinancialYear::ACCOUNTING, 'accountingType' => $accountingType]);
					\financialYear\FinancialYearLib::deleteCache($this->eStructure);

					if($cerfa === Declaration::CA3) {
						[$from, $to] = [substr($eFinancialYear['endDate'], 0, 8).'01', $eFinancialYear['endDate']];
						$eFinancialYearBefore = $eFinancialYear;
						$toBefore = date('Y-m-d', strtotime($from.' - 1 day'));
						$fromBefore = substr($toBefore, 0, 8).'01';
					} else {
						[$from, $to] = [$eFinancialYear['startDate'], $eFinancialYear['endDate']];
						[$fromBefore, $toBefore] = [$eFinancialYearBefore['startDate'], $eFinancialYearBefore['endDate']];
					}

					$operationLast = (int)\journal\Operation::model()->getValue(new \Sql('MAX(id)', 'int'));

					$this->insertPiece([
						['512', 66.20, 'debit', 0.0, NULL],
						['4191', 42.20, 'credit', 5.5],
						['44587', 2.20, 'debit', 0.0, NULL],
						['44571', 2.20, 'credit', 5.5],
						['4191', 24.00, 'credit', 20.0],
						['44587', 4.00, 'debit', 0.0, NULL],
						['44571', 4.00, 'credit', 20.0],
					], $eFinancialYearBefore, $toBefore);
					$this->insertPiece([
						['512', 99.30, 'debit', 0.0, NULL],
						['701', 57.80, 'credit', 5.5],
						['44571', 5.50, 'credit', 5.5],
						['701', 26.00, 'credit', 20.0],
						['44571', 10.00, 'credit', 20.0],
					], $eFinancialYearBefore, $toBefore);

					$eDeclarationBefore = $this->saveDeclaration($cerfa, $fromBefore, $toBefore, $eFinancialYearBefore, []);

					// Sans build() : les écritures du décor n'ont pas de vente liée, et la déclaration n'aurait pas pris leur taxe
					\journal\Operation::model()
						->whereId('>', $operationLast)
						->update(['vatDeclaration' => $eDeclarationBefore]);

					$dataBefore = $this->getData($cerfa, $from, $to, $eFinancialYear);

					$this->enter($takeover, $eFinancialYear, $to);
					$this->assertEquals($dataBefore, $this->getData($cerfa, $from, $to, $eFinancialYear), $label.' : la reprise ne change aucune case');

					// La pièce n'est pas une vente sous la règle hors champ, ni sous celle que le compte propose
					$vatRule = ($name === 'en trois lignes') ? \journal\Operation::VAT_HC : NULL;
					$this->enter([['44571', 'debit', 6.20, 0.0, NULL], ['7011', 'credit', 6.20, 0.0, $vatRule]], $eFinancialYear, $to);
					$this->assertEquals($dataBefore, $this->getData($cerfa, $from, $to, $eFinancialYear), $label.' : ni la taxe en trop, que la structure reporte elle-même');

					$this->assertEquals([0.0, 0.0, 150.00], array_map(fn(string $class) => $this->balanceSince($operationLast, $class), ['4191', '44587', '70']), $label.' : l\'avance est soldée et la vente entière en produit');

					$eDeclaration = $this->saveDeclaration($cerfa, $from, $to, $eFinancialYear, ['0603' => 6.20]);
					$this->assertEquals(6.20, (float)$eDeclaration['data']['0603'], $label.' : la case des excédents');

					$generated = VatLib::generateOperationsFromDeclaration($this->getStructureAccounting(), $eDeclaration);
					$signed = $this->signedByAccount($generated['cOperation']);
					ksort($signed);

					$this->assertEquals(['44567' => 6.20, '44571' => -6.20], $signed, $label.' : lignes de la liquidation');

					VatLib::createOperations($this->getStructureAccounting(), $eDeclaration, $eFinancialYear);
					$this->assertEquals(0.0, $this->balance($eFinancialYear, $from, '44571'), $label.' : le 44571 de la période est soldé');

				}
			}
		}

	}

	/**
	 * La vente omise que la correction d'un cahier de caisse écrit dans la période : sa taxe préremplit la case des
	 * insuffisances. Elle se solde une seule fois, seule, à côté d'une omission passée à la main ou d'une vente de la
	 * période, et à hauteur de la case quand la structure la change. Le formulaire est à l'euro : les centimes d'une case
	 * laissée telle quelle vont à l'arrondi, pas au 44571.
	 */
	public function testCashLedgerSaleIsSettledOnce(): void {

		$getLedger = fn(float $amount, float $tax): array => [
			['531', $amount, 'debit', 0.0, NULL],
			['707', round($amount - $tax, 2), 'credit', 5.5],
			['44571', $tax, 'credit', 5.5, \journal\Operation::VAT_STD_COLLECTED],
		];
		$piece530 = [['707', 5.3, 'debit', 0.0], ['44571', 5.3, 'credit', 5.5]];
		$sale = [['531', 601.8, 'debit', 0.0, NULL], ['707', 501.5, 'credit', 20.0], ['44571', 100.3, 'credit', 20.0, \journal\Operation::VAT_STD_COLLECTED]];

		$cases = [
			// omission passée à la main, case saisie (NULL, la case telle que la comptabilité la remplit), écriture, reste au 44571,
			// correction du cahier (50,00 € à 5,5 % par défaut), vente de la période
			'la case préremplie' => [[], NULL, ['44551' => -2.61, '44571' => 2.61], 0.0],
			'la case à 1,00' => [[], 1.00, ['44551' => -1.00, '44571' => 1.00], 1.61],
			'la case à 0' => [[], 0.0, [], 2.61],
			'la case à 4,00' => [[], 4.00, ['44551' => -4.00, '44571' => 2.61, '658' => 1.39], 0.0],
			'une omission à la main, les deux déclarées' => [self::INSUFFICIENT, 5.22, ['44551' => -5.22, '44571' => 5.22], 0.0],
			'une omission à la main, elle seule pas déclarée' => [self::INSUFFICIENT, NULL, ['44551' => -2.61, '44571' => 2.61], 2.61],
			'une vente de la période' => [[], NULL, ['44551' => -102.91, '44571' => 102.91], 0.0, [50.0, 2.61], $sale],
			'5,21 déclarés 5 à côté d\'une vente de la période' => [[], 5.0, ['44551' => -105.3, '44571' => 105.51, '758' => -0.21], 0.0, [100.0, 5.21], $sale],
			'5,21 déclarés 5' => [[], 5.0, ['44551' => -5.0, '44571' => 5.21, '758' => -0.21], 0.0, [100.0, 5.21]],
			'2,61 déclarés 3' => [[], 3.0, ['44551' => -3.0, '44571' => 2.61, '658' => 0.39], 0.0],
			'2,61 déclarés 2' => [[], 2.0, ['44551' => -2.0, '44571' => 2.0], 0.61],
			'0,42 déclaré 0' => [[], 0.0, ['44571' => 0.42, '758' => -0.42], 0.0, [8.0, 0.42]],
			'0,50 déclaré 0' => [[], 0.0, [], 0.5, [9.5, 0.5]],
			'0,50 déclaré 1' => [[], 1.0, ['44551' => -1.0, '44571' => 0.5, '658' => 0.5], 0.0, [9.5, 0.5]],
			// La case est l'arrondi du total, pas le total des arrondis
			'5,30 et 5,30 à la main, déclarés 11' => [$piece530, 11.0, ['44551' => -11.0, '44571' => 10.6, '658' => 0.4], 0.0, [101.7, 5.3]],
			'5,30 et 5,30 à la main, déclarés 10' => [$piece530, 10.0, ['44551' => -10.0, '44571' => 10.0], 0.6, [101.7, 5.3]],
		];

		foreach([\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL] as $accountingType) {

			foreach([Declaration::CA3, Declaration::CA12, Declaration::CA12A] as $cerfa) {

				foreach($cases as $case => $scene) {

					[$piece, $declared, $expected, $remaining] = $scene;

					$this->tearDown();
					$this->setUp();

					$this->assertLiquidation($accountingType, $cerfa, '0602', $piece, $expected, declared: $declared, ledger: $getLedger(...($scene[4] ?? [50.0, 2.61])), sale: $scene[5] ?? [], remaining: $remaining, case: $case);

				}

			}

		}

	}

	/** Une régularisation passée à la main se solde en entier quand la case en est l'arrondi à l'euro, dans les deux sens. */
	public function testRoundedRegularizationIsSettledWhole(): void {

		$cases = [
			['0602', 'credit', 2.3, 2.0, ['44551' => -2.0, '44571' => 2.3, '758' => -0.3]],
			['0603', 'debit', 2.3, 2.0, ['44567' => 2.0, '44571' => -2.3, '658' => 0.3]],
			['0603', 'debit', 2.5, 3.0, ['44567' => 3.0, '44571' => -2.5, '758' => -0.5]],
			['0603', 'debit', 0.3, 0.0, ['44571' => -0.3, '658' => 0.3]],
		];

		foreach([\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL] as $accountingType) {

			foreach([Declaration::CA3, Declaration::CA12, Declaration::CA12A] as $cerfa) {

				foreach($cases as [$field, $type, $tax, $declared, $expected]) {

					$this->tearDown();
					$this->setUp();

					$piece = [['707', $tax, ($type === 'credit') ? 'debit' : 'credit', 0.0], ['44571', $tax, $type, 5.5]];

					$this->assertLiquidation($accountingType, $cerfa, $field, $piece, $expected, declared: $declared, case: $tax.' déclarés '.$declared);

				}

			}

		}

	}

	/**
	 * Une omission de 20,00 € et un excédent de 12,00 € dans la même période, l'omission passée à la main ou par la
	 * correction d'un cahier : chacun se solde par sa case. Celle qui est oubliée laisse sa taxe au 44571, au lieu de se
	 * compenser avec l'autre et de passer en charge ou en produit.
	 */
	public function testOppositeRegularizationsAreSettledApart(): void {

		$excess = [['44571', 12.0, 'debit', 20.0], ['707', 12.0, 'credit', 0.0]];
		$insufficients = [
			'à la main' => [[['707', 20.0, 'debit', 0.0], ['44571', 20.0, 'credit', 20.0]], []],
			'par un cahier' => [[], [['531', 120.0, 'debit', 0.0, NULL], ['707', 100.0, 'credit', 20.0], ['44571', 20.0, 'credit', 20.0, \journal\Operation::VAT_STD_COLLECTED]]],
		];

		$cases = [
			// case des insuffisances, case des excédents, écriture, reste au 44571
			'les deux déclarés' => [20.0, 12.0, ['44551' => -8.0, '44571' => 8.0], 0.0],
			'l\'excédent oublié' => [20.0, 0.0, ['44551' => -20.0, '44571' => 20.0], -12.0],
			'l\'omission oubliée' => [0.0, 12.0, ['44567' => 12.0, '44571' => -12.0], 20.0],
			'aucun déclaré' => [0.0, 0.0, [], 8.0],
		];

		foreach([\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL] as $accountingType) {

			foreach([Declaration::CA3, Declaration::CA12, Declaration::CA12A] as $cerfa) {

				foreach($insufficients as $origin => [$piece, $ledger]) {

					foreach($cases as $case => [$insufficientDeclared, $excessDeclared, $expected, $remaining]) {

						$this->tearDown();
						$this->setUp();

						$this->assertLiquidation($accountingType, $cerfa, '0602', $piece, $expected, declared: $insufficientDeclared, ledger: $ledger, remaining: $remaining, case: 'omission '.$origin.', '.$case, others: [$excess], excessDeclared: $excessDeclared);

					}

				}

			}

		}

	}

	/**
	 * Plusieurs pièces sur la même ligne : la case est l'arrondi de leur total. Une pièce fausse annulée par son inverse, puis repassée au
	 * bon montant, se solde au montant juste, et un net déclaré sur une seule case solde les deux sens. Sans rien laisser au 44571.
	 */
	public function testPiecesOfTheSamePeriodAreSettledTogether(): void {

		$insufficient = fn(float $tax): array => [['707', $tax, 'debit', 0.0], ['44571', $tax, 'credit', 20.0]];
		$excess = fn(float $tax): array => [['44571', $tax, 'debit', 20.0], ['707', $tax, 'credit', 0.0]];

		$cases = [
			// pièces, case des insuffisances, case des excédents, écriture, reste au 44571
			'pièce de 20,00 annulée, puis 5,80, déclarés 6' => [[$insufficient(20.0), $excess(20.0), $insufficient(5.8)], 6.0, 0.0, ['44551' => -6.0, '44571' => 5.8, '658' => 0.2], 0.0],
			'pièce de 20,00 annulée, puis 5,20, déclarés 5' => [[$insufficient(20.0), $excess(20.0), $insufficient(5.2)], 5.0, 0.0, ['44551' => -5.0, '44571' => 5.2, '758' => -0.2], 0.0],
			'pièce de 20,00 annulée, rien de déclaré' => [[$insufficient(20.0), $excess(20.0)], 0.0, 0.0, [], 0.0],
			'pièce de 20,00 annulée, encore déclarée' => [[$insufficient(20.0), $excess(20.0)], 20.0, 0.0, ['44551' => -20.0, '44571' => 20.0], -20.0],
			'20,90 et 12,30, le net déclaré 9' => [[$insufficient(20.9), $excess(12.3)], 9.0, 0.0, ['44551' => -9.0, '44571' => 8.6, '658' => 0.4], 0.0],
			'12,30 et 20,90, le net déclaré 9' => [[$insufficient(12.3), $excess(20.9)], 0.0, 9.0, ['44567' => 9.0, '44571' => -8.6, '758' => -0.4], 0.0],
			'deux excédents de 5,30, déclarés 11' => [[$excess(5.3), $excess(5.3)], 0.0, 11.0, ['44567' => 11.0, '44571' => -10.6, '758' => -0.4], 0.0],
			'deux excédents de 5,30, déclarés 10' => [[$excess(5.3), $excess(5.3)], 0.0, 10.0, ['44567' => 10.0, '44571' => -10.0], -0.6],
			// L'arrondi des deux côtés n'est pas celui de leur écart, 8,60 : chaque case solde le sien
			'20,30 et 11,70, déclarés 20 et 12' => [[$insufficient(20.3), $excess(11.7)], 20.0, 12.0, ['44551' => -8.0, '44571' => 8.6, '758' => -0.6], 0.0],
			'20,30 et 12,00, l\'excédent oublié' => [[$insufficient(20.3), $excess(12.0)], 20.0, 0.0, ['44551' => -20.0, '44571' => 20.3, '758' => -0.3], -12.0],
			'20,00 et 12,30, l\'omission oubliée' => [[$insufficient(20.0), $excess(12.3)], 0.0, 12.0, ['44567' => 12.0, '44571' => -12.3, '658' => 0.3], 20.0],
			// Les deux cases sont fausses, leur écart est juste : la taxe due l'est aussi
			'12,69 et 11,86, déclarés 8 et 7' => [[$insufficient(12.69), $excess(11.86)], 8.0, 7.0, ['44551' => -1.0, '44571' => 0.83, '658' => 0.17], 0.0],
			'8,00 et 7,00, déclarés 13 et 12' => [[$insufficient(8.0), $excess(7.0)], 13.0, 12.0, ['44551' => -1.0, '44571' => 1.0], 0.0],
			// 0,50 compte pour 1 dans les deux sens
			'20,40 et 4,90, le net de 15,50 déclaré 16' => [[$insufficient(20.4), $excess(4.9)], 16.0, 0.0, ['44551' => -16.0, '44571' => 15.5, '658' => 0.5], 0.0],
			'deux excédents de 6,25, déclarés 13' => [[$excess(6.25), $excess(6.25)], 0.0, 13.0, ['44567' => 13.0, '44571' => -12.5, '758' => -0.5], 0.0],
			'5,21 et 4,79, rien de déclaré' => [[$insufficient(5.21), $excess(4.79)], 0.0, 0.0, ['44571' => 0.42, '758' => -0.42], 0.0],
		];

		foreach([\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL] as $accountingType) {

			foreach([Declaration::CA3, Declaration::CA12, Declaration::CA12A] as $cerfa) {

				foreach($cases as $case => [$pieces, $insufficientDeclared, $excessDeclared, $expected, $remaining]) {

					$this->tearDown();
					$this->setUp();

					$this->assertLiquidation($accountingType, $cerfa, '0602', array_pop($pieces), $expected, declared: $insufficientDeclared, remaining: $remaining, case: $case, others: $pieces, excessDeclared: $excessDeclared);

				}

			}

		}

	}

	/** Une case vidée à la main, que l'enregistrement garde en chaîne vide, se liquide comme une case à zéro. */
	public function testAnEmptiedBoxDeclaresNothing(): void {

		$fields = [
			Declaration::CA3 => ['0602', '0603', '0703', '0702', '0059', '8002', '8003', '8901'],
			Declaration::CA12 => ['0602', '0603', '0703', '0702', '0059', '0018', '8002', '8003', '8901'],
			Declaration::CA12A => ['0602', '0603', '0703', '0702', '0059', '0018', '8002', '8003', '8901'],
		];

		foreach([\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL] as $accountingType) {

			foreach($fields as $cerfa => $emptied) {

				$this->tearDown();
				$this->setUp();

				if($this->requireFinancialYear() === FALSE) {
					return;
				}

				$eFinancialYear = $this->getFinancialYearWithVat($accountingType);
				$to = $eFinancialYear['endDate'];
				$from = ($cerfa === Declaration::CA3) ? substr($to, 0, 8).'01' : $eFinancialYear['startDate'];

				$this->insertPiece([['531', 601.8, 'debit', 0.0, NULL], ['707', 501.5, 'credit', 20.0], ['44571', 100.3, 'credit', 20.0, \journal\Operation::VAT_STD_COLLECTED]], $eFinancialYear, $to, \journal\JournalSetting::HASH_LETTER_IMPORT_SELLING);
				$this->insertPiece(self::INSUFFICIENT, $eFinancialYear, $to);

				$eDeclaration = $this->saveDeclaration($cerfa, $from, $to, $eFinancialYear, array_fill_keys($emptied, 0.0));

				$generate = function(string $field, float|string $value) use($eDeclaration): array {
					$eDeclarationChanged = clone $eDeclaration;
					$eDeclarationChanged['data'] = [$field => $value] + $eDeclaration['data'];
					return [$eDeclarationChanged, VatLib::generateOperationsFromDeclaration($this->getStructureAccounting(), $eDeclarationChanged)];
				};

				foreach($emptied as $field) {

					$expected = $this->signedByAccount($generate($field, 0.0)[1]['cOperation']);
					$this->assertEquals(100.3, $expected['44571'] ?? NULL, $cerfa.' '.$accountingType.' : la case '.$field.' à zéro, la vente seule est soldée');
					$this->assertEquals($expected, $this->signedByAccount($generate($field, '')[1]['cOperation']), $cerfa.' '.$accountingType.' : la case '.$field.' vidée');

				}

				// Le total à payer, que l'écran des écritures proposées cite
				[$eDeclarationEmptied, $generated] = $generate('9992', '');
				$panel = new VatUi()->showSuggestedOperations($this->getStructureAccounting(), $eFinancialYear, $eDeclarationEmptied, $generated['cOperation'], $generated['cerfaCalculated'], $generated['cerfaDeclared'], $eFinancialYear);
				$this->assertTrue(str_contains($panel->body, 'case 9992'), $cerfa.' '.$accountingType.' : l\'écran s\'ouvre, le total à payer vidé');

			}

		}

	}

	/**
	 * Une case oubliée se rattrape sur la déclaration suivante : l'écriture inverse de la pièce, puis la pièce, passées dans
	 * la période en cours. La case solde la seconde, et le 44571 revient à zéro sur les deux mois.
	 */
	public function testAForgottenCaseIsSettledOnTheNextDeclaration(): void {

		$cases = [
			// case, taxe de la pièce, montant déclaré, ce que la case oubliée laisse au 44571, écriture
			['0602', 12.0, 12.0, 12.0, ['44551' => -12.0, '44571' => 12.0]],
			['0603', 12.0, 12.0, -12.0, ['44567' => 12.0, '44571' => -12.0]],
			['0603', 12.8, 13.0, -12.8, ['44567' => 13.0, '44571' => -12.8, '758' => -0.2]],
		];

		foreach([\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL] as $accountingType) {

			foreach($cases as [$field, $tax, $declared, $forgotten, $expected]) {

				$credit = [['707', $tax, 'debit', 0.0], ['44571', $tax, 'credit', 20.0]];
				$debit = [['44571', $tax, 'debit', 20.0], ['707', $tax, 'credit', 0.0]];
				[$piece, $inverse] = ($field === '0602') ? [$credit, $debit] : [$debit, $credit];

				$this->tearDown();
				$this->setUp();

				if($this->requireFinancialYear() === FALSE) {
					return;
				}

				$eFinancialYear = $this->getFinancialYearWithVat($accountingType);
				$label = $field.' '.$tax.' '.$accountingType;

				$to = $eFinancialYear['endDate'];
				$from = substr($to, 0, 8).'01';
				$toBefore = date('Y-m-d', strtotime($from.' - 1 DAY'));
				$fromBefore = substr($toBefore, 0, 8).'01';

				$this->assertEquals(0.0, $this->balance($eFinancialYear, $fromBefore, '44571'), $label.' : décor, rien au 44571');

				$this->insertPiece($piece, $eFinancialYear, $toBefore);
				$eDeclarationBefore = $this->saveDeclaration(Declaration::CA3, $fromBefore, $toBefore, $eFinancialYear, [$field => 0.0]);
				VatLib::createOperations($this->getStructureAccounting(), $eDeclarationBefore, $eFinancialYear);

				$this->assertEquals($forgotten, $this->balance($eFinancialYear, $fromBefore, '44571'), $label.' : la case oubliée laisse sa taxe au 44571');

				$this->insertPiece($inverse, $eFinancialYear, $to);
				$this->insertPiece($piece, $eFinancialYear, $to);

				$eDeclaration = $this->saveDeclaration(Declaration::CA3, $from, $to, $eFinancialYear, [$field => $declared]);
				$signed = $this->signedByAccount(VatLib::generateOperationsFromDeclaration($this->getStructureAccounting(), $eDeclaration)['cOperation']);
				ksort($signed);
				ksort($expected);

				$this->assertEquals($expected, $signed, $label.' : la case solde la pièce passée dans sa période');

				VatLib::createOperations($this->getStructureAccounting(), $eDeclaration, $eFinancialYear);

				$this->assertEquals(0.0, $this->balance($eFinancialYear, $fromBefore, '44571'), $label.' : le 44571 revient à zéro');

			}

		}

	}

	/**
	 * @param array<string, float> $expected Les lignes attendues, compte => montant signé (débit +, crédit -).
	 * @param ?float $declared Le montant saisi dans la case, NULL pour la laisser telle que la comptabilité la remplit
	 * @param array $ledger La correction d'un cahier de caisse passée dans la même période
	 * @param array $sale Une vente de la même période
	 * @param float $remaining Ce que la liquidation laisse au 44571 de la période
	 * @param array $others D'autres pièces de la période, et le montant saisi dans la case des excédents
	 */
	private function assertLiquidation(string $accountingType, string $cerfa, string $field, array $piece, array $expected, bool $isSettled = TRUE, ?float $declared = 2.61, array $ledger = [], array $sale = [], float $remaining = 0.0, string $case = '', array $others = [], float $excessDeclared = 0.0): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eFinancialYear = $this->getFinancialYearWithVat($accountingType);
		$label = $cerfa.' '.$field.' '.$accountingType.($piece === [] ? ' sans pièce' : ' avec sa pièce').($case === '' ? '' : ', '.$case);

		[$from, $to] = match($cerfa) {
			Declaration::CA3 => [substr($eFinancialYear['endDate'], 0, 8).'01', $eFinancialYear['endDate']],
			Declaration::CA12, Declaration::CA12A => [$eFinancialYear['startDate'], $eFinancialYear['endDate']],
		};

		$nonTaxableBefore = $this->getNonTaxable($cerfa, $from, $to, $eFinancialYear);

		if($piece !== []) {
			$this->insertPiece($piece, $eFinancialYear, $to);
		}

		foreach($others as $other) {
			$this->insertPiece($other, $eFinancialYear, $to);
		}

		if($ledger !== []) {
			$this->insertPiece($ledger, $eFinancialYear, $to, \journal\JournalSetting::HASH_LETTER_CASH_LEDGER);
		}

		if($sale !== []) {
			$this->insertPiece($sale, $eFinancialYear, $to, \journal\JournalSetting::HASH_LETTER_IMPORT_SELLING);
		}

		// Le produit de la pièce corrige une vente déjà déclarée : il n'entre ni en E2 ni en F8 (ligne 02 du 3517-AGR)
		$this->assertEquals($nonTaxableBefore, $this->getNonTaxable($cerfa, $from, $to, $eFinancialYear), $label.' : opérations non imposables inchangées');

		$eDeclaration = $this->saveDeclaration($cerfa, $from, $to, $eFinancialYear, (($declared === NULL) ? [] : [$field => $declared]) + (($others === []) ? [] : ['0603' => $excessDeclared]));

		$generated = VatLib::generateOperationsFromDeclaration($this->getStructureAccounting(), $eDeclaration);

		$signed = $this->signedByAccount($generated['cOperation']);
		ksort($signed);
		ksort($expected);

		$this->assertEquals($expected, $signed, $label.' : lignes de la liquidation');
		$this->assertEquals(0.0, VatLib::getOperationsBalance($generated['cOperation']), $label.' : écriture équilibrée');

		// L'écriture passe réellement, là où l'excédent était refusé (Vat::createOperations.unbalanced)
		VatLib::createOperations($this->getStructureAccounting(), $eDeclaration, $eFinancialYear);

		if($isSettled) {
			$this->assertEquals($remaining, $this->balance($eFinancialYear, $from, '44571'), $label.' : le reste au 44571 de la période');
		}

	}

	/** L'exercice du décor, assujetti et tenu par mois. */
	private function getFinancialYearWithVat(string $accountingType): \financialYear\FinancialYear {

		\structure\Structure::getConnected()->conf()['hasVat'] = TRUE;
		$this->setAdminOnline();

		$eFinancialYear = $this->getFinancialYear();

		// Écrit sans FinancialYearLib::update() : le test veut exactement ce régime, que l'écran de l'exercice demanderait
		// par étapes, et la transaction de setUp() l'efface
		\financialYear\FinancialYear::model()->update($eFinancialYear, ['accountingMode' => \financialYear\FinancialYear::ACCOUNTING, 'accountingType' => $accountingType, 'vatSystem' => 'reel-normal', 'vatFrequency' => 'monthly']);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		return $eFinancialYear;

	}

	/**
	 * Une vente exonérée reste du chiffre d'affaires : la forme de la pièce (70 contre 4457, et rien d'autre) ne prend
	 * pas une vente, qui passe toujours contre un client, une banque ou une caisse.
	 */
	public function testExemptSaleStaysNonTaxable(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		\structure\Structure::getConnected()->conf()['hasVat'] = TRUE;
		$this->setAdminOnline();

		$eFinancialYear = $this->getFinancialYear();
		$from = substr($eFinancialYear['endDate'], 0, 8).'01';
		$to = $eFinancialYear['endDate'];

		$before = $this->getNonTaxable(Declaration::CA3, $from, $to, $eFinancialYear);
		$this->insertPiece([['411', 10.0, 'debit', 0.0, NULL], ['707', 10.0, 'credit', 0.0, \journal\Operation::VAT_0]], $eFinancialYear, $to);

		$this->assertEquals(round($before['0033'] - $before['0039'] + 10.0, 2), round(($after = $this->getNonTaxable(Declaration::CA3, $from, $to, $eFinancialYear))['0033'] - $after['0039'], 2), 'la vente exonérée entre en E2');

	}

	/**
	 * Une vente de 100,00 € à 5,5 %, son acompte de 50,00 € et sa finale qui le reprend, dans la période d'une pièce de
	 * régularisation. La pièce sort de la ligne du taux, dans les deux sens, et la déclaration y garde la vente :
	 * 100,00 ÷ 1,055 = 94,79 € de base et 5,21 € de taxe. Aucune pièce de la vente n'est prise pour une régularisation, ni
	 * une reprise saisie à la main dont le 4457 n'a pas de vente liée : elle a un 4191 et un 44587. À l'engagement sur les
	 * encaissements, la base se déduit de la taxe basculée (`VatAccrualDeclarationTest`), à un centime de taxe près.
	 */
	public function testDepositTakeoverBesideRegularization(): void {

		$pieces = [
			'omission' => [['701', 2.61, 'debit', 5.5], ['44571', 2.61, 'credit', 5.5]],
			'excédent' => [['44571', 2.61, 'debit', 5.5], ['701', 2.61, 'credit', 5.5]],
		];

		$configuration = \structure\Structure::getConnected()->conf();
		['hasVat' => $hasVatBefore, 'vatChargeability' => $vatChargeabilityBefore] = $configuration;

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($pieces) {

			$keepings = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) ? [
				[\financialYear\FinancialYear::CASH, \structure\Configuration::CASH],
			] : [
				[\financialYear\FinancialYear::ACCRUAL, \structure\Configuration::DEBIT],
				[\financialYear\FinancialYear::ACCRUAL, \structure\Configuration::CASH],
				[\financialYear\FinancialYear::CASH, \structure\Configuration::CASH],
			];

			foreach($keepings as [$accountingType, $vatChargeability]) {

				foreach($pieces as $name => $piece) {

					$this->tearDown();
					$this->setUp();

					if($this->requireFinancialYear() === FALSE) {
						return;
					}

					$label = implode(' ', [$accountingMode, $hasVat ? 'assujettie' : 'non assujettie', $accountingType, $vatChargeability, $name]);

					$this->setAdminOnline();
					$this->setAccountingMode($accountingMode);
					$this->setAccountingType($accountingType);
					$this->setHasVat($hasVat);
					$this->setVatChargeability($vatChargeability);

					$today = \Clock::date();
					$search = VatLib::getSearchForPeriod(substr($today, 0, 7).'-01', date('Y-m-t', strtotime($today)));
					$operationLast = (int)\journal\Operation::model()->getValue(new \Sql('MAX(id)', 'int'));

					$salesBefore = $this->getSaleAtRate($search);

					$this->playDepositTakeover($hasVat);

					$eFinancialYear = $this->getFinancialYear();
					$hash = $this->insertPiece($piece, $eFinancialYear, $today);

					$sales = $this->getSaleAtRate($search);
					$base = round($sales['amount'] - $salesBefore['amount'], 2);
					$isDeduced = ($accountingType === \financialYear\FinancialYear::ACCRUAL and $vatChargeability === \structure\Configuration::CASH);

					if($hasVat === FALSE) {
						$this->assertEquals(0.0, $base, $label.' : aucune base taxée');
					} else if($isDeduced) {
						$this->assertTrue(abs($base - 94.79) <= 0.18, $label.' : base à 5,5 %, '.$base.' pour 94,79');
					} else {
						$this->assertEquals(94.79, $base, $label.' : base à 5,5 %');
					}

					if($hasVat) {
						$this->assertEquals(5.21, round($sales['collected'] - $salesBefore['collected'], 2), $label.' : taxe de la vente au 44571');
					}

					$this->insertPiece([
						['4191', 50.00, 'debit', 5.5],
						['44587', 2.61, 'credit', 0.0, NULL],
						['701', 50.00, 'credit', 5.5],
						['44571', 2.61, 'debit', 5.5],
					], $eFinancialYear, $today);

					$hashes = \journal\Operation::model()
						->whereId('>', $operationLast)
						->where(VatLib::getRegularizationPieceSql())
						->getColumn('hash');

					$this->assertEquals([$hash], array_values(array_unique($hashes)), $label.' : seule la pièce de régularisation en est une');

				}

			}

		});

		// La transaction annulée, la structure connectée garde en mémoire la configuration du dernier cas
		$configuration['hasVat'] = $hasVatBefore;
		$configuration['vatChargeability'] = $vatChargeabilityBefore;

	}

	/** L'assujettissement de la structure, écrit en base et relu par la structure connectée, qui le mémoïse. */
	private function setHasVat(bool $hasVat): void {

		// Sans build() : le décor pose un booléen déjà typé, il n'y a ni saisie ni borne à valider
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;

	}

	/** L'acompte de 50,00 € d'une vente de 100,00 € à 5,5 %, sa finale et son solde, réglés par virement et importés. */
	private function playDepositTakeover(bool $hasVat): void {

		$eSale = $this->createSaleWithItems([[100.00, $hasVat ? 5.5 : 0.0]], ['hasVat' => $hasVat], withPayment: FALSE);

		$ePaymentDeposit = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 50.00, $this->getMethodTransfer());
		$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePaymentDeposit));
		$this->reconcile($eInvoiceDeposit, $ePaymentDeposit);

		$eInvoiceFinal = $this->createInvoice($eSale);
		$this->reconcile($eInvoiceFinal, $this->createPayment($eInvoiceFinal, 50.00, $this->getMethodTransfer()));

		$operationLast = (int)\journal\Operation::model()->getValue(new \Sql('MAX(id)', 'int'));

		\preaccounting\ImportLib::do($this->getStructureAccounting(), 'invoice', substr(\Clock::date(), 0, 7).'-01', new \cash\Register(), \invoicing\Invoicing::OUT);

		$accountLabels = \journal\Operation::model()->whereId('>', $operationLast)->getColumn('accountLabel');

		foreach($hasVat ? ['4191', '44587'] : ['4191'] as $class) {
			$this->assertTrue(array_any($accountLabels, fn(string $accountLabel) => str_starts_with($accountLabel, $class)), 'décor : l\'acompte et sa reprise écrivent au '.$class);
		}

	}

	private function reconcile(\selling\Invoice $eInvoice, \payment\Payment $ePayment): void {

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 50.00, 'Virement du décor FEC'),
			'source' => \bank\Reconciliation::INVOICE,
			'payment' => \payment\PaymentTransactionLib::getAll($eInvoice, \payment\Payment::getSelection() + ['invoice' => \selling\Invoice::getSelection()])->find(fn(\payment\Payment $e) => $e->is($ePayment), limit: 1, default: new \payment\Payment()),
			'invoice' => \selling\InvoiceLib::getById($eInvoice['id']),
			'amount' => 50.00,
		]));

	}

	/** @return array{amount: float, collected: float} La base et la taxe collectée à 5,5 % que lit le contrôle de la déclaration */
	private function getSaleAtRate(\Search $search): array {

		$check = VatLib::getForCheck($this->getStructureAccounting(), $search);

		return [
			'amount' => (float)($check['sales']['5.5']['amount'] ?? 0.0),
			'collected' => (float)($check['taxes'][\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT]['5.5']['amount'] ?? 0.0),
		];

	}

	/** @return array{0033: float, 0039: float} */
	private function getNonTaxable(string $cerfa, string $from, string $to, \financialYear\FinancialYear $eFinancialYear): array {

		$data = $this->getData($cerfa, $from, $to, $eFinancialYear);

		return ['0033' => (float)($data['0033'] ?? 0.0), '0039' => (float)($data['0039'] ?? 0.0)];

	}

	/** Les cases que la comptabilité de la période remplit. */
	private function getData(string $cerfa, string $from, string $to, \financialYear\FinancialYear $eFinancialYear): array {

		$class = CerfaLib::resolve($cerfa, (int)substr($from, 0, 4));
		$context = VatLib::getContext($this->getStructureAccounting(), $eFinancialYear, VatLib::getSearchForPeriod($from, $to), 2);
		$context['refundMinimum'] = 0;

		return $class::compute($context, [], 2);

	}

	/** Une pièce enregistrée par « Enregistrer une écriture », une ligne par `[compte, sens, montant, taux, règle de TVA]`. */
	private function enter(array $lines, \financialYear\FinancialYear $eFinancialYear, string $date): void {

		$input = ['financialYear' => $eFinancialYear['id']];

		foreach($lines as $index => [$class, $type, $amount, $vatRate, $vatRule]) {

			$input['date'][$index] = $date;
			$input['accountNumber'][$index] = $class;
			$input['accountLabel'][$index] = \account\AccountLabelLib::pad($class);
			$input['description'][$index] = 'Réparation';
			$input['document'][$index] = 'REPARATION';
			$input['type'][$index] = $type;
			$input['amount'][$index] = $amount;
			$input['vatRate'][$index] = $vatRate;
			$input['vatValue'][$index] = 0.0;

			// Sans règle choisie, le formulaire laisse celle du compte
			if($vatRule !== NULL) {
				$input['vatRule'][$index] = $vatRule;
			}

		}

		\journal\OperationCreateLib::create($this->getStructureAccounting(), $input);

	}

	/** Le solde, au crédit, de ce que le cas a écrit sous un compte. */
	private function balanceSince(int $operationLast, string $class): float {

		return round((float)\journal\Operation::model()
			->whereId('>', $operationLast)
			->whereAccountLabel('LIKE', $class.'%')
			->getValue(new \Sql('SUM(IF(type = "credit", amount, -amount))', 'float')), 2);

	}

	private function signedByAccount(\Collection $cOperation): array {

		$signed = [];

		foreach($cOperation as $eOperation) {
			$account = $eOperation['accountNumber'];
			$signed[$account] = round(($signed[$account] ?? 0.0) + ($eOperation['type'] === \journal\Operation::DEBIT ? $eOperation['amount'] : -$eOperation['amount']), 2);
		}

		return $signed;

	}

	private function saveDeclaration(string $cerfa, string $from, string $to, \financialYear\FinancialYear $eFinancialYear, array $input): Declaration {

		$class = CerfaLib::resolve($cerfa, (int)substr($from, 0, 4));
		$search = VatLib::getSearchForPeriod($from, $to);
		$context = VatLib::getContext($this->getStructureAccounting(), $eFinancialYear, $search, 2);
		$context['refundMinimum'] = 0;
		$data = $class::compute($context, $input, 2);

		$eDeclaration = new Declaration([
			'from' => $from, 'to' => $to, 'limit' => $to, 'status' => Declaration::DRAFT, 'cerfa' => $cerfa, 'cerfaYear' => (int)substr($from, 0, 4),
			'data' => $data, 'collectedData' => $data, 'financialYear' => $eFinancialYear, 'refundEvent' => NULL, 'expertMode' => FALSE,
			'createdBy' => $this->getUser(), 'updatedBy' => $this->getUser(),
		]);
		Declaration::model()->insert($eDeclaration);

		DeclarationLib::attachOperations($eDeclaration);
		$eDeclaration['status'] = Declaration::DECLARED;
		$eDeclaration['declaredAt'] = $to.' 12:00:00';
		$eDeclaration['accountedWithOperations'] = FALSE;
		$eDeclaration['liquidatedByClosing'] = FALSE;
		$eDeclaration['accountedAt'] = NULL;
		Declaration::model()->update($eDeclaration, ['status' => Declaration::DECLARED, 'declaredAt' => $eDeclaration['declaredAt']]);

		return $eDeclaration;

	}

	private function getUser(): \user\User {
		return \user\User::model()->select(['id'])->whereId(\structure\Member::model()->select('user')->whereStructure($this->eStructure)->getValue('user'))->get();
	}

	private function balance(\financialYear\FinancialYear $eFinancialYear, string $from, string $class): float {

		return round((float)\journal\Operation::model()
			->whereFinancialYear($eFinancialYear)
			->whereDate('>=', $from)
			->whereAccountLabel('LIKE', $class.'%')
			->getValue(new \Sql('SUM(IF(type = "credit", amount, -amount))', 'float')), 2);

	}

	private function insertPiece(array $lines, \financialYear\FinancialYear $eFinancialYear, string $date, string $letter = \journal\JournalSetting::HASH_LETTER_WRITE): string {

		$hash = \journal\OperationLib::generateHash($letter);
		$eOperationSale = new \journal\Operation();

		foreach($lines as $line) {
			[$class, $amount, $type, $vatRate] = $line;
			$eOperation = new \journal\Operation([
				'financialYear' => $eFinancialYear, 'accountNumber' => $class, 'accountLabel' => \account\AccountLabelLib::pad($class),
				'date' => $date, 'occurredAt' => $date, 'description' => 'Régularisation', 'document' => 'REGUL', 'documentDate' => $date,
				'amount' => $amount, 'type' => $type, 'vatRate' => $vatRate,
				// La ligne du 4457 sans règle, comme un import peut la laisser : la lecture de la pièce ne dépend pas de la règle
				'vatRule' => array_key_exists(4, $line) ? $line[4] : (str_starts_with($class, '4457') ? NULL : \journal\Operation::VAT_STD_COLLECTED),
				// Une vente et la correction d'un cahier rattachent la taxe, une régularisation passée à la main la laisse seule
				'vatAccountNumber' => NULL, 'operation' => str_starts_with($class, '4457') ? $eOperationSale : new \journal\Operation(),
				'hash' => $hash, 'createdBy' => $this->getUser(),
			]);
			\journal\Operation::model()->insert($eOperation);

			if($letter !== \journal\JournalSetting::HASH_LETTER_WRITE and str_starts_with($class, '70')) {
				$eOperationSale = $eOperation;
			}
		}

		return $hash;

	}

}
?>
