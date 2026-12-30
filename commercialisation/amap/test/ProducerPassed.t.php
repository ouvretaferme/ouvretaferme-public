<?php
namespace amap;

/**
 * Les livraisons passées d'un producteur : le chemin de son écran et de l'onglet Distributions d'un contrat vers
 * la feuille de chacune, qui n'avait que son adresse.
 *
 * Ce qui s'y prouve :
 * 1. une livraison passée du mois en cours garde sa place au calendrier du producteur, neutre, et mène à sa feuille ;
 * 2. celle d'un mois passé ne s'y lit qu'avec « Mois passés », le bouton de l'écran du bureau, qui se retourne ;
 * 3. sans mois passé, le bouton ne s'offre pas ;
 * 4. le compte du calendrier reste celui des livraisons à venir ;
 * 5. sans date à venir, l'écran dit la dernière livraison et montre toutes les passées, sans bouton ;
 * 6. une date passée où il n'a pas livré reste au calendrier sans mener à une feuille ni compter : barrée quand il avait
 *    annulé sa livraison ou l'AMAP sa distribution, en contour quand il l'avait reportée ;
 * 7. dans un contrat, un jour passé mène le producteur à sa feuille, et le bureau à la sienne.
 *
 * Décor : `SubscriptionFixtureTest`, la saison de huit semaines, l'horloge avancée le long de ses dates.
 *
 * Lancement : dev/test package=amap file=ProducerPassed
 */
class ProducerPassedTest extends SubscriptionFixtureTest {

	/** Points 1 à 4. */
	public function testThePassedDeliveriesLeadToTheirSheet(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, , $cDistribution] = $this->passedScene();

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 0)).' 08:00:00');

		$html = $this->producerScreen($eProducer);

		$this->assertEquals([], $this->sheets($html, $eProducer, $cDistribution), 'une livraison à venir mène déjà à sa feuille');
		$this->assertFalse(str_contains($html, 'Mois passés'), 'un producteur sans mois passé se voit offrir « Mois passés »');

		$position = $this->positionInNextMonth($cDistribution);

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, $position)).' 08:00:00');

		$html = $this->producerScreen($eProducer);

		$this->assertEquals([$position - 1 => 'muted'], $this->sheets($html, $eProducer, $cDistribution), 'le calendrier ne mène pas à la livraison passée du mois, ou en montre d\'un mois passé');
		$this->assertTrue(str_contains($html, 'Mois passés'), '« Mois passés » ne s\'offre pas');
		$this->assertTrue(str_contains($this->flatten($html), 'Calendrier '.(8 - $position).' '), 'le compte du calendrier prend les livraisons passées');

		$html = $this->producerScreen($eProducer, '?past=1');

		$this->assertEquals(array_fill(0, $position, 'muted'), $this->sheets($html, $eProducer, $cDistribution), '« Mois passés » ne montre pas toutes les livraisons passées');
		$this->assertTrue(str_contains($html, 'Masquer les mois passés'), 'le bouton ne se retourne pas');
		$this->assertTrue(str_contains($this->flatten($html), 'Calendrier '.(8 - $position).' '), 'le compte du calendrier prend les mois passés');

		$this->assertTrue(str_contains($this->renderRoute(SheetUi::url($this->nth($cDistribution, 0), $eProducer)), 'Alice'), 'la feuille où mène le calendrier ne s\'ouvre pas');

	}

	/** Point 6, avec des livraisons encore à venir. */
	public function testACanceledDateStaysCrossedOutOncePassed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, , $cDistribution] = $this->passedScene();

		$position = $this->positionInNextMonth($cDistribution);

		// Sans build() : l'état que laisse l'annulation d'une livraison, éprouvée par `DistributionHolderCancelTest`.
		DistributionHolder::model()
			->whereProducer($eProducer)
			->whereDistribution($this->nth($cDistribution, $position - 1))
			->update(['status' => DistributionHolder::CANCELED]);

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, $position)).' 08:00:00');

		$html = $this->producerScreen($eProducer);

		$this->assertEquals([], $this->sheets($html, $eProducer, $cDistribution), 'une livraison annulée mène à une feuille');
		$this->assertEquals(1, $this->countSkipped($html), 'la livraison annulée ce mois-ci quitte le calendrier une fois son jour passé');
		$this->assertTrue(str_contains($this->flatten($html), 'Calendrier '.(8 - $position).' '), 'le compte du calendrier prend une livraison annulée');

	}

	/** Points 5 et 6. */
	public function testAFinishedSeasonShowsEveryPassedDelivery(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, , $cDistribution] = $this->passedScene();

		// Sans build() : l'annulation et le report d'une livraison sont éprouvés par `DistributionHolderCancelTest` et
		// `DistributionHolderPostponeTest`, seul compte ici l'état qu'ils laissent à une date devenue passée.
		DistributionHolder::model()
			->whereProducer($eProducer)
			->whereDistribution($this->nth($cDistribution, 2))
			->update(['status' => DistributionHolder::CANCELED]);

		DistributionHolder::model()
			->whereProducer($eProducer)
			->whereDistribution($this->nth($cDistribution, 3))
			->update(['status' => DistributionHolder::POSTPONED]);

		// La toute dernière est annulée par l'AMAP : la livraison reste à son nom, la distribution n'a pas eu lieu.
		Distribution::model()->update($this->nth($cDistribution, 7), ['status' => Distribution::CANCELED]);

		$eDistributionLast = $this->nth($cDistribution, 6);
		$last = $this->getDeliveryDate($eDistributionLast);

		$this->setClock(new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 7)))->modify('+1 day')->format('Y-m-d').' 08:00:00');

		$html = $this->producerScreen($eProducer);

		$expected = array_fill(0, 8, 'muted');
		unset($expected[2], $expected[3], $expected[7]);

		$this->assertEquals($expected, $this->sheets($html, $eProducer, $cDistribution), 'une saison finie ne montre pas ses livraisons, ou mène à la feuille de celle qu\'il avait annulée ou reportée');
		$this->assertEquals(1, substr_count($html, 'util-calendar-sheet-day util-calendar-sheet-held util-calendar-sheet-out'), 'la livraison reportée ne garde pas son contour');
		$this->assertEquals(2, $this->countSkipped($html), 'la livraison qu\'il a annulée et la distribution que l\'AMAP a annulée ne restent pas barrées');
		$this->assertTrue(
			str_contains($html, 'Votre dernière livraison a eu lieu le <a href="'.SheetUi::url($eDistributionLast, $eProducer).'">'.lcfirst(DistributionUi::getDayTitle($last, FALSE)).'</a>.'),
			'l\'écran ne mène pas à la feuille de la dernière livraison'
		);
		$this->assertFalse(str_contains($html, 'Mois passés'), 'le bouton s\'offre quand tout est déjà montré');

	}

	/** Point 7. */
	public function testAPassedDayOfAContractLeadsToTheSheet(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eContract, $cDistribution] = $this->passedScene();

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 2)).' 08:00:00');

		$html = $this->renderRoute('ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].'/contrats/'.$eContract['id'].'/distributions');

		$this->assertEquals([0 => 'muted', 1 => 'muted'], $this->sheets($html, $eProducer, $cDistribution), 'un jour passé du contrat ne mène pas à la feuille du producteur');

		$this->connect(self::USER);

		$html = $this->renderRoute('ferme/'.$this->amap.'/producteurs/'.$eProducer['id'].'/contrats/'.$eContract['id'].'/distributions');

		$this->assertEquals([], $this->sheets($html, $eProducer, $cDistribution), 'le bureau est mené à la feuille du producteur, qu\'il ne peut pas ouvrir');
		$this->assertTrue(str_contains($html, '"'.SheetUi::url($this->nth($cDistribution, 0)).'"'), 'un jour passé du contrat ne mène plus le bureau à la feuille de la date');

	}

	/** @return array{0: Producer, 1: Contract, 2: \Collection} */
	private function passedScene(): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Alice'), $eProduct, $ePoint, $cDistribution);

		return [$this->producer($eContract), $eContract, $cDistribution];

	}

	private function producerScreen(Producer $eProducer, string $arguments = ''): string {

		$this->forgetSeed();

		return $this->renderRoute('ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].$arguments);

	}

	/** Les jours barrés du calendrier, dont aucun n'est un lien. */
	private function countSkipped(string $html): int {
		return preg_match_all('/<span[^>]*class="util-calendar-sheet-day util-calendar-sheet-skipped"/', $html);
	}

	/**
	 * La première date dont la précédente tombe le même mois quand la toute première est d'un mois passé.
	 */
	private function positionInNextMonth(\Collection $cDistribution): int {

		$month = fn(int $position) => substr($this->getDeliveryDate($this->nth($cDistribution, $position)), 0, 7);

		return array_find(range(1, 7), fn(int $position) => ($month($position) === $month($position - 1) and $month($position) !== $month(0)));

	}

	/** @return array<int, string> l'état de chaque date de la saison dont le jour mène à la feuille du producteur, par rang */
	private function sheets(string $html, Producer $eProducer, \Collection $cDistribution): array {

		$sheets = [];

		foreach(range(0, 7) as $position) {

			$url = SheetUi::url($this->nth($cDistribution, $position), $eProducer);

			if(preg_match('/<a [^>]*href="'.preg_quote($url, '/').'"[^>]*class="util-calendar-sheet-day util-calendar-sheet-([a-z]+)/', $html, $matches) === 1) {
				$sheets[$position] = $matches[1];
			}

		}

		return $sheets;

	}

}
