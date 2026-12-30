<?php
namespace selling;

/**
 * Une sélection de factures qui n'acceptent pas toutes le même geste : la barre annonce « 2 / 5 », et le geste ne part que
 * pour les deux. Une facture de trop dans l'envoi le fait refuser en entier par la route, qui valide chacune. Un geste
 * attend la réponse du précédent : une facture ne s'annule pas depuis la barre pendant que son envoi est en route.
 *
 * La barre est celle que rend `InvoiceUi::getBatch()`. Sa sélection et le clic passent par les vrais scripts sous node,
 * jusqu'à `fetch()`, qui relève la requête et y répond ou non. Les gestes qu'annonce la case de chaque facture sont écrits ici : leur
 * calcul (`InvoiceUi::getListBatch()`) n'est pas joué, ni la confirmation du clic.
 *
 * Lancement : dev/test package=selling file=InvoiceBatchMixed
 */
class InvoiceBatchMixedTest extends \Test {

	const SEND = '/selling/invoice:doSendInvoicingCollection';
	const CONFIRM = '/selling/invoice:doUpdateConfirmedCollection';
	const CANCEL = '/selling/invoice:doUpdateCanceledCollection';
	const DELETE = '/selling/invoice:doDeleteCollection';

	/** Par facture, les gestes que sa case annonce. Chacun des trois gestes a sa propre liste de factures. */
	const SELECTION = [
		'101' => 'accept-confirmed',
		'102' => 'accept-canceled accept-send-ubl',
		'103' => 'accept-canceled',
		'104' => 'accept-confirmed',
		'105' => '',
	];

	public function testOnlyTheInvoicesThatCanBeSentAreSent(): void {
		$this->assertPosted(self::SEND, ['102']);
	}

	public function testOnlyTheDraftsAreConfirmed(): void {
		$this->assertPosted(self::CONFIRM, ['101', '104']);
	}

	public function testOnlyTheInvoicesThatCanBeCanceledAreCanceled(): void {
		$this->assertPosted(self::CANCEL, ['102', '103']);
	}

	/** « Supprimer » ne se montre que si toutes les factures cochées l'acceptent, et part pour chacune. */
	public function testAllTheInvoicesAreDeleted(): void {

		$result = $this->click([self::DELETE], ['101' => 'accept-delete accept-confirmed', '104' => 'accept-delete accept-confirmed']);

		$this->assertEquals([['method' => 'POST', 'url' => self::DELETE, 'ids' => ['101', '104']]], $this->sort($result['fetched'] ?? []), 'toutes les factures cochées, une fois chacune');

	}

	public function testNothingIsCanceledWhileTheInvoicesAreSent(): void {

		$result = $this->click([self::SEND, self::CANCEL], self::SELECTION, answered: FALSE);

		$this->assertEquals(['sent', 'LOCK_FAILED'], $result['clicks'] ?? NULL, '« Annuler » est refusé tant que l\'envoi attend sa réponse');
		$this->assertEquals([self::SEND], array_column($result['fetched'] ?? [], 'url'), 'seul l\'envoi est parti');

	}

	/** La sélection du premier geste ne reste ni dans celle du suivant, ni écartée du formulaire. */
	public function testEachGestureInTurnPostsItsOwnInvoices(): void {

		$result = $this->click([self::SEND, self::CONFIRM, self::CANCEL], self::SELECTION);

		$this->assertEquals([
			['method' => 'POST', 'url' => self::SEND, 'ids' => ['102']],
			['method' => 'POST', 'url' => self::CONFIRM, 'ids' => ['101', '104']],
			['method' => 'POST', 'url' => self::CANCEL, 'ids' => ['102', '103']],
		], $this->sort($result['fetched'] ?? []), 'chaque geste part, la réponse du précédent arrivée, avec ses seules factures');
		$this->assertEquals(0, $result['disabled'] ?? NULL, 'aucune case de la barre ne reste désactivée');

	}

	private function assertPosted(string $url, array $ids): void {

		$result = $this->click([$url], self::SELECTION);

		$this->assertEquals([count($ids).' / '.count(self::SELECTION)], $result['counts'] ?? NULL, 'témoin : le geste annonce les factures qui l\'acceptent');
		$this->assertEquals([['method' => 'POST', 'url' => $url, 'ids' => $ids]], $this->sort($result['fetched'] ?? []), 'un seul envoi, avec ces seules factures');

	}

	/** L'ordre des factures dans l'envoi n'est promis nulle part. Un doublon, lui, se voit encore. */
	private function sort(array $fetched): array {

		foreach($fetched as &$request) {
			sort($request['ids']);
		}

		return $fetched;

	}

	/**
	 * Coche `$selection`, puis clique l'un après l'autre les liens de la barre qui mènent à `$urls`. Rend le compteur de chaque
	 * lien, ce qu'est devenu chaque clic, les requêtes parties et le nombre de cases restées désactivées. Sans `$answered`,
	 * aucune requête ne reçoit de réponse. NULL quand la barre ou un script ne se lit pas.
	 */
	private function click(array $urls, array $selection, bool $answered = TRUE): ?array {

		$bar = \Dom\HTMLDocument::createFromString(new InvoiceUi()->getBatch(new \Collection()), LIBXML_NOERROR);

		$nodes = [];
		$links = [];
		$counters = [];

		foreach($bar->querySelectorAll('[data-batch-test]') as $position => $node) {

			$attributes = [];

			foreach($node->attributes as $attribute) {
				$attributes[$attribute->name] = $attribute->value;
			}

			$nodes[] = $attributes;

			foreach($urls as $key => $url) {

				if(in_array($url, $attributes, TRUE)) {
					$links[$key] = $position;
				}

			}

			// Le compteur d'un geste est dans son lien, que « Supprimer » n'a pas
			if($node->matches('a .batch-item-count')) {
				$counters[array_search($node->closest('a')->getAttribute('data-batch-test'), array_column($nodes, 'data-batch-test'), TRUE)] = $position;
			}

		}

		ksort($links);

		if($this->assertEquals(count($urls), count($links), 'la barre porte chaque geste : '.implode(', ', $urls)) === FALSE) {
			return NULL;
		}

		$counters = array_values(array_intersect_key($counters, array_flip($links)));

		$lime = $this->getLimeSource();

		if($lime === NULL) {
			return NULL;
		}

		return $this->evalNode('
			const vm = require("vm");
			const read = file => require("fs").readFileSync(file, "utf8");

			const listeners = {};
			const fetched = [];
			const answered = '.json_encode($answered).';

			const context = vm.createContext({
				Element: class {},
				HTMLFormElement: class {},
				CustomEvent: class {
					constructor(type) {
						this.type = type;
					}
				},
				FormData: FormData,
				Headers: Headers,
				URL: URL,
				URLSearchParams: URLSearchParams,
				window: {addEventListener: () => {}, location: {origin: "https://otf.test", href: "https://otf.test/"}},
				document: {
					addEventListener: () => {},
					dispatchEvent: () => {},
					delegateEventListener: (type, selector, listener) => { listeners[type +" "+ selector] = listener; }
				},
				location: {href: "https://otf.test/"},
				setTimeout: () => 0,
				clearTimeout: () => {},
				Lime: {Escape: {closers: []}, Alert: {hideErrors: () => {}, hideStaticErrors: () => {}}},
				fetch: (url, {method, body}) => {
					fetched.push({method: method.toUpperCase(), url: url.replace("https://otf.test", ""), ids: body.getAll("ids[]")});
					return answered ? Promise.resolve(new Response(`{"__instructions": []}`, {status: 200})) : new Promise(() => {});
				}
			});

			vm.runInContext('.json_encode($lime).' + read('.json_encode(LIME_DIRECTORY.'/framework/util/static/js/ajax.js').') + read('.json_encode(LIME_DIRECTORY.'/framework/util/static/js/form.js').') + read('.json_encode(LIME_DIRECTORY.'/framework/util/static/js/batch.js').') + ";globalThis.Ajax = Ajax; globalThis.Batch = Batch;", context);

			const toName = key => "data-"+ key.replace(/[A-Z]/g, letter => "-"+ letter.toLowerCase());

			class Node extends context.Element {

				innerHTML = "";
				classList = {add: () => {}, remove: () => {}};

				constructor(values) {
					super();
					this.values = values;
					this.attributes = {length: Object.keys(values).length, item: position => ({name: Object.keys(values)[position], value: Object.values(values)[position]})};
					this.dataset = new Proxy({}, {
						get: (target, key) => values[toName(key)],
						set: (target, key, value) => { values[toName(key)] = value; return true; }
					});
				}

				getAttribute(name) {
					return this.values[name] ?? null;
				}

				hasAttribute(name) {
					return name in this.values;
				}

				setAttribute(name, value) {
					this.values[name] = String(value);
				}

				closest() {
					return null;
				}

				firstParent() {
					return form;
				}

				qsa() {
					return [];
				}

				dispatchEvent() {}

			}

			// La barre lit son contenu en HTML et ses cases en nœuds
			const batchIds = new Node({});
			let inputs = [];

			Object.defineProperty(batchIds, "innerHTML", {
				set: html => { inputs = parse(html); }
			});

			const parse = html => [...html.matchAll(/name="([^"]+)" value="([^"]*)"/g)].map(([, name, value]) => ({name: name, value: value, disabled: false}));

			// Le formulaire de la barre part avec les cases que la sélection y recopie et les champs que le clic y ajoute
			const form = new Node({method: "post"});

			let fields = [];

			form.qsa = selector => {
				if(selector === "[data-form-zombie]") {
					fields = [];
				}
				return [];
			};
			form.querySelectorAll = selector => (selector === ".batch-ids input:enabled") ? inputs.filter(input => input.disabled === false) : [];
			form.insertAdjacentHTML = (position, html) => { fields = [...parse(html), ...fields]; };

			// Comme `FormData`, un champ désactivé ne part pas
			form.form = () => new URLSearchParams([...fields, ...inputs].filter(input => input.disabled === false).map(({name, value}) => [name, value]));
			form.dispatchEvent = () => listeners["submit form[data-ajax-form]"].call(form, {target: form, preventDefault: () => {}, stopImmediatePropagation: () => {}});

			const nodes = '.json_encode($nodes).'.map(values => new Node(values));

			context.qs = () => new Node({});
			context.qsa = (selector, each) => {
				const found = selector === "[data-batch-test]" ? nodes : (selector === "#batch-invoice .batch-ids" ? [batchIds] : []);
				found.forEach(node => each?.(node));
				return found;
			};

			const boxes = '.json_encode(array_map(fn(int|string $id, string $batch) => ['value' => (string)$id, 'batch' => $batch], array_keys($selection), $selection)).';

			// `selection.filter()` est celui de lime.js, qui prend un sélecteur
			const selection = Object.assign([...boxes], {
				filter: selector => boxes.filter(box => box.batch.split(" ").includes(selector.match(/^\[data-batch~="(.+)"\]$/)[1]))
			});

			context.Batch.updateMenu("group", "#batch-invoice", selection, null);

			const settle = () => new Promise(resolve => setImmediate(resolve));

			(async () => {

				const clicks = [];

				for(const link of '.json_encode(array_values($links)).'.map(position => nodes[position])) {

					const gesture = link.hasAttribute("data-ajax") ? "data-ajax" : "data-ajax-submit";

					try {
						listeners["click ["+ gesture +"]"].call(link, {target: link, preventDefault: () => {}, stopImmediatePropagation: () => {}});
						clicks.push("sent");
					} catch(error) {
						clicks.push(error.message ?? error);
					}

					// La réponse se lit et s\'affiche en plusieurs temps
					for(let turn = 0; turn < 20; turn++) {
						await settle();
					}

				}

				process.stdout.write(JSON.stringify({
					counts: '.json_encode($counters).'.map(position => nodes[position].innerHTML),
					clicks: clicks,
					fetched: fetched,
					disabled: inputs.filter(input => input.disabled).length
				}));

			})();
		');

	}

	/** Les fonctions de `lime.js` que le clic et la sélection emploient. NULL quand il en manque une. */
	private function getLimeSource(): ?string {

		$source = file_get_contents(LIME_DIRECTORY.'/framework/util/static/js/lime.js');
		$functions = '';

		foreach([
			"\nfunction isUnderEditable(" => "\n}\n",
			"\nfunction startWaiter(" => "\n}\n",
			"\nString.prototype.encode = function() {" => "\n}\n",
			"\nString.prototype.attr = function(value) {" => "\n}\n",
			"\nElement.prototype.post = function(formData) {" => "\n};\n",
		] as $head => $tail) {

			$start = strpos($source, $head);
			$end = ($start === FALSE) ? FALSE : strpos($source, $tail, $start);

			if($this->assertDecorPresent($end !== FALSE, 'lime.js porte '.trim($head, "\n ({")) === FALSE) {
				return NULL;
			}

			$functions .= substr($source, $start, $end - $start + strlen($tail)).";\n";

		}

		return $functions;

	}

}
?>
