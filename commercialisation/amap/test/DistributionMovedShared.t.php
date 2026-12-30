<?php
namespace amap;

/**
 * Qui le changement d'une distribution prévient (`DistributionLib::fillNotifiedMoved()`) : les personnes qui s'y
 * rendront ce jour-là, et non le seul titulaire du panier. Le jour, le lieu et le créneau suivent la même règle.
 *
 * Ce qui s'y prouve :
 * 1. un panier partagé en alternance prévient celui dont c'est le tour, le titulaire à une date, le second à la
 *    suivante, et le panneau n'en compte qu'un ;
 * 2. une distribution déplacée d'un jour garde son tour, et prévient toujours le second ;
 * 3. un panier que l'un ou l'autre retire prévient les deux ;
 * 4. celui dont c'est le tour et qui n'a pas d'adresse est nommé sous la question ;
 * 5. l'adhérent sorti de l'AMAP qui garde ses paniers est prévenu, avec un lien vers la page qui lui reste ;
 * 6. la personne inscrite à une permanence est prévenue sans panier, et lit que sa permanence est maintenue ;
 *    sans adresse, elle est nommée sous la question ; sortie de l'AMAP, elle n'est plus prévenue. L'annulation
 *    compte les mêmes, moins celles sans adresse ;
 * 7. un panier et une permanence le même jour font un seul e-mail, qui dit les deux ;
 * 8. la question se pose pour une distribution où personne n'a de panier et où quelqu'un est de permanence,
 *    et son déplacement nomme le jour quitté ;
 * 9. le créneau de plusieurs distributions n'écrit à chacun que ses propres dates, et compte ses permanences ;
 * 10. un panier à une date et une permanence à une autre font un seul e-mail, qui dit les deux.
 *
 * Décor : `SubscriptionFixtureTest`, Agathe titulaire et Basile second adhérent d'un contrat de huit semaines.
 *
 * Lancement : dev/test package=amap file=DistributionMovedShared
 */
class DistributionMovedSharedTest extends SubscriptionFixtureTest {

	private const string HOLDER = 'zztest.agathe@example.org';
	private const string SECOND = 'zztest.basile@example.org';
	private const string VOLUNTEER = 'zztest.vera@example.org';

	private \structure\Structure $sceneAmap;

	public function testAnAlternatedBasketWritesToWhoseTurnItIs(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution] = $this->sharedScene(Subscription::ALTERNATE);

		$this->assertEquals([self::HOLDER], array_keys($this->mails($this->nth($cDistribution, 0), $this->slot())), 'le tour d\'Agathe ne prévient pas Agathe seule');
		$this->assertEquals([self::SECOND], array_keys($this->mails($this->nth($cDistribution, 1), $this->slot())), 'le tour de Basile ne prévient pas Basile seul');

		$this->assertTrue(str_contains($this->question($this->nth($cDistribution, 1)), 'Prévenir l\'adhérent et le producteur par e-mail'), 'le panneau ne compte pas le seul adhérent dont c\'est le tour');

	}

	public function testADateMovedByOneDayKeepsItsTurn(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution] = $this->sharedScene(Subscription::ALTERNATE);

		$dayAfter = new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 1)))->modify('+1 day')->format('Y-m-d');

		$this->assertEquals([self::SECOND], array_keys($this->mails($this->nth($cDistribution, 1), ['deliveryDate' => $dayAfter])), 'la distribution déplacée d\'un jour change de tour');

	}

	public function testABasketEitherOfThemPicksUpWritesToBoth(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution] = $this->sharedScene(Subscription::EITHER);

		$mails = $this->mails($this->nth($cDistribution, 1), $this->slot());

		$this->assertEquals([self::HOLDER, self::SECOND], array_keys($mails), 'l\'un des deux adhérents n\'est pas prévenu');
		$this->assertTrue(str_contains($mails[self::SECOND], 'Bonjour Basile') and str_contains($mails[self::SECOND], 'Vos produits vous y attendent'), 'Basile ne lit pas l\'e-mail d\'un adhérent : '.$mails[self::SECOND]);

		$this->assertTrue(str_contains($this->question($this->nth($cDistribution, 1)), 'Prévenir les 2 adhérents et le producteur par e-mail'), 'le panneau ne compte pas les deux adhérents');

	}

	public function testTheOneWhoseTurnItIsWithoutAddressIsNamed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution] = $this->sharedScene(Subscription::ALTERNATE, emailSecond: '');

		$this->assertFalse(str_contains($this->question($this->nth($cDistribution, 0)), 'Basile'), 'Basile est nommé à la date d\'Agathe');
		$this->assertTrue(str_contains($this->question($this->nth($cDistribution, 1)), 'Basile'), 'Basile, sans adresse, n\'est pas nommé à sa date');

	}

	public function testAMemberGoneWithBasketsLeftIsTold(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->startScene();

		$eCustomer = $this->customer($eStructureAmap, 'Agathe', email: self::HOLDER);

		$this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		// Dispense de `build()` : la sortie qui garde ses paniers se prouve dans `HomeRetiredSpaceTest`.
		\selling\Customer::model()->update($eCustomer, ['status' => \selling\Customer::INACTIVE]);

		$mails = $this->mails($this->nth($cDistribution, 1), $this->slot());

		$this->assertEquals([self::HOLDER], array_keys($mails), 'l\'adhérente sortie, qui garde son panier, n\'est pas prévenue');
		$this->assertTrue(str_contains($mails[self::HOLDER], HomeUi::urlDistribution($eStructureAmap, $this->getDeliveryDate($this->nth($cDistribution, 1)), TRUE)), 'son bouton mène à un onglet qu\'elle n\'a plus : '.$mails[self::HOLDER]);

	}

	public function testAVolunteerIsToldWithOrWithoutABasket(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution, $eCustomer] = $this->sharedScene(Subscription::ALTERNATE);

		$eDistribution = $this->nth($cDistribution, 0);
		$eDuty = $this->duty($eDistribution);

		$eCustomerVolunteer = $this->customer($this->sceneAmap, 'Vera', email: self::VOLUNTEER);

		$this->signup($eDuty, $eCustomerVolunteer);
		$this->signup($eDuty, $eCustomer);

		$mails = $this->mails($eDistribution, $this->slot());

		$this->assertEquals([self::HOLDER, self::VOLUNTEER], array_keys($mails), 'la permanence de Vera ne la prévient pas, ou celle d\'Agathe lui écrit deux fois');

		$this->assertTrue(str_contains($mails[self::VOLUNTEER], 'Votre permanence est maintenue.') and str_contains($mails[self::VOLUNTEER], 'Vos produits') === FALSE, 'Vera, sans panier, ne lit pas sa seule permanence : '.$mails[self::VOLUNTEER]);
		$this->assertTrue(str_contains($mails[self::VOLUNTEER], 'parce que vous êtes de permanence à cette distribution') and str_contains($mails[self::VOLUNTEER], HomeUi::urlSpace($this->sceneAmap, 'duty')), 'l\'e-mail de Vera ne dit pas pourquoi elle le reçoit, ou n\'ouvre pas ses permanences : '.$mails[self::VOLUNTEER]);

		$this->assertTrue(str_contains($mails[self::HOLDER], 'Vos produits vous y attendent') and str_contains($mails[self::HOLDER], 'Votre permanence est maintenue.'), 'l\'e-mail d\'Agathe ne dit pas son panier et sa permanence : '.$mails[self::HOLDER]);

		$this->assertTrue(str_contains($this->question($eDistribution), 'Prévenir les 2 adhérents et le producteur par e-mail'), 'le panneau ne compte pas la personne de permanence');

		$this->signup($this->duty($eDistribution), $this->customer($this->sceneAmap, 'Zelie'));

		$question = $this->question($eDistribution);

		$this->assertTrue(str_contains($question, 'Prévenir les 2 adhérents') and str_contains($question, 'Zelie') and str_contains($question, 'pas d\'adresse e-mail'), 'Zelie, de permanence sans adresse, n\'est pas nommée : '.$question);
		$this->assertEquals(2, $this->withdrawn($eDistribution), 'l\'annulation ne compte pas les deux personnes inscrites qui ont une adresse');

		// Dispense de `build()` : une sortie retire les permanences à venir, cet état ne vient que d'avant elle.
		\selling\Customer::model()->update($eCustomerVolunteer, ['status' => \selling\Customer::INACTIVE]);

		$this->assertEquals([self::HOLDER], array_keys($this->mails($eDistribution, $this->slot())), 'Vera, sortie de l\'AMAP, est encore prévenue pour sa permanence');
		$this->assertEquals(1, $this->withdrawn($eDistribution), 'l\'annulation compte encore Vera, sortie de l\'AMAP');

	}

	public function testADateWithAVolunteerOnlyStillAsks(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, , , , $cDistribution] = $this->startScene();

		$eDistribution = $this->nth($cDistribution, 1);

		$this->assertFalse(str_contains($this->question($eDistribution), 'Prévenir'), 'témoin : une distribution sans personne pose la question');

		$this->signup($this->duty($eDistribution), $this->customer($eStructureAmap, 'Vera', email: self::VOLUNTEER));

		$this->assertTrue(str_contains($this->question($eDistribution), 'Prévenir l\'adhérent par e-mail'), 'la question ne se pose pas pour la seule personne de permanence');
		$this->assertEquals([self::VOLUNTEER], array_keys($this->mails($eDistribution, $this->slot())), 'la seule personne de permanence n\'est pas prévenue');

		$day = $this->getDeliveryDate($eDistribution);
		$mails = $this->mails($eDistribution, ['deliveryDate' => new \DateTimeImmutable($day)->modify('+1 day')->format('Y-m-d')]);

		$this->assertTrue(str_contains($mails[self::VOLUNTEER], 'déplace la distribution du '.lcfirst(DistributionUi::getDayTitle($day, FALSE))), 'son e-mail ne nomme pas le jour quitté : '.$mails[self::VOLUNTEER]);

	}

	public function testSeveralDatesTellEachTheirOwn(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution] = $this->sharedScene(Subscription::ALTERNATE);

		$eCustomerVolunteer = $this->customer($this->sceneAmap, 'Vera', email: self::VOLUNTEER);

		$this->signup($this->duty($this->nth($cDistribution, 0)), $eCustomerVolunteer);
		$this->signup($this->duty($this->nth($cDistribution, 1)), $eCustomerVolunteer);

		$c = DistributionLib::getByIds([$this->nth($cDistribution, 0)['id'], $this->nth($cDistribution, 1)['id'], $this->nth($cDistribution, 2)['id']]);

		$this->connect(self::USER);
		DistributionLib::prepareSlotCollection($c, $this->slot());

		$mails = $this->read(DistributionLib::getSlotCollectionMails($this->sceneAmap, $c));
		$days = array_map(fn(int $rank) => lcfirst(DistributionUi::getDayTitle($this->getDeliveryDate($this->nth($cDistribution, $rank)), FALSE)), [0, 1, 2]);
		$told = fn(string $email) => array_map(fn(string $day) => str_contains($mails[$email], $day), $days);

		$this->assertEquals([self::HOLDER, self::SECOND, self::VOLUNTEER], array_keys($mails), 'les personnes prévenues ne sont pas celles des trois distributions');
		$this->assertEquals([TRUE, FALSE, TRUE], $told(self::HOLDER), 'Agathe ne lit pas ses seules dates : '.$mails[self::HOLDER]);
		$this->assertEquals([FALSE, TRUE, FALSE], $told(self::SECOND), 'Basile ne lit pas sa seule date : '.$mails[self::SECOND]);
		$this->assertEquals([TRUE, TRUE, FALSE], $told(self::VOLUNTEER), 'Vera ne lit pas ses seules dates : '.$mails[self::VOLUNTEER]);
		$this->assertTrue(str_contains($mails[self::VOLUNTEER], 'Vos 2 permanences sont maintenues.') and str_contains($mails[self::VOLUNTEER], 'parce que vous êtes de permanence à ces distributions'), 'les deux permanences de Vera ne se comptent pas : '.$mails[self::VOLUNTEER]);

	}

	public function testABasketAndADutyOnOtherDatesMakeOneMail(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cDistribution, $eCustomer] = $this->sharedScene(Subscription::ALTERNATE);

		$this->signup($this->duty($this->nth($cDistribution, 1)), $eCustomer);

		$c = DistributionLib::getByIds([$this->nth($cDistribution, 0)['id'], $this->nth($cDistribution, 1)['id']]);

		$this->connect(self::USER);
		DistributionLib::prepareSlotCollection($c, $this->slot());

		$mails = DistributionLib::getSlotCollectionMails($this->sceneAmap, $c);

		$this->assertEquals(1, count(array_filter($mails, fn(array $mail) => $mail[0] === self::HOLDER)), 'Agathe ne reçoit pas un seul e-mail pour son panier et sa permanence');

		$text = $this->read($mails)[self::HOLDER];

		$this->assertTrue(str_contains($text, 'change le créneau de 2 distributions') and str_contains($text, 'Vos produits vous y attendent') and str_contains($text, 'Votre permanence est maintenue.'), 'l\'e-mail ne dit pas les deux : '.$text);
		$this->assertTrue(str_contains($text, 'un panier, une commande ou une permanence vous attend à chacune de ces distributions'), 'l\'e-mail annonce un panier à la date où elle n\'a que sa permanence : '.$text);

	}

	/** Un contrat de huit semaines, ouvert, sous le compte du producteur. */
	private function startScene(): array {

		$this->connect(self::USER);

		$scene = $this->scene();
		$this->sceneAmap = $scene[0];

		return $scene;

	}

	/** Le panier d'Agathe, partagé avec Basile. */
	private function sharedScene(string $secondPickup, string $emailSecond = self::SECOND): array {

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->startScene();

		$eCustomer = $this->customer($eStructureAmap, 'Agathe', email: self::HOLDER);
		$eCustomerSecond = $this->customer($eStructureAmap, 'Basile', email: $emailSecond);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->connect($this->userProducer);
		$this->executePage('amap/subscription:doUpdateSecond', ['id' => $eSubscription['id'], 'customerSecond' => $eCustomerSecond['id'], 'secondPickup' => $secondPickup]);

		if(SubscriptionLib::getById($eSubscription['id'])['customerSecond']->is($eCustomerSecond) === FALSE) {
			throw new \Exception('Basile n\'est pas désigné second adhérent');
		}

		return [$cDistribution, $eCustomer, $eCustomerSecond];

	}

	private function slot(): array {
		return ['slotStart' => '07:00', 'slotEnd' => '08:00'];
	}

	/**
	 * Les e-mails aux adhérents d'un changement préparé comme la page le prépare, sans l'enregistrer.
	 *
	 * @return array<string, string> le texte de chacun, par adresse, dans l'ordre des adresses
	 */
	private function mails(Distribution $eDistribution, array $changes): array {

		$this->connect(self::USER);

		$eDistributionRead = DistributionLib::getById($eDistribution['id']);
		$input = $changes + ['slotStart' => '', 'slotEnd' => '', 'deliveryDate' => $eDistributionRead['shopDate']['deliveryDate']];

		$fw = new \FailWatch();

		$eDistributionRead->build(DistributionLib::getPropertiesUpdate(), $input);
		DistributionLib::updateDay($eDistributionRead, ConfigurationLib::readByStructure($this->sceneAmap), $input['deliveryDate']);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('changement refusé : '.json_encode($fw->get())));

		return $this->read(DistributionLib::getMovedMails($this->sceneAmap, $eDistributionRead));

	}

	/** Les e-mails des adhérents, sans ceux des producteurs. */
	private function read(array $mails): array {

		$texts = [];

		foreach($mails as [$to, $eCustomer, [, $text]]) {
			if($eCustomer->notEmpty()) {
				$texts[$to] = ($texts[$to] ?? '').$this->flatten($text);
			}
		}

		ksort($texts);

		return $texts;

	}

	/** Le panneau de la distribution, en texte. */
	private function question(Distribution $eDistribution): string {

		$this->connect(self::USER);

		$body = new DistributionUi()->update($this->viewData('amap/distribution:update', ['id' => $eDistribution['id']])->e)->body;

		return html_entity_decode($this->flatten($body), ENT_QUOTES);

	}

	/** Combien de personnes inscrites l'annulation de la distribution prévient. */
	private function withdrawn(Distribution $eDistribution): int {

		$eDistributionRead = DistributionLib::getById($eDistribution['id']);
		DutyLib::fillWithdrawn($eDistributionRead);

		return $eDistributionRead['dutiesWithdrawn']['notified'];

	}

	private function duty(Distribution $eDistribution): Duty {

		$this->connect(self::USER);

		$eDuty = new Duty([
			'distribution' => $eDistribution,
			'name' => 'Accueil',
			'places' => 2
		]);

		DutyLib::create($eDuty);

		return DutyLib::getById($eDuty['id']);

	}

	private function signup(Duty $eDuty, \selling\Customer $eCustomer): void {

		$eVolunteer = VolunteerLib::getNew($eDuty);
		$eVolunteer['customer'] = $eCustomer;

		VolunteerLib::create($eVolunteer);

	}

}
