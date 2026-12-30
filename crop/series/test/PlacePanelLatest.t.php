<?php
namespace series;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Au plan d'assolement, un clic sur une série choisit sa fiche dans la liste, et la planche ouvre son panneau. Chacun montre le
 * dernier clic, quel que soit l'ordre des réponses, et l'un n'annule pas l'autre.
 *
 * Sans base : le plan et la liste demandent la saison entière. Ils sont réduits à trois séries, à deux planches et à la fiche
 * choisie, que chaque réponse nomme.
 *
 * Lancement : dev/test package=series file=PlacePanelLatest
 */
class PlacePanelLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testCardIsTheOneOfTheLastSeries(): void {

		$this->assertEquals([['2', '3'], 'Série 3'], $this->play('
			openSeries(2);
			openSeries(3);
			await answer(1, answers.third);
			await answer(0, answers.second);
			return [getAsked("series"), getCard()];
		'), 'la fiche d\'une première série, arrivée après, ne remplace pas celle de la seconde');

	}

	public function testCardStillComesOnceTheListIsLoaded(): void {

		$this->assertEquals(['Série 2'], $this->play('
			openSeries(2);
			get("#series-selector").renderOuter(screens.list);
			await answer(0, answers.second);
			return [getCard()];
		'), 'la liste chargée entre le clic et sa réponse ne perd pas la fiche demandée');

	}

	public function testPanelIsTheOneOfTheLastBed(): void {

		$this->assertEquals([['11', '12'], 'Planche 12'], $this->play('
			openBed(11);
			openBed(12);
			await answer(1, answers.bed12);
			await answer(0, answers.bed11);
			return [getAsked("bed"), get("#place-panel").textContent];
		'), 'la première planche, arrivée après, ne remplit pas le panneau ouvert sur la seconde');

	}

	public function testBedDoesNotDropTheCard(): void {

		$this->assertEquals(['Série 2', 'Planche 11'], $this->play('
			openSeries(2);
			openBed(11);
			await answer(1, answers.bed11);
			await answer(0, answers.second);
			return [getCard(), get("#place-panel").textContent];
		'), 'une planche ouverte juste après une série ne retire pas sa fiche');

	}

	private function play(string $scenario): ?array {

		$list = '<div id="series-selector"><div id="series-selector-list"><div id="series-selector-1" class="series-selector-cultivation selected">Série 1</div></div></div>';

		$h = '<div id="zone-container">';
			foreach([1 => 11, 2 => 11, 3 => 12] as $series => $bed) {
				$h .= '<div class="place-grid-series-timeline" data-series="'.$series.'" data-bed="'.$bed.'"></div>';
			}
			foreach([11, 12] as $bed) {
				$h .= '<div><a id="bed-'.$bed.'" class="place-bed-panel" data-bed="'.$bed.'"></a></div>';
			}
		$h .= '</div>'.$list;

		$getCard = fn(int $series): array => $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs('#series-selector-1')->innerHtml('Série '.$series));
		$getBed = fn(int $bed): array => $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs('#place-panel')->innerHtml('Planche '.$bed));

		return $this->playScreen(
			['crop/series/static/js/place.js'],
			['plan' => $h, 'list' => $list, 'loading' => '<div class="place-panel-loading"></div>'],
			['second' => $getCard(2), 'third' => $getCard(3), 'bed11' => $getBed(11), 'bed12' => $getBed(12)],
			'
				const openSeries = series => run(get(`[data-series="${series}"]`), "SeriesPanel.openSeries(this)");
				const openBed = bed => run(get(`#bed-${bed}`), "SeriesPanel.openBed(this, this.dataset.bed)");
				const getAsked = name => requests.map(({url}) => new URL(url, "https://www.dev").searchParams.get(name));
				const getCard = () => get("#series-selector-1").textContent;
				// Sans le réveil de la page, qui reprend la dernière visite du plan
				document.body.renderInner(screens.plan);
				'.$scenario
		);

	}

}
?>
