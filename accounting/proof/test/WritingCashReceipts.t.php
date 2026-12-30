<?php
namespace proof;

/**
 * Au livre des recettes, un justificatif d'achat et l'opération bancaire qui le paie (lot livre-rapprochement du
 * chantier pieces-justificatives) :
 * - le panneau d'attribution reprend la pièce, une ligne par taux lu quand la structure est redevable, une ligne au
 *   TTC sinon ; une ligne sans compte y prend la règle de TVA de la ligne que l'opération propose d'office
 *   (`\bank\CashflowUi::getAllocate()`) : avec TVA déductible pour une structure redevable, 0 % sinon ;
 * - la proposition qui les rapproche montre le compte et la TVA déduite, et « Rapprocher et enregistrer » écrit la
 *   ligne au livre dans la même transaction que le rapprochement (`WritingLib::getAtOnce()`) : la TVA écrite est
 *   celle que la proposition montrait, une écriture refusée ne laisse rien de rapproché ;
 * - une pièce autoliquidée, une valeur incertaine, une vente, une opération attribuée, un compte bancaire sans compte
 *   au plan, un exercice clos changent le geste, chacun à sa façon ;
 * - le compte proposé vient de la trame du tiers, sinon de son compte habituel, sinon du 60 ;
 * - une ligne de caisse garde sa reprise, qui ne passe pas par les écritures proposées ;
 * - un achat de biens dans l'Union (K), un service de l'étranger (AE) et un avoir, lus puis rapprochés de leur
 *   paiement, s'enregistrent depuis le panneau tels qu'ils sont proposés, que la structure soit redevable ou qu'elle ne
 *   le soit plus, et la fiche dit encore la TVA due.
 *
 * Sur F1, dans la transaction du test.
 *
 * Lancement : dev/test package=proof file=WritingCashReceipts
 */
class WritingCashReceiptsTest extends ProofFixtureTest {

	const DATE = '2026-10-15 10:00:00';

	// Le TTC de la pièce : 100 € à 20 % et 50 € à 5,5 % chez une structure redevable
	const AMOUNT = 172.75;
	const RATES = [['rate' => 20, 'base' => 100.0, 'amount' => 20.0], ['rate' => 5.5, 'base' => 50.0, 'amount' => 2.75]];

	// Une facture de l'étranger sans TVA, et celle que l'acheteur doit au taux normal de 20 %
	const AMOUNT_FOREIGN = 2000.0;
	const VAT_FOREIGN = 400.0;

	// Les semences et plants, à 5,5 % au plan, le matériel, à 20 %, et l'assurance, que le plan ne taxe pas
	const ACCOUNT_REDUCED = '60112';
	const ACCOUNT_ASSET = '2154';
	const ACCOUNT_UNTAXED = '616';

	public function setUp(): void {
		parent::setUp();
		$this->setClock(self::DATE);
	}

	public function testEachRegime(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			[$eProof, $eCashflow] = $this->createAttached($hasVat);

			// Le panneau
			$lines = $this->getAllocateLines($eCashflow);

			$this->assertEquals($hasVat ? [[100.0, 20.0, 20.0], [50.0, 2.75, 5.5]] : [[self::AMOUNT, 0.0, 0.0]], array_map(fn(array $line) => [$line['amount'], $line['vatAmount'], $line['vatRate']], $lines), $regime.' : le panneau reprend la pièce, par taux quand la structure est redevable');

			// La ligne d'office d'une opération au livre : `\bank\CashflowUi::getAllocate()`
			$vatRuleDefault = $hasVat ? \journal\Operation::VAT_STD_DEDUCTIBLE : \journal\Operation::VAT_0;
			$this->assertEquals($vatRuleDefault, \journal\CashReceiptsBookLib::getDefaultVatRule($hasVat), $regime.' : la règle par défaut du livre est celle de la ligne d\'office');

			foreach($lines as $line) {
				$this->assertEquals(NULL, $line['accountLabel'], $regime.' : un tiers sans historique ne propose aucun compte');
				$this->assertEquals($isCashReceipts ? $vatRuleDefault : NULL, $line['vatRule'], $regime.' : sans compte, la ligne prend la règle de la ligne d\'office au livre, aucune ailleurs');
			}

			if($isCashReceipts === FALSE) {
				return;
			}

			// Ce qui ne s'enregistre pas d'ici
			$eFinancialYear = $this->getFinancialYear();
			$eCashflowRead = \bank\CashflowLib::getById($eCashflow['id']);

			$this->assertTrue(WritingLib::isAllocatable($eProof, $eCashflowRead, $eFinancialYear), $regime.' : l\'opération rapprochée s\'enregistre au livre');

			$eProofSale = WritingLib::getProof($eProof['id']);
			$eProofSale['direction'] = Proof::OUT;
			$this->assertFalse(WritingLib::isAllocatable($eProofSale, $eCashflowRead, $eFinancialYear), $regime.' : une vente garde son chemin, l\'import de ventes');

			$eCashflowWithoutAccount = clone $eCashflowRead;
			$eCashflowWithoutAccount['account'] = clone $eCashflowRead['account'];
			$eCashflowWithoutAccount['account']['accountNumber'] = NULL;
			$this->assertFalse(WritingLib::isAllocatable($eProof, $eCashflowWithoutAccount, $eFinancialYear), $regime.' : un compte bancaire sans compte au plan ne s\'enregistre pas');

			$eFinancialYearClosed = clone $eFinancialYear;
			$eFinancialYearClosed['status'] = \financialYear\FinancialYear::CLOSE;
			$this->assertFalse(WritingLib::isAllocatable($eProof, $eCashflowRead, $eFinancialYearClosed), $regime.' : un exercice clos ne reçoit rien');

			$this->setAllocated($eCashflow);
			$this->assertFalse(WritingLib::isAllocatable($eProof, \bank\CashflowLib::getById($eCashflow['id']), $eFinancialYear), $regime.' : une opération attribuée ne se réécrit pas');

			// La ligne de caisse reprend son taux seul, sans écriture proposée
			$eCash = $this->createCashForProof($this->createRegisterOpen(500.0, $this->createMethod()), \cash\Cash::BUY_MANUAL, self::AMOUNT);
			$this->assertTrue($this->attachCash($this->createProofRead($hasVat ? [['rate' => 20, 'base' => 143.96, 'amount' => 28.79]] : []), $eCash)->ok(), 'contrôle du décor : le justificatif se rattache à la ligne de caisse');
			$this->assertEquals($hasVat ? 20.0 : NULL, WritingLib::prepareCash($eCash, TRUE)['rateKept'], $regime.' : la ligne de caisse reprend le taux lu, la règle du livre ne la touche pas');

		});

	}

	/**
	 * « Rapprocher et enregistrer » sur la proposition de la fiche : la proposition montre le compte et la TVA déduite,
	 * le geste rapproche et écrit la ligne, relue en base, avec la TVA montrée. Hors du livre, la proposition ne fait
	 * que rapprocher, même quand le geste demande l'écriture.
	 */
	public function testAtOnce(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			[$eProof, $eCashflow, $eSuggestion] = $this->createProposed($hasVat ? self::RATES : []);

			$allocate = $this->getAllocate($eProof, $eSuggestion);

			if($isCashReceipts === FALSE) {

				$this->assertEquals(NULL, $allocate, $regime.' : hors du livre, la proposition ne fait que rapprocher');

				$action = $this->runPage('doAccept', 'POST', ['allocate' => '0'] + $this->getAcceptInput($eProof, $eSuggestion, new \account\Account()), 'proof/proof');

				$this->assertTrue($action instanceof \ViewAction, $regime.' : le rapprochement passe');
				$this->assertTrue(\bank\CashflowLib::getById($eCashflow['id'])->acceptAllocate(), $regime.' : l\'opération attend toujours son écriture');

				return;

			}

			$this->assertFalse($allocate['panel'], $regime.' : au livre, la proposition écrit la ligne sans le panneau');
			$this->assertTrue(\account\AccountLabelLib::isFromClass($allocate['eAccount']['class'], (string)\account\AccountSetting::CHARGE_BUY_ACCOUNT_CLASS), $regime.' : sans trame ni compte habituel, le 60');
			$this->assertEquals($hasVat ? 22.75 : 0.0, $allocate['vatTotal'], $regime.' : la TVA déduite que la proposition montre');
			$this->assertEquals($hasVat ? [['rate' => 20.0, 'amount' => 20.0], ['rate' => 5.5, 'amount' => 2.75]] : [], $allocate['vat'], $regime.' : taux par taux');

			// La personne change le compte proposé sur place : le champ poste le numéro qu'elle a choisi
			$eAccountChosen = \account\AccountLib::getLongestPrefix(\account\AccountLabelLib::pad(self::ACCOUNT_PURCHASE), $this->getFinancialYear());

			$action = $this->accept($eProof, $eSuggestion, $eAccountChosen);

			$this->assertTrue($action instanceof \ViewAction, $regime.' : le geste passe');

			$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

			$this->assertTrue($data->allocated, $regime.' : la ligne est écrite');
			$this->assertTrue(Cashflow::model()->whereProof($eProof)->whereCashflow($eCashflow)->exists(), $regime.' : le justificatif est rapproché');
			$this->assertEquals(\bank\Cashflow::ALLOCATED, \bank\CashflowLib::getById($eCashflow['id'])['status'], $regime.' : l\'opération est au livre');

			$written = $this->getWritten($eCashflow);

			$this->assertEquals($hasVat ? [100.0, 50.0] : [self::AMOUNT], $written['charges'], $regime.' : la charge, par taux quand la structure est redevable');
			$this->assertEquals($allocate['vatTotal'], $written['vat'], $regime.' : la TVA écrite est celle que la proposition montrait');
			$this->assertEquals([$eCashflow['date']], $written['dates'], $regime.' : à la date du paiement');
			$this->assertEquals([\account\AccountLabelLib::pad($eAccountChosen['class'])], $written['accounts'], $regime.' : sur le compte choisi, et non sur le compte proposé');

		});

	}

	/**
	 * Une pièce autoliquidée demande le panneau, où la TVA due par l'acheteur se saisit : la proposition n'offre que
	 * « Rapprocher », qui rapproche sans rien écrire.
	 */
	public function testAutoLiquidationOnlyAttaches(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			[$eProof, $eCashflow, $eSuggestion] = $this->createAutoLiquidated();

			$allocate = $this->getAllocate($eProof, $eSuggestion);

			if($accountingMode !== \financialYear\FinancialYear::CASH_RECEIPTS) {
				$this->assertEquals(NULL, $allocate, $regime.' : hors du livre, rien à écrire');
				return;
			}

			$this->assertTrue($allocate['panel'], $regime.' : la pièce autoliquidée demande le panneau');

			$action = $this->runPage('doAccept', 'POST', ['allocate' => '0'] + $this->getAcceptInput($eProof, $eSuggestion, new \account\Account()), 'proof/proof');
			$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

			$this->assertFalse($data->allocated, $regime.' : rien ne s\'écrit');
			$this->assertTrue(Cashflow::model()->whereProof($eProof)->whereCashflow($eCashflow)->exists(), $regime.' : le justificatif est rapproché');
			$this->assertTrue(\bank\CashflowLib::getById($eCashflow['id'])->acceptAllocate(), $regime.' : l\'opération attend son écriture');

		});

	}

	/**
	 * Une structure redevable enregistre au livre la TVA due et la TVA déduite, que le panneau propose.
	 */
	public function testAutoLiquidationIsWrittenWithVat(): void {

		foreach(['K', 'AE'] as $category) {

			$this->assertAutoLiquidationWritten($category, \financialYear\FinancialYear::CASH_RECEIPTS, TRUE, [[self::AMOUNT_FOREIGN, self::VAT_FOREIGN]], [
				'4452 credit' => self::VAT_FOREIGN,
				'445662 debit' => self::VAT_FOREIGN,
				'512 credit' => self::AMOUNT_FOREIGN,
				'601 debit' => self::AMOUNT_FOREIGN,
			]);

		}

	}

	/**
	 * Un achat de biens dans l'Union, chez une structure qui n'est plus redevable et l'était l'année d'avant : ce que le
	 * panneau propose s'enregistre au livre, qui n'a que ce qui est payé et refuse un compte de TVA.
	 */
	public function testAnAcquisitionIsWrittenWithoutVat(): void {

		$this->assertAutoLiquidationWritten('K', \financialYear\FinancialYear::CASH_RECEIPTS, FALSE, [[self::AMOUNT_FOREIGN, 0.0]], [
			'512 credit' => self::AMOUNT_FOREIGN,
			'601 debit' => self::AMOUNT_FOREIGN,
		]);

	}

	/** Le même enregistrement pour un service de l'étranger, que toute structure non redevable autoliquide. */
	public function testAForeignServiceIsWrittenWithoutVat(): void {

		$this->assertAutoLiquidationWritten('AE', \financialYear\FinancialYear::CASH_RECEIPTS, FALSE, [[self::AMOUNT_FOREIGN, 0.0]], [
			'512 credit' => self::AMOUNT_FOREIGN,
			'601 debit' => self::AMOUNT_FOREIGN,
		]);

	}

	/** Un avoir remboursé suit la même forme, en sens contraire. */
	public function testACreditNoteIsWrittenWithoutVat(): void {

		foreach(['K', 'AE'] as $category) {

			$this->assertAutoLiquidationWritten($category, \financialYear\FinancialYear::CASH_RECEIPTS, FALSE, [[self::AMOUNT_FOREIGN, 0.0]], [
				'512 debit' => self::AMOUNT_FOREIGN,
				'601 credit' => self::AMOUNT_FOREIGN,
			], isCreditNote: TRUE);

		}

	}

	/** En comptabilité de trésorerie, une structure non redevable garde la TVA due dans sa charge et au 4452. */
	public function testCashAccountingKeepsTheVatDue(): void {

		foreach(['K', 'AE'] as $category) {

			$this->assertAutoLiquidationWritten($category, \financialYear\FinancialYear::ACCOUNTING, FALSE, [[self::AMOUNT_FOREIGN + self::VAT_FOREIGN, 0.0], [self::VAT_FOREIGN, 0.0]], [
				'4452 credit' => self::VAT_FOREIGN,
				'512 credit' => self::AMOUNT_FOREIGN,
				'601 debit' => self::AMOUNT_FOREIGN + self::VAT_FOREIGN,
			]);

		}

	}

	/**
	 * Au livre des recettes en franchise, qui n'a pas de 4452, la fiche suit le compte écrit : 5,5 % pour des semences,
	 * 20 % pour du matériel immobilisé, le taux normal à vérifier pour un compte que le plan ne taxe pas.
	 */
	public function testTheCardFollowsTheWrittenAccount(): void {

		if($this->requireDecor() === FALSE or $this->requireRates() === FALSE) {
			return;
		}

		foreach([FALSE, TRUE] as $isCreditNote) {

			$sign = $isCreditNote ? -1 : 1;

			foreach([
				self::ACCOUNT_REDUCED => [[110.0 * $sign, 5.5, FALSE]],
				self::ACCOUNT_ASSET => [[self::VAT_FOREIGN * $sign, 20, FALSE]],
				self::ACCOUNT_UNTAXED => [[self::VAT_FOREIGN * $sign, 20, TRUE]],
			] as $account => $due) {

				$this->assertAutoLiquidationWritten('K', \financialYear\FinancialYear::CASH_RECEIPTS, FALSE, [[self::AMOUNT_FOREIGN, 0.0]], [
					$isCreditNote ? '512 debit' : '512 credit' => self::AMOUNT_FOREIGN,
					$account.($isCreditNote ? ' credit' : ' debit') => self::AMOUNT_FOREIGN,
				], isCreditNote: $isCreditNote, account: (string)$account, dueWritten: $due);

			}

		}

	}

	/**
	 * À La Réunion, où le taux normal est de 8,5 %, les 5,5 % et les 20 % du plan sont des taux de la métropole : la fiche
	 * garde le taux normal de la zone, à vérifier, quel que soit le compte écrit.
	 */
	public function testTheCardKeepsTheRateOfTheZone(): void {

		if($this->requireDecor() === FALSE or $this->requireRates() === FALSE) {
			return;
		}

		$eStructure = \structure\Structure::getConnected();
		$postcode = $eStructure['legalPostcode'];

		try {

			$eStructure['legalPostcode'] = '97400';

			$this->assertEquals(\product\ProductSetting::VAT_ZONE_DOM, $eStructure->getVatZone(), 'contrôle du décor : la structure est dans une zone à 8,5 %');

			foreach([self::ACCOUNT_REDUCED, self::ACCOUNT_ASSET] as $account) {

				$this->assertAutoLiquidationWritten('K', \financialYear\FinancialYear::CASH_RECEIPTS, FALSE, [[self::AMOUNT_FOREIGN, 0.0]], [
					'512 credit' => self::AMOUNT_FOREIGN,
					$account.' debit' => self::AMOUNT_FOREIGN,
				], account: $account, dueBefore: [[170.0, 8.5, TRUE]], dueWritten: [[170.0, 8.5, TRUE]]);

			}

		} finally {
			$eStructure['legalPostcode'] = $postcode;
		}

	}

	/** Une facture ventilée au livre en franchise : une ligne de TVA due par taux, chacune sur la part de son compte. */
	public function testTheCardHasOneLineByRate(): void {

		if($this->requireDecor() === FALSE or $this->requireRates() === FALSE) {
			return;
		}

		foreach([FALSE, TRUE] as $isCreditNote) {

			$sign = $isCreditNote ? -1 : 1;

			$this->assertAutoLiquidationWritten('K', \financialYear\FinancialYear::CASH_RECEIPTS, FALSE, [[self::AMOUNT_FOREIGN, 0.0]], [
				$isCreditNote ? '512 debit' : '512 credit' => self::AMOUNT_FOREIGN,
				self::ACCOUNT_PURCHASE.($isCreditNote ? ' credit' : ' debit') => 1500.0,
				self::ACCOUNT_REDUCED.($isCreditNote ? ' credit' : ' debit') => 500.0,
			], isCreditNote: $isCreditNote, change: function(\Collection $cOperation) {

				$eOperation = clone $cOperation->first();
				$eOperation['accountNumber'] = self::ACCOUNT_REDUCED;
				$eOperation['accountLabel'] = \account\AccountLabelLib::pad(self::ACCOUNT_REDUCED);
				$eOperation['amount'] = 500.0;

				$cOperation->first()['amount'] = 1500.0;
				$cOperation[] = $eOperation;

			}, dueWritten: [[300.0 * $sign, 20, FALSE], [27.5 * $sign, 5.5, FALSE]]);

		}

	}

	/**
	 * En trésorerie, la fiche a le montant du 4452 tel qu'il est écrit : 400 € quand les semences sont choisies dans la
	 * grille, qui ne recalcule pas la TVA due, et le montant seul quand elle est corrigée à la main.
	 */
	public function testTheCardFollowsTheWrittenVat(): void {

		if($this->requireDecor() === FALSE or $this->requireRates() === FALSE) {
			return;
		}

		foreach([FALSE, TRUE] as $isCreditNote) {

			$sign = $isCreditNote ? -1 : 1;

			foreach([
				[self::VAT_FOREIGN, 20],
				[110.0, 5.5],
				[375.0, NULL],
			] as [$vat, $rate]) {

				$this->assertAutoLiquidationWritten('K', \financialYear\FinancialYear::ACCOUNTING, FALSE, [[self::AMOUNT_FOREIGN + self::VAT_FOREIGN, 0.0], [self::VAT_FOREIGN, 0.0]], [
					$isCreditNote ? '4452 debit' : '4452 credit' => $vat,
					$isCreditNote ? '512 debit' : '512 credit' => self::AMOUNT_FOREIGN,
					self::ACCOUNT_REDUCED.($isCreditNote ? ' credit' : ' debit') => self::AMOUNT_FOREIGN + $vat,
				], isCreditNote: $isCreditNote, account: self::ACCOUNT_REDUCED, change: function(\Collection $cOperation) use($vat) {
					$cOperation->first()['amount'] = self::AMOUNT_FOREIGN + $vat;
					$cOperation->last()['amount'] = $vat;
				}, dueWritten: [[$vat * $sign, $rate, FALSE]]);

			}

		}

		foreach([\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::ACCOUNTING] as $accountingMode) {

			$this->assertAutoLiquidationWritten('K', $accountingMode, TRUE, [[self::AMOUNT_FOREIGN, self::VAT_FOREIGN]], [
				'4452 credit' => 110.0,
				'445662 debit' => 110.0,
				'512 credit' => self::AMOUNT_FOREIGN,
				self::ACCOUNT_REDUCED.' debit' => self::AMOUNT_FOREIGN,
			], account: self::ACCOUNT_REDUCED, change: function(\Collection $cOperation) {
				$cOperation->first()['vatRate'] = 5.5;
				$cOperation->first()['vatAmount'] = 110.0;
			}, dueWritten: [[110.0, 5.5, FALSE]]);

		}

	}

	/**
	 * « Rapprocher et enregistrer » posté sur une proposition qui demande le panneau : le geste n'existe que pour une
	 * ligne écrite d'un clic, l'action refuse tout et rien n'est rapproché (`runPageRolledBack()`, comme
	 * `testRefusedWritingAttachesNothing()`).
	 */
	public function testAtOnceRefusedWhenThePanelIsNeeded(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, TRUE);

		[$eProof, , $eSuggestion] = $this->createAutoLiquidated();

		$action = $this->runPageRolledBack('doAccept', 'POST', $this->getAcceptInput($eProof, $eSuggestion, new \account\Account()), 'proof/proof');

		$this->assertTrue($action instanceof \FailAction, 'le geste est refusé');
		$this->assertEquals(['Proof::allocate.atOnce'], $this->getFails($action), 'parce que l\'opération demande le panneau');
		$this->assertFalse(\journal\Operation::model()->inTransaction(), 'le refus annule le rapprochement avec l\'écriture');
	}

	/**
	 * Un compte dont la règle ne déduit pas de TVA (une assurance, hors champ), choisi sur place devant une pièce qui
	 * en porte : l'opération demanderait le panneau, où la personne choisit entre le compte et la TVA. Le geste est
	 * refusé à l'envoi, et rien n'est rapproché.
	 */
	public function testAccountWithoutVatRefused(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, TRUE);

		$eAccountInsurance = \account\AccountLib::getLongestPrefix(\account\AccountLabelLib::pad('616'), $this->getFinancialYear());

		if($this->assertDecorPresent($eAccountInsurance->notEmpty() and \account\AccountLib::getVatRuleByClass($eAccountInsurance, $this->getFinancialYear()) !== \journal\Operation::VAT_STD_DEDUCTIBLE, 'un compte d\'assurance sans TVA déductible') === FALSE) {
			return;
		}

		[$eProof, , $eSuggestion] = $this->createProposed(self::RATES);

		$this->assertFalse($this->getAllocate($eProof, $eSuggestion)['panel'], 'contrôle du décor : la proposition écrit d\'un geste avec le compte proposé');

		$action = $this->runPageRolledBack('doAccept', 'POST', $this->getAcceptInput($eProof, $eSuggestion, $eAccountInsurance), 'proof/proof');

		$this->assertTrue($action instanceof \FailAction, 'le compte d\'assurance refuse le geste');
		$this->assertEquals(['Proof::allocate.atOnce'], $this->getFails($action), 'avec le message du compte');
		$this->assertFalse(\journal\Operation::model()->inTransaction(), 'le refus annule le rapprochement avec l\'écriture');
	}

	/**
	 * Une valeur que la lecture n'a pas pu confirmer retire le geste qui écrit, tant que personne ne l'a saisie :
	 * la ligne partirait d'un vide. Le SIREN incertain ne touche pas la ligne.
	 */
	public function testDoubtedValues(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			[$eProof, , $eSuggestion] = $this->createProposed($hasVat ? self::RATES : []);

			foreach(WritingLib::DOUBTED_AT_ONCE as $doubt) {

				$this->setDoubted($eProof, $doubt, FALSE);
				$this->assertEquals(NULL, $this->getAllocate($eProof, $eSuggestion), $regime.' : une valeur incertaine ('.$doubt.') retire le geste qui écrit');

				$this->setDoubted($eProof, $doubt, TRUE);
				$this->assertEquals($isCashReceipts, $this->getAllocate($eProof, $eSuggestion) !== NULL, $regime.' : saisie, elle le rend ('.$doubt.')');

			}

			$this->setDoubted($eProof, Proof::SIREN, FALSE);
			$this->assertEquals($isCashReceipts, $this->getAllocate($eProof, $eSuggestion) !== NULL, $regime.' : un SIREN incertain ne touche pas la ligne');

		});

	}

	/** Le compte proposé : la seule trame du tiers, sinon son compte habituel, sinon le 60. La trame qui sert compte un emploi de plus. */
	public function testAccountProposed(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');
			$eFinancialYear = $this->getFinancialYear();

			$eProof = $this->createProofRead([], $this->createThirdPartyByName('Fournisseur habituel '.uniqid()));
			$thirdParty = $eProof['thirdParty']['id'];

			$eAccountPurchase = \account\AccountLib::getLongestPrefix(\account\AccountLabelLib::pad(self::ACCOUNT_PURCHASE), $eFinancialYear);

			$proposed = WritingLib::getAccountAtOnce($eProof, [], [], $eFinancialYear);
			$this->assertTrue(\account\AccountLabelLib::isFromClass($proposed['eAccount']['class'], (string)\account\AccountSetting::CHARGE_BUY_ACCOUNT_CLASS), $regime.' : ni trame ni habitude, le 60');
			$this->assertTrue($proposed['ePattern']->empty(), $regime.' : sans trame');

			$proposed = WritingLib::getAccountAtOnce($eProof, [], [$thirdParty => \account\AccountLabelLib::pad(self::ACCOUNT_PURCHASE)], $eFinancialYear);
			$this->assertTrue($proposed['eAccount']->is($eAccountPurchase), $regime.' : le compte habituel du tiers');

			if($accountingMode !== \financialYear\FinancialYear::CASH_RECEIPTS) {
				return;
			}

			// La trame du tiers, rapprochée d'un geste
			[$eProof, $eCashflow, $eSuggestion] = $this->createProposed($hasVat ? self::RATES : []);

			$ePattern = $this->createPattern(self::ACCOUNT_PURCHASE, $eProof['thirdParty']);

			$this->assertTrue(\journal\PatternLib::getByThirdParties([$eProof['thirdParty']['id']], $eFinancialYear)[$eProof['thirdParty']['id']]->is($ePattern), $regime.' : la seule trame du tiers');

			$allocate = $this->getAllocate($eProof, $eSuggestion);

			$this->assertFalse($allocate['panel'], $regime.' : une trame d\'un seul compte s\'écrit d\'un geste');
			$this->assertTrue($allocate['eAccount']->is($eAccountPurchase), $regime.' : le compte de la trame');
			$this->assertTrue($allocate['ePattern']->is($ePattern), $regime.' : la trame est retenue');

			$used = \journal\PatternLib::getById($ePattern['id'])['used'];

			$this->assertTrue($this->accept($eProof, $eSuggestion, $allocate['eAccount']) instanceof \ViewAction, $regime.' : le geste passe');
			$this->assertEquals($used + 1, \journal\PatternLib::getById($ePattern['id'])['used'], $regime.' : la trame compte un emploi de plus');
			$this->assertEquals([\account\AccountLabelLib::pad(self::ACCOUNT_PURCHASE)], $this->getWritten($eCashflow)['accounts'], $regime.' : sur le compte de la trame');

		});

	}

	/**
	 * La forme groupée du compte habituel rend, tiers par tiers, ce que rend la forme d'un seul tiers : un tiers dont
	 * cinq charges vont au même compte, un tiers qui en a moins, un tiers partagé entre deux comptes, un tiers sans
	 * charge.
	 */
	public function testChargeAccountsByThirdParties(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$charges = [
			'habituel' => array_fill(0, 5, self::ACCOUNT_PURCHASE),
			'rare' => array_fill(0, 4, self::ACCOUNT_PURCHASE),
			'partagé' => [...array_fill(0, 3, self::ACCOUNT_PURCHASE), ...array_fill(0, 3, '602')],
			'sans charge' => [],
		];

		$thirdParties = [];

		foreach($charges as $name => $accounts) {

			$eThirdParty = $this->createThirdPartyByName('Fournisseur '.$name.' '.uniqid());
			$thirdParties[$name] = $eThirdParty['id'];

			foreach($accounts as $account) {
				$this->createOperationGroup(10.0, 'Charge du décor', lines: [[$account, \journal\Operation::DEBIT], [\account\AccountSetting::BANK_ACCOUNT_CLASS, \journal\Operation::CREDIT]], eThirdParty: $eThirdParty);
			}

		}

		$accounts = \bank\CashflowLib::suggestChargeAccountsByThirdParties(array_values($thirdParties));

		$this->assertEquals(\account\AccountLabelLib::pad(self::ACCOUNT_PURCHASE), $accounts[$thirdParties['habituel']] ?? NULL, 'cinq charges au même compte en font le compte habituel');

		foreach($thirdParties as $name => $thirdParty) {
			$this->assertEquals(\bank\CashflowLib::suggestChargeAccountByThirdParty(new \thirdParty\ThirdParty(['id' => $thirdParty])), $accounts[$thirdParty] ?? NULL, 'le tiers '.$name.' a le même compte habituel, seul ou groupé');
		}

	}

	/** La conversion des écritures proposées au format de la grille du panneau, seule. */
	public function testAllocateInput(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eFinancialYear = $this->getFinancialYear();
		$eThirdParty = $this->createThirdPartyByName('Fournisseur de la grille '.uniqid());

		$eCashflow = new \bank\Cashflow([
			'date' => '2026-10-02',
			'suggestedMethod' => $this->getMethod(),
		]);

		$cOperation = new \Collection([
			new \journal\Operation(['account' => new \account\Account(), 'date' => '2026-10-02', 'accountNumber' => '601', 'accountLabel' => '60100000', 'description' => 'PRLV', 'document' => 'FR-1', 'thirdParty' => $eThirdParty, 'type' => \journal\Operation::DEBIT, 'amount' => 100.0, 'vatRate' => 20.0, 'vatAmount' => 20.0, 'vatRule' => \journal\Operation::VAT_STD_DEDUCTIBLE]),
			new \journal\Operation(['account' => new \account\Account(), 'date' => '2026-10-02', 'accountNumber' => '601', 'accountLabel' => '60100000', 'description' => 'PRLV', 'document' => NULL, 'thirdParty' => new \thirdParty\ThirdParty(), 'type' => \journal\Operation::DEBIT, 'amount' => 50.0, 'vatRate' => 5.5, 'vatAmount' => 2.75, 'vatRule' => NULL]),
		]);

		$input = WritingLib::getAllocateInput($cOperation, $eCashflow, $eFinancialYear);

		$this->assertEquals($eFinancialYear['id'], $input['financialYear'], 'l\'exercice');
		$this->assertEquals('2026-10-02', $input['paymentDate'], 'la date du paiement, celle de l\'opération');
		$this->assertEquals($this->getMethod()['id'], $input['paymentMethod'], 'le moyen que le panneau propose d\'office');
		$this->assertEquals(['2026-10-02', '2026-10-02'], $input['date'], 'la date de chaque ligne');
		$this->assertEquals(['601', '601'], $input['accountNumber'], 'le compte');
		$this->assertEquals(['60100000', '60100000'], $input['accountLabel'], 'le libellé de compte');
		$this->assertEquals(['FR-1', ''], $input['document'], 'la pièce, vide quand la ligne n\'en porte pas');
		$this->assertEquals([$eThirdParty['id'], ''], $input['thirdParty'], 'le tiers, vide quand la ligne n\'en porte pas');
		$this->assertEquals([\journal\Operation::DEBIT, \journal\Operation::DEBIT], $input['type'], 'le sens');
		$this->assertEquals([100.0, 50.0], $input['amount'], 'le HT');
		$this->assertEquals([20.0, 5.5], $input['vatRate'], 'le taux');
		$this->assertEquals([20.0, 2.75], $input['vatValue'], 'la TVA, que la grille poste en vatValue');
		$this->assertEquals([\journal\Operation::VAT_STD_DEDUCTIBLE, NULL], $input['vatRule'], 'la règle');

	}

	/**
	 * « Rapprocher et enregistrer » écrit au livre, ce que seul fait qui tient la comptabilité (`Proof::canWrite()`) :
	 * qui ne fait que la voir, ou un salarié qui ne fait que déposer, est refusé, sans rien rapprocher ni écrire.
	 */
	public function testRightsToWriteAtOnce(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, TRUE);

		$eAccount = \account\AccountLib::getLongestPrefix(\account\AccountLabelLib::pad(self::ACCOUNT_PURCHASE), $this->getFinancialYear());

		[$eProof, $eCashflow, $eSuggestion] = $this->createProposed(self::RATES);

		foreach([
			'qui ne fait que voir la comptabilité' => [\structure\Role::LIMITED, TRUE],
			'un salarié qui ne fait que déposer' => [\structure\Role::DENIED, TRUE],
		] as $who => [$accounting, $accountingProof]) {

			$this->connectAs($accounting, accountingProof: $accountingProof);
			$action = $this->accept($eProof, $eSuggestion, $eAccount);
			$this->connectAuthor();

			$this->assertTrue($action instanceof \NotAllowedAction, $who.' : la page refuse le geste');
			$this->assertFalse(Cashflow::model()->whereProof($eProof)->whereCashflow($eCashflow)->exists(), $who.' : rien n\'est rapproché');
			$this->assertTrue(Suggestion::model()->whereId($eSuggestion['id'])->whereStatus(Suggestion::PROPOSED)->exists(), $who.' : la proposition reste ouverte');
			$this->assertEquals([], $this->getWritten($eCashflow)['dates'], $who.' : rien n\'est écrit');
			$this->assertTrue(\bank\CashflowLib::getById($eCashflow['id'])->acceptAllocate(), $who.' : l\'opération attend toujours son écriture');

		}

		$this->connectAs(\structure\Role::FULL);
		$action = $this->accept($eProof, $eSuggestion, $eAccount);
		$this->connectAuthor();

		$this->assertTrue($action instanceof \ViewAction, 'qui tient la comptabilité : le geste passe');
		$this->assertTrue(Cashflow::model()->whereProof($eProof)->whereCashflow($eCashflow)->exists(), 'qui tient la comptabilité : le justificatif est rapproché');
		$this->assertEquals([100.0, 50.0], $this->getWritten($eCashflow)['charges'], 'qui tient la comptabilité : la ligne est écrite au livre');

	}

	/**
	 * Une écriture refusée lève, et le rapprochement qui la précède part avec elle : les deux sont dans la même
	 * transaction, que le refus annule entière.
	 */
	public function testRefusedWritingAttachesNothing(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, TRUE);

		$eAccountRefused = \account\AccountLib::getLongestPrefix(\account\AccountLabelLib::pad(\account\AccountSetting::CHARGE_DEPRECIATION_PROVISION_ACCOUNT_CLASS), $this->getFinancialYear());

		if($this->assertDecorPresent($eAccountRefused->notEmpty(), 'un compte de dotations, que le livre refuse') === FALSE) {
			return;
		}

		// Sans TVA lue : la règle du compte de dotations, qui n'en déduit pas, ouvrirait sinon le panneau avant l'écriture
		[$eProof, , $eSuggestion] = $this->createProposed([]);

		$this->assertFalse($this->getAllocate($eProof, $eSuggestion)['panel'], 'contrôle du décor : la proposition écrit d\'un geste');

		$action = $this->runPageRolledBack('doAccept', 'POST', $this->getAcceptInput($eProof, $eSuggestion, $eAccountRefused), 'proof/proof');

		$this->assertTrue($action instanceof \FailAction, 'un compte que le livre refuse refuse l\'écriture');
		$this->assertTrue(in_array('Operation::accountNumber.cashReceipts', array_column(new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action)->get(), 1), TRUE), 'pour le compte que le livre refuse');
		$this->assertFalse(\journal\Operation::model()->inTransaction(), 'le refus annule la transaction qui porte le rapprochement et l\'écriture');
	}

	/**
	 * « Rapprocher et enregistrer » sur des lignes cochées de la page des rapprochements : la confirmation les donne
	 * dans l'ordre des opérations, chacune avec le compte que sa ligne affichait, puis le lot rapproche et écrit
	 * chaque ligne sur ce compte.
	 */
	public function testAllocateCollection(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, TRUE);

		$eAccountChosen = \account\AccountLib::getLongestPrefix(\account\AccountLabelLib::pad(self::ACCOUNT_PURCHASE), $this->getFinancialYear());

		[$eProofFirst, $eCashflowFirst, $eSuggestionFirst] = $this->createProposed(self::RATES);
		[$eProofSecond, $eCashflowSecond, $eSuggestionSecond] = $this->createProposed(self::RATES);

		// Cochées dans le désordre, la seconde avec un compte changé sur sa ligne
		$input = $this->getCollectionInput([$eSuggestionSecond, $eSuggestionFirst], [$eSuggestionSecond['id'] => $eAccountChosen['class']]);

		$action = $this->runPage('/@/preaccounting/suggestion:allocate', 'GET', $input, 'preaccounting/suggestion');

		$this->assertTrue($action instanceof \ViewAction, 'la confirmation s\'affiche');

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		$this->assertEquals([$eCashflowFirst['id'], $eCashflowSecond['id']], $data->cSuggestionProof->getKeys(), 'dans l\'ordre des opérations');
		$this->assertTrue(\account\AccountLabelLib::isFromClass($data->cSuggestionProof[$eCashflowFirst['id']]['allocate']['eAccount']['class'], (string)\account\AccountSetting::CHARGE_BUY_ACCOUNT_CLASS), 'la première avec le compte proposé');
		$this->assertTrue($data->cSuggestionProof[$eCashflowSecond['id']]['allocate']['eAccount']->is($eAccountChosen), 'la seconde avec le compte de sa ligne');

		$action = $this->runPage('doAllocateCollection', 'POST', $input, 'preaccounting/suggestion');

		$this->assertTrue($action instanceof \ReloadAction, 'le lot passe');

		foreach([[$eProofFirst, $eCashflowFirst], [$eProofSecond, $eCashflowSecond]] as [$eProof, $eCashflow]) {
			$this->assertTrue(Cashflow::model()->whereProof($eProof)->whereCashflow($eCashflow)->exists(), 'chaque justificatif est rapproché');
			$this->assertEquals(\bank\Cashflow::ALLOCATED, \bank\CashflowLib::getById($eCashflow['id'])['status'], 'chaque opération est au livre');
			$this->assertEquals([100.0, 50.0], $this->getWritten($eCashflow)['charges'], 'chaque ligne écrite par taux');
		}

		$this->assertTrue(\account\AccountLabelLib::isFromClass($this->getWritten($eCashflowFirst)['accounts'][0], (string)\account\AccountSetting::CHARGE_BUY_ACCOUNT_CLASS), 'la première sur le compte proposé');
		$this->assertEquals([\account\AccountLabelLib::pad($eAccountChosen['class'])], $this->getWritten($eCashflowSecond)['accounts'], 'la seconde sur le compte de sa ligne');

	}

	/**
	 * Le lot refuse avant le clic ce qu'il ne pourrait pas écrire, et la confirmation le dit en nommant l'opération :
	 * une ligne qui demande le panneau, deux justificatifs cochés sur la même opération, un exercice hors du livre.
	 * L'écriture refuse de même, et rien n'est rapproché.
	 */
	public function testAllocateCollectionRefused(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, TRUE);

		[$eProofAtOnce, $eCashflowAtOnce, $eSuggestionAtOnce] = $this->createProposed(self::RATES);
		[$eProofPanel, $eCashflowPanel, $eSuggestionPanel] = $this->createAutoLiquidated();

		// Une seconde pièce du même tiers et du même montant, que la recherche propose sur la même opération dès sa lecture
		$eProofTwice = $this->createProofRead(self::RATES, $eProofAtOnce['thirdParty']);
		$eSuggestionTwice = Suggestion::model()
			->select(Suggestion::getSelection())
			->whereProof($eProofTwice)
			->whereCashflow($eCashflowAtOnce)
			->whereStatus(Suggestion::PROPOSED)
			->get();

		$this->assertTrue($eSuggestionTwice->notEmpty(), 'contrôle du décor : la seconde pièce est proposée sur la même opération');

		foreach([
			'une ligne qui demande le panneau' => [[$eSuggestionAtOnce, $eSuggestionPanel], 'Proof::allocateCollection.atOnce'],
			'deux justificatifs sur une opération' => [[$eSuggestionAtOnce, $eSuggestionTwice], 'Proof::allocateCollection.sameCashflow'],
		] as $case => [$cSuggestion, $fail]) {

			$input = $this->getCollectionInput($cSuggestion, []);

			$this->assertEquals([$fail], $this->getFails($this->runPage('/@/preaccounting/suggestion:allocate', 'GET', $input, 'preaccounting/suggestion')), $case.' : la confirmation refuse');
			$this->assertEquals([$fail], $this->getFails($this->runPage('doAllocateCollection', 'POST', $input, 'preaccounting/suggestion')), $case.' : l\'écriture refuse');

			$this->assertFalse(Cashflow::model()->whereCashflow('IN', [$eCashflowAtOnce, $eCashflowPanel])->exists(), $case.' : rien n\'est rapproché');
			$this->assertEquals([], $this->getWritten($eCashflowAtOnce)['dates'], $case.' : rien n\'est écrit');

		}

		// Hors du livre, aucune ligne ne s'écrit d'un clic
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		$this->assertEquals(['Proof::allocateCollection.atOnce'], $this->getFails($this->runPage('/@/preaccounting/suggestion:allocate', 'GET', $this->getCollectionInput([$eSuggestionAtOnce], []), 'preaccounting/suggestion')), 'hors du livre, la confirmation refuse');

	}

	/**
	 * Une ligne du lot que le livre refuse à l'écriture, un compte de dotations que le jugement ne voit pas : tout le
	 * lot est annulé, rapprochements compris (`runPageRolledBack()`, comme `testRefusedWritingAttachesNothing()`).
	 */
	public function testAllocateCollectionRefusedAtWriting(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, TRUE);

		$eAccountRefused = \account\AccountLib::getLongestPrefix(\account\AccountLabelLib::pad(\account\AccountSetting::CHARGE_DEPRECIATION_PROVISION_ACCOUNT_CLASS), $this->getFinancialYear());

		if($this->assertDecorPresent($eAccountRefused->notEmpty(), 'un compte de dotations, que le livre refuse') === FALSE) {
			return;
		}

		[, , $eSuggestionFirst] = $this->createProposed([]);
		[, , $eSuggestionSecond] = $this->createProposed([]);

		$action = $this->runPageRolledBack('doAllocateCollection', 'POST', $this->getCollectionInput([$eSuggestionFirst, $eSuggestionSecond], [$eSuggestionSecond['id'] => $eAccountRefused['class']]), 'preaccounting/suggestion');

		$this->assertTrue($action instanceof \FailAction, 'le livre refuse la seconde ligne');
		$this->assertTrue(in_array('Operation::accountNumber.cashReceipts', $this->getFails($action), TRUE), 'pour le compte que le livre refuse');
		$this->assertFalse(\journal\Operation::model()->inTransaction(), 'le refus annule le lot entier, la première ligne comprise');
	}

	/**
	 * Le menu de la page suit les lignes, et non l'exercice de la page : une opération restée dans un exercice tenu au
	 * livre offre « Rapprocher et enregistrer », seule comme en lot, quand l'exercice en cours est à l'engagement.
	 */
	public function testAllocateCollectionFollowsTheLines(): void {

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, TRUE);

		[, $eCashflow, $eSuggestion] = $this->createProposed(self::RATES);

		$eFinancialYearNext = \financialYear\FinancialYearLib::getOpenFinancialYearByDate(date('Y-m-d', strtotime($this->getFinancialYear()['endDate'].' + 1 DAY')));

		if($this->assertDecorPresent($eFinancialYearNext->notEmpty(), 'un exercice ouvert qui suit celui de l\'opération') === FALSE) {
			return;
		}

		$this->assertEquals(\financialYear\FinancialYear::ACCOUNTING, $eFinancialYearNext['accountingMode'], 'l\'exercice suivant est à l\'engagement');

		$this->setClock(date('Y-m-d', strtotime($eFinancialYearNext['startDate'].' + 14 DAY')).' 10:00:00');
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->assertFalse(\financialYear\FinancialYearLib::getCurrentOpenFinancialYear()->isCashReceipts(), 'l\'exercice en cours est à l\'engagement');

		// Ce que la page des rapprochements lit et prépare (`preaccounting/reconciliate:index`), sans son gabarit
		$waiting = \preaccounting\ReconciliateLib::getWaiting($this->eStructure, 'proof');
		$allocatable = \preaccounting\ReconciliateLib::prepare($this->eStructure, $waiting['cCashflow'], $waiting['cCash']);

		$this->assertTrue($waiting['cCashflow']->offsetExists($eCashflow['id']), 'l\'opération de l\'exercice au livre est sur la page');

		$eSuggestionShown = $waiting['cCashflow'][$eCashflow['id']]['cSuggestionProof']->first();

		$this->assertTrue($eSuggestionShown->is($eSuggestion), 'avec sa proposition');
		$this->assertTrue($eSuggestionShown['allocate'] !== NULL and $eSuggestionShown['allocate']['panel'] === FALSE, 'qui s\'écrit d\'un clic d\'après l\'exercice de l\'opération');
		$this->assertTrue($allocatable, 'le menu de masse offre « Rapprocher et enregistrer »');

		$action = $this->runPage('doAllocateCollection', 'POST', $this->getCollectionInput([$eSuggestion], []), 'preaccounting/suggestion');

		$this->assertTrue($action instanceof \ReloadAction, 'le lot l\'écrit');
		$this->assertEquals(\bank\Cashflow::ALLOCATED, \bank\CashflowLib::getById($eCashflow['id'])['status'], 'l\'opération est au livre');

	}

	/** Le lot écrit au livre : qui ne fait que voir la comptabilité, ou ne fait que déposer, ne l'atteint pas. */
	public function testRightsToAllocateCollection(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, TRUE);

		[$eProof, $eCashflow, $eSuggestion] = $this->createProposed(self::RATES);

		$input = $this->getCollectionInput([$eSuggestion], []);

		foreach([
			'qui ne fait que voir la comptabilité' => [\structure\Role::LIMITED, TRUE],
			'un salarié qui ne fait que déposer' => [\structure\Role::DENIED, TRUE],
		] as $who => [$accounting, $accountingProof]) {

			$this->connectAs($accounting, accountingProof: $accountingProof);
			$actionRead = $this->runPage('/@/preaccounting/suggestion:allocate', 'GET', $input, 'preaccounting/suggestion');
			$actionWrite = $this->runPage('doAllocateCollection', 'POST', $input, 'preaccounting/suggestion');
			$this->connectAuthor();

			$this->assertTrue($actionRead instanceof \NotAllowedAction, $who.' : la confirmation est refusée');
			$this->assertTrue($actionWrite instanceof \NotAllowedAction, $who.' : le lot est refusé');
			$this->assertFalse(Cashflow::model()->whereProof($eProof)->whereCashflow($eCashflow)->exists(), $who.' : rien n\'est rapproché');
			$this->assertTrue(Suggestion::model()->whereId($eSuggestion['id'])->whereStatus(Suggestion::PROPOSED)->exists(), $who.' : la proposition reste ouverte');
			$this->assertEquals([], $this->getWritten($eCashflow)['dates'], $who.' : rien n\'est écrit');

		}

		$this->connectAs(\structure\Role::FULL);
		$action = $this->runPage('doAllocateCollection', 'POST', $input, 'preaccounting/suggestion');
		$this->connectAuthor();

		$this->assertTrue($action instanceof \ReloadAction, 'qui tient la comptabilité : le lot passe');
		$this->assertEquals([100.0, 50.0], $this->getWritten($eCashflow)['charges'], 'qui tient la comptabilité : la ligne est écrite au livre');

	}

	/** Les taux du plan sur lesquels la fiche se règle. */
	private function requireRates(): bool {

		$isRates = TRUE;

		foreach([self::ACCOUNT_PURCHASE => 20.0, self::ACCOUNT_REDUCED => 5.5, self::ACCOUNT_ASSET => 20.0, self::ACCOUNT_UNTAXED => NULL] as $account => $rate) {
			$isRates = (
				$this->requireAccount((string)$account) and
				$this->assertDecorPresent(\journal\PatternLine::getAccountVatRate((string)$account) === $rate, 'le compte '.$account.' au taux '.($rate ?? 'absent')) and
				$isRates
			);
		}

		return $isRates;

	}

	private function requireDecor(): bool {

		return (
			$this->requireAllocationDecor(-1.0, self::ACCOUNT_PURCHASE) and
			$this->assertDecorPresent($this->getMethod()->notEmpty(), 'un moyen de paiement pour l\'attribution') and
			$this->assertDecorPresent(\account\AccountLib::getLongestPrefix(\account\AccountLabelLib::pad((string)\account\AccountSetting::CHARGE_BUY_ACCOUNT_CLASS), $this->getFinancialYear())->notEmpty(), 'un compte d\'achats au plan')
		);

	}

	/**
	 * Le régime de l'exercice du décor, pour la durée de la transaction. Sans build() : l'écran de l'exercice refuserait
	 * de changer la tenue d'un exercice qui porte des écritures. L'engagement se tient ici en trésorerie, où le panneau
	 * reprend la pièce contre la banque comme au livre.
	 */
	private function setRegime(string $accountingMode, bool $hasVat): void {

		$eFinancialYear = $this->getFinancialYear();

		\financialYear\FinancialYear::model()->update($eFinancialYear, [
			'accountingMode' => $accountingMode,
			'accountingType' => \financialYear\FinancialYear::CASH,
		]);

		$eFinancialYear['accountingMode'] = $accountingMode;
		$eFinancialYear['accountingType'] = \financialYear\FinancialYear::CASH;

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->setStructureHasVat($hasVat);

	}

	/** Un justificatif d'achat tel que la lecture le laisse. */
	private function createProofRead(array $rates, \thirdParty\ThirdParty $eThirdParty = new \thirdParty\ThirdParty()): Proof {

		$eProof = $this->depositOk();
		$eProof['reading'] = Proof::READ;
		$eProof['nature'] = Proof::INVOICE;
		$eProof['direction'] = Proof::IN;
		$eProof['number'] = 'FR-'.mt_rand(1000, 9999);
		$eProof['date'] = \Clock::date();
		$eProof['amount'] = self::AMOUNT;
		$eProof['vatByRate'] = $rates;
		$eProof['currency'] = 'EUR';
		$eProof['thirdParty'] = $eThirdParty;

		// Sans build() : ce que la lecture écrit (ReadLib::write()), qui n'est pas l'objet de ces cas
		ProofLib::update($eProof, ['reading', 'nature', 'direction', 'number', 'date', 'amount', 'vatByRate', 'currency', 'thirdParty']);

		return $eProof;

	}

	/**
	 * Une facture lue de 172,75 €, 100 € à 20 % et 50 € à 5,5 % quand la structure est redevable, rapprochée d'une
	 * opération bancaire de son montant. Le tiers est neuf : aucun historique ne propose de compte.
	 *
	 * @return array{Proof, \bank\Cashflow}
	 */
	private function createAttached(bool $hasVat): array {

		[$eProof, $eCashflow] = $this->createPair($hasVat ? self::RATES : []);

		$this->assertTrue($this->attachCashflow($eProof, $eCashflow)->ok(), 'contrôle du décor : le justificatif se rapproche de l\'opération');

		return [$eProof, \bank\CashflowLib::getById($eCashflow['id'])];

	}

	/**
	 * La même facture, proposée à l'opération sans y être rapprochée.
	 *
	 * @return array{Proof, \bank\Cashflow, Suggestion}
	 */
	private function createProposed(array $rates): array {

		[$eProof, $eCashflow] = $this->createPair($rates);

		$eSuggestion = new Suggestion([
			'proof' => $eProof,
			'source' => Suggestion::CASHFLOW,
			'cashflow' => $eCashflow,
			'cash' => new \cash\Cash(),
			'hash' => NULL,
			'status' => Suggestion::PROPOSED,
		]);

		// Sans build() : la proposition telle que la tâche du rapprochement l'écrit (`SuggestionLib`), hors de ces cas
		SuggestionLib::create($eSuggestion);

		return [$eProof, $eCashflow, $eSuggestion];

	}

	/**
	 * La facture et son paiement, avec le moyen que la banque a reconnu sur l'opération et que le panneau propose
	 * d'office.
	 *
	 * @return array{Proof, \bank\Cashflow}
	 */
	private function createPair(array $rates): array {

		$eThirdParty = $this->createThirdPartyByName('Fournisseur du livre '.uniqid());

		$eProof = $this->createProofRead($rates, $eThirdParty);

		$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -self::AMOUNT, 'PRLV '.$eThirdParty['name']);
		$eCashflow['suggestedMethod'] = $this->getMethod();

		// Sans CashflowLib : le moyen que l'import reconnaît, qui n'est pas l'objet de ces cas
		\bank\Cashflow::model()->select('suggestedMethod')->update($eCashflow);

		return [WritingLib::getProof($eProof['id']), \bank\CashflowLib::getById($eCashflow['id'])];

	}

	/** Une pièce autoliquidée proposée sur son paiement, sans TVA lue : la TVA est due par l'acheteur. */
	private function createAutoLiquidated(): array {

		[$eProof, $eCashflow, $eSuggestion] = $this->createProposed([]);

		$eProof['vatAutoLiquidation'] = TRUE;

		// Sans build() : la mention telle que la lecture l'écrit
		ProofLib::update($eProof, ['vatAutoLiquidation']);

		return [$eProof, $eCashflow, $eSuggestion];

	}

	/**
	 * Une facture belge lue dans son Factur-X, rapprochée de son paiement, puis enregistrée par le panneau : la personne
	 * choisit seulement le compte d'achat que le panneau laisse vide. La fiche dit la TVA due avant l'écriture, au taux
	 * normal à vérifier, puis après, y compris au livre des recettes, qui ne la garde pas.
	 *
	 * @param array<float[]> $linesExpected Les lignes du panneau, montant et TVA
	 * @param array<string, float> $written Les écritures relues en base, par compte et par sens
	 * @param ?\Closure $change Ce que la personne corrige d'autre dans la grille
	 * @param ?array<array{0: float, 1: int|float|null, 2: bool}> $dueBefore Les lignes de la fiche avant l'écriture : montant, taux et taux à vérifier ; par défaut 20 %, à vérifier
	 * @param ?array<array{0: float, 1: int|float|null, 2: bool}> $dueWritten Les mêmes une fois la pièce écrite ; par défaut 20 %
	 */
	private function assertAutoLiquidationWritten(string $category, string $accountingMode, bool $hasVat, array $linesExpected, array $written, bool $isCreditNote = FALSE, string $account = self::ACCOUNT_PURCHASE, ?\Closure $change = NULL, ?array $dueBefore = NULL, ?array $dueWritten = NULL): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();
		$this->setRegime($accountingMode, $hasVat);

		if($hasVat === FALSE) {
			$this->setVatUntilPreviousYear();
		}

		$case = $category.($isCreditNote ? ', avoir' : '').', '.$accountingMode.($hasVat ? ', redevable' : ', redevable jusqu\'à l\'année d\'avant');
		$amount = $isCreditNote ? -self::AMOUNT_FOREIGN : self::AMOUNT_FOREIGN;

		$eProof = $this->readForeign($category, $isCreditNote);

		$this->assertEquals([Proof::READ, Proof::IN, $amount, TRUE], [$eProof['reading'], $eProof['direction'], $eProof['amount'], $eProof['vatAutoLiquidation']], $case.' : la lecture pose l\'autoliquidation');

		$eCashflow = $this->createBankCashflow($isCreditNote ? \bank\Cashflow::CREDIT : \bank\Cashflow::DEBIT, -$amount, 'VIR FOURNISSEUR BELGE');
		$eCashflow['suggestedMethod'] = $this->getMethod();

		// Sans CashflowLib : le moyen que l'import reconnaît, qui n'est pas l'objet de ces cas
		\bank\Cashflow::model()->select('suggestedMethod')->update($eCashflow);

		$this->assertTrue($this->attachCashflow($eProof, $eCashflow)->ok(), $case.' : le justificatif se rapproche de son paiement');

		$vat = $isCreditNote ? -self::VAT_FOREIGN : self::VAT_FOREIGN;

		$this->assertDueOnCard($eProof, $hasVat, $dueBefore ?? [[$vat, 20, TRUE]], $case.', avant l\'écriture');

		$cOperation = $this->getAllocateOperations($eCashflow);

		$this->assertEquals($linesExpected, array_values($cOperation->makeArray(fn(\journal\Operation $eOperation) => [$eOperation['amount'], $eOperation['vatAmount'] ?? 0.0])), $case.' : les lignes que le panneau propose');

		foreach($cOperation as $eOperation) {

			if($eOperation['accountLabel'] === NULL) {
				$eOperation['accountNumber'] = $account;
				$eOperation['accountLabel'] = \account\AccountLabelLib::pad($account);

				// En trésorerie, la règle de TVA attend le compte : la grille la pose avec lui
				$eOperation['vatRule'] ??= \journal\Operation::VAT_0;

			}

		}

		if($change !== NULL) {
			$change($cOperation);
		}

		$action = $this->runPage('doAllocate', 'POST', ['id' => (string)$eCashflow['id']] + WritingLib::getAllocateInput($cOperation, \bank\CashflowLib::getById($eCashflow['id']), $this->getFinancialYear()), 'bank/cashflow');

		$this->assertEquals([], $this->getFails($action), $case.' : l\'enregistrement n\'est pas refusé');
		$this->assertTrue($action instanceof \ReloadAction, $case.' : l\'opération est enregistrée');

		ksort($written, SORT_STRING);
		$this->assertEquals($written, $this->getWrittenByAccount($eCashflow), $case.' : les écritures, qui comptent ce que la banque a payé');

		$this->assertDueOnCard($eProof, $hasVat, $dueWritten ?? [[$vat, 20, FALSE]], $case);

	}

	/**
	 * La fiche dit la TVA due, et à une structure non redevable qu'elle doit la payer sans la déduire.
	 *
	 * Une TVA sans taux connu est donnée seule. Les « € à » de la fiche sont comptés, et non les taux en chiffres : une
	 * ligne « 375,00 € à rate % » ne serait pas dans ce second compte.
	 *
	 * @param array<array{0: float, 1: int|float|null, 2: bool}> $due Les lignes attendues, dans l'ordre : montant, taux et taux à vérifier
	 */
	private function assertDueOnCard(Proof $eProof, bool $hasVat, array $due, string $case): void {

		$action = $this->runPage('index', 'GET', ['id' => (string)$eProof['id']], 'proof/proof');
		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		$this->assertTrue($data->e['attached'], $case.' : la fiche d\'un justificatif rapproché');

		$card = html_entity_decode(strip_tags(new ProofUi()->getReadPresentation($data->e, $data->acceptRead)));

		$lines = '';

		foreach($due as [$vat, $rate, $isRateToCheck]) {

			$amount = \util\TextUi::money($vat);

			if($rate === NULL) {
				$line = s("TVA autoliquidée, {amount}", ['amount' => $amount]);
			} else if($isRateToCheck) {
				$line = s("TVA autoliquidée, {amount} à {rate} %, taux à vérifier", ['amount' => $amount, 'rate' => \util\TextUi::number($rate, NULL)]);
			} else {
				$line = s("TVA autoliquidée, {amount} à {rate} %", ['amount' => $amount, 'rate' => \util\TextUi::number($rate, NULL)]);
			}

			$lines .= html_entity_decode(strip_tags($line));

		}

		$this->assertTrue(str_contains($card, $lines), $case.' : la fiche dit la TVA due « '.$lines.' », lu : '.$card);
		$this->assertEquals([count($due), count(array_filter(array_column($due, 2))), count(array_filter(array_column($due, 1)))], [substr_count($card, 'TVA autoliquidée'), substr_count($card, 'taux à vérifier'), substr_count($card, '€ à ')], $case.' : une ligne par taux, et la mention à vérifier sur les seules lignes au taux normal supposé');
		$this->assertEquals($hasVat === FALSE, str_contains($card, s("Vous devez la TVA de cette facture")), $case.' : la fiche dit de la payer à qui ne la déclare pas');

	}

	/** La structure redevable jusqu'au 31 décembre de l'année d'avant, et plus depuis. */
	private function setVatUntilPreviousYear(): void {

		foreach(['2020-01-01' => TRUE, '2026-01-01' => FALSE] as $effectiveAt => $hasVat) {

			$eConfigurationHistory = new \structure\ConfigurationHistory([
				'structure' => $this->eStructure,
				'field' => 'hasVat',
				'value' => ['hasVat' => $hasVat],
				'effectiveAt' => $effectiveAt,
			]);

			// Sans build() : il vérifierait la date d'effet contre le jour, et le cas a besoin de dates passées
			\structure\ConfigurationHistory::model()->insert($eConfigurationHistory);

		}

	}

	/** Une facture belge de 2 000 € sans TVA, ou son avoir, de la catégorie donnée, lue sans modèle dans son Factur-X. */
	private function readForeign(string $category, bool $isCreditNote): Proof {

		$eProof = $this->depositOk();

		$xml = '<?xml version="1.0" encoding="UTF-8"?>
<rsm:CrossIndustryInvoice xmlns:rsm="'.\invoicing\CiiReadLib::RSM.'" xmlns:ram="'.\invoicing\CiiReadLib::RAM.'" xmlns:udt="'.\invoicing\CiiReadLib::UDT.'">
	<rsm:ExchangedDocument><ram:ID>BE-'.$category.'</ram:ID><ram:TypeCode>'.($isCreditNote ? 381 : 380).'</ram:TypeCode><ram:IssueDateTime><udt:DateTimeString format="102">'.date('Ymd', \Clock::timestamp()).'</udt:DateTimeString></ram:IssueDateTime></rsm:ExchangedDocument>
	<rsm:SupplyChainTradeTransaction>
		<ram:ApplicableHeaderTradeAgreement><ram:SellerTradeParty><ram:Name>Matériel du Brabant</ram:Name><ram:SpecifiedTaxRegistration><ram:ID schemeID="VA">BE0123456749</ram:ID></ram:SpecifiedTaxRegistration></ram:SellerTradeParty></ram:ApplicableHeaderTradeAgreement>
		<ram:ApplicableHeaderTradeSettlement>
			<ram:InvoiceCurrencyCode>EUR</ram:InvoiceCurrencyCode>
			<ram:ApplicableTradeTax><ram:CalculatedAmount>0.00</ram:CalculatedAmount><ram:TypeCode>VAT</ram:TypeCode><ram:BasisAmount>2000.00</ram:BasisAmount><ram:CategoryCode>'.$category.'</ram:CategoryCode><ram:RateApplicablePercent>0</ram:RateApplicablePercent></ram:ApplicableTradeTax>
			<ram:SpecifiedTradeSettlementHeaderMonetarySummation><ram:GrandTotalAmount>2000.00</ram:GrandTotalAmount></ram:SpecifiedTradeSettlementHeaderMonetarySummation>
		</ram:ApplicableHeaderTradeSettlement>
	</rsm:SupplyChainTradeTransaction>
</rsm:CrossIndustryInvoice>';

		ReadLib::treatByTask(
			new \queue\Task([
				'reference' => $this->eStructure['id'],
				'element' => $eProof['id'],
				'tries' => 0,
				'createdAt' => \Clock::datetime(),
			]),
			read: fn(...$arguments) => throw new \Error('Le modèle ne doit pas être appelé'),
			facturx: fn(string $pdf) => $xml,
			company: fn(string $siren) => NULL
		);

		return WritingLib::getProof($eProof['id']);

	}

	/**
	 * Les écritures que l'opération porte, relues en base : le montant de chaque compte, sans ses zéros de fin, et de
	 * chaque sens.
	 *
	 * @return array<string, float>
	 */
	private function getWrittenByAccount(\bank\Cashflow $eCashflow): array {

		$cOperation = \journal\Operation::model()
			->select(['accountLabel', 'type', 'amount'])
			->whereId('IN', \journal\OperationCashflow::model()->select('operation')->whereCashflow($eCashflow)->getColumn('operation')->getIds())
			->getCollection();

		$written = [];

		foreach($cOperation as $eOperation) {
			$key = rtrim($eOperation['accountLabel'], '0').' '.$eOperation['type'];
			$written[$key] = round(($written[$key] ?? 0.0) + $eOperation['amount'], 2);
		}

		ksort($written, SORT_STRING);

		return $written;

	}

	/** Ce que poste la barre de sélection : les propositions cochées et le compte que chaque ligne affiche. */
	private function getCollectionInput(array $cSuggestion, array $accounts): array {

		return [
			'proofs' => array_map(fn(Suggestion $eSuggestion) => (string)$eSuggestion['id'], $cSuggestion),
			'account' => $accounts,
		];

	}

	/** Les noms des refus d'une action, sans leur package ; vide pour une action qui passe. */
	private function getFails(\Action $action): array {

		if(($action instanceof \FailAction) === FALSE) {
			return [];
		}

		$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action);

		return is_string($fail) ? [$fail] : array_column($fail->get(), 1);

	}

	/** Ce que la fiche du justificatif prépare pour la proposition : ce qu'elle écrirait au livre, `NULL` quand elle ne fait que rapprocher. */
	private function getAllocate(Proof $eProof, Suggestion $eSuggestion): ?array {

		$action = $this->runPage('index', 'GET', ['id' => (string)$eProof['id']], 'proof/proof');

		$this->assertTrue($action instanceof \ViewAction, 'la fiche du justificatif s\'affiche');

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		foreach($data->e['cSuggestion'] as $eSuggestionRead) {

			if($eSuggestionRead->is($eSuggestion)) {
				return $eSuggestionRead['allocate'];
			}

		}

		$this->assertTrue(FALSE, 'la fiche montre la proposition');

		return NULL;

	}

	private function getAcceptInput(Proof $eProof, Suggestion $eSuggestion, \account\Account $eAccount): array {

		return [
			'id' => (string)$eProof['id'],
			'suggestion' => (string)$eSuggestion['id'],
			'origin' => 'read',
			'allocate' => '1',
			'account' => $eAccount->empty() ? '' : $eAccount['class'],
		];

	}

	/** « Rapprocher et enregistrer » depuis la fiche. */
	private function accept(Proof $eProof, Suggestion $eSuggestion, \account\Account $eAccount): \Action {
		return $this->runPage('doAccept', 'POST', $this->getAcceptInput($eProof, $eSuggestion, $eAccount), 'proof/proof');
	}

	/**
	 * Les écritures que l'opération porte, relues en base : les charges au HT, la TVA, leurs dates et leurs comptes.
	 *
	 * @return array{charges: float[], vat: float, dates: string[], accounts: string[]}
	 */
	private function getWritten(\bank\Cashflow $eCashflow): array {

		$cOperation = \journal\Operation::model()
			->select(['accountLabel', 'amount', 'date'])
			->whereId('IN', \journal\OperationCashflow::model()->select('operation')->whereCashflow($eCashflow)->getColumn('operation')->getIds())
			->sort(['id' => SORT_ASC])
			->getCollection();

		$written = ['charges' => [], 'vat' => 0.0, 'dates' => [], 'accounts' => []];

		foreach($cOperation as $eOperation) {

			if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], (string)\account\AccountSetting::VAT_CLASS)) {
				$written['vat'] = round($written['vat'] + $eOperation['amount'], 2);
			} else if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], (string)\account\AccountSetting::CHARGE_ACCOUNT_CLASS)) {
				$written['charges'][] = $eOperation['amount'];
				$written['accounts'][] = $eOperation['accountLabel'];
			}

			$written['dates'][] = $eOperation['date'];

		}

		$written['dates'] = array_values(array_unique($written['dates']));
		$written['accounts'] = array_values(array_unique($written['accounts']));

		return $written;

	}

	/** Pose ou lève le doute de la lecture sur une valeur, comme la lecture puis une saisie de la fiche. */
	private function setDoubted(Proof $eProof, int $doubt, bool $edited): void {

		$eProof = ProofLib::getById($eProof['id'], ['id', 'doubted', 'edited']);

		// Un seul doute à la fois : le SIREN partage sa saisie avec le tiers (`Proof::DOUBTED_EDITED`)
		foreach(array_keys(Proof::DOUBTED_EDITED) as $bit) {
			$eProof['doubted']->value($bit, $bit === $doubt);
			$eProof['edited']->value(Proof::DOUBTED_EDITED[$bit], FALSE);
		}

		$eProof['edited']->value(Proof::DOUBTED_EDITED[$doubt], $edited);

		// Sans build() : les marques que la lecture et la saisie posent, qui ne sont pas l'objet de ces cas
		ProofLib::update($eProof, ['doubted', 'edited']);

	}

	/** Une trame d'un seul compte, au débit, liée au tiers. */
	private function createPattern(string $accountNumber, \thirdParty\ThirdParty $eThirdParty): \journal\Pattern {

		$fw = new \FailWatch();

		$ePattern = new \journal\Pattern();
		$ePattern->build(\journal\PatternLib::getPropertiesCreate('fromOperations'), [
			'name' => 'Trame du livre '.uniqid(),
			'privateShare' => NULL,
			'privateAccountNumber' => NULL,
			'privateAccountLabel' => NULL,
			'accountNumber' => [0 => $accountNumber],
			'accountLabel' => [0 => \account\AccountLabelLib::pad($accountNumber)],
			'description' => [0 => NULL],
			'type' => [0 => \journal\Operation::DEBIT],
			'amountMode' => [0 => \journal\PatternLine::FULL],
			'amountValue' => [0 => NULL],
			'amountFixed' => [0 => NULL],
			'vatRate' => [0 => NULL],
			'vatCoefficient' => [0 => NULL],
			'vatRule' => [0 => NULL],
			'lineId' => [0 => ''],
			'thirdParty' => [(string)$eThirdParty['id']],
		]);

		$this->assertEquals([], array_column($fw->get(), 1), 'contrôle du décor : la trame est acceptée');

		\journal\PatternLib::create($ePattern);

		return \journal\PatternLib::getById($ePattern['id']);

	}

	/** Les lignes que le panneau d'attribution préremplit, telles que la page les prépare. */
	private function getAllocateLines(\bank\Cashflow $eCashflow): array {

		$lines = [];

		foreach($this->getAllocateOperations($eCashflow) as $eOperation) {
			$lines[] = [
				'accountLabel' => $eOperation['accountLabel'],
				'amount' => $eOperation['amount'],
				'vatAmount' => $eOperation['vatAmount'],
				'vatRate' => $eOperation['vatRate'],
				'vatRule' => $eOperation->offsetExists('vatRule') ? $eOperation['vatRule'] : NULL,
			];
		}

		return $lines;

	}

	/** Les écritures que le panneau d'attribution préremplit. */
	private function getAllocateOperations(\bank\Cashflow $eCashflow): \Collection {

		$action = $this->runPage('allocate', 'GET', ['id' => (string)$eCashflow['id'], 'financialYear' => (string)$this->getFinancialYear()['id']], 'bank/cashflow');

		$this->assertTrue($action instanceof \ViewAction, 'le panneau d\'attribution s\'affiche');

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->cPatternOperation;

	}

	private function setAllocated(\bank\Cashflow $eCashflow): void {

		// Sans CashflowLib : l'attribution écrirait ses propres écritures, et seul compte ici le statut que lisent la fiche et le panneau
		\bank\Cashflow::model()->update($eCashflow, ['status' => \bank\Cashflow::ALLOCATED]);

	}

}
?>
