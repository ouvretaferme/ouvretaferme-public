<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';

/**
 * Les écritures d'une facture que la page garde par un `accept*` jugé sur sa lecture : une autre requête change l'état
 * entre cette lecture et l'appel du Lib, et l'écriture se juge sur l'état qu'elle trouve en base.
 *
 * La course se joue en séquence : l'élément de la page est lu, une écriture directe en base fait celle de l'autre
 * requête, puis le Lib reçoit l'élément d'avant. Le verrou lui-même, qu'une seconde connexion seule verrait, est celui
 * de `ModuleModel::reloadForUpdate()` et de l'écriture conditionnelle, éprouvés par le cadriciel.
 *
 * Décor : F2, un client, une vente livrée et sa facture, créés le temps d'une méthode.
 *
 * Isolation : une transaction par méthode, annulée en tearDown(). L'heure n'est pas figée, comme dans
 * `InvoiceCreateTwice` : une facture datée avant la dernière de la structure serait refusée.
 *
 * Lancement : dev/test package=selling file=InvoiceLockedGuard
 */
class InvoiceLockedGuardTest extends \dev\TransactionTest {

	use \structure\StructureConnectionFixture;

	private \structure\Structure $eStructure;
	private Customer $eCustomer;

	protected function getTransactionModel(): \ModuleModel {
		return Invoice::model();
	}

	public function setUp(): void {

		parent::setUp();

		$this->eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F2);

		if($this->assertDecorPresent($this->eStructure->notEmpty(), 'la structure F2 du décor') === FALSE) {
			return;
		}

		$this->openStructure($this->eStructure);

		$this->eCustomer = $this->createCustomer();

	}

	/** Deux envois partis ensemble ont lu `emailedAt` vide : le second ne change rien et ne ferme pas la facture. */
	public function testEmailedOnce(): void {

		$eInvoiceRead = $this->createGenerated();

		$this->writeConcurrently($eInvoiceRead, ['emailedAt' => '2026-01-01 00:00:00']);

		$this->assertFalse(InvoiceLib::updateEmailed($eInvoiceRead), 'le second envoi ne passe pas la porte');
		$this->assertEquals('2026-01-01 00:00:00', $this->read($eInvoiceRead, 'emailedAt'), 'la date du premier envoi reste');
		$this->assertFalse($this->read($eInvoiceRead, 'closed'), 'et la facture reste ouverte');

		$eInvoiceFirst = $this->createGenerated();

		$this->assertTrue(InvoiceLib::updateEmailed($eInvoiceFirst), 'témoin : le premier envoi passe la porte');
		$this->assertDiffer(NULL, $this->read($eInvoiceFirst, 'emailedAt'), 'il est daté');
		$this->assertTrue($this->read($eInvoiceFirst, 'closed'), 'et il ferme la facture');

	}

	/** Deux relances parties ensemble ont lu la facture jamais relancée : la seconde ne part pas. */
	public function testRemindedOnce(): void {

		$eInvoiceRead = $this->createGenerated();

		$this->writeConcurrently($eInvoiceRead, ['remindedAt' => '2026-01-01']);

		$this->assertFalse(InvoiceLib::updateReminded($eInvoiceRead), 'la seconde relance ne passe pas la porte');
		$this->assertEquals('2026-01-01', $this->read($eInvoiceRead, 'remindedAt'), 'la date de la première relance reste');
		$this->assertEquals(NULL, $this->read($eInvoiceRead, 'secondRemindedAt'), 'la seconde relance ne s\'écrit pas à sa place');

		$eInvoiceFresh = InvoiceLib::getById($eInvoiceRead['id']);

		$this->assertTrue(InvoiceLib::updateReminded($eInvoiceFresh), 'la deuxième relance passe sur la facture relue');
		$this->assertEquals(\Clock::date(), $this->read($eInvoiceRead, 'secondRemindedAt'), 'la deuxième relance est datée');

	}

	/** Une facture importée en comptabilité entre la lecture de la page et l'annulation ne s'annule plus. */
	public function testCancelRefusedOnceAccounted(): void {

		$eInvoiceRead = $this->createGenerated();

		$this->writeConcurrently($eInvoiceRead, ['accountingHash' => 'lockedguard']);

		$fw = new \FailWatch();

		InvoiceLib::updateStatus($eInvoiceRead, Invoice::CANCELED);

		$this->assertEquals('selling\\Invoice::status.locked', $fw->getLast(), 'l\'annulation est refusée par le message de la page');
		$this->assertEquals(Invoice::GENERATED, $this->read($eInvoiceRead, 'status'), 'la facture reste générée');

	}

	/** Une facture close entre la lecture de la page et l'annulation ne s'annule plus. */
	public function testCancelRefusedOnceClosed(): void {

		$eInvoiceRead = $this->createGenerated();

		$this->writeConcurrently($eInvoiceRead, ['closed' => TRUE]);

		$fw = new \FailWatch();

		InvoiceLib::updateStatus($eInvoiceRead, Invoice::CANCELED);

		$this->assertEquals('selling\\Invoice::status.locked', $fw->getLast(), 'l\'annulation est refusée par le message de la page');
		$this->assertEquals(Invoice::GENERATED, $this->read($eInvoiceRead, 'status'), 'la facture reste générée');

	}

	/**
	 * L'annulation d'une facture que la plateforme a refusée vaut pour une facture close (`invoice:doCancelRefused`).
	 */
	public function testCancelRefusedPlatformAcceptsClosed(): void {

		$eInvoiceRead = $this->createGenerated();

		$this->writeConcurrently($eInvoiceRead, ['closed' => TRUE]);

		$fw = new \FailWatch();

		InvoiceLib::cancelRefused($eInvoiceRead);

		$this->assertTrue($fw->ok(), 'l\'annulation passe');
		$this->assertEquals(Invoice::CANCELED, $this->read($eInvoiceRead, 'status'), 'la facture est annulée');

	}

	/** Deux annulations parties ensemble : la seconde trouve la facture annulée et ne rejoue pas ses effets. */
	public function testCanceledOnce(): void {

		$eInvoiceRead = $this->createGenerated();

		$eInvoiceOther = InvoiceLib::getById($eInvoiceRead['id']);
		InvoiceLib::updateStatus($eInvoiceOther, Invoice::CANCELED);

		$fw = new \FailWatch();

		InvoiceLib::updateStatus($eInvoiceRead, Invoice::CANCELED);

		$this->assertTrue($fw->ok(), 'la seconde annulation ne lève rien');
		$this->assertEquals(1, $this->countHistory($eInvoiceRead, 'invoice-canceled'), 'l\'annulation n\'est tracée qu\'une fois');

	}

	/** Un brouillon confirmé entre la lecture de la page et la suppression ne s'efface pas. */
	public function testDeleteRefusedOnceConfirmed(): void {

		$eInvoiceRead = $this->createInvoice(Invoice::DRAFT);

		$this->writeConcurrently($eInvoiceRead, ['status' => Invoice::CONFIRMED]);

		$fw = new \FailWatch();

		InvoiceLib::delete($eInvoiceRead);

		$this->assertEquals('selling\\Invoice::deleteLocked', $fw->getLast(), 'la suppression est refusée par le message de la page');
		$this->assertTrue(Invoice::model()->whereId($eInvoiceRead)->exists(), 'la facture confirmée reste');

	}

	/** L'écriture de l'autre requête, directe : elle pose l'état que la page n'a pas lu (dispense de `build()` d'un test). */
	private function writeConcurrently(Invoice $eInvoice, array $values): void {

		Invoice::model()->update($eInvoice, $values);

	}

	private function read(Invoice $eInvoice, string $property): mixed {

		return Invoice::model()
			->select($property)
			->whereId($eInvoice)
			->get()[$property];

	}

	private function countHistory(Invoice $eInvoice, string $fqn): int {

		return History::model()
			->whereInvoice($eInvoice)
			->whereEvent(Event::model()->select('id')->whereFqn($fqn)->get())
			->count();

	}

	/**
	 * Une facture générée, sans son PDF, comme dans `InvoiceApi` : le rendu passe par Chrome et dépose un fichier que la
	 * transaction du test n'annulerait pas.
	 */
	private function createGenerated(): Invoice {

		$eInvoice = $this->createInvoice(Invoice::CONFIRMED);

		InvoiceLib::associateDocument($eInvoice);
		InvoiceLib::updateStatus($eInvoice, Invoice::GENERATED);

		$eInvoice = InvoiceLib::getById($eInvoice['id']);

		$this->assertEquals(Invoice::GENERATED, $eInvoice['status'], 'la facture du décor est générée');

		return $eInvoice;

	}

	/** La facture finale d'une vente livrée, comme la construit `invoice:doCreate`. */
	private function createInvoice(string $status): Invoice {

		$eSale = $this->createSale();

		$eInvoice = InvoiceLib::getNew($this->eStructure, Invoice::FINAL)->merge([
			'customer' => CustomerLib::getById($this->eCustomer['id']),
		]);

		$eInvoice['id'] = NULL;

		$fw = new \FailWatch();

		$eInvoice->build(InvoiceLib::getPropertiesCreate()($eInvoice), [
			'sales' => [$eSale['id']],
			'dueDate' => date('Y-m-d', strtotime(\Clock::date().' +30 days')),
			'date' => \Clock::date(),
			'paymentCondition' => '',
			'header' => '',
			'footer' => '',
			'status' => $status,
		], new \PropertyList('create'));

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('facture refusée : '.$fw));

		InvoiceLib::create($eInvoice);

		return InvoiceLib::getById($eInvoice['id']);

	}

	private function createCustomer(): Customer {

		$eCustomer = new Customer([
			'structure' => $this->eStructure,
			'user' => new \user\User()
		]);

		$fw = new \FailWatch();

		// Le formulaire « Nouveau client », construit comme son doCreate (forme de InvoiceCreateTwiceTest)
		$eCustomer->build(['category', 'firstName', 'lastName', 'commercialName', 'email', 'deliveryCountry', 'invoiceCountry'], [
			'category' => Customer::PRIVATE,
			'firstName' => 'Verrou',
			'lastName' => 'Décor',
			'commercialName' => '',
			'email' => '',
			'deliveryCountry' => $this->eStructure['legalCountry']['id'],
			'invoiceCountry' => $this->eStructure['legalCountry']['id']
		], new \PropertyList('create'));

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('client refusé : '.$fw));

		CustomerLib::create($eCustomer);

		return CustomerLib::getById($eCustomer['id']);

	}

	private function createSale(): Sale {

		// Sans build() : la création d'une vente vérifie le client, la boutique et la date de livraison contre ce que
		// la structure propose, et naît en brouillon. Le décor veut une vente déjà livrée, qu'aucun formulaire de
		// création ne pose (forme de InvoiceCreateTwiceTest)
		$eSale = new Sale([
			'structure' => $this->eStructure,
			'profile' => Sale::SALE,
			'customer' => $this->eCustomer,
			'type' => $this->eCustomer['type'],
			'taxes' => Sale::INCLUDING,
			'hasVat' => TRUE,
			'vatApplication' => Sale::NORMAL,
			'preparationStatus' => Sale::DELIVERED,
			'deliveredAt' => \Clock::date(),
			'shop' => new \shop\Shop(),
			'shopDate' => new \shop\Date(),
			'shopShared' => FALSE,
		]);

		SaleLib::create($eSale);

		$fw = new \FailWatch();

		$cItem = ItemLib::buildFromInput($eSale, [
			'product' => [''],
			'nature' => [Item::GOOD],
			'organic' => [\product\Product::NO],
			'qualities' => [[]],
			'name' => ['Article du décor'],
			'packaging' => [''],
			'locked' => [Item::PRICE],
			'unit' => [''],
			'unitPrice' => [20.0],
			'unitPriceDiscount' => [''],
			'number' => [1],
			'price' => [''],
			'vatRate' => [5.5],
		], TRUE);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('ligne refusée : '.$fw));

		ItemLib::createCollection($eSale, $cItem);

		return SaleLib::getById($eSale['id']);

	}

}
?>
