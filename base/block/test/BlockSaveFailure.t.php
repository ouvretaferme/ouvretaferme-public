<?php
namespace block;

require_once __DIR__.'/../../../main/main/test/ScriptFailureFixture.php';

/**
 * Un bloc s'enregistre dès qu'on le quitte, sans bouton (`BlockEditor.save()`). Quand la réponse n'arrive pas, la leçon
 * supprimée ou le réseau coupé, l'auteur lit que son texte n'est peut-être pas enregistré, et le bloc reste ouvert sur ce
 * qu'il a écrit.
 *
 * Joué sur un bloc sans éditeur de texte, dont le brouillon et le curseur demandent un navigateur.
 *
 * Sans base. Lancement : dev/test package=block file=BlockSaveFailure
 */
class BlockSaveFailureTest extends \Test {

	use \main\ScriptFailureFixture;

	public function testUnsavedBlockIsSaid(): void {

		$screen = '
			<div class="block-editor">
				<form class="block-form" data-ajax-form="/block/block:doUpdate"><input type="text" name="caption"></form>
			</div>
		';

		$this->assertEquals(
			[
				['/block/block:doUpdate', '/block/block:doUpdate'],
				[['La panne.'], ['La panne.', 'La panne.']],
				'Les semis de mars',
				'1',
			],
			$this->playFailure(['base/block/static/js/block.js'], $screen, '
				// Le brouillon d\'un éditeur de texte, que ce bloc n\'a pas.
				context.EditorField = {holdDraft: () => {}, releaseDraft: () => {}};

				const form = get("form");
				const field = get(`[name="caption"]`);
				const said = [];

				// Le bloc ouvert se cherche par un sélecteur que le banc ne lit pas.
				context.formOpen = form;
				run(form, "BlockEditor.getForm = () => formOpen");

				type(field, "Les semis de mars");
				form.dataset.blockDirty = "1";

				run(form, "BlockEditor.save()");
				await breakDown(0);
				said.push([...shown]);

				run(form, "BlockEditor.save()");
				await cut(1);
				said.push([...shown]);

				return [requests.map(({url}) => url), said, field.value, form.dataset.blockDirty];
			'),
			'la leçon supprimée, puis le réseau coupé'
		);

	}

}
?>
