<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';

/**
 * Ce qu'une fiche absorbée par une fusion ne garde plus.
 *
 * Une fusion verse sur la fiche conservée les e-mails qu'une boutique collective a posés sous la structure qui la tient,
 * et pas seulement ceux de la structure du client. Une commande passée sans compte avec l'adresse d'une fiche absorbée
 * va à la fiche conservée quand aucun compte ne la porte, sinon à une fiche neuve, jamais à la fiche absorbée. Ce
 * qu'une fiche absorbée porte encore se verse sur la fiche conservée au bout de la chaîne des fusions
 * (`CustomerMergeLib::moveLeftovers()`, reprise de migration/2026-12-21-fiches-absorbees.md).
 *
 * La commande sans compte s'éprouve par `ShopLib::getOrAutocreateCustomer()`, le point où la boutique choisit la fiche,
 * et non par la page de commande.
 *
 * Tout se joue en transaction annulée par `TransactionTest`.
 *
 * Lancement : dev/test package=selling file=CustomerMergeAbsorbed
 */
class CustomerMergeAbsorbedTest extends \dev\TransactionTest {

	use \structure\StructureConnectionFixture;

	const STRUCTURE = \structure\FixtureLib::F1;
	const STRUCTURE_SHOP = \structure\FixtureLib::F2;

	protected \structure\Structure $eStructure;

	public function init(): void {

		$this->eStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(self::STRUCTURE)
			->get();

		$this->assertDecorPresent($this->eStructure->notEmpty(), 'Structure du décor #'.self::STRUCTURE);

	}

	protected function getTransactionModel(): \ModuleModel {
		return new CustomerModel();
	}

	public function setUp(): void {

		parent::setUp();

		$this->openStructure($this->eStructure);

	}

	protected function createCustomer(array $values = []): Customer {

		$e = new Customer($values + [
			'structure' => $this->eStructure,
			'type' => Customer::PRIVATE,
			'destination' => Customer::INDIVIDUAL,
			'firstName' => 'Absorbée',
			'lastName' => 'Test'.uniqid(),
			'email' => 'zztest.absorbee-'.uniqid().'@example.org',
			'invoiceCountry' => $this->eStructure['legalCountry'],
			'deliveryCountry' => $this->eStructure['legalCountry'],
			'user' => new \user\User()
		]);

		CustomerLib::create($e);

		return $this->reload($e);

	}

	protected function reload(Customer $e): Customer {

		return Customer::model()
			->select(CustomerMergeLib::getSelection())
			->whereId($e['id'])
			->get();

	}

	protected function merge(Customer $eCustomerKept, Customer $eCustomerMerged): void {

		$fw = new \FailWatch();

		CustomerMergeLib::merge($this->reload($eCustomerKept), $this->reload($eCustomerMerged));

		$this->assertTrue($fw->ok(), 'témoin : la fusion passe, '.json_encode($fw->get()));

	}

	/** Un e-mail posé sur la fiche, sous la structure qui l'envoie. */
	protected function createEmail(Customer $eCustomer, int $structure): \mail\Email {

		$eEmail = new \mail\Email([
			'structure' => new \structure\Structure(['id' => $structure]),
			'customer' => $eCustomer,
			'subject' => 'Commande validée',
			'fromEmail' => 'zztest@example.org',
			'fromName' => 'zzTest',
			'to' => $eCustomer['email'],
			'hasAttachment' => FALSE,
		]);

		\mail\Email::model()->insert($eEmail);

		return $eEmail;

	}

	protected function getEmailCustomer(\mail\Email $eEmail): int {

		return \mail\Email::model()
			->select(['customer'])
			->whereId($eEmail)
			->get()['customer']['id'];

	}

	/** Une vente livrée du client, sans article : seul son client est éprouvé. */
	protected function createSale(Customer $eCustomer): Sale {

		$eSale = new Sale([
			'structure' => $this->eStructure,
			'profile' => Sale::SALE,
			'customer' => $eCustomer,
			'type' => $eCustomer['type'],
			'taxes' => Sale::INCLUDING,
			'hasVat' => TRUE,
			'vatApplication' => Sale::NORMAL,
			'preparationStatus' => Sale::DELIVERED,
			'deliveredAt' => \Clock::date(),
			'shop' => new \shop\Shop(),
			'shopDate' => new \shop\Date(),
		]);

		// Sans `build()`, qui jugerait la saisie du formulaire de vente, que le test fixe à des valeurs valides
		SaleLib::create($eSale);

		return $eSale;

	}

	protected function getSaleCustomer(Sale $eSale): int {

		return Sale::model()
			->select(['customer'])
			->whereId($eSale)
			->get()['customer']['id'];

	}

	/** Le visiteur d'une boutique sans compte, tel que la boutique le construit avant de chercher sa fiche. */
	protected function getAnonymous(string $email): \user\User {

		return new \user\User([
			'type' => \user\User::PRIVATE,
			'visibility' => \user\User::PUBLIC,
			'firstName' => 'Visiteur',
			'lastName' => 'Sans compte',
			'email' => $email,
			'phone' => NULL,
			'deliveryCountry' => new \user\Country(),
			'deliveryStreet1' => NULL,
			'deliveryStreet2' => NULL,
			'deliveryPostcode' => NULL,
			'deliveryCity' => NULL,
		]);

	}

	public function testMergeMovesSharedShopEmails(): void {

		$eCustomerKept = $this->createCustomer();
		$eCustomerMerged = $this->createCustomer();

		$eEmailOwn = $this->createEmail($eCustomerMerged, self::STRUCTURE);
		$eEmailShop = $this->createEmail($eCustomerMerged, self::STRUCTURE_SHOP);

		$this->merge($eCustomerKept, $eCustomerMerged);

		$this->assertEquals($eCustomerKept['id'], $this->getEmailCustomer($eEmailOwn), 'témoin : l\'e-mail de la structure du client suit la fusion');
		$this->assertEquals($eCustomerKept['id'], $this->getEmailCustomer($eEmailShop), 'l\'e-mail d\'une boutique collective tenue par une autre structure suit la fusion');

	}

	public function testAnonymousOrderGoesToKeptCustomer(): void {

		$eCustomerKept = $this->createCustomer();
		$eCustomerMerged = $this->createCustomer();

		$this->assertEquals($eCustomerMerged['id'], \shop\ShopLib::getOrAutocreateCustomer($this->getAnonymous($eCustomerMerged['email']), $this->eStructure)['id'], 'témoin : avant la fusion, la commande sans compte va à la fiche de son adresse');

		$this->merge($eCustomerKept, $eCustomerMerged);

		$eCustomer = \shop\ShopLib::getOrAutocreateCustomer($this->getAnonymous($eCustomerMerged['email']), $this->eStructure);

		$this->assertEquals($eCustomerKept['id'], $eCustomer['id'], 'après la fusion, la commande sans compte va à la fiche conservée');

	}

	public function testAnonymousOrderDoesNotJoinAnAccount(): void {

		$eUser = new \user\User([
			'firstName' => 'zzTest',
			'lastName' => 'Absorbée',
			'email' => 'zztest.absorbee-compte-'.uniqid().'@example.org',
			'visibility' => \user\User::PRIVATE,
			'roleCustomer' => TRUE,
			'roleProducer' => FALSE,
			'roleConsultant' => FALSE,
			'roleTeacher' => FALSE
		]);

		// Sans `build()`, qui vérifierait ce qu'un formulaire d'inscription poste : le test veut exactement ces valeurs
		\user\UserLib::create($eUser);

		$eCustomerKept = $this->createCustomer(['user' => $eUser, 'email' => $eUser['email']]);
		$eCustomerMerged = $this->createCustomer();

		$this->merge($eCustomerKept, $eCustomerMerged);

		$this->assertEquals($eUser['id'], $this->reload($eCustomerKept)['user']['id'], 'témoin : la fiche conservée porte un compte');

		$eCustomer = \shop\ShopLib::getOrAutocreateCustomer($this->getAnonymous($eCustomerMerged['email']), $this->eStructure);

		$this->assertTrue($eCustomer->notEmpty(), 'la commande sans compte reçoit une fiche');
		$this->assertFalse($eCustomer->is($eCustomerMerged), 'pas la fiche absorbée');
		$this->assertFalse($eCustomer->is($eCustomerKept), 'pas la fiche conservée, que porte un compte');
		$this->assertTrue($this->reload($eCustomer)['mergedTo']->empty(), 'une fiche active');

	}

	public function testLeftoversMoveToTheEndOfTheChain(): void {

		$eCustomerFirst = $this->createCustomer();
		$eCustomerSecond = $this->createCustomer();
		$eCustomerThird = $this->createCustomer();

		$this->merge($eCustomerSecond, $eCustomerFirst);
		$this->merge($eCustomerThird, $eCustomerSecond);

		// Ce qu'une commande sans compte posait sur la fiche absorbée avant le correctif, et ce que la fusion y laissait
		$eSale = $this->createSale($this->reload($eCustomerFirst));
		$eEmailShop = $this->createEmail($eCustomerFirst, self::STRUCTURE_SHOP);

		$eCustomerOther = $this->createCustomer();
		$eSaleOther = $this->createSale($eCustomerOther);

		$this->assertTrue(\external\ExternalSetting::isEnabled($this->eStructure), 'témoin : les documents importés suivent aussi');

		// Les seules propriétés que chargeait le script de migration/2026-12-21-fiches-absorbees.md
		$eCustomerLeftover = Customer::model()
			->select(['id', 'structure', 'mergedTo'])
			->whereId($eCustomerFirst['id'])
			->get();

		$eCustomerKept = CustomerMergeLib::moveLeftovers($eCustomerLeftover);

		$this->assertEquals($eCustomerThird['id'], $eCustomerKept['id'], 'la fiche conservée est le bout de la chaîne');
		$this->assertEquals($eCustomerThird['id'], $this->getSaleCustomer($eSale), 'la vente passe sur la fiche conservée');
		$this->assertEquals($eCustomerThird['id'], $this->getEmailCustomer($eEmailShop), 'l\'e-mail de la boutique collective aussi');
		$this->assertEquals($eCustomerOther['id'], $this->getSaleCustomer($eSaleOther), 'la vente d\'un autre client ne bouge pas');

	}

}
?>
