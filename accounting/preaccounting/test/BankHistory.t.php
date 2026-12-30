<?php
namespace preaccounting;

/**
 * Les opérations bancaires que l'import du mois écrit d'après l'historique (chantier ecritures-justificatifs,
 * lot 1). Un libellé attribué au moins trois fois, et chaque fois au même compte, propose ce compte ; sinon
 * l'opération reste à attribuer avec sa raison. L'import écrit l'écriture que le panneau d'attribution aurait
 * écrite, sous la lettre de l'historique, et l'opération écrite ne se propose plus.
 *
 * Décor : F1, celui de `BankFixtureTest`, monté par `BankSourceFixtureTest`. Chaque scénario prend un libellé
 * qui n'appartient qu'à lui, que l'historique de la structure ne peut donc pas porter déjà. Le libellé ne garde
 * que ses lettres (`BankLib::normalizeMemo()`), d'où un jeton sans chiffre.
 *
 * Lancement : dev/test package=preaccounting file=BankHistory
 */
class BankHistoryTest extends BankSourceFixtureTest {

	private const ACCOUNT_ASSET = '2154';
	private const ACCOUNT_DISPOSAL = '757';
	private const ACCOUNT_INTEREST = '661';
	private const ACCOUNT_INSURANCE = '616';

	/** L'échéance de l'emprunt du décor, dans le mois du jour figé, à moins de dix jours de lui. */
	private const LOAN_CLOCK = '2026-10-22 12:00:00';
	private const LOAN_DUE_DATE = '2026-10-15';

	public function testEachRegimeAThirdAllocationMakesTheLabelPropose(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			$memo = $this->getMemo();

			$this->createHistory($memo, self::ACCOUNT_PURCHASE);
			$this->createHistory($memo, self::ACCOUNT_PURCHASE);

			$eCashflow = $this->createCandidate($memo);

			$this->assertEquals(BankLib::REASON_HISTORY, $this->getCandidate($eCashflow)['reason'], $regime.' : deux attributions ne suffisent pas');

			$this->createHistory($memo, self::ACCOUNT_PURCHASE);

			$eCashflowCandidate = $this->getCandidate($eCashflow);

			$this->assertEquals(NULL, $eCashflowCandidate['reason'], $regime.' : la troisième attribution au même compte fait proposer');
			$this->assertEquals(self::ACCOUNT_PURCHASE, $eCashflowCandidate['proposal']['accountNumber'], $regime.' : le compte proposé est celui de l\'historique');
			$this->assertEquals(3, $eCashflowCandidate['proposal']['count'], $regime.' : la proposition dit sur combien d\'opérations elle repose');

		});

	}

	public function testEachRegimeTheImportWritesWhatTheHistoryProposes(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			$memo = $this->getMemo();
			$vatRate = $hasVat ? self::VAT_RATE_HISTORY : 0.0;

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memo, self::ACCOUNT_PURCHASE, $vatRate);
			}

			[$from, $to] = $this->getPeriod();
			$countBefore = $this->getCount($from, $to);

			$eCashflow = $this->createCandidate($memo);

			$this->assertEquals($this->addCount($countBefore, ready: 1), $this->getCount($from, $to), $regime.' : l\'opération compte prête avant l\'import');

			$this->assertEquals(1, $this->importOnly($eCashflow, $from, $to), $regime.' : l\'import écrit l\'opération prête');

			$eCashflowImported = \bank\CashflowLib::getById($eCashflow['id']);

			$this->assertEquals(\bank\Cashflow::ALLOCATED, $eCashflowImported['status'], $regime.' : l\'opération est attribuée');

			$cOperation = \journal\OperationCashflowLib::getOperationsByCashflows([$eCashflowImported['id']]);
			[$eOperation] = $this->splitAllocation($cOperation->find(fn($e) => \account\AccountLabelLib::isFromClass($e['accountLabel'], (string)\account\AccountSetting::VAT_CLASS) === FALSE));

			$this->assertTrue(str_ends_with($eOperation['hash'], \journal\JournalSetting::HASH_LETTER_BANK_HISTORY), $regime.' : l\'écriture porte la lettre de l\'historique');
			$this->assertEquals(self::ACCOUNT_PURCHASE, $eOperation['accountNumber'], $regime.' : sur le compte proposé');

			$expectedExcludingVat = round(self::AMOUNT / (1 + $vatRate / 100), 2);

			$this->assertEquals($expectedExcludingVat, (float)$eOperation['amount'], $regime.' : la ligne porte le hors taxes au taux de l\'historique');
			$this->assertEquals($hasVat ? 3 : 2, $cOperation->count(), $regime.' : '.($hasVat ? 'la ligne, sa TVA et la banque' : 'la ligne et la banque, sans TVA'));

			$this->assertFalse($this->getCandidates($from, $to)->offsetExists($eCashflow['id']), $regime.' : l\'opération écrite ne se propose plus');
			$this->assertEquals($this->addCount($countBefore, imported: 1), $this->getCount($from, $to), $regime.' : elle compte importée par la source');

		});

	}

	/**
	 * Le panneau ouvert depuis l'écran de la banque présente l'écriture dans le journal où l'import l'écrit, celui
	 * du compte proposé, et non sur un journal à choisir. Une écriture sans compte n'en propose aucun.
	 */
	public function testEachRegimeTheAllocatePanelTakesTheJournalTheImportWrites(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			$memo = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memo, self::ACCOUNT_PURCHASE, $hasVat ? self::VAT_RATE_HISTORY : 0.0);
			}

			[$from, $to] = $this->getPeriod();

			$eCashflow = $this->createCandidate($memo);
			$eCashflowCandidate = $this->getCandidate($eCashflow);

			$eFinancialYear = $eCashflowCandidate['proposal']['eFinancialYear'];

			$cOperationPanel = BankLib::getAllocateOperations($this->eStructure, $eCashflowCandidate, self::AMOUNT, $eFinancialYear);
			$eJournalCodePanel = \journal\OperationLib::getJournalCodeByDefault($cOperationPanel, $eFinancialYear);

			$this->assertTrue($eJournalCodePanel->notEmpty(), $regime.' : le panneau propose un journal');

			$cOperationBlank = new \Collection([new \journal\Operation(['account' => new \account\Account()])]);
			$this->assertTrue(\journal\OperationLib::getJournalCodeByDefault($cOperationBlank, $eFinancialYear)->empty(), $regime.' : une écriture sans compte laisse le journal à choisir');

			$this->assertEquals(1, $this->importOnly($eCashflow, $from, $to), $regime.' : l\'import écrit l\'opération prête');

			$cOperation = \journal\OperationCashflowLib::getOperationsByCashflows([$eCashflow['id']]);
			[$eOperation] = $this->splitAllocation($cOperation->find(fn($e) => \account\AccountLabelLib::isFromClass($e['accountLabel'], (string)\account\AccountSetting::VAT_CLASS) === FALSE));

			$this->assertEquals($eOperation['journalCode']['id'], $eJournalCodePanel['id'], $regime.' : le journal du panneau est celui de l\'écriture importée');

		});

	}

	/**
	 * L'écran montre l'écriture avant l'import : chaque ligne qu'il annonce, compte, montant et sens, est une ligne
	 * que l'import écrit, et il n'en annonce pas une de moins.
	 */
	public function testEachRegimeTheListShowsTheEntryTheImportWrites(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			$memo = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memo, self::ACCOUNT_PURCHASE, $hasVat ? self::VAT_RATE_HISTORY : 0.0);
			}

			[$from, $to] = $this->getPeriod();

			// Une opération que l'import ne propose pas, posée avant la prête
			$eCashflowUnproposed = $this->createCandidate($this->getMemo());

			$eCashflow = $this->createCandidate($memo);

			$cCashflow = BankLib::getListed($this->getCandidates($from, $to));

			if($this->assertTrue($cCashflow->offsetExists($eCashflow['id']), $regime.' : l\'opération prête est dans la liste') === FALSE) {
				return;
			}

			$this->assertFalse($cCashflow->offsetExists($eCashflowUnproposed['id']), $regime.' : celle que l\'import ne propose pas n\'y est pas');

			BankLib::prepareList($this->eStructure, $cCashflow, TRUE);

			$shown = array_map(fn(array $entry) => [
				$entry[FecLib::FEC_COLUMN_ACCOUNT_LABEL],
				$entry[FecLib::FEC_COLUMN_DEVISE_AMOUNT],
				($entry[FecLib::FEC_COLUMN_DEBIT] !== 0.0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT,
			], $cCashflow[$eCashflow['id']]['operations']);

			$this->assertEquals(1, $this->importOnly($eCashflow, $from, $to), $regime.' : l\'import écrit l\'opération prête');

			$written = [];

			foreach(\journal\OperationCashflowLib::getOperationsByCashflows([$eCashflow['id']]) as $eOperation) {
				$written[] = [$eOperation['accountLabel'], (float)$eOperation['amount'], $eOperation['type']];
			}

			sort($shown);
			sort($written);

			$this->assertEquals($written, $shown, $regime.' : l\'écran annonce les lignes que l\'import écrit');

		});

	}

	/**
	 * Deux imports du même mois lisent les mêmes candidates avant d'écrire : celui qui arrive second trouve
	 * l'opération attribuée par le premier, et ne l'écrit pas une seconde fois.
	 */
	public function testASecondImportOfTheSameOperationWritesNothing(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, FALSE);

		$memo = $this->getMemo();

		for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
			$this->createHistory($memo, self::ACCOUNT_PURCHASE);
		}

		[$from, $to] = $this->getPeriod();

		$eCashflow = $this->createCandidate($memo);
		$eCashflowCandidate = $this->getCandidate($eCashflow);

		$this->assertEquals(1, $this->importOnly($eCashflow, $from, $to), 'le premier import écrit l\'opération');

		$countOperation = \journal\OperationCashflowLib::getOperationsByCashflows([$eCashflow['id']])->count();

		$written = new \ReflectionMethod(BankLib::class, 'importOne')->invoke(NULL, $this->eStructure, $eCashflowCandidate);

		$this->assertFalse($written, 'le second import, parti de la même lecture, trouve l\'opération déjà prise');
		$this->assertEquals($countOperation, \journal\OperationCashflowLib::getOperationsByCashflows([$eCashflow['id']])->count(), 'et n\'écrit aucune ligne de plus');

	}

	public function testEachRegimeEachReasonKeepsTheOperationToAllocate(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE or $this->requireAccount(self::ACCOUNT_SALARY) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			// Deux comptes pour le même libellé
			$memo = $this->getMemo();
			$this->createHistory($memo, self::ACCOUNT_PURCHASE);
			$this->createHistory($memo, self::ACCOUNT_PURCHASE);
			$this->createHistory($memo, self::ACCOUNT_SALARY);

			$this->assertEquals(BankLib::REASON_ACCOUNTS, $this->getCandidate($this->createCandidate($memo))['reason'], $regime.' : un libellé attribué à deux comptes ne propose rien');

			// Un historique trop court qui hésite déjà entre deux comptes
			$memo = $this->getMemo();
			$this->createHistory($memo, self::ACCOUNT_PURCHASE);
			$this->createHistory($memo, self::ACCOUNT_SALARY);

			$this->assertEquals(BankLib::REASON_ACCOUNTS, $this->getCandidate($this->createCandidate($memo))['reason'], $regime.' : deux attributions à deux comptes disent les deux comptes avant la longueur de l\'historique');

			// Un libellé qui propose, et ce qui l'arrête sur une opération donnée
			$memo = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memo, self::ACCOUNT_PURCHASE);
			}

			$eCashflowMethod = $this->createCandidate($memo, hasMethod: FALSE);
			$this->assertEquals(BankLib::REASON_METHOD, $this->getCandidate($eCashflowMethod)['reason'], $regime.' : sans moyen de paiement reconnu, le panneau le demande');

			$eCashflowProof = $this->createCandidate($memo);
			$eCashflowProof['proofStatus'] = \bank\Cashflow::MISSING;
			\bank\CashflowLib::update($eCashflowProof, ['proofStatus']);
			$this->assertEquals(BankLib::REASON_PROOF, $this->getCandidate($eCashflowProof)['reason'], $regime.' : un justificatif déclaré manquant se traite au panneau');

			[$from, $to] = $this->getPeriod();
			$countBefore = $this->getCount($from, $to);

			$eCashflowDeclined = $this->createCandidate($memo);
			$eCashflowDeclined['declined'] = TRUE;
			\bank\CashflowLib::update($eCashflowDeclined, ['declined']);

			$eCashflowCandidateDeclined = $this->getCandidate($eCashflowDeclined);
			$this->assertEquals(BankLib::REASON_DECLINED, $eCashflowCandidateDeclined['reason'], $regime.' : une opération décochée reste à attribuer');
			$this->assertEquals(self::ACCOUNT_PURCHASE, $eCashflowCandidateDeclined['proposal']['accountNumber'], $regime.' : et garde le compte proposé, que le panneau reprendra');

			$this->assertEquals(0, $this->importOnly($eCashflowDeclined, $from, $to), $regime.' : l\'import n\'écrit pas une opération décochée');
			$this->assertEquals(\bank\Cashflow::WAITING, \bank\CashflowLib::getById($eCashflowDeclined['id'])['status'], $regime.' : elle reste en attente');
			$this->assertEquals($this->addCount($countBefore, declined: 1), $this->getCount($from, $to), $regime.' : et compte parmi les décochées');

		});

	}

	/**
	 * Une opération que l'import ne propose pas sort de la liste de la source, et la page la compte sous sa raison :
	 * le mois ne paraît pas terminé tant qu'il en reste. Décochée, elle reste dans la liste, qui la recoche.
	 */
	public function testEachRegimeAnUnproposedOperationLeavesTheListAndCountsUnderItsReason(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE or $this->requireAccount(self::ACCOUNT_SALARY) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			[$from, $to] = $this->getPeriod();

			$eFinancialYear = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();

			// La page pose les exercices sur la structure avant tout appel (`CompanyLib::load()`), et la synthèse les lit
			$this->eStructure['cFinancialYear'] = \financialYear\FinancialYearLib::getAll();
			$this->eStructure['eFinancialYear'] = $eFinancialYear;

			$countBefore = $this->getCount($from, $to);
			$unproposedBefore = count(BankLib::getUnproposedIds($this->getCandidates($from, $to)));
			$monthBefore = ResumeLib::getImportSummary($this->eStructure, $eFinancialYear)['months'][\Clock::month()];

			$memoProposed = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memoProposed, self::ACCOUNT_PURCHASE);
			}

			$memoShort = $this->getMemo();
			$this->createHistory($memoShort, self::ACCOUNT_PURCHASE);

			$memoAccounts = $this->getMemo();
			$this->createHistory($memoAccounts, self::ACCOUNT_PURCHASE);
			$this->createHistory($memoAccounts, self::ACCOUNT_SALARY);

			$eCashflowProof = $this->createCandidate($memoProposed);
			$eCashflowProof['proofStatus'] = \bank\Cashflow::MISSING;
			\bank\CashflowLib::update($eCashflowProof, ['proofStatus']);

			$cCashflowUnproposed = [
				'libellé jamais attribué' => $this->createCandidate($this->getMemo()),
				'libellé vide' => $this->createCandidate('1234'),
				BankLib::REASON_HISTORY => $this->createCandidate($memoShort),
				BankLib::REASON_ACCOUNTS => $this->createCandidate($memoAccounts),
				BankLib::REASON_METHOD => $this->createCandidate($memoProposed, hasMethod: FALSE),
				BankLib::REASON_PROOF => $eCashflowProof,
			];

			$eCashflowDeclined = $this->createCandidate($memoProposed);
			$eCashflowDeclined['declined'] = TRUE;
			\bank\CashflowLib::update($eCashflowDeclined, ['declined']);

			$cCashflowCandidate = $this->getCandidates($from, $to);
			$cCashflowListed = BankLib::getListed($cCashflowCandidate);

			foreach($cCashflowUnproposed as $motif => $eCashflow) {
				$this->assertFalse($cCashflowListed->offsetExists($eCashflow['id']), $regime.' : '.$motif.', l\'opération sort de la liste');
			}

			$this->assertTrue($cCashflowListed->offsetExists($eCashflowDeclined['id']), $regime.' : une opération décochée y reste');

			$unproposedIds = BankLib::getUnproposedIds($cCashflowCandidate);

			$this->assertEquals($unproposedBefore + count($cCashflowUnproposed), count($unproposedIds), $regime.' : la page les compte, et pas l\'opération décochée');
			$this->assertEquals([], array_diff(array_map(fn($eCashflow) => $eCashflow['id'], $cCashflowUnproposed), $unproposedIds), $regime.' : et y renvoie par leurs identifiants');

			$this->assertEquals($this->addCount($countBefore, declined: 1, unproposed: count($cCashflowUnproposed)), $this->getCount($from, $to), $regime.' : le mois compte à part les opérations non proposées');

			$month = ResumeLib::getImportSummary($this->eStructure, $eFinancialYear)['months'][\Clock::month()];
			$source = array_find($month['sources'], fn($source) => $source['type'] === 'bank');

			$this->assertEquals($monthBefore['unproposed'] + count($cCashflowUnproposed), $month['unproposed'], $regime.' : la synthèse du mois les compte');
			$this->assertEquals($month['unproposed'], count($month['unproposedIds']), $regime.' : et renvoie à chacune');
			$this->assertEquals([], array_diff(array_map(fn($eCashflow) => $eCashflow['id'], $cCashflowUnproposed), $month['unproposedIds']), $regime.' : par son identifiant');
			$this->assertEquals($monthBefore['declined'] + 1, $month['declined'], $regime.' : à part de celles que la liste montre');
			$this->assertEquals($countBefore['unproposed'] + count($cCashflowUnproposed), $source['unproposed'] ?? NULL, $regime.' : la source bancaire les porte');

		});

	}

	public function testEachRegimeAMonthOfUnproposedOperationsWaitsForItsAccounts(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			$eFinancialYear = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();

			$this->eStructure['cFinancialYear'] = \financialYear\FinancialYearLib::getAll();
			$this->eStructure['eFinancialYear'] = $eFinancialYear;

			$summaryBefore = ResumeLib::getImportSummary($this->eStructure, $eFinancialYear);

			// Un mois passé de l'exercice où rien n'est encore à faire, pour que l'opération non proposée y soit seule
			$monthEmpty = array_find($summaryBefore['months'], fn($month) => $month['future'] === FALSE and $month['remaining'] === 0 and $month['unproposed'] === 0 and $month['pending']['count'] === 0);

			if($this->assertTrue($monthEmpty !== NULL, $regime.' : l\'exercice a un mois sans rien à faire') === FALSE) {
				return;
			}

			$eCashflow = $this->createCandidate($this->getMemo(), date: $monthEmpty['date'].'-15');

			$summary = ResumeLib::getImportSummary($this->eStructure, $eFinancialYear);
			$month = $summary['months'][$monthEmpty['date']];

			$this->assertEquals(0, $month['todo'], $regime.' : le bouton n\'a rien à importer');
			$this->assertEquals(1, $month['unproposed'], $regime.' : la synthèse compte l\'opération non proposée');
			$this->assertEquals(1, $month['remaining'], $regime.' : le mois attend son compte');
			$this->assertEquals(ResumeLib::MONTH_TODO, $month['state'], $regime.' : la frise le dit à faire');
			$this->assertEquals($summaryBefore['remaining'] + 1, $summary['remaining'], $regime.' : l\'exercice aussi');

			$this->assertEquals(\ReloadLayerAction::class, $this->runSaveAccounts([$eCashflow], $monthEmpty['date'].'-01', []), $regime.' : la fenêtre s\'enregistre sans compte');

			$summaryAfter = ResumeLib::getImportSummary($this->eStructure, $eFinancialYear);

			$this->assertEquals([0, 0, $monthEmpty['state']], [$summaryAfter['months'][$monthEmpty['date']]['remaining'], $summaryAfter['months'][$monthEmpty['date']]['unproposed'], $summaryAfter['months'][$monthEmpty['date']]['state']], $regime.' : laissée sans compte, elle ne retient plus le mois');

		});

	}

	/**
	 * La synthèse du mois et le bloc de la page mènent à toutes les opérations non proposées, quel que soit leur compte :
	 * la liste montre autant de lignes que la synthèse en compte. Retirer leur jeton rend la liste du compte.
	 */
	public function testTheUnproposedLinkShowsAllItsOperations(): void {

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, FALSE);

		$eFinancialYear = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();

		$this->eStructure['cFinancialYear'] = \financialYear\FinancialYearLib::getAll();
		$this->eStructure['eFinancialYear'] = $eFinancialYear;

		// Un mois passé de l'exercice où rien n'est encore à faire, pour que les opérations non proposées y soient seules
		$monthEmpty = array_find(ResumeLib::getImportSummary($this->eStructure, $eFinancialYear)['months'], fn($month) => $month['future'] === FALSE and $month['remaining'] === 0 and $month['unproposed'] === 0 and $month['pending']['count'] === 0);

		if($this->assertTrue($monthEmpty !== NULL, 'l\'exercice a un mois sans rien à faire') === FALSE) {
			return;
		}

		$from = $monthEmpty['date'].'-01';
		$to = date('Y-m-t', strtotime($from));

		$eBankAccount = $this->getBankAccount();
		$eBankAccountOther = \bank\BankFixtureTest::createBankAccount();

		$eCashflowFirst = $this->createCandidate($this->getMemo(), date: $monthEmpty['date'].'-10');
		$eCashflowSecond = $this->createCandidate($this->getMemo(), date: $monthEmpty['date'].'-20');
		$eCashflowOther = $this->createCandidate($this->getMemo(), date: $monthEmpty['date'].'-05');

		// Par le modèle : le compte d'une opération vient de l'import de son relevé, qu'aucun geste ne rejoue
		$eCashflowOther['account'] = $eBankAccountOther;
		\bank\Cashflow::model()->select('account')->update($eCashflowOther);

		$month = ResumeLib::getImportSummary($this->eStructure, $eFinancialYear)['months'][$monthEmpty['date']];

		$this->assertEquals(3, count($month['unproposedIds']), 'la synthèse renvoie aux trois opérations');

		$dataView = new \stdClass();

		// Le membre regarde l'autre compte en dernier, ce que la liste retient
		$this->assertEquals(\ViewAction::class, $this->runOperations(['bankAccount' => $eBankAccountOther['id']], $dataView), 'l\'autre compte s\'affiche');

		parse_str(parse_url(BankUi::urlUnproposed($this->eStructure, $monthEmpty['date'], $month['unproposedIds']), PHP_URL_QUERY), $input);

		$this->assertEquals(\ViewAction::class, $this->runOperations($input, $dataView), 'le lien s\'affiche');
		$this->assertEquals([$eCashflowFirst['id'], $eCashflowSecond['id'], $eCashflowOther['id']], $this->sortIds($dataView->cCashflow), 'il montre les opérations de tous les comptes');
		$this->assertEquals(count($month['unproposedIds']), $dataView->nCashflow, 'autant que la synthèse en compte');
		$this->assertTrue($dataView->eBankAccountShown->empty(), 'sans se donner pour un compte');

		// Le jeton retiré, comme le fait celui de la boîte de recherche
		parse_str(parse_url(new \bank\CashflowOmniboxUi()->getUrl($this->eStructure, $dataView->omniboxContext, $dataView->omniboxFilters, ['ids' => NULL]), PHP_URL_QUERY), $inputAccount);

		$this->assertEquals(\ViewAction::class, $this->runOperations($inputAccount, $dataView), 'sans le jeton, la liste s\'affiche');
		$this->assertEquals($eBankAccountOther['id'], $dataView->eBankAccountShown['id'], 'sur le compte regardé en dernier');
		$this->assertEquals([$eCashflowOther['id']], $this->sortIds($dataView->cCashflow), 'et ne montre que les siennes');

	}

	/**
	 * Une opération sans compte bancaire, d'un import de relevé que la structure n'a pas fini, n'est pas de la
	 * source : ni proposée ni comptée parmi les non proposées, ni montrée par l'écran, qui la préparerait sans
	 * compte de banque à écrire.
	 */
	public function testEachRegimeAnOperationWithoutBankAccountIsNotOfTheSource(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			$memo = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memo, self::ACCOUNT_PURCHASE, $hasVat ? self::VAT_RATE_HISTORY : 0.0);
			}

			[$from, $to] = $this->getPeriod();

			// L'une que l'import proposerait, l'autre qu'il ne propose pas, toutes deux sans compte
			$eCashflowProposed = $this->createCandidate($memo);
			$eCashflowUnproposed = $this->createCandidate($this->getMemo());

			// Par le modèle : le compte d'une opération vient de l'import de son relevé, qu'aucun geste ne retire
			foreach([$eCashflowProposed, $eCashflowUnproposed] as $eCashflow) {
				$eCashflow['account'] = new \bank\BankAccount();
				\bank\Cashflow::model()->select('account')->update($eCashflow);
			}

			$cCashflow = $this->getCandidates($from, $to);

			$this->assertFalse($cCashflow->offsetExists($eCashflowProposed['id']), $regime.' : celle que l\'import proposerait n\'est pas de la source');
			$this->assertFalse(in_array($eCashflowUnproposed['id'], BankLib::getUnproposedIds($cCashflow)), $regime.' : celle qu\'il ne propose pas n\'est pas comptée parmi les non proposées');

			$counts = BankLib::countByMonth($this->eStructure, $from, $to);
			$unproposedIds = array_merge(...array_column($counts, 'unproposedIds'));

			$this->assertFalse(in_array($eCashflowUnproposed['id'], $unproposedIds), $regime.' : ni par la synthèse du mois');

			$cCashflowListed = BankLib::getListed($cCashflow);
			BankLib::prepareList($this->eStructure, $cCashflowListed, TRUE);

			$this->assertFalse($cCashflowListed->offsetExists($eCashflowProposed['id']), $regime.' : l\'écran ne la montre pas');

		});

	}

	private function sortIds(\Collection $cCashflow): array {

		$ids = $cCashflow->getIds();
		sort($ids);

		return $ids;

	}

	/**
	 * La liste des opérations bancaires, exécutée comme le navigateur sous l'auteur du décor ; sur une `ViewAction`,
	 * ce que la page passe à la vue est rendu dans `$dataView`. Le modèle est `bank/test/SearchEmpty.t.php`.
	 */
	private function runOperations(array $input, \stdClass &$dataView): string {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\User::model()->select(\user\User::getSelection())->whereEmail(\structure\FixtureLib::AUTHOR)->get());

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'GET');

		// StructureLib::load() lit REQUEST('structure'), et la page lit GET()
		$request = array_map(strval(...), $input) + ['structure' => (string)static::STRUCTURE];

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [$request, [], $request];

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, '@/banque/operations'), new \stdClass());
			return 'aucune action';
		} catch(\ViewAction $action) {
			$dataView = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);
			return \ViewAction::class;
		} catch(\Action $action) {
			return get_class($action);
		} catch(\Throwable $exception) {
			return get_class($exception).' '.$exception->getMessage();
		} finally {
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
			\user\ConnectionLib::setOnline($eUserInitial);
		}

	}

	public function testEachRegimeTwoRatesKeepTheOperationToAllocate(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			// Deux taux ne s'écrivent qu'en étant assujettie
			if($hasVat === FALSE) {
				return;
			}

			$this->setRegime($accountingMode, $hasVat);

			$memo = $this->getMemo();
			$this->createHistory($memo, self::ACCOUNT_PURCHASE, self::VAT_RATE_HISTORY);
			$this->createHistory($memo, self::ACCOUNT_PURCHASE, self::VAT_RATE_HISTORY);
			$this->createHistory($memo, self::ACCOUNT_PURCHASE, self::VAT_RATE);

			$this->assertEquals(BankLib::REASON_RATES, $this->getCandidate($this->createCandidate($memo))['reason'], $accountingMode.' : un libellé attribué à deux taux ne propose rien');

		});

	}

	/**
	 * Une immobilisation et sa cession ne s'écrivent pas seules : le panneau crée la fiche, ou mène à la cession
	 * de celle qu'il désigne, ce que l'import ne sait pas faire.
	 */
	public function testEachRegimeAnAssetOrADisposalKeepsTheOperationToAllocate(): void {

		if(
			$this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE or
			$this->requireAccount(self::ACCOUNT_ASSET) === FALSE or
			$this->requireAccount(self::ACCOUNT_DISPOSAL) === FALSE
		) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			foreach([self::ACCOUNT_ASSET => BankLib::REASON_ASSET, self::ACCOUNT_DISPOSAL => BankLib::REASON_DISPOSAL] as $class => $reason) {

				$memo = $this->getMemo();

				for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
					$this->createHistory($memo, (string)$class);
				}

				[$from, $to] = $this->getPeriod();

				$eCashflowCandidate = $this->getCandidate($this->createCandidate($memo));
				$this->assertEquals($reason, $eCashflowCandidate['reason'], $regime.' : le compte '.$class.' reste à attribuer');
				$this->assertEquals((string)$class, $eCashflowCandidate['proposal']['accountNumber'], $regime.' : et garde le compte '.$class.', que le panneau reprendra');
				$this->assertEquals(0, $this->importOnly($eCashflowCandidate, $from, $to), $regime.' : l\'import n\'écrit pas le compte '.$class);

			}

		});

	}

	/**
	 * Un débit qui paie une échéance d'emprunt se partage au panneau entre capital, intérêts et assurance, même
	 * quand l'historique n'a retenu qu'un compte. Le livre des recettes n'a pas de compte d'emprunt, et rien n'y
	 * est reconnu (`LoanLib::acceptAccount()`).
	 */
	public function testEachRegimeALoanDueKeepsTheOperationToAllocate(): void {

		$this->setClock(self::LOAN_CLOCK);

		if(
			$this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE or
			$this->requireAccount(self::ACCOUNT_INTEREST) === FALSE
		) {
			return;
		}

		// L'emprunt exige son auteur, que \loan\LoanLib::create() lit sur l'utilisateur connecté
		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\User::model()->select(\user\User::getSelection())->whereEmail(\structure\FixtureLib::AUTHOR)->get());

		$eThirdParty = new \thirdParty\ThirdParty(['name' => 'Banque des emprunts '.uniqid()]);

		// Sans build() : il ne vérifierait que le nom, requis et unique, que le cas choisit hors du décor
		\thirdParty\ThirdPartyLib::create($eThirdParty);

		$fw = new \FailWatch();

		$eLoan = new \loan\Loan(['eFinancialYear' => \loan\LoanLib::getFinancialYear($this->eStructure)]);
		$eLoan->build(\loan\LoanLib::getPropertiesCreate()($eLoan), [
			'name' => 'Prêt du décor',
			'status' => \loan\Loan::SIGNED,
			'accountLabel' => '164',
			'bankAccount' => (string)$this->getBankAccount()['id'],
			'thirdParty' => (string)$eThirdParty['id'],
			'capital' => '20000',
			'releasedAt' => '2024-03-01',
			'firstDueAt' => '2024-04-15',
			'frequency' => \loan\Loan::MONTHLY,
			'dues' => '96',
			'rate' => '4.5',
			'method' => \loan\Loan::CONSTANT_PAYMENT,
			'deferral' => '0',
			'deferralType' => '',
			'insurance' => '',
			'fees' => '',
			'knownAt' => '',
			'knownCapital' => '',
		]);

		$this->assertTrue($fw->ok(), 'l\'emprunt se crée sans refus ('.implode(', ', array_column($fw->get(), 1)).')');

		\loan\LoanLib::create($eLoan);

		\user\ConnectionLib::setOnline($eUserInitial);

		$dues = array_filter(
			\loan\ScheduleLib::computeTable(\loan\LoanLib::getById($eLoan['id']), new \Collection()),
			fn(array $row) => $row['date'] === self::LOAN_DUE_DATE
		);

		if($this->assertEquals(1, count($dues), 'le tableau de l\'emprunt a une échéance au '.self::LOAN_DUE_DATE) === FALSE) {
			return;
		}

		$total = first($dues)['total'];

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($total) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			$memo = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memo, self::ACCOUNT_INTEREST);
			}

			$eCashflowDue = $this->createBankCashflow(\bank\Cashflow::DEBIT, -1 * $total, $memo.' '.mt_rand(10000, 99999), self::LOAN_DUE_DATE);
			$eCashflowDue['suggestedMethod'] = $this->getMethod();

			// Par le modèle : le moyen se déduit à l'import du relevé, qu'aucun geste ne rejoue sur une opération posée
			\bank\Cashflow::model()->select('suggestedMethod')->update($eCashflowDue);

			$this->assertEquals(
				($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) ? NULL : BankLib::REASON_LOAN,
				$this->getCandidate($eCashflowDue)['reason'],
				$regime.' : l\'échéance reconnue reste à attribuer, sauf au livre des recettes'
			);

		});

	}

	/**
	 * Une opération dont la banque attend autre chose n'est pas de la source : la suggestion de rapprochement
	 * dit qu'elle se règle par une facture.
	 */
	public function testAPendingSuggestionTakesTheOperationOutOfTheSource(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		$memo = $this->getMemo();

		for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
			$this->createHistory($memo, self::ACCOUNT_PURCHASE);
		}

		[$from, $to] = $this->getPeriod();
		$countBefore = $this->getCount($from, $to);

		$eCashflow = $this->createCandidate($memo);

		$this->assertTrue($this->getCandidates($from, $to)->offsetExists($eCashflow['id']), 'sans suggestion, l\'opération est de la source');

		// Sans SuggestionLib : la suggestion naît du calcul de rapprochement, qui demanderait une facture réglée au même montant
		$eSuggestion = new Suggestion([
			'cashflow' => $eCashflow,
			'invoice' => $this->createSellingInvoice(self::AMOUNT),
			'status' => Suggestion::WAITING,
			'reason' => new \Set(Suggestion::AMOUNT),
			'source' => Suggestion::INVOICE,
			'weight' => 1,
		]);

		Suggestion::model()->insert($eSuggestion);

		$this->assertFalse($this->getCandidates($from, $to)->offsetExists($eCashflow['id']), 'une suggestion en attente sort l\'opération de la source');
		$this->assertEquals($this->addCount($countBefore, suggested: 1), $this->getCount($from, $to), 'et elle y attend sa réponse, ni prête ni sans compte');

	}

	/** La synthèse porte la source bancaire en trésorerie comme à l'engagement, où elle règle les factures ouvertes. */
	public function testTheSourceExistsUnderAccrual(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		foreach([\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL] as $accountingType) {

			$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE, $accountingType);

			$memo = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memo, self::ACCOUNT_PURCHASE);
			}

			$this->createCandidate($memo);

			$eFinancialYear = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();

			// La page pose les exercices sur la structure avant tout appel (`CompanyLib::load()`), et la synthèse les lit
			$this->eStructure['cFinancialYear'] = \financialYear\FinancialYearLib::getAll();
			$this->eStructure['eFinancialYear'] = $eFinancialYear;

			$summary = ResumeLib::getImportSummary($this->eStructure, $eFinancialYear);
			$types = array_column($summary['months'][\Clock::month()]['sources'], 'type');

			$this->assertTrue(in_array('bank', $types, TRUE), $accountingType.' : la synthèse porte la source bancaire');

		}

	}

	/**
	 * Un justificatif rattaché qui confirme l'opération donne ses montants à l'écriture : la base et la TVA lues,
	 * ici 35,01 et 6,99, que le calcul depuis le taux n'aurait pas rendues (35,00 et 7,00), et son tiers, que
	 * l'opération n'a pas. Sans TVA, il ne contrôle que le TTC, et l'écriture reste le TTC sur le compte.
	 */
	public function testEachRegimeAConfirmingProofGivesItsAmountsAndThirdParty(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			$memo = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memo, self::ACCOUNT_PURCHASE, $hasVat ? self::VAT_RATE_HISTORY : 0.0);
			}

			[$from, $to] = $this->getPeriod();

			$eCashflow = $this->createCandidate($memo);
			$eProof = $this->createProof(['vatByRate' => [['rate' => self::VAT_RATE_HISTORY, 'base' => 35.01, 'amount' => 6.99]]]);
			$this->attachProof($eProof, $eCashflow);

			$eCashflowCandidate = $this->getCandidate($eCashflow);

			$this->assertEquals(NULL, $eCashflowCandidate['reason'], $regime.' : le justificatif confirme la proposition');
			$this->assertEquals($eProof['id'], $eCashflowCandidate['proposal']['eProof']['id'], $regime.' : la proposition nomme le justificatif');
			$this->assertTrue(str_contains(new BankUi()->getReferenceAmountDateCustomer($eCashflowCandidate)[0], '<a href="'.\proof\ProofUi::urlPreview($eProof).'">'), $regime.' : son nom ouvre le document sans quitter la liste');

			$this->assertEquals(1, $this->importOnly($eCashflow, $from, $to), $regime.' : l\'import écrit l\'opération');

			$cOperation = \journal\OperationCashflowLib::getOperationsByCashflows([$eCashflow['id']]);
			$cOperationVat = $cOperation->find(fn($e) => \account\AccountLabelLib::isFromClass($e['accountLabel'], (string)\account\AccountSetting::VAT_CLASS));
			[$eOperation] = $this->splitAllocation($cOperation->find(fn($e) => \account\AccountLabelLib::isFromClass($e['accountLabel'], (string)\account\AccountSetting::VAT_CLASS) === FALSE));

			$this->assertEquals($hasVat ? 35.01 : self::AMOUNT, (float)$eOperation['amount'], $regime.' : '.($hasVat ? 'la charge est la base lue' : 'la charge est le TTC'));
			$this->assertEquals($hasVat ? [6.99] : [], array_map(fn($e) => (float)$e['amount'], array_values($cOperationVat->getArrayCopy())), $regime.' : '.($hasVat ? 'la TVA est celle lue' : 'aucune ligne de TVA'));
			$this->assertEquals($eProof['thirdParty']['id'], $eOperation['thirdParty']['id'], $regime.' : le tiers des lignes est celui du justificatif');

		});

	}

	/**
	 * Le panneau ouvert depuis une ligne que confirme un justificatif tire son écriture du justificatif, qui ne
	 * désigne pas de compte : le compte et la règle de TVA de l'historique s'y posent, comme l'import les écrit.
	 * Un justificatif qui ne confirme pas la ligne laisse l'écriture telle que le justificatif la donne.
	 */
	public function testEachRegimeTheAllocatePanelKeepsTheAccountOfAConfirmedLine(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			$memo = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memo, self::ACCOUNT_PURCHASE, $hasVat ? self::VAT_RATE_HISTORY : 0.0);
			}

			$eCashflowConfirmed = $this->createCandidate($memo);
			$this->attachProof($this->createProof(), $eCashflowConfirmed);

			$eCashflowDoubt = $this->createCandidate($memo);
			$this->attachProof($this->createProof(['currency' => 'USD']), $eCashflowDoubt);

			foreach([[$eCashflowConfirmed, TRUE], [$eCashflowDoubt, FALSE]] as [$eCashflow, $isConfirmed]) {

				$eCashflowCandidate = $this->getCandidate($eCashflow);
				$eFinancialYear = $eCashflowCandidate['proposal']['eFinancialYear'];

				// L'écriture que le panneau tire d'un justificatif dont le tiers n'a pas de compte habituel
				$cOperation = new \Collection([
					new \journal\Operation(['account' => new \account\Account(), 'accountNumber' => NULL, 'accountLabel' => NULL])
				]);

				BankLib::applyAllocateAccount($this->eStructure, $eCashflowCandidate, $cOperation, $eFinancialYear);

				$eOperation = $cOperation->first();

				if($isConfirmed) {
					$this->assertEquals(self::ACCOUNT_PURCHASE, $eOperation['accountNumber'], $regime.' : le compte est celui de l\'historique');
					$this->assertEquals($hasVat ? $eCashflowCandidate['proposal']['vatRule'] : NULL, $eOperation['vatRule'], $regime.' : la règle de TVA est celle de l\'historique');
					$this->assertEquals(\account\AccountLib::askByClass(self::ACCOUNT_PURCHASE, $eFinancialYear)['journalCode']['id'], \journal\OperationLib::getJournalCodeByDefault($cOperation, $eFinancialYear)['id'], $regime.' : le journal est celui du compte, où l\'import écrit');
				} else {
					$this->assertEquals(NULL, $eOperation['accountNumber'], $regime.' : un justificatif en doute laisse le compte vide');
				}

			}

		});

	}

	/**
	 * Chaque doute du justificatif rattaché retire la proposition que l'historique seul aurait faite, avec sa
	 * raison. Un taux que l'historique n'a jamais pris n'en est un que pour une structure redevable de la TVA ;
	 * une devise absente et une TVA arrondie d'un centime par le document n'en sont pas, ni l'absence de taux pour
	 * une structure qui n'est pas redevable, dont l'écriture porte tout le TTC au compte.
	 */
	public function testEachRegimeEachProofDoubtKeepsTheOperationToAllocate(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			$memo = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memo, self::ACCOUNT_PURCHASE, $hasVat ? self::VAT_RATE_HISTORY : 0.0);
			}

			$isCashReceiptsExempted = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS and $hasVat === FALSE);
			$reasonAutoLiquidation = $isCashReceiptsExempted ? NULL : BankLib::REASON_PROOF_AUTO_LIQUIDATION;

			$cases = [
				'en cours de lecture' => [['reading' => \proof\Proof::READING], BankLib::REASON_PROOF_UNREAD],
				'illisible' => [['reading' => \proof\Proof::UNREADABLE], BankLib::REASON_PROOF_UNREAD],
				'sans nature' => [['nature' => NULL], BankLib::REASON_PROOF_NATURE],
				'autre document' => [['nature' => \proof\Proof::OTHER], BankLib::REASON_PROOF_NATURE],
				'retrait d\'espèces' => [['nature' => \proof\Proof::CASH_WITHDRAWAL], BankLib::REASON_PROOF_NATURE],
				'avis de versement' => [['nature' => \proof\Proof::PAYMENT_NOTICE], BankLib::REASON_PROOF_NATURE],
				'relevé de versements' => [['nature' => \proof\Proof::PAYOUT_STATEMENT], BankLib::REASON_PROOF_NATURE],
				'paiement d\'impôt' => [['nature' => \proof\Proof::TAX_PAYMENT], BankLib::REASON_PROOF_NATURE],
				'facture de vente face à un débit' => [['direction' => \proof\Proof::OUT], BankLib::REASON_PROOF_DIRECTION],
				'avoir d\'achat face à un débit' => [['nature' => \proof\Proof::CREDIT_NOTE, 'amount' => -1 * self::AMOUNT, 'vatByRate' => [['rate' => self::VAT_RATE_HISTORY, 'base' => -35.0, 'amount' => -7.0]]], BankLib::REASON_PROOF_DIRECTION],
				'en dollars' => [['currency' => 'USD'], BankLib::REASON_PROOF_CURRENCY],
				'sans devise, donc en euros' => [['currency' => NULL], NULL],
				'sans tiers' => [['thirdParty' => new \thirdParty\ThirdParty()], BankLib::REASON_PROOF_THIRD_PARTY_MISSING],
				'un centime de plus' => [['amount' => 42.01, 'vatByRate' => [['rate' => self::VAT_RATE_HISTORY, 'base' => 35.01, 'amount' => 7.0]]], BankLib::REASON_PROOF_AMOUNT],
				'sans taux de TVA' => [['vatByRate' => NULL], $hasVat ? BankLib::REASON_PROOF_VAT_NONE : NULL],
				'autoliquidé sans taux' => [['vatAutoLiquidation' => TRUE, 'vatByRate' => NULL], $reasonAutoLiquidation],
				'autoliquidé à 0 %' => [['vatAutoLiquidation' => TRUE, 'vatByRate' => [['rate' => 0.0, 'base' => self::AMOUNT, 'amount' => 0.0]]], $reasonAutoLiquidation],
				'autoliquidé qui facture une TVA' => [['vatAutoLiquidation' => TRUE], NULL],
				'deux taux' => [['vatByRate' => [['rate' => self::VAT_RATE_HISTORY, 'base' => 25.0, 'amount' => 5.0], ['rate' => 5.5, 'base' => 11.37, 'amount' => 0.63]]], BankLib::REASON_PROOF_VAT_RATES],
				'base et TVA à un centime du TTC' => [['vatByRate' => [['rate' => self::VAT_RATE_HISTORY, 'base' => 35.0, 'amount' => 6.99]]], BankLib::REASON_PROOF_VAT_TOTAL],
				'taux sans base' => [['vatByRate' => [['rate' => self::VAT_RATE_HISTORY, 'base' => NULL, 'amount' => 7.0]]], BankLib::REASON_PROOF_VAT_TOTAL],
				'base nulle et TVA du montant du TTC' => [['vatByRate' => [['rate' => self::VAT_RATE_HISTORY, 'base' => 0.0, 'amount' => self::AMOUNT]]], BankLib::REASON_PROOF_VAT_AMOUNT],
				'base et TVA de signes contraires' => [['vatByRate' => [['rate' => self::VAT_RATE_HISTORY, 'base' => 50.4, 'amount' => -8.4]]], BankLib::REASON_PROOF_VAT_AMOUNT],
				'TVA à deux centimes du taux' => [['vatByRate' => [['rate' => self::VAT_RATE_HISTORY, 'base' => 35.02, 'amount' => 6.98]]], BankLib::REASON_PROOF_VAT_AMOUNT],
				'TVA arrondie d\'un centime par le document' => [['vatByRate' => [['rate' => self::VAT_RATE_HISTORY, 'base' => 35.01, 'amount' => 6.99]]], NULL],
				'taux jamais pris pour ce libellé' => [['vatByRate' => [['rate' => 5.5, 'base' => 39.81, 'amount' => 2.19]]], $hasVat ? BankLib::REASON_PROOF_VAT_RATE : NULL],
			];

			foreach($cases as $case => [$properties, $reason]) {

				$eCashflow = $this->createCandidate($memo);
				$this->attachProof($this->createProof($properties), $eCashflow);

				$this->assertEquals($reason, $this->getCandidate($eCashflow)['reason'], $regime.', justificatif '.$case);

			}

			$eCashflowOther = $this->createCandidate($memo);
			$this->setSuggestedThirdParty($eCashflowOther, $this->createThirdParty());
			$this->attachProof($this->createProof(), $eCashflowOther);

			$this->assertEquals(BankLib::REASON_PROOF_THIRD_PARTY, $this->getCandidate($eCashflowOther)['reason'], $regime.' : un autre tiers sur l\'opération est un doute');

			$eCashflowSeveral = $this->createCandidate($memo);
			$this->attachProof($this->createProof(), $eCashflowSeveral);
			$this->attachProof($this->createProof(), $eCashflowSeveral);

			$this->assertEquals(BankLib::REASON_PROOF_SEVERAL, $this->getCandidate($eCashflowSeveral)['reason'], $regime.' : deux justificatifs sur une opération');

			$eCashflowShared = $this->createCandidate($memo);
			$eCashflowSharedOther = $this->createCandidate($memo);
			$eProofShared = $this->createProof();
			$this->attachProof($eProofShared, $eCashflowShared);
			$this->attachProof($eProofShared, $eCashflowSharedOther);

			$this->assertEquals(BankLib::REASON_PROOF_SHARED, $this->getCandidate($eCashflowShared)['reason'], $regime.' : un justificatif sur deux opérations');

		});

	}

	/**
	 * L'historique d'achats autoliquidés se suit sans justificatif : la somme payée est le hors taxes, et la TVA s'y
	 * ajoute, due et déductible, à l'import comme au panneau.
	 */
	public function testAnAutoLiquidatedHistoryTakesTheAmountAsExcludingVat(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		foreach([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH_RECEIPTS] as $accountingMode) {

			$this->setRegime($accountingMode, TRUE);

			foreach([[20.0, 8.4], [10.0, 4.2], [5.5, 2.31]] as [$vatRate, $vat]) {

				$label = $accountingMode.' à '.$vatRate.' %';
				$memo = $this->getMemo();

				for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
					$this->createAutoLiquidatedHistory($memo, $vatRate);
				}

				$eCashflow = $this->createCandidate($memo);
				$eCashflowCandidate = $this->getCandidate($eCashflow);

				$this->assertEquals([NULL, \journal\Operation::VAT_AUTO_LIQUIDATION], [$eCashflowCandidate['reason'], $eCashflowCandidate['proposal']['vatRule']], $label.' : l\'historique propose l\'autoliquidation');

				$cOperation = BankLib::getAllocateOperations($this->eStructure, \bank\CashflowLib::getById($eCashflow['id']), self::AMOUNT, $this->getFinancialYear());

				$this->assertEquals([[self::AMOUNT, $vat]], array_values(array_map(fn($e) => [$e['amount'], $e['vatAmount']], $cOperation->getArrayCopy())), $label.' : le panneau présente le montant payé hors taxes');

				[$from, $to] = $this->getPeriod();

				$this->assertEquals(1, $this->importOnly($eCashflow, $from, $to), $label.' : l\'import écrit l\'opération');
				$this->assertEquals('4452 credit '.$vat.', 445662 debit '.$vat.', 512 credit 42, 601 debit 42', $this->getWrittenAmounts($eCashflow), $label.' : la charge au montant payé, la TVA due et déductible');

				$eCashflowRefund = $this->createBankCashflow(\bank\Cashflow::CREDIT, self::AMOUNT, $memo.' '.mt_rand(10000, 99999));
				$eCashflowRefund['suggestedMethod'] = $this->getMethod();
				\bank\Cashflow::model()->select('suggestedMethod')->update($eCashflowRefund); // Par le modèle, comme createCandidate()

				$this->assertEquals(1, $this->importOnly($eCashflowRefund, $from, $to), $label.' : l\'import écrit le remboursement');
				$this->assertEquals('4452 debit '.$vat.', 445662 credit '.$vat.', 512 debit 42, 601 credit 42', $this->getWrittenAmounts($eCashflowRefund), $label.' : le remboursement en sens inverse');

			}

		}

	}

	/**
	 * La TVA due d'un achat autoliquidé peut être saisie dans une charge qui n'en dit pas le taux : en franchise, ou
	 * chez une structure redevable qui n'en déduit qu'une partie. Une seule écriture de ce genre suffit à laisser
	 * l'opération sans justificatif à attribuer, et le panneau ne présente pas la charge sans sa TVA. Le livre des recettes
	 * en franchise n'inscrit que le montant payé.
	 */
	public function testEachRegimeAVatDueInTheHistoryKeepsTheOperationToAllocate(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			$isImported = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS and $hasVat === FALSE);

			$memo = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memo, self::ACCOUNT_PURCHASE, 0.0);
			}

			$eCashflow = $this->createCandidate($memo);

			$this->assertEquals(NULL, $this->getCandidate($eCashflow)['reason'], $regime.' : sans TVA due, l\'historique est suivi');

			$this->createHistoryLines($memo, [
				[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, 50.4, 0.0, 0.0, NULL],
				[\account\AccountSetting::VAT_TO_PAY_INTRACOM_CLASS, \journal\Operation::CREDIT, 8.4, 0.0, 0.0, NULL],
			]);

			// Une attribution ordinaire de plus, après elle, n'y change rien
			$this->createHistory($memo, self::ACCOUNT_PURCHASE, 0.0);

			$this->assertEquals($isImported ? NULL : BankLib::REASON_AUTO_LIQUIDATION, $this->getCandidate($eCashflow)['reason'], $regime.' : une seule écriture avec sa TVA due la laisse à attribuer');

			$cOperation = BankLib::getAllocateOperations($this->eStructure, \bank\CashflowLib::getById($eCashflow['id']), self::AMOUNT, $this->getFinancialYear());

			$this->assertEquals($isImported ? 1 : 0, $cOperation->count(), $regime.' : ce que le panneau présente');

			$eCashflowDeclined = $this->createCandidate($memo);
			$eCashflowDeclined['declined'] = TRUE;
			\bank\CashflowLib::update($eCashflowDeclined, ['declined']);

			$cOperation = BankLib::getAllocateOperations($this->eStructure, \bank\CashflowLib::getById($eCashflowDeclined['id']), self::AMOUNT, $this->getFinancialYear());

			$this->assertEquals($isImported ? 1 : 0, $cOperation->count(), $regime.' : ce que le panneau présente d\'une opération désactivée');

			$eCashflowListed = $this->getCandidate($eCashflowDeclined);
			BankLib::prepareList($this->eStructure, new \Collection([$eCashflowListed]), TRUE);

			$this->assertEquals($isImported ? \account\AccountLabelLib::pad(self::ACCOUNT_PURCHASE) : '', first($eCashflowListed['operations'])[FecLib::FEC_COLUMN_ACCOUNT_LABEL], $regime.' : ce que la liste montre d\'une opération désactivée');

			$eCashflowProof = $this->createCandidate($memo);
			$this->attachProof($this->createProof(['vatByRate' => [['rate' => 0.0, 'base' => self::AMOUNT, 'amount' => 0.0]]]), $eCashflowProof);

			$this->assertEquals(NULL, $this->getCandidate($eCashflowProof)['reason'], $regime.' : un justificatif sans la mention tranche');

		});

	}

	/**
	 * À l'engagement, une charge directe chez un fournisseur jamais facturé suit les mêmes règles qu'en trésorerie : ni un
	 * ticket autoliquidé, ni un historique avec sa TVA due ne s'importent sans elle.
	 */
	public function testAnAccrualChargeWithItsVatDueIsKeptToAllocate(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		foreach([TRUE, FALSE] as $hasVat) {

			$regime = 'engagement'.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, $hasVat, \financialYear\FinancialYear::ACCRUAL);

			$memo = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memo, self::ACCOUNT_PURCHASE, 0.0);
			}

			$eCashflow = $this->createCandidate($memo);

			$this->assertEquals(NULL, $this->getCandidate($eCashflow)['reason'], $regime.' : sans TVA due, l\'historique est suivi');

			$eCashflowReceipt = $this->createCandidate($memo);
			$this->attachProof($this->createProof(['nature' => \proof\Proof::RECEIPT, 'vatAutoLiquidation' => TRUE, 'vatByRate' => NULL]), $eCashflowReceipt);

			$this->assertEquals(BankLib::REASON_PROOF_AUTO_LIQUIDATION, $this->getCandidate($eCashflowReceipt)['reason'], $regime.' : un ticket autoliquidé');
			$this->assertEquals(NULL, BankLib::getChargeRefusal($this->eStructure, \bank\CashflowLib::getById($eCashflowReceipt['id']), $this->getFinancialYear()), $regime.' : le panneau attribue le ticket');

			$this->createHistoryLines($memo, [
				[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, 50.4, 0.0, 0.0, NULL],
				[\account\AccountSetting::VAT_TO_PAY_INTRACOM_CLASS, \journal\Operation::CREDIT, 8.4, 0.0, 0.0, NULL],
			]);

			$this->assertEquals(BankLib::REASON_AUTO_LIQUIDATION, $this->getCandidate($eCashflow)['reason'], $regime.' : un historique avec sa TVA due');

		}

	}

	/**
	 * Un justificatif qui facture sa TVA ne prend pas l'autoliquidation que l'historique du libellé donne au même taux :
	 * l'écriture passerait la TVA facturée pour une TVA due.
	 */
	public function testAProofWithItsVatNeverTakesAnAutoLiquidatedHistory(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		foreach([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH_RECEIPTS] as $accountingMode) {

			$this->setRegime($accountingMode, TRUE);

			$memo = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createAutoLiquidatedHistory($memo, self::VAT_RATE_HISTORY);
			}

			$eCashflow = $this->createCandidate($memo);
			$this->attachProof($this->createProof(), $eCashflow);

			$this->assertEquals(BankLib::REASON_PROOF_VAT_RATE, $this->getCandidate($eCashflow)['reason'], $accountingMode.' : l\'autoliquidation seule n\'est pas sa règle');

			$this->createHistory($memo, self::ACCOUNT_PURCHASE, self::VAT_RATE_HISTORY);

			$this->assertEquals([NULL, \journal\Operation::VAT_STD_DEDUCTIBLE], [$this->getCandidate($eCashflow)['reason'], $this->getCandidate($eCashflow)['proposal']['vatRule']], $accountingMode.' : un achat ordinaire du même libellé la donne');

			[$from, $to] = $this->getPeriod();

			$this->assertEquals(1, $this->importOnly($eCashflow, $from, $to), $accountingMode.' : l\'import écrit l\'achat ordinaire');
			$this->assertEquals('44566 debit 7, 512 credit 42, 601 debit 35', $this->getWrittenAmounts($eCashflow), $accountingMode.' : la somme payée est lue TVA comprise');

		}

	}

	private function createAutoLiquidatedHistory(string $memo, float $vatRate): void {
		$this->createHistoryLines($memo, [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, self::AMOUNT, $vatRate, round(self::AMOUNT * $vatRate / 100, 2), \journal\Operation::VAT_AUTO_LIQUIDATION]]);
	}

	/**
	 * Une opération attribuée au panneau en plusieurs lignes, sous le libellé suivi d'un numéro.
	 *
	 * @param list<array{0: string, 1: string, 2: float, 3: float, 4: float, 5: ?string}> $lines Le compte, le sens, le montant hors taxes, le taux, la TVA et sa règle
	 */
	private function createHistoryLines(string $memo, array $lines): void {

		$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -1 * self::AMOUNT, $memo.' '.mt_rand(10000, 99999));

		$fw = new \FailWatch();

		$cOperation = \journal\OperationLib::prepareOperations($this->eStructure, [
			'financialYear' => $this->getFinancialYear()['id'],
			'journalCode' => $this->getJournalCode(-1 * self::AMOUNT)['id'],
			'paymentMethod' => $this->getMethod()['id'],
			'paymentDate' => $eCashflow['date'],
			'date' => array_fill(0, count($lines), $eCashflow['date']),
			'accountNumber' => array_column($lines, 0),
			'accountLabel' => array_map(fn(array $line) => \account\AccountLabelLib::pad($line[0]), $lines),
			'description' => array_fill(0, count($lines), $memo),
			'document' => array_fill(0, count($lines), ''),
			'thirdParty' => array_fill(0, count($lines), ''),
			'type' => array_column($lines, 1),
			'amount' => array_column($lines, 2),
			'vatRate' => array_column($lines, 3),
			'vatValue' => array_column($lines, 4),
			'vatRule' => array_column($lines, 5),
		], 'create', $eCashflow);

		$this->assertTrue($cOperation->notEmpty(), 'l\'attribution de l\'historique s\'écrit : '.$fw);

	}

	/** Les lignes écrites pour l'opération, triées : le compte sans ses zéros de fin, le sens et le montant. */
	private function getWrittenAmounts(\bank\Cashflow $eCashflow): string {

		$amounts = [];

		foreach(\journal\OperationCashflowLib::getOperationsByCashflows([$eCashflow['id']]) as $eOperation) {
			$amounts[] = rtrim($eOperation['accountLabel'], '0').' '.$eOperation['type'].' '.$eOperation['amount'];
		}

		sort($amounts);

		return implode(', ', $amounts);

	}

	/**
	 * Un historique passé sans TVA ne suffit pas à une pièce autoliquidée à 0 %, facture ou avoir : la structure redevable
	 * déclare la TVA et la déduit, celle en franchise la doit, et l'opération reste à attribuer. La même pièce sans la
	 * mention suit l'historique. Au livre des recettes en franchise, seul le montant payé s'inscrit : l'import l'écrit, et
	 * la fiche du justificatif annonce la TVA due.
	 */
	public function testEachRegimeAnAutoLiquidatedProofNeverFollowsAHistoryWithoutVat(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			$isImported = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS and $hasVat === FALSE);
			$reason = $isImported ? NULL : BankLib::REASON_PROOF_AUTO_LIQUIDATION;

			$memo = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memo, self::ACCOUNT_PURCHASE, 0.0);
			}

			$properties = ['vatByRate' => [['rate' => 0.0, 'base' => self::AMOUNT, 'amount' => 0.0]]];

			$eCashflowPlain = $this->createCandidate($memo);
			$this->attachProof($this->createProof($properties), $eCashflowPlain);

			$this->assertEquals(NULL, $this->getCandidate($eCashflowPlain)['reason'], $regime.' : à 0 % sans la mention, l\'historique est suivi');

			$eCashflowRefund = $this->createBankCashflow(\bank\Cashflow::CREDIT, self::AMOUNT, $memo.' '.mt_rand(10000, 99999));
			$eCashflowRefund['suggestedMethod'] = $this->getMethod();
			\bank\Cashflow::model()->select('suggestedMethod')->update($eCashflowRefund); // Par le modèle, comme createCandidate()

			$this->attachProof($this->createProof([
				'nature' => \proof\Proof::CREDIT_NOTE,
				'amount' => -1 * self::AMOUNT,
				'vatAutoLiquidation' => TRUE,
				'vatByRate' => [['rate' => 0.0, 'base' => -1 * self::AMOUNT, 'amount' => 0.0]],
			]), $eCashflowRefund);

			$this->assertEquals($reason, $this->getCandidate($eCashflowRefund)['reason'], $regime.' : un avoir autoliquidé suit la même règle');

			$eCashflow = $this->createCandidate($memo);
			$eProof = $this->createProof($properties + ['vatAutoLiquidation' => TRUE]);
			$this->attachProof($eProof, $eCashflow);

			$this->assertEquals($reason, $this->getCandidate($eCashflow)['reason'], $regime.' : la facture autoliquidée');

			[$from, $to] = $this->getPeriod();

			$this->assertEquals($isImported ? 1 : 0, $this->importOnly($eCashflow, $from, $to), $regime.' : ce que l\'import en écrit');
			$this->assertEquals($isImported ? \bank\Cashflow::ALLOCATED : \bank\Cashflow::WAITING, \bank\CashflowLib::getById($eCashflow['id'])['status'], $regime.' : l\'état de l\'opération après l\'import');

			if($isImported === FALSE) {

				$eCashflowKept = \bank\CashflowLib::getById($eCashflow['id']);
				$proofWriting = \proof\WritingLib::prepareCashflow($eCashflowKept, new \Collection([$eCashflowKept]), self::AMOUNT, TRUE, $this->getFinancialYear());
				$cOperation = \proof\WritingLib::getOperationsWriting($proofWriting, self::AMOUNT, $eCashflowKept['type'], $eCashflowKept->getMemo(), $eCashflowKept['date'], $this->getFinancialYear());

				$this->assertEquals(
					$hasVat ? [[self::AMOUNT, 8.4]] : [[50.4, 0.0], [8.4, 0.0]],
					array_values(array_map(fn($e) => [$e['amount'], (float)$e['vatAmount']], $cOperation->getArrayCopy())),
					$regime.' : le panneau présente la pièce avec sa TVA due'
				);

			}

			if($isImported) {

				$eProofImported = \proof\ProofLib::getById($eProof['id'], \proof\Proof::getSelection());
				\proof\ProofLib::fillLinks(new \Collection([$eProofImported]));
				\proof\ProofLib::fillVatRequired(new \Collection([$eProofImported]));

				$this->assertEquals([8.4], array_column(\proof\WritingLib::getAutoLiquidationDue($eProofImported), 'amount'), $regime.' : la fiche annonce la TVA due après l\'import');

			}

		});

	}

	/**
	 * Le justificatif ne fait que confirmer : il ne donne pas de compte à un libellé sans historique. La corbeille
	 * refuse un justificatif rattaché, donc celui qui y part ne laisse aucun lien, et l'opération se juge alors sur
	 * l'historique seul.
	 */
	public function testEachRegimeAProofNeverReplacesTheHistory(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			$eCashflowNew = $this->createCandidate($this->getMemo());
			$this->attachProof($this->createProof(), $eCashflowNew);

			$this->assertEquals(BankLib::REASON_HISTORY, $this->getCandidate($eCashflowNew)['reason'], $regime.' : un libellé jamais attribué reste à attribuer');

			$memo = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memo, self::ACCOUNT_PURCHASE, $hasVat ? self::VAT_RATE_HISTORY : 0.0);
			}

			$eCashflowAttached = $this->createCandidate($memo);
			$eProofAttached = $this->createProof(['currency' => 'USD']);
			$this->attachProof($eProofAttached, $eCashflowAttached);

			$fw = new \FailWatch();

			\proof\ProofLib::delete($eProofAttached);

			$this->assertTrue($fw->has('Proof::delete.attached'), $regime.' : la corbeille refuse un justificatif rattaché');
			$this->assertEquals(BankLib::REASON_PROOF_CURRENCY, $this->getCandidate($eCashflowAttached)['reason'], $regime.' : qui continue de juger l\'opération');

			$eCashflowDeleted = $this->createCandidate($memo);
			$eProofDeleted = $this->createProof(['currency' => 'USD']);

			\proof\ProofLib::delete($eProofDeleted);

			$this->assertEquals(\proof\Proof::DELETED, \proof\ProofLib::getById($eProofDeleted['id'], ['status'])['status'], $regime.' : contrôle du décor, le justificatif jamais rattaché part à la corbeille');

			$fw = new \FailWatch();

			$this->buildProofCashflow($eProofDeleted, $eCashflowDeleted);

			$this->assertTrue($fw->has('Cashflow::proof.attach'), $regime.' : et ne se rattache plus depuis la corbeille');

			$eCashflowCandidate = $this->getCandidate($eCashflowDeleted);

			$this->assertEquals(NULL, $eCashflowCandidate['reason'], $regime.' : l\'opération se propose sur l\'historique seul');
			$this->assertTrue($eCashflowCandidate['proposal']['eProof']->empty(), $regime.' : sans justificatif nommé sur la ligne');

		});

	}

	/**
	 * Face à deux taux dans l'historique, le justificatif tranche : à 20 %, l'opération se propose à 20 % ; à
	 * 5,5 %, taux que l'historique n'a jamais pris, elle reste à attribuer. Seule une structure redevable de la
	 * TVA a des taux dans son historique.
	 */
	public function testAProofChoosesBetweenTheRatesOfTheHistory(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		foreach([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH_RECEIPTS] as $accountingMode) {

			$this->setRegime($accountingMode, TRUE);

			$memo = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memo, self::ACCOUNT_PURCHASE, self::VAT_RATE_HISTORY);
				$this->createHistory($memo, self::ACCOUNT_PURCHASE);
			}

			$this->assertEquals(BankLib::REASON_RATES, $this->getCandidate($this->createCandidate($memo))['reason'], $accountingMode.' : sans justificatif, deux taux laissent à attribuer');

			$cases = [
				'à 20 %' => [['rate' => self::VAT_RATE_HISTORY, 'base' => 35.0, 'amount' => 7.0], NULL, self::VAT_RATE_HISTORY],
				'à 0 %' => [['rate' => 0.0, 'base' => self::AMOUNT, 'amount' => 0.0], NULL, 0.0],
				'à 5,5 %' => [['rate' => 5.5, 'base' => 39.81, 'amount' => 2.19], BankLib::REASON_PROOF_VAT_RATE, NULL],
			];

			foreach($cases as $case => [$rate, $reason, $vatRate]) {

				$eCashflow = $this->createCandidate($memo);
				$this->attachProof($this->createProof(['vatByRate' => [$rate]]), $eCashflow);

				$eCashflowCandidate = $this->getCandidate($eCashflow);

				$this->assertEquals($reason, $eCashflowCandidate['reason'], $accountingMode.', justificatif '.$case);

				if($vatRate !== NULL) {
					$this->assertEquals($vatRate, $eCashflowCandidate['proposal']['vatRate'], $accountingMode.', justificatif '.$case.' : la proposition prend son taux');
				}

			}

		}

	}

	/**
	 * Un avoir d'achat face à un remboursement : la charge et sa TVA passent au crédit, la banque au débit, et
	 * les montants lus, négatifs sur l'avoir, s'écrivent positifs.
	 */
	public function testEachRegimeACreditNoteConfirmsARefund(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			$memo = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memo, self::ACCOUNT_PURCHASE, $hasVat ? self::VAT_RATE_HISTORY : 0.0);
			}

			[$from, $to] = $this->getPeriod();

			$eCashflow = $this->createBankCashflow(\bank\Cashflow::CREDIT, self::AMOUNT, $memo.' '.mt_rand(10000, 99999));
			$eCashflow['suggestedMethod'] = $this->getMethod();
			\bank\Cashflow::model()->select('suggestedMethod')->update($eCashflow); // Par le modèle, comme createCandidate()

			$this->attachProof($this->createProof([
				'nature' => \proof\Proof::CREDIT_NOTE,
				'amount' => -1 * self::AMOUNT,
				'vatByRate' => [['rate' => self::VAT_RATE_HISTORY, 'base' => -35.0, 'amount' => -7.0]],
			]), $eCashflow);

			$this->assertEquals(NULL, $this->getCandidate($eCashflow)['reason'], $regime.' : l\'avoir confirme le remboursement');

			$this->assertEquals(1, $this->importOnly($eCashflow, $from, $to), $regime.' : l\'import écrit le remboursement');

			$cOperation = \journal\OperationCashflowLib::getOperationsByCashflows([$eCashflow['id']]);
			[$eOperation] = $this->splitAllocation($cOperation->find(fn($e) => \account\AccountLabelLib::isFromClass($e['accountLabel'], (string)\account\AccountSetting::VAT_CLASS) === FALSE));

			$this->assertEquals(\journal\Operation::CREDIT, $eOperation['type'], $regime.' : la charge passe au crédit');
			$this->assertEquals($hasVat ? 35.0 : self::AMOUNT, (float)$eOperation['amount'], $regime.' : en montant positif');

		});

	}

	/**
	 * La case décochée se repeint seule (`preaccounting/bank:doDecline`) : la ligne qu'elle rend est préparée
	 * comme celle de la liste, dont elle prend la place, et se rend sans rien lui manquer.
	 */
	public function testEachRegimeADeclinedOperationRepaintsTheLineOfTheList(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			$memo = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memo, self::ACCOUNT_PURCHASE, $hasVat ? self::VAT_RATE_HISTORY : 0.0);
			}

			[$from, $to] = $this->getPeriod();

			$eCashflow = $this->createCandidate($memo);

			foreach([TRUE, FALSE] as $declined) {

				$data = new \stdClass();

				$this->assertEquals(\ViewAction::class, $this->runDecline($eCashflow, $from, $declined, $data), $regime.' : la case se repeint');

				$cCashflow = $this->getCandidates($from, $to);
				BankLib::prepareList($this->eStructure, $cCashflow, TRUE);

				$eCashflowListed = $cCashflow[$eCashflow['id']];

				foreach(['ignoredReason', 'isDeclinable', 'operations'] as $property) {
					$this->assertEquals($eCashflowListed[$property], $data->eCashflow[$property], $regime.' : '.($declined ? 'décochée' : 'recochée').', la ligne repeinte porte la même '.$property.' que la liste');
				}

				new BankUi()->getSwitch($data->eStructure, $data->eCashflow, $data->from);

			}

		});

	}

	/**
	 * La fenêtre des opérations sans compte : un compte choisi est gardé jusqu'à l'import, qui écrit à ce compte ; une
	 * opération laissée vide est écartée ; celle à qui il manque autre chose qu'un compte n'a pas de champ.
	 */
	public function testEachRegimeTheWindowKeepsTheAccountsUntilTheImport(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			[$from, $to] = $this->getPeriod();

			$memoKnown = $this->getMemo();
			$this->createHistory($memoKnown, self::ACCOUNT_PURCHASE);

			$eCashflowKnown = $this->createCandidate($memoKnown);
			$eCashflowEmpty = $this->createCandidate($this->getMemo());
			$eCashflowWithoutMethod = $this->createCandidate($this->getMemo(), hasMethod: FALSE);
			$cCashflow = [$eCashflowKnown, $eCashflowEmpty, $eCashflowWithoutMethod];

			$data = new \stdClass();
			$this->assertEquals(\ViewAction::class, $this->openUnproposed($from, $data), $regime.' : la fenêtre s\'ouvre');

			$this->assertEquals(
				[[TRUE, self::ACCOUNT_PURCHASE], [TRUE, NULL], [FALSE, NULL]],
				array_map(fn($e) => [$data->cCashflow[$e['id']]['isAccountChoosable'], $data->cCashflow[$e['id']]['proposal']['accountNumber'] ?? NULL], $cCashflow),
				$regime.' : le compte déjà utilisé est proposé, et sans moyen de paiement il n\'y a pas de champ'
			);

			$this->assertEquals(\FailAction::class, $this->runSaveAccounts($cCashflow, $from, [$eCashflowKnown['id'] => self::ACCOUNT_PURCHASE, $eCashflowEmpty['id'] => '99']), $regime.' : un compte hors du plan est refusé');
			$this->assertEquals('preaccounting\Cashflow::importAccountNumber.notExists importAccountNumber['.$eCashflowEmpty['id'].']', $this->refusal, $regime.' : sous son champ');
			$this->assertEquals([[NULL, FALSE], [NULL, FALSE], [NULL, FALSE]], array_map($this->getAnswer(...), $cCashflow), $regime.' : et rien n\'est enregistré, pas même le compte valable');

			$this->assertEquals(\FailAction::class, $this->runSaveAccounts($cCashflow, $from, [$eCashflowWithoutMethod['id'] => self::ACCOUNT_PURCHASE]), $regime.' : un compte envoyé pour l\'opération sans champ est refusé');

			// Arrivée de la banque pendant que la fenêtre était ouverte
			$eCashflowLater = $this->createCandidate($this->getMemo());

			$this->assertEquals(\ReloadLayerAction::class, $this->runSaveAccounts($cCashflow, $from, [$eCashflowKnown['id'] => self::ACCOUNT_PURCHASE]), $regime.' : la fenêtre s\'enregistre');
			$this->assertEquals([[self::ACCOUNT_PURCHASE, FALSE], [NULL, TRUE], [NULL, TRUE], [NULL, FALSE]], array_map($this->getAnswer(...), [...$cCashflow, $eCashflowLater]), $regime.' : le compte est gardé, les deux autres sont écartées, celle que personne n\'a vue attend');

			$this->assertEquals([NULL, self::ACCOUNT_PURCHASE], [$this->getCandidate($eCashflowKnown)['reason'], $this->getCandidate($eCashflowKnown)['proposal']['accountNumber']], $regime.' : l\'import la prend');
			$this->assertEquals([[], []], [$this->getWritten($eCashflowKnown), $this->getWritten($eCashflowEmpty)], $regime.' : rien n\'est au journal avant l\'import');

			$this->assertEquals(1, $this->importOnly($eCashflowKnown, $from, $to), $regime.' : l\'import l\'écrit');
			$this->assertTrue(in_array(self::ACCOUNT_PURCHASE, $this->getWritten($eCashflowKnown), TRUE), $regime.' : au compte choisi');

		});

	}

	/** Un compte tapé sans être choisi dans la liste n'écarte pas l'opération : rien n'est enregistré, et le champ le dit. */
	public function testATypedAccountIsNotAnEmptyField(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		[$from] = $this->getPeriod();

		$eCashflowChosen = $this->createCandidate($this->getMemo());
		$eCashflowTyped = $this->createCandidate($this->getMemo());
		$cCashflow = [$eCashflowChosen, $eCashflowTyped];
		$accountNumbers = [$eCashflowChosen['id'] => self::ACCOUNT_PURCHASE];
		$getAnswers = fn(): array => array_map($this->getAnswer(...), $cCashflow);

		$this->assertEquals(\FailAction::class, $this->runSaveAccounts($cCashflow, $from, $accountNumbers, accountQueries: [$eCashflowChosen['id'] => self::ACCOUNT_PURCHASE.' Achats', $eCashflowTyped['id'] => '616']), 'le texte sans compte est refusé');
		$this->assertEquals('preaccounting\Cashflow::importAccountNumber.empty importAccountNumber['.$eCashflowTyped['id'].']', $this->refusal, 'sous son champ');
		$this->assertEquals([[NULL, FALSE], [NULL, FALSE]], $getAnswers(), 'rien n\'est enregistré');

		$this->assertEquals(\ReloadLayerAction::class, $this->runSaveAccounts($cCashflow, $from, $accountNumbers, accountQueries: [$eCashflowChosen['id'] => self::ACCOUNT_PURCHASE.' Achats', $eCashflowTyped['id'] => '']), 'le champ vidé, la fenêtre s\'enregistre');
		$this->assertEquals([[self::ACCOUNT_PURCHASE, FALSE], [NULL, TRUE]], $getAnswers(), 'et l\'opération sans compte est écartée');

	}

	/** Le compte choisi passe avant celui que l'historique désigne. */
	public function testTheChosenAccountReplacesTheHistory(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, FALSE);

		$memo = $this->getMemo();

		for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
			$this->createHistory($memo, self::ACCOUNT_PURCHASE);
		}

		$eCashflow = $this->createCandidate($memo);
		$this->assertEquals(self::ACCOUNT_PURCHASE, $this->getCandidate($eCashflow)['proposal']['accountNumber'], 'l\'historique désigne son compte');

		$eCashflow['importAccountNumber'] = '6064';
		\bank\CashflowLib::update($eCashflow, ['importAccountNumber']);

		$eCashflowRead = $this->getCandidate($eCashflow);
		$this->assertEquals([NULL, '6064'], [$eCashflowRead['reason'], $eCashflowRead['proposal']['accountNumber']], 'le compte choisi le remplace');

	}

	/**
	 * Un compte de charge choisi à la main n'apprend pas la TVA due d'un achat déjà autoliquidé sous ce libellé : il est
	 * refusé, et rien n'est gardé. Le livre des recettes en franchise n'inscrit que le montant payé et l'accepte.
	 */
	public function testEachRegimeAChosenChargeNeverHidesTheVatDue(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			$isImported = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS and $hasVat === FALSE);

			$memo = $this->getMemo();
			$eCashflow = $this->createCandidate($memo);
			$eCashflow['importAccountNumber'] = self::ACCOUNT_PURCHASE;
			\bank\CashflowLib::update($eCashflow, ['importAccountNumber']);

			$this->assertEquals(NULL, $this->getCandidate($eCashflow)['reason'], $regime.' : sans TVA due, le compte choisi est suivi');

			$this->createHistoryLines($memo, [
				[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, 50.4, 0.0, 0.0, NULL],
				[\account\AccountSetting::VAT_TO_PAY_INTRACOM_CLASS, \journal\Operation::CREDIT, 8.4, 0.0, 0.0, NULL],
			]);

			$this->assertEquals($isImported ? NULL : BankLib::REASON_AUTO_LIQUIDATION, $this->getCandidate($eCashflow)['reason'], $regime.' : la charge choisie n\'est pas importée sans sa TVA due');

			$eCashflowWindow = $this->createCandidate($memo);
			[$from] = $this->getPeriod();

			$fw = new \FailWatch();
			$this->runSaveAccounts([$eCashflowWindow], $from, [$eCashflowWindow['id'] => self::ACCOUNT_PURCHASE]);

			$this->assertEquals($isImported === FALSE, $fw->has('Cashflow::importAccountNumber.autoLiquidation'), $regime.' : la fenêtre refuse la charge');
			$this->assertEquals($isImported ? self::ACCOUNT_PURCHASE : NULL, \bank\CashflowLib::getById($eCashflowWindow['id'])['importAccountNumber'], $regime.' : ce qui est gardé');

		});

	}

	/**
	 * Le taux choisi dans la fenêtre est gardé jusqu'à l'import, qui écrit la TVA à ce taux, y compris sur un compte qui
	 * n'en a pas d'habitude. Sans TVA à la date de l'opération, aucun taux n'est proposé ni gardé.
	 */
	public function testEachRegimeTheWindowKeepsTheVatRateUntilTheImport(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE or $this->requireAccount(self::ACCOUNT_INSURANCE) === FALSE) {
			return;
		}

		// [taux des opérations de même libellé, compte, taux envoyé, taux proposé avant celui du compte, taux gardé, lignes écrites]
		$cases = [
			'taux réduit' => [NULL, self::ACCOUNT_PURCHASE, '5.5', NULL, 5.5, [['445', 2.19], [self::ACCOUNT_PURCHASE, 39.81]]],
			'sans TVA' => [NULL, self::ACCOUNT_PURCHASE, '0', NULL, 0.0, [[self::ACCOUNT_PURCHASE, 42.0]]],
			'taux du libellé remplacé' => [10.0, self::ACCOUNT_PURCHASE, '20', 10.0, 20.0, [['445', 7.0], [self::ACCOUNT_PURCHASE, 35.0]]],
			'taux du libellé hors de la zone' => [8.5, self::ACCOUNT_PURCHASE, '8.5', 8.5, 8.5, [['445', 3.29], [self::ACCOUNT_PURCHASE, 38.71]]],
			'taux non envoyé' => [10.0, self::ACCOUNT_PURCHASE, NULL, 10.0, NULL, [['445', 3.82], [self::ACCOUNT_PURCHASE, 38.18]]],
			'assurance avec TVA' => [NULL, self::ACCOUNT_INSURANCE, '20', NULL, 20.0, [['445', 7.0], [self::ACCOUNT_INSURANCE, 35.0]]],
			'assurance sans TVA' => [NULL, self::ACCOUNT_INSURANCE, '0', NULL, 0.0, [[self::ACCOUNT_INSURANCE, 42.0]]],
		];

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($cases) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			[$from, $to] = $this->getPeriod();

			foreach($cases as $case => [$vatRateHistory, $accountNumber, $vatRate, $expectedProposed, $expectedKept, $expectedWritten]) {

				$label = $regime.', '.$case;
				$memo = $this->getMemo();

				if($vatRateHistory !== NULL) {
					$this->createHistory($memo, self::ACCOUNT_PURCHASE, $hasVat ? $vatRateHistory : 0.0, $hasVat ? \journal\Operation::VAT_STD_DEDUCTIBLE : NULL);
				}

				$eCashflow = $this->createCandidate($memo);

				$data = new \stdClass();
				$this->openUnproposed($from, $data);
				$importVat = $data->cCashflow[$eCashflow['id']]['importVat'];

				if($hasVat) {
					$this->assertEquals($expectedProposed, $importVat['rate'], $label.' : le taux proposé');
					$this->assertTrue($vatRate === NULL or in_array((float)$vatRate, $importVat['rates'], TRUE), $label.' : le taux envoyé est dans la liste');
				} else {
					$this->assertEquals(NULL, $importVat, $label.' : aucun taux à choisir');
				}

				$this->assertEquals(\ReloadLayerAction::class, $this->runSaveAccounts([$eCashflow], $from, [$eCashflow['id'] => $accountNumber], vatRates: ($vatRate === NULL) ? [] : [$eCashflow['id'] => $vatRate]), $label.' : la fenêtre s\'enregistre');
				$this->assertEquals([$accountNumber, $hasVat ? $expectedKept : NULL], $this->getChoice($eCashflow), $label.' : ce qui est gardé');

				$this->assertEquals(1, $this->importOnly($eCashflow, $from, $to), $label.' : l\'import l\'écrit');
				$this->assertEquals($hasVat ? $expectedWritten : [[$accountNumber, 42.0]], $this->getWrittenWithoutBank($eCashflow), $label.' : les lignes écrites');

			}

		});

	}

	/** Le fournisseur n'a pas facturé la TVA que la structure doit : la fenêtre refuse de l'oublier. */
	public function testAnAutoLiquidatedPurchaseIsNeverChosenWithoutVat(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		[$from] = $this->getPeriod();

		$memo = $this->getMemo();
		$this->createHistory($memo, self::ACCOUNT_PURCHASE, 20.0, \journal\Operation::VAT_AUTO_LIQUIDATION);
		$eCashflow = $this->createCandidate($memo);

		$this->assertEquals(\FailAction::class, $this->runSaveAccounts([$eCashflow], $from, [$eCashflow['id'] => self::ACCOUNT_PURCHASE], vatRates: [$eCashflow['id'] => '0']), 'sans TVA, la fenêtre refuse');
		$this->assertEquals('preaccounting\Cashflow::importAccountNumber.autoLiquidation importAccountNumber['.$eCashflow['id'].']', $this->refusal, 'et dit pourquoi');
		$this->assertEquals([NULL, NULL], $this->getChoice($eCashflow), 'rien n\'est gardé');

		$this->assertEquals(\ReloadLayerAction::class, $this->runSaveAccounts([$eCashflow], $from, [$eCashflow['id'] => self::ACCOUNT_PURCHASE], vatRates: [$eCashflow['id'] => '10']), 'avec un taux, elle accepte');
		$this->assertEquals([\journal\Operation::VAT_AUTO_LIQUIDATION, 10.0], [$this->getCandidate($eCashflow)['proposal']['vatRule'], $this->getCandidate($eCashflow)['proposal']['vatRate']], 'l\'achat reste autoliquidé, au taux choisi');

	}

	/** Le justificatif dit le taux : il est le seul proposé, et un autre taux envoyé ne le remplace pas. */
	public function testTheRateOfTheProofIsTheOnlyChoice(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		[$from] = $this->getPeriod();

		$eCashflow = $this->createCandidate($this->getMemo());
		$this->attachProof($this->createProof(), $eCashflow);

		$data = new \stdClass();
		$this->openUnproposed($from, $data);
		$this->assertEquals(['rates' => [20.0], 'rate' => 20.0], $data->cCashflow[$eCashflow['id']]['importVat'], 'le taux lu est le seul');

		$this->assertEquals(\ReloadLayerAction::class, $this->runSaveAccounts([$eCashflow], $from, [$eCashflow['id'] => self::ACCOUNT_PURCHASE], vatRates: [$eCashflow['id'] => '5.5']), 'la fenêtre s\'enregistre');
		$this->assertEquals([NULL, 20.0], [$this->getCandidate($eCashflow)['reason'], $this->getCandidate($eCashflow)['proposal']['vatRate']], 'l\'import suit le justificatif');

	}

	/** @return array{0: ?string, 1: ?float} le compte et le taux gardés */
	private function getChoice(\bank\Cashflow $eCashflow): array {

		$eCashflowRead = \bank\Cashflow::model()->select('importAccountNumber', 'importVatRate')->whereId($eCashflow['id'])->get();

		return [$eCashflowRead['importAccountNumber'], $eCashflowRead['importVatRate']];

	}

	/** @return list<array{0: string, 1: float}> les trois premiers chiffres du compte et le montant de chaque ligne, sans celle de la banque */
	private function getWrittenWithoutBank(\bank\Cashflow $eCashflow): array {

		$lines = [];

		foreach(\journal\OperationCashflowLib::getOperationsByCashflows([$eCashflow['id']]) as $eOperation) {
			if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], (string)\account\AccountSetting::FINANCIAL_GENERAL_CLASS) === FALSE) {
				$lines[] = [substr($eOperation['accountLabel'], 0, 3), (float)$eOperation['amount']];
			}
		}

		sort($lines);

		return $lines;

	}

	/** @return list<string> les classes des écritures de l'opération */
	private function getWritten(\bank\Cashflow $eCashflow): array {

		$classes = [];

		foreach(\journal\OperationCashflowLib::getOperationsByCashflows([$eCashflow['id']]) as $eOperation) {
			$classes[] = substr($eOperation['accountLabel'], 0, strlen(self::ACCOUNT_PURCHASE));
		}

		return $classes;

	}

	/**
	 * Une facture est peut-être réglée par l'opération : la fenêtre le demande avant tout compte. Oui rapproche, non rend le
	 * champ du compte et écarte la facture, et sans réponse rien ne change.
	 */
	public function testEachRegimeTheWindowAsksForTheSuggestedInvoice(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			[$from] = $this->getPeriod();

			// Dans l'ordre : oui, non avec un compte, non sans compte, sans réponse
			$cCashflow = [];
			$suggestionIds = [];

			for($i = 0; $i < 4; $i++) {
				$eCashflow = $this->createCandidate($this->getMemo());
				$cCashflow[] = $eCashflow;
				$suggestionIds[] = $this->createSuggestion($eCashflow)['id'];
			}

			[$yes, $account, $empty, $silent] = $suggestionIds;

			$data = new \stdClass();
			$this->assertEquals(\ViewAction::class, $this->openUnproposed($from, $data), $regime.' : la fenêtre s\'ouvre');
			$this->assertEquals($suggestionIds, array_map(fn($e) => $data->cCashflow[$e['id']]['eSuggestion']['id'], $cCashflow), $regime.' : chaque opération montre sa facture');

			$accountNumbers = [$cCashflow[1]['id'] => self::ACCOUNT_PURCHASE];

			$this->assertEquals(\FailAction::class, $this->runSaveAccounts($cCashflow, $from, [$cCashflow[1]['id'] => '99'], [$yes => 'reconciliate', $account => 'ignore']), $regime.' : un compte hors du plan est refusé');
			$this->assertEquals(array_fill(0, 4, Suggestion::WAITING), array_map($this->getSuggestionStatus(...), $suggestionIds), $regime.' : et rien n\'est rapproché ni écarté');

			$this->assertEquals(\ReloadLayerAction::class, $this->runSaveAccounts($cCashflow, $from, $accountNumbers, [$yes => 'reconciliate', $account => 'ignore', $empty => 'ignore', $silent => '']), $regime.' : la fenêtre s\'enregistre');

			$this->assertEquals([Suggestion::VALIDATED, Suggestion::REJECTED, Suggestion::REJECTED, Suggestion::WAITING], array_map($this->getSuggestionStatus(...), $suggestionIds), $regime.' : chaque facture a sa réponse');
			$this->assertEquals([[NULL, FALSE], [self::ACCOUNT_PURCHASE, FALSE], [NULL, TRUE], [NULL, FALSE]], array_map($this->getAnswer(...), $cCashflow), $regime.' : chaque opération aussi');
			$this->assertEquals([1, 0, 0, 0], array_map(fn($e) => \bank\Reconciliation::model()->whereCashflow($e)->count(), $cCashflow), $regime.' : seule la première est rapprochée');
			$this->assertEquals(NULL, $this->getCandidate($cCashflow[1])['reason'], $regime.' : celle qui a reçu un compte est prête à importer');

			$data = new \stdClass();
			$this->openUnproposed($from, $data);
			$this->assertEquals([FALSE, FALSE, FALSE, TRUE], array_map(fn($e) => $data->cCashflow->offsetExists($e['id']), $cCashflow), $regime.' : celle qui n\'a pas eu de réponse reste à traiter');

			$this->assertEquals(\FailAction::class, $this->runSaveAccounts($cCashflow, $from, [], [$yes => 'reconciliate']), $regime.' : une facture déjà rapprochée ne l\'est pas deux fois');

		});

	}

	/** La question nomme un avoir comme un avoir : ce qui le règle est un remboursement. */
	public function testACreditNoteIsNotAnInvoice(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, FALSE);

		[$from] = $this->getPeriod();

		$eCashflowCredit = $this->createCandidate($this->getMemo());
		$eCashflowInvoice = $this->createCandidate($this->getMemo());
		$this->createSuggestion($eCashflowCredit, $this->createSellingInvoice(-1 * self::AMOUNT));
		$this->createSuggestion($eCashflowInvoice, $this->createSellingInvoice(self::AMOUNT));

		$data = new \stdClass();
		$this->openUnproposed($from, $data);

		$isCreditNote = fn(\bank\Cashflow $eCashflow) => new ReconciliateUi()->getPreaccountingParts($data->cCashflow[$eCashflow['id']]['eSuggestion'])['isCreditNote'];

		$this->assertEquals([TRUE, FALSE], [$isCreditNote($eCashflowCredit), $isCreditNote($eCashflowInvoice)], 'l\'avoir et la facture');

	}

	/** Deux opérations pour la même facture : la question n'est posée qu'une fois. */
	public function testTheSameInvoiceIsAskedOnce(): void {

		if($this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, FALSE);

		[$from, $to] = $this->getPeriod();

		$eInvoice = $this->createSellingInvoice(-1 * self::AMOUNT);
		$eCashflow1 = $this->createCandidate($this->getMemo());
		$eCashflow2 = $this->createCandidate($this->getMemo());
		$this->createSuggestion($eCashflow1, $eInvoice, confidence: 2);
		$this->createSuggestion($eCashflow2, $eInvoice, confidence: 4);

		$cCashflow = BankLib::getSuggested($from, $to);
		$this->assertEquals([FALSE, TRUE], [$cCashflow->offsetExists($eCashflow1['id']), $cCashflow->offsetExists($eCashflow2['id'])], 'la question va à l\'opération la plus sûre');

	}

	private function createSuggestion(\bank\Cashflow $eCashflow, \selling\Invoice $eInvoice = new \selling\Invoice(), int $confidence = 3): Suggestion {

		// Sans SuggestionLib : le calcul choisirait la facture, que le cas désigne
		$eSuggestion = new Suggestion([
			'cashflow' => $eCashflow,
			'invoice' => $eInvoice->notEmpty() ? $eInvoice : $this->createSellingInvoice(-1 * self::AMOUNT),
			'paymentMethod' => $eCashflow['suggestedMethod'],
			'status' => Suggestion::WAITING,
			'reason' => new \Set(Suggestion::AMOUNT),
			'source' => Suggestion::INVOICE,
			'confidence' => $confidence,
			'weight' => 1,
		]);

		Suggestion::model()->insert($eSuggestion);

		return $eSuggestion;

	}

	private function getSuggestionStatus(int $id): string {

		return Suggestion::model()->select('status')->whereId($id)->get()['status'];

	}

	/** @return array{0: ?string, 1: bool} le compte gardé, et si l'opération est écartée du mois */
	private function getAnswer(\bank\Cashflow $eCashflow): array {

		$eCashflowRead = \bank\Cashflow::model()->select('importAccountNumber', 'declined')->whereId($eCashflow['id'])->get();

		return [$eCashflowRead['importAccountNumber'], $eCashflowRead['declined']];

	}

}
?>
