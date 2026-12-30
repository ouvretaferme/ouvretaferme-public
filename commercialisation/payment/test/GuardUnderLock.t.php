<?php
namespace payment;

/**
 * Une écriture rejuge sous verrou l'état que son appelant a lu avant la transaction.
 *
 * Chaque cas lit l'élément, change en base l'état qui le garde comme le ferait une autre requête entre la lecture
 * et l'écriture, puis appelle l'écriture avec l'élément lu avant : elle relit la ligne sous verrou et ne fait rien,
 * ou refuse. Sans la relecture, l'écriture jugeait l'état périmé de l'élément. Tout se joue dans la transaction de
 * `TransactionTest`, la dev étant partagée par plusieurs sessions.
 *
 * Lancement : dev/test package=payment file=GuardUnderLock
 */
class GuardUnderLockTest extends \dev\TransactionTest {

	private const STRUCTURE = \structure\FixtureLib::F1;

	protected function getTransactionModel(): \ModuleModel {
		return new \selling\CustomerModel();
	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline(new \user\User());

		parent::tearDown();

	}

	/** Un client neuf, sans cagnotte, et un administrateur de la structure connecté, dont la cagnotte signe les lignes. */
	private function createCustomer(): \selling\Customer {

		$eStructure = \structure\StructureLib::getById(self::STRUCTURE);

		$eCustomer = new \selling\Customer([
			'structure' => $eStructure,
			'user' => new \user\User()
		]);

		$fw = new \FailWatch();

		// Le formulaire « Nouveau client », construit comme son doCreate (forme de WalletEnableBalance).
		$eCustomer->build(['category', 'firstName', 'lastName', 'email', 'deliveryCountry', 'invoiceCountry'], [
			'category' => \selling\Customer::PRIVATE,
			'firstName' => 'Verrou',
			'lastName' => 'zzTest '.uniqid(),
			'email' => '',
			'deliveryCountry' => $eStructure['legalCountry']['id'],
			'invoiceCountry' => $eStructure['legalCountry']['id']
		], new \PropertyList('create'));

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('client refusé : '.json_encode($fw->get())));

		\selling\CustomerLib::create($eCustomer);

		$eMember = \structure\Member::model()
			->select(['user'])
			->join(\structure\Role::model(), 'm1.role = m2.id AND m2.admin = 1')
			->where('m1.structure', self::STRUCTURE)
			->where('m1.status', \structure\Member::IN)
			->sort(['m1.id' => SORT_ASC])
			->get();

		\user\ConnectionLib::setOnline($eMember['user']);

		return \selling\CustomerLib::getById($eCustomer['id']);

	}

	private function createSale(\selling\Customer $eCustomer): \selling\Sale {

		$eSale = new \selling\Sale([
			'structure' => $eCustomer['structure'],
			'profile' => \selling\Sale::SALE,
			'customer' => $eCustomer,
			'type' => $eCustomer['type'],
			'taxes' => \selling\Sale::INCLUDING,
			'hasVat' => TRUE,
			'vatApplication' => \selling\Sale::NORMAL,
			'preparationStatus' => \selling\Sale::CONFIRMED,
			'deliveredAt' => \Clock::date(),
			'shop' => new \shop\Shop(),
			'shopDate' => new \shop\Date(),
		]);

		\selling\SaleLib::create($eSale);

		return \selling\SaleLib::getById($eSale['id']);

	}

	/** Un webhook a payé le lien après que la suppression l'a lu actif : le lien reste payé. */
	public function testLinkPaidMeanwhileStaysPaid(): void {

		$eSale = $this->createSale($this->createCustomer());

		$eLink = new Link([
			'source' => Link::SALE,
			'sale' => $eSale,
			'customer' => $eSale['customer'],
			'structure' => $eSale['structure'],
			'amountIncludingVat' => 12.50,
			'paymentLinkId' => 'plink_zzTest'.uniqid(),
			'validUntil' => \Clock::date(),
			'status' => Link::ACTIVE,
		]);

		// Posé par le modèle : LinkLib::create() crée le lien chez Stripe, ce qu'un décor n'a pas à faire pour éprouver
		// ce que la désactivation fait d'un lien lu actif
		Link::model()->insert($eLink);

		$eLinkRead = Link::model()
			->select(Link::getSelection())
			->whereId($eLink['id'])
			->get();

		$this->assertEquals(Link::ACTIVE, $eLinkRead['status'], 'le lien est lu actif');

		// Le webhook de paiement entre la lecture et la suppression
		Link::model()->update($eLink, ['status' => Link::PAID]);

		LinkLib::delete($eLinkRead);

		$this->assertEquals(
			Link::PAID,
			Link::model()->whereId($eLink['id'])->getValue('status'),
			'le lien payé ne repasse pas inactif'
		);

	}

	/** Une autre personne a noté un règlement après la lecture de la vente : les deux gestes refusent et le gardent. */
	public function testPaymentNotedMeanwhileIsKept(): void {

		foreach([
			'ne sera pas payée' => fn(\selling\Sale $eSale) => PaymentTransactionLib::updateNeverPaid($eSale, checkReplace: TRUE),
			'règlements supprimés' => fn(\selling\Sale $eSale) => PaymentTransactionLib::deleteAll($eSale, checkReplace: TRUE)
		] as $name => $action) {

			$eSale = $this->createSale($this->createCustomer());

			$this->assertTrue($eSale->acceptReplacePayment(), $name.' : la vente est lue sans règlement');

			$this->addPayment($eSale);

			$fw = new \FailWatch();
			$action($eSale);

			$this->assertTrue($fw->has('Payment::concurrent'), $name.' : le geste est refusé');
			$this->assertEquals(1, Payment::model()->whereSale($eSale)->whereStatus(Payment::PAID)->count(), $name.' : le règlement noté reste');
			$this->assertDiffer(\selling\Sale::NEVER_PAID, \selling\SaleLib::getById($eSale['id'])['paymentStatus'], $name.' : la vente garde son état');

		}

	}

	/** La vente est annulée après la lecture de ses règlements : le remplacement est refusé. */
	public function testReplaceRefusesASaleCanceledMeanwhile(): void {

		$eSale = $this->createSale($this->createCustomer());
		$state = PaymentTransactionLib::getState($eSale);

		// L'annulation d'une autre requête, posée sans ses effets : seul l'état relu sous verrou est éprouvé
		\selling\Sale::model()->update($eSale, ['preparationStatus' => \selling\Sale::CANCELED]);

		$fw = new \FailWatch();
		PaymentTransactionLib::replaceCollection($eSale, new \Collection([$this->getPayment($eSale)]), state: $state);

		$this->assertTrue($fw->has('Payment::concurrent'), 'le remplacement est refusé');
		$this->assertEquals(0, Payment::model()->whereSale($eSale)->count(), 'aucun règlement n\'est écrit');

	}

	private function getPayment(\selling\Sale $eSale): Payment {

		return new Payment([
			'method' => MethodLib::getByFqn($eSale['structure'], MethodLib::CASH),
			'amountIncludingVat' => 10.0,
			'status' => Payment::PAID,
			'paidAt' => \Clock::date()
		]);

	}

	private function addPayment(\selling\Sale $eSale): void {
		PaymentTransactionLib::replaceCollection(\selling\SaleLib::getById($eSale['id']), new \Collection([$this->getPayment($eSale)]));
	}

	/** Deux « Activer la cagnotte » sur la même fiche lue fermée : un seul solde initial. */
	public function testEnableTwiceWritesOneInitialBalance(): void {

		$eCustomer = $this->createCustomer();

		$eCustomerFirst = clone $eCustomer;
		$eCustomerSecond = clone $eCustomer;

		$this->assertFalse($eCustomerSecond->acceptWallet(), 'les deux ouvertures lisent la cagnotte fermée');

		WalletLib::enable($eCustomerFirst, 10.0);
		WalletLib::enable($eCustomerSecond, 10.0);

		$this->assertEquals(
			1,
			Wallet::model()->whereCustomer($eCustomer)->whereSource(Wallet::INITIAL)->count(),
			'un seul solde initial'
		);

		$this->assertEquals(
			10.0,
			\selling\Customer::model()->whereId($eCustomer)->getValue('wallet'),
			'le solde est celui de la première ouverture'
		);

	}

}
?>
