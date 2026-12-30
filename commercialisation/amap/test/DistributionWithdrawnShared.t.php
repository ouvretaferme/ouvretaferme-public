<?php
namespace amap;

/**
 * Qui l'annulation d'une distribution, et l'annulation ou le report d'une livraison, préviennent quand un panier
 * est partagé (`DistributionLib::fillNotified()`) : le titulaire garde son e-mail, et le second adhérent qui
 * devait retirer ce jour-là reçoit le sien, sans rien de ce qui touche au montant.
 *
 * Ce qui s'y prouve :
 * 1. l'annulation du bureau prévient Agathe de sa déduction et Basile, dont c'est le tour, du panier qu'il n'a
 *    plus à retirer, et le panneau les compte ;
 * 2. au tour d'Agathe, Basile n'est pas prévenu ; quand l'un ou l'autre retire, les deux le sont ;
 * 3. un second adhérent sans adresse est nommé sous la question ;
 * 4. le producteur qui annule sa livraison prévient les mêmes, et son panneau les compte ;
 * 5. le report prévient Basile de la nouvelle date, par le producteur comme par le bureau, et dit à qui revient le
 *    retrait quand le tour y change, sans lui parler d'un montant ;
 * 6. Basile qui a aussi son propre panier ne reçoit qu'un e-mail, qui dit les deux ;
 * 7. un panier partagé reporté sur la date annulée passe à la suivante, et Basile lit laquelle ; quand c'est le seul
 *    qu'il devait y retirer, son bouton y mène ;
 * 8. un panier qu'une absence emmène ailleurs n'est plus à ce jour : son annulation ne prévient ni Agathe ni Basile ;
 * 9. l'adhérent sorti de l'AMAP qui garde ses paniers est prévenu du report aussi, et ses e-mails mènent à la
 *    page qui lui reste ;
 * 10. deux paniers du même jour partagés avec la même personne se comptent, chez elle comme chez Agathe ;
 * 11. plusieurs dates choisies dans le calendrier comptent Basile parmi les prévenus ;
 * 12. le report du tour d'Agathe à une date où c'est celui de Basile les prévient tous les deux, et chacun lit que
 *    Basile retire ; à une date où c'est encore son tour, Agathe seule est prévenue. Le panneau compte ceux de la
 *    date choisie ;
 * 13. Agathe qui a aussi un panier à elle seule lit qu'elle le reçoit, et que Basile retire celui qu'ils partagent ;
 * 14. sans panier attendu à la nouvelle date, personne ne lit qu'il y reçoit ceux des deux dates ;
 * 15. le bouton du report mène chacun à la nouvelle date s'il y retire un panier, sinon à la date quittée, et celui
 *    d'une annulation ne mène à la suivante que celui des deux qui y retire.
 *
 * Basile qui a passé une commande à la boutique s'éprouve dans `DistributionShopOrderTest`.
 *
 * `SendLib::send()` n'écrit aucune ligne pour une adresse hors de `MailSetting::$devSendOnly`, vidé le temps de
 * chaque méthode : ce qui s'observe est ce que le geste a remis (`mailsNotified`).
 *
 * Décor : `SubscriptionFixtureTest`, Agathe titulaire et Basile second adhérent d'un contrat de huit semaines.
 *
 * Lancement : dev/test package=amap file=DistributionWithdrawnShared
 */
class DistributionWithdrawnSharedTest extends SubscriptionFixtureTest {

	private const string HOLDER = 'zztest.agathe@example.org';
	private const string SECOND = 'zztest.basile@example.org';

	private array $devSendOnly = [];

	private \structure\Structure $sceneAmap;
	private string $sceneHolder;
	private string $sceneSecond;
	private string $sceneBureau;
	private Contract $sceneContract;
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

	public function testTheBureauCancelWritesToWhoseTurnItIs(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution] = $this->sharedScene(Subscription::ALTERNATE);
		$eDistribution = $this->nth($cDistribution, 1);

		$this->assertTrue(str_contains($this->question($eDistribution), 'Prévenir les 2 adhérents (dont 1 second adhérent) et le producteur par e-mail'), 'le panneau ne compte pas Agathe et Basile');

		$mails = $this->cancel($eDistribution);

		$this->assertEquals([self::HOLDER, self::SECOND], array_keys($mails), 'Agathe et Basile ne sont pas les deux prévenus');
		$this->assertTrue(str_contains($mails[self::HOLDER], 'Vos paniers de cette distribution sont déduits du montant de vos contrats.'), 'Agathe ne lit plus sa déduction : '.$mails[self::HOLDER]);
		$this->assertFalse(str_contains($mails[self::HOLDER], 'que vous partagez avec'), 'Agathe lit la phrase de Basile : '.$mails[self::HOLDER]);

		$this->assertTrue(str_contains($mails[self::SECOND], 'Vous n\'avez pas à retirer ce jour-là le panier que vous partagez avec '.$this->sceneHolder.'.'), 'Basile ne lit pas le panier qu\'il n\'a plus à retirer : '.$mails[self::SECOND]);
		$this->assertTrue(str_contains($mails[self::SECOND], 'parce qu\'un panier vous attendait à cette distribution'), 'l\'e-mail prend Basile pour un client de la boutique : '.$mails[self::SECOND]);
		$this->assertNoAmount($mails[self::SECOND]);

	}

	public function testTheOneWhoseTurnItIsNotIsLeftAlone(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution] = $this->sharedScene(Subscription::ALTERNATE);

		$this->assertEquals([self::HOLDER], array_keys($this->cancel($this->nth($cDistribution, 0))), 'l\'annulation du tour d\'Agathe prévient Basile');

	}

	public function testEitherOfTheTwoWritesToBoth(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution] = $this->sharedScene(Subscription::EITHER);

		$this->assertEquals([self::HOLDER, self::SECOND], array_keys($this->cancel($this->nth($cDistribution, 0))), 'l\'annulation ne prévient pas les deux personnes qui peuvent retirer');

	}

	public function testASecondWithoutAddressIsNamed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution, , $eCustomerSecond] = $this->sharedScene(Subscription::ALTERNATE, '');

		$question = $this->question($this->nth($cDistribution, 1));

		$this->assertTrue(str_contains($question, 'Prévenir l\'adhérent et le producteur par e-mail') and str_contains($question, $eCustomerSecond->getName().' n\'a pas d\'adresse e-mail et ne reçoit pas ce message.'), 'Basile, sans adresse, n\'est pas nommé sous la question : '.$question);

	}

	public function testTheProducerCancelWritesToTheSamePeople(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution] = $this->sharedScene(Subscription::ALTERNATE);

		$eDistributionHolder = $this->holderPanel('cancelDelivery', $this->nth($cDistribution, 1));
		$panel = $this->read(new DistributionHolderUi()->cancel($eDistributionHolder)->body);

		$this->assertTrue(str_contains($panel, '2 adhérents (dont 1 second adhérent) et le bureau de l\'AMAP reçoivent un e-mail.'), 'le panneau du producteur ne compte pas Agathe et Basile : '.$panel);

		DistributionHolderLib::cancelDelivery($eDistributionHolder, ['message' => '']);
		$mails = $this->mails($eDistributionHolder['mailsNotified']);

		$this->assertEquals([self::HOLDER, self::SECOND], array_keys($mails), 'l\'annulation du producteur ne prévient pas Agathe et Basile');
		$this->assertTrue(str_contains($mails[self::HOLDER], 'Votre panier de ce jour est déduit du montant de votre contrat.'), 'Agathe ne lit plus sa déduction : '.$mails[self::HOLDER]);
		$this->assertTrue(str_contains($mails[self::SECOND], 'Vous n\'avez pas à retirer ce jour-là le panier que vous partagez avec '.$this->sceneHolder.'.'), 'Basile ne lit pas le panier qu\'il n\'a plus à retirer : '.$mails[self::SECOND]);
		$this->assertTrue(str_contains($mails[self::SECOND], 'parce que vous partagez un contrat du producteur'), 'l\'e-mail dit à Basile qu\'il a souscrit au contrat d\'Agathe : '.$mails[self::SECOND]);
		$this->assertNoAmount($mails[self::SECOND]);

	}

	public function testThePostponeTellsTheNewDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution] = $this->sharedScene(Subscription::ALTERNATE);

		$panel = $this->read(new DistributionHolderUi()->postpone($this->holderPanel('postponeDelivery', $this->nth($cDistribution, 1)))->body);

		$this->assertTrue(str_contains($panel, '2 adhérents (dont 1 second adhérent) et le bureau de l\'AMAP reçoivent un e-mail.'), 'le panneau du report ne compte pas Agathe et Basile : '.$panel);

		$producer = $this->getStructure($this->structureFirst)['name'];

		foreach([
			'producer' => [1, 2, $producer.' reporte du {date} au {host} le panier que vous partagez avec '.$this->sceneHolder.'.'],
			'amap' => [3, 5, $this->sceneAmap['name'].' reporte du {date} au {host} le panier du producteur '.$producer.' que vous partagez avec '.$this->sceneHolder.'.']
		] as $by => [$rank, $rankHost, $sentence]) {

			$mails = $this->postpone($this->nth($cDistribution, $rank), $this->nth($cDistribution, $rankHost), $by);

			$this->assertEquals([self::HOLDER, self::SECOND], array_keys($mails), $by.' : le report ne prévient pas Agathe et Basile');
			$this->assertTrue(str_contains($mails[self::HOLDER], 'montant de votre souscription ne change pas'), $by.' : Agathe ne lit plus que son montant reste le même : '.$mails[self::HOLDER]);
			$this->assertTrue(str_contains($mails[self::SECOND], strtr($sentence, ['{date}' => $this->dayOf($cDistribution, $rank), '{host}' => $this->dayOf($cDistribution, $rankHost)])), $by.' : Basile ne lit pas la nouvelle date du panier : '.$mails[self::SECOND]);
			$this->assertEquals($by === 'producer', str_contains($mails[self::SECOND], 'Ce jour-là, c\'est à '.$this->sceneHolder.' de le retirer.'), $by.' : Basile ne lit pas à qui revient le retrait : '.$mails[self::SECOND]);
			$this->assertEquals($by === 'amap', str_contains($mails[self::SECOND], 'Ce jour-là, c\'est à vous de retirer les paniers des deux dates.'), $by.' : Basile ne lit pas ce qu\'il retire à la nouvelle date : '.$mails[self::SECOND]);
			$this->assertNoAmount($mails[self::SECOND]);

		}

	}

	public function testThePostponeReadsWhoseTurnItIsOnTheNewDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution] = $this->sharedScene(Subscription::ALTERNATE);

		$notified = fn(int $rankHost): string => $this->read(new DistributionHolderUi()->postpone($this->holderPanel('postponeDelivery', $this->nth($cDistribution, 2), $this->nth($cDistribution, $rankHost)))->body);

		$this->assertTrue(str_contains($notified(3), '2 adhérents (dont 1 second adhérent) et le bureau de l\'AMAP reçoivent un e-mail.'), 'le panneau ne compte pas Basile, qui retire à la date choisie : '.$notified(3));
		$this->assertTrue(str_contains($notified(4), $this->sceneHolder.' et le bureau de l\'AMAP reçoivent un e-mail.'), 'le panneau compte Basile, qui ne retire à aucune des deux dates : '.$notified(4));

		$mails = $this->postpone($this->nth($cDistribution, 2), $this->nth($cDistribution, 3), 'producer');

		$this->assertEquals([self::HOLDER, self::SECOND], array_keys($mails), 'Basile, qui retire à la nouvelle date, n\'est pas prévenu');
		$this->assertTrue(str_contains($mails[self::HOLDER], 'Ce jour-là, c\'est à '.$this->sceneSecond.' de le retirer.'), 'Agathe ne lit pas que Basile retire : '.$mails[self::HOLDER]);
		$this->assertTrue(str_contains($mails[self::HOLDER], 'Le montant de votre souscription ne change pas.'), 'Agathe ne lit plus que son montant reste le même : '.$mails[self::HOLDER]);
		$this->assertFalse(str_contains($mails[self::HOLDER], 'Vous recevez ce jour-là'), 'Agathe lit qu\'elle reçoit un panier que Basile retire : '.$mails[self::HOLDER]);
		$this->assertTrue(str_contains($mails[self::SECOND], 'Ce jour-là, c\'est à vous de retirer les paniers des deux dates.'), 'Basile ne lit pas qu\'il retire ce panier en plus : '.$mails[self::SECOND]);
		$this->assertNoAmount($mails[self::SECOND]);
		$this->assertButton($mails[self::HOLDER], $this->nth($cDistribution, 2), 'le bouton d\'Agathe ne mène pas à la date quittée, alors qu\'elle ne retire rien à la nouvelle');
		$this->assertButton($mails[self::SECOND], $this->nth($cDistribution, 3), 'le bouton de Basile ne mène pas à la date où il retire');

		$mails = $this->postpone($this->nth($cDistribution, 4), $this->nth($cDistribution, 6), 'amap');

		$this->assertEquals([self::HOLDER], array_keys($mails), 'le report d\'un tour d\'Agathe à un autre prévient Basile');
		$this->assertTrue(str_contains($mails[self::HOLDER], 'Vous recevez ce jour-là vos paniers des deux dates, et le montant de votre souscription ne change pas.'), 'Agathe ne lit plus ce qu\'elle reçoit : '.$mails[self::HOLDER]);
		$this->assertButton($mails[self::HOLDER], $this->nth($cDistribution, 6), 'le bouton d\'Agathe ne mène pas à la nouvelle date, où elle retire');

	}

	public function testTheButtonOfACanceledDateLeadsToTheOneWhoCollects(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution, , , $eSubscription] = $this->sharedScene(Subscription::ALTERNATE, absence: Contract::POSTPONE);

		$this->connect($this->userProducer);
		SubscriptionDistributionLib::absent($this->fullLineOf($eSubscription, $this->nth($cDistribution, 3)), ['postponedTo' => (string)$this->nth($cDistribution, 6)['id']]);

		$mails = $this->postpone($this->nth($cDistribution, 1), $this->nth($cDistribution, 3), 'producer');

		$this->assertButton($mails[self::SECOND], $this->nth($cDistribution, 3), 'témoin : le panier reporté n\'est pas au tour de Basile');

		$mails = $this->cancel($this->nth($cDistribution, 3));

		$this->assertTrue(str_contains($mails[self::SECOND], 'passe au '.$this->dayOf($cDistribution, 4).'.'), 'témoin : le panier ne passe pas à la date suivante : '.$mails[self::SECOND]);
		$this->assertButton($mails[self::SECOND], $this->nth($cDistribution, 3), 'le bouton mène Basile à une date où c\'est à Agathe de retirer');
		$this->assertButton($mails[self::HOLDER], $this->nth($cDistribution, 4), 'le bouton d\'Agathe ne mène pas à la date où elle retire son panier, l\'annulation ne lui en déduisant aucun');

	}

	/** Le même panier passe à la suivante, et celui d'Agathe est déduit avec la date : son bouton reste sur la date annulée. */
	public function testTheButtonOfADeductedBasketStaysOnTheCanceledDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution] = $this->sharedScene(Subscription::ALTERNATE);

		$this->postpone($this->nth($cDistribution, 1), $this->nth($cDistribution, 3), 'producer');

		$mails = $this->cancel($this->nth($cDistribution, 3));

		$this->assertTrue(str_contains($mails[self::HOLDER], 'passe au '.$this->dayOf($cDistribution, 4).'.'), 'témoin : le panier reporté ne passe pas à la date suivante : '.$mails[self::HOLDER]);
		$this->assertButton($mails[self::HOLDER], $this->nth($cDistribution, 3), 'le bouton d\'Agathe ne mène pas à la date annulée, qui lui déduit un panier');

	}

	public function testAHolderWithABasketOfTheirOwnReadsWhichOneTheyReceive(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution, $eCustomer] = $this->sharedScene(Subscription::ALTERNATE);

		$eContractOther = $this->contractOther($this->sceneAmap, $this->sceneContract, $cDistribution, $this->sceneProduct);
		$this->engage($this->sceneAmap, $eContractOther, $eCustomer, $this->sceneProduct, $this->scenePoint, $cDistribution);

		$text = $this->postpone($this->nth($cDistribution, 2), $this->nth($cDistribution, 3), 'producer')[self::HOLDER];

		$this->assertTrue(str_contains($text, 'Vous recevez ce jour-là vos paniers des deux dates, et le montant de votre souscription ne change pas.'), 'Agathe ne lit plus le panier qu\'elle reçoit : '.$text);
		$this->assertTrue(str_contains($text, 'Ce jour-là, c\'est à '.$this->sceneSecond.' de retirer le panier que vous partagez.'), 'Agathe ne lit pas quel panier Basile retire : '.$text);

	}

	public function testWithoutABasketOnTheNewDateOnlyOneIsReceived(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution, , , $eSubscription] = $this->sharedScene(Subscription::ALTERNATE);

		$this->connect($this->userProducer);

		foreach([6, 7] as $rank) {
			$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionDistribution:doAbsent', ['id' => $this->fullLineOf($eSubscription, $this->nth($cDistribution, $rank))['id']]), 'témoin : l\'absence n\'est pas notée');
		}

		$text = $this->postpone($this->nth($cDistribution, 4), $this->nth($cDistribution, 6), 'producer')[self::HOLDER];

		$this->assertFalse(str_contains($text, 'des deux dates'), 'Agathe, absente à la nouvelle date, lit qu\'elle y reçoit deux paniers : '.$text);
		$this->assertTrue(str_contains($text, 'Le montant de votre souscription ne change pas.'), 'Agathe ne lit plus que son montant reste le même : '.$text);
		$this->assertFalse(str_contains($this->sceneBureau, 'des deux dates'), 'le bureau lit que les adhérents reçoivent deux paniers : '.$this->sceneBureau);
		$this->assertTrue(str_contains($this->sceneBureau, 'Le montant des souscriptions ne change pas.'), 'le bureau ne lit plus que le montant reste le même : '.$this->sceneBureau);

		$text = $this->postpone($this->nth($cDistribution, 5), $this->nth($cDistribution, 7), 'amap')[self::SECOND];

		$this->assertTrue(str_contains($text, 'Ce jour-là, c\'est à vous de le retirer.'), 'Basile ne lit pas qu\'il retire un seul panier : '.$text);
		$this->assertFalse(str_contains($this->sceneBureau, 'des deux dates'), 'le producteur lit qu\'il livre deux paniers : '.$this->sceneBureau);

	}

	public function testASecondWithABasketOfTheirOwnReadsBothInOneMail(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution, , $eCustomerSecond] = $this->sharedScene(Subscription::ALTERNATE);

		$this->connect($this->userProducer);
		$this->engage($this->sceneAmap, $this->sceneContract, $eCustomerSecond, $this->sceneProduct, $this->scenePoint, $cDistribution);

		$text = $this->postpone($this->nth($cDistribution, 1), $this->nth($cDistribution, 2), 'producer')[self::SECOND];

		$this->assertTrue(str_contains($text, 'reporte votre panier du') and str_contains($text, 'Le panier que vous partagez avec '.$this->sceneHolder.' est reporté aussi.'), 'le report ne dit pas à Basile ses deux paniers : '.$text);

		$text = $this->cancel($this->nth($cDistribution, 3))[self::SECOND];

		$this->assertTrue(str_contains($text, 'Vos paniers de cette distribution sont déduits') and str_contains($text, 'le panier que vous partagez avec '.$this->sceneHolder), 'l\'annulation ne dit pas à Basile ses deux paniers : '.$text);

	}

	public function testAPostponedSharedBasketFollows(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution] = $this->sharedScene(Subscription::EITHER);

		$this->postpone($this->nth($cDistribution, 1), $this->nth($cDistribution, 2), 'producer');

		$mails = $this->cancel($this->nth($cDistribution, 2));

		$sentence = 'Le panier du '.$this->dayOf($cDistribution, 1).' que vous partagez avec '.$this->sceneHolder.', reporté sur cette date, passe au '.$this->dayOf($cDistribution, 3).'.';

		$this->assertTrue(str_contains($mails[self::HOLDER], 'Votre panier du '.$this->dayOf($cDistribution, 1)), 'témoin : le panier reporté d\'Agathe ne suit pas : '.$mails[self::HOLDER]);
		$this->assertTrue(str_contains($mails[self::SECOND], $sentence), 'Basile ne lit pas où passe le panier reporté : '.$mails[self::SECOND]);
		$this->assertEquals(1, substr_count($mails[self::SECOND], 'Vous n\'avez pas à retirer ce jour-là'), 'Basile ne lit pas une fois le panier de la date : '.$mails[self::SECOND]);

	}

	public function testTheButtonFollowsTheOnlySharedBasket(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution, , , $eSubscription] = $this->sharedScene(Subscription::EITHER, absence: Contract::POSTPONE);

		$this->connect($this->userProducer);
		SubscriptionDistributionLib::absent($this->fullLineOf($eSubscription, $this->nth($cDistribution, 2)), ['postponedTo' => (string)$this->nth($cDistribution, 4)['id']]);

		$this->postpone($this->nth($cDistribution, 1), $this->nth($cDistribution, 2), 'producer');

		$text = $this->cancel($this->nth($cDistribution, 2))[self::SECOND];

		$this->assertTrue(str_contains($text, 'passe au '.$this->dayOf($cDistribution, 3).'.'), 'Basile ne lit pas où passe le panier reporté : '.$text);
		$this->assertFalse(str_contains($text, 'Vous n\'avez pas à retirer ce jour-là'), 'Basile lit un panier que l\'absence a emmené ailleurs : '.$text);
		$this->assertTrue(str_contains($text, '?date='.$this->getDeliveryDate($this->nth($cDistribution, 3))), 'le bouton ne mène pas à la distribution où passe le panier : '.$text);

	}

	public function testTwoBasketsOfTheSameDayAreCounted(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution, $eCustomer, $eCustomerSecond] = $this->sharedScene(Subscription::EITHER);

		$eContractOther = $this->contractOther($this->sceneAmap, $this->sceneContract, $cDistribution, $this->sceneProduct);
		$this->share($this->engage($this->sceneAmap, $eContractOther, $eCustomer, $this->sceneProduct, $this->scenePoint, $cDistribution), $eCustomerSecond, Subscription::EITHER);

		$text = $this->postpone($this->nth($cDistribution, 1), $this->nth($cDistribution, 2), 'producer')[self::SECOND];

		$this->assertTrue(str_contains($text, ' les 2 paniers que vous partagez avec '.$this->sceneHolder.'.'), 'le report ne compte pas les deux paniers : '.$text);
		$this->assertFalse(str_contains($text, 'c\'est à'), 'Basile lit que le retrait revient à l\'un des deux, quand l\'un ou l\'autre retire : '.$text);

		$text = $this->cancel($this->nth($cDistribution, 3))[self::SECOND];

		$this->assertTrue(str_contains($text, 'Vous n\'avez pas à retirer ce jour-là les 2 paniers que vous partagez avec '.$this->sceneHolder.'.'), 'l\'annulation ne compte pas les deux paniers : '.$text);

	}

	public function testTheHolderReadsHowManyBasketsTheOtherCollects(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution, $eCustomer, $eCustomerSecond] = $this->sharedScene(Subscription::ALTERNATE);

		$eContractOther = $this->contractOther($this->sceneAmap, $this->sceneContract, $cDistribution, $this->sceneProduct);
		$this->share($this->engage($this->sceneAmap, $eContractOther, $eCustomer, $this->sceneProduct, $this->scenePoint, $cDistribution), $eCustomerSecond, Subscription::ALTERNATE);

		$text = $this->postpone($this->nth($cDistribution, 2), $this->nth($cDistribution, 3), 'producer')[self::HOLDER];

		$this->assertTrue(str_contains($text, 'Ce jour-là, c\'est à '.$this->sceneSecond.' de retirer les 2 paniers que vous partagez.'), 'Agathe ne lit pas que Basile retire les deux paniers : '.$text);

	}

	public function testTheCalendarCountsTheSecond(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution, $eCustomer, $eCustomerSecond] = $this->sharedScene(Subscription::ALTERNATE);

		$getNotified = fn(int ...$ranks): array => DistributionLib::getNotifiedByDistributions(DistributionLib::getByIds(array_map(fn(int $rank) => $this->nth($cDistribution, $rank)['id'], $ranks)))[0]->getIds();

		$this->connect(self::USER);

		$this->assertEquals([$eCustomer['id']], $getNotified(0, 2), 'deux dates d\'Agathe comptent Basile');
		$this->assertEquals([$eCustomer['id'], $eCustomerSecond['id']], $getNotified(0, 1), 'une date de Basile ne le compte pas');

	}

	public function testABasketGoneElsewhereIsNotToCollect(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution, , , $eSubscription] = $this->sharedScene(Subscription::ALTERNATE, absence: Contract::POSTPONE);

		$this->connect($this->userProducer);
		SubscriptionDistributionLib::absent($this->fullLineOf($eSubscription, $this->nth($cDistribution, 1)), ['postponedTo' => (string)$this->nth($cDistribution, 2)['id']]);

		$this->assertEquals([], array_keys($this->cancel($this->nth($cDistribution, 1))), 'Agathe ou Basile est prévenu d\'un panier qu\'une absence a emmené ailleurs');

	}

	public function testTheOneWhoLeftIsToldToo(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution, $eCustomer] = $this->sharedScene(Subscription::ALTERNATE);

		// Sans `CustomerLib` : le décor veut un adhérent sorti qui garde ses paniers, comme `DistributionCancelNotifiedTest`.
		\selling\Customer::model()->update($eCustomer, ['status' => \selling\Customer::INACTIVE]);

		$urlLeft = \Lime::getUrl().HomeUi::urlDistribution($this->sceneAmap, retired: TRUE).'?date=';

		$mailsPostponed = $this->postpone($this->nth($cDistribution, 0), $this->nth($cDistribution, 1), 'producer');

		$this->assertTrue(isset($mailsPostponed[self::HOLDER]), 'le report n\'écrit pas à Agathe, sortie de l\'AMAP, dont le panier change de jour');
		$this->assertTrue(str_contains($mailsPostponed[self::HOLDER] ?? '', $urlLeft), 'le report mène Agathe à un écran fermé');
		$this->assertTrue(str_contains($this->cancel($this->nth($cDistribution, 2))[self::HOLDER], $urlLeft), 'l\'annulation du bureau mène Agathe à un écran fermé');

		$eDistributionHolder = $this->holderPanel('cancelDelivery', $this->nth($cDistribution, 4));
		DistributionHolderLib::cancelDelivery($eDistributionHolder, ['message' => '']);

		$this->assertTrue(str_contains($this->mails($eDistributionHolder['mailsNotified'])[self::HOLDER], $urlLeft), 'l\'annulation du producteur mène Agathe à un écran fermé');

	}

	/** Le panier d'Agathe, partagé avec Basile. */
	private function sharedScene(string $secondPickup, string $emailSecond = self::SECOND, string $absence = Contract::DEDUCT): array {

		$this->connect(self::USER);

		[$this->sceneAmap, $this->sceneContract, $this->sceneProduct, $this->scenePoint, $cDistribution] = $this->scene();

		$this->tune($this->sceneContract, ['absence' => $absence]);

		$eCustomer = $this->customer($this->sceneAmap, 'Agathe', email: self::HOLDER);
		$eCustomerSecond = $this->customer($this->sceneAmap, 'Basile', email: $emailSecond);

		$this->sceneHolder = \selling\CustomerLib::getById($eCustomer['id'])->getName();
		$this->sceneSecond = \selling\CustomerLib::getById($eCustomerSecond['id'])->getName();

		$eSubscription = $this->engage($this->sceneAmap, $this->sceneContract, $eCustomer, $this->sceneProduct, $this->scenePoint, $cDistribution);

		$this->share($eSubscription, $eCustomerSecond, $secondPickup);

		return [$cDistribution, $eCustomer, \selling\CustomerLib::getById($eCustomerSecond['id']), $eSubscription];

	}

	private function share(Subscription $eSubscription, \selling\Customer $eCustomerSecond, string $secondPickup): void {

		$this->connect($this->userProducer);
		$this->executePage('amap/subscription:doUpdateSecond', ['id' => $eSubscription['id'], 'customerSecond' => $eCustomerSecond['id'], 'secondPickup' => $secondPickup]);

		if(SubscriptionLib::getById($eSubscription['id'])['customerSecond']->is($eCustomerSecond) === FALSE) {
			throw new \Exception('Basile n\'est pas désigné second adhérent');
		}

	}

	/** Le panneau d'annulation du bureau, en texte. */
	private function question(Distribution $eDistribution): string {

		$this->connect(self::USER);

		$data = $this->viewData('amap/distribution:cancel', ['id' => $eDistribution['id']]);
		$panel = $this->getView('amap/distribution', 'cancel');

		return $this->read(new \ReflectionProperty(\View::class, 'callback')->getValue($panel)->call($panel, $data, new \PanelTemplate())->body);

	}

	private function read(string $html): string {
		return html_entity_decode($this->flatten($html), ENT_QUOTES);
	}

	/** Les e-mails aux adhérents quand le bureau annule la distribution, par adresse. */
	private function cancel(Distribution $eDistribution): array {

		$this->connect(self::USER);

		$c = DistributionLib::getByIds([$eDistribution['id']]);

		DistributionLib::prepareCancelCollection($c);
		DistributionLib::cancelCollection($c, TRUE);

		return $this->mails($c->first()['mailsNotified']);

	}

	private function holderPanel(string $gesture, Distribution $eDistribution, Distribution $eDistributionHost = new Distribution()): DistributionHolder {

		$this->connect($this->userProducer);

		$eProducer = $this->producer($this->sceneContract);

		$input = ['id' => $eProducer['producer']['id'], 'producer' => $eProducer['id'], 'distribution' => $eDistribution['id']];

		if($eDistributionHost->notEmpty()) {
			$input['postponedTo'] = $eDistributionHost['id'];
		}

		return $this->viewData('amap/index:'.$gesture, $input)->eDistributionHolder;

	}

	/** Les e-mails aux adhérents quand la livraison passe à une autre date, par adresse. */
	private function postpone(Distribution $eDistribution, Distribution $eDistributionHost, string $by): array {

		$eDistributionHolder = $this->holderPanel('postponeDelivery', $eDistribution, $eDistributionHost);

		DistributionHolderLib::postponeDelivery($eDistributionHolder, ['postponedTo' => $eDistributionHost['id'], 'message' => ''], $by);

		$this->sceneBureau = $this->flatten(array_last($eDistributionHolder['mailsNotified'])[1][1]);

		return $this->mails($eDistributionHolder['mailsNotified']);

	}

	private function mails(array $mailsNotified): array {

		$mails = [];

		foreach($mailsNotified as [$to, [, $text]]) {

			if(array_key_exists($to, $mails)) {
				$this->assertFail($to.' reçoit deux e-mails pour un seul geste');
			}

			if(in_array($to, [self::HOLDER, self::SECOND], TRUE)) {
				$mails[$to] = $this->flatten($text);
			}

		}

		ksort($mails);

		return $mails;

	}

	private function assertButton(string $text, Distribution $eDistribution, string $message): void {
		$this->assertTrue(str_contains($text, '?date='.$this->getDeliveryDate($eDistribution)), $message.' : '.$text);
	}

	private function assertNoAmount(string $text): void {
		$this->assertEquals(0, preg_match('/montant|dédui|souscrit/u', $text), 'Basile lit ce qui touche au montant d\'Agathe : '.$text);
	}

	private function dayOf(\Collection $cDistribution, int $rank): string {

		$eDistribution = DistributionLib::getById($this->nth($cDistribution, $rank)['id']);
		DistributionLib::fillWithYear(new \Collection([$eDistribution]));

		return lcfirst(DistributionUi::getDistributionTitle($eDistribution));

	}

	private function fullLineOf(Subscription $eSubscription, Distribution $eDistribution): SubscriptionDistribution {

		return SubscriptionDistributionLib::getById(SubscriptionDistribution::model()
			->select('id')
			->whereSubscription($eSubscription)
			->whereDistribution($eDistribution)
			->get()['id']);

	}

}
