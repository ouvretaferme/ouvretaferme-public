<?php
namespace amap;

require_once __DIR__.'/SaleOpeningFixture.t.php';
require_once __DIR__.'/../../pass/test/CronDatabaseFixture.php';

/**
 * Les ventes d'une date passée que le bureau rétablit, avec deux producteurs qui la livraient (décidé le 2026-12-28) :
 *
 * 1. la base d'un producteur qui ne s'ouvre pas laisse l'autre servi, l'écran des distributions nomme celui dont les ventes manquent, et
 *    la tâche horaire les crée et les livre quand la base s'ouvre ;
 * 2. un producteur sorti depuis, qui ne doit plus rien d'autre et n'est plus dans la boutique, reçoit ses ventes. Il
 *    reprend sa place le temps qu'elles naissent, sans que la boutique perde sa carte bancaire ni juge son plafond ;
 * 3. une place prise entre-temps n'arrête pas le geste ;
 * 4. une date rétablie le jour même après le dernier passage de la tâche est servie le lendemain ;
 * 5. la tâche ne crée rien sur une date passée qui n'a pas été rétablie ;
 * 6. une vente refusée faute de taux de TVA nomme son producteur, sans retenir la fermeture de l'AMAP ni dire de
 *    livraison à venir ;
 * 7. un refus qui dure ne s'écrit au journal qu'une fois.
 *
 * Décor : `SaleOpeningFixtureTest`.
 *
 * Lancement : dev/test package=amap file=SaleRestored
 */
class SaleRestoredTest extends SaleOpeningFixtureTest {

	private \pass\CronDatabaseFixture $database;

	public function init(): void {

		parent::init();

		if($this->openingFailure !== NULL) {
			return;
		}

		// Une base en retard se migrerait pendant la passe, et ce DDL validerait la transaction de la méthode.
		\structure\StructureLib::keepConnection(function() {
			foreach($this->structures() as $eStructure) {
				\structure\StructureLib::connectDatabase(\structure\StructureLib::getById($eStructure['id'], ['id', 'type', 'version']));
			}
		});

		$this->forgetSeed();

	}

	public function setUp(): void {

		$this->database = \pass\CronDatabaseFixture::install();

		parent::setUp();

	}

	public function tearDown(): void {

		try {
			parent::tearDown();
		} finally {
			\pass\CronDatabaseFixture::uninstall();
		}

	}

	public function testAProducerWhoseBaseDoesNotOpenIsNamedThenServedByThePass(): void {

		if($this->assertOpening() === FALSE) {
			return;
		}

		$eDistribution = $this->cancelNext();

		$eStructureClosed = $this->cProducerOpening->first()['producer'];
		$eStructureServed = $this->cProducerOpening->last()['producer'];

		$this->setClock($this->shift($eDistribution, 2).' 10:00:00');

		$version = \structure\Structure::model()
			->select('version')
			->whereId($eStructureClosed)
			->get()['version'];

		// Sans `build()` : une base sous le plancher des migrations ne s'ouvre plus, l'état d'une migration en échec.
		$setVersion = fn(int $version) => \structure\Structure::model()
			->whereId($eStructureClosed)
			->update(['version' => $version]);

		$setVersion((\data\MigrateLib::FLOOR - 1) * 10);

		$warnings = $this->warningsOf(function() use($eDistribution) {
			$this->database->run(fn() => $this->restore($eDistribution));
		});

		$this->assertEquals(1, count($warnings), 'la base qui ne s\'ouvre pas ne laisse pas une ligne au journal : '.json_encode($warnings));

		$this->assertEquals([$eStructureServed['id'] => [\selling\Sale::DELIVERED]], $this->liveByStructure($eDistribution), 'le producteur dont la base s\'ouvre n\'a pas ses ventes, livrées');
		$this->assertEquals([$eStructureClosed['id']], $this->producersLeft($eDistribution), 'le geste ne nomme pas le producteur dont les ventes manquent');

		$setVersion($version);

		$this->pass();

		$this->assertEquals([], $this->producersLeft($eDistribution), 'l\'écran nomme encore un producteur servi');
		$this->assertEquals([\selling\Sale::DELIVERED], $this->liveByStructure($eDistribution)[$eStructureClosed['id']] ?? [], 'la tâche ne crée pas les ventes qui manquaient');
		$this->assertEquals([\selling\Sale::DELIVERED], $this->liveByStructure($eDistribution)[$eStructureServed['id']] ?? [], 'la tâche recrée des ventes déjà nées');

		$this->pass();

		$this->assertEquals([[\selling\Sale::DELIVERED], [\selling\Sale::DELIVERED]], array_values($this->liveByStructure($eDistribution)), 'un passage de plus crée une vente de plus');
		$this->assertFalse(DistributionLib::getById($eDistribution['id'])['salesResumed'], 'la tâche relit encore une date dont toutes les ventes sont nées');

	}

	public function testAProducerWhoLeftSinceIsServed(): void {

		if($this->assertOpening() === FALSE) {
			return;
		}

		[$eDistribution, $eProducer, $eShop] = $this->leaveAfterCancel();

		// Hors `build()` : relier un compte n'est pas le sujet, seule compte la carte que la boutique propose déjà
		\shop\Shop::model()->update($eShop, ['paymentCard' => TRUE]);

		$this->assertFalse(\payment\ConnectedAccountLib::isConnectedAccount($eProducer['producer']), 'témoin : le producteur sorti ne peut pas recevoir la carte');

		$this->restore($eDistribution);

		$this->assertEquals([\selling\Sale::DELIVERED], $this->liveByStructure($eDistribution)[$eProducer['producer']['id']] ?? [], 'le producteur sorti n\'a pas ses ventes, livrées');
		$this->assertEquals([], $this->producersLeft($eDistribution), 'l\'écran nomme un producteur servi');
		$this->assertFalse(DistributionLib::getById($eDistribution['id'])['salesResumed'], 'la tâche relit encore une date dont toutes les ventes sont nées');

		$this->assertFalse($this->isInShop($eShop, $eProducer), 'le producteur sorti garde sa place dans la boutique');
		$this->assertTrue(\shop\Shop::model()->select('paymentCard')->whereId($eShop)->get()['paymentCard'], 'la boutique perd sa carte bancaire');

	}

	/** Le geste du bureau et la tâche lui rendent sa place en même temps : le second la trouve prise. */
	public function testAPlaceTakenMeanwhileDoesNotStopTheGesture(): void {

		if($this->assertOpening() === FALSE) {
			return;
		}

		[$eDistribution, $eProducer, $eShop] = $this->leaveAfterCancel();

		// La liste lue avant l'insertion de l'autre
		\shop\ShareLib::getByShop($eShop);

		$eShare = new \shop\Share([
			'shop' => $eShop,
			'structure' => $eProducer['producer'],
			'position' => 9,
			'createdBy' => $eProducer['user']
		]);
		\shop\Share::model()->insert($eShare);

		$this->restore($eDistribution);

		$this->assertEquals(array_fill_keys($this->structures()->getIds(), [\selling\Sale::DELIVERED]), $this->liveByStructure($eDistribution), 'la place déjà prise arrête les ventes');

	}

	/**
	 * Un produit sans taux de TVA : la vente reste due, l'écran dit pourquoi, et rien d'autre dans l'AMAP ne lit ce
	 * panier passé comme une livraison à venir.
	 */
	public function testARefusedSaleDoesNotHoldTheAmap(): void {

		if($this->assertOpening() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->datesToServe(), 1);
		$this->cancel($eDistribution);

		$this->setClock($this->shift($eDistribution, 2).' 10:00:00');

		$eProducer = $this->cProducerOpening->first();
		$this->removeRate($eProducer);

		$this->restore($eDistribution);

		$this->assertEquals([$eProducer['producer']['id']], $this->producersLeft($eDistribution), 'témoin : la vente sans taux est née');

		$cDistributionLeft = SaleLib::getResumedLeft(DistributionLib::getByIds([$eDistribution['id']]));
		$this->assertEquals([$eProducer['id']], $cDistributionLeft->first()['cProducerUntaxed']->getIds(), 'l\'écran ne dit pas le taux qui manque');

		DistributionLib::fillWithYear($cDistributionLeft);
		$this->assertTrue(str_contains(new DistributionUi()->getSalesLeft($cDistributionLeft), 'Le producteur '.encode($eProducer['producer']['name']).' a un taux de TVA à renseigner.'), 'le bloc ne nomme pas le producteur au taux manquant');

		$eStructureAmap = $eProducer['amap'];
		$cProducer = ProducerLib::getByIds($this->cProducerOpening->getIds());
		ProducerLib::fillDeliveringUntil($cProducer);

		$this->assertEquals([NULL, NULL], array_values($cProducer->makeArray(fn(Producer $e) => $e['deliveringUntil'])), 'un jour passé se lit comme une livraison à venir');
		$this->assertEquals([], ProducerLib::getDeliveringUntilByAmap($eStructureAmap), 'le panneau de la fermeture nomme une livraison passée');
		$this->assertEquals(0, (ProducerLib::getServingByAmaps(new \Collection([$eStructureAmap['id'] => $eStructureAmap]))[$eStructureAmap['id']] ?? ProducerLib::SERVING_NONE)['subscriptions'], 'l\'AMAP ne se ferme plus');

	}

	/** Un refus que rien ne lève s'écrit au geste ou au premier passage du lendemain, puis plus. */
	public function testALastingRefusalIsLoggedOnce(): void {

		if($this->assertOpening() === FALSE) {
			return;
		}

		$eDistribution = $this->cancelNext();

		$this->setClock($this->shift($eDistribution, 0).' 23:30:00');
		$this->restore($eDistribution);

		$this->outOfShop($this->cProducerOpening->first());

		$logs = [];

		foreach(['00:00:00', '01:00:00', '02:00:00'] as $hour) {
			$this->setClock($this->shift($eDistribution, 1).' '.$hour);
			$logs[] = count(array_filter($this->warningsOf(fn() => $this->pass()), fn(string $warning) => str_contains($warning, 'selling\\Sale::shopDate.type')));
		}

		$this->assertEquals([1, 0, 0], $logs, 'le refus ne s\'écrit pas au seul premier passage');

	}

	public function testADateRestoredAfterTheLastPassOfItsDayIsServedTheNextDay(): void {

		if($this->assertOpening() === FALSE) {
			return;
		}

		$eDistribution = $this->cancelNext();

		$this->setClock($this->shift($eDistribution, 0).' 23:30:00');
		$this->restore($eDistribution);

		$this->assertEquals([], $this->liveByStructure($eDistribution), 'témoin : le geste laisse la date du jour à la tâche');

		$this->setClock($this->shift($eDistribution, 1).' 00:00:00');
		$this->pass();

		$this->assertEquals(array_fill_keys($this->structures()->getIds(), [\selling\Sale::DELIVERED]), $this->liveByStructure($eDistribution), 'les paniers d\'une date rétablie en fin de journée restent sans vente');

	}

	public function testThePassLeavesAPastDateThatWasNotRestored(): void {

		if($this->assertOpening() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->datesToServe(), 0);

		$this->setClock($this->shift($eDistribution, 2).' 10:00:00');
		$this->pass();

		$this->assertEquals([], $this->liveByStructure($eDistribution), 'la tâche crée les ventes d\'une date passée que personne n\'a rétablie');

	}

	/** La première date sans vente, annulée avant son jour. */
	private function cancelNext(): Distribution {

		$eDistribution = $this->nth($this->datesToServe(), 0);
		$this->cancel($eDistribution);

		return $eDistribution;

	}

	private function cancel(Distribution $eDistribution): void {

		$this->setClock($this->shift($eDistribution, -20).' 10:00:00');

		$cDistribution = DistributionLib::getByIds([$eDistribution['id']]);

		$fw = new \FailWatch();
		DistributionLib::prepareCancelCollection($cDistribution);
		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('annulation refusée : '.json_encode($fw->get())));

		DistributionLib::cancelCollection($cDistribution);

	}

	/** Un producteur en activité que la boutique n'a plus : sa vente est refusée à chaque passage. */
	private function outOfShop(Producer $eProducer): void {

		\shop\Share::model()
			->whereShop(\shop\ShopLib::getByAmap($eProducer['amap']))
			->whereStructure($eProducer['producer'])
			->delete();

		$this->forgetShare();

	}

	/** Les produits de ce producteur, assujetti à la TVA, n'ont plus de taux. */
	private function removeRate(Producer $eProducer): void {

		$eStructure = $eProducer['producer'];

		\structure\Configuration::model()
			->whereStructure($eStructure)
			->update(['hasVat' => TRUE]);
		\structure\ConfigurationLib::memorizeByStructures(new \Collection([$eStructure]));

		\product\Product::model()
			->whereStructure($eStructure)
			->update(['vat' => \product\ProductSetting::VAT_UNKNOWN]);

	}

	private function restore(Distribution $eDistribution): void {
		DistributionLib::restoreCollection(DistributionLib::getByIds([$eDistribution['id']]));
	}

	/** Les structures que l'écran des distributions nomme, faute de ventes sur cette date. */
	private function producersLeft(Distribution $eDistribution): array {

		$structures = [];

		foreach(SaleLib::getResumedLeft(DistributionLib::getByIds([$eDistribution['id']])) as $eDistributionLeft) {
			foreach($eDistributionLeft['cProducerLeft'] as $eProducer) {
				$structures[] = $eProducer['producer']['id'];
			}
		}

		return $structures;

	}

	/** Un passage de la tâche horaire, sans membre connecté, borné aux dates du décor. */
	private function pass(): void {

		$eUserOnline = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(new \user\User());

		try {
			SaleLib::createDueByDistributions(DistributionLib::getForSales()->find(fn(Distribution $e) => $this->cDistributionOpening->offsetExists($e['id'])));
			SaleLib::createResumedByDistributions(DistributionLib::getForSalesResumed(new DistributionModel()->where('m1.id', 'IN', $this->cDistributionOpening)), isPass: TRUE);
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
		}

	}

	/**
	 * Une date annulée, puis passée, et le premier producteur sorti de l'AMAP et de la boutique, deux jours plus tard.
	 *
	 * @return array{Distribution, Producer, \shop\Shop}
	 */
	private function leaveAfterCancel(): array {

		$eDistribution = $this->nth($this->datesToServe(), 1);
		$this->cancel($eDistribution);

		// Après la dernière date du décor, il ne doit plus aucun panier.
		$this->setClock($this->shift($eDistribution, 2).' 10:00:00');

		$eProducer = $this->cProducerOpening->first();
		$eShop = \shop\ShopLib::getByAmap($eProducer['amap']);

		// Sans `archive()` : son départ est éprouvé ailleurs, seul son état compte ici.
		Producer::model()->update($eProducer, ['status' => Producer::ARCHIVED]);

		$this->forgetShare();
		ProducerLib::releaseArchived(new ProducerModel()->whereId('IN', $this->cProducerOpening));
		$this->forgetShare();

		$this->assertFalse($this->isInShop($eShop, $eProducer), 'témoin : le producteur sorti est encore dans la boutique');

		return [$eDistribution, $eProducer, $eShop];

	}

	private function isInShop(\shop\Shop $eShop, Producer $eProducer): bool {

		return \shop\Share::model()
			->whereShop($eShop)
			->whereStructure($eProducer['producer'])
			->exists();

	}

	private function forgetShare(): void {
		\shop\ShareLib::clearCache(\shop\ShopLib::getByAmap($this->cProducerOpening->first()['amap']));
	}

	/** L'état des ventes de cette date qui ne sont pas annulées, par structure. */
	private function liveByStructure(Distribution $eDistribution): array {

		$statuses = [];

		foreach($this->salesOf($eDistribution) as $eSale) {
			if($eSale['preparationStatus'] !== \selling\Sale::CANCELED) {
				$statuses[$eSale['structure']['id']][] = $eSale['preparationStatus'];
			}
		}

		ksort($statuses);

		return $statuses;

	}

}
?>
