<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le panneau « Paramétrer la facturation électronique » demande le SIRET et le pays de facturation d'un client
 * (`selling/customer:doUpdateForElectronicAddress`). Une saisie refusée n'écrit rien sur la fiche, et le SIRET se juge
 * sur le pays du même envoi.
 *
 * L'enregistrement réussi d'un client qui change d'établissement est éprouvé par InvoiceCustomerElectronicAddress.
 *
 * Lancement : dev/test package=selling file=CustomerElectronicAddressPage
 */
class CustomerElectronicAddressPageTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	const SIRET = '00000005900014';

	protected function getTransactionModel(): \ModuleModel {
		return new CustomerModel();
	}

	private function createCustomerIn(string $country, ?string $siret): Customer {

		$eCountry = \user\CountryLib::getByCode($country);

		// Sans build() : il vérifierait le format du SIRET et de l'e-mail, écrits ici dans leur forme enregistrée
		$eCustomer = new Customer([
			'structure' => $this->eStructure,
			'type' => Customer::PRO,
			'destination' => NULL,
			'commercialName' => 'Restaurant du port',
			'email' => 'catalog-fixture-ai-page-'.uniqid().'@example.org',
			'siret' => $siret,
			'invoiceCountry' => $eCountry,
			'deliveryCountry' => $eCountry,
		]);

		CustomerLib::create($eCustomer);

		return $eCustomer;

	}

	/** Les refus que lève l'envoi du panneau, vide quand il est enregistré. */
	private function post(Customer $eCustomer, string $siret, string $country): array {

		$fw = new \FailWatch();

		$thrown = $this->replayPage('selling/customer', 'doUpdateForElectronicAddress', 'POST', $this->getAdmin(), [
			'id' => (string)$eCustomer['id'],
			'invoiceCountry' => ($country === '') ? '' : (string)\user\CountryLib::getByCode($country)['id'],
			'siret' => $siret,
		]);

		$errors = array_column($fw->get(), 1);

		$this->assertTrue(
			($errors === []) ? $thrown instanceof \ViewAction : $thrown instanceof \FailAction,
			'l\'envoi est enregistré ou refusé ('.$this->describeThrown($thrown).')'
		);

		return $errors;

	}

	private function assertCustomer(Customer $eCustomer, ?string $siret, string $country, string $message): void {

		$eCustomerRead = CustomerLib::getById($eCustomer['id']);

		$this->assertEquals([$siret, $country], [$eCustomerRead['siret'], \user\Country::ask($eCustomerRead['invoiceCountry'])['code']], $message);

	}

	public function testAnEmptySiretIsRefusedAndTheOldOneKept(): void {

		$eCustomer = $this->createCustomerIn('FR', self::SIRET);

		$this->assertEquals(['Customer::siret.empty'], $this->post($eCustomer, '', 'FR'), 'le panneau refuse un SIRET vide');
		$this->assertCustomer($eCustomer, self::SIRET, 'FR', 'et la fiche garde le sien');

		$this->assertEquals(['Customer::siret.empty'], $this->post($eCustomer, '', 'RE'), 'un SIRET vide avec un autre pays est refusé aussi');
		$this->assertCustomer($eCustomer, self::SIRET, 'FR', 'sans que le pays change');

	}

	public function testAWrongSiretIsRefusedByItsFormat(): void {

		$eCustomer = $this->createCustomerIn('FR', self::SIRET);

		$this->assertEquals(['Customer::siret.check'], $this->post($eCustomer, '123', 'RE'), 'un SIRET trop court est refusé pour son format');
		$this->assertCustomer($eCustomer, self::SIRET, 'FR', 'et rien n\'est écrit');

	}

	public function testACountryAbroadIsRefusedAndTheSiretKept(): void {

		$eCustomer = $this->createCustomerIn('FR', self::SIRET);

		$this->assertEquals(['Customer::invoiceCountry.france'], $this->post($eCustomer, self::SIRET, 'BE'), 'un pays hors de France est refusé pour lui-même, pas pour le SIRET');
		$this->assertCustomer($eCustomer, self::SIRET, 'FR', 'et la fiche garde son SIRET et son pays');

		$this->assertEquals(['Customer::invoiceCountry.check'], $this->post($eCustomer, self::SIRET, ''), 'un pays absent est refusé');
		$this->assertCustomer($eCustomer, self::SIRET, 'FR', 'et rien n\'est écrit');

	}

	/** Le client enregistré à l'étranger par erreur : son pays et son SIRET se corrigent du même envoi. */
	public function testTheSiretIsJudgedOnThePostedCountry(): void {

		$eCustomer = $this->createCustomerIn('BE', NULL);

		$this->assertEquals([], $this->post($eCustomer, self::SIRET, 'FR'), 'le SIRET et la France se posent ensemble');
		$this->assertCustomer($eCustomer, self::SIRET, 'FR', 'et les deux sont sur la fiche');

	}

}
?>
