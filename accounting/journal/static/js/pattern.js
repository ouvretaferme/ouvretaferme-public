class JournalPattern {

	static MODE_FULL = 'full';
	static MODE_PERCENTAGE = 'percentage';
	static MODE_REMAINING = 'remaining';
	static MODE_VAT_COMPLEMENT = 'vat-complement';
	static MODE_FIXED_AMOUNT = 'fixed-amount';

	static VAT_RULES_WITH_ACCOUNT = ['vat-std-collected', 'vat-std-deductible', 'vat-auto-liquidation'];

	static deleteLine(target) {

		const line = target.firstParent('div.pattern-line');

		qs('.pattern-line-tabs .tab-item[data-tab="' + line.dataset.index + '"]', node => node.remove());
		line.remove();

		JournalPattern.refreshLines();

	}

	// Les onglets ne paraissent qu'au téléphone (pattern.css). La sélection se repose à chaque appel, une
	// ligne pouvant avoir été ajoutée, ou son onglet retiré. Une ligne refusée l'est souvent dans un onglet
	// que l'écran ne montre pas : son onglet le signale tant que sa colonne garde l'erreur.
	static refreshTabs() {

		const tabs = qs('.pattern-line-tabs > .tabs-page-head > .tabs-item');

		tabs.qsa('.tab-item', tab => {
			const line = qs('#pattern-line-list div.pattern-line[data-index="' + tab.dataset.tab + '"]');
			tab.classList.toggle('operation-create-tab-failed', line.qs('.form-error-wrapper') !== null);
		});

		// Une trame qui vient d'être créée n'a encore aucune écriture, donc aucun onglet
		const selected = tabs.qs('.tab-item.selected') ?? tabs.qs('.tab-item:last-child');

		if(selected !== null) {
			Lime.Tab.select(selected, false);
		}

	}

	// Après un envoi refusé, le premier onglet refusé s'ouvre, sauf si l'onglet affiché l'est déjà
	static selectTabFailed() {

		JournalPattern.refreshTabs();

		const tabs = qs('.pattern-line-tabs > .tabs-page-head > .tabs-item');

		if(tabs.qs('.tab-item.selected.operation-create-tab-failed') === null && tabs.qs('.operation-create-tab-failed') !== null) {
			Lime.Tab.select(tabs.qs('.operation-create-tab-failed'), false);
		}

	}

	static refreshLines() {

		const list = qs('#pattern-line-list');

		if(list === null) {
			return;
		}

		const lines = Array.from(list.qsa('div.pattern-line'));

		list.setAttribute('data-columns', lines.length);

		list.setAttribute('style', '--columns-number:' + Math.max(lines.length, 1));

		qs('#pattern-lines', node => node.setAttribute('data-columns', lines.length));

		qs('#pattern-add-line', node => node.setAttribute('post-index', lines.length));

		JournalPattern.refreshParameterRows();

		lines.forEach((line, index) => {

			JournalPattern.refreshAmountValue(line);
			JournalPattern.refreshVatFields(line);

			const remove = line.qs('[data-pattern-line-delete]');

			if(remove === null) {
				return;
			}

			if(lines.length > 1 && index === lines.length - 1) {
				remove.classList.remove('hide');
			} else {
				remove.classList.add('hide');
			}

		});

		JournalPattern.refreshTabs();

	}

	static suggestAmountMode(line) {

		const mode = line.qs('[name^="amountMode"]');

		if(mode === null) {
			return;
		}

		const others = Array.from(qsa('#pattern-line-list div.pattern-line')).filter(node => node !== line);

		if(others.length === 0) {
			return;
		}

		const modeOf = node => node.qs('[name^="amountMode"]').value;
		const shares = others
			.filter(node => modeOf(node) === JournalPattern.MODE_PERCENTAGE)
			.reduce((total, node) => total + (parseFloat(node.qs('[name^="amountValue"]').value) || 0), 0);

		const covered = others.some(node => [JournalPattern.MODE_FULL, JournalPattern.MODE_REMAINING].includes(modeOf(node))) || shares >= 100;

		if(covered === false) {
			mode.value = JournalPattern.MODE_REMAINING;
			return;
		}

		const partial = others.some(node => {

			const coefficient = node.qs('[name^="vatCoefficient"]');

			return (
				modeOf(node) !== JournalPattern.MODE_VAT_COMPLEMENT &&
				coefficient !== null &&
				coefficient.value !== '' &&
				parseFloat(coefficient.value) < 100
			);

		});
		const complements = others.filter(node => modeOf(node) === JournalPattern.MODE_VAT_COMPLEMENT).length;

		if(partial && complements === 0) {
			mode.value = JournalPattern.MODE_VAT_COMPLEMENT;
			return;
		}

		mode.value = JournalPattern.MODE_PERCENTAGE;

	}

	static refreshAmountValue(line) {

		const mode = line.qs('[name^="amountMode"]');

		if(mode === null) {
			return;
		}

		line.qsa('[data-wrapper^="amountValue"] input', (node) => node.disabled = (mode.value !== JournalPattern.MODE_PERCENTAGE));
		line.qsa('[data-wrapper^="amountFixed"] input', (node) => node.disabled = (mode.value !== JournalPattern.MODE_FIXED_AMOUNT));

	}

	static refreshVatFields(line) {

		const mode = line.qs('[name^="amountMode"]');

		if(mode === null) {
			return;
		}

		const complement = (mode.value === JournalPattern.MODE_VAT_COMPLEMENT);

		const rule = line.qs('[name^="vatRule"]');
		const ruleGivesAccount = (rule !== null && JournalPattern.VAT_RULES_WITH_ACCOUNT.includes(rule.value));

		// Le compte suffit quand le plan lui donne une classe de TVA ; sinon la règle peut la lui
		// donner, donc son champ reste ouvert pour qu'on puisse la choisir (PatternLine::acceptsVat).
		// « std » : un compte qui ne propose aucune règle n'ouvre la sienne que sous « Avec TVA ».
		const vat = line.getAttribute('data-vat');
		const ruleOpens = (ruleGivesAccount || (vat === 'std' && rule !== null && rule.value === 'vat-std'));
		const noVat = (vat !== '1' && ruleOpens === false);

		['vatRate', 'vatCoefficient'].forEach((property) => {

			const wrapper = line.qs('[data-wrapper^="' + property + '"]');

			if(wrapper === null) {
				return;
			}

			wrapper.qsa('input, select', (node) => node.disabled = (complement || noVat));

		});

		const wrapperRule = line.qs('[data-wrapper^="vatRule"]');

		if(wrapperRule !== null) {
			wrapperRule.qsa('input, select', (node) => node.disabled = complement);
		}

	}

	static refreshParameterRows() {

		const list = qs('#pattern-line-list');

		if(list === null) {
			return;
		}

		const modes = Array.from(list.qsa('[name^="amountMode"]')).map((node) => node.value);

		JournalPattern.toggleRow(list, 'data-part', modes.includes(JournalPattern.MODE_PERCENTAGE));
		JournalPattern.toggleRow(list, 'data-fixed', modes.includes(JournalPattern.MODE_FIXED_AMOUNT));

	}

	static toggleRow(list, attribute, used) {

		if(used) {
			list.setAttribute(attribute, '');
		} else {
			list.removeAttribute(attribute);
		}

	}

	// Au journal, la trame s'ajoute à la première écriture, dont elle reprend la date et le montant (patternCarry). Au livre,
	// elle la ventile, et la première ligne lui cède la place (patternReplace).
	static keepsFirst(input) {
		return (input.dataset.patternCarry !== undefined && input.dataset.patternReplace === undefined);
	}

	/**
	 * Les rangs des écritures dont la prochaine trame reprend le montant : celles qu'elle remplace, la première n'étant pas
	 * toujours en tête derrière une écriture ajoutée. Sans trame ni charge de justificatif, la première écriture.
	 */
	static getSources(input) {

		const columns = JournalPattern.keepsFirst(input) ? [] : Array.from(qsa('#operation-create-list .operation-create[data-pattern]'));

		return (columns.length > 0) ? columns.map(column => Number(column.dataset.index)) : [0];

	}

	static getTotal(property, sources) {

		return round(sources.reduce((total, index) => {
			const node = qs('#operation-create-list [name="'+ property +'['+ index +']"]');
			return total + ((node === null) ? 0 : CalculationField.getValue(node) || 0);
		}, 0));

	}

	static carry(input) {

		const list = qs('#operation-create-list');

		if(list === null) {
			return null;
		}

		const params = new URLSearchParams();

		const sources = JournalPattern.getSources(input);
		const first = sources[0];

		const amount = JournalPattern.getTotal('amount', sources);
		const amountIncludingVAT = Operation.hasVat() ? JournalPattern.getTotal('amountIncludingVAT', sources) : 0;

		const dateNode = list.qs('[name="date['+ first +']"]');
		const date = (dateNode === null) ? '' : dateNode.value;

		const hasDate = (date !== '');

		if(hasDate) {
			params.set('date', date);
		}

		if(amount > 0) {
			params.set('amount', amount);
		}

		if(amountIncludingVAT > 0) {
			params.set('amountIncludingVAT', amountIncludingVAT);
		}

		JournalPattern.carryValue(params, list, 'accountNumber['+ first +']', 'account', true);
		JournalPattern.carryValue(params, list, 'accountLabel['+ first +']', 'accountLabel', false);
		JournalPattern.carryValue(params, list, 'thirdParty['+ first +']', 'thirdParty', true);
		JournalPattern.carryValue(params, list, 'description['+ first +']', 'description', false);
		JournalPattern.carryValue(params, list, 'document['+ first +']', 'document', false);

		JournalPattern.carryValue(params, list, 'vatRate['+ first +']', 'vatRate', false);

		const type = list.qs('[name="type['+ first +']"]:checked');

		if(type !== null) {
			params.set('type', type.value);
		}

		const journalCode = qs('[name="journalCode"]');

		// Le journal posé par une opération similaire ne vaut que pour elle : il n'accompagne pas le
		// choix suivant (spreadJournal()).
		if(journalCode !== null && journalCode.value !== '' && journalCode.value !== journalCode.dataset.descended) {
			params.set('journalCode', journalCode.value);
		}

		return params.toString();

	}

	/**
	 * Applique une trame depuis le champ de choix : c'est lui qui porte l'URL, le report de la
	 * première écriture et les colonnes à conserver.
	 */
	static apply(input, pattern) {

		const form = input.firstParent('form');
		const context = qs('#pattern-choice-context') ?? form;

		const {removed, next} = JournalPattern.survivors(input);

		// Les pièces comptables déjà saisies sont relevées ici : l'application reconstruit les écritures
		// que la trame remplace, et leur champ aurait quitté la page avant qu'on puisse rendre sa valeur.
		const documents = JournalPattern.currentDocuments(removed, next);

		const body = {patternRemove: removed.join(','), patternNext: next};

		// Une opération similaire n'est pas une trame : elle ne pose pas le champ `pattern`, qui
		// compterait un usage à l'enregistrement (PatternUi::getSimilarAutocomplete())
		if(String(pattern).startsWith('similar-')) {
			body.similar = String(pattern).slice('similar-'.length);
		} else {
			body.pattern = pattern;
		}

		const search = input.dataset.patternUrl.split('?')[1];

		if(search !== undefined) {

			new URLSearchParams(search).forEach((value, key) => {

				// Une clé répétée (`group[]=1&group[]=2`) ne survit pas à une affectation simple : la
				// dernière valeur écraserait les précédentes. Elle se range donc sous son nom, en
				// tableau, qu'Ajax.Query renumérote ensuite en `group[0]`, `group[1]`.
				if(key.endsWith('[]')) {

					const name = key.slice(0, -2);
					body[name] = (body[name] ?? []).concat(value);

				} else {
					body[key] = value;
				}

			});

		}

		if(input.dataset.patternCarry !== undefined) {

			const carry = JournalPattern.carry(input);

			if(carry === null) {
				return;
			}

			new URLSearchParams(carry).forEach((value, key) => body[key] = value);

		}

		const query = new Ajax.Query(context);

		// Depuis un justificatif, la trame peut autoliquider la pièce : sa réponse ne s'écarte pas
		if(input.dataset.patternProof === undefined) {
			// Le compte de l'associé choisi juste avant s'écrirait sur la première ligne de la trame
			Ajax.Query.cancel('proof-associate-0');
			query.latest('journal-pattern');
		}

		const request = query
			.showFailure()
			.url(input.dataset.patternUrl)
			.method('post')
			.body(body)
			.fetch()
			.then(json => {

				JournalPattern.restoreDocuments(documents);

				// Depuis un justificatif, la réponse nomme elle-même la trame dans le champ, y compris celle d'un refus
				if(input.dataset.patternProof === undefined) {
					input.value = input.dataset.patternApplied ?? '';
				}

				delete input.dataset.patternTyped;

				return json;

			});

		JournalOperationChoice.follow(form, 'journal-pattern', request, () => JournalPattern.apply(input, pattern));

	}

	/**
	 * Les pièces comptables saisies sur les écritures que la trame remplace, chacune avec le nom du champ qui la reprendra :
	 * celle de la première écriture retirée va à la première que la trame pose, et ainsi de suite.
	 */
	static currentDocuments(removed, next) {

		const documents = [];

		removed.forEach((index, position) => qs('#operation-create-list [name="document['+ index +']"]', (node) => {

			// Seule la saisie humaine est relevée. Sans ce filtre, la pièce qu'une trame vient de
			// poser serait reprise pour une saisie et survivrait au changement de trame, sur des
			// écritures qui ne sont plus les siennes. isDescendTarget() rend FALSE exactement dans
			// ce cas : ni vide, ni valeur d'origine, ni valeur descendue.
			if(node.value !== '' && Operation.isDescendTarget(node) === false) {
				documents.push({node, name: 'document['+ (next + position) +']'});
			}

		}));

		return documents;

	}

	/**
	 * Rend à chaque écriture posée la pièce comptable relevée avant l'application. La trame ne remplit
	 * que ce qui est vide : une saisie reste sur sa propre écriture, elle ne se propage pas. Une trame
	 * refusée laisse la grille en place, où chaque champ a gardé sa valeur.
	 */
	static restoreDocuments(documents) {

		documents
			.filter(({node}) => node.isConnected === false)
			.forEach(({node, name}) => qs('#operation-create-list [name="'+ name +'"]', (target) => target.value = node.value));

	}

	/**
	 * La pièce comptable de la trame va sur toutes les écritures du formulaire, y compris celles
	 * qu'elle n'a pas produites : une pièce identifie l'opération entière, pas une ligne. Un champ
	 * déjà renseigné n'est jamais écrasé, quelle qu'en soit l'origine.
	 */
	static spreadDocument(value) {

		if(value === '') {
			return;
		}

		qsa('#operation-create-list [name^="document["]', (node) => {

			if(node.value === '') {
				node.value = value;
				// Marqué comme posé par la trame, et non saisi : c'est ce qui le rend remplaçable
				// à la trame suivante.
				node.dataset.descended = value;
			}

		});

	}

	/**
	 * Le journal que pose un choix accepté par le serveur, vide quand le choix n'en porte pas : il ne
	 * remplit qu'un champ vide ou encore tenu par le choix précédent. Un journal choisi à la main n'est
	 * jamais écrasé, et un choix refusé n'arrive pas jusqu'ici, ce qui laisse le précédent en place.
	 */
	static spreadJournal(value) {

		qs('#bank-cashflow-allocate [name="journalCode"]', (node) => {

			if(node.value !== '' && node.value !== node.dataset.descended) {
				// Saisi depuis : il n'est plus celui du choix, et ne le redeviendra pas
				delete node.dataset.descended;
				return;
			}

			node.value = value;

			// Marqué comme posé par le choix, et non saisi : c'est ce qui le rend remplaçable au
			// choix suivant.
			if(value === '') {
				delete node.dataset.descended;
			} else {
				node.dataset.descended = value;
			}

			node.dispatchEvent(new Event('change', {bubbles: true}));

		});

	}

	static survivors(input) {

		const list = qs('#operation-create-list');
		const columns = Array.from(list.qsa('.operation-create[data-index]'));
		const keepsFirst = JournalPattern.keepsFirst(input);
		// Depuis un justificatif, seules les charges de la pièce cèdent la place : le payeur et ce qu'on a
		// ajouté restent, même sans compte.
		const keepsAll = (input.dataset.patternProof !== undefined);

		const isTouched = (column, index) => {
			if(column.hasAttribute('data-pattern')) {
				return false;
			}
			if(keepsAll) {
				return true;
			}
			if(keepsFirst && index === 0) {
				return true;
			}
			const hasAccount = ['accountNumber', 'accountLabel'].some((name) => {
				const field = column.qs('[name="'+ name +'['+ index +']"]');
				return (field !== null && field.value !== '');
			});

			if(hasAccount) {
				return true;
			}

			if(keepsFirst === false) {
				return false;
			}

			const amount = column.qs('[name="amount['+ index +']"]');

			return (amount !== null && amount.value !== '');
		};

		let last = -1;

		columns.forEach((column, position) => {
			if(isTouched(column, Number(column.dataset.index))) {
				last = position;
			}
		});

		const hasPattern = columns.some(column => column.hasAttribute('data-pattern'));

		// Avant une première trame, l'écriture que le panneau a ouverte cède la place même devant une écriture ajoutée, tant
		// qu'elle n'a pas de compte. Au livre, la trame reprend sa saisie ; à la banque, elle part du montant de l'opération.
		const isOpenedReplaced = column => (
			hasPattern === false && isTouched(column, 0) === false &&
			(input.dataset.patternCarry !== undefined || JournalPattern.isAsOpened(column))
		);

		const removed = columns
			.filter((column, position) => position > last || column.hasAttribute('data-pattern') || (position === 0 && isOpenedReplaced(column)))
			.map(column => Number(column.dataset.index));

		return {removed, next: columns.length - removed.length};

	}

	/**
	 * L'écriture est encore celle que le panneau a ouverte : personne n'y a rien saisi. Le compte se juge à part, et le taux, le HT
	 * et la TVA que laisse un compte vidé ne sont pas une saisie. En saisie commune, la date, la pièce et le tiers sont reportés
	 * sur les écritures de la trame (Operation.spreadCommon()).
	 */
	static isAsOpened(column) {

		const ownFields = Operation.getDescendFields();
		const ignoredFields = Operation.DESCEND_FIELDS.filter(field => ownFields.includes(field) === false).concat('accountNumber', 'accountLabel');

		return Array.from(column.qsa('[name], [data-autocomplete-field]')).every(node => {

			const field = (node.dataset.autocompleteField ?? node.getAttribute('name')).split('[')[0];

			if(ignoredFields.includes(field)) {
				return true;
			}

			// La baguette change le TTC, et une saisie commune décochée laisse ses valeurs, sans verrouiller le champ
			const isChanged = (field === 'amountIncludingVAT' || node.value === node.dataset.descended) && node.value !== node.defaultValue;

			return isChanged === false && node.dataset.descendLock !== '1';

		});

	}

	/**
	 * Une fois retirées les écritures que la trame remplace, celles qui restent prennent des rangs qui se suivent, et la
	 * trame se pose à la suite. Une écriture ajoutée pendant la requête passe derrière elle.
	 */
	static renumber(next, added) {

		qsa('#operation-create-list .operation-create[data-index]').forEach((column, position) => {
			JournalPattern.renumberColumn(column, (position < next) ? position : position + added);
		});

	}

	// Les attributs d'une écriture où figure son rang, seul, entre crochets, entre guillemets ou en dernier argument
	// (OperationWriteUi::getFieldsCreateGrid()). `value` n'en est pas : un montant de 10,3 finit comme le rang 3.
	static INDEXED = ['data-index', 'name', 'id', 'data-wrapper', 'data-autocomplete-field', 'data-autocomplete-dispatch', 'onclick', 'onrender'];

	// Aucun champ n'est rendu de nouveau : la saisie, les choix et une liste ouverte restent en place
	static renumberColumn(column, index) {

		const former = new RegExp('\\b'+ column.dataset.index +'(?=[\\])"]|$)', 'g');
		const nodes = Array.from(column.qsa(JournalPattern.INDEXED.map(name => '['+ name +']').join(', ')));

		// Sur un écran tactile, le champ ouvert a quitté sa colonne et y reviendra (Operation.getPlace())
		if(AutocompleteField.opened !== null && Operation.getPlace(AutocompleteField.opened, '.operation-create') === column) {
			nodes.push(AutocompleteField.opened);
		}

		nodes.forEach(node => JournalPattern.INDEXED
			.filter(name => node.hasAttribute(name))
			.forEach(name => node.setAttribute(name, node.getAttribute(name).replace(former, index))));

		column.dataset.index = index;
		column.dataset.tab = index;

		// « Écriture #3 » ou « Ligne 3 »
		column.qs('.operation-create-title h3', title => title.textContent = title.textContent.replace(/\d+/, index + 1));

	}

	/**
	 * Le montant que la prochaine trame répartirait, et que la liste compare à ses montants fixes. À la banque, c'est celui de
	 * l'opération, quelles que soient les écritures de la grille (page bank/cashflow:selectPattern).
	 */
	static currentAmount(input) {

		const total = Operation.isCashflow() ?
			Math.abs(parseFloat(qs('span[name="cashflow-amount"]').innerHTML)) :
			JournalPattern.getTotal(Operation.hasVat() ? 'amountIncludingVAT' : 'amount', JournalPattern.getSources(input));

		return (total > 0) ? total : null;

	}

	static privateAccount() {

		const champs = qsa('[name="privateAccountNumber"]');

		return champs.length === 0 ? '' : champs[champs.length - 1].value;

	}

	static carryValue(params, list, name, key, fromAttribute) {

		const node = list.qs('[name="'+ name +'"]');

		if(node === null) {
			return;
		}

		const value = fromAttribute ? node.getAttribute('value') : node.value;

		if(value !== null && value !== '') {
			params.set(key, value);
		}

	}

}

document.delegateEventListener('change', '#pattern-line-list [name^="amountMode"]', function(e) {

	JournalPattern.refreshAmountValue(this.firstParent('div.pattern-line'));
	JournalPattern.refreshVatFields(this.firstParent('div.pattern-line'));
	JournalPattern.refreshParameterRows();

});

document.delegateEventListener('change', '#pattern-line-list [name^="vatRule"]', function() {

	JournalPattern.refreshVatFields(this.firstParent('div.pattern-line'));

});

document.delegateEventListener('change', '#pattern-line-list [name^="vatRate"]', function() {

	const line = this.firstParent('div.pattern-line');

	if(line === null || this.value === '') {
		return;
	}

	const coefficient = line.qs('[name^="vatCoefficient"]');

	if(coefficient !== null && coefficient.disabled === false && coefficient.value === '') {
		coefficient.value = 100;
	}

});

document.delegateEventListener('autocompleteBeforeQuery', '[data-pattern-label]', function(e) {

	const line = e.detail.input.firstParent('div.pattern-line');

	if(line === null) {
		return;
	}

	const account = line.qs('[name^="accountNumber["]');

	if(account !== null) {
		e.detail.body.append('accountNumber', account.getAttribute('value'));
	}

});

document.delegateEventListener('autocompleteBeforeQuery', '[name="privateAccountLabel"]', function(e) {

	const account = JournalPattern.privateAccount();

	if(account !== '') {
		e.detail.body.append('accountNumber', account);
	}

});

document.delegateEventListener('autocompleteSelect', '[data-pattern-private-account]', function(e) {

	const label = qs('[name="privateAccountLabel"]');

	if(label === null) {
		return;
	}

	const empty = label.parentElement.qs('a.autocomplete-empty');

	if(empty !== null) {
		AutocompleteField.empty(empty);
	}

});

document.delegateEventListener('autocompleteSelect', '[data-pattern-account]', function(e) {

	const line = this.firstParent('div.pattern-line');

	if(line === null) {
		return;
	}

	line.setAttribute('data-vat', e.detail.vatClass ? '1' : (e.detail.vatClassStd ? 'std' : '0'));

	JournalPattern.refreshVatFields(line);

	const label = line.qs('[data-wrapper^="accountLabel"] a.autocomplete-empty');

	if(label !== null) {
		AutocompleteField.empty(label);
	}

});

document.delegateEventListener('autocompleteBeforeQuery', '[data-autocomplete-field="patternChoice"]', function(e) {

	const thirdParty = qs('#operation-create-list [name="thirdParty[0]"]');

	if(thirdParty !== null && thirdParty.value !== '') {
		e.detail.body.set('thirdParty', thirdParty.value);
	}

	const amount = JournalPattern.currentAmount(e.detail.input);

	if(amount !== null) {
		e.detail.body.set('amount', amount);
	}

	// Le nom posé dans le champ n'est pas une recherche : la liste rouverte est celle d'avant le choix
	if(
		e.detail.input.dataset.patternTyped !== '1' &&
		e.detail.input.value === e.detail.input.dataset.patternApplied
	) {

		if(e.detail.input.dataset.patternAppliedId) {
			e.detail.body.set('patternApplied', e.detail.input.dataset.patternAppliedId);
		} else {
			e.detail.query = '';
		}

	}

});

document.delegateEventListener('input', '[data-autocomplete-field="patternChoice"]', function() {

	this.dataset.patternTyped = '1';

	// Au téléphone, le champ ouvert attend sous `body`, hors du formulaire
	if(this.value === '') {
		JournalOperationChoice.replace((qs('#pattern-choice-context') ?? this).firstParent('form'), null);
	}

});

document.delegateEventListener('autocompleteSelect', '[data-autocomplete-field="patternChoice"]', function(e) {

	const form = this.firstParent('form');

	if(e.detail.value === '' && form.qs('[name="pattern"]') === null) {
		JournalOperationChoice.replace(form, null);
		return;
	}

	JournalPattern.apply(this, e.detail.value);

});

// Le lien de suggestion emprunte le même chemin que la liste : sans survivors(), la colonne vide
// resterait en place et deux écritures porteraient l'index 0.
document.delegateEventListener('click', '[data-pattern-suggestion]', function() {

	const champ = qs('#pattern-choice');

	if(champ === null) {
		return;
	}

	JournalPattern.apply(champ, this.dataset.patternSuggestion);

});

document.delegateEventListener('autocompleteBeforeQuery', '[data-third-party="journal-operation-create"], [data-third-party="bank-cashflow-allocate"]', function(e) {

	const choice = qs('#pattern-choice');

	if(choice === null || !choice.dataset.patternAppliedId) {
		return;
	}

	e.detail.body.append('pattern', choice.dataset.patternAppliedId);

});

document.addEventListener('navigation.wakeup', () => JournalPattern.refreshLines());

// Un envoi a pour déclencheur son bouton, ou le formulaire lui-même (form.js)
document.addEventListener('ajaxAfterFetch', e => {

	const trigger = e.detail.trigger ?? null;
	const isSubmit = (trigger instanceof HTMLFormElement || trigger?.type === 'submit');

	if(isSubmit && trigger.closest('#pattern-edit') !== null) {
		JournalPattern.selectTabFailed();
	}

	// À l'enregistrement, un refus posé sous le champ de la trame remplace l'avertissement d'écart, qui
	// redirait la même consigne au-dessus de lui
	if(isSubmit && trigger.closest('#journal-operation-create') !== null && qs('#journal-operation-create [data-wrapper~="patternChoice"].form-error-wrapper') !== null) {
		qsa('#journal-operation-create .pattern-vat-gap', node => node.remove());
	}

});
