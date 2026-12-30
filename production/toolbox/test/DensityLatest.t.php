<?php
namespace toolbox;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Le calculateur de densités relit son résultat un quart de seconde après la dernière frappe. Les chiffres montrés sont
 * ceux de la dernière saisie quel que soit l'ordre des réponses, et le calcul demandé au choix de la surface libre porte
 * les champs que ce choix vient d'ouvrir.
 *
 * Sans base : la saisie passe par `DensityLib`, l'écran et les réponses par l'interface.
 *
 * Lancement : dev/test package=toolbox file=DensityLatest
 */
class DensityLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	const INPUT = ['use' => 'bed', 'bedWidth' => '100', 'alleyWidth' => '50', 'rows' => '4', 'plantSpacing' => '30', 'rowSpacing' => '40', 'lengthTarget' => '20', 'areaTarget' => '100'];

	public function testFiguresAreTheOnesOfTheLastInput(): void {

		// 2 rangs, puis 6 : 100 / 30 × 6 × 20 mL
		$this->assertEquals(['plants pour 20 mL', '400'], $this->play('
			type(get(`[name="rows"]`), "2");
			await wait(250);
			type(get(`[name="rows"]`), "6");
			await wait(250);
			await answer(1, answers.last);
			await answer(0, answers.first);
			return getTotal();
		'), 'le résultat de 2 rangs, arrivé après, ne remplace pas celui de 6 rangs');

	}

	public function testSurfaceIsAskedWithTheFieldsItOpens(): void {

		$this->assertEquals(['block', '100', FALSE], $this->play('
			click(get(`[name="use"][value="block"]`));
			await wait(250);
			const [{body}] = requests;
			return [body.get("use"), body.get("areaTarget"), body.has("bedWidth")];
		'), 'la surface libre se calcule avec sa surface, sans la largeur de planche que le choix a fermée');

	}

	private function play(string $scenario): ?array {

		$getData = function(array $input): array {
			[$eSeries, $eCultivation] = DensityLib::build($input + self::INPUT);
			return [$eSeries, $eCultivation, DensityLib::getPlan($eSeries, $eCultivation)];
		};

		$getAnswer = fn(array $input): array => $this->getScreenAnswer('toolbox/density', 'calculate', ['plan' => $getData($input)[2]]);

		return $this->playScreen(
			['production/toolbox/static/js/calculator.js', 'production/toolbox/static/js/density.js'],
			['density' => new DensityUi()->get(new \structure\Structure(), '/forum/density', ...$getData([]))],
			['first' => $getAnswer(['rows' => '2']), 'last' => $getAnswer(['rows' => '6'])],
			'
				// Le dessin se mesure, ce qui demande un navigateur
				run(null, "globalThis.SequenceDensityView = {fit: () => {}}");

				const getTotal = () => {
					const figure = [...document.querySelectorAll("#density-result .util-figure")][2];
					return [figure.querySelector(".util-figure-label").textContent, figure.querySelector(".util-figure-value").textContent];
				};

				open(screens.density);
			'.$scenario
		);

	}

}
?>
