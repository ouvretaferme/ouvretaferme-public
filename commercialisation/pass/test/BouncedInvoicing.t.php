<?php
namespace pass;

/**
 * Le chèque revenu impayé d'un abonnement résilié dont la facture est partie en facture électronique : 80 € reçus pour
 * 30 € dus, et 20 € seulement rendus sur les 50 € en trop, ce qui laisse son panneau de règlement ouvert. Le chèque ne s'y
 * retire pas, il laisserait moins de reçu que de rendu (`\payment\PaymentTransactionLib::getRefundsBefore()`).
 *
 * La vente et la facture non envoyée, où il se retire, sont dans `BouncedAfterRefund.t.php`. La finale soldée, dont le
 * panneau reste fermé, est dans `\invoicing\FinalSettledInvoicingTest`.
 *
 * Aucune plateforme n'est appelée (`RefundCashedFixtureTest`).
 *
 * Lancement : dev/test package=pass file=BouncedInvoicing
 */
class BouncedInvoicingTest extends RefundCashedFixtureTest {

	public function testWithdrawnRefused(): void {

		$eInvoicing = $this->createPartRefunded();
		$input = $this->readPanelForm($this->renderPaymentPanel($eInvoicing));

		$this->assertEquals([[80.0], 80.0], [$this->readAmounts($eInvoicing), (float)$input['amountIncludingVat'][0]], 'témoin : le chèque est sur la facture électronique, et son panneau le propose');

		foreach(self::FIELDS as $property) {
			unset($input[$property][0]);
		}

		$action = $this->runPage('invoicing/invoicing', '/@/invoicing/invoicing:doUpdatePaymentCollection', 'POST', ['id' => $eInvoicing['id'], 'structure' => $this->eStructure['id']] + $input);

		$this->assertEquals(
			[['Payment::passPartial', 'Un abonnement est réglé pour son montant entier, ou par échéances entières s\'il est réglé en plusieurs fois.']],
			$this->readPanelRefusal($action),
			'le chèque retiré'
		);
		$this->assertEquals([80.0], $this->readAmounts($eInvoicing), 'il reste sur la facture électronique');

	}

	// La facture électronique d'un abonnement résilié après trois livraisons de 10 €, 80 € reçus, puis 20 € rendus sur l'avoir
	private function createPartRefunded(): \invoicing\Invoicing {

		$eOffer = $this->createOffer(['type' => Offer::COUNT, 'deliveries' => 24, 'price' => 240.0], [$this->getProduct()['id'] => 1]);
		$ePass = $this->subscribe($eOffer, ['startAt' => NULL, 'payments' => 3], invoiced: FALSE);

		$this->pay(\selling\SaleLib::getById($ePass['sale']['id']), 80.0);

		$cDeliveryDone = $this->getDeliveries($ePass)->find(fn(Delivery $eDelivery) => $eDelivery['position'] <= 3);

		foreach($cDeliveryDone as $eDelivery) {
			$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : une livraison faite');
		}

		self::createInvoices($ePass['sale']);
		$this->assertTrue(PassLib::cancel(new Pass(['id' => $ePass['id'], 'canceledReason' => 'Déménagement', 'cancelEnd' => $cDeliveryDone->last()['id']])), 'décor : résilié');

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);
		$eInvoice = $this->generate($eSale);

		$this->pay($this->generate(PaymentLib::getCreditNotes($eSale)->first()), -20.0);

		$this->assertEquals(60.0, PaymentLib::getPaid($eSale), 'témoin : 80 € reçus, 20 € rendus');

		return $this->send($eInvoice);

	}

	// La facture d'une vente, posée générée. Celle d'un avoir attend le numéro de celle qu'il corrige
	private function generate(\selling\Sale $eSale): \selling\Invoice {

		self::setGenerated(\selling\InvoiceLib::getById($eSale['invoice']['id']));

		return \selling\InvoiceLib::getById($eSale['invoice']['id']);

	}

	// Un règlement noté sur la vente de l'abonnement, ou sur la facture de son avoir
	private function pay(\Element $e, float $amount): void {

		\payment\PaymentTransactionLib::addCollection($e, new \Collection([
			new \payment\Payment([
				'method' => $this->getTransfer(),
				'amountIncludingVat' => $amount,
				'status' => \payment\Payment::PAID,
				'paidAt' => \Clock::date(),
			])
		]));

	}

	private function readAmounts(\invoicing\Invoicing $eInvoicing): array {
		return \payment\PaymentTransactionLib::getAll($eInvoicing)->makeArray(fn(\payment\Payment $ePayment) => $ePayment['amountIncludingVat']);
	}

	private function renderPaymentPanel(\invoicing\Invoicing $eInvoicing): string {

		$data = $this->getViewData($this->runPage('invoicing/invoicing', '/@/invoicing/invoicing:updatePayment', 'GET', ['id' => $eInvoicing['id'], 'structure' => $this->eStructure['id']]));

		return $this->runOpen(fn() => new \invoicing\InvoicingUi()->updatePayment($data->e, $data->cInvoiceDeposit))->body;

	}

}
?>
