<?php
namespace planning;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * « Quand » d'un rappel se redessine pour la semaine choisie, qui part avec lui. C'est la dernière choisie, quel que soit
 * l'ordre des réponses.
 *
 * Sans base : les jours passent par l'interface. Les onglets des semaines, qui lisent les saisons de la structure, n'y sont pas,
 * et le choix d'une semaine s'appelle comme eux.
 *
 * Lancement : dev/test package=planning file=ReminderWhenLatest
 */
class ReminderWhenLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testWeekIsTheLastChosen(): void {

		$this->assertEquals([['2027-W03', '2027-W04'], '2027-W04', '2027-W04'], $this->play('
			await answer(1, answers.fourth);
			await answer(0, answers.third);
		'), 'la semaine cliquée en premier, arrivée après, ne remplace ni « Quand » ni la semaine qui part');

	}

	public function testWeekIsTheLastChosenWhenAnswersCameInOrder(): void {

		$this->assertEquals([['2027-W03', '2027-W04'], '2027-W04', '2027-W04'], $this->play('
			await answer(0, answers.third);
			await answer(1, answers.fourth);
		'), 'la première semaine, arrivée d\'abord, n\'empêche pas la seconde de s\'afficher');

	}

	private function play(string $answers): ?array {

		$getWhen = fn(string $week): string => new ReminderUi()->getWhen(new \structure\Structure(['id' => PHP_INT_MAX]), new Reminder([
			'id' => NULL, 'status' => Reminder::DONE, 'week' => $week, 'date' => NULL, 'days' => [],
		]));

		$form = new \util\FormUi();

		$h = $form->openAjax('/planning/taskWeek:doReminderCreate');
			$h .= $form->hidden('id', PHP_INT_MAX);
			$h .= $form->hidden('when', '2027-W02').$form->hidden('date', NULL);
			$h .= $getWhen('2027-W02');
		$h .= $form->close();

		$id = ReminderUi::getWhenId(new Reminder(['id' => NULL]));

		return $this->playScreen(
			['production/planning/static/js/planning.js'],
			['create' => $h],
			['third' => ['when' => $getWhen('2027-W03')], 'fourth' => ['when' => $getWhen('2027-W04')]],
			'
				const chooseWeek = week => run(document.body, `PlanningReminderWhen.select("'.$id.'", "${week}")`);
				open(screens.create);
				chooseWeek("2027-W03");
				chooseWeek("2027-W04");
				'.$answers.'
				return [requests.map(({body}) => body.get("week")), get("#'.$id.'").dataset.planningReminderWhen, get(`[name="when"]`).value];
			'
		);

	}

}
?>
