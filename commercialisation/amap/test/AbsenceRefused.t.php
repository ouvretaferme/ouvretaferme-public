<?php
namespace amap;

require_once __DIR__.'/BalanceFixture.t.php';

/**
 * Une date qui n'accepte pas d'absence le dit avant le clic, sur la carte de l'accueil, dans la liste de la
 * souscription et dans le panneau ouvert par son adresse.
 *
 * Ce qui s'y prouve :
 *
 * 1. le compte des absences épuisé : l'accueil perdait son bouton sans un mot, comme la liste ;
 * 2. une date qui accueille un panier reporté : le bouton menait à un panneau qui refusait. La raison ne renvoie à
 *    l'absence d'origine que tant qu'elle s'annule encore : passé son délai, l'adhérent lisait d'annuler ce qu'il
 *    ne peut plus annuler ;
 * 3. une date dont la vente est réglée : le bouton menait à un formulaire que le geste refusait ;
 * 4. un contrat qui ne permet aucune absence n'en parle pas ;
 * 5. un jour à deux contrats, la phrase nomme le contrat qu'elle ferme ;
 * 6. le producteur lit de régulariser sa vente, l'adhérent et le bureau lisent leur panier, au panneau comme au
 *    refus du geste ;
 * 7. aucune date libre : le bouton de la fiche donne la raison des ventes ;
 * 8. une date dont la vente est réglée n'est pas proposée pour accueillir un panier reporté ;
 * 9. l'absence posée laisse sa porte sur la carte, qui l'annule, au lieu d'un bouton qui disparait ;
 * 10. la vente réglée de la date d'accueil ferme cette porte et le bouton de la liste, et le panneau ouvert par son
 *    adresse donne la raison au lieu d'un bouton voué au refus ;
 * 11. deux contrats que la même vente ferme le même jour partagent une phrase, sans redire la date de l'écran.
 *
 * Décor : `BalanceFixtureTest`. La saison part à trente jours, figée en juin pour que ses dates s'écrivent sans
 * l'année.
 *
 * Lancement : dev/test package=amap file=AbsenceRefused
 */
class AbsenceRefusedTest extends BalanceFixtureTest {

	private \user\User $userMember;

	public function testTheExhaustedCountIsSaidInsteadOfTheDoor(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eSubscription, $eCustomer, $cDistribution] = $this->refusedScene('Garance', ['absence' => Contract::DEDUCT, 'absencesMax' => 1]);

		$refused = 'La seule absence que permet ce contrat est déjà posée.';

		$this->assertEquals([TRUE, FALSE], $this->readHome($eStructureAmap, $eCustomer, $this->nth($cDistribution, 2), $refused), 'témoin : une absence à poser, l\'accueil l\'ouvre et ne refuse rien');

		$this->postAbsence($eSubscription, $this->nth($cDistribution, 1));

		$this->assertEquals([FALSE, TRUE], $this->readHome($eStructureAmap, $eCustomer, $this->nth($cDistribution, 2), $refused), 'l\'accueil perd son bouton sans dire que les absences sont posées');
		$this->assertEquals([FALSE, FALSE], $this->readHome($eStructureAmap, $eCustomer, $this->nth($cDistribution, 1), $refused), 'la date de l\'absence, qui ne s\'y pose plus, refuse une seconde absence');

		$html = $this->readList($eSubscription);

		$this->assertEquals(1, substr_count($html, $refused), 'la liste ne dit pas une fois que les absences sont posées');
		$this->assertFalse(str_contains($html, 'subscriptionDistribution:absent?'), 'la liste propose une absence de trop');

	}

	public function testAContractWithoutAbsenceStaysSilent(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, , $eSubscription, $eCustomer, $cDistribution] = $this->refusedScene('Gaspard', ['absence' => Contract::DEDUCT, 'absencesMax' => 0]);

		$this->assertEquals([FALSE, FALSE], $this->readHome($eStructureAmap, $eCustomer, $this->nth($cDistribution, 1), 'Ce contrat ne permet aucune absence.'), 'l\'accueil parle à chaque date d\'une absence que le contrat n\'a jamais permise');
		$this->assertFalse(str_contains($this->readList($eSubscription), 'Ce contrat ne permet aucune absence.'), 'la liste aussi');

	}

	public function testAHostDateSaysWhatItReceives(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, , $eSubscription, $eCustomer, $cDistribution] = $this->refusedScene('Gilda', ['absence' => Contract::POSTPONE]);

		$eDistributionOrigin = $this->nth($cDistribution, 1);
		$eDistributionHost = $this->nth($cDistribution, 2);

		$this->postAbsence($eSubscription, $eDistributionOrigin, $eDistributionHost);

		$day = lcfirst(DistributionUi::getDistributionTitle(DistributionLib::getById($eDistributionOrigin['id'])->merge(['withYear' => FALSE])));
		$refused = 'Le panier du '.$day.' est reporté à cette date. Annulez d\'abord l\'absence du '.$day.' pour pouvoir en poser une.';

		$this->assertEquals([FALSE, TRUE], $this->readHome($eStructureAmap, $eCustomer, $eDistributionHost, $refused), 'l\'accueil offre un bouton que la date refuse');
		$this->assertEquals([TRUE, FALSE], $this->readHome($eStructureAmap, $eCustomer, $this->nth($cDistribution, 3), $refused), 'témoin : une autre date garde son bouton');

		$html = $this->readList($eSubscription);

		$this->assertEquals(1, substr_count($html, $refused), 'la liste ne dit pas pourquoi la date refuse');
		$this->assertFalse(str_contains($html, SubscriptionDistributionUi::urlAbsent($this->lineOf($eSubscription, $eDistributionHost))), 'la liste offre un bouton que la date refuse');
		$this->assertTrue(str_contains($html, SubscriptionDistributionUi::urlAbsent($this->lineOf($eSubscription, $this->nth($cDistribution, 3)))), 'témoin : une autre date garde son bouton');

	}

	public function testAHostDateNeverAsksForAnImpossibleCancel(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, , $eSubscription, $eCustomer, $cDistribution] = $this->refusedScene('Hermance', ['absence' => Contract::POSTPONE, 'absenceDelay' => 2]);

		$eDistributionOrigin = $this->nth($cDistribution, 1);
		$eDistributionHost = $this->nth($cDistribution, 3);

		$this->postAbsence($eSubscription, $eDistributionOrigin, $eDistributionHost);

		$cancel = 'Annulez d\'abord l\'absence';
		$planned = 'est déjà prévu à cette date, aucune absence ne peut y être posée.';

		$read = fn(): array => array_map(fn(string $html) => [str_contains($html, $cancel), str_contains($html, $planned)], [
			'carte' => $this->homeHtml($eStructureAmap, $eCustomer, $eDistributionHost),
			'liste' => $this->readList($eSubscription),
			'panneau' => $this->readPanel($this->lineOf($eSubscription, $eDistributionHost))
		]);

		$this->assertEquals(['carte' => [TRUE, FALSE], 'liste' => [TRUE, FALSE], 'panneau' => [TRUE, FALSE]], $read(), 'témoin : l\'absence d\'origine encore à annuler, chaque écran y renvoie');

		// La veille de la date quittée, son délai de deux jours est passé.
		$this->setClock(date('Y-m-d', strtotime($this->getDeliveryDate($eDistributionOrigin).' -1 day')).' 10:00:00');

		$this->assertEquals(['carte' => [FALSE, TRUE], 'liste' => [FALSE, TRUE], 'panneau' => [FALSE, TRUE]], $read(), 'l\'adhérent lit d\'annuler une absence que son délai a fermée');

		$this->connect($this->userProducer);

		$this->assertTrue(str_contains($this->readPanel($this->lineOf($eSubscription, $eDistributionHost)), $cancel), 'le producteur, qui peut encore annuler l\'absence d\'origine, ne le lit plus');

	}

	public function testASettledSaleClosesItsDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eSubscription, $eCustomer, $cDistribution] = $this->refusedScene('Gontran', ['absence' => Contract::POSTPONE]);

		$eDistribution = $this->nth($cDistribution, 1);
		$eSubscriptionDistribution = $this->lineOf($eSubscription, $eDistribution);
		$day = \util\DateUi::textual($eDistribution['shopDate']['deliveryDate'], \util\DateUi::DATE);
		$refused = 'Le panier est réglé. Vous ne pouvez plus poser d\'absence.';

		$eSale = $this->sell($eContract, $eSubscription, $eDistribution);

		$this->assertEquals([TRUE, FALSE], $this->readHome($eStructureAmap, $eCustomer, $eDistribution, $refused), 'témoin : une vente à régler se modifie encore');
		$this->assertTrue(str_contains($this->readList($eSubscription), SubscriptionDistributionUi::urlAbsent($eSubscriptionDistribution)), 'témoin : dans la liste aussi');
		$this->assertTrue(str_contains($this->readPanel($eSubscriptionDistribution), '<form'), 'témoin : le panneau aussi');

		$this->settleSale($eSale);

		$this->assertEquals([FALSE, TRUE], $this->readHome($eStructureAmap, $eCustomer, $eDistribution, $refused), 'l\'accueil offre une absence que la vente réglée refuse');
		$this->assertEquals([TRUE, FALSE], $this->readHome($eStructureAmap, $eCustomer, $this->nth($cDistribution, 2), $refused), 'la vente d\'une date ferme les autres');

		$html = $this->readList($eSubscription);

		$this->assertEquals(1, substr_count($html, $refused), 'la liste ne dit pas pourquoi la date refuse');
		$this->assertFalse(str_contains($html, SubscriptionDistributionUi::urlAbsent($eSubscriptionDistribution)), 'la liste offre une absence que la vente réglée refuse');

		$panel = $this->readPanel($eSubscriptionDistribution);

		$this->assertTrue(str_contains($panel, $refused) and str_contains($panel, '<form') === FALSE, 'le panneau de l\'adhérent ouvre un formulaire voué au refus : '.$panel);
		$this->assertEquals('Le panier du '.$day.' est réglé. L\'absence n\'est pas posée.', $this->postAbsence($eSubscription, $eDistribution, $this->nth($cDistribution, 3)), 'l\'adhérent lit de régulariser une vente qui n\'est pas la sienne');

		$this->connect($this->userProducer);

		$refusedProducer = 'La vente du '.$day.' est réglée. Régularisez-la d\'abord pour poser l\'absence.';
		$panel = $this->readPanel($eSubscriptionDistribution);

		$this->assertTrue(str_contains($panel, $refusedProducer) and str_contains($panel, '<form') === FALSE, 'le panneau du producteur ne nomme pas la vente à régulariser : '.$panel);
		$this->assertEquals($refusedProducer, $this->postAbsence($eSubscription, $eDistribution, $this->nth($cDistribution, 3)), 'le producteur ne lit plus de régulariser sa vente');
		$this->assertTrue(str_contains(html_entity_decode($this->subscriptionRecord(SubscriptionLib::getById($eSubscription['id']), TRUE), ENT_QUOTES), SubscriptionDistributionUi::urlAbsent($eSubscriptionDistribution)), 'le jeton du producteur ne mène plus au panneau qui lui donne la raison');

	}

	/** Une date dont la vente est réglée n'accueille pas non plus le panier : elle se proposait, puis le geste la refusait. */
	public function testASettledDateIsNotOfferedAsHost(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eSubscription, , $cDistribution] = $this->refusedScene('Gilbert', ['absence' => Contract::POSTPONE]);

		$eDistributionHost = $this->nth($cDistribution, 2);
		$eSubscriptionDistribution = $this->lineOf($eSubscription, $this->nth($cDistribution, 1));

		$offers = function() use ($eSubscription, $eSubscriptionDistribution, $eDistributionHost): array {

			$data = $this->viewData('amap/subscriptionDistribution:absent', ['id' => $eSubscriptionDistribution['id']]);
			$dataNew = $this->viewData('amap/subscriptionDistribution:absentNew', ['id' => $eSubscription['id']]);

			return [
				$data->e['cDistributionHost']->offsetExists($eDistributionHost['id']),
				$dataNew->eSubscriptionDistribution['cDistributionHost']->offsetExists($eDistributionHost['id']),
				$data->e['cDistributionHost']->count()
			];

		};

		$this->assertEquals([TRUE, TRUE, 4], $offers(), 'témoin : les quatre autres dates accueillent le panier');

		$this->settleSale($this->sell($eContract, $eSubscription, $eDistributionHost));

		$this->assertEquals([FALSE, FALSE, 3], $offers(), 'une date réglée se propose encore pour accueillir le panier');

	}

	/** Un panier reporté sur une vente réglée depuis ne se reprend pas, et l'adhérent ne lit pas de la régulariser. */
	public function testAKeepRefusedBySaleSpeaksToItsReader(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eSubscription, , $cDistribution] = $this->refusedScene('Gwenola', ['absence' => Contract::POSTPONE]);

		$eDistributionOrigin = $this->nth($cDistribution, 1);
		$eDistributionHost = $this->nth($cDistribution, 2);
		$day = \util\DateUi::textual($eDistributionHost['shopDate']['deliveryDate'], \util\DateUi::DATE);

		$this->postAbsence($eSubscription, $eDistributionOrigin, $eDistributionHost);
		$this->settleSale($this->sell($eContract, $eSubscription, $eDistributionHost));

		$keep = fn(): ?string => $this->refusalOf('amap/subscriptionDistribution:doKeep', ['id' => $this->lineOf($eSubscription, $eDistributionOrigin)['id']]);

		$this->connect($this->userMember['id']);
		$this->assertEquals('Le panier du '.$day.' est réglé. L\'absence n\'est pas annulée.', $keep(), 'l\'adhérent lit de régulariser une vente qui n\'est pas la sienne');

		$this->connect($this->userProducer);
		$this->assertEquals('La vente du '.$day.' est réglée. Régularisez-la d\'abord pour annuler l\'absence.', $keep(), 'le producteur ne lit plus de régulariser sa vente');

	}

	public function testThePosedAbsenceIsCanceledFromTheCard(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, , $eSubscription, $eCustomer, $cDistribution] = $this->refusedScene('Honorine', ['absence' => Contract::DEDUCT]);

		$eDistribution = $this->nth($cDistribution, 1);
		$doors = fn(): array => array_map(
			fn(string $url) => str_contains($this->homeHtml($eStructureAmap, $eCustomer, $eDistribution), $url),
			['subscriptionDistribution:absent?', 'subscriptionDistribution:keep?']
		);

		$this->assertEquals([TRUE, FALSE], $doors(), 'témoin : sans absence, la carte n\'ouvre que la pose');

		$this->postAbsence($eSubscription, $eDistribution);

		$this->assertEquals([FALSE, TRUE], $doors(), 'l\'absence posée ne s\'annule pas depuis la carte de sa date');

		$this->assertEquals(NULL, $this->refusalOf('amap/subscriptionDistribution:doKeep', ['id' => $this->lineOf($eSubscription, $eDistribution)['id']]), 'la porte de la carte mène à un geste refusé');
		$this->assertEquals([TRUE, FALSE], $doors(), 'l\'absence annulée, la carte ne rouvre pas la pose');

	}

	public function testASettledHostClosesTheCancel(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eSubscription, $eCustomer, $cDistribution] = $this->refusedScene('Isaure', ['absence' => Contract::POSTPONE]);

		$eDistributionLeft = $this->nth($cDistribution, 1);
		$eDistributionHost = $this->nth($cDistribution, 2);

		$this->postAbsence($eSubscription, $eDistributionLeft, $eDistributionHost);

		$eSale = $this->sell($eContract, $eSubscription, $eDistributionHost);
		$reason = 'Le panier du '.\util\DateUi::textual($this->getDeliveryDate($eDistributionHost)).' est réglé. L\'absence ne peut plus être annulée.';

		$read = fn(): array => array_map(fn(string $html) => [str_contains($html, 'subscriptionDistribution:keep?'), str_contains($html, $reason)], [
			'carte' => $this->homeHtml($eStructureAmap, $eCustomer, $eDistributionLeft),
			'liste' => $this->readList($eSubscription)
		]);

		$this->assertEquals(['carte' => [TRUE, FALSE], 'liste' => [TRUE, FALSE]], $read(), 'témoin : la vente encore à régler laisse l\'absence s\'annuler');

		$panel = $this->readPanelKeep($this->lineOf($eSubscription, $eDistributionLeft));

		$this->assertEquals([TRUE, FALSE], [str_contains($panel, 'type="submit"'), str_contains($panel, $reason)], 'témoin : le panneau annule l\'absence');

		$this->settleSale($eSale);

		$this->assertEquals(['carte' => [FALSE, TRUE], 'liste' => [FALSE, TRUE]], $read(), 'une absence qui ne s\'annule plus garde son bouton, ou ne dit pas pourquoi');

		$panel = $this->readPanelKeep($this->lineOf($eSubscription, $eDistributionLeft));

		$this->assertEquals([FALSE, TRUE], [str_contains($panel, 'type="submit"'), str_contains($panel, $reason)], 'le panneau propose à l\'adhérent une annulation que le geste refuse');

		// La date d'accueil renvoyait à l'absence d'origine, que sa propre vente empêche d'annuler.
		$reasonHost = 'Le panier est réglé. Vous ne pouvez plus poser d\'absence.';

		$this->assertEquals([TRUE, TRUE, TRUE], [
			str_contains($this->homeHtml($eStructureAmap, $eCustomer, $eDistributionHost), $reasonHost),
			str_contains($this->readList($eSubscription), $reasonHost),
			str_contains($this->readPanel($this->lineOf($eSubscription, $eDistributionHost)), $reasonHost)
		], 'la date d\'accueil dont la vente est réglée ne donne pas sa vente pour raison');

		$this->connect($this->userProducer);

		$panel = $this->readPanelKeep($this->lineOf($eSubscription, $eDistributionLeft));

		$this->assertEquals([FALSE, TRUE], [str_contains($panel, 'type="submit"'), str_contains($panel, 'Régularisez-la d\'abord pour annuler l\'absence.')], 'le panneau du producteur ne lui dit pas de régulariser sa vente');
		$this->assertTrue(str_contains(html_entity_decode($this->subscriptionRecord(SubscriptionLib::getById($eSubscription['id']), TRUE), ENT_QUOTES), 'subscriptionDistribution:keep?'), 'la date du producteur n\'ouvre plus le panneau qui donne la raison');

	}

	public function testTwoContractsOfADayNameTheOneClosed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eSubscription, $eCustomer, $cDistribution, $eProduct, $ePoint] = $this->refusedScene('Guenièvre', ['absence' => Contract::DEDUCT, 'absencesMax' => 1]);

		$this->connect($this->userProducer);
		$eContractOther = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->tune($eContractOther, ['absence' => Contract::DEDUCT, 'absenceDelay' => 0]);
		$this->engage($eStructureAmap, $eContractOther, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->postAbsence($eSubscription, $this->nth($cDistribution, 1));

		$this->connect($this->userMember['id']);

		$html = $this->homeHtml($eStructureAmap, $eCustomer, $this->nth($cDistribution, 2));

		$this->assertTrue(str_contains($html, '<b>'.encode($eContract['name']).'</b> · La seule absence que permet ce contrat est déjà posée.'), 'la phrase ne dit pas de quel contrat elle parle : '.$html);
		$this->assertTrue(str_contains($html, 'Je ne viendrai pas · '.encode($eContractOther['name'])), 'témoin : l\'autre contrat garde son bouton');

	}

	public function testASettledSaleLeavesTheOtherContractOpen(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eSubscription, $eCustomer, $cDistribution, $eProduct, $ePoint] = $this->refusedScene('Gersende', ['absence' => Contract::DEDUCT]);

		$eDistribution = $this->nth($cDistribution, 1);

		// Souscrit après la vente du jour, le second contrat n'y est pas.
		$this->settleSale($this->sell($eContract, $eSubscription, $eDistribution));

		$this->connect($this->userProducer);
		$eContractOther = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->tune($eContractOther, ['absence' => Contract::DEDUCT, 'absenceDelay' => 0]);
		$this->engage($eStructureAmap, $eContractOther, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->connect($this->userMember['id']);

		$html = $this->homeHtml($eStructureAmap, $eCustomer, $eDistribution);

		$this->assertTrue(str_contains($html, '<b>'.encode($eContract['name']).'</b> · Le panier est réglé. '), 'témoin : la vente réglée ne ferme pas son contrat : '.$html);
		$this->assertTrue(str_contains($html, 'Je ne viendrai pas · '.encode($eContractOther['name'])), 'la vente réglée d\'un contrat ferme l\'autre');

	}

	public function testTwoContractsClosedByTheSameReasonAreSaidOnce(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eSubscription, $eCustomer, $cDistribution, $eProduct, $ePoint] = $this->refusedScene('Hermine', ['absence' => Contract::DEDUCT]);

		$eDistribution = $this->nth($cDistribution, 1);

		$this->connect($this->userProducer);
		$eContractOther = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->tune($eContractOther, ['absence' => Contract::DEDUCT, 'absenceDelay' => 0]);
		$this->engage($eStructureAmap, $eContractOther, $eCustomer, $eProduct, $ePoint, $cDistribution);

		// La vente du jour réunit les deux contrats.
		$this->settleSale($this->sell($eContract, $eSubscription, $eDistribution));

		$this->connect($this->userMember['id']);

		$html = $this->homeHtml($eStructureAmap, $eCustomer, $eDistribution);

		$this->assertEquals([1, 0], [substr_count($html, 'Vous ne pouvez plus poser d\'absence.'), substr_count($html, 'Je ne viendrai pas')], 'la même raison se répète pour chaque contrat : '.$html);
		$this->assertTrue(str_contains($html, '<b>'.encode($eContract['name']).' et '.encode($eContractOther['name']).'</b> · Les paniers sont réglés. '), 'la phrase ne nomme pas les deux contrats : '.$html);

	}

	public function testTheButtonOfTheRecordNamesTheSales(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eSubscription, , $cDistribution] = $this->refusedScene('Gauthier', ['absence' => Contract::DEDUCT], 2);

		$this->connect($this->userProducer);

		$read = fn(): string => html_entity_decode($this->readPanelNew($eSubscription), ENT_QUOTES);

		$this->assertTrue(str_contains($read(), '<form'), 'témoin : des dates libres, le bouton ouvre son formulaire');

		$this->settleSale($this->sell($eContract, $eSubscription, $this->nth($cDistribution, 0)));
		$this->settleSale($this->sell($eContract, $eSubscription, $this->nth($cDistribution, 1)));

		$day = fn(int $i): string => \util\DateUi::textual($this->getDeliveryDate($this->nth($cDistribution, $i)), \util\DateUi::DATE);
		$refused = 'Les ventes des '.$day(0).' et '.$day(1).' sont réglées. Régularisez-les d\'abord pour poser l\'absence.';

		$panel = $read();

		$this->assertTrue(str_contains($panel, $refused), 'le panneau donne une autre raison que les ventes : '.$panel);
		$this->assertFalse(str_contains($panel, '<form'), 'le panneau ouvre un formulaire voué au refus');

	}

	/** La saison figée en juin, l'adhérent relié à son compte, connecté. */
	private function refusedScene(string $firstName, array $tuned, int $weeks = 5): array {

		$this->connect(self::USER);
		$this->setClock('2026-06-01 10:00:00');

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene($weeks);

		$this->tune($eContract, $tuned + ['absenceDelay' => 0]);

		$this->userMember = $this->createUser('zztest.refus.'.toFqn($firstName).'@example.org', $firstName);

		$eCustomer = $this->customer($eStructureAmap, $firstName, $this->userMember);
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->connect($this->userMember['id']);

		return [$eStructureAmap, ContractLib::getById($eContract['id']), $eSubscription, $eCustomer, $cDistribution, $eProduct, $ePoint];

	}

	/** @return array{bool, bool} la carte de cette date ouvre la pose d'une absence, puis elle dit ce refus */
	private function readHome(\structure\Structure $eStructureAmap, \selling\Customer $eCustomer, Distribution $eDistribution, string $refused): array {

		$html = $this->homeHtml($eStructureAmap, $eCustomer, $eDistribution);

		return [str_contains($html, 'subscriptionDistribution:absent?'), str_contains($html, $refused)];

	}

	private function homeHtml(\structure\Structure $eStructureAmap, \selling\Customer $eCustomer, Distribution $eDistribution): string {

		$eDistributionHome = SubscriptionDistributionLib::getHome(SubscriptionLib::getRunningByAmapAndCustomer($eStructureAmap, $eCustomer), $eDistribution['shopDate']['deliveryDate']);

		return html_entity_decode(new HomeUi()->getDistribution($this->getStructure($this->amap), $eDistributionHome, new \Collection()), ENT_QUOTES);

	}

	private function readList(Subscription $eSubscription): string {
		return html_entity_decode($this->subscriptionRecord(SubscriptionLib::getById($eSubscription['id']), FALSE), ENT_QUOTES);
	}

	private function readPanel(SubscriptionDistribution $eSubscriptionDistribution): string {

		$data = $this->viewData('amap/subscriptionDistribution:absent', ['id' => $eSubscriptionDistribution['id']]);

		return html_entity_decode(new SubscriptionDistributionUi()->absent($data->e, $data->absencesAllowed, $data->absencesLeft, $data->amountDeducted, $data->forOther, $data->dutyMode)->body, ENT_QUOTES);

	}

	private function readPanelKeep(SubscriptionDistribution $eSubscriptionDistribution): string {
		return html_entity_decode(new SubscriptionDistributionUi()->keep($this->viewData('amap/subscriptionDistribution:keep', ['id' => $eSubscriptionDistribution['id']])->e)->body, ENT_QUOTES);
	}

	private function readPanelNew(Subscription $eSubscription): string {

		$data = $this->viewData('amap/subscriptionDistribution:absentNew', ['id' => $eSubscription['id']]);

		return new SubscriptionDistributionUi()->absentNew($data->eSubscriptionDistribution, $data->refusal, $data->absencesAllowed, $data->absencesLeft, $data->forOther, $data->dutyMode)->body;

	}

	/** L'absence postée par sa page : le message du refus, ou NULL quand elle est posée. */
	private function postAbsence(Subscription $eSubscription, Distribution $eDistribution, Distribution $eDistributionHost = new Distribution()): ?string {

		return $this->refusalOf('amap/subscriptionDistribution:doAbsent', [
			'id' => $this->lineOf($eSubscription, $eDistribution)['id'],
			'postponedTo' => $eDistributionHost->empty() ? '' : (string)$eDistributionHost['id']
		]);

	}

	private function refusalOf(string $path, array $input): ?string {

		$action = $this->executePageAction($path, $input);

		if($action instanceof \ReloadAction) {
			return NULL;
		}

		if(($action instanceof \FailAction) === FALSE) {
			throw new \Exception('la page rend '.($action === NULL ? 'rien' : get_class($action)));
		}

		$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action);

		return is_string($fail) ? $fail : strip_tags(implode(' ', array_column($fail->format(), 1)));

	}

	/** La vente de cette date, créée comme le producteur la crée. */
	private function sell(Contract $eContract, Subscription $eSubscription, Distribution $eDistribution): \selling\Sale {

		$connected = \user\ConnectionLib::getOnline()['id'];

		$this->connect($this->userProducer);
		SaleLib::createByDistribution($this->producer($eContract), $eDistribution);
		$this->connect($connected);

		$eItem = \selling\Item::model()
			->select(['sale'])
			->whereSubscription($eSubscription)
			->whereShopDate($eDistribution['shopDate'])
			->get();

		if($eItem->empty()) {
			throw new \Exception('la vente de la date n\'est pas créée');
		}

		return \selling\SaleLib::getById($eItem['sale']['id']);

	}

	private function settleSale(\selling\Sale $eSale): void {

		\payment\PaymentTransactionLib::addCollection($eSale, new \Collection([new \payment\Payment([
			'method' => \payment\MethodLib::getById($this->methodCash()),
			'amountIncludingVat' => $eSale['priceIncludingVat'],
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date()
		])]));

	}

	private function lineOf(Subscription $eSubscription, Distribution $eDistribution): SubscriptionDistribution {

		return SubscriptionDistribution::model()
			->select(SubscriptionDistribution::getSelection())
			->whereSubscription($eSubscription)
			->whereDistribution($eDistribution)
			->get();

	}

}
?>
