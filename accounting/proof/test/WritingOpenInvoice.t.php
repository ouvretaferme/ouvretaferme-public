<?php
namespace proof;

/**
 * À l'engagement, une charge ou une immobilisation passée en direct depuis une opération bancaire, alors que le
 * fournisseur a déjà une facture inscrite à son compte et pas réglée, compterait l'achat deux fois
 * (`\bank\WritingAlertLib::check()`) :
 * - la même pièce se refuse, quel que soit le montant, groupe de lettrage partiel compris ;
 * - cette pièce complétée, quand une autre facture a le même numéro, ne laisse que le doute du même montant ;
 * - le même montant sans la pièce est un doute, que la case levée par la clé de la facture vue laisse passer, et une
 *   autre clé non ;
 * - un autre montant, un autre fournisseur, une grille qui règle le compte fournisseur ne disent rien ;
 * - un avoir remboursé suit la règle en sens inverse, une immobilisation au 404 comme une charge ;
 * - une facture rattachée sans écriture, datée d'un exercice précédent encore ouvert, se refuse ; du même exercice,
 *   d'un exercice clos, d'avant le premier exercice ou de l'exercice suivant, elle fait douter ;
 * - en trésorerie et au livre des recettes, rien.
 * Ces règles se jugent sur des grilles posées en mémoire, et les refus de la page se jouent à part
 * (`WritingOpenInvoiceRefused.t.php`). Ici, la page se rejoue sur les enregistrements qui passent : la case cochée, et
 * les régimes où la règle se tait.
 *
 * Lancement : dev/test package=proof file=WritingOpenInvoice
 */
class WritingOpenInvoiceTest extends WritingOpenInvoiceFixtureTest {

	public function testRules(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$accountingTypes = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS)
				? [\financialYear\FinancialYear::CASH]
				: [\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::CASH];

			foreach($accountingTypes as $accountingType) {

				$this->setRegime($accountingMode, $accountingType, $hasVat);

				$regime = $accountingMode.', '.$accountingType.($hasVat ? ', assujettie' : ', non assujettie');

				if($accountingType === \financialYear\FinancialYear::ACCRUAL) {
					$this->checkAmount($regime, $hasVat);
					$this->checkDocument($regime);
					$this->checkDocumentReused($regime);
					$this->checkUnrelated($regime);
					$this->checkCreditNote($regime);
					$this->checkAsset($regime);
					$this->checkSupplierFallback($regime);
					$this->checkProofWithoutWriting($regime, $hasVat);
					$this->checkProofClosed($regime, $hasVat);
					$this->checkAccruedClosed($regime, $hasVat);
					$this->checkProofBeforeFirst($regime, $hasVat);
					$this->checkProofNext($regime, $hasVat);
					$this->checkCreditNoteNext($regime, $hasVat);
				} else {
					$this->checkSilent($regime);
				}

			}

		});

	}

	/** Le même montant sans la pièce : le doute, levé par sa clé, pas par une autre. */
	private function checkAmount(string $regime, bool $hasVat): void {

		[$eCashflow, $eThirdParty, $amount] = $this->createWaiting();
		$hash = $this->createInvoice($eThirdParty, $amount, document: 'FA-'.uniqid());
		$key = \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::OPEN_INVOICE, $this->getSupplierLine($hash));

		$lines = $hasVat
			? [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $eThirdParty], [self::VAT_DEDUCTIBLE, \journal\Operation::DEBIT, $eThirdParty]]
			: [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $eThirdParty]];

		$this->assertEquals([['Cashflow::writingAlert.check'], [$key]], $this->judge($eCashflow, $lines), $regime.' : le même montant chez le même fournisseur est un doute, nommé par la facture vue');
		$this->assertEquals([[], []], $this->judge($eCashflow, $lines, [$key]), $regime.' : la case cochée sur cette facture laisse passer');
		$this->assertEquals([['Cashflow::writingAlert.check'], [$key]], $this->judge($eCashflow, $lines, [\bank\WritingAlertLib::OPEN_INVOICE.'-1']), $regime.' : une case cochée sur une autre facture ne lève pas le doute');
		$this->assertEquals([[], []], $this->judge($eCashflow, [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $eThirdParty], [self::SUPPLIER, \journal\Operation::DEBIT, $eThirdParty]]), $regime.' : une grille qui passe par le compte du fournisseur ne relève pas de la règle');

		// Par la page : la case cochée enregistre la charge, que la structure dit sans rapport avec la facture
		$cOperation = $this->choose($eCashflow);
		$this->assertEquals([], $this->post($eCashflow, $cOperation, [$key]), $regime.' : la page enregistre avec la case cochée');
		$this->assertEquals(\bank\Cashflow::ALLOCATED, \bank\CashflowLib::getById($eCashflow['id'])['status'], $regime.' : l\'opération est attribuée');
		$this->assertEquals($amount, $this->getDebt($eThirdParty), $regime.' : la facture reste due');

	}

	/** La même pièce, quel que soit le montant, et dans un groupe de lettrage partiel. */
	private function checkDocument(string $regime): void {

		[$eCashflow, $eThirdParty, $amount] = $this->createWaiting();
		$document = 'FA-'.uniqid();
		$this->createInvoice($eThirdParty, round($amount + 50, 2), document: $document);

		$this->assertEquals([['Cashflow::writingAlert.openInvoiceDocument'], []], $this->judge($eCashflow, [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $eThirdParty, $document]]), $regime.' : la même pièce se refuse, à un autre montant');
		$this->assertEquals([['Cashflow::writingAlert.openInvoiceDocument'], []], $this->judge($eCashflow, [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $eThirdParty, mb_strtolower($document)]]), $regime.' : la même pièce tapée en minuscules se refuse aussi');
		$this->assertEquals([[], []], $this->judge($eCashflow, [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $eThirdParty, 'FA-AUTRE-'.uniqid()]]), $regime.' : une autre pièce à un autre montant passe');

		// Sans build() : le lettrage partiel qu'un premier règlement aurait posé, qui n'est pas l'objet du cas
		[$eCashflow, $eThirdParty, $amount] = $this->createWaiting();
		$document = 'FA-'.uniqid();
		$hash = $this->createInvoice($eThirdParty, round($amount + 200, 2), document: $document);
		\journal\Operation::model()->whereHash($hash)->whereType(\journal\Operation::CREDIT)->update(['lettering' => 'zz']);

		$this->assertEquals([['Cashflow::writingAlert.openInvoiceDocument'], []], $this->judge($eCashflow, [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $eThirdParty, $document]]), $regime.' : le solde d\'une facture partiellement lettrée, sous sa pièce, se refuse');

		\journal\Operation::model()->whereHash($hash)->whereType(\journal\Operation::CREDIT)->update(['lettering' => 'ZZ', 'letteredAt' => '2026-10-02']);
		$this->assertEquals([[], []], $this->judge($eCashflow, [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $eThirdParty, $document]]), $regime.' : une facture soldée par son lettrage ne se reconnait plus');

	}

	/** Le même numéro sur la facture de chaque mois : la pièce complétée ramène au doute, et la charge du mois s'enregistre. */
	private function checkDocumentReused(string $regime): void {

		[$eCashflow, $eThirdParty, $amount] = $this->createWaiting();
		$document = 'BAIL-'.uniqid();
		$documentMonth = $document.' octobre';
		$hash = $this->createInvoice($eThirdParty, $amount, document: $document);
		$key = \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::OPEN_INVOICE, $this->getSupplierLine($hash));

		$this->assertEquals([['Cashflow::writingAlert.openInvoiceDocument'], []], $this->judge($eCashflow, [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $eThirdParty, $document]]), $regime.' : la même pièce au même montant se refuse');
		$this->assertEquals([['Cashflow::writingAlert.openInvoiceDocument'], []], $this->judge($eCashflow, [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $eThirdParty, $document]], [$key]), $regime.' : aucune case ne lève ce refus');
		$this->assertEquals([['Cashflow::writingAlert.check'], [$key]], $this->judge($eCashflow, [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $eThirdParty, $documentMonth]]), $regime.' : la pièce complétée ne laisse que le doute du même montant');

		// Par la page : la pièce complétée et la case cochée
		$this->assertEquals(0.0, $this->getDebit($eCashflow), $regime.' : aucune charge avant l\'enregistrement');
		$this->assertEquals([], $this->post($eCashflow, $this->choose($eCashflow), [$key], $documentMonth), $regime.' : la page enregistre la charge de l\'autre facture');
		$this->assertEquals($amount, $this->getDebit($eCashflow), $regime.' : une charge de plus, du montant de l\'opération');
		$this->assertEquals($amount, $this->getDebt($eThirdParty), $regime.' : la facture au même numéro reste due au 401');

	}

	/** Un autre montant, un autre fournisseur : rien. */
	private function checkUnrelated(string $regime): void {

		[$eCashflow, $eThirdParty, $amount] = $this->createWaiting();
		$this->createInvoice($eThirdParty, round($amount + 50, 2));
		$this->assertEquals([[], []], $this->judge($eCashflow, [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $eThirdParty]]), $regime.' : un autre montant chez le même fournisseur passe');

		[$eCashflow, $eThirdParty, $amount] = $this->createWaiting();
		$this->createInvoice($this->createThirdPartyByName('Autre fournisseur '.uniqid()), $amount);
		$this->assertEquals([[], []], $this->judge($eCashflow, [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $eThirdParty]]), $regime.' : le même montant chez un autre fournisseur passe');

		// Par la page : l'enregistrement passe et la charge est la seule
		$this->assertEquals([], $this->post($eCashflow, $this->choose($eCashflow)), $regime.' : la page enregistre la charge sans rapport');
		$this->assertEquals(\bank\Cashflow::ALLOCATED, \bank\CashflowLib::getById($eCashflow['id'])['status'], $regime.' : l\'opération sans rapport est attribuée');

	}

	/** Le remboursement d'un avoir ouvert crédite la charge que l'avoir a déjà diminuée. */
	private function checkCreditNote(string $regime): void {

		$amount = round(100 + mt_rand(1, 99999) / 100, 2);
		$eThirdParty = $this->createThirdPartyByName('Fournisseur avoir '.uniqid());
		$eCashflow = $this->createSuggested(\bank\Cashflow::CREDIT, $amount, $eThirdParty);

		$hash = $this->createGroup($amount, 'Avoir', '2026-10-01', [
			[self::SUPPLIER, \journal\Operation::DEBIT],
			[self::ACCOUNT_PURCHASE, \journal\Operation::CREDIT],
		], $eThirdParty);

		$key = \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::OPEN_INVOICE, $this->getSupplierLine($hash));

		$this->assertEquals([['Cashflow::writingAlert.check'], [$key]], $this->judge($eCashflow, [[self::ACCOUNT_PURCHASE, \journal\Operation::CREDIT, $eThirdParty]]), $regime.' : le remboursement d\'un avoir ouvert passé en charge est un doute');
		$this->assertEquals([[], []], $this->judge($eCashflow, [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $eThirdParty]]), $regime.' : une ligne de charge dans l\'autre sens ne relève pas de la règle');

	}

	/** Une immobilisation, sa facture au 404. */
	private function checkAsset(string $regime): void {

		if($this->requireAccount(self::ASSET) === FALSE or $this->requireAccount(self::ASSET_SUPPLIER) === FALSE) {
			return;
		}

		[$eCashflow, $eThirdParty, $amount] = $this->createWaiting();

		$hash = $this->createGroup($amount, 'Facture d\'immobilisation', '2026-10-01', [
			[self::ASSET, \journal\Operation::DEBIT],
			[self::ASSET_SUPPLIER, \journal\Operation::CREDIT],
		], $eThirdParty);

		$key = \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::OPEN_INVOICE, $this->getSupplierLine($hash));

		$this->assertEquals([['Cashflow::writingAlert.check'], [$key]], $this->judge($eCashflow, [[self::ASSET, \journal\Operation::DEBIT, $eThirdParty]]), $regime.' : une immobilisation passée en direct sur une facture au 404 est un doute');

	}

	/** Le fournisseur se lit dans la grille, à défaut sur le justificatif, à défaut sur ce que la banque a reconnu. */
	private function checkSupplierFallback(string $regime): void {

		[$eCashflow, $eThirdParty, $amount] = $this->createWaiting();
		$hash = $this->createInvoice($eThirdParty, $amount);
		$key = \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::OPEN_INVOICE, $this->getSupplierLine($hash));

		$this->assertEquals([['Cashflow::writingAlert.check'], [$key]], $this->judge($eCashflow, [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, new \thirdParty\ThirdParty()]]), $regime.' : sans tiers sur la ligne, le tiers reconnu par la banque désigne le fournisseur');
		$this->assertEquals([[], []], $this->judge($eCashflow, [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $this->createThirdPartyByName('Autre tiers '.uniqid())]]), $regime.' : le tiers de la ligne passe avant celui de la banque');

	}

	/**
	 * Une facture rattachée sans écriture : du même exercice, le doute, que sa case lève ; d'un exercice précédent
	 * encore ouvert, le refus, que la case d'un autre doute ne lève pas.
	 */
	private function checkProofWithoutWriting(string $regime, bool $hasVat): void {

		[$eProof, $eCashflow] = $this->createAttached($hasVat);
		$lines = [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, new \thirdParty\ThirdParty()]];
		$key = \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::PROOF_INVOICE, $eProof);

		$this->assertFalse($this->isYearDoubted($eCashflow), $regime.' : du même exercice, le panneau annonce l\'enregistrement au compte du fournisseur');

		$this->assertEquals([['Cashflow::writingAlert.check'], [$key]], $this->judge($eCashflow, $lines), $regime.' : une facture rattachée du même exercice fait douter de la charge directe');
		$this->assertEquals([[], []], $this->judge($eCashflow, $lines, [$key]), $regime.' : la case du justificatif lève le doute');

		$this->assertEquals([], $this->post($eCashflow, $this->choose($eCashflow), [$key]), $regime.' : la page enregistre la charge directe, case cochée');
		$this->assertEquals(abs($eCashflow['amount']), $this->getDebit($eCashflow), $regime.' : une seule charge, lue par les écritures de l\'opération');

		// Deux doutes ensemble : la case cochée la première reste cochée tant que l'autre n'est pas levée
		[$eProof, $eCashflow, $eThirdParty] = $this->createAttached($hasVat);
		$keyProof = \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::PROOF_INVOICE, $eProof);
		$keyOpen = \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::OPEN_INVOICE, $this->getSupplierLine($this->createInvoice($eThirdParty, abs($eCashflow['amount']))));

		$this->assertEquals([['Cashflow::writingAlert.check'], [$keyProof, $keyOpen]], $this->judge($eCashflow, $lines), $regime.' : le justificatif et la facture ouverte font douter ensemble');
		$this->assertEquals([['Cashflow::writingAlert.check'], [$keyProof, $keyOpen]], $this->judge($eCashflow, $lines, [$keyProof], [$keyProof]), $regime.' : une seule case levée, les deux restent à l\'écran');
		$this->assertEquals([['Cashflow::writingAlert.check'], [$keyProof, $keyOpen]], $this->judge($eCashflow, $lines, [$keyOpen], [$keyOpen]), $regime.' : et dans l\'autre ordre');
		$this->assertEquals([[], []], $this->judge($eCashflow, $lines, [$keyProof, $keyOpen]), $regime.' : les deux cases lèvent les deux doutes');

		$eFinancialYearPrevious = $this->openPrevious();
		[$eProof, $eCashflow] = $this->createAttached($hasVat, date('Y-m-d', strtotime($eFinancialYearPrevious['endDate'].' - 10 days')));

		$this->assertFalse($this->isYearDoubted($eCashflow), $regime.' : d\'un exercice précédent ouvert, il l\'annonce aussi');
		$this->assertEquals([['Cashflow::writingAlert.proofInvoiceYear'], []], $this->judge($eCashflow, $lines), $regime.' : une facture rattachée d\'un exercice précédent ouvert refuse la charge directe');

	}

	/**
	 * D'un exercice clos, la facture ne peut plus s'y enregistrer, et sa charge va à l'exercice ouvert (PCG, art. 1031-4) :
	 * un doute, puisque la clôture a pu la compter, que la case lève. La date de la facture reste lisible sur la pièce.
	 */
	private function checkProofClosed(string $regime, bool $hasVat): void {

		$eFinancialYearPrevious = $this->openPrevious();

		// Sans FinancialYearLib : la clôture écrirait ses écritures, seul compte ici l'état de l'exercice
		\financialYear\FinancialYear::model()->update($eFinancialYearPrevious, ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => \Clock::date()]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$date = date('Y-m-d', strtotime($eFinancialYearPrevious['endDate'].' - 10 days'));
		[$eProof, $eCashflow] = $this->createAttached($hasVat, $date);
		$lines = [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, new \thirdParty\ThirdParty()]];
		$key = \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::PROOF_INVOICE_CLOSED, $eProof);

		$this->assertTrue($this->isYearDoubted($eCashflow), $regime.' : le panneau n\'annonce pas l\'enregistrement au compte du fournisseur, que ce doute contredirait');

		$this->assertEquals([['Cashflow::writingAlert.check'], [$key]], $this->judge($eCashflow, $lines), $regime.' : une facture rattachée d\'un exercice clos fait vérifier qu\'elle n\'y a pas été comptée');
		$this->assertEquals([['Cashflow::writingAlert.check'], [$key]], $this->judge($eCashflow, $lines, [\bank\WritingAlertLib::getKey(\bank\WritingAlertLib::PROOF_INVOICE, $eProof)]), $regime.' : la case du même exercice ne lève pas ce doute');

		$this->assertEquals([], $this->post($eCashflow, $this->choose($eCashflow), [$key]), $regime.' : la page enregistre la charge, case cochée');
		$this->assertEquals(abs($eCashflow['amount']), $this->getDebit($eCashflow), $regime.' : la charge de l\'exercice clos s\'inscrit une fois, dans l\'exercice de l\'opération');
		$this->assertEquals([$date], $this->getProofDates($eCashflow), $regime.' : la pièce de l\'opération garde la date de la facture');

	}

	/**
	 * De l'exercice suivant, le règlement est une avance au 4091 tant que rien n'est fourni (PCG, art. 1214-40), que la
	 * facture solde ensuite ; si le bien ou le service a été fourni dans l'exercice, sa charge s'y inscrit, et la fiche ne
	 * peut plus l'enregistrer une seconde fois.
	 */
	private function checkProofNext(string $regime, bool $hasVat): void {

		// L'exercice suivant peut ne pas être créé : la date seule suffit
		$date = date('Y-m-d', strtotime($this->getFinancialYear()['endDate'].' + 10 days'));
		[$eProof, $eCashflow] = $this->createAttached($hasVat, $date);
		$lines = [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, new \thirdParty\ThirdParty()]];
		$key = \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::PROOF_INVOICE_NEXT, $eProof);

		$this->assertTrue($this->isYearDoubted($eCashflow), $regime.' : le panneau n\'annonce pas l\'enregistrement au compte du fournisseur, que ce doute contredirait');

		$this->assertEquals([['Cashflow::writingAlert.check'], [$key]], $this->judge($eCashflow, $lines), $regime.' : une facture rattachée de l\'exercice suivant fait douter de la charge directe');

		$eFinancialYearNext = $this->openNext();

		$this->assertEquals([['Cashflow::writingAlert.check'], [$key]], $this->judge($eCashflow, $lines), $regime.' : l\'exercice suivant créé, le doute est le même');
		$this->assertEquals([[], []], $this->judge($eCashflow, [[self::SUPPLIER_DEPOSIT, \journal\Operation::DEBIT, $eProof['thirdParty']]]), $regime.' : l\'avance au 4091 ne fait douter de rien');

		$this->assertEquals([], $this->post($eCashflow, $this->choose($eCashflow), [$key]), $regime.' : la page enregistre la charge, case cochée');
		$this->assertEquals(abs($eCashflow['amount']), $this->getDebit($eCashflow), $regime.' : une seule charge, dans l\'exercice de l\'opération');
		$this->assertFalse(WritingLib::isWritable($this->eStructure, WritingLib::getProof($eProof['id']), $eFinancialYearNext), $regime.' : la fiche ne propose plus d\'enregistrer la facture dans l\'exercice suivant');

	}

	/**
	 * La même facture, non parvenue à la clôture : le 408 l'a comptée dans l'exercice clos et l'ouverture l'extourne (PCG,
	 * art. 1214-40). La charge directe est alors juste, et le nouvel exercice n'en porte rien.
	 */
	private function checkAccruedClosed(string $regime, bool $hasVat): void {

		$eFinancialYearPrevious = $this->openPrevious();
		$date = $eFinancialYearPrevious['endDate'];

		[$eProof, $eCashflow, $eThirdParty] = $this->createAttached($hasVat, date('Y-m-d', strtotime($date.' - 10 days')));
		$charge = $hasVat ? round(abs($eCashflow['amount']) / 1.2, 2) : abs($eCashflow['amount']);

		$this->createAccrued($eFinancialYearPrevious, $charge, $eThirdParty);

		// Sans FinancialYearLib : la clôture écrirait ses écritures, seul compte ici l'état de l'exercice
		\financialYear\FinancialYear::model()->update($eFinancialYearPrevious, ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => \Clock::date()]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->reverseAccrued($eFinancialYearPrevious, $eThirdParty);

		$startDate = $this->getFinancialYear()['startDate'];
		$this->assertEquals([[$date, \journal\Operation::DEBIT, $charge], [$startDate, \journal\Operation::CREDIT, $charge]], $this->getCharges($eThirdParty), $regime.' : contrôle du décor, la charge de l\'exercice clos est extournée à l\'ouverture');

		$key = \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::PROOF_INVOICE_CLOSED, $eProof);

		$this->assertEquals([], $this->post($eCashflow, $hasVat ? $this->chooseTrame($eCashflow) : $this->choose($eCashflow), [$key]), $regime.' : la page enregistre la charge directe, case cochée');
		$this->assertEquals(0.0, round($this->getDebit($eCashflow, ['6']) - $charge, 2), $regime.' : l\'extourne compense la charge directe, le nouvel exercice n\'en porte rien');

	}

	/** D'avant le premier exercice, la facture a pu être reprise dans les dettes de l'ouverture : le doute, sans dire l'exercice clos. */
	private function checkProofBeforeFirst(string $regime, bool $hasVat): void {

		$lines = [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, new \thirdParty\ThirdParty()]];

		[$eProof, $eCashflow] = $this->createAttached($hasVat, $this->getDateBeforeFirst());
		$key = \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::PROOF_INVOICE_BEFORE, $eProof);

		$this->assertTrue($this->isYearDoubted($eCashflow), $regime.' : le panneau n\'annonce pas l\'enregistrement au compte du fournisseur, que ce doute contredirait');

		$this->assertEquals([['Cashflow::writingAlert.check'], [$key]], $this->judge($eCashflow, $lines), $regime.' : une facture rattachée d\'avant le premier exercice fait vérifier les dettes reprises');
		$this->assertEquals([], $this->post($eCashflow, $this->choose($eCashflow), [$key]), $regime.' : la page enregistre la charge, case cochée');
		$this->assertEquals(abs($eCashflow['amount']), $this->getDebit($eCashflow), $regime.' : une seule charge, dans l\'exercice de l\'opération');

		// Deux factures ouvertes du même montant arrêtent la charge directe avant la facture rattachée : l'annonce se tait encore
		[, $eCashflow, $eThirdParty] = $this->createAttached($hasVat, $this->getDateBeforeFirst());
		$this->createInvoice($eThirdParty, abs($eCashflow['amount']), document: 'FA-'.uniqid());
		$this->createInvoice($eThirdParty, abs($eCashflow['amount']), document: 'FA-'.uniqid());

		$this->assertTrue($this->isYearDoubted($eCashflow), $regime.' : des factures ouvertes ne ramènent pas l\'annonce');

	}

	/** L'avoir de l'exercice suivant : son remboursement crédite le 401, sauf si la réduction est acquise dans l'exercice. */
	private function checkCreditNoteNext(string $regime, bool $hasVat): void {

		$date = date('Y-m-d', strtotime($this->getFinancialYear()['endDate'].' + 10 days'));
		[$eProof, $eCashflow, $eThirdParty] = $this->createAttached($hasVat, $date, Proof::CREDIT_NOTE);
		$amount = abs($eCashflow['amount']);
		$lines = [[self::ACCOUNT_PURCHASE, \journal\Operation::CREDIT, new \thirdParty\ThirdParty()]];
		$key = \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::PROOF_CREDIT_NOTE_NEXT, $eProof);

		$this->assertTrue($this->isYearDoubted($eCashflow), $regime.' : le panneau n\'annonce pas l\'enregistrement au compte du fournisseur, que ce doute contredirait');

		$this->assertEquals([['Cashflow::writingAlert.check'], [$key]], $this->judge($eCashflow, $lines), $regime.' : un avoir rattaché de l\'exercice suivant fait douter de la charge diminuée');
		$this->assertEquals([], $this->post($eCashflow, $this->getLine(self::ACCOUNT_PURCHASE, \journal\Operation::CREDIT, $amount, $eThirdParty), [$key]), $regime.' : la page enregistre l\'avoir, case cochée');
		$this->assertEquals([[$eCashflow['date'], \journal\Operation::CREDIT, $amount]], $this->getCharges($eThirdParty), $regime.' : la charge diminue une fois, dans l\'exercice de l\'opération');

	}

	/** Hors engagement : rien, par la règle et par la page. */
	private function checkSilent(string $regime): void {

		[$eCashflow, $eThirdParty, $amount] = $this->createWaiting();
		$document = 'FA-'.uniqid();
		$this->createInvoice($eThirdParty, $amount, document: $document);

		$this->assertEquals([[], []], $this->judge($eCashflow, [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $eThirdParty, $document]]), $regime.' : hors engagement, même la pièce ne refuse rien');
		$this->assertEquals([], $this->post($eCashflow, $this->choose($eCashflow)), $regime.' : la page enregistre');
		$this->assertEquals(\bank\Cashflow::ALLOCATED, \bank\CashflowLib::getById($eCashflow['id'])['status'], $regime.' : l\'opération est attribuée');

	}

}
?>
