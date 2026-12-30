<?php
namespace catalog;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../main/main/test/ListPressFixture.php';
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';
require_once __DIR__.'/../../../main/main/test/ListSwipeFixture.php';

/**
 * Les offres d'un catalogue au téléphone : chaque rang garde sous le nom et sous le prix ce que le bureau étale en colonnes,
 * et chaque geste reste à qui en a le droit.
 *
 * Un catalogue s'ouvre aussi en panneau au-dessus d'une livraison qui montre les mêmes offres, dans un tableau qui garde ses
 * colonnes à toutes les largeurs : la réponse d'un geste écrit dans chacun la forme qu'il a.
 *
 * L'écran se rend sur ce que sa page prépare, et un cas ne lit que ce que la largeur montre (`PhoneFixture`). Les cases de la
 * sélection se touchent dans node, sur `offer.js` tel quel. Le rendu à 360 px, le glissé et l'appui long se jugent dans Chrome.
 *
 * Lancement : dev/test package=catalog file=PhoneCatalog
 */
class PhoneCatalogTest extends CatalogFixtureTest {

	use \main\ListPressFixture;
	use \main\PhoneFixture;
	use \main\ListSwipeFixture;
	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new OfferModel();
	}

	// La personne inventée d'un cas est une mémoire du processus : elle suivrait les fichiers suivants
	public function tearDown(): void {

		\structure\MemberLib::clearCache();
		$this->setAdminOnline();

		parent::tearDown();

	}

	/* ---------- Ce que dit un rang ---------- */

	/** Le téléphone lit le nom de ses valeurs une fois, au-dessus de la première catégorie. */
	public function testTheHeadIsWrittenOnce(): void {

		$eCatalog = $this->createCatalog(Catalog::PRO);

		foreach(['Légumes', 'Paniers'] as $position => $name) {

			$eCategory = new \product\Category(['structure' => $this->eStructure, 'name' => 'zz '.$name.' '.uniqid(), 'position' => 900 + $position]);

			// Sans build() : une catégorie du décor, dont le nom n'est pas éprouvé
			\product\CategoryLib::create($eCategory);

			$this->createOffer($eCatalog, $this->createProduct('zz '.$name, ['category' => $eCategory]));

		}

		$tables = $this->getPhoneDocument($this->render($eCatalog))->querySelectorAll('table');

		$this->assertEquals(2, $tables->length, 'une liste par catégorie');
		$this->assertEquals(['ProduitColisage', 'Prix HTStock du catalogue', 'En vente'], $this->readHead($tables[0]), 'la première nomme les deux lignes d\'un rang');
		$this->assertEquals([], $this->readHead($tables[1]), 'la seconde ne les redit pas');

	}

	/** Une valeur se lit une fois sur le rang, au téléphone comme au bureau, et le téléphone écrit ses nombres en français. */
	public function testEachWidthReadsAValueOnce(): void {

		$eCatalog = $this->createCatalog();

		$cases = [
			'zz Illimité' => [NULL, 'Illimité', 'Illimité'],
			'zz Compté' => [1157.75, '1 157,75 kg', '1157.75 kg'],
			'zz Épuisé' => [0.0, 'Rupture de stock', 'Rupture de stock'],
		];

		$offers = [];

		foreach($cases as $name => [$available]) {
			$offers[$name] = $this->createOffer($eCatalog, $this->createProduct($name), ['available' => $available]);
		}

		$html = $this->render($eCatalog);
		$phone = $this->getPhoneDocument($html);
		$desktop = $this->getDesktopDocument($html);

		foreach($cases as $name => [, $availablePhone, $availableDesktop]) {

			foreach(['au téléphone' => [$phone, $availablePhone], 'au bureau' => [$desktop, $availableDesktop]] as $label => [$document, $available]) {

				$this->assertEquals($available, $this->readAvailability($document, $offers[$name]), $name.', le stock '.$label);
				$this->assertEquals(1, substr_count($this->getPhoneText($this->getRow($document, $offers[$name])), '3,00'), $name.', le prix '.$label);

			}

		}

	}

	/** Un nom, sa référence, son origine et son colis tiennent sous le nom, chacun une fois. */
	public function testTheNameCarriesWhatTheColumnsHeld(): void {

		$eCatalog = $this->createCatalog(Catalog::PRO);
		$eOffer = $this->createOffer($eCatalog, $this->createProduct('zz Carottes', ['reference' => 'ZZ-06', 'origin' => 'Drôme', 'proPackaging' => 10.0]), ['packaging' => 10.0, 'available' => 22.0]);

		$html = $this->render($eCatalog);

		foreach(['au téléphone' => $this->getPhoneDocument($html), 'au bureau' => $this->getDesktopDocument($html)] as $label => $document) {

			$row = $this->getPhoneText($this->getRow($document, $eOffer));

			foreach(['zz Carottes', 'ZZ-06', 'Origine Drôme', 'Colis de 10 kg'] as $text) {
				$this->assertEquals(1, substr_count($row, $text), '« '.$text.' » se lit une fois '.$label.' dans « '.$row.' »');
			}

		}

		$this->assertEquals('22 colis', $this->readAvailability($this->getPhoneDocument($html), $eOffer), 'le stock d\'une offre colisée se compte en colis');

	}

	/** Les réglages d'une offre, qui ont leur colonne au bureau, se lisent au téléphone, où leur texte saisi reste un texte. */
	public function testTheSettingsAreReadAtEachWidth(): void {

		$eCatalog = $this->createCatalog(Catalog::PRO);

		$eOffer = $this->createOffer($eCatalog, $this->createProduct('zz Carottes', ['proPackaging' => 10.0]), ['packaging' => 10.0,
			'promotion' => Offer::CUSTOM, 'promotionCustom' => '<b>Primeur</b>',
			'limitMin' => 1.5, 'limitMax' => 1200.0,
			'limitStartAt' => '2027-01-04', 'limitEndAt' => '2027-02-28'
		]);

		$eOfferStep = $this->createOffer($eCatalog, $this->createProduct('zz Navets'));
		// Sans le Lib : un palier descend du produit, et le rang ne lit que l'offre. Sous les 2,00 € du prix, sans quoi il ne vaut pas.
		Offer::model()->update($eOfferStep, ['priceSteps' => [['from' => 5.0, 'price' => 1.5]]]);

		$html = $this->render($eCatalog);

		foreach(['au téléphone' => $this->getPhoneDocument($html), 'au bureau' => $this->getDesktopDocument($html)] as $label => $document) {

			$row = $this->getPhoneText($this->getRow($document, $eOffer));

			foreach(['<b>Primeur</b>', 'minimum 1,5 colis', 'maximum 1 200 colis', 'du 04/01/2027 au 28/02/2027'] as $text) {
				$this->assertEquals(1, substr_count($row, $text), '« '.$text.' » se lit une fois '.$label.' dans « '.$row.' »');
			}

			$row = $this->getPhoneText($this->getRow($document, $eOfferStep));

			$this->assertEquals(1, preg_match_all('/\b5 kg.*1,50\s€/u', $row), 'le palier se lit une fois '.$label.' dans « '.$row.' »');

		}

	}

	/** Une variante montre le prix de sa famille, que la tête ne montre plus une fois sortie de l'écran, ou le sien. */
	public function testAVariantReadsAPrice(): void {

		$eCatalog = $this->createCatalog();

		[$eOfferFamily, $eOfferFollowing, $eOfferDetached] = $this->createFamily($eCatalog);

		$html = $this->render($eCatalog);
		$phone = $this->getPhoneDocument($html);

		$this->assertEquals(['4,50 €', TRUE], $this->readPrice($phone, $eOfferFamily), 'la famille, à un prix propre au catalogue');
		$this->assertEquals(['4,50 €', FALSE], $this->readPrice($phone, $eOfferFollowing), 'une variante qui le suit le redit, sans cadenas : il n\'est pas à elle');
		$this->assertEquals(['7,00 €', TRUE], $this->readPrice($phone, $eOfferDetached), 'une variante détachée garde le sien');

		$this->assertTrue(str_contains($this->getPhoneText($this->getRow($this->getDesktopDocument($html), $eOfferFollowing)), '='), 'témoin : au bureau, la tête est au-dessus et la variante écrit « = »');

	}

	/** Le cadenas ouvert dit un prix propre au catalogue, et rien ne marque celui qui suit le produit. */
	public function testAnOwnPriceIsMarked(): void {

		$eCatalog = $this->createCatalog();

		$eOfferFollowing = $this->createOffer($eCatalog, $this->createProduct('zz Suivi'));
		$eOfferOwn = $this->createOffer($eCatalog, $this->createProduct('zz Fixé'), ['price' => 9.0]);
		$eOfferDiscount = $this->createOffer($eCatalog, $this->createProduct('zz Remisé'), ['price' => 9.0, 'priceDiscount' => 7.5]);

		$html = $this->render($eCatalog);
		$phone = $this->getPhoneDocument($html);

		$this->assertIdleRows(0, 3, $html, 'chaque offre se coche');

		$this->assertEquals(['3,00 €', FALSE], $this->readPrice($phone, $eOfferFollowing), 'le prix du produit');
		$this->assertEquals(['9,00 €', TRUE], $this->readPrice($phone, $eOfferOwn), 'le prix du catalogue');
		$this->assertEquals(['9,00 € 7,50 €', TRUE], $this->readPrice($phone, $eOfferDiscount), 'le prix barré, puis celui qui se paie');

	}

	/* ---------- Les gestes de chacun ---------- */

	/** Qui administre a tous les gestes, qui vend garde ceux d'une offre, qui lit n'en a aucun et lit quand même l'état. */
	public function testAGestureGoesToWhoMayDoIt(): void {

		$eCatalog = $this->createCatalog();

		$eProduct = $this->createProduct('zz Carottes');
		$eOffer = $this->createOffer($eCatalog, $eProduct, ['available' => 22.0]);
		$eOfferInactive = $this->createOffer($eCatalog, $this->createProduct('zz Tomates'), ['status' => Offer::INACTIVE]);

		$data = $this->getData($eCatalog);

		$gestures = ['available', '/catalog/offer:doUpdateStatus', '/catalog/offer:update?id='.$eOffer['id'], '/catalog/offer:doDelete'];

		// Le lien du nom reste dans le rang, sous celui qui le couvre au téléphone pour ouvrir l'offre
		foreach([
			'qui administre' => [NULL, [\product\ProductUi::url($eProduct), ...$gestures], TRUE],
			'qui vend' => [TRUE, $gestures, FALSE],
			'qui lit' => [FALSE, [], FALSE],
		] as $label => [$selling, $expected, $canSelect]) {

			if($selling === NULL) {
				$this->setAdminOnline();
			} else {
				$this->connectAs(selling: $selling);
			}

			$html = $this->renderData($data);
			$document = $this->getPhoneDocument($html);

			$this->assertEquals($expected, $this->getGestures($this->getRow($document, $eOffer)), $label.' : les gestes du rang');
			$this->assertEquals('22 kg', $this->readAvailability($document, $eOffer), $label.' : le stock se lit');
			$this->assertEquals('Pas en vente', $this->readAvailability($document, $eOfferInactive), $label.' : une offre retirée le dit sans interrupteur');

			$this->assertEquals($canSelect, $document->querySelector('[data-list-press]') !== NULL, $label.' : l\'appui long, qui ouvre la barre de la sélection');
			$this->assertEquals($canSelect, $this->getServedDocument($html)->querySelector('[name="batch[]"]') !== NULL, $label.' : les cases que la barre lit');

			$this->assertSwipe($selling === FALSE ? [] : ['Supprimer' => '/catalog/offer:doDelete'], $this->getRow($this->getServedDocument($html), $eOffer), $label);

		}

	}

	/**
	 * La sélection porte sur le catalogue entier, et sur lui seul : ouvert en panneau sur une livraison, il a sa barre, et les
	 * cases de la livraison gardent la leur.
	 */
	public function testTheSelectionCoversOneCatalog(): void {

		$eCatalog = $this->createCatalog();
		$offersByCategory = [];

		foreach(['Légumes', 'Paniers'] as $position => $name) {

			$eCategory = new \product\Category(['structure' => $this->eStructure, 'name' => 'zz '.$name.' '.uniqid(), 'position' => 900 + $position]);

			// Sans build() : une catégorie du décor, dont le nom n'est pas éprouvé
			\product\CategoryLib::create($eCategory);

			$offersByCategory[$name] = [
				$this->createOffer($eCatalog, $this->createProduct('zz '.$name.' 1', ['category' => $eCategory])),
				$this->createOffer($eCatalog, $this->createProduct('zz '.$name.' 2', ['category' => $eCategory]))
			];

		}

		$eShop = $this->createShop('Boutique du téléphone '.uniqid(), ['hasPoint' => FALSE]);
		$eDate = $this->createDate($eShop, new Catalog(), $this->createProduct('zz Carottes'));
		$eOfferDate = Offer::model()->select(Offer::getSelection())->whereDate($eDate)->get();

		// La livraison, puis le panneau qui s'ajoute après elle
		$document = $this->getServedDocument($this->renderDate($eShop, $eDate).$this->render($eCatalog));

		$getIds = fn(array $offers) => array_map(fn(Offer $eOffer) => (string)$eOffer['id'], $offers);
		$getCheckbox = fn(Offer $eOffer) => $document->querySelector('[name="batch[]"][value="'.$eOffer['id'].'"]');
		$getHead = fn(Offer $eOffer) => $getCheckbox($eOffer)->closest('table')->querySelector('thead input');

		[$eOfferFirst] = $offersByCategory['Légumes'];
		[$eOfferLast] = $offersByCategory['Paniers'];
		$all = $getIds([...$offersByCategory['Légumes'], ...$offersByCategory['Paniers']]);

		$bar = $this->readBar($document, $getCheckbox($eOfferFirst));
		$barDate = $this->readBar($document, $getCheckbox($eOfferDate));

		if($this->assertTrue($bar !== NULL and $barDate !== NULL, 'le catalogue et la livraison trouvent chacun leur barre') === FALSE) {
			return;
		}

		$this->assertEquals(['Tout sélectionner', 'Activer', 'Désactiver', 'Supprimer'], $bar['gestures'], 'la barre d\'une offre du catalogue');
		$this->assertEquals($all, $bar['offers'], 'compte les offres de toutes ses catégories, sans celle de la livraison');

		// `MainListPress.isSelecting()` cherche une case cochée dans le groupe du rang touché
		$this->assertTrue($getCheckbox($eOfferFirst)->closest('[data-batch]')->isSameNode($getCheckbox($eOfferLast)->closest('[data-batch]')), 'un rang d\'une autre catégorie entre dans la sélection commencée');

		$this->assertEquals([['Supprimer'], $getIds([$eOfferDate])], [$barDate['gestures'], $barDate['offers']], 'la livraison garde la sienne');

		$selectAll = $document->getElementById($bar['id'])->querySelector('input[type="checkbox"]');

		$this->assertEquals([
			[$getIds([$eOfferLast]), $bar['id']],
			[$getIds($offersByCategory['Paniers']), $bar['id']],
			[$all, $bar['id']],
			[$getIds([$eOfferDate]), $barDate['id']],
			[$getIds([$eOfferDate]), $barDate['id']],
		], $this->touch($document, [$getCheckbox($eOfferLast), $getHead($eOfferLast), $selectAll, $getCheckbox($eOfferDate), $getHead($eOfferDate)]), 'une offre, la tête d\'une catégorie, « Tout sélectionner », puis les deux premières dans la livraison');

	}

	/** Un catalogue qui suit les stocks mène à celui du produit, et l'active, pour qui peut l'écrire. */
	public function testTheProductStockOpensOnlyForWhoMayWriteIt(): void {

		$eCatalog = $this->createCatalog(availability: Catalog::STOCK);

		$eProductTracked = $this->createProduct('zz Carottes');
		// Sans le Lib : le suivi écrit une ligne d'inventaire, que le rang ne lit pas
		\product\Product::model()->update($eProductTracked, ['stockStatus' => \product\Product::ACTIVE, 'stock' => 8.5, 'stockUpdatedAt' => \Clock::datetime()]);

		$eOfferTracked = $this->createOffer($eCatalog, $eProductTracked);
		$eOfferUntracked = $this->createOffer($eCatalog, $this->createProduct('zz Tomates'));

		$data = $this->getData($eCatalog);

		$this->setAdminOnline();
		$document = $this->getPhoneDocument($this->renderData($data));

		$this->assertEquals(['8,5 kg', ['/product/stock:update?id='.$eProductTracked['id']]], $this->readStock($document, $eOfferTracked), 'le stock du produit et sa correction');
		$this->assertEquals(['Activer le stock', ['/product/stock:doEnableStock']], $this->readStock($document, $eOfferUntracked), 'un stock qui n\'est pas suivi s\'active');

		$this->connectAs(selling: FALSE);
		$document = $this->getPhoneDocument($this->renderData($data));

		$this->assertEquals(['8,5 kg', []], $this->readStock($document, $eOfferTracked), 'qui lit a la valeur sans le lien');
		$this->assertEquals(['Illimité', []], $this->readStock($document, $eOfferUntracked), 'et ce que vaut un stock qui n\'est pas suivi');

	}

	/** Le stock du produit se compte aussi en colis entiers, sous sa quantité, à la française au téléphone. */
	public function testTheProductStockCountsPackages(): void {

		$eCatalog = $this->createCatalog(Catalog::PRO, availability: Catalog::STOCK);

		$eProduct = $this->createProduct('zz Carottes', ['proPackaging' => 5.0]);
		// Sans le Lib : le suivi écrit une ligne d'inventaire, que le rang ne lit pas
		\product\Product::model()->update($eProduct, ['stockStatus' => \product\Product::ACTIVE, 'stock' => 125002.5, 'stockUpdatedAt' => \Clock::datetime()]);

		$eOffer = $this->createOffer($eCatalog, $eProduct, ['packaging' => 5.0]);

		$text = $this->readAvailability($this->getPhoneDocument($this->render($eCatalog)), $eOffer);

		$this->assertEquals(1, preg_match('/^125\s002,5 kg\s*25\s000 colis$/u', $text), 'le stock suivi se lit « '.$text.' »');

	}

	/* ---------- Le panneau d'une offre ---------- */

	/** La carte n'a pas de corbeille : une famille se retire depuis son panneau, qui compte les variantes emportées. */
	public function testThePanelRemovesAFamily(): void {

		$eCatalog = $this->createCatalog();

		[$eOfferFamily, $eOfferFollowing] = $this->createFamily($eCatalog);

		$this->assertEquals(
			['/catalog/offer:doDelete', (string)$eOfferFamily['id'], 'Voulez-vous vraiment retirer cette famille de ce catalogue ? Ses variantes partiront avec, sauf une qui garde sa ligne et son prix.'],
			$this->getPanelDelete($eOfferFamily),
			'la famille, dont une variante est détachée'
		);

		$this->assertEquals(
			['/catalog/offer:doDelete', (string)$eOfferFollowing['id'], 'Voulez-vous vraiment supprimer ce produit de ce catalogue ?'],
			$this->getPanelDelete($eOfferFollowing),
			'une variante'
		);

	}

	/* ---------- La livraison ---------- */

	/**
	 * L'interrupteur touché, chacun des deux tableaux montre ce qu'il montrerait après un rechargement : le catalogue sa
	 * cellule à deux formes, la livraison la sienne.
	 */
	public function testTheSwitchAnswersInEachTable(): void {

		$eCatalog = $this->createCatalog();
		$eOffer = $this->createOffer($eCatalog, $this->createProduct('zz Carottes'), ['available' => 22.0]);

		$eShop = $this->createShop('Boutique du téléphone '.uniqid(), ['hasPoint' => FALSE]);
		$eDate = $this->createDate($eShop, $eCatalog);

		$answer = $this->getAnswer($eOffer, Offer::INACTIVE);

		$this->assertEquals(['#product-available-'.$eOffer['id'], '#catalog-available-'.$eOffer['id']], array_keys($answer), 'une instruction par tableau');

		$catalog = $this->getServedDocument($this->render($eCatalog))->getElementById('catalog-available-'.$eOffer['id']);
		$delivery = $this->getServedDocument($this->renderDate($eShop, $eDate));

		$this->assertTrue($catalog !== NULL, 'le catalogue porte la cellule que la réponse vise');
		$this->assertEquals($catalog->innerHTML, $this->getInnerHtml($answer['#catalog-available-'.$eOffer['id']]), 'dans le catalogue');

		$cell = $delivery->getElementById('product-available-'.$eOffer['id']);

		$this->assertTrue($cell !== NULL, 'la livraison porte la cellule que la réponse vise');
		$this->assertEquals($cell->innerHTML, $this->getInnerHtml($answer['#product-available-'.$eOffer['id']]), 'dans la livraison');
		$this->assertEquals('Pas en vente', $this->getPhoneText($cell), 'qui dit l\'état une fois à toutes les largeurs');

		$this->assertTrue($delivery->getElementById('catalog-available-'.$eOffer['id']) === NULL, 'la cellule du catalogue n\'a pas de double derrière son panneau');

	}

	/** Une offre propre à une livraison garde la corbeille de son rang, et son panneau ne parle pas d'un catalogue. */
	public function testADeliveryOfferIsNotRemovedFromACatalog(): void {

		$eShop = $this->createShop('Boutique du téléphone '.uniqid(), ['hasPoint' => FALSE]);
		$eDate = $this->createDate($eShop, new Catalog(), $this->createProduct('zz Carottes'));

		$eOffer = Offer::model()->select(Offer::getSelection())->whereDate($eDate)->get();

		$this->assertTrue($eOffer->notEmpty(), 'l\'offre de la livraison est créée');
		$this->assertEquals([], $this->getPanelDelete($eOffer), 'son panneau n\'a pas de suppression');

		$row = $this->getPhoneDocument($this->renderDate($eShop, $eDate))->querySelector('[data-ajax="/catalog/offer:doDelete"][post-id="'.$eOffer['id'].'"]');

		$this->assertTrue($row !== NULL, 'témoin : son rang garde la sienne au téléphone');

	}

	/* ---------- Le décor ---------- */

	private function createCatalog(string $type = Catalog::PRIVATE, string $availability = Catalog::CUSTOM): Catalog {

		$eCatalog = new Catalog(['structure' => $this->eStructure]);

		$fw = new \FailWatch();
		$eCatalog->build(CatalogLib::getPropertiesCreate(), ['name' => 'Catalogue du téléphone '.uniqid(), 'type' => $type, 'availability' => $availability], new \PropertyList('create'));

		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		CatalogLib::create($eCatalog);

		// `Offer::getSelection()` lit le catalogue par `CatalogLib::ask()`, qui garde ceux de la structure
		new \ReflectionProperty(CatalogCrud::class, 'cache')->setValue(NULL, []);

		return $eCatalog;

	}

	/** Le produit entre au catalogue par le geste de sa page, à son prix, puis l'offre prend `$properties`. */
	private function createOffer(Catalog $eCatalog, \product\Product $eProduct, array $properties = []): Offer {

		$fw = new \FailWatch();

		$cProduct = \product\ProductLib::getForType($this->eStructure, $eCatalog['type']);
		$cOffer = OfferLib::prepareCollection($eCatalog, $cProduct, [0 => $eProduct['id']], [
			'available' => [0 => ''],
			'price' => [0 => $properties['price'] ?? $eProduct[$eCatalog['type'].'Price']],
			'priceDiscount' => [0 => $properties['priceDiscount'] ?? ''],
			'packaging' => [0 => $properties['packaging'] ?? '']
		]);

		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		OfferLib::createCollection($eCatalog, $cOffer);

		$eOffer = $this->getOffer($eCatalog, $eProduct);

		$this->assertTrue($eOffer->notEmpty(), 'l\'offre du décor est créée');

		unset($properties['price'], $properties['priceDiscount'], $properties['packaging']);

		if($properties !== []) {
			// Sans build() : l'état du décor, dont la saisie n'est pas éprouvée ici
			OfferLib::update($eOffer->merge($properties), array_keys($properties));
		}

		return $this->getOffer($eCatalog, $eProduct);

	}

	/**
	 * Une famille en prix commun, entrée au catalogue à 4,50 € au lieu des 3,00 € du produit par sa première variante. La
	 * seconde entre à 7,00 € : son prix la laisse détachée de la tête.
	 *
	 * @return array [la tête, la première variante, la seconde]
	 */
	private function createFamily(Catalog $eCatalog): array {

		$eProductFirst = $this->createProduct('zz Boite de 6');
		$eProductPrincipal = \product\VariantLib::enable(\product\ProductLib::getById($eProductFirst['id']), \product\Product::SHARED, 'zz Œufs');

		$this->assertTrue($eProductPrincipal->notEmpty(), 'la famille du décor est créée');

		$eProductSecond = $this->createProduct('zz Boite de 12', ['variantOf' => $eProductPrincipal]);

		$eOfferFirst = $this->createOffer($eCatalog, $eProductFirst, ['price' => 4.5]);
		$eOfferSecond = $this->createOffer($eCatalog, $eProductSecond, ['price' => 7.0]);

		$this->assertTrue($eOfferFirst['variantOf']->notEmpty(), 'la première variante suit la tête de sa famille');
		$this->assertTrue($eOfferSecond['variantOf']->empty(), 'la seconde en est détachée');

		return [$this->getOffer($eCatalog, $eProductPrincipal), $eOfferFirst, $eOfferSecond];

	}

	private function getOffer(Catalog $eCatalog, \product\Product $eProduct): Offer {
		return Offer::model()->select(Offer::getSelection())->whereCatalog($eCatalog)->whereProduct($eProduct)->get();
	}

	/** Une livraison à venir qui vend un catalogue, ou un produit à elle. */
	private function createDate(\shop\Shop $eShop, Catalog $eCatalog, \product\Product $eProduct = new \product\Product()): \shop\Date {

		$eDate = new \shop\Date([
			'shop' => $eShop,
			'type' => \shop\Date::PRIVATE,
			'structure' => $this->eStructure,
			'status' => \shop\Date::ACTIVE,
			'orderStartAt' => \Clock::datetime(),
			'orderEndAt' => date('Y-m-d H:i:s', strtotime(\Clock::datetime().' +5 day')),
			'deliveryDate' => date('Y-m-d', strtotime(\Clock::datetime().' +7 day')),
			'points' => [],
			'catalogs' => $eCatalog->empty() ? NULL : [$eCatalog['id']],
			'source' => $eCatalog->empty() ? 'date-direct' : 'date-catalog',
			'cOffer' => $eProduct->empty() ? new \Collection() : new \Collection([new Offer(['catalog' => new Catalog(), 'product' => $eProduct, 'price' => $eProduct['privatePrice'], 'priceInitial' => NULL])])
		]);

		// Sans build() : une livraison du décor, dont les dates n'ont pas à passer la saisie
		\shop\DateLib::create($eDate);

		return $eDate;

	}

	/** Une personne de la structure qui ne la gère pas. Par le cache du processus : aucun rôle du décor n'est aussi étroit. */
	private function connectAs(bool $selling): void {

		$eUser = new \user\User(['id' => PHP_INT_MAX]);
		\user\ConnectionLib::setOnline($eUser);

		\structure\MemberLib::clearCache();
		new \ReflectionProperty(\structure\MemberLib::class, 'cMemberOnline')->setValue(NULL, [$eUser['id'] => new \Collection([
			$this->eStructure['id'] => new \structure\Member([
				'structure' => $this->eStructure,
				'role' => new \structure\Role(['admin' => FALSE, 'selling' => $selling, 'accounting' => \structure\Role::DENIED]),
			]),
		])]);

	}

	/* ---------- Les écrans ---------- */

	private function replay(string $request, string $name, array $input, string $method = 'GET'): \stdClass {

		$action = $this->replayPage($request, $name, $method, $this->getAdmin(), $input);

		if($action instanceof \ViewAction === FALSE) {
			throw new \Exception($this->describeThrown($action));
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

	}

	/** Ce que la page d'un catalogue prépare. */
	private function getData(Catalog $eCatalog): \stdClass {
		return $this->replay('catalog/catalog', 'show', ['id' => $eCatalog['id']]);
	}

	private function renderData(\stdClass $data): string {
		return new OfferUi()->getUpdateCatalog($data->e['structure'], $data->e, $data->e['cOffer'], $data->e['cCategory']);
	}

	private function render(Catalog $eCatalog): string {

		$this->setAdminOnline();

		return $this->renderData($this->getData($eCatalog));

	}

	/** Les produits de la livraison, tels que la page de la boutique les charge et les rend. */
	private function renderDate(\shop\Shop $eShop, \shop\Date $eDateSeed): string {

		$this->setAdminOnline();

		$eDate = \shop\DateLib::getById($eDateSeed['id']);
		$eDate['shop'] = $eShop;

		\shop\DateLib::loadManagement($this->eStructure, $eShop, $eDate, new \structure\Structure(), \structure\Member::CUSTOMER, 0);

		return new OfferUi()->getUpdateDate($this->eStructure, $eShop, $eDate, FALSE);

	}

	/** Ce qu'envoie la suppression au pied du panneau d'une offre, et ce qu'elle demande ; vide quand il n'en a pas. */
	private function getPanelDelete(Offer $eOffer): array {

		$this->setAdminOnline();

		$data = $this->replay('catalog/offer', 'update', ['id' => $eOffer['id']]);
		$link = $this->getPhoneDocument(new OfferUi()->update($data->e)->body)->querySelector('a[data-ajax="/catalog/offer:doDelete"]');

		return ($link === NULL) ? [] : [$link->getAttribute('data-ajax'), $link->getAttribute('post-id'), $link->getAttribute('data-confirm')];

	}

	/** La réponse au changement d'état de l'offre : le HTML que chaque cellule visée reçoit. */
	private function getAnswer(Offer $eOffer, string $status): array {

		$data = $this->replay('catalog/offer', 'doUpdateStatus', ['id' => $eOffer['id'], 'status' => $status], 'POST');

		$this->setAdminOnline();

		$template = new \AjaxTemplate();
		$view = $this->getView('catalog/offer', 'doUpdateStatus');

		new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);

		$cells = [];

		foreach($template->formatInstructions() as $instruction) {

			foreach($instruction[2] ?? [] as $change) {
				if($change[0] === 'innerHtml') {
					$cells[$instruction[1]] = $change[1][0];
				}
			}

		}

		return $cells;

	}

	/* ---------- La lecture d'un rang ---------- */

	/** Le HTML d'une réponse, passé par le même analyseur que la page à laquelle il se compare. */
	private function getInnerHtml(string $html): string {
		return $this->getServedDocument('<div id="answer">'.$html.'</div>')->getElementById('answer')->innerHTML;
	}

	private function readHead(\Dom\Element $table): array {
		return array_values(array_filter(array_map($this->getPhoneText(...), iterator_to_array($table->querySelectorAll('thead th')))));
	}

	private function getRow(\Dom\HTMLDocument $document, Offer $eOffer): \Dom\Element {
		return $document->getElementById('product-switch-'.$eOffer['id'])?->closest('tr') ??
			$document->getElementById('catalog-available-'.$eOffer['id'])?->closest('tr') ??
			throw new \Exception('L\'offre '.$eOffer['id'].' n\'a pas de rang');
	}

	private function readAvailability(\Dom\HTMLDocument $document, Offer $eOffer): string {
		return $this->getPhoneText($document->getElementById('catalog-available-'.$eOffer['id']));
	}

	/** Le stock d'un rang, et les adresses que son toucher ouvre. */
	private function readStock(\Dom\HTMLDocument $document, Offer $eOffer): array {
		return [$this->readAvailability($document, $eOffer), $this->getGestures($document->getElementById('catalog-available-'.$eOffer['id']))];
	}

	/** Le prix du rang, hors du nom, qui porte aussi le prix de base, et s'il se dit propre au catalogue. */
	private function readPrice(\Dom\HTMLDocument $document, Offer $eOffer): array {

		$row = $this->getRow($document, $eOffer);
		$text = implode(' ', array_map($this->getPhoneText(...), array_slice(iterator_to_array($row->children), 2)));

		preg_match_all('/\d+,\d{2}\s€/u', $text, $prices);

		return [implode(' ', $prices[0]), str_contains($text, 'Un prix est défini pour ce catalogue.')];

	}

	/**
	 * La barre que lit la case d'une offre : son identifiant, ses gestes, et les offres que son groupe compte. NULL quand le
	 * document en a deux du même nom, dont le script ne prendrait que la première, ou aucune.
	 */
	private function readBar(\Dom\HTMLDocument $document, \Dom\Element $checkbox): ?array {

		$group = $checkbox->closest('[data-batch]')->getAttribute('data-batch');
		$bars = $document->querySelectorAll($group);

		if($bars->length !== 1) {
			return NULL;
		}

		return [
			'id' => $bars[0]->id,
			'gestures' => array_map($this->getPhoneText(...), iterator_to_array($bars[0]->querySelectorAll('.batch-item'))),
			'offers' => $this->getValues($document->querySelectorAll('[data-batch="'.$group.'"] [name="batch[]"]')),
		];

	}

	private function getValues(\Dom\NodeList $checkboxes): array {
		return array_map(fn(\Dom\Element $checkbox) => $checkbox->getAttribute('value'), iterator_to_array($checkboxes));
	}

	/**
	 * Coche tour à tour chaque case dans node, par le script qu'elle porte et `offer.js` tel quel : les offres qu'elle coche, et
	 * la barre qu'elle ouvre.
	 *
	 * @param \Dom\Element[] $checkboxes
	 */
	private function touch(\Dom\HTMLDocument $document, array $checkboxes): array {

		$handlers = array_map(fn(\Dom\Element $checkbox) => $checkbox->getAttribute('oninput') ?? $checkbox->getAttribute('onclick'), $checkboxes);

		$calls = $this->evalNode('
			const vm = require("vm");
			const source = require("fs").readFileSync('.json_encode(__DIR__.'/../static/js/offer.js').', "utf8");
			let call;

			// Une zone est un sélecteur du document, ou un ancêtre de la case touchée
			const context = vm.createContext({
				qs: selector => ({selector}),
				CheckboxField: {all: (zone, checked, selector) => { call.fields = {...zone, checked, field: selector}; }},
				Batch: {changeSelection: batch => { call.batch = batch; }}
			});

			vm.runInContext(source + ";globalThis.CatalogOffer = CatalogOffer;", context);

			process.stdout.write(JSON.stringify('.json_encode($handlers).'.map(handler => {
				call = {fields: null, batch: null};
				vm.runInContext("(function() { "+ handler +" })", context).call({checked: true, firstParent: ancestor => ({ancestor})});
				return call;
			})));
		') ?? [];

		$touched = [];

		foreach($calls as $position => ['fields' => $fields, 'batch' => $batch]) {

			$checkbox = $checkboxes[$position];

			if($fields === NULL) {
				$checked = [$checkbox->getAttribute('value')];
			} else {
				$zone = isset($fields['selector']) ? $document->querySelector($fields['selector']) : $checkbox->closest($fields['ancestor']);
				$checked = $this->getValues($zone->querySelectorAll($fields['field']));
			}

			$touched[] = [$checked, ltrim($batch, '#')];

		}

		return $touched;

	}

	/** Ce qu'une personne peut toucher : l'adresse que chaque lien ouvre ou envoie, ou la propriété qu'il corrige sur place. */
	private function getGestures(\Dom\Element $element): array {

		$gestures = [];

		foreach($element->querySelectorAll('a, button:not([disabled]), [onclick]') as $node) {
			$gestures[] = $node->getAttribute('post-property') ?? $node->getAttribute('href') ?? $node->getAttribute('data-ajax') ?? $node->getAttribute('onclick') ?? $this->getPhoneText($node);
		}

		return $gestures;

	}

}
?>
