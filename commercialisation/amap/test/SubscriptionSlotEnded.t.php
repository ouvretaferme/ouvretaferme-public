<?php
namespace amap;

/**
 * Le soir d'une distribution, son heure de fin passée : elle ne se prend plus, ni par une inscription ni par la
 * signature d'un brouillon, et un contrat dont c'était la dernière sort de « À rejoindre ». Avant cette heure, ou
 * quand le lieu n'en a pas, elle se prend encore.
 */
class SubscriptionSlotEndedTest extends SubscriptionFixtureTest {

	const SLOT_START = '17:30:00';
	const SLOT_END = '19:30:00';

	public function testTheLastDistributionEndedClosesTheContract(): void {

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution, $eCustomer] = $this->lateScene(self::SLOT_START, self::SLOT_END, only: TRUE);

		$input = $this->post($eContract, $eCustomer, $eProduct, $ePoint, [$cDistribution->first()['id']]) + $this->consent($eContract);

		$this->setClock($this->getDeliveryDate($cDistribution->first()).' 19:30:01');
		$this->connect($this->userEmployee);

		$this->assertEquals([], SubscriptionLib::getSubscribableByAmap($eStructureAmap)->getIds(), 'le contrat est encore à rejoindre après la fin de sa dernière distribution');
		$this->assertEquals(SubscriptionLib::REFUSED_OVER, SubscriptionLib::getRefusal($eContract), 'l\'adresse du contrat ne dit pas qu\'il est terminé');

		$this->executePage('amap/subscription:doSubscribe', $input);

		$this->assertEquals(0, Subscription::model()->whereCustomer($eCustomer)->count(), 'une inscription engage un panier que personne ne remettra');

	}

	public function testTheLastDistributionIsTakenUntilItsEnd(): void {

		$this->assertTaken(self::SLOT_START, self::SLOT_END, '19:30:00', 'à l\'heure de fin, la distribution ne se prend plus');

	}

	public function testADistributionWithoutEndIsTakenUntilTheEvening(): void {

		$this->assertTaken(NULL, NULL, '23:30:00', 'sans heure de fin, la distribution ne se prend plus le soir');

	}

	/** Le contrat continue : l'inscription du soir commence le lendemain, sans la distribution du jour. */
	public function testASubscriptionOfTheEveningStartsAfterTheDistribution(): void {

		[, $eContract, , , $cDistribution] = $this->lateScene(self::SLOT_START, self::SLOT_END);

		$date = $this->getDeliveryDate($this->nth($cDistribution, 0));

		$getStart = fn() => SubscriptionLib::getNew($eContract)['startAt'];

		$this->setClock($date.' 19:00:00');
		$this->assertEquals($date, $getStart(), 'avant la fin, l\'inscription ne prend pas la distribution du jour');

		$this->setClock($date.' 19:31:00');
		$this->assertEquals(new \DateTimeImmutable($date)->modify('+1 day')->format('Y-m-d'), $getStart(), 'après la fin, l\'inscription prend encore la distribution du jour');

	}

	public function testADraftSignedInTheEveningLeavesTheDistributionOut(): void {

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution, $eCustomer] = $this->lateScene(self::SLOT_START, self::SLOT_END);

		$this->connect($this->userProducer);

		$eSubscription = $this->subscribe($eStructureAmap, $eContract, $this->post($eContract, $eCustomer, $eProduct, $ePoint, $cDistribution->getIds()));

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 0)).' 21:00:00');
		$this->connect($this->userEmployee);
		$this->executePage('amap/subscription:doSign', ['id' => $eSubscription['id'], 'origin' => 'subscription'] + $this->consent());

		$this->assertEquals(Subscription::SIGNED, Subscription::model()->select(['status'])->whereId($eSubscription)->get()['status'], 'témoin : le brouillon n\'est pas signé');
		$this->assertEquals(array_slice($cDistribution->getIds(), 1), $this->getDistributions($eSubscription), 'la signature du soir engage la distribution déjà finie');

	}

	/** La fin de la distribution du jour vaut pour toute l'AMAP : elle se lit une fois, quel que soit le nombre de contrats commencés. */
	public function testTheHomeReadsTheEndOnce(): void {

		[$eStructureAmap, $eContract, $eProduct, , $cDistribution] = $this->lateScene(self::SLOT_START, self::SLOT_END);

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 0)).' 19:00:00');

		$count = function() use($eStructureAmap): array {

			$this->connect($this->userEmployee);

			$cContract = SubscriptionLib::getSubscribableByAmap($eStructureAmap);

			return [
				'contrats' => $cContract->count(),
				'liste' => $this->countQueries(fn() => SubscriptionLib::getSubscribableByAmap($eStructureAmap)),
				'engagement' => $this->countQueries(fn() => SubscriptionLib::fillEngagement($cContract)),
				'reprise' => $this->countQueries(fn() => SubscriptionLib::getNewForRenewalCollection($cContract, $cContract)),
				'accueil' => $this->countQueries(fn() => $this->executePageAction('amap/'.$eStructureAmap['id'], [], 'GET')),
				'onglet' => $this->countQueries(fn() => $this->executePageAction('amap/'.$eStructureAmap['id'].'/contrats', [], 'GET'))
			];

		};

		$count();
		$one = $count();

		$this->connect(self::USER);

		foreach([1, 2, 3, 4] as $position) {
			$eContractOther = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
			$this->tune($eContractOther, ['subscriptionLate' => Contract::PRORATA]);
		}

		$count();
		$five = $count();

		$this->assertEquals(5, $five['contrats'], 'témoin : cinq contrats commencés ne sont pas à rejoindre');
		$this->assertEquals(['contrats' => 5] + $one, $five, 'un contrat commencé de plus coûte des requêtes');

	}

	private function assertTaken(?string $slotStart, ?string $slotEnd, string $time, string $message): void {

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution, $eCustomer] = $this->lateScene($slotStart, $slotEnd, only: TRUE);

		$input = $this->post($eContract, $eCustomer, $eProduct, $ePoint, [$cDistribution->first()['id']]) + $this->consent($eContract);

		$this->setClock($this->getDeliveryDate($cDistribution->first()).' '.$time);
		$this->connect($this->userEmployee);

		$this->assertEquals([$eContract['id']], SubscriptionLib::getSubscribableByAmap($eStructureAmap)->getIds(), $message);

		$this->executePage('amap/subscription:doSubscribe', $input);

		$this->assertEquals(1, Subscription::model()->whereCustomer($eCustomer)->whereStatus(Subscription::SIGNED)->count(), $message);

	}

	/** Un contrat qui prend les arrivées en cours de saison, d'une seule distribution avec `$only`. */
	private function lateScene(?string $slotStart, ?string $slotEnd, bool $only = FALSE): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$ePoint['slotStart'] = $slotStart;
		$ePoint['slotEnd'] = $slotEnd;
		$this->inStructure($eStructureAmap, fn() => \shop\PointLib::update($ePoint, ['slotStart', 'slotEnd']));

		if($only) {
			$date = $this->getDeliveryDate($cDistribution->first());
			$this->movePeriod($eContract, $date, $date);
		}

		$this->tune($eContract, ['subscriptionLate' => Contract::PRORATA]);

		return [
			$eStructureAmap,
			ContractLib::getById($eContract['id'], Contract::getSelection()),
			$eProduct,
			$ePoint,
			$cDistribution,
			$this->customer($eStructureAmap, 'Yann', $this->getUser($this->userEmployee))
		];

	}

	private function getDistributions(Subscription $eSubscription): array {

		$distributions = SubscriptionDistribution::model()
			->select(['distribution'])
			->whereSubscription($eSubscription)
			->getColumn('distribution')
			->getIds();

		sort($distributions);

		return $distributions;

	}

}
?>
