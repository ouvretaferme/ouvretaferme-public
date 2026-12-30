<?php
namespace planning;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * « Enregistrer » demandé juste après le choix d'une semaine, avant la réponse qui redessine « Quand » : l'envoi attend
 * cette réponse et part sur la semaine choisie. Il tombe si la réponse ne vient pas, et l'écran le dit, ou si la personne se passe de cette
 * semaine entre-temps, par « Non planifié » ou par Échap dans la boite d'un rappel.
 *
 * Le bouton grisé pendant l'attente se juge dans Chrome, le banc n'ayant pas de style : seule sa classe se lit ici.
 *
 * Lancement : dev/test package=planning file=WhenPending
 */
class WhenPendingTest extends HarvestFixtureTest {

	use \util\ScreenNodeFixture;

	// Des semaines à venir, qu'une intervention à faire peut prendre
	private const string BEFORE = '2026-W20';
	private const string CHOSEN = '2026-W21';
	private const string LAST = '2026-W22';

	public function setUp(): void {
		parent::setUp();
		$this->setClock('2026-05-04 10:00:00');
	}

	public function testTaskWaitsForItsWeek(): void {

		$this->assertEquals([[], TRUE, [self::CHOSEN], FALSE], $this->playTask('
			choose(weeks.chosen);
			send();
			const waiting = [[...sent], isGrey()];
			await answer(0, answers.chosen);
			return [...waiting, sent, isGrey()];
		'), 'rien ne part avant la réponse, puis un seul envoi, sur la semaine choisie, et le bouton se rend');

	}

	public function testTaskLeavesAtOnceWithoutPendingWeek(): void {

		$this->assertEquals([[self::BEFORE], [self::BEFORE, self::CHOSEN]], $this->playTask('
			send();
			const first = [...sent];
			choose(weeks.chosen);
			await answer(0, answers.chosen);
			send();
			return [first, sent];
		'), 'sans semaine attendue, ou une fois la réponse arrivée, l\'envoi part aussitôt');

	}

	public function testTaskWaitsForTheLastWeek(): void {

		$this->assertEquals([[], [self::LAST]], $this->playTask('
			choose(weeks.chosen);
			send();
			choose(weeks.last);
			await answer(0, answers.chosen);
			const waiting = [...sent];
			await answer(1, answers.last);
			return [waiting, sent];
		'), 'la réponse d\'une semaine dépassée ne libère pas l\'envoi, celle de la dernière choisie si');

	}

	public function testTaskIsNotSentWithoutAnswer(): void {

		$this->assertEquals([[], FALSE, ['La panne.'], [self::BEFORE]], $this->playTask('
			choose(weeks.chosen);
			send();
			await cut(0);
			const dropped = [[...sent], isGrey(), shown];
			send();
			return [...dropped, sent];
		'), 'une coupure laisse tomber l\'envoi retenu, et le suivant repart de la semaine affichée');

	}

	public function testUnplannedDropsThePendingWeek(): void {

		$this->assertEquals([[NULL], TRUE], $this->playTask('
			const unplanned = get("[data-planning-task-create-unplanned]");
			choose(weeks.chosen);
			click(unplanned);
			send();
			await answer(0, answers.chosen);
			return [sent, unplanned.checked];
		'), 'après « Non planifié » l\'envoi part aussitôt et sans semaine, et la réponse tardive ne le décoche pas');

	}

	public function testReminderWaitsForItsWeek(): void {

		$this->assertEquals([[], [self::CHOSEN]], $this->playReminder('
			choose(weeks.chosen);
			send();
			const waiting = [...sent];
			await answer(0, answers.chosen);
			return [waiting, sent];
		'), 'un rappel attend sa semaine comme une intervention');

	}

	public function testReminderIsNotSentWithoutAnswer(): void {

		$this->assertEquals([[], ['La panne.']], $this->playReminder('
			choose(weeks.chosen);
			send();
			await cut(0);
			return [sent, shown];
		'), 'une coupure laisse tomber le rappel, et l\'écran le dit');

	}

	public function testEscapeDropsTheReminder(): void {

		$this->assertEquals([[], self::BEFORE], $this->playReminder('
			choose(weeks.chosen);
			send();
			get("#box").dispatchEvent(new CustomEvent("quickInlineReset", {bubbles: true}));
			await answer(0, answers.chosen);
			return [sent, get(`[name="when"]`).value];
		'), 'Échap abandonne l\'envoi retenu et la semaine demandée');

	}

	/** « Modifier une intervention », à faire, sur ce que rend `taskDay:getWhen`. */
	private function playTask(string $scenario): ?array {

		$getWhen = fn(string $week): string => new TaskCreateUi()->getWhen(
			$this->eStructure,
			TaskCreateLib::getWeeks($this->eStructure, \series\Task::TODO),
			$week,
			TaskCreateLib::getDays($week),
			NULL,
			\series\Task::TODO,
			'planned'
		);

		$form = new \util\FormUi();

		$h = '<div id="panel-task-update">';
			$h .= $form->openAjax('/series/task:doUpdate');
				$h .= '<div class="form-group">';
					$h .= TaskCreateUi::getWhenWrapper($this->eStructure, \series\Task::TODO, $getWhen(self::BEFORE), 'planned');
					$h .= TaskCreateUi::getUnplanned($form, 'planned');
				$h .= '</div>';
				$h .= $form->submit('Enregistrer');
			$h .= $form->close();
		$h .= '</div>';

		return $this->playPending($h, 'planned[week]', fn(string $week) => ['when' => $getWhen($week), 'week' => $week], '
			const choose = week => run(document.body, `PlanningTaskCreateWhen.select("${week}")`);
		', $scenario);

	}

	/** Un rappel saisi sur place : « Quand » vit hors du formulaire de la boite. */
	private function playReminder(string $scenario): ?array {

		$eReminder = fn(string $week): Reminder => new Reminder([
			'id' => NULL, 'status' => Reminder::DONE, 'week' => $week, 'date' => NULL, 'days' => []
		]);
		$getWhen = fn(string $week): string => new ReminderUi()->getWhen($this->eStructure, $eReminder($week));

		$form = new \util\FormUi();

		$h = '<div id="box">';
			$h .= $form->openAjax('/planning/taskWeek:doReminderUpdate', ['class' => 'util-quick-inline-field']);
				$h .= $form->hidden('id', $this->eStructure['id']);
				$h .= $form->hidden('when', self::BEFORE).$form->hidden('date', '');
				$h .= $form->submit('Enregistrer');
			$h .= $form->close();
		$h .= '</div>';
		$h .= \main\QuickInlineUi::linked('box', $getWhen(self::BEFORE));

		return $this->playPending($h, 'when', fn(string $week) => ['when' => $getWhen($week)], '
			const choose = week => run(document.body, `PlanningReminderWhen.select("'.ReminderUi::getWhenId($eReminder(self::BEFORE)).'", "${week}")`);
		', $scenario);

	}

	/**
	 * `sent` garde la semaine de chaque envoi que rien n'a retenu avant l'écoute de Lime, qui est sur le document. Le banc
	 * n'arrête pas un événement : l'arrêt se lit sur lui.
	 */
	private function playPending(string $screen, string $field, \Closure $getAnswer, string $choose, string $scenario): ?array {

		return $this->playScreen(
			['production/planning/static/js/planning.js'],
			['form' => $screen],
			['chosen' => $getAnswer(self::CHOSEN), 'last' => $getAnswer(self::LAST)],
			'
				const weeks = {chosen: "'.self::CHOSEN.'", last: "'.self::LAST.'"};
				const sent = [];
				const shown = [];
				context.Lime.Alert.showStaticError = message => shown.push(message);
				document.body.dataset.ajaxFailure = "La panne.";
				HTMLFormElement.prototype.requestSubmit = function(submitter = null) {
					this.dispatchEvent(new CustomEvent("submit", {
						bubbles: true,
						submitter: submitter,
						stopped: false,
						preventDefault: () => {},
						stopImmediatePropagation() { this.stopped = true; }
					}));
				};
				document.addEventListener("submit", event => {
					if(event.stopped === false) {
						sent.push(run(event.target, `return new FormData(this).get("'.$field.'")`));
					}
				});
				const send = () => get("form").requestSubmit(get(`[type="submit"]`));
				const isGrey = () => get(`[type="submit"]`).classList.contains("disabled");
				'.$choose.'
				open(screens.form);
				'.$scenario.'
			'
		);

	}

}
?>
