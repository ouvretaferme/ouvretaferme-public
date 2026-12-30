<?php
namespace amap;

/**
 * Qui retire le panier d'une souscription partagée avec un second adhérent (G9-32 T3).
 *
 * Ce qui s'y prouve :
 * 1. la feuille du jeudi nomme qui retire : le titulaire le premier jeudi du partage, puis l'un après
 *    l'autre, et le titulaire sous son second adhérent, nom des règlements, absents compris ; une livraison annulée
 *    reste un jeudi du contrat et ne décale pas l'alternance (H6) ;
 * 2. « l'un ou l'autre » nomme les deux ;
 * 3. la carte de distribution de chacun ne montre que ses jeudis, et celle du second adhérent dit
 *    de qui est la souscription ;
 * 4. le second adhérent ne pose une absence que sur ses jeudis, et aucun des deux n'ouvre « Poser
 *    une absence » quand il ne lui en reste aucun ;
 * 5. le premier jeudi partagé se pose toujours : le premier jeudi d'une souscription partagée dès sa
 *    création, et le jour de la désignation quand il ne reste aucun jeudi ;
 * 6. un changement de formule garde le mode de retrait, et chaque jeudi revient à celui à qui il
 *    revenait ;
 * 7. une fois la souscription signée, les tours ne bougent plus : ni une date que le producteur ajoute
 *    ou accepte ensuite, ni une date qu'il retire, ni une date que son contrat écarte, ni un jour
 *    déplacé ne change qui retire les autres paniers, changement de formule compris ;
 * 8. un second adhérent désigné après une date ajoutée ne la compte pas, et un autre second adhérent
 *    reprend l'alternance au titulaire ;
 * 9. une souscription signée et partagée d'un seul envoi garde ses tours, mode de retrait choisi plus
 *    tard compris ;
 * 10. un partage signé sans liste suit le calendrier de son contrat, et la fusion des deux fiches
 *    retire la liste avec le partage ;
 * 11. dans une commande par date, une date ajoutée puis commandée prend un tour à la suite des autres :
 *    deux dates ajoutées ne reviennent pas à la même personne, et une date d'avant le partage reste au
 *    titulaire sans prendre de tour ;
 * 12. chaque date de « Mes distributions » dit qui la retire quand chacun a la sienne : « vous » à celui des deux qui
 *    lit, le nom de l'autre sinon, et rien pour « l'un ou l'autre ».
 *
 * Décor : `SubscriptionFixtureTest`, la saison de huit jeudis. Agathe, titulaire, n'a pas de compte ;
 * Basile, son second adhérent, est relié au compte salarié du décor.
 *
 * Lancement : dev/test package=amap file=SubscriptionSecondPickup
 */
class SubscriptionSecondPickupTest extends SubscriptionFixtureTest {

	public function testTheSheetNamesWhoPicksUp(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $cDistribution, $eSubscription, $eCustomer, $eCustomerSecond] = $this->sharedScene(Subscription::ALTERNATE);

		// La livraison du deuxième jeudi, annulée par le producteur. L'écriture est directe : `build()`
		// jugerait le mot aux adhérents et le report, que `DistributionHolderCancelTest` éprouve, et
		// seul le statut compte ici.
		DistributionHolder::model()
			->whereDistribution($this->nth($cDistribution, 1))
			->whereProducer($eContract['producer'])
			->update(['status' => DistributionHolder::CANCELED]);

		$this->connect(self::USER);

		$this->assertEquals([$eCustomer['id']], $this->pickup($eSubscription, $this->nth($cDistribution, 0)), 'le premier jeudi du partage ne revient pas au titulaire');
		$this->assertEquals([$eCustomer['id']], $this->pickup($eSubscription, $this->nth($cDistribution, 2)), 'la livraison annulée décale l\'alternance');
		$this->assertEquals([$eCustomerSecond['id']], $this->pickup($eSubscription, $this->nth($cDistribution, 3)), 'le second adhérent ne retire pas un jeudi sur deux');

		$this->assertTrue($this->holder($eSubscription, $this->nth($cDistribution, 3))->is($eCustomer), 'la feuille ne dit pas de qui est la souscription');

		// L'absence du second adhérent sur son jeudi, écrite directement : `build()` jugerait le report,
		// que `SubscriptionAbsenceTest` éprouve, et seul le statut compte ici.
		$eSubscriptionDistribution = $this->subscriptionLine($eSubscription, $this->nth($cDistribution, 3));
		$eSubscriptionDistribution['status'] = SubscriptionDistribution::ABSENT;

		SubscriptionDistribution::model()->select(['status'])->update($eSubscriptionDistribution);

		$cSubscriptionDistributionAbsent = $this->sheetData($this->nth($cDistribution, 3))->cProducer->first()['cSubscriptionDistributionAbsent'];

		$this->assertTrue($cSubscriptionDistributionAbsent[$eSubscriptionDistribution['id']]['subscription']['eCustomerHolder']->is($eCustomer), 'la liste des absents ne dit pas de qui est la souscription');

	}

	public function testEitherNamesBoth(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $cDistribution, $eSubscription, $eCustomer, $eCustomerSecond] = $this->sharedScene(Subscription::EITHER);

		$this->connect(self::USER);

		$customers = [$eCustomer['id'], $eCustomerSecond['id']];
		sort($customers);

		$pickup = $this->pickup($eSubscription, $this->nth($cDistribution, 1));
		sort($pickup);

		$this->assertEquals($customers, $pickup, '« l\'un ou l\'autre » ne nomme pas les deux');

	}

	public function testEachCardShowsItsThursdays(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $cDistribution, , $eCustomer, $eCustomerSecond] = $this->sharedScene(Subscription::ALTERNATE);

		$dates = fn(int ...$positions) => array_map(fn(int $position) => $this->getDeliveryDate($this->nth($cDistribution, $position)), $positions);

		$this->assertEquals($dates(0, 2, 4, 6), $this->cardDates($eCustomer, $dates(0)[0]), 'la carte du titulaire ne montre pas ses seuls jeudis');
		$this->assertEquals($dates(1, 3, 5, 7), $this->cardDates($eCustomerSecond, $dates(1)[0]), 'la carte du second adhérent ne montre pas ses seuls jeudis');

	}

	/** Point 12. */
	public function testEachDateSaysWhoPicksItUp(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, , $eSubscription, $eCustomer, $eCustomerSecond] = $this->sharedScene(Subscription::ALTERNATE);

		$this->connect($this->userEmployee);

		$this->assertEquals(
			array_merge(...array_fill(0, 4, [$eCustomer->getName(), 'vous'])),
			$this->pickupsShown($eSubscription),
			'le second adhérent ne lit pas ses dates, ou pas celles de la titulaire'
		);

		$this->connect($this->userProducer);

		$this->assertEquals(
			array_merge(...array_fill(0, 4, [$eCustomer->getName(), $eCustomerSecond->getName()])),
			$this->pickupsShown($eSubscription),
			'qui n\'est aucun des deux ne lit pas leurs deux noms'
		);

	}

	/** Point 12, le témoin sans tour. */
	public function testNoDateSaysWhoPicksItUpForEither(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, , $eSubscription] = $this->sharedScene(Subscription::EITHER);

		$this->connect($this->userEmployee);

		$this->assertEquals([], $this->pickupsShown($eSubscription), '« l\'un ou l\'autre » nomme quelqu\'un à chaque date');

	}

	public function testTheSecondCardNamesTheHolder(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $cDistribution, , $eCustomer, $eCustomerSecond] = $this->sharedScene(Subscription::ALTERNATE);

		$this->assertEquals([$eCustomer['id']], $this->cardHolders($eCustomerSecond, $this->getDeliveryDate($this->nth($cDistribution, 1))), 'la carte du second adhérent ne dit pas de qui est la souscription');
		$this->assertEquals([NULL], $this->cardHolders($eCustomer, $this->getDeliveryDate($this->nth($cDistribution, 0))), 'la carte du titulaire dit que la souscription est la sienne');

	}

	public function testTheSecondPosesOnHisThursdaysOnly(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $cDistribution, $eSubscription] = $this->sharedScene(Subscription::ALTERNATE);

		$this->connect($this->userEmployee);

		$input = fn(int $position) => [
			'id' => $this->subscriptionLine($eSubscription, $this->nth($cDistribution, $position))['id'],
			'postponedTo' => $this->nth($cDistribution, 5)['id']
		];

		$this->assertEquals([\NotAllowedAction::class, 'canAbsent'], $this->executePage('amap/subscriptionDistribution:doAbsent', $input(2)), 'le second adhérent pose une absence le jeudi du titulaire');

		$action = $this->executePageAction('amap/subscriptionDistribution:doAbsent', $input(1));

		$this->assertTrue($action instanceof \ReloadAction, 'le second adhérent ne pose pas d\'absence son jeudi : '.($action === NULL ? 'aucune action' : get_class($action)));

	}

	public function testTheSecondWithoutThursdayLeftCannotOpenTheAbsence(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eCustomer = $this->customer($eStructureAmap, 'Agathe');
		$eCustomerSecond = $this->customer($eStructureAmap, 'Basile', $this->getUser($this->userEmployee));

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$dayAfter = fn(int $position) => new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, $position)))->modify('+1 day')->format('Y-m-d').' 10:00:00';

		// Désigné au lendemain du premier jeudi : le titulaire retire les jeudis 2, 4, 6 et 8, le
		// second les jeudis 3, 5 et 7.
		$this->setClock($dayAfter(0));

		$this->connect($this->userProducer);

		$this->assertEquals(
			[\ReloadAction::class, NULL],
			$this->executePage('amap/subscription:doUpdateSecond', ['id' => $eSubscription['id'], 'customerSecond' => $eCustomerSecond['id'], 'secondPickup' => Subscription::ALTERNATE]),
			'le producteur ne désigne pas le second adhérent'
		);

		$this->connect($this->userEmployee);

		$this->setClock($dayAfter(4));

		$this->assertTrue($this->executePageAction('amap/subscriptionDistribution:absentNew', ['id' => $eSubscription['id']], 'GET') instanceof \ViewAction, 'le second adhérent n\'ouvre pas « Poser une absence » quand son jeudi 7 reste');

		$this->setClock($dayAfter(6));

		$this->assertEquals([\NotAllowedAction::class, 'canAbsent'], $this->executePage('amap/subscriptionDistribution:absentNew', ['id' => $eSubscription['id']], 'GET'), 'le second adhérent ouvre « Poser une absence » sans jeudi à lui');

	}

	public function testTheHolderWithoutThursdayLeftCannotOpenTheAbsence(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eCustomer = $this->customer($eStructureAmap, 'Agathe', $this->getUser($this->userEmployee));
		$eCustomerSecond = $this->customer($eStructureAmap, 'Basile');

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		// Le partage court depuis le premier jeudi : la titulaire retire les jeudis 1, 3, 5 et 7, le
		// second les jeudis 2, 4, 6 et 8.
		$this->connect($this->userProducer);

		$this->assertEquals(
			[\ReloadAction::class, NULL],
			$this->executePage('amap/subscription:doUpdateSecond', ['id' => $eSubscription['id'], 'customerSecond' => $eCustomerSecond['id'], 'secondPickup' => Subscription::ALTERNATE]),
			'le producteur ne désigne pas le second adhérent'
		);

		$dayAfter = fn(int $position) => new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, $position)))->modify('+1 day')->format('Y-m-d').' 10:00:00';

		$this->connect($this->userEmployee);

		$this->setClock($dayAfter(4));

		$this->assertTrue($this->executePageAction('amap/subscriptionDistribution:absentNew', ['id' => $eSubscription['id']], 'GET') instanceof \ViewAction, 'la titulaire n\'ouvre pas « Poser une absence » quand son jeudi 7 reste');

		$this->setClock($dayAfter(6));

		$this->assertEquals([\NotAllowedAction::class, 'canAbsent'], $this->executePage('amap/subscriptionDistribution:absentNew', ['id' => $eSubscription['id']], 'GET'), 'la titulaire ouvre « Poser une absence » sans jeudi à elle');

	}

	public function testTheShareAlwaysHasItsFirstThursday(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eCustomer = $this->customer($eStructureAmap, 'Agathe');
		$eCustomerSecond = $this->customer($eStructureAmap, 'Basile');

		// Partagée dès sa création, sur les jeudis 3 à 8 : le partage commence à son premier jeudi.
		$eSubscription = $this->subscribe($eStructureAmap, $eContract, [
			'customerSecond' => $eCustomerSecond['id']
		] + $this->post($eContract, $eCustomer, $eProduct, $ePoint, $cDistribution->slice(2)->getIds()));

		$this->assertEquals($this->getDeliveryDate($this->nth($cDistribution, 2)), Subscription::model()->whereId($eSubscription)->getValue('secondFrom'), 'une souscription partagée dès sa création n\'a pas son premier jeudi partagé');

		// Désigné après le dernier jeudi, le second adhérent n'en a aucun : tous restent au titulaire.
		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Clémence'), $eProduct, $ePoint, $cDistribution);

		$designatedAt = new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 7)))->modify('+1 day')->format('Y-m-d');

		$this->setClock($designatedAt.' 10:00:00');

		$this->connect($this->userProducer);

		$this->assertEquals(
			[\ReloadAction::class, NULL],
			$this->executePage('amap/subscription:doUpdateSecond', ['id' => $eSubscription['id'], 'customerSecond' => $eCustomerSecond['id'], 'secondPickup' => Subscription::ALTERNATE]),
			'le producteur ne désigne pas le second adhérent après le dernier jeudi'
		);

		$this->assertEquals($designatedAt, Subscription::model()->whereId($eSubscription)->getValue('secondFrom'), 'le partage désigné après le dernier jeudi ne commence pas le jour de la désignation');

		$this->connect(self::USER);

		$this->assertEquals([$eSubscription['customer']['id']], $this->pickup(SubscriptionLib::getById($eSubscription['id']), $this->nth($cDistribution, 7)), 'le second adhérent désigné après le dernier jeudi en retire un');

	}

	public function testTheChangeOfFormulaKeepsTheAlternation(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eProductOther = $this->formula($eContract, 10.0);

		$eCustomer = $this->customer($eStructureAmap, 'Agathe', $this->getUser($this->userEmployee));
		$eCustomerSecond = $this->customer($eStructureAmap, 'Basile');

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->connect($this->userProducer);

		$this->assertEquals(
			[\ReloadAction::class, NULL],
			$this->executePage('amap/subscription:doUpdateSecond', ['id' => $eSubscription['id'], 'customerSecond' => $eCustomerSecond['id'], 'secondPickup' => Subscription::ALTERNATE]),
			'le producteur ne désigne pas le second adhérent'
		);

		// Au lendemain du premier jeudi, la nouvelle formule part du deuxième, qui revient à Basile.
		$this->setClock(new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 0)))->modify('+1 day')->format('Y-m-d').' 10:00:00');

		$this->connect($this->userEmployee);

		$this->assertEquals([\RedirectAction::class, NULL], $this->executePage('amap/subscriptionRequest:doCreate', ['subscription' => $eSubscription['id'], 'product' => $eProductOther['id']]), 'la demande de changement de formule est refusée');

		$this->connect($this->userProducer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionRequest:doAccept', ['id' => SubscriptionRequestLib::getWaitingBySubscription($eSubscription)['id']]), 'le producteur n\'accepte pas le changement de formule');

		$eSubscriptionNew = SubscriptionLib::getById(SubscriptionRequest::model()->whereSubscription($eSubscription)->getValue('subscriptionNew')['id']);
		SubscriptionDistributionLib::fillPickupDates(new \Collection([$eSubscriptionNew['id'] => $eSubscriptionNew]));

		$this->assertEquals(Subscription::ALTERNATE, $eSubscriptionNew['secondPickup'], 'le changement de formule remet « l\'un ou l\'autre »');

		$this->assertEquals(
			[[$eCustomerSecond['id']], [$eCustomer['id']]],
			[
				$eSubscriptionNew->getPickupCustomers($this->getDeliveryDate($this->nth($cDistribution, 1)))->getIds(),
				$eSubscriptionNew->getPickupCustomers($this->getDeliveryDate($this->nth($cDistribution, 2)))->getIds()
			],
			'l\'alternance repart du titulaire au changement de formule'
		);

	}

	public function testADateAddedAfterTheSignatureTurnsNobody(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $cDistribution, $eSubscription, $eCustomer, $eCustomerSecond] = $this->sharedScene(Subscription::ALTERNATE, [2]);

		$turns = [
			0 => $eCustomer['id'], 1 => $eCustomerSecond['id'], 3 => $eCustomer['id'], 4 => $eCustomerSecond['id'],
			5 => $eCustomer['id'], 6 => $eCustomerSecond['id'], 7 => $eCustomer['id']
		];

		$this->assertEquals($turns, $this->turns($eSubscription, $cDistribution, 2), 'les paniers ne reviennent pas à l\'un puis à l\'autre');

		$this->holdWithout($eContract, $cDistribution);

		$this->assertEquals($turns, $this->turns($eSubscription, $cDistribution, 2), 'la date ajoutée par le producteur change qui retire les paniers suivants');

		$this->connect(self::USER);

		$this->assertEquals([$eCustomer['id']], $this->pickup($eSubscription, $this->nth($cDistribution, 3)), 'la feuille du bureau nomme un autre adhérent après la date ajoutée');

		$dates = fn(int ...$ranks) => array_map(fn(int $rank) => $this->getDeliveryDate($this->nth($cDistribution, $rank)), $ranks);

		$this->assertEquals($dates(0, 3, 5, 7), $this->cardDates($eCustomer, $dates(0)[0]), 'la carte du titulaire change de jeudis après la date ajoutée');
		$this->assertEquals($dates(1, 4, 6), $this->cardDates($eCustomerSecond, $dates(1)[0]), 'la carte du second adhérent change de jeudis après la date ajoutée');

	}

	/** Proposée par le bureau avant la signature, acceptée après : la désignation est plus ancienne que la signature. */
	public function testADateAcceptedAfterTheSignatureTurnsNobody(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$this->holding($eContract, $this->nth($cDistribution, 2), DistributionHolder::PROPOSED);

		[$eSubscription, $eCustomer, $eCustomerSecond] = $this->share($eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution, Subscription::ALTERNATE, [2]);

		$this->holding($eContract, $this->nth($cDistribution, 2), DistributionHolder::ACTIVE);

		$this->assertEquals(
			[
				0 => $eCustomer['id'], 1 => $eCustomerSecond['id'], 3 => $eCustomer['id'], 4 => $eCustomerSecond['id'],
				5 => $eCustomer['id'], 6 => $eCustomerSecond['id'], 7 => $eCustomer['id']
			],
			$this->turns($eSubscription, $cDistribution, 2),
			'la date acceptée par le producteur change qui retire les paniers suivants'
		);

	}

	/** Le jeudi 3, qu'Agathe ne prend pas : le producteur peut le retirer, et son tour reste compté. */
	public function testADateWithdrawnAfterTheSignatureTurnsNobody(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		[$eSubscription, $eCustomer, $eCustomerSecond] = $this->share($eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution, Subscription::ALTERNATE, [2]);

		$turns = [
			0 => $eCustomer['id'], 1 => $eCustomerSecond['id'], 3 => $eCustomerSecond['id'], 4 => $eCustomer['id'],
			5 => $eCustomerSecond['id'], 6 => $eCustomer['id'], 7 => $eCustomerSecond['id']
		];

		$this->assertEquals($turns, $this->turns($eSubscription, $cDistribution, 2), 'le jeudi que la souscription ne prend pas ne compte pas dans l\'alternance');

		$this->holdWithout($eContract, $cDistribution, 2);

		$this->assertEquals(
			FALSE,
			DistributionHolder::model()->whereProducer($eContract['producer'])->whereDistribution($this->nth($cDistribution, 2))->exists(),
			'le producteur n\'a pas retiré la date'
		);

		$this->assertEquals($turns, $this->turns($eSubscription, $cDistribution, 2), 'la date retirée par le producteur change qui retire les paniers suivants');

		// La distribution supprimée ensuite par le collectif : la liste signée la nomme encore.
		DistributionLib::delete($this->nth($cDistribution, 2));

		$this->assertEquals($turns, $this->turns($eSubscription, $cDistribution, 2), 'la distribution supprimée change qui retire les paniers suivants');

	}

	public function testADateExcludedAfterTheSignatureKeepsItsTurn(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $cDistribution, $eSubscription, $eCustomer, $eCustomerSecond] = $this->sharedScene(Subscription::ALTERNATE);

		ContractExclusionLib::create(new ContractExclusion([
			'contract' => $eContract,
			'distribution' => $this->nth($cDistribution, 2)
		]));

		$this->assertEquals(
			[
				0 => $eCustomer['id'], 1 => $eCustomerSecond['id'], 3 => $eCustomerSecond['id'], 4 => $eCustomer['id'],
				5 => $eCustomerSecond['id'], 6 => $eCustomer['id'], 7 => $eCustomerSecond['id']
			],
			$this->turns($eSubscription, $cDistribution, 2),
			'la date que le contrat écarte change qui retire les paniers suivants'
		);

	}

	/** Le premier jeudi du partage avancé au mercredi, puis le deuxième repoussé après le troisième. */
	public function testADayMovedTurnsNobody(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $cDistribution, $eSubscription, $eCustomer, $eCustomerSecond] = $this->sharedScene(Subscription::ALTERNATE);

		$turns = [
			0 => $eCustomer['id'], 1 => $eCustomerSecond['id'], 2 => $eCustomer['id'], 3 => $eCustomerSecond['id'],
			4 => $eCustomer['id'], 5 => $eCustomerSecond['id'], 6 => $eCustomer['id'], 7 => $eCustomerSecond['id']
		];

		$this->redate($this->nth($cDistribution, 0), new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 0)))->modify('-1 day')->format('Y-m-d'));

		$this->assertEquals($turns, $this->turns($eSubscription, $cDistribution), 'le premier jeudi avancé d\'un jour change qui retire les paniers suivants');

		$this->redate($this->nth($cDistribution, 1), new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 2)))->modify('+1 day')->format('Y-m-d'));

		$this->assertEquals($turns, $this->turns($eSubscription, $cDistribution), 'un jeudi repoussé après le suivant échange les tours');

		$this->redate($this->nth($cDistribution, 1), new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 0)))->modify('-1 day')->format('Y-m-d'));

		$this->assertEquals($turns, $this->turns($eSubscription, $cDistribution), 'un jeudi avancé avant le début du partage revient au titulaire');

	}

	/** Partagée avant d'être signée : le brouillon suit le contrat, et l'alternance se fige à la signature. */
	public function testADraftFollowsTheContractUntilItsSignature(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$this->holdWithout($eContract, $cDistribution, 2, 5);

		$eCustomer = $this->customer($eStructureAmap, 'Agathe');
		$eCustomerSecond = $this->customer($eStructureAmap, 'Basile');

		$kept = $this->without($cDistribution, 2, 5)->getIds();

		$eSubscription = $this->subscribe($eStructureAmap, $eContract, $this->post($eContract, $eCustomer, $eProduct, $ePoint, $kept));

		$this->designate($eSubscription, $eCustomerSecond, Subscription::ALTERNATE);

		$this->holdWithout($eContract, $cDistribution, 5);

		$turns = [
			0 => $eCustomer['id'], 1 => $eCustomerSecond['id'], 3 => $eCustomerSecond['id'],
			4 => $eCustomer['id'], 6 => $eCustomerSecond['id'], 7 => $eCustomer['id']
		];

		$this->assertEquals($turns, $this->turns($eSubscription, $cDistribution, 2, 5), 'le brouillon ne suit pas une date que le contrat gagne avant la signature');

		SubscriptionLib::sign($eSubscription, $this->consent());

		$this->assertEquals($turns, $this->turns($eSubscription, $cDistribution, 2, 5), 'signer change les tours que le brouillon montrait');

		$this->holdWithout($eContract, $cDistribution);

		$this->assertEquals($turns, $this->turns($eSubscription, $cDistribution, 2, 5), 'la date ajoutée après la signature change qui retire les paniers suivants');

	}

	public function testTheChangeOfFormulaKeepsTheTurnsAfterADateAdded(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eProductOther = $this->formula($eContract, 10.0);

		$this->holdWithout($eContract, $cDistribution, 4);

		[$eSubscription, $eCustomer, $eCustomerSecond] = $this->share($eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution, Subscription::ALTERNATE, [4], userHolder: TRUE);

		$this->holdWithout($eContract, $cDistribution);

		$this->setClock(new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 0)))->modify('+1 day')->format('Y-m-d').' 10:00:00');

		$this->connect($this->userEmployee);

		$this->assertEquals([\RedirectAction::class, NULL], $this->executePage('amap/subscriptionRequest:doCreate', ['subscription' => $eSubscription['id'], 'product' => $eProductOther['id']]), 'l\'adhérente ne demande pas l\'autre formule');

		$this->connect($this->userProducer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionRequest:doAccept', ['id' => SubscriptionRequestLib::getWaitingBySubscription($eSubscription)['id']]), 'le producteur n\'accepte pas la demande');

		$eSubscriptionNew = SubscriptionLib::getById(SubscriptionRequest::model()->whereSubscription($eSubscription)->getValue('subscriptionNew')['id']);

		$this->assertEquals(
			[1 => $eCustomerSecond['id'], 2 => $eCustomer['id'], 3 => $eCustomerSecond['id'], 5 => $eCustomer['id'], 6 => $eCustomerSecond['id'], 7 => $eCustomer['id']],
			$this->turns($eSubscriptionNew, $cDistribution, 0, 4),
			'le changement de formule reprend la date ajoutée dans l\'alternance'
		);

		$this->connect($this->userEmployee);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscription:doSign', ['id' => $eSubscriptionNew['id']] + $this->consent()), 'l\'adhérente ne signe pas la nouvelle formule');

		$this->assertEquals(
			[1 => $eCustomerSecond['id'], 2 => $eCustomer['id'], 3 => $eCustomerSecond['id'], 5 => $eCustomer['id'], 6 => $eCustomerSecond['id'], 7 => $eCustomer['id']],
			$this->turns($eSubscriptionNew, $cDistribution, 0, 4),
			'la signature de la nouvelle formule reprend la date ajoutée dans l\'alternance'
		);

	}

	public function testASecondDesignatedAfterADateAddedDoesNotCountIt(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$this->holdWithout($eContract, $cDistribution, 2);

		$eCustomer = $this->customer($eStructureAmap, 'Agathe');
		$eCustomerSecond = $this->customer($eStructureAmap, 'Basile');

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution, $this->without($cDistribution, 2)->getIds());

		// La date s'ajoute une heure après la signature, l'heure à laquelle la désignation se compare.
		$this->setClock(new \DateTimeImmutable(\Clock::datetime())->modify('+1 hour')->format('Y-m-d H:i:s'));

		$this->holdWithout($eContract, $cDistribution);

		$this->designate($eSubscription, $eCustomerSecond, Subscription::ALTERNATE);

		$this->assertEquals(
			[
				0 => $eCustomer['id'], 1 => $eCustomerSecond['id'], 3 => $eCustomer['id'], 4 => $eCustomerSecond['id'],
				5 => $eCustomer['id'], 6 => $eCustomerSecond['id'], 7 => $eCustomer['id']
			],
			$this->turns($eSubscription, $cDistribution, 2),
			'la date ajoutée avant la désignation prend un tour, sans panier pour la souscription'
		);

		// Au lendemain du premier jeudi, un autre second adhérent : le deuxième redevient le premier du partage.
		$this->setClock(new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 0)))->modify('+1 day')->format('Y-m-d').' 10:00:00');

		$eCustomerOther = $this->customer($eStructureAmap, 'Clémence');

		$this->designate($eSubscription, $eCustomerOther, Subscription::ALTERNATE);

		$this->assertEquals(
			[1 => $eCustomer['id'], 3 => $eCustomerOther['id'], 4 => $eCustomer['id'], 5 => $eCustomerOther['id'], 6 => $eCustomer['id'], 7 => $eCustomerOther['id']],
			$this->turns($eSubscription, $cDistribution, 0, 2),
			'l\'alternance avec un autre second adhérent ne repart pas du titulaire'
		);

	}

	public function testASubscriptionSignedAndSharedAtOnceKeepsItsTurns(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$this->holdWithout($eContract, $cDistribution, 2);

		$eCustomer = $this->customer($eStructureAmap, 'Agathe');
		$eCustomerSecond = $this->customer($eStructureAmap, 'Basile');

		$this->connect($this->userProducer);

		$this->assertEquals(
			[\RedirectAction::class, NULL],
			$this->executePage('amap/subscription:doSignCreate', [
				'customerSecond' => $eCustomerSecond['id'],
				'origin' => 'contract'
			] + $this->post($eContract, $eCustomer, $eProduct, $ePoint, $this->without($cDistribution, 2)->getIds()) + $this->consent()),
			'le producteur n\'inscrit pas les deux adhérents en signant pour eux'
		);

		$eSubscription = Subscription::model()
			->select('id')
			->whereContract($eContract)
			->whereCustomer($eCustomer)
			->get();

		$this->holdWithout($eContract, $cDistribution);

		$this->designate($eSubscription, $eCustomerSecond, Subscription::ALTERNATE);

		$this->assertEquals(
			[
				0 => $eCustomer['id'], 1 => $eCustomerSecond['id'], 3 => $eCustomer['id'], 4 => $eCustomerSecond['id'],
				5 => $eCustomer['id'], 6 => $eCustomerSecond['id'], 7 => $eCustomer['id']
			],
			$this->turns($eSubscription, $cDistribution, 2),
			'la date ajoutée après la signature prend un tour quand le retrait en alternance se choisit ensuite'
		);

	}

	public function testDatesAddedThenOrderedTakeTheirTurns(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$this->orderByDate($eStructureAmap, $eContract);
		$this->holdWithout($eContract, $cDistribution, 2, 6, 7);

		$eCustomer = $this->customer($eStructureAmap, 'Agathe');
		$eCustomerSecond = $this->customer($eStructureAmap, 'Basile');

		$getNumber = fn(\Collection $cDistributionOrdered) => array_fill_keys(
			array_map(fn(int $distribution) => $distribution.'_'.$eProduct['id'], $cDistributionOrdered->getIds()),
			'1'
		);

		// Le sixième jeudi est au contrat sans être commandé : il a déjà son tour quand la commande suivante le prend.
		$eSubscription = $this->engageGrid($eStructureAmap, $eContract, $eCustomer, $ePoint, $getNumber($this->without($cDistribution, 2, 5, 6, 7)));

		$this->designate($eSubscription, $eCustomerSecond, Subscription::ALTERNATE);

		$this->assertEquals(
			[0 => $eCustomer['id'], 1 => $eCustomerSecond['id'], 3 => $eCustomer['id'], 4 => $eCustomerSecond['id']],
			$this->turns($eSubscription, $cDistribution, 2, 5, 6, 7),
			'les jeudis de la commande ne reviennent pas à l\'un puis à l\'autre'
		);

		$this->setClock(new \DateTimeImmutable(\Clock::datetime())->modify('+1 hour')->format('Y-m-d H:i:s'));

		$this->holdWithout($eContract, $cDistribution);

		$this->executePage('amap/subscription:doUpdateOrder', [
			'id' => $eSubscription['id'],
			'origin' => Contract::PRODUCER,
			'number' => $getNumber($cDistribution)
		]);

		$this->assertEquals(8, SubscriptionDistribution::model()->whereSubscription($eSubscription)->count(), 'la nouvelle commande ne sert pas les huit jeudis');

		$this->assertEquals(
			[
				0 => $eCustomer['id'], 1 => $eCustomerSecond['id'], 2 => $eCustomerSecond['id'], 3 => $eCustomer['id'],
				4 => $eCustomerSecond['id'], 5 => $eCustomer['id'], 6 => $eCustomer['id'], 7 => $eCustomerSecond['id']
			],
			$this->turns($eSubscription, $cDistribution),
			'les dates ajoutées puis commandées ne prennent pas chacune leur tour à la suite des autres'
		);

		$eCustomerOther = $this->customer($eStructureAmap, 'Clémence');

		$this->designate($eSubscription, $eCustomerOther, Subscription::ALTERNATE);

		$this->assertEquals(
			[
				0 => $eCustomer['id'], 1 => $eCustomerOther['id'], 2 => $eCustomer['id'], 3 => $eCustomerOther['id'],
				4 => $eCustomer['id'], 5 => $eCustomerOther['id'], 6 => $eCustomer['id'], 7 => $eCustomerOther['id']
			],
			$this->turns($eSubscription, $cDistribution),
			'une date ajoutée et commandée avant la désignation ne compte pas dans l\'alternance'
		);

	}

	/** Le partage commence au deuxième jeudi : le premier, ajouté puis commandé, reste au titulaire et ne prend aucun tour. */
	public function testADateAddedBeforeTheShareTakesNoTurn(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$this->orderByDate($eStructureAmap, $eContract);
		$this->holdWithout($eContract, $cDistribution, 0, 6);

		$eCustomer = $this->customer($eStructureAmap, 'Agathe');
		$eCustomerSecond = $this->customer($eStructureAmap, 'Basile');

		$getNumber = fn(\Collection $cDistributionOrdered) => array_fill_keys(
			array_map(fn(int $distribution) => $distribution.'_'.$eProduct['id'], $cDistributionOrdered->getIds()),
			'1'
		);

		$eSubscription = $this->engageGrid($eStructureAmap, $eContract, $eCustomer, $ePoint, $getNumber($this->without($cDistribution, 0, 6)));

		$this->designate($eSubscription, $eCustomerSecond, Subscription::ALTERNATE);

		$this->setClock(new \DateTimeImmutable(\Clock::datetime())->modify('+1 hour')->format('Y-m-d H:i:s'));

		$this->holdWithout($eContract, $cDistribution);

		$this->executePage('amap/subscription:doUpdateOrder', [
			'id' => $eSubscription['id'],
			'origin' => Contract::PRODUCER,
			'number' => $getNumber($cDistribution)
		]);

		$this->assertEquals(8, SubscriptionDistribution::model()->whereSubscription($eSubscription)->count(), 'la nouvelle commande ne sert pas les huit jeudis');

		$this->assertEquals(
			[
				0 => $eCustomer['id'], 1 => $eCustomer['id'], 2 => $eCustomerSecond['id'], 3 => $eCustomer['id'],
				4 => $eCustomerSecond['id'], 5 => $eCustomer['id'], 6 => $eCustomer['id'], 7 => $eCustomerSecond['id']
			],
			$this->turns($eSubscription, $cDistribution),
			'une date ajoutée avant le partage prend un tour'
		);

	}

	public function testAShareSignedWithoutItsListFollowsTheContract(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $cDistribution, $eSubscription, $eCustomer, $eCustomerSecond] = $this->sharedScene(Subscription::ALTERNATE, [2]);

		// L'état d'un partage signé avant que la colonne existe, que le produit n'écrit plus.
		Subscription::model()->update($eSubscription, ['secondDistributions' => NULL]);

		$this->assertEquals(
			[
				0 => $eCustomer['id'], 1 => $eCustomerSecond['id'], 3 => $eCustomer['id'], 4 => $eCustomerSecond['id'],
				5 => $eCustomer['id'], 6 => $eCustomerSecond['id'], 7 => $eCustomer['id']
			],
			$this->turns($eSubscription, $cDistribution, 2),
			'un partage signé sans liste perd ses tours'
		);

		$this->holdWithout($eContract, $cDistribution);

		$this->assertEquals(
			[
				0 => $eCustomer['id'], 1 => $eCustomerSecond['id'], 2 => $eCustomer['id'], 3 => $eCustomerSecond['id'],
				4 => $eCustomer['id'], 5 => $eCustomerSecond['id'], 6 => $eCustomer['id'], 7 => $eCustomerSecond['id']
			],
			$this->turns($eSubscription, $cDistribution),
			'un partage signé sans liste ne suit pas le calendrier de son contrat'
		);

	}

	public function testMergingTheTwoFichesEndsTheShareWithItsList(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, , $eSubscription, $eCustomer, $eCustomerSecond] = $this->sharedScene(Subscription::ALTERNATE);

		$getStored = fn() => Subscription::model()
			->select(['customerSecond', 'secondFrom', 'secondDistributions'])
			->whereId($eSubscription)
			->get();

		$this->assertEquals(8, count($getStored()['secondDistributions']), 'le partage signé ne garde pas les huit jeudis entre lesquels il alterne');

		SubscriptionLib::updateCustomer($eCustomerSecond, $eCustomer);

		$eSubscriptionMerged = $getStored();

		$this->assertTrue($eSubscriptionMerged['customerSecond']->empty(), 'la personne reste second adhérent de sa propre souscription');
		$this->assertEquals([NULL, NULL], [$eSubscriptionMerged['secondFrom'], $eSubscriptionMerged['secondDistributions']], 'le partage fini garde ses jeudis');

	}

	/**
	 * Agathe engagée sur toute la saison, puis Basile désigné par le producteur avec ce mode de
	 * retrait : le partage court depuis le premier jeudi. Le producteur ne tient pas encore les dates
	 * de `$withheld`, et la souscription ne les prend pas.
	 */
	private function sharedScene(string $secondPickup, array $withheld = []): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		if($withheld !== []) {
			$this->holdWithout($eContract, $cDistribution, ...$withheld);
		}

		[$eSubscription, $eCustomer, $eCustomerSecond] = $this->share($eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution, $secondPickup, $withheld);

		return [$eContract, $cDistribution, $eSubscription, $eCustomer, $eCustomerSecond];

	}

	/**
	 * Agathe engagée sur les dates, sauf celles de ces rangs, puis Basile désigné par le producteur. Le
	 * compte salarié du décor est celui de Basile, ou d'Agathe quand c'est elle qui agit.
	 */
	private function share(\structure\Structure $eStructureAmap, Contract $eContract, \product\Product $eProduct, \shop\Point $ePoint, \Collection $cDistribution, string $secondPickup, array $without = [], bool $userHolder = FALSE): array {

		$eUser = $this->getUser($this->userEmployee);

		$eCustomer = $userHolder ? $this->customer($eStructureAmap, 'Agathe', $eUser) : $this->customer($eStructureAmap, 'Agathe');
		$eCustomerSecond = $userHolder ? $this->customer($eStructureAmap, 'Basile') : $this->customer($eStructureAmap, 'Basile', $eUser);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution, $this->without($cDistribution, ...$without)->getIds());

		$this->designate($eSubscription, $eCustomerSecond, $secondPickup);

		return [
			SubscriptionLib::getById($eSubscription['id']),
			\selling\CustomerLib::getById($eCustomer['id']),
			\selling\CustomerLib::getById($eCustomerSecond['id'])
		];

	}

	/** @return list<string> qui retire chaque date de « Mes distributions », dans leur ordre, comme l'écran le dit */
	private function pickupsShown(Subscription $eSubscription): array {

		$html = $this->subscriptionRecord(SubscriptionLib::getById($eSubscription['id']), FALSE);

		preg_match_all('#<div class="util-annotation">Pour ([^<]+)</div>#', $html, $matches);

		return array_map(fn(string $name) => html_entity_decode($name, ENT_QUOTES), $matches[1]);

	}

	private function designate(Subscription $eSubscription, \selling\Customer $eCustomerSecond, string $secondPickup): void {

		$this->connect($this->userProducer);

		$this->assertEquals(
			[\ReloadAction::class, NULL],
			$this->executePage('amap/subscription:doUpdateSecond', ['id' => $eSubscription['id'], 'customerSecond' => $eCustomerSecond['id'], 'secondPickup' => $secondPickup]),
			'le producteur ne désigne pas le second adhérent'
		);

	}

	/** Les dates de la saison, sauf celles de ces rangs. */
	private function without(\Collection $cDistribution, int ...$ranks): \Collection {

		$cDistributionKept = new \Collection();

		foreach(array_diff(range(0, $cDistribution->count() - 1), $ranks) as $rank) {
			$eDistribution = $this->nth($cDistribution, $rank);
			$cDistributionKept[$eDistribution['id']] = $eDistribution;
		}

		return $cDistributionKept;

	}

	/** Le producteur tient les dates de la saison, sauf celles de ces rangs. */
	private function holdWithout(Contract $eContract, \Collection $cDistribution, int ...$ranks): void {
		DistributionHolderLib::synchronizeByProducer($this->producer($eContract), $cDistribution, $this->without($cDistribution, ...$ranks));
	}

	/**
	 * L'état de la livraison du producteur ce jour-là. L'écriture est directe : `build()` jugerait qui
	 * propose et qui accepte, que `DistributionHolderTest` éprouve, et seul le statut compte ici.
	 */
	private function holding(Contract $eContract, Distribution $eDistribution, string $status): void {

		DistributionHolder::model()
			->whereDistribution($eDistribution)
			->whereProducer($eContract['producer'])
			->update(['status' => $status]);

	}

	/** Qui retire le panier de chaque jeudi, par son rang dans la saison, sauf ceux de ces rangs. */
	private function turns(Subscription $eSubscription, \Collection $cDistribution, int ...$ranks): array {

		$eSubscription = SubscriptionLib::getById($eSubscription['id']);

		SubscriptionDistributionLib::fillPickupDates(new \Collection([$eSubscription['id'] => $eSubscription]));

		$turns = [];

		foreach(array_diff(range(0, $cDistribution->count() - 1), $ranks) as $rank) {
			$turns[$rank] = $eSubscription->getPickupCustomers($this->getDeliveryDate($this->nth($cDistribution, $rank)))->first()['id'];
		}

		return $turns;

	}

	/** Qui retire ce jour-là, tel que la feuille du bureau le lit. */
	private function pickup(Subscription $eSubscription, Distribution $eDistribution): array {

		$data = $this->sheetData($eDistribution);

		return $data->cProducer->first()['cSubscription'][$eSubscription['id']]['cCustomerPickup']->getIds();

	}

	/** Le titulaire que la feuille du bureau nomme sous qui retire, vide quand il retire lui-même. */
	private function holder(Subscription $eSubscription, Distribution $eDistribution): \selling\Customer {

		$data = $this->sheetData($eDistribution);

		return $data->cProducer->first()['cSubscription'][$eSubscription['id']]['eCustomerHolder'];

	}

	/**
	 * Les rattachements sont mémoïsés par processus (`ProducerLib::getMemorizedByProducer()`) : sans remise à
	 * zéro, la page relirait ceux d'une lecture précédente.
	 */
	private function sheetData(Distribution $eDistribution): \stdClass {

		new \ReflectionProperty(ProducerLib::class, 'cProducerByProducer')->setValue(NULL, []);

		return $this->viewData('ferme/'.$this->amap.'/distributions/'.$eDistribution['id'].'/feuille');

	}

	/**
	 * Les dates que la carte de distribution de cet adhérent parcourt, de la première à la dernière par
	 * « Suivante », comme la page les prépare.
	 */
	private function cardDates(\selling\Customer $eCustomer, string $date): array {

		$cSubscription = SubscriptionLib::getRunningByAmapAndCustomer($this->getStructure($this->amap), $eCustomer);

		$dates = [];

		while($date !== NULL) {

			$eDistribution = SubscriptionDistributionLib::getHome($cSubscription, $date, $eCustomer);
			$dates[] = $eDistribution['shopDate']['deliveryDate'];

			$date = $eDistribution['eDistributionNext']->empty() ? NULL : $eDistribution['eDistributionNext']['shopDate']['deliveryDate'];

		}

		return $dates;

	}

	/**
	 * Le titulaire que la carte de distribution de cet adhérent nomme sur chacune de ses lignes à cette
	 * date, `NULL` quand l'adhérent est le titulaire.
	 */
	private function cardHolders(\selling\Customer $eCustomer, string $date): array {

		$cSubscription = SubscriptionLib::getRunningByAmapAndCustomer($this->getStructure($this->amap), $eCustomer);

		$holders = [];

		foreach(SubscriptionDistributionLib::getHome($cSubscription, $date, $eCustomer)['cPointHome'] as $ePoint) {
			foreach($ePoint['cSubscriptionDistribution'] as $eSubscriptionDistribution) {
				$eCustomerHolder = $eSubscriptionDistribution['subscription']['eCustomerHolder'];
				$holders[] = $eCustomerHolder->empty() ? NULL : $eCustomerHolder['id'];
			}
		}

		return $holders;

	}

	private function subscriptionLine(Subscription $eSubscription, Distribution $eDistribution): SubscriptionDistribution {

		return SubscriptionDistribution::model()
			->select(SubscriptionDistribution::getSelection())
			->whereSubscription($eSubscription)
			->whereDistribution($eDistribution)
			->get();

	}

}
?>
