<?php
namespace selling;

/**
 * Test bout-en-bout des API publiques des paniers : la composition
 * (commercialisation/selling/api/Composition_0_1beta.a.php) et ses ingrédients
 * (api/CompositionItem_0_1beta.a.php).
 *
 * Le fichier empruntait à la copie de production le panier sur lequel il travaille (le premier
 * produit COMPOSITION actif par identifiant), le produit qu'il y met (le premier venu, sans même un
 * tri), la composition qu'il relit et le client de sa dernière vente. La structure de référence n'en
 * porte que deux, de paniers : le jour où l'une est désactivée ou où la première par identifiant
 * change de tarification, la moitié du fichier tombe sans que rien n'ait bougé dans l'API. Il pose
 * désormais son panier, son produit et ses compositions sur le décor du catalogue
 * (`\catalog\CatalogFixtureTest`), dans la transaction de la méthode.
 *
 * Les listes se demandent par `ids`, sur les ventes que le cas a posées : ce qu'elles rendent et ce
 * qu'elles écartent se lit sans dépendre des compositions que la structure porte déjà.
 *
 * Lancement : dev/test package=selling file=CompositionApi
 */
class CompositionApiTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	/**
	 * Le panier du cas : destiné aux particuliers, donc les prix saisis dans ses compositions sont TTC.
	 *
	 * Un produit COMPOSITION ne se rattache à aucune espèce ni à aucune unité : ce n'est pas une
	 * denrée, c'est le contenant que les compositions remplissent.
	 */
	protected function getProductComposition(): \product\Product {
		return $this->once('productComposition', fn() => $this->createProductComposition('Panier du décor'));
	}

	private function createProductComposition(string $name, array $properties = []): \product\Product {

		return $this->createProduct($name, $properties + [
			'profile' => \product\Product::COMPOSITION,
			'plant' => NULL,
			'unit' => NULL,
			'private' => TRUE,
			'privatePrice' => 12.0,
			'pro' => FALSE,
			'proPrice' => NULL,
		]);

	}

	/**
	 * Une date libre pour une nouvelle composition du panier : deux compositions d'un même panier ne
	 * peuvent pas commencer le même jour, et le cas en pose lui-même plusieurs.
	 */
	protected function getFreeDate(\product\Product $eProduct, int $offset = 0): string {

		$eSale = Sale::model()
			->select(['deliveredAt'])
			->whereCompositionOf($eProduct)
			->sort(['deliveredAt' => SORT_DESC])
			->get();

		$last = $eSale->empty() ? \Clock::date() : max($eSale['deliveredAt'], \Clock::date());

		return date('Y-m-d', strtotime($last.' + '.(7 + $offset).' days'));

	}

	/**
	 * La composition courante du panier du cas, posée puis relue telle que l'API la rend.
	 *
	 * Elle se pose par l'API et non par le Lib : c'est `CompositionLib` qui dérive le profil, le
	 * statut de préparation et la fin de la composition précédente, et un panier construit à la main
	 * n'aurait aucune de ces valeurs.
	 */
	protected function getComposition(): Sale {

		return $this->once('composition', function() {

			$create = $this->createComposition();

			$this->assertEquals(201, $create['status'], 'la composition du décor est créée');

			return Sale::model()
				->select(['id', 'compositionOf', 'deliveredAt', 'compositionEndAt'])
				->whereId($create['body']['id'])
				->get();

		});

	}

	/** Le corps d'un ingrédient, tel que productsList l'attend : toutes les propriétés construites. */
	private function getItem(array $override = []): array {

		return $override + [
			'product' => $this->getProduct()['id'],
			'nature' => Item::GOOD,
			'organic' => Item::NO,
			'qualities' => [],
			'name' => NULL,
			'packaging' => NULL,
			'locked' => Item::PRICE,
			'unit' => NULL,
			'unitPrice' => 2.0,
			'unitPriceInitial' => NULL,
			'number' => 3,
			'price' => NULL,
			'vatRate' => 5.5
		];

	}

	/** Une composition neuve, dans le futur : aucune vente livrée n'en dépend encore. */
	private function createComposition(array $override = []): array {

		$eProduct = $this->getProductComposition();

		return $this->callApi('POST', 'composition', body: $override + [
			'product' => $eProduct['id'],
			'deliveredAt' => $this->getFreeDate($eProduct),
			'productsList' => [$this->getItem()]
		]);

	}

	/**
	 * Une composition de la seconde structure du décor.
	 *
	 * Sans l'API : elle n'écrit que dans la structure de sa clé. Une composition construite à la main suffit, le cas
	 * éprouvant qu'on ne l'atteint pas, jamais ce qu'elle contient.
	 */
	private function createCompositionForeign(): Sale {

		$eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F2);

		return $this->createMarket([
			'structure' => $eStructure,
			'profile' => Sale::COMPOSITION,
			'compositionOf' => $this->createProductComposition('Panier étranger', ['structure' => $eStructure]),
		]);

	}

	/** `compositionList` rend ces compositions, dans l'ordre de leur identifiant, et leur nombre. */
	private function assertList(array $expected, array $get, string $message): void {

		$response = $this->callApi('GET', 'compositionList', get: $get);

		$this->assertEquals([200, count($expected), $expected], [$response['status'], $response['body']['count'] ?? NULL, array_column($response['body']['list'] ?? [], 'id')], $message);

	}

	/** Une vente n'est pas une composition, et celles d'une autre structure ne se listent pas. */
	public function testList(): void {

		$eComposition = $this->getComposition();
		$eCompositionForeign = $this->createCompositionForeign();

		$this->assertEquals([\structure\FixtureLib::F2, Sale::COMPOSITION], [$eCompositionForeign['structure']['id'], $eCompositionForeign['profile']], 'la composition étrangère est bien une composition');

		$this->assertList(
			[$eComposition['id']],
			['ids' => [$eComposition['id'], $this->createSale()['id'], $this->createMarket()['id'], $eCompositionForeign['id']]],
			'la composition de la structure, sans la vente, le marché ni la composition étrangère'
		);

	}

	/** Les compositions se lisent panier par panier : c'est l'usage, la structure en suit plusieurs. */
	public function testListByProduct(): void {

		$eComposition = $this->getComposition();

		$eProductOther = $this->createProductComposition('Second panier du décor');
		$createOther = $this->createComposition(['product' => $eProductOther['id']]);

		$this->assertEquals(201, $createOther['status'], 'le second panier a sa composition');

		$ids = [$eComposition['id'], $createOther['body']['id']];

		$this->assertList($ids, ['ids' => $ids], 'sans filtre, les compositions des deux paniers');
		$this->assertList([$eComposition['id']], ['ids' => $ids, 'product' => $this->getProductComposition()['id']], 'celle du panier demandé');
		$this->assertList([$createOther['body']['id']], ['ids' => $ids, 'product' => $eProductOther['id']], 'celle de l\'autre panier');

	}

	/** Les deux bornes de date se comprennent elles-mêmes. */
	public function testListByDate(): void {

		$first = $this->createComposition()['body'];
		$second = $this->createComposition()['body'];

		$ids = [$first['id'], $second['id']];

		$this->assertTrue($first['deliveredAt'] < $second['deliveredAt'], 'deux compositions qui se suivent');

		$this->assertList([$second['id']], ['ids' => $ids, 'deliveredAtFrom' => $second['deliveredAt']], 'à partir de la seconde, comprise');
		$this->assertList([$first['id']], ['ids' => $ids, 'deliveredAtTo' => $first['deliveredAt']], 'jusqu\'à la première, comprise');

	}

	/** Les ingrédients alourdiraient la liste sans servir : ils ne sortent que sur composition/{id}. */
	public function testListHasNoItems(): void {

		$response = $this->callApi('GET', 'compositionList', get: ['ids' => [$this->getComposition()['id']]]);

		$this->assertEquals(1, count($response['body']['list']), 'la composition posée est listée');
		$this->assertEquals(1, $response['body']['list'][0]['itemsCount'] ?? NULL, 'elle dit le nombre de ses ingrédients');
		$this->assertFalse(array_key_exists('items', $response['body']['list'][0]), 'sans les rendre');

	}

	public function testRead(): void {

		$eSale = $this->getComposition();

		$response = $this->callApi('GET', 'composition/{id}', get: ['id' => $eSale['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals($eSale['id'], $response['body']['id'] ?? NULL);
		$this->assertEquals($this->getProductComposition()['id'], $response['body']['product'] ?? NULL);
		$this->assertEquals($eSale['deliveredAt'], $response['body']['deliveredAt'] ?? NULL);
		$this->assertEquals(['endAt' => NULL], array_intersect_key($response['body'], ['endAt' => TRUE]), 'la dernière composition n\'a pas de fin, et le dit');

		// Une composition n'est pas une vente : rien de ce qui fait une vente ne la décrit
		$this->assertFalse(array_key_exists('customer', $response['body']));
		$this->assertFalse(array_key_exists('discountPercent', $response['body']));
		$this->assertFalse(array_key_exists('payments', $response['body']));
		$this->assertFalse(array_key_exists('preparationStatus', $response['body']));

	}

	public function testReadEmbedsItems(): void {

		$eSale = $this->getComposition();

		$response = $this->callApi('GET', 'composition/{id}', get: ['id' => $eSale['id']]);

		$this->assertEquals(1, count($response['body']['items'] ?? []), 'l\'ingrédient posé');
		$this->assertEquals(1, $response['body']['itemsCount'] ?? NULL);

		$ingredient = $response['body']['items'][0];

		$this->assertEquals([$this->getProduct()['name'], 3.0, 2.0], [$ingredient['name'] ?? NULL, $ingredient['number'] ?? NULL, $ingredient['unitPrice'] ?? NULL], 'son produit, sa quantité et son prix');
		// Un ingrédient de panier n'est ni facturé ni suivi : il n'a ni compte ni avancement
		$this->assertFalse(array_key_exists('accountNumber', $ingredient));
		$this->assertFalse(array_key_exists('status', $ingredient));

	}

	/** Une vente ordinaire ne se lit pas par la ressource des paniers, ni l'inverse. */
	public function testReadRejectsSale(): void {

		$eSale = $this->createSale();

		$this->assertEquals(404, $this->callApi('GET', 'composition/{id}', get: ['id' => $eSale['id']])['status']);
		$this->assertEquals(404, $this->callApi('GET', 'sale/{id}', get: ['id' => $this->getComposition()['id']])['status']);

	}

	/** La composition d'une autre structure ne se lit, ne se modifie, ne se remplit ni ne se supprime. */
	public function testForeignCompositionIsNotFound(): void {

		$eSale = $this->createCompositionForeign();
		$get = ['id' => $eSale['id']];

		$this->assertEquals(404, $this->callApi('GET', 'composition/{id}', get: $get)['status'], 'lecture');
		$this->assertEquals(404, $this->callApi('GET', 'composition/{id}/itemsList', get: $get)['status'], 'ingrédients');
		$this->assertEquals(404, $this->callApi('PUT', 'composition/{id}', ['properties' => ['deliveredAt'], 'deliveredAt' => $this->getFreeDate($eSale['compositionOf'])], get: $get)['status'], 'modification');
		$this->assertEquals(404, $this->callApi('PATCH', 'composition/{id}/addProducts', ['productsList' => [$this->getItem()]], get: $get)['status'], 'ajout');
		$this->assertEquals(404, $this->callApi('DELETE', 'composition/{id}', get: $get)['status'], 'suppression');

		$this->assertEquals([$eSale['deliveredAt'], 0], [$this->readDate($eSale['id']), Item::model()->whereSale($eSale)->count()], 'elle garde sa date et son contenu vide');

	}

	private function readDate(int $id): ?string {
		return Sale::model()->whereId($id)->getValue('deliveredAt');
	}

	private function readEnd(int $id): ?string {
		return Sale::model()->whereId($id)->getValue('compositionEndAt');
	}

	private function countCompositions(): int {
		return Sale::model()->whereCompositionOf($this->getProductComposition())->count();
	}

	public function testItemsList(): void {

		$eSale = $this->getComposition();

		// Un second panier, dont l'ingrédient ne doit pas sortir avec celui du premier
		$this->assertEquals(201, $this->createComposition()['status']);

		$response = $this->callApi('GET', 'composition/{id}/itemsList', get: ['id' => $eSale['id'], 'limit' => 50]);

		$this->assertEquals([200, 1], [$response['status'], $response['body']['count'] ?? NULL]);
		$this->assertEquals([Item::model()->whereSale($eSale)->getValue('id')], array_column($response['body']['list'], 'id'), 'le seul ingrédient de la composition');

	}

	/**
	 * Une composition se crée avec son contenu, comme une vente avec ses lignes. Le client ne se
	 * fournit pas : le type et la TVA se dérivent du panier lui-même.
	 */
	public function testCreate(): void {

		$eProduct = $this->getProductComposition();
		$deliveredAt = $this->getFreeDate($eProduct);

		$create = $this->createComposition();

		$this->assertEquals(201, $create['status']);
		$this->assertEquals($eProduct['id'], $create['body']['product'] ?? NULL);
		$this->assertEquals($deliveredAt, $create['body']['deliveredAt'] ?? NULL);
		$this->assertEquals(1, $create['body']['itemsCount'] ?? NULL);
		// Le panier du décor est destiné aux particuliers : les prix saisis sont TTC
		$this->assertEquals(6.0, $create['body']['priceIncludingVat'] ?? NULL);
		$this->assertEquals(['private', 'including', TRUE], [$create['body']['type'] ?? NULL, $create['body']['taxes'] ?? NULL, $create['body']['hasVat'] ?? NULL], 'panier des particuliers : TTC');

		$eSale = Sale::model()
			->select(['profile', 'preparationStatus', 'compositionOf', 'compositionEndAt'])
			->whereId($create['body']['id'])
			->get();

		$this->assertEquals(Sale::COMPOSITION, $eSale['profile']);
		$this->assertEquals(Sale::COMPOSITION, $eSale['preparationStatus']);
		// La dernière composition d'un panier n'a pas de fin
		$this->assertEquals(NULL, $eSale['compositionEndAt']);

	}

	/**
	 * Le corps que la référence publie est accepté, le produit et la date de l'exemple remplacés, et l'appel est refusé sans
	 * l'un quelconque de ses champs. Il publiait ceux d'une vente et d'un marché, sans `product`.
	 */
	public function testCreateAcceptsThePublishedBody(): void {

		$published = \dev\ApiUi::getRoutes()['POST composition']['body'];

		$this->assertEquals(array_keys($published['properties']), $published['required']);

		$eProduct = $this->getProductComposition();
		$item = ['product' => $this->getProduct()['id'], 'unit' => NULL] + $published['properties']['productsList']['example'][0];
		$body = ['product' => $eProduct['id'], 'deliveredAt' => $this->getFreeDate($eProduct), 'productsList' => [$item]];

		foreach($published['required'] as $property) {

			$response = $this->callApi('POST', 'composition', body: array_diff_key($body, [$property => TRUE]));

			$this->assertEquals([400, TRUE], [$response['status'], str_contains($response['body'][0]['code'] ?? '', $property)], $property.' absent : '.json_encode($response['body']));

		}

		$create = $this->callApi('POST', 'composition', body: $body);

		$this->assertEquals([201, 1], [$create['status'], $create['body']['itemsCount'] ?? NULL], json_encode($create['body']));

	}

	/** Une clé d'une vente que le corps publié ne porte pas est refusée, que la lecture la rende ou non. */
	public function testCreateRefusesTheOtherKeys(): void {

		$read = $this->createComposition()['body'];
		$published = array_keys(\dev\ApiUi::getRoutes()['POST composition']['body']['properties']);
		$count = $this->countCompositions();

		$body = [
			'product' => $this->getProductComposition()['id'],
			'deliveredAt' => $this->getFreeDate($this->getProductComposition()),
			'productsList' => [$this->getItem()]
		];

		$readOnly = array_diff_key($read, array_flip($published));

		$this->assertTrue(array_key_exists('id', $readOnly), 'la composition relue porte son identifiant');
		$this->assertTrue(array_key_exists('comment', $readOnly), 'et son commentaire, qui ne s\'écrit qu\'à la modification');

		foreach(['comment' => 'Panier du décor'] + $readOnly as $property => $value) {

			$response = $this->callApi('POST', 'composition', body: $body + [$property => $value]);

			$this->assertEquals([400, ['property_not_written']], [$response['status'], array_column($response['body'], 'code')], $property.' : '.json_encode($response['body']));

		}

		$this->assertEquals($count, $this->countCompositions(), 'aucune composition créée par un envoi refusé');

		$create = $this->callApi('POST', 'composition', body: $body);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));

	}

	/** Un panier vendu aux seuls professionnels se compose en HT, et un client posté n'y change rien. */
	public function testCreateForAProfessionalBasket(): void {

		$eProduct = $this->createProductComposition('Panier des professionnels', ['private' => FALSE, 'privatePrice' => NULL, 'pro' => TRUE, 'proPrice' => 10.0]);

		$create = $this->createComposition(['product' => $eProduct['id'], 'customer' => $this->getCustomer()['id']]);

		$this->assertEquals(201, $create['status']);
		$this->assertEquals(['pro', 'excluding', TRUE, 6.0], [$create['body']['type'] ?? NULL, $create['body']['taxes'] ?? NULL, $create['body']['hasVat'] ?? NULL, $create['body']['priceExcludingVat'] ?? NULL], 'type, prix et TVA du panier');

	}

	/** Créer une composition referme la précédente la veille : les périodes ne se chevauchent pas. */
	public function testCreateClosesPreviousComposition(): void {

		$eProduct = $this->getProductComposition();

		// La composition que la seconde viendra refermer : c'est celle du décor, la seule ouverte.
		$this->getComposition();

		$ePrevious = Sale::model()
			->select(['id', 'deliveredAt'])
			->whereCompositionOf($eProduct)
			->whereCompositionEndAt(NULL)
			->get();

		$this->assertTrue($ePrevious->notEmpty(), 'la composition posée est ouverte tant qu\'aucune autre ne la suit');

		$deliveredAt = $this->getFreeDate($eProduct);

		$this->assertEquals(201, $this->createComposition()['status']);

		$response = $this->callApi('GET', 'composition/{id}', get: ['id' => $ePrevious['id']]);

		$this->assertEquals(
			date('Y-m-d', strtotime($deliveredAt.' - 1 day')),
			$response['body']['endAt'] ?? NULL
		);

	}

	/** Deux compositions d'un même panier ne peuvent pas commencer le même jour. */
	public function testCreateRejectsDuplicateDate(): void {

		$eSale = $this->getComposition();

		$response = $this->callApi('POST', 'composition', body: [
			'product' => $eSale['compositionOf']['id'],
			'deliveredAt' => $eSale['deliveredAt'],
			'productsList' => [$this->getItem()]
		]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('Sale::deliveredAt.composition', $response['body'][0]['code'] ?? NULL);
		$this->assertEquals(1, $this->countCompositions(), 'la composition refusée n\'est pas écrite');

	}

	/**
	 * Le passé ne se réécrit pas indéfiniment : au-delà de trente jours, les ventes livrées sous cette
	 * composition sont considérées comme acquises (SellingSetting::COMPOSITION_LOCKED).
	 */
	public function testCreateRejectsOldDate(): void {

		$response = $this->createComposition(['deliveredAt' => date('Y-m-d', \Clock::shift('- 31 days'))]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('Sale::deliveredAt.compositionTooLate', $response['body'][0]['code'] ?? NULL);
		$this->assertEquals(0, $this->countCompositions(), 'trente-et-un jours : rien n\'est écrit');

		$this->assertEquals(201, $this->createComposition(['deliveredAt' => date('Y-m-d', \Clock::shift('- 30 days'))])['status'], 'trente jours : la composition se crée encore');

	}

	/** Seul un produit composé a des compositions. */
	public function testCreateRejectsOrdinaryProduct(): void {

		$response = $this->callApi('POST', 'composition', body: [
			'product' => $this->getProduct()['id'],
			'deliveredAt' => \Clock::date(),
			'productsList' => []
		]);

		$this->assertEquals(404, $response['status']);
		$this->assertEquals('unknown_product', $response['body'][0]['code'] ?? NULL);

	}

	public function testCreateRejectsMissingProduct(): void {

		$response = $this->callApi('POST', 'composition', body: [
			'deliveredAt' => \Clock::date(),
			'productsList' => []
		]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('missing_product', $response['body'][0]['code'] ?? NULL);

	}

	/** Un panier ne peut pas contenir un autre panier. */
	public function testCreateRejectsCompositionInComposition(): void {

		$eProduct = $this->getProductComposition();

		$response = $this->callApi('POST', 'composition', body: [
			'product' => $eProduct['id'],
			'deliveredAt' => $this->getFreeDate($eProduct),
			'productsList' => [$this->getItem(['product' => $eProduct['id']])]
		]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('Item::product.composition', $response['body'][0]['code'] ?? NULL);
		$this->assertEquals(0, $this->countCompositions(), 'la composition refusée n\'est pas écrite');

	}

	/**
	 * Une composition lue puis renvoyée telle quelle s'enregistre et se relit à l'identique, sans commentaire puis avec.
	 * La lecture ne rendait pas `comment`, que la modification exige.
	 */
	public function testReadBodyIsWrittenBack(): void {

		$get = ['id' => $this->getComposition()['id']];

		foreach([NULL, 'Retirer les poireaux'] as $comment) {

			if($comment !== NULL) {

				$body = $this->callApi('GET', 'composition/{id}', get: $get)['body'];
				$update = $this->callApi('PUT', 'composition/{id}', body: ['comment' => $comment] + $body, get: $get);

				$this->assertEquals([200, $comment], [$update['status'], $update['body']['comment'] ?? NULL], 'le commentaire changé : '.json_encode($update['body']));
				$this->assertEquals($comment, Sale::model()->whereId($get['id'])->getValue('comment'));

			}

			$read = $this->callApi('GET', 'composition/{id}', get: $get)['body'];

			$this->assertEquals(['comment' => $comment], array_intersect_key($read, ['comment' => TRUE]), 'le commentaire enregistré est lu');

			$update = $this->callApi('PUT', 'composition/{id}', body: $read, get: $get);

			$this->assertEquals([200, $read], [$update['status'], $update['body']], 'le corps relu : '.json_encode($update['body']));
			$this->assertEquals($read, $this->callApi('GET', 'composition/{id}', get: $get)['body'], 'et sa relecture');

		}

	}

	/** Le commentaire interne d'une composition ne se lit pas depuis une autre structure, seule ou en liste. */
	public function testCommentStaysInItsStructure(): void {

		$eSale = $this->getComposition();
		$eSaleForeign = $this->createCompositionForeign();

		// Posés en direct : aucune clé du décor n'écrit dans la seconde structure
		foreach([[$eSale, 'Note interne'], [$eSaleForeign, 'Note étrangère']] as [$e, $comment]) {
			Sale::model()->whereId($e['id'])->update(['comment' => $comment]);
			$this->assertEquals($comment, Sale::model()->whereId($e['id'])->getValue('comment'));
		}

		$list = $this->callApi('GET', 'compositionList', get: ['ids' => [$eSale['id'], $eSaleForeign['id']]]);

		$this->assertEquals([200, [$eSale['id'] => 'Note interne']], [$list['status'], array_column($list['body']['list'] ?? [], 'comment', 'id')], 'la sienne, et elle seule');

		$read = $this->callApi('GET', 'composition/{id}', get: ['id' => $eSaleForeign['id']]);

		$this->assertEquals([404, FALSE], [$read['status'], str_contains(json_encode($read['body'], JSON_UNESCAPED_UNICODE), 'Note étrangère')], 'lecture');

	}

	/** Déplacer une composition rouvre d'autant celle qui la précède. */
	public function testUpdateDeliveredAt(): void {

		$ePrevious = $this->getComposition();

		$create = $this->createComposition();
		$this->assertEquals(201, $create['status']);

		$this->assertEquals(date('Y-m-d', strtotime($create['body']['deliveredAt'].' - 1 day')), $this->readEnd($ePrevious['id']), 'la précédente s\'arrête la veille de la suivante');

		$deliveredAt = date('Y-m-d', strtotime($create['body']['deliveredAt'].' + 14 days'));

		$update = $this->callApi('PUT', 'composition/{id}', body: [
			'properties' => ['deliveredAt'],
			'deliveredAt' => $deliveredAt
		], get: ['id' => $create['body']['id']]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals($deliveredAt, $update['body']['deliveredAt'] ?? NULL);
		$this->assertEquals(date('Y-m-d', strtotime($deliveredAt.' - 1 day')), $this->readEnd($ePrevious['id']), 'la précédente court jusqu\'à la veille de la nouvelle date');
		$this->assertEquals([$ePrevious['deliveredAt'], NULL], [$this->readDate($ePrevious['id']), $this->readEnd($create['body']['id'])], 'elle garde son début, et la déplacée n\'a pas de fin');

		$update = $this->callApi('PUT', 'composition/{id}', body: [
			'properties' => ['deliveredAt'],
			'deliveredAt' => date('Y-m-d', \Clock::shift('- 31 days'))
		], get: ['id' => $create['body']['id']]);

		$this->assertEquals([400, 'Sale::deliveredAt.compositionTooLate'], [$update['status'], $update['body'][0]['code'] ?? NULL], 'pas au-delà de trente jours dans le passé');
		$this->assertEquals($deliveredAt, $this->readDate($create['body']['id']), 'la composition reste à sa date');

	}

	/** Supprimer une composition rend sa période à celle qui la précède. */
	public function testDelete(): void {

		$ePrevious = $this->getComposition();

		$create = $this->createComposition();
		$this->assertEquals(201, $create['status']);
		$this->assertTrue($this->readEnd($ePrevious['id']) !== NULL, 'la précédente est refermée par la suivante');

		$delete = $this->callApi('DELETE', 'composition/{id}', get: ['id' => $create['body']['id']]);

		$this->assertEquals(200, $delete['status']);
		$this->assertEquals(404, $this->callApi('GET', 'composition/{id}', get: ['id' => $create['body']['id']])['status']);
		$this->assertEquals([1, NULL], [$this->countCompositions(), $this->readEnd($ePrevious['id'])], 'la précédente reste, sans fin');

	}

	/** Une composition trop ancienne ne se supprime plus : les ventes livrées sous elle sont acquises. */
	public function testDeleteRejectsOldComposition(): void {

		// Relue en entier : `SaleLib::update()` exige `secured` et `closed` de toute vente qu'il écrit,
		// et la sélection du décor ne porte que ce que les autres cas comparent.
		$eSale = SaleLib::getById($this->getComposition()['id']);

		// La date se recule après coup : l'API refuserait de créer directement une composition aussi
		// ancienne (`compositionTooLate`), qui est précisément l'état que ce cas doit atteindre.
		$eSale['deliveredAt'] = date('Y-m-d', \Clock::shift('- 31 days'));

		SaleLib::update($eSale, ['deliveredAt']);

		$response = $this->callApi('DELETE', 'composition/{id}', get: ['id' => $eSale['id']]);

		$this->assertEquals(412, $response['status']);
		$this->assertEquals('accept_delete', $response['body'][0]['code'] ?? NULL);
		$this->assertEquals(1, $this->countCompositions(), 'trente-et-un jours : la composition reste');

		$eSale['deliveredAt'] = date('Y-m-d', \Clock::shift('- 30 days'));

		SaleLib::update($eSale, ['deliveredAt']);

		$this->assertEquals(200, $this->callApi('DELETE', 'composition/{id}', get: ['id' => $eSale['id']])['status'], 'trente jours : elle se supprime encore');
		$this->assertEquals(0, $this->countCompositions(), 'et ne reste pas');

	}

	public function testAddProducts(): void {

		$create = $this->createComposition();
		$this->assertEquals(201, $create['status']);

		$response = $this->callApi('PATCH', 'composition/{id}/addProducts', body: [
			'productsList' => [$this->getItem(['unitPrice' => 4.0, 'number' => 1])]
		], get: ['id' => $create['body']['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals(2, $response['body']['itemsCount'] ?? NULL);
		$this->assertEquals(10.0, $response['body']['priceIncludingVat'] ?? NULL);

	}

	/** Un ingrédient sans la clé `product` refuse la composition et l'ajout : il manquait au panier sans que rien ne le dise. */
	public function testAnIngredientWithoutProductIsRefused(): void {

		$unnamed = array_diff_key($this->getItem(), ['product' => TRUE]);

		$eProduct = $this->getProductComposition();
		$count = fn(): int => Sale::model()->whereCompositionOf($eProduct)->count();
		$before = $count();

		$refused = $this->createComposition(['productsList' => [$this->getItem(), $unnamed]]);

		$this->assertEquals([400, ['Sale::productsList.product', 'Item::createCollectionError']], [$refused['status'], array_column($refused['body'], 'code')], json_encode($refused['body']));
		$this->assertTrue(str_contains($refused['body'][0]['message'] ?? '', 'productsList[1].product '), 'le refus nomme l\'ingrédient');
		$this->assertEquals($before, $count(), 'aucune composition n\'est créée');

		$create = $this->createComposition();

		$this->assertEquals([201, 1], [$create['status'], $create['body']['itemsCount'] ?? NULL], json_encode($create['body']));

		$refused = $this->callApi('PATCH', 'composition/{id}/addProducts', body: ['productsList' => [$unnamed]], get: ['id' => $create['body']['id']]);

		$this->assertEquals([400, ['Sale::productsList.product']], [$refused['status'], array_column($refused['body'], 'code')], json_encode($refused['body']));
		$this->assertEquals(1, Item::model()->whereSale($create['body']['id'])->count(), 'la composition garde son seul ingrédient');

	}

	/** Un prix nul se calcule sous le cadenas `unit-price` et se refuse sous un autre, à la création comme à l'ajout. */
	public function testNullUnitPriceIsDeducedOrRefused(): void {

		$deduced = $this->getItem(['locked' => Item::UNIT_PRICE, 'unitPrice' => NULL, 'number' => 4, 'price' => 10.0]);
		$refused = $this->getItem(['unitPrice' => NULL]);

		$getPrices = fn(int $composition): array => Item::model()
			->select(['id', 'unitPrice'])
			->whereSale($composition)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->getColumn('unitPrice');

		$createRefused = $this->createComposition(['productsList' => [$refused]]);

		$this->assertEquals([400, 'Item::unitPrice.locked'], [$createRefused['status'], $createRefused['body'][0]['code'] ?? NULL], 'création, prix nul sans calcul');

		$create = $this->createComposition(['productsList' => [$deduced]]);

		$this->assertEquals(201, $create['status']);

		$id = $create['body']['id'];

		$this->assertEquals([2.5], $getPrices($id), 'création, le prix est le montant divisé par la quantité');

		$addRefused = $this->callApi('PATCH', 'composition/{id}/addProducts', body: ['productsList' => [$refused]], get: ['id' => $id]);

		$this->assertEquals([400, 'Item::unitPrice.locked'], [$addRefused['status'], $addRefused['body'][0]['code'] ?? NULL], 'ajout, prix nul sans calcul');

		$add = $this->callApi('PATCH', 'composition/{id}/addProducts', body: ['productsList' => [$deduced]], get: ['id' => $id]);

		$this->assertEquals(200, $add['status']);
		$this->assertEquals([2.5, 2.5], $getPrices($id), 'ajout, le prix est le montant divisé par la quantité');

	}

	/**
	 * Le cas qui distingue une composition d'une vente : la toucher réécrit le contenu des paniers déjà
	 * vendus sur la période qu'elle couvre (SaleLib::recalculateComposition()). C'est ce qui justifie
	 * qu'elle se referme au bout de trente jours, et ce qu'un appelant doit savoir avant d'écrire.
	 */
	public function testAddProductsRewritesDeliveredSales(): void {

		$eProduct = $this->getProductComposition();

		$composition = $this->createComposition();
		$this->assertEquals(201, $composition['status']);

		// Sans remise : le total de la vente doit rester lisible après réécriture du panier, et le client
		// principal du décor en porte une de 25 %.
		$eCustomer = $this->getCustomerOther();

		$this->assertEquals(0, $eCustomer['discount'], 'le client du cas ne porte aucune remise');

		// Livrée après l'entrée en vigueur de la composition, donc couverte par elle
		$sale = $this->callApi('POST', 'sale', body: [
			'customer' => $eCustomer['id'],
			'deliveredAt' => date('Y-m-d', strtotime($composition['body']['deliveredAt'].' + 1 day')),
			'shipping' => NULL,
			'preparationStatus' => Sale::DRAFT,
			'productsList' => [$this->getItem(['product' => $eProduct['id'], 'unitPrice' => 12.0, 'number' => 1])]
		]);

		$this->assertEquals(201, $sale['status']);

		$line = $sale['body']['items'][0];

		$this->assertEquals($composition['body']['id'], $line['composition'] ?? NULL);
		$this->assertEquals(1, count($line['ingredients'] ?? []));

		$this->assertEquals(200, $this->callApi('PATCH', 'composition/{id}/addProducts', body: [
			'productsList' => [$this->getItem(['unitPrice' => 4.0, 'number' => 1])]
		], get: ['id' => $composition['body']['id']])['status']);

		$reread = $this->callApi('GET', 'sale/{id}', get: ['id' => $sale['body']['id']]);

		$this->assertEquals(2, count($reread['body']['items'][0]['ingredients'] ?? []));
		// Le prix de la vente ne bouge pas : seule la répartition du panier a changé
		$this->assertEquals(12.0, $reread['body']['priceIncludingVat'] ?? NULL);

	}

}
?>
