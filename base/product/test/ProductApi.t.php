<?php
namespace product;

/**
 * Test bout-en-bout de l'API publique product\Product (base/product/api/Product_0_1beta.a.php),
 * via \ApiRoute::run() (cf \dev\ApiTest pour le principe : bypass OAuth + mock php://input).
 *
 * Lancement : dev/test package=product file=ProductApi
 */
class ProductApiTest extends \dev\ApiTest {

	// 'vat' est exposé/attendu en API comme le libellé texte (cf ProductSetting::getVatApi()), pas l'entier stocké en base.
	const VAT = 'FR_VAT_NORMAL';

	const VIGNETTE = 'zztestmielfleurs250p';

	protected function getTransactionModel(): \ModuleModel {
		return new ProductModel();
	}

	protected function getCreateBody(array $override = []): array {

		return array_merge([
			'unit' => NULL, 'name' => 'Test API Product', 'category' => NULL, 'profile' => 'other',
			'reference' => NULL, 'compositionVisibility' => NULL, 'plant' => NULL,
			'variety' => NULL, 'packaging' => NULL, 'ingredients' => NULL,
			'frozen' => NULL, 'allergens' => NULL, 'distribution' => 'production', 'origin' => NULL,
			'additional' => NULL, 'description' => NULL, 'organic' => 'no', 'qualities' => [],
			'duplicateOf' => NULL, 'pro' => TRUE, 'private' => FALSE,
			'proPrice' => 15.0, 'proPriceDiscount' => NULL, 'proPackaging' => NULL, 'privatePrice' => NULL,
			'privatePriceDiscount' => NULL, 'vat' => self::VAT,
			'proAccountNumber' => NULL, 'privateAccountNumber' => NULL
		], $override);

	}

	public function testList(): void {

		$response = $this->callApi('GET', 'productList', get: ['start' => 1, 'limit' => 20]);

		$this->assertEquals(200, $response['status']);
		$this->assertTrue(array_key_exists('count', $response['body']));
		$this->assertTrue(array_key_exists('list', $response['body']));

	}

	/**
	 * Un contenant de famille ne sort jamais de l'API.
	 *
	 * Il ne se vend pas et le contrat n'a aucun champ pour dire ce qu'il est : rendu tel quel il
	 * porte un prix et un stock, indiscernable d'un produit ordinaire pour l'intégrateur qui lit
	 * la liste. Mesuré le 2026-09-08 avant correction : 24 contenants sur les 518 lignes de la
	 * structure 7.
	 *
	 * Le retrait est posé sur getNewModel() et non sur getList(), donc les cinq verbes le
	 * partagent : la lecture d'un contenant par son id doit rendre 404, et sa suppression aussi,
	 * sans quoi un DELETE effacerait la tête d'une famille que la liste ne montre pas.
	 */
	public function testFamilyHeadIsNeverExposed(): void {

		$response = $this->callApi('POST', 'product', body: $this->getCreateBody(['name' => 'Produit de famille']));
		$this->assertEquals(201, $response['status']);

		$productId = $response['body']['id'];

		// Le geste réel : le produit devient sa première variante, un contenant naît autour.
		$eProductPrincipal = \product\VariantLib::enable(\product\ProductLib::getById($productId));
		$this->assertTrue($eProductPrincipal->notEmpty(), 'les variantes se sont activées');

		$principalId = $eProductPrincipal['id'];

		// La liste ne le donne pas, la variante si. 500 est le plafond du cadriciel
		// (framework/core/Api.php:503) ; au-delà la réponse ne porte pas de clé `list`.
		$ids = [];

		for($start = 1; $start < 2000; $start += 500) {

			$response = $this->callApi('GET', 'productList', get: ['start' => $start, 'limit' => 500]);
			$this->assertEquals(200, $response['status']);

			$page = array_column($response['body']['list'], 'id');
			$ids = array_merge($ids, $page);

			if($page === []) {
				break;
			}

		}

		$this->assertFalse(in_array($principalId, $ids), 'le contenant ne sort pas de la liste');
		$this->assertTrue(in_array($productId, $ids), 'sa variante, si : le retrait ne prend pas la famille entière');

		// Et les verbes qui portent un id le refusent aussi.
		$this->assertEquals(404, $this->callApi('GET', 'product/{id}', get: ['id' => $principalId])['status'], 'lecture refusée');
		$this->assertEquals(404, $this->callApi('DELETE', 'product/{id}', get: ['id' => $principalId])['status'], 'suppression refusée');

		// Le contrôle dans l'autre sens : la variante reste lisible par son id.
		$this->assertEquals(200, $this->callApi('GET', 'product/{id}', get: ['id' => $productId])['status'], 'la variante reste lisible');

	}

	/**
	 * Une structure qui n'a aucune famille voit quand même ses produits.
	 *
	 * getNewModel() écarte les contenants par `whereId('NOT IN', $ids)`. Sur une liste vide, le
	 * cadriciel rend `(0)` comme condition entière (framework/core/Module.php:1236-1240), pour
	 * `NOT IN` comme pour `IN` : le filtre ne se relâche pas, il vide le résultat. Mesuré le
	 * 2026-09-09 avant le `if:` — 27 échecs sur ce fichier, 17 sur ProductVignetteApi, et aucune
	 * structure de la base de dev ne portant alors de famille, l'API produit répondait 404 partout.
	 *
	 * Le cas ne se joue plus tout seul : product/configure/variantFixture donne une famille à la
	 * structure 7, donc une liste non vide, et masque le défaut. Ce test la retire le temps de sa
	 * transaction. Il sait échouer : sans le `if:`, il rend 404.
	 */
	public function testReadSurvivesStructureWithoutFamily(): void {

		Product::model()
			->whereStructure($this->eStructure)
			->whereVariants('>', 0)
			->update(['variants' => 0]);

		$created = $this->callApi('POST', 'product', body: $this->getCreateBody());

		$this->assertEquals(201, $created['status']);

		$response = $this->callApi('GET', 'product/{id}', get: ['id' => $created['body']['id']]);

		$this->assertEquals(200, $response['status'], 'la lecture par id survit');
		$this->assertEquals(200, $this->callApi('GET', 'productList', get: ['start' => 1, 'limit' => 20])['status'], 'la liste aussi');

	}

	/**
	 * Le produit rend `variantOf` et `priceMode`, ce qui dit à l'appelant s'il peut en écrire le prix :
	 * hors famille, tous deux null ; sur une variante, l'identifiant du principal et le régime de la
	 * famille, lu sur le principal, la colonne de la variante restant à sa valeur par défaut.
	 * Rendus par la lecture comme par l'écriture, qui partagent l'élément exporté.
	 */
	public function testFamilyRendered(): void {

		$create = $this->callApi('POST', 'product', body: $this->getCreateBody());

		$this->assertEquals(201, $create['status'], 'POST');
		$this->assertTrue(array_key_exists('variantOf', $create['body']) and array_key_exists('priceMode', $create['body']), 'rendus à la création');
		$this->assertEquals([NULL, NULL], [$create['body']['variantOf'] ?? NULL, $create['body']['priceMode'] ?? NULL], 'hors famille, à la création');

		foreach([Product::SHARED, Product::VARIANT] as $priceMode) {

			$id = $this->callApi('POST', 'product', body: $this->getCreateBody())['body']['id'];

			$eProductPrincipal = VariantLib::enable(ProductLib::getById($id), $priceMode);
			$this->assertTrue($eProductPrincipal->notEmpty(), 'les variantes se sont activées en '.$priceMode);

			$this->assertEquals(Product::VARIANT, Product::model()->whereId($id)->getValue('priceMode'), 'la colonne de la variante garde son défaut en '.$priceMode);

			$read = $this->callApi('GET', 'product/{id}', get: ['id' => $id]);

			$this->assertEquals([$eProductPrincipal['id'], $priceMode], [$read['body']['variantOf'] ?? NULL, $read['body']['priceMode'] ?? NULL], 'GET en '.$priceMode);

			$update = $this->callApi('PUT', 'product/{id}', body: ['properties' => ['name'], 'name' => 'Variante'], get: ['id' => $id]);

			$this->assertEquals(200, $update['status'], 'PUT en '.$priceMode);
			$this->assertEquals([$eProductPrincipal['id'], $priceMode], [$update['body']['variantOf'] ?? NULL, $update['body']['priceMode'] ?? NULL], 'PUT en '.$priceMode);

		}

	}

	/**
	 * Le nom et la photo du produit principal sortent sur chaque variante, par la lecture, la liste et l'écriture, et
	 * suivent le principal. Le principal reste hors de l'API, et un produit simple les rend null.
	 */
	public function testFamilyNamedByItsPrincipal(): void {

		$create = $this->callApi('POST', 'product', body: $this->getCreateBody(['name' => 'Miel simple']));

		$this->assertEquals([TRUE, TRUE], [array_key_exists('variantOfName', $create['body']), array_key_exists('variantOfVignette', $create['body'])], 'rendus à la création');
		$this->assertEquals([NULL, NULL], [$create['body']['variantOfName'] ?? NULL, $create['body']['variantOfVignette'] ?? NULL], 'null hors famille');

		$id = $this->callApi('POST', 'product', body: $this->getCreateBody(['name' => 'Miel']))['body']['id'];
		$eProductPrincipal = VariantLib::enable(ProductLib::getById($id));

		$this->assertTrue($eProductPrincipal->notEmpty(), 'les variantes se sont activées');

		$principal = fn(array $values) => Product::model()->whereId($eProductPrincipal)->update($values);

		Product::model()->whereId($id)->update(['name' => 'Miel 250 g', 'vignette' => NULL]);
		$principal(['name' => 'Miel de fleurs', 'vignette' => NULL]);

		$read = $this->callApi('GET', 'product/{id}', get: ['id' => $id])['body'];

		$this->assertEquals(['Miel 250 g', $eProductPrincipal['id'], 'Miel de fleurs', NULL], [$read['name'], $read['variantOf'], $read['variantOfName'], $read['variantOfVignette']], 'le nom du principal, sans photo');

		$principal(['vignette' => self::VIGNETTE]);

		$url = new \media\ProductVignetteUi()->getUrlByHash(self::VIGNETTE, 'm');
		$read = $this->callApi('GET', 'product/{id}', get: ['id' => $id])['body'];

		$this->assertTrue(str_contains((string)$url, self::VIGNETTE), 'contrôle du décor : l\'adresse porte la photo');
		$this->assertEquals([NULL, $url], [$read['vignette'], $read['variantOfVignette']], 'la photo du principal, pas celle de la variante');

		$listed = $this->getListed([$id, $create['body']['id'], $eProductPrincipal['id']]);

		$this->assertEquals(['Miel de fleurs', $url], [$listed[$id]['variantOfName'] ?? NULL, $listed[$id]['variantOfVignette'] ?? NULL], 'la liste rend les mêmes');
		$this->assertEquals(['variantOfName' => NULL, 'variantOfVignette' => NULL], array_intersect_key($listed[$create['body']['id']] ?? [], ['variantOfName' => TRUE, 'variantOfVignette' => TRUE]), 'null sur un produit simple de la liste');
		$this->assertFalse(array_key_exists($eProductPrincipal['id'], $listed), 'le principal ne sort pas de la liste');

	}

	/** Ces deux champs se lisent seulement : relus, ils passent dans un corps complet, et une autre valeur est refusée. */
	public function testFamilyNameIsReadOnly(): void {

		$id = $this->callApi('POST', 'product', body: $this->getCreateBody(['name' => 'Miel']))['body']['id'];
		$eProductPrincipal = VariantLib::enable(ProductLib::getById($id));

		$body = $this->callApi('GET', 'product/{id}', get: ['id' => $id])['body'];

		$this->assertEquals(200, $this->callApi('PUT', 'product/{id}', body: ['name' => 'Miel 500 g'] + $body, get: ['id' => $id])['status'], 'le corps relu passe');

		foreach(['variantOfName' => 'Confiture', 'variantOfVignette' => 'https://www.example.org/confiture.png'] as $property => $value) {

			$response = $this->callApi('PUT', 'product/{id}', body: [$property => $value] + $body, get: ['id' => $id]);
			$this->assertEquals([400, 'property_not_written'], [$response['status'], $response['body'][0]['code'] ?? NULL], $property.', une autre valeur');

			$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => [$property], $property => $value], get: ['id' => $id]);
			$this->assertEquals([400, 'property_not_allowed'], [$response['status'], $response['body'][0]['code'] ?? NULL], $property.' seul');

		}

		$this->assertEquals('Miel', Product::model()->whereId($eProductPrincipal)->getValue('name'), 'le principal garde son nom');

	}

	/** La variante d'une autre structure ne se lit pas, et n'apprend donc pas le nom de sa famille. */
	public function testFamilyOfAnotherStructureIsHidden(): void {

		$id = $this->callApi('POST', 'product', body: $this->getCreateBody(['name' => 'Miel']))['body']['id'];
		$eProductPrincipal = VariantLib::enable(ProductLib::getById($id));

		$this->assertEquals(200, $this->callApi('GET', 'product/{id}', get: ['id' => $id])['status'], 'dans sa structure, elle se lit');

		Product::model()
			->whereId('IN', [$id, $eProductPrincipal['id']])
			->update(['structure' => \structure\FixtureLib::F2]);

		$this->assertEquals(404, $this->callApi('GET', 'product/{id}', get: ['id' => $id])['status'], 'dans une autre, elle est inconnue');
		$this->assertFalse(array_key_exists($id, $this->getListed([$id])), 'et hors de la liste');

	}

	/** Le nombre de requêtes de la liste ne dépend pas du nombre de familles : le principal se lit avec la page. */
	public function testFamilyCostsNoQueryPerProduct(): void {

		$ids = [];

		foreach(range(1, 4) as $position) {
			$ids[] = $this->callApi('POST', 'product', body: $this->getCreateBody(['name' => 'Miel '.$position]))['body']['id'];
		}

		VariantLib::enable(ProductLib::getById($ids[0]));

		$list = fn() => $this->callApi('GET', 'productList', get: ['start' => 1, 'limit' => 500]);

		// Un premier appel remplit les caches que les deux mesures partagent
		$list();

		$countOne = $this->countQueries($list);

		foreach(array_slice($ids, 1) as $id) {
			VariantLib::enable(ProductLib::getById($id));
		}

		$this->assertEquals($countOne, $this->countQueries($list), 'autant de requêtes pour quatre familles que pour une');

		$this->assertEquals(['Miel 1', 'Miel 2', 'Miel 3', 'Miel 4'], array_values(array_column($this->getListed($ids), 'variantOfName')), 'chacune avec le nom de son principal');

	}

	/** Les produits `$ids` tels que la liste les rend, indexés par id, dans l'ordre demandé, sans ceux qu'elle ne rend pas. */
	private function getListed(array $ids): array {

		$listed = [];
		$start = 1;

		do {

			$page = $this->callApi('GET', 'productList', get: ['start' => $start, 'limit' => 500])['body']['list'];
			$listed += array_column($page, NULL, 'id');
			$start += 500;

		} while($page !== []);

		return array_intersect_key(array_replace(array_intersect_key(array_flip($ids), $listed), $listed), array_flip($ids));

	}

	/**
	 * La règle que `priceMode` annonce : sur une variante d'une famille en prix commun, chaque champ de
	 * prix que la documentation nomme est refusé seul et ignoré dans un corps complet ; en prix par
	 * variante, il s'écrit.
	 */
	public function testPriceWritableFollowsPriceMode(): void {

		$create = $this->callApi('POST', 'product', body: $this->getCreateBody(['proPrice' => 15.0]));
		$id = $create['body']['id'];

		$eProductPrincipal = VariantLib::enable(ProductLib::getById($id), Product::SHARED);
		$this->assertTrue($eProductPrincipal->notEmpty(), 'les variantes se sont activées');

		foreach(['pro', 'proPrice', 'proPriceInitial', 'proPackaging', 'proStep', 'private', 'privatePrice', 'privatePriceInitial', 'privateStep', 'discountable'] as $property) {

			$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => [$property], $property => NULL], get: ['id' => $id]);

			$this->assertEquals([400, 'property_not_allowed'], [$response['status'], $response['body'][0]['code'] ?? NULL], $property.' seul, en prix commun');

		}

		$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => ['pro', 'proPrice', 'proPriceInitial', 'private', 'privatePrice', 'privatePriceInitial'], 'pro' => TRUE, 'proPrice' => 99.0, 'proPriceInitial' => NULL, 'private' => FALSE, 'privatePrice' => NULL, 'privatePriceInitial' => NULL], get: ['id' => $id]);

		$this->assertEquals([400, 'property_not_allowed'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'le groupe des canaux, en prix commun');

		// Le corps complet tel que GET le rend : le nom s'écrit, le prix relu passe. Un autre prix, que la
		// route n'écrit pas, est refusé depuis le 05/12, au lieu d'être ignoré derrière un 200.
		$body = $this->callApi('GET', 'product/{id}', get: ['id' => $id])['body'];
		$response = $this->callApi('PUT', 'product/{id}', body: ['name' => 'Variante renommée', 'proPrice' => 99.0] + $body, get: ['id' => $id]);

		$this->assertEquals([400, 'property_not_written'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'corps complet, un autre prix commun');

		// Même refus pour la remise, commune à la famille
		$response = $this->callApi('PUT', 'product/{id}', body: ['name' => 'Variante renommée', 'discountable' => FALSE] + $body, get: ['id' => $id]);

		$this->assertEquals([400, 'property_not_written'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'corps complet, une autre remise');

		$response = $this->callApi('PUT', 'product/{id}', body: ['name' => 'Variante renommée'] + $body, get: ['id' => $id]);

		$this->assertEquals([200, 'Variante renommée'], [$response['status'], $response['body']['name'] ?? NULL], 'corps complet, en prix commun');

		$this->assertEquals(15.0, Product::model()->whereId($id)->getValue('proPrice'), 'rien n\'est écrit en prix commun');

		VariantLib::separatePrices($eProductPrincipal);

		$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => ['pro', 'proPrice', 'proPriceInitial', 'private', 'privatePrice', 'privatePriceInitial'], 'pro' => TRUE, 'proPrice' => 21.0, 'proPriceInitial' => NULL, 'private' => FALSE, 'privatePrice' => NULL, 'privatePriceInitial' => NULL], get: ['id' => $id]);

		$this->assertEquals([200, Product::VARIANT, 21.0], [$response['status'], $response['body']['priceMode'] ?? NULL, $response['body']['proPrice'] ?? NULL], 'le groupe des canaux, en prix par variante');

		foreach(['proPackaging', 'proStep', 'privateStep', 'discountable'] as $property) {

			$value = ($property === 'discountable') ? FALSE : NULL;
			$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => [$property], $property => $value], get: ['id' => $id]);

			$this->assertEquals(200, $response['status'], $property.' seul, en prix par variante');

		}

	}

	public function testCreateReadUpdateDelete(): void {

		$create = $this->callApi('POST', 'product', body: $this->getCreateBody());

		$this->assertEquals(201, $create['status']);
		$this->assertEquals('Test API Product', $create['body']['name'] ?? NULL);
		$this->assertEquals(self::VAT, $create['body']['vat'] ?? NULL);
		$this->assertTrue(($create['body']['id'] ?? NULL) > 0);

		$id = $create['body']['id'];

		$read = $this->callApi('GET', 'product/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $read['status']);
		$this->assertEquals('Test API Product', $read['body']['name'] ?? NULL);

		// PUT remplace la totalité des propriétés retournées par ProductLib::getPropertiesUpdate('api')
		// pour ce profil ('other', hors COMPOSITION) : contrairement à getPropertiesCreate(), la liste
		// inclut 'profile'/'distribution'/'pro'/'private' et remplace proPriceDiscount/privatePriceDiscount
		// par proPriceInitial/privatePriceInitial (mapping fait par ProductLib::getPropertiesUpdate() quand
		// $origin === 'api'), et ajoute 'discountable'/'proStep'/'privateStep' (absents de la création).
		$update = $this->callApi('PUT', 'product/{id}', body: [
			'profile' => 'other', 'distribution' => 'production', 'pro' => TRUE, 'private' => FALSE,
			'name' => 'Test API Product 2', 'category' => NULL, 'reference' => NULL, 'unit' => NULL,
			'plant' => NULL, 'variety' => NULL, 'ingredients' => NULL, 'frozen' => NULL, 'packaging' => NULL,
			'allergens' => NULL, 'origin' => NULL, 'additional' => NULL, 'description' => NULL,
			'organic' => 'no', 'qualities' => [],
			'proPrice' => 20.0, 'proPriceInitial' => NULL, 'proPackaging' => NULL, 'proStep' => NULL,
			'privatePrice' => NULL, 'privatePriceInitial' => NULL, 'privateStep' => NULL,
			'vat' => self::VAT,
			'proAccountNumber' => NULL, 'privateAccountNumber' => NULL,
			'discountable' => TRUE
		], get: ['id' => $id]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals('Test API Product 2', $update['body']['name'] ?? NULL);
		$this->assertEquals(20.0, $update['body']['proPrice'] ?? NULL);

		$delete = $this->callApi('DELETE', 'product/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $delete['status']);

		$readAfterDelete = $this->callApi('GET', 'product/{id}', get: ['id' => $id]);

		$this->assertEquals(404, $readAfterDelete['status']);
		$this->assertEquals('not_found', $readAfterDelete['body'][0]['code'] ?? NULL);

	}

	/**
	 * Les refus d'état du socle sur la création, la modification et la suppression rendent la raison que
	 * chaque route déclare (DevObserverUi::apiRoutes()) : une structure sans adresse ne crée pas de produit,
	 * un produit supprimé ne se modifie ni ne se supprime plus (Product::acceptCreate(), acceptWrite(),
	 * acceptDelete()).
	 */
	public function testPreconditionRefusals(): void {

		$preconditions = DevObserverUi::apiRoutes();

		$this->assertTrue($this->eStructure['isLegal'], 'la structure du décor a son adresse');

		// Écrit sur la structure du décor dans la transaction de la méthode, que l'appel relit en base : build() n'y
		// aurait rien vérifié de plus, isLegal découlant des informations légales que la page de la structure enregistre
		\structure\Structure::model()->update($this->eStructure, ['isLegal' => FALSE]);

		$create = $this->callApi('POST', 'product', body: $this->getCreateBody());

		\structure\Structure::model()->update($this->eStructure, ['isLegal' => TRUE]);

		$this->assertEquals(412, $create['status']);
		$this->assertEquals('accept_create', $create['body'][0]['code'] ?? NULL);
		$this->assertEquals($preconditions['POST product']['precondition']['accept_create'], $create['body'][0]['message'] ?? NULL);

		$create = $this->callApi('POST', 'product', body: $this->getCreateBody());

		$this->assertEquals(201, $create['status'], 'le même corps, sur la structure qui a son adresse, crée le produit');

		$id = $create['body']['id'];

		Product::model()->whereId($id)->update(['status' => Product::DELETED]);

		$update = $this->callApi('PUT', 'product/{id}', body: [
			'profile' => 'other', 'distribution' => 'production', 'pro' => TRUE, 'private' => FALSE,
			'name' => 'Test API Product 2', 'category' => NULL, 'reference' => NULL, 'unit' => NULL,
			'plant' => NULL, 'variety' => NULL, 'ingredients' => NULL, 'frozen' => NULL, 'packaging' => NULL,
			'allergens' => NULL, 'origin' => NULL, 'additional' => NULL, 'description' => NULL,
			'organic' => 'no', 'qualities' => [],
			'proPrice' => 20.0, 'proPriceInitial' => NULL, 'proPackaging' => NULL, 'proStep' => NULL,
			'privatePrice' => NULL, 'privatePriceInitial' => NULL, 'privateStep' => NULL,
			'vat' => self::VAT,
			'proAccountNumber' => NULL, 'privateAccountNumber' => NULL,
			'discountable' => TRUE
		], get: ['id' => $id]);

		$this->assertEquals(412, $update['status']);
		$this->assertEquals('accept_update', $update['body'][0]['code'] ?? NULL);
		$this->assertEquals($preconditions['PUT product/{id}']['precondition']['accept_update'], $update['body'][0]['message'] ?? NULL);

		$delete = $this->callApi('DELETE', 'product/{id}', get: ['id' => $id]);

		$this->assertEquals(412, $delete['status']);
		$this->assertEquals('accept_delete', $delete['body'][0]['code'] ?? NULL);
		$this->assertEquals($preconditions['DELETE product/{id}']['precondition']['accept_delete'], $delete['body'][0]['message'] ?? NULL);

	}

	/**
	 * Product_0_1betaApi::getStandalonePropertiesUpdate() groupe chaque canal avec ses prix : un PUT
	 * standalone doit pouvoir mettre à jour un champ hors groupe seul (ici 'name'), sans toucher aux
	 * champs déjà en base (ex. 'proPrice').
	 */
	public function testStandaloneUpdateSingleField(): void {

		$create = $this->callApi('POST', 'product', body: $this->getCreateBody());
		$id = $create['body']['id'];

		$update = $this->callApi('PUT', 'product/{id}', body: [
			'properties' => ['name'],
			'name' => 'Test API Product Renamed Alone'
		], get: ['id' => $id]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals('Test API Product Renamed Alone', $update['body']['name'] ?? NULL);
		// proPrice n'a pas été touché par le PUT standalone (seul 'name' était dans 'properties')
		$this->assertEquals($create['body']['proPrice'] ?? NULL, $update['body']['proPrice'] ?? NULL);

	}

	/** Un taux de TVA se désigne par son libellé : `true` ne prend pas le premier de la liste, qui est le taux 0. */
	public function testVatRejectsABoolean(): void {

		$create = $this->callApi('POST', 'product', body: $this->getCreateBody());
		$id = $create['body']['id'];

		foreach([TRUE, FALSE] as $value) {

			$response = $this->callApi('POST', 'product', body: $this->getCreateBody(['vat' => $value]));

			$this->assertEquals([400, ['Product::vat.input']], [$response['status'], array_column($response['body'], 'code')], 'création avec vat à '.json_encode($value));
			$this->assertEquals([], array_filter(ProductSetting::getVatApi(), fn(string $vat) => str_contains($response['body'][0]['message'] ?? '', $vat) === FALSE), 'le refus nomme chaque taux à envoyer');

			$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => ['vat'], 'vat' => $value], get: ['id' => $id]);

			$this->assertEquals([400, ['Product::vat.input']], [$response['status'], array_column($response['body'], 'code')], 'modification avec vat à '.json_encode($value));
			$this->assertEquals(self::VAT, $this->callApi('GET', 'product/{id}', get: ['id' => $id])['body']['vat'] ?? NULL, 'le taux reste après vat à '.json_encode($value));

		}

		$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => ['vat'], 'vat' => 'FR_VAT_REDUIT'], get: ['id' => $id]);

		$this->assertEquals([200, 'FR_VAT_REDUIT'], [$response['status'], $response['body']['vat'] ?? NULL], 'un libellé de la liste passe toujours');

	}

	/** Un taux null est refusé avant qu'un produit soit construit, et le refus nomme quand même les codes à envoyer. */
	public function testNullVatOnCreateNamesEachCode(): void {

		$response = $this->callApi('POST', 'product', body: $this->getCreateBody(['vat' => NULL]));

		$this->assertEquals([400, ['Product::vat.input']], [$response['status'], array_column($response['body'], 'code')]);
		$this->assertEquals([], array_filter(ProductSetting::getVatApi(), fn(string $vat) => str_contains($response['body'][0]['message'] ?? '', $vat) === FALSE), 'chaque code est nommé');

	}

	/** Le même refus en modification, qui laisse le taux en place. */
	public function testNullVatOnUpdateNamesEachCode(): void {

		$id = $this->callApi('POST', 'product', body: $this->getCreateBody())['body']['id'];

		$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => ['vat'], 'vat' => NULL], get: ['id' => $id]);

		$this->assertEquals([400, ['Product::vat.input']], [$response['status'], array_column($response['body'], 'code')]);
		$this->assertEquals([], array_filter(ProductSetting::getVatApi(), fn(string $vat) => str_contains($response['body'][0]['message'] ?? '', $vat) === FALSE), 'chaque code est nommé');
		$this->assertEquals(self::VAT, $this->callApi('GET', 'product/{id}', get: ['id' => $id])['body']['vat'] ?? NULL, 'le taux reste');

	}

	/** Un taux d'un autre pays est refusé, et le refus ne donne que les taux de la structure avec leur code. */
	public function testVatOfAnotherCountryNamesTheRatesOfTheStructure(): void {

		$create = $this->callApi('POST', 'product', body: $this->getCreateBody());
		$id = $create['body']['id'];

		$expected = [400, 'Product::vat.check', "Choisissez un taux de TVA parmi ceux de votre structure : 0 % (FR_VAT_0), 2,1 % (FR_VAT_PARTICULIER), 5,5 % (FR_VAT_REDUIT), 10 % (FR_VAT_INTERMEDIAIRE), 20 % (FR_VAT_NORMAL)."];

		$response = $this->callApi('POST', 'product', body: $this->getCreateBody(['vat' => 'BE_VAT_REDUIT']));

		$this->assertEquals($expected, [$response['status'], $response['body'][0]['code'] ?? NULL, $response['body'][0]['message'] ?? NULL], 'création');

		$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => ['vat'], 'vat' => 'BE_VAT_REDUIT'], get: ['id' => $id]);

		$this->assertEquals($expected, [$response['status'], $response['body'][0]['code'] ?? NULL, $response['body'][0]['message'] ?? NULL], 'modification');
		$this->assertEquals(self::VAT, $this->callApi('GET', 'product/{id}', get: ['id' => $id])['body']['vat'] ?? NULL, 'le taux reste');

	}

	/**
	 * 'pro' fait partie du groupe du canal pro, dont les trois champs se mettent à jour ensemble : un PUT
	 * standalone qui n'en cite qu'un seul doit être rejeté, cf ModuleApi::validateStandalonePropertiesUpdate().
	 */
	public function testStandaloneUpdateGroupPartialIsRejected(): void {

		$create = $this->callApi('POST', 'product', body: $this->getCreateBody());
		$id = $create['body']['id'];

		$response = $this->callApi('PUT', 'product/{id}', body: [
			'properties' => ['pro'],
			'pro' => FALSE
		], get: ['id' => $id]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('api_error', $response['body'][0]['type'] ?? NULL);
		$this->assertEquals('property_together', $response['body'][0]['code'] ?? NULL);

	}

	/**
	 * Les deux canaux s'écrivent chacun avec ses prix, seul ou avec l'autre, et celui que le corps ne
	 * nomme pas reste tel qu'il est en base.
	 */
	public function testStandaloneUpdateChannelGroups(): void {

		$id = $this->createWithChannels(15.0, 8.0);

		$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => ['pro', 'proPrice', 'proPriceInitial'], 'pro' => TRUE, 'proPrice' => 20.0, 'proPriceInitial' => 25.0], get: ['id' => $id]);

		$this->assertEquals(200, $response['status'], 'le canal pro seul : '.json_encode($response['body']));
		$this->assertEquals(['pro' => TRUE, 'private' => TRUE, 'proPrice' => 20.0, 'privatePrice' => 8.0, 'proPriceInitial' => 25.0], $this->readChannels($id), 'le canal pro écrit, le canal particulier intact');

		$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => ['private', 'privatePrice', 'privatePriceInitial'], 'private' => FALSE, 'privatePrice' => 8.0, 'privatePriceInitial' => NULL], get: ['id' => $id]);

		$this->assertEquals(200, $response['status'], 'le canal particulier seul : '.json_encode($response['body']));
		$this->assertEquals(['pro' => TRUE, 'private' => FALSE, 'proPrice' => 20.0, 'privatePrice' => NULL, 'proPriceInitial' => 25.0], $this->readChannels($id), 'le canal particulier fermé efface son prix, le canal pro intact');

		$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => ['pro', 'proPrice', 'proPriceInitial', 'private', 'privatePrice', 'privatePriceInitial'], 'pro' => FALSE, 'proPrice' => NULL, 'proPriceInitial' => NULL, 'private' => TRUE, 'privatePrice' => 7.0, 'privatePriceInitial' => NULL], get: ['id' => $id]);

		$this->assertEquals(200, $response['status'], 'les deux canaux ensemble : '.json_encode($response['body']));
		$this->assertEquals(['pro' => FALSE, 'private' => TRUE, 'proPrice' => NULL, 'privatePrice' => 7.0, 'proPriceInitial' => NULL], $this->readChannels($id), 'les deux canaux écrits ensemble');

		foreach([['pro', 'proPrice'], ['private', 'privatePriceInitial'], ['proPrice', 'privatePrice']] as $properties) {

			$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => $properties] + array_fill_keys($properties, NULL), get: ['id' => $id]);

			$this->assertEquals([400, 'property_together'], [$response['status'], $response['body'][0]['code'] ?? NULL], implode(', ', $properties).' sans le reste de son canal');

		}

	}

	/**
	 * Le canal que le corps n'écrit pas se lit en base : fermer le seul canal qui a un prix laisse l'autre
	 * ouvert sans prix, et se refuse sans rien écrire, dans les deux sens.
	 */
	public function testStandaloneUpdateChannelKeepsAPrice(): void {

		$id = $this->createWithChannels(NULL, 8.0);

		$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => ['private', 'privatePrice', 'privatePriceInitial'], 'private' => FALSE, 'privatePrice' => NULL, 'privatePriceInitial' => NULL], get: ['id' => $id]);

		$this->assertEquals([400, 'Product::proOrPrivatePrice.empty'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'le canal particulier fermé sans prix pro : '.json_encode($response['body']));
		$this->assertEquals(['pro' => TRUE, 'private' => TRUE, 'proPrice' => NULL, 'privatePrice' => 8.0, 'proPriceInitial' => NULL], $this->readChannels($id), 'rien n\'est écrit');

		$id = $this->createWithChannels(15.0, NULL);

		$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => ['pro', 'proPrice', 'proPriceInitial'], 'pro' => FALSE, 'proPrice' => NULL, 'proPriceInitial' => NULL], get: ['id' => $id]);

		$this->assertEquals([400, 'Product::proOrPrivatePrice.empty'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'le canal pro fermé sans prix particulier : '.json_encode($response['body']));
		$this->assertEquals(['pro' => TRUE, 'private' => TRUE, 'proPrice' => 15.0, 'privatePrice' => NULL, 'proPriceInitial' => NULL], $this->readChannels($id), 'rien n\'est écrit');

		$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => ['private', 'privatePrice', 'privatePriceInitial'], 'private' => TRUE, 'privatePrice' => 10.0, 'privatePriceInitial' => 9.0], get: ['id' => $id]);

		$this->assertEquals([400, 'Product::privatePriceInitial.discount'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'un prix barré inférieur au prix : '.json_encode($response['body']));
		$this->assertEquals(NULL, $this->readChannels($id)['privatePrice'], 'rien n\'est écrit');

	}

	/**
	 * Un prix barré inférieur au prix se refuse avec le message de l'étape `discount`, sur chaque canal.
	 * Sans entrée sous ce nom dans AlertUi, l'appelant ne reçoit que le message générique du cadriciel.
	 */
	public function testDiscountRefusedWithMessage(): void {

		$id = $this->createWithChannels(15.0, 8.0);

		$expected = "Le prix de base doit être plus élevé que le prix remisé";

		foreach([
			'pro' => ['pro' => TRUE, 'proPrice' => 15.0, 'proPriceInitial' => 12.0],
			'private' => ['private' => TRUE, 'privatePrice' => 8.0, 'privatePriceInitial' => 6.0],
		] as $channel => $values) {

			$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => array_keys($values)] + $values, get: ['id' => $id]);

			$this->assertEquals(
				[400, 'Product::'.$channel.'PriceInitial.discount', $expected],
				[$response['status'], $response['body'][0]['code'] ?? NULL, $response['body'][0]['message'] ?? NULL],
				'le prix barré '.$channel.' inférieur au prix : '.json_encode($response['body'])
			);

		}

		$this->assertEquals(['pro' => TRUE, 'private' => TRUE, 'proPrice' => 15.0, 'privatePrice' => 8.0, 'proPriceInitial' => NULL], $this->readChannels($id), 'rien n\'est écrit');

	}

	/**
	 * Une remise qui n'est pas un prix se refuse sur son champ, sans créer de produit : un texte s'écrivait 0, ou
	 * coupé à ses premiers chiffres, un nombre hors des bornes du prix répondait 500, et une cinquième décimale
	 * s'arrondissait. Le canal fermé la refuse aussi, comme il refuse un prix de base illisible.
	 */
	public function testUnreadableDiscountIsRefused(): void {

		$message = "Veuillez indiquer un prix valide pour ce produit.";

		foreach(['private', 'pro'] as $channel) {

			foreach(['zz', '12abc', '12,5,1', '1e400', ' ', [12], TRUE, FALSE, -2000000, '-2000000', 2000000, '12.34567', '1,12345', 12.34567] as $discount) {

				foreach([TRUE, FALSE] as $open) {

					$name = 'Remise '.$channel.' illisible';
					$other = ($channel === 'private') ? 'pro' : 'private';

					$response = $this->callApi('POST', 'product', body: $this->getCreateBody([
						'name' => $name,
						$other => TRUE, $other.'Price' => 30.0,
						$channel => $open, $channel.'Price' => $open ? 20.0 : NULL,
						$channel.'PriceDiscount' => $discount,
					]));

					$case = $channel.', canal '.($open ? 'ouvert' : 'fermé').', '.json_encode($discount).' : '.json_encode($response['body']);

					$this->assertEquals(400, $response['status'], $case);
					$this->assertEquals([['Product::'.$channel.'PriceDiscount.number', $message]], array_map(fn($error) => [$error['code'] ?? NULL, $error['message'] ?? NULL], $response['body']), $case);
					$this->assertEquals(0, Product::model()->whereName($name)->count(), 'rien n\'est créé : '.$case);

				}

			}

		}

	}

	/**
	 * Une remise lisible s'écrit au nombre envoyé, virgule comprise : elle devient le prix, et le prix envoyé, le
	 * prix avant remise. Une remise absente, `null` ou vide n'en est pas une.
	 */
	public function testReadableDiscountIsWritten(): void {

		foreach(['private', 'pro'] as $channel) {

			foreach([
				[12.5, 12.5], [12, 12.0], [0, 0.0], [12.3456, 12.3456], ['12.5', 12.5], ['12,5', 12.5], ['12,3456', 12.3456], ['1 000', 1000.0],
				[NULL, NULL], ['', NULL],
			] as [$discount, $expected]) {

				$response = $this->callApi('POST', 'product', body: $this->getCreateBody([
					'pro' => TRUE, 'proPrice' => 2000.0,
					'private' => TRUE, 'privatePrice' => 2000.0,
					$channel.'PriceDiscount' => $discount,
				]));

				$case = $channel.', '.json_encode($discount).' : '.json_encode($response['body']);

				$this->assertEquals(201, $response['status'], $case);

				$eProduct = Product::model()
					->select(['privatePrice', 'privatePriceInitial', 'proPrice', 'proPriceInitial'])
					->whereId($response['body']['id'])
					->get();

				$other = ($channel === 'private') ? 'pro' : 'private';

				$this->assertEquals([$expected ?? 2000.0, ($expected === NULL) ? NULL : 2000.0], [$eProduct[$channel.'Price'], $eProduct[$channel.'PriceInitial']], $case);
				$this->assertEquals([2000.0, NULL], [$eProduct[$other.'Price'], $eProduct[$other.'PriceInitial']], 'l\'autre canal ne bouge pas : '.$case);

			}

			// Sur un canal fermé, une remise lisible s'oublie sans refus
			$response = $this->callApi('POST', 'product', body: $this->getCreateBody([
				'pro' => TRUE, 'proPrice' => 2000.0,
				'private' => TRUE, 'privatePrice' => 2000.0,
				$channel => FALSE, $channel.'Price' => NULL, $channel.'PriceDiscount' => 12.5,
			]));

			$this->assertEquals([201, NULL, NULL], [$response['status'], $response['body'][$channel.'Price'] ?? NULL, $response['body'][$channel.'PriceInitial'] ?? NULL], $channel.', canal fermé : '.json_encode($response['body']));

		}

	}

	/**
	 * `build()` juge le canal que la liste n'écrit pas sur l'élément chargé. Chargé avant qu'une autre écriture
	 * retire le prix de ce canal, il le croit encore là : ProductLib::update() rejuge la règle sur la ligne
	 * verrouillée, et seulement là où `build()` a construit `proOrPrivatePrice`.
	 */
	public function testChannelRecheckedUnderLock(): void {

		$id = $this->createWithChannels(15.0, 8.0);

		// Sur un élément à jour, `build()` refuse lui-même, avant le Lib
		$fw = new \FailWatch();

		$eProductFresh = ProductLib::getById($id);
		$eProductFresh->build(['pro', 'proPrice', 'proPriceInitial', 'private', 'privatePrice', 'privatePriceInitial'], ['pro' => FALSE, 'proPrice' => NULL, 'proPriceInitial' => NULL, 'private' => TRUE, 'privatePrice' => NULL, 'privatePriceInitial' => NULL], new \PropertyList('update', 'api'));

		$this->assertTrue($fw->has('Product::proOrPrivatePrice.empty'), 'build() refuse deux canaux sans prix : '.json_encode($fw->get()));

		$eProductStale = ProductLib::getById($id);

		// L'écriture concurrente : le canal particulier perd son prix, ce que l'écran accepte tant que le canal pro a le sien
		$eProductOther = ProductLib::getById($id);
		$eProductOther['privatePrice'] = NULL;
		ProductLib::update($eProductOther, ['privatePrice']);

		$fw = new \FailWatch();

		// Comme ModuleApi::update() sur un PUT qui ne nomme qu'un canal : Product::build() construit `proOrPrivatePrice`
		// sous une clé, et le Lib reçoit la liste du corps, sans lui
		$properties = ['pro', 'proPrice', 'proPriceInitial'];
		$eProductStale->build($properties, ['pro' => TRUE, 'proPrice' => NULL, 'proPriceInitial' => NULL], new \PropertyList('update', 'api'));

		$this->assertTrue($fw->ok(), 'build() voit encore le prix particulier : '.json_encode($fw->get()));

		ProductLib::update($eProductStale, $properties);

		$this->assertTrue($fw->has('Product::proOrPrivatePrice.empty'), 'la règle se rejuge sous verrou : '.json_encode($fw->get()));
		$this->assertEquals(['pro' => TRUE, 'private' => TRUE, 'proPrice' => 15.0, 'privatePrice' => NULL, 'proPriceInitial' => NULL], $this->readChannels($id), 'rien n\'est écrit');

		// Sans `proOrPrivatePrice` construit (saisie rapide d'un prix, import), la revérification ne part pas
		$fw = new \FailWatch();

		$eProductQuick = ProductLib::getById($id);
		$eProductQuick->build(['proPrice'], ['proPrice' => NULL], new \PropertyList('update', 'api'));
		ProductLib::update($eProductQuick, ['proPrice']);

		$this->assertTrue($fw->ok(), 'une liste sans proOrPrivatePrice n\'est pas rejugée : '.json_encode($fw->get()));
		$this->assertEquals(NULL, $this->readChannels($id)['proPrice'], 'la saisie rapide écrit comme avant');

	}

	private function createWithChannels(?float $proPrice, ?float $privatePrice): int {

		$create = $this->callApi('POST', 'product', body: $this->getCreateBody(['pro' => TRUE, 'proPrice' => $proPrice, 'private' => TRUE, 'privatePrice' => $privatePrice]));

		$this->assertEquals(201, $create['status'], 'le produit à deux canaux se crée : '.json_encode($create['body']));

		return $create['body']['id'];

	}

	private function readChannels(int $id): array {

		return Product::model()
			->select(['pro', 'private', 'proPrice', 'privatePrice', 'proPriceInitial'])
			->whereId($id)
			->get()
			->extracts(['pro', 'private', 'proPrice', 'privatePrice', 'proPriceInitial']);

	}

	/**
	 * Un panier créé par l'API garde la visibilité qu'on lui a donnée, et la rend en lecture : c'est
	 * elle qui dit si son contenu est communiqué aux clients de la structure, quand l'API, elle, le
	 * rend toujours (cf selling\Item_0_1betaApi). Sur tout autre profil, 'compositionVisibility.check'
	 * la remet à NULL.
	 */
	public function testReadCompositionVisibility(): void {

		$create = $this->callApi('POST', 'product', body: $this->getCreateBody([
			'name' => 'Test API Panier',
			'profile' => 'composition',
			'distribution' => NULL,
			'compositionVisibility' => 'private',
			'pro' => FALSE,
			'private' => TRUE,
			'proPrice' => NULL,
			'privatePrice' => 20.0
		]));

		$this->assertEquals(201, $create['status']);
		$this->assertEquals('private', $create['body']['compositionVisibility'] ?? NULL);

		$read = $this->callApi('GET', 'product/{id}', get: ['id' => $create['body']['id']]);

		$this->assertEquals('private', $read['body']['compositionVisibility'] ?? NULL);

		// Sur un produit ordinaire, la visibilité n'a pas de sens : elle se lit vide
		$other = $this->callApi('POST', 'product', body: $this->getCreateBody());

		$this->assertEquals(201, $other['status']);
		$this->assertTrue(array_key_exists('compositionVisibility', $other['body']));
		$this->assertEquals(NULL, $other['body']['compositionVisibility']);

	}

	/**
	 * Un panier doit dire si son contenu est communiqué aux clients : le formulaire web en fait un champ
	 * requis, et 'compositionVisibility.check' refuse la valeur vide sur ce profil. L'échec porte un
	 * message, faute de quoi l'appelant reçoit un code sans explication et l'écran web un bandeau vide.
	 */
	public function testCreateCompositionRequiresVisibility(): void {

		$response = $this->callApi('POST', 'product', body: $this->getCreateBody([
			'name' => 'Test API Panier sans visibilité',
			'profile' => 'composition',
			'distribution' => NULL,
			'compositionVisibility' => NULL,
			'pro' => FALSE,
			'private' => TRUE,
			'proPrice' => NULL,
			'privatePrice' => 20.0
		]));

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('Product::compositionVisibility.profile', $response['body'][0]['code'] ?? NULL);
		$this->assertTrue(($response['body'][0]['message'] ?? NULL) !== NULL);

	}

	/**
	 * 'compositionVisibility' fait partie de ProductLib::getPropertiesCreate() mais est explicitement
	 * exclu de getPropertiesUpdate() quand $origin === 'api' (ProductLib::getPropertiesUpdate()) :
	 * doit être rejeté en standalone, pas silencieusement accepté.
	 */
	public function testStandaloneUpdateUnknownPropertyIsRejected(): void {

		$create = $this->callApi('POST', 'product', body: $this->getCreateBody());
		$id = $create['body']['id'];

		$response = $this->callApi('PUT', 'product/{id}', body: [
			'properties' => ['compositionVisibility'],
			'compositionVisibility' => 'public'
		], get: ['id' => $id]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('api_error', $response['body'][0]['type'] ?? NULL);
		$this->assertEquals('property_not_allowed', $response['body'][0]['code'] ?? NULL);

	}

	/**
	 * `preparationDays` est une colonne que la ressource ne rend pas, mais connaît : comme un champ lu qui ne
	 * se modifie pas, elle est ignorée dans un corps complet, et refusée comme non modifiable quand elle est
	 * nommée seule dans `properties`, jamais comme une propriété qui n'existe pas.
	 */
	public function testColumnNotRenderedIsKnown(): void {

		$create = $this->callApi('POST', 'product', body: $this->getCreateBody() + ['preparationDays' => 3]);

		$this->assertEquals(201, $create['status'], 'POST');

		$id = $create['body']['id'];

		$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => ['name'], 'name' => 'Courge', 'preparationDays' => 3], get: ['id' => $id]);

		$this->assertEquals(200, $response['status'], 'PUT partiel, dans le corps');

		$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => ['preparationDays'], 'preparationDays' => 3], get: ['id' => $id]);

		$this->assertEquals([400, 'property_not_allowed'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'PUT partiel, nommée');

		$this->assertEquals(NULL, Product::model()->whereId($id)->getValue('preparationDays'), 'rien n\'est écrit');

	}

	/**
	 * stockLast est embarqué en objet complet (balance/quantity), pas juste son id comme toute
	 * propriété déléguée par défaut — cf Product_0_1betaApi::getSelection()/correlation 'stockLast'.
	 */
	public function testStockLastEmbedded(): void {

		$create = $this->callApi('POST', 'product', body: $this->getCreateBody());
		$id = $create['body']['id'];

		$this->assertTrue(array_key_exists('stockLast', $create['body']));
		$this->assertEquals(NULL, $create['body']['stockLast']);

		$eProduct = Product::model()->select('id', 'structure')->whereId($id)->get();
		StockLib::enable($eProduct);
		// set() d'abord : stock démarre à NULL après enable(), un premier increment() dessus
		// calculerait NULL + 12.5 = NULL en SQL (balance/quantity resteraient NULL, cf write()).
		StockLib::set($eProduct, 0.0);
		StockLib::increment($eProduct, 12.5);

		$read = $this->callApi('GET', 'product/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $read['status']);
		$this->assertEquals(12.5, $read['body']['stockLast']['balance'] ?? NULL);
		$this->assertEquals(12.5, $read['body']['stockLast']['quantity'] ?? NULL);

	}

	/**
	 * Un objet JSON n'a pas d'ordre : `stockLast`, que la route n'écrit pas, renvoyé avec ses clés dans un autre
	 * ordre que la lecture, porte la même valeur et passe. Une autre valeur dans le même objet reste refusée.
	 */
	public function testUpdateAcceptsReadObjectInAnyKeyOrder(): void {

		$create = $this->callApi('POST', 'product', body: $this->getCreateBody());
		$id = $create['body']['id'];

		$eProduct = Product::model()->select('id', 'structure')->whereId($id)->get();
		StockLib::enable($eProduct);
		StockLib::set($eProduct, 0.0);
		StockLib::increment($eProduct, 12.5);

		$read = $this->callApi('GET', 'product/{id}', get: ['id' => $id])['body'];

		$this->assertTrue(count($read['stockLast']) > 1, 'la lecture rend un objet de plusieurs clés');

		$body = $read;
		$body['stockLast'] = array_reverse($read['stockLast'], TRUE);

		$this->assertTrue(array_keys($read['stockLast']) !== array_keys($body['stockLast']), 'les clés sont permutées');

		$update = $this->callApi('PUT', 'product/{id}', body: $body, get: ['id' => $id]);

		$this->assertEquals(200, $update['status'], json_encode($update['body']));

		$body['stockLast']['quantity'] = 99.0;

		$refused = $this->callApi('PUT', 'product/{id}', body: $body, get: ['id' => $id]);

		$this->assertEquals([400, 'property_not_written'], [$refused['status'], $refused['body'][0]['code'] ?? NULL]);

	}

	/**
	 * Un produit lu puis renvoyé tel quel s'enregistre et se relit à l'identique, qu'il accepte ou non les remises. La
	 * lecture ne rendait pas `discountable`, que la modification exige.
	 */
	public function testReadBodyIsWrittenBack(): void {

		$id = $this->callApi('POST', 'product', body: $this->getCreateBody())['body']['id'];
		$get = ['id' => $id];

		foreach([FALSE, TRUE] as $discountable) {

			$read = $this->callApi('GET', 'product/{id}', get: $get)['body'];

			$this->assertEquals(['discountable' => ($discountable === FALSE)], array_intersect_key($read, ['discountable' => TRUE]), 'la remise enregistrée est lue');

			$update = $this->callApi('PUT', 'product/{id}', body: $read, get: $get);

			$this->assertEquals([200, $read], [$update['status'], $update['body']], 'le corps relu : '.json_encode($update['body']));
			$this->assertEquals($read, $this->callApi('GET', 'product/{id}', get: $get)['body'], 'et sa relecture');

			$update = $this->callApi('PUT', 'product/{id}', body: ['discountable' => $discountable] + $read, get: $get);

			$this->assertEquals([200, ['discountable' => $discountable] + $read], [$update['status'], ['discountable' => $update['body']['discountable'] ?? NULL] + $update['body']], 'la remise changée, et elle seule : '.json_encode($update['body']));
			$this->assertEquals($discountable, Product::model()->whereId($id)->getValue('discountable'));

		}

	}

	/** La création n'écrit pas la remise : elle refuse de la couper, et admet la valeur que le produit reçoit. */
	public function testCreateRefusesDiscountable(): void {

		$response = $this->callApi('POST', 'product', body: $this->getCreateBody(['discountable' => FALSE]));

		$this->assertEquals([400, 'property_not_written'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'une remise coupée à la création');

		$response = $this->callApi('POST', 'product', body: $this->getCreateBody(['discountable' => TRUE]));

		$this->assertEquals([201, TRUE], [$response['status'], $response['body']['discountable'] ?? NULL], 'la remise que reçoit le produit');

	}

	/** La remise d'un produit ne se lit ni ne s'écrit depuis une autre structure, seul, en liste ou par une modification. */
	public function testDiscountableStaysInItsStructure(): void {

		$id = $this->callApi('POST', 'product', body: $this->getCreateBody())['body']['id'];
		$idForeign = $this->callApi('POST', 'product', body: $this->getCreateBody(['name' => 'Produit étranger']))['body']['id'];

		// Changé de structure en direct : une clé n'écrit que dans la sienne, et le cas éprouve qu'on ne l'atteint pas
		Product::model()->whereId($idForeign)->update(['structure' => new \structure\Structure(['id' => \structure\FixtureLib::F2])]);

		$this->assertEquals(\structure\FixtureLib::F2, Product::model()->select(['structure'])->whereId($idForeign)->get()['structure']['id']);

		$list = $this->callApi('GET', 'productList', get: ['ids' => [$id, $idForeign]]);

		$this->assertEquals([200, [$id => TRUE]], [$list['status'], array_column($list['body']['list'] ?? [], 'discountable', 'id')], 'le sien, et lui seul');
		$this->assertEquals(404, $this->callApi('GET', 'product/{id}', get: ['id' => $idForeign])['status'], 'lecture');
		$this->assertEquals(404, $this->callApi('PUT', 'product/{id}', body: ['properties' => ['discountable'], 'discountable' => FALSE], get: ['id' => $idForeign])['status'], 'modification');
		$this->assertEquals(TRUE, Product::model()->whereId($idForeign)->getValue('discountable'), 'rien n\'est écrit');

	}

	/**
	 * Un champ que le type du produit ne porte pas (la variété, l'espèce ou les labels d'un produit « autre ») se
	 * refuse sous une clé quand une modification y poste une valeur, au lieu de l'écrire à vide derrière un 200.
	 * Chaque champ est envoyé à son tour dans le corps complet relu, les autres à leur valeur lue ; `distribution`
	 * sur une prestation, seul type modifiable par l'API qui n'en a pas (`compositionVisibility` ne se modifie pas par
	 * l'API). Un champ envoyé vide passe, le même champ s'écrit sur un type qui le porte, la valeur enregistrée passe
	 * quand l'envoi change le type, et l'écran, qui ne montre pas le champ, n'est pas jugé.
	 */
	public function testOutOfProfileValueRefusedOnUpdate(): void {

		$ePlant = \plant\Plant::model()
			->select('id')
			->whereStructure($this->eStructure)
			->get();

		$this->assertTrue($ePlant->notEmpty(), 'la structure du décor a une espèce');

		$id = $this->callApi('POST', 'product', body: $this->getCreateBody())['body']['id'];
		$body = $this->callApi('GET', 'product/{id}', get: ['id' => $id])['body'];

		$response = $this->callApi('PUT', 'product/{id}', body: $body, get: ['id' => $id]);
		$this->assertEquals(200, $response['status'], 'le corps relu passe : '.json_encode($response['body']));

		$values = [
			'origin' => 'Drôme', 'ingredients' => 'Farine', 'allergens' => 'Gluten', 'organic' => 'yes',
			'qualities' => [Product::IGP], 'packaging' => 'Barquette', 'frozen' => TRUE, 'variety' => 'Cerise', 'plant' => $ePlant['id']
		];

		$this->assertEquals(9, count($values));

		$read = function() use ($id): array {

			$eProduct = Product::model()
				->select(['origin', 'ingredients', 'allergens', 'organic', 'qualities', 'packaging', 'frozen', 'variety', 'plant'])
				->whereId($id)
				->get();

			return ['qualities' => $eProduct['qualities']->get(), 'plant' => $eProduct['plant']->empty() ? NULL : $eProduct['plant']['id']] + $eProduct->extracts(['origin', 'ingredients', 'allergens', 'organic', 'packaging', 'frozen', 'variety']);

		};

		$before = $read();

		foreach($values as $property => $value) {

			$response = $this->callApi('PUT', 'product/{id}', body: [$property => $value] + $body, get: ['id' => $id]);

			$this->assertEquals([400, 'Product::'.$property.'.unavailable'], [$response['status'], $response['body'][0]['code'] ?? NULL], $property.' sur un produit autre : '.json_encode($response['body']));
			$this->assertTrue(($response['body'][0]['message'] ?? '') !== '', $property.' : le refus porte un message');

		}

		$this->assertEquals($before, $read(), 'rien n\'est écrit');

		// Vide, comme le message le demande : la valeur vide d'`organic` est `no`, et null passait déjà
		$response = $this->callApi('PUT', 'product/{id}', body: ['organic' => NULL, 'variety' => NULL, 'plant' => NULL] + $body, get: ['id' => $id]);

		$this->assertEquals(200, $response['status'], 'les champs envoyés vides : '.json_encode($response['body']));
		$this->assertEquals('no', Product::model()->whereId($id)->getValue('organic'));

		$create = $this->callApi('POST', 'product', body: $this->getCreateBody(['profile' => 'service', 'distribution' => NULL, 'name' => 'Visite']));
		$this->assertEquals(201, $create['status'], 'une prestation : '.json_encode($create['body']));

		$idService = $create['body']['id'];
		$bodyService = $this->callApi('GET', 'product/{id}', get: ['id' => $idService])['body'];

		$response = $this->callApi('PUT', 'product/{id}', body: ['distribution' => 'production'] + $bodyService, get: ['id' => $idService]);

		$this->assertEquals([400, 'Product::distribution.unavailable'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'distribution sur une prestation : '.json_encode($response['body']));
		$this->assertEquals(NULL, Product::model()->whereId($idService)->getValue('distribution'), 'rien n\'est écrit');

		// Le contrôle sait laisser passer : un produit d'origine végétale porte une variété
		$idPlant = $this->callApi('POST', 'product', body: $this->getCreateBody(['profile' => 'plant', 'name' => 'Tomate']))['body']['id'];

		$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => ['variety'], 'variety' => 'Cerise'], get: ['id' => $idPlant]);

		$this->assertEquals([200, 'Cerise'], [$response['status'], $response['body']['variety'] ?? NULL], 'la variété d\'une tomate : '.json_encode($response['body']));

		// La variété enregistrée, renvoyée telle quelle avec un autre type, passe et se vide
		$bodyPlant = $this->callApi('GET', 'product/{id}', get: ['id' => $idPlant])['body'];
		$bodyPlant['profile'] = 'food';

		$response = $this->callApi('PUT', 'product/{id}', body: ['variety' => 'CERISE'] + $bodyPlant, get: ['id' => $idPlant]);

		$this->assertEquals([400, 'Product::variety.unavailable'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'la variété enregistrée, écrite autrement : '.json_encode($response['body']));
		$this->assertEquals('Cerise', Product::model()->whereId($idPlant)->getValue('variety'), 'rien n\'est écrit');

		$response = $this->callApi('PUT', 'product/{id}', body: $bodyPlant, get: ['id' => $idPlant]);

		$this->assertEquals(200, $response['status'], 'la tomate devient un produit transformé : '.json_encode($response['body']));
		$this->assertEquals(['profile' => 'food', 'variety' => NULL], Product::model()->select(['profile', 'variety'])->whereId($idPlant)->get()->extracts(['profile', 'variety']), 'la variété se vide avec le type');

		// L'écran ne montre pas le champ et poste ce qu'il veut : il n'est pas jugé
		$fw = new \FailWatch();

		$eProduct = ProductLib::getById($id);
		$eProduct->build(['variety'], ['variety' => 'Cerise'], new \PropertyList('update'));

		$this->assertTrue($fw->ok(), 'l\'écran n\'est pas refusé : '.json_encode($fw->get()));
		$this->assertEquals(NULL, $eProduct['variety'], 'et la variété reste vide');

	}

	/**
	 * La création juge les mêmes champs que la modification : chacun des onze, envoyé à son tour sur un type qui ne
	 * l'a pas (un produit « autre », une prestation pour `distribution`), se refuse, et rien ne se crée. Le même corps,
	 * le champ vide, se crée.
	 */
	public function testOutOfProfileValueRefusedOnCreate(): void {

		$ePlant = \plant\Plant::model()
			->select('id')
			->whereStructure($this->eStructure)
			->get();

		$this->assertTrue($ePlant->notEmpty(), 'la structure du décor a une espèce');

		$cases = [
			'origin' => ['other', 'Drôme'], 'ingredients' => ['other', 'Farine'], 'allergens' => ['other', 'Gluten'],
			'organic' => ['other', 'yes'], 'qualities' => ['other', [Product::IGP]], 'packaging' => ['other', 'Barquette'],
			'frozen' => ['other', TRUE], 'variety' => ['other', 'Cerise'], 'plant' => ['other', $ePlant['id']],
			'compositionVisibility' => ['other', 'public'], 'distribution' => ['service', 'production']
		];

		$this->assertEquals(11, count($cases));

		$name = 'Produit hors type';

		foreach($cases as $property => [$profile, $value]) {

			$override = ['name' => $name, 'profile' => $profile] + (($profile === 'service') ? ['distribution' => NULL] : []);

			$response = $this->callApi('POST', 'product', body: [$property => $value] + $this->getCreateBody($override));

			$this->assertEquals([400, 'Product::'.$property.'.unavailable'], [$response['status'], $response['body'][0]['code'] ?? NULL], $property.' à la création : '.json_encode($response['body']));

		}

		$this->assertEquals(0, Product::model()->whereStructure($this->eStructure)->whereName($name)->count(), 'rien ne se crée');

		$response = $this->callApi('POST', 'product', body: $this->getCreateBody(['name' => $name, 'profile' => 'service', 'distribution' => NULL]));

		$this->assertEquals(201, $response['status'], 'le même corps, champ vide : '.json_encode($response['body']));

	}

	/**
	 * La référence s'enregistre en capitales, comme à l'écran (Product::checkReference() n'admet qu'elles), et la
	 * documentation le dit : ce n'est pas une valeur écrite autrement qu'envoyée par erreur.
	 */
	public function testReferenceReadInCapitals(): void {

		$id = $this->callApi('POST', 'product', body: $this->getCreateBody())['body']['id'];

		$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => ['reference'], 'reference' => 'ab-12'], get: ['id' => $id]);

		$this->assertEquals([200, 'AB-12'], [$response['status'], $response['body']['reference'] ?? NULL], json_encode($response['body']));
		$this->assertEquals('AB-12', Product::model()->whereId($id)->getValue('reference'));

	}

	/**
	 * Les deux règles des canaux, un prix sur un canal ouvert et un seul canal pour un produit composé, ne sont pas des
	 * champs du corps : un corps complet ne les porte pas, et elles refusent toujours. Un client qui les envoie encore
	 * n'est pas refusé pour autant.
	 */
	public function testChannelRulesAreNotBodyFields(): void {

		$create = $this->callApi('POST', 'product', body: $this->getCreateBody());

		$this->assertEquals(201, $create['status'], 'la création sans les deux règles : '.json_encode($create['body']));

		$id = $create['body']['id'];
		$body = $this->callApi('GET', 'product/{id}', get: ['id' => $id])['body'];

		$response = $this->callApi('PUT', 'product/{id}', body: ['proPrice' => NULL] + $body, get: ['id' => $id]);

		$this->assertEquals([400, 'Product::proOrPrivatePrice.empty'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'le canal pro ouvert sans prix : '.json_encode($response['body']));
		$this->assertEquals(15.0, Product::model()->whereId($id)->getValue('proPrice'), 'rien n\'est écrit');

		$response = $this->callApi('POST', 'product', body: $this->getCreateBody([
			'name' => 'Panier à deux canaux',
			'profile' => 'composition',
			'distribution' => NULL,
			'compositionVisibility' => 'public',
			'private' => TRUE,
			'privatePrice' => 20.0
		]));

		$this->assertEquals([400, 'Product::proOrPrivate.check'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'un produit composé sur les deux canaux : '.json_encode($response['body']));

		// Le canal en trop se dit avant le prix qui manque au second canal
		$response = $this->callApi('POST', 'product', body: $this->getCreateBody([
			'name' => 'Panier à deux canaux sans second prix',
			'profile' => 'composition',
			'distribution' => NULL,
			'compositionVisibility' => 'public',
			'private' => TRUE,
			'privatePrice' => NULL
		]));

		$this->assertEquals([400, 'Product::proOrPrivate.check'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'un produit composé sur les deux canaux, sans prix particulier : '.json_encode($response['body']));

		$response = $this->callApi('POST', 'product', body: $this->getCreateBody(['proOrPrivate' => NULL, 'proOrPrivatePrice' => NULL]));

		$this->assertEquals(201, $response['status'], 'les deux clés envoyées comme avant : '.json_encode($response['body']));

		$response = $this->callApi('PUT', 'product/{id}', body: $body + ['proOrPrivatePrice' => NULL], get: ['id' => $id]);

		$this->assertEquals(200, $response['status'], 'et dans un corps complet : '.json_encode($response['body']));

	}

	public function testNotFound(): void {

		$response = $this->callApi('GET', 'product/{id}', get: ['id' => 999999999]);

		$this->assertEquals(404, $response['status']);
		$this->assertEquals('api_error', $response['body'][0]['type'] ?? NULL);
		$this->assertEquals('not_found', $response['body'][0]['code'] ?? NULL);

	}

	public function testValidationError(): void {

		// profile 'other' requiert 'distribution' (Product::build(), callback 'distribution.prepare')
		$response = $this->callApi('POST', 'product', body: $this->getCreateBody(['distribution' => NULL]));

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('resource_error', $response['body'][0]['type'] ?? NULL);

	}

	/**
	 * La correlation 'vignette' doit rendre une URL du bon média : un ProductVignetteUi mal choisi
	 * (ToolVignetteUi n'a ni le même répertoire ni les mêmes formats) produit une URL vers un fichier
	 * qui n'existe pas, sans que rien ne le signale.
	 */
	public function testVignetteUrl(): void {

		$productId = $this->callApi('POST', 'product', body: $this->getCreateBody())['body']['id'];

		$image = new \Imagick();
		$image->newImage(600, 600, new \ImagickPixel('#4a7c2f'));
		$image->setImageFormat('jpeg');
		$content = base64_encode($image->getImageBlob());
		$image->clear();

		$this->callApi('PUT', 'product/{id}/vignette', get: ['id' => $productId], body: ['content' => $content]);

		$response = $this->callApi('GET', 'product/{id}', get: ['id' => $productId]);

		$this->assertEquals(200, $response['status']);
		$this->assertTrue(str_contains($response['body']['vignette'], 'product-vignette/'));

	}

	/** L'unité et l'origine de vente enregistrées, que leurs étapes refusent, se renvoient telles quelles. */
	public function testTheReadUnitAndDistribution(): void {

		$create = $this->callApi('POST', 'product', body: $this->getCreateBody(['name' => 'Produit relu '.uniqid()]));
		$get = ['id' => $create['body']['id']];
		$put = fn(array $changes): array => $this->callApi('PUT', 'product/{id}', body: $changes + $this->callApi('GET', 'product/{id}', get: $get)['body'], get: $get);

		$eUnitForeign = Unit::model()
			->select('id')
			->whereStructure('!=', $this->eStructure)
			->whereStructure('!=', NULL)
			->get();

		if($this->assertTrue($eUnitForeign->notEmpty(), 'la base porte une unité d\'une autre structure') === FALSE) {
			return;
		}

		// Par le modèle : le produit porte une unité que sa structure n'a pas, et aucune origine de vente
		Product::model()->update(new Product($get), ['unit' => $eUnitForeign, 'distribution' => NULL]);

		$response = $put(['description' => '<p>Relu</p>']);

		$this->assertEquals([200, $eUnitForeign['id'], NULL], [$response['status'], $response['body']['unit'] ?? NULL, $response['body']['distribution'] ?? NULL], json_encode($response['body']));

		// Le type change, l'origine de vente se juge avec lui
		$response = $put(['profile' => Product::PLANT]);

		$this->assertEquals(400, $response['status'], json_encode($response['body']));
		$this->assertTrue(in_array('Product::distribution.profile', array_column($response['body'], 'code')), json_encode($response['body']));

		$response = $put(['unit' => 0]);

		$this->assertEquals([400, ['Product::unit.check']], [$response['status'], array_column($response['body'], 'code')], 'une autre unité inconnue');

		$this->assertEquals(200, $put(['distribution' => Product::PRODUCTION])['status']);

		$response = $put(['distribution' => NULL]);

		$this->assertEquals([400, ['Product::distribution.profile']], [$response['status'], array_column($response['body'], 'code')], 'l\'origine enregistrée ne se retire pas');

	}

	/** Un produit retiré de la vente aux professionnels garde le prix qu'il avait. */
	public function testTheReadProductKeepsItsPrice(): void {

		$create = $this->callApi('POST', 'product', body: $this->getCreateBody(['name' => 'Produit retiré '.uniqid(), 'private' => TRUE, 'privatePrice' => 4.0]));
		$get = ['id' => $create['body']['id']];
		$put = fn(array $changes): array => $this->callApi('PUT', 'product/{id}', body: $changes + $this->callApi('GET', 'product/{id}', get: $get)['body'], get: $get);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));

		// Par le modèle : la route efface le prix avec le canal
		Product::model()->update(new Product($get), ['pro' => FALSE]);

		$response = $put(['additional' => 'Relu']);
		$this->assertEquals([200, FALSE, 15.0], [$response['status'], $response['body']['pro'] ?? NULL, (float)($response['body']['proPrice'] ?? 0)], json_encode($response['body']));

		$response = $put(['proPrice' => 16.0]);
		$this->assertEquals([400, ['Product::proPrice.unavailable']], [$response['status'], array_column($response['body'], 'code')], 'un autre prix se refuse encore');

		$response = $put(['pro' => TRUE]);
		$this->assertEquals([200, 15.0], [$response['status'], (float)($response['body']['proPrice'] ?? 0)], json_encode($response['body']));

		$response = $put(['pro' => FALSE]);
		$this->assertEquals([200, NULL], [$response['status'], $response['body']['proPrice'] ?? NULL], 'le canal se ferme, le prix s\'efface');

		$eProduct = ProductLib::getById($get['id']);
		$eProduct['proPrice'] = 15.0;

		$eProduct->build(['proPrice'], ['proPrice' => 15.0], new \PropertyList('update'));
		$this->assertEquals(NULL, $eProduct['proPrice'], 'l\'écran l\'efface, comme avant');

	}

	/** Un produit retiré de la vente aux particuliers garde le prix qu'il avait. */
	public function testTheReadProductKeepsItsPrivatePrice(): void {

		$create = $this->callApi('POST', 'product', body: $this->getCreateBody(['name' => 'Produit retiré '.uniqid(), 'private' => TRUE, 'privatePrice' => 4.0]));
		$get = ['id' => $create['body']['id']];
		$put = fn(array $changes): array => $this->callApi('PUT', 'product/{id}', body: $changes + $this->callApi('GET', 'product/{id}', get: $get)['body'], get: $get);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));

		// Par le modèle : la route efface le prix avec le canal
		Product::model()->update(new Product($get), ['private' => FALSE]);

		$response = $put(['additional' => 'Relu']);
		$this->assertEquals([200, FALSE, 4.0], [$response['status'], $response['body']['private'] ?? NULL, (float)($response['body']['privatePrice'] ?? 0)], json_encode($response['body']));

		$response = $put(['privatePrice' => 5.0]);
		$this->assertEquals([400, ['Product::privatePrice.unavailable']], [$response['status'], array_column($response['body'], 'code')], 'un autre prix se refuse encore');

		$response = $put(['private' => TRUE]);
		$this->assertEquals([200, 4.0], [$response['status'], (float)($response['body']['privatePrice'] ?? 0)], json_encode($response['body']));

		$response = $put(['private' => FALSE]);
		$this->assertEquals([200, NULL], [$response['status'], $response['body']['privatePrice'] ?? NULL], 'le canal se ferme, le prix s\'efface');

		$eProduct = ProductLib::getById($get['id']);
		$eProduct['privatePrice'] = 4.0;

		$eProduct->build(['privatePrice'], ['privatePrice' => 4.0], new \PropertyList('update'));
		$this->assertEquals(NULL, $eProduct['privatePrice'], 'l\'écran l\'efface, comme avant');

	}

}
?>
