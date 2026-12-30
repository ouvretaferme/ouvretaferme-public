<?php
namespace amap;

/**
 * Les gestes du bureau sur une date rejugent sous verrou ce qu'ils ont lu avant leur transaction :
 *
 * 1. un déplacement vers un jour qu'une autre date a pris depuis sa lecture se refuse, et la
 *    boutique ne porte qu'une date ce jour-là ;
 * 2. une vente livrée pendant que le déplacement attend le verrou de sa date le bloque, comme elle
 *    l'aurait bloqué lue avant ;
 * 3. un second rétablissement parti de la même lecture que le premier n'écrit rien : les paniers
 *    que la passe des ventes a servis entre les deux gardent leur marque, et la date ne se sert pas
 *    deux fois ;
 * 4. l'alignement des dates d'un producteur attend le verrou de l'AMAP, que l'annulation du bureau
 *    tient pendant qu'elle reporte des paniers, et le panneau des dates du producteur le prend avant
 *    d'écrire sa ligne, que la fermeture de l'AMAP verrouille après l'AMAP ;
 * 5. les trois gestes qui posent ou déplacent un jour verrouillent la boutique avant leur première
 *    lecture simple, qui fige l'instantané de la transaction : lue après elle, un jour posé entre-temps
 *    depuis la page de la boutique resterait invisible, et la boutique porterait deux dates ce jour-là.
 *
 * Les trois premières courses se jouent en séquence : chaque geste lit, l'autre écrit et valide, puis
 * le premier écrit. C'est la fenêtre où deux requêtes simultanées passaient la même garde. La
 * quatrième demande un processus à part, qui tient le verrou de l'AMAP pendant que le geste
 * s'exécute (`assertWaitsForTheLock()`), sur le décor semé pour les courses (`seedRace()`). La
 * cinquième se lit sur l'ordre des requêtes du geste.
 *
 * Décor : `SaleCreatedFixtureTest`, une saison de huit dates et un adhérent engagé sur toutes.
 *
 * Lancement : dev/test package=amap file=DistributionLock
 */
class DistributionLockTest extends SaleCreatedFixtureTest {

	const NAME_AMAP_MOVE = 'zzTest AMAP du déplacement';
	const NAME_PRODUCER_MOVE = 'zzTest Ferme du déplacement';
	const EMAIL_MOVE = 'zztest.deplacement@example.org';

	private int $moveAmap;
	private int $moveDistribution;
	private int $moveSale;
	private ?string $moveFailure = NULL;

	public function init(): void {

		parent::init();

		$this->seedRace();
		$this->seedMove();

	}

	public function testAMoveToADayTakenSinceItsReadIsRefused(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $cDistribution] = $this->engagedScene();

		$deliveryDate = $this->dayAfter($this->nth($cDistribution, 1));

		$eDistributionRead = $this->readDay($eStructureAmap, $this->nth($cDistribution, 1), $deliveryDate);

		$this->move($eStructureAmap, $this->nth($cDistribution, 2), $deliveryDate);

		$thrown = NULL;

		try {
			DistributionLib::updateShopDate($eDistributionRead);
		} catch(\FailAction $e) {
			$thrown = $e;
		}

		$this->assertTrue($thrown !== NULL, 'le déplacement vers un jour pris depuis sa lecture passe');
		$this->assertEquals(
			1,
			\shop\Date::model()
				->whereShop($eDistributionRead['shopDate']['shop'])
				->whereDeliveryDate($deliveryDate)
				->count(),
			'la boutique porte deux dates le même jour'
		);

	}

	/**
	 * La vente passe livrée pendant que le déplacement attend la date, après qu'il a lu le jour libre :
	 * l'instantané de sa transaction est figé, et seule une relecture verrouillante des ventes la voit.
	 *
	 * La vente doit être validée pour que le processus à part la voie : elle est celle du décor du
	 * déplacement (`seedMove()`), que ce processus livre puis valide avant de rendre la date, en
	 * sortant sans laisser `assertWaitsForTheLock()` défaire sa transaction. Le semis la remet
	 * confirmée à chaque lancement.
	 */
	public function testASaleDeliveredWhileTheMoveWaitsBlocksIt(): void {

		if($this->moveFailure !== NULL) {
			$this->assertFail('semis du déplacement refusé : '.$this->moveFailure);
			return;
		}

		$this->connect(\user\UserLib::getByEmail(self::EMAIL_MOVE, ['id'])['id']);

		$eStructureAmap = $this->getStructure($this->moveAmap);
		$eDistribution = DistributionLib::getById($this->moveDistribution);
		$deliveryDateBefore = $this->getDeliveryDate($eDistribution);

		$eDistributionRead = $this->readDay($eStructureAmap, $eDistribution, $this->dayAfter($eDistribution));

		$thrown = NULL;

		$this->assertWaitsForTheLock(
			'\\shop\\Date::model()->select(\'id\')->whereId('.$eDistribution['shopDate']['id'].')->getForUpdate();'
			.'echo "LOCKED\\n";'
			.'sleep(1);'
			.'\\selling\\Sale::model()->whereId('.$this->moveSale.')->update([\'preparationStatus\' => \\selling\\Sale::DELIVERED]);'
			.'echo "RELEASED:", microtime(TRUE), "\\n";'
			.'\\amap\\Distribution::model()->commit();'
			.'exit;',
			function() use($eDistributionRead, &$thrown) {

				try {
					DistributionLib::updateShopDate($eDistributionRead);
				} catch(\FailAction $e) {
					$thrown = $e;
				}

			},
			'le déplacement n\'attend pas la date verrouillée'
		);

		$this->assertTrue($thrown !== NULL, 'le déplacement passe sur une vente livrée pendant qu\'il attendait');
		$this->assertEquals($deliveryDateBefore, $this->getDeliveryDate($eDistribution), 'la date d\'une vente livrée a changé de jour');

	}

	public function testASecondRestoreFromTheSameReadWritesNothing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eDistribution, $cDistribution, $eSubscription] = $this->served();

		$this->cancel($eDistribution);

		// Les deux rétablissements ont lu la date annulée.
		$cDistributionRead = DistributionLib::getByIds([$eDistribution['id']]);

		DistributionLib::restoreCollection(clone $cDistributionRead);

		$this->run($cDistribution);

		$this->assertTrue($this->lineOn($eSubscription, $eDistribution)['saleCreatedAt'] !== NULL, 'témoin : la passe des ventes ne sert pas la date rétablie');

		DistributionLib::restoreCollection(clone $cDistributionRead);

		$this->assertTrue($this->lineOn($eSubscription, $eDistribution)['saleCreatedAt'] !== NULL, 'le second rétablissement vide la marque des paniers servis');

		$this->run($cDistribution);

		$this->assertEquals(2, $this->sales($eProducer, $eDistribution)->count(), 'la date rétablie se sert deux fois');

	}

	public function testASynchronizationWaitsForTheAmap(): void {

		if($this->assertRace() === FALSE) {
			return;
		}

		[$eProducer, $cDistribution] = $this->raceDates();

		$this->assertWaitsForTheLock(
			'\\amap\\DistributionLib::lockAmap(new \\structure\\Structure([\'id\' => '.$this->raceAmap.']));',
			fn() => DistributionHolderLib::synchronizeByProducer($eProducer, $cDistribution, $cDistribution),
			'l\'alignement des dates n\'attend pas le verrou de l\'AMAP'
		);

	}

	/**
	 * Le processus à part fait ce que fait la fermeture de l'AMAP (`CloseLib::lockForClose()`) : l'AMAP,
	 * puis la ligne du producteur, une fois que le panneau attend. Un panneau qui écrirait sa ligne
	 * avant de demander l'AMAP les croiserait, et MySQL sacrifierait l'un des deux.
	 */
	public function testTheDatesPanelDoesNotCrossTheAmapClosing(): void {

		if($this->assertRace() === FALSE) {
			return;
		}

		[$eProducer, $cDistribution] = $this->raceDates();

		$this->assertWaitsForTheLock(
			'\\amap\\DistributionLib::lockAmap(new \\structure\\Structure([\'id\' => '.$this->raceAmap.']));'
			.'echo "LOCKED\\n";'
			.'sleep(1);'
			.'\\amap\\Producer::model()->select(\'id\')->whereId('.$this->raceProducer.')->option(\'for-update\')->get();',
			fn() => ProducerLib::updateDates($eProducer, $cDistribution, $cDistribution),
			'le panneau des dates n\'attend pas la fermeture de l\'AMAP'
		);

	}

	/** Le producteur des courses et ses dates à venir, relus sans rien verrouiller. */
	private function raceDates(): array {

		$this->connect(\user\UserLib::getByEmail(self::EMAIL_RACE, ['id'])['id']);

		$eProducer = Producer::model()
			->select(Producer::getSelection())
			->whereId($this->raceProducer)
			->get();

		return [$eProducer, DistributionHolderLib::getUpcomingByProducer($eProducer)];

	}

	/**
	 * Une AMAP à elle, un producteur, deux dates et une vente confirmée sur la première, validés hors
	 * de la transaction de chaque méthode pour que le processus à part les voie. Le décor des courses
	 * ne la porte pas : neuf autres tests le partagent, et une souscription signée y changerait leurs
	 * scènes. Semé une fois, repris aux lancements suivants.
	 */
	private function seedMove(): void {

		$eUserOnline = \user\ConnectionLib::getOnline();

		try {
			\structure\StructureLib::keepConnection(fn() => $this->seedMoveDecor());
		} catch(\Throwable $e) {
			$this->moveFailure = $e->getMessage().' ('.$e->getFile().':'.$e->getLine().')';
		}

		$this->forgetSeed();

		\user\ConnectionLib::setOnline($eUserOnline);

	}

	private function seedMoveDecor(): void {

		$eUser = $this->seedUser(self::EMAIL_MOVE, 'Déplacement');

		$eStructureAmap = $this->seedStructure(\structure\Structure::AMAP, self::NAME_AMAP_MOVE, $eUser);
		$eStructureProducer = $this->seedStructure(\structure\Structure::PRODUCER, self::NAME_PRODUCER_MOVE, $eUser);

		$this->seedLegal($eStructureProducer);

		\structure\StructureLib::connectDatabase($eStructureAmap, migrate: FALSE);

		$this->connect($eUser['id']);

		$this->configure($eStructureAmap);

		$eShop = $this->shop($eStructureAmap);
		$ePoint = $this->point($eStructureAmap);

		$this->catalog($eStructureAmap, $eShop, $eStructureProducer);

		$eProducer = Producer::model()
			->select(Producer::getSelection())
			->whereAmap($eStructureAmap)
			->whereProducer($eStructureProducer)
			->get();

		if($eProducer->empty()) {

			$eProducer = new Producer([
				'amap' => $eStructureAmap,
				'producer' => $eStructureProducer,
				'user' => $eUser
			]);

			$this->createProducer($eProducer, $eUser);

			$eProducer = Producer::model()
				->select(Producer::getSelection())
				->whereId($eProducer['id'])
				->get();

		}

		// Deux jeudis à venir, que `deliveryDate >= CURRENT_DATE` compte : le décor en repose quand il
		// ne lui en reste plus deux.
		if(DistributionHolderLib::getUpcomingByProducer($eProducer)->count() < 2) {

			$periodStart = new \DateTimeImmutable(\Clock::date())->modify('+30 days')->format('Y-m-d');
			$periodEnd = new \DateTimeImmutable($periodStart)->modify('+1 year -1 day')->format('Y-m-d');

			$thursdays = $this->thursdaysBetween($periodStart, $periodEnd);

			$fw = new \FailWatch();

			$cDate = $this->prepare($eStructureAmap, $eShop, $periodStart, $periodEnd, [$thursdays[0], $thursdays[count($thursdays) - 1]]);

			$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('dates refusées : '.json_encode($fw->get())));

			$cDistribution = DistributionLib::createCollection($eStructureAmap, $cDate);

			DistributionHolderLib::synchronizeByProducer($eProducer, $cDistribution, $cDistribution);

		}

		$cDistribution = DistributionHolderLib::getUpcomingByProducer($eProducer);
		$eDistribution = $cDistribution->first();

		$eSale = $this->moveSaleOn($eProducer, $eDistribution);

		if($eSale->empty()) {

			$eContract = $this->contract(
				$eProducer,
				$eDistribution['shopDate']['deliveryDate'],
				$cDistribution->last()['shopDate']['deliveryDate']
			);

			$eProduct = $this->product(3.5, $eStructureProducer);

			$eCatalog = $this->ownCatalog($eShop, $eStructureProducer);

			$this->offer($eCatalog, $eProduct, $eStructureProducer);
			$this->line($eContract, $eProduct, $eCatalog);
			$this->open($eContract);

			$eContract = ContractLib::getByProducerAndId($eProducer, $eContract['id']);

			$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Déplacement'), $eProduct, $ePoint, $cDistribution);

			$fw = new \FailWatch();

			SaleLib::createByDistribution($eProducer, DistributionLib::getById($eDistribution['id']));

			$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('vente refusée : '.json_encode($fw->get())));

			$eSale = $this->moveSaleOn($eProducer, $eDistribution);

		}

		// Le test précédent l'a laissée livrée, ce qu'il éprouve
		\selling\Sale::model()
			->whereId($eSale)
			->update(['preparationStatus' => \selling\Sale::CONFIRMED]);

		$this->moveAmap = $eStructureAmap['id'];
		$this->moveDistribution = $eDistribution['id'];
		$this->moveSale = $eSale['id'];

	}

	private function moveSaleOn(Producer $eProducer, Distribution $eDistribution): \selling\Sale {

		return \selling\Sale::model()
			->select('id')
			->whereStructure($eProducer['producer'])
			->whereShopDate($eDistribution['shopDate'])
			->sort(['id' => SORT_ASC])
			->get();

	}

	/** Une souscription engagée sur toutes les dates de la scène, sans vente. */
	private function engagedScene(): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eProducer = $this->producer($eContract);

		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Noé'), $eProduct, $ePoint, $cDistribution);

		return [$eStructureAmap, $cDistribution, $eProducer];

	}

	public function testTheShopIsLockedBeforeTheFirstRead(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $cDistribution] = $this->engagedScene();

		$eShop = $this->shop($eStructureAmap);
		$dayMoved = $this->dayAfter($this->nth($cDistribution, 1));
		$dayCreated = $this->period(9)[2][8];

		$eDistributionRead = $this->readDay($eStructureAmap, $this->nth($cDistribution, 1), $dayMoved);
		$cDateCreated = $this->prepare($eStructureAmap, $eShop, $dayCreated, $dayCreated, [$dayCreated]);

		$this->assertShopLockedFirst($eStructureAmap, $eShop, fn() => DistributionLib::updateShopDate($eDistributionRead), 'le déplacement d\'un jour');
		$this->assertShopLockedFirst($eStructureAmap, $eShop, fn() => DistributionLib::createCollection($eStructureAmap, $cDateCreated), 'la pose d\'une série');

		$this->assertEquals(
			[1, 1],
			array_map(fn(string $day) => DistributionLib::getByPeriod($eStructureAmap, $day, $day)->find(fn(Distribution $eDistribution) => $eDistribution['status'] === Distribution::ACTIVE)->count(), [$dayMoved, $dayCreated]),
			'témoin : un des trois gestes n\'a pas écrit son jour'
		);

	}

	/** Le geste prend l'AMAP, puis la boutique, et ne lit rien sans verrou avant de les tenir. */
	private function assertShopLockedFirst(\structure\Structure $eStructureAmap, \shop\Shop $eShop, \Closure $gesture, string $message): void {

		$queries = $this->inStructure($eStructureAmap, fn() => \Database::capture($gesture));

		$lockAmap = $this->findLock($queries, $eStructureAmap);

		if($lockAmap === NULL) {
			$this->assertFail($message.' ne verrouille pas l\'AMAP');
			return;
		}

		$lockShop = $this->findLock($queries, $eShop, $lockAmap);
		$read = $this->findQuery($queries, fn(string $query) => str_starts_with(ltrim($query), 'SELECT') and $this->isLock($query) === FALSE, $lockAmap);

		$this->assertTrue($lockShop !== NULL, $message.' ne verrouille pas la boutique');
		$this->assertTrue($read !== NULL, 'témoin : '.$message.' ne lit rien après l\'AMAP');
		$this->assertTrue(($lockShop !== NULL and $lockShop < $read), $message.' lit avant de verrouiller la boutique');

	}

	/** Le lendemain d'une date, qu'aucune date de la saison hebdomadaire n'occupe. */
	private function dayAfter(Distribution $eDistribution): string {
		return new \DateTimeImmutable($this->getDeliveryDate($eDistribution))->modify('+1 day')->format('Y-m-d');
	}

	/** La lecture du déplacement, faite et jugée par `updateDay()` sans être écrite. */
	private function readDay(\structure\Structure $eStructureAmap, Distribution $eDistribution, string $deliveryDate): Distribution {

		$eDistributionRead = DistributionLib::getById($eDistribution['id']);

		$fw = new \FailWatch();

		DistributionLib::updateDay($eDistributionRead, ConfigurationLib::readByStructure($eStructureAmap), $deliveryDate);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('déplacement refusé : '.json_encode($fw->get())));

		return $eDistributionRead;

	}

	private function move(\structure\Structure $eStructureAmap, Distribution $eDistribution, string $deliveryDate): void {
		DistributionLib::updateShopDate($this->readDay($eStructureAmap, $eDistribution, $deliveryDate));
	}

}
?>
