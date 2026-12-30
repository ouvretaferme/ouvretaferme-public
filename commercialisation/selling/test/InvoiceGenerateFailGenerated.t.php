<?php
namespace selling;

/**
 * « Modifier la facture » régénère une facture émise (`InvoiceLib::regenerate()`), qui passe par PROCESSING le temps du
 * rendu. Un rendu qui plante l'y laissait pour toujours : `regenerate()` n'agit que depuis FAIL ou SUCCESS, et la reprise
 * des générations plantées (`generateFail()`) ne lisait que les factures confirmées. Elle reprend maintenant aussi la
 * facture émise restée en PROCESSING depuis une heure, en ne passant que `generation` à FAIL : la facture reste émise,
 * avec son numéro et son PDF d'avant, et se régénère de nouveau.
 *
 * `generateFail()` lit tout le parc de la base de dev : ses écritures s'annulent avec la transaction de la méthode, et le
 * test ne lit que ses propres factures. Le délai d'une heure se lit en SQL (`NOW()`), que l'horloge du test ne fige pas :
 * `generationAt` se pose par rapport à `NOW()`.
 *
 * Lancement : dev/test package=selling file=InvoiceGenerateFailGenerated
 */
class InvoiceGenerateFailGeneratedTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new CustomerModel();
	}

	private function createInvoice(string $status, string $generation, string $since): Invoice {

		$eCustomer = $this->getCustomer();

		// Sans build() ni InvoiceLib::generate(), dont le rendu demande Chrome : l'état qu'un rendu planté laisse, ce que la
		// page ne sait pas fabriquer
		$eInvoice = new Invoice([
			'structure' => $this->eStructure,
			'customer' => $eCustomer,
			'document' => ($status === Invoice::GENERATED) ? 900000 + random_int(0, 99999) : NULL,
			'profile' => Invoice::FINAL,
			'taxes' => Invoice::EXCLUDING,
			'hasVat' => FALSE,
			'vatByRate' => [],
			'vat' => 0.0,
			'priceExcludingVat' => 100.0,
			'priceIncludingVat' => 100.0,
			'netPriceIncludingVat' => 100.0,
			'date' => '2026-05-15',
			'status' => $status,
			'generation' => $generation,
			'generationAt' => new \Sql('NOW() - INTERVAL '.$since),
			'content' => ($status === Invoice::GENERATED) ? new PdfContent(['id' => random_int(1, 1000000)]) : new PdfContent(),
		]);

		if($eInvoice['document'] !== NULL) {
			$eInvoice['number'] = 'AI-'.$eInvoice['document'];
		}

		Invoice::model()->insert($eInvoice);

		return $eInvoice;

	}

	private function read(Invoice $eInvoice): Invoice {

		return Invoice::model()
			->select(['status', 'generation', 'number', 'content'])
			->whereId($eInvoice['id'])
			->get();

	}

	public function testGeneratedInvoiceStuckForAnHourIsReleased(): void {

		$eInvoice = $this->createInvoice(Invoice::GENERATED, Invoice::PROCESSING, '2 HOUR');

		InvoiceLib::generateFail();

		$eInvoiceAfter = $this->read($eInvoice);

		$this->assertEquals(Invoice::FAIL, $eInvoiceAfter['generation'], 'la régénération plantée est en échec, d\'où « Modifier la facture » la relance');
		$this->assertEquals(Invoice::GENERATED, $eInvoiceAfter['status'], 'la facture reste émise');
		$this->assertEquals($eInvoice['number'], $eInvoiceAfter['number'], 'avec son numéro');
		$this->assertTrue($eInvoiceAfter['content']->is($eInvoice['content']), 'et son PDF d\'avant');

	}

	public function testGeneratedInvoiceProcessingForLessThanAnHourIsLeft(): void {

		$eInvoice = $this->createInvoice(Invoice::GENERATED, Invoice::PROCESSING, '30 MINUTE');

		InvoiceLib::generateFail();

		$this->assertEquals(Invoice::PROCESSING, $this->read($eInvoice)['generation'], 'un rendu en cours depuis moins d\'une heure continue');

	}

	/**
	 * Le chemin d'avant, inchangé : une facture confirmée plantée revient au brouillon.
	 */
	public function testConfirmedInvoiceStuckForAnHourGoesBackToDraft(): void {

		$eInvoice = $this->createInvoice(Invoice::CONFIRMED, Invoice::PROCESSING, '2 HOUR');

		InvoiceLib::generateFail();

		$eInvoiceAfter = $this->read($eInvoice);

		$this->assertEquals(Invoice::FAIL, $eInvoiceAfter['generation']);
		$this->assertEquals(Invoice::DRAFT, $eInvoiceAfter['status']);

	}

	/**
	 * Une facture émise dont la génération a réussi n'est pas touchée.
	 */
	public function testGeneratedInvoiceWithSuccessIsLeft(): void {

		$eInvoice = $this->createInvoice(Invoice::GENERATED, Invoice::SUCCESS, '2 HOUR');

		InvoiceLib::generateFail();

		$this->assertEquals(Invoice::SUCCESS, $this->read($eInvoice)['generation']);

	}

}
?>
