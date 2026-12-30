<?php
namespace journal;

require_once __DIR__.'/JournalListFixture.php';
require_once __DIR__.'/../../../main/main/test/ListPressFixture.php';

/**
 * Le livre-journal en partie double dit une fois, en tête de chaque écriture, ce que toutes ses lignes ont en commun : son
 * date, sa survenance, son libellé, sa pièce, son journal, son tiers. Ce que ses lignes n'ont pas en commun se lit sur chacune, et la tête ne le prête
 * jamais à l'écriture entière, même quand une recherche n'en montre qu'une ligne.
 *
 * La page est jouée puis sa vue rendue, et chaque écriture lue par sa tête et ses lignes. Ce qui est affiché se compare à ce
 * que le cas a écrit. Le rendu des colonnes et du téléphone n'est pas jugé ici.
 *
 * Décor : F5, exercice 2026 vidé de ses écritures.
 *
 * Lancement : dev/test package=journal file=JournalEntries
 */
class JournalEntriesTest extends \account\AccountingTest {

	use JournalListFixture;
	use \main\ListPressFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	public function testTheTitleNeverLendsOneLineToTheOthers(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').', ';

			$same = $this->createGroup([['6063', 60.0], ['512', -60.0]]);
			$opening = $this->createGroup([['512', 70.0, NULL, NULL, ['description' => 'Banque reprise']], ['101', -70.0, NULL, NULL, ['description' => 'Capital repris']]]);
			$partlyOpening = $this->createGroup([['512', 71.0, NULL, NULL, ['description' => 'Solde de banque']], ['101', -71.0, NULL, NULL, ['description' => 'Apport']]]);
			$carried = $this->createGroup([['512', 72.0, NULL, NULL, ['description' => 'Banque reportée']], ['120', -72.0, NULL, NULL, ['description' => 'Résultat reporté']]], JournalSetting::HASH_LETTER_RETAINED);
			$allocation = $this->createGroup([['120', 73.0, NULL, NULL, ['description' => 'Résultat affecté']], ['101', -73.0, NULL, NULL, ['description' => 'Capital augmenté']]], JournalSetting::HASH_LETTER_RETAINED);
			$numbered = $this->createGroup([['6063', 74.0, NULL, NULL, ['description' => 'Laveuse']], ['512', -74.0, NULL, NULL, ['description' => 'PIECE']]]);
			$several = $this->createGroup([['6063', 80.0, NULL, NULL, ['description' => 'Achat', 'document' => 'FA-1']], ['512', -80.0, NULL, NULL, ['description' => 'Règlement', 'document' => 'FA-2']]]);
			$partly = $this->createGroup([['6063', 90.0, NULL, NULL, ['description' => 'Fourniture', 'document' => 'FA-3']], ['512', -90.0, NULL, NULL, ['description' => 'Virement', 'document' => NULL]]]);

			// Sans le Lib : `isOpening` n'est posé que par l'ouverture d'un exercice et par l'import d'un FEC
			Operation::model()->whereHash($opening)->update(['isOpening' => TRUE]);
			Operation::model()->whereHash($carried)->whereAccountLabel('LIKE', '512%')->update(['isOpening' => TRUE]);
			Operation::model()->whereHash($partlyOpening)->whereAccountLabel('LIKE', '512%')->update(['isOpening' => TRUE]);

			$entries = $this->readEntries($this->renderJournal([], $label));

			if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
				$this->assertEquals([], $entries, $label.'le livre des recettes n\'a pas de tête d\'écriture');
				return;
			}

			$this->assertEquals([
				['Groupe posé par le test', 'PIECE', ['', '']],
				['À-nouveaux de l\'exercice 2026', 'PIECE', ['Banque reprise', 'Capital repris']],
				['Pièce PIECE', '', ['Solde de banque', 'Apport']],
				// La ligne du résultat n'est pas marquée, et l'affectation du résultat est une autre écriture
				['À-nouveaux de l\'exercice 2026', 'PIECE', ['Banque reportée', 'Résultat reporté']],
				['Pièce PIECE', '', ['Résultat affecté', 'Capital augmenté']],
				// Un libellé qui n'est que le numéro de la pièce ne se répète pas
				['Pièce PIECE', '', ['Laveuse', '']],
				['Plusieurs libellés', 'Plusieurs pièces', ['Achat · Pièce FA-1', 'Règlement · Pièce FA-2']],
				// Une ligne sans pièce : la tête ne montre pas celle de l'autre
				['Plusieurs libellés', '', ['Fourniture · Pièce FA-3', 'Virement']],
			], array_map(fn(string $hash) => [$entries[$hash]['title'], $entries[$hash]['detail'], array_column($entries[$hash]['lines'], 'detail')], [$same, $opening, $partlyOpening, $carried, $allocation, $numbered, $several, $partly]), $label.'le nom, la pièce, et ce que chaque ligne dit elle-même');

		});

	}

	public function testTheThirdPartyIsReadWhereItIs(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		$supplier = $this->createThirdParty('Fournisseur <b>');
		$customer = $this->createThirdParty('Client');

		$of = fn(\thirdParty\ThirdParty $eThirdParty) => ['thirdParty' => $eThirdParty['id']];

		$alone = $this->createGroup([['6063', 60.0], ['401', -60.0, NULL, NULL, $of($supplier)]]);

		$html = $this->renderJournal([], 'un seul tiers');
		$entry = $this->readEntries($html)[$alone];

		$this->assertEquals('PIECE · '.$supplier['name'], $entry['detail'], 'le tiers d\'une seule ligne est celui de l\'écriture');
		$this->assertEquals(['', ''], array_column($entry['lines'], 'thirdParty'), 'et aucune ligne ne le répète');
		$this->assertFalse($this->hasThirdPartyColumn($html), 'sans tiers sur une ligne, la colonne n\'existe pas');

		$missing = $this->createGroup([['411', 61.0], ['401', -61.0, NULL, NULL, $of($supplier)]]);
		$two = $this->createGroup([['411', 62.0, NULL, NULL, $of($customer)], ['401', -62.0, NULL, NULL, $of($supplier)]]);
		$opening = $this->createGroup([['512', 63.0], ['401', -63.0, NULL, NULL, $of($supplier)]]);

		// Sans le Lib : `isOpening` n'est posé que par l'ouverture d'un exercice et par l'import d'un FEC
		Operation::model()->whereHash($opening)->update(['isOpening' => TRUE]);

		$html = $this->renderJournal([], 'plusieurs cas');
		$entries = $this->readEntries($html);

		$this->assertTrue($this->hasThirdPartyColumn($html), 'une ligne a son propre tiers : la colonne existe');

		foreach([
			'un autre compte de tiers sans le sien' => [$missing, 'PIECE', ['', $supplier['name']]],
			'deux tiers' => [$two, 'PIECE · Plusieurs tiers', [$customer['name'], $supplier['name']]],
			'des à-nouveaux' => [$opening, 'PIECE', ['', $supplier['name']]],
		] as $name => [$hash, $detail, $thirdParties]) {
			$this->assertEquals([$detail, $thirdParties], [$entries[$hash]['detail'], array_column($entries[$hash]['lines'], 'thirdParty')], $name.' : chaque ligne dit le sien');
		}

	}

	/** Une recherche ne montre qu'une partie des lignes : la tête parle toujours de l'écriture entière, et l'écart se tait. */
	public function testASearchDoesNotChangeWhatTheHeadSays(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		$balanced = $this->createGroup([['6063', 60.0, NULL, NULL, ['description' => 'Achat', 'document' => 'FA-1']], ['512', -60.0, NULL, NULL, ['description' => 'Règlement', 'document' => NULL]]]);
		$short = $this->createGroup([['6063', 70.0], ['512', -58.0]]);

		$entries = $this->readEntries($this->renderJournal([], 'tout'));

		$this->assertEquals([NULL, '12,00 d\'écart entre débit et crédit'], [$entries[$balanced]['gap'], $entries[$short]['gap']], 'témoin : toutes les lignes affichées, l\'écart se dit');

		$entries = $this->readEntries($this->renderJournal(['accountLabel' => '6063'], 'un compte'));

		$this->assertEquals(['Plusieurs libellés', '1 ligne sur 2', ['Achat · Pièce FA-1'], NULL], [
			$entries[$balanced]['title'], $entries[$balanced]['detail'], array_column($entries[$balanced]['lines'], 'detail'), $entries[$balanced]['gap'],
		], 'la ligne cherchée ne prête ni son libellé ni sa pièce à l\'écriture');

		$this->assertEquals(['PIECE · 1 ligne sur 2', NULL], [$entries[$short]['detail'], $entries[$short]['gap']], 'une ligne sur deux ne fait pas un écart');

		$whole = $this->createGroup([['6063', 30.0], ['6064', -20.0]]);

		$this->assertEquals('10,00 d\'écart entre débit et crédit', $this->readEntries($this->renderJournal([], 'tout'))[$whole]['gap'], 'témoin : l\'écart de deux charges');
		$this->assertEquals(NULL, $this->readEntries($this->renderJournal(['accountLabel' => '606'], 'une classe'))[$whole]['gap'], 'un compte cherché tait l\'écart, même d\'une écriture affichée en entier');

	}

	/** L'achat d'un jour et son règlement d'un autre : la tête ne prête la date d'aucune ligne aux autres. */
	public function testTheDateIsReadWhereItIs(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').', ';

			$one = $this->createGroup([['6063', 60.0, NULL, '2026-03-02'], ['512', -60.0, NULL, '2026-03-02']]);
			$two = $this->createGroup([['6063', 61.0, NULL, '2026-06-10'], ['512', -61.0, NULL, '2026-12-20']]);

			$html = $this->renderJournal([], $label);

			if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
				$this->assertEquals([], $this->readEntries($html), $label.'le livre des recettes garde ses titres de date');
				return;
			}

			$entries = $this->readEntries($html);

			$this->assertEquals(['02/03/2026', ['', '']], [$entries[$one]['date'], array_column($entries[$one]['lines'], 'detail')], $label.'une seule date, en tête');
			$this->assertEquals(['Plusieurs dates', ['10/06/2026', '20/12/2026']], [$entries[$two]['date'], array_column($entries[$two]['lines'], 'detail')], $label.'deux dates, chacune sur sa ligne');

			foreach(['6063' => '10/06/2026', '512' => '20/12/2026'] as $account => $date) {

				$entries = $this->readEntries($this->renderJournal(['accountLabel' => (string)$account], $label.$account));

				$this->assertEquals(['02/03/2026', ['']], [$entries[$one]['date'], array_column($entries[$one]['lines'], 'detail')], $label.$account.' cherché : témoin');
				$this->assertEquals(['Plusieurs dates', [$date]], [$entries[$two]['date'], array_column($entries[$two]['lines'], 'detail')], $label.$account.' cherché : la seule ligne affichée garde sa date');

			}

			$entries = $this->readEntries($this->renderJournal(['periodStart' => '2026-12-01', 'periodEnd' => '2026-12-31'], $label.'décembre'));

			$this->assertEquals([FALSE, TRUE], [isset($entries[$one]), isset($entries[$two])], $label.'décembre ne montre que l\'écriture qui y a une ligne');
			$this->assertEquals(['Plusieurs dates', 'PIECE · 1 ligne sur 2', ['20/12/2026']], [$entries[$two]['date'], $entries[$two]['detail'], array_column($entries[$two]['lines'], 'detail')], $label.'et le dit');

		});

	}

	/** La survenance, quand elle s'écarte de la date de l'écriture, se lit en tête si toutes les lignes ont la même. */
	public function testTheOccurrenceIsReadWhereItIs(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		$create = function(float $amount, string $occurredAt, string $occurredAtBank): string {

			$hash = $this->createGroup([['6063', $amount], ['512', -$amount]]);

			// Sans le Lib, dont la création aligne la survenance sur la date : le cas pose la sienne à chaque ligne
			Operation::model()->whereHash($hash)->whereType(Operation::DEBIT)->update(['occurredAt' => $occurredAt]);
			Operation::model()->whereHash($hash)->whereType(Operation::CREDIT)->update(['occurredAt' => $occurredAtBank]);

			return $hash;

		};

		$same = $create(60.0, '2026-05-04', '2026-05-04');
		$two = $create(61.0, '2026-05-05', '2026-05-06');
		$partly = $create(62.0, '2026-05-07', self::DATE);

		$read = fn(array $entry) => [$entry['occurred'], array_column($entry['lines'], 'detail')];

		$entries = $this->readEntries($this->renderJournal([], 'survenances'));

		$this->assertEquals(['Survenance le 04/05/2026', ['', '']], $read($entries[$same]), 'la même pour toutes les lignes');
		$this->assertEquals(['Plusieurs dates de survenance', ['Survenance le 05/05/2026', 'Survenance le 06/05/2026']], $read($entries[$two]), 'deux survenances');
		$this->assertEquals(['', ['Survenance le 07/05/2026', '']], $read($entries[$partly]), 'une seule ligne s\'écarte de sa date');

		$entries = $this->readEntries($this->renderJournal(['accountLabel' => '512'], 'un compte'));

		$this->assertEquals(['Plusieurs dates de survenance', ['Survenance le 06/05/2026']], $read($entries[$two]), 'une ligne cherchée ne prête pas la sienne');
		$this->assertEquals(['', ['']], $read($entries[$partly]), 'ni celle qui n\'en a pas');

	}

	/** Chaque ligne garde son montant dans sa colonne, et les totaux sont ceux des lignes affichées. */
	public function testTheAmountsAreThoseOfTheLines(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		$purchase = $this->createGroup([['6063', 100.0], ['44566', 20.5], ['512', -120.5]]);
		$sale = $this->createGroup([['512', 1234.56], ['701', -1234.56]]);

		$html = $this->renderJournal([], 'montants');
		$entries = $this->readEntries($html);

		$read = function(array $entry): array {
			$amounts = array_map(fn(array $line) => $line['debit'].'|'.$line['credit'], $entry['lines']);
			sort($amounts);
			return $amounts;
		};

		$this->assertEquals([['100,00|', '20,50|', '|120,50'], ['1 234,56|', '|1 234,56']], [$read($entries[$purchase]), $read($entries[$sale])], 'le montant et le sens de chaque ligne');
		$this->assertEquals(['1 355,06', '1 355,06'], $this->readTotals($html), 'les deux totaux');

		$this->assertEquals(['1 234,56', '120,50'], $this->readTotals($this->renderJournal(['accountLabel' => '512'], 'la banque')), 'les totaux du compte cherché');

	}

	/** Une écriture validée en partie est fermée en entier, même quand la recherche n'en montre que la ligne libre. */
	public function testTheLockIsJudgedOnEveryLine(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, FALSE);

		$free = $this->createGroup([['6063', 60.0], ['512', -60.0]]);
		$locked = $this->createGroup([['6063', 61.0], ['512', -61.0]]);

		// Sans la validation du journal, qui numéroterait toutes les lignes jusqu'à la date
		Operation::model()->whereHash($locked)->whereAccountLabel('LIKE', '512%')->update(['number' => 1]);

		foreach(['tout' => [], 'la ligne libre' => ['accountLabel' => '6063']] as $name => $input) {

			$entries = $this->readEntries($this->renderJournal($input, $name));

			$this->assertEquals([FALSE, TRUE, TRUE], [$entries[$free]['isLocked'], $entries[$free]['isSelectable'], $entries[$free]['isDeletable']], $name.' : témoin, une écriture libre');
			$this->assertEquals([TRUE, FALSE, FALSE], [$entries[$locked]['isLocked'], $entries[$locked]['isSelectable'], $entries[$locked]['isDeletable']], $name.' : le cadenas, sans case ni suppression');

		}

	}

	/** La case qui coche toute la liste n'est là que si une écriture au moins peut être cochée. */
	public function testTheHeadBoxNeedsASelectableEntry(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, FALSE);

		$free = $this->createGroup([['6063', 60.0], ['512', -60.0]]);
		$locked = $this->createGroup([['6063', 61.0], ['512', -61.0]]);

		Operation::model()->whereHash($locked)->update(['number' => 1]);

		$count = fn(string $html) => $this->getPath($html)->query('//*[contains(@class, "journal-entries-columns")]//input[contains(@class, "batch-all")]')->length;

		$this->assertEquals(1, $count($this->renderJournal([], 'une écriture libre')), 'une écriture libre à côté d\'une écriture validée : la case est là');

		Operation::model()->whereHash($free)->update(['number' => 2]);

		$html = $this->renderJournal([], 'tout validé');

		$this->assertEquals(2, count($this->readEntries($html)), 'témoin, les deux écritures sont affichées');
		$this->assertEquals(0, $count($html), 'aucune écriture à cocher : pas de case');

	}

	/**
	 * Au téléphone, l'appui long coche l'écriture depuis n'importe lequel de ses rangs : ils partagent la valeur de groupe de
	 * leur tête, qui a la seule case, et deux écritures n'ont pas la même. Une écriture verrouillée s'atténue en entier.
	 */
	public function testEveryRowOfAnEntryLeadsToItsCheckbox(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, FALSE);

		$free = $this->createGroup([['6063', 60.0], ['512', -60.0]]);
		$unbalanced = $this->createGroup([['6063', 62.0], ['512', -50.0]]);
		$locked = $this->createGroup([['6063', 61.0], ['512', -61.0]]);

		// Sans la validation du journal, qui numéroterait toutes les lignes jusqu'à la date
		Operation::model()->whereHash($locked)->update(['number' => 1]);

		$html = $this->renderJournal([], 'appui long');
		$path = $this->getPath($html);
		$groups = [];

		foreach($path->query('//*[contains(@class, "journal-entries")][@data-list-press]/*[@data-hash]') as $row) {

			$groups[$row->getAttribute('data-hash')][] = [
				$row->getAttribute('data-list-press-group'),
				$path->query('.//input[@name="batch[]"]', $row)->length,
			];

		}

		$this->assertEquals([[$free, 1], [$free, 0], [$free, 0]], $groups[$free] ?? [], 'la tête et ses deux lignes');
		$this->assertEquals([[$unbalanced, 1], [$unbalanced, 0], [$unbalanced, 0], [$unbalanced, 0]], $groups[$unbalanced] ?? [], 'la tête, ses deux lignes et son écart');
		$this->assertEquals([[$locked, 0], [$locked, 0], [$locked, 0]], $groups[$locked] ?? [], 'aucune case dans l\'écriture verrouillée');

		// Les trois rangs de l'écriture verrouillée, et les totaux
		$this->assertIdleRows(4, 7, $html, 'livre-journal');

	}

	/** Un exercice dont aucune écriture ne se coche n'a pas d'appui long à refuser. */
	public function testNoPressWithoutAnyCheckbox(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, FALSE);

		$hash = $this->createGroup([['6063', 60.0], ['512', -60.0]]);
		$count = fn(string $html) => $this->getPath($html)->query('//*[@data-list-press]')->length;

		$this->assertEquals(1, $count($this->renderJournal([], 'une écriture libre')), 'témoin, une écriture se coche');

		Operation::model()->whereHash($hash)->update(['number' => 1]);

		$this->assertEquals(0, $count($this->renderJournal([], 'une écriture verrouillée')), 'aucune ne se coche');

	}

	/**
	 * Valider jusqu'à une écriture à plusieurs dates s'arrête à sa première date et la valide pourtant en entier : une écriture
	 * passée entre ses deux dates reste à valider. Le lien nomme sa première ligne, même quand la charge n'est pas la première.
	 */
	public function testTheValidationStopsAtTheFirstDate(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, FALSE);

		$chargeFirst = $this->createGroup([['6063', 61.0, NULL, '2026-07-05'], ['512', -61.0, NULL, '2026-07-13']]);
		$between = $this->createGroup([['6063', 62.0, NULL, '2026-07-10'], ['512', -62.0, NULL, '2026-07-10']]);
		$bankFirst = $this->createGroup([['6063', 63.0, NULL, '2026-08-20'], ['512', -63.0, NULL, '2026-08-02']]);

		$entries = $this->readEntries($this->renderJournal([], 'valider'));

		foreach([
			'la charge en premier' => [$chargeFirst, 'Valider les écritures jusqu\'au 05/07/2026', '2026-07-05', TRUE],
			'une seule date' => [$between, 'Valider les écritures jusqu\'au 10/07/2026', '2026-07-10', FALSE],
			'la banque en premier' => [$bankFirst, 'Valider les écritures jusqu\'au 02/08/2026', '2026-08-02', TRUE],
		] as $name => [$hash, $text, $date, $isWhole]) {

			$this->assertEquals($text, $entries[$hash]['validate'], $name.' : la date du geste');

			$eOperation = OperationLib::getById($entries[$hash]['validateId']);
			$this->assertEquals([$hash, $date], [$eOperation['hash'], $eOperation['date']], $name.' : la ligne qu\'il nomme');

			$panel = new OperationWriteUi()->getLock($this->eStructure, $eOperation, new \Collection());
			$this->assertEquals($isWhole, str_contains($panel->body, 'sera validée en entier'), $name.' : la confirmation prévient pour les lignes datées après');

		}

		$thrown = $this->replayPage('journal/operation', 'doLock', 'POST', $this->getUser(), [
			'structure' => (string)self::STRUCTURE,
			'id' => $entries[$chargeFirst]['validateId'],
		]);

		$this->assertTrue($thrown instanceof \ReloadAction, 'la validation passe ('.$this->describeThrown($thrown).')');

		$isValidated = fn(string $hash) => OperationLib::getByHash($hash)->makeArray(fn(Operation $eOperation) => $eOperation['number'] !== NULL);

		$this->assertEquals([[TRUE, TRUE], [FALSE, FALSE], [FALSE, FALSE]], array_map(fn(string $hash) => array_values($isValidated($hash)), [$chargeFirst, $between, $bankFirst]), 'toutes les lignes de l\'écriture, et elle seule');

	}

	/**
	 * Le rattachement d'une pièce qui existait au journal ne lie que sa ligne de banque : sa suppression passe par le panneau
	 * de l'opération bancaire, qui dit ce qu'il détache, même quand la recherche ne montre que l'autre ligne.
	 */
	public function testTheBankLinkIsJudgedOnEveryLine(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, FALSE);

		$free = $this->createGroup([['6063', 60.0], ['512', -60.0]]);
		$linked = $this->createGroup([['6063', 61.0], ['512', -61.0]]);

		$eCashflow = \cash\RegisterFixtureTest::createCashflow(\bank\Cashflow::DEBIT, 61.0, 'PRLV FOURNISSEUR', self::DATE);

		OperationCashflowLib::create(new OperationCashflow([
			'operation' => OperationLib::getByHash($linked)->find(fn(Operation $eOperation) => $eOperation['type'] === Operation::CREDIT, limit: 1),
			'cashflow' => $eCashflow,
			'hash' => $linked,
		]));

		foreach(['tout' => [], 'la charge' => ['accountLabel' => '6063'], 'la banque' => ['accountLabel' => '512']] as $name => $input) {

			$entries = $this->readEntries($this->renderJournal($input, $name));

			$this->assertEquals([TRUE, NULL], [$entries[$free]['isDeletable'], $entries[$free]['cashflowId']], $name.' : témoin, sans opération bancaire');
			$this->assertEquals([FALSE, (string)$eCashflow['id']], [$entries[$linked]['isDeletable'], $entries[$linked]['cashflowId']], $name.' : par l\'opération bancaire');

		}

	}

	/**
	 * Une écriture née du rapprochement d'une vente se supprime comme une autre, et le panneau de l'opération bancaire la
	 * refuse. Sa roue ne mène donc pas à ce panneau, même quand la ligne affichée n'est pas celle qui porte le lien.
	 */
	public function testAReconciledEntryIsNotDeletedByItsCashflow(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, FALSE);

		$reconciled = $this->createGroup([['512', 61.0], ['701', -61.0]]);

		$eCashflow = \cash\RegisterFixtureTest::createCashflow(\bank\Cashflow::CREDIT, 61.0, 'VIREMENT CLIENT', self::DATE);

		OperationCashflowLib::create(new OperationCashflow([
			'operation' => OperationLib::getByHash($reconciled)->find(fn(Operation $eOperation) => $eOperation['type'] === Operation::DEBIT, limit: 1),
			'cashflow' => $eCashflow,
			'hash' => $reconciled,
		]));

		// Sans le Lib, qui poserait un règlement sur une vente : le cas ne lit que le lien entre l'écriture et son rapprochement
		$eReconciliation = new \bank\Reconciliation([
			'cashflow' => $eCashflow,
			'source' => \bank\Reconciliation::SALE,
			'amount' => 61.0,
			'paidAt' => self::DATE,
			'accountingHash' => $reconciled,
		]);
		\bank\Reconciliation::model()->insert($eReconciliation);

		foreach(['tout' => [], 'la vente' => ['accountLabel' => '701'], 'la banque' => ['accountLabel' => '512']] as $name => $input) {

			$entry = $this->readEntries($this->renderJournal($input, $name))[$reconciled];

			$this->assertEquals([TRUE, NULL], [$entry['isDeletable'], $entry['cashflowId']], $name.' : sans passer par l\'opération bancaire');

		}

	}

	/** La fin d'une page coupe une écriture à deux dates : la validation nomme sa première date, que porte la ligne de la page suivante. */
	public function testTheValidationReadsBeyondThePage(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, FALSE);

		$cut = $this->createGroup([['6063', 61.0, NULL, '2026-01-05'], ['512', -61.0, NULL, '2026-12-28']]);
		$this->createGroup(array_fill(0, OperationLib::MAX_BY_PAGE - 1, ['6063', 1.0]));

		$entry = $this->readEntries($this->renderJournal([], 'première page'))[$cut];

		$this->assertEquals(['Plusieurs dates', 'PIECE · 1 ligne sur 2', ['28/12/2026']], [$entry['date'], $entry['detail'], array_column($entry['lines'], 'detail')], 'témoin : la page ne montre que la dernière ligne');
		$this->assertEquals(['Valider les écritures jusqu\'au 05/01/2026', '2026-01-05'], [$entry['validate'], OperationLib::getById($entry['validateId'])['date']], 'la première date de l\'écriture');

	}

	/** Des à-nouveaux et une écriture tenue dans un journal de bilan ne s'équilibrent pas seuls, et n'ont rien à corriger. */
	public function testAnExpectedGapIsNotAnnounced(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, FALSE);

		$eJournalCodeBilan = JournalCodeLib::getForBilan()->first();

		$retained = $this->createGroup([['101', -500.0]], JournalSetting::HASH_LETTER_RETAINED);
		$bilan = $this->createGroup([['101', -1000.0, $eJournalCodeBilan], ['512', 900.0, $eJournalCodeBilan]]);
		$across = $this->createGroup([['101', -1000.0, $eJournalCodeBilan], ['512', 900.0]]);

		$entries = $this->readEntries($this->renderJournal([], 'écarts attendus'));

		$this->assertEquals([NULL, NULL, '100,00 d\'écart entre débit et crédit'], [$entries[$retained]['gap'], $entries[$bilan]['gap'], $entries[$across]['gap']], 'seule l\'écriture à cheval sur le bilan est à corriger');

	}

	/** Le journal se lit en tête quand il est celui de chaque ligne, sur chaque ligne sinon, et nulle part sous son onglet. */
	public function testTheJournalIsReadWhereItIs(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, FALSE);

		$eJournalCodeBuy = JournalCodeLib::askByCode(JournalSetting::JOURNAL_CODE_BUY);
		$od = JournalCodeLib::askByCode(JournalSetting::JOURNAL_CODE_OD)['code'];

		$same = $this->createGroup([['6063', 60.0, $eJournalCodeBuy], ['512', -60.0, $eJournalCodeBuy]]);
		$two = $this->createGroup([['6063', 61.0, $eJournalCodeBuy], ['512', -61.0]]);

		$read = fn(array $entry) => [$entry['journal'], array_column($entry['lines'], 'journal')];

		$entries = $this->readEntries($this->renderJournal([], 'général'));

		$this->assertEquals([$eJournalCodeBuy['code'], ['', '']], $read($entries[$same]), 'un seul journal, en tête');
		$this->assertEquals(['', [$eJournalCodeBuy['code'], $od]], $read($entries[$two]), 'deux journaux, sur les lignes');

		$entries = $this->readEntries($this->renderJournal(['journalCode' => (string)$eJournalCodeBuy['id']], 'onglet'));

		$this->assertEquals(['', ['', '']], $read($entries[$same]), 'l\'onglet le dit déjà');

	}

	/**
	 * La roue agit sur l'écriture : elle ne propose pas de la supprimer quand une ligne fonde la valeur d'une fiche, même si
	 * cette ligne n'est pas affichée, et chaque ligne retrouve son écriture depuis une adresse qui la nomme.
	 */
	public function testTheGearJudgesEveryLine(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, FALSE);

		$free = $this->createGroup([['6063', 60.0], ['512', -60.0]]);
		$linked = $this->createGroup([['215', 2000.0], ['512', -2000.0]]);

		$eOperation = Operation::model()
			->select(['id', 'hash'])
			->whereHash($linked)
			->whereType(Operation::DEBIT)
			->get();

		// Sans la page : le cas ne lit que le lien entre la ligne et sa fiche
		$eOperationAsset = new OperationAsset([
			'operation' => $eOperation,
			'asset' => \asset\AssetFixtureTest::asset($this->eFinancialYear, ['value' => 2000.0, 'description' => 'Matériel']),
			'amount' => 2000.0,
			'mode' => OperationAsset::MATCH,
		]);
		OperationAsset::model()->insert($eOperationAsset);

		foreach(['tout' => [], 'le compte de l\'autre ligne' => ['accountLabel' => '512']] as $name => $input) {

			$entries = $this->readEntries($this->renderJournal($input, $name));

			$this->assertTrue($entries[$free]['isDeletable'], $name.' : témoin, une écriture libre peut être supprimée');
			$this->assertFalse($entries[$linked]['isDeletable'], $name.' : pas celle dont une ligne fonde une fiche');

		}

		$entries = $this->readEntries($this->renderJournal([], 'adresse'));
		$ids = OperationLib::getByHash($free)->getIds();
		sort($ids);

		$this->assertEquals(array_map(strval(...), $ids), $entries[$free]['ids'], 'chaque ligne mène à la roue de son écriture');

	}

	private function createThirdParty(string $name): \thirdParty\ThirdParty {

		$eThirdParty = new \thirdParty\ThirdParty(['name' => $name.' '.uniqid()]);
		\thirdParty\ThirdPartyLib::create($eThirdParty);

		return $eThirdParty;

	}

	/** @return string[] Le total des débits, puis celui des crédits */
	private function readTotals(string $html): array {

		$path = $this->getPath($html);

		return array_map(
			fn(string $side) => $this->readText($path->query('//*[contains(@class, "journal-entries-total")]/*[contains(@class, "-'.$side.'")]')->item(0)),
			['debit', 'credit'],
		);

	}

	private function readText(?\DOMNode $node): string {
		return trim(preg_replace('/[\s\x{00a0}\x{202f}€]+/u', ' ', $node?->textContent ?? ''));
	}

	private function hasThirdPartyColumn(string $html): bool {
		return ($this->getPath($html)->query('//*[contains(@class, "journal-entries")]/*[contains(@class, "util-table-head")]/*[text()="Tiers"]')->length === 1);
	}

	/**
	 * Chaque écriture affichée, par son hash : ce que dit sa tête, puis ses lignes dans l'ordre des comptes affichés, débits
	 * d'abord.
	 *
	 * @return array<string, array{
	 *   title: string, date: string, occurred: string, detail: string, journal: string, isLocked: bool, isSelectable: bool,
	 *   isDeletable: bool, cashflowId: ?string, validate: string, validateId: ?string, ids: string[], lines: array[], gap: ?string
	 * }>
	 */
	private function readEntries(string $html): array {

		if($html === '') {
			return [];
		}

		$path = $this->getPath($html);

		$read = fn(string $query, \DOMNode $row) => $this->readText($path->query($query, $row)->item(0));

		$readId = function(string $action, \DOMNode $row) use ($path): ?string {

			$url = $path->query('.//a[contains(@href, "'.$action.'")]', $row)->item(0)?->getAttribute('href');

			return ($url !== NULL and preg_match('/[?&]id=(\d+)/', $url, $matches) === 1) ? $matches[1] : NULL;

		};

		$entries = [];

		foreach($path->query('//*[contains(@class, "journal-entries")]/*[@data-hash]') as $row) {

			$hash = $row->getAttribute('data-hash');
			$class = $row->getAttribute('class');

			if(str_contains($class, 'journal-entries-head')) {

				$ids = explode(' ', $path->query('.//a[@data-view-operation]', $row)->item(0)->getAttribute('data-view-operation'));
				sort($ids);

				$entries[$hash] = [
					'title' => $read('*[contains(@class, "-label")]/a', $row),
					'date' => $read('.//*[contains(@class, "-date")]/text()', $row),
					'occurred' => $read('.//*[contains(@class, "-occurred")]', $row),
					'detail' => $read('.//*[contains(@class, "-detail")]', $row),
					'journal' => $read('*[contains(@class, "-journal")]', $row),
					'isLocked' => ($path->query('*[contains(@class, "-lock")]', $row)->length === 1),
					'isSelectable' => ($path->query('.//input[@name="batch[]"]', $row)->length === 1),
					'cashflowId' => $readId('/bank/cashflow:deAllocate', $row),
					'validate' => $read('.//a[contains(@href, "/journal/operation:lock")]', $row),
					'validateId' => $readId('/journal/operation:lock', $row),
					'isDeletable' => ($path->query('.//a[contains(@href, "/journal/operation:delete")]', $row)->length === 1),
					'ids' => $ids,
					'lines' => [],
					'gap' => NULL,
				];

			} else if(str_contains($class, 'journal-entries-gap')) {
				$entries[$hash]['gap'] = $read('.', $row);
			} else {

				$isCredit = ($read('*[contains(@class, "-debit")]', $row) === '');

				$entries[$hash]['lines'][($isCredit ? 'credit ' : 'debit ').count($entries[$hash]['lines'])] = [
					'detail' => $read('*[contains(@class, "-label")]/*[contains(@class, "util-annotation")]', $row),
					'thirdParty' => $read('*[contains(@class, "-third")]', $row),
					'journal' => $read('*[contains(@class, "-journal")]', $row),
					'debit' => $read('*[contains(@class, "-debit")]', $row),
					'credit' => $read('*[contains(@class, "-credit")]', $row),
				];

			}

		}

		// Le produit ne départage pas les lignes d'une même date : le débit d'abord, comme les cas les écrivent
		foreach($entries as $hash => $entry) {
			krsort($entry['lines']);
			$entries[$hash]['lines'] = array_values($entry['lines']);
		}

		return $entries;

	}

}
?>
