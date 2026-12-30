<?php
namespace journal;

require_once __DIR__.'/JournalListFixture.php';

/**
 * Le livre-journal ouvert sur ses groupes déséquilibrés (`/journal/livre-journal?unbalanced=1`) dit ce qui manque à
 * chacun : un rang ferme le groupe et dit l'écart entre débit et crédit, et aucun total ne suit la liste.
 * Deux groupes du même jour dont les écarts se compensent se suivent, et un seul rang, sous le second, dit qu'ensemble
 * ils sont équilibrés et ce qu'il y a à faire.
 *
 * La page est jouée puis sa vue rendue, sans le gabarit. Chaque forme de déséquilibre est posée avec l'écart qu'elle
 * doit annoncer, et la liste lue rang par rang : ce qui est affiché se compare à ce qui a été écrit, jamais à ce que
 * le Lib calcule. Au livre des recettes, la liste reste sans écart.
 *
 * Décor : F5, exercice 2026 vidé de ses écritures, son régime posé tour à tour dans la transaction.
 *
 * Lancement : dev/test package=journal file=UnbalancedList
 */
class UnbalancedListTest extends \account\AccountingTest {

	use JournalListFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	const RULE = 'Chaque écriture doit être équilibrée';

	public function testEachGroupSaysWhatItLacks(): void {

		$cJournalCodeBilan = JournalCodeLib::getForBilan();

		if($this->assertTrue($cJournalCodeBilan->notEmpty(), 'F5 a un journal de bilan') === FALSE) {
			return;
		}

		$eJournalCodeBilan = $cJournalCodeBilan->first();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use ($eJournalCodeBilan) {

			$this->setRegime($accountingMode, $hasVat);

			$listed = [
				'un achat seul' => ['gap' => '171,00', 'hash' => $this->createGroup([['6063', 171.0]])],
				'un règlement seul' => ['gap' => '172,00', 'hash' => $this->createGroup([['512', -172.0]])],
				'un achat et sa TVA' => ['gap' => '120,00', 'hash' => $this->createGroup([['6063', 100.0], ['44566', 20.0]])],
				'un règlement trop court' => ['gap' => '20,10', 'hash' => $this->createGroup([['6063', 120.1], ['512', -100.0]])],
				'un règlement court d\'un centime' => ['gap' => '0,01', 'hash' => $this->createGroup([['6063', 171.0], ['512', -170.99]])],
				'un règlement trop long' => ['gap' => '1 034,56', 'hash' => $this->createGroup([['6063', 100.0], ['512', -1134.56]])],
				'un virement à cheval sur le bilan' => ['gap' => '10,00', 'hash' => $this->createGroup([['512', 100.0, $eJournalCodeBilan], ['58', -90.0]])],
				'une écriture de FEC' => ['gap' => '45,00', 'hash' => $this->createGroup([['471', 45.0]], hashLetter: JournalSetting::HASH_LETTER_FEC_IMPORT)],
				'un groupe à deux dates' => ['gap' => '30,00', 'hash' => $this->createGroup([['6063', 70.0], ['512', -100.0, NULL, '2026-07-20']])],
			];

			$ignored = [
				'un groupe équilibré' => $this->createGroup([['6063', 60.0], ['512', -60.0]]),
				'des à-nouveaux' => $this->createGroup([['101', -500.0]], hashLetter: JournalSetting::HASH_LETTER_RETAINED),
				'un groupe tout entier au bilan' => $this->createGroup([['101', -1000.0, $eJournalCodeBilan], ['512', 900.0, $eJournalCodeBilan]]),
			];

			foreach([\financialYear\FinancialYear::OPEN, \financialYear\FinancialYear::CLOSE] as $status) {

				$this->setStatus($status);

				$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').', '.$status;

				$html = $this->renderJournal(['unbalanced' => '1'], $label);
				$groups = $this->readGroups($html);

				if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {

					$this->assertNoGap($html, $label);
					continue;

				}

				$this->assertEquals(OperationLib::countUnbalanced($this->eFinancialYear), count($groups), $label.' : autant de groupes que l\'alerte en annonce');

				foreach($listed as $name => $expected) {

					$lines = $groups[$expected['hash']] ?? [];
					$gap = array_pop($lines);

					$this->assertEquals($expected['gap'].' d\'écart entre débit et crédit', $gap['gap'] ?? NULL, $label.', '.$name.' : son écart ferme le groupe');

					$this->assertTrue($lines !== [] and array_filter(array_column($lines, 'gap')) === [], $label.', '.$name.' : un seul écart, après ses lignes');

				}

				foreach($ignored as $name => $hash) {
					$this->assertFalse(isset($groups[$hash]), $label.' : '.$name.' n\'est pas dans la liste');
				}

				$this->assertTrue(str_contains($html, self::RULE), $label.' : la règle est dite');
				$this->assertHeads($html, count($groups), $label);
				$this->assertFalse(str_contains($html, 'journal-entries-total'), $label.' : aucun total, même quand les écarts se compensent');

				// La liste ne montre que des groupes entiers : un critère de plus ne coupe ni ne change leurs écarts
				$narrowed = $this->readGroups($this->renderJournal(['unbalanced' => '1', 'accountLabel' => '512', 'periodStart' => '2026-07-01', 'sort' => 'date-', 'page' => '1'], $label));

				$this->assertEquals($groups, $narrowed, $label.' : ni un compte, ni une période, ni un tri, ni une page ne coupent un groupe');

				$html = $this->renderJournal(['unbalanced' => '1', 'journalCode' => (string)$eJournalCodeBilan['id']], $label);

				$this->assertEquals($groups, $this->readGroups($html), $label.' : l\'onglet d\'un journal montre les mêmes écarts');
				$this->assertFalse(str_contains($html, 'journal-entries-total'), $label.' : et aucun total');

			}

		});

	}

	/** Un achat et son règlement du même montant dans deux groupes : le total les disait soldés, il ne suit plus la liste. */
	public function testTheTotalIsKeptOutsideTheFilter(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);
			$this->setStatus(\financialYear\FinancialYear::OPEN);

			Operation::model()
				->whereFinancialYear($this->eFinancialYear)
				->delete();

			$hashes = [$this->createGroup([['6063', 171.0]]), $this->createGroup([['512', -171.0]])];

			$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$html = $this->renderJournal([], $label);

			if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
				$this->assertNoGap($html, $label.', sans le filtre');
			} else {
				$groups = $this->readGroups($html);
				foreach($hashes as $hash) {
					$this->assertEquals('171,00 d\'écart entre débit et crédit', array_last($groups[$hash] ?? [])['gap'] ?? NULL, $label.', sans le filtre : chaque écriture dit son écart');
				}
			}

			$this->assertEquals($accountingMode === \financialYear\FinancialYear::ACCOUNTING, str_contains($html, 'Soldé'), $label.', sans le filtre : le total de la liste reste, sauf au livre des recettes');

			Operation::model()
				->whereFinancialYear($this->eFinancialYear)
				->delete();

			$this->createGroup([['6063', 60.0], ['512', -60.0]]);

			$html = $this->renderJournal(['unbalanced' => '1'], $label);

			$this->assertNoGap($html, $label.', rien à corriger');

			$this->assertTrue($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS or str_contains($html, 'Toutes vos écritures sont équilibrées.'), $label.' : et la page le dit');

		});

	}

	public function testTwoGroupsThatBalanceEachOther(): void {

		$fact = 'Ensemble, ces deux écritures sont équilibrées.';
		$closed = $fact.' Vous ne pouvez plus les modifier.';
		$locked = $fact.' Vous ne pouvez plus les modifier, et elles n\'empêchent pas de clôturer l\'exercice.';
		$fecImport = 'Ces deux écritures sont séparées dans votre FEC. Ensemble, elles sont équilibrées. Vous n\'avez rien à corriger.';
		$fecValidated = 'Ces deux écritures viennent de votre FEC et sont validées, vous ne pouvez plus les modifier. Ensemble, elles sont équilibrées, vous n\'avez rien à corriger.';

		$eRegister = new \cash\Register([
			'paymentMethod' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::CASH),
			'hasAccounts' => FALSE,
		]);

		\cash\RegisterLib::create($eRegister);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use ($eRegister, $fact, $closed, $locked, $fecImport, $fecValidated) {

			$this->setRegime($accountingMode, $hasVat);

			Operation::model()
				->whereFinancialYear($this->eFinancialYear)
				->delete();

			// Les seconds groupes s'écrivent après tous les premiers : à la seule date, aucun ne suivrait le sien
			$purchase = $this->createGroup([['6063', 171.0]]);
			$purchaseVat = $this->createGroup([['6063', 100.0], ['44566', 20.0]]);
			$fec = $this->createGroup([['6063', 45.0]], 'e');
			$fecRenamed = $this->createGroup([['6063', 46.0]], 'a');
			$fecNumbered = $this->createGroup([['6063', 56.0], ['6063', 1.0]], 'e');
			$fecNumberedPartly = $this->createGroup([['6063', 58.0], ['6063', 1.0]], 'e');
			$fecBlended = $this->createGroup([['6063', 47.0], ['6063', 1.0]], 'a');
			$numbered = $this->createGroup([['6063', 50.0]]);
			$numberedAlone = $this->createGroup([['6063', 51.0]]);
			$cashflow = $this->createGroup([['6063', 52.0]]);
			$cashflowLinked = $this->createGroup([['6063', 53.0]]);
			$fecAndEntry = $this->createGroup([['6063', 54.0]], 'e');
			$cash = $this->createGroup([['6063', 55.0]]);

			$pairs = [
				'un achat et son règlement' => [$purchase, $this->createGroup([['512', -171.0]]), $fact, $closed],
				'un achat, sa TVA et leur règlement' => [$purchaseVat, $this->createGroup([['512', -120.0]]), $fact, $closed],
				'deux écritures d\'un FEC' => [$fec, $this->createGroup([['512', -45.0]], 'e'), $fecImport, $fecImport],
				'deux écritures d\'un FEC rattachées depuis' => [$fecRenamed, $this->createGroup([['512', -46.0]], 'a'), $fecImport, $fecImport],
				'deux écritures validées d\'un FEC' => [$fecNumbered, $this->createGroup([['512', -57.0]], 'e'), $fecValidated, $fecValidated],
				'deux écritures d\'un FEC, une ligne pas encore validée' => [$fecNumberedPartly, $this->createGroup([['512', -59.0]], 'e'), $fecImport, $fecImport],
				'une saisie fondue dans une écriture de FEC' => [$fecBlended, $this->createGroup([['512', -48.0]], 'e'), $fact, $fact],
				'deux écritures validées' => [$numbered, $this->createGroup([['512', -50.0]]), $locked, $closed],
				'une écriture validée et une modifiable' => [$numberedAlone, $this->createGroup([['512', -51.0]]), $fact, $closed],
				'un achat et une écriture de la banque' => [$cashflow, $this->createGroup([['512', -52.0]], 'c'), $fact, $closed],
				'un achat et une saisie rattachée à la banque' => [$cashflowLinked, $this->createGroup([['512', -53.0]]), $fact, $closed],
				'un achat du cahier de caisse et une saisie' => [$cash, $this->createGroup([['512', -55.0]]), $fact, $closed],
				'une écriture de FEC et une saisie' => [$fecAndEntry, $this->createGroup([['512', -54.0]]), $fact, $fact],
			];

			// Le regroupement ne se propose que là où il est possible
			$mergeable = ['un achat et son règlement', 'un achat, sa TVA et leur règlement', 'un achat et une écriture de la banque', 'un achat et une saisie rattachée à la banque'];

			// Sans le Lib : le cas pose l'état que l'import, la validation ou le rattachement laisse sur une écriture
			Operation::model()->whereHash('IN', [$fecRenamed, $pairs['deux écritures d\'un FEC rattachées depuis'][1]])->update(['import' => 1]);
			Operation::model()->whereHash($fecBlended)->whereAmount(47.0)->update(['import' => 1]);
			Operation::model()->whereHash('IN', array_slice($pairs['deux écritures validées d\'un FEC'], 0, 2))->update(['number' => 10]);
			Operation::model()->whereHash($fecNumberedPartly)->whereAmount(58.0)->update(['number' => 11]);
			Operation::model()->whereHash($pairs['deux écritures d\'un FEC, une ligne pas encore validée'][1])->update(['number' => 12]);
			Operation::model()->whereHash($numbered)->update(['number' => 1]);
			Operation::model()->whereHash($pairs['deux écritures validées'][1])->update(['number' => 2]);
			Operation::model()->whereHash($numberedAlone)->update(['number' => 3]);

			$eOperationLinked = Operation::model()
				->select(['id', 'hash'])
				->whereHash($pairs['un achat et une saisie rattachée à la banque'][1])
				->get();

			$eOperationCashflow = new OperationCashflow([
				'operation' => $eOperationLinked,
				'cashflow' => $this->createCashflow(),
				'hash' => $eOperationLinked['hash'],
			]);

			OperationCashflow::model()->insert($eOperationCashflow);

			$this->createCash($eRegister, $cash);

			$alone = [
				'un achat et deux règlements possibles' => [$this->createGroup([['6063', 60.0]]), $this->createGroup([['512', -60.0]]), $this->createGroup([['512', -60.0]])],
				'deux achats et deux règlements' => [$this->createGroup([['6063', 61.0]]), $this->createGroup([['6063', 61.0]]), $this->createGroup([['512', -61.0]]), $this->createGroup([['512', -61.0]])],
				'un règlement le lendemain' => [$this->createGroup([['6063', 62.0]]), $this->createGroup([['512', -62.0, NULL, '2026-06-16']])],
				'deux achats du même montant' => [$this->createGroup([['6063', 63.0]]), $this->createGroup([['6063', 63.0]])],
				'un règlement à un centime près' => [$this->createGroup([['6063', 64.0]]), $this->createGroup([['512', -64.01]])],
				'un groupe à deux dates' => [$this->createGroup([['6063', 60.0], ['6063', 5.0, NULL, '2026-06-16']]), $this->createGroup([['512', -65.0]])],
			];

			foreach([\financialYear\FinancialYear::OPEN, \financialYear\FinancialYear::CLOSE] as $status) {

				$this->setStatus($status);

				$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').', '.$status;

				$html = $this->renderJournal(['unbalanced' => '1'], $label);

				if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {

					$this->assertNoGap($html, $label);
					continue;

				}

				$groups = $this->readGroups($html);
				$texts = $this->readPairs($html);

				foreach($pairs as $name => [$hashFirst, $hashLast, $textOpen, $textClosed]) {

					$this->assertEquals([
						'hashes' => [$hashFirst, $hashLast],
						'text' => ($status === \financialYear\FinancialYear::OPEN) ? $textOpen : $textClosed,
						'merge' => ($status === \financialYear\FinancialYear::OPEN and in_array($name, $mergeable, TRUE)) ? [$hashFirst, $hashLast] : NULL,
						'fades' => TRUE,
					], $texts[$hashLast] ?? NULL, $label.', '.$name.' : les deux groupes se suivent, puis une seule phrase, avec le regroupement s\'il est possible');

					$this->assertEquals([], array_values(array_filter(array_column([...$groups[$hashFirst], ...$groups[$hashLast]], 'gap'))), $label.', '.$name.' : aucun des deux ne manque plus de rien');

				}

				$this->assertEquals(count($pairs), count($texts), $label.' : une phrase par paire, et pas une de plus');

				foreach($alone as $name => $hashes) {
					foreach($hashes as $position => $hash) {
						$this->assertEquals(1, count(array_filter(array_column($groups[$hash], 'gap'))), $label.', '.$name.', groupe '.($position + 1).' : il garde son écart');
					}
				}

				$this->assertEquals(OperationLib::countUnbalanced($this->eFinancialYear), count($groups), $label.' : chaque groupe reste dans la liste');

			}

		});

	}

	/**
	 * La case d'un groupe dit le solde du groupe entier, même quand la liste n'en montre qu'une ligne : la barre de
	 * sélection en déduit que les groupes cochés s'équilibrent ensemble.
	 */
	public function testTheSelectionKnowsEachGroup(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$balances = [
				$this->createGroup([['6063', 171.25]]) => 171.25,
				$this->createGroup([['512', -171.25]]) => -171.25,
				$this->createGroup([['6063', 100.0], ['44566', 20.0]]) => 120.0,
				$this->createGroup([['6063', 30.0], ['512', -30.0]]) => 0.0,
			];

			$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			foreach(['tout le journal' => [[], 4], 'un seul compte' => [['accountLabel' => '6063'], 3]] as $name => [$input, $expected]) {

				$path = $this->getPath($this->renderJournal($input, $label.', '.$name));

				$this->assertEquals($isCashReceipts ? 0 : 1, $path->query('//a[@id="batch-operation-merge"]')->length, $label.', '.$name.' : la barre a « Regrouper », sauf au livre des recettes');

				if($isCashReceipts) {
					continue;
				}

				$read = [];

				foreach($path->query('//input[@name="batch[]"]') as $field) {
					$read[$path->query('ancestor::*[@data-hash]', $field)->item(0)->getAttribute('data-hash')] = (float)$field->getAttribute('data-batch-amount');
				}

				$read = array_intersect_key($read, $balances);

				$this->assertEquals($expected, count($read), $label.', '.$name.' : chaque groupe affiché a sa case');
				$this->assertEquals(array_intersect_key($balances, $read), array_replace(array_intersect_key($balances, $read), $read), $label.', '.$name.' : chaque case porte le solde de son groupe');

			}

		});

	}

	/** Deux écritures du même jour et du même montant se distinguent par leur pièce, dite une fois, partout où elles se cochent. */
	public function testTheDocumentIsReadOnEachEntry(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			$unbalanced = $this->createGroup([['6063', 100.0], ['44566', 20.0]]);
			$balanced = $this->createGroup([['6063', 30.0], ['512', -30.0]]);

			foreach(['tout le journal' => [], 'les groupes déséquilibrés' => ['unbalanced' => '1']] as $name => $input) {

				$path = $this->getPath($this->renderJournal($input, $label.', '.$name));

				$count = fn(string $hash) => $path->query('//*[@data-hash="'.$hash.'"]//*[normalize-space(text())="PIECE"]')->length;

				$this->assertEquals($isCashReceipts ? 0 : 1, $count($unbalanced), $label.', '.$name.' : la pièce de l\'écriture déséquilibrée');
				$this->assertEquals(($isCashReceipts or $input !== []) ? 0 : 1, $count($balanced), $label.', '.$name.' : et celle de l\'écriture équilibrée, là où elle est');

			}

		});

	}

	/** Qui consulte la comptabilité sans la tenir voit que les deux groupes s'équilibrent, et ne peut pas les regrouper. */
	public function testAReaderCannotGroup(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		$eUser = $this->getUser();

		$input = ['structure' => (string)self::STRUCTURE, 'hashes' => [$this->createGroup([['6063', 58.0]]), $this->createGroup([['512', -58.0]])]];

		$opened = $this->replayPage('journal/operations', 'merge', 'GET', $eUser, $input);

		$this->assertTrue($opened instanceof \ViewAction, 'témoin : la question s\'ouvre à qui tient la comptabilité ('.$this->describeThrown($opened).')');

		$fingerprint = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($opened)->fingerprint;
		$sent = $this->replayPage('journal/operations', 'doMerge', 'POST', $eUser, $input + ['fingerprint' => $fingerprint]);

		$this->assertTrue($sent instanceof \ReloadAction, 'témoin : et son envoi les regroupe ('.$this->describeThrown($sent).')');

		$hashPurchase = $this->createGroup([['6063', 171.0]]);
		$hash = $this->createGroup([['512', -171.0]]);

		$eMember = \structure\Member::model()
			->select('id')
			->whereStructure(self::STRUCTURE)
			->whereUser($eUser)
			->get();

		// Sans la base : le rôle de qui consulte se pose dans le cache que la page lit
		$cache = new \ReflectionProperty(\structure\MemberLib::class, 'cMemberOnline');
		$cache->setValue(NULL, [$eUser['id'] => new \Collection([self::STRUCTURE => new \structure\Member([
			'id' => $eMember['id'],
			'structure' => self::STRUCTURE,
			'visitedAt' => \Clock::datetime(),
			'role' => new \structure\Role([
				'admin' => FALSE,
				'accounting' => \structure\Role::LIMITED,
				'accountingAnalyze' => FALSE,
				'selling' => FALSE,
				'planning' => \structure\Role::DENIED,
				'productionAnalyze' => FALSE,
				'productionObserve' => FALSE,
				'commercialisationAnalyze' => FALSE,
			]),
		])])] + $cache->getValue());

		$html = $this->renderJournal(['unbalanced' => '1'], 'en lecture');

		$input = ['structure' => (string)self::STRUCTURE, 'hashes' => [$hashPurchase, $hash]];

		$opened = $this->replayPage('journal/operations', 'merge', 'GET', $eUser, $input);
		$sent = $this->replayPage('journal/operations', 'doMerge', 'POST', $eUser, $input);

		\structure\MemberLib::clearCache();

		$this->assertEquals([
			'hashes' => [$hashPurchase, $hash],
			'text' => 'Ensemble, ces deux écritures sont équilibrées.',
			'merge' => NULL,
			'fades' => TRUE,
		], $this->readPairs($html)[$hash] ?? NULL, 'en lecture : le constat, sans le geste');

		$this->assertFalse(str_contains($html, self::RULE), 'la règle ne se répète pas quand chaque groupe a le sien');

		$this->assertTrue($opened instanceof \NotAllowedAction, 'en lecture : la question ne s\'ouvre pas ('.$this->describeThrown($opened).')');
		$this->assertTrue($sent instanceof \NotAllowedAction, 'en lecture : l\'envoi est refusé ('.$this->describeThrown($sent).')');
		$this->assertEquals(2, count(array_unique(OperationLib::getByHashes([$hashPurchase, $hash])->getColumn('hash'))), 'et les deux groupes restent séparés');

	}

	private function assertNoGap(string $html, string $label): void {
		$this->assertFalse((str_contains($html, 'journal-entries-gap') or str_contains($html, 'd\'écart entre') or str_contains($html, self::RULE)), $label.' : aucun écart');
	}

	/** Une tête ouvre chaque écriture, et aucune ligne ne la précède ni ne la répète : deux écritures du même jour ne se mêlent pas. */
	private function assertHeads(string $html, int $nGroup, string $label): void {

		$hashes = [];

		foreach($this->getRows($html) as $row) {

			$hash = $row->getAttribute('data-hash');
			$isHead = str_contains($row->getAttribute('class'), 'journal-entries-head');

			if($isHead !== (isset($hashes[$hash]) === FALSE)) {
				$this->assertTrue(FALSE, $label.' : la tête ouvre l\'écriture, une seule fois ('.trim($row->textContent).')');
			}

			$hashes[$hash] = TRUE;

		}

		$this->assertEquals($nGroup, count($hashes), $label.' : une tête par écriture');

	}

	/** @return \DOMElement[] Les lignes d'écriture et les écarts, dans leur ordre. */
	private function getRows(string $html): array {

		if($html === '') {
			return [];
		}

		return iterator_to_array($this->getPath($html)->query('//*[contains(@class, "journal-entries")]/*[@data-hash]'), FALSE);

	}

	/**
	 * Les rangs de la liste, groupe par groupe et dans leur ordre : la tête, une ligne, ou l'écart tel qu'il s'affiche.
	 *
	 * @return array<string, array<array{gap: ?string}>>
	 */
	private function readGroups(string $html): array {

		$groups = [];

		foreach($this->getRows($html) as $row) {

			$gap = NULL;

			if(str_contains($row->getAttribute('class'), 'journal-entries-gap')) {
				$gap = trim(preg_replace('/[\s\x{00a0}\x{202f}€]+/u', ' ', $row->textContent));
			}

			$groups[$row->getAttribute('data-hash')][] = ['gap' => $gap];

		}

		return $groups;

	}

	/**
	 * La phrase de chaque paire, sous le hash du groupe qui la précède, avec les deux derniers groupes affichés avant elle.
	 *
	 * `merge` porte les groupes que le lien du regroupement nomme, NULL sans lien. `fades` dit que la feuille reconnait le rang
	 * sans case et son lien, pour les atténuer tant qu'une écriture est cochée au téléphone.
	 *
	 * @return array<string, array{hashes: string[], text: string, merge: ?string[], fades: bool}>
	 */
	private function readPairs(string $html): array {

		$document = new \DOMDocument();
		$document->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR);

		$pairs = [];
		$hashes = [];

		foreach(new \DOMXPath($document)->query('//*[contains(@class, "journal-entries")]/*[@data-hash or contains(@class, "journal-entries-pair")]') as $row) {

			if($row->hasAttribute('data-hash')) {

				$hash = $row->getAttribute('data-hash');

				if(end($hashes) !== $hash) {
					$hashes[] = $hash;
				}

			} else {

				$path = new \DOMXPath($document);
				$link = $path->query('.//a[contains(@href, "/journal/operations:merge")]', $row)->item(0);
				$query = parse_url($link?->getAttribute('href') ?? '', PHP_URL_QUERY);

				parse_str($query ?? '', $input);

				$pairs[end($hashes)] = [
					'hashes' => array_slice($hashes, -2),
					'text' => trim($path->query('.//p', $row)->item(0)->textContent),
					'merge' => $input['hashes'] ?? NULL,
					'fades' => (
						in_array('util-list-press-idle', explode(' ', $row->getAttribute('class')), TRUE) and
						($link === NULL or in_array('journal-entries-merge', explode(' ', $link->getAttribute('class')), TRUE))
					),
				];

			}

		}

		return $pairs;

	}

	/** La ligne d'un cahier de caisse dont l'écriture est le groupe `$hash`. */
	private function createCash(\cash\Register $eRegister, string $hash): void {

		$eCash = new \cash\Cash([
			'register' => $eRegister,
			'date' => self::DATE,
			'type' => \cash\Cash::DEBIT,
			'source' => \cash\Cash::BUY_MANUAL,
			'amountIncludingVat' => 55.0,
			'hasVat' => FALSE,
			'description' => 'Achat en caisse',
			'accountingHash' => $hash,
			'position' => 1,
			'status' => \cash\Cash::VALID,
		]);

		// Sans le Lib, qui demande un cahier au solde initial déjà saisi : le cas ne lit que le lien de la ligne à son écriture
		\cash\Cash::model()->insert($eCash);

	}

	private function createCashflow(): \bank\Cashflow {

		$eBankAccount = \bank\BankFixtureTest::createBankAccount();

		$eCashflow = new \bank\Cashflow([
			'date' => self::DATE,
			'type' => \bank\Cashflow::DEBIT,
			'amount' => -53.0,
			'memo' => 'TEST paire rattachée',
			'account' => $eBankAccount,
			'import' => \bank\BankFixtureTest::createImport($eBankAccount),
			'status' => \bank\Cashflow::ALLOCATED,
		]);

		\bank\CashflowLib::create($eCashflow);

		return $eCashflow;

	}

}
?>
