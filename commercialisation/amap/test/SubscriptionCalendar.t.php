<?php
namespace amap;

/**
 * Le calendrier d'une souscription, sur sa fiche chez le producteur et au bureau (lot lm-adherent du 2026-12-25).
 *
 * Ce qui s'y prouve :
 * 1. chaque date se lit à son état : passée, à servir, dont le panier part à une autre date, qui le reçoit, annulée.
 *    Une livraison reportée portait la même case qu'une livraison annulée, et la date d'accueil rien ;
 * 2. la date d'accueil que l'adhérent n'avait pas retenue est au calendrier, où elle manquait ;
 * 3. une date annulée puis passée reste annulée, alors que sa ligne garde son panier, et une date passée d'un
 *    brouillon, dont aucun panier n'est livré, est passée comme celle d'une souscription signée ;
 * 4. chaque date qui n'est pas servie comme le contrat le prévoit a sa phrase au-dessus, dans l'ordre des jours, et
 *    les autres n'en ont pas ;
 * 5. une livraison annulée par le producteur se dit de son côté sans le nommer, et le nomme au bureau ;
 * 6. le jour ouvre le geste que sa date permet, et la phrase d'une absence qu'on peut annuler y mène aussi ;
 * 7. une date déduite est annulée, sans date d'accueil ;
 * 8. un jour que la formule remplacée portait aussi montre la date de la souscription ;
 * 9. le calendrier du contrat et celui du producteur dessinent une date au même état que la fiche : au contrat une
 *    date passée était pleine comme une date à venir, et une date annulée portait le contour d'un report ; chez le
 *    producteur, une livraison reportée était barrée comme une annulée.
 *
 * Décor : `SubscriptionFixtureTest`, une saison de huit semaines dont l'adhérente ne retient pas la dernière date.
 *
 * Lancement : dev/test package=amap file=SubscriptionCalendar
 */
class SubscriptionCalendarTest extends SubscriptionFixtureTest {

	public function testEachDateIsShownAtItsState(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->calendarScene(Contract::POSTPONE);

		$this->assertEquals($this->expected($cDistribution, ['held', 'held', 'held', 'held', 'held', 'held', 'held']), $this->recordDays($this->read($eSubscription, Contract::PRODUCER)), 'témoin : le calendrier d\'une souscription sans absence');
		$this->assertEquals([], $this->changes($this->read($eSubscription, Contract::PRODUCER)), 'une souscription servie comme prévu porte une phrase');

		// Le producteur reporte la deuxième date à la dernière, que l'adhérente n'avait pas retenue. Elle est absente à la
		// troisième, reportée à la quatrième, et le bureau annule la cinquième.
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/index:doPostponeDelivery', [
			'id' => $this->structureFirst,
			'producer' => $this->producer($eSubscription['contract'])['id'],
			'distribution' => $this->nth($cDistribution, 1)['id'],
			'postponedTo' => $this->nth($cDistribution, 7)['id'],
			'message' => ''
		]), 'témoin : la livraison ne se reporte pas');
		$this->absent($eSubscription, $this->nth($cDistribution, 2), $this->nth($cDistribution, 3));
		$this->cancelFifth($cDistribution);

		$states = ['held', 'out', 'out', 'postponed', 'skipped', 'held', 'held', 'postponed'];

		$this->assertEquals($this->expected($cDistribution, $states), $this->recordDays($this->read($eSubscription, Contract::PRODUCER)), 'le calendrier du producteur');
		$this->assertEquals($this->expected($cDistribution, $states), $this->recordDays($this->read($eSubscription, Contract::AMAP)), 'le calendrier du bureau');

		// L'absence d'Inès ne concerne qu'elle : le contrat et le producteur livrent ce jour-là.
		$statesContract = ['held', 'out', 'held', 'held', 'skipped', 'held', 'held', 'held'];

		$this->assertEquals($this->expected($cDistribution, $statesContract), $this->contractDays($eSubscription, Contract::PRODUCER), 'le calendrier du contrat chez le producteur');
		$this->assertEquals($this->expected($cDistribution, $statesContract), $this->producerDays($eSubscription), 'le calendrier du producteur, tous contrats');

		// Une date que le contrat a perdue ne reste qu'à l'onglet du producteur.
		$this->assertEquals(
			array_values(array_diff($this->expected($cDistribution, $statesContract), [$this->expected($cDistribution, $statesContract)[4]])),
			$this->contractDays($eSubscription, Contract::AMAP),
			'le calendrier du contrat au bureau'
		);

		$name = ContractProductUi::getNameQuantity($eSubscription['product'], 2.0);
		$single = ContractProductUi::getNameQuantity($eSubscription['product'], 1.0);

		$this->assertEquals([
			$this->short($cDistribution, 1) => 'Livraison reportée au '.$this->full($cDistribution, 7),
			$this->short($cDistribution, 2) => 'Absence posée, panier reporté au '.$this->full($cDistribution, 3),
			$this->short($cDistribution, 3) => $this->plain($name).', dont 1 reporté du '.$this->full($cDistribution, 2),
			$this->short($cDistribution, 4) => 'Annulée par l\'AMAP',
			$this->short($cDistribution, 7) => $this->plain($single).', reporté du '.$this->full($cDistribution, 1)
		], $this->changes($this->read($eSubscription, Contract::PRODUCER)), 'les phrases des dates qui ne sont pas servies comme prévu');

		// La sixième date passe : la première aussi, et l'annulée le reste.
		$this->setClock(new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 5)))->modify('+1 day')->format('Y-m-d').' 10:00:00');

		$this->assertEquals(
			$this->expected($cDistribution, ['muted', 'out', 'out', 'muted', 'skipped', 'muted', 'held', 'postponed']),
			$this->recordDays($this->read($eSubscription, Contract::PRODUCER)),
			'le calendrier une fois six dates passées'
		);
		$this->assertEquals(
			$this->expected($cDistribution, ['muted', 'out', 'muted', 'muted', 'skipped', 'muted', 'held', 'held']),
			$this->contractDays($eSubscription, Contract::PRODUCER),
			'le calendrier du contrat une fois six dates passées'
		);

	}

	public function testADeliveryCanceledByTheProducerIsSaidForEachReader(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->calendarScene(Contract::POSTPONE);

		$this->connect($this->userProducer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/index:doCancelDelivery', [
			'id' => $this->structureFirst,
			'producer' => $this->producer($eSubscription['contract'])['id'],
			'distribution' => $this->nth($cDistribution, 2)['id'],
			'message' => ''
		]), 'témoin : la livraison ne s\'annule pas');

		$states = ['held', 'held', 'skipped', 'held', 'held', 'held', 'held'];
		$day = $this->short($cDistribution, 2);

		foreach([Contract::PRODUCER => 'Livraison annulée', Contract::AMAP => 'Non livrée par le producteur'] as $side => $text) {

			$html = $this->read($eSubscription, $side);

			$this->assertEquals($this->expected($cDistribution, $states), $this->recordDays($html), 'le calendrier lu du côté '.$side);
			$this->assertEquals([$day => $text], $this->changes($html), 'la phrase lue du côté '.$side);

		}

	}

	public function testTheDayOpensTheGestureOfItsDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->calendarScene(Contract::DEDUCT);

		$this->absent($eSubscription, $this->nth($cDistribution, 1), new Distribution());

		$html = $this->read($eSubscription, Contract::PRODUCER);

		$this->assertEquals($this->expected($cDistribution, ['held', 'skipped', 'held', 'held', 'held', 'held', 'held']), $this->recordDays($html), 'le calendrier après une absence déduite');
		$this->assertEquals([$this->short($cDistribution, 1) => 'Absence posée'], $this->changes($html), 'la phrase d\'une absence déduite');

		$document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
		$links = array_map(fn(\Dom\Element $day): string => $day->getAttribute('href'), iterator_to_array($document->querySelectorAll('a.util-calendar-sheet-day')));

		$expected = [];

		for($position = 0; $position < 7; $position++) {

			$eSubscriptionDistribution = $this->lineOf($eSubscription, $this->nth($cDistribution, $position));

			$expected[] = ($position === 1)
				? SubscriptionDistributionUi::urlKeep($eSubscriptionDistribution, Contract::PRODUCER)
				: SubscriptionDistributionUi::urlAbsent($eSubscriptionDistribution, Contract::PRODUCER);

		}

		$this->assertEquals($expected, $links, 'les gestes que les jours ouvrent');

		$this->assertEquals(
			[SubscriptionDistributionUi::urlKeep($this->lineOf($eSubscription, $this->nth($cDistribution, 1)), Contract::PRODUCER)],
			array_map(fn(\Dom\Element $row): string => $row->getAttribute('href'), iterator_to_array($document->querySelectorAll('div:has(+ .util-calendar-sheets) .util-row[href]'))),
			'la phrase d\'une absence qu\'on peut annuler n\'y mène pas'
		);

	}

	public function testAPassedDateOfADraftIsPassed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->calendarScene(Contract::POSTPONE);

		Subscription::model()->update($eSubscription, ['status' => Subscription::DRAFT]);

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 2)).' 09:00:00');

		foreach([Contract::PRODUCER, Contract::AMAP] as $side) {
			$this->assertEquals($this->expected($cDistribution, ['muted', 'muted', 'held', 'held', 'held', 'held', 'held']), $this->recordDays($this->read($eSubscription, $side)), $side.' : une date passée du brouillon se lit comme une date à venir');
		}

	}

	public function testADayOfTheReplacedFormulaShowsTheDateOfTheSubscription(): void {

		// Deux lignes du même jour, telles que `getForMember()` les range : la sienne, puis celle de la formule remplacée.
		$line = fn(int $id, bool $replaced) => new SubscriptionDistribution([
			'id' => $id,
			'replaced' => $replaced,
			'distribution' => new Distribution(['shopDate' => new \shop\Date(['deliveryDate' => '2026-06-04'])])
		]);

		$calendar = SubscriptionDistributionLib::getCalendar(new \Collection([$line(1, FALSE), $line(2, TRUE)]));

		$this->assertEquals([1], array_values(array_map(
			fn(SubscriptionDistribution $eSubscriptionDistribution) => $eSubscriptionDistribution['id'],
			array_filter($calendar[0]['days'], fn(SubscriptionDistribution $eSubscriptionDistribution) => $eSubscriptionDistribution->notEmpty())
		)), 'le jour montre la date perdue de la formule remplacée');

	}

	/** @return array{Subscription, \Collection} la souscription d'Inès, qui retient sept des huit dates */
	private function calendarScene(string $absence): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$this->tune($eContract, ['absence' => $absence, 'absenceDelay' => 0, 'absencesMax' => NULL]);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Inès'), $eProduct, $ePoint, $cDistribution, array_slice(array_values($cDistribution->getIds()), 0, 7));

		// Le produit et son unité, que les phrases nomment.
		$eSubscription['product'] = SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection())['product'];

		return [$eSubscription, $cDistribution];

	}

	/** La fiche que la route rend au producteur ou au bureau. */
	private function read(Subscription $eSubscription, string $side): string {

		$eProducer = $this->producer($eSubscription['contract']);

		$this->connect(match($side) {
			Contract::PRODUCER => $this->userProducer,
			Contract::AMAP => self::USER
		});

		return $this->renderRoute(match($side) {
			Contract::PRODUCER => 'ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'],
			Contract::AMAP => 'ferme/'.$this->amap.'/producteurs/'.$eProducer['id']
		}.'/souscriptions/'.$eSubscription['id']);

	}

	/** Les jours de l'onglet Distributions du contrat, chez le producteur ou au bureau. */
	private function contractDays(Subscription $eSubscription, string $side): array {

		$eContract = $eSubscription['contract'];
		$eProducer = $this->producer($eContract);

		$this->connect(match($side) {
			Contract::PRODUCER => $this->userProducer,
			Contract::AMAP => self::USER
		});

		return $this->recordDays($this->renderRoute(match($side) {
			Contract::PRODUCER => 'ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'],
			Contract::AMAP => 'ferme/'.$this->amap.'/producteurs/'.$eProducer['id']
		}.'/contrats/'.$eContract['id'].'/distributions'));

	}

	/** Les jours du calendrier du producteur dans cette AMAP. */
	private function producerDays(Subscription $eSubscription): array {

		$this->connect($this->userProducer);

		return $this->recordDays($this->renderRoute('ferme/'.$this->structureFirst.'/amap/'.$this->producer($eSubscription['contract'])['id']));

	}

	private function cancelFifth(\Collection $cDistribution): void {

		$this->connect(self::USER);

		$eDistribution = $this->nth($cDistribution, 4);

		DistributionLib::updateStatusCollection(new \Collection([$eDistribution['id'] => $eDistribution]), Distribution::CANCELED);

	}

	private function absent(Subscription $eSubscription, Distribution $eDistribution, Distribution $eDistributionHost): void {

		SubscriptionDistributionLib::absent($this->lineOf($eSubscription, $eDistribution), [
			'postponedTo' => $eDistributionHost->empty() ? '' : (string)$eDistributionHost['id']
		]);

	}

	private function lineOf(Subscription $eSubscription, Distribution $eDistribution): SubscriptionDistribution {

		return SubscriptionDistribution::model()
			->select(SubscriptionDistribution::getSelection())
			->whereSubscription($eSubscription)
			->whereDistribution($eDistribution)
			->get();

	}

	/** Les états attendus, dans l'ordre des dates, à la forme de `recordDays()`. */
	private function expected(\Collection $cDistribution, array $states): array {
		return array_map(fn(int $position, string $state): string => (int)substr($this->getDeliveryDate($this->nth($cDistribution, $position)), 8, 2).' '.$state, array_keys($states), $states);
	}

	/** @return array<string, string> les phrases au-dessus du calendrier, par jour */
	private function changes(string $html): array {

		$changes = [];

		foreach(\Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('div:has(+ .util-calendar-sheets) .util-row') as $row) {
			$changes[$this->plain($row->firstElementChild->textContent)] = $this->plain($row->lastElementChild->textContent);
		}

		return $changes;

	}

	private function short(\Collection $cDistribution, int $position): string {
		return $this->plain(DistributionUi::getDayShort($this->getDeliveryDate($this->nth($cDistribution, $position))));
	}

	/** Le jour d'une date, avec son année quand elle n'est pas celle du jour. */
	private function full(\Collection $cDistribution, int $position): string {

		$date = $this->getDeliveryDate($this->nth($cDistribution, $position));

		return \util\DateUi::numeric($date, (substr($date, 0, 4) === substr(\Clock::date(), 0, 4)) ? \util\DateUi::DAY_MONTH : \util\DateUi::DATE);

	}

	private function plain(string $html): string {
		return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html))));
	}

}
