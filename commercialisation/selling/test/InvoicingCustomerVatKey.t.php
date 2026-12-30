<?php
namespace selling;

/**
 * La plateforme agréée refuse la facture dont l'acheteur (BT-48) porte un numéro de TVA français dont la clé
 * ne découle pas du SIREN : le refus est arrivé le 18/12/2026 sur une facture émise. L'envoi, unitaire ou
 * groupé, refuse donc la facture d'un tel client avant tout appel à la plateforme, une fois par client. Ce fichier tient
 * le contrôle ; les deux routes qui l'appellent se jouent dans `pdp\InvoiceSendTest`.
 *
 * Lancement : dev/test package=selling file=InvoicingCustomerVatKey
 */
class InvoicingCustomerVatKeyTest extends \Test {

	private function getInvoice(int $customerId, ?string $vatNumber): Invoice {

		return new Invoice([
			'customer' => new Customer([
				'id' => $customerId,
				'vatNumber' => $vatNumber,
			]),
		]);

	}

	private function countRefused(Invoice ...$invoices): int {

		$fw = new \FailWatch();

		InvoicingLib::checkCustomerVatNumbers(new \Collection($invoices));

		return $fw->has('Invoice::customerVatNumberKey') ? $fw->count() : 0;

	}

	public function testWrongKeyIsRefused(): void {

		$this->assertEquals(1, $this->countRefused($this->getInvoice(1, 'FR33123456789')), 'clé fausse');
		$this->assertEquals(0, $this->countRefused($this->getInvoice(1, 'FR32123456789')), 'clé juste');

	}

	public function testOtherNumbersPass(): void {

		$this->assertEquals(0, $this->countRefused($this->getInvoice(1, NULL)), 'client sans numéro de TVA');
		$this->assertEquals(0, $this->countRefused($this->getInvoice(1, 'FRAB345678901')), 'clé à lettre');
		$this->assertEquals(0, $this->countRefused($this->getInvoice(1, 'BE0123456789')), 'client belge');

	}

	public function testOneRefusalByCustomer(): void {

		$this->assertEquals(1, $this->countRefused(
			$this->getInvoice(1, 'FR33123456789'),
			$this->getInvoice(1, 'FR33123456789'),
			$this->getInvoice(2, 'FR32123456789'),
		), 'deux factures du même client, un seul refus, et le client à clé juste ne compte pas');

		$this->assertEquals(2, $this->countRefused(
			$this->getInvoice(1, 'FR33123456789'),
			$this->getInvoice(2, 'FR10000000000'),
		), 'deux clients à clé fausse, deux refus');

	}

}
?>
