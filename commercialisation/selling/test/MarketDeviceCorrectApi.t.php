<?php
namespace selling;

/**
 * Annuler et corriger une vente payée depuis la caisse mobile, par `POST marketSale` : l'avoir (`corrects`), puis la vente
 * neuve (`creditNote`), jugés comme ceux de la caisse du site (`MarketDeviceCorrect`). La cagnotte se débite et se
 * recrédite dans l'application de Ouvretaferme, jamais sous une clé personnelle ni sous le jeton d'une application tierce.
 *
 * Les envois simultanés sont dans `MarketDeviceCorrectLock`, qui les joue par `callFromProgram()`.
 *
 * Lancement : dev/test package=selling file=MarketDeviceCorrectApi
 */
class MarketDeviceCorrectApiTest extends MarketDeviceCorrectFixtureTest {

	private function getFailNames(array $response): array {
		return array_column($response['body'], 'code');
	}

	/** Le corps scellé qu'envoie la caisse mobile. */
	private function getBody(Sale $eSaleMarket, array $input): array {
		return ['market' => $eSaleMarket['id']] + $this->seal($eSaleMarket, $input);
	}

	private function post(Sale $eSaleMarket, array $input, \user\User $eUser = new \user\User()): array {
		return $this->callAs($eUser->empty() ? $this->getAdmin() : $eUser, 'POST', 'marketSale', body: $this->getBody($eSaleMarket, $input));
	}

	private function getReplacement(int $sequence, int $sequenceCredit, string $sealCredit, array $input = []): array {

		return $this->getInput($sequence, $input + [
			'soldAt' => \Clock::date().' 09:32:00',
			'creditNote' => ['sequence' => $sequenceCredit, 'seal' => $sealCredit],
		]);

	}

	private function getTotal(Sale $eSaleMarket): int {
		return (int)round(Sale::model()->whereId($eSaleMarket)->getValue('priceIncludingVat') * 100);
	}

	private function createCustomerWallet(float $balance): Customer {

		$eCustomer = $this->createCustomerIndividual();
		$eCustomer['structure'] = $this->eStructure;

		\payment\WalletLib::enable($eCustomer, $balance);

		return CustomerLib::getById($eCustomer['id']);

	}

	private function getBalance(Customer $eCustomer): ?float {
		return Customer::model()->whereId($eCustomer['id'])->getValue('wallet');
	}

	private function countMovements(Customer $eCustomer): int {
		return \payment\Wallet::model()->whereCustomer($eCustomer)->count();
	}

	private function getPaymentsWallet(int $amount = 300): array {
		return [['method' => $this->getMethodByFqn(\payment\MethodLib::WALLET)['id'], 'amount' => $amount]];
	}

	private function assertAside(Sale $eSaleMarket, string $reason, array $response, int $total, string $case): void {

		$this->assertEquals([202, $reason], [$response['status'], $response['body']['setAside']['reason'] ?? NULL], $case.' : '.json_encode($response['body']));
		$this->assertEquals($total, $this->getTotal($eSaleMarket), $case.' : le marché ne bouge pas');

	}

	/** Ce qu'un second processus demande : sa connexion, que le cas guette, puis la réponse de la route. */
	public function callFromProgram(int $structure, int $user, string $method, string $route, array $get, array $body): void {

		$this->eStructure = \structure\StructureLib::getById($structure);
		$this->init();

		fwrite(STDOUT, Sale::model()->pdo()->query('SELECT CONNECTION_ID()')->fetchColumn()."\n");
		fwrite(STDOUT, json_encode($this->callAs(\user\UserLib::getById($user), $method, $route, $get, $body, $structure))."\n");

	}

	/** Une vente de 3 € annulée puis refaite à 4,50 €, chaque envoi renvoyé une fois. */
	public function testReverseThenReplace(): void {

		[$eSaleMarket] = $this->openMarket();

		$eSale = $this->receive($eSaleMarket, 1);

		$correction = $this->getCorrection($eSale, 2);
		$sealCredit = $this->seal($eSaleMarket, $correction)['marketSeal'];

		$credit = $this->post($eSaleMarket, $correction);

		$this->assertEquals([201, TRUE], [$credit['status'], $credit['body']['selling'] ?? NULL], json_encode($credit['body']));
		$this->assertEquals([-3.0, Sale::DELIVERED, Sale::PAID], [$credit['body']['priceIncludingVat'], $credit['body']['preparationStatus'], $credit['body']['paymentStatus']], 'l\'avoir est livré et payé');
		$this->assertFalse(array_key_exists('correction', $credit['body']), 'le sceau ne sort pas de la réponse d\'un envoi');
		$this->assertEquals($eSale['id'], Sale::model()->whereId($credit['body']['id'])->getValue('duplicateOf')['id'], 'il annule la vente');
		$this->assertEquals(0, $this->getTotal($eSaleMarket), 'le marché revient à zéro');

		$creditAgain = $this->post($eSaleMarket, $correction);

		$this->assertEquals([200, $credit['body']['id']], [$creditAgain['status'], $creditAgain['body']['id']], 'le renvoi rend le même avoir');

		$items = [['parent' => $this->getItemParent($eSaleMarket['id'])['id'], 'locked' => Item::PRICE, 'number' => 15000, 'unitPrice' => 30000, 'unitPriceInitial' => NULL, 'price' => 450, 'packaging' => NULL]];
		$replacement = $this->getReplacement(3, 2, $sealCredit, ['items' => $items]);

		$sale = $this->post($eSaleMarket, $replacement);
		$saleAgain = $this->post($eSaleMarket, $replacement);

		$this->assertEquals([201, 4.5], [$sale['status'], $sale['body']['priceIncludingVat'] ?? NULL], json_encode($sale['body']));
		$this->assertEquals([200, $sale['body']['id']], [$saleAgain['status'], $saleAgain['body']['id']], 'le renvoi rend la même vente');
		$this->assertEquals([450, 3], [$this->getTotal($eSaleMarket), Sale::model()->whereMarketParent($eSaleMarket)->count()], 'le marché compte la vente neuve seule');

		// La taxe du marché est celle de la vente neuve : l'avoir a rendu celle de la vente annulée
		$eSaleMarketRead = SaleLib::getById($eSaleMarket['id']);
		$eSaleNew = SaleLib::getById($sale['body']['id']);

		$this->assertTrue($eSaleNew['vat'] > 0.0, 'la vente neuve porte une taxe');
		$this->assertEquals([$eSaleNew['vat'], $eSaleNew['priceExcludingVat']], [$eSaleMarketRead['vat'], $eSaleMarketRead['priceExcludingVat']], 'la taxe et le hors taxe du marché');

	}

	/** La vente encaissée par un autre poste du marché s'annule aussi, et une seule fois. */
	public function testSecondCreditNoteFromAnotherDevice(): void {

		[$eSaleMarket] = $this->openMarket();
		$this->takeService($eSaleMarket, self::KEY_OTHER);

		$eSale = $this->receive($eSaleMarket, 1);

		$this->assertEquals(201, $this->post($eSaleMarket, $this->getCorrection($eSale, 1, ['key' => self::KEY_OTHER]))['status'], 'un autre poste l\'annule');
		$this->assertAside($eSaleMarket, MarketDeviceSetAside::CORRECTION_REFUSED, $this->post($eSaleMarket, $this->getCorrection($eSale, 2)), 0, 'le poste qui l\'a encaissée, ensuite');

	}

	/** Une vente neuve arrivée avant son avoir est gardée hors des totaux, et n'entre plus : son renvoi rend la même ligne. */
	public function testReplacementBeforeItsCreditNote(): void {

		[$eSaleMarket] = $this->openMarket();

		$eSale = $this->receive($eSaleMarket, 1);
		$correction = $this->getCorrection($eSale, 2);
		$replacement = $this->getReplacement(3, 2, $this->seal($eSaleMarket, $correction)['marketSeal']);

		$response = $this->post($eSaleMarket, $replacement);

		$this->assertAside($eSaleMarket, MarketDeviceSetAside::CORRECTION_REFUSED, $response, 300, 'avant l\'avoir');
		$this->assertEquals(201, $this->post($eSaleMarket, $correction)['status'], 'l\'avoir entre');

		$again = $this->post($eSaleMarket, $replacement);

		$this->assertAside($eSaleMarket, MarketDeviceSetAside::CORRECTION_REFUSED, $again, 0, 'au renvoi');
		$this->assertEquals($response['body']['setAside']['id'], $again['body']['setAside']['id'], 'la même ligne');

	}

	/** Le marché clôturé entre l'avoir et la vente neuve : l'avoir reste, la vente neuve est gardée hors des totaux. */
	public function testCloseBetweenTheCreditNoteAndTheReplacement(): void {

		[$eSaleMarket] = $this->openMarket();

		$eSale = $this->receive($eSaleMarket, 1);
		$eSaleOther = $this->receive($eSaleMarket, 2);
		$correction = $this->getCorrection($eSale, 3);

		$this->assertEquals(201, $this->post($eSaleMarket, $correction)['status']);

		Sale::model()->update($eSaleMarket, ['preparationStatus' => Sale::DELIVERED]);

		$response = $this->post($eSaleMarket, $this->getReplacement(4, 3, $this->seal($eSaleMarket, $correction)['marketSeal']));

		$this->assertAside($eSaleMarket, MarketDeviceSetAside::AFTER_CLOSE, $response, 300, 'la vente neuve');
		$this->assertEquals(FALSE, $response['body']['selling'], 'le marché ne vend plus');
		$this->assertAside($eSaleMarket, MarketDeviceSetAside::AFTER_CLOSE, $this->post($eSaleMarket, $this->getCorrection($eSaleOther, 5)), 300, 'un avoir de plus');

	}

	/** Une vente par carte, et un avoir qui n'est pas l'opposé de la vente. */
	public function testRefusedCorrections(): void {

		[$eSaleMarket] = $this->openMarket();

		$eSaleCard = $this->receive($eSaleMarket, 1, ['payments' => [['method' => $this->getMethodByFqn(\payment\MethodLib::CARD)['id'], 'amount' => 300]]]);
		$eSale = $this->receive($eSaleMarket, 2);

		$this->assertAside($eSaleMarket, MarketDeviceSetAside::CORRECTION_REFUSED, $this->post($eSaleMarket, $this->getCorrection($eSaleCard, 3)), 600, 'vente par carte');

		$correction = $this->getCorrection($eSale, 4);
		$correction['items'][0] = ['number' => -5000, 'price' => -150] + $correction['items'][0];
		$correction['payments'][0]['amount'] = -150;

		$this->assertAside($eSaleMarket, MarketDeviceSetAside::CORRECTION_REFUSED, $this->post($eSaleMarket, $correction), 600, 'la moitié de la vente');

		$correction = $this->getCorrection($eSale, 5, ['corrects' => ['sequence' => 2, 'seal' => str_repeat('a', 64)]]);

		$this->assertAside($eSaleMarket, MarketDeviceSetAside::CORRECTION_REFUSED, $this->post($eSaleMarket, $correction), 600, 'un sceau inconnu');

	}

	/** Une vente d'un autre marché ou d'une autre structure ne se trouve pas, même sous son vrai sceau. */
	public function testSaleOfAnotherMarketIsNotFound(): void {

		[$eSaleMarket] = $this->openMarket();

		$eSaleMarketOther = $this->createMarket(['preparationStatus' => Sale::SELLING]);
		$this->takeService($eSaleMarketOther, self::KEY_OTHER);

		$eSaleOther = $this->receive($eSaleMarketOther, 1, ['key' => self::KEY_OTHER]);

		$items = $this->getCorrection($eSaleOther, 1)['items'];
		$items[0]['parent'] = $this->getItemParent($eSaleMarket['id'])['id'];

		$this->assertAside($eSaleMarket, MarketDeviceSetAside::CORRECTION_REFUSED, $this->post($eSaleMarket, $this->getCorrection($eSaleOther, 1, ['items' => $items])), 0, 'un autre marché');
		$this->assertEquals(0, Sale::model()->whereDuplicateOf($eSaleOther)->count(), 'sa vente n\'a pas d\'avoir');

		$eStructureForeign = \structure\StructureLib::getById(\structure\FixtureLib::F2);
		$eSaleMarketForeign = $this->createMarketForeign($eStructureForeign, self::KEY);

		// Hors Lib : une vente reçue par la structure voisine, dont seuls le numéro et le sceau comptent
		$eSaleForeign = new Sale(['structure' => $eStructureForeign, 'customer' => new Customer(), 'profile' => Sale::SALE_MARKET, 'type' => Customer::PRIVATE, 'taxes' => Sale::INCLUDING, 'hasVat' => TRUE, 'marketParent' => $eSaleMarketForeign, 'marketSequence' => 7, 'marketSeal' => str_repeat('b', 64), 'preparationStatus' => Sale::DELIVERED, 'deliveredAt' => \Clock::date(), 'priceIncludingVat' => 3.0]);
		Sale::model()->insert($eSaleForeign);

		$response = $this->post($eSaleMarket, $this->getCorrection($eSaleOther, 2, ['items' => $items, 'corrects' => ['sequence' => 7, 'seal' => str_repeat('b', 64)]]));

		$this->assertAside($eSaleMarket, MarketDeviceSetAside::CORRECTION_REFUSED, $response, 0, 'une autre structure');
		$this->assertEquals(0, Sale::model()->whereDuplicateOf($eSaleForeign)->count(), 'sa vente n\'a pas d\'avoir');

	}

	/** Les formes refusées en 400 n'écrivent rien, ni vente ni mise de côté. */
	public function testFormsAreRefused(): void {

		[$eSaleMarket] = $this->openMarket();

		$eSale = $this->receive($eSaleMarket, 1);
		$correction = $this->getCorrection($eSale, 2);
		$link = $correction['corrects'];

		$sale = $this->seal($eSaleMarket, $this->getInput(2));

		$withCard = $correction;
		$withCard['payments'][0]['checkout'] = 12;

		$saleWithCard = $sale;
		$saleWithCard['payments'][0]['checkout'] = 12;

		$cases = [
			'vente annulée au poste' => [['canceled' => TRUE] + $sale, ['Sale::market.canceled']],
			'carte passée au TPE' => [$saleWithCard, ['Sale::market.checkout']],
			'avoir annulé' => [['canceled' => TRUE] + $correction, ['Sale::market.canceled', 'Sale::market.corrects']],
			'avoir et vente neuve à la fois' => [['creditNote' => $link] + $correction, ['Sale::market.corrects']],
			'avoir par carte passée au TPE' => [$withCard, ['Sale::market.checkout', 'Sale::market.corrects']],
			'avoir mal formé' => [['corrects' => ['sequence' => '1'] + $link] + $correction, ['Sale::market.corrects']],
			'vente neuve mal formée' => [['creditNote' => ['sequence' => 1]] + $sale, ['Sale::market.corrects']],
			'avoir d\'une vente déclarée' => [['unsealedKey' => str_repeat('a', 32)] + $correction, ['Sale::market.corrects']],
			'vente neuve d\'une vente déclarée' => [['creditNote' => $link, 'unsealedKey' => str_repeat('a', 32)] + $sale, ['Sale::market.corrects']],
			'avoir sans la clé du service' => [['key' => NULL, 'corrects' => $link], ['MarketDevice::key.required']],
			'vente neuve sans la clé du service' => [['key' => NULL, 'creditNote' => $link], ['MarketDevice::key.required']],
		];

		foreach($cases as $case => [$input, $expected]) {

			$response = $this->callAs($this->getAdmin(), 'POST', 'marketSale', body: ['market' => $eSaleMarket['id'], 'marketSeal' => str_repeat('0', 64)] + $input);

			// Sans clé, aucun champ d'appareil ne précède la correction : c'est elle qui fait refuser l'envoi amputé
			if($input['key'] === NULL) {
				$response = $this->callAs($this->getAdmin(), 'POST', 'marketSale', body: ['market' => $eSaleMarket['id']] + $input);
			}

			$this->assertEquals([400, $expected], [$response['status'], $this->getFailNames($response)], $case.' : '.json_encode($response['body']));

		}

		$this->assertEquals([1, 0], [Sale::model()->whereMarketParent($eSaleMarket)->count(), MarketDeviceSetAside::model()->whereMarket($eSaleMarket)->count()], 'rien n\'est écrit');

	}

	/** Le paiement différé et la vente déclarée sans sceau perdraient le lien : ils refusent la correction. */
	public function testOtherRoutesRefuseTheLink(): void {

		[$eSaleMarket] = $this->openMarket();

		$eSale = $this->receive($eSaleMarket, 1);
		$eCustomer = $this->createCustomerIndividual();

		$link = ['sequence' => $eSale['marketSequence'], 'seal' => $eSale['marketSeal']];
		$items = [['parent' => $this->getItemParent($eSaleMarket['id'])['id'], 'locked' => Item::PRICE, 'number' => 10000, 'unitPrice' => 30000, 'unitPriceInitial' => NULL, 'price' => 300, 'packaging' => NULL]];

		$notPaid = ['market' => $eSaleMarket['id'], 'key' => self::KEY, 'customer' => $eCustomer['id'], 'discountPercent' => 0, 'discountValue' => 0, 'round' => FALSE, 'items' => $items, 'total' => 300];
		$unsealed = ['key' => str_repeat('c', 32), 'market' => $eSaleMarket['id'], 'reason' => MarketDeviceSetAside::SECRET_MISSING, 'soldAt' => \Clock::date().' 09:00:00', 'discountPercent' => 0, 'discountValue' => 0, 'round' => FALSE, 'items' => $items, 'payments' => [['method' => $this->getMethod()['id'], 'amount' => 300]], 'total' => 300];

		foreach(['marketSale/notPaid' => $notPaid, 'marketSaleUnsealed' => $unsealed] as $route => $body) {

			foreach(['corrects', 'creditNote'] as $property) {

				$response = $this->callAs($this->getAdmin(), 'POST', $route, body: [$property => $link] + $body);

				$this->assertEquals([400, ['Sale::market.corrects']], [$response['status'], $this->getFailNames($response)], $route.', '.$property.' : '.json_encode($response['body']));

			}

			$this->assertEquals([0, 0], [Sale::model()->whereCustomer($eCustomer)->count(), MarketDeviceSetAside::model()->whereMarket($eSaleMarket)->count()], $route.' : rien n\'est écrit');
			$this->assertEquals(201, $this->callAs($this->getAdmin(), 'POST', $route, body: $body)['status'], $route.' : le même envoi sans lien passe');

			Sale::model()->whereCustomer($eCustomer)->update(['customer' => new Customer()]);

		}

	}

	/** Sous le jeton de l'application, la vente débite la cagnotte, sous zéro comprise, et l'avoir la recrédite, une seule fois. */
	public function testWalletUnderTheOfficialApplication(): void {

		[$eSaleMarket] = $this->openMarket();

		$eCustomer = $this->createCustomerWallet(5.0);
		$input = ['customer' => $eCustomer['id'], 'payments' => $this->getPaymentsWallet()];

		$first = $this->post($eSaleMarket, $this->getInput(1, $input));

		$this->assertEquals([201, 2.0], [$first['status'], $this->getBalance($eCustomer)], 'la vente débite 3 € : '.json_encode($first['body']));

		$second = $this->post($eSaleMarket, $this->getInput(2, $input));

		$this->assertEquals([201, -1.0], [$second['status'], $this->getBalance($eCustomer)], 'la suivante passe sous zéro');

		$correction = $this->getCorrection(SaleLib::getById($second['body']['id']), 3);
		$movements = $this->countMovements($eCustomer);

		$this->assertEquals([201, 2.0], [$this->post($eSaleMarket, $correction)['status'], $this->getBalance($eCustomer)], 'l\'avoir rend 3 €');
		$this->assertEquals([200, 2.0, $movements + 1], [$this->post($eSaleMarket, $correction)['status'], $this->getBalance($eCustomer), $this->countMovements($eCustomer)], 'son renvoi ne rend rien de plus');

		$replacement = $this->getReplacement(4, 3, $this->seal($eSaleMarket, $correction)['marketSeal'], ['payments' => $this->getPaymentsWallet()] + $input);

		$this->assertEquals([201, -1.0], [$this->post($eSaleMarket, $replacement)['status'], $this->getBalance($eCustomer)], 'la vente neuve débite');
		$this->assertEquals([200, -1.0], [$this->post($eSaleMarket, $replacement)['status'], $this->getBalance($eCustomer)], 'son renvoi ne débite rien de plus');

	}

	/** Une cagnotte désactivée depuis, ou un client sans cagnotte : la vente est gardée hors des totaux, et la cagnotte reste fermée. */
	public function testClosedWallet(): void {

		[$eSaleMarket] = $this->openMarket();

		$eCustomer = $this->createCustomerWallet(3.0);
		$input = ['customer' => $eCustomer['id'], 'payments' => $this->getPaymentsWallet()];

		$sale = $this->post($eSaleMarket, $this->getInput(1, $input));

		$this->assertEquals(201, $sale['status']);

		\payment\WalletLib::disable(CustomerLib::getById($eCustomer['id']));

		$this->assertAside($eSaleMarket, MarketDeviceSetAside::CORRECTION_REFUSED, $this->post($eSaleMarket, $this->getCorrection(SaleLib::getById($sale['body']['id']), 2)), 300, 'l\'avoir');
		$this->assertAside($eSaleMarket, MarketDeviceSetAside::WALLET_REFUSED, $this->post($eSaleMarket, $this->getInput(3, $input)), 300, 'une vente');
		$this->assertTrue($this->getBalance($eCustomer) === NULL, 'la cagnotte reste fermée');

	}

	public function testPersonalKeyNeverTouchesAWallet(): void {
		$this->playWithoutWallet();
	}

	public function testThirdPartyApplicationNeverTouchesAWallet(): void {

		\api\ApiSetting::$devAccessToken = function(): \api\AccessToken {

			$eAccessToken = $this->getDevAccessToken($this->eStructure['id']);
			$eAccessToken['client']['isPersonal'] = FALSE;

			return $eAccessToken;

		};

		$this->playWithoutWallet();

	}

	/**
	 * Hors de l'application de Ouvretaferme, la cagnotte ne bouge pas : la vente comme l'avoir partent de côté sous
	 * `wallet-refused`, que rien ne reprend, avant tout autre motif. Une vente en espèces s'y corrige.
	 */
	private function playWithoutWallet(): void {

		[$eSaleMarket, $eMarketDevice] = $this->openMarket();

		$eCustomer = $this->createCustomerWallet(5.0);
		$input = ['customer' => $eCustomer['id'], 'payments' => $this->getPaymentsWallet()];

		$eSaleWallet = $this->receive($eSaleMarket, 1, $input);
		$eSale = $this->receive($eSaleMarket, 2);

		$movements = $this->countMovements($eCustomer);
		$postWithoutWallet = fn(array $sent): array => $this->callApi('POST', 'marketSale', body: $this->getBody($eSaleMarket, $sent));

		$this->assertAside($eSaleMarket, MarketDeviceSetAside::WALLET_REFUSED, $postWithoutWallet($this->getInput(3, $input)), 600, 'une vente');
		$this->assertAside($eSaleMarket, MarketDeviceSetAside::WALLET_REFUSED, $postWithoutWallet($this->getCorrection($eSaleWallet, 4)), 600, 'un avoir');

		$this->assertEquals(201, $postWithoutWallet($this->getCorrection($eSale, 5))['status'], 'une vente en espèces s\'annule');

		$this->returnService($eMarketDevice, 5);

		$response = $postWithoutWallet($this->getInput(6, $input));

		$this->assertAside($eSaleMarket, MarketDeviceSetAside::WALLET_REFUSED, $response, 300, 'une vente après le service rendu');

		$eMarketDeviceSetAside = MarketDeviceSetAside::model()
			->select(MarketDeviceSetAside::getSelection() + ['market' => ['profile', 'preparationStatus']])
			->whereId($response['body']['setAside']['id'])
			->get();

		$this->assertFalse($eMarketDeviceSetAside->acceptResume(), 'elle ne se reprend pas');
		$this->assertEquals([2.0, $movements], [$this->getBalance($eCustomer), $this->countMovements($eCustomer)], 'la cagnotte n\'a pas bougé');

	}

	/** Le mode de règlement d'une vente en cours ne passe toujours pas en cagnotte par l'API. */
	public function testPaymentRouteStillRefusesTheWallet(): void {

		[$eSaleMarket] = $this->openMarket();

		$response = $this->callAs($this->getAdmin(), 'POST', 'marketSale', body: ['market' => $eSaleMarket['id']]);

		$this->assertEquals(201, $response['status'], json_encode($response['body']));

		$eCustomer = $this->createCustomerWallet(5.0);
		Sale::model()->update(new Sale(['id' => $response['body']['id']]), ['customer' => $eCustomer]);

		$payment = $this->callAs($this->getAdmin(), 'PATCH', 'marketSale/{id}/payment', ['id' => $response['body']['id']], ['method' => $this->getMethodByFqn(\payment\MethodLib::WALLET)['id'], 'amount' => 1.0]);

		$this->assertRefused('unknown_method', 404, $payment, 'la cagnotte');
		$this->assertEquals(5.0, $this->getBalance($eCustomer));

	}

	/** Le vendeur corrige sous le poste qu'il a pris ; une personne sans la gestion des ventes et le poste d'une autre sont refusés. */
	public function testWhoMayCorrect(): void {

		$eSaleMarket = $this->createMarket(['preparationStatus' => Sale::SELLING]);
		$eUser = $this->getDecorUser(self::SELLER);

		$this->takeService($eSaleMarket, self::KEY);

		$eSale = $this->receive($eSaleMarket, 1);
		$eSaleOther = $this->receive($eSaleMarket, 2);

		$this->assertEquals(403, $this->post($eSaleMarket, $this->getCorrection($eSale, 3), $eUser)['status'], 'sans la gestion des ventes');

		$eUserSeller = $this->getSeller(self::SELLER);

		$this->assertRefused('market_device_not_owner', 403, $this->post($eSaleMarket, $this->getCorrection($eSale, 3), $eUserSeller), 'le poste d\'une autre personne');

		$this->takeService($eSaleMarket, self::KEY_OTHER, eUser: $eUserSeller);

		$this->assertEquals(201, $this->post($eSaleMarket, $this->getCorrection($eSale, 1, ['key' => self::KEY_OTHER]), $eUserSeller)['status'], 'le vendeur, sous son poste');

		\api\ApiSetting::$devScopes = ['commercialisation.market:read'];

		$this->assertEquals(403, $this->callApi('POST', 'marketSale', body: $this->getBody($eSaleMarket, $this->getCorrection($eSaleOther, 3)))['status'], 'une clé en lecture');
		$this->assertEquals(300, $this->getTotal($eSaleMarket), 'la seconde vente compte toujours');

	}

}
?>
