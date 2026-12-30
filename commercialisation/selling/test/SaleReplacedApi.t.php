<?php
namespace selling;

/**
 * Une valeur que la vente ne garde pas est refusée par l'API sous le nom de son champ, au lieu d'être écartée derrière
 * un 200 ou un 201 : la date d'une commande de boutique, qui suit la livraison de la boutique, les catalogues d'un
 * marché en vente directe, une source inconnue, le texte d'un bon envoyé sans balise.
 *
 * Un corps vide ou relu passe, et l'écran n'est pas jugé.
 *
 * Lancement : dev/test package=selling file=SaleReplacedApi
 */
class SaleReplacedApiTest extends \catalog\CatalogFixtureTest {

	const BUSINESS = [
		'deliveryNote' => [Pdf::DELIVERY_NOTE, ['deliveryNoteHeader', 'deliveryNoteFooter']],
		'orderForm' => [Pdf::ORDER_FORM, ['orderFormHeader', 'orderFormFooter', 'orderFormPaymentCondition']],
	];

	/** La vente dont le test génère les bons, vide quand il n'en génère pas. */
	private Sale $eSaleDocuments;

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	/** Le PDF d'un bon rend une page vide : son rendu passe par www.dev, qui ne voit pas la transaction du test. */
	public function setUp(): void {

		parent::setUp();

		$this->eSaleDocuments = new Sale();
		\main\PdfLib::setBlank(TRUE);

	}

	public function tearDown(): void {

		// Lus dans la transaction : le contenu d'un bon s'écrit dans le stockage, que son annulation ne vide pas
		$hashes = $this->eSaleDocuments->empty() ? [] : PdfContent::model()
			->whereId('IN', Pdf::model()->whereSale($this->eSaleDocuments)->getColumn('content')->getIds())
			->getColumn('hash');

		\main\PdfLib::setBlank(FALSE);

		parent::tearDown();

		ConfigurationLib::forgetAll();

		foreach($hashes as $hash) {
			\media\MediaSetting::$mediaDriver->delete(new \media\PdfContentUi()->getBasenameByHash($hash));
		}

	}

	/** Une commande passée sur la boutique du décor, livrée dans dix jours. */
	private function createShopSale(): Sale {

		$eShop = $this->getShop();

		$eDate = new \shop\Date([
			'shop' => $eShop,
			'type' => \shop\Date::PRIVATE,
			'structure' => $this->eStructure,
			'status' => \shop\Date::ACTIVE,
			'orderStartAt' => date('Y-m-d H:i:s', \Clock::shift('-1 day')),
			'orderEndAt' => date('Y-m-d H:i:s', \Clock::shift('+7 days')),
			'deliveryDate' => date('Y-m-d', \Clock::shift('+10 days')),
			'points' => [$this->getPoint()['id']],
			'catalogs' => [],
			'source' => 'date-catalog'
		]);

		// Sans build() : il jugerait les bornes que saisit le gérant ; le test les pose dans l'ordre et éprouve la commande
		\shop\DateLib::create($eDate);

		return $this->createSale(properties: [
			'shop' => $eShop,
			'shopDate' => $eDate,
			'deliveredAt' => $eDate['deliveryDate'],
			'preparationStatus' => Sale::CONFIRMED,
		]);

	}

	private function createMarketByApi(array $values): array {

		return $this->callApi('POST', 'market', body: $values + [
			'customer' => $this->getCustomerOther()['id'],
			'deliveredAt' => \Clock::date(),
			'source' => 'sale-direct',
			'catalogs' => NULL,
			'productsList' => [[
				'product' => $this->getProduct()['id'],
				'nature' => Item::GOOD,
				'organic' => Item::NO,
				'qualities' => [],
				'name' => NULL,
				'packaging' => NULL,
				'locked' => Item::PRICE,
				'unit' => NULL,
				'unitPrice' => 2.7,
				'unitPriceInitial' => NULL,
				'number' => NULL,
				'price' => NULL,
				'vatRate' => 5.5,
			]],
			'preparationStatus' => Sale::DRAFT,
		]);

	}

	private function countMarkets(): int {
		return Sale::model()->whereStructure($this->eStructure)->whereProfile(Sale::MARKET)->count();
	}

	private function createCatalog(): \catalog\Catalog {

		$eCatalog = new \catalog\Catalog(['structure' => $this->eStructure]);
		$eCatalog->build(\catalog\CatalogLib::getPropertiesCreate(), ['name' => 'Catalogue du décor '.uniqid(), 'type' => \catalog\Catalog::PRIVATE, 'availability' => \catalog\Catalog::CUSTOM], new \PropertyList('create'));

		\catalog\CatalogLib::create($eCatalog);

		// CatalogLib::getByStructure() passe par le cache par structure de CatalogCrud : vidé pour voir le catalogue créé
		new \ReflectionProperty(\catalog\CatalogCrud::class, 'cache')->setValue(NULL, []);

		return $eCatalog;

	}

	/** Une vente confirmée avec un article, dont les deux bons sont ouverts et les textes réglés par la structure. */
	private function createSaleWithDocuments(): Sale {

		// Sans build() : il mettrait le HTML de l'éditeur sous la forme que ces textes ont déjà, et jugerait une cible de l'enum
		Configuration::model()
			->whereStructure($this->eStructure)
			->update([
				'documentTarget' => Configuration::ALL,
				'deliveryNoteHeader' => '<main><p>Haut réglé</p></main>',
				'deliveryNoteFooter' => '<main><p>Bas réglé</p></main>',
				'orderFormHeader' => '<main><p>Haut du devis réglé</p></main>',
				'orderFormFooter' => '<main><p>Bas du devis réglé</p></main>',
				'orderFormPaymentCondition' => '<main><p>Condition réglée</p></main>',
			]);

		ConfigurationLib::forgetAll();

		$eSale = $this->createSale(properties: ['preparationStatus' => Sale::CONFIRMED]);
		$this->createItem($eSale, $this->getProduct());

		return $this->eSaleDocuments = SaleLib::getById($eSale['id']);

	}

	/** Le client croyait avoir déplacé la livraison d'une commande, que la date de la boutique décide. */
	public function testShopSaleRefusesAnotherDate(): void {

		$eSale = $this->createShopSale();
		$id = $eSale['id'];

		$response = $this->callApi('PUT', 'sale/{id}', body: ['properties' => ['deliveredAt'], 'deliveredAt' => date('Y-m-d', \Clock::shift('+3 days'))], get: ['id' => $id]);

		$this->assertEquals([400, 'Sale::deliveredAt.unavailable'], [$response['status'], $response['body'][0]['code'] ?? NULL], json_encode($response['body']));
		$this->assertDiffer(\api\AlertUi::getError('Api::property.unavailable', ['property' => 'deliveredAt']), $response['body'][0]['message'] ?? NULL, 'la phrase est celle du champ');
		$this->assertEquals($eSale['deliveredAt'], Sale::model()->whereId($id)->getValue('deliveredAt'));

		// La date relue accompagne une autre modification
		$read = $this->callApi('GET', 'sale/{id}', get: ['id' => $id])['body'];

		$response = $this->callApi('PUT', 'sale/{id}', body: ['properties' => ['comment', 'deliveredAt'], 'comment' => 'Sonner deux fois', 'deliveredAt' => $read['deliveredAt']], get: ['id' => $id]);

		$this->assertEquals([200, 'Sonner deux fois', $eSale['deliveredAt']], [$response['status'], $response['body']['comment'] ?? NULL, $response['body']['deliveredAt'] ?? NULL], json_encode($response['body']));

		// Hors boutique, la date se déplace
		$eSaleDirect = $this->createSale(properties: ['preparationStatus' => Sale::CONFIRMED]);
		$date = date('Y-m-d', \Clock::shift('+3 days'));

		$response = $this->callApi('PUT', 'sale/{id}', body: ['properties' => ['deliveredAt'], 'deliveredAt' => $date], get: ['id' => $eSaleDirect['id']]);

		$this->assertEquals([200, $date], [$response['status'], $response['body']['deliveredAt'] ?? NULL], json_encode($response['body']));

		// L'écran ne montre pas la date d'une commande de boutique : elle suit la boutique sans refus
		$fw = new \FailWatch();

		$eSale->build(['deliveredAt'], ['deliveredAt' => $date], new \PropertyList('update'));

		$this->assertTrue($fw->ok(), json_encode($fw->get()));
		$this->assertDiffer($date, $eSale['deliveredAt']);

	}

	/** Le client croyait sa vente garnie depuis un catalogue : elle s'enregistrait sans lui, derrière un 201 ou un 200. */
	public function testSaleRefusesSourceAndCatalogs(): void {

		$catalogs = [$this->createCatalog()['id']];
		$body = ['customer' => $this->getCustomerOther()['id'], 'deliveredAt' => \Clock::date(), 'shipping' => NULL, 'preparationStatus' => Sale::DRAFT, 'productsList' => []];

		$id = $this->callApi('POST', 'sale', body: $body)['body']['id'];
		$count = fn(): int => Sale::model()->whereStructure($this->eStructure)->whereProfile(Sale::SALE)->count();
		$before = $count();

		foreach([['source' => 'sale-catalog'], ['source' => 'sale-direct'], ['catalogs' => $catalogs], ['catalogs' => NULL], ['source' => 'sale-catalog', 'catalogs' => $catalogs]] as $values) {

			$create = $this->callApi('POST', 'sale', body: $values + $body);
			$update = $this->callApi('PUT', 'sale/{id}', body: $values + ['properties' => ['comment'], 'comment' => 'Modifié'], get: ['id' => $id]);

			foreach(['création' => $create, 'modification' => $update] as $gesture => $response) {
				$this->assertEquals([400, ['property_unknown']], [$response['status'], array_column($response['body'], 'code')], $gesture.' : '.json_encode([$values, $response['body']]));
				$this->assertTrue(str_contains($response['body'][0]['message'], array_key_first($values)), $gesture.' : le refus nomme le champ');
			}

		}

		$this->assertEquals([$before, NULL], [$count(), Sale::model()->whereId($id)->getValue('comment')], 'rien ne s\'écrit');

		// Témoins : sans ces deux champs, la vente se crée, et la vente lue se renvoie telle quelle
		$this->assertEquals(201, $this->callApi('POST', 'sale', body: $body)['status']);

		$read = $this->callApi('GET', 'sale/{id}', get: ['id' => $id])['body'];
		$update = $this->callApi('PUT', 'sale/{id}', body: $read, get: ['id' => $id]);

		$this->assertEquals(200, $update['status'], json_encode($update['body']));

	}

	/** Une source mal écrite valait vente directe : le client croyait son marché garni depuis ses catalogues. */
	public function testMarketRefusesUnknownSource(): void {

		$before = $this->countMarkets();

		foreach(['catalog', 'date-catalog', ''] as $source) {

			$response = $this->createMarketByApi(['source' => $source]);

			$this->assertEquals([400, 'Sale::source.check'], [$response['status'], $response['body'][0]['code'] ?? NULL], json_encode([$source, $response['body']]));

		}

		$this->assertEquals($before, $this->countMarkets(), 'aucun marché ne se crée');

	}

	/** Le catalogue d'un marché en vente directe était perdu, et le marché naissait sans ses produits. */
	public function testMarketRefusesCatalogsOfDirectSale(): void {

		$eCatalog = $this->createCatalog();
		$before = $this->countMarkets();

		$response = $this->createMarketByApi(['catalogs' => [$eCatalog['id']]]);

		$this->assertEquals([400, 'Sale::catalogs.unavailable'], [$response['status'], $response['body'][0]['code'] ?? NULL], json_encode($response['body']));
		$this->assertDiffer(\api\AlertUi::getError('Api::property.unavailable', ['property' => 'catalogs']), $response['body'][0]['message'] ?? NULL, 'la phrase est celle du champ');
		$this->assertEquals($before, $this->countMarkets(), 'aucun marché ne se crée');

		// Vide, la liste dit la même chose que son absence
		$response = $this->createMarketByApi(['catalogs' => []]);

		$this->assertEquals([201, 1], [$response['status'], count($response['body']['items'] ?? [])], json_encode($response['body']));

	}

	/** Les articles envoyés avec des catalogues étaient perdus, et le marché naissait avec les seuls produits des catalogues. */
	public function testMarketRefusesProductsOfCatalogSale(): void {

		$catalog = ['source' => 'sale-catalog', 'catalogs' => [$this->createCatalog()['id']]];
		$item = ['product' => $this->getProduct()['id'], 'nature' => Item::GOOD, 'locked' => Item::PRICE, 'unitPrice' => 2.7, 'unitPriceInitial' => NULL, 'number' => NULL, 'price' => NULL, 'vatRate' => 5.5];
		$before = $this->countMarkets();

		foreach([[$item], 'x', ['x']] as $value) {

			$response = $this->createMarketByApi(['productsList' => $value] + $catalog);

			$this->assertEquals([400, ['Sale::productsList.unavailable']], [$response['status'], array_column($response['body'], 'code')], json_encode([$value, $response['body']]));
			$this->assertDiffer(\api\AlertUi::getError('Api::property.unavailable', ['property' => 'productsList']), $response['body'][0]['message'] ?? NULL, 'la phrase est celle du champ');

		}

		// Une source inconnue se dit seule : on ne sait pas si elle lit la liste
		$response = $this->createMarketByApi(['source' => 'zz', 'productsList' => [$item]]);

		$this->assertEquals([400, ['Sale::source.check']], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));
		$this->assertEquals($before, $this->countMarkets(), 'aucun marché ne se crée');

		foreach([[], NULL] as $value) {

			$response = $this->createMarketByApi(['productsList' => $value] + $catalog);

			$this->assertEquals(201, $response['status'], json_encode([$value, $response['body']]));

		}

		$this->assertEquals($before + 2, $this->countMarkets());

		// Sans catalogue, les articles envoyés garnissent le marché
		$response = $this->createMarketByApi([]);

		$this->assertEquals([201, 1], [$response['status'], count($response['body']['items'] ?? [])], json_encode($response['body']));

		// L'écran poste les lignes du formulaire que la gamme choisie ne lit pas
		$fw = new \FailWatch();

		$eSale = new Sale(['structure' => $this->eStructure, 'profile' => Sale::MARKET, 'type' => Sale::PRIVATE, 'taxes' => Sale::INCLUDING, 'hasVat' => TRUE, 'customer' => $this->getCustomerOther()]);
		$eSale->build(['source', 'catalogs', 'productsList'], ['productsList' => [$item]] + $catalog, new \PropertyList('create'));

		$this->assertTrue($fw->ok(), json_encode($fw->get()));

	}

	/** Les catalogues d'un marché se lisent dans l'ordre de la structure, pas dans celui de l'envoi. */
	public function testMarketAcceptsCatalogsInAnyOrder(): void {

		$catalogs = [$this->createCatalog()['id'], $this->createCatalog()['id']];

		// Une liste filtrée par le client garde ses numéros, et part en objet
		foreach([$catalogs, array_reverse($catalogs), [0 => $catalogs[0], 2 => $catalogs[1]]] as $value) {

			$response = $this->createMarketByApi(['source' => 'sale-catalog', 'catalogs' => $value, 'productsList' => []]);

			$this->assertEquals(201, $response['status'], json_encode([$value, $response['body']]));

			$saved = Sale::model()->whereId($response['body']['id'])->getValue('catalogs');
			sort($saved);

			$this->assertEquals($catalogs, $saved);

		}

	}

	/** Un texte sans balise effaçait l'en-tête, le pied ou la condition du bon, que le client croyait écrits. */
	public function testBusinessDocumentRefusesPlainText(): void {

		$eSale = $this->createSaleWithDocuments();
		$id = $eSale['id'];

		foreach(self::BUSINESS as $action => [, $properties]) {

			foreach($properties as $property) {

				$response = $this->callApi('PATCH', 'sale/{id}/'.$action, body: [$property => '<p>Texte envoyé</p>'], get: ['id' => $id]);

				$this->assertEquals(200, $response['status'], $property.' : '.json_encode($response['body']));
				$this->assertEquals('<main><p>Texte envoyé</p></main>', Sale::model()->whereId($id)->getValue($property), $property);

				$response = $this->callApi('PATCH', 'sale/{id}/'.$action, body: [$property => 'Texte envoyé'], get: ['id' => $id]);

				$this->assertEquals([400, 'Sale::'.$property.'.html'], [$response['status'], $response['body'][0]['code'] ?? NULL], json_encode($response['body']));
				$this->assertEquals(\api\AlertUi::getError('Api::property.html', ['property' => $property]), $response['body'][0]['message'] ?? NULL);
				$this->assertEquals('<main><p>Texte envoyé</p></main>', Sale::model()->whereId($id)->getValue($property), $property.' reste celui du bon');

			}

		}

	}

	/** Un champ absent prend le texte réglé par la structure, un champ nul s'enlève du bon. */
	public function testBusinessDocumentKeepsItsDefaults(): void {

		$eSale = $this->createSaleWithDocuments();
		$id = $eSale['id'];

		foreach(self::BUSINESS as $action => [, $properties]) {

			$eConfiguration = $this->eStructure->conf(Configuration::class);

			$response = $this->callApi('PATCH', 'sale/{id}/'.$action, body: [], get: ['id' => $id]);

			$this->assertEquals(200, $response['status'], json_encode($response['body']));

			$read = Sale::model()->select($properties)->whereId($id)->get()->extracts($properties);

			$this->assertFalse(in_array(NULL, $read, TRUE), 'témoin : la structure a réglé ces textes');
			$this->assertEquals($eConfiguration->extracts($properties), $read);

			$response = $this->callApi('PATCH', 'sale/{id}/'.$action, body: array_fill_keys($properties, NULL), get: ['id' => $id]);

			$this->assertEquals(200, $response['status'], json_encode($response['body']));
			$this->assertEquals(array_fill_keys($properties, NULL), Sale::model()->select($properties)->whereId($id)->get()->extracts($properties));

		}

	}

	/** L'écran envoie le texte de son éditeur : un texte sans balise y vaut toujours un texte vide. */
	public function testBusinessDocumentOfTheScreenIsNotJudged(): void {

		$eSale = $this->createSaleWithDocuments();

		foreach(self::BUSINESS as [$type, $properties]) {

			$fw = new \FailWatch();

			$ePdf = PdfLib::generateBusinessFromInput($type, $eSale, array_fill_keys($properties, 'Texte envoyé'));

			$this->assertTrue($fw->ok(), json_encode($fw->get()));
			$this->assertTrue($ePdf->notEmpty());
			$this->assertEquals(array_fill_keys($properties, NULL), Sale::model()->select($properties)->whereId($eSale)->get()->extracts($properties));

		}

	}

}
?>
