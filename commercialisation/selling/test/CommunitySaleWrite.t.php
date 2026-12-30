<?php
namespace selling;

/**
 * Un groupe ne vend que les places de ses formations : l'inscription fabrique la vente et la juge payée sur son total
 * (`payment\DateEnrollmentSaleLib::isPaid()`). Aucune route web ne lui écrit les lignes de la vente, son client, sa
 * remise ni son état, ne la supprime ni ne lui crée une vente à la main : `Sale::acceptWrite()`, `acceptCreate()`,
 * `acceptCreateItems()`, `acceptUpdateCustomer()`, `acceptUpdatePreparationStatus()` et `Item::acceptWrite()` les
 * refusent. Ses règlements restent ouverts, et le chemin de l'inscription continue d'écrire la vente.
 *
 * Décor : le réseau G3 de `LearningNetworkFixtureTest` et la vente d'une place à 45 € fabriquée par
 * `DateEnrollmentSaleLib::createSale()`, comme `payment\DateEnrollmentSaleCreditNoteTest`. Le lecteur fictif
 * administre le réseau le temps du test.
 *
 * Lancement : dev/test package=selling file=CommunitySaleWrite
 */
class CommunitySaleWriteTest extends \learning\LearningDateFixtureTest {

	public function testItemRoutesRefused(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSale, $eItem] = $this->createNetworkCase();
		$written = $this->getWritten($eSale);

		$this->assertFalse($eSale->acceptCreateItems(), 'la vente d\'une place ne reçoit pas de ligne');
		$this->assertFalse($eItem->acceptUpdate(), 'sa ligne ne se modifie pas');
		$this->assertFalse($eItem->acceptDelete(), 'ni ne se supprime');

		$this->assertRefused($this->executePage('selling/item:createCollection', ['sale' => $eSale['id']], 'GET'), 'le panneau des lignes est refusé');
		$this->assertRefused($this->executePage('selling/item:doCreateCollection', $this->getItemInput(['sale' => $eSale['id']])), 'une ligne postée est refusée');
		$this->assertRefused($this->executePage('selling/item:doUpdateMerchant', [
			'id' => $eSale['id'],
			'type' => [$eItem['id'] => 'standalone'],
			'locked' => [$eItem['id'] => Item::PRICE],
			'unitPrice' => [$eItem['id'] => 1.0],
			'number' => [$eItem['id'] => 1],
		]), 'le prix posté depuis la vente est refusé');
		$this->assertRefused($this->executePage('@module/selling/Item/doQuick', [
			'id' => $eItem['id'],
			'property' => 'unitPrice',
			'unitPrice' => 1.0,
		]), 'le prix de la ligne en champ rapide est refusé');
		$this->assertRefused($this->executePage('selling/item:doUpdate', $this->getItemInput(['id' => $eItem['id']])), 'la ligne modifiée est refusée');
		$this->assertRefused($this->executePage('selling/item:doDelete', ['id' => $eItem['id']]), 'la ligne supprimée est refusée');
		$this->assertRefused($this->executePage('selling/item:doDeleteCollection', ['ids' => [$eItem['id']]]), 'la suppression groupée est refusée');

		$this->assertEquals($written, $this->getWritten($eSale), 'ni la vente ni sa ligne ne changent');

	}

	public function testSaleRoutesRefused(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSale] = $this->createNetworkCase();
		$written = $this->getWritten($eSale);

		$this->assertFalse($eSale->acceptWrite(), 'la vente d\'une place ne s\'écrit pas à la main');
		$this->assertFalse($eSale->acceptUpdateCustomer(), 'elle garde son client');
		$this->assertFalse($eSale->acceptUpdatePreparationStatus(), 'son état ne change pas à la main');

		$eCustomerOther = $this->createCustomer($eSale['structure']);

		$this->assertRefused($this->executePage('selling/sale:create', ['structure' => $eSale['structure']['id']], 'GET'), 'le panneau de création est refusé');
		$this->assertRefused($this->executePage('selling/sale:doCreate', [
			'structure' => $eSale['structure']['id'],
			'customer' => $eSale['customer']['id'],
			'deliveredAt' => \Clock::date(),
			'preparationStatus' => Sale::CONFIRMED,
		]), 'la création postée est refusée');
		$this->assertRefused($this->executePage('selling/sale:doUpdate', ['id' => $eSale['id'], 'discountPercent' => 50, 'deliveredAt' => \Clock::date()]), 'la vente modifiée est refusée');
		$this->assertRefused($this->executePage('@module/selling/Sale/doQuick', ['id' => $eSale['id'], 'property' => 'shipping', 'shipping' => 10.0]), 'les frais de livraison en champ rapide sont refusés');
		$this->assertRefused($this->executePage('selling/sale:doUpdateCustomer', ['id' => $eSale['id'], 'customer' => $eCustomerOther['id']]), 'le client changé est refusé');
		$this->assertRefused($this->executePage('selling/sale:doDelete', ['id' => $eSale['id']]), 'la suppression est refusée');
		$this->assertRefused($this->executePage('selling/sale:doDeleteCollection', ['ids' => [$eSale['id']]]), 'la suppression groupée est refusée');

		foreach(['doUpdateCanceledCollection', 'doUpdateDeliveredCollection', 'doUpdatePreparedCollection', 'doUpdateDraftCollection', 'doUpdateConfirmedCollection'] as $page) {
			$this->assertRefused($this->executePage('selling/sale:'.$page, ['ids' => [$eSale['id']]]), $page.' est refusé');
		}

		$this->assertEquals($written, $this->getWritten($eSale), 'la vente ne change pas');

	}

	/**
	 * Ce qui reste au groupe et à l'inscription : le panneau des règlements de la place, et le passage à livré que pose
	 * un paiement réussi, que le chemin interne écrit sans passer par les gardes des routes.
	 */
	public function testPaymentAndEnrollmentStillWrite(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSale] = $this->createNetworkCase();

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage('selling/sale:updatePayment', ['id' => $eSale['id']], 'GET'), 'le groupe ouvre encore les règlements de la place');

		// Un règlement en espèces de 55 € laisse la place payée en trop, dont le groupe choisit l'issue
		$this->createCashPayment($eSale, 55.0);
		$eSale = SaleLib::getById($eSale['id']);

		$this->assertEquals(Sale::OVERPAID, $eSale['paymentStatus'], 'décor : la place est payée en trop');
		$this->assertEquals([\ViewAction::class, NULL], $this->executePage('selling/sale:updateOverpaid', ['id' => $eSale['id']], 'GET'), 'le groupe ouvre encore le choix du trop-perçu');

		\payment\DateEnrollmentSaleLib::postPaymentSucceed($eSale);

		$this->assertEquals(Sale::DELIVERED, SaleLib::getById($eSale['id'])['preparationStatus'], 'l\'inscription livre la place payée');

	}

	/**
	 * La vente d'une place à 45 €, fabriquée par le chemin du paiement en ligne. Le lecteur administre le réseau, et
	 * le test continue sous son compte.
	 *
	 * @return array{0: Sale, 1: Item}
	 */
	private function createNetworkCase(): array {

		[$eCourse] = $this->seedCourse(quiz: FALSE);
		$eDate = $this->createDate($eCourse, 10);
		$eDateEnrollment = $this->enrollPublicConfirmed($eDate, 'zztest.g217-place@example.org');

		$eDateEnrollment = \learning\DateEnrollment::model()
			->select(\learning\DateEnrollment::getSelection() + [
				'date' => ['seats', 'startAt', 'course' => ['name', 'community']]
			])
			->whereId($eDateEnrollment)
			->get();

		$eDateEnrollment['price'] = 45.0;

		// Méthode privée, appelée telle quelle comme `payment\DateEnrollmentSaleCreditNoteTest`, pour ne pas en écrire une copie
		$eSale = new \ReflectionMethod(\payment\DateEnrollmentSaleLib::class, 'createSale')->invoke(NULL, $eDateEnrollment, \structure\StructureLib::getById($this->eStructureNetwork['id']));

		$this->join($this->eUserReader, $this->eStructureNetwork, 'admin');
		$this->actAs($this->eUserReader);

		$eSale = SaleLib::getById($eSale['id']);
		$eItem = ItemLib::getBySale($eSale)->first();

		$this->assertTrue($eSale['structure']->isCommunity(), 'décor : la vente est celle d\'un groupe');
		$this->assertEquals(Sale::CONFIRMED, $eSale['preparationStatus'], 'décor : la place est confirmée');
		$this->assertEquals(45.0, $eSale['priceIncludingVat'], 'décor : la place vaut 45 €');

		return [$eSale, $eItem];

	}

	// Par le chemin des règlements reçus, comme le cahier de caisse ou un lien les ajoutent (`addCollection()`)
	private function createCashPayment(Sale $eSale, float $amount): void {

		$eMethod = \payment\MethodLib::getByFqn($eSale['structure'], \payment\MethodLib::CASH);

		$this->assertTrue($eMethod->notEmpty(), 'décor : le groupe a le moyen « espèces »');

		\payment\PaymentTransactionLib::addCollection($eSale, new \Collection([
			new \payment\Payment([
				'method' => $eMethod,
				'amountIncludingVat' => $amount,
				'status' => \payment\Payment::PAID,
				'paidAt' => \Clock::date(),
			])
		]));

	}

	private function createCustomer(\structure\Structure $eStructure): Customer {

		$eCustomer = new Customer([
			'structure' => $eStructure,
			'type' => Customer::PRIVATE,
			'destination' => Customer::INDIVIDUAL,
			'name' => 'Client G217 '.uniqid(),
			'firstName' => 'Client',
			'lastName' => 'G217',
			'email' => 'zztest.g217-'.uniqid().'@example.org',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		CustomerLib::create($eCustomer);

		return $eCustomer;

	}

	/** Une prestation à 1 €, comme le formulaire des lignes la poste. */
	private function getItemInput(array $input): array {

		return $input + [
			'product' => [''], 'nature' => [Item::SERVICE], 'organic' => [\product\Product::NO], 'qualities' => [[]],
			'name' => ['Prestation'], 'packaging' => [''], 'locked' => [Item::PRICE], 'unit' => [''],
			'unitPrice' => [1.0], 'unitPriceDiscount' => [''], 'number' => [1], 'price' => [''], 'vatRate' => [20.0],
		];

	}

	/**
	 * Le refus d'une garde de page, qui ne rend pas le panneau et n'écrit rien. Les changements d'état groupés nomment
	 * leur refus (`statusCanceledCollection`, `statusDeliveredCollection`…) : la même garde, avec un message.
	 */
	private function assertRefused(array $result, string $message): void {
		$this->assertTrue(
			in_array($result[0], [\NotExpectedAction::class, \NotAllowedAction::class], TRUE) or
			in_array($result[1], [
				'selling\\Sale::statusCanceledCollection', 'selling\\Sale::statusDraftCollection',
				'selling\\Sale::statusDeliveredCollection', 'selling\\Sale::statusPreparedCollection',
			], TRUE),
			$message.' ('.$result[0].' '.($result[1] ?? '').')'
		);
	}

	/** La vente et ses lignes, telles que la base les tient. */
	private function getWritten(Sale $eSale): array {

		$eSaleRead = Sale::model()
			->select('preparationStatus', 'customer', 'priceIncludingVat', 'discountPercent', 'discountValue', 'shipping', 'deliveredAt')
			->whereId($eSale['id'])
			->get();

		return [
			'vente' => $eSaleRead->empty() ? NULL : [$eSaleRead['preparationStatus'], $eSaleRead['customer']['id'], $eSaleRead['priceIncludingVat'], $eSaleRead['discountPercent'], $eSaleRead['discountValue'], $eSaleRead['shipping'], $eSaleRead['deliveredAt']],
			'lignes' => Item::model()
				->select('unitPrice', 'number')
				->whereSale($eSale)
				->getCollection()
				->makeArray(fn(Item $eItem) => [$eItem['unitPrice'], $eItem['number']]),
			'ventes du groupe' => Sale::model()->whereStructure($eSale['structure'])->count(),
		];

	}

}
?>
