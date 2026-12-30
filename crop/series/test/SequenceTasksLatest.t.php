<?php
namespace series;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Une série créée depuis un itinéraire rappelle ses interventions, relues à chaque réglage de l'implantation. Le rappel est
 * celui du dernier réglage, quel que soit l'ordre des réponses.
 *
 * Sans base, et sur un formulaire réduit à la saison, celui du produit partant de l'itinéraire et de ses productions.
 *
 * Lancement : dev/test package=series file=SequenceTasksLatest
 */
class SequenceTasksLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testTasksAreTheOnesOfTheLastSeason(): void {

		$form = new \util\FormUi();

		$h = $form->openAjax('/series/series:doCreate');
			$h .= '<div id="series-create-plant-list"></div>';
			$h .= $form->select('season', [2026 => 2026, 2027 => 2027, 2028 => 2028], 2026);
			$h .= '<div id="series-create-tasks" data-sequence="'.PHP_INT_MAX.'" onrender="Series.watchTasksFromSequence(this)"></div>';
		$h .= $form->close();

		$getAnswer = fn(int $season): array => $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs('#series-create-tasks')->innerHtml('Semis en mars '.$season));

		$this->assertEquals([['2027', '2028'], 'Semis en mars 2028'], $this->playScreen(
			['crop/series/static/js/series.js'],
			['create' => $h],
			['first' => $getAnswer(2027), 'last' => $getAnswer(2028)],
			'
				open(screens.create);
				choose(get(`[name="season"]`), "2027");
				await wait(300);
				choose(get(`[name="season"]`), "2028");
				await wait(300);
				await answer(1, answers.last);
				await answer(0, answers.first);
				return [requests.map(({body}) => body.get("season")), get("#series-create-tasks").textContent];
			'
		), 'les interventions de 2027, arrivées après, ne remplacent pas celles de 2028');

	}

}
?>
