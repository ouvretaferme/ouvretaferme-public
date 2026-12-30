<?php
namespace preaccounting;

/**
 * Un abonnement sans facture, résilié : l'avoir de sa vente rend les livraisons annulées sans facture d'avoir, la vente
 * reste livrée, et le remboursement noté sur l'avoir entre en comptabilité comme tout règlement de vente, par sa banque
 * (`ResumeLib::filterPayments()`) ou par le cahier de caisse.
 *
 * Une somme entre au prorata de la pièce qu'elle règle, à 5,5 % :
 * - la souscription porte 240 - 240 / 1,055 = 12,51 € de TVA, les 80,00 € reçus 12,51 / 3 = 4,17 €, et 75,83 € hors taxes ;
 * - après trois paniers livrés, l'avoir porte 210 - 210 / 1,055 = 10,95 € de TVA, les 50,00 € rendus
 *   10,95 x 50 / 210 = 2,61 €, et 47,39 € hors taxes ;
 * - il reste 75,83 - 47,39 = 28,44 € de produit et 4,17 - 2,61 = 1,56 € de TVA, les 30,00 € des trois paniers.
 *
 * L'argent rendu par la banque au-delà de ce qui est à rendre garde sa pièce (`testTransferOverRefundLeft()`), quand le
 * panneau et l'API le refusent (`\pass\CreditNoteRefundLeftTest`).
 *
 * Ne sont pas joués : l'engagement (`PassCreditNoteAccrual`), un remboursement par carte, la clôture, et un avoir qui ne rend rien, que l'écran
 * des ventes sans règlement garde.
 *
 * Lancement : dev/test package=preaccounting file=PassCreditNoteNotInvoiced
 */
class PassCreditNoteNotInvoicedTest extends PassNotInvoicedFixtureTest {

	private const string DAY_PAID = '2026-10-05';
	private const string DAY_CANCELED = '2026-11-10';
	private const string DAY_REFUNDED = '2026-11-16';

	/** Débit moins crédit, banque comprise. */
	private const array REFUNDED = ['70' => 47.39, '44571' => 2.61, '512' => -50.00];
	private const array REMAINING = ['70' => -28.44, '44571' => -1.56, '512' => 30.00];

	/** Trois paniers livrés, 80,00 € importés avant la résiliation et 50,00 € rendus après elle, proposés une seule fois. */
	public function testDelivered(): void {

		if($this->prepare(['2026-10', '2026-11']) === FALSE) {
			return;
		}

		$eSale = $this->subscribe(3, self::DAY_PAID);
		$this->receive($eSale, self::INSTALLMENT, self::DAY_PAID);
		$this->import('sale', '2026-10');
		$this->assertBalances(self::RECEIVED, '80,00 € reçus');

		$eSaleCredit = $this->cancel($eSale, self::DAY_CANCELED);

		$this->assertEquals([-210.0, -10.95], [$eSaleCredit['priceIncludingVat'], $eSaleCredit['vat']], 'l\'avoir des 21 paniers annulés');

		$this->import('sale', '2026-11');
		$this->assertBalances(self::RECEIVED, 'l\'avoir seul n\'écrit rien');

		$this->refund($eSale, self::DAY_REFUNDED);
		$this->assertProposed('2026-11', [$eSale, $eSaleCredit], [], [-50.0], '50,00 € rendus, pas encore rapprochés');

		$this->reconcile($eSaleCredit);
		$this->assertProposed('2026-11', [$eSale, $eSaleCredit], [-50.0], [], '50,00 € rapprochés');

		$this->import('sale', '2026-11');
		$this->assertBalances(self::REMAINING, 'il reste les trois paniers livrés');

		foreach(['2026-10', '2026-11'] as $month) {
			$this->assertProposed($month, [$eSale, $eSaleCredit], [], [], 'tout importé');
			$this->import('sale', $month);
		}

		$this->assertBalances(self::REMAINING, 'import relancé');
		$this->assertDeclared(['2026-10' => [75.83, 4.17], '2026-11' => [-47.39, -2.61]], 'trois paniers livrés');

	}

	/**
	 * Rien de livré : les 80,00 € reçus sont rendus par la résiliation, et il ne reste ni produit ni taxe. Le règlement entre
	 * avec son remboursement, qu'il ait été importé avant la résiliation, seulement rapproché, ou rapproché après elle.
	 */
	public function testNothingDelivered(): void {

		foreach(['importé avant', 'rapproché avant', 'rapproché après'] as $case) {

			if($this->prepare(['2026-10', '2026-11']) === FALSE) {
				return;
			}

			$eSale = $this->subscribe(0, self::DAY_PAID);
			$this->note($eSale, self::INSTALLMENT, self::DAY_PAID);

			if($case !== 'rapproché après') {
				$this->reconcile($eSale);
			}

			if($case === 'importé avant') {
				$this->import('sale', '2026-10');
			}

			$eSaleCredit = $this->cancel($eSale, self::DAY_CANCELED);

			$this->assertEquals([-240.0, -80.0], [$eSaleCredit['priceIncludingVat'], $eSaleCredit['paymentAmount']], $case.' : l\'avoir de tout l\'abonnement rend les 80,00 €');

			if($case === 'rapproché après') {
				$this->reconcile($eSale);
			}

			$this->reconcile($eSaleCredit);

			$this->import('sale', '2026-10');
			$this->assertBalances(self::RECEIVED, $case.' : octobre', to: '2026-10-31');

			$this->import('sale', '2026-11');
			$this->assertBalances([], $case.' : il ne reste rien');
			$this->assertDeclared(['2026-10' => [75.83, 4.17], '2026-11' => [-75.83, -4.17]], $case);

		}

	}

	/**
	 * Reçus puis rendus sur la vente avant la résiliation, rien de livré : l'avoir de tout l'abonnement ne rend plus rien, et
	 * les deux règlements gardent leur mouvement de banque. Le second, importé après elle, entre encore.
	 */
	public function testRefundedBeforeCancel(): void {

		if($this->prepare(['2026-10', '2026-11']) === FALSE) {
			return;
		}

		$eSale = $this->subscribe(0, self::DAY_PAID);

		$ePayment = $this->receive($eSale, self::INSTALLMENT, self::DAY_PAID);
		$this->import('sale', '2026-10');

		$ePaymentRefund = $this->receive($eSale, -self::INSTALLMENT, '2026-11-03');

		$eSaleCredit = $this->cancel($eSale, self::DAY_CANCELED);

		$this->assertEquals([-240.0, 0.0], [$eSaleCredit['priceIncludingVat'], (float)$eSaleCredit['paymentAmount']], 'l\'avoir de tout l\'abonnement, sans remboursement');

		foreach([$ePayment, $ePaymentRefund] as $ePaymentOne) {

			$ePaymentAfter = \payment\PaymentLib::getById($ePaymentOne['id']);

			$this->assertEquals(
				[$ePaymentOne['cashflow']['id'], $ePaymentOne['paidAt'], $ePaymentOne['amountIncludingVat'], 1],
				[$ePaymentAfter['cashflow']['id'] ?? NULL, $ePaymentAfter['paidAt'], $ePaymentAfter['amountIncludingVat'], \bank\Reconciliation::model()->wherePayment($ePaymentOne)->count()],
				'le règlement de '.$ePaymentOne['amountIncludingVat'].' € garde son rapprochement'
			);

		}

		$this->import('sale', '2026-11');
		$this->assertBalances([], 'il ne reste rien');
		$this->assertDeclared(['2026-10' => [75.83, 4.17], '2026-11' => [-75.83, -4.17]], 'reçus puis rendus');

	}

	/**
	 * L'argent rendu par virement avant la résiliation, sans être noté : le virement du 30 décembre se rapproche de l'avoir de
	 * janvier, et le remboursement garde la date de la banque. Il entre en une seule pièce, de 2026, au produit et à la banque.
	 *
	 * Le mois où la taxe rendue est déclarée n'est pas jugé ici, l'avoir étant postérieur au remboursement.
	 */
	public function testTransferBeforeCreditNote(): void {

		if($this->prepare(['2026-12', '2027-01']) === FALSE) {
			return;
		}

		$operationLast = $this->getOperationLast();

		$eSale = $this->subscribe(3, '2026-12-07');
		$this->receive($eSale, self::INSTALLMENT, '2026-12-07');

		$eSaleCredit = $this->cancel($eSale, '2027-01-08');

		// Sans build() : le cas veut ce rapprochement-là, que le formulaire écrit à l'identique, et qui crée le règlement
		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createTransfer(-50.00, '2026-12-30'),
			'source' => \bank\Reconciliation::SALE,
			'sale' => $eSaleCredit,
			'amount' => -50.00,
			'paymentMethod' => $this->getMethodTransfer(),
		]));

		$this->assertEquals([['2026-12-30', -50.0]], \payment\Payment::model()
			->select(['paidAt', 'amountIncludingVat'])
			->whereSale($eSaleCredit)
			->getCollection()
			->makeArray(fn(\payment\Payment $ePayment) => [$ePayment['paidAt'], $ePayment['amountIncludingVat']]), 'le remboursement est du jour du virement');

		$this->import('sale', '2026-12');
		$this->import('sale', '2027-01');

		// Sans `assertBalances()`, qui juge aussi le compte de la taxe dans chaque période
		$this->assertEquals([
			['2026-12-07', -75.83, 80.00],
			['2026-12-30', 47.39, -50.00],
		], $this->readPieces($operationLast), 'une pièce par règlement, au jour de la banque');

	}

	/**
	 * 60,00 € virés au client pour 50,00 € à rendre : l'écran et l'API les refusent sur l'avoir, la banque les rapproche, sans
	 * quoi le mouvement resterait sans pièce. Le client doit alors 10,00 €, que la fiche de l'abonnement réclame.
	 *
	 * Les 60,00 € entrent en entier, avec 10,95 x 60 / 210 = 3,13 € de TVA, puis les 10,00 € réclamés une fois reçus, avec
	 * 12,51 x 10 / 240 = 0,52 €. Il reste alors le produit et la taxe des trois paniers, au centime.
	 */
	public function testTransferOverRefundLeft(): void {

		if($this->prepare(['2026-10', '2026-11']) === FALSE) {
			return;
		}

		$eSale = $this->subscribe(3, self::DAY_PAID);
		$this->receive($eSale, self::INSTALLMENT, self::DAY_PAID);

		$eSaleCredit = $this->cancel($eSale, self::DAY_CANCELED);

		$this->assertEquals([0.0, 50.0], $this->readSettled($eSale), 'témoin : rien à régler, 50,00 € à rendre');
		$this->assertFalse(\pass\PaymentLib::acceptCreditNoteRefund($eSaleCredit, -60.0), 'témoin : l\'écran et l\'API refusent 60,00 €');

		$this->setClock(self::DAY_REFUNDED.' 10:00:00');

		// Sans build() : le cas veut ce rapprochement-là, que le formulaire écrit à l'identique, et qui crée le règlement
		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createTransfer(-60.00, self::DAY_REFUNDED),
			'source' => \bank\Reconciliation::SALE,
			'sale' => $eSaleCredit,
			'amount' => -60.00,
			'paymentMethod' => $this->getMethodTransfer(),
		]));

		$this->assertEquals([-60.0], array_values(\payment\Payment::model()
			->select(['amountIncludingVat'])
			->whereSale($eSaleCredit)
			->whereStatus(\payment\Payment::PAID)
			->getCollection()
			->getColumn('amountIncludingVat')), 'les 60,00 € sont sur l\'avoir');
		$this->assertEquals([10.0, 0.0], $this->readSettled($eSale), 'le client doit 10,00 €, et plus rien n\'est à lui rendre');

		$this->import('sale', '2026-10');
		$this->import('sale', '2026-11');
		$this->assertBalances(['70' => -18.96, '44571' => -1.04, '512' => 20.00], '60,00 € rendus importés, la structure garde 20,00 €');

		$this->receive($eSale, 10.00, '2026-11-20');
		$this->import('sale', '2026-11');
		$this->assertBalances(['70' => -28.44, '44571' => -1.56, '512' => 30.00], '10,00 € reçus ensuite, il reste les trois paniers livrés');

	}

	/** L'avoir de décembre, l'argent rendu en janvier : 2026 garde les 80,00 € entiers, et 2027 porte ce qui est rendu. */
	public function testRefundedNextYear(): void {

		if($this->prepare(['2026-10', '2026-12', '2027-01']) === FALSE) {
			return;
		}

		$eSale = $this->subscribe(3, self::DAY_PAID);
		$this->receive($eSale, self::INSTALLMENT, self::DAY_PAID);
		$this->import('sale', '2026-10');

		$eSaleCredit = $this->cancel($eSale, '2026-12-10');
		$this->import('sale', '2026-12');

		$this->refund($eSale, '2027-01-12');
		$this->reconcile($eSaleCredit);
		$this->import('sale', '2027-01');

		$this->assertBalances(self::RECEIVED, 'en 2026', to: '2026-12-31');
		$this->assertBalances(self::REFUNDED, 'en 2027', from: '2027-01-01');
		$this->assertDeclared(['2026-10' => [75.83, 4.17], '2027-01' => [-47.39, -2.61]], 'rendu l\'année suivante');

	}

	/**
	 * Trois paniers livrés, 80,00 € reçus et 50,00 € rendus, dans les quatre régimes, la comptabilité étant de trésorerie : le
	 * livre des recettes n'écrit pas la banque, et sans TVA les 30,00 € qui restent sont tous du produit.
	 */
	public function testEachRegime(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$remaining = match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => $hasVat ? self::REMAINING : ['70' => -30.00, '512' => 30.00],
				\financialYear\FinancialYear::CASH_RECEIPTS => $hasVat ? ['70' => -28.44, '44571' => -1.56] : ['70' => -30.00],
			};

			if($this->prepare(['2026-10', '2026-11'], $accountingMode, $hasVat) === FALSE) {
				return;
			}

			$eSale = $this->subscribe(3, self::DAY_PAID, $hasVat);
			$this->receive($eSale, self::INSTALLMENT, self::DAY_PAID);
			$this->import('sale', '2026-10');

			$eSaleCredit = $this->cancel($eSale, self::DAY_CANCELED);
			$this->refund($eSale, self::DAY_REFUNDED);
			$this->reconcile($eSaleCredit);
			$this->import('sale', '2026-11');

			$this->assertBalances($remaining, $label.' : il reste les trois paniers livrés');

		});

	}

	/**
	 * Reçus et rendus en espèces : le cahier de caisse propose le remboursement de l'avoir et l'écrit en sortie, avec sa taxe.
	 * L'import de la banque ne le propose jamais, ni avant ni après.
	 */
	public function testCashDelivered(): void {

		if($this->prepare(['2026-10', '2026-11']) === FALSE) {
			return;
		}

		$eSale = $this->subscribe(3, self::DAY_PAID);
		$this->writeToRegister($this->note($eSale, self::INSTALLMENT, self::DAY_PAID, $this->getMethod()), [\cash\Cash::CREDIT, 80.00, 75.83, 4.17]);
		$this->import('cash', '2026-10', $this->getRegister());
		$this->assertBalances(['70' => -75.83, '44571' => -4.17, '5113' => 80.00], '80,00 € au cahier');

		$eSaleCredit = $this->cancel($eSale, self::DAY_CANCELED);
		$this->refund($eSale, self::DAY_REFUNDED, $this->getMethod());
		$this->assertProposed('2026-11', [$eSale, $eSaleCredit], [], [-50.0], '50,00 € rendus, pas encore au cahier');

		$this->writeToRegister($this->getRefundNoted($eSaleCredit), [\cash\Cash::DEBIT, 50.00, 47.39, 2.61]);
		$this->assertProposed('2026-11', [$eSale, $eSaleCredit], [], [], '50,00 € au cahier');

		$this->import('sale', '2026-11');
		$this->import('cash', '2026-11', $this->getRegister());

		$this->assertBalances(['70' => -28.44, '44571' => -1.56, '5113' => 30.00], 'il reste les trois paniers livrés');
		$this->assertDeclared(['2026-10' => [75.83, 4.17], '2026-11' => [-47.39, -2.61]], 'en espèces');

	}

	/** Rien de livré, reçus en espèces : le cahier écrit les 80,00 € et leur sortie, avant ou après la résiliation. */
	public function testCashNothingDelivered(): void {

		foreach(['au cahier avant' => TRUE, 'au cahier après' => FALSE] as $case => $isBefore) {

			if($this->prepare(['2026-10', '2026-11']) === FALSE) {
				return;
			}

			$eSale = $this->subscribe(0, self::DAY_PAID);
			$ePayment = $this->note($eSale, self::INSTALLMENT, self::DAY_PAID, $this->getMethod());

			if($isBefore) {
				$this->writeToRegister($ePayment, [\cash\Cash::CREDIT, 80.00, 75.83, 4.17]);
			}

			$eSaleCredit = $this->cancel($eSale, self::DAY_CANCELED, $this->getMethod());

			if($isBefore === FALSE) {
				$this->writeToRegister($ePayment, [\cash\Cash::CREDIT, 80.00, 75.83, 4.17]);
			}

			$this->writeToRegister($this->getRefundNoted($eSaleCredit), [\cash\Cash::DEBIT, 80.00, 75.83, 4.17]);

			$this->import('cash', '2026-10', $this->getRegister());
			$this->import('cash', '2026-11', $this->getRegister());

			$this->assertBalances(['70' => -75.83, '44571' => -4.17, '5113' => 80.00], $case.' : octobre', to: '2026-10-31');
			$this->assertBalances([], $case.' : il ne reste rien');

		}

	}

	/**
	 * Ce que la fiche de l'abonnement dit qu'il reste à régler, puis à rendre au client.
	 *
	 * @return array{0: float, 1: float}
	 */
	private function readSettled(\selling\Sale $eSale): array {

		$eSale = \selling\SaleLib::getById($eSale['id']);

		return [\pass\PaymentLib::getRemaining($eSale), \pass\PaymentLib::getOverpaid(\pass\PassLib::getById($eSale['pass']['id']), $eSale)];

	}

	/**
	 * Les pièces écrites après `$operationLast` au produit ou à la banque, par date : leur jour, puis le solde de l'un et de
	 * l'autre, débit moins crédit. Leurs autres comptes ne sont pas lus.
	 *
	 * @return array<array{string, float, float}>
	 */
	private function readPieces(int $operationLast): array {

		$cOperation = \journal\Operation::model()
			->select(['date', 'hash', 'accountLabel', 'type', 'amount'])
			->whereId('>', $operationLast)
			->sort(['date' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

		$pieces = [];

		foreach($cOperation as $eOperation) {

			$position = array_find_key([1 => '70', 2 => '512'], fn(string $account) => str_starts_with($eOperation['accountLabel'], $account));

			if($position === NULL) {
				continue;
			}

			// Une pièce coupée entre deux jours donne deux lignes
			$key = $eOperation['date'].' '.$eOperation['hash'];
			$amount = ($eOperation['type'] === \journal\Operation::DEBIT) ? $eOperation['amount'] : -$eOperation['amount'];

			$pieces[$key] ??= [$eOperation['date'], 0.0, 0.0];
			$pieces[$key][$position] = round($pieces[$key][$position] + $amount, 2);

		}

		return array_values($pieces);

	}

	private function getRefundNoted(\selling\Sale $eSaleCredit): \payment\Payment {

		return \payment\Payment::model()
			->select(\payment\Payment::getSelection())
			->whereSale($eSaleCredit)
			->get();

	}

	/** Le règlement que le cahier du décor propose, écrit et validé. `$expected` : son sens, son montant, hors taxe, sa taxe. */
	private function writeToRegister(\payment\Payment $ePayment, array $expected): void {

		$eRegister = \cash\RegisterLib::getById($this->getRegister()['id']);

		$cSuggestion = \cash\SuggestionLib::getForSale($eRegister, '2026-01-01', \Clock::date())
			->find(fn(\Element $eSuggestion) => $eSuggestion['reference'] === $ePayment['id']);

		$this->assertEquals(1, $cSuggestion->count(), 'le cahier propose les '.$ePayment['amountIncludingVat'].' €');

		\cash\SuggestionLib::import($eRegister, \cash\Cash::SELL_SALE, $ePayment['id']);
		\cash\CashLib::validateUntilDate($eRegister, \Clock::date());

		$this->assertEquals([$expected], \cash\Cash::model()
			->select(['type', 'amountIncludingVat', 'amountExcludingVat', 'vat'])
			->wherePayment($ePayment)
			->getCollection()
			->makeArray(fn(\cash\Cash $eCash) => [$eCash['type'], $eCash['amountIncludingVat'], $eCash['amountExcludingVat'], $eCash['vat']]), 'les '.$ePayment['amountIncludingVat'].' € au cahier');

	}

}
?>
