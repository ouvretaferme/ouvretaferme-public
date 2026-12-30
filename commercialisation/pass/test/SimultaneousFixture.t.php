<?php
namespace pass;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';
require_once __DIR__.'/../../selling/test/DecorLockFixture.php';
require_once __DIR__.'/SimultaneousDatabaseFixture.php';

/**
 * Le décor des gestes simultanés (`SimultaneousDatabaseFixture::play()`), validé en base, l'autre personne ne voyant rien
 * d'une transaction de test : des clients, des produits, des offres et des abonnements de structures de référence,
 * reconnus par leur nom, la constante `DECOR` de chaque classe, et retirés après chaque cas, comme ce qu'une passe
 * interrompue a laissé. Ils s'écrivent sans leur Lib, dont la souscription tire des numéros de document : le compteur est
 * une ligne de la structure, que partagent tous les tests lancés au même moment. « Marquer livrée » et un débit de la
 * cagnotte signent une vente : le verrou des décors validés (`\selling\DecorLockFixture`) couvre donc chaque cas.
 */
abstract class SimultaneousFixtureTest extends \Test {

	use \structure\StructureConnectionFixture;
	use \selling\DecorLockFixture;

	const TODAY = '2026-11-29 10:00:00';

	// Les jeudis de décembre 2026, un par livraison
	const DATES = ['2026-12-10', '2026-12-17', '2026-12-24', '2026-12-31'];
	const PRICE = 40.0;

	protected \structure\Structure $eStructure;

	// Les structures où le décor s'écrit, celle du test et celles qu'une classe ajoute
	protected \Collection $cStructure;

	protected \selling\Customer $eCustomer;
	protected \product\Product $eProduct;

	private ?array $structuresBefore = NULL;

	// F9, où aucun test ne compte ce que le décor valide, comme `WalletDebitLockTest::init()`
	public function init(): void {

		$this->eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F9);
		$this->cStructure = new \Collection([$this->eStructure]);

	}

	public function setUp(): void {

		$this->structuresBefore = PassSetting::$structures;
		PassSetting::$structures = $this->cStructure->getIds();

		$this->eCustomer = new \selling\Customer();

		$this->setClock(self::TODAY);

		// Un administrateur de la structure, que la route de « Marquer livrée » demande
		\user\ConnectionLib::setOnline(\user\UserLib::getById((\api\ApiSetting::$devAccessTokenUser)($this->eStructure['id'])['id']));

		$this->openStructure($this->eStructure);

		$this->takeDecorLock();

		// Ce qu'une passe interrompue a laissé, quel que soit son âge : sous le verrou, aucune autre n'est en cours
		$this->clean();

		$this->eCustomer = $this->createCustomer($this->eStructure);
		$this->eProduct = $this->createProduct($this->eStructure);

	}

	public function tearDown(): void {

		try {

			if($this->eCustomer->notEmpty()) {
				$this->clean();
			}

		} finally {

			$this->releaseDecorLock();

			PassSetting::$structures = $this->structuresBefore;

			\user\ConnectionLib::setOnline(new \user\User());

		}

	}

	/** La livraison de rang `$position` faite le jour prévu, relue. */
	protected function setDone(Pass $ePass, int $position): Delivery {

		$eDelivery = $this->getDelivery($ePass, $position);

		// Sans `DeliveryLib::done()`, dont la vente tire un numéro de document et signe
		Delivery::model()->update($eDelivery, ['status' => Delivery::DONE, 'doneAt' => $eDelivery['date'].' 18:00:00']);

		return $this->getDelivery($ePass, $position);

	}

	/** Sans le Lib, qui tire un numéro de document : build() n'aurait à vérifier que ces valeurs, toutes du décor. */
	protected function createCustomer(\structure\Structure $eStructure, float $wallet = 100.0): \selling\Customer {

		$eCustomer = new \selling\Customer([
			'structure' => $eStructure,
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'firstName' => 'Client',
			'lastName' => static::DECOR,
			'name' => 'Client '.static::DECOR,
			'email' => 'simultaneous-gestures@example.org',
			'wallet' => $wallet,
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		\selling\Customer::model()->insert($eCustomer);

		return $eCustomer;

	}

	/** Le produit d'abonnement, comme `OfferLib::create()` l'écrit. */
	protected function createProduct(\structure\Structure $eStructure): \product\Product {

		$eProduct = new \product\Product([
			'name' => static::DECOR,
			'structure' => $eStructure,
			'profile' => \product\Product::PASS,
			'unit' => NULL,
			'private' => TRUE,
			'pro' => FALSE,
			'vat' => array_key_first(\product\ProductSetting::getVatRates($eStructure)),
			'organic' => \product\Product::NO,
			'qualities' => new \Set(),
			'status' => \product\Product::SPECIAL,
			'discountable' => FALSE,
			'duplicateOf' => new \product\Product(),
		]);

		\product\Product::model()->insert($eProduct);

		return $eProduct;

	}

	/** Une offre de quatre dates, réglée en une fois, sauf `$values`. */
	protected function createOffer(array $values = []): Offer {

		$eOffer = new Offer($values + [
			'structure' => $this->eStructure,
			'name' => static::DECOR,
			'type' => Offer::DATES,
			'deliveries' => count(self::DATES),
			'frequency' => NULL,
			'weekday' => NULL,
			'dates' => self::DATES,
			'price' => self::PRICE,
			'paymentMode' => Offer::SUBSCRIPTION,
			'product' => $this->eProduct,
		]);

		Offer::model()->insert($eOffer);

		return $this->loadOffer($eOffer);

	}

	/**
	 * Ce que la souscription du client écrit, sans facture : la vente, sauf `$sale`, les livraisons à `$dates` et l'échéance
	 * de la première.
	 */
	protected function createPass(Offer $eOffer, array $dates = self::DATES, array $sale = []): Pass {

		$ePass = $this->createPassAlone($eOffer, $dates, $sale);
		$this->createDeliveries($ePass, $dates);

		if($eOffer->isWallet() === FALSE) {

			$ePayment = new Payment([
				'pass' => $ePass,
				'structure' => $eOffer['structure'],
				'position' => 1,
				'dueAt' => $dates[0],
				'amount' => self::PRICE,
			]);

			Payment::model()->insert($ePayment);

		}

		return $ePass;

	}

	/** La vente et l'abonnement seuls, les livraisons à `$dates` restant à écrire (`createDeliveries()`). */
	protected function createPassAlone(Offer $eOffer, array $dates = self::DATES, array $sale = []): Pass {

		$eSale = $this->createSale($sale + [
			'structure' => $eOffer['structure'],
			'preparationStatus' => \selling\Sale::DELIVERED,
			'paymentStatus' => \selling\Sale::NOT_PAID,
			'priceIncludingVat' => self::PRICE,
			'priceExcludingVat' => self::PRICE,
		]);

		$ePass = new Pass([
			'structure' => $eOffer['structure'],
			'offer' => $eOffer,
			'customer' => $eSale['customer'],
			'sale' => $eSale,
			'price' => self::PRICE,
			'deliveries' => count($dates),
			'startAt' => $dates[0],
		]);

		Pass::model()->insert($ePass);

		\selling\Sale::model()->update($eSale, ['pass' => $ePass]);

		return $ePass;

	}

	/** Les livraisons d'un abonnement, une par date, comme sa souscription les écrit. */
	protected function createDeliveries(Pass $ePass, array $dates = self::DATES): void {

		foreach($dates as $rank => $date) {

			$eDelivery = new Delivery([
				'pass' => $ePass,
				'structure' => $ePass['structure'],
				'position' => $rank + 1,
				'date' => $date,
				'dateInitial' => $date,
			]);

			Delivery::model()->insert($eDelivery);

		}

	}

	protected function createSale(array $values): \selling\Sale {

		$eSale = new \selling\Sale($values + [
			'structure' => $this->eStructure,
			'profile' => \selling\Sale::SALE,
			'customer' => $this->eCustomer,
			'type' => \selling\Customer::PRIVATE,
			'taxes' => \selling\Sale::INCLUDING,
			'hasVat' => TRUE,
			'vatApplication' => \selling\Sale::NORMAL,
			'deliveredAt' => \Clock::date(),
			'shop' => new \shop\Shop(),
			'shopDate' => new \shop\Date(),
		]);

		\selling\Sale::model()->insert($eSale);

		return $eSale;

	}

	protected function loadOffer(Offer $eOffer): Offer {
		return OfferLib::getById($eOffer['id']);
	}

	protected function getDelivery(Pass $ePass, int $position): Delivery {

		return Delivery::model()
			->select(Delivery::getSelection() + ['pass' => Pass::getSelection()])
			->wherePass($ePass)
			->wherePosition($position)
			->get();

	}

	/** @return array{0: ?string, 1: string} */
	protected function readDelivery(Pass $ePass, int $position): array {

		$eDelivery = $this->getDelivery($ePass, $position);

		return [$eDelivery['date'], $eDelivery['status']];

	}

	protected function clean(): void {

		$cOffer = Offer::model()
			->select(['id'])
			->whereStructure('IN', $this->cStructure)
			->whereName(static::DECOR)
			->getCollection();

		if($cOffer->notEmpty()) {

			$cPass = Pass::model()
				->select(['id'])
				->whereOffer('IN', $cOffer)
				->getCollection();

			if($cPass->notEmpty()) {
				Delivery::model()->wherePass('IN', $cPass)->delete();
				Payment::model()->wherePass('IN', $cPass)->delete();
				Pass::model()->whereId('IN', $cPass)->delete();
			}

			Offer::model()->whereId('IN', $cOffer)->delete();

		}

		$cCustomer = \selling\Customer::model()
			->select(['id'])
			->whereStructure('IN', $this->cStructure)
			->whereLastName(static::DECOR)
			->getCollection();

		if($cCustomer->notEmpty()) {

			$cSale = \selling\Sale::model()
				->select(['id'])
				->whereStructure('IN', $this->cStructure)
				->whereCustomer('IN', $cCustomer)
				->getCollection();

			// Ensemble : un test lancé au même moment lirait une vente réglée sans ses règlements
			if($cSale->notEmpty()) {

				\selling\Sale::model()->playTransaction(function() use($cSale) {

					\selling\History::model()->whereSale('IN', $cSale)->delete();
					\payment\Payment::model()->whereSale('IN', $cSale)->delete();
					\selling\Item::model()->whereSale('IN', $cSale)->delete();
					\selling\Sale::model()->whereId('IN', $cSale)->delete();

				});

			}

			\payment\Wallet::model()->whereCustomer('IN', $cCustomer)->delete();
			\selling\Customer::model()->whereId('IN', $cCustomer)->delete();

		}

		$cProduct = \product\Product::model()
			->select(['id'])
			->whereStructure('IN', $this->cStructure)
			->whereName(static::DECOR)
			->getCollection();

		if($cProduct->notEmpty()) {
			\product\Product::model()->whereId('IN', $cProduct)->delete();
		}

	}

}
?>
