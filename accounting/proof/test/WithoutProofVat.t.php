<?php
namespace proof;

/**
 * La TVA d'une dépense sans justificatif : la structure la déduit ou non, rien ne l'en empêche (décidé le 2026-12-26).
 * L'écran propose 0 % et dit, une fois, qu'il n'est pas recommandé de la déduire.
 *
 * Le cumul des charges sans justificatif compte ce qui est en charge : 100,00 pour une dépense de 120,00 qui déduit
 * 20,00, et 120,00 sans TVA déduite. Le même achat au cahier de caisse compte autant avant et après son import. Une
 * dépense dont la pièce est retrouvée en sort.
 *
 * Une charge enregistrée avant cette décision est « Avec TVA (non déductible) », une règle sous laquelle aucune TVA ne
 * s'enregistre. Sa modification propose celle de son compte, sans quoi la TVA tapée serait encore refusée.
 *
 * Limite : une opération bancaire passée avec d'autres dans une écriture groupée n'a pas de traitement à choisir, et n'entre
 * pas au cumul.
 *
 * Le choix et ce qu'il laisse dans la grille à l'écran sont dans `WithoutProofGrid`.
 *
 * Lancement : dev/test package=proof file=WithoutProofVat
 */
class WithoutProofVatTest extends ProofFixtureTest {

	const NOW = '2026-10-15 10:00:00';
	const DATE = '2026-06-10';

	const ACCOUNT_CHARGE = '6226';

	const ADVICE = 'Il n\'est pas recommandé de déduire la TVA sans justificatif.';

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::NOW);
		$this->connectAuthor();

	}

	/** Une TVA refusée à la banque, ou comptée deux fois au cumul, à l'attribution puis à chaque modification. */
	public function testBankExpenseDeductsWhatTheStructureTypes(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.($hasVat ? ', redevable' : ', en franchise');

			$eFinancialYear = $this->stage($accountingMode, $hasVat);
			$cumul = WithoutProofLib::getCumul($eFinancialYear);

			$eCashflow = $this->createMissingCashflow();
			$steps = $hasVat ? ['attribuée avec TVA' => 20.0, 'TVA retirée' => 0.0, 'TVA remise' => 20.0, 'TVA à un autre taux' => 10.0] : ['attribuée' => 0.0, 'modifiée' => 0.0];

			foreach($steps as $step => $vatRate) {

				$input = $this->getAllocateInput($eFinancialYear, $eCashflow, WithoutProofLib::CHARGE, self::ACCOUNT_CHARGE, $vatRate, $hasVat);

				$action = ($step === array_key_first($steps))
					? $this->runPage('doAllocate', 'POST', $input, 'bank/cashflow')
					: $this->runPage('doUpdate', 'POST', $this->getUpdateInput($eCashflow) + $input);

				$this->assertFalse($action instanceof \FailAction or $action instanceof \NotExpectedAction, $label.', '.$step.' : elle s\'enregistre, '.$this->describe($action));

				$hash = $this->getAllocationHash(\bank\CashflowLib::getById($eCashflow['id']));
				$charge = round(120.0 / (1 + $vatRate / 100), 2);

				$this->assertEquals([$charge, round(120.0 - $charge, 2)], [$this->getDebit($hash, '6'), $this->getDebit($hash, '4456')], $label.', '.$step.' : la charge et la TVA déduite');
				$this->assertEquals($charge, round(WithoutProofLib::getCumul($eFinancialYear) - $cumul, 2), $label.', '.$step.' : le cumul compte la charge');
				$this->assertEquals(WithoutProofLib::CHARGE, WithoutProofLib::getTreatment(\journal\OperationLib::getByHash($hash)), $label.', '.$step.' : la modification rouvre « Une charge »');

			}

		});

	}

	/** Une dépense hors des charges qui déduirait la TVA postée avec elle, ou entrerait au cumul. */
	public function testNotAChargeDeductsNothing(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eFinancialYear = $this->stage(\financialYear\FinancialYear::ACCOUNTING, TRUE);
		$cumul = WithoutProofLib::getCumul($eFinancialYear);

		$eCashflow = $this->createMissingCashflow();
		$action = $this->runPage('doAllocate', 'POST', $this->getAllocateInput($eFinancialYear, $eCashflow, WithoutProofLib::NOT_CHARGE, '108', 0.0, TRUE), 'bank/cashflow');

		$this->assertTrue($action instanceof \ReloadAction, 'elle s\'enregistre, '.$this->describe($action));

		$hash = $this->getAllocationHash(\bank\CashflowLib::getById($eCashflow['id']));

		$this->assertEquals([120.0, 0.0], [$this->getDebit($hash, '108'), $this->getDebit($hash, '4456')], 'la dépense entière au compte de l\'exploitant');
		$this->assertEquals($cumul, WithoutProofLib::getCumul($eFinancialYear), 'rien au cumul');

	}

	/** Le même achat au cahier : une TVA refusée, ou un cumul qui change quand la ligne s'importe. */
	public function testCashExpenseCountsTheSameBeforeAndAfterItsImport(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.($hasVat ? ', redevable' : ', en franchise');

			$eFinancialYear = $this->stage($accountingMode, $hasVat);
			$cumul = WithoutProofLib::getCumul($eFinancialYear);

			$eCash = $this->createMissingCash();
			$action = $this->runPage('doUpdate', 'POST', $this->getCashInput($eCash, $hasVat ? ['amountExcludingVat' => '100', 'vatRate' => '20', 'vat' => '20'] : []), 'cash/cash');

			$this->assertTrue($action instanceof \ReloadAction, $label.' : la ligne s\'enregistre, '.$this->describe($action));

			$charge = $hasVat ? 100.0 : 120.0;

			$this->assertEquals($charge, round(WithoutProofLib::getCumul($eFinancialYear) - $cumul, 2), $label.' : au cahier, le cumul compte la charge');

			$hash = $this->importCash($eCash);

			$this->assertEquals([$charge, 120.0 - $charge], [$this->getDebit($hash, '6'), $this->getDebit($hash, '4456')], $label.' : importée, la charge et la TVA déduite');
			$this->assertEquals($charge, round(WithoutProofLib::getCumul($eFinancialYear) - $cumul, 2), $label.' : le cumul ne bouge pas à l\'import');

		});

	}

	/** Un achat dans l'Union autoliquidé et sans justificatif, refusé ou compté avec sa TVA. */
	public function testSelfAssessedExpenseCountsItsAmountWithoutVat(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eFinancialYear = $this->stage(\financialYear\FinancialYear::ACCOUNTING, TRUE);
		$cumul = WithoutProofLib::getCumul($eFinancialYear);

		$eCash = $this->createMissingCash();
		$action = $this->runPage('doUpdate', 'POST', $this->getCashInput($eCash, ['amountExcludingVat' => '120', 'vatRate' => '20', 'vat' => '24', 'vatAutoLiquidation' => '1']), 'cash/cash');

		$this->assertTrue($action instanceof \ReloadAction, 'la ligne s\'enregistre, '.$this->describe($action));
		$this->assertEquals(120.0, round(WithoutProofLib::getCumul($eFinancialYear) - $cumul, 2), 'au cahier, le montant payé, hors taxes');

		$hash = $this->importCash($eCash);

		$this->assertEquals([120.0, 24.0], [$this->getDebit($hash, '6'), $this->getDebit($hash, '4456')], 'importée, la charge et la TVA autoliquidée');
		$this->assertEquals(120.0, round(WithoutProofLib::getCumul($eFinancialYear) - $cumul, 2), 'le cumul ne bouge pas à l\'import');

	}

	/** Une dépense justifiée qui resterait au cumul, ou qui n'y reviendrait pas quand la pièce est détachée. */
	public function testExpenseLeavesTheCumulWithItsProof(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eFinancialYear = $this->stage(\financialYear\FinancialYear::ACCOUNTING, TRUE);
		$cumul = WithoutProofLib::getCumul($eFinancialYear);

		$readCumul = fn(): float => round(WithoutProofLib::getCumul($eFinancialYear) - $cumul, 2);

		$eCashflow = $this->createMissingCashflow();
		$this->runPage('doAllocate', 'POST', $this->getAllocateInput($eFinancialYear, $eCashflow, WithoutProofLib::CHARGE, self::ACCOUNT_CHARGE, 20.0, TRUE), 'bank/cashflow');

		$this->assertEquals(100.0, $readCumul(), 'à la banque, avant sa pièce');

		// Une écriture passée à la seconde du rattachement le retient, et l'horloge du test ne fige pas celle de la base
		\journal\Operation::model()
			->whereHash($this->getAllocationHash(\bank\CashflowLib::getById($eCashflow['id'])))
			->update(['createdAt' => self::DATE.' 12:00:00']);

		$eProof = $this->depositOk();

		$this->assertTrue($this->attachCashflow($eProof, $eCashflow)->ok(), 'la pièce est rattachée à l\'opération');
		$this->assertEquals(0.0, $readCumul(), 'à la banque, justifiée');

		CashflowLib::delete(Cashflow::model()->select(Cashflow::getSelection())->whereProof($eProof)->get());

		$this->assertEquals(100.0, $readCumul(), 'à la banque, sa pièce détachée');

		// Au cahier, l'arrivée de la pièce retire le traitement de la ligne : détachée, elle est de nouveau à justifier
		$eCash = $this->createMissingCash();
		$this->runPage('doUpdate', 'POST', $this->getCashInput($eCash, ['amountExcludingVat' => '100', 'vatRate' => '20', 'vat' => '20']), 'cash/cash');

		$this->assertEquals(200.0, $readCumul(), 'au cahier, avant sa pièce');

		$eProofCash = $this->depositOk();

		$this->assertTrue($this->attachCash($eProofCash, $eCash)->ok(), 'la pièce est rattachée à la ligne');
		$this->assertEquals(100.0, $readCumul(), 'au cahier, justifiée');

		CashLib::delete(Cash::model()->select(Cash::getSelection())->whereProof($eProofCash)->get());

		$eCash = \cash\CashLib::getById($eCash['id']);

		$this->assertEquals([100.0, FALSE, NULL], [$readCumul(), $eCash['isWithoutProof'], $eCash['proofStatus']], 'au cahier, sa pièce détachée, la ligne attend un nouveau choix');

		// Marquée puis importée, c'est son écriture qui est justifiée par la ligne
		$eCash = $this->createMissingCash();
		$this->runPage('doUpdate', 'POST', $this->getCashInput($eCash, ['amountExcludingVat' => '100', 'vatRate' => '20', 'vat' => '20']), 'cash/cash');
		$this->importCash($eCash);

		$this->assertEquals(200.0, $readCumul(), 'importée, avant sa pièce');

		$eProofImported = $this->depositOk();

		$this->assertTrue($this->attachCash($eProofImported, $eCash)->ok(), 'la pièce est rattachée à la ligne importée');
		$this->assertEquals(100.0, $readCumul(), 'importée, justifiée');

		CashLib::delete(Cash::model()->select(Cash::getSelection())->whereProof($eProofImported)->get());

		$this->assertEquals(200.0, $readCumul(), 'importée, sa pièce détachée');

	}

	/** Une TVA déduite que la modification et la pièce retrouvée proposeraient de déduire encore. */
	public function testFoundProofOffersTheVatNotYetDeducted(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eFinancialYear = $this->stage(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		foreach([[0.0, WithoutProofLib::CHARGE], [20.0, NULL]] as [$vatRate, $expected]) {

			$eCashflow = $this->createMissingCashflow();
			$this->runPage('doAllocate', 'POST', $this->getAllocateInput($eFinancialYear, $eCashflow, WithoutProofLib::CHARGE, self::ACCOUNT_CHARGE, $vatRate, TRUE), 'bank/cashflow');

			$eProof = $this->depositOk();

			$this->assertTrue($this->attachCashflow($eProof, $eCashflow)->ok(), 'à '.$vatRate.' %, la pièce est rattachée à l\'opération');

			$hash = $this->getAllocationHash(\bank\CashflowLib::getById($eCashflow['id']));
			[$eOperation] = $this->splitAllocation(\journal\OperationLib::getByHash($hash));
			$data = $this->getData($this->runPage('update', 'GET', ['id' => (string)$eOperation['id']]));

			$this->assertEquals($expected, $data->withoutProofFound, 'à '.$vatRate.' %, ce que la modification propose de reprendre');
			$this->assertEquals($expected === NULL, WithoutProofLib::getChargeOperation($this->reload($eProof))->empty(), 'à '.$vatRate.' %, l\'écriture que la pièce dit passée sans TVA');

		}

	}

	/** Une charge d'avant la décision, ouverte à la modification sous une règle qui refuse la TVA tapée. */
	public function testExpenseOfTheFormerRuleTakesTheVatTyped(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($hasVat === FALSE) {
				return;
			}

			$eFinancialYear = $this->stage($accountingMode, TRUE);
			$cumul = WithoutProofLib::getCumul($eFinancialYear);

			$eCashflow = $this->createFormerCharge($eFinancialYear, self::ACCOUNT_CHARGE);
			$vatRule = $this->getOfferedRule($eCashflow);

			$this->assertEquals(\journal\Operation::VAT_STD_DEDUCTIBLE, $vatRule, $accountingMode.' : la modification propose la règle du compte');

			$action = $this->update($eFinancialYear, $eCashflow, self::ACCOUNT_CHARGE, 20.0, $vatRule);

			$this->assertFalse($action instanceof \FailAction or $action instanceof \NotExpectedAction, $accountingMode.' : elle s\'enregistre, '.$this->describe($action));

			$hash = $this->getAllocationHash(\bank\CashflowLib::getById($eCashflow['id']));

			$this->assertEquals([100.0, 20.0], [$this->getDebit($hash, '6'), $this->getDebit($hash, '4456')], $accountingMode.' : la charge et la TVA déduite');
			$this->assertEquals(100.0, round(WithoutProofLib::getCumul($eFinancialYear) - $cumul, 2), $accountingMode.' : le cumul compte la charge');

		});

	}

	/**
	 * La même charge ouverte puis enregistrée sans rien taper, dont la règle proposée changerait la déclaration de TVA. Un
	 * escompte accordé, au 665, y diminue les ventes sous la règle de son compte, et non sous celle qu'il a.
	 */
	public function testFormerRuleOpenedAndSavedChangesNoBox(): void {

		if($this->requireDecor() === FALSE or $this->requireAccount('665') === FALSE) {
			return;
		}

		$eFinancialYear = $this->stage(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		// Sans build() : la structure du décor n'a pas dit son régime de TVA, qui choisit le formulaire
		$vatSettings = ['vatSystem' => \financialYear\FinancialYear::REEL_NORMAL, 'vatFrequency' => \financialYear\FinancialYear::MONTHLY];
		\financialYear\FinancialYear::model()->update($eFinancialYear, $vatSettings);
		$eFinancialYear->merge($vatSettings);

		foreach([self::ACCOUNT_CHARGE => \journal\Operation::VAT_STD_DEDUCTIBLE, '665' => \journal\Operation::VAT_NON_DEDUCTIBLE] as $account => $expected) {

			$account = (string)$account;

			$eCashflow = $this->createFormerCharge($eFinancialYear, $account);
			$before = [$this->getBoxes($eFinancialYear), $this->getSales()];

			$vatRule = $this->getOfferedRule($eCashflow);
			$action = $this->update($eFinancialYear, $eCashflow, $account, 0.0, $vatRule);

			$this->assertEquals($expected, $vatRule, $account.' : la règle proposée');
			$this->assertFalse($action instanceof \FailAction or $action instanceof \NotExpectedAction, $account.' : elle s\'enregistre, '.$this->describe($action));
			$this->assertEquals($before, [$this->getBoxes($eFinancialYear), $this->getSales()], $account.' : les cases de la déclaration');

		}

	}

	/** Une règle choisie par la structure, que la modification remplacerait. */
	public function testOtherOperationsKeepTheirRule(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eFinancialYear = $this->stage(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		$eCashflow = $this->createFormerCharge($eFinancialYear, self::ACCOUNT_CHARGE);
		$this->assertTrue($this->attachCashflow($this->depositOk(), $eCashflow)->ok(), 'la pièce est rattachée à l\'opération');
		$this->assertEquals(\journal\Operation::VAT_NON_DEDUCTIBLE, $this->getOfferedRule($eCashflow), 'une charge qui a retrouvé sa pièce');

		$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Achat '.uniqid(), self::DATE);
		$this->allocateFormerRule($eFinancialYear, $eCashflow, self::ACCOUNT_CHARGE);
		$this->assertEquals(\journal\Operation::VAT_NON_DEDUCTIBLE, $this->getOfferedRule($eCashflow), 'une charge jamais marquée');

		foreach([
			'une ligne non tracée du groupe' => ['isWithoutProof' => FALSE],
			'une autre règle' => ['vatRule' => \journal\Operation::VAT_0],
			'un taux saisi' => ['vatRate' => 20.0],
		] as $label => $values) {

			$eOperation = new \journal\Operation($values + [
				'isWithoutProof' => TRUE, 'vatRule' => \journal\Operation::VAT_NON_DEDUCTIBLE, 'vatRate' => 0.0,
				'accountNumber' => self::ACCOUNT_CHARGE, 'date' => self::DATE,
			]);
			$vatRule = $eOperation['vatRule'];

			WithoutProofLib::fillVatRule(new \Collection([$eOperation]), $this->eStructure, $eFinancialYear);

			$this->assertEquals($vatRule, $eOperation['vatRule'], $label);

		}

	}

	/** Une ligne de caisse d'avant la décision, au taux de 0 % ou sans taux, dont la TVA tapée serait refusée ou effacée. */
	public function testCashLineOfTheFormerRuleTakesTheVatTyped(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eFinancialYear = $this->stage(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		foreach(['à 0 %' => 0.0, 'sans taux' => NULL] as $label => $vatRate) {

			$eCash = $this->createMissingCash();
			$cumul = WithoutProofLib::getCumul($eFinancialYear);

			// Sans build() : l'écran n'enregistre plus une ligne ainsi
			\cash\Cash::model()->whereId($eCash)->update([
				'isWithoutProof' => TRUE, 'accountNumber' => self::ACCOUNT_CHARGE, 'hasVat' => TRUE,
				'vatRate' => $vatRate, 'vat' => 0.0, 'amountExcludingVat' => 120.0, 'vatAutoLiquidation' => FALSE,
			]);

			$data = $this->getData($this->runPage('update', 'GET', ['id' => (string)$eCash['id']], 'cash/cash'));

			$this->assertEquals([WithoutProofLib::CHARGE, TRUE], [$data->e['missingTreatment'], $data->e['vatRequired']], $label.' : la modification rouvre « Une charge » avec sa TVA');

			$action = $this->runPage('doUpdate', 'POST', $this->getCashInput($eCash, ['amountExcludingVat' => '100', 'vatRate' => '20', 'vat' => '20']), 'cash/cash');

			$this->assertTrue($action instanceof \ReloadAction, $label.' : elle s\'enregistre, '.$this->describe($action));

			$eCash = \cash\CashLib::getById($eCash['id']);

			$this->assertEquals([100.0, 20.0, 20.0, 120.0, TRUE], [$eCash['amountExcludingVat'], $eCash['vatRate'], $eCash['vat'], $eCash['amountIncludingVat'], $eCash['isWithoutProof']], $label.' : la TVA tapée');
			$this->assertEquals(100.0, round(WithoutProofLib::getCumul($eFinancialYear) - $cumul, 2), $label.' : le cumul compte la charge');

		}

	}

	/** Un montant tapé avant le choix, et une TVA qui resterait celle du montant d'avant. */
	public function testCashChoiceSplitsTheTypedAmount(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->stage(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		foreach([
			'jamais ventilée' => [[], [60.0, 0.0, 0.0]],
			'à 20 %' => [['amountExcludingVat' => '100', 'vatRate' => '20', 'vat' => '20'], [50.0, 20.0, 10.0]],
			'autoliquidée' => [['amountExcludingVat' => '120', 'vatRate' => '20', 'vat' => '24', 'vatAutoLiquidation' => '1'], [60.0, 20.0, 12.0]],
		] as $label => [$input, $expected]) {

			$eCash = $this->createMissingCash();

			if($input !== []) {
				$action = $this->runPage('doUpdate', 'POST', $this->getCashInput($eCash, $input), 'cash/cash');
				$this->assertTrue($action instanceof \ReloadAction, $label.' : la ligne s\'enregistre, '.$this->describe($action));
			}

			$data = $this->getData($this->runPage('withoutProof', 'GET', [
				'id' => (string)$eCash['id'],
				'date' => $eCash['date'],
				'accountNumber' => self::ACCOUNT_CHARGE,
				'amountIncludingVat' => '60',
				'missingTreatment' => WithoutProofLib::CHARGE,
			], 'cash/cash'));

			$this->assertEquals($expected, [$data->e['amountExcludingVat'], $data->e['vatRate'], $data->e['vat']], $label.' : le montant tapé est ventilé au taux de la ligne');

		}

	}

	/** Une ligne au cahier qui règle une facture électronique reçue, sa pièce, et qui compterait jusqu'à son import. */
	public function testExpenseOfAReceivedInvoicingIsNotCounted(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eFinancialYear = $this->stage(\financialYear\FinancialYear::ACCOUNTING, TRUE);
		$cumul = WithoutProofLib::getCumul($eFinancialYear);

		$eCash = $this->createMissingCash();
		$this->runPage('doUpdate', 'POST', $this->getCashInput($eCash, ['amountExcludingVat' => '100', 'vatRate' => '20', 'vat' => '20']), 'cash/cash');

		$this->assertEquals(100.0, round(WithoutProofLib::getCumul($eFinancialYear) - $cumul, 2), 'la ligne compte tant qu\'aucune facture ne la justifie');

		// Sans build() : le règlement d'une facture électronique se pose par la suggestion de la caisse, qui n'est pas l'objet du cas
		\cash\Cash::model()->whereId($eCash)->update([
			'source' => \cash\Cash::INVOICING,
			'invoicing' => $this->createInvoicingReceived($this->createPurchaseGroup(120.0), 120.0),
		]);

		$this->assertEquals($cumul, WithoutProofLib::getCumul($eFinancialYear), 'la facture reçue la justifie');

	}

	/** L'avis absent d'un panneau, dit deux fois, ou montré à une structure en franchise, qui ne déduit rien. */
	public function testAdviceIsSaidOnceToWhoeverDeducts(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([TRUE, FALSE] as $hasVat) {

			$this->stage(\financialYear\FinancialYear::ACCOUNTING, $hasVat);

			$expected = $hasVat ? 1 : 0;
			$label = $hasVat ? 'redevable' : 'en franchise';

			$eCashflow = $this->createMissingCashflow();
			$eCash = $this->createMissingCash();

			$data = $this->getData($this->runPage('allocate', 'GET', ['id' => (string)$eCashflow['id']], 'bank/cashflow'));
			$h = new ProofUi()->getWithoutProofTreatmentField(new \util\FormUi(), $data->e, $data->withoutProof, $data->hasVat);

			$this->assertEquals($expected, $this->countAdvice($h), $label.' : à l\'attribution');

			$data = $this->getData($this->runPage('update', 'GET', ['id' => (string)$eCash['id']], 'cash/cash'));

			$this->assertEquals($expected, $this->countAdvice(new \cash\CashUi()->update($data->e)->body), $label.' : sur la ligne de caisse');

			foreach([['bank/cashflow', $eCashflow], ['cash/cash', $eCash]] as [$page, $e]) {

				$data = $this->getData($this->runPage('updateProofStatus', 'GET', ['id' => (string)$e['id']], $page));

				$this->assertEquals($expected, $this->countAdvice(new ProofUi()->updateProofStatus($data->e, $data->hasVat)->body), $label.' : au panneau « Justificatif manquant », '.$page);

			}

		}

	}

	/**
	 * Un escompte accordé, au 665, se retire des ventes de la déclaration. Sans justificatif et à 0 %, il s'en retirerait
	 * autrement que le même escompte passé sans la marque.
	 */
	public function testDiscountCountsLikeAnOrdinaryOne(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eFinancialYear = $this->stage(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		$eAccount = \account\AccountLib::getOrCreateFromGeneric('665', $eFinancialYear);

		if($this->assertDecorPresent($eAccount->notEmpty(), 'le 665 au plan de l\'exercice') === FALSE) {
			return;
		}

		$vatRule = \account\AccountLib::getVatRule($this->eStructure, $eAccount, $eFinancialYear, self::DATE);
		$eOperation = WithoutProofLib::getOperation(WithoutProofLib::CHARGE, '', '66500000', \journal\Operation::DEBIT, 120.0, 'Escompte', self::DATE, $eFinancialYear);

		$this->assertEquals($vatRule, $eOperation['vatRule'], 'la règle est celle que le compte pose sur toute écriture');

		$sales = [];

		foreach([
			'sans justificatif' => $this->createMissingCashflow(),
			'ordinaire' => $this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Escompte '.uniqid(), self::DATE),
		] as $label => $eCashflow) {

			$before = $this->getSales();

			$input = ['vatRule' => [0 => $vatRule]] + $this->getAllocateInput($eFinancialYear, $eCashflow, WithoutProofLib::CHARGE, '665', 0.0, TRUE);
			$action = $this->runPage('doAllocate', 'POST', $input, 'bank/cashflow');

			$this->assertTrue($action instanceof \ReloadAction, $label.' : l\'escompte s\'enregistre, '.$this->describe($action));

			$sales[$label] = round($this->getSales() - $before, 2);

		}

		$this->assertEquals(['sans justificatif' => -120.0, 'ordinaire' => -120.0], $sales, 'les deux réduisent les ventes à 0 % du même montant');

	}

	/** Une charge sans justificatif telle que l'écran l'enregistrait avant la décision. */
	private function createFormerCharge(\financialYear\FinancialYear $eFinancialYear, string $account): \bank\Cashflow {

		$eCashflow = $this->createMissingCashflow();
		$this->allocateFormerRule($eFinancialYear, $eCashflow, $account);

		$eOperation = $this->getCharge($eCashflow);

		$this->assertEquals([TRUE, 0.0, \journal\Operation::VAT_NON_DEDUCTIBLE], [$eOperation['isWithoutProof'], $eOperation['vatRate'], $eOperation['vatRule']], $account.' : la charge telle qu\'elle s\'enregistrait');

		return \bank\CashflowLib::getById($eCashflow['id']);

	}

	private function allocateFormerRule(\financialYear\FinancialYear $eFinancialYear, \bank\Cashflow $eCashflow, string $account): void {

		$input = ['vatRule' => [0 => \journal\Operation::VAT_NON_DEDUCTIBLE]] + $this->getAllocateInput($eFinancialYear, $eCashflow, WithoutProofLib::CHARGE, $account, 0.0, TRUE);
		$action = $this->runPage('doAllocate', 'POST', $input, 'bank/cashflow');

		$this->assertTrue($action instanceof \ReloadAction, $account.' : sous l\'ancienne règle, elle s\'enregistre, '.$this->describe($action));

	}

	private function getCharge(\bank\Cashflow $eCashflow): \journal\Operation {

		$hash = $this->getAllocationHash(\bank\CashflowLib::getById($eCashflow['id']));

		return \journal\OperationLib::getByHash($hash)->find(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], '6'), limit: 1);

	}

	/** La règle de TVA que la modification propose pour la charge. */
	private function getOfferedRule(\bank\Cashflow $eCashflow): ?string {

		$id = $this->getCharge($eCashflow)['id'];
		$data = $this->getData($this->runPage('update', 'GET', ['id' => (string)$id]));

		return $data->cOperation->find(fn(\journal\Operation $eOperation) => $eOperation['id'] === $id, limit: 1)['vatRule'];

	}

	private function update(\financialYear\FinancialYear $eFinancialYear, \bank\Cashflow $eCashflow, string $account, float $vatRate, string $vatRule): \Action {

		$input = ['vatRule' => [0 => $vatRule]] + $this->getUpdateInput($eCashflow) + $this->getAllocateInput($eFinancialYear, $eCashflow, WithoutProofLib::CHARGE, $account, $vatRate, TRUE);

		return $this->runPage('doUpdate', 'POST', $input);

	}

	/** Les cases de la déclaration du mois du cas. */
	private function getBoxes(\financialYear\FinancialYear $eFinancialYear): array {
		return \vat\VatLib::getVatDataDeclaration($this->eStructure, $eFinancialYear, \vat\VatLib::getSearchForPeriod('2026-06-01', '2026-06-30'), precision: 2);
	}

	/** Les ventes que la déclaration lit au jour du cas, escomptes accordés déduits. */
	private function getSales(): float {

		$search = new \Search(['minDate' => self::DATE, 'maxDate' => self::DATE, 'financialYear' => new \financialYear\FinancialYear()]);

		return array_sum(\vat\VatLib::getTurnoverOperations($search)->find(fn(\journal\Operation $eOperation) => $eOperation['isSale'])->getColumn('amount'));

	}

	/** L'exercice du décor, relu en base, sous la tenue et l'assujettissement du cas. */
	private function stage(string $accountingMode, bool $hasVat): \financialYear\FinancialYear {

		$eFinancialYear = $this->getFinancialYear();
		$values = ['plan' => \financialYear\FinancialYear::AGRICULTURAL, 'legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL];

		// Sans build() : l'écran de l'exercice refuse de changer le plan d'un exercice qui porte des écritures
		\financialYear\FinancialYear::model()->update($eFinancialYear, $values);
		$eFinancialYear->merge($values);

		$this->applyRegime($eFinancialYear, $accountingMode, $hasVat);

		$eFinancialYearStaged = \financialYear\FinancialYearLib::getById($eFinancialYear['id']);
		$this->eStructure['eFinancialYear'] = $eFinancialYearStaged;

		return $eFinancialYearStaged;

	}

	private function requireDecor(): bool {
		return array_all(['108', self::ACCOUNT_CHARGE, '512', '44566'], fn(string $class) => $this->requireAccount($class));
	}

	/** Un débit de 120,00 € marqué sans justificatif. */
	private function createMissingCashflow(): \bank\Cashflow {

		$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Achat sans ticket '.uniqid(), self::DATE);

		$this->assertTrue($this->markMissing($eCashflow, \bank\Cashflow::LOST)->ok(), 'l\'opération attend son justificatif');

		return \bank\CashflowLib::getById($eCashflow['id']);

	}

	/** Un achat de 120,00 € du brouillon marqué sans justificatif. */
	private function createMissingCash(): \cash\Cash {

		$eCash = $this->createCashForProof($this->createRegisterOpen(1000.0, hasAccounts: TRUE), \cash\Cash::BUY_MANUAL, 120.0);

		$this->assertTrue($this->markMissing($eCash, \cash\Cash::LOST)->ok(), 'la ligne attend son justificatif');

		// Sans build() : l'ouverture du cahier borne la date d'une ligne, et le cas la veut dans l'exercice
		\cash\Cash::model()->whereId($eCash)->update(['date' => self::DATE]);

		return \cash\CashLib::getById($eCash['id']);

	}

	/** La grille que poste l'opération bancaire, une ligne de 120,00 € TTC à ce compte et à ce taux. */
	private function getAllocateInput(\financialYear\FinancialYear $eFinancialYear, \bank\Cashflow $eCashflow, string $treatment, string $account, float $vatRate, bool $hasVat): array {

		$amountExcludingVat = round(120.0 / (1 + $vatRate / 100), 2);

		return [
			'id' => (string)$eCashflow['id'],
			'missingTreatment' => $treatment,
			'missingAccount' => '108',
			'financialYear' => (string)$eFinancialYear['id'],
			'journalCode' => (string)$this->getJournalCode(-120.0)['id'],
			'paymentMethod' => (string)$this->getMethod()['id'],
			'paymentDate' => $eCashflow['date'],
			'date' => [0 => $eCashflow['date']],
			'accountNumber' => [0 => $account],
			'accountLabel' => [0 => \account\AccountLabelLib::pad($account)],
			'description' => [0 => 'Achat sans ticket'],
			'document' => [0 => ''],
			'thirdParty' => [0 => ''],
			'type' => [0 => \journal\Operation::DEBIT],
			'amount' => [0 => (string)$amountExcludingVat],
		] + ($hasVat ? [
			'vatRate' => [0 => (string)$vatRate],
			'vatValue' => [0 => (string)round(120.0 - $amountExcludingVat, 2)],
			'vatRule' => [0 => ($treatment === WithoutProofLib::CHARGE) ? \journal\Operation::VAT_STD_DEDUCTIBLE : ''],
		] : []);

	}

	/** Ce que la modification ajoute à la grille : le groupe, son opération bancaire et l'écriture de la ligne. */
	private function getUpdateInput(\bank\Cashflow $eCashflow): array {

		$hash = $this->getAllocationHash(\bank\CashflowLib::getById($eCashflow['id']));
		[$eOperation] = $this->splitAllocation(\journal\OperationLib::getByHash($hash));

		return ['hash' => $hash, 'cashflow' => (string)$eCashflow['id'], 'id' => [0 => (string)$eOperation['id']]];

	}

	private function getCashInput(\cash\Cash $eCash, array $input): array {

		return $input + [
			'id' => (string)$eCash['id'],
			'date' => $eCash['date'],
			'description' => $eCash['description'],
			'isWithoutProof' => WithoutProofLib::CHARGE,
			'accountNumber' => self::ACCOUNT_CHARGE,
			'amountIncludingVat' => '120',
		];

	}

	/** La ligne validée puis importée au journal. Rend le groupe de ses écritures. */
	private function importCash(\cash\Cash $eCash): string {

		\cash\CashLib::validateUntilDate($eCash['register'], $eCash['date']);

		$eStructure = $this->getStructureFull();
		$eStructure['eFinancialYear'] = \financialYear\FinancialYearLib::getByDate($eCash['date']);
		$eStructure['cFinancialYear'] = \financialYear\FinancialYearLib::getAll();

		\preaccounting\ImportLib::do($eStructure, 'cash', substr($eCash['date'], 0, 7).'-01', \cash\RegisterLib::getById($eCash['register']['id']));

		$hash = \cash\Cash::model()->whereId($eCash)->getValue('accountingHash');

		if($hash === NULL) {
			throw new \Exception('la ligne de caisse n\'est pas importée');
		}

		return $hash;

	}

	/** Ce que les comptes de cette classe portent au débit dans le groupe, leur crédit déduit. */
	private function getDebit(string $hash, string $class): float {

		$debit = 0.0;

		$cOperation = \journal\Operation::model()
			->select(['type', 'amount'])
			->whereHash($hash)
			->whereAccountLabel('LIKE', $class.'%')
			->getCollection();

		foreach($cOperation as $eOperation) {
			$debit += ($eOperation['type'] === \journal\Operation::DEBIT) ? $eOperation['amount'] : -$eOperation['amount'];
		}

		return round($debit, 2);

	}

	private function countAdvice(string $h): int {
		return substr_count(html_entity_decode($h, ENT_QUOTES), self::ADVICE);
	}

	private function getData(\Action $action): \stdClass {

		if($action instanceof \ViewAction === FALSE) {
			throw new \Exception('la page n\'affiche rien : '.$this->describe($action));
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

	}

	private function describe(\Action $action): string {
		return $action::class.' '.json_encode($this->getFails($action)).' '.$action->getMessage();
	}

	/** @return string[] */
	private function getFails(\Action $action): array {
		return ($action instanceof \FailAction) ? array_column(new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action)->get(), 1) : [];
	}

}
?>
