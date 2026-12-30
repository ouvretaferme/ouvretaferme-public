<?php
namespace vat;

/**
 * Le rattachement des écritures à la déclaration de TVA qui les a prises (lot tva-rattachement,
 * proposition validée le 12/10/2026).
 *
 * Une écriture garde sa date. Le dépôt la rattache à la déclaration (`journalOperation.vatDeclaration`)
 * et ne valide qu'elle :
 *  - une déclaration déposée se relit par ses seules écritures rattachées, même quand une écriture
 *    saisie en retard tombe ensuite dans sa période ;
 *  - un brouillon prend ce qui n'est rattaché à rien, daté au plus tard de la fin de sa période, depuis
 *    le début de la première déclaration déposée et pas avant ;
 *  - une écriture rattachée ne se modifie ni ne se supprime plus ;
 *  - le FEC suit l'ordre des numéros, qui est celui de la validation et non plus celui des dates.
 *
 * Les écritures rattrapées se rangent pour le bloc qui les montre (VatLib::getCaughtUp()) : les ventes
 * comptées avec leur mention, la déduction dans son délai ou perdue, et les ventes qui se déclarent par une
 * rectificative (BOI-TVA-DECLA-20-20-20-10, § 240 et 245), que la déclaration prend sans les compter une fois
 * l'utilisateur l'a dit.
 *
 * Les deux tenues sont parcourues : la tenue change ce que le dépôt numérote, rien au livre des recettes, qui
 * n'a pas de numéro. Le rattachement ne lit pas l'assujettissement, ce que `eachAccountingMode()` vérifie. Les cas
 * qui recalculent une déclaration ou l'écrivent en comptabilité le lisent (`DeclarationPurchaseLib::isConcerned()`,
 * `Operation::getHasVat()`) et gardent `eachRegime()`, sans le poser : une structure non assujettie ne dépose pas.
 *
 * L'exercice et les déclarations sont posés en 2033, et 2032 pour l'exercice antérieur, que la structure de référence n'occupe pas : une
 * déclaration se lit par ses dates, et celles de la structure la chevaucheraient.
 *
 * Lancement : dev/test package=vat file=DeclarationAttachment
 */
class DeclarationAttachmentTest extends \account\AccountingTest {

	private const ACCOUNT_BANK = '512';
	private const ACCOUNT_SALE = '701';
	private const ACCOUNT_CHARGE = '606';
	private const ACCOUNT_VAT_DEDUCTIBLE = '44566';
	private const ACCOUNT_VAT_REFUND = '44583';

	private \user\User $eUser;

	public function init(): void {

		parent::init();

		$this->eStructure = \structure\Structure::model()->select(\structure\Structure::getSelection())->whereId(static::STRUCTURE)->get();

		// Le dépôt écrit qui l'a fait
		\user\ConnectionLib::setOnline($this->user());

		// La comptabilisation de la liquidation lit le plan et les tiers de la structure connectée
		\structure\Structure::setConnected(\structure\StructureLib::getById($this->eStructure['id']));

	}

	public function setUp(): void {
		parent::setUp();
		// Écritures de masse hors Lib : le cas part de tables vides le temps de sa transaction, que le rollback rend intactes.
		DeclarationHistory::model()->whereId('!=', NULL)->delete();
		Declaration::model()->whereId('!=', NULL)->delete();
	}

	/**
	 * Le trimestre 2 déposé d'abord, puis le trimestre 3 :
	 *  - A, en mai, est pris par le trimestre 2 ;
	 *  - B, en août, attend le trimestre 3 ;
	 *  - D, en février, précède la première déclaration déposée : aucune ne le prend ;
	 *  - C, saisi après le dépôt du trimestre 2 et daté d'avril, dans sa période : le trimestre 2 ne change
	 *    pas, et c'est le trimestre 3 qui le prend.
	 */
	public function testAnEntryKeepsItsDateAndIsTakenOnceByTheNextDeclaration(): void {

		$this->eachAccountingMode(function(string $accountingMode) {

			$label = $accountingMode;

			$this->reset();

			$eFinancialYear = $this->insertFinancialYear($accountingMode);

			$eDeclarationSecond = $this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30');
			$eDeclarationThird = $this->insertDeclaration($eFinancialYear, '2033-07-01', '2033-09-30');

			$this->insertPiece($eFinancialYear, 'A', '2033-05-10');
			$this->insertPiece($eFinancialYear, 'B', '2033-08-15');
			$this->insertPiece($eFinancialYear, 'D', '2033-02-01');

			DeclarationLib::declare($eDeclarationSecond);

			$this->assertEquals([
				'A' => $eDeclarationSecond['id'],
				'B' => NULL,
				'D' => NULL,
			], $this->attachments(), $label.' : le trimestre 2 prend la pièce de sa période, les deux lignes ensemble');

			$this->insertPiece($eFinancialYear, 'C', '2033-04-05');

			$this->assertEquals(['A'], $this->read('2033-04-01', '2033-06-30'), $label.' : le trimestre 2 déposé se relit sans la pièce saisie après lui');
			$this->assertEquals(['B', 'C'], $this->read('2033-07-01', '2033-09-30'), $label.' : le trimestre 3 prend la pièce en retard, et rien d\'avant le trimestre 2');

			DeclarationLib::declare($eDeclarationThird);

			$this->assertEquals([
				'A' => $eDeclarationSecond['id'],
				'B' => $eDeclarationThird['id'],
				'C' => $eDeclarationThird['id'],
				'D' => NULL,
			], $this->attachments(), $label.' : chaque pièce est prise une fois, et C garde sa date d\'avril');

			$this->assertEquals(['A'], $this->read('2033-04-01', '2033-06-30'), $label.' : le trimestre 2 n\'a pas bougé');

			$expectedNumbers = match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => ['A' => 1, 'B' => 3, 'C' => 2, 'D' => NULL],
				\financialYear\FinancialYear::CASH_RECEIPTS => ['A' => NULL, 'B' => NULL, 'C' => NULL, 'D' => NULL],
			};

			$this->assertEquals($expectedNumbers, $this->numbers(), $label.' : le dépôt ne numérote que ce qu\'il prend, dans l\'ordre des dates de chacun');

			$expectedFec = match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => ['A', 'C', 'B', 'D'],
				\financialYear\FinancialYear::CASH_RECEIPTS => ['D', 'C', 'A', 'B'],
			};

			$this->assertEquals($expectedFec, $this->fecOrder($eFinancialYear), $label.' : le FEC suit les numéros, puis les dates des écritures non validées');

		});

	}

	/**
	 * Réenregistrer le trimestre 2 déposé le rouvre (DeclarationLib::saveCerfa()) :
	 *  - A, qu'il avait pris, reste à lui, et le brouillon le lit encore ;
	 *  - C, saisi après le dépôt et daté d'avril, entre dans le brouillon comme dans tout brouillon de la période ;
	 *  - le second dépôt prend C et laisse A où il est.
	 */
	public function testAReopenedDeclarationKeepsWhatItTook(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->reset();

			// Réenregistrer une déclaration n'est permis qu'une fois sa période finie (Declaration::acceptUpdate())
			$this->setClock('2033-07-20 10:00:00');

			$eFinancialYear = $this->insertFinancialYear($accountingMode);

			$eDeclaration = $this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30');

			$this->insertPiece($eFinancialYear, 'A', '2033-05-10');

			DeclarationLib::declare($eDeclaration);

			$this->insertPiece($eFinancialYear, 'C', '2033-04-05');

			$this->correct($eFinancialYear, '2033-04-01', '2033-06-30');

			$this->assertEquals(Declaration::DRAFT, DeclarationLib::getByDates('2033-04-01', '2033-06-30')['status'], $label.' : contrôle du décor, le trimestre 2 est rouvert');
			$this->assertEquals(['A', 'C'], $this->read('2033-04-01', '2033-06-30'), $label.' : le brouillon rouvert lit ce que son dépôt a pris, et la pièce saisie depuis');

			DeclarationLib::declare(DeclarationLib::getByDates('2033-04-01', '2033-06-30'));

			$this->assertEquals([
				'A' => $eDeclaration['id'],
				'C' => $eDeclaration['id'],
			], $this->attachments(), $label.' : le second dépôt prend C, A reste à la déclaration qui l\'a prise');

			$this->assertEquals(['A', 'C'], $this->read('2033-04-01', '2033-06-30'), $label.' : redéposé, le trimestre 2 se relit par ses deux pièces');

		});

	}

	/**
	 * Réinitialiser efface la déclaration (declaration.p.php, doReset). Un brouillon jamais déposé s'efface ;
	 * une déclaration déposée non, ni une fois rouverte, sans quoi ses écritures resteraient validées et
	 * rattachées à une déclaration disparue.
	 */
	public function testADeclarationThatTookEntriesIsNotReset(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->reset();
			$this->setClock('2033-07-20 10:00:00');

			$eFinancialYear = $this->insertFinancialYear($accountingMode);

			$eDeclaration = $this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30');

			$this->insertPiece($eFinancialYear, 'A', '2033-05-10');

			$this->assertTrue(DeclarationLib::getByDates('2033-04-01', '2033-06-30')->acceptReset(), $label.' : jamais déposé, le brouillon se réinitialise');

			DeclarationLib::declare($eDeclaration);

			$this->assertFalse(DeclarationLib::getByDates('2033-04-01', '2033-06-30')->acceptReset(), $label.' : déposée, elle ne se réinitialise plus');

			$this->correct($eFinancialYear, '2033-04-01', '2033-06-30');

			$eDeclarationReopened = DeclarationLib::getByDates('2033-04-01', '2033-06-30');

			$this->assertEquals([Declaration::DRAFT, NULL], [$eDeclarationReopened['status'], $eDeclarationReopened['declaredAt']], $label.' : contrôle du décor, le trimestre est rouvert et n\'est plus dit déposé');
			$this->assertFalse($eDeclarationReopened->acceptReset(), $label.' : rouverte, elle garde ses écritures et ne se réinitialise pas');

		});

	}

	/**
	 * Le dépôt dit s'il a validé une pièce, et le message de succès de la page le répète : en comptabilité d'engagement
	 * seulement quand la déclaration prend une écriture encore à valider, jamais au livre des recettes, qui ne numérote rien.
	 */
	public function testDeclareSaysWhetherItValidatedAPiece(): void {

		$this->eachAccountingMode(function(string $accountingMode) {

			$label = $accountingMode;

			$this->reset();

			$eFinancialYear = $this->insertFinancialYear($accountingMode);

			$this->assertFalse(DeclarationLib::declare($this->insertDeclaration($eFinancialYear, '2033-01-01', '2033-03-31')), $label.' : une déclaration sans écriture ne valide rien');

			$this->insertPiece($eFinancialYear, 'A', '2033-05-10');

			$validated = DeclarationLib::declare($this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30'));

			if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
				$this->assertTrue($validated, $label.' : la pièce prise est validée');
			} else {
				$this->assertFalse($validated, $label.' : le livre des recettes ne valide aucune pièce');
			}

		});

	}

	/**
	 * Le dépôt verrouille les exercices ouverts avant la première ligne qu'il lit sous verrou ou écrit, comme la validation
	 * qui numérote (`journal\OperationLib::lockWhere()`) : dans l'ordre contraire, il s'interbloque avec une clôture qui tient
	 * l'exercice et demande ses lignes (mesuré à deux connexions le 27/11/2026, ERROR 1213). Le dépôt d'un envoi accepté
	 * (declareTransmitted()) suit le même ordre. La transaction du test a déjà sa vue, donc la course ne se rejoue pas ici :
	 * l'ordre se lit aux requêtes du geste (`\Database::capture()`).
	 */
	public function testTheFinancialYearsAreLockedBeforeTheEntries(): void {

		$this->eachAccountingMode(function(string $accountingMode) {

			$label = $accountingMode;

			$this->reset();

			$eFinancialYear = $this->insertFinancialYear($accountingMode);

			$this->insertPiece($eFinancialYear, 'A', '2033-05-10');
			$eDeclaration = $this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30');

			$this->assertLockOrder(fn() => DeclarationLib::declare($eDeclaration), $label.' : « J\'ai déclaré sur le site des impôts »');

			$this->insertPiece($eFinancialYear, 'B', '2033-08-15');
			$eDeclarationTransmitted = $this->insertDeclaration($eFinancialYear, '2033-07-01', '2033-09-30');

			// Ce que l'envoi rattache en partant, avant que son acceptation dépose la déclaration
			DeclarationLib::attachOperations($eDeclarationTransmitted);

			$this->assertLockOrder(fn() => DeclarationLib::declareTransmitted($eDeclarationTransmitted, '2033-10-10 10:00:00', $this->user()), $label.' : un envoi accepté');

		});

	}

	/**
	 * Dans la trace du geste, la première lecture verrouillante de l'exercice précède toute écriture et toute lecture
	 * verrouillante des lignes d'écriture, des traces de factures reçues, et l'écriture de la déclaration. Elle porte chaque
	 * exercice ouvert.
	 */
	private function assertLockOrder(\Closure $gesture, string $label): void {

		$tablesLines = [\journal\Operation::model()->getTable(), DeclarationPurchase::model()->getTable()];
		$tableDeclaration = Declaration::model()->getTable();

		$queries = \Database::capture($gesture);

		// La table de la requête, et non celle d'une sous-requête : une lecture porte l'alias `m1`, une écriture la nomme en tête
		$isOn = fn(string $query, string $table) => preg_match('/(FROM (`[^`]+`\.)?`'.preg_quote($table, '/').'` AS `m1`|^(UPDATE|INSERT INTO|INSERT IGNORE INTO|REPLACE INTO|DELETE FROM) (`[^`]+`\.)?`'.preg_quote($table, '/').'`)/', $query) === 1;
		$isLock = fn(string $query) => $this->isLock($query);
		$isWrite = fn(string $query) => preg_match('/^(UPDATE|INSERT|DELETE|REPLACE)\b/i', $query) === 1;

		$lockFinancialYear = $this->findLockOn($queries, \financialYear\FinancialYear::model());

		$firstLine = $this->findQuery($queries, fn(string $query) => (
			(array_filter($tablesLines, fn(string $table) => $isOn($query, $table)) !== [] and ($isLock($query) or $isWrite($query))) or
			($isOn($query, $tableDeclaration) and $isWrite($query))
		));

		$this->assertTrue($firstLine !== NULL, $label.' : contrôle du décor, le geste écrit des lignes ou la déclaration');
		$this->assertTrue($lockFinancialYear !== NULL and $firstLine !== NULL and $lockFinancialYear < $firstLine, $label.' : l\'exercice est verrouillé avant '.($queries[$firstLine ?? -1] ?? 'la première ligne'));

		$lockedQuery = $queries[$lockFinancialYear ?? -1] ?? '';

		foreach(\financialYear\FinancialYearLib::getOpenFinancialYears() as $eFinancialYearOpen) {
			$this->assertTrue(preg_match('/\b'.$eFinancialYearOpen['id'].'\b/', $lockedQuery) === 1, $label.' : l\'exercice ouvert #'.$eFinancialYearOpen['id'].' est dans le premier verrou, '.$lockedQuery);
		}

	}

	/** Une écriture rattachée ne se modifie ni ne se supprime, au livre des recettes aussi, où rien ne la numérote. */
	public function testAnAttachedEntryIsFrozen(): void {

		$this->eachAccountingMode(function(string $accountingMode) {

			$label = $accountingMode;

			$this->reset();

			$eFinancialYear = $this->insertFinancialYear($accountingMode);
			$eDeclaration = $this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30');

			$this->insertPiece($eFinancialYear, 'A', '2033-05-10');
			$this->insertPiece($eFinancialYear, 'B', '2033-08-15');

			DeclarationLib::declare($eDeclaration);

			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$eOperationAttached = $this->operation('A');
			$eOperationFree = $this->operation('B');

			$this->assertEquals([FALSE, FALSE], [$eOperationAttached->acceptUpdate(), $eOperationAttached->acceptDelete()], $label.' : la pièce déposée est figée');
			$this->assertEquals([TRUE, TRUE], [$eOperationFree->acceptUpdate(), $eOperationFree->acceptDelete()], $label.' : la pièce d\'après reste libre');

		});

	}

	/**
	 * La raison qui fige une écriture et la déclaration qui la fige, relues par chaque chargeur des écrans qui
	 * les montrent : l'écriture (OperationLib::getByHash()), le livre-journal (getAllForJournal()) et, au livre
	 * des recettes, ses onglets (CashReceiptsBookLib, withActions). En comptabilité, le dépôt valide ce qu'il
	 * rattache, et la validation passe devant le rattachement. Une déclaration rouverte garde ses écritures.
	 */
	public function testAnAttachedEntrySaysWhichDeclarationFrozeIt(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->reset();

			// Réenregistrer une déclaration n'est permis qu'une fois sa période finie (Declaration::acceptUpdate())
			$this->setClock('2033-07-20 10:00:00');

			$eFinancialYear = $this->insertFinancialYear($accountingMode);
			$eDeclaration = $this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30');

			$this->insertPiece($eFinancialYear, 'A', '2033-05-10');
			$this->insertPiece($eFinancialYear, 'B', '2033-08-15');

			DeclarationLib::declare($eDeclaration);

			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$declaration = DeclarationLib::getByDates('2033-04-01', '2033-06-30')['id'];
			$attached = match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => ['validated', TRUE, $declaration],
				\financialYear\FinancialYear::CASH_RECEIPTS => ['vatDeclaration', TRUE, $declaration],
			};
			$free = [NULL, FALSE, NULL];

			foreach(['écriture' => $this->readByHash(...), 'livre-journal' => $this->readByJournal(...)] as $screen => $read) {
				$this->assertEquals($attached, $this->lock($read($eFinancialYear, 'A')), $label.' : '.$screen.', la pièce déposée dit ce qui la fige');
				$this->assertEquals($free, $this->lock($read($eFinancialYear, 'B')), $label.' : '.$screen.', la pièce d\'après reste libre');
			}

			if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
				$this->assertEquals($attached, $this->lock($this->readByBook($eFinancialYear, 'A')), $label.' : onglet Recettes, la pièce déposée dit ce qui la fige');
				$this->assertEquals($free, $this->lock($this->readByBook($eFinancialYear, 'B')), $label.' : onglet Recettes, la pièce d\'après reste libre');
			}

			$this->correct($eFinancialYear, '2033-04-01', '2033-06-30');

			$this->assertEquals(Declaration::DRAFT, DeclarationLib::getByDates('2033-04-01', '2033-06-30')['status'], $label.' : contrôle du décor, le trimestre 2 est rouvert');
			$this->assertEquals($attached, $this->lock($this->readByHash($eFinancialYear, 'A')), $label.' : rouverte, la déclaration garde la pièce');

		});

	}

	/**
	 * Un envoi par EDI rattache dès qu'il part ce que son message compte, et le compte rendu accepté dépose cet ensemble
	 * sans relire la période : C, saisi entre l'envoi et le compte rendu, n'a pas été compté et part au trimestre 3
	 * comme après un dépôt à la main (R-101).
	 */
	public function testATransmittedDeclarationDepositsWhatItsSendingTook(): void {

		$this->eachAccountingMode(function(string $accountingMode) {

			$label = $accountingMode;

			$this->reset();

			$eFinancialYear = $this->insertFinancialYear($accountingMode);
			$eDeclaration = $this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30');

			$this->insertPiece($eFinancialYear, 'A', '2033-05-10');

			DeclarationLib::attachOperations($eDeclaration);

			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$this->assertEquals(['A' => $eDeclaration['id']], $this->attachments(), $label.' : l\'envoi rattache ce que le message compte');
			$this->assertEquals(['A' => NULL], $this->numbers(), $label.' : sans le numéroter');
			$this->assertFalse($this->operation('A')->acceptUpdate(), $label.' : et le fige jusqu\'au compte rendu');
			$this->assertEquals(['A'], $this->read('2033-04-01', '2033-06-30'), $label.' : la déclaration encore à déposer le lit toujours');

			$this->insertPiece($eFinancialYear, 'C', '2033-05-20');

			DeclarationLib::declareTransmitted($eDeclaration, '2033-07-02 08:15:00', $this->user());

			$this->assertEquals(['A' => $eDeclaration['id'], 'C' => NULL], $this->attachments(), $label.' : le compte rendu dépose ce que l\'envoi a pris, sans relire la période');
			$this->assertEquals(['C'], $this->read('2033-07-01', '2033-09-30'), $label.' : C part au trimestre suivant');
			$this->assertEquals('2033-07-02 08:15:00', Declaration::model()->whereId($eDeclaration)->getValue('declaredAt'), $label.' : à la date du dépôt qui fait foi');

		});

	}

	/**
	 * Un envoi rejeté libère ce qu'il avait rattaché : les pièces redeviennent modifiables, et la déclaration les relit
	 * comme avant l'envoi (R-101).
	 */
	public function testARejectedSendingReleasesItsEntries(): void {

		$this->eachAccountingMode(function(string $accountingMode) {

			$label = $accountingMode;

			$this->reset();

			$eFinancialYear = $this->insertFinancialYear($accountingMode);
			$eDeclaration = $this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30');

			$this->insertPiece($eFinancialYear, 'A', '2033-05-10');

			\journal\OperationLib::detachFromVatDeclaration($eDeclaration, DeclarationLib::attachOperations($eDeclaration));

			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$this->assertEquals(['A' => NULL], $this->attachments(), $label.' : la pièce n\'est plus rattachée');
			$this->assertTrue($this->operation('A')->acceptUpdate(), $label.' : elle se modifie de nouveau');
			$this->assertEquals(['A'], $this->read('2033-04-01', '2033-06-30'), $label.' : la déclaration la relit');

		});

	}

	/**
	 * Une déclaration envoyée et acceptée, rouverte pour un remplacement, et le remplacement rejeté (CL-71) : le rejet ne
	 * libère que ce que le remplacement a pris, et le dépôt accepté garde ses écritures, sans quoi la période suivante
	 * les compterait une seconde fois (R-101).
	 */
	public function testARejectedSendingOfAReopenedDeclarationKeepsItsDeposit(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->reset();

			// Réenregistrer une déclaration n'est permis qu'une fois sa période finie (Declaration::acceptUpdate())
			$this->setClock('2033-07-20 10:00:00');

			$eFinancialYear = $this->insertFinancialYear($accountingMode);
			$eDeclaration = $this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30');
			$this->insertDeclaration($eFinancialYear, '2033-07-01', '2033-09-30');

			$this->insertPiece($eFinancialYear, 'A', '2033-05-10');

			// Le chemin d'un envoi accepté : il rattache au départ, la relève du compte rendu dépose
			DeclarationLib::attachOperations($eDeclaration);
			DeclarationLib::declareTransmitted($eDeclaration, '2033-07-15 10:00:00', new \user\User());

			$this->insertPiece($eFinancialYear, 'C', '2033-04-05');

			$this->correct($eFinancialYear, '2033-04-01', '2033-06-30');

			$eDeclarationReopened = DeclarationLib::getByDates('2033-04-01', '2033-06-30');

			\journal\OperationLib::detachFromVatDeclaration($eDeclarationReopened, DeclarationLib::attachOperations($eDeclarationReopened));

			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$this->assertEquals([
				'A' => $eDeclaration['id'],
				'C' => NULL,
			], $this->attachments(), $label.' : A reste au dépôt, C que l\'envoi avait prise est libérée');

			$this->assertTrue($this->operation('C')->acceptUpdate(), $label.' : C se modifie de nouveau');
			$this->assertEquals([], $this->read('2033-07-01', '2033-09-30'), $label.' : le trimestre 3 ne relit pas A');

		});

	}

	/**
	 * La remise à zéro partie d'une page affichée quand la déclaration était un brouillon, et arrivée après son dépôt : la
	 * relecture sous verrou la refuse, et la déclaration déposée reste en place.
	 */
	public function testResetFromAStalePageIsRefused(): void {

		$this->eachAccountingMode(function(string $accountingMode) {

			$label = $accountingMode;

			$this->reset();
			$this->setClock('2033-07-20 10:00:00');

			$eFinancialYear = $this->insertFinancialYear($accountingMode);

			$eDeclaration = $this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30');
			$this->insertSale($eFinancialYear, '2033-05-10');

			$eDeclarationPage = Declaration::model()->select(Declaration::getSelection())->whereId($eDeclaration['id'])->get();
			$this->assertTrue($eDeclarationPage->acceptReset(), $label.' : la page affiche un brouillon qui se remet à zéro');

			DeclarationLib::declare($eDeclaration);

			$fw = new \FailWatch();

			DeclarationLib::reset($eDeclarationPage);

			$this->assertTrue($fw->ko(), $label.' : la remise à zéro arrivée après le dépôt est refusée');
			$this->assertTrue(DeclarationLib::getById($eDeclaration['id'])->isDeclared(), $label.' : la déclaration déposée reste en place');

		});

	}

	/**
	 * La liquidation se date du jour de sa comptabilisation, après la période : rattachée à la déclaration
	 * qu'elle solde, elle n'entre pas dans le calcul de la suivante.
	 */
	public function testTheLiquidationBelongsToItsDeclaration(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->reset();
			$this->setClock('2033-07-20 10:00:00');

			$eFinancialYear = $this->insertFinancialYear($accountingMode);

			$eDeclarationSecond = $this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30');
			$this->insertDeclaration($eFinancialYear, '2033-07-01', '2033-09-30');

			$this->insertSale($eFinancialYear, '2033-05-10');

			$search = VatLib::getSearchForPeriod('2033-04-01', '2033-06-30');
			$eDeclarationSecond['data'] = VatLib::getVatDataDeclaration($this->eStructure, $eFinancialYear, $search, precision: 2, eDeclaration: $eDeclarationSecond);

			// Hors Lib : les cases que le dépôt aurait enregistrées sont celles que le calcul vient de rendre, et `saveCerfa()`
			// les recalculerait depuis un formulaire posté.
			Declaration::model()->select(['data'])->update($eDeclarationSecond);

			DeclarationLib::declare($eDeclarationSecond);

			$eDeclarationSecond = Declaration::model()->select(Declaration::getSelection())->whereId($eDeclarationSecond['id'])->get();

			// Le livre des recettes ne passe pas de liquidation (`Declaration::acceptAccount()`), que la comptabilisation relit sous verrou
			if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
				VatLib::createOperations($this->eStructure, $eDeclarationSecond, $eFinancialYear);
			} else {
				$this->assertFalse($eDeclarationSecond->acceptAccount(), $label.' : le livre des recettes ne comptabilise pas la déclaration');
			}

			$cOperationLiquidation = \journal\Operation::model()
				->select(['id', 'hash', 'vatDeclaration'])
				->whereFinancialYear($eFinancialYear)
				->whereDate('2033-07-20')
				->getCollection();

			if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
				$this->assertTrue($cOperationLiquidation->notEmpty(), $label.' : la liquidation est écrite au jour de sa comptabilisation');
			}

			foreach($cOperationLiquidation as $eOperation) {
				$this->assertEquals($eDeclarationSecond['id'], ($eOperation['vatDeclaration']->empty() ? NULL : $eOperation['vatDeclaration']['id']), $label.' : la ligne de liquidation '.$eOperation['id'].' est rattachée à la déclaration qu\'elle solde');
			}

			// Aucun numéro ne la fige : le rattachement est sa raison
			foreach(array_unique($cOperationLiquidation->getColumn('hash')) as $hash) {
				foreach(\journal\OperationLib::getByHash($hash) as $eOperation) {
					$this->assertEquals(['vatDeclaration', TRUE, DeclarationLib::getByDates('2033-04-01', '2033-06-30')['id']], $this->lock($eOperation), $label.' : la ligne de liquidation '.$eOperation['id'].' se dit rattachée, sans numéro');
				}
			}

			$this->assertEquals([], $this->read('2033-07-01', '2033-09-30'), $label.' : le trimestre 3 ne prend ni la vente déposée ni sa liquidation');
			$this->assertEquals(0, \journal\OperationLib::applySearch(VatLib::getSearchForPeriod('2033-07-01', '2033-09-30'))->whereDate('2033-07-20')->count(), $label.' : la liquidation n\'est lue par aucune déclaration suivante');

		});

	}

	/**
	 * Les écritures proposées nomment leurs comptes par le plan de l'exercice de la déclaration, pas par celui d'un autre
	 * exercice qui porte les mêmes numéros.
	 *
	 * Le livre des recettes ne passe pas de liquidation, et l'assujettissement ne change pas le plan : une seule tenue.
	 */
	public function testTheLiquidationNamesItsAccountsByThePlanOfItsYear(): void {

		$this->reset();
		$this->setClock('2033-07-20 10:00:00');

		$eFinancialYear = $this->insertFinancialYear(\financialYear\FinancialYear::ACCOUNTING);
		$this->insertFinancialYear(\financialYear\FinancialYear::ACCOUNTING, 2034);

		// Hors Lib : le cas veut un nom propre à un exercice, que l'écran du plan permet de donner compte par compte
		\account\Account::model()->whereClass('LIKE', '445%')->update(['description' => 'Nom d\'un autre exercice']);
		\account\Account::model()->whereFinancialYear($eFinancialYear)->whereClass('LIKE', '445%')->update(['description' => 'Nom de l\'exercice déclaré']);

		$eDeclaration = $this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30');
		$this->insertSale($eFinancialYear, '2033-05-10');

		$eDeclaration['data'] = VatLib::getVatDataDeclaration($this->eStructure, $eFinancialYear, VatLib::getSearchForPeriod('2033-04-01', '2033-06-30'), precision: 2, eDeclaration: $eDeclaration);

		// Hors Lib : les cases que le dépôt aurait enregistrées sont celles que le calcul vient de rendre
		Declaration::model()->select(['data'])->update($eDeclaration);

		$eDeclaration = Declaration::model()->select(Declaration::getSelection())->whereId($eDeclaration['id'])->get();

		$descriptions = [];

		foreach(VatLib::generateOperationsFromDeclaration($this->eStructure, $eDeclaration)['cOperation'] as $eOperation) {
			if(str_starts_with($eOperation['account']['class'], '445')) {
				$descriptions[] = $eOperation['account']['description'];
			}
		}

		$this->assertTrue(count($descriptions) >= 2, 'contrôle du décor : la liquidation passe par la TVA collectée et la TVA à payer');
		$this->assertEquals(['Nom de l\'exercice déclaré'], array_values(array_unique($descriptions)), 'chaque compte porte le nom de l\'exercice déclaré');

	}

	/**
	 * Un achat de mai saisi après le dépôt du trimestre 2 : sa TVA déductible sort de la ligne des autres biens et
	 * services du trimestre 3 et s'inscrit à part, à la ligne des omissions de déduction (article 208 de l'annexe II au CGI ;
	 * notice 3310-CA3-SD 2026, ligne 21). Déposée après le 31 décembre de la deuxième année qui suit celle de
	 * l'omission, la déduction est perdue : ni l'une ni l'autre ligne ne la porte.
	 *
	 * Le calcul ne lit pas la tenue : la même pièce rend les mêmes cases dans les quatre régimes.
	 */
	public function testACaughtUpDeductionIsWrittenApart(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			foreach([
				'2033-11-15 10:00:00' => ['0702' => 0.0, '0059' => 20.0],
				'2036-01-15 10:00:00' => ['0702' => 0.0, '0059' => 0.0],
			] as $clock => $expected) {

				$this->reset();
				$this->setClock($clock);

				$eFinancialYear = $this->insertFinancialYear($accountingMode);

				$eDeclarationSecond = $this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30');
				$eDeclarationThird = $this->insertDeclaration($eFinancialYear, '2033-07-01', '2033-09-30');

				DeclarationLib::declare($eDeclarationSecond);

				$this->insertPurchase($eFinancialYear, '2033-05-20');

				$cerfa = VatLib::getVatDataDeclaration($this->eStructure, $eFinancialYear, VatLib::getSearchForPeriod('2033-07-01', '2033-09-30'), precision: 2, eDeclaration: $eDeclarationThird);

				$this->assertEquals($expected, ['0702' => $cerfa['0702'], '0059' => $cerfa['0059']], $label.', calcul au '.mb_substr($clock, 0, 10).' : la TVA de l\'achat de mai');

				// Article 208 de l'annexe II au CGI : une omission de 2033 se déduit jusqu'au 31/12/2035
				$caughtUp = VatLib::getCaughtUp($this->eStructure, VatLib::getSearchForPeriod('2033-07-01', '2033-09-30'), Ca3_2025Lib::class);
				$row = ['from' => '2033-04-01', 'to' => '2033-06-30', 'vatRate' => 20.0, 'base' => 100.0, 'tax' => 20.0, 'field' => '0059'];

				$this->assertEquals(
					($expected['0059'] > 0) ? ['deductible' => [$row], 'lost' => []] : ['deductible' => [], 'lost' => [$row + ['deadline' => '2035-12-31']]],
					['deductible' => $caughtUp['deductible'], 'lost' => $caughtUp['lost']],
					$label.', calcul au '.mb_substr($clock, 0, 10).' : le bloc range l\'achat de mai'
				);

			}

		});

	}

	/**
	 * La liquidation du 3e trimestre solde la TVA de l'achat de mai, déduite en omission : ce qui est déduit solde
	 * le 4456 qui le porte, quelle que soit la ligne qui le déclare (article 1214-44 du règlement ANC n° 2014-03),
	 * et l'écriture reste équilibrée sans ajustement 658/758.
	 */
	public function testACaughtUpDeductionIsSettledByTheLiquidation(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			// Une structure non assujettie n'a pas de déclaration à liquider (vat.p.php) : seule la tenue se parcourt
			if($hasVat === FALSE) {
				return;
			}

			$label = $accountingMode;

			$this->reset();
			$this->setClock('2033-11-15 10:00:00');

			$eFinancialYear = $this->insertFinancialYear($accountingMode);

			$eDeclarationSecond = $this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30');
			$eDeclarationThird = $this->insertDeclaration($eFinancialYear, '2033-07-01', '2033-09-30');

			DeclarationLib::declare($eDeclarationSecond);

			$this->insertPurchase($eFinancialYear, '2033-05-20');

			$eDeclarationThird['data'] = VatLib::getVatDataDeclaration($this->eStructure, $eFinancialYear, VatLib::getSearchForPeriod('2033-07-01', '2033-09-30'), precision: 2, eDeclaration: $eDeclarationThird);

			$this->assertEquals(20.0, $eDeclarationThird['data']['0059'], $label.' : la TVA de l\'achat de mai en omission');

			$cOperation = VatLib::generateOperationsFromDeclaration($this->eStructure, $eDeclarationThird)['cOperation'];

			$signed = [];

			foreach($cOperation as $eOperation) {
				$signed[$eOperation['accountNumber']] ??= 0.0;
				$signed[$eOperation['accountNumber']] += ($eOperation['type'] === \journal\Operation::DEBIT ? 1 : -1) * $eOperation['amount'];
			}

			$this->assertEquals(-20.0, round($signed[self::ACCOUNT_VAT_DEDUCTIBLE] ?? 0, 2), $label.' : le 44566 crédité de l\'omission');
			$this->assertEquals(0.0, round($signed[\account\AccountSetting::CHARGES_OTHER_CLASS] ?? 0, 2), $label.' : aucun 658');
			$this->assertEquals(0.0, round($signed[\account\AccountSetting::PRODUCT_OTHER_CLASS] ?? 0, 2), $label.' : aucun 758');
			$this->assertEquals(0.0, VatLib::getOperationsBalance($cOperation), $label.' : liquidation équilibrée');

		});

	}

	/**
	 * Une vente de mai saisie après le dépôt du 2e trimestre est comptée par le 3e, à sa case de TVA, et le bloc
	 * la range sous sa période d'origine (BOI-TVA-DECLA-20-20-20-10, § 240).
	 */
	public function testACaughtUpSaleIsCountedUnderItsOrigin(): void {

		$this->eachAccountingMode(function(string $accountingMode) {

			$label = $accountingMode;

			$this->reset();
			$this->setClock('2033-10-15 10:00:00');

			$eFinancialYear = $this->insertFinancialYear($accountingMode);

			DeclarationLib::declare($this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30'));

			$this->insertSale($eFinancialYear, '2033-05-10');

			$caughtUp = VatLib::getCaughtUp($this->eStructure, VatLib::getSearchForPeriod('2033-07-01', '2033-09-30'), Ca3_2025Lib::class);

			$this->assertEquals([
				'collected' => [['from' => '2033-04-01', 'to' => '2033-06-30', 'vatRate' => 20.0, 'base' => 100.0, 'tax' => 20.0, 'field' => '0207']],
				'deductible' => [],
				'lost' => [],
				'rectification' => [],
				'rectified' => [],
			], $caughtUp, $label.' : la vente de mai');

		});

	}

	/**
	 * § 245 : au-delà de 4 000 € de droits rectifiés sur un exercice antérieur, les ventes omises se déclarent par
	 * une rectificative et non sur la déclaration en cours. Le seuil est franchi par 5 000 € de TVA et ne l'est
	 * pas par 4 000 €, qui ne le dépassent pas. Les ventes dites déclarées ainsi entrent dans la déclaration au
	 * dépôt sans y être comptées.
	 */
	public function testSalesOfAPreviousYearAboveTheThresholdAreLeftToARectification(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			foreach([[25000.0, TRUE], [20000.0, FALSE]] as [$amount, $isRectification]) {

				$this->reset();
				$this->setClock('2033-04-15 10:00:00');

				$eFinancialYearPrevious = $this->insertFinancialYear($accountingMode, 2032);
				$eFinancialYear = $this->insertFinancialYear($accountingMode);

				DeclarationLib::declare($this->insertDeclaration($eFinancialYearPrevious, '2032-10-01', '2032-12-31'));
				$eDeclaration = $this->insertDeclaration($eFinancialYear, '2033-01-01', '2033-03-31');

				$this->insertSale($eFinancialYearPrevious, '2032-11-10', $amount);

				$caseLabel = $label.', '.($amount * 0.2).' € de TVA';
				$row = ['from' => '2032-10-01', 'to' => '2032-12-31', 'vatRate' => 20.0, 'base' => $amount, 'tax' => round($amount * 0.2, 2)];

				$caughtUp = VatLib::getCaughtUp($this->eStructure, VatLib::getSearchForPeriod('2033-01-01', '2033-03-31'), Ca3_2025Lib::class);
				$cerfa = VatLib::getVatDataDeclaration($this->eStructure, $eFinancialYear, VatLib::getSearchForPeriod('2033-01-01', '2033-03-31'), precision: 2, eDeclaration: $eDeclaration);

				if($isRectification === FALSE) {
					$this->assertEquals([$row + ['field' => '0207']], $caughtUp['collected'], $caseLabel.' : la vente est comptée');
					$this->assertEquals([], $caughtUp['rectification'], $caseLabel.' : aucune rectificative');
					$this->assertEquals($row['tax'], $cerfa['0207'], $caseLabel.' : la case de 20 % porte la TVA');
					continue;
				}

				$this->assertEquals([], $caughtUp['collected'], $caseLabel.' : la vente n\'est pas comptée');
				$this->assertEquals(['2032-10-01', 'threshold', $eFinancialYearPrevious['id']], [$caughtUp['rectification'][0]['from'], $caughtUp['rectification'][0]['reason'], $caughtUp['rectification'][0]['eFinancialYear']['id']], $caseLabel.' : la vente attend une rectificative de son exercice');
				$this->assertEquals(0.0, $cerfa['0207'], $caseLabel.' : la case de 20 % reste vide');

				$this->setClock('2033-04-20 10:00:00');

				VatLib::markRectified('2033-01-01', '2033-03-31');

				$caughtUp = VatLib::getCaughtUp($this->eStructure, VatLib::getSearchForPeriod('2033-01-01', '2033-03-31'), Ca3_2025Lib::class);

				$this->assertEquals([], $caughtUp['rectification'], $caseLabel.' : plus rien n\'attend de rectificative');
				$this->assertEquals([$row + ['rectifiedAt' => '2033-04-20']], $caughtUp['rectified'], $caseLabel.' : la vente est déclarée par une rectificative');

				DeclarationLib::declare($eDeclaration);

				$this->assertEquals(['Vente' => $eDeclaration['id']], $this->attachments(), $caseLabel.' : le dépôt prend la vente');

				$cerfa = VatLib::getVatDataDeclaration($this->eStructure, $eFinancialYear, VatLib::getSearchForPeriod('2033-01-01', '2033-03-31'), precision: 2, eDeclaration: $eDeclaration);

				$this->assertEquals(0.0, $cerfa['0207'], $caseLabel.' : sans la compter');

			}

		});

	}

	/**
	 * § 240 : après un remboursement de crédit obtenu, les ventes omises d'avant sa période se déclarent par une
	 * rectificative. Le remboursement se lit au crédit du 44583 après la période, ou dans la réponse de
	 * l'utilisateur ; sans l'un ni l'autre, la question se pose et la demande compte comme obtenue.
	 */
	public function testARefundObtainedLeavesEarlierSalesToARectification(): void {

		$this->eachAccountingMode(function(string $accountingMode) {

			$label = $accountingMode;

			// Le remboursement se demande par le formulaire d'Ouvretaferme (refundAt) ou par le site des impôts : le § 240
			// tient au remboursement obtenu, pas au chemin de la demande
			foreach(['par le formulaire' => '2033-07-20 10:00:00', 'par le site des impôts' => NULL] as $request => $refundAt) {

				foreach([
					'sans réponse ni écriture' => [NULL, FALSE, TRUE, TRUE],
					'pas encore reçu' => [FALSE, FALSE, FALSE, FALSE],
					'reçu' => [TRUE, FALSE, FALSE, TRUE],
					'crédité au 44583' => [NULL, TRUE, FALSE, TRUE],
				] as $case => [$refundReceived, $hasRefundOperation, $isAsked, $isRectification]) {

					$this->reset();
					$this->setClock('2033-10-15 10:00:00');

					$eFinancialYear = $this->insertFinancialYear($accountingMode);

					DeclarationLib::declare($this->insertDeclaration($eFinancialYear, '2033-01-01', '2033-03-31'));

					$eDeclarationRefund = $this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30', [
						'refundAt' => $refundAt,
						'refundReceived' => $refundReceived,
					]);

					DeclarationLib::declare($eDeclarationRefund);

					$this->insertSale($eFinancialYear, '2033-02-10');

					if($hasRefundOperation) {
						$this->insertRefund($eFinancialYear, '2033-08-05');
					}

					$caseLabel = $label.', '.$request.', '.$case;

					$eDeclarationAsked = VatLib::getRefundUnanswered('2033-07-01', '2033-09-30');

					$this->assertEquals($isAsked ? $eDeclarationRefund['id'] : NULL, $eDeclarationAsked->empty() ? NULL : $eDeclarationAsked['id'], $caseLabel.' : la question');

					$caughtUp = VatLib::getCaughtUp($this->eStructure, VatLib::getSearchForPeriod('2033-07-01', '2033-09-30'), Ca3_2025Lib::class);

					$this->assertEquals(
						$isRectification ? [0, ['refund']] : [1, []],
						[count($caughtUp['collected']), array_column($caughtUp['rectification'], 'reason')],
						$caseLabel.' : la vente de février'
					);

				}

			}

		});

	}

	/**
	 * Un remboursement demandé sur la déclaration seule, sans le formulaire de demande, se dit arrivé comme l'autre : la
	 * frise l'attend dès que la déclaration en demande un (VatUi::getStepPayment()).
	 */
	public function testARefundRequestedOnTheDeclarationAloneIsMarkedReceived(): void {

		$this->eachAccountingMode(function(string $accountingMode) {

			$label = $accountingMode;

			foreach([
				'demandé sur la déclaration seule' => [2224, NULL, TRUE],
				'demandé par le formulaire' => [2224, '2033-07-20 10:00:00', TRUE],
				'sans remboursement demandé' => [0, NULL, FALSE],
			] as $case => [$refundRequested, $refundAt, $isAccepted]) {

				$this->reset();
				$this->setClock('2033-07-20 10:00:00');

				$eFinancialYear = $this->insertFinancialYear($accountingMode);

				$refundRequestedField = new Declaration(['cerfa' => Declaration::CA3, 'cerfaYear' => 2033, 'from' => '2033-04-01', 'to' => '2033-06-30'])->getCerfaClass()::REFUND_REQUESTED_FIELD;
				$eDeclaration = $this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30', [
					'data' => ['0010' => 0, $refundRequestedField => $refundRequested],
					'refundAt' => $refundAt,
				]);

				$caseLabel = $label.', '.$case;

				$this->assertFalse(DeclarationLib::getByDates('2033-04-01', '2033-06-30')->acceptUpdateRefundReceived(), $caseLabel.' : un brouillon ne se dit pas remboursé');

				DeclarationLib::declare($eDeclaration);

				$this->assertEquals($isAccepted, DeclarationLib::getByDates('2033-04-01', '2033-06-30')->acceptUpdateRefundReceived(), $caseLabel.' : déposée, elle se dit remboursée');

			}

		});

	}

	/**
	 * Au livre des recettes, une déclaration déposée se fige et se corrige en la rouvrant (lot 6, tranché le
	 * 21/10/2026). La réouverture garde ses écritures et laisse sa trace dans l'historique. La demande de remboursement ne
	 * se ferme pas au dépôt, au livre comme en comptabilité. En comptabilité, rien ne change : la déclaration déposée
	 * reste modifiable, ne se rouvre pas par ce geste, et ne se paie qu'une fois comptabilisée.
	 */
	public function testACashReceiptsDeclarationFreezesOnceDeclared(): void {

		$this->eachAccountingMode(function(string $accountingMode) {

			$label = $accountingMode;
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			$this->reset();
			$this->setClock('2033-07-20 10:00:00');

			$eFinancialYear = $this->insertFinancialYear($accountingMode);

			$refundMaximumField = new Declaration(['cerfa' => Declaration::CA3, 'cerfaYear' => 2033, 'from' => '2033-04-01', 'to' => '2033-06-30'])->getCerfaClass()::REFUND_MAXIMUM_FIELD;
			$eDeclaration = $this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30', ['data' => ['0010' => 0, $refundMaximumField => 500]]);

			$this->insertPiece($eFinancialYear, 'A', '2033-05-10');

			$this->assertTrue(DeclarationLib::getByDates('2033-04-01', '2033-06-30')->acceptUpdate(), $label.' : avant le dépôt, la déclaration se modifie');

			DeclarationLib::declare($eDeclaration);

			$eDeclarationDeclared = DeclarationLib::getByDates('2033-04-01', '2033-06-30');

			$this->assertEquals($isCashReceipts === FALSE, $eDeclarationDeclared->acceptUpdate(), $label.' : déposée, elle se fige au livre des recettes et reste modifiable en comptabilité');
			$this->assertTrue($eDeclarationDeclared->acceptRefund(), $label.' : le dépôt ne ferme pas la demande de remboursement');
			$this->assertEquals($isCashReceipts, $eDeclarationDeclared->acceptReopen(), $label.' : seul le livre des recettes la corrige en la rouvrant');
			$this->assertEquals($isCashReceipts, $eDeclarationDeclared->acceptPay(), $label.' : au livre, elle se paie dès le dépôt, en comptabilité après sa comptabilisation');
			$this->assertEquals([DeclarationHistory::DECLARE], $this->history($eDeclaration), $label.' : le dépôt entre dans l\'historique');

			$fw = new \FailWatch();

			DeclarationLib::reopen($eDeclarationDeclared);

			$eDeclarationReopened = DeclarationLib::getByDates('2033-04-01', '2033-06-30');

			if($isCashReceipts) {

				$this->assertTrue($fw->ok(), $label.' : la réouverture est acceptée');
				$this->assertEquals([Declaration::DRAFT, NULL], [$eDeclarationReopened['status'], $eDeclarationReopened['declaredAt']], $label.' : rouverte, elle n\'est plus dite déposée');
				$this->assertTrue($eDeclarationReopened->acceptUpdate(), $label.' : rouverte, elle se modifie');
				$this->assertFalse($eDeclarationReopened->acceptReset(), $label.' : rouverte, elle garde ses écritures et ne se réinitialise pas');
				$this->assertEquals(['A' => $eDeclaration['id']], $this->attachments(), $label.' : la pièce prise reste à la déclaration');
				$this->assertEquals([DeclarationHistory::REOPEN, DeclarationHistory::DECLARE], $this->history($eDeclaration), $label.' : la réouverture entre dans l\'historique, au-dessus du dépôt');
				$this->assertEquals($this->user()['id'], DeclarationHistoryLib::getByDeclaration($eDeclaration)->first()['doneBy']['id'], $label.' : avec son auteur');

			} else {

				$this->assertTrue($fw->has('Declaration::status.locked'), $label.' : la réouverture est refusée');
				$this->assertEquals(Declaration::DECLARED, $eDeclarationReopened['status'], $label.' : la déclaration reste déposée');
				$this->assertEquals([DeclarationHistory::DECLARE], $this->history($eDeclaration), $label.' : et l\'historique n\'a pas bougé');

			}

		});

	}

	/**
	 * Au livre des recettes, un paiement indiqué avant une correction survit à la réouverture : la rectificative déposée,
	 * la déclaration redevient payée à la date de ce paiement. En comptabilité, le paiement suit la comptabilisation, et
	 * la déclaration ne se rouvre pas par ce geste (cas précédent) : le parcours n'y a rien à éprouver.
	 */
	public function testAPaymentIndicatedBeforeACorrectionSurvivesIt(): void {

		$this->eachAccountingMode(function(string $accountingMode) {

			if($accountingMode !== \financialYear\FinancialYear::CASH_RECEIPTS) {
				return;
			}

			$label = $accountingMode;

			$this->reset();
			$this->setClock('2033-07-20 10:00:00');

			$eFinancialYear = $this->insertFinancialYear($accountingMode);
			$eDeclaration = $this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30');

			DeclarationLib::declare($eDeclaration);

			$eDeclarationPaid = DeclarationLib::getByDates('2033-04-01', '2033-06-30');
			$eDeclarationPaid['status'] = Declaration::PAID;
			DeclarationLib::update($eDeclarationPaid, ['status']);

			$paidAt = DeclarationLib::getByDates('2033-04-01', '2033-06-30')['paidAt'];

			DeclarationLib::reopen(DeclarationLib::getByDates('2033-04-01', '2033-06-30'));

			$eDeclarationReopened = DeclarationLib::getByDates('2033-04-01', '2033-06-30');

			$this->assertEquals(Declaration::DRAFT, $eDeclarationReopened['status'], $label.' : contrôle du décor, la déclaration est rouverte');
			$this->assertTrue($eDeclarationReopened->isPaid(), $label.' : rouverte, elle reste payée');
			$this->assertFalse($eDeclarationReopened->acceptPay(), $label.' : et ne se paie pas une seconde fois');

			DeclarationLib::declare($eDeclarationReopened);

			$eDeclarationDeclared = DeclarationLib::getByDates('2033-04-01', '2033-06-30');

			$this->assertEquals([Declaration::PAID, $paidAt], [$eDeclarationDeclared['status'], $eDeclarationDeclared['paidAt']], $label.' : la rectificative déposée, elle redevient payée à la date du paiement');
			$this->assertEquals([DeclarationHistory::DECLARE, DeclarationHistory::REOPEN, DeclarationHistory::PAY, DeclarationHistory::DECLARE], $this->history($eDeclaration), $label.' : l\'historique garde chaque geste, du plus récent au plus ancien');

		});

	}

	/**
	 * Le paiement relit la déclaration sous verrou : un second envoi ne paie pas deux fois, et un envoi arrivé après une
	 * réouverture, au livre des recettes, ne remet pas à payé une déclaration redevenue brouillon.
	 */
	public function testAPaymentFromAStalePageIsRefused(): void {

		$this->eachAccountingMode(function(string $accountingMode) {

			$label = $accountingMode;
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			$this->reset();
			$this->setClock('2033-07-20 10:00:00');

			$eFinancialYear = $this->insertFinancialYear($accountingMode);
			$eDeclaration = $this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30');

			DeclarationLib::declare($eDeclaration);

			if($isCashReceipts) {

				$eDeclarationPage = DeclarationLib::getByDates('2033-04-01', '2033-06-30');
				$this->assertTrue($eDeclarationPage->acceptPay(), $label.' : contrôle du décor, la page propose de la payer');

				DeclarationLib::reopen(DeclarationLib::getByDates('2033-04-01', '2033-06-30'));

				$fw = new \FailWatch();
				DeclarationLib::pay($eDeclarationPage);

				$eDeclarationReopened = DeclarationLib::getByDates('2033-04-01', '2033-06-30');

				$this->assertTrue($fw->has('Declaration::status.changed'), $label.' : le paiement arrivé après la réouverture est refusé');
				$this->assertEquals([Declaration::DRAFT, NULL], [$eDeclarationReopened['status'], $eDeclarationReopened['paidAt']], $label.' : la déclaration reste en brouillon, sans paiement');
				$this->assertEquals([DeclarationHistory::REOPEN, DeclarationHistory::DECLARE], $this->history($eDeclaration), $label.' : et l\'historique n\'en porte aucun');

				DeclarationLib::declare($eDeclarationReopened);

			} else {
				DeclarationLib::account(DeclarationLib::getByDates('2033-04-01', '2033-06-30'));
			}

			$history = $this->history($eDeclaration);

			$eDeclarationFirst = DeclarationLib::getByDates('2033-04-01', '2033-06-30');
			$eDeclarationSecond = DeclarationLib::getByDates('2033-04-01', '2033-06-30');
			$this->assertTrue($eDeclarationSecond->acceptPay(), $label.' : contrôle du décor, les deux pages proposent de la payer');

			$fw = new \FailWatch();
			DeclarationLib::pay($eDeclarationFirst);

			$eDeclarationPaid = DeclarationLib::getByDates('2033-04-01', '2033-06-30');

			$this->assertTrue($fw->ok(), $label.' : le premier paiement est accepté');
			$this->assertEquals(Declaration::PAID, $eDeclarationPaid['status'], $label.' : la déclaration est payée');
			$this->assertTrue($eDeclarationPaid->isPaid(), $label.' : avec sa date');

			$this->setClock('2033-07-21 10:00:00');

			$fw = new \FailWatch();
			DeclarationLib::pay($eDeclarationSecond);

			$this->assertTrue($fw->has('Declaration::status.alreadyPaid'), $label.' : le second paiement est refusé');
			$this->assertEquals($eDeclarationPaid['paidAt'], DeclarationLib::getByDates('2033-04-01', '2033-06-30')['paidAt'], $label.' : la date du premier reste');
			$this->assertEquals([DeclarationHistory::PAY, ...$history], $this->history($eDeclaration), $label.' : et l\'historique ne porte qu\'un paiement');

		});

	}

	/**
	 * Une déclaration réinitialisée entre la lecture de la requête et son verrou n'existe plus quand le geste la relit : il se
	 * refuse comme un changement survenu depuis, sans avertissement au journal, sans rien d'écrit, et la transaction de
	 * l'appelant reste à l'étage où il l'a laissée. Réinitialisée avant la requête, la page ne trouve plus la déclaration.
	 *
	 * La comptabilisation qui écrit la liquidation a son cas à part : elle veut une déclaration déposée et lève son refus.
	 */
	public function testEveryGestureOnAResetDeclarationIsRefused(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			// Une structure sans TVA n'a pas de déclaration
			if($hasVat === FALSE) {
				return;
			}

			$this->reset();
			$this->setClock('2033-07-20 10:00:00');

			$eFinancialYear = $this->insertFinancialYear($accountingMode);
			$refundMaximumField = new Declaration(['cerfa' => Declaration::CA3, 'cerfaYear' => 2033, 'from' => '2033-04-01', 'to' => '2033-06-30'])->getCerfaClass()::REFUND_MAXIMUM_FIELD;

			$gestures = [
				'le dépôt' => fn(Declaration $e) => DeclarationLib::declare($e),
				'la comptabilisation' => fn(Declaration $e) => DeclarationLib::account($e),
				'le paiement' => fn(Declaration $e) => DeclarationLib::pay($e),
				'la réouverture' => fn(Declaration $e) => DeclarationLib::reopen($e),
				'la réinitialisation' => fn(Declaration $e) => DeclarationLib::reset($e),
				'la demande de remboursement' => fn(Declaration $e) => DeclarationLib::updateRefund($e->merge(['refundMethod' => Declaration::IMPUTATION, 'refundAmount' => 500]), ['refundMethod', 'refundAmount']),
				'l\'enregistrement' => fn(Declaration $e) => DeclarationLib::saveCerfa($this->eStructure, $eFinancialYear, $e['from'], $e['to'], ['0010' => 0], $e['to'], eDeclarationExisting: $e),
				'les montants gardés' => fn(Declaration $e) => DeclarationLib::keepAmounts($this->eStructure, $e, ['fields' => [], 'invoicings' => []]),
			];

			foreach($gestures as $name => $gesture) {

				$label = $accountingMode.', '.$name;

				// Un crédit à rembourser, sans quoi la page refuserait la demande avant le geste
				$this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30', ['data' => ['0010' => 0, $refundMaximumField => 500]]);

				$eDeclarationPage = DeclarationLib::getByDates('2033-04-01', '2033-06-30');

				$this->assertTrue($eDeclarationPage->acceptRefund(), $label.' : contrôle du décor, la page accepte une demande de remboursement');

				DeclarationLib::reset(DeclarationLib::getByDates('2033-04-01', '2033-06-30'));

				$this->assertTrue($eDeclarationPage->exists() and DeclarationLib::getByDates('2033-04-01', '2033-06-30')->empty(), $label.' : contrôle du décor, la page tient une déclaration effacée depuis');

				$warnings = [];
				set_error_handler(function(int $errno, string $message) use(&$warnings) {
					$warnings[] = $message;
					return TRUE;
				});

				$stack = $this->getStacks();
				$fw = new \FailWatch();

				try {
					$gesture($eDeclarationPage);
				} finally {
					restore_error_handler();
				}

				$this->assertEquals($stack, $this->getStacks(), $label.' : la transaction de l\'appelant n\'a pas bougé');

				$this->assertTrue($fw->has('Declaration::status.changed'), $label.' : le refus dit que la déclaration a changé');
				$this->assertEquals([], $warnings, $label.' : sans avertissement');
				$this->assertEquals([0, 0], [Declaration::model()->count(), DeclarationHistory::model()->count()], $label.' : rien n\'est écrit');

			}

		});

	}

	/**
	 * Les écritures de liquidation d'une déclaration déposée, réenregistrée en brouillon puis réinitialisée entre la lecture
	 * de la requête et son verrou : le geste se refuse par la même phrase, et n'écrit ni pièce ni déclaration.
	 */
	public function testTheLiquidationOfAResetDeclarationIsRefused(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			// Une structure sans TVA n'a pas de déclaration
			if($hasVat === FALSE) {
				return;
			}

			$label = $accountingMode;

			$this->reset();
			$this->setClock('2033-07-20 10:00:00');

			$eFinancialYear = $this->insertFinancialYear($accountingMode);

			DeclarationLib::declare($this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30'));

			$eDeclarationPage = DeclarationLib::getByDates('2033-04-01', '2033-06-30');

			// Le livre des recettes ne passe pas de liquidation : la page ne propose pas ce geste
			if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
				$this->assertFalse($eDeclarationPage->acceptAccount(), $label.' : aucune liquidation au livre des recettes');
				return;
			}

			$this->assertTrue($eDeclarationPage->acceptAccount(), $label.' : contrôle du décor, la page propose d\'écrire la liquidation');

			// Hors du livre des recettes, une déclaration déposée ne redevient un brouillon qu'en étant réenregistrée
			DeclarationLib::saveCerfa($this->eStructure, $eFinancialYear, '2033-04-01', '2033-06-30', ['0010' => 0], '2033-06-30', eDeclarationExisting: DeclarationLib::getByDates('2033-04-01', '2033-06-30'));
			DeclarationLib::reset(DeclarationLib::getByDates('2033-04-01', '2033-06-30'));

			$this->assertTrue(DeclarationLib::getByDates('2033-04-01', '2033-06-30')->empty(), $label.' : contrôle du décor, la déclaration est effacée depuis');

			$warnings = [];
			set_error_handler(function(int $errno, string $message) use(&$warnings) {
				$warnings[] = $message;
				return TRUE;
			});

			$stack = $this->getStacks();
			$refused = FALSE;

			try {
				VatLib::createOperations($this->eStructure, $eDeclarationPage, $eFinancialYear);
			} catch(\FailAction $thrown) {
				$refused = $thrown->getFailWatch()->has('Declaration::status.changed');
			} finally {
				restore_error_handler();
			}

			$this->assertTrue($refused, $label.' : le refus dit que la déclaration a changé');
			$this->assertEquals([], $warnings, $label.' : sans avertissement');
			$this->assertEquals($stack, $this->getStacks(), $label.' : la transaction de l\'appelant n\'a pas bougé');
			$this->assertEquals([0, 0], [Declaration::model()->count(), \journal\Operation::model()->whereFinancialYear($eFinancialYear)->count()], $label.' : rien n\'est écrit');

		});

	}

	/** L'étage des transactions ouvertes sur chaque serveur. */
	private function getStacks(): array {
		return array_column(\ModuleModel::getTransactionStates(), 'stack');
	}

	/**
	 * Un envoi accepté dépose la déclaration sans utilisateur connecté (R-41) : l'historique prend la date du dépôt qui fait
	 * foi et celui qui a validé l'envoi, pas l'heure de la relève. Supprimée, la déclaration emporte son historique.
	 */
	public function testADepositByTheEdiIsDatedByItsDeposit(): void {

		$this->eachAccountingMode(function(string $accountingMode) {

			$label = $accountingMode;

			$this->reset();
			$this->setClock('2033-07-20 10:00:00');

			$eFinancialYear = $this->insertFinancialYear($accountingMode);
			$eDeclaration = $this->insertDeclaration($eFinancialYear, '2033-04-01', '2033-06-30');

			DeclarationLib::attachOperations($eDeclaration);
			DeclarationLib::declareTransmitted($eDeclaration, '2033-07-15 10:00:00', $this->user());

			$eDeclarationHistory = DeclarationHistoryLib::getByDeclaration($eDeclaration)->first();

			$this->assertEquals(
				[DeclarationHistory::DECLARE, '2033-07-15 10:00:00', $this->user()['id']],
				[$eDeclarationHistory['action'], $eDeclarationHistory['doneAt'], $eDeclarationHistory['doneBy']['id']],
				$label.' : le dépôt par l\'envoi entre dans l\'historique à sa date et au nom de son auteur'
			);

			DeclarationLib::delete($eDeclaration);

			$this->assertEquals(0, DeclarationHistory::model()->whereDeclaration($eDeclaration)->count(), $label.' : supprimée, la déclaration emporte son historique');

		});

	}

	/** Les actions de l'historique d'une déclaration, de la plus récente à la plus ancienne. */
	private function history(Declaration $eDeclaration): array {
		return array_values(DeclarationHistoryLib::getByDeclaration($eDeclaration)->getColumn('action'));
	}

	// ------------------------------------------------------------------------------------------
	// Le décor
	// ------------------------------------------------------------------------------------------

	/**
	 * Réenregistre une déclaration déposée, ce qui la rouvre (DeclarationLib::saveCerfa()). Au livre des recettes, elle
	 * se rouvre d'abord par le geste qui la corrige : déposée, elle ne s'enregistre plus (Declaration::acceptUpdate()).
	 */
	private function correct(\financialYear\FinancialYear $eFinancialYear, string $from, string $to): void {

		if($eFinancialYear->isCashReceipts()) {
			DeclarationLib::reopen(DeclarationLib::getByDates($from, $to));
		}

		DeclarationLib::saveCerfa($this->eStructure, $eFinancialYear, $from, $to, ['0010' => 0], $to);

	}

	private function user(): \user\User {

		if(isset($this->eUser) === FALSE) {

			$eMember = \structure\Member::model()
				->select(['user'])
				->join(\structure\Role::model(), 'm1.role = m2.id AND m2.admin = 1')
				->where('m1.structure', $this->eStructure['id'])
				->where('m1.status', \structure\Member::IN)
				->sort(['m1.id' => SORT_ASC])
				->get();

			$this->eUser = $eMember->notEmpty() ? $eMember['user'] : new \user\User();

		}

		return $this->eUser;

	}

	/**
	 * Chaque régime repart d'une année 2033 vide : le parcours tient dans la transaction de la méthode, et
	 * l'exercice du régime précédent chevaucherait le suivant.
	 */
	private function reset(): void {

		$cFinancialYear = \financialYear\FinancialYear::model()
			->select(['id'])
			->whereStartDate('IN', ['2032-01-01', '2033-01-01'])
			->getCollection();

		// Écritures de masse hors Lib, sur ce que le régime précédent a posé : les Lib refuseraient de supprimer des écritures
		// déposées, que le cas a justement figées. Le rollback de la méthode rend les tables intactes.
		if($cFinancialYear->notEmpty()) {
			\journal\Operation::model()->whereFinancialYear('IN', $cFinancialYear)->delete();
			\account\Account::model()->whereFinancialYear('IN', $cFinancialYear)->delete();
			\financialYear\FinancialYear::model()->whereId('IN', $cFinancialYear)->delete();
		}

		DeclarationHistory::model()->whereId('!=', NULL)->delete();
		Declaration::model()->whereId('!=', NULL)->delete();

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	private function insertFinancialYear(string $accountingMode, int $year = 2033): \financialYear\FinancialYear {

		$eFinancialYear = new \financialYear\FinancialYear([
			'startDate' => $year.'-01-01',
			'endDate' => $year.'-12-31',
			'status' => \financialYear\FinancialYear::OPEN,
			'taxSystem' => \financialYear\FinancialYear::MICRO_BA,
			'plan' => \financialYear\FinancialYear::AGRICULTURAL,
			'accountingMode' => $accountingMode,
			'accountingType' => \financialYear\FinancialYear::CASH,
			'vatSystem' => \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE,
			'vatFrequency' => \financialYear\FinancialYear::QUARTERLY,
			'legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL,
		]);

		// Hors build() et hors Lib : le cas veut un exercice en 2033 à la tenue qu'il parcourt, sans le contrôle de chevauchement
		// de `build()` ni ce que `FinancialYearLib::create()` y ajoute (fonctionnalité de la structure, plan comptable). La
		// transaction de la méthode l'emporte.
		\financialYear\FinancialYear::model()->insert($eFinancialYear);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		// Le plan de l'exercice, que le FEC lit pour le libellé de chaque compte
		\account\AccountLib::duplicateForFinancialYear($eFinancialYear);

		return \financialYear\FinancialYear::model()->select(\financialYear\FinancialYear::getSelection())->whereId($eFinancialYear['id'])->get();

	}

	/**
	 * Une déclaration de CA3, la demande de remboursement portée par `$refund` : sa date et la réponse de
	 * l'utilisateur, la case du montant demandé lue dans la classe du formulaire.
	 */
	private function insertDeclaration(\financialYear\FinancialYear $eFinancialYear, string $from, string $to, array $refund = []): Declaration {

		$refundField = new Declaration(['cerfa' => Declaration::CA3, 'cerfaYear' => 2033, 'from' => $from, 'to' => $to])->getCerfaClass()::REFUND_REQUESTED_FIELD;

		$eDeclaration = new Declaration($refund + [
			'financialYear' => $eFinancialYear,
			'from' => $from,
			'to' => $to,
			'limit' => $to,
			'cerfa' => Declaration::CA3,
			'cerfaYear' => 2033,
			'data' => ($refund === []) ? ['0010' => 0] : ['0010' => 0, $refundField => 500],
			'status' => Declaration::DRAFT,
			'createdBy' => $this->user(),
			'updatedBy' => $this->user(),
		]);

		// Hors build() : `DeclarationLib::saveCerfa()` tire le formulaire de l'exercice et calcule ses cases, quand le cas
		// ne mesure que les écritures prises. La transaction de la méthode l'emporte.
		Declaration::model()->insert($eDeclaration);

		return $eDeclaration;

	}

	/** Une vente encaissée : la banque au débit, le produit au crédit, une pièce. */
	private function insertPiece(\financialYear\FinancialYear $eFinancialYear, string $name, string $date): void {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		foreach([[self::ACCOUNT_BANK, \journal\Operation::DEBIT], [self::ACCOUNT_SALE, \journal\Operation::CREDIT]] as [$class, $type]) {

			$eOperation = new \journal\Operation([
				'financialYear' => $eFinancialYear,
				'accountNumber' => $class,
				'accountLabel' => \account\AccountLabelLib::pad($class),
				'date' => $date,
				'description' => $name,
				'document' => 'RATTACHEMENT-'.$name,
				'documentDate' => $date,
				'amount' => 100.0,
				'type' => $type,
				'vatRate' => 0.0,
				'vatRule' => \journal\Operation::VAT_STD,
				'operation' => new \journal\Operation(),
				'hash' => $hash,
				'createdBy' => $this->user(),
			]);

			// Hors build() : `OperationLib::prepareOperations()` lit un formulaire indexé et la structure connectée, quand le cas
			// pose une pièce datée qu'il nomme. La transaction de la méthode emporte la ligne.
			$eOperation['occurredAt'] ??= $eOperation['date'];
			\journal\Operation::model()->insert($eOperation);

		}

	}

	/** Une vente HT à 20 %, encaissée : banque, produit et TVA collectée, la TVA rattachée à son produit. */
	private function insertSale(\financialYear\FinancialYear $eFinancialYear, string $date, float $amount = 100.0): void {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		$values = [
			'financialYear' => $eFinancialYear,
			'date' => $date,
			'description' => 'Vente',
			'document' => 'RATTACHEMENT-VENTE',
			'documentDate' => $date,
			'operation' => new \journal\Operation(),
			'hash' => $hash,
			'createdBy' => $this->user(),
			'vatRate' => 0.0,
			'vatRule' => \journal\Operation::VAT_STD,
		];

		$eOperationBank = new \journal\Operation($values + ['accountNumber' => self::ACCOUNT_BANK, 'accountLabel' => \account\AccountLabelLib::pad(self::ACCOUNT_BANK), 'amount' => round($amount * 1.2, 2), 'type' => \journal\Operation::DEBIT]);
		$eOperationSale = new \journal\Operation(['vatRate' => 20.0, 'vatRule' => \journal\Operation::VAT_STD_COLLECTED, 'vatAccountNumber' => \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT] + $values + ['accountNumber' => self::ACCOUNT_SALE, 'accountLabel' => \account\AccountLabelLib::pad(self::ACCOUNT_SALE), 'amount' => $amount, 'type' => \journal\Operation::CREDIT]);

		// Hors build() : `OperationLib::prepareOperations()` lit un formulaire indexé et la structure connectée, quand le cas
		// pose une vente datée. La transaction de la méthode emporte les lignes.
		$eOperationBank['occurredAt'] ??= $eOperationBank['date'];
		\journal\Operation::model()->insert($eOperationBank);
		$eOperationSale['occurredAt'] ??= $eOperationSale['date'];
		\journal\Operation::model()->insert($eOperationSale);

		$eOperationVat = new \journal\Operation(['operation' => $eOperationSale, 'vatRate' => 20.0, 'vatRule' => \journal\Operation::VAT_STD_COLLECTED] + $values + ['accountNumber' => \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, 'accountLabel' => \account\AccountLabelLib::pad(\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT), 'amount' => round($amount * 0.2, 2), 'type' => \journal\Operation::CREDIT]);

		$eOperationVat['occurredAt'] ??= $eOperationVat['date'];
		\journal\Operation::model()->insert($eOperationVat);

	}

	/** Un achat de 100 € HT à 20 %, payé : charge et TVA déductible au débit, banque au crédit. */
	private function insertPurchase(\financialYear\FinancialYear $eFinancialYear, string $date): void {

		$values = [
			'financialYear' => $eFinancialYear,
			'date' => $date,
			'description' => 'Achat',
			'document' => 'RATTACHEMENT-ACHAT',
			'documentDate' => $date,
			'operation' => new \journal\Operation(),
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
			'createdBy' => $this->user(),
			'vatRate' => 0.0,
			'vatRule' => \journal\Operation::VAT_STD,
		];

		$eOperationBank = new \journal\Operation($values + ['accountNumber' => self::ACCOUNT_BANK, 'accountLabel' => \account\AccountLabelLib::pad(self::ACCOUNT_BANK), 'amount' => 120.0, 'type' => \journal\Operation::CREDIT]);
		$eOperationCharge = new \journal\Operation(['vatRate' => 20.0, 'vatRule' => \journal\Operation::VAT_STD_DEDUCTIBLE, 'vatAccountNumber' => self::ACCOUNT_VAT_DEDUCTIBLE] + $values + ['accountNumber' => self::ACCOUNT_CHARGE, 'accountLabel' => \account\AccountLabelLib::pad(self::ACCOUNT_CHARGE), 'amount' => 100.0, 'type' => \journal\Operation::DEBIT]);

		// Hors build() : `OperationLib::prepareOperations()` lit un formulaire indexé et la structure connectée, quand le cas
		// pose un achat daté. La transaction de la méthode emporte les lignes.
		$eOperationBank['occurredAt'] ??= $eOperationBank['date'];
		\journal\Operation::model()->insert($eOperationBank);
		$eOperationCharge['occurredAt'] ??= $eOperationCharge['date'];
		\journal\Operation::model()->insert($eOperationCharge);

		$eOperationVat = new \journal\Operation(['operation' => $eOperationCharge, 'vatRate' => 20.0, 'vatRule' => \journal\Operation::VAT_STD_DEDUCTIBLE] + $values + ['accountNumber' => self::ACCOUNT_VAT_DEDUCTIBLE, 'accountLabel' => \account\AccountLabelLib::pad(self::ACCOUNT_VAT_DEDUCTIBLE), 'amount' => 20.0, 'type' => \journal\Operation::DEBIT]);

		$eOperationVat['occurredAt'] ??= $eOperationVat['date'];
		\journal\Operation::model()->insert($eOperationVat);

	}

	/** Le remboursement d'un crédit de 500 € : la banque au débit, le compte de remboursement au crédit. */
	private function insertRefund(\financialYear\FinancialYear $eFinancialYear, string $date): void {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		foreach([[self::ACCOUNT_BANK, \journal\Operation::DEBIT], [self::ACCOUNT_VAT_REFUND, \journal\Operation::CREDIT]] as [$class, $type]) {

			$eOperation = new \journal\Operation([
				'financialYear' => $eFinancialYear,
				'accountNumber' => $class,
				'accountLabel' => \account\AccountLabelLib::pad($class),
				'date' => $date,
				'description' => 'Remboursement',
				'document' => 'REMBOURSEMENT',
				'documentDate' => $date,
				'amount' => 500.0,
				'type' => $type,
				'vatRate' => 0.0,
				'vatRule' => \journal\Operation::VAT_STD,
				'operation' => new \journal\Operation(),
				'hash' => $hash,
				'createdBy' => $this->user(),
			]);

			// Hors build() : `OperationLib::prepareOperations()` lit un formulaire indexé et la structure connectée, quand le cas
			// pose le remboursement à une date. La transaction de la méthode emporte la ligne.
			$eOperation['occurredAt'] ??= $eOperation['date'];
			\journal\Operation::model()->insert($eOperation);

		}

	}

	private function pieces(): \Collection {

		return \journal\Operation::model()
			->select(['id', 'description', 'number', 'vatDeclaration'])
			->whereDocument('LIKE', 'RATTACHEMENT-%')
			->sort(['description' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

	}

	/** La déclaration de chaque pièce, après avoir vérifié que ses deux lignes la partagent. */
	private function attachments(): array {

		$attachments = [];

		foreach($this->pieces() as $eOperation) {
			$attachments[$eOperation['description']][] = $eOperation['vatDeclaration']->empty() ? NULL : $eOperation['vatDeclaration']['id'];
		}

		foreach($attachments as $name => $ids) {
			$this->assertEquals(1, count(array_unique($ids, SORT_REGULAR)), 'les lignes de la pièce '.$name.' sont prises ensemble');
			$attachments[$name] = $ids[0];
		}

		return $attachments;

	}

	private function numbers(): array {

		$numbers = [];

		foreach($this->pieces() as $eOperation) {
			$numbers[$eOperation['description']] = $eOperation['number'];
		}

		return $numbers;

	}

	/** Les pièces que lit la déclaration de la période, déposée ou non. */
	private function read(string $from, string $to): array {

		$names = \journal\OperationLib::applySearch(VatLib::getSearchForPeriod($from, $to))
			->select(['description'])
			->whereDocument('LIKE', 'RATTACHEMENT-%')
			->group('description')
			->getColumn('description');

		sort($names);

		return $names;

	}

	private function operation(string $name): \journal\Operation {

		return \journal\Operation::model()
			->select(\journal\Operation::getSelection())
			->whereDescription($name)
			->whereDocument('RATTACHEMENT-'.$name)
			->whereType(\journal\Operation::DEBIT)
			->get();

	}

	/** Ce que les écrans lisent d'une écriture figée : la raison et le cadenas, puis la déclaration qui la fige. */
	private function lock(\journal\Operation $eOperation): array {

		return [
			$eOperation->getWriteRefusal(),
			$eOperation->isLocked(),
			$eOperation['vatDeclaration']->empty() ? NULL : $eOperation['vatDeclaration']['id'],
		];

	}

	private function readByHash(\financialYear\FinancialYear $eFinancialYear, string $name): \journal\Operation {

		return \journal\OperationLib::getByHash($this->operation($name)['hash'])->first();

	}

	private function readByJournal(\financialYear\FinancialYear $eFinancialYear, string $name): \journal\Operation {

		[$cOperation] = \journal\OperationLib::getAllForJournal(NULL, new \Search(['financialYear' => $eFinancialYear]));

		return $cOperation->find(fn(\journal\Operation $eOperation) => $eOperation['document'] === 'RATTACHEMENT-'.$name, limit: 1, default: new \journal\Operation());

	}

	/** La ligne de la pièce dans l'onglet Recettes, chargée pour sa roue comme à l'écran. */
	private function readByBook(\financialYear\FinancialYear $eFinancialYear, string $name): \journal\Operation {

		$book = \journal\CashReceiptsBookLib::getBookByFinancialYear($eFinancialYear, \journal\CashReceiptsBookLib::buildSearch($eFinancialYear, []), withActions: TRUE);

		return $book[\journal\CashReceiptsBookLib::RECEIPTS]['cOperation']->find(fn(\journal\Operation $eOperation) => $eOperation['document'] === 'RATTACHEMENT-'.$name, limit: 1, default: new \journal\Operation());

	}

	/** L'ordre des pièces dans le FEC de l'exercice, une fois chacune. */
	private function fecOrder(\financialYear\FinancialYear $eFinancialYear): array {

		$column = array_search('EcritureLib', \financialYear\FecLib::getHeader($eFinancialYear->isCashAccounting()));

		$order = [];

		foreach(array_slice(\financialYear\FecLib::generate($eFinancialYear), 1) as $row) {

			if(in_array($row[$column], $order) === FALSE) {
				$order[] = $row[$column];
			}

		}

		return $order;

	}

}
