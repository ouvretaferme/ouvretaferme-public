<?php
namespace preaccounting;

/**
 * La taxe d'une finale qui a changé de taux après son acompte s'écrit une seule fois, que la finale ou son règlement entre le
 * premier en comptabilité, et quand la structure supprime les écritures de l'un puis les importe de nouveau. La vente a
 * 165,50 TTC à 5,5 % à l'acompte, et sa finale 105,50 à 5,5 % et 60,00 à 20 % : 150,00 de produit et 15,50 de taxe.
 *
 * Lancement : dev/test package=preaccounting file=TakeoverCancelled
 */
class TakeoverCancelledTest extends TakeoverFixtureTest {

	private const array BANK = ['banque', FALSE];
	private const array BANK_ELECTRONIC = ['banque, finale électronique', TRUE];

	/** Le reste de 0,50 est payé en janvier par virement rapproché. */
	public function testTheRestIsPaidByTransfer(): void {

		foreach([self::BANK, self::BANK_ELECTRONIC] as [$name, $isElectronic]) {
			$this->checkOrders($name, $isElectronic, function(\selling\Invoice|\invoicing\Invoicing $eDocumentFinal) use($isElectronic) {
				$isElectronic ? $this->payFinal($eDocumentFinal, 0.50) : $this->payPaperFinal($eDocumentFinal, 0.50);
			});
		}

	}

	/** Le reste de 0,50 est payé en janvier par la cagnotte, que la structure tient au 419. */
	public function testTheRestIsPaidByWallet(): void {

		$this->checkOrders('cagnotte', FALSE, function(\selling\Invoice $eDocumentFinal) {

			$eInvoice = \selling\InvoiceLib::getById($eDocumentFinal['id']);
			\payment\WalletLib::enable(\selling\CustomerLib::getById($eInvoice['customer']['id']), 500.00);
			$eInvoice['customer'] = \selling\CustomerLib::getById($eInvoice['customer']['id']);
			$this->createPayment($eInvoice, 0.50, $this->getMethodWallet());

		});

	}

	/**
	 * Le reste payé par carte en ligne n'entre qu'avec le virement qui le verse. La reprise ne l'attend pas : hors engagement,
	 * sa pièce porte l'acompte, 156,40 et 8,60 de taxe, et le reste réglé en déduit 6,40 et ajoute 6,90.
	 */
	public function testTheRestIsPaidOnline(): void {

		$this->eachVatKeeping(function(string $label, bool $isAccrual) {

			$this->restart();
			$eDocumentFinal = $this->playRateChanged(165.00);
			$this->setClock('2027-01-05 12:00:00');
			$ePayment = $this->createPayment(\selling\InvoiceLib::getById($eDocumentFinal['id']), 0.50, $this->getMethodTransfer());

			$this->import('2026-12-01');
			$this->import('2027-01-01');

			if($isAccrual === FALSE) {
				$this->assertEquals(self::balances(vat: 8.60, sold: 156.40), $this->getBalances(self::CLASSES), $label.' : la reprise, sans attendre le virement');
			}

			$this->reconcilePayment($eDocumentFinal, $ePayment, 0.50);
			$this->import('2027-01-01');

			$this->assertEquals(self::balances(vat: 15.50, sold: 150.00), $this->getBalances(self::CLASSES), $label.' : la finale entière, une fois versée');

		});

	}

	/**
	 * Le reste payé par carte en ligne en décembre n'entre qu'avec le virement qui le verse, en janvier : la reprise ne l'attend pas.
	 * Hors engagement, sa pièce porte l'acompte en décembre, 156,40 et 8,60 de taxe.
	 */
	public function testTheRestIsPaidOnlineInDecember(): void {

		$this->eachVatKeeping(function(string $label, bool $isAccrual) {

			$this->restart();
			$eDocumentFinal = $this->playRateChanged(165.00);
			$this->setClock('2026-12-21 12:00:00');
			$ePayment = $this->createPayment(\selling\InvoiceLib::getById($eDocumentFinal['id']), 0.50, $this->getMethodTransfer());

			$this->import('2026-12-01');

			if($isAccrual === FALSE) {
				$this->assertEquals(self::balances(vat: 8.60, sold: 156.40), $this->getBalances(self::CLASSES), $label.' : la reprise, sans attendre le virement');
			}

			$this->setClock('2027-01-05 12:00:00');
			$this->reconcilePayment($eDocumentFinal, $ePayment, 0.50);
			$this->import('2027-01-01');

			$this->assertEquals(self::balances(vat: 15.50, sold: 150.00), $this->getBalances(self::CLASSES), $label.' : la finale entière, une fois versée');

		});

	}

	/**
	 * Le reste réglé et importé sur la vente, au taux d'avant : la pièce propre porte la taxe qu'il a laissée. Il ne se
	 * supprime pas avant elle, et la finale entre entière quand les deux sont importés de nouveau.
	 */
	public function testTheRestWasPaidOnTheSale(): void {

		$this->eachVatKeeping(function(string $label) {
			foreach([FALSE, TRUE] as $isElectronic) {

				$name = $label.($isElectronic ? ', électronique' : ', papier');
				$this->restart();
				$eDocumentFinal = $this->playRateChanged(99.30, paidOnSale: 66.20, isElectronic: $isElectronic);
				$this->import('2026-12-01');
				$this->assertEquals(self::balances(vat: 15.50, sold: 150.00), $this->getBalances(self::CLASSES), $name.' : la finale entière');

				$hashPayment = $this->getPaymentHash($eDocumentFinal);
				$hashPiece = $this->getDocumentHash(FecTakeoverLib::getDocument($eDocumentFinal));

				$this->assertRefused($hashPayment, $name.' : le règlement, avant la pièce');
				$this->assertEquals(self::balances(vat: 15.50, sold: 150.00), $this->getBalances(self::CLASSES), $name.' : le refus ne supprime rien');

				\journal\OperationLib::deleteByHash($hashPiece);
				$this->import('2026-12-01');
				$this->assertEquals(self::balances(vat: 15.50, sold: 150.00), $this->getBalances(self::CLASSES), $name.' : la pièce, importée de nouveau');

				\journal\OperationLib::deleteByHash($this->getDocumentHash(FecTakeoverLib::getDocument($eDocumentFinal)));
				\journal\OperationLib::deleteByHash($hashPayment);
				$this->import('2026-05-01');
				$this->import('2026-12-01');
				$this->assertEquals(self::balances(vat: 15.50, sold: 150.00), $this->getBalances(self::CLASSES), $name.' : la pièce puis le règlement, importés de nouveau');

			}
		});

	}

	/**
	 * Le refus arrive par chaque geste qui défait un groupe : la suppression de ses écritures, et celle ou la dissociation
	 * depuis l'opération bancaire. La pièce nommée se supprime par le même geste, et le règlement ensuite.
	 */
	public function testEachWayIsRefusedThenOpen(): void {

		$this->eachVatKeeping(function(string $label, bool $isAccrual) {
			// À l'engagement, une opération bancaire ne se dissocie pas
			foreach($isAccrual ? ['journal', 'delete'] : ['journal', 'delete', 'dissociate'] as $way) {

				$name = $label.' / '.$way;
				$this->restart();
				$eDocumentFinal = $this->playRateChanged(99.30, paidOnSale: 66.20);
				$this->import('2026-12-01');

				$hashPayment = $this->getPaymentHash($eDocumentFinal);

				$this->assertEquals(\FailAction::class.' journal\Operation::deleteTakeover', $this->remove($hashPayment, $way), $name.' : le règlement est refusé');
				$this->assertWhole($name.' : le refus ne supprime rien');

				$this->remove($this->getDocumentHash(FecTakeoverLib::getDocument($eDocumentFinal)), 'journal');
				$this->assertEquals(NULL, $this->getDocumentHash(FecTakeoverLib::getDocument($eDocumentFinal)), $name.' : la pièce se supprime');

				$this->remove($hashPayment, $way);
				$this->assertEquals([NULL], array_values(FecTakeoverLib::getPayments($eDocumentFinal)->makeArray(fn(\payment\Payment $ePayment) => $ePayment['accountingHash'])), $name.' : le règlement ensuite');

			}
		});

	}

	/**
	 * Janvier déclaré, le règlement de la finale ne peut plus être supprimé : la finale reste refusée, et le message dit de la
	 * corriger par une nouvelle écriture.
	 */
	public function testADeclaredPaymentKeepsTheFinal(): void {

		$this->eachVatKeeping(function(string $label, bool $isAccrual) {

			if($isAccrual) {

				$this->restart();
				$eDocumentFinal = $this->playRateChanged(165.00);
				$this->setClock('2027-01-05 12:00:00');
				$this->payPaperFinal($eDocumentFinal, 0.50);
				$this->import('2026-12-01');
				$this->import('2027-01-01');

				$hashFinal = $this->getDocumentHash($eDocumentFinal['number']);
				$hashPayment = $this->getPaymentHash($eDocumentFinal);
				$eDeclaration = $this->declare('2027-01-01', '2027-01-31');
				\journal\Operation::model()->whereHash($hashPayment)->update(['vatDeclaration' => $eDeclaration]);

				$refusal = FecTakeoverLib::getDeletionRefusal([$hashFinal]);

				$this->assertEquals(['reason' => 'final', 'documents' => [$eDocumentFinal['number']], 'payments' => 1], $refusal, $label.' : la finale est nommée');
				$this->assertTrue(str_contains(\journal\AlertUi::getError('Operation::deleteTakeover', [])(...$refusal), 'par une nouvelle écriture'), $label.' : l\'issue est dite');
				$this->assertRefused($hashFinal, $label);

			}

		});

	}

	/**
	 * La reprise d'une finale soldée est au journal : la facture ne s'annule pas avant elle, sans quoi celle qui la remplace
	 * reprendrait les mêmes acomptes une seconde fois. Les écritures de la reprise supprimées, elle s'annule, et la nouvelle
	 * facture entre une fois.
	 */
	public function testACanceledFinalIsReplaced(): void {

		$this->eachVatKeeping(function(string $label, bool $isAccrual) {
			if($isAccrual === FALSE) {

				$this->restart();
				$this->setClock('2026-05-10 12:00:00');
				$eSale = $this->createSold(TRUE);
				$this->createDeposit($eSale, 165.50, FALSE);
				$this->import('2026-05-01');
				$eDocumentFinal = $this->createFinal($eSale, FALSE);
				$this->import('2026-12-01');
				$this->assertWhole($label.' : la reprise');

				$this->assertEquals(['Invoice::status.takeover'], $this->cancel($eDocumentFinal), $label.' : la facture ne s\'annule pas');
				$this->assertEquals(\selling\Invoice::GENERATED, \selling\InvoiceLib::getById($eDocumentFinal['id'])['status'], $label.' : rien n\'a changé');
				$this->assertTrue(str_contains(\selling\AlertUi::getError('Invoice::status.takeover', [FecTakeoverLib::getDocument($eDocumentFinal)])(), FecTakeoverLib::getDocument($eDocumentFinal)), $label.' : le message nomme la pièce');

				\journal\OperationLib::deleteByHash($this->getDocumentHash(FecTakeoverLib::getDocument($eDocumentFinal)));
				$this->assertEquals([], $this->cancel($eDocumentFinal), $label.' : la facture s\'annule');

				$eDocumentFinalNew = $this->createFinal($eSale, FALSE);
				$this->import('2026-12-01');

				$this->assertEquals([FALSE, TRUE], [FecTakeoverLib::hasPiece($eDocumentFinal), FecTakeoverLib::hasPiece($eDocumentFinalNew)], $label.' : la nouvelle facture a la reprise');
				$this->assertWhole($label.' : la vente une seule fois');

			}
		});

	}

	/** L'import a lu ses finales, puis la facture est annulée ou refusée par la plateforme avant sa pièce : rien n'est écrit. */
	public function testAnImportReadsTheCancellation(): void {

		$this->keeping = [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, \structure\Configuration::CASH, TRUE];

		foreach(['papier' => FALSE, 'électronique' => TRUE] as $label => $isElectronic) {

			$this->restart();
			$this->setClock('2026-05-10 12:00:00');
			$eSale = $this->createSold(TRUE);
			$this->createDeposit($eSale, 165.50, FALSE);
			$this->import('2026-05-01');
			$eDocumentFinal = $this->createFinal($eSale, $isElectronic);

			$cDocumentFinal = FecTakeoverLib::getMissing('2026-12-01', '2026-12-31');
			$this->assertEquals([$eDocumentFinal['id']], $cDocumentFinal->getIds(), $label.' : témoin, l\'import a lu la finale');

			if($isElectronic) {
				// Sans build() : l'état vient de la plateforme
				\invoicing\Invoicing::model()->update($eDocumentFinal, ['pdpStatus' => \invoicing\InvoicingSetting::DEAD_STATUSES[0]]);
			} else {
				$this->assertEquals([], $this->cancel($eDocumentFinal), $label.' : témoin, la facture s\'annule');
			}

			$eStructure = $this->structure();
			$result = FecTakeoverLib::write($eStructure, $cDocumentFinal->first(), \financialYear\FinancialYearLib::getAll(), \payment\MethodLib::getByStructure($eStructure, NULL, FALSE));

			$this->assertEquals([NULL, FALSE], [$result, FecTakeoverLib::hasPiece($eDocumentFinal)], $label.' : aucune pièce');

		}

	}

	/** Une structure qui n'a pas la comptabilité annule sa facture sans que le journal, que sa base n'a pas, soit lu. */
	public function testAStructureWithoutAccountingCancels(): void {

		$this->keeping = [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, \structure\Configuration::CASH, TRUE];
		$this->restart();
		$this->setClock('2026-05-10 12:00:00');
		$eSale = $this->createSold(TRUE);
		$this->createDeposit($eSale, 165.50, FALSE);
		$eDocumentFinal = \selling\InvoiceLib::getById($this->createFinal($eSale, FALSE)['id']);

		$conf = $eDocumentFinal['structure']->conf(\structure\Feature::class);
		$hasAccounting = $conf['hasAccounting'];
		$read = function() use($eDocumentFinal): array {

			$queries = \Database::capture(function() use($eDocumentFinal, &$isAccepted) {
				$isAccepted = FecTakeoverLib::checkCancel($eDocumentFinal);
			});

			return [$isAccepted, array_any($queries, fn(string $query) => str_contains($query, 'journalOperation'))];

		};

		try {

			$conf['hasAccounting'] = TRUE;
			$this->assertEquals([TRUE, TRUE], $read(), 'témoin : avec la comptabilité, le journal est lu');

			$conf['hasAccounting'] = FALSE;
			$this->assertEquals([TRUE, FALSE], $read(), 'sans la comptabilité, il ne l\'est pas');

		} finally {
			$conf['hasAccounting'] = $hasAccounting;
		}

	}

	/** L'annulation depuis la facture, et ce qu'elle refuse. */
	private function cancel(\selling\Invoice $eDocumentFinal): array {

		$fw = new \FailWatch();

		\selling\InvoiceLib::updateStatus(\selling\InvoiceLib::getById($eDocumentFinal['id']), \selling\Invoice::CANCELED);

		return array_column($fw->get(), 1);

	}

	/** Une vente à deux taux réglée au cahier y a deux lignes, chacune avec ses écritures : aucune ne se supprime avant la pièce. */
	public function testEachLineOfARegisterPayment(): void {

		$this->eachVatKeeping(function(string $label, bool $isAccrual) {

			if($isAccrual) {

				$this->restart();
				$this->setClock('2026-05-10 12:00:00');
				$eSale = $this->createSold(TRUE);
				$this->createDeposit($eSale, 66.20, FALSE);
				$this->import('2026-05-01');

				$this->setClock('2026-12-10 12:00:00');
				$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 99.30, $this->getMethod());
				$this->register(\cash\Cash::SELL_SALE, $ePayment);
				ImportLib::do($this->getStructureAccounting(), 'cash', '2026-12-01', \cash\RegisterLib::getById($this->getRegister()['id']), \invoicing\Invoicing::OUT);

				$eDocumentFinal = $this->createFinal($eSale, FALSE);
				$this->import('2026-12-01');
				$this->assertTrue(FecTakeoverLib::hasPiece($eDocumentFinal), $label.' : témoin, la pièce est écrite');

				$hashes = \cash\Cash::model()->wherePayment($ePayment)->whereAccountingHash('!=', NULL)->getColumn('accountingHash');
				$this->assertEquals(2, count(array_unique($hashes)), $label.' : témoin, deux lignes');

				foreach($hashes as $position => $hash) {
					$this->assertRefused($hash, $label.' : la ligne '.($position + 1));
				}

			}

		});

	}

	/**
	 * D'anciens imports en trésorerie ont laissé à la facture l'empreinte de son premier règlement : ce n'est pas une pièce de
	 * la finale, et ce règlement se supprime même quand un second est importé.
	 */
	public function testTheInvoiceHoldsTheHashOfItsPayment(): void {

		$this->eachVatKeeping(function(string $label, bool $isAccrual) {

			if($isAccrual === FALSE) {

				$this->restart();
				$eDocumentFinal = $this->playRateChanged(100.00);
				$this->payPaperFinal($eDocumentFinal, 40.00);
				$this->payPaperFinal($eDocumentFinal, 25.50);
				$this->import('2026-12-01');

				$hash = $this->getPaymentHash($eDocumentFinal);

				// Sans build() : aucun geste d'aujourd'hui ne pose cette empreinte
				\selling\Invoice::model()->update($eDocumentFinal, ['accountingHash' => $hash]);

				\journal\OperationLib::deleteByHash($hash);
				$this->import('2026-12-01');

				$this->assertWhole($label.' : le premier règlement, importé de nouveau');

			}

		});

	}

	/** La finale de décembre et son règlement de janvier, dans les deux ordres d'import, puis chacun supprimé et importé de nouveau. */
	private function checkOrders(string $name, bool $isElectronic, \Closure $pay): void {

		$this->eachVatKeeping(function(string $label, bool $isAccrual) use($name, $isElectronic, $pay) {
			foreach([['2026-12-01', '2027-01-01'], ['2027-01-01', '2026-12-01']] as $months) {

				$case = $label.' / '.$name.', '.($months[0] === '2026-12-01' ? 'la finale puis le règlement' : 'le règlement puis la finale');
				$this->restart();
				$this->setWalletCustomerAccountNumber('419');
				$eDocumentFinal = $this->playRateChanged(165.00, isElectronic: $isElectronic);
				$this->setClock('2027-01-05 12:00:00');
				$pay($eDocumentFinal);

				$import = function() use($months) {
					// Une seconde fois : à l'engagement, un règlement attend sa finale
					foreach([...$months, ...$months] as $month) {
						$this->import($month);
						$this->import($month, 'wallet');
					}
				};

				$import();
				$this->assertYears($case, $isAccrual);

				if($isAccrual) {
					$this->assertRefused($this->getDocumentHash($eDocumentFinal['number']), $case.' : la finale, avant le règlement');
				}

				\journal\OperationLib::deleteByHash($this->getPaymentHash($eDocumentFinal));
				$import();
				$this->assertYears($case.', règlement importé de nouveau', $isAccrual);

				if($isAccrual) {
					$hashFinal = $this->getDocumentHash($eDocumentFinal['number']);
					\journal\OperationLib::deleteByHash($this->getPaymentHash($eDocumentFinal));
					\journal\OperationLib::deleteByHash($hashFinal);
				} else {
					$hashPiece = $this->getDocumentHash(FecTakeoverLib::getDocument($eDocumentFinal));
					\journal\OperationLib::deleteByHash($hashPiece ?? $this->getPaymentHash($eDocumentFinal));
				}

				$import();
				$this->assertYears($case.', finale importée de nouveau', $isAccrual);

			}
		});

	}

	/**
	 * La vente entière, et chaque année à part : hors engagement, 2026 a l'acompte, et 2027 le reste avec la taxe qui manque.
	 * À la clôture d'une trésorerie, la créance du reste ramène 2026 à 150,00 (ClosingTakeover).
	 */
	private function assertYears(string $label, bool $isAccrual): void {

		$this->assertWhole($label);

		$sold = ['sold' => self::CLASSES['sold']];

		$this->assertEquals(
			$isAccrual ? [150.00, 0.0] : [156.40, -6.40],
			[$this->getBalances($sold, 2026)['sold'], $this->getBalances($sold, 2027)['sold']],
			$label.' : le produit de chaque année'
		);

	}

	/** La cagnotte se débite au 419, hors des avances du 4191. */
	private function assertWhole(string $label): void {
		$this->assertEquals(self::balances(vat: 15.50, sold: 150.00), $this->getBalances(self::CLASSES), $label);
	}

	private function assertRefused(string $hash, string $label): void {

		$fails = [];

		try {
			\journal\OperationLib::deleteByHash($hash);
		} catch(\FailAction $e) {
			$fails = array_column(new \ReflectionProperty(\FailAction::class, 'fail')->getValue($e)->get(), 1);
		}

		$this->assertEquals(['Operation::deleteTakeover'], $fails, $label.' : la suppression est refusée');

	}

	/** Le geste de la structure sur un groupe d'écritures, et l'action que rend sa page. */
	private function remove(string $hash, string $way): string {

		if($way === 'journal') {
			return $this->executePageAction('journal/operation:doDelete', ['id' => \journal\OperationLib::getByHash($hash)->first()['id']], eUser: \user\ConnectionLib::getOnline());
		}

		// Un rapprochement importé garde l'empreinte, et l'opération bancaire renvoie aux écritures. D'anciens ne l'ont pas
		\bank\Reconciliation::model()->whereAccountingHash($hash)->update(['accountingHash' => NULL]);

		$eCashflow = \journal\OperationCashflow::model()->select(['cashflow' => ['id']])->whereHash($hash)->get()['cashflow'];

		return $this->executePageAction('bank/cashflow:doDeallocate', ['id' => $eCashflow['id'], 'action' => $way], eUser: \user\ConnectionLib::getOnline());

	}

	private function getPaymentHash(\selling\Invoice|\invoicing\Invoicing $eDocumentFinal): string {
		return FecTakeoverLib::getPayments($eDocumentFinal)->first()['accountingHash'];
	}

	private function getDocumentHash(string $document): ?string {

		return \journal\Operation::model()
			->select(['hash'])
			->whereId('>', $this->operationLast)
			->whereDocument($document)
			->sort(['id' => SORT_ASC])
			->get()['hash'] ?? NULL;

	}

}
?>
