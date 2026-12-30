<?php
namespace amap;

/**
 * L'onglet Adhérents d'un contrat (R3) : la frise des mois de la saison, puis la grille du mois
 * choisi.
 *
 * 1. la frise compte un mois par mois de la période, et aucun après sa fin : un mois d'après le
 *    contrat se lirait comme un mois de la saison sans date. Chaque mois daté porte ses paniers,
 *    brouillons écartés ;
 * 2. un mois passé vaut `done`, le mois courant `todo` tant qu'une date reste devant, `done` ensuite,
 *    un mois à venir `future`, rendu en `util-timeline-upcoming` ; un mois sans date reste seul en
 *    `util-timeline-none` ;
 * 3. le mois choisi est le mois demandé s'il a des dates, sinon celui de la prochaine distribution, qui n'est
 *    plus le mois courant quand toutes ses dates sont passées ; après la saison, son dernier mois ;
 * 4. le montant d'un mois est celui que la saison facture sur ses seules dates : les mois d'une
 *    souscription s'additionnent en son montant, et un brouillon n'en a pas ;
 * 5. une souscription prise en cours de saison porte depuis quand, les autres non ;
 * 6. l'écran rend la frise avec le lien de chaque mois daté, et la prochaine date est parmi celles
 *    du mois choisi ;
 * 7. la grille range les adhérents par nom au collateur, un nom accentué à sa place alphabétique ;
 * 8. une coche ne dit que « livré » : une date à venir porte la quantité attendue, et une date passée la
 *    coche, suivie de la quantité quand elle n'est pas 1 ;
 * 9. la frise dit une fois ce qu'elle compte, et le titre « Adhérents », que l'onglet porte, se tait au
 *    téléphone.
 *
 * Décor : `SubscriptionFixtureTest`, une saison de dix jeudis. L'horloge est figée au 1er juin 2026 :
 * la saison part trente jours après (`DistributionFixtureTest::period()`), soit cinq jeudis en
 * juillet, quatre en août et un en septembre. Chaque test déplace ensuite l'horloge dans la saison.
 *
 * Lancement : dev/test package=amap file=ContractMembers
 */
class ContractMembersTest extends SubscriptionFixtureTest {

	public function testTheFriezeCountsTheBasketsOfEachMonth(): void {

		[$eContract, $eSubscriptionAdele, $eSubscriptionCeleste] = $this->membersScene();

		if($eContract->empty()) {
			return;
		}

		$eContractRead = $this->readMembers($eContract, []);

		$this->assertEquals(
			['2026-07', '2026-08', '2026-09'],
			array_keys($eContractRead['periodMonths']),
			'la frise ne s\'arrête pas au mois de la fin du contrat'
		);

		// Juillet : Adèle seule, cinq paniers ; août : Adèle et Céleste, huit ; septembre : deux. Le
		// brouillon de Blandine, sur toutes les dates, n'en ajoute aucun.
		$this->assertEquals(
			[5.0, 8.0, 2.0],
			array_map(fn(string $month) => $eContractRead['periodMonths'][$month]['baskets'], ['2026-07', '2026-08', '2026-09']),
			'un mois ne compte pas les paniers des souscriptions engagées'
		);

	}

	public function testTheMonthStatesFollowTheClock(): void {

		[$eContract] = $this->membersScene();

		if($eContract->empty()) {
			return;
		}

		$states = fn(Contract $eContractRead) => array_map(fn(string $month) => $eContractRead['periodMonths'][$month]['state'], ['2026-07', '2026-08', '2026-09']);

		$this->assertEquals(
			[SubscriptionDistributionLib::MONTH_FUTURE, SubscriptionDistributionLib::MONTH_FUTURE, SubscriptionDistributionLib::MONTH_FUTURE],
			$states($this->readMembers($eContract, [])),
			'avant la saison, un mois n\'est pas à venir'
		);

		$this->setClock('2026-08-10 10:00:00');

		$this->assertEquals(
			[SubscriptionDistributionLib::MONTH_DONE, SubscriptionDistributionLib::MONTH_TODO, SubscriptionDistributionLib::MONTH_FUTURE],
			$states($this->readMembers($eContract, [])),
			'le 10 août, juillet n\'est pas fait, août n\'est pas en cours ou septembre n\'est pas à venir'
		);

		// Le dernier jeudi d'août est le 27 : le lendemain, le mois n'a plus rien devant lui.
		$this->setClock('2026-08-28 10:00:00');

		$this->assertEquals(
			[SubscriptionDistributionLib::MONTH_DONE, SubscriptionDistributionLib::MONTH_DONE, SubscriptionDistributionLib::MONTH_FUTURE],
			$states($this->readMembers($eContract, [])),
			'le 28 août, le mois courant sans date devant lui n\'est pas fait'
		);

	}

	public function testTheChosenMonth(): void {

		[$eContract] = $this->membersScene();

		if($eContract->empty()) {
			return;
		}

		$this->assertEquals('2026-07', $this->readMembers($eContract, [])['seasonMonth'], 'avant la saison, le mois choisi n\'est pas le premier');
		$this->assertEquals('2026-08', $this->readMembers($eContract, ['month' => '2026-08'])['seasonMonth'], 'le mois demandé n\'est pas retenu');
		$this->assertEquals(4, $this->readMembers($eContract, ['month' => '2026-08'])['cDistributionMonth']->count(), 'août n\'a pas ses quatre dates');
		$this->assertEquals('2026-07', $this->readMembers($eContract, ['month' => '2026-10'])['seasonMonth'], 'un mois sans date est retenu');
		$this->assertEquals('2026-07', $this->readMembers($eContract, ['month' => 'juillet'])['seasonMonth'], 'une demande illisible est retenue');

		$this->setClock('2026-08-10 10:00:00');
		$this->assertEquals('2026-08', $this->readMembers($eContract, [])['seasonMonth'], 'le mois choisi n\'est pas le mois courant');
		$this->assertEquals('2026-08-13', $this->readMembers($eContract, ['month' => '2026-09'])['eDistributionNext']['shopDate']['deliveryDate'], 'un mois à venir prend sa première date pour la prochaine du contrat');

		// Le dernier jeudi d'août est le 27 : la prochaine distribution est en septembre.
		$this->setClock('2026-08-27 10:00:00');
		$this->assertEquals('2026-08', $this->readMembers($eContract, [])['seasonMonth'], 'le jour de sa dernière distribution, août n\'est plus le mois choisi');

		$this->setClock('2026-08-28 10:00:00');
		$this->assertEquals('2026-09', $this->readMembers($eContract, [])['seasonMonth'], 'le mois choisi n\'est pas celui de la prochaine distribution');
		$this->assertEquals('2026-08', $this->readMembers($eContract, ['month' => '2026-08'])['seasonMonth'], 'un mois passé qu\'on demande ne s\'ouvre plus');

		$this->setClock('2026-12-01 10:00:00');
		$this->assertEquals('2026-09', $this->readMembers($eContract, [])['seasonMonth'], 'après la saison, le mois choisi n\'est pas le dernier');

	}

	public function testACheckOnlySaysDelivered(): void {

		[$eContract, $eSubscriptionAdele] = $this->membersScene();

		if($eContract->empty()) {
			return;
		}

		// Le 13 août est la prochaine distribution, le 6 est passé.
		$this->setClock('2026-08-10 10:00:00');

		$cells = function(array $quantities) use($eContract, $eSubscriptionAdele): array {

			$eContractRead = $this->readMembers($eContract, ['month' => '2026-08']);
			$eSubscriptionRead = $eContractRead['cSubscription'][$eSubscriptionAdele['id']];

			return array_values($eContractRead['cDistributionMonth']->makeArray(function(Distribution $eDistribution) use($eContractRead, $eSubscriptionRead, $quantities): array {

				$day = substr($eDistribution['shopDate']['deliveryDate'], 8, 2);

				if(array_key_exists($day, $quantities)) {
					$eSubscriptionRead['quantitiesServed'][$eDistribution['id']] = $quantities[$day];
				}

				$cell = new \ReflectionMethod(ContractUi::class, 'getPeriodCell')->invoke(NULL, $eSubscriptionRead, $eDistribution, $eContractRead['eDistributionNext']);

				return [str_contains($cell, \Asset::icon('check2')), trim(strip_tags($cell))];

			}));

		};

		$this->assertEquals([[TRUE, ''], [FALSE, '1'], [FALSE, '1'], [FALSE, '1']], $cells([]), 'une date à venir est cochée comme une date livrée, ou ne dit pas son panier');
		$this->assertEquals([[TRUE, '2'], [FALSE, '3'], [FALSE, '1'], [FALSE, '1']], $cells(['06' => 2.0, '13' => 3.0]), 'une date livrée perd sa quantité, ou une date à venir la sienne');

		$this->setClock('2026-12-01 10:00:00');
		$this->assertEquals([[TRUE, ''], [TRUE, ''], [TRUE, ''], [TRUE, '']], $cells([]), 'après la saison, une date n\'est pas cochée');

	}

	public function testTheFriezeNamesWhatItCountsOnce(): void {

		[$eContract, , , , $eStructureAmap] = $this->membersScene();

		if($eContract->empty()) {
			return;
		}

		$document = function(array $input) use($eContract): \Dom\HTMLDocument {
			$eContractRead = $this->readMembers($eContract, $input);
			return \Dom\HTMLDocument::createFromString('<body>'.new ContractUi()->getSubscriptions($eContractRead['producer']['producer'], $eContractRead).'</body>', LIBXML_NOERROR);
		};

		$html = $document([]);

		$this->assertEquals('Paniers par mois', $html->querySelector('.util-annotation:has(+ .util-timeline)')?->textContent, 'la frise ne dit pas ce qu\'elle compte');
		$this->assertEquals(['Adhérents'], array_map(fn(\Dom\Element $title) => $title->textContent, iterator_to_array($html->querySelectorAll('h2 > .hide-sm-down'))), 'le titre qui redit l\'onglet s\'affiche au téléphone');

		$this->tune($eContract, ['profile' => Contract::ORDER_BY_DATE]);

		$this->assertEquals('Montant par mois', $document([])->querySelector('.util-annotation:has(+ .util-timeline)')?->textContent, 'la frise d\'une commande par date dit compter des paniers');

	}

	public function testTheMonthsOfASubscriptionAddUpToItsAmount(): void {

		[$eContract, $eSubscriptionAdele, , $eSubscriptionBlandine] = $this->membersScene();

		if($eContract->empty()) {
			return;
		}

		$amounts = [];

		foreach(['2026-07', '2026-08', '2026-09'] as $month) {

			$eContractRead = $this->readMembers($eContract, ['month' => $month]);

			$cSubscription = $eContractRead['cSubscription'];

			$amounts[$month] = $cSubscription[$eSubscriptionAdele['id']]['amountMonth'];

			$this->assertEquals(NULL, $cSubscription[$eSubscriptionBlandine['id']]['amountMonth'], 'le brouillon a un montant en '.$month);

		}

		$price = $eContractRead['cSubscription'][$eSubscriptionAdele['id']]['amountDistribution'];

		$this->assertTrue($price > 0.0, 'le décor ne porte pas de prix, et les montants ne prouveraient rien');
		$this->assertEquals([5 * $price, 4 * $price, 1 * $price], array_values($amounts), 'un mois d\'Adèle ne facture pas ses seules dates');
		$this->assertEquals(round($eContractRead['cSubscription'][$eSubscriptionAdele['id']]['amount'], 2), round(array_sum($amounts), 2), 'les mois d\'Adèle ne s\'additionnent pas en son montant');

	}

	public function testTheScreen(): void {

		[$eContract, $eSubscriptionAdele, $eSubscriptionCeleste] = $this->membersScene();

		if($eContract->empty()) {
			return;
		}

		$this->setClock('2026-08-10 10:00:00');

		$html = $this->renderView(
			'ferme/'.$this->structureFirst.'/amap/'.$eContract['producer']['id'].'/contrats/'.$eContract['id'],
			'amap/contract',
			'/ferme/{id}/amap/{amap}/contrats/{contract@int}',
			['month' => '2026-08']
		);

		$eStructureProducer = $this->getStructure($this->structureFirst);

		foreach(['2026-07', '2026-08', '2026-09'] as $month) {
			$this->assertTrue(str_contains($html, 'href="'.ContractUi::urlContract($eStructureProducer, $eContract).'?month='.$month.'"'), 'la frise ne mène pas au mois '.$month);
		}

		$eContractRead = $this->readMembers($eContract, ['month' => '2026-08']);

		$this->assertEquals('2026-08-13', $eContractRead['eDistributionNext']['shopDate']['deliveryDate'], 'la prochaine date n\'est pas le 13 août');
		$this->assertTrue($eContractRead['cDistributionMonth']->offsetExists($eContractRead['eDistributionNext']['id']), 'la prochaine date n\'est pas parmi les dates du mois choisi');

		$cSubscription = $eContractRead['cSubscription'];

		$this->assertEquals('2026-08-01', $cSubscription[$eSubscriptionCeleste['id']]['joinedAt'], 'Céleste ne dit pas depuis quand elle est inscrite');
		$this->assertEquals(NULL, $cSubscription[$eSubscriptionAdele['id']]['joinedAt'], 'une souscription prise au début de la saison dit depuis quand');

	}

	public function testTheGridIsSortedByName(): void {

		[$eContract, , , , $eStructureAmap, $eProduct, $ePoint, $cDistribution] = $this->membersScene();

		if($eContract->empty()) {
			return;
		}

		// Fanny avant Élodie : l'ordre d'inscription et l'ordre binaire mettent tous deux Élodie
		// derrière Fanny, seul le collateur la range entre Céleste et Fanny.
		foreach(['Fanny', 'Élodie'] as $firstName) {
			$this->subscribe($eStructureAmap, $eContract, $this->post($eContract, $this->customer($eStructureAmap, $firstName), $eProduct, $ePoint, $cDistribution->getIds()));
		}

		$names = [];

		foreach($this->readMembers($eContract, [])['cSubscription'] as $eSubscription) {
			$names[] = $eSubscription['customer']['firstName'];
		}

		$this->assertEquals(['Adèle', 'Blandine', 'Céleste', 'Élodie', 'Fanny'], $names, 'la grille ne range pas les adhérents par nom au collateur');

	}

	/**
	 * Trois souscriptions sur la saison de dix jeudis :
	 * - Adèle, signée sur toutes les dates ;
	 * - Céleste, signée en août, sur les dates d'août et de septembre ;
	 * - Blandine, en brouillon sur toutes les dates.
	 *
	 * Rend aussi ce qu'il faut pour inscrire d'autres adhérents sur la même saison.
	 */
	private function membersScene(): array {

		if($this->assertFixtures() === FALSE) {
			return [new Contract(), new Subscription(), new Subscription(), new Subscription(), new \structure\Structure(), new \product\Product(), new \shop\Point(), new \Collection()];
		}

		$this->connect(self::USER);

		$this->setClock('2026-06-01 10:00:00');

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(10);

		$this->assertEquals(10, $cDistribution->count(), 'la saison du décor n\'a pas dix jeudis');

		$eSubscriptionAdele = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Adèle'), $eProduct, $ePoint, $cDistribution);

		// Céleste s'inscrit le 1er août sur un contrat qui accepte les inscriptions tardives : sa
		// période part du jour (`SubscriptionLib::getNew()`), et ses lignes ne couvrent que les dates
		// qui restent.
		$this->tune($eContract, ['subscriptionLate' => Contract::PRORATA]);

		$this->setClock('2026-08-01 10:00:00');

		$kept = $cDistribution->find(fn(Distribution $eDistribution) => $this->getDeliveryDate($eDistribution) >= '2026-08-01')->getIds();

		$eSubscriptionCeleste = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Céleste'), $eProduct, $ePoint, $cDistribution, $kept);

		$this->setClock('2026-06-01 10:00:00');

		$eSubscriptionBlandine = $this->subscribe($eStructureAmap, $eContract, $this->post($eContract, $this->customer($eStructureAmap, 'Blandine'), $eProduct, $ePoint, $cDistribution->getIds()));

		return [$eContract, $eSubscriptionAdele, $eSubscriptionCeleste, $eSubscriptionBlandine, $eStructureAmap, $eProduct, $ePoint, $cDistribution];

	}

	/** Le contrat tel que la route de l'onglet le prépare, sur la demande `$input`. */
	private function readMembers(Contract $eContract, array $input): Contract {

		$action = $this->executePageAction('ferme/'.$this->structureFirst.'/amap/'.$eContract['producer']['id'].'/contrats/'.$eContract['id'], $input, 'GET');

		$this->assertTrue($action instanceof \ViewAction, 'l\'onglet Adhérents ne s\'ouvre pas');

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->eContract;

	}

}
?>
