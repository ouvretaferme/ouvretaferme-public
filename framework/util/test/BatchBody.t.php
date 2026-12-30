<?php
namespace util;

require_once __DIR__.'/ScreenNodeFixture.php';

/**
 * `batch-open` sur le body dit qu'une barre de sélection est affichée (`Batch.updateBody()`), et cache au
 * téléphone la barre de structure et l'en-tête. Une action de masse qui recharge la page ou son panneau
 * dans le même contexte (`ReloadAction`, `ReloadLayerAction`) retire la barre sans `navigation.wakeup`,
 * qu'`ajax.js` n'émet que pour un contexte neuf : la classe doit tomber quand même, à la fin de la réponse. Un panneau
 * qui se ferme emporte la sienne dès le début de sa sortie, sans attendre d'être retiré de la page.
 */
class BatchBodyTest extends \Test {

	use ScreenNodeFixture;

	public function testAjaxResponseClosesTheBody() {

		$this->assertEquals(['before' => TRUE, 'after' => FALSE], $this->runEvent('ajaxAfterFetch'), 'la réponse qui a retiré la barre retire batch-open');

	}

	public function testWakeupStillClosesTheBody() {

		$this->assertEquals(['before' => TRUE, 'after' => FALSE], $this->runEvent('navigation.wakeup'), 'une navigation retire toujours batch-open');

	}

	public function testAClosingPanelReleasesTheBody() {

		$this->assertEquals([TRUE, FALSE], $this->playPanels('close("first");'), 'le panneau qui se ferme retire batch-open');
		$this->assertEquals([TRUE, TRUE], $this->playPanels('get("#second").qs(".batch-group-wrapper").classList.remove("hide"); close("first");'), 'la barre d\'un autre panneau, resté ouvert, garde batch-open');
		$this->assertEquals([TRUE, TRUE], $this->playPanels('close("second");'), 'fermer un panneau sans barre laisse celle de l\'autre');

	}

	/** Deux panneaux, la barre du premier affichée et celle du second cachée. Rend `batch-open` avant et après le geste. */
	private function playPanels(string $gesture): ?array {

		$panel = fn(string $id, string $hide) => '<div id="'.$id.'" class="panel open"><div class="batch-group-wrapper'.$hide.'"></div></div>';

		return $this->playScreen(
			['framework/util/static/js/batch.js'],
			['panels' => $panel('first', '').$panel('second', ' hide')],
			[],
			'
				const isOpen = () => document.body.classList.contains("batch-open");
				const close = id => {
					get(`#${id}`).classList.add("closing");
					get(`#${id}`).dispatchEvent(new CustomEvent("panelClose"));
				};

				open(screens.panels);
				run(document.body, "Batch.updateBody()");
				const before = isOpen();
				'.$gesture.'
				return [before, isOpen()];
			'
		);

	}

	/**
	 * Charge `batch.js` sous node, ouvre une barre, la retire du document comme le ferait le contenu rechargé,
	 * puis émet `$event`. Rend l'état de `batch-open` avant et après. Le script part par l'entrée standard,
	 * la commande ne se compose que de littéraux (`ShellCommandSentinel`).
	 */
	private function runEvent(string $event): array {

		$script = '
			const vm = require("vm");
			const source = require("fs").readFileSync('.json_encode(__DIR__.'/../static/js/batch.js').', "utf8");

			const listeners = {};
			const classes = new Set();
			let bar = {};

			const context = vm.createContext({
				document: {
					addEventListener: (name, callback) => { (listeners[name] ??= []).push(callback); },
					body: {classList: {toggle: (name, on) => { on ? classes.add(name) : classes.delete(name); }, contains: (name) => classes.has(name)}}
				},
				qs: (selector) => selector.startsWith(".batch-group-wrapper") ? bar : null,
				qsa: () => []
			});

			vm.runInContext(source + ";globalThis.Batch = Batch;", context);

			context.Batch.updateBody();
			const before = classes.has("batch-open");

			bar = null;
			(listeners['.json_encode($event).'] ?? []).forEach(callback => callback({detail: {}}));

			process.stdout.write(JSON.stringify({before: before, after: classes.has("batch-open")}));
		';

		return $this->evalNode($script) ?? [];

	}

}
?>
