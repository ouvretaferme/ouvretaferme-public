<?php
namespace amap;

/**
 * Une souscription signée garde les conditions particulières que l'adhérent a acceptées.
 *
 * Ce qui s'y prouve, par les routes et sur le document d'engagement :
 * 1. le producteur change, retire ou ajoute des conditions après la signature : le document garde ce
 *    qui a été accepté, et n'affirme rien à qui n'a rien accepté ;
 * 2. un brouillon lit le texte du jour, et rien ne s'y garde avant la signature ;
 * 3. chacun des quatre gestes qui signent garde le texte de son contrat : le brouillon, « Je
 *    m'engage », « Inscrire et signer » et l'envoi de plusieurs contrats ;
 * 4. un changement de produit garde le texte qu'il fait accepter, et l'ancienne souscription le sien ;
 * 5. des conditions changées, ajoutées ou retirées pendant la lecture arrêtent la signature : rien
 *    n'est écrit, et le formulaire reçoit le texte du jour. Le Lib le refuse aussi, sous son verrou ;
 * 6. le producteur lit que ses adhérents restent engagés sur l'ancien texte, dès qu'un a signé ;
 * 7. la reprise des souscriptions signées avant la colonne remplit celles-là, et elles seules.
 *
 * Lancement : dev/test package=amap file=SubscriptionConditions
 */
class SubscriptionConditionsTest extends SubscriptionFixtureTest {

	const SCRIPT = LIME_DIRECTORY.'/commercialisation/amap/migration/2026-12-27-amap-conditions-acceptees.php';

	const FIRST = '<main><p>Paniers retirés avant 19h30</p></main>';
	const SECOND = '<main><p>Caisses consignées</p></main>';

	const ACCEPTED = 'accepte les conditions particuli';

	public function testTheDocumentKeepsTheAcceptedConditions(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->conditionsScene();

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Alix'), $eProduct, $ePoint, $cDistribution);

		$this->assertDocument([TRUE, FALSE, TRUE], $eSubscription, 'témoin : le document d\'une souscription signée');

		$this->tune($eContract, ['conditions' => self::SECOND]);
		$this->assertDocument([TRUE, FALSE, TRUE], $eSubscription, 'conditions changées après la signature');

		$this->tune($eContract, ['conditions' => NULL]);
		$this->assertDocument([TRUE, FALSE, TRUE], $eSubscription, 'conditions retirées après la signature');

	}

	public function testConditionsAddedAfterTheSignatureAreNotClaimed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->conditionsScene(NULL);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Bilal'), $eProduct, $ePoint, $cDistribution);

		$this->tune($eContract, ['conditions' => self::FIRST]);

		$this->assertDocument([FALSE, FALSE, FALSE], $eSubscription, 'conditions ajoutées après la signature');

	}

	public function testADraftFollowsTheConditionsOfTheDay(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->conditionsScene();

		$eSubscription = $this->subscribe($eStructureAmap, $eContract, $this->post($eContract, $this->customer($eStructureAmap, 'Colin'), $eProduct, $ePoint, $cDistribution->getIds()));

		$this->assertEquals(NULL, $this->kept($eSubscription), 'un brouillon garde des conditions que personne n\'a acceptées');

		$this->tune($eContract, ['conditions' => self::SECOND]);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscription:doSign', ['id' => $eSubscription['id']] + $this->consent($eContract)), 'la signature du texte du jour est refusée');
		$this->assertEquals(self::SECOND, $this->kept($eSubscription), 'le brouillon signé ne garde pas le texte du jour');

	}

	public function testEachWayOfSigningKeepsItsConditions(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->conditionsScene();

		$eCustomerMember = $this->customer($eStructureAmap, 'Dalia', $this->getUser($this->userEmployee));
		$eCustomerEnrolled = $this->customer($eStructureAmap, 'Eliott');

		$this->connect($this->userEmployee);
		$this->assertEquals(\RedirectAction::class, $this->executePage('amap/subscription:doSubscribe', $this->post($eContract, $eCustomerMember, $eProduct, $ePoint, $cDistribution->getIds()) + $this->consent($eContract))[0], '« Je m\'engage » est refusé');

		$this->connect($this->userProducer);
		$this->assertEquals(\RedirectAction::class, $this->executePage('amap/subscription:doSignCreate', $this->post($eContract, $eCustomerEnrolled, $eProduct, $ePoint, $cDistribution->getIds()) + ['origin' => 'contract'] + $this->consent($eContract))[0], '« Inscrire et signer » est refusé');

		$this->assertEquals(
			[self::FIRST, self::FIRST],
			[$this->kept($this->subscriptionOf($eContract, $eCustomerMember)), $this->kept($this->subscriptionOf($eContract, $eCustomerEnrolled))],
			'« Je m\'engage » ou « Inscrire et signer » ne garde pas les conditions acceptées'
		);

	}

	public function testTwoContractsKeepTheirOwnConditions(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eContractSecond, $eCustomer, $input] = $this->selectionScene();

		$this->assertEquals([\RedirectAction::class, NULL], $this->executePage('amap/subscription:doSubscribeSelection', $input), 'l\'envoi des deux contrats est refusé');

		$this->assertEquals(
			[self::FIRST, self::SECOND],
			[$this->kept($this->subscriptionOf($eContract, $eCustomer)), $this->kept($this->subscriptionOf($eContractSecond, $eCustomer))],
			'chaque souscription ne garde pas les conditions de son contrat'
		);

	}

	/** Un seul des deux contrats a changé : aucun ne se signe, et seul celui-là se relit. */
	public function testOneContractChangedStopsTheWholeSending(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eContractSecond, $eCustomer, $input] = $this->selectionScene();

		$this->tune($eContractSecond, ['conditions' => '<main><p>Caisses rapportées le jeudi</p></main>']);

		$data = $this->changedData('amap/subscription:doSubscribeSelection', $input);

		$this->assertEquals([$eContractSecond['id']], array_values($data->cContractChanged->getIds()), 'le formulaire ne montre pas le seul contrat qui a changé');
		$this->assertTrue($this->subscriptionOf($eContract, $eCustomer)->empty() and $this->subscriptionOf($eContractSecond, $eCustomer)->empty(), 'un contrat se signe alors que l\'autre a changé');

		$blocks = SubscriptionUi::getConditionsChanged($data->cContract, $data->cContractChanged, $data->origin, $data->forOther);

		$this->assertEquals(['amap-conditions-'.$eContractSecond['id'], 'amap-conditions-accept'], array_keys($blocks), 'la réponse ne remplace pas le texte du contrat changé et la case');
		$this->assertTrue(str_contains($blocks['amap-conditions-'.$eContractSecond['id']], 'Caisses rapportées le jeudi'), 'la réponse ne porte pas le nouveau texte');
		$this->assertTrue(str_contains($blocks['amap-conditions-accept'], 'name="acceptConditions"') and str_contains($blocks['amap-conditions-accept'], 'checked') === FALSE, 'la case ne revient pas décochée');

		// Le formulaire renvoyé avec ce que la réponse a montré se signe.
		$this->assertEquals([\RedirectAction::class, NULL], $this->executePage('amap/subscription:doSubscribeSelection', $this->consent($eContract, $eContractSecond) + $input), 'les nouvelles conditions relues, l\'envoi est encore refusé');

	}

	public function testConditionsChangedWhileReadingStopTheSignature(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->conditionsScene();

		foreach([
			'changées' => ['Fanny', self::FIRST, self::SECOND],
			'ajoutées' => ['Gilles', NULL, self::FIRST],
			'retirées' => ['Hélène', self::FIRST, NULL]
		] as $case => [$firstName, $before, $after]) {

			$this->tune($eContract, ['conditions' => $before]);

			$input = $this->post($eContract, $this->customer($eStructureAmap, $firstName), $eProduct, $ePoint, $cDistribution->getIds());
			$eSubscription = $this->subscribe($eStructureAmap, $eContract, $input);
			$consent = $this->consent($eContract);

			$this->tune($eContract, ['conditions' => $after]);

			$data = $this->changedData('amap/subscription:doSign', ['id' => $eSubscription['id']] + $consent);
			$blocks = SubscriptionUi::getConditionsChanged($data->cContract, $data->cContractChanged, $data->origin, $data->forOther);
			$block = $blocks['amap-conditions-'.$eContract['id']];

			// Le bureau signe pour l'adhérent : la case ne parle pas à la première personne.
			$this->assertEquals($after !== NULL, str_contains($blocks['amap-conditions-accept'], 'L\'adhérent accepte'), 'conditions '.$case.' : la case ne suit pas le texte, ou parle au nom d\'un tiers');

			$this->assertEquals([$after === self::SECOND, $after === self::FIRST], [str_contains($block, 'Caisses consignées'), str_contains($block, 'Paniers retirés avant 19h30')], 'conditions '.$case.' : la réponse ne montre pas le texte du jour');

			// Le producteur change encore son texte entre la page et le verrou : le Lib le relit.
			$fw = new \FailWatch();

			try {
				SubscriptionLib::sign(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()), $consent);
			} catch(\FailAction) {
			}

			$this->assertEquals(['Subscription::conditions.changed'], array_column($fw->format(), 0), 'conditions '.$case.' : le Lib signe un texte que l\'adhérent n\'a pas lu');

			$eSubscriptionRead = Subscription::model()->select(['status', 'signedAt', 'conditions'])->whereId($eSubscription)->get();

			$this->assertEquals([Subscription::DRAFT, NULL, NULL], [$eSubscriptionRead['status'], $eSubscriptionRead['signedAt'], $eSubscriptionRead['conditions']], 'conditions '.$case.' : le refus a écrit la souscription');

		}

	}

	public function testAProductChangeKeepsBothTexts(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(weeks: 20, privatePrice: 12.5);

		$this->tune($eContract, ['paymentMode' => Contract::WALLET, 'conditions' => self::FIRST]);

		$eProductOther = $this->formula($eContract, 10.0);
		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Gaby', $this->getUser($this->userEmployee)), $eProduct, $ePoint, $cDistribution);

		$this->connect($this->userEmployee);
		$this->assertEquals([\RedirectAction::class, NULL], $this->executePage('amap/subscriptionRequest:doCreate', ['subscription' => $eSubscription['id'], 'product' => $eProductOther['id']]), 'témoin : la demande de changement est refusée');

		$eSubscriptionRequest = SubscriptionRequestLib::getWaitingBySubscription($eSubscription);

		$this->connect($this->userProducer);
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionRequest:doAccept', ['id' => $eSubscriptionRequest['id']]), 'témoin : l\'accord du producteur est refusé');

		$eSubscriptionNew = SubscriptionRequestLib::getById($eSubscriptionRequest['id'], SubscriptionRequest::getSelection())['subscriptionNew'];
		$consent = $this->consent($eContract);

		$this->tune($eContract, ['conditions' => self::SECOND]);
		$this->connect($this->userEmployee);

		$this->assertFalse($this->changedData('amap/subscription:doSign', ['id' => $eSubscriptionNew['id']] + $consent)->forOther, 'l\'adhérente qui signe pour elle est prise pour un tiers');
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscription:doSign', ['id' => $eSubscriptionNew['id']] + $this->consent($eContract)), 'le nouveau texte relu, le changement ne se signe pas');

		$this->assertEquals([self::FIRST, self::SECOND], [$this->kept($eSubscription), $this->kept($eSubscriptionNew)], 'l\'ancienne et la nouvelle souscription ne gardent pas chacune son texte');

	}

	public function testTheProducerReadsWhoStaysEngagedOnTheOldText(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->conditionsScene();

		$this->subscribe($eStructureAmap, $eContract, $this->post($eContract, $this->customer($eStructureAmap, 'Hugo'), $eProduct, $ePoint, $cDistribution->getIds()));

		$isSaid = function() use ($eContract): bool {

			$eContractRead = ContractLib::getById($eContract['id'], Contract::getSelection());
			ContractLib::prepareSettings($eContractRead);

			return str_contains(new \util\FormUi()->dynamicGroup($eContractRead, 'conditions'), 'restent engagés');

		};

		$this->assertFalse($isSaid(), 'l\'écran annonce des adhérents engagés alors que rien n\'est signé');

		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Inès'), $eProduct, $ePoint, $cDistribution);

		$this->assertTrue($isSaid(), 'l\'écran ne dit pas que l\'ancien texte engage toujours ceux qui ont signé');

	}

	public function testTheUpgradeFillsWhatWasSignedBeforeTheColumn(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->conditionsScene();

		$eSubscriptionBefore = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Jade'), $eProduct, $ePoint, $cDistribution);
		$eSubscriptionKept = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Karim'), $eProduct, $ePoint, $cDistribution);
		$eSubscriptionDraft = $this->subscribe($eStructureAmap, $eContract, $this->post($eContract, $this->customer($eStructureAmap, 'Léa'), $eProduct, $ePoint, $cDistribution->getIds()));

		$script = require self::SCRIPT;

		// Sans le Lib : aucun geste ne vide la colonne, c'est l'état d'une signature d'avant le code.
		Subscription::model()->update($eSubscriptionBefore, ['conditions' => NULL]);
		$this->tune($eContract, ['conditions' => self::SECOND]);

		$this->assertFalse($script->check(), 'une signature sans son texte : la reprise reste à jouer');

		$script->run();
		$script->run();

		$this->assertTrue($script->check(), 'jouée, la reprise ne se dit pas jouée');
		$this->assertEquals(
			[self::SECOND, self::FIRST, NULL],
			[$this->kept($eSubscriptionBefore), $this->kept($eSubscriptionKept), $this->kept($eSubscriptionDraft)],
			'la reprise oublie une signature sans texte, réécrit un texte gardé ou remplit un brouillon'
		);

	}

	/** Un contrat ouvert avec ces conditions, l'AMAP connectée. */
	private function conditionsScene(?string $conditions = self::FIRST): array {

		$this->connect(self::USER);

		$scene = $this->scene();

		// Sans `build()` : le décor pose un état du contrat, pas le formulaire de ses réglages.
		$this->tune($scene[1], ['conditions' => $conditions]);

		return $scene;

	}

	/** Deux contrats de deux producteurs aux conditions différentes, et l'envoi de l'adhérente qui les prend ensemble. */
	private function selectionScene(): array {

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->conditionsScene();

		$eStructureProducer = $this->getStructure($this->structureSecond);
		$eProducer = $this->link($this->structureSecond);
		$this->hold($eProducer, $cDistribution, ...array_values(iterator_to_array($cDistribution)));

		$eContractSecond = $this->contract(
			$eProducer,
			$this->getDeliveryDate($this->nth($cDistribution, 0)),
			$this->getDeliveryDate($this->nth($cDistribution, $cDistribution->count() - 1))
		);

		$eCatalog = $this->ownCatalog($this->shop($eStructureAmap), $eStructureProducer);
		$eProductSecond = $this->product(4.0, $eStructureProducer);

		$this->offer($eCatalog, $eProductSecond, $eStructureProducer);
		$this->line($eContractSecond, $eProductSecond, $eCatalog);
		$this->tune($eContractSecond, ['conditions' => self::SECOND]);
		$this->open($eContractSecond);

		$eCustomer = $this->customer($eStructureAmap, 'Maud', $this->getUser($this->userEmployee));

		$this->connect($this->userEmployee);

		$input = ['id' => $eStructureAmap['id']] + $this->consent($eContract, $eContractSecond);

		foreach([[$eContract, $eProduct], [$eContractSecond, $eProductSecond]] as [$eContractSent, $eProductSent]) {

			$contract = $eContractSent['id'];

			$input['contract'][$contract] = $contract;
			$input['product'][$contract] = $eProductSent['id'];
			$input['number'][$contract] = 1;
			$input['shopPoint'][$contract] = $ePoint['id'];
			$input['kept'][$contract] = $cDistribution->getIds();

		}

		return [$eContract, $eContractSecond, $eCustomer, $input];

	}

	/** Ce que la route donne à la vue quand les conditions ont changé pendant la lecture. */
	private function changedData(string $page, array $input): \stdClass {

		$action = $this->executePageAction($page, $input);

		if(($action instanceof \ViewAction) === FALSE) {
			throw new \Exception('des conditions changées ne reviennent pas dans le formulaire ('.($action === NULL ? 'aucune action' : get_class($action)).')');
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

	}

	/** Les conditions gardées par la souscription. */
	private function kept(Subscription $eSubscription): ?string {

		return Subscription::model()
			->whereId($eSubscription)
			->getValue('conditions');

	}

	private function subscriptionOf(Contract $eContract, \selling\Customer $eCustomer): Subscription {

		return Subscription::model()
			->select('id')
			->whereContract($eContract)
			->whereCustomer($eCustomer)
			->get();

	}

	/** Le premier texte, le second, et la phrase qui dit les conditions acceptées, lus sur le document. */
	private function assertDocument(array $expected, Subscription $eSubscription, string $case): void {

		$document = $this->engagement($eSubscription);

		$this->assertEquals($expected, array_map(fn(string $text): bool => str_contains($document, $text), ['Paniers retirés avant 19h30', 'Caisses consignées', self::ACCEPTED]), $case);

	}

}
?>
