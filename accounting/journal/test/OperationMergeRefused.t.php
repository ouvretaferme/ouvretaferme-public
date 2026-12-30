<?php
namespace journal;

/**
 * Ce que le regroupement de deux groupes d'écritures refuse : chaque refus porte sa raison et son message, à l'ouverture
 * de la question comme à l'envoi, et n'écrit rien. Les regroupements qui aboutissent sont dans `OperationMerge.t.php`, et ce
 * que la TVA, une validation ou un lettrage interdit à deux dates est dans `OperationMergeDate.t.php`.
 *
 * Une méthode par régime. Tous les décors y sont posés d'abord, puis les refus s'enchaînent sans qu'aucune écriture du
 * test ne suive : un refus qui fermerait la transaction ne laisserait rien partir en base.
 *
 * L'état changé entre la lecture de la page et l'écriture se joue sur le Lib, avec des écritures lues avant : l'attente
 * du verrou elle-même demande deux connexions réelles.
 *
 * Lancement : dev/test package=journal file=OperationMergeRefused
 */
class OperationMergeRefusedTest extends OperationMergeFixtureTest {

	/** L'import que le décor désigne : la ligne n'est lue que par son identifiant. */
	private const IMPORT = 990001;

	/** La déclaration de TVA que le décor désigne, de même. */
	private const VAT_DECLARATION = 990001;

	public function testCashWithVat(): void {
		$this->playRefusals(TRUE, \financialYear\FinancialYear::CASH);
	}

	public function testCashWithoutVat(): void {
		$this->playRefusals(FALSE, \financialYear\FinancialYear::CASH);
	}

	public function testAccrualWithVat(): void {
		$this->playRefusals(TRUE, \financialYear\FinancialYear::ACCRUAL);
	}

	public function testAccrualWithoutVat(): void {
		$this->playRefusals(FALSE, \financialYear\FinancialYear::ACCRUAL);
	}

	public function testClosedCashWithVat(): void {
		$this->playClosed(TRUE, \financialYear\FinancialYear::CASH);
	}

	public function testClosedCashWithoutVat(): void {
		$this->playClosed(FALSE, \financialYear\FinancialYear::CASH);
	}

	public function testClosedAccrualWithVat(): void {
		$this->playClosed(TRUE, \financialYear\FinancialYear::ACCRUAL);
	}

	public function testClosedAccrualWithoutVat(): void {
		$this->playClosed(FALSE, \financialYear\FinancialYear::ACCRUAL);
	}

	public function testCashReceiptsWithVat(): void {
		$this->playCashReceipts(TRUE);
	}

	public function testCashReceiptsWithoutVat(): void {
		$this->playCashReceipts(FALSE);
	}

	private function playRefusals(bool $hasVat, string $accountingType): void {

		$this->createYear($hasVat, $accountingType);

		$isAccrual = ($accountingType === \financialYear\FinancialYear::ACCRUAL);

		// Le décor, tout entier avant le premier refus. Chaque cas : le refus attendu, puis les groupes envoyés
		$cases = [
			'validée' => ['validated', $this->createPair(['number' => 990001])],
			'déclarée' => ['vatDeclaration', $this->createPair(['vatDeclaration' => self::VAT_DECLARATION])],
			'importée' => ['fecImport', $this->createPair(['import' => self::IMPORT])],
			'd\'un autre montant' => ['gone', $this->createPair(['amount' => 171.01])],
			'un seul à-nouveau' => ['opening', $this->createPair(['isOpening' => TRUE])],
			'un seul au journal de bilan' => ['bilan', $this->createPair(['journalCode' => JournalCodeLib::askByCode(JournalSetting::JOURNAL_CODE_OD_BILAN)])],
			'un groupe' => ['gone', [$this->createGroup([['601', 171.0]])]],
			'aucun groupe' => ['gone', []],
			'trois groupes' => ['groups', [$this->createGroup([['601', 171.0]]), $this->createGroup([['512', -100.0]]), $this->createGroup([['512', -71.0]])]],
			'deux groupes équilibrés' => ['gone', [$this->createGroup([['601', 5.0], ['512', -5.0]]), $this->createGroup([['601', 6.0], ['512', -6.0]])]],
		];

		$dated = [
			'une immobilisation' => ['dateAccrual', 'dateAccount', $this->createDated([['215', 171.0]], '-03-11')],
			'une charge et une immobilisation' => ['dateAccrual', 'dateAccount', $this->createDated([['601', 100.0], ['215', 71.0]], '-03-11')],
			'un crédit de TVA' => ['dateAccrual', 'dateAccount', $this->createDated([['601', 100.0], ['44567', 20.0]], '-03-11')],
			'une charge et son fournisseur' => ['dateAccrual', 'dateAccount', $this->createDated([['601', 100.0], ['401', 20.0]], '-03-11')],
			'ni achat ni vente' => ['date', 'dateAccount', $this->createDated([['108', 171.0]], '-03-11')],
			'une TVA seule' => ['date', 'dateAccount', $this->createDated([['44566', 171.0]], '-03-11')],
			'deux règlements' => ['date', 'dateTreasury', $this->createDated([['512', 171.0]], '-03-11')],
			'un achat payé des deux côtés' => ['date', 'dateTreasury', $this->createDated([['601', 200.0], ['512', -29.0]], '-03-11')],
			'aucun règlement' => ['date', 'dateTreasury', [$this->createGroup([['601', 171.0]]), $this->createGroup([['108', -171.0]], date: self::YEAR.'-03-11')]],
			'un règlement à deux dates' => ['dateAccrual', 'dateTreasury', [$this->createGroup([['601', 171.0]]), $this->createGroup([['512', -100.0, ['date' => self::YEAR.'-03-11']], ['512', -71.0]])]],
			'une immobilisation à deux dates' => ['dateAccrual', 'dateAccount', [$this->createGroup([['215', 100.0, ['date' => self::YEAR.'-03-11']], ['215', 71.0]]), $this->createGroup([['512', -171.0]])]],
			'un achat à deux dates' => ['dateAccrual', 'dateGroup', [$this->createGroup([['601', 100.0, ['date' => self::YEAR.'-03-11']], ['601', 71.0]]), $this->createGroup([['512', -171.0]])]],
			'deux exercices' => ['dateFinancialYear', 'dateFinancialYear', $this->createPair(['date' => self::YEAR.'-03-11', 'financialYear' => $this->getOtherYear()])],
			'deux exercices, le même jour' => ['dateFinancialYear', 'dateFinancialYear', $this->createPair(['financialYear' => $this->getOtherYear()])],
		];

		foreach($dated as $name => [$accrualFail, $cashFail, $hashes]) {
			$cases['deux dates, '.$name] = [$isAccrual ? $accrualFail : $cashFail, $hashes];
		}

		// À l'engagement, la facture et son règlement restent deux écritures, quelle que soit la TVA
		if($isAccrual) {

			$cases += [
				'achat payé le lendemain' => ['dateAccrual', $this->createDated([['601', 100.0], ['44566', 20.0]], '-03-11')],
				'achat payé la veille' => ['dateAccrual', $this->createDated([['601', 171.0]], '-03-09')],
				'vente encaissée le lendemain' => ['dateAccrual', $this->createDated([['701', -100.0], ['44571', -20.0]], '-03-11')],
			];

		}

		$letters = [
			JournalSetting::HASH_LETTER_FEC_IMPORT => 'fecImport',
			JournalSetting::HASH_LETTER_IMPORT_SELLING => 'origin',
			JournalSetting::HASH_LETTER_ASSETS => 'origin',
			JournalSetting::HASH_LETTER_RETAINED => 'origin',
			JournalSetting::HASH_LETTER_CASH_LEDGER => 'origin',
		];

		foreach($letters as $letter => $fail) {
			$cases['lettre '.$letter] = [$fail, [$this->createGroup([['601', 171.0]]), $this->createGroup([['512', -171.0]], $letter)]];
		}

		// Une opération bancaire de chaque côté : supprimer l'une supprimerait l'écriture de l'autre
		$cashflows = [$this->createGroup([['601', 171.0]], JournalSetting::HASH_LETTER_ATTACH), $this->createGroup([['512', -171.0]], JournalSetting::HASH_LETTER_CASHFLOW)];

		foreach($cashflows as $hash) {
			$this->linkCashflow($this->createLinkedCashflow(-171.0), $hash);
		}

		$cases['deux opérations bancaires'] = ['cashflows', $cashflows];

		$reconciled = $this->createPair();

		$eReconciliation = new \bank\Reconciliation([
			'cashflow' => $this->createLinkedCashflow(-171.0),
			'source' => \bank\Reconciliation::CASH,
			'amount' => -171.0,
			'paidAt' => self::DATE,
			'accountingHash' => $reconciled[1],
		]);

		// Sans ReconciliationLib : le cas ne lit que le groupe que le rapprochement désigne
		\bank\Reconciliation::model()->insert($eReconciliation);

		$cases['un rapprochement'] = ['origin', $reconciled];

		// Le même refus pour chaque pièce de vente qui désigne un groupe
		foreach($this->getSellingPieces($this->eStructure) as $name => $create) {
			$pair = $this->createPair();
			$create($pair[1]);
			$cases[$name] = ['origin', $pair];
		}

		$invoiced = $this->createPair();

		foreach($invoiced as $hash) {
			$this->createInvoicingReceived($hash, 171.0);
		}

		$cases['deux factures reçues'] = ['invoicings', $invoiced];

		// À l'engagement, la TVA attend un règlement au compte du tiers, que le groupe réuni n'aurait pas
		$pending = [];

		if($isAccrual) {

			foreach(['44586', '44587', '44588', '44589'] as $position => $class) {

				$amount = 200.0 + $position;
				$pending[$class] = [$this->createGroup([['601', $amount - 20.0], [$class, 20.0]]), $this->createGroup([['512', -1 * $amount]])];

				$cases['TVA en attente au '.$class] = ['vatPending', $pending[$class]];

			}

		}

		$merged = $this->createPair();
		$cases['le second envoi'] = ['gone', $merged];

		$journals = [
			$this->createGroup([['601', 171.0]], journal: JournalSetting::JOURNAL_CODE_BUY),
			$this->createGroup([['108', -171.0]], journal: JournalSetting::JOURNAL_CODE_OD),
		];

		// L'état change après la lecture des écritures par la page
		$changes = [
			'validated' => fn(string $hash) => $this->setRows($hash, ['number' => 990002]),
			'vatDeclaration' => fn(string $hash) => $this->setRows($hash, ['vatDeclaration' => self::VAT_DECLARATION]),
			'gone' => fn(string $hash) => OperationLib::replaceHash($hash, OperationLib::generateHash(JournalSetting::HASH_LETTER_WRITE)),
		];

		$stales = [];

		foreach($changes as $fail => $change) {
			$stales[$fail] = $this->createStale($change);
		}

		$this->assertTrue($this->post($merged, NULL) instanceof \ReloadAction, 'témoin : le premier envoi les regroupe');

		foreach($pending as $class => [$hash]) {
			$this->assertEquals(NULL, $this->getPairState($hash), $class.' : la liste ne propose pas le regroupement');
		}

		// Les refus, sans autre écriture du test
		$before = $this->readYear();

		foreach($cases as $name => [$fail, $hashes]) {
			$this->assertRefused($name.', ', $fail, $hashes);
		}

		$this->assertForgedRefused($journals);

		$this->assertPostRefused('sans choix du journal, ', 'journalCode', $journals);
		$this->assertPostRefused('un autre journal, ', 'journalCode', $journals, JournalSetting::JOURNAL_CODE_SELL);

		foreach($stales as $fail => $cOperation) {
			$this->assertStaleRefused($fail, $cOperation);
		}

		$this->assertEquals($before, $this->readYear(), 'aucun refus n\'a rien écrit');
		$this->checkTransaction();

	}

	private function playClosed(bool $hasVat, string $accountingType): void {

		$this->createYear($hasVat, $accountingType);

		$hashes = $this->createPair();
		$cOperation = $this->createStale(fn() => $this->setStatus(\financialYear\FinancialYear::CLOSE));

		$before = $this->readYear();

		$this->assertRefused('exercice clos, ', 'financialYear', $hashes);
		$this->assertStaleRefused('financialYear', $cOperation);

		$this->assertEquals($before, $this->readYear(), 'aucun refus n\'a rien écrit');
		$this->checkTransaction();

	}

	private function playCashReceipts(bool $hasVat): void {

		$this->createYear($hasVat, \financialYear\FinancialYear::CASH);

		$hashes = $this->createPair();

		// Sans build() : le cas pose le régime d'un exercice qui a déjà des écritures, ce que l'écran refuserait
		\financialYear\FinancialYear::model()
			->whereId($this->eFinancialYear)
			->update(['accountingMode' => \financialYear\FinancialYear::CASH_RECEIPTS]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$before = $this->readYear();

		$this->assertRefused('livre des recettes, ', 'cashReceipts', $hashes);

		$this->assertEquals($before, $this->readYear(), 'aucun refus n\'a rien écrit');
		$this->checkTransaction();

	}

	private function getOtherYear(): \financialYear\FinancialYear {

		$eFinancialYear = \financialYear\FinancialYear::model()
			->select('id')
			->whereId('!=', $this->eFinancialYear['id'])
			->whereStatus(\financialYear\FinancialYear::OPEN)
			->get();

		$this->assertTrue($eFinancialYear->notEmpty(), 'témoin : la structure a un autre exercice ouvert');

		return $eFinancialYear;

	}

	/** Un achat et son règlement, le défaut du cas posé sur le second. */
	private function createPair(array $values = []): array {

		$hashes = [$this->createGroup([['601', 171.0]]), $this->createGroup([['512', -171.0]])];

		if($values !== []) {
			$this->setRows($hashes[1], $values);
		}

		return $hashes;

	}

	/** Un achat ou une vente du 10 mars, et son règlement par la banque un autre jour de l'année. */
	private function createDated(array $lines, string $paymentDate): array {
		return [$this->createGroup($lines), $this->createGroup([['512', -1 * array_sum(array_column($lines, 1))]], date: self::YEAR.$paymentDate)];
	}

	/** Deux groupes que la page lit alors que rien n'empêche de les regrouper, puis dont l'état change. */
	private function createStale(\Closure $change): \Collection {

		$hashes = $this->createPair();

		$cOperation = OperationLib::getByHashes($hashes);
		$this->assertEquals(NULL, OperationMergeLib::getRefusal($cOperation), 'témoin : à la lecture, le regroupement est possible');

		$change($hashes[1]);

		return $cOperation;

	}

	/** Une valeur qui n'est pas un texte ne désigne aucun groupe : elle ne compte pas, et n'arrive pas à la requête. */
	private function assertForgedRefused(array $hashes): void {

		$ids = array_keys($this->readRows($hashes[0]) + $this->readRows($hashes[1]));

		$inputs = [
			'tous les groupes imbriqués' => ['hashes' => [$hashes]],
			'un groupe imbriqué' => ['hashes' => [$hashes[0], [$hashes[1]]]],
			'toutes les écritures imbriquées' => ['ids' => [$ids]],
			'une écriture imbriquée' => ['ids' => [$ids[0], [$ids[1]]]],
		];

		foreach($inputs as $name => $input) {

			$opened = $this->runPage('merge', 'GET', $input, 'journal/operations');
			$this->assertEquals('Operation::merge.gone', $this->describe($opened), $name.' : la question ne s\'ouvre pas');

			$this->checkTransaction();
			$sent = $this->runPage('doMerge', 'POST', $input, 'journal/operations');
			$this->assertEquals('Operation::merge.gone', $this->describe($sent), $name.' : refusées');

		}

	}

	private function assertStaleRefused(string $fail, \Collection $cOperation): void {

		$this->checkTransaction();

		$fails = [];

		try {
			OperationMergeLib::merge($cOperation, new JournalCode(), NULL);
		} catch(\FailAction $action) {
			$fails = array_column($action->getFailWatch()->get(), 1);
		}

		$this->assertEquals(['Operation::merge.'.$fail], $fails, 'changée après la lecture, '.$fail.' : le refus');

	}

	/** Sans FinancialYearLib : la clôture passe par son écran, dont le cas n'a pas besoin. */
	private function setStatus(string $status): void {

		\financialYear\FinancialYear::model()
			->whereId($this->eFinancialYear)
			->update(['status' => $status, 'closeDate' => ($status === \financialYear\FinancialYear::CLOSE) ? \Clock::date() : NULL]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

}
?>
