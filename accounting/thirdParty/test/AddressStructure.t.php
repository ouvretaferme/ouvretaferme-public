<?php
namespace thirdParty;

/**
 * Une adresse de facturation électronique sert, pour un tiers, tant qu'une facture ou un client de sa
 * structure la porte. Les factures et les clients vivent dans la base commune avec ceux de toutes les
 * structures : l'adresse qu'une autre structure a posée sur ses propres clients ne retient ni le tiers
 * ni son adresse.
 *
 * Chaque cas pose dans sa transaction un client ou une facture qui porte l'adresse, dans la structure du
 * tiers ou dans une autre, puis juge la suppression du tiers et le retrait de l'adresse.
 *
 * Lancement : dev/test package=thirdParty file=AddressStructure
 */
class AddressStructureTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F2;

	/** La structure qui porte l'adresse sur ses propres clients et ses propres factures. */
	const STRUCTURE_OTHER = \structure\FixtureLib::F5;

	const SIREN = '123456789';

	private \structure\Structure $eStructureConnected;

	public function setUp(): void {

		parent::setUp();

		// acceptDelete() lit sur la structure connectée la facturation électronique, que la sélection
		// d'AccountingTest ne charge pas
		$this->eStructureConnected = \structure\Structure::getConnected();

		\structure\Structure::setConnected(\structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId($this->eStructure['id'])
			->get());

	}

	public function tearDown(): void {

		\structure\Structure::setConnected($this->eStructureConnected);

		parent::tearDown();

	}

	/** Une adresse au format du SIREN du décor, qu'aucune facture ni aucun client ne porte avant le cas. */
	private static function getAddress(): string {
		return \invoicing\InvoicingSetting::FR_SCHEME_ID.':'.self::SIREN.'_'.strtoupper(uniqid());
	}

	private function createThirdParty(string $electronicAddress): ThirdParty {

		$eThirdParty = new ThirdParty([
			'name' => 'Tiers du décor '.uniqid(),
			'siren' => self::SIREN,
			'country' => $this->eStructure['legalCountry'],
			'electronicAddresses' => [$electronicAddress],
		]);

		// Sans build() : il ne vérifierait que le nom, le SIREN et le pays, que le test pose lui-même.
		ThirdPartyLib::create($eThirdParty);

		return ThirdPartyLib::getById($eThirdParty['id']);

	}

	private function createCustomer(int $structure, ?string $electronicAddress): \selling\Customer {

		$eCustomer = new \selling\Customer([
			'structure' => new \structure\Structure(['id' => $structure]),
			'type' => \selling\Customer::PRO,
			'name' => 'Client du décor '.uniqid(),
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
			'electronicAddress' => $electronicAddress,
		]);

		// Sans build() : il vérifierait l'adresse auprès du SIRET du client, alors que le cas ne lit du
		// client que sa structure et son adresse.
		\selling\Customer::model()->insert($eCustomer);

		return $eCustomer;

	}

	private function createInvoice(int $structure, string $customerElectronicAddress): void {

		$eInvoice = new \selling\Invoice([
			'structure' => new \structure\Structure(['id' => $structure]),
			'customer' => $this->createCustomer($structure, NULL),
			'number' => 'AI-'.uniqid(),
			'profile' => \selling\Invoice::FINAL,
			'sales' => [],
			'taxes' => \selling\Invoice::EXCLUDING,
			'hasVat' => FALSE,
			'vatByRate' => [],
			'vat' => 0.0,
			'priceExcludingVat' => 20.00,
			'priceIncludingVat' => 20.00,
			'netPriceIncludingVat' => 20.00,
			'status' => \selling\Invoice::CONFIRMED,
			'date' => \Clock::date(),
			'customerElectronicAddress' => $customerElectronicAddress,
		]);

		// Sans build() : une facture naît de ses ventes par InvoiceLib, et le cas ne lit d'elle que sa
		// structure et l'adresse de son client.
		\selling\Invoice::model()->insert($eInvoice);

	}

	private function assertInvoicing(): bool {
		return $this->assertDecorPresent(\company\CompanySetting::isInvoicingActive(\structure\Structure::getConnected()), 'la structure du décor facture, sans quoi aucune adresse ne retient le tiers');
	}

	/** Le tiers est supprimable, et l'adresse se retire sans refus. */
	private function assertFree(ThirdParty $eThirdParty, string $address): void {

		$this->assertTrue($eThirdParty->acceptDelete(), 'le tiers est supprimable');

		$fw = new \FailWatch();

		ThirdPartyLib::deleteElectronicAddress($eThirdParty, $address);

		$this->assertTrue($fw->ok(), 'l\'adresse se retire sans refus');
		$this->assertEquals([], ThirdPartyLib::getById($eThirdParty['id'])['electronicAddresses'], 'et le tiers n\'en porte plus');

	}

	/** Le tiers reste, et le retrait de l'adresse est refusé. */
	private function assertHeld(ThirdParty $eThirdParty, string $address): void {

		$this->assertFalse($eThirdParty->acceptDelete(), 'le tiers reste');

		$fw = new \FailWatch();

		ThirdPartyLib::deleteElectronicAddress($eThirdParty, $address);

		$this->assertEquals('thirdParty\\Address::alreadyInUse', $fw->getLast(), 'le retrait est refusé');
		$this->assertEquals([$address], ThirdPartyLib::getById($eThirdParty['id'])['electronicAddresses'], 'et l\'adresse reste');

	}

	public function testCustomerOfAnotherStructureDoesNotHoldTheAddress(): void {

		if($this->assertInvoicing() === FALSE) {
			return;
		}

		$address = self::getAddress();
		$eThirdParty = $this->createThirdParty($address);

		$this->createCustomer(self::STRUCTURE_OTHER, $address);

		$this->assertFree($eThirdParty, $address);

	}

	public function testInvoiceOfAnotherStructureDoesNotHoldTheAddress(): void {

		if($this->assertInvoicing() === FALSE) {
			return;
		}

		$address = self::getAddress();
		$eThirdParty = $this->createThirdParty($address);

		$this->createInvoice(self::STRUCTURE_OTHER, $address);

		$this->assertFree($eThirdParty, $address);

	}

	public function testCustomerOfTheStructureHoldsTheAddress(): void {

		if($this->assertInvoicing() === FALSE) {
			return;
		}

		$address = self::getAddress();
		$eThirdParty = $this->createThirdParty($address);

		$this->createCustomer(self::STRUCTURE, $address);

		$this->assertHeld($eThirdParty, $address);

	}

	public function testInvoiceOfTheStructureHoldsTheAddress(): void {

		if($this->assertInvoicing() === FALSE) {
			return;
		}

		$address = self::getAddress();
		$eThirdParty = $this->createThirdParty($address);

		$this->createInvoice(self::STRUCTURE, $address);

		$this->assertHeld($eThirdParty, $address);

	}

}
?>
