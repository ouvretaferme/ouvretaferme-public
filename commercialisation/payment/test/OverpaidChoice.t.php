<?php
namespace payment;

/**
 * Ce que la structure fait de ce qu'une vente a reçu au-delà du dû (`OverpaidLib`) : un pourboire, un versement dans la
 * cagnotte du client, une somme à rendre ou l'écart automatique, et ce que chaque choix écrit en comptabilité dans les
 * quatre régimes et en comptabilité complète de trésorerie.
 *
 * Le cas de référence : une vente de 30,00 TTC, à 5,5 % pour une structure redevable de la TVA, réglée 32,70 par
 * chèque. Le pourboire de 2,70 se répartit entre les taux de la vente au prorata de leurs montants hors taxes
 * (`OverpaidLib::getTipByVat()`), soit 2,56 HT et 0,14 de TVA à 5,5 %.
 *
 * Lancement : dev/test package=payment file=OverpaidChoice
 */
class OverpaidChoiceTest extends \preaccounting\FecFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F2;

	private const PRICE = 30.00;
	private const PAID = 32.70;
	private const OVERPAID = 2.70;

	/**
	 * Chaque choix dans chaque tenue : la pièce du règlement écrit le pourboire en produit et en TVA (aucune taxe en
	 * franchise), la cagnotte sur son compte, la somme à rendre au 419 en trésorerie, et l'écart en 758 ; à
	 * l'engagement la somme à rendre reste au crédit du client.
	 */
	public function testAllocationAcrossTenues(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		foreach([\selling\Sale::TIP, \selling\Sale::WALLET, \selling\Sale::REFUND, \selling\Sale::GAP] as $allocation) {

			$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) use($allocation) {

				$label = $allocation.' ('.$tenue.')';

				// À l'engagement la vente ne s'écrit pas, sa facture si : le choix se fait sur la facture
				if($isAccrual) {
					[$eDocument, $ePayment] = $this->createOverpaidInvoice($hasVat);
				} else {
					[$eDocument, $ePayment] = $this->createOverpaidSale($hasVat);
				}

				OverpaidLib::update($eDocument, $allocation);

				$eDocument = $eDocument->model()
					->select('overpaidAllocation', 'overpaidAllocationAmount')
					->whereId($eDocument)
					->get();

				$this->assertEquals($allocation, $eDocument['overpaidAllocation'], $label.' : le choix est écrit');
				$this->assertEquals(self::OVERPAID, $eDocument['overpaidAllocationAmount'], $label.' : il couvre le trop-perçu');

				$piece = $this->importPayment($ePayment, $label, $isAccrual ? 'invoice' : 'sale');

				if($piece === NULL) {
					return;
				}

				$saleExcluding = $hasVat ? 28.44 : self::PRICE;
				$saleVat = $hasVat ? 1.56 : 0.0;
				$tipExcluding = $hasVat ? 2.56 : self::OVERPAID;
				$tipVat = $hasVat ? 0.14 : 0.0;

				$product = $this->sumFromClass($piece, (string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS);
				$vat = $this->sumFromClass($piece, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT);
				$gap = $this->sumFromClass($piece, \account\AccountSetting::PRODUCT_OTHER_CLASS);
				$refund = $this->sumFromClass($piece, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEPOSIT_CLASS);
				$wallet = $this->sumFromClass($piece, '4191');

				if($hasVat === FALSE) {
					$this->assertEquals(0.0, $vat, $label.' : aucune ligne de TVA sans TVA');
				}

				// À l'engagement la vente a écrit son produit dans sa propre pièce : celle du règlement ne porte que ce que
				// le choix y ajoute
				$saleExcludingInPiece = $isAccrual ? 0.0 : $saleExcluding;
				$saleVatInPiece = $isAccrual ? 0.0 : $saleVat;

				switch($allocation) {

					case \selling\Sale::TIP :
						$this->assertEquals(-round($saleExcludingInPiece + $tipExcluding, 2), $product, $label.' : le pourboire est un produit, hors taxes');
						// À l'engagement la pièce du règlement porte aussi la bascule de la TVA de la vente, exigible à
						// l'encaissement, du 4458 au 44571 : sans elle, le 44571 ne garde que le pourboire
						$this->assertEquals(-round($saleVatInPiece + $tipVat, 2), $isAccrual ? round($vat + $this->sumFromClass($piece, '4458'), 2) : $vat, $label.' : la TVA du pourboire, au taux de la vente');
						$this->assertEquals(0.0, $gap, $label.' : aucun écart');
						break;

					case \selling\Sale::WALLET :
						$this->assertEquals(-$saleExcludingInPiece, $product, $label.' : le produit est le prix de la vente');
						$this->assertEquals(-self::OVERPAID, $wallet, $label.' : le trop-perçu est versé sur le compte de la cagnotte');
						$this->assertEquals(0.0, $gap, $label.' : aucun écart');
						break;

					case \selling\Sale::REFUND :
						$this->assertEquals(-$saleExcludingInPiece, $product, $label.' : le produit est le prix de la vente');
						$this->assertEquals(0.0, $gap, $label.' : aucun écart');
						if($isAccrual) {
							$this->assertEquals(0.0, $refund, $label.' : à l\'engagement le client garde le trop-perçu au crédit');
							$this->assertEquals(-self::PAID, $this->sumFromClass($piece, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS), $label.' : le client est crédité de tout le règlement');
						} else {
							$this->assertEquals(-self::OVERPAID, $refund, $label.' : la somme à rendre est une dette au 419');
						}
						break;

					case \selling\Sale::GAP :
						$this->assertEquals(-$saleExcludingInPiece, $product, $label.' : le produit est le prix de la vente');
						$this->assertEquals(-self::OVERPAID, $gap, $label.' : l\'écart automatique en 758');
						break;

				}

			});

		}

	}

	/** La TVA du pourboire entre dans la taxe collectée de la période, rattachée au produit qui la porte. */
	public function testTipVatIsDeclared(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS);
		$this->setHasVat(TRUE);

		$taxBefore = $this->getCollectedTax();

		[$eSale, $ePayment] = $this->createOverpaidSale(TRUE);

		OverpaidLib::update($eSale, \selling\Sale::TIP);

		if($this->importPayment($ePayment, 'pourboire') === NULL) {
			return;
		}

		$this->assertEquals(1.70, round($this->getCollectedTax() - $taxBefore, 2), 'la taxe collectée compte celle de la vente et celle du pourboire');

	}

	/** Une somme à rendre, rendue par un règlement négatif : la pièce du remboursement débite le 419, sans produit ni écart. */
	public function testRefundDebitsDeposit(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS);
		$this->setHasVat(TRUE);

		[$eSale, $ePayment] = $this->createOverpaidSale(TRUE);

		OverpaidLib::update($eSale, \selling\Sale::REFUND);

		$ePaymentRefund = $this->createRefund($eSale);

		$eSale = $this->getSale($eSale);

		$this->assertEquals(\selling\Sale::REFUND, $eSale['overpaidAllocation'], 'le remboursement ne défait pas le choix');
		$this->assertFalse(OverpaidLib::isUndone($eSale), 'la somme rendue compte pour le choix');

		$piece = $this->importPayment($ePayment, 'règlement');
		$pieceRefund = $this->importPayment($ePaymentRefund, 'remboursement');

		if($piece === NULL or $pieceRefund === NULL) {
			return;
		}

		$this->assertEquals(-self::OVERPAID, $this->sumFromClass($piece, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEPOSIT_CLASS), 'le règlement crédite le 419');
		$this->assertEquals(-28.44, $this->sumFromClass($piece, (string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS), 'le règlement porte tout le produit de la vente');
		$this->assertEquals(self::OVERPAID, $this->sumFromClass($pieceRefund, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEPOSIT_CLASS), 'le remboursement débite le 419');
		$this->assertEquals(0.0, $this->sumFromClass($pieceRefund, (string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS), 'le remboursement ne retire rien au produit');
		$this->assertEquals(0.0, $this->sumFromClass($pieceRefund, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT), 'ni à la TVA');
		$this->assertEquals(0.0, $this->sumFromClass($pieceRefund, \account\AccountSetting::CHARGES_OTHER_CLASS), 'ni à l\'écart');

	}

	/**
	 * Une partie du trop-perçu est rendue avant le choix, ou avant que le choix soit changé puis remis : la somme à rendre
	 * couvre les 2,70 reçus en trop, et les deux remboursements la soldent. Dans chaque tenue la structure n'a vendu que
	 * 30,00, soit 28,44 hors taxes à 5,5 %, et aucun remboursement ne revient sur la vente ni sur sa TVA, même quand le
	 * premier rend plus que ce qui reste ensuite à choisir.
	 */
	public function testRefundBeforeChoiceSettlesTheDeposit(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$settled = 0;

		foreach([[0.70, FALSE], [1.70, FALSE], [0.70, TRUE]] as [$first, $isChanged]) {

			$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) use($first, $isChanged, &$settled) {

				$last = round(self::OVERPAID - $first, 2);
				$label = \util\TextUi::money($first).($isChanged ? ' rendus, choix changé puis remis' : ' rendus avant le choix').' ('.$tenue.')';
				$type = $isAccrual ? 'invoice' : 'sale';

				[$eDocument, $ePayment] = $isAccrual ? $this->createOverpaidInvoice($hasVat) : $this->createOverpaidSale($hasVat);

				if($isChanged) {
					OverpaidLib::update($eDocument, \selling\Sale::REFUND);
				}

				$ePaymentFirst = $this->createRefund($eDocument, $first);

				if($isChanged) {
					OverpaidLib::update($this->getDocument($eDocument), \selling\Sale::TIP);
				}

				OverpaidLib::update($this->getDocument($eDocument), \selling\Sale::REFUND);

				$this->assertEquals(self::OVERPAID, (float)$this->getDocument($eDocument)['overpaidAllocationAmount'], $label.' : le choix couvre les 2,70');
				$this->assertEquals([s("À rembourser au client"), \util\TextUi::money($last)], $this->getSummaryRow($eDocument), $label.' : le reste est à rendre');

				$ePaymentLast = $this->createRefund($eDocument, $last);

				$this->assertEquals([s("Rendu au client"), \util\TextUi::money(self::OVERPAID)], $this->getSummaryRow($eDocument), $label.' : les 2,70 sont rendus');

				$piece = $this->importPayment($ePayment, $label.', règlement', $type);
				$pieceFirst = $this->importPayment($ePaymentFirst, $label.', premier remboursement', $type);
				$pieceLast = $this->importPayment($ePaymentLast, $label.', second remboursement', $type);

				if($piece === NULL or $pieceFirst === NULL or $pieceLast === NULL) {
					return;
				}

				$product = (string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS;
				$vat = \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT;
				$deposit = \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEPOSIT_CLASS;

				foreach(['premier' => $pieceFirst, 'second' => $pieceLast] as $rank => $pieceRefund) {
					$this->assertEquals([0.0, 0.0], [$this->sumFromClass($pieceRefund, $product), $this->sumFromClass($pieceRefund, $vat)], $label.' : le '.$rank.' remboursement ne reprend ni vente ni TVA');
				}

				$pieces = [$piece, $pieceFirst, $pieceLast];

				if($isAccrual) {
					$pieces[] = $this->aggregateOperations(\selling\InvoiceLib::getById($eDocument['id'])['accountingHash']);
				}

				$sum = fn(string $class): float => round(array_sum(array_map(fn(array $piece) => $this->sumFromClass($piece, $class), $pieces)), 2);

				$this->assertEquals($hasVat ? [-28.44, -1.56] : [-self::PRICE, 0.0], [$sum($product), $sum($vat)], $label.' : la recette et sa TVA sont celles de la vente');
				$this->assertEquals([0.0, 0.0, 0.0], [$sum(\account\AccountSetting::PRODUCT_OTHER_CLASS), $sum(\account\AccountSetting::CHARGES_OTHER_CLASS), $sum((string)\account\AccountSetting::WAITING_ACCOUNT_SUBCLASS)], $label.' : aucun écart ne reste');
				$this->assertEquals([0.0, 0.0], [$sum($deposit), $sum(\account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS)], $label.' : plus rien à rendre ni à devoir');

				// À l'engagement, le client garde la somme à rendre à son crédit
				$this->assertEquals($isAccrual ? [0.0, 0.0, 0.0] : [-self::OVERPAID, $first, $last], [$this->sumFromClass($piece, $deposit), $this->sumFromClass($pieceFirst, $deposit), $this->sumFromClass($pieceLast, $deposit)], $label.' : le 419 crédité de 2,70, puis soldé en deux fois');

				$settled++;

			});

		}

		$this->assertEquals(15, $settled, 'les cinq tenues sont lues, dans les trois ordres');

	}

	/**
	 * Un remboursement noté quand la vente n'était pas trop payée ne rend aucun trop-perçu : le choix ne couvre que ce qui
	 * dépasse le prix, et le récapitulatif demande de le rendre en entier.
	 */
	public function testRefundBeforeOverpaymentIsNotCovered(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		foreach([[20.00, -5.00, 17.70], [20.00, -1.00, 13.70]] as $amounts) {

			$label = \util\TextUi::money(-$amounts[1]).' rendus avant le trop-perçu';

			$eSale = $this->createSaleWithItems([[self::PRICE, 5.5]], withPayment: FALSE);

			foreach($amounts as $amount) {
				$this->createPayment($this->getSale($eSale), $amount, $this->getMethodCheck());
			}

			$eSale = $this->getSale($eSale);

			$this->assertEquals(2.70, $eSale->getOverpaid(), $label.' : la vente de 30,00 a reçu 32,70');

			OverpaidLib::update($eSale, \selling\Sale::REFUND);

			$this->assertEquals(2.70, (float)$this->getSale($eSale)['overpaidAllocationAmount'], $label.' : ils ne grossissent pas la somme à rendre');
			$this->assertEquals([s("À rembourser au client"), \util\TextUi::money(2.70)], $this->getSummaryRow($eSale), $label.' : rien des 2,70 n\'est encore rendu');

			$this->createPayment($this->getSale($eSale), -1.70, $this->getMethodCheck());

			$this->assertEquals([s("À rembourser au client"), \util\TextUi::money(1.00)], $this->getSummaryRow($eSale), $label.' : 1,70 rendu ensuite, il reste 1,00');

			$this->createPayment($this->getSale($eSale), -1.00, $this->getMethodCheck());

			$this->assertEquals([s("Rendu au client"), \util\TextUi::money(2.70)], $this->getSummaryRow($eSale), $label.' : les 2,70 sont rendus');

		}

	}

	/**
	 * Un remboursement qui passe sous le prix avant le choix, partiel ou d'un chèque rejeté puis reçu à nouveau, n'a rendu
	 * que les 2,70 en trop : le choix les couvre avec les 2,70 reçus ensuite, qui restent à rendre.
	 */
	public function testRefundBelowThePriceBeforeChoice(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		foreach([5.00, self::PAID] as $amount) {

			$label = \util\TextUi::money($amount).' rendus puis reçus à nouveau';

			$eSale = $this->createSaleWithItems([[self::PRICE, 5.5]], withPayment: FALSE);

			foreach([self::PAID, -$amount, $amount] as $amountPayment) {
				$this->createPayment($this->getSale($eSale), $amountPayment, $this->getMethodCheck());
			}

			OverpaidLib::update($this->getSale($eSale), \selling\Sale::REFUND);

			$this->assertEquals(5.40, (float)$this->getSale($eSale)['overpaidAllocationAmount'], $label.' : le choix couvre les deux trop-perçus');
			$this->assertEquals([s("À rembourser au client"), \util\TextUi::money(2.70)], $this->getSummaryRow($eSale), $label.' : le second reste à rendre');

		}

	}

	/** Un règlement qui n'est pas payé ne fait pas de trop-perçu, et le remboursement qui le suit n'en rend aucun. */
	public function testUnpaidPaymentBeforeChoiceIsIgnored(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eSale = $this->createSaleWithItems([[self::PRICE, 5.5]], withPayment: FALSE);

		foreach([[20.00, Payment::PAID], [15.00, Payment::NOT_PAID], [-5.00, Payment::PAID], [17.70, Payment::PAID]] as [$amount, $status]) {
			PaymentTransactionLib::createForTransaction($this->getSale($eSale), new Payment([
				'method' => $this->getMethodCheck(),
				'status' => $status,
				'amountIncludingVat' => $amount,
				'paidAt' => ($status === Payment::PAID) ? \Clock::date() : NULL,
			]));
		}

		$eSale = $this->getSale($eSale);

		$this->assertEquals([4, 2.70], [$eSale['cPayment']->count(), $eSale->getOverpaid()], 'les 15,00 sont notés sur la vente sans être comptés');

		OverpaidLib::update($eSale, \selling\Sale::REFUND);

		$this->assertEquals(2.70, (float)$this->getSale($eSale)['overpaidAllocationAmount'], 'le choix ne couvre que les 2,70 en trop');
		$this->assertEquals([s("À rembourser au client"), \util\TextUi::money(2.70)], $this->getSummaryRow($eSale), 'rien des 2,70 n\'est encore rendu');

	}

	/**
	 * Une vente à 5,5 et 20 %, par la banque et au cahier de caisse, dont une partie du trop-perçu est rendue avant le
	 * choix : le règlement crédite le 419 des 2,70, les deux remboursements le soldent, et la TVA reste celle des deux
	 * moitiés de la vente, 0,78 et 2,50.
	 */
	public function testRefundBeforeChoiceAtTwoRates(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$settled = 0;

		$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) use(&$settled) {

			// À l'engagement la facture écrit seule la vente, et la somme à rendre reste au crédit du client
			if($isAccrual) {
				return;
			}

			foreach([FALSE, TRUE] as $isCash) {

				$label = ($isCash ? 'cahier' : 'banque').', deux taux ('.$tenue.')';

				if($isCash) {
					$this->setWalletCustomerAccountNumber('4191');
					$eSale = $this->createSaleWithItems([[self::PRICE / 2, $hasVat ? 5.5 : 0.0], [self::PRICE / 2, $hasVat ? 20.0 : 0.0]], withPayment: FALSE);
					$ePayment = $this->createPayment($eSale, self::PAID, $this->getMethodCheck());
				} else {
					[$eSale, $ePayment] = $this->createOverpaidSale($hasVat, twoRates: TRUE);
				}

				$refund = fn(float $amount): Payment => $isCash ?
					$this->createPayment($this->getSale($eSale), -$amount, $this->getMethodCheck()) :
					$this->createRefund($eSale, $amount);

				$ePaymentFirst = $refund(0.70);

				OverpaidLib::update($this->getSale($eSale), \selling\Sale::REFUND);

				$written = [];

				foreach(['règlement' => $ePayment, 'premier remboursement' => $ePaymentFirst, 'second remboursement' => $refund(2.00)] as $name => $ePaymentImported) {

					$piece = $isCash ?
						$this->getJournalOfCash($label.', '.$name, $accountingMode, $this->importRefundInRegister($eSale, PaymentLib::getById($ePaymentImported['id']))) :
						$this->importPayment($ePaymentImported, $label.', '.$name) ?? [];

					$written[] = [
						$this->sumFromClass($piece, (string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS),
						$this->sumFromClass($piece, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT),
						$this->sumFromClass($piece, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEPOSIT_CLASS),
						round($this->sumFromClass($piece, \account\AccountSetting::PRODUCT_OTHER_CLASS) + $this->sumFromClass($piece, \account\AccountSetting::CHARGES_OTHER_CLASS) + $this->sumFromClass($piece, (string)\account\AccountSetting::WAITING_ACCOUNT_SUBCLASS), 2),
					];

				}

				$this->assertEquals($hasVat ? [-26.72, -3.28, -2.70, 0.0] : [-30.00, 0.0, -2.70, 0.0], $written[0], $label.' : le règlement vend 30,00 et doit 2,70, sans écart');
				$this->assertEquals([[0.0, 0.0, 0.70, 0.0], [0.0, 0.0, 2.00, 0.0]], array_slice($written, 1), $label.' : chaque remboursement ne débite que le 419');

				$settled++;

			}

		});

		$this->assertEquals(6, $settled, 'les trois tenues de trésorerie, par la banque et au cahier');

	}

	/**
	 * Le règlement et le premier remboursement un mois, le second le mois d'après : la déclaration du premier compte la
	 * TVA de la vente entière, 1,56, et celle du second rien, même quand le premier rend plus que ce qui reste ensuite à
	 * choisir.
	 */
	public function testRefundBeforeChoiceVatPeriods(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$startDate = $this->getFinancialYear()['startDate'];
		$settled = 0;

		$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) use($startDate, &$settled) {

			if($isAccrual or $hasVat === FALSE) {
				return;
			}

			$readTaxes = function() use($startDate): array {

				$taxes = [];

				foreach([0, 1] as $month) {
					$this->setClock(date('Y-m-10 12:00:00', strtotime($startDate.' + '.$month.' month')));
					$taxes[] = $this->getCollectedTax();
				}

				return $taxes;

			};

			$before = $readTaxes();

			$this->setClock(date('Y-m-10 12:00:00', strtotime($startDate)));

			[$eSale, $ePayment] = $this->createOverpaidSale(TRUE);
			$ePaymentFirst = $this->createRefund($eSale, 1.70);

			OverpaidLib::update($this->getSale($eSale), \selling\Sale::REFUND);

			$this->importPayment($ePayment, $tenue.', règlement');
			$this->importPayment($ePaymentFirst, $tenue.', premier remboursement');

			$this->setClock(date('Y-m-10 12:00:00', strtotime($startDate.' + 1 month')));

			$this->importPayment($this->createRefund($eSale, 1.00), $tenue.', second remboursement');

			$this->assertEquals([1.56, 0.0], array_map(fn(float $after, float $amount) => round($after - $amount, 2), $readTaxes(), $before), $tenue.' : la TVA déclarée de chaque mois');

			$settled++;

		});

		$this->assertEquals(2, $settled, 'le livre des recettes et la comptabilité complète en trésorerie');

	}

	/**
	 * Un trop-perçu de décembre, rendu pour 0,70 avant le choix et pour 2,00 en janvier : au 31 décembre le 419 doit au
	 * client les 2,00 qui restent, et janvier le solde sans produit, sans TVA et sans écart.
	 */
	public function testRefundBeforeChoiceAcrossYears(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$endDate = $this->getFinancialYear()['endDate'];
		$settled = 0;

		$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) use($endDate, &$settled) {

			if($isAccrual) {
				return;
			}

			$this->setClock(substr($endDate, 0, 8).'20 12:00:00');

			$eFinancialYear = $this->getFinancialYear();
			$eFinancialYearNext = $this->getFinancialYearAfter($eFinancialYear);

			[$eSale, $ePayment] = $this->createOverpaidSale($hasVat);
			$ePaymentFirst = $this->createRefund($eSale, 0.70);

			OverpaidLib::update($this->getSale($eSale), \selling\Sale::REFUND);

			$before = $this->getDepositBalance($eFinancialYear);
			$beforeNext = $this->getDepositBalance($eFinancialYearNext);

			$this->importPayment($ePayment, $tenue.', règlement');
			$this->importPayment($ePaymentFirst, $tenue.', premier remboursement');

			$this->assertEquals(-2.00, round($this->getDepositBalance($eFinancialYear) - $before, 2), $tenue.' : au 31 décembre, 2,00 restent à rendre au client');

			$this->setClock(date('Y-m-10 12:00:00', strtotime($endDate.' + 1 day')));

			$piece = $this->importPayment($this->createRefund($eSale, 2.00), $tenue.', second remboursement');

			$this->assertEquals([2.00, 2.00], [round($this->getDepositBalance($eFinancialYearNext) - $beforeNext, 2), $this->sumFromClass($piece ?? [], \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEPOSIT_CLASS)], $tenue.' : janvier rend les 2,00 au débit du 419');
			$this->assertEquals([0.0, 0.0, 0.0, 0.0], array_map(fn(string $class) => $this->sumFromClass($piece ?? [], $class), [(string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, \account\AccountSetting::PRODUCT_OTHER_CLASS, (string)\account\AccountSetting::WAITING_ACCOUNT_SUBCLASS]), $tenue.' : janvier ne reprend ni vente, ni TVA, ni écart');
			$this->assertEquals(-2.00, round($this->getDepositBalance($eFinancialYear) - $before, 2), $tenue.' : janvier n\'écrit rien en décembre');

			$settled++;

		});

		$this->assertEquals(3, $settled, 'les trois tenues de trésorerie');

	}

	/** L'exercice qui suit, avec son plan de comptes, dans la tenue du précédent : créé une fois, seule sa tenue change ensuite. */
	private function getFinancialYearAfter(\financialYear\FinancialYear $eFinancialYear): \financialYear\FinancialYear {

		$startDate = date('Y-m-d', strtotime($eFinancialYear['endDate'].' + 1 day'));
		$accounting = $eFinancialYear->extracts(['accountingMode', 'accountingType']);

		if(\financialYear\FinancialYearLib::getFinancialYearForDate($startDate, \financialYear\FinancialYearLib::getAll())->empty()) {

			// Sans build() : la tenue et le régime sont recopiés de l'exercice du décor, qui l'a passé
			\financialYear\FinancialYearLib::create(new \financialYear\FinancialYear($accounting + [
				'startDate' => $startDate,
				'endDate' => date('Y-m-d', strtotime($startDate.' + 1 year - 1 day')),
				'status' => \financialYear\FinancialYear::OPEN,
			] + $eFinancialYear->extracts(['plan', 'taxSystem', 'legalCategory'])));

		} else {

			\financialYear\FinancialYear::model()
				->whereStartDate($startDate)
				->update($accounting);

		}

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		return \financialYear\FinancialYearLib::getFinancialYearForDate($startDate, \financialYear\FinancialYearLib::getAll());

	}

	/** Le solde du 419 de l'exercice, débit moins crédit. */
	private function getDepositBalance(\financialYear\FinancialYear $eFinancialYear): float {

		return round((float)\journal\Operation::model()
			->whereFinancialYear($eFinancialYear)
			->whereAccountLabel('LIKE', \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEPOSIT_CLASS.'%')
			->getValue(new \Sql('SUM(IF(type = "'.\journal\Operation::DEBIT.'", amount, -amount))', 'float')), 2);

	}

	/**
	 * Un virement de 32,70 rapproché d'une pièce de 30,00 sans règlement, sans choix fait ensuite (lot
	 * trop-percu-rapprochement). Avant, le règlement s'arrêtait au reste et les 2,70 restaient sur le mouvement ;
	 * depuis, le règlement prend tout le virement et la pièce passe en trop-perçu. Dans chaque tenue, la pièce du
	 * règlement est alors celle d'un règlement de 32,70 saisi sur la pièce puis rapproché (`createOverpaidSale()`), et
	 * elle écrit l'écart, les produits, la TVA et le client comme avant. Seule la banque change au livre des recettes,
	 * qui n'écrit pas la banque d'un règlement : la ligne de 2,70 qui redressait le mouvement disparaît avec lui.
	 */
	public function testReconciledOverpaymentWithoutChoiceWritesTheSameAccounts(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) {

			$written = [];

			foreach(['reste' => self::PRICE, 'virement' => self::PAID, 'saisi' => NULL] as $way => $amount) {

				$label = $way.' ('.$tenue.')';

				if($amount === NULL) {

					[$eDocument, $ePayment] = $isAccrual ? $this->createOverpaidInvoice($hasVat) : $this->createOverpaidSale($hasVat);

				} else {

					$eSale = $this->createSaleWithItems([[self::PRICE, $hasVat ? 5.5 : 0.0]], withPayment: FALSE);

					// À l'engagement la vente ne s'écrit pas, sa facture si
					$eDocument = $isAccrual ? $this->setInvoiceGenerated($this->createInvoice($eSale)) : $eSale;

					\bank\ReconciliationLib::create(new \bank\Reconciliation([
						'cashflow' => $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, self::PAID, 'Virement '.$label),
						'source' => $isAccrual ? \bank\Reconciliation::INVOICE : \bank\Reconciliation::SALE,
						'sale' => $isAccrual ? new \selling\Sale() : \selling\SaleLib::getById($eDocument['id']),
						'invoice' => $isAccrual ? \selling\InvoiceLib::getById($eDocument['id']) : new \selling\Invoice(),
						'paymentMethod' => $this->getMethodTransfer(),
						'amount' => $amount,
					]));

					$ePayment = PaymentTransactionLib::getAll($eDocument)->first();

					$this->assertEquals($amount, $ePayment['amountIncludingVat'], $label.' : le règlement est écrit');

				}

				$piece = $this->importPayment($ePayment, $label, $isAccrual ? 'invoice' : 'sale');

				if($piece === NULL) {
					return;
				}

				// Les comptes se lisent par leur classe, leur libellé portant le compte du plan de la structure
				$written[$way] = [
					'banque' => $this->sumFromClass($piece, '512'),
					'client' => $this->sumFromClass($piece, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS),
					'produit' => $this->sumFromClass($piece, (string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS),
					'TVA' => $this->sumFromClass($piece, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT),
					'écart en produit' => $this->sumFromClass($piece, \account\AccountSetting::PRODUCT_OTHER_CLASS),
					'compte d\'attente' => $this->sumFromClass($piece, '471'),
					'419' => $this->sumFromClass($piece, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEPOSIT_CLASS),
				];

			}

			if(count($written) !== 3) {
				return;
			}

			$this->assertEquals($written['saisi'], $written['virement'], $tenue.' : la pièce est celle d\'un règlement de 32,70 saisi puis rapproché');

			$isReceiptsBook = ($isAccrual === FALSE and $accountingMode !== \financialYear\FinancialYear::ACCOUNTING);

			$before = $written['reste'];
			$after = $written['virement'];

			if($isReceiptsBook) {
				$this->assertEquals([self::OVERPAID, 0.0], [$before['banque'], $after['banque']], $tenue.' : le livre des recettes n\'écrit plus la banque qui redressait le mouvement');
				unset($before['banque'], $after['banque']);
			} else {
				$this->assertEquals(self::PAID, $after['banque'], $tenue.' : la banque reçoit tout le virement');
			}

			$this->assertEquals($before, $after, $tenue.' : l\'écart, les produits, la TVA et le client comme avant');

		});

	}

	/**
	 * La somme à rendre, rendue par un virement sortant que le rapprochement relie à la vente sans remboursement saisi :
	 * il crée le règlement négatif, dont la pièce débite le 419 comme celle d'un remboursement saisi sur la vente.
	 */
	public function testRefundByReconciliationDebitsDeposit(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS);
		$this->setHasVat(TRUE);

		[$eSale, $ePayment] = $this->createOverpaidSale(TRUE);

		OverpaidLib::update($eSale, \selling\Sale::REFUND);

		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -self::OVERPAID, 'Remboursement rapproché');

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $eCashflow,
			'source' => \bank\Reconciliation::SALE,
			'sale' => \selling\SaleLib::getById($eSale['id']),
			'paymentMethod' => $this->getMethodTransfer(),
			'amount' => -self::OVERPAID,
		]));

		$ePaymentRefund = Payment::model()
			->select(Payment::getSelection())
			->whereStructure($this->eStructure)
			->whereCashflow($eCashflow)
			->get();

		$this->assertEquals(-self::OVERPAID, $ePaymentRefund['amountIncludingVat'] ?? NULL, 'le rapprochement crée le règlement négatif');

		$eSale = $this->getSale($eSale);

		$this->assertEquals(0.0, OverpaidLib::getRefundLeft($eSale), 'plus rien à rendre');
		$this->assertFalse(OverpaidLib::isUndone($eSale), 'la somme rendue compte pour le choix');

		$this->importPayment($ePayment, 'règlement');
		$pieceRefund = $this->importPayment($ePaymentRefund, 'remboursement');

		if($pieceRefund === NULL) {
			return;
		}

		$this->assertEquals(self::OVERPAID, $this->sumFromClass($pieceRefund, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEPOSIT_CLASS), 'le remboursement débite le 419');
		$this->assertEquals(0.0, $this->sumFromClass($pieceRefund, (string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS), 'le remboursement ne retire rien au produit');
		$this->assertEquals(0.0, $this->sumFromClass($pieceRefund, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT), 'ni à la TVA');
		$this->assertEquals(0.0, $this->sumFromClass($pieceRefund, \account\AccountSetting::CHARGES_OTHER_CLASS), 'ni à l\'écart');

	}

	/**
	 * Le remboursement noté sur la fiche, puis rapproché du virement sortant par l'envoi du panneau. Avec « Rembourser le
	 * client », le 419 crédité par le règlement est soldé par le remboursement ; sans choix, c'est l'écart. Dans les deux
	 * cas la structure n'a vendu que 30,00, soit 28,44 hors taxes à 5,5 %, et à l'engagement le client ne doit plus rien.
	 */
	public function testNotedRefundReconciledSettlesTheOverpayment(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$settled = 0;

		foreach([\selling\Sale::REFUND, NULL] as $allocation) {

			$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) use($allocation, &$settled) {

				$label = ($allocation ?? 'sans choix').' ('.$tenue.')';
				$type = $isAccrual ? 'invoice' : 'sale';

				[$eDocument, $ePayment] = $isAccrual ? $this->createOverpaidInvoice($hasVat) : $this->createOverpaidSale($hasVat);

				if($allocation !== NULL) {
					OverpaidLib::update($eDocument, $allocation);
				}

				$ePaymentRefund = $this->createPayment($this->getDocument($eDocument), -self::OVERPAID, $this->getMethodTransfer());

				$fw = new \FailWatch();

				$eReconciliation = new \bank\Reconciliation(['source' => $type, 'payment' => new Payment()]);
				$eReconciliation->build(\bank\ReconciliationLib::getPropertiesCreate(), [
					'source' => $type,
					'cashflow' => $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -self::OVERPAID, 'Remboursement '.$label)['id'],
					'payment' => $ePaymentRefund['id'],
					'paymentMethod' => $this->getMethodTransfer()['id'],
					'amount' => self::OVERPAID,
				]);

				if($this->assertTrue($fw->ok(), $label.' : le remboursement noté se rapproche '.json_encode($fw->get())) === FALSE) {
					return;
				}

				\bank\ReconciliationLib::create($eReconciliation);

				$piece = $this->importPayment($ePayment, $label.', règlement', $type);
				$pieceRefund = $this->importPayment($ePaymentRefund, $label.', remboursement', $type);

				if($piece === NULL or $pieceRefund === NULL) {
					return;
				}

				$pieces = [$piece, $pieceRefund];

				if($isAccrual) {
					$pieces[] = $this->aggregateOperations(\selling\InvoiceLib::getById($eDocument['id'])['accountingHash']);
				}

				$sum = fn(string $class): float => round(array_sum(array_map(fn(array $piece) => $this->sumFromClass($piece, $class), $pieces)), 2);
				$deposit = \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEPOSIT_CLASS;

				$this->assertEquals($hasVat ? -28.44 : -self::PRICE, $sum((string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS), $label.' : la recette est le prix de la vente');
				$this->assertEquals([0.0, 0.0, 0.0], [$sum(\account\AccountSetting::PRODUCT_OTHER_CLASS), $sum(\account\AccountSetting::CHARGES_OTHER_CLASS), $sum('471')], $label.' : aucun écart ne reste');
				$this->assertEquals([0.0, 0.0], [$sum($deposit), $sum(\account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS)], $label.' : plus rien à rendre ni à devoir');

				// À l'engagement, le client garde la somme à rendre à son crédit
				$refund = ($allocation === \selling\Sale::REFUND and $isAccrual === FALSE) ? self::OVERPAID : 0.0;

				$this->assertEquals([-$refund, $refund], [$this->sumFromClass($piece, $deposit), $this->sumFromClass($pieceRefund, $deposit)], $label.' : le 419 crédité puis soldé');

				$settled++;

			});

		}

		$this->assertEquals(10, $settled, 'les cinq tenues sont lues, avec et sans choix');

	}

	/**
	 * Un choix en comptabilité puis défait par un remboursement, qu'un webhook écrit sans pouvoir être refusé : le choix
	 * reste, la fiche le dit défait, et la pièce du remboursement, dans chaque tenue, écrit ce que la fiche annonce.
	 */
	public function testFrozenUndoneAcrossTenues(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		foreach([\selling\Sale::TIP, \selling\Sale::WALLET, \selling\Sale::REFUND] as $allocation) {

			$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) use($allocation) {

				$label = $allocation.' figé puis défait ('.$tenue.')';

				if($isAccrual) {
					[$eDocument, $ePayment] = $this->createOverpaidInvoice($hasVat);
				} else {
					[$eDocument, $ePayment] = $this->createOverpaidSale($hasVat);
				}

				OverpaidLib::update($eDocument, $allocation);

				if($this->importPayment($ePayment, $label, $isAccrual ? 'invoice' : 'sale') === NULL) {
					return;
				}

				$eDocument = $this->getDocument($eDocument);

				$this->assertTrue($eDocument->isOverpaidAllocationFrozen(), $label.' : le règlement importé fige le choix');
				$this->assertFalse($eDocument->acceptOverpaid(), $label.' : le choix ne se change plus');

				$ePaymentRefund = $this->createRefund($eDocument);

				$eDocument = $this->getDocument($eDocument);

				$this->assertEquals($allocation, $eDocument['overpaidAllocation'], $label.' : le choix figé reste');

				$pieceRefund = $this->importPayment($ePaymentRefund, $label.', remboursement', $isAccrual ? 'invoice' : 'sale');

				if($pieceRefund === NULL) {
					return;
				}

				$product = $this->sumFromClass($pieceRefund, (string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS);
				$vat = $this->sumFromClass($pieceRefund, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT);
				$customer = $this->sumFromClass($pieceRefund, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS);
				$refund = round($this->sumFromClass($pieceRefund, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEPOSIT_CLASS) - $this->sumFromClass($pieceRefund, '4191'), 2);

				$this->assertEquals(0.0, $this->sumFromClass($pieceRefund, \account\AccountSetting::CHARGES_OTHER_CLASS), $label.' : rien en 658');
				$this->assertEquals(0.0, $this->sumFromClass($pieceRefund, \account\AccountSetting::PRODUCT_OTHER_CLASS), $label.' : rien en 758');

				switch($allocation) {

					// Ce que la fiche annonce (`OverpaidUi::getUndone()`) : à l'engagement le compte du client reste débiteur,
					// ailleurs le pourboire et sa TVA sont repris
					case \selling\Sale::TIP :
						$this->assertTrue(OverpaidLib::isUndone($eDocument), $label.' : la fiche le dit défait');
						if($isAccrual) {
							$this->assertEquals(self::OVERPAID, $customer, $label.' : le remboursement débite le compte du client');
							$this->assertEquals(0.0, $product, $label.' : sans reprendre le pourboire');
						} else {
							$this->assertEquals($hasVat ? 2.56 : self::OVERPAID, $product, $label.' : le remboursement reprend le pourboire');
							$this->assertEquals($hasVat ? 0.14 : 0.0, $vat, $label.' : et sa TVA');
						}
						break;

					// Rembourser la somme à rendre l'accomplit : la dette envers le client se solde
					case \selling\Sale::REFUND :
						$this->assertFalse(OverpaidLib::isUndone($eDocument), $label.' : rendre la somme ne défait pas le choix');
						$this->assertEquals(0.0, $product, $label.' : aucune vente reprise');
						$this->assertEquals(0.0, $vat, $label.' : aucune TVA reprise');
						if($isAccrual) {
							$this->assertEquals(self::OVERPAID, $customer, $label.' : le client, crédité du trop-perçu, est débité de ce qu\'il reçoit');
						} else {
							$this->assertEquals(self::OVERPAID, $refund, $label.' : le 419 est soldé');
						}
						break;

					// Le remboursement emporte la part versée en cagnotte : la pièce débite le compte de la cagnotte, ni
					// vente ni TVA reprise, et la cagnotte du client rend la même somme
					case \selling\Sale::WALLET :
						$this->assertTrue(OverpaidLib::isUndone($eDocument), $label.' : la fiche le dit défait');
						$this->assertEquals(self::OVERPAID, $this->sumFromClass($pieceRefund, '4191'), $label.' : le remboursement débite la cagnotte');
						$this->assertEquals(0.0, $product, $label.' : aucune vente reprise');
						$this->assertEquals(0.0, $vat, $label.' : aucune TVA reprise');
						$this->assertEquals(0.0, $customer, $label.' : le client n\'est pas débité');
						$this->assertEquals(0.0, $this->getWalletGiven($eDocument), $label.' : la cagnotte a rendu le versement');
						$this->assertEquals(\selling\Sale::WALLET, $this->getDocument($eDocument)['overpaidAllocation'], $label.' : le choix figé reste');
						break;

				}

			});

		}

	}

	/**
	 * Une cagnotte figée a rendu au remboursement ce qu'il débite de son compte ; dégelée par le retrait de
	 * l'écriture, le choix défait s'efface et la cagnotte ne rend plus rien : la pièce n'y a plus rien laissé.
	 */
	public function testUnfrozenWalletTakesBackTheNet(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS);
		$this->setHasVat(TRUE);

		[$eSale, $ePayment] = $this->createOverpaidSale(TRUE);

		OverpaidLib::update($eSale, \selling\Sale::WALLET);

		if($this->importPayment($ePayment, 'cagnotte dégelée') === NULL) {
			return;
		}

		$this->createRefund($eSale);

		$this->assertEquals(0.0, $this->getWalletGiven($eSale), 'figée, la cagnotte rend la somme remboursée');

		PaymentAccountingLib::cancelAccounting($this->eStructure, PaymentLib::getById($ePayment['id'])['accountingHash']);

		$eSale = $this->getSale($eSale);

		$this->assertFalse($eSale->isOverpaidAllocationFrozen(), 'l\'écriture retirée, le choix n\'est plus figé');

		OverpaidLib::reset($eSale);

		$this->assertEquals(NULL, $this->getSale($eSale)['overpaidAllocation'], 'le choix défait s\'efface');
		$this->assertEquals(0.0, $this->getWalletGiven($eSale), 'la cagnotte ne rend pas deux fois le versement');
		$this->assertEquals(0.0, (float)\selling\CustomerLib::getById($eSale['customer']['id'])['wallet'], 'la cagnotte du client revient à zéro');

	}

	/**
	 * Au cahier de caisse, le remboursement d'une cagnotte ou d'une somme à rendre figée sort au débit du compte que le
	 * choix a crédité, pas en écart (`cash\SuggestionLib::importCreateFromRatios()`).
	 */
	public function testCashRegisterRefundDebitsTheChosenAccount(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS);
		$this->setHasVat(TRUE);

		foreach([\selling\Sale::WALLET => '4191', \selling\Sale::REFUND => \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEPOSIT_CLASS] as $allocation => $account) {

			$label = 'cahier, '.$allocation;

			[$eSale, $ePayment] = $this->createOverpaidSale(TRUE);

			OverpaidLib::update($eSale, $allocation);

			if($this->importPayment($ePayment, $label) === NULL) {
				return;
			}

			$ePaymentRefund = $this->createRefund($eSale);

			$cCash = $this->importRefundInRegister($eSale, $ePaymentRefund);

			$chosen = 0.0;

			foreach($cCash as $eCash) {
				if($eCash['accountNumber'] === $account) {
					$chosen += $this->getCashSigned($eCash);
				}
			}

			$gap = $this->getCashGap($cCash);

			$this->assertEquals(self::OVERPAID, round($chosen, 2), $label.' : le remboursement sort au débit du compte '.$account);
			$this->assertEquals(0.0, round($gap, 2), $label.' : aucun écart');

		}

	}

	/**
	 * Le remboursement d'un pourboire figé reprend le pourboire et sa TVA à hauteur de ce qu'il rend, dans la limite
	 * du pourboire, et ne touche jamais l'écart : en partie, en plusieurs fois, et au-delà du pourboire, où le reste
	 * revient sur la vente. Dans chaque tenue de trésorerie ; à l'engagement, une écriture à la main reprend le
	 * pourboire (`OverpaidUi::getUndone()`).
	 */
	public function testTipRefundedAcrossTenues(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) {

			if($isAccrual) {
				return;
			}

			// Remboursements successifs de la même vente, et ce que chacun reprend du pourboire
			$cases = [
				'en partie' => [[1.00, 1.00]],
				'en deux fois' => [[1.00, 1.00], [1.70, 1.70]],
				'au-delà du pourboire' => [[5.00, self::OVERPAID]],
			];

			foreach($cases as $case => $refunds) {

				$label = 'pourboire remboursé '.$case.' ('.$tenue.')';

				[$eSale, $ePayment] = $this->createOverpaidSale($hasVat, twoRates: TRUE);

				OverpaidLib::update($eSale, \selling\Sale::TIP);

				if($this->importPayment($ePayment, $label) === NULL) {
					return;
				}

				foreach($refunds as [$amount, $tip]) {

					$ePaymentRefund = $this->createRefund($eSale, $amount);

					$piece = $this->importPayment($ePaymentRefund, $label.', '.$amount);

					if($piece === NULL) {
						return;
					}

					$this->assertTipTakenBack($label.', '.$amount, $this->getSale($eSale), $amount, $tip, $hasVat, [
						'product' => $this->sumFromClass($piece, (string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS),
						'vat' => $this->sumFromClass($piece, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT),
						'gap' => round($this->sumFromClass($piece, \account\AccountSetting::CHARGES_OTHER_CLASS) + $this->sumFromClass($piece, \account\AccountSetting::PRODUCT_OTHER_CLASS), 2),
					]);

				}

			}

		});

	}

	/**
	 * Un règlement venu après le choix grossit le trop-perçu au-delà du pourboire : le remboursement du pourboire le
	 * reprend en entier, sans en laisser une part en écart.
	 */
	public function testTipRefundedWhenChoiceCoversPart(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) {

			if($isAccrual) {
				return;
			}

			$label = 'pourboire remboursé après un règlement de plus ('.$tenue.')';

			[$eSale, $ePayment] = $this->createOverpaidSale($hasVat, twoRates: TRUE);

			OverpaidLib::update($eSale, \selling\Sale::TIP);

			if($this->importPayment($ePayment, $label) === NULL) {
				return;
			}

			$this->createPayment(\selling\SaleLib::getById($eSale['id']), 1.00, $this->getMethodCheck());

			$piece = $this->importPayment($this->createRefund($eSale, self::OVERPAID), $label);

			if($piece === NULL) {
				return;
			}

			$this->assertTipTakenBack($label, $this->getSale($eSale), self::OVERPAID, self::OVERPAID, $hasVat, [
				'product' => $this->sumFromClass($piece, (string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS),
				'vat' => $this->sumFromClass($piece, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT),
				'gap' => round($this->sumFromClass($piece, \account\AccountSetting::CHARGES_OTHER_CLASS) + $this->sumFromClass($piece, \account\AccountSetting::PRODUCT_OTHER_CLASS), 2),
			]);

		});

	}

	/**
	 * Un règlement venu une fois le choix épuisé n'en prend rien : son trop-perçu reste un écart, par la banque comme
	 * au cahier, quel que soit le choix, et le compte du choix garde le montant choisi.
	 */
	public function testLaterPaymentAfterChoiceIsGap(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) {

			if($isAccrual) {
				return;
			}

			foreach(['banque', 'cahier'] as $path) {

				$gaps = [];

				foreach([\selling\Sale::WALLET, \selling\Sale::REFUND, \selling\Sale::TIP] as $allocation) {

					$label = 'règlement de 1,00 après le choix '.$allocation.' par '.$path.' ('.$tenue.')';

					[$eSale, $ePayment] = $this->createOverpaidSale($hasVat, twoRates: TRUE);

					OverpaidLib::update($eSale, $allocation);

					$piece = $this->importPayment($ePayment, $label);

					if($piece === NULL) {
						return;
					}

					if($path === 'banque') {

						// Un virement de plus sur une vente déjà surpayée, rattaché à son mouvement sans rapprochement
						// (`Sale::acceptReconciliate()` refuse une pièce surpayée), comme `createRefund()`
						$ePaymentLater = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 1.00, $this->getMethodTransfer());
						$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 1.00, 'Virement de plus du décor n°'.$ePaymentLater['id']);
						PaymentTransactionLib::updateCashflow($this->getPaymentForReconciliation(\selling\SaleLib::getById($eSale['id']), $ePaymentLater), $eCashflow);

						$pieceLater = $this->importPayment($ePaymentLater, $label);

						if($pieceLater === NULL) {
							return;
						}

					} else {
						$ePaymentLater = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 1.00, $this->getMethodCheck());
						$pieceLater = $this->getJournalOfCash($label, $accountingMode, $this->importRefundInRegister($eSale, $ePaymentLater));
					}

					// L'écart va en 658 ou 758, ou en attente (471) quand la tenue le veut (`AccountLib::getGapAccountNumber()`)
					$gap = round($this->sumFromClass($pieceLater, \account\AccountSetting::CHARGES_OTHER_CLASS) + $this->sumFromClass($pieceLater, \account\AccountSetting::PRODUCT_OTHER_CLASS) + $this->sumFromClass($pieceLater, (string)\account\AccountSetting::WAITING_ACCOUNT_SUBCLASS), 2);

					$this->assertTrue($gap < 0.0, $label.' : le trop-perçu du règlement reste un écart ('.$gap.')');

					if($allocation !== \selling\Sale::TIP) {
						$this->assertEquals(0.0, $this->sumFromClass($pieceLater, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEPOSIT_CLASS), $label.' : rien au compte du choix');
						$this->assertEquals(-self::OVERPAID, round($this->sumFromClass($piece, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEPOSIT_CLASS) + $this->sumFromClass($pieceLater, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEPOSIT_CLASS), 2), $label.' : le compte du choix garde le montant choisi');
					}

					$gaps[$allocation] = $gap;

				}

				// Le pourboire mêle son compte à celui de la vente : son écart se juge contre celui des autres choix
				$this->assertEquals($gaps[\selling\Sale::WALLET], $gaps[\selling\Sale::TIP], 'règlement de 1,00 après le pourboire par '.$path.' ('.$tenue.') : le même écart qu\'après un autre choix');

			}

		});

	}

	/**
	 * Au cahier de caisse, le remboursement d'un pourboire figé le reprend de même, en partie, en plusieurs fois ou
	 * au-delà, et le journal écrit ce que les lignes de caisse portent, pièce équilibrée.
	 */
	public function testCashRegisterTipRefunded(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) {

			if($isAccrual) {
				return;
			}

			// En deux fois, le second remboursement ne reprend que ce qui reste du pourboire, et vend le reste
			$cases = [
				'en partie' => [[1.00, 1.00]],
				'en deux fois' => [[2.00, 2.00], [2.00, 0.70]],
				'au-delà du pourboire' => [[5.00, self::OVERPAID]],
			];

			foreach($cases as $case => $refunds) {

				$label = 'cahier, pourboire remboursé '.$case.' ('.$tenue.')';

				[$eSale, $ePayment] = $this->createOverpaidSale($hasVat, twoRates: TRUE);

				OverpaidLib::update($eSale, \selling\Sale::TIP);

				if($this->importPayment($ePayment, $label) === NULL) {
					return;
				}

				foreach($refunds as [$amount, $tip]) {

					// Rendu au cahier, le remboursement ne passe pas par la banque
					$piece = $this->getJournalOfCash($label.', '.$amount, $accountingMode, $this->importRefundInRegister($eSale, $this->createPayment(\selling\SaleLib::getById($eSale['id']), -$amount, $this->getMethodCheck())));

					$this->assertTipTakenBack($label.', '.$amount, $this->getSale($eSale), $amount, $tip, $hasVat, [
						'product' => $this->sumFromClass($piece, (string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS),
						'vat' => $this->sumFromClass($piece, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT),
						'gap' => round($this->sumFromClass($piece, \account\AccountSetting::CHARGES_OTHER_CLASS) + $this->sumFromClass($piece, \account\AccountSetting::PRODUCT_OTHER_CLASS), 2),
					]);

				}

			}

		});

	}

	/** Encaissé au cahier avec un pourboire choisi, le règlement s'écrit une fois au journal : la vente, puis le pourboire. */
	public function testCashRegisterTipCollectedOnce(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) {

			if($isAccrual) {
				return;
			}

			$label = 'cahier, encaissement avec pourboire ('.$tenue.')';

			$this->setWalletCustomerAccountNumber('4191');

			$eSale = $this->createSaleWithItems([[self::PRICE / 2, $hasVat ? 5.5 : 0.0], [self::PRICE / 2, $hasVat ? 20.0 : 0.0]], withPayment: FALSE);
			$ePayment = $this->createPayment($eSale, self::PAID, $this->getMethodCheck());

			OverpaidLib::update($this->getSale($eSale), \selling\Sale::TIP);

			$piece = $this->getJournalOfCash($label, $accountingMode, $this->importRefundInRegister($eSale, PaymentLib::getById($ePayment['id'])));

			// Le cahier encaisse, le journal crédite la vente et le pourboire : 30,00 puis 2,70, taxes comprises
			$this->assertEquals(-self::PAID, round($this->sumFromClass($piece, (string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS) + $this->sumFromClass($piece, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT), 2), $label.' : la vente et le pourboire, une fois chacun');

			// Le pourboire va au compte des articles, comme par la banque (`preaccounting\RatioLib::getTipAccount()`)
			$productAccounts = array_filter(array_keys($piece), fn($accountLabel) => \account\AccountLabelLib::isFromClass((string)$accountLabel, (string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS));

			$this->assertEquals(1, count($productAccounts), $label.' : la vente et le pourboire au même compte ('.implode(', ', $productAccounts).')');

		});

	}

	/**
	 * Les écritures que les lignes de caisse d'un règlement ont produites au journal. En partie double chaque pièce est
	 * équilibrée ; au livre des recettes, la vente s'écrit sans sa caisse (`preaccounting\FecCashLib::generateSellingLines()`).
	 */
	private function getJournalOfCash(string $label, string $accountingMode, \Collection $cCash): array {

		$piece = [];

		foreach(array_unique(array_filter($cCash->getColumn('accountingHash'))) as $hash) {

			$aggregated = $this->aggregateOperations($hash);

			if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
				$this->assertEquals(0.0, round(array_sum($aggregated), 2), $label.' : la pièce du cahier est équilibrée');
			}

			foreach($aggregated as $accountLabel => $amount) {
				$piece[$accountLabel] = round(($piece[$accountLabel] ?? 0.0) + $amount, 2);
			}

		}

		return $piece;

	}

	/**
	 * Un remboursement de `$amount` qui reprend `$tip` du pourboire : le pourboire réparti entre les taux
	 * (`OverpaidLib::getTipByVat()`), et ce qu'il rend au-delà comme une vente reprise, sans écart.
	 *
	 * @param array{product: float, vat: float, gap: float} $written
	 */
	private function assertTipTakenBack(string $label, \selling\Sale $eSale, float $amount, float $tip, bool $hasVat, array $written): void {

		// La part rendue du pourboire se répartit entre les taux comme le pourboire lui-même
		$tipVat = 0.0;

		foreach(OverpaidLib::getTipByVat($eSale, $tip) as $tipByVat) {
			$tipVat += $tipByVat['vat'];
		}

		$this->assertEquals(0.0, $written['gap'], $label.' : rien en 658 ni en 758');
		$this->assertEquals($amount, round($written['product'] + $written['vat'], 2), $label.' : le remboursement reprend ce qu\'il rend, hors taxes et TVA');

		if($hasVat and $amount === $tip) {
			$this->assertEquals(round($tipVat, 2), $written['vat'], $label.' : la TVA du pourboire rendu');
		}

		// Au-delà, le reste revient sur la vente, dont les taux se répartissent comme ceux du pourboire, à l'arrondi près
		if($hasVat and $amount > $tip) {

			$soldVat = 0.0;

			foreach(OverpaidLib::getTipByVat($eSale, round($amount - $tip, 2)) as $tipByVat) {
				$soldVat += $tipByVat['vat'];
			}

			$this->assertTrue(abs(round($tipVat + $soldVat - $written['vat'], 2)) <= 0.01, $label.' : la TVA du pourboire rendu et de la vente reprise ('.$written['vat'].' pour '.round($tipVat + $soldVat, 2).')');

		}

		if($hasVat === FALSE) {
			$this->assertEquals(0.0, $written['vat'], $label.' : aucune TVA');
		}

	}

	/** Le remboursement importé au cahier de caisse comme l'écran le fait (`cash\SuggestionLib::import()`, source vente), et ses lignes. */
	private function importRefundInRegister(\selling\Sale $eSale, Payment $ePaymentRefund): \Collection {

		$eSale = \selling\SaleLib::getById($eSale['id']);
		$eSale['cItem'] = \selling\ItemLib::getBySale($eSale);

		\cash\SuggestionLib::importCreateFromRatios(new \cash\Cash([
			'register' => \cash\RegisterLib::getById($this->getRegister()['id']),
			'date' => \Clock::date(),
			'source' => \cash\Cash::SELL_SALE,
			'description' => 'Remboursement du décor',
			'sale' => $eSale,
			'payment' => $ePaymentRefund,
			'customer' => $eSale['customer'],
		]), $eSale, $ePaymentRefund, $this->getFinancialYear());

		// Les lignes validées s'importent au journal, qui ne lit que le règlement de chacune
		// (`preaccounting\FecCashLib::generateSellingLines()`)
		$eRegister = \cash\RegisterLib::getById($this->getRegister()['id']);

		\cash\CashLib::validateUntilDate($eRegister, \Clock::date());
		\preaccounting\ImportLib::do($this->getStructureAccounting(), 'cash', substr(\Clock::date(), 0, 7).'-01', \cash\RegisterLib::getById($eRegister['id']));

		$cCash = \cash\Cash::model()
			->select('type', 'amountIncludingVat', 'amountExcludingVat', 'vat', 'accountNumber', 'accountingHash')
			->wherePayment($ePaymentRefund)
			->getCollection();

		foreach($cCash as $eCash) {
			$this->assertDiffer(NULL, $eCash['accountingHash'], 'la ligne de caisse du remboursement s\'importe au journal');
			$this->assertDiffer(0.0, (float)$eCash['amountIncludingVat'], 'aucune ligne de caisse à zéro');
		}

		return $cCash;

	}

	private function getCashSigned(\cash\Cash $eCash): float {
		return ($eCash['type'] === \cash\Cash::DEBIT) ? $eCash['amountIncludingVat'] : -$eCash['amountIncludingVat'];
	}

	/** Ce que les lignes de caisse écrivent en 658 ou en 758. */
	private function getCashGap(\Collection $cCash): float {

		$gap = 0.0;

		foreach($cCash as $eCash) {
			if(in_array(substr((string)$eCash['accountNumber'], 0, 3), [\account\AccountSetting::CHARGES_OTHER_CLASS, \account\AccountSetting::PRODUCT_OTHER_CLASS], TRUE)) {
				$gap += $this->getCashSigned($eCash);
			}
		}

		return round($gap, 2);

	}

	/**
	 * Une pièce au statut « trop-perçu » dont le trop-perçu calculé est vide, nul ou négatif, comme la production en
	 * porte (prix ou montant réglé vide, statut resté après un changement de prix) : ni bouton, ni choix, et rien ne
	 * lève en chemin.
	 */
	public function testNoChoiceWithoutOverpayment(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$cases = [
			'vente sans prix' => ['priceIncludingVat' => NULL],
			'vente sans montant réglé' => ['paymentAmount' => NULL],
			'vente réglée au prix' => ['paymentAmount' => self::PRICE],
			'vente moins réglée que son prix' => ['paymentAmount' => self::PRICE - 15.50],
		];

		foreach($cases as $label => $values) {

			[$eSale] = $this->createOverpaidSale(TRUE);

			// Sans `SaleLib::update()` : le décor pose l'état incohérent que la production porte, que `build()` refuserait,
			// le statut de règlement restant « trop-perçu »
			\selling\Sale::model()->update($eSale, $values + ['paymentStatus' => \selling\Sale::OVERPAID]);

			$this->assertNoChoice($label, $this->getSale($eSale));

		}

		foreach(['facture réglée au prix' => self::PRICE, 'facture moins réglée que son prix' => self::PRICE - 15.50] as $label => $paymentAmount) {

			[$eInvoice] = $this->createOverpaidInvoice(TRUE);

			// Même décor que pour la vente, sur la facture
			\selling\Invoice::model()->update($eInvoice, ['paymentAmount' => $paymentAmount, 'paymentStatus' => \selling\Invoice::OVERPAID]);

			$this->assertNoChoice($label, $this->getDocument($eInvoice));

		}

	}

	private function assertNoChoice(string $label, \selling\Sale|\selling\Invoice $eDocument): void {

		$this->assertFalse($eDocument->acceptOverpaid(), $label.' : aucun choix proposé');

		OverpaidLib::fill($eDocument);

		$this->assertFalse($eDocument['overpaidAccept'], $label.' : la fiche ne propose rien');
		$this->assertEquals('', OverpaidUi::getButton($eDocument), $label.' : aucun bouton');

		$fw = new \FailWatch();

		OverpaidLib::update($eDocument, \selling\Sale::TIP);

		$this->assertTrue($fw->has(($eDocument instanceof \selling\Sale ? 'Sale' : 'Invoice').'::overpaidAllocation.locked'), $label.' : un choix forgé est refusé');
		$this->assertEquals(NULL, $this->getDocument($eDocument)['overpaidAllocation'], $label.' : rien n\'est écrit');

	}

	/**
	 * La somme choisie « à rendre » se rend par un second règlement négatif saisi sur la vente, comme le formulaire
	 * des règlements le poste : la vente passe payée, le choix reste et la fiche dit la somme rendue.
	 */
	public function testRefundRecordedOnTheSale(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS);

		[$eSale] = $this->createOverpaidSale(TRUE);

		OverpaidLib::update($eSale, \selling\Sale::REFUND);

		$eSale = $this->getSale($eSale);

		$this->assertTrue($eSale->acceptUpdatePayment(), 'les règlements de la vente se changent');

		// Le virement rapproché reste, le formulaire ne poste que les règlements qu'il peut remplacer
		$cPayment = new \Collection([new Payment([
			'method' => $this->getMethodCheck(),
			'amountIncludingVat' => -self::OVERPAID,
			'status' => Payment::PAID,
			'paidAt' => \Clock::date(),
		])]);

		$fw = new \FailWatch();

		PaymentTransactionLib::replaceCollection($eSale, $cPayment, state: PaymentTransactionLib::getState($eSale));

		$this->assertTrue($fw->ok(), 'le remboursement est accepté '.json_encode($fw->get()));

		$eSale = $this->getSale($eSale);

		$this->assertEquals(self::PRICE, (float)$eSale['paymentAmount'], 'les règlements soldent le prix');
		$this->assertEquals(\selling\Sale::PAID, $eSale['paymentStatus'], 'la vente est payée');
		$this->assertEquals(\selling\Sale::REFUND, $eSale['overpaidAllocation'], 'le choix reste');

		OverpaidLib::fill($eSale);

		$this->assertFalse($eSale['overpaidUndone'], 'rendre la somme ne défait pas le choix');
		$this->assertEquals(self::OVERPAID, $eSale['overpaidRefunded'], 'la fiche dit la somme rendue');

	}

	/** Rien n'est encore rendu : le récapitulatif demande de rendre toute la somme choisie. */
	public function testSummaryBeforeAnyRefund(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		[$eSale] = $this->createOverpaidSale(TRUE);

		OverpaidLib::update($eSale, \selling\Sale::REFUND);

		$this->assertEquals([s("À rembourser au client"), \util\TextUi::money(2.70)], $this->getSummaryRow($eSale), 'les 2,70 sont à rendre');

	}

	/** Une partie est rendue : le récapitulatif ne demande plus que le reste. */
	public function testSummaryAfterPartialRefund(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		[$eSale] = $this->createOverpaidSale(TRUE);

		OverpaidLib::update($eSale, \selling\Sale::REFUND);

		$this->createPayment($this->getSale($eSale), -1.70, $this->getMethodCheck());

		$this->assertEquals([s("À rembourser au client"), \util\TextUi::money(1.00)], $this->getSummaryRow($eSale), '1,70 rendu sur 2,70, il reste 1,00');

	}

	/** Un règlement reçu après le choix n'ajoute rien à la somme à rendre : le reste ne bouge pas. */
	public function testLaterPaymentKeepsTheRefundLeft(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		[$eSale] = $this->createOverpaidSale(TRUE);

		OverpaidLib::update($eSale, \selling\Sale::REFUND);

		$this->createPayment($this->getSale($eSale), -1.70, $this->getMethodCheck());
		$this->createPayment($this->getSale($eSale), 5.00, $this->getMethodCheck());

		$this->assertEquals(6.00, $this->getSale($eSale)->getOverpaid(), 'les 5,00 de plus sont écrits');
		$this->assertEquals([s("À rembourser au client"), \util\TextUi::money(1.00)], $this->getSummaryRow($eSale), '1,70 rendu sur les 2,70 choisis, il reste 1,00');

	}

	/** Tout est rendu, en deux fois ou au-delà du choix : le récapitulatif dit rendue la somme choisie, entière. */
	public function testSummaryAfterFullRefund(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		foreach(['en deux fois' => [1.70, 1.00], 'au-delà du choix' => [3.00]] as $label => $amounts) {

			[$eSale] = $this->createOverpaidSale(TRUE);

			OverpaidLib::update($eSale, \selling\Sale::REFUND);

			foreach($amounts as $amount) {
				$this->createPayment($this->getSale($eSale), -$amount, $this->getMethodCheck());
			}

			$this->assertEquals([s("Rendu au client"), \util\TextUi::money(2.70)], $this->getSummaryRow($eSale), $label.' : les 2,70 sont rendus');

		}

	}

	/** La facture dit le reste à rendre comme la vente, puis la somme entière une fois rendue. */
	public function testInvoiceSummaryFollowsRefunds(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		[$eInvoice] = $this->createOverpaidInvoice(TRUE);

		OverpaidLib::update($eInvoice, \selling\Sale::REFUND);

		$this->createPayment($this->getDocument($eInvoice), -1.70, $this->getMethodCheck());

		$this->assertEquals([s("À rembourser au client"), \util\TextUi::money(1.00)], $this->getSummaryRow($eInvoice), '1,70 rendu sur 2,70, il reste 1,00');

		$this->createPayment($this->getDocument($eInvoice), -1.00, $this->getMethodCheck());

		$this->assertEquals([s("Rendu au client"), \util\TextUi::money(2.70)], $this->getSummaryRow($eInvoice), 'le reste rendu, les 2,70 le sont');

	}

	/** Un pourboire, une cagnotte ou un écart n'ont rien à rendre : le récapitulatif dit la somme choisie. */
	public function testSummaryOfOtherChoices(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$labels = [
			\selling\Sale::TIP => s("Pourboire"),
			\selling\Sale::WALLET => s("Versé dans la cagnotte"),
			\selling\Sale::GAP => s("Écart de règlement"),
		];

		foreach($labels as $allocation => $label) {

			[$eSale] = $this->createOverpaidSale(TRUE);

			OverpaidLib::update($eSale, $allocation);

			$this->assertEquals([$label, \util\TextUi::money(2.70)], $this->getSummaryRow($eSale), $allocation.' : les 2,70 en entier');

		}

	}

	/** Un pourboire, une cagnotte ou un écart choisi après un premier remboursement ne prend que ce qui reste en trop. */
	public function testRefundBeforeOtherChoicesIsNotCovered(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$labels = [
			\selling\Sale::TIP => s("Pourboire"),
			\selling\Sale::WALLET => s("Versé dans la cagnotte"),
			\selling\Sale::GAP => s("Écart de règlement"),
		];

		foreach($labels as $allocation => $label) {

			[$eSale] = $this->createOverpaidSale(TRUE);

			$this->createPayment($this->getSale($eSale), -0.70, $this->getMethodCheck());

			OverpaidLib::update($this->getSale($eSale), $allocation);

			$this->assertEquals(2.00, (float)$this->getSale($eSale)['overpaidAllocationAmount'], $allocation.' : 0,70 rendu sur 2,70, le choix prend 2,00');
			$this->assertEquals([$label, \util\TextUi::money(2.00)], $this->getSummaryRow($eSale), $allocation.' : le récapitulatif dit les 2,00');

		}

	}

	/** L'écart automatique ne se choisit que si la structure tient sa comptabilité dans Ouvretaferme. */
	public function testGapNeedsAccounting(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		[$eSale] = $this->createOverpaidSale(TRUE);

		$eFeature = \structure\Structure::getConnected()->conf(\structure\Feature::class);

		// La configuration mémoïsée de la structure, que `Structure::hasAccounting()` relit : le décor la coupe le temps du
		// cas, sans l'écrire en base
		$eFeature['hasAccounting'] = FALSE;

		try {

			$this->assertFalse(OverpaidLib::acceptGap($this->getSale($eSale)), 'sans comptabilité, l\'écart ne se propose pas');

			$fw = new \FailWatch();

			OverpaidLib::update($this->getSale($eSale), \selling\Sale::GAP);

			$this->assertTrue($fw->has('Sale::overpaidAllocation.accounting'), 'un écart posté est refusé');
			$this->assertEquals(NULL, $this->getSale($eSale)['overpaidAllocation'], 'rien n\'est écrit');

			OverpaidLib::update($this->getSale($eSale), \selling\Sale::TIP);

			$this->assertEquals(\selling\Sale::TIP, $this->getSale($eSale)['overpaidAllocation'], 'les autres issues restent');

		} finally {
			$eFeature['hasAccounting'] = TRUE;
		}

		$this->assertTrue(OverpaidLib::acceptGap($this->getSale($eSale)), 'avec la comptabilité, l\'écart se propose');

	}

	/**
	 * Le compte que le panneau annonce sous l'écart est celui de l'import (`AccountLib::getGapAccountNumber()`) : 758 au
	 * seuil de rapprochement, 471 au-dessus en partie double, et 758 au livre des recettes quel que soit le montant.
	 */
	public function testGapAccountFollowsTheTenue(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$max = (float)\structure\Structure::getConnected()->conf(\account\Configuration::class)['reconciliationDifferenceAmountMax'];

		try {

			$this->setAccountingMode(\financialYear\FinancialYear::ACCOUNTING);
			$this->setAccountingType(\financialYear\FinancialYear::CASH);

			$this->assertEquals((string)\account\AccountSetting::PRODUCT_OTHER_CLASS, OverpaidLib::getGapAccountNumber($max), 'trésorerie en partie double, au seuil');
			$this->assertEquals((string)\account\AccountSetting::WAITING_ACCOUNT_SUBCLASS, OverpaidLib::getGapAccountNumber($max + 0.01), 'trésorerie en partie double, au-dessus du seuil');

			$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS);

			$this->assertEquals((string)\account\AccountSetting::PRODUCT_OTHER_CLASS, OverpaidLib::getGapAccountNumber($max), 'livre des recettes, au seuil');
			$this->assertEquals((string)\account\AccountSetting::PRODUCT_OTHER_CLASS, OverpaidLib::getGapAccountNumber($max + 0.01), 'livre des recettes, au-dessus du seuil');

		} finally {
			$this->setAccountingMode(\financialYear\FinancialYear::ACCOUNTING);
			$this->setAccountingType(\financialYear\FinancialYear::CASH);
		}

	}

	/** Avant la comptabilité, un règlement qui défait le choix l'efface, et la cagnotte versée est reprise. */
	public function testResetBeforeImport(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		[$eSale] = $this->createOverpaidSale(TRUE);

		OverpaidLib::update($eSale, \selling\Sale::WALLET);
		OverpaidLib::update($eSale, \selling\Sale::WALLET);

		$eCustomer = $eSale['customer'];

		$this->assertEquals(1, $this->countWallet($eSale, Wallet::IN_OVERPAID), 'un second envoi du même choix ne verse rien de plus');
		$this->assertEquals(self::OVERPAID, \selling\CustomerLib::getById($eCustomer['id'])['wallet'], 'la cagnotte reçoit le trop-perçu');

		$this->createPayment($this->getSale($eSale), -self::OVERPAID, $this->getMethodCheck());

		$eSale = $this->getSale($eSale);

		$this->assertEquals(NULL, $eSale['overpaidAllocation'], 'le choix défait s\'efface');
		$this->assertEquals(1, $this->countWallet($eSale, Wallet::OUT_OVERPAID), 'la cagnotte est reprise');
		$this->assertEquals(0.0, \selling\CustomerLib::getById($eCustomer['id'])['wallet'], 'la cagnotte revient à zéro');

	}

	/**
	 * Figé, le choix tient le prix et les règlements : les articles ne s'écrivent plus, la vente ne se facture pas, un
	 * remplacement de règlements par l'écran est refusé, et le client ne change pas sous une cagnotte versée.
	 */
	public function testFrozenGuards(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS);

		[$eSale, $ePayment] = $this->createOverpaidSale(TRUE);

		OverpaidLib::update($eSale, \selling\Sale::WALLET);

		$eSale = $this->getSale($eSale);

		$this->assertFalse($eSale->acceptUpdateCustomer(), 'le client ne change pas sous une cagnotte versée');
		$this->assertFalse($eSale->acceptGenerateCommonInvoice(), 'la vente au choix fait ne se facture pas');

		if($this->importPayment($ePayment, 'cagnotte') === NULL) {
			return;
		}

		// Sans `SaleLib::update()` : la vente revient confirmée, l'état où ses articles s'écrivent encore, pour que seul
		// le choix figé les ferme ; `build()` n'a ici aucune saisie à valider
		\selling\Sale::model()->update($eSale, ['preparationStatus' => \selling\Sale::CONFIRMED]);

		$eSale = $this->getSale($eSale);

		$this->assertTrue($eSale->isOverpaidAllocationFrozen(), 'le choix est figé');
		$this->assertFalse($eSale->acceptCreateItems(), 'aucun article ne s\'ajoute');

		$cItem = \selling\ItemLib::getBySale($eSale);

		$this->assertTrue($cItem->notEmpty(), 'la vente a ses articles');

		foreach($cItem as $eItem) {
			$this->assertFalse($eItem->acceptUpdate(), 'aucun article ne se modifie');
		}

		// La contre-épreuve : la même vente, sans choix, laisse écrire ses articles
		$eSaleOpen = clone $eSale;
		$eSaleOpen['overpaidAllocation'] = NULL;

		foreach($cItem as $eItem) {
			$eItem['sale'] = $eSaleOpen;
			$this->assertTrue($eItem->acceptUpdate(), 'sans choix, l\'article se modifie');
		}

		$state = PaymentTransactionLib::getState($eSale);

		// Le remboursement du trop-perçu, à côté du règlement rapproché qui reste
		$cPayment = new \Collection([new Payment([
			'method' => $this->getMethodCheck(),
			'amountIncludingVat' => -self::OVERPAID,
			'status' => Payment::PAID,
			'paidAt' => \Clock::date(),
		])]);

		$fw = new \FailWatch();

		PaymentTransactionLib::replaceCollection($eSale, $cPayment, state: $state);

		$this->assertTrue($fw->has('Payment::overpaidAllocationFrozen'), 'le remplacement qui défait le choix est refusé '.json_encode($fw->get()));
		$this->assertEquals(self::PAID, $this->getSale($eSale)['paymentAmount'], 'les règlements restent');

	}

	/** Annuler une vente dont la cagnotte a déjà été dépensée est refusé ; couverte, l'annulation la reprend. */
	public function testCancelTakesBackWallet(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		[$eSale] = $this->createOverpaidSale(TRUE);

		OverpaidLib::update($eSale, \selling\Sale::WALLET);

		$eCustomer = \selling\CustomerLib::getById($eSale['customer']['id']);

		WalletLib::create(new Wallet([
			'source' => Wallet::OUT_MANUAL,
			'customer' => $eCustomer,
			'structure' => $this->eStructure,
			'amount' => 2.00,
		]));

		$fw = new \FailWatch();

		$this->assertFalse(\selling\SaleLib::updatePreparationStatus($this->getSale($eSale), \selling\Sale::CANCELED), 'la cagnotte ne couvre plus ce qu\'elle a reçu');
		$this->assertTrue($fw->has('Sale::overpaidAllocation.cancelWallet'), 'le refus le dit');

		WalletLib::create(new Wallet([
			'source' => Wallet::IN_MANUAL,
			'customer' => $eCustomer,
			'structure' => $this->eStructure,
			'amount' => 2.00,
		]));

		$this->assertTrue(\selling\SaleLib::updatePreparationStatus($this->getSale($eSale), \selling\Sale::CANCELED), 'couverte, la vente s\'annule');
		$this->assertEquals(1, $this->countWallet($eSale, Wallet::OUT_OVERPAID), 'la cagnotte est reprise');
		$this->assertEquals(NULL, $this->getSale($eSale)['overpaidAllocation'], 'le choix s\'efface');

	}

	/**
	 * Une vente de 30,00 dont l'acompte de 20,00 est facturé, puis réglée 12,70 : le choix fait sur la vente la fermerait à
	 * la facture finale, seule à déduire l'acompte et à corriger sa taxe. Il se fait donc sur cette facture. La même vente
	 * sans facture d'acompte garde le choix.
	 */
	public function testInvoicedDepositChoosesOnTheFinalInvoice(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setWalletCustomerAccountNumber('4191');

		$eSaleWithout = $this->createSaleWithItems([[self::PRICE, 5.5]], withPayment: FALSE);
		$this->createPayment($eSaleWithout, 20.00, $this->getMethodTransfer());
		$this->createPayment($eSaleWithout, 12.70, $this->getMethodTransfer());

		$this->assertTrue($this->getSale($eSaleWithout)->acceptOverpaid(), 'sans facture d\'acompte, le trop-perçu se choisit sur la vente');

		$eSale = $this->createSaleWithItems([[self::PRICE, 5.5]], withPayment: FALSE);
		$this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $this->createPayment($eSale, 20.00, $this->getMethodTransfer())));
		$this->createPayment($eSale, 12.70, $this->getMethodTransfer());

		$this->assertEquals([\selling\Sale::OVERPAID, self::OVERPAID], [$this->getSale($eSale)['paymentStatus'], $this->getSale($eSale)->getOverpaid()], 'la vente a reçu 2,70 de trop');
		$this->assertFalse($this->getSale($eSale)->acceptOverpaid(), 'l\'acompte facturé, il ne se choisit plus sur la vente');

		$fw = new \FailWatch();
		OverpaidLib::update($this->getSale($eSale), \selling\Sale::TIP);

		$this->assertEquals(['Sale::overpaidAllocation.locked'], array_column($fw->get(), 1), 'un envoi gardé d\'un autre onglet est refusé');
		$this->assertEquals(NULL, $this->getSale($eSale)['overpaidAllocation'], 'aucun choix n\'est écrit');

		$eInvoice = $this->setInvoiceGenerated($this->createInvoice($eSale));
		$eInvoice['cPayment'] = PaymentTransactionLib::getAll($eInvoice);

		$this->assertEquals(10.00, (float)$eInvoice['netPriceIncludingVat'], 'la facture finale déduit l\'acompte');
		$this->assertEquals(self::OVERPAID, $eInvoice->getOverpaid(), 'elle porte le trop-perçu');
		$this->assertTrue($eInvoice->acceptOverpaid(), 'et le choix se fait sur elle');

		$fw = new \FailWatch();
		OverpaidLib::update($eInvoice, \selling\Sale::TIP);

		$this->assertEquals([], array_column($fw->get(), 1), 'le pourboire est accepté sur la facture');
		$this->assertEquals(\selling\Sale::TIP, \selling\InvoiceLib::getById($eInvoice['id'])['overpaidAllocation'], 'et il y est écrit');

	}

	/** Deux taux : le pourboire se répartit au prorata des hors taxes, le dernier taux prenant le reste. */
	/** Une vente qui porte un choix ne se facture plus, ni par son bouton ni par la facturation du client (l'API compris). */
	public function testChoiceKeepsTheSaleOutOfInvoices(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		[$eSale] = $this->createOverpaidSale(TRUE);
		$eCustomer = \selling\CustomerLib::getById($eSale['customer']['id']);

		$this->assertEquals(1, \selling\SaleLib::getAcceptedForInvoice($eCustomer, [$eSale['id']])->count(), 'sans choix, la vente se facture');

		OverpaidLib::update($eSale, \selling\Sale::GAP);

		$this->assertEquals(0, \selling\SaleLib::getAcceptedForInvoice($eCustomer, [$eSale['id']])->count(), 'avec un choix, la facturation du client l\'écarte');
		$this->assertFalse($this->getSale($eSale)->acceptGenerateCommonInvoice(), 'et son bouton aussi');

	}

	public function testTipByVatProrata(): void {

		$eSale = new \selling\Sale([
			'hasVat' => TRUE,
			'taxes' => \selling\Sale::INCLUDING,
			'vatByRate' => [
				['vatRate' => 5.5, 'amount' => 21.10, 'vat' => 1.10],
				['vatRate' => 20.0, 'amount' => 1.20, 'vat' => 0.20],
			],
		]);

		$tip = OverpaidLib::getTipByVat($eSale, 1.00);

		$this->assertEquals(1.00, round(array_sum(array_column($tip, 'amountIncludingVat')), 2), 'le pourboire est réparti en entier');
		$this->assertEquals(0.90, $tip['5.5']['amountExcludingVat'], 'à 5,5 %, la part des hors taxes');
		$this->assertEquals(0.05, $tip['5.5']['vat'], 'et sa taxe');
		$this->assertEquals(0.05, $tip['20']['amountIncludingVat'], 'le dernier taux prend le reste');

		$eSale['hasVat'] = FALSE;

		$this->assertEquals(['0' => ['vatRate' => 0.0, 'amountIncludingVat' => 1.00, 'amountExcludingVat' => 1.00, 'vat' => 0.0]], OverpaidLib::getTipByVat($eSale, 1.00), 'sans TVA, tout est hors taxes');

	}

	/**
	 * Les tenues d'un règlement : les quatre régimes, la comptabilité complète à l'engagement, puis la comptabilité
	 * complète en trésorerie.
	 */
	private function eachTenue(\Closure $scenario): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($scenario) {

			$this->setRegime($accountingMode);
			$this->setHasVat($hasVat);

			$isAccrual = ($accountingMode === \financialYear\FinancialYear::ACCOUNTING);
			$scenario($isAccrual, $accountingMode, $hasVat, ($isAccrual ? 'engagement' : 'livre des recettes').', '.($hasVat ? 'TVA' : 'sans TVA'));

		});

		$this->setAccountingMode(\financialYear\FinancialYear::ACCOUNTING);
		$this->setAccountingType(\financialYear\FinancialYear::CASH);
		$this->setHasVat(TRUE);

		$scenario(FALSE, \financialYear\FinancialYear::ACCOUNTING, TRUE, 'comptabilité complète en trésorerie');

	}

	/**
	 * Une vente de 30,00 réglée 32,70 par virement, rapproché d'un mouvement du jour, à un client dont la cagnotte est
	 * ouverte sur le compte 4191. Comme `addPaymentReconciled()` du décor : le règlement naît au prix, et n'est porté au
	 * trop-perçu qu'une fois rapproché, le rapprochement d'une vente déjà surpayée étant refusé.
	 *
	 * @return array{0: \selling\Sale, 1: Payment}
	 */
	private function createOverpaidSale(bool $hasVat, bool $twoRates = FALSE): array {

		$this->setWalletCustomerAccountNumber('4191');

		// À deux taux, le pourboire rendu se répartit entre eux : un taux seul ne distingue pas la part rendue du tout
		$items = $twoRates ?
			[[self::PRICE / 2, $hasVat ? 5.5 : 0.0], [self::PRICE / 2, $hasVat ? 20.0 : 0.0]] :
			[[self::PRICE, $hasVat ? 5.5 : 0.0]];

		$eSale = $this->createSaleWithItems($items, withPayment: FALSE);

		WalletLib::enable(\selling\CustomerLib::getById($eSale['customer']['id']), 0.0);

		$ePayment = $this->createPayment($eSale, self::PRICE, $this->getMethodTransfer());

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, self::PAID, 'Virement du décor'),
			'source' => \bank\Reconciliation::SALE,
			'payment' => $this->getPaymentForReconciliation($eSale, $ePayment),
			'sale' => \selling\SaleLib::getById($eSale['id']),
			'amount' => self::PAID,
		]));

		$ePayment = $this->getPaymentForReconciliation($eSale, $ePayment);
		$ePayment['amountIncludingVat'] = self::PAID;

		PaymentLib::update($ePayment, ['amountIncludingVat']);

		return [$this->getSale($eSale), PaymentLib::getById($ePayment['id'])];

	}

	/**
	 * Une facture de 30,00 réglée 32,70 par virement rapproché, datée du premier jour de l'exercice (`createInvoiceReconciled()`
	 * du décor).
	 *
	 * @return array{0: \selling\Invoice, 1: Payment}
	 */
	private function createOverpaidInvoice(bool $hasVat): array {

		$this->setWalletCustomerAccountNumber('4191');

		[$eInvoice, $ePayment] = $this->createInvoiceReconciled([[self::PRICE, $hasVat ? 5.5 : 0.0]], self::PAID);

		// Sans `InvoiceLib::update()` : le décor pose la facture générée, l'état où son règlement se change, sans
		// produire de PDF que le cas ne lit pas ; `build()` n'a ici aucune saisie à valider
		\selling\Invoice::model()->update($eInvoice, ['status' => \selling\Invoice::GENERATED]);

		$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);

		WalletLib::enable(\selling\CustomerLib::getById($eInvoice['customer']['id']), 0.0);

		$eInvoice['cPayment'] = PaymentTransactionLib::getAll($eInvoice);

		return [$eInvoice, $ePayment];

	}

	/** Le remboursement du trop-perçu par virement, rapproché d'un débit du jour. */
	private function createRefund(\selling\Sale|\selling\Invoice $eDocument, float $amount = self::OVERPAID): Payment {

		$isSale = ($eDocument instanceof \selling\Sale);
		$eDocument = $isSale ? \selling\SaleLib::getById($eDocument['id']) : \selling\InvoiceLib::getById($eDocument['id']);

		// Une pièce qui reste surpayée après le remboursement refuse un rapprochement (`Sale::acceptReconciliate()`) : ce
		// remboursement-là arrive par un webhook ou par le cahier, et le décor le rattache seulement à son mouvement. Lu
		// avant le règlement, que `createForTransaction()` reporte sur la pièce qu'on lui passe
		$isStillOverpaid = ($eDocument['paymentAmount'] - $amount > ($isSale ? $eDocument['priceIncludingVat'] : $eDocument['netPriceIncludingVat']));

		$ePayment = $this->createPayment($eDocument, -$amount, $this->getMethodTransfer());

		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -$amount, 'Remboursement du décor n°'.$ePayment['id']);

		if($isStillOverpaid) {
			PaymentTransactionLib::updateCashflow($this->getPaymentForReconciliation($eDocument, $ePayment), $eCashflow);
			return PaymentLib::getById($ePayment['id']);
		}

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $eCashflow,
			'source' => $isSale ? \bank\Reconciliation::SALE : \bank\Reconciliation::INVOICE,
			'payment' => $this->getPaymentForReconciliation($eDocument, $ePayment),
			'sale' => $isSale ? $eDocument : new \selling\Sale(),
			'invoice' => $isSale ? new \selling\Invoice() : $eDocument,
			'amount' => -$amount,
		]));

		return PaymentLib::getById($ePayment['id']);

	}

	/**
	 * Le règlement avec la vente que le rapprochement et `PaymentLib::update()` recalculent, comme
	 * `getPaymentForReconciliation()` du décor bancaire.
	 */
	private function getPaymentForReconciliation(\selling\Sale|\selling\Invoice $eDocument, Payment $ePayment): Payment {

		return PaymentTransactionLib::getAll($eDocument, Payment::getSelection() + [
			'sale' => \selling\Sale::getSelection(),
			'invoice' => \selling\Invoice::getSelection(),
		])->find(fn(Payment $e) => $e->is($ePayment), limit: 1, default: new Payment());

	}

	private function getDocument(\selling\Sale|\selling\Invoice $eDocument): \selling\Sale|\selling\Invoice {

		if($eDocument instanceof \selling\Sale) {
			return $this->getSale($eDocument);
		}

		$eDocument = \selling\InvoiceLib::getById($eDocument['id']);
		$eDocument['cPayment'] = PaymentTransactionLib::getAll($eDocument);

		return $eDocument;

	}

	/**
	 * Le libellé et le montant de la ligne du trop-perçu au récapitulatif de la pièce relue, sans le bouton qui change le
	 * choix.
	 *
	 * @return array<int, string>
	 */
	private function getSummaryRow(\selling\Sale|\selling\Invoice $eDocument): array {

		$eDocument = $this->getDocument($eDocument);

		OverpaidLib::fill($eDocument);

		preg_match_all('#<td[^>]*>(.*?)</td>#s', preg_replace('#<a .*?</a>#s', '', OverpaidUi::getSummaryRows($eDocument)), $cells);

		// Un pourboire ajoute sa TVA sous sa ligne, dans les mêmes cellules
		return array_map(trim(...), array_slice($cells[1], 0, 2));

	}

	private function getSale(\selling\Sale $eSale): \selling\Sale {

		$eSale = \selling\SaleLib::getById($eSale['id']);
		$eSale['cPayment'] = PaymentTransactionLib::getAll($eSale);

		return $eSale;

	}

	/** La pièce du règlement importé, NULL quand l'import n'a rien écrit. */
	private function importPayment(Payment $ePayment, string $label, string $type = 'sale'): ?array {

		$this->setAdminOnline();

		// À l'engagement la facture, datée du premier jour de l'exercice, s'écrit avant son règlement
		if($type === 'invoice') {
			\preaccounting\ImportLib::do($this->getStructureAccounting(), $type, substr($this->getFinancialYear()['startDate'], 0, 7).'-01', $this->getRegister());
		}

		\preaccounting\ImportLib::do($this->getStructureAccounting(), $type, substr(\Clock::date(), 0, 7).'-01', $this->getRegister());

		$hash = PaymentLib::getById($ePayment['id'])['accountingHash'];

		if($this->assertDiffer(NULL, $hash, $label.' : le règlement est importé') === FALSE) {
			return NULL;
		}

		return $this->aggregateOperations($hash);

	}

	/** Ce que la pièce a versé dans la cagnotte, moins ce qu'elle en a repris. */
	private function getWalletGiven(\selling\Sale|\selling\Invoice $eDocument): float {

		return round((float)Wallet::model()
			->whereSource('IN', [Wallet::IN_OVERPAID, Wallet::OUT_OVERPAID])
			->whereSale($eDocument, if: $eDocument instanceof \selling\Sale)
			->whereInvoice($eDocument, if: $eDocument instanceof \selling\Invoice)
			->getValue(new \Sql('SUM(amount)', 'float')), 2);

	}

	private function countWallet(\selling\Sale $eSale, string $source): int {

		return Wallet::model()
			->whereSale($eSale)
			->whereSource($source)
			->count();

	}

	/** La taxe collectée de la période, telle que la déclaration la relit. */
	private function getCollectedTax(): float {

		$search = \vat\VatLib::getSearchForPeriod(date('Y-m-01', strtotime(\Clock::date())), date('Y-m-t', strtotime(\Clock::date())));

		$total = 0.0;

		foreach(\vat\VatLib::getForCheck($this->eStructure, $search)['taxes'] as $byRate) {
			foreach($byRate as $tax) {
				$total += $tax['amount'];
			}
		}

		return round($total, 2);

	}

	/** L'assujettissement de la structure, écrit en base et relu par la structure connectée, qui le mémoïse. */
	private function setHasVat(bool $hasVat): void {

		// Sans build() : le décor pose un booléen déjà typé, il n'y a ni saisie ni borne à valider
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;

	}

}
?>
