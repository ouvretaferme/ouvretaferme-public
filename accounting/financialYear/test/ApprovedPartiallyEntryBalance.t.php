<?php
namespace financialYear;

/**
 * Le bilan d'entrée du premier exercice au réel qui suit un livre des recettes reprend les dettes et les créances des
 * factures électroniques par la même lecture que la clôture (`ClosingAccrualLib::getUnsettled()`) : un achat approuvé en
 * partie n'y est pas repris, même une fois payé, une vente l'est pour son montant.
 *
 * Ce bilan ne suit qu'un livre des recettes : des quatre régimes, il ne reste à parcourir que l'assujettissement à la TVA.
 *
 * Lancement : dev/test package=financialYear file=ApprovedPartiallyEntryBalance
 */
class ApprovedPartiallyEntryBalanceTest extends \invoicing\ApprovedPartiallyFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	public function testProposal(): void {

		if($this->requirePartner() === FALSE) {
			return;
		}

		$this->setAdminOnline();

		foreach([[1980, TRUE], [1984, FALSE]] as [$year, $hasVat]) {

			$label = $hasVat ? 'TVA : ' : 'sans TVA : ';

			[$eFinancialYearPrevious, $eFinancialYearNext] = $this->createYears($year);

			$this->setHasVat($eFinancialYearPrevious, $hasVat);
			$this->setHasVat($eFinancialYearNext, $hasVat);
			$this->assertHasVat($hasVat, [$eFinancialYearPrevious, $eFinancialYearNext], $label);

			$this->setClock($year.'-12-10 12:00:00');

			$expected = [];
			$cInvoicing = [];

			foreach([[self::INCLUDED, 120.00], [self::EXCLUDED + self::getDeadCases(), NULL]] as [$cases, $amount]) {
				foreach($cases as $case => $statusCodes) {
					$cInvoicing['achat, '.$case] = $this->addEvents($this->createInvoicingIn(120.00, 20.0, ['paymentAmount' => 0.0]), $statusCodes);
					$expected['achat, '.$case] = $amount;
				}
			}

			foreach(self::REFUSALS as $case => $status) {
				$cInvoicing['achat, '.$case] = $this->addRefusal($this->createInvoicingIn(120.00, 20.0, ['paymentAmount' => 0.0]), $status);
				$expected['achat, '.$case] = NULL;
			}

			$eInvoice = $this->createInvoice($this->createSaleWithItems([[120.00, $hasVat ? 20.0 : 0.0]], ['hasVat' => $hasVat], withPayment: FALSE));
			$cInvoicing['vente'] = $this->addEvents($this->createInvoicingSale($eInvoice), self::EXCLUDED['approuvée en partie']);
			$expected['vente'] = 120.00;

			$this->closePreviousYear($eFinancialYearPrevious);

			$cOperation = EntryBalanceLib::getProposal($eFinancialYearPrevious, $eFinancialYearNext)
				->find(fn(\journal\Operation $eOperation) => in_array($eOperation['entryRule'], [EntryBalanceLib::RULE_DEBT, EntryBalanceLib::RULE_RECEIVABLE], TRUE));

			$proposed = [];

			foreach($cInvoicing as $case => $eInvoicing) {
				$eOperation = $cOperation->find(fn(\journal\Operation $eOperation) => $eOperation['eInvoicing']->is($eInvoicing), limit: 1, default: new \journal\Operation());
				$proposed[$case] = $eOperation->empty() ? NULL : (float)$eOperation['amount'];
			}

			$this->assertEquals($expected, $proposed, $label.'les dettes et la créance reprises au bilan d\'entrée');

		}

	}

}
?>
