<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * L'article d'un avoir garde le compte de l'article qu'il rend, relu sur la vente. Sans lui, l'avoir part au compte du
 * produit, ou n'en a aucun pour un article sans produit.
 * Il en garde aussi la description et la remise, quand la fiche du produit a changé depuis la vente.
 *
 * Le panneau « Créer un avoir » est ouvert par sa route, ses champs lus comme le navigateur les envoie, puis postés :
 * - une vente avec un article du catalogue, un article sans produit et des frais de livraison, rendue en partie ;
 * - une vente facturée, et une vente qui porte deux fois le même produit à deux comptes ;
 * - une vente de caisse, dont le compte diffère de celui de l'article du marché ;
 * - une vente sans compte, et un compte que le plan n'a plus ;
 * - un envoi trafiqué : un compte posté, l'article d'une autre vente ou d'une autre structure, un produit changé.
 * S'y ajoutent l'avoir d'un poste de caisse, reçu puis repris, celui de « Rembourser », construit sans appeler Stripe, et la
 * copie d'une vente, qui ne reprend aucun compte.
 *
 * L'écriture qui en sort est jouée par `accounting/preaccounting/test/CreditNoteAccount.t.php`, et l'avoir d'un
 * abonnement par `commercialisation/pass/test/CreditNoteAccount.t.php`.
 *
 * Lancement : dev/test package=selling file=CreditNoteAccount
 */
class CreditNoteAccountTest extends MarketDeviceCorrectFixtureTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F2;

	public function testSale(): void {

		$eSale = $this->createSaleWithAccounts('7588', '467', '6241');

		$eSaleCreditNote = $this->submit($eSale, function(array $input) use($eSale): array {

			$input['number'][$this->getItem($eSale, $this->getProduct())['id']] = '1';
			$input['creditShipping'] = '1';

			return $input;

		});

		$this->assertEquals([
			['Courgette du décor', -1.0, '7588'],
			// Des frais rendus gardent leur quantité, sous un prix négatif
			['Frais de livraison', 1.0, '6241'],
			['Panier du décor', -2.0, '467'],
		], $this->getAccounts($eSaleCreditNote), 'chaque article rendu garde son compte');

		$this->assertEquals([
			['Courgette du décor', 3.0, '7588'],
			['Frais de livraison', 1.0, '6241'],
			['Panier du décor', 2.0, '467'],
		], $this->getAccounts($eSale), 'la vente ne change pas');

	}

	public function testInvoicedSale(): void {

		$eSale = $this->createSaleWithAccounts('7588', '467', NULL);

		// Sans `InvoiceLib::generate()`, qui valide sa propre transaction
		$eInvoice = InvoiceLib::getNew($this->eStructure, Invoice::FINAL);

		$eInvoice->merge([
			'customer' => $eSale['customer'],
			'status' => Invoice::CONFIRMED,
			'cSale' => new \Collection([$eSale]),
			'sales' => [$eSale['id']],
			'date' => $eSale['deliveredAt'],
		]);

		InvoiceLib::create($eInvoice);

		$eSale = SaleLib::getById($eSale['id']);
		$this->assertTrue($eSale['invoice']->notEmpty(), 'témoin : la vente est facturée');

		$this->assertEquals([
			['Courgette du décor', -3.0, '7588'],
			['Panier du décor', -2.0, '467'],
		], $this->getAccounts($this->submit($eSale)), 'l\'avoir de la vente facturée garde les comptes');

	}

	/** Le même produit deux fois, à deux comptes : chaque ligne de l'avoir prend celui de la sienne. */
	public function testSameProductTwice(): void {

		$eSale = $this->createSale();
		$this->createItem($eSale, $this->getProduct(), number: 3.0, unitPrice: 4.0);
		$this->createItem($eSale, $this->getProduct(), number: 5.0, unitPrice: 4.0);

		foreach([3.0 => '7588', 5.0 => '7011'] as $number => $accountNumber) {

			$eItem = Item::model()
				->select(['id'])
				->whereSale($eSale)
				->whereNumber($number)
				->get();

			$this->assertTrue($eItem->notEmpty(), 'témoin : la ligne de '.$number);
			$this->setAccount($eItem, $accountNumber);

		}

		$this->assertEquals([
			['Courgette du décor', -5.0, '7011'],
			['Courgette du décor', -3.0, '7588'],
		], $this->getAccounts($this->submit(SaleLib::getById($eSale['id']))), 'chaque ligne rend son compte');

	}

	public function testMarketSale(): void {

		$eSaleMarket = $this->createMarket();

		$open = $this->callApi('PATCH', 'market/{id}/open', get: ['id' => $eSaleMarket['id']]);
		$this->assertEquals(200, $open['status'], json_encode($open['body']));

		$eItemMarket = $this->getItemParent($eSaleMarket['id']);
		$this->setAccount($eItemMarket, '7011');

		$eSale = MarketLib::createFromMarket(SaleLib::getById($eSaleMarket['id']));

		$create = $this->callApi('POST', 'marketSaleItem', body: [
			'sale' => $eSale['id'],
			'parent' => $eItemMarket['id'],
			'locked' => Item::PRICE,
			'number' => 2.0,
			'unitPrice' => 3.0,
			'unitPriceInitial' => NULL,
			'price' => NULL,
			'packaging' => NULL
		]);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));

		\payment\PaymentMarketLib::fillMethod(SaleLib::getById($eSale['id']), $this->getMethod());
		MarketLib::doPaidMarketSale(SaleLib::getById($eSale['id']));

		$eSale = SaleLib::getById($eSale['id']);
		$this->assertEquals([['Courgette du décor', 2.0, '7011']], $this->getAccounts($eSale), 'témoin : la vente tient son compte du marché');

		$this->setAccount($this->getItem($eSale, $this->getProduct()), '7588');

		$this->assertEquals([['Courgette du décor', -2.0, '7588']], $this->getAccounts($this->submit($eSale)), 'l\'avoir garde le compte de la vente, et non celui du marché');

	}

	/** Un poste de caisse envoie l'avoir entier, sans compte. */
	public function testMarketDevice(): void {

		[$eSaleMarket] = $this->openMarket();
		$this->setAccount($this->getItemParent($eSaleMarket['id']), '7011');

		$eSale = $this->receive($eSaleMarket, 1);
		$this->setAccount($this->getItem($eSale, $this->getProduct()), '7588');

		$eSaleCreditNote = $this->send($eSaleMarket, $this->getCorrection($eSale, 2));

		$this->assertTrue($eSaleCreditNote->exists(), 'l\'avoir est reçu');
		$this->assertEquals([['Courgette du décor', -1.0, '7588']], $this->getAccounts($eSaleCreditNote), 'l\'avoir reçu garde le compte de la vente');

	}

	public function testMarketDeviceSetAside(): void {

		[$eSaleMarket] = $this->openMarket();
		$this->setAccount($this->getItemParent($eSaleMarket['id']), '7011');

		$eSale = $this->receive($eSaleMarket, 1);
		$this->setAccount($this->getItem($eSale, $this->getProduct()), '7588');

		$input = $this->seal($eSaleMarket, $this->getCorrection($eSale, 2));
		$eSaleSetAside = MarketLib::setAsideRefusedFromMarketDevice(SaleLib::getById($eSaleMarket['id']), $input, $this->getAdmin(), new MarketDevice());

		$fw = new \FailWatch();
		$eSaleCreditNote = MarketLib::resumeFromMarket($eSaleSetAside['eMarketDeviceSetAside'], $this->getAdmin());

		$this->assertTrue($fw->ok() and $eSaleCreditNote->exists(), 'l\'avoir mis de côté est repris : '.json_encode($fw->get()));
		$this->assertEquals([['Courgette du décor', -1.0, '7588']], $this->getAccounts($eSaleCreditNote), 'l\'avoir repris garde le compte de la vente');

	}

	/** Une vente sans compte donne un avoir sans compte, et un compte sorti du plan ne bloque pas l'avoir. */
	public function testWithoutAccountOrUnknownAccount(): void {

		$eSale = $this->createSaleWithAccounts(NULL, NULL, NULL);

		$this->assertEquals([
			['Courgette du décor', -3.0, NULL],
			['Panier du décor', -2.0, NULL],
		], $this->getAccounts($this->submit($eSale)), 'aucun compte à reprendre');

		$eSale = $this->createSaleWithAccounts('70799999', '1234', NULL);

		$this->assertEquals([
			['Courgette du décor', -3.0, '70799999'],
			['Panier du décor', -2.0, '1234'],
		], $this->getAccounts($this->submit($eSale)), 'l\'avoir se crée et garde le compte de la vente');

	}

	public function testPostedAccountIsIgnored(): void {

		$eSale = $this->createSaleWithAccounts('7588', NULL, NULL);

		$eSaleCreditNote = $this->submit($eSale, function(array $input): array {

			foreach(array_keys($input['product']) as $position) {
				$input['accountNumber'][$position] = '7011';
			}

			return $input;

		});

		$this->assertEquals([
			['Courgette du décor', -3.0, '7588'],
			['Panier du décor', -2.0, NULL],
		], $this->getAccounts($eSaleCreditNote), 'le compte posté n\'est pas lu');

	}

	/** L'envoi désigne l'article d'une autre vente, puis d'une autre structure, ou change le produit de l'article. */
	public function testForeignItemLendsNothing(): void {

		$eSale = $this->createSaleWithAccounts('7588', NULL, NULL);
		$eItem = $this->getItem($eSale, $this->getProduct());

		$eSaleOther = $this->createSaleWithAccounts('7011', '7022', NULL);

		// Sans `build()` : seul l'identifiant de cet article compte ici, et l'article reste celui de l'autre vente
		$eItemStructure = $this->getItem($this->createSaleWithAccounts('7033', NULL, NULL), $this->getProduct());
		Item::model()->update($eItemStructure, ['structure' => \structure\FixtureLib::F1]);

		foreach([
			'une autre vente' => $this->getItem($eSaleOther, $this->getProduct()),
			'une autre structure' => $eItemStructure,
		] as $case => $eItemForeign) {

			$eSaleCreditNote = $this->submit($eSale, function(array $input) use($eItem, $eItemForeign): array {

				$inputForeign = [];

				foreach($input as $property => $value) {
					$inputForeign[$property] = is_array($value) ? (array_key_exists($eItem['id'], $value) ? [$eItemForeign['id'] => $value[$eItem['id']]] : []) : $value;
				}

				$inputForeign['number'][$eItemForeign['id']] = '1';

				return $inputForeign;

			});

			$this->assertEquals([['Courgette du décor', -1.0, NULL]], $this->getAccounts($eSaleCreditNote), 'l\'article de '.$case.' ne prête pas son compte');

		}

		$eProductOther = $this->createProduct('Panais du décor');

		$eSaleCreditNote = $this->submit($eSale, function(array $input) use($eItem, $eProductOther): array {

			$input['product'] = [$eItem['id'] => $eProductOther['id']];
			$input['number'][$eItem['id']] = '1';

			return $input;

		});

		$this->assertEquals([['Panais du décor', -1.0, NULL]], $this->getAccounts($eSaleCreditNote), 'un autre produit ne prend pas le compte de l\'ancien');

	}

	/** La fiche du produit change après la vente : l'avoir rend ce qui a été vendu, sous son nom et dans son unité. */
	public function testSoldDescription(): void {

		$properties = ['name', 'reference', 'origin', 'additional', 'organic', 'qualities', 'distribution', 'unit'];

		$eSale = $this->createSaleWithAccounts('7588', NULL, NULL);
		$eItem = $this->getItem($eSale, $this->getProduct());

		$sold = $this->readDescription($eItem, $properties);

		\product\Product::model()->update($this->getProduct(), [
			'name' => 'Courgette renommée',
			'reference' => 'RENOMMEE',
			'origin' => 'Ailleurs',
			'additional' => 'Autre calibre',
			'organic' => ($sold['organic'] === \product\Product::YES) ? \product\Product::NO : \product\Product::YES,
			'unit' => $this->getUnitGram500(),
		]);

		$this->assertDiffer($sold['unit'], $this->getUnitGram500()['id'], 'témoin : l\'unité de la fiche n\'est plus celle de la vente');

		$eProductShown = ItemLib::getBySaleForCreditNote($eSale)
			->find(fn(Item $eItemShown) => $eItemShown->is($eItem))
			->first()['product'];

		$this->assertEquals([$sold['name'], $sold['unit'], $sold['additional']], [$eProductShown->getName(withPrincipal: TRUE), $eProductShown['unit']['id'] ?? NULL, $eProductShown['additional']], 'le panneau montre ce qui a été vendu');

		$eSaleCreditNote = $this->submit($eSale);

		$this->assertEquals($sold, $this->readDescription($this->getItem($eSaleCreditNote, $this->getProduct()), $properties), 'l\'article rendu garde la description vendue');

	}

	/** Le réglage de remise de la fiche change après une vente remisée : l'avoir de toute la vente en rend le montant. */
	public function testDiscountOfTheSale(): void {

		foreach([
			'la fiche sort de la remise' => [TRUE, -10.8],
			'la fiche entre dans la remise' => [FALSE, -12.0],
		] as $case => [$discountable, $expected]) {

			\product\Product::model()->update($this->getProduct(), ['discountable' => $discountable]);

			$eSale = $this->createSale(properties: ['discountPercent' => 10]);
			$this->createItem($eSale, $this->getProduct(), number: 3.0, unitPrice: 4.0);
			$eSale = SaleLib::getById($eSale['id']);

			$this->assertEquals(-$expected, $eSale['priceIncludingVat'], 'témoin : le montant de la vente, '.$case);

			\product\Product::model()->update($this->getProduct(), ['discountable' => ($discountable === FALSE)]);

			$eSaleCreditNote = SaleLib::getById($this->submit($eSale)['id']);

			$this->assertEquals($expected, $eSaleCreditNote['priceIncludingVat'], $case.' : l\'avoir rend le montant payé');

		}

	}

	/** Le prix de l'avoir est celui de la vente : le panneau ne porte pas les paliers du produit, que la quantité rendue franchirait. */
	public function testPriceSteps(): void {

		$eSale = $this->createSale();
		$this->createItem($eSale, $this->getProduct(), number: 10.0, unitPrice: 4.0);
		$eSale = SaleLib::getById($eSale['id']);

		$steps = [['from' => 5.0, 'price' => 3.0]];

		\product\Product::model()->update($this->getProduct(), [
			'proPriceSteps' => $steps,
			'privatePriceSteps' => $steps,
		]);

		$line = '[data-product="'.$this->getProduct()['id'].'"]';

		$this->assertTrue($this->openPanel($eSale, 'duplicate')->querySelector($line)->hasAttribute('data-price-steps'), 'témoin : la copie, vente nouvelle, suit les paliers');
		$this->assertFalse($this->openPanel($eSale, 'creditNote')->querySelector($line)->hasAttribute('data-price-steps'), 'l\'avoir ne les suit pas');

	}

	/** Un produit supprimé depuis la vente : l'avoir de toute la vente rend sa ligne, et la copie la garde. */
	public function testDeletedProduct(): void {

		$eSale = $this->createSale();
		$this->createItem($eSale, $this->getProduct(), number: 3.0, unitPrice: 4.0);
		$this->createItem($eSale, $this->createProduct('Radis du décor', []), number: 1.0, unitPrice: 5.0);
		$eSale = SaleLib::getById($eSale['id']);

		$this->assertEquals(17.0, $eSale['priceIncludingVat'], 'témoin : le montant de la vente');

		$this->deleteProduct();

		$eSaleCopy = $this->replayDuplicate($eSale, $this->readPanel($eSale, 'duplicate'));
		$this->assertEquals(17.0, SaleLib::getById($eSaleCopy['id'])['priceIncludingVat'], 'la copie garde les deux lignes');

		$eSaleCreditNote = $this->submit($eSale);
		$this->assertEquals(-17.0, SaleLib::getById($eSaleCreditNote['id'])['priceIncludingVat'], 'l\'avoir rend les deux lignes');
		$this->assertTrue($this->getItem($eSaleCreditNote, $this->getProduct())->notEmpty(), 'la ligne rendue garde son produit');

	}

	/** Hors de la vente qui le porte, un produit supprimé ne se vend plus : ni sur une vente neuve, ni sur l'avoir ou la copie d'une autre. */
	public function testDeletedProductElsewhere(): void {

		$this->createItem($this->createSale(), $this->getProduct(), number: 3.0, unitPrice: 4.0);

		$eSale = $this->createSale();
		$this->createItem($eSale, $this->createProduct('Radis du décor', []), number: 1.0, unitPrice: 5.0);
		$eSale = SaleLib::getById($eSale['id']);

		$this->deleteProduct();

		foreach(['duplicate' => 'doDuplicate', 'creditNote' => 'doCreditNote'] as $panel => $action) {

			$input = $this->readPanel($eSale, $panel);
			$input['product'] = array_map(fn() => (string)$this->getProduct()['id'], $input['product']);

			$this->assertProductRefused($action, $input, $eSale);

		}

		$fw = new \FailWatch();
		ItemLib::buildFromInput($this->createSale(), ['product' => [0 => $this->getProduct()['id']]], TRUE);
		$this->assertTrue($fw->has('Item::product.loaded'), 'une vente neuve le refuse : '.json_encode($fw->get()));

	}

	/** La copie d'un marché prépare un marché à venir, qui ne propose plus un produit supprimé. */
	public function testDeletedProductOfAMarket(): void {

		$eSaleMarket = SaleLib::getById($this->createMarket()['id']);
		$input = $this->readPanel($eSaleMarket, 'duplicate');

		$this->assertEquals([(string)$this->getProduct()['id']], array_values($input['product'] ?? []), 'témoin : le panneau propose le produit du marché');

		$this->deleteProduct();

		$this->assertEquals([], $this->readPanel($eSaleMarket, 'duplicate')['product'] ?? [], 'le panneau ne le propose plus');
		$this->assertProductRefused('doDuplicate', $input, $eSaleMarket);

	}

	private function assertProductRefused(string $action, array $input, Sale $eSale): void {

		$fw = new \FailWatch();
		$thrown = $this->replayPage('selling/sale', $action, 'POST', $this->getAdmin(), $input);

		$this->assertTrue($fw->has('Item::product.loaded'), $action.' refuse le produit supprimé : '.$this->describeThrown($thrown));
		$this->assertTrue($this->getLastFrom($eSale)->empty(), $action.' n\'écrit aucune vente');

	}

	/** Le produit du décor passe en « Supprimé », les ventes qui le portent le retenant en base. */
	private function deleteProduct(): void {

		\product\ProductLib::delete(\product\ProductLib::getById($this->getProduct()['id']));

		$this->assertEquals(\product\Product::DELETED, \product\Product::model()->whereId($this->getProduct()['id'])->getValue('status'), 'témoin : le produit est supprimé');

	}

	private function replayDuplicate(Sale $eSale, array $input): Sale {

		$thrown = $this->replayPage('selling/sale', 'doDuplicate', 'POST', $this->getAdmin(), $input);
		$this->assertTrue($thrown instanceof \RedirectAction, $this->describeThrown($thrown));

		return $this->getLastFrom($eSale);

	}

	/** « Rembourser » construit son avoir par la même méthode, sous `refund` : arrêté avant l'écriture, qui demande un paiement Stripe. */
	public function testRefund(): void {

		$eSale = $this->createSaleWithAccounts('7588', '467', NULL);

		$fw = new \FailWatch();
		$cItem = SaleLib::buildCreditNote($eSale, $this->readPanel($eSale, 'creditNote'), refund: TRUE)['cItemCreate'];

		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		$accounts = $cItem->getColumn('accountNumber');
		sort($accounts);

		$this->assertEquals(['467', '7588'], array_values($accounts), 'l\'avoir remboursé garde les comptes');

	}

	/** La copie est une vente nouvelle, hors de cette règle. */
	public function testDuplicate(): void {

		$eSale = $this->createSaleWithAccounts('7588', '467', '6241');

		$input = $this->readPanel($eSale, 'duplicate');
		$thrown = $this->replayPage('selling/sale', 'doDuplicate', 'POST', $this->getAdmin(), $input);
		$this->assertTrue($thrown instanceof \RedirectAction, $this->describeThrown($thrown));

		$this->assertEquals([
			['Courgette du décor', 3.0, NULL],
			['Frais de livraison', 1.0, NULL],
			['Panier du décor', 2.0, NULL],
		], $this->getAccounts($this->getLastFrom($eSale)), 'la copie ne reprend aucun compte');

	}

	/** Trois unités d'un produit, deux d'un article sans produit, et une livraison quand `$accountShipping` en demande une. */
	private function createSaleWithAccounts(?string $accountProduct, ?string $accountFree, ?string $accountShipping): Sale {

		$eSale = $this->createSale(properties: ($accountShipping === NULL) ? [] : ['shipping' => 5.0, 'shippingVatRate' => NULL]);

		$this->createItem($eSale, $this->getProduct(), number: 3.0, unitPrice: 4.0);
		$this->createItem($eSale, number: 2.0, unitPrice: 10.0);

		$this->setAccount($this->getItem($eSale, $this->getProduct()), $accountProduct);
		$this->setAccount($this->getItem($eSale, new \product\Product()), $accountFree);

		if($accountShipping !== NULL) {
			$this->setAccount($this->getItem($eSale, \product\ProductLib::getShippingByStructure($this->eStructure)), $accountShipping);
		}

		return SaleLib::getById($eSale['id']);

	}

	// Sans build(), qui refuse un compte hors des classes admises et n'en pose pas sur la vente d'une structure sans
	// comptabilité : le cas veut le compte tel qu'une vente ancienne le porte
	private function setAccount(Item $eItem, ?string $accountNumber): void {
		Item::model()->update($eItem, ['accountNumber' => $accountNumber]);
	}

	private function getItem(Sale $eSale, \product\Product $eProduct): Item {

		$eItem = Item::model()
			->select(['id'])
			->whereSale($eSale)
			->whereProduct($eProduct->empty() ? NULL : $eProduct)
			->get();

		$this->assertTrue($eItem->notEmpty(), 'témoin : l\'article du décor');

		return $eItem;

	}

	/** Les articles relus en base, par nom : nom, quantité, compte. */
	private function getAccounts(Sale $eSale): array {

		$accounts = [];

		foreach(Item::model()
			->select(['name', 'number', 'accountNumber'])
			->whereSale($eSale)
			->getCollection() as $eItem) {
			$accounts[] = [$eItem['name'], (float)$eItem['number'], $eItem['accountNumber']];
		}

		sort($accounts);

		return $accounts;

	}

	private function readDescription(Item $eItem, array $properties): array {

		$eItem = Item::model()
			->select($properties)
			->whereId($eItem)
			->get();

		$description = $eItem->extracts($properties);
		$description['unit'] = $eItem['unit']['id'] ?? NULL;
		$description['qualities'] = $eItem['qualities']->get();

		return $description;

	}

	private function getLastFrom(Sale $eSale): Sale {

		return Sale::model()
			->select(['id'])
			->whereDuplicateOf($eSale)
			->sort(['id' => SORT_DESC])
			->get();

	}

	/** Ouvre le panneau de l'avoir, l'envoie après `$change`, et rend l'avoir créé. */
	private function submit(Sale $eSale, ?\Closure $change = NULL): Sale {

		$input = $this->readPanel($eSale, 'creditNote');

		if($change !== NULL) {
			$input = $change($input);
		}

		$thrown = $this->replayPage('selling/sale', 'doCreditNote', 'POST', $this->getAdmin(), $input);

		if($this->assertTrue($thrown instanceof \RedirectAction, 'l\'avoir est accepté : '.$this->describeThrown($thrown)) === FALSE) {
			return new Sale();
		}

		return $this->getLastFrom($eSale);

	}

	/** Les champs du panneau `$name` de la vente, dans leur forme de `$_POST`. */
	private function readPanel(Sale $eSale, string $name): array {

		$document = $this->openPanel($eSale, $name);

		$fields = [];

		foreach($document->querySelectorAll('form[data-ajax-form] :is(input, select, textarea)[name]:not([disabled])') as $node) {

			if(in_array($node->getAttribute('type'), ['checkbox', 'radio'], TRUE) and $node->hasAttribute('checked') === FALSE) {
				continue;
			}

			$value = match($node->localName) {
				'select' => ($node->querySelector('option[selected]') ?? $node->querySelector('option'))?->getAttribute('value') ?? '',
				'textarea' => $node->textContent,
				default => $node->getAttribute('value') ?? '',
			};

			$fields[] = urlencode($node->getAttribute('name')).'='.urlencode($value);

		}

		parse_str(implode('&', $fields), $input);

		return $input;

	}

	private function openPanel(Sale $eSale, string $name): \Dom\HTMLDocument {

		$thrown = $this->replayPage('selling/sale', $name, 'GET', $this->getAdmin(), ['id' => (string)$eSale['id']]);

		if(($thrown instanceof \ViewAction) === FALSE) {
			throw new \Exception($name.' ne s\'ouvre pas, '.$this->describeThrown($thrown));
		}

		$view = $this->getView('selling/sale', $name);
		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);
		$panel = new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown), $template);

		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$panel->dialogOpen.$panel->body.$panel->footer.$panel->dialogClose.'</body>', LIBXML_NOERROR);

	}

}
?>
