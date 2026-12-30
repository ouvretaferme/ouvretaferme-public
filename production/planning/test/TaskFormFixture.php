<?php
namespace planning;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Le formulaire d'une intervention, « Nouvelle intervention » ou « Modifier une intervention », joué sous node
 * (`ScreenNodeFixture`) avec les scripts qui en redessinent les champs.
 *
 * Un trait hors d'un `.t.php`, que chaque fichier charge par `require_once`, comme celui qu'il emploie.
 */
trait TaskFormFixture {

	use \util\ScreenNodeFixture;

	/** En plus de ce que donne `playScreen()`, le formulaire `$form` est posé sans que ses champs à liste se lancent. */
	protected function playTaskForm(string $form, array $answers, string $scenario): ?array {

		return $this->playScreen(
			[
				'framework/util/static/js/form.js',
				'crop/series/static/js/task.js',
				'crop/sequence/static/js/relative.js',
				'production/work/static/js/tool.js',
				'production/planning/static/js/planning.js'
			],
			['form' => $form],
			$answers,
			'document.body.innerHTML = screens.form;'.$scenario
		);

	}

	/** Ce que le formulaire envoie à `series/task:getFields` quand on y choisit `$eAction`. */
	protected function getFieldsBody(string $form, \work\Action $eAction): array {

		$requests = $this->playTaskForm($form, [], '
			run(get("form"), "PlanningTaskAction.fields(this, {value: '.$eAction['id'].'})");
			return requests.map(({url, body}) => [url, Object.fromEntries(body)]);
		');

		$this->assertEquals(['/series/task:getFields'], array_column($requests ?? [], 0), 'le choix d\'une action demande ses champs, une fois');

		return $requests[0][1] ?? [];

	}

}
?>
