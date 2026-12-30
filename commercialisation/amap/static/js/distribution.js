class AmapDistribution {

	/* Le panneau d'une date ne propose de prévenir que si le jour, le lieu ou le créneau n'est plus celui de l'ouverture */
	static changeMoved(form) {

		const changed = [...form.elements].some(field => ['deliveryDate', 'point', 'slotStart', 'slotEnd'].includes(field.name) && (
			field.type === 'radio' ? field.checked !== field.defaultChecked : field.value !== field.defaultValue
		));

		form.qs('[data-moved]', group => group.classList.toggle('hide', changed === false));

	}

	/**
	 * Le panneau du report redit ce que chaque adhérent reçoit le jour choisi, ou, au bureau, les dates du
	 * producteur choisi : le serveur le rend de nouveau pour ce choix, comme le panneau de l'arrêt
	 * (`AmapSubscription.refreshStop()`). Le champ porte l'adresse du panneau sans sa propre valeur. Le
	 * mot aux adhérents, déjà écrit, passe dans le panneau rendu de nouveau, que la lecture ne connait pas :
	 * dans sa zone de texte, ou dans le champ caché du panneau d'une livraison qui ne peut pas être
	 * reportée, d'où il revient au choix suivant.
	 */
	static async refreshPostpone(field) {

		const panelId = field.firstParent('.panel').id;
		const message = field.form.qs('[name="message"]')?.value ?? '';

		await new Ajax.Query(field.firstParent('form'))
			.url(field.dataset.url +'&'+ field.name +'='+ encodeURIComponent(field.value))
			.method('get')
			.fetch();

		const input = document.getElementById(panelId)?.qs('[name="message"]');

		if(input) {
			input.value = message;
		}

	}

	static changeSelection() {
		return Batch.changeSelection('#batch-distribution');
	}

	static hideSelection() {
		Batch.hideSelection('#batch-distribution');
		this.changeSelection();
	}

	/**
	 * Le calendrier se recompte au serveur quand la période ou le rythme change. « Modifier les dates » lui
	 * dit les cases cochées et l'état que la page a montré (`DistributionLib::getUpdateCalendar()`), car rien
	 * n'y est coché d'office.
	 *
	 * « Poser les dates » lui dit le rythme et les gestes du bureau, que le formulaire retient
	 * (`collectGestures()`) : une date décochée le reste à travers chaque rythme, une date en plus ne survit
	 * qu'à un changement de période (`keepExtra`), comme dans « Choisir les dates »
	 * (`refreshHolderCalendar()`). Un rythme choisi sur un calendrier sans aucune case cochée repart de toutes
	 * les dates (`isCleared()`).
	 */
	static refreshCollectionCalendar(form, keepExtra) {

		const query = new URLSearchParams();
		const isUpdate = (form.id === 'amap-distribution-update');

		query.append('amap', form.qs('[name="amap"]').value);
		query.append('periodStart', form.qs('[name="periodStart"]').value);
		query.append('periodEnd', form.qs('[name="periodEnd"]').value);

		if(isUpdate) {

			form.qsa('[name="dates[]"]:checked:not(:disabled)', field => query.append('dates[]', field.value));
			form.qsa('[name="datesActive[]"], [name="datesCanceled[]"]', field => query.append(field.name, field.value));

		} else {

			this.collectGestures(form);

			if(keepExtra === false) {

				form.collectionExtra.clear();

				if(this.isCleared(form, 'dates[]')) {
					form.collectionUnchecked.clear();
				}

			}

			query.append('datesFrequency', form.qs('[name="datesFrequency"]').value);
			form.collectionUnchecked.forEach(date => query.append('datesUnchecked[]', date));
			form.collectionExtra.forEach(date => query.append('datesExtra[]', date));

		}

		// Le formulaire en contexte place le refus de la période sous ses champs. Il ne se verrouille pas : un envoi cliqué
		// pendant le recompte serait perdu.
		const recount = new Ajax.Query(form).latest('amap-distribution-calendar');
		recount.locked = false;

		recount
			.url('/amap/distribution:'+ (isUpdate ? 'getUpdateCalendar' : 'getCollectionCalendar') +'?'+ query.toString())
			.method('get')
			.fetch()
			.then((json) => {

				const calendar = form.qs('#amap-distribution-calendar');

				// Une période refusée ne rend ni calendrier ni compte : le calendrier est masqué sans être retiré,
				// et ses cases décochées reviennent avec la période corrigée.
				calendar.classList.toggle('hide', json.calendar === undefined);

				if(json.calendar === undefined) {
					this.setCount(form, 0);
					return;
				}

				if(isUpdate === false) {
					this.renderRhythmCalendar(form, json.calendar);
					this.updateCount(form);
					return;
				}

				// Une case changée pendant que la requête était en vol n'y figurait pas : l'état du formulaire l'emporte
				const dates = this.getUnchecked(form);

				calendar.renderInner(json.calendar);

				calendar.qsa('[name="dates[]"]', field => {

					if(dates.has(field.value) === false || (field.disabled && field.checked)) {
						return;
					}

					if(field.disabled === false) {
						field.checked = (dates.get(field.value) === false);
					} else if(dates.get(field.value)) {
						field.dataset.unchecked = '1';
					} else {
						delete field.dataset.unchecked;
					}

				});

				this.updateCount(form);

			});

	}

	/**
	 * Le geste du bureau se lit sur l'écart entre une case et ce que le serveur a rendu (`defaultChecked`) :
	 * une case qu'il avait cochée et qui ne l'est plus a été décochée à la main, une case qu'il n'avait pas
	 * cochée et qui l'est a été ajoutée. Une case restée comme il l'a rendue ne dit rien, elle garde ce que
	 * le formulaire retenait d'elle. Une case relevée prend son état pour état rendu : le relevé d'après,
	 * fait sur le même calendrier quand la réponse arrive, ne redit que ce qui a changé entre les deux, et
	 * ne rend pas au formulaire une date en plus qu'un changement de rythme vient de lui retirer. Une case
	 * verrouillée n'est pas un geste.
	 *
	 * « Choisir les dates » lit le rythme sur une marque de ses cases (`refreshHolderCalendar()`,
	 * `data-rhythm`) ; le calendrier de « Poser les dates » est celui de la boutique, que le rythme d'une AMAP
	 * ne concerne pas, et l'état rendu en tient lieu.
	 */
	static collectGestures(form) {

		form.collectionUnchecked ??= new Set();
		form.collectionExtra ??= new Set();

		form.qsa('[name="dates[]"]:not(:disabled)', field => {

			if(field.checked === field.defaultChecked) {
				return;
			}

			if(field.checked) {
				form.collectionUnchecked.delete(field.value);
				form.collectionExtra.add(field.value);
			} else {
				form.collectionUnchecked.add(field.value);
				form.collectionExtra.delete(field.value);
			}

			field.defaultChecked = field.checked;

		});

	}

	// Une case changée pendant que la requête était en vol n'y figurait pas : elle est relevée avant que le
	// calendrier soit redessiné, puis reposée avec les autres gestes.
	static renderRhythmCalendar(form, html) {

		this.collectGestures(form);

		form.qs('#amap-distribution-calendar').renderInner(html);

		form.qsa('#amap-distribution-calendar [name="dates[]"]:not(:disabled)', field => {

			if(form.collectionUnchecked.has(field.value)) {
				field.checked = false;
			} else if(form.collectionExtra.has(field.value)) {
				field.checked = true;
			}

		});

	}

	// Une date verrouillée parce que ses commandes sont fermées garde dans data-unchecked la trace d'un décochage antérieur
	static getUnchecked(form) {

		const dates = new Map();

		form.qsa('[name="dates[]"]', field => {

			if(field.disabled && field.checked) {
				return;
			}

			dates.set(field.value, field.disabled ? (field.dataset.unchecked === '1') : (field.checked === false));

		});

		return dates;

	}

	// « Modifier les dates » compte les dates que la période aura, verrouillées comprises, comme le serveur
	static updateCount(form) {
		this.setCount(form, form.qsa((form.id === 'amap-distribution-update') ? '[name="dates[]"]:checked' : '[name="dates[]"]:checked:not(:disabled)').length);
	}

	// Le titre du calendrier compte les mêmes dates que le bouton (`shop\DateUi::getCollectionCalendar()`)
	static setCount(form, count) {

		[form.qs('[type="submit"]'), form.qs('#shop-date-calendar-count')].forEach(node => {

			// Le bouton de « Modifier les dates » enregistre sans compter
			if(node === null || node.dataset.labelSingular === undefined) {
				return;
			}

			// Un bouton qui a un libellé sans nombre ne propose pas de créer zéro date (`DistributionUi::createCollection()`)
			if(node.dataset.labelNone !== undefined) {

				node.disabled = (count === 0);

				if(count === 0) {
					node.innerHTML = node.dataset.labelNone;
					return;
				}

			}

			node.innerHTML = ((count > 1) ? node.dataset.labelPlural : node.dataset.labelSingular).replace('{value}', count);

		});

	}

	/**
	 * Aucune date cochée parmi celles qu'on peut encore changer : le geste de « Tout décocher », qui recommence
	 * le choix. Les dates décochées une à une sont retenues d'un rythme à l'autre, et les retenir toutes
	 * laisserait vide chaque rythme choisi ensuite.
	 */
	static isCleared(form, name) {
		return (form.qs('[name="'+ name +'"]:checked:not(:disabled)') === null);
	}

	/**
	 * Le calendrier d'un producteur se recompte au serveur, qui seul connaît le calendrier de l'AMAP sur
	 * lequel tombe le rythme. Une date du rythme décochée le reste, comme dans « Plusieurs dates » d'une
	 * boutique, y compris à travers un rythme qui ne la contient pas : le formulaire retient les dates
	 * décochées (`holderUnchecked`) jusqu'à ce que le bureau les coche. Une date en plus ne survit qu'à
	 * un changement de période (`keepExtra`) : un autre rythme redessine ce qui se livre, et garder les
	 * dates cochées hors de l'ancien le noierait. Un rythme choisi sur un calendrier sans aucune case
	 * cochée repart de toutes les dates (`isCleared()`).
	 *
	 * Une période refusée ne rend que son erreur, posée à la place du calendrier : celui-ci est masqué
	 * sans être retiré, et ses cases reviennent avec les gestes du bureau une fois la période corrigée.
	 *
	 * Une requête à la fois, comme les montants d'une souscription (`AmapSubscription.queryPlanned()`) :
	 * un geste fait pendant qu'une réponse est attendue en relance une seule à son retour, sur l'état
	 * du formulaire à ce moment-là. Une réponse périmée ne peut donc rien poser après la plus récente,
	 * ni calendrier ni refus. Le refus d'une période se pose dans le formulaire avant que la promesse
	 * ne rende la main : un numéro de séquence relu au retour laissait « La période dépasse deux ans »
	 * d'une frappe d'année sous une période valide.
	 */
	static refreshHolderCalendar(form, keepExtra) {

		if(form.holderCalendarPending) {
			// Un changement de rythme fait oublier les dates en plus, et l'emporte sur les changements de
			// période qu'il rejoint dans la relance.
			form.holderCalendarStale = (form.holderCalendarStale ?? true) && keepExtra;
			return;
		}

		form.holderCalendarPending = true;

		const query = new URLSearchParams();

		query.append('id', form.qs('[name="id"]').value);
		query.append('datesFrequency', form.qs('[name="datesFrequency"]').value);
		query.append('datesStartAt', form.qs('[name="datesStartAt"]').value);
		query.append('datesEndAt', form.qs('[name="datesEndAt"]').value);

		form.holderUnchecked ??= new Set();

		form.qsa('[name="distributions[]"]:not(:disabled)', field => {

			if(field.checked) {
				form.holderUnchecked.delete(field.value);
			} else if(field.dataset.rhythm === '1') {
				form.holderUnchecked.add(field.value);
			}

			if(keepExtra && field.dataset.rhythm !== '1' && field.checked) {
				query.append('distributionsExtra[]', field.value);
			}

		});

		if(keepExtra === false && this.isCleared(form, 'distributions[]')) {
			form.holderUnchecked.clear();
		}

		form.holderUnchecked.forEach(value => query.append('distributionsUnchecked[]', value));

		const settle = () => {

			form.holderCalendarPending = false;

			if((form.holderCalendarStale ?? null) !== null) {

				const keepExtraStale = form.holderCalendarStale;
				form.holderCalendarStale = null;

				AmapDistribution.refreshHolderCalendar(form, keepExtraStale);

			}

		};

		// Le formulaire en contexte place le refus de la période sous le calendrier. Le verrou porte le
		// nom du calendrier : les boutons d'envoi du formulaire restent à son seul verrou d'envoi.
		new Ajax.Query(form)
			.lockAs('calendar')
			.url('/amap/producer:getDatesCalendar?'+ query.toString())
			.method('get')
			.fetch()
			.then((json) => {

				// Une relance attend : cette réponse est déjà périmée, la suivante pose le calendrier.
				if((form.holderCalendarStale ?? null) === null) {

					const calendar = form.qs('#amap-producer-holder-calendar');

					calendar.classList.toggle('hide', json.calendar === undefined);

					if(json.calendar !== undefined) {
						calendar.renderInner(json.calendar);
					}

				}

				settle();

			}, settle);

	}

	/**
	 * Une année se tape chiffre par chiffre, et chaque frappe change la date : « 0002 », « 0020 »,
	 * « 0202 ». Le calendrier attend la quatrième, sans quoi chaque frappe demandait une période que le
	 * serveur refuse, et la date entière arrivait après trois refus.
	 */
	static isDateTyped(field) {

		return (field.value === '' || parseInt(field.value, 10) >= 1000);

	}

	// Le titre du calendrier compte les dates cochées, verrouillées comprises, comme `DistributionHolderLib::getHolderCalendar()`
	static updateHolderCount(form) {

		const node = form.qs('#amap-producer-holder-count');
		const count = form.qsa('[name="distributions[]"]:checked').length;

		if(count === 0) {
			node.innerHTML = node.dataset.labelNone;
			return;
		}

		node.innerHTML = ((count > 1) ? node.dataset.labelPlural : node.dataset.labelSingular).replace('{value}', count);

	}

	/**
	 * « Cocher les mardis » (`DistributionUi::getCheckWeekdays()`) coche les dates d'un jour et laisse les autres. Une
	 * date annulée de « Modifier les dates » reste annulée : la cocher la rétablirait. Le titre et le bouton se
	 * recomptent ici, le geste n'émettant pas `change`.
	 */
	static checkWeekday(link) {

		const form = link.firstParent('form');
		const weekday = parseInt(link.dataset.checkWeekday);
		const datesCanceled = new Set();

		form.qsa('[name="datesCanceled[]"]', field => datesCanceled.add(field.value));

		form.qsa('[name="dates[]"], [name="distributions[]"]', field => {

			const weekdayField = (field.dataset.weekday === undefined) ? (new Date(field.value +'T12:00:00').getDay() || 7) : parseInt(field.dataset.weekday);

			if(field.disabled === false && weekdayField === weekday && datesCanceled.has(field.value) === false) {
				field.checked = true;
			}

		});

		if(form.matches('#amap-producer-holder')) {
			this.updateHolderCount(form);
		} else if(form.dataset.calendarUrl !== undefined) {
			AmapContract.updateCalendarCount(form);
		} else {
			this.updateCount(form);
		}

	}

	// « Tout cocher / Tout décocher » (`shop\DateUi::getCalendarCheckAll()`) laisse les dates verrouillées
	// comme elles sont (`CheckboxField.check()`), et recompte le titre : le geste n'émet pas `change`.
	// Le formulaire d'un producteur porte un champ `id`, que `form.id` rendrait à la place de l'attribut.
	static checkCalendar(link) {

		const form = link.firstParent('form');

		CheckboxField.check(link, link.dataset.checkAll, (link.dataset.checked === '1'));

		if(form.matches('#amap-producer-holder')) {
			this.updateHolderCount(form);
		} else {
			this.updateCount(form);
		}

	}

}

/**
 * Prendre plusieurs dates en glissant la souris sur « Choisir les dates » d'un producteur, « Poser les
 * dates » et « Modifier les dates », par le geste des semaines d'une composition
 * (`ToolboxCompositionWeeks`). La date où la souris s'appuie dit si le geste coche ou décoche, et toutes
 * celles jusqu'à la date sous la souris, d'un mois à l'autre, prennent cet état. Revenir en arrière rend
 * aux dates quittées l'état d'avant le geste.
 *
 * Une date verrouillée ou barrée se traverse sans changer.
 *
 * Un clic sans mouvement reste le clic natif de la case. Au toucher, le doigt qui glisse fait défiler la
 * page : seul le tap prend une date.
 */
class AmapDistributionDrag {

	static CALENDARS = '#amap-producer-holder .util-date, #amap-distribution-create .util-date, #amap-distribution-update .util-date';

	static drag = null;
	static suppressClick = false;

	static start(day, event) {

		if(event.pointerType !== 'mouse' || event.button !== 0) {
			return;
		}

		// Par les cases et non par les dates : une date barrée n'en a pas (`DistributionUi::getHolderCalendar()`)
		const fields = new Map(
			[...day.firstParent('form').qsa('.util-date input[type="checkbox"]:not(:disabled)')]
				.map(field => [field.closest('.util-date'), field])
		);

		if(fields.has(day) === false) {
			return;
		}

		this.drag = {
			fields: fields,
			days: [...fields.keys()],
			start: day,
			current: day,
			touched: [],
			before: new Map([...fields].map(([node, field]) => [node, field.checked])),
			checked: (fields.get(day).checked === false),
			moved: false
		};

	}

	static move(event) {

		const drag = this.drag;

		if(drag === null) {
			return;
		}

		// Le relâché peut ne pas arriver à la page, qui a cédé la souris à un menu du navigateur : sans bouton
		// appuyé, le geste est fini, et le survol ne prend plus de date.
		if(event.buttons === 0) {
			this.drag = null;
			return;
		}

		const day = document.elementFromPoint(event.clientX, event.clientY)?.closest('.util-date');

		if(day === drag.current || drag.fields.has(day) === false) {
			return;
		}

		drag.moved = true;
		drag.current = day;

		const from = drag.days.indexOf(drag.start);
		const to = drag.days.indexOf(day);
		const range = drag.days.slice(Math.min(from, to), Math.max(from, to) + 1);

		drag.touched
			.filter(touched => range.includes(touched) === false)
			.forEach(touched => this.check(drag.fields.get(touched), drag.before.get(touched)));

		range.forEach(touched => this.check(drag.fields.get(touched), drag.checked));
		drag.touched = range;

	}

	// La case change comme sous un clic : l'écouteur de `change` recompte le titre
	static check(field, checked) {

		if(field.checked === checked) {
			return;
		}

		field.checked = checked;
		field.dispatchEvent(new Event('input', {bubbles: true}));
		field.dispatchEvent(new Event('change', {bubbles: true}));

	}

	// Le navigateur émet le clic sur l'ancêtre commun de l'appui et du relâché : il ne tombe sur une date que
	// si le geste revient finir sur celle où il a commencé, et sa case serait basculée une fois de trop.
	static end(event) {

		const drag = this.drag;

		if(drag === null) {
			return;
		}

		this.drag = null;
		this.suppressClick = (drag.moved && event.type === 'pointerup' && drag.start.contains(event.target));

	}

	static click(event) {

		if(this.suppressClick) {
			this.suppressClick = false;
			event.preventDefault();
		}

	}

}

document.delegateEventListener('pointerdown', AmapDistributionDrag.CALENDARS, e => AmapDistributionDrag.start(e.delegateTarget, e));
document.delegateEventListener('click', AmapDistributionDrag.CALENDARS, e => AmapDistributionDrag.click(e));

document.addEventListener('pointermove', e => AmapDistributionDrag.move(e));
document.addEventListener('pointerup', e => AmapDistributionDrag.end(e));
document.addEventListener('pointercancel', e => AmapDistributionDrag.end(e));

document.delegateEventListener('change', '#amap-distribution-create [name="periodStart"], #amap-distribution-create [name="periodEnd"], #amap-distribution-update [name="periodStart"], #amap-distribution-update [name="periodEnd"]', e => {

	AmapDistribution.refreshCollectionCalendar(e.delegateTarget.firstParent('form'), true);

});

document.delegateEventListener('change', '#amap-distribution-create [name="datesFrequency"]', e => {

	AmapDistribution.refreshCollectionCalendar(e.delegateTarget.firstParent('form'), false);

});

document.delegateEventListener('change', '#amap-distribution-create [name="dates[]"], #amap-distribution-update [name="dates[]"]', e => {

	AmapDistribution.updateCount(e.delegateTarget.firstParent('form'));

});

document.delegateEventListener('change', '#amap-producer-holder [name="datesFrequency"]', e => {

	AmapDistribution.refreshHolderCalendar(e.delegateTarget.firstParent('form'), false);

});

document.delegateEventListener('change', '#amap-producer-holder [name="datesStartAt"], #amap-producer-holder [name="datesEndAt"]', e => {

	if(AmapDistribution.isDateTyped(e.delegateTarget) === false) {
		return;
	}

	AmapDistribution.refreshHolderCalendar(e.delegateTarget.firstParent('form'), true);

});

document.delegateEventListener('change', '#amap-producer-holder [name="distributions[]"]', e => {

	AmapDistribution.updateHolderCount(e.delegateTarget.firstParent('form'));

});

document.delegateEventListener('click', '#amap-distribution-create [data-check-all], #amap-producer-holder [data-check-all]', e => {

	AmapDistribution.checkCalendar(e.delegateTarget);

});

document.delegateEventListener('click', '[data-check-weekday]', e => {

	AmapDistribution.checkWeekday(e.delegateTarget);

});
