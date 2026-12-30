<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';

/**
 * Les écritures d'une vente, d'un document de vente et d'une fiche client que la page garde par un `accept*` jugé sur sa
 * lecture : une autre requête change l'état entre cette lecture et l'appel du Lib, et l'écriture se juge sur l'état
 * qu'elle trouve en base.
 *
 * La course se joue en séquence, comme dans `InvoiceLockedGuard` : l'élément de la page est lu, une écriture directe
 * fait celle de l'autre requête, puis le Lib reçoit l'élément d'avant.
 *
 * Décor : F2, des clients, une vente confirmée, un bon de livraison sans contenu, une boutique privée et sa date, créés
 * le temps d'une méthode.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=selling file=SaleLockedGuard
 */
class SaleLockedGuardTest extends \dev\TransactionTest {

	use \structure\StructureConnectionFixture;

	private \structure\Structure $eStructure;

	protected function getTransactionModel(): \ModuleModel {
		return Sale::model();
	}

	public function setUp(): void {

		parent::setUp();

		$this->eStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(\structure\FixtureLib::F2)
			->get();

		if($this->assertDecorPresent($this->eStructure->notEmpty(), 'la structure F2 du décor') === FALSE) {
			return;
		}

		$this->openStructure($this->eStructure);

	}

	/** Une vente livrée entre la lecture de la page et l'association ne rejoint pas la boutique. */
	public function testAssociateShopRefusedOnceDelivered(): void {

		$eUserInitial = \user\ConnectionLib::getOnline();

		try {

			$eDate = $this->createShopDate();

			$eSaleRead = $this->createSale();

			$this->assertTrue($eSaleRead->acceptAssociateShop(), 'la vente lue est de celles que le panneau associe');

			$this->writeConcurrently($eSaleRead, ['preparationStatus' => Sale::DELIVERED]);

			$fw = new \FailWatch();

			SaleLib::associateShop($eSaleRead, ['shopDate' => $eDate['id']]);

			$this->assertEquals('selling\\Sale::shop.locked', $fw->getLast(), 'l\'association est refusée par le message de la page');
			$this->assertTrue($this->readSale($eSaleRead)['shop']->empty(), 'la vente reste hors boutique');

		} finally {
			\user\ConnectionLib::setOnline($eUserInitial);
		}

	}

	/** Une vente close entre la lecture de la page et le changement de client garde son client. */
	public function testUpdateCustomerRefusedOnceClosed(): void {

		$eSaleRead = $this->createSale();
		$eCustomerOther = $this->createCustomer();

		$this->assertTrue($eSaleRead->acceptUpdateCustomer(), 'la vente lue accepte un autre client');

		$this->writeConcurrently($eSaleRead, ['closed' => TRUE]);

		$fw = new \FailWatch();

		SaleLib::updateCustomerLocked($eSaleRead, $eCustomerOther);

		$this->assertEquals('selling\\Sale::customer.locked', $fw->getLast(), 'le changement est refusé par le message de la page');
		$this->assertTrue($this->readSale($eSaleRead)['customer']->is($eSaleRead['customer']), 'la vente garde son client');

	}

	/** Deux envois d'un bon de livraison partis ensemble l'ont lu jamais envoyé : le second ne passe pas. */
	public function testDocumentEmailedOnce(): void {

		$eSale = $this->createSale();

		// Sans build() ni `PdfLib::generateBusiness()`, dont le rendu demande Chrome : un bon de livraison jamais envoyé,
		// sans contenu, que la porte de l'envoi ne lit pas
		$ePdfRead = new Pdf([
			'type' => Pdf::DELIVERY_NOTE,
			'sale' => $eSale,
			'name' => 'BL-VERROU-'.uniqid(),
			'structure' => $this->eStructure,
			'content' => new PdfContent(),
			'version' => 1,
			'emailedAt' => NULL,
			'createdAt' => Pdf::model()->now(),
		]);

		Pdf::model()->insert($ePdfRead);

		Pdf::model()->update($ePdfRead, ['emailedAt' => '2026-01-01 00:00:00']);

		$this->assertFalse(PdfLib::updateEmailed($ePdfRead), 'le second envoi ne passe pas la porte');

		$emailedAt = Pdf::model()
			->select('emailedAt')
			->whereId($ePdfRead)
			->get()['emailedAt'];

		$this->assertEquals('2026-01-01 00:00:00', $emailedAt, 'la date du premier envoi reste');

	}

	/** Une fiche absorbée ailleurs entre la lecture de la page et la fusion ne s'absorbe pas une seconde fois. */
	public function testMergeRefusedOnceMergedElsewhere(): void {

		$eCustomerKept = $this->createCustomer();
		$eCustomerMergedRead = $this->createCustomer();
		$eCustomerThird = $this->createCustomer();

		Customer::model()->update($eCustomerMergedRead, ['mergedTo' => $eCustomerThird]);

		$fw = new \FailWatch();

		CustomerMergeLib::merge($eCustomerKept, $eCustomerMergedRead);

		$this->assertEquals('selling\\Customer::merge.merged', $fw->getLast(), 'la fusion est refusée');

		$mergedTo = Customer::model()
			->select('mergedTo')
			->whereId($eCustomerMergedRead)
			->get()['mergedTo'];

		$this->assertTrue($mergedTo->is($eCustomerThird), 'la fiche reste absorbée par la première fusion');

	}

	/** Une fiche qui a servi une cagnotte depuis la lecture de la page n'est plus absorbable. */
	public function testMergeRefusedOnceWalletUsed(): void {

		$eCustomerKept = $this->createCustomer();
		$eCustomerMergedRead = $this->createCustomer();

		Customer::model()->update($eCustomerMergedRead, ['usedWallet' => TRUE]);

		$fw = new \FailWatch();

		CustomerMergeLib::merge($eCustomerKept, $eCustomerMergedRead);

		$this->assertEquals('selling\\Customer::merge.wallet', $fw->getLast(), 'la fusion est refusée');

		$mergedTo = Customer::model()
			->select('mergedTo')
			->whereId($eCustomerMergedRead)
			->get()['mergedTo'];

		$this->assertTrue($mergedTo->empty(), 'la fiche n\'est pas absorbée');

	}

	/** Un compte client attaché à la fiche absorbée depuis la lecture de la page, autre que celui de la fiche conservée. */
	public function testMergeRefusedOnceUserAttached(): void {

		[$userKept, $userMerged] = \user\User::model()
			->select(['id'])
			->join(Customer::model(), 'm1.id = m2.user AND m2.structure = '.$this->eStructure['id'], 'LEFT')
			->where('m2.id IS NULL')
			->where('m1.status = '.\user\User::model()->format(\user\User::ACTIVE))
			->getColumn('id', 0, 2);

		$eCustomerKept = $this->createCustomer();
		Customer::model()->update($eCustomerKept, ['user' => $userKept]);
		$eCustomerKept = Customer::model()->select(CustomerMergeLib::getSelection())->whereId($eCustomerKept)->get();

		$eCustomerMergedRead = $this->createCustomer();

		Customer::model()->update($eCustomerMergedRead, ['user' => $userMerged]);

		$fw = new \FailWatch();

		CustomerMergeLib::merge($eCustomerKept, $eCustomerMergedRead);

		$this->assertEquals('selling\\Customer::merge.users', $fw->getLast(), 'la fusion est refusée');
		$this->assertTrue($this->readMergedTo($eCustomerMergedRead)->empty(), 'la fiche n\'est pas absorbée');

	}

	/** Une fiche effacée depuis la lecture de la page ne s'absorbe pas sur l'ancienne lecture. */
	public function testMergeRefusedOnceDeleted(): void {

		$eCustomerKept = $this->createCustomer();
		$eCustomerMergedRead = $this->createCustomer();

		Customer::model()->delete($eCustomerMergedRead);

		$fw = new \FailWatch();

		CustomerMergeLib::merge($eCustomerKept, $eCustomerMergedRead);

		$this->assertEquals('selling\\Customer::merge.deleted', $fw->getLast(), 'la fusion est refusée');

	}

	private function readMergedTo(Customer $eCustomer): Customer {

		return Customer::model()
			->select('mergedTo')
			->whereId($eCustomer)
			->get()['mergedTo'];

	}

	/** L'écriture de l'autre requête, directe : elle pose l'état que la page n'a pas lu (dispense de `build()` d'un test). */
	private function writeConcurrently(Sale $eSale, array $values): void {

		Sale::model()->update($eSale, $values);

	}

	private function readSale(Sale $eSale): Sale {

		return Sale::model()
			->select(['customer', 'shop'])
			->whereId($eSale)
			->get();

	}

	private function createCustomer(): Customer {

		// Monté sans build() : le formulaire du client vérifierait l'adresse et le pays, que ce test ne lit pas
		$eCustomer = new Customer([
			'structure' => $this->eStructure,
			'type' => Customer::PRIVATE,
			'destination' => Customer::INDIVIDUAL,
			'firstName' => 'Verrou',
			'lastName' => 'Zzvente'.uniqid(),
			'invoiceCountry' => $this->eStructure['legalCountry'],
			'deliveryCountry' => $this->eStructure['legalCountry'],
			'user' => new \user\User()
		]);

		CustomerLib::create($eCustomer);

		return Customer::model()
			->select(CustomerMergeLib::getSelection())
			->whereId($eCustomer['id'])
			->get();

	}

	/** Une vente confirmée hors boutique, construite comme dans `SaleAssociateShopRequired`. */
	private function createSale(): Sale {

		$eCustomer = $this->createCustomer();

		$eSale = new Sale([
			'structure' => $this->eStructure,
			'profile' => Sale::SALE
		]);

		$fw = new \FailWatch();

		$eSale->build(SaleLib::getPropertiesCreate()($eSale), [
			'customer' => $eCustomer['id'],
			'deliveredAt' => \Clock::date(),
			'preparationStatus' => Sale::CONFIRMED
		], new \PropertyList('create'));

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('vente refusée : '.json_encode($fw->get())));

		SaleLib::create($eSale);

		return SaleLib::getById($eSale['id']);

	}

	/**
	 * Une boutique privée de la structure et une date ouverte, sans `build()`, qui jugerait le formulaire (forme de
	 * `ReconciliationBasket`). La date se construit sous l'utilisateur de l'API, qui écrit pour la structure.
	 */
	private function createShopDate(): \shop\Date {

		\user\ConnectionLib::setOnline(\user\UserLib::getById(\user\UserSetting::$apiUserId));

		$eShop = new \shop\Shop([
			'name' => 'Boutique du verrou '.uniqid(),
			'fqn' => 'test-sale-locked-guard-'.uniqid(),
			'structure' => $this->eStructure,
			'type' => \shop\Shop::PRIVATE,
			'shared' => FALSE,
		]);

		\shop\ShopLib::create($eShop);

		$eDate = new \shop\Date([
			'shop' => $eShop,
			'type' => \shop\Date::PRIVATE,
			'structure' => $this->eStructure,
			'status' => \shop\Date::ACTIVE,
			'orderStartAt' => date('Y-m-d H:i:s', \Clock::shift('-3 days')),
			'orderEndAt' => date('Y-m-d H:i:s', \Clock::shift('+1 day')),
			'deliveryDate' => date('Y-m-d', \Clock::shift('+2 days')),
			'points' => [],
			'catalogs' => [],
			'source' => 'date-catalog',
		]);

		\shop\DateLib::create($eDate);

		return $eDate;

	}

}
?>
