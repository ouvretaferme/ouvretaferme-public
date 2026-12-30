<?php
namespace amap;

/**
 * Un contrat archivé avant sa dernière livraison, et le compte de ses adhérents :
 *
 * - son bilan le disait « Livré » et chaque adhérent « Soldé » quand tout restait à livrer ;
 * - sa page proposait encore des places, que personne ne peut plus prendre ;
 * - l'onglet Adhérents comptait les brouillons et les résiliés, la liste des contrats les signés seuls ;
 * - un adhérent résilié mais servi jusqu'à une date à venir n'était compté nulle part ;
 * - le panneau d'archivage ne disait pas que les livraisons continuent, et disait gardés les engagements d'un
 *   contrat que personne n'a signé ;
 * - une commande par date se disait encore modifiable, alors que sa grille ne s'enregistre plus.
 *
 * Lancement : dev/test package=amap file=ContractArchived
 */
class ContractArchivedTest extends BalanceFixtureTest {

	public function testTheBalanceSaysWhatRemainsToDeliver(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $cDistribution] = $this->closeScene('Rosalba');
		$this->engageOther($eContract, $cDistribution, 'Philiberte');

		$this->archive($eContract);

		$h = $this->contractPage($eContract, '/bilan');

		$this->assertTrue(str_contains($h, 'Livraisons à '), 'le bilan dit livré un contrat dont tout reste à livrer');
		$this->assertTrue(str_contains($h, '16 livraisons encore à faire'), 'le bilan ne dit pas ce qui reste à livrer sur le contrat');
		$this->assertTrue(str_contains($h, ' 8 livraisons encore à faire'), 'la ligne d\'un adhérent ne dit pas ce qui reste à lui livrer');
		$this->assertFalse(str_contains($h, s("Soldé")), 'un adhérent à qui tout reste à livrer se lit soldé');

		// Le lendemain de la première livraison, elle passe des livraisons à faire aux livrées.
		$this->setClock(new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 0)))->modify('+1 day')->format('Y-m-d').' 10:00:00');

		$this->assertTrue(str_contains($this->contractPage($eContract, '/bilan'), ' 7 livraisons encore à faire'), 'la livraison passée compte encore parmi celles à faire');

		$this->setClock($this->after($cDistribution));

		$h = $this->contractPage($eContract, '/bilan');

		$this->assertTrue(str_contains($h, 'Livré à '), 'le bilan d\'un contrat entièrement livré ne le dit plus livré');
		$this->assertFalse(str_contains($h, 'encore à faire'), 'le bilan annonce des livraisons après la dernière');
		$this->assertTrue(str_contains($h, s("Soldé")), 'l\'adhérent à qui tout est livré, sans vente impayée, ne se lit plus soldé');

		// L'export suit l'écran.
		$this->assertEquals(s("Soldé"), BalanceUi::getRemainingText($this->balanceOf($eContract, $eSubscription)), 'l\'export d\'un contrat livré ne dit pas soldé');

	}

	public function testAnArchivedContractOffersNoPlace(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract] = $this->closeScene('Rosalba');

		$this->tune($eContract, ['places' => 5, 'subscriptionEndAt' => $this->day(5)]);

		$h = $this->contractPage($eContract);

		$this->assertTrue(str_contains($h, '4 places restantes'), 'témoin : le contrat ouvert ne dit pas ses places');
		$this->assertTrue(str_contains($h, 'jusqu\'au '.\util\DateUi::textual($this->day(5), \util\DateUi::DATE)), 'témoin : le contrat ouvert ne dit pas la clôture des souscriptions');

		$this->archive($eContract);

		$h = $this->contractPage($eContract);

		$this->assertFalse(str_contains($h, 'places restantes'), 'un contrat archivé propose encore des places');
		$this->assertFalse(str_contains($h, 'jusqu\'au '.\util\DateUi::textual($this->day(5), \util\DateUi::DATE)), 'un contrat archivé annonce encore des souscriptions');

	}

	public function testTheTabAndTheListCountTheSignedMembers(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, , $cDistribution] = $this->closeScene('Rosalba');

		$eSubscriptionCanceled = $this->engageOther($eContract, $cDistribution, 'Clorinde');

		$this->subscribe($this->sceneAmap, $eContract, $this->post($eContract, $this->customer($this->sceneAmap, 'Gaspardine'), $this->sceneProduct, $this->scenePoint, $cDistribution->getIds()));

		$this->assertEquals([2, 0], $this->counts($eContract), 'le brouillon compte parmi les adhérents');

		$this->connect(self::USER);
		$this->cancelUntil($eSubscriptionCanceled, $this->getDeliveryDate($this->nth($cDistribution, 2)));

		// Résiliée avant sa première distribution, jamais servie.
		$eSubscriptionUnserved = $this->engageOther($eContract, $cDistribution, 'Philiberte');
		$this->cancelUntil($eSubscriptionUnserved, SubscriptionLib::getById($eSubscriptionUnserved['id'], Subscription::getSelection())->getEndAtEmpty());

		$this->assertEquals([1, 1], $this->counts($eContract), 'l\'adhérent résilié et encore servi compte parmi les signés, ou l\'adhérente jamais servie avec lui');

		$h = $this->contractsPage($eContract);

		$this->assertTrue(str_contains($h, '1 résilié encore servi'), 'la liste ne dit pas le résilié encore servi d\'un contrat ouvert');

		[$eContractOther] = $this->secondContract($eContract);

		$this->archive($eContract);

		$this->assertTrue(str_contains($this->contractsPage($eContract), '1 résilié encore servi'), 'la liste ne dit pas le résilié encore servi d\'un contrat archivé');

		// Un contrat fini à reconduire met les terminés en tableau, l'archivé avec eux.
		$deliveryDate = $this->getDeliveryDate($this->nth($cDistribution, 0));
		$this->movePeriod($eContractOther, $eContractOther['startAt'], $deliveryDate);
		$this->setClock(new \DateTimeImmutable($deliveryDate)->modify('+1 day')->format('Y-m-d').' 10:00:00');

		$h = $this->contractsPage($eContract);

		$this->assertTrue(str_contains($h, s("Reconduire")), 'témoin : aucun contrat fini n\'attend sa reconduction');
		$this->assertTrue(str_contains($h, '1 résilié encore servi'), 'le tableau des terminés ne dit pas le résilié encore servi');

		// Sa dernière livraison passée, il n'est plus servi.
		$this->setClock(new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 2)))->modify('+1 day')->format('Y-m-d').' 10:00:00');

		$this->assertEquals([1, 0], $this->counts($eContract), 'un résilié dont la dernière livraison est passée se dit encore servi');
		$this->assertFalse(str_contains($this->contractsPage($eContract), 'encore servi'), 'la liste dit encore servi un résilié qui ne l\'est plus');

	}

	public function testTheArchivePanelSaysTheDeliveriesGoOn(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, , $cDistribution] = $this->closeScene('Rosalba');

		$this->connect($this->userProducer);

		$this->assertTrue(str_contains($this->archivePanel($eContract, 'producer')['body'], s("Livraisons et règlements à venir maintenus")), 'le panneau ne dit pas que les livraisons continuent');

		$this->setClock($this->after($cDistribution));

		$h = $this->archivePanel($eContract, 'producer')['body'];

		$this->assertFalse(str_contains($h, s("Livraisons et règlements à venir maintenus")), 'le panneau annonce des livraisons après la dernière');
		$this->assertTrue(str_contains($h, s("Engagements signés gardés")), 'le panneau ne dit plus que les engagements restent');

	}

	public function testTheArchivePanelOfAnUnsignedContractKeepsNothing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract] = $this->closeScene('Rosalba');
		[$eContractSecond] = $this->secondContract($eContract);

		$this->connect($this->userProducer);

		$h = $this->archivePanel($eContractSecond, 'producer')['body'];

		$this->assertTrue(str_contains($h, 'Plus de souscription'), 'témoin : le panneau ne dit plus ce que l\'archivage ferme');
		$this->assertFalse(str_contains($h, s("Engagements signés gardés")), 'le panneau garde des engagements que personne n\'a signés');

	}

	public function testAnArchivedOrderIsNotSaidEditable(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(3);
		[, $eCustomer] = $this->orderByDate($eStructureAmap, $eContract);

		$eSubscription = $this->engageGrid($eStructureAmap, $eContract, $eCustomer, $ePoint, [
			$this->nth($cDistribution, 1)['id'].'_'.$eProduct['id'] => '1'
		]);

		$this->assertTrue(str_contains($this->subscriptionRecord(SubscriptionLib::getById($eSubscription['id']), TRUE), 'reste modifiable'), 'témoin : la commande d\'un contrat ouvert ne se dit pas modifiable');
		$this->assertTrue(str_contains($this->contractPage($eContract), 'Modifiables jusqu\'à'), 'témoin : le contrat ouvert ne dit pas jusqu\'à quand se modifient ses commandes');

		$this->archive($eContract);

		$this->assertFalse(str_contains($this->subscriptionRecord(SubscriptionLib::getById($eSubscription['id']), TRUE), 'reste modifiable'), 'la commande d\'un contrat archivé se dit modifiable');
		$this->assertFalse(str_contains($this->contractPage($eContract), 'Modifiables jusqu\'à'), 'un contrat archivé dit ses commandes modifiables');

	}

	private function archive(Contract $eContract): void {

		$this->connect($this->userProducer);

		$this->assertEquals('Contract::archived', $this->archiveWith($eContract), 'témoin : le contrat ne s\'archive pas');

	}

	/** La fiche du contrat chez son producteur, ou l'un de ses onglets. */
	private function contractPage(Contract $eContract, string $tab = ''): string {
		return $this->pageOf($eContract, '/contrats/'.$eContract['id'].$tab);
	}

	/** La liste des contrats du producteur, terminés compris. */
	private function contractsPage(Contract $eContract): string {
		return $this->pageOf($eContract, '/contrats');
	}

	private function pageOf(Contract $eContract, string $path): string {

		$eProducer = $this->producer($eContract);

		$this->connect($this->userProducer);
		$this->forgetSeed();

		// Une balise sépare deux textes : le chiffre et son libellé, une cellule et la suivante.
		$h = str_replace('<', ' <', $this->renderRoute('ferme/'.$eProducer['producer']['id'].'/amap/'.$eProducer['id'].$path));

		return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($h), ENT_QUOTES));

	}

	/** Les adhérents que compte l'onglet, puis les résiliés encore servis que dit la liste. */
	private function counts(Contract $eContract): array {

		$cContract = new \Collection([$eContract['id'] => ContractLib::getById($eContract['id'], Contract::getSelection())]);

		SubscriptionLib::fillCanceledRunning($cContract);

		$count = SubscriptionLib::countByContract($eContract);

		$this->assertEquals(SubscriptionLib::countPlacesTakenByContracts($cContract)[$eContract['id']]['subscribers'], $count, 'l\'onglet et la liste ne comptent pas les mêmes adhérents');

		return [$count, $cContract[$eContract['id']]['canceledRunning']];

	}

	private function cancelUntil(Subscription $eSubscription, string $endAt): void {

		$this->connect($this->userProducer);

		SubscriptionLib::cancel(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()), [
			'endAt' => $endAt,
			'canceledReason' => 'zzTest déménagement',
			'canceledBy' => Subscription::PRODUCER,
			'notify' => '0'
		]);

	}

	private function balanceOf(Contract $eContract, Subscription $eSubscription): Subscription {
		return BalanceLib::getByContract(ContractLib::getById($eContract['id'], Contract::getSelection()), wallets: TRUE)['cSubscription'][$eSubscription['id']];
	}

}
