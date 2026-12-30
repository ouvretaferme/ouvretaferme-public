<?php
namespace pass;

/**
 * La recherche d'un client dans la page d'une date et dans son « Reste dû » (`PassSearch.filter()`), jouée sous node depuis
 * `pass.js` :
 *
 * - elle garde les lignes du nom cherché, sans accent ni casse, et le titre compte celles qui restent ;
 * - le message sans résultat ne parait que si aucune ne reste, et la liste se cache alors avec sa tête ;
 * - le lien d'une ligne porte le nom cherché, et le perd une fois le champ vidé.
 *
 * Le navigateur est doublé : un élément ne porte que ses classes, ses données et son adresse, et la page rend ceux qu'on lui
 * donne par le sélecteur que le script demande. Ce que l'onglet « Abonnés » cherche se lit au serveur, dans `ConsoleCriteria`.
 *
 * Lancement : dev/test package=pass file=ConsoleSearch
 */
class ConsoleSearchTest extends \Test {

	const MODULE = LIME_DIRECTORY.'/commercialisation/pass/static/js/pass.js';

	/** Rose et Luc ont une livraison à la date. */
	public function testFilter(): void {

		$customers = ['Rose Vidal', 'Luc Morel'];

		foreach([
			'sans recherche' => ['', ['lignes' => $customers, 'compte' => '2', 'message' => FALSE, 'liste' => TRUE]],
			'un client trouvé' => ['VIDAL', ['lignes' => ['Rose Vidal'], 'compte' => '1', 'message' => FALSE, 'liste' => TRUE]],
			'tous trouvés' => ['l', ['lignes' => $customers, 'compte' => '2', 'message' => FALSE, 'liste' => TRUE]],
			'aucun trouvé' => ['garnier', ['lignes' => [], 'compte' => '0', 'message' => TRUE, 'liste' => FALSE]],
		] as $case => [$search, $expected]) {
			$this->assertEquals($expected, array_diff_key($this->filter($customers, [$search])[0], ['adresse' => NULL]), $case);
		}

	}

	/** Un nom que personne ne porte, puis celui de Rose, puis le champ vidé. */
	public function testFollows(): void {

		$states = $this->filter(['Rose Vidal'], ['garnier', 'vidal', '']);

		$this->assertEquals(['/abonnement/5?origin=console&search=garnier', '/abonnement/5?origin=console&search=vidal', '/abonnement/5?origin=console'], array_column($states, 'adresse'), 'l\'adresse suit le nom, puis le perd');
		$this->assertEquals([FALSE, TRUE, TRUE], array_column($states, 'liste'), 'et la liste revient avec ses lignes');

	}

	/**
	 * Les états de la page après chacune des saisies `$searches`, l'une après l'autre, sur une ligne par nom : les noms encore
	 * montrés, ce que le titre compte, si le message sans résultat et la liste paraissent, et l'adresse d'une ligne.
	 */
	private function filter(array $names, array $searches): array {

		return \selling\MarketCalculationLib::evaluateByNode('
			const input = JSON.parse(readFileSync(0, "utf8"));

			const getNode = (properties = {}) => {
				const classes = new Set();
				return {
					...properties,
					classList: {
						contains: name => classes.has(name),
						toggle: (name, force) => force ? classes.add(name) : classes.delete(name)
					}
				};
			};

			const isShown = node => node.classList.contains("hide") === false;

			const rows = input.names.map(name => getNode({dataset: {name: name}}));
			const counter = getNode({dataset: {total: String(rows.length)}, textContent: ""});
			const list = getNode();
			const message = getNode();
			const link = getNode({href: "/abonnement/5?origin=console"});

			const nodes = {
				"[data-name]": rows,
				".pass-search-count": [counter],
				".pass-delivery-list, .pass-search-section": [list],
				".pass-search-empty": [message],
				"a[href*=\"origin=\"]": [link]
			};

			const scope = {
				qs: selector => nodes[selector][0],
				qsa: (selector, each = () => {}) => {
					const found = nodes[selector] ?? [];
					found.forEach(each);
					return found;
				}
			};

			emit(input.searches.map(search => {

				PassSearch.filter({value: search, closest: () => scope});

				return {
					lignes: rows.filter(isShown).map(row => row.dataset.name),
					compte: String(counter.textContent),
					message: isShown(message),
					liste: isShown(list),
					adresse: link.href
				};

			}));
		', json_encode(['names' => $names, 'searches' => $searches], JSON_THROW_ON_ERROR), module: self::MODULE, class: 'PassSearch', setup: '
			context.document = {delegateEventListener() {}};
			vm.runInContext(`
				String.prototype.toFqn = function() { return this.toLowerCase().replaceAll(" ", "-"); };
				String.prototype.removeArgument = function(name) { return this.replace(new RegExp("&" + name + "=[^&]*"), ""); };
				String.prototype.setArgument = function(name, value) { return this.removeArgument(name) + "&" + name + "=" + value; };
			`, context);
		');

	}

}
?>
