<?php
namespace amap;

/**
 * Le contrat d'un producteur qui ne fait plus partie de l'AMAP et livre encore les souscriptions signées :
 * il n'en prend plus aucune, et le bureau le lit jusqu'à son terme.
 *
 * Bogues tenus :
 * 1. le contrat se dit encore ouvert aux souscriptions, avec « Inscrire un adhérent », qui mène à un refus ;
 * 2. un brouillon posé avant le départ se signe encore, et engage l'adhérent chez un producteur parti ;
 * 3. une place libérée se propose encore à qui attend sur la liste ;
 * 4. depuis la fiche d'un adhérent, la souscription et son contrat mènent à une page qui n'existe pas ;
 * 5. les paramètres disent « Vous ne livrez plus cette AMAP. » à qui y livre encore ;
 * 6. la fenêtre « Quitter cette AMAP » tait les contrats encore ouverts et l'argent à rendre ;
 * 7. l'invité d'un second adhérent lit que l'AMAP est fermée, alors que seul le producteur est parti ;
 * 8. la liste des contrats réclame encore la signature d'un adhérent, que le départ du producteur ou la
 *    fermeture de l'AMAP refuse, comme les produits d'un brouillon qui ne se publiera pas et la
 *    reconduction d'un contrat terminé ;
 * 9. l'adresse « Souscrire » d'un tel contrat rend une page qui n'existe pas, et renvoie qui n'y a qu'un
 *    brouillon vers des contrats où il n'en lit aucun ;
 * 10. le bureau ne trouve plus les contrats d'un producteur parti qui livre encore, ni dans l'onglet
 *    Contrats, ni depuis sa ligne ;
 * 11. ce producteur se compte dans « Anciens » dès son départ, quand la fenêtre l'annonce après sa
 *    dernière livraison ;
 * 12. les chiffres du tableau de bord perdent ses contrats, ses adhérents et leurs souscriptions dès son
 *    départ, alors qu'il les livre encore ;
 * 13. l'écran d'inscription de son contrat rend un refus nu au bureau, et lui parle de lui comme d'un autre.
 *
 * Lancement : dev/test package=amap file=ProducerGone
 */
class ProducerGoneTest extends SubscriptionFixtureTest {

	public function testTheContractNoLongerSaysItIsOpen(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract] = $this->goneScene();

		$this->assertEquals([Contract::STAGE_OPEN, TRUE], $this->offered($eContract), 'témoin : le contrat ne prend pas de souscription avant le départ');

		$this->archive($eContract);

		$this->assertEquals([Contract::STAGE_CLOSED, FALSE], $this->offered($eContract), 'le contrat d\'un producteur parti se dit encore ouvert, ou propose d\'inscrire');

	}

	public function testASharedSubscriptionIsNotSaidToBeOfAClosedAmap(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, , , $eSubscription] = $this->goneScene();

		$refusal = fn() => new SubscriptionInvitation([
			'subscription' => SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection())
		])->getShareRefusal();

		$this->assertEquals(NULL, $refusal(), 'témoin : la souscription ne se partage pas avant le départ');

		$this->archive($eContract);

		$this->assertEquals('producer.retired', $refusal(), 'l\'invité ne lit pas que le producteur est parti');

	}

	public function testADraftIsNoLongerSigned(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eSubscriptionDraft] = $this->goneScene();

		$this->archive($eContract);

		$this->connect($this->userEmployee);

		$action = $this->executePage('amap/subscription:doSign', ['id' => $eSubscriptionDraft['id']] + $this->consent());

		$this->assertDiffer([\ReloadAction::class, NULL], $action, 'la signature passe chez un producteur parti');
		$this->assertEquals(Subscription::DRAFT, SubscriptionLib::getById($eSubscriptionDraft['id'])['status'], 'le brouillon engage l\'adhérent chez un producteur parti');

		$this->forgetSeed();

		$html = $this->renderRoute('amap/'.$eStructureAmap['id'].'/souscriptions/'.$eSubscriptionDraft['id']);

		$this->assertTrue(str_contains($html, s("Le producteur ne fait plus partie de l'AMAP.")), 'la fiche ne dit pas pourquoi le brouillon ne se signe plus');
		$this->assertFalse(str_contains($html, s("L'AMAP est fermée.")), 'la fiche dit fermée une AMAP que seul le producteur a quittée');

	}

	public function testAFreedPlaceIsNoLongerOffered(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract] = $this->goneScene();

		$this->tune($eContract, ['places' => 5]);

		$this->assertTrue($this->waiting($eContract)->acceptOffer(), 'témoin : la place ne se propose pas avant le départ');

		$this->archive($eContract);

		$this->assertFalse($this->waiting($eContract)->acceptOffer(), 'une place se propose chez un producteur parti');

	}

	public function testTheBureauStillReadsTheContract(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, , $eCustomer, $eSubscription] = $this->goneScene();

		$this->archive($eContract);

		$this->connect(self::USER);

		$sheet = $this->renderRoute('adherent/'.$eCustomer['id']);
		$url = SubscriptionUi::urlCollectiveForCustomer($eSubscription, $eCustomer);

		$this->assertTrue(str_contains(html_entity_decode($sheet, ENT_QUOTES), $url), 'témoin : la fiche de l\'adhérent ne mène pas à la souscription');

		$name = encode($eContract['name']);
		$back = ProducerUi::urlSheet($eContract['producer']).'"';

		foreach([
			$url,
			ContractUi::urlContract($eStructureAmap, $eContract),
			ContractUi::urlContract($eStructureAmap, $eContract, 'distributions'),
			ContractUi::urlContract($eStructureAmap, $eContract, 'produits'),
			ContractUi::urlContract($eStructureAmap, $eContract, 'reglages'),
			ContractUi::url($eStructureAmap, $eContract['producer'])
		] as $address) {

			$html = $this->renderRoute(ltrim($address, '/'));

			$this->assertTrue(str_contains($html, $name), $address.' ne s\'ouvre pas au bureau');
			$this->assertFalse(str_contains($html, $back), $address.' mène à la fiche du producteur, qui n\'existe plus');

		}

		$sheet = ltrim(ProducerUi::urlSheet($eContract['producer']), '/');

		$this->assertEquals('NotExistsAction', $this->renderRoute($sheet), 'la fiche du producteur parti s\'ouvre au bureau');

		$this->assertEquals('NotAllowedAction', $this->renderRoute($sheet.'/contrats/creer'), 'le bureau crée un contrat chez un producteur parti');

		$enroll = $this->renderRoute($sheet.'/contrats/'.$eContract['id'].'/inscrire');

		$this->assertTrue(str_contains(html_entity_decode($enroll, ENT_QUOTES), 'Le producteur ne fait plus partie de l\'AMAP.'), 'le bureau ne lit pas pourquoi il n\'inscrit plus chez un producteur parti');
		$this->assertFalse(str_contains($enroll, '/amap/subscription:doCreate'), 'le bureau inscrit chez un producteur parti');

		// Il livre encore, donc son espace s'ouvre : la même page lui parle de lui.
		$this->connect($this->userProducer);

		$enroll = html_entity_decode($this->renderRoute('ferme/'.$this->structureFirst.'/amap/'.$eContract['producer']['id'].'/contrats/'.$eContract['id'].'/inscrire'), ENT_QUOTES);

		$this->assertEquals([TRUE, FALSE], [str_contains($enroll, 'Vous ne faites plus partie de l\'AMAP.'), str_contains($enroll, 'Le producteur ne fait plus partie')], 'le producteur parti lit qu\'un autre est parti : '.substr($enroll, 0, 80));

	}

	public function testTheSettingsSayUntilWhenHeDelivers(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, , , , $cDistribution] = $this->goneScene();

		$this->archive($eContract);

		$this->connect($this->userProducer);

		$html = $this->renderRoute('ferme/'.$this->structureFirst.'/amap/'.$eContract['producer']['id'].'/retrait');

		$this->assertFalse(str_contains($html, s("Vous ne livrez plus cette AMAP.")), 'les paramètres disent que le producteur ne livre plus, quand il doit encore ses paniers');
		$this->assertTrue(str_contains($html, \util\DateUi::numeric($this->getDeliveryDate($cDistribution->last()), \util\DateUi::DATE)), 'les paramètres ne disent pas jusqu\'à quand il livre');

	}

	public function testTheLeavingPanelSaysWhatRemains(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, , , $eSubscription] = $this->goneScene();

		$this->tune($eContract, ['paymentMode' => Contract::WALLET]);

		$html = $this->leavePanel($eContract);

		$this->assertTrue(str_contains($html, encode($eContract['name'])), 'la fenêtre tait le contrat encore ouvert aux souscriptions');
		$this->assertFalse(str_contains($html, s("à rendre")), 'témoin : la fenêtre parle d\'argent à rendre quand aucune cagnotte n\'en porte');

		$this->connect($this->userProducer);

		// Bien au-delà des paniers que la souscription prendra : le reste est à rendre.
		$this->executePage('amap/wallet:doCredit', [
			'id' => $eContract['producer']['id'], 'customer' => $eSubscription['customerProducer']['id'],
			'amount' => '500', 'method' => $this->methodCash(), 'paidAt' => \Clock::date()
		]);

		$this->assertTrue(
			str_contains($this->leavePanel($eContract), s("Vous aurez {amount} de cagnotte à rendre à un adhérent.", ['amount' => \util\TextUi::money(472.0)])),
			'la fenêtre tait l\'argent à rendre, ou compte ce que les huit paniers à 3,50 € prendront'
		);

		$this->tune($eContract, ['subscriptionEndAt' => $this->day(-1)]);

		$this->assertFalse(str_contains($this->leavePanel($eContract), encode($eContract['name'])), 'la fenêtre annonce la fermeture d\'un contrat déjà clos');

	}

	public function testNoSignatureIsAwaitedOnceRefused(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract] = $this->goneScene();

		$this->assertEquals([1, TRUE], $this->awaited($eContract), 'témoin : la liste ne réclame pas la signature du brouillon avant le départ');

		// En direct : `StructureLib::close()` ne se joue pas dans la transaction d'un test, qui ne juge que le statut.
		\structure\Structure::model()->update($eStructureAmap, ['status' => \structure\Structure::CLOSED]);

		$this->assertEquals([0, FALSE], $this->awaited($eContract), 'la liste réclame une signature que la fermeture de l\'AMAP refuse');

		\structure\Structure::model()->update($eStructureAmap, ['status' => \structure\Structure::ACTIVE]);

		$this->archive($eContract);

		$this->assertEquals([0, FALSE], $this->awaited($eContract), 'la liste réclame une signature que le départ du producteur refuse');

	}

	public function testNoDraftNorRenewalIsAwaitedInAClosedAmap(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract] = $this->goneScene();

		$this->connect($this->userProducer);

		$eContractDraft = $this->contract($this->producer($eContract), $eContract['startAt'], $eContract['endAt']);

		$this->setClock(date('Y-m-d', strtotime($eContract['endAt'].' +1 day')).' 08:00:00');

		$this->assertEquals([TRUE, TRUE], $this->prepared($eContract, $eContractDraft), 'témoin : la liste ne réclame ni les produits du brouillon ni la reconduction');

		\structure\Structure::model()->update($eStructureAmap, ['status' => \structure\Structure::CLOSED]);

		$this->assertEquals([FALSE, FALSE], $this->prepared($eContract, $eContractDraft), 'la liste réclame un geste que la fermeture de l\'AMAP refuse');

	}

	public function testTheSubscribePageSaysWhyItIsClosed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eSubscriptionDraft] = $this->goneScene();

		$this->assertEquals('RedirectAction', $this->subscribePage($eStructureAmap, $eContract), 'témoin : le brouillon ne mène pas à l\'onglet Contrats tant qu\'il se signe');

		$this->archive($eContract);

		$reason = s("Le producteur ne fait plus partie de l'AMAP.");

		$this->assertTrue(str_contains($this->subscribePage($eStructureAmap, $eContract), $reason), 'qui n\'a qu\'un brouillon ne lit pas pourquoi le contrat est fermé');

		$this->connect(self::USER);
		SubscriptionLib::delete(SubscriptionLib::getById($eSubscriptionDraft['id'], Subscription::getSelection()));

		$this->assertTrue(str_contains($this->subscribePage($eStructureAmap, $eContract), $reason), 'l\'adresse d\'un contrat publié rend une page qui n\'existe pas');

	}

	public function testTheDashboardStillCountsWhatHeDelivers(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eSubscriptionDraft, $eCustomer, $eSubscription] = $this->goneScene();

		$this->connect(self::USER);
		$figures = DashboardLib::getFigures($eStructureAmap, \Clock::date());

		$this->assertEquals(['producers' => 1, 'customers' => 1, 'subscriptions' => 1], $figures, 'témoin : le tableau de bord compte son contrat');

		$this->archive($eContract);

		$this->assertEquals($figures, DashboardLib::getFigures($eStructureAmap, \Clock::date()), 'il livre encore, et le tableau de bord ne le compte plus');

		$this->connect($this->userProducer);
		SubscriptionLib::cancel(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()), [
			'endAt' => $eSubscription->getEndAtEmpty(), 'canceledReason' => 'Fin', 'canceledBy' => Subscription::PRODUCER, 'notify' => '0'
		]);

		$this->connect(self::USER);
		$this->assertEquals(['producers' => 0, 'customers' => 0, 'subscriptions' => 0], DashboardLib::getFigures($eStructureAmap, \Clock::date()), 'il ne doit plus rien, et le tableau de bord le compte toujours');

	}

	public function testTheBureauFindsTheContractsOfAGoneProducer(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, , , $eSubscription] = $this->goneScene();

		$contract = ContractUi::urlContract($eStructureAmap, $eContract);
		$contracts = ContractUi::url($eStructureAmap, $eContract['producer']);

		$this->assertEquals([TRUE, FALSE], [str_contains($this->bureauPage($eStructureAmap, '/contrats'), 'href="'.$contract), str_contains($this->bureauPage($eStructureAmap), 'href="'.$contracts.'"')], 'témoin : l\'onglet tait le contrat avant le départ, ou la ligne n\'ouvre pas la fiche');

		$this->archive($eContract);

		$tab = $this->bureauPage($eStructureAmap, '/contrats');

		$this->assertTrue(str_contains($tab, 'href="'.$contract), 'l\'onglet Contrats perd le contrat d\'un producteur qui livre encore');
		$this->assertFalse(str_contains($tab, 'href="'.ProducerUi::urlSheet($eContract['producer']).'"'), 'l\'onglet mène à une fiche qui n\'existe plus');
		$this->assertTrue(str_contains($this->bureauPage($eStructureAmap), 'href="'.$contracts.'"'), 'la ligne du producteur ne mène pas à ses contrats');

		$data = $this->viewData('ferme/'.$eStructureAmap['id'].'/producteurs');

		$this->assertEquals([1, 0], [$data->counts[Producer::ACTIVE], $data->counts[Producer::ARCHIVED]], 'un producteur qui livre encore se compte parmi les anciens');

		// Sa dernière livraison passée, il rejoint les anciens. En direct : le test ne juge pas la résiliation.
		SubscriptionDistribution::model()
			->whereSubscription($eSubscription)
			->update(['status' => SubscriptionDistribution::ABSENT]);

		$data = $this->viewData('ferme/'.$eStructureAmap['id'].'/producteurs', ['status' => Producer::ARCHIVED]);

		$this->assertEquals([0, 1], [$data->counts[Producer::ACTIVE], $data->counts[Producer::ARCHIVED]], 'sa dernière livraison passée, il n\'est pas parmi les anciens');
		$this->assertEquals([$eContract['producer']['id']], $data->cProducer->getColumn('id'), 'la liste des anciens ne le montre pas');
		$this->assertFalse(str_contains($this->bureauPage($eStructureAmap, '/contrats'), 'href="'.$contract), 'l\'onglet garde les contrats d\'un ancien producteur');

	}

	/** Les signatures que la page Contrats du producteur réclame, comptées et lues à l'écran. */
	private function awaited(Contract $eContract): array {

		$this->connect($this->userProducer);
		$this->forgetSeed();

		$path = 'ferme/'.$this->structureFirst.'/amap/'.$eContract['producer']['id'].'/contrats';

		return [
			$this->viewData($path)->cContract[$eContract['id']]['subscriptionsToSign'],
			str_contains($this->renderRoute($path), p("{value} adhérent à faire signer", "{value} adhérents à faire signer", 1))
		];

	}

	/** Les produits que le brouillon attend, et la reconduction que le contrat terminé attend. */
	private function prepared(Contract $eContract, Contract $eContractDraft): array {

		$this->connect($this->userProducer);
		$this->forgetSeed();

		$data = $this->viewData('ferme/'.$this->structureFirst.'/amap/'.$eContract['producer']['id'].'/contrats');

		return [
			$data->cContract->mergeCollection($data->cContractFinished)->find(fn(Contract $e) => $e->is($eContractDraft))->first()['productsMissing'],
			$data->cContractFinished[$eContract['id']]['renewable']
		];

	}

	private function subscribePage(\structure\Structure $eStructureAmap, Contract $eContract): string {

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		return html_entity_decode($this->renderRoute('amap/'.$eStructureAmap['id'].'/contrats/'.$eContract['id'].'/souscrire'), ENT_QUOTES);

	}

	private function bureauPage(\structure\Structure $eStructureAmap, string $tab = ''): string {

		$this->connect(self::USER);
		$this->forgetSeed();

		return $this->renderRoute('ferme/'.$eStructureAmap['id'].'/producteurs'.$tab);

	}

	/**
	 * Un contrat pas encore commencé et ouvert aux souscriptions, avec la souscription signée de Gisèle et
	 * le brouillon de Hugo, qui a un compte.
	 */
	private function goneScene(): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eCustomer = $this->customer($eStructureAmap, 'Gisèle');
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$eCustomerDraft = $this->customer($eStructureAmap, 'Hugo', $this->getUser($this->userEmployee), 'zzhugo-parti@example.org');
		$eSubscriptionDraft = $this->subscribe($eStructureAmap, $eContract, $this->post($eContract, $eCustomerDraft, $eProduct, $ePoint, $cDistribution->getIds()));

		return [$eStructureAmap, ContractLib::getById($eContract['id']), $eSubscriptionDraft, $eCustomer, SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()), $cDistribution];

	}

	/** Le retrait par la page, au nom du bureau, qui garde la souscription de Gisèle. */
	private function archive(Contract $eContract): void {

		$this->connect(self::USER);

		$leave = Subscription::model()
			->select('id')
			->whereContract($eContract)
			->whereStatus(Subscription::SIGNED)
			->getCollection()
			->getIds();

		$action = $this->executePageAction('amap/producer:doArchive', ['id' => $eContract['producer']['id'], 'origin' => 'producer', 'leave' => array_fill_keys($leave, CustomerLib::LEAVE_KEEP)]);

		$this->assertEquals(\RedirectAction::class, $action === NULL ? NULL : get_class($action), 'témoin : le retrait est refusé');

	}

	/** L'étape que l'écran du producteur montre, et s'il y propose d'inscrire un adhérent. */
	private function offered(Contract $eContract): array {

		$this->connect($this->userProducer);
		$this->forgetSeed();

		$html = $this->renderRoute('ferme/'.$this->structureFirst.'/amap/'.$eContract['producer']['id'].'/contrats/'.$eContract['id']);

		return [
			ContractLib::getById($eContract['id'])->getStageShown(FALSE),
			str_contains($html, '/contrats/'.$eContract['id'].'/inscrire')
		];

	}

	private function waiting(Contract $eContract): ContractWaiting {
		return new ContractWaiting(['status' => ContractWaiting::LISTED, 'contract' => ContractLib::getById($eContract['id']), 'placesLeft' => 3]);
	}

	private function leavePanel(Contract $eContract): string {

		$this->connect($this->userProducer);
		$this->forgetSeed();

		$action = $this->executePageAction('amap/producer:leave', ['id' => $eContract['producer']['id']], 'GET');
		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);
		$panel = $this->getView('amap/producer', 'leave');

		return html_entity_decode(new \ReflectionProperty(\View::class, 'callback')->getValue($panel)->call($panel, $data, new \PanelTemplate())->body, ENT_QUOTES);

	}

}
