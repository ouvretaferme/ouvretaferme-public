<?php
namespace amap;

/**
 * Annuler le règlement d'une échéance quand le contrat a changé depuis la note, et reporter une échéance quand la
 * suivante est passée elle aussi.
 *
 * Ce qui s'y prouve, sur 600 € en 3 échéances de 200 € :
 * 1. tout réglé, puis une distribution de 50 € annulée : l'échéance dont le règlement s'annule ne redemande que ce qui
 *    reste dû, à venir comme passée, et les autres gardent leur règlement ;
 * 2. une seule réglée, puis la même baisse : l'annulation rend le partage d'un contrat dont rien n'est réglé ;
 * 3. le contrat monté depuis la note : les échéances à régler demandent ensemble tout ce qui reste dû ;
 * 4. rien n'a changé : chaque échéance garde son montant ;
 * 5. dans l'onglet Règlements, l'annulation ne redessine que le rang, sauf quand elle change le montant d'une
 *    autre échéance ;
 * 6. une échéance se reporte sur la première échéance à régler qui n'est pas passée, au menu comme au geste, et n'a
 *    pas de report quand toutes les suivantes le sont.
 *
 * Lancement : dev/test package=amap file=SubscriptionPaymentUnpay
 */
class SubscriptionPaymentUnpayTest extends SubscriptionFixtureTest {

	public function testAnUnpaidPaymentAsksOnlyWhatIsLeft(): void {

		if(($scene = $this->paymentScene('Agathe')) === NULL) {
			return;
		}

		[$eSubscription, $dueDates, $cDistribution] = $scene;

		$this->payAll($eSubscription, $dueDates);
		$this->cancelLast($cDistribution);

		$this->assertEquals([200.0, 200.0, 200.0], $this->amounts($eSubscription), 'témoin : une échéance réglée ne garde pas son montant');

		$this->unpay($eSubscription, 2);

		$this->assertEquals([200.0, 200.0, 150.0], $this->amounts($eSubscription), 'l\'échéance à venir redemande l\'ancien montant du contrat');

	}

	public function testAPastUnpaidPaymentAsksOnlyWhatIsLeft(): void {

		if(($scene = $this->paymentScene('Basile')) === NULL) {
			return;
		}

		[$eSubscription, $dueDates, $cDistribution] = $scene;

		$this->payAll($eSubscription, $dueDates);
		$this->cancelLast($cDistribution);

		$this->setClock(date('Y-m-d', strtotime($dueDates[2].' +1 day')).' 12:00:00');

		$this->unpay($eSubscription, 2);

		$this->assertEquals([200.0, 200.0, 150.0], $this->amounts($eSubscription), 'l\'échéance passée redemande l\'ancien montant du contrat');

	}

	public function testUnpayingGivesBackTheShareOfAContractWithoutPayment(): void {

		if(($scene = $this->paymentScene('Colin')) === NULL) {
			return;
		}

		[$eSubscription, , $cDistribution] = $scene;

		$this->pay($eSubscription, 0);
		$this->cancelLast($cDistribution);

		$this->assertEquals([200.0, 183.0, 167.0], $this->amounts($eSubscription), 'témoin : la baisse ne se partage pas entre les échéances à régler');

		$this->unpay($eSubscription, 0);

		$this->assertEquals([183.0, 183.0, 184.0], $this->amounts($eSubscription), 'l\'échéance annulée garde le montant d\'avant la baisse');

	}

	public function testUnpayingAfterARiseAsksAllThatIsLeft(): void {

		if(($scene = $this->paymentScene('Diane')) === NULL) {
			return;
		}

		[$eSubscription, $dueDates] = $scene;

		$this->payAll($eSubscription, $dueDates);

		// Sans build() : le formulaire ne pose que le prix du produit, et le test veut un dû de 660 €
		$eSubscription['unitPrice'] = 55.0;
		Subscription::model()->select(['unitPrice'])->update($eSubscription);

		SubscriptionPaymentLib::recalculateBySubscriptions(new \Collection([$eSubscription]));

		$this->unpay($eSubscription, 2);

		$this->assertEquals(260.0, round($this->payments($eSubscription)->find(fn(SubscriptionPayment $e) => $e['paidAt'] === NULL)->sum('amount'), 2), 'les échéances à régler ne demandent pas tout ce qui reste dû');

	}

	public function testUnpayingAnUnchangedContractMovesNoAmount(): void {

		if(($scene = $this->paymentScene('Elsa')) === NULL) {
			return;
		}

		[$eSubscription] = $scene;

		$this->pay($eSubscription, 0);
		$this->unpay($eSubscription, 0);

		$this->assertEquals([200.0, 200.0, 200.0], $this->amounts($eSubscription), 'l\'annulation déplace un montant alors que rien n\'a changé');

	}

	public function testTheTabReloadsOnlyWhenAnotherAmountMoves(): void {

		if(($scene = $this->paymentScene('Fanny')) === NULL) {
			return;
		}

		[$eSubscription, , $cDistribution] = $scene;

		$this->pay($eSubscription, 0);

		$this->assertEquals(\ViewAction::class, $this->unpayInTab($eSubscription, 0), 'sans montant changé, l\'annulation recharge tout l\'onglet');

		$this->pay($eSubscription, 0);
		$this->cancelLast($cDistribution);

		$this->assertEquals(\ReloadAction::class, $this->unpayInTab($eSubscription, 0), 'les autres échéances de l\'onglet gardent un montant périmé');

	}

	public function testAPaymentIsPostponedToADateToCome(): void {

		if(($scene = $this->paymentScene('Gaspard')) === NULL) {
			return;
		}

		[$eSubscription, $dueDates, , $eProducer] = $scene;

		$this->assertEquals($dueDates[1], $this->postponeSaid($eSubscription, $eProducer, 0), 'témoin : une échéance du jour ne se reporte pas sur la suivante');

		$this->setClock(date('Y-m-d', strtotime($dueDates[1].' +1 day')).' 12:00:00');

		$this->assertEquals($dueDates[2], $this->postponeSaid($eSubscription, $eProducer, 0), 'le menu propose un report sur une date passée');

		$this->setClock($dueDates[2].' 12:00:00');

		$this->assertEquals($dueDates[2], $this->postponeSaid($eSubscription, $eProducer, 0), 'une échéance du jour ne reçoit pas le report');

		$id = $this->payment($eSubscription, 0)['id'];

		$this->assertEquals(\ReloadAction::class, $this->executePage('amap/subscriptionPayment:doPostpone', ['id' => $id])[0], 'le report ne s\'enregistre pas');
		$this->assertEquals($dueDates[2], SubscriptionPayment::model()->whereId($id)->getValue('dueAt'), 'le geste reporte sur une autre date que celle du menu');

	}

	public function testAPaymentIsNotPostponedWhenEveryDateIsPast(): void {

		if(($scene = $this->paymentScene('Hortense')) === NULL) {
			return;
		}

		[$eSubscription, $dueDates, , $eProducer] = $scene;

		$this->setClock(date('Y-m-d', strtotime($dueDates[2].' +1 day')).' 12:00:00');

		$this->assertEquals(NULL, $this->postponeSaid($eSubscription, $eProducer, 0), 'le menu propose un report quand toutes les dates sont passées');
		$this->assertEquals([\FailAction::class, 'amap\\SubscriptionPayment::postpone'], $this->executePage('amap/subscriptionPayment:doPostpone', ['id' => $this->payment($eSubscription, 0)['id']]), 'le geste reporte sur une date passée');

	}

	/**
	 * Une souscription de 600 € en 3 échéances, au jour de la première.
	 *
	 * @return array{0: Subscription, 1: array<string>, 2: \Collection, 3: Producer}|null la souscription, les dates de ses
	 * échéances, les distributions et le producteur
	 */
	private function paymentScene(string $firstName): ?array {

		if($this->assertFixtures() === FALSE) {
			return NULL;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(12, 50.0);

		$dueDates = array_map(fn(int $position) => $this->getDeliveryDate($this->nth($cDistribution, $position)), [0, 4, 8]);

		// Sans build() : le décor veut un état du contrat, que `ContractPaymentSchedule` éprouve par la marche du règlement
		$this->tune($eContract, [
			'paymentMode' => Contract::SCHEDULE,
			'paymentDates' => $dueDates,
			'paymentMethods' => [$this->methodCash()],
			'paymentMethodDefault' => new \payment\Method(['id' => $this->methodCash()])
		]);

		$this->connect($this->userProducer);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, $firstName), $eProduct, $ePoint, $cDistribution);

		$this->setClock($dueDates[0].' 12:00:00');

		$this->assertEquals([200.0, 200.0, 200.0], $this->amounts($eSubscription), 'décor : la souscription n\'a pas trois échéances de 200 €');

		return [$eSubscription, $dueDates, $cDistribution, $this->producer($eContract)];

	}

	/** Le bureau annule la dernière distribution, à 50 € : le contrat baisse d'autant. */
	private function cancelLast(\Collection $cDistribution): void {

		$this->connect(self::USER);
		$this->assertEquals(\ReloadAction::class, $this->executePage('amap/distribution:doCancelCollection', ['ids' => [$this->nth($cDistribution, 11)['id']]])[0], 'témoin : la distribution n\'est pas annulée');
		$this->connect($this->userProducer);

	}

	private function payments(Subscription $eSubscription): \Collection {

		return SubscriptionPayment::model()
			->select(['id', 'amount', 'dueAt', 'paidAt'])
			->whereSubscription($eSubscription)
			->sort(['dueAt' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

	}

	private function payment(Subscription $eSubscription, int $position): SubscriptionPayment {
		return $this->payments($eSubscription)->slice($position, 1)->first();
	}

	/** @return array<float> */
	private function amounts(Subscription $eSubscription): array {
		return array_map(fn(float $amount) => round($amount, 2), $this->payments($eSubscription)->getColumn('amount'));
	}

	private function pay(Subscription $eSubscription, int $position): void {

		$this->assertEquals(
			[\ReloadAction::class, NULL],
			$this->executePage('amap/subscriptionPayment:doPay', ['id' => $this->payment($eSubscription, $position)['id'], 'method' => $this->methodCash()]),
			'témoin : l\'échéance ne se note pas réglée'
		);

	}

	private function payAll(Subscription $eSubscription, array $dueDates): void {

		foreach(array_keys($dueDates) as $position) {
			$this->pay($eSubscription, $position);
		}

	}

	private function unpay(Subscription $eSubscription, int $position): void {

		$this->assertEquals(
			[\ReloadAction::class, NULL],
			$this->executePage('amap/subscriptionPayment:doUnpay', ['id' => $this->payment($eSubscription, $position)['id']]),
			'le règlement ne s\'annule pas'
		);

	}

	/** L'annulation par l'interrupteur de l'onglet Règlements : l'action que rend la page. */
	private function unpayInTab(Subscription $eSubscription, int $position): string {
		return $this->executePage('amap/subscriptionPayment:doUnpay', ['id' => $this->payment($eSubscription, $position)['id'], 'origin' => 'scheduled'])[0];
	}

	/** La date du report que l'onglet Règlements pose sur cette échéance, après avoir vérifié que son menu la dit. */
	private function postponeSaid(Subscription $eSubscription, Producer $eProducer, int $position): ?string {

		$id = $this->payment($eSubscription, $position)['id'];

		$html = $this->renderRoute('ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].'/reglements?mode=scheduled');

		if(preg_match('/subscriptionPayment:doPostpone" post-id="'.$id.'"[^>]*>Reporter au ([0-9]{2})\/([0-9]{2})</', $html, $matches) !== 1) {

			$this->assertFalse(str_contains($html, 'doPostpone" post-id="'.$id.'"'), 'le report se lit dans une autre forme');

			return NULL;

		}

		foreach($this->payments($eSubscription) as $eSubscriptionPayment) {
			if(date('d/m', strtotime($eSubscriptionPayment['dueAt'])) === $matches[1].'/'.$matches[2]) {
				return $eSubscriptionPayment['dueAt'];
			}
		}

		return $matches[1].'/'.$matches[2];

	}

}
?>
