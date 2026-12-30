<?php
namespace payment;

require_once __DIR__.'/PartnerProviderFixture.php';

/**
 * Une écriture de règlements qui lève n'empêche pas les ventes suivantes d'être recalculées.
 *
 * Plusieurs gestes écrivent les règlements d'une vente sans la recalculer à chacun, puis la recalculent une fois
 * (`PaymentTransactionLib::withoutRecalculate()`). L'import des cahiers et la synchronisation des factures passent à
 * l'élément suivant après une exception, dans le même processus : le recalcul doit y être rétabli, sans quoi la vente
 * suivante, payée, resterait sans état de paiement.
 *
 * Chacun de ces gestes lève ici sur une vente, puis une autre reçoit son règlement et doit se dire réglée.
 *
 * Lancement : dev/test package=payment file=RecalculateAfterException
 */
class RecalculateAfterExceptionTest extends \catalog\CatalogFixtureTest {

	/** Le prix de chaque vente du décor, en un article. */
	const PRICE = 3.0;

	/** Un jour que MySQL refuse d'écrire. */
	const DATE_REFUSED = '2026-02-30';

	protected function getTransactionModel(): \ModuleModel {
		return new PaymentModel();
	}

	public function tearDown(): void {

		parent::tearDown();

		MethodLib::deleteCache($this->eStructure);

		// Un produit fautif laisserait le recalcul coupé pour les cas suivants, qui rougiraient sans le viser
		new \ReflectionProperty(PaymentTransactionLib::class, 'recalculate')->setValue(NULL, TRUE);

	}

	/** Le règlement envoyé est celui d'une autre vente : le remplacement lève après avoir coupé le recalcul. */
	public function testReplacementThatThrows(): void {

		$eSaleRefused = $this->createSaleToPay();
		$eSaleElsewhere = $this->createSaleToPay();
		$eSale = $this->createSaleToPay();

		$ePaymentElsewhere = $this->note($eSaleElsewhere);

		$this->assertThrows(\UnsupportedException::class, fn() => PaymentTransactionLib::replaceCollection($eSaleRefused, new \Collection([$ePaymentElsewhere])));

		$this->assertNextSaleIsPaid($eSale);

	}

	/** Le paiement est déjà noté sur une autre vente, comme un encaissement importé deux fois : l'ajout lève à l'insertion. */
	public function testAdditionThatThrows(): void {

		$eSaleRefused = $this->createSaleToPay();
		$eSaleElsewhere = $this->createSaleToPay();
		$eSale = $this->createSaleToPay();

		$externalId = 'zzRecalculate'.uniqid();

		$this->note($eSaleElsewhere, ['externalId' => $externalId]);

		$this->assertThrows(\DuplicateException::class, fn() => PaymentTransactionLib::addCollection($eSaleRefused, new \Collection([$this->getPayment(['externalId' => $externalId])])));

		$this->assertNextSaleIsPaid($eSale);

	}

	/** Le règlement de la vente de caisse est figé, comme celui qu'un cahier a constaté : la remise en cours lève. */
	public function testMarketSaleUnpaidThatThrows(): void {

		$eSaleRefused = $this->createMarketSale();
		$eSale = $this->createSaleToPay();

		$ePayment = $this->note($eSaleRefused);
		$ePayment['updatable'] = FALSE;

		PaymentLib::update($ePayment, ['updatable']);

		$this->assertThrows(\UnsupportedException::class, fn() => PaymentMarketLib::unpay($eSaleRefused));

		$this->assertNextSaleIsPaid($eSale);

	}

	/** La date n'existe pas, et la base la refuse : l'encaissement de la vente de caisse lève. */
	public function testMarketSalePaidThatThrows(): void {

		$eSaleRefused = $this->createMarketSale();
		$eSale = $this->createSaleToPay();

		$this->note($eSaleRefused, ['status' => Payment::NOT_PAID, 'paidAt' => NULL]);

		$this->assertThrows(\ModuleException::class, fn() => PaymentMarketLib::pay($eSaleRefused, self::DATE_REFUSED));

		$this->assertNextSaleIsPaid($eSale);

	}

	/** Le règlement découpé donne sa date aux suivants, et la base la refuse : le découpage lève à la première insertion. */
	public function testSplitThatThrows(): void {

		$eSaleRefused = $this->createSaleToPay();
		$eSale = $this->createSaleToPay();

		$ePayment = $this->note($eSaleRefused);
		$ePayment['sale'] = $eSaleRefused;
		$ePayment['paidAt'] = self::DATE_REFUSED;

		$this->assertThrows(\ModuleException::class, fn() => PaymentTransactionLib::split($eSaleRefused, $ePayment, [1.0, 2.0]));

		$this->assertNextSaleIsPaid($eSale);

	}

	/** Le prestataire lève quand la suppression ferme la page de paiement ouverte chez lui. */
	public function testDeletionThatThrows(): void {

		$eSaleRefused = $this->createSaleToPay();
		$eSale = $this->createSaleToPay();

		$this->note($eSaleRefused, ['status' => Payment::NOT_PAID, 'paidAt' => NULL, 'onlineCheckoutId' => 'cs_zztest_'.uniqid()]);

		PartnerProviderFixture::install(Link::STRIPE, Link::SUMUP);

		try {
			$this->assertThrows(\LogicException::class, fn() => PaymentTransactionLib::deleteAll($eSaleRefused));
			$this->assertEquals(['closeCheckout'], PartnerProviderFixture::getRefused(), 'c\'est la fermeture de la page qui lève');
		} finally {
			PartnerProviderFixture::uninstall();
		}

		$this->assertNextSaleIsPaid($eSale);

	}

	/** Un geste qui coupe le recalcul au milieu d'un autre ne le rétablit pas avant la fin du premier. */
	public function testInnerGestureKeepsTheOuterOneSuspended(): void {

		$eSaleInner = $this->createSaleToPay();
		$eSale = $this->createSaleToPay();

		PaymentTransactionLib::withoutRecalculate(function() use($eSaleInner, $eSale): void {

			PaymentTransactionLib::addCollection($eSaleInner, new \Collection([$this->getPayment()]));

			$this->note($eSale);

			$this->assertEquals(NULL, $this->read($eSale)['paymentStatus'], 'la vente n\'est pas recalculée avant la fin du geste');

		});

		PaymentTransactionLib::recalculate($eSale);

		$this->assertPaid($eSale, 'le recalcul est rétabli à la fin du geste');

	}

	/** Le découpage rend ses règlements à l'appelant, qui rapproche chacun d'une opération bancaire. */
	public function testSplitReturnsItsPayments(): void {

		$eSale = $this->createSaleToPay();

		$this->note($eSale);

		$cPayment = PaymentTransactionLib::split($eSale, PaymentTransactionLib::getAll($eSale)->first(), [1.0, 2.0]);

		$this->assertEquals([1.0, 2.0], $cPayment->getColumn('amountIncludingVat'), 'les règlements rendus suivent les montants');
		$this->assertEquals($cPayment->getIds(), PaymentTransactionLib::getAll($eSale)->getIds(), 'et sont ceux de la vente');
		$this->assertPaid($eSale, 'la vente découpée reste réglée');

	}

	/**
	 * Le geste lève sous sa transaction. Le test rend les étages ouverts, là où le traitement qui continue défait tout :
	 * seule la vente suivante se lit ensuite.
	 */
	private function assertThrows(string $class, \Closure $write): void {

		$stack = $this->getStack();
		$thrown = NULL;

		try {
			$write();
		} catch(\Throwable $exception) {
			$thrown = $exception;
		}

		$this->assertEquals($class, $thrown === NULL ? NULL : get_class($thrown), 'le geste lève : '.$thrown?->getMessage());
		$this->assertTrue($this->getStack() > $stack, 'témoin : le geste lève au milieu de ses écritures');

		while($this->getStack() > $stack) {
			Payment::model()->commit();
		}

	}

	/** Le règlement prévu de la vente est constaté payé, comme le fait un import (`\cash\TransactionLib::reconciliate()`). */
	private function assertNextSaleIsPaid(\selling\Sale $eSale): void {

		PaymentTransactionLib::createForTransaction($eSale, $this->getPayment(['status' => Payment::NOT_PAID, 'paidAt' => NULL]));

		$ePayment = PaymentTransactionLib::getNotPaid($eSale);

		$ePayment['sale'] = $eSale;
		$ePayment['status'] = Payment::PAID;
		$ePayment['paidAt'] = \Clock::date();
		$ePayment['updatable'] = FALSE;

		PaymentLib::update($ePayment, ['status', 'paidAt', 'updatable']);

		$this->assertPaid($eSale, 'la vente suivante est réglée');

	}

	private function assertPaid(\selling\Sale $eSale, string $message): void {

		$eSaleRead = $this->read($eSale);

		$this->assertEquals(
			[\selling\Sale::PAID, self::PRICE, \Clock::date()],
			[$eSaleRead['paymentStatus'], $eSaleRead['paymentAmount'], $eSaleRead['paidAt']],
			$message
		);

	}

	private function createSaleToPay(): \selling\Sale {

		$eSale = $this->createSale();

		$this->createItem($eSale, unitPrice: self::PRICE);

		return \selling\SaleLib::getById($eSale['id']);

	}

	/** Relue : la vente qui vient de naître n'a pas tout ce que le recalcul lit. */
	private function createMarketSale(): \selling\Sale {

		$fw = new \FailWatch();

		$eSale = \selling\MarketLib::createFromMarket($this->createMarket(['preparationStatus' => \selling\Sale::SELLING]));

		$this->assertTrue($fw->ok(), 'témoin : la vente de caisse est créée, '.$fw);

		return \selling\SaleLib::getById($eSale['id']);

	}

	private function note(\selling\Sale $eSale, array $properties = []): Payment {

		$ePayment = $this->getPayment($properties);

		PaymentTransactionLib::createForTransaction($eSale, $ePayment);

		return Payment::model()
			->select(Payment::getSelection())
			->whereId($ePayment['id'])
			->get();

	}

	private function getPayment(array $properties = []): Payment {

		return new Payment($properties + [
			'method' => MethodLib::getByFqn($this->eStructure, MethodLib::TRANSFER),
			'status' => Payment::PAID,
			'amountIncludingVat' => self::PRICE,
			'paidAt' => \Clock::date(),
		]);

	}

	private function read(\selling\Sale $eSale): \selling\Sale {

		return \selling\Sale::model()
			->select(['paymentStatus', 'paymentAmount', 'paidAt'])
			->whereId($eSale['id'])
			->get();

	}

	private function getStack(): int {
		return array_sum(array_column(\ModuleModel::getTransactionStates(), 'stack'));
	}

}
?>
