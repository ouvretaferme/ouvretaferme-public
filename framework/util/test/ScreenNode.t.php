<?php
namespace util;

require_once __DIR__.'/ScreenNodeFixture.php';

/**
 * Ce que `ScreenNodeFixture` doit à un navigateur et qu'un écran joué ne montre pas seul.
 *
 * Lancement : dev/test package=util file=ScreenNode
 */
class ScreenNodeTest extends \Test {

	use ScreenNodeFixture;

	public function testTickingAChoiceUnticksItsGroupOnly(): void {

		$getChoices = fn(string $prefix, string $checked): string => implode('', array_map(
			fn(string $value) => '<input type="radio" name="choice" id="'.$prefix.$value.'" value="'.$value.'"'.($value === $checked ? ' checked="checked"' : '').'/>',
			['a', 'b']
		));

		$screen = '<form>'.$getChoices('form-', 'a').'</form><div>'.$getChoices('page-', 'a').'</div>';

		$this->assertEquals([['form-b', 'page-a'], ['form-b', 'page-b'], ['form-b'], TRUE], $this->playScreen([], ['choices' => $screen], [], '
			const getChecked = () => ["form-a", "form-b", "page-a", "page-b"].filter(id => get("#"+ id).checked);
			open(screens.choices);
			get("#form-b").checked = true;
			const form = getChecked();
			click(get("#page-b"));
			const page = getChecked();
			get("#page-b").checked = false;
			return [form, page, getChecked(), get("#form-a").defaultChecked];
		'), 'un choix coché décoche ceux de son formulaire, ou ceux de la page sans formulaire, et en décocher un n\'en coche aucun autre');

	}

	public function testAppendingAnElementMovesIt(): void {

		$this->assertEquals([0, 1, TRUE], $this->playScreen([], ['boxes' => '<div id="from"><p id="moved"></p></div><div id="to"></div>'], [], '
			open(screens.boxes);
			const returned = get("#to").appendChild(get("#moved"));
			return [get("#from").childElementCount, get("#to").childElementCount, returned === get("#moved")];
		'), 'un élément ajouté ailleurs quitte sa place, et l\'ajout le rend');

	}

}
?>
