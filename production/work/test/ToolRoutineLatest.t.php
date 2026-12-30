<?php
namespace work;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Le matériel propose les types de l'intervention à laquelle on le lie. Ce sont ceux de la dernière intervention cochée, quel
 * que soit l'ordre des réponses.
 *
 * Sans base, et sur un formulaire réduit au choix de l'intervention. La réponse est réduite au nom de l'intervention, ses
 * types venant de la base.
 *
 * Lancement : dev/test package=work file=ToolRoutineLatest
 */
class ToolRoutineLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testRoutinesAreTheOnesOfTheLastAction(): void {

		$form = new \util\FormUi();

		$h = $form->openAjax('/work/tool:doCreate');
			$h .= $form->radios('action', [1 => 'Semis', 2 => 'Récolte'], NULL, attributes: ['callbackRadioAttributes' => fn() => ['onchange' => 'Routine.refresh(this)']]);
			$h .= new RoutineUi()->getRoutinesGroup($form, new Tool(['structure' => new \structure\Structure(['id' => PHP_INT_MAX]), 'routineName' => NULL]), []);
		$h .= $form->close();

		$this->assertEquals([['1', '2'], 'Types de récolte'], $this->playScreen(
			['production/work/static/js/routine.js'],
			['create' => $h],
			['sowing' => ['field' => 'Types de semis'], 'harvest' => ['field' => 'Types de récolte']],
			'
				open(screens.create);
				click(get(`[name="action"][value="1"]`));
				click(get(`[name="action"][value="2"]`));
				await answer(1, answers.harvest);
				await answer(0, answers.sowing);
				return [requests.map(({body}) => body.get("action")), get(`[data-ref="routines"]`).textContent];
			'
		), 'les types du semis, arrivés après, ne remplacent pas ceux de la récolte');

	}

}
?>
