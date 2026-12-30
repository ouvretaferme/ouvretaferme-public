<?php
namespace amap;

/**
 * La boutique de l'AMAP suit les dates que le producteur livre : elle vend sur chaque date les catalogues
 * que porte `shop\Date.catalogs`, et rien d'autre ne lui dit qui livre.
 *
 * Ce qui s'y prouve :
 * 1. un producteur qui annule sa livraison sort de la boutique ce jour-là, et lui seul ;
 * 2. une livraison reportée quitte la date de départ, la date d'accueil gardant ce qu'elle vend, ou
 *    reprenant ses rayons automatiques quand le producteur ne la tenait plus ;
 * 3. une date décochée, par le producteur ou par le bureau, ne vend plus ses produits ; recochée, elle
 *    reprend ses rayons automatiques et eux seuls ;
 * 4. une date qu'il ne peut pas rendre, ou sur laquelle il n'a jamais été désigné, vend toujours ;
 * 5. publier un contrat ne remet rien en vente sur une date annulée ou reportée ;
 * 6. la date de boutique se verrouille avant les ventes, dans l'ordre de `DistributionLib::lockAmap()`.
 *
 * Décor : deux producteurs, chacun un contrat publié sur les mêmes dates.
 *
 * Lancement : dev/test package=amap file=DistributionHolderShop
 */
class DistributionHolderShopTest extends SubscriptionFixtureTest {

	private \structure\Structure $sceneAmap;

	public function testACanceledDeliveryLeavesTheShop(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eCatalog, , $eCatalogSecond, $cDistribution] = $this->shopScene();

		$eDistribution = $this->nth($cDistribution, 2);

		$this->connect($this->userProducer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/index:doCancelDelivery', $this->input($eProducer, $eDistribution) + ['message' => '']), 'témoin : l\'annulation est refusée');

		$this->assertSells([$eCatalogSecond], $eDistribution, 'la boutique vend encore les produits du producteur qui a annulé, ou plus ceux de l\'autre');
		$this->assertSells([$eCatalog, $eCatalogSecond], $this->nth($cDistribution, 3), 'l\'annulation touche une autre date');

	}

	public function testAPostponedDeliveryLeavesTheShop(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eCatalog, , $eCatalogSecond, $cDistribution] = $this->shopScene();

		$eDistribution = $this->nth($cDistribution, 2);
		$eDistributionHost = $this->nth($cDistribution, 4);

		$this->connect($this->userProducer);

		$this->assertEquals(
			[\ReloadAction::class, NULL],
			$this->executePage('amap/index:doPostponeDelivery', $this->input($eProducer, $eDistribution) + ['postponedTo' => $eDistributionHost['id'], 'message' => '']),
			'témoin : le report est refusé'
		);

		$this->assertSells([$eCatalogSecond], $eDistribution, 'la boutique vend encore les produits du producteur sur la date qu\'il a reportée');
		$this->assertSells([$eCatalog, $eCatalogSecond], $eDistributionHost, 'la date d\'accueil ne vend plus ce qu\'elle vendait');

	}

	/** La date d'accueil avait été décochée : le producteur y livre de nouveau, donc y vend. */
	public function testAPostponementOnAnUncheckedDateSellsThereAgain(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eCatalog, , $eCatalogSecond, $cDistribution] = $this->shopScene();

		$eDistributionHost = $this->nth($cDistribution, 4);

		$this->connect($this->userProducer);

		$cDistributionKept = $cDistribution->find(fn(Distribution $eDistribution) => $eDistribution->is($eDistributionHost) === FALSE);

		$this->assertEquals([\ViewAction::class, NULL], $this->saveDates($eProducer, $cDistribution, $cDistributionKept), 'témoin : les dates ne s\'enregistrent pas');
		$this->assertSells([$eCatalogSecond], $eDistributionHost, 'témoin : la date décochée vend encore les produits du producteur');

		$this->assertEquals(
			[\ReloadAction::class, NULL],
			$this->executePage('amap/index:doPostponeDelivery', $this->input($eProducer, $this->nth($cDistribution, 2)) + ['postponedTo' => $eDistributionHost['id'], 'message' => '']),
			'témoin : le report est refusé'
		);

		$this->assertSells([$eCatalog, $eCatalogSecond], $eDistributionHost, 'la date d\'accueil ne vend pas les produits du producteur qui y livre');

		// Une date qu'il tenait garde ce qu'il y a retiré à la main
		$eDistributionHeld = $this->nth($cDistribution, 5);
		\shop\DateLib::updateCatalog(\shop\DateLib::getById($eDistributionHeld['shopDate']['id']), $eCatalog, FALSE);

		$this->assertEquals(
			[\ReloadAction::class, NULL],
			$this->executePage('amap/index:doPostponeDelivery', $this->input($eProducer, $this->nth($cDistribution, 3)) + ['postponedTo' => $eDistributionHeld['id'], 'message' => '']),
			'témoin : le second report est refusé'
		);

		$this->assertSells([$eCatalogSecond], $eDistributionHeld, 'le report remet en vente ce que le producteur a retiré de la date qu\'il tenait');

	}

	/** Le panneau des dates du producteur, dont la fiche et l'inscription passent par la même suite. */
	public function testAnUncheckedDateLeavesTheShopUntilItIsCheckedAgain(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eCatalog, , $eCatalogSecond, $cDistribution] = $this->shopScene();

		// Un rayon que le producteur ouvre date par date : la case recochée ne sait pas où il le voulait
		$eCatalogManual = $this->ownCatalog($this->shop($this->sceneAmap));

		$this->range($eProducer, $eCatalogManual, \shop\Range::MANUAL);
		$this->sell($cDistribution, $eCatalogManual);

		$eDistribution = $this->nth($cDistribution, 2);
		$eDistributionUndesignated = $this->nth($cDistribution, 7);

		// Une date où personne n'a jamais dit qui livre, alors que la boutique y vend
		DistributionHolder::model()
			->whereProducer($eProducer)
			->whereDistribution($eDistributionUndesignated)
			->delete();

		$cDistributionKept = $cDistribution->find(fn(Distribution $eDistributionKept) => (
			$eDistributionKept->is($eDistribution) === FALSE and
			$eDistributionKept->is($eDistributionUndesignated) === FALSE
		));

		$this->connect($this->userProducer);

		$this->assertEquals([\ViewAction::class, NULL], $this->saveDates($eProducer, $cDistribution, $cDistributionKept), 'témoin : le panneau des dates refuse la date décochée');

		$this->assertTrue($this->holder($eProducer, $eDistribution)->empty(), 'témoin : la date décochée reste tenue');
		$this->assertSells([$eCatalogSecond], $eDistribution, 'la boutique vend encore les produits du producteur sur la date qu\'il ne livre plus');
		$this->assertSells([$eCatalog, $eCatalogManual, $eCatalogSecond], $this->nth($cDistribution, 3), 'décocher une date en touche une autre');
		$this->assertSells([$eCatalog, $eCatalogManual, $eCatalogSecond], $eDistributionUndesignated, 'une date sans producteur désigné ne vend plus rien de lui');

		$cDistributionKept[$eDistribution['id']] = $eDistribution;

		$this->assertEquals([\ViewAction::class, NULL], $this->saveDates($eProducer, $cDistribution, $cDistributionKept), 'témoin : le panneau des dates refuse la date recochée');

		$this->assertEquals(DistributionHolder::ACTIVE, $this->holder($eProducer, $eDistribution)['status'], 'témoin : la date recochée n\'est pas tenue');
		$this->assertSells([$eCatalog, $eCatalogSecond], $eDistribution, 'la date recochée ne reprend pas le rayon automatique, ou reprend celui qui se choisit date par date');

	}

	public function testTheBureauTakesAProducerOffADate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eCatalog, $eProducerSecond, $eCatalogSecond, $cDistribution] = $this->shopScene();

		$eDistribution = $this->nth($cDistribution, 2);

		$this->connect(self::USER);

		$this->executePage('amap/distribution:doUpdateHolders', ['id' => $eDistribution['id'], 'producers' => [$eProducerSecond['id'] => $eProducerSecond['id']]]);

		$this->assertTrue($this->holder($eProducer, $eDistribution)->empty(), 'témoin : le producteur retiré reste désigné');
		$this->assertSells([$eCatalogSecond], $eDistribution, 'la boutique vend encore les produits du producteur que le bureau a retiré de la date');

		$this->executePage('amap/distribution:doUpdateHolders', ['id' => $eDistribution['id'], 'producers' => [$eProducer['id'] => $eProducer['id'], $eProducerSecond['id'] => $eProducerSecond['id']]]);

		$this->assertSells([$eCatalog, $eCatalogSecond], $eDistribution, 'le producteur remis sur la date n\'y vend plus');

	}

	/** Un panier signé retient le producteur sur la date : la case décochée ne la rend pas, et la boutique non plus. */
	public function testADateHeldByABasketKeepsSelling(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eCatalog, , $eCatalogSecond, $cDistribution, $eContract, $eProduct, $ePoint] = $this->shopScene();

		$this->connect($this->userProducer);

		$eCustomer = $this->customer($this->sceneAmap, 'Nora', email: 'zztest.nora@example.org');

		$this->engage($this->sceneAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		DistributionHolderLib::synchronizeByProducer($eProducer, $cDistribution, new \Collection());

		$eDistribution = $this->nth($cDistribution, 2);

		$this->assertTrue($this->holder($eProducer, $eDistribution)->notEmpty(), 'témoin : la date qui a un panier est rendue');
		$this->assertSells([$eCatalog, $eCatalogSecond], $eDistribution, 'une date que le producteur livre toujours ne vend plus ses produits');

	}

	public function testAPublicationSellsNothingOnADateNoLongerDelivered(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eCatalog, , $eCatalogSecond, $cDistribution, , $eProduct] = $this->shopScene();

		$eDistributionCanceled = $this->nth($cDistribution, 2);
		$eDistributionPostponed = $this->nth($cDistribution, 3);

		$this->connect($this->userProducer);

		$this->executePage('amap/index:doCancelDelivery', $this->input($eProducer, $eDistributionCanceled) + ['message' => '']);
		$this->executePage('amap/index:doPostponeDelivery', $this->input($eProducer, $eDistributionPostponed) + ['postponedTo' => $this->nth($cDistribution, 5)['id'], 'message' => '']);

		$this->assertEquals(
			[DistributionHolder::CANCELED, DistributionHolder::POSTPONED],
			[$this->holder($eProducer, $eDistributionCanceled)['status'], $this->holder($eProducer, $eDistributionPostponed)['status']],
			'témoin : les deux livraisons ne sont pas annulée et reportée'
		);

		$eCatalogNew = $this->ownCatalog($this->shop($this->sceneAmap));

		$this->offer($eCatalogNew, $eProduct);
		$this->publish($eProducer, $cDistribution, [[$eProduct, $eCatalogNew]]);

		$this->assertSells([$eCatalog, $eCatalogNew, $eCatalogSecond], $this->nth($cDistribution, 4), 'témoin : le contrat publié ne garnit pas la boutique');
		$this->assertSells([$eCatalogSecond], $eDistributionCanceled, 'publier un contrat remet en vente la date annulée');
		$this->assertSells([$eCatalogSecond], $eDistributionPostponed, 'publier un contrat remet en vente la date reportée');

	}

	/**
	 * La boutique verrouille la date avant d'y créer une commande : prise après les ventes, une
	 * annulation et une commande du même jour s'attendraient l'une l'autre.
	 */
	public function testTheShopDateIsLockedBeforeTheSales(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, , , , $cDistribution] = $this->shopScene();

		$this->connect($this->userProducer);

		foreach([
			'amap/index:doCancelDelivery' => [$this->nth($cDistribution, 2), []],
			'amap/index:doPostponeDelivery' => [$this->nth($cDistribution, 3), ['postponedTo' => $this->nth($cDistribution, 5)['id']]]
		] as $route => [$eDistributionLeft, $input]) {

			$queries = \Database::capture(fn() => $this->executePage($route, $this->input($eProducer, $eDistributionLeft) + $input + ['message' => '']));

			$locked = $this->findLockOn($queries, \shop\Date::model());
			$holder = $this->findLock($queries, $this->holder($eProducer, $eDistributionLeft));
			$sale = $this->findLockOn($queries, \selling\Sale::model());

			$this->assertTrue($holder !== NULL and $locked !== NULL and $locked > $holder, $route.' ne verrouille pas la date de boutique après la livraison');
			$this->assertTrue($sale === NULL or $locked < $sale, $route.' verrouille une vente avant la date de boutique');

		}

	}

	/**
	 * Deux producteurs qui livrent toutes les dates, chacun un contrat publié, donc son catalogue en
	 * vente sur chacune : `[$eProducer, $eCatalog, $eProducerSecond, $eCatalogSecond, $cDistribution,
	 * $eContract, $eProduct, $ePoint]`.
	 */
	private function shopScene(): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContractOpen, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$this->connect(self::USER);

		$this->sceneAmap = $eStructureAmap;

		$eProducer = $this->producer($eContractOpen);
		// Le catalogue que la saison a déjà mis en vente : il est de ce producteur
		$eCatalog = $this->catalog($eStructureAmap, $this->shop($eStructureAmap));

		$this->offer($eCatalog, $eProduct);
		$eContract = $this->publish($eProducer, $cDistribution, [[$eProduct, $eCatalog]]);

		$eStructureSecond = $this->getStructure($this->structureSecond);
		$eProducerSecond = $this->link($this->structureSecond);

		$this->hold($eProducerSecond, $cDistribution, ...$cDistribution->makeArray(fn(Distribution $eDistribution) => $eDistribution));

		$eCatalogSecond = $this->ownCatalog($this->shop($eStructureAmap), $eStructureSecond);
		$eProductSecond = $this->product(4.5, $eStructureSecond);

		$this->offer($eCatalogSecond, $eProductSecond, $eStructureSecond);
		$this->publish($eProducerSecond, $cDistribution, [[$eProductSecond, $eCatalogSecond]]);

		$this->assertSells([$eCatalog, $eCatalogSecond], $this->nth($cDistribution, 2), 'témoin : la boutique ne vend pas les produits des deux producteurs');

		return [$eProducer, $eCatalog, $eProducerSecond, $eCatalogSecond, $cDistribution, $eContract, $eProduct, $ePoint];

	}

	/** Un contrat du producteur sur toute la saison, publié par le produit, qui garnit la boutique. */
	private function publish(Producer $eProducer, \Collection $cDistribution, array $lines): Contract {

		$eContract = $this->contract(
			$eProducer,
			$this->getDeliveryDate($this->nth($cDistribution, 0)),
			$this->getDeliveryDate($this->nth($cDistribution, $cDistribution->count() - 1))
		);

		foreach($lines as [$eProduct, $eCatalog]) {
			$this->line($eContract, $eProduct, $eCatalog);
		}

		ContractLib::publish(ContractLib::getByProducerAndId($eProducer, $eContract['id']));

		return ContractLib::getById($eContract['id'], Contract::getSelection());

	}

	private function range(Producer $eProducer, \catalog\Catalog $eCatalog, string $status): void {

		\shop\RangeLib::create(new \shop\Range([
			'shop' => $this->shop($this->sceneAmap),
			'structure' => $eProducer['producer'],
			'catalog' => $eCatalog,
			'status' => $status,
			'department' => new \shop\Department(),
			'cDate' => new \Collection()
		]));

	}

	private function sell(\Collection $cDistribution, \catalog\Catalog $eCatalog): void {

		foreach($cDistribution as $eDistribution) {
			\shop\DateLib::updateCatalog(new \shop\Date(['id' => $eDistribution['shopDate']['id']]), $eCatalog, TRUE);
		}

	}

	private function input(Producer $eProducer, Distribution $eDistribution): array {

		return [
			'id' => $eProducer['producer']['id'],
			'producer' => $eProducer['id'],
			'distribution' => $eDistribution['id']
		];

	}

	/** « Modifier mes dates » enregistré par l'adresse du produit, sur toute la saison : seul ce chemin poste des identifiants. */
	private function saveDates(Producer $eProducer, \Collection $cDistribution, \Collection $cDistributionKept): array {

		return $this->executePage('amap/producer:doUpdateHolder', [
			'id' => $eProducer['id'],
			'distributions' => $cDistributionKept->getIds(),
			'datesFrequency' => '',
			'datesStartAt' => $this->getDeliveryDate($cDistribution->first()),
			'datesEndAt' => $this->getDeliveryDate($cDistribution->last())
		]);

	}

	private function holder(Producer $eProducer, Distribution $eDistribution): DistributionHolder {

		return DistributionHolder::model()
			->select(['id', 'status'])
			->whereProducer($eProducer)
			->whereDistribution($eDistribution)
			->get();

	}

	/** Les catalogues que la boutique vend sur la date, relus en base. */
	private function assertSells(array $catalogs, Distribution $eDistribution, string $message): void {

		$expected = array_map(fn(\catalog\Catalog $eCatalog) => $eCatalog['id'], $catalogs);
		$found = \shop\DateLib::getById($eDistribution['shopDate']['id'])['catalogs'];

		sort($expected);
		sort($found);

		$this->assertEquals($expected, $found, $message);

	}

}
?>
