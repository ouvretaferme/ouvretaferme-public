<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Un article saisi sans produit du catalogue se reprend dans un avoir et dans une copie comme un autre article.
 *
 * Constaté le 2026-12-23 : la case de cet article partait sans valeur, le navigateur envoyait « on », et le serveur
 * refusait l'envoi avec « Ce produit n'est plus disponible » (`Item::product.check`).
 *
 * Chaque cas ouvre le panneau par sa route, lit ses champs comme le navigateur les envoie, une case sans attribut
 * `value` vaut « on », et les poste à l'adresse du formulaire :
 * - l'avoir d'une vente qui n'a qu'un article sans produit ;
 * - l'avoir d'une vente qui a aussi un article du catalogue, les deux cochés puis le premier décoché ;
 * - l'avoir ouvert par le lien de la facture ;
 * - l'avoir d'une vente de caisse ;
 * - la copie d'une vente et celle d'un marché, puis celle d'une vente hors TVA une fois la structure redevable.
 *
 * Non joué : « Rembourser », dont l'ouverture lit Stripe et dont le panneau rend le même champ (`itemsList`).
 *
 * Lancement : dev/test package=selling file=ItemWithoutProduct
 */
class ItemWithoutProductTest extends MarketDeviceFixtureTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F2;

	const NAME = 'Panier du décor';

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	public function testCreditNoteOfSale(): void {

		$eSale = $this->createSale();
		$this->createItem($eSale, number: 2.0, unitPrice: 10.0);

		$eSaleCreditNote = $this->submit('creditNote', $eSale['id']);

		$this->assertEquals([[NULL, self::NAME, -2.0, -20.0]], $this->getItems($eSaleCreditNote), 'l\'avoir reprend l\'article sans produit');

	}

	public function testCreditNoteOfSaleWithProduct(): void {

		$eSale = $this->createSaleMixed();
		$eProduct = $this->getProduct();

		$eSaleCreditNote = $this->submit('creditNote', $eSale['id']);

		$this->assertEquals([
			[NULL, self::NAME, -2.0, -20.0],
			[$eProduct['id'], $eProduct['name'], -3.0, -12.0],
		], $this->getItems($eSaleCreditNote), 'l\'avoir reprend les deux articles, chacun avec son produit ou sans');

	}

	public function testCreditNoteWithoutUncheckedItem(): void {

		$eSale = $this->createSaleMixed();
		$eProduct = $this->getProduct();

		$eSaleCreditNote = $this->submit('creditNote', $eSale['id'], unchecked: $this->getItemByName($eSale, self::NAME));

		$this->assertEquals([[$eProduct['id'], $eProduct['name'], -3.0, -12.0]], $this->getItems($eSaleCreditNote), 'l\'article décoché n\'est pas dans l\'avoir');

	}

	public function testCreditNoteFromInvoice(): void {

		$eSale = $this->createSale();
		$this->createItem($eSale, number: 2.0, unitPrice: 10.0);

		$eInvoice = $this->createInvoice(SaleLib::getById($eSale['id']));

		$document = $this->open('selling/invoice', '/facture/{id}', $eInvoice['id'], fn(\stdClass $data) => new InvoiceUi()->getActions($data->e));
		$links = $document->querySelectorAll('a[href^="/selling/sale:creditNote?id="]');

		if($this->assertEquals(1, $links->length, 'la facture propose l\'avoir de sa vente') === FALSE) {
			return;
		}

		parse_str(parse_url($links->item(0)->getAttribute('href'), PHP_URL_QUERY), $query);

		$eSaleCreditNote = $this->submit('creditNote', (int)$query['id']);

		$this->assertEquals([[NULL, self::NAME, -2.0, -20.0]], $this->getItems($eSaleCreditNote), 'l\'avoir de la vente facturée reprend l\'article sans produit');
		$this->assertEquals($eSale['id'], (int)$query['id'], 'le lien vise la vente de la facture');

	}

	public function testCreditNoteOfMarketSale(): void {

		$eSaleMarket = $this->createMarketMixed();

		$open = $this->callApi('PATCH', 'market/{id}/open', get: ['id' => $eSaleMarket['id']]);
		$this->assertEquals(200, $open['status'], json_encode($open['body']));

		$eSale = MarketLib::createFromMarket(SaleLib::getById($eSaleMarket['id']));

		$create = $this->callApi('POST', 'marketSaleItem', body: [
			'sale' => $eSale['id'],
			'parent' => $this->getItemByName($eSaleMarket, self::NAME)['id'],
			'locked' => Item::PRICE,
			'number' => 2.0,
			'unitPrice' => 10.0,
			'unitPriceInitial' => NULL,
			'price' => NULL,
			'packaging' => NULL
		]);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));

		\payment\PaymentMarketLib::fillMethod(SaleLib::getById($eSale['id']), \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::CASH));
		MarketLib::doPaidMarketSale(SaleLib::getById($eSale['id']));

		$eSaleCreditNote = $this->submit('creditNote', $eSale['id']);

		$this->assertEquals([[NULL, self::NAME, -2.0, -20.0]], $this->getItems($eSaleCreditNote), 'l\'avoir de caisse reprend l\'article sans produit');

	}

	public function testDuplicateOfSale(): void {

		$eSale = $this->createSaleMixed();
		$eProduct = $this->getProduct();

		$eSaleNew = $this->submit('duplicate', $eSale['id']);

		$this->assertEquals([
			[NULL, self::NAME, 2.0, 20.0],
			[$eProduct['id'], $eProduct['name'], 3.0, 12.0],
		], $this->getItems($eSaleNew), 'la copie reprend les deux articles');

	}

	public function testDuplicateOfMarket(): void {

		$eSaleMarket = $this->createMarketMixed();

		$eSaleNew = $this->submit('duplicate', $eSaleMarket['id']);

		$this->assertEquals(
			[NULL, $this->getProduct()['id']],
			array_column($this->getItems($eSaleNew), 0),
			'la copie du marché propose l\'article sans produit et celui du catalogue'
		);

	}

	/** La structure devenue redevable de la TVA depuis la vente : le taux de la ligne est celui d'une ligne neuve. */
	public function testDuplicateOfSaleOnceLiable(): void {

		$this->setHasVat(FALSE);

		$eSale = $this->createSale($this->getCustomerPro(), ['taxes' => Sale::EXCLUDING]);
		$this->createItem($eSale, number: 2.0, unitPrice: 50.0);

		$this->assertEquals([FALSE, 0.0, 100.0], $this->getVatApplied($eSale), 'prémisse : la vente d\'origine est hors TVA');

		$this->setHasVat(TRUE);

		Configuration::model()
			->whereStructure($this->eStructure)
			->update(['defaultVat' => $this->getVat(20.0)]);

		ConfigurationLib::forget($this->eStructure);

		$this->assertEquals([TRUE, 20.0, 120.0], $this->getVatApplied($this->submit('duplicate', $eSale['id'])), 'la copie la porte');

	}

	// Sans build() : le test pose la situation de la structure, dont il éprouve la lecture, pas sa saisie
	private function setHasVat(bool $hasVat): void {

		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/** Relus en base : la TVA appliquée ou non, son montant et le total. */
	private function getVatApplied(Sale $eSale): array {

		$eSale = SaleLib::getById($eSale['id']);

		return [$eSale['hasVat'], $eSale['vat'], $eSale['priceIncludingVat']];

	}

	private function createSaleMixed(): Sale {

		$eSale = $this->createSale();
		$this->createItem($eSale, number: 2.0, unitPrice: 10.0);
		$this->createItem($eSale, $this->getProduct(), number: 3.0, unitPrice: 4.0);

		return SaleLib::getById($eSale['id']);

	}

	private function createMarketMixed(): Sale {

		$eSaleMarket = $this->createMarket();
		$this->createItem($eSaleMarket, unitPrice: 10.0);

		return SaleLib::getById($eSaleMarket['id']);

	}

	/** `InvoiceLib::generate()` valide sa propre transaction : la facture s'arrête à `create()`, qui la rattache à la vente. */
	private function createInvoice(Sale $eSale): Invoice {

		$eInvoice = InvoiceLib::getNew($this->eStructure, Invoice::FINAL);

		$eInvoice->merge([
			'customer' => $eSale['customer'],
			'status' => Invoice::CONFIRMED,
			'cSale' => new \Collection([$eSale]),
			'sales' => [$eSale['id']],
			'date' => $eSale['deliveredAt'],
		]);

		InvoiceLib::create($eInvoice);

		return $eInvoice;

	}

	private function getItemByName(Sale $eSale, string $name): Item {

		return Item::model()
			->select(['id'])
			->whereSale($eSale)
			->whereName($name)
			->get();

	}

	/** Les articles relus en base, celui sans produit d'abord : produit, nom, quantité, montant. */
	private function getItems(Sale $eSale): array {

		$items = [];

		foreach(Item::model()
			->select(['product', 'name', 'number', 'price'])
			->whereSale($eSale)
			->sort(['product' => SORT_ASC])
			->getCollection() as $eItem) {

			$items[] = [
				$eItem['product']->empty() ? NULL : $eItem['product']['id'],
				$eItem['name'],
				($eItem['number'] === NULL) ? NULL : (float)$eItem['number'],
				($eItem['price'] === NULL) ? NULL : (float)$eItem['price'],
			];

		}

		return $items;

	}

	/** Joue la page et rend ce que `$render` tire de ses données, la structure de la page ouverte comme pendant sa vue. */
	private function open(string $request, string $name, int $id, \Closure $render): \Dom\HTMLDocument {

		$thrown = $this->replayPage($request, $name, 'GET', $this->getAdmin(), ['id' => (string)$id]);

		if(($thrown instanceof \ViewAction) === FALSE) {
			throw new \Exception($name.' ne s\'ouvre pas, '.$this->describeThrown($thrown));
		}

		$html = $render(new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown));

		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html.'</body>', LIBXML_NOERROR);

	}

	/** Ouvre le panneau de la vente, le poste tel quel, `$unchecked` décoché, et rend la vente créée. */
	private function submit(string $name, int $id, Item $unchecked = new Item()): Sale {

		$document = $this->open('selling/sale', $name, $id, function(\stdClass $data) use($name): string {

			$view = $this->getView('selling/sale', $name);
			$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);
			$panel = new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);

			return $panel->dialogOpen.$panel->body.$panel->footer.$panel->dialogClose;

		});

		if($unchecked->notEmpty()) {
			$document->querySelector('input[name="product['.$unchecked['id'].']"]')->removeAttribute('checked');
		}

		$form = $document->querySelector('form[data-ajax-form]');
		[$request, $action] = explode(':', ltrim($form->getAttribute('data-ajax-form'), '/'));

		$thrown = $this->replayPage($request, $action, 'POST', $this->getAdmin(), $this->readForm($form));

		if($this->assertTrue($thrown instanceof \RedirectAction, 'l\'envoi du panneau est accepté : '.$this->describeThrown($thrown)) === FALSE) {
			return new Sale();
		}

		$eSaleNew = Sale::model()
			->select('id')
			->whereDuplicateOf($id)
			->sort(['id' => SORT_DESC])
			->get();

		return SaleLib::getById($eSaleNew['id']);

	}

	/** Les champs que le navigateur envoie, dans leur forme de `$_POST`. */
	private function readForm(\Dom\Element $form): array {

		$fields = [];

		foreach($form->querySelectorAll('input[name], select[name], textarea[name]') as $node) {

			if($node->hasAttribute('disabled')) {
				continue;
			}

			$isChoice = in_array($node->getAttribute('type'), ['checkbox', 'radio'], TRUE);

			if($isChoice and $node->hasAttribute('checked') === FALSE) {
				continue;
			}

			$value = match($node->localName) {
				'select' => ($node->querySelector('option[selected]') ?? $node->querySelector('option'))?->getAttribute('value') ?? '',
				'textarea' => $node->textContent,
				default => $node->getAttribute('value') ?? ($isChoice ? 'on' : '')
			};

			$fields[] = urlencode($node->getAttribute('name')).'='.urlencode($value);

		}

		parse_str(implode('&', $fields), $input);

		return $input;

	}

}
?>
