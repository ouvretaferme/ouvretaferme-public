<?php
namespace amap;

/**
 * Ce qu'une souscription résiliée laisse à régler ou à créditer, et ce qu'un ancien adhérent encore servi
 * garde en cagnotte.
 *
 * Ce qui s'y prouve :
 * 1. l'échéance à venir d'une souscription résiliée reste dans l'onglet Règlements, et chaque date de
 *    l'onglet annonce le montant de sa page ;
 * 2. une souscription résiliée sans rien à régler n'y est pas, ni celle dont l'échéance à venir est
 *    tombée à zéro ;
 * 3. un ancien adhérent encore servi reste dans la liste courante du bureau, et « Créditer des cagnottes »
 *    le propose tant qu'il lui manque quelque chose ;
 * 4. une fois sa dernière distribution passée, son solde passe au filtre des anciens adhérents, sauf
 *    s'il lui manque de quoi régler un panier livré, et une cagnotte à zéro n'est dans aucun des deux,
 *    alors que le producteur garde la ligne d'un contrat allé à son terme ;
 * 5. les deux filtres du bureau réunis sont la liste du producteur ;
 * 6. l'état de la souscription résiliée et celui de l'ancien adhérent se lisent auprès du nom ;
 * 7. une souscription résiliée avant sa première date dit le jour de sa résiliation, jamais une fin
 *    antérieure à son début.
 *
 * Décor : `WalletOverpaidFixture`, huit distributions à 10 €.
 *
 * Lancement : dev/test package=amap file=SubscriptionCanceledDue
 */
class SubscriptionCanceledDueTest extends WalletOverpaidFixtureTest {

	public function testAnUpcomingPaymentStaysInTheTab(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution);
		$eSubscriptionRunning = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Basile'), $eProduct, $ePoint, $cDistribution);

		$date = $this->getDeliveryDate($this->nth($cDistribution, 0));

		$this->assertEquals([$date => [80.0, 2]], $this->tab($eContract), 'témoin : la première échéance des deux souscriptions');
		$this->assertEquals([0, 0], $this->canceledSaid($eContract, $date), 'témoin : aucune souscription n\'est résiliée');

		$this->cancelBefore($eSubscription, $this->nth($cDistribution, 2));

		$amounts = SubscriptionPayment::model()
			->select(['dueAt', 'amount'])
			->whereSubscription($eSubscription)
			->sort(['dueAt' => SORT_ASC])
			->getCollection()
			->getColumn('amount');

		$this->assertEquals(20.0, array_sum($amounts), 'témoin : la souscription résiliée doit ses deux distributions');

		$this->assertEquals([$date => [$this->page($eContract, $date), 2]], $this->tab($eContract), 'l\'échéance à venir de la souscription résiliée manque à l\'onglet Règlements');
		$this->assertEquals([1, 1], $this->canceledSaid($eContract, $date), 'l\'onglet et la page de l\'échéance ne disent pas laquelle des deux souscriptions est résiliée');

		// Le dernier adhérent qui court résilie sans rien prendre : il n'a plus rien à régler, l'autre garde son échéance.
		$this->cancelBefore($eSubscriptionRunning, $this->nth($cDistribution, 0));

		$this->assertEquals([$date => [$this->page($eContract, $date), 1]], $this->tab($eContract), 'l\'échéance d\'une souscription résiliée manque quand plus aucune ne court');
		$this->assertEquals([$eSubscription['id']], $this->shown($eContract), 'une souscription résiliée sans rien à régler reste dans l\'onglet');

	}

	/** L'échéance déjà réglée couvre les distributions que l'annulation d'une livraison laisse : la seconde tombe à zéro. */
	public function testAnUpcomingPaymentAtZeroLeavesTheTab(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution);

		$eSubscriptionRunning = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Basile'), $eProduct, $ePoint, $cDistribution);

		$this->payFirst($eSubscription);
		$this->payFirst($eSubscriptionRunning);
		$this->cancelBefore($eSubscription, $this->nth($cDistribution, 5));

		$date = $this->getDeliveryDate($this->nth($cDistribution, 4));

		$this->assertEquals([$date => [50.0, 2]], $this->tab($eContract), 'témoin : la cinquième distribution reste à régler, avec la seconde échéance de Basile');

		$this->connect($this->userProducer);
		$this->executePage('amap/index:doCancelDelivery', [
			'id' => $this->structureFirst,
			'producer' => $this->producer($eContract)['id'],
			'distribution' => $this->nth($cDistribution, 3)['id'],
			'message' => ''
		]);
		$this->connect(self::USER);

		$this->assertEquals([0.0], $this->amountsToPay($eSubscription), 'témoin : l\'échéance à venir est tombée à zéro');
		$this->assertEquals([$eSubscriptionRunning['id']], $this->shown($eContract), 'une souscription résiliée reste dans l\'onglet pour une échéance à zéro');

	}

	public function testAFormerMemberStillServedStaysInTheCurrentList(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();
		$this->tune($eContract, ['paymentMode' => Contract::WALLET]);

		$eCustomer = $this->customer($eStructureAmap, 'Agathe');
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);
		$eSubscriptionRunning = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Basile'), $eProduct, $ePoint, $cDistribution);

		$this->assertEquals([[$eSubscription['id'], $eSubscriptionRunning['id']], []], $this->lists($eStructureAmap, $eContract), 'témoin : les deux adhérents sont dans la liste courante');
		$this->assertEquals([0, 0], $this->formerSaid($eStructureAmap, $eContract), 'témoin : personne n\'a quitté l\'AMAP');

		$this->cancelBefore($eSubscription, $this->nth($cDistribution, 2));

		// Sans `CustomerLib::update()` ni `build()`, pour la raison de
		// `SubscriptionPaymentCustomersTest::testAFormerMemberKeepsALineAndHisBalanceIsToReturn()`.
		\selling\Customer::model()->update($eCustomer, ['status' => \selling\Customer::INACTIVE]);

		$this->assertEquals([[$eSubscription['id'], $eSubscriptionRunning['id']], []], $this->lists($eStructureAmap, $eContract), 'l\'ancien adhérent à qui il manque deux distributions sort des listes du bureau');
		$this->assertEquals([1, 1], $this->formerSaid($eStructureAmap, $eContract), 'la page du bureau et celle du producteur ne disent pas qui a quitté l\'AMAP');
		$this->assertTrue($this->isCreditable($eContract, $eSubscription), '« Créditer des cagnottes » oublie l\'ancien adhérent à qui il manque deux distributions');

		$this->credit($eSubscription, 25.0);

		$this->assertEquals([[$eSubscription['id'], $eSubscriptionRunning['id']], []], $this->lists($eStructureAmap, $eContract), 'l\'ancien adhérent encore servi sort de la liste courante dès que son solde suffit');
		$this->assertFalse($this->isCreditable($eContract, $eSubscription), '« Créditer des cagnottes » propose un ancien adhérent à qui rien ne manque');

		$this->setClock(new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 2)))->modify('+1 day')->format('Y-m-d').' 08:00:00');

		$this->assertEquals([[$eSubscriptionRunning['id']], [$eSubscription['id']]], $this->lists($eStructureAmap, $eContract), 'le solde d\'un ancien adhérent qui n\'est plus servi n\'est pas au filtre des anciens adhérents');

	}

	public function testAFormerMemberNoLongerServedKeepsWhatHeOwes(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();
		$this->tune($eContract, ['paymentMode' => Contract::WALLET]);

		$eCustomerOwing = $this->customer($eStructureAmap, 'Agathe');
		$eSubscriptionOwing = $this->engage($eStructureAmap, $eContract, $eCustomerOwing, $eProduct, $ePoint, $cDistribution);
		$eCustomerEmpty = $this->customer($eStructureAmap, 'Basile');
		$eSubscriptionEmpty = $this->engage($eStructureAmap, $eContract, $eCustomerEmpty, $eProduct, $ePoint, $cDistribution);

		$this->cancelBefore($eSubscriptionOwing, $this->nth($cDistribution, 1));

		// Sans `CustomerLib::update()` ni `build()`, comme au cas précédent.
		foreach([$eCustomerOwing, $eCustomerEmpty] as $eCustomer) {
			\selling\Customer::model()->update($eCustomer, ['status' => \selling\Customer::INACTIVE]);
		}

		$this->deliver($eContract, $this->nth($cDistribution, 0), $eSubscriptionOwing);
		// Basile est allé au bout de son contrat, sans livraison ni crédit : sa souscription reste signée.
		$this->setClock(new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 7)))->modify('+1 day')->format('Y-m-d').' 08:00:00');

		$this->assertEquals([[$eSubscriptionOwing['id']], []], $this->lists($eStructureAmap, $eContract, producerOnly: [$eSubscriptionEmpty['id']]), 'l\'ancien adhérent qui doit un panier livré quitte la liste courante, ou une cagnotte à zéro s\'affiche');
		$this->assertTrue($this->isCreditable($eContract, $eSubscriptionOwing), '« Créditer des cagnottes » oublie l\'ancien adhérent qui doit un panier livré');

	}

	public function testACanceledSubscriptionWithoutDistributionSaysItsCancellation(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eCustomer = $this->customer($eStructureAmap, 'Agathe', $this->getUser($this->userEmployee));
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$canceledAt = \util\DateUi::numeric(\Clock::date(), \util\DateUi::DATE);
		$endAt = \util\DateUi::numeric(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection())->getEndAtEmpty(), \util\DateUi::DATE);

		$this->assertDiffer($canceledAt, $endAt, 'témoin : la résiliation et la veille du début tombent le même jour');

		$this->cancelBefore($eSubscription, $this->nth($cDistribution, 0));

		$this->assertEquals(0, SubscriptionDistribution::model()->whereSubscription($eSubscription)->count(), 'témoin : la souscription n\'a gardé aucune distribution');

		$pages = ['la fiche de l\'adhérent' => $this->read($this->renderRoute('adherent/'.$eCustomer['id']))];

		$this->connect($this->userEmployee);
		$this->forgetSeed();
		$pages['les contrats de l\'adhérent'] = $this->read($this->renderRoute(ltrim(HomeUi::urlSpace($eStructureAmap, 'contract'), '/')));
		$this->connect(self::USER);

		foreach($pages as $name => $html) {
			$this->assertTrue(str_contains($html, $canceledAt), $name.' ne dit pas le jour de la résiliation');
			$this->assertFalse(str_contains($html, $endAt), $name.' dit une fin antérieure au début');
		}

	}

	public function testOnlyACanceledSubscriptionEndsBeforeItsStart(): void {

		$isCanceledBeforeStart = fn(string $status, string $endAt): bool => new Subscription(['status' => $status, 'startAt' => '2026-12-28', 'endAt' => $endAt])->isCanceledBeforeStart();

		$this->assertTrue($isCanceledBeforeStart(Subscription::CANCELED, '2026-12-27'), 'résiliée la veille de son début, elle n\'est pas dite sans distribution');
		$this->assertFalse($isCanceledBeforeStart(Subscription::CANCELED, '2026-12-28'), 'résiliée après sa première distribution, elle perd sa période');
		// Un brouillon commence le jour de la saisie, même après la fin de son contrat (`SubscriptionLib::getNew()`).
		$this->assertFalse($isCanceledBeforeStart(Subscription::DRAFT, '2026-12-27'), 'un brouillon est dit résilié');

	}

	/** Les échéances qui restent à régler, de la plus proche à la plus lointaine. */
	private function amountsToPay(Subscription $eSubscription): array {

		return SubscriptionPayment::model()
			->select(['dueAt', 'amount'])
			->whereSubscription($eSubscription)
			->wherePaidAt(NULL)
			->sort(['dueAt' => SORT_ASC])
			->getCollection()
			->getColumn('amount');

	}

	/** Combien de fois « Résiliée » se lit dans l'onglet Règlements, puis sur la page de cette échéance. */
	private function canceledSaid(Contract $eContract, string $date): array {

		$url = 'ferme/'.$this->structureFirst.'/amap/'.$this->producer($eContract)['id'].'/reglements';
		$label = SubscriptionUi::getStatusTone(Subscription::CANCELED)[0];

		$this->connect($this->userProducer);
		$counts = array_map(fn(string $path) => substr_count($this->read($this->renderRoute($path)), $label), [$url, $url.'/echeances/'.$date]);
		$this->connect(self::USER);

		return $counts;

	}

	/** Combien d'anciens adhérents se lisent sur la page Cagnottes du bureau, puis dans l'onglet Règlements du producteur. */
	private function formerSaid(\structure\Structure $eStructureAmap, Contract $eContract): array {

		$label = strip_tags(CustomerUi::getRetiredBadge());
		$count = fn(string $path) => substr_count($this->read($this->renderRoute($path)), $label);

		$counts = [$count('ferme/'.$eStructureAmap['id'].'/cagnottes-adherents')];

		$this->connect($this->userProducer);
		$counts[] = $count('ferme/'.$this->structureFirst.'/amap/'.$this->producer($eContract)['id'].'/reglements?mode=wallet');
		$this->connect(self::USER);

		return $counts;

	}

	/** Les dates de l'onglet Règlements, chacune avec son montant et le nombre de ses échéances. */
	private function tab(Contract $eContract): array {

		$dates = [];

		foreach($this->scheduled($eContract)['groups'] as $group) {
			$dates[$group['date']] = [$group['total'], count($group['rows']) + count($group['fold'])];
		}

		return $dates;

	}

	/** Les souscriptions que l'onglet montre sous l'échéancier. */
	private function shown(Contract $eContract): array {

		$subscriptions = [];

		foreach($this->scheduled($eContract)['groups'] as $group) {
			foreach([...$group['rows'], ...$group['fold']] as $eSubscriptionPayment) {
				$subscriptions[] = $eSubscriptionPayment['subscription']['id'];
			}
		}

		return array_values(array_unique($subscriptions));

	}

	private function scheduled(Contract $eContract): array {

		$eProducer = $this->producer($eContract);
		WalletLib::fillByProducer($eProducer);

		return SubscriptionPaymentLib::getModesByProducer($eProducer, FALSE)['scheduled'];

	}

	/** Le montant à régler que la page de cette échéance montre. */
	private function page(Contract $eContract, string $date): float {

		return SubscriptionPaymentLib::getByDate($this->producer($eContract), $date)
			->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['paidAt'] === NULL)
			->sum('amount');

	}

	/**
	 * Les cagnottes de la liste courante du bureau, puis celles de ses anciens adhérents, par souscription,
	 * après avoir vérifié qu'ensemble elles sont celles du producteur.
	 */
	private function lists(\structure\Structure $eStructureAmap, Contract $eContract, array $producerOnly = []): array {

		$read = function(bool $retired) use($eStructureAmap): array {

			$subscriptions = [];

			foreach(WalletLib::applyRetired(WalletLib::getProducersByAmap($eStructureAmap), $retired) as $eProducer) {
				foreach($eProducer['cCustomerWallet'] as $eCustomer) {
					$subscriptions[] = $eCustomer['cSubscription']->first()['id'];
				}
			}

			sort($subscriptions);

			return $subscriptions;

		};

		$lists = [$read(FALSE), $read(TRUE)];

		$eProducer = $this->producer($eContract);
		WalletLib::fillByProducer($eProducer);

		$subscriptionsProducer = [];

		foreach(SubscriptionPaymentLib::getModesByProducer($eProducer, FALSE)['wallet']['groups'] as $group) {
			foreach($group['rows'] as $row) {
				$subscriptionsProducer[] = $row['eCustomer']['cSubscription']->first()['id'];
			}
		}

		sort($subscriptionsProducer);

		$subscriptions = array_merge($producerOnly, ...$lists);
		sort($subscriptions);

		$this->assertEquals($subscriptionsProducer, $subscriptions, 'le bureau et le producteur ne lisent pas les mêmes cagnottes');

		return $lists;

	}

	private function isCreditable(Contract $eContract, Subscription $eSubscription): bool {
		return WalletLib::getForCreditCollection($this->producer($eContract))->offsetExists($this->customerProducer($eSubscription)['id']);
	}

}
