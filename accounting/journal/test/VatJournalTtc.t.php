<?php
namespace journal;

require_once __DIR__.'/VatJournalFixture.php';

/**
 * Le TTC d'une ligne du journal de TVA est ce que la pièce a payé : le hors taxe d'un achat autoliquidé, que le fournisseur
 * a facturé sans taxe, et le prix entier d'un achat dont la taxe n'est déduite qu'en partie. Partout ailleurs, le hors taxe
 * plus la TVA. Le taux calculé et son écart n'en dépendent pas.
 *
 * Les attendus sont posés à la main : 113,50 € à 20 % font 22,70 € de taxe et 136,20 € payés, dont 80 % déduits, 18,16 €.
 * Chaque pièce est équilibrée, sauf celle qui n'a pas de charge à montrer.
 *
 * La page du livre-journal est jouée, et ses lignes et totaux relus tels qu'elle les prépare. L'onglet de la déclaration est
 * lu par les méthodes que sa page appelle, sans la jouer.
 *
 * Décor : F5, exercice 2026 vidé de ses écritures.
 *
 * Lancement : dev/test package=journal file=VatJournalTtc
 */
class VatJournalTtcTest extends \account\AccountingTest {

	use VatJournalFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	/** Un achat autoliquidé : la règle quand il est saisi, le seul compte quand un import ne l'a pas posée. */
	public function testASelfAssessedPurchaseIsWorthItsBase(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $this->pose($accountingMode, $hasVat);

			$auto = Operation::VAT_AUTO_LIQUIDATION;

			$this->createPiece('SAISI', [['6011', 100.00, 20.0, NULL, $auto], ['44566', 20.00, 0, 0, $auto], ['4452', -20.00, 0, 0, $auto], ['401', -100.00]]);
			$this->createPiece('IMPORTE', [['6011', 400.00, 20.0], ['445662', 80.00, 0, 0], ['4452', -80.00, 0, 0], ['401', -400.00]]);
			$this->createPiece('REGLE-ORIGINE', [['6011', 200.00, 20.0, NULL, $auto], ['44566', 40.00, 0, 0], ['4452', -40.00, 0, 0], ['401', -200.00]]);
			$this->createPiece('ORDINAIRE', [['6011', 50.00, 20.0], ['44566', 10.00, 0, 0], ['401', -60.00]]);

			$this->assertJournal($hasVat, 'buy', [
				['SAISI', 100.00, 100.00, 20.00, 20.0, FALSE, 'autoliquidée'],
				['REGLE-ORIGINE', 200.00, 200.00, 40.00, 20.0, FALSE, 'autoliquidée'],
				['ORDINAIRE', 60.00, 50.00, 10.00, 20.0, FALSE, NULL],
				['IMPORTE', 400.00, 400.00, 80.00, 20.0, FALSE, 'autoliquidée'],
			], $label);

			// La taxe due reste au 4452, que ni l'onglet des achats ni celui des ventes ne lit
			$this->assertJournal($hasVat, 'sell', [], $label);

		});

	}

	/** Une taxe déduite en partie : le reste que la pièce a payé entre dans le TTC, sans changer le taux ni son écart. */
	public function testAPartlyDeductedPurchaseIsWorthItsPrice(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $this->pose($accountingMode, $hasVat);

			$this->createPiece('PARTIE', [['60614', 113.50, 20.0], ['44566', 18.16, 0, 0], ['60614', 4.54], ['401', -136.20]]);
			$this->createPiece('IMMOBILISATION', [['2154', 1000.00, 20.0], ['44562', 160.00, 0, 0], ['2154', 40.00], ['404', -1200.00]]);
			$this->createPiece('DEUX-TAUX', [['60614', 100.00, 20.0], ['44566', 20.00, 0, 0], ['60614', 100.00, 5.5], ['44566', 4.40, 0, 2], ['60614', 1.10], ['401', -225.50]]);
			// 0,80 et 1,60 manquent ; la charge les réunit
			$this->createPiece('DEUX-RESTES', [['60614', 20.00, 20.0], ['44566', 3.20, 0, 0], ['60614', 40.00, 20.0], ['44566', 6.40, 0, 2], ['60614', 2.40], ['401', -72.00]]);
			// Le prix payé, 55,83 €, et non les 55,82 € de la base au taux : chaque ligne arrondit au centime
			$this->createPiece('CENTIME', [['60614', 46.52, 20.0], ['44566', 7.44, 0, 0], ['60614', 1.87], ['401', -55.83]]);
			// Le centime d'arrondi de la première ligne ne prend rien au reste de la seconde
			$this->createPiece('A-COTE-D-UN-ARRONDI', [['60614', 8.99, 5.5], ['44566', 0.48, 0, 0], ['60614', 46.52, 20.0], ['44566', 7.44, 0, 2], ['60614', 1.87], ['401', -65.30]]);
			// Le reste a un centime de moins que les 1,86 € qui manquent, et suit des frais qui n'en sont pas un
			$this->createPiece('CENTIME-EN-MOINS', [['60614', 46.52, 20.0], ['44566', 7.44, 0, 0], ['6241', 7.00], ['60614', 1.85], ['401', -62.81]]);
			// Un centime par ligne de TVA : 3,72 € manquent aux deux, 3,74 € les réunissent
			$this->createPiece('CENTIME-PAR-LIGNE', [['60614', 46.52, 20.0], ['44566', 7.44, 0, 0], ['60614', 46.52, 20.0], ['44566', 7.44, 0, 2], ['60614', 3.74], ['401', -111.66]]);
			$this->createPiece('AVOIR', [['60614', -113.50, 20.0], ['44566', -18.16, 0, 0], ['60614', -4.54], ['401', 136.20]]);

			$this->assertJournal($hasVat, 'buy', [
				['IMMOBILISATION', 1200.00, 1000.00, 160.00, 16.0, TRUE, 'en partie'],
				['PARTIE', 136.20, 113.50, 18.16, 16.0, TRUE, 'en partie'],
				['DEUX-TAUX', 120.00, 100.00, 20.00, 20.0, FALSE, NULL],
				['DEUX-TAUX', 105.50, 100.00, 4.40, 4.4, TRUE, 'en partie'],
				['DEUX-RESTES', 24.00, 20.00, 3.20, 16.0, TRUE, 'en partie'],
				['DEUX-RESTES', 48.00, 40.00, 6.40, 16.0, TRUE, 'en partie'],
				['CENTIME', 55.83, 46.52, 7.44, 16.0, TRUE, 'en partie'],
				['A-COTE-D-UN-ARRONDI', 9.47, 8.99, 0.48, 5.3, TRUE, NULL],
				['A-COTE-D-UN-ARRONDI', 55.83, 46.52, 7.44, 16.0, TRUE, 'en partie'],
				['CENTIME-EN-MOINS', 55.81, 46.52, 7.44, 16.0, TRUE, 'en partie'],
				['CENTIME-PAR-LIGNE', 55.82, 46.52, 7.44, 16.0, TRUE, 'en partie'],
				['CENTIME-PAR-LIGNE', 55.82, 46.52, 7.44, 16.0, TRUE, 'en partie'],
				['AVOIR', -136.20, -113.50, -18.16, 16.0, TRUE, 'en partie'],
			], $label);

		});

	}

	/** Le hors taxe et la TVA disent déjà tout ce que la pièce a payé, ou le taux enregistré ne dit pas qu'il en manque. */
	public function testAPriceAlreadyWholeDoesNotChange(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $this->pose($accountingMode, $hasVat);

			$this->createPiece('DANS-LA-CHARGE', [['60614', 118.04, 20.0], ['44566', 18.16, 0, 0], ['401', -136.20]]);
			$this->createPiece('TAUX-SAISI', [['60614', 113.50, 16.0], ['44566', 18.16, 0, 0], ['60614', 4.54], ['401', -136.20]]);
			$this->createPiece('BANQUE', [['6278', 11.25, 20.0], ['44566', 0.25, 0, 0], ['512', -11.50]]);
			// 2,00 € manquent, et les 3,00 € de frais sans taxe ne les paient pas
			$this->createPiece('BANQUE-ET-FRAIS', [['6278', 11.25, 20.0], ['44566', 0.25, 0, 0], ['6278', 3.00], ['512', -14.50]]);
			// Deux charges qui font 2,00 € ensemble ne les paient pas non plus : aucune ne les vaut
			$this->createPiece('BANQUE-ET-DEUX-FRAIS', [['6278', 11.25, 20.0], ['44566', 0.25, 0, 0], ['6278', 0.80], ['6278', 1.20], ['512', -13.50]]);
			// La charge de 0,80 € vaut ce qui manque, mais elle est la base d'une autre taxe
			$this->createPiece('BASE-SANS-TAUX', [['60614', 20.00, 20.0], ['44566', 3.20, 0, 0], ['6241', 0.80], ['44566', 0.16, 0, 2], ['401', -24.16]]);
			// 18 % n'est le taux d'aucune taxe française : il ne prouve pas qu'il en manque
			$this->createPiece('TAUX-INCONNU', [['60614', 100.00, 18.0], ['44566', 16.00, 0, 0], ['60614', 2.00], ['401', -118.00]]);
			// 5,5 % de 8,99 € font 0,49 € : un centime de plus ou de moins est un arrondi
			$this->createPiece('ARRONDI', [['60614', 8.99, 5.5], ['44566', 0.48, 0, 0], ['6241', 10.00], ['401', -19.47]]);
			// Deux taxes rattachées à la même base : celle de l'autre taux n'est pas un reste payé
			$this->createPiece('CROISEES', [['60614', 84.82, 20.0], ['44566', 1.82, 0, 0], ['60614', 18.24, 10.0], ['44566', 16.96, 0, 0], ['401', -121.84]]);
			// La charge de 4,00 € vaut ce qui manque, mais son taux en fait la base d'une taxe
			$this->createPiece('BASE-A-UN-TAUX', [['60614', 100.00, 20.0], ['44566', 16.00, 0, 0], ['60614', 4.00, 10.0], ['401', -120.00]]);
			// La taxe dépasse le taux : rien ne manque
			$this->createPiece('AU-DESSUS', [['60614', 100.00, 5.5], ['44566', 20.00, 0, 0], ['6241', 30.00], ['401', -150.00]]);

			$this->assertJournal($hasVat, 'buy', [
				['DANS-LA-CHARGE', 136.20, 118.04, 18.16, 15.4, TRUE, NULL],
				['TAUX-SAISI', 131.66, 113.50, 18.16, 16.0, FALSE, NULL],
				['BANQUE', 11.50, 11.25, 0.25, 2.2, TRUE, NULL],
				['BANQUE-ET-FRAIS', 11.50, 11.25, 0.25, 2.2, TRUE, NULL],
				['BANQUE-ET-DEUX-FRAIS', 11.50, 11.25, 0.25, 2.2, TRUE, NULL],
				['BASE-SANS-TAUX', 23.20, 20.00, 3.20, 16.0, TRUE, NULL],
				['BASE-SANS-TAUX', 0.96, 0.80, 0.16, 20.0, TRUE, NULL],
				['TAUX-INCONNU', 116.00, 100.00, 16.00, 16.0, TRUE, NULL],
				['ARRONDI', 9.47, 8.99, 0.48, 5.3, TRUE, NULL],
				['CROISEES', 86.64, 84.82, 1.82, 2.1, TRUE, NULL],
				['CROISEES', 101.78, 84.82, 16.96, 20.0, FALSE, NULL],
				['BASE-A-UN-TAUX', 116.00, 100.00, 16.00, 16.0, TRUE, NULL],
				['AU-DESSUS', 120.00, 100.00, 20.00, 20.0, TRUE, NULL],
			], $label);

		});

	}

	/**
	 * Un acompte versé porte son TTC au 409, comme un acompte reçu au 4191 : le TTC est ce montant, et le hors taxe, ce
	 * montant moins la taxe. Un 409 dont aucun 4458 ne solde la taxe porte le hors taxe.
	 */
	public function testAPaidDepositIsWorthItsAccount(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $this->pose($accountingMode, $hasVat);

			$this->createPiece('VERSE', [['4091', 704.56, 20.0], ['44566', 117.43, 0, 0], ['4458', -117.43, 0, 0], ['6278', 30.00], ['512', -734.56]]);

			// La finale qui reprend l'acompte : sa charge garde la lecture commune
			$this->createPiece('REPRIS', [['623', 555.00, 20.0], ['44566', 111.00, 0, 0], ['409', -333.00, 20.0], ['44566', -55.50, 0, 2], ['4458', 55.50, 0, 2], ['512', -333.00]]);
			// Autoliquidé, l'acompte n'a payé que son hors taxe
			$auto = Operation::VAT_AUTO_LIQUIDATION;
			$this->createPiece('AUTOLIQUIDE', [['4091', 120.00, 20.0, NULL, $auto], ['445662', 20.00, 0, 0, $auto], ['4452', -20.00, 0, 0, $auto], ['4458', -20.00, 0, 0, $auto], ['512', -100.00]]);
			$this->createPiece('HORS-TAXE', [['4091', 100.00, 20.0], ['44566', 20.00, 0, 0], ['512', -120.00]]);

			// Une charge dont une part de la taxe attend au 4458 n'est pas un acompte, même à côté d'un 409
			$this->createPiece('AUTRE-LIGNE', [['4091', 100.00, 20.0], ['44566', 20.00, 0, 0], ['626', 50.00, 20.0], ['44566', 10.00, 0, 2], ['4458', 5.00, 0, 2], ['401', -185.00]]);

			// La taxe du 409 ne manque pas : la charge sans taxe ne paie que le reste du carburant
			$this->createPiece('AVEC-CARBURANT', [['4091', 120.00, 20.0], ['44566', 20.00, 0, 0], ['4458', -20.00, 0, 0], ['60614', 113.50, 20.0], ['44566', 18.16, 0, 3], ['60614', 4.54], ['512', -256.20]]);

			$this->assertJournal($hasVat, 'buy', [
				['VERSE', 704.56, 587.13, 117.43, 20.0, FALSE, NULL],
				['REPRIS', 666.00, 555.00, 111.00, 20.0, FALSE, NULL],
				['REPRIS', -333.00, -277.50, -55.50, 20.0, FALSE, NULL],
				['HORS-TAXE', 120.00, 100.00, 20.00, 20.0, FALSE, NULL],
				['AUTRE-LIGNE', 120.00, 100.00, 20.00, 20.0, FALSE, NULL],
				['AUTRE-LIGNE', 60.00, 50.00, 10.00, 20.0, FALSE, NULL],
				['AVEC-CARBURANT', 120.00, 100.00, 20.00, 20.0, FALSE, NULL],
				['AVEC-CARBURANT', 136.20, 113.50, 18.16, 16.0, TRUE, 'en partie'],
				['AUTOLIQUIDE', 100.00, 100.00, 20.00, 20.0, FALSE, 'autoliquidée'],
			], $label);

		});

	}

	/** Une charge sans taxe plus petite que ce qui manque ne prouve pas que le reste a été payé. */
	public function testATooSmallChargeDoesNotCompleteThePrice(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $this->pose($accountingMode, $hasVat);

			$this->createPiece('TROP-PETITE', [['60614', 100.00, 20.0], ['44566', 10.00, 0, 0], ['6241', 3.00], ['401', -113.00]]);

			// 0,80 et 1,60 manquent ; la charge ne couvre que le second
			$this->createPiece('UN-SEUL-RESTE', [['60614', 20.00, 20.0], ['44566', 3.20, 0, 0], ['60614', 40.00, 20.0], ['44566', 6.40, 0, 2], ['60614', 1.60], ['401', -71.20]]);

			$this->assertJournal($hasVat, 'buy', [
				['TROP-PETITE', 110.00, 100.00, 10.00, 10.0, TRUE, NULL],
				['UN-SEUL-RESTE', 23.20, 20.00, 3.20, 16.0, TRUE, NULL],
				['UN-SEUL-RESTE', 46.40, 40.00, 6.40, 16.0, TRUE, NULL],
			], $label);

		});

	}

	/** Une vente n'a pas de taxe à déduire, et l'acompte reçu garde le TTC de son 4191. */
	public function testASaleKeepsItsReading(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $this->pose($accountingMode, $hasVat);

			$this->createPiece('VENTE', [['7011', -100.00, 20.0], ['44571', -16.00, 0, 0], ['6278', 4.00], ['512', 112.00]]);
			$this->createPiece('ACOMPTE', [['4191', -50.00, 5.5], ['44571', -2.61, 0, 0], ['44587', 2.61, 0, 0], ['512', 50.00]]);

			$this->assertJournal($hasVat, 'sell', [
				['VENTE', 116.00, 100.00, 16.00, 16.0, TRUE, NULL],
				['ACOMPTE', 50.00, 47.39, 2.61, 5.5, FALSE, NULL],
			], $label);

		});

	}

	/** Les totaux d'un mois et de la période somment les TTC des lignes, et ne valent plus le hors taxe plus la TVA. */
	public function testTotalsAddUpTheLines(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $this->pose($accountingMode, $hasVat);

			$auto = Operation::VAT_AUTO_LIQUIDATION;

			$this->createPiece('JANVIER-1', [['6011', 100.00, 20.0, NULL, $auto], ['44566', 20.00, 0, 0, $auto], ['4452', -20.00, 0, 0, $auto], ['401', -100.00]], '2026-01-10');
			$this->createPiece('JANVIER-2', [['60614', 113.50, 20.0], ['44566', 18.16, 0, 0], ['60614', 4.54], ['401', -136.20]], '2026-01-20');
			$this->createPiece('FEVRIER', [['60614', 100.00, 20.0], ['44566', 20.00, 0, 0], ['401', -120.00]], '2026-02-10');
			// La TVA d'un à-nouveau n'a pas d'écriture d'origine : elle n'entre qu'au total de la TVA
			$this->createPiece('SEULE', [['44566', 5.00], ['401', -5.00]], '2026-02-11');

			$totals = $this->play('buy', $label)->vatTotals['buy'];

			if($hasVat === FALSE) {
				$this->assertEquals([], $totals, $label.' : aucun total sans TVA');
				return;
			}

			$this->assertEquals(['44566000' => [
				'months' => [
					'2026-01' => ['withVat' => 236.20, 'withoutVat' => 213.50, 'vat' => 38.16],
					'2026-02' => ['withVat' => 120.00, 'withoutVat' => 100.00, 'vat' => 25.00],
				],
				'period' => ['withVat' => 356.20, 'withoutVat' => 313.50, 'vat' => 63.16],
			]], $totals, $label.' : chaque mois, puis la période');

		});

	}

	/** L'onglet de la déclaration lit une seule liste, sans mois : le même TTC, ligne à ligne. */
	public function testTheDeclarationTabReadsTheSameAmounts(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $this->pose($accountingMode, $hasVat);

			$this->createPiece('PARTIE', [['60614', 113.50, 20.0], ['44566', 18.16, 0, 0], ['60614', 4.54], ['401', -136.20]]);
			$this->createPiece('IMPORTE', [['6011', 400.00, 20.0], ['445662', 80.00, 0, 0], ['4452', -80.00, 0, 0], ['401', -400.00]]);

			// La page de la déclaration renvoie à la synthèse une structure sans TVA : elle n'a pas cet onglet
			if($hasVat === FALSE) {
				$this->assertEquals([], $this->play('buy', $label)->vatTotals['buy'], $label.' : aucun journal de TVA');
				return;
			}

			$search = \vat\VatLib::getSearchForPeriod('2026-06-01', '2026-06-30');
			$search->validateSort(['date']);

			$cOperation = OperationLib::getAllForVatJournal('buy', $search, NULL);
			OperationLib::fillVatJournal($cOperation);

			$this->assertEquals([
				['PARTIE', 136.20, 113.50, 18.16, 16.0, TRUE, 'en partie'],
				['IMPORTE', 400.00, 400.00, 80.00, 20.0, FALSE, 'autoliquidée'],
			], $this->readLines($cOperation), $label.' : l\'onglet de la déclaration');

		});

	}

	/** Ce qui manque se lit sur la pièce entière : ses deux comptes de TVA, un seul ou la déclaration donnent le même TTC. */
	public function testAPieceOnTwoVatAccountsHasOnePrice(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $this->pose($accountingMode, $hasVat);

			// 8,00 € manquent aux deux lignes : le premier reste n'en paie que la moitié, le second tout
			foreach(['MOITIE' => 4.00, 'ENTIER' => 8.00] as $document => $rest) {
				$this->createPiece($document, [['60614', 100.00, 20.0], ['44566', 16.00, 0, 0], ['2154', 100.00, 20.0], ['44562', 16.00, 0, 2], ['60614', $rest], ['401', -232.00 - $rest]]);
			}

			$half = ['MOITIE', 116.00, 100.00, 16.00, 16.0, TRUE, NULL];
			$whole = ['ENTIER', 120.00, 100.00, 16.00, 16.0, TRUE, 'en partie'];

			$this->assertJournal($hasVat, 'buy', [$half, $whole, $half, $whole], $label);

			if($hasVat === FALSE) {
				return;
			}

			$search = \vat\VatLib::getSearchForPeriod('2026-06-01', '2026-06-30');
			$search->validateSort(['date']);

			$cOperation = OperationLib::getAllForVatJournal('buy', $search, NULL);
			OperationLib::fillVatJournal($cOperation);

			$this->assertEquals([$half, $whole, $half, $whole], $this->readLines($cOperation), $label.' : l\'onglet de la déclaration');

		});

	}

	private function play(string $type, string $label): \stdClass {

		$data = new \stdClass();

		$thrown = $this->replayPage('journal/operations', '/@/journal/livre-journal', 'GET', $this->getUser(), [
			'financialYear' => (string)$this->eFinancialYear['id'],
			'structure' => (string)self::STRUCTURE,
			'journalCode' => 'vat-'.$type,
			'sort' => 'date',
		], data: $data, rethrow: TRUE);

		$this->assertTrue($thrown instanceof \ViewAction, $label.' : le livre-journal s\'ouvre ('.$this->describeThrown($thrown).')');

		return $data;

	}

	private function assertJournal(bool $hasVat, string $type, array $expected, string $label): void {

		$found = [];

		foreach($this->play($type, $label)->operationsVat[$type] as $ccOperation) {
			$found = array_merge($found, $this->readLines($ccOperation->linearize()));
		}

		$this->assertEquals($hasVat ? $expected : [], $found, $label.' : lignes de l\'onglet '.$type);

	}

	/** `[pièce, TTC, HT, TVA, taux calculé, écart de taux, nature]` de chaque ligne. */
	private function readLines(\Collection $cOperation): array {

		return array_values($cOperation->makeArray(fn(Operation $eOperation) => [
			$eOperation['operation']['document'],
			$eOperation['vatJournal']['amountIncludingVat'],
			$eOperation['vatJournal']['amountExcludingVat'],
			$eOperation['vatJournal']['vat'],
			$eOperation['vatJournal']['vatRate'],
			$eOperation['vatJournal']['isVatRateGap'],
			match([$eOperation['isVatAutoLiquidation'], $eOperation['isVatPartial']]) {
				[TRUE, FALSE] => 'autoliquidée',
				[FALSE, TRUE] => 'en partie',
				[FALSE, FALSE] => NULL,
			},
		]));

	}

}
?>
