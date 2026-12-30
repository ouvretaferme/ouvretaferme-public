<?php
namespace invoicing;

/**
 * La décimale d'un article de facture électronique s'écrit à la virgule, « 5,5 % » et « 3,5 kg », dans le PDF et dans le
 * tableau de l'approbation partielle, comme sur la fiche de la facture. Le PDF et l'approbation écrivaient le taux tel
 * que la base le rend, « 5.5 % ».
 *
 * Les lignes sont construites en mémoire, sans base : ni le régime comptable ni l'assujettissement n'y entrent.
 *
 * Lancement : dev/test package=invoicing file=LineDecimal
 */
class LineDecimalTest extends \Test {

	public function init(): void {

		// L'adresse du formulaire porte l'identifiant de la structure, et rien n'est lu en base
		\structure\Structure::setConnected(new \structure\Structure(['id' => PHP_INT_MAX]));

	}

	public function testTheVatRateTakesAComma(): void {

		$cases = [
			['5.5', 5.5, '5,5 %'],
			['deux décimales', 1.05, '1,05 %'],
			['un taux entier', 20.0, '20 %'],
			['le taux nul', 0.0, '0 %'],
			['un taux que l\'émetteur n\'a pas donné', NULL, ''],
		];

		foreach($cases as [$label, $vatRate, $expected]) {

			foreach($this->getCells(1.0, $vatRate) as $document => $cells) {
				$this->assertEquals($expected, $cells['vatRate'], $label.', '.$document);
			}

		}

	}

	public function testTheQuantityTakesAComma(): void {

		foreach($this->getCells(3.5, 5.5) as $document => $cells) {
			$this->assertEquals('3,5 kg', $cells['number'], $document);
		}

	}

	/**
	 * Le texte de la quantité et du taux, lu dans la colonne de chaque document : la dernière est celle du taux. L'approbation
	 * partielle montre les articles, qui se cochent, entre deux tableaux de montants.
	 */
	private function getCells(float $number, ?float $vatRate): array {

		$eLine = new Line([
			'id' => 1,
			'identifier' => '1',
			'subtype' => NULL,
			'name' => 'Article',
			'description' => '',
			'sellerIdentifier' => NULL,
			'buyerIdentifier' => NULL,
			'attributes' => [],
			'number' => $number,
			'packaging' => NULL,
			'unitCodeQuantity' => 'KGM',
			'numberCode' => NULL,
			'unitPriceExcludingVat' => 2.0,
			'netPriceExcludingVat' => $number * 2,
			'vatRate' => $vatRate,
			'isNotInRaw' => FALSE,
		]);

		$eInvoicing = new Invoicing([
			'id' => 1,
			'direction' => Invoicing::IN,
			'type' => 380,
			'profile' => Invoicing::FINAL,
			'hasVat' => TRUE,
			'pdpStatus' => NULL,
			'date' => '2026-12-01',
			'paymentDueDate' => NULL,
			'createdAt' => '2026-12-01 08:00:00',
			'priceExcludingVat' => 7.0,
			'vat' => 0.39,
			'vatByRate' => [],
			'priceIncludingVat' => 7.39,
			'netPriceIncludingVat' => 7.39,
			'paymentAmount' => NULL,
			'pdpPaymentAmount' => NULL,
			'paymentDepositAmount' => NULL,
			'pdpPaymentStatus' => NULL,
			'status' => Invoicing::SYNCHRONIZED,
			'depositsReference' => [],
			'allowances' => [],
			'charges' => [],
			'comment' => NULL,
			'amountDueForPayment' => 7.39,
			'buyer' => new \thirdParty\ThirdParty(),
			'seller' => new \thirdParty\ThirdParty(),
			'invoice' => new \selling\Invoice(),
			'raw' => [],
			'paymentStatus' => NULL,
			'cPayment' => new \Collection(),
			'cEvent' => new \Collection(),
			'cLine' => new \Collection([$eLine]),
		]);

		$rows = [
			'approbation partielle' => new EventUi()->add($eInvoicing, InvoicingSetting::STATUS_APPROVED_PARTIALLY, EventLib::getPartialApprovalAmounts($eInvoicing, [$eLine['id']]))->body,
			'PDF' => '<table><tbody>'.new \ReflectionMethod(PdfUi::class, 'getLineRows')->invoke(new PdfUi(), $eInvoicing, $eLine, TRUE).'</tbody></table>',
		];

		// Un article a la même suite de colonnes partout : quantité, prix unitaire, montant, taux
		return array_map(function(string $html): array {

			$document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
			$row = $document->querySelector('tbody tr:has([name="lines[]"])') ?? array_last([...$document->querySelectorAll('tbody tr')]);
			$cells = [...$row->querySelectorAll('td')];
			$getText = fn(\Dom\Element $cell): string => trim(preg_replace('/[\s\x{a0}\x{202f}]+/u', ' ', $cell->textContent));

			return ['number' => $getText($cells[count($cells) - 4]), 'vatRate' => $getText($cells[count($cells) - 1])];

		}, $rows);

	}

}
?>
