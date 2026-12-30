<?php
namespace planning;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * « Nouvelle intervention » demande la variété, le calibre et « Partagé » des cultures choisies. Ces champs sont ceux du
 * dernier choix, quel que soit l'ordre des réponses, et aucun ne revient une fois la dernière culture retirée.
 *
 * Sans base, et sur un formulaire réduit au choix des cultures, celui du produit partant de la semaine et de ses actions. La
 * réponse passe par l'interface.
 *
 * Lancement : dev/test package=planning file=TaskChoiceLatest
 */
class TaskChoiceLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testFieldsAreTheOnesOfTheLastCulture(): void {

		$this->assertEquals([['1', '2'], ['Courges sous abri']], $this->play('
			pick("1");
			pick("2");
			await answer(1, answers.squash);
			await answer(0, answers.tomato);
			return [requests.map(({body}) => body.get("cultivation[]")), getShared()];
		'), '« Partagé » des tomates, arrivé après, ne remplace pas celui des courges');

	}

	public function testNothingComesBackOnceTheCultureIsRemoved(): void {

		$this->assertEquals([1, []], $this->play('
			pick("1");
			pick("");
			await answer(0, answers.tomato);
			return [requests.length, getShared()];
		'), 'sans culture choisie, ses champs ne reviennent pas avec la réponse encore attendue');

	}

	private function play(string $scenario): ?array {

		$form = new \util\FormUi();

		$h = $form->openAjax('/planning/taskDay:doCreate');
			$h .= $form->hidden('id', PHP_INT_MAX);
			$h .= $form->hidden('week', '2027-W02');
			$h .= '<div id="cultivations">'.$form->hidden('cultivation[]').'</div>';
			$h .= $form->hidden(NULL, NULL, ['data-planning-task-choice' => 'true', 'data-autocomplete-items' => 'cultivations']);
			$h .= '<fieldset data-ref="variety"></fieldset><div data-ref="size"></div><div data-ref="shared"></div>';
		$h .= $form->close();

		$getAnswer = fn(int $id, string $series, string $plant): array => $this->getScreenAnswer('planning/taskDay', 'getCultivationFields', ['eTask' => new \series\Task([
			'action' => new \work\Action(),
			'category' => new \work\Category(),
			'cVariety' => new \Collection(),
			'varietiesIntersect' => [],
			'cSize' => new \Collection(),
			'cCultivationShared' => new \Collection([$id => new \series\Cultivation([
				'id' => $id,
				'series' => new \series\Series(['name' => $series]),
				'plant' => new \plant\Plant(['id' => $id, 'name' => $plant, 'fqn' => NULL, 'vignette' => NULL])
			])])
		])]);

		return $this->playScreen(
			['production/planning/static/js/planning.js'],
			['create' => $h],
			['tomato' => $getAnswer(1, 'Tomates en tunnel', 'Tomate'), 'squash' => $getAnswer(2, 'Courges sous abri', 'Courge')],
			'
				// Le champ « Espèce ou série » écrit ses choix cachés avant de le dire
				const pick = cultivation => {
					get(`[name="cultivation[]"]`).value = cultivation;
					emit(get("[data-planning-task-choice]"), "autocompleteUpdate");
				};

				const getShared = () => [...document.querySelectorAll(`[data-ref="shared"] .form-control-label`)].map(({textContent}) => textContent.trim());

				open(screens.create);
			'.$scenario
		);

	}

}
?>
