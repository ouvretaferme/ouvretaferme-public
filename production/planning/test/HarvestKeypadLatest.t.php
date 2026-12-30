<?php
namespace planning;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Le pavé de récolte demande la saisie détaillée du jour touché à chaque ouverture, dans une feuille que tous les jours
 * partagent. Il montre celle du dernier jour ouvert, quel que soit l'ordre des réponses, et fermé il n'en reçoit aucune.
 *
 * Sans base : la feuille et ses « + » passent par l'interface, la saisie détaillée est réduite à un texte.
 *
 * Lancement : dev/test package=planning file=HarvestKeypadLatest
 */
class HarvestKeypadLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testDetailIsTheOneOfTheLastDay(): void {

		$this->assertEquals([2, 'mardi', 'Temps passé mardi'], $this->play('
			click(getDay("lundi"));
			click(getDay("mardi"));
			await answer(1, answers.tuesday);
			await answer(0, answers.monday);
			return [requests.length, getKeypad("[data-keypad-day]").textContent, getKeypad("[data-keypad-detail]").textContent];
		'), 'la saisie détaillée du lundi, arrivée après, ne se pose pas dans le pavé ouvert sur mardi');

	}

	public function testClosedKeypadReceivesNothing(): void {

		$this->assertEquals([1, TRUE, ''], $this->play('
			click(getDay("lundi"));
			click(get(".util-sheet-close"));
			await answer(0, answers.monday);
			return [requests.length, get("#planning-harvest-keypad").hidden, getKeypad("[data-keypad-detail]").textContent];
		'), 'le pavé fermé ne reçoit plus la saisie détaillée demandée à son ouverture');

	}

	private function play(string $scenario): ?array {

		$h = '';

		foreach(['lundi', 'mardi'] as $day) {
			$h .= HarvestKeypadUi::getOpener('Tomate', $day, [\series\Task::KG], '/planning/harvestWeek:doHarvest', [], detail: '/planning/harvestWeek:open?jour='.$day);
		}

		$h .= new HarvestKeypadUi()->getSheet(new \user\User(['id' => PHP_INT_MAX, 'firstName' => 'Ana', 'lastName' => 'Roche', 'vignette' => NULL]));

		$getAnswer = fn(string $detail): array => $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs('#planning-harvest-keypad [data-keypad-detail]')->innerHtml('<p>'.$detail.'</p>'));

		return $this->playScreen(
			['production/planning/static/js/planning.js', 'main/main/static/js/keypad.js', 'production/planning/static/js/harvestKeypad.js'],
			['week' => $h],
			['monday' => $getAnswer('Temps passé lundi'), 'tuesday' => $getAnswer('Temps passé mardi')],
			'
				const getDay = day => get(`[data-keypad-day="${day}"]`);
				const getKeypad = selector => get("#planning-harvest-keypad "+ selector);

				open(screens.week);
			'.$scenario
		);

	}

}
?>
