<?php
namespace amap;

require_once __DIR__.'/../../../base/mail/test/RefusedMailFixture.php';
require_once __DIR__.'/BalanceFixture.t.php';

/**
 * L'absence d'un panier que deux personnes partagent se pose en sachant qui d'autre elle touche, et l'autre l'apprend.
 *
 * Ce qui s'y prouve :
 *
 * 1. « l'un ou l'autre » : chacun des deux lit que l'autre n'aura pas le panier non plus, et le producteur lit les
 *    deux noms, quand le panneau ne nommait que le titulaire ;
 * 2. « en alternance » : les dates d'accueil disent qui les retire, un report pouvant donner le panier à l'autre ;
 * 3. « en alternance », au tour du second, le producteur lit son nom, le panneau ne portant que celui du titulaire ;
 * 4. un panier que personne ne partage ne nomme personne ;
 * 5. les deux panneaux de pose, celui d'une date et celui du bouton, disent la même chose ;
 * 6. une absence posée ou annulée s'écrit à l'autre adhérent, qui venait chercher un panier absent, et jamais à celui
 *    qui fait le geste ;
 * 7. en alternance, elle s'écrit à qui retire à la date quittée ou à la date d'accueil, et à personne d'autre ;
 * 8. le geste du producteur ou de l'AMAP s'écrit aux deux, en nommant qui l'a fait ;
 * 9. rien ne part d'un panier que personne ne partage, d'un geste refusé, ni vers une fiche sans adresse ;
 * 10. les panneaux nomment avant le geste ceux que l'e-mail prévient à coup sûr, et personne quand cela dépend de la
 *     date d'accueil.
 *
 * Décor : `BalanceFixtureTest`, la saison figée en juin.
 *
 * Lancement : dev/test package=amap file=AbsenceShared
 */
class AbsenceSharedTest extends BalanceFixtureTest {

	use \mail\RefusedMailFixture;

	const HOLDER = 'zztest.partage.joachim@example.org';
	const SECOND = 'zztest.partage.clarisse@example.org';

	private \user\User $userHolder;
	private \user\User $userSecond;

	private array $devSendOnly = [];

	public function setUp(): void {

		parent::setUp();

		// Un e-mail ne s'enregistre en dev que pour une adresse de cette liste, puis il part chez le fournisseur : le
		// réseau est fermé, comme dans `MembershipRequestCollectionTest`.
		$this->devSendOnly = \mail\MailSetting::$devSendOnly;
		\mail\MailSetting::$devSendOnly = [self::HOLDER, self::SECOND];
		\util\CurlLib::setLocked(TRUE);

	}

	public function tearDown(): void {

		\util\CurlLib::setLocked(FALSE);
		\mail\MailSetting::$devSendOnly = $this->devSendOnly;

		parent::tearDown();

	}

	public function testTheOtherIsNamedWhenEitherPicksUp(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->sharedScene(Subscription::EITHER);

		$eDistribution = $this->nth($cDistribution, 1);

		$sentenceHolder = 'Vous partagez ce panier avec '.$this->nameOf($eSubscription['customerSecond']).', qui ne pourra pas non plus le retirer ce jour-là.';
		$sentenceSecond = 'Vous partagez ce panier avec '.$this->nameOf($eSubscription['customer']).', qui ne pourra pas non plus le retirer ce jour-là.';
		$sentenceProducer = $this->nameOf($eSubscription['customer']).' partage ce panier avec '.$this->nameOf($eSubscription['customerSecond']).', qui ne pourra pas non plus le retirer ce jour-là.';

		$this->connect($this->userHolder['id']);
		$this->assertEquals([TRUE, TRUE], $this->says($eSubscription, $eDistribution, $sentenceHolder), 'le titulaire ne lit pas que le second n\'aura pas le panier');

		$this->connect($this->userSecond['id']);
		$this->assertEquals([TRUE, TRUE], $this->says($eSubscription, $eDistribution, $sentenceSecond), 'le second ne lit pas que le titulaire n\'aura pas le panier');

		$this->connect($this->userProducer);
		$this->assertEquals([TRUE, TRUE], $this->says($eSubscription, $eDistribution, $sentenceProducer), 'le producteur ne lit pas que l\'absence touche deux personnes');

	}

	public function testTheAlternateHostSaysWhoPicksUp(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->sharedScene(Subscription::ALTERNATE);

		SubscriptionDistributionLib::fillPickupDates(new \Collection([$eSubscription['id'] => $eSubscription]));

		$isSecond = fn(int $position): bool => $eSubscription->getPickupCustomers($this->getDeliveryDate($this->nth($cDistribution, $position)))->offsetExists($eSubscription['customerSecond']['id']);

		$this->assertEquals([FALSE, TRUE, FALSE], [$isSecond(2), $isSecond(3), $isSecond(4)], 'témoin : le titulaire retire les dates 2 et 4, le second la 3');

		$second = $this->nameOf($eSubscription['customerSecond']);
		$partner = 'Vous partagez ce panier avec';

		$this->connect($this->userHolder['id']);

		$panel = $this->readPanel($eSubscription, $this->nth($cDistribution, 2));

		$this->assertEquals('pour '.$second, $this->hostOf($panel, $this->nth($cDistribution, 3)), 'le report ne dit pas qu\'il donne le panier au second');
		$this->assertEquals('pour vous', $this->hostOf($panel, $this->nth($cDistribution, 4)), 'le report ne dit pas que le panier reste au titulaire');
		$this->assertFalse(str_contains($panel, $partner), 'au tour du titulaire, le second n\'est pas privé du panier');

		// Le sous-titre porte déjà le titulaire : au tour du second, le producteur ne le lisait nulle part.
		$sentence = 'Ce jour-là, c\'est à '.$second.' de retirer le panier.';

		$this->connect($this->userProducer);

		$this->assertTrue(str_contains($this->readPanel($eSubscription, $this->nth($cDistribution, 3)), $sentence), 'le producteur ne lit pas que l\'absence touche le second');

		$panel = $this->readPanel($eSubscription, $this->nth($cDistribution, 2));

		$this->assertFalse(str_contains($panel, 'Ce jour-là, c\'est à'), 'au tour du titulaire, le producteur relit un nom que le sous-titre porte déjà');
		$this->assertEquals('pour '.$this->nameOf($eSubscription['customer']), $this->hostOf($panel, $this->nth($cDistribution, 4)), 'le producteur ne lit pas qui retire la date d\'accueil');

		$this->assertEquals('pour '.$second, $this->hostOf($this->readPanelNew($eSubscription), $this->nth($cDistribution, 3)), 'le panneau du bouton ne dit pas à qui chaque date revient');

	}

	public function testAPosedAbsenceIsWrittenToTheOther(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		[$eSubscription, $cDistribution] = $this->sharedScene(Subscription::EITHER);

		$eDistribution = $this->nth($cDistribution, 1);
		$eDistributionHost = $this->nth($cDistribution, 3);

		$this->connect($this->userHolder['id']);

		$mails = $this->mailsOf(fn() => $this->playGesture('doAbsent', $eSubscription, $eDistribution, $eDistributionHost));

		$this->assertEquals([self::SECOND], array_keys($mails), 'l\'absence posée ne s\'écrit pas au second adhérent seul');
		$this->assertTrue(str_contains($mails[self::SECOND], $this->nameOf($eSubscription['customer']).' a posé une absence pour le '.$this->dayOf($eDistribution).' sur le panier du contrat '.$eSubscription['contract']['name'].' que vous partagez.'), 'l\'e-mail ne dit pas qui a posé l\'absence, ni sur quel contrat : '.$mails[self::SECOND]);
		$this->assertTrue(str_contains($mails[self::SECOND], 'Le panier est reporté au '.$this->dayOf($eDistributionHost).'.'), 'l\'e-mail ne dit pas où le panier est reporté');
		$this->assertTrue(str_contains($mails[self::SECOND], 'date='.$this->getDeliveryDate($eDistributionHost)), 'le bouton ne mène pas à la date d\'accueil');
		$this->assertFalse(str_contains($mails[self::SECOND], '€'), 'le second adhérent lit un montant');
		$this->assertFalse(str_contains($mails[self::SECOND], 'Ce jour-là, c\'est à'), 'sans alternance, l\'e-mail désigne une seule personne');

		$this->connect($this->userSecond['id']);

		$mails = $this->mailsOf(fn() => $this->playGesture('doKeep', $eSubscription, $eDistribution));

		$this->assertEquals([self::HOLDER], array_keys($mails), 'l\'absence annulée ne s\'écrit pas au titulaire seul');
		$this->assertTrue(str_contains($mails[self::HOLDER], $this->nameOf($eSubscription['customerSecond']).' a annulé l\'absence du '.$this->dayOf($eDistribution).' sur le panier du contrat '.$eSubscription['contract']['name'].' que vous partagez.'), 'l\'e-mail ne dit pas qui a annulé l\'absence, ni sur quel contrat : '.$mails[self::HOLDER]);
		$this->assertTrue(str_contains($mails[self::HOLDER], 'Le panier reporté au '.$this->dayOf($eDistributionHost).' revient au '.$this->dayOf($eDistribution).'.'), 'l\'e-mail ne dit pas où le panier revient');
		$this->assertTrue(str_contains($mails[self::HOLDER], 'date='.$this->getDeliveryDate($eDistribution)), 'le bouton ne mène pas à la date retrouvée');

	}

	public function testAnAlternateAbsenceIsWrittenToWhosePickupChanges(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		[$eSubscription, $cDistribution] = $this->sharedScene(Subscription::ALTERNATE);

		[$cDistributionHolder, $cDistributionSecond] = $this->turns($eSubscription, $cDistribution);

		$this->connect($this->userHolder['id']);

		$mails = $this->mailsOf(fn() => $this->playGesture('doAbsent', $eSubscription, $cDistributionHolder[0], $cDistributionHolder[1]));
		$this->assertEquals([], $mails, 'un report d\'un tour du titulaire à un autre s\'écrit au second');

		$mails = $this->mailsOf(fn() => $this->playGesture('doKeep', $eSubscription, $cDistributionHolder[0]));
		$this->assertEquals([], $mails, 'l\'annulation entre deux tours du titulaire s\'écrit au second');

		$mails = $this->mailsOf(fn() => $this->playGesture('doAbsent', $eSubscription, $cDistributionHolder[0], $cDistributionSecond[1]));
		$this->assertEquals([self::SECOND], array_keys($mails), 'un report au tour du second ne lui est pas écrit');
		$this->assertTrue(str_contains($mails[self::SECOND], 'Ce jour-là, c\'est à vous de le retirer.'), 'le second ne lit pas que le panier reporté lui revient');

		$this->connect($this->userProducer);

		$mails = $this->mailsOf(fn() => $this->playGesture('doKeep', $eSubscription, $cDistributionHolder[0]));
		$this->assertEquals([self::SECOND, self::HOLDER], array_keys($mails), 'l\'annulation du producteur ne s\'écrit pas aux deux');
		$this->assertTrue(str_contains($mails[self::SECOND], 'Ce jour-là, c\'est à '.$this->nameOf($eSubscription['customer']).' de le retirer.'), 'le second ne lit pas que le panier revient au titulaire');
		$this->assertTrue(str_contains($mails[self::SECOND], 'date='.$this->getDeliveryDate($cDistributionSecond[1])), 'le bouton du second mène à une date où il ne retire rien');
		$this->assertTrue(str_contains($mails[self::HOLDER], 'Ce jour-là, c\'est à vous de le retirer.'), 'le titulaire ne lit pas que le panier lui revient');

	}

	public function testAGestureOfTheProducerIsWrittenToBoth(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		[$eSubscription, $cDistribution] = $this->sharedScene(Subscription::EITHER);

		$this->tune($eSubscription['contract'], ['absence' => Contract::DEDUCT]);

		$eDistribution = $this->nth($cDistribution, 1);
		$partner = $this->nameOf($eSubscription['customerSecond']);

		$this->connect($this->userProducer);

		$mails = $this->mailsOf(fn() => $this->playGesture('doAbsent', $eSubscription, $eDistribution));

		$this->assertEquals([self::SECOND, self::HOLDER], array_keys($mails), 'l\'absence posée par le producteur ne s\'écrit pas aux deux');
		$this->assertTrue(str_contains($mails[self::HOLDER], $this->getStructure($this->structureFirst)['name'].' a posé une absence pour le '.$this->dayOf($eDistribution).' sur le panier du contrat '.$eSubscription['contract']['name'].' que vous partagez avec '.$partner.'.'), 'le titulaire ne lit pas que le producteur a posé l\'absence : '.$mails[self::HOLDER]);
		$this->assertTrue(str_contains($mails[self::HOLDER], 'Vous n\'avez pas à retirer ce panier ce jour-là.'), 'le titulaire ne lit pas qu\'il n\'a rien à retirer');

		$eSubscriptionDistribution = $this->lineOf($eSubscription, $eDistribution);

		// Le référent agit pour l'AMAP : ni l'un des deux adhérents, ni un membre de la structure productrice.
		$this->connect($this->userEmployee);
		$this->assertFalse($eSubscriptionDistribution['subscription']['contract']['producer']['producer']->canManage(), 'témoin : le compte gère la structure productrice');

		$eStructureAmap = $this->getStructure($this->amap);
		$mails = SubscriptionDistributionLib::getSharedMails($eStructureAmap, $eSubscriptionDistribution, new Distribution(), SubscriptionDistribution::KEPT);

		$this->assertEquals(2, count($mails), 'l\'annulation du référent ne s\'écrit pas aux deux');
		$this->assertTrue(str_contains($this->flatten($mails[0][1][1]), $eStructureAmap['name'].' a annulé l\'absence du '), 'l\'e-mail ne dit pas que l\'AMAP a annulé l\'absence');
		$this->assertTrue(str_contains($this->flatten($mails[0][1][1]), 'Le panier est de nouveau prévu ce jour-là.'), 'l\'e-mail ne dit pas que le panier est rétabli');

	}

	public function testNothingIsWrittenWhenNobodyElseIsConcerned(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->sharedScene(NULL);

		$this->connect($this->userProducer);

		$this->assertEquals([], $this->mailsOf(fn() => $this->playGesture('doAbsent', $eSubscription, $this->nth($cDistribution, 1), $this->nth($cDistribution, 2))), 'l\'absence d\'un panier que personne ne partage s\'écrit');
		$this->assertEquals(SubscriptionDistribution::ABSENT, $this->lineOf($eSubscription, $this->nth($cDistribution, 1))['status'], 'témoin : l\'absence n\'est pas posée');

	}

	public function testARefusalAndAMissingAddressWriteNothing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->sharedScene(Subscription::EITHER);

		$this->connect($this->userHolder['id']);

		$this->assertEquals([], $this->mailsOf(fn() => $this->executePage('amap/subscriptionDistribution:doAbsent', ['id' => $this->lineOf($eSubscription, $this->nth($cDistribution, 1))['id'], 'postponedTo' => ''])), 'une absence refusée faute de date d\'accueil s\'écrit');

		\selling\Customer::model()->update($eSubscription['customerSecond'], ['email' => NULL]);

		$this->assertEquals([], $this->mailsOf(fn() => $this->playGesture('doAbsent', $eSubscription, $this->nth($cDistribution, 1), $this->nth($cDistribution, 2))), 'une fiche sans adresse reçoit un e-mail');

	}

	public function testThePanelsNameWhoIsWritten(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		[$eSubscription, $cDistribution] = $this->sharedScene(Subscription::EITHER);

		$eDistribution = $this->nth($cDistribution, 1);
		$holder = $this->nameOf($eSubscription['customer']);
		$second = $this->nameOf($eSubscription['customerSecond']);

		$this->connect($this->userHolder['id']);
		$this->assertEquals([TRUE, TRUE], $this->says($eSubscription, $eDistribution, $second.' reçoit un e-mail.'), 'le titulaire ne lit pas que le second est prévenu');

		$this->playGesture('doAbsent', $eSubscription, $eDistribution, $this->nth($cDistribution, 3));
		$this->assertTrue(str_contains($this->readPanelKeep($eSubscription, $eDistribution), $second.' reçoit un e-mail.'), 'le panneau qui annule l\'absence ne dit pas qui est prévenu');
		$this->playGesture('doKeep', $eSubscription, $eDistribution);

		$this->connect($this->userProducer);
		$this->assertEquals([TRUE, TRUE], $this->says($eSubscription, $eDistribution, $holder.' et '.$second.' reçoivent un e-mail.'), 'le producteur ne lit pas que les deux sont prévenus');

		\selling\Customer::model()->update($eSubscription['customerSecond'], ['email' => NULL]);
		$this->assertEquals([TRUE, TRUE], $this->says($eSubscription, $eDistribution, $holder.' reçoit un e-mail.'), 'une fiche sans adresse est dite prévenue');

	}

	public function testAnAlternatePanelNamesOnlyWhoIsCertain(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		[$eSubscription, $cDistribution] = $this->sharedScene(Subscription::ALTERNATE);

		[$cDistributionHolder, $cDistributionSecond] = $this->turns($eSubscription, $cDistribution);

		$second = $this->nameOf($eSubscription['customerSecond']);

		$this->connect($this->userHolder['id']);
		$this->assertEquals([FALSE, FALSE], $this->says($eSubscription, $cDistributionHolder[0], 'un e-mail'), 'à son tour, le titulaire lit un prévenu que la date d\'accueil n\'a pas encore désigné');

		$this->playGesture('doAbsent', $eSubscription, $cDistributionHolder[0], $cDistributionSecond[1]);
		$this->assertTrue(str_contains($this->readPanelKeep($eSubscription, $cDistributionHolder[0]), $second.' reçoit un e-mail.'), 'le panneau d\'annulation tait le second, qui perd le panier reporté à son tour');

		$this->connect($this->userProducer);
		$this->assertEquals([TRUE, FALSE], $this->says($eSubscription, $cDistributionSecond[0], $second.' reçoit un e-mail.'), 'le producteur ne lit pas au panneau de la date que le second est prévenu, ou le lit avant de choisir la date');

	}

	public function testAnUnsharedBasketNamesNobody(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->sharedScene(NULL);

		$eDistribution = $this->nth($cDistribution, 1);

		$this->connect($this->userHolder['id']);

		$panel = $this->readPanel($eSubscription, $eDistribution);

		$this->assertTrue(str_contains($panel, 'type="submit"'), 'témoin : le panneau propose la pose');
		$this->assertEquals('', $this->hostOf($panel, $this->nth($cDistribution, 2)), 'une date d\'accueil dit à qui elle revient sans partage');
		$this->assertEquals([FALSE, FALSE], $this->says($eSubscription, $eDistribution, 'partage'), 'un panier sans second adhérent parle de partage');
		$this->assertEquals([FALSE, FALSE], $this->says($eSubscription, $eDistribution, 'un e-mail'), 'un panier que personne ne partage annonce un e-mail');

	}

	/** Une souscription à report, tenue par Joachim et, `$secondPickup` posé, partagée avec Clarisse. */
	private function sharedScene(?string $secondPickup): array {

		$this->connect(self::USER);
		$this->setClock('2026-06-01 10:00:00');

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(6);

		$this->tune($eContract, ['absence' => Contract::POSTPONE, 'absenceDelay' => 0]);

		$this->userHolder = $this->createUser(self::HOLDER, 'Joachim');
		$this->userSecond = $this->createUser(self::SECOND, 'Clarisse');

		$eCustomer = $this->customer($eStructureAmap, 'Joachim', $this->userHolder, self::HOLDER);
		$eCustomerSecond = $this->customer($eStructureAmap, 'Clarisse', $this->userSecond, self::SECOND);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		if($secondPickup !== NULL) {

			$this->connect($this->userProducer);

			$this->assertEquals(
				[\ReloadAction::class, NULL],
				$this->executePage('amap/subscription:doUpdateSecond', ['id' => $eSubscription['id'], 'customerSecond' => $eCustomerSecond['id'], 'secondPickup' => $secondPickup]),
				'le producteur ne désigne pas le second adhérent'
			);

		}

		return [SubscriptionLib::getById($eSubscription['id']), $cDistribution];

	}

	/** Les e-mails qu'un geste envoie, leur texte par adresse. */
	private function mailsOf(\Closure $gesture): array {

		$last = (int)\mail\Email::model()->select(['id' => new \Sql('MAX(id)', 'int')])->get()['id'];

		$gesture();

		$texts = \mail\Email::model()
			->select(['to', 'text'])
			->where('id', '>', $last)
			->getCollection()
			->getColumn('text', 'to');

		ksort($texts);

		return array_map(fn(string $text) => $this->flatten($text), $texts);

	}

	private function playGesture(string $gesture, Subscription $eSubscription, Distribution $eDistribution, Distribution $eDistributionHost = new Distribution()): void {

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionDistribution:'.$gesture, [
			'id' => $this->lineOf($eSubscription, $eDistribution)['id'],
			'postponedTo' => $eDistributionHost->empty() ? '' : (string)$eDistributionHost['id']
		]), 'témoin : le geste '.$gesture.' est refusé');

	}

	/** Les dates du titulaire, puis celles du second, dans l'ordre. */
	private function turns(Subscription $eSubscription, \Collection $cDistribution): array {

		SubscriptionDistributionLib::fillPickupDates(new \Collection([$eSubscription['id'] => $eSubscription]));

		$cDistributionHolder = new \Collection();
		$cDistributionSecond = new \Collection();

		foreach($cDistribution as $eDistribution) {

			if($eSubscription->getPickupCustomers($this->getDeliveryDate($eDistribution))->offsetExists($eSubscription['customer']['id'])) {
				$cDistributionHolder[] = $eDistribution;
			} else {
				$cDistributionSecond[] = $eDistribution;
			}

		}

		return [$cDistributionHolder, $cDistributionSecond];

	}

	private function lineOf(Subscription $eSubscription, Distribution $eDistribution): SubscriptionDistribution {

		return SubscriptionDistribution::model()
			->select(SubscriptionDistribution::getSelection())
			->whereSubscription($eSubscription)
			->whereDistribution($eDistribution)
			->get();

	}

	private function dayOf(Distribution $eDistribution): string {
		return lcfirst(DistributionUi::getDistributionTitle(DistributionLib::getById($eDistribution['id'])->merge(['withYear' => FALSE])));
	}

	private function nameOf(\selling\Customer $eCustomer): string {
		return \selling\CustomerLib::getById($eCustomer['id'])->getName();
	}

	/** La phrase est au panneau de la date, puis à celui du bouton. */
	private function says(Subscription $eSubscription, Distribution $eDistribution, string $sentence): array {

		return [
			str_contains($this->flatten($this->readPanel($eSubscription, $eDistribution)), $sentence),
			str_contains($this->flatten($this->readPanelNew($eSubscription)), $sentence)
		];

	}

	/** À qui l'option d'une date dit qu'elle revient, `''` quand elle ne le dit pas. */
	private function hostOf(string $panel, Distribution $eDistribution): string {

		if(preg_match('/<option[^>]*value="'.$eDistribution['id'].'"[^>]*>([^<]*)</', $panel, $matches) !== 1) {
			return 'absente';
		}

		return explode(' · ', $matches[1])[1] ?? '';

	}

	private function readPanel(Subscription $eSubscription, Distribution $eDistribution): string {

		$eSubscriptionDistribution = SubscriptionDistribution::model()
			->select('id')
			->whereSubscription($eSubscription)
			->whereDistribution($eDistribution)
			->get();

		$data = $this->viewData('amap/subscriptionDistribution:absent', ['id' => $eSubscriptionDistribution['id']]);

		return html_entity_decode(new SubscriptionDistributionUi()->absent($data->e, $data->absencesAllowed, $data->absencesLeft, $data->amountDeducted, $data->forOther, $data->dutyMode)->body, ENT_QUOTES);

	}

	private function readPanelKeep(Subscription $eSubscription, Distribution $eDistribution): string {

		$data = $this->viewData('amap/subscriptionDistribution:keep', ['id' => $this->lineOf($eSubscription, $eDistribution)['id']]);

		return $this->flatten(html_entity_decode(new SubscriptionDistributionUi()->keep($data->e)->body, ENT_QUOTES));

	}

	private function readPanelNew(Subscription $eSubscription): string {

		$data = $this->viewData('amap/subscriptionDistribution:absentNew', ['id' => $eSubscription['id']]);

		return html_entity_decode(new SubscriptionDistributionUi()->absentNew($data->eSubscriptionDistribution, $data->refusal, $data->absencesAllowed, $data->absencesLeft, $data->forOther, $data->dutyMode)->body, ENT_QUOTES);

	}

}
?>
