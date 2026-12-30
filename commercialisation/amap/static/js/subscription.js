/**
 * Le parcours de souscription : le compteur des dates retenues, le refus au geste, et les chiffres
 * qui suivent la formule choisie.
 *
 * Aucune phrase n'est écrite ici. `SubscriptionUi` rend toutes les queues du compteur et la phrase
 * du refus, et ce fichier ne montre que celles qui valent pour le nombre coché : les libellés et leur
 * pluriel restent dans `s()` et `p()`, seuls à savoir traduire.
 *
 * Aucun montant ne se calcule ici non plus : ce fichier compte des dates, et chaque geste redemande
 * les montants au serveur, qui les chiffre comme l'écriture les enregistrera, la signature pour le
 * formulaire de souscription (`refreshPlanned()`), l'enregistrement pour la fiche d'une commande
 * déjà écrite (`refreshOrderPlanned()`) et pour un changement de produit (`refreshProductPlanned()`).
 */
class AmapSubscription {

	/**
	 * Le panneau de l'arrêt redit ce que la date choisie retire : le serveur le rend de nouveau pour
	 * cette date. Une requête GET par `Ajax.Query` ne porte pas de corps, la date passe par l'adresse.
	 */
	static refreshStop(select) {

		new Ajax.Query(select.firstParent('form'))
			.latest('amap-subscription-stop')
			.url(select.dataset.url +'&distribution='+ encodeURIComponent(select.value))
			.method('get')
			.fetch();

	}

	/**
	 * Le panneau de la résiliation dit ce que laisse la date choisie : le serveur le rend de nouveau pour cette date,
	 * comme celui de l'arrêt. Le motif et le choix de prévenir l'adhérent, que cette lecture ne connait pas, y
	 * reviennent.
	 */
	static async refreshCancel(select) {

		const panelId = select.firstParent('.panel').id;
		const reason = select.form.qs('[name="canceledReason"]').value;
		const notify = select.form.qs('[name="notify"]:checked')?.value;

		await new Ajax.Query(select.firstParent('form'))
			.latest('amap-subscription-cancel')
			.url(select.dataset.url +'&'+ select.name +'='+ encodeURIComponent(select.value))
			.method('get')
			.fetch();

		const form = document.getElementById(panelId)?.qs('form');

		if(form) {

			form.qs('[name="canceledReason"]').value = reason;

			if(notify !== undefined) {
				form.qs('[name="notify"][value="'+ notify +'"]').checked = true;
			}

		}

	}

	static refresh() {

		const dates = qs('.amap-subscription-dates');

		if(dates === null) {
			return;
		}

		const kept = dates.qsa('input[name="kept[]"]:checked').length;

		AmapSubscription.refreshKept(kept);
		AmapSubscription.refreshPlanned();

		// Sur un contrat où une date décochée devient une absence, le jeton décoché porte l'icône de
		// l'absence, rendue sur chaque jeton par `SubscriptionUi::getDateTokenPostponed()`.
		dates.qsa('input[name="kept[]"] ~ .asset-icon-calendar-x', icon => {
			icon.classList.toggle('hide', icon.parentElement.qs('input').checked);
		});

		const minimumKept = parseInt(dates.dataset.keptMin);
		const maximum = parseInt(dates.dataset.maximum);

		// Les bornes sont celles que l'envoi pèse, et `SubscriptionUi::getDatesCounter()` dit pourquoi :
		// le plancher d'une date au moins (`data-kept-min`), et le maximum, qui vaut 0 sans maximum.
		const under = (kept < minimumKept);
		const over = (maximum > 0 && kept > maximum);

		// Un geste accepté rend caduc le refus au geste. Dans les bornes, le refus d'un envoi précédent
		// sur le nombre de dates est devenu faux, et seul ce geste le sait avant l'envoi suivant. Le
		// retrait se borne au bloc qui ne reçoit que ces refus (`SubscriptionUi::getDatesField()`) :
		// celui d'une date que la vente de l'adhérent ne servira plus, ou d'un autre champ, reste vrai.
		dates.qs('#subscription-minimum-refused').classList.add('hide');

		if(under === false && over === false) {
			Lime.Alert.hideErrors(dates.qs('[data-wrapper="kept"]'));
		}

		const counter = qs('#subscription-counter');

		if(counter === null) {
			return;
		}

		// Chaque nombre a ses deux accords, rendus par SubscriptionUi::getDatesCounterAgreed().
		const agree = (name, value) => {
			const number = counter.qs('#subscription-counter-'+ name +'-value');
			if(number !== null) {
				number.innerHTML = value;
			}
			counter.qs('#subscription-counter-'+ name +'-one').classList.toggle('hide', value !== 1);
			counter.qs('#subscription-counter-'+ name +'-many').classList.toggle('hide', value === 1);
		};

		counter.qs('#subscription-counter-kept').innerHTML = kept;
		agree('kept-label', kept);

		// Une date décochée compte comme une absence, sur une saison de paniers, seule à rendre ce
		// compteur. Le chiffre n'est pas rendu sur un contrat qui n'en permet aucune.
		const absent = parseInt(dates.dataset.total) - kept;

		if(counter.qs('#subscription-counter-absent-value') !== null) {
			agree('absent', absent);
		}

		// Le refus se teinte sur le chiffre en cause, avec la tone danger de
		// `DesignUi::getFiguresLineItem()`.
		const refused = counter.qs('#subscription-counter-refused');
		refused.classList.toggle('util-figure-state', under || over);
		refused.classList.toggle('util-deck-accent-danger', under || over);

		counter.qs('#subscription-counter-refusal').classList.toggle('hide', under === false && over === false);
		counter.qs('#subscription-counter-under').classList.toggle('hide', under === false);
		agree('under', Math.max(0, minimumKept - kept));

		if(maximum > 0) {
			counter.qs('#subscription-counter-over').classList.toggle('hide', over === false);
			agree('over', Math.max(0, kept - maximum));
		}

		// La phrase des absences à poser plus tard se cache tant que le nombre est refusé, l'absence
		// en trop ou qui manque se jouant maintenant, et quand plus aucune ne reste. Sans maximum
		// d'absences, `data-allowed` est vide et il en reste toujours (`SubscriptionLib::getDatesCounter()`).
		const later = counter.qs('#subscription-counter-later');

		if(later !== null) {
			const exhausted = (later.dataset.allowed !== '' && absent >= parseInt(later.dataset.allowed));
			later.classList.toggle('hide', under || over || exhausted);
		}

	}

	/**
	 * La ligne de l'adhérent sous ses dates : la phrase au singulier ou au pluriel, toutes deux
	 * rendues par `SubscriptionUi::getKeptAmount()`. Son montant revient du serveur (`refreshPlanned()`).
	 */
	static refreshKept(kept) {

		const line = qs('#subscription-kept');

		if(line === null) {
			return;
		}

		line.qs('.amap-subscription-kept-one').classList.toggle('hide', kept !== 1);
		line.qs('.amap-subscription-kept-many').classList.toggle('hide', kept === 1);
		line.qs('.amap-subscription-kept-value').innerHTML = kept;

	}

	/**
	 * Les montants du formulaire, redemandés au serveur sur ce qu'il porte, sans rien écrire : celui
	 * que l'adhérent lit sous ses dates et l'échéancier de « Mon règlement », la marche « La
	 * signature » de celui qui inscrit, la tuile d'une commande par date. La route est celle que le formulaire porte
	 * (`data-planned`), et la réponse ne réécrit que ces montants. Refaits ici, ils divergeaient de
	 * la signature : `Math.round()` ne tranche pas un demi-centime comme le `round()` du serveur, et
	 * une somme de flottants annonçait 3,07 € pour 3,08 € signés.
	 */
	static plannedPending = false;
	static plannedStale = null;

	static refreshPlanned() {

		const form = qs('#subscription-form');

		if(form === null) {
			return;
		}

		// La carte ou la marche de la formule ou de la grille en contexte : une quantité refusée s'y
		// rattache à son champ et s'efface au geste suivant. L'envoi attend la réponse
		// (`queryPlanned()`).
		AmapSubscription.queryPlanned(form, form.qs('input[name="number"], .amap-subscription-grid').firstParent('.util-card, .onboarding-step'));

	}

	/**
	 * Le montant de la fiche d'une commande déjà écrite pendant qu'on la modifie, redemandé au serveur
	 * sur ce que la grille porte (`plannedOrder`), qui le chiffre comme l'enregistrement l'écrira.
	 * Tenu ici, il partait du montant enregistré et ajoutait l'écart de chaque case en flottants :
	 * « 1.005 » kg à 2,80 € y ajoutait 2,814 € quand la colonne garde 1,01 kg, donc 2,828 €, et la
	 * fiche annonçait 9,21 € une commande enregistrée à 9,23 €.
	 *
	 * La grille en contexte, pour la raison écrite sur `refreshPlanned()` : le refus d'une case se
	 * rattache à elle. Les dates à venir, un compte et non un montant, suivent ici même
	 * (`refreshOrderUpcoming()`).
	 */
	static refreshOrderPlanned() {

		const form = qs('#subscription-order');

		if(form === null) {
			return;
		}

		AmapSubscription.queryPlanned(form, form.qs('.amap-subscription-grid'));
		AmapSubscription.refreshOrderUpcoming(form);

	}

	/**
	 * « Changer de produit » redemande le montant et les échéances du produit et des parts choisis. Le
	 * formulaire entier en contexte : le refus se rattache à l'un ou l'autre des deux champs.
	 */
	static refreshProductPlanned() {

		const form = qs('#subscription-product');

		AmapSubscription.queryPlanned(form, form);

	}

	/**
	 * Une requête à la fois : un geste fait pendant qu'une réponse est attendue en relance une seule
	 * à son retour, sur l'état du formulaire à ce moment-là, et une réponse ancienne ne peut pas
	 * recouvrir une plus récente.
	 *
	 * L'envoi du formulaire attend que la file soit vide : parti avant, il signerait un montant que la
	 * fiche n'affiche pas encore. Le clic reçu pendant ce temps est retenu (`Ajax.HeldSubmit`) et rejoué
	 * au retour de la dernière réponse. La demande se passe donc du verrou d'`Ajax.Query`, qui
	 * désactive le bouton d'envoi de son contexte : un bouton désactivé perd le clic sans rien dire.
	 */
	static queryPlanned(form, context) {

		Ajax.HeldSubmit.start(form, 'planned');

		if(AmapSubscription.plannedPending) {

			const stale = AmapSubscription.plannedStale;

			// La demande remplacée ne partira pas : le formulaire qui l'attendait se rend
			if(stale !== null && stale[0] !== form) {
				Ajax.HeldSubmit.settle(stale[0], 'planned', false);
			}

			AmapSubscription.plannedStale = [form, context];
			return;
		}

		AmapSubscription.plannedPending = true;

		const settle = (answered) => {

			const stale = AmapSubscription.plannedStale;

			AmapSubscription.plannedPending = false;
			AmapSubscription.plannedStale = null;

			// La demande relancée reprend l'attente du même formulaire
			if(stale === null || stale[0] !== form) {
				Ajax.HeldSubmit.settle(form, 'planned', answered);
			}

			if(stale !== null) {
				AmapSubscription.queryPlanned(...stale);
			}

		};

		const query = new Ajax.Query(context);
		query.locked = false;

		query
			.url(form.dataset.planned)
			.body(new FormData(form))
			.showFailure()
			.fetch()
			.then(() => settle(true), () => settle(false));

	}

	/**
	 * Une case de la grille d'une commande par date : le montant de chaque date, la rangée « Total »
	 * et l'échéancier reviennent du serveur (`refreshPlanned()`). Les tuiles de celui qui inscrit
	 * comptent en plus les dates retenues, celles qui commandent au moins un produit.
	 */
	static refreshOrder() {

		const grid = qs('#subscription-form .amap-subscription-grid');

		if(grid === null) {
			return;
		}

		const figures = qs('#subscription-figures');

		if(figures !== null) {

			let kept = 0;

			grid.qsa(':scope > tbody > tr').forEach(row => {

				if(Array.from(row.qsa('input[type="number"]')).some(input => parseFloat(input.value) > 0)) {
					kept++;
				}

			});

			figures.qs('#subscription-figure-kept').innerHTML = kept;

		}

		AmapSubscription.refreshPlanned();

	}

	/**
	 * Les dates à venir de la fiche pendant qu'on modifie sa commande : elles partent du compte
	 * enregistré (`data-upcoming`) et n'y changent que les dates ouvertes, toutes à venir, qui gagnent
	 * ou perdent leur première quantité, `defaultValue` étant celle du rendu. Une date close n'a pas de
	 * champ et garde son compte.
	 */
	static refreshOrderUpcoming(form) {

		const upcoming = qs('#subscription-upcoming');

		if(upcoming === null) {
			return;
		}

		const ordered = value => (parseFloat(value) || 0) > 0;

		let total = parseInt(form.dataset.upcoming, 10);

		form.qsa('.amap-subscription-grid > tbody > tr').forEach(row => {

			const inputs = Array.from(row.qsa('input[type="number"]'));

			const before = inputs.some(input => ordered(input.defaultValue));
			const after = inputs.some(input => ordered(input.value));

			total += Number(after) - Number(before);

		});

		upcoming.innerHTML = total;

	}

	/**
	 * « Recopier la première date partout » : la première date ouverte donne ses quantités à toutes
	 * les autres dates ouvertes. Une date close n'a pas de champ, elle n'est ni la source ni une
	 * cible ; toutes les dates ouvertes portent les mêmes colonnes, celles des produits qui ont un prix.
	 * Un produit désactivé n'a de champ que sur les dates qui en portent : il reste hors de la recopie,
	 * qui se fait par position.
	 *
	 * La grille est celle que le bouton suit, et non la première du formulaire : celui de plusieurs
	 * contrats en porte une par commande par date.
	 */
	static copyFirst(button) {

		const grid = button.previousElementSibling.qs('.amap-subscription-grid');
		const fields = 'input[type="number"]:not(.amap-subscription-number-disabled)';
		const rows = Array.from(grid.qsa(':scope > tbody > tr')).filter(row => row.qs(fields) !== null);

		if(rows.length < 2) {
			return;
		}

		const values = Array.from(rows[0].qsa(fields)).map(input => input.value);

		rows.slice(1).forEach(row => {
			row.qsa(fields).forEach((input, position) => {
				input.value = values[position];
			});
		});

		AmapSubscription.refreshOrder();
		AmapSubscription.refreshOrderPlanned();

		const section = button.closest('[data-selection-contract]');

		if(section !== null) {
			AmapSubscriptionSelection.refreshPlanned(section);
		}

	}

	/**
	 * Le refus au geste : une date ne se libère pas quand il n'en resterait plus assez, et jamais la
	 * dernière, une souscription retenant au moins une distribution.
	 *
	 * Le refus au POST reste en place et n'est pas remplacé par celui-ci : c'est lui que l'API
	 * emprunte, et lui seul juge ce qui est réellement envoyé.
	 */
	static refuse(input) {

		const dates = qs('.amap-subscription-dates');
		const message = qs('#subscription-minimum-refused');

		if(message === null) {
			return false;
		}

		// Le plancher, et non le minimum du contrat, nul quand il n'en pose aucun : le refus au geste ne
		// serait alors jamais atteint. Le plancher vaut toujours au moins une distribution, comme le
		// POST le pèse.
		const minimum = parseInt(dates.dataset.keptMin);
		const kept = dates.qsa('input[name="kept[]"]:checked').length;

		if(input.checked || kept >= minimum) {
			message.classList.add('hide');
			return false;
		}

		input.checked = true;
		message.classList.remove('hide');

		return true;

	}

}

document.delegateEventListener('change', '.amap-subscription-dates input[name="kept[]"]', function(e) {

	if(AmapSubscription.refuse(this) === false) {
		AmapSubscription.refresh();
	}

});

// Qui inscrit un tiers apprend au choix, et non à l'enregistrement, que l'adhérent n'a pas réglé
// son adhésion : le refus de l'étape `customer.membership` se rattache au champ.
document.delegateEventListener('autocompleteSelect', '#subscription-form [data-autocomplete-field="customer"]', function(e) {

	if(e.detail.value === '') {
		Ajax.Query.cancel('amap-subscription-customer');
		return;
	}

	new Ajax.Query(this.form)
		.latest('amap-subscription-customer')
		.url('/amap/subscription:checkCustomer')
		.body(new FormData(this.form))
		.fetch();

});

document.delegateEventListener('change', '#subscription-form input[name="product"]', () => {

	AmapSubscription.refresh();

});

// La distribution qui reçoit une absence change l'échéancier, et la relecture la nomme
// (`refreshPlanned()`).
document.delegateEventListener('change', '#subscription-hosts select', () => {

	AmapSubscription.refreshPlanned();

});

// Le nombre de règlements change l'échéancier, que le serveur partage (`refreshPlanned()`).
document.delegateEventListener('change', '#subscription-form input[name="paymentCount"]', () => {

	AmapSubscription.refreshPlanned();

});

// Le tarif de l'adhésion change la cotisation de la somme. Celle d'une commande par date est sur le
// même écran que les cartes des tarifs, et le serveur la refait (`refreshPlanned()`).
document.delegateEventListener('change', '#subscription-form input[name="price"]', () => {

	AmapSubscription.refreshPlanned();

});

document.delegateEventListener('input', '#subscription-form input[name="number"]', () => {

	AmapSubscription.refresh();

});

document.delegateEventListener('change', '#subscription-product input[name="product"]', () => {

	AmapSubscription.refreshProductPlanned();

});

document.delegateEventListener('input', '#subscription-product input[name="number"]', () => {

	AmapSubscription.refreshProductPlanned();

});

document.delegateEventListener('input', '.amap-subscription-grid input[type="number"]', () => {

	AmapSubscription.refreshOrder();
	AmapSubscription.refreshOrderPlanned();

});

document.delegateEventListener('click', '.amap-subscription-grid-copy', function() {

	AmapSubscription.copyFirst(this);

});

/**
 * Le formulaire de plusieurs contrats : chaque section redemande son montant et son échéancier au
 * serveur à chaque geste qu'on y fait (`subscription:plannedSelection`), qui ne chiffre que le contrat
 * de la section et ne renvoie que ses deux nœuds.
 */
class AmapSubscriptionSelection {

	static refreshPlanned(section) {

		const form = section.closest('form');

		const body = new FormData(form);
		body.set('section', section.dataset.selectionContract);

		// Le serveur rend le total de l'envoi avec le montant frais de la section : il lui faut ceux des
		// autres, tels que leurs dernières réponses les ont écrits (`SubscriptionUi::getSelectionAmount()`).
		form.qsa('[data-selection-contract]', other => {
			const contract = other.dataset.selectionContract;
			body.set('amounts['+ contract +']', qs('#subscription-selection-'+ contract +'-amount').dataset.amount);
		});

		// La section en contexte : un refus s'y rattache à son champ et s'efface au geste suivant, et
		// le bouton d'envoi, hors de la section, reste actif. Une clé par section : chacune garde la
		// réponse à son dernier geste.
		new Ajax.Query(section)
			.latest('amap-subscription-'+ section.dataset.selectionContract)
			.url(form.dataset.planned)
			.body(body)
			.fetch();

	}

}

document.delegateEventListener('change', '#subscription-selection-form [data-selection-contract] input[type="radio"]', function() {

	AmapSubscriptionSelection.refreshPlanned(this.closest('[data-selection-contract]'));

});

document.delegateEventListener('input', '#subscription-selection-form [data-selection-contract] input[type="number"]', function() {

	AmapSubscriptionSelection.refreshPlanned(this.closest('[data-selection-contract]'));

});

// Le tarif de l'adhésion, hors des sections, change la cotisation de la somme de l'envoi : la réponse
// de n'importe quelle section la refait, et la première suffit.
document.delegateEventListener('change', '#subscription-selection-form input[name="price"]', function() {

	AmapSubscriptionSelection.refreshPlanned(this.form.qs('[data-selection-contract]'));

});

/**
 * Le bloc de la saison suivante (`SubscriptionUi::getContractsNext()`) : « M'inscrire » vaut pour les
 * lignes cochées, et la case du titre les coche ou les décoche toutes. Aucune ligne cochée, la porte
 * se ferme plutôt que d'envoyer un geste qui ne porterait sur rien. « Je ne reprends pas » vaut pour
 * toutes les lignes proposées et ne dépend pas des cases.
 */
class AmapSubscriptionContinuation {

	static refresh(form) {

		const rows = form.qsa('input[name="selection[]"]');
		const checked = Array.from(rows).filter(input => input.checked).length;

		const all = form.qs('[data-continuation-all]');

		if(all) {
			all.checked = (checked === rows.length);
			all.indeterminate = (checked > 0 && checked < rows.length);
		}

		const label = form.qs('[data-continuation-count]');

		if(checked === 0) {
			label.textContent = label.dataset.countNone;
		} else {
			label.textContent = (checked === 1 ? label.dataset.countOne : label.dataset.countMany).replace('{value}', checked);
		}

		form.qsa('[data-continuation-door]', door => door.classList.toggle('disabled', checked === 0));

	}

}

document.delegateEventListener('change', '#subscription-continuation [data-continuation-all]', function() {

	const form = this.closest('form');

	form.qsa('input[name="selection[]"]', input => input.checked = this.checked);

	AmapSubscriptionContinuation.refresh(form);

});

document.delegateEventListener('change', '#subscription-continuation input[name="selection[]"]', function() {

	AmapSubscriptionContinuation.refresh(this.closest('form'));

});
