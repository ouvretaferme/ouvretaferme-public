<?php
namespace proof;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * La saisie d'une dépense de 120,00 € sans justificatif, à l'écran. « Une charge » remplit une grille vide à 0 % et laisse
 * en place celle qui est déjà saisie, TVA comprise, à la banque comme sur une ligne de caisse.
 *
 * Le montant de la ligne est TTC, à la banque comme au journal, seule ou parmi d'autres : le taux tapé le partage entre le
 * HT et la TVA, et une règle sans TVA le rend entier au HT. Un HT tapé reste, et la TVA s'y ajoute.
 *
 * Sans base : les grilles sont celles des vues, sur des écritures construites à la main. L'enregistrement et le cumul sont
 * dans `WithoutProofVat`.
 *
 * Lancement : dev/test package=proof file=WithoutProofGrid
 */
class WithoutProofGridTest extends \Test {

	use \util\ScreenNodeFixture;

	private const BANK = 'bank';
	private const JOURNAL = 'journal';

	/** Une ligne de la grille : son numéro de compte et son montant, TTC à la banque. */
	private const EMPTY = [['', 120.0]];

	public function testTypedRateSplitsTheAmountOfTheOnlyLine(): void {

		foreach([TRUE, FALSE] as $isMissing) {

			$this->assertEquals([['100', '20', '120', TRUE], ['109.09', '10.91', '120', TRUE], ['120', '0', '120', TRUE]], $this->playBank(self::EMPTY, '
				const rates = ["20", "10", "0"].map(rate => { typeRate(rate); return getAmounts(); });
				return rates;
			', isMissing: $isMissing), ($isMissing ? 'sans justificatif' : 'sans marque').', chaque taux tapé partage les 120,00 €');

		}

	}

	/** La TVA tapée au montant, puis le HT : chacun reste ce qui est tapé. */
	public function testTypedVatAndTypedAmountStay(): void {

		foreach([TRUE, FALSE] as $isMissing) {

			$this->assertEquals([['100', '19.99', '120', FALSE], ['100.01', '20', '120.01', TRUE]], $this->playBank(self::EMPTY, '
				typeRate("20");
				typeAmount("vatValue", "19.99");
				const afterVat = getAmounts();
				typeAmount("amount", "100.01");
				return [afterVat, getAmounts()];
			', isMissing: $isMissing), ($isMissing ? 'sans justificatif' : 'sans marque').', la TVA puis le HT tapés');

		}

	}

	/** Le montant de TVA tapé d'abord ne change pas ce que le taux partage, le TTC. */
	public function testRateTypedAfterTheVatAndTheAmount(): void {

		$this->assertEquals(['100', '20', '120', TRUE], $this->playBank(self::EMPTY, '
			typeAmount("vatValue", "20");
			typeAmount("amountIncludingVAT", "120");
			typeRate("20");
			return getAmounts();
		'), 'le montant de TVA, puis le TTC, puis le taux');

	}

	/** Un HT tapé que le taux, ou le compte choisi, remplacerait par le partage du TTC, ou l'inverse : le dernier tapé reste. */
	public function testLastTypedAmountStays(): void {

		foreach([
			'HT, puis taux' => ['typeAmount("amount", "109.09"); typeRate("10");', ['109.09', '10.91', '120', TRUE]],
			'HT, puis deux taux' => ['typeAmount("amount", "100"); typeRate("20"); typeRate("10");', ['100', '10', '110', TRUE]],
			'HT, puis compte' => ['typeAmount("amount", "100"); chooseAccount("6063");', ['100', '5.5', '105.5', TRUE]],
			'HT, puis règle et taux' => ['typeAmount("amount", "100"); typeRate("20"); choose(get(`[name="vatRule[0]"]`), "vat-std"); typeRate("10");', ['100', '10', '110', TRUE]],
			'TTC d\'une partie, puis taux' => ['typeAmount("amountIncludingVAT", "60"); typeRate("20");', ['50', '10', '60', TRUE]],
			'HT, puis TTC, puis taux' => ['typeAmount("amount", "100"); typeAmount("amountIncludingVAT", "60"); typeRate("20");', ['50', '10', '60', TRUE]],
			'TTC, puis HT, puis taux' => ['typeAmount("amountIncludingVAT", "60"); typeAmount("amount", "100"); typeRate("20");', ['100', '20', '120', TRUE]],
		] as $label => [$typed, $expected]) {

			foreach([TRUE, FALSE] as $isMissing) {
				$this->assertEquals($expected, $this->playBank(self::EMPTY, $typed.' return getAmounts();', isMissing: $isMissing), ($isMissing ? 'sans justificatif' : 'sans marque').', '.$label);
			}

		}

	}

	/** Un HT effacé ou proposé par l'écran, qui passerait encore pour un HT tapé quand il retombe sur le même montant. */
	public function testAmountNoLongerTypedFollowsTheTotal(): void {

		foreach([
			'vidé' => 'typeAmount("amount", "");',
			'effacé par la gomme' => 'run(document.body, "Operation.resetAmount(\'amount\', 0)"); typeRate("20");',
			'recalculé d\'un TTC tapé' => 'typeAmount("amountIncludingVAT", "120");',
			'rempli par le montant de l\'opération' => 'run(document.body, "Cashflow.recalculate(0)");',
		] as $label => $gesture) {

			$this->assertEquals(['109.09', '10.91', '120', TRUE], $this->playBank(self::EMPTY, '
				typeAmount("amount", "100");
				typeRate("20");
				'.$gesture.'
				typeRate("10");
				return getAmounts();
			'), 'HT de 100,00 € tapé, puis '.$label);

		}

		$this->assertEquals(['100', '10', '110', TRUE], $this->playBank(self::EMPTY, '
			typeAmount("amount", "100");
			typeRate("20");
			run(document.body, "Operation.resetAmount(\'vatValue\', 0)");
			typeRate("10");
			return getAmounts();
		'), 'la TVA effacée par la gomme, le HT tapé reste');

		$this->assertEquals(['120', '24', '144', TRUE], $this->playBank(self::EMPTY, '
			run(document.body, "Operation.resetAmount(\'amountIncludingVAT\', 0)");
			typeRate("20");
			return getAmounts();
		'), 'le TTC effacé par la gomme se recalcule du HT');

	}

	/** Une ligne ajoutée, retirée ou d'un autre rang, avec laquelle le HT tapé cesserait d'en être un. */
	public function testTypedAmountStaysWithItsLine(): void {

		$this->assertEquals([['100', '0', '100', TRUE], ['100', '20', '120', TRUE]], $this->playBank(self::EMPTY, '
			typeAmount("amount", "100");
			run(document.body, "Operation.addColumn(1, event.line, event.tabs)", {line: screens.line, tabs: screens.tabs});
			const added = getAmounts();
			run(get(`.operation-create[data-index="1"] .operation-create-title`), "Operation.deleteOperation(this)");
			typeRate("20");
			return [added, getAmounts()];
		'), 'une écriture ajoutée puis retirée');

		foreach(['typeAmount("amount", "50", 1);' => ['50', '10', '60', TRUE], 'typeAmount("amountIncludingVAT", "60", 1);' => ['50', '10', '60', TRUE], 'typeAmount("amount", "60", 0);' => ['58.33', '11.67', '70', TRUE]] as $typed => $expected) {

			$this->assertEquals($expected, $this->playBank([['', 50.0], ['', 70.0]], $typed.'
				run(get(`.operation-create[data-index="0"] .operation-create-title`), "Operation.deleteOperation(this)");
				const line = get(`.operation-create[data-index="1"]`);
				[line, ...line.querySelectorAll("[data-index]")].forEach(node => node.dataset.index = 0);
				line.querySelectorAll("[name]").forEach(node => node.setAttribute("name", node.getAttribute("name").replace("[1]", "[0]")));
				get(`.tab-item[data-tab="1"]`).dataset.tab = 0;
				typeRate("20");
				return getAmounts();
			'), 'la deuxième écriture passe au premier rang, '.$typed);

		}

	}

	/** Au centime, le partage est celui du serveur, et non celui de Math.round(). */
	public function testSplitRoundsLikeTheServer(): void {

		$this->assertEquals([(string)\util\AmountUi::fromIncluding(0.69, 20.0), '0.11', '0.69', TRUE], $this->playBank([['', 0.69]], '
			typeRate("20");
			return getAmounts();
		'), '0,69 € à 20 %');

	}

	public function testSelfAssessedLineKeepsTheAmountPaid(): void {

		$this->assertEquals(['120', '24', '120', TRUE], $this->playBank(self::EMPTY, '
			choose(document.querySelector(`[name="vatRule[0]"]`), "vat-auto-liquidation");
			typeRate("20");
			return getAmounts();
		'), 'le montant payé est hors taxes, et la TVA ne s\'y ajoute pas');

	}

	/** L'autoliquidation choisie après le taux, dont la TVA resterait celle du montant hors taxes d'avant : 20,00 au lieu de 24,00. */
	public function testSelfAssessmentChosenLastRecalculatesTheVat(): void {

		$assess = 'choose(get(`[name="vatRule[0]"]`), "vat-auto-liquidation");';
		$withdraw = 'choose(get(`[name="vatRule[0]"]`), "vat-std-deductible");';

		foreach([
			'taux, puis règle' => ['typeRate("20");'.$assess, ['120', '24', '120', TRUE]],
			'compte, puis règle' => ['chooseAccount("6063");'.$assess, ['120', '6.6', '120', TRUE]],
			'règle, puis taux' => [$assess.'typeRate("20");', ['120', '24', '120', TRUE]],
			'règle retirée' => ['typeRate("20");'.$assess.$withdraw, ['100', '20', '120', TRUE]],
			'HT, puis taux et règle' => ['typeAmount("amount", "120"); typeRate("20");'.$assess, ['120', '24', '120', TRUE]],
			'HT, puis règle retirée' => ['typeAmount("amount", "100"); typeRate("20");'.$assess.$withdraw, ['100', '20', '120', TRUE]],
			'TTC d\'une partie, puis taux et règle' => ['typeAmount("amountIncludingVAT", "60"); typeRate("20");'.$assess, ['60', '12', '60', TRUE]],
		] as $label => [$typed, $expected]) {

			foreach([TRUE, FALSE] as $isMissing) {
				$this->assertEquals($expected, $this->playBank(self::EMPTY, $typed.' return getAmounts();', isMissing: $isMissing), ($isMissing ? 'sans justificatif' : 'sans marque').', '.$label);
			}

		}

		foreach([
			'à la banque, une écriture parmi deux' => [[['', 50.0], ['', 70.0]], self::BANK, ['50', '10', '50', TRUE], ['41.67', '8.33', '50', TRUE]],
			'au journal, la seule écriture' => [self::EMPTY, self::JOURNAL, ['120', '24', '120', TRUE], ['100', '20', '120', TRUE]],
			'au journal, une écriture parmi deux' => [[['', 50.0], ['', 70.0]], self::JOURNAL, ['50', '10', '50', TRUE], ['41.67', '8.33', '50', TRUE]],
		] as $label => [$lines, $from, $assessed, $withdrawn]) {

			$this->assertEquals([$assessed, $withdrawn], $this->playBank($lines, '
				typeRate("20");
				'.$assess.'
				const assessed = getAmounts();
				'.$withdraw.'
				return [assessed, getAmounts()];
			', from: $from, isMissing: FALSE), $label);

		}

		$this->assertEquals(['120', '6.6', '120', TRUE], $this->playBank(self::EMPTY, 'chooseAccount("6063");'.$assess.' return getAmounts();', from: self::JOURNAL, isMissing: FALSE), 'au journal, compte, puis règle');

	}

	/** En mode manuel, l'autoliquidation laisse les montants tapés, et l'écran dit que le TTC n'est plus le HT. */
	public function testSelfAssessmentKeepsTheAmountsInManualMode(): void {

		foreach([self::BANK, self::JOURNAL] as $from) {

			$this->assertEquals([['100', '20', '120'], FALSE], $this->playBank(self::EMPTY, '
				typeAmount("amount", "100");
				typeRate("20");
				run(document.body, "Operation.toggleCorrect(0)");
				choose(get(`[name="vatRule[0]"]`), "vat-auto-liquidation");
				return [getAmounts().slice(0, 3), get(`[data-amount-including-vat-warning][data-index="0"]`).matches(".hide")];
			', from: $from, isMissing: FALSE), $from);

		}

	}

	/** Le mode manuel ne recalcule que la TVA, comme avant. */
	public function testManualModeKeepsTheAmounts(): void {

		$this->assertEquals(['120', '24', '120'], $this->playBank(self::EMPTY, '
			run(document.body, "Operation.toggleCorrect(0)");
			typeRate("20");
			return getAmounts().slice(0, 3);
		'), 'le HT et le TTC tapés restent');

	}

	/** Hors de la seule écriture d'une opération bancaire, le taux partage aussi le total de la ligne, et le HT tapé en dernier reste. */
	public function testRateSplitsTheLineElsewhere(): void {

		$this->assertEquals(['41.67', '8.33', '50', TRUE], $this->playBank([['', 50.0], ['', 70.0]], '
			typeRate("20");
			return getAmounts();
		'), 'à la banque, une écriture parmi deux');

		foreach([
			'taux' => ['typeRate("20");', ['100', '20', '120', TRUE]],
			'taux, puis taux retiré' => ['typeRate("20"); typeRate("");', ['120', '0', '120', TRUE]],
			'HT, puis taux' => ['typeAmount("amount", "100"); typeRate("20");', ['100', '20', '120', TRUE]],
			'HT, puis compte' => ['typeAmount("amount", "100"); chooseAccount("6063");', ['100', '5.5', '105.5', TRUE]],
			'HT, puis TTC, puis taux' => ['typeAmount("amount", "100"); typeAmount("amountIncludingVAT", "60"); typeRate("20");', ['50', '10', '60', TRUE]],
		] as $label => [$typed, $expected]) {
			$this->assertEquals($expected, $this->playBank(self::EMPTY, $typed.' return getAmounts();', from: self::JOURNAL, isMissing: FALSE), 'au journal, '.$label);
		}

	}

	/** Une règle sans TVA garde le total payé et met le taux à 0, au journal comme à la banque. */
	public function testRuleWithoutVatKeepsTheTotal(): void {

		$getRate = 'const getRate = () => String(parseFloat(get(`[name="vatRate[0]"]`).value) || 0); const chooseRule = rule => choose(get(`[name="vatRule[0]"]`), rule);';

		foreach([self::BANK, self::JOURNAL] as $from) {

			foreach([\journal\Operation::VAT_0, \journal\Operation::VAT_0_EXPORT, \journal\Operation::VAT_0_INTRACOM, \journal\Operation::VAT_HC, \journal\Operation::VAT_HCA] as $rule) {

				$this->assertEquals([['0', '120', '0', '120', TRUE], ['20', '100', '20', '120', TRUE]], $this->playBank(self::EMPTY, $getRate.'
					typeRate("20");
					chooseRule("'.$rule.'");
					const withdrawn = [getRate(), ...getAmounts()];
					chooseRule("vat-std-deductible");
					return [withdrawn, [getRate(), ...getAmounts()]];
				', from: $from, isMissing: FALSE), $from.', '.$rule.', puis la TVA de nouveau');

			}

			$this->assertEquals(['0', '100', '0', '100', TRUE], $this->playBank(self::EMPTY, $getRate.'
				typeAmount("amount", "100");
				typeRate("20");
				chooseRule("vat-0");
				return [getRate(), ...getAmounts()];
			', from: $from, isMissing: FALSE), $from.', le HT tapé reste');

			$this->assertEquals(['10', '109.09', '10.91', '120', TRUE], $this->playBank(self::EMPTY, $getRate.'
				typeRate("20");
				chooseRule("vat-0");
				typeRate("10");
				chooseRule("vat-std-deductible");
				return [getRate(), ...getAmounts()];
			', from: $from, isMissing: FALSE), $from.', un taux saisi entre-temps l\'emporte');

			$this->assertEquals(['20', '100', '20', '120', TRUE], $this->playBank(self::EMPTY, $getRate.'
				typeRate("20");
				chooseRule("vat-non-deductible");
				return [getRate(), ...getAmounts()];
			', from: $from, isMissing: FALSE), $from.', une TVA non déductible garde son taux');

			$this->assertEquals(['20', '100', '20', '120', TRUE], $this->playBank(self::EMPTY, $getRate.'
				typeRate("20");
				run(document.body, "Operation.toggleCorrect(0)");
				chooseRule("vat-0");
				return [getRate(), ...getAmounts()];
			', from: $from, isMissing: FALSE), $from.', le mode manuel garde le taux et les montants');

			$this->assertEquals(['0', '120', '0', '120', TRUE], $this->playBank(self::EMPTY, $getRate.'
				typeRate("20");
				chooseRule("vat-0");
				vm.runInContext("AutocompleteField", context).apply(
					get(`[data-autocomplete-field="accountNumber[0]"]`),
					{value: "512", itemText: "512", vatClass: null, vatRate: null, vatRule: "vat-hc"}
				);
				chooseRule("vat-std-deductible");
				return [getRate(), ...getAmounts()];
			', from: $from, isMissing: FALSE), $from.', le taux du compte précédent ne revient pas');

			$this->assertEquals([1], $this->playBank(self::EMPTY, $getRate.'
				typeRate("20");
				run(document.body, "Operation.sales = 0; Operation.refreshSale = () => { Operation.sales++; }");
				chooseRule("vat-0");
				return [vm.runInContext("Operation", context).sales];
			', from: $from, isMissing: FALSE), $from.', la vente d\'un bien est recalculée avec la règle');

		}

	}

	/** La baguette donne à l'écriture ce qui manque aux autres, et remplace un HT tapé. */
	public function testWandFillsTheRemainderAtTheJournal(): void {

		$this->assertEquals([1, ['100', '20', '120', TRUE], 'credit'], $this->playBank([['', 120.0], ['', 70.0]], '
			typeAmount("amount", "30", 1);
			typeRate("20", 1);
			click(get(`[data-magic][data-index="1"]`));
			return [document.querySelectorAll(`[data-magic][data-index="1"]`).length, getAmounts(1), [...document.querySelectorAll(`[name="type[1]"]`)].find(node => node.checked).value];
		', from: self::JOURNAL, isMissing: FALSE), 'au journal, la seconde écriture équilibre la première');

		$this->assertEquals(['0', '0', '0', TRUE], $this->playBank([['', 120.0], ['', 120.0], ['', 10.0]], '
			click(get(`[name="type[1]"][value="credit"]`));
			click(get(`[data-magic][data-index="2"]`));
			return getAmounts(2);
		', from: self::JOURNAL, isMissing: FALSE), 'au journal, une écriture en trop est vidée');

		// En autoliquidation le fournisseur reçoit le HT : la TVA s'y calcule sans s'y ajouter
		foreach([self::BANK => ['50', '10', '50', TRUE], self::JOURNAL => ['120', '24', '120', TRUE]] as $from => $expected) {

			$this->assertEquals($expected, $this->playBank(($from === self::BANK) ? [['', 70.0], ['', 50.0]] : [['', 120.0], ['', 70.0]], '
				typeRate("20", 1);
				choose(get(`[name="vatRule[1]"]`), "vat-auto-liquidation");
				click(get(`[data-magic][data-index="1"]`));
				return getAmounts(1);
			', from: $from, isMissing: FALSE), $from.', en autoliquidation');

		}

	}

	/** Le compte choisi après le taux donne sa règle à la ligne proposée, et ne remet pas le taux à celui du plan. */
	public function testChargeIsProposedWithoutVatAndTakesTheTypedRate(): void {

		$this->assertEquals([['charge', '0'], ['120', '0', '120', TRUE], ['100', '20', '120', TRUE], ['6063', 'vat-std-deductible']], $this->playBank(self::EMPTY, '
			click(getTreatment("charge"));
			const sent = [requests[0].body.get("missingTreatment"), requests[0].body.get("patternRemove")];
			await answer(0, answers.charge);
			const proposed = getAmounts();
			typeRate("20");
			chooseAccount("6063");
			return [sent, proposed, getAmounts(), [getAccount(), getRule()]];
		'), 'sans compte ni saisie, la grille se remplit à 0 %, puis garde ce qui est tapé');

	}

	/** « Une charge » choisie après la saisie, qui remettrait la TVA à 0 % ou retirerait une écriture. */
	public function testChargeKeepsWhatIsTyped(): void {

		foreach([
			'compte et taux' => ['chooseAccount("6063"); typeRate("20");', ['100', '20', '120', TRUE]],
			'taux seul' => ['typeRate("20");', ['100', '20', '120', TRUE]],
			'libellé seul' => ['typeDescription("Vis");', ['120', '0', '120', TRUE]],
		] as $label => [$typed, $amounts]) {

			$this->assertEquals([0, $amounts, 'charge'], $this->playBank(self::EMPTY, $typed.'
				click(getTreatment("charge"));
				return [getChoices().length, getAmounts(), document.querySelector(`[name="missingTreatment"]:checked`).value];
			'), $label.' : rien n\'est demandé au serveur, la grille reste');

		}

		$this->assertEquals([0, 2], $this->playBank([['', 60.0], ['6063', 60.0]], '
			click(getTreatment("charge"));
			return [getChoices().length, document.querySelectorAll("#operation-create-list .operation-create[data-index]").length];
		'), 'une seule des deux écritures a un compte : les deux restent');

	}

	/** Le compte que « Pas une charge » a posé n'est pas une saisie : « Une charge » le remplace. */
	public function testChargeReplacesTheAccountOfTheOwner(): void {

		foreach(['108', '45511'] as $account) {

			$this->assertEquals(['charge'], $this->playBank([[$account, 120.0]], '
				click(getTreatment("charge"));
				return getChoices();
			'), 'compte '.$account);

		}

	}

	/**
	 * « Une charge » choisie sous la ligne d'un associé à laquelle une charge s'est ajoutée : la ligne de l'associé resterait
	 * fermée, sans champ pour lui donner le compte que l'enregistrement demande.
	 */
	public function testChargeOpensTheLineOfTheAssociate(): void {

		$notACharge = '
			click(getTreatment("not-charge"));
			await answer(0, answers.associate);
			const getFields = (index = 0) => ["thirdParty", "accountNumber", "accountLabel"].map(name => {
				const field = get(`[data-autocomplete-field="${name}[${index}]"]`);
				return [field.hasAttribute("disabled"), field.value, field.getAttribute("value") ?? ""];
			});
			const getPlaceholders = index => ["thirdParty", "accountNumber", "accountLabel"].map(name => get(`[data-autocomplete-field="${name}[${index}]"]`).getAttribute("placeholder"));
		';

		$this->assertEquals([
			[[TRUE, 'Camille', 'Camille'], [TRUE, '', ''], [TRUE, '45510001', '45510001']],
			['not-charge'],
			[[FALSE, '', ''], [FALSE, '', ''], [FALSE, '', '']],
			TRUE,
			0,
			[['80', '0', '80', TRUE], ['40', '0', '40', TRUE], '6063'],
			['6226', 'vat-std-deductible', ['80', '0', '80', TRUE]],
		], $this->playBank(self::EMPTY, $notACharge.'
			const associate = getFields();
			run(document.body, "Operation.addColumn(1, event.line, event.tabs)", {line: screens.line, tabs: screens.tabs});
			typeAmount("amountIncludingVAT", "80");
			chooseAccount("6063", 1);
			typeRate("0", 1);
			typeAmount("amountIncludingVAT", "40", 1);
			click(getTreatment("charge"));
			const kept = [getFields(), JSON.stringify(getPlaceholders(0)) === JSON.stringify(getPlaceholders(1)), document.querySelectorAll("[data-associate]").length];
			const lines = [getAmounts(), getAmounts(1), getAccount(1)];
			const choices = getChoices();
			chooseAccount("6226");
			return [associate, choices, ...kept, lines, [getAccount(), getRule(), getAmounts()]];
		'), 'la ligne s\'ouvre avec ses montants, et prend le compte choisi sans que l\'autre bouge');

		$this->assertEquals(['not-charge', 'charge'], $this->playBank(self::EMPTY, $notACharge.'
			click(getTreatment("charge"));
			return getChoices();
		'), 'seule, elle laisse la place à une grille vide');

		$this->assertEquals([['Camille', 'Quincaillerie'], ['Quincaillerie', 'Quincaillerie'], ['12', '12']], $this->playBank(self::EMPTY, $notACharge.'
			// Les cessions à régler, qui suivent le tiers, ne sont pas l\'objet du cas
			run(document.body, "Operation.refreshSettlementFields = () => {}");
			run(document.body, "Operation.addColumn(1, event.line, event.tabs)", {line: screens.line, tabs: screens.tabs});
			chooseAccount("6063", 1);
			vm.runInContext("AutocompleteField", context).apply(get("[data-common-third-party]"), {value: "12", itemText: "Quincaillerie"});
			const getThirdParties = () => [getFields(0)[0][1], getFields(1)[0][1]];
			const before = getThirdParties();
			click(getTreatment("charge"));
			return [before, getThirdParties(), [0, 1].map(index => get(`[name="thirdParty[${index}]"]`).getAttribute("value"))];
		', hasCommon: TRUE), 'le tiers commun, que l\'associé ne suivait pas, est repris');

		// À la modification, un associé se choisit parmi des comptes existants : sa ligne n'est jamais fermée
		$this->assertEquals([[], ['80', '40']], $this->playBank([['45511', 80.0], ['6063', 40.0]], '
			click(getTreatment("charge"));
			return [getChoices(), [getAmounts()[2], getAmounts(1)[2]]];
		', isUpdate: TRUE), 'à la modification, les deux écritures restent');

	}

	/** « Pas une charge » pose toujours la ligne entière au compte choisi, sans TVA. */
	public function testNotAChargeReplacesTheGrid(): void {

		$this->assertEquals(['not-charge'], $this->playBank(self::EMPTY, '
			chooseAccount("6063");
			typeRate("20");
			click(getTreatment("not-charge"));
			return getChoices();
		'), 'la grille saisie est remplacée');

	}

	/** La réponse de « Pas une charge », encore en vol, qui effacerait la grille gardée par « Une charge ». */
	public function testLateAnswerDoesNotReplaceTheKeptGrid(): void {

		$this->assertEquals([['not-charge'], ['100', '20', '120', TRUE], '6063'], $this->playBank(self::EMPTY, '
			chooseAccount("6063");
			typeRate("20");
			click(getTreatment("not-charge"));
			click(getTreatment("charge"));
			await answer(requests.length - 1, answers.owner);
			return [getChoices(), getAmounts(), getAccount()];
		'), 'la grille est celle qui est saisie');

	}

	/** À la modification, l'écriture au compte de l'exploitant se réécrit en place, et celle d'une charge reste. */
	public function testUpdateKeepsTheChargeAndRewritesTheOwnerLine(): void {

		foreach(['6063' => [], '108' => [['charge', '31']]] as $account => $expected) {

			$this->assertEquals($expected, $this->playBank([[(string)$account, 120.0]], '
				click(getTreatment("not-charge"));
				click(getTreatment("charge"));
				return requests.slice(1).map(({body}) => [body.get("missingTreatment"), body.get("operation")]);
			', isUpdate: TRUE), 'écriture au '.$account);

		}

	}

	/** Le choix sur une ligne de caisse redessine ses montants : la TVA tapée y revient, et celle qui ne l'est pas suit le serveur. */
	public function testCashChoiceKeepsTheTypedVat(): void {

		$typed = 'type(get(`[name="vatRate"]`), "20"); type(get(`[name="vat"]`), "20"); type(get(`[name="amountExcludingVat"]`), "100");';

		$this->assertEquals(['20', '20', '100'], $this->playCash($typed.'
			click(getTreatment("charge"));
			await answer(0, answers.charge);
			return getVat();
		'), 'la TVA tapée avant le choix');

		$this->assertEquals(['5.5', '6.26', '113.74'], $this->playCash('
			click(getTreatment("charge"));
			await answer(0, answers.charge);
			return getVat();
		'), 'sans rien taper, celle que la ligne a déjà');

		$this->assertEquals([[NULL, NULL, NULL], ['5.5', '6.26', '113.74']], $this->playCash($typed.'
			click(getTreatment("not-charge"));
			await answer(0, answers.notCharge);
			const without = getVat();
			click(getTreatment("charge"));
			await answer(1, answers.charge);
			return [without, getVat()];
		'), 'hors des charges, il n\'y a plus de TVA à taper, et le retour rend celle qui est enregistrée');

	}

	/**
	 * La grille d'une opération bancaire de 120,00 €, ou du montant de ses lignes, ouverte avec le choix sans justificatif
	 * si elle est marquée.
	 *
	 * @param array[] $lines Le compte et le montant de chaque écriture
	 */
	private function playBank(array $lines, string $scenario, string $from = self::BANK, bool $isMissing = TRUE, bool $isUpdate = FALSE, bool $hasCommon = FALSE): ?array {

		$amount = array_sum(array_column($lines, 1));

		$eFinancialYear = new \financialYear\FinancialYear([
			'id' => PHP_INT_MAX, 'accountingMode' => \financialYear\FinancialYear::ACCOUNTING, 'accountingType' => \financialYear\FinancialYear::CASH, 'plan' => \financialYear\FinancialYear::AGRICULTURAL,
			'startDate' => '2026-01-01', 'endDate' => '2026-12-31',
		]);
		$eStructure = new \structure\Structure(['id' => PHP_INT_MAX, 'eFinancialYear' => $eFinancialYear]);
		$eCashflow = new \bank\Cashflow([
			'id' => PHP_INT_MAX, 'type' => \bank\Cashflow::DEBIT, 'amount' => -$amount, 'date' => '2026-03-02', 'memo' => 'Achat', 'name' => 'Achat',
			'proofStatus' => \bank\Cashflow::MISSING, 'proofReason' => OperationMissing::LOST,
			'account' => new \bank\BankAccount(['id' => PHP_INT_MAX, 'accountNumber' => '51200000']),
			'cReconciliation' => new \Collection(), 'cOperationCashflow' => new \Collection(),
		]);

		$getOperation = fn(string $class, float $amount, array $values = []): \journal\Operation => new \journal\Operation($values + [
			'account' => ($class === '') ? new \account\Account() : new \account\Account(['id' => PHP_INT_MAX, 'class' => $class, 'description' => '', 'vatClass' => NULL, 'vatRate' => NULL]),
			'thirdParty' => new \thirdParty\ThirdParty(), 'cJournalCode' => new \Collection(), 'cExpense' => new \Collection(),
			'accountNumber' => ($class === '') ? NULL : $class, 'accountLabel' => ($class === '') ? NULL : \account\AccountLabelLib::pad($class),
			'amount' => $amount, 'amountIncludingVAT' => $amount, 'vatRate' => 0.0, 'vatRule' => NULL, 'type' => \journal\Operation::DEBIT,
			'description' => 'Achat', 'document' => NULL, 'date' => '2026-03-02',
		]);

		$structure = $_GET['structure'] ?? NULL;
		$_GET['structure'] = (string)$eStructure['id'];

		\structure\Structure::setConnected($eStructure);

		// Une charge demande si la structure a un bien à lui proposer, et le lit en base une fois
		new \ReflectionProperty(\asset\ExpenseLib::class, 'hasAssetsByStructure')->setValue(NULL, [PHP_INT_MAX => FALSE]);

		try {

			$form = new \util\FormUi();
			$id = $isUpdate ? 'journal-operation-update' : (($from === self::BANK) ? 'bank-cashflow-allocate' : 'journal-operation-create');

			$h = $form->openAjax('/', ['id' => $id, 'data-has-vat' => 1, 'data-is-cash-receipts' => 0, 'data-cashflow' => (int)($from === self::BANK)]);

				if($isMissing) {
					$h .= '<div id="proof-without" data-url="/bank/cashflow:selectWithoutProof?id=1">';
						$h .= new ProofUi()->getWithoutProofTreatmentField($form, $eCashflow, ['isCivil' => TRUE, 'level' => 'normal', 'kind' => WithoutProofLib::INDIVIDUAL, 'cumul' => 0.0], TRUE);
						$h .= $form->radios('missingAccount', ['108' => 'Exploitant'], '108');
					$h .= '</div>';
				}

				if($hasCommon) {
					$h .= new \journal\OperationWriteUi()->getOperationGeneral($eFinancialYear, new \Collection(), new \Collection(), [], $form, 'create', TRUE, hasCommon: TRUE);
				}

				$cOperation = new \Collection(array_map(fn(array $line) => $getOperation($line[0], $line[1], $isUpdate ? ['id' => 31] : []), $lines));

				$h .= \journal\OperationWriteUi::getUpdateGrid($eFinancialYear, $form, new \Collection(), $cOperation, ($from === self::BANK) ? $eCashflow : new \bank\Cashflow(), new \journal\Operation(), TRUE, $isUpdate ? 'update' : 'create', TRUE);

				$h .= '<a id="add-operation" post-index="'.count($lines).'"></a>'.$form->submit('', ['id' => 'submit-save-operation', 'data-text-singular' => '', 'data-text-plural' => '']);

				if($from === self::JOURNAL) {
					$h .= \journal\OperationWriteUi::getCreateBalance($eFinancialYear, FALSE);
				}

			$h .= $form->close();

			$eOperationLine = $getOperation('', 0.0);
			$line = \journal\OperationWriteUi::getFieldsCreateGrid($form, $eOperationLine, $eCashflow, $eFinancialYear, '[1]', $eOperationLine->getArrayCopy(), [], new \Collection(), TRUE, TRUE);
			$tabs = \journal\OperationWriteUi::getCreateTabs($eFinancialYear, 2, 1);

			$getAnswer = fn(\journal\Operation $eOperation, array $disabled = []): array => $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs('.operation-create[data-index="0"]')->outerHtml(
				\journal\OperationWriteUi::getFieldsCreateGrid($form, $eOperation, $eCashflow, $eFinancialYear, '[0]', $eOperation->getArrayCopy(), $disabled, new \Collection(), TRUE, TRUE)
			));

			$eOperationCharge = WithoutProofLib::getOperation(WithoutProofLib::CHARGE, '', NULL, \journal\Operation::DEBIT, $amount, 'Achat', '2026-03-02', $eFinancialYear);
			$eOperationCharge->merge(['cJournalCode' => new \Collection(), 'cExpense' => new \Collection()]);

			$answers = [
				'charge' => $getAnswer($eOperationCharge),
				'owner' => $getAnswer($getOperation('108', $amount, ['fromPattern' => TRUE, 'vatKept' => \journal\Operation::VAT_KEPT_ALL])),
				'associate' => $getAnswer($getOperation('', $amount, [
					'fromPattern' => TRUE, 'vatKept' => \journal\Operation::VAT_KEPT_ALL, 'accountPlaceholder' => 'Compte de Camille',
					'thirdParty' => new \thirdParty\ThirdParty(['id' => PHP_INT_MAX, 'name' => 'Camille']), 'accountLabel' => '45510001',
				]), ['accountNumber', 'accountLabel', 'thirdParty']),
			];

		} finally {

			\asset\ExpenseLib::emptyCache();
			\structure\Structure::resetConnected();

			if($structure === NULL) {
				unset($_GET['structure']);
			} else {
				$_GET['structure'] = $structure;
			}

		}

		return $this->playScreen(
			['framework/util/static/js/form.js', 'accounting/account/static/js/account.js', 'accounting/journal/static/js/operation.js', 'accounting/journal/static/js/amount.js', 'accounting/bank/static/js/cashflow.js', 'accounting/proof/static/js/withoutProof.js'],
			// Le script écrit lui-même les deux légendes du contrôle des montants
			['grid' => $h, 'line' => $line, 'tabs' => $tabs, 'automatic' => '&nbsp;Mode automatique', 'incoherent' => '&nbsp;Montants incohérents'],
			$answers,
			'
				// La rangée des onglets et ce qu\'un geste masque se jugent dans Chrome
				context.Lime.Tab = {select: () => {}};
				run(document.body, "Operation.refreshTabs = () => {}");

				// Les gestes du scénario sont ceux d\'un utilisateur, et verrouillent les champs qu\'ils touchent
				CustomEvent.prototype.isTrusted = true;

				Element.prototype.isVisible = function() { return this.closest(".hide") === null; };
				Element.prototype.isHidden = function() { return this.isVisible() === false; };

				const {set} = Object.getOwnPropertyDescriptor(Element.prototype, "innerHTML");
				Object.defineProperties(Element.prototype, {
					innerHTML: {set: set, get() { return this.textContent; }},
					previousElementSibling: {get() { const elements = this.parentNode.getElements(); return elements[elements.indexOf(this) - 1] ?? null; }},
					validity: {get() { return {badInput: false}; }},
					valueAsNumber: {get() { return parseFloat(this.value); }}
				});

				// Un navigateur ferme le dernier crochet d\'un sélecteur, que `amount.js` laisse parfois ouvert
				const {matches} = Element.prototype;
				Element.prototype.matches = function(selector, scope = this) { return matches.call(this, selector.replace(/="[^"]*"$/, "$&]"), scope); };

				const getTreatment = value => get(`[name="missingTreatment"][value="${value}"]`);

				// Les traitements demandés au serveur : le compte choisi demande aussi ses libellés
				const getChoices = () => requests.map(({body}) => body.get("missingTreatment")).filter(treatment => treatment !== null);

				const typeRate = (rate, index = 0) => { type(get(`[name="vatRate[${index}]"]`), rate); leave(get(`[name="vatRate[${index}]"]`)); };
				const typeAmount = (name, amount, index = 0) => { type(get(`[name="${name}[${index}]-calculation"]`), amount); leave(get(`[name="${name}[${index}]-calculation"]`)); };
				const typeDescription = text => type(get(`[name="description[0]"]`), text);

				const chooseAccount = (account, index = 0) => vm.runInContext("AutocompleteField", context).apply(
					get(`[data-autocomplete-field="accountNumber[${index}]"]`),
					{value: account, itemText: account, vatClass: "44566", vatRate: 5.5, vatRule: "vat-std-deductible"}
				);

				const getAccount = (index = 0) => get(`[name="accountNumber[${index}]"]`).value;
				const getRule = () => get(`[name="vatRule[0]"]`).querySelector("option[selected]").getAttribute("value");

				// HT, TVA, TTC, et si l\'écran les dit cohérents
				const getAmounts = (index = 0) => [
					...["amount", "vatValue", "amountIncludingVAT"].map(name => String(parseFloat(get(`[name="${name}[${index}]"]`).getAttribute("value")) || 0)),
					get(`[data-check-amount="1"][data-index="${index}"]`).classList.contains("btn-warning") === false
				];

				open(screens.grid);
				'.$scenario
		);

	}

	/** Une ligne de caisse marquée, enregistrée à 5,5 %, dont le serveur redessine les champs à chaque choix. */
	private function playCash(string $scenario): ?array {

		$form = new \util\FormUi();

		$getFields = function(?string $treatment) use($form): string {

			$eCash = new \cash\Cash([
				'id' => PHP_INT_MAX, 'register' => new \cash\Register(['id' => 1]), 'source' => \cash\Cash::BUY_MANUAL, 'type' => \cash\Cash::DEBIT, 'date' => '2026-03-02',
				'proofStatus' => \cash\Cash::MISSING, 'proofReason' => OperationMissing::LOST, 'missingTreatment' => $treatment,
				'withoutProof' => ['isCivil' => TRUE, 'level' => 'normal', 'kind' => WithoutProofLib::INDIVIDUAL, 'cumul' => 0.0, 'hasVat' => TRUE],
				'amountIncludingVat' => 120.0, 'vatRate' => 5.5, 'vat' => 6.26, 'amountExcludingVat' => 113.74, 'vatAutoLiquidation' => FALSE, 'vatRequired' => TRUE,
			]);

			$h = '<div id="cash-treatment" data-url="/cash/cash:withoutProofTreatment?id=1">';
				$h .= new \cash\CashUi()->getWithoutProofField($form, $eCash);
				$h .= $form->hidden('accountNumber', ($treatment === WithoutProofLib::NOT_CHARGE) ? '108' : '6063');
				if($treatment !== WithoutProofLib::NOT_CHARGE) {
					$h .= $form->dynamicField($eCash, 'vatRate').$form->dynamicField($eCash, 'vat').$form->dynamicField($eCash, 'amountExcludingVat');
				}
			$h .= '</div>';

			return $h;

		};

		\structure\Structure::setConnected(new \structure\Structure(['id' => PHP_INT_MAX, 'eFinancialYear' => new \financialYear\FinancialYear()]));

		try {

			$screen = $form->openAjax('/cash/cash:doUpdate').$getFields(NULL).$form->close();

			$answers = [];

			foreach(['charge' => WithoutProofLib::CHARGE, 'notCharge' => WithoutProofLib::NOT_CHARGE] as $name => $treatment) {
				$answers[$name] = $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs('#cash-treatment')->outerHtml($getFields($treatment)));
			}

		} finally {
			\structure\Structure::resetConnected();
		}

		return $this->playScreen(
			['framework/util/static/js/form.js', 'accounting/cash/static/js/cash.js', 'accounting/proof/static/js/withoutProof.js'],
			['cash' => $screen],
			$answers,
			'
				const getTreatment = value => get(`[name="isWithoutProof"][value="${value}"]`);
				const getVat = () => ["vatRate", "vat", "amountExcludingVat"].map(name => document.querySelector(`[name="${name}"]`)?.value ?? null);
				open(screens.cash);
				'.$scenario
		);

	}

}
?>
