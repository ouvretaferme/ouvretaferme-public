<?php
namespace amap;

/**
 * Le mois de la prochaine distribution sur le tableau de bord de l'AMAP (`DashboardLib`, `DashboardUi`), et
 * l'écriture des dates qu'il partage avec le bloc des permanences.
 *
 * Ce qui s'y prouve, un cas par bug :
 *
 * 1. deux pages de mois pour quatre dates, ou un mois qui cache ses dates passées et annulées ;
 * 2. un jour qui n'ouvre pas la feuille de sa date ;
 * 3. une date sans producteur perdue dans le mois : ni marque sur son jour, ni ligne dessous, ou un geste qui
 *    n'est pas celui de la page des distributions ;
 * 4. la même date tue parce qu'elle tombe le mois suivant, ou parce qu'elle est la cinquième du mois ;
 * 5. la prochaine distribution sans producteur, dite deux fois ou sans sa marque ;
 * 6. une année écrite sur chaque date dès que la prochaine distribution tombe l'année suivante.
 *
 * L'état vide se tient dans `DistributionLinear`, le créneau et le lieu dans `Dashboard` et `PointOfTheDate`.
 *
 * Décor : `DutyFixtureTest`, l'horloge posée en janvier 2027, où les jeudis sont les 7, 14, 21 et 28.
 *
 * Lancement : dev/test package=amap file=DashboardMonth
 */
class DashboardMonthTest extends DutyFixtureTest {

	public function testOnePageForTheMonth(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructure, $distributions] = $this->month([3, 10, 17, 24, 31]);

		$this->hold($distributions, 0, 1, 2, 3, 4, 5);

		DistributionLib::updateStatusCollection(new \Collection([$distributions[2]['id'] => $distributions[2]]), Distribution::CANCELED);

		$this->setClock('2027-01-11 10:00:00');

		$document = $this->block($eStructure);

		$this->assertEquals(1, $document->querySelectorAll('.util-calendar-sheet')->count(), 'le bloc montre plusieurs mois');
		$this->assertEquals(
			[
				7 => ['muted'],
				14 => ['held', 'selected'],
				21 => ['skipped'],
				28 => ['held']
			],
			$this->days($document),
			'un jour du mois n\'a pas son état'
		);
		$this->assertEquals(
			array_map(fn(int $rank) => SheetUi::url($distributions[$rank]), [0, 1, 2, 3]),
			$this->links($document, 'a.util-calendar-sheet-day'),
			'un jour n\'ouvre pas la feuille de sa date'
		);
		$this->assertEquals([['Jeu. 14 janv.', SheetUi::url($distributions[1])]], $this->rows($document), 'une date livrée a sa ligne, ou la prochaine n\'a pas la sienne');
		$this->assertEquals([self::NAME_STRUCTURE_FIRST], $this->texts($document, '.util-vignettes > *'), 'la prochaine distribution ne dit pas qui la livre');

	}

	public function testADateWithoutProducerIsMarkedAndNamed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructure, $distributions] = $this->month([3, 10, 17, 24, 31]);

		$this->hold($distributions, 0, 1, 2, 4);

		// Sans le geste du producteur : l'annulation s'éprouve chez elle (`DistributionHolderCancel`), seul compte l'état qu'elle laisse.
		$eDistributionHolder = DistributionHolder::model()->select('id')->whereDistribution($distributions[1])->get();
		DistributionHolder::model()->update($eDistributionHolder, ['status' => DistributionHolder::CANCELED]);

		$document = $this->block($eStructure);

		$this->assertEquals(
			[
				7 => ['held', 'selected'],
				14 => ['held', 'warning'],
				21 => ['held'],
				28 => ['held', 'warning']
			],
			$this->days($document),
			'une date que personne ne livre ne se voit pas dans le mois'
		);
		$this->assertEquals(
			[
				['Jeu. 7 janv.', SheetUi::url($distributions[0])],
				['Jeu. 14 janv. Aucun producteur', SheetUi::url($distributions[1])],
				['Jeu. 28 janv. Aucun producteur', DistributionUi::urlUpdateHolders($distributions[3])]
			],
			$this->rows($document),
			'une date sans producteur n\'a pas sa ligne, ou la ligne n\'ouvre pas le geste de la page des distributions'
		);
		$this->assertEquals(
			[SheetUi::url($distributions[1]), DistributionUi::urlUpdateHolders($distributions[3])],
			$this->links($document, 'a.util-calendar-sheet-warning'),
			'le jour marqué et sa ligne ne mènent pas au même endroit'
		);

	}

	public function testTheNextMonthIsNotSilent(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructure, $distributions] = $this->month([3, 10, 17, 24, 31]);

		$this->hold($distributions, 0, 1, 2, 3);
		$this->setClock('2027-01-25 10:00:00');

		$document = $this->block($eStructure);

		$this->assertEquals([7 => ['muted'], 14 => ['muted'], 21 => ['muted'], 28 => ['held', 'selected']], $this->days($document), 'la fin du mois change de page ou marque une date passée');
		$this->assertEquals(
			['Jeu. 28 janv.', 'Jeu. 4 fév. Aucun producteur'],
			array_slice(array_column($this->rows($document), 0), 0, 2),
			'une date sans producteur se tait parce qu\'elle tombe le mois suivant'
		);

	}

	public function testTheFifthDateOfTheMonthIsMarked(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		// Cinq mardis, du 1er au 29 juin 2027 : le dernier passe après les quatre prochaines dates.
		$this->setClock('2027-05-28 10:00:00');

		[$eStructure, $distributions] = $this->scene([4, 11, 18, 25, 32]);

		$this->hold($distributions, 0, 1, 2, 3);

		$document = $this->block($eStructure);

		$this->assertEquals(
			[1 => ['held', 'selected'], 8 => ['held'], 15 => ['held'], 22 => ['held'], 29 => ['held', 'warning']],
			$this->days($document),
			'la cinquième date du mois se montre livrée alors que personne ne la livre'
		);
		$this->assertEquals(['Mar. 1er juin', 'Mar. 29 juin Aucun producteur'], array_column($this->rows($document), 0), 'la cinquième date du mois n\'a pas sa ligne');

	}

	public function testTheNextDateWithoutProducerIsSaidOnce(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructure, $distributions] = $this->month([3, 10, 17, 24, 31]);

		$this->hold($distributions, 1, 2, 3, 4);

		$document = $this->block($eStructure);

		$this->assertEquals(['held', 'selected', 'warning'], $this->days($document)[7], 'la prochaine distribution n\'est pas à la fois cernée et marquée');
		$this->assertEquals(
			[['Jeu. 7 janv. Aucun producteur', DistributionUi::urlUpdateHolders($distributions[0])]],
			$this->rows($document),
			'la prochaine distribution sans producteur se dit deux fois, ou ne se dit pas'
		);
		$this->assertEquals([], $this->texts($document, '.util-vignettes > *'), 'une date sans producteur en nomme un');

	}

	public function testTheYearIsSaidOnlyWhenItChanges(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->setClock('2026-12-20 10:00:00');

		[$eStructure, $distributions] = $this->scene([18, 25, 32, 39]);

		foreach([0, 1] as $rank) {
			$this->duty($distributions[$rank], 'zzTest Accueil');
		}

		$this->assertEquals('Jeu. 7 janv. Aucun producteur', $this->rows($this->block($eStructure))[0][0], 'la prochaine distribution porte l\'année que le mois dit déjà');
		$this->assertEquals(['Jeu. 7 janv.', 'Jeu. 14 janv.'], $this->dutyDates($eStructure), 'les permanences n\'écrivent pas les dates comme le bloc voisin');
		$this->assertFalse(DashboardLib::load('amap-duties', $eStructure)['untilWithYear'], '« jusqu\'au » dit l\'année que le mois dit déjà');

		$this->redate($distributions[0], '2026-12-31');

		$this->assertEquals('Jeu. 31 déc. Aucun producteur', $this->rows($this->block($eStructure))[0][0], 'témoin : la prochaine distribution est celle du 31 décembre');
		$this->assertEquals('Jeu. 14 janv. 2027 Aucun producteur', $this->rows($this->block($eStructure))[1][0], 'une date de l\'année suivante tait son année');
		$this->assertEquals(['Jeu. 31 déc.', 'Jeu. 14 janv. 2027'], $this->dutyDates($eStructure), 'les permanences taisent l\'année suivante');

	}

	/** L'AMAP au 4 janvier 2027, ses premières dates posées à autant de jours, et ses distributions par rang. */
	private function month(array $days): array {

		$this->setClock('2027-01-04 10:00:00');

		return $this->scene($days);

	}

	private function scene(array $days): array {

		$eStructure = $this->amap();
		$this->solePoint($eStructure);

		$distributions = $this->ranked($this->seasonNear($eStructure, $days));

		$this->connect(self::USER);

		return [$eStructure, $distributions];

	}

	/** Le même producteur tient les dates de ces rangs. */
	private function hold(array $distributions, int ...$ranks): void {

		$cDistribution = new \Collection();
		$cDistributionHeld = new \Collection();

		foreach($distributions as $rank => $eDistribution) {

			$cDistribution[$eDistribution['id']] = $eDistribution;

			if(in_array($rank, $ranks, TRUE)) {
				$cDistributionHeld[$eDistribution['id']] = $eDistribution;
			}

		}

		DistributionHolderLib::synchronizeByProducer($this->link($this->structureFirst), $cDistribution, $cDistributionHeld);

	}

	private function block(\structure\Structure $eStructure): \Dom\HTMLDocument {
		return \Dom\HTMLDocument::createFromString(new DashboardUi()->render('amap-distributions', $eStructure, DashboardLib::load('amap-distributions', $eStructure)), LIBXML_NOERROR);
	}

	/** Les jours du mois qui portent une date, avec ce qui les distingue. */
	private function days(\Dom\HTMLDocument $document): array {

		$days = [];

		foreach($document->querySelectorAll('a.util-calendar-sheet-day') as $day) {
			$days[(int)$day->textContent] = array_values(array_filter(
				['held', 'muted', 'skipped', 'selected', 'warning'],
				fn(string $state) => $day->classList->contains('util-calendar-sheet-'.$state)
			));
		}

		return $days;

	}

	/** Chaque ligne du bloc, sa date et sa pastille sans son créneau, et ce qu'elle ouvre. */
	private function rows(\Dom\HTMLDocument $document): array {

		return array_map(
			fn(\Dom\Element $row) => [$this->spaced(($row->querySelector('b')?->textContent ?? $row->firstElementChild->textContent).' '.$row->querySelector('.badge')?->textContent), $row->getAttribute('href')],
			iterator_to_array($document->querySelectorAll('a.util-row'), FALSE)
		);

	}

	private function links(\Dom\HTMLDocument $document, string $selector): array {
		return array_map(fn(\Dom\Element $link) => $link->getAttribute('href'), iterator_to_array($document->querySelectorAll($selector), FALSE));
	}

	private function texts(\Dom\HTMLDocument $document, string $selector): array {
		return array_map(fn(\Dom\Element $node) => $this->spaced($node->textContent), iterator_to_array($document->querySelectorAll($selector), FALSE));
	}

	/** Un texte de l'écran, ses espaces insécables rendues simples. */
	private function spaced(string $text): string {
		return trim(str_replace("\u{a0}", ' ', $text));
	}

	private function dutyDates(\structure\Structure $eStructure): array {

		$html = new DashboardUi()->render('amap-duties', $eStructure, DashboardLib::load('amap-duties', $eStructure));

		return $this->texts(\Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR), '.util-row > div:first-child');

	}

}
?>
