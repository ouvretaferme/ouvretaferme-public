<?php
namespace series;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Une intervention modifiée propose les variétés de l'espèce cochée. Ce sont celles de la dernière espèce, quel que soit
 * l'ordre des réponses, et aucune ne revient une fois l'intervention rendue à toute la série.
 *
 * Sans base, et sur un formulaire réduit au choix de l'espèce. Les variétés de la réponse passent par l'interface.
 *
 * Lancement : dev/test package=series file=TaskVarietyLatest
 */
class TaskVarietyLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testVarietiesAreTheOnesOfTheLastPlant(): void {

		$this->assertEquals([['1', '2'], ['Butternut', 'Potimarron']], $this->play('
			click(getPlant("1"));
			click(getPlant("2"));
			await answer(1, answers.squash);
			await answer(0, answers.tomato);
			return [requests.map(({body}) => body.get("cultivation")), getVarieties()];
		'), 'les variétés de tomate, arrivées après, ne remplacent pas celles de courge');

	}

	public function testNothingComesBackForTheWholeSeries(): void {

		$this->assertEquals([1, []], $this->play('
			click(getPlant("1"));
			click(getPlant(""));
			await answer(0, answers.tomato);
			return [requests.length, getVarieties()];
		'), '« Toute la série » cochée avant la réponse ne laisse pas revenir les variétés de tomate');

	}

	private function play(string $scenario): ?array {

		$form = new \util\FormUi();

		$h = $form->openAjax('/series/task:doUpdate');
			$h .= $form->hidden('structure', PHP_INT_MAX).$form->hidden('id', PHP_INT_MAX);
			$h .= $form->radios('cultivation', ['' => 'Toute la série', 1 => 'Tomate', 2 => 'Courge'], NULL, attributes: ['callbackRadioAttributes' => fn() => ['onclick' => 'Task.updateSelectCultivation(this)']]);
			$h .= '<div data-ref="varieties"></div>';
		$h .= $form->close();

		$getAnswer = fn(string ...$names): array => $this->getScreenAnswer('series/task', 'getVarietiesField', [
			'e' => new Task(['variety' => new \plant\Variety()]),
			'eCultivation' => new Cultivation(['cSlice' => new \Collection(array_map(
				fn(string $name) => new Slice(['variety' => new \plant\Variety(['id' => crc32($name), 'name' => $name])]),
				$names
			))]),
		]);

		return $this->playScreen(
			['crop/series/static/js/task.js'],
			['update' => $h],
			['tomato' => $getAnswer('Cornue', 'Marmande'), 'squash' => $getAnswer('Butternut', 'Potimarron')],
			'
				const getPlant = cultivation => get(`[name="cultivation"][value="${cultivation}"]`);
				const getVarieties = () => ["Butternut", "Cornue", "Marmande", "Potimarron"].filter(name => get(`[data-ref="varieties"]`).textContent.includes(name));
				open(screens.update);
				'.$scenario
		);

	}

}
?>
