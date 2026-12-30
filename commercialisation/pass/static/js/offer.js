/**
 * Les champs d'une offre, dans « Nouvelle offre » (`PassOfferTunnel`) et dans le panneau « Modifier l'offre »
 * (`OfferUi::update()`). La forme choisie montre ses champs, « Personnaliser » dessine la grille des dates de la période,
 * et le prix suit la valeur du contenu à la création seulement, tant qu'on n'en a pas écrit un autre.
 */
class PassOfferForm {

	static render(form, priceFollows) {

		const type = form.qs('input[name="type"]:checked');

		// Livraisons figées du panneau : seul le contenu se calcule
		if(form.qs('select[name="frequency"]') !== null) {

			const count = (type?.value === 'count');
			const custom = (form.qs('select[name="frequency"]').value === '');

			form.qs('.pass-tunnel-dates').classList.toggle('hide', count);
			form.qs('.pass-tunnel-weekday').classList.toggle('hide', custom);
			form.qs('.pass-tunnel-starts').classList.toggle('hide', custom);
			form.qs('.pass-tunnel-custom').classList.toggle('hide', count || custom === false);

			if(count === false && custom) {
				this.renderDates(form);
			}

		}

		// La recharge de la cagnotte ne vaut que pour une offre réglée par elle, et n'existe pas quand le mode est figé
		const isWallet = (form.qs('input[name="paymentMode"]:checked')?.value === 'wallet');
		const wallet = form.qs('[data-wrapper="walletOnline"]');

		if(wallet !== null) {
			wallet.classList.toggle('hide', isWallet === false);
		}

		this.renderShops(form, isWallet);

		this.renderProducts(form, priceFollows);

		// Après le contenu, dont le prix peut suivre la valeur
		this.renderPayments(form, isWallet);

	}

	// Une offre réglée par la cagnotte ne se vend pas en ligne (`Offer::shops.wallet`) : ses cases se cachent et ne postent
	// plus rien, et la raison les remplace. Une case que le serveur a éteinte, pour une boutique qui ne peut pas vendre
	// l'offre, le reste au retour à un règlement en une ou plusieurs fois. Les coordonnées bancaires qui manquent, que le
	// serveur ne rend qu'alors, ne regardent que les boutiques cochées qui proposent le virement.
	static renderShops(form, isWallet) {

		const shops = form.qs('.pass-tunnel-shops');

		if(shops === null) {
			return;
		}

		shops.classList.toggle('hide', isWallet);
		form.qs('.pass-tunnel-shops-wallet').classList.toggle('hide', isWallet === false);

		shops.qsa('input[type="checkbox"]', checkbox => {

			if(isWallet && checkbox.disabled === false) {
				checkbox.disabled = true;
				checkbox.dataset.walletDisabled = '1';
			} else if(isWallet === false && checkbox.dataset.walletDisabled !== undefined) {
				checkbox.disabled = false;
				delete checkbox.dataset.walletDisabled;
			}

		});

		const account = form.qs('[data-wrapper="transferAccount"]');

		if(account !== null) {
			account.classList.toggle('hide', isWallet || shops.qs('input[data-transfer]:checked') === null);
		}

	}

	// Le nombre de livraisons saisi, ou celui de l'offre quand il est figé
	static getDeliveries(form) {

		const input = form.qs('input[name="deliveries"]');

		return parseInt(input === null ? form.dataset.deliveries : input.value) || 0;

	}

	/**
	 * Les nombres d'échéances que les livraisons et le prix permettent (`PaymentLib::getMax()`), puis ce que vaut chaque
	 * échéance et quand elle tombe, comme la souscription les écrira (`PaymentLib::build()`). Une offre déjà souscrite et
	 * réglée par la cagnotte n'a pas ce champ.
	 */
	static renderPayments(form, isWallet) {

		const select = form.qs('select[name="payments"]');

		if(select === null) {
			return;
		}

		form.qs('[data-wrapper="payments"]').classList.toggle('hide', isWallet);

		const deliveries = this.getDeliveries(form);
		const cents = Math.round((parseFloat(form.qs('input[name="price"]').value) || 0) * 100);

		const payments = this.renderPaymentsNumber(select, Math.max(1, Math.min(deliveries, cents || deliveries)));

		const info = form.qs('.pass-tunnel-payments');

		// Vide, la ligne garderait le filet que `form.css` pose à gauche d'une info sous un champ
		info.textContent = (cents > 0 && deliveries > 0) ? this.getPaymentsText(form, JSON.parse(info.dataset.formats), payments, deliveries, cents) : '';
		info.classList.toggle('hide', info.textContent === '');

		// En boutique, la carte paie tout l'abonnement en une fois
		form.qsa('.pass-tunnel-card-several', node => node.classList.toggle('hide', payments === 1));

	}

	// Le nombre choisi se retrouve après une saisie qui n'en permettait qu'un plus petit : « 12 » livraisons s'écrit en
	// passant par « 1 »
	static renderPaymentsNumber(select, max) {

		if(select.value !== select.dataset.shown) {
			select.dataset.chosen = select.value;
		}

		const options = Array.from(select.options);

		options.forEach((option, position) => {
			option.hidden = (position >= max);
			option.disabled = (position >= max);
		});

		const payments = Math.min(parseInt(select.dataset.chosen), max, options.length);

		select.value = String(payments);
		select.dataset.shown = select.value;

		return payments;

	}

	static getPaymentsText(form, formats, payments, deliveries, cents) {

		const isCount = ((form.qs('input[name="type"]:checked')?.value ?? form.dataset.type) === 'count');

		if(payments === 1) {
			return isCount ? '' : formats.once.replace('{amount}', this.getMoney(cents / 100));
		}

		// La dernière échéance prend le reste du découpage au centime
		const amount = Math.floor(cents / payments);
		const isEqual = (amount * payments === cents);

		let format;

		if(isCount) {
			format = isEqual ? formats.monthlyEqual : formats.monthlyAbout;
		} else {
			format = isEqual ? formats.equal : formats.about;
		}

		const ranks = Array.from({length: payments}, (_, position) => Math.floor(position * deliveries / payments) + 1)
			.map(rank => (rank === 1) ? formats.rankFirst : formats.rank.replace('{rank}', rank));

		const last = ranks.pop();

		return format
			.replace('{number}', payments)
			.replace('{amount}', this.getMoney(amount / 100))
			.replace('{ranks}', ranks.join(', '))
			.replace('{last}', last);

	}

	static getMoney(value) {
		return visibleThousands(new Intl.NumberFormat(document.documentElement.lang || 'fr', {style: 'currency', currency: 'EUR'}).format(value));
	}

	static renderDates(form) {

		const grid = form.qs('.pass-tunnel-dates-grid');

		const start = form.qs('input[name="periodStart"]').value;
		const end = form.qs('input[name="periodEnd"]').value;
		const weekdays = Array.from(form.qsa('input[name="periodWeekdays[]"]:checked')).map(node => parseInt(node.value));

		// La grille ne se redessine que sur un changement de période ou de jours : une date cochée émet aussi `input`,
		// que le délégué de `MainOnboarding` rend, et la redessiner ferait perdre le focus de la case
		const period = start +'|'+ end +'|'+ weekdays.join(',');

		if(grid.dataset.period === period) {
			this.renderDatesCount(form);
			return;
		}

		// La première fois, les dates de l'offre que le panneau « Modifier » ouvre
		const checked = (grid.dataset.period === undefined) ?
			JSON.parse(grid.dataset.checked || '[]') :
			Array.from(grid.qsa('input:checked')).map(node => node.value);

		grid.dataset.period = period;

		const months = {};

		if(start && end && start <= end) {

			for(let day = new Date(start + 'T12:00:00Z'), limit = 0; day.toISOString().slice(0, 10) <= end && limit < 366; day.setUTCDate(day.getUTCDate() + 1), limit++) {

				const weekday = (day.getUTCDay() + 6) % 7 + 1;

				if(weekdays.includes(weekday)) {
					const date = day.toISOString().slice(0, 10);
					(months[date.slice(0, 7)] ??= []).push(date);
				}

			}

		}

		const formatMonth = new Intl.DateTimeFormat(document.documentElement.lang || 'fr', {month: 'long', year: 'numeric', timeZone: 'UTC'});
		const formatDay = new Intl.DateTimeFormat(document.documentElement.lang || 'fr', {weekday: 'short', day: 'numeric', timeZone: 'UTC'});

		let html = '';

		Object.keys(months).forEach(month => {

			html += '<div class="util-dates-month"><div class="util-label mb-1">'+ formatMonth.format(new Date(month + '-01T12:00:00Z')) +'</div><div class="util-dates-grid">';

			months[month].forEach(date => {
				html += '<label class="util-date field-checkbox"><input name="dates[]" value="'+ date +'" type="checkbox"'+ (checked.includes(date) ? ' checked="checked"' : '') +'><b>'+ formatDay.format(new Date(date + 'T12:00:00Z')) +'</b></label>';
			});

			html += '</div></div>';

		});

		grid.innerHTML = html;

		this.renderDatesCount(form);

	}

	static renderDatesCount(form) {

		const title = form.qs('.pass-tunnel-dates-count');

		const chosen = form.qsa('.pass-tunnel-dates-grid input:checked').length;
		const total = this.getDeliveries(form);

		title.textContent = (chosen > 1 ? title.dataset.formatMany : title.dataset.formatOne)
			.replace('{value}', chosen)
			.replace('{total}', total);

	}

	static renderProducts(form, priceFollows) {

		let value = 0;

		form.qsa('.pass-tunnel-products input[name="products[]"]', checkbox => {

			const number = form.qs('input[name="number['+ checkbox.value +']"]');

			number.disabled = (checkbox.checked === false);

			if(checkbox.checked && number.value === '') {
				number.value = 1;
			}

			if(checkbox.checked) {
				value += (parseFloat(number.dataset.price) || 0) * (parseFloat(number.value) || 0);
			}

		});

		const deliveries = this.getDeliveries(form);
		const total = Math.round(value * deliveries * 100) / 100;

		const info = form.qs('.pass-tunnel-value');

		if(info === null) {
			return;
		}

		// Vide, la ligne garderait le filet que `form.css` pose à gauche d'une info sous un champ
		info.textContent = (value > 0) ? info.dataset.format.replace('{value}', this.getMoney(total)).replace('{deliveries}', deliveries) : '';
		info.classList.toggle('hide', value <= 0);

		const price = form.qs('input[name="price"]');

		// Le délégué de `MainOnboarding` rend à chaque frappe, y compris dans le prix qu'on écrit.
		if(priceFollows && document.activeElement !== price) {
			price.value = (value > 0) ? total.toFixed(2) : '';
		}

	}

}

/**
 * « Nouvelle offre » en deux marches (`OfferUi::create()`), sur les champs de `PassOfferForm`.
 */
class PassOfferTunnel extends MainOnboarding {

	static autocompleteClosed = true;

	static priceTyped = false;

	static init() {

		this.priceTyped = false;

		this.render();

	}

	static renderPreview() {
		this.render();
	}

	static render() {

		PassOfferForm.render(this.form, this.priceTyped === false);

		// Le refus du nombre de dates tombe de lui-même sur une date cochée (form.js), pas sur le nombre de livraisons,
		// qui se saisit hors de leur groupe : il tombe aussi quand ce nombre rejoint celui des dates cochées. Un autre
		// refus des dates, celui d'une date passée par exemple, reste vrai et reste affiché.
		const dates = this.root.qs('[data-wrapper="dates"].form-error-wrapper');

		if(
			dates === null ||
			dates.qs('p.form-error-message')?.textContent !== dates.dataset.countError ||
			this.hasDatesCount(dates) === false
		) {
			return;
		}

		Lime.Alert.hideErrors(dates);

	}

	// Un refus marque le formulaire entier (`form-error`), et le halo passerait sur « Créer l'offre » même quand un autre
	// choix a caché le groupe refusé, qu'aucune saisie ne relève plus : il s'efface au changement de marche, comme dans
	// l'aide comptable (`accountingHelp.js`).
	static onStep(step) {
		this.form.classList.remove('form-error');
	}

	static hasDatesCount(dates) {
		return dates.qsa('input[name="dates[]"]:checked').length === PassOfferForm.getDeliveries(this.form);
	}

	// Les dates d'un `input[type="date"]` s'écrivent AAAA-MM-JJ, qui se comparent comme des chaînes
	static hasStartsOrder(starts) {

		const start = starts.qs('input[name="startsStartAt"]').value;
		const end = starts.qs('input[name="startsEndAt"]').value;

		return (start === '' || end === '' || end >= start);

	}

	// « Continuer » s'arrête sur un champ invalide de la marche, qui dit ce qui ne va pas. Un champ que le type
	// d'abonnement cache ne peut rien dire, et ne retient pas la marche.
	static next() {

		const field = Array.from(this.root.qsa('.onboarding-step.is-current :is(input, select, textarea):invalid'))
			.find(field => field.offsetParent !== null);

		if(field) {
			field.reportValidity();
			return;
		}

		// Les dates cochées de « Personnaliser » n'ont pas de champ qui puisse être invalide : leur nombre se compare à
		// celui des livraisons, et le refus prend le message et la place que l'envoi lui donnerait (`Offer::dates.count`).
		const dates = this.root.qs('.onboarding-step.is-current [data-wrapper="dates"]');

		if(
			dates !== null &&
			dates.offsetParent !== null &&
			this.hasDatesCount(dates) === false
		) {
			Lime.Alert.showErrors(this.form, [['dates.count', dates.dataset.countError, 'dates']]);
			return;
		}

		// La période de la première livraison d'une offre à rythme se juge de même, une fin avant le début refusée avec
		// le message de l'envoi (`Offer::startsEndAt.order`). Le refus tombe à la saisie suivante dans le groupe (form.js).
		const starts = this.root.qs('.onboarding-step.is-current .pass-tunnel-starts');

		if(
			starts !== null &&
			starts.offsetParent !== null &&
			this.hasStartsOrder(starts) === false
		) {
			Lime.Alert.showErrors(this.form, [['startsEndAt.order', starts.dataset.orderError, 'startsEndAt']]);
			return;
		}

		super.next();

	}

}

/*
 * Passé la première marche, la flèche de retour du titre ramène à la marche d'avant, la saisie gardée : le tunnel tient
 * dans un seul formulaire, que la console perdrait. La flèche est le lien nu de `DesignUi::getPageHeader()`, et le
 * délégué des liens de `ajax.js` écoute en capture sur `document` : l'écoute en capture sur `window` passe avant lui.
 */
window.addEventListener('click', e => {

	const link = (e.target instanceof Element) ? e.target.closest('.util-page-header-back[href]') : null;
	const tunnel = MainOnboarding.current;

	if(
		link === null ||
		e.ctrlKey ||
		e.metaKey ||
		tunnel !== PassOfferTunnel ||
		tunnel.root.isConnected === false ||
		tunnel.step <= 1
	) {
		return;
	}

	e.preventDefault();
	e.stopPropagation();

	tunnel.back();

}, true);

document.delegateEventListener('change', '.pass-tunnel form :is(input, select)', function(e) {

	const onboarding = MainOnboarding.of(this);

	if(onboarding === null) {
		return;
	}

	onboarding.render();

});

document.delegateEventListener('change', 'form.pass-offer-update :is(input, select)', function(e) {
	PassOfferForm.render(this.firstParent('form'), false);
});

document.delegateEventListener('input', 'form.pass-offer-update .pass-tunnel-products input', function(e) {
	PassOfferForm.render(this.firstParent('form'), false);
});

document.delegateEventListener('input', '.pass-tunnel input[name="price"]', function(e) {

	const onboarding = MainOnboarding.of(this);

	if(onboarding !== null) {
		onboarding.priceTyped = (this.value !== '');
	}

});

// Un produit choisi par la recherche du contenu prend un rang coché, que le serveur rend (`offer:addProduct`). Un produit
// déjà ajouté n'en reçoit pas un second : son rang se recoche.
document.delegateEventListener('autocompleteSelect', '#pass-tunnel-product', function(e) {

	e.detail.input.value = '';

	if(e.detail.value === '') {
		return;
	}

	const form = this.firstParent('form');
	const product = parseInt(e.detail.value);
	const row = form.qs('.pass-tunnel-product[data-product="'+ product +'"]');

	if(row !== null) {
		const checkbox = row.qs('input[name="products[]"]');
		checkbox.checked = true;
		checkbox.dispatchEvent(new Event('change', {bubbles: true}));
		return;
	}

	const body = {
		structure: form.qs('[name="structure"]').value,
		product: product
	};

	// Le panneau « Modifier l'offre » poste l'offre, qui garde la route comme son enregistrement
	const offer = form.qs('[name="id"]');

	if(offer !== null) {
		body.id = offer.value;
	}

	new Ajax.Query(form)
		.url('/pass/offer:addProduct')
		.body(body)
		.fetch()
		.then(() => {

			const onboarding = MainOnboarding.of(form);

			if(onboarding === null) {
				PassOfferForm.render(form, false);
			} else {
				onboarding.render();
			}

		});

});
