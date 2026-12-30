<?php
namespace util;

/**
 * Une sélection part au serveur par les cases que `Batch.updateMenu()` recopie dans la barre. La valeur d'une case peut
 * porter un texte saisi, comme le nom d'un article sans fiche produit (`PreaccountingUi`) : elle arrive telle quelle au
 * serveur, et aucun de ses caractères ne sort de l'attribut.
 */
class BatchIdsTest extends \Test {

	public function testTheValuesOfTheBoxesReachTheForm(): void {

		$values = ['12', '"><img src=x onerror="alert(1)">', 'L\'été & <b>Cie</b>'];

		$bar = $this->fill($values);

		if($this->assertTrue($bar !== NULL, 'la barre est remplie') === FALSE) {
			return;
		}

		$inputs = iterator_to_array($bar->querySelectorAll('input[type="checkbox"][name="ids[]"][checked]'));

		$this->assertEquals($values, array_map(fn(\Dom\Element $input) => $input->getAttribute('value'), $inputs), 'chaque case cochée part avec sa valeur');
		$this->assertEquals(3, $bar->querySelectorAll('*')->length, 'la barre ne porte que les trois cases');

	}

	/**
	 * Charge `batch.js` et `String.encode()` de `lime.js` sous node, y coche des cases aux valeurs `$values` et rend la
	 * barre remplie, relue par un analyseur HTML. NULL quand un script ne se lit pas.
	 */
	private function fill(array $values): ?\Dom\Element {

		$source = file_get_contents(LIME_DIRECTORY.'/framework/util/static/js/lime.js');

		$head = "\nString.prototype.encode = function() {";
		$tail = "\n}\n";

		$start = strpos($source, $head);
		$end = ($start === FALSE) ? FALSE : strpos($source, $tail, $start);

		if($this->assertDecorPresent($end !== FALSE, 'lime.js porte String.encode()') === FALSE) {
			return NULL;
		}

		$result = $this->evalNode('
			const vm = require("vm");

			const ids = {innerHTML: ""};

			const context = vm.createContext({
				document: {addEventListener: () => {}},
				qs: () => null,
				qsa: (selector, each) => {
					const nodes = selector === "#batch .batch-ids" ? [ids] : [];
					nodes.forEach(node => each?.(node));
					return nodes;
				}
			});

			vm.runInContext('.json_encode(substr($source, $start, $end - $start + strlen($tail)).file_get_contents(LIME_DIRECTORY.'/framework/util/static/js/batch.js').';globalThis.Batch = Batch;').', context);

			context.Batch.updateMenu("one", "#batch", '.json_encode(array_map(fn(string $value) => ['value' => $value], $values)).', null);

			process.stdout.write(JSON.stringify({html: ids.innerHTML}));
		');

		if($result === NULL) {
			return NULL;
		}

		return \Dom\HTMLDocument::createFromString('<div id="bar">'.$result['html'].'</div>', LIBXML_NOERROR)->querySelector('#bar');

	}

}
?>
