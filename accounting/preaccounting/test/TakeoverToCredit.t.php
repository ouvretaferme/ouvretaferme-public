<?php
namespace preaccounting;

/**
 * La reprise qui crédite le 4191. Un acompte réglé au cahier sur la vente s'y écrit en vente, et non au 4191 : l'avoir de cet
 * acompte est donc seul à débiter le 4191, et la finale le lui rend en débitant le produit. Cette reprise s'écrit une fois,
 * comme celle d'une avance, dont elle a les comptes dans l'autre sens.
 *
 * La vente fait 49,56 TTC, 45,38 de produit et 4,18 de taxe. Son acompte de 30,00 a 2,53 de taxe, et un avoir de 10,00 en rend
 * 0,84. Les mêmes montants entrent en taxe et en produit que la reprise soit écrite sous sa pièce ou avec un règlement ; écrite
 * deux fois, elle laisse 10,00 au 4191 et 36,22 de produit.
 */
class TakeoverToCreditTest extends PaperDepositFixtureTest {

	/**
	 * Le reste de 29,56 en deux règlements de 14,78 : le premier écrit la reprise, le second la trouve faite, mai importé avant juin ou
	 * non. À l'engagement, la pièce de la finale porte la reprise, et aucun règlement n'en est pris pour l'auteur.
	 */
	public function testTwoPaymentsWriteItOnce(): void {

		$this->eachDocument(function(string $label, bool $hasVat, bool $isElectronic) {

			foreach(['mai avant juin' => TRUE, 'juin avant mai' => FALSE] as $order => $isMayFirst) {

				$case = $label.' / '.$order;
				$this->restart();
				$eSale = $this->createCredited($hasVat, $isElectronic, 10.00);

				if($isMayFirst) {
					$this->importMay();
				}

				$eDocumentFinal = $this->createFinalOf($eSale, $isElectronic);

				foreach([14.78, 14.78] as $amount) {
					$this->pay($eDocumentFinal, $amount, $isElectronic);
					$this->import('2026-06-01');
				}

				if($isMayFirst === FALSE) {
					$this->setClock('2026-05-20 12:00:00');
					$this->importMay();
					$this->setClock('2026-06-10 12:00:00');
					$this->import('2026-06-01');
				}

				$this->assertWhole($hasVat, $case);
				$this->assertWriter($eDocumentFinal, ($this->keeping[1] === \financialYear\FinancialYear::ACCRUAL) ? [0.00, 0.00] : [0.00, 10.00], $case);

			}

		});

	}

	/**
	 * Un second acompte de 15,00, revenu impayé, n'est pas au 4191 : la reprise reste celle des 10,00 de l'avoir. À l'engagement, la
	 * vente livrée est entière, et la taxe de ces 15,00, 1,27, reste en attente si elle est due à l'encaissement. Ailleurs, seuls les
	 * 34,56 reçus sont écrits, vente et taxe ensemble.
	 */
	public function testAnUnpaidDepositIsNotCounted(): void {

		$this->eachDocument(function(string $label, bool $hasVat, bool $isElectronic) {

			$this->restart();
			$eSale = $this->createCredited($hasVat, $isElectronic, 10.00);
			$eInvoiceUnpaid = $this->createDepositReturnedUnpaid($eSale, 15.00);

			if($isElectronic) {
				$this->transmit($eInvoiceUnpaid);
			}

			$this->importMay();
			$eDocumentFinal = $this->createFinalOf($eSale, $isElectronic);
			$this->pay($eDocumentFinal, 4.56, $isElectronic);
			$this->import('2026-06-01');
			$advance = $this->getBalances(self::CLASSES, 2026)['advance'];
			$this->assertEquals(0.0, $advance, $label.' : témoin, la reprise solde les 10,00 de l\'avoir');

			$operations = $this->countOperations();
			$this->import('2026-06-01');
			$this->assertEquals($operations, $this->countOperations(), $label.' : un second import n\'écrit rien');

			$this->pay($eDocumentFinal, 10.00, $isElectronic);
			$this->import('2026-06-01');

			[, $accountingType, $vatChargeability] = $this->keeping;
			$isAccrual = ($accountingType === \financialYear\FinancialYear::ACCRUAL);

			$balances = $this->getBalances(self::CLASSES, 2026);

			if($isAccrual) {
				$this->assertEquals(($hasVat and $vatChargeability === \structure\Configuration::CASH) ? array_replace(self::balances(vat: 2.91, sold: 45.38), ['vatPending' => 1.27]) : $this->getWhole($hasVat), $balances, $label.' : la vente livrée est entière, et la taxe des 15,00 attend leur encaissement');
			} else {
				$received = round($balances['sold'] + $balances['vat'], 2);
				$this->assertEquals([34.56, self::balances()], [$received, array_replace($balances, ['vat' => 0.0, 'sold' => 0.0])], $label.' : les 34,56 reçus sont en vente et en taxe, rien ne reste au 4191 ni au 44587');
			}

		});

	}

	/**
	 * Un acompte en banque de 20,00 ou de 30,00 à côté des 30,00 du cahier, rendus en entier : la reprise débite le 4191 de l'un et
	 * le crédite de l'autre. Elle fait 0,00 au total quand les deux se valent, et n'est pas écrite deux fois pour autant.
	 */
	public function testEachSide(): void {

		$this->eachDocument(function(string $label, bool $hasVat, bool $isElectronic) {

			foreach([20.00, 30.00] as $byTransfer) {
				foreach(['sous sa pièce' => TRUE, 'avec le règlement' => FALSE] as $writer => $isOwnPiece) {

					$case = $label.' / '.$byTransfer.' en banque / '.$writer;
					$this->restart();
					$eSale = $this->createCredited($hasVat, $isElectronic, 30.00);
					$eInvoiceTransfer = $this->createDeposit($eSale, $byTransfer, FALSE);

					if($isElectronic) {
						$this->transmit($eInvoiceTransfer);
					}

					$this->importMay();
					$eDocumentFinal = $this->createFinalOf($eSale, $isElectronic);

					if($isOwnPiece) {
						$this->import('2026-06-01');
					}

					foreach([10.00, 39.56 - $byTransfer] as $amount) {
						$this->pay($eDocumentFinal, $amount, $isElectronic);
						$this->import('2026-06-01');
					}

					$this->assertWhole($hasVat, $case);

				}
			}

		});

	}

	/**
	 * L'avoir qui rend les 30,00 du cahier et un second acompte de 30,00, tous deux par virement : leurs lignes au 4191 sont du même
	 * compte et du même moyen, et la reprise n'en a plus aucune à y écrire. La vente entière est là quand même, une fois.
	 */
	public function testBothByTransfer(): void {

		$this->eachDocument(function(string $label, bool $hasVat, bool $isElectronic) {

			foreach(['mai avant juin' => TRUE, 'juin avant mai' => FALSE] as $order => $isMayFirst) {

				$case = $label.' / '.$order;
				$this->restart();
				$this->setClock('2026-05-10 12:00:00');
				$eSale = $this->createDepositSale($hasVat);
				$eInvoiceDeposit = $this->createDepositPaidInRegister($eSale, 30.00);

				if($isElectronic) {
					$this->transmit($eInvoiceDeposit);
				}

				$this->setClock('2026-05-20 12:00:00');
				$eInvoiceCredit = $this->createCreditNoteBy($this->getMethodTransfer(), $eInvoiceDeposit, 30.00);
				$this->reconcilePayment($eInvoiceCredit, $eInvoiceCredit['depositPayment'], -30.00);

				if($isElectronic) {
					$this->returnCreditNote($this->transmit($eInvoiceCredit));
				}

				$this->createDeposit($eSale, 30.00, $isElectronic);

				if($isMayFirst) {
					$this->importMay();
				}

				$eDocumentFinal = $this->createFinalOf($eSale, $isElectronic);

				foreach([10.00, 9.56] as $amount) {
					$this->pay($eDocumentFinal, $amount, $isElectronic);
					$this->import('2026-06-01');
				}

				if($isMayFirst === FALSE) {
					$this->setClock('2026-05-20 12:00:00');
					$this->importMay();
					$this->setClock('2026-06-10 12:00:00');
					$this->import('2026-06-01');
				}

				$this->assertWhole($hasVat, $case);

			}

		});

	}

	/**
	 * Le reste passé au cahier, en une ou deux fois, sans avoir puis avec un avoir de 10,00 rendu au cahier ou par chèque, la caisse
	 * importée avant ou après le relevé. Sans TVA, la ligne de caisse et la reprise qu'elle écrit n'ont qu'une ligne de produit :
	 * 19,56 au crédit pour 29,56 reçus, et aucune pour 10,00 reçus. La reprise n'est pas refaite pour autant.
	 */
	public function testInTheRegister(): void {

		$this->eachDocument(function(string $label, bool $hasVat, bool $isElectronic) {

			$cases = [
				'sans avoir' => [0.00, FALSE, [[19.56], [9.78, 9.78]]],
				'avoir au cahier' => [10.00, TRUE, [[29.56], [14.78, 14.78], [10.00, 19.56]]],
				'avoir par chèque' => [10.00, FALSE, [[29.56], [14.78, 14.78]]],
			];

			foreach($cases as $name => [$credited, $isRefundInRegister, $remainders]) {
				foreach($remainders as $payments) {
					foreach(['relevé avant caisse' => FALSE, 'caisse avant relevé' => TRUE] as $order => $isCashFirst) {

						$this->restart();
						$eSale = $this->createCredited($hasVat, $isElectronic, $credited, $isRefundInRegister);
						$this->importMay();
						$eDocumentFinal = $this->createFinalOf($eSale, $isElectronic);

						foreach($payments as $amount) {

							$this->pay($eDocumentFinal, $amount, $isElectronic, TRUE);

							if($isCashFirst) {
								$this->importCash();
							}

							$this->import('2026-06-01');
							$this->importCash();
							$this->import('2026-06-01');

						}

						$this->assertWhole($hasVat, $label.' / '.$name.' / '.implode(' et ', $payments).' / '.$order);

					}
				}
			}

		});

	}

	/**
	 * Deux acomptes de 15,00 dont un seul est rendu, puis un reste du montant de l'acompte ou de celui de l'avoir : des montants
	 * égaux ne font pas prendre une reprise pour l'autre, et chaque acompte est repris une fois.
	 */
	public function testEqualAmounts(): void {

		$this->eachDocument(function(string $label, bool $hasVat, bool $isElectronic) {

			$cases = [
				'deux acomptes au cahier, un rendu' => [[[15.00, TRUE, 15.00], [15.00, TRUE, 0.00]], 34.56],
				'un acompte au cahier rendu, un en banque' => [[[15.00, TRUE, 15.00], [15.00, FALSE, 0.00]], 34.56],
				'reste égal à l\'acompte' => [[[24.78, TRUE, 0.00]], 24.78],
				'reste égal à l\'avoir' => [[[49.56, TRUE, 10.00]], 10.00],
			];

			foreach($cases as $name => [$deposits, $remainder]) {
				foreach(['cahier' => TRUE, 'banque' => FALSE] as $way => $isInRegister) {

					$this->restart();
					$this->setClock('2026-05-10 12:00:00');
					$eSale = $this->createDepositSale($hasVat);

					foreach($deposits as [$amount, $isDepositInRegister, $credited]) {
						$this->addDeposit($eSale, $amount, $isDepositInRegister, $credited, $isElectronic);
					}

					$this->importMay();
					$eDocumentFinal = $this->createFinalOf($eSale, $isElectronic);

					foreach([round($remainder / 2, 2), round($remainder / 2, 2)] as $amount) {
						$this->pay($eDocumentFinal, $amount, $isElectronic, $isInRegister);
						$this->importCash();
						$this->import('2026-06-01');
					}

					$this->assertWhole($hasVat, $label.' / '.$name.' / '.$way);

				}
			}

		});

	}

	/** Les écritures de la finale supprimées puis réimportées : la reprise revient, une fois. */
	public function testDeletedThenImportedAgain(): void {

		$this->eachDocument(function(string $label, bool $hasVat, bool $isElectronic) {

			$this->restart();
			$eSale = $this->createCredited($hasVat, $isElectronic, 10.00);
			$this->importMay();
			$eDocumentFinal = $this->createFinalOf($eSale, $isElectronic);
			$this->pay($eDocumentFinal, 29.56, $isElectronic);
			$this->import('2026-06-01');

			// Dans l'ordre inverse de l'import, que la suppression exige (FecTakeoverLib::getDeletionRefusal())
			$hashes = array_unique(\journal\Operation::model()
				->whereHash('IN', array_values(array_filter(FecTakeoverLib::getHashes(FecTakeoverLib::getPayments($eDocumentFinal)))))
				->sort(['id' => SORT_DESC])
				->getColumn('hash'));
			$this->assertDiffer([], $hashes, $label.' : témoin, les écritures de la finale');

			foreach($hashes as $hash) {
				\journal\OperationLib::deleteByHash($hash);
			}

			$this->import('2026-06-01');
			$this->assertWhole($hasVat, $label);

		});

	}

	/**
	 * Le reste de 29,56 en deux règlements, 10,00 et 19,56, importés ensemble ou l'un après l'autre : celui qui a écrit la reprise
	 * crédite le 4191 de 10,00, ce que l'avoir y a laissé. L'autre n'y écrit rien, et n'est pas pris pour l'auteur de la reprise.
	 */
	public function testOnlyThePaymentThatWroteItIsNamed(): void {

		foreach([
			'trésorerie' => [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, \structure\Configuration::CASH, TRUE],
			'trésorerie, sans TVA' => [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, \structure\Configuration::CASH, FALSE],
			'livre des recettes' => [\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::CASH, \structure\Configuration::CASH, TRUE],
		] as $label => $keeping) {
			foreach([' / papier' => FALSE, ' / électronique' => TRUE] as $form => $isElectronic) {
				foreach([' / importés ensemble' => FALSE, ' / l\'un après l\'autre' => TRUE] as $order => $isImportedBetween) {

					$case = $label.$form.$order;
					$this->keeping = $keeping;
					$this->restart();
					$eSale = $this->createCredited($keeping[3], $isElectronic, 10.00);
					$this->importMay();
					$eDocumentFinal = $this->createFinalOf($eSale, $isElectronic);
					$this->pay($eDocumentFinal, 10.00, $isElectronic);

					if($isImportedBetween) {
						$this->import('2026-06-01');
					}

					$this->pay($eDocumentFinal, 19.56, $isElectronic);
					$this->import('2026-06-01');
					$this->assertWhole($keeping[3], $case);
					$this->assertWriter($eDocumentFinal, [0.00, 10.00], $case);

				}
			}
		}

	}

	/**
	 * La reprise ordinaire d'un acompte en banque, puis son annulation dans l'écriture du même règlement : 4191 au crédit et
	 * produit au débit, comme la reprise d'un avoir. Aucun acompte n'y laisse de débit : elle n'est pas prise pour une reprise.
	 */
	public function testAnOrdinaryTakeoverReversed(): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) {

			// À l'engagement, la pièce de la finale porte la reprise, et aucun règlement ne l'écrit
			if($accountingType === \financialYear\FinancialYear::ACCRUAL) {
				return;
			}

			$this->restart();
			$this->setClock('2026-05-10 12:00:00');
			$eSale = $this->createDepositSale($hasVat);
			$this->createDeposit($eSale, 30.00, FALSE);
			$this->importMay();
			$eInvoiceFinal = $this->createFinalOf($eSale, FALSE);
			$this->pay($eInvoiceFinal, 19.56, FALSE);
			$this->import('2026-06-01');

			$cPayment = FecTakeoverLib::getPayments($eInvoiceFinal);
			$this->assertEquals([$cPayment->first()['id']], FecLib::getTakeoverWriters($cPayment, $eInvoiceFinal), $label.' : témoin, le règlement a écrit la reprise');

			$cOperation = \journal\Operation::model()
				->select(\journal\Operation::model()->getProperties())
				->whereHash($cPayment->first()['accountingHash'])
				->or(
					fn() => $this->whereAccountLabel('LIKE', '4191%'),
					fn() => $this->whereAccountLabel('LIKE', '44587%'),
					fn() => $this
						->whereAccountLabel('LIKE', '7%')
						->whereType(\journal\Operation::DEBIT),
				)
				->getCollection();

			foreach($cOperation as $eOperation) {
				$eOperationReversed = clone $eOperation;
				unset($eOperationReversed['id']);
				$eOperationReversed['type'] = ($eOperation['type'] === \journal\Operation::CREDIT) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT;
				\journal\Operation::model()->insert($eOperationReversed);
				\journal\Operation::model()->delete($eOperation);
			}

			$this->assertEquals([], FecLib::getTakeoverWriters($cPayment, $eInvoiceFinal), $label.' : l\'annulation n\'est pas une reprise');

		});

	}

	/**
	 * L'écriture qui crédite le 4191 et débite un produit reprend l'avoir d'un acompte : elle n'est pas prise pour
	 * une avance, dont la suppression et la page de la facture dépendent.
	 */
	public function testTheTakeoverIsNotAnAdvance(): void {

		$this->eachDocument(function(string $label, bool $hasVat, bool $isElectronic) {

			$this->restart();
			$eSale = $this->createCredited($hasVat, $isElectronic, 10.00);
			$this->importMay();
			$eDocumentFinal = $this->createFinalOf($eSale, $isElectronic);
			$this->pay($eDocumentFinal, 29.56, $isElectronic);
			$this->import('2026-06-01');
			$this->assertWhole($hasVat, $label);

			$hashes = \journal\Operation::model()
				->whereAccountLabel('LIKE', '4191%')
				->whereType(\journal\Operation::CREDIT)
				->whereDate('>=', '2026-06-01')
				->getColumn('hash');

			$this->assertDiffer([], $hashes, $label.' : témoin, la finale crédite le 4191');
			$this->assertEquals([], FecLib::getAdvanceHashes($hashes), $label.' : aucune n\'est une avance');

		});

	}

	/**
	 * La finale de décembre réglée en janvier, importée pendant que 2026 est clos : le règlement écrit la reprise en 2027. 2026
	 * rouvert, sa clôture nomme cette finale, sans quoi il garde 27,47 de produit pour 18,31, et 10,00 au débit du 4191.
	 */
	public function testWrittenByThePaymentOfTheFollowingYear(): void {

		foreach([
			'trésorerie' => [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, \structure\Configuration::CASH, TRUE],
			'livre des recettes' => [\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::CASH, \structure\Configuration::CASH, TRUE],
		] as $label => $keeping) {
			foreach([' / papier' => FALSE, ' / électronique' => TRUE] as $form => $isElectronic) {

				$case = $label.$form;
				$this->keeping = $keeping;
				$this->restart();
				$eSale = $this->createCredited(TRUE, $isElectronic, 10.00);
				$this->importMay();
				$eDocumentFinal = $this->createFinalOf($eSale, $isElectronic, '2026-12-20');

				$this->setClock('2027-01-05 12:00:00');
				$this->pay($eDocumentFinal, 29.56, $isElectronic);
				$this->setStatus(\financialYear\FinancialYear::CLOSE);
				$this->import('2027-01-01');
				$this->setStatus(\financialYear\FinancialYear::OPEN);
				$this->assertEquals(self::balances(advance: -10.00, vatAdvance: 0.84, vat: 1.69, sold: 27.47), $this->getBalances(self::CLASSES, 2026), $case.' : témoin, 2026 sans la reprise');

				$carried = FecTakeoverLib::getCarriedAfter(\financialYear\FinancialYearLib::getByDate('2026-12-31'));
				$this->assertEquals([1, 0], [$carried['writable']->count(), $carried['frozen']->count()], $case.' : la clôture de 2026 nomme la finale');

			}
		}

	}

	/** Sans clôture ni réouverture : le cas ne mesure que ce que l'import et la clôture lisent du statut. */
	private function setStatus(string $status): void {

		\financialYear\FinancialYear::model()
			->whereStartDate('2026-01-01')
			->update(['status' => $status]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	private function eachDocument(\Closure $scenario): void {

		$this->eachKeeping(function(string $label, bool $hasVat) use($scenario) {
			foreach([' / papier' => FALSE, ' / électronique' => TRUE] as $form => $isElectronic) {
				$scenario($label.$form, $hasVat, $isElectronic);
			}
		});

	}

	/** La vente, son acompte de 30,00 au cahier, et l'avoir qui en rend tout ou partie, en mai. */
	private function createCredited(bool $hasVat, bool $isElectronic, float $credited, bool $isRefundInRegister = FALSE): \selling\Sale {

		$this->setClock('2026-05-10 12:00:00');
		$eSale = $this->createDepositSale($hasVat);
		$this->addDeposit($eSale, 30.00, TRUE, $credited, $isElectronic, $isRefundInRegister);

		return $eSale;

	}

	/** Un acompte au cahier ou en banque, et l'avoir qui le rend par chèque ou au cahier. */
	private function addDeposit(\selling\Sale $eSale, float $amount, bool $isInRegister, float $credited, bool $isElectronic, bool $isRefundInRegister = FALSE): void {

		$this->setClock('2026-05-10 12:00:00');
		$eInvoiceDeposit = $isInRegister ? $this->createDepositPaidInRegister($eSale, $amount) : $this->createDeposit($eSale, $amount, FALSE);

		if($isElectronic) {
			$this->transmit($eInvoiceDeposit);
		}

		if($credited === 0.00) {
			return;
		}

		$this->setClock('2026-05-20 12:00:00');
		$eInvoiceCredit = $isRefundInRegister ? $this->createCreditNoteBy($this->getMethod(), $eInvoiceDeposit, $credited) : $this->createCreditNote($eInvoiceDeposit, $credited);

		if($isElectronic) {
			$this->returnCreditNote($this->transmit($eInvoiceCredit));
		}

		if($isRefundInRegister) {
			$this->register($isElectronic ? \cash\Cash::INVOICING : \cash\Cash::SELL_INVOICE, $eInvoiceCredit['depositPayment']);
		}

	}

	private function createCreditNoteBy(\payment\Method $eMethod, \selling\Invoice $eInvoiceDeposit, float $amount): \selling\Invoice {

		$eInvoiceCredit = \selling\InvoiceLib::createDepositCreditNote(\selling\InvoiceLib::getById($eInvoiceDeposit['id']), new \payment\Payment([
			'method' => $eMethod,
			'paidAt' => \Clock::date(),
		]), \Clock::date(), amount: $amount);
		\selling\InvoiceLib::associateDocument(\selling\InvoiceLib::getById($eInvoiceCredit['id']));

		return $this->setInvoiceGenerated(\selling\InvoiceLib::getById($eInvoiceCredit['id']));

	}

	private function createFinalOf(\selling\Sale $eSale, bool $isElectronic, string $date = '2026-06-10'): \selling\Invoice|\invoicing\Invoicing {

		$this->setClock($date.' 12:00:00');

		return $isElectronic ? $this->createElectronicFinal($eSale) : $this->setInvoiceGenerated($this->createInvoice(\selling\SaleLib::getById($eSale['id'])));

	}

	private function pay(\selling\Invoice|\invoicing\Invoicing $eDocumentFinal, float $amount, bool $isElectronic, bool $isInRegister = FALSE): void {

		if($isElectronic) {
			$isInRegister ? $this->payFinalInRegister($eDocumentFinal, $amount) : $this->payFinal($eDocumentFinal, $amount);
			return;
		}

		$ePayment = $this->createPayment(\selling\InvoiceLib::getById($eDocumentFinal['id']), $amount, $isInRegister ? $this->getMethod() : $this->getMethodTransfer());

		if($isInRegister) {
			$this->register(\cash\Cash::SELL_INVOICE, $ePayment);
		} else {
			$this->reconcilePayment($eDocumentFinal, $ePayment, $amount);
		}

	}

	private function importMay(): void {
		$this->importCash();
		$this->import('2026-05-01');
	}

	/** Ce que chaque règlement de la finale crédite au 4191, du plus petit au plus grand : lui seul est nommé, s'il y en a un. */
	private function assertWriter(\selling\Invoice|\invoicing\Invoicing $eDocumentFinal, array $expected, string $label): void {

		$cPayment = FecTakeoverLib::getPayments($eDocumentFinal);
		$credits = [];

		foreach($cPayment as $ePayment) {
			$credits[$ePayment['id']] = round((float)\journal\Operation::model()
				->whereHash($ePayment['accountingHash'])
				->whereAccountLabel('LIKE', '4191%')
				->whereType(\journal\Operation::CREDIT)
				->getValue(new \Sql('SUM(amount)', 'float')), 2);
		}

		$amounts = array_values($credits);
		sort($amounts);
		$this->assertEquals($expected, $amounts, $label.' : témoin, ce que chaque règlement crédite au 4191');
		$this->assertEquals(array_keys(array_filter($credits)), FecLib::getTakeoverWriters($cPayment, $eDocumentFinal), $label.' : lui seul a écrit la reprise');

	}

	private function assertWhole(bool $hasVat, string $label): void {

		$this->assertEquals($this->getWhole($hasVat), $this->getBalances(self::CLASSES, 2026), $label.' : la vente entière, une fois');

		$operations = $this->countOperations();
		$this->import('2026-06-01');
		$this->importCash();
		$this->assertEquals($operations, $this->countOperations(), $label.' : un second import n\'écrit rien');

	}

}
?>
