<?php
namespace proof;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';
require_once __DIR__.'/../../journal/test/OperationSubmitFixture.php';

/**
 * À la saisie ouverte depuis un justificatif, « Payé par » refait la ligne du payeur, et l'associé choisi donne le compte de
 * cette ligne. Elle est celle du dernier payeur et du dernier associé, quel que soit l'ordre des réponses.
 *
 * À la banque, sans justificatif, la ligne que « Un associé » pose se déclare à l'enregistrement, et une trame la retire avec
 * ce qui la déclare.
 *
 * Un enregistrement demandé avant la réponse d'un choix ne part jamais, quelle qu'elle soit : la ligne reçue s'affiche, et un
 * autre clic l'enregistre. Un choix coché que la grille n'a pas reçu, sa réponse ayant manqué ou un choix refusé l'ayant remplacé,
 * est redemandé par l'enregistrement suivant, qui ne part pas non plus. Ceux d'une trame sont dans `PatternLatest`.
 *
 * Sans base : le champ de l'associé passe par l'interface, comme la réponse qui donne son compte. « Payé par » et sa ligne,
 * que l'interface ne rend qu'avec le justificatif et l'exercice, sont faits à la main des champs que lit le script. À la banque,
 * la grille et ses réponses viennent des vues, et le choix de l'associé, que l'interface ne rend qu'avec le plan comptable, est
 * une liste de boutons. Ce que `bank/cashflow:doAllocate` enregistre est dans `WritingJournal`.
 *
 * Lancement : dev/test package=proof file=PayerLatest
 */
class PayerLatestTest extends \Test {

	use \journal\OperationSubmitFixture;
	use \util\ScreenNodeFixture;

	public function testLineIsTheOneOfTheLastPayer(): void {

		$this->assertEquals([['cash', 'supplier'], '40100000'], $this->play('
			click(getPayer("cash"));
			click(getPayer("supplier"));
			await answer(1, answers.supplier);
			await answer(0, answers.cash);
			return [requests.map(({body}) => body.get("paidBy")), getAccount()];
		'), 'la ligne d\'un premier payeur, arrivée après, ne remplace pas celle du second');

	}

	public function testAccountIsTheOneOfTheLastAssociate(): void {

		$this->assertEquals([['1', '2'], '45520000'], $this->play('
			chooseAssociate("1");
			chooseAssociate("2");
			await answer(1, answers.second);
			await answer(0, answers.first);
			return [requests.map(({body}) => body.get("thirdParty")), getAccount()];
		'), 'le compte d\'un premier associé, arrivé après, ne remplace pas celui du second');

	}

	public function testAssociateDoesNotReachTheLineOfAnotherPayer(): void {

		$this->assertEquals(['40100000'], $this->play('
			chooseAssociate("1");
			click(getPayer("supplier"));
			await answer(1, answers.supplier);
			await answer(0, answers.first);
			return [getAccount()];
		'), 'le compte de l\'associé choisi juste avant ne s\'écrit pas sur la ligne du fournisseur');

	}

	/** Le numéro de compte et la déclaration que poste la première ligne : sans elle, la ligne de l'associé se confondrait avec une ligne sans compte. */
	public function testLineOfTheAssociateIsDeclaredAtTheBank(): void {

		foreach([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH_RECEIPTS] as $accountingMode) {

			$this->assertEquals([[[], []], [[], ['1']], [['606'], []], [[], []]], $this->playBank($accountingMode, '
				const opened = getPosted();
				click(get(`[name="missingAccount"][value="associate"]`));
				await answer(0, answers.associate);
				const associate = getPosted();
				choosePattern("1");
				await answer(1, answers.pattern);
				const pattern = getPosted();
				choosePattern("");
				await answer(2, answers.cleared);
				return [opened, associate, pattern, getPosted()];
			'), $accountingMode.' : à l\'ouverture, sous « Un associé », après une trame, puis son champ vidé');

		}

	}

	/** Le compte, l'associé déclaré et le traitement que reçoit chaque enregistrement. */
	private const SENT = 'getSent("accountNumber[0]", "associateLine[0]", "missingTreatment")';

	/** La comptabilité et le livre des recettes, avec et sans TVA. */
	private const REGIMES = [
		[\financialYear\FinancialYear::ACCOUNTING, FALSE], [\financialYear\FinancialYear::ACCOUNTING, TRUE],
		[\financialYear\FinancialYear::CASH_RECEIPTS, FALSE], [\financialYear\FinancialYear::CASH_RECEIPTS, TRUE],
	];

	/** L'enregistrement demandé avant la réponse n'écrit rien : la ligne reçue s'affiche, le bouton se rouvre, et le clic suivant l'enregistre. */
	public function testChosenAccountIsSavedOnceShown(): void {

		foreach(self::REGIMES as [$accountingMode, $hasVat]) {

			$this->assertEquals([[], TRUE, FALSE, 0, [['45512', '', 'not-charge']]], $this->playBank($accountingMode, '
				click(getAccount("45511"));
				await answer(0, answers.first);
				click(getAccount("45512"));
				save();
				const before = ['.self::SENT.', isWaiting()];
				await answer(1, answers.second);
				return [...before, isWaiting(), saveShown(), '.self::SENT.'];
			', hasVat: $hasVat), $accountingMode.', '.($hasVat ? 'avec' : 'sans').' TVA : le clic donné pendant l\'attente n\'enregistre pas, le suivant enregistre le compte choisi');

		}

	}

	public function testLineOfTheAssociateIsSavedOnceShown(): void {

		$this->assertEquals([[], 0, [['', '1', 'not-charge']]], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
			click(getAccount("45511"));
			await answer(0, answers.first);
			click(getAccount("associate"));
			save();
			const before = '.self::SENT.';
			await answer(1, answers.associate);
			return [before, saveShown(), '.self::SENT.'];
		'), 'de retour sur « Un associé », la ligne enregistrée au second clic est la sienne, et non le compte 45511');

	}

	public function testChargeIsSavedOnceShown(): void {

		$this->assertEquals([[], 0, [['', '', 'charge']]], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
			click(getAccount("45511"));
			await answer(0, answers.first);
			click(getTreatment("charge"));
			save();
			const before = '.self::SENT.';
			await answer(1, answers.cleared);
			return [before, saveShown(), '.self::SENT.'];
		'), 'sous « Une charge », la ligne part au second clic sans compte, que le serveur demande, et non au 45511');

	}

	public function testRewrittenLineIsSavedOnceShown(): void {

		$this->assertEquals([[], 0, [['45512', '', 'not-charge']]], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
			click(getAccount("45512"));
			save();
			const before = '.self::SENT.';
			await answer(0, answers.updated);
			return [before, saveShown(), '.self::SENT.'];
		', isUpdate: TRUE), 'à la modification, l\'écriture au 45511 part au second clic, au compte choisi');

	}

	public function testPayerIsSavedOnceShown(): void {

		$this->assertEquals([[], 0, [['supplier', '40100000']]], $this->play('
			click(getPayer("supplier"));
			save();
			const before = getSent("paidBy", "accountLabel[1]");
			await answer(0, answers.supplier);
			return [before, saveShown(), getSent("paidBy", "accountLabel[1]")];
		'), '« Payé par » : le payeur et sa ligne partent ensemble, au second clic');

	}

	public function testLastChoiceIsSavedOnceShown(): void {

		$this->assertEquals([TRUE, FALSE, 0, [['45512']]], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
			click(getAccount("45511"));
			save();
			click(getAccount("45512"));
			await answer(0, answers.first);
			const before = isWaiting();
			await answer(1, answers.second);
			return [before, isWaiting(), saveShown(), getSent("accountNumber[0]")];
		'), 'la réponse du premier choix ne rouvre pas le bouton, celle du second si');

	}

	public function testSaveAsksAgainAfterAFailure(): void {

		foreach(self::REGIMES as [$accountingMode, $hasVat]) {

			$this->assertEquals([[0, FALSE, ['Échec']], [0, TRUE, ['45512', '45512']], [0, FALSE, 2, 3], ['45512', 0, FALSE], [['45512']]], $this->playBank($accountingMode, '
				click(getAccount("45512"));
				save();
				await cut(0);
				const failed = [getSent().length, isWaiting(), [...failures]];
				save();
				const again = [getSent().length, isWaiting(), getAsked()];
				await cut(1);
				const failedAgain = [getSent().length, isWaiting(), failures.length];
				save();
				failedAgain.push(getAsked().length);
				await answer(2, answers.second);
				const shown = [getPosted()[0][0], getSent().length, isWaiting()];
				save();
				return [failed, again, failedAgain, shown, getSent("accountNumber[0]")];
			', hasVat: $hasVat), $accountingMode.', '.($hasVat ? 'avec' : 'sans').' TVA : après une coupure, dite à l\'écran, l\'enregistrement suivant redemande le compte sans partir, autant de fois qu\'il échoue, et la ligne affichée part au clic d\'après');

		}

		$this->assertEquals([['Échec'], ['supplier', 'supplier'], 0, [['supplier', '40100000']]], $this->play('
			click(getPayer("supplier"));
			await cut(0);
			save();
			const asked = requests.map(({body}) => body.get("paidBy"));
			await answer(1, answers.supplier);
			const {length} = getSent();
			save();
			return [failures, asked, length, getSent("paidBy", "accountLabel[1]")];
		'), '« Payé par » se redemande de même');

	}

	public function testSaveDropsWhileTheLineIsAskedAgain(): void {

		$this->assertEquals([['45512', '45512'], 0, FALSE], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
			click(getAccount("45512"));
			await cut(0);
			save();
			save();
			await answer(1, answers.second);
			return [getAsked(), getSent().length, isWaiting()];
		'), 'un second clic avant la réponse redemandée n\'enregistre pas la ligne, que personne n\'a relue');

		$this->assertEquals([FALSE, 0, [['45511']]], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
			click(getAccount("45512"));
			await cut(0);
			save();
			click(getAccount("45511"));
			save();
			await answer(2, answers.first);
			return [isWaiting(), saveShown(), getSent("accountNumber[0]")];
		'), 'un autre compte choisi entre-temps prend la place, et s\'enregistre au clic qui suit sa réponse');

	}

	/** Le choix que l'écran montre coché après le refus n'est pas celui de la ligne. */
	public function testChoiceReplacedByARefusalIsAskedAgain(): void {

		foreach(['' => 'le refus arrive avant l\'enregistrement', 'save();' => 'l\'enregistrement attendait le refus'] as $save => $message) {

			$this->assertEquals([['45511', '45512'], 0, FALSE, ['45511', '45512', '45512'], 0, [['45512']]], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
				click(getAccount("45511"));
				await answer(0, answers.first);
				click(getAccount("45512"));
				choosePattern("1");
				'.$save.'
				await answer(2, answers.refused);
				const refused = [getAsked(), getSent().length, isWaiting()];
				save();
				refused.push(getAsked());
				await answer(3, answers.second);
				const {length} = getSent();
				save();
				return [...refused, length, getSent("accountNumber[0]")];
			'), 'un compte remplacé avant sa réponse par une trame refusée se redemande : '.$message);

		}

		$this->assertEquals([['45512', '45512'], 0], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
			click(getAccount("45512"));
			await cut(0);
			choosePattern("1");
			await answer(1, answers.refused);
			save();
			return [getAsked(), getSent().length];
		'), 'un compte dont la réponse a manqué se redemande encore après une trame refusée');

		$this->assertEquals([['1', '1'], ['45512', '45512'], 0], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
			click(getAccount("45512"));
			choosePattern("1");
			await cut(1);
			save();
			await answer(2, answers.refused);
			save();
			return [getAskedPatterns(), getAsked(), getSent().length];
		'), 'un compte remplacé par une trame dont la réponse a manqué se redemande quand elle est refusée ensuite');

		$this->assertEquals([['1', '2', '3', '2'], 0], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
			choosePattern("1");
			choosePattern("2");
			choosePattern("3");
			await answer(2, answers.refused);
			save();
			return [getAskedPatterns(), getSent().length];
		'), 'de trois trames, la troisième refusée, la deuxième est redemandée');

	}

	public function testAccountChosenAfterAFailureStays(): void {

		$this->assertEquals([1, [['606']]], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
			click(getAccount("45512"));
			await cut(0);
			vm.runInContext("AutocompleteField", context).apply(get(`[data-autocomplete-field="accountNumber[0]"]`), {value: "606", itemText: "606"});
			save();
			return [getAsked().length, getSent("accountNumber[0]")];
		'), 'un compte choisi à la main après la coupure n\'est pas effacé par le choix qui a échoué');

		foreach([
			'type(field, "60");' => 'une frappe abandonnée dans le champ du compte',
			'vm.runInContext("AutocompleteField", context).apply(field, {value: "", itemText: ""});' => 'le champ du compte vidé',
		] as $gesture => $message) {

			$this->assertEquals([['45512', '45512'], 0], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
				click(getAccount("45512"));
				await cut(0);
				const field = get(`[data-autocomplete-field="accountNumber[0]"]`);
				'.$gesture.'
				save();
				return [getAsked(), getSent().length];
			'), $message.' ne choisit pas de compte : celui qui a échoué se redemande');

		}

		$this->assertEquals([2, 0], $this->play('
			click(getPayer("supplier"));
			await cut(0);
			get(`[data-autocomplete-field="accountLabel[2]"]`).dispatchEvent(new CustomEvent("autocompleteSelect", {bubbles: true, detail: {value: "60610000"}}));
			save();
			return [requests.length, getSent().length];
		'), 'le compte d\'une autre ligne laisse le payeur à redemander');

		$this->assertEquals([['45511', '45512', '45512'], 0], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
			click(getAccount("45511"));
			await answer(0, answers.first);
			const added = get(`#operation-create-list [data-index="0"]`).cloneNode();
			vm.runInContext("JournalPattern", context).renumberColumn(added, 1);
			get("#operation-create-list").append(added);
			click(getAccount("45512"));
			await cut(1);
			vm.runInContext("AutocompleteField", context).apply(get(`[data-autocomplete-field="accountNumber[1]"]`), {value: "606", itemText: "606"});
			save();
			return [getAsked(), getSent().length];
		'), 'le compte d\'une écriture ajoutée laisse le compte de l\'associé à redemander');

	}

	/** Le dernier geste l'emporte aussi quand la réponse du choix manque après lui. */
	public function testAccountChosenBeforeAFailureStays(): void {

		$byHand = 'vm.runInContext("AutocompleteField", context).apply(get(`[data-autocomplete-field="accountNumber[0]"]`), {value: "606", itemText: "606"});';

		$this->assertEquals([1, 0, [['606']]], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
			click(getAccount("45512"));
			'.$byHand.'
			save();
			await cut(0);
			const dropped = getSent().length;
			save();
			return [getAsked().length, dropped, getSent("accountNumber[0]")];
		'), 'un compte choisi à la main pendant l\'attente n\'est pas effacé par le choix dont la réponse manque ensuite');

		$this->assertEquals([1, [['606']]], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
			click(getAccount("45512"));
			'.$byHand.'
			const rank = requests.length;
			choosePattern("1");
			await answer(rank, answers.refused);
			save();
			return [getAsked().length, getSent("accountNumber[0]")];
		'), 'un choix remplacé à la main ne reprend pas sa place après une trame refusée');

		$this->assertEquals([1, [['606']]], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
			click(getAccount("45512"));
			const rank = requests.length;
			choosePattern("1");
			'.$byHand.'
			await answer(rank, answers.refused);
			save();
			return [getAsked().length, getSent("accountNumber[0]")];
		'), 'le compte choisi à la main remplace aussi le choix que la trame refusée avait remplacé');

		$choosePayer = fn(int $index): string => '
			click(getPayer("supplier"));
			get(`[data-autocomplete-field="accountLabel['.$index.']"]`).dispatchEvent(new CustomEvent("autocompleteSelect", {bubbles: true, detail: {value: "60610000"}}));
			await cut(0);
			save();
			return [requests.filter(({url}) => url.includes("selectPaidBy")).length, getSent().length];
		';

		$this->assertEquals([1, 1], $this->play($choosePayer(1)), 'le compte de la ligne du payeur, choisi à la main pendant l\'attente, remplace « Payé par »');
		$this->assertEquals([2, 0], $this->play($choosePayer(2)), 'le compte d\'une autre ligne, choisi pendant l\'attente, laisse le payeur à redemander');

		$this->assertEquals([['45511', '45512', '45512'], 0], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
			click(getAccount("45511"));
			await answer(0, answers.first);
			const added = get(`#operation-create-list [data-index="0"]`).cloneNode();
			vm.runInContext("JournalPattern", context).renumberColumn(added, 1);
			get("#operation-create-list").append(added);
			click(getAccount("45512"));
			vm.runInContext("AutocompleteField", context).apply(get(`[data-autocomplete-field="accountNumber[1]"]`), {value: "606", itemText: "606"});
			await cut(1);
			save();
			return [getAsked(), getSent().length];
		'), 'le compte d\'une écriture ajoutée, choisi pendant l\'attente, laisse le compte de l\'associé à redemander');

	}

	/** La réponse peut effacer ce que la personne a saisi autour du choix : rien n'est enregistré avant qu'elle ait vu la grille reçue. */
	public function testGridReceivedIsSavedOnceShown(): void {

		$account = 'vm.runInContext("AutocompleteField", context).apply(get(`[data-autocomplete-field="accountNumber[0]"]`), {value: "606", itemText: "606"});';
		$description = 'type(get(`[name="description[0]"]`), "Achat");';

		foreach([
			'un libellé tapé avant le choix' => [$description, ''],
			'un libellé tapé pendant l\'attente' => ['', $description],
			'un compte choisi à la main pendant l\'attente' => ['', $account],
		] as $message => [$before, $after]) {

			$this->assertEquals([FALSE, ['45512', 'Virement'], 0, [['45512', 'Virement']]], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
				'.$before.'
				click(getAccount("45512"));
				const rank = requests.length - 1;
				'.$after.'
				save();
				await answer(rank, answers.second);
				const posted = new context.FormData(get("form"));
				const shown = ["accountNumber[0]", "description[0]"].map(name => posted.getAll(name).join(" puis "));
				return [isWaiting(), shown, saveShown(), getSent("accountNumber[0]", "description[0]")];
			'), $message.' est effacé par la ligne reçue : elle s\'affiche, et le clic suivant l\'enregistre');

		}

		$this->assertEquals(['0,1', 1, 0, [['45512', '']]], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
			const added = get(`#operation-create-list [data-index="0"]`).cloneNode();
			vm.runInContext("JournalPattern", context).renumberColumn(added, 1);
			get("#operation-create-list").append(added);
			click(getAccount("45512"));
			const rank = requests.length - 1;
			vm.runInContext("AutocompleteField", context).apply(get(`[data-autocomplete-field="accountNumber[1]"]`), {value: "606", itemText: "606"});
			save();
			await answer(rank, answers.alone);
			const columns = document.querySelectorAll("#operation-create-list .operation-create[data-index]").length;
			return [requests[rank].body.get("patternRemove"), columns, saveShown(), getSent("accountNumber[0]", "accountNumber[1]")];
		'), 'une seconde écriture remplie pendant l\'attente est retirée par la réponse : la grille s\'affiche, et le clic suivant l\'enregistre');

		foreach([1 => 'le compte de la ligne du payeur', 2 => 'le compte d\'une autre ligne'] as $index => $message) {

			$this->assertEquals([FALSE, '40100000', 0, [['40100000']]], $this->play('
				click(getPayer("supplier"));
				get(`[data-autocomplete-field="accountLabel['.$index.']"]`).dispatchEvent(new CustomEvent("autocompleteSelect", {bubbles: true, detail: {value: "60610000"}}));
				save();
				await answer(0, answers.supplier);
				return [isWaiting(), getAccount(), saveShown(), getSent("accountLabel[1]")];
			'), $message.', choisi à la main sous « Payé par » : la ligne reçue s\'affiche, et le clic suivant l\'enregistre');

		}

	}

	/** Le compte auxiliaire que la grille remplit après le numéro n'est pas un geste de la personne. */
	public function testAccountFilledByTheGridReplacesNothing(): void {

		foreach([
			'await answer(0, {results: [{value: "60600000", itemText: "60600000", itemHtml: "60600000"}]});' => 'par la recherche qui suit le numéro',
			'label.dispatchEvent(new CustomEvent("autocompleteSource", {bubbles: true, detail: {input: label, query: "", results: [{value: "60600000", itemText: "60600000", itemHtml: "60600000"}]}}));' => 'par sa liste, qui n\'a qu\'un résultat,',
		] as $fill => $message) {

			$this->assertEquals([['45512', '45512'], '60600000', 0], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
				vm.runInContext("AutocompleteField", context).apply(get(`[data-autocomplete-field="accountNumber[0]"]`), {value: "606", itemText: "606"});
				const label = get(`[data-autocomplete-field="accountLabel[0]"]`);
				click(getAccount("45512"));
				'.$fill.'
				const {value} = label;
				await cut(1);
				save();
				return [getAsked(), value, getSent().length];
			'), 'le compte auxiliaire rempli '.$message.' laisse le choix de l\'associé à redemander');

		}

	}

	public function testCancelledChoiceDropsTheSave(): void {

		$this->assertEquals([[0, FALSE], [['606', 'charge']]], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
			choosePattern("1");
			await answer(0, answers.pattern);
			click(getAccount("45512"));
			save();
			click(getTreatment("charge"));
			await answer(1, answers.second);
			const dropped = [getSent().length, isWaiting()];
			save();
			return [dropped, getSent("accountNumber[0]", "missingTreatment")];
		'), '« Une charge » garde la grille saisie et annule la demande : l\'enregistrement retenu tombe, et le suivant part aussitôt');

	}

	public function testSaveWithoutPendingChoiceLeavesAtOnce(): void {

		$this->assertEquals([['45512']], $this->playBank(\financialYear\FinancialYear::ACCOUNTING, '
			click(getAccount("45512"));
			await answer(0, answers.second);
			save();
			return getSent("accountNumber[0]");
		'), 'la réponse arrivée, l\'enregistrement part au clic');

	}

	private function play(string $scenario): ?array {

		$getLine = fn(string $account): string => '<div class="operation-create" data-index="1">'.
			'<input data-wrapper="accountNumber[1]" placeholder=""/>'.
			'<input data-wrapper="accountLabel[1]" data-autocomplete-field="accountLabel[1]" name="accountLabel[1]" value="'.$account.'"/>'.
			'<input data-third-party="journal-operation-create" data-associate data-index="1"/>'.
		'</div>';

		\structure\Structure::setConnected(new \structure\Structure(['id' => PHP_INT_MAX, 'eFinancialYear' => new \financialYear\FinancialYear()]));

		try {

			$form = new \util\FormUi();

			$screen = $form->openAjax('/journal/operation:doCreate', ['id' => 'journal-operation-create', 'data-has-vat' => 0]);
				$screen .= $form->hidden('financialYear', 1);
				$screen .= '<div id="proof-paid-by" data-url="/proof/writing:selectPaidBy" data-proof="1" data-index="1" data-associates="'.WritingLib::ASSOCIATE.'">';
					$screen .= $form->radios('paidBy', ['cash' => 'Caisse', 'supplier' => 'Fournisseur', WritingLib::ASSOCIATE => 'Associé'], WritingLib::ASSOCIATE);
					$screen .= new ProofUi()->getAssociateField($form, 'associate[1]', TRUE);
					$screen .= '<div class="proof-paid-at">'.$form->date('paidAt', '2026-06-30').'</div>';
				$screen .= '</div>';
				$screen .= '<div class="operation-create-tabs"><div class="tabs-page-head"><div class="tabs-item"></div></div></div>';
				$screen .= '<div id="operation-create-list">'.$getLine('45500000').'<div class="operation-create" data-index="2"><input data-autocomplete-field="accountLabel[2]"/></div></div>';
				$screen .= $form->submit('Enregistrer');
			$screen .= $form->close();

		} finally {
			\structure\Structure::resetConnected();
		}

		$getLineAnswer = fn(string $account): array => $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs('#operation-create-list .operation-create[data-index="1"]')->outerHtml($getLine($account)));
		$getAssociateAnswer = fn(string $account): array => $this->getScreenAnswer('proof/writing', 'selectAssociate', [
			'index' => 1, 'eThirdParty' => new \thirdParty\ThirdParty(), 'eAccount' => new \account\Account(), 'nextClass' => NULL, 'accountLabel' => $account,
		]);

		return $this->playScreen(
			['framework/util/static/js/form.js', 'accounting/journal/static/js/operation.js', 'accounting/journal/static/js/amount.js', 'accounting/proof/static/js/writing.js'],
			['writing' => $screen],
			[
				'cash' => $getLineAnswer('53100000'), 'supplier' => $getLineAnswer('40100000'),
				'first' => $getAssociateAnswer('45510000'), 'second' => $getAssociateAnswer('45520000'),
			],
			self::SUBMIT.'
				const getPayer = value => get(`[name="paidBy"][value="${value}"]`);
				const chooseAssociate = value => get(`[data-autocomplete-field="associate[1]"]`).dispatchEvent(new CustomEvent("autocompleteSelect", {bubbles: true, detail: {value: value, itemText: "Associé " + value}}));
				const getAccount = () => get(`[name="accountLabel[1]"]`).value;
				open(screens.writing);
				'.$scenario
		);

	}

	private function playBank(string $accountingMode, string $scenario, bool $isUpdate = FALSE, bool $hasVat = FALSE): ?array {

		$eFinancialYear = new \financialYear\FinancialYear([
			'id' => PHP_INT_MAX, 'accountingMode' => $accountingMode, 'accountingType' => \financialYear\FinancialYear::CASH, 'plan' => \financialYear\FinancialYear::AGRICULTURAL,
			'startDate' => '2026-01-01', 'endDate' => '2026-12-31',
		]);
		$eStructure = new \structure\Structure(['id' => PHP_INT_MAX, 'eFinancialYear' => $eFinancialYear]);
		$eCashflow = new \bank\Cashflow([
			'id' => PHP_INT_MAX, 'type' => \bank\Cashflow::DEBIT, 'amount' => -54.0, 'date' => '2026-03-02', 'memo' => 'Virement', 'name' => 'Virement',
			'account' => new \bank\BankAccount(['id' => PHP_INT_MAX, 'accountNumber' => '51200000']),
			'cReconciliation' => new \Collection(), 'cOperationCashflow' => new \Collection(),
		]);

		$getOperation = fn(\account\Account $eAccount = new \account\Account()): \journal\Operation => new \journal\Operation([
			'account' => $eAccount, 'accountNumber' => $eAccount['class'] ?? NULL, 'accountLabel' => NULL, 'thirdParty' => new \thirdParty\ThirdParty(), 'cJournalCode' => new \Collection(),
			'amount' => 54.0, 'amountIncludingVAT' => 54.0, 'type' => \journal\Operation::DEBIT, 'vatRule' => NULL, 'vatRate' => 0.0, 'description' => 'Virement', 'document' => NULL,
			'date' => '2026-03-02', 'fromPattern' => $eAccount->notEmpty(),
		] + ($isUpdate ? ['id' => 31] : []));
		$getAccount = fn(string $class): \account\Account => new \account\Account(['id' => PHP_INT_MAX, 'class' => $class, 'description' => '', 'vatClass' => NULL, 'vatRate' => NULL]);

		$structure = $_GET['structure'] ?? NULL;
		$_GET['structure'] = (string)$eStructure['id'];

		\structure\Structure::setConnected($eStructure);

		// Une charge demande si la structure a un bien à lui proposer, et le lit en base une fois
		new \ReflectionProperty(\asset\ExpenseLib::class, 'hasAssetsByStructure')->setValue(NULL, [PHP_INT_MAX => FALSE]);

		try {

			$form = new \util\FormUi();

			$screen = $form->openAjax($isUpdate ? '/journal/operation:doUpdate' : '/bank/cashflow:doAllocate', ['id' => $isUpdate ? 'journal-operation-update' : 'bank-cashflow-allocate', 'data-has-vat' => (int)$hasVat, 'data-is-cash-receipts' => (int)($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS), 'data-cashflow' => 1]);
				$screen .= $form->hidden('type', $eCashflow['type']).'<span name="cashflow-amount">54.00</span>';
				$screen .= \journal\PatternUi::getChoiceField($form, $eStructure, '/bank/cashflow:selectPattern?id=1', wrapper: 'patternChoice', context: 'pattern-choice-context');
				$screen .= '<div id="proof-without" data-url="/bank/cashflow:selectWithoutProof?id=1">';
					$screen .= $form->radios('missingTreatment', [WithoutProofLib::NOT_CHARGE => 'Pas une charge', WithoutProofLib::CHARGE => 'Une charge'], WithoutProofLib::NOT_CHARGE);
					$screen .= $form->radios('missingAccount', ['45511' => 'Camille', '45512' => 'Nora', WritingLib::ASSOCIATE => 'Associé']);
					$screen .= new ProofUi()->getAssociateField($form, 'associate[0]', FALSE);
				$screen .= '</div>';
				$screen .= \journal\OperationWriteUi::getUpdateGrid($eFinancialYear, $form, new \Collection(), new \Collection([$isUpdate ? $getOperation($getAccount('45511')) : $getOperation()]), $eCashflow, new \journal\Operation(), $hasVat, $isUpdate ? 'update' : 'create', TRUE);
				$screen .= '<a id="add-operation" data-ajax="/" post-index="1"></a>'.$form->submit('', ['data-text-singular' => '', 'data-text-plural' => '']);
			$screen .= $form->close();

			$getAnswer = fn(\journal\Operation $eOperation, bool $isAssociate = FALSE, array $removed = [0]): array => $this->getScreenAnswer('bank/cashflow', 'selectPattern', [
				'eStructure' => $eStructure, 'e' => $eCashflow, 'cCashflowGroup' => new \Collection([$eCashflow]), 'cPaymentMethod' => new \Collection(), 'hasVat' => $hasVat, 'restrictsIntracomGoods' => TRUE,
				'ePatternSelected' => $eOperation['account']->empty() ? new \journal\Pattern() : new \journal\Pattern(['id' => PHP_INT_MAX, 'name' => 'Achat', 'document' => NULL]), 'eCashflowSimilar' => new \bank\Cashflow(), 'eJournalCode' => new \journal\JournalCode(), 'proofWriting' => NULL,
				'isAssociate' => $isAssociate, 'eThirdParty' => new \thirdParty\ThirdParty(), 'eAccount' => new \account\Account(), 'nextClass' => NULL,
				'cPatternOperation' => new \Collection([$eOperation]), 'patternRemove' => $removed, 'patternNext' => 0,
			]);

			$fw = new \FailWatch();
			\journal\Pattern::fail('patternInactive', wrapper: 'patternChoice');

			$answers = [
				'associate' => $getAnswer(WithoutProofLib::getOperation(WithoutProofLib::NOT_CHARGE, '', NULL, $eCashflow['type'], 54.0, 'Virement', '2026-03-02', $eFinancialYear), TRUE),
				'first' => $getAnswer($getOperation($getAccount('45511'))),
				'second' => $getAnswer($getOperation($getAccount('45512'))),
				'alone' => $getAnswer($getOperation($getAccount('45512')), removed: [0, 1]),
				'updated' => $this->getScreenAnswer('bank/cashflow', 'selectWithoutProofUpdate', [
					'e' => $eCashflow, 'eOperation' => $getOperation($getAccount('45512')), 'eFinancialYear' => $eFinancialYear, 'cPaymentMethod' => new \Collection(), 'hasVat' => $hasVat, 'restrictsIntracomGoods' => TRUE,
				]),
				'pattern' => $getAnswer($getOperation($getAccount('606'))),
				'cleared' => $getAnswer($getOperation()),
				'refused' => $this->getAnswer(fn(\AjaxTemplate $t) => $t->js()->errors($fw)),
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

		$this->assertDecorPresent(preg_match('/^Lime\.Instruction = .*?^\}/ms', file_get_contents(LIME_DIRECTORY.'/framework/util/static/js/lime.js'), $instruction) === 1, 'lime.js déclare Lime.Instruction');

		return $this->playScreen(
			['framework/util/static/js/form.js', 'accounting/account/static/js/account.js', 'accounting/journal/static/js/operation.js', 'accounting/journal/static/js/amount.js', 'accounting/journal/static/js/pattern.js', 'accounting/proof/static/js/withoutProof.js'],
			['allocate' => $screen],
			$answers,
			'
				vm.runInContext('.json_encode($instruction[0].';'.file_get_contents(LIME_DIRECTORY.'/accounting/journal/static/js/instruction.js').file_get_contents(LIME_DIRECTORY.'/accounting/bank/static/js/instruction.js')).', context);

				// La rangée des onglets et ce qu\'un geste masque se jugent dans Chrome
				context.Lime.Tab = {select: () => {}};
				context.startWaiter = () => () => {};
				context.evalScope = run;
				Element.prototype.isVisible = function() { return this.closest(".hide") === null; };
				Object.defineProperty(Element.prototype, "children", {get() { return this.getElements(); }});
				Object.defineProperty(Element.prototype, "previousElementSibling", {get() {
					const siblings = this.parentNode.getElements();
					return siblings[siblings.indexOf(this) - 1] ?? null;
				}});

				'.self::SUBMIT.'

				const getAccount = value => get(`[name="missingAccount"][value="${value}"]`);
				const getTreatment = value => get(`[name="missingTreatment"][value="${value}"]`);
				const choosePattern = value => get("#pattern-choice").dispatchEvent(new CustomEvent("autocompleteSelect", {bubbles: true, detail: {value: value}}));

				// Les comptes demandés au serveur
				const getAsked = () => requests.filter(({url}) => url.includes("selectWithoutProof")).map(({body}) => body.get("missingAccount"));

				const getAskedPatterns = () => requests.filter(({url}) => url.includes("selectPattern")).map(({body}) => body.get("pattern"));

				const getPosted = () => {
					const sent = new context.FormData(get("form"));
					return ["accountNumber[0]", "associateLine[0]"].map(name => sent.getAll(name));
				};

				open(screens.allocate);
				'.$scenario
		);

	}

}
?>
