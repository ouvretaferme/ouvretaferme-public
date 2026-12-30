<?php
namespace preaccounting;

/**
 * La taxe d'une finale qui a changé de taux après son acompte, quelle que soit la part que l'acompte a payée : le reste réglé
 * la porte, et la pièce de reprise quand plus rien ne reste à régler. La vente a 165,50 TTC à un seul taux à l'acompte, et
 * sa finale 105,50 à 5,5 % et 60,00 à 20 % : 100,00 et 50,00 de produit, 5,50 et 10,00 de taxe.
 *
 * De 20 % vers 5,5 %, l'acompte a facturé plus de taxe que la finale n'en a : il la garde, avec son produit, et le reste n'a
 * que sa part de la taxe de la finale (FecLib::isDepositVatKept()).
 *
 * Lancement : dev/test package=preaccounting file=TakeoverVatLeft
 */
class TakeoverVatLeftTest extends TakeoverFixtureTest {

	/** La vente à 5,5 % devient en partie à 20 %, puis la vente à 20 % devient en partie à 5,5 %. */
	private const array VAT_RATES = [5.5, 20.0];

	/** L'acompte solde la finale : la pièce porte tout le produit, et la taxe qui manque, taux par taux, si l'acompte en a moins. */
	public function testTheDepositCoversTheFinal(): void {

		// Au crédit : 8,63 de taxe à l'acompte à 5,5 %, 27,58 à 20 %
		$pieces = [
			'5.5' => ['advance' => -165.50, 'vatAdvance' => 8.63, 'vat 5.5' => -3.13, 'vat 20' => 10.00, 'sold 5.5' => 100.00, 'sold 20' => 50.00],
			'20' => ['advance' => -165.50, 'vatAdvance' => 27.58, 'sold 20' => 137.92],
		];
		$balances = ['5.5' => self::balances(vat: 15.50, sold: 150.00), '20' => self::balances(vat: 27.58, sold: 137.92)];

		$this->eachVatKeeping(function(string $label, bool $isAccrual) use($pieces, $balances) {
			foreach(self::VAT_RATES as $vatRate) {
				foreach([FALSE, TRUE] as $isElectronic) {

					$name = $label.' / de '.$vatRate.' %'.($isElectronic ? ', électronique' : ', papier');
					$this->restart();
					$this->playRateChanged(165.50, vatRate: $vatRate, isElectronic: $isElectronic);
					$this->assertNoWarning(fn() => $this->import('2026-12-01'), $name);

					$this->assertEquals($balances[(string)$vatRate], $this->getBalances(self::CLASSES), $name.' : la vente entière');

					// À l'engagement, la pièce de la finale porte la reprise
					if($isAccrual === FALSE) {
						$this->assertEquals($pieces[(string)$vatRate], $this->getPieceByRate(), $name.' : la pièce, taux par taux');
					}

				}
			}
		});

	}

	/** Le reste réglé porte la taxe qui manque, même quand il est plus petit qu'elle : la pièce n'en écrit pas. */
	public function testTheRestCarriesTheVat(): void {

		// De 20 % vers 5,5 % : la taxe de l'acompte, 16,66, 25,00 ou 27,50, et sur le reste, 65,50, 15,50 ou 0,50, la part de
		// 5,50 et de 10,00 qui lui revient
		$balances = [
			'5.5' => array_fill(0, 3, self::balances(vat: 15.50, sold: 150.00)),
			'20' => [self::balances(vat: 22.80, sold: 142.70), self::balances(vat: 26.46, sold: 139.04), self::balances(vat: 27.55, sold: 137.95)],
		];

		$this->eachVatKeeping(function(string $label, bool $isAccrual) use($balances) {
			foreach(self::VAT_RATES as $vatRate) {
				foreach([100.00, 150.00, 165.00] as $key => $deposit) {

					$name = $label.' / de '.$vatRate.' %, acompte de '.$deposit;
					$this->restart();
					$eDocumentFinal = $this->playRateChanged($deposit, vatRate: $vatRate);
					$this->import('2026-12-01');

					if($isAccrual === FALSE) {
						$this->assertEquals([], array_filter($this->getPieceByRate(), fn(string $key) => str_starts_with($key, 'vat '), ARRAY_FILTER_USE_KEY), $name.' : aucune taxe dans la pièce');
					}

					$this->payPaperFinal($eDocumentFinal, round(165.50 - $deposit, 2));
					$this->import('2026-12-01');

					$this->assertEquals($balances[(string)$vatRate][$key], $this->getBalances(self::CLASSES), $name.' : la vente entière');

				}
			}
		});

	}

	/**
	 * Le reste a été réglé et importé sur la vente, au taux d'avant : plus rien ne portera la taxe de la finale. De 20 % vers
	 * 5,5 %, l'acompte et le reste gardent chacun la leur.
	 */
	public function testTheRestWasPaidOnTheSale(): void {

		$this->eachVatKeeping(function(string $label) {
			foreach(self::VAT_RATES as $vatRate) {

				$name = $label.' / de '.$vatRate.' %';
				$this->restart();
				$this->playRateChanged(99.30, vatRate: $vatRate, paidOnSale: 66.20);
				$this->import('2026-12-01');

				$this->assertEquals(($vatRate === 20.0) ? self::balances(vat: 27.58, sold: 137.92) : self::balances(vat: 15.50, sold: 150.00), $this->getBalances(self::CLASSES), $name.' : la vente entière');

			}

			// La finale tout entière à 20 % : l'acompte et le règlement sont à un taux qu'elle n'a plus
			$this->restart();
			$this->playRateChanged(99.30, paidOnSale: 66.20, items: [[165.50, 20.0]]);
			$this->import('2026-12-01');

			$this->assertEquals(self::balances(vat: 27.58, sold: 137.92), $this->getBalances(self::CLASSES), $label.' / tout à 20 % : la vente entière');

			// Un petit acompte, et un règlement qui a déjà porté plus de taxe que toute la finale : la pièce n'en retire pas
			$this->restart();
			$this->playRateChanged(33.10, vatRate: 20.0, paidOnSale: 132.40, items: [[165.50, 5.5]]);
			$this->import('2026-12-01');

			$this->assertEquals(self::balances(vat: 27.58, sold: 137.92), $this->getBalances(self::CLASSES), $label.' / tout à 5,5 % : la taxe déjà portée reste');

		});

	}

	/**
	 * Le virement qui a réglé la vente a payé une autre facture avec elle, sous une seule pièce qui ne dit pas la part de
	 * chacune : la reprise n'y calcule aucune taxe, et l'acompte et le reste gardent la leur, 5,18 et 3,45.
	 */
	public function testTheTransferPaidAnotherDocument(): void {

		$this->eachVatKeeping(function(string $label) {

			$this->restart();
			$eDocumentFinal = $this->playRateChanged(99.30, paidOnSale: 66.20);

			$ePayment = $this->createPayment(\selling\SaleLib::getById($this->createSold(TRUE)['id']), 10.00, $this->getMethodTransfer());
			// Sans build() : un virement partagé s'importe depuis la banque, et le cas n'en demande que l'empreinte commune
			\payment\Payment::model()->update($ePayment, ['accountingHash' => current(array_filter(FecTakeoverLib::getPayments($eDocumentFinal)->getColumn('accountingHash')))]);

			$this->import('2026-12-01');

			$this->assertEquals(self::balances(vat: 8.63, sold: 156.87), $this->getBalances(self::CLASSES), $label.' : aucune taxe ajoutée');

		});

	}

	/**
	 * La vente passe tout entière de 20 % à 5,5 % après un acompte de 120,00, qui la solde, ou de 60,00 : l'acompte garde les
	 * 20,00 ou les 10,00 de taxe qu'il a facturés, son produit à 20 %, et les 60,00 du reste portent 3,13.
	 */
	public function testTheRateIsLowered(): void {

		$cases = [
			['deposit' => 120.00, 'rest' => 0.00, 'balances' => self::balances(vat: 20.00, sold: 100.00), 'piece' => ['advance' => -120.00, 'vatAdvance' => 20.00, 'sold 20' => 100.00]],
			['deposit' => 60.00, 'rest' => 60.00, 'balances' => self::balances(vat: 13.13, sold: 106.87), 'piece' => ['advance' => -60.00, 'vatAdvance' => 10.00, 'sold 20' => 50.00]],
		];

		$this->eachVatKeeping(function(string $label, bool $isAccrual) use($cases) {
			foreach($cases as ['deposit' => $deposit, 'rest' => $rest, 'balances' => $balances, 'piece' => $piece]) {
				foreach([FALSE, TRUE] as $isElectronic) {

					$name = $label.' / acompte de '.$deposit.($isElectronic ? ', électronique' : ', papier');
					$this->restart();
					$eDocumentFinal = $this->playRateChanged(165.50 * $deposit / 120.00, 120.00 / 165.50, vatRate: 20.0, isElectronic: $isElectronic, items: [[165.50, 5.5]]);

					$this->assertNoWarning(fn() => $this->import('2026-12-01'), $name);

					if($isAccrual === FALSE) {
						$this->assertEquals($piece, $this->getPieceByRate(), $name.' : la pièce, taux par taux');
					}

					if($rest > 0.0) {
						$isElectronic ? $this->payFinal($eDocumentFinal, $rest) : $this->payPaperFinal($eDocumentFinal, $rest);
						$this->import('2026-12-01');
					}

					$this->assertEquals($balances, $this->getBalances(self::CLASSES), $name.' : la vente entière');

				}
			}
		});

	}

	/**
	 * Une vente de 120,00, soldée par ses acomptes, passe tout entière à 20 %. Elle était à 5,5 %, avec un acompte à ce taux ou
	 * deux de 60,00 dont le second est déjà à 20 % ; ou pour moitié à 5,5 % et à 10 %, comme ses acomptes. La finale a 100,00
	 * de produit et 20,00 de taxe, et la pièce rend celle de chaque taux disparu.
	 */
	public function testTheRateOfTheDepositIsGone(): void {

		$cases = [
			'un acompte' => ['deposits' => [120.00], 'piece' => ['advance' => -120.00, 'vatAdvance' => 6.26, 'vat 5.5' => -6.26, 'vat 20' => 20.00, 'sold 20' => 100.00]],
			'deux acomptes' => ['deposits' => [60.00, 60.00], 'piece' => ['advance' => -120.00, 'vatAdvance' => 13.13, 'vat 5.5' => -3.13, 'vat 20' => 10.00, 'sold 20' => 100.00]],
			'un acompte à deux taux' => ['deposits' => [120.00], 'items' => [[60.00, 5.5], [60.00, 10.0]], 'piece' => ['advance' => -120.00, 'vatAdvance' => 8.58, 'vat 5.5' => -3.13, 'vat 10' => -5.45, 'vat 20' => 20.00, 'sold 20' => 100.00]],
			'deux acomptes à deux taux' => ['deposits' => [60.00, 60.00], 'items' => [[60.00, 5.5], [60.00, 10.0]], 'piece' => ['advance' => -120.00, 'vatAdvance' => 8.58, 'vat 5.5' => -3.13, 'vat 10' => -5.45, 'vat 20' => 20.00, 'sold 20' => 100.00]],
		];

		$this->eachVatKeeping(function(string $label, bool $isAccrual) use($cases) {
			foreach($cases as $case => $played) {
				foreach([FALSE, TRUE] as $isElectronic) {

					$name = $label.' / '.$case.($isElectronic ? ', électronique' : ', papier');
					$this->restart();
					$this->playRateGone($played['deposits'], $isElectronic, $played['items'] ?? [[120.00, 5.5]], isGoneBetween: isset($played['items']) === FALSE);
					$this->assertNoWarning(fn() => $this->import('2026-12-01'), $name);

					$this->assertEquals(self::balances(vat: 20.00, sold: 100.00), $this->getBalances(self::CLASSES), $name.' : la vente entière');

					if($isAccrual === FALSE) {
						$this->assertEquals($played['piece'], $this->getPieceByRate(), $name.' : la pièce, taux par taux');
					}

				}
			}
		});

	}

	/**
	 * Il reste à payer sur une finale dont l'acompte était à un taux qu'elle n'a plus : la pièce n'ajoute rien, et le
	 * règlement porte la taxe qu'il portait avant le lot.
	 */
	public function testTheRestAfterADroppedRate(): void {

		$this->eachVatKeeping(function(string $label, bool $isAccrual) {

			$this->restart();
			$eDocumentFinal = $this->playRateGone([60.00], FALSE);
			$this->import('2026-12-01');

			if($isAccrual === FALSE) {
				$this->assertEquals(['advance' => -60.00, 'vatAdvance' => 3.13, 'sold 20' => 56.87], $this->getPieceByRate(), $label.' : aucune taxe dans la pièce');
			}

			$this->payPaperFinal($eDocumentFinal, 60.00);
			$this->import('2026-12-01');

			$this->assertEquals(self::balances(vat: 23.13, sold: 96.87), $this->getBalances(self::CLASSES), $label.' : témoin, ce que le reste porte sans ce lot');

		});

	}

	/**
	 * La vente baisse de moitié après son acompte : la structure rembourse 82,75 à son client, et le remboursement porte la
	 * taxe à rendre, comme il le faisait quand aucune pièce ne reprenait encore ses acomptes. Aucune règle de droit n'établit
	 * ce résultat. La vente finale est de 75,00 et sa taxe de 7,75 une fois le client remboursé, et la structure garde
	 * jusque-là la vente de l'acompte.
	 */
	public function testTheFinalIsLowerThanItsDeposit(): void {

		$this->eachVatKeeping(function(string $label, bool $isAccrual) {
			foreach([FALSE, TRUE] as $isElectronic) {

				$name = $label.($isElectronic ? ', électronique' : ', papier');
				$this->restart();
				$this->setClock('2026-05-10 12:00:00');
				$eSale = $this->createSold(TRUE);
				$this->createDeposit($eSale, 165.50, $isElectronic);
				$this->import('2026-05-01');

				$this->setClock('2026-12-20 12:00:00');
				$cItemBefore = \selling\Item::model()->select(\selling\Item::getSelection())->whereSale($eSale)->getCollection();
				$this->createItems(\selling\SaleLib::getById($eSale['id']), [[52.75, 5.5], [30.00, 20.0]]);

				foreach($cItemBefore as $eItem) {
					\selling\ItemLib::delete($eItem);
				}

				$eDocumentFinal = $this->createFinal($eSale, $isElectronic);
				$this->assertEquals(-82.75, round((float)$eDocumentFinal['netPriceIncludingVat'], 2), $name.' : témoin, un net à rembourser');

				$this->import('2026-12-01');
				$this->assertEquals($isAccrual ? 75.00 : 150.00, $this->getBalances(self::CLASSES)['sold'], $name.' : avant le remboursement');

				$isElectronic ? $this->refundInvoicing($eDocumentFinal, 82.75) : $this->reconcilePayment($eDocumentFinal, $this->createPayment(\selling\InvoiceLib::getById($eDocumentFinal['id']), -82.75, $this->getMethodTransfer()), -82.75);
				$this->import('2026-12-01');

				$this->assertEquals(self::balances(vat: 7.75, sold: 75.00), $this->getBalances(self::CLASSES), $name.' : une fois remboursée');

			}
		});

	}

	/**
	 * La finale est plus basse que son acompte et répartie autrement entre les taux : 10,55 à 5,5 % et 48,00 à 20 %, soit 50,00 et
	 * 8,55. L'acompte de 165,50 portait plus de taxe qu'elle, 15,50, et celui de 120,00 tout à 5,5 % en portait moins, 6,26. La
	 * structure rend la différence à son client, et le remboursement porte la taxe : la pièce n'en prend pas.
	 */
	public function testTheFinalIsLowerWithAnotherSplit(): void {

		$cases = [
			'acompte aux deux taux' => [[[105.50, 5.5], [60.00, 20.0]], 165.50, 106.95],
			'acompte à 5,5 %' => [[[120.00, 5.5]], 120.00, 61.45],
		];

		$this->eachVatKeeping(function(string $label, bool $isAccrual) use($cases) {
			foreach($cases as $case => [$items, $deposit, $refund]) {
				foreach([FALSE, TRUE] as $isElectronic) {

					$name = $label.' / '.$case.($isElectronic ? ', électronique' : ', papier');
					$this->restart();
					$this->setClock('2026-05-10 12:00:00');
					$eSale = $this->createSaleWithItems($items, ['hasVat' => TRUE], withPayment: FALSE);
					$this->createDeposit($eSale, $deposit, $isElectronic);
					$this->import('2026-05-01');

					$this->setClock('2026-12-20 12:00:00');
					$this->replaceItems($eSale, [[10.55, 5.5], [48.00, 20.0]]);
					$eDocumentFinal = $this->createFinal($eSale, $isElectronic);
					$this->assertEquals(-$refund, round((float)$eDocumentFinal['netPriceIncludingVat'], 2), $name.' : témoin, un net à rembourser');
					$this->import('2026-12-01');

					$isElectronic ? $this->refundInvoicing($eDocumentFinal, $refund) : $this->reconcilePayment($eDocumentFinal, $this->createPayment(\selling\InvoiceLib::getById($eDocumentFinal['id']), -$refund, $this->getMethodTransfer()), -$refund);
					$this->import('2026-12-01');

					$this->assertEquals(self::balances(vat: 8.55, sold: 50.00), $this->getBalances(self::CLASSES), $name.' : une fois remboursée');

				}
			}
		});

	}

	/**
	 * Deux acomptes soldent la finale, et la plateforme n'a encore rendu que le second : la finale ne cite que lui. Le premier se
	 * lit par sa facture de vente, et la pièce les reprend tous les deux.
	 */
	public function testADepositHasNotReturned(): void {

		$this->eachVatKeeping(function(string $label, bool $isAccrual) {

			$this->restart();
			$eInvoicingFinal = $this->play(TRUE, [TRUE, TRUE], TRUE, [132.40, 33.10]);
			// Sans build() : la synchronisation écrit cette liste, où un acompte n'entre qu'à son retour
			\invoicing\Invoicing::model()->update($eInvoicingFinal, ['deposits' => array_slice($eInvoicingFinal['deposits'], -1)]);

			$this->import('2026-12-01');

			$this->assertEquals(self::balances(vat: 15.50, sold: 150.00), $this->getBalances(self::CLASSES), $label.' : la vente entière');

			if($isAccrual === FALSE) {
				$this->assertEquals(['advance' => -165.50, 'vatAdvance' => 15.50, 'sold 5.5' => 100.00, 'sold 20' => 50.00], $this->getPieceByRate(), $label.' : aucune taxe dans la pièce');
			}

		});

	}

	/**
	 * Un acompte de 99,30 facturé en trésorerie n'est pas payé quand la finale entre à l'engagement, en janvier : la pièce reprend
	 * l'autre, 60,00 de produit, et laisse les 9,30 de taxe au règlement qui viendra.
	 */
	public function testADepositIsUnpaid(): void {

		foreach([\structure\Configuration::DEBIT, \structure\Configuration::CASH] as $vatChargeability) {

			$this->keeping = [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, $vatChargeability, TRUE];
			$this->restart();

			// Sans build() : le décor pose la tenue de l'exercice suivant
			\financialYear\FinancialYear::model()->whereStartDate('2027-01-01')->update(['accountingType' => \financialYear\FinancialYear::ACCRUAL]);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$this->setClock('2026-05-10 12:00:00');
			$eSale = $this->createSold(TRUE);
			$this->createDeposit($eSale, 66.20, FALSE);

			$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 99.30, $this->getMethodTransfer());
			$this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePayment));
			// Sans build() : aucun écran ne facture un acompte sans son règlement, et la base en a
			\payment\Payment::model()->update($ePayment, ['status' => \payment\Payment::NOT_PAID]);
			$this->import('2026-05-01');

			$this->setClock('2027-01-15 12:00:00');
			$eInvoiceFinal = $this->setInvoiceGenerated($this->createInvoice(\selling\SaleLib::getById($eSale['id'])));
			$this->assertEquals(0.0, round((float)$eInvoiceFinal['netPriceIncludingVat'], 2), $vatChargeability.' : témoin, la finale déduit aussi l\'acompte impayé');
			$this->import('2027-01-01');

			$this->assertEquals(self::balances(vat: 6.20, sold: 60.00), $this->getBalances(self::CLASSES), $vatChargeability.' : l\'acompte payé, avec sa taxe');

		}

	}

	/**
	 * Un acompte de 99,30 n'est payé que de 33,10 : la pièce reprend ce qui est payé, 90,00 de produit avec l'autre acompte, et
	 * laisse les 6,20 de taxe du reste au règlement qui viendra.
	 */
	public function testADepositIsPaidInPart(): void {

		$this->keeping = [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, \structure\Configuration::CASH, TRUE];
		$this->restart();

		$this->setClock('2026-05-10 12:00:00');
		$eSale = $this->createSold(TRUE);
		$this->createDeposit($eSale, 66.20, TRUE);
		$this->createDeposit($eSale, 99.30, TRUE);

		$eCashflow = \bank\Cashflow::model()->select(['id'])->sort(['id' => SORT_DESC])->get();
		// Sans build() : l'acompte se facture au montant de son règlement, que le décor réduit ensuite à ce qui est payé
		\payment\Payment::model()->whereStructure($this->structure())->whereCashflow($eCashflow)->update(['amountIncludingVat' => 33.10]);
		\bank\Cashflow::model()->update($eCashflow, ['amount' => 33.10]);
		$this->import('2026-05-01');

		$this->createFinal($eSale, TRUE);
		$this->import('2026-12-01');

		$this->assertEquals(self::balances(vat: 9.30, sold: 90.00), $this->getBalances(self::CLASSES), 'ce qui est payé, avec sa taxe');

	}

	/**
	 * Ce que la pièce de reprise crédite sous chaque compte, le produit et la taxe collectée par taux. La taxe se lit au taux
	 * de l'écriture qu'elle suit, ou au sien quand elle n'en suit aucune, comme dans la déclaration.
	 *
	 * @return array<string, float>
	 */
	private function getPieceByRate(): array {

		$amounts = [];

		foreach(\journal\Operation::model()
			->select(['accountLabel', 'type', 'amount', 'vatRate', 'operation' => ['vatRate']])
			->whereId('>', $this->operationLast)
			->whereDocument('LIKE', '%'.FecTakeoverLib::DOCUMENT_SUFFIX)
			->getCollection() as $eOperation) {

			foreach(self::CLASSES as $name => $class) {
				if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], (string)$class)) {

					$key = match($name) {
						'vat' => $name.' '.(float)($eOperation['operation']->empty() ? $eOperation['vatRate'] : $eOperation['operation']['vatRate']),
						'sold' => $name.' '.(float)$eOperation['vatRate'],
						default => $name
					};

					$amounts[$key] = round(($amounts[$key] ?? 0.0) + (($eOperation['type'] === \journal\Operation::CREDIT) ? 1 : -1) * $eOperation['amount'], 2);

				}
			}

		}

		return array_replace(array_intersect_key(['advance' => 0.0, 'vatAdvance' => 0.0, 'vat 5.5' => 0.0, 'vat 10' => 0.0, 'vat 20' => 0.0, 'sold 5.5' => 0.0, 'sold 20' => 0.0], $amounts), $amounts);

	}

}
?>
