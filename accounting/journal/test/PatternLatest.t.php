<?php
namespace journal;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';
require_once __DIR__.'/OperationSubmitFixture.php';

/**
 * À l'attribution d'une opération bancaire, une trame ou un traitement sans justificatif refait la grille. Elle est celle du
 * dernier choix, quel que soit l'ordre des réponses, et le champ de la trame nomme celle qu'elle montre. Depuis un
 * justificatif, la trame peut enregistrer la pièce : une seconde attend que la première ait répondu.
 *
 * Une écriture ajoutée à la main avant de choisir une trame reste devant celles de la trame, avec ce qui y est saisi, quand elle
 * a un compte ou précède une autre écriture ajoutée qui en a un. Au journal, un montant suffit ; depuis un justificatif, elle
 * reste toujours. Les rangs des écritures se suivent alors, chacune a son onglet, la corbeille retire la dernière, et
 * l'enregistrement lit la ligne que l'écran montre, au journal, au livre des recettes, depuis un justificatif et à la banque.
 *
 * À la banque et au livre, l'écriture que le panneau a ouverte cède la place à la première trame si elle n'a pas de compte. À la
 * banque, devant une écriture ajoutée qui a le sien, elle reste dès qu'un de ses champs a été rempli à la main. En saisie
 * commune, la date, la pièce et le tiers ne la gardent pas : les écritures de la trame les reçoivent. Au livre, une fois le champ
 * de la trame vidé, une écriture ajoutée sans compte et passée en tête est prise pour elle.
 *
 * Un enregistrement demandé avant la réponse de la trame ne part jamais : la grille reçue s'affiche, et un autre clic l'enregistre.
 * Une trame dont la réponse a manqué est redemandée par l'enregistrement suivant, qui ne part pas non plus.
 *
 * Limites :
 * - Une écriture ajoutée pendant le chargement d'une trame n'a pas d'onglet et ne se retire pas, levée par le lot
 *   ajout-pendant-la-trame.
 * - À la banque et au livre, une écriture ajoutée sans compte, qu'aucune autre à compte ne suit, est retirée par le choix d'une
 *   trame, avec ce qui y était saisi et, à la banque, quand aucune écriture saisie à la main n'a de compte, ce qui l'était sur la
 *   première, levée par le lot ajout-sans-compte.
 *
 * Sans base : le champ de la trame, le choix du traitement et le compte de l'associé passent par l'interface.
 * - Pour l'ordre des réponses, la grille et ses réponses sont faites à la main, d'une colonne par écriture que chaque réponse
 *   retire et pose comme la vue `:selectPattern`. Le choix entre l'exploitant et l'associé, que l'interface ne rend qu'avec le
 *   plan comptable, est une liste de boutons.
 * - Pour les rangs, la grille, l'écriture ajoutée et la trame viennent des vues, sur des écritures montées par le test.
 *
 * L'enregistrement lui-même, qui écrit en base, n'est pas joué : le test lit ce que le formulaire enverrait.
 *
 * Lancement : dev/test package=journal file=PatternLatest
 */
class PatternLatestTest extends \Test {

	use OperationSubmitFixture;
	use \util\ScreenNodeFixture;

	private const JOURNAL = 'journal';
	private const PROOF = 'proof';
	private const BANK = 'bank';
	private const RECEIPTS = 'receipts';

	/** Une écriture du test : son numéro de compte, son montant HT, son sens, sa règle de TVA et son libellé, puis son taux de TVA s'il n'est pas nul. */
	private const PAYER = ['40100000', 112.75, Operation::CREDIT, Operation::VAT_0, 'Facture'];
	private const PATTERNS = [
		'fertilizer' => [['60111000', 50.0, Operation::DEBIT, Operation::VAT_STD_DEDUCTIBLE, 'Engrais'], ['60112000', 40.0, Operation::DEBIT, Operation::VAT_STD_DEDUCTIBLE, 'Amendement']],
		'energy' => [['60610000', 60.0, Operation::DEBIT, Operation::VAT_STD_DEDUCTIBLE, 'Électricité']],
		// Additionnés sans arrondi, ces deux montants HT donnent 30,299999999999997
		'seeds' => [['60110000', 10.1, Operation::DEBIT, Operation::VAT_STD_DEDUCTIBLE, 'Semences', 20.0], ['60113000', 20.2, Operation::DEBIT, Operation::VAT_STD_DEDUCTIBLE, 'Plants', 20.0]],
	];

	/** Ce qui est saisi sur une écriture ajoutée. Son montant et son libellé finissent comme un rang, qui n'est pas à renuméroter. */
	private const ADDED = ['60680000', 10.3, Operation::DEBIT, Operation::VAT_HC, 'Vis [3]'];

	/** L'écriture qu'ouvre le panneau d'une opération bancaire, sans compte et du montant de l'opération. */
	private const OPENED = ['', 112.75, Operation::DEBIT, '', 'Virement'];

	public function testGridIsTheOneOfTheLastPattern(): void {

		$this->assertEquals([['3', '4'], ['Carburant'], 'Carburant'], $this->play('
			choosePattern("3");
			choosePattern("4");
			await answer(1, answers.fuel);
			await answer(0, answers.rent);
			return [requests.map(({body}) => body.get("pattern")), getColumns(), get("#pattern-choice").value];
		'), 'la grille d\'une première trame, arrivée après, ne remplace pas celle de la seconde, que le champ nomme');

	}

	public function testGridIsTheOneOfTheTreatmentChosenAfterAPattern(): void {

		$this->assertEquals([['Dépense sans justificatif']], $this->play('
			choosePattern("3");
			click(get(`[name="missingTreatment"][value="charge"]`));
			await answer(0, answers.rent);
			await answer(1, answers.treatment);
			return [getColumns()];
		'), 'les deux écritures de la trame demandée juste avant ne restent pas à côté de celle du traitement');

	}

	public function testSecondPatternWaitsFromAProof(): void {

		$this->assertEquals([['3'], ['Loyer', 'Charges']], $this->play('
			choosePattern("3");
			try { choosePattern("4"); } catch(error) { if(error !== "LOCK_FAILED") { throw error; } }
			await answer(0, answers.rent);
			return [requests.map(({body}) => body.get("pattern")), getColumns()];
		', isProof: TRUE), 'la première trame, qui a pu autoliquider la pièce, s\'affiche, et la seconde ne part pas pendant qu\'elle enregistre');

	}

	public function testAssociateDoesNotReachTheLineOfTheOwner(): void {

		$this->assertEquals(['10800000'], $this->play('
			chooseAssociate("1");
			click(get(`[name="missingAccount"][value="108"]`));
			await answer(1, answers.owner);
			await answer(0, answers.associate);
			return [get(`[name="accountLabel[0]"]`).value];
		'), 'le compte de l\'associé choisi juste avant ne s\'écrit pas sur la ligne du compte de l\'exploitant');

	}

	public function testAssociateDoesNotReachTheLineOfAPattern(): void {

		$this->assertEquals(['61320000'], $this->play('
			chooseAssociate("1");
			choosePattern("3");
			await answer(1, answers.rentLine);
			await answer(0, answers.associate);
			return [get(`[name="accountLabel[0]"]`).value];
		'), 'le compte de l\'associé choisi juste avant ne s\'écrit pas sur la ligne de loyer de la trame');

	}

	/** Depuis un justificatif, les charges de la pièce cèdent la place dès la première trame, et le payeur reste devant. */
	public function testAddedLineStaysBeforeThePatternOfAProof(): void {

		foreach([0, 1, 2] as $added) {

			$kept = [self::PAYER, ...array_fill(0, $added, self::ADDED)];
			$next = count($kept);

			$this->assertEquals([
				$this->getGrid(...$kept, ...self::PATTERNS['fertilizer']),
				$this->getGrid(...$kept, ...self::PATTERNS['energy']),
				$this->getGrid(...$kept),
			], $this->playGrid(self::PROOF, ['fertilizer 1,2 '.$next, 'energy '.$next.','.($next + 1).' '.$next], '
				for(let i = 0; i < '.$added.'; i++) { await add(); }
				await choosePattern("fertilizer");
				const first = getGrid();
				await choosePattern("energy");
				const second = getGrid();
				deleteLast();
				return [first, second, getGrid()];
			'), $added.' écriture(s) ajoutée(s) : première trame, seconde trame, puis corbeille');

		}

	}

	/** Au journal, la première trame se pose après l'écriture saisie, et la suivante derrière une écriture ajoutée entre les deux. */
	public function testAddedLineStaysBeforeTheSecondPatternOfTheJournal(): void {

		$this->assertEquals([
			$this->getGrid(self::PAYER, self::ADDED, ...self::PATTERNS['fertilizer']),
			$this->getGrid(self::PAYER, self::ADDED, ...[...self::PATTERNS['fertilizer'], self::ADDED]),
		], $this->playGrid(self::JOURNAL, ['energy  1', 'fertilizer 1 2'], '
			await choosePattern("energy");
			await add();
			await choosePattern("fertilizer");
			const chosen = getGrid();
			await add();
			return [chosen, getGrid()];
		'), 'l\'écriture ajoutée passe devant la trame, et la suivante se pose derrière');

	}

	/** À la banque, la première trame prend la place de l'écriture ouverte, et une écriture ajoutée ensuite passe en tête. */
	public function testAddedLineTakesTheFirstPlaceAtTheBank(): void {

		$this->assertEquals([
			$this->getGrid(self::ADDED, ...self::PATTERNS['energy']),
			$this->getGrid(self::ADDED, ...self::PATTERNS['fertilizer']),
		], $this->playGrid(self::BANK, ['fertilizer 0 0', 'energy 0,1 1', 'fertilizer 1 1'], '
			await choosePattern("fertilizer");
			await add();
			await choosePattern("energy");
			const second = getGrid();
			await choosePattern("fertilizer");
			return [second, getGrid()];
		'), 'l\'écriture ajoutée passe devant la deuxième trame, et reste devant la troisième');

	}

	/** Le panneau de la banque ouvre une écriture du montant de l'opération : à côté d'une trame, ce montant serait en trop. */
	public function testFirstPatternReplacesTheLineOpenedByTheBank(): void {

		foreach([[1, TRUE], [2, TRUE], [1, FALSE]] as [$added, $hasVat]) {

			$this->assertEquals(
				$this->getGrid(...$this->getLines([...array_fill(0, $added, self::ADDED), ...self::PATTERNS['fertilizer']], $hasVat)),
				$this->playGrid(self::BANK, ['fertilizer 0 '.$added], '
					for(let i = 0; i < '.$added.'; i++) { await add(); }
					await choosePattern("fertilizer");
					return getGrid();
				', $hasVat),
				$added.' écriture(s) ajoutée(s) '.($hasVat ? 'avec' : 'sans').' TVA : il ne reste qu\'elles devant la trame'
			);

		}

	}

	/** Ce qui est saisi à la main sur la première écriture la garde devant une écriture ajoutée qui a un compte. */
	public function testFirstPatternKeepsTheLineFilledAtTheBank(): void {

		$uncheck = 'click(get("[data-common-toggle]"));';

		foreach([
			'un compte' => ['type(get(`[name="accountLabel[0]"]`), "62700000");', [0 => '62700000'], []],
			'un libellé' => ['type(get(`[name="description[0]"]`), "Frais");', [4 => 'Frais'], []],
			'un montant' => ['type(get(`[name="amount[0]-calculation"]`), "20"); leave(get(`[name="amount[0]-calculation"]`));', [1 => 20.0], []],
			'un taux de TVA' => ['type(get(`[name="vatRate[0]"]`), "20"); leave(get(`[name="vatRate[0]"]`));', [1 => 93.96], []],
			'un sens' => ['click(get(`[name="type[0]"][value="credit"]`));', [2 => Operation::CREDIT], []],
			'le reste, par la baguette,' => ['click(get(`[data-magic][data-index="0"]`));', [1 => 102.45], []],
			'une date' => [$uncheck.' type(get(`[name="date[0]"]`), "2026-03-05");', [], [0 => '2026-03-05']],
			'une pièce' => [$uncheck.' type(get(`[name="document[0]"]`), "T1");', [], [1 => 'T1']],
			'un tiers' => [$uncheck.' chooseThirdParty("thirdParty[0]");', [], [2 => '7']],
			'une date commune, avant de quitter la saisie commune,' => ['type(get(`[name="commonDate"]`), "2026-03-05"); '.$uncheck, [], [0 => '2026-03-05']],
			'une pièce commune, avant de quitter la saisie commune,' => ['type(get(`[name="commonDocument"]`), "T1"); leave(get(`[name="commonDocument"]`)); '.$uncheck, [], [1 => 'T1']],
			'un tiers commun, avant de quitter la saisie commune,' => ['chooseThirdParty("commonThirdParty"); '.$uncheck, [], [2 => '7']],
		] as $filled => [$gesture, $values, $shared]) {

			$this->assertEquals(
				[$this->getGrid(array_replace(self::OPENED, $values), self::ADDED, ...self::PATTERNS['energy']), array_replace(['2026-03-02', '', ''], $shared)],
				$this->playGrid(self::BANK, ['energy  2'], '
					await add();
					'.$gesture.'
					await choosePattern("energy");
					return [getGrid(), getShared()[0]];
				'),
				$filled.' saisi sur la première écriture'
			);

		}

	}

	/**
	 * En saisie commune, la date, la pièce et le tiers ne sont pas ceux de la première écriture : elle cède la place, et les
	 * écritures de la trame les reçoivent. Un compte vidé laisse un taux de TVA et un HT que personne n'a saisis.
	 */
	public function testFirstPatternReplacesTheLineNobodyFilled(): void {

		$common = ['2026-03-05', 'T1', '7'];

		foreach([
			'champs communs remplis' => ['
				type(get(`[name="commonDate"]`), "2026-03-05");
				type(get(`[name="commonDocument"]`), "T1");
				chooseThirdParty("commonThirdParty");
			', $common],
			'champs de la première écriture remplis, puis saisie commune cochée de nouveau' => ['
				click(get("[data-common-toggle]"));
				type(get(`[name="date[0]"]`), "2026-03-05");
				type(get(`[name="document[0]"]`), "T1");
				chooseThirdParty("thirdParty[0]");
				click(get("[data-common-toggle]"));
			', $common],
			'compte choisi, puis vidé' => ['
				type(get(`[name="accountLabel[0]"]`), "62700000");
				const account = get(`[data-autocomplete-field="accountNumber[0]"]`);
				type(account, "627");
				vm.runInContext("AutocompleteField", context).apply(account, {value: "627", itemText: "627", vatRule: "'.Operation::VAT_STD_DEDUCTIBLE.'", vatRate: 20, vatClass: "44566"});
				if(get(`[name="amount[0]"]`).value !== "93.96") { throw new Error("Le compte ne change pas le HT"); }
				click(account.nextElementSibling);
			', ['2026-03-02', '', '']],
		] as $state => [$gesture, $shared]) {

			$this->assertEquals([$this->getGrid(self::ADDED, ...self::PATTERNS['energy']), [$shared, $shared]], $this->playGrid(self::BANK, ['energy 0 1'], '
				await add();
				'.$gesture.'
				await choosePattern("energy");
				return [getGrid(), getShared()];
			'), $state.' : la première écriture cède la place');

		}

	}

	/** Seule, la première écriture cède la place tant qu'elle n'a pas de compte : la trame reprend tout le montant. */
	public function testPatternReplacesTheOnlyLineOfTheBank(): void {

		$this->assertEquals($this->getGrid(...self::PATTERNS['energy']), $this->playGrid(self::BANK, ['energy 0 0'], '
			type(get(`[name="description[0]"]`), "Frais");
			await choosePattern("energy");
			return getGrid();
		'), 'un libellé saisi ne la garde pas');

	}

	/** Quand aucune écriture n'a de compte, celle qui est ajoutée part avec la première, même remplies toutes les deux : c'est la limite du lot ajout-sans-compte. */
	public function testAddedLineWithoutAccountLeavesWithTheFirstPattern(): void {

		foreach([[self::BANK, $this->getGrid(...)], [self::RECEIPTS, $this->getReceiptsGrid(...)]] as [$from, $getGrid]) {

			$this->assertEquals($getGrid(...self::PATTERNS['energy']), $this->playGrid($from, ['energy 0,1 0'], '
				await add();
				document.querySelectorAll(`[name="accountNumber[1]"], [name="accountLabel[1]"]`).forEach(field => { field.value = ""; });
				type(get(`[name="description[0]"]`), "Frais");
				await choosePattern("energy");
				return getGrid();
			'), $from.' : ni l\'écriture ajoutée, ni la première ne reste');

		}

	}

	/**
	 * Au livre des recettes, la trame ventile la ligne saisie, dont elle reprend le montant et le libellé, et prend sa place. Une
	 * seconde trame ventile le même total, que la première a réparti, et ne lit rien de la ligne ajoutée passée devant.
	 */
	public function testPatternSplitsTheLineOfTheReceipts(): void {

		foreach([[[], TRUE], [[self::ADDED], TRUE], [[self::ADDED], FALSE]] as [$kept, $hasVat]) {

			$added = count($kept);

			$this->assertEquals([
				$this->getReceiptsGrid(...$this->getLines([...$kept, ...self::PATTERNS['fertilizer']], $hasVat)),
				$this->getReceiptsGrid(...$this->getLines([...$kept, ...self::PATTERNS['energy']], $hasVat)),
				[['90', 'Achat'], ['90', 'Engrais']],
			], $this->playGrid(self::RECEIPTS, ['fertilizer 0 '.$added, 'energy '.$added.','.($added + 1).' '.$added], '
				click(get(`[name="type[0]"][value="debit"]`));
				type(get(`[name="amount[0]-calculation"]`), "90");
				leave(get(`[name="amount[0]-calculation"]`));
				type(get(`[name="description[0]"]`), "Achat");
				for(let i = 0; i < '.$added.'; i++) { await add(); }
				await choosePattern("fertilizer");
				const first = getGrid();
				await choosePattern("energy");
				return [first, getGrid(), requests.filter(({body}) => body.has("pattern")).map(({body}) => [body.get("amount"), body.get("description")])];
			', $hasVat), $added.' ligne(s) ajoutée(s) '.($hasVat ? 'avec' : 'sans').' TVA');

		}

	}

	/** Au livre, une seconde trame ventile le TTC des lignes qu'elle remplace, et leur HT sans TVA, au centime. La liste se compare au même montant. */
	public function testSecondPatternSplitsTheAmountIncludingVat(): void {

		foreach([[TRUE, ['36.36', '30.3', '36.36']], [FALSE, ['30.3', '30.3', NULL]]] as [$hasVat, $expected]) {

			$this->assertEquals($expected, $this->playGrid(self::RECEIPTS, ['seeds 0 1', 'energy 1,2 1'], '
				click(get(`[name="type[0]"][value="debit"]`));
				type(get(`[name="amount[0]-calculation"]`), "30.3");
				leave(get(`[name="amount[0]-calculation"]`));
				await add();
				await choosePattern("seeds");
				const listed = getListAmount();
				await choosePattern("energy");
				const {body} = requests.findLast(({body}) => body.has("pattern"));
				return [listed, body.get("amount"), body.get("amountIncludingVAT")];
			', $hasVat), ($hasVat ? 'avec' : 'sans').' TVA : le montant de la liste, puis le HT et le TTC demandés');

		}

	}

	/** Devant une autre qui a un compte, une ligne ajoutée peut attendre le sien : passée en tête devant une trame, elle n'est pas prise pour celle que le panneau a ouverte. */
	public function testAddedLineWithoutAccountIsNotTheOpenedOne(): void {

		$withoutAccount = array_replace(self::ADDED, [0 => '']);

		$this->assertEquals($this->getReceiptsGrid($withoutAccount, self::ADDED, ...self::PATTERNS['energy']), $this->playGrid(self::RECEIPTS, ['energy 0 0', 'fertilizer 0 2', 'energy 2,3 2'], '
			click(get(`[name="type[0]"][value="debit"]`));
			type(get(`[name="amount[0]-calculation"]`), "90");
			leave(get(`[name="amount[0]-calculation"]`));
			await choosePattern("energy");
			await add();
			await add();
			get(`[name="accountNumber[1]"]`).setAttribute("value", "");
			await choosePattern("fertilizer");
			await choosePattern("energy");
			return getGrid();
		'), 'elle reste, avec son montant et son libellé, à la seconde et à la troisième trame');

	}

	/** Vider le champ rend une écriture vide derrière celle qui est ajoutée. La liste se compare encore à l'opération, et non à l'ajout. */
	public function testClearedPatternOfTheBankLeavesTheAddedLine(): void {

		$this->assertEquals([
			$this->getGrid(self::ADDED, ['', '', Operation::DEBIT, '', 'Virement']),
			'112.75',
			$this->getGrid(self::ADDED, ...self::PATTERNS['energy']),
		], $this->playGrid(self::BANK, ['fertilizer 0 1', ' 1,2 1', 'energy 1 1'], '
			await add();
			await choosePattern("fertilizer");
			await choosePattern("");
			const cleared = [getGrid(), getListAmount()];
			await choosePattern("energy");
			return [...cleared, getGrid()];
		'), 'la trame suivante remplace l\'écriture vide');

	}

	/** La liste grise les trames dont les montants précis dépassent ce qu'elles ventileraient : une écriture ajoutée n'y compte pas. */
	public function testListComparesThePatternsToWhatTheyWouldSplit(): void {

		$amounts = [];

		foreach([self::BANK => 'fertilizer 0 1', self::RECEIPTS => 'fertilizer 0 1', self::PROOF => 'fertilizer 1,2 2', self::JOURNAL => 'fertilizer  2'] as $from => $requested) {

			$amounts[$from] = $this->playGrid($from, [$requested], '
				const opened = getListAmount();
				await add();
				await choosePattern("fertilizer");
				return [opened, getListAmount()];
			');

		}

		$this->assertEquals([
			self::BANK => ['112.75', '112.75'],
			self::RECEIPTS => [NULL, '90'],
			self::PROOF => ['90', '90'],
			self::JOURNAL => ['112.75', '112.75'],
		], $amounts, 'à l\'ouverture, puis derrière une écriture ajoutée : l\'opération à la banque, l\'écriture saisie au journal, ailleurs ce que la prochaine trame remplacerait');

	}

	public function testRemovedLineLeavesNoGap(): void {

		$this->assertEquals([
			$this->getGrid(self::PAYER, ...self::PATTERNS['fertilizer']),
			$this->getGrid(self::PAYER, self::ADDED, ...self::PATTERNS['energy']),
		], $this->playGrid(self::PROOF, ['fertilizer 1,2 1', 'energy 1,2 2'], '
			await add();
			deleteLast();
			await choosePattern("fertilizer");
			const removed = getGrid();
			await add();
			await choosePattern("energy");
			return [removed, getGrid()];
		'), 'une écriture ajoutée puis retirée, une trame, puis une autre écriture et une autre trame');

	}

	/** Toute la colonne suit, et pas seulement ce que le formulaire envoie : ses boutons et ses recherches visent son rang. */
	public function testNothingOfTheLineNamesItsFormerRank(): void {

		foreach([
			self::PROOF => [['fertilizer 1,2 2'], 'await add(); const column = getColumn(3); const before = getNames(column); await choosePattern("fertilizer");'],
			self::BANK => [['fertilizer 0 0', 'energy 0,1 2'], 'await choosePattern("fertilizer"); await add(); await add(); const column = getColumn(3); const before = getNames(column); await choosePattern("energy");'],
		] as $from => [$requested, $gestures]) {

			$this->assertEquals([TRUE, [], '1', 'Écriture #2'], $this->playGrid($from, $requested, '
				const getColumn = index => get(`.operation-create[data-index="${index}"]`);
				const getNames = column => [column, ...column.getDescendants()].flatMap(node => Object.entries(node.values)
					.filter(([name, value]) => name !== "value" && /(^|[\[("\' ])3($|[\])"\'])/.test(value))
					.map(([name, value]) => name +"="+ value));
				'.$gestures.'
				return [before.length > 40, getNames(column), column.dataset.tab, column.querySelector("h3").textContent];
			'), $from.' : la colonne nommait le rang 3, plus rien ne le nomme une fois au rang 1');

		}

	}

	/** Le choix d'un tiers s'écrit dans une liste que son champ retrouve par son identifiant, dont la fin peut être le chiffre du rang. */
	public function testThirdPartyIsStillChosenOnTheRenumberedLine(): void {

		$this->assertEquals(['', '7', '7', '7'], $this->playGrid(self::PROOF, ['fertilizer 1,2 2'], '
			await add();
			const field = get(`[data-autocomplete-field="thirdParty[3]"]`);
			get("#"+ field.dataset.autocompleteItems).id = "autocomplete-6f3";
			field.dataset.autocompleteItems = "autocomplete-6f3";
			await choosePattern("fertilizer");
			chooseThirdParty("thirdParty[1]");
			return getShared().map(([, , thirdParty]) => thirdParty);
		'), 'le tiers choisi après la trame est enregistré sur l\'écriture ajoutée, et reporté sur les suivantes');

	}

	/** Le numéro de pièce tapé reste sur sa ligne : celui d'une écriture gardée, et celui de la ligne que la trame remplace. */
	public function testDocumentStaysOnItsLine(): void {

		$this->assertEquals([['', 'T1', 'A1'], ['', 'A1', 'T1', '']], $this->playGrid(self::JOURNAL, ['energy  1', 'refused 1 2', 'fertilizer 1 2'], '
			const getDocuments = () => [...document.querySelectorAll(`[name^="document["]`)].map(field => field.value);
			await choosePattern("energy");
			await add();
			type(get(`[name="document[1]"]`), "T1");
			type(get(`[name="document[2]"]`), "A1");
			await choosePattern("refused");
			const refused = getDocuments();
			await choosePattern("fertilizer");
			return [refused, getDocuments()];
		'), 'après une trame refusée, qui laisse la grille, puis après une trame acceptée');

	}

	/** Entre l'envoi de la trame et sa réponse, une écriture peut encore être ajoutée. */
	public function testLineAddedDuringTheRequestStaysBehindThePattern(): void {

		$this->assertEquals([
			['Écriture #1', '40100000'], ['Écriture #2', '60111000'], ['Écriture #3', '60112000'], ['Écriture #4', '60680000'],
		], $this->playGrid(self::PROOF, ['fertilizer 1,2 1'], '
			const rank = sendPattern("fertilizer");
			await add();
			await answerPattern(rank);
			return getLines().map(([title, accountLabel]) => [title, accountLabel]);
		'), 'chaque écriture a son rang, aucune n\'en recouvre une autre');

	}

	/** Sur un écran tactile, le champ ouvert a quitté sa colonne pendant que la réponse la renumérote, et y revient ensuite. */
	public function testFieldOpenedFullscreenFollowsItsLine(): void {

		$this->assertEquals([['description[1]', 'description[1]', '1'], ['Facture', 'Vis [3]', 'Engrais', 'Amendement']], $this->playGrid(self::PROOF, ['fertilizer 1,2 2'], '
			await add();
			const rank = sendPattern("fertilizer");
			const field = get(`[name="description[3]"]`);
			const placeholder = document.createElement("div");
			placeholder.id = field.id +"-placeholder";
			field.before(placeholder);
			document.body.append(field);
			vm.runInContext("AutocompleteField", context).opened = field;
			await answerPattern(rank);
			placeholder.after(field);
			return [[field.name, field.dataset.autocompleteField, field.dataset.index], getLines().map(line => line.at(-1))];
		'), 'le libellé ouvert est encore celui de l\'écriture ajoutée');

	}

	/** Demandé avant la réponse, l'enregistrement partirait avec les écritures que la trame remplace : il ne part pas, et un autre clic enregistre la grille reçue. */
	public function testPatternIsSavedOnceShown(): void {

		foreach([
			self::JOURNAL => ['energy  1', 'accountLabel[1]', '60610000'],
			self::RECEIPTS => ['energy 0 0', 'accountNumber[0]', '60610000'],
			self::PROOF => ['energy 1,2 1', 'accountLabel[1]', '60610000'],
			self::BANK => ['energy 0 0', 'accountLabel[0]', '60610000'],
		] as $from => [$requested, $field, $account]) {

			foreach([TRUE, FALSE] as $hasVat) {

				$this->assertEquals([[], TRUE, FALSE, 0, [['energy', $account]]], $this->playGrid($from, [$requested], '
					const rank = sendPattern("energy");
					save();
					const before = [getSent("'.$field.'"), isWaiting()];
					await answerPattern(rank);
					return [...before, isWaiting(), saveShown(), getSent("'.$field.'").map(([account]) => [get("#pattern-choice").value, account])];
				', $hasVat), $from.', '.($hasVat ? 'avec' : 'sans').' TVA : le clic donné pendant l\'attente n\'enregistre pas, le suivant enregistre l\'écriture de la trame');

			}

		}

	}

	public function testRefusedPatternDropsTheSave(): void {

		$this->assertEquals([[0, FALSE], [['40100000']]], $this->playGrid(self::JOURNAL, ['refused  1'], '
			const rank = sendPattern("refused");
			save();
			await answerPattern(rank);
			const dropped = [getSent().length, isWaiting()];
			save();
			return [dropped, getSent("accountLabel[0]")];
		'), 'le refus s\'affiche et rien ne part, puis l\'enregistrement suivant prend la grille restée en place sans redemander la trame');

		$this->assertEquals([0, '60610000'], $this->playGrid(self::JOURNAL, ['refused  1', 'energy  1'], '
			const refused = sendPattern("refused");
			save();
			await answerPattern(refused);
			const rank = sendPattern("energy");
			await answerPattern(rank);
			return [getSent().length, get(`[name="accountLabel[1]"]`).value];
		'), 'la trame choisie ensuite s\'affiche sans que l\'enregistrement tombé reparte');

	}

	public function testFailedPatternIsAskedAgain(): void {

		$this->assertEquals([0, ['Échec'], '60610000', 0, [['60610000']]], $this->playGrid(self::JOURNAL, ['energy  1'], '
			const rank = sendPattern("energy");
			save();
			await cut(rank);
			const {length} = getSent();
			save();
			await answerPattern(requests.length - 1);
			const shown = [get(`[name="accountLabel[1]"]`).value, getSent().length];
			save();
			return [length, failures, ...shown, getSent("accountLabel[1]")];
		'), 'après une coupure, dite à l\'écran, l\'enregistrement suivant redemande la trame sans partir, et l\'écriture affichée part au clic d\'après');

		$this->assertEquals([0, 0, [['40100000']]], $this->playGrid(self::JOURNAL, ['energy  1'], '
			const rank = sendPattern("energy");
			await cut(rank);
			save();
			const again = requests.length - 1;
			const {length} = getSent();
			await answer(again, answers.refused);
			const refused = getSent().length;
			save();
			return [length, refused, getSent("accountLabel[0]")];
		'), 'redemandée puis refusée, la trame ne l\'est plus : l\'enregistrement suivant part avec la grille en place');

	}

	/** Un compte choisi à la main remplace la trame dont la réponse manque, et son champ vidé la retire. */
	public function testPatternReplacedByHandIsNotAskedAgain(): void {

		foreach([
			'choose(`[data-autocomplete-field="accountLabel[0]"]`, "40100000")' => 'un compte choisi à la main la remplace',
			'choose("#pattern-choice", "")' => 'vidée par la croix, elle n\'est plus redemandée',
			'type(get("#pattern-choice"), "")' => 'effacée au clavier, elle n\'est plus redemandée',
			// Sur un écran tactile, le champ ouvert a quitté le formulaire, et y revient ensuite
			'const field = get("#pattern-choice"); const placeholder = document.createElement("div"); field.before(placeholder); document.body.append(field); type(field, ""); placeholder.after(field)' => 'effacée dans son champ en plein écran, elle n\'est plus redemandée',
		] as $gesture => $message) {

			foreach([
				'await cut(rank); '.$gesture.';' => 'une trame dont la réponse a manqué : ',
				$gesture.'; await cut(rank);' => 'une trame dont la réponse manque après le geste : ',
			] as $steps => $case) {

				$this->assertEquals([0, 1], $this->playGrid(self::JOURNAL, ['energy  1'], '
					const choose = (selector, value) => get(selector).dispatchEvent(new CustomEvent("autocompleteSelect", {bubbles: true, detail: {value: value, itemText: value}}));
					const rank = sendPattern("energy");
					const {length} = requests;
					'.$steps.'
					save();
					return [requests.slice(length).filter(({url}) => url.includes("selectPattern")).length, getSent().length];
				'), $case.$message);

			}

		}

		$this->assertEquals([1, 0], $this->playGrid(self::JOURNAL, ['energy  1'], '
			const rank = sendPattern("energy");
			await cut(rank);
			const {length} = requests;
			type(get("#pattern-choice"), "ener");
			save();
			return [requests.slice(length).filter(({url}) => url.includes("selectPattern")).length, getSent().length];
		'), 'une frappe abandonnée dans son champ la laisse à redemander');

	}

	/** La grille reçue est relue avant d'être enregistrée, car la trame peut effacer ce qui a été saisi autour d'elle. */
	public function testGridOfThePatternIsSavedOnceShown(): void {

		$description = 'type(get(`[name="description[0]"]`), "Frais");';
		$account = 'get(`[data-autocomplete-field="accountLabel[0]"]`).dispatchEvent(new CustomEvent("autocompleteSelect", {bubbles: true, detail: {value: "40100000", itemText: "40100000"}}));';

		foreach([
			'un libellé tapé avant la trame' => [$description, ''],
			'un libellé tapé pendant l\'attente' => ['', $description],
			'un compte choisi à la main pendant l\'attente' => ['', $account],
		] as $message => [$before, $after]) {

			$this->assertEquals([FALSE, [['60610000', 'Électricité']], 0, [['60610000', 'Électricité']]], $this->playGrid(self::BANK, ['energy 0 0'], '
				'.$before.'
				const rank = sendPattern("energy");
				'.$after.'
				save();
				await answerPattern(rank);
				const shown = getLines().map(line => [line[1], line.at(-1)]);
				return [isWaiting(), shown, saveShown(), getSent("accountLabel[0]", "description[0]")];
			'), $message.' est effacé : rien ne part à la réponse, et le clic suivant enregistre la grille affichée');

		}

	}

	/** Depuis un justificatif, une trame choisie quand le verrou de la première est rendu ne l'annule pas : les deux répondent. */
	public function testAnswerOfAnotherPatternDoesNotFreeTheSave(): void {

		foreach(['answer(0, answers.rent)' => 'la réponse', 'cut(0)' => 'la coupure'] as $end => $message) {

			$this->assertEquals([['rent', 'fuel'], TRUE, FALSE, 0, 1], $this->play('
				choosePattern("rent");
				await wait(10000);
				choosePattern("fuel");
				save();
				const asked = requests.map(({body}) => body.get("pattern"));
				await '.$end.';
				const waiting = isWaiting();
				await answer(1, answers.fuel);
				return [asked, waiting, isWaiting(), saveShown(), getSent().length];
			', isProof: TRUE), $message.' de la première trame ne rouvre pas le bouton, celle de la seconde si');

		}

	}

	/** Depuis un justificatif, la trame et « Payé par » refont chacun leurs lignes, et répondent dans un ordre quelconque. */
	public function testPatternAndPayerAreSavedOnceShown(): void {

		foreach([[0, 1], [1, 0]] as [$first, $second]) {

			$this->assertEquals([TRUE, FALSE, 0, 1], $this->play('
				choosePattern("3");
				click(get(`[name="paidBy"][value="supplier"]`));
				save();
				const replies = [answers.fuel, answers.nothing];
				await answer('.$first.', replies['.$first.']);
				const waiting = isWaiting();
				await answer('.$second.', replies['.$second.']);
				return [waiting, isWaiting(), saveShown(), getSent().length];
			', isProof: TRUE), 'la réponse '.$first.' arrivée la première ne suffit pas');

		}

	}

	/** L'écran montre le payeur coché sans que sa ligne ait changé, que l'enregistrement le trouve au clic ou une fois la trame arrivée. */
	public function testFailedPayerIsAskedAgainAfterThePattern(): void {

		foreach(['' => [1, 'l\'attente avant'], 'window.listeners.reverse();' => [2, 'l\'attente après']] as $order => [$requested, $message]) {

			$this->assertEquals([$requested, 0, ['supplier', 'supplier'], 0, 1], $this->play($order.'
				click(get(`[name="paidBy"][value="supplier"]`));
				await cut(0);
				choosePattern("3");
				save();
				const waiting = [requests.length - 1, getSent().length];
				await answer(1, answers.fuel);
				if(requests.length === 2) {
					save();
				}
				const asked = requests.filter(({url}) => url.includes("selectPaidBy")).map(({body}) => body.get("paidBy"));
				await answer(2, answers.nothing);
				const {length} = getSent();
				save();
				return [...waiting, asked, length, getSent().length];
			', isProof: TRUE), 'le payeur dont la réponse a manqué est redemandé une fois, et rien ne part avant le clic d\'après, écoute de '.$message);

		}

	}

	/**
	 * La grille attendue : chaque écriture sous son titre, avec ce que l'enregistrement lit à son rang, un onglet par écriture,
	 * la corbeille sur la dernière, sauf quand elle est seule, et le rang du prochain ajout.
	 */
	private function getGrid(array ...$lines): array {
		return $this->getNamedGrid('Écriture #', $lines);
	}

	/** Sans TVA, une écriture n'a pas de règle. */
	private function getLines(array $lines, bool $hasVat): array {
		return $hasVat ? $lines : array_map(fn(array $line): array => array_replace($line, [3 => '']), $lines);
	}

	private function getReceiptsGrid(array ...$lines): array {
		return $this->getNamedGrid('Ligne ', $lines);
	}

	private function getNamedGrid(string $name, array $lines): array {

		$names = array_map(fn(int $index): string => $name.($index + 1), array_keys($lines));

		return [
			'lines' => array_map(fn(string $name, array $line): array => [$name, ...array_map(strval(...), $line)], $names, $lines),
			'tabs' => $names,
			'deletable' => (count($lines) > 1) ? [array_last($names)] : [],
			'next' => (string)count($lines),
		];

	}

	/**
	 * La grille des vues, ouverte depuis `$from` : sans justificatif, l'écriture saisie avant la trame ; depuis un justificatif,
	 * le payeur et les deux charges de la pièce ; à la banque, une écriture sans compte ; au livre, une ligne vide.
	 *
	 * @param string[] $requested Les trames que l'écran doit demander : leur nom, les rangs à retirer, celui de leur première écriture
	 */
	private function playGrid(string $from, array $requested, string $scenario, bool $hasVat = TRUE): ?array {

		$eFinancialYear = new \financialYear\FinancialYear([
			'id' => PHP_INT_MAX, 'accountingMode' => ($from === self::RECEIPTS) ? \financialYear\FinancialYear::CASH_RECEIPTS : \financialYear\FinancialYear::ACCOUNTING, 'accountingType' => \financialYear\FinancialYear::CASH, 'plan' => \financialYear\FinancialYear::AGRICULTURAL,
			'startDate' => '2026-01-01', 'endDate' => '2026-12-31',
		]);
		$eStructure = new \structure\Structure(['id' => PHP_INT_MAX, 'eFinancialYear' => $eFinancialYear]);
		$eCashflow = new \bank\Cashflow([
			'id' => PHP_INT_MAX, 'type' => \bank\Cashflow::DEBIT, 'amount' => -112.75, 'date' => '2026-03-02', 'memo' => 'Virement', 'name' => 'Virement',
			'account' => new \bank\BankAccount(['id' => PHP_INT_MAX, 'accountNumber' => '51200000']),
			'cReconciliation' => new \Collection(), 'cOperationCashflow' => new \Collection(),
		]);
		$eCashflowGrid = ($from === self::BANK) ? $eCashflow : new \bank\Cashflow();

		$getOperation = fn(bool $isPattern, ?string $accountLabel = NULL, ?float $amount = NULL, ?string $type = NULL, ?string $vatRule = NULL, string $description = '', float $vatRate = 0.0): Operation => new Operation([
			// Au livre, une ligne n'a que son compte, sans libellé de compte
			'account' => ($accountLabel === NULL or $from !== self::RECEIPTS) ? new \account\Account() : new \account\Account(['id' => PHP_INT_MAX, 'class' => $accountLabel, 'description' => '', 'vatClass' => NULL, 'vatRate' => NULL]),
			'thirdParty' => new \thirdParty\ThirdParty(), 'cJournalCode' => new \Collection(),
			'accountNumber' => ($accountLabel === NULL) ? NULL : substr($accountLabel, 0, 4), 'accountLabel' => $accountLabel,
			'amount' => $amount, 'amountIncludingVAT' => ($amount === NULL) ? NULL : round($amount * (1 + $vatRate / 100), 2), 'type' => $type, 'vatRule' => $vatRule, 'vatRate' => $vatRate, 'description' => $description, 'document' => NULL,
			'date' => '2026-03-02', 'fromPattern' => $isPattern,
		]);
		$getPattern = fn(string $name): \Collection => new \Collection(array_map(fn(array $line): Operation => $getOperation(TRUE, ...$line), self::PATTERNS[$name]));

		$data = [
			'eStructure' => $eStructure, 'e' => $eCashflow, 'cCashflowGroup' => new \Collection([$eCashflow]), 'cPaymentMethod' => new \Collection(), 'hasVat' => $hasVat, 'restrictsIntracomGoods' => TRUE,
			'patternVatGap' => NULL, 'patternRefusal' => NULL, 'patternFromProof' => ($from === self::PROOF), 'isAssociate' => FALSE, 'proofWriting' => NULL,
			'eCashflowSimilar' => new \bank\Cashflow(), 'eJournalCode' => new JournalCode(),
		];

		$structure = $_GET['structure'] ?? NULL;
		$_GET['structure'] = (string)$eStructure['id'];

		\structure\Structure::setConnected($eStructure);

		// Une charge demande si la structure a un bien à lui proposer, et le lit en base une fois
		new \ReflectionProperty(\asset\ExpenseLib::class, 'hasAssetsByStructure')->setValue(NULL, [PHP_INT_MAX => FALSE]);

		try {

			$form = new \util\FormUi();

			$h = $form->openAjax(($from === self::BANK) ? '/bank/cashflow:doAllocate' : '/journal/operation:doCreate', ['id' => ($from === self::BANK) ? 'bank-cashflow-allocate' : 'journal-operation-create', 'data-has-vat' => (int)$hasVat, 'data-is-cash-receipts' => (int)($from === self::RECEIPTS), 'data-cashflow' => (int)($from === self::BANK)]);
				$h .= $form->hidden('type', $eCashflow['type']).'<span name="cashflow-amount">112.75</span>';
				$h .= match($from) {
					self::JOURNAL => PatternUi::getChoiceField($form, $eStructure, '/journal/operation:selectPattern', attributes: ['data-pattern-carry' => ''], wrapper: 'patternChoice', context: 'pattern-choice-context'),
					self::RECEIPTS => PatternUi::getChoiceField($form, $eStructure, '/journal/operation:selectPattern', attributes: ['data-pattern-carry' => '', 'data-pattern-replace' => ''], wrapper: 'patternChoice', context: 'pattern-choice-context'),
					self::PROOF => PatternUi::getProofChoiceField($form, $eStructure, '/journal/operation:selectPattern?proof=1', new \thirdParty\ThirdParty()),
					self::BANK => new OperationWriteUi()->getOperationGeneral(
						$eFinancialYear, new \Collection(), new \Collection(), ['paymentDate' => '2026-03-02'], $form, 'create', TRUE,
						additional: PatternUi::getChoiceField($form, $eStructure, '/bank/cashflow:selectPattern?id=1', wrapper: 'patternChoice', context: 'pattern-choice-context'), hasCommon: TRUE,
					),
				};
				$h .= OperationWriteUi::getUpdateGrid($eFinancialYear, $form, new \Collection(), match($from) {
					self::JOURNAL => new \Collection([$getOperation(FALSE, ...self::PAYER)]),
					self::PROOF => new \Collection([$getOperation(FALSE, ...self::PAYER), ...$getPattern('fertilizer')]),
					self::BANK => new \Collection([$getOperation(FALSE, NULL, ...array_slice(self::OPENED, 1))]),
					self::RECEIPTS => new \Collection([$getOperation(FALSE)]),
				}, $eCashflowGrid, new Operation(), $hasVat, 'create', TRUE);
				$h .= '<a id="add-operation" data-ajax="/" post-index="'.(($from === self::PROOF) ? 3 : 1).'"></a>'.$form->submit('', ['data-text-singular' => '', 'data-text-plural' => '']);
			$h .= $form->close();

			$fw = new \FailWatch();
			Pattern::fail('patternInactive', wrapper: 'patternChoice');

			$answers = ['refused' => $this->getAnswer(fn(\AjaxTemplate $t) => $t->js()->errors($fw))];

			foreach(range(1, 4) as $index) {
				$answers['add '.$index] = $this->getScreenAnswer(...(($from === self::BANK) ? ['bank/cashflow', 'addAllocate'] : ['journal/operation', 'addOperation']), data: ['index' => $index, 'eOperation' => $getOperation(FALSE)] + $data);
			}

			foreach($requested as $request) {

				[$name, $removed, $next] = explode(' ', $request);

				$answers[$request] = ($name === 'refused') ? $answers['refused'] : $this->getScreenAnswer(($from === self::BANK) ? 'bank/cashflow' : 'journal/operation', 'selectPattern', [
					// À la banque, le champ vidé rend une écriture vide (page bank/cashflow:selectPattern)
					'ePatternSelected' => ($name === '') ? new Pattern() : new Pattern(['id' => PHP_INT_MAX, 'name' => $name, 'document' => NULL]),
					'cPatternOperation' => ($name === '') ? new \Collection([new Operation(['account' => new \account\Account(), 'thirdParty' => new \thirdParty\ThirdParty(), 'cJournalCode' => new \Collection(), 'amountIncludingVAT' => ''])]) : $getPattern($name),
					'patternRemove' => PatternLib::parseRemovedIndexes($removed), 'patternNext' => (int)$next,
				] + $data);

			}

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
			['framework/util/static/js/form.js', 'accounting/journal/static/js/operation.js', 'accounting/journal/static/js/amount.js', 'accounting/journal/static/js/pattern.js', 'accounting/bank/static/js/cashflow.js'],
			// Le script écrit lui-même les deux légendes du contrôle des montants
			['grid' => $h, 'automatic' => '&nbsp;Mode automatique', 'incoherent' => '&nbsp;Montants incohérents'],
			$answers,
			'
				vm.runInContext('.json_encode($instruction[0].';'.file_get_contents(LIME_DIRECTORY.'/accounting/journal/static/js/instruction.js').file_get_contents(LIME_DIRECTORY.'/accounting/bank/static/js/instruction.js')).', context);

				// La rangée des onglets et ce qu\'un geste masque se jugent dans Chrome
				context.Lime.Tab = {select: () => {}};
				context.startWaiter = () => () => {};
				context.evalScope = run;
				Element.prototype.isVisible = function() { return this.closest(".hide") === null; };
				Object.assign(CustomEvent.prototype, {preventDefault: () => {}, stopImmediatePropagation: () => {}});

				// Les gestes du scénario sont ceux d\'un utilisateur, et verrouillent les champs qu\'ils touchent
				CustomEvent.prototype.isTrusted = true;

				// Les scripts n\'y lisent qu\'un montant, ou s\'il y a quelque chose
				const {set} = Object.getOwnPropertyDescriptor(Element.prototype, "innerHTML");
				Object.defineProperties(Element.prototype, {
					innerHTML: {set: set, get() { return this.nodes.map(node => node.tagName ?? node.textContent).join(""); }},
					children: {get() { return this.getElements(); }},
					validity: {get() { return {badInput: false}; }},
					valueAsNumber: {get() { return parseFloat(this.value); }},
					previousElementSibling: {get() { return this.parentNode.getElements()[this.parentNode.getElements().indexOf(this) - 1] ?? null; }}
				});

				FORMS.push([/^:last-child/, node => node.parentNode.getElements().at(-1) === node]);

				// Un navigateur ferme le dernier crochet d\'un sélecteur, que `amount.js` laisse parfois ouvert
				const {matches} = Element.prototype;
				Element.prototype.matches = function(selector, scope = this) { return matches.call(this, selector.replace(/="[^"]*"$/, "$&]"), scope); };

				const requested = '.json_encode($requested).';

				const accountField = '.json_encode(($from === self::RECEIPTS) ? 'accountNumber' : 'accountLabel').';

				const sendPattern = name => {
					get("#pattern-choice").dispatchEvent(new CustomEvent("autocompleteSelect", {bubbles: true, detail: {value: name}}));
					return requests.length - 1;
				};

				const answerPattern = async rank => {

					const {body} = requests[rank];
					const request = [body.get("pattern"), body.get("patternRemove"), body.get("patternNext")].join(" ");

					if(request !== requested.shift()) {
						throw new Error("L\'écran demande la trame « "+ request +" »");
					}

					await answer(rank, answers[request]);

				};

				const choosePattern = name => answerPattern(sendPattern(name));

				const getListAmount = () => {
					const field = get("#pattern-choice");
					const body = new URLSearchParams();
					field.dispatchEvent(new CustomEvent("autocompleteBeforeQuery", {bubbles: true, detail: {body: body, input: field, query: ""}}));
					return body.get("amount");
				};

				const add = async () => {

					click(get("#add-operation"));

					const index = requests.at(-1).body.get("index");
					const [accountLabel, amount, type_, vatRule, description] = '.json_encode(self::ADDED).';

					await answer(requests.length - 1, answers["add "+ index]);

					if(accountField === "accountLabel") {
						type(get(`[name="accountLabel[${index}]"]`), accountLabel);
					} else {
						vm.runInContext("AutocompleteField", context).apply(get(`[data-autocomplete-field="accountNumber[${index}]"]`), {value: accountLabel, itemText: accountLabel, vatRule: vatRule});
					}

					click(get(`[name="type[${index}]"][value="${type_}"]`));
					type(get(`[name="amount[${index}]-calculation"]`), String(amount));
					leave(get(`[name="amount[${index}]-calculation"]`));
					document.querySelectorAll(`[name="vatRule[${index}]"]`).forEach(field => choose(field, vatRule));
					type(get(`[name="description[${index}]"]`), description);

				};

				const getColumns = () => [...document.querySelectorAll("#operation-create-list .operation-create[data-index]")];
				const getDeletable = () => getColumns().filter(column => column.querySelector("[data-operation-delete]").classList.contains("hide") === false);
				const deleteLast = () => click(getDeletable()[0].querySelector("[data-operation-delete] a"));

				// L\'écran donne la colonne, le formulaire envoyé donne ses valeurs, lues au rang où le serveur les attend
				const getLines = () => {
					const sent = new context.FormData(get("form"));
					return getColumns().map((column, index) => [
						column.querySelector("h3").textContent,
						...[accountField, "amount", "type", "vatRule", "description"].map(name => sent.getAll(`${name}[${index}]`).join(" puis "))
					]);
				};

				const chooseThirdParty = field => vm.runInContext("AutocompleteField", context).apply(get(`[data-autocomplete-field="${field}"]`), {value: "7", itemText: "Graines du Vallon"});

				// La date, la pièce et le tiers de chaque écriture, que la saisie commune masque
				const getShared = () => {
					const sent = new context.FormData(get("form"));
					return getColumns().map((column, index) => ["date", "document", "thirdParty"].map(name => sent.getAll(`${name}[${index}]`).join(" puis ")));
				};

				const getGrid = () => ({
					lines: getLines(),
					tabs: [...document.querySelectorAll(".operation-create-tabs .tab-item-name")].map(name => name.textContent),
					deletable: getDeletable().map(column => column.querySelector("h3").textContent),
					next: get("#add-operation").getAttribute("post-index")
				});

				'.self::SUBMIT.'

				open(screens.grid);
				'.$scenario
		);

	}

	private function play(string $scenario, bool $isProof = FALSE): ?array {

		$getLine = fn(string $account): string => '<div class="operation-create" data-index="0" data-pattern>'.
			'<input data-wrapper="accountNumber[0]" placeholder=""/>'.
			'<input data-wrapper="accountLabel[0]" name="accountLabel[0]" value="'.$account.'"/>'.
			'<input data-third-party="journal-operation-create" data-associate data-index="0"/>'.
		'</div>';

		$eStructure = new \structure\Structure(['id' => PHP_INT_MAX, 'eFinancialYear' => new \financialYear\FinancialYear()]);
		$structure = $_GET['structure'] ?? NULL;
		$_GET['structure'] = (string)$eStructure['id'];

		\structure\Structure::setConnected($eStructure);

		// Une charge demande si la structure a un bien à lui proposer, et le lit en base une fois
		new \ReflectionProperty(\asset\ExpenseLib::class, 'hasAssetsByStructure')->setValue(NULL, [PHP_INT_MAX => FALSE]);

		try {

			$form = new \util\FormUi();

			$h = $form->openAjax('/bank/cashflow:doAllocate', ['id' => 'bank-cashflow-allocate', 'data-has-vat' => 0]);
				$h .= $form->hidden('financialYear', 1);
				$h .= $isProof
					? PatternUi::getProofChoiceField($form, $eStructure, '/journal/operation:selectPattern?proof=1', new \thirdParty\ThirdParty())
					: PatternUi::getChoiceField($form, $eStructure, '/bank/cashflow:selectPattern?id=1', wrapper: 'patternChoice', context: 'pattern-choice-context');
				$h .= '<div id="proof-without" data-url="/bank/cashflow:selectWithoutProof?id=1">';
					$h .= new \proof\ProofUi()->getWithoutProofTreatmentField($form, new \bank\Cashflow(['proofStatus' => \bank\Cashflow::MISSING, 'proofReason' => \proof\OperationMissing::LOST]), [
						'isCivil' => TRUE, 'level' => 'normal', 'kind' => \proof\WithoutProofLib::UNKNOWN, 'cumul' => 120.0
					], TRUE, \proof\WithoutProofLib::NOT_CHARGE);
					$h .= $form->radios('missingAccount', ['108' => 'Exploitant', 'associate' => 'Associé'], 'associate');
					$h .= new \proof\ProofUi()->getAssociateField($form, 'associate[0]', TRUE);
				$h .= '</div>';
				if($isProof) {
					$h .= '<div id="proof-paid-by" data-url="/proof/writing:selectPaidBy" data-index="0" data-associates="">'.$form->radios('paidBy', ['supplier' => 'Fournisseur']).'<div class="proof-paid-at hide">'.$form->date('paidAt').'</div></div>';
					$h .= '<div class="operation-create-tabs"><div class="tabs-page-head"><div class="tabs-item"></div></div></div>';
				}
				$h .= '<div id="operation-create-list"><div class="operation-create-headers"></div>'.$getLine('45500000').'</div>'.$form->submit('Enregistrer');
			$h .= $form->close();

		} finally {

			\asset\ExpenseLib::emptyCache();
			\structure\Structure::resetConnected();

			if($structure === NULL) {
				unset($_GET['structure']);
			} else {
				$_GET['structure'] = $structure;
			}

		}

		$getAnswer = fn(string $name, string ...$columns): array => $this->getAnswer(function(\AjaxTemplate $t) use($name, $columns) {

			$t->qsa('#operation-create-list .operation-create[data-index="0"]')->remove();

			foreach($columns as $index => $column) {
				$t->qs('#operation-create-list '.(($index === 0) ? '.operation-create-headers' : '.operation-create[data-index="'.($index - 1).'"]'))
					->insertAdjacentHtml('afterend', '<div class="operation-create" data-index="'.$index.'" data-pattern>'.$column.'</div>');
			}

			$t->qs('#pattern-choice')->setAttribute('data-pattern-applied', $name);

		});

		$getLineAnswer = fn(string $account): array => $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs('#operation-create-list .operation-create[data-index="0"]')->outerHtml($getLine($account)));

		return $this->playScreen(
			['framework/util/static/js/form.js', 'accounting/journal/static/js/operation.js', 'accounting/journal/static/js/amount.js', 'accounting/journal/static/js/pattern.js', 'accounting/proof/static/js/withoutProof.js', 'accounting/proof/static/js/writing.js'],
			['allocate' => $h],
			[
				'rent' => $getAnswer('Loyer', 'Loyer', 'Charges'),
				'fuel' => $getAnswer('Carburant', 'Carburant'),
				'nothing' => $this->getAnswer(fn(\AjaxTemplate $t) => $t->js()),
				'treatment' => $getAnswer('', 'Dépense sans justificatif'),
				'owner' => $getLineAnswer('10800000'),
				'rentLine' => $getLineAnswer('61320000'),
				'associate' => $this->getScreenAnswer('proof/writing', 'selectAssociate', [
					'index' => 0, 'eThirdParty' => new \thirdParty\ThirdParty(), 'eAccount' => new \account\Account(), 'nextClass' => NULL, 'accountLabel' => '45510000',
				]),
			],
			'
				const choosePattern = value => get("#pattern-choice").dispatchEvent(new CustomEvent("autocompleteSelect", {bubbles: true, detail: {value: value}}));
				const chooseAssociate = value => get(`[data-autocomplete-field="associate[0]"]`).dispatchEvent(new CustomEvent("autocompleteSelect", {bubbles: true, detail: {value: value, itemText: "Associé " + value}}));
				const getColumns = () => [...document.querySelectorAll("#operation-create-list .operation-create")].map(column => column.textContent);
				'.self::SUBMIT.'
				open(screens.allocate);
				'.$scenario
		);

	}

}
?>
