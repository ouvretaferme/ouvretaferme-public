class AmapContractPayment {

	/**
	 * Ajoute une date vide aux échéances du contrat, clonée du gabarit que le champ porte.
	 *
	 * Le champ se nomme `paymentDates[]`, sans index : l'ordre des lignes ne compte pas, l'étape
	 * `sort` de `Contract::properties()` range les dates à l'écriture.
	 */
	static addLine() {

		const lines = qs('#amap-contract-payment-lines');
		const template = qs('#amap-contract-payment-template');

		if(lines === null || template === null) {
			return;
		}

		lines.insertAdjacentHTML('beforeend', template.innerHTML);

		this.refresh();

		lines.lastElementChild.qs('input[type="date"]').focus();

	}

	/**
	 * Remplace les lignes par la première distribution de chaque mois, que la page a posées sur le
	 * bouton (`ContractLib::getPaymentDatesMonthly()`). Les lignes restent modifiables.
	 */
	static fillMonthly(button) {

		const lines = qs('#amap-contract-payment-lines');
		const template = qs('#amap-contract-payment-template');

		if(lines === null || template === null) {
			return;
		}

		lines.innerHTML = '';

		button.dataset.dates.split(',').forEach(date => {
			lines.insertAdjacentHTML('beforeend', template.innerHTML);
			lines.lastElementChild.qs('input[type="date"]').value = date;
		});

		this.refresh();

	}

	static removeLine(button) {

		button.firstParent('.amap-contract-payment-line').remove();

		this.refresh();

	}

	/**
	 * Une échéance se pose dans la période, une par distribution au plus : sans distribution ni date déjà
	 * posée, le champ n'aurait ni ligne ni bouton (`ContractUi::getPaymentDatesField()`).
	 */
	static acceptsDates(form) {

		const button = form.qs('#amap-contract-payment-add');

		return (button !== null && (parseInt(button.dataset.limit) > 0 || form.qsa('.amap-contract-payment-line').length > 0));

	}

	/**
	 * Sous le calendrier de la marche « La période », le plafond et les dates de « Une échéance par
	 * mois » suivent les distributions cochées, que rien n'a encore écrites. Les cases sont rangées par
	 * date : la première à venir d'un mois est celle qui suit une case d'un autre mois.
	 */
	static refreshDates(form) {

		const dates = Array.from(form.qsa('[name="distributions[]"]:checked')).map(input => input.dataset.date);
		const button = form.qs('#amap-contract-payment-monthly');
		const monthly = dates
			.filter(date => date >= button.dataset.today)
			.filter((date, position, upcoming) => position === 0 || date.slice(0, 7) !== upcoming[position - 1].slice(0, 7));

		form.qs('#amap-contract-payment-add').dataset.limit = dates.length;

		button.dataset.dates = monthly.join(',');
		button.classList.toggle('hide', monthly.length === 0);

		form.qs('[data-wrapper="paymentDates"]').classList.toggle('hide', this.acceptsDates(form) === false);

		this.refresh();

	}

	/**
	 * Le plafond des lignes est celui du serveur (étape `tooMany`), qui refuse de toute façon ce qui le
	 * dépasse. Les nombres de règlements suivent les dates posées : un nombre qui les dépasse est caché
	 * tant qu'il n'est pas coché, l'étape `range` le refuserait. Coché, il reste en vue, parce qu'une
	 * case cachée est postée quand même et que le refus porterait sur un nombre que le producteur ne
	 * voit plus. La ligne sous les nombres donne les dates de chaque nombre coché.
	 *
	 * Décocher un nombre ne le cache pas tout de suite (`hideCounts` à faux) : les pastilles suivantes
	 * glisseraient sous le curseur, et le clic suivant décocherait la voisine. Il se cache au prochain
	 * changement des dates.
	 */
	static refresh(hideCounts = true) {

		const button = qs('#amap-contract-payment-add');

		if(button === null) {
			return;
		}

		button.classList.toggle('hide', qsa('.amap-contract-payment-line').length >= parseInt(button.dataset.limit));

		const counts = qs('#amap-contract-payment-counts');

		if(counts === null) {
			return;
		}

		const dates = Array.from(qsa('.amap-contract-payment-line input[type="date"]'))
			.map(input => input.value)
			.filter(date => date !== '')
			.sort();

		counts.qsa('input[name="paymentCounts[]"]', input => {

			const hidden = (parseInt(input.value) > Math.max(1, dates.length) && input.checked === false);

			if(hidden === false || hideCounts) {
				input.firstParent('label').classList.toggle('hide', hidden);
			}

		});

		const byCount = qs('#amap-contract-payment-by-count');

		if(byCount === null) {
			return;
		}

		const numeric = (date) => date.split('-').reverse().join('/');

		byCount.qsa('[data-count]', node => {

			const count = parseInt(node.dataset.count);
			const input = counts.qs('input[name="paymentCounts[]"][value="'+ count +'"]');
			const visible = (input !== null && input.checked && count <= dates.length);

			node.classList.toggle('hide', visible === false);

			if(visible) {

				const shown = dates.slice(0, count).map(numeric);

				node.qs('.amap-contract-payment-count-dates').textContent = (shown.length === 1)
					? shown[0]
					: byCount.dataset.and.replace('{list}', shown.slice(0, -1).join(', ')).replace('{last}', shown[shown.length - 1]);

			}

		});

	}

	/**
	 * Les champs que le mode demande, comme les groupes du describer les rendent au chargement
	 * (`ContractUi::p()`) : chaque mode a ses moyens, l'échéancier ses dates, ses nombres de
	 * règlements et son minimum par échéance, la facture son rythme, la cagnotte sa recharge, la
	 * cagnotte et l'échéancier l'ordre de leurs chèques, et sous « À chaque distribution », le virement
	 * coché ouvre l'IBAN et le libellé, le chèque coché l'ordre. Un champ masqué garde sa valeur et
	 * se reposte tel quel. L'argent qui resterait en cagnotte ne se dit que sous un autre mode qu'elle.
	 */
	static refreshMode(form) {

		const mode = form.qs('[name="paymentMode"]:checked');
		const wallet = (mode !== null && mode.value === 'wallet');
		const schedule = (mode !== null && mode.value === 'schedule');
		const sale = (mode !== null && mode.value === 'sale');
		const invoice = (mode !== null && mode.value === 'invoice');

		const accepts = (method) => {
			const input = form.qs('[name="paymentMethods[]"][value="'+ method +'"]');
			return (input !== null && input.checked);
		};

		const toggle = (wrapper, visible) => form.qsa('[data-wrapper="'+ wrapper +'"]', node => node.classList.toggle('hide', visible === false));

		toggle('invoicing', invoice);
		toggle('walletLeft', AmapContractPayment.leavesWallet(form, mode));

		toggle('paymentDates', schedule && AmapContractPayment.acceptsDates(form));
		toggle('paymentCounts', schedule);
		toggle('paymentMin', schedule);

		// Sous la cagnotte, les moyens sont ceux de la recharge (`ContractUi::getPaymentWords()`).
		form.qsa('.amap-contract-payment-wallet', node => node.classList.toggle('hide', wallet === false));
		form.qsa('.amap-contract-payment-other', node => node.classList.toggle('hide', wallet));

		// Sous la cagnotte comme sous l'échéancier, la carte passe par la recharge en ligne : elle
		// n'est un moyen que si le producteur l'encaisse (`ContractLib::getPaymentMethods()`).
		if(form.dataset.card) {
			const card = form.qs('[name="paymentMethods[]"][value="'+ form.dataset.card +'"]');
			if(card !== null) {
				card.firstParent('label').classList.toggle('hide', (wallet || schedule) && form.dataset.walletOnline !== '1');
			}
		}

		// Une carte cachée reste cochée, et ne recharge rien.
		const refills = [...form.qsa('[name="paymentMethods[]"]:checked')].some(input => input.firstParent('label').classList.contains('hide') === false);
		form.qsa('.amap-contract-payment-methods-none', node => node.classList.toggle('hide', wallet === false || refills));

		AmapContractPayment.refreshMethodDefault(form, schedule);

		toggle('paymentIban', sale && accepts(form.dataset.transfer));
		toggle('paymentTransferLabel', sale && accepts(form.dataset.transfer));
		toggle('walletOnline', wallet || schedule);
		toggle('paymentCheckOrder', wallet || schedule || (sale && accepts(form.dataset.check)));

	}

	/**
	 * Le moyen par défaut ne propose que les moyens cochés plus haut, ceux qu'une échéance accepte
	 * (`SubscriptionPaymentLib::getMethodsByContract()`) : la carte cochée y reste quand sa case est
	 * cachée sous l'échéancier, puisqu'elle s'enregistre et que le pointage la lit. Un moyen décoché
	 * sort de la rangée : s'il était choisi, le choix passe au chèque, sinon au premier moyen restant,
	 * comme `ContractLib::getPaymentMethodDefault()` le lit.
	 * Avec un seul moyen, la rangée se cache, ce moyen restant choisi.
	 */
	static refreshMethodDefault(form, schedule) {

		const radios = Array.from(form.qsa('[name="paymentMethodDefault"]'));

		if(radios.length === 0) {
			return;
		}

		const shown = radios.filter(radio => {

			const input = form.qs('[name="paymentMethods[]"][value="'+ radio.value +'"]');
			const visible = (input !== null && input.checked);

			radio.firstParent('label').classList.toggle('hide', visible === false);

			return visible;

		});

		radios.forEach(radio => {
			if(radio.checked && shown.includes(radio) === false) {
				radio.checked = false;
			}
		});

		if(shown.length > 0 && shown.some(radio => radio.checked) === false) {
			const check = shown.find(radio => radio.value === form.dataset.check);
			(check ?? shown[0]).checked = true;
		}

		form.qsa('[data-wrapper="paymentMethodDefault"]', node => node.classList.toggle('hide', schedule === false || shown.length < 2));

	}

	/**
	 * Le mode choisi n'est pas la cagnotte. Une souscription qui suit son contrat (`''`) se règle comme
	 * lui, et son formulaire porte ce mode (`SubscriptionUi::updatePayment()`).
	 */
	static leavesWallet(form, mode) {
		return (mode !== null && (mode.value === '' ? form.dataset.contractMode : mode.value) !== 'wallet');
	}

	/**
	 * Le nombre d'échéances d'une souscription signée (`SubscriptionUi::getCountChanges()`) : ses cartes
	 * et son échéancier ne se montrent que sous l'échéancier, que le panneau n'ouvre qu'à un contrat qui
	 * en a un, suivi tel quel ou par une dérogation au même mode. L'échéancier montré est celui de la
	 * carte cochée, le nombre d'aujourd'hui l'étant à l'ouverture.
	 */
	static refreshCount(form) {

		const mode = form.qs('[name="paymentMode"]:checked');
		const schedule = (mode !== null && (mode.value === '' || mode.value === 'schedule'));

		form.qsa('[data-wrapper="paymentCount"], [data-wrapper="paymentCountSchedule"]', node => node.classList.toggle('hide', schedule === false));

		const count = form.qs('[name="paymentCount"]:checked');
		const shown = (count === null) ? '' : count.value;

		form.qsa('[data-payment-count]', node => node.classList.toggle('hide', node.dataset.paymentCount !== shown));

	}

	/**
	 * L'aide du minimum par échéance suit la saisie (`ContractUi::getPaymentMinInfo()`). Les deux
	 * phrases viennent du serveur et s'écrivent en texte, la valeur tapée n'y entre pas.
	 */
	static refreshMinimum(input) {

		const info = input.firstParent('form').qs('#amap-contract-payment-min-info');

		if(info === null) {
			return;
		}

		info.textContent = (input.value.trim() === '') ? info.dataset.labelEmpty : info.dataset.labelFilled;

	}

}

document.delegateEventListener('click', '#amap-contract-payment-add', () => {

	AmapContractPayment.addLine();

});

document.delegateEventListener('click', '#amap-contract-payment-monthly', e => {

	AmapContractPayment.fillMonthly(e.delegateTarget);

});

document.delegateEventListener('click', '.amap-contract-payment-remove', e => {

	AmapContractPayment.removeLine(e.delegateTarget);

});

document.delegateEventListener('change', 'form.amap-contract-payment input, form.amap-contract-payment select', e => {

	AmapContractPayment.refreshMode(e.delegateTarget.firstParent('form'));
	AmapContractPayment.refresh(e.delegateTarget.name !== 'paymentCounts[]');

});

document.delegateEventListener('input', 'form.amap-contract-payment input[name="paymentMin"]', e => {

	AmapContractPayment.refreshMinimum(e.delegateTarget);

});

// Le règlement propre à une souscription a le mode, le rythme de facturation et, signée sous l'échéancier, le nombre d'échéances.
document.delegateEventListener('change', 'form.amap-subscription-payment-form input', e => {

	AmapContractPayment.refreshMode(e.delegateTarget.firstParent('form'));
	AmapContractPayment.refreshCount(e.delegateTarget.firstParent('form'));

});
