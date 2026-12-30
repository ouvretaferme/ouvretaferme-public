<?php
namespace toolbox;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Le calculateur des besoins en fertilisation relit sa dose un quart de seconde après la dernière frappe. La dose montrée
 * est celle de la dernière saisie quel que soit l'ordre des réponses, et le calcul demandé au choix de la surface libre
 * porte le champ que ce choix vient d'ouvrir.
 *
 * Sans base : la culture et la matière se saisissent à la main, l'écran et les réponses passent par l'interface.
 *
 * Lancement : dev/test package=toolbox file=FertilizationLatest
 */
class FertilizationLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testDoseIsTheOneOfTheLastInput(): void {

		// 120 kg d'azote par hectare sur 36 m², soit 0,432 kg : 10,8 kg d'un engrais à 4 %, 5,4 kg à 8 %
		$this->assertEquals(['5,4 kg'], $this->play('
			type(get(`[name="nitrogen[0]"]`), "4");
			await wait(250);
			type(get(`[name="nitrogen[0]"]`), "8");
			await wait(250);
			await answer(1, answers.last);
			await answer(0, answers.first);
			return [document.querySelectorAll("#fertilization-result .util-figure-value")[1].textContent];
		'), 'la dose à 4 %, arrivée après, ne remplace pas celle à 8 %');

	}

	public function testSurfaceIsAskedWithTheFieldItOpens(): void {

		$this->assertEquals(['block', '100', FALSE], $this->play('
			click(get(`[name="use"][value="block"]`));
			await wait(250);
			const [{body}] = requests;
			return [body.get("use"), body.get("areaTarget"), body.has("bedWidth")];
		'), 'la surface libre se calcule avec sa surface, sans la largeur de planche que le choix a fermée');

	}

	private function play(string $scenario): ?array {

		$build = fn(string $nitrogen): array => FertilizationLib::build([
			'use' => 'bed', 'bedWidth' => '75', 'alleyWidth' => '45', 'lengthTarget' => '30', 'areaTarget' => '100',
			'crop' => \reference\ToolboxFertilizationCrop::MANUAL, 'material' => [\reference\ToolboxFertilizationMaterial::COMPOSITION],
			'nitrogen' => [\reference\ToolboxFertilizationCrop::MANUAL => '120', 0 => $nitrogen],
		], new \Collection(), new \Collection());

		$getAnswer = function(string $nitrogen) use($build): array {
			[$eSeries, $eToolboxFertilizationCrop, $eToolboxFertilizationYield, $materials] = $build($nitrogen);
			return $this->getScreenAnswer('toolbox/fertilization', 'calculate', [
				'eSeries' => $eSeries,
				'materials' => $materials,
				'result' => FertilizationLib::getResult($eSeries, $eToolboxFertilizationCrop, $eToolboxFertilizationYield, $materials),
			]);
		};

		[$eSeries, , , $materials] = $build('');

		$screen = new FertilizationUi()->get(
			new \structure\Structure(), '/forum/fertilization', new \Collection(), new \Collection(), new \Collection(),
			$eSeries, new \reference\ToolboxFertilizationCrop(), new \reference\ToolboxFertilizationYield(), $materials, NULL
		);

		return $this->playScreen(
			['production/toolbox/static/js/calculator.js', 'production/toolbox/static/js/fertilization.js'],
			['fertilization' => $screen],
			['first' => $getAnswer('4'), 'last' => $getAnswer('8')],
			'
				// Ni les onglets de la page ni la recherche d\'une espèce ne servent ici
				run(null, "Lime.Tab = {restore: () => {}}; globalThis.AutocompleteField = {start: () => {}};");

				open(screens.fertilization);
			'.$scenario
		);

	}

}
?>
