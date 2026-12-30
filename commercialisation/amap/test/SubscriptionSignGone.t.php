<?php
namespace amap;

/**
 * Le brouillon laissé avant la sortie de l'AMAP : un ancien adhérent ne le signe plus, ni par son geste ni par
 * celui du producteur, et le signe de nouveau une fois réintégré par le bureau.
 */
class SubscriptionSignGoneTest extends SubscriptionFixtureTest {

	public function testAFormerMemberNoLongerSigns(): void {

		$eSubscription = $this->draftScene();

		$this->retire($eSubscription);

		foreach(['adhérent' => $this->userEmployee, 'producteur' => $this->userProducer] as $signer => $user) {

			$this->connect($user);

			$this->assertEquals([\FailAction::class, 'amap\\Subscription::customer.gone'], $this->executePage('amap/subscription:sign', ['id' => $eSubscription['id']], 'GET'), $signer.' : le panneau de signature s\'ouvre encore');
			$this->assertEquals([\FailAction::class, 'amap\\Subscription::customer.gone'], $this->sign($eSubscription), $signer.' : la signature ne dit pas le départ de l\'AMAP');

		}

		$this->assertEquals(Subscription::DRAFT, $this->getStatus($eSubscription), 'un ancien adhérent a signé');

		$eSubscriptionRead = SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection());

		$this->assertEquals(SubscriptionLib::REFUSED_CUSTOMER_GONE, $eSubscriptionRead->getSignClosed(), 'la fiche du brouillon ne dit pas la cause');
		$this->assertFalse($eSubscriptionRead->assertSign(), 'la fiche du brouillon offre encore la signature');

	}

	public function testAReinstatedMemberSignsAgain(): void {

		$eSubscription = $this->draftScene();

		$this->retire($eSubscription);
		$this->connect(self::USER);
		$this->executePage('amap/customer:doRestore', ['id' => $eSubscription['customer']['id'], 'notify' => 0]);

		$this->connect($this->userEmployee);
		$this->sign($eSubscription);

		$this->assertEquals(Subscription::SIGNED, $this->getStatus($eSubscription), 'un adhérent réintégré ne signe pas son brouillon');

	}

	/** La fiche lue active par la page, et retirée par le bureau avant que la signature n'écrive. */
	public function testTheRetirementIsReadUnderTheLock(): void {

		$eSubscription = $this->draftScene();
		$eSubscriptionRead = SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection());

		$this->retire($eSubscription);
		$this->connect($this->userEmployee);

		$this->assertEquals(\selling\Customer::ACTIVE, $eSubscriptionRead['customer']['status'], 'témoin : la fiche relue par la page est déjà retirée');

		try {
			SubscriptionLib::sign($eSubscriptionRead, $this->consent());
			$refused = NULL;
		} catch(\FailAction $action) {
			$refused = $action->getMessage();
		}

		$this->assertEquals('amap\\Subscription::customer.gone', $refused, 'la signature se fie à la fiche lue avant le retrait');
		$this->assertEquals(Subscription::DRAFT, $this->getStatus($eSubscription), 'la souscription est signée après le retrait');

	}

	private function draftScene(): Subscription {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eCustomer = $this->customer($eStructureAmap, 'Lison', $this->getUser($this->userEmployee));

		$this->connect($this->userProducer);

		$eSubscription = $this->subscribe($eStructureAmap, $eContract, $this->post($eContract, $eCustomer, $eProduct, $ePoint, $cDistribution->getIds()));

		$this->assertEquals(Subscription::DRAFT, $this->getStatus($eSubscription), 'témoin : le producteur ne laisse pas un brouillon');

		return $eSubscription->merge(['customer' => $eCustomer]);

	}

	private function retire(Subscription $eSubscription): void {

		$this->connect(self::USER);
		$this->executePage('amap/customer:doRetire', ['id' => $eSubscription['customer']['id'], 'notify' => 0]);

		$this->assertEquals(\selling\Customer::INACTIVE, \selling\Customer::model()->select(['status'])->whereId($eSubscription['customer'])->get()['status'], 'témoin : le bureau ne retire pas l\'adhérent');

	}

	private function sign(Subscription $eSubscription): array {
		return $this->executePage('amap/subscription:doSign', ['id' => $eSubscription['id'], 'origin' => 'subscription'] + $this->consent());
	}

	private function getStatus(Subscription $eSubscription): string {
		return Subscription::model()->select(['status'])->whereId($eSubscription)->get()['status'];
	}

}
?>
