<?php
namespace amap;

require_once __DIR__.'/../../shop/test/ShareFixture.php';

/**
 * Un producteur qui quitte l'AMAP avec des commandes de la boutique à livrer : une commande confirmée ou
 * préparée est due comme un panier, jusqu'au jour de sa livraison (décidé le 2026-12-24). Avant, le retrait
 * ne pesait que les souscriptions, et le client venait chercher une commande que personne ne livrait :
 *
 * 1. le producteur sorti garde la date de la commande, sa feuille et l'AMAP dans son espace, et la commande
 *    reste confirmée ; les dates où il n'a rien à livrer ne sont plus les siennes ;
 * 2. les panneaux de retrait et de départ disent les commandes, le jour de la dernière livraison, et ne
 *    comptent pas ces dates parmi celles qu'il perd ;
 * 3. une commande préparée retient comme une commande confirmée, une commande annulée ne retient rien ;
 * 4. le lendemain de la livraison, plus rien ne le retient ;
 * 5. il ne prend plus de commande : ses gammes et ses catalogues quittent la boutique, sa participation
 *    reste, et l'autre producteur de la date vend toujours ;
 * 6. sorti avec des paniers à livrer, il ne prend plus de commande non plus, et ses ventes de paniers
 *    naissent toujours ;
 * 7. sorti, il peut encore annuler sa livraison, ce qui annule la commande et le libère ;
 * 8. l'e-mail qui prévient le bureau du départ dit les commandes que le producteur livre encore ;
 * 9. réactivé, il retrouve sa participation à la boutique sans erreur ;
 * 10. dès qu'il ne doit plus rien, la passe de l'heure le retire de la boutique, avec le catalogue qu'il y
 *     aurait remis, et ferme l'espace AMAP de sa structure. Seul le retrait le faisait : sa dernière livraison
 *     passée ou annulée, il gardait sa participation, et une date neuve naissait avec le catalogue d'un ancien ;
 * 11. la passe laisse le producteur sorti qui livre encore, et le producteur présent ;
 * 12. sorti de la boutique, il garde l'espace AMAP tant qu'un règlement l'y attend ou qu'une autre AMAP le compte ;
 * 13. les deux panneaux disent que ses produits ne seront plus en vente, quand il en a dans une boutique ouverte ;
 * 14. sa dernière livraison annulée, l'écran d'où part le geste mène à la liste de ses AMAP ;
 * 15. une commande retient la fermeture de l'AMAP : le panneau nomme le producteur qui la livre et dit le jour
 *     où l'AMAP pourra fermer, seule ou avec des souscriptions ;
 * 16. la ligne d'une AMAP fermée dit les commandes, les souscriptions et le règlement qui la retiennent ;
 * 17. sorti, il n'associe plus de catalogue à la boutique où il livre encore : ses écrans ne le proposent plus, et la
 *     page le refuse. Actif ou réactivé, il lit le bouton et l'accueil ;
 * 18. sorti, il ne saisit plus de vente dans la boutique, à aucune date : une vente saisie sur une date lointaine
 *     repoussait sa sortie et la fermeture de l'AMAP. « Créer les ventes » fait encore naitre celles de ses paniers ;
 * 19. saisir une vente ou l'associer à une boutique ne propose plus au producteur sorti les dates de l'AMAP, qui lui
 *     seraient refusées. Ses propres boutiques et les autres boutiques collectives y restent.
 *
 * Décor : `ShopOrderFixtureTest`.
 *
 * Lancement : dev/test package=amap file=ProducerRetireOrder
 */
class ProducerRetireOrderTest extends ShopOrderFixtureTest {

	use \shop\ShareFixture;

	/** Le refus de fermer une AMAP qui attend encore une livraison ou un règlement. */
	private const REFUSED = [\FailAction::class, 'amap\Producer::closeServing'];

	public function init(): void {

		parent::init();
		$this->seedAmapBlank();

	}

	public function testTheRetiredProducerKeepsTheDateOfAnOrder(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 2);
		$eDistributionFree = $this->nth($this->cDistribution, 3);

		[, $eSale] = $this->order($eDistribution);

		$eProducer = $this->producer($this->eContract);

		$this->retireByBureau($eProducer);

		$this->assertEquals(\selling\Sale::CONFIRMED, $this->saleRead($eSale)['preparationStatus'], 'le retrait touche à la commande');
		$this->assertEquals([[$eDistribution['id']], TRUE], $this->datesHeld($eProducer), 'le producteur sorti ne tient pas la seule date de sa commande');
		$this->assertTrue($this->isOnSheet($eDistribution, $eProducer), 'la feuille de la date perd le producteur attendu par un client');
		$this->assertFalse($this->isOnSheet($eDistributionFree, $eProducer), 'la feuille d\'une date sans rien à livrer garde le producteur sorti');

		$data = $this->bureauList();

		$this->assertEquals(
			[[$eProducer['id']], $this->getDeliveryDate($eDistribution), 1],
			[$data->cProducer->getIds(), $data->cProducer[$eProducer['id']]['deliveringUntil'], $data->counts[Producer::ACTIVE]],
			'la liste du bureau perd le producteur, ou ne dit pas jusqu\'à quand il livre'
		);

		$this->forgetSeed();
		$sheet = $this->sheetOf($eDistribution, $eProducer);

		$this->assertTrue(str_contains($sheet, '1 commande de la boutique à remettre ce jour-là'), 'le producteur sorti ne lit plus sa feuille : '.$sheet);
		$this->assertTrue($this->hasAmap(), 'la structure perd l\'espace AMAP où elle livre encore');

	}

	public function testThePanelsSayTheOrders(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eProducer = $this->producer($this->eContract);

		[$archiveEmpty, $leaveEmpty, $holdsEmpty] = $this->panels($eProducer);

		$this->assertTrue(str_contains($archiveEmpty, 'passera parmi les anciens producteurs de l\'AMAP.'), 'témoin : sans rien à livrer, le retrait date la sortie : '.$archiveEmpty);
		$this->assertTrue(str_contains($leaveEmpty, 'Vous passerez parmi les anciens producteurs de '), 'témoin : sans rien à livrer, le départ date la sortie : '.$leaveEmpty);
		$this->assertFalse(str_contains($archiveEmpty.$leaveEmpty, 'boutique'), 'un panneau dit une commande qui n\'existe pas');

		$this->order($this->nth($this->cDistribution, 1));

		[$archive, $leave] = $this->panels($eProducer);

		$this->assertTrue(str_contains($archive, 'Le producteur livre la commande déjà passée dans la boutique.'), 'le retrait ne dit pas la commande : '.$archive);
		$this->assertTrue(str_contains($leave, 'Vous livrez la commande déjà passée dans la boutique. Pour ne pas la livrer, annulez ou reportez votre livraison.'), 'le départ ne dit pas la commande : '.$leave);

		$eDistributionLast = $this->nth($this->cDistribution, 4);
		$this->order($eDistributionLast);

		[$archive, $leave, $holds] = $this->panels($eProducer);

		$date = \util\DateUi::numeric($this->getDeliveryDate($eDistributionLast), \util\DateUi::DATE);

		$this->assertTrue(str_contains($archive, 'passera parmi les anciens producteurs après le '.$date.', jour de sa dernière livraison.'), 'le retrait ne date pas la sortie de la dernière commande : '.$archive);
		$this->assertTrue(str_contains($leave, 'Vous passerez parmi les anciens producteurs après le '.$date.', jour de votre dernière livraison.'), 'le départ ne date pas la sortie de la dernière commande : '.$leave);
		$this->assertTrue(str_contains($archive, 'Le producteur livre les 2 commandes déjà passées dans la boutique.'), 'le retrait ne compte pas les commandes : '.$archive);
		$this->assertTrue(str_contains($leave, 'Vous livrez les 2 commandes déjà passées dans la boutique. Pour ne pas les livrer, annulez ou reportez vos livraisons.'), 'le départ ne compte pas les commandes : '.$leave);
		$this->assertEquals([$holdsEmpty[0] - 2, $holdsEmpty[1] - 2], $holds, 'une date où un client attend sa commande compte parmi celles que le producteur ne livrera pas');

	}

	/** Deux articles dans la même commande n'en font pas deux. */
	public function testAnOrderCountsOnceWhateverItsItems(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		[, $eSale] = $this->order($this->nth($this->cDistribution, 1));

		$this->connect($this->userProducer);
		$this->itemOutside($eSale, 4.0);

		$eProducer = $this->producer($this->eContract);
		ProducerLib::fillOrdersDue(new \Collection([$eProducer]));

		$this->assertEquals([2, 1], [\selling\Item::model()->whereSale($eSale)->count(), $eProducer['ordersDue']], 'une commande de deux articles compte pour deux');

	}

	public function testAPreparedOrderHoldsAndACanceledOneDoesNot(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 1);
		[$eSaleParent, $eSale] = $this->order($eDistribution);

		$eProducer = $this->producer($this->eContract);

		$this->connect($this->userProducer);
		\selling\SaleLib::updatePreparationStatusCollection(new \Collection([$this->saleRead($eSale)]), \selling\Sale::PREPARED);

		$this->assertEquals([\selling\Sale::PREPARED, [1, $this->getDeliveryDate($eDistribution)]], [$this->saleRead($eSale)['preparationStatus'], $this->ordersDue($eProducer)], 'une commande préparée ne retient pas le producteur');

		\selling\SaleLib::updatePreparationStatusCollection(new \Collection([$eSaleParent, $this->saleRead($eSale)]), \selling\Sale::CANCELED);

		$this->assertEquals([\selling\Sale::CANCELED, [0, NULL]], [$this->saleRead($eSale)['preparationStatus'], $this->ordersDue($eProducer)], 'une commande annulée retient le producteur');

		$this->retireByBureau($eProducer);

		$this->assertEquals([[], FALSE], $this->datesHeld($eProducer), 'le producteur sorti tient une date dont la commande est annulée');
		$this->assertEquals(0, $this->countShares(), 'le producteur que rien ne retient garde sa participation à la boutique');

	}

	public function testTheDayAfterTheOrderNothingHoldsHim(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 1);
		$this->order($eDistribution);

		$eProducer = $this->producer($this->eContract);
		$this->retireByBureau($eProducer);

		$date = $this->getDeliveryDate($eDistribution);

		$this->setClock($date.' 22:00:00');

		$this->assertEquals([[$eProducer['id']], 0], $this->listed(), 'le producteur quitte la liste le jour même de la livraison');

		$this->setClock(date('Y-m-d', strtotime($date.' +1 day')).' 08:00:00');

		$this->assertEquals([[], 1], $this->listed(), 'le producteur reste dans la liste une fois la commande livrée');

	}

	public function testTheRetiredProducerSellsNoMore(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 1);

		$this->link($this->structureSecond);

		$this->order($eDistribution);
		$this->order($this->nth($this->cDistribution, 2), $this->getStructure($this->structureSecond));

		$eProducer = $this->producer($this->eContract);
		$eStructureOther = $this->getStructure($this->structureSecond);

		$this->assertTrue($this->sells($this->structureFirst, $eDistribution), 'témoin : le producteur ne vend pas sur la date');
		$this->assertEquals([1, 1], [$this->countRanges(), $this->countShares()], 'témoin : le producteur n\'a ni gamme ni participation');

		$this->retireByBureau($eProducer);

		$this->assertFalse($this->sells($this->structureFirst, $eDistribution), 'le producteur sorti vend encore sur la date de sa commande');
		$this->assertEquals([0, 1], [$this->countRanges(), $this->countShares()], 'le producteur sorti garde sa gamme, ou perd la participation où passe sa commande');
		$this->assertTrue($this->sells($eStructureOther['id'], $this->nth($this->cDistribution, 2)), 'l\'autre producteur ne vend plus');

	}

	public function testARetiredProducerWithBasketsSellsNoMore(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 1);

		$eSubscription = $this->member('Gisèle', new \user\User(), 'gisele.zzretrait@example.org');
		[, $eSale] = $this->order($eDistribution);

		$eProducer = $this->producer($this->eContract);

		// La commande annulée, seuls les paniers le retiennent
		$this->connect($this->userProducer);
		\selling\SaleLib::updatePreparationStatusCollection(new \Collection([$this->saleRead($eSale)]), \selling\Sale::CANCELED);

		$this->assertTrue($this->sells($this->structureFirst, $eDistribution), 'témoin : le producteur ne vend pas sur la date');

		$this->retireByBureau($eProducer, [$eSubscription['id'] => CustomerLib::LEAVE_KEEP]);

		$this->assertFalse($this->sells($this->structureFirst, $eDistribution), 'le producteur sorti qui livre des paniers vend encore dans la boutique');
		$this->assertEquals(1, $this->countShares(), 'le producteur sorti perd la participation où passent ses paniers');

		$this->setClock($this->getDeliveryDate($eDistribution).' 07:00:00');
		$this->connect($this->userProducer);

		SaleLib::createByDistribution($eProducer, DistributionLib::getById($eDistribution['id'], Distribution::getSelection()));

		$this->assertEquals(1, \selling\Item::model()
			->join(\selling\Sale::model(), 'm1.sale = m2.id')
			->where('m1.subscription', $eSubscription)
			->where('m2.shopDate', $eDistribution['shopDate'])
			->count(), 'la vente du panier ne nait plus');
		$this->assertEquals([0, NULL], $this->ordersDue($eProducer), 'la vente d\'un panier compte pour une commande de la boutique');

	}

	public function testTheRetiredProducerCanStillCancelItsDelivery(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 1);
		[, $eSale] = $this->order($eDistribution);

		$eProducer = $this->producer($this->eContract);
		$this->retireByBureau($eProducer);

		$this->connect($this->userProducer);
		$this->forgetSeed();

		$this->executePageAction('amap/index:doCancelDelivery', ['id' => $eProducer['producer']['id'], 'producer' => $eProducer['id'], 'distribution' => $eDistribution['id'], 'message' => '']);

		$this->assertEquals([\selling\Sale::CANCELED, [[], FALSE]], [$this->saleRead($eSale)['preparationStatus'], $this->datesHeld($eProducer)], 'le producteur sorti n\'annule pas sa livraison, ou reste retenu une fois la commande annulée');

	}

	public function testTheLeaveMailSaysTheOrders(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$this->order($this->nth($this->cDistribution, 1));
		$this->order($this->nth($this->cDistribution, 2));

		$eProducer = $this->producer($this->eContract);

		$this->connect($this->userProducer);

		$data = new \stdClass();
		$this->executePageAction('amap/producer:doArchive', ['id' => $eProducer['id'], 'origin' => 'amap'], data: $data);

		$text = $data->e['mailsNotified'][0][1][1];

		$this->assertTrue(str_contains($text, 'Il livre encore les 2 commandes déjà passées dans la boutique.'), 'le bureau ne lit pas les commandes que le producteur livre encore : '.$text);

	}

	public function testAnOrderHoldsTheClosing(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eStructureAmap = \structure\StructureLib::getById($this->amap);

		CloseLib::fillServing($eStructureAmap);
		$this->assertEquals(ProducerLib::SERVING_NONE, $eStructureAmap['amapServing'], 'témoin : l\'AMAP du décor est déjà retenue');

		$eDistribution = $this->nth($this->cDistribution, 1);
		$date = $this->getDeliveryDate($eDistribution);

		$this->order($eDistribution);
		$this->connect(self::USER);

		CloseLib::fillServing($eStructureAmap);
		CloseLib::fillProducersServing($eStructureAmap);

		$this->assertEquals(['subscriptions' => 0, 'orders' => 1, 'until' => $date, 'unpaid' => FALSE], $eStructureAmap['amapServing'], 'une commande ne retient pas l\'AMAP');
		$this->assertEquals(self::REFUSED, $this->close(), 'l\'AMAP ferme sur une commande à livrer');

		$h = $this->textOf(new ProducerUi()->getCloseServing($eStructureAmap));

		$this->assertTrue(str_contains($h, $eStructureAmap['cProducerServing']->first()['producer']['name']) and str_contains($h, 'Commandes de la boutique 1 commande, dernière livraison le '.ContractWaitingUi::getDay($date)), 'le panneau de la fermeture ne dit pas qui livre la commande : '.$h);

		$closable = fn(string $last): string => 'Vous pourrez fermer l\'AMAP à partir du '.\util\DateUi::numeric(date('Y-m-d', strtotime($last.' +1 day')), \util\DateUi::DATE).'.';

		$this->assertTrue(str_contains($this->closePanel(), 'Des commandes de la boutique restent à livrer. '.$closable($date)), 'le panneau de fermeture ne dit pas que des commandes la retiennent');

		$this->connect($this->userProducer);
		$this->engage($eStructureAmap, $this->eContract, $this->customer($eStructureAmap, 'Agathe'), $this->eProduct, $this->ePoint, $this->cDistribution);
		$this->connect(self::USER);

		$this->assertTrue(str_contains($this->closePanel(), 'Des souscriptions et des commandes de la boutique ont encore des livraisons à venir. '.$closable($this->getDeliveryDate($this->cDistribution->last()))), 'le panneau de fermeture ne dit pas les souscriptions et les commandes');

	}

	public function testAPastOrderFreesTheClosing(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 1);

		$this->order($eDistribution);
		$this->connect(self::USER);
		$this->assertEquals(self::REFUSED, $this->close(), 'témoin : la commande à livrer ne retient pas l\'AMAP');

		$this->setClock(date('Y-m-d', strtotime($this->getDeliveryDate($eDistribution).' +1 day')).' 08:00:00');

		$this->assertEquals([\RedirectAction::class, NULL], $this->close(), 'une commande passée retient l\'AMAP');

	}

	public function testTheClosedLineSaysWhatHoldsTheAmap(): void {

		$orders = 'Les producteurs livrent encore des commandes de la boutique jusqu\'au 28/01/2027';
		$both = 'Les producteurs livrent encore 2 souscriptions et des commandes de la boutique jusqu\'au 28/01/2027';
		$subscriptions = 'Les producteurs livrent encore 2 souscriptions jusqu\'au 28/01/2027';

		$cases = [
			[0, 1, FALSE, $orders.', puis l\'AMAP sera retirée de vos espaces.'],
			[0, 1, TRUE, $orders.', et l\'AMAP restera dans vos espaces tant qu\'un règlement y est attendu.'],
			[2, 1, FALSE, $both.', puis l\'AMAP sera retirée de vos espaces.'],
			[2, 1, TRUE, $both.', et l\'AMAP restera dans vos espaces tant qu\'un règlement y est attendu.'],
			[2, 0, FALSE, $subscriptions.', puis l\'AMAP sera retirée de vos espaces.'],
			[2, 0, TRUE, $subscriptions.', et l\'AMAP restera dans vos espaces tant qu\'un règlement y est attendu.']
		];

		foreach($cases as [$countSubscriptions, $countOrders, $unpaid, $expected]) {

			$eStructureAmap = new \structure\Structure([
				'amapServing' => ['subscriptions' => $countSubscriptions, 'orders' => $countOrders, 'until' => '2027-01-28', 'unpaid' => $unpaid]
			]);

			$this->assertEquals('L\'AMAP est fermée. '.$expected, trim($this->textOf(\structure\StructureAmapUi::getClosedLine($eStructureAmap))), 'la ligne d\'une AMAP fermée dit mal ce qui la retient');

		}

	}

	public function testTheRetiredProducerAssociatesNoCatalog(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 1);
		$eProducer = $this->producer($this->eContract);

		$this->order($eDistribution);

		$this->assertEquals([1, 0, FALSE], $this->associates($eDistribution), 'témoin : le producteur actif ne peut pas associer un autre catalogue');

		$this->retireByBureau($eProducer);

		$this->assertEquals([0, 0, FALSE], $this->associates($eDistribution), 'l\'écran propose au producteur sorti d\'associer un catalogue');
		$this->assertEquals([\NotExpectedAction::class, 'acceptCreate'], $this->executePage('shop/range:create', ['structure' => $this->structureFirst, 'shop' => $this->shop($this->getStructure($this->amap))['id']], 'GET'), 'le panneau s\'ouvre au producteur sorti');
		$this->assertEquals([[\NotExpectedAction::class, 'acceptCreate'], 0], [$this->associate(), $this->countRanges()], 'le producteur sorti remet un catalogue dans la boutique');

		$this->connect(self::USER);
		$this->executePage('amap/producer:doRestore', ['id' => $eProducer['id']]);

		$this->assertEquals([1, 2, TRUE], $this->associates($eDistribution), 'le producteur réactivé ne lit plus l\'accueil de la boutique');
		$this->assertEquals([\RedirectAction::class, 1], [$this->associate()[0], $this->countRanges()], 'le producteur réactivé n\'associe pas son catalogue');

	}

	public function testTheRetiredProducerEntersNoSale(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 1);
		$eDistributionLast = $this->nth($this->cDistribution, 4);
		$eProducer = $this->producer($this->eContract);

		$eSubscription = $this->member('Gisèle', new \user\User(), 'gisele.zzretrait@example.org');
		$eCustomer = $this->customer($this->getStructure($this->structureFirst), 'Lou');

		// Un pays non vérifié ou une TVA jamais réglée refuserait la vente pour une autre raison que la date
		\structure\Structure::model()->update($this->getStructure($this->structureFirst), ['verifiedCountry' => TRUE]);
		\structure\Configuration::model()
			->whereStructure($this->structureFirst)
			->update(['hasVat' => FALSE]);

		$enter = function() use($eCustomer, $eDistributionLast): array {

			$this->connect($this->userProducer);

			return [
				$this->executePage('selling/sale:doCreateCollection', [
					'structure' => $this->structureFirst,
					'customers' => [$eCustomer['id']],
					'shopDate' => $eDistributionLast['shopDate']['id'],
					'shopPoint' => $this->ePoint['id'],
					'deliveredAt' => $this->getDeliveryDate($eDistributionLast),
					'preparationStatus' => \selling\Sale::CONFIRMED
				])[0],
				\selling\Sale::model()->whereCustomer($eCustomer)->count()
			];

		};

		$this->assertTrue($this->offersEntry($eDistributionLast), 'témoin : la boutique ne propose pas de saisir une vente au producteur actif');

		$this->retireByBureau($eProducer, [$eSubscription['id'] => CustomerLib::LEAVE_KEEP]);

		$this->assertFalse($this->offersEntry($eDistributionLast), 'la boutique propose au producteur sorti de saisir une vente');
		$this->assertEquals([\NotAllowedAction::class, 0], $enter(), 'le producteur sorti saisit une vente sur une date lointaine');

		$this->setClock($this->getDeliveryDate($eDistribution).' 07:00:00');
		$this->connect($this->userProducer);

		$this->executePage('amap/index:doCreateSales', ['id' => $this->structureFirst, 'producer' => $eProducer['id'], 'distribution' => $eDistribution['id']]);

		$this->assertEquals(1, $this->sales($eProducer, $eDistribution)->count(), 'le producteur sorti ne crée plus les ventes de ses paniers');

		$this->connect(self::USER);
		$this->executePage('amap/producer:doRestore', ['id' => $eProducer['id']]);

		$this->assertTrue($this->offersEntry($eDistributionLast), 'la boutique ne propose plus de saisir une vente au producteur réactivé');
		$this->assertEquals([\RedirectAction::class, 1], $enter(), 'le producteur réactivé ne saisit pas de vente');

	}

	public function testTheRetiredProducerIsNotOfferedTheShopOfTheAmap(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->structureFirst);
		$eProducer = $this->producer($this->eContract);

		$this->order($this->nth($this->cDistribution, 1));

		$amap = $this->shop($this->getStructure($this->amap))['id'];
		$own = $this->createShop($eStructure, FALSE)['id'];

		$eShopShared = $this->createShop($this->getStructure($this->structureSecond), TRUE);
		$this->joinAsProducer($eShopShared, $eStructure);
		$shared = $eShopShared['id'];

		$offered = function() use($eStructure, $amap, $own, $shared): array {
			$this->connect($this->userProducer);
			return array_values(array_intersect([$amap, $own, $shared], \shop\ShopLib::getAroundByStructure($eStructure, \shop\Shop::PRIVATE)->getIds()));
		};

		$this->assertEquals([$amap, $own, $shared], $offered(), 'témoin : le producteur actif ne lit pas toutes ses boutiques');

		$this->retireByBureau($eProducer);

		$this->assertEquals(1, $this->countShares(), 'témoin : le producteur sorti qui doit une commande n\'est plus dans la boutique');
		$this->assertEquals([$own, $shared], $offered(), 'la boutique de l\'AMAP est encore proposée au producteur sorti, ou une autre ne l\'est plus');

		$this->connect(self::USER);
		$this->executePage('amap/producer:doRestore', ['id' => $eProducer['id']]);

		$this->assertEquals([$amap, $own, $shared], $offered(), 'le producteur réactivé ne retrouve pas la boutique de l\'AMAP');

	}

	public function testARestoredProducerFindsItsShareAgain(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$this->order($this->nth($this->cDistribution, 1));

		$eProducer = $this->producer($this->eContract);
		$this->retireByBureau($eProducer);

		$this->connect(self::USER);
		$this->executePageAction('amap/producer:doRestore', ['id' => $eProducer['id']]);

		$this->assertEquals([Producer::ACTIVE, 1], [Producer::model()->whereId($eProducer)->getValue('status'), $this->countShares()], 'la réactivation échoue sur la participation gardée');

	}

	/** Le retrait par la page, au nom du bureau. */
	public function testTheProducerWhoOwesNothingMoreLeavesTheShop(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 1);
		$eDistributionNext = $this->nth($this->cDistribution, 3);

		$this->order($eDistribution);

		$eProducer = $this->producer($this->eContract);

		$this->release();
		$this->assertEquals([1, 1, TRUE], [$this->countRanges(), $this->countShares(), $this->hasAmap()], 'la passe touche à un producteur présent');

		$this->retireByBureau($eProducer);
		$this->sellAgain($eDistributionNext);

		$this->assertEquals([1, TRUE], [$this->countRanges(), $this->sells($this->structureFirst, $eDistributionNext)], 'décor : le producteur sorti n\'a pas remis de catalogue');

		$date = $this->getDeliveryDate($eDistribution);

		$this->setClock($date.' 22:00:00');
		$this->release();

		$this->assertEquals([1, 1, TRUE], [$this->countRanges(), $this->countShares(), $this->hasAmap()], 'la passe touche au producteur sorti le jour de sa dernière livraison');

		$this->setClock(date('Y-m-d', strtotime($date.' +1 day')).' 01:00:00');
		$this->release();

		$this->assertEquals(
			[0, 0, FALSE, FALSE],
			[$this->countRanges(), $this->countShares(), $this->sells($this->structureFirst, $eDistributionNext), $this->hasAmap()],
			'un ancien producteur garde sa participation, vend encore, ou garde l\'espace AMAP'
		);

		$this->release();
		$this->assertEquals(Producer::ARCHIVED, Producer::model()->whereId($eProducer)->getValue('status'), 'une seconde passe échoue ou change son état');

	}

	public function testTheCanceledDeliveryFreesTheShop(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 1);

		$this->link($this->structureSecond);
		$this->order($eDistribution);
		$this->order($this->nth($this->cDistribution, 2), $this->getStructure($this->structureSecond));

		$eProducer = $this->producer($this->eContract);
		$this->retireByBureau($eProducer);

		$this->connect($this->userProducer);
		$this->forgetSeed();

		$path = 'ferme/'.$eProducer['producer']['id'].'/amap/'.$eProducer['id'].'/distributions/'.$eDistribution['id'].'/feuille';

		$this->assertTrue(str_contains($this->renderRoute($path), 'commande de la boutique'), 'témoin : le producteur sorti ne lit pas sa feuille');

		$this->executePageAction('amap/index:doCancelDelivery', ['id' => $eProducer['producer']['id'], 'producer' => $eProducer['id'], 'distribution' => $eDistribution['id'], 'message' => '']);
		$this->forgetSeed();

		$this->assertEquals(\RedirectAction::class, $this->renderRoute($path), 'l\'écran rechargé après la dernière annulation est introuvable');

		$this->release();

		$this->assertEquals([0, 0, FALSE], [$this->countRanges(), $this->countShares(), $this->hasAmap()], 'sa dernière livraison annulée, le producteur sorti reste dans la boutique');
		$this->assertTrue($this->sells($this->structureSecond, $this->nth($this->cDistribution, 2)), 'l\'autre producteur ne vend plus');

	}

	public function testTheSpaceStaysForAPaymentAwaited(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eStructureAmap = $this->getStructure($this->amap);
		$eDistribution = $this->nth($this->cDistribution, 1);

		$this->connect($this->userProducer);
		$this->tune($this->eContract, ['paymentMode' => Contract::SALE]);
		$eSubscription = $this->engage($eStructureAmap, $this->eContract, $this->customer($eStructureAmap, 'Agathe'), $this->eProduct, $this->ePoint, $this->cDistribution, [$eDistribution['id']]);

		$eProducer = $this->producer($this->eContract);

		$this->connect($this->userProducer);
		SaleLib::createByDistribution($eProducer, $eDistribution);

		$this->retireByBureau($eProducer, [$eSubscription['id'] => CustomerLib::LEAVE_KEEP]);

		$this->setClock(date('Y-m-d', strtotime($this->getDeliveryDate($eDistribution).' +1 day')).' 01:00:00');
		SaleLib::deliverDueByAmap($eStructureAmap);
		$this->release();

		$this->assertEquals([0, TRUE], [$this->countShares(), $this->hasAmap()], 'la structure perd l\'espace où elle note un règlement attendu, ou reste dans la boutique');

		foreach($this->sales($eProducer, $eDistribution) as $eSale) {
			\payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($eSale['id']), new \Collection([new \payment\Payment([
				'method' => \payment\MethodLib::getById($this->methodCash()),
				'amountIncludingVat' => \selling\SaleLib::getById($eSale['id'])['priceIncludingVat'],
				'status' => \payment\Payment::PAID,
				'paidAt' => \Clock::date()
			])]));
		}

		$this->release();

		$this->assertFalse($this->hasAmap(), 'son dernier règlement noté, la structure garde l\'espace d\'une AMAP qu\'elle ne sert plus');

	}

	public function testTheSpaceStaysForAnotherAmap(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 1);
		$this->order($eDistribution);

		$eProducer = $this->producer($this->eContract);

		$this->connect(self::USER);
		$this->createProducer(new Producer([
			'producer' => $this->getStructure($this->structureFirst),
			'amap' => $this->getStructure($this->amapBlank),
			'user' => $this->getUser($this->userProducer)
		]), $this->getUser(self::USER));

		$this->retireByBureau($eProducer);

		$this->setClock(date('Y-m-d', strtotime($this->getDeliveryDate($eDistribution).' +1 day')).' 01:00:00');
		$this->release();

		$this->assertEquals([0, TRUE], [$this->countShares(), $this->hasAmap()], 'la structure perd l\'espace AMAP où une autre AMAP la compte, ou reste dans la boutique de la première');

	}

	public function testThePanelsSayTheProductsAreWithdrawn(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eProducer = $this->producer($this->eContract);

		$says = fn(array $panels): array => [
			str_contains($panels[0], 'Ses produits ne seront plus en vente dans la boutique.'),
			str_contains($panels[1], 'Vos produits ne seront plus en vente dans la boutique.')
		];

		$this->enableShop($this->getStructure($this->amap));

		// La publication de son contrat a mis son catalogue en vente dans la boutique
		$this->assertEquals([1, [TRUE, TRUE]], [$this->countRanges(), $says($this->panels($eProducer))], 'les panneaux ne disent pas que ses produits quittent la boutique');

		foreach(\shop\RangeLib::getByShop($this->shop($this->getStructure($this->amap)))[$this->structureFirst] as $eRange) {
			\shop\RangeLib::dissociate($eRange, TRUE);
		}

		$this->assertEquals([0, [FALSE, FALSE]], [$this->countRanges(), $says($this->panels($eProducer))], 'les panneaux retirent de la vente un producteur qui n\'y a rien');

	}

	public function testThePanelsOfAnAmapWithoutShopAreSilent(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		[$archive, $leave] = $this->panels($this->producer($this->eContract));

		$this->assertEquals([1, FALSE, FALSE], [$this->countRanges(), str_contains($archive, 'en vente'), str_contains($leave, 'en vente')], 'les panneaux parlent d\'une boutique que l\'AMAP n\'a pas ouverte');

	}

	/** La passe de l'heure, bornée à l'AMAP du décor : elle lit sinon toutes celles de la base de dev. */
	private function release(): void {

		$this->forgetSeed();
		\shop\ShareLib::clearCache($this->shop($this->getStructure($this->amap)));

		ProducerLib::releaseArchived(new ProducerModel()->whereAmap($this->amap));

		$this->forgetSeed();

	}

	/** Le dernier catalogue du producteur, que la publication de son contrat a mis en vente. */
	private function lastCatalog(): \catalog\Catalog {

		return \catalog\Catalog::model()
			->select(['id'])
			->whereStructure($this->structureFirst)
			->sort(['id' => SORT_DESC])
			->get();

	}

	/**
	 * Le catalogue qu'un producteur sorti avait associé de nouveau à la boutique, et que cette date reprend. Posé
	 * sans la page, qui le refuse désormais : ceux d'avant ce refus restent à retirer.
	 */
	private function sellAgain(Distribution $eDistribution): void {

		$eShop = $this->shop($this->getStructure($this->amap));
		$eCatalog = $this->lastCatalog();

		\shop\RangeLib::create(new \shop\Range([
			'shop' => $eShop,
			'structure' => $this->getStructure($this->structureFirst),
			'catalog' => $eCatalog,
			'status' => \shop\Range::AUTO,
			'cDate' => new \Collection()
		]));

		\shop\DateLib::updateCatalog($this->shopDate($eDistribution), $eCatalog, TRUE);

	}

	/** Le producteur associe son catalogue à la boutique : ce que répond la page. */
	private function associate(): array {

		$this->connect($this->userProducer);

		return $this->executePage('shop/range:doCreate', [
			'shop' => $this->shop($this->getStructure($this->amap))['id'],
			'structure' => $this->structureFirst,
			'catalog' => $this->lastCatalog()['id'],
			'status' => \shop\Range::AUTO
		]);

	}

	/**
	 * Ce que les écrans de la boutique proposent au producteur : le nombre de liens pour associer un catalogue dans
	 * l'onglet des producteurs, puis dans celui des livraisons, ouvert sur les producteurs de celle-ci ; et si l'accueil
	 * de la boutique se lit.
	 *
	 * @return array{0: int, 1: int, 2: bool}
	 */
	private function associates(Distribution $eDistribution): array {

		$this->connect($this->userProducer);
		$this->forgetSeed();

		$eShop = $this->shop($this->getStructure($this->amap));
		\shop\ShareLib::clearCache($eShop);

		$path = 'ferme/'.$this->structureFirst.'/boutique/'.$eShop['id'];

		$members = $this->renderRoute($path.'?tab=members');
		$dates = $this->renderRoute($path.'?tab=dates&date='.$this->shopDate($eDistribution)['id'].'&panel='.\shop\Date::PANEL_STRUCTURES);

		$this->assertTrue(str_contains($members, 'data-share-id='), 'décor : l\'onglet des producteurs ne se lit pas');

		$panel = \Dom\HTMLDocument::createFromString($dates, LIBXML_NOERROR)->querySelector('.util-deck-fold.is-selected[data-panel="'.\shop\Date::PANEL_STRUCTURES.'"]');

		$this->assertTrue(str_contains($panel?->textContent ?? '', $this->getStructure($this->structureFirst)['name']), 'décor : les producteurs de la livraison ne se lisent pas');

		return [
			substr_count($members, '/shop/range:create'),
			substr_count($dates, '/shop/range:create'),
			str_contains($dates, 'Bienvenue sur cette boutique collective')
		];

	}

	private function createShop(\structure\Structure $eStructure, bool $shared): \shop\Shop {

		$this->connect($this->userProducer);

		$eShop = new \shop\Shop([
			'name' => 'Boutique '.uniqid(),
			'fqn' => 'test-producteur-sorti-'.uniqid(),
			'structure' => $eStructure,
			'type' => \shop\Shop::PRIVATE,
			'shared' => $shared,
			'hasPoint' => FALSE
		]);

		// Sans build() : il jugerait l'adresse et le paiement que règle le gérant, la scène ne lit que la liste
		$this->inStructure($eStructure, fn() => \shop\ShopLib::create($eShop));

		return $eShop;

	}

	/** Si la boutique propose au producteur de saisir une vente à cette date. */
	private function offersEntry(Distribution $eDistribution): bool {

		$this->connect($this->userProducer);
		$this->forgetSeed();

		$eShop = $this->shop($this->getStructure($this->amap));
		\shop\ShareLib::clearCache($eShop);

		$date = $this->renderRoute('ferme/'.$this->structureFirst.'/boutique/'.$eShop['id'].'?tab=dates&date='.$this->shopDate($eDistribution)['id']);

		return str_contains($date, '/selling/sale:createCollection?');

	}

	private function retireByBureau(Producer $eProducer, array $leave = []): void {

		$this->connect(self::USER);

		$action = $this->executePageAction('amap/producer:doArchive', ['id' => $eProducer['id'], 'origin' => 'producer', 'leave' => $leave]);

		$this->assertEquals([\RedirectAction::class, Producer::ARCHIVED], [$action === NULL ? NULL : get_class($action), Producer::model()->whereId($eProducer)->getValue('status')], 'le retrait est refusé');

	}

	/**
	 * Le texte des panneaux de retrait et de départ, et le nombre de dates que chacun dit perdues.
	 *
	 * @return array{0: string, 1: string, 2: array{0: int, 1: int}}
	 */
	private function panels(Producer $eProducer): array {

		$this->connect(self::USER);

		$data = $this->viewData('amap/producer:archive', ['id' => $eProducer['id']]);
		$archive = $this->textOf(new ProducerUi()->archive($data->e, $data->eMember, $data->referents, $data->holds, $data->holdsFrom)->body);

		$this->connect($this->userProducer);

		$dataLeave = $this->viewData('amap/producer:leave', ['id' => $eProducer['id']]);
		$leave = $this->textOf(HeaderUi::leave($dataLeave->e['producer'], $dataLeave->e, $dataLeave->eMember, $dataLeave->referents, $dataLeave->holds, $dataLeave->holdsFrom, $dataLeave->subscriptions, $dataLeave->notifies, $dataLeave->cContractSubscribable, $dataLeave->returnable)->body);

		return [$archive, $leave, [$data->holds, $dataLeave->holds]];

	}

	/**
	 * Les dates à venir que le producteur livre encore, et si l'AMAP reste dans son espace.
	 *
	 * @return array{0: list<int>, 1: bool}
	 */
	private function datesHeld(Producer $eProducer): array {

		$ids = DistributionHolder::model()
			->join(Producer::model(), 'm1.producer = m2.id AND '.DistributionHolderLib::getDeliveringSql('m2', 'm1.distribution'))
			->where('m1.producer', $eProducer)
			->where('m1.status', DistributionHolder::ACTIVE)
			->sort('m1.distribution')
			->getColumn('distribution')
			->getIds();

		return [$ids, ProducerLib::getByProducer($this->getStructure($this->structureFirst))->offsetExists($eProducer['id'])];

	}

	private function isOnSheet(Distribution $eDistribution, Producer $eProducer): bool {
		return SheetLib::getProducers($this->getStructure($this->amap), $eDistribution)->offsetExists($eProducer['id']);
	}

	private function bureauList(): \stdClass {

		$this->connect(self::USER);

		return $this->viewData('ferme/'.$this->amap.'/producteurs');

	}

	/** Les producteurs de la liste « En activité » du bureau, et le compte des anciens. */
	private function listed(): array {

		$data = $this->bureauList();

		return [$data->cProducer->getIds(), $data->counts[Producer::ARCHIVED]];

	}

	private function ordersDue(Producer $eProducer): array {

		ProducerLib::fillOrdersDue(new \Collection([$eProducer]));

		return [$eProducer['ordersDue'], $eProducer['ordersUntil']];

	}

	/** Ce que dit le panneau de fermeture de l'AMAP, au bureau. */
	private function closePanel(): string {
		return $this->textOf(new \structure\StructureAmapUi()->breakClose($this->viewData('structure/structure:breakClose', ['id' => $this->amap])->e)->body);
	}

	/** Le bureau ferme l'AMAP : ce que répond la page. */
	private function close(): array {
		return $this->executePage('structure/structure:doClose', ['id' => $this->amap]);
	}

	/** Si la boutique propose, à cette date, un catalogue de cette structure. */
	private function sells(int $structure, Distribution $eDistribution): bool {

		return \catalog\Catalog::model()
			->whereId('IN', $this->shopDate($eDistribution)['catalogs'])
			->whereStructure($structure)
			->exists();

	}

	private function countRanges(): int {

		return \shop\Range::model()
			->whereShop($this->shop($this->getStructure($this->amap)))
			->whereStructure($this->structureFirst)
			->count();

	}

	private function countShares(): int {

		return \shop\Share::model()
			->whereShop($this->shop($this->getStructure($this->amap)))
			->whereStructure($this->structureFirst)
			->count();

	}

	private function hasAmap(): bool {
		return \structure\Feature::model()->select('hasAmap')->whereStructure($this->structureFirst)->getValue('hasAmap');
	}

}
?>
