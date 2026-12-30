<?php
namespace journal;

/**
 * Au livre des recettes, une saisie à la main ne prend que les comptes du livre (`CashReceiptsBookLib::getClasses()`),
 * seule définition que lisent la saisie, la recherche de compte et le rangement en sections. Un compte de tiers,
 * une dotation ou une variation de stock s'y écrivaient et sortaient du livre sans que rien ne le dise.
 *
 * Depuis une opération bancaire, un versement se rapproche aussi au virement interne et à l'encaissement en cours.
 * Un apport ou un retrait de l'exploitant suit la forme juridique, comme la recherche de compte. La règle de TVA
 * suit le sens de la ligne. Une ligne déjà en base garde son compte et sa règle : un groupe posé avant que la
 * liste se resserre reste modifiable.
 *
 * Une structure en franchise ne facture pas de TVA et n'en déduit aucune (CGI, art. 293 B, I ; CGI, art. 293 E, I, repris
 * au 1er janvier 2027 par CIBS, art. L221-4, et CIBS, art. L233-21) : sa ligne est exonérée quelle que soit la règle
 * envoyée, et porte le montant payé, taxe comprise. Aucun cas ne juge ici la règle de sa livraison à soi-même, ni son
 * achat autoliquidé, dont elle peut devoir la TVA sans la déduire (CGI, art. 283, 2 ; repris au 1er janvier 2027 par
 * CIBS, art. L215-5).
 *
 * Décor : F1, celui de `BankFixtureTest`, l'exercice courant posé tour à tour dans chacun des quatre régimes, dans la
 * transaction du test.
 *
 * Lancement : dev/test package=journal file=CashReceiptsEntry
 */
class CashReceiptsEntryTest extends \bank\BankFixtureTest {

	/** Une société de la liste des formes juridiques (`\cash\CashSetting::SOCIETY_LEGAL_CATEGORIES`). */
	const LEGAL_CATEGORY_SARL = \structure\StructureSetting::CATEGORIE_JURIDIQUE_SARL;

	public function testTheBookReceivesItsAccountsOnly(): void {

		foreach(['60630000', '60221100', '70100000', '74000000', '21540000', '16400000', '46700000', '27500000', '512', '531'] as $account) {
			$this->assertTrue(CashReceiptsBookLib::acceptAccount($account, FALSE, FALSE, self::LEGAL_CATEGORY_SARL), $account.' est un compte du livre');
		}

		foreach(['40100000', '41100000', '58000000', '68110000', '78100000', '60300000', '71300000', '44571000', '28154000', '51210000', '53110000'] as $account) {
			$this->assertFalse(CashReceiptsBookLib::acceptAccount($account, FALSE, FALSE, self::LEGAL_CATEGORY_SARL), $account.' n\'est pas un compte du livre');
		}

		$this->assertFalse(CashReceiptsBookLib::acceptAccount('46200000', FALSE, FALSE, self::LEGAL_CATEGORY_SARL), 'le 462 n\'est pas reçu sur les encaissements');
		$this->assertTrue(CashReceiptsBookLib::acceptAccount('46200000', TRUE, FALSE, self::LEGAL_CATEGORY_SARL), 'il l\'est sur les débits, contre la cession livrée');

		foreach(['58000000', '51100000'] as $account) {
			$this->assertFalse(CashReceiptsBookLib::acceptAccount($account, FALSE, FALSE, self::LEGAL_CATEGORY_SARL), $account.' ne se saisit pas au livre journal');
			$this->assertTrue(CashReceiptsBookLib::acceptAccount($account, FALSE, TRUE, self::LEGAL_CATEGORY_SARL), $account.' se rapproche depuis la banque');
		}

		$this->assertTrue(CashReceiptsBookLib::acceptAccount('10800000', FALSE, FALSE, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL), 'une entreprise individuelle apporte au compte de l\'exploitant');

		foreach(['10100000', '45500000'] as $account) {
			$this->assertFalse(CashReceiptsBookLib::acceptAccount($account, FALSE, FALSE, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL), $account.' n\'est pas un compte d\'entreprise individuelle');
			$this->assertTrue(CashReceiptsBookLib::acceptAccount($account, FALSE, FALSE, self::LEGAL_CATEGORY_SARL), $account.' est un compte de société');
		}

		$this->assertFalse(CashReceiptsBookLib::acceptAccount('10800000', FALSE, FALSE, self::LEGAL_CATEGORY_SARL), 'une société n\'a pas de compte de l\'exploitant');

		// Une autre forme, ou aucune faute d'exercice, peut être une association, dont le 455 reçoit les fonds des
		// partenaires (ANC 2018-06, art. 333-2) : ni le compte de l'exploitant, ni le capital, ni le compte courant
		foreach([\structure\StructureSetting::CATEGORIE_JURIDIQUE_AUTRE, NULL] as $legalCategory) {
			foreach(['10800000', '10100000', '45500000'] as $account) {
				$this->assertFalse(CashReceiptsBookLib::acceptAccount($account, FALSE, FALSE, $legalCategory), $account.' n\'est pas reçu pour la forme '.($legalCategory ?? 'inconnue'));
			}
			$this->assertTrue(CashReceiptsBookLib::acceptAccount('16400000', FALSE, FALSE, $legalCategory), 'les autres comptes du livre le restent pour la forme '.($legalCategory ?? 'inconnue'));
		}

	}

	public function testTheBookFilesItsNewAccounts(): void {

		$this->assertEquals(CashReceiptsBookLib::OTHERS, CashReceiptsBookLib::getSection('10100000'), 'le capital est hors recettes et dépenses');
		$this->assertEquals(CashReceiptsBookLib::CONTRIBUTIONS, CashReceiptsBookLib::getOtherNature('10100000'), 'c\'est un apport');
		$this->assertEquals(CashReceiptsBookLib::OTHERS, CashReceiptsBookLib::getSection('16400000'), 'un emprunt est hors recettes et dépenses');
		$this->assertEquals(CashReceiptsBookLib::LOANS, CashReceiptsBookLib::getOtherNature('16400000'), 'il est rangé avec les prêts');

		foreach(['68110000', '78100000', '60310000', '71300000'] as $account) {
			$this->assertEquals(NULL, CashReceiptsBookLib::getSection($account), $account.' ne se range dans aucune section');
		}

	}

	public function testEachSectionOpensTheEntryInItsDirection(): void {

		$this->assertEquals(Operation::CREDIT, CashReceiptsBookLib::getSectionEntry(CashReceiptsBookLib::RECEIPTS)['type'], 'une recette s\'ouvre au crédit');
		$this->assertEquals(Operation::DEBIT, CashReceiptsBookLib::getSectionEntry(CashReceiptsBookLib::PURCHASES)['type'], 'une dépense au débit');
		$this->assertEquals(Operation::DEBIT, CashReceiptsBookLib::getSectionEntry(CashReceiptsBookLib::ASSETS)['type'], 'un investissement aussi');
		$this->assertEquals(NULL, CashReceiptsBookLib::getSectionEntry(CashReceiptsBookLib::OTHERS)['type'], 'hors recettes et dépenses, le sens se choisit');

		foreach(CashReceiptsBookLib::SECTIONS as $section) {
			foreach(CashReceiptsBookLib::getSectionEntry($section)['prefixes'] as $prefix) {
				$this->assertEquals($section, CashReceiptsBookLib::getSection(\account\AccountLabelLib::pad($prefix)), $section.' : le compte '.$prefix.' proposé à la saisie se range dans la section');
			}
		}

	}

	public function testTheVatRulesFollowTheDirection(): void {

		foreach([Operation::VAT_0_EXPORT, Operation::VAT_0_INTRACOM, Operation::VAT_HCA, Operation::VAT_STD_COLLECTED] as $rule) {
			$this->assertTrue(in_array($rule, CashReceiptsBookLib::VAT_RULES[Operation::CREDIT], TRUE), $rule.' est proposée à une recette');
			$this->assertFalse(in_array($rule, CashReceiptsBookLib::VAT_RULES[Operation::DEBIT], TRUE), $rule.' ne l\'est pas à une dépense');
		}

		foreach([Operation::VAT_AUTO_LIQUIDATION, Operation::VAT_NON_DEDUCTIBLE, Operation::VAT_STD_DEDUCTIBLE] as $rule) {
			$this->assertTrue(in_array($rule, CashReceiptsBookLib::VAT_RULES[Operation::DEBIT], TRUE), $rule.' est proposée à une dépense');
			$this->assertFalse(in_array($rule, CashReceiptsBookLib::VAT_RULES[Operation::CREDIT], TRUE), $rule.' ne l\'est pas à une recette');
		}

	}

	public function testEachRegimeTheManualEntryKeepsToTheBook(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat);

			$this->assertEquals($isCashReceipts, $this->isRefused('401', CashReceiptsBookLib::FROM_JOURNAL), $regime.' : un compte fournisseur saisi à la main');
			$this->assertEquals($isCashReceipts, $this->isRefused('6811', CashReceiptsBookLib::FROM_JOURNAL), $regime.' : une dotation saisie à la main');
			$this->assertEquals($isCashReceipts, $this->isRefused('58', CashReceiptsBookLib::FROM_JOURNAL), $regime.' : un virement interne saisi au livre journal');

			$this->assertFalse($this->isRefused('58', CashReceiptsBookLib::FROM_BANK), $regime.' : un virement interne rapproché depuis la banque');
			$this->assertFalse($this->isRefused('6063', CashReceiptsBookLib::FROM_JOURNAL), $regime.' : un achat');
			$this->assertFalse($this->isRefused('701', CashReceiptsBookLib::FROM_BANK), $regime.' : une vente');

			$this->assertFalse($this->isRefused('401', NULL), $regime.' : ce que le produit écrit lui-même passe');
			$this->assertFalse($this->isRefused('401', CashReceiptsBookLib::FROM_JOURNAL, '401'), $regime.' : une ligne en base garde son compte');
			$this->assertEquals($isCashReceipts, $this->isRefused('401', CashReceiptsBookLib::FROM_JOURNAL, '6063'), $regime.' : mais n\'en change pas pour un compte hors du livre');

		});

		$this->assertTrue(AlertUi::getError('Operation::accountNumber.cashReceipts', []) !== NULL, 'le refus a son message');

	}

	/**
	 * Par le chemin de la saisie (`OperationLib::prepareOperations()`) : un compte refusé à la création, et un
	 * groupe posé avant que la liste se resserre, qui se réenregistre sur son compte mais n'en prend pas un autre
	 * hors du livre. L'id de la ligne postée est relu dans le groupe, c'est lui qui rend le compte d'avant.
	 */
	public function testEachRegimeTheEntryPathKeepsToTheBook(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat);

			$this->assertEquals($isCashReceipts, $this->isRefusedByEntry('401', new Operation()), $regime.' : un compte fournisseur saisi à la création');
			$this->assertFalse($this->isRefusedByEntry('6063', new Operation()), $regime.' : un achat saisi à la création');

			$eOperation = $this->createSupplierLine();

			$this->assertFalse($this->isRefusedByEntry('401', $eOperation), $regime.' : la ligne en 401 se réenregistre sur son compte');

			$eOperation = $this->createSupplierLine();

			$this->assertEquals($isCashReceipts, $this->isRefusedByEntry('6811', $eOperation), $regime.' : elle ne passe pas sur une dotation');

		});

	}

	/** Un apport de l'exploitant s'écrit au compte que porte sa forme, comme le propose la recherche. */
	public function testEachRegimeTheEntryFollowsTheLegalForm(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat);

			$this->setLegalCategory(\structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

			$this->assertFalse($this->isRefused('108', CashReceiptsBookLib::FROM_JOURNAL), $regime.' : une entreprise individuelle saisit au compte de l\'exploitant');

			foreach(['101', '455'] as $account) {
				$this->assertEquals($isCashReceipts, $this->isRefused($account, CashReceiptsBookLib::FROM_JOURNAL), $regime.' : une entreprise individuelle en '.$account);
			}

			foreach([self::LEGAL_CATEGORY_SARL, \structure\StructureSetting::CATEGORIE_JURIDIQUE_SOCIETE_EN_PARTICIPATION] as $legalCategory) {

				$this->setLegalCategory($legalCategory);

				$this->assertEquals($isCashReceipts, $this->isRefused('108', CashReceiptsBookLib::FROM_JOURNAL), $regime.' : une société '.$legalCategory.' au compte de l\'exploitant');

				foreach(['101', '455'] as $account) {
					$this->assertFalse($this->isRefused($account, CashReceiptsBookLib::FROM_JOURNAL), $regime.' : une société '.$legalCategory.' en '.$account);
				}

			}

			// Une autre forme n'est ni l'entreprise individuelle ni une société de la liste (`\cash\CashSetting::SOCIETY_LEGAL_CATEGORIES`)
			$this->setLegalCategory(\structure\StructureSetting::CATEGORIE_JURIDIQUE_AUTRE);

			foreach(['108', '101', '455'] as $account) {
				$this->assertEquals($isCashReceipts, $this->isRefused($account, CashReceiptsBookLib::FROM_JOURNAL), $regime.' : une autre forme en '.$account);
			}

			$this->assertFalse($this->isRefused('164', CashReceiptsBookLib::FROM_JOURNAL), $regime.' : une autre forme garde les emprunts');

		});

	}

	/**
	 * La règle de TVA d'une saisie à la main suit le sens de la ligne (`CashReceiptsBookLib::VAT_RULES`), comme
	 * la liste du formulaire. Une non assujettie n'en choisit pas : la sienne est l'exonération, que rien ne refuse.
	 */
	public function testEachRegimeTheEntryVatRuleFollowsTheDirection(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');
			$isRefusable = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS and $hasVat);

			$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat);

			foreach([
				['une recette en TVA déductible', $isRefusable, Operation::CREDIT, Operation::VAT_STD_DEDUCTIBLE, CashReceiptsBookLib::FROM_JOURNAL, NULL],
				['une dépense en livraison à soi-même, depuis la banque', $isRefusable, Operation::DEBIT, Operation::VAT_HCA, CashReceiptsBookLib::FROM_BANK, NULL],
				['une recette en TVA collectée', FALSE, Operation::CREDIT, Operation::VAT_STD_COLLECTED, CashReceiptsBookLib::FROM_JOURNAL, NULL],
				['une dépense en TVA déductible', FALSE, Operation::DEBIT, Operation::VAT_STD_DEDUCTIBLE, CashReceiptsBookLib::FROM_JOURNAL, NULL],
				['ce que le produit écrit lui-même', FALSE, Operation::CREDIT, Operation::VAT_STD_DEDUCTIBLE, NULL, NULL],
				['une ligne en base, sur sa règle', FALSE, Operation::CREDIT, Operation::VAT_STD_DEDUCTIBLE, CashReceiptsBookLib::FROM_JOURNAL, Operation::VAT_STD_DEDUCTIBLE],
			] as [$case, $isRefused, $type, $vatRule, $manualFrom, $vatRuleBefore]) {

				[$errors, $eOperation] = $this->buildVatRule($type, $vatRule, $manualFrom, $vatRuleBefore);

				$this->assertEquals($isRefused ? ['Operation::vatRule.cashReceipts'] : [], $errors, $regime.' : '.$case.', ce qui est refusé');

				// La livraison à soi-même d'une non assujettie : seule l'absence de refus se juge
				if($isRefused === FALSE and ($hasVat or $vatRule !== Operation::VAT_HCA)) {
					$this->assertEquals($hasVat ? $vatRule : Operation::VAT_0, $eOperation['vatRule'], $regime.' : '.$case.', la règle retenue');
					$this->assertEquals($hasVat ? 20.0 : 0.0, $eOperation['vatRate'], $regime.' : '.$case.', le taux retenu');
				}

			}

		});

		$this->assertTrue(AlertUi::getError('Operation::vatRule.cashReceipts', []) !== NULL, 'le refus a son message');

	}

	/**
	 * Une recette et une dépense de 120 € rapprochées de leur opération bancaire. L'assujettie poste 100 € et 20 € de TVA,
	 * qui ont leur ligne en 4457 ou en 4456. La non assujettie n'a que le champ du montant, et y met ce qu'elle a payé ou
	 * reçu : la règle et le taux ajoutés à l'envoi ne changent rien à ces 120 €.
	 */
	public function testEachRegimeTheEntryRecordsThePaidAmount(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat);

			foreach([
				['7011', 120.00, Operation::VAT_STD_COLLECTED, '4457'],
				['6063', -120.00, Operation::VAT_STD_DEDUCTIBLE, '4456'],
			] as [$account, $amount, $vatRule, $vatAccount]) {

				$case = $regime.' : 120 € au '.$account;
				$eCashflow = $this->createBankCashflow(($amount > 0) ? \bank\Cashflow::CREDIT : \bank\Cashflow::DEBIT, $amount, 'Règlement du décor bancaire');

				$lastOperation = $this->getLastOperation();
				$fw = new \FailWatch();

				$this->allocate($eCashflow, $account, vat: ['vatRule' => $vatRule, 'vatRate' => 20.0, 'vatValue' => $hasVat ? 20.0 : 0.0]);

				$this->assertEquals([], array_column($fw->get(), 1), $case.', aucun refus');

				[$cOperationLine, $cOperationVat] = $this->getWrittenSince($lastOperation, $account);

				$this->assertEquals([$hasVat ? 100.0 : 120.0], $cOperationLine->getColumn('amount'), $case.', le montant enregistré');
				$this->assertEquals([$hasVat ? $vatRule : Operation::VAT_0], $cOperationLine->getColumn('vatRule'), $case.', la règle enregistrée');
				$this->assertEquals([$hasVat ? 20.0 : 0.0], $cOperationLine->getColumn('vatRate'), $case.', le taux enregistré');
				$this->assertEquals($hasVat ? [20.0] : [], $cOperationVat->getColumn('amount'), $case.', les lignes de TVA');

				if($hasVat) {
					$this->assertTrue($cOperationVat->notEmpty() and str_starts_with($cOperationVat->first()['accountNumber'], $vatAccount), $case.', la TVA est au '.$vatAccount);
				}

			}

		});

	}

	/**
	 * Un envoi qui sépare un montant hors taxe et une TVA, ce que l'écran d'une non assujettie ne propose pas. Refusé ou
	 * enregistré taxe comprise, le cas ne le juge pas : rien ne s'écrit, ou une ligne de 120 €, et aucune TVA.
	 */
	public function testEachRegimeAPostedVatIsNeverRecordedWithoutVat(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat);

			foreach([
				['7011', 120.00, Operation::VAT_STD_COLLECTED],
				['6063', -120.00, Operation::VAT_STD_DEDUCTIBLE],
			] as [$account, $amount, $vatRule]) {

				$case = $regime.' : 100 € et 20 € de TVA au '.$account;
				$eCashflow = $this->createBankCashflow(($amount > 0) ? \bank\Cashflow::CREDIT : \bank\Cashflow::DEBIT, $amount, 'Règlement du décor bancaire');

				$lastOperation = $this->getLastOperation();

				$this->allocate($eCashflow, $account, vat: ['vatRule' => $vatRule, 'vatRate' => 20.0, 'vatValue' => 20.0]);

				[$cOperationLine, $cOperationVat] = $this->getWrittenSince($lastOperation, $account);

				$this->assertEquals($hasVat ? [20.0] : [], $cOperationVat->getColumn('amount'), $case.', les lignes de TVA');

				if($hasVat) {
					$this->assertEquals([100.0], $cOperationLine->getColumn('amount'), $case.', le montant hors taxe');
				} else {
					$this->assertTrue($this->getLastOperation() === $lastOperation or $cOperationLine->getColumn('amount') === [120.0], $case.', rien d\'écrit, ou le montant payé');
				}

			}

		});

	}

	/**
	 * Par le chemin d'une opération bancaire (`doAllocate`, `bank/page/cashflow.p.php`, qui passe par
	 * `\bank\CashflowLib::allocate()`) : le virement interne s'y rapproche. Un compte fournisseur est refusé au livre des
	 * recettes, qui ne le prend pas, et en comptabilité à l'engagement, qui refuse de régler une dette qui n'y est pas
	 * écrite. Une comptabilité en trésorerie l'accepte (`CashflowLib::checkSupplierDebt()`), et le cas ne la joue pas.
	 * Le sens de la ligne est celui de l'opération. Le formulaire du livre le poste sans le montrer
	 * (`$isTypeFromCashflow`, `OperationWriteUi`), celui de la comptabilité le laisse choisir : un sens contraire
	 * déséquilibre l'écriture contre sa ligne de banque, et elle est refusée.
	 */
	public function testEachRegimeTheBankPathKeepsToTheBook(): void {

		$this->assertEquals(Operation::CREDIT, \bank\Cashflow::CREDIT, 'le sens d\'une opération vaut celui d\'une écriture');
		$this->assertEquals(Operation::DEBIT, \bank\Cashflow::DEBIT, 'au débit aussi');

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat);

			$eCashflow = $this->createBankCashflow(\bank\Cashflow::CREDIT, 30.00, 'Versement du décor bancaire');
			[$isRefused, $cOperation] = $this->allocate($eCashflow, '58');

			$this->assertFalse($isRefused, $regime.' : un virement interne se rapproche depuis la banque');

			$this->assertEquals(2, $cOperation->count(), $regime.' : la ligne s\'écrit avec sa contrepartie de banque');

			$eCashflow = $this->createBankCashflow(\bank\Cashflow::CREDIT, 30.00, 'Versement du décor bancaire');
			$fw = new \FailWatch();
			$this->allocate($eCashflow, '58', \bank\Cashflow::DEBIT);

			$this->assertTrue($fw->has('Operation::cashflow.unbalanced'), $regime.' : un sens contraire à celui de l\'opération est refusé');

			$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -30.00, 'Paiement du décor bancaire');
			$fw = new \FailWatch();
			$this->allocate($eCashflow, '401');

			$this->assertEquals(match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => ['Cashflow::allocate.supplierDebt'],
				\financialYear\FinancialYear::CASH_RECEIPTS => ['Operation::accountNumber.cashReceipts'],
			}, array_column($fw->get(), 1), $regime.' : les refus d\'un compte fournisseur rapproché depuis la banque, sans dette à régler');

		});

	}

	/**
	 * Attribue l'opération sur une ligne au compte donné, comme le formulaire de la banque la poste (`doAllocate`), dans
	 * le sens de l'opération sauf sens donné. La TVA de `$vat` se retire du montant de la ligne.
	 *
	 * @param array{vatRule?: string, vatRate?: float, vatValue?: float} $vat
	 * @return array{0: bool, 1: \Collection}
	 */
	private function allocate(\bank\Cashflow $eCashflow, string $accountNumber, ?string $type = NULL, array $vat = []): array {

		$eMethod = $this->getMethod();

		$_POST = [
			'journalCode' => $this->getJournalCode(($eCashflow['type'] === \bank\Cashflow::DEBIT) ? -1 : 1)['id'],
			'paymentMethod' => $eMethod['id'],
		];

		$fw = new \FailWatch();
		$cOperation = new \Collection();

		$input = [
			'financialYear' => $this->getFinancialYear()['id'],
			'cashflow' => $eCashflow['id'],
			'paymentMethod' => $eMethod['id'],
			'paymentDate' => $eCashflow['date'],
			'date' => [0 => $eCashflow['date']],
			'accountNumber' => [0 => $accountNumber],
			'accountLabel' => [0 => \account\AccountLabelLib::pad($accountNumber)],
			'description' => [0 => 'Rapprochement au livre (test)'],
			'document' => [0 => ''],
			'thirdParty' => [0 => ''],
			'type' => [0 => $type ?? $eCashflow['type']],
			'amount' => [0 => abs($eCashflow['amount']) - ($vat['vatValue'] ?? 0.0)],
			'vatRate' => [0 => (string)($vat['vatRate'] ?? 0)],
			'vatValue' => [0 => (string)($vat['vatValue'] ?? 0)],
		] + (isset($vat['vatRule']) ? ['vatRule' => [0 => $vat['vatRule']]] : []);

		// Un refus de la saisie sort par une FailAction, que la page rend sous le champ
		try {
			$cOperation = \bank\CashflowLib::allocate($this->eStructure, $eCashflow, $this->getFinancialYear(), $input, FALSE, $input);
		} catch(\FailAction) {
		}

		$_POST = [];

		return [$fw->has('Operation::accountNumber.cashReceipts'), $cOperation];

	}

	/** Une ligne en 401 comme le produit l'écrit lui-même, sans passer par la saisie. */
	private function createSupplierLine(): Operation {

		$eFinancialYear = $this->getFinancialYear();

		$id = OperationLib::createFromValues([
			'financialYear' => $eFinancialYear['id'],
			'date' => $eFinancialYear['startDate'],
			'accountNumber' => '401',
			'accountLabel' => \account\AccountLabelLib::pad('401'),
			'hash' => OperationLib::generateHash(JournalSetting::HASH_LETTER_WRITE),
			'description' => 'Ligne fournisseur posée avant la saisie (test)',
			'type' => Operation::CREDIT,
			'amount' => 12.00,
		]);

		return OperationLib::getById($id);

	}

	private function isRefusedByEntry(string $accountNumber, Operation $eOperation): bool {

		$eFinancialYear = $this->getFinancialYear();

		$input = [
			'financialYear' => $eFinancialYear['id'],
			'date' => [0 => $eFinancialYear['startDate']],
			'accountNumber' => [0 => $accountNumber],
			'accountLabel' => [0 => \account\AccountLabelLib::pad($accountNumber)],
			'description' => [0 => 'Saisie au livre (test)'],
			'type' => [0 => Operation::CREDIT],
			'amount' => [0 => 12.00],
		];

		if($eOperation->notEmpty()) {
			$input['hash'] = $eOperation['hash'];
			$input['id'] = [0 => $eOperation['id']];
		}

		$fw = new \FailWatch();

		// Un refus de la saisie sort par une FailAction, que la page rend sous le champ
		try {
			OperationLib::prepareOperations(\structure\Structure::getConnected(), $input, $eOperation->empty() ? 'create' : 'update', manualFrom: CashReceiptsBookLib::FROM_JOURNAL);
		} catch(\FailAction) {
		}

		return $fw->has('Operation::accountNumber.cashReceipts');

	}

	private function isRefused(string $accountNumber, ?string $manualFrom, ?string $accountNumberBefore = NULL): bool {

		$eFinancialYear = $this->getFinancialYear();

		$fw = new \FailWatch();

		$eOperation = new Operation([
			'manualFrom' => $manualFrom,
			'accountNumberBefore' => $accountNumberBefore,
		]);

		$eOperation->build(['financialYear', 'date', 'accountNumber'], [
			'financialYear' => $eFinancialYear['id'],
			'date' => $eFinancialYear['startDate'],
			'accountNumber' => $accountNumber,
		], new \PropertyList(origin: 'entry'));

		$this->assertTrue($fw->has('Operation::accountNumber.notExists') === FALSE, $accountNumber.' est au plan du décor');

		return $fw->has('Operation::accountNumber.cashReceipts');

	}

	/** @return array{0: string[], 1: Operation} Les refus de la ligne envoyée avec sa règle au taux de 20 %, puis la ligne */
	private function buildVatRule(string $type, string $vatRule, ?string $manualFrom, ?string $vatRuleBefore): array {

		$eFinancialYear = $this->getFinancialYear();

		$fw = new \FailWatch();

		$eOperation = new Operation([
			'manualFrom' => $manualFrom,
			'accountNumberBefore' => NULL,
			'vatRuleBefore' => $vatRuleBefore,
			'eOperationBefore' => new Operation(),
		]);

		$eOperation->build(['financialYear', 'date', 'accountNumber', 'type', 'vatRate', 'vatRule'], [
			'financialYear' => $eFinancialYear['id'],
			'date' => $eFinancialYear['startDate'],
			'accountNumber' => '6063',
			'type' => $type,
			'vatRate' => 20.0,
			'vatRule' => $vatRule,
		], new \PropertyList(origin: 'entry'));

		return [array_column($fw->get(), 1), $eOperation];

	}

	private function getLastOperation(): int {
		return Operation::model()->getValue(new \Sql('IFNULL(MAX(id), 0)', 'int'));
	}

	/**
	 * Les lignes écrites depuis `$lastOperation`, relues en base : l'élément que rend la saisie dit ce qu'elle a retenu,
	 * pas ce qui est écrit.
	 *
	 * @return \Collection[] Celles du compte, puis celles de TVA, déductible et collectée comprises
	 */
	private function getWrittenSince(int $lastOperation, string $accountNumber): array {

		$cOperation = Operation::model()
			->select(['accountNumber', 'amount', 'vatRule', 'vatRate'])
			->whereId('>', $lastOperation)
			->sort(['id' => SORT_ASC])
			->getCollection();

		return [
			$cOperation->find(fn(Operation $eOperation) => $eOperation['accountNumber'] === $accountNumber),
			$cOperation->find(fn(Operation $eOperation) => str_starts_with($eOperation['accountNumber'], '445')),
		];

	}

	private function setLegalCategory(int $legalCategory): void {

		// Sans build() : la forme juridique se lit au répertoire des entreprises, le cas ne lit que la saisie
		\financialYear\FinancialYear::model()->update($this->getFinancialYear(), ['legalCategory' => $legalCategory]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

}
?>
