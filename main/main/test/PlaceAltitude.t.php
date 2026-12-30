<?php
namespace main;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * L'altitude d'un lieu se déduit de ses coordonnées, et le formulaire la garde dans un champ. Elle est celle du dernier
 * lieu choisi : un lieu dont l'altitude est inconnue vide le champ, et une réponse en retard n'écrit rien.
 *
 * Sans base : l'altitude est la réponse que rend `/main/place:altitudeByLngLat`.
 *
 * Lancement : dev/test package=main file=PlaceAltitude
 */
class PlaceAltitudeTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testUnknownAltitudeEmptiesTheField(): void {

		$this->assertEquals(['120', ''], $this->play('
			choosePlace("known");
			await answer(0, answers.known);
			const known = getAltitude();
			choosePlace("unknown");
			await answer(1, answers.unknown);
			return [known, getAltitude()];
		'), 'l\'altitude du premier lieu ne reste pas sur le second');

	}

	public function testAltitudeIsTheOneOfTheLastPlace(): void {

		$this->assertEquals([2, '840'], $this->play('
			choosePlace("known");
			choosePlace("last");
			await answer(1, answers.last);
			await answer(0, answers.known);
			return [requests.length, getAltitude()];
		'), 'la réponse au premier lieu, arrivée après, ne remplace pas celle du second');

	}

	public function testANullAltitudeIsKept(): void {

		$this->assertEquals('0', $this->play('
			choosePlace("sea");
			await answer(0, answers.sea);
			return [getAltitude()];
		')[0] ?? NULL, 'au niveau de la mer, l\'altitude est connue');

	}

	private function play(string $scenario): ?array {

		$places = '';

		foreach(['known' => '[3.1, 45.7]', 'last' => '[2.9, 45.5]', 'sea' => '[3.1, 43.2]', 'unknown' => '[4.3, 50.8]'] as $name => $lngLat) {
			$places .= '<button type="button" id="place-'.$name.'" onclick="MainPlace.updateAltitude(this, '.$lngLat.')"></button>';
		}

		return $this->playScreen(
			['main/main/static/js/place.js'],
			['form' => '<form>'.$places.'<input type="text" name="altitude" value="35"/></form>'],
			[
				'known' => ['altitude' => 120],
				'last' => ['altitude' => 840],
				'sea' => ['altitude' => 0],
				'unknown' => ['altitude' => NULL],
			],
			'
				const choosePlace = name => click(get(`#place-${name}`));
				const getAltitude = () => String(get(`[name="altitude"]`).value);
				open(screens.form);
				'.$scenario
		);

	}

}
?>
