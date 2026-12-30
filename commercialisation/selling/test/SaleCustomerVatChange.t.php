<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Changer le client d'une vente ne recalcule pas la TVA de ses lignes. Une vente avec de la TVA ne passe donc pas à un
 * client de l'Union ou d'un autre pays, qui n'en paie pas, ni une vente sans TVA à un client qui en paie (étape
 * `vatChange` de `Sale::properties()`). La vente d'une structure en franchise n'a de TVA pour personne et change de
 * client librement. L'écran et l'API construisent tous deux `customer` en mise à jour : l'écran se joue par sa page.
 *
 * Décor : un client professionnel par régime et une vente directe, montés dans la transaction.
 *
 * Lancement : dev/test package=selling file=SaleCustomerVatChange
 */
class SaleCustomerVatChangeTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return Sale::model();
	}

	/** Hors `build()`, qui demanderait un numéro de TVA vérifié auprès de l'administration du pays. */
	private function createCustomerVat(string $vatApplication, string $country): Customer {

		$eCountry = \user\CountryLib::getByCode($country);

		$eCustomer = new Customer([
			'structure' => $this->eStructure,
			'type' => Customer::PRO,
			'destination' => Customer::COLLECTIVE,
			'name' => 'Client '.$country.' du décor '.uniqid(),
			'email' => 'sale-customer-vat-change-'.uniqid().'@example.org',
			'invoiceCountry' => $eCountry,
			'deliveryCountry' => $eCountry,
			'vatApplication' => $vatApplication,
		]);

		CustomerLib::create($eCustomer);

		return CustomerLib::getById($eCustomer['id']);

	}

	/** Une vente d'une ligne de 20 € hors taxes à ce client. */
	private function createSaleFor(Customer $eCustomer): Sale {

		$eSale = $this->createSale($eCustomer, ['taxes' => Sale::EXCLUDING]);
		$this->createItem($eSale, number: 2.0, unitPrice: 10.0);

		return SaleLib::getById($eSale['id']);

	}

	/** Le geste de l'écran : les refus qu'il lève, et la vente relue en base. */
	private function transfer(Sale $eSale, Customer $eCustomer): array {

		$fw = new \FailWatch();

		$this->replayPost('/selling/sale:doUpdateCustomer', ['id' => (string)$eSale['id'], 'customer' => (string)$eCustomer['id']]);

		return [array_column($fw->get(), 1), SaleLib::getById($eSale['id'])];

	}

	/** Sans build(), qui demanderait la date d'effet du changement, que la vente ne lit pas. */
	private function setVat(bool $hasVat): void {
		\structure\ConfigurationLib::updateProperty($this->eStructure, 'hasVat', $hasVat);
	}

	private function assertRefused(string $from, string $countryFrom, string $to, string $countryTo): void {

		$this->setVat(TRUE);

		$eCustomer = $this->createCustomerVat($from, $countryFrom);
		$eSale = $this->createSaleFor($eCustomer);

		$this->assertEquals($from, $eSale['vatApplication'], 'prémisse : la vente a le régime de son client');

		[$fails, $eSaleAfter] = $this->transfer($eSale, $this->createCustomerVat($to, $countryTo));

		$this->assertEquals(['Sale::customer.vatChange'], $fails, 'le client de l\'autre régime est refusé');
		$this->assertTrue($eSaleAfter['customer']->is($eCustomer), 'la vente garde son client');

	}

	public function testASaleWithVatIsNotTransferredInTheUnion(): void {
		$this->assertRefused(Customer::NORMAL, 'FR', Customer::INTRACOM, 'DE');
	}

	public function testASaleInTheUnionIsNotTransferredToACustomerWithVat(): void {
		$this->assertRefused(Customer::INTRACOM, 'DE', Customer::NORMAL, 'FR');
	}

	public function testASaleInTheUnionIsNotTransferredToAnExport(): void {
		$this->assertRefused(Customer::INTRACOM, 'DE', Customer::EXTRACOM, 'CH');
	}

	public function testTheSameRegimeIsAccepted(): void {

		$this->setVat(TRUE);

		foreach([[Customer::NORMAL, 'FR', 21.1], [Customer::INTRACOM, 'DE', 20.0]] as [$vatApplication, $country, $total]) {

			$eCustomer = $this->createCustomerVat($vatApplication, $country);

			[$fails, $eSaleAfter] = $this->transfer($this->createSaleFor($this->createCustomerVat($vatApplication, $country)), $eCustomer);

			$this->assertEquals([], $fails, $vatApplication.' : rien n\'est refusé');
			$this->assertTrue($eSaleAfter['customer']->is($eCustomer), $vatApplication.' : la vente passe au nouveau client');
			$this->assertEquals([$vatApplication, $total], [$eSaleAfter['vatApplication'], $eSaleAfter['priceIncludingVat']], $vatApplication.' : avec sa TVA');

		}

	}

	/** En franchise, le client étranger ne change rien à la TVA de la vente, qui n'en a pas. */
	public function testASaleWithoutVatLiabilityChangesFreely(): void {

		$this->setVat(FALSE);

		$eCustomer = $this->createCustomerVat(Customer::EXTRACOM, 'CH');

		[$fails, $eSaleAfter] = $this->transfer($this->createSaleFor($this->createCustomerVat(Customer::NORMAL, 'FR')), $eCustomer);

		$this->assertEquals([], $fails, 'rien n\'est refusé');
		$this->assertTrue($eSaleAfter['customer']->is($eCustomer), 'la vente passe au client étranger');
		$this->assertEquals([FALSE, 20.0], [$eSaleAfter['hasVat'], $eSaleAfter['priceIncludingVat']], 'et reste sans TVA');

	}

	/** Renvoyer le client déjà en place ne refuse rien, même si sa fiche a changé de régime depuis la vente. */
	public function testTheSameCustomerIsAccepted(): void {

		$this->setVat(TRUE);

		$eCustomer = $this->createCustomerVat(Customer::NORMAL, 'FR');
		$eSale = $this->createSaleFor($eCustomer);

		Customer::model()->update($eCustomer, ['vatApplication' => Customer::EXTRACOM]);

		[$fails, $eSaleAfter] = $this->transfer($eSale, $eCustomer);

		$this->assertEquals([], $fails, 'rien n\'est refusé');
		$this->assertTrue($eSaleAfter['customer']->is($eCustomer), 'la vente garde son client');

	}

}
?>
