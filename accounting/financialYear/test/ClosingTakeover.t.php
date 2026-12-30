<?php
namespace financialYear;

/**
 * La reprise des acomptes d'une finale s'importe avant la clôture : la clôture la réclame tant qu'elle manque et qu'un
 * geste de la structure peut la faire entrer, puis passe une fois l'import joué, l'avance soldée et la vente entière en
 * produit. Le décor et ses montants sont ceux de `\preaccounting\TakeoverFixtureTest`.
 *
 * Lancement : dev/test package=financialYear file=ClosingTakeover
 */
class ClosingTakeoverTest extends \preaccounting\TakeoverFixtureTest {

	private const string REFUSAL = 'FinancialYear::notClosedTakeoverImport';

	/** Un mois après l'envoi de la finale du décor : rien ne limite l'attente. */
	private const string AWAITED = '2027-01-20 12:00:00';

	/** Tenue, type, exigibilité de la TVA et assujettissement. */
	private const array KEEPINGS = [
		'trésorerie, TVA à l\'encaissement' => [FinancialYear::ACCOUNTING, FinancialYear::CASH, \structure\Configuration::CASH, TRUE],
		'trésorerie, TVA sur les débits' => [FinancialYear::ACCOUNTING, FinancialYear::CASH, \structure\Configuration::DEBIT, TRUE],
		'trésorerie, sans TVA' => [FinancialYear::ACCOUNTING, FinancialYear::CASH, \structure\Configuration::CASH, FALSE],
		'livre des recettes' => [FinancialYear::CASH_RECEIPTS, FinancialYear::CASH, \structure\Configuration::CASH, TRUE],
		'livre des recettes, sans TVA' => [FinancialYear::CASH_RECEIPTS, FinancialYear::CASH, \structure\Configuration::CASH, FALSE],
	];

	private const array ACCRUALS = [
		'engagement, TVA à l\'encaissement' => [FinancialYear::ACCOUNTING, FinancialYear::ACCRUAL, \structure\Configuration::CASH, TRUE],
		'engagement, TVA sur les débits' => [FinancialYear::ACCOUNTING, FinancialYear::ACCRUAL, \structure\Configuration::DEBIT, TRUE],
	];

	private const array ACCRUAL_WITHOUT_VAT = [
		'engagement, sans TVA' => [FinancialYear::ACCOUNTING, FinancialYear::ACCRUAL, \structure\Configuration::CASH, FALSE],
	];

	/**
	 * La reprise saisie à la main sous chaque tenue, une ligne par `[compte, sens, montant, taux, règle, TVA de la ligne]`. Les
	 * acomptes ont déjà déclaré leur base : leurs lignes sont hors champ. Sur les débits, la part du reste a son taux et sa TVA.
	 * Au 7011 : au plan agricole et au réel, la saisie refuse le 701 (`SaleBreakdownLib::isRefusedForJournal()`).
	 */
	private const array TAKEOVERS = [
		'trésorerie, TVA à l\'encaissement' => [
			['4191', \journal\Operation::DEBIT, 99.30, 0.0, \journal\Operation::VAT_HC],
			['7011', \journal\Operation::CREDIT, 90.00, 0.0, \journal\Operation::VAT_HC],
			['44587', \journal\Operation::CREDIT, 9.30],
		],
		'trésorerie, TVA sur les débits' => [
			['4191', \journal\Operation::DEBIT, 99.30, 0.0, \journal\Operation::VAT_HC],
			['7011', \journal\Operation::CREDIT, 90.00, 0.0, \journal\Operation::VAT_HC],
			['44587', \journal\Operation::CREDIT, 9.30],
		],
		'trésorerie, sans TVA' => [
			['4191', \journal\Operation::DEBIT, 99.30],
			['7011', \journal\Operation::CREDIT, 99.30],
		],
		'engagement, TVA à l\'encaissement' => [
			['4191', \journal\Operation::DEBIT, 99.30, 0.0, \journal\Operation::VAT_HC],
			['411', \journal\Operation::DEBIT, 66.20],
			['7011', \journal\Operation::CREDIT, 150.00, 0.0, \journal\Operation::VAT_HC],
			['44587', \journal\Operation::CREDIT, 9.30],
			['44588', \journal\Operation::CREDIT, 6.20],
		],
		'engagement, TVA sur les débits' => [
			['4191', \journal\Operation::DEBIT, 99.30, 0.0, \journal\Operation::VAT_HC],
			['411', \journal\Operation::DEBIT, 66.20],
			['7011', \journal\Operation::CREDIT, 90.00, 0.0, \journal\Operation::VAT_HC],
			['44587', \journal\Operation::CREDIT, 9.30],
			['7011', \journal\Operation::CREDIT, 40.00, 5.5, NULL, 2.20],
			['7011', \journal\Operation::CREDIT, 20.00, 20.0, NULL, 4.00],
		],
		'engagement, sans TVA' => [
			['4191', \journal\Operation::DEBIT, 99.30],
			['411', \journal\Operation::DEBIT, 66.20],
			['7011', \journal\Operation::CREDIT, 165.50],
		],
		'livre des recettes' => [['7011', \journal\Operation::CREDIT, 90.00, 0.0, \journal\Operation::VAT_HC]],
		'livre des recettes, sans TVA' => [['7011', \journal\Operation::CREDIT, 99.30]],
	];

	/** Les bases et la taxe de chaque taux, les opérations non imposables, les régularisations et la taxe à déduire. */
	private const array BOXES = ['0105-base', '0105', '0207-base', '0207', '0033', '0039', '0059'];

	/** Ce que déclare le reste dû de 66,20 : 42,20 à 5,5 % et 24,00 à 20 %. */
	private const array REST = ['0105-base' => 40.00, '0105' => 2.20, '0207-base' => 20.00, '0207' => 4.00];

	/** Le résultat de 2025 du décor est affecté, sans quoi la clôture de 2026 serait refusée pour lui. */
	protected function restart(): void {

		parent::restart();

		\journal\Operation::model()
			->whereFinancialYear($this->year())
			->whereAccountLabel('LIKE', \account\AccountSetting::RESULT_CLASS.'%')
			->update(['accountLabel' => \account\AccountLabelLib::pad('110')]);

	}

	/** Refusée, importée, puis clôturée : en trésorerie, la créance du reste dû n'est proposée qu'après l'import. */
	public function testTheClosingWaitsForTheTakeover(): void {

		foreach(self::KEEPINGS as $name => $keeping) {
			foreach([FALSE, TRUE] as $isElectronic) {
				foreach(['due' => self::DUE, 'soldée' => self::COVERED] as $case => $amounts) {

					$hasVat = $keeping[3];
					$isBook = ($keeping[0] === FinancialYear::CASH_RECEIPTS);
					$label = $name.' / finale '.($isElectronic ? 'électronique' : 'papier').' '.$case;

					$this->keeping = $keeping;
					$this->restart();
					$eDocumentFinal = $this->play($hasVat, [$isElectronic, $isElectronic], $isElectronic, $amounts);
					$this->setClock('2027-01-05 12:00:00');

					$this->assertRefused($eDocumentFinal, round(array_sum($amounts), 2), $label);

					if($isBook === FALSE) {

						$check = $this->getChecks()['accrual'];

						$this->assertEquals([], $this->getCandidates($eDocumentFinal), $label.' : la créance n\'est pas proposée');
						$this->assertEquals(ClosingLib::STATUS_WATCH, $check['status'], $label.' : le point des créances reste à voir');
						$this->assertEquals(1, preg_match_all('/\b'.preg_quote($eDocumentFinal['number'], '/').'\b/', $this->renderPage()), $label.' : la page nomme la finale une seule fois');
						$this->assertFalse($this->isNothingDue(), $label.' : la finale est due, l\'écran ne dit pas le contraire');

					}

					$this->import('2026-12-01');

					$this->assertFalse(array_key_exists('takeoverImport', $this->getChecks()), $label.' : plus rien à importer');

					if($isBook === FALSE) {
						$this->assertTrue($this->isNothingDue(), $label.' : sans reprise à importer ni pièce due, l\'écran le dit');
					}

					$this->assertEquals([0.0, 0.0], array_slice($this->getSettled(), 0, 2), $label.' : l\'avance est soldée');

					$candidates = $this->getCandidates($eDocumentFinal);
					$this->assertEquals(($isBook === FALSE and $case === 'due') ? [66.20] : [], array_column($candidates, 'amountIncludingVat'), $label.' : le reste dû est à constater');
					$this->accrue($candidates);

					$this->assertClosed($label);

					$sold = $hasVat ? 150.00 : 165.50;

					// Au livre, le reste dû entre à son règlement
					if($isBook and $case === 'due') {
						$sold = $hasVat ? 90.00 : 99.30;
					}

					$this->assertEquals($sold, $this->getSettled()[2], $label.' : la vente est en produit');

				}
			}
		}

	}

	/**
	 * Des acomptes papier, importés en mai, partent ensuite par la plateforme, et la finale qui les cite en revient avant l'un
	 * d'eux. Celui-là se lit par sa facture de vente : la clôture réclame la reprise sans l'attendre, l'import l'écrit, et son
	 * retour n'y ajoute rien.
	 */
	public function testADepositHasNotReturnedFromThePlatform(): void {

		foreach(self::KEEPINGS as $name => $keeping) {
			foreach(['due' => self::DUE, 'soldée' => self::COVERED] as $case => $amounts) {

				$hasVat = $keeping[3];
				$amount = round(array_sum($amounts), 2);
				$label = $name.' / finale '.$case;

				$this->keeping = $keeping;
				$this->restart();

				$this->setClock('2026-05-10 12:00:00');
				$eSale = $this->createSold($hasVat);
				$deposits = array_map(fn(float $amount) => $this->createDeposit($eSale, $amount, FALSE), $amounts);
				$this->import('2026-05-01');

				[$eInvoicingDeposit, ] = array_map(fn(\selling\Invoice $eInvoice) => $this->transmit($eInvoice), $deposits);
				$this->setReturned($eInvoicingDeposit, NULL);
				$eInvoicingFinal = $this->createFinal($eSale, TRUE);
				$this->setClock('2027-01-05 12:00:00');

				$this->assertEquals([1, 1], $this->getDecember(), $label.' : la reprise est à importer, à la synthèse et au mois');
				$this->assertTrue($this->isReported($eInvoicingFinal), $label.' : le relevé nomme la finale');
				$this->assertRefused($eInvoicingFinal, $amount, $label);
				$this->import('2026-12-01');
				$this->assertEquals([0.0, 0.0, $hasVat ? (($case === 'due') ? 90.00 : 150.00) : $amount], $this->getSettled(), $label.' : l\'avance est soldée au produit');

				$count = $this->countOperations();
				$this->setReturned($eInvoicingDeposit, '2026-05-10');

				$this->assertFalse($this->isReported($eInvoicingFinal), $label.' : l\'acompte revenu, le relevé ne nomme plus la finale');
				$this->assertFalse(array_key_exists('takeoverImport', $this->getChecks()), $label.' : la clôture ne la réclame plus');
				$this->import('2026-12-01');
				$this->assertEquals($count, $this->countOperations(), $label.' : son retour n\'écrit rien');

			}
		}

	}

	/**
	 * Une finale partie n'a ni date ni lignes avant son retour : l'import et le relevé ne la lisent pas encore. La clôture la
	 * réclame avec son statut sur la plateforme, puis avec le mois à importer une fois qu'elle est revenue. Au livre des
	 * recettes, elle passe.
	 */
	public function testAFinalHasNotReturnedFromThePlatform(): void {

		foreach(self::KEEPINGS as $name => $keeping) {
			foreach(['due' => self::DUE, 'soldée' => self::COVERED] as $case => $amounts) {

				$hasVat = $keeping[3];
				$isBook = ($keeping[0] === FinancialYear::CASH_RECEIPTS);
				$amount = round(array_sum($amounts), 2);
				$label = $name.' / finale '.$case;

				$this->keeping = $keeping;
				$this->restart();
				$eInvoicingFinal = $this->play($hasVat, [FALSE, FALSE], TRUE, $amounts);

				// La plateforme rend un statut avant le contenu, et aucun juste après l'envoi
				$this->setReturned($eInvoicingFinal, NULL, ($case === 'due') ? NULL : \invoicing\InvoicingSetting::STATUS_API_VALIDATED);
				$this->setClock(self::AWAITED);

				$this->assertEquals([0, 0], $this->getDecember(), $label.' : rien à importer, ni à la synthèse ni au mois');
				$this->assertFalse($this->isReported($eInvoicingFinal), $label.' : absente du relevé, qui ne s\'arrête pas');

				if($isBook) {
					$this->assertFalse(array_key_exists('takeoverImport', $this->getChecks()), $label.' : la clôture ne la réclame pas');
					$this->assertClosed($label);
					continue;
				}

				$this->assertAwaited($eInvoicingFinal, $amount, $label);
				$this->assertNotClosed(self::REFUSAL, $label);
				$this->assertFalse($this->isNothingDue(), $label.' : le point des créances ne dit pas que rien n\'est dû');

				$this->setReturned($eInvoicingFinal, '2026-12-20', \invoicing\InvoicingSetting::STATUS_RECEIVED);

				$this->assertTrue($this->isReported($eInvoicingFinal), $label.' : revenue, le relevé la nomme');
				$this->assertRefused($eInvoicingFinal, $amount, $label);

				$this->import('2026-12-01');
				$this->accrue($this->getCandidates($eInvoicingFinal));
				$this->assertClosed($label);

				// Sur les débits, la créance de 66,20 constatée met la TVA du reste au 44587 (`ClosingAccrualLib::getVatLabels()`)
				$accruedVat = ($label === 'trésorerie, TVA sur les débits / finale due') ? 6.20 : 0.0;

				$this->assertEquals([0.0, $accruedVat, $hasVat ? 150.00 : 165.50], $this->getSettled(), $label.' : la vente est en produit');

			}
		}

	}

	/**
	 * L'acompte réglé au cahier est déjà en vente et son avoir est au débit du 4191 : la reprise de la finale crédite le 4191 de
	 * ces 10,00. Avant comme après son retour de la plateforme, la clôture en dit le montant sans signe.
	 */
	public function testAnAwaitedFinalTakesOverARefundedDeposit(): void {

		foreach([
			'trésorerie, TVA à l\'encaissement' => 18.31,
			'trésorerie, sans TVA' => 20.00,
			'engagement, TVA à l\'encaissement' => 45.38,
		] as $label => $sold) {

			$this->restartUndeclared($label);
			$hasVat = $this->keeping[3];
			$this->setClock('2026-11-10 12:00:00');
			$eSale = $this->createDepositSale($hasVat);
			$eInvoiceDeposit = $this->createDepositPaidInRegister($eSale, 30.00);
			$this->transmit($eInvoiceDeposit);
			$this->returnCreditNote($this->transmit($this->createCreditNote($eInvoiceDeposit, 10.00)));
			$this->importCash();
			$this->import('2026-11-01');

			$this->setClock('2026-12-20 12:00:00');
			$eInvoicingFinal = $this->createElectronicFinal($eSale);
			$this->setReturned($eInvoicingFinal, NULL);
			$this->setClock(self::AWAITED);
			\cash\RegisterLib::close(\cash\RegisterLib::getById($this->getRegister()['id']), '2026-12-31');

			$this->assertAwaited($eInvoicingFinal, 10.00, $label);
			$this->assertNotClosed(self::REFUSAL, $label);

			$this->setReturned($eInvoicingFinal, '2026-12-20');

			// À l'engagement, la finale revenue est à importer comme toute facture, et ce point ne la compte plus
			$cDocumentTakeover = $this->getChecks()['takeoverImport']['cDocumentTakeover'] ?? new \Collection();
			$this->assertEquals(str_starts_with($label, 'engagement') ? [] : [10.00], array_column($cDocumentTakeover->getColumn('takeover'), 'amount'), $label.' : revenue, le même montant');

			$this->import('2026-12-01');
			$this->assertFalse(array_key_exists('takeoverImport', $this->getChecks()), $label.' : importée, elle n\'est plus réclamée');
			$this->assertClosed($label);
			$this->assertEquals([0.0, 0.0, $sold], $this->getSettled(), $label.' : l\'avance est soldée, le produit est juste');

		}

	}

	/**
	 * À l'engagement, la pièce de la finale porte la vente et la reprise : elle manque aussi tant que la finale n'est pas
	 * revenue, sauf quand la structure l'a importée avant l'envoi.
	 */
	public function testAnAccrualYearWaitsForAFinalOnThePlatform(): void {

		foreach([\structure\Configuration::DEBIT, \structure\Configuration::CASH] as $vatChargeability) {

			$label = 'engagement / '.$vatChargeability;

			$this->keeping = [FinancialYear::ACCOUNTING, FinancialYear::ACCRUAL, $vatChargeability, TRUE];
			$this->restart();
			$eInvoicingFinal = $this->play(TRUE, [FALSE, FALSE], TRUE, self::COVERED);
			$this->setReturned($eInvoicingFinal, NULL);
			$this->setClock(self::AWAITED);

			$this->assertAwaited($eInvoicingFinal, 165.50, $label);
			$this->assertNotClosed(self::REFUSAL, $label);

			$this->setReturned($eInvoicingFinal, '2026-12-20');
			$this->import('2026-12-01');
			$this->assertClosed($label);
			$this->assertEquals([0.0, 0.0, 150.00], $this->getSettled(), $label.' : l\'avance est soldée, la vente est en produit');

			$this->restart();
			$eInvoiceFinal = $this->play(TRUE, [FALSE, FALSE], FALSE, self::COVERED);
			$this->import('2026-12-01');
			$this->setReturned($this->transmit($eInvoiceFinal), NULL);
			$this->setClock(self::AWAITED);

			$this->assertFalse(array_key_exists('takeoverImport', $this->getChecks()), $label.' : importée avant l\'envoi, elle n\'est pas réclamée');
			$this->assertClosed($label.' / importée avant l\'envoi');

		}

	}

	/**
	 * Quand la plateforme ne rend pas la finale, la structure saisit la reprise elle-même, sous le numéro que l'import lui
	 * donnerait : la clôture passe, et la finale revenue ensuite, réglée en janvier, ne compte pas la vente deux fois. Au livre
	 * d'une micro-entreprise, où l'acompte reste une avance, rien n'est refusé, et elle saisit la seule recette.
	 *
	 * Les acomptes ont déjà déclaré leurs 90,00 et 9,30 : aucune case de décembre ne bouge, sauf sur les débits à l'engagement,
	 * où le reste est dû dès la finale. Il est déclaré une fois, en décembre ou en janvier. Pour la taxe ADAR,
	 * la base que l'écran suggère compte la vente entière, le facturé non encaissé compris.
	 */
	public function testTheTakeoverIsEnteredByHand(): void {

		$settledInCash = ['4191' => 0.0, '44587' => 0.0, '70' => 60.00, '44571' => 6.20, '44588' => 0.0];

		foreach([
			'trésorerie, TVA à l\'encaissement' => [[0.0, 0.0, 90.00], [], self::REST, $settledInCash],
			'trésorerie, TVA sur les débits' => [[0.0, 0.0, 90.00], [], self::REST, $settledInCash],
			'trésorerie, sans TVA' => [[0.0, 0.0, 99.30], [], [], ['4191' => 0.0, '70' => 66.20]],
			'engagement, TVA à l\'encaissement' => [[0.0, 0.0, 150.00], [], self::REST, ['4191' => 0.0, '44587' => 0.0, '70' => 0.0, '44571' => 6.20, '44588' => -6.20, '411' => 66.20]],
			'engagement, TVA sur les débits' => [[0.0, 0.0, 150.00], self::REST, [], ['4191' => 0.0, '44587' => 0.0, '70' => 0.0, '44571' => 0.0, '44588' => 0.0, '411' => 66.20]],
			'engagement, sans TVA' => [[0.0, 0.0, 165.50], [], [], ['4191' => 0.0, '70' => 0.0, '411' => 66.20]],
			'livre des recettes' => [[99.30, -9.30, 90.00], [], self::REST, $settledInCash],
			'livre des recettes, sans TVA' => [[99.30, 0.0, 99.30], [], [], ['4191' => 0.0, '70' => 66.20]],
		] as $label => [$settled, $december, $january, $next]) {

			$this->restartUndeclared($label);
			$hasVat = $this->keeping[3];
			$isBook = ($this->keeping[0] === FinancialYear::CASH_RECEIPTS);

			if($isBook) {
				// Sans build() : le décor pose le régime d'un exercice qui a déjà des écritures
				FinancialYear::model()->whereStartDate('IN', ['2026-01-01', '2027-01-01'])->update(['taxSystem' => FinancialYear::MICRO_ENTREPRISE]);
				FinancialYearLib::deleteCache($this->eStructure);
			}

			$eInvoicingFinal = $this->play($hasVat, [FALSE, FALSE], TRUE, self::DUE);
			$this->setReturned($eInvoicingFinal, NULL);
			$this->setClock(self::AWAITED);

			if($isBook) {
				$this->assertEquals([$settled[0], $settled[1], 0.0], $this->getSettled(), $label.' : sans saisie, aucune recette');
			} else {
				$this->assertNotClosed(self::REFUSAL, $label);
			}

			$boxes = $hasVat ? $this->getBoxes('2026-12') : [];
			$taxableBase = \vat\AdarLib::getTaxableBase($this->year());

			$this->enter(self::TAKEOVERS[$label], $eInvoicingFinal['number'].\preaccounting\FecTakeoverLib::DOCUMENT_SUFFIX);

			if($hasVat) {
				$this->assertBoxes($boxes, '2026-12', $december, $label);
			}

			$this->assertEquals($settled[2], round(\vat\AdarLib::getTaxableBase($this->year()) - $taxableBase, 2), $label.' : la base de la taxe ADAR');

			$this->assertFalse(array_key_exists('takeoverImport', $this->getChecks()), $label.' : la reprise saisie, la finale n\'est pas réclamée');
			$this->assertClosed($label);
			$this->assertEquals($settled, $this->getSettled(), $label.' : 2026');

			$boxes = $hasVat ? $this->getBoxes('2027-01') : [];

			$this->setReturned($eInvoicingFinal, '2026-12-20');
			$this->payFinal($eInvoicingFinal, 66.20);
			$this->import('2027-01-01');

			if($hasVat) {
				$this->assertBoxes($boxes, '2027-01', $january, $label);
			}

			$this->assertNextYear($next, $label.' : le reste seul');

		}

	}

	/**
	 * En trésorerie, une fois la reprise saisie à la main, le reste dû n'est plus proposé au point des créances : la structure
	 * l'y ajoute elle-même. 2026 a la vente entière, et la TVA du reste n'est déclarée qu'à son règlement, en janvier.
	 */
	public function testTheReceivableOfTheRestIsAddedByHand(): void {

		foreach([
			'trésorerie, TVA à l\'encaissement' => [60.00, 6.20, [0.0, 6.20, 150.00], self::REST, ['4191' => 0.0, '44587' => 0.0, '70' => 60.00, '44571' => 6.20]],
			'trésorerie, sans TVA' => [66.20, 0.0, [0.0, 0.0, 165.50], [], ['4191' => 0.0, '70' => 66.20]],
		] as $label => [$amount, $vat, $settled, $january, $next]) {

			$this->restartUndeclared($label);
			$hasVat = $this->keeping[3];
			$eInvoicingFinal = $this->play($hasVat, [FALSE, FALSE], TRUE, self::DUE);
			$this->setReturned($eInvoicingFinal, NULL);
			$this->setClock(self::AWAITED);
			$this->enter(self::TAKEOVERS[$label], $eInvoicingFinal['number'].\preaccounting\FecTakeoverLib::DOCUMENT_SUFFIX);

			$this->assertEquals([[], TRUE], [$this->getCandidates($eInvoicingFinal), $this->isNothingDue()], $label.' : témoin, l\'écran ne propose pas le reste dû');

			$boxes = $hasVat ? $this->getBoxes('2026-12') : [];
			$fw = new \FailWatch();

			$manualCandidates = ClosingAccrualLib::getManualCandidates($this->year(), \account\AccountLib::deferred($this->structure(), $this->year()), $hasVat, [], [
				'manual' => ['1'],
				'family' => [ClosingAccrualLib::FAMILY_CUSTOMER],
				'thirdParty' => [$this->getThirdParty()['id']],
				'document' => [$eInvoicingFinal['number']],
				'accountNumber' => ['7011'],
				'amount' => [(string)$amount],
				'vat' => [(string)$vat],
			]);

			$this->assertEquals([], $fw->get(), $label.' : la ligne est acceptée');
			$this->accrue([], $manualCandidates);

			if($hasVat) {
				$this->assertBoxes($boxes, '2026-12', [], $label);
			}

			$this->assertClosed($label);
			$this->assertEquals($settled, $this->getSettled(), $label.' : 2026, la vente entière');

			$boxes = $hasVat ? $this->getBoxes('2027-01') : [];

			$this->setReturned($eInvoicingFinal, '2026-12-20');
			$this->payFinal($eInvoicingFinal, 66.20);
			$this->import('2027-01-01');

			if($hasVat) {
				$this->assertBoxes($boxes, '2027-01', $january, $label);
			}

			$this->assertNextYear($next, $label.' : 2027, avant l\'extourne de la créance');

		}

	}

	/**
	 * La finale dont la reprise est saisie à la main est rejetée après la clôture, et réglée quand même en janvier : l'import du
	 * règlement compte 60,00 de vente et 6,20 de taxe une seconde fois. La structure les retire à la main. Quand la taxe du
	 * reste attendait ce règlement, elle reste due. Sur les débits, décembre l'a déclarée : elle est retirée des cases de
	 * janvier, ou, janvier déposé, d'une pièce à part de février qu'aucune case ne lit et que la structure reporte en ligne 2C.
	 * Sans TVA, ce sont 66,20 de vente.
	 */
	public function testARejectedFinalIsPaidAfterTheClosing(): void {

		$twice = ['70' => 60.00, '44571' => 6.20, '44588' => 0.0, '411' => 0.0];
		$cash = [['7011', \journal\Operation::DEBIT, 60.00, 0.0, \journal\Operation::VAT_HC], ['44588', \journal\Operation::DEBIT, 6.20], ['411', \journal\Operation::CREDIT, 66.20]];
		$debit = [['7011', \journal\Operation::DEBIT, 40.00, 5.5, NULL, 2.20], ['7011', \journal\Operation::DEBIT, 20.00, 20.0, NULL, 4.00], ['411', \journal\Operation::CREDIT, 66.20]];
		$declared = [['7011', \journal\Operation::DEBIT, 66.20, 0.0, \journal\Operation::VAT_HC], ['411', \journal\Operation::CREDIT, 66.20]];
		$withoutVat = [['7011', \journal\Operation::DEBIT, 66.20], ['411', \journal\Operation::CREDIT, 66.20]];
		$excess = [['44571', \journal\Operation::DEBIT, 6.20], ['7011', \journal\Operation::CREDIT, 6.20, 0.0, \journal\Operation::VAT_HC]];

		foreach([
			['engagement, TVA à l\'encaissement', 'janvier ouvert', '2027-01-20', $twice, [$cash], self::REST, ['70' => 0.0, '44571' => 6.20, '44588' => -6.20, '411' => 66.20]],
			['engagement, TVA sur les débits', 'janvier ouvert', '2027-01-20', $twice, [$debit], [], ['70' => 0.0, '44571' => 0.0, '44588' => 0.0, '411' => 66.20]],
			['engagement, TVA sur les débits', 'janvier déposé', '2027-02-01', $twice, [$declared, $excess], [], ['70' => 0.0, '44571' => 0.0, '44588' => 0.0, '411' => 66.20]],
			['engagement, sans TVA', 'janvier ouvert', '2027-01-20', ['70' => 66.20, '411' => 0.0], [$withoutVat], [], ['70' => 0.0, '411' => 66.20]],
		] as [$name, $case, $date, $witness, $pieces, $moved, $next]) {

			$label = $name.', '.$case;
			$isDeclared = ($case === 'janvier déposé');

			$this->restartUndeclared($name);
			$hasVat = $this->keeping[3];
			$eInvoicingFinal = $this->play($hasVat, [FALSE, FALSE], TRUE, self::DUE);
			$this->setReturned($eInvoicingFinal, NULL);
			$this->setClock(self::AWAITED);
			$this->enter(self::TAKEOVERS[$name], $eInvoicingFinal['number'].\preaccounting\FecTakeoverLib::DOCUMENT_SUFFIX);
			$this->assertClosed($label);

			$boxes = $hasVat ? $this->getBoxes('2027-01') : [];

			$this->setReturned($eInvoicingFinal, '2026-12-20', \invoicing\InvoicingSetting::STATUS_REJECTED_BY_PLATFORM);
			$this->payFinal($eInvoicingFinal, 66.20);
			$this->import('2027-01-01');

			$this->assertNextYear($witness, $label.' : témoin, la vente du reste une seconde fois');

			if($isDeclared) {
				$this->declare('2027-01-01', '2027-01-31');
				$this->setClock('2027-02-05 12:00:00');
				$boxes = $this->getBoxes('2027-02');
			}

			foreach($pieces as $lines) {
				$this->enter($lines, $eInvoicingFinal['number'], $date);
			}

			if($hasVat) {
				$this->assertBoxes($boxes, substr($date, 0, 7), $moved, $label);
			}

			$this->assertNextYear($next, $label.' : la vente une fois');

		}

	}

	/**
	 * Le règlement noté à la main d'une finale rejetée n'entre pas en comptabilité : la reprise saisie en décembre, la structure
	 * saisit aussi l'encaissement du reste, à sa date. En trésorerie, il a la vente et sa TVA. À l'engagement, la reprise a déjà
	 * la vente entière : il solde le client, et la TVA à l'encaissement devient exigible, un taux par ligne.
	 */
	public function testAPaymentNotedByHandIsEnteredByHand(): void {

		foreach([
			'trésorerie, TVA à l\'encaissement' => [
				[['7011', \journal\Operation::CREDIT, 40.00, 5.5, NULL, 2.20], ['7011', \journal\Operation::CREDIT, 20.00, 20.0, NULL, 4.00]],
				self::REST,
				['70' => 60.00, '44571' => 6.20, '44588' => 0.0, '411' => 0.0],
			],
			'engagement, TVA à l\'encaissement' => [
				[['411', \journal\Operation::CREDIT, 66.20], ['44588', \journal\Operation::DEBIT, 6.20], ['44571', \journal\Operation::CREDIT, 2.20, 5.5], ['44571', \journal\Operation::CREDIT, 4.00, 20.0]],
				self::REST,
				['70' => 0.0, '44571' => 6.20, '44588' => -6.20, '411' => 66.20],
			],
			'engagement, TVA sur les débits' => [
				[['411', \journal\Operation::CREDIT, 66.20]],
				[],
				['70' => 0.0, '44571' => 0.0, '44588' => 0.0, '411' => 66.20],
			],
		] as $label => [$lines, $moved, $next]) {

			$this->restartUndeclared($label);
			$eInvoicingFinal = $this->play(TRUE, [FALSE, FALSE], TRUE, self::DUE);
			$this->setReturned($eInvoicingFinal, '2026-12-20', \invoicing\InvoicingSetting::STATUS_REJECTED_BY_PLATFORM);
			$this->setClock(self::AWAITED);
			$this->createPaymentOnInvoicing($eInvoicingFinal, 66.20, new \bank\Cashflow());
			$this->enter(self::TAKEOVERS[$label], $eInvoicingFinal['number'].\preaccounting\FecTakeoverLib::DOCUMENT_SUFFIX);
			$this->assertClosed($label);

			$boxes = $this->getBoxes('2027-01');
			$count = $this->countOperations();

			$this->import('2027-01-01');
			$this->assertEquals($count, $this->countOperations(), $label.' : témoin, le règlement noté à la main n\'entre pas');

			$this->enter([['512', \journal\Operation::DEBIT, 66.20], ...$lines], $eInvoicingFinal['number'], '2027-01-20');

			$this->assertBoxes($boxes, '2027-01', $moved, $label);
			$this->assertNextYear($next, $label.' : le reste encaissé');

		}

	}

	/**
	 * La finale que la plateforme a rejetée, et qu'un règlement noté à la main empêche d'annuler, ne retient aucune clôture :
	 * une facture rejetée n'est pas attendue.
	 */
	public function testARejectedFinalWithAPaymentIsNotClaimed(): void {

		foreach([
			'trésorerie' => self::KEEPINGS['trésorerie, TVA à l\'encaissement'],
			'engagement' => [FinancialYear::ACCOUNTING, FinancialYear::ACCRUAL, \structure\Configuration::CASH, TRUE],
		] as $name => $keeping) {
			foreach(['avec son contenu' => '2026-12-20', 'sans son contenu' => NULL] as $case => $date) {

				$label = $name.', rejetée '.$case;

				$this->keeping = $keeping;
				$this->restart();
				$eInvoicingFinal = $this->play(TRUE, [FALSE, FALSE], TRUE, self::DUE);
				$this->setReturned($eInvoicingFinal, $date, \invoicing\InvoicingSetting::STATUS_REJECTED_BY_PLATFORM);

				$this->assertTrue(\selling\InvoiceLib::getById($eInvoicingFinal['invoice']['id'])->acceptCancelRefused(), $label.' : sans règlement, elle s\'annule');
				$this->createPaymentOnInvoicing($eInvoicingFinal, 66.20, new \bank\Cashflow());
				$this->assertFalse(\selling\InvoiceLib::getById($eInvoicingFinal['invoice']['id'])->acceptCancelRefused(), $label.' : son règlement l\'en empêche');

				$this->setClock(self::AWAITED);

				$this->assertFalse(array_key_exists('takeoverImport', $this->getChecks()), $label.' : elle n\'est pas réclamée');
				$this->assertClosed($label);

			}
		}

	}

	/** Un exercice rouvert attend la finale comme à la clôture, même quand la structure confirme la refermeture. */
	public function testAReopenedYearWaitsForAFinalOnThePlatform(): void {

		$this->keeping = self::KEEPINGS['trésorerie, TVA à l\'encaissement'];
		$this->restart();
		$this->setReturned($this->play(TRUE, [FALSE, FALSE], TRUE, self::COVERED), NULL);
		$this->setClock(self::AWAITED);
		FinancialYear::model()->whereStartDate('2026-01-01')->update(['closeDate' => '2027-01-02']);

		$this->assertEquals([\ViewAction::class, FALSE], $this->playReclose('reclose'), 'l\'écran la réclame');
		$this->assertFalse($this->playReclose('doReclose', ['confirmed' => '1'])[1], 'même confirmée, la refermeture est refusée');

	}

	/** Une finale sans contenu n'est pas réclamée quand elle ne reviendra pas, ni quand elle n'a rien à reprendre. */
	public function testAFinalOnThePlatformIsNotClaimed(): void {

		$this->keeping = self::KEEPINGS['trésorerie, TVA à l\'encaissement'];

		$this->restart();
		$eInvoicingFinal = $this->play(TRUE, [FALSE, FALSE], TRUE, self::COVERED);
		$this->setClock(self::AWAITED);

		foreach([\invoicing\InvoicingSetting::STATUS_API_REJECTED, \invoicing\InvoicingSetting::STATUS_INADMISSIBLE] as $pdpStatus) {
			$this->setReturned($eInvoicingFinal, NULL, $pdpStatus);
			$this->assertFalse(array_key_exists('takeoverImport', $this->getChecks()), $pdpStatus.' : elle ne reviendra pas');
		}

		$this->assertClosed('rejetée');

		$this->restart();
		$eInvoiceFinal = $this->play(TRUE, [FALSE, FALSE], FALSE, self::COVERED);
		$this->import('2026-12-01');
		$this->setReturned($this->transmit($eInvoiceFinal), NULL);
		$this->setClock(self::AWAITED);

		$this->assertFalse(array_key_exists('takeoverImport', $this->getChecks()), 'la reprise est écrite depuis avant l\'envoi');
		$this->assertClosed('reprise avant l\'envoi');

		$this->restart();
		$this->setClock('2026-05-10 12:00:00');
		$eSale = $this->createSold(TRUE);
		$this->createDeposit($eSale, 66.20, FALSE);
		$this->setReturned($this->createFinal($eSale, TRUE), NULL);
		$this->setClock(self::AWAITED);

		$this->assertFalse(array_key_exists('takeoverImport', $this->getChecks()), 'l\'acompte n\'est pas en comptabilité');

		$this->restart();
		$this->setClock('2026-05-10 12:00:00');
		$eSale = $this->createSold(TRUE);
		$this->createDeposit($eSale, 66.20, FALSE);
		$this->import('2026-05-01');
		$this->setClock('2026-06-10 12:00:00');
		$this->createDeposit($eSale, 33.10, FALSE);
		$this->setReturned($this->createFinal($eSale, TRUE), NULL);
		$this->setClock(self::AWAITED);

		$this->assertEquals([66.20, -6.20, 0.0], $this->getSettled(), 'un acompte sur deux est importé : témoin, il attend au 4191');
		$this->assertFalse(array_key_exists('takeoverImport', $this->getChecks()), 'l\'autre acompte n\'est pas en comptabilité');

	}

	/**
	 * Une finale pas revenue qui n'a rien à reprendre ne retient pas la clôture : son acompte de 66,20 et les avoirs qui le
	 * rendent se soldent au 4191 et au 44587, ou elle est à 0 €, ses articles s'annulant, et l'avance y reste tant qu'elle n'est
	 * pas rendue.
	 */
	public function testAFinalOnThePlatformWithNothingToTakeOver(): void {

		foreach([
			'trésorerie' => self::KEEPINGS['trésorerie, TVA à l\'encaissement'],
			'engagement' => [FinancialYear::ACCOUNTING, FinancialYear::ACCRUAL, \structure\Configuration::CASH, TRUE],
		] as $name => $keeping) {
			foreach([
				'acompte rendu' => [[66.20], [0.0, 0.0, 165.50]],
				'acompte rendu en deux fois' => [[40.00, 26.20], [0.0, 0.0, 165.50]],
				'finale à 0 €' => [[], [66.20, 6.20, 0.0]],
			] as $case => [$credits, $witness]) {

				$label = $name.' / '.$case;
				$this->keeping = $keeping;
				$this->restart();

				$this->setClock('2026-05-10 12:00:00');
				$eSale = $this->createSold(TRUE);
				$eInvoiceDeposit = $this->createDeposit($eSale, 66.20, FALSE);

				$this->setClock('2026-05-20 12:00:00');

				foreach($credits as $credit) {
					$this->createCreditNote($eInvoiceDeposit, $credit);
				}

				$this->import('2026-05-01');

				if($case === 'finale à 0 €') {
					$this->replaceItems($eSale, [[40.00, 5.5], [-40.00, 5.5]]);
				}

				$eInvoicingFinal = $this->createFinal($eSale, TRUE);
				$this->setReturned($eInvoicingFinal, NULL);
				$this->setClock(self::AWAITED);

				['advance' => $advance, 'vat' => $vat] = \preaccounting\FecTakeoverLib::getDepositAdvance($eInvoicingFinal);
				$this->assertEquals([TRUE, ...$witness], [\preaccounting\FecTakeoverLib::areDepositsImported($eInvoicingFinal), $advance, $vat, $eInvoicingFinal['invoice']['priceIncludingVat']], $label.' : témoin, tout est en comptabilité');

				$this->assertFalse(array_key_exists('takeoverImport', $this->getChecks()), $label.' : elle n\'est pas réclamée');
				$this->assertClosed($label);

			}
		}

	}

	/**
	 * La vente de 66,20 porte 42,20 à 5,5 % et 24,00 à 20 %. Son acompte de 30,00 est rendu en décembre, pour 20,00 ou en entier
	 * par deux avoirs, et 2026 se clôture avant la finale. L'exercice garde ce qui reste de l'avance, 10,00 et 0,93 de taxe. La
	 * finale de janvier la reprend : la vente et sa taxe sont entières, et rien ne reste en avance.
	 */
	public function testADepositIsRefundedBeforeTheClosing(): void {

		foreach(self::KEEPINGS + self::ACCRUALS + self::ACCRUAL_WITHOUT_VAT as $name => $keeping) {
			foreach(['un avoir partiel' => [[20.00], 10.00, 0.93], 'deux avoirs, le second du reste' => [[20.00, 10.00], 0.0, 0.0]] as $case => [$credits, $advance, $vat]) {
				foreach([FALSE, TRUE] as $isElectronic) {

					$label = $name.' / '.$case.($isElectronic ? ', électroniques' : ', papier');
					$hasVat = $keeping[3];
					$vat = $hasVat ? $vat : 0.0;

					$this->keeping = $keeping;
					$this->restart();

					$this->setClock('2026-12-10 12:00:00');
					$eSale = $this->createSaleWithItems([[42.20, $hasVat ? 5.5 : 0.0], [24.00, $hasVat ? 20.0 : 0.0]], ['hasVat' => $hasVat], withPayment: FALSE);
					// Sans build() : une vente livrée en décembre serait à constater
					\selling\Sale::model()->update($eSale, ['deliveredAt' => '2027-01-08']);
					$eInvoiceDeposit = $this->createDeposit($eSale, 30.00, $isElectronic);

					$this->setClock('2026-12-18 12:00:00');

					foreach($credits as $credit) {

						$eInvoiceCredit = $this->createCreditNote($eInvoiceDeposit, $credit);

						if($isElectronic) {
							$this->returnCreditNote($this->transmit($eInvoiceCredit));
						}

					}

					$this->import('2026-12-01');
					$this->setClock('2027-01-10 12:00:00');
					$this->assertClosed($label);
					$this->assertEquals([$advance, -$vat, 0.0], $this->getSettled(), $label.' : 2026 garde ce qui reste de l\'avance');

					$left = 66.20 - $advance;

					if($isElectronic) {
						$this->payFinal($this->createElectronicFinal($eSale), $left);
					} else {
						$this->payPaperFinal($this->setInvoiceGenerated($this->createInvoice(\selling\SaleLib::getById($eSale['id']))), $left);
					}

					$this->import('2027-01-01');

					$this->assertNextYear(['4191' => -$advance, '44587' => $vat, '70' => $hasVat ? 60.00 : 66.20, '44571' => $hasVat ? round(6.20 - $vat, 2) : 0.0], $label.' : 2027 la reprend, et déclare la taxe du reste');

				}
			}
		}

	}

	/** Un acompte de 66,20 rendu pour 40,00 : la finale pas revenue est réclamée pour les 26,20 qui restent. */
	public function testAFinalOnThePlatformAfterAPartialCreditNote(): void {

		foreach([
			'trésorerie' => self::KEEPINGS['trésorerie, TVA à l\'encaissement'],
			'engagement' => self::ACCRUALS['engagement, TVA à l\'encaissement'],
		] as $label => $keeping) {

			$this->keeping = $keeping;
			$this->restart();

			$this->setClock('2026-05-10 12:00:00');
			$eSale = $this->createSold(TRUE);
			$eInvoiceDeposit = $this->createDeposit($eSale, 66.20, FALSE);
			$this->setClock('2026-05-20 12:00:00');
			$this->createCreditNote($eInvoiceDeposit, 40.00);
			$this->import('2026-05-01');

			$eInvoicingFinal = $this->createFinal($eSale, TRUE);
			$this->setReturned($eInvoicingFinal, NULL);
			$this->setClock(self::AWAITED);

			$this->assertAwaited($eInvoicingFinal, 26.20, $label);
			$this->assertNotClosed(self::REFUSAL, $label);

			$this->setReturned($eInvoicingFinal, '2026-12-20');
			$this->import('2026-12-01');
			$this->accrue($this->getCandidates($eInvoicingFinal));
			$this->assertClosed($label);
			$this->assertEquals([0.0, 0.0, 150.00], $this->getSettled(), $label.' : l\'avance est soldée, la vente est en produit');

		}

	}

	/** Le point demande d'attendre tant que toutes les finales sont encore sur la plateforme, puis d'importer celles qui sont revenues, et elles seules. */
	public function testTheTitleOfTheTakeoverCheck(): void {

		$this->keeping = self::KEEPINGS['trésorerie, TVA à l\'encaissement'];
		$this->restart();
		$this->setClock('2026-05-10 12:00:00');

		$sales = [$this->createSold(TRUE), $this->createSold(TRUE)];

		foreach($sales as $eSale) {
			$this->createDeposit($eSale, 66.20, FALSE);
		}

		$this->import('2026-05-01');

		[$eInvoicingFirst, $eInvoicingSecond] = array_map(fn(\selling\Sale $eSale) => $this->createFinal($eSale, TRUE), $sales);
		$this->setClock(self::AWAITED);

		$getTitle = fn() => FinancialYearUi::getCheckTitle($this->getChecks()['takeoverImport'], $this->year());

		foreach([
			'aucune n\'est revenue' => [NULL, NULL, 'Attendre le retour de 2 factures envoyées à la plateforme agréée'],
			'les deux sont revenues' => ['2026-12-20', '2026-12-20', 'Importer la reprise des acomptes de 2 factures'],
			'seule la première est revenue' => ['2026-12-20', NULL, 'Importer la reprise des acomptes d\'une facture'],
		] as $case => [$dateFirst, $dateSecond, $title]) {

			$this->setReturned($eInvoicingFirst, $dateFirst);
			$this->setReturned($eInvoicingSecond, $dateSecond);

			$this->assertEquals($title, $getTitle(), $case);
			$this->assertEquals(2, $this->getChecks()['takeoverImport']['count'], $case.' : le point réclame les deux');

		}

		$this->import('2026-12-01');
		$this->assertEquals('Attendre le retour d\'une facture envoyée à la plateforme agréée', $getTitle(), 'la première importée, reste la seconde');

	}

	/** Le règlement de décembre portera la reprise, mais il n'entre pas avant le retour de sa facture : la clôture la réclame jusque-là. */
	public function testAPaymentWaitsForTheReturnOfItsFinal(): void {

		$this->keeping = self::KEEPINGS['trésorerie, TVA à l\'encaissement'];
		$this->restart();
		$eInvoicingFinal = $this->play(TRUE, [FALSE, FALSE], TRUE, self::DUE);
		$this->payFinal($eInvoicingFinal, 66.20);
		$this->setReturned($eInvoicingFinal, NULL);
		$this->setClock(self::AWAITED);

		$this->assertAwaited($eInvoicingFinal, 99.30, 'pas revenue');

		$this->setReturned($eInvoicingFinal, '2026-12-20');
		$this->import('2026-12-01');

		$this->assertEquals([0.0, 0.0, 150.00], $this->getSettled(), 'revenue : le règlement porte la reprise');
		$this->assertClosed('revenue');

	}

	/** À l'engagement, la vente déjà réglée en caisse retient la pièce de la finale : seule sa reprise manque. */
	public function testAnAccrualYearWaitsForTheTakeover(): void {

		foreach([\structure\Configuration::DEBIT, \structure\Configuration::CASH] as $vatChargeability) {

			$label = 'engagement / '.$vatChargeability;

			$this->keeping = [FinancialYear::ACCOUNTING, FinancialYear::ACCRUAL, $vatChargeability, TRUE];
			$this->restart();
			$this->setClock('2026-05-10 12:00:00');
			$eSale = $this->createSold(TRUE);
			$this->createDeposit($eSale, 66.20, FALSE);
			$this->import('2026-05-01');

			$this->setClock('2026-12-10 12:00:00');
			$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 99.30, $this->getMethod());
			$this->register(\cash\Cash::SELL_SALE, $ePayment);
			\preaccounting\ImportLib::do($this->getStructureAccounting(), 'cash', '2026-12-01', \cash\RegisterLib::getById($this->getRegister()['id']), \invoicing\Invoicing::OUT);

			$eDocumentFinal = $this->createFinal($eSale, FALSE);
			$this->setClock('2027-01-05 12:00:00');
			\cash\RegisterLib::close(\cash\RegisterLib::getById($this->getRegister()['id']), '2026-12-31');

			$this->assertRefused($eDocumentFinal, 66.20, $label);
			$this->import('2026-12-01');
			$this->assertClosed($label);
			$this->assertEquals([0.0, 0.0, 150.00], $this->getSettled(), $label.' : l\'avance est soldée, la vente est en produit');

		}

	}

	/**
	 * Le reste de la finale de décembre est payé en janvier, avant la clôture. La reprise entre en 2026, que le règlement soit
	 * importé avant elle ou après : la clôture la réclame, 2026 reçoit la vente et 2027 n'en reçoit rien de plus.
	 */
	public function testTheRestIsPaidNextYear(): void {

		foreach(['trésorerie, TVA à l\'encaissement', 'livre des recettes'] as $name) {
			foreach([FALSE, TRUE] as $isElectronic) {
				foreach([FALSE, TRUE] as $isPaymentFirst) {

					$label = $name.' / finale '.($isElectronic ? 'électronique' : 'papier').($isPaymentFirst ? ', règlement importé avant la reprise' : ', règlement importé après la reprise');

					$this->keeping = self::KEEPINGS[$name];
					$this->restart();
					$eDocumentFinal = $this->play(TRUE, [$isElectronic, $isElectronic], $isElectronic, self::DUE);
					$this->payNextYear($eDocumentFinal, 66.20);

					if($isPaymentFirst) {
						$this->import('2027-01-01');
					}

					$this->assertRefused($eDocumentFinal, 99.30, $label);

					$this->import('2026-12-01');
					$this->import('2027-01-01');

					$this->assertYears($eDocumentFinal, $label);

				}
			}
		}

	}

	/**
	 * Le règlement de janvier a porté la reprise, importé pendant que 2026 était clos, puis 2026 est rouvert : la clôture nomme
	 * ses écritures, et passe quand la structure les a supprimées puis a importé la reprise et le règlement.
	 */
	public function testAPaymentOfNextYearCarriedTheTakeover(): void {

		foreach(['trésorerie, TVA à l\'encaissement', 'livre des recettes'] as $name) {
			foreach([[FALSE, FALSE], [FALSE, TRUE], [TRUE, FALSE], [TRUE, TRUE]] as [$isElectronic, $isPaymentFirst]) {

				$label = $name.' / finale '.($isElectronic ? 'électronique' : 'papier').($isPaymentFirst ? ', règlement réimporté avant la reprise' : ', règlement réimporté après la reprise');

				$this->keeping = self::KEEPINGS[$name];
				$this->restart();
				$eDocumentFinal = $this->play(TRUE, [$isElectronic, $isElectronic], $isElectronic, self::DUE);
				$this->payNextYear($eDocumentFinal, 66.20);

				FinancialYear::model()->whereStartDate('2026-01-01')->update(['status' => FinancialYear::CLOSE]);
				FinancialYearLib::deleteCache($this->eStructure);
				$this->import('2027-01-01');
				FinancialYear::model()->whereStartDate('2026-01-01')->update(['status' => FinancialYear::OPEN]);
				FinancialYearLib::deleteCache($this->eStructure);

				$hash = \preaccounting\FecTakeoverLib::getPayments($eDocumentFinal)->first()['accountingHash'];
				$check = $this->getChecks()['takeoverPayment'] ?? NULL;

				$this->assertEquals([ClosingLib::STATUS_BLOCKING, [$eDocumentFinal['id']]], [$check['status'], $check['cDocumentTakeover']->getIds()], $label.' : le point bloque, avec la finale');
				$this->assertTrue(str_contains(new \preaccounting\ImportUi()->getTakeoverPayments($this->structure(), $check['cDocumentTakeover']), 'hash='.$hash), $label.' : le lien mène aux écritures du règlement');

				foreach(['2027-01-05' => '2026-12', '2026-12-20' => '2027-01'] as $dateViewed => $month) {
					$html = new \preaccounting\ImportUi()->getTakeoverPayments($this->viewYear($dateViewed), $check['cDocumentTakeover']);
					$this->assertTrue(str_contains($html, $this->getYearUrl($month.'-20').'/import/importer?from='.$month.'-01"'), $label.', '.$month.' : le lien porte l\'exercice du mois, l\'autre étant consulté');
				}

				$this->assertNotClosed('FinancialYear::notClosedTakeoverPayment', $label);

				// Sans build() : la validation numérote tout l'exercice, le cas n'en demande que ce règlement
				\journal\Operation::model()->whereHash($hash)->update(['number' => 1]);
				$checks = $this->getChecks();
				$this->assertFalse(array_key_exists('takeoverPayment', $checks), $label.' : un règlement validé ne se supprime plus, rien ne le réclame');
				$this->assertFrozen($checks, $eDocumentFinal, FALSE, $label.', règlement validé');
				$this->assertReclosable($label.', règlement validé');
				\journal\Operation::model()->whereHash($hash)->update(['number' => NULL]);
				$this->assertFalse(array_key_exists('takeoverFrozen', $this->getChecks()), $label.' : la mention ne vaut que pour un règlement figé');

				\journal\OperationLib::deleteByHash($hash);
				$this->assertRefused($eDocumentFinal, 99.30, $label.', règlement supprimé');

				if($isPaymentFirst) {
					$this->import('2027-01-01');
					$this->assertFalse(array_key_exists('takeoverPayment', $this->getChecks()), $label.' : le règlement réimporté ne prend pas la reprise');
					$this->assertRefused($eDocumentFinal, 99.30, $label.', règlement réimporté');
				}

				$this->import('2026-12-01');
				$this->import('2027-01-01');
				$this->assertYears($eDocumentFinal, $label);

			}
		}

	}

	/**
	 * La créance d'une finale électronique constatée entière, comme avant que ses acomptes papier ne comptent, puis la reprise
	 * importée : la vente est au journal pour 240,00 au lieu de 150,00 tant que la structure ne reprend pas les écritures du
	 * point.
	 */
	public function testAnAccrualWrittenBeforeTheTakeover(): void {

		$this->keeping = self::KEEPINGS['trésorerie, TVA à l\'encaissement'];
		$this->restart();
		$eDocumentFinal = $this->play(TRUE, [FALSE, FALSE], TRUE, self::DUE);
		$this->setClock('2027-01-05 12:00:00');

		$deposits = \selling\InvoiceLib::getById($eDocumentFinal['invoice']['id'])['deposits'];
		\selling\Invoice::model()->whereId($eDocumentFinal['invoice']['id'])->update(['deposits' => []]);
		$candidates = $this->getCandidates($eDocumentFinal);
		$this->assertEquals([165.50], array_column($candidates, 'amountIncludingVat'), 'témoin, la créance entière');
		$this->accrue($candidates);
		\selling\Invoice::model()->whereId($eDocumentFinal['invoice']['id'])->update(['deposits' => $deposits]);

		$this->import('2026-12-01');
		$this->assertEquals([0.0, 0.0, 240.00], $this->getSettled(), 'témoin, les acomptes comptent deux fois');

		$check = $this->getChecks()['accrual'];
		$this->assertEquals([ClosingLib::STATUS_BLOCKING, [$eDocumentFinal['id']]], [$check['status'], $check['cDocumentAccruedBefore']->getIds()], 'le point des créances bloque, avec la finale');

		$html = new ClosingAccrualUi()->closeCheckDetail($this->structure(), $this->year(), $check + ClosingAccrualLib::getScreenData($this->year(), $check));
		$this->assertTrue(str_contains($html, \util\TextUi::money(66.20)), 'il dit le reste dû');
		$this->assertNotClosed('FinancialYear::notClosedAccrualTakeover', 'créance entière');

		$data = ClosingLib::checkReclose($this->year());
		$check = ($data === NULL) ? NULL : array_column(ClosingLib::getRecloseChecks($this->structure(), $this->year(), $data), NULL, 'key')['accrualTakeover'] ?? NULL;
		$this->assertEquals([ClosingLib::STATUS_BLOCKING, 1], [$check['status'] ?? NULL, $check['count'] ?? NULL], 'rouvert, l\'exercice ne se referme pas non plus');

		// Exercice rouvert : les écritures de la créance sont validées, et rien ne les reprend plus
		$hash = ReconciliationLib::getEntryHash(ReconciliationLib::getByCheck($this->year(), ReconciliationLib::CHECK_ACCRUAL));
		\journal\Operation::model()->whereHash($hash)->update(['number' => 1]);
		$checks = $this->getChecks();
		$this->assertTrue($checks['accrual']['cDocumentAccruedBefore']->empty(), 'créance validée : le point ne demande plus de la reprendre');
		$this->assertFrozen($checks, $eDocumentFinal, TRUE, 'créance validée');
		$this->assertReclosable('créance validée');
		\journal\Operation::model()->whereHash($hash)->update(['number' => NULL]);

		$this->accrue($this->getCandidates($eDocumentFinal));
		$this->assertEquals([0.0, 0.0, 150.00], $this->getSettled(), 'écritures reprises');
		$this->assertClosed('écritures reprises');

	}

	/**
	 * La créance constatée compte les acomptes, et c'est un règlement de janvier, validé depuis, qui a porté leur reprise : 2026
	 * a déjà la vente entière, l'extourne la retire de 2027, et il n'y a rien à dire ni à refaire.
	 */
	public function testAnAccruedDepositIsNotClaimedAfterAFrozenPayment(): void {

		$this->keeping = self::KEEPINGS['trésorerie, TVA à l\'encaissement'];
		$this->restart();
		$eDocumentFinal = $this->play(TRUE, [FALSE, FALSE], TRUE, self::DUE);
		$this->payNextYear($eDocumentFinal, 66.20);

		$deposits = \selling\InvoiceLib::getById($eDocumentFinal['invoice']['id'])['deposits'];
		\selling\Invoice::model()->whereId($eDocumentFinal['invoice']['id'])->update(['deposits' => []]);
		$this->accrue($this->getCandidates($eDocumentFinal));
		\selling\Invoice::model()->whereId($eDocumentFinal['invoice']['id'])->update(['deposits' => $deposits]);

		FinancialYear::model()->whereStartDate('2026-01-01')->update(['status' => FinancialYear::CLOSE]);
		FinancialYearLib::deleteCache($this->eStructure);
		$this->import('2027-01-01');
		FinancialYear::model()->whereStartDate('2026-01-01')->update(['status' => FinancialYear::OPEN]);
		FinancialYearLib::deleteCache($this->eStructure);

		$hash = \preaccounting\FecTakeoverLib::getPayments($eDocumentFinal)->first()['accountingHash'];
		\journal\Operation::model()->whereHash($hash)->update(['number' => 1]);

		$checks = $this->getChecks();
		$this->assertEquals(150.00, $this->getSettled()[2], 'témoin, 2026 a la vente entière');
		$this->assertFalse(array_key_exists('takeoverFrozen', $checks), 'aucune vente ne manque à 2026');
		$this->assertTrue($checks['accrual']['cDocumentAccruedBefore']->empty(), 'la créance n\'est pas à reprendre');

	}

	/** Sans finale, ou avec une finale dont le règlement portera la reprise, la clôture ne réclame rien. */
	public function testNothingIsClaimedWithoutAWaitingTakeover(): void {

		foreach([self::KEEPINGS['trésorerie, TVA à l\'encaissement'], self::KEEPINGS['livre des recettes']] as $keeping) {

			$this->keeping = $keeping;
			$this->restart();
			$this->setClock('2026-05-10 12:00:00');
			$this->createDeposit($this->createSold(TRUE), 66.20, FALSE);
			$this->import('2026-05-01');
			$this->setClock('2027-01-05 12:00:00');

			$this->assertFalse(array_key_exists('takeoverImport', $this->getChecks()), $keeping[0].' : un acompte seul n\'a rien à reprendre');
			$this->assertClosed($keeping[0].' / acompte seul');

			$this->restart();
			$this->payFinal($this->play(TRUE, [TRUE, TRUE], TRUE, self::DUE), 66.20);

			$this->assertFalse(array_key_exists('takeoverImport', $this->getChecks()), $keeping[0].' : le règlement à importer porte la reprise');

		}

	}

	/**
	 * L'acompte facturé en décembre passe en banque en janvier, avec ou sans un premier acompte reçu en mai : 2026 n'a rien à en
	 * reprendre au 4191. La créance du dernier jour compte la vente que l'argent de janvier paie, et le règlement du reste
	 * reprend les acomptes en 2027, que la clôture ne demande pas de supprimer.
	 */
	public function testADepositEntersNextYear(): void {

		foreach(['trésorerie, TVA à l\'encaissement', 'livre des recettes'] as $name) {
			foreach([FALSE, TRUE] as $isElectronic) {
				foreach([
					[[99.30], FALSE, FALSE],
					[[99.30], TRUE, FALSE],
					[[66.20, 33.10], FALSE, FALSE],
					[[99.30], FALSE, TRUE],
					[[99.30], TRUE, TRUE],
				] as [$amounts, $isPaymentClosed, $isDatedLast]) {

					$label = $name.' / finale '.($isElectronic ? 'électronique' : 'papier').' / '.count($amounts).' acompte(s)'.($isPaymentClosed ? ', règlement clos' : '').($isDatedLast === FALSE ? '' : ', rapproché après l\'import du reste');

					$this->keeping = self::KEEPINGS[$name];
					$this->restart();
					$this->setClock('2026-05-10 12:00:00');
					$eSale = $this->createSold(TRUE);

					if(count($amounts) > 1) {
						$this->createDeposit($eSale, $amounts[0], $isElectronic);
						$this->import('2026-05-01');
					}

					$this->setClock('2026-12-18 12:00:00');
					$this->createDeposit($eSale, end($amounts), $isElectronic);
					$eCashflow = \bank\Cashflow::model()->select(['id', 'amount'])->sort(['id' => SORT_DESC])->get();
					$this->assertEquals(end($amounts), (float)$eCashflow['amount'], $label.' : témoin, le virement de l\'acompte');
					// Sans build() : la date d'une opération bancaire vient du relevé, et le rapprochement la donne au règlement qui
					// n'est pas clos
					\bank\Cashflow::model()->update($eCashflow, ['date' => '2027-01-04']);

					if($isPaymentClosed === FALSE) {
						\payment\Payment::model()->whereStructure($this->structure())->whereCashflow($eCashflow)->update(['paidAt' => '2027-01-04']);
					}

					$eDocumentFinal = $this->createFinal($eSale, $isElectronic);

					if($isDatedLast === FALSE) {
						$this->payNextYear($eDocumentFinal, 66.20);
					} else {
						$this->importRestFirst($eDocumentFinal, $eCashflow);
					}

					$this->import('2027-01-01');
					$this->import('2026-12-01');

					$checks = $this->getChecks();
					$this->assertFalse(array_key_exists('takeoverImport', $checks), $label.' : la clôture ne réclame aucune reprise');
					$this->assertFalse(array_key_exists('takeoverPayment', $checks), $label.' : elle ne demande pas de supprimer le règlement');

					$this->accrue($this->getCandidates($eDocumentFinal));
					$this->assertClosed($label);

					$isBook = $this->year()->isCashReceipts();
					// Un règlement clos garde sa date de décembre, et son virement entre le jour de la banque comme les autres
					$expected = [
						...((count($amounts) > 1) ? [66.20, -6.20] : [0.00, 0.00]),
						$isBook ? 0.00 : ((count($amounts) > 1) ? 90.00 : 150.00)
					];

					$this->assertEquals($expected, $this->getSettled(), $label.' : 2026');
					$this->assertEquals([-$expected[0], -$expected[1], 150.00], array_values($this->getBalances(['4191' => '4191', '44587' => '44587', '70' => '70'], 2027)), $label.' : 2027, avant l\'extourne de la créance');

				}
			}
		}

	}

	/**
	 * L'acompte facturé en décembre passe en banque en janvier, il est importé, et le reste de la finale n'est pas payé : la reprise
	 * ne s'écrit pas en 2026, où l'acompte n'a rien mis au 4191.
	 */
	public function testADepositOfJanuaryAndAFinalStillDue(): void {

		foreach(['trésorerie, TVA à l\'encaissement', 'livre des recettes'] as $name) {
			foreach([FALSE, TRUE] as $isElectronic) {

				$label = $name.' / finale '.($isElectronic ? 'électronique' : 'papier');
				$this->keeping = self::KEEPINGS[$name];
				$this->restart();
				$this->setClock('2026-12-18 12:00:00');
				$eSale = $this->createSold(TRUE);
				$this->createDeposit($eSale, 99.30, $isElectronic);
				$eCashflow = \bank\Cashflow::model()->select(['id', 'amount'])->sort(['id' => SORT_DESC])->get();
				// Sans build() : la date d'une opération bancaire vient du relevé, et le rapprochement la donne au règlement
				\bank\Cashflow::model()->update($eCashflow, ['date' => '2027-01-04']);
				\payment\Payment::model()->whereStructure($this->structure())->whereCashflow($eCashflow)->update(['paidAt' => '2027-01-04']);
				$this->createFinal($eSale, $isElectronic);

				$this->setClock('2027-01-10 12:00:00');
				$this->import('2027-01-01');
				$this->assertEquals(99.30, $this->getBalances(['4191' => '4191'], 2027)['4191'], $label.' : témoin, l\'acompte entre en 2027');

				$this->import('2026-12-01');
				$this->assertEquals([0.00, 0.00, 0.00], $this->getSettled(), $label.' : 2026 ne reprend rien');
				$this->assertFalse(array_key_exists('takeoverImport', $this->getChecks()), $label.' : la clôture ne réclame rien');

			}
		}

	}

	/**
	 * La créance que le point propose est celle qui est constatée : la clôture n'a rien à y reprendre, au centime d'un arrondi
	 * à 20 %, quand l'acompte n'est réglé qu'en partie, ou quand la finale qui n'en a aucune est à rembourser.
	 */
	public function testAReceivableIsNotToRewrite(): void {

		$cases = [
			'arrondi à 20 %' => ['items' => [[120.06, 20.0]], 'deposit' => 60.03, 'paid' => 60.03, 'accrued' => 60.04],
			'acompte réglé en partie' => ['items' => [[105.50, 5.5], [60.00, 20.0]], 'deposit' => 99.30, 'paid' => 50.00, 'accrued' => 115.50],
		];

		foreach($cases as $label => ['items' => $items, 'deposit' => $deposit, 'paid' => $paid, 'accrued' => $accrued]) {

			$this->keeping = self::KEEPINGS['trésorerie, TVA à l\'encaissement'];
			$this->restart();
			$this->setClock('2026-05-10 12:00:00');
			$eSale = $this->createSaleWithItems($items, ['hasVat' => TRUE], withPayment: FALSE);
			$eDeposit = $this->createDeposit($eSale, $deposit, FALSE);

			if($paid !== $deposit) {
				$eCashflow = \bank\Cashflow::model()->select(['id'])->sort(['id' => SORT_DESC])->get();
				// Sans build() : un acompte réglé en deux fois ne se facture pas depuis l'écran, et la base en a. Le virement et son
				// rapprochement sont de ce qui est réglé
				\payment\Payment::model()->whereStructure($this->structure())->whereCashflow($eCashflow)->update(['amountIncludingVat' => $paid]);
				\bank\Reconciliation::model()->whereCashflow($eCashflow)->update(['amount' => $paid]);
				\bank\Cashflow::model()->update($eCashflow, ['amount' => $paid]);
			}

			$this->import('2026-05-01');
			$eDocumentFinal = $this->createFinal($eSale, FALSE);
			$this->import('2026-12-01');
			$this->setClock('2027-01-05 12:00:00');

			$candidates = $this->getCandidates($eDocumentFinal);
			$this->assertEquals([$accrued], array_column($candidates, 'amountIncludingVat'), $label.' : témoin, la créance proposée');
			$this->accrue($candidates);

			$this->assertTrue($this->getChecks()['accrual']['cDocumentAccruedBefore']->empty(), $label.' : rien à reprendre');
			$this->assertClosed($label);

		}

		$this->restart();
		$this->setClock('2026-05-10 12:00:00');
		$eSale = $this->createSold(TRUE);
		$this->createDeposit($eSale, 165.50, FALSE);
		$this->import('2026-05-01');

		$this->setClock('2026-12-20 12:00:00');
		$cItemBefore = \selling\Item::model()->select(\selling\Item::getSelection())->whereSale($eSale)->getCollection();
		$this->createItems(\selling\SaleLib::getById($eSale['id']), [[52.75, 5.5], [30.00, 20.0]]);

		foreach($cItemBefore as $eItem) {
			\selling\ItemLib::delete($eItem);
		}

		$eDocumentFinal = $this->createFinal($eSale, FALSE);
		$eDocumentOther = $this->createFinal($this->createSold(TRUE), FALSE);
		$this->import('2026-12-01');
		$this->setClock('2027-01-05 12:00:00');

		$this->assertEquals([-82.75, []], [round((float)$eDocumentFinal['netPriceIncludingVat'], 2), $this->getCandidates($eDocumentFinal)], 'finale à rembourser : témoin, aucune créance');
		$this->accrue($this->getCandidates($eDocumentOther));

		$this->assertTrue($this->getChecks()['accrual']['cDocumentAccruedBefore']->empty(), 'finale à rembourser, une autre créance constatée : rien à reprendre');
		$this->assertClosed('finale à rembourser');

	}

	/** Un compte manquant se choisit sur l'écran des factures : la clôture y mène, et passe une fois l'import joué. */
	public function testAMissingAccountIsChosenBeforeTheImport(): void {

		$this->keeping = self::KEEPINGS['trésorerie, TVA à l\'encaissement'];
		$this->restart();
		$eDocumentFinal = $this->play(TRUE, [FALSE, FALSE], FALSE, self::COVERED, isAccountMissing: TRUE);
		$this->setClock('2027-01-05 12:00:00');

		$html = $this->assertRefused($eDocumentFinal, 165.50, 'compte manquant');
		$this->assertTrue(str_contains($html, $this->getYearUrl('2026-12-20').'/import/ventes?type=invoice&from=2026-12-01"'), 'le lien mène à l\'écran qui donne le compte, dans l\'exercice de la facture');

		$this->import('2026-12-01');
		$this->assertRefused($eDocumentFinal, 165.50, 'compte manquant, import joué');

		\selling\Item::model()->whereAccountNumber(NULL)->whereId('>', 0)->whereSale('IN', \selling\Sale::model()->whereInvoice($eDocumentFinal)->getColumn('id'))->update(['accountNumber' => $this->accountNumber]);

		$this->import('2026-12-01');
		$this->assertClosed('compte choisi');
		$this->assertEquals([0.0, 0.0, 150.00], $this->getSettled(), 'compte choisi : la vente est en produit');

	}

	/** Un exercice rouvert ne se referme pas non plus sans la reprise. */
	public function testAReopenedYearWaitsForTheTakeover(): void {

		foreach([self::KEEPINGS['trésorerie, TVA à l\'encaissement'], self::KEEPINGS['livre des recettes']] as $keeping) {

			$this->keeping = $keeping;
			$this->restart();
			$this->play(TRUE, [FALSE, FALSE], FALSE, self::COVERED);
			$this->setClock('2027-01-05 12:00:00');
			FinancialYear::model()->whereStartDate('2026-01-01')->update(['closeDate' => '2027-01-04']);

			$eStructure = $this->structure();
			$data = ClosingLib::checkReclose($this->year());

			$checks = ($keeping[0] === FinancialYear::CASH_RECEIPTS) ?
				ClosingLib::getCashReceiptsCloseChecks($eStructure, $this->year(), $data, ClosingLib::CLOSE_REFUSALS_CASH_RECEIPTS) :
				ClosingLib::getRecloseChecks($eStructure, $this->year(), $data);

			$this->assertEquals([ClosingLib::STATUS_BLOCKING], array_values(array_column(array_filter($checks, fn(array $check) => $check['key'] === 'takeoverImport'), 'status')), $keeping[0].' : la refermeture la réclame');

			$this->import('2026-12-01');

			$this->assertEquals(NULL, ClosingLib::checkReclose($this->year()), $keeping[0].' : plus rien n\'empêche de refermer');

		}

	}

	/**
	 * Un exercice rouvert auquel manquent l'écriture d'une opération bancaire et la reprise des acomptes d'une finale : la page
	 * nomme les deux points, et l'exercice ne se referme qu'une fois les deux traités, dans un ordre comme dans l'autre.
	 */
	public function testAReopenedYearWaitsForTheBankAndTheTakeover(): void {

		foreach([['bankCashflow', 'takeoverImport'], ['takeoverImport', 'bankCashflow']] as [$first, $second]) {

			$label = $first.' traité d\'abord';

			$this->keeping = self::KEEPINGS['trésorerie, TVA à l\'encaissement'];
			$this->restart();
			$this->play(TRUE, [FALSE, FALSE], FALSE, self::COVERED);
			$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -84.00, 'Prélèvement du décor', '2026-12-20');
			$this->setClock('2027-01-05 12:00:00');
			FinancialYear::model()->whereStartDate('2026-01-01')->update(['closeDate' => '2027-01-04']);

			$treat = [
				'bankCashflow' => fn() => \bank\CashflowLib::deleteCasfhlow($eCashflow),
				'takeoverImport' => fn() => $this->import('2026-12-01'),
			];

			$this->assertEquals(['bankCashflow', 'takeoverImport'], $this->getReclosePageBlocking(), $label.' : la page nomme les deux points');
			$this->assertEquals([\RedirectAction::class, FALSE], $this->playReclose('doReclose', ['confirmed' => '1']), $label.' : rien n\'est traité, refusé');

			$treat[$first]();
			$this->assertEquals([$second], $this->getReclosePageBlocking(), $label.' : la page ne nomme plus que l\'autre');
			$this->assertEquals([\RedirectAction::class, FALSE], $this->playReclose('doReclose', ['confirmed' => '1']), $label.' : un seul est traité, refusé');

			$treat[$second]();
			$this->assertEquals([\RedirectAction::class, TRUE], $this->playReclose('doReclose', ['confirmed' => '1']), $label.' : les deux sont traités, refermé');

		}

	}

	/** Les points qui empêchent de refermer 2026, lus sur la page. */
	private function getReclosePageBlocking(): array {

		$data = new \stdClass();
		$this->assertEquals([\ViewAction::class, FALSE], $this->playReclose('reclose', data: $data), 'la page s\'affiche');

		$keys = array_column(array_filter($data->checks, fn(array $check) => $check['status'] === ClosingLib::STATUS_BLOCKING), 'key');
		sort($keys);

		return $keys;

	}

	/** Un exercice rouvert se referme : ses phrases ne parlent pas de le clôturer, et nomment l'exercice du règlement à supprimer. */
	public function testTheTextsOfAReopenedYear(): void {

		$this->keeping = self::KEEPINGS['trésorerie, TVA à l\'encaissement'];
		$this->restart();
		$this->setClock('2027-01-05 12:00:00');

		foreach([
			'jamais clos' => [NULL, [
				'takeoverImport' => 'Après la clôture, vous ne pourrez plus importer la reprise des acomptes de cette facture.',
				'takeoverPayment' => 'Vous avez importé les acomptes de cette facture à la date d\'un règlement qui suit la clôture. Ils doivent l\'être à la date de la facture.',
				'takeoverFrozen' => 'Vous ne pouvez plus supprimer les écritures de cette facture, validées ou déclarées en TVA. Ce point n\'empêche pas de clôturer l\'exercice.',
			]],
			'rouvert' => ['2027-01-04', [
				'takeoverImport' => 'Après la refermeture, vous ne pourrez plus importer la reprise des acomptes de cette facture.',
				'takeoverPayment' => 'Vous avez importé les acomptes de cette facture avec un règlement de l\'exercice suivant. Ils doivent l\'être à la date de la facture.',
				'takeoverFrozen' => 'Vous ne pouvez plus supprimer les écritures de cette facture, validées ou déclarées en TVA. Ce point n\'empêche pas de refermer l\'exercice.',
			]],
		] as $label => [$closeDate, $expected]) {

			FinancialYear::model()->whereStartDate('2026-01-01')->update(['closeDate' => $closeDate]);
			FinancialYearLib::deleteCache($this->eStructure);

			foreach($expected as $key => $text) {
				$this->assertEquals($text, FinancialYearUi::getCheckDetail(['key' => $key, 'status' => ClosingLib::STATUS_BLOCKING, 'count' => 1], $this->year()), $label.', '.$key);
			}

		}

	}

	/**
	 * La refermeture par la page. Sans rien à dire, elle n'a pas d'écran et referme aussitôt ; quand un règlement de janvier
	 * validé a pris la reprise, l'écran le montre, et l'exercice ne se referme qu'une fois la mention confirmée. « J'ai
	 * vérifié » y reste coché.
	 */
	public function testTheReclosePage(): void {

		$this->keeping = self::KEEPINGS['trésorerie, TVA à l\'encaissement'];

		$this->restart();
		$this->play(TRUE, [FALSE, FALSE], FALSE, self::COVERED);
		$this->import('2026-12-01');
		$this->setClock('2027-01-05 12:00:00');
		FinancialYear::model()->whereStartDate('2026-01-01')->update(['closeDate' => '2027-01-04']);

		$this->assertEquals([\NotExistsAction::class, FALSE], $this->playReclose('reclose'), 'rien à dire : pas d\'écran');
		$this->assertEquals([\RedirectAction::class, TRUE], $this->playReclose('doReclose'), 'rien à dire : refermé');

		$this->restart();
		$eDocumentFinal = $this->play(TRUE, [FALSE, FALSE], FALSE, self::DUE);
		$this->payNextYear($eDocumentFinal, 66.20);
		FinancialYear::model()->whereStartDate('2026-01-01')->update(['status' => FinancialYear::CLOSE, 'closeDate' => '2027-01-04']);
		FinancialYearLib::deleteCache($this->eStructure);
		$this->import('2027-01-01');
		FinancialYear::model()->whereStartDate('2026-01-01')->update(['status' => FinancialYear::OPEN]);
		// Sans build() : la validation numérote tout l'exercice, le cas n'en demande que ce règlement
		\journal\Operation::model()->whereHash(\preaccounting\FecTakeoverLib::getPayments($eDocumentFinal)->first()['accountingHash'])->update(['number' => 1]);

		$this->assertEquals(['1', FALSE, FALSE], $this->getFrozenVerified(), 'règlement validé : l\'écran le dit, et propose « J\'ai vérifié »');
		$this->assertEquals([\ReloadAction::class, FALSE], $this->playReclose('doToggleCheck', ['checkKey' => 'takeoverFrozen', 'verified' => '1']), 'la mention est cochée');
		$this->assertEquals(['0', TRUE, FALSE], $this->getFrozenVerified(), 'et l\'écran lit la coche, que son bouton retire');
		$this->assertEquals([\RedirectAction::class, FALSE], $this->playReclose('doReclose'), 'règlement validé, sans confirmation : renvoyé à l\'écran');
		$this->assertEquals([\RedirectAction::class, TRUE], $this->playReclose('doReclose', ['confirmed' => '1']), 'règlement validé, confirmé : refermé');

	}

	/** La mention, seul point de la page de refermeture : ce que son bouton propose, si elle est cochée, et si la coche est périmée. */
	private function getFrozenVerified(): array {

		$data = new \stdClass();
		$this->assertEquals([\ViewAction::class, FALSE], $this->playReclose('reclose', data: $data), 'la page s\'affiche');
		$this->assertEquals(['takeoverFrozen'], array_column($data->checks, 'key'), 'la mention est seule');

		preg_match('#post-check-key="takeoverFrozen" post-verified="([01])"#', new FinancialYearUi()->reclose($data->eStructure, $data->e, $data->checks, $data->summary), $match);

		return [$match[1] ?? NULL, $data->checks[0]['checked'] !== NULL, $data->checks[0]['checkedChanged']];

	}

	/** @return array{string, bool} ce que la page rend, et si 2026 est refermé */
	private function playReclose(string $action, array $input = [], \stdClass $data = new \stdClass()): array {

		FinancialYearLib::deleteCache($this->eStructure);
		$this->setAdminOnline();
		$result = $this->executePageAction('financialYear/index:'.$action, ['id' => $this->year()['id']] + $input, ($action === 'reclose') ? 'GET' : 'POST', $data, \user\ConnectionLib::getOnline());
		FinancialYearLib::deleteCache($this->eStructure);

		return [trim($result), $this->year()->isClosed()];

	}

	/**
	 * Le mois de la finale est déclaré, et le taux d'une part a changé depuis l'acompte. La reprise garde la date de la finale,
	 * que 2027 soit ouvert ou pas encore créé : l'import lève toujours le refus, et 2026 reçoit le produit.
	 *
	 * Les 165,50 sont facturés en acompte à 5,5 %, soit 8,63 de taxe : la reprise rend 150,00 de produit et les 6,87 de taxe qui manquent.
	 */
	public function testADeclaredMonthDoesNotHoldTheClosing(): void {

		foreach(['trésorerie, TVA à l\'encaissement', 'trésorerie, TVA sur les débits', 'livre des recettes'] as $name) {
			foreach([TRUE, FALSE] as $hasNext) {

				$label = $name.($hasNext ? ' / 2027 ouvert' : ' / 2027 absent');

				$this->keeping = self::KEEPINGS[$name];
				$this->restart();
				$eDocumentFinal = $this->playRateChanged(165.50);
				$this->setClock('2027-01-05 12:00:00');
				$this->declare('2026-12-01', '2026-12-31');

				if($hasNext === FALSE) {
					FinancialYear::model()->whereStartDate('2027-01-01')->delete();
					FinancialYearLib::deleteCache($this->eStructure);
				}

				$this->assertNoWarning(function() use($eDocumentFinal, $label) {

					$this->assertRefused($eDocumentFinal, 165.50, $label);
					$this->assertEquals(1, \preaccounting\ResumeLib::getImportSummary($this->structure())['months']['2026-12']['todo'], $label.' : l\'écran d\'import la propose');

					// L'écran est celui de 2026, seul exercice de la structure quand 2027 n'est pas créé
					\preaccounting\ImportLib::do($this->structure(), 'invoice', '2026-12-01', new \cash\Register(), \invoicing\Invoicing::OUT);

				}, $label);

				$this->assertEquals(['2026-12-20'], array_values(array_unique(\journal\Operation::model()->whereDocument(\preaccounting\FecTakeoverLib::getDocument($eDocumentFinal))->getColumn('date'))), $label.' : la pièce est datée de la finale');
				$this->assertClosed($label);
				$this->assertEquals([0.0, 0.0, 150.00], $this->getSettled(), $label.' : l\'avance est soldée, la vente est en produit de 2026');

			}
		}

	}

	/**
	 * L'acompte payé en décembre n'est rapproché qu'après l'import du reste, sur une opération du 30 décembre : la clôture
	 * demande de supprimer les écritures du reste, qui ont porté la reprise, puis 2026 reçoit la vente.
	 */
	public function testADepositIsReconciledInDecember(): void {

		foreach(['trésorerie, TVA à l\'encaissement', 'livre des recettes'] as $name) {

			$this->keeping = self::KEEPINGS[$name];
			$this->restart();
			$this->setClock('2026-12-18 12:00:00');
			$eSale = $this->createSold(TRUE);
			$this->createDeposit($eSale, 99.30, FALSE);
			$eCashflow = \bank\Cashflow::model()->select(['id', 'amount'])->sort(['id' => SORT_DESC])->get();
			$eDocumentFinal = $this->createFinal($eSale, FALSE);

			// Sans build() : la date d'une opération bancaire vient du relevé
			\bank\Cashflow::model()->update($eCashflow, ['date' => '2026-12-30']);
			$this->importRestFirst($eDocumentFinal, $eCashflow);
			$this->import('2026-12-01');

			$check = $this->getChecks()['takeoverPayment'] ?? NULL;
			$this->assertEquals([ClosingLib::STATUS_BLOCKING, [$eDocumentFinal['id']]], [$check['status'] ?? NULL, ($check === NULL) ? [] : $check['cDocumentTakeover']->getIds()], $name.' : le point bloque, avec la finale');

			\journal\OperationLib::deleteByHash(\preaccounting\FecTakeoverLib::getPayments($eDocumentFinal)->first()['accountingHash']);
			$this->import('2026-12-01');
			$this->import('2027-01-01');
			$this->assertYears($eDocumentFinal, $name);

		}

	}

	/**
	 * Un des deux acomptes n'est jamais payé : le règlement de janvier reprend celui de mai, comme avant, puisqu'aucune pièce
	 * propre ne s'écrira en 2026.
	 */
	public function testAnotherDepositIsUnpaid(): void {

		foreach(['trésorerie, TVA à l\'encaissement', 'livre des recettes'] as $name) {

			$this->keeping = self::KEEPINGS[$name];
			$this->restart();
			$this->setClock('2026-05-10 12:00:00');
			$eSale = $this->createSold(TRUE);
			$this->createDeposit($eSale, 66.20, FALSE);
			$this->import('2026-05-01');
			$this->createDeposit($eSale, 33.10, FALSE);
			// Sans build() : aucun écran ne facture un acompte sans son règlement, et la base en a
			\payment\Payment::model()->whereStructure($this->structure())->whereCashflow(\bank\Cashflow::model()->select('id')->sort(['id' => SORT_DESC])->get())->update(['status' => \payment\Payment::NOT_PAID]);

			$eDocumentFinal = $this->createFinal($eSale, FALSE);
			$this->payNextYear($eDocumentFinal, 66.20);
			$this->import('2026-12-01');
			$this->import('2027-01-01');

			$this->assertEquals(-66.20, $this->getBalances(['4191' => '4191'], 2027)['4191'], $name.' : l\'acompte reçu est repris');

		}

	}

	/** Le reste de janvier importé pendant que l'acompte, payé le 28 décembre, n'a pas d'opération bancaire. */
	private function importRestFirst(\selling\Invoice|\invoicing\Invoicing $eDocumentFinal, \bank\Cashflow $eCashflow): void {

		$ePayment = \payment\Payment::model()
			->select(['id', 'paidAt'])
			->whereStructure($this->structure())
			->whereCashflow($eCashflow)
			->get();

		// Sans build() : le rapprochement de l'acompte est retiré, puis rendu tel quel
		\payment\Payment::model()->whereId($ePayment)->update(['cashflow' => NULL, 'paidAt' => '2026-12-28']);
		$this->payNextYear($eDocumentFinal, 66.20);
		$this->import('2027-01-01');
		\payment\Payment::model()->whereId($ePayment)->update(['cashflow' => $eCashflow, 'paidAt' => $ePayment['paidAt']]);

	}

	/**
	 * 2026 clos avant que la reprise soit réclamée, puis rouvert : sa créance est validée et compte la vente entière. La vente
	 * y est pour 150,00, le règlement de janvier garde la reprise, et la clôture ne demande rien. Une créance validée du seul
	 * reste dû ne compte pas les acomptes, et la clôture réclame leur reprise.
	 */
	public function testAValidatedAccrualCountsTheDeposits(): void {

		foreach(['reste importé avant la réouverture' => TRUE, 'reste importé après' => FALSE] as $label => $isPaidBefore) {

			$this->keeping = self::KEEPINGS['trésorerie, TVA à l\'encaissement'];
			$this->restart();
			$eDocumentFinal = $this->play(TRUE, [FALSE, FALSE], TRUE, self::DUE);
			$this->payNextYear($eDocumentFinal, 66.20);

			$deposits = \selling\InvoiceLib::getById($eDocumentFinal['invoice']['id'])['deposits'];
			\selling\Invoice::model()->whereId($eDocumentFinal['invoice']['id'])->update(['deposits' => []]);
			$this->accrue($this->getCandidates($eDocumentFinal));
			\selling\Invoice::model()->whereId($eDocumentFinal['invoice']['id'])->update(['deposits' => $deposits]);
			$this->validateAccrual();

			if($isPaidBefore) {
				FinancialYear::model()->whereStartDate('2026-01-01')->update(['status' => FinancialYear::CLOSE]);
				FinancialYearLib::deleteCache($this->eStructure);
				$this->import('2027-01-01');
				FinancialYear::model()->whereStartDate('2026-01-01')->update(['status' => FinancialYear::OPEN]);
				FinancialYearLib::deleteCache($this->eStructure);
			}

			$checks = $this->getChecks();
			$this->assertEquals([], array_values(array_intersect(['takeoverImport', 'takeoverPayment', 'takeoverFrozen'], array_keys($checks))), $label.' : la clôture ne demande rien');
			$this->assertReclosable($label);

			$this->import('2026-12-01');
			$this->import('2027-01-01');

			$this->assertEquals([99.30, -9.30, 150.00], $this->getSettled(), $label.' : 2026 garde la vente entière, une fois');
			$this->assertEquals([-99.30, 9.30, 150.00], array_values($this->getBalances(['4191' => '4191', '44587' => '44587', '70' => '70'], 2027)), $label.' : 2027, avant l\'extourne de la créance');

		}

		$this->restart();
		$eDocumentFinal = $this->play(TRUE, [FALSE, FALSE], TRUE, self::DUE);
		$this->setClock('2027-01-05 12:00:00');
		$candidates = array_values(array_filter(
			ClosingAccrualLib::getCandidatesWithExcluded($this->structure(), $this->year(), \account\AccountLib::deferred($this->structure(), $this->year()), cDocumentTakeover: new \Collection())['candidates'],
			fn(array $candidate) => $candidate['document'] === $eDocumentFinal['number']
		));
		$this->assertEquals([66.20], array_column($candidates, 'amountIncludingVat'), 'reste dû constaté : témoin, la créance');
		$this->accrue($candidates);
		$this->validateAccrual();
		$this->assertRefused($eDocumentFinal, 99.30, 'reste dû constaté');

	}

	/** Un exercice rouvert : les écritures de sa créance sont numérotées. */
	private function validateAccrual(): void {

		// Sans build() : la validation numérote tout l'exercice, le cas n'en demande que cette écriture
		\journal\Operation::model()
			->whereHash(ReconciliationLib::getEntryHash(ReconciliationLib::getByCheck($this->year(), ReconciliationLib::CHECK_ACCRUAL)))
			->update(['number' => 1]);

	}

	/** Un règlement du 30 décembre importé après la créance du reste dû : elle le dépasse, sans compter aucun acompte. */
	public function testAPaymentEntersAfterTheAccrual(): void {

		$this->keeping = self::KEEPINGS['trésorerie, TVA à l\'encaissement'];
		$this->restart();
		$eDocumentFinal = $this->play(TRUE, [FALSE, FALSE], FALSE, self::DUE);
		$this->import('2026-12-01');
		$this->setClock('2027-01-05 12:00:00');
		$this->accrue($this->getCandidates($eDocumentFinal));

		$this->setClock('2026-12-30 12:00:00');
		$this->payPaperFinal($eDocumentFinal, 30.00);
		$this->import('2026-12-01');
		$this->setClock('2027-01-05 12:00:00');

		$check = $this->getChecks()['accrual'];
		$html = new ClosingAccrualUi()->closeCheckDetail($this->structure(), $this->year(), $check + ClosingAccrualLib::getScreenData($this->year(), $check));

		$this->assertEquals([$eDocumentFinal['id']], $check['cDocumentAccruedBefore']->getIds(), 'la créance est à reprendre');
		$this->assertTrue(str_contains($html, \util\TextUi::money(36.20)), 'l\'écran dit le reste dû');
		$this->assertFalse(str_contains($html, 'acompte'), 'il ne met pas l\'écart sur les acomptes');

		$hash = ReconciliationLib::getEntryHash(ReconciliationLib::getByCheck($this->year(), ReconciliationLib::CHECK_ACCRUAL));
		$this->validateAccrual();
		$this->assertFalse(array_key_exists('takeoverFrozen', $this->getChecks()), 'créance validée : elle ne compte aucun acompte deux fois');
		\journal\Operation::model()->whereHash($hash)->update(['number' => NULL]);

		$this->accrue($this->getCandidates($eDocumentFinal));
		$this->assertEquals([0.0, 0.0, 150.00], $this->getSettled(), 'écritures reprises');
		$this->assertClosed('écritures reprises');

	}

	/**
	 * Une vente de décembre constatée à la clôture, puis facturée en janvier à l'engagement et soldée par son acompte : la
	 * pièce de la finale porte la taxe une fois. L'ouverture a extourné la constatation d'un exercice à l'engagement, et gardé
	 * celle d'un exercice en trésorerie, que l'acompte de janvier règle.
	 */
	public function testAnAccruedSaleIsInvoicedNextYear(): void {

		foreach([
			'engagement, TVA à l\'encaissement' => [FinancialYear::ACCRUAL, \structure\Configuration::CASH],
			'engagement, TVA sur les débits' => [FinancialYear::ACCRUAL, \structure\Configuration::DEBIT],
			'trésorerie, TVA à l\'encaissement' => [FinancialYear::CASH, \structure\Configuration::CASH],
		] as $name => [$accountingType, $vatChargeability]) {

			$isAccrual = ($accountingType === FinancialYear::ACCRUAL);
			$this->keeping = [FinancialYear::ACCOUNTING, $accountingType, $vatChargeability, TRUE];
			$this->restart();
			// Sans build() : le décor pose la tenue de l'exercice suivant
			FinancialYear::model()->whereStartDate('2027-01-01')->update(['accountingType' => FinancialYear::ACCRUAL]);

			$this->setClock('2026-05-10 12:00:00');
			$eSale = $this->createSaleWithItems([[120.00, $isAccrual ? 5.5 : 20.0]], ['hasVat' => TRUE], withPayment: FALSE);
			\selling\Sale::model()->update($eSale, ['deliveredAt' => '2026-12-20']);

			if($isAccrual) {
				$this->createDeposit($eSale, 120.00, FALSE);
				$this->import('2026-05-01');
				$this->replaceItems($eSale, [[120.00, 20.0]]);
				$this->setClock('2027-01-05 12:00:00');
				$this->setInvoiceGenerated($this->createInvoice(\selling\SaleLib::getById($eSale['id'])));
			}

			$cAccount = \account\AccountLib::deferred($this->structure(), $this->year());
			$candidates = array_values(array_filter(
				ClosingAccrualLib::getCandidates($this->structure(), $this->year(), $cAccount),
				fn(array $candidate) => $candidate['source'] === ClosingAccrualLib::SOURCE_SALE and $candidate['id'] === $eSale['id'],
			));
			$this->assertEquals([[120.00, 20.00]], array_map(fn(array $candidate) => [$candidate['amountIncludingVat'], $candidate['vat']], $candidates), $name.' : témoin, la vente constatée');
			$this->accrue($candidates);
			$this->assertClosed($name);

			$this->setAdminOnline();
			FinancialYearLib::openFinancialYear(FinancialYearLib::getNextFinancialYear($this->year()), [(string)\journal\JournalCodeLib::askReversable()['id']]);
			FinancialYearLib::deleteCache($this->eStructure);

			if($isAccrual === FALSE) {
				$this->setClock('2027-01-10 12:00:00');
				$this->createDeposit($eSale, 120.00, FALSE);
				$this->import('2027-01-01');
				$this->setInvoiceGenerated($this->createInvoice(\selling\SaleLib::getById($eSale['id'])));
			}

			$this->import('2027-01-01');

			$this->assertEquals(
				['advance' => 0.0, 'vatAdvance' => 0.0, 'vatPending' => 0.0, 'vat' => 20.00, 'sold' => 0.0],
				$this->getBalances(['advance' => '4191', 'vatAdvance' => '44587', 'vatPending' => '44588', 'vat' => '44571', 'sold' => '70'], 2027),
				$name.' : la taxe une fois, et le produit reste à 2026'
			);

		}

	}

	private function payNextYear(\selling\Invoice|\invoicing\Invoicing $eDocumentFinal, float $amount): void {

		$this->setClock('2027-01-05 12:00:00');
		($eDocumentFinal instanceof \invoicing\Invoicing) ? $this->payFinal($eDocumentFinal, $amount) : $this->payPaperFinal($eDocumentFinal, $amount);

	}

	/**
	 * 2026 clôturé, la créance du reste dû constatée en trésorerie : la vente y est entière, et rien ne reste en avance. Au
	 * livre, la recette de janvier est de 2027.
	 */
	private function assertYears(\selling\Invoice|\invoicing\Invoicing $eDocumentFinal, string $label): void {

		$isBook = $this->year()->isCashReceipts();

		$this->accrue($this->getCandidates($eDocumentFinal));
		$this->assertClosed($label);

		$this->assertEquals([0.0, 0.0, $isBook ? 90.00 : 150.00], $this->getSettled(), $label.' : 2026');
		$this->assertEquals([0.0, 0.0, 60.00], array_values($this->getBalances(['4191' => '4191', '44587' => '44587', '70' => '70'], 2027)), $label.' : 2027, avant l\'extourne de la créance');

	}

	/** Sans date, la facture est partie et la plateforme ne l'a pas encore rendue (`\pdp\SuperpdpBuilderLib::buildInvoiceSkeleton()`). */
	private function setReturned(\invoicing\Invoicing $eInvoicing, ?string $date, ?string $pdpStatus = \invoicing\InvoicingSetting::STATUS_RECEIVED): void {

		// Sans build() : l'envoi et la synchronisation écrivent le statut et la date, aucun formulaire ne les saisit
		\invoicing\Invoicing::model()->update($eInvoicing, [
			'status' => ($date === NULL) ? \invoicing\Invoicing::WAITING : \invoicing\Invoicing::SYNCHRONIZED,
			'date' => $date,
			'pdpStatus' => $pdpStatus,
		]);

	}

	/** @return array{int, int} Ce que la synthèse de l'import compte aux factures de décembre 2026, et ce que l'écran de ce mois en liste */
	private function getDecember(): array {

		$source = array_find(\preaccounting\ResumeLib::getImportSummary($this->structure())['months']['2026-12']['sources'], fn(array $source) => $source['type'] === 'invoice');
		[$cDocument, $cOperation] = \preaccounting\ImportLib::getSourceOperations($this->structure(), '2026-12', $source);

		return [$source['todo'], $cDocument->count() + $cOperation->count()];

	}

	/** Le relevé de `preaccounting/configure/depositTakeoverMissing` nomme-t-il cette finale ? */
	private function isReported(\invoicing\Invoicing $eInvoicingFinal): bool {
		return array_any(\preaccounting\FecTakeoverLib::getReport(), fn(array $line) => $line['type'] === 'invoicing' and $line['id'] === $eInvoicingFinal['id']);
	}

	/** Le point bloque, nomme la finale et son montant, et la clôture refuse pour cette seule raison sans rien écrire. */
	private function assertRefused(\selling\Invoice|\invoicing\Invoicing $eDocumentFinal, float $amount, string $label): string {

		$check = $this->getChecks()['takeoverImport'] ?? NULL;

		$this->assertEquals([ClosingLib::STATUS_BLOCKING, [$eDocumentFinal['id']], [$amount]], [$check['status'], $check['cDocumentTakeover']->getIds(), array_column($check['cDocumentTakeover']->getColumn('takeover'), 'amount')], $label.' : le point bloque, avec la finale et son montant');

		$html = new \preaccounting\ImportUi()->getTakeovers($this->viewYear('2027-01-05'), $check['cDocumentTakeover']);

		$this->assertTrue(str_contains($html, $eDocumentFinal['number']), $label.' : la finale est nommée');
		$this->assertTrue(str_contains($html, $this->getYearUrl('2026-12-20').'/import/importer?from=2026-12-01"'), $label.' : le lien mène à son mois, dans l\'exercice de la facture');

		$this->assertNotClosed(self::REFUSAL, $label);

		return $html;

	}

	/** Le point bloque, nomme la finale, sa date et son montant, et mène à sa fiche : l'import de son mois ne la prendrait pas. */
	private function assertAwaited(\invoicing\Invoicing $eInvoicingFinal, float $amount, string $label): void {

		$check = $this->getChecks()['takeoverImport'] ?? NULL;

		$this->assertEquals([ClosingLib::STATUS_BLOCKING, [$eInvoicingFinal['id']], [$amount]], [$check['status'], $check['cDocumentTakeover']->getIds(), array_column($check['cDocumentTakeover']->getColumn('takeover'), 'amount')], $label.' : le point bloque, avec la finale et son montant');

		$html = new \preaccounting\ImportUi()->getTakeovers($this->structure(), $check['cDocumentTakeover']);

		$this->assertTrue(str_contains($html, $eInvoicingFinal['number']) and str_contains($html, \util\DateUi::numeric('2026-12-20', \util\DateUi::DATE)), $label.' : la finale est nommée, à la date de sa facture');
		$this->assertTrue(str_contains(strip_tags($html), \util\TextUi::money($amount).' d\'acompte à reprendre'), $label.' : le montant est ce qui reste à reprendre');
		$this->assertTrue(str_contains($html, 'En attente du retour de la plateforme agréée') and str_contains($html, \invoicing\InvoicingUi::url($eInvoicingFinal)), $label.' : elle est attendue, et le lien mène à sa fiche');
		$this->assertFalse(str_contains($html, '/import/importer?from=2026-12-01'), $label.' : pas à l\'import');

	}

	/** La tenue de ce nom, sans les déclarations déposées du décor, qui prendraient les écritures du cas. */
	private function restartUndeclared(string $name): void {

		$this->keeping = (self::KEEPINGS + self::ACCRUALS + self::ACCRUAL_WITHOUT_VAT)[$name];
		$this->restart();
		\vat\Declaration::model()->whereId('!=', NULL)->delete();

	}

	/** Une pièce enregistrée par « Enregistrer une écriture », une ligne par `[compte, sens, montant, taux, règle, TVA de la ligne]`. */
	private function enter(array $lines, string $document, string $date = '2026-12-31'): void {

		$input = ['financialYear' => FinancialYearLib::getByDate($date)['id']];

		foreach($lines as $index => $line) {

			[$class, $type, $amount] = $line;

			$input['date'][$index] = $date;
			$input['accountNumber'][$index] = $class;
			$input['accountLabel'][$index] = \account\AccountLabelLib::pad($class);
			$input['description'][$index] = 'Reprise des acomptes';
			$input['document'][$index] = $document;
			$input['type'][$index] = $type;
			$input['amount'][$index] = $amount;
			$input['vatRate'][$index] = $line[3] ?? 0.0;
			$input['vatValue'][$index] = $line[5] ?? 0.0;

			// Sans règle choisie, le formulaire laisse celle du compte
			if(isset($line[4])) {
				$input['vatRule'][$index] = $line[4];
			}

		}

		\journal\OperationCreateLib::create($this->structure(), $input);

	}

	/**
	 * Les cases du mois sur la CA3, et de son année sur le 3517-AGR et le 3517-S.
	 *
	 * @return array<string, array<string, float>>
	 */
	private function getBoxes(string $month): array {

		$year = substr($month, 0, 4);
		$annual = [$year.'-01-01', $year.'-12-31'];
		$boxes = [];

		foreach([
			\vat\Declaration::CA3 => [$month.'-01', date('Y-m-t', strtotime($month.'-01'))],
			\vat\Declaration::CA12A => $annual,
			\vat\Declaration::CA12 => $annual,
		] as $cerfa => [$from, $to]) {

			$eDeclaration = new \vat\Declaration(['cerfa' => $cerfa, 'cerfaYear' => (int)$year, 'from' => $from, 'to' => $to, 'data' => ['0010' => 0], 'refundEvent' => NULL]);
			$data = \vat\VatLib::getVatDataDeclaration($this->structure(), FinancialYearLib::getByDate($from), \vat\VatLib::getSearchForPeriod($from, $to), precision: 2, eDeclaration: $eDeclaration);

			foreach(self::BOXES as $box) {
				$boxes[$cerfa][$box] = (float)($data[$box] ?? 0.0);
			}

		}

		return $boxes;

	}

	/** Seules ces cases ont bougé depuis la lecture `$before`, sur les trois formulaires. */
	private function assertBoxes(array $before, string $month, array $expected, string $label): void {

		foreach($this->getBoxes($month) as $cerfa => $boxes) {

			$moved = [];

			foreach($boxes as $box => $amount) {
				$moved[$box] = round($amount - $before[$cerfa][$box], 2);
			}

			$this->assertEquals($expected, array_filter($moved, fn(float $amount) => $amount !== 0.0), $label.' : les cases de '.$month.' sur '.$cerfa);

		}

	}

	/** Ce que le cas a écrit en 2027 sous ces comptes, au crédit. */
	private function assertNextYear(array $expected, string $label): void {
		$this->assertEquals($expected, $this->getBalances(array_combine(array_keys($expected), array_map(strval(...), array_keys($expected))), 2027), $label);
	}

	/** La clôture refuse pour cette seule cause, sans rien écrire. */
	private function assertNotClosed(string $cause, string $label): void {

		$count = $this->countOperations();
		$fw = new \FailWatch();

		$this->assertFalse(ClosingLib::closeFinancialYear($this->structure(), $this->year()), $label.' : la clôture est refusée');
		$this->assertEquals([$cause], array_column($fw->get(), 1), $label.' : pour cette seule raison');
		$this->assertEquals($count, $this->countOperations(), $label.' : rien d\'écrit');

	}

	/** Un seul point, sans blocage, avec la finale et le montant que les acomptes ont fait entrer au mauvais endroit. */
	private function assertFrozen(array $checks, \selling\Invoice|\invoicing\Invoicing $eDocumentFinal, bool $isTwice, string $label): void {

		$check = $checks['takeoverFrozen'] ?? NULL;

		$this->assertEquals(
			[ClosingLib::STATUS_WATCH, [[$eDocumentFinal['id'], 90.00, $isTwice]]],
			[$check['status'] ?? NULL, array_map(fn(array $frozen) => [$frozen['eDocument']['id'], $frozen['sold'], $frozen['isTwice']], $check['frozen'] ?? [])],
			$label.' : la clôture dit le montant, sans bloquer'
		);

		$html = new FinancialYearUi()->closeChecks($this->structure(), $this->year(), [$check], ClosingLib::summarizeChecks([$check]), withPhases: FALSE);

		$this->assertTrue(str_contains($html, $eDocumentFinal['number']) and str_contains($html, \util\TextUi::money(90.00)), $label.' : l\'écran donne la finale et le montant');

	}

	/** Rouvert, l'exercice se referme : la mention n'est pas un refus. */
	private function assertReclosable(string $label): void {

		$eFinancialYear = $this->year();
		$failing = $eFinancialYear->isCashReceipts() ?
			ClosingLib::getCashReceiptsFailing(ClosingLib::getCashReceiptsChecks($this->structure(), $eFinancialYear), ClosingLib::CLOSE_REFUSALS_CASH_RECEIPTS) :
			ClosingLib::checkReclose($eFinancialYear);

		$this->assertTrue($failing === [] or $failing === NULL, $label.' : rien n\'empêche de refermer');

	}

	private function assertClosed(string $label): void {

		$fw = new \FailWatch();

		$this->assertTrue(ClosingLib::closeFinancialYear($this->structure(), $this->year()), $label.' : la clôture passe');
		$this->assertEquals([], array_column($fw->get(), 1), $label.' : sans refus');

	}

	/** Les points de la clôture de 2026, sous leur clé. */
	private function getChecks(): array {

		$eStructure = $this->structure();
		$eFinancialYear = $this->year();

		$checks = $eFinancialYear->isCashReceipts() ?
			ClosingLib::getCashReceiptsCloseChecks($eStructure, $eFinancialYear, ClosingLib::getCashReceiptsChecks($eStructure, $eFinancialYear), array_merge(ClosingLib::CLOSE_REFUSALS_CASH_RECEIPTS, ClosingLib::CLOSE_WARNINGS_CASH_RECEIPTS)) :
			ClosingLib::getChecks($eStructure, $eFinancialYear, ClosingLib::getChecksData($eStructure, $eFinancialYear));

		return array_column($checks, NULL, 'key');

	}

	/** Les points que l'écran de clôture montre, à une personne qui tient la comptabilité. */
	private function getScreenChecks(): array {

		$this->setAdminOnline();
		$eStructure = $this->structure();
		$eFinancialYear = $this->year();

		return ClosingLib::getScreenChecks($eStructure, $eFinancialYear, ClosingLib::getChecksData($eStructure, $eFinancialYear));

	}

	private function renderPage(): string {

		$checks = $this->getScreenChecks();

		return new FinancialYearUi()->closeChecks($this->structure(), $this->year(), $checks, ClosingLib::summarizeChecks($checks));

	}

	/** Ce que dit le point des créances quand la liste ne propose aucune pièce : celles du décor en sont retirées. */
	private function isNothingDue(): bool {

		$check = array_column($this->getScreenChecks(), NULL, 'key')['accrual'];

		return str_contains(new ClosingAccrualUi()->closeCheckDetail($this->structure(), $this->year(), ['candidates' => [], 'manualCandidates' => []] + $check), 'était encore due au');

	}

	private function getCandidates(\selling\Invoice|\invoicing\Invoicing $eDocumentFinal): array {

		$eStructure = $this->structure();

		return array_values(array_filter(
			ClosingAccrualLib::getCandidates($eStructure, $this->year(), \account\AccountLib::deferred($eStructure, $this->year())),
			fn(array $candidate) => $candidate['document'] === $eDocumentFinal['number']
		));

	}

	/** Constate ces créances proposées, et celles que la structure ajoute à la main. */
	private function accrue(array $candidates, array $manualCandidates = []): void {

		if($candidates !== [] or $manualCandidates !== []) {

			$cAccount = \account\AccountLib::deferred($this->structure(), $this->year());
			$candidates = array_map(fn(array $candidate) => ['isChecked' => TRUE] + $candidate, $candidates);

			ClosingAccrualLib::writeEntry(
				$this->year(),
				ReconciliationLib::getEntryHolder($this->year(), ReconciliationLib::CHECK_ACCRUAL, ReconciliationLib::CHECK_ACCRUAL),
				$candidates,
				ClosingAccrualLib::getEntryLines([...$candidates, ...$manualCandidates], $cAccount, $this->year()),
				'Constatation du décor'
			);

		}

	}

	/** Le 4191, le 44587 et les ventes de 2026. */
	private function getSettled(): array {
		return array_values($this->getBalances(['4191' => '4191', '44587' => '44587', '70' => '70'], 2026));
	}

	/** La structure comme l'écran la lit quand l'exercice de cette date est le dernier consulté. */
	private function viewYear(string $date): \structure\Structure {

		$eStructure = $this->structure();
		$eStructure['eFinancialYear'] = FinancialYearLib::getByDate($date);

		return $eStructure;

	}

	private function getYearUrl(string $date): string {
		return 'href="/'.$this->eStructure['id'].'/exercice/'.FinancialYearLib::getByDate($date)['id'];
	}

	private function year(): FinancialYear {

		FinancialYearLib::deleteCache($this->eStructure);

		return FinancialYearLib::getByDate('2026-12-20');

	}

}
?>
