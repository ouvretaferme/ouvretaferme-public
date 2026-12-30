<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * L'adresse de facturation électronique saisie à la création d'une facture rejoint la fiche du client,
 * sauf quand la fiche en porte déjà une : une saisie ponctuelle ne remplace pas l'adresse que
 * l'utilisateur a choisie pour le client.
 *
 * À partir du 01/09/2027, une facture entre une structure et un client professionnel établis en
 * France ne se crée plus sans ses adresses électroniques.
 *
 * Le SIRET et le pays demandés avant l'envoi s'enregistrent par leur page
 * (`selling/customer:doUpdateForElectronicAddress`).
 *
 * Lancement : dev/test package=selling file=InvoiceCustomerElectronicAddress
 */
class InvoiceCustomerElectronicAddressTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new ItemModel();
	}

	public function tearDown(): void {

		parent::tearDown();

		// L'adresse posée sur la structure reste dans la mémoire du processus, que la transaction n'annule pas
		ConfigurationLib::forgetAll();

	}

	private function setElectronicAddress(Customer $eCustomer, ?string $electronicAddress): void {

		$eCustomer['electronicAddress'] = $electronicAddress;

		// Sans build() : il refuserait une adresse à un client sans SIRET, et ces cas partent d'une fiche qui la porte déjà
		CustomerLib::update($eCustomer, ['electronicAddress']);

	}

	private function setSiret(Customer $eCustomer, ?string $siret): Customer {

		$eCustomer['siret'] = $siret;

		// Sans build() : il viderait le SIRET d'un particulier, alors que des fiches en portent un
		CustomerLib::update($eCustomer, ['siret']);

		return CustomerLib::getById($eCustomer['id']);

	}

	private function createInvoice(Customer $eCustomer, ?string $customerElectronicAddress, ?string $structureElectronicAddress = NULL): Invoice {

		$eSale = $this->createSale($eCustomer);

		$eInvoice = InvoiceLib::getNew($this->eStructure, Invoice::FINAL);

		// Sans build() : il refuserait l'adresse d'un client sans SIRET, alors que ces cas n'éprouvent que ce que create() en fait
		$eInvoice->merge([
			'customer' => $eCustomer,
			'customerElectronicAddress' => $customerElectronicAddress,
			'structureElectronicAddress' => $structureElectronicAddress,
			'status' => Invoice::DRAFT,
			'cSale' => new \Collection([$eSale]),
			'sales' => [$eSale['id']],
		]);

		InvoiceLib::create($eInvoice);

		return $eInvoice;

	}

	public function testTheAddressJoinsACustomerWithout(): void {

		$eCustomer = CustomerLib::getById($this->getCustomerPro()['id']);

		$this->assertEquals(NULL, $eCustomer['electronicAddress'], 'le client du décor n\'a pas d\'adresse');

		$this->createInvoice($eCustomer, '0225:123456789');

		$this->assertEquals('0225:123456789', CustomerLib::getById($eCustomer['id'])['electronicAddress'], 'l\'adresse saisie sur la facture est enregistrée sur le client');

	}

	public function testTheAddressOfTheCustomerIsKept(): void {

		$eCustomer = CustomerLib::getById($this->getCustomerPro()['id']);
		$this->setElectronicAddress($eCustomer, '0225:987654321');

		$this->createInvoice($eCustomer, '0225:123456789');

		$this->assertEquals('0225:987654321', CustomerLib::getById($eCustomer['id'])['electronicAddress'], 'l\'adresse du client n\'est pas remplacée');

	}

	/** Les refus que lève cette adresse laissée vide à la création d'une facture. */
	private function getEmptyAddressErrors(string $property, Customer $eCustomer = new Customer(), \structure\Structure $eStructure = new \structure\Structure()): array {

		if($eStructure->empty()) {
			$eStructure = $this->eStructure;
		}

		if($eCustomer->empty()) {
			$eCustomer = $this->getCustomerProComplete();
		}

		$eInvoice = InvoiceLib::getNew($eStructure, Invoice::FINAL);
		$eInvoice['customer'] = $eCustomer;

		$fw = new \FailWatch();

		$eInvoice->build([$property], [$property => '']);

		return array_column($fw->get(), 1);

	}

	public function testTheAddressesAreOptionalUntilSeptember2027(): void {

		$this->setClock('2027-08-31 23:00:00');

		$this->assertEquals([], $this->getEmptyAddressErrors('customerElectronicAddress'), 'l\'adresse du client est facultative la veille');
		$this->assertEquals([], $this->getEmptyAddressErrors('structureElectronicAddress'), 'la vôtre aussi');

	}

	public function testTheAddressesAreMandatoryFromSeptember2027(): void {

		$this->setClock('2027-09-01 08:00:00');

		$this->assertEquals(['Invoice::customerElectronicAddress.empty'], $this->getEmptyAddressErrors('customerElectronicAddress'), 'l\'adresse du client est exigée le jour même');
		$this->assertEquals(['Invoice::structureElectronicAddress.empty'], $this->getEmptyAddressErrors('structureElectronicAddress'), 'la vôtre aussi');

		$properties = ['customerElectronicAddress', 'structureElectronicAddress'];

		foreach([Invoice::FINAL, Invoice::DEPOSIT] as $profile) {

			$eInvoice = InvoiceLib::getNew($this->eStructure, $profile);
			$eInvoice['customer'] = $this->getCustomerProComplete();

			$this->assertEquals($properties, array_values(array_intersect(InvoiceLib::getPropertiesCreate()($eInvoice), $properties)), 'la création contrôle les deux ('.$profile.')');

			$fw = new \FailWatch();

			$eInvoice->build($properties, []);

			$this->assertEquals(['Invoice::customerElectronicAddress.empty', 'Invoice::structureElectronicAddress.empty'], array_column($fw->get(), 1), 'et se refuse sans elles ('.$profile.')');

		}

	}

	/**
	 * Un professionnel identifiable, avec SIRET et adresse postale : getInvoiceErrors() le laisse passer,
	 * seule l'adresse électronique reste à juger.
	 */
	private function getCustomerProComplete(): Customer {

		$eCustomer = CustomerLib::getById($this->getCustomerPro()['id']);
		$eCustomer['siret'] = '00000005900014';
		$eCustomer['invoiceStreet1'] = '1 rue du Décor';
		$eCustomer['invoicePostcode'] = '63000';
		$eCustomer['invoiceCity'] = 'Clermont-Ferrand';
		$eCustomer['destination'] = Customer::INDIVIDUAL;

		// Sans build() : il jugerait le SIRET et l'adresse postale que saisit l'utilisateur, que le décor fixe à des valeurs valides
		CustomerLib::update($eCustomer, ['siret', 'invoiceStreet1', 'invoicePostcode', 'invoiceCity', 'destination']);

		return CustomerLib::getById($eCustomer['id']);

	}

	/**
	 * Ce que rend la facturation mensuelle d'une vente de ce client : les refus levés, et le client de chaque facture
	 * préparée.
	 */
	private function buildMonthly(Customer $eCustomer, \structure\Structure $eStructure = new \structure\Structure()): array {

		if($eStructure->empty()) {
			$eStructure = $this->eStructure;
		}

		// Une vente sans article ne se facture pas
		$eSale = $this->createSale($eCustomer);
		$this->createItem($eSale);

		// Sans build() : il jugerait la date, l'échéance et les conditions communes aux factures du mois, dont aucun refus d'adresse ne dépend
		$eInvoice = new Invoice(['structure' => $eStructure]);

		$fw = new \FailWatch();
		$cInvoice = new \Collection();

		try {
			$cInvoice = InvoiceLib::buildCollectionForInvoice($eStructure, $eInvoice, [(string)$eSale['id']]);
		} catch(\FailAction) {
			// Le refus se lit dans le FailWatch
		}

		return [array_column($fw->get(), 1), $cInvoice->makeArray(fn(Invoice $eInvoice) => $eInvoice['customer']['id'])];

	}

	public function testAProWithoutAddressCanBeInvoicedMonthlyUntilSeptember2027(): void {

		$this->setClock('2027-08-31 23:00:00');

		$eCustomer = $this->getCustomerProComplete();

		$this->assertEquals([], $eCustomer->getElectronicInvoiceErrors($this->eStructure), 'la veille, rien n\'est exigé');
		$this->assertEquals([[], [$eCustomer['id']]], $this->buildMonthly($eCustomer), 'la facturation mensuelle prépare sa facture');

	}

	public function testAProWithoutAddressIsRefusedFromSeptember2027(): void {

		$this->setClock('2027-09-01 08:00:00');

		$eCustomer = $this->getCustomerProComplete();

		$this->assertEquals(['selling\Customer::electronicAddress.invoice'], $eCustomer->getElectronicInvoiceErrors($this->eStructure), 'le jour même, l\'adresse du client est exigée');

		// La structure du décor n'a pas d'adresse non plus : la facturation mensuelle demande les deux, puis celle qui manque
		$this->assertEquals([['Customer::electronicAddress.invoice', 'Invoice::structureElectronicAddress.empty'], []], $this->buildMonthly($eCustomer), 'la facturation mensuelle se refuse sans les deux adresses');

		$this->setElectronicAddress($eCustomer, '0225:000000059');

		$this->assertEquals([], $eCustomer->getElectronicInvoiceErrors($this->eStructure), 'avec une adresse sur la fiche, le client passe');
		$this->assertEquals([['Invoice::structureElectronicAddress.empty'], []], $this->buildMonthly($eCustomer), 'la vôtre reste demandée');

		ConfigurationLib::updateProperty($this->eStructure, 'defaultElectronicAddress', '0225:000000067');

		$this->assertEquals([[], [$eCustomer['id']]], $this->buildMonthly($eCustomer), 'avec les deux, la facturation mensuelle prépare sa facture');

		$this->setElectronicAddress($eCustomer, NULL);

		$this->assertEquals([['Customer::electronicAddress.invoice'], []], $this->buildMonthly($eCustomer), 'sans celle du client seule, elle se refuse encore');

	}

	public function testAPrivateCustomerIsNeverAsked(): void {

		$this->setClock('2027-09-01 08:00:00');

		// Avec un SIRET : sans lui, c'est son absence qui écarterait l'adresse, et non le type du client
		$eCustomer = $this->setSiret(CustomerLib::getById($this->getCustomer()['id']), '00000005900014');

		$this->assertEquals([], $eCustomer->getElectronicInvoiceErrors($this->eStructure), 'l\'adresse d\'un particulier n\'est pas exigée');
		$this->assertEquals([], $this->getEmptyAddressErrors('structureElectronicAddress', $eCustomer), 'la vôtre non plus');
		$this->assertEquals([[], [$eCustomer['id']]], $this->buildMonthly($eCustomer), 'et la facturation mensuelle prépare sa facture');

		$eInvoice = InvoiceLib::getNew($this->eStructure, Invoice::FINAL);
		$eInvoice['customer'] = $eCustomer;

		$this->assertEquals([], $eInvoice->getElectronicAddressProperties(), 'le formulaire ne demande aucune adresse');

	}

	/**
	 * Un professionnel établi hors de France, sans SIRET : sa facture ne passe pas par une plateforme
	 * agréée (CGI, art. 289 bis, I), ni son adresse ni la vôtre ne sont exigées.
	 */
	private function getCustomerProAbroad(): Customer {

		$eCustomer = $this->getCustomerProComplete();
		$eCustomer['siret'] = NULL;
		$eCustomer['invoiceCountry'] = \user\CountryLib::getByCode('IE');

		// Sans build() : il ne vérifie que le format du SIRET et l'existence du pays, que remplissent d'office un SIRET vide et un pays lu en base.
		CustomerLib::update($eCustomer, ['siret', 'invoiceCountry']);

		return CustomerLib::getById($eCustomer['id']);

	}

	public function testACustomerAbroadIsNeverAsked(): void {

		$this->setClock('2027-09-01 08:00:00');

		$eCustomer = $this->getCustomerProAbroad();

		$this->assertFalse($eCustomer->isElectronicInvoicing($this->eStructure), 'un client établi en Irlande ne reçoit pas ses factures par une plateforme agréée');
		$this->assertEquals([], $eCustomer->getElectronicInvoiceErrors($this->eStructure), 'son adresse n\'est pas exigée');
		$this->assertEquals([], $this->getEmptyAddressErrors('structureElectronicAddress', $eCustomer), 'la vôtre non plus');
		$this->assertEquals([], $this->getEmptyAddressErrors('customerElectronicAddress', $eCustomer), 'ni la sienne à la création');
		$this->assertEquals([[], [$eCustomer['id']]], $this->buildMonthly($eCustomer), 'et la facturation mensuelle prépare sa facture');

		$eInvoice = InvoiceLib::getNew($this->eStructure, Invoice::FINAL);
		$eInvoice['customer'] = $eCustomer;

		$this->assertEquals([], $eInvoice->getElectronicAddressProperties(), 'le formulaire ne demande aucune adresse');

	}

	public function testASiretWithACountryAbroadIsNotEnough(): void {

		$this->setClock('2027-09-01 08:00:00');

		$eCustomer = $this->getCustomerProComplete();
		$eCustomer['invoiceCountry'] = \user\CountryLib::getByCode('IE');

		$this->assertFalse($eCustomer->isElectronicInvoicing($this->eStructure), 'le SIRET seul ne fait pas un client établi en France');

	}

	public function testAStructureAbroadIsNeverAsked(): void {

		$this->setClock('2027-09-01 08:00:00');

		// Une copie en mémoire : le pays du siège est la seule chose que la borne lit sur la structure.
		$eStructure = clone $this->eStructure;
		$eStructure['legalCountry'] = \user\CountryLib::getByCode('BE');

		$eCustomer = $this->getCustomerProComplete();

		$this->assertTrue($eCustomer->isElectronicInvoicing($this->eStructure), 'le client du décor est soumis à une structure française');
		$this->assertFalse($eCustomer->isElectronicInvoicing($eStructure), 'mais pas à une structure belge');
		$this->assertEquals([], $eCustomer->getElectronicInvoiceErrors($eStructure), 'la structure belge n\'a pas à demander son adresse');
		$this->assertEquals([], $this->getEmptyAddressErrors('structureElectronicAddress', $eCustomer, $eStructure), 'ni à porter la sienne');
		$this->assertEquals([[], [$eCustomer['id']]], $this->buildMonthly($eCustomer, $eStructure), 'et sa facturation mensuelle prépare la facture, sans l\'une ni l\'autre adresse');

	}

	/**
	 * Une facture prête à partir, montée en mémoire : seul son client change d'un cas à l'autre.
	 */
	private function acceptsInvoicing(Customer $eCustomer): bool {

		$eInvoice = InvoiceLib::getNew($this->eStructure, Invoice::FINAL);
		$eInvoice->merge([
			'customer' => $eCustomer,
			'status' => Invoice::GENERATED,
			'content' => new PdfContent(['id' => 1]),
			'dueDate' => '2027-10-01',
			'priceExcludingVat' => 100.0,
		]);

		return $eInvoice->acceptInvoicing();

	}

	public function testOnlyACustomerInTheScopeIsSentToThePlatform(): void {

		if($this->assertDecorPresent($this->eStructure->acceptInvoicing(), 'la structure '.static::STRUCTURE.' émet par une plateforme agréée') === FALSE) {
			return;
		}

		$this->assertTrue($this->acceptsInvoicing($this->getCustomerProComplete()), 'la facture d\'un pro français avec SIRET part par la plateforme');
		$this->assertFalse($this->acceptsInvoicing($this->getCustomerProAbroad()), 'celle d\'un pro établi en Irlande non');

	}

	public function testAFrenchProWithoutSiretStaysInTheScope(): void {

		if($this->assertDecorPresent($this->eStructure->acceptInvoicing(), 'la structure '.static::STRUCTURE.' émet par une plateforme agréée') === FALSE) {
			return;
		}

		$this->setClock('2027-09-01 08:00:00');

		$eCustomer = $this->setSiret($this->getCustomerProComplete(), NULL);

		$this->assertTrue($eCustomer->isElectronicInvoicing($this->eStructure), 'un pro français sans SIRET reste dans le champ');
		$this->assertTrue($this->acceptsInvoicing($eCustomer), 'sa facture reste ouverte à l\'envoi par la plateforme');
		$this->assertEquals(['selling\Customer::siret.invoice'], $eCustomer->getInvoiceErrors(), 'c\'est le SIRET qui est réclamé');
		$this->assertEquals([], $eCustomer->getElectronicInvoiceErrors($this->eStructure), 'et pas encore son adresse électronique');

		$eInvoice = InvoiceLib::getNew($this->eStructure, Invoice::FINAL);
		$eInvoice['customer'] = $eCustomer;

		$this->assertEquals(['structureElectronicAddress'], $eInvoice->getElectronicAddressProperties(), 'le formulaire demande la vôtre seulement');

		$this->assertEquals([['Customer::siret.invoice'], []], $this->buildMonthly($eCustomer), 'la facturation mensuelle réclame le SIRET, et aucune adresse');

	}

	/**
	 * Une facture dont les deux adresses sont posées, relue comme la page du panneau la lit : le panneau
	 * montre alors les deux adresses, et le client porte déjà la sienne.
	 */
	private function createInvoiceToConfigure(): Invoice {

		$eCustomer = $this->getCustomerProComplete();
		$this->setElectronicAddress($eCustomer, '0225:000000059');

		$eInvoice = $this->createInvoice($eCustomer, '0225:000000059', $this->getStructureElectronicAddress());

		return InvoiceLib::getById($eInvoice['id']);

	}

	private function getStructureElectronicAddress(): string {
		return '0225:'.mb_substr($this->eStructure['siret'], 0, 9);
	}

	public function testAModifiedAddressJoinsTheCustomer(): void {

		$eInvoice = $this->createInvoiceToConfigure();

		$properties = InvoicingLib::prepareElectronicAddresses($eInvoice, [
			'customerElectronicAddress' => '0225:000000059_ACHATS',
			'structureElectronicAddress' => $this->getStructureElectronicAddress(),
		]);

		$this->assertEquals(['customerElectronicAddress', 'structureElectronicAddress'], $properties, 'le panneau porte les deux adresses');
		$this->assertEquals('0225:000000059_ACHATS', InvoiceLib::getById($eInvoice['id'])['customerElectronicAddress'], 'la facture prend l\'adresse saisie');
		$this->assertEquals('0225:000000059_ACHATS', CustomerLib::getById($eInvoice['customer']['id'])['electronicAddress'], 'la fiche du client aussi, sans case à cocher');

	}

	public function testAnUnchangedAddressWritesNothingOnTheCustomer(): void {

		$eInvoice = $this->createInvoiceToConfigure();

		// La fiche change en base derrière l'élément chargé : si la saisie, égale à l'adresse chargée,
		// écrivait sur la fiche, elle remplacerait cette valeur.
		$eCustomer = CustomerLib::getById($eInvoice['customer']['id']);
		$this->setElectronicAddress($eCustomer, '0225:000000059_TEMOIN');

		InvoicingLib::prepareElectronicAddresses($eInvoice, [
			'customerElectronicAddress' => '0225:000000059',
			'structureElectronicAddress' => $this->getStructureElectronicAddress(),
		]);

		$this->assertEquals('0225:000000059_TEMOIN', CustomerLib::getById($eInvoice['customer']['id'])['electronicAddress'], 'une adresse inchangée n\'écrit rien sur la fiche');

	}

	public function testAnOutdatedInvoiceAddressDoesNotOverwriteTheCustomer(): void {

		$eInvoice = $this->createInvoiceToConfigure();

		// La fiche a été corrigée après la facture : le panneau préremplit l'adresse de la facture,
		// et l'utilisateur la valide sans y toucher.
		$eCustomer = CustomerLib::getById($eInvoice['customer']['id']);
		$this->setElectronicAddress($eCustomer, '0225:000000059_NEUVE');

		$eInvoice = InvoiceLib::getById($eInvoice['id']);

		InvoicingLib::prepareElectronicAddresses($eInvoice, [
			'customerElectronicAddress' => '0225:000000059',
			'structureElectronicAddress' => $this->getStructureElectronicAddress(),
		]);

		$this->assertEquals('0225:000000059_NEUVE', CustomerLib::getById($eInvoice['customer']['id'])['electronicAddress'], 'l\'adresse de la facture, validée sans modification, ne remplace pas celle de la fiche');

	}

	public function testSpacesAroundAnUnchangedAddressDoNotOverwriteTheCustomer(): void {

		$eInvoice = $this->createInvoiceToConfigure();

		$eCustomer = CustomerLib::getById($eInvoice['customer']['id']);
		$this->setElectronicAddress($eCustomer, '0225:000000059_NEUVE');

		$eInvoice = InvoiceLib::getById($eInvoice['id']);

		// L'adresse préremplie recollée avec des espaces : build() les rogne, ce n'est pas une modification
		InvoicingLib::prepareElectronicAddresses($eInvoice, [
			'customerElectronicAddress' => ' 0225:000000059 ',
			'structureElectronicAddress' => $this->getStructureElectronicAddress(),
		]);

		$this->assertEquals('0225:000000059_NEUVE', CustomerLib::getById($eInvoice['customer']['id'])['electronicAddress'], 'une adresse inchangée à des espaces près ne remplace pas celle de la fiche');

	}

	public function testNoAddressLeavesTheCustomerAlone(): void {

		$eCustomer = CustomerLib::getById($this->getCustomerPro()['id']);

		$this->createInvoice($eCustomer, NULL);

		$this->assertEquals(NULL, CustomerLib::getById($eCustomer['id'])['electronicAddress'], 'un client sans adresse n\'en reçoit aucune');

		$this->setElectronicAddress($eCustomer, '0225:987654321');

		$this->createInvoice($eCustomer, NULL);

		$this->assertEquals('0225:987654321', CustomerLib::getById($eCustomer['id'])['electronicAddress'], 'un client qui en a une la garde');

	}

	/**
	 * Le client change d'établissement : de La Réunion, un pays distinct qui compte comme la France pour le SIRET
	 * (`UserSetting::COUNTRY_FRANCE`), vers la métropole. Son adresse électronique porte son SIREN, qui ne change pas.
	 */
	public function testPageSavesTheSiretAndTheCountry(): void {

		$eCustomer = $this->createCustomerReunion('Restaurant du port');
		$eCustomerOther = $this->createCustomerReunion('Restaurant du volcan');

		$eCountryFrance = \user\CountryLib::getByCode('FR');

		$thrown = $this->replayPage('selling/customer', 'doUpdateForElectronicAddress', 'POST', $this->getAdmin(), [
			'id' => (string)$eCustomer['id'],
			'siret' => '000 000 059 00022',
			'invoiceCountry' => (string)$eCountryFrance['id'],
		]);

		$this->assertTrue($thrown instanceof \ViewAction, 'l\'enregistrement passe ('.$this->describeThrown($thrown).')');

		$eCustomerRead = CustomerLib::getById($eCustomer['id']);

		$this->assertEquals('00000005900022', $eCustomerRead['siret'], 'le SIRET posté est en base, sans ses espaces');
		$this->assertTrue($eCustomerRead['invoiceCountry']->is($eCountryFrance), 'avec le pays posté');
		$this->assertEquals('0225:000000059', $eCustomerRead['electronicAddress'], 'l\'adresse électronique n\'a pas bougé');

		$eCustomerOtherRead = CustomerLib::getById($eCustomerOther['id']);

		$this->assertEquals('00000005900014', $eCustomerOtherRead['siret'], 'l\'autre client garde son SIRET');
		$this->assertTrue($eCustomerOtherRead['invoiceCountry']->is(\user\CountryLib::getByCode('RE')), 'et son pays');

	}

	private function createCustomerReunion(string $name): Customer {

		$eCountry = \user\CountryLib::getByCode('RE');

		// Sans build() : il vérifierait les formats du SIRET, de l'adresse et de l'e-mail, écrits ici dans leur forme
		// enregistrée.
		$eCustomer = new Customer([
			'structure' => $this->eStructure,
			'type' => Customer::PRO,
			'destination' => NULL,
			'commercialName' => $name,
			'email' => 'catalog-fixture-ai-reunion-'.uniqid().'@example.org',
			'siret' => '00000005900014',
			'electronicAddress' => '0225:000000059',
			'invoiceCountry' => $eCountry,
			'deliveryCountry' => $eCountry,
		]);

		CustomerLib::create($eCustomer);

		return $eCustomer;

	}

}
?>
