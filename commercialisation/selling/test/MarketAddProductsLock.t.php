<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';
require_once __DIR__.'/DecorLockFixture.php';

/**
 * Le même article ajouté à un marché ouvert par deux envois au même moment : deux postes de caisse par
 * `PATCH market/{id}/addProducts`, ou un poste et l'écran du marché. Chacun juge son envoi avant que l'autre n'ait écrit,
 * puis attend la vente ; le second cherche de nouveau l'article une fois la vente tenue, et n'en crée pas un second.
 *
 * Rien de cela ne se voit dans un seul processus : le cas tient le marché, lance l'autre envoi dans un second processus,
 * guette qu'il attende la ligne du marché, puis le relâche. Le décor est validé pour de bon, le second processus ne voyant
 * rien d'une transaction de test, et retiré dans un `finally`, comme `shop\PaymentSucceededLockTest`. Le client et le marché
 * s'écrivent sans numéro de document, le compteur étant une ligne que tous les tests partagent.
 *
 * Lancement : dev/test package=selling file=MarketAddProductsLock
 */
class MarketAddProductsLockTest extends \Test {

	use \structure\StructureConnectionFixture;
	use DecorLockFixture;

	// Le client du décor, qui reconnait ce qu'une passe interrompue a laissé
	const CUSTOMER = 'Décor MarketAddProductsLock';

	const ROUTE = 'market/{id}/addProducts';

	private \structure\Structure $eStructure;

	public function init(): void {

		$this->eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F1);

		\user\ConnectionLib::setOnline(\user\UserLib::getById(\user\UserSetting::$apiUserId));

	}

	public function setUp(): void {
		$this->openStructure($this->eStructure);
	}

	private function getLine(string $name, float $unitPrice): array {

		return [
			'product' => NULL,
			'nature' => Item::GOOD,
			'organic' => Item::NO,
			'qualities' => [],
			'name' => $name,
			'packaging' => NULL,
			'locked' => Item::PRICE,
			'unit' => NULL,
			'unitPrice' => $unitPrice,
			'unitPriceInitial' => NULL,
			'number' => NULL,
			'price' => NULL,
			'vatRate' => 5.5,
		];

	}

	/** Ce que `selling/item:doCreateCollection` appelle après ses gardes. */
	private function addFromScreen(Sale $eSaleMarket, array $line): void {

		$input = [];

		foreach($line as $property => $value) {
			$input[$property] = [$value];
		}

		$cItem = ItemLib::buildFromInput($eSaleMarket, $input, TRUE);

		ItemLib::createCollectionUnderLock($eSaleMarket, $cItem);

	}

	/** Chaque programme écrit le numéro de sa connexion, que le cas guette, puis ce qu'il a reçu. */
	private function startDevice(Sale $eSaleMarket, array $productsList): \TestProgram {
		// Le compte d'API que le lanceur de tests pose ne suit pas dans un second programme
		return $this->startLime('\user\UserSetting::$apiUserId = '.(int)\user\UserSetting::$apiUserId.'; new \selling\MarketAddProductsApiTest()->addFromProgram('.(int)$eSaleMarket['id'].', '.var_export($productsList, TRUE).');');
	}

	private function startScreen(Sale $eSaleMarket, array $line): \TestProgram {
		return $this->startLime('new \selling\MarketAddProductsApiTest()->addByPageFromProgram('.(int)$eSaleMarket['id'].', '.var_export($line, TRUE).');');
	}

	/**
	 * Joue `$write` dans une transaction qui tient le marché, lance les programmes de `$start`, et ne valide qu'une fois
	 * chacun arrêté sur la ligne du marché.
	 *
	 * @return \TestProgram[]
	 */
	private function holdMarket(Sale $eSaleMarket, \Closure $write, \Closure $start): array {

		Sale::model()->beginTransaction();

		$write();

		$programs = $start();

		foreach($programs as $program) {
			$this->assertWaitsForTheMarket((int)$program->readLine(), $eSaleMarket);
		}

		Sale::model()->commit();

		return $programs;

	}

	private function assertWaitsForTheMarket(int $connection, Sale $eSaleMarket): void {

		$this->assertTrue($connection > 0, 'l\'autre envoi démarre');

		$isExpected = fn(string $query): bool => (preg_match('/`sellingSale`.*`id` = '.(int)$eSaleMarket['id'].'\b.*FOR\sUPDATE$/s', $query) === 1);
		$query = $this->waitBlockedQuery(Sale::model(), $connection, isExpected: $isExpected);

		$this->assertTrue($query !== NULL and $isExpected($query), 'l\'autre envoi attend la ligne du marché : '.var_export($query, TRUE));

	}

	/** Les articles du marché, lus en base : nom, prix, vendu. */
	private function readItems(Sale $eSaleMarket): array {

		return Item::model()
			->select(['id', 'name', 'unitPrice', 'number'])
			->whereSale($eSaleMarket)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(Item $eItem) => [$eItem['name'], $eItem['unitPrice'], $eItem['number']]);

	}

	public function testTwoDevicesAddTheSameItem(): void {

		$this->runOnDecor(function(Sale $eSaleMarket) {

			$productsList = [$this->getLine('Radis', 2.0), $this->getLine('Navet', 3.0)];

			// Les deux envois ont jugé leur corps sur un marché vide, et attendent ensemble
			$programs = $this->holdMarket(
				$eSaleMarket,
				fn() => Sale::model()->reloadForUpdate($eSaleMarket, ['preparationStatus']),
				fn() => [$this->startDevice($eSaleMarket, $productsList), $this->startDevice($eSaleMarket, $productsList)]
			);

			$items = [];

			foreach($programs as $program) {

				$response = json_decode((string)$program->readLine(), TRUE);
				$result = $program->finish();

				$this->assertEquals([0, 200], [$result['code'], $response['status'] ?? NULL], $result['errors'].json_encode($response));

				$items[] = array_column($response['body']['items'] ?? [], 'id');

			}

			$this->assertEquals([['Radis', 2.0, 0.0], ['Navet', 3.0, 0.0]], $this->readItems($eSaleMarket), 'chaque article est créé une fois');
			$this->assertEquals([2, $items[0]], [count($items[0]), $items[1]], 'les deux postes reçoivent les mêmes articles');
			$this->assertEquals(2, Sale::model()->whereId($eSaleMarket['id'])->getValue('items'), 'le marché en compte deux');

		});

	}

	public function testTheDeviceKeepsTheItemTheScreenIsAdding(): void {

		$this->runOnDecor(function(Sale $eSaleMarket) {

			[$program] = $this->holdMarket(
				$eSaleMarket,
				fn() => $this->addFromScreen($eSaleMarket, $this->getLine('Radis', 2.0)),
				fn() => [$this->startDevice($eSaleMarket, [$this->getLine('Radis', 5.0)])]
			);

			$response = json_decode((string)$program->readLine(), TRUE);
			$result = $program->finish();

			$this->assertEquals([0, 200, [2]], [$result['code'], $response['status'] ?? NULL, array_column($response['body']['items'] ?? [], 'unitPrice')], $result['errors'].json_encode($response));
			$this->assertEquals([['Radis', 2.0, 0.0]], $this->readItems($eSaleMarket), 'l\'article de l\'écran, à son prix');

		});

	}

	public function testTheScreenRefusesTheItemADeviceIsAdding(): void {

		$this->runOnDecor(function(Sale $eSaleMarket) {

			$cItem = ItemLib::buildFromInput($eSaleMarket, ['productsList' => [$this->getLine('Radis', 2.0)]], TRUE, 'api');

			[$program] = $this->holdMarket(
				$eSaleMarket,
				fn() => ItemLib::createCollectionUnderLock($eSaleMarket, $cItem, 'saleLockedApi', keepExisting: TRUE),
				fn() => [$this->startScreen($eSaleMarket, $this->getLine('Radis', 5.0))]
			);

			$fails = json_decode((string)$program->readLine(), TRUE);
			$result = $program->finish();

			$this->assertEquals([0, ['Item::createDuplicateNameMarket', 'Item::createCollectionError']], [$result['code'], $fails], $result['errors']);
			$this->assertEquals([['Radis', 2.0, 0.0]], $this->readItems($eSaleMarket), 'l\'article du poste, seul');

		});

	}

	/** Le décor validé, puis le cas, puis le retrait de ce qu'ils ont écrit. */
	private function runOnDecor(\Closure $case): void {

		$this->lockDecor(function() use($case) {

			$apiLogLast = \api\Log::model()->whereReference($this->eStructure['id'])->sort(['id' => SORT_DESC])->getValue('id') ?? 0;

			// Un processus tué avant son finally laisse son décor en base, qu'aucune passe en cours ne tient sous le verrou
			$this->clean($apiLogLast);

			$eSaleMarket = new Sale();

			try {

				$eSaleMarket = $this->createDecor();

				$case($eSaleMarket);

			} finally {

				if(Sale::model()->inTransaction()) {
					Sale::model()->rollBack();
				}

				// Les seconds processus attendus d'abord, qu'ils n'écrivent pas derrière le retrait du décor
				$this->stopPrograms();

				$this->clean($apiLogLast);

			}

			$this->assertEquals([0, 0, 0, 0], [
				Customer::model()->whereStructure($this->eStructure)->whereName(self::CUSTOMER)->count(),
				Sale::model()->whereId($eSaleMarket)->count(),
				Item::model()->whereSale($eSaleMarket)->count(),
				$this->getApiLogs($apiLogLast)->count(),
			], 'le décor validé par le cas est retiré en entier');

		});

	}

	/**
	 * Un marché ouvert et vide de F1, au numéro de document près. Écrit sans le Lib, qui le tire : build() n'aurait à
	 * vérifier que ces valeurs, toutes du décor.
	 */
	private function createDecor(): Sale {

		$eCustomer = new Customer([
			'structure' => $this->eStructure,
			'type' => Customer::PRIVATE,
			'destination' => Customer::COLLECTIVE,
			'name' => self::CUSTOMER,
			'invoiceCountry' => new \user\Country(['id' => 75]),
			'deliveryCountry' => new \user\Country(['id' => 75]),
		]);

		Customer::model()->insert($eCustomer);

		$eSaleMarket = new Sale([
			'structure' => $this->eStructure,
			'profile' => Sale::MARKET,
			'customer' => $eCustomer,
			'type' => Customer::PRIVATE,
			'taxes' => Sale::INCLUDING,
			'hasVat' => TRUE,
			'vatApplication' => Sale::NORMAL,
			'preparationStatus' => Sale::SELLING,
			'deliveredAt' => \Clock::date(),
			'marketSales' => 0,
		]);

		Sale::model()->insert($eSaleMarket);

		return SaleLib::getById($eSaleMarket['id']);

	}

	/** Le journal de la route, depuis `$apiLogLast` : la base est partagée avec les autres sessions. */
	private function getApiLogs(int $apiLogLast): \api\LogModel {

		return \api\Log::model()
			->whereReference($this->eStructure['id'])
			->whereId('>', $apiLogLast)
			->whereRoute(self::ROUTE);

	}

	/** Retirés par le modèle : un marché ouvert ne se supprime pas par son Lib. Le client part en dernier, le décor se retrouvant par lui. */
	private function clean(int $apiLogLast): void {

		$cCustomer = Customer::model()
			->select(['id'])
			->whereStructure($this->eStructure)
			->whereName(self::CUSTOMER)
			->getCollection();

		if($cCustomer->notEmpty()) {

			$cSale = Sale::model()
				->select(['id'])
				->whereStructure($this->eStructure)
				->whereCustomer('IN', $cCustomer)
				->getCollection();

			if($cSale->notEmpty()) {
				History::model()->whereSale('IN', $cSale)->delete();
				Item::model()->whereSale('IN', $cSale)->delete();
				Sale::model()->whereId('IN', $cSale)->delete();
			}

			Customer::model()->whereId('IN', $cCustomer)->delete();

		}

		foreach($this->getApiLogs($apiLogLast)->select('id')->getCollection() as $eLog) {
			\api\LogLib::delete($eLog);
		}

	}

}
?>
