<?php
namespace amap;

/**
 * Les gardes du contrat que `build()` juge avant la transaction, rejugées sous verrou par le Lib :
 *
 * 1. un brouillon publié par deux envois partis ensemble ne s'ouvre qu'une fois : le second, qui a
 *    passé `acceptPublish` sur le brouillon lu avant le premier, est refusé sous le verrou et
 *    n'envoie rien (`ContractLib::lockDraft()`) ;
 * 2. le régime d'absence, l'option qui fige la commande à la clôture et la clôture avancée sous
 *    elle, jugés libres par `build()` avant qu'une signature ou une absence soit validée, sont
 *    refusés par `ContractLib::update()` sur ce que la base porte sous le verrou, et rien ne s'écrit ;
 * 3. témoin : une clôture reculée passe toujours, une souscription signée ou non.
 *
 * La course se rejoue dans l'ordre où elle se perd : l'élément est construit comme `build()` l'a
 * laissé, puis la signature ou l'absence se valide, puis le Lib écrit. `ContractLib::update()` est
 * appelé sans `build()` : c'est la fenêtre entre les deux que le test éprouve, et les valeurs postées
 * sont celles que `build()` a acceptées sur le contrat d'avant.
 *
 * Décor : `SubscriptionFixtureTest`, un contrat ouvert sur une saison tenue.
 *
 * Lancement : dev/test package=amap file=ContractLock
 */
class ContractLockTest extends SubscriptionFixtureTest {

	public function testPublishTwiceOpensOnce(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContractOpen, $eProduct, , $cDistribution] = $this->scene(4);

		$eContract = $this->contract(
			$this->producer($eContractOpen),
			$this->getDeliveryDate($this->nth($cDistribution, 0)),
			$this->getDeliveryDate($this->nth($cDistribution, 3))
		);

		$this->line($eContract, $eProduct, $this->ownCatalog($this->shop($eStructureAmap)));

		$eContract = ContractLib::getByProducerAndId($this->producer($eContract), $eContract['id']);
		$eContractSecond = clone $eContract;

		$fw = new \FailWatch();

		ContractLib::publish($eContract);

		$this->assertTrue($fw->ok(), 'témoin : la première publication est refusée : '.json_encode($fw->get()));

		$refused = NULL;

		try {
			ContractLib::publish($eContractSecond);
		} catch(\NotExpectedAction $e) {
			$refused = $e;
		}

		$this->assertTrue($refused !== NULL, 'la seconde publication, partie sur le brouillon lu avant la première, rouvre le contrat et renvoie ses courriels');

	}

	public function testAbsenceRegimeAfterAnAbsence(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(4);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Noé'), $eProduct, $ePoint, $cDistribution);

		$eContractBuilt = $this->read($eContract);
		$eContractBuilt['absence'] = Contract::DEDUCT;

		$this->absent($eSubscription, $this->nth($cDistribution, 0), $this->nth($cDistribution, 1));

		$fw = new \FailWatch();

		ContractLib::update($eContractBuilt, ['absence']);

		$this->assertTrue($fw->has('Contract::absence.locked'), 'le régime change sans refus après une absence validée pendant l\'envoi');
		$this->assertEquals(Contract::POSTPONE, $this->read($eContract)['absence'], 'le régime change après une absence validée pendant l\'envoi');

	}

	public function testClosesOrderAfterASignature(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(4);

		$this->tune($eContract, ['subscriptionEndAt' => $this->day(20), 'subscriptionEndClosesOrder' => FALSE]);

		$eContractBuilt = $this->read($eContract);
		$eContractBuilt['subscriptionEndClosesOrder'] = TRUE;

		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Noé'), $eProduct, $ePoint, $cDistribution);

		$fw = new \FailWatch();

		ContractLib::update($eContractBuilt, ['subscriptionEndClosesOrder']);

		$this->assertTrue($fw->has('Contract::subscriptionEndClosesOrder.signed'), 'l\'option change sans refus après une signature validée pendant l\'envoi');
		$this->assertFalse($this->read($eContract)['subscriptionEndClosesOrder'], 'l\'option change après une signature validée pendant l\'envoi');

	}

	public function testSubscriptionEndAdvancedAfterASignature(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(4);

		$this->tune($eContract, ['subscriptionEndAt' => $this->day(20), 'subscriptionEndClosesOrder' => TRUE]);

		$eContractBuilt = $this->read($eContract);
		$eContractBuilt['subscriptionEndAt'] = $this->day(10);

		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Noé'), $eProduct, $ePoint, $cDistribution);

		$fw = new \FailWatch();

		ContractLib::update($eContractBuilt, ['subscriptionEndAt']);

		$this->assertTrue($fw->has('Contract::subscriptionEndAt.closesOrder'), 'la clôture avance sans refus après une signature validée pendant l\'envoi');
		$this->assertEquals($this->day(20), $this->read($eContract)['subscriptionEndAt'], 'la clôture avance après une signature validée pendant l\'envoi');

		$eContractBuilt = $this->read($eContract);
		$eContractBuilt['subscriptionEndAt'] = $this->day(30);

		$fw = new \FailWatch();

		ContractLib::update($eContractBuilt, ['subscriptionEndAt']);

		$this->assertTrue($fw->ok(), 'témoin : la clôture reculée est refusée : '.json_encode($fw->get()));
		$this->assertEquals($this->day(30), $this->read($eContract)['subscriptionEndAt'], 'témoin : la clôture reculée ne s\'écrit pas');

	}

	private function read(Contract $eContract): Contract {
		return ContractLib::getByProducerAndId($this->producer($eContract), $eContract['id']);
	}

	/**
	 * L'absence posée par écriture directe, comme `DistributionUpdateHoldersLockTest::absent()` :
	 * `build()` aurait vérifié que la date d'accueil appartient au contrat, ce que le décor garantit
	 * par construction.
	 */
	private function absent(Subscription $eSubscription, Distribution $eDistribution, Distribution $eDistributionHost): void {

		$eSubscriptionDistribution = SubscriptionDistribution::model()
			->select(SubscriptionDistribution::getSelection())
			->whereSubscription($eSubscription)
			->whereDistribution($eDistribution)
			->get();

		$eSubscriptionDistribution['status'] = SubscriptionDistribution::ABSENT;
		$eSubscriptionDistribution['postponedTo'] = $eDistributionHost;

		SubscriptionDistributionLib::update($eSubscriptionDistribution, ['status', 'postponedTo']);

	}

}
?>
