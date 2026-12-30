<?php
namespace financialYear;

require_once __DIR__.'/ClosingVatFixture.php';

/**
 * Le virement de TVA de la clôture reste entier et unique quand des écritures arrivent après lui.
 *
 * L'enregistrement remplace le virement passé : l'écriture proposée est donc l'écriture entière, et non ce qui manque. Ce
 * qu'une déclaration déposée doit ou rend garde son compte et son montant, et ce qui n'est dans aucune déclaration va à
 * part. Chaque cas donne les soldes de 2026 calculés à la main, débit positif, puis vérifie que la clôture n'a plus rien à
 * proposer.
 *
 * Lancement : dev/test package=financialYear file=ClosingVatTransfer
 */
class ClosingVatTransferTest extends SelfConsumptionFixtureTest {

	use ClosingVatFixture;

	const JANUARY = ['2027-01-01', '2027-01-31'];

	/** La déclaration de décembre est déposée, pas encore comptabilisée. */
	public function testFiledDeclaration(): void {

		$this->eachCase([
			'virement absent' => [100.0, 30.0, ['déposer', 'virer'], ['44551' => -70.0]],
			'vente tardive, à payer' => [100.0, 30.0, ['déposer', 'virer', 20.0, 'virer'], ['44551' => -90.0]],
			'vente tardive, en crédit' => [30.0, 100.0, ['déposer', 'virer', 20.0, 'virer'], ['44551' => -20.0, '44567' => 70.0]],
			'une dette remplace un crédit' => [100.0, 110.0, ['déposer', 'virer', 20.0, 'virer'], ['44551' => -20.0, '44567' => 10.0]],
			'la vente tardive égale le crédit' => [100.0, 110.0, ['déposer', 'virer', 10.0, 'virer'], ['44551' => -10.0, '44567' => 10.0]],
			'arrondi à 70' => [100.4, 30.0, ['déposer', ['44551000', 70.0], 'virer', 20.0, 'virer'], ['44551' => -90.0, '758' => -0.4]],
			'arrondi à 70, puis montant corrigé à 90' => [100.4, 30.0, ['déposer', ['44551000', 70.0], 'virer', 20.0, ['44551000', 90.0], 'virer'], ['44551' => -90.0, '758' => -0.4]],
			'remboursement demandé' => [30.0, 100.0, ['déposer en remboursement', 'virer', 20.0, 'virer'], ['44551' => -20.0, '44583' => 70.0]],
			'avoir tardif' => [100.0, 30.0, ['déposer', 'virer', -5.0, 'virer'], ['44551' => -70.0, '44567' => 5.0]],
			'avoir tardif, remboursement demandé' => [30.0, 100.0, ['déposer en remboursement', 'virer', -5.0, 'virer'], ['44567' => 5.0, '44583' => 70.0]],
			'vente tardive virée, puis avoir' => [100.0, 30.0, ['déposer', 'virer', 20.0, 'virer', -5.0, 'virer'], ['44551' => -85.0]],
			'vente tardive, en crédit, sans premier virement' => [30.0, 100.0, ['déposer', 20.0, 'virer'], ['44551' => -20.0, '44567' => 70.0]],
			'liquidée à la main dans l\'exercice' => [100.0, 30.0, ['déposer', 'liquider à la main', 20.0, 'virer'], ['44551' => -90.0]],
		]);

	}

	/** Aucune déclaration n'est déposée ici : tout ce qui reste à virer fait un seul net. */
	public function testWithoutDeclaration(): void {

		$this->eachCase([
			'virement absent' => [100.0, 30.0, ['virer'], ['44551' => -70.0]],
			'vente tardive, à payer' => [100.0, 30.0, ['virer', 20.0, 'virer'], ['44551' => -90.0]],
			'vente tardive, en crédit' => [30.0, 100.0, ['virer', 20.0, 'virer'], ['44567' => 50.0]],
			'une dette remplace un crédit' => [100.0, 110.0, ['virer', 20.0, 'virer'], ['44551' => -10.0]],
			'les comptes se compensent' => [100.0, 110.0, ['virer', 10.0, 'virer'], []],
			'remboursement choisi' => [30.0, 100.0, ['virer en remboursement', 20.0, 'virer'], ['44583' => 50.0]],
			'avoir tardif' => [100.0, 30.0, ['virer', -5.0, 'virer'], ['44551' => -65.0]],
			'vente tardive virée, puis avoir' => [100.0, 30.0, ['virer', 20.0, 'virer', -5.0, 'virer'], ['44551' => -85.0]],
		]);

	}

	/** La déclaration de décembre est comptabilisée le 5 janvier 2027 : sa TVA reste à 2026, le virement ne prend que la suite. */
	public function testLiquidatedAfterTheYear(): void {

		$this->eachCase([
			'rien d\'autre' => [100.0, 30.0, ['déposer', 'comptabiliser', 'virer'], ['44571' => -100.0, '44566' => 30.0]],
			'vente tardive' => [100.0, 30.0, ['déposer', 'comptabiliser', 20.0, 'virer'], ['44571' => -100.0, '44566' => 30.0, '44551' => -20.0]],
			'20 virés, puis vente de 5' => [100.0, 30.0, ['déposer', 'comptabiliser', 20.0, 'virer', 5.0, 'virer'], ['44571' => -100.0, '44566' => 30.0, '44551' => -25.0]],
			'20 virés, puis vente de 10' => [100.0, 30.0, ['déposer', 'comptabiliser', 20.0, 'virer', 10.0, 'virer'], ['44571' => -100.0, '44566' => 30.0, '44551' => -30.0]],
			'20 virés, puis avoir de 5' => [100.0, 30.0, ['déposer', 'comptabiliser', 20.0, 'virer', -5.0, 'virer'], ['44571' => -100.0, '44566' => 30.0, '44551' => -15.0]],
			'avoir tardif' => [100.0, 30.0, ['déposer', 'comptabiliser', -5.0, 'virer'], ['44571' => -100.0, '44566' => 30.0, '44567' => 5.0]],
			'en crédit, vente tardive' => [30.0, 100.0, ['déposer', 'comptabiliser', 20.0, 'virer'], ['44571' => -30.0, '44566' => 100.0, '44551' => -20.0]],
			'virée avant, puis vente tardive' => [100.0, 30.0, ['déposer', 'virer', 'comptabiliser malgré le virement', 20.0, 'virer'], ['44571' => -100.0, '44566' => 30.0, '44551' => -20.0]],
			'comptabilisée dans l\'exercice, vente tardive' => [100.0, 30.0, ['déposer', 'comptabiliser en 2026', 20.0, 'virer'], ['44551' => -90.0]],
		]);

	}

	/**
	 * Sur les débits, la TVA d'une facture pas encore réglée est constatée par une pièce seule, 44588 au débit et 44571 au
	 * crédit : avant le dépôt elle suit le déclaré, après elle va à part. Le 44588 garde les 20,00 jusqu'au règlement.
	 */
	public function testVatOfAnUnpaidInvoice(): void {

		foreach([
			'avant le dépôt, à payer' => [100.0, 30.0, ['taxer une facture', 'déposer', 'virer'], ['44551' => -90.0]],
			'avant le dépôt, en crédit' => [30.0, 100.0, ['taxer une facture', 'déposer', 'virer'], ['44567' => 50.0]],
			'après le dépôt, à payer' => [100.0, 30.0, ['déposer', 'taxer une facture', 'virer'], ['44551' => -90.0]],
			'après le dépôt, en crédit' => [30.0, 100.0, ['déposer', 'taxer une facture', 'virer'], ['44551' => -20.0, '44567' => 70.0]],
			'après le virement, en crédit' => [30.0, 100.0, ['déposer', 'virer', 'taxer une facture', 'virer'], ['44551' => -20.0, '44567' => 70.0]],
			'avant le dépôt, comptabilisée en janvier' => [100.0, 30.0, ['taxer une facture', 'déposer', 'comptabiliser', 'virer'], ['44571' => -120.0, '44566' => 30.0]],
			'après le dépôt, comptabilisée en janvier' => [100.0, 30.0, ['déposer', 'comptabiliser', 'taxer une facture', 'virer'], ['44571' => -100.0, '44566' => 30.0, '44551' => -20.0]],
		] as $label => $case) {

			$this->eachCase([$label => $case]);
			$this->assertEquals(20.0, $this->balance($this->eFinancialYear, \account\AccountSetting::VAT_SELL_PENDING_CLASS), $label.', la TVA attend le règlement');

		}

	}

	/** Novembre (40 et 10) est comptabilisé dans l'exercice, décembre en janvier : le virement prend ce que novembre a laissé. */
	public function testNovemberLeavesSomething(): void {

		$this->eachCase([
			'vente de novembre après les deux dépôts' => [100.0, 30.0, ['novembre', 'déposer', 'comptabiliser', 20.0, 'virer'], ['44571' => -100.0, '44566' => 30.0, '44551' => -50.0]],
			'un centime' => [100.0, 30.0, ['novembre', 'déposer', 'comptabiliser', 0.01, 'virer'], ['44571' => -100.0, '44566' => 30.0, '44551' => -30.01]],
			'vente et achat' => [100.0, 30.0, ['novembre', 'déposer', 'comptabiliser', 20.0, 'acheter 5', 'virer'], ['44571' => -100.0, '44566' => 30.0, '44551' => -45.0]],
			'vente de novembre que décembre rattrape' => [100.0, 30.0, ['novembre', 20.0, 'déposer', 'comptabiliser', 'virer'], ['44571' => -120.0, '44566' => 30.0, '44551' => -30.0]],
		], '2026-11-20');

	}

	/** Clos une première fois, le virement est validé : une seconde écriture ne prend que la différence. */
	public function testValidatedTransfer(): void {

		$this->eachCase([
			'vente tardive' => [100.0, 30.0, ['déposer', 'virer', 'clore et rouvrir', 20.0, 'virer'], ['44551' => -90.0]],
			'une dette s\'ajoute au crédit' => [100.0, 110.0, ['déposer', 'virer', 'clore et rouvrir', 20.0, 'virer'], ['44551' => -20.0, '44567' => 10.0]],
			'sans déclaration' => [100.0, 30.0, ['virer', 'clore et rouvrir', 20.0, 'virer'], ['44551' => -90.0]],
			'sans déclaration, une dette remplace un crédit' => [100.0, 110.0, ['virer', 'clore et rouvrir', 20.0, 'virer'], ['44551' => -10.0]],
			'la seconde écriture se remplace' => [100.0, 30.0, ['déposer', 'virer', 'clore et rouvrir', 20.0, 'virer', 5.0, 'virer'], ['44551' => -95.0]],
		], transfers: 2);

		$this->eachCase([
			'rouvert deux fois' => [100.0, 30.0, ['déposer', 'virer', 'clore et rouvrir', 20.0, 'virer', 'clore et rouvrir', 5.0, 'virer'], ['44551' => -95.0]],
		], transfers: 3);

	}

	/** La vente est annulée après le virement : son inverse est proposé, et le virement reste. */
	public function testNothingLeftToTransfer(): void {

		$this->eachCase([
			'à payer' => [100.0, 0.0, ['virer', -100.0, 'virer'], []],
			'en crédit' => [0.0, 100.0, ['virer', 'rendre l\'achat', 'virer'], []],
			'en remboursement' => [0.0, 100.0, ['virer en remboursement', 'rendre l\'achat', 'virer'], []],
			'vente et achat' => [100.0, 30.0, ['virer', -100.0, 'rendre l\'achat', 'virer'], []],
			'vente supprimée' => [100.0, 0.0, ['virer', 'supprimer la vente', 'virer'], []],
			'arrondi à 100' => [100.4, 0.0, [['44551000', 100.0], 'virer', -100.4, 'virer'], []],
			'virement validé' => [100.0, 0.0, ['virer', 'clore et rouvrir', -100.0, 'virer'], []],
			'virement validé, puis vente' => [100.0, 0.0, ['virer', 'clore et rouvrir', -100.0, 'virer', 20.0, 'virer'], ['44551' => -20.0]],
			'virement validé et complété, puis tout annulé' => [100.0, 0.0, ['virer', 'clore et rouvrir', 20.0, 'virer', -120.0, 'virer'], []],
			'virée avant la liquidation de janvier' => [100.0, 30.0, ['déposer', 'virer', 'comptabiliser malgré le virement', 'virer'], ['44571' => -100.0, '44566' => 30.0]],
			'puis tout annulé une seconde fois' => [100.0, 0.0, ['virer', -100.0, 'virer', 20.0, 'virer', -20.0, 'virer'], []],
		], transfers: 2);

		// Une vente de plus : un seul virement remplace le premier et son inverse
		$this->eachCase([
			'puis vente' => [100.0, 0.0, ['virer', -100.0, 'virer', 20.0, 'virer'], ['44551' => -20.0]],
			'puis achat' => [100.0, 0.0, ['virer', -100.0, 'virer', 'acheter 5', 'virer'], ['44567' => 5.0]],
			'puis vente, sans enregistrer l\'inverse' => [100.0, 0.0, ['virer', -100.0, 20.0, 'virer'], ['44551' => -20.0]],
			'la même vente revient' => [100.0, 0.0, ['virer', -100.0, 'virer', 100.0, 'virer'], ['44551' => -100.0]],
			'puis liquidation de janvier et vente' => [100.0, 30.0, ['déposer', 'virer', 'comptabiliser malgré le virement', 'virer', 20.0, 'virer'], ['44571' => -100.0, '44566' => 30.0, '44551' => -20.0]],
		]);

		$this->eachCase([
			'l\'inverse validé, puis vente' => [100.0, 0.0, ['virer', -100.0, 'virer', 'clore et rouvrir', 20.0, 'virer'], ['44551' => -20.0]],
		], transfers: 3);

	}

	/** La déclaration garde ses 100 à payer, l'avoir qui la suit va au crédit à reporter. */
	public function testCreditNoteOfAWholeDeclaration(): void {

		$this->eachCase([
			'après le virement' => [100.0, 0.0, ['déposer', 'virer', -100.0, 'virer'], ['44551' => -100.0, '44567' => 100.0]],
			'sans premier virement' => [100.0, 0.0, ['déposer', -100.0, 'virer'], ['44551' => -100.0, '44567' => 100.0]],
			'puis vente' => [100.0, 0.0, ['déposer', 'virer', -100.0, 'virer', 20.0, 'virer'], ['44551' => -100.0, '44567' => 80.0]],
		]);

		$this->eachCase([
			'virement validé' => [100.0, 0.0, ['déposer', 'virer', 'clore et rouvrir', -100.0, 'virer'], ['44551' => -100.0, '44567' => 100.0]],
		], transfers: 2);

	}

	/** L'inverse se lit contre les soldes d'aujourd'hui, avec les titres et le bouton du virement. */
	public function testTheReverseIsShown(): void {

		$this->play('inverse', 100.0, 0.0, ['virer', -100.0]);

		$this->assertEquals(['44571000' => -100.0, '44551000' => 100.0], $this->getEntry('inverse'), 'l\'inverse du virement est proposé');

		$check = $this->getVatCheck('inverse');
		$this->assertEquals([[100.0, 0.0], [-100.0, 0.0]], array_map(fn($accountLabel) => [$check['accounts'][$accountLabel]['before'], $check['accounts'][$accountLabel]['after']], ['44571000', '44551000']), 'les soldes avant et après l\'inverse');
		$this->assertEquals([TRUE, FALSE, TRUE, FALSE, TRUE], $this->getLabelsShown($check), 'l\'écran propose l\'inverse');
		$this->assertFalse($check['accounts']['44551000']['wasAlreadyMoved'] ?? FALSE, 'le solde du virement n\'est pas pris pour un solde antérieur');

		$this->assertTrue($this->recordProposed('inverse'), 'l\'inverse est enregistré');

		$check = $this->getVatCheck('inverse');
		$this->assertEquals([FALSE, TRUE, FALSE, TRUE, FALSE], $this->getLabelsShown($check), 'l\'écran montre les écritures passées et le solde actuel');
		$this->assertEquals([0, 0], $this->countInAccounts($check, [s("Avant les écritures"), s("jamais mouvementé")]), 'aucun solde n\'est donné pour celui d\'avant, aucun compte pour jamais mouvementé');
		// Le virement a crédité le 44551 et son inverse l'a débité : l'écran montre les deux écritures sous ce tableau
		$this->assertEquals([[0.0, TRUE], [0.0, TRUE]], array_map(fn($accountLabel) => [$check['accounts'][$accountLabel]['before'], $check['accounts'][$accountLabel]['moved']], ['44571000', '44551000']), 'les deux comptes sont soldés, et ont été mouvementés');
		$this->assertEquals([], ClosingLib::getVatEntryLines($check, ReconciliationLib::VAT_REPORT), 'un second clic n\'écrit rien');

		// Le crédit remplacé par une dette, puis tout annulé : le 44567 et le 44551 n'ont que les virements
		$this->play('deux inverses', 100.0, 110.0, ['virer', 'clore et rouvrir', 20.0, 'virer', -120.0, 'rendre l\'achat']);
		$check = $this->getVatCheck('deux inverses');
		$this->assertEquals([TRUE, TRUE], [$check['accounts']['44551000']['moved'], $check['accounts']['44567000']['moved']], 'l\'inverse proposé, les deux comptes d\'arrivée ont été mouvementés');
		$this->assertTrue($this->recordProposed('deux inverses'), 'l\'inverse des deux virements est enregistré');
		$this->assertEquals([0, 0], $this->countInAccounts($this->getVatCheck('deux inverses'), [s("Avant les écritures"), s("jamais mouvementé")]), 'l\'inverse enregistré, aucun compte n\'est jamais mouvementé');

		// Le virement seul : le 44551 n'avait jamais servi avant lui
		$this->play('virement seul', 100.0, 0.0, ['virer']);
		$check = $this->getVatCheck('virement seul');
		$this->assertEquals([1, 1, 1], $this->countInAccounts($check, [s("Avant les écritures"), s("jamais mouvementé"), s("Solde actuel")]), 'le virement seul garde ses deux colonnes');
		$this->assertEquals([[TRUE, 0.0], [FALSE, -100.0]], array_map(fn($accountLabel) => [$check['accounts'][$accountLabel]['moved'], $check['accounts'][$accountLabel]['after']], ['44571000', '44551000']), 'le 44551 n\'avait pas servi avant le virement');

		$this->play('virée, puis liquidée en janvier', 100.0, 30.0, ['déposer', 'virer', 'comptabiliser malgré le virement']);
		$check = $this->getVatCheck('virée, puis liquidée en janvier');
		$this->assertEquals([[0.0, TRUE], [0.0, TRUE]], array_map(fn($accountLabel) => [$check['accounts'][$accountLabel]['before'], $check['accounts'][$accountLabel]['moved']], ['44571000', '44566000']), 'soldés par le virement, le 44571 et le 44566 ont bien été mouvementés');

		$this->play('inverse d\'un virement validé', 100.0, 0.0, ['virer', 'clore et rouvrir', -100.0, 'virer']);
		$this->assertEquals([], ClosingLib::getVatEntryLines($this->getVatCheck('inverse d\'un virement validé'), ReconciliationLib::VAT_REPORT), 'un second clic n\'écrit rien quand le virement est validé');

	}

	/** Deux onglets : le virement est supprimé dans l'un, son inverse enregistré dans l'autre. */
	public function testTheTransferIsDeletedInAnotherTab(): void {

		$this->play('supprimé d\'abord', 100.0, 0.0, ['virer', -100.0]);
		$this->deleteTransfer();
		$this->assertYear([], 'supprimé d\'abord');

		// Tous les comptes sont soldés : le point a disparu, et la page n'a plus rien à enregistrer
		$eFinancialYear = FinancialYearLib::getById($this->eFinancialYear['id']);
		$checks = ClosingLib::getChecks($this->eStructure, $eFinancialYear, ClosingLib::getChecksData($this->eStructure, $eFinancialYear));
		$this->assertFalse(in_array(ReconciliationLib::CHECK_VAT, array_column($checks, 'key'), TRUE), 'supprimé d\'abord, l\'inverse n\'est plus à enregistrer');

		$this->play('inverse d\'abord', 100.0, 0.0, ['virer', -100.0, 'virer']);
		$this->deleteTransfer();
		$this->assertYear(['44571' => -100.0, '44551' => 100.0], 'inverse d\'abord');
		$this->assertTrue($this->recordProposed('inverse d\'abord'), 'inverse d\'abord, l\'inverse resté seul est annulé à son tour');
		$this->assertYear([], 'inverse d\'abord, enregistré');

	}

	/** L'écriture calculée contre des virements qui ne sont plus ceux du journal est refusée, le journal inchangé. */
	public function testTransferChangedSinceTheReading(): void {

		foreach([
			'validé' => [['virer', 20.0], fn() => $this->closeAndReopen('validé')],
			'ajouté' => [[], fn() => $this->recordProposed('ajouté')],
			'supprimé' => [['virer', -100.0], fn() => $this->deleteTransfer()],
			'remplacé' => [['virer', 20.0], fn() => $this->recordProposed('remplacé')],
			'modifié' => [['virer', -100.0], fn() => \journal\Operation::model()->whereFinancialYear($this->eFinancialYear)->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_RECONCILIATION)->update(['amount' => 90.0])],
		] as $label => [$steps, $change]) {

			$this->play($label, 100.0, 0.0, $steps);

			$check = $this->getVatCheck($label);
			// La ligne du 44567 est libre : le refus de lockEntry(), qui ne lit que la sienne, ne joue pas
			$eReconciliation = ReconciliationLib::getEntryHolder($this->eFinancialYear, ReconciliationLib::CHECK_VAT, '44567000');

			$change();
			$this->requireTransaction();

			$before = [$this->getBalances($this->eFinancialYear), $this->countTransfers()];
			$failName = NULL;

			try {
				ReconciliationLib::writeEntry(FinancialYearLib::getById($this->eFinancialYear['id']), $eReconciliation, $check['entry'], 'TVA du cas', $check['keptHashes'], $check['written']);
			} catch(\FailAction $e) {
				$failName = $e->getMessage();
			}

			$this->requireTransaction();
			$this->assertTrue(str_contains((string)$failName, 'entryStale'), $label.' depuis la lecture, l\'écriture est refusée : '.$failName);
			$this->assertEquals($before, [$this->getBalances($this->eFinancialYear), $this->countTransfers()], $label.' depuis la lecture, le journal n\'a pas changé');

		}

	}

	/** Le premier virement du point, retiré avec la ligne qui le désigne. */
	private function deleteTransfer(): void {

		$this->requireTransaction();

		$eReconciliation = ReconciliationLib::getEntryHolder($this->eFinancialYear, ReconciliationLib::CHECK_VAT, '44551000');
		$this->assertTrue($eReconciliation['hash'] !== NULL, 'le virement est au journal');

		\journal\OperationLib::deleteClosingEntry($eReconciliation['hash']);
		$eReconciliation['hash'] = NULL;
		ReconciliationLib::update($eReconciliation, ['hash']);

	}

	/** La seconde écriture ne reprend ni les 100 ni les 30 que la première a virés. */
	public function testTheSecondEntryOnlyHoldsTheDifference(): void {

		$this->play('complément', 100.0, 30.0, ['déposer', 'virer', 'clore et rouvrir', 20.0]);

		$this->assertEquals(['44571000' => 20.0, '44551000' => -20.0], $this->getEntry('complément'), 'la vente seule est proposée');

	}

	/** L'écran montre l'écriture entière, et les soldes d'avant sans le virement passé. */
	public function testTheWholeEntryIsProposed(): void {

		$this->play('entière', 100.0, 30.0, ['déposer', 'virer', 20.0]);

		$this->assertEquals(['44571000' => 120.0, '44566000' => -30.0, '44551000' => -90.0], $this->getEntry('entière'), 'l\'écriture entière est proposée');

		$check = $this->getVatCheck('entière');
		$this->assertEquals([[-120.0, 0.0], [30.0, 0.0], [0.0, -90.0]], array_map(fn($accountLabel) => [$check['accounts'][$accountLabel]['before'], $check['accounts'][$accountLabel]['after']], ['44571000', '44566000', '44551000']), 'les soldes avant et après');

		$this->assertEquals([TRUE, FALSE, TRUE, FALSE, TRUE], $this->getLabelsShown($check), 'l\'écran annonce une proposition');

		$this->assertTrue($this->recordProposed('entière'), 'l\'écriture entière est enregistrée');
		$this->assertEquals([FALSE, TRUE, FALSE, TRUE, FALSE], $this->getLabelsShown($this->getVatCheck('entière')), 'à jour, l\'écran montre l\'écriture passée et le solde actuel');

	}

	/** Comptabilisée en janvier, la déclaration laisse des soldes que l'introduction n'attribue plus à une période oubliée. */
	public function testTheIntroductionOfALiquidatedDeclaration(): void {

		foreach([
			'comptabilisée en janvier' => [['déposer', 'comptabiliser'], FALSE],
			'comptabilisée en janvier, vente tardive' => [['déposer', 'comptabiliser', 20.0], FALSE],
			'pas encore comptabilisée' => [['déposer'], TRUE],
			'comptabilisée en 2026' => [['déposer', 'comptabiliser en 2026'], TRUE],
			'sans déclaration' => [[], TRUE],
		] as $label => [$steps, $isExpected]) {

			$this->play($label, 100.0, 30.0, $steps);

			$check = $this->getVatCheck($label);
			$detail = FinancialYearUi::getCheckDetail($check, FinancialYearLib::getById($this->eFinancialYear['id']));

			$this->assertEquals([TRUE, $isExpected], [str_contains($detail, 'Après chaque déclaration'), str_contains($detail, 'pas encore comptabilisée')], $label.', l\'introduction');

		}

	}

	/** @return list<bool> */
	private function getLabelsShown(array $check): array {

		$eFinancialYear = FinancialYearLib::getById($this->eFinancialYear['id']);
		$html = new FinancialYearUi()->closeChecks($this->eStructure, $eFinancialYear, [$check], ClosingLib::summarizeChecks([$check]), withPhases: FALSE, checkRequested: ReconciliationLib::CHECK_VAT);

		return array_map(fn($label) => str_contains($html, $label), [
			s("Écritures proposées"),
			s("Écritures passées"),
			s("Après les écritures proposées"),
			s("Solde actuel"),
			s("Réenregistrer ces écritures"),
		]);

	}

	/** @return list<int> Combien de fois chaque texte est dans le tableau des soldes */
	private function countInAccounts(array $check, array $texts): array {

		$eFinancialYear = FinancialYearLib::getById($this->eFinancialYear['id']);
		$html = new FinancialYearUi()->closeChecks($this->eStructure, $eFinancialYear, [$check], ClosingLib::summarizeChecks([$check]), withPhases: FALSE, checkRequested: ReconciliationLib::CHECK_VAT);
		$html = strstr($html, s("Soldes des comptes de TVA"));
		$table = strstr($html, '</table>', TRUE);

		return array_map(fn($text) => substr_count($table, $text), $texts);

	}

	/** Novembre et décembre sont déposés et attendent leur comptabilisation. */
	public function testTwoFiledDeclarations(): void {

		foreach([
			'novembre doit 30, décembre a 70 de crédit' => [[40.0, 10.0], [30.0, 100.0], ['44551' => -30.0, '44567' => 70.0]],
			'novembre a 70 de crédit, décembre en impute 30' => [[30.0, 100.0], [40.0, 10.0], ['44567' => 40.0]],
		] as $label => [$november, $december, $expected]) {

			$this->start(...array_slice(self::FORMS['CA3 mensuelle'], 0, 3));
			$this->writeSale('2026-11-05', $november[0]);
			$this->writePurchase('2026-11-08', $november[1]);
			$this->declareForm(\vat\Declaration::CA3, self::NOVEMBER);
			$this->writeSale('2026-12-05', $december[0]);
			$this->writePurchase('2026-12-08', $december[1]);
			$this->declareForm(\vat\Declaration::CA3, self::DECEMBER);

			$this->assertTrue($this->recordProposed($label), $label.', le virement est passé');
			$this->assertYear($expected, $label);

		}

	}

	/**
	 * Novembre est liquidé à la main : le crédit de décembre et la vente tardive se compensent, 50 au lieu de 70 et 20. La
	 * déclaration de janvier reprend les 70 et déclare les 20, sans charge ni produit, et le virement de 2027 solde le reste.
	 */
	public function testNovemberLiquidatedByHand(): void {

		$label = 'novembre à la main';

		$this->start(...array_slice(self::FORMS['CA3 mensuelle'], 0, 3));
		$this->writeSale('2026-11-05', 40.0);
		$this->writePurchase('2026-11-08', 10.0);
		$eDeclaration = $this->declareForm(\vat\Declaration::CA3, self::NOVEMBER);
		$this->write('2026-12-15', [['44571', 40.0], ['44566', -10.0], ['44551', -30.0]]);
		\vat\Declaration::model()->update($eDeclaration, ['accountedWithOperations' => FALSE]);
		$this->write('2026-12-24', [['44551', 30.0], ['512', -30.0]]);

		$this->writeSale('2026-12-05', 30.0);
		$this->writePurchase('2026-12-08', 100.0);
		$this->declareForm(\vat\Declaration::CA3, self::DECEMBER);
		$this->writeSale('2026-12-20', 20.0);
		$this->assertTrue($this->recordProposed($label), $label.', le virement est passé');
		$this->assertYear(['44567' => 50.0], $label);
		$this->closeAndOpen($label);

		$this->writeSale('2027-01-12', 50.0, $this->eFinancialYearNext);
		$eDeclaration = $this->declareForm(\vat\Declaration::CA3, ['2027-01-01', '2027-01-31'], eFinancialYear: $this->eFinancialYearNext);
		$this->assertEquals([70.0, 70.0], [(float)$eDeclaration['data']['8001'], (float)$eDeclaration['data']['16-number']], $label.', janvier reprend 70 de crédit et déclare 50 et 20');
		$this->assertEquals([], $this->account($eDeclaration, '2027-02-10'), $label.', janvier est comptabilisé');

		$this->eFinancialYear = $this->eFinancialYearNext;
		$this->assertYear(['44571' => 20.0, '44567' => -20.0], $label.', janvier comptabilisé');
		$this->assertEquals(0.0, $this->balance($this->eFinancialYear, '658'), $label.', aucune charge');

		$this->setClock('2028-01-05 10:00:00');
		$this->assertTrue($this->recordProposed($label.', 2027'), $label.', le virement de 2027 est passé');
		$this->assertYear([], $label.', 2027 viré');

	}

	/** Le dépôt de décembre rattache et valide le virement passé avant lui, qui ne déclare rien : la vente tardive va à part. */
	public function testTransferTakenByADeposit(): void {

		$this->eachCase([
			'virement avant le dépôt, à payer' => [100.0, 30.0, ['virer', 'déposer', 20.0, 'virer'], ['44551' => -90.0]],
			'virement avant le dépôt, en crédit' => [30.0, 100.0, ['virer', 'déposer', 20.0, 'virer'], ['44551' => -20.0, '44567' => 70.0]],
		], transfers: 2);

		[$cerfa, $vatSystem, $vatFrequency, $period] = self::FORMS['CA3 trimestrielle'];

		$this->start($cerfa, $vatSystem, $vatFrequency);
		$this->writeSale('2026-11-05', 30.0);
		$this->writePurchase('2026-12-08', 100.0);
		$this->assertTrue($this->recordProposed('trimestre'), 'trimestre, le virement est passé avant le dépôt');
		$this->declareForm($cerfa, $period);
		$this->writeSale('2026-12-20', 20.0);
		$this->assertTrue($this->recordProposed('trimestre, vente tardive'), 'trimestre, la vente est virée');
		$this->assertYear(['44551' => -20.0, '44567' => 70.0], 'trimestre');

	}

	/** Janvier est déposé avant le virement de 2026 : la vente tardive qu'il prend reste à part de ce que décembre a déclaré. */
	public function testLateSaleTakenByTheNextYear(): void {

		$this->eachCase([
			'janvier déposé, à payer' => [100.0, 30.0, ['déposer', 20.0, 'déposer janvier', 'virer'], ['44551' => -90.0]],
			'janvier déposé, en crédit' => [30.0, 100.0, ['déposer', 20.0, 'déposer janvier', 'virer'], ['44551' => -20.0, '44567' => 70.0]],
		]);

	}

	/** 2026 est viré et clos, janvier 2027 est déposé puis comptabilisé, 2026 est rouvert : le virement reste juste. */
	public function testReopenedAfterTheNextDeposit(): void {

		foreach([
			'à payer' => [100.0, 30.0, 0.0, FALSE],
			'en crédit' => [30.0, 100.0, 0.0, FALSE],
			'à payer, vente tardive' => [100.0, 30.0, 20.0, FALSE],
			'en crédit, vente tardive' => [30.0, 100.0, 20.0, FALSE],
			'à payer, janvier comptabilisé' => [100.0, 30.0, 0.0, TRUE],
			'en crédit, janvier comptabilisé' => [30.0, 100.0, 0.0, TRUE],
		] as $case => [$collected, $deductible, $late, $isAccounted]) {

			$label = 'rouvert, '.$case;

			$this->play($label, $collected, $deductible, ($late === 0.0) ? ['déposer', 'virer'] : ['déposer', $late, 'virer']);
			$this->closeAndOpen($label);
			$this->declareJanuary($label, $isAccounted);
			$this->reopen();

			$this->assertEquals([], $this->getEntry($label), $label.', rien n\'est à refaire');

		}

	}

	/** Décembre et janvier sont comptabilisés sans virement : l'à-nouveau de 2027 répète le solde de 2026, il n'est pas une liquidation. */
	public function testOpeningOfTheNextYear(): void {

		$this->play('à-nouveau', 100.0, 30.0, ['déposer', 'comptabiliser', 20.0]);
		$this->closeAndOpen('à-nouveau');
		$this->declareJanuary('à-nouveau', TRUE);
		$this->reopen();

		$this->assertEquals([], $this->getEntry('à-nouveau'), 'à-nouveau, tout est passé par décembre et janvier');

	}

	/** L'à-nouveau de 2027 est saisi avant la clôture de 2026 : pris par janvier, il répète 2026 sans rien en liquider. */
	public function testOpeningWrittenByHand(): void {

		$label = 'à-nouveau saisi';

		$this->play($label, 100.0, 30.0, ['déposer', 20.0]);
		$this->writeOpening('2027-01-01', 120.0, 30.0, $this->eFinancialYearNext);
		$this->declareJanuary($label, TRUE);

		$this->assertTrue($this->recordProposed($label), $label.', le virement est passé');
		$this->assertYear(['44571' => -20.0, '44551' => -70.0], $label);

	}

	/** L'extourne de l'ouverture, dans le même journal, est un mouvement de janvier que sa liquidation solde. */
	public function testReversalOfTheOpening(): void {

		$label = 'extourne';

		$this->play($label, 100.0, 30.0, ['déposer', 'comptabiliser', 20.0]);
		$this->writeSale('2027-01-01', -10.0, $this->eFinancialYearNext);

		$mOperationReversal = \journal\Operation::model()->whereFinancialYear($this->eFinancialYearNext)->whereDate('2027-01-01');
		$this->assertEquals(3, $mOperationReversal->update([
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED),
			'journalCode' => $this->getJournalBilan(),
		]), $label.', la pièce a la lettre et le journal de l\'ouverture');

		$this->declareJanuary($label, TRUE);
		$this->assertEquals([-30.0, 120.0], [$this->balance($this->eFinancialYearNext, '44566'), $this->balance($this->eFinancialYearNext, '44571')], $label.', janvier solde ses 90 et la vente tardive');
		$this->assertEquals([], $this->getEntry($label), $label.', rien n\'est à virer');

	}

	/** Une structure coche « de bilan » un journal de tous les jours : sa vente du 12 janvier est un mouvement que janvier solde. */
	public function testSaleInAnOpeningJournalAfterTheFirstDay(): void {

		$label = 'vente au journal de bilan';

		$this->play($label, 100.0, 30.0, ['déposer', 'comptabiliser', 20.0]);
		$this->writeSale('2027-01-12', 50.0, $this->eFinancialYearNext);

		$this->assertEquals(3, \journal\Operation::model()
			->whereFinancialYear($this->eFinancialYearNext)
			->whereDate('2027-01-12')
			->update(['journalCode' => $this->getJournalBilan()]), $label.', la vente du 12 janvier y est');

		$this->declareJanuary($label, TRUE);
		$this->assertEquals([-30.0, 120.0], [$this->balance($this->eFinancialYearNext, '44566'), $this->balance($this->eFinancialYearNext, '44571')], $label.', janvier solde ses 150 et la vente tardive');
		$this->assertEquals([], $this->getEntry($label), $label.', rien n\'est à virer');

	}

	/** Le bilan d'ouverture tel que la structure le saisit, sans la marque de l'à-nouveau calculé. */
	private function writeOpening(string $date, float $collected, float $deductible, FinancialYear $eFinancialYear): void {

		$journalCode = $this->getJournalBilan()['id'];

		$this->write($date, [
			['44571', -$collected, ['journalCode' => $journalCode]],
			['44566', $deductible, ['journalCode' => $journalCode]],
			['512', $collected - $deductible, ['journalCode' => $journalCode]],
		], $eFinancialYear);

		$this->assertEquals([0, 3], [
			\journal\Operation::model()->whereFinancialYear($eFinancialYear)->whereDate($date)->whereIsOpening(TRUE)->count(),
			\journal\Operation::model()->whereFinancialYear($eFinancialYear)->whereDate($date)->whereJournalCode($journalCode)->count(),
		], 'l\'à-nouveau saisi est au journal de bilan, sans marque');

	}

	private function getJournalBilan(): \journal\JournalCode {

		$eJournalCode = \journal\JournalCodeLib::getForBilan()->first() ?? new \journal\JournalCode();
		$this->assertDecorPresent($eJournalCode->notEmpty(), 'un journal de bilan');

		return $eJournalCode;

	}

	/** L'à-nouveau de l'exercice et la liquidation de l'année d'avant se compensent, où qu'elle soit passée : 2026 n'a déclaré que les siens. */
	public function testOpeningTakenByTheAnnualDeposit(): void {

		foreach([
			'2025 comptabilisée en mai 2026' => [0.0, '2026-05-10', ['44551' => -100.0], FALSE],
			// La CA12 de 2026 déduit l'achat de 2025 oublié : 55 à payer
			'achat de 2025 oublié' => [15.0, '2026-05-10', ['44551' => -85.0], FALSE],
			// La liquidation de 2025 est en 2027 : les 50 et les 20 l'attendent
			'2025 comptabilisée en février 2027' => [0.0, '2027-02-10', ['44571' => -50.0, '44566' => 20.0, '44551' => -70.0], FALSE],
			'à-nouveau saisi, 2025 comptabilisée en mai 2026' => [0.0, '2026-05-10', ['44551' => -100.0], TRUE],
		] as $label => [$late, $accountDate, $expected, $isWritten]) {

			$this->start(...array_slice(self::FORMS['CA12'], 0, 3));

			$eFinancialYear = $this->eFinancialYear;
			$this->eFinancialYear = $this->createYear('2025-01-01', '2025-12-31');
			$this->writeSale('2025-06-05', 50.0);
			$this->writePurchase('2025-06-08', 20.0);
			$eDeclaration = $this->declareForm(\vat\Declaration::CA12, ['2025-01-01', '2025-12-31']);
			if($late !== 0.0) {
				$this->writePurchase('2025-12-20', $late);
			}
			if($isWritten) {
				$this->eFinancialYear = $eFinancialYear;
				$this->writeOpening('2026-01-01', 50.0, 20.0, $eFinancialYear);
			} else {
				$this->close($label);
				$this->eFinancialYear = $eFinancialYear;
				FinancialYearLib::openFinancialYear(FinancialYearLib::getById($eFinancialYear['id']), []);
			}
			$this->assertEquals([], $this->account($eDeclaration, $accountDate), $label.', 2025 est comptabilisée');

			$this->writeSale('2026-06-05', 100.0);
			$this->writePurchase('2026-06-08', 30.0);
			$this->declareForm(\vat\Declaration::CA12, self::FORMS['CA12'][3]);
			$this->assertTrue($this->recordProposed($label), $label.', le virement est passé');
			$this->assertYear($expected, $label);

		}

	}

	/** L'à-nouveau pris par une déclaration comptabilisée, ou écrit tard et pris par décembre, ne change pas ce que décembre a déclaré. */
	public function testOpeningOfAMonthlyYear(): void {

		foreach([
			'2026 ouvert en janvier' => ['2026-01-05', '2026-01-08', ['2026-01-01', '2026-01-31'], '2026-02-10', ['44551' => -170.0]],
			'2026 ouvert en décembre' => ['2026-11-05', '2026-11-08', self::NOVEMBER, '2027-01-05', ['44571' => -40.0, '44566' => 10.0, '44551' => -140.0]],
		] as $label => [$saleDate, $purchaseDate, $period, $accountDate, $expected]) {

			$isLate = ($period === self::NOVEMBER);

			$this->start(...array_slice(self::FORMS['CA3 mensuelle'], 0, 3));

			$eFinancialYear = $this->eFinancialYear;
			$eFinancialYearPrevious = $this->createYear('2025-01-01', '2025-12-31');
			$this->eFinancialYear = $eFinancialYearPrevious;
			$this->writeSale('2025-12-05', 100.0);
			$this->writePurchase('2025-12-08', 30.0);
			$eDeclarationPrevious = $this->declareForm(\vat\Declaration::CA3, ['2025-12-01', '2025-12-31']);
			$this->eFinancialYear = $eFinancialYear;
			$this->assertEquals([], $this->account($eDeclarationPrevious, '2026-01-10'), $label.', décembre 2025 est comptabilisée');

			if($isLate === FALSE) {
				$this->openAfter($eFinancialYearPrevious, $label);
			}

			$this->writeSale($saleDate, 40.0);
			$this->writePurchase($purchaseDate, 10.0);
			$eDeclaration = $this->declareForm(\vat\Declaration::CA3, $period);

			if($isLate) {
				$this->openAfter($eFinancialYearPrevious, $label);
			}

			$this->writeSale('2026-12-05', 100.0);
			$this->writePurchase('2026-12-08', 30.0);
			$this->declareForm(\vat\Declaration::CA3, self::DECEMBER);
			$this->assertEquals([], $this->account($eDeclaration, $accountDate), $label.', la première période est comptabilisée');

			$this->assertTrue($this->recordProposed($label), $label.', le virement est passé');
			$this->assertYear($expected, $label);

		}

	}

	/** Décembre 2026 prend l'à-nouveau de 2025, écrit tard, et pas celui de 2026 : la liquidation de janvier 2025 n'a rien à y compenser. */
	public function testOpeningOfAnEarlierYear(): void {

		$label = 'à-nouveau de 2025';

		$this->start(...array_slice(self::FORMS['CA3 mensuelle'], 0, 3));

		$eFinancialYear = $this->eFinancialYear;
		$eFinancialYearFirst = $this->createYear('2024-01-01', '2024-12-31');
		$eFinancialYearPrevious = $this->createYear('2025-01-01', '2025-12-31');

		$this->eFinancialYear = $eFinancialYearFirst;
		$this->writeSale('2024-12-05', 5.0);
		$this->writePurchase('2024-12-08', 5.0);

		$this->eFinancialYear = $eFinancialYearPrevious;
		$this->writeSale('2025-01-05', 40.0);
		$this->writePurchase('2025-01-08', 10.0);
		$eDeclaration = $this->declareForm(\vat\Declaration::CA3, ['2025-01-01', '2025-01-31']);
		$this->assertEquals([], $this->account($eDeclaration, '2026-01-10'), $label.', janvier 2025 est comptabilisé en 2026');
		$this->openAfter($eFinancialYearFirst, $label);

		$this->eFinancialYear = $eFinancialYear;
		$this->writeSale('2026-12-05', 30.0);
		$this->writePurchase('2026-12-08', 100.0);
		$this->declareForm(\vat\Declaration::CA3, self::DECEMBER);
		$this->openAfter($eFinancialYearPrevious, $label);

		$this->assertTrue($this->recordProposed($label), $label.', le virement est passé');
		$this->assertYear(['44551' => -30.0, '44567' => 70.0], $label);

	}

	/** La CA12A de 2027 commence dans l'exercice clos au 31 mars : ses trois premiers mois sont déclarés, la vente tardive non. */
	public function testFiledDeclarationAcrossTheYearEnd(): void {

		$this->startShifted();
		$this->writeSale('2027-02-05', 30.0);
		$this->writePurchase('2027-02-08', 100.0);
		$this->writeSale('2027-06-05', 50.0, $this->eFinancialYearNext);
		$this->declareForm(\vat\Declaration::CA12A, ['2027-01-01', '2027-12-31']);
		$this->writeSale('2027-03-05', 20.0);

		$this->setClock('2028-02-05 10:00:00');
		$this->assertTrue($this->recordProposed('à cheval'), 'à cheval, le virement est passé');
		$this->assertYear(['44551' => -20.0, '44567' => 70.0], 'à cheval');

	}

	/**
	 * La CA12A de 2026 est à cheval sur le début de l'exercice, dont l'à-nouveau écrit tard est pris par celle de 2027. Ni
	 * l'arrondi à l'euro, ni un crédit repris de 2025 ne changent ce que celle de 2027 a déclaré.
	 */
	public function testLiquidatedDeclarationAcrossTheYearStart(): void {

		foreach([
			'montants ronds' => [0.0, 50.0, 40.0, 100.0, ['44571' => -90.0, '44551' => -70.0]],
			'arrondi à l\'euro' => [0.0, 50.4, 40.3, 100.4, ['44571' => -90.7, '44551' => -70.4]],
			'crédit antérieur de 20' => [20.0, 50.0, 40.0, 100.0, ['44571' => -90.0, '44567' => 20.0, '44551' => -70.0]],
			// 2026 reprend 200 de crédit, en emploie 90 et en reporte 110, plus que les 70 dus au titre de 2027
			'crédit antérieur de 200' => [200.0, 50.0, 40.0, 100.0, ['44571' => -90.0, '44567' => 200.0, '44551' => -70.0]],
		] as $case => [$credit, $taxBefore, $taxWithin, $taxNext, $expected]) {

			$label = 'à cheval sur le début, '.$case;

			$eFinancialYearPrevious = $this->startShifted();

			if($credit !== 0.0) {
				$this->writePurchase('2025-06-08', $credit, $eFinancialYearPrevious);
				$eDeclarationPrevious = $this->declareForm(\vat\Declaration::CA12A, ['2025-01-01', '2025-12-31'], eFinancialYear: $eFinancialYearPrevious);
				$this->assertEquals([], $this->account($eDeclarationPrevious, '2026-02-10'), $label.', 2025 est comptabilisée');
				$this->assertEquals($credit, $this->balance($eFinancialYearPrevious, '44567'), $label.', le crédit de 2025 est reporté');
			}

			$this->writeSale('2026-02-05', $taxBefore, $eFinancialYearPrevious);
			$this->writeSale('2026-06-05', $taxWithin);
			$eDeclaration = $this->declareForm(\vat\Declaration::CA12A, ['2026-01-01', '2026-12-31'], eFinancialYear: $eFinancialYearPrevious);
			$this->assertEquals($credit, (float)($eDeclaration['data']['0058'] ?? 0), $label.', 2026 reprend le crédit de 2025');
			$this->openAfter($eFinancialYearPrevious, $label);
			$this->assertEquals([], $this->account($eDeclaration, '2027-05-10'), $label.', 2026 est comptabilisée');

			$this->writeSale('2027-02-05', $taxNext);
			$this->writePurchase('2027-02-08', 30.0);
			$this->declareForm(\vat\Declaration::CA12A, ['2027-01-01', '2027-12-31']);

			$this->setClock('2028-02-05 10:00:00');
			$this->assertTrue($this->recordProposed($label), $label.', le virement est passé');
			$this->assertYear($expected, $label);

		}

	}

	/** Un acompte de 50 s'impute sur la déclaration annuelle déposée : 20 restent dus, et la vente tardive s'y ajoute. */
	public function testDepositOfAFiledDeclaration(): void {

		$this->start(...array_slice(self::FORMS['CA12A'], 0, 3));
		$this->writeSale('2026-06-05', 100.0);
		$this->writePurchase('2026-06-08', 30.0);
		$this->write('2026-07-15', [['44581', 50.0], ['512', -50.0]]);
		$this->declareForm(\vat\Declaration::CA12A, self::FORMS['CA12A'][3]);

		$this->assertTrue($this->recordProposed('acompte'), 'acompte, le virement est passé');
		$this->assertYear(['44551' => -20.0], 'acompte');

		$this->writeSale('2026-12-20', 20.0);
		$this->assertTrue($this->recordProposed('acompte, vente tardive'), 'acompte, la vente est virée');
		$this->assertYear(['44551' => -40.0], 'acompte, vente tardive');

	}

	/** Exercice d'avril à mars : la CA12A de l'année civile est rangée sous l'exercice qui contient le 1er janvier. */
	public function testCivilYearOnAShiftedYear(): void {

		// 2026, comptabilisée en mai 2027 : une vente de février 2027 n'y est pas
		$eFinancialYearPrevious = $this->startShifted();
		$this->writeSale('2026-06-05', 100.0);
		$this->writePurchase('2026-06-08', 30.0);
		$eDeclaration = $this->declareForm(\vat\Declaration::CA12A, ['2026-01-01', '2026-12-31'], eFinancialYear: $eFinancialYearPrevious);
		$this->assertEquals([], $this->account($eDeclaration, '2027-05-10'), '2026, la déclaration est comptabilisée');
		$this->assertEquals([], $this->getEntry('2026'), '2026, rien à virer au 31 mars 2027');

		$this->setClock('2027-05-12 10:00:00');
		$this->writeSale('2027-02-05', 40.0);
		$this->assertTrue($this->recordProposed('2026, vente de février'), '2026, la vente de février est virée');
		$this->assertYear(['44571' => -100.0, '44566' => 30.0, '44551' => -40.0], '2026, vente de février');

		// 2027, comptabilisée en mai 2028 : elle comprend neuf mois de l'exercice suivant
		$this->startShifted();
		$this->writeSale('2027-02-05', 100.0);
		$this->writePurchase('2027-02-08', 30.0);
		$this->writeSale('2027-06-05', 50.0, $this->eFinancialYearNext);
		$this->writePurchase('2027-06-08', 10.0, $this->eFinancialYearNext);
		$eDeclaration = $this->declareForm(\vat\Declaration::CA12A, ['2027-01-01', '2027-12-31']);
		$this->assertEquals([], $this->account($eDeclaration, '2028-05-10'), '2027, la déclaration est comptabilisée');

		$check = $this->getVatCheck('2027');
		$this->assertEquals([], $check['entry'], '2027, rien à virer au 31 mars 2027');
		$this->assertEquals([NULL, NULL], array_column($check['balances'], 'accounting'), '2027, les 110 de la déclaration ne se confrontent pas à cet exercice');

		$this->setClock('2028-05-12 10:00:00');
		$this->writeSale('2027-03-05', 20.0);
		$this->assertTrue($this->recordProposed('2027, vente tardive'), '2027, la vente tardive est virée');
		$this->assertYear(['44571' => -100.0, '44566' => 30.0, '44551' => -20.0], '2027, vente tardive');

	}

	/** Décembre 2025 comptabilisé en janvier 2027, 2025 clos sans virement : sa taxe est aux à-nouveaux de 2026. */
	public function testDeclarationOfThePreviousYear(): void {

		$this->start(...array_slice(self::FORMS['CA3 mensuelle'], 0, 3));

		$eFinancialYear = $this->eFinancialYear;
		$this->eFinancialYear = $this->createYear('2025-01-01', '2025-12-31');
		$this->writeSale('2025-12-05', 100.0);
		$this->writePurchase('2025-12-08', 30.0);
		$eDeclaration = $this->declareForm(\vat\Declaration::CA3, ['2025-12-01', '2025-12-31']);
		$this->close('2025');
		$this->eFinancialYear = $eFinancialYear;
		FinancialYearLib::openFinancialYear(FinancialYearLib::getById($eFinancialYear['id']), []);

		$this->assertYear(['44571' => -100.0, '44566' => 30.0], '2025, sa taxe est reportée');
		$this->assertEquals([], $this->account($eDeclaration, '2027-01-05'), '2025, la déclaration est comptabilisée');
		$this->assertEquals([], $this->getEntry('2025'), '2025, rien à virer');

	}

	/** Janvier rattrape une vente de décembre et est comptabilisé avant la clôture : le virement ne la prend plus. */
	public function testCaughtUpByTheNextDeclaration(): void {

		$this->play('rattrapée', 100.0, 30.0, ['déposer', 'comptabiliser', 20.0]);
		$this->writeSale('2027-01-12', 50.0, $this->eFinancialYearNext);
		$this->writePurchase('2027-01-14', 10.0, $this->eFinancialYearNext);

		$this->assertEquals(['44571000' => 20.0, '44551000' => -20.0], $this->getEntry('rattrapée'), 'avant janvier, la vente est à virer');

		$eDeclaration = $this->declareForm(\vat\Declaration::CA3, ['2027-01-01', '2027-01-31'], eFinancialYear: $this->eFinancialYearNext);
		$this->assertEquals([], $this->account($eDeclaration, '2027-02-10'), 'janvier est comptabilisé');
		$this->assertEquals([], $this->getEntry('rattrapée'), 'après janvier, rien n\'est à virer');

	}

	/**
	 * @param array<string, array{float, float, array, array<string, float>}> $cases TVA collectée, TVA déductible, gestes, soldes de 2026
	 * @param int $transfers Les écritures de virement que 2026 garde
	 */
	private function eachCase(array $cases, string $lateDate = '2026-12-20', int $transfers = 1): void {

		foreach($cases as $label => [$collected, $deductible, $steps, $expected]) {

			$this->play($label, $collected, $deductible, $steps, $lateDate);

			$this->assertYear($expected, $label);
			$this->assertEquals([], $this->getEntry($label), $label.', la clôture ne propose plus rien');

			$hashes = array_filter(ReconciliationLib::getByCheck($this->eFinancialYear, ReconciliationLib::CHECK_VAT)->getColumn('hash'));
			$expectedTransfers = $this->isTransferred ? $transfers : 0;

			$this->assertEquals([$expectedTransfers, $expectedTransfers], [count($hashes), $this->countTransfers()], $label.', aucun virement remplacé ne reste au journal');

		}

	}

	private function declareJanuary(string $label, bool $isAccounted): void {

		$this->writeSale('2027-01-12', 100.0, $this->eFinancialYearNext);
		$eDeclaration = $this->declareForm(\vat\Declaration::CA3, self::JANUARY, eFinancialYear: $this->eFinancialYearNext);

		if($isAccounted) {
			$this->assertEquals([], $this->account($eDeclaration, '2027-02-10'), $label.', janvier est comptabilisé');
		}

	}

	/** Ferme l'exercice d'avant et ouvre celui du cas. */
	private function openAfter(FinancialYear $eFinancialYearPrevious, string $label): void {

		$eFinancialYear = $this->eFinancialYear;
		$this->eFinancialYear = $eFinancialYearPrevious;
		$this->close($label);
		$this->eFinancialYear = $eFinancialYear;

		FinancialYearLib::openFinancialYear(FinancialYearLib::getById($eFinancialYear['id']), []);

	}

	/** Le cas a enregistré au moins un virement. */
	private bool $isTransferred;

	private function play(string $label, float $collected, float $deductible, array $steps, string $lateDate = '2026-12-20'): void {

		$this->start(...array_slice(self::FORMS['CA3 mensuelle'], 0, 3));

		if(in_array('novembre', $steps, TRUE)) {
			$this->writeSale('2026-11-05', 40.0);
			$this->writePurchase('2026-11-08', 10.0);
			$this->assertEquals([], $this->account($this->declareForm(\vat\Declaration::CA3, self::NOVEMBER), '2026-12-15'), $label.', novembre est comptabilisé');
		}

		if($collected !== 0.0) {
			$this->writeSale('2026-12-05', $collected);
		}

		if($deductible !== 0.0) {
			$this->writePurchase('2026-12-08', $deductible);
		}

		$eDeclaration = new \vat\Declaration();
		$this->isTransferred = FALSE;

		foreach($steps as $step) {

			if(is_float($step)) {
				$this->writeSale($lateDate, $step);
				continue;
			}

			if(is_array($step)) {
				$this->state(...$step);
				continue;
			}

			match($step) {
				'novembre' => NULL,
				'déposer' => $eDeclaration = $this->declareForm(\vat\Declaration::CA3, self::DECEMBER),
				'déposer en remboursement' => $eDeclaration = $this->declareForm(\vat\Declaration::CA3, self::DECEMBER, ['8002' => 70.0]),
				'déposer janvier' => $this->declareForm(\vat\Declaration::CA3, self::JANUARY, eFinancialYear: $this->eFinancialYearNext),
				'comptabiliser' => $this->accountInJanuary($eDeclaration, $label),
				'comptabiliser malgré le virement' => $this->accountDespiteTheTransfer($eDeclaration, $label),
				'comptabiliser en 2026' => $this->assertEquals([], $this->account($eDeclaration, '2026-12-31'), $label.', comptabilisée en 2026'),
				'liquider à la main' => $this->write('2026-12-31', [['44571', $collected], ['44566', -$deductible], ['44551', $deductible - $collected]]),
				'taxer une facture' => $this->write('2026-12-18', [[\account\AccountSetting::VAT_SELL_PENDING_CLASS, 20.0], ['44571', -20.0, ['vatRate' => 20.0, 'vatRule' => \journal\Operation::VAT_STD_COLLECTED]]]),
				'rendre l\'achat' => $this->writePurchase($lateDate, -$deductible),
				'supprimer la vente' => $this->deleteSale(),
				'acheter 5' => $this->writePurchase($lateDate, 5.0),
				'virer' => $this->isTransferred = ($this->recordProposed($label) or $this->isTransferred),
				'virer en remboursement' => $this->isTransferred = $this->recordProposed($label, ReconciliationLib::VAT_REFUND),
				'clore et rouvrir' => $this->closeAndReopen($label),
			};

		}

	}

	/** Sans la page du livre-journal : seul le solde qu'elle laisse compte ici. */
	private function deleteSale(): void {

		$this->requireTransaction();

		\journal\Operation::model()
			->whereFinancialYear($this->eFinancialYear)
			->whereDate('2026-12-05')
			->delete();

	}

	private function closeAndReopen(string $label): void {

		if(FinancialYearLib::getById($this->eFinancialYear['id'])['closeDate'] === NULL) {
			$this->close($label);
		} else {
			$this->reclose($label);
		}

		$this->reopen();

	}

	/** L'état que l'ordre inverse laissait : la déclaration comptabilisée par ses écritures alors que 2026 est viré. */
	private function accountDespiteTheTransfer(\vat\Declaration $eDeclaration, string $label): void {

		$eReconciliation = Reconciliation::model()->select(Reconciliation::getSelection())->whereFinancialYear($this->eFinancialYear)->whereCheckKey(ReconciliationLib::CHECK_VAT)->whereHash('!=', NULL)->get();
		$this->assertTrue($eReconciliation->notEmpty(), $label.', le virement a sa ligne de rapprochement');

		Reconciliation::model()->update($eReconciliation, ['hash' => NULL]);
		$this->assertEquals([], $this->account($eDeclaration, '2027-01-05'), $label.', la déclaration est comptabilisée en 2027');
		Reconciliation::model()->update($eReconciliation, ['hash' => $eReconciliation['hash']]);

	}

	/** @return array<string, float> L'écriture proposée, débit positif */
	private function getEntry(string $label): array {

		$entry = [];

		foreach($this->getVatCheck($label)['entry'] as $line) {
			$entry[(string)$line['accountLabel']] = ($line['type'] === \journal\Operation::DEBIT) ? $line['amount'] : -$line['amount'];
		}

		return $entry;

	}

	private function countTransfers(): int {

		return count(\journal\Operation::model()
			->select('hash')
			->whereFinancialYear($this->eFinancialYear)
			->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_RECONCILIATION)
			->group('hash')
			->getColumn('hash'));

	}

	/** L'exercice va d'avril 2026 à mars 2027, entre deux autres, et la TVA se déclare à l'année civile. */
	private function startShifted(): FinancialYear {

		$this->start(...array_slice(self::FORMS['CA12A'], 0, 3));

		FinancialYear::model()->update($this->eFinancialYearNext, ['startDate' => '2027-04-01', 'endDate' => '2028-03-31', 'vatOptionFinancialYear' => FALSE]);
		FinancialYear::model()->update($this->eFinancialYear, ['startDate' => '2026-04-01', 'endDate' => '2027-03-31', 'vatOptionFinancialYear' => FALSE]);
		FinancialYearLib::deleteCache($this->eStructure);

		$this->eFinancialYear = FinancialYearLib::getById($this->eFinancialYear['id']);
		$this->eFinancialYearNext = FinancialYearLib::getById($this->eFinancialYearNext['id']);

		$this->createYear('2028-04-01', '2029-03-31');

		return $this->createYear('2025-04-01', '2026-03-31');

	}

	/** Sans build() : un autre exercice, au régime de celui du cas. */
	private function createYear(string $startDate, string $endDate): FinancialYear {

		$this->requireTransaction();

		$eFinancialYear = new FinancialYear([
			'startDate' => $startDate,
			'endDate' => $endDate,
			'status' => FinancialYear::OPEN,
		] + $this->eFinancialYear->extracts(['accountingMode', 'accountingType', 'vatSystem', 'vatFrequency', 'vatOptionFinancialYear', 'legalCategory', 'taxSystem', 'plan']));
		FinancialYearLib::create($eFinancialYear);
		FinancialYearLib::deleteCache($this->eStructure);

		return FinancialYearLib::getById($eFinancialYear['id']);

	}

}
?>
