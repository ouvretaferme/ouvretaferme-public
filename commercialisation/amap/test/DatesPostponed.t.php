<?php
namespace amap;

/**
 * Les dates d'un producteur après un report ou un ajout :
 * 1. la date reportée comptait deux fois au contrat, à son jour et au jour qui sert son panier : « 8 mardis »
 *    et le montant de huit paniers, quand une souscription neuve n'en prend que sept ;
 * 2. le calendrier du producteur disait la livraison qu'il a annulée, et rien de celle qu'il a reportée ;
 * 3. la résiliation proposait la date reportée sans dire où son panier est servi ;
 * 4. une date ajoutée ne donne aucun panier aux adhérents déjà signés, et l'enregistrement ne le disait pas.
 *
 * Lancement : dev/test package=amap file=DatesPostponed
 */
class DatesPostponedTest extends SubscriptionFixtureTest {

	public function testAPostponedDateCountsOnce(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $cDistribution] = $this->postponedScene();

		$this->connect($this->userProducer);

		$html = $this->text($this->renderRoute($this->pathContract($eContract)));

		$this->assertTrue(str_contains($html, '7 '), 'témoin : la fiche du contrat ne donne aucun nombre');
		$this->assertEquals(0, preg_match('/\b8 (lundis|mardis|mercredis|jeudis|vendredis|samedis|dimanches|distributions)/u', $html), 'la date reportée compte à son jour et au jour qui sert son panier');
		$this->assertEquals(1, preg_match('/\b7 (lundis|mardis|mercredis|jeudis|vendredis|samedis|dimanches)/u', $html), 'la fiche ne compte pas les sept dates qu\'une souscription neuve prend');
		$this->assertTrue(str_contains($html, $this->text(\util\TextUi::money(7 * 3.5))), 'le montant de la saison ne suit pas les sept dates');
		$this->assertFalse(str_contains($html, $this->text(\util\TextUi::money(8 * 3.5))), 'le montant de la saison compte la date reportée deux fois');

		$this->assertEquals(7, SubscriptionLib::getDistributionsOffered($eContract)->count(), 'témoin : une souscription neuve ne prend pas sept dates');

	}

	public function testTheCalendarSaysThePostponement(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $cDistribution] = $this->postponedScene();

		$from = $this->sentence($this->nth($cDistribution, 2));
		$to = $this->sentence($this->nth($cDistribution, 4));

		$sentence = 'La livraison du '.$from.' est reportée au '.$to.'.';

		$this->connect($this->userProducer);
		$html = $this->text($this->renderRoute('ferme/'.$eContract['producer']['producer']['id'].'/amap/'.$eContract['producer']['id']));

		$this->assertEquals(1, substr_count($html, $sentence), 'le producteur ne lit pas son report, ou deux fois');
		$this->assertFalse(str_contains($html, 'Vous ne livrez pas'), 'le report se lit comme une annulation');

		// Une livraison annulée garde sa phrase, à côté du report
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/index:doCancelDelivery', [
			'id' => $eContract['producer']['producer']['id'],
			'producer' => $eContract['producer']['id'],
			'distribution' => $this->nth($cDistribution, 6)['id'],
			'message' => ''
		]));

		$html = $this->text($this->renderRoute('ferme/'.$eContract['producer']['producer']['id'].'/amap/'.$eContract['producer']['id']));

		$this->assertEquals([1, 1], [substr_count($html, $sentence), substr_count($html, 'Vous ne livrez pas le '.$this->sentence($this->nth($cDistribution, 6)).'.')], 'le report et l\'annulation ne se disent pas chacun une fois');

		$this->connect(self::USER);
		$html = $this->text($this->renderRoute('ferme/'.$eContract['producer']['amap']['id'].'/producteurs/'.$eContract['producer']['id']));

		$this->assertEquals(1, substr_count($html, $sentence), 'le bureau ne lit pas le report du producteur');

	}

	public function testTheCancelChoiceSaysWhereThePostponedBasketIsServed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $cDistribution, $eSubscription] = $this->postponedScene();

		$this->connect($this->userProducer);
		$data = $this->viewData('amap/subscription:cancel', ['id' => $eSubscription['id'], 'origin' => 'producer']);

		$from = $this->getDeliveryDate($this->nth($cDistribution, 2));
		$to = $this->getDeliveryDate($this->nth($cDistribution, 4));
		$body = $this->text(new SubscriptionUi()->cancel($data->e, $data->cDistribution)->body);

		$this->assertEquals(1, substr_count($body, \util\DateUi::textual($from, \util\DateUi::DATE).', reportée au '.\util\DateUi::textual($to, \util\DateUi::DATE)), 'la date reportée se choisit sans dire où son panier est servi');
		$this->assertEquals(1, substr_count($body, 'reportée au'), 'une date livrée se dit reportée');

	}

	public function testAnAddedDateSaysWhoHasNoBasketThere(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eProducer = $this->producer($eContract);
		$eDistribution = $this->nth($cDistribution, 5);

		// Le producteur ne tient pas encore cette date, que son contrat couvre
		DistributionHolder::model()
			->whereProducer($eProducer)
			->whereDistribution($eDistribution)
			->delete();

		$this->assertEquals([\ReloadAction::class, ['count' => 1, 'unserved' => 0]], $this->addDate($eProducer, $cDistribution), 'un contrat sans souscription compte un adhérent sans panier');

		DistributionHolder::model()
			->whereProducer($eProducer)
			->whereDistribution($eDistribution)
			->delete();

		$eCustomer = $this->customer($eStructureAmap, 'Ines', $this->getUser($this->userEmployee), self::EMAIL_EMPLOYEE);
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->assertEquals([\ReloadAction::class, ['count' => 1, 'unserved' => 1]], $this->addDate($eProducer, $cDistribution), 'l\'adhérente déjà signée ne compte pas');

		$this->assertEquals(0, SubscriptionDistribution::model()
			->whereSubscription($eSubscription)
			->whereDistribution($eDistribution)
			->count(), 'témoin : la date ajoutée entre dans la souscription signée');

		$this->assertEquals([\ReloadAction::class, ['count' => 0, 'unserved' => 0]], $this->addDate($eProducer, $cDistribution), 'un enregistrement sans date ajoutée annonce une adhérente sans panier');

		// Le bureau fait le même ajout depuis la date, « Choisir des producteurs »
		DistributionHolder::model()
			->whereProducer($eProducer)
			->whereDistribution($eDistribution)
			->delete();

		$action = $this->executePageAction('amap/distribution:doUpdateHolders', ['id' => $eDistribution['id'], 'producers' => [$eProducer['id']], 'producersOpen' => []]);

		$this->assertEquals([\ReloadAction::class, ['count' => 1, 'unserved' => 1]], [$action::class, new \ReflectionProperty(\ReloadAction::class, 'options')->getValue($action)], 'le bureau qui ajoute le producteur à une date ne lit pas qui n\'y a pas de panier');

		$this->assertEquals('Vos distributions sont enregistrées.', AlertUi::getSuccess('Producer::datesChosen', ['count' => 0, 'unserved' => 0]));
		$this->assertEquals("Vos distributions sont enregistrées. L'adhérent qui a déjà souscrit n'aura pas de panier à la distribution ajoutée.", AlertUi::getSuccess('Producer::datesChosen', ['count' => 1, 'unserved' => 1]));
		$this->assertEquals("Les distributions du producteur sont enregistrées. Les 5 adhérents qui ont déjà souscrit n'auront pas de panier aux distributions ajoutées.", AlertUi::getSuccess('Producer::holderUpdated', ['count' => 2, 'unserved' => 5]));

	}

	public function testOnlyASignedBasketThatCoversTheDateIsUnserved(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eCustomer = $this->customer($eStructureAmap, 'Ines', $this->getUser($this->userEmployee), self::EMAIL_EMPLOYEE);
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$cProducer = new \Collection([$this->producer($eContract)]);
		$cDistributionAdded = new \Collection([$this->nth($cDistribution, 5)]);

		$this->assertEquals(0, SubscriptionLib::countUnserved($cProducer, $cDistributionAdded), 'une adhérente qui a son panier à cette date compte');

		SubscriptionDistribution::model()
			->whereSubscription($eSubscription)
			->whereDistribution($this->nth($cDistribution, 5))
			->delete();

		$this->assertEquals(1, SubscriptionLib::countUnserved($cProducer, $cDistributionAdded), 'témoin : l\'adhérente sans panier ne compte pas');

		// États posés en direct (dispense des tests) : seule la lecture compte ici
		Subscription::model()->update($eSubscription, ['status' => Subscription::CANCELED]);
		$this->assertEquals(0, SubscriptionLib::countUnserved($cProducer, $cDistributionAdded), 'une souscription résiliée compte');
		Subscription::model()->update($eSubscription, ['status' => Subscription::SIGNED, 'endAt' => $this->getDeliveryDate($this->nth($cDistribution, 4))]);
		$this->assertEquals(0, SubscriptionLib::countUnserved($cProducer, $cDistributionAdded), 'une souscription finie avant la date compte');
		Subscription::model()->update($eSubscription, ['endAt' => $this->getDeliveryDate($this->nth($cDistribution, 7))]);

		Contract::model()->update($eContract, ['profile' => Contract::ORDER_BY_DATE]);
		$this->assertEquals(0, SubscriptionLib::countUnserved($cProducer, $cDistributionAdded), 'une commande par date, où l\'adhérente peut encore commander, compte');
		Contract::model()->update($eContract, ['profile' => Contract::SEASON_BASKET]);

		$this->assertEquals(1, SubscriptionLib::countUnserved($cProducer, $cDistributionAdded), 'témoin : le décor ne compte plus l\'adhérente');

		$eContractExclusion = new ContractExclusion(['contract' => $eContract, 'distribution' => $this->nth($cDistribution, 5)]);
		ContractExclusion::model()->insert($eContractExclusion);
		$this->assertEquals(0, SubscriptionLib::countUnserved($cProducer, $cDistributionAdded), 'une date que le contrat écarte compte');

	}

	/** Enregistre « Modifier mes dates » avec toutes les dates cochées : l'action et ce que son message reçoit. */
	private function addDate(Producer $eProducer, \Collection $cDistribution): array {

		$this->connect($this->userProducer);

		$action = $this->executePageAction('amap/producer:doUpdateHolder', [
			'id' => $eProducer['id'],
			'origin' => 'producer',
			'datesFrequency' => Producer::W1,
			'datesStartAt' => $this->getDeliveryDate($this->nth($cDistribution, 0)),
			'datesEndAt' => $this->getDeliveryDate($this->nth($cDistribution, 7)),
			'distributions' => $cDistribution->getIds(),
			'distributionsOpen' => []
		]);

		$this->connect(self::USER);

		return [$action::class, new \ReflectionProperty(\ReloadAction::class, 'options')->getValue($action)];

	}

	private function postponedScene(): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eCustomer = $this->customer($eStructureAmap, 'Ines', $this->getUser($this->userEmployee), self::EMAIL_EMPLOYEE);
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->connect($this->userProducer);

		$this->executePage('amap/index:doPostponeDelivery', [
			'id' => $eContract['producer']['producer']['id'],
			'producer' => $eContract['producer']['id'],
			'distribution' => $this->nth($cDistribution, 2)['id'],
			'postponedTo' => $this->nth($cDistribution, 4)['id']
		]);

		$this->assertEquals(DistributionHolder::POSTPONED, DistributionHolder::model()
			->whereProducer($eContract['producer'])
			->whereDistribution($this->nth($cDistribution, 2))
			->getValue('status'), 'témoin : la livraison n\'est pas reportée');

		return [ContractLib::getById($eContract['id']), $cDistribution, $eSubscription];

	}

	private function pathContract(Contract $eContract): string {
		return 'ferme/'.$eContract['producer']['producer']['id'].'/amap/'.$eContract['producer']['id'].'/contrats/'.$eContract['id'];
	}

	private function sentence(Distribution $eDistribution): string {

		$date = $this->getDeliveryDate($eDistribution);

		return DistributionUi::getDayInSentence($date, substr($date, 0, 4) !== substr(\Clock::date(), 0, 4));

	}

	private function text(string $html): string {
		return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES));
	}

}
