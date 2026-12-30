<?php
namespace mail;

/**
 * Le filtre « période » de la liste des contacts, que reprend la source « période » d'une campagne,
 * retient les contacts qui ont acheté chez la structure ces derniers mois. Il lit les ventes livrées
 * dans la base commune, où la structure est une colonne : sans borne, l'achat fait chez une autre
 * structure par une adresse que la structure connaît suffisait à faire entrer le contact dans la
 * liste filtrée, donc dans les destinataires de la campagne.
 *
 * Les lignes s'écrivent par les modèles, sans `build()` : seule compte leur combinaison de structure,
 * d'adresse et d'état de livraison, et `SaleLib::create()` connecterait la base de la structure, ce
 * qui validerait la transaction de la méthode. Tout vit dans la base commune, que la transaction de
 * `TransactionTest` annule.
 *
 * Lancement : dev/test package=mail file=ContactSearchPeriod
 */
class ContactSearchPeriodTest extends \dev\TransactionTest {

	const EMAIL = 'contact-periode@example.org';

	protected function getTransactionModel(): \ModuleModel {
		return new ContactModel();
	}

	public function testASaleFromAnotherStructureDoesNotCount(): void {

		$eStructure = $this->getStructure(\structure\FixtureLib::F1);
		$eStructureOther = $this->getStructure(\structure\FixtureLib::F2);

		$this->createContact($eStructure);
		$this->createDeliveredSale($eStructureOther);

		$this->assertEquals([], $this->getEmailsByPeriod($eStructure), 'l\'achat chez une autre structure ne fait pas entrer le contact');

	}

	public function testASaleFromTheStructureCounts(): void {

		$eStructure = $this->getStructure(\structure\FixtureLib::F1);

		$this->createContact($eStructure);
		$this->createDeliveredSale($eStructure);

		$this->assertEquals([self::EMAIL], $this->getEmailsByPeriod($eStructure), 'l\'achat chez la structure fait entrer le contact');

	}

	private function getStructure(int $id): \structure\Structure {

		$eStructure = \structure\Structure::model()
			->select(['id'])
			->whereId($id)
			->get();

		$this->assertDecorPresent($eStructure->notEmpty(), 'la structure '.$id.' du décor');

		return $eStructure;

	}

	private function getEmailsByPeriod(\structure\Structure $eStructure): array {

		$search = ContactLib::getSearch($eStructure);
		$search->set('period', 1);
		$search->set('email', self::EMAIL);

		return array_values(ContactLib::getByStructure($eStructure, search: $search)->getColumn('email'));

	}

	private function createContact(\structure\Structure $eStructure): void {

		// Écriture directe : le test ne lit du contact que sa structure et son adresse
		$eContact = new Contact([
			'structure' => $eStructure,
			'email' => self::EMAIL,
		]);

		Contact::model()->insert($eContact);

	}

	private function createDeliveredSale(\structure\Structure $eStructure): void {

		$eCustomer = new \selling\Customer([
			'structure' => $eStructure,
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'name' => 'Client période',
			'email' => self::EMAIL,
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		// Écriture directe : la fiche ne sert qu'à porter l'adresse et le type de client que le filtre lit
		\selling\Customer::model()->insert($eCustomer);

		// Écriture directe : seuls la structure, le client, le profil et la livraison comptent pour le filtre
		$eSale = new \selling\Sale([
			'structure' => $eStructure,
			'customer' => $eCustomer,
			'profile' => \selling\Sale::SALE,
			'taxes' => \selling\Sale::INCLUDING,
			'type' => \selling\Customer::PRIVATE,
			'hasVat' => TRUE,
			'priceExcludingVat' => 10.0,
			'priceIncludingVat' => 10.55,
			'preparationStatus' => \selling\Sale::DELIVERED,
			'deliveredAt' => \Clock::date(),
		]);

		\selling\Sale::model()->insert($eSale);

	}

}
?>
