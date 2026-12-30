class OperationAmount {

	static RULES_WITHOUT_VAT = ['vat-0', 'vat-0-export', 'vat-0-intracom', 'vat-hc', 'vat-hca'];

	// Le compte de la saisie, dans le pied (OperationWriteUi::getCreateBalance()), qui n'en a pas au livre
	// des recettes hors banque : débit et crédit au journal, montant affecté depuis une opération bancaire.
	static refreshBalance() {

		const balance = qs('#operation-create-balance');

		if(balance !== null) {

			const form = balance.firstParent('form');
			const field = Operation.hasVat() ? 'amountIncludingVAT' : 'amount';

			let debit = 0;
			let credit = 0;

			form.qsa('.operation-create[data-index]', column => {

				const index = column.dataset.index;
				const type = form.qs('[name="type[' + index + ']"]:checked')?.value ?? null;
				const amount = CalculationField.getValue(form.qs('[name="' + field + '[' + index + ']"]')) || 0;

				if(type === 'debit') {
					debit += amount;
				} else if(type === 'credit') {
					credit += amount;
				}

			});

			let state;
			let gap;
			let cashflow = null;

			// Depuis l'opération bancaire, ou depuis un justificatif qu'elle paie en trésorerie, la ligne de banque
			// s'écrit hors de la grille : la saisie s'affecte au montant de l'opération
			if(Operation.isCashflow()) {
				cashflow = {
					type: form.qs('input[type="hidden"][name="type"]').value,
					total: Math.abs(parseFloat(form.qs('span[name="cashflow-amount"]').innerHTML))
				};
			} else if(balance.dataset.cashflowTotal !== undefined && form.qs('[name="paidBy"]:checked')?.value === 'cashflow') {
				cashflow = {
					type: balance.dataset.cashflowType,
					total: parseFloat(balance.dataset.cashflowTotal)
				};
			}

			const mode = (cashflow === null) ? 'journal' : 'cashflow';

			if(cashflow !== null) {

				// Une opération au crédit s'affecte par des écritures au crédit
				const allocated = round(cashflow.type === 'credit' ? credit - debit : debit - credit);
				const total = cashflow.total;

				gap = round(total - allocated);
				state = (gap === 0) ? 'balanced' : (gap > 0 ? 'missing' : 'tooMuch');

				balance.qs('[data-balance-value="allocated"]').innerHTML = money(allocated);
				balance.qs('[data-balance-value="total"]').innerHTML = money(total);

			} else {

				gap = round(debit - credit);

				if(gap !== 0) {
					state = 'gap';
				} else if(debit !== 0) {
					state = 'balanced';
				} else {
					state = null;
				}

				balance.qs('[data-balance-value="debit"]').innerHTML = money(debit);
				balance.qs('[data-balance-value="credit"]').innerHTML = money(credit);

			}

			balance.qsa('[data-balance-value="gap"]', node => node.innerHTML = money(Math.abs(gap)));

			// Le pied double d'un justificatif payé par une opération bancaire ne montre que le compte du payeur choisi
			balance.qsa('[data-balance-mode]:not([data-balance-state])', node => node.classList.toggle('hide', node.dataset.balanceMode !== mode));

			balance.qsa('[data-balance-state]', node => {
				node.classList.toggle('hide', node.dataset.balanceState !== state || (node.dataset.balanceMode !== undefined && node.dataset.balanceMode !== mode));
				node.classList.remove('badge-danger');
			});

		}

		Operation.refreshTabDetails();

	}

	// Les écritures de la grille hors `excludeIndex`, crédit compté en positif. Une écriture sans sens n'a encore
	// rien à peser.
	static sumOthers(excludeIndex) {

		const field = Operation.hasVat() ? 'amountIncludingVAT' : 'amount';
		const grid = qs('[data-columns]');
		const columns = parseInt(grid.dataset.columns);

		let sum = 0;

		for(let index = 0; index < columns; index++) {

			if(index === excludeIndex) {
				continue;
			}

			const type = grid.qs('[name="type[' + index + ']"]:checked');

			if(type === null) {
				continue;
			}

			const amount = Math.abs(CalculationField.getValue(grid.qs('[name="' + field + '[' + index + ']"]')) || 0);
			sum += (type.value === 'credit') ? amount : -amount;

		}

		return round(sum);

	}

	// Porte sur l'écriture `index` le montant qui manque, débit positif, crédit négatif : un crédit est légitime
	// quand les autres écritures dépassent déjà ce qu'elles doivent totaliser.
	static fillLine(index, missing) {

		OperationAmount.forgetTypedAmount(index);

		if(Operation.hasVat()) {
			CalculationField.setValue(qs('[name="amountIncludingVAT[' + index + ']"]'), Math.abs(missing));
		}

		const vatRate = Operation.hasVat() ? qs('[name="vatRate[' + index + ']"]').valueAsNumber || 0 : 0;
		const isAutoLiquidation = Operation.hasVat() && OperationAmount.isAutoLiquidation(index);
		const missingAmount = isAutoLiquidation ? missing : round(missing / (1 + vatRate / 100));
		const missingVat = isAutoLiquidation ? round(missing * vatRate / 100) : round(missing - missingAmount);
		CalculationField.setValue(qs('[name="amount[' + index + ']"]'), Math.abs(missingAmount));

		if(Operation.hasVat()) {
			CalculationField.setValue(qs('[name="vatValue[' + index + ']"]'), Math.abs(missingVat));
		}

		// .checked et non setAttribute('checked') : l'attribut porte l'état par défaut et non l'état
		// courant, et il ne décoche pas le frère, les deux radios se retrouvaient marqués ensemble.
		qs('[name="type[' + index + ']"][value="' + (missing < 0 ? 'credit' : 'debit') + '"]').checked = true;

	}

	// Une écriture ajoutée hors d'une opération bancaire prend ce qui manque à l'équilibre de la grille,
	// comme Cashflow.fillIndexAccordingly() le fait contre l'opération.
	static fillRemainder(index) {

		if(Operation.isCashflow() || qs('#operation-create-balance') === null) {
			return;
		}

		const missing = OperationAmount.getMissing(index);

		if(missing === 0) {
			return;
		}

		OperationAmount.fillLine(index, missing);
		OperationAmount.refreshBalance();

	}

	// Un envoi refusé fait passer l'écart au rouge, jusqu'au prochain changement de montant
	static refuseBalance(form) {

		form.qsa('#operation-create-balance [data-balance-state]:not([data-balance-state="balanced"])', node => node.classList.add('badge-danger'));

	}

	// `data-counterpart` porte, débit positif, ce que l'enregistrement écrit hors de la grille : la banque d'un
	// justificatif payé par l'opération en trésorerie.
	static getMissing(index) {

		const counterpart = parseFloat(qs('[data-counterpart]')?.dataset.counterpart ?? 0);

		return round(OperationAmount.sumOthers(index) - counterpart);

	}

	// La baguette, hors d'une opération bancaire : elle vide aussi une écriture en trop, quand les autres s'équilibrent
	static recalculate(index) {

		OperationAmount.fillLine(index, OperationAmount.getMissing(index));
		OperationAmount.checkAmounts(index);

	}

	static updateAmount(index, field, amount) {

		if(isNaN(amount)) {
			return;
		}

		const target = qs('[name="' + field + '[' + index + ']"');
		CalculationField.setValue(target, amount);

	}

	/**
	 * Une TVA autoliquidée est due par l'acheteur et ne se paie pas au fournisseur : le TTC vaut le HT,
	 * et la TVA se calcule sur le HT sans s'y ajouter. Chaque recalcul lit la règle, puisque l'ordre de
	 * saisie des champs est libre.
	 */
	static isAutoLiquidation(index) {

		return qs('[name="vatRule[' + index + ']"]').value === 'vat-auto-liquidation';

	}

	/**
	 * Une règle sans TVA met le taux à 0. Le taux retiré revient avec une règle qui en admet un, tant qu'aucun autre n'est saisi.
	 * Le mode manuel laisse chaque montant à l'utilisateur, taux compris.
	 */
	static updateRateFromRule(index) {

		if(OperationAmount.areAmountsCorrected(index) === false) {
			return;
		}

		const vatRate = qs('[name="vatRate[' + index + ']"]');
		const column = vatRate.firstParent('.operation-create');
		const isWithoutVat = OperationAmount.RULES_WITHOUT_VAT.includes(qs('[name="vatRule[' + index + ']"]').value);

		if(isWithoutVat && vatRate.valueAsNumber > 0) {

			column.dataset.vatRateWithdrawn = vatRate.value;
			vatRate.value = 0;

		} else if(isWithoutVat === false && column.dataset.vatRateWithdrawn !== undefined) {

			if(!(vatRate.valueAsNumber > 0)) {
				vatRate.value = column.dataset.vatRateWithdrawn;
			}

			column.removeAttribute('data-vat-rate-withdrawn');

		}

	}

	static areAmountsCorrected(index) {

		if(Operation.hasVat() === false) {
			return true;
		}

		return qs('[data-check-amount="1"][data-index="' + index + '"]').isVisible()

	}

	/**
	 * Vérification générale des montants
	 */
	static checkAmounts(index) {

		// Check impossible car le sens n'est pas encore défini
		if(qs('[name="type[' + index + ']"]:checked') === null) {
			return;
		}

		OperationAmount.refreshBalance();

		if(Operation.hasVat() === false) {
			return;
		}

		const targetAmount = qs('[name="amount[' + index + ']"');
		const amount = CalculationField.getValue(targetAmount) || 0;

		const targetAmountIncludingVAT = qs('[name="amountIncludingVAT[' + index + ']"');
		const amountIncludingVAT = CalculationField.getValue(targetAmountIncludingVAT) || 0;

		const vatRate = parseFloat(qs('[name="vatRate[' + index + ']"').valueAsNumber || 0);

		const targetVatValue = qs('[name="vatValue[' + index + ']"');
		const vatRule = qs('[name="vatRule[' + index + ']"').value;
		const vatValue =  vatRule === 'vat-auto-liquidation' ? 0 : CalculationField.getValue(targetVatValue) || 0;

		OperationAmount.switchDataAmountCheck(index, true);

		// Check TTC = HT + TVA
		const difference = Math.abs(round(amountIncludingVAT) - round(amount + vatValue));
		if(difference > 0.00) {

			qs('[data-amount-including-vat-warning][data-index="' + index + '"]').removeHide();
			qs('[data-amount-including-vat-warning-value][data-index="' + index + '"]').innerHTML = money(amountIncludingVAT);
			qs('[data-amount-including-vat-warning-calculated-value][data-index="' + index + '"]').innerHTML = money(round(amount + vatValue, 2));
			qs('[data-amount-including-vat-warning-calculated-value][data-index="' + index + '"]').dataset.value =round(amount + vatValue, 2);

			OperationAmount.switchDataAmountCheck(index, false);

		} else {

			qs('[data-amount-including-vat-warning][data-index="' + index + '"]').hide();

		}

		// Check TVA = HT * VatRate OU formule depuis TTC avec taux de TVA
		if(
			vatRule !== 'vat-auto-liquidation' &&
			(round(Math.abs(vatValue - amount * vatRate / 100, 2)) > 0.01 &&
			round(Math.abs(vatValue - calculateVatFromIncluding(amountIncludingVAT, vatRate)), 2) > 0.01)
		) {

			qs('[data-vat-value-warning][data-index="' + index + '"]').removeHide();
			qs('[data-vat-value-vat-warning-value][data-index="' + index + '"]').innerHTML = money(round(vatValue, 2));
			qs('[data-vat-value-vat-warning-value][data-index="' + index + '"]').dataset.value = round(vatValue, 2);
			qs('[data-vat-value-vat-warning-calculated-value][data-index="' + index + '"]').innerHTML = money(round(amount * vatRate / 100, 2));
			qs('[data-vat-value-vat-warning-calculated-value][data-index="' + index + '"]').dataset.value = round(amount * vatRate / 100, 2);

			OperationAmount.switchDataAmountCheck(index, false);

		} else {

			qs('[data-vat-value-warning][data-index="' + index + '"]').hide();

		}

	}

	/**
	 * Activation/Désactivation des warnings
	 */
	static switchDataAmountCheck(index, isOK) {

		if(isOK) {

			qs('[data-index="' + index + '"][data-check-amount="1"]').classList.remove('btn-warning');
			qs('[data-index="' + index + '"][data-check-amount="1"] [data-check-amount-icon="ok"]').removeHide();
			qs('[data-index="' + index + '"][data-check-amount="1"] [data-check-amount-icon="ko"]').hide();
			qs('.operation-amount-check-legend[data-index="' + index + '"]').innerHTML = '&nbsp;' + qs('.operation-amount-check-legend[data-index="' + index + '"]').dataset.checkAmountLegendOk;

		} else {

			qs('[data-index="' + index + '"][data-check-amount="1"]').classList.add('btn-warning');
			qs('[data-index="' + index + '"][data-check-amount="1"] [data-check-amount-icon="ko"]').removeHide();
			qs('[data-index="' + index + '"][data-check-amount="1"] [data-check-amount-icon="ok"]').hide();
			qs('.operation-amount-check-legend[data-index="' + index + '"]').innerHTML = '&nbsp;' + qs('.operation-amount-check-legend[data-index="' + index + '"]').dataset.checkAmountLegendKo;

		}
	}

	static isSingleCashflow() {
		return (Operation.isCashflow() && parseInt(qs('[data-columns]').dataset.columns) === 1);
	}

	// Gardé sur l'écriture, dont le rang peut changer
	static keepTypedAmount(index) {

		const targetAmount = qs('[name="amount[' + index + ']"]');
		targetAmount.firstParent('.operation-create').dataset.amountTyped = CalculationField.getValue(targetAmount);

	}

	static forgetTypedAmount(index) {
		delete qs('.operation-create[data-index="' + index + '"]').dataset.amountTyped;
	}

	/**
	 * Une écriture se calcule depuis le TTC, le total payé, sauf quand le HT est le dernier des deux que l'utilisateur a
	 * tapé et qu'il est resté tel quel, ou quand le TTC est vide.
	 */
	static isFromAmount(index) {

		const amount = CalculationField.getValue(qs('[name="amount[' + index + ']"]'));
		const amountTyped = parseFloat(qs('.operation-create[data-index="' + index + '"]').dataset.amountTyped);

		return (amount === amountTyped || !CalculationField.getValue(qs('[name="amountIncludingVAT[' + index + ']"]')));

	}

	/*
	Taux de TVA rempli automatiquement (via le choix de la classe)
	=> Si TTC présent, recalcule HT + TVA à partir de TTC
	=> Sinon, ou si le HT est tapé (isFromAmount), recalcule TTC + TVA à partir de HT
	 */
	static calculateFromVatRateAuto(index) {

		const targetAmountIncludingVAT = qs('[name="amountIncludingVAT[' + index + ']"');
		const amountIncludingVAT = CalculationField.getValue(targetAmountIncludingVAT);

		const targetAmount = qs('[name="amount[' + index + ']"');
		const amount = CalculationField.getValue(targetAmount);

		const vatRate = parseFloat(qs('[name="vatRate[' + index + ']"').valueAsNumber || 0);

		if(amountIncludingVAT && OperationAmount.isFromAmount(index) === false) {

			const amountNew = OperationAmount.isAutoLiquidation(index) ? amountIncludingVAT : Math.round(amountIncludingVAT / (1 + vatRate / 100) * 100) / 100;
			const vatValue = OperationAmount.isAutoLiquidation(index) ? Math.round(amountNew * vatRate) / 100 : Math.round((amountIncludingVAT - amountNew) * 100) / 100;

			OperationAmount.updateAmount(index, 'amount', amountNew);
			OperationAmount.updateAmount(index, 'vatValue', vatValue);

		} else if(amount) {


			const vatValue = Math.round(amount * vatRate ) / 100;
			const amountIncludingVATNew = OperationAmount.isAutoLiquidation(index) ? amount : Math.round((vatValue + amount) * 100) / 100;

			OperationAmount.updateAmount(index, 'amountIncludingVAT', amountIncludingVATNew);
			OperationAmount.updateAmount(index, 'vatValue', vatValue);

		}

	}

	/**
	 * Saisie du TTC
	 * => Si vatRate saisi, recalcul de [HT] + TVA
	 */
	static calculateFromAmountIncludingVAT(index) {

		if(Operation.hasVat() === false || OperationAmount.areAmountsCorrected(index) === false) {
			return;
		}

		const vatRate = parseFloat(qs('[name="vatRate[' + index + ']"').valueAsNumber || 0);

		const targetAmountIncludingVAT = qs('[name="amountIncludingVAT[' + index + ']"');
		const amountIncludingVAT = CalculationField.getValue(targetAmountIncludingVAT);

		const amount = OperationAmount.isAutoLiquidation(index) ? amountIncludingVAT : calculateExcludingFromIncluding(amountIncludingVAT, vatRate);
		const vatValue = OperationAmount.isAutoLiquidation(index) ? Math.round(amount * vatRate) / 100 : calculateVatFromIncluding(amountIncludingVAT, vatRate);

		OperationAmount.updateAmount(index, 'amount', amount);
		OperationAmount.updateAmount(index, 'vatValue', vatValue);

	}

	/**
	 * Saisie du HT
	 * => Si vatRate saisi, recalcul de [TTC] + TVA
	 */
	static calculateFromAmount(index) {

		if(Operation.hasVat() === false || OperationAmount.areAmountsCorrected(index) === false) {
			return;
		}

		const vatRate = parseFloat(qs('[name="vatRate[' + index + ']"').valueAsNumber || 0);

		const targetAmount = qs('[name="amount[' + index + ']"');
		const amount = CalculationField.getValue(targetAmount);

		const vatValue = Math.round((amount * vatRate)) / 100;
		const amountIncludingVAT = OperationAmount.isAutoLiquidation(index) ? amount : Math.round((amount + vatValue) * 100) / 100;

		OperationAmount.updateAmount(index, 'amountIncludingVAT', amountIncludingVAT);
		OperationAmount.updateAmount(index, 'vatValue', vatValue);

	}

	/**
	 * Saisie du taux de TVA
	 * => Recalcul depuis le TTC, ou depuis le HT s'il est tapé (isFromAmount)
	 * => En mode manuel, si HT saisi, recalcul de la TVA, et du TTC hors de la seule écriture d'une opération bancaire
	 */
	static calculateFromVatRate(index) {

		if(OperationAmount.areAmountsCorrected(index)) {

			if(OperationAmount.isFromAmount(index)) {
				OperationAmount.calculateFromAmount(index);
			} else {
				OperationAmount.calculateFromAmountIncludingVAT(index);
			}

			return;

		}

		const vatRate = parseFloat(qs('[name="vatRate[' + index + ']"').valueAsNumber || 0);

		const targetAmount = qs('[name="amount[' + index + ']"');
		const amount = CalculationField.getValue(targetAmount);

		if(!amount) {
			return;
		}

		const vatValue = Math.round(amount * vatRate) / 100;
		OperationAmount.updateAmount(index, 'vatValue', vatValue);

		if(OperationAmount.isSingleCashflow() === false) {

			const amountIncludingVAT = OperationAmount.isAutoLiquidation(index) ? amount : Math.round((amount + vatValue) * 100) / 100;
			const targetAmountIncludingVAT = qs('[name="amountIncludingVAT[' + index + ']"');
			CalculationField.setValue(targetAmountIncludingVAT, amountIncludingVAT);

		}

	}

}
