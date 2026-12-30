/**
 * Formulaire CERFA de déclaration de TVA.
 *
 * Aucune formule ici : le calcul est entièrement côté serveur (vat\CerfaLib). Ce fichier ne fait que
 * verrouiller les cases dérivées, envoyer les saisies au serveur et appliquer ce qu'il renvoie.
 *
 * Le verrouillage est cosmétique : même si ce script ne se charge pas, le serveur ignore les cases
 * dérivées reçues et les recalcule.
 */
class VatCerfa {

	static init() {

		qsa('.vat-cerfa-form', form => {

			if(form.dataset.cerfaReady === '1') {
				return;
			}

			form.dataset.cerfaReady = '1';

			VatCerfa.lockComputedFields(form);
			VatCerfa.markOverrides(form);

		});

	}

	static getComputedFields(form) {
		return (form.dataset.computed || '').split(',').filter(name => name !== '');
	}

	static isExpert(form) {
		return form.dataset.expert === '1';
	}

	/**
	 * En mode expert, l'utilisateur écrase les cases dérivées : on ne les verrouille pas et on ne
	 * recalcule plus, sans quoi ses valeurs seraient réécrites à chaque frappe. Un calcul encore en
	 * route les réécrirait aussi : elles ne s'ouvrent qu'à sa réponse.
	 */
	static lockComputedFields(form) {

		const open = (VatCerfa.isExpert(form) && form.classList.contains('vat-cerfa-computing') === false);

		VatCerfa.getComputedFields(form).forEach(name => {

			const field = form.qs('[name="' + name + '"]');

			if(field === null) {
				return;
			}

			if(open) {
				field.removeAttribute('readonly');
				field.classList.remove('vat-cerfa-computed');
			} else {
				field.setAttribute('readonly', 'readonly');
				field.classList.add('vat-cerfa-computed');
			}

		});

	}

	/**
	 * Propose la taxe à partir de la base saisie, pour les lignes à taux fixe.
	 *
	 * La CA3 et le 3517-S demandent la taxe réellement due, pas le produit de la base par le taux ; le
	 * 3517-AGR déclare la ligne en base × taux (Ca12a_2025Lib::RATE_TAX_FIELDS), et une taxe facturée
	 * au-delà s'y ajoute à la main. La proposition reste donc une aide à la saisie, et la case
	 * modifiable : arrondis, taux mixte sur une même ligne, régularisation, taxe facturée.
	 *
	 * Une case verrouillée est calculée par le serveur (taxes assimilées) : on n'y touche pas.
	 */
	static suggestTax(input) {

		const form = input.closest('.vat-cerfa-form');
		const rate = parseFloat(input.dataset.rate);

		if(form === null || isNaN(rate)) {
			return;
		}

		const target = form.qs('[name="' + input.name.replace(/-base$/, '') + '"]');

		if(target === null || target.readOnly) {
			return;
		}

		target.value = Math.round(input.value * rate / 100);

	}

	static getCollected(form) {

		if(form.collectedValues === undefined) {
			try {
				form.collectedValues = JSON.parse(form.dataset.collected || '{}');
			} catch(e) {
				form.collectedValues = {};
			}
		}

		return form.collectedValues;

	}

	/**
	 * Le montant de la comptabilité pour une case : celui qui la pré-remplit, sauf sur une ligne du taux dont
	 * l'avertissement dit l'écart (CerfaLib::getRateTaxGaps()), pré-remplie en base × taux.
	 */
	static getAccounted(form, name) {

		const collected = VatCerfa.getCollected(form);
		const hasGap = (form.dataset.gaps || '').split(',').includes(name);

		return hasGap ? collected[name + '-accounted'] : collected[name];

	}

	/**
	 * Signale les cases dont la valeur déclarée s'écarte de la comptabilité.
	 *
	 * Corriger une case pré-remplie est légitime (ventes réalisées hors de l'application,
	 * régularisation), mais l'écart doit rester visible, à l'écran comme à la relecture : la valeur
	 * comptable s'écrit sous la case.
	 *
	 * Une ligne du taux dont la TVA collectée s'écarte de base × taux est pré-remplie à un autre montant que celui de la
	 * comptabilité (getAccounted()), qui s'écrit alors sous la case sans qu'on l'ait corrigée. La mettre à ce montant quand
	 * il dépasse base × taux déclare une taxe facturée ; l'y abaisser reste une correction, la ligne se déclarant au moins
	 * en base × taux.
	 */
	static markOverrides(form) {

		const collected = VatCerfa.getCollected(form);
		const precision = parseInt(form.dataset.precision || 0, 10);
		let count = 0;

		Object.keys(collected).forEach(name => {

			const field = form.qs('[name="' + name + '"]');

			if(field === null) {
				return;
			}

			const prefilled = Math.round(parseFloat(collected[name]) * 100) / 100;
			const reference = Math.round(parseFloat(VatCerfa.getAccounted(form, name)) * 100) / 100;
			const declared = Math.round(parseFloat(field.value || 0) * 100) / 100;
			const overridden = (declared !== prefilled && (declared !== reference || reference < prefilled));

			field.classList.toggle('vat-cerfa-overridden', overridden);

			let note = field.nextElementSibling;

			if(note === null || note.classList.contains('vat-cerfa-collected') === false) {
				note = null;
			}

			if(overridden) {
				count++;
			}

			if(declared !== reference) {

				if(note === null) {
					note = document.createElement('div');
					note.className = 'util-annotation vat-cerfa-collected';
					field.insertAdjacentElement('afterend', note);
				}

				note.textContent = "En comptabilité " + money(reference, precision);

			} else if(note !== null) {
				note.remove();
			}

		});

		VatCerfa.showOverrides(form, count);

	}

	static showOverrides(form, count) {

		const notice = form.qs('.vat-cerfa-overrides');

		if(notice === null) {
			return;
		}

		notice.qs('.vat-cerfa-overrides-count').innerHTML = count;
		notice.classList.toggle('hide', count === 0);

		VatCerfa.showPurchases(form, notice);

	}

	/**
	 * Dit que la prochaine déclaration ne reprendra pas les factures d'achat reçues, dès qu'une facture comptée a une case
	 * qui n'est pas au montant de la comptabilité. Une facture est comptée comme à l'enregistrement
	 * (DeclarationPurchaseLib::mixTaken()) : une de ses cases a changé, ou l'enregistrement précédent la comptait dans une
	 * case gardée. La déclaration suivante reprend les autres. Celle dont toutes les cases sont au montant du jour est
	 * comptée aussi, sans écart à dire.
	 */
	static showPurchases(form, notice) {

		const purchases = notice.qs('.vat-cerfa-purchases');

		if(purchases === null) {
			return;
		}

		const collected = VatCerfa.getCollected(form);
		const taken = JSON.parse(purchases.dataset.fields);
		const round = value => Math.round(parseFloat(value || 0) * 100) / 100;

		const isAt = (name, value) => {
			const input = form.qs('[name="' + name + '"]');
			return (input !== null && round(input.value) === value);
		};

		const isToday = name => isAt(name, round(collected[name]));
		const isKept = name => isAt(name, taken.saved[name]);

		const isCounted = invoicing => (
			invoicing.fields.every(isKept) === false ||
			invoicing.before.some(name => isKept(name) && isToday(name) === false)
		);

		const isShown = taken.invoicings.some(invoicing => isCounted(invoicing) && invoicing.fields.every(isToday) === false);

		purchases.classList.toggle('hide', isShown === false);

	}

	/**
	 * Rétablit toutes les cases sur la valeur issue de la comptabilité. Une ligne du taux dont la TVA collectée dépasse
	 * base × taux prend le montant de la comptabilité : la taxe facturée est due (CerfaUi::getRateTaxNotice()). Une ligne
	 * que ses avoirs rendent négative garde son montant pré-rempli : sa taxe est déjà reportée à la ligne des régularisations.
	 */
	static restoreCollected(node) {

		const form = node.closest('.vat-cerfa-form');

		if(form === null) {
			return;
		}

		const collected = VatCerfa.getCollected(form);

		Object.keys(collected).forEach(name => {

			const field = form.qs('[name="' + name + '"]');

			if(field !== null && field.readOnly === false) {
				const isCarried = (collected[name + '-credit-notes'] > 0);
				field.value = isCarried ? collected[name] : Math.max(collected[name], VatCerfa.getAccounted(form, name));
			}

		});

		VatCerfa.markOverrides(form);
		VatCerfa.compute(form);

	}

	/**
	 * Met dans le formulaire la valeur du jour des seules cases que la comptabilité a changées depuis la photo de la
	 * déclaration : une correction faite sur une autre case reste. En mode expert, aucune case n'est verrouillée et les
	 * totaux restent ceux de l'utilisateur.
	 */
	static takeChanges(node) {

		const form = node.closest('.vat-cerfa-form');

		if(form === null) {
			return;
		}

		Object.entries(JSON.parse(node.dataset.changes)).forEach(([name, value]) => {

			const field = form.qs('[name="' + name + '"]');

			if(field !== null && field.readOnly === false) {
				field.value = value;
			}

		});

		form.qs('.vat-cerfa-changes-taken').classList.remove('hide');

		VatCerfa.markOverrides(form);

		if(VatCerfa.isExpert(form) === false) {
			VatCerfa.compute(form);
		}

	}

	/**
	 * Ajoute à une case le montant qu'une carte au-dessus du formulaire propose de déduire (VatUi::getOpeningReport()),
	 * à ce qu'elle déclare déjà, puis la montre. Le montant s'arrondit comme les cases du formulaire.
	 */
	static add(name, amount) {

		const field = qs('.vat-cerfa-form [name="' + name + '"]');

		if(field === null || field.readOnly) {
			return;
		}

		const form = field.closest('.vat-cerfa-form');
		const precision = parseInt(form.dataset.precision || 0, 10);
		const value = parseFloat(field.value.replace(',', '.')) || 0;

		field.value = (value + amount).toFixed(precision);

		VatCerfa.markOverrides(form);
		VatCerfa.compute(form);
		Vat.scrollTo(name);

	}

	static schedule(form) {

		// Période close ou déjà comptabilisée : le formulaire est en consultation
		if(form.dataset.readonly === '1') {
			return;
		}

		if(VatCerfa.isExpert(form)) {
			return;
		}

		VatCerfa.compute(form, 300);

	}

	static compute(form, delay = 0) {

		const url = form.dataset.computeUrl;

		if(!url) {
			return;
		}

		VatCerfa.setComputing(form, true);

		// Sans nœud de contexte, délibérément : son verrou désactiverait le bouton d'enregistrement à
		// chaque frappe. Le cadre nommé par trigger() dit à sa place qu'on a quitté la déclaration.
		new Ajax.Query()
			.trigger(form.qs('.vat-cerfa-frame'))
			.latest('vat-cerfa', delay)
			.method('post')
			.url(url)
			.body(new FormData(form))
			.fetch()
			.then(() => {
				form.classList.remove('vat-cerfa-stale');
				VatCerfa.setComputing(form, false);
				VatCerfa.markOverrides(form);
			})
			.catch(() => {
				// Les cases dérivées affichées ne reflètent plus les saisies : on le signale plutôt
				// que de laisser croire à un total à jour
				form.classList.add('vat-cerfa-stale');
				VatCerfa.setComputing(form, false);
			});

	}

	static setComputing(form, computing) {

		form.classList.toggle('vat-cerfa-computing', computing);

		VatCerfa.lockComputedFields(form);

	}

	static toggleExpert(input) {

		const form = input.closest('.vat-cerfa-form');

		if(form === null) {
			return;
		}

		form.dataset.expert = input.checked ? '1' : '0';

		form.qsa('.vat-cerfa-expert-changes', node => node.classList.toggle('hide', input.checked === false));

		VatCerfa.lockComputedFields(form);

		if(input.checked === false) {
			VatCerfa.compute(form);
		}

	}

}

document.delegateEventListener('input', '.vat-cerfa-form input[name$="-base"][data-rate]', function() {

	VatCerfa.suggestTax(this);

});

document.delegateEventListener('input', '.vat-cerfa-form input', function() {

	const form = this.closest('.vat-cerfa-form');

	if(form !== null && this.name !== 'expertMode') {
		VatCerfa.markOverrides(form);
		VatCerfa.schedule(form);
	}

});

document.addEventListener('navigation.wakeup', () => VatCerfa.init());
