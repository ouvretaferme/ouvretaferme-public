<?php
namespace selling;

/**
 * Les gardes d'état du règlement d'une facture (`Invoice::acceptDisplayPaymentLink()`,
 * `acceptReconciliateOverpaid()`, `acceptTerminalPayment()`, `acceptReplacePayment()`, `acceptNeverPaid()`,
 * `acceptPayPayment()`) refusent la facture qui n'est pas dans l'état qu'elles attendent. Chacune se juge sur une
 * facture construite en mémoire : refusée dans chaque état fermé, acceptée dans l'état ouvert quand la garde ne lit
 * rien en base. `acceptDisplayPaymentLink()` et `acceptReconciliateOverpaid()` lisent la base (prestataires de la
 * structure, comptabilité des règlements) une fois l'état admis : seul leur refus d'état se juge ici.
 *
 * Aucune lecture ni écriture en base.
 *
 * Lancement : dev/test package=selling file=InvoiceStateGuards
 */
class InvoiceStateGuardsTest extends \Test {

	/**
	 * Une facture finale générée, hors facturation électronique, qui attend son règlement.
	 */
	private function createInvoice(array $properties = []): Invoice {

		return new Invoice($properties + [
			'status' => Invoice::GENERATED,
			'profile' => Invoice::FINAL,
			'invoicing' => new \invoicing\Invoicing(),
			'paymentStatus' => Invoice::NOT_PAID,
			'priceIncludingVat' => 100.0,
			'netPriceIncludingVat' => 100.0,
			'paymentAmount' => NULL,
			'cPayment' => new \Collection(),
		]);

	}

	/**
	 * Les états où le règlement ne se change plus, que toutes les gardes refusent.
	 */
	private function getClosedStates(): array {

		return [
			'brouillon' => ['status' => Invoice::DRAFT],
			'confirmée' => ['status' => Invoice::CONFIRMED],
			'annulée' => ['status' => Invoice::CANCELED],
			'd\'acompte' => ['profile' => Invoice::DEPOSIT],
			'passée en facturation électronique' => ['invoicing' => new \invoicing\Invoicing(['id' => 1])],
		];

	}

	public function testPaymentLinkAndTerminal(): void {

		$this->assertTrue($this->createInvoice()->acceptTerminalPayment(), 'témoin : la facture qui attend son règlement part au TPE');

		foreach([Invoice::PARTIAL_PAID, Invoice::OVERPAID, Invoice::NOT_PAID, Invoice::NEVER_PAID, Invoice::FAILED] as $paymentStatus) {
			$this->assertTrue($this->createInvoice(['paymentStatus' => $paymentStatus])->acceptTerminalPayment(), 'témoin : la facture '.$paymentStatus.' part au TPE');
		}

		$states = $this->getClosedStates() + [
			'payée' => ['paymentStatus' => Invoice::PAID],
		];

		foreach($states as $case => $properties) {

			$eInvoice = $this->createInvoice($properties);

			$this->assertFalse($eInvoice->acceptTerminalPayment(), 'la facture '.$case.' ne part pas au TPE');
			$this->assertFalse($eInvoice->acceptDisplayPaymentLink(), 'la facture '.$case.' n\'ouvre pas le panneau du lien de paiement');

		}

	}

	public function testReplacePaymentAndNeverPaid(): void {

		foreach([Invoice::NOT_PAID, Invoice::FAILED, NULL] as $paymentStatus) {

			$eInvoice = $this->createInvoice(['paymentStatus' => $paymentStatus]);

			$this->assertTrue($eInvoice->acceptReplacePayment(), 'témoin : les règlements de la facture '.($paymentStatus ?? 'sans statut').' se remplacent');
			$this->assertTrue($eInvoice->acceptNeverPaid(), 'témoin : la facture '.($paymentStatus ?? 'sans statut').' se dit « Ne sera pas payée »');

		}

		$eInvoiceNeverPaid = $this->createInvoice(['paymentStatus' => Invoice::NEVER_PAID]);

		$this->assertTrue($eInvoiceNeverPaid->acceptReplacePayment(), 'témoin : les règlements de la facture qui ne sera pas payée se remplacent');
		$this->assertFalse($eInvoiceNeverPaid->acceptNeverPaid(), 'la facture qui ne sera pas payée ne se le redit pas');

		$states = $this->getClosedStates() + [
			'payée' => ['paymentStatus' => Invoice::PAID],
			'payée en partie' => ['paymentStatus' => Invoice::PARTIAL_PAID],
			'à trop-perçu' => ['paymentStatus' => Invoice::OVERPAID],
		];

		foreach($states as $case => $properties) {

			$eInvoice = $this->createInvoice($properties);

			$this->assertFalse($eInvoice->acceptReplacePayment(), 'les règlements de la facture '.$case.' ne se remplacent pas');
			$this->assertFalse($eInvoice->acceptNeverPaid(), 'la facture '.$case.' ne se dit pas « Ne sera pas payée »');

		}

	}

	public function testPayPayment(): void {

		$this->assertTrue($this->createInvoice()->acceptPayPayment(), 'témoin : la facture non payée se marque payée');

		$states = $this->getClosedStates() + [
			'payée' => ['paymentStatus' => Invoice::PAID],
			'payée en partie' => ['paymentStatus' => Invoice::PARTIAL_PAID],
			'à trop-perçu' => ['paymentStatus' => Invoice::OVERPAID],
			'qui ne sera pas payée' => ['paymentStatus' => Invoice::NEVER_PAID],
			'en échec' => ['paymentStatus' => Invoice::FAILED],
			'sans statut de règlement' => ['paymentStatus' => NULL],
		];

		foreach($states as $case => $properties) {
			$this->assertFalse($this->createInvoice($properties)->acceptPayPayment(), 'la facture '.$case.' ne se marque pas payée');
		}

	}

	public function testReconciliateOverpaid(): void {

		$ePaymentPaid = new \payment\Payment(['status' => \payment\Payment::PAID]);

		$states = [
			'passée en facturation électronique' => ['invoicing' => new \invoicing\Invoicing(['id' => 1])],
			'déjà réglée au-delà de son total' => ['paymentAmount' => 120.0],
			'à net nul' => ['netPriceIncludingVat' => 0.0],
			'd\'avoir' => ['priceIncludingVat' => -100.0, 'netPriceIncludingVat' => -100.0],
			'qui porte déjà un règlement payé' => ['cPayment' => new \Collection([$ePaymentPaid])],
		];

		foreach($states as $case => $properties) {
			$this->assertFalse($this->createInvoice($properties)->acceptReconciliateOverpaid(), 'un virement en trop ne règle pas en entier la facture '.$case);
		}

	}

}
?>
