<?php
namespace product;

require_once __DIR__.'/../../structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../main/main/test/ListPressFixture.php';
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Les produits et les variantes d'un produit au téléphone : un rang garde sur deux lignes ce que le bureau étale en
 * colonnes, et chaque geste reste à qui en a le droit.
 *
 * L'écran se rend sur ce que sa page prépare, et un cas ne lit que ce que le téléphone montre (`PhoneFixture`). Le rendu
 * à 360 px, le glissé et le déplacement d'une variante se jugent dans Chrome.
 *
 * Lancement : dev/test package=product file=PhoneProduct
 */
class PhoneProductTest extends \catalog\CatalogFixtureTest {

	use \main\ListPressFixture;
	use \main\PhoneFixture;
	use \structure\PageReplayFixture;

	const ADMIN = 'decor.f1.admin@example.org';

	protected function getTransactionModel(): \ModuleModel {
		return new ProductModel();
	}

	public function setUp(): void {

		parent::setUp();

		$this->setProPriceInput(Configuration::EXCLUDING);

	}

	// La base des prix pro et le membre inventé sont des mémoires du processus : ils suivraient les fichiers suivants
	public function tearDown(): void {

		ConfigurationLib::forget($this->eStructure);
		\structure\MemberLib::clearCache();
		$this->setAdminOnline();

		parent::tearDown();

	}

	/* ---------- La liste ---------- */

	/** La tête nomme une fois ce que chaque rang porte, et trie par le nom et par le stock, comme le bureau. */
	public function testTheHeadNamesWhatTheRowsCarry(): void {

		$this->createProduct('zz Carottes');
		$eProductTracked = $this->createProduct('zz Tomates', ['origin' => 'Drôme']);
		$this->setStock($eProductTracked, 12.5);

		$document = $this->getPhoneDocument($this->renderList('zz'));

		$this->assertEquals([['Nom', 'Unité · Stock · Origine', 'Particulier TTC', 'Pro HT']], $this->getHeads($document), 'la tête nomme les deux lignes du rang et la base de chaque prix');

		$this->assertEquals(['zz Carottes kg', '3,00 €', '2,00 €'], $this->readRow($this->getRow($document, $this->findProduct('zz Carottes'))), 'le rang d\'un produit sans stock ni origine');
		$this->assertEquals(['zz Tomates kg · 12,5 · Drôme', '3,00 €', '2,00 €'], $this->readRow($this->getRow($document, $eProductTracked)), 'l\'unité, le stock et l\'origine sous le nom');

		$sorts = [];

		foreach($document->querySelectorAll('thead a') as $link) {
			parse_str(parse_url($link->getAttribute('href'), PHP_URL_QUERY), $query);
			$sorts[$this->getPhoneText($link)] = rtrim($query['sort'], '-');
		}

		$this->assertEquals(['Nom' => 'name', 'Stock' => 'stock'], $sorts, 'les tris du bureau restent au téléphone');

	}

	public function testAResoldProductSaysItAfterItsName(): void {

		$eProduct = $this->createProduct('zz Carottes', ['distribution' => Product::RESALE]);
		$row = $this->getRow($this->getPhoneDocument($this->renderList('zz')), $eProduct);

		// Le texte tel qu'il s'enchaîne : readRow() poserait lui-même un blanc entre le nom et la marque
		$this->assertEquals('zz Carottes Achat-revente', $this->getPhoneText($row->querySelector('.util-list-subject')), 'la marque ne se colle pas au nom');

	}

	/** Un public à qui le produit n'est pas vendu, un prix déduit de l'autre public et une promotion se lisent sur le rang. */
	public function testAPriceSaysWhereItComesFrom(): void {

		$cases = [
			'zz Potimarron, fermé aux particuliers' => [['private' => FALSE, 'privatePrice' => NULL], ['', NULL], ['2,00 €', 'proPrice']],
			'zz Fraises, sans prix pro' => [['proPrice' => NULL], ['3,00 €', 'privatePrice'], ['2,84 €', 'proPrice']],
			'zz Radis, en promotion' => [['privatePriceInitial' => 4.0, 'proPriceInitial' => 2.5], ['4,00 € 3,00 €', 'privatePrice'], ['2,50 € 2,00 €', 'proPrice']],
		];

		foreach($cases as $name => [$properties]) {
			$this->createProduct($name, $properties);
		}

		$document = $this->getPhoneDocument($this->renderList('zz'));

		foreach($cases as $name => [, $private, $pro]) {

			[, $cellPrivate, $cellPro] = $this->getCells($this->getRow($document, $this->findProduct($name)));

			$this->assertEquals($private, $this->readPrice($cellPrivate), $name.' : le prix particulier et ce qu\'il corrige');
			$this->assertEquals($pro, $this->readPrice($cellPro), $name.' : le prix pro');

		}

	}

	/**
	 * Une structure qui saisit ses prix pro toutes taxes comprises les lit ainsi, et la tête le dit. Un produit sans taux de
	 * TVA connu garde son prix hors taxes, et son rang est seul à l'écrire.
	 */
	public function testAPriceOutsideTheHeadBaseSaysSo(): void {

		$this->setProPriceInput(Configuration::INCLUDING);

		$this->createProduct('zz Carottes');
		$this->createProduct('zz Radis', ['proPriceInitial' => 2.5024]);
		$this->createProduct('zz Tomates', ['vat' => ProductSetting::VAT_UNKNOWN]);

		$document = $this->getPhoneDocument($this->renderList('zz'));

		$this->assertEquals([['Nom', 'Unité', 'Particulier TTC', 'Pro TTC']], $this->getHeads($document), 'la tête porte la base de saisie');
		$this->assertEquals('2,11 €', $this->readRow($this->getRow($document, $this->findProduct('zz Carottes')))[2], '2 € hors taxes à 5,5 %');
		$this->assertEquals('2,64 € 2,11 €', $this->readRow($this->getRow($document, $this->findProduct('zz Radis')))[2], 'le prix de base d\'une promotion est dans la même base que le prix du moment');
		$this->assertEquals('2,00 € HT', $this->readRow($this->getRow($document, $this->findProduct('zz Tomates')))[2], 'le prix qui s\'écarte de la tête dit sa base');

	}

	/** Un stock épuisé se lit zéro, un stock illimité « Illimité », et un produit dont le stock n'est pas suivi n'en dit rien. */
	public function testAnEmptyStockIsNotAnUntrackedOne(): void {

		$this->createProduct('zz Carottes');

		$eProductEmpty = $this->createProduct('zz Tomates');
		$this->setStock($eProductEmpty, 0.0);

		$eProductUnlimited = $this->createProduct('zz Radis');
		$this->setStock($eProductUnlimited, NULL);

		$document = $this->getPhoneDocument($this->renderList('zz'));

		$this->assertEquals('zz Carottes kg', $this->readRow($this->getRow($document, $this->findProduct('zz Carottes')))[0], 'sans suivi, le rang ne parle pas de stock');
		$this->assertEquals('zz Tomates kg · 0', $this->readRow($this->getRow($document, $eProductEmpty))[0], 'une rupture se lit');
		$this->assertEquals('zz Radis kg · Illimité', $this->readRow($this->getRow($document, $eProductUnlimited))[0], 'un stock illimité aussi');

	}

	/** L'origine et le complément se lisent tels qu'ils ont été saisis, une balise comprise. */
	public function testWhatIsTypedIsReadAsText(): void {

		$eProduct = $this->createProduct('zz Carottes', ['origin' => 'Drôme <b>nord</b>', 'additional' => '"Fanes" & <i>terre</i>']);

		$document = $this->getPhoneDocument($this->renderList('zz'));

		$this->assertEquals('zz Carottes kg · Drôme <b>nord</b> · "Fanes" & <i>terre</i>', $this->readRow($this->getRow($document, $eProduct))[0], 'aucune balise saisie n\'agit sur la page');

	}

	/** Une famille en prix par variante ne montre aucun prix, chaque variante montre le sien, et l'origine se lit une fois. */
	public function testAVariantShowsItsOwnPrice(): void {

		[$eProductPrincipal, $eProductFirst, $eProductSecond] = $this->createFamily(Product::VARIANT, ['origin' => 'Drôme'], ['privatePrice' => 5.0, 'proPrice' => 4.0]);

		$document = $this->getPhoneDocument($this->renderList('zz', $eProductPrincipal));

		$this->assertEquals(['zz Œufs Drôme · 2 variantes', '', ''], $this->readRow($this->getRow($document, $eProductPrincipal)), 'la famille porte l\'origine et le nombre de ses variantes');
		$this->assertEquals(['zz Boite de 6 kg', '3,00 €', '2,00 €'], $this->readRow($this->getRow($document, $eProductFirst)), 'la première variante, sans redire l\'origine');
		$this->assertEquals(['zz Boite de 12 kg', '5,00 €', '4,00 €'], $this->readRow($this->getRow($document, $eProductSecond)), 'la seconde à son prix');
		$this->assertEquals('privatePrice', $this->readPrice($this->getCells($this->getRow($document, $eProductSecond))[1])[1], 'qui se corrige sur le rang');

	}

	/** En prix commun, chaque variante redit le prix de sa famille, sans saisie : le produit n'y garderait pas une valeur envoyée. */
	public function testASharedPriceReadsOnEveryVariant(): void {

		[$eProductPrincipal, $eProductFirst, $eProductSecond] = $this->createFamily(Product::SHARED);

		$document = $this->getPhoneDocument($this->renderList('zz', $eProductPrincipal));

		foreach(['la famille' => $eProductPrincipal, 'la première variante' => $eProductFirst, 'la seconde' => $eProductSecond] as $label => $eProduct) {

			[, $private, $pro] = $this->getCells($this->getRow($document, $eProduct));

			$this->assertEquals(['3,00 €', NULL], $this->readPrice($private), $label.' : le prix particulier commun');
			$this->assertEquals(['2,00 €', NULL], $this->readPrice($pro), $label.' : le prix pro commun');

		}

	}

	/** Les rangs que « 2 variantes » demande au serveur sont ceux que la page rend quand son adresse porte la famille ouverte. */
	public function testUnfoldedRowsAreTheRowsOfThePage(): void {

		[$eProductPrincipal, $eProductFirst] = $this->createFamily(Product::VARIANT);
		$this->setStock($this->createProduct('zz Tomates'), 3.0);
		$this->setStock($eProductFirst, 8.0);

		$html = $this->renderList('zz', $eProductPrincipal);

		$this->assertIdleRows(0, 2, $html, 'la famille et le produit se cochent, les variantes suivent la famille');

		$served = $this->getServedDocument($html);
		$link = $served->querySelector('[data-ajax^="/product/variant:list"]');

		$this->assertTrue($link !== NULL, 'la famille porte le lien qui la déplie');

		parse_str(parse_url($link->getAttribute('data-ajax'), PHP_URL_QUERY), $address);

		$data = $this->replay('product/variant', 'list', $address);
		$rows = $this->getServedDocument('<table>'.new ProductUi()->getListVariants($data->eStructure, $data->cProductVariant, $data->displayStock, $data->displayColumn).'</table>')->querySelectorAll('tr');

		$this->assertEquals(2, $rows->length, 'une ligne par variante');

		foreach($rows as $row) {

			$rowServed = $served->getElementById($row->id);

			$this->assertTrue($rowServed !== NULL, 'la page rend aussi le rang '.$row->id);
			$this->assertEquals($this->getPhoneText($rowServed), $this->getPhoneText($row), 'le même rang, dans la page et dans la réponse');
			$this->assertEquals($rowServed->children->length, $row->children->length, 'avec les mêmes cellules');

		}

	}

	/** Le rang et son plateau portent les gestes du gestionnaire, et aucun pour qui consulte les produits. */
	public function testARowOffersNothingToAReader(): void {

		$eProduct = $this->createProduct('zz Carottes');
		$this->setStock($eProduct, 3.0);

		$data = $this->getListData('zz');

		$row = $this->getRow($this->getPhoneDocument($this->renderListData($data)), $eProduct);

		$this->assertEquals(['Désactiver' => '/product/product:doUpdateStatus', 'Modifier' => '/product/product:update?id='.$eProduct['id']], $this->getSwipe($row), 'le plateau du gestionnaire');
		$this->assertTrue($this->getGestures($row) !== [], 'le gestionnaire a des gestes sur le rang');

		$this->connectAs(selling: TRUE);
		$row = $this->getRow($this->getPhoneDocument($this->renderListData($data)), $eProduct);

		$this->assertEquals([], $this->getSwipe($row), 'un membre qui vend sans gérer n\'a pas de plateau');
		$this->assertEquals([], $this->getGestures($row), 'ni aucun geste');
		$this->assertEquals(['zz Carottes kg · 3', '3,00 €', '2,00 €'], $this->readRow($row), 'et lit tout ce que porte le rang, stock compris');

	}

	/** Qui consulte les produits sans pouvoir vendre, comme une école, ne lit ni le stock ni son nom dans la tête. */
	public function testAStockIsForWhoSells(): void {

		$eProduct = $this->createProduct('zz Carottes');
		$this->setStock($eProduct, 3.0);

		$data = $this->getListData('zz');

		$this->connectAs(selling: FALSE);
		$document = $this->getPhoneDocument($this->renderListData($data));

		$this->assertEquals('zz Carottes kg', $this->readRow($this->getRow($document, $eProduct))[0], 'le rang ne dit pas le stock');
		$this->assertEquals('Unité', $this->getHeads($document)[0][1], 'ni la tête');

	}

	/* ---------- Les variantes d'un produit ---------- */

	/** Le rang d'une variante porte ce que le bureau étale, son stock ouvre sa correction, et ses prix leur saisie. */
	public function testAVariantRowKeepsItsValues(): void {

		[$eProductPrincipal, $eProductFirst, $eProductSecond] = $this->createFamily(Product::VARIANT, variant: ['privatePrice' => 5.0, 'proPrice' => 4.0]);

		$this->setStock($eProductFirst, 8.0);
		Product::model()->update($eProductFirst, ['reference' => 'ZZ-06', 'packaging' => 'boite en carton', 'additional' => 'calibre moyen', 'private' => FALSE, 'privatePrice' => NULL]);

		$document = $this->getPhoneDocument($this->renderVariants($eProductPrincipal));

		$this->assertEquals([['Nom de la variante', 'Unité · Stock · Référence', 'Particulier TTC', 'Pro HT']], $this->getHeads($document), 'la tête nomme ce que les rangs portent');

		$row = $this->getRow($document, $eProductFirst);
		[$name, $private, $pro] = $this->getCells($row);

		$this->assertEquals(['zz Boite de 6 kg · 8 · ZZ-06 · boite en carton · calibre moyen', '', '2,00 €'], $this->readRow($row), 'la première variante, avec son emballage et son complément');
		$this->assertEquals('/product/stock:update?id='.$eProductFirst['id'], $name->querySelector('a')?->getAttribute('href'), 'son stock mène à sa correction');
		$this->assertEquals(['', NULL], $this->readPrice($private), 'un public à qui la variante n\'est pas vendue n\'ouvre aucune saisie');
		$this->assertEquals('proPrice', $this->readPrice($pro)[1], 'son prix pro se corrige sur le rang');

		$this->assertEquals(['zz Boite de 12 kg', '5,00 €', '4,00 €'], $this->readRow($this->getRow($document, $eProductSecond)), 'la seconde, sans stock suivi ni référence');

	}

	/** Les paliers et l'absence de remise se lisent au bas du rang de la variante qui les porte, et d'elle seule. */
	public function testAVariantSaysTheConditionsOfItsPrices(): void {

		[$eProductPrincipal, $eProductFirst, $eProductSecond] = $this->createFamily(Product::VARIANT);

		Product::model()->update($eProductFirst, [
			'privatePriceSteps' => [['from' => 10, 'price' => 2.5], ['from' => 20, 'price' => 2.2]],
			'proPriceSteps' => [['from' => 5, 'price' => 1.8]], 'proPackaging' => 12.0,
			'discountable' => FALSE
		]);

		$html = $this->renderVariants($eProductPrincipal);
		$document = $this->getPhoneDocument($html);

		$this->assertEquals('Particulier dès 10 kg 2,50 € / kg · dès 20 kg 2,20 € / kg · Pro dès 5 colis 1,80 € / kg · Pas de remise', $this->readConditions($document, $eProductFirst), 'chaque palier avec son public, le pro en colis');
		$this->assertEquals('', $this->readConditions($document, $eProductSecond), 'la seconde n\'en porte aucune');
		$this->assertEquals('', $this->readConditions($this->getDesktopDocument($html), $eProductFirst), 'le bureau garde ses colonnes');

		Product::model()->update($eProductSecond, ['privatePrice' => 2.4, 'privatePriceInitial' => 3.0, 'privatePriceSteps' => [['from' => 10, 'price' => 2.5], ['from' => 20, 'price' => 2.2]]]);

		$document = $this->getPhoneDocument($this->renderVariants($eProductPrincipal));

		$this->assertEquals('Particulier dès 20 kg 2,20 € / kg', $this->readConditions($document, $eProductSecond), 'un palier que la promotion a rendu plus cher que le prix n\'est pas une remise');

	}

	/** Le prix d'une facture reste lisible à qui saisit ses prix pro toutes taxes comprises : le hors taxes suit, et les paliers sont dans la base de la tête. */
	public function testAPriceTypedWithTaxesKeepsItsPriceWithout(): void {

		$this->setProPriceInput(Configuration::INCLUDING);

		[$eProductPrincipal, $eProductFirst, $eProductSecond] = $this->createFamily(Product::VARIANT);

		Product::model()->update($eProductFirst, ['proPriceSteps' => [['from' => 5, 'price' => 1.8009]]]);
		Product::model()->update($eProductSecond, ['proPrice' => NULL]);

		$document = $this->getPhoneDocument($this->renderVariants($eProductPrincipal));

		$this->assertEquals('2,11 €', $this->readRow($this->getRow($document, $eProductFirst))[2], 'le prix saisi au bout du rang');
		$this->assertEquals('Pro dès 5 kg 1,90 € / kg · Pro 2,00 € HT', $this->readConditions($document, $eProductFirst), 'le palier toutes taxes comprises, puis le hors taxes enregistré');
		$this->assertEquals('', $this->readConditions($document, $eProductSecond), 'un prix déduit n\'a pas de hors taxes enregistré');

		Product::model()->update($eProductFirst, ['vat' => ProductSetting::VAT_UNKNOWN, 'proPriceSteps' => []]);

		$document = $this->getPhoneDocument($this->renderVariants($eProductPrincipal));

		$this->assertEquals('2,00 € HT', $this->readRow($this->getRow($document, $eProductFirst))[2], 'sans TVA connue, le prix au bout du rang est déjà hors taxes');
		$this->assertEquals('', $this->readConditions($document, $eProductFirst), 'il n\'est pas redit dessous');

	}

	/** En prix commun, la fiche écrit ces conditions une fois, avec les prix de la famille : les variantes, qui en portent la copie, ne les redisent pas. */
	public function testASharedPriceSaysItsConditionsOnce(): void {

		[$eProductPrincipal, $eProductFirst] = $this->createFamily(Product::SHARED);

		Product::model()->update($eProductFirst, ['privatePriceSteps' => [['from' => 10, 'price' => 2.5]], 'discountable' => FALSE]);

		$document = $this->getPhoneDocument($this->renderVariants($eProductPrincipal));

		$this->assertEquals('zz Boite de 6 kg', $this->readRow($this->getRow($document, $eProductFirst))[0], 'la variante a son rang');
		$this->assertEquals('', $this->readConditions($document, $eProductFirst), 'sans les conditions de la famille');

	}

	/** Le menu du rang porte le stock quand il est suivi, et l'état, que le bureau règle dans leur colonne. */
	public function testAVariantMenuKeepsTheColumnsOfTheDesktop(): void {

		[$eProductPrincipal, $eProductFirst, $eProductSecond] = $this->createFamily(Product::VARIANT);
		$this->setStock($eProductFirst, 8.0);
		Product::model()->update($eProductSecond, ['status' => Product::INACTIVE]);

		$html = $this->renderVariants($eProductPrincipal);

		$this->assertEquals(['Modifier la variante', 'Modifier le stock', 'Désactiver la variante'], array_slice($this->getItems($this->getRow($this->getPhoneDocument($html), $eProductFirst)), 0, 3), 'une variante active dont le stock est suivi');

		$items = $this->getItems($this->getRow($this->getPhoneDocument($html), $eProductSecond));

		$this->assertEquals(['Modifier la variante', 'Activer la variante'], array_slice($items, 0, 2), 'une variante désactivée sans stock suivi');
		$this->assertEquals(FALSE, in_array('Modifier le stock', $items), 'qui n\'a pas de stock à modifier');

		$desktop = $this->getItems($this->getRow($this->getDesktopDocument($html), $eProductFirst));

		$this->assertEquals('Modifier la variante', $desktop[0], 'le menu du bureau');
		$this->assertEquals([], array_intersect(['Modifier le stock', 'Désactiver la variante'], $desktop), 'ne redit pas ses colonnes');

	}

	/** Après « Désactiver », le menu, le plateau et le nom du rang disent le nouvel état, et le geste suivant est le contraire. */
	public function testAChangedStatusReachesEveryPlaceThatSaysIt(): void {

		[$eProductPrincipal, $eProductFirst, $eProductSecond] = $this->createFamily(Product::VARIANT);

		$before = $this->getAnswer($eProductPrincipal, $eProductFirst, Product::INACTIVE);

		$this->assertEquals('Activer la variante', $before['#product-menu-status-'.$eProductFirst['id']] ?? NULL, 'le menu de la variante désactivée');
		$this->assertEquals('Activer', $before['#product-swipe-status-'.$eProductFirst['id']] ?? NULL, 'son plateau');
		$this->assertEquals(FALSE, array_key_exists('#product-menu-status-'.$eProductSecond['id'], $before), 'l\'autre variante ne bouge pas');

		// Les gestes d'une famille portent sur elle, et ses variantes suivent
		$family = $this->getAnswer($eProductPrincipal, $eProductPrincipal, Product::INACTIVE);

		$this->assertEquals('Activer la variante', $family['#product-menu-status-'.$eProductSecond['id']] ?? NULL, 'chaque variante d\'une famille désactivée');

	}

	/** Un membre qui vend sans gérer lit la fiche entière, corrige le stock, et ne reçoit ni menu, ni saisie, ni poignée. */
	public function testAVariantRowOffersTheStockToASeller(): void {

		[$eProductPrincipal, $eProductFirst] = $this->createFamily(Product::VARIANT);
		$this->setStock($eProductFirst, 8.0);

		$data = $this->getRecordData($eProductPrincipal);

		$this->connectAs(selling: TRUE);
		$row = $this->getRow($this->getPhoneDocument($this->renderRecordData($data)), $eProductFirst);

		$this->assertEquals(['zz Boite de 6 kg · 8', '3,00 €', '2,00 €'], $this->readRow($row), 'le rang se lit en entier');
		$this->assertEquals(['/product/stock:update?id='.$eProductFirst['id']], $this->getGestures($row), 'son seul geste est le stock');

		$this->connectAs(selling: FALSE);
		$row = $this->getRow($this->getPhoneDocument($this->renderRecordData($data)), $eProductFirst);

		$this->assertEquals([], $this->getGestures($row), 'qui consulte sans vendre n\'en a aucun');
		$this->assertEquals('zz Boite de 6 kg', $this->readRow($row)[0], 'et ne lit pas le stock');

	}

	/** Le déplacement envoie l'ordre lu sur la page (`ProductVariant.saveSort()`) : chaque variante s'y trouve une fois, à sa place. */
	public function testEachVariantIsSentOnce(): void {

		[$eProductPrincipal, $eProductFirst, $eProductSecond] = $this->createFamily(Product::VARIANT);

		$variants = $this->getServedDocument($this->renderVariants($eProductPrincipal))->querySelectorAll('[data-variant-sort] [data-variant-id]');

		$this->assertEquals([$eProductFirst['id'], $eProductSecond['id']], array_map(fn(\Dom\Element $node) => (int)$node->getAttribute('data-variant-id'), iterator_to_array($variants)), 'les variantes, dans leur ordre');

	}

	/* ---------- Les prix communs ---------- */

	/** Le nom d'un prix se lit une fois dans la tête tant que les prix tiennent sur une rangée, et sur chaque valeur au-delà. */
	public function testAUnifiedPriceKeepsItsName(): void {

		[$eProductPrincipal, , $eProductSecond] = $this->createFamily(Product::VARIANT, variant: ['privatePrice' => 5.0]);

		$document = $this->getPhoneDocument($this->renderUnify($eProductPrincipal));

		$this->assertEquals(['Prix particulier TTC'], $this->getPhoneHead($document), 'un seul prix change, la tête le nomme');
		$this->assertEquals(['zz Boite de 12', '5,00 € 3,00 €'], array_map($this->getWords(...), iterator_to_array($document->querySelector('tbody tr')->children)), 'l\'ancien puis le nouveau, sans redire la base');

		foreach(['privatePriceSteps' => 'Remise sur volume particulier', 'proPriceSteps' => 'Remise sur volume pro'] as $property => $name) {

			Product::model()->update($eProductSecond, [$property => [['from' => 10, 'price' => 1.5]]]);

			$document = $this->getPhoneDocument($this->renderUnify($eProductPrincipal));

			$this->assertEquals([], $this->getPhoneHead($document), $name.' : ne tient pas dans une part de la rangée, même avec deux prix');
			$this->assertEquals(['Prix particulier', $name], $this->readUnifyNames($document), $name.' : chaque prix garde alors son nom');

			Product::model()->update($eProductSecond, [$property => []]);

		}

		Product::model()->update($eProductSecond, ['proPrice' => 4.0, 'privatePriceInitial' => 6.0, 'proPriceInitial' => 5.0, 'privateStep' => 2.0, 'proPackaging' => 12.0]);

		$html = $this->renderUnify($eProductPrincipal);
		$document = $this->getPhoneDocument($html);

		$this->assertEquals([], $this->getPhoneHead($document), 'six prix ne tiennent pas sous une tête');

		$names = $this->readUnifyNames($document);

		$this->assertEquals(6, count($names), 'six prix changent');
		$this->assertEquals(array_slice($this->readTexts($this->getServedDocument($html)->querySelector('thead tr:last-child')), 1), $names, 'chacun porte le nom que le bureau met en tête de sa colonne');
		$this->assertEquals('5,00 € TTC 3,00 € TTC', $this->getWords($document->querySelector('tbody tr')->children[1]), 'et sa base, qu\'aucune tête ne dit');
		$this->assertEquals(1, $document->querySelector('tbody tr')->children[1]->querySelectorAll('svg')->length, 'une flèche sépare l\'ancien prix du nouveau, écrits à la suite');

	}

	/* ---------- Le décor ---------- */

	private function setProPriceInput(string $input): void {
		ConfigurationLib::getByStructure($this->eStructure)['proPriceInput'] = $input;
	}

	/** Un produit devenu famille, sa première variante, et une seconde qui en diffère par `$variant`. */
	private function createFamily(string $priceMode, array $family = [], array $variant = []): array {

		$eProductFirst = $this->createProduct('zz Boite de 6', $family);
		$eProductPrincipal = VariantLib::enable(ProductLib::getById($eProductFirst['id']), $priceMode, 'zz Œufs');

		$this->assertTrue($eProductPrincipal->notEmpty(), 'la famille du décor est créée');

		$eProductSecond = $this->createProduct('zz Boite de 12', ['variantOf' => $eProductPrincipal] + $variant);

		return [ProductLib::getById($eProductPrincipal['id']), $eProductFirst, $eProductSecond];

	}

	private function setStock(Product $eProduct, ?float $stock): void {
		// Sans le Lib : le suivi écrit une ligne d'inventaire, que le rang ne lit pas
		Product::model()->update($eProduct, ['stockStatus' => Product::ACTIVE, 'stock' => $stock, 'stockUpdatedAt' => \Clock::datetime()]);
	}

	private function findProduct(string $name): Product {
		return Product::model()->select('id', 'name')->whereStructure($this->eStructure)->whereName($name)->whereStatus(Product::ACTIVE)->get();
	}

	/** Une personne de la structure qui ne la gère pas. Par le cache du processus : aucun rôle du décor n'est aussi étroit. */
	private function connectAs(bool $selling): void {

		$eUser = new \user\User(['id' => PHP_INT_MAX]);
		\user\ConnectionLib::setOnline($eUser);

		\structure\MemberLib::clearCache();
		new \ReflectionProperty(\structure\MemberLib::class, 'cMemberOnline')->setValue(NULL, [$eUser['id'] => new \Collection([
			$this->eStructure['id'] => new \structure\Member([
				'structure' => $this->eStructure,
				'viewSellingProductsColumn' => \structure\Member::TURNOVER,
				'role' => new \structure\Role(['admin' => FALSE, 'selling' => $selling, 'accounting' => \structure\Role::DENIED]),
			]),
		])]);

	}

	/* ---------- Les écrans ---------- */

	private function replay(string $request, string $name, array $input, string $method = 'GET'): \stdClass {

		$action = $this->replayPage($request, $name, $method, \user\UserLib::getByEmail(self::ADMIN), $input);

		if($action instanceof \ViewAction === FALSE) {
			throw new \Exception($this->describeThrown($action));
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

	}

	/** Ce que la page des produits prépare pour les produits de ce nom, une famille dépliée ou non. */
	private function getListData(string $name, Product $eProductOpen = new Product()): \stdClass {
		return $this->replay('product/index', '/ferme/{id}/produits', ['id' => $this->eStructure['id'], 'name' => $name] + ($eProductOpen->empty() ? [] : ['variants' => (string)$eProductOpen['id']]));
	}

	private function renderListData(\stdClass $data): string {
		return new ProductUi()->getList($data->eStructure, $data->cProduct, $data->products, $data->cCategory, $data->search, page: $data->page);
	}

	private function renderList(string $name, Product $eProductOpen = new Product()): string {

		$this->setAdminOnline();

		return $this->renderListData($this->getListData($name, $eProductOpen));

	}

	private function getRecordData(Product $eProductPrincipal): \stdClass {
		return $this->replay('product/product', '/produit/{id}', ['id' => $eProductPrincipal['id']]);
	}

	private function renderRecordData(\stdClass $data): string {
		return new VariantUi()->getSection($data->e, $data->e['cProductVariant']);
	}

	private function renderVariants(Product $eProductPrincipal): string {
		return $this->renderRecordData($this->getRecordData($eProductPrincipal));
	}

	private function renderUnify(Product $eProductPrincipal): string {

		$data = $this->replay('product/product', 'unifyPrices', ['id' => $eProductPrincipal['id']]);

		return new \ReflectionMethod(VariantUi::class, 'getUnifyTable')->invoke(new VariantUi(), $data->e, $data->unify);

	}

	/** La réponse au changement d'état de `$eProduct` : le texte que chaque élément visé reçoit à la place du sien. */
	private function getAnswer(Product $eProductPrincipal, Product $eProduct, string $status): array {

		$action = $this->replayPage('product/product', 'doUpdateStatus', 'POST', \user\UserLib::getByEmail(self::ADMIN), ['id' => $eProduct['id'], 'status' => $status]);

		if($action instanceof \ViewAction === FALSE) {
			throw new \Exception($this->describeThrown($action));
		}

		$view = $this->getView('product/product', 'doUpdateStatus');
		$template = new \AjaxTemplate();
		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);

		$texts = [];

		foreach($template->formatInstructions() as $instruction) {

			foreach($instruction[2] ?? [] as $change) {
				if($change[0] === 'outerHtml') {
					$texts[$instruction[1]] = $this->getPhoneText($this->getServedDocument($change[1][0])->body);
				}
			}

		}

		return $texts;

	}

	/* ---------- La lecture d'un rang ---------- */

	private function getRow(\Dom\HTMLDocument $document, Product $eProduct): \Dom\Element {
		return $document->getElementById('product-row-'.$eProduct['id']) ?? throw new \Exception('Le produit '.$eProduct['id'].' n\'a pas de rang');
	}

	/** Les cellules du nom, du prix particulier et du prix pro, qui suivent celle de l'image. */
	private function getCells(\Dom\Element $row): array {
		return array_slice(iterator_to_array($row->children), 1, 3);
	}

	/** Le nom d'un rang et sa seconde ligne, puis ses deux prix. */
	private function readRow(\Dom\Element $row): array {

		// « 2 variantes » est servi deux fois, pour déplier puis pour replier, et la feuille du package n'en montre qu'un
		foreach($row->querySelectorAll('[onclick^="ProductVariant.collapseFamily"]') as $link) {
			$link->remove();
		}

		return array_map($this->getWords(...), $this->getCells($row));

	}

	/** Ce qui complète les prix d'une variante, au bas de son rang, vide pour celle qui n'a rien à en dire. */
	private function readConditions(\Dom\HTMLDocument $document, Product $eProduct): string {
		return $this->getPhoneText($this->getRow($document, $eProduct)->querySelector('.util-table-row-detail'));
	}

	/** Le texte d'un élément, un blanc entre deux nœuds que l'écran met sur deux lignes. */
	private function getWords(\Dom\Node $node): string {

		if($node instanceof \Dom\Text) {
			return $node->textContent;
		}

		return trim(preg_replace('/\s+/u', ' ', implode(' ', array_map($this->getWords(...), iterator_to_array($node->childNodes)))));

	}

	/** Le texte d'un prix et la propriété que son toucher corrige. */
	private function readPrice(\Dom\Element $cell): array {

		return [
			$this->getWords($cell),
			$cell->querySelector('[post-property]')?->getAttribute('post-property')
		];

	}

	/** Le nom de chaque prix de la première variante, dans les prix communs. */
	private function readUnifyNames(\Dom\HTMLDocument $document): array {
		return array_map(fn(\Dom\Element $cell) => $cell->getAttribute('data-label'), array_slice(iterator_to_array($document->querySelector('tbody tr')->children), 1));
	}

	private function readTexts(\Dom\Element $row): array {
		return array_map($this->getPhoneText(...), iterator_to_array($row->children));
	}

	/** Ce qu'une personne peut toucher sur le rang : l'adresse que chaque lien ou bouton ouvre, envoie ou saisit. */
	private function getGestures(\Dom\Element $row): array {

		$gestures = [];

		// Le menu de la photo est celui de `\media\MediaUi::getCamera()`, que `ProductVignetteLib` garde à l'envoi
		foreach($row->querySelectorAll('a, button:not([disabled]), [onclick]') as $node) {

			if($node->closest('.media-image-action') !== NULL) {
				continue;
			}

			$gestures[] = $node->getAttribute('href') ?? $node->getAttribute('data-ajax') ?? $node->getAttribute('onclick') ?? $this->getPhoneText($node);

		}

		return $gestures;

	}

	/** Les gestes du plateau que le glissé découvre, chacun avec ce qu'il ouvre ou envoie. */
	private function getSwipe(\Dom\Element $row): array {

		$gestures = [];

		foreach($row->querySelectorAll('.util-list-swipe-action') as $node) {
			$gestures[$node->textContent] = $node->getAttribute('href') ?? $node->getAttribute('data-ajax');
		}

		return $gestures;

	}

	/** La tête du téléphone, sans l'espace qui sépare un intitulé de sa flèche de tri. */
	private function getHeads(\Dom\HTMLDocument $document): array {
		return array_map(fn(array $head) => array_map(trim(...), $head), $this->getPhoneCompareHeads($document));
	}

	private function getItems(\Dom\Element $row): array {
		return array_map($this->getPhoneText(...), iterator_to_array($row->querySelectorAll('.dropdown-list:not([data-id]) > a.dropdown-item')));
	}

}
?>
