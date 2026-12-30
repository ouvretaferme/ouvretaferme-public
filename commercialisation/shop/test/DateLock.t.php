<?php
namespace shop;

/**
 * Les gardes de `DateLib` que deux gestes simultanés passaient tous les deux, parce qu'elles se lisaient
 * hors du verrou de l'écriture :
 * - la ligne En continu, seule dans sa boutique sans qu'aucun index ne l'impose (`create()`) ;
 * - les jours déjà pris d'une série de livraisons (`createCollection()`), relus sans retenir d'intervalle de l'index ;
 * - le tableau des catalogues d'une date, réécrit entier (`updateCatalog()`) ;
 * - l'absence de vente sur une date qu'on supprime (`delete()`).
 *
 * Les trois premiers cas posent l'état qu'un geste concurrent aurait validé entre la lecture de la page et
 * l'appel du Lib, puis jouent l'appel : il doit voir cet état. Le dernier ne peut pas se monter ainsi, la
 * relecture se faisant dans le Lib : le cas capture les requêtes du geste (`\Database::capture()`) et cherche
 * le verrou de la date avant le compte de ses ventes.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=shop file=DateLock
 */
class DateLockTest extends \dev\ApiTest {

	protected function getTransactionModel(): \ModuleModel {
		return new DateModel();
	}

	/** Deux envois de la ligne En continu : le second, jugé avant que le premier n'écrive, est refusé. */
	public function testContinuousRejudgedInTransaction(): void {

		$eShop = $this->createShop();

		$this->createDate($eShop, NULL);

		$eDateSecond = $this->buildDate($eShop, NULL);

		$fw = new \FailWatch();
		DateLib::create($eDateSecond);

		$this->assertTrue($fw->has('Date::continuous.unique'), 'la seconde ligne En continu n\'est pas refusée');
		$this->assertEquals(1, Date::model()->whereShop($eShop)->whereDeliveryDate(NULL)->count(), 'la boutique porte deux lignes En continu');

	}

	/** La ligne En continu ne retient qu'elle-même : une autre connexion pose un jour dans la boutique sans attendre. */
	public function testContinuousHoldsNoRange(): void {

		$eShop = $this->createShop();

		$fw = new \FailWatch();
		DateLib::create($this->buildDate($eShop, NULL));

		$this->assertTrue($fw->ok(), 'la ligne En continu n\'est pas posée');
		$this->assertEquals(1, Date::model()->whereShop($eShop)->whereDeliveryDate(NULL)->count(), 'la boutique ne porte pas sa ligne En continu');

		$this->assertOtherConnectionWrites($eShop, date('Y-m-d', strtotime('+10 days')));

	}

	/**
	 * Un jour pris par un autre envoi depuis que la page a écarté les jours occupés : la série est refusée entière,
	 * et aucun de ses jours ne se pose, l'appelant lisant l'identifiant de chaque date qu'il a passée.
	 */
	public function testCollectionRefusedWhenDayTakenMeanwhile(): void {

		$eShop = $this->createShop();

		$taken = date('Y-m-d', strtotime('+10 days'));
		$free = date('Y-m-d', strtotime('+17 days'));

		$cDate = new \Collection([
			$this->buildDate($eShop, $taken),
			$this->buildDate($eShop, $free)
		]);

		$this->createDate($eShop, $taken);

		$fw = new \FailWatch();
		DateLib::createCollection($cDate);

		$this->assertTrue($fw->has('Date::dates.occupied'), 'la série qui porte un jour pris entre-temps n\'est pas refusée');
		$this->assertTrue(AlertUi::getError('Date::dates.occupied') !== NULL, 'le refus n\'a pas de message à afficher');
		$this->assertEquals(1, Date::model()->whereShop($eShop)->whereDeliveryDate($taken)->count(), 'le jour pris entre-temps porte deux livraisons');
		$this->assertEquals(0, Date::model()->whereShop($eShop)->whereDeliveryDate($free)->count(), 'la série refusée a posé une partie de ses jours');

	}

	/**
	 * Une série posée ne retient que ses propres jours : pendant qu'elle attend d'être validée, une autre connexion
	 * écrit un jour situé entre deux des siens sans attendre. Un intervalle retenu irait aussi, pour une boutique
	 * neuve, jusqu'à la boutique suivante, et deux séries simultanées se bloqueraient l'une l'autre.
	 */
	public function testCollectionHoldsNoRange(): void {

		$eShop = $this->createShop();

		$first = date('Y-m-d', strtotime('+10 days'));
		$between = date('Y-m-d', strtotime('+13 days'));
		$last = date('Y-m-d', strtotime('+17 days'));

		$fw = new \FailWatch();
		DateLib::createCollection(new \Collection([
			$this->buildDate($eShop, $first),
			$this->buildDate($eShop, $last)
		]));

		$this->assertTrue($fw->ok(), 'la série n\'est pas posée');
		$this->assertEquals([$first, $last], Date::model()->whereShop($eShop)->sort('deliveryDate')->getColumn('deliveryDate'), 'les deux jours ne sont pas ceux de la série');

		$this->assertOtherConnectionWrites($eShop, $between);

	}

	/** Les jours pris se relisent une fois la boutique verrouillée : lus avant, ils laisseraient passer un envoi simultané. */
	public function testCollectionReadsDaysUnderShopLock(): void {

		$eShop = $this->createShop();
		$cDate = new \Collection([$this->buildDate($eShop, date('Y-m-d', strtotime('+10 days')))]);

		$queries = \Database::capture(fn() => DateLib::createCollection($cDate));

		$lock = $this->findLock($queries, $eShop);
		$days = $this->findQuery($queries, fn(string $query) => str_starts_with($query, 'SELECT') and str_contains($query, '`'.Date::model()->getTable().'`'));

		$this->assertTrue($lock !== NULL and $days !== NULL and $lock < $days, 'les jours pris se lisent hors du verrou de la boutique : '.json_encode($queries));
		$this->assertEquals(1, Date::model()->whereShop($eShop)->count(), 'témoin : le jour de la série est posé');

	}

	/** Deux producteurs ouvrent chacun leur catalogue sur la même date : le second part de la date lue avant le premier. */
	public function testCatalogKeepsConcurrentChange(): void {

		$eShop = $this->createShop();

		$eCatalogFirst = $this->createCatalog();
		$eCatalogSecond = $this->createCatalog();
		$eCatalogThird = $this->createCatalog();

		$eDate = $this->createDate($eShop, date('Y-m-d', strtotime('+10 days')), [$eCatalogFirst['id']]);
		$eDateRead = DateLib::getById($eDate['id']);

		DateLib::updateCatalog(DateLib::getById($eDate['id']), $eCatalogSecond, TRUE);
		DateLib::updateCatalog($eDateRead, $eCatalogThird, TRUE);

		$catalogs = Date::model()
			->select(['catalogs'])
			->whereId($eDate['id'])
			->get()['catalogs'];

		sort($catalogs);

		$this->assertEquals([$eCatalogFirst['id'], $eCatalogSecond['id'], $eCatalogThird['id']], $catalogs, 'le second catalogue ouvert a effacé le premier');

	}

	/** La suppression compte les ventes derrière le verrou de la date, que la commande prend aussi (`SaleLib::createForShop()`). */
	public function testDeleteCountsSalesUnderDateLock(): void {

		$eShop = $this->createShop();
		$eDate = $this->createDate($eShop, date('Y-m-d', strtotime('+10 days')));

		$queries = \Database::capture(fn() => DateLib::delete($eDate));

		$lock = $this->findLock($queries, $eDate);
		$sales = $this->findQuery($queries, fn(string $query) => str_contains($query, '`'.\selling\Sale::model()->getTable().'`'));

		$this->assertTrue($lock !== NULL and $sales !== NULL and $lock < $sales, 'les ventes se comptent hors du verrou de la date : '.json_encode($queries));
		$this->assertTrue(DateLib::getById($eDate['id'])->empty(), 'témoin : la date sans vente est supprimée');

	}

	/** Une autre connexion pose un jour dans la boutique sans attendre que la transaction du cas soit validée. */
	private function assertOtherConnectionWrites(Shop $eShop, string $day): void {

		$mDate = Date::model();

		// Hors du Lib : l'écriture doit venir d'une autre connexion, qu'un Lib n'atteint pas. Validée, elle s'efface aussitôt.
		$database = new \Database('shop');
		$database->exec('SET SESSION innodb_lock_wait_timeout = 1');

		try {

			$written = $database->exec('INSERT INTO `'.$mDate->getDatabase().'`.`'.$mDate->getTable().'` (`shop`, `structure`, `type`, `deliveryDate`, `points`, `createdAt`) VALUES ('.$eShop['id'].', '.$eShop['structure']['id'].', \''.Date::PRIVATE.'\', \''.$day.'\', \'[]\', \''.$day.' 00:00:00\')');

			$this->assertEquals(1, (int)$written, 'l\'autre connexion n\'a pas écrit son jour');

		} catch(\Exception $e) {

			if(str_contains($e->getMessage(), 'Lock wait timeout') === FALSE) {
				throw $e;
			}

			$this->assertFail('l\'autre connexion attend que l\'écriture en cours soit validée');

		} finally {
			$database->exec('DELETE FROM `'.$mDate->getDatabase().'`.`'.$mDate->getTable().'` WHERE `id` = LAST_INSERT_ID()');
		}

	}

	private function createShop(): Shop {

		\user\ConnectionLib::setOnline(\user\UserLib::getById(\user\UserSetting::$apiUserId));

		$eShop = new Shop([
			'name' => 'Boutique '.uniqid(),
			'fqn' => 'test-date-lock-'.uniqid(),
			'structure' => $this->eStructure,
			'type' => Shop::PRIVATE,
			'shared' => FALSE,
			'hasPoint' => FALSE
		]);

		ShopLib::create($eShop);

		return $eShop;

	}

	private function createCatalog(): \catalog\Catalog {

		$eCatalog = new \catalog\Catalog(['structure' => $this->eStructure]);

		$fw = new \FailWatch();
		$eCatalog->build(\catalog\CatalogLib::getPropertiesCreate(), ['name' => 'Catalogue '.uniqid(), 'type' => \catalog\Catalog::PRIVATE, 'availability' => \catalog\Catalog::CUSTOM], new \PropertyList('create'));
		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		\catalog\CatalogLib::create($eCatalog);

		return $eCatalog;

	}

	/**
	 * Une date telle que la page la construit, sans `build()` : le cas éprouve la garde que le Lib rejuge, et la
	 * fenêtre de commande ou les catalogues que `build()` vérifierait n'en sont pas. Un jour vide fait la ligne
	 * En continu.
	 */
	private function buildDate(Shop $eShop, ?string $deliveryDate, array $catalogs = []): Date {

		return new Date([
			'shop' => $eShop,
			'type' => Date::PRIVATE,
			'structure' => $this->eStructure,
			'status' => Date::ACTIVE,
			'orderStartAt' => ($deliveryDate === NULL) ? NULL : date('Y-m-d H:i:s', strtotime($deliveryDate.' -3 days')),
			'orderEndAt' => ($deliveryDate === NULL) ? NULL : date('Y-m-d H:i:s', strtotime($deliveryDate.' -1 day')),
			'deliveryDate' => $deliveryDate,
			'points' => [],
			'catalogs' => $catalogs,
			'source' => 'date-catalog'
		]);

	}

	private function createDate(Shop $eShop, ?string $deliveryDate, array $catalogs = []): Date {

		$eDate = $this->buildDate($eShop, $deliveryDate, $catalogs);

		DateLib::create($eDate);

		$this->assertTrue($eDate->exists(), 'témoin : la date du décor n\'est pas créée');

		return $eDate;

	}

}
?>
