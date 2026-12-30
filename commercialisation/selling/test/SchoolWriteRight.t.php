<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Une ferme école ouvre la lecture de ses ventes à tout compte connecté (`Structure::canSelling()`), jamais leur
 * écriture (`Structure::canWriteSelling()`). Chaque geste se rejoue par un compte qui n'est pas membre, refusé sur son
 * droit et sans rien changer, puis par un membre qui vend sans administrer, qui garde le sien.
 *
 * Le refus attendu est celui du droit (`NotAllowedAction`) et non celui de l'état (`NotExpectedAction`) : un geste que
 * seul l'état arrête s'ouvrirait le jour où l'état change.
 *
 * F1 devient une école dans la transaction de chaque méthode, avec les produits, les offres et le lien de paiement que
 * la méthode éprouve.
 *
 * Lancement : dev/test package=selling file=SchoolWriteRight
 */
class SchoolWriteRightTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	const EMAIL_OUTSIDE = 'decor.f2.admin@example.org';
	const EMAIL_SELLER = 'decor.f1.observateur@example.org';

	private \user\User $eUserInitial;
	private array $producerTypesInitial = [];

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	public function init(): void {

		parent::init();

		$this->eUserInitial = \user\ConnectionLib::getOnline();

	}

	public function setUp(): void {

		parent::setUp();

		$this->producerTypesInitial = new \ReflectionProperty(\structure\Structure::class, 'producerType')->getValue();

	}

	public function tearDown(): void {

		$this->setProducerType(\structure\Structure::REAL, $this->producerTypesInitial);
		$this->connect($this->eUserInitial);

		parent::tearDown();

	}

	public function testOffer(): void {

		$eCatalog = $this->createCatalog();
		$eProduct = $this->createProduct('Produit à ajouter '.uniqid());
		$eOffer = $this->createOffer($eCatalog);
		$eOfferCollection = $this->createOffer($eCatalog);

		$this->checkGestures([
			[
				'catalog/offer', 'doCreateCollection',
				['catalog' => (string)$eCatalog['id'], 'products' => [(string)$eProduct['id']], 'priceInput' => ['including'], 'price' => ['2.5'], 'priceDiscount' => [''], 'available' => ['']],
				fn() => \catalog\Offer::model()->whereCatalog($eCatalog)->whereProduct($eProduct)->count()
			],
			[
				'catalog/offer', '/@module/catalog/Offer/doQuick',
				['id' => (string)$eOffer['id'], 'property' => 'available', 'available' => '7'],
				fn() => \catalog\Offer::model()->whereId($eOffer)->getValue('available')
			],
			[
				'catalog/offer', 'doDelete',
				['id' => (string)$eOffer['id']],
				fn() => \catalog\Offer::model()->whereId($eOffer)->count()
			],
			[
				'catalog/offer', 'doDeleteCollection',
				['ids' => [(string)$eOfferCollection['id']]],
				fn() => \catalog\Offer::model()->whereId($eOfferCollection)->count()
			],
		]);

	}

	public function testStock(): void {

		$eProduct = $this->createProduct('Produit suivi '.uniqid());

		$eStockBookmark = new \product\StockBookmark([
			'structure' => $this->eStructure,
			'product' => $eProduct,
			'plant' => $this->getPlant(),
			'variety' => new \plant\Variety(),
			'unit' => \product\StockBookmark::KG,
			'createdBy' => $this->eUserInitial,
		]);

		// Par le modèle : `StockLib::remember()` partirait d'une tâche de récolte, que le geste éprouvé ne lit pas
		\product\StockBookmark::model()->insert($eStockBookmark);

		$input = ['id' => (string)$eProduct['id']];
		$status = fn() => \product\Product::model()->whereId($eProduct)->getValue('stockStatus');

		$this->checkGestures([
			['product/stock', 'doDeleteBookmarks', $input, fn() => \product\StockBookmark::model()->whereProduct($eProduct)->count()],
			['product/stock', 'doEnableStock', $input, $status],
			['product/stock', 'doUpdate', $input + ['quantity' => '12', 'comment' => ''], fn() => \product\Product::model()->whereId($eProduct)->getValue('stock')],
			['product/stock', 'doDisableStock', $input, $status],
		]);

	}

	/** La liste des stocks se lit sans un lien vers les pages qui refusent le non-membre : au téléphone, tout le rang y mènerait. */
	public function testStockList(): void {

		$eProduct = $this->createProduct('Produit suivi '.uniqid());
		$eProductUnlimited = $this->createProduct('Produit illimité '.uniqid());

		\product\StockLib::enable($eProduct);
		\product\StockLib::set($eProduct, 12.0);
		\product\StockLib::enable($eProductUnlimited);

		$eStockBookmark = new \product\StockBookmark([
			'structure' => $this->eStructure,
			'product' => $eProduct,
			'plant' => $this->getPlant(),
			'variety' => new \plant\Variety(),
			'unit' => \product\StockBookmark::KG,
			'createdBy' => $this->eUserInitial,
		]);

		// Par le modèle : `StockLib::remember()` partirait d'une tâche de récolte, dont la liste ne montre que le nombre
		\product\StockBookmark::model()->insert($eStockBookmark);

		$this->openSchool();

		$read = function(\user\User $eUser): array {

			$thrown = $this->replayPage('selling/index', '/ferme/{id}/stocks', 'GET', $eUser, ['id' => (string)$this->eStructure['id']]);

			if($thrown instanceof \ViewAction === FALSE) {
				throw new \Exception('La liste des stocks ne s\'ouvre pas : '.$this->describeThrown($thrown));
			}

			$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$this->renderReplayed($thrown, 'selling/index', '/ferme/{id}/stocks'), LIBXML_NOERROR);

			return [
				iterator_to_array($document->querySelectorAll('.stock-item-table tbody :is([href*="/product/stock:"], [data-ajax*="/product/stock:"])')),
				trim(preg_replace('/\s+/u', ' ', $document->querySelector('.stock-item-table')->textContent)),
				array_map(fn($value) => $value->textContent.' '.$value->getAttribute('data-unit'), iterator_to_array($document->querySelectorAll('.stock-item-table tbody [data-unit]'))),
			];

		};

		[$gestures, $text, $stocks] = $read($this->connect($this->getUserByEmail(self::EMAIL_OUTSIDE)));

		$this->assertEquals([], array_map(fn($gesture) => $gesture->getAttribute('href') ?? $gesture->getAttribute('data-ajax'), $gestures), 'le non-membre n\'a aucun geste');
		$this->assertEquals([1, 1], [preg_match('/'.preg_quote($eProduct['name']).'\s*12\s*kg/u', $text), preg_match('/'.preg_quote($eProductUnlimited['name']).'\s*Illimité/u', $text)], 'il lit les deux stocks : '.$text);
		$this->assertEquals([], array_diff(['12 kg', 'Illimité kg'], $stocks), 'au téléphone, l\'unité suit chaque stock');

		[$gestures] = $read($this->connectSeller());

		$this->assertTrue(count($gestures) > 0, 'le membre qui vend garde les siens');

	}

	/**
	 * Le lien porte un identifiant chez Stripe quand l'installation déclare Stripe. La copie publiée ne déclare aucun
	 * prestataire (elle retire `connector/`), et un lien ouvert chez un prestataire absent ne se désactive pas
	 * (`PartnerLib::deactivateLink()`) : le lien n'y existe que chez nous, et sa suppression ne demande rien à personne.
	 */
	public function testLink(): void {

		$eLink = new \payment\Link([
			'source' => \payment\Link::WALLET,
			'customer' => $this->getCustomer(),
			'structure' => $this->eStructure,
			'amountIncludingVat' => 12.50,
			'paymentLinkId' => (\payment\PartnerLib::getProvider(\payment\Link::STRIPE) === NULL) ? NULL : 'plink_zzTest'.uniqid(),
			'validUntil' => new \DateTimeImmutable(\Clock::date())->modify('+10 days')->format('Y-m-d'),
			'status' => \payment\Link::ACTIVE,
		]);

		// Posé par le modèle : LinkLib::create() crée le lien chez le prestataire de paiement
		\payment\Link::model()->insert($eLink);

		$this->openSchool();

		// Refusé au seul non-membre : le geste du membre écrirait au client
		$this->checkRefused('payment/link', 'doSend', ['id' => (string)$eLink['id']], fn() => \payment\Link::model()->whereId($eLink)->getValue('sentToClientAt'));

		$this->checkGestures([
			[
				'payment/link', 'doDelete',
				['id' => (string)$eLink['id']],
				fn() => \payment\Link::model()->whereId($eLink)->getValue('status')
			],
		]);

	}

	/** L'état ferme déjà les articles d'une école à tous (`Item::acceptWrite()`) : le geste du membre se juge sur son droit. */
	public function testItem(): void {

		$eSale = $this->createSale(properties: ['preparationStatus' => Sale::CONFIRMED]);
		$this->createItem($eSale, $this->getProduct());

		$eItem = Item::model()
			->select(Item::getSelection())
			->whereSale($eSale)
			->get();

		$this->openSchool();

		$count = fn() => Item::model()->whereSale($eSale)->count();

		$this->checkRefused('selling/item', 'doDelete', ['id' => (string)$eItem['id']], $count);
		$this->checkRefused('selling/item', 'doDeleteCollection', ['ids' => [(string)$eItem['id']]], $count);

		$this->connectSeller();
		$this->assertTrue($eItem->canWrite(), 'le membre qui vend garde le droit d\'écrire un article');

	}

	/** Ces deux droits ne sont lus par aucune route d'écriture, ou après le refus de la page : ils se jugent seuls. */
	public function testRightsWithoutRoute(): void {

		$this->openSchool();

		$elements = [
			new \mail\Email(['structure' => $this->eStructure]),
			new \amap\DistributionContent(['contractProduct' => ['contract' => ['producer' => ['producer' => $this->eStructure]]]]),
		];

		foreach($elements as $e) {

			$this->connect($this->getUserByEmail(self::EMAIL_OUTSIDE));
			$this->assertFalse($e->canWrite(), $e->getModule().' : refusé au non-membre');

			$this->connectSeller();
			$this->assertTrue($e->canWrite(), $e->getModule().' : gardé par le membre qui vend');

		}

	}

	/** @param array<int, array{0: string, 1: string, 2: array, 3: \Closure}> $gestures La page, l'action, ce qui est posté, et ce que le geste change */
	private function checkGestures(array $gestures): void {

		$this->openSchool();

		foreach($gestures as [$request, $name, $input, $read]) {

			$this->checkRefused($request, $name, $input, $read);

			$before = $read();
			$thrown = $this->replayPage($request, $name, 'POST', $this->connectSeller(), $input);

			$this->assertTrue($before !== $read(), $request.':'.$name.' : le membre qui vend garde son geste, '.get_class($thrown).' '.$thrown->getMessage());

		}

	}

	private function checkRefused(string $request, string $name, array $input, \Closure $read): void {

		$eUser = $this->connect($this->getUserByEmail(self::EMAIL_OUTSIDE));

		if($this->assertDecorPresent(
			$this->eStructure->isMember() === FALSE and $this->eStructure->canSelling(),
			self::EMAIL_OUTSIDE.' lit les ventes de l\'école sans en être membre'
		) === FALSE) {
			return;
		}

		$before = $read();
		$thrown = $this->replayPage($request, $name, 'POST', $eUser, $input);

		$this->assertTrue($thrown instanceof \NotAllowedAction, $request.':'.$name.' : le droit refuse le non-membre, reçu '.get_class($thrown).' '.$thrown->getMessage());
		$this->assertEquals($before, $read(), $request.':'.$name.' : le non-membre n\'a rien changé');

	}

	/** Le type s'écrit en base, dans la transaction : la page rejouée relit la structure. */
	private function openSchool(): void {

		\structure\Structure::model()
			->whereId($this->eStructure)
			->update(['producerType' => \structure\Structure::SCHOOL]);

		$this->setProducerType(\structure\Structure::SCHOOL, []);

	}

	private function setProducerType(string $producerType, array $producerTypes): void {

		new \ReflectionProperty(\structure\Structure::class, 'producerType')->setValue(NULL, $producerTypes);
		$this->eStructure['producerType'] = $producerType;

	}

	private function createCatalog(): \catalog\Catalog {

		$eCatalog = new \catalog\Catalog([
			'structure' => $this->eStructure,
			'name' => 'Catalogue '.uniqid(),
			'type' => \catalog\Catalog::PRIVATE,
			'status' => \catalog\Catalog::ACTIVE,
		]);

		// Sans build() : il ne jugerait que le nom saisi
		\catalog\CatalogLib::create($eCatalog);

		return \catalog\CatalogLib::getById($eCatalog['id']);

	}

	private function createOffer(\catalog\Catalog $eCatalog): \catalog\Offer {

		$eOffer = new \catalog\Offer([
			'structure' => $this->eStructure,
			'type' => \catalog\Offer::PRIVATE,
			'shop' => new \shop\Shop(),
			'date' => new \shop\Date(),
			'catalog' => $eCatalog,
			'product' => $this->createProduct('Produit du catalogue '.uniqid()),
			'price' => 1.0,
			'priceInitial' => NULL
		]);

		// Sans build() : il jugerait le prix que saisit le producteur ; le test n'éprouve que l'offre posée
		\catalog\OfferLib::create($eOffer);

		return $eOffer;

	}

	private function getUserByEmail(string $email): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail($email)
			->get();

	}

	/** Les adhésions de la personne précédente resteraient en mémoire, et le droit se jugerait sur elles. */
	private function connect(\user\User $eUser): \user\User {

		\user\ConnectionLib::setOnline($eUser);
		\structure\MemberLib::clearCache();

		return $eUser;

	}

	/** Aucun rôle du décor ne vend sans administrer. Le rôle s'ouvre sur une copie, en mémoire : écrit en base, il entrerait dans le cache des rôles que partage la dev. */
	private function connectSeller(): \user\User {

		$eUser = $this->connect($this->getUserByEmail(self::EMAIL_SELLER));

		$eMember = $this->eStructure->getMember();

		$this->assertDecorPresent($eMember->notEmpty() and $eMember['role']['admin'] === FALSE, self::EMAIL_SELLER.' est membre de l\'école sans l\'administrer');

		$eMember['role'] = clone $eMember['role'];
		$eMember['role']['selling'] = TRUE;

		return $eUser;

	}

}
?>
