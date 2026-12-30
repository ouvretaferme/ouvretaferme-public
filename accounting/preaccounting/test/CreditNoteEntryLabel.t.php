<?php
namespace preaccounting;

/**
 * Le libellé des écritures d'un avoir de vente reste « Avoir sur vente n° » suivi du numéro de l'avoir, celui de
 * `\selling\SaleUi::getName()` : au règlement en trésorerie (`FecPaymentLib`), et à la suggestion du cahier de caisse
 * (`\cash\SuggestionLib`), que l'import recopie sur la ligne et que l'export écrit (`FecCashLib`). Les écrans nomment
 * l'avoir autrement (`SaleUi::getTitle()`), et ce titre n'entre pas dans les écritures : un libellé déjà exporté ne
 * change pas d'une année sur l'autre.
 *
 * Non joué : le libellé de la ligne de caisse d'un marché (`FecCashLib::generateMarketLines()`), qui nomme le marché
 * et non un avoir. Les deux méthodes n'y diffèrent que sur un marché de total négatif, que le décor ne sait pas poser.
 *
 * Le décor est celui des tests d'export, en trésorerie, sur la structure du décor : une vente, puis l'avoir d'une
 * unité de son article, réglé par un remboursement en espèces.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : php framework/lime.php -e dev dev/test package=preaccounting file=CreditNoteEntryLabel
 */
class CreditNoteEntryLabelTest extends FecFixtureTest {

	const ACCOUNTING_TYPE = \financialYear\FinancialYear::CASH;

	public function testPaymentEntryKeepsItsLabel(): void {

		[$eSaleCredit, $ePayment] = $this->createCreditNoteRefunded();

		$cPayment = \payment\Payment::model()
			->select(ResumeLib::getPaymentSelection())
			->whereId($ePayment['id'])
			->getCollection();

		[$fec, ] = new FecPaymentLib($this->getAccounts(), $cPayment)->generate();

		$this->assertLabels('Avoir sur vente n°'.$eSaleCredit['document'], $fec, 'le règlement de l\'avoir');

	}

	/**
	 * La suggestion du cahier porte le libellé, l'import le recopie sur la ligne (`SuggestionLib::import()`), et
	 * l'export l'écrit tel quel.
	 */
	public function testCashEntryKeepsItsLabel(): void {

		[$eSaleCredit, $ePayment] = $this->createCreditNoteRefunded();

		$eRegister = \cash\RegisterLib::getById($this->getRegister()['id']);

		$cSuggestion = \cash\SuggestionLib::getForSale($eRegister, \Clock::date(), \Clock::date())
			->find(fn($eSuggestion) => $eSuggestion['reference'] === $ePayment['id']);

		if($this->assertEquals(1, $cSuggestion->count(), 'le cahier propose le remboursement de l\'avoir') === FALSE) {
			return;
		}

		$this->assertEquals('Avoir sur vente n°'.$eSaleCredit['document'], $cSuggestion->first()['description'], 'la suggestion du cahier garde le libellé');

		$fw = new \FailWatch();

		\cash\SuggestionLib::import($eRegister, \cash\Cash::SELL_SALE, $ePayment['id']);
		\cash\CashLib::validateUntilDate($eRegister, \Clock::date());

		// L'import écrit une ligne par taux de la vente
		$cashIds = \cash\Cash::model()
			->wherePayment($ePayment)
			->getColumn('id');

		if($this->assertTrue($fw->ok() and $cashIds !== [], 'le remboursement entre au cahier : '.json_encode($fw->get())) === FALSE) {
			return;
		}

		foreach($cashIds as $cashId) {
			$this->assertLabels('Avoir sur vente n°'.$eSaleCredit['document'], $this->generateCash($this->getCashForFec($cashId)), 'la ligne du cahier de l\'avoir');
		}

	}

	private function assertLabels(string $expected, array $fec, string $what): void {

		if($this->assertTrue(count($fec) > 0, $what.' s\'exporte') === FALSE) {
			return;
		}

		foreach($fec as $line) {
			$this->assertEquals($expected, $line[FecLib::FEC_COLUMN_DESCRIPTION], $what.' garde le libellé, compte '.$line[FecLib::FEC_COLUMN_ACCOUNT_LABEL]);
		}

	}

	/**
	 * Une vente de 30 € à 5,5 %, puis l'avoir d'une unité de son article, comme le panneau de l'avoir le poste, et le
	 * remboursement de l'avoir en espèces, le mode du cahier du décor.
	 */
	private function createCreditNoteRefunded(): array {

		$eSale = $this->createSaleWithItems([[30.00, 5.5]], withPayment: FALSE);
		$eSale['cItem'] = \selling\ItemLib::getBySaleForCreditNote($eSale);

		$eItem = $eSale['cItem']->first();

		$input = [
			'deliveredAt' => $eSale['deliveredAt'],
			'preparationStatus' => \selling\Sale::DELIVERED,
		];

		foreach([
			'product' => '',
			'nature' => $eItem['nature'],
			'organic' => \product\Product::NO,
			'qualities' => [],
			'name' => $eItem['name'],
			'packaging' => '',
			'locked' => \selling\Item::PRICE,
			'unit' => '',
			'unitPrice' => $eItem['unitPrice'],
			'unitPriceDiscount' => '',
			'number' => 1.0,
			'price' => '',
			'vatRate' => $eItem['vatRate'],
		] as $property => $value) {
			$input[$property][$eItem['id']] = $value;
		}

		$fw = new \FailWatch();

		$eSaleCredit = \selling\SaleLib::buildCreditNote($eSale, $input);
		\selling\SaleLib::creditNote($eSaleCredit);

		$this->assertTrue($fw->ok(), 'l\'avoir s\'écrit : '.json_encode($fw->get()));

		// Le panneau de l'avoir ne poste pas le compte de vente, que l'export lit sur l'article comme sur ceux de la vente
		foreach(\selling\ItemLib::getBySale($eSaleCredit) as $eItemCredit) {
			$eItemCredit['sale'] = $eSaleCredit;
			$eItemCredit['accountNumber'] = self::ACCOUNT_SALE;
			\selling\ItemLib::update($eItemCredit, ['accountNumber']);
		}

		$eSaleCredit = \selling\SaleLib::getById($eSaleCredit['id']);

		$this->assertTrue($eSaleCredit->isCreditNote() and $eSaleCredit['duplicateOf']->is($eSale), 'témoin : un avoir de la vente');

		$ePayment = $this->createPayment($eSaleCredit, $eSaleCredit['priceIncludingVat']);

		return [\selling\SaleLib::getById($eSaleCredit['id']), $ePayment];

	}

}
?>
