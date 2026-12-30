<?php
namespace util;

require_once __DIR__.'/AjaxNodeFixture.php';

/**
 * Un geste de la personne à qui le serveur répond 404 affiche le message que la page porte dans `data-ajax-missing` :
 * elle clique dans une page restée ouverte pendant qu'un autre supprimait ou modifiait l'élément. Avant, un lien, une
 * ligne et un formulaire de recherche ne montraient rien, et un enregistrement parlait d'une panne.
 *
 * Une panne garde son message ou son silence, une requête que la personne n'a pas demandée reste muette, et un panneau
 * que son propre geste vient de périmer se ferme sans message.
 */
class AjaxMissingTest extends \Test {

	use AjaxNodeFixture;

	const GESTURES = [
		'lien' => ['a[href]', '{}', 'null'],
		'ligne' => ['[data-get]', '{}', 'null'],
		'data-ajax en GET' => ['[data-ajax]', '{ajaxMethod: "get"}', 'null'],
		'data-ajax en POST' => ['[data-ajax]', '{}', 'null'],
		'formulaire en GET' => ['form[data-ajax-form]', '{}', '"get"'],
		'formulaire en POST' => ['form[data-ajax-form]', '{}', 'null'],
	];

	public function testMissingIsSaidOnEveryGesture(): void {

		foreach(self::GESTURES as $case => $gesture) {
			$this->assertEquals([1, ['introuvable']], $this->playGesture($gesture, 'begin(404)'), $case);
		}

	}

	public function testRightAndFailureKeepTheirMessage(): void {

		foreach(self::GESTURES as $case => $gesture) {

			$shown = str_contains($case, 'POST') ? ['panne'] : [];

			$this->assertEquals([1, $shown], $this->playGesture($gesture, 'begin(500)'), $case.', erreur du serveur');
			$this->assertEquals([1, $shown], $this->playGesture($gesture, 'begin(403)'), $case.', droit refusé');
			$this->assertEquals([1, $shown], $this->playGesture($gesture, 'cut()'), $case.', réseau coupé');

		}

	}

	/** Une recherche à la frappe, un recalcul ou un `onrender` : personne n'a cliqué. */
	public function testScriptStaysSilent(): void {

		$this->assertEquals([3, ['panne']], $this->play($this->getStart().'
			ask("total", 1);
			await wait(1);
			attempt(() => new Ajax.Navigation(form).url("/clients").fetch());
			attempt(() => new Ajax.Query(createNode()).url("/client/client:doUpdate").body({id: 1}).showFailure().fetch());
			requests.forEach(request => { request.begin(404); request.end("<html></html>"); });
			await wait(1);
			return [requests.length, shown];
		'), 'seul l\'enregistrement d\'un script parle, et d\'une panne');

	}

	public function testRefusedPanelClosesInstead(): void {

		$this->assertEquals([1, 0, []], $this->play($this->getStart().'
			let closed = 0;
			Lime.Panel.close = () => { closed++; };
			attempt(() => new Ajax.Query().closeOnRefusal(panel).showMissing().url("/client/client:update").fetch());
			requests[0].begin(404);
			requests[0].end("<html></html>");
			await wait(1);
			return [closed, left.length, shown];
		'), 'le panneau se ferme sans message');

	}

	private function playGesture(array $gesture, string $answer): array {

		[$selector, $dataset, $method] = $gesture;

		return $this->play($this->getStart().'
			const node = Object.assign(createNode(), {dataset: '.$dataset.', firstParent: () => null});
			node.setAttribute("data-get", "/clients");
			if('.$method.' !== null) {
				node.setAttribute("method", '.$method.');
			}
			press('.json_encode($selector).', node, null);
			await wait(1);
			requests[0].'.$answer.';
			requests[0].end("<html></html>");
			await wait(1);
			return [requests.length, shown];
		');

	}

	private function getStart(): string {

		return '
			Object.assign(body.dataset, {ajaxFailure: "panne", ajaxMissing: "introuvable"});
			Lime.Alert.showStaticError = message => shown.push(message);
		';

	}

}
?>
