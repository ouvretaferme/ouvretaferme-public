<?php
namespace financialYear;

require_once __DIR__.'/ClosingVatFixture.php';

/**
 * La structure a soldé elle-même de la TVA dans l'exercice, alors qu'une déclaration déposée attend ses écritures.
 *
 * Reconnue, sa pièce laisse un seul montant à virer. Écartée, la déclaration garde son crédit ou sa dette, et le reste va à
 * part. Chaque cas donne les soldes de 2026 après le virement, calculés à la main, débit positif.
 *
 * Pas joué : la pièce datée de l'exercice suivant qui solde tous les comptes, que cette règle ne lit pas.
 *
 * Lancement : dev/test package=financialYear file=ClosingVatByHand
 */
class ClosingVatByHandTest extends SelfConsumptionFixtureTest {

	use ClosingVatFixture;

	/**
	 * Décembre doit 70 (100 et 30), la pièce les solde, puis une vente de 20 arrive : elle seule reste à virer. Manquée, la
	 * pièce laisserait 90 au 44551 et 70 au 44567.
	 */
	public function testRecognizedPieces(): void {

		foreach([
			'44551' => [[['44571', 100.0], ['44566', -30.0], ['44551', -70.0]], ['44551' => -90.0]],
			'banque' => [[['44571', 100.0], ['44566', -30.0], ['512', -70.0]], ['44551' => -20.0]],
			'caisse' => [[['44571', 100.0], ['44566', -30.0], ['53', -70.0]], ['44551' => -20.0]],
			'compte de l\'exploitant' => [[['44571', 100.0], ['44566', -30.0], ['108', -70.0]], ['44551' => -20.0]],
			'compte courant d\'associé' => [[['44571', 100.0], ['44566', -30.0], ['455', -70.0]], ['44551' => -20.0]],
			'44500000 d\'un import' => [[['44571', 100.0], ['44566', -30.0], ['445', -70.0]], ['44551' => -20.0]],
			'4455' => [[['44571', 100.0], ['44566', -30.0], ['4455', -70.0]], ['44551' => -20.0]],
			'447' => [[['44571', 100.0], ['44566', -30.0], ['447', -70.0]], ['44551' => -20.0]],
			'467' => [[['44571', 100.0], ['44566', -30.0], ['467', -70.0]], ['44551' => -20.0]],
			'avec un arrondi en produit' => [[['44571', 100.0], ['44566', -30.0], ['758', -0.4], ['512', -69.6]], ['44551' => -20.0, '758' => -0.4]],
			'avec un arrondi en charge' => [[['44571', 100.0], ['44566', -30.0], ['658', 0.4], ['512', -70.4]], ['44551' => -20.0]],
			'avec la taxe sur le chiffre d\'affaires' => [[['44571', 100.0], ['44566', -30.0], ['6352', 9.0], ['512', -79.0]], ['44551' => -20.0]],
			'avec de la TVA en attente' => [[['44571', 100.0], ['44566', -30.0], ['44588', 10.0], ['512', -80.0]], ['44551' => -20.0]],
			'avec une charge à zéro' => [[['44571', 100.0], ['44566', -30.0], ['6011', 0.0], ['512', -70.0]], ['44551' => -20.0]],
			'payée en partie' => [[['44571', 95.0], ['44566', -30.0], ['512', -65.0]], ['44551' => -25.0]],
			'paiement contre le seul 44571' => [[['44571', 70.0], ['512', -70.0]], ['44551' => -20.0]],
		] as $label => [$lines, $expected]) {

			$this->startPending('CA3 mensuelle', 100.0, 30.0);
			$this->write('2026-12-31', $lines);
			$this->assertTransferred(20.0, $expected, $label);

		}

		$this->startPending('CA3 mensuelle', 30.0, 100.0);
		$this->write('2026-12-31', [['512', 70.0], ['44566', -70.0]]);
		$this->assertTransferred(20.0, ['44551' => -20.0], 'remboursement contre le seul 44566');

		$this->startPending('CA3 mensuelle', 100.0, 30.0);
		$this->write('2026-12-10', [['44581', 40.0], ['512', -40.0]]);
		$this->write('2026-12-31', [['44571', 40.0], ['44581', -40.0]]);
		$this->assertTransferred(20.0, ['44551' => -50.0], 'acompte imputé');

		$this->startPending('CA3 mensuelle', 100.0, 30.0, [['44566', 5.0], ['4452', -5.0]]);
		$this->write('2026-12-31', [['4452', 5.0], ['512', -5.0]]);
		$this->assertTransferred(NULL, ['44551' => -65.0], 'paiement contre le seul 4452');

	}

	/**
	 * Décembre a 70 de crédit (30 et 100), une pièce ordinaire de 5 de TVA et une vente de 20 arrivent : le crédit déclaré
	 * reste entier. Prise à tort, la pièce ferait compenser les deux.
	 */
	public function testPiecesLeftAside(): void {

		foreach([
			'vente au comptant' => [[['512', 30.0], ['701', -25.0], ['44571', -5.0]], ['44551' => -25.0]],
			'achat au comptant' => [[['6011', 25.0], ['44566', 5.0], ['512', -30.0]], ['44551' => -15.0]],
			'TVA d\'une importation payée seule' => [[['44566', 5.0], ['512', -5.0]], ['44551' => -15.0]],
			'client remboursé' => [[['701', 25.0], ['44571', 5.0], ['512', -30.0]], ['44551' => -15.0]],
			'fournisseur qui rembourse' => [[['512', 30.0], ['6011', -25.0], ['44566', -5.0]], ['44551' => -25.0]],
			'avoir à un client' => [[['701', 25.0], ['44571', 5.0], ['411', -30.0]], ['44551' => -15.0]],
			'avoir d\'un fournisseur' => [[['401', 30.0], ['6011', -25.0], ['44566', -5.0]], ['44551' => -25.0]],
			'avoir de TVA seule, client' => [[['44571', 5.0], ['411', -5.0]], ['44551' => -15.0]],
			'avoir de TVA seule, fournisseur' => [[['401', 5.0], ['44566', -5.0]], ['44551' => -25.0]],
			'acompte rendu à un client' => [[['4191', 25.0], ['44571', 5.0], ['512', -30.0]], ['44551' => -15.0]],
			'créance perdue' => [[['654', 25.0], ['44571', 5.0], ['411', -30.0]], ['44551' => -15.0]],
			'immobilisation rendue' => [[['512', 30.0], ['2154', -25.0], ['44562', -5.0]], ['44551' => -25.0]],
			'stock rendu' => [[['512', 30.0], ['31', -25.0], ['44566', -5.0]], ['44551' => -25.0]],
			'vente encaissée' => [[['44588', 5.0], ['44571', -5.0]], ['44551' => -25.0]],
			'encaissement annulé' => [[['44571', 5.0], ['44588', -5.0]], ['44551' => -15.0]],
			'paiement annulé' => [[['44589', 5.0], ['44566', -5.0]], ['44551' => -25.0]],
			'd\'un compte de TVA déductible à l\'autre' => [[['44562', 10.0], ['44566', -10.0]], ['44551' => -20.0]],
			'autoliquidation annulée' => [[['4452', 5.0], ['44566', -5.0]], ['44551' => -20.0]],
			'arrondi seul' => [[['44571', 0.56], ['758', -0.56]], ['44551' => -19.44, '758' => -0.56]],
			'TVA payée' => [[['44551', 5.0], ['512', -5.0]], ['44551' => -15.0]],
			'crédit encaissé au 44583' => [[['512', 5.0], ['44583', -5.0]], ['44551' => -20.0, '44583' => -5.0]],
			'crédit encaissé au 44567' => [[['512', 5.0], ['44567', -5.0]], ['44551' => -20.0, '44567' => 65.0]],
			'acompte versé' => [[['44581', 5.0], ['512', -5.0]], ['44551' => -20.0, '44567' => 75.0]],
			'liquidation contre-passée' => [[['44551', 5.0], ['44571', -5.0]], ['44551' => -20.0]],
		] as $label => [$lines, $expected]) {

			$this->startPending('CA3 mensuelle', 30.0, 100.0);
			$this->write('2026-12-30', $lines);
			$this->assertTransferred(20.0, $expected + ['44567' => 70.0], $label);

		}

	}

	/** Les autres formulaires suivent la même règle. */
	public function testOtherForms(): void {

		foreach(['CA3 trimestrielle', 'CA12', 'CA12A'] as $form) {

			$this->startPending($form, 100.0, 30.0);
			$this->write('2026-12-31', [['44571', 100.0], ['44566', -30.0], ['512', -70.0]]);
			$this->assertTransferred(20.0, ['44551' => -20.0], $form.', payée en banque');

			$this->startPending($form, 100.0, 30.0);
			$this->write('2026-12-31', [['44571', 70.0], ['512', -70.0]]);
			$this->assertTransferred(20.0, ['44551' => -20.0], $form.', payée contre le seul 44571');

			$this->startPending($form, 30.0, 100.0);
			$this->write('2026-12-31', [['512', 70.0], ['44566', -70.0]]);
			$this->assertTransferred(20.0, ['44551' => -20.0], $form.', remboursée contre le seul 44566');

			$this->startPending($form, 30.0, 100.0);
			$this->write('2026-12-30', [['701', 25.0], ['44571', 5.0], ['512', -30.0]]);
			$this->assertTransferred(20.0, ['44551' => -15.0, '44567' => 70.0], $form.', client remboursé');

		}

	}

	/**
	 * Une période d'avant est payée ou remboursée contre un seul compte de TVA : la dette de décembre, 70, reste seule. Saisi
	 * après le dépôt de décembre, le paiement n'est rattaché à aucune déclaration.
	 */
	public function testPaymentOfAnEarlierPeriod(): void {

		foreach([
			'novembre doit 30, en attente' => [40.0, 10.0, NULL, [['44571', 30.0], ['512', -30.0]]],
			'novembre doit 30, comptabilisé' => [40.0, 10.0, '2026-12-15', [['44571', 30.0], ['512', -30.0]]],
			'novembre doit 70, en attente' => [100.0, 30.0, NULL, [['44571', 70.0], ['512', -70.0]]],
		] as $label => [$collected, $deductible, $accountedAt, $payment]) {

			$this->startMonth(self::NOVEMBER, $collected, $deductible, $label, $accountedAt);
			$this->declareDecember(100.0, 30.0);
			$this->write('2026-12-18', $payment);
			$this->assertTransferred(NULL, ['44551' => -70.0], $label);

		}

		// La dette de novembre est au 44551 et son paiement a pris celle de décembre au 44571 : ce qui reste s'annule, rien à virer
		$this->startMonth(self::NOVEMBER, 100.0, 30.0, 'novembre doit 70, comptabilisé', '2026-12-15');
		$this->declareDecember(100.0, 30.0);
		$this->write('2026-12-18', [['44571', 70.0], ['512', -70.0]]);
		$this->assertNothingToTransfer(['44571' => -30.0, '44566' => 30.0, '44551' => -70.0], 'novembre doit 70, comptabilisé');

		$this->startMonth(self::NOVEMBER, 40.0, 10.0, 'novembre payé avant le dépôt de décembre', NULL);
		$this->write('2026-12-18', [['44571', 30.0], ['512', -30.0]]);
		$this->declareDecember(100.0, 30.0);
		$this->assertTransferred(NULL, ['44551' => -70.0], 'novembre payé avant le dépôt de décembre');

		$this->startMonth(self::NOVEMBER, 10.0, 40.0, 'novembre remboursé', NULL);
		$this->declareDecember(100.0, 30.0);
		$this->write('2026-12-18', [['512', 30.0], ['44566', -30.0]]);
		$this->assertTransferred(NULL, ['44551' => -70.0], 'novembre a 30 de crédit, remboursé');

		// Payé avant le début de la seule déclaration en attente
		$this->startMonth(['2026-10-01', '2026-10-31'], 40.0, 10.0, 'octobre', '2026-11-15');
		$this->declareDecember(100.0, 30.0);
		$this->write('2026-11-20', [['44571', 30.0], ['512', -30.0]]);
		$this->assertTransferred(NULL, ['44551' => -70.0], 'octobre payé en novembre');

	}

	/** Novembre est payé après son dépôt, et décembre, en crédit de 70, n'est pas encore déposé : ce crédit reste seul. */
	public function testLastFiledPeriodIsPaid(): void {

		foreach([
			'les deux comptes soldés' => [['44571', 40.0], ['44566', -10.0], ['512', -30.0]],
			'contre le seul 44571' => [['44571', 30.0], ['512', -30.0]],
		] as $label => $payment) {

			$this->startMonth(self::NOVEMBER, 40.0, 10.0, $label, NULL);
			$this->write('2026-12-18', $payment);
			$this->writeSale('2026-12-05', 30.0);
			$this->writePurchase('2026-12-08', 100.0);
			$this->assertTransferred(NULL, ['44567' => 70.0], $label);

		}

		$this->startPending('CA3 mensuelle', 100.0, 30.0);
		$this->write('2026-12-31', [['44571', 100.0], ['44566', -30.0], ['512', -70.0]]);
		$this->assertNothingToTransfer([], 'décembre payé le dernier jour, sans rien après');

	}

	/** Novembre et décembre doivent chacun 30, un seul est payé en banque : la dette de l'autre reste à virer. */
	public function testOnePieceSettlesOneMonth(): void {

		$this->startMonth(self::NOVEMBER, 40.0, 10.0, 'novembre', NULL);
		$this->declareDecember(40.0, 10.0);
		$this->write('2026-12-18', [['44571', 40.0], ['44566', -10.0], ['512', -30.0]]);
		$this->assertTransferred(NULL, ['44551' => -30.0], 'deux mois du même montant');

		// Datée du 30 novembre, la pièce peut convenir à octobre (40 et 10) comme à novembre : elle n'en solde qu'un
		foreach([
			'octobre et novembre du même montant' => [40.0, 10.0, [['44571', 40.0], ['44566', -10.0], ['512', -30.0]], -30.0],
			'la pièce d\'octobre' => [100.0, 30.0, [['44571', 40.0], ['44566', -10.0], ['512', -30.0]], -70.0],
			'la pièce de novembre' => [100.0, 30.0, [['44571', 100.0], ['44566', -30.0], ['512', -70.0]], -30.0],
		] as $label => [$collected, $deductible, $lines, $expected]) {

			$this->startMonth(['2026-10-01', '2026-10-31'], 40.0, 10.0, $label, NULL);
			$this->writeSale('2026-11-05', $collected);
			$this->writePurchase('2026-11-08', $deductible);
			$this->declareForm(\vat\Declaration::CA3, self::NOVEMBER);
			$this->write('2026-11-30', $lines);
			$this->assertTransferred(NULL, ['44551' => $expected], $label);

		}

		// Saisie avant le dépôt de décembre, la pièce lui est rattachée ; il est comptabilisé, novembre jamais
		$this->startMonth(self::NOVEMBER, 40.0, 10.0, 'novembre', NULL);
		$this->write('2026-12-18', [['44571', 40.0], ['44566', -10.0], ['512', -30.0]]);
		$eDeclaration = $this->declareDecember(100.0, 30.0);
		$this->assertEquals([], $this->account($eDeclaration, '2026-12-31'), 'décembre est comptabilisé');
		$this->assertYear(['44551' => -70.0], 'décembre comptabilisé');
		$this->assertTransferred(20.0, ['44551' => -90.0], 'novembre payé, décembre comptabilisé');

	}

	/**
	 * La pièce solde décembre en janvier : ce que janvier déclare, 50 et 20, n'en dépend pas, que l'exercice suive les créances
	 * et les dettes ou les encaissements.
	 */
	public function testTheNextDeclarationIgnoresThePiece(): void {

		foreach([FinancialYear::ACCRUAL, FinancialYear::CASH] as $accountingType) {

			$dataWithout = NULL;

			foreach([
				'sans pièce' => [],
				'au 44551' => [['44571', 100.0], ['44566', -30.0], ['44551', -70.0]],
				'en banque' => [['44571', 100.0], ['44566', -30.0], ['512', -70.0]],
				'contre le seul 44571' => [['44571', 70.0], ['512', -70.0]],
				'contre le seul 44566' => [['512', 70.0], ['44566', -70.0]],
			] as $label => $lines) {

				$label = $accountingType.', '.$label;

				$this->startPending('CA3 mensuelle', 100.0, 30.0, accountingType: $accountingType);

				if($lines !== []) {
					$this->write('2027-01-20', $lines, $this->eFinancialYearNext);
				}

				$this->writeSale('2027-01-12', 50.0, $this->eFinancialYearNext);
				$this->writePurchase('2027-01-14', 20.0, $this->eFinancialYearNext);

				$data = $this->declareForm(\vat\Declaration::CA3, ['2027-01-01', '2027-01-31'], eFinancialYear: $this->eFinancialYearNext)['data'];
				$dataWithout ??= $data;

				$this->assertEquals([50.0, 20.0], [(float)$data['16-number'], (float)$data['23-number']], $label.', janvier déclare 50 et 20');
				$this->assertEquals($dataWithout, $data, $label.', toutes les cases de janvier');

			}

		}

	}

	/** Liquidée au compte d'arrivée ou comptabilisée par la page, une période d'avant laisse à décembre son crédit de 70. */
	public function testEarlierPeriodAlreadySettled(): void {

		$this->start(...array_slice(self::FORMS['CA3 mensuelle'], 0, 3));
		$this->writeSale('2026-03-05', 40.0);
		$this->writePurchase('2026-03-08', 10.0);
		$this->write('2026-03-31', [['44571', 40.0], ['44566', -10.0], ['44551', -30.0]]);
		$this->declareDecember(30.0, 100.0);
		$this->assertTransferred(20.0, ['44551' => -50.0, '44567' => 70.0], 'mars liquidé à la main');

		$this->startMonth(self::NOVEMBER, 40.0, 10.0, 'novembre', '2026-12-15');
		$this->declareDecember(30.0, 100.0);
		$this->assertTransferred(20.0, ['44551' => -50.0, '44567' => 70.0], 'novembre comptabilisé par la page');

	}

	/** Payée ou remboursée le 31 décembre contre un seul compte, la TVA de l'année s'annule : rien à virer. */
	public function testPaymentAgainstASingleAccountInTheYear(): void {

		$this->startPending('CA3 mensuelle', 100.0, 30.0);
		$this->write('2026-12-31', [['44571', 70.0], ['512', -70.0]]);
		$this->assertNothingToTransfer(['44571' => -30.0, '44566' => 30.0], 'payée');

		$this->startPending('CA3 mensuelle', 30.0, 100.0);
		$this->write('2026-12-31', [['512', 70.0], ['44566', -70.0]]);
		$this->assertNothingToTransfer(['44571' => -30.0, '44566' => 30.0], 'remboursée');

		$this->startPending('CA3 mensuelle', 100.0, 0.0);
		$this->write('2026-12-31', [['44571', 100.0], ['512', -100.0]]);
		$this->assertNothingToTransfer([], 'payée en entier, sans TVA déductible');

	}

	/** Payée ou remboursée l'année suivante contre un seul compte, la TVA de décembre est virée en entier. */
	public function testPaymentAgainstASingleAccountInTheNextYear(): void {

		$this->startPending('CA3 mensuelle', 100.0, 30.0);
		$this->write('2027-02-03', [['44571', 70.0], ['512', -70.0]], $this->eFinancialYearNext);
		$this->assertTransferred(NULL, ['44551' => -70.0], 'payée en février');

		$this->startPending('CA3 mensuelle', 30.0, 100.0);
		$this->write('2027-02-03', [['512', 70.0], ['44566', -70.0]], $this->eFinancialYearNext);
		$this->assertTransferred(NULL, ['44567' => 70.0], 'remboursée en février');

	}

	/** La TVA de décembre est déposée, pas encore comptabilisée. */
	private function startPending(string $form, float $collected, float $deductible, array $lines = [], string $accountingType = FinancialYear::ACCRUAL): void {

		$this->start(...array_slice(self::FORMS[$form], 0, 3), accountingType: $accountingType);

		if($lines !== []) {
			$this->write('2026-12-09', $lines);
		}

		$this->declareDecember($collected, $deductible, $form);

	}

	private function declareDecember(float $collected, float $deductible, string $form = 'CA3 mensuelle'): \vat\Declaration {

		$this->writeSale('2026-12-05', $collected);

		if($deductible !== 0.0) {
			$this->writePurchase('2026-12-08', $deductible);
		}

		return $this->declareForm(self::FORMS[$form][0], self::FORMS[$form][3]);

	}

	/** Un mois d'avant est déposé, et comptabilisé par le logiciel au jour donné. */
	private function startMonth(array $period, float $collected, float $deductible, string $label, ?string $accountedAt): void {

		$this->start(...array_slice(self::FORMS['CA3 mensuelle'], 0, 3));
		$this->writeSale(substr($period[0], 0, 8).'05', $collected);
		$this->writePurchase(substr($period[0], 0, 8).'08', $deductible);
		$eDeclaration = $this->declareForm(\vat\Declaration::CA3, $period);

		if($accountedAt !== NULL) {
			$this->assertEquals([], $this->account($eDeclaration, $accountedAt), $label.' est comptabilisé');
		}

	}

	private function assertNothingToTransfer(array $expected, string $label): void {

		$this->assertYear($expected, $label);

		$eFinancialYear = FinancialYearLib::getById($this->eFinancialYear['id']);
		$checks = array_column(ClosingLib::getChecks($this->eStructure, $eFinancialYear, ClosingLib::getChecksData($this->eStructure, $eFinancialYear)), NULL, 'key');
		$this->assertEquals([], $checks[ReconciliationLib::CHECK_VAT]['entry'] ?? [], $label.', aucun virement n\'est proposé');

	}

	/** Le virement proposé est enregistré, après une vente si le cas en a une, et rien d'autre n'est proposé ensuite. */
	private function assertTransferred(?float $lateSale, array $expected, string $label): void {

		if($lateSale !== NULL) {
			$this->writeSale('2026-12-20', $lateSale);
		}

		$this->assertTrue($this->recordProposed($label), $label.', un virement est proposé');
		$this->assertYear($expected, $label);
		$this->assertEquals([], $this->getVatCheck($label)['entry'], $label.', la clôture ne propose plus rien');

	}

}
?>
