<?php
namespace amap;

/**
 * Qui l'annulation d'une date prévient, chez le bureau qui annule la distribution comme chez le
 * producteur qui annule sa livraison : chaque adhérent dont elle déduit un panier ou fait suivre un
 * panier reporté, sorti de l'AMAP compris, et personne d'autre. Les deux gestes lisent la même règle
 * (`DistributionLib::fillNotified()`).
 *
 * Ce qui s'y prouve, sur une date où Camille est absente avec son panier reporté à la date suivante,
 * Inès tient le sien et Malo, sorti de l'AMAP, garde son panier engagé :
 * 1. les panneaux du bureau, d'une date comme d'une sélection, et celui du producteur nomment les
 *    mêmes prévenus, Inès et Malo : le panier que Camille a déplacé reste dû et servi à la date
 *    suivante, l'annulation de la date quittée ne la concerne pas (`SubscriptionDistribution::isMoved()`) ;
 * 2. le panneau du producteur dit le même nombre d'adhérents dans son sous-titre, dans les rangs du
 *    tableau des déductions et parmi les prévenus ;
 * 3. l'annulation du bureau, prévenue, écrit à Inès et à Malo, pas à Camille ;
 * 4. l'annulation du producteur écrit de même ;
 * 5. le déplacement de la date prévient aussi Malo, dont le panier change de jour ;
 * 6. le sous-titre comptait 18 adhérents quand le pied en prévenait 20 : celui dont le seul panier du
 *    jour passe à la date suivante y entre, au bureau comme chez le producteur ;
 * 7. le sous-titre du bureau prend la forme de celui du producteur, le seul contrat de la date ne se
 *    répète pas sur ses rangs, et les deux comptent un adhérent quand son seul panier suit.
 *
 * `SendLib::send()` n'écrit aucune ligne pour une adresse hors de `MailSetting::$devSendOnly`, vidé
 * le temps de chaque méthode : ce qui s'observe est ce que l'annulation a remis, qu'elle laisse sur
 * la date ou sur la livraison (`mailsNotified`).
 *
 * Décor : `SubscriptionFixtureTest`, une saison de huit semaines réglée par la cagnotte, sur un contrat
 * qui reporte les absences.
 *
 * Lancement : dev/test package=amap file=DistributionCancelNotified
 */
class DistributionCancelNotifiedTest extends SubscriptionFixtureTest {

	private array $devSendOnly = [];

	private \structure\Structure $sceneAmap;
	private \product\Product $sceneProduct;
	private \shop\Point $scenePoint;

	public function setUp(): void {

		parent::setUp();

		$this->devSendOnly = \mail\MailSetting::$devSendOnly;
		\mail\MailSetting::$devSendOnly = [];

	}

	public function tearDown(): void {

		\mail\MailSetting::$devSendOnly = $this->devSendOnly;

		parent::tearDown();

	}

	public function testThePanelsNotifyTheCustomersWhoseBasketIsDeducted(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eDistribution, $subscriptions] = $this->absenceScene();
		$subscriptionsServed = array_diff_key($subscriptions, ['Camille' => TRUE]);

		$data = $this->panelData($eDistribution);

		$this->assertEquals(
			$this->linesOf($subscriptionsServed, $eDistribution),
			$this->sorted($data->cSubscriptionDistributionDeducted->getIds()),
			'le bureau ne déduit pas les deux paniers de la date, ou déduit celui que Camille a déplacé'
		);

		$expected = $this->customersOf($subscriptions, ['Ines', 'Malo']);

		$this->assertEquals($expected, $this->sorted($data->e['cCustomerNotified']->getIds()), 'le bureau ne prévient pas chaque adhérent dont le panier est déduit, Malo compris');
		$this->assertEquals([[$eContract['name']], FALSE, 2], [$data->e['contracts'], $data->e['withContract'], $data->e['customers']], 'le panneau du bureau ne porte pas au sous-titre le seul contrat de la date et les adhérents des rangs, ou le répète sur chaque rang');

		[$cCustomerNotified] = DistributionLib::getNotifiedByDistributions(DistributionLib::getByIds([$eDistribution['id']]));

		$this->assertEquals($expected, $this->sorted($cCustomerNotified->getIds()), 'la sélection du bureau ne prévient pas chaque adhérent dont le panier est déduit, Malo compris');

		$eDistributionMoved = DistributionLib::getByIds([$eDistribution['id']])->first();
		DistributionLib::fillNotifiedMoved(new \Collection([$eDistributionMoved]));

		$this->assertTrue($eDistributionMoved['cCustomerNotified']->offsetExists($subscriptions['Malo']['customer']['id']), 'le déplacement ne prévient pas Malo, sorti de l\'AMAP, dont le panier change de jour');

		$eDistributionHolder = $this->producerPanelData($eContract, $eDistribution);

		$this->assertEquals(
			$this->linesOf($subscriptionsServed, $eDistribution),
			$this->sorted($eDistributionHolder['cSubscriptionDistributionDeducted']->getIds()),
			'le producteur ne déduit pas les deux paniers de la date, ou déduit celui que Camille a déplacé'
		);

		$this->assertEquals($expected, $this->sorted($eDistributionHolder['cCustomerNotified']->getIds()), 'le producteur ne prévient pas chaque adhérent dont le panier est déduit, Malo compris');

		$customersDeducted = [];

		foreach($eDistributionHolder['cSubscriptionDistributionDeducted'] as $eSubscriptionDistribution) {
			$customersDeducted[$eSubscriptionDistribution['subscription']['customer']['id']] = TRUE;
		}

		$this->assertEquals(
			[2, 2, 2],
			[$eDistributionHolder['customers'], count($customersDeducted), $eDistributionHolder['cCustomerNotified']->count() + $eDistributionHolder['cCustomerUnreachable']->count()],
			'le sous-titre du producteur, les rangs du tableau des déductions et les prévenus ne disent pas le même nombre d\'adhérents'
		);

	}

	public function testTheBureauCancelWritesToTheCustomersWhoseBasketIsDeducted(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eDistribution, $subscriptions] = $this->absenceScene();

		$c = $this->cancelNotified($eDistribution);

		$mails = $this->mails($c->first()['mailsNotified']);

		$this->assertFalse(isset($mails['zztest.camille@example.org']), 'l\'annulation du bureau écrit à Camille, dont le panier déplacé reste servi à la date suivante');
		$this->assertTrue(isset($mails['zztest.ines@example.org']), 'l\'annulation du bureau n\'écrit pas à Inès');
		$this->assertTrue(isset($mails['zztest.malo@example.org']), 'l\'annulation du bureau n\'écrit pas à Malo, sorti de l\'AMAP, dont le panier est déduit');

		$this->assertEquals(SubscriptionDistribution::ABSENT, $this->lineOf($subscriptions['Camille'], $eDistribution)['status'], 'témoin : l\'absence de Camille n\'est plus une absence');

	}

	public function testTheProducerCancelWritesToTheCustomersWhoseBasketIsDeducted(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eDistribution] = $this->absenceScene();

		$eDistributionHolder = $this->producerPanelData($eContract, $eDistribution);

		DistributionHolderLib::cancelDelivery($eDistributionHolder, ['message' => '']);

		$mails = $this->mails($eDistributionHolder['mailsNotified']);

		$this->assertFalse(isset($mails['zztest.camille@example.org']), 'l\'annulation du producteur écrit à Camille, dont le panier déplacé reste servi à la date suivante');
		$this->assertTrue(isset($mails['zztest.ines@example.org']), 'l\'annulation du producteur n\'écrit pas à Inès');
		$this->assertTrue(isset($mails['zztest.malo@example.org']), 'l\'annulation du producteur n\'écrit pas à Malo, sorti de l\'AMAP, dont le panier est déduit');
		$this->assertTrue(isset($mails[$this->sceneAmap['legalEmail']]), 'témoin : l\'annulation du producteur n\'écrit plus au bureau');

	}

	/**
	 * Les reports de livraison, du producteur et du bureau, retirés le 2026-11-22, ont pu porter un
	 * panier sur une date que la souscription ne retient pas (`SubscriptionDistribution::acceptHost()`
	 * l'interdit à l'absence). Le décor repose cet état : le panier de Noé de la date précédente porté
	 * sur la date annulée, où il n'a pas de ligne.
	 */
	public function testTheSubtitleCountsTheCustomersOfBothTables(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eDistribution, $subscriptions, $cDistribution] = $this->absenceScene();

		$this->connect(self::USER);

		$eCustomer = $this->customer($this->sceneAmap, 'Noe', email: 'zztest.noe@example.org');
		$eSubscription = $this->engage($this->sceneAmap, $eContract, $eCustomer, $this->sceneProduct, $this->scenePoint, $cDistribution);

		$eDistributionOrigin = $this->nth($cDistribution, 2);
		$eSubscriptionDistributionCarried = $this->lineOf($eSubscription, $eDistributionOrigin);

		// Sans `SubscriptionDistributionLib`, qui ne pose plus un tel report : le décor veut l'état que les
		// gestes retirés ont laissé, une ligne servie ailleurs que sur sa date, et pas de ligne à la date d'accueil.
		SubscriptionDistribution::model()->update($eSubscriptionDistributionCarried, ['postponedTo' => $eDistribution]);
		SubscriptionDistribution::model()->delete($this->lineOf($eSubscription, $eDistribution));

		$eDistributionHolder = $this->producerPanelData($eContract, $eDistribution);

		$this->assertTrue($eDistributionHolder['cSubscriptionDistributionFollowing']->offsetExists($eSubscriptionDistributionCarried['id']), 'témoin : le panier de Noé ne suit pas à la date suivante');

		$customersDeducted = [];

		foreach($eDistributionHolder['cSubscriptionDistributionDeducted'] as $eSubscriptionDistribution) {
			$customersDeducted[$eSubscriptionDistribution['subscription']['customer']['id']] = TRUE;
		}

		$this->assertFalse(isset($customersDeducted[$eCustomer['id']]), 'témoin : le tableau des déductions porte un rang pour Noé, dont rien n\'est déduit');
		$this->assertEquals([3, 2], [$eDistributionHolder['customers'], count($customersDeducted)], 'le sous-titre du producteur ne compte pas Noé, dont le seul panier du jour passe à la date suivante');
		$this->assertTrue($eDistributionHolder['cCustomerNotified']->offsetExists($eCustomer['id']), 'Noé, dont le panier suit, n\'est pas prévenu');

		$data = $this->panelData($eDistribution);

		$this->assertEquals(
			[3, 3],
			[$data->e['customers'], $data->e['cCustomerNotified']->count() + $data->e['cCustomerUnreachable']->count()],
			'le bureau ne compte pas en tête les adhérents qu\'il prévient'
		);

	}

	/**
	 * Le panier de Noé, seul de la date, est reporté sur elle et suit à la date suivante : aucun rang
	 * n'est déduit. Au bureau comme chez le producteur, le panneau garde le contrat et compte Noé.
	 * Le décor repose l'état que les reports retirés ont laissé, comme
	 * `testTheSubtitleCountsTheCustomersOfBothTables()`. Une livraison refusée sur la date
	 * n'efface pas le contrat du panier qui suit, au bureau.
	 */
	public function testABasketThatFollowsIsCounted(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(weeks: 8, privatePrice: 12.5);

		$eDistribution = $this->nth($cDistribution, 3);

		$eCustomer = $this->customer($eStructureAmap, 'Noe', email: 'zztest.noe@example.org');
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		// Sans `SubscriptionDistributionLib`, qui ne pose plus un tel report : le décor veut l'état que les
		// gestes retirés ont laissé, une ligne servie ailleurs que sur sa date, et pas de ligne à la date d'accueil.
		SubscriptionDistribution::model()->update($this->lineOf($eSubscription, $this->nth($cDistribution, 2)), ['postponedTo' => $eDistribution]);
		SubscriptionDistribution::model()->delete($this->lineOf($eSubscription, $eDistribution));

		$eContract = ContractLib::getById($eContract['id'], Contract::getSelection());

		$data = $this->panelData($eDistribution);

		$this->assertEquals([0, 1], [$data->cSubscriptionDistributionDeducted->count(), $data->cSubscriptionDistributionFollowing->count()], 'témoin : le bureau déduit un panier, ou le panier de Noé ne suit pas');

		$this->assertEquals([[$eContract['name']], 1], [$data->e['contracts'], $data->e['customers']], 'le bureau ne compte pas l\'adhérent dont le seul panier suit, ou perd le contrat de la date');

		$eDistributionHolder = $this->producerPanelData($eContract, $eDistribution);

		$this->assertEquals([0, 1], [$eDistributionHolder['cSubscriptionDistributionDeducted']->count(), $eDistributionHolder['cSubscriptionDistributionFollowing']->count()], 'témoin : le producteur déduit un panier, ou le panier de Noé ne suit pas');

		$this->assertEquals([[$eContract['name']], 1], [$eDistributionHolder['contracts'], $eDistributionHolder['customers']], 'le producteur ne compte pas l\'adhérent dont le seul panier suit, ou perd le contrat de la date');

		// Sans `DistributionHolderLib` : le décor veut une livraison refusée sur la date qui accueille le
		// panier de Noé, l'état d'une AMAP où le producteur a refusé la date après le report.
		DistributionHolder::model()
			->whereDistribution($eDistribution)
			->update(['status' => DistributionHolder::REFUSED]);

		$data = $this->panelData($eDistribution);

		$this->assertEquals(1, $data->cSubscriptionDistributionFollowing->count(), 'témoin : le panier de Noé ne suit plus quand la livraison de la date est refusée');
		$this->assertEquals([[$eContract['name']], FALSE], [$data->e['contracts'], $data->e['withContract']], 'le panneau du bureau dit qu\'aucun adhérent n\'est engagé, ou répète le contrat, au-dessus d\'un panier qui suit à une autre date');

	}

	/**
	 * L'absence de Camille est reportée au 5e jeudi, où le producteur ne livre plus. L'annulation du 5e
	 * par le bureau fait suivre ce panier, que la livraison de la date ne porte pas : le bureau prévient
	 * Camille et lui écrit, et ne prévient ni Inès ni Malo, dont les paniers du 5e sont sortis du contrat
	 * avec la livraison. Les prévenus sont les adhérents des paniers que le panneau déduit ou fait suivre.
	 */
	public function testTheBureauCancelWritesToTheCustomersWhoseDeliveryIsOff(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, , $subscriptions, $cDistribution] = $this->absenceScene();

		$eDistributionHost = $this->nth($cDistribution, 4);

		// Sans `DistributionHolderLib::cancelDelivery()`, qui fait suivre le panier accueilli : le décor
		// veut le panier qu'une date d'origine rétablie remet sur une livraison annulée.
		DistributionHolder::model()
			->whereDistribution($eDistributionHost)
			->update(['status' => DistributionHolder::CANCELED]);

		$data = $this->panelData($eDistributionHost);

		$lineCamille = $this->lineOf($subscriptions['Camille'], $this->nth($cDistribution, 3))['id'];

		$this->assertEquals(
			[$lineCamille],
			$this->sorted([...$data->cSubscriptionDistributionDeducted->getIds(), ...$data->cSubscriptionDistributionFollowing->getIds()]),
			'témoin : le bureau ne déduit ni ne fait suivre le seul panier accueilli de Camille'
		);

		$this->assertEquals(
			$this->sorted([...$data->cSubscriptionDistributionDeducted->getIds(), ...$data->cSubscriptionDistributionFollowing->getIds()]),
			$this->sorted($data->e['cSubscriptionDistributionEngaged']->getIds()),
			'les paniers des prévenus ne sont pas ceux que le bureau déduit ou fait suivre'
		);

		$this->assertEquals($this->customersOf($subscriptions, ['Camille']), $this->sorted($data->e['cCustomerNotified']->getIds()), 'le bureau ne prévient pas Camille seule, dont le panier suit au-dessus d\'une livraison annulée');
		$this->assertEquals([$eContract['producer']['id']], $data->e['cProducerNotified']->getIds(), 'le bureau ne prévient pas le producteur du panier de Camille, dont la livraison de la date est annulée');

		$c = $this->cancelNotified($eDistributionHost);

		$mails = $this->mails($c->first()['mailsNotified']);

		$this->assertTrue(isset($mails['zztest.camille@example.org']), 'l\'annulation du bureau n\'écrit pas à Camille, dont le panier suit au-dessus d\'une livraison annulée');
		$this->assertFalse(isset($mails['zztest.ines@example.org']) or isset($mails['zztest.malo@example.org']), 'l\'annulation du bureau écrit à Inès ou à Malo, dont elle ne prend aucun panier');

	}

	/**
	 * Camille, Inès et Malo souscrivent un contrat qui reporte les absences. Camille manque le 4e jeudi,
	 * reporté au 5e, et Malo sort de l'AMAP en gardant son panier engagé : la date est le 4e jeudi.
	 *
	 * @return array{Contract, Distribution, array<string, Subscription>, \Collection}
	 */
	private function absenceScene(): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(weeks: 8, privatePrice: 12.5);

		// Sans `build()`, qui ne vérifierait ici que l'appartenance de la valeur à son enum : le décor
		// veut un état du contrat, pas le formulaire des réglages, comme `DistributionCancelDeductedTest`.
		$eContract['paymentMode'] = Contract::WALLET;
		$eContract['paymentDates'] = array_map(fn(int $days) => $this->day($days), [10, 40]);
		ContractLib::update($eContract, ['paymentMode', 'paymentDates']);

		$this->tune($eContract, ['absence' => Contract::POSTPONE]);

		$subscriptions = [];

		foreach(['Camille', 'Ines', 'Malo'] as $firstName) {
			$eCustomer = $this->customer($eStructureAmap, $firstName, email: 'zztest.'.strtolower($firstName).'@example.org');
			$subscriptions[$firstName] = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);
		}

		$eDistribution = $this->nth($cDistribution, 3);
		$eDistributionHost = $this->nth($cDistribution, 4);

		$this->connect($this->userProducer);

		SubscriptionDistributionLib::absent($this->fullLineOf($subscriptions['Camille'], $eDistribution), ['postponedTo' => (string)$eDistributionHost['id']]);

		$this->assertTrue($this->lineOf($subscriptions['Camille'], $eDistribution)['postponedTo']->is($eDistributionHost), 'témoin : l\'absence de Camille n\'est pas reportée');

		// Sans `CustomerLib`, qui retire un adhérent avec ses souscriptions : le décor veut un adhérent
		// sorti de l'AMAP qui garde son panier engagé, comme `DistributionCancelNotifyTest`.
		\selling\Customer::model()->update($subscriptions['Malo']['customer'], ['status' => \selling\Customer::INACTIVE]);

		$this->sceneAmap = $eStructureAmap;
		$this->sceneProduct = $eProduct;
		$this->scenePoint = $ePoint;

		return [ContractLib::getById($eContract['id'], Contract::getSelection()), $eDistribution, $subscriptions, $cDistribution];

	}

	/** Les adhérents de ces souscriptions, par prénom, rangés par identifiant. */
	private function customersOf(array $subscriptions, array $firstNames): array {
		return $this->sorted(array_map(fn(string $firstName) => $subscriptions[$firstName]['customer']['id'], $firstNames));
	}

	/** Les lignes de ces souscriptions à la date, rangées par identifiant. */
	private function linesOf(array $subscriptions, Distribution $eDistribution): array {
		return $this->sorted(array_map(fn(Subscription $eSubscription) => $this->lineOf($eSubscription, $eDistribution)['id'], array_values($subscriptions)));
	}

	private function sorted(array $ids): array {

		$ids = array_values($ids);
		sort($ids);

		return $ids;

	}

	/** Le texte de chaque e-mail remis à `SendLib`, par adresse. */
	private function mails(array $mailsNotified): array {

		$mails = [];

		foreach($mailsNotified as [$to, [, $text]]) {
			$mails[$to] = $text;
		}

		return $mails;

	}

	/** Ce que le panneau d'annulation du bureau lit, par sa page. */
	private function panelData(Distribution $eDistribution): \stdClass {

		$this->connect(self::USER);

		$action = $this->executePageAction('amap/distribution:cancel', ['id' => $eDistribution['id']], 'GET');

		if(($action instanceof \ViewAction) === FALSE) {
			throw new \Exception('le panneau ne s\'ouvre pas ('.($action === NULL ? 'aucune action' : get_class($action)).')');
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

	}

	/** Ce que le panneau d'annulation du producteur lit, par sa page. */
	private function producerPanelData(Contract $eContract, Distribution $eDistribution): DistributionHolder {

		$this->connect($this->userProducer);

		$eProducer = $this->producer($eContract);

		$action = $this->executePageAction('amap/index:cancelDelivery', ['id' => $eProducer['producer']['id'], 'producer' => $eProducer['id'], 'distribution' => $eDistribution['id']], 'GET');

		if(($action instanceof \ViewAction) === FALSE) {
			throw new \Exception('le panneau ne s\'ouvre pas ('.($action === NULL ? 'aucune action' : get_class($action)).')');
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->eDistributionHolder;

	}

	/** L'annulation prévenue par le Lib, dans l'ordre de la page : la date porte ce qui a été remis à `SendLib`. */
	private function cancelNotified(Distribution $eDistribution): \Collection {

		$this->connect(self::USER);

		$c = DistributionLib::getByIds([$eDistribution['id']]);

		DistributionLib::prepareCancelCollection($c);

		DistributionLib::cancelCollection($c, TRUE);

		return $c;

	}

	private function lineOf(Subscription $eSubscription, Distribution $eDistribution): SubscriptionDistribution {

		return SubscriptionDistribution::model()
			->select(['id', 'status', 'postponedTo'])
			->whereSubscription($eSubscription)
			->whereDistribution($eDistribution)
			->get();

	}

	/** La ligne avec tout ce que la pose d'une absence lit. */
	private function fullLineOf(Subscription $eSubscription, Distribution $eDistribution): SubscriptionDistribution {

		return SubscriptionDistribution::model()
			->select(SubscriptionDistribution::getSelection())
			->whereSubscription($eSubscription)
			->whereDistribution($eDistribution)
			->get();

	}

}
?>
