<?php
namespace preaccounting;

/**
 * Une finale de décembre 2026 dont aucun règlement ne porte la reprise des acomptes, réglés et importés en mai : la vente
 * est de 165,50 TTC, 150,00 HT, et ses acomptes de 99,30 (`DUE`) ou du tout (`COVERED`).
 */
abstract class TakeoverFixtureTest extends PaperDepositFixtureTest {

	protected const array DUE = [66.20, 33.10];
	protected const array COVERED = [66.20, 99.30];

	/** Le compte retiré à l'article, que l'étape des comptes lui rend. */
	protected string $accountNumber;

	protected function play(bool $hasVat, array $kinds, bool $isFinalElectronic, array $amounts, bool $isAccountMissing = FALSE): \selling\Invoice|\invoicing\Invoicing {

		$this->setClock('2026-05-10 12:00:00');
		$eSale = $this->createSold($hasVat);

		foreach($amounts as $key => $amount) {
			$this->createDeposit($eSale, $amount, $kinds[$key]);
		}

		$this->import('2026-05-01');

		$eDocumentFinal = $this->createFinal($eSale, $isFinalElectronic);

		if($isAccountMissing) {
			$eItem = \selling\Item::model()->select(['id', 'accountNumber'])->whereSale($eSale)->sort(['id' => SORT_ASC])->getCollection()->first();
			$this->accountNumber = $eItem['accountNumber'];
			\selling\Item::model()->whereId($eItem['id'])->update(['accountNumber' => NULL]);
		}

		return $eDocumentFinal;

	}

	/**
	 * Une vente de 165,50 TTC à `$vatRate` dont l'acompte de mai est importé, puis `$paidOnSale` réglés sur la vente, et sa
	 * finale de décembre, 105,50 à 5,5 % et 60,00 à 20 %, chaque montant multiplié par `$factor`.
	 *
	 * @param $items Les articles de la vente à la finale
	 * @param $beforeFinal Ce que le cas lit avant que la finale existe
	 */
	protected function playRateChanged(float $deposit, float $factor = 1.0, float $vatRate = 5.5, float $paidOnSale = 0.0, bool $isElectronic = FALSE, ?\Closure $beforeFinal = NULL, array $items = [[105.50, 5.5], [60.00, 20.0]]): \selling\Invoice|\invoicing\Invoicing {

		$this->setClock('2026-05-10 12:00:00');
		$eSale = $this->createSaleWithItems([[165.50 * $factor, $vatRate]], ['hasVat' => TRUE], withPayment: FALSE);
		$this->createDeposit($eSale, round($deposit * $factor, 2), $isElectronic);
		$this->import('2026-05-01');

		if($paidOnSale !== 0.0) {
			$this->paySale($eSale, $paidOnSale);
			$this->import('2026-05-01', 'sale');
		}

		if($beforeFinal !== NULL) {
			$beforeFinal();
		}

		$this->setClock('2026-12-20 12:00:00');
		$this->replaceItems($eSale, array_map(fn(array $item) => [$item[0] * $factor, $item[1]], $items));

		return $this->createFinal($eSale, $isElectronic);

	}

	/**
	 * Une vente de 120,00 à 5,5 % dont le premier acompte est importé, passée tout entière à 20 % avant le second et la finale.
	 *
	 * @param $items Les articles de la vente aux acomptes
	 * @param $isGoneBetween FALSE pour que tous les acomptes gardent ces taux, et que la finale seule passe à 20 %
	 */
	protected function playRateGone(array $deposits, bool $isElectronic = FALSE, array $items = [[120.00, 5.5]], bool $isGoneBetween = TRUE): \selling\Invoice|\invoicing\Invoicing {

		$this->setClock('2026-05-10 12:00:00');
		$eSale = $this->createSaleWithItems($items, ['hasVat' => TRUE], withPayment: FALSE);

		foreach($deposits as $key => $deposit) {

			if($key > 0 and $isGoneBetween) {
				$this->replaceItems($eSale, [[120.00, 20.0]]);
			}

			$this->createDeposit($eSale, $deposit, $isElectronic);

		}

		$this->import('2026-05-01');

		if(count($deposits) === 1 or $isGoneBetween === FALSE) {
			$this->replaceItems($eSale, [[120.00, 20.0]]);
		}

		return $this->createFinal($eSale, $isElectronic);

	}

	/** Les articles de la vente, remplacés par d'autres. */
	protected function replaceItems(\selling\Sale $eSale, array $items): void {

		$cItemBefore = \selling\Item::model()->select(\selling\Item::getSelection())->whereSale($eSale)->getCollection();
		$this->createItems(\selling\SaleLib::getById($eSale['id']), $items);

		foreach($cItemBefore as $eItem) {
			\selling\ItemLib::delete($eItem);
		}

	}

	/** Les tenues d'une structure redevable. */
	protected function eachVatKeeping(\Closure $scenario): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode, string $accountingType) use($scenario) {
			if($hasVat) {
				$scenario($label, $accountingType === \financialYear\FinancialYear::ACCRUAL);
			}
		});

	}

	protected function payPaperFinal(\selling\Invoice $eDocumentFinal, float $amount): void {

		$ePayment = $this->createPayment(\selling\InvoiceLib::getById($eDocumentFinal['id']), $amount, $this->getMethodTransfer());
		$this->reconcilePayment($eDocumentFinal, $ePayment, $amount);

	}

	/** La déclaration déposée d'une période, avec les écritures qu'elle prend. */
	protected function declare(string $from, string $to, string $cerfa = \vat\Declaration::CA3, array $values = []): \vat\Declaration {

		// Hors build() : saveCerfa() tire le formulaire de l'exercice et calcule ses cases, quand le cas ne mesure que les
		// écritures prises
		$eDeclaration = new \vat\Declaration($values + [
			'financialYear' => \financialYear\FinancialYearLib::getByDate($from),
			'from' => $from,
			'to' => $to,
			'limit' => $to,
			'cerfa' => $cerfa,
			'cerfaYear' => (int)substr($from, 0, 4),
			'data' => ['0010' => 0],
			'status' => \vat\Declaration::DRAFT,
		]);

		\vat\Declaration::model()->insert($eDeclaration);
		\vat\DeclarationLib::declare($eDeclaration);

		return $eDeclaration;

	}

	protected function createSold(bool $hasVat): \selling\Sale {
		return $this->createSaleWithItems([[105.50, $hasVat ? 5.5 : 0.0], [60.00, $hasVat ? 20.0 : 0.0]], ['hasVat' => $hasVat], withPayment: FALSE);
	}

	protected function createFinal(\selling\Sale $eSale, bool $isElectronic): \selling\Invoice|\invoicing\Invoicing {

		$this->setClock('2026-12-20 12:00:00');

		return $isElectronic ? $this->createElectronicFinal($eSale) : $this->setInvoiceGenerated($this->createInvoice(\selling\SaleLib::getById($eSale['id'])));

	}

	protected function structure(): \structure\Structure {

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);
		$eStructure = $this->getStructureAccounting();
		$eStructure['eFinancialYear'] = \financialYear\FinancialYearLib::getByDate('2026-12-20');

		return $eStructure;

	}

}
?>
