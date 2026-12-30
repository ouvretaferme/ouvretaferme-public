<?php
namespace selling;

require_once __DIR__.'/DepositWithoutCreditNoteFixture.php';

/**
 * L'acompte de 40 € d'une vente rendu par deux avoirs, de 15 € puis de 25 €, quand ses factures passent par la plateforme
 * agréée : chaque remboursement se déclare une fois, en encaissement négatif sur la facture d'acompte, à son jour.
 *
 * Un seul avoir, plusieurs taux et la file d'attente : `\pass\DepositRefundCashedTest`.
 *
 * Lancement : dev/test package=selling file=DepositCreditNoteCashed
 */
class DepositCreditNoteCashedTest extends \pass\RefundCashedFixtureTest {

	use DepositWithoutCreditNoteFixture;
	use DepositSaleFixture;

	/** L'acompte transmis le premier : chaque avoir déclare son remboursement à son envoi. */
	public function testDepositTransmittedFirst(): void {

		$eInvoiceDeposit = $this->getDeposit();
		$days = $this->getDays();

		$eInvoicingDeposit = $this->transmit($eInvoiceDeposit);
		$expected = [[$eInvoicingDeposit['partnerId'], 40.0, $days[0]]];

		$this->assertEquals($expected, $this->getSent(), 'témoin : l\'encaissement de l\'acompte');

		foreach([1 => 15.0, 2 => 25.0] as $position => $amount) {

			$this->transmit($this->creditDeposit($eInvoiceDeposit, $days[$position], $amount));
			$expected[] = [$eInvoicingDeposit['partnerId'], -$amount, $days[$position]];

			$this->assertEquals($expected, $this->getSent(), 'le remboursement de '.$amount.' €');

		}

	}

	/** L'acompte transmis le dernier : son encaissement part, puis les deux remboursements. */
	public function testDepositTransmittedLast(): void {

		$eInvoiceDeposit = $this->getDeposit();
		$days = $this->getDays();

		$this->transmit($this->creditDeposit($eInvoiceDeposit, $days[1], 15.0));
		$this->transmit($this->creditDeposit($eInvoiceDeposit, $days[2], 25.0));

		$this->assertEquals([], $this->getSent(), 'témoin : l\'acompte n\'est pas transmis, rien ne part');

		$eInvoicingDeposit = $this->transmit($eInvoiceDeposit);

		$this->assertEquals([
			[$eInvoicingDeposit['partnerId'], 40.0, $days[0]],
			[$eInvoicingDeposit['partnerId'], -15.0, $days[1]],
			[$eInvoicingDeposit['partnerId'], -25.0, $days[2]],
		], $this->getSent());

	}

	private function getDeposit(): Invoice {
		return InvoiceLib::getDepositsBySale($this->createSaleDeposited())->first();
	}

	/** Le jour de l'acompte, et ceux des deux remboursements. */
	private function getDays(): array {
		return array_map(fn(int $days) => date('Y-m-d', strtotime(\Clock::date().' +'.$days.' days')), [0, 2, 3]);
	}

	private function creditDeposit(Invoice $eInvoiceDeposit, string $day, float $amount): Invoice {

		$this->setClock($day.' 12:00:00');

		$answer = $this->postSale('selling/invoice', 'doCreateDepositCreditNote', [
			'id' => (string)$eInvoiceDeposit['id'],
			'depositToCredit' => (string)(40 + InvoiceLib::getCreditNotesByDeposit($eInvoiceDeposit)->sum('priceIncludingVat')),
			'amount' => (string)$amount,
			'method' => (string)\payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::CHECK)['id'],
			'paidAt' => $day,
			'comment' => '',
		]);

		$eInvoice = InvoiceLib::getCreditNotesByDeposit($eInvoiceDeposit)->last();

		$this->assertDecorPresent($eInvoice->notEmpty() and $eInvoice['priceIncludingVat'] === -$amount, 'un avoir de '.$amount.' €. Réponse : '.$answer);

		return $eInvoice;

	}

	/** La facture transmise, puis son règlement déclaré, comme `\pdp\InvoiceLib::afterSend()`. */
	private function transmit(Invoice $eInvoice): \invoicing\Invoicing {

		$eInvoicing = $this->send(InvoiceLib::getById($eInvoice['id']));
		$eInvoice = InvoiceLib::getById($eInvoice['id']);

		foreach($eInvoice['cPayment'] as $ePayment) {
			if($ePayment->acceptSendToPartner()) {
				\invoicing\EventLib::addCashEventByPayment($ePayment, $eInvoice);
			}
		}

		return $eInvoicing;

	}

	/** Ce que la plateforme a reçu, dans l'ordre : la facture, le montant et le jour. */
	private function getSent(): array {

		return array_map(fn(array $sent) => [
			$sent['partnerId'],
			round(array_sum(array_column($sent['options']['reported_data'], 'amount')), 2),
			$sent['options']['reported_data'][0]['date'],
		], $this->sent);

	}

}
