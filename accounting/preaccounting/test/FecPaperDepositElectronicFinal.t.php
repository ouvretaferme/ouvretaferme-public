<?php
namespace preaccounting;

/**
 * Une finale émise sur la plateforme agréée dont l'acompte est resté papier, parce qu'il a été réglé avant que la structure
 * n'émette en électronique. La liste d'acomptes de la facture électronique ne cite que ceux qui y sont passés : la finale
 * retrouve les autres par la facture de vente dont elle est partie (`InvoicingLib::getDeposits()`). Sans eux, le produit de
 * l'acompte ne s'écrivait jamais, son avance restait au 4191 et sa taxe au 44587.
 *
 * Montants posés à la main. La vente vaut 49,56 TTC, 35,58 à 5,5 % (33,73 et 1,85 de taxe) et 13,98 à 20 % (11,65 et 2,33),
 * soit 45,38 de base et 4,18 de taxe. L'acompte de 30,00 en porte 27,47 et 2,53, la finale en garde 19,56 à régler, soit
 * 17,91 et 1,65. Quand tout est importé, le 4191 et le 44587 sont soldés, le produit est celui de la vente et la taxe
 * collectée aussi. Sans TVA, le produit est le TTC.
 *
 * Chaque cas se joue aux débits et aux encaissements à l'engagement, en trésorerie et au livre des recettes, assujettie ou
 * non. Au livre, seule la vente entière est jugée, quand l'acompte et la finale y sont importés tous les deux. La finale qui
 * cite un acompte électronique, dont l'écriture ne devait pas changer, sert de témoin. L'achat, qui n'a jamais d'acompte
 * papier, est joué au cahier : sa taxe se lit par le même chemin.
 *
 * Lancement : dev/test package=preaccounting file=FecPaperDepositElectronicFinal
 */
class FecPaperDepositElectronicFinalTest extends PaperDepositFixtureTest {

	/** L'acompte papier d'une finale électronique et le témoin, électroniques tous les deux : la vente entière, une fois. */
	public function testTheFinalTakesItsPaperDeposit(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode) {

			foreach(['acompte papier' => FALSE, 'acompte électronique' => TRUE] as $name => $isDepositElectronic) {

				$this->restart();

				$this->setClock('2026-05-10 12:00:00');
				$eSale = $this->createDepositSale($hasVat);
				$this->createDeposit($eSale, 30.00, $isDepositElectronic);
				$this->import('2026-05-01');

				if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
					$this->assertEquals($this->getAdvance($hasVat), $this->getBalances(self::CLASSES, 2026), $label.' / '.$name.' : l\'acompte importé attend sa finale');
				}

				$this->setClock('2026-06-10 12:00:00');
				$eInvoicingFinal = $this->createElectronicFinal($eSale);
				$this->payFinal($eInvoicingFinal, 19.56);

				$this->assertEquals($isDepositElectronic ? 1 : 0, count($eInvoicingFinal['deposits']), $label.' / '.$name.' : la facture électronique ne cite que l\'acompte passé par la plateforme');

				$this->import('2026-06-01');

				$this->assertEquals($this->getWhole($hasVat), $this->getBalances(self::CLASSES, 2026), $label.' / '.$name.' : la vente entière, l\'acompte repris');

				$operations = $this->countOperations();
				$this->import('2026-06-01');
				$this->assertEquals($operations, $this->countOperations(), $label.' / '.$name.' : un second import n\'écrit rien');

			}

		});

	}

	/**
	 * Les 19,56 qui restent sont reçus en novembre, avant la finale de janvier : 2026 déclare toute la taxe, 1,65 après les 2,53
	 * de l'acompte, et 2027 reprend les deux avances et garde tout le produit, sans rien déclarer.
	 */
	public function testTheFinalPaidBeforeItsYear(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) {

			if($accountingType !== \financialYear\FinancialYear::ACCRUAL) {
				return;
			}

			foreach(['acompte papier' => FALSE, 'acompte électronique' => TRUE] as $name => $isDepositElectronic) {

				$this->restart();

				$this->setClock('2026-11-10 12:00:00');
				$eSale = $this->createDepositSale($hasVat);
				$this->createDeposit($eSale, 30.00, $isDepositElectronic);
				$this->import('2026-11-01');

				$this->setClock('2027-01-10 12:00:00');
				$eInvoicingFinal = $this->createElectronicFinal($eSale);

				$this->setClock('2026-11-20 12:00:00');
				$this->payFinal($eInvoicingFinal, 19.56);
				$this->import('2026-11-01');

				$this->setClock('2027-01-10 12:00:00');
				$this->import('2027-01-01');

				$this->assertEquals($hasVat ? self::balances(advance: 49.56, vatAdvance: -4.18, vat: 4.18) : self::balances(advance: 49.56), $this->getBalances(self::CLASSES, 2026), $label.' / '.$name.' : 2026 garde les deux avances');
				$this->assertEquals($hasVat ? self::balances(advance: -49.56, vatAdvance: 4.18, sold: 45.38) : self::balances(advance: -49.56, sold: 49.56), $this->getBalances(self::CLASSES, 2027), $label.' / '.$name.' : 2027 les reprend');

			}

		});

	}

	/** 20,00 papier et 10,00 électroniques : la finale reprend les deux, et non le seul qu'elle cite. */
	public function testTheFinalTakesBothKindsOfDeposits(): void {

		$this->eachKeeping(function(string $label, bool $hasVat) {

			$this->restart();

			$this->setClock('2026-05-10 12:00:00');
			$eSale = $this->createDepositSale($hasVat);
			$this->createDeposit($eSale, 20.00, FALSE);
			$this->createDeposit($eSale, 10.00, TRUE);
			$this->import('2026-05-01');

			$this->setClock('2026-06-10 12:00:00');
			$this->payFinal($this->createElectronicFinal($eSale), 19.56);
			$this->import('2026-06-01');

			$this->assertEquals($this->getWhole($hasVat), $this->getBalances(self::CLASSES, 2026), $label.' : les deux acomptes repris');

		});

	}

	/**
	 * Un acompte papier de 30,00, ou l'avoir papier d'un premier acompte de 10,00, envoyé sur la plateforme après la finale
	 * électronique. Elle ne le cite qu'à son retour, et sa facture électronique n'a alors ni date ni ligne : l'import qui tombe
	 * entre les deux le lit par sa facture de vente, et écrit la même chose que s'il était resté papier.
	 */
	public function testADepositSentAfterItsFinal(): void {

		$this->eachKeeping(function(string $label, bool $hasVat) {

			foreach(['acompte' => FALSE, 'avoir' => TRUE] as $name => $isCreditNote) {

				$this->restart();

				$this->setClock('2026-05-10 12:00:00');
				$eSale = $this->createDepositSale($hasVat);
				$eInvoiceCredit = $isCreditNote ? $this->createCreditNote($this->createDeposit($eSale, 10.00, FALSE)) : new \selling\Invoice();
				$eInvoiceDeposit = $this->createDeposit($eSale, 30.00, FALSE);
				$this->import('2026-05-01');

				$this->setClock('2026-06-10 12:00:00');
				$eInvoicingFinal = $this->createElectronicFinal($eSale);
				$this->payFinal($eInvoicingFinal, 19.56);

				$this->send($isCreditNote ? $eInvoiceCredit : $eInvoiceDeposit);

				$this->assertEquals([], \invoicing\InvoicingLib::getById($eInvoicingFinal['id'])['deposits'], $label.' / '.$name.' : témoin, la finale ne le cite pas');

				$this->import('2026-06-01');

				$this->assertEquals($this->getWhole($hasVat), $this->getBalances(self::CLASSES, 2026), $label.' / '.$name.' : la vente entière, une fois');

			}

		});

	}

	/**
	 * Un acompte de 30,00, importé, puis envoyé avant la finale, qui le cite. La plateforme ne l'a pas encore rendu, ou l'a rejeté
	 * sans son contenu : la finale le reprend par sa facture de vente, et son retour n'écrit rien de plus.
	 */
	public function testACitedDepositWithoutItsContent(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) {

			foreach(['pas encore rendu' => FALSE, 'rejeté' => TRUE] as $name => $isRejected) {
				foreach([19.56, 0.0] as $rest) {

					if($rest === 0.0 and $accountingType === \financialYear\FinancialYear::ACCRUAL) {
						continue;
					}

					$case = $label.' / '.$name.' / reste '.(($rest === 0.0) ? 'dû' : 'payé');
					$this->restart();

					$this->setClock('2026-05-10 12:00:00');
					$eSale = $this->createDepositSale($hasVat);
					$eInvoiceDeposit = $this->createDeposit($eSale, 30.00, FALSE);
					$this->import('2026-05-01');
					$eInvoicingDeposit = $this->send($eInvoiceDeposit);

					if($isRejected) {
						$this->rejectDeposit($eInvoicingDeposit);
					}

					$this->setClock('2026-06-10 12:00:00');
					$eInvoicingFinal = $this->createElectronicFinal($eSale);
					$this->assertTrue(in_array($eInvoicingDeposit['id'], $eInvoicingFinal['deposits']), $case.' : témoin, la finale cite l\'acompte');

					if($rest > 0.0) {
						$this->payFinal($eInvoicingFinal, $rest);
						$expected = $this->getWhole($hasVat);
					} else {
						$expected = $hasVat ? self::balances(vat: 2.53, sold: 27.47) : self::balances(sold: 30.00);
					}

					$this->import('2026-06-01');
					$this->assertEquals($expected, $this->getBalances(self::CLASSES, 2026), $case.' : l\'acompte repris une fois');

					if($isRejected === FALSE) {
						$this->returnDeposit($eInvoicingDeposit);
					}

					$operations = $this->countOperations();
					$this->import('2026-05-01');
					$this->import('2026-06-01');
					$this->assertEquals($operations, $this->countOperations(), $case.' : un second import n\'écrit rien');

				}
			}

		});

	}

	/**
	 * Un acompte de 30,00 et une facture sans acompte, réglés par virement rapproché, dont la plateforme rend le statut sans le
	 * contenu. Le règlement d'une autre vente entre le même mois, à l'import comme dans le fichier de précomptabilité. Les leurs
	 * attendent le contenu. Rejeté, l'acompte n'en aura pas : son règlement entre, et la finale le reprend.
	 */
	public function testAPaymentWithoutTheContentOfItsInvoice(): void {

		$this->eachKeeping(function(string $label, bool $hasVat) {

			$other = [];
			$withOther = function(array $balances) use(&$other): array {
				return array_combine(array_keys($balances), array_map(fn(float $balance, float $balanceOther) => round($balance + $balanceOther, 2), $balances, $other));
			};

			foreach([
				'pas encore rendu' => \invoicing\InvoicingSetting::STATUS_API_UPLOADED,
				'rejeté' => \invoicing\InvoicingSetting::STATUS_API_REJECTED,
			] as $name => $pdpStatus) {

				$isRejected = ($name === 'rejeté');
				$case = $label.' / '.$name;
				$this->restart();

				$this->setClock('2026-05-10 12:00:00');
				$this->createDeposit($this->createDepositSale($hasVat), 10.00, FALSE);

				$eInvoicingWithoutDeposit = $this->send($this->setInvoiceGenerated($this->createInvoice($this->createDepositSale($hasVat))));
				$this->payFinal($eInvoicingWithoutDeposit, 49.56);
				$this->returnStatus($eInvoicingWithoutDeposit, $pdpStatus);

				$eSale = $this->createDepositSale($hasVat);
				$eInvoicingDeposit = $this->send($this->createDeposit($eSale, 30.00, FALSE));
				$this->returnStatus($eInvoicingDeposit, $pdpStatus);

				$advance = 0.0;

				foreach(FecLib::getExport($this->getStructureAccounting(), new \Search(['from' => '2026-05-01', 'to' => '2026-05-31']), NULL, 0)['operations'] as $line) {
					if(\account\AccountLabelLib::isFromClass((string)$line[FecLib::FEC_COLUMN_ACCOUNT_LABEL], (string)self::CLASSES['advance'])) {
						$advance += $line[FecLib::FEC_COLUMN_CREDIT] - $line[FecLib::FEC_COLUMN_DEBIT];
					}
				}

				$this->assertEquals(10.00, round($advance, 2), $case.' : le fichier contient l\'autre vente');

				$this->import('2026-05-01');

				if($isRejected === FALSE) {

					$other = $this->getBalances(self::CLASSES, 2026);
					$this->assertEquals([10.00, 0.0], [$other['advance'], $other['sold']], $case.' : seule l\'autre vente entre');

					$this->returnDeposit($eInvoicingDeposit);
					$this->import('2026-05-01');

				}

				$this->assertEquals($withOther($this->getAdvance($hasVat)), $this->getBalances(self::CLASSES, 2026), $case.' : le règlement de l\'acompte entre');

				$this->setClock('2026-06-10 12:00:00');
				$this->payFinal($this->createElectronicFinal($eSale), 19.56);
				$this->import('2026-06-01');

				$this->assertEquals($withOther($this->getWhole($hasVat)), $this->getBalances(self::CLASSES, 2026), $case.' : la finale reprend l\'acompte');

				$operations = $this->countOperations();
				$this->import('2026-05-01');
				$this->import('2026-06-01');
				$this->assertEquals($operations, $this->countOperations(), $case.' : un second import n\'écrit rien');

			}

		});

	}

	/**
	 * L'écran d'import et sa synthèse, quand la plateforme rend le statut d'une facture sans acompte et celui d'un acompte de
	 * 30,00, réglés par virement rapproché, sans rendre leur contenu. Les deux comptent la même chose : l'acompte d'une autre
	 * vente, avec sa pièce à l'engagement, et le règlement de l'acompte s'il est rejeté. Celui de la facture n'y est pas.
	 */
	public function testTheImportScreensWithoutTheContentOfAnInvoice(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) {

			$isAccrual = ($accountingType === \financialYear\FinancialYear::ACCRUAL);

			foreach([
				'pas encore rendu' => \invoicing\InvoicingSetting::STATUS_API_UPLOADED,
				'rejeté' => \invoicing\InvoicingSetting::STATUS_API_REJECTED,
			] as $name => $pdpStatus) {

				$case = $label.' / '.$name;
				$this->restart();

				[$summaryBefore, $screenBefore] = $this->countToImport('2026-05');

				$this->setClock('2026-05-10 12:00:00');
				$this->createDeposit($this->createDepositSale($hasVat), 10.00, FALSE);

				$eInvoicing = $this->send($this->setInvoiceGenerated($this->createInvoice($this->createDepositSale($hasVat))));
				$this->payFinal($eInvoicing, 49.56);
				$this->returnStatus($eInvoicing, $pdpStatus);
				$this->returnStatus($this->send($this->createDeposit($this->createDepositSale($hasVat), 30.00, FALSE)), $pdpStatus);

				$expected = ($isAccrual ? 2 : 1) + (($name === 'rejeté') ? 1 : 0);
				$this->assertEquals([$summaryBefore + $expected, $screenBefore + $expected], $this->countToImport('2026-05'), $case.' : à importer');

				$this->import('2026-05-01');
				$this->assertEquals([$summaryBefore, $screenBefore], $this->countToImport('2026-05'), $case.' : plus rien à importer');

			}

		});

	}

	/** @return int[] Les factures et leurs règlements à importer dans un mois, selon la synthèse, puis selon l'écran du mois */
	private function countToImport(string $month): array {

		$eStructure = $this->getStructureAccounting();
		$source = array_find(ResumeLib::getImportSummary($eStructure)['months'][$month]['sources'], fn(array $source) => $source['type'] === 'invoice');
		[$cDocument, $cOperation] = ImportLib::getSourceOperations($eStructure, $month, $source);

		return [$source['todo'], $cDocument->count() + $cOperation->count()];

	}

	/**
	 * Un acompte de 30,00 rejeté sans son contenu, annulé par un avoir, que la plateforme ne reçoit pas, puis refait sous une autre
	 * facture. La finale déduit les trois, et la reprise n'en garde qu'un.
	 */
	public function testARejectedDepositIsMadeAgain(): void {

		$this->eachKeeping(function(string $label, bool $hasVat) {

			$this->restart();

			$this->setClock('2026-05-10 12:00:00');
			$eSale = $this->createDepositSale($hasVat);
			$eInvoiceRejected = $this->createDeposit($eSale, 30.00, FALSE);
			$this->import('2026-05-01');
			$this->rejectDeposit($this->send($eInvoiceRejected));

			$this->setClock('2026-05-20 12:00:00');
			$this->createCreditNote($eInvoiceRejected);
			$this->import('2026-05-01');
			$this->assertEquals(self::balances(), $this->getBalances(self::CLASSES, 2026), $label.' : l\'avoir solde l\'acompte rejeté');

			$this->setClock('2026-06-05 12:00:00');
			$this->createDeposit($eSale, 30.00, TRUE);

			$this->setClock('2026-06-10 12:00:00');
			$eInvoicingFinal = $this->createElectronicFinal($eSale);
			$this->assertEquals(19.56, $eInvoicingFinal['invoice']['netPriceIncludingVat'], $label.' : témoin, un seul acompte reste déduit');
			$this->payFinal($eInvoicingFinal, 19.56);
			$this->import('2026-06-01');

			$this->assertEquals($this->getWhole($hasVat), $this->getBalances(self::CLASSES, 2026), $label.' : la vente entière, une fois');

			$operations = $this->countOperations();
			$this->import('2026-06-01');
			$this->assertEquals($operations, $this->countOperations(), $label.' : un second import n\'écrit rien');

		});

	}

	/**
	 * À l'engagement, un acompte de 30,00 facturé, puis impayé. Pas encore rendu, sa pièce entre à son retour, et la finale le
	 * reprend. Rejeté sans son contenu alors que sa pièce était importée avant l'envoi, la finale le reprend aussi.
	 */
	public function testAnUnpaidDepositWithoutItsContent(): void {

		foreach([\structure\Configuration::DEBIT, \structure\Configuration::CASH] as $vatChargeability) {
			foreach(['pas encore rendu' => FALSE, 'rejeté, sa pièce déjà importée' => TRUE] as $name => $isRejected) {

				$label = $vatChargeability.' / '.$name;

				$this->keeping = [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, $vatChargeability, TRUE];
				$this->restart();

				$this->setClock('2026-05-10 12:00:00');
				$eSale = $this->createDepositSale(TRUE);
				$eInvoiceDeposit = $this->createDepositReturnedUnpaid($eSale, 30.00);
				$this->assertEquals(NULL, $eInvoiceDeposit['paymentAmount'], $label.' : témoin, l\'acompte est impayé');

				if($isRejected) {
					$this->import('2026-05-01');
					$this->assertEquals(30.00, $this->getBalances(self::CLASSES, 2026)['advance'], $label.' : témoin, la pièce de l\'acompte');
				}

				$eInvoicingDeposit = $this->send($eInvoiceDeposit);

				if($isRejected) {
					$this->rejectDeposit($eInvoicingDeposit);
				}

				$this->setClock('2026-06-10 12:00:00');
				$this->createElectronicFinal($eSale);
				$this->import('2026-06-01');

				if($isRejected === FALSE) {

					$this->assertEquals(-30.00, $this->getBalances(self::CLASSES, 2026)['advance'], $label.' : la reprise attend la pièce de l\'acompte');

					$this->returnDeposit($eInvoicingDeposit);
					$this->import('2026-05-01');

				}

				$balances = $this->getBalances(self::CLASSES, 2026);
				$this->assertEquals([0.0, 0.0], [$balances['advance'], $balances['vatAdvance']], $label.' : aucune avance ouverte');
				$this->assertEquals([4.18, 45.38], [round($balances['vat'] + $balances['vatPending'], 2), $balances['sold']], $label.' : la taxe entière, et la vente');

			}
		}

	}

	/**
	 * Une finale de 49,56 déduit un acompte de 30,00 impayé, que la plateforme a rejeté sans son contenu. Le règlement de son
	 * reste attend dans toutes les tenues : il porterait 4,18 de taxe au lieu de 1,65. À l'engagement la finale attend aussi,
	 * rien n'écrirait la créance de l'acompte. Le fichier de précomptabilité ne les contient pas. Une autre facture du mois entre.
	 * L'acompte réglé, ce qui attendait entre et le reprend. Rejeté avec son contenu, ou jamais envoyé, il ne retient rien.
	 */
	public function testAFinalWaitsForItsRejectedDeposit(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) {

			$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate('2026-06-10', new \Collection());

			foreach(['sans contenu', 'avec contenu', 'jamais envoyé'] as $name) {

				$case = $label.' / '.$name;
				$isAccrual = ($accountingType === \financialYear\FinancialYear::ACCRUAL);
				$isAwaited = ($name === 'sans contenu');
				$this->restart();

				$toImport = $isAccrual ? ResumeLib::countAccrualDocumentsToImport($this->getStructureAccounting(), $eFinancialYear) : 0;

				$this->setClock('2026-05-10 12:00:00');
				$eSale = $this->createDepositSale($hasVat);
				$eInvoiceDeposit = $this->createDepositReturnedUnpaid($eSale, 30.00);

				if($name === 'sans contenu') {
					$this->rejectDeposit($this->send($eInvoiceDeposit));
				} else if($name === 'avec contenu') {
					$this->rejectDeposit($this->transmit($eInvoiceDeposit));
				}

				$eInvoicingDeposit = \selling\InvoiceLib::getById($eInvoiceDeposit['id'])['invoicing'];
				$this->import('2026-05-01');

				$this->setClock('2026-06-10 12:00:00');
				$eInvoicingOther = $this->createElectronicFinal($this->createDepositSale($hasVat));
				$ePaymentOther = $this->payFinal($eInvoicingOther, 49.56);
				$eInvoicingFinal = $this->createElectronicFinal($eSale);
				$ePayment = $this->payFinal($eInvoicingFinal, 19.56);

				[$cDocument, $cOperation] = ImportLib::getSourceOperations($this->getStructureAccounting(), '2026-06', ['type' => 'invoice', 'eRegister' => new \cash\Register()]);
				$getScreen = fn(\Element $eElementRead) => new \Collection()->mergeCollection($cDocument)->mergeCollection($cOperation)
					->find(fn($eElement) => $eElement::class === $eElementRead::class and $eElement->is($eElementRead), limit: 1, default: new ($eElementRead::class)(['ignoredReason' => 'absent de l\'écran']));

				$this->assertEquals(NULL, $getScreen($ePaymentOther)['ignoredReason'], $case.' : le règlement de l\'autre facture');

				foreach(['le règlement du reste' => $ePayment] + ($isAccrual ? ['la finale' => $eInvoicingFinal] : []) as $waiting => $eElementWaiting) {

					$eElementScreen = $getScreen($eElementWaiting);
					$this->assertEquals($isAwaited ? ImportLib::IGNORED_DEPOSIT_UNPAID : NULL, $eElementScreen['ignoredReason'], $case.' : '.$waiting);

					if($isAwaited) {
						$this->assertEquals($this->getTextOfRejectedDeposit($eInvoicingDeposit), new SaleUi()->getIgnoredReasonText($eElementScreen['ignoredReason'], $eElementScreen, $this->getStructureAccounting(), forImport: TRUE), $case.' : '.$waiting.' dit d\'enregistrer le règlement de l\'acompte');
					}

				}

				if($isAwaited) {
					$ePaymentClosed = $getScreen($ePayment)->merge(['eFinancialYearClosed' => $eFinancialYear, 'correctionDate' => '2027-01-01']);
					$this->assertTrue(str_contains(new SaleUi()->getIgnoredReasonText(ImportLib::IGNORED_FINANCIAL_YEAR_CLOSED, $ePaymentClosed, $this->getStructureAccounting(), forImport: TRUE), 'exercice 2026 est clos'), $case.' : un exercice clos se lit sur le règlement, et non sur sa finale');
				}

				$documents = $this->getFileDocuments();
				$this->assertEquals([TRUE, $isAwaited === FALSE], [in_array($eInvoicingOther['number'], $documents), in_array($eInvoicingFinal['number'], $documents)], $case.' : l\'autre facture dans le fichier, et la finale quand elle n\'attend pas');

				$this->import('2026-06-01');

				$this->assertEquals([$isAwaited, FALSE], [\payment\PaymentLib::getById($ePayment['id'])['accountingHash'] === NULL, \payment\PaymentLib::getById($ePaymentOther['id'])['accountingHash'] === NULL], $case.' : le règlement du reste attend, l\'autre non');

				if($isAccrual) {
					$this->assertEquals($isAwaited ? 1 : 0, ResumeLib::countAccrualDocumentsToImport($this->getStructureAccounting(), $eFinancialYear) - $toImport, $case.' : la clôture compte la finale qui attend');
				}

				if($isAwaited) {
					$this->assertEquals($hasVat ? [0.0, 0.0, 4.18, 45.38] : [0.0, 0.0, 0.0, 49.56], $this->getBalancesOfSale(), $case.' : l\'autre facture seule');
				} else if($isAccrual) {
					$this->assertEquals(match($name) {
						'avec contenu' => $hasVat ? [-30.00, 2.53, 5.83, 90.76] : [-30.00, 0.0, 0.0, 99.12],
						'jamais envoyé' => $hasVat ? [0.0, 0.0, 8.36, 90.76] : [0.0, 0.0, 0.0, 99.12],
					}, $this->getBalancesOfSale(), $case.' : les deux factures');
				} else {
					$this->assertEquals(69.12, round(array_sum($this->getBalancesOfSale()), 2), $case.' : les deux règlements sont entrés');
				}

				if($isAwaited === FALSE) {
					continue;
				}

				$this->setClock('2026-07-10 12:00:00');
				$this->payFinal(\invoicing\InvoicingLib::getById($eInvoicingDeposit['id']), 30.00);
				$this->assertTrue(in_array($eInvoicingFinal['number'], $this->getFileDocuments()), $case.' : l\'acompte réglé, la finale est dans le fichier');
				$this->import('2026-06-01');

				$this->assertEquals($hasVat ? 5.83 : 0.0, $this->getBalancesOfSale()[2], $case.' : l\'acompte réglé, le reste entre avec 1,65 de taxe');

				$this->import('2026-07-01');

				$this->assertEquals($hasVat ? [0.0, 0.0, 8.36, 90.76] : [0.0, 0.0, 0.0, 99.12], $this->getBalancesOfSale(), $case.' : les deux ventes entières, l\'acompte repris');

				if($isAccrual) {
					$this->assertEquals(0, ResumeLib::countAccrualDocumentsToImport($this->getStructureAccounting(), $eFinancialYear) - $toImport, $case.' : plus rien n\'attend');
				}

			}

		});

	}

	/**
	 * La page des opérations bancaires montre le virement de 31,00 d'un acompte de 30,00 et son écart, que la plateforme ait rendu le
	 * contenu de la facture, l'ait rejetée ou n'ait pas encore répondu.
	 */
	public function testTheBankPageWithoutTheContentOfAnInvoice(): void {

		$this->eachKeeping(function(string $label, bool $hasVat) {

			foreach([
				'rendu, témoin' => NULL,
				'pas encore rendu' => \invoicing\InvoicingSetting::STATUS_API_UPLOADED,
				'rejeté' => \invoicing\InvoicingSetting::STATUS_API_REJECTED,
			] as $name => $pdpStatus) {

				$this->restart();
				$this->setClock('2026-05-10 12:00:00');

				$eInvoice = $this->createDeposit($this->createDepositSale($hasVat), 30.00, FALSE);

				if($pdpStatus === NULL) {
					$eInvoicing = $this->transmit($eInvoice);
				} else {
					$eInvoicing = $this->send($eInvoice);
					$this->returnStatus($eInvoicing, $pdpStatus);
				}

				$eCashflow = \payment\Payment::model()
					->select(['cashflow'])
					->whereInvoicing($eInvoicing)
					->get()['cashflow'];

				// Sans build() : le virement vient de la banque, aucun formulaire ne le saisit
				\bank\Cashflow::model()->update($eCashflow, ['amount' => 31.00]);

				$cCashflow = \bank\Cashflow::model()
					->select(\bank\Cashflow::getSelection() + [
						'cReconciliation' => \bank\ReconciliationLib::delegateByCashflow(),
						'cOperationCashflow' => \journal\OperationCashflowLib::delegateByCashflow(),
					])
					->whereId($eCashflow)
					->getCollection();

				$this->assertNoWarning(fn() => \bank\CashflowLib::attachAccountingGap($cCashflow), $label.' / '.$name);
				$this->assertEquals([-1.00], array_values($cCashflow->getColumn('accountingGap')), $label.' / '.$name.' : l\'écart du virement');

			}

		});

	}

	/**
	 * À l'import, les lignes grises d'une finale qui attend l'acompte et de son règlement sont provisoires : le reste de 19,56 y a
	 * toute la taxe de la vente, 4,18. Elles ne sont jamais écrites, et changent une fois l'acompte réglé : le reste a 1,65 de
	 * taxe, et la finale reprend les 30,00.
	 */
	public function testTheLinesOfAWaitingFinalAreProvisional(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType, string $vatChargeability) {

			$isAccrual = ($accountingType === \financialYear\FinancialYear::ACCRUAL);
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);
			$isVatPending = ($hasVat and $isAccrual and $vatChargeability === \structure\Configuration::CASH);
			$sold = $isCashReceipts ? '70000000' : '70700000';
			$vat = $isVatPending ? '44588000' : '44571000';

			// 14,04 à 5,5 % et 5,52 à 20 % : la taxe des 35,58 et des 13,98 de la vente, puis celle du reste
			$waiting = $hasVat ? [[$sold, 12.19], [$vat, 1.85], [$sold, 3.19], [$vat, 2.33]] : [[$sold, 19.56]];
			$settled = $hasVat ? [[$sold, 13.31], [$vat, 0.73], [$sold, 4.60], [$vat, 0.92]] : [[$sold, 19.56]];
			$takeover = $hasVat ? [['41910000', -21.54], ['44587000', 1.12], ['41910000', -8.46], ['44587000', 1.41], [$sold, 20.42], [$sold, 7.05]] : [['41910000', -30.00], [$sold, 30.00]];
			$getVatDue = fn(float $reduced, float $normal) => $isVatPending ? [['44588000', -$reduced], ['44571000', $reduced], ['44588000', -$normal], ['44571000', $normal]] : [];
			$bank = $isCashReceipts ? [] : [['51200000', -19.56]];

			$this->restart();

			$this->setClock('2026-05-10 12:00:00');
			[$eInvoicingDeposit, $eInvoicingFinal] = $this->createFinalOfRejectedDeposit($hasVat);
			$ePayment = $this->payFinal($eInvoicingFinal, 19.56);

			if($isAccrual) {
				$this->assertEquals([...$waiting, ['41100000', -19.56]], $this->getScreenLines($eInvoicingFinal), $label.' : l\'acompte impayé, la finale');
			}

			$this->assertEquals($isAccrual ? [...$bank, ['41100000', 19.56], ...$getVatDue(1.85, 2.33)] : [...$waiting, ...$bank], $this->getScreenLines($ePayment), $label.' : l\'acompte impayé, le règlement du reste');

			$this->import('2026-06-01');
			$this->assertEquals([0.0, 0.0, 0.0, 0.0], $this->getBalancesOfSale(), $label.' : ces lignes ne sont pas écrites');

			$this->setClock('2026-06-20 12:00:00');
			$this->payFinal(\invoicing\InvoicingLib::getById($eInvoicingDeposit['id']), 30.00);

			if($isAccrual) {
				$this->assertEquals([...$settled, ['41100000', -19.56], ...$takeover], $this->getScreenLines($eInvoicingFinal), $label.' : l\'acompte réglé, la finale');
			}

			$this->assertEquals($isAccrual ? [...$bank, ['41100000', 19.56], ...$getVatDue(0.73, 0.92)] : [...$settled, ...$bank, ...$takeover], $this->getScreenLines($ePayment), $label.' : l\'acompte réglé, le règlement du reste');

		});

	}

	/**
	 * Le compte et le montant au crédit de chaque ligne que l'écran d'import montre en juin pour cette facture ou ce règlement.
	 *
	 * @return array<array{string, float}>
	 */
	private function getScreenLines(\Element $eElementRead): array {

		[$cDocument, $cOperation] = ImportLib::getSourceOperations($this->getStructureAccounting(), '2026-06', ['type' => 'invoice', 'eRegister' => new \cash\Register()]);

		$eElementScreen = new \Collection()->mergeCollection($cDocument)->mergeCollection($cOperation)
			->find(fn($eElement) => $eElement::class === $eElementRead::class and $eElement->is($eElementRead), limit: 1, default: new ($eElementRead::class)(['operations' => []]));

		return array_values(array_map(fn(array $line) => [
			$line[FecLib::FEC_COLUMN_ACCOUNT_LABEL],
			round($line[FecLib::FEC_COLUMN_CREDIT] - $line[FecLib::FEC_COLUMN_DEBIT], 2),
		], $eElementScreen['operations']));

	}

	/**
	 * La finale déduit 30,00, dont 20,00 sont reçus : un acompte rejeté sans son contenu réglé en deux fois, ou un acompte papier
	 * de 20,00 et un autre de 10,00, rejeté et impayé. Les 20,00 entrent au 4191, et la finale attend les 10,00 avec le règlement
	 * de son reste. Quand ce reste est encore dû, sa reprise attend de même : écrite pour 20,00, elle laisserait les 10,00 au 4191.
	 */
	public function testAFinalWaitsForTheWholeOfItsDeposits(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) {

			foreach(['un acompte payé en partie' => FALSE, 'un acompte papier et un impayé' => TRUE] as $name => $withPaper) {
				foreach([19.56, 0.0] as $rest) {

					if($rest === 0.0 and $accountingType === \financialYear\FinancialYear::ACCRUAL) {
						continue;
					}

					$case = $label.' / '.$name.' / reste '.(($rest === 0.0) ? 'dû' : 'payé');
					$this->restart();

					$this->setClock('2026-05-10 12:00:00');
					$eSale = $this->createDepositSale($hasVat);

					if($withPaper) {
						$this->createDeposit($eSale, 20.00, FALSE);
					}

					$eInvoicingDeposit = $this->send($this->createDepositReturnedUnpaid($eSale, $withPaper ? 10.00 : 30.00));
					$this->rejectDeposit($eInvoicingDeposit);

					$this->setClock('2026-06-10 12:00:00');
					$eInvoicingFinal = $this->createElectronicFinal($eSale);
					$this->assertEquals(19.56, $eInvoicingFinal['invoice']['netPriceIncludingVat'], $case.' : témoin, la finale déduit 30,00');
					$ePayment = ($rest === 0.0) ? new \payment\Payment() : $this->payFinal($eInvoicingFinal, $rest);

					if($withPaper === FALSE) {
						$this->payFinal(\invoicing\InvoicingLib::getById($eInvoicingDeposit['id']), 20.00);
					}

					$this->import('2026-05-01');
					$this->import('2026-06-01');

					[$advance, $vatAdvance, $vat, $sold] = $this->getBalancesOfSale();
					$this->assertEquals([20.00, 0.0, 0.0], [$advance, round($vatAdvance + $vat, 2), $sold], $case.' : les 20,00 au 4191, et rien de la finale');

					if($ePayment->notEmpty()) {
						$this->assertEquals(NULL, \payment\PaymentLib::getById($ePayment['id'])['accountingHash'], $case.' : le règlement du reste attend');
					}

					$this->setClock('2026-07-10 12:00:00');
					$this->payFinal(\invoicing\InvoicingLib::getById($eInvoicingDeposit['id']), 10.00);
					$this->import('2026-06-01');
					$this->import('2026-07-01');
					$this->import('2026-06-01');

					$this->assertEquals(match($rest) {
						19.56 => $hasVat ? [0.0, 0.0, 4.18, 45.38] : [0.0, 0.0, 0.0, 49.56],
						0.0 => $hasVat ? [0.0, 0.0, 2.53, 27.47] : [0.0, 0.0, 0.0, 30.00],
					}, $this->getBalancesOfSale(), $case.' : les 30,00 repris en entier');

					$operations = $this->countOperations();
					$this->import('2026-06-01');
					$this->import('2026-07-01');
					$this->assertEquals($operations, $this->countOperations(), $case.' : un second import n\'écrit rien');

				}
			}

		});

	}

	/**
	 * Le reste de 19,56 réglé en espèces, l'acompte rejeté : le cahier refuse le règlement par le texte de l'import, et la
	 * ligne n'est pas écrite. L'acompte réglé, le règlement entre au cahier avec 1,65 de taxe.
	 */
	public function testTheRegisterRefusesTheFinalOfARejectedDeposit(): void {

		$this->eachKeeping(function(string $label, bool $hasVat) {

			$this->restart();

			$this->setClock('2026-05-10 12:00:00');
			$eSale = $this->createDepositSale($hasVat);
			$this->getRegister();
			$eInvoicingDeposit = $this->send($this->createDepositReturnedUnpaid($eSale, 30.00));
			$this->rejectDeposit($eInvoicingDeposit);

			$this->setClock('2026-06-10 12:00:00');
			$eInvoicingFinal = $this->createElectronicFinal($eSale);

			$stack = array_sum(array_column(\ModuleModel::getTransactionStates(), 'stack'));
			$message = NULL;

			try {
				$this->payFinalInRegister($eInvoicingFinal, 19.56);
			} catch(\FailAction $e) {
				$message = $e->getFailWatch()->format()[0] ?? NULL;
			}

			$this->assertEquals(['Cash::importDepositUnpaid', $this->getTextOfRejectedDeposit($eInvoicingDeposit)], array_slice($message ?? [], 0, 2), $label.' : le refus dit d\'enregistrer le règlement de l\'acompte');
			$this->assertEquals($stack, array_sum(array_column(\ModuleModel::getTransactionStates(), 'stack')), $label.' : aucune transaction ne reste ouverte');
			$this->assertEquals(0, \cash\Cash::model()->whereInvoicing($eInvoicingFinal)->count(), $label.' : aucune ligne au cahier');

			$this->setClock('2026-06-20 12:00:00');
			$this->payFinal(\invoicing\InvoicingLib::getById($eInvoicingDeposit['id']), 30.00);

			$ePayment = \payment\Payment::model()
				->select('id')
				->whereInvoicing($eInvoicingFinal)
				->get();

			$this->register(\cash\Cash::INVOICING, $ePayment);
			$this->assertEquals($hasVat ? [17.91, 1.65] : [19.56, 0.0], $this->getRegisterAmounts($eInvoicingFinal), $label.' : l\'acompte réglé, le reste entre avec sa seule taxe');

			$this->import('2026-06-01');
			$this->importCash();

			$this->assertEquals($hasVat ? [0.0, 0.0, 4.18, 45.38] : [0.0, 0.0, 0.0, 49.56], $this->getBalancesOfSale(), $label.' : la vente entière');

		});

	}

	/**
	 * Le reste de 19,56 entré au cahier alors que la plateforme n'avait pas encore rendu l'acompte. Rejeté ensuite, l'acompte
	 * retient la ligne validée comme un virement : rien n'est écrit.
	 */
	public function testACashLineWaitsForItsRejectedDeposit(): void {

		$this->eachKeeping(function(string $label, bool $hasVat) {

			$this->restart();

			$this->setClock('2026-05-10 12:00:00');
			$eSale = $this->createDepositSale($hasVat);
			$this->getRegister();
			$eInvoicingDeposit = $this->send($this->createDepositReturnedUnpaid($eSale, 30.00));

			$this->setClock('2026-06-10 12:00:00');
			$eInvoicingFinal = $this->createElectronicFinal($eSale);
			$this->payFinalInRegister($eInvoicingFinal, 19.56);
			$this->rejectDeposit($eInvoicingDeposit);

			$cCash = ImportLib::getSourceOperations($this->getStructureAccounting(), '2026-06', ['type' => 'cash', 'eRegister' => $this->getRegister()])[1]
				->find(fn($eOperation) => $eOperation instanceof \cash\Cash and $eOperation['invoicing']->is($eInvoicingFinal));

			$this->assertEquals(array_fill(0, $hasVat ? 2 : 1, ImportLib::IGNORED_DEPOSIT_UNPAID), $cCash->getColumn('ignoredReason'), $label.' : les lignes de caisse du reste, une par taux');
			$this->assertEquals($this->getTextOfRejectedDeposit($eInvoicingDeposit), new SaleUi()->getIgnoredReasonText(ImportLib::IGNORED_DEPOSIT_UNPAID, $cCash->first(), $this->getStructureAccounting(), forImport: TRUE), $label.' : elle dit d\'enregistrer le règlement de l\'acompte');

			$this->import('2026-06-01');
			$this->importCash();

			$this->assertEquals(0, $this->countOperations(), $label.' : rien n\'est écrit');

		});

	}

	/**
	 * « Tout importer dans le cahier », quand le reste de 19,56 d'une finale et deux factures électroniques sans acompte sont
	 * réglés, et que l'acompte de la finale est rejeté : les deux autres entrent, la finale reste proposée et dit ce qu'elle
	 * attend. L'acompte réglé, un second passage la prend avec 1,65 de taxe.
	 */
	public function testTheMassImportLeavesTheFinalOfARejectedDeposit(): void {

		$this->eachKeeping(function(string $label, bool $hasVat) {

			$this->restart();

			$this->setClock('2026-05-10 12:00:00');
			$eMethod = $this->createMethod();
			$eRegister = $this->createRegisterOpen(eMethod: $eMethod);
			[$eInvoicingDeposit, $eInvoicingFinal] = $this->createFinalOfRejectedDeposit($hasVat);
			$invoicings = [$this->createFinalWithoutDeposit($hasVat), $this->createFinalWithoutDeposit($hasVat)];

			$this->payByMethod($eInvoicingFinal, 19.56, $eMethod);

			foreach($invoicings as $eInvoicing) {
				$this->payByMethod($eInvoicing, 49.56, $eMethod);
			}

			[$awaited, $html] = $this->getRegisterSuggestions($eRegister);

			$this->assertEquals([
				$eInvoicingFinal['id'] => $eInvoicingDeposit['invoice']['id'],
				$invoicings[0]['id'] => NULL,
				$invoicings[1]['id'] => NULL,
			], $awaited, $label.' : seule la finale attend un acompte');
			$this->assertEquals([1, 2, 3], [
				substr_count($html, $this->getTextOfRejectedDeposit($eInvoicingDeposit)),
				substr_count($html, 'suggestion:doImport?'),
				substr_count($html, 'suggestion:doIgnore?'),
			], $label.' : elle dit d\'enregistrer le règlement de l\'acompte, sans le bouton qui serait refusé');
			$this->assertTrue(str_contains($html, 'Vous allez importer 2 opérations'), $label.' : le bouton compte les deux autres');

			$this->importAllInRegister($eRegister, $label.' : l\'acompte impayé');

			$whole = $hasVat ? [45.38, 4.18] : [49.56, 0.0];

			$this->assertEquals([[0.0, 0.0], $whole, $whole], array_map($this->getRegisterAmounts(...), [$eInvoicingFinal, ...$invoicings]), $label.' : les deux autres sont au cahier, la finale n\'y est pas');
			$this->assertEquals([$eInvoicingFinal['id'] => $eInvoicingDeposit['invoice']['id']], $this->getRegisterSuggestions($eRegister)[0], $label.' : elle reste proposée');

			$this->setClock('2026-06-20 12:00:00');
			$this->payFinal(\invoicing\InvoicingLib::getById($eInvoicingDeposit['id']), 30.00);

			[$awaited, $html] = $this->getRegisterSuggestions($eRegister);

			$this->assertEquals([$eInvoicingFinal['id'] => NULL], $awaited, $label.' : l\'acompte réglé, elle n\'attend plus');
			$this->assertEquals([0, 1], [substr_count($html, 'Enregistrez '), substr_count($html, 'suggestion:doImport?')], $label.' : son bouton revient');

			$this->importAllInRegister($eRegister, $label.' : l\'acompte réglé');

			$this->assertEquals($hasVat ? [17.91, 1.65] : [19.56, 0.0], $this->getRegisterAmounts($eInvoicingFinal), $label.' : le reste entre avec sa seule taxe');

		});

	}

	/**
	 * Le même reste de 19,56, payé par une transaction d'un cahier relié. « Confirmer les propositions » le rapproche sans écrire
	 * sa ligne, et chaque import du cahier la laisse sans rien refuser, à côté des factures sans acompte, dont la ligne est
	 * écrite. L'acompte réglé, l'import suivant l'écrit avec 1,65 de taxe.
	 */
	public function testALinkedRegisterLeavesTheFinalOfARejectedDeposit(): void {

		$this->eachKeeping(function(string $label, bool $hasVat) {

			$this->restart();

			$this->setClock('2026-05-10 12:00:00');
			$eMethod = $this->createMethod();
			$eRegister = $this->createRegisterOpen(eMethod: $eMethod);

			// Sans build() : relier un cahier demande la connexion du prestataire, qu'aucun test n'appelle
			\cash\Register::model()->update($eRegister, ['sumup' => 1]);
			$eRegister = \cash\RegisterLib::getById($eRegister['id']);

			[$eInvoicingDeposit, $eInvoicingFinal] = $this->createFinalOfRejectedDeposit($hasVat);
			$eInvoicingProposed = $this->createFinalWithoutDeposit($hasVat);

			$this->payByMethod($eInvoicingFinal, 19.56, $eMethod);
			$this->payByMethod($eInvoicingProposed, 49.56, $eMethod);
			$this->createTransaction($eRegister, 19.56);
			$this->createTransaction($eRegister, 49.56);

			$whole = $hasVat ? [45.38, 4.18] : [49.56, 0.0];

			$this->assertEquals(2, \cash\TransactionLib::reconciliateProposed($eRegister), $label.' : les deux propositions sont confirmées');
			$this->assertEquals([[0.0, 0.0], $whole], array_map($this->getRegisterAmounts(...), [$eInvoicingFinal, $eInvoicingProposed]), $label.' : la finale est rapprochée sans ligne au cahier');

			// Créée après la confirmation : une facture à régler du même montant aurait retiré la proposition de l'autre
			$eInvoicingChosen = $this->createFinalWithoutDeposit($hasVat);
			$eTransaction = $this->createTransaction($eRegister, 49.56);
			\cash\TransactionLib::reconciliateWithElement($eTransaction, \cash\Cash::INVOICING, \cash\TransactionLib::getReconciliableElement($eTransaction, \cash\Cash::INVOICING, $eInvoicingChosen['id'], FALSE));

			$this->assertEquals([1, 0], [
				\cash\TransactionLib::importReconciledInCash($eRegister),
				\cash\TransactionLib::importReconciledInCash($eRegister),
			], $label.' : l\'import écrit la seule ligne qui n\'attend rien, et le suivant aucune');
			$this->assertEquals([[0.0, 0.0], $whole], array_map($this->getRegisterAmounts(...), [$eInvoicingFinal, $eInvoicingChosen]), $label.' : celle de la facture sans acompte');

			$this->setClock('2026-06-20 12:00:00');
			$this->payFinal(\invoicing\InvoicingLib::getById($eInvoicingDeposit['id']), 30.00);

			$this->assertEquals(1, \cash\TransactionLib::importReconciledInCash($eRegister), $label.' : l\'acompte réglé, l\'import suivant écrit la finale');
			$this->assertEquals($hasVat ? [17.91, 1.65] : [19.56, 0.0], $this->getRegisterAmounts($eInvoicingFinal), $label.' : avec sa seule taxe');

		});

	}

	private function createFinalWithoutDeposit(bool $hasVat): \invoicing\Invoicing {
		return $this->transmit($this->setInvoiceGenerated($this->createInvoice($this->createDepositSale($hasVat))));
	}

	/** Un règlement que le cahier du mode n'a pas encore. */
	private function payByMethod(\invoicing\Invoicing $eInvoicing, float $amount, \payment\Method $eMethod): void {
		$this->createPaymentOnInvoicing($eInvoicing, $amount, new \bank\Cashflow(), ['method' => $eMethod, 'methodName' => $eMethod['name']]);
	}

	/** Sans build() : une transaction vient du prestataire, qu'aucun test n'appelle. */
	private function createTransaction(\cash\Register $eRegister, float $amount): \cash\Transaction {

		$eImport = new \cash\Import([
			'register' => $eRegister,
			'partner' => \cash\Import::SUMUP,
			'startDate' => \Clock::datetime(),
			'endDate' => \Clock::datetime(),
			'result' => [],
			'status' => \cash\Import::PROCESSING,
		]);
		\cash\ImportLib::create($eImport);

		$eTransaction = new \cash\Transaction([
			'register' => $eRegister,
			'partner' => \cash\Transaction::SUMUP,
			'import' => $eImport,
			'externalId' => 'deposit_awaited_ai_'.uniqid(),
			'date' => \Clock::datetime(),
			'amount' => $amount,
			'type' => \cash\Transaction::CREDIT,
			'status' => \cash\Transaction::WAITING,
		]);
		\cash\TransactionLib::create($eTransaction);

		return \cash\TransactionLib::getById($eTransaction['id']);

	}

	/**
	 * Les factures électroniques que le cahier propose, et la liste que son panneau d'import en montre.
	 *
	 * @return array{array<int, ?int>, string} L'acompte attendu par chacune, puis la liste
	 */
	private function getRegisterSuggestions(\cash\Register $eRegister): array {

		$eRegister = \cash\RegisterLib::getById($eRegister['id']);
		$eRegister['cMethodReceived'] = \cash\RegisterMethodLib::getMethodsByRegister($eRegister);
		$eRegister['cRegisterAwaiting'] = new \Collection();
		$eRegister['importUntil'] = NULL;
		$eRegister['isCashReceipts'] = \cash\RegisterLib::isCashReceipts();

		$cSuggestion = \cash\SuggestionLib::getAllForRegister($eRegister, \cash\CashLib::getInitialByRegister($eRegister)['date']);

		$awaited = [];

		foreach($cSuggestion[\cash\Cash::INVOICING] as $eSuggestion) {
			$awaited[$eSuggestion['invoicing']['id']] = $eSuggestion['eDepositAwaited']['id'] ?? NULL;
		}

		$html = new \cash\CashUi()->getImport(
			$eRegister,
			$cSuggestion[\cash\Cash::BANK_CASHFLOW],
			$cSuggestion[\cash\Cash::SELL_INVOICE],
			$cSuggestion[\cash\Cash::SELL_SALE],
			$cSuggestion[\cash\Cash::WALLET],
			$cSuggestion[\cash\Cash::INVOICING]
		);

		return [$awaited, $html];

	}

	/** « Tout importer dans le cahier » : le geste ne refuse rien et ne laisse aucune transaction ouverte. */
	private function importAllInRegister(\cash\Register $eRegister, string $label): void {

		$eRegister = \cash\RegisterLib::getById($eRegister['id']);
		$stack = array_sum(array_column(\ModuleModel::getTransactionStates(), 'stack'));

		$refused = NULL;

		try {
			\cash\SuggestionLib::importByMethod($eRegister, \cash\CashLib::getInitialByRegister($eRegister)['date'], $eRegister['closedAt'], 'suggestions');
		} catch(\FailAction $e) {
			$refused = $e->getFailWatch()->format()[0][0] ?? '';
		}

		$this->assertEquals([NULL, $stack], [$refused, array_sum(array_column(\ModuleModel::getTransactionStates(), 'stack'))], $label.' : l\'import en masse ne refuse rien');

	}

	/** Ce que la finale dit de l'acompte rejeté qu'elle attend : la date de sa facture de vente, le lien de l'électronique. */
	private function getTextOfRejectedDeposit(\invoicing\Invoicing $eInvoicingDeposit): string {

		$eInvoice = \invoicing\InvoicingLib::getById($eInvoicingDeposit['id'])['invoice'];
		$date = date('d/m/Y', strtotime(\selling\InvoiceLib::getById($eInvoice['id'])['date']));

		return 'Enregistrez <a href="'.\invoicing\InvoicingUi::url($eInvoicingDeposit).'">le règlement complet de l\'acompte du '.$date.'</a> avant';

	}

	/** L'avance, sa taxe, la taxe de la vente, exigible ou en attente, et le produit. */
	private function getBalancesOfSale(): array {

		$balances = $this->getBalances(self::CLASSES, 2026);

		return [$balances['advance'], $balances['vatAdvance'], round($balances['vat'] + $balances['vatPending'], 2), $balances['sold']];

	}

	/** Le numéro de chaque pièce du fichier de précomptabilité de juin. */
	private function getFileDocuments(): array {

		$search = new \Search(['from' => '2026-06-01', 'to' => '2026-06-30']);

		return array_unique(array_column(FecLib::getExport($this->getStructureAccounting(), $search, NULL, 0)['operations'], FecLib::FEC_COLUMN_DOCUMENT));

	}

	/**
	 * Un acompte de 30,00 envoyé, réglé, puis rejeté sans son contenu. Sa facture électronique n'a pas d'acheteur : les écritures
	 * de son règlement prennent le client de la facture de vente, et soldent à l'engagement la pièce importée avant l'envoi.
	 */
	public function testAPaymentWithoutTheBuyerOfItsInvoice(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) {

			$this->restart();

			$this->setClock('2026-05-10 12:00:00');
			$eSale = $this->createDepositSale($hasVat);
			$eInvoiceDeposit = $this->createDepositReturnedUnpaid($eSale, 30.00);
			$this->import('2026-05-01');

			$this->setClock('2026-06-10 12:00:00');
			$eInvoicingDeposit = $this->send($eInvoiceDeposit);
			$ePayment = $this->payFinal($eInvoicingDeposit, 30.00);
			$this->rejectDeposit($eInvoicingDeposit);
			$this->import('2026-06-01');

			$cOperation = \journal\Operation::model()
				->select(['id', 'thirdParty', 'accountLabel', 'lettering'])
				->whereHash(\payment\PaymentLib::getById($ePayment['id'])['accountingHash'])
				->getCollection();

			$eThirdParty = \thirdParty\ThirdPartyLib::getOrCreateByCustomer($eSale['customer']);
			$this->assertTrue($cOperation->notEmpty(), $label.' : témoin, le règlement entre');
			$this->assertEquals(0, $cOperation->find(fn($eOperation) => $eOperation['thirdParty']->is($eThirdParty) === FALSE)->count(), $label.' : au nom du client');

			if($accountingType === \financialYear\FinancialYear::ACCRUAL) {

				$cOperationCustomer = $cOperation->find(fn($eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS));

				$this->assertEquals(1, $cOperationCustomer->count(), $label.' : témoin, le règlement solde la pièce de l\'acompte');

				$lettering = $cOperationCustomer->first()['lettering'];
				$this->assertTrue($lettering !== NULL and \journal\LetteringLib::isPartial($lettering) === FALSE, $label.' : lettré avec elle, en entier');

			}

		});

	}

	/**
	 * Un acompte papier de 30,00, ou l'avoir d'un premier acompte de 10,00, a deux factures électroniques, dont une rejetée. La
	 * finale cite celle que la vente ne désigne plus, ou les deux : l'acompte est repris une fois, par la pièce de la finale à
	 * l'engagement, et sinon par son règlement, ou par la pièce de reprise quand elle reste due.
	 */
	public function testADepositSentTwiceIsTakenOnce(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) {

			foreach(['acompte' => FALSE, 'avoir' => TRUE] as $kind => $isCreditNote) {
				foreach(['la première citée' => [1, [0]], 'les deux citées' => [1, [0, 1]], 'la seconde citée' => [0, [1]]] as $name => [$designated, $cited]) {
					foreach([19.56, 0.0] as $rest) {

						if($rest === 0.0 and $accountingType === \financialYear\FinancialYear::ACCRUAL) {
							continue;
						}

						$case = $label.' / '.$kind.' / '.$name.' / reste '.(($rest === 0.0) ? 'dû' : 'payé');
						$this->restart();

						$this->setClock('2026-05-10 12:00:00');
						$eSale = $this->createDepositSale($hasVat);
						$eInvoiceCredit = $isCreditNote ? $this->createCreditNote($this->createDeposit($eSale, 10.00, FALSE)) : new \selling\Invoice();
						$eInvoiceDeposit = $this->createDeposit($eSale, 30.00, FALSE);
						$invoicings = $this->transmitTwice($isCreditNote ? $eInvoiceCredit : $eInvoiceDeposit, $designated);
						$this->import('2026-05-01');

						$this->setClock('2026-06-10 12:00:00');
						$eInvoicingFinal = $this->cite($this->createElectronicFinal($eSale), array_map(fn(int $position) => $invoicings[$position], $cited));

						if($rest > 0.0) {
							$this->payFinal($eInvoicingFinal, $rest);
							$expected = $this->getWhole($hasVat);
						} else {
							$expected = $hasVat ? self::balances(vat: 2.53, sold: 27.47) : self::balances(sold: 30.00);
						}

						$this->import('2026-06-01');
						$this->assertEquals($expected, $this->getBalances(self::CLASSES, 2026), $case.' : l\'acompte repris une fois');

						$operations = $this->countOperations();
						$this->import('2026-06-01');
						$this->assertEquals($operations, $this->countOperations(), $case.' : un second import n\'écrit rien');

					}
				}
			}

		});

	}

	/**
	 * Une finale sans facture de vente n'a que sa liste pour retrouver ses acomptes. La facture électronique que la vente ne
	 * désigne plus y reste lue quand elle est seule, et s'efface quand la liste cite aussi celle que la vente désigne.
	 */
	public function testAFinalWithoutItsSellingInvoiceKeepsItsDeposit(): void {

		$this->keeping = [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, \structure\Configuration::CASH, TRUE];
		$this->restart();

		$this->setClock('2026-05-10 12:00:00');
		$eSale = $this->createDepositSale(TRUE);
		$invoicings = $this->transmitTwice($this->createDeposit($eSale, 30.00, FALSE), 0);
		$eInvoicingFinal = $this->createElectronicFinal($eSale);

		// Sans build() : la finale d'un autre logiciel n'a pas de facture de vente
		\invoicing\Invoicing::model()->update($eInvoicingFinal, ['invoice' => NULL]);

		foreach(['seule' => [[$invoicings[1]], $invoicings[1]], 'avec celle que la vente désigne' => [$invoicings, $invoicings[0]]] as $name => [$cited, $eInvoicingRead]) {
			$this->assertEquals([$eInvoicingRead['id']], InvoicingLib::getDeposits($this->cite($eInvoicingFinal, $cited))->getIds(), 'la facture électronique rejetée, citée '.$name);
		}

	}

	/**
	 * Un second acompte électronique dont la liste cite le premier : seule une finale reprend des acomptes, et les deux avances
	 * restent ouvertes, 20,00 et 10,00.
	 */
	public function testADepositTakesNoDeposit(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode) {

			if($accountingMode !== \financialYear\FinancialYear::CASH_RECEIPTS) {

				$this->restart();

				$this->setClock('2026-05-10 12:00:00');
				$eSale = $this->createDepositSale($hasVat);
				$eInvoiceFirst = $this->createDeposit($eSale, 20.00, TRUE);
				$eInvoiceSecond = $this->createDeposit($eSale, 10.00, TRUE);

				// Sans build() : `deposits` n'est posé que par la synchronisation
				\invoicing\Invoicing::model()->update($eInvoiceSecond['invoicing'], ['deposits' => [$eInvoiceFirst['invoicing']['id']]]);

				$this->import('2026-05-01');

				$this->assertEquals($this->getAdvance($hasVat), $this->getBalances(self::CLASSES, 2026), $label.' : les deux avances, aucune reprise');

			}

		});

	}

	/**
	 * Deux acomptes, 30,00 et 19,56, soldent la vente : aucun règlement de la finale ne porte leur reprise. En trésorerie,
	 * une pièce propre l'écrit, qui cite leurs numéros ; à l'engagement, la pièce de la finale.
	 */
	public function testAFinalCoveredByItsDeposits(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) {

			foreach(['papier' => [FALSE, FALSE], 'électronique et papier' => [TRUE, FALSE], 'électroniques' => [TRUE, TRUE]] as $name => [$isFirstElectronic, $isSecondElectronic]) {

				$this->restart();

				$this->setClock('2026-05-10 12:00:00');
				$eSale = $this->createDepositSale($hasVat);
				$numbers = [
					$this->createDeposit($eSale, 30.00, $isFirstElectronic)['number'],
					$this->createDeposit($eSale, 19.56, $isSecondElectronic)['number'],
				];
				$this->import('2026-05-01');

				$this->setClock('2026-06-10 12:00:00');
				$eInvoicingFinal = $this->createElectronicFinal($eSale);
				$this->import('2026-06-01');

				$this->assertEquals($this->getWhole($hasVat), $this->getBalances(self::CLASSES, 2026), $label.' / '.$name.' : le produit entré sans règlement de la finale');

				if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
					continue;
				}

				$this->assertNoWarning(function() use($eInvoicingFinal, $label, $name) {
					$this->assertTrue(FecTakeoverLib::areDepositsImported($eInvoicingFinal), $label.' / '.$name.' : les acomptes sont en comptabilité');
				}, $label.' / '.$name.' : les règlements des deux acomptes');

				$isPiece = ($accountingType === \financialYear\FinancialYear::CASH);
				$descriptions = \journal\Operation::model()->whereDocument($eInvoicingFinal['number'].FecTakeoverLib::DOCUMENT_SUFFIX)->getColumn('description');

				$this->assertEquals($isPiece, $descriptions !== [], $label.' / '.$name.' : la pièce propre en trésorerie seulement');

				if($isPiece and $descriptions !== []) {
					foreach($numbers as $number) {
						$this->assertTrue(str_contains($descriptions[0], $number), $label.' / '.$name.' : le libellé cite l\'acompte '.$number.', lu : '.$descriptions[0]);
					}
				}

			}

		});

	}

	/**
	 * La finale réglée en trois fois, chaque règlement importé avant le suivant. Des 1,65 de taxe encore dus, 0,73 à 5,5 % et
	 * 0,92 à 20 %, chacun des deux règlements de 2,00 en porte 0,16. Le dernier porte les 1,33 qui restent, et non les 1,31 de
	 * sa part.
	 */
	public function testTheFinalPaidInThreePayments(): void {

		$this->eachKeeping(function(string $label, bool $hasVat) {

			$this->restart();

			$this->setClock('2026-05-10 12:00:00');
			$eSale = $this->createDepositSale($hasVat);
			$this->createDeposit($eSale, 30.00, FALSE);
			$this->import('2026-05-01');

			$this->setClock('2026-06-10 12:00:00');
			$eInvoicingFinal = $this->createElectronicFinal($eSale);
			$this->payFinal($eInvoicingFinal, 2.00);
			$this->import('2026-06-01');

			$balances = $this->getBalances(self::CLASSES, 2026);
			$this->assertEquals([0.0, 0.0], [$balances['advance'], $balances['vatAdvance']], $label.' : l\'acompte repris avec le premier règlement');

			foreach(['2026-07' => 2.00, '2026-08' => 15.56] as $month => $amount) {
				$this->setClock($month.'-10 12:00:00');
				$this->payFinal($eInvoicingFinal, $amount);
				$this->import($month.'-01');
			}

			$this->assertEquals($this->getWhole($hasVat), $this->getBalances(self::CLASSES, 2026), $label.' : la vente entière après le dernier');

		});

	}

	/**
	 * La finale réglée en espèces au cahier : ses lignes gardent la taxe de ce qui reste dû, et portent la reprise. Après
	 * deux acomptes de 12,00 et 6,00, qui portent 1,01 et 0,50 de taxe, il en reste 2,67 des 4,18, et non les 2,66 que
	 * donnerait la part des 31,56 encore dus dans chaque taux.
	 */
	public function testTheFinalPaidInTheRegister(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) {

			foreach([
				'un acompte' => [[30.00], FALSE, 19.56, 17.91, 1.65],
				'un acompte envoyé et pas encore rendu' => [[30.00], TRUE, 19.56, 17.91, 1.65],
				'deux acomptes' => [[12.00, 6.00], FALSE, 31.56, 28.89, 2.67],
			] as $name => [$amountsDeposit, $isSent, $amount, $amountExcludingVat, $vat]) {

				$this->restart();

				$this->setClock('2026-05-10 12:00:00');
				$eSale = $this->createDepositSale($hasVat);
				$this->getRegister();

				foreach($amountsDeposit as $amountDeposit) {
					$eInvoiceDeposit = $this->createDeposit($eSale, $amountDeposit, FALSE);
				}

				$this->import('2026-05-01');

				if($isSent) {
					$this->send($eInvoiceDeposit);
				}

				$this->setClock('2026-06-10 12:00:00');
				$eInvoicingFinal = $this->createElectronicFinal($eSale);
				$this->payFinalInRegister($eInvoicingFinal, $amount);

				$this->assertEquals($hasVat ? [$amountExcludingVat, $vat] : [$amount, 0.0], $this->getRegisterAmounts($eInvoicingFinal), $label.' / '.$name.' : le hors taxe et la taxe au cahier');

				$this->import('2026-06-01');
				$this->importCash();

				$this->assertEquals($this->getWhole($hasVat), $this->getBalances(self::CLASSES, 2026), $label.' / '.$name.' : la vente entière par le cahier');

				if($accountingType !== \financialYear\FinancialYear::ACCRUAL) {
					$this->assertFalse(\journal\Operation::model()->whereDocument($eInvoicingFinal['number'].FecTakeoverLib::DOCUMENT_SUFFIX)->exists(), $label.' / '.$name.' : la reprise dans la ligne du cahier, sans pièce propre');
				}

			}

		});

	}

	/**
	 * Une facture reçue de 73,20 à 20 %, soit 61,00 et 12,20 de taxe. Son acompte électronique de 24,40, soit 20,33 et 4,07,
	 * est réglé par virement. Au livre des recettes, l'acompte d'un achat est écrit comme un achat, sans avance, et a déjà
	 * déduit sa taxe (`FecInvoicingLib::getDepositVat()`) : le solde de 48,80 payé au cahier porte 40,67 et 8,13, et non 36,60
	 * et 12,20, qui la déduiraient deux fois. En trésorerie, la reprise de l'avance donne les mêmes montants.
	 */
	public function testAPurchasePaidInTheRegister(): void {

		$classes = [
			'advance' => \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEPOSIT_CLASS,
			'vatAdvance' => \account\AccountSetting::VAT_TO_REGULATE_DEPOSIT_CLASS,
			'vat' => \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT,
			'charge' => \account\AccountSetting::CHARGE_ACCOUNT_CLASS,
		];

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) use($classes) {

			if($hasVat and $accountingType !== \financialYear\FinancialYear::ACCRUAL) {

				$this->restart();

				$this->setClock('2026-05-10 12:00:00');
				$this->getRegister();
				$eInvoicingDeposit = $this->createInvoicingIn(24.40, 20.0, ['profile' => \invoicing\Invoicing::DEPOSIT, 'type' => 386]);
				$this->createPaymentOnInvoicing($eInvoicingDeposit, 24.40, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, 24.40, 'Virement du décor'));
				ImportLib::do($this->getStructureAccounting(), 'invoicing', '2026-05-01', new \cash\Register(), \invoicing\Invoicing::IN);

				$this->setClock('2026-06-10 12:00:00');
				$eInvoicingFinal = $this->createInvoicingIn(73.20, 20.0, [
					'deposits' => [$eInvoicingDeposit['id']],
					'netPriceIncludingVat' => 48.80,
					'paymentAmount' => 48.80,
				]);
				$this->payFinalInRegister($eInvoicingFinal, 48.80);

				$this->assertEquals([40.67, 8.13], $this->getRegisterAmounts($eInvoicingFinal), $label.' : le hors taxe et la taxe au cahier');

				$this->importCash();

				$this->assertEquals(['advance' => 0.0, 'vatAdvance' => 0.0, 'vat' => -12.20, 'charge' => -61.00], $this->getBalances($classes), $label.' : la charge et la taxe de la facture, une fois');

			}

		});

	}

	/**
	 * L'acompte papier réglé au cahier sur la vente y est écrit en produit : la finale électronique n'en reprend rien, et la
	 * contre-passation des reprises en trop (`FecTakeoverLib::generateExcess()`), qui rejoue la reprise d'avant, non plus.
	 */
	public function testAPaperDepositPaidInTheRegister(): void {

		$this->eachKeeping(function(string $label, bool $hasVat) {

			$this->restart();

			$this->setClock('2026-05-10 12:00:00');
			$eSale = $this->createDepositSale($hasVat);
			$this->createDepositPaidInRegister($eSale, 30.00);
			$this->import('2026-05-01');
			$this->importCash();

			$this->setClock('2026-06-10 12:00:00');
			$eInvoicingFinal = $this->createElectronicFinal($eSale);
			$this->payFinal($eInvoicingFinal, 19.56);
			$this->import('2026-06-01');

			$this->assertEquals($this->getWhole($hasVat), $this->getBalances(self::CLASSES, 2026), $label.' : la vente entière, l\'acompte par le cahier');

			$eFinancialYear = \financialYear\FinancialYearLib::getByDate('2026-06-10');
			$fecTakeover = new FecTakeoverLib(\account\AccountLib::deferred($this->getStructureAccounting(), $eFinancialYear));

			$this->assertEquals([], $fecTakeover->generateExcess($eInvoicingFinal, '2026-06-10', 'Décor'), $label.' : rien à contre-passer');

		});

	}

	/**
	 * Un acompte de 30,00 réglé au cahier sur la vente, envoyé, puis rejeté sans son contenu. La plateforme rend ensuite une
	 * seconde facture électronique du même numéro, que la vente désigne : avant la finale, qui cite la seconde, après elle, qui
	 * cite la première, ou une fois le reste de 19,56 au cahier. L'acompte s'est écrit en vente avec 2,53 de taxe. La ligne du
	 * reste a donc 1,65, et la vente finit à 4,18, que la ligne de l'acompte soit importée avant celle du reste ou non.
	 */
	public function testADepositPaidInTheRegisterRejectedThenReturned(): void {

		$this->eachKeeping(function(string $label, bool $hasVat) {

			foreach(['avant la finale', 'après la finale', 'après le règlement du reste'] as $return) {
				foreach(['acompte importé' => TRUE, 'acompte pas encore importé' => FALSE] as $name => $isImported) {

					$case = $label.' / rendu '.$return.' / '.$name;
					$this->restart();

					$this->setClock('2026-05-10 12:00:00');
					$eSale = $this->createDepositSale($hasVat);
					$eInvoiceDeposit = $this->createDepositPaidInRegister($eSale, 30.00);

					if($isImported) {
						$this->importCash();
						$this->assertEquals($hasVat ? self::balances(vat: 2.53, sold: 27.47) : self::balances(sold: 30.00), $this->getBalances(self::CLASSES, 2026), $case.' : témoin, l\'acompte écrit en vente');
					}

					$eInvoicingRejected = $this->send($eInvoiceDeposit);
					$this->rejectDeposit($eInvoicingRejected);

					if($return === 'avant la finale') {
						$this->returnRejectedDeposit($eInvoiceDeposit, $case);
					}

					$this->setClock('2026-06-10 12:00:00');
					$eInvoicingFinal = $this->createElectronicFinal($eSale);
					$this->assertEquals($return !== 'avant la finale', in_array($eInvoicingRejected['id'], $eInvoicingFinal['deposits']), $case.' : témoin, la facture que la finale cite');

					if($return === 'après la finale') {
						$this->returnRejectedDeposit($eInvoiceDeposit, $case);
					}

					$this->payFinalInRegister($eInvoicingFinal, 19.56);
					$this->assertEquals($hasVat ? [17.91, 1.65] : [19.56, 0.0], $this->getRegisterAmounts($eInvoicingFinal), $case.' : le reste entre au cahier avec sa seule taxe');

					if($return === 'après le règlement du reste') {
						$this->returnRejectedDeposit($eInvoiceDeposit, $case);
					}

					if($isImported === FALSE) {
						$this->setClock('2026-05-10 12:00:00');
						$this->importCash();
						$this->setClock('2026-06-10 12:00:00');
					}

					$this->import('2026-05-01');
					$this->import('2026-06-01');
					$this->importCash();
					$this->assertEquals($this->getWhole($hasVat), $this->getBalances(self::CLASSES, 2026), $case.' : la vente entière, une fois');

					$operations = $this->countOperations();
					$this->import('2026-06-01');
					$this->importCash();
					$this->assertEquals($operations, $this->countOperations(), $case.' : un second import n\'écrit rien');

				}
			}

		});

	}

	/** La seconde facture électronique d'un acompte rejeté, rendue avec son contenu : la vente la désigne. */
	private function returnRejectedDeposit(\selling\Invoice $eInvoiceDeposit, string $case): void {

		$eInvoicing = $this->transmit($eInvoiceDeposit);

		$this->assertTrue(\selling\InvoiceLib::getById($eInvoiceDeposit['id'])['invoicing']->is($eInvoicing), $case.' : témoin, la vente désigne la facture rendue');

	}

	/**
	 * Un acompte de 30,00 réglé au cahier sur la vente, dont un avoir rend 10,00 par chèque ou au cahier, tous deux passés par la
	 * plateforme. L'acompte s'est écrit en vente avec 2,53 de taxe, l'avoir en rend 0,84, et il reste dû 29,56, avec 2,49. La
	 * ligne du reste a cette seule taxe, et la vente finit à 4,18, que mai soit importé avant elle ou non.
	 */
	public function testADepositPaidInTheRegisterThenCredited(): void {

		$this->eachKeeping(function(string $label, bool $hasVat) {

			foreach(['chèque' => FALSE, 'cahier' => TRUE] as $refund => $isRefundInRegister) {
				foreach(['mai importé avant' => TRUE, 'mai importé après' => FALSE] as $name => $isImported) {

					$case = $label.' / rendu par '.$refund.' / '.$name;
					$this->restart();

					$this->setClock('2026-05-10 12:00:00');
					$eSale = $this->createDepositSale($hasVat);
					$eInvoiceDeposit = $this->createDepositPaidInRegister($eSale, 30.00);
					$this->transmit($eInvoiceDeposit);

					$this->setClock('2026-05-20 12:00:00');
					$eInvoiceCredit = $isRefundInRegister ? $this->createCreditNoteInCash($eInvoiceDeposit, 10.00) : $this->createCreditNote($eInvoiceDeposit, 10.00);
					$eInvoicingCredit = $this->returnCreditNote($this->transmit($eInvoiceCredit));

					if($isRefundInRegister) {
						$this->register(\cash\Cash::INVOICING, $eInvoiceCredit['depositPayment']);
						$this->assertEquals($hasVat ? [9.16, 0.84] : [10.00, 0.0], $this->getRegisterAmounts($eInvoicingCredit), $case.' : témoin, le remboursement au cahier');
					}

					if($isImported) {
						$this->importCash();
						$this->import('2026-05-01');
					}

					$this->setClock('2026-06-10 12:00:00');
					$eInvoicingFinal = $this->createElectronicFinal($eSale);
					$this->assertEquals([29.56, 2], [$eInvoicingFinal['invoice']['netPriceIncludingVat'], count($eInvoicingFinal['deposits'])], $case.' : témoin, la finale déduit l\'acompte et son avoir');

					$this->payFinalInRegister($eInvoicingFinal, 29.56);
					$this->assertEquals($hasVat ? [27.07, 2.49] : [29.56, 0.0], $this->getRegisterAmounts($eInvoicingFinal), $case.' : le reste entre au cahier avec sa seule taxe');

					if($isImported === FALSE) {
						$this->setClock('2026-05-20 12:00:00');
						$this->importCash();
						$this->import('2026-05-01');
						$this->setClock('2026-06-10 12:00:00');
					}

					$this->import('2026-06-01');
					$this->importCash();
					$this->assertEquals($this->getWhole($hasVat), $this->getBalances(self::CLASSES, 2026), $case.' : la vente entière, une fois');

					$operations = $this->countOperations();
					$this->import('2026-06-01');
					$this->importCash();
					$this->assertEquals($operations, $this->countOperations(), $case.' : un second import n\'écrit rien');

				}
			}

		});

	}

	/** L'avoir d'une part d'un acompte, rendue en espèces. */
	private function createCreditNoteInCash(\selling\Invoice $eInvoiceDeposit, float $amount): \selling\Invoice {

		$eInvoiceCredit = \selling\InvoiceLib::createDepositCreditNote(\selling\InvoiceLib::getById($eInvoiceDeposit['id']), new \payment\Payment([
			'method' => $this->getMethod(),
			'paidAt' => \Clock::date(),
		]), \Clock::date(), amount: $amount);

		$eInvoiceCredit = \selling\InvoiceLib::getById($eInvoiceCredit['id']);
		\selling\InvoiceLib::associateDocument($eInvoiceCredit);

		return $this->setInvoiceGenerated(\selling\InvoiceLib::getById($eInvoiceCredit['id']));

	}

	/**
	 * L'acompte de novembre et sa finale de janvier, en comptabilité complète : 2026 garde l'avance, 2027 la reprend et porte
	 * tout le produit.
	 */
	public function testTheFinalOfTheNextFinancialYear(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode) {

			if($accountingMode !== \financialYear\FinancialYear::CASH_RECEIPTS) {

				$this->restart();

				$this->setClock('2026-11-10 12:00:00');
				$eSale = $this->createDepositSale($hasVat);
				$this->createDeposit($eSale, 30.00, FALSE);
				$this->import('2026-11-01');

				$this->setClock('2027-01-10 12:00:00');
				$this->payFinal($this->createElectronicFinal($eSale), 19.56);
				$this->import('2027-01-01');

				$this->assertEquals($this->getAdvance($hasVat), $this->getBalances(self::CLASSES, 2026), $label.' : 2026 garde l\'avance');

				$this->assertEquals($hasVat ? self::balances(advance: -30.00, vatAdvance: 2.53, vat: 1.65, sold: 45.38) : self::balances(advance: -30.00, sold: 49.56), $this->getBalances(self::CLASSES, 2027), $label.' : 2027 la reprend');

			}

		});

	}

	/**
	 * La finale importée avant que son acompte lui soit relié, papier ou électronique. En trésorerie, l'import du mois de la
	 * finale écrit la pièce de reprise ; à l'engagement, la pièce de la finale est déjà écrite et seul le relevé la nomme.
	 */
	public function testAFinalImportedWithoutItsTakeover(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) {

			if($accountingMode !== \financialYear\FinancialYear::CASH_RECEIPTS) {

				foreach(['acompte papier' => FALSE, 'acompte électronique' => TRUE] as $kind => $isElectronic) {
					$this->playFinalImportedWithoutItsTakeover($label.' / '.$kind, $hasVat, $accountingType === \financialYear\FinancialYear::ACCRUAL, $isElectronic);
				}

			}

		});

	}

	private function playFinalImportedWithoutItsTakeover(string $label, bool $hasVat, bool $isAccrual, bool $isElectronic): void {

		$this->restart();

		$this->setClock('2026-05-10 12:00:00');
		$eSale = $this->createDepositSale($hasVat);
		$this->createDeposit($eSale, 30.00, $isElectronic);
		$this->import('2026-05-01');

		$this->setClock('2026-06-10 12:00:00');
		$eInvoicingFinal = $this->createElectronicFinal($eSale);
		$this->payFinal($eInvoicingFinal, 19.56);

		if($isElectronic) {
			// Sans build() : seule la facture électronique cite l'acompte, comme celle qu'un autre logiciel a déposée
			\selling\Invoice::model()->update($eInvoicingFinal['invoice'], ['deposits' => []]);
		}

		// Sans build() : la finale importée quand rien ne la reliait à son acompte
		$eDocument = $isElectronic ? $eInvoicingFinal : $eInvoicingFinal['invoice'];
		$deposits = $eDocument::model()->select(['deposits'])->whereId($eDocument['id'])->get()['deposits'];
		$eDocument::model()->whereId($eDocument['id'])->update(['deposits' => []]);
		$this->import('2026-06-01');
		$eDocument::model()->whereId($eDocument['id'])->update(['deposits' => $deposits]);

		$expected = [[
			'type' => 'invoicing',
			'id' => $eInvoicingFinal['id'],
			'mechanism' => 'porteur importé',
			'advance' => 30.00,
			'vat' => $hasVat ? 2.53 : 0.0,
		]];
		$getReport = fn(): array => array_map(fn(array $line) => array_intersect_key($line, $expected[0]), FecTakeoverLib::getReport());
		$getMissing = fn(string $from, string $to): array => array_values(FecTakeoverLib::getMissing($from, $to)->getIds());
		$found = $isAccrual ? [] : [$eInvoicingFinal['id']];

		$this->assertEquals($expected, $getReport(), $label.' : le relevé nomme la finale et son avance restée ouverte');
		$this->assertEquals([[], $found, []], [$getMissing('2026-01-01', '2026-05-31'), $getMissing('2026-06-01', '2026-06-30'), $getMissing('2026-07-01', '2026-12-31')], $label.' : la pièce ne manque que le mois de la finale');

		foreach(['refusée' => ['pdpStatus' => \invoicing\InvoicingSetting::STATUS_REFUSED], 'reçue' => ['direction' => \invoicing\Invoicing::IN]] as $state => $properties) {

			// Sans build() : la plateforme écrit le statut et le sens de la facture
			\invoicing\Invoicing::model()->whereId($eInvoicingFinal['id'])->update($properties);
			$this->assertEquals([[], []], [$getReport(), $getMissing('2026-06-01', '2026-06-30')], $label.' : rien à reprendre d\'une finale '.$state);
			\invoicing\Invoicing::model()->whereId($eInvoicingFinal['id'])->update(array_intersect_key($eInvoicingFinal->getArrayCopy(), $properties));

		}

		$this->import('2026-06-01');

		$this->assertEquals($isAccrual ? $expected : [], $getReport(), $label.' : après l\'import suivant');

		if($isAccrual === FALSE) {
			$this->assertEquals($this->getWhole($hasVat), $this->getBalances(self::CLASSES, 2026), $label.' : la pièce propre a repris l\'acompte');
		}

	}

	/** @return array{float, float} le hors taxe et la taxe des lignes de caisse de la facture */
	private function getRegisterAmounts(\invoicing\Invoicing $eInvoicing): array {

		$cCash = \cash\Cash::model()
			->select(['id', 'amountExcludingVat', 'vat'])
			->whereInvoicing($eInvoicing)
			->getCollection();

		return [round((float)$cCash->sum('amountExcludingVat'), 2), round((float)$cCash->sum('vat'), 2)];

	}

	/** Une facture reçue, ou émise par un autre logiciel, n'a pas de facture de vente : aucun acompte papier n'est cherché. */
	public function testAnInvoicingWithoutSellingInvoice(): void {

		$eInvoicing = $this->createInvoicingIn(120.00, 20.0);

		$this->assertTrue($eInvoicing['invoice']->empty(), 'le décor pose une facture reçue');

		$this->assertNoWarning(function() use($eInvoicing) {
			$this->assertEquals([], InvoicingLib::getPaperDepositIds(new \Collection([$eInvoicing])), 'aucun acompte papier');
			$this->assertTrue(InvoicingLib::getDeposits($eInvoicing)->empty(), 'aucun acompte');
		}, 'une finale sans facture de vente');

	}

}
?>
