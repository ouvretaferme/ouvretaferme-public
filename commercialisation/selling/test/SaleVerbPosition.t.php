<?php
namespace selling;

/**
 * Le verbe de la vente se dit en tête de la phrase ou derrière son client, comme celui de toute intention
 * (HN-B115) : « Sobio vente » nomme le même client que « vente Sobio ».
 */
class SaleVerbPositionTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	/**
	 * Un mot de lettres seules, différent à chaque appel : le décor ne doit retrouver aucun homonyme dans la base.
	 */
	private function getLetters(): string {
		return strtr(uniqid(), '0123456789', 'ghijklmnop');
	}

	private function createCustomer(string $name): Customer {

		// Sans `build()` : il demanderait l'adresse d'un client collectif, dont la lecture d'un client n'a pas
		// besoin, et le test pose exactement le nom qu'il veut lire.
		$eCustomer = new Customer([
			'structure' => $this->eStructure,
			'type' => Customer::PRIVATE,
			'destination' => Customer::COLLECTIVE,
			'name' => $name,
			'email' => 'entry-verb-'.uniqid().'@example.org',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		CustomerLib::create($eCustomer);

		return $eCustomer;

	}

	public function testVerbAfterCustomer(): void {

		$letters = $this->getLetters();

		$eCustomer = $this->createCustomer('Sobio '.$letters);

		foreach([
			'vente Sobio '.$letters.' ',
			'Sobio '.$letters.' vente ',
		] as $text) {

			$reading = \entry\EntryLib::read($this->eStructure, $text);

			$this->assertEquals('sale', $reading['intention'], $text);
			$this->assertEquals(NULL, $reading['refusal'], $text);
			$this->assertEquals($eCustomer['id'], $reading['object']['id'], $text);

		}

	}

}
?>
