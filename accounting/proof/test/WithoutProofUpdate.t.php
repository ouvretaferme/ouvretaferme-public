<?php
namespace proof;

require_once LIME_DIRECTORY.'/framework/util/test/ScreenNodeFixture.php';

/**
 * L'édition d'une dépense bancaire passée sans justificatif (lot 6, L6b, C4 et R-98b tranchés le
 * 08/10) : le traitement se change en réécrivant l'écriture en place.
 * - aller-retour charge → 108 → charge : la trace tombe puis revient, le cumul suit ;
 * - une TVA ajoutée garde la trace, et le cumul compte la charge hors cette TVA ;
 * - la réécriture garde le hash du groupe, l'identifiant de l'écriture et le justificatif rattaché à
 *   l'opération bancaire, seul rattachement qu'un groupe issu d'une opération bancaire reçoit ;
 * - un groupe corrigé que la modification recrée sous un autre hash garde sa trace.
 *
 * Ces cas jouent l'édition comme `journal/operation:doUpdate` : `prepareOperations()` sur le formulaire
 * reconstruit, puis `WithoutProofLib::synchronizeTrace()`.
 *
 * Changer de compte fait refaire la ligne par `bank/cashflow:selectWithoutProof`. Les autres cas passent par ses pages et
 * enregistrent les champs que la ligne reçue enverrait :
 * - la date et la pièce comptable de l'écriture restent les siennes, à chaque compte choisi, quel que soit le jour du
 *   paiement, l'exercice ou le mois de TVA où il tombe ;
 * - la TVA est proposée selon la date de l'écriture ;
 * - de deux écritures, la seconde n'est pas touchée ;
 * - une écriture prise dans une déclaration de TVA est refusée.
 *
 * Lancement : dev/test package=proof file=WithoutProofUpdate
 */
class WithoutProofUpdateTest extends ProofFixtureTest {

	use \util\ScreenNodeFixture;

	const AMOUNT = -32.0;

	const NOW = '2026-10-15 10:00:00';
	const DATE = '2026-06-10';
	const DATE_BANK = '2026-06-12';

	const ACCOUNT_CHARGE = '6226';

	public function testRoundTripMovesTheTraceAndTheCumul(): void {

		$this->connectAs(\structure\Role::FULL);

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eFinancialYear = $this->getFinancialYear();
		$cumulInitial = WithoutProofLib::getCumul($eFinancialYear);

		[$eCashflow, $hash, $id] = $this->createChargeWithoutProof();

		$this->assertTrue(WithoutProofLib::hasTrace($hash), 'la charge sans justificatif porte la trace');
		$this->assertEquals(round($cumulInitial + abs(self::AMOUNT), 2), WithoutProofLib::getCumul($eFinancialYear), 'et entre dans le cumul');

		$hashOwner = $this->rewrite($eCashflow, $hash, $id, (string)\account\AccountSetting::OWNER_S_ACCOUNT_CLASS, WithoutProofLib::NOT_CHARGE);

		$this->assertEquals($hash, $hashOwner, 'passée au 108, l\'écriture garde son groupe');
		$this->assertFalse(WithoutProofLib::hasTrace($hashOwner), 'la trace tombe');
		$this->assertEquals($cumulInitial, WithoutProofLib::getCumul($eFinancialYear), 'le cumul revient à son point de départ');
		$this->assertEquals(WithoutProofLib::NOT_CHARGE, WithoutProofLib::getTreatment(\journal\OperationLib::getByHash($hashOwner)), 'l\'édition rouvre « Pas une charge de la structure »');

		$hashCharge = $this->rewrite($eCashflow, $hashOwner, $id, self::ACCOUNT_PURCHASE, WithoutProofLib::CHARGE);

		$this->assertEquals($hash, $hashCharge, 'revenue en charge, l\'écriture garde son groupe');
		$this->assertTrue(WithoutProofLib::hasTrace($hashCharge), 'la trace revient');
		$this->assertEquals(round($cumulInitial + abs(self::AMOUNT), 2), WithoutProofLib::getCumul($eFinancialYear), 'le cumul la compte de nouveau');
		$this->assertEquals(WithoutProofLib::CHARGE, WithoutProofLib::getTreatment(\journal\OperationLib::getByHash($hashCharge)), 'l\'édition rouvre « Une charge »');

	}

	public function testRewriteKeepsTheGroupAndItsProof(): void {

		$this->connectAs(\structure\Role::FULL);

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$eCashflow, $hash, $id] = $this->createChargeWithoutProof();

		$this->assertTrue($this->attachCashflow($this->depositOk(), $eCashflow)->ok(), 'justificatif rattaché à l\'opération bancaire');

		$hashOwner = $this->rewrite($eCashflow, $hash, $id, (string)\account\AccountSetting::OWNER_S_ACCOUNT_CLASS, WithoutProofLib::NOT_CHARGE);

		$this->assertEquals($hash, $hashOwner, 'le groupe garde son hash');
		$this->assertTrue(\journal\OperationLib::getByHash($hashOwner)->offsetExists($id), 'l\'écriture garde son identifiant');
		$this->assertTrue(Cashflow::model()->whereCashflow($eCashflow)->exists(), 'le justificatif reste rattaché');
		$this->assertTrue(WithoutProofLib::isProofFound($eCashflow, $hashOwner), 'l\'édition voit le justificatif retrouvé (R-98)');

	}

	public function testVatAddedInPlaceKeepsTheTrace(): void {

		$this->connectAs(\structure\Role::FULL);

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eFinancialYear = $this->getFinancialYear();
		$cumulInitial = WithoutProofLib::getCumul($eFinancialYear);

		[$eCashflow, $hash, $id] = $this->createChargeWithoutProof();

		// 26,67 € HT et 5,33 € de TVA à 20 % : le groupe reste équilibré sur les 32 € de l'opération
		$hashVat = $this->rewrite($eCashflow, $hash, $id, self::ACCOUNT_PURCHASE, NULL, 26.67, 20.0, 5.33);

		$this->assertEquals($hash, $hashVat, 'réécrite en place, la charge garde son groupe');
		$this->assertTrue(WithoutProofLib::hasTrace($hashVat), 'une charge qui déduit de la TVA garde la trace');
		$this->assertEquals(round($cumulInitial + 26.67, 2), WithoutProofLib::getCumul($eFinancialYear), 'et le cumul ne compte plus la TVA déduite');
		$this->assertEquals(WithoutProofLib::CHARGE, WithoutProofLib::getTreatment(\journal\OperationLib::getByHash($hashVat)), 'l\'édition rouvre « Une charge »');

	}

	public function testRebuiltGroupKeepsItsTrace(): void {

		$this->connectAs(\structure\Role::FULL);

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$eCashflow, $hash] = $this->createChargeWithoutProof();

		// Sans identifiant posté, prepareOperations() supprime le groupe et le recrée sous un autre hash.
		$hashRebuilt = $this->rewrite($eCashflow, $hash, NULL, self::ACCOUNT_PURCHASE, NULL);

		$this->assertTrue($hashRebuilt !== $hash, 'le groupe est recréé sous un autre hash');
		$this->assertTrue(WithoutProofLib::hasTrace($hashRebuilt), 'il garde sa trace sans qu\'aucun traitement soit posté');

	}

	/** Une pièce effacée, ou la date du paiement mise à la place de celle de l'écriture, quand le compte change. */
	public function testChosenAccountKeepsTheDateAndTheDocument(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', redevable' : ', en franchise');

			foreach([\structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL, \structure\StructureSetting::CATEGORIE_GAEC] as $legalCategory) {

				$eFinancialYear = $this->stage($accountingMode, $hasVat, $legalCategory);

				$accounts = ($legalCategory === \structure\StructureSetting::CATEGORIE_GAEC)
					? array_map(fn(string $name) => \account\AccountLib::getOrCreateAssociate($this->createThirdPartyByName($name.uniqid()), $eFinancialYear)['class'], ['Associé ', 'Associée '])
					: [(string)\account\AccountSetting::OWNER_S_ACCOUNT_CLASS];

				foreach(['FA-118', NULL] as $document) {

					$eCashflow = $this->createEntry($eFinancialYear, [[self::ACCOUNT_CHARGE, 120.0, $document]]);

					foreach([
						[WithoutProofLib::NOT_CHARGE, $accounts[0]],
						[WithoutProofLib::CHARGE, self::ACCOUNT_CHARGE],
						[WithoutProofLib::NOT_CHARGE, array_last($accounts)],
					] as [$treatment, $account]) {

						$label = $regime.', '.($document ?? 'sans pièce').', compte '.$account;

						$input = $this->choose($eCashflow, $treatment, $account);

						$this->assertEquals([$hasVat, $hasVat], [isset($input['vatRate'][0]), isset($input['vatValue'][0])], $label.' : la ligne propose la TVA à une structure redevable');
						$this->assertSaved($this->save($eFinancialYear, $eCashflow, $input), $label);

						$lines = $this->readEntry($eCashflow);

						$this->assertEquals(\account\AccountLabelLib::pad($account), $lines[0]['accountLabel'], $label.' : le compte choisi');
						$this->assertEquals(array_fill(0, count($lines), [self::DATE, $document]), array_map(fn(array $line) => [$line['date'], $line['document']], $lines), $label.' : la date et la pièce de l\'écriture, contrepartie comprise');
						$this->assertEquals('Achat sans ticket 0', $lines[0]['description'], $label.' : son libellé');

					}

				}

			}

		});

	}

	/** Une écriture que le changement de compte ferait passer dans l'exercice ou le mois de TVA de son paiement. */
	public function testChosenAccountKeepsTheEntryInItsPeriod(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->stage($accountingMode, $hasVat);

			foreach([
				'payée après le 31/12' => ['2026-12-30', '2027-01-02'],
				'payée avant le 1er janvier' => ['2026-01-02', '2025-12-30'],
				'payée le mois de TVA suivant' => ['2026-06-29', '2026-07-02'],
				'payée le mois de TVA précédent' => ['2026-07-02', '2026-06-29'],
			] as $case => [$date, $dateBank]) {

				$label = $accountingMode.($hasVat ? ', redevable, ' : ', en franchise, ').$case;

				$eCashflow = $this->createEntry($eFinancialYear, [[self::ACCOUNT_CHARGE, 120.0, 'FA-118']], $date, $dateBank);

				$this->assertSaved($this->save($eFinancialYear, $eCashflow, $this->choose($eCashflow, WithoutProofLib::NOT_CHARGE, '108')), $label);

				// Revenue en charge, elle déduit la TVA que la personne tape
				$input = $this->choose($eCashflow, WithoutProofLib::CHARGE, self::ACCOUNT_CHARGE);

				if($hasVat) {
					$input = ['amount' => [0 => '100'], 'vatRate' => [0 => '20'], 'vatValue' => [0 => '20']] + $input;
				}

				$this->assertSaved($this->save($eFinancialYear, $eCashflow, $input), $label.', revenue en charge');

				$lines = $this->readEntry($eCashflow);

				$this->assertEquals($hasVat, in_array('4456', array_map(fn(array $line) => substr($line['accountLabel'], 0, 4), $lines), TRUE), $label.' : la TVA déduite est écrite');
				$this->assertEquals([[$date, $eFinancialYear['id']]], array_values(array_unique(array_map(fn(array $line) => [$line['date'], $line['financialYear']], $lines), SORT_REGULAR)), $label.' : chaque ligne reste à sa date, dans son exercice');

			}

		});

	}

	/** Une TVA proposée, ou cachée, selon le jour du paiement alors que l'écriture est de l'autre côté du changement. */
	public function testVatIsOfferedAtTheDateOfTheEntry(): void {

		foreach([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH_RECEIPTS] as $accountingMode) {

			$eFinancialYear = $this->stage($accountingMode, TRUE);

			\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', TRUE, '2020-01-01', '2026-06-30');
			\structure\ConfigurationHistory::model()->whereStructure($this->eStructure)->whereField('hasVat')->whereEffectiveAt('2026-07-01')->update(['value' => ['hasVat' => FALSE]]);
			\structure\ConfigurationLib::forget($this->eStructure);

			foreach([['2026-06-29', '2026-07-02', TRUE], ['2026-07-02', '2026-06-29', FALSE]] as [$date, $dateBank, $expected]) {

				$label = $accountingMode.', écriture du '.$date.', paiement du '.$dateBank;

				$this->assertEquals([$expected, $expected === FALSE], [\structure\ConfigurationLib::getHasVatByDate($this->eStructure, $date), \structure\ConfigurationLib::getHasVatByDate($this->eStructure, $dateBank)], $label.' : redevable d\'un seul côté');

				$eCashflow = $this->createEntry($eFinancialYear, [[self::ACCOUNT_CHARGE, 120.0, 'FA-118']], $date, $dateBank, $expected);
				$id = $this->readEntry($eCashflow)[0]['id'];

				$this->assertEquals($expected, $this->getData($this->runPage('update', 'GET', ['id' => (string)$id]))->hasVat, $label.' : à l\'ouverture');

				foreach([[WithoutProofLib::NOT_CHARGE, '108'], [WithoutProofLib::CHARGE, self::ACCOUNT_CHARGE]] as [$treatment, $account]) {
					$this->assertEquals($expected, isset($this->choose($eCashflow, $treatment, $account)['vatRate'][0]), $label.', compte '.$account.' : la ligne refaite, comme à l\'ouverture');
				}

			}

		}

	}

	/** Deux écritures d'une même dépense : la première prend la pièce de l'autre, ou la seconde perd la sienne. */
	public function testOnlyTheFirstOfTwoEntriesIsWrittenAgain(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.($hasVat ? ', redevable' : ', en franchise');

			$eFinancialYear = $this->stage($accountingMode, $hasVat);
			$eCashflow = $this->createEntry($eFinancialYear, [[self::ACCOUNT_CHARGE, 70.0, 'FA-118'], [self::ACCOUNT_CHARGE, 50.0, 'FA-119']]);

			// La ligne reçue a le montant du paiement entier : la personne remet le sien
			$input = ['amount' => [0 => '70']] + $this->choose($eCashflow, WithoutProofLib::NOT_CHARGE, '108');
			$second = $this->readEntry($eCashflow)[1];

			$input = array_replace_recursive($this->getLineInput(1, self::ACCOUNT_CHARGE, 50.0, 'FA-119', self::DATE, $hasVat), ['id' => [1 => (string)$second['id']]], $input);

			$this->assertSaved($this->save($eFinancialYear, $eCashflow, $input), $label);

			$this->assertEquals(
				[['10800000', 70.0, self::DATE, 'FA-118'], [\account\AccountLabelLib::pad(self::ACCOUNT_CHARGE), 50.0, self::DATE, 'FA-119']],
				array_map(fn(array $line) => [$line['accountLabel'], $line['amount'], $line['date'], $line['document']], array_slice($this->readEntry($eCashflow), 0, 2)),
				$label.' : chaque écriture garde sa pièce et sa date'
			);

		});

	}

	/** Une écriture déclarée, qu'un changement de compte ferait bouger sous la déclaration. */
	public function testDeclaredEntryIsNotWrittenAgain(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.($hasVat ? ', redevable' : ', en franchise');

			$eFinancialYear = $this->stage($accountingMode, $hasVat);
			$eCashflow = $this->createEntry($eFinancialYear, [[self::ACCOUNT_CHARGE, 120.0, 'FA-118']]);
			$hash = $this->getAllocationHash(\bank\CashflowLib::getById($eCashflow['id']));

			$input = $this->choose($eCashflow, WithoutProofLib::NOT_CHARGE, '108');
			$before = $this->readEntry($eCashflow);

			// Sans build() : la déclaration, déposée entre l'ouverture et l'enregistrement, n'est pas l'objet du cas
			\journal\Operation::model()->whereHash($hash)->update(['vatDeclaration' => 990001]);

			$action = $this->runPageRolledBack('doUpdate', 'POST', $this->getUpdateInput($eFinancialYear, $eCashflow, $input));

			$this->assertEquals(['Operation::notUpdatable'], $this->getFails($action), $label.' : déclarée, elle est refusée');
			$this->assertEquals($before, $this->readEntry($eCashflow), $label.' : et ne bouge pas');

			\journal\Operation::model()->whereHash($hash)->update(['vatDeclaration' => NULL]);

			$this->assertSaved($this->save($eFinancialYear, $eCashflow, $input), $label.', sortie de la déclaration');

		});

	}

	/** L'exercice du décor, relu en base, sous le régime et la forme du cas. */
	private function stage(string $accountingMode, bool $hasVat, int $legalCategory = \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL): \financialYear\FinancialYear {

		$this->setClock(self::NOW);
		$this->connectAuthor();

		$eFinancialYear = $this->getFinancialYear();
		$values = ['plan' => \financialYear\FinancialYear::AGRICULTURAL, 'legalCategory' => $legalCategory];

		// Sans build() : l'écran de l'exercice refuse de changer le plan d'un exercice qui porte des écritures
		\financialYear\FinancialYear::model()->update($eFinancialYear, $values);
		$eFinancialYear->merge($values);

		$this->applyRegime($eFinancialYear, $accountingMode, $hasVat);

		$eFinancialYearStaged = \financialYear\FinancialYearLib::getById($eFinancialYear['id']);
		$this->eStructure['eFinancialYear'] = $eFinancialYearStaged;

		foreach(['108', self::ACCOUNT_CHARGE, '512', '44566'] as $class) {
			$this->assertDecorPresent(\account\AccountLib::askByClass($class, $eFinancialYearStaged)->notEmpty(), 'le '.$class.' au plan de l\'exercice');
		}

		return $eFinancialYearStaged;

	}

	/** Une dépense de 120,00 € sans justificatif enregistrée en charge par sa page, une ligne par [compte, montant, pièce]. */
	private function createEntry(\financialYear\FinancialYear $eFinancialYear, array $lines, string $date = self::DATE, string $dateBank = self::DATE_BANK, ?bool $hasVat = NULL): \bank\Cashflow {

		$hasVat ??= $this->eStructure->conf()['hasVat'];

		$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Achat sans ticket '.uniqid(), $dateBank);

		$this->assertTrue($this->markMissing($eCashflow, \bank\Cashflow::LOST)->ok(), 'l\'opération attend son justificatif');

		$input = ['id' => (string)$eCashflow['id'], 'missingTreatment' => WithoutProofLib::CHARGE] + $this->getEntryInput($eFinancialYear, $eCashflow);

		foreach($lines as $index => [$account, $amount, $document]) {
			$input = array_replace_recursive($input, $this->getLineInput($index, $account, $amount, $document, $date, $hasVat));
		}

		$action = $this->runPage('doAllocate', 'POST', $input, 'bank/cashflow');

		$this->assertTrue($action instanceof \ReloadAction, 'la dépense s\'enregistre, '.$this->describe($action));
		$this->assertEquals([$date, $lines[0][2]], [$this->readEntry($eCashflow)[0]['date'], $this->readEntry($eCashflow)[0]['document']], 'à la date et avec la pièce du cas');

		return \bank\CashflowLib::getById($eCashflow['id']);

	}

	private function getEntryInput(\financialYear\FinancialYear $eFinancialYear, \bank\Cashflow $eCashflow): array {

		return [
			'financialYear' => (string)$eFinancialYear['id'],
			'journalCode' => (string)$this->getJournalCode(self::AMOUNT)['id'],
			'paymentMethod' => (string)$this->getMethod()['id'],
			'paymentDate' => $eCashflow['date'],
		];

	}

	private function getLineInput(int $index, string $account, float $amount, ?string $document, string $date, bool $hasVat): array {

		return [
			'date' => [$index => $date],
			'accountNumber' => [$index => $account],
			'accountLabel' => [$index => \account\AccountLabelLib::pad($account)],
			'description' => [$index => 'Achat sans ticket '.$index],
			'document' => [$index => $document ?? ''],
			'thirdParty' => [$index => ''],
			'type' => [$index => \journal\Operation::DEBIT],
			'amount' => [$index => (string)$amount],
		] + ($hasVat ? [
			'vatRate' => [$index => '0'],
			'vatValue' => [$index => '0'],
			'vatRule' => [$index => \journal\Operation::VAT_STD_DEDUCTIBLE],
		] : []);

	}

	/** Les champs que la première ligne enverrait une fois ce compte choisi, celui de la charge tapé par la personne. */
	private function choose(\bank\Cashflow $eCashflow, string $treatment, string $account): array {

		$id = $this->readEntry($eCashflow)[0]['id'];

		$data = $this->getData($this->runPage('selectWithoutProof', 'POST', [
			'id' => (string)$eCashflow['id'], 'for' => 'update', 'operation' => (string)$id,
			'missingTreatment' => $treatment, 'missingAccount' => ($treatment === WithoutProofLib::NOT_CHARGE) ? $account : '',
		], 'bank/cashflow'));

		$html = NULL;

		// Les champs de la ligne lisent la structure de l'adresse
		$getBefore = $_GET;
		$_GET['structure'] = (string)$this->eStructure['id'];

		try {
			$answer = $this->getScreenAnswer('bank/cashflow', 'selectWithoutProofUpdate', (array)$data);
		} finally {
			$_GET = $getBefore;
		}

		array_walk_recursive($answer, function(mixed $value) use(&$html) {
			if(is_string($value) and str_contains($value, 'name="document[0]"')) {
				$html = $value;
			}
		});

		if($html === NULL) {
			throw new \Exception('la réponse ne refait pas la ligne');
		}

		$input = $this->readForm($html);

		$this->assertEquals((string)$id, $input['id'][0] ?? NULL, 'la ligne reçue modifie la première écriture');

		// Le compte tapé pose sa règle de TVA dans la ligne
		if($treatment === WithoutProofLib::CHARGE and isset($input['vatRate'])) {
			$input['vatRule'] = [0 => \journal\Operation::VAT_STD_DEDUCTIBLE];
		}

		return ['accountNumber' => [0 => $account], 'accountLabel' => [0 => \account\AccountLabelLib::pad($account)], 'missingTreatment' => $treatment] + $input;

	}

	private function save(\financialYear\FinancialYear $eFinancialYear, \bank\Cashflow $eCashflow, array $input): \Action {
		return $this->runPage('doUpdate', 'POST', $this->getUpdateInput($eFinancialYear, $eCashflow, $input));
	}

	private function getUpdateInput(\financialYear\FinancialYear $eFinancialYear, \bank\Cashflow $eCashflow, array $input): array {

		$hash = $this->getAllocationHash(\bank\CashflowLib::getById($eCashflow['id']));

		return ['hash' => $hash, 'cashflow' => (string)$eCashflow['id']] + $input + $this->getEntryInput($eFinancialYear, $eCashflow);

	}

	private function assertSaved(\Action $action, string $label): void {
		$this->assertFalse($action instanceof \FailAction or $action instanceof \NotExpectedAction, $label.' : la modification s\'enregistre, '.$this->describe($action));
	}

	/** Les lignes enregistrées de la dépense, relues en base : celles des écritures dans l'ordre de leur saisie, puis TVA et banque. */
	private function readEntry(\bank\Cashflow $eCashflow): array {

		$cOperation = \journal\Operation::model()
			->select(['id', 'accountLabel', 'amount', 'date', 'document', 'description', 'operation', 'financialYear'])
			->whereHash($this->getAllocationHash(\bank\CashflowLib::getById($eCashflow['id'])))
			->sort(['id' => SORT_ASC])
			->getCollection();

		$lines = [];

		foreach($cOperation as $eOperation) {
			$lines[] = ['financialYear' => $eOperation['financialYear']['id']] + $eOperation->extracts(['id', 'accountLabel', 'amount', 'date', 'document', 'description']);
		}

		$isCounterpart = fn(array $line) => (str_starts_with($line['accountLabel'], '512') or str_starts_with($line['accountLabel'], '4456'));

		return [...array_filter($lines, fn(array $line) => $isCounterpart($line) === FALSE), ...array_filter($lines, $isCounterpart)];

	}

	/** Les champs que le navigateur envoie, dans leur forme de `$_POST`. */
	private function readForm(string $html): array {

		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html.'</body>', LIBXML_NOERROR);

		$fields = [];

		foreach($document->querySelectorAll('input[name]:not([disabled]), select[name]:not([disabled])') as $node) {

			if(in_array($node->getAttribute('type'), ['checkbox', 'radio'], TRUE) and $node->hasAttribute('checked') === FALSE) {
				continue;
			}

			$value = ($node->localName === 'select')
				? ($node->querySelector('option[selected]') ?? $node->querySelector('option'))?->getAttribute('value')
				: $node->getAttribute('value');

			$fields[] = urlencode($node->getAttribute('name')).'='.urlencode($value ?? '');

		}

		parse_str(implode('&', $fields), $input);

		return $input;

	}

	private function getData(\Action $action): \stdClass {

		if($action instanceof \ViewAction === FALSE) {
			throw new \Exception('la page n\'affiche rien : '.$this->describe($action));
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

	}

	private function describe(\Action $action): string {
		return $action::class.' '.json_encode($this->getFails($action)).' '.$action->getMessage();
	}

	/** @return string[] */
	private function getFails(\Action $action): array {
		return ($action instanceof \FailAction) ? array_column(new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action)->get(), 1) : [];
	}

	private function requireDecor(): bool {

		return (
			$this->requireAllocationDecor(self::AMOUNT, self::ACCOUNT_PURCHASE) and
			$this->requireAccount((string)\account\AccountSetting::OWNER_S_ACCOUNT_CLASS)
		);

	}

	/** Une dépense attribuée en charge sans justificatif, comme `bank/cashflow:doAllocate` la pose. Rend l'opération, le hash et l'identifiant de la charge. */
	private function createChargeWithoutProof(): array {

		$eCashflow = $this->createAllocatedCashflow(self::AMOUNT, self::ACCOUNT_PURCHASE, 'Achat sans ticket');
		$hash = $this->getAllocationHash($eCashflow);

		\journal\OperationLib::markWithoutProof($hash);

		[$eOperation] = $this->splitAllocation(\journal\OperationLib::getByHash($hash));

		return [$eCashflow, $hash, $eOperation['id']];

	}

	/** Le formulaire d'édition posté avec une seule écriture au compte donné, sans TVA par défaut. Rend le hash du groupe enregistré. */
	private function rewrite(\bank\Cashflow $eCashflow, string $hash, ?int $id, string $class, ?string $treatment, float $amount = -self::AMOUNT, float $vatRate = 0.0, float $vatValue = 0.0): string {

		$hadTrace = WithoutProofLib::hasTrace($hash);

		$input = [
			'financialYear' => $this->getFinancialYear()['id'],
			'hash' => $hash,
			'cashflow' => $eCashflow['id'],
			'paymentMethod' => $this->getMethod()['id'],
			'journalCode' => $this->getJournalCode(self::AMOUNT)['id'],
			'paymentDate' => $eCashflow['date'],
			'date' => [0 => $eCashflow['date']],
			'accountNumber' => [0 => $class],
			'accountLabel' => [0 => \account\AccountLabelLib::pad($class)],
			'description' => [0 => 'Achat sans ticket'],
			'document' => [0 => ''],
			'thirdParty' => [0 => ''],
			'type' => [0 => \journal\Operation::DEBIT],
			'amount' => [0 => (string)$amount],
			'vatRate' => [0 => (string)$vatRate],
			'vatValue' => [0 => (string)$vatValue],
		];

		if($id !== NULL) {
			$input['id'] = [0 => $id];
		}

		// prepareOperations() lit une partie du formulaire par POST()
		$_POST = $input;

		$cOperation = \journal\OperationLib::prepareOperations(\structure\Structure::getConnected(), $input, 'update', \bank\CashflowLib::getById($eCashflow['id']));

		$_POST = [];

		$this->assertEquals($vatRate > 0.0 ? 3 : 2, $cOperation->count(), 'le groupe enregistré porte une écriture, sa TVA s\'il y en a, et sa contrepartie de banque');

		WithoutProofLib::synchronizeTrace($cOperation->first()['hash'], $treatment, $hadTrace);

		return $cOperation->first()['hash'];

	}

}
?>
