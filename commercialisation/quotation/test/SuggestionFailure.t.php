<?php
namespace quotation;

require_once __DIR__.'/../../../main/main/test/ScriptFailureFixture.php';

/**
 * Les quatre gestes du suivi automatique qu'un script enregistre : suivre une cotation, répondre à une suggestion, ne plus
 * la transmettre, tout suivre. Quand la réponse n'arrive pas, l'écran garde le geste fait : la personne doit lire qu'il n'est
 * peut-être pas enregistré.
 *
 * Sans base. Lancement : dev/test package=quotation file=SuggestionFailure
 */
class SuggestionFailureTest extends \Test {

	use \main\ScriptFailureFixture;

	public function testUnsavedGestureIsSaid(): void {

		$screen = '
			<div class="quotation-entry-row">
				<div class="field-switch" data-value-on="1" data-value-off="0"><input name="tracked" value="1"></div>
				<button type="button">Ajouter</button>
			</div>
		';

		$gestures = [
			'/quotation/suggestion:doUpdateTracking' => ['input', 'QuotationSuggestion.updateTracking(this, 7, 3, false)'],
			'/quotation/suggestion:doAnswerSuggestion' => ['button', 'QuotationSuggestion.answer(this, 7, 3, 12, "accepted")'],
			'/quotation/suggestion:doUpdatePause' => ['button', 'QuotationSuggestion.updatePause(this, 7, 3, true)'],
			'/quotation/suggestion:doTrackAll' => ['button', 'QuotationSuggestion.trackAll(this, 7)'],
		];

		foreach($gestures as $url => [$selector, $code]) {

			$this->assertEquals([[$url], ['La panne.']], $this->playFailure(['commercialisation/quotation/static/js/suggestion.js'], $screen, '
				window.location.search = "";
				run(get("'.$selector.'"), '.json_encode($code).');
				await breakDown(0);
				return [requests.map(({url}) => url), shown];
			'), $url);

		}

	}

}
?>
