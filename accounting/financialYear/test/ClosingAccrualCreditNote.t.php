<?php
namespace financialYear;

/**
 * Un avoir émis passé par la plateforme, au dernier jour d'un exercice en trésorerie : ce que la clôture constate de lui,
 * et ce que le bilan d'entrée qui suit un livre des recettes en reprend. Les deux lisent
 * `ClosingAccrualLib::getUnsettled()`.
 *
 * Ses totaux sont positifs (type 381) et ses remboursements négatifs, comme sur sa facture de vente. Ce qui reste dû au
 * client est le total moins ce qui lui a été rendu : lus chacun dans leur signe, les deux s'ajoutaient, et un avoir
 * remboursé ressortait pour son montant entier.
 *
 * L'avoir du cas vaut 120,00 à 20 %. Il diminue la créance sur le client, donc chaque montant attendu est négatif.
 *
 * Lancement : dev/test package=financialYear file=ClosingAccrualCreditNote
 */
class ClosingAccrualCreditNoteTest extends EntryBalanceBookFixtureTest {

	private const AMOUNT = 120.00;

	/**
	 * La clôture constate ce qui reste à rembourser au dernier jour. Un remboursement passé en banque après lui prouve
	 * que l'avoir était dû : il arrive coché.
	 */
	public function testClosing(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setCashWithVat();

		$dateAfter = date('Y-m-d', strtotime($this->getFinancialYear()['endDate'].' +5 days'));

		foreach([
			'non remboursé' => [[], [-100.00, -20.00, -120.00, FALSE]],
			'remboursé en partie' => [[[48.00, '']], [-60.00, -12.00, -72.00, FALSE]],
			'remboursé en partie, puis pour le reste après la clôture' => [[[48.00, ''], [72.00, $dateAfter]], [-60.00, -12.00, -72.00, TRUE]],
			'remboursé en entier après la clôture' => [[[120.00, $dateAfter]], [-100.00, -20.00, -120.00, TRUE]],
			'remboursé en entier' => [[[120.00, '']], NULL],
			'remboursé en deux fois' => [[[48.00, ''], [72.00, '']], NULL],
		] as $label => [$refunds, $expected]) {

			$eInvoicing = $this->createCreditNote();

			foreach($refunds as [$amount, $date]) {
				$this->refundInvoicing($eInvoicing, $amount, $date);
			}

			$candidate = $this->getCandidate($eInvoicing);

			$this->assertEquals(
				$expected,
				($candidate === NULL) ? NULL : [$candidate['amountExcludingVat'], $candidate['vat'], $candidate['amountIncludingVat'], $candidate['isChecked']],
				$label.' : HT, TVA, TTC et coche'
			);

		}

	}

	/**
	 * Chaque remboursement compte pour lui-même, même quand un règlement positif rend leur total positif : 72,00 notés en
	 * positif et 48,00 remboursés rendent les 120,00. Sous un total négatif, un règlement positif est une somme reçue, à
	 * rendre avec l'avoir : la part due reste bornée à l'avoir. Le dernier cas force en base un montant réglé contraire à
	 * son seul règlement.
	 */
	public function testClosingMixedSigns(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setCashWithVat();

		foreach([
			'72,00 en positif, puis 48,00 remboursés' => [[72.00, -48.00], NULL, NULL],
			'48,00 remboursés, puis 72,00 en positif' => [[-48.00, 72.00], NULL, NULL],
			'48,00 reçus, puis 72,00 remboursés' => [[48.00, -72.00], NULL, -96.00],
			'120,00 remboursés, puis 24,00 reçus' => [[-120.00, 24.00], NULL, -24.00],
			'ancien remboursement positif' => [[120.00], NULL, NULL],
			'120,00 remboursés, 48,00 en positif dans la pièce' => [[-120.00], 48.00, NULL],
		] as $label => [$amounts, $paymentAmount, $expected]) {

			$eInvoicing = $this->createCreditNote();

			foreach($amounts as $amount) {
				$this->createPaymentOnInvoicing($eInvoicing, $amount, $this->createCashflowOnBankAccount(($amount < 0.0) ? \bank\Cashflow::DEBIT : \bank\Cashflow::CREDIT, $amount, 'Virement du décor'));
			}

			if($paymentAmount !== NULL) {
				// Sans Lib : aucun geste du produit n'écrit un montant réglé contraire aux règlements
				\invoicing\Invoicing::model()->update($eInvoicing, ['paymentAmount' => $paymentAmount]);
			}

			$this->assertEquals($expected, $this->getCandidate($eInvoicing)['amountIncludingVat'] ?? NULL, $label);

		}

	}

	/**
	 * Un avoir dont la structure est l'acheteuse, reçu ou émis en auto-facturation, se réduit de ce que le fournisseur a
	 * rendu. Un règlement négatif ne rend rien : l'avoir reste dû en entier.
	 */
	public function testReceived(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setAccountingMode(FinancialYear::ACCOUNTING);
		$this->setAccountingType(FinancialYear::CASH);

		foreach([[381, \invoicing\Invoicing::IN], [261, \invoicing\Invoicing::OUT]] as [$type, $direction]) {

			foreach([[NULL, -120.00], [48.00, -72.00], [120.00, NULL], [-48.00, -120.00], [-120.00, -120.00]] as [$amount, $expected]) {

				$eInvoicing = $this->createInvoicingIn(self::AMOUNT, 20.0, ['type' => $type, 'direction' => $direction]);

				if($amount !== NULL) {
					$this->createPaymentOnInvoicing($eInvoicing, $amount, $this->createCashflowOnBankAccount(($amount < 0.0) ? \bank\Cashflow::DEBIT : \bank\Cashflow::CREDIT, $amount, 'Virement du décor'));
				}

				$this->assertEquals($expected, $this->getCandidate($eInvoicing)['amountIncludingVat'] ?? NULL, $type.' '.$direction.', réglé de '.($amount ?? 0.0));

			}

		}

	}

	/**
	 * Le bilan d'entrée qui suit un livre reprend au crédit du 411 ce qui reste à rembourser, sa TVA au débit du 44588,
	 * et le compte de l'exploitant prend l'écart. Remboursé en entier, l'avoir n'y est pas.
	 */
	public function testEntryBalance(): void {

		$this->setAdminOnline();

		$year = 1984;

		foreach([
			'non remboursé' => [NULL, 120.00, 20.00],
			'remboursé en partie' => [48.00, 72.00, 12.00],
			'remboursé en entier' => [120.00, 0.0, 0.0],
		] as $label => [$refund, $third, $vat]) {

			[$eFinancialYearPrevious, $eFinancialYearNext] = $this->createYears($year);

			$this->setHasVat($eFinancialYearPrevious);

			$this->setClock($year.'-12-10 12:00:00');

			$eInvoicing = $this->createCreditNote();

			if($refund !== NULL) {
				$this->refundInvoicing($eInvoicing, $refund);
			}

			$this->closePreviousYear($eFinancialYearPrevious);

			$cOperation = EntryBalanceLib::getProposal($eFinancialYearPrevious, $eFinancialYearNext);

			$cOperationThird = $cOperation->find(fn($eOperation) => str_starts_with($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS));
			$cOperationVat = $cOperation->find(fn($eOperation) => str_starts_with($eOperation['accountLabel'], \account\AccountSetting::VAT_SELL_PENDING_CLASS));

			$this->assertEquals(
				($refund === self::AMOUNT) ? [[], []] : [[[\journal\Operation::CREDIT, $third]], [[\journal\Operation::DEBIT, $vat]]],
				[
					$cOperationThird->makeArray(fn($eOperation) => [$eOperation['type'], $eOperation['amount']]),
					$cOperationVat->makeArray(fn($eOperation) => [$eOperation['type'], $eOperation['amount']]),
				],
				$label.' : le 411 et le 44588'
			);

			$this->openFinancialYear($eFinancialYearPrevious, $eFinancialYearNext, EntryBalanceLib::buildCorrections($eFinancialYearPrevious, $eFinancialYearNext, $this->getBankInput($cOperation)));

			$this->assertTrue(FinancialYearLib::isBalanced($eFinancialYearNext), $label.' : l\'exercice ouvert est équilibré');
			$this->assertEquals(round($third - $vat, 2), $this->getBalance($eFinancialYearNext, '108'), $label.' : le compte de l\'exploitant prend l\'écart, au débit');

			$year += 4;

		}

	}

	private function setCashWithVat(): void {

		$this->setAccountingMode(FinancialYear::ACCOUNTING);
		$this->setAccountingType(FinancialYear::CASH);
		$this->setVatChargeability(\structure\Configuration::DEBIT);

		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => TRUE]);

		\structure\Structure::getConnected()->conf()['hasVat'] = TRUE;

	}

	private function createCreditNote(): \invoicing\Invoicing {

		$eSale = $this->createSaleWithItems([[-1 * self::AMOUNT, 20.0]], ['hasVat' => TRUE], withPayment: FALSE);

		return $this->createInvoicingCreditNote($this->createInvoice($eSale));

	}

	/** La candidate de la pièce du cas, ou NULL quand elle n'est pas proposée. */
	private function getCandidate(\invoicing\Invoicing $eInvoicing): ?array {

		$eStructure = $this->getStructureAccounting();
		$eFinancialYear = $this->getFinancialYear();

		foreach(ClosingAccrualLib::getCandidates($eStructure, $eFinancialYear, \account\AccountLib::deferred($eStructure, $eFinancialYear)) as $candidate) {

			if($candidate['source'] === ClosingAccrualLib::SOURCE_INVOICING and $candidate['id'] === $eInvoicing['id']) {
				return $candidate;
			}

		}

		return NULL;

	}

	/** Le solde d'une classe de comptes sur un exercice, débit positif. */
	private function getBalance(FinancialYear $eFinancialYear, string $class): float {

		$cOperation = \journal\Operation::model()
			->select(['type', 'amount'])
			->whereFinancialYear($eFinancialYear)
			->whereAccountLabel('LIKE', $class.'%')
			->getCollection();

		return round($cOperation->reduce(fn($eOperation, float $balance) => $balance + (($eOperation['type'] === \journal\Operation::DEBIT) ? 1 : -1) * $eOperation['amount'], 0.0), 2);

	}

}
?>
