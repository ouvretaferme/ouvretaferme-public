<?php
namespace financialYear;

/**
 * `importFec step=tiers` à blanc et refusée : l'étape écrit dans une transaction puis l'annule, et chaque écriture
 * garde le tiers qu'elle avait.
 *
 * Lancement : dev/test package=financialYear file=RepriseThirdPartyRollBack
 */
class RepriseThirdPartyRollBackTest extends RepriseThirdPartyFixtureTest {

	private function assertNothingWritten(array $initial): void {

		$this->assertFalse(\journal\Operation::model()->inTransaction(), 'la transaction de l\'étape est refermée');
		$this->assertEquals($initial, $this->getState(), 'chaque écriture garde son tiers, et aucun tiers n\'est créé');

	}

	/** Le tiers de chaque écriture du décor, NULL sans tiers, et le nombre de tiers de la structure. */
	private function getState(): array {

		$cOperation = \journal\Operation::model()
			->select(['id', 'thirdParty'])
			->whereDate('BETWEEN', new \Sql('"2096-01-01" AND "2097-12-31"'))
			->sort(['id' => SORT_ASC])
			->getCollection();

		$this->assertTrue($cOperation->notEmpty(), 'le décor porte des écritures');

		$thirdPartyIds = [];

		foreach($cOperation as $eOperation) {
			$thirdPartyIds[$eOperation['id']] = $eOperation['thirdParty']->empty() ? NULL : $eOperation['thirdParty']['id'];
		}

		return [$thirdPartyIds, \thirdParty\ThirdParty::model()->count()];

	}

	/** Le nom que step=tiers posait sur chaque ligne de tiers avant de juger les règlements, l'écriture n'étant pas validée. */
	private function nameLine(string $document, string $accountLabel, string $name): void {

		$eThirdParty = \thirdParty\ThirdPartyLib::getOrCreateByName($name);

		// Le modèle et non build() : c'est l'état laissé par une ancienne reprise, pas une saisie
		\journal\Operation::model()
			->whereDocument($document)
			->whereAccountLabel($accountLabel)
			->whereDate('BETWEEN', new \Sql('"2096-01-01" AND "2096-12-31"'))
			->update(['thirdParty' => $eThirdParty, 'number' => NULL]);

	}

	public function testDryRunAnnouncesTheOpeningLines(): void {

		[$eFinancialYearPrevious, $eFinancialYear] = $this->stage(FinancialYear::ACCRUAL);

		OpeningLib::open($eFinancialYearPrevious, $eFinancialYear, []);

		$initial = $this->getState();
		$lines = $this->tiers(FALSE);

		$this->assertEquals(1, count(array_filter($lines, fn(string $line) => str_contains($line, '9 à-nouveau(x) de tiers en '.$eFinancialYear->getLabel().', exercice ouvert'))), 'l\'étape annonce les neuf à-nouveaux qui reçoivent un tiers, et l\'état de leur exercice : '.implode(' / ', $lines));
		$this->assertEquals('DRY-RUN : relancer avec write=1 pour écrire.', end($lines));
		$this->assertEquals(1, count(array_filter($lines, fn(string $line) => preg_match('/^Écritures validées ou d\'un exercice clos qui reçoivent un nom, gardées au journal des événements : [1-9]/u', $line) === 1)), 'à blanc, l\'étape compte les écritures validées qui reçoivent leur nom : '.implode(' / ', $lines));
		$this->assertEquals([], $this->getRestoredTraces($eFinancialYearPrevious), 'à blanc, le journal des événements ne garde rien');
		$this->assertNothingWritten($initial);

	}

	/** Le compte rendu à blanc nomme déjà les règlements que l'étape laisse sans tiers, ceux que l'écriture rend dans `RepriseThirdParty`. */
	public function testDryRunAnnouncesTheSettlements(): void {

		[$eFinancialYear, $eFinancialYearNext] = $this->stageGroupedCustomer();

		$this->import($eFinancialYearNext, [
			['1', '20970301', '20970301', self::LABEL_CHARGE, '', 'A-2', 'Achat A-2', 10.0, 0.0, NULL],
			['1', '20970301', '20970301', self::LABEL_BANK, '', 'A-2', 'Achat A-2', 0.0, 10.0, NULL],
		], isOpening: FALSE);

		$initial = $this->getState();
		$lines = $this->tiers(FALSE);

		$this->assertSettlementsLeft($eFinancialYear, $lines);
		$this->assertNothingWritten($initial);

	}

	/** Deux règlements sans facture dans le dernier exercice repris : l'étape les nomme et n'écrit rien. */
	public function testUnresolvedSettlementsAreRefused(): void {

		[$eFinancialYear] = $this->stageGroupedCustomer();

		$initial = $this->getState();
		$lines = $this->tiers(TRUE);
		$refusal = end($lines);

		$this->assertTrue(str_starts_with($refusal, 'REFUS 2 règlement(s) sans facture'), 'l\'étape refuse d\'écrire : '.$refusal);

		foreach([self::NAME_COOPERATIVE.', 60,00', self::NAME_GARAGE.', 40,00'] as $detail) {
			$this->assertTrue(str_contains($refusal, 'compte '.self::LABEL_CUSTOMER.', '.$detail), 'le refus nomme « '.$detail.' » : '.$refusal);
		}

		$this->assertTrue(str_contains($refusal, '"exclure" sinon, qui retire le nom de tous les comptes, factures comprises'), 'le refus dit ce que retire une exclusion : '.$refusal);
		$this->assertFalse(str_contains($refusal, self::NAME_CUSTOMER), 'le tiers de la facture n\'est pas à trancher : '.$refusal);
		$this->assertEquals([], $this->getRestoredTraces($eFinancialYear), 'une étape refusée ne trace rien');
		$this->assertNothingWritten($initial);

	}

	/** Une écriture reçoit un numéro entre la lecture et l'écriture de l'étape : elle n'écrit rien. */
	public function testAnEntryValidatedDuringTheStepIsRefused(): void {
		$this->playChange(fn(FinancialYear $eFinancialYear) => $this->setNumber($eFinancialYear, 'A-1', 12));
	}

	/** De même quand une écriture reçoit un tiers. */
	public function testAnEntryNamedDuringTheStepIsRefused(): void {

		$this->playChange(fn(FinancialYear $eFinancialYear) => \journal\Operation::model()
			->whereFinancialYear($eFinancialYear)
			->whereAccountLabel(self::LABEL_SUPPLIER)
			->update(['thirdParty' => $this->eThirdPartyTyped]));

	}

	/** De même quand l'exercice se ferme. */
	public function testAYearClosedDuringTheStepIsRefused(): void {
		$this->playChange(fn(FinancialYear $eFinancialYear) => $this->setClosed($eFinancialYear));
	}

	/** Le tiers déjà saisi que l'étape allait donner change de nom : ce qu'elle a jugé ne vaut plus. */
	public function testAThirdPartyRenamedDuringTheStepIsRefused(): void {

		// Par le modèle : le nom seul compte ici, build() n'en vérifierait que la forme
		$this->playChange(fn() => \thirdParty\ThirdParty::model()->whereName('Zqxv Alpha')->update(['name' => 'Zqxv Echo']), 'Zqxv Alpha');

	}

	/** De même quand il disparaît, fusionné ou supprimé : l'écriture désignerait un tiers absent. */
	public function testAThirdPartyDeletedDuringTheStepIsRefused(): void {

		// Par le modèle : une fusion retire le tiers après avoir déplacé ses écritures, et il n'en a pas ici
		$this->playChange(fn() => \thirdParty\ThirdParty::model()->whereName('Zqxv Alpha')->delete(), 'Zqxv Alpha');

	}

	/** @param ?string $existing Le nom d'un tiers déjà saisi, que l'étape reprend pour l'écriture */
	private function playChange(\Closure $change, ?string $existing = NULL): void {

		$eFinancialYear = $this->stageFinancialYears([2096 => FinancialYear::CASH])[2096];

		if($existing !== NULL) {
			$eThirdParty = new \thirdParty\ThirdParty(['name' => $existing]);
			\thirdParty\ThirdPartyLib::create($eThirdParty);
		}

		$this->import($eFinancialYear, [
			['1', '20960301', '20960301', self::LABEL_SUPPLIER, self::NAME_COOPERATIVE, 'A-1', 'Achat A-1', 0.0, 50.0, NULL],
			['1', '20960301', '20960301', self::LABEL_CHARGE, '', 'A-1', 'Achat A-1', 50.0, 0.0, NULL],
		], isOpening: FALSE);

		$this->setNumber($eFinancialYear, 'A-1', NULL);

		$changed = FALSE;
		$thirdPartyIds = [];

		$lines = $this->tiers(TRUE, ['tiers' => [self::NAME_COOPERATIVE]], onLine: function(string $line) use(&$changed, &$thirdPartyIds, $change, $eFinancialYear): void {

			if($changed === FALSE and str_contains($line, 'écriture(s) appariée(s)')) {
				$changed = TRUE;
				$change($eFinancialYear);
				$thirdPartyIds = $this->getThirdPartyIds();
			}

		});

		$this->assertTrue($changed, 'la base change pendant l\'étape');
		$this->assertEquals('REFUS Une écriture, un exercice ou un tiers a changé pendant l\'étape, à relancer : rien n\'est écrit.', end($lines), 'l\'étape refuse d\'écrire : '.implode(' / ', $lines));
		$this->assertTrue($thirdPartyIds !== [], 'la structure a des tiers');
		$this->assertEquals($thirdPartyIds, $this->getThirdPartyIds(), 'aucun tiers n\'est créé');

	}

	private function getThirdPartyIds(): array {
		return \thirdParty\ThirdParty::model()->sort(['id' => SORT_ASC])->getColumn('id');
	}

	/** Le rattrapage à blanc annule aussi : le compte rendu dit les deux règlements, et leur tiers reste. */
	public function testBalanceDryRunRollsBack(): void {

		[$eFinancialYear, $eFinancialYearNext] = $this->stageGroupedCustomer();

		$this->import($eFinancialYearNext, [
			['1', '20970301', '20970301', self::LABEL_CHARGE, '', 'A-2', 'Achat A-2', 10.0, 0.0, NULL],
			['1', '20970301', '20970301', self::LABEL_BANK, '', 'A-2', 'Achat A-2', 0.0, 10.0, NULL],
		], isOpening: FALSE);

		$this->nameLine('F-A', self::LABEL_CUSTOMER, self::NAME_CUSTOMER);
		$this->nameLine('R-1', self::LABEL_CUSTOMER, self::NAME_COOPERATIVE);
		$this->nameLine('R-2', self::LABEL_CUSTOMER, self::NAME_GARAGE);

		$initial = $this->getState();
		$lines = [];

		RepriseLib::tiersBalance($this->eStructure, [], FALSE, function(string $line) use(&$lines) {
			$lines[] = $line;
		});

		$this->assertEquals(1, count(array_keys($lines, 'Exercice '.$eFinancialYear->getLabel().' : compte '.self::LABEL_CUSTOMER.', 100,00 à l\'actif et au passif du bilan, 0,00 après l\'étape', TRUE)), 'l\'étape a retiré les tiers avant d\'annuler : '.implode(' / ', $lines));
		$this->assertEquals('DRY-RUN : relancer avec write=1 pour écrire.', end($lines));
		$this->assertNothingWritten($initial);

	}

}
