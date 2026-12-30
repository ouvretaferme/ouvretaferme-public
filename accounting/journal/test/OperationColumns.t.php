<?php
namespace journal;

/**
 * La grille de saisie d'écritures, une colonne par écriture, quand la réponse du serveur arrive après d'autres gestes :
 * une date en cours de frappe reste, un champ touché par l'utilisateur n'est pas repris, une colonne n'arrive qu'une fois
 * et le numéro du compte choisi se remplit même quand sa colonne a été quittée.
 */
class OperationColumnsTest extends \Test {

	/**
	 * Un champ date incomplet a une valeur vide : toute affectation, même d'une valeur vide, efface ce qui est tapé.
	 */
	public function testDateBeingTyped() {

		$result = $this->runBrowser('
			const general = grid({common: true});
			column(0);
			const date = general.qs("[name=\"commonDate\"]");
			date.typeIncomplete();
			Operation.spreadCommon(true);
			const empty = date.writes;

			qs("[name=\"date[0]\"]").value = "2026-03-10";
			Operation.spreadCommon(true);

			emit({empty, filled: date.writes, badInput: date.validity.badInput});
		');

		$this->assertEquals(['empty' => 0, 'filled' => 0, 'badInput' => TRUE], $result, 'la date en cours de frappe n\'est jamais affectée, que l\'écriture #1 porte une date ou non');

	}

	public function testDateEmpty() {

		$result = $this->runBrowser('
			const general = grid({common: true});
			column(0);
			const date = general.qs("[name=\"commonDate\"]");
			Operation.spreadCommon(true);
			const writes = date.writes;

			qs("[name=\"date[0]\"]").value = "2026-03-10";
			qs("[name=\"document[0]\"]").value = "F12";
			Operation.spreadCommon(true);

			emit({writes, date: date.value, document: general.qs("[name=\"commonDocument\"]").value});
		');

		$this->assertEquals(['writes' => 0, 'date' => '2026-03-10', 'document' => 'F12'], $result, 'un champ commun vide reprend l\'écriture #1 dès qu\'elle porte une valeur');

	}

	/**
	 * Une colonne ajoutée se remplit d'après l'écriture #1, sans toucher aux colonnes déjà là : la deuxième porte sa date
	 * d'origine, que rien ne distingue d'une date laissée telle quelle.
	 */
	public function testOnlyNewColumnIsFilled() {

		$result = $this->runBrowser('
			grid();
			column(0, {date: "2026-03-10", description: "Virement"});
			column(1, {date: "2026-03-10", description: "Virement"});
			qs("[name=\"date[0]\"]").value = "2026-03-12";
			qs("[name=\"description[0]\"]").value = "Loyer";

			answer("bank", "addAllocate", 2, {date: "2026-03-10", description: "Virement"});

			emit({dates: values("date"), descriptions: values("description")});
		');

		$this->assertEquals(['2026-03-12', '2026-03-10', '2026-03-12'], $result['dates'] ?? NULL);
		$this->assertEquals(['Loyer', 'Virement', 'Loyer'], $result['descriptions'] ?? NULL);

	}

	public function testThirdPartyOnlyInNewColumn() {

		$result = $this->runBrowser('
			grid();
			column(0);
			column(1);
			AutocompleteField.apply(field("thirdParty[0]"), {value: "4", itemText: "Tiers A"});
			const followed = field("thirdParty[1]").value;

			// La croix rend le champ vide, par un geste
			AutocompleteField.apply(field("thirdParty[1]"), {value: "", itemText: ""});
			answer("journal", "addOperation", 2);

			emit({followed, names: [0, 1, 2].map(index => field("thirdParty["+ index +"]").value)});
		');

		$this->assertEquals('Tiers A', $result['followed'] ?? NULL, 'le tiers choisi sur l\'écriture #1 descend sur la suivante');
		$this->assertEquals(['Tiers A', '', 'Tiers A'], $result['names'] ?? NULL, 'le tiers vidé reste vide, la colonne neuve prend celui de l\'écriture #1');

	}

	/** Le tiers de l'écriture #1 vient du serveur, et la deuxième est restée sans tiers, sans qu'aucun geste ne l'ait touchée. */
	public function testThirdPartyLeftEmpty() {

		$result = $this->runBrowser('
			grid();
			column(0);
			column(1);
			field("thirdParty[0]").value = "Tiers A";
			qs("[name=\"thirdParty[0]\"]").value = "4";
			answer("bank", "addAllocate", 2);

			emit([0, 1, 2].map(index => field("thirdParty["+ index +"]").value));
		');

		$this->assertEquals(['Tiers A', '', 'Tiers A'], $result);

	}

	/** Sur un écran tactile, le numéro tapé dans la feuille plein écran cherche avec le tiers et la date de sa colonne. */
	public function testQueryFromFullscreen() {

		$result = $this->runBrowser('
			grid();
			column(0, {date: "2026-03-12"});
			qs("[name=\"thirdParty[0]\"]").setAttribute("value", "4");

			const number = field("accountNumber[0]");
			number.setAttribute("id", "f12");
			const placeholder = node("div", {id: "f12-placeholder"});
			const columnElement = number.parent;
			columnElement.children.splice(columnElement.children.indexOf(number), 1, placeholder);
			placeholder.parent = columnElement;
			const sheet = node("div", {id: "f12-wrapper"});
			body.append(sheet);
			sheet.append(number);

			const sent = new URLSearchParams();
			AutocompleteField.onBeforeQuery(number, {body: sent});

			emit([sent.get("thirdParty"), sent.get("breakdownDate")]);
		');

		$this->assertEquals(['4', '2026-03-12'], $result);

	}

	/** Un libellé tapé dans la feuille plein écran d'un écran tactile ne suit plus l'écriture #1, comme au clavier. */
	public function testTouchedInFullscreen() {

		$result = $this->runBrowser('
			grid();
			column(0, {description: "Loyer"});
			column(1, {description: "Loyer"});

			const description = qs("[name=\"description[1]\"]");
			description.setAttribute("data-autocomplete-field", "description[1]");
			description.setAttribute("id", "f20");
			const placeholder = node("div", {id: "f20-placeholder"});
			const columnElement = description.parent;
			columnElement.children.splice(columnElement.children.indexOf(description), 1, placeholder);
			placeholder.parent = columnElement;
			const sheet = node("div", {id: "f20-wrapper", class: "autocomplete-wrapper"});
			body.append(sheet);
			sheet.append(description);

			input(description, "");

			emit([description.getAttribute("data-descend-lock")]);
		');

		$this->assertEquals(['1'], $result);

	}

	/**
	 * Un champ touché ne suit plus l'écriture #1, même remis à sa valeur d'origine. Un champ rempli par le report, qu'aucun
	 * geste n'a touché, la suit encore.
	 */
	public function testTouchedFieldIsKept() {

		$result = $this->runBrowser('
			grid();
			column(0, {date: "2026-03-10"});
			column(1, {date: "2026-03-10"});
			column(2, {date: "2026-03-10"});

			input(qs("[name=\"date[1]\"]"), "2026-03-11");
			input(qs("[name=\"date[1]\"]"), "2026-03-10");
			input(qs("[name=\"date[0]\"]"), "2026-03-12");
			const first = values("date");
			input(qs("[name=\"date[0]\"]"), "2026-03-14");

			emit({first, second: values("date")});
		');

		$this->assertEquals(['2026-03-12', '2026-03-10', '2026-03-12'], $result['first'] ?? NULL);
		$this->assertEquals(['2026-03-14', '2026-03-10', '2026-03-14'], $result['second'] ?? NULL, 'le report suit l\'écriture #1 à chaque changement');

	}

	public function testChosenThirdPartyIsKept() {

		$result = $this->runBrowser('
			grid();
			column(0);
			column(1);
			column(2);

			AutocompleteField.apply(field("thirdParty[0]"), {value: "4", itemText: "Tiers A"});
			AutocompleteField.apply(field("thirdParty[1]"), {value: "4", itemText: "Tiers A"});
			AutocompleteField.apply(field("thirdParty[0]"), {value: "5", itemText: "Tiers B"});

			emit([0, 1, 2].map(index => field("thirdParty["+ index +"]").value));
		');

		$this->assertEquals(['Tiers B', 'Tiers A', 'Tiers B'], $result, 'le même tiers choisi à la main sur la deuxième écriture est un choix');

	}

	/** Une date en cours de frappe sur une autre écriture ne se remplace pas quand celle de l'écriture #1 change. */
	public function testColumnDateBeingTyped() {

		$result = $this->runBrowser('
			grid();
			column(0);
			column(1);
			const date = qs("[name=\"date[1]\"]");
			date.typeIncomplete();
			input(qs("[name=\"date[0]\"]"), "2026-03-12");
			emit({writes: date.writes, badInput: date.validity.badInput});
		');

		$this->assertEquals(['writes' => 0, 'badInput' => TRUE], $result);

	}

	/**
	 * Deux clics partis avant la première réponse demandent le même rang : la seconde réponse laisse la grille telle quelle.
	 */
	public function testSameRankTwice() {

		foreach([['journal', 'addOperation'], ['bank', 'addAllocate']] as [$package, $method]) {

			$result = $this->runBrowser('
				grid();
				column(0, {date: "2026-03-10"});
				answer("'.$package.'", "'.$method.'", 1);
				input(qs("[name=\"description[1]\"]"), "Saisi");
				const before = {filled: [...filled], tabs: tabs.html, next: add.getAttribute("post-index")};
				answer("'.$package.'", "'.$method.'", 2);
				const tabsThree = tabs.html;
				answer("'.$package.'", "'.$method.'", 1);

				emit({
					before,
					ranks: list.children.map(column => column.dataset.index),
					description: values("description"),
					filled,
					isTabsKept: tabs.html === tabsThree,
					next: add.getAttribute("post-index")
				});
			');

			$this->assertEquals(['filled' => [1], 'tabs' => 'tabs 2', 'next' => '2'], $result['before'] ?? NULL, $package.', la première réponse pose la colonne');
			$this->assertEquals(['0', '1', '2'], $result['ranks'] ?? NULL, $package.', une colonne par rang');
			$this->assertEquals(['', 'Saisi', ''], $result['description'] ?? NULL, $package.', la saisie reste');
			$this->assertEquals([1, 2], $result['filled'] ?? NULL, $package.', les montants de la colonne ne se recalculent pas');
			$this->assertTrue($result['isTabsKept'] ?? NULL, $package.', les onglets restent');
			$this->assertEquals('3', $result['next'] ?? NULL, $package.', le rang suivant reste');

		}

	}

	/** La colonne précédente a été retirée pendant l'attente : la réponse n'a plus de place. */
	public function testPreviousColumnRemoved() {

		$result = $this->runBrowser('
			grid();
			column(0);
			answer("journal", "addOperation", 2);
			emit({ranks: list.children.map(column => column.dataset.index), tabs: tabs.html});
		');

		$this->assertEquals(['ranks' => ['0'], 'tabs' => ''], $result);

	}

	/**
	 * Le compte choisi en colonne 2, puis la colonne quittée avant la réponse : son numéro se remplit, et le curseur reste où
	 * l'utilisateur est allé.
	 */
	public function testLabelOfLeftColumn() {

		$result = $this->runBrowser('
			grid();
			column(0);
			column(1);
			AutocompleteField.apply(field("accountNumber[1]"), {value: "626", itemText: "626 Frais"});
			AutocompleteField.apply(field("accountNumber[0]"), {value: "627", itemText: "627 Services"});
			const elsewhere = qs("[name=\"description[0]\"]");
			document.activeElement = elsewhere;

			queries.forEach(query => query.answer([{value: query.account +"00000", itemText: query.account +"00000"}]));

			emit({
				labels: values("accountLabel"),
				sent: queries.map(query => query.account),
				selected: labelsSelected,
				isFocusKept: document.activeElement === elsewhere,
				canceled
			});
		');

		$this->assertEquals(['62700000', '62600000'], $result['labels'] ?? NULL);
		$this->assertEquals(['626', '627'], $result['sent'] ?? NULL, 'une recherche par compte choisi');
		$this->assertEquals(['62600000', '62700000'], $result['selected'] ?? NULL, 'les champs qui suivent le numéro en sont prévenus');
		$this->assertTrue($result['isFocusKept'] ?? NULL);
		$this->assertEquals(0, $result['canceled'] ?? NULL, 'la recherche en cours dans l\'autre champ ne s\'annule pas');

	}

	/** Un numéro tapé pendant l'attente, un compte changé ou vidé et une colonne retirée ne reçoivent pas la réponse. */
	public function testLabelAnswerTooLate() {

		$result = $this->runBrowser('
			grid();
			[0, 1, 2, 3].forEach(index => column(index));
			[0, 1, 2, 3].forEach(index => AutocompleteField.apply(field("accountNumber["+ index +"]"), {value: "626", itemText: "626 Frais"}));

			qs("[name=\"accountLabel[0]\"]").value = "62610000";
			field("accountNumber[1]").setAttribute("value", "627");
			field("accountNumber[2]").setAttribute("value", "");
			list.children[3].remove();

			queries.forEach(query => query.answer([{value: "62600000", itemText: "62600000"}]));

			emit(values("accountLabel"));
		');

		$this->assertEquals(['62610000', '', ''], $result);

	}

	/** Plusieurs numéros possibles : la liste s'ouvre dans le champ qui a gardé le curseur, et nulle part ailleurs. */
	public function testLabelSeveral() {

		foreach([FALSE, TRUE] as $left) {

			$result = $this->runBrowser('
				grid();
				column(0);
				AutocompleteField.apply(field("accountNumber[0]"), {value: "401", itemText: "401 Fournisseurs"});
				if('.json_encode($left).') {
					document.activeElement = qs("[name=\"description[0]\"]");
				}
				queries.forEach(query => query.answer([{itemText: "40100000"}, {itemText: "40100001"}]));
				emit({label: values("accountLabel"), opened});
			');

			$this->assertEquals(['label' => [''], 'opened' => $left ? 0 : 1], $result);

		}

	}

	/** La fiche d'immobilisation déduit son numéro par la même recherche. */
	public function testLabelOfAsset() {

		$result = $this->runBrowser('
			const form = node("form", {});
			document.body.append(form);
			const wrapper = node("div", {"data-wrapper": "accountLabel"});
			const number = node("input", {"name": "accountNumber", "data-account-number": "asset-asset-create", value: "2154"});
			const label = node("input", {name: "accountLabel", "data-account-label": "asset-asset-create", "data-autocomplete-url": "/account/:queryLabel"});
			wrapper.append(label);
			form.append(number);
			form.append(wrapper);

			AutocompleteField.dispatch(number, "autocompleteSelect", {value: "2154", itemText: "2154 Matériel"});
			document.activeElement = number;
			queries.forEach(query => query.answer([{value: "21540000", itemText: "21540000"}]));

			emit({label: label.value, sent: queries.length, opened});
		', asset: TRUE);

		$this->assertEquals(['label' => '21540000', 'sent' => 1, 'opened' => 0], $result);

	}

	/**
	 * Les scripts de la saisie tournent dans un contexte de node, sur un document réduit aux champs qu'ils lisent. Une recherche
	 * du numéro de compte attend dans `queries` qu'on lui réponde. `input()` joue un geste de l'utilisateur, `answer()`
	 * l'arrivée d'une colonne. Le script part par l'entrée standard, la commande ne se compose que de littéraux
	 * (`ShellCommandSentinel`).
	 */
	private function runBrowser(string $scenario, bool $asset = FALSE): array {

		$files = [
			__DIR__.'/../../account/static/js/account.js',
			__DIR__.'/../static/js/operation.js',
			__DIR__.'/../static/js/instruction.js',
			__DIR__.'/../../bank/static/js/cashflow.js',
			__DIR__.'/../../bank/static/js/instruction.js',
		];

		if($asset) {
			$files[] = __DIR__.'/../../asset/static/js/asset.js';
		}

		$script = '
			const vm = require("vm");
			const fs = require("fs");

			// Un sélecteur simple : balise, identifiant, classes et attributs, sans espace
			const matchesOne = (element, selector) => {
				const negated = [];
				selector = selector.replace(/:not\(([^)]*)\)/g, (all, inner) => { negated.push(inner); return ""; });
				if(negated.some(inner => matchesOne(element, inner))) {
					return false;
				}
				const conditions = [];
				selector = selector.replace(/\[([\w-]+)(?:([~^]?=)"([^"]*)")?\]/g, (all, name, operator, value) => { conditions.push([name, operator, value]); return ""; });
				if(selector.includes(":checked")) {
					return false;
				}
				for(const [name, operator, value] of conditions) {
					const actual = element.getAttribute(name);
					if(
						actual === null ||
						(operator === "=" && actual !== value) ||
						(operator === "^=" && actual.startsWith(value) === false) ||
						(operator === "~=" && actual.split(" ").includes(value) === false)
					) {
						return false;
					}
				}
				return (selector.match(/[#.]?[\w-]+/g) ?? []).every(part => {
					if(part[0] === "#") {
						return element.getAttribute("id") === part.slice(1);
					}
					if(part[0] === ".") {
						return element.classList.contains(part.slice(1));
					}
					return element.tag === part;
				});
			};

			const matches = (element, selectors) => selectors.split(",").some(selector => {
				const parts = selector.trim().split(/\s+(?![^\[]*\])/).filter(part => part !== ">");
				if(matchesOne(element, parts.pop()) === false) {
					return false;
				}
				let parent = element.parent;
				while(parts.length > 0) {
					while(parent !== null && matchesOne(parent, parts[parts.length - 1]) === false) {
						parent = parent.parent;
					}
					if(parent === null) {
						return false;
					}
					parts.pop();
					parent = parent.parent;
				}
				return true;
			});

			const camel = name => name.slice(5).replace(/-(\w)/g, (all, letter) => letter.toUpperCase());
			const kebab = name => "data-"+ name.replace(/[A-Z]/g, letter => "-"+ letter.toLowerCase());

			class Node {

				constructor(tag, attributes) {
					this.tag = tag;
					this.attributes = {...attributes};
					this.children = [];
					this.parent = null;
					this.text = attributes.value ?? "";
					this.writes = 0;
					this.validity = {badInput: false};
					this.disabled = false;
					this.html = "";
					this.dataset = new Proxy(this, {
						get: (target, name) => target.attributes[kebab(name)],
						set: (target, name, value) => { target.attributes[kebab(name)] = String(value); return true; },
						deleteProperty: (target, name) => { delete target.attributes[kebab(name)]; return true; }
					});
					const classes = new Set((attributes.class ?? "").split(" "));
					this.classList = {contains: name => classes.has(name), add: name => classes.add(name), remove: name => classes.delete(name), toggle: () => {}};
				}

				get id() { return this.attributes.id ?? this.attributes.name ?? this.attributes["data-autocomplete-field"] ?? ""; }
				get value() { return this.validity.badInput ? "" : this.text; }
				set value(value) { this.writes++; this.validity.badInput = false; this.text = value; }
				get isConnected() { return this === body || (this.parent !== null && this.parent.isConnected); }

				// Comme dans Chrome, un champ date incomplet a une valeur vide, et une affectation efface ce qui est tapé
				typeIncomplete() { this.validity.badInput = true; }

				getAttribute(name) { return this.attributes[name] ?? null; }
				setAttribute(name, value) { this.attributes[name] = String(value); }
				removeAttribute(name) { delete this.attributes[name]; }
				hasAttribute(name) { return name in this.attributes; }
				append(child) { child.parent = this; this.children.push(child); }
				remove() { this.parent.children.splice(this.parent.children.indexOf(this), 1); this.parent = null; }
				renderInner(html) { this.html = html; }
				renderAdjacentHTML(where, column) { column.parent = this.parent; this.parent.children.splice(this.parent.children.indexOf(this) + 1, 0, column); }
				focus() { document.activeElement = this; }

				all() { return this.children.flatMap(child => [child, ...child.all()]); }

				qsa(selector, callback) {
					const found = this.all().filter(element => matches(element, selector));
					if(callback) {
						found.forEach(callback);
					}
					return found;
				}

				qs(selector, callback) {
					const found = this.qsa(selector)[0] ?? null;
					if(callback && found !== null) {
						callback(found);
					}
					return found;
				}

				firstParent(selector) {
					let parent = this.parent;
					while(parent !== null && matches(parent, selector) === false) {
						parent = parent.parent;
					}
					return parent;
				}

				closest(selector) { return matches(this, selector) ? this : this.firstParent(selector); }

				dispatchEvent(event) {
					event.target = this;
					listeners.filter(([type]) => type === event.type).forEach(([type, selector, listener]) => {
						for(let element = this; element !== null; element = element.parent) {
							if(matches(element, selector)) {
								event.delegateTarget = element;
								listener.call(element, event);
							}
						}
					});
				}

			}

			const listeners = [];
			const queries = [];
			const labelsSelected = [];
			const filled = [];
			let opened = 0;
			let canceled = 0;

			const node = (tag, attributes) => new Node(tag, attributes);
			const body = node("body", {});

			const document = {
				body,
				activeElement: body,
				delegateEventListener: (type, selector, listener) => listeners.push([type, selector, listener]),
				getElementById: id => body.all().find(element => element.getAttribute("id") === id) ?? null,
				addEventListener: () => {}
			};

			const qs = (selector, callback) => body.qs(selector, callback);
			const qsa = (selector, callback) => body.qsa(selector, callback);

			class Event { constructor(type, options = {}) { this.type = type; this.detail = options.detail; this.isTrusted = false; } }

			// Le choix d\'une ligne, comme le cadriciel le pose : la valeur dans un champ caché, le texte dans le champ, puis
			// `autocompleteSelect`
			const AutocompleteField = {
				chosen: {},
				isFullscreen: () => false,
				focus: element => element.focus(),
				query: () => { opened++; },
				onBeforeQuery(element, detail) { this.dispatch(element, "autocompleteBeforeQuery", detail); },
				dispatch(element, type, detail) { detail.input = element; element.dispatchEvent(new Event(type, {detail})); },
				empty: () => {},
				apply(element, value) {
					if(element !== document.activeElement && element.getAttribute("data-account-label") !== null) {
						canceled++;
					}
					element.value = value.itemText;
					const name = element.getAttribute("data-autocomplete-field");
					if(name !== null) {
						if(name.startsWith("accountNumber")) {
							element.setAttribute("value", value.value);
						} else {
							qs("[name=\""+ name +"\"]").value = value.value;
						}
					}
					this.dispatch(element, "autocompleteSelect", {...value});
				}
			};

			const Lime = {Instruction: class {
				static methods = {};
				constructor(name) { this.name = name; Lime.Instruction.methods[name] ??= {}; }
				register(method, callback) { Lime.Instruction.methods[this.name][method] = callback; return this; }
			}};

			const Ajax = {Query: class {
				trigger() { return this; }
				url(url) { this.address = url; return this; }
				method() { return this; }
				body(body) { this.sent = body; return this; }
				fetch() {
					return {then: callback => {
						if(this.address === "/account/:queryLabel") {
							queries.push({account: this.sent.get("accountNumber"), answer: results => callback({results})});
						}
					}};
				}
			}};

			const context = vm.createContext({
				document, qs, qsa, Lime, Ajax, AutocompleteField, Event, URLSearchParams,
				window: {addEventListener: () => {}},
				parseBool: value => value === "1",
				round: value => value,
				OperationAmount: {checkAmounts: () => {}, refreshBalance: () => {}, sumOthers: () => 0, fillLine: index => filled.push(index), fillRemainder: index => filled.push(index)}
			});

			const source = '.json_encode($files).'.map(file => fs.readFileSync(file, "utf8")).join("\n");
			const Operation = vm.runInContext(source +";Operation", context);

			// Ce que ces méthodes règlent ne se lit pas ici : onglets du téléphone, libellés des boutons, TVA, avertissements
			["refreshTabs", "updateSingularPluralText", "refreshCommonConfirm", "refreshAssetField", "togglePaymentRows", "updateType", "updateThirdParty", "checkAutocompleteStatus", "refreshSettlementFields", "refreshVatRuleWarning", "refreshBankAccountWarning", "refreshLoanWarning", "refreshVatRules"].forEach(method => Operation[method] = () => {});

			if('.json_encode($asset).') {
				const Asset = vm.runInContext("Asset", context);
				["setRecommendations", "checkEconomicDuration"].forEach(method => Asset[method] = () => {});
			}

			listeners.push(["autocompleteSelect", "[data-account-label]", event => labelsSelected.push(event.detail.itemText)]);

			let list, tabs, add;

			const grid = ({common = false} = {}) => {

				const form = node("form", {"data-has-vat": "0", "data-is-cash-receipts": "0", "data-cashflow": "0"});
				body.append(form);

				const general = node("div", {class: "operation-general", ...(common ? {"data-common": ""} : {})});
				general.append(node("div", {class: "operation-general-common"}));
				["Date", "Document", "ThirdParty"].forEach(name => general.append(node("div", {"data-wrapper": "common"+ name})));
				general.append(node("input", {name: "commonDate"}));
				general.append(node("input", {name: "commonDocument"}));
				general.append(node("input", {"data-common-third-party": ""}));
				general.append(node("select", {name: "journalCode"}));
				general.append(node("input", {type: "hidden", name: "type", value: "debit"}));
				const amount = node("span", {name: "cashflow-amount"});
				amount.innerHTML = "120";
				general.append(amount);
				form.append(general);

				const wrapper = node("div", {class: "operation-create-tabs"});
				tabs = node("div", {class: "tabs-item"});
				wrapper.append(tabs);
				list = node("div", {id: "operation-create-list", class: "operation-create-several-container"});
				wrapper.append(list);
				form.append(wrapper);

				add = node("a", {id: "add-operation", "post-index": "1"});
				form.append(add);

				return general;

			};

			const build = (index, {date = "", description = ""} = {}) => {

				const element = node("div", {class: "operation-create", "data-index": String(index)});
				const at = name => name +"["+ index +"]";
				const rank = {"data-index": String(index)};

				element.append(node("input", {name: at("date"), value: date, ...rank}));
				element.append(node("input", {name: at("document"), ...rank}));
				element.append(node("input", {name: at("description"), value: description, "data-description": "journal-operation-create", ...rank}));
				element.append(node("input", {name: at("thirdParty"), type: "hidden"}));
				element.append(node("input", {"data-autocomplete-field": at("thirdParty"), "data-third-party": "journal-operation-create", ...rank}));
				element.append(node("input", {name: at("accountNumber"), "data-autocomplete-field": at("accountNumber"), "data-account-number": "journal-operation-create", ...rank}));
				element.append(node("input", {name: at("accountLabel"), "data-account-label": "journal-operation-create", "data-autocomplete-url": "/account/:queryLabel", ...rank}));

				return element;

			};

			const column = (index, fields) => list.append(build(index, fields));
			const field = name => qs("[data-autocomplete-field=\""+ name +"\"]");
			const values = name => list.children.map(column => column.qs("[name^=\""+ name +"[\"]").value);

			const input = (element, value) => {
				element.value = value;
				["input", "change"].forEach(type => {
					const event = new Event(type);
					event.isTrusted = true;
					element.dispatchEvent(event);
				});
			};

			const answer = (name, method, index, fields) => Lime.Instruction.methods[name][method](index, build(index, fields), "tabs "+ (index + 1));

			const emit = value => process.stdout.write(JSON.stringify(value));

			'.$scenario.'
		';

		return $this->evalNode($script) ?? [];

	}

}
?>
