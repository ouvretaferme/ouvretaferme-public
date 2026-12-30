<?php
namespace amap;

require_once __DIR__.'/../../../base/mail/test/RefusedMailFixture.php';
require_once __DIR__.'/ShopOrderFixture.t.php';

/**
 * Qui le rétablissement d'une distribution annulée prévient. Sans ces cas, le bureau qui annule en
 * prévenant puis rétablit laisse tout le monde croire la distribution annulée.
 *
 * Ce qui s'y prouve :
 * 1. « oui » écrit à ceux que l'annulation avait prévenus, adhérents et producteur, avec le montant qui
 *    revient, et à personne d'autre ;
 * 2. « non », comme une demande sans choix, n'écrit à personne ;
 * 3. « oui » est posé d'avance quand l'annulation avait prévenu, « non » sinon, et la trace s'efface au
 *    rétablissement ;
 * 4. un panier que l'annulation a envoyé à une autre date y reste : le panneau le nomme avec cette date,
 *    jusqu'à ce que l'absence soit annulée ;
 * 5. le client de la boutique apprend que sa commande reste annulée, et le panneau la compte ;
 * 6. la personne de permanence, que l'annulation prévient toujours, l'est du rétablissement, et le choix de
 *    prévenir y est posé d'avance même quand le bureau n'avait prévenu personne d'autre ;
 * 7. le second adhérent d'un panier partagé, que l'annulation prévient, l'est du rétablissement ;
 * 8. deux dates rétablies écrivent un e-mail pour chacune ;
 * 9. une absence déduite, un brouillon et une livraison que le producteur avait annulée ne préviennent
 *    personne : rien ne revient ce jour-là ;
 * 10. une seconde annulation ne nomme ni le panier déduit par la première, ni la commande que son client
 *    avait annulée ;
 * 11. le panneau rouvert sur une date déjà rétablie mène à la liste, comme le geste parti d'une page
 *    entière, et le producteur ne l'ouvre pas ;
 * 12. l'e-mail qui part nomme le panier que le rétablissement ne ramène pas, avec sa date ou sa
 *    déduction, au titulaire comme au second adhérent dont c'était le tour. Sans cette ligne, qui avait
 *    deux paniers ce jour-là les croit revenus tous les deux.
 *
 * Lancement : dev/test package=amap file=DistributionRestoreNotified
 */
class DistributionRestoreNotifiedTest extends ShopOrderFixtureTest {

	use \mail\RefusedMailFixture;

	const INES = 'zztest.retablir.ines@example.org';
	const CAMILLE = 'zztest.retablir.camille@example.org';
	const NOE = 'zztest.retablir.noe@example.org';
	const LEA = 'zztest.retablir.lea@example.org';

	/** @var string[] */
	private array $devSendOnly = [];

	public function setUp(): void {

		parent::setUp();

		// En dev, un e-mail ne s'enregistre que pour une adresse de cette liste ; l'envoi au fournisseur
		// reste coupé
		$this->devSendOnly = \mail\MailSetting::$devSendOnly;
		\mail\MailSetting::$devSendOnly = [self::INES, self::CAMILLE, self::NOE, self::LEA, self::EMAIL_PRODUCER, self::EMAIL_EMPLOYEE];
		\util\CurlLib::setLocked(TRUE);

	}

	public function tearDown(): void {

		\util\CurlLib::setLocked(FALSE);
		\mail\MailSetting::$devSendOnly = $this->devSendOnly;

		parent::tearDown();

	}

	public function testRestoringWritesToWhomTheCancelWrote(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$this->member('Ines', new \user\User(), self::INES);

		$eDistribution = $this->nth($this->cDistribution, 3);

		$canceled = $this->mailsOf(fn() => $this->cancelDates([$eDistribution], '1'));
		$restored = $this->mailsOf(fn() => $this->restoreDates([$eDistribution], '1'));

		$this->assertTrue(isset($canceled[self::INES]), 'témoin : l\'annulation n\'écrit pas à Inès');
		$this->assertEquals(array_keys($canceled), array_keys($restored), 'le rétablissement n\'écrit pas à ceux que l\'annulation avait prévenus');
		$this->assertTrue(str_contains($restored[self::INES], 'rétablit la distribution du jeudi'), 'l\'e-mail ne dit pas que la distribution est rétablie');
		$this->assertTrue(str_contains($restored[self::INES], 'Vos paniers de cette distribution sont de nouveau comptés dans le montant de vos contrats.'), 'l\'e-mail ne dit pas que le montant revient');

		$producer = $this->restoredMails($eDistribution)[$this->producer($this->eContract)['producer']['legalEmail']] ?? '';

		$this->assertTrue(str_contains($producer, 'Vos livraisons de ce jour sont de nouveau comptées dans le montant des contrats.'), 'l\'e-mail du producteur ne dit pas que ses livraisons reviennent');

	}

	public function testNobodyIsToldWithoutAYes(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$this->member('Ines', new \user\User(), self::INES);

		$eDistribution = $this->nth($this->cDistribution, 3);

		foreach(['non' => '0', 'aucun choix' => NULL] as $case => $notify) {

			$this->cancelDates([$eDistribution], '1');

			$this->assertEquals([], $this->mailsOf(fn() => $this->restoreDates([$eDistribution], $notify)), $case.' : le rétablissement écrit sans que le bureau l\'ait demandé');
			$this->assertEquals(Distribution::ACTIVE, DistributionLib::getById($eDistribution['id'])['status'], $case.' : témoin, la distribution n\'est pas rétablie');

		}

	}

	public function testTheYesIsAheadWhenTheCancelHadWritten(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$this->member('Ines', new \user\User(), self::INES);

		$eDistribution = $this->nth($this->cDistribution, 3);

		foreach(['1' => TRUE, '0' => FALSE] as $notify => $expected) {

			$this->cancelDates([$eDistribution], (string)$notify);

			$data = $this->panel([$eDistribution]);

			$this->assertEquals($expected, $data->notify, 'le panneau ne reprend pas le choix de l\'annulation');
			$this->assertEquals([1, 1], [$data->cCustomerNotified->count(), $data->cProducerNotified->count()], 'le panneau ne compte pas Inès et le producteur');

			$html = $this->render($data);

			$this->assertTrue(str_contains($this->flatten($html), 'Prévenir l\'adhérent et le producteur par e-mail'), 'le panneau ne dit pas qui il prévient');
			$this->assertEquals($expected ? ['1'] : ['0'], $this->checkedOf($html), 'le choix posé d\'avance n\'est pas celui de l\'annulation');

			$this->restoreDates([$eDistribution], '0');

			$eDistributionRead = DistributionLib::getById($eDistribution['id']);

			$this->assertEquals([FALSE, NULL], [$eDistributionRead['cancelNotified'], $eDistributionRead['cancelMoved']], 'la trace de l\'annulation reste après le rétablissement');

		}

	}

	public function testABasketSentToAnotherDateStaysThere(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$this->tune($this->eContract, ['absence' => Contract::POSTPONE]);

		$eSubscription = $this->member('Camille', new \user\User(), self::CAMILLE);

		$eDistributionFrom = $this->nth($this->cDistribution, 2);
		$eDistribution = $this->nth($this->cDistribution, 3);
		$eDistributionNext = $this->nth($this->cDistribution, 4);

		$eLine = $this->lineOf($eSubscription, $eDistributionFrom);
		SubscriptionDistributionLib::absent($eLine, ['postponedTo' => (string)$eDistribution['id']]);

		$this->cancelDates([$eDistribution], '0');

		$data = $this->panel([$eDistribution]);

		$this->assertEquals([$eLine['id']], array_values($data->cSubscriptionDistributionLeft->getIds()), 'le panneau ne nomme pas le panier que l\'annulation a envoyé à une autre date');
		$this->assertTrue($data->cSubscriptionDistributionLeft->first()['eDistributionNext']->is($eDistributionNext), 'le panneau ne dit pas à quelle date est passé ce panier');

		$panel = $this->flatten($this->render($data));

		$this->assertTrue(str_contains($panel, 'Panier qui ne revient pas'), 'le panneau ne dit pas que ce panier ne revient pas');
		$this->assertTrue(str_contains($panel, 'passé au '.$this->dayOf($data->cSubscriptionDistributionLeft->first()['eDistributionNext'])), 'le panneau ne dit pas où est resté ce panier');

		$this->restoreDates([$eDistribution], '0');

		$this->assertTrue($this->lineOf($eSubscription, $eDistributionFrom)['postponedTo']->is($eDistributionNext), 'le panier parti à une autre date est revenu');

		// L'absence annulée ramène le panier à son jour : il n'est plus ailleurs
		$this->cancelDates([$eDistributionNext], '0');
		$this->assertEquals(1, $this->panel([$eDistributionNext])->cSubscriptionDistributionLeft->count(), 'témoin : le panier ne part pas une seconde fois');

		SubscriptionDistributionLib::keep($this->lineOf($eSubscription, $eDistributionFrom));

		$this->assertEquals(0, $this->panel([$eDistributionNext])->cSubscriptionDistributionLeft->count(), 'le panneau nomme un panier revenu à son jour');

	}

	public function testTheShopCustomerLearnsTheOrderStaysCanceled(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$eDistribution = $this->nth($this->cDistribution, 1);

		$this->order($eDistribution);

		$this->cancelDates([$eDistribution], '1');

		$data = $this->panel([$eDistribution]);

		$this->assertEquals([0, 1, 1], [$data->cCustomerNotified->count(), $data->cCustomerOrderNotified->count(), $data->c->first()['orders']], 'le panneau ne compte pas le client de la commande annulée');
		$this->assertTrue(str_contains($this->flatten($this->render($data)), '1 commande reste annulée'), 'le panneau ne dit pas que la commande reste annulée');

		$mails = $this->mailsOf(fn() => $this->restoreDates([$eDistribution], '1'));

		$this->assertTrue(str_contains($mails[self::EMAIL_EMPLOYEE] ?? '', 'Votre commande à la boutique reste annulée.'), 'le client n\'apprend pas que sa commande reste annulée');

	}

	public function testTheVolunteerLearnsTheDutyIsBack(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$eDistribution = $this->nth($this->cDistribution, 3);

		$this->connect(self::USER);
		$this->volunteer($eDistribution, $this->customer($this->getStructure($this->amap), 'Noe', email: self::NOE));

		$this->assertEquals([self::NOE], array_keys($this->mailsOf(fn() => $this->cancelDates([$eDistribution], '0'))), 'témoin : l\'annulation sans prévenir n\'écrit pas à la seule personne de permanence');
		$this->assertEquals(['1'], $this->checkedOf($this->render($this->panel([$eDistribution]))), 'l\'annulation a écrit à la personne de permanence, et le rétablissement propose de ne prévenir personne');

		$mails = $this->mailsOf(fn() => $this->restoreDates([$eDistribution], '1'));

		$this->assertEquals([self::NOE], array_keys($mails), 'la personne de permanence n\'est pas la seule prévenue');
		$this->assertTrue(str_contains($mails[self::NOE] ?? '', 'Votre permanence a de nouveau lieu.'), 'la personne de permanence n\'apprend pas que sa permanence a lieu');

	}

	public function testTheSecondMemberIsToldToo(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$eSubscription = $this->member('Ines', new \user\User(), self::INES);
		$eCustomerSecond = $this->customer($this->getStructure($this->amap), 'Lea', email: self::LEA);

		$this->connect($this->userProducer);
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscription:doUpdateSecond', [
			'id' => $eSubscription['id'],
			'customerSecond' => $eCustomerSecond['id'],
			'secondPickup' => Subscription::EITHER
		]), 'témoin : le second adhérent n\'est pas désigné');

		$eDistribution = $this->nth($this->cDistribution, 3);

		$this->cancelDates([$eDistribution], '1');

		$this->assertTrue(str_contains($this->flatten($this->render($this->panel([$eDistribution]))), 'Prévenir les 2 adhérents (dont 1 second adhérent) et le producteur par e-mail'), 'le panneau ne compte pas le second adhérent');

		$mails = $this->mailsOf(fn() => $this->restoreDates([$eDistribution], '1'));

		$this->assertTrue(str_contains($mails[self::LEA] ?? '', 'Le panier que vous partagez avec Ines'), 'le second adhérent n\'apprend pas que le panier partagé revient');
		$this->assertTrue(str_contains($mails[self::LEA] ?? '', 'parce que vous partagez un contrat'), 'l\'e-mail prête au second adhérent un contrat qu\'il n\'a pas signé');
		$this->assertTrue(str_contains($mails[self::INES] ?? '', 'parce qu\'un de vos contrats'), 'l\'e-mail dit partagé le contrat de l\'adhérente');

	}

	public function testTwoDatesWriteForEach(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$this->member('Ines', new \user\User(), self::INES);

		$distributions = [$this->nth($this->cDistribution, 3), $this->nth($this->cDistribution, 4)];

		$this->cancelDates($distributions, '1');

		$last = $this->lastMail();

		$this->restoreDates($distributions, '1');

		$this->assertEquals(2, \mail\Email::model()->where('id', '>', $last)->whereTo(self::INES)->count(), 'Inès ne reçoit pas un e-mail pour chacune de ses deux distributions');

	}

	public function testNobodyIsToldOfABasketThatDoesNotComeBack(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$this->tune($this->eContract, ['absence' => Contract::DEDUCT]);

		$eDistribution = $this->nth($this->cDistribution, 3);
		$eDistributionUndelivered = $this->nth($this->cDistribution, 4);

		$this->member('Ines', new \user\User(), self::INES);

		$eSubscriptionAbsent = $this->member('Camille', new \user\User(), self::CAMILLE);
		SubscriptionDistributionLib::absent($this->lineOf($eSubscriptionAbsent, $eDistribution), []);

		// Un brouillon garde ses lignes et n'engage personne
		Subscription::model()->update($this->member('Noe', new \user\User(), self::NOE), ['status' => Subscription::DRAFT]);

		$this->cancelDates([$eDistribution], '1');

		$mails = $this->mailsOf(fn() => $this->restoreDates([$eDistribution], '1'));

		$this->assertTrue(array_key_exists(self::INES, $mails), 'témoin : l\'adhérente dont le panier revient n\'est pas prévenue');
		$this->assertFalse(array_key_exists(self::CAMILLE, $mails), 'une absence déduite est prévenue du rétablissement');
		$this->assertFalse(array_key_exists(self::NOE, $mails), 'un brouillon est prévenu du rétablissement');

		$this->connect($this->userProducer);
		$this->executePage('amap/index:doCancelDelivery', [
			'id' => $this->eContract['producer']['producer']['id'],
			'producer' => $this->eContract['producer']['id'],
			'distribution' => $eDistributionUndelivered['id'],
			'message' => ''
		]);

		$this->cancelDates([$eDistributionUndelivered], '1');

		$this->assertEquals([], $this->mailsOf(fn() => $this->restoreDates([$eDistributionUndelivered], '1')), 'le rétablissement annonce un panier que son producteur ne livre pas');

	}

	public function testASecondCancelOnlyNamesWhatItTook(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$this->tune($this->eContract, ['absence' => Contract::POSTPONE]);

		$eDistributionLast = $this->cDistribution->last();

		$eSubscription = $this->member('Camille', new \user\User(), self::CAMILLE);
		SubscriptionDistributionLib::absent($this->lineOf($eSubscription, $this->nth($this->cDistribution, 2)), ['postponedTo' => (string)$eDistributionLast['id']]);

		$this->cancelDates([$eDistributionLast], '0');
		$this->assertEquals(1, $this->panel([$eDistributionLast])->cSubscriptionDistributionLeft->count(), 'témoin : le panier que plus aucune date n\'accueille n\'est pas nommé');
		$this->restoreDates([$eDistributionLast], '0');

		$eDistributionOrder = $this->nth($this->cDistribution, 1);

		[$eSaleParent, $eSale] = $this->order($eDistributionOrder);
		\selling\SaleLib::updatePreparationStatusCollection(new \Collection([$eSaleParent, $this->saleRead($eSale)]), \selling\Sale::CANCELED);

		$this->setClock(new \DateTimeImmutable(\Clock::datetime())->modify('+1 minute')->format('Y-m-d H:i:s'));

		$this->cancelDates([$eDistributionLast], '0');
		$this->assertEquals(0, $this->panel([$eDistributionLast])->cSubscriptionDistributionLeft->count(), 'le panneau nomme un panier déduit par une annulation précédente');

		$this->cancelDates([$eDistributionOrder], '0');
		$data = $this->panel([$eDistributionOrder]);
		$this->assertEquals([0, 0], [$data->cCustomerOrderNotified->count(), $data->c->first()['orders']], 'le panneau compte une commande que son client avait annulée');

	}

	public function testTheMailNamesTheBasketThatStaysElsewhere(): void {

		[$eSubscription] = $this->sharedScene(Subscription::EITHER);

		if($eSubscription === NULL) {
			return;
		}

		$last = $this->cDistribution->count() - 1;

		$cases = [
			'une autre date' => [2, 'reste reporté au ', 'reste reporté au '],
			'aucune date après' => [$last - 1, 'reste déduit du montant de votre contrat.', 'reste déduit du montant du contrat.']
		];

		foreach($cases as $case => [$position, $expectedHolder, $expectedSecond]) {

			$eDistributionFrom = $this->nth($this->cDistribution, $position);
			$eDistribution = $this->nth($this->cDistribution, $position + 1);

			SubscriptionDistributionLib::absent($this->lineOf($eSubscription, $eDistributionFrom), ['postponedTo' => (string)$eDistribution['id']]);

			$mails = $this->restoredMails($eDistribution);
			$data = $this->panel([$eDistribution]);

			$eSubscriptionDistributionLeft = $data->cSubscriptionDistributionLeft->first();
			$this->assertTrue($eSubscriptionDistributionLeft['distribution']->is($eDistributionFrom), $case.' : témoin, ce panier n\'est pas celui que l\'annulation a emporté');

			if($eSubscriptionDistributionLeft['eDistributionNext']->empty()) {
				$this->assertTrue(str_contains($this->flatten($this->render($data)), 'déduit'), $case.' : le panneau ne dit pas que ce panier est déduit');
				$next = '';
			} else {
				$next = $this->dayOf($eSubscriptionDistributionLeft['eDistributionNext']).'.';
			}

			$from = $this->dayOf($eSubscriptionDistributionLeft['distribution']);

			$this->assertTrue(str_contains($mails[self::CAMILLE] ?? '', 'Vos paniers de cette distribution sont de nouveau comptés'), $case.' : témoin, le panier du jour ne revient pas');
			$this->assertTrue(str_contains($mails[self::CAMILLE] ?? '', 'Votre panier du '.$from.' '.$expectedHolder.$next), $case.' : l\'e-mail tait le panier qui ne revient pas');

			$this->assertTrue(str_contains($mails[self::LEA] ?? '', 'Le panier du '.$from.' que vous partagez avec Camille'), $case.' : l\'e-mail tait au second adhérent le panier qui ne revient pas');
			$this->assertTrue(str_contains($mails[self::LEA] ?? '', $expectedSecond.$next), $case.' : le second adhérent n\'apprend pas ce que devient ce panier');

			$this->assertFalse(str_contains($mails[self::INES] ?? $from, $from), $case.' : l\'e-mail d\'Inès nomme le panier d\'une autre personne');

			$this->restoreDates([$eDistribution], '0');

		}

	}

	public function testTheSecondMemberIsNotToldOfAnotherTurn(): void {

		[$eSubscription, $eCustomerSecond] = $this->sharedScene(Subscription::ALTERNATE);

		if($eSubscription === NULL) {
			return;
		}

		$eSubscriptionRead = Subscription::model()->select(Subscription::getSelection())->whereId($eSubscription['id'])->get();
		SubscriptionDistributionLib::fillPickupDates(new \Collection([$eSubscriptionRead]));

		$position = array_find([3, 4], fn(int $position) => $eSubscriptionRead->getPickupCustomers($this->getDeliveryDate($this->nth($this->cDistribution, $position)))->offsetExists($eCustomerSecond['id']) === FALSE);
		$eDistribution = $this->nth($this->cDistribution, $position);

		SubscriptionDistributionLib::absent($this->lineOf($eSubscription, $this->nth($this->cDistribution, $position - 1)), ['postponedTo' => (string)$eDistribution['id']]);

		// De permanence ce jour-là, Léa reçoit l'e-mail sans que ce soit son tour de retirer
		$this->volunteer($eDistribution, $eCustomerSecond);

		$mails = $this->restoredMails($eDistribution);

		$this->assertTrue(str_contains($mails[self::CAMILLE] ?? '', 'Votre panier du '), 'témoin : le titulaire n\'apprend pas que ce panier ne revient pas');
		$this->assertTrue(str_contains($mails[self::LEA] ?? '', 'Votre permanence a de nouveau lieu.'), 'témoin : Léa n\'est pas prévenue de sa permanence');
		$this->assertFalse(str_contains($mails[self::LEA] ?? '', 'panier du '), 'l\'e-mail nomme à Léa un panier que l\'autre adhérente retirait');

	}

	public function testThePanelClosesOnceTheDateIsBack(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 3);

		$this->cancelDates([$eDistribution], '0');

		$this->connect($this->userProducer);
		$this->assertEquals(\NotExistsAction::class, $this->executePage('amap/distribution:restoreCollection', ['ids' => [$eDistribution['id']]], 'GET')[0], 'le producteur ouvre le panneau du bureau');

		// Le référent d'un producteur entre dans l'AMAP sans tenir son bureau. Sans `build()`, qui veut sa fiche d'adhérent
		$this->connect(self::USER);
		ReferentLib::create(new Referent(['producer' => $this->eContract['producer'], 'user' => $this->getUser($this->userEmployee)]));
		$this->forgetSeed();

		$this->connect($this->userEmployee);
		$this->assertEquals([\NotAllowedAction::class, 'canRestore'], $this->executePage('amap/distribution:restoreCollection', ['ids' => [$eDistribution['id']]], 'GET'), 'un référent ouvre le panneau du bureau');

		$this->restoreDates([$eDistribution], '0');

		$this->connect(self::USER);
		$this->assertEquals(\RedirectAction::class, $this->executePage('amap/distribution:restoreCollection', ['ids' => [$eDistribution['id']]], 'GET')[0], 'le panneau s\'ouvre sur une distribution déjà rétablie');

		// Le panneau ouvert par son adresse n'a pas d'écran dessous à recharger
		$this->cancelDates([$eDistribution], '0');
		$this->connect(self::USER);
		$this->assertEquals(
			DistributionUi::urlList($this->getStructure($this->amap), success: 'amap\Distribution::restored'),
			$this->redirect($this->executePageAction('amap/distribution:doRestoreCollection', ['ids' => [$eDistribution['id']], 'origin' => 'list']))[1],
			'le rétablissement en page entière ne mène pas à la liste'
		);

	}

	/**
	 * Le contrat de Camille, partagé avec Léa, et celui d'Inès, sur un contrat qui reporte les absences.
	 *
	 * @return array{?Subscription, \selling\Customer}
	 */
	private function sharedScene(string $pickup): array {

		if($this->orderScene() === FALSE) {
			return [NULL, new \selling\Customer()];
		}

		$this->expectRefusedMail();

		$this->tune($this->eContract, ['absence' => Contract::POSTPONE]);

		$this->member('Ines', new \user\User(), self::INES);
		$eSubscription = $this->member('Camille', new \user\User(), self::CAMILLE);
		$eCustomerSecond = $this->customer($this->getStructure($this->amap), 'Lea', email: self::LEA);

		$this->connect($this->userProducer);
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscription:doUpdateSecond', [
			'id' => $eSubscription['id'],
			'customerSecond' => $eCustomerSecond['id'],
			'secondPickup' => $pickup
		]), 'témoin : le second adhérent n\'est pas désigné');

		return [$eSubscription, $eCustomerSecond];

	}

	/** Le jour d'une distribution au milieu d'une phrase */
	private function dayOf(Distribution $eDistribution): string {
		return lcfirst(DistributionUi::getDistributionTitle($eDistribution));
	}

	/** @param Distribution[] $distributions */
	private function cancelDates(array $distributions, string $notify): void {

		$this->connect(self::USER);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/distribution:doCancelCollection', [
			'ids' => array_map(fn(Distribution $eDistribution) => $eDistribution['id'], $distributions),
			'notify' => $notify
		]), 'témoin : la distribution ne s\'annule pas');

	}

	/** @param Distribution[] $distributions */
	private function restoreDates(array $distributions, ?string $notify): void {

		$this->connect(self::USER);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/distribution:doRestoreCollection', [
			'ids' => array_map(fn(Distribution $eDistribution) => $eDistribution['id'], $distributions)
		] + ($notify === NULL ? [] : ['notify' => $notify])), 'la distribution ne se rétablit pas');

	}

	/** @param Distribution[] $distributions */
	private function panel(array $distributions): \stdClass {

		$this->connect(self::USER);

		return $this->viewData('amap/distribution:restoreCollection', ['ids' => array_map(fn(Distribution $eDistribution) => $eDistribution['id'], $distributions)]);

	}

	private function render(\stdClass $data): string {
		return new DistributionUi()->restoreCollection($data->c, $data->cSubscriptionDistributionLeft, $data->cCustomerNotified, $data->cProducerNotified, $data->cCustomerUnreachable, $data->cCustomerOrderNotified, $data->notify, $data->origin)->body;
	}

	/** La valeur du choix coché du panneau */
	private function checkedOf(string $html): array {

		$values = [];

		foreach(\Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('input[name="notify"][checked]') as $input) {
			$values[] = $input->getAttribute('value');
		}

		return $values;

	}

	/** Ce que le rétablissement écrirait pour cette date annulée, par destinataire */
	private function restoredMails(Distribution $eDistribution): array {

		$this->cancelDates([$eDistribution], '0');

		$c = DistributionLib::getByIds([$eDistribution['id']], index: 'id');

		DistributionLib::fillNotifiedRestored($c);

		$texts = [];

		foreach(DistributionLib::getRestoredMails(\structure\StructureLib::getById($this->amap), $c->first()) as [$to, , [, $text]]) {
			$texts[$to] = $this->flatten($text);
		}

		return $texts;

	}

	private function lineOf(Subscription $eSubscription, Distribution $eDistribution): SubscriptionDistribution {

		return SubscriptionDistribution::model()
			->select(SubscriptionDistribution::getSelection())
			->whereSubscription($eSubscription)
			->whereDistribution($eDistribution)
			->get();

	}

	private function volunteer(Distribution $eDistribution, \selling\Customer $eCustomer): void {

		$eDuty = new Duty([
			'distribution' => $eDistribution,
			'name' => 'zzTest accueil',
			'places' => 1
		]);

		DutyLib::create($eDuty);

		$eVolunteer = VolunteerLib::getNew(DutyLib::getById($eDuty['id']));
		$eVolunteer['customer'] = $eCustomer;

		VolunteerLib::create($eVolunteer);

	}

	private function lastMail(): int {
		return (int)\mail\Email::model()->select(['id' => new \Sql('MAX(id)', 'int')])->get()['id'];
	}

	/** Le texte des e-mails enregistrés pendant le geste, par destinataire */
	private function mailsOf(\Closure $gesture): array {

		$last = $this->lastMail();

		$gesture();

		$texts = \mail\Email::model()
			->select(['to', 'text'])
			->where('id', '>', $last)
			->getCollection()
			->getColumn('text', 'to');

		ksort($texts);

		return array_map(fn(string $text) => $this->flatten($text), $texts);

	}

}
?>
