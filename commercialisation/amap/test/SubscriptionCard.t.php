<?php
namespace amap;

/**
 * La carte d'une souscription, dans l'onglet Contrats de l'adhérent (lot lm-adherent du 2026-12-25).
 *
 * Ce qui s'y prouve :
 * 1. une souscription signée se lit en une ligne, son compte et son montant, sans intitulé ni absence nulle, et sans
 *    bande d'état : la signature est l'état attendu, et la bande se répétait sur chaque carte ;
 * 2. sa prochaine distribution tient la place de l'icône, qui revient quand rien n'est plus à venir ;
 * 3. une absence sort de ce compte et se dit dessous, sur le nombre permis, avec ce qu'elle devient dans le régime
 *    du contrat ;
 * 4. un brouillon garde sa bande et son accent, seul état qui attend un geste ;
 * 5. une résiliée qui court garde sa bande, sans accent, et dit le montant qui reste dû ;
 * 6. un arrêt demandé garde sa bande sur une souscription encore signée ;
 * 7. une souscription finie dit ses distributions passées et le jour où elle a pris fin, sans bande ;
 * 8. un adhérent sorti lit ses absences sans le nombre permis, n'en posant plus.
 *
 * Décor : `SubscriptionFixtureTest`, une saison de huit distributions à 3,50 €, trois absences au plus.
 *
 * Lancement : dev/test package=amap file=SubscriptionCard
 */
class SubscriptionCardTest extends SubscriptionFixtureTest {

	public function testASignedCardSaysItsCountAndItsAmount(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->cardScene(Contract::POSTPONE);

		$this->assertEquals(
			[['8 distributions, 28,00 €'], $this->dayOf($cDistribution, 0), NULL, FALSE],
			$this->readCard($eSubscription),
			'la carte d\'une souscription signée'
		);

	}

	public function testAPostponedAbsenceKeepsTheAmount(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->cardScene(Contract::POSTPONE);

		$this->absent($eSubscription, $this->nth($cDistribution, 1), $this->nth($cDistribution, 4));

		$this->assertEquals(['7 distributions sur 8, 28,00 €', '1 absence sur 3, reportée'], $this->readCard($eSubscription)[0], 'la carte après une absence reportée');

		$this->absent($eSubscription, $this->nth($cDistribution, 2), $this->nth($cDistribution, 5));

		$this->assertEquals(['6 distributions sur 8, 28,00 €', '2 absences sur 3, reportées'], $this->readCard($eSubscription)[0], 'la carte après deux absences reportées');

	}

	public function testADeductedAbsenceLowersTheAmount(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->cardScene(Contract::DEDUCT);

		$this->absent($eSubscription, $this->nth($cDistribution, 1), new Distribution());

		$this->assertEquals(['7 distributions sur 8, 24,50 €', '1 absence sur 3, déduite'], $this->readCard($eSubscription)[0], 'la carte après une absence déduite');

		// Un contrat sans maximum n'a pas de total à dire.
		$this->tune($eSubscription['contract'], ['absencesMax' => NULL]);

		$this->assertEquals(['7 distributions sur 8, 24,50 €', '1 absence, déduite'], $this->readCard($eSubscription)[0], 'la carte sous un contrat sans maximum d\'absences');

	}

	public function testADraftKeepsItsBand(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->cardScene(Contract::POSTPONE, sign: FALSE);

		$this->assertEquals(
			[
				['Distributions du '.\util\DateUi::numeric($this->getDeliveryDate($this->nth($cDistribution, 0)), \util\DateUi::DAY_MONTH).' au '.\util\DateUi::numeric($this->getDeliveryDate($this->nth($cDistribution, 7)), \util\DateUi::DATE)],
				'Brouillon, non signée',
				TRUE
			],
			[$this->readCard($eSubscription)[0], ...array_slice($this->readCard($eSubscription), 2)],
			'la carte d\'un brouillon'
		);

	}

	public function testACanceledCardThatStillRunsSaysWhatIsOwed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->cardScene(Contract::POSTPONE);

		// La résiliation part d'une souscription relue, comme la page la lit : l'étape `endAt.within` pèse la date
		// contre la période du contrat, que seule la sélection fait descendre.
		SubscriptionLib::cancel(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()), [
			'endAt' => $this->getDeliveryDate($this->nth($cDistribution, 2)),
			'canceledReason' => 'zzTest déménagement',
			'canceledBy' => Subscription::PRODUCER,
			'notify' => '0'
		]);

		[$lines, $day, $band, $accent] = $this->readCard($eSubscription);

		$this->assertEquals('3 distributions, montant dû de 10,50 €', $lines[0], 'la carte d\'une résiliée qui court ne dit pas ce qui reste dû');
		$this->assertEquals([$this->dayOf($cDistribution, 0), 'Résiliée le '.\util\DateUi::numeric(\Clock::date(), \util\DateUi::DATE), FALSE], [$day, $band, $accent], 'la prochaine date, la bande et l\'accent d\'une résiliée qui court');

	}

	public function testACardCanceledBeforeItsStartOnlySaysItsBand(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription] = $this->cardScene(Contract::POSTPONE);

		$eSubscriptionRead = SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection());

		SubscriptionLib::cancel($eSubscriptionRead, [
			'endAt' => $eSubscriptionRead->getEndAtEmpty(),
			'canceledReason' => 'zzTest déménagement',
			'canceledBy' => Subscription::PRODUCER,
			'notify' => '0'
		]);

		[$lines, $day, $band] = $this->readCard($eSubscription);

		$this->assertEquals([[], NULL, 'Résiliée le '.\util\DateUi::numeric(\Clock::date(), \util\DateUi::DATE)], [$lines, $day, $band], 'la carte d\'une résiliée qui n\'a rien reçu compte ce qui n\'a pas eu lieu');

	}

	public function testAStopAskedKeepsItsBandOnASignedCard(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->cardScene(Contract::POSTPONE);

		$eSubscriptionRequest = new SubscriptionRequest([
			'subscription' => $eSubscription,
			'distribution' => $this->nth($cDistribution, 1),
			'type' => SubscriptionRequest::STOP,
			'status' => SubscriptionRequest::WAITING
		]);

		// Sans `build()` ni e-mail : la carte lit la demande qui attend, d'où qu'elle vienne.
		SubscriptionRequest::model()->insert($eSubscriptionRequest);

		[$lines, , $band, $accent] = $this->readCard($eSubscription);

		$this->assertEquals('8 distributions, 28,00 €', $lines[0], 'témoin : la souscription dont l\'arrêt est demandé n\'est plus signée');
		$this->assertTrue(str_starts_with((string)$band, 'Arrêt demandé à '), 'la carte ne dit pas l\'arrêt demandé : '.$band);
		$this->assertFalse($accent, 'l\'arrêt demandé prend l\'accent d\'un geste à faire');

	}

	public function testAFinishedCardSaysWhatIsPast(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->cardScene(Contract::POSTPONE);

		$endAt = SubscriptionLib::getById($eSubscription['id'], ['endAt'])['endAt'];

		$this->setClock(new \DateTimeImmutable(max($endAt, $this->getDeliveryDate($this->nth($cDistribution, 7))))->modify('+1 day')->format('Y-m-d').' 10:00:00');

		$this->assertEquals(
			[['8 distributions passées, 28,00 €', 'Terminé le '.\util\DateUi::numeric($endAt, \util\DateUi::DATE)], NULL, NULL, FALSE],
			$this->readCard($eSubscription),
			'la carte d\'une souscription finie'
		);

	}

	/** Ce qui sort du contrat s'empile sous le montant, un « et » par ligne. */
	public function testTheCardStacksTheCanceledDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->cardScene(Contract::POSTPONE);

		$this->connect(self::USER);
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/distribution:doCancelCollection', ['ids' => [$this->nth($cDistribution, 3)['id']]]), 'témoin : la distribution ne s\'annule pas');

		$this->assertEquals('et 1 date annulée', $this->readCard($eSubscription)[0][1] ?? NULL, 'la carte n\'écrit pas la date annulée sous le montant');

	}

	public function testARetiredMemberReadsNoAllowance(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->cardScene(Contract::DEDUCT);

		$this->absent($eSubscription, $this->nth($cDistribution, 1), new Distribution());

		$this->connect($this->userEmployee);

		$data = $this->viewData('amap/'.$this->amap.'/contrats');
		$lines = new \ReflectionMethod(SubscriptionUi::class, 'getCardLines')->invoke(NULL, $data->cSubscriptionRunning->first(), FALSE, FALSE);

		$this->assertEquals('1 absence, déduite', $lines[1], 'la carte d\'un adhérent sorti');

	}

	/** @return array{Subscription, \Collection} la souscription de Lison, qui a son compte, et les huit dates */
	private function cardScene(string $absence, bool $sign = TRUE): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$this->tune($eContract, ['absence' => $absence, 'absenceDelay' => 0, 'absencesMax' => 3]);

		$eCustomer = $this->customer($eStructureAmap, 'Lison', $this->getUser($this->userEmployee));

		$eSubscription = $sign
			? $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution)
			: $this->subscribe($eStructureAmap, $eContract, $this->post($eContract, $eCustomer, $eProduct, $ePoint, $cDistribution->getIds()));

		return [$eSubscription, $cDistribution];

	}

	private function absent(Subscription $eSubscription, Distribution $eDistribution, Distribution $eDistributionHost): void {

		$eSubscriptionDistribution = SubscriptionDistribution::model()
			->select(SubscriptionDistribution::getSelection())
			->whereSubscription($eSubscription)
			->whereDistribution($eDistribution)
			->get();

		SubscriptionDistributionLib::absent($eSubscriptionDistribution, [
			'postponedTo' => $eDistributionHost->empty() ? '' : (string)$eDistributionHost['id']
		]);

	}

	/**
	 * La carte que l'onglet Contrats rend à Lison : ses lignes, le jour du mois tenu à la place de l'icône ou NULL, sa
	 * bande d'état ou NULL, et si elle prend l'accent d'un geste à faire.
	 *
	 * @return array{list<string>, ?int, ?string, bool}
	 */
	private function readCard(Subscription $eSubscription): array {

		$this->connect($this->userEmployee);

		$document = \Dom\HTMLDocument::createFromString($this->renderRoute('amap/'.$this->amap.'/contrats'), LIBXML_NOERROR);
		$card = $document->querySelector('a.util-deck[href$="/souscriptions/'.$eSubscription['id'].'"]');

		$text = fn(\Dom\Element $element): string => trim(preg_replace('/\s+/u', ' ', $element->textContent));

		$lines = array_map($text, iterator_to_array($card->querySelectorAll('.util-deck-more > div')));
		$day = $card->querySelector('.util-calendar-day');
		$band = $card->querySelector('.util-deck-band-state');

		return [
			$lines,
			($day === NULL) ? NULL : (int)$day->textContent,
			($band === NULL) ? NULL : $text($band),
			$card->classList->contains('util-deck-accent-todo')
		];

	}

	private function dayOf(\Collection $cDistribution, int $position): int {
		return (int)substr($this->getDeliveryDate($this->nth($cDistribution, $position)), 8, 2);
	}

}
