<?php
namespace payment;

/**
 * Le montant et la suppression d'un règlement de caisse depuis la page (`payment/payment`) : le champ s'affiche
 * par `quick`, hors de toute transaction et sans rien verrouiller, puis `doQuick` et `doDelete` rejugent la vente
 * et le règlement sous verrou (`PaymentLib::updateForMarketSale()` et `deleteUnderLock()`), comme le montant posé par
 * l'API (`PATCH marketSale/{id}/payment`). Un « Vente payée » ou un import au cahier validé entre la lecture de la page
 * et l'écriture retirent le droit d'écrire.
 *
 * La transaction du test enveloppe chaque appel : l'affichage ne peut donc pas y lever « called outside a
 * transaction ». Il se juge à ce qu'il envoie, aucun `FOR UPDATE`, lu dans les requêtes du geste (`\Database::capture()`).
 *
 * Lancement : dev/test package=payment file=MarketPaymentPage
 */
class MarketPaymentPageTest extends \selling\MarketDeviceFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new \selling\SaleModel();
	}

	/** Une vente en cours d'un marché ouvert, d'un article à `$unitPrice` €, réglée par le premier moyen de la caisse. */
	private function createPayment(float $unitPrice = 12.0): Payment {

		$eSaleMarket = $this->createMarket();

		$open = $this->callApi('PATCH', 'market/{id}/open', get: ['id' => $eSaleMarket['id']]);
		$this->assertEquals(200, $open['status'], json_encode($open['body']));

		$fw = new \FailWatch();

		$eSale = \selling\MarketLib::createFromMarket(\selling\SaleLib::getById($eSaleMarket['id']));

		$this->assertTrue($fw->ok(), 'vente du décor refusée : '.json_encode($fw->get()));

		$this->setItem($eSale, $unitPrice);

		$eMethod = MethodLib::getForMarket($this->eStructure, new \selling\Customer())->first();

		$payment = $this->callApi('PATCH', 'marketSale/{id}/payment', body: ['method' => $eMethod['id']], get: ['id' => $eSale['id']]);
		$this->assertEquals(200, $payment['status'], json_encode($payment['body']));

		return Payment::model()
			->select(['id', 'sale', 'method', 'amountIncludingVat'])
			->whereSale($eSale)
			->whereSource(Payment::SALE)
			->get();

	}

	/**
	 * L'article du marché sur la vente, à `$unitPrice` €, posé par l'API comme un autre appareil le pose : sa ligne
	 * se crée, ou prend ce prix si elle existe.
	 */
	private function setItem(\selling\Sale $eSale, float $unitPrice): void {

		$eSaleMarket = \selling\Sale::model()->select(['marketParent'])->whereId($eSale['id'])->get()['marketParent'];

		$create = $this->callApi('POST', 'marketSaleItem', body: [
			'sale' => $eSale['id'],
			'parent' => \selling\Item::model()->select(['id'])->whereSale($eSaleMarket)->get()['id'],
			'locked' => \selling\Item::PRICE,
			'number' => 1,
			'unitPrice' => $unitPrice,
			'unitPriceInitial' => NULL,
			'price' => NULL,
			'packaging' => NULL
		]);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));

	}

	/**
	 * Joue une page sur le règlement de `payment/payment` ou la vente de `selling/market`, et rend ce qu'elle lève, avec
	 * les requêtes qu'elle a envoyées.
	 *
	 * @return array{\Throwable, string[]}
	 */
	private function execute(string $page, Payment|\selling\Sale $e, array $post = []): array {

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$methodBefore = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'POST');

		$eUserBefore = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\User::model()->select(\user\User::getSelection())->whereEmail(\structure\FixtureLib::AUTHOR)->get());

		$_POST = ['id' => (string)$e['id']] + $post;
		$_REQUEST = $_POST;

		$action = new \LogicException($page.' n\'a rien levé');

		try {
			$queries = \Database::capture(function() use($page, &$action) {
				try {
					\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, $page), (object)['isLogged' => TRUE]);
				} catch(\Throwable $e) {
					$action = $e;
				}
			});
		} finally {
			$_POST = [];
			$_REQUEST = [];
			$requestMethod->setValue(NULL, $methodBefore);
			\user\ConnectionLib::setOnline($eUserBefore);
		}

		return [$action, $queries];

	}

	private function getAmount(Payment $ePayment): ?float {
		return Payment::model()->whereId($ePayment['id'])->getValue('amountIncludingVat');
	}

	/** Le champ s'ouvre sans rien verrouiller, puis le montant s'écrit. */
	public function testQuickThenWrite(): void {

		$ePayment = $this->createPayment();

		[$action, $queries] = $this->execute('@module/payment/Payment/quick', $ePayment, ['property' => 'amountIncludingVat']);

		$this->assertEquals(\ViewAction::class, get_class($action), 'le champ s\'affiche, levé : '.get_class($action).' '.$action->getMessage());
		$this->assertEquals(NULL, $this->findLockOn($queries), 'l\'affichage du champ ne verrouille rien');

		[$action] = $this->execute('@module/payment/Payment/doQuick', $ePayment, ['property' => 'amountIncludingVat', 'amountIncludingVat' => '5']);

		$this->assertEquals(\ReloadLayerAction::class, get_class($action), 'le montant s\'écrit, levé : '.get_class($action).' '.$action->getMessage());
		$this->assertEquals(5.0, $this->getAmount($ePayment), 'le montant est celui saisi');

	}

	/**
	 * La vente passe payée entre la lecture de `doQuick` et son écriture : le montant reste. La page relit la vente à
	 * chaque requête, la course se joue donc dans la seule requête d'écriture, rejouée ici par le Lib sur le règlement
	 * et la vente lus ouverts.
	 */
	public function testSaleDeliveredMeanwhileKeepsAmount(): void {

		$ePayment = $this->createPayment();

		$ePaymentRead = PaymentLib::getById($ePayment['id']);
		$ePaymentRead['sale'] = \selling\SaleLib::getById($ePayment['sale']);

		$this->assertTrue($ePaymentRead['sale']->acceptMarketSaleUpdate(), 'la page lit la vente en cours');

		// « Vente payée » validé par un autre écran, posé par le modèle : l'écran passe par le règlement que ce test éprouve
		\selling\Sale::model()->update($ePayment['sale'], ['preparationStatus' => \selling\Sale::DELIVERED]);

		$fw = new \FailWatch();

		$ePaymentRead['amountIncludingVat'] = 5.0;
		PaymentLib::updateForMarketSale($ePaymentRead, ['amountIncludingVat']);

		$this->assertTrue($fw->has('Payment::updateLocked'), 'l\'écriture refuse');
		$this->assertEquals(12.0, $this->getAmount($ePayment), 'le montant reste celui d\'avant');

		// Une nouvelle requête relit la vente payée et refuse avant le Lib
		[$action] = $this->execute('@module/payment/Payment/doQuick', $ePayment, ['property' => 'amountIncludingVat', 'amountIncludingVat' => '5']);

		$this->assertEquals(\NotExpectedAction::class, get_class($action), 'la page refuse, levé : '.get_class($action).' '.$action->getMessage());

	}

	/** Le règlement est verrouillé par un import au cahier entre la lecture de la page et la suppression : il reste. */
	public function testPaymentLockedMeanwhileIsNotDeleted(): void {

		$ePayment = $this->createPayment();

		// Posé par le modèle, comme l'import au cahier le pose (`PaymentLib::lock()`)
		Payment::model()->update($ePayment, ['locked' => TRUE]);

		// La page a lu le règlement libre : la suppression rejuge sur le règlement lu avant
		$ePaymentRead = PaymentLib::getById($ePayment['id']);
		$ePaymentRead['locked'] = FALSE;
		$ePaymentRead['sale'] = \selling\SaleLib::getById($ePayment['sale']);

		$fw = new \FailWatch();

		PaymentLib::deleteUnderLock($ePaymentRead);

		$this->assertTrue($fw->has('Payment::notDeletable'), 'la suppression refuse');
		$this->assertEquals(1, Payment::model()->whereId($ePayment['id'])->count(), 'le règlement reste');

	}

	/**
	 * La vente passe payée entre les gardes de `PATCH marketSale/{id}/payment` et son écriture : le montant reste, et
	 * le refus ne renvoie pas à une page. Rejoué par le Lib que la route appelle, sur le règlement et la vente lus ouverts.
	 */
	public function testApiAmountSaleDeliveredMeanwhileKeepsAmount(): void {

		$ePayment = $this->createPayment();

		$ePaymentRead = PaymentLib::getById($ePayment['id']);
		$ePaymentRead['sale'] = \selling\SaleLib::getById($ePayment['sale']);

		$this->assertTrue($ePaymentRead->acceptUpdate(), 'la route lit le règlement modifiable');

		\selling\Sale::model()->update($ePayment['sale'], ['preparationStatus' => \selling\Sale::DELIVERED]);

		$fw = new \FailWatch();

		$ePaymentRead['amountIncludingVat'] = 5.0;
		PaymentLib::updateForMarketSale($ePaymentRead, ['amountIncludingVat'], 'updateLockedApi');

		$this->assertTrue($fw->has('Payment::updateLockedApi'), 'l\'écriture refuse sous la clé de l\'API');
		$this->assertEquals(12.0, $this->getAmount($ePayment), 'le montant reste celui d\'avant');

		// Une nouvelle requête relit la vente payée et refuse avant le Lib
		$response = $this->callApi('PATCH', 'marketSale/{id}/payment', body: ['method' => $ePayment['method']['id'], 'amount' => 5.0], get: ['id' => $ePayment['sale']['id']]);

		$this->assertEquals(412, $response['status'], json_encode($response['body']));

	}

	/**
	 * Un mode que la vente n'a pas encore : la route a lu la vente modifiable et aucun règlement de ce mode, puis la vente
	 * est livrée, ou un autre appel crée ce mode, avant l'écriture. La création se rejuge sous le verrou de la vente.
	 */
	public function testApiNewMethodRefusedMeanwhile(): void {

		$ePayment = $this->createPayment();

		$eMethodOther = MethodLib::getForMarket($this->eStructure, new \selling\Customer())
			->find(fn(Method $eMethod) => $eMethod->is($ePayment['method']) === FALSE and $eMethod['fqn'] !== MethodLib::WALLET and $eMethod->isOnline() === FALSE, limit: 1);

		$this->assertTrue($eMethodOther->notEmpty(), 'la caisse propose un autre moyen');

		// Un autre appel a créé le mode entre la lecture et l'écriture
		$eSale = \selling\SaleLib::getById($ePayment['sale']);

		$fw = new \FailWatch();

		PaymentLib::createForMarketSale($eSale, new Payment(['method' => $eMethodOther, 'status' => Payment::NOT_PAID, 'amountIncludingVat' => 2.0]), 'updateLockedApi');
		$this->assertTrue($fw->ok(), 'la première création passe');

		PaymentLib::createForMarketSale($eSale, new Payment(['method' => $eMethodOther, 'status' => Payment::NOT_PAID, 'amountIncludingVat' => 3.0]), 'updateLockedApi');
		$this->assertTrue($fw->has('Payment::updateLockedApi'), 'la seconde création du même mode refuse');
		$this->assertEquals(1, Payment::model()->whereSale($eSale)->whereMethod($eMethodOther)->count(), 'un seul règlement de ce mode');

		// La vente livrée entre la lecture et l'écriture
		$eMethodThird = MethodLib::getForMarket($this->eStructure, new \selling\Customer())
			->find(fn(Method $eMethod) => $eMethod->is($ePayment['method']) === FALSE and $eMethod->is($eMethodOther) === FALSE and $eMethod['fqn'] !== MethodLib::WALLET and $eMethod->isOnline() === FALSE, limit: 1);

		$this->assertTrue($eMethodThird->notEmpty(), 'la caisse propose un troisième moyen');

		$eSaleRead = \selling\SaleLib::getById($ePayment['sale']);

		\selling\Sale::model()->update($ePayment['sale'], ['preparationStatus' => \selling\Sale::DELIVERED]);

		$fw = new \FailWatch();

		PaymentLib::createForMarketSale($eSaleRead, new Payment(['method' => $eMethodThird, 'status' => Payment::NOT_PAID, 'amountIncludingVat' => 1.0]), 'updateLockedApi');

		$this->assertTrue($fw->has('Payment::updateLockedApi'), 'la vente livrée refuse la création');
		$this->assertEquals(0, Payment::model()->whereSale($eSale)->whereMethod($eMethodThird)->count(), 'aucun règlement du troisième moyen');

	}

	/** Le montant posé par l'API passe sans changement entre ses gardes et l'écriture. */
	public function testApiAmountWrites(): void {

		$ePayment = $this->createPayment();

		$response = $this->callApi('PATCH', 'marketSale/{id}/payment', body: ['method' => $ePayment['method']['id'], 'amount' => 5.0], get: ['id' => $ePayment['sale']['id']]);

		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertEquals(5.0, $this->getAmount($ePayment), 'le montant est celui posé');

	}

	/** Un autre écran retire le règlement entre la lecture du changement de mode et son écriture : le refus le dit. */
	public function testUpdateMethodOnDeletedPayment(): void {

		$ePayment = $this->createPayment();

		$ePaymentRead = PaymentLib::getById($ePayment['id']);
		$eSale = \selling\SaleLib::getById($ePayment['sale']);

		$eMethodOther = MethodLib::getForMarket($this->eStructure, new \selling\Customer())
			->find(fn(Method $eMethod) => $eMethod->is($ePayment['method']) === FALSE and $eMethod['fqn'] !== MethodLib::WALLET and $eMethod->isOnline() === FALSE, limit: 1);

		$this->assertTrue($eMethodOther->notEmpty(), 'la caisse propose un autre moyen');

		// Posé par le modèle, comme le retrait d'un autre écran le laisse
		Payment::model()->delete($ePayment);

		$fw = new \FailWatch();

		PaymentMarketLib::updateMethod($eSale, $ePaymentRead, $eMethodOther);

		$this->assertTrue($fw->has('Payment::updateMethodDeleted'), 'le changement de mode refuse et dit le règlement supprimé');
		$this->assertEquals(0, Payment::model()->whereSale($eSale)->whereMethod($eMethodOther)->count(), 'aucun règlement dans l\'autre moyen');

	}

	/** Un autre moyen que celui du règlement, que la caisse propose. */
	private function getMethodOther(Payment $ePayment): Method {

		$eMethodOther = MethodLib::getForMarket($this->eStructure, new \selling\Customer())
			->find(fn(Method $eMethod) => $eMethod->is($ePayment['method']) === FALSE and $eMethod['fqn'] !== MethodLib::WALLET and $eMethod->isOnline() === FALSE, limit: 1);

		$this->assertTrue($eMethodOther->notEmpty(), 'la caisse propose un autre moyen');

		return $eMethodOther;

	}

	/**
	 * La vente passe payée entre la garde de `market:doUpdatePaymentMethod` (ou de `PATCH marketSale/{id}/payment`) et le
	 * changement de mode : la vente se rejuge sous son verrou, et le règlement garde son mode.
	 */
	public function testUpdateMethodSaleDeliveredMeanwhile(): void {

		$ePayment = $this->createPayment();

		$ePaymentRead = PaymentLib::getById($ePayment['id']);
		$eSaleRead = \selling\SaleLib::getById($ePayment['sale']);
		$eMethodOther = $this->getMethodOther($ePayment);

		$this->assertTrue($eSaleRead->acceptMarketSaleUpdate(), 'la page lit la vente en cours');

		\selling\Sale::model()->update($ePayment['sale'], ['preparationStatus' => \selling\Sale::DELIVERED]);

		$fw = new \FailWatch();

		PaymentMarketLib::updateMethod($eSaleRead, $ePaymentRead, $eMethodOther, checkMarketStatus: TRUE);

		$this->assertTrue($fw->has('Sale::market.status'), 'le changement de mode refuse : '.$fw);
		$this->assertEquals($ePayment['method']['id'], Payment::model()->whereId($ePayment['id'])->getValue('method')['id'], 'le règlement garde son mode');

	}

	/** La vente est clôturée entre la garde de la page ou de `DELETE marketSale/{id}/payment` et le retrait : le règlement reste. */
	public function testDeleteMethodSaleClosedMeanwhile(): void {

		$ePayment = $this->createPayment();

		$ePaymentRead = PaymentLib::getById($ePayment['id']);
		$eSaleRead = \selling\SaleLib::getById($ePayment['sale']);

		$this->assertTrue($eSaleRead->acceptMarketSaleUpdate(), 'la page lit la vente en cours');

		\selling\Sale::model()->update($ePayment['sale'], ['closed' => TRUE]);

		$fw = new \FailWatch();

		PaymentMarketLib::deleteMethod($eSaleRead, $ePaymentRead, checkMarketStatus: TRUE);

		$this->assertTrue($fw->has('Sale::market.status'), 'le retrait refuse : '.$fw);
		$this->assertEquals(1, Payment::model()->whereId($ePayment['id'])->count(), 'le règlement reste');

	}

	/** La vente passe payée entre la garde de « Compléter » et l'écriture : aucun règlement ne s'ajoute. */
	public function testFillMethodSaleDeliveredMeanwhile(): void {

		$ePayment = $this->createPayment();

		// Il reste 7 € à régler, que « Compléter » donnerait à l'autre moyen
		Payment::model()->update($ePayment, ['amountIncludingVat' => 5.0]);

		$eSaleRead = \selling\SaleLib::getById($ePayment['sale']);
		$eMethodOther = $this->getMethodOther($ePayment);

		$this->assertTrue($eSaleRead->acceptMarketSaleUpdate(), 'la page lit la vente en cours');

		\selling\Sale::model()->update($ePayment['sale'], ['preparationStatus' => \selling\Sale::DELIVERED]);

		$fw = new \FailWatch();

		PaymentMarketLib::fillMethod($eSaleRead, $eMethodOther, checkMarketStatus: TRUE);

		$this->assertTrue($fw->has('Sale::market.status'), '« Compléter » refuse : '.$fw);
		$this->assertEquals(0, Payment::model()->whereSale($ePayment['sale'])->whereMethod($eMethodOther)->count(), 'aucun règlement dans l\'autre moyen');
		$this->assertEquals(5.0, $this->getAmount($ePayment), 'le règlement garde son montant');

	}

	/** Un règlement envoyé d'un écran resté ouvert, alors que la vente s'est terminée ou annulée sur un autre. */
	public function testPaymentIsRefusedByAMessageOnASaleEndedMeanwhile(): void {

		$ePayment = $this->createPayment();
		$eMethodOther = $this->getMethodOther($ePayment);

		$routes = [
			['selling/market:doFillPaymentMethod', ['paymentMethod' => (string)$eMethodOther['id']]],
			['selling/market:doUpdatePaymentMethod', ['action' => 'update', 'payment' => (string)$ePayment['id'], 'paymentMethod' => (string)$eMethodOther['id']]],
			['selling/market:doUpdatePaymentMethod', ['action' => 'remove', 'payment' => (string)$ePayment['id']]],
		];

		foreach([\selling\Sale::DELIVERED, \selling\Sale::CANCELED] as $preparationStatus) {

			\selling\Sale::model()->update($ePayment['sale'], ['preparationStatus' => $preparationStatus]);

			foreach($routes as [$page, $post]) {

				$name = $page.' '.($post['action'] ?? '').' sur une vente '.$preparationStatus;

				[$action] = $this->execute($page, $ePayment['sale'], $post);

				$this->assertTrue($action instanceof \FailAction, $name.' : '.get_class($action));
				$this->assertEquals(['Sale::market.status'], array_column(new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action)->get(), 1), $name);
				$this->assertEquals(
					$ePayment['method']['id'],
					Payment::model()->whereId($ePayment['id'])->whereSale($ePayment['sale'])->getValue('method')['id'] ?? NULL,
					$name.' : le règlement ne change pas'
				);

			}

		}

	}

	/**
	 * Les entrées de la page et de l'API rejugent la vente sous son verrou : celui qu'elles posent lit son état
	 * (`\selling\MarketLib::lockSale()`), là où une écriture interne ne verrouille que la ligne.
	 */
	public function testEntriesLockSaleStatus(): void {

		$isStatusLock = fn(string $query) => (
			$this->isLock($query, new \selling\SaleModel()) and
			str_contains($query, 'preparationStatus')
		);

		$ePayment = $this->createPayment();
		$eMethodOther = $this->getMethodOther($ePayment);

		[$action, $queries] = $this->execute('selling/market:doFillPaymentMethod', $ePayment['sale'], ['paymentMethod' => (string)$eMethodOther['id']]);

		$this->assertEquals(\ReloadLayerAction::class, get_class($action), 'doFillPaymentMethod passe, levé : '.get_class($action).' '.$action->getMessage());
		$this->assertDiffer(NULL, $this->findQuery($queries, $isStatusLock), 'doFillPaymentMethod rejuge la vente sous verrou');

		[$action, $queries] = $this->execute('selling/market:doUpdatePaymentMethod', $ePayment['sale'], ['action' => 'complete', 'paymentMethod' => (string)$ePayment['method']['id']]);

		$this->assertEquals(\ReloadAction::class, get_class($action), '« Compléter » passe, levé : '.get_class($action).' '.$action->getMessage());
		$this->assertDiffer(NULL, $this->findQuery($queries, $isStatusLock), '« Compléter » rejuge la vente sous verrou');

		[$action, $queries] = $this->execute('selling/market:doUpdatePaymentMethod', $ePayment['sale'], ['action' => 'update', 'payment' => (string)$ePayment['id'], 'paymentMethod' => (string)$this->getMethodOther(PaymentLib::getById($ePayment['id']))['id']]);

		$this->assertEquals(\ReloadAction::class, get_class($action), 'le changement de mode passe, levé : '.get_class($action).' '.$action->getMessage());
		$this->assertDiffer(NULL, $this->findQuery($queries, $isStatusLock), 'le changement de mode rejuge la vente sous verrou');

		[$action, $queries] = $this->execute('selling/market:doUpdatePaymentMethod', $ePayment['sale'], ['action' => 'remove', 'payment' => (string)$ePayment['id']]);

		$this->assertEquals(\ReloadAction::class, get_class($action), 'le retrait passe, levé : '.get_class($action).' '.$action->getMessage());
		$this->assertDiffer(NULL, $this->findQuery($queries, $isStatusLock), 'le retrait rejuge la vente sous verrou');

		$queries = \Database::capture(function() use($ePayment, &$response) {
			$response = $this->callApi('PATCH', 'marketSale/{id}/payment', body: ['method' => $ePayment['method']['id']], get: ['id' => $ePayment['sale']['id']]);
		});

		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertDiffer(NULL, $this->findQuery($queries, $isStatusLock), 'PATCH marketSale/{id}/payment rejuge la vente sous verrou');

		$queries = \Database::capture(function() use($ePayment, &$response) {
			$response = $this->callApi('DELETE', 'marketSale/{id}/payment', get: ['id' => $ePayment['sale']['id'], 'method' => $ePayment['method']['id']]);
		});

		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertDiffer(NULL, $this->findQuery($queries, $isStatusLock), 'DELETE marketSale/{id}/payment rejuge la vente sous verrou');

	}

	/**
	 * Un autre appareil change le prix de l'article entre la lecture de « Compléter » et l'écriture : le reste dû se
	 * compte sur le total relu sous le verrou. Deux règlements laissent la répartition au caissier, le changement ne les
	 * touche donc pas.
	 */
	public function testFillMethodCountsTotalUnderLock(): void {

		$ePayment = $this->createPayment();
		$eMethodOther = $this->getMethodOther($ePayment);

		Payment::model()->update($ePayment, ['amountIncludingVat' => 5.0]); // décor : un premier règlement partiel, écrit en direct pour ne pas passer par les gardes que le test éprouve

		$fw = new \FailWatch();

		PaymentLib::createForMarketSale(\selling\SaleLib::getById($ePayment['sale']), new Payment(['method' => $eMethodOther, 'status' => Payment::NOT_PAID, 'amountIncludingVat' => 2.0]), 'updateLockedApi');

		$this->assertTrue($fw->ok(), 'second règlement du décor refusé : '.$fw);

		$eSaleRead = \selling\SaleLib::getById($ePayment['sale']);

		$this->setItem($eSaleRead, 15.0);

		$this->assertEquals(15.0, \selling\Sale::model()->whereId($ePayment['sale'])->getValue('priceIncludingVat'), 'la vente vaut 15 € après le changement');

		PaymentMarketLib::fillMethod($eSaleRead, $eMethodOther, checkMarketStatus: TRUE);

		$this->assertTrue($fw->ok(), '« Compléter » passe : '.$fw);
		$this->assertEquals(10.0, Payment::model()->whereSale($ePayment['sale'])->whereMethod($eMethodOther)->getValue('amountIncludingVat'), 'l\'autre moyen solde les 15 €, pas les 12 € lus avant');

	}

	/** La vente passe payée entre la garde de l'arrondi et l'écriture : la remise ne bouge pas. */
	public function testRoundSaleDeliveredMeanwhile(): void {

		$ePayment = $this->createPayment(12.37);

		$eSaleRead = \selling\SaleLib::getById($ePayment['sale']);

		$this->assertTrue($eSaleRead->isOpen(), 'la page lit la vente ouverte');

		\selling\Sale::model()->update($ePayment['sale'], ['preparationStatus' => \selling\Sale::DELIVERED]); // la livraison faite par un autre appareil, posée en direct pour tomber entre la lecture de la page et le verrou, ce qu'aucun geste du Lib ne place à cet instant

		$fw = new \FailWatch();

		\selling\SaleLib::round($eSaleRead, checkOpen: TRUE);

		$this->assertTrue($fw->has('Sale::market.status'), 'l\'arrondi refuse : '.$fw);
		$this->assertEquals(0.0, \selling\Sale::model()->whereId($ePayment['sale'])->getValue('discountRound'), 'aucun arrondi ne s\'écrit');

	}

	/** Sur une vente ouverte, l'arrondi sous verrou s'écrit. */
	public function testRoundWrites(): void {

		$ePayment = $this->createPayment(12.37);

		$fw = new \FailWatch();

		\selling\SaleLib::round(\selling\SaleLib::getById($ePayment['sale']), checkOpen: TRUE);

		$this->assertTrue($fw->ok(), 'l\'arrondi passe : '.$fw);
		$this->assertEquals(0.07, \selling\Sale::model()->whereId($ePayment['sale'])->getValue('discountRound'), 'l\'écart part en remise');
		$this->assertEquals(12.3, $this->getAmount($ePayment), 'le règlement suit le total arrondi');

	}

	/**
	 * La remise et l'arrondi, depuis la page comme depuis l'API, rejugent la vente sous son verrou : celui qu'ils posent
	 * lit l'état que juge la garde (`Sale::acceptMarketDiscount()`, `Sale::isOpen()`).
	 */
	public function testDiscountAndRoundEntriesLockSaleStatus(): void {

		$isLockReading = fn(string $property) => fn(string $query) => (
			$this->isLock($query, new \selling\SaleModel()) and
			str_contains($query, $property)
		);

		$ePayment = $this->createPayment(12.37);

		[$action, $queries] = $this->execute('selling/sale:doUpdateDiscount', $ePayment['sale'], ['discountPercent' => '10', 'discountValue' => '0']);

		$this->assertEquals(\ReloadAction::class, get_class($action), 'la remise de la page passe, levé : '.get_class($action).' '.$action->getMessage());
		$this->assertDiffer(NULL, $this->findQuery($queries, $isLockReading('paymentStatus')), 'la remise de la page rejuge la vente sous verrou');

		$queries = \Database::capture(function() use($ePayment, &$response) {
			$response = $this->callApi('PATCH', 'marketSale/{id}/discount', body: ['discountPercent' => 0, 'discountValue' => 1.0], get: ['id' => $ePayment['sale']['id']]);
		});

		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertDiffer(NULL, $this->findQuery($queries, $isLockReading('paymentStatus')), 'PATCH marketSale/{id}/discount rejuge la vente sous verrou');

		\selling\ConfigurationLib::updateProperty($this->eStructure, 'marketRound', TRUE);

		[$action, $queries] = $this->execute('selling/sale:doRound', $ePayment['sale']);

		$this->assertEquals(\ReloadAction::class, get_class($action), 'l\'arrondi de la page passe, levé : '.get_class($action).' '.$action->getMessage());
		$this->assertDiffer(NULL, $this->findQuery($queries, $isLockReading('preparationStatus')), 'l\'arrondi de la page rejuge la vente sous verrou');

		$queries = \Database::capture(function() use($ePayment, &$response) {
			$response = $this->callApi('PATCH', 'marketSale/{id}/round', get: ['id' => $ePayment['sale']['id']]);
		});

		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertDiffer(NULL, $this->findQuery($queries, $isLockReading('preparationStatus')), 'PATCH marketSale/{id}/round rejuge la vente sous verrou');

	}

	/** Sans changement entre la lecture et l'écriture, la page supprime le règlement. */
	public function testDelete(): void {

		$ePayment = $this->createPayment();

		[$action] = $this->execute('payment/payment:doDelete', $ePayment);

		$this->assertEquals(\ReloadAction::class, get_class($action), 'la suppression passe, levé : '.get_class($action).' '.$action->getMessage());
		$this->assertEquals(0, Payment::model()->whereId($ePayment['id'])->count(), 'le règlement est supprimé');

	}

}
?>
