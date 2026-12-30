<?php
namespace cash;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Changer la date d'une opération de caisse redessine son panneau. Le compte et l'associé choisis, la TVA tapée et
 * l'autoliquidation cochée y restent, même choisis pendant que le panneau se redessine. Un compte que l'exercice de la nouvelle
 * date n'a pas laisse le choix du serveur, et un champ laissé tel quel suit la nouvelle date.
 *
 * Sans base : l'opération et les comptes sont construits à la main, les champs sont ceux de l'interface. Le compte cherché, que
 * l'interface ne rend qu'avec le plan comptable, est un champ de recherche du cadriciel.
 *
 * Lancement : dev/test package=cash file=DateAccount
 */
class DateAccountTest extends \Test {

	use \util\ScreenNodeFixture;

	public function setUp(): void {

		parent::setUp();

		// Un identifiant qu'aucune structure ne porte, que les adresses du panneau recopient
		\structure\Structure::setConnected(new \structure\Structure(['id' => PHP_INT_MAX]));

	}

	public function tearDown(): void {

		\structure\Structure::resetConnected();

		parent::tearDown();

	}

	public function testChosenAccountStays(): void {

		$this->assertEquals([['2026-12-10', '45512', NULL, TRUE]], $this->play('
			click(getAccount("45512"));
			type(get(`[name="date"]`), "2026-12-10");
			await answer(0, answers.same);
			return [getSent()];
		'), 'le compte coché avant de changer la date reste coché, et non celui de la ligne');

	}

	public function testChosenAssociateStays(): void {

		$this->assertEquals([['2026-12-10', '', '5', FALSE], 'Associé du décor'], $this->play('
			click(getAccount(""));
			chooseAssociate();
			type(get(`[name="date"]`), "2026-12-10");
			await answer(0, answers.same);
			return [getSent(), get(`.proof-associate [data-autocomplete-field="associate"]`).value];
		'), 'l\'associé choisi sous « Un autre associé » reste choisi, affiché et envoyé');

	}

	public function testAccountChosenDuringTheRedrawStays(): void {

		$this->assertEquals([['2026-12-10', '45513', NULL, TRUE]], $this->play('
			type(get(`[name="date"]`), "2026-12-10");
			click(getAccount("45513"));
			await answer(0, answers.same);
			return [getSent()];
		'), 'le compte coché pendant que le panneau se redessine reste coché');

	}

	public function testAccountAbsentFromTheNewYearLeavesTheOneOfTheServer(): void {

		$this->assertEquals([['2027-01-05', '45511', NULL, TRUE]], $this->play('
			click(getAccount("45513"));
			type(get(`[name="date"]`), "2027-01-05");
			await answer(0, answers.without);
			return [getSent()];
		'), 'un compte que le nouvel exercice n\'a pas ne laisse pas la liste sans choix');

	}

	public function testUntouchedAccountIsTheOneOfTheLine(): void {

		$this->assertEquals([['2026-12-10', '45511', NULL, TRUE]], $this->play('
			type(get(`[name="date"]`), "2026-12-10");
			await answer(0, answers.same);
			return [getSent()];
		'), 'sans autre choix, le compte de la ligne reste coché et aucun associé ne part');

	}

	public function testSearchedAccountAndVatStay(): void {

		$this->assertEquals([['2026-12-10', ['60611'], '60611 Eau', '10', '2.18', '21.82']], $this->playPurchase('
			chooseAccount("60611", "60611 Eau");
			type(get(`[name="vatRate"]`), "10");
			leave(get(`[name="vatRate"]`));
			type(get(`[name="date"]`), "2026-12-10");
			await answer(0, answers.same);
			return [getSent()];
		'), 'le compte cherché, le taux et les montants qui en découlent restent ceux qu\'on vient de choisir');

	}

	public function testChoicesStayOnASecondDate(): void {

		$this->assertEquals([['2026-12-12', ['60611'], '60611 Eau', '10', '2.18', '21.82']], $this->playPurchase('
			chooseAccount("60611", "60611 Eau");
			type(get(`[name="vatRate"]`), "10");
			leave(get(`[name="vatRate"]`));
			type(get(`[name="date"]`), "2026-12-10");
			await answer(0, answers.same);
			type(get(`[name="date"]`), "2026-12-12");
			await answer(1, answers.last);
			return [getSent()];
		'), 'une seconde date ne ramène pas le compte et la TVA de la ligne');

	}

	public function testTextTypedWithoutChoosingAnAccountIsEmptied(): void {

		$this->assertEquals([['2026-12-10', [], '', '20', '4', '20']], $this->playPurchase('
			get(`[data-autocomplete-field="accountNumber"]`).value = "606";
			type(get(`[name="date"]`), "2026-12-10");
			await answer(0, answers.same);
			return [getSent()];
		'), 'un texte tapé sans choisir de compte ne remet pas l\'ancien compte sans le dire');

	}

	public function testUntouchedFieldsFollowTheDate(): void {

		$this->assertEquals([['2027-01-05', ['6061'], '6061 Énergie', '5.5', '1.25', '22.75']], $this->playPurchase('
			type(get(`[name="date"]`), "2027-01-05");
			await answer(0, answers.other);
			return [getSent()];
		'), 'un champ qu\'on n\'a pas touché prend ce que le serveur rend pour la nouvelle date');

	}

	public function testAutoLiquidationStays(): void {

		$this->assertEquals([TRUE, TRUE, FALSE, FALSE], $this->playPurchase('
			click(get(`[name="vatAutoLiquidation"]`));
			type(get(`[name="date"]`), "2026-12-10");
			await answer(0, answers.same);
			const getBox = () => [get(`[name="vatAutoLiquidation"]`).checked, get(".util-fold").classList.contains("util-fold-open")];
			const ticked = getBox();
			open(screens.ticked);
			click(get(`[name="vatAutoLiquidation"]`));
			type(get(`[name="date"]`), "2026-12-10");
			await answer(1, answers.ticked);
			return [...ticked, ...getBox()];
		'), 'la case cochée reste cochée sous un pli ouvert, et la case décochée reste décochée');

	}

	/** Au livre des recettes, une dépense choisit sa nature, et seul l'achat d'une immobilisation montre son compte. */
	public function testChosenNatureStays(): void {

		$form = new \util\FormUi();

		$panel = $form->openAjax('/cash/cash:doUpdate', ['data-date-url' => '/cash/cash:update?id=1']).
			$form->date('date', '2026-12-20').
			$form->radios('cashReceiptsNature', [CashSetting::CASH_RECEIPTS_NATURE_EXPENSE => 'Une dépense', CashSetting::CASH_RECEIPTS_NATURE_ASSET => 'Un matériel'], CashSetting::CASH_RECEIPTS_NATURE_EXPENSE).
			'<div data-wrapper="accountNumber" class="hide"></div>'.
		$form->close();

		// Le champ de la nature et celui du compte, dont le rendu demande l'exercice, sont réduits à ce que lit cash.js
		$panel = str_replace('<div class="form-control field-radio-group', '<div data-wrapper="cashReceiptsNature" class="form-control field-radio-group', $panel);

		$this->assertEquals([CashSetting::CASH_RECEIPTS_NATURE_ASSET, FALSE], $this->playPanel(['cash' => $panel], ['same' => $panel], '
			open(screens.cash);
			click(get(`[name="cashReceiptsNature"][value="asset"]`));
			type(get(`[name="date"]`), "2026-12-10");
			await answer(0, answers.same);
			return [get(`[name="cashReceiptsNature"]:checked`).value, get(`[data-wrapper="accountNumber"]`).classList.contains("hide")];
		'), 'la nature choisie reste cochée, avec le compte qu\'elle demande');

	}

	public function testTreatmentWithoutProofLeavesWithTheDate(): void {

		$panel = new \util\FormUi()->openAjax('/cash/cash:doUpdate', ['data-date-url' => '/cash/cash:update?id=1']).
			new \util\FormUi()->date('date', '2026-12-20').
			new CashUi()->getWithoutProofField(new \util\FormUi(), new Cash([
				'id' => 1, 'proofStatus' => Cash::MISSING, 'proofReason' => \proof\OperationMissing::LOST, 'missingTreatment' => NULL,
				'withoutProof' => ['isCivil' => TRUE, 'level' => 'normal', 'kind' => \proof\WithoutProofLib::COMPANY, 'cumul' => 120.0, 'hasVat' => TRUE],
			])).
		new \util\FormUi()->close();

		$this->assertEquals([FALSE, 'not-charge'], $this->playPanel(['cash' => $panel], ['same' => $panel], '
			open(screens.cash);
			type(get(`[name="date"]`), "2026-12-10");
			await answer(0, answers.same);
			click(get(`[name="isWithoutProof"][value="not-charge"]`));
			type(get(`[name="date"]`), "2026-12-12");
			return [requests[0].body.has("missingTreatment"), requests.at(-1).body.get("missingTreatment")];
		'), 'le serveur reçoit le traitement choisi, qui décide des champs du panneau');

	}

	/** `$scenario` joué sur le panneau d'un apport au 45511. `getSent()` rend ce que « Enregistrer » enverrait, et si l'associé est caché. */
	private function play(string $scenario): ?array {

		$getPanel = function(string $date, array $classes): string {

			$cAccount = new \Collection(array_map(fn(string $class) => new \account\Account(['class' => $class, 'name' => $class]), $classes));

			$eCash = new class([
				'register' => new Register(['id' => 1, 'hasAccounts' => TRUE]), 'source' => Cash::PRIVATE, 'type' => Cash::CREDIT,
				'date' => $date, 'accountNumber' => '45511', 'cAccount' => $cAccount,
			]) extends Cash {

				// Le plan de l'exercice, que le produit lit en base
				public function isOnAssociationPlan(): bool {
					return FALSE;
				}

				public function getPrivateAccountByDate(): ?string {
					return \account\AccountSetting::ASSOCIATE_ACCOUNT_CLASS;
				}

			};

			$form = new \util\FormUi();

			return $form->openAjax('/cash/cash:doUpdate', ['data-date-url' => '/cash/cash:update?id=1']).
				$form->hidden('id', 1).
				$form->date('date', $date).
				new CashUi()->getAccountsFields($form, $eCash).
			$form->close();

		};

		return $this->playPanel(
			['cash' => $getPanel('2026-12-20', ['45511', '45512', '45513'])],
			[
				'same' => $getPanel('2026-12-10', ['45511', '45512', '45513']),
				'without' => $getPanel('2027-01-05', ['45511', '45512']),
			],
			'
				const getAccount = account => get(`[name="accountNumber"][value="${account}"]`);
				const chooseAssociate = () => run(get(`.proof-associate [data-autocomplete-field="associate"]`), `AutocompleteField.apply(this, {value: 5, itemText: "Associé du décor"})`);
				const getSent = () => {
					const sent = new context.FormData(get("#panel-cash-update form"));
					return [sent.get("date"), sent.get("accountNumber"), sent.get("associate"), get(".proof-associate").classList.contains("hide")];
				};
				open(screens.cash);
				'.$scenario
		);

	}

	/** Le même jeu sur un achat au 60614, à 20 %. `getSent()` rend sa date, son compte, le texte affiché et sa TVA. */
	private function playPurchase(string $scenario): ?array {

		$getPanel = function(string $date, bool $isAutoLiquidation = FALSE, string $account = '60614', string $name = 'Carburant', float $vatRate = 20.0, float $vat = 4.0, float $amountExcludingVat = 20.0): string {

			$eCash = new Cash([
				'register' => new Register(['id' => 1]), 'source' => Cash::BUY_MANUAL, 'type' => Cash::DEBIT, 'date' => $date,
				'amountIncludingVat' => 24.0, 'vatRate' => $vatRate, 'vat' => $vat, 'amountExcludingVat' => $amountExcludingVat, 'vatAutoLiquidation' => $isAutoLiquidation, 'vatRequired' => TRUE,
			]);

			$form = new \util\FormUi();

			$field = $form->autocomplete('accountNumber', '/account/account:query', [], NULL, [['value' => $account, 'itemText' => $account.' '.$name, 'itemHtml' => '']], FALSE, FALSE, []);

			return $form->openAjax('/cash/cash:doUpdate', ['data-date-url' => '/cash/cash:update?id=1']).
				$form->hidden('id', 1).
				$form->date('date', $date).
				$field['query'].$field['results'].
				$form->dynamicField($eCash, 'amountIncludingVat').
				$form->dynamicField($eCash, 'vatRate').
				\main\DesignUi::getFold(\main\DesignUi::getFoldHead('Plus d\'options', 'Cash.toggleOptions(this)'), $form->dynamicField($eCash, 'vatAutoLiquidation'), $isAutoLiquidation).
				$form->dynamicField($eCash, 'vat').
				$form->dynamicField($eCash, 'amountExcludingVat').
			$form->close();

		};

		return $this->playPanel(
			['cash' => $getPanel('2026-12-20'), 'ticked' => $getPanel('2026-12-20', isAutoLiquidation: TRUE)],
			[
				'same' => $getPanel('2026-12-10'),
				'last' => $getPanel('2026-12-12'),
				'other' => $getPanel('2027-01-05', account: '6061', name: 'Énergie', vatRate: 5.5, vat: 1.25, amountExcludingVat: 22.75),
				'ticked' => $getPanel('2026-12-10', isAutoLiquidation: TRUE),
			],
			'
				const chooseAccount = (account, text) => run(get(`[data-autocomplete-field="accountNumber"]`), `AutocompleteField.apply(this, {value: "${account}", itemText: "${text}"})`);
				const getSent = () => {
					const sent = new context.FormData(get("#panel-cash-update form"));
					return [sent.get("date"), sent.getAll("accountNumber"), get(`[data-autocomplete-field="accountNumber"]`).value, ...["vatRate", "vat", "amountExcludingVat"].map(name => sent.get(name))];
				};
				open(screens.cash);
				'.$scenario
		);

	}

	/** Les formulaires de `$panels` ouverts par nom, et ceux de `$answers` rendus par le serveur à leur place. */
	private function playPanel(array $panels, array $answers, string $scenario): ?array {

		return $this->playScreen(
			['framework/util/static/js/form.js', 'accounting/cash/static/js/cash.js'],
			array_map(fn(string $form) => '<div id="panel-cash-update">'.$form.'</div>', $panels),
			array_map(fn(string $form) => $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs('#panel-cash-update form')->outerHtml($form)), $answers),
			$scenario
		);

	}

}
?>
